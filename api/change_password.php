<?php
/**
 * UTH STATUS – API Tự Đổi Mật Khẩu Cho Tài Khoản Đang Đăng Nhập
 *
 * POST /api/change_password.php
 * Body (JSON hoặc form POST): current_password, new_password, confirm_password
 */

declare(strict_types=1);

require_once __DIR__ . '/auth_guard.php';
require_once __DIR__ . '/../config/password_policy.php';

header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'error'   => 'Phương thức yêu cầu không hợp lệ. Chỉ chấp nhận POST.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$rawBody = (string) file_get_contents('php://input');
$jsonBody = $rawBody !== '' ? json_decode($rawBody, true) : null;
$input = is_array($jsonBody) ? $jsonBody : $_POST;

$currentPassword = (string) ($input['current_password'] ?? '');
$newPassword     = (string) ($input['new_password'] ?? '');
$confirmPassword = (string) ($input['confirm_password'] ?? '');
$userId          = (int) ($_SESSION['admin_id'] ?? 0);
$username        = (string) ($_SESSION['admin_name'] ?? $_SESSION['admin_username'] ?? 'Người dùng UTH');

if ($userId <= 0) {
    http_response_code(401);
    echo json_encode([
        'success' => false,
        'error'   => 'Vui lòng đăng nhập trước khi đổi mật khẩu.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($currentPassword === '') {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error'   => 'Vui lòng nhập mật khẩu hiện tại.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$pwCheck = validateStrongPassword($newPassword);
if (!$pwCheck['ok']) {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error'   => (string) $pwCheck['error'],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($newPassword !== $confirmPassword) {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error'   => 'Xác nhận mật khẩu mới không khớp.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $pdo = Database::getInstance();

    $stmt = $pdo->prepare('SELECT password, status FROM users WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $userId]);
    $userRow = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!is_array($userRow) || ($userRow['status'] ?? 'active') === 'locked') {
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'error'   => 'Tài khoản không tồn tại hoặc đang bị khóa.',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $currentHash = (string) ($userRow['password'] ?? '');
    if ($currentHash === '' || !password_verify($currentPassword, $currentHash)) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error'   => 'Mật khẩu hiện tại không chính xác.',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (password_verify($newPassword, $currentHash)) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error'   => 'Mật khẩu mới phải khác mật khẩu hiện tại.',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
    $upd = $pdo->prepare('UPDATE users SET password = :pw, remember_token = NULL, updated_at = NOW() WHERE id = :id');
    $upd->execute([
        ':pw' => $newHash,
        ':id' => $userId,
    ]);

    if (!empty($_COOKIE['status_admin_remember'])) {
        setcookie('status_admin_remember', '', [
            'expires'  => time() - 3600,
            'path'     => '/',
            'secure'   => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                || (int) ($_SERVER['SERVER_PORT'] ?? 80) === 443,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    try {
        $ip = function_exists('getClientIpAddress') ? getClientIpAddress() : ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
        $log = $pdo->prepare(
            'INSERT INTO activity_logs (user_id, username, action, target_type, target_id, details, ip_address, created_at)
             VALUES (:uid, :uname, "change_own_password", "user", :tid, :details, :ip, NOW())'
        );
        $log->execute([
            ':uid'     => $userId,
            ':uname'   => $username,
            ':tid'     => $userId,
            ':details' => 'Người dùng tự đổi mật khẩu đăng nhập thành công',
            ':ip'      => $ip,
        ]);
    } catch (Throwable $logErr) {
        error_log('[Change Password Audit Log Error] ' . $logErr->getMessage());
    }

    echo json_encode([
        'success' => true,
        'message' => 'Đổi mật khẩu thành công!',
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('[Change Password API Error] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error'   => 'Không thể cập nhật mật khẩu lúc này. Vui lòng thử lại sau.',
    ], JSON_UNESCAPED_UNICODE);
}
