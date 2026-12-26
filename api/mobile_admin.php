<?php
/**
 * UTH STATUS – Mobile Native Admin Management REST API
 * File: api/mobile_admin.php
 *
 * Bảo vệ: Yêu cầu Bearer Token (hoặc Session) của tài khoản có role = 'admin'.
 */

declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json; charset=UTF-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Auth-Token');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/mobile_auth.php';
require_once __DIR__ . '/../config/service_status.php';
require_once __DIR__ . '/../config/maintenance_lock.php';

function mobileAdminJson(int $code, array $payload): never
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

function logMobileAdminAction(PDO $pdo, int $userId, string $username, string $action, string $targetType, ?int $targetId, string $details): void
{
    try {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        $stmt = $pdo->prepare(
            'INSERT INTO activity_logs (user_id, username, action, target_type, target_id, details, ip_address, created_at)
             VALUES (:uid, :uname, :act, :tt, :tid, :det, :ip, NOW())'
        );
        $stmt->execute([
            ':uid'   => $userId,
            ':uname' => mb_substr($username !== '' ? $username : 'Admin', 0, 80),
            ':act'   => $action,
            ':tt'    => $targetType,
            ':tid'   => $targetId,
            ':det'   => $details,
            ':ip'    => substr((string) $ip, 0, 45),
        ]);
    } catch (Throwable $e) {
        error_log('[Mobile Admin Log Error] ' . $e->getMessage());
    }
}

$rawInput = file_get_contents('php://input');
$jsonBody = is_string($rawInput) && $rawInput !== '' ? json_decode($rawInput, true) : null;
$body     = is_array($jsonBody) ? $jsonBody : $_POST;

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$action = trim((string) ($_GET['action'] ?? ($body['action'] ?? 'dashboard')));

