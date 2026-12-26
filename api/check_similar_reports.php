<?php
/**
 * UTH STATUS – API Kiểm Tra Sự Cố Đang Mở & Báo Cáo Trùng Lặp Trước Khi Gửi
 * GET /api/check_similar_reports.php?service_id=5&title=...
 */

declare(strict_types=1);
require_once __DIR__ . '/auth_guard.php';

header('Content-Type: application/json; charset=UTF-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/incident_dedup.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'error'   => 'Phương thức không được hỗ trợ (chỉ chấp nhận GET).',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $pdo = Database::getInstance();

    $rawSvc = trim((string) ($_GET['service_id'] ?? ''));
    $serviceId = ($rawSvc !== '' && ctype_digit($rawSvc) && (int) $rawSvc > 0) ? (int) $rawSvc : null;
    $title = trim((string) ($_GET['title'] ?? ''));

    // Xác định email hiện tại để đánh dấu nút "Đã báo cùng" chính xác
    $currentEmail = '';
    if (!empty($_SESSION['admin_id'])) {
        $uStmt = $pdo->prepare('SELECT email FROM users WHERE id = :id LIMIT 1');
        $uStmt->execute([':id' => (int) $_SESSION['admin_id']]);
        $currentEmail = trim((string) ($uStmt->fetchColumn() ?: ''));
    }
    if ($currentEmail === '' && !empty($_GET['email'])) {
        $cand = trim((string) $_GET['email']);
        if (filter_var($cand, FILTER_VALIDATE_EMAIL)) {
            $currentEmail = $cand;
        }
    }

    $activeIncidents = findActiveOfficialIncidentsForService($pdo, $serviceId);
    $similarReports = findSimilarOpenReports($pdo, $serviceId, $title, $currentEmail, INCIDENT_DEDUP_WINDOW_HOURS, 5);

    echo json_encode([
        'success'          => true,
        'service_id'       => $serviceId,
        'active_incidents' => $activeIncidents,
        'similar_reports'  => $similarReports,
        'window_hours'     => INCIDENT_DEDUP_WINDOW_HOURS,
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('[Check Similar Reports Error] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error'   => 'Không thể kiểm tra báo cáo tương tự lúc này.',
    ], JSON_UNESCAPED_UNICODE);
}
