<?php
declare(strict_types=1);
require_once __DIR__ . '/auth_guard.php';

/**
 * UTH STATUS - User Incident Reporting API
 * POST /api/report_incident.php
 * Kênh tiếp nhận báo cáo sự cố từ người dùng / sinh viên / giảng viên với quy trình triage nhanh
 */

header('Content-Type: application/json; charset=UTF-8');
header('X-Content-Type-Options: nosniff');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/incident_media.php';
require_once __DIR__ . '/../config/incident_dedup.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'error'   => 'Phương thức không được hỗ trợ (chỉ chấp nhận POST).'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$rawInput = file_get_contents('php://input');
$body = json_decode($rawInput, true);

if (!is_array($body)) {
    $body = $_POST;
}

$reporterName  = trim($body['reporter_name'] ?? '');
$studentCode   = trim($body['student_code'] ?? '');
$reporterEmail = trim($body['reporter_email'] ?? '');
if ($studentCode === '' && !empty($_SESSION['admin_username']) && (($_SESSION['admin_role'] ?? '') === 'student')) {
    $studentCode = trim((string) $_SESSION['admin_username']);
}

// Khóa chặt thông tin định danh từ DB khi tài khoản đang đăng nhập là Sinh viên
if ((($_SESSION['admin_role'] ?? '') === 'student') && !empty($_SESSION['admin_id'])) {
    try {
        $lockPdo = Database::getInstance();
        $uStmt = $lockPdo->prepare('SELECT username, full_name, email FROM users WHERE id = :id LIMIT 1');
        $uStmt->execute([':id' => (int) $_SESSION['admin_id']]);
        $uRow = $uStmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($uRow)) {
            $dbUsername = trim((string) ($uRow['username'] ?? ''));
            $dbFullName = trim((string) ($uRow['full_name'] ?? ''));
            $dbEmail    = trim((string) ($uRow['email'] ?? ''));
            if ($dbFullName !== '' || $dbUsername !== '') {
                $reporterName = $dbFullName !== '' ? $dbFullName : $dbUsername;
            }
            if ($dbEmail !== '' && filter_var($dbEmail, FILTER_VALIDATE_EMAIL)) {
                $reporterEmail = $dbEmail;
            }
            if ($dbUsername !== '') {
                $studentCode = $dbUsername;
            }
        }
    } catch (Throwable $e) {
        error_log('[Report Incident Identity Lock Error] ' . $e->getMessage());
    }
}
$location      = trim((string) ($body['location'] ?? ''));
$title         = trim($body['title'] ?? '');
$description   = trim($body['description'] ?? '');
$serviceId     = !empty($body['service_id']) ? (int) $body['service_id'] : null;
$severity      = trim($body['severity'] ?? 'medium');
$rawShotList = $body['screenshots'] ?? $body['screenshot_list'] ?? null;
$rawShot     = isset($body['screenshot_data']) ? (string) $body['screenshot_data'] : '';
$uploadedShots = [];

if (!empty($_FILES['screenshots']['tmp_name']) && is_array($_FILES['screenshots']['tmp_name'])) {
    foreach ($_FILES['screenshots']['tmp_name'] as $idx => $tmpPath) {
        if ($tmpPath !== '' && is_uploaded_file($tmpPath)) {
            $fileBytes = @file_get_contents($tmpPath);
            $finfoMime = function_exists('mime_content_type') ? (string) @mime_content_type($tmpPath) : 'image/png';
            if (is_string($fileBytes) && $fileBytes !== '' && str_starts_with(strtolower($finfoMime), 'image/')) {
                $uploadedShots[] = 'data:' . $finfoMime . ';base64,' . base64_encode($fileBytes);
            }
        }
    }
} elseif (!empty($_FILES['screenshot']['tmp_name']) && is_uploaded_file($_FILES['screenshot']['tmp_name'])) {
    $fileBytes = @file_get_contents($_FILES['screenshot']['tmp_name']);
    $finfoMime = function_exists('mime_content_type') ? (string) @mime_content_type($_FILES['screenshot']['tmp_name']) : 'image/png';
    if (is_string($fileBytes) && $fileBytes !== '' && str_starts_with(strtolower($finfoMime), 'image/')) {
        $uploadedShots[] = 'data:' . $finfoMime . ';base64,' . base64_encode($fileBytes);
    }
}