try {
    $pdo = Database::getInstance();
    $pdo->exec('SET NAMES utf8mb4');

    purgeExpiredStudentAccounts($pdo);
    authenticateBearerToken($pdo);

    if (empty($_SESSION['admin_id'])) {
        mobileAdminJson(401, ['success' => false, 'error' => 'Vui lòng đăng nhập tài khoản Quản trị viên.']);
    }

    if (($_SESSION['admin_role'] ?? '') !== 'admin') {
        mobileAdminJson(403, ['success' => false, 'error' => 'Chỉ Quản trị viên (Admin) mới có quyền truy cập API này.']);
    }

    $adminId   = (int) $_SESSION['admin_id'];
    $adminName = (string) ($_SESSION['admin_username'] ?? $_SESSION['admin_name'] ?? 'admin');

    if ($method === 'GET') {
        if ($action === 'dashboard' || $action === '') {
            $metrics   = getSystemMetrics($pdo);
            $lockState = getActiveMaintenanceLockState($pdo);

            $stmtGroups = $pdo->query('SELECT id, name, description, sort_order FROM service_groups ORDER BY sort_order ASC, id ASC');
            $groups = $stmtGroups->fetchAll(PDO::FETCH_ASSOC);

            $stmtServices = $pdo->query(
                'SELECT s.id, s.group_id, s.name, s.description, s.icon, s.status, s.sort_order, s.updated_at,
                        g.name AS group_name
                 FROM services s
                 LEFT JOIN service_groups g ON g.id = s.group_id
                 ORDER BY s.sort_order ASC, s.id ASC'
            );
            $services = $stmtServices->fetchAll(PDO::FETCH_ASSOC);

            $stmtInc = $pdo->query(
                "SELECT i.id, i.title, i.severity, i.status, i.started_at, i.resolved_at, i.updated_at,
                        GROUP_CONCAT(DISTINCT s.name ORDER BY s.name SEPARATOR ', ') AS affected_services,
                        (SELECT u.message FROM incident_updates u WHERE u.incident_id = i.id ORDER BY u.created_at DESC, u.id DESC LIMIT 1) AS latest_update
                 FROM incidents i
                 LEFT JOIN incident_services isc ON isc.incident_id = i.id
                 LEFT JOIN services s ON s.id = isc.service_id
                 GROUP BY i.id
                 ORDER BY (i.status <> 'resolved') DESC, i.started_at DESC
                 LIMIT 30"
            );
            $incidents = $stmtInc->fetchAll(PDO::FETCH_ASSOC);

            $stmtMaint = $pdo->query(
                "SELECT m.id, m.title, m.description, m.status, m.scheduled_at, m.expected_end, m.updated_at,
                        GROUP_CONCAT(DISTINCT s.name ORDER BY s.name SEPARATOR ', ') AS affected_services
                 FROM maintenances m
                 LEFT JOIN maintenance_services ms ON ms.maintenance_id = m.id
                 LEFT JOIN services s ON s.id = ms.service_id
                 GROUP BY m.id
                 ORDER BY FIELD(m.status, 'in_progress', 'scheduled', 'completed', 'cancelled'), m.scheduled_at DESC
                 LIMIT 30"
            );
            $maintenances = $stmtMaint->fetchAll(PDO::FETCH_ASSOC);

            $fifoPending = (int) $pdo->query("SELECT COUNT(*) FROM incident_reports WHERE status NOT IN ('resolved', 'rejected')")->fetchColumn();
            $usersCount  = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
            $subsCount   = (int) $pdo->query('SELECT COUNT(*) FROM subscriptions WHERE verified = 1')->fetchColumn();

            mobileAdminJson(200, [
                'success' => true,
                'metrics' => [
                    'total_services'             => (int) ($metrics['total_services'] ?? count($services)),
                    'operational_count'          => (int) ($metrics['operational_count'] ?? 0),
                    'outage_count'               => (int) ($metrics['outage_count'] ?? 0),
                    'degraded_count'             => (int) ($metrics['degraded_count'] ?? 0),
                    'maintenance_services_count' => (int) ($metrics['maintenance_services_count'] ?? 0),
                    'effective_active_incidents' => (int) ($metrics['effective_active_incidents'] ?? 0),
                    'avg_uptime_90d'             => (float) ($metrics['avg_uptime_90d'] ?? 100.0),
                    'fifo_pending_count'         => $fifoPending,
                    'users_count'                => $usersCount,
                    'verified_subs_count'        => $subsCount,
                ],
                'maintenance_lock' => [
                    'locked'                   => !empty($lockState['locked']),
                    'reason'                   => (string) ($lockState['reason'] ?? 'none'),
                    'manual_lock'              => !empty($lockState['manual_lock']),
                    'auto_lock_on_in_progress' => !empty($lockState['auto_lock_on_in_progress']),
                    'headline'                 => (string) ($lockState['headline'] ?? ''),
                    'message'                  => (string) ($lockState['message'] ?? ''),
                    'expected_end'             => $lockState['expected_end'] ?? null,
                ],
                'groups'       => $groups,
                'services'     => $services,
                'incidents'    => $incidents,
                'maintenances' => $maintenances,
            ]);
        }

        mobileAdminJson(400, ['success' => false, 'error' => 'Hành động GET không hợp lệ.']);
    }

    if ($method !== 'POST') {
        mobileAdminJson(405, ['success' => false, 'error' => 'Phương thức không được hỗ trợ.']);
    }

    if ($action === 'update_service_status') {
        $serviceId = (int) ($body['service_id'] ?? 0);
        $status    = trim((string) ($body['status'] ?? ''));
        $note      = trim((string) ($body['note'] ?? 'Cập nhật từ ứng dụng di động Admin'));
        $allowed   = ['operational', 'degraded', 'partial_outage', 'major_outage', 'maintenance'];

        if ($serviceId <= 0 || !in_array($status, $allowed, true)) {
            mobileAdminJson(422, ['success' => false, 'error' => 'Mã dịch vụ hoặc trạng thái mới không hợp lệ.']);
        }

        $chk = $pdo->prepare('SELECT id, name FROM services WHERE id = :id LIMIT 1');
        $chk->execute([':id' => $serviceId]);
        $svc = $chk->fetch(PDO::FETCH_ASSOC);
        if (!$svc) {
            mobileAdminJson(404, ['success' => false, 'error' => 'Không tìm thấy dịch vụ cần cập nhật.']);
        }

        reconcileServiceStatus($pdo, $serviceId, $adminId, $note, $status, true);
        logMobileAdminAction($pdo, $adminId, $adminName, 'update_service', 'service', $serviceId, "Cập nhật trạng thái dịch vụ '{$svc['name']}' sang [{$status}] qua Android App");

        mobileAdminJson(200, [
            'success'    => true,
            'service_id' => $serviceId,
            'status'     => $status,
            'message'    => "Đã cập nhật '{$svc['name']}' sang trạng thái [{$status}].",
        ]);
    }

    if ($action === 'toggle_master_lock') {
        $rawLocked     = $body['locked'] ?? false;
        $locked        = filter_var($rawLocked, FILTER_VALIDATE_BOOLEAN);
        $customMessage = array_key_exists('custom_message', $body) ? trim((string) $body['custom_message']) : null;

        $currentSettings = getMaintenanceLockSettings($pdo);
        $newSettings = [
            'manual_lock'              => $locked,
            'auto_lock_on_in_progress' => false,
            'maintenance_id'           => null,
            'scheduled_start'          => $locked ? ($currentSettings['scheduled_start'] ?? null) : null,
            'scheduled_end'            => $locked ? ($currentSettings['scheduled_end'] ?? null) : null,
            'custom_message'           => $customMessage !== null ? $customMessage : ($currentSettings['custom_message'] ?? ''),
        ];
        saveMaintenanceLockSettings($pdo, $newSettings, $adminId);
        $updatedLockState = getActiveMaintenanceLockState($pdo);

        logMobileAdminAction(
            $pdo,
            $adminId,
            $adminName,
            'maintenance_lock_toggle',
            'site_settings',
            null,
            ($locked ? 'BẬT' : 'TẮT') . ' Khóa bảo trì tổng cổng Sinh viên qua Android App'
        );

        mobileAdminJson(200, [
            'success'          => true,
            'message'          => $locked ? 'Đã BẬT khóa bảo trì cổng Sinh viên.' : 'Đã MỞ KHÓA hệ thống trở lại bình thường.',
            'maintenance_lock' => [
                'locked'                   => !empty($updatedLockState['locked']),
                'reason'                   => (string) ($updatedLockState['reason'] ?? 'none'),
                'manual_lock'              => !empty($updatedLockState['manual_lock']),
                'auto_lock_on_in_progress' => !empty($updatedLockState['auto_lock_on_in_progress']),
                'headline'                 => (string) ($updatedLockState['headline'] ?? ''),
                'message'                  => (string) ($updatedLockState['message'] ?? ''),
                'expected_end'             => $updatedLockState['expected_end'] ?? null,
            ],
        ]);
    }

    if ($action === 'create_incident') {
        $title      = trim((string) ($body['title'] ?? ''));
        $severity   = trim((string) ($body['severity'] ?? 'minor'));
        $status     = trim((string) ($body['status'] ?? 'investigating'));
        $message    = trim((string) ($body['message'] ?? ''));
        $serviceIds = $body['service_ids'] ?? [];
        if (!is_array($serviceIds)) {
            $serviceIds = [];
        }

        $allowedSev = ['minor', 'major', 'critical'];
        $allowedSt  = ['investigating', 'identified', 'monitoring', 'resolved'];
        if ($title === '' || !in_array($severity, $allowedSev, true) || !in_array($status, $allowedSt, true)) {
            mobileAdminJson(422, ['success' => false, 'error' => 'Vui lòng nhập tiêu đề sự cố, mức độ và trạng thái hợp lệ.']);
        }
        if ($message === '') {
            $message = 'Đội ngũ CNTT đã ghi nhận sự cố và đang tiến hành kiểm tra xử lý.';
        }

        $pdo->beginTransaction();
        try {
            $ins = $pdo->prepare(
                'INSERT INTO incidents (title, severity, status, started_at, resolved_at, created_by, created_at, updated_at)
                 VALUES (:t, :sev, :st, NOW(), ' . ($status === 'resolved' ? 'NOW()' : 'NULL') . ', :cb, NOW(), NOW())'
            );
            $ins->execute([':t' => $title, ':sev' => $severity, ':st' => $status, ':cb' => $adminId]);
            $incidentId = (int) $pdo->lastInsertId();

            $updStmt = $pdo->prepare(
                'INSERT INTO incident_updates (incident_id, status, message, created_by, created_at)
                 VALUES (:iid, :st, :msg, :cb, NOW())'
            );
            $updStmt->execute([':iid' => $incidentId, ':st' => $status, ':msg' => $message, ':cb' => $adminId]);

            $cleanIds = array_values(array_unique(array_filter(array_map('intval', $serviceIds), static fn($v) => $v > 0)));
            if (!empty($cleanIds)) {
                $linkStmt = $pdo->prepare('INSERT IGNORE INTO incident_services (incident_id, service_id) VALUES (:iid, :sid)');
                foreach ($cleanIds as $sid) {
                    $linkStmt->execute([':iid' => $incidentId, ':sid' => $sid]);
                    reconcileServiceStatus($pdo, $sid, $adminId, "Công bố sự cố #{$incidentId}: {$title}");
                }
            }

            $pdo->commit();
            logMobileAdminAction($pdo, $adminId, $adminName, 'create_incident', 'incident', $incidentId, "Công bố sự cố #{$incidentId}: {$title} qua Android App");

            mobileAdminJson(201, [
                'success'     => true,
                'incident_id' => $incidentId,
                'message'     => "Đã công bố sự cố #{$incidentId} thành công.",
            ]);
        } catch (Throwable $txErr) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $txErr;
        }
    }

    if ($action === 'update_incident') {
        $incidentId = (int) ($body['incident_id'] ?? 0);
        $status     = trim((string) ($body['status'] ?? ''));
        $message    = trim((string) ($body['message'] ?? ''));
        $allowedSt  = ['investigating', 'identified', 'monitoring', 'resolved'];

        if ($incidentId <= 0 || !in_array($status, $allowedSt, true)) {
            mobileAdminJson(422, ['success' => false, 'error' => 'Mã sự cố hoặc trạng thái cập nhật không hợp lệ.']);
        }
        if ($message === '') {
            $message = $status === 'resolved'
                ? 'Sự cố đã được khắc phục hoàn toàn và các dịch vụ hoạt động ổn định.'
                : "Cập nhật trạng thái sự cố sang [{$status}].";
        }

        $chk = $pdo->prepare('SELECT id, title FROM incidents WHERE id = :id LIMIT 1');
        $chk->execute([':id' => $incidentId]);
        $inc = $chk->fetch(PDO::FETCH_ASSOC);
        if (!$inc) {
            mobileAdminJson(404, ['success' => false, 'error' => 'Không tìm thấy sự cố cần cập nhật.']);
        }

        $pdo->beginTransaction();
        try {
            $upd = $pdo->prepare(
                'UPDATE incidents
                 SET status = :st,
                     resolved_at = CASE WHEN :st_res = "resolved" THEN COALESCE(resolved_at, NOW()) ELSE NULL END,
                     updated_at = NOW()
                 WHERE id = :id'
            );
            $upd->execute([':st' => $status, ':st_res' => $status, ':id' => $incidentId]);

            $insUpd = $pdo->prepare(
                'INSERT INTO incident_updates (incident_id, status, message, created_by, created_at)
                 VALUES (:iid, :st, :msg, :cb, NOW())'
            );
            $insUpd->execute([':iid' => $incidentId, ':st' => $status, ':msg' => $message, ':cb' => $adminId]);

            $svcStmt = $pdo->prepare('SELECT service_id FROM incident_services WHERE incident_id = :iid');
            $svcStmt->execute([':iid' => $incidentId]);
            foreach ($svcStmt->fetchAll(PDO::FETCH_COLUMN) as $sid) {
                reconcileServiceStatus($pdo, (int) $sid, $adminId, "Cập nhật sự cố #{$incidentId} -> {$status}");
            }

            $pdo->commit();
            logMobileAdminAction($pdo, $adminId, $adminName, 'update_incident', 'incident', $incidentId, "Cập nhật sự cố #{$incidentId} sang [{$status}] qua Android App");

            mobileAdminJson(200, [
                'success' => true,
                'message' => "Đã cập nhật sự cố #{$incidentId} sang [{$status}].",
            ]);
        } catch (Throwable $txErr) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $txErr;
        }
    }

    if ($action === 'create_maintenance') {
        $title       = trim((string) ($body['title'] ?? ''));
        $description = trim((string) ($body['description'] ?? ''));
        $status      = trim((string) ($body['status'] ?? 'scheduled'));
        $scheduledAt = trim((string) ($body['scheduled_at'] ?? date('Y-m-d H:i:s', time() + 3600)));
        $expectedEnd = trim((string) ($body['expected_end'] ?? date('Y-m-d H:i:s', time() + 7200)));
        $serviceIds  = $body['service_ids'] ?? [];
        if (!is_array($serviceIds)) {
            $serviceIds = [];
        }

        if ($title === '' || !in_array($status, ['scheduled', 'in_progress'], true)) {
            mobileAdminJson(422, ['success' => false, 'error' => 'Tiêu đề hoặc trạng thái lịch bảo trì không hợp lệ.']);
        }

        $pdo->beginTransaction();
        try {
            $ins = $pdo->prepare(
                'INSERT INTO maintenances (title, description, status, scheduled_at, expected_end, created_by, created_at, updated_at)
                 VALUES (:t, :d, :st, :sa, :ee, :cb, NOW(), NOW())'
            );
            $ins->execute([
                ':t'  => $title,
                ':d'  => $description !== '' ? $description : 'Bảo trì nâng cấp định kỳ hệ thống UTH.',
                ':st' => $status,
                ':sa' => $scheduledAt,
                ':ee' => $expectedEnd,
                ':cb' => $adminId,
            ]);
            $maintId = (int) $pdo->lastInsertId();

            $cleanIds = array_values(array_unique(array_filter(array_map('intval', $serviceIds), static fn($v) => $v > 0)));
            if (!empty($cleanIds)) {
                $linkStmt = $pdo->prepare('INSERT IGNORE INTO maintenance_services (maintenance_id, service_id) VALUES (:mid, :sid)');
                foreach ($cleanIds as $sid) {
                    $linkStmt->execute([':mid' => $maintId, ':sid' => $sid]);
                    if ($status === 'in_progress') {
                        reconcileServiceStatus($pdo, $sid, $adminId, "Bắt đầu bảo trì #{$maintId}: {$title}");
                    }
                }
            }

            $pdo->commit();
            logMobileAdminAction($pdo, $adminId, $adminName, 'create_maintenance', 'maintenance', $maintId, "Tạo lịch bảo trì #{$maintId}: {$title} qua Android App");

            mobileAdminJson(201, [
                'success'        => true,
                'maintenance_id' => $maintId,
                'message'        => "Đã tạo lịch bảo trì #{$maintId} thành công.",
            ]);
        } catch (Throwable $txErr) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $txErr;
        }
    }

    if ($action === 'update_maintenance_status') {
        $maintId   = (int) ($body['maintenance_id'] ?? 0);
        $status    = trim((string) ($body['status'] ?? ''));
        $allowedSt = ['scheduled', 'in_progress', 'completed', 'cancelled'];

        if ($maintId <= 0 || !in_array($status, $allowedSt, true)) {
            mobileAdminJson(422, ['success' => false, 'error' => 'Mã lịch bảo trì hoặc trạng thái mới không hợp lệ.']);
        }

        $chk = $pdo->prepare('SELECT id, title FROM maintenances WHERE id = :id LIMIT 1');
        $chk->execute([':id' => $maintId]);
        $m = $chk->fetch(PDO::FETCH_ASSOC);
        if (!$m) {
            mobileAdminJson(404, ['success' => false, 'error' => 'Không tìm thấy lịch bảo trì.']);
        }

        $pdo->beginTransaction();
        try {
            $upd = $pdo->prepare('UPDATE maintenances SET status = :st, updated_at = NOW() WHERE id = :id');
            $upd->execute([':st' => $status, ':id' => $maintId]);

            $svcStmt = $pdo->prepare('SELECT service_id FROM maintenance_services WHERE maintenance_id = :mid');
            $svcStmt->execute([':mid' => $maintId]);
            foreach ($svcStmt->fetchAll(PDO::FETCH_COLUMN) as $sid) {
                reconcileServiceStatus($pdo, (int) $sid, $adminId, "Cập nhật lịch bảo trì #{$maintId} -> {$status}");
            }

            $pdo->commit();
            logMobileAdminAction($pdo, $adminId, $adminName, 'update_maintenance', 'maintenance', $maintId, "Chuyển lịch bảo trì #{$maintId} sang [{$status}] qua Android App");

            mobileAdminJson(200, [
                'success' => true,
                'message' => "Đã chuyển lịch bảo trì #{$maintId} sang [{$status}].",
            ]);
        } catch (Throwable $txErr) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $txErr;
        }
    }

    if ($action === 'delete_fifo_report') {
        $reportId = (int) ($body['report_id'] ?? 0);
        if ($reportId <= 0) {
            mobileAdminJson(422, ['success' => false, 'error' => 'Mã báo cáo sự cố FIFO không hợp lệ.']);
        }

        $chk = $pdo->prepare('SELECT id, title FROM incident_reports WHERE id = :id LIMIT 1');
        $chk->execute([':id' => $reportId]);
        $rep = $chk->fetch(PDO::FETCH_ASSOC);
        if (!$rep) {
            mobileAdminJson(404, ['success' => false, 'error' => 'Không tìm thấy báo cáo sự cố FIFO cần xóa.']);
        }

        $del = $pdo->prepare('DELETE FROM incident_reports WHERE id = :id');
        $del->execute([':id' => $reportId]);

        logMobileAdminAction($pdo, $adminId, $adminName, 'delete_incident_fifo', 'incident_report', $reportId, "Xóa báo cáo sự cố FIFO #{$reportId} ({$rep['title']}) qua Android App");

        mobileAdminJson(200, [
            'success' => true,
            'message' => "Đã xóa báo cáo sự cố FIFO #{$reportId} khỏi hàng đợi.",
        ]);
    }

    mobileAdminJson(400, ['success' => false, 'error' => 'Hành động POST không hợp lệ.']);
} catch (Throwable $e) {
    error_log('[API/mobile_admin] ' . $e->getMessage());
    mobileAdminJson(500, ['success' => false, 'error' => 'Lỗi máy chủ nội bộ: ' . $e->getMessage()]);
}
