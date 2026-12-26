<?php
/**
 * UTH STATUS – API Kênh Tự Động Nhận Thông Báo Từ Bộ Phận CNTT
 * File: api/it_channel.php
 *
 * GET  /api/it_channel.php :
 *   - Sinh viên / User đăng nhập: lấy danh sách thông báo đã phát hành từ Bộ phận CNTT
 *   - Admin: lấy toàn bộ thông báo đến, thống kê và cấu hình khóa Webhook tiếp nhận
 * POST /api/it_channel.php :
 *   - Hệ thống CNTT ngoài gửi tin mới qua header `X-IT-Channel-Key` (hoặc `channel_key`)
 *   - Admin đăng nhập gửi tin nội bộ hoặc cập nhật trạng thái (`update_status`, `update_config`)
 */

declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json; charset=UTF-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Auth-Token, X-IT-Channel-Key');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/maintenance_lock.php';
require_once __DIR__ . '/../config/mobile_auth.php';
require_once __DIR__ . '/../config/account_expiry.php';
require_once __DIR__ . '/../config/it_channel.php';

function itChannelJson(int $code, array $payload): never
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

function extractItChannelKeyFromRequest(array $body): string
{
    $candidates = [];
    if (!empty($_SERVER['HTTP_X_IT_CHANNEL_KEY'])) {
        $candidates[] = (string) $_SERVER['HTTP_X_IT_CHANNEL_KEY'];
    }
    if (function_exists('getallheaders')) {
        $headers = @getallheaders();
        if (is_array($headers)) {
            foreach ($headers as $k => $v) {
                if (strtolower((string) $k) === 'x-it-channel-key') {
                    $candidates[] = (string) $v;
                }
            }
        }
    }
    if (!empty($body['channel_key'])) {
        $candidates[] = (string) $body['channel_key'];
    }
    if (!empty($_GET['channel_key'])) {
        $candidates[] = (string) $_GET['channel_key'];
    }

    foreach ($candidates as $c) {
        $trimmed = trim($c);
        if ($trimmed !== '') {
            return $trimmed;
        }
    }
    return '';
}

$rawInput = file_get_contents('php://input');
$jsonBody = is_string($rawInput) && $rawInput !== '' ? json_decode($rawInput, true) : null;
$body     = is_array($jsonBody) ? $jsonBody : $_POST;
$method   = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