$rawCount = 0;
if (is_array($rawShotList)) {
    $rawCount = count($rawShotList);
} elseif (!empty($uploadedShots)) {
    $rawCount = count($uploadedShots);
    $rawShotList = $uploadedShots;
}
if ($rawCount > INCIDENT_SCREENSHOT_MAX_COUNT) {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error'   => 'Chỉ được đính kèm tối đa ' . INCIDENT_SCREENSHOT_MAX_COUNT . ' ảnh chụp màn hình cho mỗi báo cáo.'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$screenshots    = sanitizeIncidentScreenshots($rawShotList, $rawShot);
$screenshotData = encodeIncidentScreenshotsForStorage($screenshots);

$allowedSeverities = ['low', 'medium', 'high', 'critical'];
if (!in_array($severity, $allowedSeverities, true)) {
    $severity = 'medium';
}

if ($reporterName === '' || $reporterEmail === '' || $title === '' || $description === '') {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error'   => 'Vui lòng điền đầy đủ họ tên, email, tiêu đề và mô tả sự cố.'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if (!filter_var($reporterEmail, FILTER_VALIDATE_EMAIL)) {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error'   => 'Địa chỉ email không đúng định dạng.'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $pdo = Database::getInstance();
    ensureIncidentReportScreenshotColumn($pdo);
    ensureIncidentReportSupportersTable($pdo);

    // Kiểm tra service_id nếu có
    $serviceName = 'Hệ thống chung';
    if ($serviceId !== null) {
        $svcStmt = $pdo->prepare('SELECT name FROM services WHERE id = :id');
        $svcStmt->execute([':id' => $serviceId]);
        $found = $svcStmt->fetchColumn();
        if ($found) {
            $serviceName = (string) $found;
        } else {
            $serviceId = null;
        }
    }

    // ── Tự động gộp báo cáo trùng lặp (cùng dịch vụ, tiêu đề tương đồng trong 24h) ──
    $forceNew = !empty($body['force_new']);
    if (!$forceNew) {
        $mergeTarget = findAutoMergeTarget($pdo, $serviceId, $title, INCIDENT_DEDUP_WINDOW_HOURS, $location);
        if ($mergeTarget !== null) {
            $joinRes = addIncidentReportSupporter($pdo, (int) $mergeTarget['id'], [
                'user_id'      => !empty($_SESSION['admin_id']) ? (int) $_SESSION['admin_id'] : null,
                'student_code' => $studentCode,
                'name'         => $reporterName,
                'email'        => $reporterEmail,
                'note'         => $description !== '' ? mb_substr($description, 0, 240, 'UTF-8') : '',
            ]);
            if (!empty($joinRes['ok'])) {
                try {
                    $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
                    $log = $pdo->prepare(
                        'INSERT INTO activity_logs (username, action, target_type, target_id, details, ip_address, created_at)
                         VALUES (:uname, "auto_merge_incident_report", "incident_report", :tid, :details, :ip, NOW())'
                    );
                    $log->execute([
                        ':uname'   => $reporterName . ' (' . $reporterEmail . ')',
                        ':tid'     => (int) $joinRes['report_id'],
                        ':details' => "Tự động gộp báo cáo trùng '{$title}' vào [#{$joinRes['report_id']}] ({$serviceName}) — tổng {$joinRes['affected_count']} người bị ảnh hưởng",
                        ':ip'      => $ip,
                    ]);
                } catch (Throwable $e) {
                    error_log('[Auto Merge ActivityLog Error] ' . $e->getMessage());
                }

                http_response_code(200);
                echo json_encode([
                    'success'              => true,
                    'merged'               => true,
                    'report_id'            => $joinRes['report_id'],
                    'screenshot_count'     => 0,
                    'affected_count'       => $joinRes['affected_count'],
                    'supporter_count'      => $joinRes['supporter_count'],
                    'fifo_rank'            => $joinRes['fifo_rank'],
                    'already_joined'       => $joinRes['already_joined'],
                    'is_original_reporter' => $joinRes['is_original_reporter'],
                    'service_name'         => $joinRes['service_name'],
                    'status'               => $joinRes['status'],
                    'title'                => $joinRes['title'],
                    'message'              => "Hệ thống phát hiện lỗi tương tự đã được báo ở mã [#{$joinRes['report_id']}]. Đã tự động gộp để tránh trùng hàng đợi FIFO — hiện có {$joinRes['affected_count']} người cùng bị ảnh hưởng.",
                ], JSON_UNESCAPED_UNICODE);
                exit;
            }
        }
    }

    // ── Chống spam tạo quá nhiều báo cáo sự cố MỚI riêng biệt ──
    $waitSecs = getIncidentReportRateLimitWaitSeconds($pdo, $reporterEmail);
    if ($waitSecs > 0) {
        $waitMins = (int) ceil($waitSecs / 60);
        http_response_code(429);
        echo json_encode([
            'success'             => false,
            'retry_after_seconds' => $waitSecs,
            'error'               => "Bạn đã gửi quá nhiều báo cáo sự cố mới liên tiếp. Vui lòng chờ khoảng {$waitMins} phút hoặc bấm 'Tôi cũng gặp lỗi này (+1)' vào báo cáo đang mở.",
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $hasScreenshotCol = ensureIncidentReportScreenshotColumn($pdo);
    $insertSql = $hasScreenshotCol
        ? 'INSERT INTO incident_reports
            (service_id, location, reporter_name, student_code, reporter_email, title, description, screenshot_data, severity, status, created_at, updated_at)
           VALUES
            (:service_id, :location, :reporter_name, :student_code, :reporter_email, :title, :description, :screenshot_data, :severity, "pending", NOW(), NOW())'
        : 'INSERT INTO incident_reports
            (service_id, location, reporter_name, student_code, reporter_email, title, description, severity, status, created_at, updated_at)
           VALUES
            (:service_id, :location, :reporter_name, :student_code, :reporter_email, :title, :description, :severity, "pending", NOW(), NOW())';

    $params = [
        ':service_id'     => $serviceId,
        ':location'       => $location !== '' ? $location : 'Hệ thống trực tuyến',
        ':reporter_name'  => $reporterName,
        ':student_code'   => $studentCode ?: null,
        ':reporter_email' => $reporterEmail,
        ':title'          => $title,
        ':description'    => $description,
        ':severity'       => $severity,
    ];
    if ($hasScreenshotCol) {
        $params[':screenshot_data'] = $screenshotData;
    }

    $stmt = $pdo->prepare($insertSql);
    $stmt->execute($params);

    $reportId = (int) $pdo->lastInsertId();

    // Ghi nhật ký vào activity_logs
    try {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        $log = $pdo->prepare(
            'INSERT INTO activity_logs (username, action, target_type, target_id, details, ip_address, created_at)
             VALUES (:uname, "user_incident_report", "incident_report", :tid, :details, :ip, NOW())'
        );
        $log->execute([
            ':uname'   => $reporterName . ' (' . $reporterEmail . ')',
            ':tid'     => $reportId,
            ':details' => "Báo cáo sự cố [#{$reportId}]: {$title} - Dịch vụ: {$serviceName} (Mức độ: {$severity})",
            ':ip'      => $ip
        ]);
    } catch (Throwable $e) {
        error_log('[ActivityLog Error] ' . $e->getMessage());
    }

    http_response_code(201);
    echo json_encode([
        'success'          => true,
        'merged'           => false,
        'report_id'        => $reportId,
        'affected_count'   => 1,
        'supporter_count'  => 0,
        'screenshot_count' => count($screenshots),
        'message'          => "Cảm ơn bạn đã báo cáo sự cố! Báo cáo mã [#{$reportId}] đã được tiếp nhận và chuyển đến đội ngũ IT trực vận hành.",
        'service_name'     => $serviceName,
        'status'           => 'pending'
    ], JSON_UNESCAPED_UNICODE);

} catch (Throwable $e) {
    error_log('[Report Incident Error] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error'   => 'Lỗi máy chủ khi tiếp nhận báo cáo. Vui lòng thử lại sau.'
    ], JSON_UNESCAPED_UNICODE);
}

