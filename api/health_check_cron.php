<?php
/**
 * UTH STATUS – Endpoint Tự Động Health Check Định Kỳ (Dành cho Cron / GitHub Actions)
 * GET/POST /api/health_check_cron.php (Header: X-Cron-Token hoặc ?token=...)
 *
 * Cơ chế chống báo giả: chỉ tự động đổi trạng thái dịch vụ sang lỗi khi
 * lỗi liên tiếp >= 2 chu kỳ kiểm tra.
 * Bảo mật mặc định: nếu chưa đặt biến môi trường `CRON_TOKEN`, trả HTTP 503.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=UTF-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/maintenance_lock.php';
require_once __DIR__ . '/health_check_runner.php';

$expectedToken = trim((string) (getenv('CRON_TOKEN') ?: getenv('UTH_CRON_TOKEN') ?: ''));
if ($expectedToken === '') {
    http_response_code(503);
    echo json_encode([
        'success' => false,
        'error'   => 'Chưa cấu hình biến môi trường CRON_TOKEN trên máy chủ.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$providedToken = trim((string) ($_SERVER['HTTP_X_CRON_TOKEN'] ?? $_GET['token'] ?? ''));
if ($providedToken === '' || !hash_equals($expectedToken, $providedToken)) {
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'error'   => 'Mã xác thực CRON_TOKEN không hợp lệ.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $pdo = Database::getInstance();
    ensureSiteSettingsTable($pdo);

    $probe = runHealthChecks($pdo, null, false, null);
    $key = 'health_check_fail_streaks';
    $raw = $pdo->prepare('SELECT setting_value FROM site_settings WHERE setting_key = :k LIMIT 1');
    $raw->execute([':k' => $key]);
    $streaks = json_decode((string) ($raw->fetchColumn() ?: '{}'), true);
    if (!is_array($streaks)) {
        $streaks = [];
    }

    $appliedChanges = [];
    foreach ($probe['results'] as &$res) {
        if (in_array($res['check_status'] ?? '', ['skipped', 'invalid_url'], true)) {
            continue;
        }
        $sidKey = (string) (int) $res['service_id'];
        if (!empty($res['is_healthy'])) {
            $streaks[$sidKey] = 0;
            $observed = 'operational';
            $shouldApply = ($res['current_status'] ?? '') !== 'operational';
        } else {
            $streaks[$sidKey] = (int) ($streaks[$sidKey] ?? 0) + 1;
            $observed = (string) ($res['suggested_status'] ?? 'degraded');
            // Chống báo giả: chỉ tự đổi sang lỗi khi >= 2 lần thất bại liên tiếp
            $shouldApply = ($streaks[$sidKey] >= 2);
        }

        $res['consecutive_failures'] = (int) ($streaks[$sidKey] ?? 0);
        if ($shouldApply) {
            $reason = !empty($res['is_healthy'])
                ? "Auto Health Check xác nhận đã phục hồi ({$res['probe_method']}, HTTP {$res['http_code']})"
                : "Auto Health Check lỗi liên tiếp {$res['consecutive_failures']} lần ({$res['probe_method']}, HTTP {$res['http_code']})";
            $chg = reconcileServiceStatus($pdo, (int) $res['service_id'], null, $reason, $observed);
            if ($chg !== null) {
                $appliedChanges[] = [
                    'service_id' => (int) $res['service_id'],
                    'name'       => (string) $res['name'],
                    'old_status' => $chg['old_status'],
                    'new_status' => $chg['new_status'],
                ];
            }
        }
    }
    unset($res);

    $save = $pdo->prepare(
        'INSERT INTO site_settings (setting_key, setting_value, updated_at)
         VALUES (:k, :v, NOW())
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()'
    );
    $save->execute([
        ':k' => $key,
        ':v' => json_encode($streaks, JSON_UNESCAPED_UNICODE),
    ]);

    echo json_encode([
        'success'         => true,
        'checked_count'   => $probe['checked_count'],
        'applied_changes' => $appliedChanges,
        'timestamp'       => date('c'),
        'results'         => $probe['results'],
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
} catch (Throwable $e) {
    error_log('[Health Check Cron Error] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error'   => 'Lỗi khi chạy Health Check định kỳ.',
    ], JSON_UNESCAPED_UNICODE);
}
