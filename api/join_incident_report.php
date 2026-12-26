<?php
/**
 * UTH STATUS – API "Tôi cũng gặp lỗi này (+1)" Gộp Vào Báo Cáo Sự Cố Có Sẵn
 * POST /api/join_incident_report.php
 */

declare(strict_types=1);
require_once __DIR__ . '/auth_guard.php';

header('Content-Type: application/json; charset=UTF-8');
header('X-Content-Type-Options: nosniff');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/incident_dedup.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'error'   => 'Phương thức không được hỗ trợ (chỉ chấp nhận POST).',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$rawInput = file_get_contents('php://input');
$body = json_decode($rawInput, true);
if (!is_array($body)) {
    $body = $_POST;
}

$reportId    = (int) ($body['report_id'] ?? 0);
$note        = trim((string) ($body['note'] ?? ''));
$name        = trim((string) ($body['supporter_name'] ?? $body['reporter_name'] ?? ''));
$email       = trim((string) ($body['supporter_email'] ?? $body['reporter_email'] ?? ''));
$studentCode = trim((string) ($body['student_code'] ?? ''));
$userId      = !empty($_SESSION['admin_id']) ? (int) $_SESSION['admin_id'] : null;

try {
    $pdo = Database::getInstance();

    // Khóa chặt thông tin định danh từ DB khi tài khoản đang đăng nhập là Sinh viên
    if ((($_SESSION['admin_role'] ?? '') === 'student') && $userId !== null && $userId > 0) {
        $uStmt = $pdo->prepare('SELECT username, full_name, email FROM users WHERE id = :id LIMIT 1');
        $uStmt->execute([':id' => $userId]);
        $uRow = $uStmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($uRow)) {
            $dbUsername = trim((string) ($uRow['username'] ?? ''));
            $dbFullName = trim((string) ($uRow['full_name'] ?? ''));
            $dbEmail    = trim((string) ($uRow['email'] ?? ''));
            if ($dbFullName !== '' || $dbUsername !== '') {
                $name = $dbFullName !== '' ? $dbFullName : $dbUsername;
            }
            if ($dbEmail !== '' && filter_var($dbEmail, FILTER_VALIDATE_EMAIL)) {
                $email = $dbEmail;
            }
            if ($dbUsername !== '') {
                $studentCode = $dbUsername;
            }
        }
    } elseif ($userId !== null && $userId > 0 && ($name === '' || $email === '')) {
        $uStmt = $pdo->prepare('SELECT username, full_name, email FROM users WHERE id = :id LIMIT 1');
        $uStmt->execute([':id' => $userId]);
        $uRow = $uStmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($uRow)) {
            if ($name === '') {
                $name = trim((string) ($uRow['full_name'] ?: $uRow['username'] ?: 'Người dùng UTH'));
            }
            if ($email === '') {
                $email = trim((string) ($uRow['email'] ?? ''));
            }
            if ($studentCode === '' && !empty($uRow['username']) && $uRow['username'] !== 'admin') {
                $studentCode = trim((string) $uRow['username']);
            }
        }
    }

    $result = addIncidentReportSupporter($pdo, $reportId, [
        'user_id'      => $userId,
        'student_code' => $studentCode,
        'name'         => $name,
        'email'        => $email,
        'note'         => $note,
    ]);

    if (empty($result['ok'])) {
        http_response_code((int) ($result['http_code'] ?? 422));
        echo json_encode([
            'success' => false,
            'error'   => (string) ($result['error'] ?? 'Không thể xác nhận báo cùng.'),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (empty($result['already_joined'])) {
        try {
            $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
            $log = $pdo->prepare(
                'INSERT INTO activity_logs (user_id, username, action, target_type, target_id, details, ip_address, created_at)
                 VALUES (:uid, :uname, "join_incident_report", "incident_report", :tid, :details, :ip, NOW())'
            );
            $log->execute([
                ':uid'     => $userId,
                ':uname'   => $name . ' (' . $email . ')',
                ':tid'     => $reportId,
                ':details' => "Bấm 'Tôi cũng gặp lỗi này' vào báo cáo [#{$reportId}] — tổng {$result['affected_count']} người bị ảnh hưởng",
                ':ip'      => $ip,
            ]);
        } catch (Throwable $e) {
            error_log('[Join Incident Log Error] ' . $e->getMessage());
        }
    }

    http_response_code(200);
    echo json_encode([
        'success'              => true,
        'merged'               => true,
        'report_id'            => $result['report_id'],
        'title'                => $result['title'],
        'service_name'         => $result['service_name'],
        'status'               => $result['status'],
        'fifo_rank'            => $result['fifo_rank'],
        'supporter_count'      => $result['supporter_count'],
        'affected_count'       => $result['affected_count'],
        'already_joined'       => $result['already_joined'],
        'is_original_reporter' => $result['is_original_reporter'],
        'message'              => $result['message'],
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('[Join Incident Report Error] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error'   => 'Lỗi máy chủ khi ghi nhận người cùng gặp lỗi.',
    ], JSON_UNESCAPED_UNICODE);
}
