<?php
/**
 * UTH STATUS – API Xem Báo Cáo Sự Cố Đã Gửi & Trung Tâm Thông Báo Sinh Viên
 * GET /api/my_reports.php
 * GET /api/my_reports.php?include_notifications=1
 */

declare(strict_types=1);
require_once __DIR__ . '/auth_guard.php';

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/incident_media.php';
require_once __DIR__ . '/../config/incident_dedup.php';
require_once __DIR__ . '/../config/account_expiry.php';
require_once __DIR__ . '/../config/it_channel.php';

header('Content-Type: application/json; charset=UTF-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Auth-Token');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'error'   => 'Phương thức không được hỗ trợ (chỉ chấp nhận GET).',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

function mapMyReportStatusMeta(string $status): array
{
    switch ($status) {
        case 'in_progress':
        case 'triaged':
        case 'confirmed':
            return ['label' => 'Đang xử lý', 'badge_class' => 'bg-info text-dark'];
        case 'resolved':
            return ['label' => 'Đã hoàn thành', 'badge_class' => 'bg-success'];
        case 'rejected':
            return ['label' => 'Đã từ chối', 'badge_class' => 'bg-secondary'];
        case 'pending':
        default:
            return ['label' => 'Chờ xử lý', 'badge_class' => 'bg-warning text-dark'];
    }
}

function mapMyReportSeverityMeta(string $severity): array
{
    switch ($severity) {
        case 'low':
            return ['label' => 'Thấp', 'badge_class' => 'bg-secondary-subtle text-secondary-emphasis'];
        case 'high':
            return ['label' => 'Cao', 'badge_class' => 'bg-warning-subtle text-warning-emphasis'];
        case 'critical':
            return ['label' => 'Nghiêm trọng', 'badge_class' => 'bg-danger-subtle text-danger-emphasis'];
        case 'medium':
        default:
            return ['label' => 'Trung bình', 'badge_class' => 'bg-primary-subtle text-primary-emphasis'];
    }
}