try {
    $pdo = Database::getInstance();
    $pdo->exec('SET NAMES utf8mb4');
    purgeExpiredStudentAccounts($pdo);
    ensureItChannelAnnouncementsTable($pdo);

    authenticateBearerToken($pdo);
    $cfg = getItChannelConfig($pdo);

    if ($method === 'GET') {
        enforceApiMaintenanceLock($pdo);

        if (empty($_SESSION['admin_id'])) {
            itChannelJson(401, ['success' => false, 'error' => 'Vui lòng đăng nhập để xem thông báo từ Bộ phận CNTT.']);
        }

        $isAdmin = (($_SESSION['admin_role'] ?? '') === 'admin');
        $statusFilter = trim((string) ($_GET['status'] ?? 'all'));

        $where = [];
        $params = [];
        if (!$isAdmin) {
            $where[] = "a.status = 'published' AND a.published_to_students = 1";
        } elseif ($statusFilter !== 'all' && in_array($statusFilter, ['new', 'published', 'archived'], true)) {
            $where[] = 'a.status = :st';
            $params[':st'] = $statusFilter;
        }

        $whereSql = !empty($where) ? ('WHERE ' . implode(' AND ', $where)) : '';
        $sql = "
            SELECT a.*, COALESCE(s.name, 'Hệ thống chung') AS service_name
            FROM it_channel_announcements a
            LEFT JOIN services s ON s.id = a.service_id
            {$whereSql}
            ORDER BY a.created_at DESC, a.id DESC
            LIMIT 60
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $announcements = [];
        foreach ($rows as $row) {
            $meta = mapItAnnouncementMeta($row);
            $created = (string) ($row['created_at'] ?? '');
            $announcements[] = [
                'id'                    => (int) $row['id'],
                'source_channel'        => (string) $row['source_channel'],
                'source_name'           => (string) $row['source_name'],
                'category'              => (string) $row['category'],
                'category_label'        => $meta['category_label'],
                'category_badge'        => $meta['category_badge'],
                'priority'              => (string) $row['priority'],
                'priority_label'        => $meta['priority_label'],
                'priority_badge'        => $meta['priority_badge'],
                'level'                 => $meta['level'],
                'service_id'            => !empty($row['service_id']) ? (int) $row['service_id'] : null,
                'service_name'          => (string) ($row['service_name'] ?? 'Hệ thống chung'),
                'title'                 => (string) $row['title'],
                'content'               => (string) $row['content'],
                'external_ref'          => $row['external_ref'] ?? null,
                'scheduled_at'          => $row['scheduled_at'] ?? null,
                'expected_end'          => $row['expected_end'] ?? null,
                'status'                => (string) $row['status'],
                'status_label'          => $meta['status_label'],
                'status_badge'          => $meta['status_badge'],
                'action_taken'          => $row['action_taken'] ?? null,
                'action_label'          => $meta['action_label'] ?? '',
                'linked_incident_id'    => !empty($row['linked_incident_id']) ? (int) $row['linked_incident_id'] : null,
                'linked_maintenance_id' => !empty($row['linked_maintenance_id']) ? (int) $row['linked_maintenance_id'] : null,
                'published_to_students' => ((int) $row['published_to_students']) === 1,
                'created_at'            => $created,
                'created_at_fmt'        => $created !== '' ? date('H:i d/m/Y', strtotime($created)) : '',
            ];
        }

        $res = [
            'success'       => true,
            'announcements' => $announcements,
        ];

        if ($isAdmin) {
            $cntStmt = $pdo->query(
                "SELECT
                    COUNT(*) AS total,
                    SUM(CASE WHEN status = 'new' THEN 1 ELSE 0 END) AS new_cnt,
                    SUM(CASE WHEN status = 'published' THEN 1 ELSE 0 END) AS pub_cnt,
                    SUM(CASE WHEN status = 'archived' THEN 1 ELSE 0 END) AS arch_cnt
                 FROM it_channel_announcements"
            );
            $cntRow = $cntStmt ? $cntStmt->fetch(PDO::FETCH_ASSOC) : [];
            $res['counts'] = [
                'total'     => (int) ($cntRow['total'] ?? 0),
                'new'       => (int) ($cntRow['new_cnt'] ?? 0),
                'published' => (int) ($cntRow['pub_cnt'] ?? 0),
                'archived'  => (int) ($cntRow['arch_cnt'] ?? 0),
            ];
            $res['config'] = $cfg;
        }

        itChannelJson(200, $res);
    }

    if ($method === 'POST') {
        $action = trim((string) ($body['action'] ?? ($_GET['action'] ?? 'ingest')));
        $isAdmin = !empty($_SESSION['admin_id']) && (($_SESSION['admin_role'] ?? '') === 'admin');
        $providedKey = extractItChannelKeyFromRequest($body);
        $validKey = !empty($cfg['enabled']) && $providedKey !== '' && hash_equals((string) $cfg['webhook_key'], $providedKey);

        if ($action === 'ingest' || $action === '') {
            if (!$validKey && !$isAdmin) {
                itChannelJson(401, [
                    'success' => false,
                    'error'   => 'Kênh tiếp nhận tin CNTT yêu cầu khóa xác thực X-IT-Channel-Key hợp lệ hoặc quyền Quản trị viên.',
                ]);
            }

            $actorId   = $isAdmin ? (int) $_SESSION['admin_id'] : null;
            $actorName = $isAdmin ? (string) ($_SESSION['admin_name'] ?? 'Admin') : (string) ($body['source_name'] ?? 'Bộ phận CNTT UTH');

            // Mặc định tự động công bố & áp dụng ngay (không chờ Admin duyệt); chỉ lưu nháp khi caller gửi rõ auto_publish = false
            $explicitAutoPub = array_key_exists('auto_publish', $body)
                ? filter_var($body['auto_publish'], FILTER_VALIDATE_BOOLEAN)
                : true;

            $ingest = $explicitAutoPub
                ? submitAndAutoPublishItAnnouncement($pdo, $body, $actorId, $actorName)
                : ingestItChannelAnnouncement($pdo, $body, $actorId, $actorName);
            if (!$ingest['ok']) {
                itChannelJson(422, ['success' => false, 'error' => $ingest['error'] ?? 'Dữ liệu không hợp lệ.']);
            }

            $respPayload = [
                'success'               => true,
                'announcement_id'       => $ingest['id'],
                'status'                => $ingest['status'],
                'published_to_students' => $ingest['published_to_students'],
                'deduplicated'          => $ingest['deduplicated'],
                'message'               => $explicitAutoPub
                    ? "Đã tiếp nhận và tự động công bố thông báo [#{$ingest['id']}] từ Bộ phận CNTT."
                    : "Đã tiếp nhận thông báo nháp [#{$ingest['id']}] từ Bộ phận CNTT.",
            ];
            foreach (['auto_action', 'incident_id', 'maintenance_id', 'maintenance_status', 'resolved_incidents', 'completed_maintenances', 'restored_services'] as $extraKey) {
                if (array_key_exists($extraKey, $ingest)) {
                    $respPayload[$extraKey] = $ingest[$extraKey];
                }
            }
            itChannelJson(201, $respPayload);
        }

        // Các thao tác quản trị (duyệt / lưu trữ / xóa / cấu hình) chỉ dành cho Admin
        if (!$isAdmin) {
            itChannelJson(403, ['success' => false, 'error' => 'Chỉ Quản trị viên (Admin) mới được phép thao tác quản lý kênh tin CNTT.']);
        }

        $adminId   = (int) $_SESSION['admin_id'];
        $adminName = (string) ($_SESSION['admin_name'] ?? 'Admin');

        if ($action === 'update_status') {
            $aid = (int) ($body['announcement_id'] ?? $body['id'] ?? 0);
            $newStatus = trim((string) ($body['status'] ?? ''));
            if ($aid <= 0 || !in_array($newStatus, ['new', 'published', 'archived', 'delete'], true)) {
                itChannelJson(422, ['success' => false, 'error' => 'Thiếu ID thông báo hoặc trạng thái không hợp lệ.']);
            }

            if ($newStatus === 'delete') {
                $del = $pdo->prepare('DELETE FROM it_channel_announcements WHERE id = :id');
                $del->execute([':id' => $aid]);
                itChannelJson(200, ['success' => true, 'message' => "Đã xóa thông báo CNTT #{$aid}."]);
            }

            $pubFlag = $newStatus === 'published' ? 1 : 0;
            $up = $pdo->prepare(
                'UPDATE it_channel_announcements
                 SET status = :st, published_to_students = :pub, processed_by = :pby, updated_at = NOW()
                 WHERE id = :id'
            );
            $up->execute([
                ':st'  => $newStatus,
                ':pub' => $pubFlag,
                ':pby' => $adminId,
                ':id'  => $aid,
            ]);
            itChannelJson(200, [
                'success' => true,
                'message' => $newStatus === 'published'
                    ? "Đã duyệt và hiển thị thông báo #{$aid} tới sinh viên."
                    : "Đã cập nhật trạng thái thông báo #{$aid}.",
            ]);
        }

        if ($action === 'publish_incident') {
            $aid = (int) ($body['announcement_id'] ?? $body['id'] ?? 0);
            $res = publishIncidentFromItAnnouncement($pdo, $aid, $adminId, $adminName, $body);
            if (!$res['ok']) {
                itChannelJson(422, ['success' => false, 'error' => $res['error'] ?? 'Không thể công bố sự cố.']);
            }
            itChannelJson(200, [
                'success'     => true,
                'incident_id' => $res['incident_id'],
                'message'     => "Đã công bố Sự cố #{$res['incident_id']} từ thông báo Phòng ban IT #{$aid}.",
            ]);
        }

        if ($action === 'schedule_maintenance') {
            $aid = (int) ($body['announcement_id'] ?? $body['id'] ?? 0);
            $res = scheduleMaintenanceFromItAnnouncement($pdo, $aid, $adminId, $adminName, $body);
            if (!$res['ok']) {
                itChannelJson(422, ['success' => false, 'error' => $res['error'] ?? 'Không thể lên lịch bảo trì.']);
            }
            itChannelJson(200, [
                'success'        => true,
                'maintenance_id' => $res['maintenance_id'],
                'message'        => "Đã tạo Lịch bảo trì #{$res['maintenance_id']} từ thông báo Phòng ban IT #{$aid}.",
            ]);
        }

        if ($action === 'restore_normal') {
            $aid = (int) ($body['announcement_id'] ?? $body['id'] ?? 0);
            $res = restoreNormalFromItAnnouncement($pdo, $aid, $adminId, $adminName, $body);
            if (!$res['ok']) {
                itChannelJson(422, ['success' => false, 'error' => $res['error'] ?? 'Không thể khôi phục bình thường.']);
            }
            itChannelJson(200, [
                'success'                => true,
                'resolved_incidents'     => $res['resolved_incidents'],
                'completed_maintenances' => $res['completed_maintenances'],
                'restored_services'      => $res['restored_services'],
                'message'                => "Đã đóng {$res['resolved_incidents']} sự cố, hoàn tất {$res['completed_maintenances']} lịch bảo trì và khôi phục {$res['restored_services']} dịch vụ về Hoạt động tốt.",
            ]);
        }

        if ($action === 'update_config') {
            $newCfg = [
                'enabled'              => isset($body['enabled']) ? (bool) $body['enabled'] : $cfg['enabled'],
                'auto_publish_trusted' => isset($body['auto_publish_trusted']) ? (bool) $body['auto_publish_trusted'] : $cfg['auto_publish_trusted'],
                'webhook_key'          => !empty($body['regenerate_key']) ? bin2hex(random_bytes(16)) : $cfg['webhook_key'],
            ];
            $saved = saveItChannelConfig($pdo, $newCfg, $adminId);
            itChannelJson(200, [
                'success' => true,
                'config'  => $saved,
                'message' => 'Đã cập nhật cấu hình Kênh tiếp nhận thông báo Bộ phận CNTT.',
            ]);
        }

        itChannelJson(400, ['success' => false, 'error' => "Hành động không hợp lệ: {$action}"]);
    }

    itChannelJson(405, ['success' => false, 'error' => 'Phương thức HTTP không được hỗ trợ.']);
} catch (Throwable $e) {
    error_log('[IT Channel API Error] ' . $e->getMessage());
    itChannelJson(500, ['success' => false, 'error' => 'Lỗi máy chủ khi xử lý kênh thông báo Bộ phận CNTT.']);
}
