<?php


declare(strict_types=1);
session_start();
header('Content-Type: text/html; charset=UTF-8');

// ── 1. Authentication Check ──────────────────────────────────
if (!isset($_SESSION['admin_id'])) {
    header('Location: login.php');
    exit;
}

// Chặn tài khoản Phòng ban IT / Sinh viên vào trang Quản trị tổng:
if (($_SESSION['admin_role'] ?? '') === 'it_staff') {
    header('Location: ../it_notify.php');
    exit;
}
if (($_SESSION['admin_role'] ?? '') !== 'admin') {
    header('Location: ../index.php');
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && !empty($_SERVER['REQUEST_URI'])) {
    $reqPath = (string) (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '');
    if (preg_match('#/admin$#', $reqPath)) {
        $reqQuery = (string) (parse_url($_SERVER['REQUEST_URI'], PHP_URL_QUERY) ?? '');
        header('Location: ' . $reqPath . '/index.php' . ($reqQuery !== '' ? '?' . $reqQuery : ''));
        exit;
    }
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/permissions.php';
require_once __DIR__ . '/../config/service_status.php';
require_once __DIR__ . '/../api/health_check_runner.php';
require_once __DIR__ . '/../config/notifier.php';
require_once __DIR__ . '/../config/mailer.php';
require_once __DIR__ . '/../config/smtp_mailer.php';
require_once __DIR__ . '/../config/maintenance_lock.php';
require_once __DIR__ . '/../config/account_expiry.php';
require_once __DIR__ . '/../config/incident_media.php';
require_once __DIR__ . '/../config/incident_dedup.php';
require_once __DIR__ . '/../config/incident_meta.php';
require_once __DIR__ . '/../config/it_channel.php';

$pdo = Database::getInstance();
$pdo->exec("SET NAMES utf8mb4");
ensureUsersExpiryColumn($pdo);
ensureIncidentReportScreenshotColumn($pdo);
ensureItChannelAnnouncementsTable($pdo);
ensureItStaffRoleAndDefaultAccount($pdo);
purgeExpiredStudentAccounts($pdo);
syncScheduledMaintenanceStatuses($pdo);

$adminId   = (int) $_SESSION['admin_id'];
$adminName = $_SESSION['admin_name'] ?? 'Administrator';
$adminRole = $_SESSION['admin_role'] ?? 'admin'; // 'admin'

$accountStmt = $pdo->prepare('SELECT status FROM users WHERE id = :id LIMIT 1');
$accountStmt->execute([':id' => $adminId]);
$accountStatus = $accountStmt->fetchColumn();
if ($accountStatus !== 'active') {
    if ($accountStatus !== false) {
        logAction($pdo, $adminId, $adminName, 'locked_session_terminated', 'user', $adminId, 'Phiên bị kết thúc do tài khoản không còn hoạt động.');
        $pdo->prepare('UPDATE users SET remember_token = NULL WHERE id = :id')->execute([':id' => $adminId]);
    }

    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $sessionCookie = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $sessionCookie['path'],
            'domain' => $sessionCookie['domain'],
            'secure' => $sessionCookie['secure'],
            'httponly' => $sessionCookie['httponly'],
            'samesite' => $sessionCookie['samesite'] ?? 'Lax',
        ]);
    }
    if (!empty($_COOKIE['status_admin_remember'])) {
        $isSecure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (int) ($_SERVER['SERVER_PORT'] ?? 80) === 443;
        setcookie('status_admin_remember', '', [
            'expires' => time() - 3600,
            'path' => '/',
            'secure' => $isSecure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
    session_destroy();
    header('Location: login.php');
    exit;
}

// ──  CSRF Token Setup ──────────────────────────────────────
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

// ──  Helper Functions & Permissions ────────────────────────
function setFlash(string $type, string $message): void {
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

function verifyCsrf(): void {
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'] ?? '')) {
        setFlash('danger', 'Phiên làm việc không hợp lệ (CSRF Token mismatch). Vui lòng tải lại trang.');
        header('Location: index.php');
        exit;
    }
}


function logAction(PDO $pdo, int $userId, string $username, string $action, string $targetType, ?int $targetId, string $details): void {
    try {
        $ip = function_exists('getClientIpAddress') ? getClientIpAddress() : ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
        $stmt = $pdo->prepare(
            'INSERT INTO activity_logs (user_id, username, action, target_type, target_id, details, ip_address, created_at)
             VALUES (:uid, :uname, :action, :ttype, :tid, :details, :ip, NOW())'
        );
        $stmt->execute([
            ':uid'     => $userId,
            ':uname'   => $username,
            ':action'  => $action,
            ':ttype'   => $targetType,
            ':tid'     => $targetId,
            ':details' => $details,
            ':ip'      => $ip
        ]);
    } catch (Throwable $e) {
        error_log('[AuditLog Error] ' . $e->getMessage());
    }
}

/**
 * Fetch human-readable service names for a list of service IDs.
 *
 * @param array<int, int|string> $serviceIds
 * @return array<int, string>
 */
function fetchServiceNamesByIds(PDO $pdo, array $serviceIds): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $serviceIds), static fn(int $id): bool => $id > 0)));
    if ($ids === []) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT name FROM services WHERE id IN ({$placeholders}) ORDER BY sort_order ASC, id ASC");
    $stmt->execute($ids);
    return array_values(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
}

/**
 * Dispatch alert notifications after DB commit and return concise summary text.
 *
 * @param array<string, mixed> $payload
 */
function dispatchAdminNotification(
    PDO $pdo,
    int $adminId,
    string $adminName,
    string $eventType,
    string $targetType,
    int $targetId,
    array $payload
): string {
    $stats = notifyVerifiedSubscribers($pdo, $eventType, $payload);
    $summary = formatNotificationSummary($stats);
    if (($stats['total'] ?? 0) > 0) {
        logAction($pdo, $adminId, $adminName, 'dispatch_notifications', $targetType, $targetId, "[{$eventType}] {$summary}");
    }
    return $summary;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    verifyCsrf();
    $action = $_POST['action'] ?? '';

    // Phân quyền RBAC
    if (!canPerform($action, $adminRole)) {
        logAction($pdo, $adminId, $adminName, 'permission_denied', 'system', null, "Cố gắng thực hiện '{$action}' khi chỉ có quyền {$adminRole}");
        $roleMsg = 'Truy cập bị từ chối: Tài khoản của bạn không có quyền quản trị (Admin) để thực hiện thao tác này.';
        setFlash('danger', $roleMsg);
        header('Location: index.php');
        exit;
    }

    if (in_array($action, ['create_service', 'update_service', 'create_group', 'update_group'], true)) {
        $input = $_POST['sort_order'] ?? '';
        if ($input !== '' && (!is_string($input) || !ctype_digit($input) || (int) $input > 255)) {
            setFlash('danger', 'Thứ tự sắp xếp phải là số nguyên từ 0 đến 255.');
            $targetHash = str_ends_with($action, '_group') ? '#tab-groups' : '';
            header('Location: index.php' . $targetHash);
            exit;
        }
        $sortOrder = (int) $input;
    }

    try {
        switch ($action) {
            // ── ĐỔI TRẠNG THÁI NHANH DỊCH VỤ ─────────────────
            case 'quick_status':
                $serviceId = (int) ($_POST['service_id'] ?? 0);
                $newStatus = trim($_POST['status'] ?? '');
                $validStatuses = ['operational', 'degraded', 'partial_outage', 'major_outage', 'maintenance'];
                if ($serviceId > 0 && in_array($newStatus, $validStatuses, true)) {
                    $curStmt = $pdo->prepare('SELECT name, status FROM services WHERE id = :id');
                    $curStmt->execute([':id' => $serviceId]);
                    $svc = $curStmt->fetch();

                    if ($svc) {
                        $oldStatus = $svc['status'];
                        $statusChange = reconcileServiceStatus(
                            $pdo,
                            $serviceId,
                            $adminId,
                            'Quản trị viên đổi trạng thái trực tiếp trên Dashboard',
                            $newStatus,
                            true
                        );
                        $effectiveStatus = $statusChange['new_status'] ?? $oldStatus;
                        logAction($pdo, $adminId, $adminName, 'quick_status', 'service', $serviceId, "Đổi trạng thái dịch vụ '{$svc['name']}' từ '{$oldStatus}' sang '{$effectiveStatus}'");

                        $message = $effectiveStatus === $newStatus
                            ? "Đã đổi trạng thái dịch vụ \"{$svc['name']}\" sang [{$effectiveStatus}] thành công!"
                            : "Trạng thái dịch vụ \"{$svc['name']}\" vẫn là [{$effectiveStatus}] do còn sự cố hoặc bảo trì đang hoạt động.";
                        setFlash('success', $message);
                    }
                } else {
                    setFlash('danger', 'Dữ liệu trạng thái không hợp lệ.');
                }
                break;


            case 'create_service':
                $groupId     = (int) ($_POST['group_id'] ?? 0);
                $name        = trim($_POST['name'] ?? '');
                $description = trim($_POST['description'] ?? '');
                $icon        = trim($_POST['icon'] ?? 'fa-server');
                $status      = trim($_POST['status'] ?? 'operational');
                $validStatuses = ['operational', 'degraded', 'partial_outage', 'major_outage', 'maintenance'];
                $checkUrl    = trim($_POST['check_url'] ?? '');

                if ($name === '' || $groupId <= 0 || !in_array($status, $validStatuses, true)) {
                    setFlash('danger', 'Tên, nhóm hoặc trạng thái dịch vụ không hợp lệ.');
                } else {
                    $stmt = $pdo->prepare(
                        'INSERT INTO services (group_id, name, description, icon, status, sort_order, check_url, created_at, updated_at)
                         VALUES (:group_id, :name, :description, :icon, :status, :sort_order, :check_url, NOW(), NOW())'
                    );
                    $stmt->execute([
                        ':group_id'    => $groupId,
                        ':name'        => $name,
                        ':description' => $description,
                        ':icon'        => $icon ?: 'fa-server',
                        ':status'      => $status,
                        ':sort_order'  => $sortOrder,
                        ':check_url'   => $checkUrl ?: null,
                    ]);
                    $newId = (int) $pdo->lastInsertId();
                    logAction($pdo, $adminId, $adminName, 'create_service', 'service', $newId, "Tạo mới dịch vụ: {$name}");
                    setFlash('success', "Đã thêm dịch vụ \"{$name}\" thành công!");
                }
                break;

            // ── CẬP NHẬT DỊCH VỤ ─────────────────────────────
            case 'update_service':
                $serviceId   = (int) ($_POST['service_id'] ?? 0);
                $groupId     = (int) ($_POST['group_id'] ?? 0);
                $name        = trim($_POST['name'] ?? '');
                $description = trim($_POST['description'] ?? '');
                $icon        = trim($_POST['icon'] ?? 'fa-server');
                $status      = trim($_POST['status'] ?? 'operational');
                $validStatuses = ['operational', 'degraded', 'partial_outage', 'major_outage', 'maintenance'];
                $checkUrl    = trim($_POST['check_url'] ?? '');

                if ($serviceId <= 0 || $name === '' || $groupId <= 0 || !in_array($status, $validStatuses, true)) {
                    setFlash('danger', 'Thông tin dịch vụ không hợp lệ.');
                } else {
                    $curStmt = $pdo->prepare('SELECT status FROM services WHERE id = :id');
                    $curStmt->execute([':id' => $serviceId]);
                    $oldStatus = $curStmt->fetchColumn();
                    if ($oldStatus === false) {
                        throw new RuntimeException('Không tìm thấy dịch vụ cần cập nhật.');
                    }

                    $pdo->beginTransaction();
                    $stmt = $pdo->prepare(
                        'UPDATE services
                         SET group_id = :group_id, name = :name, description = :description,
                             icon = :icon, sort_order = :sort_order,
                             check_url = :check_url, updated_at = NOW()
                         WHERE id = :id'
                    );
                    $stmt->execute([
                        ':group_id'    => $groupId,
                        ':name'        => $name,
                        ':description' => $description,
                        ':icon'        => $icon ?: 'fa-server',
                        ':sort_order'  => $sortOrder,
                        ':check_url'   => $checkUrl ?: null,
                        ':id'          => $serviceId,
                    ]);

                    $statusChange = reconcileServiceStatus(
                        $pdo,
                        $serviceId,
                        $adminId,
                        'Cập nhật trạng thái khi chỉnh sửa dịch vụ',
                        $status,
                        true
                    );
                    $pdo->commit();
                    $effectiveStatus = $statusChange['new_status'] ?? $oldStatus;
                    logAction($pdo, $adminId, $adminName, 'update_service', 'service', $serviceId, "Cập nhật thông tin dịch vụ: {$name}; trạng thái {$oldStatus} -> {$effectiveStatus}");
                    $message = $effectiveStatus === $status
                        ? "Đã cập nhật dịch vụ #{$serviceId} thành công!"
                        : "Đã cập nhật thông tin dịch vụ #{$serviceId}; trạng thái vẫn là [{$effectiveStatus}] do còn sự cố hoặc bảo trì đang hoạt động.";
                    setFlash('success', $message);
                }
                break;

            // ── XÓA DỊCH VỤ ──────────────────────────────────
            case 'delete_service':
                $serviceId = (int) ($_POST['service_id'] ?? 0);
                if ($serviceId > 0) {
                    $stmtName = $pdo->prepare('SELECT name FROM services WHERE id = :id');
                    $stmtName->execute([':id' => $serviceId]);
                    $sname = $stmtName->fetchColumn() ?: "#{$serviceId}";

                    $stmt = $pdo->prepare('DELETE FROM services WHERE id = :id');
                    $stmt->execute([':id' => $serviceId]);

                    logAction($pdo, $adminId, $adminName, 'delete_service', 'service', $serviceId, "Xóa dịch vụ: {$sname}");
                    setFlash('success', "Đã xóa dịch vụ \"{$sname}\".");
                }
                break;

            // ── THÊM NHÓM DỊCH VỤ ────────────────────────────
            case 'create_group':
                $name        = trim($_POST['name'] ?? '');
                $description = trim($_POST['description'] ?? '');

                if ($name === '') {
                    setFlash('danger', 'Tên nhóm dịch vụ không được để trống.');
                } else {
                    $stmt = $pdo->prepare(
                        'INSERT INTO service_groups (name, description, sort_order, created_at)
                         VALUES (:name, :description, :sort_order, NOW())'
                    );
                    $stmt->execute([
                        ':name'        => $name,
                        ':description' => $description,
                        ':sort_order'  => $sortOrder,
                    ]);
                    $newGid = (int)$pdo->lastInsertId();
                    logAction($pdo, $adminId, $adminName, 'create_group', 'group', $newGid, "Tạo nhóm dịch vụ: {$name}");
                    setFlash('success', "Đã tạo nhóm dịch vụ \"{$name}\"!");
                }
                break;

            // ── CẬP NHẬT NHÓM DỊCH VỤ ───────────────────────
            case 'update_group':
                $groupId     = (int) ($_POST['group_id'] ?? 0);
                $name        = trim($_POST['name'] ?? '');
                $description = trim($_POST['description'] ?? '');

                if ($groupId <= 0 || $name === '') {
                    setFlash('danger', 'Thông tin nhóm dịch vụ không hợp lệ.');
                } else {
                    $stmt = $pdo->prepare(
                        'UPDATE service_groups
                         SET name = :name, description = :description, sort_order = :sort_order
                         WHERE id = :id'
                    );
                    $stmt->execute([
                        ':name'        => $name,
                        ':description' => $description,
                        ':sort_order'  => $sortOrder,
                        ':id'          => $groupId,
                    ]);
                    logAction($pdo, $adminId, $adminName, 'update_group', 'group', $groupId, "Cập nhật nhóm dịch vụ #{$groupId}: {$name}");
                    setFlash('success', "Đã cập nhật nhóm dịch vụ \"{$name}\" thành công!");
                }
                break;

            // ── XÓA NHÓM DỊCH VỤ ────────────────────────────
            case 'delete_group':
                $groupId = (int) ($_POST['group_id'] ?? 0);
                if ($groupId > 0) {
                    $stmtName = $pdo->prepare('SELECT name FROM service_groups WHERE id = :id');
                    $stmtName->execute([':id' => $groupId]);
                    $gname = $stmtName->fetchColumn() ?: "#{$groupId}";

                    $stmt = $pdo->prepare('DELETE FROM service_groups WHERE id = :id');
                    $stmt->execute([':id' => $groupId]);

                    logAction($pdo, $adminId, $adminName, 'delete_group', 'group', $groupId, "Xóa nhóm dịch vụ: {$gname}");
                    setFlash('success', "Đã xóa nhóm \"{$gname}\" và các dịch vụ thuộc nhóm.");
                }
                break;

            // ── TẠO SỰ CỐ MỚI (TỰ ĐỘNG CHUYỂN TRẠNG THÁI DỊCH VỤ) ─
            case 'create_incident':
                $title        = trim($_POST['title'] ?? '');
                $severity     = trim($_POST['severity'] ?? 'minor');
                $status       = trim($_POST['status'] ?? 'investigating');
                $message      = trim($_POST['message'] ?? '');
                $serviceIds   = $_POST['service_ids'] ?? [];
                $serviceIds   = is_array($serviceIds)
                    ? array_values(array_unique(array_filter(array_map('intval', $serviceIds), static fn(int $id): bool => $id > 0)))
                    : [];
                $validSeverities = ['minor', 'major', 'critical'];
                $validIncidentStatuses = ['investigating', 'identified', 'monitoring'];

                if (
                    $title === '' ||
                    $serviceIds === [] ||
                    $message === '' ||
                    !in_array($severity, $validSeverities, true) ||
                    !in_array($status, $validIncidentStatuses, true)
                ) {
                    setFlash('danger', 'Vui lòng nhập tiêu đề, chọn ít nhất 1 dịch vụ bị ảnh hưởng và thông điệp ban đầu.');
                } else {
                    $etaAt = parseOptionalEtaDatetime((string) ($_POST['expected_resolved_at'] ?? ''));
                    $workaround = sanitizeWorkaroundNote((string) ($_POST['workaround_note'] ?? ''));
                    $hasEtaCols = ensureIncidentEtaWorkaroundColumns($pdo);
                    $pdo->beginTransaction();

                    if ($hasEtaCols) {
                        $stmtInc = $pdo->prepare(
                            'INSERT INTO incidents (title, severity, status, started_at, expected_resolved_at, workaround_note, created_by, created_at, updated_at)
                             VALUES (:title, :severity, :status, NOW(), :eta_at, :workaround, :created_by, NOW(), NOW())'
                        );
                        $stmtInc->execute([
                            ':title'      => $title,
                            ':severity'   => $severity,
                            ':status'     => $status,
                            ':eta_at'     => $etaAt,
                            ':workaround' => $workaround,
                            ':created_by' => $adminId,
                        ]);
                    } else {
                        $stmtInc = $pdo->prepare(
                            'INSERT INTO incidents (title, severity, status, started_at, created_by, created_at, updated_at)
                             VALUES (:title, :severity, :status, NOW(), :created_by, NOW(), NOW())'
                        );
                        $stmtInc->execute([
                            ':title'      => $title,
                            ':severity'   => $severity,
                            ':status'     => $status,
                            ':created_by' => $adminId,
                        ]);
                    }
                    $incidentId = (int) $pdo->lastInsertId();

                    $stmtRel    = $pdo->prepare('INSERT INTO incident_services (incident_id, service_id) VALUES (:inc_id, :svc_id)');
                    foreach ($serviceIds as $sid) {
                        $stmtRel->execute([':inc_id' => $incidentId, ':svc_id' => $sid]);
                        reconcileServiceStatus($pdo, $sid, $adminId, "Sự cố #{$incidentId}: {$title}");
                    }

                    // Thêm bản tin cập nhật đầu tiên
                    $stmtUpd = $pdo->prepare(
                        'INSERT INTO incident_updates (incident_id, status, message, created_by, created_at)
                         VALUES (:inc_id, :status, :message, :created_by, NOW())'
                    );
                    $stmtUpd->execute([
                        ':inc_id'     => $incidentId,
                        ':status'     => $status,
                        ':message'    => $message,
                        ':created_by' => $adminId,
                    ]);

                    $pdo->commit();
                    logAction($pdo, $adminId, $adminName, 'create_incident', 'incident', $incidentId, "Ghi nhận sự cố #{$incidentId}: {$title}");

                    $notifySummary = '';
                    $shouldNotify = !isset($_POST['notify_subscribers_present']) || !empty($_POST['notify_subscribers']);
                    if ($shouldNotify) {
                        $serviceNames = fetchServiceNamesByIds($pdo, $serviceIds);
                        $notifySummary = dispatchAdminNotification($pdo, $adminId, $adminName, 'incident_created', 'incident', $incidentId, [
                            'id' => $incidentId,
                            'title' => $title,
                            'severity' => $severity,
                            'status' => $status,
                            'services' => $serviceNames,
                            'message' => $message,
                        ]);
                    }
                    $flashText = "Đã ghi nhận sự cố mới #{$incidentId} và tự động cập nhật trạng thái các dịch vụ bị ảnh hưởng!";
                    if ($notifySummary !== '') {
                        $flashText .= ' ' . $notifySummary;
                    }
                    setFlash('success', $flashText);
                }
                break;

            // ── CHỈNH SỬA THÔNG TIN SỰ CỐ ────────────────────
            case 'update_incident':
                $incidentId      = (int) ($_POST['incident_id'] ?? 0);
                $title           = trim($_POST['title'] ?? '');
                $severity        = trim($_POST['severity'] ?? 'minor');
                $serviceIds      = $_POST['service_ids'] ?? [];
                $serviceIds      = is_array($serviceIds)
                    ? array_values(array_unique(array_filter(array_map('intval', $serviceIds), static fn(int $id): bool => $id > 0)))
                    : [];
                $validSeverities = ['minor', 'major', 'critical'];

                if (
                    $incidentId <= 0 ||
                    $title === '' ||
                    $serviceIds === [] ||
                    !in_array($severity, $validSeverities, true)
                ) {
                    setFlash('danger', 'Vui lòng nhập đầy đủ tiêu đề, mức độ hợp lệ và chọn ít nhất 1 dịch vụ bị ảnh hưởng.');
                } else {
                    $etaAt = parseOptionalEtaDatetime((string) ($_POST['expected_resolved_at'] ?? ''));
                    $workaround = sanitizeWorkaroundNote((string) ($_POST['workaround_note'] ?? ''));
                    $hasEtaCols = ensureIncidentEtaWorkaroundColumns($pdo);
                    $pdo->beginTransaction();

                    $chkStmt = $pdo->prepare('SELECT id, title FROM incidents WHERE id = :id FOR UPDATE');
                    $chkStmt->execute([':id' => $incidentId]);
                    if (!$chkStmt->fetch()) {
                        throw new RuntimeException('Không tìm thấy sự cố cần chỉnh sửa.');
                    }

                    $oldSvcStmt = $pdo->prepare('SELECT service_id FROM incident_services WHERE incident_id = :inc_id');
                    $oldSvcStmt->execute([':inc_id' => $incidentId]);
                    $oldServiceIds = array_map('intval', $oldSvcStmt->fetchAll(PDO::FETCH_COLUMN));

                    if ($hasEtaCols) {
                        $stmtUpdInc = $pdo->prepare(
                            'UPDATE incidents SET title = :title, severity = :severity, expected_resolved_at = :eta_at, workaround_note = :workaround, updated_at = NOW() WHERE id = :id'
                        );
                        $stmtUpdInc->execute([
                            ':title'      => $title,
                            ':severity'   => $severity,
                            ':eta_at'     => $etaAt,
                            ':workaround' => $workaround,
                            ':id'         => $incidentId,
                        ]);
                    } else {
                        $stmtUpdInc = $pdo->prepare(
                            'UPDATE incidents SET title = :title, severity = :severity, updated_at = NOW() WHERE id = :id'
                        );
                        $stmtUpdInc->execute([
                            ':title'    => $title,
                            ':severity' => $severity,
                            ':id'       => $incidentId,
                        ]);
                    }

                    $pdo->prepare('DELETE FROM incident_services WHERE incident_id = :inc_id')->execute([':inc_id' => $incidentId]);
                    $stmtRel = $pdo->prepare('INSERT INTO incident_services (incident_id, service_id) VALUES (:inc_id, :svc_id)');
                    foreach ($serviceIds as $sid) {
                        $stmtRel->execute([':inc_id' => $incidentId, ':svc_id' => $sid]);
                    }

                    $allAffectedIds = array_values(array_unique(array_merge($oldServiceIds, $serviceIds)));
                    foreach ($allAffectedIds as $sid) {
                        reconcileServiceStatus($pdo, (int) $sid, $adminId, "Cập nhật thông tin sự cố #{$incidentId}: {$title}");
                    }

                    $pdo->commit();
                    logAction($pdo, $adminId, $adminName, 'edit_incident', 'incident', $incidentId, "Chỉnh sửa thông tin sự cố #{$incidentId}: {$title} ({$severity})");
                    setFlash('success', "Đã cập nhật thông tin sự cố #{$incidentId} thành công!");
                }
                break;

            // ── CẬP NHẬT TIẾN ĐỘ SỰ CỐ ──────────────────────
            case 'add_incident_update':
                $incidentId = (int) ($_POST['incident_id'] ?? 0);
                $status     = trim($_POST['status'] ?? 'investigating');
                $message    = trim($_POST['message'] ?? '');
                $validIncidentStatuses = ['investigating', 'identified', 'monitoring', 'resolved'];

                if ($incidentId <= 0 || $message === '' || !in_array($status, $validIncidentStatuses, true)) {
                    setFlash('danger', 'Vui lòng nhập nội dung cập nhật tiến độ sự cố.');
                } else {
                    $pdo->beginTransaction();

                    $stmtUpd = $pdo->prepare(
                        'INSERT INTO incident_updates (incident_id, status, message, created_by, created_at)
                         VALUES (:inc_id, :status, :message, :created_by, NOW())'
                    );
                    $stmtUpd->execute([
                        ':inc_id'     => $incidentId,
                        ':status'     => $status,
                        ':message'    => $message,
                        ':created_by' => $adminId,
                    ]);

                    $resolvedAt = ($status === 'resolved') ? date('Y-m-d H:i:s') : null;
                    $stmtInc = $pdo->prepare(
                        'UPDATE incidents
                         SET status = :status,
                             resolved_at = :resolved_at,
                             updated_at = NOW()
                         WHERE id = :id'
                    );
                    $stmtInc->execute([
                        ':status'      => $status,
                        ':resolved_at' => $resolvedAt,
                        ':id'          => $incidentId,
                    ]);

                    $svcStmt = $pdo->prepare('SELECT service_id FROM incident_services WHERE incident_id = :inc_id');
                    $svcStmt->execute([':inc_id' => $incidentId]);
                    $affectedServiceIds = array_map('intval', $svcStmt->fetchAll(PDO::FETCH_COLUMN));
                    foreach ($affectedServiceIds as $affectedServiceId) {
                        reconcileServiceStatus(
                            $pdo,
                            $affectedServiceId,
                            $adminId,
                            "Cập nhật trạng thái sự cố #{$incidentId} sang {$status}"
                        );
                    }

                    $pdo->commit();
                    logAction($pdo, $adminId, $adminName, 'update_incident', 'incident', $incidentId, "Cập nhật tiến độ sự cố #{$incidentId} sang: {$status}");

                    $notifySummary = '';
                    $shouldNotify = !isset($_POST['notify_subscribers_present']) || !empty($_POST['notify_subscribers']);
                    if ($shouldNotify) {
                        $metaStmt = $pdo->prepare('SELECT title, severity FROM incidents WHERE id = :id');
                        $metaStmt->execute([':id' => $incidentId]);
                        $incMeta = $metaStmt->fetch() ?: [];
                        $serviceNames = fetchServiceNamesByIds($pdo, $affectedServiceIds);
                        $eventType = ($status === 'resolved') ? 'incident_resolved' : 'incident_updated';
                        $notifySummary = dispatchAdminNotification($pdo, $adminId, $adminName, $eventType, 'incident', $incidentId, [
                            'id' => $incidentId,
                            'title' => (string) ($incMeta['title'] ?? "Sự cố #{$incidentId}"),
                            'severity' => (string) ($incMeta['severity'] ?? 'major'),
                            'status' => $status,
                            'services' => $serviceNames,
                            'message' => $message,
                        ]);
                    }
                    $flashText = "Đã thêm cập nhật tiến độ sự cố #{$incidentId}" . ($status === 'resolved' ? ' và đồng bộ lại trạng thái dịch vụ theo các sự cố/bảo trì còn hoạt động!' : '!');
                    if ($notifySummary !== '') {
                        $flashText .= ' ' . $notifySummary;
                    }
                    setFlash('success', $flashText);
                }
                break;

            // ── ĐÓNG SỰ CỐ NHANH ─────────────────────────────
            case 'resolve_incident':
                $incidentId = (int) ($_POST['incident_id'] ?? 0);
                if ($incidentId > 0) {
                    $pdo->beginTransaction();

                    $stmtUpd = $pdo->prepare(
                        'INSERT INTO incident_updates (incident_id, status, message, created_by, created_at)
                         VALUES (:inc_id, "resolved", "Sự cố đã được khắc phục hoàn toàn. Toàn bộ dịch vụ hoạt động bình thường trở lại.", :created_by, NOW())'
                    );
                    $stmtUpd->execute([':inc_id' => $incidentId, ':created_by' => $adminId]);

                    $stmtInc = $pdo->prepare('UPDATE incidents SET status = "resolved", resolved_at = NOW(), updated_at = NOW() WHERE id = :id');
                    $stmtInc->execute([':id' => $incidentId]);

                    $svcStmt = $pdo->prepare('SELECT service_id FROM incident_services WHERE incident_id = :inc_id');
                    $svcStmt->execute([':inc_id' => $incidentId]);
                    $affectedServiceIds = array_map('intval', $svcStmt->fetchAll(PDO::FETCH_COLUMN));
                    foreach ($affectedServiceIds as $affectedServiceId) {
                        reconcileServiceStatus(
                            $pdo,
                            $affectedServiceId,
                            $adminId,
                            "Khôi phục khi đóng sự cố #{$incidentId}"
                        );
                    }

                    $pdo->commit();
                    logAction($pdo, $adminId, $adminName, 'resolve_incident', 'incident', $incidentId, "Đóng nhanh sự cố #{$incidentId}");

                    $sendNotifications = ($_POST['send_notifications'] ?? '0') === '1';
                    $notifySummary = '';
                    if ($sendNotifications) {
                        $metaStmt = $pdo->prepare('SELECT title, severity FROM incidents WHERE id = :id');
                        $metaStmt->execute([':id' => $incidentId]);
                        $incMeta = $metaStmt->fetch() ?: [];
                        $serviceNames = fetchServiceNamesByIds($pdo, $affectedServiceIds);
                        $notifySummary = dispatchAdminNotification($pdo, $adminId, $adminName, 'incident_resolved', 'incident', $incidentId, [
                            'id' => $incidentId,
                            'title' => (string) ($incMeta['title'] ?? "Sự cố #{$incidentId}"),
                            'severity' => (string) ($incMeta['severity'] ?? 'major'),
                            'status' => 'resolved',
                            'services' => $serviceNames,
                            'message' => 'Sự cố đã được khắc phục hoàn toàn. Toàn bộ dịch vụ hoạt động bình thường trở lại.',
                        ]);
                    }
                    $flashText = "Đã đóng sự cố #{$incidentId} và đồng bộ lại trạng thái các dịch vụ liên quan!";
                    if ($notifySummary !== '') {
                        $flashText .= ' ' . $notifySummary;
                    } else {
                        $flashText .= ' (Không gửi thông báo Email/Slack hàng loạt.)';
                    }
                    setFlash('success', $flashText);
                }
                break;

            // ── XÓA SỰ CỐ HỆ THỐNG ───────────────────────────
            case 'delete_incident':
                $incidentId = (int) ($_POST['incident_id'] ?? 0);
                if ($incidentId <= 0) {
                    setFlash('danger', 'Sự cố cần xóa không hợp lệ.');
                    break;
                }

                $pdo->beginTransaction();
                $incStmt = $pdo->prepare('SELECT title FROM incidents WHERE id = :id FOR UPDATE');
                $incStmt->execute([':id' => $incidentId]);
                $incTitle = $incStmt->fetchColumn();
                if ($incTitle === false) {
                    throw new RuntimeException('Không tìm thấy sự cố cần xóa.');
                }

                $svcStmt = $pdo->prepare('SELECT service_id FROM incident_services WHERE incident_id = :inc_id');
                $svcStmt->execute([':inc_id' => $incidentId]);
                $affectedServiceIds = array_map('intval', $svcStmt->fetchAll(PDO::FETCH_COLUMN));

                $delStmt = $pdo->prepare('DELETE FROM incidents WHERE id = :id');
                $delStmt->execute([':id' => $incidentId]);

                foreach ($affectedServiceIds as $affectedServiceId) {
                    reconcileServiceStatus(
                        $pdo,
                        $affectedServiceId,
                        $adminId,
                        "Xóa sự cố #{$incidentId}"
                    );
                }

                $pdo->commit();
                logAction($pdo, $adminId, $adminName, 'delete_incident', 'incident', $incidentId, "Xóa sự cố #{$incidentId}: {$incTitle}");
                setFlash('success', "Đã xóa sự cố #{$incidentId} và đồng bộ lại trạng thái dịch vụ liên quan!");
                break;

            // ── LÊN LỊCH BẢO TRÌ ─────────────────────────────
            case 'create_maintenance':
                $title        = trim($_POST['title'] ?? '');
                $description  = trim($_POST['description'] ?? '');
                $scheduledAt  = trim($_POST['scheduled_at'] ?? '');
                $expectedEnd  = trim($_POST['expected_end'] ?? '');
                $serviceIds   = $_POST['service_ids'] ?? [];
                $schedTs      = $scheduledAt !== '' ? strtotime($scheduledAt) : false;
                $expTs        = $expectedEnd !== '' ? strtotime($expectedEnd) : false;

                if ($title === '' || $schedTs === false || $expTs === false) {
                    setFlash('danger', 'Vui lòng nhập đầy đủ tiêu đề, thời gian bắt đầu và kết thúc.');
                } elseif ($expTs <= $schedTs) {
                    setFlash('danger', 'Thời gian dự kiến hoàn thành phải sau thời gian bắt đầu.');
                } else {
                    $pdo->beginTransaction();

                    $stmtMaint = $pdo->prepare(
                        'INSERT INTO maintenances (title, description, status, scheduled_at, expected_end, created_by, created_at, updated_at)
                         VALUES (:title, :description, "scheduled", :sched_at, :exp_end, :created_by, NOW(), NOW())'
                    );
                    $stmtMaint->execute([
                        ':title'       => $title,
                        ':description' => $description,
                        ':sched_at'    => date('Y-m-d H:i:s', $schedTs),
                        ':exp_end'     => date('Y-m-d H:i:s', $expTs),
                        ':created_by'  => $adminId,
                    ]);
                    $maintId = (int) $pdo->lastInsertId();

                    $cleanServiceIds = is_array($serviceIds)
                        ? array_values(array_unique(array_filter(array_map('intval', $serviceIds), static fn(int $id): bool => $id > 0)))
                        : [];
                    if ($cleanServiceIds !== []) {
                        $stmtRel = $pdo->prepare('INSERT INTO maintenance_services (maintenance_id, service_id) VALUES (:m_id, :s_id)');
                        foreach ($cleanServiceIds as $sidInt) {
                            $stmtRel->execute([':m_id' => $maintId, ':s_id' => $sidInt]);
                        }
                    }

                    $pdo->commit();
                    logAction($pdo, $adminId, $adminName, 'create_maintenance', 'maintenance', $maintId, "Lên lịch bảo trì #{$maintId}: {$title}");

                    $notifySummary = '';
                    $shouldNotify = !isset($_POST['notify_subscribers_present']) || !empty($_POST['notify_subscribers']);
                    if ($shouldNotify) {
                        $serviceNames = fetchServiceNamesByIds($pdo, $cleanServiceIds);
                        $notifySummary = dispatchAdminNotification($pdo, $adminId, $adminName, 'maintenance_created', 'maintenance', $maintId, [
                            'id' => $maintId,
                            'title' => $title,
                            'status' => 'scheduled',
                            'scheduled_at' => date('d/m/Y H:i', $schedTs),
                            'expected_end' => date('d/m/Y H:i', $expTs),
                            'services' => $serviceNames,
                            'message' => $description,
                        ]);
                    }
                    $flashText = "Đã thêm thông báo lịch bảo trì dịch vụ #{$maintId} thành công!";
                    if ($notifySummary !== '') {
                        $flashText .= ' ' . $notifySummary;
                    }
                    setFlash('success', $flashText);
                }
                break;

            // ── CẬP NHẬT CHI TIẾT LỊCH BẢO TRÌ ──────────────
            case 'update_maintenance':
                $maintId      = (int) ($_POST['maintenance_id'] ?? 0);
                $title        = trim($_POST['title'] ?? '');
                $description  = trim($_POST['description'] ?? '');
                $scheduledAt  = trim($_POST['scheduled_at'] ?? '');
                $expectedEnd  = trim($_POST['expected_end'] ?? '');
                $status       = trim($_POST['status'] ?? 'scheduled');
                $serviceIds   = $_POST['service_ids'] ?? [];
                $newServiceIds = is_array($serviceIds)
                    ? array_values(array_unique(array_filter(array_map('intval', $serviceIds), static fn(int $id): bool => $id > 0)))
                    : [];
                $validStatuses = ['scheduled', 'in_progress', 'completed', 'cancelled'];
                $schedTs       = $scheduledAt !== '' ? strtotime($scheduledAt) : false;
                $expTs         = $expectedEnd !== '' ? strtotime($expectedEnd) : false;

                if ($maintId <= 0 || $title === '' || $schedTs === false || $expTs === false || !in_array($status, $validStatuses, true)) {
                    setFlash('danger', 'Thông tin lịch bảo trì không hợp lệ.');
                } elseif ($expTs <= $schedTs) {
                    setFlash('danger', 'Thời gian dự kiến hoàn thành phải sau thời gian bắt đầu.');
                } else {
                    $pdo->beginTransaction();

                    $chkStmt = $pdo->prepare('SELECT id FROM maintenances WHERE id = :id FOR UPDATE');
                    $chkStmt->execute([':id' => $maintId]);
                    if ($chkStmt->fetchColumn() === false) {
                        throw new RuntimeException('Không tìm thấy lịch bảo trì cần cập nhật.');
                    }

                    $oldSvcStmt = $pdo->prepare('SELECT service_id FROM maintenance_services WHERE maintenance_id = :id');
                    $oldSvcStmt->execute([':id' => $maintId]);
                    $oldServiceIds = array_map('intval', $oldSvcStmt->fetchAll(PDO::FETCH_COLUMN));

                    $upStmt = $pdo->prepare(
                        'UPDATE maintenances
                         SET title = :title, description = :description, status = :status,
                             scheduled_at = :sched_at, expected_end = :exp_end, updated_at = NOW()
                         WHERE id = :id'
                    );
                    $upStmt->execute([
                        ':title'       => $title,
                        ':description' => $description,
                        ':status'      => $status,
                        ':sched_at'    => date('Y-m-d H:i:s', $schedTs),
                        ':exp_end'     => date('Y-m-d H:i:s', $expTs),
                        ':id'          => $maintId,
                    ]);

                    $pdo->prepare('DELETE FROM maintenance_services WHERE maintenance_id = :id')->execute([':id' => $maintId]);
                    if ($newServiceIds !== []) {
                        $insRel = $pdo->prepare('INSERT INTO maintenance_services (maintenance_id, service_id) VALUES (:m_id, :s_id)');
                        foreach ($newServiceIds as $sid) {
                            $insRel->execute([':m_id' => $maintId, ':s_id' => $sid]);
                        }
                    }

                    $affectedUnion = array_values(array_unique(array_merge($oldServiceIds, $newServiceIds)));
                    foreach ($affectedUnion as $sid) {
                        reconcileServiceStatus(
                            $pdo,
                            (int) $sid,
                            $adminId,
                            "Cập nhật lịch bảo trì #{$maintId}"
                        );
                    }

                    $pdo->commit();
                    logAction($pdo, $adminId, $adminName, 'update_maintenance', 'maintenance', $maintId, "Cập nhật lịch bảo trì #{$maintId}: {$title} [{$status}]");
                    setFlash('success', "Đã cập nhật lịch bảo trì #{$maintId} thành công!");
                }
                break;

            // ── CẬP NHẬT TRẠNG THÁI BẢO TRÌ ──────────────────
            case 'update_maintenance_status':
                $maintId   = (int) ($_POST['maintenance_id'] ?? 0);
                $newStatus = trim($_POST['status'] ?? '');
                $validStatuses = ['scheduled', 'in_progress', 'completed', 'cancelled'];

                if ($maintId > 0 && in_array($newStatus, $validStatuses, true)) {
                    $pdo->beginTransaction();

                    $currentStatusStmt = $pdo->prepare('SELECT title, description, status FROM maintenances WHERE id = :id FOR UPDATE');
                    $currentStatusStmt->execute([':id' => $maintId]);
                    $maintRow = $currentStatusStmt->fetch();
                    if (!$maintRow) {
                        throw new RuntimeException('Không tìm thấy lịch bảo trì cần cập nhật.');
                    }
                    $previousStatus = (string) $maintRow['status'];

                    $stmt = $pdo->prepare('UPDATE maintenances SET status = :st, updated_at = NOW() WHERE id = :id');
                    $stmt->execute([':st' => $newStatus, ':id' => $maintId]);

                    $affectedServiceIds = [];
                    if ($previousStatus !== $newStatus) {
                        $serviceStmt = $pdo->prepare(
                            'SELECT service_id FROM maintenance_services WHERE maintenance_id = :maintenance_id'
                        );
                        $serviceStmt->execute([':maintenance_id' => $maintId]);
                        $affectedServiceIds = array_map('intval', $serviceStmt->fetchAll(PDO::FETCH_COLUMN));

                        if ($previousStatus === 'in_progress' || $newStatus === 'in_progress') {
                            foreach ($affectedServiceIds as $affectedServiceId) {
                                reconcileServiceStatus(
                                    $pdo,
                                    $affectedServiceId,
                                    $adminId,
                                    "Cập nhật trạng thái bảo trì #{$maintId}"
                                );
                            }
                        }
                    }

                    $pdo->commit();
                    logAction($pdo, $adminId, $adminName, 'update_maintenance_status', 'maintenance', $maintId, "Đổi trạng thái bảo trì #{$maintId} thành '{$newStatus}'");

                    $maintStatusLabels = [
                        'scheduled'   => 'Đã lên lịch',
                        'in_progress' => 'Đang bảo trì',
                        'completed'   => 'Hoàn thành',
                        'cancelled'   => 'Đã hủy',
                    ];
                    $newStatusLabel = $maintStatusLabels[$newStatus] ?? $newStatus;
                    $sendNotifications = ($_POST['send_notifications'] ?? '0') === '1';
                    $notifySummary = '';
                    if ($previousStatus !== $newStatus && $sendNotifications) {
                        $serviceNames = fetchServiceNamesByIds($pdo, $affectedServiceIds);
                        $notifySummary = dispatchAdminNotification($pdo, $adminId, $adminName, 'maintenance_updated', 'maintenance', $maintId, [
                            'id' => $maintId,
                            'title' => (string) ($maintRow['title'] ?? "Lịch bảo trì #{$maintId}"),
                            'status' => $newStatus,
                            'services' => $serviceNames,
                            'message' => (string) ($maintRow['description'] ?? ''),
                        ]);
                    }
                    $flashText = "Đã cập nhật trạng thái bảo trì #{$maintId} sang [{$newStatusLabel}]!";
                    if ($notifySummary !== '') {
                        $flashText .= ' ' . $notifySummary;
                    }
                    setFlash('success', $flashText);
                }
                break;

            case 'delete_maintenance':
                $maintId = (int) ($_POST['maintenance_id'] ?? 0);

                if ($maintId <= 0) {
                    setFlash('danger', 'Lịch bảo trì cần xóa không hợp lệ.');
                    break;
                }

                $pdo->beginTransaction();
                $maintenanceStmt = $pdo->prepare(
                    'SELECT title, status FROM maintenances WHERE id = :id FOR UPDATE'
                );
                $maintenanceStmt->execute([':id' => $maintId]);
                $maintenance = $maintenanceStmt->fetch();
                if (!$maintenance) {
                    throw new RuntimeException('Không tìm thấy lịch bảo trì cần xóa.');
                }

                $serviceStmt = $pdo->prepare(
                    'SELECT service_id FROM maintenance_services WHERE maintenance_id = :id'
                );
                $serviceStmt->execute([':id' => $maintId]);
                $affectedServiceIds = array_map('intval', $serviceStmt->fetchAll(PDO::FETCH_COLUMN));

                $deleteStmt = $pdo->prepare('DELETE FROM maintenances WHERE id = :id');
                $deleteStmt->execute([':id' => $maintId]);

                if ($maintenance['status'] === 'in_progress') {
                    foreach ($affectedServiceIds as $serviceId) {
                        reconcileServiceStatus(
                            $pdo,
                            $serviceId,
                            $adminId,
                            "Xóa lịch bảo trì #{$maintId}"
                        );
                    }
                }

                $pdo->commit();
                logAction(
                    $pdo,
                    $adminId,
                    $adminName,
                    'delete_maintenance',
                    'maintenance',
                    $maintId,
                    "Xóa lịch bảo trì #{$maintId}: {$maintenance['title']}"
                );
                setFlash('success', "Đã xóa lịch bảo trì #{$maintId} thành công!");
                break;

            // ── KHÓA / LÊN LỊCH BẢO TRÌ RIÊNG CHO CHÍNH TRANG WEB UTH STATUS ──
            case 'update_maintenance_lock':
                $lockMode    = trim((string) ($_POST['lock_mode'] ?? 'save_settings'));
                $currentLock = getMaintenanceLockSettings($pdo);
                $hasMsgField = array_key_exists('custom_message', $_POST);
                $customMsg   = $hasMsgField ? trim((string) $_POST['custom_message']) : $currentLock['custom_message'];

                if ($lockMode === 'lock_now') {
                    $schedStart = array_key_exists('scheduled_start', $_POST)
                        ? normalizePortalMaintenanceDatetime((string) $_POST['scheduled_start'])
                        : $currentLock['scheduled_start'];
                    $schedEnd = array_key_exists('scheduled_end', $_POST)
                        ? normalizePortalMaintenanceDatetime((string) $_POST['scheduled_end'])
                        : $currentLock['scheduled_end'];
                    saveMaintenanceLockSettings($pdo, [
                        'manual_lock'     => true,
                        'scheduled_start' => $schedStart,
                        'scheduled_end'   => $schedEnd,
                        'custom_message'  => $customMsg,
                    ], $adminId);
                    logAction($pdo, $adminId, $adminName, 'update_maintenance_lock', 'site_settings', null, 'Bật khóa bảo trì cho chính trang web UTH STATUS');
                    setFlash('warning', 'Đã KHÓA chính trang web UTH STATUS ngay lập tức! Sinh viên/khách truy cập sẽ thấy thông báo bảo trì (HTTP 503).');
                } elseif ($lockMode === 'unlock_now') {
                    saveMaintenanceLockSettings($pdo, [
                        'manual_lock'     => false,
                        'scheduled_start' => null,
                        'scheduled_end'   => null,
                        'custom_message'  => $currentLock['custom_message'],
                    ], $adminId);
                    logAction($pdo, $adminId, $adminName, 'update_maintenance_lock', 'site_settings', null, 'Mở khóa trang web UTH STATUS sau bảo trì');
                    setFlash('success', 'Đã MỞ KHÓA trang web UTH STATUS! Sinh viên và người dùng có thể truy cập bình thường.');
                } elseif ($lockMode === 'clear_schedule') {
                    saveMaintenanceLockSettings($pdo, [
                        'manual_lock'     => false,
                        'scheduled_start' => null,
                        'scheduled_end'   => null,
                        'custom_message'  => $currentLock['custom_message'],
                    ], $adminId);
                    logAction($pdo, $adminId, $adminName, 'update_maintenance_lock', 'site_settings', null, 'Hủy lịch hẹn bảo trì trang web UTH STATUS');
                    setFlash('success', 'Đã hủy lịch hẹn bảo trì trang web UTH STATUS.');
                } else {
                    $schedStart = normalizePortalMaintenanceDatetime((string) ($_POST['scheduled_start'] ?? ''));
                    $schedEnd   = normalizePortalMaintenanceDatetime((string) ($_POST['scheduled_end'] ?? ''));
                    $nowStr     = date('Y-m-d H:i:s');

                    if ($schedStart !== null && $schedEnd !== null && strtotime($schedEnd) <= strtotime($schedStart)) {
                        setFlash('danger', 'Thời gian dự kiến mở lại phải sau thời gian bắt đầu khóa cổng web.');
                        break;
                    }
                    if ($schedEnd !== null && $schedEnd <= $nowStr) {
                        setFlash('danger', 'Thời gian dự kiến mở lại phải ở trong tương lai.');
                        break;
                    }

                    saveMaintenanceLockSettings($pdo, [
                        'manual_lock'     => $currentLock['manual_lock'],
                        'scheduled_start' => $schedStart,
                        'scheduled_end'   => $schedEnd,
                        'custom_message'  => $customMsg,
                    ], $adminId);

                    $nextState = getActiveMaintenanceLockState($pdo);
                    if (!empty($nextState['locked'])) {
                        $stateLabel = 'ĐANG KHÓA BẢO TRÌ';
                    } elseif (!empty($nextState['scheduled_upcoming'])) {
                        $stateLabel = 'ĐÃ HẸN LỊCH BẢO TRÌ CỔNG WEB';
                    } else {
                        $stateLabel = 'ĐANG MỞ BÌNH THƯỜNG';
                    }
                    logAction($pdo, $adminId, $adminName, 'update_maintenance_lock', 'site_settings', null, "Cập nhật lịch/cấu hình bảo trì cổng UTH STATUS ({$stateLabel})");
                    setFlash('success', "Đã lưu lịch & cấu hình bảo trì riêng cho trang web UTH STATUS (Trạng thái hiện tại: {$stateLabel}).");
                }
                break;

            // ── CHẠY HEALTH CHECK TỰ ĐỘNG ────────────────────
            case 'run_health_check':
                $healthCheck = runHealthChecks($pdo, null, true, $adminId);
                $checked = $healthCheck['checked_count'];
                logAction($pdo, $adminId, $adminName, 'run_health_check', 'system', null, "Chạy Health Check tự động: kiểm tra {$checked} dịch vụ");
                $configuredChecks = count(array_filter(
                    $healthCheck['results'],
                    static fn(array $result): bool => ($result['check_status'] ?? null) !== 'skipped'
                ));
                $failedChecks = array_values(array_filter(
                    $healthCheck['results'],
                    static fn(array $result): bool =>
                        ($result['check_status'] ?? null) !== 'skipped' &&
                        ($result['is_healthy'] ?? false) !== true
                ));
                if ($configuredChecks === 0) {
                    setFlash(
                        'warning',
                        "Chưa có dịch vụ nào được cấu hình URL Health Check (0/{$checked} dịch vụ được kiểm tra). Hãy vào Sửa dịch vụ để nhập Health Check URL."
                    );
                } elseif ($failedChecks !== []) {
                    $failedNames = implode(', ', array_column($failedChecks, 'name'));
                    setFlash(
                        'warning',
                        'Health Check hoàn tất nhưng có ' . count($failedChecks) . ' dịch vụ lỗi hoặc URL không hợp lệ: ' . $failedNames
                    );
                } else {
                    setFlash('success', "Đã hoàn thành Health Check ({$configuredChecks}/{$checked} dịch vụ có cấu hình URL).");
                }
                break;

            // ── QUẢN LÝ TÀI KHOẢN: TẠO TÀI KHOẢN MỚI ────────
            case 'create_user':
                $newUsername = trim($_POST['username'] ?? '');
                $newFullName = trim($_POST['full_name'] ?? '');
                $newEmail    = trim($_POST['email'] ?? '');
                $newPassword = $_POST['password'] ?? '';
                $newRole     = trim($_POST['role'] ?? 'student');

                if ($newUsername === '' || $newEmail === '' || $newPassword === '') {
                    setFlash('danger', 'Vui lòng điền đầy đủ Tên đăng nhập, Email và Mật khẩu.');
                    break;
                }
                if (!filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
                    setFlash('danger', 'Địa chỉ Email không đúng định dạng hợp lệ.');
                    break;
                }
                if (strlen($newPassword) < 6) {
                    setFlash('danger', 'Mật khẩu phải có tối thiểu 6 ký tự để đảm bảo an toàn.');
                    break;
                }
                if (!in_array($newRole, ['admin', 'it_staff', 'student'], true)) {
                    $newRole = 'student';
                }

                // Kiểm tra trùng username hoặc email
                $chkUser = $pdo->prepare('SELECT id FROM users WHERE username = :u OR email = :e LIMIT 1');
                $chkUser->execute([':u' => $newUsername, ':e' => $newEmail]);
                if ($chkUser->fetch()) {
                    setFlash('danger', "Tên đăng nhập / Mã SV \"{$newUsername}\" hoặc Email \"{$newEmail}\" đã tồn tại!");
                    break;
                }

                $hash = password_hash($newPassword, PASSWORD_DEFAULT);
                $ins = $pdo->prepare(
                    'INSERT INTO users (username, full_name, email, password, role, status, expires_at, created_at)
                     VALUES (:u, :fn, :e, :p, :r, "active", CASE WHEN :r_exp = "student" THEN DATE_ADD(NOW(), INTERVAL 6 YEAR) ELSE NULL END, NOW())'
                );
                $ins->execute([
                    ':u'     => $newUsername,
                    ':fn'    => $newFullName,
                    ':e'     => $newEmail,
                    ':p'     => $hash,
                    ':r'     => $newRole,
                    ':r_exp' => $newRole,
                ]);
                $createdId = (int)$pdo->lastInsertId();
                logAction($pdo, $adminId, $adminName, 'create_user', 'user', $createdId, "Admin tạo tài khoản mới: {$newUsername} ({$newRole})");
                $expiryNote = $newRole === 'student' ? ' (Hạn sử dụng 6 năm kể từ hôm nay).' : '.';
                setFlash('success', "Đã tạo tài khoản mới cho [{$newFullName} - {$newUsername}] với vai trò [{$newRole}] thành công{$expiryNote}");
                break;

            // ── QUẢN LÝ TÀI KHOẢN: CẤP / ĐỔI MẬT KHẨU TRỰC TIẾP ───
            case 'reset_user_password':
                $targetUserId = (int)($_POST['user_id'] ?? 0);
                $newPass = trim($_POST['new_password'] ?? '');

                if ($targetUserId <= 0 || strlen($newPass) < 6) {
                    setFlash('danger', 'Mật khẩu mới phải có tối thiểu 6 ký tự.');
                    break;
                }

                $uStmt = $pdo->prepare('SELECT id, username, full_name, email, role FROM users WHERE id = :id');
                $uStmt->execute([':id' => $targetUserId]);
                $targetUser = $uStmt->fetch();

                if (!$targetUser) {
                    setFlash('danger', 'Tài khoản người dùng không tồn tại.');
                    break;
                }

                $newHash = password_hash($newPass, PASSWORD_DEFAULT);
                $upd = $pdo->prepare('UPDATE users SET password = :p, reset_token = NULL, reset_expires_at = NULL, updated_at = NOW() WHERE id = :id');
                $upd->execute([':p' => $newHash, ':id' => $targetUserId]);

                $mailMsg = '';
                $targetEmail = trim((string) ($targetUser['email'] ?? ''));
                if (filter_var($targetEmail, FILTER_VALIDATE_EMAIL)) {
                    $mailRes = sendAdminPasswordIssuedEmail(
                        $targetEmail,
                        (string) ($targetUser['full_name'] ?: $targetUser['username']),
                        (string) $targetUser['username'],
                        $newPass
                    );
                    $mailMsg = !empty($mailRes['ok'])
                        ? " Đã tự động gửi mật khẩu mới tới email {$targetEmail}."
                        : " Chưa gửi được email tới {$targetEmail}: " . ($mailRes['error'] ?? 'Lỗi máy chủ thư') . '.';
                }

                logAction($pdo, $adminId, $adminName, 'reset_password', 'user', $targetUserId, "Admin cấp/đổi mật khẩu cho người dùng: {$targetUser['username']}");
                setFlash('success', "Đã đổi mật khẩu thành công cho tài khoản {$targetUser['username']}! Mật khẩu mới là: [{$newPass}].{$mailMsg}");
                break;

            // ── QUẢN LÝ TÀI KHOẢN: ĐỔI VAI TRÒ (ROLE) ────────
            case 'update_user_role':
                $targetUserId = (int)($_POST['user_id'] ?? 0);
                $targetRole   = trim($_POST['role'] ?? '');

                if ($targetUserId <= 0 || !in_array($targetRole, ['admin', 'it_staff', 'student'], true)) {
                    setFlash('danger', 'Dữ liệu vai trò không hợp lệ.');
                    break;
                }

                if ($targetUserId === $adminId && $targetRole !== 'admin') {
                    setFlash('danger', 'Bạn không thể tự hạ quyền của chính mình khi đang thao tác quản trị.');
                    break;
                }

                $upd = $pdo->prepare(
                    'UPDATE users
                     SET role = :r,
                         expires_at = CASE WHEN :r_exp = "student" THEN COALESCE(expires_at, DATE_ADD(created_at, INTERVAL 6 YEAR)) ELSE NULL END,
                         updated_at = NOW()
                     WHERE id = :id'
                );
                $upd->execute([':r' => $targetRole, ':r_exp' => $targetRole, ':id' => $targetUserId]);
                logAction($pdo, $adminId, $adminName, 'update_role', 'user', $targetUserId, "Đổi vai trò người dùng ID #{$targetUserId} thành {$targetRole}");
                setFlash('success', "Đã cập nhật vai trò mới [{$targetRole}] cho tài khoản #{$targetUserId}!");
                break;

            // ── QUẢN LÝ TÀI KHOẢN: KHÓA / MỞ KHÓA TÀI KHOẢN ───
            case 'toggle_user_status':
                $targetUserId = (int)($_POST['user_id'] ?? 0);

                if ($targetUserId === $adminId) {
                    setFlash('danger', 'Không thể tự khóa tài khoản của chính mình.');
                    break;
                }

                $uStmt = $pdo->prepare('SELECT id, username, status FROM users WHERE id = :id');
                $uStmt->execute([':id' => $targetUserId]);
                $targetUser = $uStmt->fetch();

                if (!$targetUser) {
                    setFlash('danger', 'Tài khoản không tồn tại.');
                    break;
                }

                $newStatus = ($targetUser['status'] === 'locked') ? 'active' : 'locked';
                $upd = $pdo->prepare('UPDATE users SET status = :s, updated_at = NOW() WHERE id = :id');
                $upd->execute([':s' => $newStatus, ':id' => $targetUserId]);

                $statusLabel = $newStatus === 'locked' ? 'Khóa tài khoản' : 'Mở khóa tài khoản';
                logAction($pdo, $adminId, $adminName, 'toggle_user_status', 'user', $targetUserId, "{$statusLabel} cho người dùng: {$targetUser['username']}");
                setFlash('success', "Đã {$statusLabel} \"{$targetUser['username']}\" thành công!");
                break;

            // ── QUẢN LÝ TÀI KHOẢN: XÓA TÀI KHOẢN ─────────────
            case 'delete_user':
                $targetUserId = (int)($_POST['user_id'] ?? 0);

                if ($targetUserId === $adminId) {
                    setFlash('danger', 'Không thể tự xóa tài khoản của chính mình.');
                    break;
                }

                $uStmt = $pdo->prepare('SELECT username FROM users WHERE id = :id');
                $uStmt->execute([':id' => $targetUserId]);
                $uName = $uStmt->fetchColumn();

                if ($uName) {
                    $pdo->prepare('DELETE FROM password_reset_requests WHERE user_id = :id')->execute([':id' => $targetUserId]);
                    $pdo->prepare('DELETE FROM users WHERE id = :id')->execute([':id' => $targetUserId]);
                    logAction($pdo, $adminId, $adminName, 'delete_user', 'user', $targetUserId, "Xóa tài khoản người dùng: {$uName}");
                    setFlash('success', "Đã xóa tài khoản \"{$uName}\" khỏi hệ thống!");
                } else {
                    setFlash('danger', 'Tài khoản không tồn tại.');
                }
                break;

            // ── DỌN TÀI KHOẢN SINH VIÊN HẾT HẠN (>6 NĂM) ─────
            case 'purge_expired_students':
                $purgeRes = purgeExpiredStudentAccounts($pdo);
                $deletedCount = (int) ($purgeRes['deleted_count'] ?? 0);
                if ($deletedCount > 0) {
                    $names = implode(', ', $purgeRes['usernames'] ?? []);
                    logAction($pdo, $adminId, $adminName, 'purge_expired_students', 'user', null, "Dọn {$deletedCount} tài khoản sinh viên hết hạn (>6 năm): {$names}");
                    setFlash('success', "Đã xóa tự động {$deletedCount} tài khoản sinh viên hết hạn sử dụng (6 năm): {$names}.");
                } else {
                    setFlash('info', 'Hiện không có tài khoản sinh viên nào quá hạn 6 năm cần xóa.');
                }
                break;

            // ── CẤP MẬT KHẨU CHO SINH VIÊN (XỬ LÝ YÊU CẦU QUÊN MK) ───
            case 'approve_reset_request':
                $reqId       = (int)($_POST['request_id'] ?? 0);
                $newPassword = trim($_POST['new_password'] ?? '');

                if ($reqId <= 0 || strlen($newPassword) < 6) {
                    setFlash('danger', 'Mật khẩu cấp mới phải có tối thiểu 6 ký tự.');
                    break;
                }

                $rStmt = $pdo->prepare('SELECT * FROM password_reset_requests WHERE id = :id');
                $rStmt->execute([':id' => $reqId]);
                $req = $rStmt->fetch();

                if (!$req) {
                    setFlash('danger', 'Yêu cầu cấp lại mật khẩu không tồn tại.');
                    break;
                }

                $targetUserId = (int)$req['user_id'];
                $hash = password_hash($newPassword, PASSWORD_DEFAULT);

                // Cập nhật mật khẩu mới cho user
                $upUser = $pdo->prepare('UPDATE users SET password = :p, reset_token = NULL, reset_expires_at = NULL, updated_at = NOW() WHERE id = :id');
                $upUser->execute([':p' => $hash, ':id' => $targetUserId]);

                // Cập nhật trạng thái yêu cầu sang completed
                $upReq = $pdo->prepare(
                    'UPDATE password_reset_requests 
                     SET status = "completed", new_password_temp = :p_plain, processed_by = :aid, processed_at = NOW() 
                     WHERE id = :id'
                );
                $upReq->execute([
                    ':p_plain' => $newPassword,
                    ':aid'     => $adminId,
                    ':id'      => $reqId
                ]);

                logAction($pdo, $adminId, $adminName, 'approve_reset_request', 'password_reset_request', $reqId, "Admin cấp mật khẩu mới cho sinh viên: {$req['username']}");
                $targetEmail = trim((string) ($req['email'] ?? ''));
                if (!filter_var($targetEmail, FILTER_VALIDATE_EMAIL) && $targetUserId > 0) {
                    $emStmt = $pdo->prepare('SELECT email FROM users WHERE id = :id LIMIT 1');
                    $emStmt->execute([':id' => $targetUserId]);
                    $targetEmail = trim((string) ($emStmt->fetchColumn() ?: ''));
                }
                $emailNote = '';
                if (filter_var($targetEmail, FILTER_VALIDATE_EMAIL)) {
                    $mailRes = sendAdminPasswordIssuedEmail(
                        $targetEmail,
                        (string) ($req['full_name'] ?: $req['username']),
                        (string) $req['username'],
                        $newPassword
                    );
                    $emailNote = !empty($mailRes['ok'])
                        ? " Đã tự động gửi mật khẩu mới qua email tới {$targetEmail}."
                        : " Chưa gửi được email tới {$targetEmail}: " . ($mailRes['error'] ?? 'Lỗi máy chủ thư') . '.';
                }
                setFlash('success', "Đã cấp mật khẩu mới thành công cho sinh viên {$req['full_name']} ({$req['username']})! Mật khẩu mới là: [{$newPassword}].{$emailNote}");
                break;

            // ── HỦY YÊU CẦU QUÊN MẬT KHẨU ─────────────────────
            case 'cancel_reset_request':
                $reqId = (int)($_POST['request_id'] ?? 0);
                if ($reqId > 0) {
                    $pdo->prepare('UPDATE password_reset_requests SET status = "cancelled", processed_by = :aid, processed_at = NOW() WHERE id = :id')
                        ->execute([':aid' => $adminId, ':id' => $reqId]);
                    logAction($pdo, $adminId, $adminName, 'cancel_reset_request', 'password_reset_request', $reqId, "Hủy yêu cầu quên mật khẩu #{$reqId}");
                    setFlash('info', "Đã hủy yêu cầu #{$reqId}.");
                }
                break;

            // ── KÊNH NHẬN THÔNG BÁO TỪ PHÒNG BAN IT ─────────────
            case 'it_channel_test_ingest':
                $ingestRes = ingestItChannelAnnouncement($pdo, [
                    'source_channel' => trim((string) ($_POST['source_channel'] ?? 'it_department')),
                    'source_name'    => trim((string) ($_POST['source_name'] ?? 'Phòng ban IT UTH')),
                    'category'       => trim((string) ($_POST['category'] ?? 'outage')),
                    'priority'       => trim((string) ($_POST['priority'] ?? 'high')),
                    'service_id'     => !empty($_POST['service_id']) ? (int) $_POST['service_id'] : null,
                    'title'          => trim((string) ($_POST['title'] ?? '')),
                    'content'        => trim((string) ($_POST['content'] ?? '')),
                    'scheduled_at'   => $_POST['scheduled_at'] ?? null,
                    'expected_end'   => $_POST['expected_end'] ?? null,
                    'auto_publish'   => !empty($_POST['auto_publish']),
                ], $adminId, $adminName);
                if ($ingestRes['ok']) {
                    $stMsg = !empty($ingestRes['published_to_students'])
                        ? 'và đã tự động đăng lên Cổng Sinh viên'
                        : 'vào hộp chờ Admin để bấm Công bố Sự cố / Lên lịch Bảo trì / Khôi phục';
                    setFlash('success', "Đã tiếp nhận thông báo [#{$ingestRes['id']}] từ Phòng ban IT {$stMsg}.");
                } else {
                    setFlash('danger', $ingestRes['error'] ?? 'Không thể tiếp nhận thông báo CNTT.');
                }
                break;

            case 'it_channel_publish_incident':
                $aid = (int) ($_POST['announcement_id'] ?? 0);
                $pubIncRes = publishIncidentFromItAnnouncement($pdo, $aid, $adminId, $adminName, [
                    'service_ids'       => $_POST['service_ids'] ?? [],
                    'service_id'        => !empty($_POST['service_id']) ? (int) $_POST['service_id'] : null,
                    'severity'          => trim((string) ($_POST['severity'] ?? 'major')),
                    'incident_status'   => trim((string) ($_POST['incident_status'] ?? 'investigating')),
                    'title'             => trim((string) ($_POST['title'] ?? '')),
                    'message'           => trim((string) ($_POST['message'] ?? '')),
                    'also_publish_feed' => !empty($_POST['also_publish_feed']),
                ]);
                if ($pubIncRes['ok']) {
                    setFlash('success', "Đã công bố Sự cố [#{$pubIncRes['incident_id']}] và cập nhật trạng thái dịch vụ từ thông báo Phòng IT #{$aid}.");
                } else {
                    setFlash('danger', $pubIncRes['error'] ?? 'Không thể công bố sự cố từ thông báo CNTT.');
                }
                break;

            case 'it_channel_schedule_maintenance':
                $aid = (int) ($_POST['announcement_id'] ?? 0);
                $schedRes = scheduleMaintenanceFromItAnnouncement($pdo, $aid, $adminId, $adminName, [
                    'service_ids'        => $_POST['service_ids'] ?? [],
                    'service_id'         => !empty($_POST['service_id']) ? (int) $_POST['service_id'] : null,
                    'maintenance_status' => trim((string) ($_POST['maintenance_status'] ?? 'in_progress')),
                    'title'              => trim((string) ($_POST['title'] ?? '')),
                    'description'        => trim((string) ($_POST['description'] ?? '')),
                    'scheduled_at'       => $_POST['scheduled_at'] ?? null,
                    'expected_end'       => $_POST['expected_end'] ?? null,
                    'also_publish_feed'  => !empty($_POST['also_publish_feed']),
                ]);
                if ($schedRes['ok']) {
                    setFlash('success', "Đã lên Lịch bảo trì [#{$schedRes['maintenance_id']}] từ thông báo Phòng IT #{$aid}.");
                } else {
                    setFlash('danger', $schedRes['error'] ?? 'Không thể lên lịch bảo trì từ thông báo CNTT.');
                }
                break;

            case 'it_channel_restore_normal':
                $aid = (int) ($_POST['announcement_id'] ?? 0);
                $restRes = restoreNormalFromItAnnouncement($pdo, $aid, $adminId, $adminName, [
                    'service_id' => !empty($_POST['service_id']) ? (int) $_POST['service_id'] : null,
                    'note'       => trim((string) ($_POST['note'] ?? '')),
                ]);
                if ($restRes['ok']) {
                    setFlash(
                        'success',
                        "Đã khôi phục hệ thống về bình thường từ thông báo Phòng IT #{$aid}: đóng {$restRes['resolved_incidents']} sự cố, hoàn tất {$restRes['completed_maintenances']} lịch bảo trì và khôi phục {$restRes['restored_services']} dịch vụ về Hoạt động tốt."
                    );
                } else {
                    setFlash('danger', $restRes['error'] ?? 'Không thể khôi phục trạng thái bình thường.');
                }
                break;

            case 'it_channel_update_status':
                $aid = (int) ($_POST['announcement_id'] ?? 0);
                $st  = trim((string) ($_POST['status'] ?? ''));
                if ($aid > 0 && $st === 'delete') {
                    $pdo->prepare('DELETE FROM it_channel_announcements WHERE id = :id')->execute([':id' => $aid]);
                    logAction($pdo, $adminId, $adminName, 'it_channel_delete', 'it_channel', $aid, "Xóa thông báo Phòng ban IT #{$aid}");
                    setFlash('success', "Đã xóa thông báo Phòng ban IT #{$aid}.");
                } elseif ($aid > 0 && in_array($st, ['new', 'published', 'archived'], true)) {
                    $pub = $st === 'published' ? 1 : 0;
                    $pdo->prepare('UPDATE it_channel_announcements SET status = :st, published_to_students = :pub, processed_by = :pby, updated_at = NOW() WHERE id = :id')
                        ->execute([':st' => $st, ':pub' => $pub, ':pby' => $adminId, ':id' => $aid]);
                    logAction($pdo, $adminId, $adminName, 'it_channel_status', 'it_channel', $aid, "Cập nhật thông báo Phòng ban IT #{$aid} -> {$st}");
                    setFlash('success', $st === 'published' ? "Đã phát hành bản tin #{$aid} tới Sinh viên." : "Đã lưu trữ thông báo #{$aid}.");
                }
                break;

            case 'it_channel_save_config':
                $curCfg = getItChannelConfig($pdo);
                $newCfg = [
                    'enabled'              => !empty($_POST['enabled']),
                    'auto_publish_trusted' => !empty($_POST['auto_publish_trusted']),
                    'webhook_key'          => !empty($_POST['regenerate_key']) ? bin2hex(random_bytes(16)) : $curCfg['webhook_key'],
                ];
                saveItChannelConfig($pdo, $newCfg, $adminId);
                logAction($pdo, $adminId, $adminName, 'it_channel_config', 'it_channel', null, !empty($_POST['regenerate_key']) ? 'Tạo lại khóa bí mật Webhook Kênh CNTT' : 'Cập nhật cấu hình Kênh tiếp nhận tin Phòng ban IT');
                setFlash('success', !empty($_POST['regenerate_key']) ? 'Đã tạo lại khóa xác thực X-IT-Channel-Key mới.' : 'Đã lưu cấu hình Kênh tiếp nhận tin Phòng ban IT.');
                break;

            // ── CẬP NHẬT TRẠNG THÁI SỰ CỐ THEO HÀNG ĐỢI FIFO ─────────────────
            case 'update_fifo_incident':
                $reportId  = (int) ($_POST['report_id'] ?? 0);
                $newStatus = trim($_POST['status'] ?? '');
                $adminNote = trim($_POST['admin_note'] ?? '');

                $allowedStatuses = ['pending', 'in_progress', 'resolved', 'rejected'];
                if ($reportId <= 0 || !in_array($newStatus, $allowedStatuses, true)) {
                    setFlash('danger', 'Mã sự cố hoặc trạng thái cập nhật không hợp lệ.');
                    break;
                }

                $stmt = $pdo->prepare(
                    'SELECT ir.id, ir.title, ir.status, ir.reporter_name, ir.reporter_email,
                            COALESCE(s.name, "Hệ thống chung") AS service_name
                     FROM incident_reports ir
                     LEFT JOIN services s ON s.id = ir.service_id
                     WHERE ir.id = :id'
                );
                $stmt->execute([':id' => $reportId]);
                $rep = $stmt->fetch();

                if (!$rep) {
                    setFlash('danger', 'Không tìm thấy sự cố.');
                    break;
                }

                $previousStatus = (string) ($rep['status'] ?? '');
                $upStmt = $pdo->prepare('UPDATE incident_reports SET status = :status, admin_note = :note, updated_at = NOW() WHERE id = :id');
                $upStmt->execute([':status' => $newStatus, ':note' => $adminNote, ':id' => $reportId]);

                $emailMsg = '';
                $recipients = getReportAllRecipients($pdo, $reportId);
                if ($newStatus === 'resolved' && $previousStatus !== 'resolved' && !empty($recipients)) {
                    $sentCnt = 0;
                    foreach ($recipients as $rcp) {
                        $mailRes = sendFifoResolvedEmail(
                            $rcp['email'],
                            $rcp['name'],
                            $reportId,
                            (string) $rep['title'],
                            (string) ($rep['service_name'] ?? 'Hệ thống chung'),
                            $adminNote
                        );
                        if (!empty($mailRes['ok'])) {
                            $sentCnt++;
                        }
                    }
                    $emailMsg = $sentCnt > 0
                        ? " Đã tự động gửi email thông báo hoàn thành tới {$sentCnt}/" . count($recipients) . ' người bị ảnh hưởng.'
                        : ' (Chưa gửi được email thông báo hoàn thành.)';
                }

                logAction($pdo, $adminId, $adminName, 'update_fifo_incident', 'incident_report', $reportId, "Đổi trạng thái sự cố FIFO [#{$reportId}] sang [{$newStatus}] - Ghi chú: {$adminNote}");
                setFlash('success', "Đã cập nhật trạng thái sự cố FIFO #{$reportId} sang [{$newStatus}] thành công!{$emailMsg}");
                break;

            // ── PHẢN HỒI NHANH CHO BÁO CÁO SINH VIÊN (KHÔNG CÔNG BỐ SỰ CỐ HỆ THỐNG) ──
            case 'quick_reply_fifo_incident':
                $reportId    = (int) ($_POST['report_id'] ?? 0);
                $quickReply  = trim((string) ($_POST['quick_reply'] ?? ''));
                $replyStatus = trim((string) ($_POST['reply_status'] ?? 'resolved'));

                $allowedReplyStatuses = ['resolved', 'in_progress', 'pending', 'rejected'];
                if ($reportId <= 0 || $quickReply === '' || !in_array($replyStatus, $allowedReplyStatuses, true)) {
                    setFlash('danger', 'Vui lòng nhập nội dung phản hồi nhanh hợp lệ.');
                    break;
                }

                $stmt = $pdo->prepare(
                    'SELECT ir.id, ir.title, ir.reporter_name, ir.reporter_email,
                            COALESCE(s.name, "Hệ thống chung") AS service_name
                     FROM incident_reports ir
                     LEFT JOIN services s ON s.id = ir.service_id
                     WHERE ir.id = :id'
                );
                $stmt->execute([':id' => $reportId]);
                $rep = $stmt->fetch();

                if (!$rep) {
                    setFlash('danger', 'Không tìm thấy báo cáo sự cố cần phản hồi.');
                    break;
                }

                $upStmt = $pdo->prepare('UPDATE incident_reports SET status = :status, admin_note = :note, updated_at = NOW() WHERE id = :id');
                $upStmt->execute([':status' => $replyStatus, ':note' => $quickReply, ':id' => $reportId]);

                $emailMsg = '';
                $recipients = getReportAllRecipients($pdo, $reportId);
                if (!empty($recipients)) {
                    $sentCnt = 0;
                    foreach ($recipients as $rcp) {
                        $mailRes = sendFifoQuickReplyEmail(
                            $rcp['email'],
                            $rcp['name'],
                            $reportId,
                            (string) $rep['title'],
                            (string) ($rep['service_name'] ?? 'Hệ thống chung'),
                            $quickReply,
                            $replyStatus
                        );
                        if (!empty($mailRes['ok'])) {
                            $sentCnt++;
                        }
                    }
                    $emailMsg = $sentCnt > 0
                        ? " Đã gửi email phản hồi tới {$sentCnt}/" . count($recipients) . ' người bị ảnh hưởng.'
                        : ' (Chưa gửi được email phản hồi.)';
                }

                logAction($pdo, $adminId, $adminName, 'quick_reply_fifo_incident', 'incident_report', $reportId, "Phản hồi nhanh báo cáo #{$reportId} [{$replyStatus}]: {$quickReply}");
                setFlash('success', "Đã gửi phản hồi nhanh cho báo cáo #{$reportId} (không công bố sự cố hệ thống).{$emailMsg}");
                break;

            // ── XÓA BÁO CÁO SỰ CỐ TRONG HÀNG ĐỢI FIFO ────────────────────────
            case 'delete_fifo_incident':
                $reportId = (int) ($_POST['report_id'] ?? 0);
                if ($reportId <= 0) {
                    setFlash('danger', 'Mã báo cáo sự cố FIFO không hợp lệ.');
                    break;
                }

                $stmt = $pdo->prepare('SELECT title FROM incident_reports WHERE id = :id');
                $stmt->execute([':id' => $reportId]);
                $repTitle = $stmt->fetchColumn();
                if ($repTitle === false) {
                    setFlash('danger', 'Không tìm thấy báo cáo sự cố trong hàng đợi FIFO.');
                    break;
                }

                $pdo->prepare('DELETE FROM incident_reports WHERE id = :id')->execute([':id' => $reportId]);
                logAction($pdo, $adminId, $adminName, 'delete_fifo_incident', 'incident_report', $reportId, "Xóa báo cáo FIFO #{$reportId}: {$repTitle}");
                setFlash('success', "Đã xóa báo cáo sự cố FIFO #{$reportId} khỏi hàng đợi.");
                break;

            // ── XÁC THỰC ĐĂNG KÝ NHẬN THÔNG BÁO ──────────────────────────────
            case 'verify_subscription':
                $subId = (int) ($_POST['subscription_id'] ?? 0);
                if ($subId <= 0) {
                    setFlash('danger', 'Mã đăng ký nhận thông báo không hợp lệ.');
                    break;
                }

                $stmt = $pdo->prepare('SELECT type, endpoint, token FROM subscriptions WHERE id = :id');
                $stmt->execute([':id' => $subId]);
                $sub = $stmt->fetch();
                if (!$sub) {
                    setFlash('danger', 'Không tìm thấy đăng ký nhận thông báo.');
                    break;
                }

                $endpoint = (string) $sub['endpoint'];
                $pdo->prepare('UPDATE subscriptions SET verified = 1, verified_at = NOW() WHERE id = :id')->execute([':id' => $subId]);
                logAction($pdo, $adminId, $adminName, 'verify_subscription', 'subscription', $subId, "Xác thực thủ công kênh nhận thông báo: {$endpoint}");

                $activationNote = '';
                if (($sub['type'] ?? 'email') === 'email') {
                    $mailRes = sendSubscriberActivationEmail($endpoint, (string) ($sub['token'] ?? ''));
                    if (!empty($mailRes['success'])) {
                        $activationNote = ' Đã gửi email xác nhận kích hoạt.';
                    }
                }
                setFlash('success', "Đã kích hoạt nhận thông báo cho {$endpoint}!{$activationNote}");
                break;

            // ── GỬI THỬ THÔNG BÁO QUA EMAIL / SLACK ──────────────────────────
            case 'send_test_notification':
                $subId = (int) ($_POST['subscription_id'] ?? 0);
                if ($subId > 0) {
                    $chkStmt = $pdo->prepare('SELECT id, verified, endpoint FROM subscriptions WHERE id = :id');
                    $chkStmt->execute([':id' => $subId]);
                    $subRow = $chkStmt->fetch();
                    if (!$subRow) {
                        setFlash('danger', 'Không tìm thấy kênh đăng ký nhận thông báo.');
                        break;
                    }
                    if (empty($subRow['verified'])) {
                        setFlash('warning', 'Kênh đăng ký này chưa được xác thực, không thể gửi thử thông báo.');
                        break;
                    }
                }

                $dispatchOptions = $subId > 0 ? ['subscription_id' => $subId] : [];
                $testStats = notifyVerifiedSubscribers(
                    $pdo,
                    'test_notification',
                    ['triggered_by' => $adminName],
                    $dispatchOptions
                );

                if (($testStats['total'] ?? 0) === 0) {
                    setFlash('warning', 'Chưa có kênh đăng ký nào đã xác thực để gửi thử.');
                    break;
                }

                $summary = formatNotificationSummary($testStats);
                logAction(
                    $pdo,
                    $adminId,
                    $adminName,
                    'send_test_notification',
                    'subscription',
                    $subId > 0 ? $subId : null,
                    $summary
                );
                $flashType = ($testStats['failed'] ?? 0) > 0 ? 'warning' : 'success';
                setFlash($flashType, "Gửi thử thông báo hoàn tất: {$summary}");
                break;

            // ── XÓA ĐĂNG KÝ NHẬN THÔNG BÁO ───────────────────────────────────
            case 'delete_subscription':
                $subId = (int) ($_POST['subscription_id'] ?? 0);
                if ($subId <= 0) {
                    setFlash('danger', 'Mã đăng ký nhận thông báo không hợp lệ.');
                    break;
                }

                $stmt = $pdo->prepare('SELECT endpoint FROM subscriptions WHERE id = :id');
                $stmt->execute([':id' => $subId]);
                $endpoint = $stmt->fetchColumn();
                if ($endpoint === false) {
                    setFlash('danger', 'Không tìm thấy đăng ký nhận thông báo.');
                    break;
                }

                $pdo->prepare('DELETE FROM subscriptions WHERE id = :id')->execute([':id' => $subId]);
                logAction($pdo, $adminId, $adminName, 'delete_subscription', 'subscription', $subId, "Xóa đăng ký nhận thông báo: {$endpoint}");
                setFlash('success', "Đã xóa kênh nhận thông báo {$endpoint}.");
                break;

            // ── CẬP NHẬT HỒ SƠ CÁ NHÂN (ADMIN / EDITOR) ──────────────────────
            case 'update_own_profile':
                $fullName = trim($_POST['full_name'] ?? '');
                $email    = trim($_POST['email'] ?? '');

                if ($fullName === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    setFlash('danger', 'Vui lòng nhập đầy đủ họ tên và địa chỉ email hợp lệ.');
                    break;
                }

                $dupEmailStmt = $pdo->prepare('SELECT id FROM users WHERE email = :email AND id != :id LIMIT 1');
                $dupEmailStmt->execute([':email' => $email, ':id' => $adminId]);
                if ($dupEmailStmt->fetch()) {
                    setFlash('danger', 'Email này đã được sử dụng bởi một tài khoản khác.');
                    break;
                }

                $pdo->prepare(
                    'UPDATE users SET full_name = :fn, email = :email, updated_at = NOW() WHERE id = :id'
                )->execute([
                    ':fn'    => $fullName,
                    ':email' => $email,
                    ':id'    => $adminId,
                ]);
                $_SESSION['admin_name'] = $fullName;
                $adminName = $fullName;
                logAction($pdo, $adminId, $adminName, 'update_own_profile', 'user', $adminId, "Cập nhật hồ sơ cá nhân ({$email})");
                setFlash('success', 'Đã cập nhật thông tin hồ sơ cá nhân thành công!');
                break;

            // ── TỰ ĐỔI MẬT KHẨU CÁ NHÂN (ADMIN / EDITOR) ─────────────────────
            case 'change_own_password':
                $currentPass = $_POST['current_password'] ?? '';
                $newPass     = $_POST['new_password'] ?? '';
                $confirmPass = $_POST['confirm_password'] ?? '';

                if ($currentPass === '' || strlen($newPass) < 6) {
                    setFlash('danger', 'Mật khẩu mới phải có ít nhất 6 ký tự và phải nhập mật khẩu hiện tại.');
                    break;
                }
                if ($newPass !== $confirmPass) {
                    setFlash('danger', 'Xác nhận mật khẩu mới không khớp.');
                    break;
                }

                $pwStmt = $pdo->prepare('SELECT password FROM users WHERE id = :id LIMIT 1');
                $pwStmt->execute([':id' => $adminId]);
                $currentHash = (string) $pwStmt->fetchColumn();
                if ($currentHash === '' || !password_verify($currentPass, $currentHash)) {
                    setFlash('danger', 'Mật khẩu hiện tại không chính xác.');
                    break;
                }
                if (password_verify($newPass, $currentHash)) {
                    setFlash('danger', 'Mật khẩu mới phải khác mật khẩu hiện tại.');
                    break;
                }

                $newHash = password_hash($newPass, PASSWORD_DEFAULT);
                $pdo->prepare('UPDATE users SET password = :pw, remember_token = NULL, updated_at = NOW() WHERE id = :id')->execute([
                    ':pw' => $newHash,
                    ':id' => $adminId,
                ]);
                if (!empty($_COOKIE['status_admin_remember'])) {
                    setcookie('status_admin_remember', '', [
                        'expires' => time() - 3600,
                        'path' => '/',
                        'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                            || (int) ($_SERVER['SERVER_PORT'] ?? 80) === 443,
                        'httponly' => true,
                        'samesite' => 'Lax',
                    ]);
                }
                logAction($pdo, $adminId, $adminName, 'change_own_password', 'user', $adminId, 'Tự đổi mật khẩu đăng nhập thành công');
                setFlash('success', 'Đã đổi mật khẩu tài khoản của bạn thành công!');
                break;

            // ── CẤU HÌNH TRỢ LÝ ẢO AI (AI ASSISTANT SETTINGS) ─────────────────
            case 'save_ai_settings':
                require_once __DIR__ . '/../config/ai_config.php';
                $submittedApiKey = trim($_POST['gemini_api_key'] ?? '');
                $model = trim($_POST['gemini_model'] ?? 'gemini-1.5-flash');
                $preferOffline = !empty($_POST['prefer_smart_offline']);
                $soundEnabled = !empty($_POST['sound_enabled']);

                if (!isAllowedGeminiModel($model)) {
                    setFlash('danger', 'Mô hình AI không hợp lệ. Vui lòng chọn một trong các mô hình được hỗ trợ.');
                    break;
                }
                $apiKey = $submittedApiKey;
                if ($apiKey === '') {
                    $apiKey = (string) ($aiSettings['gemini_api_key'] ?? '');
                }
                if ($apiKey !== '' && preg_match('/\s/', $apiKey)) {
                    setFlash('danger', 'Google Gemini API Key không được chứa khoảng trắng.');
                    break;
                }

                saveAiSettings([
                    'gemini_api_key'       => $apiKey,
                    'gemini_model'         => $model,
                    'prefer_smart_offline' => $preferOffline,
                    'sound_enabled'        => $soundEnabled
                ]);

                logAction($pdo, $adminId, $adminName, 'update_ai_settings', 'system_ai', 0, "Cập nhật cấu hình Trợ lý UTH (Model: {$model})");
                setFlash('success', 'Đã lưu cấu hình Trợ lý Ảo UTH STATUS thành công!');
                break;
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[Admin Index Action Error] ' . $e->getMessage());
        setFlash('danger', 'Lỗi hệ thống khi xử lý thao tác. Vui lòng thử lại sau.');
    }

    $targetHash = '';
    if (in_array($action, ['create_user', 'reset_user_password', 'update_user_role', 'toggle_user_status', 'delete_user', 'purge_expired_students', 'approve_reset_request', 'cancel_reset_request', 'verify_subscription', 'delete_subscription', 'send_test_notification'], true)) {
        $targetHash = '#tab-subscribers';
    } elseif (in_array($action, ['create_incident', 'update_incident', 'add_incident_update', 'resolve_incident', 'delete_incident'], true)) {
        $targetHash = '#tab-incidents';
    } elseif (in_array($action, ['create_maintenance', 'update_maintenance', 'update_maintenance_status', 'delete_maintenance', 'update_maintenance_lock'], true)) {
        $targetHash = '#tab-maintenances';
    } elseif (in_array($action, ['create_group', 'update_group', 'delete_group'], true)) {
        $targetHash = '#tab-groups';
    } elseif (in_array($action, ['update_fifo_incident', 'quick_reply_fifo_incident', 'delete_fifo_incident'], true)) {
        $targetHash = '#tab-fifo-incidents';
    } elseif (in_array($action, ['it_channel_test_ingest', 'it_channel_publish_incident', 'it_channel_schedule_maintenance', 'it_channel_restore_normal', 'it_channel_update_status', 'it_channel_save_config'], true)) {
        $targetHash = '#tab-it-channel';
    } elseif ($action === 'save_ai_settings') {
        $targetHash = '#tab-ai-assistant';
    }

    header('Location: index.php' . $targetHash);
    exit;
}

// ── 5. Fetch Data for Display ────────────────────────────────
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

// System Overview Counts
$adminMetrics = getSystemMetrics($pdo);
$totalServices = (int) $adminMetrics['total_services'];
$operationalCount = (int) $adminMetrics['operational_count'];
$outageCount = (int) $adminMetrics['troubled_services_count'];
$maintenanceCount = (int) $adminMetrics['maintenance_services_count'];
$activeIncidentsCount = (int) $adminMetrics['effective_active_incidents'];
$effectiveMaintenanceCount = (int) $adminMetrics['effective_maintenances_count'];
$totalSubscribers = (int) $pdo->query('SELECT COUNT(*) FROM subscriptions WHERE verified = 1')->fetchColumn();

$profileStmt = $pdo->prepare('SELECT id, username, full_name, email, role FROM users WHERE id = :id LIMIT 1');
$profileStmt->execute([':id' => $adminId]);
$currentAdminUser = $profileStmt->fetch() ?: [
    'id'        => $adminId,
    'username'  => '',
    'full_name' => $adminName,
    'email'     => '',
    'role'      => $adminRole,
];

// Fetch Groups and Services
$groups = $pdo->query('SELECT * FROM service_groups ORDER BY sort_order ASC, id ASC')->fetchAll();

$servicesStmt = $pdo->query(
    'SELECT s.*, g.name AS group_name
     FROM services s
     LEFT JOIN service_groups g ON g.id = s.group_id
     ORDER BY g.sort_order ASC, s.sort_order ASC, s.id ASC'
);
$services = $servicesStmt->fetchAll();

// Fetch Incidents with updates
ensureIncidentEtaWorkaroundColumns($pdo);
$incidentsStmt = $pdo->query(
    'SELECT i.*, u.username AS creator_name,
            GROUP_CONCAT(DISTINCT s.name ORDER BY s.name SEPARATOR ", ") AS affected_services,
            GROUP_CONCAT(DISTINCT s.id) AS affected_service_ids
     FROM incidents i
     LEFT JOIN users u ON u.id = i.created_by
     LEFT JOIN incident_services isc ON isc.incident_id = i.id
     LEFT JOIN services s ON s.id = isc.service_id
     GROUP BY i.id
     ORDER BY (i.status != "resolved") DESC, i.started_at DESC'
);
$incidents = $incidentsStmt->fetchAll();

// Fetch incident updates
$updatesStmt = $pdo->query(
    'SELECT iu.*, u.username AS author
     FROM incident_updates iu
     LEFT JOIN users u ON u.id = iu.created_by
     ORDER BY iu.created_at ASC'
);
$allUpdates = $updatesStmt->fetchAll();
$incidentUpdates = [];
foreach ($allUpdates as $upd) {
    $incidentUpdates[$upd['incident_id']][] = $upd;
}

// Fetch Maintenances
$maintenancesStmt = $pdo->query(
    'SELECT m.*, u.username AS creator_name,
            GROUP_CONCAT(DISTINCT s.name ORDER BY s.name SEPARATOR ", ") AS affected_services,
            GROUP_CONCAT(DISTINCT s.id) AS affected_service_ids
     FROM maintenances m
     LEFT JOIN users u ON u.id = m.created_by
     LEFT JOIN maintenance_services ms ON ms.maintenance_id = m.id
     LEFT JOIN services s ON s.id = ms.service_id
     GROUP BY m.id
     ORDER BY (m.status = "in_progress") DESC, (m.status = "scheduled") DESC, m.scheduled_at DESC'
);
$maintenances = $maintenancesStmt->fetchAll();
$siteLockState = getActiveMaintenanceLockState($pdo);

// Fetch Subscriptions (All)
$subscribers = $pdo->query('SELECT * FROM subscriptions ORDER BY created_at DESC LIMIT 200')->fetchAll();

// Fetch Users (All Accounts: Sinh viên, Editor, Admin)
$totalUsersCount = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
$allUsers = [];
$resetRequests = [];
$pendingResetCount = 0;

if ($adminRole === 'admin') {
    $allUsers = $pdo->query(
        'SELECT id, username, full_name, email, role, status, expires_at, created_at
         FROM users
         ORDER BY id DESC'
    )->fetchAll();

    // Chỉ Admin được xem yêu cầu đặt lại mật khẩu và mật khẩu tạm đã cấp.
    $resetRequests = $pdo->query(
        'SELECT prr.*, u.full_name AS user_fullname, u.email AS user_email, u.role AS user_role
         FROM password_reset_requests prr
         LEFT JOIN users u ON u.id = prr.user_id
         ORDER BY (prr.status = "pending") DESC, prr.created_at DESC'
    )->fetchAll();
    $pendingResetCount = count(array_filter($resetRequests, fn($r) => $r['status'] === 'pending'));
}

// Fetch Activity Logs (Audit Trail)
$activityLogs = $pdo->query(
    'SELECT * FROM activity_logs ORDER BY created_at DESC LIMIT 200'
)->fetchAll();
$auditActionTypes = array_values(array_unique(array_filter(array_column($activityLogs, 'action'))));
sort($auditActionTypes);

// Fetch Status History
$statusHistory = $pdo->query(
    'SELECT ssh.*, s.name as service_name, u.username as changer_name
     FROM service_status_history ssh
     LEFT JOIN services s ON s.id = ssh.service_id
     LEFT JOIN users u ON u.id = ssh.changed_by
     ORDER BY ssh.created_at DESC LIMIT 100'
)->fetchAll();

// Analytics / Uptime calculation for 90 days per service (dùng chung công thức với Sinh viên & API)
$unifiedAnalytics = computeServicesUptimeAnalytics($pdo, $services);
$analyticsData = array_values($unifiedAnalytics['per_service']);

// Thống kê tổng hợp toàn hệ thống 90 ngày (Executive SLA Metrics)
$systemAvgUptime = (float) $unifiedAnalytics['system_avg_uptime'];
$totalSystemDowntimeMin = (int) $unifiedAnalytics['total_downtime_min'];
$totalSystemDowntimeHours = round($totalSystemDowntimeMin / 60, 1);
$totalIncidents90d = (int) $pdo->query('SELECT COUNT(*) FROM incidents WHERE started_at >= NOW() - INTERVAL 90 DAY')->fetchColumn();
$totalMaintenances90d = (int) $pdo->query('SELECT COUNT(*) FROM maintenances WHERE scheduled_at >= NOW() - INTERVAL 90 DAY')->fetchColumn();
$mttrAvgMinutes = (int) ($pdo->query('SELECT ROUND(AVG(TIMESTAMPDIFF(MINUTE, started_at, resolved_at))) FROM incidents WHERE status = "resolved" AND resolved_at IS NOT NULL AND started_at >= NOW() - INTERVAL 90 DAY')->fetchColumn() ?: 58);

// Phân bố cơ cấu mức độ sự cố
$sevCritCount = (int) $pdo->query("SELECT COUNT(*) FROM incidents WHERE severity = 'critical' AND started_at >= NOW() - INTERVAL 90 DAY")->fetchColumn();
$sevMajorCount = (int) $pdo->query("SELECT COUNT(*) FROM incidents WHERE severity = 'major' AND started_at >= NOW() - INTERVAL 90 DAY")->fetchColumn();
$sevMinorCount = (int) $pdo->query("SELECT COUNT(*) FROM incidents WHERE severity = 'minor' AND started_at >= NOW() - INTERVAL 90 DAY")->fetchColumn();
$perfectServiceCount = count(array_filter($analyticsData, fn($s) => $s['incident_count'] === 0));

// Thống kê xu hướng sự cố & bảo trì 3 tháng gần nhất (Monthly Trends)
$monthlyTrends = [];
for ($i = 2; $i >= 0; $i--) {
    $mLabel = date('m/Y', strtotime("-$i month"));
    $mKey = date('Y-m', strtotime("-$i month"));
    
    $stmtMInc = $pdo->prepare("SELECT COUNT(*) FROM incidents WHERE DATE_FORMAT(started_at, '%Y-%m') = :m");
    $stmtMInc->execute([':m' => $mKey]);
    $incCnt = (int) $stmtMInc->fetchColumn();

    $stmtMMaint = $pdo->prepare("SELECT COUNT(*) FROM maintenances WHERE DATE_FORMAT(scheduled_at, '%Y-%m') = :m");
    $stmtMMaint->execute([':m' => $mKey]);
    $maintCnt = (int) $stmtMMaint->fetchColumn();

    $monthlyTrends[] = [
        'label' => 'Tháng ' . $mLabel,
        'incidents' => $incCnt,
        'maintenances' => $maintCnt
    ];
}

// Kênh tiếp nhận thông báo từ Bộ phận CNTT (kèm trạng thái tiến độ IT & sự cố/bảo trì liên kết)
$itChannelConfig = getItChannelConfig($pdo);
$itChannelItems = [];
$itChannelNewCount = 0;
try {
    $itChannelItems = fetchItDepartmentAnnouncements($pdo, null, 60);
    $itChannelNewCount = count(array_filter($itChannelItems, fn($x) => ($x['status'] ?? '') === 'new'));
} catch (Throwable $e) {
    error_log('[Admin IT Channel Fetch Error] ' . $e->getMessage());
}
$itChannelEndpointUrl = rtrim(detectAppBaseUrl(), '/') . '/api/it_channel.php';

// ── 6. Fetch FIFO Incident Reports (Thứ tự ưu tiên báo trước xử lý trước) ─────
$fifoIncidentsStmt = $pdo->query('
    SELECT ir.*, COALESCE(s.name, "Hệ thống chung") AS service_name, COALESCE(s.icon, "fa-server") AS service_icon
    FROM incident_reports ir
    LEFT JOIN services s ON ir.service_id = s.id
    ORDER BY 
        CASE WHEN ir.status NOT IN ("resolved", "rejected") THEN 0 ELSE 1 END ASC,
        ir.created_at ASC
');
$fifoIncidents = $fifoIncidentsStmt->fetchAll();
$fifoReportIds = array_map(static fn($r) => (int) $r['id'], $fifoIncidents);
$fifoSupporterCounts = getSupporterCountsMap($pdo, $fifoReportIds);
$fifoSupportersMap = getSupportersMapByReportIds($pdo, $fifoReportIds);
$pendingAffectedFifo = 0;
foreach ($fifoIncidents as &$fiRow) {
    $fSupCnt = $fifoSupporterCounts[(int) $fiRow['id']] ?? 0;
    $fiRow['supporter_count'] = $fSupCnt;
    $fiRow['affected_count'] = 1 + $fSupCnt;
    if (in_array($fiRow['status'], ['pending', 'in_progress', 'triaged', 'confirmed'], true)) {
        $pendingAffectedFifo += (int) $fiRow['affected_count'];
    }
}
unset($fiRow);
$pendingFifoCount = count(array_filter($fifoIncidents, fn($r) => in_array($r['status'], ['pending', 'in_progress', 'triaged', 'confirmed'], true)));

// ── 8. Fetch AI Assistant Settings ───────────────────────────────────────────
require_once __DIR__ . '/../config/ai_config.php';
$aiSettings = loadAiSettings();
?>
<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover" />
  <title>Quản trị hệ thống – UTH STATUS</title>
  <meta name="robots" content="noindex, nofollow" />
  <meta name="theme-color" content="#0F6E66" />
  <meta name="mobile-web-app-capable" content="yes" />
  <meta name="apple-mobile-web-app-capable" content="yes" />
  <meta name="apple-mobile-web-app-status-bar-style" content="default" />
  <link rel="manifest" href="../manifest.json" />
  <link rel="icon" type="image/x-icon" href="../favicon.ico" />
  <link rel="apple-touch-icon" sizes="180x180" href="../assets/img/icons/apple-touch-icon.png" />
  <!-- Bootstrap 5.3 CDN -->
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" />
  <!-- Font Awesome 6 -->
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" />
  <!-- Chart.js CDN -->
  <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
  <!-- Custom Admin Stylesheet -->
  <link rel="stylesheet" href="../assets/css/style.css?v=4.2" />
  <!-- AI Chatbot Stylesheet -->
  <link rel="stylesheet" href="../assets/css/ai_chat.css?v=3.1" />
  <!-- Admin Dashboard Stylesheet -->
  <link rel="stylesheet" href="../assets/css/admin.css?v=3.5" />
</head>
<body class="admin-dashboard">

  <div class="admin-sidebar-backdrop" onclick="toggleAdminSidebar(true)"></div>

  <div class="admin-shell">
    <!-- ══════════════════════════════════════════════════════════
       LEFT SIDEBAR NAVIGATION
    ══════════════════════════════════════════════════════════════ -->
    <aside class="admin-sidebar" id="adminSidebar" aria-label="Điều hướng Quản trị">
      <div class="admin-sidebar-brand">
        <a href="index.php" class="admin-brand-link text-decoration-none">
          <div class="uth-brand-wordmark-wrap">
            <img src="../assets/img/uth-status-logo.svg?v=2" alt="UTH STATUS" class="uth-logo-light" />
            <img src="../assets/img/uth-status-logo-dark.svg?v=2" alt="UTH STATUS" class="uth-logo-dark" />
            <span class="visually-hidden">UTH STATUS</span>
            <div class="admin-brand-sub">Quản trị hệ thống CNTT</div>
          </div>
        </a>
        <button type="button" class="btn-admin-ghost btn-admin-icon d-lg-none" onclick="toggleAdminSidebar(true)" aria-label="Đóng menu">
          <i class="fa-solid fa-xmark"></i>
        </button>
      </div>

      <div class="admin-sidebar-scroll">
        <div class="admin-sidebar-section">Vận hành</div>
        <ul class="nav flex-column admin-sidebar-nav" id="adminTabs" role="tablist">
          <li class="nav-item">
            <button class="nav-link active" data-bs-toggle="pill" data-bs-target="#tab-services" type="button">
              <span class="d-flex align-items-center gap-2">
                <i class="fa-solid fa-server"></i>
                <span class="admin-nav-label">Quản lý Dịch vụ</span>
              </span>
            </button>
          </li>
          <li class="nav-item">
            <button class="nav-link" data-bs-toggle="pill" data-bs-target="#tab-incidents" type="button" title="Sự cố chính thức công bố trên trang trạng thái toàn trường">
              <span class="d-flex align-items-center gap-2">
                <i class="fa-solid fa-triangle-exclamation"></i>
                <span class="admin-nav-label">Sự cố Công bố</span>
              </span>
              <?php if ($activeIncidentsCount > 0): ?>
                <span class="admin-nav-count is-alert"><?= $activeIncidentsCount ?></span>
              <?php endif; ?>
            </button>
          </li>
          <li class="nav-item">
            <button class="nav-link" data-bs-toggle="pill" data-bs-target="#tab-maintenances" type="button">
              <span class="d-flex align-items-center gap-2">
                <i class="fa-solid fa-screwdriver-wrench"></i>
                <span class="admin-nav-label">Lịch Bảo trì</span>
              </span>
              <?php if ($effectiveMaintenanceCount > 0): ?>
                <span class="admin-nav-count is-warn"><?= $effectiveMaintenanceCount ?></span>
              <?php endif; ?>
            </button>
          </li>
          <li class="nav-item">
            <button class="nav-link" data-bs-toggle="pill" data-bs-target="#tab-fifo-incidents" type="button" title="Báo cáo lỗi do sinh viên/giảng viên gửi lên chờ IT duyệt">
              <span class="d-flex align-items-center gap-2">
                <i class="fa-solid fa-list-ol"></i>
                <span class="admin-nav-label">Báo cáo Sinh viên</span>
              </span>
              <?php if ($pendingFifoCount > 0): ?>
                <span class="admin-nav-count is-alert" title="Có <?= $pendingFifoCount ?> sự cố đang chờ xử lý"><?= $pendingFifoCount ?></span>
              <?php endif; ?>
            </button>
          </li>
          <li class="nav-item">
            <button class="nav-link" data-bs-toggle="pill" data-bs-target="#tab-it-channel" type="button" title="Tự động tiếp nhận thông báo đẩy từ Bộ phận CNTT nhà trường">
              <span class="d-flex align-items-center gap-2">
                <i class="fa-solid fa-tower-broadcast"></i>
                <span class="admin-nav-label">Kênh Tin CNTT</span>
              </span>
              <?php if ($itChannelNewCount > 0): ?>
                <span class="admin-nav-count is-warn" title="Có <?= $itChannelNewCount ?> thông báo CNTT mới nhận"><?= $itChannelNewCount ?></span>
              <?php endif; ?>
            </button>
          </li>

          <li class="admin-sidebar-section">Hệ thống &amp; Báo cáo</li>
          <li class="nav-item">
            <button class="nav-link" data-bs-toggle="pill" data-bs-target="#tab-groups" type="button">
              <span class="d-flex align-items-center gap-2">
                <i class="fa-solid fa-layer-group"></i>
                <span class="admin-nav-label">Nhóm Dịch vụ</span>
              </span>
            </button>
          </li>
          <li class="nav-item">
            <button class="nav-link" data-bs-toggle="pill" data-bs-target="#tab-reports" type="button">
              <span class="d-flex align-items-center gap-2">
                <i class="fa-solid fa-chart-column"></i>
                <span class="admin-nav-label">Báo cáo &amp; Độ ổn định</span>
              </span>
            </button>
          </li>
          <li class="nav-item">
            <button class="nav-link" data-bs-toggle="pill" data-bs-target="#tab-ai-assistant" type="button">
              <span class="d-flex align-items-center gap-2">
                <i class="fa-solid fa-robot"></i>
                <span class="admin-nav-label">Trợ Lý Ảo AI</span>
              </span>
            </button>
          </li>

          <li class="admin-sidebar-section">Quản trị</li>
          <li class="nav-item">
            <button class="nav-link" data-bs-toggle="pill" data-bs-target="#tab-audit" type="button">
              <span class="d-flex align-items-center gap-2">
                <i class="fa-solid fa-clock-rotate-left"></i>
                <span class="admin-nav-label">Nhật ký Hoạt động</span>
              </span>
            </button>
          </li>
          <?php if ($adminRole === 'admin'): ?>
            <li class="nav-item">
              <button class="nav-link" data-bs-toggle="pill" data-bs-target="#tab-subscribers" type="button">
                <span class="d-flex align-items-center gap-2">
                  <i class="fa-solid fa-users-gear"></i>
                  <span class="admin-nav-label">Quản lý tài khoản</span>
                </span>
                <?php if ($pendingResetCount > 0): ?>
                  <span class="admin-nav-count is-alert" title="Có <?= $pendingResetCount ?> yêu cầu cấp lại mật khẩu"><?= $pendingResetCount ?></span>
                <?php endif; ?>
              </button>
            </li>
          <?php endif; ?>
        </ul>
      </div>

      <div class="admin-sidebar-footer d-flex flex-column gap-1">
        <form method="POST" action="index.php" class="d-sm-none">
          <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
          <input type="hidden" name="action" value="run_health_check" />
          <button type="submit" class="admin-sidebar-link w-100 border-0 bg-transparent text-start">
            <i class="fa-solid fa-heart-pulse text-success"></i>
            <span>Chạy kiểm tra nhanh</span>
          </button>
        </form>
        <button type="button" class="admin-sidebar-link w-100 border-0 bg-transparent text-start d-sm-none"
                data-bs-toggle="modal" data-bs-target="#modalAdminProfile" onclick="toggleAdminSidebar(true)">
          <i class="fa-solid fa-user-gear"></i>
          <span>Hồ sơ &amp; Đổi mật khẩu</span>
        </button>
        <a href="../index.php" class="admin-sidebar-link" title="Chuyển sang xem Trang Lịch Dịch Vụ bên ngoài">
          <i class="fa-solid fa-arrow-up-right-from-square"></i>
          <span>Xem Trang Lịch Dịch Vụ</span>
        </a>
      </div>
    </aside>

    <!-- ══════════════════════════════════════════════════════════
       MAIN WORKSPACE
    ══════════════════════════════════════════════════════════════ -->
    <div class="admin-main">
      <header class="admin-topbar">
        <div class="d-flex align-items-center gap-2">
          <button type="button" class="btn-admin-ghost btn-admin-icon d-lg-none" onclick="toggleAdminSidebar()" aria-label="Mở menu">
            <i class="fa-solid fa-bars"></i>
          </button>
          <span class="admin-section-title" id="adminCurrentSectionTitle">Quản lý Dịch vụ</span>
        </div>

        <div class="d-flex align-items-center gap-2">
          <?php if ($adminRole === 'admin'): ?>
            <?php $isTopLocked = !empty($siteLockState['locked']); ?>
            <form method="POST" action="index.php" class="d-inline"
                  onsubmit="return confirm('<?= $isTopLocked ? 'Tắt chế độ bảo trì để mở lại chính trang web UTH STATUS cho sinh viên truy cập bình thường?' : 'Khóa bảo trì CHÍNH trang web UTH STATUS (www.uthstatus.id.vn) ngay lập tức? Thao tác này không ảnh hưởng đến các dịch vụ CNTT khác của trường (HTTP 503).' ?>');">
              <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
              <input type="hidden" name="action" value="update_maintenance_lock" />
              <input type="hidden" name="lock_mode" value="<?= $isTopLocked ? 'unlock_now' : 'lock_now' ?>" />
              <button type="submit" id="btnTopbarMasterLock"
                      class="btn btn-sm <?= $isTopLocked ? 'btn-danger' : 'btn-outline-danger' ?> fw-700 d-inline-flex align-items-center gap-1"
                      title="<?= $isTopLocked ? 'Trang web UTH STATUS đang khóa bảo trì — Bấm để mở lại' : 'Khóa bảo trì chỉ dành cho chính trang web UTH STATUS (không ảnh hưởng dịch vụ khác)' ?>">
                <i class="fa-solid <?= $isTopLocked ? 'fa-circle-check' : 'fa-screwdriver-wrench' ?>"></i>
                <span class="d-none d-sm-inline"><?= $isTopLocked ? 'Đang bảo trì (Tắt)' : 'Bảo trì' ?></span>
                <span class="d-sm-none"><?= $isTopLocked ? 'Tắt bảo trì' : 'Bảo trì' ?></span>
              </button>
            </form>
          <?php endif; ?>
          <!-- Nút chạy Health Check tự động -->
          <form method="POST" action="index.php" class="d-inline">
            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
            <input type="hidden" name="action" value="run_health_check" />
            <button type="submit" class="btn-admin-ghost d-none d-sm-inline-flex" title="Kiểm tra kết nối và độ trễ các dịch vụ">
              <i class="fa-solid fa-heart-pulse text-success"></i>
              <span>Kiểm tra nhanh</span>
            </button>
          </form>

          <button type="button" class="btn-admin-ghost btn-admin-icon" onclick="toggleUtcTheme()" title="Chuyển đổi giao diện Sáng / Tối" aria-label="Chuyển đổi giao diện Sáng / Tối">
            <i id="iconThemeToggle" class="fa-regular fa-moon"></i>
          </button>

          <div class="admin-user-chip d-none d-md-flex">
            <?php if ($adminRole === 'admin'): ?>
              <span class="badge-role-admin">Admin</span>
            <?php else: ?>
              <span class="admin-group-tag">Sinh viên</span>
            <?php endif; ?>
          </div>

          <button type="button" class="btn-admin-ghost d-inline-flex align-items-center gap-1" data-bs-toggle="modal" data-bs-target="#modalAdminProfile" title="Hồ sơ cá nhân &amp; Đổi mật khẩu" aria-label="Hồ sơ cá nhân và Đổi mật khẩu">
            <i class="fa-solid fa-user-gear"></i>
            <span class="d-none d-sm-inline">Tài khoản</span>
          </button>

          <a href="logout.php" class="btn-admin-ghost is-danger" title="Đăng xuất">
            <i class="fa-solid fa-right-from-bracket"></i>
            <span class="d-none d-sm-inline">Đăng xuất</span>
          </a>
        </div>
      </header>

      <main class="admin-content-body">

        <!-- Flash message -->
        <?php if ($flash): ?>
          <div class="alert alert-<?= htmlspecialchars($flash['type']) ?> alert-dismissible fade show d-flex align-items-center justify-content-between mb-3 py-2 px-3 small" role="alert">
            <div>
              <i class="fa-solid <?= $flash['type'] === 'success' ? 'fa-circle-check text-success' : 'fa-triangle-exclamation text-danger' ?> me-2"></i>
              <span><?= htmlspecialchars($flash['message']) ?></span>
            </div>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
          </div>
        <?php endif; ?>

        <!-- Thông báo phân quyền Sinh viên nếu áp dụng -->
        <?php if ($adminRole === 'student'): ?>
          <div class="alert alert-info py-2 px-3 small d-flex align-items-center gap-2 mb-3">
            <i class="fa-solid fa-graduation-cap fs-6 text-teal me-1"></i>
            <span>Chào mừng bạn đến với Cổng theo dõi dịch vụ UTH dành cho <strong>Sinh viên</strong>. Bạn đang xem ở chế độ tra cứu.</span>
          </div>
        <?php endif; ?>

        <!-- Compact Single-Row Metrics Strip (5 chỉ số gọn thay cho 8 thẻ pastel) -->
        <div class="admin-metrics-strip">
          <div class="admin-metric-cell" role="button" onclick="switchAdminTab('#tab-services')" title="Xem danh sách dịch vụ">
            <div class="admin-metric-label">Dịch vụ hoạt động</div>
            <div class="admin-metric-value"><?= $operationalCount ?> / <?= $totalServices ?></div>
            <div class="admin-metric-sub"><?= $outageCount ?> sự cố &bull; <?= $maintenanceCount ?> bảo trì</div>
          </div>
          <div class="admin-metric-cell" role="button" onclick="switchAdminTab('#tab-incidents')" title="Xem sự cố hệ thống">
            <div class="admin-metric-label">Sự cố công bố</div>
            <div class="admin-metric-value <?= $activeIncidentsCount > 0 ? 'text-danger' : '' ?>"><?= $activeIncidentsCount ?></div>
            <div class="admin-metric-sub">Đang xử lý</div>
          </div>
          <div class="admin-metric-cell" role="button" onclick="switchAdminTab('#tab-fifo-incidents')" title="Xem hàng đợi sự cố FIFO">
            <div class="admin-metric-label">Hàng đợi FIFO</div>
            <div class="admin-metric-value <?= $pendingFifoCount > 0 ? 'text-warning' : '' ?>"><?= $pendingFifoCount ?></div>
            <div class="admin-metric-sub">Báo cáo chờ duyệt</div>
          </div>
          <div class="admin-metric-cell" role="button" onclick="switchAdminTab('#tab-reports')" title="Xem báo cáo độ ổn định 90 ngày">
            <div class="admin-metric-label">Độ ổn định 90 ngày</div>
            <div class="admin-metric-value" style="color:var(--adm-accent)"><?= $systemAvgUptime ?>%</div>
            <div class="admin-metric-sub">Trung bình hệ thống</div>
          </div>
          <div class="admin-metric-cell" <?= $adminRole === 'admin' ? 'role="button" onclick="switchAdminTab(\'#tab-subscribers\')" title="Quản lý tài khoản"' : '' ?>>
            <div class="admin-metric-label">Quản lý tài khoản</div>
            <div class="admin-metric-value"><?= $totalUsersCount ?></div>
            <div class="admin-metric-sub"><?= $totalSubscribers ?> kênh nhận tin</div>
          </div>
        </div>

        <!-- Tab Contents -->
        <div class="tab-content" id="adminTabsContent">

          <!-- ========================================================
               TAB 1: DỊCH VỤ & QUICK STATUS CHANGE
          ======================================================== -->
          <div class="tab-pane fade show active" id="tab-services">
            <div class="utc-card p-3 p-md-4">
              <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
                <div>
                  <h5 class="fw-700 mb-0" style="color:var(--adm-text)">Danh Sách Dịch Vụ CNTT</h5>
                  <p class="text-muted small mb-0">Cập nhật nhanh trạng thái trực tiếp hoặc chỉnh sửa thông tin dịch vụ.</p>
                </div>
                <?php if ($adminRole === 'admin'): ?>
                  <button class="btn btn-sm btn-primary fw-600" style="background-color:var(--adm-accent);border-color:var(--adm-accent)" data-bs-toggle="modal" data-bs-target="#modalAddService">
                    <i class="fa-solid fa-plus me-1"></i>Thêm Dịch Vụ Mới
                  </button>
                <?php endif; ?>
              </div>

              <!-- Bộ lọc nhanh dịch vụ -->
              <div class="row g-2 align-items-center mb-3">
                <div class="col-md-5">
                  <div class="input-group input-group-sm">
                    <span class="input-group-text"><i class="fa-solid fa-magnifying-glass"></i></span>
                    <input type="text" id="svcSearchInput" class="form-control" placeholder="Tìm theo tên hoặc mô tả dịch vụ..." oninput="filterServicesTable()" />
                  </div>
                </div>
                <div class="col-md-3">
                  <select id="svcGroupFilter" class="form-select form-select-sm" onchange="filterServicesTable()">
                    <option value="all">-- Tất cả phân nhóm --</option>
                    <?php foreach ($groups as $g): ?>
                      <option value="<?= (int)$g['id'] ?>"><?= htmlspecialchars($g['name']) ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <div class="col-md-2">
                  <select id="svcStatusFilter" class="form-select form-select-sm" onchange="filterServicesTable()">
                    <option value="all">-- Tất cả trạng thái --</option>
                    <option value="operational">Hoạt động tốt</option>
                    <option value="degraded">Hiệu năng giảm</option>
                    <option value="partial_outage">Gián đoạn một phần</option>
                    <option value="major_outage">Sự cố nghiêm trọng</option>
                    <option value="maintenance">Đang bảo trì</option>
                  </select>
                </div>
                <div class="col-md-2 d-flex align-items-center justify-content-md-end gap-2">
                  <button type="button" class="btn btn-sm btn-outline-secondary" onclick="resetServiceFilters()" title="Đặt lại bộ lọc">
                    <i class="fa-solid fa-rotate-left"></i>
                  </button>
                  <span class="badge bg-light text-secondary border text-nowrap tabular-nums" id="svcVisibleCount"><?= count($services) ?>/<?= count($services) ?></span>
                </div>
              </div>

              <div class="table-responsive admin-table border">
                <table class="table align-middle mb-0" id="servicesTable">
                  <thead>
                    <tr>
                      <th style="width: 52px;">ID</th>
                      <th>Dịch Vụ</th>
                      <th>Phân Nhóm</th>
                      <th>Trạng Thái</th>
                      <th>Đổi Nhanh Trạng Thái</th>
                      <th>Liên kết kiểm tra tự động</th>
                      <th class="text-end">Thao Tác</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php
                      $svcStatusLabels = [
                        'operational'    => 'Hoạt động tốt',
                        'degraded'       => 'Hiệu năng giảm',
                        'partial_outage' => 'Gián đoạn một phần',
                        'major_outage'   => 'Sự cố nghiêm trọng',
                        'maintenance'    => 'Đang bảo trì',
                      ];
                      foreach ($services as $s):
                        $stKey = (string) ($s['status'] ?? 'operational');
                        $stLabel = $svcStatusLabels[$stKey] ?? 'Hoạt động tốt';
                    ?>
                      <tr class="service-row"
                          data-group="<?= (int)$s['group_id'] ?>"
                          data-status="<?= htmlspecialchars($stKey) ?>"
                          data-search="<?= htmlspecialchars(mb_strtolower(($s['name'] ?? '') . ' ' . ($s['description'] ?? '') . ' ' . ($s['group_name'] ?? ''))) ?>">
                        <td><code>#<?= $s['id'] ?></code></td>
                        <td>
                          <div class="admin-svc-cell">
                            <span class="admin-svc-icon"><i class="fa-solid <?= htmlspecialchars($s['icon'] ?? 'fa-server') ?>"></i></span>
                            <div>
                              <div class="fw-600"><?= htmlspecialchars($s['name']) ?></div>
                              <div class="text-muted small"><?= htmlspecialchars($s['description'] ?? '') ?></div>
                            </div>
                          </div>
                        </td>
                        <td><span class="admin-group-tag"><?= htmlspecialchars($s['group_name'] ?? 'N/A') ?></span></td>
                        <td>
                          <span class="admin-status-pill st-<?= htmlspecialchars($stKey) ?>">
                            <span class="admin-status-dot"></span><?= htmlspecialchars($stLabel) ?>
                          </span>
                        </td>
                        <td>
                          <?php if ($adminRole !== 'student'): ?>
                            <!-- Form Quick Status Change tức thì -->
                            <form method="POST" action="index.php" class="d-inline">
                              <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
                              <input type="hidden" name="action" value="quick_status" />
                              <input type="hidden" name="service_id" value="<?= $s['id'] ?>" />
                              <select name="status" class="form-select form-select-sm" style="width:auto;font-size:0.82rem" onchange="this.form.submit()">
                                <option value="operational" <?= $stKey==='operational'?'selected':''?>>Hoạt động tốt</option>
                                <option value="degraded" <?= $stKey==='degraded'?'selected':''?>>Hiệu năng giảm</option>
                                <option value="partial_outage" <?= $stKey==='partial_outage'?'selected':''?>>Gián đoạn một phần</option>
                                <option value="major_outage" <?= $stKey==='major_outage'?'selected':''?>>Sự cố nghiêm trọng</option>
                                <option value="maintenance" <?= $stKey==='maintenance'?'selected':''?>>Đang bảo trì</option>
                              </select>
                            </form>
                          <?php else: ?>
                            <span class="admin-group-tag"><i class="fa-solid fa-lock me-1"></i>Chỉ xem</span>
                          <?php endif; ?>
                        </td>
                        <td>
                          <?php if (!empty($s['check_url'])): ?>
                            <a href="<?= htmlspecialchars($s['check_url']) ?>" target="_blank" class="small text-truncate d-inline-block" style="max-width:165px" title="<?= htmlspecialchars($s['check_url']) ?>">
                              <i class="fa-solid fa-link me-1"></i><?= htmlspecialchars($s['check_url']) ?>
                            </a>
                          <?php else: ?>
                            <span class="text-muted small">Chưa cấu hình</span>
                          <?php endif; ?>
                        </td>
                    <td class="text-end text-nowrap">
                      <?php if ($adminRole === 'admin'): ?>
                        <div class="d-inline-flex align-items-center justify-content-end gap-1 flex-nowrap">
                          <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#modalEditService<?= $s['id'] ?>" title="Sửa dịch vụ">
                            <i class="fa-solid fa-pen-to-square"></i>
                          </button>
                          <form method="POST" action="index.php" class="d-inline m-0" onsubmit="return confirm('Bạn có chắc chắn muốn xóa dịch vụ này?');">
                            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
                            <input type="hidden" name="action" value="delete_service" />
                            <input type="hidden" name="service_id" value="<?= $s['id'] ?>" />
                            <button type="submit" class="btn btn-sm btn-outline-danger" title="Xóa dịch vụ">
                              <i class="fa-solid fa-trash"></i>
                            </button>
                          </form>
                        </div>
                      <?php else: ?>
                        <span class="text-muted small fst-italic">Chỉ xem</span>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>

          <!-- Modals Sửa Dịch Vụ (đặt ngoài bảng để HTML hợp lệ) -->
          <?php if ($adminRole === 'admin'): foreach ($services as $s): ?>
            <div class="modal fade" id="modalEditService<?= $s['id'] ?>" tabindex="-1">
              <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content utc-modal">
                  <div class="modal-header">
                    <h5 class="modal-title fw-700">Chỉnh Sửa Dịch Vụ #<?= $s['id'] ?></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                  </div>
                  <form method="POST" action="index.php">
                    <div class="modal-body">
                      <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
                      <input type="hidden" name="action" value="update_service" />
                      <input type="hidden" name="service_id" value="<?= $s['id'] ?>" />

                      <div class="mb-3">
                        <label class="form-label small fw-600">Tên Dịch Vụ <span class="text-danger">*</span></label>
                        <input type="text" name="name" class="form-control" value="<?= htmlspecialchars($s['name']) ?>" required />
                      </div>
                      <div class="mb-3">
                        <label class="form-label small fw-600">Nhóm Dịch Vụ <span class="text-danger">*</span></label>
                        <select name="group_id" class="form-select" required>
                          <?php foreach ($groups as $g): ?>
                            <option value="<?= $g['id'] ?>" <?= (int)$s['group_id'] === (int)$g['id'] ? 'selected' : '' ?>>
                              <?= htmlspecialchars($g['name']) ?>
                            </option>
                          <?php endforeach; ?>
                        </select>
                      </div>
                      <input type="hidden" name="icon" value="<?= htmlspecialchars($s['icon'] ?? 'fa-server') ?>" />
                      <input type="hidden" name="sort_order" value="<?= (int) $s['sort_order'] ?>" />
                      <div class="mb-3">
                        <label class="form-label small fw-600">Liên kết kiểm tra tự động</label>
                        <input type="url" name="check_url" class="form-control" value="<?= htmlspecialchars($s['check_url'] ?? '') ?>" placeholder="https://sv.uth.edu.vn" />
                      </div>
                      <div class="mb-3">
                        <label class="form-label small fw-600">Mô Tả</label>
                        <textarea name="description" class="form-control" rows="2"><?= htmlspecialchars($s['description'] ?? '') ?></textarea>
                      </div>
                      <div class="mb-3">
                        <label class="form-label small fw-600">Trạng Thái</label>
                        <select name="status" class="form-select">
                          <option value="operational" <?= $s['status']==='operational'?'selected':''?>>Hoạt động tốt</option>
                          <option value="degraded" <?= $s['status']==='degraded'?'selected':''?>>Hiệu năng giảm</option>
                          <option value="partial_outage" <?= $s['status']==='partial_outage'?'selected':''?>>Gián đoạn một phần</option>
                          <option value="major_outage" <?= $s['status']==='major_outage'?'selected':''?>>Sự cố nghiêm trọng</option>
                          <option value="maintenance" <?= $s['status']==='maintenance'?'selected':''?>>Đang bảo trì</option>
                        </select>
                      </div>
                    </div>
                    <div class="modal-footer border-0">
                      <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Hủy</button>
                      <button type="submit" class="btn btn-primary" style="background-color:var(--teal-primary);border-color:var(--teal-primary)">Lưu Thay Đổi</button>
                    </div>
                  </form>
                </div>
              </div>
            </div>
          <?php endforeach; endif; ?>
        </div>
      </div>

      <!-- ========================================================
           TAB 2: QUẢN LÝ SỰ CỐ
      ======================================================== -->
      <div class="tab-pane fade" id="tab-incidents">
        <div class="utc-card p-4">
          <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
            <div>
              <h5 class="fw-800 text-danger mb-0">Quản Lý Sự Cố Hệ Thống</h5>
              <p class="text-muted small mb-0">Tạo sự cố mới, cập nhật tiến độ khắc phục và đóng sự cố.</p>
            </div>
            <div class="d-flex align-items-center gap-2">
              <button type="button" class="btn btn-sm btn-outline-teal fw-600" onclick="exportIncidentsCsv()" title="Xuất danh sách sự cố đang hiển thị ra file Excel (.xls)">
                <i class="fa-solid fa-file-excel me-1"></i>Xuất Excel
              </button>
              <?php if ($adminRole !== 'student'): ?>
              <button class="btn btn-sm btn-danger fw-600" data-bs-toggle="modal" data-bs-target="#modalAddIncident">
                <i class="fa-solid fa-plus me-1"></i>Khai Báo Sự Cố Mới
              </button>
              <?php endif; ?>
            </div>
          </div>

          <!-- Bộ lọc tìm kiếm sự cố -->
          <div class="row g-2 align-items-center mb-3">
            <div class="col-md-5">
              <div class="input-group input-group-sm">
                <span class="input-group-text"><i class="fa-solid fa-magnifying-glass"></i></span>
                <input type="text" id="incSearchInput" class="form-control" placeholder="Tìm theo tiêu đề, dịch vụ ảnh hưởng, người tạo..." oninput="filterIncidentsTable()" />
              </div>
            </div>
            <div class="col-md-3">
              <select id="incSeverityFilter" class="form-select form-select-sm" onchange="filterIncidentsTable()">
                <option value="all">-- Tất cả mức độ --</option>
                <option value="critical">Nghiêm trọng</option>
                <option value="major">Lớn</option>
                <option value="minor">Nhỏ</option>
              </select>
            </div>
            <div class="col-md-2">
              <select id="incStatusFilter" class="form-select form-select-sm" onchange="filterIncidentsTable()">
                <option value="all">-- Tất cả tiến trình --</option>
                <option value="investigating">Đang điều tra</option>
                <option value="identified">Đã xác định</option>
                <option value="monitoring">Đang theo dõi</option>
                <option value="resolved">Đã giải quyết</option>
              </select>
            </div>
            <div class="col-md-2 d-flex align-items-center gap-2">
              <button type="button" class="btn btn-sm btn-outline-secondary flex-grow-1" onclick="resetIncidentFilters()" title="Đặt lại bộ lọc">
                <i class="fa-solid fa-rotate-left"></i>
              </button>
              <span class="badge bg-light text-secondary border text-nowrap" id="incVisibleCount"><?= count($incidents) ?>/<?= count($incidents) ?></span>
            </div>
          </div>

          <div class="table-responsive admin-table border">
            <table class="table align-middle mb-0" id="incidentsTable">
              <thead>
                <tr>
                  <th>ID</th><th>Tiêu Đề</th><th>Ảnh Hưởng</th><th>Mức Độ</th><th>Tiến Trình</th><th>Bắt Đầu</th><th class="text-end">Hành Động</th>
                </tr>
              </thead>
              <tbody>
                <?php if (empty($incidents)): ?>
                  <tr><td colspan="7" class="text-center py-4 text-muted">Không có sự cố nào.</td></tr>
                <?php else: foreach ($incidents as $inc): $updCount = count($incidentUpdates[$inc['id']] ?? []); ?>
                  <tr class="incident-row"
                      data-incident-id="<?= (int)$inc['id'] ?>"
                      data-severity="<?= htmlspecialchars($inc['severity']) ?>"
                      data-status="<?= htmlspecialchars($inc['status']) ?>"
                      data-search="<?= htmlspecialchars(mb_strtolower(($inc['title'] ?? '') . ' ' . ($inc['affected_services'] ?? '') . ' ' . ($inc['creator_name'] ?? ''))) ?>">
                    <td><code>#<?= $inc['id'] ?></code></td>
                    <td>
                      <div class="fw-700 text-dark"><?= htmlspecialchars($inc['title']) ?></div>
                      <div class="text-muted small">
                        Người tạo: <?= htmlspecialchars($inc['creator_name'] ?? 'Admin') ?> &bull;
                        <span class="badge bg-light text-secondary border"><?= $updCount ?> bản tin</span>
                      </div>
                    </td>
                    <td><span class="text-danger small fw-600"><?= htmlspecialchars($inc['affected_services'] ?? 'N/A') ?></span></td>
                    <td>
                      <?php
                        $sevBadge = match($inc['severity']) {
                          'critical' => 'badge bg-danger',
                          'major'    => 'badge bg-warning text-dark',
                          default    => 'badge bg-secondary',
                        };
                        $sevLabel = match($inc['severity']) {
                          'critical' => 'Nghiêm trọng',
                          'major'    => 'Lớn',
                          'minor'    => 'Nhẹ',
                          default    => 'Nhẹ',
                        };
                        $incStLabel = match($inc['status']) {
                          'investigating' => 'Đang điều tra',
                          'identified'    => 'Đã xác định',
                          'monitoring'    => 'Đang theo dõi',
                          'resolved'      => 'Đã giải quyết',
                          default         => 'Đang xử lý',
                        };
                      ?>
                      <span class="<?= $sevBadge ?>"><?= $sevLabel ?></span>
                    </td>
                    <td>
                      <span class="badge bg-<?= $inc['status']==='resolved'?'success':'warning text-dark'?>"><?= $incStLabel ?></span>
                    </td>
                    <td><?= date('d/m/Y H:i', strtotime($inc['started_at'])) ?></td>
                    <td class="text-end text-nowrap">
                      <button class="btn btn-sm btn-primary me-1" data-bs-toggle="modal" data-bs-target="#modalAddUpdate<?= $inc['id'] ?>">
                        <i class="fa-solid fa-comment-dots me-1"></i>Cập nhật
                      </button>
                      <?php if ($adminRole !== 'student'): ?>
                        <button type="button" class="btn btn-sm btn-outline-primary me-1" data-bs-toggle="modal" data-bs-target="#modalEditIncident<?= $inc['id'] ?>" title="Chỉnh sửa thông tin sự cố">
                          <i class="fa-solid fa-pen-to-square"></i>
                        </button>
                      <?php endif; ?>
                      <?php if ($inc['status'] !== 'resolved'): ?>
                        <form method="POST" action="index.php" class="d-inline me-1" onsubmit="return confirm('Đóng nhanh sự cố và khôi phục dịch vụ về bình thường?\n(Không tự động gửi Email/Slack hàng loạt. Nếu cần gửi thông báo, hãy dùng nút Cập nhật.)');">
                          <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
                          <input type="hidden" name="action" value="resolve_incident" />
                          <input type="hidden" name="incident_id" value="<?= $inc['id'] ?>" />
                          <input type="hidden" name="send_notifications" value="0" />
                          <button type="submit" class="btn btn-sm btn-outline-success" title="Đóng sự cố nhanh (không tự gửi email)">
                            <i class="fa-solid fa-circle-check"></i> Đóng
                          </button>
                        </form>
                      <?php endif; ?>
                      <?php if ($adminRole === 'admin'): ?>
                        <form method="POST" action="index.php" class="d-inline" onsubmit="return confirm('Xác nhận xóa vĩnh viễn sự cố #<?= $inc['id'] ?> và các bản tin liên quan?');">
                          <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
                          <input type="hidden" name="action" value="delete_incident" />
                          <input type="hidden" name="incident_id" value="<?= $inc['id'] ?>" />
                          <button type="submit" class="btn btn-sm btn-outline-danger" title="Xóa sự cố">
                            <i class="fa-solid fa-trash"></i>
                          </button>
                        </form>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>

          <!-- Modals Cập Nhật Tiến Trình Sự Cố (đặt ngoài bảng) -->
          <?php if (!empty($incidents)): foreach ($incidents as $inc): $timeline = $incidentUpdates[$inc['id']] ?? []; ?>
            <div class="modal fade" id="modalAddUpdate<?= $inc['id'] ?>" tabindex="-1">
              <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
                <div class="modal-content utc-modal">
                  <form method="POST" action="index.php">
                    <div class="modal-header">
                      <h5 class="modal-title fw-700">Cập Nhật Sự Cố #<?= $inc['id'] ?></h5>
                      <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                      <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
                      <input type="hidden" name="action" value="add_incident_update" />
                      <input type="hidden" name="incident_id" value="<?= $inc['id'] ?>" />

                      <div class="mb-3">
                        <strong class="fs-6 text-dark"><?= htmlspecialchars($inc['title']) ?></strong>
                        <div class="small text-muted mt-1">Ảnh hưởng: <span class="text-danger fw-600"><?= htmlspecialchars($inc['affected_services'] ?? 'N/A') ?></span></div>
                      </div>

                      <?php if (!empty($timeline)): ?>
                        <div class="mb-3 p-3 rounded border bg-light" style="max-height: 220px; overflow-y: auto;">
                          <div class="small fw-700 text-secondary mb-2"><i class="fa-solid fa-clock-rotate-left me-1"></i>Tiến trình đã ghi nhận (<?= count($timeline) ?>)</div>
                          <?php foreach ($timeline as $u): ?>
                            <div class="timeline-item pb-2">
                              <span class="timeline-dot <?= $u['status'] === 'resolved' ? 'resolved' : 'active' ?>"></span>
                              <div class="d-flex justify-content-between align-items-center flex-wrap gap-1 small">
                                <?php
                                  $uStLabel = match($u['status'] ?? '') {
                                    'investigating' => 'Đang điều tra',
                                    'identified'    => 'Đã xác định',
                                    'monitoring'    => 'Đang theo dõi',
                                    'resolved'      => 'Đã giải quyết',
                                    default         => 'Cập nhật',
                                  };
                                ?>
                                <span class="badge bg-secondary-subtle text-secondary"><?= htmlspecialchars($uStLabel) ?></span>
                                <span class="text-muted"><?= date('d/m/Y H:i', strtotime($u['created_at'])) ?> &bull; <?= htmlspecialchars($u['author'] ?? 'Hệ thống') ?></span>
                              </div>
                              <div class="small text-dark mt-1"><?= nl2br(htmlspecialchars($u['message'])) ?></div>
                            </div>
                          <?php endforeach; ?>
                        </div>
                      <?php endif; ?>

                      <div class="mb-3">
                        <label class="form-label small fw-600">Chuyển sang trạng thái</label>
                        <select name="status" class="form-select">
                          <option value="investigating" <?= $inc['status']==='investigating'?'selected':''?>>Đang điều tra</option>
                          <option value="identified" <?= $inc['status']==='identified'?'selected':''?>>Đã xác định nguyên nhân</option>
                          <option value="monitoring" <?= $inc['status']==='monitoring'?'selected':''?>>Đang theo dõi</option>
                          <option value="resolved" <?= $inc['status']==='resolved'?'selected':''?>>Đã giải quyết (tự động đưa dịch vụ về Hoạt động tốt)</option>
                        </select>
                      </div>
                      <div class="mb-3">
                        <label class="form-label small fw-600">Nội dung thông báo mới <span class="text-danger">*</span></label>
                        <textarea name="message" class="form-control" rows="3" required placeholder="Mô tả tiến độ khắc phục..."></textarea>
                      </div>
                      <input type="hidden" name="notify_subscribers_present" value="1" />
                      <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="notify_subscribers" value="1" id="chkNotifyUpdInc<?= $inc['id'] ?>" checked />
                        <label class="form-check-label small" for="chkNotifyUpdInc<?= $inc['id'] ?>">
                          Gửi cảnh báo tự động qua Email / Slack tới người đăng ký đã xác thực
                        </label>
                      </div>
                    </div>
                    <div class="modal-footer border-0">
                      <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Đóng</button>
                      <button type="submit" class="btn btn-primary" style="background-color:var(--teal-primary);border-color:var(--teal-primary)">Đăng Cập Nhật</button>
                    </div>
                  </form>
                </div>
              </div>
            </div>
          <?php endforeach; endif; ?>

          <!-- Modals Chỉnh Sửa Thông Tin Sự Cố (đặt ngoài bảng) -->
          <?php if ($adminRole !== 'student' && !empty($incidents)): foreach ($incidents as $inc):
            $selectedIncSvcIds = array_filter(array_map('intval', explode(',', (string)($inc['affected_service_ids'] ?? ''))));
          ?>
            <div class="modal fade" id="modalEditIncident<?= $inc['id'] ?>" tabindex="-1">
              <div class="modal-dialog modal-lg modal-dialog-centered">
                <div class="modal-content utc-modal">
                  <form method="POST" action="index.php">
                    <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
                    <input type="hidden" name="action" value="update_incident" />
                    <input type="hidden" name="incident_id" value="<?= $inc['id'] ?>" />
                    <div class="modal-header">
                      <h5 class="modal-title fw-700 text-danger">
                        <i class="fa-solid fa-pen-to-square me-2"></i>Chỉnh Sửa Sự Cố #<?= $inc['id'] ?>
                      </h5>
                      <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                      <div class="mb-3">
                        <label class="form-label small fw-600">Tiêu đề sự cố <span class="text-danger">*</span></label>
                        <input type="text" name="title" class="form-control" value="<?= htmlspecialchars($inc['title']) ?>" required />
                      </div>
                      <div class="mb-3">
                        <label class="form-label small fw-600">Mức độ ảnh hưởng <span class="text-danger">*</span></label>
                        <select name="severity" class="form-select">
                          <option value="minor" <?= $inc['severity']==='minor'?'selected':''?>>Nhỏ (Gián đoạn nhẹ)</option>
                          <option value="major" <?= $inc['severity']==='major'?'selected':''?>>Lớn (Gián đoạn một phần)</option>
                          <option value="critical" <?= $inc['severity']==='critical'?'selected':''?>>Nghiêm trọng (Mất kết nối toàn hệ thống)</option>
                        </select>
                      </div>
                      <div class="mb-3">
                        <label class="form-label small fw-600">Dịch vụ bị ảnh hưởng (Giữ Ctrl để chọn nhiều) <span class="text-danger">*</span></label>
                        <select name="service_ids[]" class="form-select" multiple size="5" required>
                          <?php foreach ($services as $s): ?>
                            <option value="<?= $s['id'] ?>" <?= in_array((int)$s['id'], $selectedIncSvcIds, true) ? 'selected' : '' ?>>
                              <?= htmlspecialchars($s['name']) ?>
                            </option>
                          <?php endforeach; ?>
                        </select>
                      </div>
                      <div class="row g-2 mb-2">
                        <div class="col-md-5">
                          <label class="form-label small fw-600">Dự kiến khắc phục (ETA, tùy chọn)</label>
                          <input type="datetime-local" name="expected_resolved_at" class="form-control"
                                 value="<?= !empty($inc['expected_resolved_at']) ? date('Y-m-d\TH:i', strtotime((string)$inc['expected_resolved_at'])) : '' ?>" />
                        </div>
                        <div class="col-md-7">
                          <label class="form-label small fw-600">Hướng dẫn xử lý tạm cho SV (tùy chọn)</label>
                          <input type="text" name="workaround_note" maxlength="500" class="form-control"
                                 value="<?= htmlspecialchars((string)($inc['workaround_note'] ?? '')) ?>"
                                 placeholder="VD: Dùng chế độ ẩn danh / chuyển sang mạng 4G tạm thời..." />
                        </div>
                      </div>
                    </div>
                    <div class="modal-footer border-0">
                      <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Hủy</button>
                      <button type="submit" class="btn btn-danger">Lưu Thay Đổi</button>
                    </div>
                  </form>
                </div>
              </div>
            </div>
          <?php endforeach; endif; ?>
        </div>
      </div>

      <!-- ========================================================
           TAB 3: LỊCH BẢO TRÌ
      ======================================================== -->
      <div class="tab-pane fade" id="tab-maintenances">
        <div class="utc-card p-4">
          <?php if ($adminRole === 'admin'): ?>
            <?php
              $isSiteLocked = !empty($siteLockState['locked']);
              $hasPortalSchedule = !empty($siteLockState['scheduled_start']) || !empty($siteLockState['scheduled_end']);
              $isPortalUpcoming = !$isSiteLocked && !empty($siteLockState['scheduled_upcoming']);
              $portalStartVal = !empty($siteLockState['scheduled_start']) ? date('Y-m-d\TH:i', strtotime((string)$siteLockState['scheduled_start'])) : '';
              $portalEndVal   = !empty($siteLockState['scheduled_end']) ? date('Y-m-d\TH:i', strtotime((string)$siteLockState['scheduled_end'])) : '';
            ?>
            <div class="card border mb-4 <?= $isSiteLocked ? 'border-danger-subtle bg-danger-subtle' : ($isPortalUpcoming ? 'border-warning-subtle bg-warning-subtle' : 'border-light-subtle bg-light-subtle') ?>">
              <div class="card-body py-3 px-3 px-md-4">
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
                  <div>
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                      <h6 class="fw-800 mb-0 text-dark"><i class="fa-solid fa-globe me-1 text-teal"></i>Bảo Trì &amp; Khóa Chính Trang Web UTH STATUS</h6>
                      <?php if ($isSiteLocked): ?>
                        <span class="badge bg-danger"><i class="fa-solid fa-lock me-1"></i>Đang khóa bảo trì (HTTP 503)</span>
                      <?php elseif ($isPortalUpcoming): ?>
                        <span class="badge bg-warning text-dark"><i class="fa-regular fa-clock me-1"></i>Đã hẹn lịch khóa cổng web</span>
                      <?php else: ?>
                        <span class="badge bg-success"><i class="fa-solid fa-lock-open me-1"></i>Đang mở bình thường</span>
                      <?php endif; ?>
                    </div>
                    <div class="small text-muted mt-1">
                      Chỉ áp dụng cho chính trang web <strong>UTH STATUS</strong> (<code>www.uthstatus.id.vn</code>) khi nâng cấp mã nguồn/CSDL. Không ảnh hưởng đến các dịch vụ CNTT khác của trường. Nếu có đặt giờ dự kiến mở lại, hệ thống sẽ tự động mở khóa khi hết giờ. Quản trị viên vẫn vào qua <code>admin/login.php?admin_access=1</code>.
                    </div>
                  </div>
                  <div class="d-flex align-items-center gap-2 flex-wrap">
                    <?php if ($hasPortalSchedule): ?>
                      <form method="POST" action="index.php" class="m-0">
                        <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
                        <input type="hidden" name="action" value="update_maintenance_lock" />
                        <input type="hidden" name="lock_mode" value="clear_schedule" />
                        <button type="submit" class="btn btn-sm btn-outline-secondary fw-600" onclick="return confirm('Xác nhận hủy lịch hẹn bảo trì của trang web UTH STATUS?');">
                          <i class="fa-solid fa-calendar-xmark me-1"></i>Hủy lịch hẹn
                        </button>
                      </form>
                    <?php endif; ?>
                    <form method="POST" action="index.php" class="m-0">
                      <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
                      <input type="hidden" name="action" value="update_maintenance_lock" />
                      <input type="hidden" name="lock_mode" value="<?= $isSiteLocked ? 'unlock_now' : 'lock_now' ?>" />
                      <?php if ($isSiteLocked): ?>
                        <button type="submit" class="btn btn-sm btn-success fw-600">
                          <i class="fa-solid fa-lock-open me-1"></i>Mở Khóa Web Ngay
                        </button>
                      <?php else: ?>
                        <button type="submit" class="btn btn-sm btn-danger fw-600" onclick="return confirm('Xác nhận khóa ngay chính trang web UTH STATUS (HTTP 503)? Thao tác này không khóa các dịch vụ CNTT khác.');">
                          <i class="fa-solid fa-lock me-1"></i>Khóa Web Ngay
                        </button>
                      <?php endif; ?>
                    </form>
                  </div>
                </div>

                <form method="POST" action="index.php" class="row g-2 align-items-end pt-2 border-top border-secondary-subtle">
                  <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
                  <input type="hidden" name="action" value="update_maintenance_lock" />
                  <input type="hidden" name="lock_mode" value="save_settings" />
                  <div class="col-md-3">
                    <label class="form-label small fw-600 mb-1">Bắt đầu khóa cổng (tuỳ chọn)</label>
                    <input type="datetime-local" name="scheduled_start" class="form-control form-control-sm" value="<?= htmlspecialchars($portalStartVal) ?>" />
                  </div>
                  <div class="col-md-3">
                    <label class="form-label small fw-600 mb-1">Dự kiến mở lại (tự mở khi hết giờ)</label>
                    <input type="datetime-local" name="scheduled_end" class="form-control form-control-sm" value="<?= htmlspecialchars($portalEndVal) ?>" />
                  </div>
                  <div class="col-md-4">
                    <label class="form-label small fw-600 mb-1">Lời nhắn bảo trì cổng UTH STATUS</label>
                    <input type="text" name="custom_message" class="form-control form-control-sm"
                           value="<?= htmlspecialchars((string)($siteLockState['custom_message'] ?? '')) ?>"
                           placeholder="VD: Đang nâng cấp giao diện trang UTH STATUS..." />
                  </div>
                  <div class="col-md-2">
                    <button type="submit" class="btn btn-sm btn-outline-dark fw-600 w-100 text-nowrap">
                      <i class="fa-solid fa-floppy-disk me-1"></i>Lưu lịch / cấu hình
                    </button>
                  </div>
                </form>
              </div>
            </div>
          <?php endif; ?>

          <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
            <div>
              <h5 class="fw-800 mb-0" style="color:var(--teal-primary)">Lịch Thông Báo Bảo Trì Các Dịch Vụ CNTT Khác</h5>
              <p class="text-muted small mb-0">Chỉ đăng thông báo lịch bảo trì cho các dịch vụ của trường (LMS, Đăng ký học phần, Email SV, Wi-Fi...) theo thông tin từ Phòng IT. Tự động chuyển trạng thái hiển thị sang <strong>Đang bảo trì</strong> khi đến giờ và tự khôi phục <strong>Hoạt động tốt</strong> khi hết giờ — <strong>không khóa trang UTH STATUS</strong>.</p>
            </div>
            <div class="d-flex align-items-center gap-2">
              <button type="button" class="btn btn-sm btn-outline-teal fw-600" onclick="exportMaintenancesCsv()" title="Xuất danh sách thông báo bảo trì đang hiển thị ra file Excel (.xls)">
                <i class="fa-solid fa-file-excel me-1"></i>Xuất Excel
              </button>
              <?php if ($adminRole !== 'student'): ?>
              <button class="btn btn-sm btn-primary fw-600" style="background-color:var(--teal-primary);border-color:var(--teal-primary)" data-bs-toggle="modal" data-bs-target="#modalAddMaintenance">
                <i class="fa-solid fa-plus me-1"></i>Thêm Thông Báo Bảo Trì
              </button>
              <?php endif; ?>
            </div>
          </div>

          <!-- Bộ lọc tìm kiếm lịch bảo trì -->
          <div class="row g-2 align-items-center mb-3">
            <div class="col-md-6">
              <div class="input-group input-group-sm">
                <span class="input-group-text"><i class="fa-solid fa-magnifying-glass"></i></span>
                <input type="text" id="maintSearchInput" class="form-control" placeholder="Tìm theo tiêu đề, mô tả, dịch vụ ảnh hưởng..." oninput="filterMaintenancesTable()" />
              </div>
            </div>
            <div class="col-md-4">
              <select id="maintStatusFilter" class="form-select form-select-sm" onchange="filterMaintenancesTable()">
                <option value="all">-- Tất cả trạng thái --</option>
                <option value="scheduled">Đã lên lịch</option>
                <option value="in_progress">Đang bảo trì</option>
                <option value="completed">Hoàn thành</option>
                <option value="cancelled">Hủy bỏ</option>
              </select>
            </div>
            <div class="col-md-2 d-flex align-items-center gap-2">
              <button type="button" class="btn btn-sm btn-outline-secondary flex-grow-1" onclick="resetMaintenanceFilters()" title="Đặt lại bộ lọc">
                <i class="fa-solid fa-rotate-left"></i>
              </button>
              <span class="badge bg-light text-secondary border text-nowrap" id="maintVisibleCount"><?= count($maintenances) ?>/<?= count($maintenances) ?></span>
            </div>
          </div>

          <div class="table-responsive admin-table border">
            <table class="table align-middle mb-0" id="maintenancesTable">
              <thead>
                <tr>
                  <th>ID</th><th>Kế Hoạch</th><th>Ảnh Hưởng</th><th>Trạng Thái</th><th>Bắt Đầu</th><th>Dự Kiến Xong</th><th class="text-end">Thao Tác</th>
                </tr>
              </thead>
              <tbody>
                <?php if (empty($maintenances)): ?>
                  <tr><td colspan="7" class="text-center py-4 text-muted">Chưa có lịch bảo trì nào.</td></tr>
                <?php else: foreach ($maintenances as $m): ?>
                  <tr class="maintenance-row"
                      data-maintenance-id="<?= (int)$m['id'] ?>"
                      data-status="<?= htmlspecialchars($m['status']) ?>"
                      data-search="<?= htmlspecialchars(mb_strtolower(($m['title'] ?? '') . ' ' . ($m['description'] ?? '') . ' ' . ($m['affected_services'] ?? ''))) ?>">
                    <td><code>#<?= $m['id'] ?></code></td>
                    <td>
                      <div class="fw-700 text-dark"><?= htmlspecialchars($m['title']) ?></div>
                      <div class="text-muted small"><?= htmlspecialchars($m['description'] ?? '') ?></div>
                    </td>
                    <td><span class="text-info small fw-600"><?= htmlspecialchars($m['affected_services'] ?? 'Tất cả') ?></span></td>
                    <td>
                      <form method="POST" action="index.php" class="d-inline">
                        <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
                        <input type="hidden" name="action" value="update_maintenance_status" />
                        <input type="hidden" name="maintenance_id" value="<?= $m['id'] ?>" />
                        <input type="hidden" name="send_notifications" value="0" />
                        <select name="status" class="form-select form-select-sm" style="width:auto;font-size:0.82rem" onchange="this.form.submit()" aria-label="Đổi nhanh trạng thái bảo trì">
                          <option value="scheduled" <?= $m['status']==='scheduled'?'selected':''?>>Đã lên lịch</option>
                          <option value="in_progress" <?= $m['status']==='in_progress'?'selected':''?>>Đang bảo trì</option>
                          <option value="completed" <?= $m['status']==='completed'?'selected':''?>>Hoàn thành</option>
                          <option value="cancelled" <?= $m['status']==='cancelled'?'selected':''?>>Hủy bỏ</option>
                        </select>
                      </form>
                    </td>
                    <td><?= date('d/m/Y H:i', strtotime($m['scheduled_at'])) ?></td>
                    <td><?= date('d/m/Y H:i', strtotime($m['expected_end'])) ?></td>
                    <td class="text-end text-nowrap">
                      <?php if ($adminRole !== 'student'): ?>
                        <button type="button" class="btn btn-sm btn-outline-primary me-1" data-bs-toggle="modal" data-bs-target="#modalEditMaintenance<?= $m['id'] ?>" title="Chỉnh sửa thông báo bảo trì">
                          <i class="fa-solid fa-pen-to-square"></i>
                        </button>
                      <?php endif; ?>
                      <?php if ($adminRole === 'admin'): ?>
                        <form method="POST" action="index.php" class="d-inline" onsubmit="return confirm('Xác nhận xóa lịch bảo trì này?');">
                          <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
                          <input type="hidden" name="action" value="delete_maintenance" />
                          <input type="hidden" name="maintenance_id" value="<?= $m['id'] ?>" />
                          <button type="submit" class="btn btn-sm btn-outline-danger" title="Xóa lịch bảo trì">
                            <i class="fa-solid fa-trash"></i>
                          </button>
                        </form>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>

          <!-- Modals Chỉnh Sửa Lịch Bảo Trì (đặt ngoài bảng) -->
          <?php if ($adminRole !== 'student' && !empty($maintenances)): foreach ($maintenances as $m):
            $selectedSvcIds = array_filter(array_map('intval', explode(',', (string)($m['affected_service_ids'] ?? ''))));
          ?>
            <div class="modal fade" id="modalEditMaintenance<?= $m['id'] ?>" tabindex="-1">
              <div class="modal-dialog modal-lg modal-dialog-centered">
                <div class="modal-content utc-modal">
                  <form method="POST" action="index.php">
                    <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
                    <input type="hidden" name="action" value="update_maintenance" />
                    <input type="hidden" name="maintenance_id" value="<?= $m['id'] ?>" />
                    <div class="modal-header">
                      <h5 class="modal-title fw-700" style="color:var(--teal-primary)">
                        <i class="fa-solid fa-screwdriver-wrench me-2"></i>Chỉnh Sửa Lịch Bảo Trì #<?= $m['id'] ?>
                      </h5>
                      <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                      <div class="mb-3">
                        <label class="form-label small fw-600">Tiêu đề kế hoạch <span class="text-danger">*</span></label>
                        <input type="text" name="title" class="form-control" value="<?= htmlspecialchars($m['title']) ?>" required />
                      </div>
                      <div class="mb-3">
                        <label class="form-label small fw-600">Mô tả công việc</label>
                        <textarea name="description" class="form-control" rows="2"><?= htmlspecialchars($m['description'] ?? '') ?></textarea>
                      </div>
                      <div class="row g-2 mb-3">
                        <div class="col-sm-4">
                          <label class="form-label small fw-600">Thời gian bắt đầu <span class="text-danger">*</span></label>
                          <input type="datetime-local" name="scheduled_at" class="form-control" value="<?= date('Y-m-d\TH:i', strtotime($m['scheduled_at'])) ?>" required />
                        </div>
                        <div class="col-sm-4">
                          <label class="form-label small fw-600">Dự kiến hoàn thành <span class="text-danger">*</span></label>
                          <input type="datetime-local" name="expected_end" class="form-control" value="<?= date('Y-m-d\TH:i', strtotime($m['expected_end'])) ?>" required />
                        </div>
                        <div class="col-sm-4">
                          <label class="form-label small fw-600">Trạng thái</label>
                          <select name="status" class="form-select">
                            <option value="scheduled" <?= $m['status']==='scheduled'?'selected':''?>>Đã lên lịch</option>
                            <option value="in_progress" <?= $m['status']==='in_progress'?'selected':''?>>Đang bảo trì</option>
                            <option value="completed" <?= $m['status']==='completed'?'selected':''?>>Hoàn thành</option>
                            <option value="cancelled" <?= $m['status']==='cancelled'?'selected':''?>>Hủy bỏ</option>
                          </select>
                        </div>
                      </div>
                      <div class="mb-3">
                        <label class="form-label small fw-600">Dịch vụ bị ảnh hưởng (Giữ Ctrl để chọn nhiều)</label>
                        <select name="service_ids[]" class="form-select" multiple size="4">
                          <?php foreach ($services as $s): ?>
                            <option value="<?= $s['id'] ?>" <?= in_array((int)$s['id'], $selectedSvcIds, true) ? 'selected' : '' ?>>
                              <?= htmlspecialchars($s['name']) ?>
                            </option>
                          <?php endforeach; ?>
                        </select>
                      </div>
                    </div>
                    <div class="modal-footer border-0">
                      <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Hủy</button>
                      <button type="submit" class="btn btn-primary" style="background-color:var(--teal-primary);border-color:var(--teal-primary)">Lưu Thay Đổi</button>
                    </div>
                  </form>
                </div>
              </div>
            </div>
          <?php endforeach; endif; ?>
        </div>
      </div>

      <!-- ========================================================
           TAB 4: NHÓM DỊCH VỤ
      ======================================================== -->
      <div class="tab-pane fade" id="tab-groups">
        <div class="utc-card p-4">
          <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
            <div>
              <h5 class="fw-800 mb-0" style="color:var(--teal-primary)">Quản Lý Nhóm Dịch Vụ</h5>
              <p class="text-muted small mb-0">Phân loại các danh mục dịch vụ trong trường.</p>
            </div>
            <div class="d-flex align-items-center gap-2">
              <button type="button" class="btn btn-sm btn-outline-teal fw-600" onclick="exportGroupsCsv()" title="Xuất danh sách nhóm dịch vụ ra file Excel (.xls)">
                <i class="fa-solid fa-file-excel me-1"></i>Xuất Excel
              </button>
              <?php if ($adminRole === 'admin'): ?>
                <button class="btn btn-sm btn-primary fw-600" style="background-color:var(--teal-primary);border-color:var(--teal-primary)" data-bs-toggle="modal" data-bs-target="#modalAddGroup">
                  <i class="fa-solid fa-plus me-1"></i>Tạo Nhóm Mới
                </button>
              <?php endif; ?>
            </div>
          </div>

          <!-- Bộ lọc tìm kiếm nhóm dịch vụ -->
          <div class="row g-2 align-items-center mb-3">
            <div class="col-md-9">
              <div class="input-group input-group-sm">
                <span class="input-group-text"><i class="fa-solid fa-magnifying-glass"></i></span>
                <input type="text" id="grpSearchInput" class="form-control" placeholder="Tìm theo tên phân nhóm hoặc mô tả..." oninput="filterGroupsTable()" />
              </div>
            </div>
            <div class="col-md-3 d-flex align-items-center gap-2">
              <button type="button" class="btn btn-sm btn-outline-secondary flex-grow-1" onclick="resetGroupFilters()" title="Đặt lại bộ lọc">
                <i class="fa-solid fa-rotate-left"></i>
              </button>
              <span class="badge bg-light text-secondary border text-nowrap" id="grpVisibleCount"><?= count($groups) ?>/<?= count($groups) ?></span>
            </div>
          </div>

          <div class="table-responsive admin-table border">
            <table class="table align-middle mb-0" id="groupsTable">
              <thead>
                <tr>
                  <th style="width: 50px;">ID</th><th>Tên Phân Nhóm</th><th>Mô Tả</th><th>Số Dịch Vụ</th><th>Thứ Tự</th><th class="text-end">Thao Tác</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($groups as $g): $grpSvcCount = count(array_filter($services, static fn($s) => (int)$s['group_id'] === (int)$g['id'])); ?>
                  <tr class="group-row"
                      data-group-id="<?= (int)$g['id'] ?>"
                      data-search="<?= htmlspecialchars(mb_strtolower(($g['name'] ?? '') . ' ' . ($g['description'] ?? ''))) ?>">
                    <td><code>#<?= $g['id'] ?></code></td>
                    <td class="fw-700"><?= htmlspecialchars($g['name']) ?></td>
                    <td class="text-muted small"><?= htmlspecialchars($g['description'] ?? '') ?></td>
                    <td><span class="badge bg-light text-secondary border"><?= $grpSvcCount ?> dịch vụ</span></td>
                    <td><?= (int)$g['sort_order'] ?></td>
                    <td class="text-end text-nowrap">
                      <?php if ($adminRole === 'admin'): ?>
                        <button type="button" class="btn btn-sm btn-outline-primary me-1" data-bs-toggle="modal" data-bs-target="#modalEditGroup<?= $g['id'] ?>" title="Chỉnh sửa nhóm">
                          <i class="fa-solid fa-pen-to-square"></i>
                        </button>
                        <form method="POST" action="index.php" class="d-inline" onsubmit="return confirm('CẢNH BÁO: Xóa nhóm sẽ xóa toàn bộ dịch vụ thuộc nhóm này! Bạn có chắc không?');">
                          <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
                          <input type="hidden" name="action" value="delete_group" />
                          <input type="hidden" name="group_id" value="<?= $g['id'] ?>" />
                          <button type="submit" class="btn btn-sm btn-outline-danger"><i class="fa-solid fa-trash"></i></button>
                        </form>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>

          <!-- Modals Chỉnh Sửa Nhóm Dịch Vụ (đặt ngoài bảng) -->
          <?php if ($adminRole === 'admin'): foreach ($groups as $g): ?>
            <div class="modal fade" id="modalEditGroup<?= $g['id'] ?>" tabindex="-1">
              <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content utc-modal">
                  <form method="POST" action="index.php">
                    <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
                    <input type="hidden" name="action" value="update_group" />
                    <input type="hidden" name="group_id" value="<?= $g['id'] ?>" />
                    <div class="modal-header">
                      <h5 class="modal-title fw-700" style="color:var(--teal-primary)">Chỉnh Sửa Nhóm #<?= $g['id'] ?></h5>
                      <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                      <div class="mb-3">
                        <label class="form-label small fw-600">Tên nhóm <span class="text-danger">*</span></label>
                        <input type="text" name="name" class="form-control" value="<?= htmlspecialchars($g['name']) ?>" required />
                      </div>
                      <div class="mb-3">
                        <label class="form-label small fw-600">Mô tả</label>
                        <textarea name="description" class="form-control" rows="2"><?= htmlspecialchars($g['description'] ?? '') ?></textarea>
                      </div>
                      <div class="mb-3">
                        <label class="form-label small fw-600">Thứ tự sắp xếp</label>
                        <input type="number" name="sort_order" min="0" max="255" step="1" class="form-control" value="<?= (int)$g['sort_order'] ?>" />
                      </div>
                    </div>
                    <div class="modal-footer border-0">
                      <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Hủy</button>
                      <button type="submit" class="btn btn-primary" style="background-color:var(--teal-primary);border-color:var(--teal-primary)">Lưu Thay Đổi</button>
                    </div>
                  </form>
                </div>
              </div>
            </div>
          <?php endforeach; endif; ?>
        </div>
      </div>

      <!-- ========================================================
           TAB 5: TRUNG TÂM BÁO CÁO CAM KẾT DỊCH VỤ (SLA) & UPTIME 90 NGÀY
      ======================================================== -->
      <div class="tab-pane fade" id="tab-reports">
        
        <!-- Header Toolbar & Bộ Lọc Báo Cáo -->
        <div class="utc-card p-3 p-md-4 mb-4">
          <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
            <div>
              <div class="d-flex align-items-center gap-2 mb-1">
                <span class="badge fw-700 px-2 py-1 rounded" style="background:rgba(0,122,120,0.12); color:var(--teal-primary);">
                  <i class="fa-solid fa-chart-line me-1"></i>PHÂN TÍCH ĐỘ ỔN ĐỊNH HỆ THỐNG
                </span>
                <span class="badge bg-light text-muted border">Chu kỳ 90 ngày</span>
              </div>
              <h5 class="fw-800 mb-1" style="color:var(--text-primary);">
                Trung Tâm Báo Cáo Cam Kết Dịch Vụ (SLA) &amp; Độ Sẵn Sàng Hệ Thống
              </h5>
              <p class="text-muted small mb-0">
                Theo dõi chỉ số mức độ sẵn sàng, thời gian gián đoạn và cam kết chất lượng dịch vụ CNTT trường ĐH Giao thông Vận tải (Chu kỳ: <?= date('d/m/Y', strtotime('-89 days')) ?> &ndash; <?= date('d/m/Y') ?>).
              </p>
            </div>
            <div class="d-flex flex-wrap gap-2 no-print">
              <button type="button" class="btn btn-sm btn-outline-teal d-inline-flex align-items-center gap-2 fw-600" onclick="exportSlaReportCsv()" title="Tải bảng dữ liệu SLA định dạng Excel (.xls)">
                <i class="fa-solid fa-file-excel text-success"></i>Xuất Excel
              </button>
              <button type="button" class="btn btn-sm btn-outline-secondary d-inline-flex align-items-center gap-2 fw-600" onclick="window.print()" title="In hoặc lưu báo cáo dưới dạng tệp PDF">
                <i class="fa-solid fa-print"></i>In Báo Cáo
              </button>
              <button type="button" class="btn btn-sm btn-light border d-inline-flex align-items-center gap-1" onclick="location.reload()" title="Tải lại dữ liệu mới nhất">
                <i class="fa-solid fa-arrows-rotate"></i>
              </button>
            </div>
          </div>
        </div>

        <!-- 4 Thẻ KPI Tóm Tắt Cấp Điều Hành (Executive SLA Summary Cards) -->
        <div class="row g-3 mb-4">
          <!-- Card 1: SLA TB Toàn Hệ Thống -->
          <div class="col-sm-6 col-xl-3">
            <div class="sla-metric-card">
              <div class="d-flex justify-content-between align-items-start mb-2">
                <span class="text-muted small fw-700 text-uppercase" style="letter-spacing:0.04em">Độ Ổn Định Hệ Thống</span>
              </div>
              <div class="d-flex align-items-baseline gap-2 mb-1">
                <span class="fs-2 fw-800" style="color:var(--teal-primary)"><?= number_format($systemAvgUptime, 2) ?>%</span>
                <?php if ($systemAvgUptime >= 99.5): ?>
                  <span class="badge bg-success-subtle text-success border border-success-subtle fw-700" style="font-size:0.75rem">
                    <i class="fa-solid fa-circle-check me-1"></i>Đạt SLA (≥99.5%)
                  </span>
                <?php elseif ($systemAvgUptime >= 98.0): ?>
                  <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle fw-700" style="font-size:0.75rem">
                    <i class="fa-solid fa-circle-exclamation me-1"></i>Sát ngưỡng SLA
                  </span>
                <?php else: ?>
                  <span class="badge bg-danger-subtle text-danger border border-danger-subtle fw-700" style="font-size:0.75rem">
                    <i class="fa-solid fa-xmark me-1"></i>Vi phạm SLA (&lt;98%)
                  </span>
                <?php endif; ?>
              </div>
              <div class="text-muted small">Cam kết ngưỡng tối thiểu: <strong class="text-dark">≥ 99.50%</strong></div>
            </div>
          </div>

          <!-- Card 2: Tổng Downtime -->
          <div class="col-sm-6 col-xl-3">
            <div class="sla-metric-card">
              <div class="d-flex justify-content-between align-items-start mb-2">
                <span class="text-muted small fw-700 text-uppercase" style="letter-spacing:0.04em">Tổng Gián Đoạn (90D)</span>
              </div>
              <div class="d-flex align-items-baseline gap-2 mb-1">
                <span class="fs-2 fw-800 text-dark"><?= $totalSystemDowntimeHours ?><span class="fs-5 fw-600 text-muted"> giờ</span></span>
                <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle fw-600" style="font-size:0.75rem">
                  <?= number_format($totalSystemDowntimeMin) ?> phút
                </span>
              </div>
              <div class="text-muted small">Tích lũy trên toàn bộ 9 dịch vụ CNTT</div>
            </div>
          </div>

          <!-- Card 3: Thời Gian Phục Hồi TB (MTTR) -->
          <div class="col-sm-6 col-xl-3">
            <div class="sla-metric-card">
              <div class="d-flex justify-content-between align-items-start mb-2">
                <span class="text-muted small fw-700 text-uppercase" style="letter-spacing:0.04em">Thời Gian Khắc Phục TB</span>
              </div>
              <div class="d-flex align-items-baseline gap-2 mb-1">
                <span class="fs-2 fw-800 text-primary"><?= $mttrAvgMinutes ?><span class="fs-5 fw-600 text-muted"> phút</span></span>
                <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle fw-600" style="font-size:0.75rem">
                  <i class="fa-solid fa-stopwatch me-1"></i>Mục tiêu &lt;120p
                </span>
              </div>
              <div class="text-muted small">Thời gian trung bình xử lý dứt điểm sự cố</div>
            </div>
          </div>

          <!-- Card 4: Tần Suất Sự Cố & Bảo Trì -->
          <div class="col-sm-6 col-xl-3">
            <div class="sla-metric-card">
              <div class="d-flex justify-content-between align-items-start mb-2">
                <span class="text-muted small fw-700 text-uppercase" style="letter-spacing:0.04em">Sự Cố &amp; Bảo Trì</span>
              </div>
              <div class="d-flex align-items-baseline gap-2 mb-1">
                <span class="fs-2 fw-800 text-dark"><?= $totalIncidents90d ?></span>
                <span class="text-muted small fw-600">sự cố /</span>
                <span class="fs-3 fw-800" style="color:var(--teal-primary)"><?= $totalMaintenances90d ?></span>
                <span class="text-muted small fw-600">bảo trì</span>
              </div>
              <div class="text-muted small"><strong class="text-success"><?= $perfectServiceCount ?>/<?= count($analyticsData) ?></strong> dịch vụ đạt ổn định 100%</div>
            </div>
          </div>
        </div>

        <!-- Khối Biểu Đồ Hàng 1: Uptime SLA vs Phân Bổ Sức Khỏe -->
        <div class="row g-4 mb-4">
          <!-- Biểu đồ Cột Uptime 90 Ngày -->
          <div class="col-lg-8">
            <div class="utc-card p-4 h-100">
              <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 pb-2 border-bottom">
                <div>
                  <h6 class="fw-800 mb-1" style="color:var(--teal-primary)">
                    <i class="fa-solid fa-chart-column me-2"></i>Độ Ổn Định (%) Theo Dịch Vụ Trong 90 Ngày
                  </h6>
                  <span class="text-muted small">Trực quan hóa tỷ lệ ổn định thực tế so với ngưỡng mục tiêu chất lượng cao</span>
                </div>
                <div class="d-flex align-items-center gap-2 mt-2 mt-sm-0">
                  <span class="badge border bg-light text-dark fw-600" style="font-size:0.75rem">
                    <span class="d-inline-block rounded-circle me-1" style="width:8px; height:8px; background:#007a78;"></span>SLA ≥ 99.5%
                  </span>
                  <span class="badge border bg-light text-dark fw-600" style="font-size:0.75rem">
                    <span class="d-inline-block rounded-circle me-1" style="width:8px; height:8px; background:#f59e0b;"></span>Sát ngưỡng (98-99.5%)
                  </span>
                </div>
              </div>
              <div style="position:relative; height: 350px;">
                <canvas id="uptimeChart"></canvas>
              </div>
            </div>
          </div>

          <!-- Biểu đồ Doughnut: Cơ cấu Mức độ & Sức khỏe Dịch Vụ -->
          <div class="col-lg-4">
            <div class="utc-card p-4 h-100 d-flex flex-column justify-content-between">
              <div>
                <div class="d-flex justify-content-between align-items-center mb-3 pb-2 border-bottom">
                  <h6 class="fw-800 mb-0" style="color:var(--teal-primary)">
                    <i class="fa-solid fa-chart-pie me-2"></i>Cơ Cấu Sức Khỏe Dịch Vụ
                  </h6>
                  <span class="badge bg-light text-muted border">90 Ngày</span>
                </div>
                <div style="position:relative; height: 210px; display:flex; align-items:center; justify-content:center;">
                  <canvas id="statusPieChart"></canvas>
                  <div class="position-absolute text-center" style="pointer-events:none;">
                    <div class="fs-4 fw-800" style="color:var(--teal-primary)"><?= $systemAvgUptime ?>%</div>
                    <div class="text-muted" style="font-size:0.7rem; font-weight:600">SLA TOÀN TRƯỜNG</div>
                  </div>
                </div>
              </div>

              <!-- Danh sách phân loại chi tiết -->
              <div class="border-top pt-3 mt-2">
                <div class="d-flex justify-content-between align-items-center small py-1 border-bottom">
                  <span><i class="fa-solid fa-circle me-2" style="color:#007a78; font-size:0.65rem;"></i>Ổn Định Tuyệt Đối (100%)</span>
                  <strong class="text-teal"><?= $perfectServiceCount ?> dịch vụ</strong>
                </div>
                <div class="d-flex justify-content-between align-items-center small py-1 border-bottom">
                  <span><i class="fa-solid fa-circle me-2" style="color:#38bdf8; font-size:0.65rem;"></i>Sự Cố Nhẹ</span>
                  <strong><?= $sevMinorCount ?> sự cố</strong>
                </div>
                <div class="d-flex justify-content-between align-items-center small py-1 border-bottom">
                  <span><i class="fa-solid fa-circle me-2" style="color:#f59e0b; font-size:0.65rem;"></i>Sự Cố Đáng Kể</span>
                  <strong><?= $sevMajorCount ?> sự cố</strong>
                </div>
                <div class="d-flex justify-content-between align-items-center small py-1">
                  <span><i class="fa-solid fa-circle me-2" style="color:#ef4444; font-size:0.65rem;"></i>Sự Cố Nghiêm Trọng</span>
                  <strong class="<?= $sevCritCount > 0 ? 'text-danger' : 'text-muted' ?>"><?= $sevCritCount ?> sự cố</strong>
                </div>
              </div>
            </div>
          </div>
        </div>

        <!-- Khối Biểu Đồ Hàng 2: Xu Hướng Sự Cố & Bảo Trì Định Kỳ Theo Tháng -->
        <div class="utc-card p-4 mb-4">
          <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 pb-2 border-bottom">
            <div>
              <h6 class="fw-800 mb-1" style="color:var(--teal-primary)">
                <i class="fa-solid fa-timeline me-2"></i>Xu Hướng Vận Hành: Sự Cố Đột Xuất vs Nâng Cấp Định Kỳ (3 Tháng Gần Nhất)
              </h6>
              <span class="text-muted small">So sánh tần suất sự cố phát sinh ngoài ý muốn và số phiên bảo trì hệ thống được thực hiện chủ động tại UTH</span>
            </div>
            <div class="d-flex align-items-center gap-3">
              <span class="small"><i class="fa-solid fa-square me-1" style="color:#f87171"></i>Sự cố đột xuất</span>
              <span class="small"><i class="fa-solid fa-square me-1" style="color:var(--teal-primary)"></i>Bảo trì nâng cấp</span>
            </div>
          </div>
          <div style="height: 180px;">
            <canvas id="monthlyTrendChart"></canvas>
          </div>
        </div>

        <!-- Bảng Ma Trận Cam Kết Dịch Vụ Chi Tiết (SLA Matrix Table) -->
        <div class="utc-card p-4 mb-4">
          <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-2 mb-3">
            <div>
              <h6 class="fw-800 mb-1" style="color:var(--teal-primary)">
                <i class="fa-solid fa-table-list me-2"></i>Bảng Ma Trận Chỉ Số SLA &amp; Độ Sẵn Sàng Chi Tiết (90 Ngày)
              </h6>
              <span class="text-muted small">Dữ liệu tổng hợp từ hệ thống giám sát tự động và hồ sơ nhật ký vận hành</span>
            </div>
            <div class="d-flex align-items-center gap-2">
              <span class="badge bg-light text-muted border">
                <i class="fa-solid fa-layer-group me-1"></i><?= count($analyticsData) ?> dịch vụ giám sát
              </span>
            </div>
          </div>

          <div class="table-responsive admin-table border">
            <table class="table align-middle mb-0" id="slaReportTable">
              <thead>
                <tr>
                  <th style="width: 50px;">#</th>
                  <th>Dịch Vụ CNTT</th>
                  <th>Phân Nhóm</th>
                  <th>Trạng Thái</th>
                  <th style="min-width: 180px;">Độ Ổn Định (90 ngày)</th>
                  <th class="text-center">Số Sự Cố</th>
                  <th>Tổng Gián Đoạn</th>
                  <th>Khắc Phục TB</th>
                  <th>Cam Kết SLA</th>
                  <th class="text-end no-print">Thao Tác</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($analyticsData as $idx => $row): ?>
                  <tr>
                    <td class="text-muted font-monospace"><?= $idx + 1 ?></td>
                    <td>
                      <div class="d-flex align-items-center gap-2">
                        <div class="rounded-circle d-flex align-items-center justify-content-center text-secondary bg-light border" style="width:34px; height:34px; font-size:0.9rem;">
                          <i class="fa-solid <?= htmlspecialchars($row['icon']) ?>"></i>
                        </div>
                        <div>
                          <div class="fw-700 text-dark"><?= htmlspecialchars($row['name']) ?></div>
                          <div class="text-muted font-monospace" style="font-size:0.72rem;">SVC-ID: #<?= $row['id'] ?></div>
                        </div>
                      </div>
                    </td>
                    <td>
                      <span class="badge bg-light text-secondary border font-weight-normal"><?= htmlspecialchars($row['group'] ?? 'Chung') ?></span>
                    </td>
                    <td>
                      <?php if ($row['status'] === 'operational'): ?>
                        <span class="badge bg-success-subtle text-success border border-success-subtle"><i class="fa-solid fa-circle me-1 fa-2xs"></i>Bình thường</span>
                      <?php elseif ($row['status'] === 'maintenance'): ?>
                        <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle"><i class="fa-solid fa-wrench me-1 fa-2xs"></i>Bảo trì</span>
                      <?php else: ?>
                        <span class="badge bg-danger-subtle text-danger border border-danger-subtle"><i class="fa-solid fa-triangle-exclamation me-1 fa-2xs"></i>Sự cố</span>
                      <?php endif; ?>
                    </td>
                    <td>
                      <div class="d-flex justify-content-between align-items-center mb-1">
                        <strong class="<?= $row['uptime_pct'] >= 99.5 ? 'text-teal' : ($row['uptime_pct'] >= 98.0 ? 'text-warning' : 'text-danger') ?>" style="font-size:0.92rem;">
                          <?= number_format($row['uptime_pct'], 2) ?>%
                        </strong>
                        <span class="text-muted" style="font-size:0.72rem;"><?= $row['uptime_pct'] >= 99.5 ? 'Đạt chuẩn SLA' : ($row['uptime_pct'] >= 98.0 ? 'Sát ngưỡng SLA' : 'Vi phạm SLA') ?></span>
                      </div>
                      <div class="sla-progress-bar">
                        <div class="sla-progress-fill" style="width: <?= min(100, $row['uptime_pct']) ?>%; background: <?= $row['uptime_pct'] >= 99.5 ? 'var(--teal-primary)' : ($row['uptime_pct'] >= 98 ? '#f59e0b' : '#ef4444') ?>;"></div>
                      </div>
                    </td>
                    <td class="text-center">
                      <?php if ($row['incident_count'] === 0): ?>
                        <span class="badge bg-success-subtle text-success border border-success-subtle"><i class="fa-solid fa-check me-1"></i>0</span>
                      <?php else: ?>
                        <span class="badge bg-danger-subtle text-danger border border-danger-subtle"><?= $row['incident_count'] ?></span>
                      <?php endif; ?>
                    </td>
                    <td>
                      <?php if ($row['downtime_min'] === 0): ?>
                        <span class="text-success fw-600"><i class="fa-regular fa-circle-check me-1"></i>0 phút</span>
                      <?php else: ?>
                        <span class="text-danger fw-700"><?= number_format($row['downtime_min']) ?> phút</span>
                        <div class="text-muted" style="font-size:0.72rem;">(~<?= round($row['downtime_min'] / 60, 1) ?>h)</div>
                      <?php endif; ?>
                    </td>
                    <td>
                      <?= $row['mttr_min'] > 0 ? "<strong>{$row['mttr_min']}</strong> phút" : '<span class="text-muted">N/A</span>' ?>
                    </td>
                    <td>
                      <?php if ($row['uptime_pct'] >= 99.5): ?>
                        <span class="badge bg-success" style="font-weight:600;"><i class="fa-solid fa-check-double me-1"></i>Đạt SLA 99.5%</span>
                      <?php elseif ($row['uptime_pct'] >= 98.0): ?>
                        <span class="badge bg-warning text-dark"><i class="fa-solid fa-circle-exclamation me-1"></i>Sát Ngưỡng</span>
                      <?php else: ?>
                        <span class="badge bg-danger"><i class="fa-solid fa-xmark me-1"></i>Vi Phạm SLA</span>
                      <?php endif; ?>
                    </td>
                    <td class="text-end no-print">
                      <a href="../index.php?service_history=<?= (int) $row['id'] ?>" target="_blank" rel="noopener" class="btn btn-xs btn-outline-teal d-inline-flex align-items-center gap-1" style="font-size:0.75rem; padding:3px 8px;" title="Xem biểu đồ lịch sử 90 ngày của dịch vụ này">
                        <i class="fa-solid fa-chart-simple"></i>Lịch sử
                      </a>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>

        <!-- Khối Đánh Giá Vận Hành & Khuyến Nghị Kỹ Thuật (Executive Operational Insights) -->
        <div class="row g-4">
          <div class="col-lg-6">
            <div class="p-4 rounded-3 h-100" style="background: rgba(16, 185, 129, 0.08); border: 1px solid rgba(16, 185, 129, 0.25);">
              <div class="d-flex align-items-center gap-2 mb-2">
                <i class="fa-solid fa-circle-check text-success fs-5"></i>
                <h6 class="fw-800 text-success mb-0">Điểm Sáng Vận Hành &amp; Độ Sẵn Sàng Cao</h6>
              </div>
              <p class="small text-muted mb-2">
                <?php if ($systemAvgUptime >= 99.5): ?>
                  Độ khả dụng toàn trường trung bình 90 ngày đạt <strong><?= number_format($systemAvgUptime, 2) ?>%</strong>, đạt/vượt cam kết chất lượng chuẩn SLA (99.50%). Đã có <strong><?= $perfectServiceCount ?> dịch vụ</strong> duy trì độ sẵn sàng tuyệt đối 100% không phát sinh gián đoạn kỹ thuật.
                <?php else: ?>
                  Độ khả dụng toàn trường trung bình 90 ngày hiện đạt <strong><?= number_format($systemAvgUptime, 2) ?>%</strong> (chưa đạt mục tiêu SLA 99.50%). Hiện có <strong><?= $perfectServiceCount ?> dịch vụ</strong> duy trì độ sẵn sàng tuyệt đối 100%; cần ưu tiên rà soát các dịch vụ phát sinh gián đoạn bên trên.
                <?php endif; ?>
              </p>
              <ul class="small text-muted mb-0 ps-3">
                <li>Hạ tầng Wifi eduroam và Cổng thông tin sinh viên hoạt động ổn định liên tục.</li>
                <li>Công tác bảo trì định kỳ được thực hiện đúng kế hoạch ngoài giờ cao điểm giảng dạy.</li>
              </ul>
            </div>
          </div>
          <div class="col-lg-6">
            <div class="p-4 rounded-3 h-100" style="background: rgba(0, 122, 120, 0.08); border: 1px solid rgba(0, 122, 120, 0.25);">
              <div class="d-flex align-items-center gap-2 mb-2">
                <i class="fa-solid fa-lightbulb fs-5" style="color:var(--teal-primary)"></i>
                <h6 class="fw-800 mb-0" style="color:var(--teal-primary)">Khuyến Nghị Kỹ Thuật &amp; Tối Ưu Hóa Tiếp Theo</h6>
              </div>
              <p class="small text-muted mb-2">
                Để bảo đảm chỉ số MTTR &lt; 60 phút và nâng cao tính chịu tải trước các đợt cao điểm thi học kỳ:
              </p>
              <ul class="small text-muted mb-0 ps-3">
                <li>Thiết lập cảnh báo sớm tự động (Webhook/Email) khi tải CPU cụm máy chủ LMS (Moodle) vượt ngưỡng 80%.</li>
                <li>Phối hợp nhà mạng dự phòng tuyến cáp quang bổ sung để duy trì ổn định cổng thanh toán học phí trực tuyến.</li>
              </ul>
            </div>
          </div>
        </div>

      </div>

      <!-- ========================================================
           TAB 6: NHẬT KÝ HOẠT ĐỘNG (AUDIT LOGS & STATUS HISTORY)
      ======================================================== -->
      <div class="tab-pane fade" id="tab-audit">
        <div class="row g-4">
          <!-- Bảng 1: Nhật ký thao tác quản trị -->
          <div class="col-lg-7">
            <div class="utc-card p-4 h-100">
              <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
                <h6 class="fw-800 mb-0" style="color:var(--teal-primary)"><i class="fa-solid fa-clock-rotate-left me-2"></i>Nhật Ký Thao Tác (Activity Logs)</h6>
                <div class="d-flex align-items-center gap-2">
                  <input type="text" id="auditSearchInput" class="form-control form-control-sm" style="width: 190px;" placeholder="Lọc nhật ký..." oninput="filterAuditTable(true)" />
                  <button type="button" class="btn btn-sm btn-outline-teal text-nowrap" onclick="exportAuditLogsCsv()" title="Xuất file Excel nhật ký hoạt động">
                    <i class="fa-solid fa-file-excel me-1"></i>Xuất Excel
                  </button>
                </div>
              </div>
              <div class="row g-2 align-items-center mb-3">
                <div class="col-sm-4">
                  <select id="auditActionFilter" class="form-select form-select-sm" onchange="filterAuditTable(true)">
                    <option value="all">-- Tất cả hành động --</option>
                    <?php foreach ($auditActionTypes as $act): ?>
                      <option value="<?= htmlspecialchars($act) ?>"><?= htmlspecialchars($act) ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <div class="col-sm-4">
                  <input type="date" id="auditDateFilter" class="form-control form-control-sm" onchange="filterAuditTable(true)" title="Lọc theo ngày" />
                </div>
                <div class="col-sm-3">
                  <select id="auditPageSize" class="form-select form-select-sm" onchange="filterAuditTable(true)" title="Số dòng mỗi trang">
                    <option value="20" selected>20 dòng/trang</option>
                    <option value="50">50 dòng/trang</option>
                    <option value="100">100 dòng/trang</option>
                    <option value="all">Hiển thị tất cả</option>
                  </select>
                </div>
                <div class="col-sm-1">
                  <button type="button" class="btn btn-sm btn-outline-secondary w-100" onclick="resetAuditFilters()" title="Đặt lại bộ lọc nhật ký">
                    <i class="fa-solid fa-rotate-left"></i>
                  </button>
                </div>
              </div>
              <div class="table-responsive admin-table border" style="max-height: 480px; overflow-y: auto;">
                <table class="table align-middle mb-0 small" id="auditLogsTable">
                  <thead>
                    <tr><th>Thời Gian</th><th>Người Thực Hiện</th><th>Hành Động</th><th>Chi Tiết</th><th>IP</th></tr>
                  </thead>
                  <tbody>
                    <?php if (empty($activityLogs)): ?>
                      <tr><td colspan="5" class="text-center py-4 text-muted">Chưa có nhật ký nào.</td></tr>
                    <?php else: foreach ($activityLogs as $log): ?>
                      <tr class="audit-row"
                          data-log-id="<?= (int)$log['id'] ?>"
                          data-action="<?= htmlspecialchars($log['action'] ?? '') ?>"
                          data-date="<?= date('Y-m-d', strtotime($log['created_at'])) ?>"
                          data-search="<?= htmlspecialchars(mb_strtolower(($log['username'] ?? '') . ' ' . ($log['action'] ?? '') . ' ' . ($log['details'] ?? '') . ' ' . ($log['ip_address'] ?? ''))) ?>">
                        <td class="text-muted"><?= date('d/m H:i:s', strtotime($log['created_at'])) ?></td>
                        <td><strong><?= htmlspecialchars($log['username']) ?></strong></td>
                        <td><span class="badge bg-light text-dark border"><?= htmlspecialchars($log['action']) ?></span></td>
                        <td><?= htmlspecialchars($log['details'] ?? '') ?></td>
                        <td><code><?= htmlspecialchars($log['ip_address'] ?? '127.0.0.1') ?></code></td>
                      </tr>
                    <?php endforeach; endif; ?>
                  </tbody>
                </table>
              </div>
              <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mt-2 small text-muted" id="auditPaginationBar">
                <span id="auditPaginationInfo">Hiển thị 0 / 0 nhật ký</span>
                <div class="btn-group btn-group-sm">
                  <button type="button" class="btn btn-outline-secondary" id="btnAuditPrev" onclick="changeAuditPage(-1)">
                    <i class="fa-solid fa-chevron-left"></i> Trước
                  </button>
                  <button type="button" class="btn btn-outline-secondary" id="btnAuditNext" onclick="changeAuditPage(1)">
                    Sau <i class="fa-solid fa-chevron-right"></i>
                  </button>
                </div>
              </div>
            </div>
          </div>

          <!-- Bảng 2: Lịch sử thay đổi trạng thái dịch vụ -->
          <div class="col-lg-5">
            <div class="utc-card p-4 h-100">
              <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
                <h6 class="fw-800 mb-0" style="color:var(--teal-primary)"><i class="fa-solid fa-timeline me-2"></i>Lịch Sử Thay Đổi Trạng Thái Dịch Vụ</h6>
                <div class="d-flex align-items-center gap-2">
                  <input type="text" id="statusHistSearchInput" class="form-control form-control-sm" style="width: 150px;" placeholder="Lọc lịch sử..." oninput="filterStatusHistoryTable()" />
                  <button type="button" class="btn btn-sm btn-outline-teal text-nowrap" onclick="exportStatusHistoryCsv()" title="Xuất file Excel lịch sử trạng thái dịch vụ">
                    <i class="fa-solid fa-file-excel me-1"></i>Xuất Excel
                  </button>
                </div>
              </div>
              <div class="table-responsive admin-table border" style="max-height: 480px; overflow-y: auto;">
                <table class="table align-middle mb-0 small" id="statusHistoryTable">
                  <thead>
                    <tr><th>Thời Gian</th><th>Dịch Vụ</th><th>Chuyển Đổi</th><th>Lý Do / Người Đổi</th></tr>
                  </thead>
                  <tbody>
                    <?php
                    $statusHistoryViMap = [
                        'operational'    => ['label' => 'Hoạt động tốt',      'badge' => 'bg-success-subtle text-success border border-success-subtle'],
                        'degraded'       => ['label' => 'Hiệu năng giảm',     'badge' => 'bg-warning-subtle text-warning-emphasis border border-warning-subtle'],
                        'partial_outage' => ['label' => 'Gián đoạn một phần', 'badge' => 'bg-warning-subtle text-warning-emphasis border border-warning-subtle'],
                        'major_outage'   => ['label' => 'Sự cố nghiêm trọng', 'badge' => 'bg-danger-subtle text-danger border border-danger-subtle'],
                        'maintenance'    => ['label' => 'Đang bảo trì',       'badge' => 'bg-info-subtle text-info-emphasis border border-info-subtle'],
                    ];
                    ?>
                    <?php if (empty($statusHistory)): ?>
                      <tr><td colspan="4" class="text-center py-4 text-muted">Chưa có thay đổi nào.</td></tr>
                    <?php else: foreach ($statusHistory as $sh):
                      $oldRaw = (string) ($sh['old_status'] ?? '');
                      $newRaw = (string) ($sh['new_status'] ?? '');
                      $oldVi  = $statusHistoryViMap[$oldRaw] ?? ['label' => $oldRaw, 'badge' => 'bg-secondary-subtle text-secondary-emphasis border'];
                      $newVi  = $statusHistoryViMap[$newRaw] ?? ['label' => $newRaw, 'badge' => 'bg-primary-subtle text-primary-emphasis border'];
                    ?>
                      <tr class="status-history-row"
                          data-history-id="<?= (int)$sh['id'] ?>"
                          data-search="<?= htmlspecialchars(mb_strtolower(($sh['service_name'] ?? '') . ' ' . $oldRaw . ' ' . $oldVi['label'] . ' ' . $newRaw . ' ' . $newVi['label'] . ' ' . ($sh['reason'] ?? '') . ' ' . ($sh['changer_name'] ?? ''))) ?>">
                        <td class="text-muted"><?= date('d/m H:i', strtotime($sh['created_at'])) ?></td>
                        <td><strong><?= htmlspecialchars($sh['service_name'] ?? "#{$sh['service_id']}") ?></strong></td>
                        <td>
                          <span class="badge <?= $oldVi['badge'] ?>"><?= htmlspecialchars($oldVi['label']) ?></span>
                          <i class="fa-solid fa-arrow-right mx-1 fa-xs"></i>
                          <span class="badge <?= $newVi['badge'] ?>"><?= htmlspecialchars($newVi['label']) ?></span>
                        </td>
                        <td>
                          <div class="text-truncate" style="max-width:140px"><?= htmlspecialchars($sh['reason'] ?? '') ?></div>
                          <div class="text-muted" style="font-size:0.75rem"><?= htmlspecialchars($sh['changer_name'] ?? 'System') ?></div>
                        </td>
                      </tr>
                    <?php endforeach; endif; ?>
                  </tbody>
                </table>
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- ========================================================
           TAB 7: QUẢN LÝ TÀI KHOẢN NGƯỜI DÙNG & SINH VIÊN
      ======================================================== -->
      <?php if ($adminRole === 'admin'): ?>
      <div class="tab-pane fade" id="tab-subscribers">
        <div class="utc-card p-4">
          <!-- Header & Actions -->
          <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
            <div>
              <h5 class="fw-800 mb-0" style="color:var(--teal-primary)">
                <i class="fa-solid fa-users-gear me-2"></i>Quản lý tài khoản
              </h5>
              <p class="text-muted small mb-0">Quản trị danh sách tài khoản, phân quyền vai trò và xử lý các yêu cầu cấp lại mật khẩu.</p>
            </div>
            <div class="d-flex align-items-center flex-wrap gap-2">
              <span class="badge bg-success-subtle text-success border border-success-subtle py-2 px-3 fw-600"
                    title="Hệ thống tự động xóa các tài khoản sinh viên đã tồn tại từ 6 năm trở lên">
                <i class="fa-solid fa-clock-rotate-left me-1"></i>Tự động xóa TK SV từ 6 năm
              </span>
              <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#modalCreateUser" style="background-color:var(--teal-primary);border-color:var(--teal-primary)">
                <i class="fa-solid fa-user-plus me-1"></i>Thêm Tài Khoản Mới
              </button>
            </div>
          </div>

          <!-- Sub-pills Navigation -->
          <ul class="nav nav-pills mb-3 gap-2" id="accountSubTabs" role="tablist">
            <li class="nav-item">
              <button class="nav-link active btn-sm" data-bs-toggle="pill" data-bs-target="#subtab-users">
                <i class="fa-solid fa-users me-1"></i>Danh sách tài khoản
                <span class="badge bg-light text-dark border ms-1"><?= count($allUsers) ?></span>
              </button>
            </li>
            <li class="nav-item">
              <button class="nav-link btn-sm" data-bs-toggle="pill" data-bs-target="#subtab-resets">
                <i class="fa-solid fa-key me-1"></i>Yêu Cầu Cấp Lại Mật Khẩu
                <?php if ($pendingResetCount > 0): ?>
                  <span class="badge bg-danger ms-1"><?= $pendingResetCount ?> chờ cấp</span>
                <?php else: ?>
                  <span class="badge bg-light text-dark border ms-1">0</span>
                <?php endif; ?>
              </button>
            </li>
            <li class="nav-item">
              <button class="nav-link btn-sm" data-bs-toggle="pill" data-bs-target="#subtab-subscriptions">
                <i class="fa-solid fa-bell me-1"></i>Đăng Ký Nhận Thông Báo
                <span class="badge bg-light text-dark border ms-1"><?= count($subscribers) ?></span>
              </button>
            </li>
          </ul>

          <div class="tab-content pt-1">
            <!-- 1. SUBTAB: DANH SÁCH TÀI KHOẢN (USERS) -->
            <div class="tab-pane fade show active" id="subtab-users">
              <div class="row g-2 align-items-center mb-3">
                <div class="col-md-6">
                  <div class="input-group input-group-sm">
                    <span class="input-group-text"><i class="fa-solid fa-magnifying-glass"></i></span>
                    <input type="text" id="userSearchInput" class="form-control" placeholder="Tìm theo username, họ tên hoặc email..." oninput="filterUsersTable()" />
                  </div>
                </div>
                <div class="col-md-4">
                  <select id="userRoleFilter" class="form-select form-select-sm" onchange="filterUsersTable()">
                    <option value="all">-- Tất cả vai trò --</option>
                    <option value="admin">Quản trị viên</option>
                    <option value="it_staff">Phòng IT</option>
                    <option value="student">Sinh viên</option>
                  </select>
                </div>
                <div class="col-md-2">
                  <button type="button" class="btn btn-sm btn-outline-secondary w-100" onclick="resetUserFilters()">
                    <i class="fa-solid fa-rotate-left me-1"></i>Đặt lại
                  </button>
                </div>
              </div>
              <div class="table-responsive admin-table border">
                <table class="table align-middle mb-0" id="usersTable">
                  <thead>
                    <tr>
                      <th>ID</th>
                      <th>Tên đăng nhập / Mã SV</th>
                      <th>Họ và tên</th>
                      <th>Email liên hệ</th>
                      <th>Vai trò</th>
                      <th>Trạng thái</th>
                      <th>Ngày tạo</th>
                      <th>Hạn sử dụng</th>
                      <th class="text-end">Hành động quản lý</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php if (empty($allUsers)): ?>
                      <tr><td colspan="9" class="text-center py-4 text-muted">Chưa có tài khoản nào trong hệ thống.</td></tr>
                    <?php else: foreach ($allUsers as $u): ?>
                      <?php $expInfo = formatStudentExpiryInfo($u['expires_at'] ?? null, (string) ($u['role'] ?? 'student')); ?>
                      <tr class="user-row"
                          data-role="<?= htmlspecialchars($u['role']) ?>"
                          data-search="<?= htmlspecialchars(mb_strtolower(($u['username'] ?? '') . ' ' . ($u['full_name'] ?? '') . ' ' . ($u['email'] ?? ''))) ?>">
                        <td><code>#<?= $u['id'] ?></code></td>
                        <td>
                          <strong><?= htmlspecialchars($u['username']) ?></strong>
                          <?php if ((int)$u['id'] === $adminId): ?>
                            <span class="badge bg-primary-subtle text-primary ms-1" style="font-size:0.7rem">Bạn</span>
                          <?php endif; ?>
                        </td>
                        <td><?= htmlspecialchars($u['full_name'] ?: 'Chưa cập nhật') ?></td>
                        <td><a href="mailto:<?= htmlspecialchars($u['email']) ?>" class="text-decoration-none"><?= htmlspecialchars($u['email']) ?></a></td>
                        <td>
                          <?php if ($u['role'] === 'student'): ?>
                            <button type="button"
                                    class="badge admin-role-pill-btn bg-teal-soft text-teal border border-teal-subtle"
                                    onclick="openChangeRoleModal(<?= (int)$u['id'] ?>, '<?= htmlspecialchars($u['username'], ENT_QUOTES) ?>', '<?= htmlspecialchars($u['role'], ENT_QUOTES) ?>')"
                                    title="Nhấn để chỉnh sửa vai trò"
                                    aria-label="Chỉnh sửa vai trò tài khoản <?= htmlspecialchars($u['username'], ENT_QUOTES) ?>">
                              <i class="fa-solid fa-user-graduate me-1"></i>Sinh viên<i class="fa-solid fa-pen ms-1 admin-role-edit-cue"></i>
                            </button>
                          <?php elseif ($u['role'] === 'it_staff'): ?>
                            <button type="button"
                                    class="badge admin-role-pill-btn bg-info-subtle text-info-emphasis border border-info-subtle"
                                    onclick="openChangeRoleModal(<?= (int)$u['id'] ?>, '<?= htmlspecialchars($u['username'], ENT_QUOTES) ?>', '<?= htmlspecialchars($u['role'], ENT_QUOTES) ?>')"
                                    title="Nhấn để chỉnh sửa vai trò"
                                    aria-label="Chỉnh sửa vai trò tài khoản <?= htmlspecialchars($u['username'], ENT_QUOTES) ?>">
                              <i class="fa-solid fa-headset me-1"></i>Phòng IT<i class="fa-solid fa-pen ms-1 admin-role-edit-cue"></i>
                            </button>
                          <?php else: ?>
                            <button type="button"
                                    class="badge admin-role-pill-btn bg-danger-subtle text-danger border border-danger-subtle"
                                    onclick="openChangeRoleModal(<?= (int)$u['id'] ?>, '<?= htmlspecialchars($u['username'], ENT_QUOTES) ?>', '<?= htmlspecialchars($u['role'], ENT_QUOTES) ?>')"
                                    title="Nhấn để chỉnh sửa vai trò"
                                    aria-label="Chỉnh sửa vai trò tài khoản <?= htmlspecialchars($u['username'], ENT_QUOTES) ?>">
                              <i class="fa-solid fa-shield-halved me-1"></i>Quản trị viên<i class="fa-solid fa-pen ms-1 admin-role-edit-cue"></i>
                            </button>
                          <?php endif; ?>
                        </td>
                        <td>
                          <?php if (($u['status'] ?? 'active') === 'locked'): ?>
                            <span class="badge bg-danger text-white"><i class="fa-solid fa-ban me-1"></i>Đã khóa</span>
                          <?php else: ?>
                            <span class="badge bg-success-subtle text-success border border-success-subtle"><i class="fa-solid fa-circle-check me-1"></i>Hoạt động</span>
                          <?php endif; ?>
                        </td>
                        <td class="small text-muted"><?= date('d/m/Y H:i', strtotime($u['created_at'])) ?></td>
                        <td>
                          <span class="badge <?= htmlspecialchars($expInfo['badge_class']) ?>" style="font-size:0.74rem">
                            <i class="fa-regular fa-hourglass-half me-1"></i><?= htmlspecialchars($expInfo['label']) ?>
                          </span>
                          <div class="text-muted mt-1" style="font-size:0.71rem"><?= htmlspecialchars($expInfo['sublabel']) ?></div>
                        </td>
                        <td class="text-end">
                          <div class="dropdown d-inline-block admin-user-action-dropdown">
                            <button type="button"
                                    class="btn btn-sm btn-outline-secondary admin-gear-btn"
                                    data-bs-toggle="dropdown"
                                    data-bs-popper-config='{"strategy":"fixed"}'
                                    aria-expanded="false"
                                    title="Hành động quản lý"
                                    aria-label="Hành động quản lý tài khoản <?= htmlspecialchars($u['username'], ENT_QUOTES) ?>">
                              <i class="fa-solid fa-gear"></i>
                            </button>
                            <ul class="dropdown-menu dropdown-menu-end shadow-sm admin-gear-menu">
                              <li>
                                <button type="button" class="dropdown-item d-flex align-items-center gap-2"
                                        onclick="openResetPasswordModal(<?= (int)$u['id'] ?>, '<?= htmlspecialchars($u['username'], ENT_QUOTES) ?>', '<?= htmlspecialchars($u['full_name'] ?? '', ENT_QUOTES) ?>')">
                                  <i class="fa-solid fa-key text-primary fa-fw"></i>
                                  <span>Cấp mật khẩu</span>
                                </button>
                              </li>
                              <?php if ((int)$u['id'] !== $adminId): ?>
                                <li>
                                  <form method="POST" action="index.php" class="m-0"
                                        onsubmit="return confirm('Bạn có chắc muốn <?= ($u['status'] ?? 'active') === 'locked' ? 'mở khóa' : 'tạm khóa' ?> tài khoản <?= htmlspecialchars($u['username'], ENT_QUOTES) ?>?');">
                                    <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
                                    <input type="hidden" name="action" value="toggle_user_status" />
                                    <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>" />
                                    <button type="submit" class="dropdown-item d-flex align-items-center gap-2 <?= ($u['status'] ?? 'active') === 'locked' ? 'text-success' : 'text-warning-emphasis' ?>">
                                      <i class="fa-solid <?= ($u['status'] ?? 'active') === 'locked' ? 'fa-lock-open text-success' : 'fa-lock text-warning' ?> fa-fw"></i>
                                      <span><?= ($u['status'] ?? 'active') === 'locked' ? 'Mở khóa tài khoản' : 'Khóa tài khoản' ?></span>
                                    </button>
                                  </form>
                                </li>
                                <li><hr class="dropdown-divider my-1"></li>
                                <li>
                                  <form method="POST" action="index.php" class="m-0"
                                        onsubmit="return confirm('Bạn có chắc chắn muốn xóa vĩnh viễn tài khoản <?= htmlspecialchars($u['username'], ENT_QUOTES) ?> khỏi hệ thống?');">
                                    <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
                                    <input type="hidden" name="action" value="delete_user" />
                                    <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>" />
                                    <button type="submit" class="dropdown-item d-flex align-items-center gap-2 text-danger">
                                      <i class="fa-regular fa-trash-can fa-fw"></i>
                                      <span>Xóa tài khoản</span>
                                    </button>
                                  </form>
                                </li>
                              <?php endif; ?>
                            </ul>
                          </div>
                        </td>
                      </tr>
                    <?php endforeach; endif; ?>
                  </tbody>
                </table>
              </div>
            </div>

            <!-- 2. SUBTAB: YÊU CẦU CẤP LẠI MẬT KHẨU (PASSWORD RESET REQUESTS) -->
            <div class="tab-pane fade" id="subtab-resets">
              <div class="table-responsive admin-table border">
                <table class="table align-middle mb-0">
                  <thead>
                    <tr>
                      <th>Mã Yêu Cầu</th>
                      <th>Sinh viên yêu cầu</th>
                      <th>Email liên hệ gửi yêu cầu</th>
                      <th>Thời gian gửi</th>
                      <th>Trạng thái</th>
                      <th>Mật khẩu mới do Admin cấp</th>
                      <th class="text-end">Thao tác phê duyệt</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php if (empty($resetRequests)): ?>
                      <tr>
                        <td colspan="7" class="text-center py-4 text-muted">
                          <i class="fa-solid fa-circle-check text-success fa-2x mb-2"></i><br>
                          Hiện không có yêu cầu cấp lại mật khẩu nào từ sinh viên.
                        </td>
                      </tr>
                    <?php else: foreach ($resetRequests as $r): ?>
                      <tr>
                        <td><code>#REQ-<?= str_pad((string)$r['id'], 3, '0', STR_PAD_LEFT) ?></code></td>
                        <td>
                          <strong><?= htmlspecialchars($r['username']) ?></strong>
                          <div class="small text-muted"><?= htmlspecialchars($r['full_name'] ?: ($r['user_fullname'] ?? 'Chưa cập nhật')) ?></div>
                        </td>
                        <td>
                          <?php
                            $reqEmailVal = trim((string) ($r['email'] ?? ''));
                            $origEmailVal = trim((string) ($r['user_email'] ?? ''));
                            $emailMatches = ($origEmailVal !== '' && strcasecmp($reqEmailVal, $origEmailVal) === 0);
                          ?>
                          <a href="mailto:<?= htmlspecialchars($reqEmailVal) ?>" class="text-decoration-none fw-600"><?= htmlspecialchars($reqEmailVal) ?></a>
                          <?php if ($origEmailVal !== '' && $emailMatches): ?>
                            <div class="mt-1"><span class="badge bg-success-subtle text-success border border-success-subtle" style="font-size:0.68rem"><i class="fa-solid fa-check me-1"></i>Khớp email tài khoản</span></div>
                          <?php elseif ($origEmailVal !== ''): ?>
                            <div class="mt-1"><span class="badge bg-danger-subtle text-danger border border-danger-subtle" style="font-size:0.68rem"><i class="fa-solid fa-triangle-exclamation me-1"></i>Khác email gốc (<?= htmlspecialchars($origEmailVal) ?>) — cần xác minh</span></div>
                          <?php endif; ?>
                        </td>
                        <td class="small text-muted"><?= date('d/m/Y H:i', strtotime($r['created_at'])) ?></td>
                        <td>
                          <?php if ($r['status'] === 'pending'): ?>
                            <span class="badge bg-warning text-dark"><i class="fa-solid fa-clock me-1"></i>Chờ Admin cấp mật khẩu</span>
                          <?php elseif ($r['status'] === 'completed'): ?>
                            <span class="badge bg-success"><i class="fa-solid fa-check-double me-1"></i>Đã cấp mật khẩu</span>
                          <?php else: ?>
                            <span class="badge bg-secondary">Đã hủy</span>
                          <?php endif; ?>
                        </td>
                        <td>
                          <?php if (!empty($r['new_password_temp'])): ?>
                            <div class="d-flex align-items-center gap-1">
                              <code class="p-1 px-2 border rounded bg-white text-success fw-bold font-monospace"><?= htmlspecialchars($r['new_password_temp']) ?></code>
                              <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" style="font-size:0.72rem" 
                                      onclick="navigator.clipboard.writeText('<?= htmlspecialchars($r['new_password_temp'], ENT_QUOTES) ?>'); alert('Đã sao chép mật khẩu!');" 
                                      title="Sao chép mật khẩu">
                                <i class="fa-regular fa-copy"></i>
                              </button>
                            </div>
                          <?php else: ?>
                            <span class="text-muted small">--</span>
                          <?php endif; ?>
                        </td>
                        <td class="text-end">
                          <?php if ($r['status'] === 'pending'): ?>
                            <button type="button" class="btn btn-sm btn-success py-1 px-2" style="font-size:0.78rem"
                                    onclick="openApproveResetModal(<?= $r['id'] ?>, <?= $r['user_id'] ?>, '<?= htmlspecialchars($r['username'], ENT_QUOTES) ?>', '<?= htmlspecialchars($r['full_name'] ?: ($r['user_fullname'] ?? ''), ENT_QUOTES) ?>', '<?= htmlspecialchars($r['email'], ENT_QUOTES) ?>')">
                              <i class="fa-solid fa-key me-1"></i>Cấp Mật Khẩu Cho SV
                            </button>
                            <form method="POST" action="index.php" class="d-inline ms-1" onsubmit="return confirm('Hủy yêu cầu quên mật khẩu này?');">
                              <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
                              <input type="hidden" name="action" value="cancel_reset_request" />
                              <input type="hidden" name="request_id" value="<?= $r['id'] ?>" />
                              <button type="submit" class="btn btn-sm btn-outline-secondary py-1 px-2" style="font-size:0.75rem" title="Hủy yêu cầu">
                                Hủy
                              </button>
                            </form>
                          <?php else: ?>
                            <button type="button" class="btn btn-sm btn-outline-primary py-0 px-2" style="font-size:0.75rem"
                                    onclick="openApproveResetModal(<?= $r['id'] ?>, <?= $r['user_id'] ?>, '<?= htmlspecialchars($r['username'], ENT_QUOTES) ?>', '<?= htmlspecialchars($r['full_name'] ?: ($r['user_fullname'] ?? ''), ENT_QUOTES) ?>', '<?= htmlspecialchars($r['email'], ENT_QUOTES) ?>')">
                              <i class="fa-solid fa-rotate me-1"></i>Cấp lại MK khác
                            </button>
                          <?php endif; ?>
                        </td>
                      </tr>
                    <?php endforeach; endif; ?>
                  </tbody>
                </table>
              </div>
            </div>

            <!-- 3. SUBTAB: ĐĂNG KÝ NHẬN THÔNG BÁO (SUBSCRIPTIONS) -->
            <div class="tab-pane fade" id="subtab-subscriptions">
              <!-- Bộ lọc danh sách đăng ký nhận thông báo -->
              <div class="row g-2 align-items-center mb-3">
                <div class="col-md-3">
                  <div class="input-group input-group-sm">
                    <span class="input-group-text"><i class="fa-solid fa-magnifying-glass"></i></span>
                    <input type="text" id="subSearchInput" class="form-control" placeholder="Tìm theo email / webhook..." oninput="filterSubscribersTable()" />
                  </div>
                </div>
                <div class="col-md-2">
                  <select id="subTypeFilter" class="form-select form-select-sm" onchange="filterSubscribersTable()">
                    <option value="all">-- Tất cả kênh --</option>
                    <option value="email">Email</option>
                    <option value="slack">Slack</option>
                  </select>
                </div>
                <div class="col-md-2">
                  <select id="subStatusFilter" class="form-select form-select-sm" onchange="filterSubscribersTable()">
                    <option value="all">-- Tất cả trạng thái --</option>
                    <option value="verified">Đã xác thực</option>
                    <option value="pending">Chờ xác thực</option>
                  </select>
                </div>
                <div class="col-md-5 d-flex align-items-center justify-content-end flex-wrap gap-2">
                  <button type="button" class="btn btn-sm btn-outline-secondary" onclick="resetSubscriberFilters()" title="Đặt lại bộ lọc">
                    <i class="fa-solid fa-rotate-left"></i>
                  </button>
                  <button type="button" class="btn btn-sm btn-outline-teal text-nowrap" onclick="exportSubscribersCsv()" title="Xuất file Excel danh sách đăng ký">
                    <i class="fa-solid fa-file-excel me-1"></i>Xuất Excel
                  </button>
                  <?php if ($adminRole === 'admin'): ?>
                    <form method="POST" action="index.php" class="d-inline" onsubmit="return confirm('Gửi thông báo kiểm tra tới tất cả kênh đã xác thực?');">
                      <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
                      <input type="hidden" name="action" value="send_test_notification" />
                      <input type="hidden" name="subscription_id" value="0" />
                      <button type="submit" class="btn btn-sm btn-outline-primary text-nowrap" title="Gửi thông báo thử nghiệm tới tất cả kênh đã xác thực">
                        <i class="fa-regular fa-paper-plane me-1"></i>Gửi thử tất cả
                      </button>
                    </form>
                  <?php endif; ?>
                  <span class="badge bg-light text-secondary border text-nowrap" id="subVisibleCount"><?= count($subscribers) ?>/<?= count($subscribers) ?></span>
                </div>
              </div>

              <div class="table-responsive admin-table border">
                <table class="table align-middle mb-0" id="subscribersTable">
                  <thead>
                    <tr>
                      <th>ID</th>
                      <th>Kênh</th>
                      <th>Địa chỉ nhận (Email / Webhook)</th>
                      <th>Trạng thái</th>
                      <th>Ngày đăng ký</th>
                      <th class="text-end">Thao tác</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php if (empty($subscribers)): ?>
                      <tr>
                        <td colspan="6" class="text-center py-4 text-muted">
                          Chưa có người dùng nào đăng ký nhận thông báo.
                        </td>
                      </tr>
                    <?php else: foreach ($subscribers as $sub): ?>
                      <tr class="subscriber-row"
                          data-sub-id="<?= (int)$sub['id'] ?>"
                          data-type="<?= htmlspecialchars($sub['type'] ?? 'email') ?>"
                          data-verified="<?= !empty($sub['verified']) ? 'verified' : 'pending' ?>"
                          data-search="<?= htmlspecialchars(mb_strtolower(($sub['endpoint'] ?? '') . ' ' . ($sub['type'] ?? ''))) ?>">
                        <td><code>#<?= $sub['id'] ?></code></td>
                        <td>
                          <?php if ($sub['type'] === 'slack'): ?>
                            <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle"><i class="fa-brands fa-slack me-1"></i>Slack</span>
                          <?php else: ?>
                            <span class="badge bg-primary-subtle text-primary border border-primary-subtle"><i class="fa-regular fa-envelope me-1"></i>Email</span>
                          <?php endif; ?>
                        </td>
                        <td class="text-break small fw-600"><?= htmlspecialchars($sub['endpoint']) ?></td>
                        <td>
                          <?php if (!empty($sub['verified'])): ?>
                            <span class="badge bg-success-subtle text-success border border-success-subtle"><i class="fa-solid fa-circle-check me-1"></i>Đã xác thực</span>
                          <?php else: ?>
                            <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle"><i class="fa-regular fa-clock me-1"></i>Chờ xác thực</span>
                          <?php endif; ?>
                        </td>
                        <td class="small text-muted"><?= date('d/m/Y H:i', strtotime($sub['created_at'])) ?></td>
                        <td class="text-end text-nowrap">
                          <?php if (empty($sub['verified'])): ?>
                            <form method="POST" action="index.php" class="d-inline me-1">
                              <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
                              <input type="hidden" name="action" value="verify_subscription" />
                              <input type="hidden" name="subscription_id" value="<?= $sub['id'] ?>" />
                              <button type="submit" class="btn btn-sm btn-outline-success py-0 px-2" style="font-size:0.75rem" title="Kích hoạt xác thực thủ công">
                                <i class="fa-solid fa-check me-1"></i>Kích hoạt
                              </button>
                            </form>
                          <?php elseif ($adminRole === 'admin'): ?>
                            <form method="POST" action="index.php" class="d-inline me-1">
                              <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
                              <input type="hidden" name="action" value="send_test_notification" />
                              <input type="hidden" name="subscription_id" value="<?= $sub['id'] ?>" />
                              <button type="submit" class="btn btn-sm btn-outline-primary py-0 px-2" style="font-size:0.75rem" title="Gửi thử thông báo tới kênh này">
                                <i class="fa-regular fa-paper-plane me-1"></i>Gửi thử
                              </button>
                            </form>
                          <?php endif; ?>
                          <form method="POST" action="index.php" class="d-inline" onsubmit="return confirm('Xóa kênh đăng ký thông báo này?');">
                            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
                            <input type="hidden" name="action" value="delete_subscription" />
                            <input type="hidden" name="subscription_id" value="<?= $sub['id'] ?>" />
                            <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-2" style="font-size:0.75rem" title="Xóa đăng ký">
                              <i class="fa-regular fa-trash-can"></i>
                            </button>
                          </form>
                        </td>
                      </tr>
                    <?php endforeach; endif; ?>
                  </tbody>
                </table>
              </div>
            </div>
          </div>
        </div>
      </div>
      <?php endif; ?>

      <!-- ========================================================
           TAB 4: HÀNG ĐỢI SỰ CỐ FIFO & LỊCH BÁO CÁO (FIRST-IN, FIRST-OUT)
      ======================================================== -->
      <div class="tab-pane fade" id="tab-fifo-incidents">
        <div class="utc-card p-4">
          <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
            <div>
              <h5 class="utc-card-title mb-1 d-flex align-items-center gap-2">
                <i class="fa-solid fa-list-ol text-danger"></i>Hàng Đợi &amp; Lịch Báo Cáo Sự Cố Ưu Tiên FIFO
              </h5>
              <p class="text-muted small mb-0">
                Cơ chế hàng đợi FIFO (First-In, First-Out): Sự cố nào được người dùng/sinh viên gửi trước sẽ được đánh số thứ tự (#1, #2, #3...) và ưu tiên xử lý trước.
              </p>
            </div>
            <div class="d-flex align-items-center gap-2">
              <button type="button" class="btn btn-sm btn-outline-teal fw-600" onclick="exportFifoReportsCsv()" title="Xuất danh sách hàng đợi FIFO đang hiển thị ra file Excel (.xls)">
                <i class="fa-solid fa-file-excel me-1"></i>Xuất Excel
              </button>
              <?php if ($pendingAffectedFifo > $pendingFifoCount): ?>
                <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle px-3 py-1-5 rounded-pill fw-700" title="Tổng số người bị ảnh hưởng trên các sự cố đang chờ xử lý (đã tránh trùng hàng đợi)">
                  <i class="fa-solid fa-users me-1"></i><?= $pendingAffectedFifo ?> người đang ảnh hưởng
                </span>
              <?php endif; ?>
              <span class="badge bg-danger-subtle text-danger border border-danger-subtle px-3 py-1-5 rounded-pill fw-700">
                <i class="fa-solid fa-clock me-1"></i><?= $pendingFifoCount ?> sự cố chờ xử lý
              </span>
            </div>
          </div>

          <!-- Bộ lọc hàng đợi FIFO theo ngày, trạng thái & chế độ sắp xếp -->
          <div class="fifo-calendar-filter mb-4 p-3 rounded-3" style="background: var(--bg-card); border: 1px solid var(--border-color);">
            <div class="row g-2 align-items-end">
              <div class="col-md-2">
                <label class="form-label small fw-700 mb-1 text-muted"><i class="fa-regular fa-calendar me-1 text-teal"></i>Ngày gửi:</label>
                <input type="date" id="fifoDateFilter" class="form-control form-control-sm" onchange="filterFifoTable()" />
              </div>
              <div class="col-md-2">
                <label class="form-label small fw-700 mb-1 text-muted"><i class="fa-solid fa-filter me-1 text-primary"></i>Trạng thái:</label>
                <select id="fifoStatusFilter" class="form-select form-select-sm" onchange="filterFifoTable()">
                  <option value="all">-- Tất cả --</option>
                  <option value="pending">Chờ xử lý</option>
                  <option value="in_progress">Đang xử lý</option>
                  <option value="resolved">Đã hoàn thành</option>
                  <option value="rejected">Đã từ chối</option>
                </select>
              </div>
              <div class="col-md-3">
                <label class="form-label small fw-700 mb-1 text-muted"><i class="fa-solid fa-arrow-down-wide-short me-1 text-warning"></i>Sắp xếp:</label>
                <select id="fifoSortSelect" class="form-select form-select-sm" onchange="sortFifoTable()">
                  <option value="fifo">FIFO thuần (gửi trước lên đầu)</option>
                  <option value="impact">Ưu tiên ảnh hưởng (+1 &amp; mức độ)</option>
                </select>
              </div>
              <div class="col-md-3">
                <label class="form-label small fw-700 mb-1 text-muted"><i class="fa-solid fa-magnifying-glass me-1"></i>Tìm SV / dịch vụ:</label>
                <input type="text" id="fifoSearchInput" class="form-control form-control-sm" placeholder="Tên SV, MSSV, phòng học..." oninput="filterFifoTable()" />
              </div>
              <div class="col-md-2">
                <button type="button" class="btn btn-sm btn-outline-secondary w-100" onclick="resetFifoFilters()">
                  <i class="fa-solid fa-rotate-left me-1"></i>Đặt lại
                </button>
              </div>
            </div>
          </div>

          <!-- Bảng danh sách hàng đợi sự cố FIFO -->
          <div class="admin-table fifo-table-container">
            <div class="table-responsive">
              <table class="table table-hover align-middle mb-0" id="fifoTable">
                <thead>
                  <tr>
                    <th class="text-center" style="width: 66px;">FIFO</th>
                    <th style="min-width: 145px;">SV &amp; NGƯỜI BÁO</th>
                    <th style="min-width: 112px;">GỬI LÚC</th>
                    <th style="min-width: 128px;">VỊ TRÍ &amp; DV</th>
                    <th style="min-width: 210px;">TIÊU ĐỀ &amp; CHI TIẾT SỰ CỐ</th>
                    <th style="width: 88px;">MỨC ĐỘ</th>
                    <th style="width: 108px;">TRẠNG THÁI</th>
                    <th class="text-end" style="width: 112px;">THAO TÁC</th>
                  </tr>
                </thead>
                <tbody>
                  <?php if (empty($fifoIncidents)): ?>
                    <tr>
                      <td colspan="8" class="text-center text-muted py-5">
                        <i class="fa-solid fa-circle-check text-success fs-2 mb-2 d-block"></i>
                        Không có sự cố nào trong hàng đợi. Tất cả dịch vụ đang vận hành ổn định!
                      </td>
                    </tr>
                  <?php else: 
                    $fifoRank = 1;
                    $now = time();
                    foreach ($fifoIncidents as $rep): 
                      $isUnresolved = ($rep['status'] !== 'resolved' && $rep['status'] !== 'rejected');
                      $rankDisplay = $isUnresolved ? ('#' . $fifoRank++) : '-';
                      $isTopPriority = ($rankDisplay === '#1');
                      $createdTs = strtotime($rep['created_at']);
                      $diffMins = max(0, (int) round(($now - $createdTs) / 60));
                      $waitText = $diffMins < 60 ? "{$diffMins} phút trước" : (int) floor($diffMins / 60) . 'h ' . ($diffMins % 60) . 'm trước';
                      $dateStr = date('Y-m-d', $createdTs);
                      $sevWeight = match ($rep['severity'] ?? 'medium') {
                          'critical' => 4,
                          'high'     => 3,
                          'medium'   => 2,
                          default    => 1,
                      };
                      $affectedSort = (int) ($rep['affected_count'] ?? 1);
                  ?>
                    <tr class="fifo-row <?= $isTopPriority ? 'table-warning' : '' ?>"
                        data-report-id="<?= (int)$rep['id'] ?>"
                        data-status="<?= htmlspecialchars($rep['status']) ?>"
                        data-date="<?= $dateStr ?>"
                        data-unresolved="<?= $isUnresolved ? '1' : '0' ?>"
                        data-affected="<?= $affectedSort ?>"
                        data-severity-weight="<?= $sevWeight ?>"
                        data-created-ts="<?= (int) $createdTs ?>"
                        data-search="<?= htmlspecialchars(strtolower(($rep['student_code'] ?? '') . ' ' . $rep['reporter_name'] . ' ' . $rep['service_name'] . ' ' . $rep['title'] . ' ' . ($rep['location'] ?? ''))) ?>">
                      <!-- Cột 1: Ưu tiên FIFO -->
                      <td class="text-center">
                        <?php if ($isTopPriority): ?>
                          <span class="badge-fifo-rank badge-fifo-rank-top pulse-danger" title="Ưu tiên xử lý cao nhất trong hàng đợi FIFO">
                            #1
                          </span>
                        <?php elseif ($isUnresolved): ?>
                          <span class="badge-fifo-rank" title="Thứ tự xử lý trong hàng đợi">
                            <?= $rankDisplay ?>
                          </span>
                        <?php else: ?>
                          <span class="badge bg-secondary-subtle text-secondary border px-2 py-1" style="font-size:0.75rem">
                            Xong
                          </span>
                        <?php endif; ?>
                      </td>

                      <!-- Cột 2: Mã SV & Người Báo -->
                      <td>
                        <div class="fw-700 text-dark"><?= htmlspecialchars($rep['reporter_name']) ?></div>
                        <div class="small text-muted font-monospace">
                          <i class="fa-solid fa-id-card me-1 text-teal"></i><?= htmlspecialchars($rep['student_code'] ?: 'Không có') ?>
                        </div>
                        <div class="small text-muted text-truncate" style="max-width: 170px;">
                          <?= htmlspecialchars($rep['reporter_email']) ?>
                        </div>
                      </td>

                      <!-- Cột 3: Thời Gian Gửi -->
                      <td>
                        <div class="fw-600 font-monospace small text-dark">
                          <?= date('H:i:s', $createdTs) ?>
                        </div>
                        <div class="small text-muted"><?= date('d/m/Y', $createdTs) ?></div>
                        <div class="small fw-600 text-primary mt-0-5" style="font-size: 0.72rem;">
                          <i class="fa-regular fa-clock me-1"></i><?= $waitText ?>
                        </div>
                      </td>

                      <!-- Cột 4: Vị Trí & Dịch Vụ -->
                      <td>
                        <div class="badge bg-teal-soft text-teal-primary border border-teal-subtle px-2 py-1 mb-1 small text-wrap text-start">
                          <i class="fa-solid fa-location-dot me-1"></i><?= htmlspecialchars($rep['location'] ?: 'Khuôn viên trường') ?>
                        </div>
                        <div class="small fw-600 text-dark">
                          <i class="fa-solid <?= htmlspecialchars($rep['service_icon']) ?> me-1 text-teal"></i><?= htmlspecialchars($rep['service_name']) ?>
                        </div>
                      </td>

                      <!-- Cột 5: Tiêu Đề & Chi Tiết -->
                      <td>
                        <?php
                          $repAffectedCnt = (int) ($rep['affected_count'] ?? 1);
                          $repSupCnt = (int) ($rep['supporter_count'] ?? 0);
                        ?>
                        <div class="d-flex align-items-center flex-wrap gap-1 mb-1">
                          <span class="fw-700 text-dark"><?= htmlspecialchars($rep['title']) ?></span>
                          <?php if ($repAffectedCnt >= 2): ?>
                            <button type="button"
                                    class="btn badge border px-2 py-1 <?= $repAffectedCnt >= 5 ? 'bg-danger-subtle text-danger border-danger-subtle' : 'bg-warning-subtle text-warning-emphasis border-warning-subtle' ?>"
                                    style="font-size: 0.72rem;"
                                    onclick="openViewFifoModal(<?= (int)$rep['id'] ?>)"
                                    title="Bấm xem danh sách <?= $repSupCnt ?> người cùng gặp lỗi này">
                              <i class="fa-solid fa-users me-1"></i><?= $repAffectedCnt ?> người ảnh hưởng (+<?= $repSupCnt ?>)
                            </button>
                          <?php endif; ?>
                        </div>
                        <div class="small text-secondary mb-1" style="max-width: 320px; line-height: 1.4;">
                          <?= nl2br(htmlspecialchars($rep['description'])) ?>
                        </div>
                        <?php
                          $repShots = decodeIncidentScreenshotsFromStorage($rep['screenshot_data'] ?? null);
                          $repShotCount = count($repShots);
                        ?>
                        <?php if ($repShotCount > 0): ?>
                          <div class="mt-1 mb-1">
                            <button type="button" class="btn btn-sm btn-outline-info py-0 px-2" style="font-size: 0.74rem;" onclick="openViewFifoModal(<?= (int)$rep['id'] ?>)">
                              <i class="fa-regular <?= $repShotCount > 1 ? 'fa-images' : 'fa-image' ?> me-1"></i><?= $repShotCount > 1 ? "Có {$repShotCount} ảnh chụp màn hình" : 'Có ảnh chụp màn hình' ?>
                            </button>
                          </div>
                        <?php endif; ?>
                        <?php if (!empty($rep['admin_note'])): ?>
                          <div class="p-1-5 px-2 rounded small border text-teal mt-1" style="background: var(--green-box-bg); border-color: var(--green-mint-border) !important; font-size:0.75rem">
                            <strong><i class="fa-solid fa-comment-dots me-1"></i>Ghi chú CNTT:</strong> <?= htmlspecialchars($rep['admin_note']) ?>
                          </div>
                        <?php endif; ?>
                      </td>

                      <!-- Cột 6: Mức Độ -->
                      <td>
                        <?php if ($rep['severity'] === 'critical'): ?>
                          <span class="badge bg-danger-subtle text-danger border border-danger-subtle px-2 py-1 fw-700">Nghiêm trọng</span>
                        <?php elseif ($rep['severity'] === 'high'): ?>
                          <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle px-2 py-1 fw-700">Cao</span>
                        <?php elseif ($rep['severity'] === 'medium'): ?>
                          <span class="badge bg-primary-subtle text-primary-emphasis border border-primary-subtle px-2 py-1 fw-600">Trung bình</span>
                        <?php else: ?>
                          <span class="badge bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle px-2 py-1 fw-600">Thấp</span>
                        <?php endif; ?>
                      </td>

                      <!-- Cột 7: Trạng Thái -->
                      <td>
                        <?php if ($rep['status'] === 'pending'): ?>
                          <span class="badge bg-warning text-dark px-2 py-1 fw-700"><i class="fa-solid fa-hourglass-half me-1"></i>Chờ xử lý</span>
                        <?php elseif (in_array($rep['status'], ['in_progress', 'triaged', 'confirmed'], true)): ?>
                          <span class="badge bg-info text-dark px-2 py-1 fw-700"><i class="fa-solid fa-screwdriver-wrench me-1"></i>Đang xử lý</span>
                        <?php elseif ($rep['status'] === 'resolved'): ?>
                          <span class="badge bg-success text-white px-2 py-1 fw-700"><i class="fa-solid fa-circle-check me-1"></i>Đã xong</span>
                        <?php else: ?>
                          <span class="badge bg-secondary text-white px-2 py-1"><i class="fa-solid fa-ban me-1"></i>Từ chối</span>
                        <?php endif; ?>
                      </td>

                      <!-- Cột 8: Thao Tác (gọn nút Xử lý + menu bánh răng ⚙ chống tràn ngang) -->
                      <td class="text-end text-nowrap">
                        <div class="d-inline-flex align-items-center gap-1">
                          <button type="button" class="btn btn-sm btn-outline-teal px-2 py-1" style="font-size: 0.78rem;"
                                  onclick="openUpdateFifoModal(<?= $rep['id'] ?>, '<?= htmlspecialchars($rep['title'], ENT_QUOTES) ?>', '<?= htmlspecialchars($rep['status'], ENT_QUOTES) ?>', '<?= htmlspecialchars($rep['admin_note'] ?? '', ENT_QUOTES) ?>')">
                            <i class="fa-solid fa-pen-to-square me-1"></i>Xử lý
                          </button>
                          <div class="dropdown d-inline-block">
                            <button type="button"
                                    class="btn btn-sm btn-outline-secondary admin-gear-btn"
                                    data-bs-toggle="dropdown"
                                    data-bs-popper-config='{"strategy":"fixed"}'
                                    aria-expanded="false"
                                    title="Thao tác thêm"
                                    aria-label="Thao tác thêm cho báo cáo #<?= (int)$rep['id'] ?>">
                              <i class="fa-solid fa-gear"></i>
                            </button>
                            <ul class="dropdown-menu dropdown-menu-end shadow-sm admin-gear-menu">
                              <li>
                                <button type="button" class="dropdown-item d-flex align-items-center gap-2"
                                        onclick="openViewFifoModal(<?= (int)$rep['id'] ?>)">
                                  <i class="fa-regular fa-eye text-primary fa-fw"></i>
                                  <span>Xem chi tiết</span>
                                </button>
                              </li>
                              <li>
                                <button type="button" class="dropdown-item d-flex align-items-center gap-2"
                                        onclick="openQuickReplyFifoModal(<?= (int)$rep['id'] ?>)">
                                  <i class="fa-solid fa-reply text-success fa-fw"></i>
                                  <span>Phản hồi nhanh</span>
                                </button>
                              </li>
                              <?php if ($isUnresolved): ?>
                                <li>
                                  <button type="button" class="dropdown-item d-flex align-items-center gap-2 text-danger"
                                          onclick="promoteFifoToIncident('<?= htmlspecialchars($rep['title'], ENT_QUOTES) ?>', '<?= htmlspecialchars($rep['severity'], ENT_QUOTES) ?>', <?= (int)($rep['service_id'] ?? 0) ?>, '<?= htmlspecialchars($rep['description'], ENT_QUOTES) ?>', '<?= htmlspecialchars($rep['reporter_name'], ENT_QUOTES) ?>', '<?= htmlspecialchars($rep['location'] ?? '', ENT_QUOTES) ?>')">
                                    <i class="fa-solid fa-fire text-danger fa-fw"></i>
                                    <span>Tạo Sự Cố chính thức</span>
                                  </button>
                                </li>
                              <?php endif; ?>
                              <?php if ($adminRole === 'admin'): ?>
                                <li><hr class="dropdown-divider my-1"></li>
                                <li>
                                  <form method="POST" action="index.php" class="m-0" onsubmit="return confirm('Xóa báo cáo sự cố FIFO #<?= $rep['id'] ?> này?');">
                                    <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
                                    <input type="hidden" name="action" value="delete_fifo_incident" />
                                    <input type="hidden" name="report_id" value="<?= $rep['id'] ?>" />
                                    <button type="submit" class="dropdown-item d-flex align-items-center gap-2 text-danger">
                                      <i class="fa-regular fa-trash-can fa-fw"></i>
                                      <span>Xóa báo cáo</span>
                                    </button>
                                  </form>
                                </li>
                              <?php endif; ?>
                            </ul>
                          </div>
                        </div>
                      </td>
                    </tr>
                  <?php endforeach; endif; ?>
                </tbody>
              </table>
            </div>
          </div>
        </div>
      </div>

      <!-- ========================================================
           TAB 10: QUẢN LÝ TRỢ LÝ ẢO AI (AI ASSISTANT SETTINGS & CONSOLE)
      ======================================================== -->
      <div class="tab-pane fade" id="tab-ai-assistant">
        <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-4">
          <div>
            <h5 class="fw-800 mb-1" style="color:var(--teal-primary)">
              <i class="fa-solid fa-robot me-2 text-warning"></i>Trung Tâm Điều Khiển &amp; Cấu Hình Trợ Lý Ảo UTH STATUS
            </h5>
            <span class="text-muted small">Quản lý mô hình trí tuệ nhân tạo, thiết lập Google Gemini API, tùy chỉnh bộ xử lý nội bộ thông minh và thử nghiệm câu hỏi</span>
          </div>
          <div class="d-flex align-items-center gap-2">
            <button type="button" class="btn btn-sm btn-outline-success" onclick="window.utcAiToggle(true)">
              <i class="fa-solid fa-comments me-1"></i>Mở Chatbot Widget
            </button>
          </div>
        </div>

        <!-- Stat Cards -->
        <div class="row g-3 mb-4">
          <div class="col-md-4">
            <div class="card p-3 border-0 shadow-sm h-100" style="border-radius:14px;background:var(--card-bg, #fff)">
              <div class="d-flex align-items-center gap-3">
                <div>
                  <div class="text-muted small fw-600">Động Cơ Xử Lý Hiện Tại</div>
                  <div class="fw-800 fs-6 text-dark mt-0.5">
                    <?php if (!empty($aiSettings['gemini_api_key']) && empty($aiSettings['prefer_smart_offline'])): ?>
                      <span class="badge bg-success"><i class="fa-solid fa-cloud me-1"></i>Google Gemini AI Cloud</span>
                    <?php else: ?>
                      <span class="badge bg-info text-dark"><i class="fa-solid fa-bolt me-1"></i>Trợ lý UTH v3.0</span>
                    <?php endif; ?>
                  </div>
                  <div class="text-muted small" style="font-size:11.5px">
                    <?= !empty($aiSettings['prefer_smart_offline']) ? 'Hoạt động nội bộ theo dữ liệu thời gian thực (không cần API key ngoài)' : (!empty($aiSettings['gemini_api_key']) ? 'Tự động kết nối Google Gemini API' : 'Hoạt động nội bộ không cần Internet') ?>
                  </div>
                </div>
              </div>
            </div>
          </div>
          <div class="col-md-4">
            <div class="card p-3 border-0 shadow-sm h-100" style="border-radius:14px;background:var(--card-bg, #fff)">
              <div class="d-flex align-items-center gap-3">
                <div>
                  <div class="text-muted small fw-600">Model AI Cấu Hình</div>
                  <div class="fw-800 fs-6 text-dark mt-0.5">
                    <span class="badge bg-primary"><?= htmlspecialchars($aiSettings['gemini_model'] ?? 'gemini-1.5-flash') ?></span>
                  </div>
                  <div class="text-muted small" style="font-size:11.5px">Hỗ trợ nhận thức đa lượt &amp; format Markdown</div>
                </div>
              </div>
            </div>
          </div>
          <div class="col-md-4">
            <div class="card p-3 border-0 shadow-sm h-100" style="border-radius:14px;background:var(--card-bg, #fff)">
              <div class="d-flex align-items-center gap-3">
                <div>
                  <div class="text-muted small fw-600">Thời Gian Phản Hồi Trung Bình</div>
                  <div class="fw-800 fs-6 text-dark mt-0.5">
                    <span class="badge bg-success-subtle text-success">&lt; 40 ms</span>
                  </div>
                  <div class="text-muted small" style="font-size:11.5px">Xử lý tức thì trạng thái hệ thống &amp; dữ liệu MySQL</div>
                </div>
              </div>
            </div>
          </div>
        </div>

        <div class="row g-4">
          <!-- Cột Trái: Form Cấu Hình -->
          <div class="col-lg-6">
            <div class="card p-4 border-0 shadow-sm h-100" style="border-radius:14px;background:var(--card-bg, #fff)">
              <h6 class="fw-700 mb-3" style="color:var(--teal-primary)">
                <i class="fa-solid fa-sliders me-2"></i>Cài Đặt Cấu Hình AI Model
              </h6>
              <form method="POST" action="index.php">
                <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
                <input type="hidden" name="action" value="save_ai_settings" />

                <div class="mb-3">
                  <label class="form-label small fw-600">
                    Google Gemini API Key 
                    <span class="text-muted fw-normal">(Để trống nếu dùng Smart Engine Offline)</span>
                  </label>
                  <div class="input-group">
                    <input type="password" name="gemini_api_key" id="adminGeminiKeyInput" class="form-control font-monospace" 
                           value=""
                           autocomplete="off"
                           placeholder="<?= !empty($aiSettings['gemini_api_key']) ? '•••••••••••••••• (đã lưu; nhập để thay đổi)' : 'AIzaSy...' ?>" />
                    <button class="btn btn-outline-secondary" type="button" onclick="togglePasswordVisibility('adminGeminiKeyInput')">
                      <i class="fa-solid fa-eye" id="adminGeminiKeyInput_icon"></i>
                    </button>
                  </div>
                  <div class="form-text small" style="font-size:11.5px">
                    Lấy API Key hoàn toàn miễn phí tại <a href="https://aistudio.google.com/app/apikey" target="_blank" class="fw-600 text-decoration-none">Google AI Studio <i class="fa-solid fa-arrow-up-right-from-square"></i></a> (Hạn mức 15 requests/phút).
                  </div>
                </div>

                <div class="mb-3">
                  <label class="form-label small fw-600">Chọn Mô Hình AI (Model Architecture)</label>
                  <select name="gemini_model" class="form-select">
                    <option value="gemini-3.5-flash-lite" <?= ($aiSettings['gemini_model'] ?? 'gemini-3.5-flash-lite') === 'gemini-3.5-flash-lite' ? 'selected' : '' ?>>
                      Gemini 3.5 Flash-Lite – Khuyến nghị, siêu nhanh &amp; hạn mức cao
                    </option>
                    <option value="gemini-3.8-flash" <?= ($aiSettings['gemini_model'] ?? '') === 'gemini-3.8-flash' ? 'selected' : '' ?>>
                      Gemini 3.8 Flash – Thế hệ mới nhất, thông minh &amp; hội thoại sâu
                    </option>
                    <option value="gemini-2.5-pro" <?= ($aiSettings['gemini_model'] ?? '') === 'gemini-2.5-pro' ? 'selected' : '' ?>>
                      Gemini 2.5 Pro – Dự phòng
                    </option>
                    <option value="gemini-2.5-flash" <?= ($aiSettings['gemini_model'] ?? '') === 'gemini-2.5-flash' ? 'selected' : '' ?>>
                      Gemini 2.5 Flash – Dự phòng
                    </option>
                  </select>
                </div>

                <div class="form-check form-switch mb-3">
                  <input class="form-check-input" type="checkbox" role="switch" id="prefOfflineSwitch" name="prefer_smart_offline" value="1"
                         <?= !empty($aiSettings['prefer_smart_offline']) ? 'checked' : '' ?> />
                  <label class="form-check-label small fw-600" for="prefOfflineSwitch">
                    Ưu tiên chạy Trợ lý UTH nội bộ (không phụ thuộc khóa API bên ngoài)
                  </label>
                  <div class="text-muted small" style="font-size:11.5px">
                    Khi bật, hệ thống xử lý nội bộ tức thì mà không cần gọi API ra ngoài internet.
                  </div>
                </div>

                <div class="form-check form-switch mb-4">
                  <input class="form-check-input" type="checkbox" role="switch" id="soundSwitch" name="sound_enabled" value="1"
                         <?= !empty($aiSettings['sound_enabled']) ? 'checked' : '' ?> />
                  <label class="form-check-label small fw-600" for="soundSwitch">
                    Bật âm thanh chuông thông báo (Web Audio Chime khi bot phản hồi)
                  </label>
                  <div class="text-muted small" style="font-size:11.5px">
                    Phát tiếng chuông du dương êm tai mỗi khi hoàn tất tạo câu trả lời.
                  </div>
                </div>

                <button type="submit" class="btn btn-primary w-100" style="background-color:var(--teal-primary);border-color:var(--teal-primary)">
                  <i class="fa-solid fa-floppy-disk me-1"></i>Lưu Cấu Hình Trợ Lý AI
                </button>
              </form>
            </div>
          </div>

          <!-- Cột Phải: Bảng Tri Thức & Live Test Console -->
          <div class="col-lg-6">
            <div class="card p-4 border-0 shadow-sm h-100" style="border-radius:14px;background:var(--card-bg, #fff)">
              <h6 class="fw-700 mb-3" style="color:var(--teal-primary)">
                <i class="fa-solid fa-terminal me-2"></i>Thử Nghiệm Trợ Lý AI Trực Tiếp
              </h6>
              <div class="mb-3">
                <label class="form-label small fw-600">Chọn câu hỏi mẫu hoặc nhập prompt:</label>
                <div class="d-flex flex-wrap gap-1 mb-2">
                  <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" style="font-size:11px" onclick="setAdminAiTest('Hướng dẫn sử dụng LMS Moodle?')">📚 LMS Moodle</button>
                  <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" style="font-size:11px" onclick="setAdminAiTest('Cách kết nối wifi eduroam?')">📶 Wi-Fi Eduroam</button>
                  <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" style="font-size:11px" onclick="setAdminAiTest('Cổng đăng ký tín chỉ có bị lỗi không?')">🎓 ĐK Tín chỉ</button>
                  <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" style="font-size:11px" onclick="setAdminAiTest('Hôm nay có dịch vụ nào gặp sự cố không?')">Sự cố</button>
                  <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" style="font-size:11px" onclick="setAdminAiTest('Độ khả dụng SLA và Uptime 90 ngày của trường?')">Độ ổn định 90 ngày</button>
                  <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" style="font-size:11px" onclick="setAdminAiTest('Số điện thoại hotline hỗ trợ kỹ thuật UTH?')">📞 Hotline IT</button>
                </div>
                <div class="input-group">
                  <input type="text" id="adminAiTestInput" class="form-control" placeholder="Nhập câu hỏi để kiểm tra..." value="Hôm nay có dịch vụ nào gặp sự cố không?" />
                  <button class="btn btn-success" type="button" id="adminAiTestBtn" onclick="runAdminAiTest()">
                    <i class="fa-solid fa-paper-plane me-1"></i>Kiểm Tra
                  </button>
                </div>
              </div>

              <!-- Vùng hiển thị kết quả test -->
              <div class="p-3 rounded border bg-light small font-monospace" id="adminAiTestResult" style="min-height:160px;max-height:260px;overflow-y:auto;white-space:pre-wrap;font-size:12px;line-height:1.5">
Nhấn "Kiểm Tra" để xem kết quả phản hồi của Trợ lý AI và đo thời gian xử lý thực tế...
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- ========================================================
           TAB 9: KÊNH TỰ ĐỘNG NHẬN THÔNG BÁO TỪ PHÒNG BAN IT
      ======================================================== -->
      <div class="tab-pane fade" id="tab-it-channel">
        <div class="utc-card p-4 mb-4">
          <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
            <div>
              <h5 class="fw-800 mb-0" style="color:var(--teal-primary)">
                <i class="fa-solid fa-tower-broadcast me-2"></i>Kênh Tiếp Nhận Thông Báo Từ Phòng Ban IT
              </h5>
              <p class="text-muted small mb-0">
                Các thông báo gửi từ Phòng ban IT sẽ được <strong>tự động công bố ngay</strong> lên UTH STATUS và Cổng Sinh viên (không cần chờ Admin duyệt). Admin vẫn có thể theo dõi lịch sử, khôi phục nhanh hoặc quản lý toàn bộ bản tin tại đây.
              </p>
            </div>
            <div class="d-flex flex-wrap gap-2">
              <a href="../it_notify.php" target="_blank" rel="noopener"
                 class="btn btn-sm btn-outline-teal fw-600">
                <i class="fa-solid fa-arrow-up-right-from-square me-1"></i>Mở Cổng Phòng IT
              </a>
              <button type="button" class="btn btn-sm btn-primary fw-600" data-bs-toggle="modal" data-bs-target="#modalItChannelIngest"
                      style="background-color:var(--teal-primary);border-color:var(--teal-primary)">
                <i class="fa-solid fa-paper-plane me-1"></i>Nhận / Gửi Tin CNTT Mới
              </button>
            </div>
          </div>

          <div class="p-3 rounded-3 border bg-body-tertiary mb-3 d-none" id="itWebhookConfigBox" aria-hidden="true">
            <div class="row g-3 align-items-center">
              <div class="col-lg-7">
                <div class="small fw-700 mb-1"><i class="fa-solid fa-plug-circle-check text-success me-1"></i>Endpoint Webhook Inbound (HTTP POST JSON)</div>
                <div class="input-group input-group-sm mb-2">
                  <input type="text" id="itChannelEndpointInput" class="form-control font-monospace" value="<?= htmlspecialchars($itChannelEndpointUrl) ?>" readonly aria-label="URL Endpoint Webhook Kênh CNTT" />
                  <button class="btn btn-outline-secondary" type="button" onclick="navigator.clipboard?.writeText(document.getElementById('itChannelEndpointInput').value); this.textContent='Đã chép!';">Sao chép URL</button>
                </div>
                <div class="small fw-700 mb-1">Header xác thực: <code>X-IT-Channel-Key</code></div>
                <div class="input-group input-group-sm">
                  <input type="password" id="itChannelKeyInput" class="form-control font-monospace" value="<?= htmlspecialchars((string) ($itChannelConfig['webhook_key'] ?? '')) ?>" readonly aria-label="Mã xác thực X-IT-Channel-Key" />
                  <button class="btn btn-outline-secondary" type="button" onclick="togglePasswordVisibility('itChannelKeyInput')" aria-label="Hiện hoặc ẩn Key"><i id="itChannelKeyInput_icon" class="fa-regular fa-eye"></i></button>
                  <button class="btn btn-outline-secondary" type="button" onclick="navigator.clipboard?.writeText(document.getElementById('itChannelKeyInput').value); this.textContent='Đã chép!';">Sao chép Key</button>
                </div>
              </div>
              <div class="col-lg-5">
                <form method="POST" action="index.php" class="d-flex flex-column gap-2">
                  <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
                  <input type="hidden" name="action" value="it_channel_save_config" />
                  <div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox" id="chkItEnabled" name="enabled" value="1" <?= !empty($itChannelConfig['enabled']) ? 'checked' : '' ?> />
                    <label class="form-check-label small fw-600" for="chkItEnabled">Bật tự động nhận tin qua Kênh Phòng IT</label>
                  </div>
                  <div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox" id="chkItAutoPub" name="auto_publish_trusted" value="1" <?= !empty($itChannelConfig['auto_publish_trusted']) ? 'checked' : '' ?> />
                    <label class="form-check-label small fw-600" for="chkItAutoPub">Tự động đăng bản tin lên Sinh viên (nếu tắt: vào hộp chờ Admin xử lý)</label>
                  </div>
                  <div class="d-flex gap-2 flex-wrap mt-1">
                    <button type="submit" class="btn btn-sm btn-outline-teal fw-600">Lưu cấu hình</button>
                    <button type="submit" name="regenerate_key" value="1" class="btn btn-sm btn-outline-warning fw-600" onclick="return confirm('Tạo khóa mới sẽ vô hiệu khóa cũ. Tiếp tục?');">Đổi Key</button>
                  </div>
                </form>
              </div>
            </div>
          </div>

          <div class="table-responsive admin-table border">
            <table class="table align-middle mb-0 small">
              <thead>
                <tr>
                  <th>ID &amp; Thời Gian</th>
                  <th>Phòng Ban IT &amp; Loại Tin</th>
                  <th>Tiêu Đề &amp; Nội Dung</th>
                  <th>Trạng Thái Xử Lý</th>
                  <th class="text-end">Điều Phối Từ Admin</th>
                </tr>
              </thead>
              <tbody>
                <?php if (empty($itChannelItems)): ?>
                  <tr><td colspan="5" class="text-center py-4 text-muted">Chưa có thông báo nào gửi từ Phòng ban IT nhà trường.</td></tr>
                <?php else: foreach ($itChannelItems as $it):
                  $itMeta = mapItAnnouncementMeta($it);
                  $itCat  = (string) ($it['category'] ?? 'notice');
                  $itAct  = (string) ($it['action_taken'] ?? '');
                  $itPayloadJson = htmlspecialchars(json_encode([
                      'id'           => (int) $it['id'],
                      'title'        => (string) ($it['title'] ?? ''),
                      'content'      => (string) ($it['content'] ?? ''),
                      'service_id'   => !empty($it['service_id']) ? (int) $it['service_id'] : '',
                      'priority'     => (string) ($it['priority'] ?? 'normal'),
                      'scheduled_at' => !empty($it['scheduled_at']) ? date('Y-m-d\TH:i', strtotime((string) $it['scheduled_at'])) : '',
                      'expected_end' => !empty($it['expected_end']) ? date('Y-m-d\TH:i', strtotime((string) $it['expected_end'])) : '',
                  ], JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8');
                ?>
                  <tr>
                    <td style="white-space:nowrap">
                      <span class="fw-700 text-teal">#<?= (int) $it['id'] ?></span>
                      <div class="text-muted" style="font-size:0.75rem"><?= date('H:i d/m/Y', strtotime((string) $it['created_at'])) ?></div>
                    </td>
                    <td>
                      <div class="fw-700"><?= htmlspecialchars((string) $it['source_name']) ?></div>
                      <div class="d-flex flex-wrap gap-1 mt-1">
                        <span class="badge <?= $itMeta['category_badge'] ?>"><?= htmlspecialchars($itMeta['category_label']) ?></span>
                        <span class="badge <?= $itMeta['priority_badge'] ?>"><?= htmlspecialchars($itMeta['priority_label']) ?></span>
                      </div>
                      <div class="text-muted mt-1" style="font-size:0.75rem"><?= htmlspecialchars((string) ($it['service_name'] ?? 'Hệ thống chung')) ?></div>
                    </td>
                    <td style="max-width:320px">
                      <div class="fw-700 mb-1"><?= htmlspecialchars((string) $it['title']) ?></div>
                      <div class="text-muted" style="font-size:0.82rem"><?= nl2br(htmlspecialchars((string) $it['content'])) ?></div>
                      <?php if (!empty($it['scheduled_at']) && !empty($it['expected_end'])): ?>
                        <div class="text-warning-emphasis mt-1" style="font-size:0.75rem">
                          <i class="fa-regular fa-clock me-1"></i>Khung IT báo: <?= date('H:i d/m', strtotime((string) $it['scheduled_at'])) ?> – <?= date('H:i d/m', strtotime((string) $it['expected_end'])) ?>
                        </div>
                      <?php endif; ?>
                      <?php if (!empty($it['it_progress_status']) || !empty($it['it_progress_note'])): ?>
                        <div class="mt-1 p-1 px-2 rounded border bg-info-subtle text-info-emphasis" style="font-size:0.75rem">
                          <strong><i class="fa-solid fa-arrows-rotate me-1"></i>IT cập nhật:</strong>
                          <?= htmlspecialchars(mapItProgressStatusLabel((string) ($it['it_progress_status'] ?? ''))) ?>
                          <?php if (!empty($it['it_progress_note'])): ?>
                            — <?= htmlspecialchars((string) $it['it_progress_note']) ?>
                          <?php endif; ?>
                        </div>
                      <?php endif; ?>
                    </td>
                    <td>
                      <span class="badge <?= $itMeta['status_badge'] ?>"><?= htmlspecialchars($itMeta['status_label']) ?></span>
                      <?php if (!empty($it['linked_incident_id'])): ?>
                        <div class="mt-1">
                          <span class="badge bg-danger-subtle text-danger border">
                            Sự cố #<?= (int) $it['linked_incident_id'] ?>
                            <?php if (!empty($it['linked_incident_status'])): ?>
                              · <?= htmlspecialchars(mapItProgressStatusLabel((string) $it['linked_incident_status'])) ?>
                            <?php endif; ?>
                          </span>
                        </div>
                      <?php endif; ?>
                      <?php if (!empty($it['linked_maintenance_id'])): ?>
                        <div class="mt-1">
                          <span class="badge bg-warning-subtle text-warning-emphasis border">
                            Bảo trì #<?= (int) $it['linked_maintenance_id'] ?>
                            <?php if (!empty($it['linked_maintenance_status'])): ?>
                              · <?= htmlspecialchars(mapItProgressStatusLabel((string) $it['linked_maintenance_status'])) ?>
                            <?php endif; ?>
                          </span>
                        </div>
                      <?php endif; ?>
                    </td>
                    <td class="text-end" style="white-space:nowrap">
                      <div class="d-inline-flex flex-wrap justify-content-end gap-1">
                        <?php if ($itCat === 'recovery' && $itAct !== 'restored_operational'): ?>
                          <form method="POST" action="index.php" class="d-inline" onsubmit="return confirm('Xác nhận khôi phục các sự cố/bảo trì và đưa dịch vụ về Hoạt động bình thường?');">
                            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
                            <input type="hidden" name="action" value="it_channel_restore_normal" />
                            <input type="hidden" name="announcement_id" value="<?= (int) $it['id'] ?>" />
                            <button type="submit" class="btn btn-xs btn-success fw-700" title="Đóng sự cố, hoàn tất bảo trì & đưa dịch vụ về Hoạt động tốt">
                              <i class="fa-solid fa-circle-check me-1"></i>Khôi phục bình thường
                            </button>
                          </form>
                        <?php elseif ($itCat === 'maintenance' && empty($it['linked_maintenance_id'])): ?>
                          <button type="button" class="btn btn-xs btn-warning text-dark fw-700"
                                  data-it-item="<?= $itPayloadJson ?>"
                                  onclick="openItScheduleMaintModal(this)">
                            <i class="fa-solid fa-screwdriver-wrench me-1"></i>Lên lịch Bảo trì
                          </button>
                        <?php elseif ($itAct === '' || ($itCat !== 'recovery' && empty($it['linked_incident_id']) && empty($it['linked_maintenance_id']))): ?>
                          <button type="button" class="btn btn-xs btn-danger fw-700"
                                  data-it-item="<?= $itPayloadJson ?>"
                                  onclick="openItPublishIncidentModal(this)">
                            <i class="fa-solid fa-triangle-exclamation me-1"></i>Công bố Sự cố
                          </button>
                          <button type="button" class="btn btn-xs btn-outline-warning text-dark fw-600"
                                  data-it-item="<?= $itPayloadJson ?>"
                                  onclick="openItScheduleMaintModal(this)">
                            <i class="fa-solid fa-calendar-plus me-1"></i>Lên Bảo trì
                          </button>
                        <?php endif; ?>

                        <?php if (($it['status'] ?? '') !== 'archived'): ?>
                          <form method="POST" action="index.php" class="d-inline">
                            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
                            <input type="hidden" name="action" value="it_channel_update_status" />
                            <input type="hidden" name="announcement_id" value="<?= (int) $it['id'] ?>" />
                            <input type="hidden" name="status" value="archived" />
                            <button type="submit" class="btn btn-xs btn-outline-secondary" title="Lưu trữ"><i class="fa-solid fa-box-archive"></i></button>
                          </form>
                        <?php endif; ?>
                        <form method="POST" action="index.php" class="d-inline" onsubmit="return confirm('Xóa vĩnh viễn thông báo #<?= (int) $it['id'] ?>?');">
                          <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
                          <input type="hidden" name="action" value="it_channel_update_status" />
                          <input type="hidden" name="announcement_id" value="<?= (int) $it['id'] ?>" />
                          <input type="hidden" name="status" value="delete" />
                          <button type="submit" class="btn btn-xs btn-outline-danger" title="Xóa thông báo"><i class="fa-regular fa-trash-can"></i></button>
                        </form>
                      </div>
                    </td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>

        <!-- Modal: Công bố Sự cố từ thông báo Phòng IT -->
        <div class="modal fade" id="modalItPublishIncident" tabindex="-1" aria-hidden="true">
          <div class="modal-dialog modal-lg modal-dialog-centered">
            <div class="modal-content utc-modal">
              <form method="POST" action="index.php">
                <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
                <input type="hidden" name="action" value="it_channel_publish_incident" />
                <input type="hidden" name="announcement_id" id="itPubIncAid" value="0" />
                <div class="modal-header">
                  <h5 class="modal-title fw-700 text-danger">
                    <i class="fa-solid fa-triangle-exclamation me-2"></i>Công Bố Sự Cố Từ Thông Báo Phòng Ban IT
                  </h5>
                  <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                  <div class="row g-3 mb-3">
                    <div class="col-md-5">
                      <label class="form-label small fw-600">Dịch vụ bị ảnh hưởng <span class="text-danger">*</span></label>
                      <select name="service_id" id="itPubIncService" class="form-select" required>
                        <option value="">-- Chọn dịch vụ --</option>
                        <?php foreach ($services as $s): ?>
                          <option value="<?= (int) $s['id'] ?>"><?= htmlspecialchars($s['name']) ?></option>
                        <?php endforeach; ?>
                      </select>
                    </div>
                    <div class="col-md-4">
                      <label class="form-label small fw-600">Mức độ nghiêm trọng</label>
                      <select name="severity" id="itPubIncSeverity" class="form-select">
                        <option value="minor">Nhẹ (Minor – Hiệu năng giảm)</option>
                        <option value="major" selected>Đáng kể (Major – Gián đoạn)</option>
                        <option value="critical">Nghiêm trọng (Critical – Sập)</option>
                      </select>
                    </div>
                    <div class="col-md-3">
                      <label class="form-label small fw-600">Trạng thái ban đầu</label>
                      <select name="incident_status" class="form-select">
                        <option value="investigating" selected>Đang điều tra</option>
                        <option value="identified">Đã xác định lỗi</option>
                        <option value="monitoring">Đang theo dõi</option>
                      </select>
                    </div>
                  </div>
                  <div class="mb-3">
                    <label class="form-label small fw-600">Tiêu đề sự cố công bố <span class="text-danger">*</span></label>
                    <input type="text" name="title" id="itPubIncTitle" class="form-control" required />
                  </div>
                  <div class="mb-3">
                    <label class="form-label small fw-600">Thông báo hiển thị tới Sinh viên <span class="text-danger">*</span></label>
                    <textarea name="message" id="itPubIncMessage" class="form-control" rows="3" required></textarea>
                  </div>
                  <div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox" id="chkItPubFeed" name="also_publish_feed" value="1" checked />
                    <label class="form-check-label small fw-600" for="chkItPubFeed">Đồng thời hiển thị bản tin ở mục Thông báo Bộ phận CNTT</label>
                  </div>
                </div>
                <div class="modal-footer border-0">
                  <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Đóng</button>
                  <button type="submit" class="btn btn-danger fw-700">
                    <i class="fa-solid fa-bullhorn me-1"></i>Xác Nhận Công Bố Sự Cố
                  </button>
                </div>
              </form>
            </div>
          </div>
        </div>

        <!-- Modal: Lên lịch Bảo trì từ thông báo Phòng IT -->
        <div class="modal fade" id="modalItScheduleMaint" tabindex="-1" aria-hidden="true">
          <div class="modal-dialog modal-lg modal-dialog-centered">
            <div class="modal-content utc-modal">
              <form method="POST" action="index.php">
                <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
                <input type="hidden" name="action" value="it_channel_schedule_maintenance" />
                <input type="hidden" name="announcement_id" id="itSchedMaintAid" value="0" />
                <div class="modal-header">
                  <h5 class="modal-title fw-700" style="color:#b45309">
                    <i class="fa-solid fa-screwdriver-wrench me-2"></i>Lên Lịch Bảo Trì Từ Thông Báo Phòng Ban IT
                  </h5>
                  <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                  <div class="row g-3 mb-3">
                    <div class="col-md-6">
                      <label class="form-label small fw-600">Dịch vụ bảo trì</label>
                      <select name="service_id" id="itSchedMaintService" class="form-select">
                        <option value="">-- Toàn hệ thống / Tùy chọn --</option>
                        <?php foreach ($services as $s): ?>
                          <option value="<?= (int) $s['id'] ?>"><?= htmlspecialchars($s['name']) ?></option>
                        <?php endforeach; ?>
                      </select>
                    </div>
                    <div class="col-md-6">
                      <label class="form-label small fw-600">Trạng thái lịch bảo trì</label>
                      <select name="maintenance_status" class="form-select">
                        <option value="in_progress">Đang bảo trì ngay</option>
                        <option value="scheduled">Đã lên lịch (sắp tới)</option>
                      </select>
                    </div>
                  </div>
                  <div class="row g-3 mb-3">
                    <div class="col-md-6">
                      <label class="form-label small fw-600">Thời gian bắt đầu</label>
                      <input type="datetime-local" name="scheduled_at" id="itSchedMaintStart" class="form-control" required />
                    </div>
                    <div class="col-md-6">
                      <label class="form-label small fw-600">Dự kiến hoàn thành</label>
                      <input type="datetime-local" name="expected_end" id="itSchedMaintEnd" class="form-control" required />
                    </div>
                  </div>
                  <div class="mb-3">
                    <label class="form-label small fw-600">Tiêu đề kế hoạch bảo trì <span class="text-danger">*</span></label>
                    <input type="text" name="title" id="itSchedMaintTitle" class="form-control" required />
                  </div>
                  <div class="mb-3">
                    <label class="form-label small fw-600">Mô tả nội dung bảo trì</label>
                    <textarea name="description" id="itSchedMaintDesc" class="form-control" rows="3"></textarea>
                  </div>
                  <div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox" id="chkItSchedFeed" name="also_publish_feed" value="1" checked />
                    <label class="form-check-label small fw-600" for="chkItSchedFeed">Đồng thời hiển thị bản tin ở mục Thông báo Bộ phận CNTT</label>
                  </div>
                </div>
                <div class="modal-footer border-0">
                  <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Đóng</button>
                  <button type="submit" class="btn btn-warning fw-700 text-dark">
                    <i class="fa-solid fa-calendar-check me-1"></i>Xác Nhận Lên Lịch Bảo Trì
                  </button>
                </div>
              </form>
            </div>
          </div>
        </div>

        <!-- Modal: Nhận / Giả lập gửi tin từ Phòng ban IT -->
        <div class="modal fade" id="modalItChannelIngest" tabindex="-1" aria-hidden="true">
          <div class="modal-dialog modal-lg modal-dialog-centered">
            <div class="modal-content utc-modal">
              <form method="POST" action="index.php">
                <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
                <input type="hidden" name="action" value="it_channel_test_ingest" />
                <div class="modal-header">
                  <h5 class="modal-title fw-700" style="color:var(--teal-primary)">
                    <i class="fa-solid fa-tower-broadcast me-2"></i>Tiếp Nhận Thông Báo Từ Phòng Ban IT
                  </h5>
                  <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                  <div class="row g-3 mb-3">
                    <div class="col-md-6">
                      <label class="form-label small fw-600">Đơn vị / Phòng ban IT gửi tin</label>
                      <input type="text" name="source_name" class="form-control" value="Phòng Hạ tầng &amp; Mạng CNTT UTH" required />
                      <input type="hidden" name="source_channel" value="admin_dispatch" />
                    </div>
                    <div class="col-md-6">
                      <label class="form-label small fw-600">Dịch vụ liên quan</label>
                      <select name="service_id" class="form-select">
                        <option value="">-- Toàn bộ hệ thống CNTT --</option>
                        <?php foreach ($services as $s): ?>
                          <option value="<?= (int) $s['id'] ?>"><?= htmlspecialchars($s['name']) ?></option>
                        <?php endforeach; ?>
                      </select>
                    </div>
                  </div>
                  <div class="row g-3 mb-3">
                    <div class="col-md-6">
                      <label class="form-label small fw-600">Phân loại thông báo</label>
                      <select name="category" class="form-select">
                        <option value="outage">Báo Sự cố dịch vụ (chờ Admin công bố)</option>
                        <option value="maintenance">Báo Kế hoạch bảo trì (chờ Admin lên lịch)</option>
                        <option value="recovery">Báo Hoàn thành / Khôi phục bình thường</option>
                        <option value="warning">Cảnh báo sớm</option>
                        <option value="notice">ℹ️ Thông báo chung từ CNTT</option>
                      </select>
                    </div>
                    <div class="col-md-6">
                      <label class="form-label small fw-600">Mức độ ưu tiên</label>
                      <select name="priority" class="form-select">
                        <option value="low">Thấp</option>
                        <option value="normal">Bình thường</option>
                        <option value="high" selected>Cao</option>
                        <option value="urgent">Khẩn cấp</option>
                      </select>
                    </div>
                  </div>
                  <div class="mb-3">
                    <label class="form-label small fw-600">Tiêu đề thông báo <span class="text-danger">*</span></label>
                    <input type="text" name="title" class="form-control" placeholder="VD: Máy chủ Thư viện số gặp sự cố / Đã khắc phục xong" required />
                  </div>
                  <div class="mb-3">
                    <label class="form-label small fw-600">Nội dung chi tiết <span class="text-danger">*</span></label>
                    <textarea name="content" class="form-control" rows="3" placeholder="Nội dung gửi về Admin để công bố sự cố, lên lịch bảo trì hoặc xác nhận khôi phục..." required></textarea>
                  </div>
                  <div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox" id="chkModalItAutoPub" name="auto_publish" value="1" />
                    <label class="form-check-label small fw-600" for="chkModalItAutoPub">Đăng luôn lên bảng tin Sinh viên (bỏ chọn để vào hộp chờ Admin xử lý)</label>
                  </div>
                </div>
                <div class="modal-footer border-0">
                  <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Đóng</button>
                  <button type="submit" class="btn btn-primary fw-600" style="background-color:var(--teal-primary);border-color:var(--teal-primary)">
                    <i class="fa-solid fa-paper-plane me-1"></i>Tiếp Nhận Về Trang Admin
                  </button>
                </div>
              </form>
            </div>
          </div>
        </div>
      </div>

    </div>
      </main>
    </div>
  </div>

  <!-- Admin Mobile Bottom Quick Navigation (< 992px) -->
  <nav id="adminMobileBottomNav" class="adm-mobile-bottom-nav d-lg-none" aria-label="Điều hướng nhanh Quản trị">
    <button type="button" class="adm-bottom-nav-item active" data-adm-nav="#tab-services" onclick="adminMobileNav('#tab-services', this)">
      <i class="fa-solid fa-server"></i>
      <span>Dịch vụ</span>
    </button>
    <button type="button" class="adm-bottom-nav-item" data-adm-nav="#tab-incidents" onclick="adminMobileNav('#tab-incidents', this)">
      <i class="fa-solid fa-triangle-exclamation"></i>
      <span>Sự cố</span>
    </button>
    <button type="button" class="adm-bottom-nav-item" data-adm-nav="#tab-maintenances" onclick="adminMobileNav('#tab-maintenances', this)">
      <i class="fa-solid fa-screwdriver-wrench"></i>
      <span>Bảo trì</span>
    </button>
    <button type="button" class="adm-bottom-nav-item" data-adm-nav="#tab-fifo-incidents" onclick="adminMobileNav('#tab-fifo-incidents', this)">
      <i class="fa-solid fa-list-ol"></i>
      <span>FIFO</span>
    </button>
    <button type="button" class="adm-bottom-nav-item" data-adm-nav="menu" onclick="toggleAdminSidebar()">
      <i class="fa-solid fa-bars"></i>
      <span>Menu</span>
    </button>
  </nav>

  <!-- ══════════════════════════════════════════════════════════
     MODALS
  ══════════════════════════════════════════════════════════ -->

  <!-- Modal Thêm Dịch Vụ Mới -->
  <div class="modal fade" id="modalAddService" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content utc-modal">
        <form method="POST" action="index.php">
          <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
          <input type="hidden" name="action" value="create_service" />
          <div class="modal-header">
            <h5 class="modal-title fw-700">Thêm Dịch Vụ Mới</h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
          </div>
          <div class="modal-body">
            <div class="mb-3">
              <label class="form-label small fw-600">Tên dịch vụ <span class="text-danger">*</span></label>
              <input type="text" name="name" class="form-control" required placeholder="Ví dụ: Cổng Đăng ký học phần" />
            </div>
            <div class="mb-3">
              <label class="form-label small fw-600">Nhóm dịch vụ <span class="text-danger">*</span></label>
              <select name="group_id" class="form-select" required>
                <?php foreach ($groups as $g): ?>
                  <option value="<?= $g['id'] ?>"><?= htmlspecialchars($g['name']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <input type="hidden" name="icon" value="fa-server" />
            <input type="hidden" name="sort_order" value="<?= count($services) + 1 ?>" />
            <div class="mb-3">
              <label class="form-label small fw-600">Liên kết kiểm tra tự động</label>
              <input type="url" name="check_url" class="form-control" placeholder="https://sv.uth.edu.vn" />
            </div>
            <div class="mb-3">
              <label class="form-label small fw-600">Mô tả</label>
              <textarea name="description" class="form-control" rows="2" placeholder="Mô tả chức năng dịch vụ..."></textarea>
            </div>
            <div class="mb-3">
              <label class="form-label small fw-600">Trạng thái ban đầu</label>
              <select name="status" class="form-select">
                <option value="operational">Hoạt động tốt</option>
                <option value="degraded">Hiệu năng giảm</option>
                <option value="partial_outage">Gián đoạn một phần</option>
                <option value="major_outage">Sự cố nghiêm trọng</option>
                <option value="maintenance">Đang bảo trì</option>
              </select>
            </div>
          </div>
          <div class="modal-footer border-0">
            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Hủy</button>
            <button type="submit" class="btn btn-primary" style="background-color:var(--teal-primary);border-color:var(--teal-primary)">Thêm Dịch Vụ</button>
          </div>
        </form>
      </div>
    </div>
  </div>

  <!-- Modal Thêm Nhóm Dịch Vụ Mới -->
  <div class="modal fade" id="modalAddGroup" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content utc-modal">
        <form method="POST" action="index.php">
          <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
          <input type="hidden" name="action" value="create_group" />
          <div class="modal-header">
            <h5 class="modal-title fw-700">Tạo Nhóm Dịch Vụ Mới</h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
          </div>
          <div class="modal-body">
            <div class="mb-3">
              <label class="form-label small fw-600">Tên nhóm <span class="text-danger">*</span></label>
              <input type="text" name="name" class="form-control" required placeholder="Ví dụ: Hạ tầng Mạng" />
            </div>
            <div class="mb-3">
              <label class="form-label small fw-600">Mô tả</label>
              <textarea name="description" class="form-control" rows="2"></textarea>
            </div>
            <div class="mb-3">
              <label class="form-label small fw-600">Thứ tự sắp xếp</label>
              <input type="number" name="sort_order" min="0" max="255" step="1" class="form-control" value="1" />
            </div>
          </div>
          <div class="modal-footer border-0">
            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Hủy</button>
            <button type="submit" class="btn btn-primary" style="background-color:var(--teal-primary);border-color:var(--teal-primary)">Tạo Nhóm</button>
          </div>
        </form>
      </div>
    </div>
  </div>

  <!-- Modal Khai Báo Sự Cố Mới -->
  <div class="modal fade" id="modalAddIncident" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered">
      <div class="modal-content utc-modal">
        <form method="POST" action="index.php">
          <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
          <input type="hidden" name="action" value="create_incident" />
          <div class="modal-header">
            <h5 class="modal-title fw-700 text-danger"><i class="fa-solid fa-triangle-exclamation me-2"></i>Khai Báo Sự Cố Mới</h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
          </div>
          <div class="modal-body">
            <div class="mb-3">
              <label class="form-label small fw-600">Tiêu đề sự cố <span class="text-danger">*</span></label>
              <input type="text" name="title" class="form-control" required placeholder="Ví dụ: LMS (Moodle) đang gặp sự cố quá tải" />
            </div>
            <div class="row g-2 mb-3">
              <div class="col-sm-6">
                <label class="form-label small fw-600">Mức độ nghiêm trọng</label>
                <select name="severity" class="form-select">
                  <option value="minor">Nhẹ (tự đặt thành Hiệu năng giảm)</option>
                  <option value="major">Lớn (tự đặt thành Gián đoạn một phần)</option>
                  <option value="critical" selected>Nghiêm trọng (tự đặt thành Sự cố nghiêm trọng)</option>
                </select>
              </div>
              <div class="col-sm-6">
                <label class="form-label small fw-600">Tiến trình ban đầu</label>
                <select name="status" class="form-select">
                  <option value="investigating" selected>Đang điều tra</option>
                  <option value="identified">Đã xác định</option>
                  <option value="monitoring">Đang theo dõi</option>
                </select>
              </div>
            </div>
            <div class="mb-3">
              <label class="form-label small fw-600">Dịch vụ bị ảnh hưởng (Giữ phím Ctrl để chọn nhiều) <span class="text-danger">*</span></label>
              <select name="service_ids[]" class="form-select" multiple size="4" required>
                <?php foreach ($services as $s): ?>
                  <option value="<?= $s['id'] ?>"><?= htmlspecialchars($s['name']) ?> (<?= htmlspecialchars($s['group_name'] ?? '') ?>)</option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="mb-3">
              <label class="form-label small fw-600">Thông báo gửi người dùng <span class="text-danger">*</span></label>
              <textarea name="message" class="form-control" rows="3" required placeholder="Đội ngũ kỹ thuật đang kiểm tra xử lý..."></textarea>
            </div>
            <div class="row g-2 mb-3">
              <div class="col-md-5">
                <label class="form-label small fw-600">Dự kiến khắc phục (ETA, tùy chọn)</label>
                <input type="datetime-local" name="expected_resolved_at" class="form-control" />
              </div>
              <div class="col-md-7">
                <label class="form-label small fw-600">Hướng dẫn xử lý tạm cho SV (tùy chọn)</label>
                <input type="text" name="workaround_note" maxlength="500" class="form-control" placeholder="VD: Thử chế độ ẩn danh hoặc chụp minh chứng nếu sát hạn nộp..." />
              </div>
            </div>
            <input type="hidden" name="notify_subscribers_present" value="1" />
            <div class="form-check">
              <input class="form-check-input" type="checkbox" name="notify_subscribers" value="1" id="chkNotifyAddIncident" checked />
              <label class="form-check-label small" for="chkNotifyAddIncident">
                Gửi cảnh báo tự động qua Email / Slack tới người đăng ký đã xác thực
              </label>
            </div>
          </div>
          <div class="modal-footer border-0">
            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Hủy</button>
            <button type="submit" class="btn btn-danger">Đăng Sự Cố & Tự Đổi Trạng Thái Dịch Vụ</button>
          </div>
        </form>
      </div>
    </div>
  </div>

  <!-- Modal Lên Lịch Bảo Trì Mới -->
  <div class="modal fade" id="modalAddMaintenance" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered">
      <div class="modal-content utc-modal">
        <form method="POST" action="index.php">
          <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
          <input type="hidden" name="action" value="create_maintenance" />
          <div class="modal-header">
            <h5 class="modal-title fw-700" style="color:var(--teal-primary)"><i class="fa-solid fa-screwdriver-wrench me-2"></i>Thêm Thông Báo Bảo Trì Dịch Vụ</h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
          </div>
          <div class="modal-body">
            <div class="mb-3">
              <label class="form-label small fw-600">Tiêu đề kế hoạch <span class="text-danger">*</span></label>
              <input type="text" name="title" class="form-control" required placeholder="Ví dụ: Nâng cấp Core Switch Khu B" />
            </div>
            <div class="mb-3">
              <label class="form-label small fw-600">Mô tả công việc</label>
              <textarea name="description" class="form-control" rows="2"></textarea>
            </div>
            <div class="row g-2 mb-3">
              <div class="col-sm-6">
                <label class="form-label small fw-600">Thời gian bắt đầu <span class="text-danger">*</span></label>
                <input type="datetime-local" name="scheduled_at" class="form-control" required />
              </div>
              <div class="col-sm-6">
                <label class="form-label small fw-600">Dự kiến hoàn thành <span class="text-danger">*</span></label>
                <input type="datetime-local" name="expected_end" class="form-control" required />
              </div>
            </div>
            <div class="mb-3">
              <label class="form-label small fw-600">Dịch vụ bị ảnh hưởng</label>
              <select name="service_ids[]" class="form-select" multiple size="4">
                <?php foreach ($services as $s): ?>
                  <option value="<?= $s['id'] ?>"><?= htmlspecialchars($s['name']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <input type="hidden" name="notify_subscribers_present" value="1" />
            <div class="form-check mb-2">
              <input class="form-check-input" type="checkbox" name="notify_subscribers" value="1" id="chkNotifyAddMaintenance" checked />
              <label class="form-check-label small" for="chkNotifyAddMaintenance">
                Gửi cảnh báo tự động qua Email / Slack tới người đăng ký đã xác thực
              </label>
            </div>
            <div class="small text-muted">
              <i class="fa-solid fa-circle-info me-1 text-teal"></i>Chỉ đăng thông báo bảo trì cho dịch vụ được chọn — trang <strong>UTH STATUS</strong> vẫn mở bình thường để sinh viên theo dõi.
            </div>
          </div>
          <div class="modal-footer border-0">
            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Hủy</button>
            <button type="submit" class="btn btn-primary" style="background-color:var(--teal-primary);border-color:var(--teal-primary)">Đăng Thông Báo Bảo Trì</button>
          </div>
        </form>
      </div>
    </div>
  </div>

  <?php if ($adminRole === 'admin'): ?>
  <!-- Modal 1: Thêm Tài Khoản Người Dùng Mới -->
  <div class="modal fade" id="modalCreateUser" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content utc-modal">
        <form method="POST" action="index.php">
          <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
          <input type="hidden" name="action" value="create_user" />
          <div class="modal-header">
            <h5 class="modal-title fw-700" style="color:var(--teal-primary)">
              <i class="fa-solid fa-user-plus me-2"></i>Thêm Tài Khoản Người Dùng Mới
            </h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
          </div>
          <div class="modal-body">
            <div class="mb-3">
              <label class="form-label small fw-600">Tên đăng nhập / Mã SV <span class="text-danger">*</span></label>
              <input type="text" name="username" class="form-control" required placeholder="Ví dụ: sv_nguyenvanan hoặc 211200123" />
            </div>
            <div class="mb-3">
              <label class="form-label small fw-600">Họ và tên người dùng <span class="text-danger">*</span></label>
              <input type="text" name="full_name" class="form-control" required placeholder="Ví dụ: Nguyễn Văn An" />
            </div>
            <div class="mb-3">
              <label class="form-label small fw-600">Địa chỉ Email <span class="text-danger">*</span></label>
              <input type="email" name="email" class="form-control" required placeholder="sinhvien@student.uth.edu.vn" />
            </div>
            <div class="mb-3">
              <div class="d-flex justify-content-between align-items-center mb-1">
                <label class="form-label small fw-600 mb-0">Mật khẩu khởi tạo <span class="text-danger">*</span></label>
                <button type="button" class="btn btn-link text-decoration-none p-0 small" style="color:var(--teal-primary);font-size:0.75rem" onclick="document.getElementById('inputCreateUserPass').value = generateRandomPassword();">
                  <i class="fa-solid fa-wand-magic-sparkles me-1"></i>Tạo ngẫu nhiên
                </button>
              </div>
              <input type="text" id="inputCreateUserPass" name="password" class="form-control" required placeholder="Tối thiểu 6 ký tự" />
            </div>
            <div class="mb-3">
              <label class="form-label small fw-600">Phân quyền vai trò <span class="text-danger">*</span></label>
              <select name="role" class="form-select" required>
                <option value="student" selected>Sinh viên - Chỉ xem lịch dịch vụ</option>
                <option value="it_staff">Phòng ban IT - Cổng gửi tin &amp; cập nhật sự cố IT</option>
                <option value="admin">Quản trị viên - Toàn quyền hệ thống</option>
              </select>
              <div class="form-text small">Tài khoản Sinh viên có thời hạn sử dụng tự động là 6 năm kể từ ngày tạo.</div>
            </div>
          </div>
          <div class="modal-footer border-0">
            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Hủy</button>
            <button type="submit" class="btn btn-primary" style="background-color:var(--teal-primary);border-color:var(--teal-primary)">
              <i class="fa-solid fa-check me-1"></i>Tạo Tài Khoản
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>

  <!-- Modal 2: Cấp / Đổi Mật Khẩu Trực Tiếp Cho Tài Khoản -->
  <div class="modal fade" id="modalResetUserPassword" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content utc-modal">
        <form method="POST" action="index.php">
          <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
          <input type="hidden" name="action" value="reset_user_password" />
          <input type="hidden" id="resetPwdUserId" name="user_id" value="" />
          <div class="modal-header">
            <h5 class="modal-title fw-700" style="color:var(--teal-primary)">
              <i class="fa-solid fa-key me-2"></i>Cấp / Đổi Mật Khẩu Mới
            </h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
          </div>
          <div class="modal-body">
            <div class="p-2 mb-3 bg-light rounded border small">
              Đang đổi mật khẩu cho tài khoản: <strong id="resetPwdUsername" class="text-dark"></strong>
            </div>
            <div class="mb-3">
              <div class="d-flex justify-content-between align-items-center mb-1">
                <label class="form-label small fw-600 mb-0">Mật khẩu mới <span class="text-danger">*</span></label>
                <button type="button" class="btn btn-link text-decoration-none p-0 small" style="color:var(--teal-primary);font-size:0.75rem" onclick="document.getElementById('resetPwdInput').value = generateRandomPassword();">
                  <i class="fa-solid fa-wand-magic-sparkles me-1"></i>Tạo mật khẩu ngẫu nhiên
                </button>
              </div>
              <input type="text" id="resetPwdInput" name="new_password" class="form-control font-monospace" required placeholder="Nhập hoặc tạo ngẫu nhiên mật khẩu mới" />
              <div class="form-text small">Mật khẩu mới sẽ được mã hóa an toàn và cập nhật ngay lập tức. Hãy copy mật khẩu này gửi cho sinh viên.</div>
            </div>
          </div>
          <div class="modal-footer border-0">
            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Hủy</button>
            <button type="submit" class="btn btn-primary" style="background-color:var(--teal-primary);border-color:var(--teal-primary)">
              <i class="fa-solid fa-check me-1"></i>Xác Nhận Cấp Mật Khẩu
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>

  <!-- Modal 3: Đổi Vai Trò Phân Quyền -->
  <div class="modal fade" id="modalChangeUserRole" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content utc-modal">
        <form method="POST" action="index.php">
          <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
          <input type="hidden" name="action" value="update_user_role" />
          <input type="hidden" id="changeRoleUserId" name="user_id" value="" />
          <div class="modal-header">
            <h5 class="modal-title fw-700" style="color:var(--teal-primary)">
              <i class="fa-solid fa-user-gear me-2"></i>Phân Quyền Vai Trò
            </h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
          </div>
          <div class="modal-body">
            <div class="p-2 mb-3 bg-light rounded border small">
              Đang phân quyền cho tài khoản: <strong id="changeRoleUsername" class="text-dark"></strong>
            </div>
            <div class="mb-3">
              <label class="form-label small fw-600">Chọn vai trò mới</label>
              <select id="changeRoleSelect" name="role" class="form-select">
                <option value="student">Sinh viên - Chỉ xem lịch dịch vụ ngoài trang chủ</option>
                <option value="it_staff">Phòng ban IT - Cổng gửi tin &amp; cập nhật sự cố IT</option>
                <option value="admin">Quản trị viên - Toàn quyền quản trị hệ thống</option>
              </select>
            </div>
          </div>
          <div class="modal-footer border-0">
            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Hủy</button>
            <button type="submit" class="btn btn-primary" style="background-color:var(--teal-primary);border-color:var(--teal-primary)">
              <i class="fa-solid fa-check me-1"></i>Lưu Vai Trò
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>

  <!-- Modal 4: Cấp Mật Khẩu Mới Cho Sinh Viên (Từ Yêu Cầu Quên MK) -->
  <div class="modal fade" id="modalApproveResetRequest" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content utc-modal">
        <form method="POST" action="index.php">
          <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
          <input type="hidden" name="action" value="approve_reset_request" />
          <input type="hidden" id="appReqId" name="request_id" value="" />
          <div class="modal-header">
            <h5 class="modal-title fw-700" style="color:var(--teal-primary)">
              <i class="fa-solid fa-key me-2"></i>Cung Cấp Mật Khẩu Cho Sinh Viên
            </h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
          </div>
          <div class="modal-body">
            <div class="alert alert-info py-2 px-3 small mb-3">
              Sinh viên đã nhập đúng thông tin tài khoản và đang yêu cầu Admin cấp mật khẩu mới.
            </div>

            <div class="p-3 bg-light rounded border mb-3 small">
              <div class="row g-2">
                <div class="col-sm-6">
                  <span class="text-muted">Sinh viên:</span> <strong id="appReqUsername" class="text-dark"></strong>
                </div>
                <div class="col-sm-6">
                  <span class="text-muted">Email:</span> <strong id="appReqEmail" class="text-dark"></strong>
                </div>
              </div>
            </div>

            <div class="mb-3">
              <div class="d-flex justify-content-between align-items-center mb-1">
                <label class="form-label small fw-600 mb-0">Mật khẩu cấp mới cho sinh viên <span class="text-danger">*</span></label>
                <button type="button" class="btn btn-link text-decoration-none p-0 small" style="color:var(--teal-primary);font-size:0.75rem" onclick="document.getElementById('appReqPassword').value = generateRandomPassword();">
                  <i class="fa-solid fa-wand-magic-sparkles me-1"></i>Tạo mật khẩu tự động
                </button>
              </div>
              <input type="text" id="appReqPassword" name="new_password" class="form-control font-monospace" required placeholder="Ví dụ: Uth@2026..." />
              <div class="form-text small">Mật khẩu mới này sẽ được lưu để sinh viên đăng nhập. Khi duyệt xong, mật khẩu sẽ hiển thị trên bảng để Admin copy gửi sinh viên.</div>
            </div>
          </div>
          <div class="modal-footer border-0">
            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Hủy</button>
            <button type="submit" class="btn btn-success">
              <i class="fa-solid fa-check-double me-1"></i>Phê Duyệt &amp; Cấp Mật Khẩu
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>
  <?php endif; ?>

  <!-- Modal Xem Chi Tiết Báo Cáo Sự Cố FIFO -->
  <div class="modal fade" id="modalViewFifoDetail" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
      <div class="modal-content utc-modal">
        <div class="modal-header">
          <h5 class="modal-title fw-700 text-teal">
            <i class="fa-regular fa-eye me-2"></i>Chi Tiết Báo Cáo Sự Cố <span id="fifoDetailHeaderId"></span>
          </h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <div class="p-3 rounded border bg-light mb-3">
            <div class="fw-800 fs-6 text-dark mb-2" id="fifoDetailTitle"></div>
            <div class="row g-2 small">
              <div class="col-md-6"><strong>Sinh viên gửi:</strong> <span id="fifoDetailReporter"></span></div>
              <div class="col-md-6"><strong>Email liên hệ:</strong> <span id="fifoDetailEmail"></span></div>
              <div class="col-md-6"><strong>Dịch vụ ảnh hưởng:</strong> <span id="fifoDetailService"></span></div>
              <div class="col-md-6"><strong>Vị trí / Khu vực:</strong> <span id="fifoDetailLocation"></span></div>
              <div class="col-md-6"><strong>Thời gian gửi:</strong> <span id="fifoDetailTime"></span></div>
              <div class="col-md-6"><strong>Trạng thái hiện tại:</strong> <span id="fifoDetailStatus"></span></div>
            </div>
          </div>

          <div class="mb-3">
            <label class="form-label small fw-700 text-muted text-uppercase">Mô tả chi tiết lỗi của sinh viên</label>
            <div id="fifoDetailDescription" class="p-3 rounded border bg-white text-dark" style="white-space: pre-wrap; line-height: 1.6;"></div>
          </div>

          <div id="fifoDetailAdminNoteWrap" class="mb-3 d-none">
            <label class="form-label small fw-700 text-teal text-uppercase">Phản hồi / Ghi chú của IT</label>
            <div id="fifoDetailAdminNote" class="p-3 rounded border" style="background: var(--green-box-bg); border-color: var(--green-mint-border) !important; white-space: pre-wrap;"></div>
          </div>

          <div id="fifoDetailSupportersWrap" class="mb-3 d-none">
            <label class="form-label small fw-700 text-warning-emphasis text-uppercase">
              <i class="fa-solid fa-users me-1"></i>Người cùng gặp lỗi này (<span id="fifoDetailSupportersCount">0</span> người báo cùng • tổng <span id="fifoDetailAffectedTotal">1</span> người bị ảnh hưởng)
            </label>
            <div class="table-responsive border rounded bg-white">
              <table class="table table-sm align-middle mb-0" style="font-size: 0.82rem;">
                <thead class="table-light">
                  <tr>
                    <th>Họ tên</th>
                    <th>MSSV</th>
                    <th>Email</th>
                    <th>Ghi chú thêm</th>
                    <th>Thời gian</th>
                  </tr>
                </thead>
                <tbody id="fifoDetailSupportersBody"></tbody>
              </table>
            </div>
            <div class="form-text small">Khi bạn bấm <strong>Xử lý → Đã hoàn thành</strong> hoặc <strong>Phản hồi nhanh</strong>, hệ thống tự động gửi email cho người báo gốc và toàn bộ danh sách này.</div>
          </div>

          <div id="fifoDetailScreenshotWrap" class="d-none">
            <label class="form-label small fw-700 text-muted text-uppercase">Ảnh chụp màn hình đính kèm <span id="fifoDetailScreenshotCount" class="badge bg-info-subtle text-info-emphasis ms-1"></span></label>
            <div id="fifoDetailScreenshotGrid" class="row g-2 border rounded p-2 bg-light"></div>
          </div>
          <div id="fifoDetailNoScreenshot" class="text-muted small fst-italic">
            <i class="fa-regular fa-image me-1"></i>Sinh viên không đính kèm ảnh chụp màn hình cho báo cáo này.
          </div>
        </div>
        <div class="modal-footer border-0">
          <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Đóng</button>
          <button type="button" class="btn btn-outline-success" id="btnFifoDetailQuickReply">
            <i class="fa-solid fa-reply me-1"></i>Phản hồi nhanh
          </button>
          <button type="button" class="btn btn-primary" id="btnFifoDetailOpenUpdate" style="background-color:var(--teal-primary);border-color:var(--teal-primary)">
            <i class="fa-solid fa-pen-to-square me-1"></i>Xử Lý / Cập Nhật Trạng Thái
          </button>
        </div>
      </div>
    </div>
  </div>

  <!-- Modal Phản Hồi Nhanh Cho Sinh Viên (Không công bố sự cố hệ thống) -->
  <div class="modal fade" id="modalQuickReplyFifo" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered">
      <div class="modal-content utc-modal">
        <form method="POST" action="index.php">
          <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
          <input type="hidden" name="action" value="quick_reply_fifo_incident" />
          <input type="hidden" id="quickReplyReportId" name="report_id" value="" />
          <div class="modal-header">
            <h5 class="modal-title fw-700 text-success">
              <i class="fa-solid fa-reply me-2"></i>Phản Hồi Nhanh Cho Sinh Viên (<span id="quickReplyHeaderId">#</span>)
            </h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
          </div>
          <div class="modal-body">
            <div class="alert alert-light border small mb-3">
              <i class="fa-solid fa-circle-info text-teal me-1"></i>
              Dùng khi đã kiểm tra và thấy <strong>hệ thống UTH hoạt động bình thường</strong> (lỗi xuất phát từ phía thiết bị, mạng cá nhân hoặc tài khoản sinh viên). Phản hồi sẽ gửi thẳng vào email sinh viên &amp; mục <em>Báo cáo đã gửi</em> — <strong>không công bố sự cố toàn hệ thống</strong>.
            </div>

            <div class="p-3 rounded border bg-light-subtle mb-3 small">
              <div class="fw-700 text-dark mb-1" id="quickReplyTitle"></div>
              <div class="text-muted">
                Sinh viên: <strong id="quickReplyReporter"></strong> &bull;
                Email: <span id="quickReplyEmail"></span> &bull;
                Dịch vụ: <strong id="quickReplyService"></strong>
              </div>
            </div>

            <div class="mb-2">
              <label class="form-label small fw-700 text-muted mb-1">Mẫu phản hồi nhanh (bấm để điền sẵn):</label>
              <div class="d-flex flex-wrap gap-2">
                <button type="button" class="btn btn-sm btn-outline-secondary"
                        onclick="applyQuickReplyPreset('Qua kiểm tra, hệ thống UTH hiện hoạt động bình thường. Lỗi có thể do bộ nhớ đệm trình duyệt trên máy bạn — vui lòng nhấn Ctrl+F5, xóa cache hoặc mở bằng tab ẩn danh rồi thử lại nhé.')">
                  Lỗi trình duyệt / Cache
                </button>
                <button type="button" class="btn btn-sm btn-outline-secondary"
                        onclick="applyQuickReplyPreset('Qua kiểm tra, mạng Wi-Fi eduroam tại khu vực trường vẫn ổn định. Bạn vui lòng chọn \"Quên mạng\" (Forget network) trên thiết bị, nhập lại đúng email trường @ut.edu.vn và mật khẩu để kết nối lại.')">
                  Lỗi Wi-Fi trên thiết bị
                </button>
                <button type="button" class="btn btn-sm btn-outline-secondary"
                        onclick="applyQuickReplyPreset('Hệ thống đăng nhập hiện hoạt động bình thường. Bạn vui lòng kiểm tra lại đúng tên đăng nhập / email @ut.edu.vn, tắt Caps Lock hoặc dùng mục \"Quên mật khẩu\" nếu cần cấp lại mật khẩu qua OTP.')">
                  Lỗi đăng nhập / Phiên làm việc
                </button>
                <button type="button" class="btn btn-sm btn-outline-secondary"
                        onclick="applyQuickReplyPreset('Đội ngũ CNTT chưa tái hiện được lỗi từ phía hệ thống. Bạn vui lòng chụp màn hình thông báo lỗi kèm thời gian gặp sự cố và gửi lại báo cáo mới để chúng tôi hỗ trợ chính xác hơn nhé.')">
                  Nhờ gửi thêm ảnh chụp lỗi
                </button>
              </div>
            </div>

            <div class="mb-3 mt-3">
              <label for="quickReplyText" class="form-label small fw-600">Nội dung phản hồi gửi sinh viên <span class="text-danger">*</span></label>
              <textarea id="quickReplyText" name="quick_reply" class="form-control" rows="4" required placeholder="Nhập nguyên nhân lỗi nằm ở đâu và hướng dẫn để sinh viên tự kiểm tra/khắc phục..."></textarea>
            </div>

            <div class="mb-1">
              <label for="quickReplyStatus" class="form-label small fw-600">Trạng thái báo cáo sau khi phản hồi</label>
              <select id="quickReplyStatus" name="reply_status" class="form-select">
                <option value="resolved" selected>Đã giải đáp &amp; Hoàn thành báo cáo (không công bố sự cố hệ thống)</option>
                <option value="in_progress">Đang xử lý (tiếp tục theo dõi phản hồi)</option>
                <option value="pending">Chờ sinh viên bổ sung thông tin</option>
                <option value="rejected">Từ chối / Không phải lỗi hệ thống</option>
              </select>
            </div>
          </div>
          <div class="modal-footer border-0">
            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Đóng</button>
            <button type="submit" class="btn btn-success">
              <i class="fa-solid fa-paper-plane me-1"></i>Gửi phản hồi nhanh cho sinh viên
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>

  <!-- Modal Cập Nhật Sự Cố Hàng Đợi FIFO -->
  <div class="modal fade" id="modalUpdateFifoIncident" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content utc-modal">
        <form method="POST" action="index.php">
          <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
          <input type="hidden" name="action" value="update_fifo_incident" />
          <input type="hidden" id="fifoModalReportId" name="report_id" value="" />
          <div class="modal-header">
            <h5 class="modal-title fw-700 text-teal">
              <i class="fa-solid fa-list-check me-2"></i>Cập Nhật Tiến Độ Sự Cố (FIFO)
            </h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
          </div>
          <div class="modal-body">
            <div class="mb-3">
              <label class="form-label small fw-600">Sự cố đang xử lý:</label>
              <div id="fifoModalTitle" class="fw-700 text-dark p-2 rounded bg-light border"></div>
            </div>
            <div class="mb-3">
              <label class="form-label small fw-600">Trạng thái xử lý <span class="text-danger">*</span></label>
              <select id="fifoModalStatus" name="status" class="form-select" required>
                <option value="pending">Chờ xử lý</option>
                <option value="in_progress">Đang xử lý</option>
                <option value="resolved">Đã hoàn thành</option>
                <option value="rejected">Từ chối / Không hợp lệ</option>
              </select>
            </div>
            <div class="mb-3">
              <label class="form-label small fw-600">Ghi chú xử lý của Quản trị viên / Đội IT:</label>
              <textarea id="fifoModalAdminNote" name="admin_note" class="form-control" rows="3" placeholder="Nhập nguyên nhân, biện pháp xử lý hoặc thông báo gửi cho sinh viên..."></textarea>
            </div>
          </div>
          <div class="modal-footer border-0">
            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Đóng</button>
            <button type="submit" class="btn btn-success">
              <i class="fa-solid fa-floppy-disk me-1"></i>Lưu Cập Nhật
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>

  <!-- Modal Hồ Sơ Cá Nhân & Tự Đổi Mật Khẩu -->
  <div class="modal fade" id="modalAdminProfile" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content utc-modal">
        <div class="modal-header">
          <h5 class="modal-title fw-700" style="color:var(--teal-primary)">
            <i class="fa-solid fa-user-gear me-2"></i>Tài Khoản Cá Nhân (<?= htmlspecialchars($currentAdminUser['username'] ?: $adminName) ?>)
          </h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <form method="POST" action="index.php" class="mb-4 pb-3 border-bottom">
            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
            <input type="hidden" name="action" value="update_own_profile" />
            <h6 class="fw-700 small text-uppercase text-muted mb-2">Thông tin cá nhân</h6>
            <div class="mb-2">
              <label class="form-label small fw-600">Họ và tên <span class="text-danger">*</span></label>
              <input type="text" name="full_name" class="form-control form-control-sm" value="<?= htmlspecialchars($currentAdminUser['full_name'] ?? $adminName) ?>" required />
            </div>
            <div class="mb-3">
              <label class="form-label small fw-600">Email liên hệ <span class="text-danger">*</span></label>
              <input type="email" name="email" class="form-control form-control-sm" value="<?= htmlspecialchars($currentAdminUser['email'] ?? '') ?>" required />
            </div>
            <button type="submit" class="btn btn-sm btn-primary" style="background-color:var(--teal-primary);border-color:var(--teal-primary)">
              <i class="fa-solid fa-floppy-disk me-1"></i>Lưu Hồ Sơ
            </button>
          </form>

          <form method="POST" action="index.php">
            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>" />
            <input type="hidden" name="action" value="change_own_password" />
            <h6 class="fw-700 small text-uppercase text-muted mb-2">Đổi mật khẩu đăng nhập</h6>
            <div class="mb-2">
              <label class="form-label small fw-600">Mật khẩu hiện tại <span class="text-danger">*</span></label>
              <input type="password" name="current_password" class="form-control form-control-sm" required />
            </div>
            <div class="mb-2">
              <label class="form-label small fw-600">Mật khẩu mới (tối thiểu 6 ký tự) <span class="text-danger">*</span></label>
              <input type="password" name="new_password" class="form-control form-control-sm" minlength="6" required />
            </div>
            <div class="mb-3">
              <label class="form-label small fw-600">Xác nhận mật khẩu mới <span class="text-danger">*</span></label>
              <input type="password" name="confirm_password" class="form-control form-control-sm" minlength="6" required />
            </div>
            <button type="submit" class="btn btn-sm btn-danger">
              <i class="fa-solid fa-key me-1"></i>Đổi Mật Khẩu
            </button>
          </form>
        </div>
        <div class="modal-footer border-0">
          <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Đóng</button>
        </div>
      </div>
    </div>
  </div>

  <!-- Bootstrap 5 Bundle JS -->
  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
  <!-- Admin UI & Filter Helpers -->
  <script src="../assets/js/admin.js?v=2.1"></script>
  <!-- Chart.js Config & Modal Helpers -->
  <script>
  document.addEventListener('DOMContentLoaded', () => {
    const rawLabels = <?= json_encode(array_column($analyticsData, 'name')) ?>;
    const uptimes = <?= json_encode(array_column($analyticsData, 'uptime_pct')) ?>;
    const wrapServiceChartLabel = (name) => {
      const words = String(name || '').trim().split(/\s+/);
      if (words.length <= 1 || String(name || '').length <= 13) return name;
      const lines = [];
      let cur = '';
      words.forEach((w) => {
        if ((cur + ' ' + w).trim().length <= 14) {
          cur = (cur + ' ' + w).trim();
        } else {
          if (cur) lines.push(cur);
          cur = w;
        }
      });
      if (cur) lines.push(cur);
      return lines.length > 2 ? [lines[0], lines.slice(1).join(' ')] : lines;
    };
    const wrappedLabels = rawLabels.map(wrapServiceChartLabel);
    const minUptimeVal = uptimes.length ? Math.min(...uptimes.map(Number)) : 99;
    const yAxisMin = minUptimeVal < 98 ? Math.max(0, Math.floor(minUptimeVal - 1)) : 98;
    const isDarkTheme = () => document.documentElement.getAttribute('data-theme') === 'dark';
    const chartGridColor = 'rgba(148, 163, 184, 0.18)';
    const chartTickColor = '#94a3b8';

    const ctxUptime = document.getElementById('uptimeChart');
    if (ctxUptime) {
      new Chart(ctxUptime, {
        type: 'bar',
        data: {
          labels: wrappedLabels,
          datasets: [{
            label: 'Tỷ lệ Uptime (%)',
            data: uptimes,
            backgroundColor: uptimes.map(v => v >= 99.5 ? '#007a78' : (v >= 98.0 ? '#f59e0b' : '#ef4444')),
            borderRadius: 6,
            maxBarThickness: 30,
          }]
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          plugins: {
            legend: { display: false },
            tooltip: {
              backgroundColor: '#1e293b',
              padding: 10,
              cornerRadius: 8,
              callbacks: {
                title: function(items) {
                  if (!items || !items.length) return '';
                  return rawLabels[items[0].dataIndex] || '';
                },
                label: function(context) {
                  return ' Độ sẵn sàng: ' + context.parsed.y + '% (Chu kỳ 90 ngày)';
                }
              }
            }
          },
          scales: {
            y: {
              min: yAxisMin,
              max: 100,
              ticks: {
                color: chartTickColor,
                callback: function(val) { return Number(val).toFixed(val % 1 === 0 ? 0 : 1) + '%'; },
                font: { size: 11 }
              },
              grid: {
                color: chartGridColor
              }
            },
            x: {
              grid: { display: false },
              ticks: {
                color: chartTickColor,
                autoSkip: false,
                maxRotation: 0,
                minRotation: 0,
                align: 'center',
                padding: 6,
                font: { size: 11, weight: '600' }
              }
            }
          }
        }
      });
    }

    const ctxPie = document.getElementById('statusPieChart');
    if (ctxPie) {
      window.__utcStatusPieChart = new Chart(ctxPie, {
        type: 'doughnut',
        data: {
          labels: ['Uptime 100%', 'Sự Cố Minor', 'Sự Cố Major', 'Sự Cố Critical'],
          datasets: [{
            data: [
              <?= $perfectServiceCount ?>,
              <?= $sevMinorCount ?>,
              <?= $sevMajorCount ?>,
              <?= $sevCritCount ?>
            ],
            backgroundColor: ['#007a78', '#38bdf8', '#f59e0b', '#ef4444'],
            borderWidth: 2,
            borderColor: isDarkTheme() ? '#1e293b' : '#ffffff'
          }]
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          cutout: '72%',
          plugins: {
            legend: { display: false },
            tooltip: {
              backgroundColor: '#1e293b',
              padding: 10,
              cornerRadius: 8
            }
          }
        }
      });
    }

    const ctxTrend = document.getElementById('monthlyTrendChart');
    if (ctxTrend) {
      new Chart(ctxTrend, {
        type: 'bar',
        data: {
          labels: <?= json_encode(array_column($monthlyTrends, 'label')) ?>,
          datasets: [
            {
              label: 'Sự cố đột xuất',
              data: <?= json_encode(array_column($monthlyTrends, 'incidents')) ?>,
              backgroundColor: '#f87171',
              borderRadius: 4,
              barPercentage: 0.5
            },
            {
              label: 'Bảo trì nâng cấp',
              data: <?= json_encode(array_column($monthlyTrends, 'maintenances')) ?>,
              backgroundColor: '#007a78',
              borderRadius: 4,
              barPercentage: 0.5
            }
          ]
        },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          scales: {
            y: {
              beginAtZero: true,
              ticks: { color: chartTickColor, stepSize: 1, precision: 0 },
              grid: { color: chartGridColor }
            },
            x: {
              ticks: { color: chartTickColor },
              grid: { display: false }
            }
          },
          plugins: {
            legend: {
              display: false
            },
            tooltip: {
              backgroundColor: '#1e293b',
              padding: 10,
              cornerRadius: 8
            }
          }
        }
      });
    }
  });

  function exportSlaReportCsv() {
    const rawData = <?= json_encode($analyticsData) ?>;
    const headers = [
      'STT',
      'Mã Dịch Vụ',
      'Tên Dịch Vụ',
      'Phân Nhóm',
      'Trạng Thái Hiện Tại',
      'Tỷ Lệ Uptime 90D (%)',
      'Số Sự Cố (90D)',
      'Tổng Downtime (Phút)',
      'MTTR (Phút)',
      'Đánh Giá SLA'
    ];
    const rows = rawData.map((item, index) => {
      const slaText = item.uptime_pct >= 99.5
        ? 'Đạt chuẩn SLA 99.5%'
        : (item.uptime_pct >= 98.0 ? 'Sát ngưỡng SLA' : 'Vi phạm SLA');
      return [
        index + 1,
        'SVC-' + item.id,
        item.name || '',
        item.group || 'Chung',
        item.status || '',
        (item.uptime_pct ?? '') + '%',
        item.incident_count ?? 0,
        item.downtime_min ?? 0,
        item.mttr_min ?? 0,
        slaText
      ];
    });
    downloadExcelFile(
      'Bao_Cao_SLA_UTH_STATUS_90_Ngay_' + new Date().toISOString().slice(0, 10) + '.xls',
      headers,
      rows,
      'Bao Cao SLA 90 Ngay'
    );
  }

  <?php
    $fifoDetailsPayload = [];
    foreach ($fifoIncidents as $rep) {
        $fid = (int) $rep['id'];
        $repShots = decodeIncidentScreenshotsFromStorage($rep['screenshot_data'] ?? null);
        $fifoDetailsPayload[$fid] = [
            'id'              => $fid,
            'title'           => (string) ($rep['title'] ?? ''),
            'description'     => (string) ($rep['description'] ?? ''),
            'reporter_name'   => (string) ($rep['reporter_name'] ?? ''),
            'student_code'    => (string) ($rep['student_code'] ?? ''),
            'reporter_email'  => (string) ($rep['reporter_email'] ?? ''),
            'service_name'    => (string) ($rep['service_name'] ?? 'Hệ thống chung'),
            'location'        => (string) ($rep['location'] ?? ''),
            'status'          => (string) ($rep['status'] ?? 'pending'),
            'severity'        => (string) ($rep['severity'] ?? 'medium'),
            'admin_note'      => (string) ($rep['admin_note'] ?? ''),
            'created_at'      => date('H:i:s - d/m/Y', strtotime((string) $rep['created_at'])),
            'supporter_count' => (int) ($rep['supporter_count'] ?? 0),
            'affected_count'  => (int) ($rep['affected_count'] ?? 1),
            'supporters'      => $fifoSupportersMap[$fid] ?? [],
            'screenshot_data' => $repShots[0] ?? '',
            'screenshots'     => $repShots,
        ];
    }
  ?>
  window.__fifoReportsMap = <?= json_encode($fifoDetailsPayload, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

  function openViewFifoModal(reportId) {
    const item = window.__fifoReportsMap ? window.__fifoReportsMap[reportId] : null;
    if (!item) return;

    const statusLabels = {
      pending: 'Chờ xử lý',
      in_progress: 'Đang xử lý',
      triaged: 'Đã phân loại',
      confirmed: 'Đã xác nhận',
      resolved: 'Đã hoàn thành',
      rejected: 'Từ chối / Không hợp lệ'
    };

    document.getElementById('fifoDetailHeaderId').textContent = '#' + item.id;
    document.getElementById('fifoDetailTitle').textContent = item.title || '';
    document.getElementById('fifoDetailReporter').textContent = (item.reporter_name || 'Sinh viên') + (item.student_code ? ' (' + item.student_code + ')' : '');
    document.getElementById('fifoDetailEmail').textContent = item.reporter_email || 'Không cung cấp';
    document.getElementById('fifoDetailService').textContent = item.service_name || 'Hệ thống chung';
    document.getElementById('fifoDetailLocation').textContent = item.location || 'Hệ thống trực tuyến';
    document.getElementById('fifoDetailTime').textContent = item.created_at || '';
    document.getElementById('fifoDetailStatus').textContent = statusLabels[item.status] || item.status;
    document.getElementById('fifoDetailDescription').textContent = item.description || '';

    const noteWrap = document.getElementById('fifoDetailAdminNoteWrap');
    const noteEl = document.getElementById('fifoDetailAdminNote');
    if (item.admin_note) {
      noteEl.textContent = item.admin_note;
      noteWrap.classList.remove('d-none');
    } else {
      noteWrap.classList.add('d-none');
    }

    const supWrap = document.getElementById('fifoDetailSupportersWrap');
    const supBody = document.getElementById('fifoDetailSupportersBody');
    const supCntEl = document.getElementById('fifoDetailSupportersCount');
    const affTotalEl = document.getElementById('fifoDetailAffectedTotal');
    const supporters = Array.isArray(item.supporters) ? item.supporters : [];
    if (supWrap && supBody) {
      if (supporters.length > 0) {
        if (supCntEl) supCntEl.textContent = String(supporters.length);
        if (affTotalEl) affTotalEl.textContent = String(Number(item.affected_count) || (1 + supporters.length));
        supBody.innerHTML = '';
        supporters.forEach((s) => {
          const tr = document.createElement('tr');
          [s.supporter_name || '', s.student_code || '—', s.supporter_email || '', s.note || '—', s.created_at_fmt || ''].forEach((val) => {
            const td = document.createElement('td');
            td.textContent = val;
            tr.appendChild(td);
          });
          supBody.appendChild(tr);
        });
        supWrap.classList.remove('d-none');
      } else {
        supBody.innerHTML = '';
        supWrap.classList.add('d-none');
      }
    }

    const shotWrap = document.getElementById('fifoDetailScreenshotWrap');
    const shotGrid = document.getElementById('fifoDetailScreenshotGrid');
    const shotCountEl = document.getElementById('fifoDetailScreenshotCount');
    const noShot = document.getElementById('fifoDetailNoScreenshot');
    const shots = Array.isArray(item.screenshots) && item.screenshots.length
      ? item.screenshots
      : (item.screenshot_data ? [item.screenshot_data] : []);
    if (shots.length > 0 && shotGrid) {
      shotGrid.innerHTML = '';
      if (shotCountEl) shotCountEl.textContent = shots.length + ' ảnh';
      shots.forEach((src, idx) => {
        const col = document.createElement('div');
        col.className = shots.length === 1 ? 'col-12 text-center' : 'col-12 col-sm-6 text-center';
        const img = document.createElement('img');
        img.src = src;
        img.alt = 'Ảnh chụp màn hình lỗi ' + (idx + 1);
        img.className = 'img-fluid rounded border bg-white';
        img.style.maxHeight = shots.length === 1 ? '440px' : '260px';
        img.style.objectFit = 'contain';
        col.appendChild(img);
        shotGrid.appendChild(col);
      });
      shotWrap.classList.remove('d-none');
      noShot.classList.add('d-none');
    } else {
      if (shotGrid) shotGrid.innerHTML = '';
      if (shotCountEl) shotCountEl.textContent = '';
      shotWrap.classList.add('d-none');
      noShot.classList.remove('d-none');
    }

    const quickReplyBtn = document.getElementById('btnFifoDetailQuickReply');
    if (quickReplyBtn) {
      quickReplyBtn.onclick = function() {
        const detailModalEl = document.getElementById('modalViewFifoDetail');
        const instance = bootstrap.Modal.getInstance(detailModalEl);
        if (instance) instance.hide();
        openQuickReplyFifoModal(item.id);
      };
    }

    const updateBtn = document.getElementById('btnFifoDetailOpenUpdate');
    updateBtn.onclick = function() {
      const detailModalEl = document.getElementById('modalViewFifoDetail');
      const instance = bootstrap.Modal.getInstance(detailModalEl);
      if (instance) instance.hide();
      openUpdateFifoModal(item.id, item.title, item.status, item.admin_note || '');
    };

    new bootstrap.Modal(document.getElementById('modalViewFifoDetail')).show();
  }

  function openQuickReplyFifoModal(reportId) {
    const item = window.__fifoReportsMap ? window.__fifoReportsMap[reportId] : null;
    if (!item) return;

    document.getElementById('quickReplyReportId').value = item.id;
    document.getElementById('quickReplyHeaderId').textContent = '#' + item.id;
    document.getElementById('quickReplyTitle').textContent = item.title || '';
    document.getElementById('quickReplyReporter').textContent = (item.reporter_name || 'Sinh viên') + (item.student_code ? ' (' + item.student_code + ')' : '');
    document.getElementById('quickReplyEmail').textContent = item.reporter_email || 'Không cung cấp';
    document.getElementById('quickReplyService').textContent = item.service_name || 'Hệ thống chung';
    document.getElementById('quickReplyText').value = item.admin_note || '';
    document.getElementById('quickReplyStatus').value = 'resolved';
    new bootstrap.Modal(document.getElementById('modalQuickReplyFifo')).show();
  }

  function applyQuickReplyPreset(text) {
    const ta = document.getElementById('quickReplyText');
    if (!ta) return;
    ta.value = text;
    ta.focus();
  }

  // ── Modal Helpers for FIFO Incidents ────────────────
  function openUpdateFifoModal(reportId, title, status, adminNote) {
    document.getElementById('fifoModalReportId').value = reportId;
    document.getElementById('fifoModalTitle').textContent = '#' + reportId + ' - ' + title;
    document.getElementById('fifoModalStatus').value = status;
    document.getElementById('fifoModalAdminNote').value = adminNote || '';
    new bootstrap.Modal(document.getElementById('modalUpdateFifoIncident')).show();
  }

  function filterFifoTable() {
    const dateVal = document.getElementById('fifoDateFilter')?.value;
    const statusVal = document.getElementById('fifoStatusFilter')?.value;
    const searchVal = document.getElementById('fifoSearchInput')?.value.trim().toLowerCase();

    const rows = document.querySelectorAll('#fifoTable tbody tr.fifo-row');
    rows.forEach(r => {
      const rDate = r.getAttribute('data-date');
      const rStatus = r.getAttribute('data-status');
      const rSearch = r.getAttribute('data-search') || '';

      let show = true;
      if (dateVal && rDate !== dateVal) show = false;
      if (statusVal && statusVal !== 'all' && rStatus !== statusVal) show = false;
      if (searchVal && !rSearch.includes(searchVal)) show = false;

      r.style.display = show ? '' : 'none';
    });
  }

  function sortFifoTable() {
    const mode = document.getElementById('fifoSortSelect')?.value || 'fifo';
    const tbody = document.querySelector('#fifoTable tbody');
    if (!tbody) return;
    const rows = Array.from(tbody.querySelectorAll('tr.fifo-row'));
    if (!rows.length) return;

    rows.sort((a, b) => {
      const aUn = parseInt(a.getAttribute('data-unresolved') || '0', 10);
      const bUn = parseInt(b.getAttribute('data-unresolved') || '0', 10);
      if (aUn !== bUn) return bUn - aUn;
      if (mode === 'impact') {
        const aAff = parseInt(a.getAttribute('data-affected') || '1', 10);
        const bAff = parseInt(b.getAttribute('data-affected') || '1', 10);
        if (aAff !== bAff) return bAff - aAff;
        const aSev = parseInt(a.getAttribute('data-severity-weight') || '1', 10);
        const bSev = parseInt(b.getAttribute('data-severity-weight') || '1', 10);
        if (aSev !== bSev) return bSev - aSev;
      }
      const aTs = parseInt(a.getAttribute('data-created-ts') || '0', 10);
      const bTs = parseInt(b.getAttribute('data-created-ts') || '0', 10);
      return aTs - bTs;
    });
    rows.forEach(r => tbody.appendChild(r));
  }

  function resetFifoFilters() {
    const d = document.getElementById('fifoDateFilter');
    const s = document.getElementById('fifoStatusFilter');
    const q = document.getElementById('fifoSearchInput');
    const so = document.getElementById('fifoSortSelect');
    if (d) d.value = '';
    if (s) s.value = 'all';
    if (q) q.value = '';
    if (so) so.value = 'fifo';
    sortFifoTable();
    filterFifoTable();
  }

  // ── AI Assistant Admin Helpers ────────────────────────────────
  function togglePasswordVisibility(inputId) {
    const inp = document.getElementById(inputId);
    const ico = document.getElementById(inputId + '_icon');
    if (!inp || !ico) return;
    if (inp.type === 'password') {
      inp.type = 'text';
      ico.classList.remove('fa-eye');
      ico.classList.add('fa-eye-slash');
    } else {
      inp.type = 'password';
      ico.classList.remove('fa-eye-slash');
      ico.classList.add('fa-eye');
    }
  }

  function setAdminAiTest(q) {
    const inp = document.getElementById('adminAiTestInput');
    if (inp) {
      inp.value = q;
      runAdminAiTest();
    }
  }

  function renderSafeAiMarkdown(raw) {
    const escaped = String(raw ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
    return escaped
      .replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>')
      .replace(/(^|[^*])\*([^*\n]+)\*/g, '$1<em>$2</em>')
      .replace(/`([^`\n]+)`/g, '<code class="px-1 rounded bg-body-secondary">$1</code>')
      .replace(/\n/g, '<br>');
  }

  function runAdminAiTest() {
    const inp = document.getElementById('adminAiTestInput');
    const resBox = document.getElementById('adminAiTestResult');
    const btn = document.getElementById('adminAiTestBtn');
    if (!inp || !resBox || !btn) return;
    const msg = inp.value.trim();
    if (!msg) return;

    btn.disabled = true;
    resBox.innerHTML = '<em>Đang gửi câu hỏi và trích xuất dữ liệu MySQL...</em>';

    fetch('../api/ai_chat.php', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json; charset=UTF-8',
        'X-Requested-With': 'XMLHttpRequest'
      },
      body: JSON.stringify({ message: msg })
    })
      .then(res => res.json())
      .then(data => {
        btn.disabled = false;
        if (data.success && data.message) {
          const meta = `[Provider: ${data.provider} | Model: ${data.model} | Thời gian: ${data.response_time_ms} ms]`;
          resBox.innerHTML = `<div class="small text-muted mb-2">${renderSafeAiMarkdown(meta)}</div><div>${renderSafeAiMarkdown(data.message)}</div>`;
        } else {
          resBox.textContent = 'Lỗi: ' + (data.error || 'Không nhận được phản hồi');
        }
      })
      .catch(err => {
        btn.disabled = false;
        resBox.textContent = 'Lỗi kết nối: ' + err.message;
      });
  }

  function exportAuditLogsCsv() {
    const logsData = <?= json_encode($activityLogs, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
    const matchedIds = new Set(getFilteredAuditRows().map(r => parseInt(r.getAttribute('data-log-id') || '0', 10)));
    const rowsToExport = logsData
      .filter(item => matchedIds.has(parseInt(item.id || '0', 10)))
      .map(item => [
        item.id || '',
        item.created_at || '',
        item.username || '',
        item.action || '',
        item.target_type || '',
        item.target_id ?? '',
        item.details || '',
        item.ip_address || ''
      ]);

    downloadCsvFile(
      'Nhat_Ky_Hoat_Dong_UTH_STATUS_' + new Date().toISOString().slice(0, 10) + '.csv',
      ['ID', 'Thời Gian', 'Người Thực Hiện', 'Hành Động', 'Đối Tượng', 'Mã Đối Tượng', 'Chi Tiết', 'IP'],
      rowsToExport
    );
  }

  function exportSubscribersCsv() {
    const subsData = <?= json_encode($subscribers, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
    const visibleIds = new Set(
      Array.from(document.querySelectorAll('#subscribersTable tbody tr.subscriber-row'))
        .filter(r => r.style.display !== 'none')
        .map(r => parseInt(r.getAttribute('data-sub-id') || '0', 10))
    );
    const rowsToExport = subsData
      .filter(s => visibleIds.size === 0 ? false : visibleIds.has(parseInt(s.id || '0', 10)))
      .map(s => [
        s.id || '',
        s.type || 'email',
        s.endpoint || '',
        Number(s.verified) === 1 ? 'Đã xác thực' : 'Chờ xác thực',
        s.created_at || ''
      ]);

    downloadCsvFile(
      'Danh_Sach_Subscribers_UTH_STATUS_' + new Date().toISOString().slice(0, 10) + '.csv',
      ['ID', 'Kênh', 'Địa Chỉ Nhận', 'Trạng Thái', 'Ngày Đăng Ký'],
      rowsToExport
    );
  }

  function exportIncidentsCsv() {
    const incidentsData = <?= json_encode($incidents, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
    const visibleIds = new Set(
      Array.from(document.querySelectorAll('#incidentsTable tbody tr.incident-row'))
        .filter(r => r.style.display !== 'none')
        .map(r => parseInt(r.getAttribute('data-incident-id') || '0', 10))
    );
    const sevViMap = { critical: 'Nghiêm trọng', major: 'Lớn', minor: 'Nhẹ' };
    const stViMap = { investigating: 'Đang điều tra', identified: 'Đã xác định', monitoring: 'Đang theo dõi', resolved: 'Đã giải quyết' };
    const rowsToExport = incidentsData
      .filter(item => visibleIds.has(parseInt(item.id || '0', 10)))
      .map(item => [
        item.id || '',
        item.title || '',
        item.affected_services || 'N/A',
        sevViMap[item.severity] || (item.severity || ''),
        stViMap[item.status] || (item.status || ''),
        item.creator_name || 'Quản trị viên',
        item.started_at || '',
        item.resolved_at || ''
      ]);

    downloadCsvFile(
      'Su_Co_UTH_STATUS_' + new Date().toISOString().slice(0, 10) + '.csv',
      ['ID', 'Tiêu Đề', 'Dịch Vụ Ảnh Hưởng', 'Mức Độ', 'Trạng Thái', 'Người Tạo', 'Bắt Đầu', 'Kết Thúc'],
      rowsToExport
    );
  }

  function exportMaintenancesCsv() {
    const maintData = <?= json_encode($maintenances, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
    const visibleIds = new Set(
      Array.from(document.querySelectorAll('#maintenancesTable tbody tr.maintenance-row'))
        .filter(r => r.style.display !== 'none')
        .map(r => parseInt(r.getAttribute('data-maintenance-id') || '0', 10))
    );
    const rowsToExport = maintData
      .filter(item => visibleIds.has(parseInt(item.id || '0', 10)))
      .map(item => [
        item.id || '',
        item.title || '',
        item.description || '',
        item.affected_services || 'Tất cả',
        item.status || '',
        item.scheduled_at || '',
        item.expected_end || ''
      ]);

    downloadCsvFile(
      'Lich_Bao_Tri_UTH_STATUS_' + new Date().toISOString().slice(0, 10) + '.csv',
      ['ID', 'Tiêu Đề', 'Mô Tả', 'Dịch Vụ Ảnh Hưởng', 'Trạng Thái', 'Bắt Đầu', 'Dự Kiến Xong'],
      rowsToExport
    );
  }

  function exportFifoReportsCsv() {
    const fifoData = <?= json_encode($fifoIncidents, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
    const visibleIds = new Set(
      Array.from(document.querySelectorAll('#fifoTable tbody tr.fifo-row'))
        .filter(r => r.style.display !== 'none')
        .map(r => parseInt(r.getAttribute('data-report-id') || '0', 10))
    );
    const rowsToExport = fifoData
      .filter(item => visibleIds.has(parseInt(item.id || '0', 10)))
      .map(item => [
        item.id || '',
        item.reporter_name || '',
        item.student_code || '',
        item.reporter_email || '',
        item.service_name || 'Hệ thống chung',
        item.location || '',
        item.title || '',
        item.severity || '',
        item.status || '',
        Number(item.affected_count) || 1,
        item.admin_note || '',
        item.created_at || ''
      ]);

    downloadCsvFile(
      'Hang_Doi_Su_Co_FIFO_UTH_STATUS_' + new Date().toISOString().slice(0, 10) + '.csv',
      ['ID', 'Người Báo', 'Mã SV', 'Email', 'Dịch Vụ', 'Vị Trí', 'Tiêu Đề', 'Mức Độ', 'Trạng Thái', 'Số Người Ảnh Hưởng', 'Ghi Chú IT', 'Thời Gian Gửi'],
      rowsToExport
    );
  }

  function exportGroupsCsv() {
    const groupsData = <?= json_encode($groups, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
    const servicesData = <?= json_encode($services, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
    const svcCounts = {};
    servicesData.forEach(s => {
      const gid = parseInt(s.group_id || '0', 10);
      svcCounts[gid] = (svcCounts[gid] || 0) + 1;
    });
    const visibleIds = new Set(
      Array.from(document.querySelectorAll('#groupsTable tbody tr.group-row'))
        .filter(r => r.style.display !== 'none')
        .map(r => parseInt(r.getAttribute('data-group-id') || '0', 10))
    );
    const rowsToExport = groupsData
      .filter(g => visibleIds.has(parseInt(g.id || '0', 10)))
      .map(g => [
        g.id || '',
        g.name || '',
        g.description || '',
        svcCounts[parseInt(g.id || '0', 10)] || 0,
        g.sort_order ?? 0
      ]);

    downloadCsvFile(
      'Nhom_Dich_Vu_UTH_STATUS_' + new Date().toISOString().slice(0, 10) + '.csv',
      ['ID', 'Tên Phân Nhóm', 'Mô Tả', 'Số Dịch Vụ', 'Thứ Tự'],
      rowsToExport
    );
  }

  function exportStatusHistoryCsv() {
    const statusLabelMap = {
      operational: 'Hoạt động tốt',
      degraded: 'Hiệu năng giảm',
      partial_outage: 'Gián đoạn một phần',
      major_outage: 'Sự cố nghiêm trọng',
      maintenance: 'Đang bảo trì'
    };
    const histData = <?= json_encode($statusHistory, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
    const visibleIds = new Set(
      Array.from(document.querySelectorAll('#statusHistoryTable tbody tr.status-history-row'))
        .filter(r => r.style.display !== 'none')
        .map(r => parseInt(r.getAttribute('data-history-id') || '0', 10))
    );
    const rowsToExport = histData
      .filter(sh => visibleIds.has(parseInt(sh.id || '0', 10)))
      .map(sh => [
        sh.id || '',
        sh.created_at || '',
        sh.service_name || `#${sh.service_id}`,
        statusLabelMap[sh.old_status] || sh.old_status || '',
        statusLabelMap[sh.new_status] || sh.new_status || '',
        sh.reason || '',
        sh.changer_name || 'System'
      ]);

    downloadCsvFile(
      'Lich_Su_Trang_Thai_Dich_Vu_UTH_STATUS_' + new Date().toISOString().slice(0, 10) + '.csv',
      ['ID', 'Thời Gian', 'Dịch Vụ', 'Trạng Thái Cũ', 'Trạng Thái Mới', 'Lý Do', 'Người Đổi'],
      rowsToExport
    );
  }

  function openItPublishIncidentModal(btn) {
    const raw = btn.getAttribute('data-it-item');
    if (!raw) return;
    const item = JSON.parse(raw);
    document.getElementById('itPubIncAid').value = item.id || 0;
    document.getElementById('itPubIncTitle').value = item.title || '';
    document.getElementById('itPubIncMessage').value = item.content || '';
    const svcEl = document.getElementById('itPubIncService');
    if (svcEl && item.service_id) svcEl.value = String(item.service_id);
    const sevEl = document.getElementById('itPubIncSeverity');
    if (sevEl) {
      sevEl.value = item.priority === 'urgent' ? 'critical' : (item.priority === 'high' ? 'major' : 'minor');
    }
    bootstrap.Modal.getOrCreateInstance(document.getElementById('modalItPublishIncident')).show();
  }

  function openItScheduleMaintModal(btn) {
    const raw = btn.getAttribute('data-it-item');
    if (!raw) return;
    const item = JSON.parse(raw);
    const toLocalInput = (d) => new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
    const now = new Date();
    const plus2 = new Date(now.getTime() + 2 * 3600 * 1000);
    document.getElementById('itSchedMaintAid').value = item.id || 0;
    document.getElementById('itSchedMaintTitle').value = item.title || '';
    document.getElementById('itSchedMaintDesc').value = item.content || '';
    const svcEl = document.getElementById('itSchedMaintService');
    if (svcEl) svcEl.value = item.service_id ? String(item.service_id) : '';
    document.getElementById('itSchedMaintStart').value = item.scheduled_at || toLocalInput(now);
    document.getElementById('itSchedMaintEnd').value = item.expected_end || toLocalInput(plus2);
    bootstrap.Modal.getOrCreateInstance(document.getElementById('modalItScheduleMaint')).show();
  }

  // ── Theme Switcher in Admin Panel ─────────────────────────────
  (function initAdminTheme() {
    const curTheme = localStorage.getItem('utc_theme') || 'light';
    applyUtcTheme(curTheme);
    window.adminMobileNav = function(targetSelector, btn) {
      if (typeof switchAdminTab === 'function') {
        switchAdminTab(targetSelector);
      }
      document.querySelectorAll('#adminMobileBottomNav .adm-bottom-nav-item').forEach(el => {
        el.classList.toggle('active', el.getAttribute('data-adm-nav') === targetSelector);
      });
      window.scrollTo({ top: 0, behavior: 'smooth' });
    };

    document.addEventListener('DOMContentLoaded', () => {
      initAdminTabHashNavigation();
      filterAuditTable(true);
      document.querySelectorAll('#adminTabs button[data-bs-toggle="pill"]').forEach(btn => {
        btn.addEventListener('shown.bs.tab', (e) => {
          const target = e.target.getAttribute('data-bs-target');
          document.querySelectorAll('#adminMobileBottomNav .adm-bottom-nav-item').forEach(el => {
            el.classList.toggle('active', el.getAttribute('data-adm-nav') === target);
          });
        });
      });
    });
    window.addEventListener('hashchange', () => {
      if (window.location.hash) switchAdminTab(window.location.hash);
    });
  })();
  if ('serviceWorker' in navigator) {
    window.addEventListener('load', function () {
      navigator.serviceWorker.register('../sw.js', { scope: '../' }).catch(function () {});
    });
  }
  </script>
  <!-- AI Assistant Chatbot JS -->
  <script src="../assets/js/ai_chat.js?v=3.3"></script>
</body>
</html>