try {
    $pdo = Database::getInstance();
    $pdo->exec('SET NAMES utf8mb4');
    purgeExpiredStudentAccounts($pdo);
    ensureIncidentReportScreenshotColumn($pdo);
    $hasSupportersTbl = ensureIncidentReportSupportersTable($pdo);

    $userId = (int) ($_SESSION['admin_id'] ?? 0);
    $uStmt = $pdo->prepare('SELECT id, username, full_name, email, role FROM users WHERE id = :id LIMIT 1');
    $uStmt->execute([':id' => $userId]);
    $user = $uStmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        http_response_code(401);
        echo json_encode([
            'success' => false,
            'error'   => 'Phiên đăng nhập không còn hợp lệ.',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $username = trim((string) ($user['username'] ?? ''));
    $userEmail = strtolower(trim((string) ($user['email'] ?? '')));

    // Tính thứ tự FIFO toàn hệ thống cho các báo cáo chưa hoàn tất
    $fifoRanks = [];
    $fifoStmt = $pdo->query(
        "SELECT id FROM incident_reports
         WHERE status NOT IN ('resolved', 'rejected')
         ORDER BY created_at ASC, id ASC"
    );
    $rankNo = 1;
    if ($fifoStmt) {
        while ($fid = $fifoStmt->fetchColumn()) {
            $fifoRanks[(int) $fid] = '#' . $rankNo++;
        }
    }

    // Lấy toàn bộ báo cáo do sinh viên gửi trực tiếp HOẶC đã bấm "Tôi cũng gặp lỗi này (+1)"
    $clauses = [];
    $params  = [];
    if ($userEmail !== '') {
        $clauses[] = 'LOWER(TRIM(ir.reporter_email)) = :uemail';
        $params[':uemail'] = $userEmail;
    }
    if ($username !== '') {
        $clauses[] = "(ir.student_code IS NOT NULL AND TRIM(ir.student_code) <> '' AND LOWER(TRIM(ir.student_code)) = :ucode)";
        $params[':ucode'] = strtolower($username);
    }
    if ($hasSupportersTbl && ($userEmail !== '' || $username !== '')) {
        $supConds = [];
        if ($userEmail !== '') {
            $supConds[] = 'LOWER(TRIM(sup.supporter_email)) = :suemail';
            $params[':suemail'] = $userEmail;
        }
        if ($username !== '') {
            $supConds[] = "(sup.student_code IS NOT NULL AND TRIM(sup.student_code) <> '' AND LOWER(TRIM(sup.student_code)) = :sucode)";
            $params[':sucode'] = strtolower($username);
        }
        $clauses[] = 'EXISTS (SELECT 1 FROM incident_report_supporters sup WHERE sup.report_id = ir.id AND (' . implode(' OR ', $supConds) . '))';
    }

    $rows = [];
    if (!empty($clauses)) {
        $whereSql = implode(' OR ', $clauses);
        $sql = "
            SELECT
                ir.*,
                COALESCE(s.name, 'Hệ thống chung') AS service_name,
                COALESCE(s.icon, 'fa-server') AS service_icon
            FROM incident_reports ir
            LEFT JOIN services s ON ir.service_id = s.id
            WHERE {$whereSql}
            ORDER BY ir.created_at DESC, ir.id DESC
            LIMIT 100
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    $supporterCounts = getSupporterCountsMap($pdo, array_map(static fn($r) => (int) $r['id'], $rows));

    $statusFilter = trim((string) ($_GET['status'] ?? 'all'));
    $counts = [
        'total'       => count($rows),
        'pending'     => 0,
        'in_progress' => 0,
        'resolved'    => 0,
        'rejected'    => 0,
    ];

    $reports = [];
    foreach ($rows as $row) {
        $st = (string) ($row['status'] ?? 'pending');
        if ($st === 'pending') {
            $counts['pending']++;
        } elseif (in_array($st, ['in_progress', 'triaged', 'confirmed'], true)) {
            $counts['in_progress']++;
        } elseif ($st === 'resolved') {
            $counts['resolved']++;
        } elseif ($st === 'rejected') {
            $counts['rejected']++;
        }

        if ($statusFilter !== 'all') {
            $matchGroup = $statusFilter === 'in_progress'
                ? in_array($st, ['in_progress', 'triaged', 'confirmed'], true)
                : ($st === $statusFilter);
            if (!$matchGroup) {
                continue;
            }
        }

        $rid = (int) $row['id'];
        $isUnresolved = !in_array($st, ['resolved', 'rejected'], true);
        $stMeta = mapMyReportStatusMeta($st);
        $svMeta = mapMyReportSeverityMeta((string) ($row['severity'] ?? 'medium'));

        $createdAt = (string) ($row['created_at'] ?? '');
        $updatedAt = (string) ($row['updated_at'] ?? $createdAt);

        $rowScreenshots = decodeIncidentScreenshotsFromStorage($row['screenshot_data'] ?? null);
        $origEmailRow = strtolower(trim((string) ($row['reporter_email'] ?? '')));
        $origCodeRow = strtolower(trim((string) ($row['student_code'] ?? '')));
        $isOwner = ($userEmail !== '' && $origEmailRow === $userEmail) || ($username !== '' && $origCodeRow === strtolower($username));
        $supCnt = $supporterCounts[$rid] ?? 0;
        $reports[] = [
            'id'                   => $rid,
            'fifo_rank'            => $isUnresolved ? ($fifoRanks[$rid] ?? '-') : '-',
            'is_unresolved'        => $isUnresolved,
            'is_co_reporter'       => !$isOwner,
            'supporter_count'      => $supCnt,
            'affected_count'       => 1 + $supCnt,
            'student_code'         => (string) ($row['student_code'] ?? $username),
            'reporter_name'        => (string) ($row['reporter_name'] ?? ''),
            'reporter_email'       => (string) ($row['reporter_email'] ?? ''),
            'service_id'           => !empty($row['service_id']) ? (int) $row['service_id'] : null,
            'service_name'         => (string) ($row['service_name'] ?? 'Hệ thống chung'),
            'service_icon'         => (string) ($row['service_icon'] ?? 'fa-server'),
            'location'             => (string) ($row['location'] ?? 'Hệ thống trực tuyến'),
            'title'                => (string) ($row['title'] ?? ''),
            'description'          => (string) ($row['description'] ?? ''),
            'screenshot_data'      => $rowScreenshots[0] ?? null,
            'screenshots'          => $rowScreenshots,
            'screenshot_count'     => count($rowScreenshots),
            'has_screenshot'       => !empty($rowScreenshots),
            'severity'             => (string) ($row['severity'] ?? 'medium'),
            'severity_label'       => $svMeta['label'],
            'severity_badge_class' => $svMeta['badge_class'],
            'status'               => $st,
            'status_label'         => $stMeta['label'],
            'status_badge_class'   => $stMeta['badge_class'],
            'admin_note'           => (string) ($row['admin_note'] ?? ''),
            'created_at'           => $createdAt,
            'updated_at'           => $updatedAt,
            'created_at_fmt'       => $createdAt !== '' ? date('H:i d/m/Y', strtotime($createdAt)) : '',
            'updated_at_fmt'       => $updatedAt !== '' ? date('H:i d/m/Y', strtotime($updatedAt)) : '',
        ];
    }

    $payload = [
        'success' => true,
        'counts'  => $counts,
        'reports' => $reports,
    ];

    if (($_GET['include_notifications'] ?? '') === '1') {
        $notifications = [];

        // 1. Sự cố công bố đang hoạt động
        $incStmt = $pdo->query(
            "SELECT i.id, i.title, i.severity, i.status, i.started_at, i.updated_at,
                    GROUP_CONCAT(DISTINCT s.name SEPARATOR ', ') AS affected_services
             FROM incidents i
             LEFT JOIN incident_services isc ON isc.incident_id = i.id
             LEFT JOIN services s ON s.id = isc.service_id
             WHERE i.status <> 'resolved'
             GROUP BY i.id
             ORDER BY i.started_at DESC
             LIMIT 10"
        );
        if ($incStmt) {
            foreach ($incStmt->fetchAll(PDO::FETCH_ASSOC) as $inc) {
                $tsRaw = (string) ($inc['updated_at'] ?: $inc['started_at']);
                $svcTxt = trim((string) ($inc['affected_services'] ?? ''));
                $notifications[] = [
                    'id'         => 'inc_' . (int) $inc['id'] . '_' . (string) $inc['status'],
                    'category'   => 'incident',
                    'title'      => 'Sự cố hệ thống: ' . (string) $inc['title'],
                    'message'    => ($svcTxt !== '' ? "Ảnh hưởng: {$svcTxt}. " : '') . 'Đội ngũ CNTT đang theo dõi và khắc phục.',
                    'level'      => 'danger',
                    'timestamp'  => $tsRaw,
                    'time_fmt'   => $tsRaw !== '' ? date('H:i d/m', strtotime($tsRaw)) : '',
                    'ts_sort'    => $tsRaw !== '' ? strtotime($tsRaw) : 0,
                    'action'     => 'openIncidentsModal',
                    'action_lbl' => 'Xem sự cố',
                ];
            }
        }

        // 2. Lịch bảo trì đang diễn ra / sắp tới
        $maintStmt = $pdo->query(
            "SELECT m.id, m.title, m.status, m.scheduled_at, m.expected_end, m.updated_at,
                    GROUP_CONCAT(DISTINCT s.name SEPARATOR ', ') AS affected_services
             FROM maintenances m
             LEFT JOIN maintenance_services ms ON ms.maintenance_id = m.id
             LEFT JOIN services s ON s.id = ms.service_id
             WHERE m.status IN ('in_progress', 'scheduled')
             GROUP BY m.id
             ORDER BY (m.status = 'in_progress') DESC, m.scheduled_at ASC
             LIMIT 10"
        );
        if ($maintStmt) {
            foreach ($maintStmt->fetchAll(PDO::FETCH_ASSOC) as $m) {
                $isLive = ($m['status'] ?? '') === 'in_progress';
                $tsRaw = (string) ($m['updated_at'] ?: $m['scheduled_at']);
                $svcTxt = trim((string) ($m['affected_services'] ?? ''));
                $window = date('H:i d/m', strtotime((string) $m['scheduled_at'])) . ' – ' . date('H:i d/m', strtotime((string) $m['expected_end']));
                $notifications[] = [
                    'id'         => 'maint_' . (int) $m['id'] . '_' . (string) $m['status'],
                    'category'   => 'maintenance',
                    'title'      => ($isLive ? 'Đang bảo trì: ' : 'Lịch bảo trì sắp tới: ') . (string) $m['title'],
                    'message'    => "Thời gian: {$window}" . ($svcTxt !== '' ? " • {$svcTxt}" : ''),
                    'level'      => 'warning',
                    'timestamp'  => $tsRaw,
                    'time_fmt'   => $tsRaw !== '' ? date('H:i d/m', strtotime($tsRaw)) : '',
                    'ts_sort'    => $tsRaw !== '' ? strtotime($tsRaw) : 0,
                    'action'     => 'openMaintenancesModal',
                    'action_lbl' => 'Xem bảo trì',
                ];
            }
        }

        // 3. Cập nhật từ báo cáo sự cố do chính sinh viên đã gửi
        foreach (array_slice($rows, 0, 12) as $r) {
            $rid = (int) $r['id'];
            $st  = (string) ($r['status'] ?? 'pending');
            $stMeta = mapMyReportStatusMeta($st);
            $note = trim((string) ($r['admin_note'] ?? ''));
            $tsRaw = (string) ($r['updated_at'] ?: $r['created_at']);
            $level = $st === 'resolved' ? 'success' : ($st === 'rejected' ? 'secondary' : 'info');
            $msg = "Báo cáo #{$rid} ({$r['service_name']}) đang ở trạng thái: {$stMeta['label']}.";
            if ($note !== '') {
                $msg .= " Phản hồi IT: {$note}";
            } elseif (!empty($fifoRanks[$rid])) {
                $msg .= " Vị trí hàng đợi FIFO: {$fifoRanks[$rid]}.";
            }

            $notifications[] = [
                'id'         => "rep_{$rid}_{$st}_" . md5($note),
                'category'   => 'my_report',
                'title'      => "Cập nhật báo cáo #{$rid}: " . (string) $r['title'],
                'message'    => $msg,
                'level'      => $level,
                'timestamp'  => $tsRaw,
                'time_fmt'   => $tsRaw !== '' ? date('H:i d/m', strtotime($tsRaw)) : '',
                'ts_sort'    => $tsRaw !== '' ? strtotime($tsRaw) : 0,
                'action'     => 'openMyReportsModal',
                'action_lbl' => 'Xem báo cáo',
            ];
        }

        // 4. Thông báo đã phát hành từ Bộ phận CNTT (Kênh Inbound)
        if (ensureItChannelAnnouncementsTable($pdo)) {
            $itStmt = $pdo->query(
                "SELECT a.id, a.source_name, a.category, a.priority, a.title, a.content, a.created_at, a.updated_at,
                        COALESCE(s.name, '') AS service_name
                 FROM it_channel_announcements a
                 LEFT JOIN services s ON s.id = a.service_id
                 WHERE a.status = 'published' AND a.published_to_students = 1
                 ORDER BY a.created_at DESC, a.id DESC
                 LIMIT 10"
            );
            if ($itStmt) {
                foreach ($itStmt->fetchAll(PDO::FETCH_ASSOC) as $itRow) {
                    $meta = mapItAnnouncementMeta(array_merge($itRow, ['status' => 'published']));
                    $tsRaw = (string) ($itRow['updated_at'] ?: $itRow['created_at']);
                    $svcPrefix = trim((string) ($itRow['service_name'] ?? '')) !== '' ? '[' . $itRow['service_name'] . '] ' : '';
                    $notifications[] = [
                        'id'         => 'itc_' . (int) $itRow['id'] . '_' . md5((string) $itRow['title'] . '|' . (string) $itRow['content']),
                        'category'   => 'it_channel',
                        'title'      => '[Bộ phận CNTT] ' . (string) $itRow['title'],
                        'message'    => $svcPrefix . (string) $itRow['content'],
                        'level'      => $meta['level'],
                        'timestamp'  => $tsRaw,
                        'time_fmt'   => $tsRaw !== '' ? date('H:i d/m', strtotime($tsRaw)) : '',
                        'ts_sort'    => $tsRaw !== '' ? strtotime($tsRaw) : 0,
                        'action'     => 'scrollToItChannelFeed',
                        'action_lbl' => 'Xem tin CNTT',
                    ];
                }
            }
        }

        usort($notifications, static fn(array $a, array $b): int => ($b['ts_sort'] ?? 0) <=> ($a['ts_sort'] ?? 0));
        $notifications = array_slice($notifications, 0, 25);
        $payload['notifications'] = $notifications;
    }

    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
} catch (Throwable $e) {
    error_log('[My Reports API Error] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error'   => 'Không thể tải dữ liệu báo cáo của bạn.',
    ], JSON_UNESCAPED_UNICODE);
}
