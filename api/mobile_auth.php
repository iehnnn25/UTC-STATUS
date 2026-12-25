<?php
/**
 * UTH STATUS – Mobile Native REST Auth & Public Context Endpoint
 * File: api/mobile_auth.php
 *
 * Endpoints:
 *   GET  ?action=public_info          -> Lịch bảo trì, sự cố công khai & trạng thái khóa bảo trì
 *   GET  ?action=me                   -> Thông tin user hiện tại (Bearer token / Session)
 *   POST action=login                 -> Đăng nhập trả về Bearer Token + thông tin user
 *   POST action=register_request_otp  -> Validate & gửi OTP đăng ký email @ut.edu.vn
 *   POST action=register_verify_otp   -> Xác thực OTP tạo tài khoản SV (hạn 6 năm) & cấp Token
 *   POST action=forgot_request_otp    -> Gửi OTP đặt lại mật khẩu
 *   POST action=forgot_verify_otp     -> Xác thực OTP & đổi mật khẩu mới
 *   POST action=logout                -> Thu hồi Bearer Token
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
require_once __DIR__ . '/../config/login_rate_limit.php';
require_once __DIR__ . '/../config/smtp_mailer.php';
require_once __DIR__ . '/../config/auth_otp.php';
require_once __DIR__ . '/../config/student_email.php';
require_once __DIR__ . '/../config/maintenance_lock.php';
require_once __DIR__ . '/../config/account_expiry.php';
require_once __DIR__ . '/../config/mobile_auth.php';
require_once __DIR__ . '/../config/service_status.php';
require_once __DIR__ . '/../config/password_policy.php';

function mobileAuthJson(int $code, array $payload): never
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

function logMobileAuthAction(PDO $pdo, ?int $userId, string $username, string $action, string $details): void
{
    try {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        $stmt = $pdo->prepare(
            'INSERT INTO activity_logs (user_id, username, action, target_type, target_id, details, ip_address, created_at)
             VALUES (:uid, :uname, :action, "auth", :tid, :details, :ip, NOW())'
        );
        $stmt->execute([
            ':uid'     => $userId,
            ':uname'   => mb_substr($username !== '' ? $username : 'MobileUser', 0, 80),
            ':action'  => $action,
            ':tid'     => $userId,
            ':details' => $details,
            ':ip'      => substr((string) $ip, 0, 45),
        ]);
    } catch (Throwable $e) {
        error_log('[Mobile Auth Log Error] ' . $e->getMessage());
    }
}

$rawInput = file_get_contents('php://input');
$jsonBody = is_string($rawInput) && $rawInput !== '' ? json_decode($rawInput, true) : null;
$body     = is_array($jsonBody) ? $jsonBody : $_POST;

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$action = trim((string) ($_GET['action'] ?? ($body['action'] ?? '')));

try {
    $pdo = Database::getInstance();
    $pdo->exec('SET NAMES utf8mb4');
    purgeExpiredStudentAccounts($pdo);

    if ($method === 'GET') {
        if ($action === 'public_info' || $action === '') {
            $lockState = getActiveMaintenanceLockState($pdo);
            $metrics   = getSystemMetrics($pdo);

            $upcomingMaintenances = array_slice($metrics['active_maintenances'] ?? [], 0, 5);
            $activeIncidents      = array_slice($metrics['active_incidents'] ?? [], 0, 5);

            mobileAuthJson(200, [
                'success'          => true,
                'maintenance_lock' => [
                    'locked'                   => !empty($lockState['locked']),
                    'reason'                   => (string) ($lockState['reason'] ?? 'none'),
                    'manual_lock'              => !empty($lockState['manual_lock']),
                    'auto_lock_on_in_progress' => !empty($lockState['auto_lock_on_in_progress']),
                    'headline'                 => (string) ($lockState['headline'] ?? ''),
                    'message'                  => (string) ($lockState['message'] ?? ''),
                    'expected_end'             => $lockState['expected_end'] ?? null,
                    'maintenance'              => $lockState['maintenance'] ?? null,
                ],
                'upcoming_maintenances' => array_values($upcomingMaintenances),
                'active_incidents'      => array_values($activeIncidents),
                'server_time'           => date('H:i - d/m/Y'),
            ]);
        }

        if ($action === 'me') {
            $authUser = authenticateBearerToken($pdo);
            if ($authUser === null && !empty($_SESSION['admin_id'])) {
                $stmtMe = $pdo->prepare('SELECT id, username, full_name, email, role, status, expires_at FROM users WHERE id = :id LIMIT 1');
                $stmtMe->execute([':id' => (int) $_SESSION['admin_id']]);
                $meRow = $stmtMe->fetch(PDO::FETCH_ASSOC);
                if ($meRow && ($meRow['status'] ?? 'active') === 'active') {
                    $authUser = [
                        'id'         => (int) $meRow['id'],
                        'username'   => (string) $meRow['username'],
                        'full_name'  => (string) ($meRow['full_name'] ?? ''),
                        'email'      => (string) $meRow['email'],
                        'role'       => (string) $meRow['role'],
                        'status'     => (string) ($meRow['status'] ?? 'active'),
                        'expires_at' => $meRow['expires_at'] !== null ? (string) $meRow['expires_at'] : null,
                    ];
                }
            }

            if ($authUser === null) {
                mobileAuthJson(401, [
                    'success' => false,
                    'error'   => 'Phiên đăng nhập đã hết hạn hoặc chưa đăng nhập.',
                ]);
            }

            $lockState = getActiveMaintenanceLockState($pdo);
            if (!empty($lockState['locked']) && ($authUser['role'] ?? '') !== 'admin') {
                mobileAuthJson(503, [
                    'success'        => false,
                    'status'         => 'maintenance',
                    'code'           => 503,
                    'locked'         => true,
                    'headline'       => $lockState['headline'] ?? 'Trang web hiện đang tạm khóa để bảo trì hệ thống',
                    'detail_message' => $lockState['message'] ?? '',
                    'expected_end'   => $lockState['expected_end'] ?? null,
                    'maintenance'    => $lockState['maintenance'] ?? null,
                    'message'        => 'Hệ thống đang được bảo trì. Vui lòng quay lại sau.',
                ]);
            }

            mobileAuthJson(200, [
                'success' => true,
                'user'    => $authUser,
            ]);
        }

        mobileAuthJson(400, ['success' => false, 'error' => 'Hành động GET không hợp lệ.']);
    }

    if ($method !== 'POST') {
        mobileAuthJson(405, ['success' => false, 'error' => 'Phương thức không được hỗ trợ.']);
    }

    $clientIp  = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    $lockState = getActiveMaintenanceLockState($pdo);

    if ($action === 'login') {
        $account    = trim((string) ($body['account'] ?? ''));
        $password   = (string) ($body['password'] ?? '');
        $deviceName = trim((string) ($body['device_name'] ?? 'UTH Android App'));

        if ($account === '' || $password === '') {
            mobileAuthJson(422, ['success' => false, 'error' => 'Vui lòng nhập đầy đủ Tên đăng nhập (hoặc Email) và Mật khẩu.']);
        }

        $lockoutSeconds = getLoginLockoutSeconds($pdo, $account, (string) $clientIp);
        if ($lockoutSeconds > 0) {
            $remainingMinutes = (int) ceil($lockoutSeconds / 60);
            mobileAuthJson(429, [
                'success' => false,
                'error'   => "Quá nhiều lần đăng nhập không thành công. Vui lòng thử lại sau {$remainingMinutes} phút.",
            ]);
        }

        $stmt = $pdo->prepare(
            'SELECT id, username, full_name, email, password, role, status, expires_at
             FROM users
             WHERE username = :acc1 OR email = :acc2
             LIMIT 1'
        );
        $stmt->execute([':acc1' => $account, ':acc2' => $account]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user || !password_verify($password, (string) $user['password'])) {
            recordFailedLoginAttempt($pdo, $account, (string) $clientIp);
            logMobileAuthAction($pdo, null, $account, 'login_failed', 'Đăng nhập qua app Android thất bại: sai thông tin');
            mobileAuthJson(401, ['success' => false, 'error' => 'Tài khoản (Username / Email) hoặc Mật khẩu không chính xác.']);
        }

        if (($user['status'] ?? 'active') !== 'active') {
            logMobileAuthAction($pdo, (int) $user['id'], (string) $user['username'], 'login_blocked', 'App login bị từ chối: tài khoản đang bị khóa');
            mobileAuthJson(403, ['success' => false, 'error' => 'Tài khoản của bạn đang bị khóa bởi Quản trị viên.']);
        }

        if (!empty($lockState['locked']) && ($user['role'] ?? '') !== 'admin') {
            logMobileAuthAction($pdo, (int) $user['id'], (string) $user['username'], 'login_blocked_maintenance', 'App login sinh viên tạm khóa do bảo trì');
            mobileAuthJson(503, [
                'success'        => false,
                'status'         => 'maintenance',
                'code'           => 503,
                'locked'         => true,
                'headline'       => $lockState['headline'] ?? 'Trang web hiện đang tạm khóa để bảo trì hệ thống',
                'detail_message' => $lockState['message'] ?? '',
                'expected_end'   => $lockState['expected_end'] ?? null,
                'maintenance'    => $lockState['maintenance'] ?? null,
                'message'        => 'Hệ thống đang trong thời gian bảo trì nên tạm khóa đăng nhập sinh viên.',
            ]);
        }

        clearFailedLoginAttempts($pdo, $account, (string) $clientIp);
        $token = issueMobileApiToken($pdo, (int) $user['id'], $deviceName);

        $_SESSION['admin_id']       = (int) $user['id'];
        $_SESSION['admin_name']     = !empty($user['full_name']) ? (string) $user['full_name'] : (string) $user['username'];
        $_SESSION['admin_username'] = (string) $user['username'];
        $_SESSION['admin_role']     = (string) $user['role'];

        logMobileAuthAction($pdo, (int) $user['id'], (string) $user['username'], 'login', 'Đăng nhập ứng dụng Android Native (' . strtoupper((string) $user['role']) . ')');

        mobileAuthJson(200, [
            'success' => true,
            'message' => 'Đăng nhập thành công.',
            'token'   => $token,
            'user'    => [
                'id'         => (int) $user['id'],
                'username'   => (string) $user['username'],
                'full_name'  => (string) ($user['full_name'] ?? ''),
                'email'      => (string) $user['email'],
                'role'       => (string) $user['role'],
                'expires_at' => $user['expires_at'] !== null ? (string) $user['expires_at'] : null,
            ],
        ]);
    }

    if ($action === 'register_request_otp') {
        if (!empty($lockState['locked'])) {
            mobileAuthJson(503, [
                'success' => false,
                'status'  => 'maintenance',
                'code'    => 503,
                'locked'  => true,
                'message' => 'Hệ thống đang bảo trì nên tạm khóa đăng ký tài khoản mới.',
            ]);
        }

        $fullName = trim((string) ($body['full_name'] ?? ''));
        $username = trim((string) ($body['username'] ?? ''));
        $email    = trim((string) ($body['email'] ?? ''));
        $password = (string) ($body['password'] ?? '');

        if ($fullName === '' || $username === '' || $email === '' || $password === '') {
            mobileAuthJson(422, ['success' => false, 'error' => 'Vui lòng điền đầy đủ Họ tên, Mã SV/Tên đăng nhập, Email @ut.edu.vn và Mật khẩu.']);
        }
        if (preg_match('/^[a-zA-Z0-9_.-]{3,50}$/', $username) !== 1) {
            mobileAuthJson(422, ['success' => false, 'error' => 'Tên đăng nhập / Mã SV chỉ gồm chữ cái, số, dấu chấm hoặc gạch dưới (3–50 ký tự).']);
        }
        $pwCheck = validateStrongPassword($password);
        if (!$pwCheck['ok']) {
            mobileAuthJson(422, ['success' => false, 'error' => (string) $pwCheck['error']]);
        }

        $emailValidation = validateUthStudentEmail($email, $fullName, $username);
        if (empty($emailValidation['ok'])) {
            mobileAuthJson(422, [
                'success'   => false,
                'suggested' => $emailValidation['suggested'] ?? null,
                'error'     => $emailValidation['error'] ?? 'Email sinh viên UTH không đúng định dạng.',
            ]);
        }
        $normalizedEmail = (string) $emailValidation['email'];

        $dupStmt = $pdo->prepare('SELECT username, email FROM users WHERE username = :un OR LOWER(email) = :em LIMIT 1');
        $dupStmt->execute([':un' => $username, ':em' => $normalizedEmail]);
        $dup = $dupStmt->fetch(PDO::FETCH_ASSOC);
        if ($dup) {
            $errMsg = strcasecmp((string) $dup['username'], $username) === 0
                ? 'Tên đăng nhập / Mã SV này đã được đăng ký.'
                : 'Email sinh viên này đã được sử dụng.';
            mobileAuthJson(409, ['success' => false, 'error' => $errMsg]);
        }

        $cooldown = getOtpResendCooldownRemaining($pdo, 'student_register', $normalizedEmail);
        if ($cooldown > 0) {
            mobileAuthJson(429, ['success' => false, 'error' => "Vui lòng chờ {$cooldown} giây trước khi yêu cầu gửi lại mã OTP."]);
        }

        $challenge = createAuthOtpChallenge(
            $pdo,
            'student_register',
            $normalizedEmail,
            null,
            [
                'full_name'     => $fullName,
                'username'      => $username,
                'email'         => $normalizedEmail,
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            ],
            (string) $clientIp
        );

        $mailRes = sendStudentOtpEmail($normalizedEmail, $fullName, $challenge['otp'], 'student_register', 5);
        if (empty($mailRes['ok'])) {
            invalidateAuthOtpChallenge($pdo, (int) $challenge['id']);
            mobileAuthJson(500, [
                'success' => false,
                'error'   => 'Không thể gửi mã OTP tới email: ' . ($mailRes['error'] ?? 'Lỗi máy chủ thư'),
            ]);
        }

        $masked = maskEmailAddress($normalizedEmail);
        $transport = (string) ($mailRes['transport'] ?? 'log');
        $msg = in_array($transport, ['resend', 'smtp', 'http_relay'], true)
            ? "Mã OTP 6 số đã được gửi tới {$masked}. Vui lòng kiểm tra hộp thư (kể cả Spam) trong vòng 5 phút."
            : "Đã tạo mã OTP 6 số cho {$masked} (chế độ log cục bộ do chưa cấu hình SMTP).";

        mobileAuthJson(200, [
            'success'      => true,
            'challenge_id' => (int) $challenge['id'],
            'email'        => $normalizedEmail,
            'masked_email' => $masked,
            'transport'    => $transport,
            'message'      => $msg,
        ]);
    }

    if ($action === 'register_verify_otp') {
        if (!empty($lockState['locked'])) {
            mobileAuthJson(503, ['success' => false, 'status' => 'maintenance', 'code' => 503, 'locked' => true, 'message' => 'Hệ thống đang bảo trì.']);
        }

        $challengeId = (int) ($body['challenge_id'] ?? 0);
        $email       = strtolower(trim((string) ($body['email'] ?? '')));
        $otp         = trim((string) ($body['otp'] ?? ''));
        $deviceName  = trim((string) ($body['device_name'] ?? 'UTH Android App'));

        $verify = verifyAuthOtpChallenge($pdo, $challengeId, 'student_register', $email, $otp);
        if (empty($verify['ok'])) {
            mobileAuthJson(422, [
                'success'            => false,
                'locked'             => !empty($verify['locked']),
                'remaining_attempts' => (int) ($verify['remaining_attempts'] ?? 0),
                'error'              => $verify['error'] ?? 'Mã OTP không hợp lệ.',
            ]);
        }

        $payload = is_array($verify['payload']) ? $verify['payload'] : [];
        $fullName = trim((string) ($payload['full_name'] ?? ''));
        $username = trim((string) ($payload['username'] ?? ''));
        $regEmail = strtolower(trim((string) ($payload['email'] ?? $email)));
        $pwHash   = (string) ($payload['password_hash'] ?? '');

        if ($username === '' || $regEmail === '' || $pwHash === '') {
            mobileAuthJson(422, ['success' => false, 'error' => 'Dữ liệu phiên đăng ký không đầy đủ, vui lòng thực hiện lại.']);
        }

        ensureUsersExpiryColumn($pdo);
        $insStmt = $pdo->prepare(
            'INSERT INTO users (username, full_name, email, password, role, status, expires_at, created_at)
             VALUES (:un, :fn, :em, :pw, "student", "active", DATE_ADD(NOW(), INTERVAL ' . STUDENT_ACCOUNT_LIFETIME_YEARS . ' YEAR), NOW())'
        );
        $insStmt->execute([
            ':un' => $username,
            ':fn' => $fullName,
            ':em' => $regEmail,
            ':pw' => $pwHash,
        ]);
        $newUserId = (int) $pdo->lastInsertId();

        $userRowStmt = $pdo->prepare('SELECT id, username, full_name, email, role, expires_at FROM users WHERE id = :id LIMIT 1');
        $userRowStmt->execute([':id' => $newUserId]);
        $newUser = $userRowStmt->fetch(PDO::FETCH_ASSOC);

        $token = issueMobileApiToken($pdo, $newUserId, $deviceName);
        logMobileAuthAction($pdo, $newUserId, $username, 'register', 'Đăng ký tài khoản Sinh viên qua Android App');

        mobileAuthJson(201, [
            'success' => true,
            'message' => 'Đăng ký tài khoản Sinh viên thành công!',
            'token'   => $token,
            'user'    => [
                'id'         => $newUserId,
                'username'   => (string) ($newUser['username'] ?? $username),
                'full_name'  => (string) ($newUser['full_name'] ?? $fullName),
                'email'      => (string) ($newUser['email'] ?? $regEmail),
                'role'       => 'student',
                'expires_at' => $newUser['expires_at'] ?? null,
            ],
        ]);
    }

    if ($action === 'forgot_request_otp') {
        if (!empty($lockState['locked'])) {
            mobileAuthJson(503, ['success' => false, 'status' => 'maintenance', 'code' => 503, 'locked' => true, 'message' => 'Hệ thống đang bảo trì.']);
        }

        $account = trim((string) ($body['account'] ?? ''));
        $email   = strtolower(trim((string) ($body['email'] ?? '')));

        if ($account === '' || $email === '') {
            mobileAuthJson(422, ['success' => false, 'error' => 'Vui lòng nhập Tên đăng nhập/Mã SV và Email đã đăng ký.']);
        }

        $stmt = $pdo->prepare(
            'SELECT id, username, full_name, email, status
             FROM users
             WHERE (username = :acc1 OR LOWER(email) = LOWER(:acc2)) AND LOWER(email) = :em
             LIMIT 1'
        );
        $stmt->execute([':acc1' => $account, ':acc2' => $account, ':em' => $email]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user || ($user['status'] ?? 'active') !== 'active') {
            mobileAuthJson(404, ['success' => false, 'error' => 'Không tìm thấy tài khoản khớp với Tên đăng nhập và Email đã nhập.']);
        }

        $userEmail = strtolower((string) $user['email']);
        $cooldown  = getOtpResendCooldownRemaining($pdo, 'password_reset', $userEmail);
        if ($cooldown > 0) {
            mobileAuthJson(429, ['success' => false, 'error' => "Vui lòng chờ {$cooldown} giây trước khi gửi lại mã OTP."]);
        }

        $challenge = createAuthOtpChallenge(
            $pdo,
            'password_reset',
            $userEmail,
            (int) $user['id'],
            ['username' => (string) $user['username']],
            (string) $clientIp
        );

        $displayName = !empty($user['full_name']) ? (string) $user['full_name'] : (string) $user['username'];
        $mailRes = sendStudentOtpEmail($userEmail, $displayName, $challenge['otp'], 'password_reset', 5);
        if (empty($mailRes['ok'])) {
            invalidateAuthOtpChallenge($pdo, (int) $challenge['id']);
            mobileAuthJson(500, ['success' => false, 'error' => 'Không thể gửi email OTP: ' . ($mailRes['error'] ?? 'Lỗi máy chủ thư')]);
        }

        $masked = maskEmailAddress($userEmail);
        $transport = (string) ($mailRes['transport'] ?? 'log');
        $msg = in_array($transport, ['resend', 'smtp', 'http_relay'], true)
            ? "Mã OTP đặt lại mật khẩu đã được gửi tới {$masked}. Vui lòng kiểm tra hộp thư trong vòng 5 phút."
            : "Đã tạo mã OTP đặt lại mật khẩu cho {$masked} (chế độ log cục bộ).";

        mobileAuthJson(200, [
            'success'      => true,
            'challenge_id' => (int) $challenge['id'],
            'email'        => $userEmail,
            'masked_email' => $masked,
            'transport'    => $transport,
            'message'      => $msg,
        ]);
    }

    if ($action === 'forgot_verify_otp') {
        $challengeId = (int) ($body['challenge_id'] ?? 0);
        $email       = strtolower(trim((string) ($body['email'] ?? '')));
        $otp         = trim((string) ($body['otp'] ?? ''));
        $newPassword = (string) ($body['new_password'] ?? '');

        $pwCheck = validateStrongPassword($newPassword);
        if (!$pwCheck['ok']) {
            mobileAuthJson(422, ['success' => false, 'error' => (string) $pwCheck['error']]);
        }

        $verify = verifyAuthOtpChallenge($pdo, $challengeId, 'password_reset', $email, $otp);
        if (empty($verify['ok']) || empty($verify['user_id'])) {
            mobileAuthJson(422, [
                'success'            => false,
                'locked'             => !empty($verify['locked']),
                'remaining_attempts' => (int) ($verify['remaining_attempts'] ?? 0),
                'error'              => $verify['error'] ?? 'Mã OTP không hợp lệ.',
            ]);
        }

        $uid = (int) $verify['user_id'];
        $upd = $pdo->prepare('UPDATE users SET password = :pw, remember_token = NULL, updated_at = NOW() WHERE id = :id');
        $upd->execute([':pw' => password_hash($newPassword, PASSWORD_DEFAULT), ':id' => $uid]);

        revokeAllUserMobileTokens($pdo, $uid);
        $username = (string) ($verify['payload']['username'] ?? $email);
        logMobileAuthAction($pdo, $uid, $username, 'password_reset', 'Đặt lại mật khẩu thành công qua OTP trên Android App');

        mobileAuthJson(200, [
            'success' => true,
            'message' => 'Đặt lại mật khẩu thành công! Vui lòng đăng nhập bằng mật khẩu mới.',
        ]);
    }

    if ($action === 'logout') {
        $tok = extractBearerTokenFromRequest();
        if ($tok !== null) {
            revokeMobileApiToken($pdo, $tok);
        }
        $_SESSION = [];
        mobileAuthJson(200, ['success' => true, 'message' => 'Đã đăng xuất khỏi ứng dụng.']);
    }

    mobileAuthJson(400, ['success' => false, 'error' => 'Hành động POST không hợp lệ.']);
} catch (Throwable $e) {
    error_log('[API/mobile_auth] ' . $e->getMessage());
    mobileAuthJson(500, ['success' => false, 'error' => 'Lỗi máy chủ nội bộ. Vui lòng thử lại sau.']);
}
