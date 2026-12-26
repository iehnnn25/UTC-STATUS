<?php
/**
 * UTH STATUS – Quản Lý Trạng Thái Khóa Trang Web Khi Bảo Trì
 * File: config/maintenance_lock.php
 */

declare(strict_types=1);

const SITE_MAINTENANCE_LOCK_KEY = 'maintenance_lock_config';

/**
 * Đảm bảo bảng `site_settings` tồn tại mà không gây implicit commit trong transaction kiểm thử.
 */
function ensureSiteSettingsTable(PDO $pdo): bool
{
    static $ensured = false;
    if ($ensured) {
        return true;
    }

    try {
        $chk = $pdo->query(
            "SELECT 1 FROM information_schema.tables
             WHERE table_schema = DATABASE() AND table_name = 'site_settings' LIMIT 1"
        );
        if ($chk && $chk->fetchColumn() !== false) {
            $ensured = true;
            return true;
        }

        if ($pdo->inTransaction()) {
            return false;
        }

        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `site_settings` (
                `setting_key`   VARCHAR(80)  NOT NULL,
                `setting_value` TEXT         DEFAULT NULL,
                `updated_by`    INT UNSIGNED DEFAULT NULL,
                `updated_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`setting_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $ensured = true;
        return true;
    } catch (Throwable $e) {
        error_log('[Maintenance Lock Schema Error] ' . $e->getMessage());
        return false;
    }
}

/**
 * Chuẩn hóa chuỗi ngày giờ từ form HTML datetime-local hoặc CSDL sang 'Y-m-d H:i:s'.
 */
function normalizePortalMaintenanceDatetime(?string $raw): ?string
{
    $trimmed = trim((string) ($raw ?? ''));
    if ($trimmed === '') {
        return null;
    }
    $ts = strtotime($trimmed);
    return $ts !== false ? date('Y-m-d H:i:s', $ts) : null;
}

/**
 * Giá trị mặc định khi chưa cấu hình khóa bảo trì riêng cho cổng web UTH STATUS.
 *
 * @return array{
 *   manual_lock:bool,
 *   auto_lock_on_in_progress:bool,
 *   maintenance_id:?int,
 *   scheduled_start:?string,
 *   scheduled_end:?string,
 *   custom_message:string,
 *   updated_by:?int,
 *   updated_at:?string
 * }
 */
function defaultMaintenanceLockSettings(): array
{
    return [
        'manual_lock'              => false,
        'auto_lock_on_in_progress' => false,
        'maintenance_id'           => null,
        'scheduled_start'          => null,
        'scheduled_end'            => null,
        'custom_message'           => '',
        'updated_by'               => null,
        'updated_at'               => null,
    ];
}

/**
 * Đọc cấu hình khóa bảo trì riêng của cổng web UTH STATUS từ bảng `site_settings`.
 *
 * @return array{
 *   manual_lock:bool,
 *   auto_lock_on_in_progress:bool,
 *   maintenance_id:?int,
 *   scheduled_start:?string,
 *   scheduled_end:?string,
 *   custom_message:string,
 *   updated_by:?int,
 *   updated_at:?string
 * }
 */
function getMaintenanceLockSettings(PDO $pdo): array
{
    $defaults = defaultMaintenanceLockSettings();
    if (!ensureSiteSettingsTable($pdo)) {
        return $defaults;
    }

    try {
        $stmt = $pdo->prepare(
            'SELECT setting_value, updated_by, updated_at
             FROM site_settings
             WHERE setting_key = :k
             LIMIT 1'
        );
        $stmt->execute([':k' => SITE_MAINTENANCE_LOCK_KEY]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return $defaults;
        }

        $decoded = is_string($row['setting_value']) ? json_decode($row['setting_value'], true) : [];
        if (!is_array($decoded)) {
            $decoded = [];
        }

        $schedStart = normalizePortalMaintenanceDatetime(isset($decoded['scheduled_start']) ? (string) $decoded['scheduled_start'] : null);
        $schedEnd   = normalizePortalMaintenanceDatetime(isset($decoded['scheduled_end']) ? (string) $decoded['scheduled_end'] : null);

        return [
            'manual_lock'              => !empty($decoded['manual_lock']),
            'auto_lock_on_in_progress' => false,
            'maintenance_id'           => null,
            'scheduled_start'          => $schedStart,
            'scheduled_end'            => $schedEnd,
            'custom_message'           => trim((string) ($decoded['custom_message'] ?? '')),
            'updated_by'               => $row['updated_by'] !== null ? (int) $row['updated_by'] : null,
            'updated_at'               => $row['updated_at'] !== null ? (string) $row['updated_at'] : null,
        ];
    } catch (Throwable $e) {
        error_log('[Maintenance Lock Read Error] ' . $e->getMessage());
        return $defaults;
    }
}

/**
 * Lưu cấu hình khóa bảo trì riêng cho cổng web UTH STATUS vào `site_settings`.
 * Không còn tự khóa cổng web theo lịch bảo trì của các dịch vụ CNTT khác.
 *
 * @param array{
 *   manual_lock?:bool,
 *   auto_lock_on_in_progress?:bool,
 *   maintenance_id?:?int,
 *   scheduled_start?:?string,
 *   scheduled_end?:?string,
 *   custom_message?:string
 * } $settings
 */
function saveMaintenanceLockSettings(PDO $pdo, array $settings, ?int $adminId = null): void
{
    if (!ensureSiteSettingsTable($pdo)) {
        throw new RuntimeException('Không thể khởi tạo bảng cấu hình site_settings.');
    }

    $schedStart = normalizePortalMaintenanceDatetime(isset($settings['scheduled_start']) ? (string) $settings['scheduled_start'] : null);
    $schedEnd   = normalizePortalMaintenanceDatetime(isset($settings['scheduled_end']) ? (string) $settings['scheduled_end'] : null);
    $customMsg  = trim((string) ($settings['custom_message'] ?? ''));
    if (mb_strlen($customMsg) > 500) {
        $customMsg = mb_substr($customMsg, 0, 500);
    }

    $payload = json_encode([
        'manual_lock'              => !empty($settings['manual_lock']),
        'auto_lock_on_in_progress' => false,
        'maintenance_id'           => null,
        'scheduled_start'          => $schedStart,
        'scheduled_end'            => $schedEnd,
        'custom_message'           => $customMsg,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    if ($payload === false) {
        throw new RuntimeException('Không thể mã hóa cấu hình khóa bảo trì.');
    }

    $stmt = $pdo->prepare(
        'INSERT INTO site_settings (setting_key, setting_value, updated_by, updated_at)
         VALUES (:k, :v, :ub, NOW())
         ON DUPLICATE KEY UPDATE
           setting_value = VALUES(setting_value),
           updated_by    = VALUES(updated_by),
           updated_at    = NOW()'
    );
    $stmt->execute([
        ':k'  => SITE_MAINTENANCE_LOCK_KEY,
        ':v'  => $payload,
        ':ub' => $adminId,
    ]);
}

/**
 * Tự động mở khóa và xóa lịch hẹn bảo trì riêng của cổng UTH STATUS khi đã quá `scheduled_end`.
 */
function syncPortalMaintenanceLockSchedule(PDO $pdo, ?string $nowStr = null): bool
{
    $now = $nowStr !== null && trim($nowStr) !== '' ? trim($nowStr) : date('Y-m-d H:i:s');
    $settings = getMaintenanceLockSettings($pdo);
    $schedEnd = $settings['scheduled_end'];

    if ($schedEnd !== null && $schedEnd <= $now) {
        saveMaintenanceLockSettings($pdo, [
            'manual_lock'     => false,
            'scheduled_start' => null,
            'scheduled_end'   => null,
            'custom_message'  => $settings['custom_message'],
        ], null);

        try {
            $pdo->prepare(
                'INSERT INTO activity_logs (user_id, username, action, target_type, target_id, details, ip_address, created_at)
                 VALUES (NULL, "SystemScheduler", "auto_portal_maintenance_unlock", "site_settings", NULL, :det, "127.0.0.1", :now_log)'
            )->execute([
                ':det'     => "Tự động mở khóa trang web UTH STATUS vì lịch bảo trì cổng đã hết hạn ({$schedEnd}).",
                ':now_log' => $now,
            ]);
        } catch (Throwable $logErr) {
            error_log('[Auto Portal Maintenance Unlock Log Error] ' . $logErr->getMessage());
        }
        return true;
    }

    return false;
}

/**
 * Lấy thông tin chi tiết 1 kế hoạch bảo trì kèm danh sách dịch vụ ảnh hưởng.
 *
 * @return ?array<string, mixed>
 */
function fetchMaintenanceDetailForLock(PDO $pdo, ?int $maintenanceId): ?array
{
    if ($maintenanceId !== null && $maintenanceId > 0) {
        $stmt = $pdo->prepare(
            "SELECT m.id, m.title, m.description, m.status, m.scheduled_at, m.expected_end,
                    GROUP_CONCAT(s.name ORDER BY s.sort_order ASC, s.id ASC SEPARATOR ', ') AS affected_services
             FROM maintenances m
             LEFT JOIN maintenance_services ms ON ms.maintenance_id = m.id
             LEFT JOIN services s ON s.id = ms.service_id
             WHERE m.id = :id
             GROUP BY m.id
             LIMIT 1"
        );
        $stmt->execute([':id' => $maintenanceId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            return $row;
        }
    }

    $inProgStmt = $pdo->query(
        "SELECT m.id, m.title, m.description, m.status, m.scheduled_at, m.expected_end,
                GROUP_CONCAT(s.name ORDER BY s.sort_order ASC, s.id ASC SEPARATOR ', ') AS affected_services
         FROM maintenances m
         LEFT JOIN maintenance_services ms ON ms.maintenance_id = m.id
         LEFT JOIN services s ON s.id = ms.service_id
         WHERE m.status = 'in_progress'
         GROUP BY m.id
         ORDER BY m.scheduled_at DESC, m.id DESC
         LIMIT 1"
    );
    $inProgRow = $inProgStmt ? $inProgStmt->fetch(PDO::FETCH_ASSOC) : false;
    if (is_array($inProgRow)) {
        return $inProgRow;
    }

    $schedStmt = $pdo->query(
        "SELECT m.id, m.title, m.description, m.status, m.scheduled_at, m.expected_end,
                GROUP_CONCAT(s.name ORDER BY s.sort_order ASC, s.id ASC SEPARATOR ', ') AS affected_services
         FROM maintenances m
         LEFT JOIN maintenance_services ms ON ms.maintenance_id = m.id
         LEFT JOIN services s ON s.id = ms.service_id
         WHERE m.status = 'scheduled'
         GROUP BY m.id
         ORDER BY m.scheduled_at ASC, m.id DESC
         LIMIT 1"
    );
    $schedRow = $schedStmt ? $schedStmt->fetch(PDO::FETCH_ASSOC) : false;
    return is_array($schedRow) ? $schedRow : null;
}

/**
 * Xác định trạng thái khóa bảo trì hiện hành của chính cổng web UTH STATUS.
 * Độc lập hoàn toàn với lịch thông báo bảo trì các dịch vụ CNTT khác của trường.
 *
 * @return array{
 *   locked:bool,
 *   reason:string,
 *   manual_lock:bool,
 *   auto_lock_on_in_progress:bool,
 *   in_progress_count:int,
 *   maintenance_id:?int,
 *   maintenance:?array<string, mixed>,
 *   scheduled_start:?string,
 *   scheduled_end:?string,
 *   scheduled_active:bool,
 *   scheduled_upcoming:bool,
 *   headline:string,
 *   message:string,
 *   custom_message:string,
 *   expected_end:?string,
 *   updated_at:?string
 * }
 */
function getActiveMaintenanceLockState(PDO $pdo): array
{
    static $inSync = false;
    if (!$inSync) {
        $inSync = true;
        try {
            syncPortalMaintenanceLockSchedule($pdo);
            if (is_file(__DIR__ . '/service_status.php')) {
                require_once __DIR__ . '/service_status.php';
                if (function_exists('syncScheduledMaintenanceStatuses')) {
                    syncScheduledMaintenanceStatuses($pdo);
                }
            }
        } catch (Throwable $e) {
            error_log('[Maintenance Lock Auto-Sync Error] ' . $e->getMessage());
        } finally {
            $inSync = false;
        }
    }

    $settings = getMaintenanceLockSettings($pdo);
    $now = date('Y-m-d H:i:s');
    $schedStart = $settings['scheduled_start'];
    $schedEnd   = $settings['scheduled_end'];

    $manualLock        = (bool) $settings['manual_lock'];
    $scheduledActive   = $schedStart !== null && $schedStart <= $now && ($schedEnd === null || $now < $schedEnd);
    $scheduledUpcoming = $schedStart !== null && $now < $schedStart;
    $locked            = $manualLock || $scheduledActive;
    $reason            = $manualLock ? 'manual' : ($scheduledActive ? 'scheduled_portal' : 'none');

    $customMsg = $settings['custom_message'];
    $message   = $customMsg !== ''
        ? $customMsg
        : 'Cổng thông tin trạng thái UTH STATUS đang được bảo trì, nâng cấp hệ thống. Đường dẫn tạm thời được khóa và sẽ tự mở lại ngay khi hoàn tất.';

    return [
        'locked'                   => $locked,
        'reason'                   => $reason,
        'manual_lock'              => $manualLock,
        'auto_lock_on_in_progress' => false,
        'in_progress_count'        => 0,
        'maintenance_id'           => null,
        'maintenance'              => null,
        'scheduled_start'          => $schedStart,
        'scheduled_end'            => $schedEnd,
        'scheduled_active'         => $scheduledActive,
        'scheduled_upcoming'       => $scheduledUpcoming,
        'headline'                 => 'Trang web UTH STATUS hiện đang tạm khóa để bảo trì',
        'message'                  => $message,
        'custom_message'           => $customMsg,
        'expected_end'             => $schedEnd,
        'updated_at'               => $settings['updated_at'],
    ];
}

/**
 * Hiển thị trang thông báo bảo trì hệ thống (HTTP 503) và kết thúc thực thi.
 *
 * @param array<string, mixed> $lockState
 */
function renderMaintenanceLockPage(
    array $lockState,
    string $assetPrefix = '',
    string $adminLoginUrl = 'admin/login.php?admin_access=1'
): never {
    http_response_code(503);
    header('Retry-After: 1800');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Content-Type: text/html; charset=UTF-8');

    $headline = htmlspecialchars((string) ($lockState['headline'] ?? 'Trang web UTH STATUS hiện đang tạm khóa để bảo trì'), ENT_QUOTES, 'UTF-8');
    $message  = htmlspecialchars((string) ($lockState['message'] ?? ''), ENT_QUOTES, 'UTF-8');

    $schedRaw = !empty($lockState['scheduled_start']) ? (string) $lockState['scheduled_start'] : '';
    $endRaw   = !empty($lockState['scheduled_end'])
        ? (string) $lockState['scheduled_end']
        : (!empty($lockState['expected_end']) ? (string) $lockState['expected_end'] : '');
    $schedFmt = $schedRaw !== '' && strtotime($schedRaw) !== false ? date('d/m/Y H:i', strtotime($schedRaw)) : '';
    $endFmt   = $endRaw !== '' && strtotime($endRaw) !== false ? date('d/m/Y H:i', strtotime($endRaw)) : '';
    $endIso   = $endRaw !== '' && strtotime($endRaw) !== false ? date('c', strtotime($endRaw)) : '';

    $logoUrl    = htmlspecialchars($assetPrefix . 'assets/img/uth-status-logo.svg?v=2', ENT_QUOTES, 'UTF-8');
    $faviconUrl = htmlspecialchars($assetPrefix . 'favicon.ico', ENT_QUOTES, 'UTF-8');

    echo <<<HTML
<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover" />
  <meta name="theme-color" content="#0F6E66" />
  <title>Đang Bảo Trì Hệ Thống – UTH STATUS</title>
  <link rel="icon" type="image/x-icon" href="{$faviconUrl}" />
  <style>
    :root {
      --uth-teal: #00696b;
      --uth-teal-dark: #004f52;
      --uth-amber: #d97706;
      --uth-amber-bg: #fef3c7;
      --uth-bg: #f1f5f9;
      --uth-border: #e2e8f0;
      --uth-text: #0f172a;
      --uth-muted: #475569;
    }
    * { box-sizing: border-box; }
    body {
      margin: 0;
      min-height: 100vh;
      display: flex;
      align-items: center;
      justify-content: center;
      padding: 24px;
      font-family: 'Segoe UI', system-ui, -apple-system, BlinkMacSystemFont, sans-serif;
      color: var(--uth-text);
      background:
        radial-gradient(circle at top right, rgba(0, 105, 107, 0.14), transparent 45%),
        radial-gradient(circle at bottom left, rgba(217, 119, 6, 0.12), transparent 40%),
        var(--uth-bg);
    }
    .maint-card {
      width: 100%;
      max-width: 640px;
      background: #ffffff;
      border: 1px solid var(--uth-border);
      border-top: 5px solid var(--uth-teal);
      border-radius: 18px;
      box-shadow: 0 24px 60px -15px rgba(15, 23, 42, 0.14);
      padding: 34px 32px 26px;
    }
    .brand-row {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 16px;
      margin-bottom: 22px;
      flex-wrap: wrap;
    }
    .brand-left {
      display: flex;
      align-items: center;
      gap: 12px;
    }
    .brand-left img {
      height: 36px;
      width: auto;
      border-radius: 6px;
    }
    .brand-name {
      font-size: 16px;
      font-weight: 800;
      letter-spacing: 0.3px;
      color: var(--uth-teal);
    }
    .brand-sub {
      font-size: 12px;
      color: var(--uth-muted);
    }
    .status-badge {
      display: inline-flex;
      align-items: center;
      gap: 8px;
      padding: 6px 14px;
      border-radius: 999px;
      font-size: 12px;
      font-weight: 700;
      letter-spacing: 0.4px;
      color: #92400e;
      background: var(--uth-amber-bg);
      border: 1px solid #fcd34d;
    }
    .status-dot {
      width: 8px;
      height: 8px;
      border-radius: 50%;
      background: var(--uth-amber);
    }
    h1 {
      margin: 0 0 12px;
      font-size: 24px;
      line-height: 1.3;
      color: var(--uth-text);
    }
    .lead {
      margin: 0 0 22px;
      font-size: 15px;
      line-height: 1.65;
      color: var(--uth-muted);
    }
    .detail-box {
      background: #f8fafc;
      border: 1px solid var(--uth-border);
      border-radius: 12px;
      padding: 16px 18px;
      margin-bottom: 22px;
    }
    .detail-title {
      font-size: 15px;
      font-weight: 700;
      color: var(--uth-text);
      margin-bottom: 10px;
    }
    .detail-grid {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
      gap: 10px 16px;
      font-size: 13px;
      color: var(--uth-muted);
    }
    .detail-item strong {
      display: block;
      font-size: 11px;
      text-transform: uppercase;
      letter-spacing: 0.5px;
      color: #64748b;
      margin-bottom: 2px;
    }
    .countdown-pill {
      display: inline-block;
      margin-top: 12px;
      padding: 6px 12px;
      border-radius: 8px;
      background: #ecfeff;
      border: 1px solid #a5f3fc;
      color: var(--uth-teal-dark);
      font-size: 13px;
      font-weight: 600;
    }
    .actions-row {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 12px;
      flex-wrap: wrap;
      padding-top: 16px;
      border-top: 1px solid var(--uth-border);
    }
    .btn-refresh {
      border: 0;
      background: var(--uth-teal);
      color: #ffffff;
      font-size: 14px;
      font-weight: 600;
      padding: 10px 18px;
      border-radius: 10px;
      cursor: pointer;
    }
    .btn-refresh:hover {
      background: var(--uth-teal-dark);
    }
  </style>
</head>
<body>
  <main class="maint-card">
    <div class="brand-row">
      <div class="brand-left">
        <div style="display:flex;flex-direction:column;gap:2px;">
          <img src="{$logoUrl}" alt="UTH STATUS" style="height:30px;width:auto;display:block;" onerror="this.style.display='none'" />
          <div class="brand-sub">Hệ thống Giám sát Dịch vụ CNTT</div>
        </div>
      </div>
      <div class="status-badge">
        <span class="status-dot"></span>
        <span>ĐANG BẢO TRÌ HỆ THỐNG</span>
      </div>
    </div>

    <h1>{$headline}</h1>
    <p class="lead">{$message}</p>
HTML;

    if ($schedFmt !== '' || $endFmt !== '') {
        echo '<section class="detail-box">';
        echo '<div class="detail-title">Lịch bảo trì cổng thông tin UTH STATUS</div>';
        echo '<div class="detail-grid">';
        echo '<div class="detail-item"><strong>Phạm vi bảo trì</strong><span>Cổng trạng thái UTH STATUS</span></div>';
        if ($schedFmt !== '') {
            echo '<div class="detail-item"><strong>Thời gian bắt đầu</strong><span>' . htmlspecialchars($schedFmt, ENT_QUOTES, 'UTF-8') . '</span></div>';
        }
        if ($endFmt !== '') {
            echo '<div class="detail-item"><strong>Dự kiến hoàn thành</strong><span>' . htmlspecialchars($endFmt, ENT_QUOTES, 'UTF-8') . '</span></div>';
        }
        echo '</div>';
        if ($endIso !== '') {
            echo '<div class="countdown-pill" id="maintCountdown" data-end="' . htmlspecialchars($endIso, ENT_QUOTES, 'UTF-8') . '">Đang tính thời gian dự kiến mở lại...</div>';
        }
        echo '</section>';
    }

    echo <<<HTML
    <div class="actions-row">
      <button type="button" class="btn-refresh" onclick="window.location.reload()">Tải lại trang</button>
    </div>
  </main>
  <script>
    (function () {
      var el = document.getElementById('maintCountdown');
      if (!el) return;
      var targetMs = Date.parse(el.getAttribute('data-end') || '');
      if (!targetMs || isNaN(targetMs)) {
        el.style.display = 'none';
        return;
      }
      function tick() {
        var diff = Math.floor((targetMs - Date.now()) / 1000);
        if (diff <= 0) {
          el.textContent = 'Đã đến thời điểm dự kiến hoàn tất — bạn có thể nhấn Tải lại trang để kiểm tra.';
          return;
        }
        var hrs = Math.floor(diff / 3600);
        var mins = Math.floor((diff % 3600) / 60);
        var secs = diff % 60;
        el.textContent = 'Thời gian dự kiến còn lại: ' + hrs + ' giờ ' + mins + ' phút ' + secs + ' giây';
      }
      tick();
      setInterval(tick, 1000);
    })();
  </script>
</body>
</html>
HTML;
    exit;
}

/**
 * Kiểm tra và chặn yêu cầu API JSON (HTTP 503) khi hệ thống đang bật khóa bảo trì đối với non-Admin.
 */
function enforceApiMaintenanceLock(PDO $pdo): void
{
    $lockState = getActiveMaintenanceLockState($pdo);
    if (!empty($lockState['locked']) && (($_SESSION['admin_role'] ?? '') !== 'admin')) {
        http_response_code(503);
        header('Retry-After: 1800');
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode([
            'success'        => false,
            'status'         => 'maintenance',
            'code'           => 503,
            'locked'         => true,
            'headline'       => $lockState['headline'] ?? 'Trang web UTH STATUS hiện đang tạm khóa để bảo trì',
            'detail_message' => $lockState['message'] ?? '',
            'expected_end'   => $lockState['expected_end'] ?? null,
            'maintenance'    => null,
            'message'        => 'Hệ thống đang được bảo trì. Vui lòng quay lại sau.',
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        exit;
    }
}
