<?php
/**
 * UTH STATUS - Cổng Xác Thực Quản Trị & Người Dùng Hệ Thống
 * File: admin/login.php
 *
 * Tính năng đầy đủ:
 *  1. Đăng nhập (Login): Username/Email, Mật khẩu, Ghi nhớ đăng nhập (Remember me), Anti brute-force delay.
 *     - Sinh viên (student): Chuyển hướng thẳng vào trang lịch dịch vụ ../index.php
 *     - Quản trị (admin / editor): Chuyển hướng vào trang quản trị index.php
 *  2. Đăng ký (Register): Họ tên, Tên đăng nhập / Mã SV, Email, Mật khẩu (thanh đo độ mạnh), mặc định role 'student'.
 *  3. Quên mật khẩu (Forgot Password): Quy trình 2 bước:
 *     - Bước 1: Nhập Username/Mã SV VÀ Email đã đăng ký để xác minh và sinh mã OTP 6 số.
 *     - Bước 2: Nhập OTP và đặt lại mật khẩu mới.
 *  4. Bảo mật: CSRF Token bảo vệ toàn bộ POST, password_hash(PASSWORD_DEFAULT), PDO Prepared Statements, Audit Logging.
 */

declare(strict_types=1);
session_start();
header('Content-Type: text/html; charset=UTF-8');
unset($_SESSION['last_reset_otp'], $_SESSION['reset_username'], $_SESSION['reset_email'], $_SESSION['pending_student_login_otp']);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/login_rate_limit.php';
require_once __DIR__ . '/../config/smtp_mailer.php';
require_once __DIR__ . '/../config/auth_otp.php';
require_once __DIR__ . '/../config/student_email.php';
require_once __DIR__ . '/../config/maintenance_lock.php';
require_once __DIR__ . '/../config/account_expiry.php';
require_once __DIR__ . '/../config/it_channel.php';

$pdo = Database::getInstance();
$pdo->exec("SET NAMES utf8mb4");

purgeExpiredStudentAccounts($pdo);
ensureItStaffRoleAndDefaultAccount($pdo);

$siteLockState = getActiveMaintenanceLockState($pdo);
$isAdminAccess = (($_GET['admin_access'] ?? '') === '1') || (($_POST['admin_access'] ?? '') === '1');
$adminAccessQuery = $isAdminAccess ? '&admin_access=1' : '';

// ── Helper: Audit Logging ─────────────────────────────────────
function logAuthAction(PDO $pdo, ?int $userId, string $username, string $action, string $details): void {
    try {
        $ip = function_exists('getClientIpAddress') ? getClientIpAddress() : ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
        $stmt = $pdo->prepare(
            'INSERT INTO activity_logs (user_id, username, action, target_type, target_id, details, ip_address, created_at)
             VALUES (:uid, :uname, :action, "auth", :tid, :details, :ip, NOW())'
        );
        $stmt->execute([
            ':uid'     => $userId,
            ':uname'   => $username,
            ':action'  => $action,
            ':tid'     => $userId,
            ':details' => $details,
            ':ip'      => $ip
        ]);
    } catch (Throwable $e) {
        error_log('[Auth Audit Log Error] ' . $e->getMessage());
    }
}
/**
 * QUẢN LÝ THÔNG BÁO FLASH MESSAGE
 * Lưu thông báo tạm thời vào Session để hiển thị kết quả
 * xử lý như thành công, thất bại hoặc cảnh báo cho người dùng.
 */
function setFlash(string $type, string $message): void {
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

/**
 * Hoàn tất thiết lập phiên đăng nhập, Remember-Me, audit log và chuyển hướng theo vai trò.
 *
 * @param array<string, mixed> $user
 */
function completeAuthenticatedSessionLogin(
    PDO $pdo,
    array $user,
    bool $remember,
    string $auditDetail = ''
): never {
    session_regenerate_id(true);
    $_SESSION['admin_id']       = (int) $user['id'];
    $_SESSION['admin_name']     = !empty($user['full_name']) ? $user['full_name'] : $user['username'];
    $_SESSION['admin_username'] = $user['username'];
    $_SESSION['admin_role']     = $user['role'];

    if ($remember) {
        $rawToken  = bin2hex(random_bytes(32));
        $tokenHash = password_hash($rawToken, PASSWORD_DEFAULT);
        $upRemember = $pdo->prepare('UPDATE users SET remember_token = :rt WHERE id = :id');
        $upRemember->execute([':rt' => $tokenHash, ':id' => $user['id']]);

        $isSecure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (int) ($_SERVER['SERVER_PORT'] ?? 80) === 443;
        setcookie(
            'status_admin_remember',
            "{$user['id']}:{$rawToken}",
            [
                'expires'  => time() + 86400 * 30,
                'path'     => '/',
                'secure'   => $isSecure,
                'httponly' => true,
                'samesite' => 'Lax',
            ]
        );
    }

    $logMessage = $auditDetail !== ''
        ? $auditDetail
        : 'Đăng nhập thành công với vai trò: ' . strtoupper((string) $user['role']);
    logAuthAction($pdo, (int) $user['id'], (string) $user['username'], 'login', $logMessage);

    if (($user['role'] ?? '') === 'student') {
        setFlash('success', 'Chào mừng sinh viên ' . htmlspecialchars((string) $_SESSION['admin_name']) . ' đã đăng nhập vào Hệ thống Lịch Dịch Vụ UTH.');
        header('Location: ../index.php');
    } elseif (($user['role'] ?? '') === 'it_staff') {
        setFlash('success', 'Đăng nhập thành công! Chào mừng ' . htmlspecialchars((string) $_SESSION['admin_name']) . ' vào Cổng Báo Tin Phòng Ban IT.');
        header('Location: ../it_notify.php');
    } else {
        setFlash('success', 'Đăng nhập thành công! Chào mừng ' . htmlspecialchars((string) $_SESSION['admin_name']) . ' quay trở lại Bảng Quản trị.');
        header('Location: index.php');
    }
    exit;
}

/**
 * Tạo thông báo thân thiện khi đã phát hành OTP xác thực cho Sinh viên.
 */
function buildOtpSentFlashMessage(string $transport, string $maskedEmail, string $actionLabel): string {
    if (in_array($transport, ['smtp', 'http_relay'], true)) {
        return "Mã OTP gồm 6 chữ số để {$actionLabel} đã được gửi tới email {$maskedEmail}. Vui lòng kiểm tra hộp thư (kể cả Spam) và nhập mã trong vòng 5 phút.";
    }
    return "Hệ thống đã tạo mã OTP gồm 6 chữ số để {$actionLabel} cho email {$maskedEmail} (chế độ log cục bộ tại storage/otp_mail.log do chưa cấu hình SMTP Gmail).";
}

// ── Auto Login via Remember Me Cookie ─────────────────────────
if (!isset($_SESSION['admin_id']) && !empty($_COOKIE['status_admin_remember'])) {
    $cookieParts = explode(':', $_COOKIE['status_admin_remember'], 2);
    if (count($cookieParts) === 2) {
        $cUserId = (int) $cookieParts[0];
        $cToken  = $cookieParts[1];
        if ($cUserId > 0 && $cToken !== '') {
            $stmt = $pdo->prepare('SELECT id, username, full_name, email, role, status, remember_token FROM users WHERE id = :id LIMIT 1');
            $stmt->execute([':id' => $cUserId]);
            $u = $stmt->fetch();
            if ($u && ($u['status'] ?? 'active') !== 'active') {
                $pdo->prepare('UPDATE users SET remember_token = NULL WHERE id = :id')->execute([':id' => $cUserId]);
                logAuthAction($pdo, (int) $u['id'], $u['username'], 'login_blocked', 'Remember-me bị từ chối do tài khoản không còn hoạt động');
                setcookie('status_admin_remember', '', [
                    'expires' => time() - 3600,
                    'path' => '/',
                    'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                        || (int) ($_SERVER['SERVER_PORT'] ?? 80) === 443,
                    'httponly' => true,
                    'samesite' => 'Lax',
                ]);
            } elseif ($u && !empty($u['remember_token']) && password_verify($cToken, $u['remember_token']) && (empty($siteLockState['locked']) || in_array(($u['role'] ?? ''), ['admin', 'it_staff'], true))) {
                session_regenerate_id(true);
                $_SESSION['admin_id']       = (int) $u['id'];
                $_SESSION['admin_name']     = !empty($u['full_name']) ? $u['full_name'] : $u['username'];
                $_SESSION['admin_username'] = $u['username'];
                $_SESSION['admin_role']     = $u['role'];
                logAuthAction($pdo, (int)$u['id'], $u['username'], 'login_remember', 'Tự động đăng nhập qua phiên ghi nhớ');

                if ($u['role'] === 'student') {
                    header('Location: ../index.php');
                } elseif ($u['role'] === 'it_staff') {
                    header('Location: ../it_notify.php');
                } else {
                    header('Location: index.php');
                }
                exit;
            }
        }
    }
}

// Redirect if already logged in (chỉ cho phép admin & phòng IT đi tiếp khi đang khóa bảo trì)
if (isset($_SESSION['admin_id'])) {
    if (($_SESSION['admin_role'] ?? '') === 'admin') {
        header('Location: index.php');
        exit;
    }
    if (($_SESSION['admin_role'] ?? '') === 'it_staff') {
        header('Location: ../it_notify.php');
        exit;
    }
    if (empty($siteLockState['locked'])) {
        header('Location: ../index.php');
        exit;
    }
}

// Khóa toàn bộ cổng đăng nhập / đăng ký thường khi hệ thống đang bảo trì (trừ Admin access)
if (!empty($siteLockState['locked']) && !$isAdminAccess) {
    renderMaintenanceLockPage($siteLockState, '../', 'login.php?admin_access=1');
}

// ── CSRF Token Setup ──────────────────────────────────────────
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

// ── Active Tab & Step Setup ───────────────────────────────────
$defaultPendingTab = !empty($_SESSION['pending_student_register_otp'])
    ? 'register'
    : (!empty($_SESSION['pending_password_reset_otp']) ? 'forgot' : 'login');
$activeTab = $activeTab ?? ($_GET['tab'] ?? $defaultPendingTab);
if (!in_array($activeTab, ['login', 'register', 'forgot'], true)) {
    $activeTab = 'login';
}
$forgotStep = (int) ($_GET['step'] ?? (!empty($_SESSION['pending_password_reset_otp']) ? 2 : 1));
if ($forgotStep !== 1 && $forgotStep !== 2) {
    $forgotStep = 1;
}

// ── Handle POST Submissions ───────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Verify CSRF
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'] ?? '')) {
        setFlash('danger', 'Phiên làm việc đã hết hạn hoặc không hợp lệ (CSRF Token mismatch). Vui lòng thử lại.');
        header("Location: login.php?tab={$activeTab}{$adminAccessQuery}");
        exit;
    }

    $action = $_POST['action'] ?? '';

    if (!empty($siteLockState['locked']) && $action !== 'login') {
        setFlash('danger', 'Hệ thống đang trong thời gian bảo trì nên tạm khóa tính năng đăng ký và khôi phục mật khẩu.');
        header('Location: login.php?tab=login&admin_access=1');
        exit;
    }

    // ==========================================================
    // ACTION: LOGIN
    // ==========================================================
    if ($action === 'login') {
        $account  = trim($_POST['account'] ?? '');
        $password = $_POST['password'] ?? '';
        $remember = !empty($_POST['remember_me']);

        if ($account === '' || $password === '') {
            setFlash('danger', 'Vui lòng nhập đầy đủ Email sinh viên (hoặc MSSV) và Mật khẩu.');
            header('Location: login.php?tab=login' . $adminAccessQuery);
            exit;
        }

        try {
            $clientIp = function_exists('getClientIpAddress') ? getClientIpAddress() : ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
            $lockoutSeconds = getLoginLockoutSeconds($pdo, $account, $clientIp);
            if ($lockoutSeconds > 0) {
                logAuthAction(
                    $pdo,
                    null,
                    $account,
                    'login_rate_limited',
                    "Đăng nhập bị giới hạn; còn {$lockoutSeconds} giây khóa"
                );
                $remainingMinutes = (int) ceil($lockoutSeconds / 60);
                setFlash('danger', "Quá nhiều lần đăng nhập không thành công. Vui lòng thử lại sau {$remainingMinutes} phút.");
                header('Location: login.php?tab=login' . $adminAccessQuery);
                exit;
            }

            $stmt = $pdo->prepare(
                'SELECT id, username, full_name, email, password, role, status 
                 FROM users 
                 WHERE username = :acc1 OR email = :acc2 
                 LIMIT 1'
            );
            $stmt->execute([':acc1' => $account, ':acc2' => $account]);
            $user = $stmt->fetch();

            if ($user && password_verify($password, $user['password'])) {
                // Kiểm tra trạng thái tài khoản
                if (($user['status'] ?? 'active') === 'locked') {
                    logAuthAction(
                        $pdo,
                        (int) $user['id'],
                        $user['username'],
                        'login_blocked',
                        "Đăng nhập thất bại: Tài khoản đang bị khóa bởi Quản trị viên"
                    );
                    setFlash('danger', 'Tài khoản của bạn đang bị khóa bởi Quản trị viên hệ thống. Vui lòng liên hệ Admin để được hỗ trợ mở khóa.');
                    header('Location: login.php?tab=login' . $adminAccessQuery);
                    exit;
                }

                if (!empty($siteLockState['locked']) && !in_array(($user['role'] ?? ''), ['admin', 'it_staff'], true)) {
                    logAuthAction(
                        $pdo,
                        (int) $user['id'],
                        $user['username'],
                        'login_blocked_maintenance',
                        'Đăng nhập sinh viên tạm khóa do hệ thống đang ở chế độ bảo trì'
                    );
                    setFlash('danger', 'Hệ thống đang trong thời gian bảo trì nên tạm khóa đăng nhập sinh viên. Chỉ Quản trị viên và Phòng ban IT được phép truy cập.');
                    header('Location: login.php?tab=login&admin_access=1');
                    exit;
                }

                clearFailedLoginAttempts($pdo, $account, $clientIp);
                completeAuthenticatedSessionLogin($pdo, $user, $remember);
            } else {
                // Anti-brute force delay
                sleep(1);
                $lockoutSeconds = recordFailedLoginAttempt($pdo, $account, $clientIp);

                logAuthAction(
                    $pdo,
                    null,
                    $account ?: 'Unknown',
                    'login_failed',
                    "Đăng nhập thất bại: sai thông tin tài khoản hoặc mật khẩu"
                );

                if ($lockoutSeconds > 0) {
                    logAuthAction(
                        $pdo,
                        null,
                        $account,
                        'login_rate_limited',
                        'Đã đạt giới hạn 5 lần đăng nhập sai; khóa đăng nhập trong 5 phút'
                    );
                    setFlash('danger', 'Quá nhiều lần đăng nhập không thành công. Vui lòng thử lại sau 5 phút.');
                } else {
                    setFlash('danger', 'Tài khoản (Username / Email) hoặc Mật khẩu không chính xác.');
                }
                header('Location: login.php?tab=login' . $adminAccessQuery);
                exit;
            }
        } catch (Throwable $e) {
            error_log('[Login Error] ' . $e->getMessage());
            setFlash('danger', 'Lỗi hệ thống trong quá trình đăng nhập. Vui lòng thử lại sau.');
            header('Location: login.php?tab=login' . $adminAccessQuery);
            exit;
        }
    }

    // ACTION: REGISTER (Mặc định Role: 'student')
    if ($action === 'register') {
        $fullName        = trim($_POST['full_name'] ?? '');
        $username        = trim($_POST['username'] ?? '');
        $email           = trim($_POST['email'] ?? '');
        $password        = $_POST['password'] ?? '';
        $passwordConfirm = $_POST['password_confirm'] ?? '';
        // Giữ lại họ tên, MSSV, email khi xảy ra lỗi để sinh viên không phải nhập lại từ đầu (không lưu mật khẩu)
        $_SESSION['register_old_input'] = [
            'full_name' => $fullName,
            'username'  => $username,
            'email'     => $email,
        ];

        // Kiểm tra dữ liệu hợp lệ
        if ($fullName === '' || $username === '' || $email === '' || $password === '') {
            setFlash('danger', 'Vui lòng điền đầy đủ tất cả các trường thông tin đăng ký.');
            header('Location: login.php?tab=register');
            exit;
        }

        if (mb_strlen($fullName) < 2 || mb_strlen($fullName) > 150) {
            setFlash('danger', 'Họ và tên phải có độ dài từ 2 đến 150 ký tự.');
            header('Location: login.php?tab=register');
            exit;
        }

        if (!preg_match('/^[a-zA-Z0-9_\.]{3,50}$/', $username)) {
            setFlash('danger', 'Tên đăng nhập / Mã SV từ 3 - 50 ký tự, chỉ gồm chữ cái không dấu, số, dấu gạch dưới (_) hoặc chấm (.).');
            header('Location: login.php?tab=register');
            exit;
        }

        $emailCheck = validateUthStudentEmail($email, $fullName, $username);
        if (!$emailCheck['ok']) {
            setFlash('danger', (string) $emailCheck['error']);
            header('Location: login.php?tab=register');
            exit;
        }
        $email = $emailCheck['email'];

        if (strlen($password) < 6) {
            setFlash('danger', 'Mật khẩu phải chứa ít nhất 6 ký tự để đảm bảo an toàn.');
            header('Location: login.php?tab=register');
            exit;
        }

        if ($password !== $passwordConfirm) {
            setFlash('danger', 'Mật khẩu nhập lại không trùng khớp với mật khẩu đã nhập.');
            header('Location: login.php?tab=register');
            exit;
        }

        try {
           
            $checkStmt = $pdo->prepare('SELECT id, username, email FROM users WHERE username = :u OR email = :e LIMIT 1');
            $checkStmt->execute([':u' => $username, ':e' => $email]);
            $existing = $checkStmt->fetch();

            if ($existing) {
                if (strcasecmp($existing['username'], $username) === 0) {
                    setFlash('danger', "Tên đăng nhập / Mã SV \"{$username}\" đã tồn tại. Vui lòng chọn tên khác.");
                } else {
                    setFlash('danger', "Địa chỉ Email \"{$email}\" đã được đăng ký tài khoản trong hệ thống.");
                }
                header('Location: login.php?tab=register');
                exit;
            }

            // Khởi tạo thử thách OTP qua email trước khi tạo mới tài khoản Sinh viên
            $passwordHash = password_hash($password, PASSWORD_DEFAULT);
            $clientIp     = function_exists('getClientIpAddress') ? getClientIpAddress() : ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
            $challenge    = createAuthOtpChallenge(
                $pdo,
                'student_register',
                $email,
                null,
                [
                    'username'      => $username,
                    'full_name'     => $fullName,
                    'email'         => strtolower($email),
                    'password_hash' => $passwordHash,
                ],
                $clientIp
            );

            $mailRes = sendStudentOtpEmail(
                $email,
                $fullName,
                $challenge['otp'],
                'student_register',
                (int) ceil(AUTH_OTP_TTL_SECONDS / 60)
            );

            if (!$mailRes['ok']) {
                invalidateAuthOtpChallenge($pdo, $challenge['id']);
                setFlash('danger', 'Không thể gửi mã OTP xác thực tới email lúc này: ' . ($mailRes['error'] ?: 'Lỗi cấu hình SMTP.'));
                header('Location: login.php?tab=register');
                exit;
            }

            unset($_SESSION['register_old_input']);
            $_SESSION['pending_student_register_otp'] = [
                'challenge_id' => $challenge['id'],
                'username'     => $username,
                'full_name'    => $fullName,
                'email'        => $challenge['email'],
                'transport'    => $mailRes['transport'],
            ];

            $maskedEmail = maskEmailAddress($challenge['email']);
            logAuthAction(
                $pdo,
                null,
                $username,
                'register_otp_sent',
                "Đã gửi mã OTP xác thực đăng ký tới {$maskedEmail} qua {$mailRes['transport']}"
            );

            setFlash('info', buildOtpSentFlashMessage($mailRes['transport'], $maskedEmail, 'hoàn tất đăng ký tài khoản Sinh viên'));
            header('Location: login.php?tab=register&otp=1');
            exit;
        } catch (Throwable $e) {
            error_log('[Register Error] ' . $e->getMessage());
            setFlash('danger', 'Có lỗi xảy ra khi gửi OTP đăng ký. Vui lòng thử lại sau.');
            header('Location: login.php?tab=register');
            exit;
        }
    }

    // ==========================================================
    // ACTION: VERIFY REGISTER OTP (Sinh viên bước 2)
    // ==========================================================
    if ($action === 'verify_register_otp') {
        $pending = $_SESSION['pending_student_register_otp'] ?? null;
        if (!is_array($pending) || empty($pending['challenge_id']) || empty($pending['email'])) {
            unset($_SESSION['pending_student_register_otp']);
            setFlash('danger', 'Phiên xác thực OTP đăng ký đã hết hạn. Vui lòng điền lại thông tin đăng ký.');
            header('Location: login.php?tab=register');
            exit;
        }

        $otpCode = trim($_POST['otp_code'] ?? '');
        try {
            $verifyRes = verifyAuthOtpChallenge(
                $pdo,
                (int) $pending['challenge_id'],
                'student_register',
                (string) $pending['email'],
                $otpCode
            );

            if (!$verifyRes['ok']) {
                logAuthAction(
                    $pdo,
                    null,
                    (string) ($pending['username'] ?? 'unknown'),
                    'register_otp_failed',
                    (string) ($verifyRes['error'] ?? 'Xác thực OTP đăng ký thất bại')
                );
                setFlash('danger', (string) $verifyRes['error']);
                header('Location: login.php?tab=register&otp=1');
                exit;
            }

            $payload = $verifyRes['payload'] ?? [];
            $regUsername = trim((string) ($payload['username'] ?? ($pending['username'] ?? '')));
            $regFullName = trim((string) ($payload['full_name'] ?? ($pending['full_name'] ?? '')));
            $regEmail    = trim((string) ($payload['email'] ?? ($pending['email'] ?? '')));
            $regPassHash = (string) ($payload['password_hash'] ?? '');

            if ($regUsername === '' || $regEmail === '' || $regPassHash === '') {
                unset($_SESSION['pending_student_register_otp']);
                setFlash('danger', 'Dữ liệu đăng ký không còn hợp lệ. Vui lòng thực hiện đăng ký lại.');
                header('Location: login.php?tab=register');
                exit;
            }

            // Kiểm tra lại trùng lặp trước khi INSERT (tránh race condition)
            $dupStmt = $pdo->prepare('SELECT id, username, email FROM users WHERE username = :u OR email = :e LIMIT 1');
            $dupStmt->execute([':u' => $regUsername, ':e' => $regEmail]);
            $dup = $dupStmt->fetch();
            if ($dup) {
                unset($_SESSION['pending_student_register_otp']);
                setFlash('danger', 'Tên đăng nhập hoặc Email vừa được đăng ký bởi phiên khác.');
                header('Location: login.php?tab=register');
                exit;
            }

            $hasExpiryCol = ensureUsersExpiryColumn($pdo);
            $insertSql = $hasExpiryCol
                ? 'INSERT INTO users (username, full_name, email, password, role, expires_at, created_at)
                   VALUES (:u, :fn, :e, :p, "student", DATE_ADD(NOW(), INTERVAL ' . STUDENT_ACCOUNT_LIFETIME_YEARS . ' YEAR), NOW())'
                : 'INSERT INTO users (username, full_name, email, password, role, created_at)
                   VALUES (:u, :fn, :e, :p, "student", NOW())';
            $insertStmt = $pdo->prepare($insertSql);
            $insertStmt->execute([
                ':u'  => $regUsername,
                ':fn' => $regFullName,
                ':e'  => $regEmail,
                ':p'  => $regPassHash,
            ]);
            $newId = (int) $pdo->lastInsertId();

            unset($_SESSION['pending_student_register_otp']);

            logAuthAction(
                $pdo,
                $newId,
                $regUsername,
                'register',
                "Đăng ký tài khoản Sinh viên mới thành công (đã xác thực OTP email): {$regFullName} ({$regUsername} - {$regEmail})"
            );

            setFlash('success', 'Chúc mừng bạn đã xác thực Email và tạo tài khoản Sinh viên thành công! Bạn có thể đăng nhập ngay.');
            header('Location: login.php?tab=login');
            exit;
        } catch (Throwable $e) {
            error_log('[Verify Register OTP Error] ' . $e->getMessage());
            setFlash('danger', 'Có lỗi xảy ra khi hoàn tất tạo tài khoản. Vui lòng thử lại.');
            header('Location: login.php?tab=register&otp=1');
            exit;
        }
    }

    if ($action === 'resend_register_otp') {
        $pending = $_SESSION['pending_student_register_otp'] ?? null;
        if (!is_array($pending) || empty($pending['challenge_id']) || empty($pending['email'])) {
            unset($_SESSION['pending_student_register_otp']);
            setFlash('danger', 'Không tìm thấy phiên đăng ký đang chờ OTP. Vui lòng điền lại biểu mẫu.');
            header('Location: login.php?tab=register');
            exit;
        }

        try {
            $cooldown = getOtpResendCooldownRemaining($pdo, 'student_register', (string) $pending['email']);
            if ($cooldown > 0) {
                setFlash('danger', "Vui lòng đợi {$cooldown} giây trước khi yêu cầu gửi lại mã OTP.");
                header('Location: login.php?tab=register&otp=1');
                exit;
            }

            $pStmt = $pdo->prepare('SELECT payload_json FROM auth_otps WHERE id = :id LIMIT 1');
            $pStmt->execute([':id' => (int) $pending['challenge_id']]);
            $payloadRaw = $pStmt->fetchColumn();
            $payload    = is_string($payloadRaw) ? json_decode($payloadRaw, true) : null;
            if (!is_array($payload) || empty($payload['password_hash'])) {
                unset($_SESSION['pending_student_register_otp']);
                setFlash('danger', 'Thông tin đăng ký tạm thời đã hết hạn. Vui lòng điền lại biểu mẫu đăng ký.');
                header('Location: login.php?tab=register');
                exit;
            }

            $clientIp  = function_exists('getClientIpAddress') ? getClientIpAddress() : ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
            $challenge = createAuthOtpChallenge(
                $pdo,
                'student_register',
                (string) $pending['email'],
                null,
                $payload,
                $clientIp
            );
            $mailRes = sendStudentOtpEmail(
                (string) $pending['email'],
                (string) ($pending['full_name'] ?? $pending['username'] ?? ''),
                $challenge['otp'],
                'student_register',
                (int) ceil(AUTH_OTP_TTL_SECONDS / 60)
            );

            if (!$mailRes['ok']) {
                invalidateAuthOtpChallenge($pdo, $challenge['id']);
                setFlash('danger', 'Không thể gửi lại mã OTP: ' . ($mailRes['error'] ?: 'Lỗi SMTP.'));
                header('Location: login.php?tab=register&otp=1');
                exit;
            }

            $_SESSION['pending_student_register_otp']['challenge_id'] = $challenge['id'];
            $_SESSION['pending_student_register_otp']['transport']    = $mailRes['transport'];

            $maskedEmail = maskEmailAddress($challenge['email']);
            logAuthAction(
                $pdo,
                null,
                (string) ($pending['username'] ?? ''),
                'register_otp_resent',
                "Đã gửi lại mã OTP đăng ký tới {$maskedEmail} qua {$mailRes['transport']}"
            );

            setFlash('info', buildOtpSentFlashMessage($mailRes['transport'], $maskedEmail, 'hoàn tất đăng ký tài khoản Sinh viên'));
            header('Location: login.php?tab=register&otp=1');
            exit;
        } catch (Throwable $e) {
            error_log('[Resend Register OTP Error] ' . $e->getMessage());
            setFlash('danger', 'Lỗi hệ thống khi gửi lại mã OTP đăng ký.');
            header('Location: login.php?tab=register&otp=1');
            exit;
        }
    }

    if ($action === 'cancel_register_otp') {
        $pending = $_SESSION['pending_student_register_otp'] ?? null;
        if (is_array($pending) && !empty($pending['challenge_id'])) {
            try {
                invalidateAuthOtpChallenge($pdo, (int) $pending['challenge_id']);
            } catch (Throwable $e) {
                error_log('[Cancel Register OTP Error] ' . $e->getMessage());
            }
        }
        unset($_SESSION['pending_student_register_otp']);
        header('Location: login.php?tab=register');
        exit;
    }

    // ==========================================================
    // ACTION: FORGOT PASSWORD STEP 1 - GỬI MÃ OTP QUA EMAIL
    // ==========================================================
    if ($action === 'forgot_request') {
        $username = trim($_POST['username'] ?? '');
        $email    = trim($_POST['email'] ?? '');

        if ($username === '' || $email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            setFlash('danger', 'Vui lòng nhập chính xác Tên đăng nhập (hoặc Mã SV) và Địa chỉ Email đã đăng ký.');
            header('Location: login.php?tab=forgot');
            exit;
        }

        try {
            $stmt = $pdo->prepare(
                'SELECT id, username, full_name, email, role, status
                 FROM users
                 WHERE username = :u AND email = :e
                 LIMIT 1'
            );
            $stmt->execute([':u' => $username, ':e' => $email]);
            $user = $stmt->fetch();

            if (!$user) {
                setFlash('danger', 'Thông tin xác minh không chính xác: Tên đăng nhập (Mã SV) và Email không khớp với tài khoản nào trong hệ thống.');
                header('Location: login.php?tab=forgot');
                exit;
            }

            if (($user['status'] ?? 'active') === 'locked') {
                setFlash('danger', 'Tài khoản của bạn đang bị khóa bởi Quản trị viên hệ thống. Vui lòng liên hệ Admin để được hỗ trợ.');
                header('Location: login.php?tab=forgot');
                exit;
            }

            $displayName = !empty($user['full_name']) ? (string) $user['full_name'] : (string) $user['username'];
            $clientIp    = function_exists('getClientIpAddress') ? getClientIpAddress() : ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
            $challenge   = createAuthOtpChallenge(
                $pdo,
                'password_reset',
                (string) $user['email'],
                (int) $user['id'],
                ['username' => (string) $user['username']],
                $clientIp
            );

            $mailRes = sendStudentOtpEmail(
                (string) $user['email'],
                $displayName,
                $challenge['otp'],
                'password_reset',
                (int) ceil(AUTH_OTP_TTL_SECONDS / 60)
            );

            if (!$mailRes['ok']) {
                invalidateAuthOtpChallenge($pdo, $challenge['id']);
                setFlash('danger', 'Không thể gửi mã OTP đặt lại mật khẩu lúc này: ' . ($mailRes['error'] ?: 'Lỗi SMTP.'));
                header('Location: login.php?tab=forgot');
                exit;
            }

            $_SESSION['pending_password_reset_otp'] = [
                'challenge_id' => $challenge['id'],
                'user_id'      => (int) $user['id'],
                'username'     => (string) $user['username'],
                'full_name'    => $displayName,
                'email'        => $challenge['email'],
                'transport'    => $mailRes['transport'],
            ];

            $maskedEmail = maskEmailAddress($challenge['email']);
            logAuthAction(
                $pdo,
                (int) $user['id'],
                (string) $user['username'],
                'password_reset_otp_sent',
                "Đã gửi mã OTP đặt lại mật khẩu tới {$maskedEmail} qua {$mailRes['transport']}"
            );

            setFlash('info', buildOtpSentFlashMessage($mailRes['transport'], $maskedEmail, 'đặt lại mật khẩu mới'));
            header('Location: login.php?tab=forgot&step=2');
            exit;
        } catch (Throwable $e) {
            error_log('[Forgot Request Error] ' . $e->getMessage());
            setFlash('danger', 'Có lỗi xảy ra khi gửi OTP đặt lại mật khẩu. Vui lòng thử lại sau.');
            header('Location: login.php?tab=forgot');
            exit;
        }
    }

    // ==========================================================
    // ACTION: FORGOT PASSWORD STEP 2 - XÁC THỰC OTP & ĐẶT LẠI MẬT KHẨU
    // ==========================================================
    if ($action === 'forgot_reset') {
        $pending = $_SESSION['pending_password_reset_otp'] ?? null;
        if (!is_array($pending) || empty($pending['challenge_id']) || empty($pending['email']) || empty($pending['user_id'])) {
            unset($_SESSION['pending_password_reset_otp']);
            setFlash('danger', 'Phiên đặt lại mật khẩu qua OTP đã hết hạn. Vui lòng yêu cầu mã mới.');
            header('Location: login.php?tab=forgot');
            exit;
        }

        $otpCode        = trim($_POST['otp_code'] ?? ($_POST['otp'] ?? ''));
        $newPassword    = $_POST['new_password'] ?? '';
        $newPassConfirm = $_POST['new_password_confirm'] ?? '';

        if ($newPassword === '' || strlen($newPassword) < 6) {
            setFlash('danger', 'Mật khẩu mới phải có tối thiểu 6 ký tự.');
            header('Location: login.php?tab=forgot&step=2');
            exit;
        }

        if ($newPassword !== $newPassConfirm) {
            setFlash('danger', 'Xác nhận mật khẩu mới không trùng khớp.');
            header('Location: login.php?tab=forgot&step=2');
            exit;
        }

        try {
            $verifyRes = verifyAuthOtpChallenge(
                $pdo,
                (int) $pending['challenge_id'],
                'password_reset',
                (string) $pending['email'],
                $otpCode
            );

            if (!$verifyRes['ok']) {
                logAuthAction(
                    $pdo,
                    (int) $pending['user_id'],
                    (string) ($pending['username'] ?? 'unknown'),
                    'password_reset_otp_failed',
                    (string) ($verifyRes['error'] ?? 'Xác thực OTP đặt lại mật khẩu thất bại')
                );
                setFlash('danger', (string) $verifyRes['error']);
                header('Location: login.php?tab=forgot&step=2');
                exit;
            }

            $upStmt = $pdo->prepare(
                'UPDATE users
                 SET password = :password,
                     reset_token = NULL,
                     reset_expires_at = NULL,
                     remember_token = NULL
                 WHERE id = :id AND status = "active"'
            );
            $upStmt->execute([
                ':password' => password_hash($newPassword, PASSWORD_DEFAULT),
                ':id'       => (int) $pending['user_id'],
            ]);

            if ($upStmt->rowCount() !== 1) {
                unset($_SESSION['pending_password_reset_otp']);
                setFlash('danger', 'Không thể cập nhật mật khẩu vì tài khoản không tồn tại hoặc đã bị khóa.');
                header('Location: login.php?tab=forgot');
                exit;
            }

            $clientIp = function_exists('getClientIpAddress') ? getClientIpAddress() : ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
            clearFailedLoginAttempts($pdo, (string) $pending['username'], $clientIp);
            clearFailedLoginAttempts($pdo, (string) $pending['email'], $clientIp);

            $userIdForLog   = (int) $pending['user_id'];
            $usernameForLog = (string) ($pending['username'] ?? '');
            unset($_SESSION['pending_password_reset_otp']);

            logAuthAction(
                $pdo,
                $userIdForLog,
                $usernameForLog,
                'password_reset',
                'Khôi phục và đặt lại mật khẩu mới thành công qua mã OTP email'
            );

            setFlash('success', 'Mật khẩu đã được đặt lại thành công! Bạn có thể đăng nhập ngay bằng mật khẩu mới.');
            header('Location: login.php?tab=login');
            exit;
        } catch (Throwable $e) {
            error_log('[Forgot Reset Error] ' . $e->getMessage());
            setFlash('danger', 'Lỗi hệ thống khi đặt lại mật khẩu. Vui lòng thử lại sau.');
            header('Location: login.php?tab=forgot&step=2');
            exit;
        }
    }

    if ($action === 'resend_forgot_otp') {
        $pending = $_SESSION['pending_password_reset_otp'] ?? null;
        if (!is_array($pending) || empty($pending['email']) || empty($pending['user_id'])) {
            unset($_SESSION['pending_password_reset_otp']);
            setFlash('danger', 'Không tìm thấy phiên khôi phục mật khẩu đang chờ OTP.');
            header('Location: login.php?tab=forgot');
            exit;
        }

        try {
            $cooldown = getOtpResendCooldownRemaining($pdo, 'password_reset', (string) $pending['email']);
            if ($cooldown > 0) {
                setFlash('danger', "Vui lòng đợi {$cooldown} giây trước khi yêu cầu gửi lại mã OTP.");
                header('Location: login.php?tab=forgot&step=2');
                exit;
            }

            $clientIp  = function_exists('getClientIpAddress') ? getClientIpAddress() : ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
            $challenge = createAuthOtpChallenge(
                $pdo,
                'password_reset',
                (string) $pending['email'],
                (int) $pending['user_id'],
                ['username' => (string) ($pending['username'] ?? '')],
                $clientIp
            );
            $mailRes = sendStudentOtpEmail(
                (string) $pending['email'],
                (string) ($pending['full_name'] ?? $pending['username'] ?? ''),
                $challenge['otp'],
                'password_reset',
                (int) ceil(AUTH_OTP_TTL_SECONDS / 60)
            );

            if (!$mailRes['ok']) {
                invalidateAuthOtpChallenge($pdo, $challenge['id']);
                setFlash('danger', 'Không thể gửi lại mã OTP: ' . ($mailRes['error'] ?: 'Lỗi SMTP.'));
                header('Location: login.php?tab=forgot&step=2');
                exit;
            }

            $_SESSION['pending_password_reset_otp']['challenge_id'] = $challenge['id'];
            $_SESSION['pending_password_reset_otp']['transport']    = $mailRes['transport'];

            $maskedEmail = maskEmailAddress($challenge['email']);
            logAuthAction(
                $pdo,
                (int) $pending['user_id'],
                (string) ($pending['username'] ?? ''),
                'password_reset_otp_resent',
                "Đã gửi lại mã OTP đặt lại mật khẩu tới {$maskedEmail} qua {$mailRes['transport']}"
            );

            setFlash('info', buildOtpSentFlashMessage($mailRes['transport'], $maskedEmail, 'đặt lại mật khẩu mới'));
            header('Location: login.php?tab=forgot&step=2');
            exit;
        } catch (Throwable $e) {
            error_log('[Resend Forgot OTP Error] ' . $e->getMessage());
            setFlash('danger', 'Lỗi hệ thống khi gửi lại mã OTP đặt lại mật khẩu.');
            header('Location: login.php?tab=forgot&step=2');
            exit;
        }
    }

    if ($action === 'cancel_forgot_otp') {
        $pending = $_SESSION['pending_password_reset_otp'] ?? null;
        if (is_array($pending) && !empty($pending['challenge_id'])) {
            try {
                invalidateAuthOtpChallenge($pdo, (int) $pending['challenge_id']);
            } catch (Throwable $e) {
                error_log('[Cancel Forgot OTP Error] ' . $e->getMessage());
            }
        }
        unset($_SESSION['pending_password_reset_otp']);
        header('Location: login.php?tab=forgot');
        exit;
    }

    // Fallback: Sinh viên mất quyền truy cập email gửi yêu cầu Admin CNTT cấp lại mật khẩu thủ công
    if ($action === 'manual_reset_request') {
        $username = trim((string) ($_POST['username'] ?? ''));
        $contactEmail = trim((string) ($_POST['contact_email'] ?? ''));
        $reason = trim((string) ($_POST['reason'] ?? ''));

        if ($username === '' || $contactEmail === '' || !filter_var($contactEmail, FILTER_VALIDATE_EMAIL)) {
            setFlash('danger', 'Vui lòng nhập đầy đủ Tên đăng nhập / MSSV và Email liên hệ hợp lệ để gửi yêu cầu CNTT.');
            header('Location: login.php?tab=forgot');
            exit;
        }

        try {
            $uStmt = $pdo->prepare(
                "SELECT id, username, full_name, role, status
                 FROM users
                 WHERE username = :u AND status = 'active'
                 LIMIT 1"
            );
            $uStmt->execute([':u' => $username]);
            $uRow = $uStmt->fetch(PDO::FETCH_ASSOC);

            if (!$uRow || ($uRow['role'] ?? '') === 'admin') {
                setFlash('danger', 'Không tìm thấy tài khoản sinh viên hợp lệ với Tên đăng nhập / MSSV đã nhập.');
                header('Location: login.php?tab=forgot');
                exit;
            }

            $uid = (int) $uRow['id'];
            $dupStmt = $pdo->prepare("SELECT COUNT(*) FROM password_reset_requests WHERE user_id = :uid AND status = 'pending'");
            $dupStmt->execute([':uid' => $uid]);
            if ((int) $dupStmt->fetchColumn() > 0) {
                setFlash('info', 'Tài khoản này đã có yêu cầu cấp lại mật khẩu đang chờ Bộ phận CNTT xử lý.');
                header('Location: login.php?tab=forgot');
                exit;
            }

            $note = $reason !== '' ? mb_substr($reason, 0, 240, 'UTF-8') : 'Sinh viên không truy cập được email nhận OTP';
            $insReq = $pdo->prepare(
                "INSERT INTO password_reset_requests (user_id, username, full_name, email, status, admin_note, created_at)
                 VALUES (:uid, :uname, :fn, :em, 'pending', :note, NOW())"
            );
            $insReq->execute([
                ':uid'   => $uid,
                ':uname' => (string) $uRow['username'],
                ':fn'    => (string) ($uRow['full_name'] ?: $uRow['username']),
                ':em'    => $contactEmail,
                ':note'  => $note,
            ]);

            logAuthAction($pdo, $uid, (string) $uRow['username'], 'manual_reset_requested', "Gửi yêu cầu CNTT cấp lại mật khẩu thủ công tới {$contactEmail}");
            setFlash('success', 'Đã gửi yêu cầu cấp lại mật khẩu tới Quản trị viên CNTT. Sau khi xác minh, mật khẩu tạm sẽ được cấp và gửi qua email liên hệ mới của bạn.');
            header('Location: login.php?tab=login');
            exit;
        } catch (Throwable $e) {
            error_log('[Manual Reset Request Error] ' . $e->getMessage());
            setFlash('danger', 'Không thể gửi yêu cầu cấp lại mật khẩu lúc này.');
            header('Location: login.php?tab=forgot');
            exit;
        }
    }
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$pendingRegisterOtp = is_array($_SESSION['pending_student_register_otp'] ?? null) ? $_SESSION['pending_student_register_otp'] : null;
$pendingForgotOtp   = is_array($_SESSION['pending_password_reset_otp'] ?? null) ? $_SESSION['pending_password_reset_otp'] : null;

// ── Dữ liệu công khai hiển thị trên trang cổng xác thực ───────
$publicMaintenances = [];
$publicIncidents    = [];

try {
    $maintStmt = $pdo->query(
        'SELECT m.id, m.title, m.status, m.scheduled_at, m.expected_end,
                GROUP_CONCAT(DISTINCT s.name ORDER BY s.sort_order ASC SEPARATOR ", ") AS affected_services
         FROM maintenances m
         LEFT JOIN maintenance_services ms ON ms.maintenance_id = m.id
         LEFT JOIN services s ON s.id = ms.service_id
         WHERE m.status IN ("in_progress", "scheduled")
         GROUP BY m.id, m.title, m.status, m.scheduled_at, m.expected_end
         ORDER BY FIELD(m.status, "in_progress", "scheduled"), m.scheduled_at ASC
         LIMIT 3'
    );
    if ($maintStmt) {
        $publicMaintenances = $maintStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    $incStmt = $pdo->query(
        'SELECT i.id, i.title, i.severity, i.status, i.started_at,
                GROUP_CONCAT(DISTINCT s.name ORDER BY s.sort_order ASC SEPARATOR ", ") AS affected_services
         FROM incidents i
         LEFT JOIN incident_services ins ON ins.incident_id = i.id
         LEFT JOIN services s ON s.id = ins.service_id
         WHERE i.status != "resolved"
         GROUP BY i.id, i.title, i.severity, i.status, i.started_at
         ORDER BY FIELD(i.severity, "critical", "major", "minor"), i.started_at DESC
         LIMIT 3'
    );
    if ($incStmt) {
        $publicIncidents = $incStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
} catch (Throwable $e) {
    error_log('[Public Auth Bulletin Query Error] ' . $e->getMessage());
}

?>
<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover" />
  <title>Cổng Xác Thực – UTH STATUS</title>
  <meta name="robots" content="noindex, nofollow" />
  <meta name="theme-color" content="#0F6E66" />
  <meta name="mobile-web-app-capable" content="yes" />
  <meta name="apple-mobile-web-app-capable" content="yes" />
  <meta name="apple-mobile-web-app-status-bar-style" content="default" />
  <link rel="manifest" href="../manifest.json" />
  <link rel="icon" type="image/x-icon" href="../favicon.ico" />
  <link rel="apple-touch-icon" sizes="180x180" href="../assets/img/icons/apple-touch-icon.png" />
  
  <!-- CSS Frameworks & Typography -->
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" />
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" />
  <link rel="stylesheet" href="../assets/css/style.css?v=2.3" />
  <!-- AI Chatbot Stylesheet -->
  <link rel="stylesheet" href="../assets/css/ai_chat.css?v=3.0" />
  
  <style>
    :root {
      --auth-brand: #007a78;
      --auth-brand-dark: #006764;
      --auth-brand-light: #0d9488;
      --auth-brand-soft: #e6f4f1;
    }

    html,
    body {
      height: 100%;
      margin: 0;
      padding: 0;
    }

    body {
      min-height: 100vh;
      height: 100dvh;
      display: flex;
      align-items: stretch;
      justify-content: center;
      background-color: #e2e8f0;
      font-family: var(--font-family);
      color: var(--text-primary);
      overflow: hidden;
    }

    /* Full-Screen Bright Daylight UTH Campus Background */
    .auth-bg-layer {
      position: fixed;
      inset: 0;
      z-index: 0;
      pointer-events: none;
      overflow: hidden;
      background-color: #e2e8f0;
    }

    .auth-bg-img {
      width: 100%;
      height: 100%;
      display: block;
      object-fit: cover;
      object-position: right top;
    }

    .auth-bg-scrim {
      position: absolute;
      inset: 0;
      background: linear-gradient(
        180deg,
        rgba(255, 255, 255, 0.0) 0%,
        rgba(255, 255, 255, 0.03) 50%,
        rgba(15, 23, 42, 0.14) 100%
      );
    }

    .auth-wrapper {
      --auth-logo-safe-top: clamp(24px, 4vh, 44px);
      --auth-safe-bottom: clamp(14px, 2.2vh, 26px);
      position: relative;
      z-index: 1;
      width: 100%;
      max-width: 1340px;
      height: 100%;
      margin: 0 auto;
      box-sizing: border-box;
      display: flex;
      align-items: flex-end;
      padding: var(--auth-logo-safe-top) clamp(1.5rem, 3vw, 2.5rem) var(--auth-safe-bottom);
    }

    .auth-viewport {
      width: 100%;
      display: grid;
      grid-template-columns: minmax(0, 1.38fr) minmax(375px, 420px);
      gap: clamp(1.25rem, 2.5vw, 2.25rem);
      align-items: end;
    }

    /* Compact Low-Profile Editorial Notice Card (Leaves UTH Facade Unobstructed) */
    .auth-stage-info {
      display: flex;
      align-items: flex-end;
      min-width: 0;
    }

    .auth-notice-board {
      width: 100%;
      max-height: calc(100dvh - var(--auth-logo-safe-top) - var(--auth-safe-bottom));
      overflow-y: auto;
      scrollbar-width: thin;
      background: rgba(255, 255, 255, 0.88);
      backdrop-filter: blur(16px) saturate(135%);
      -webkit-backdrop-filter: blur(16px) saturate(135%);
      border: 1px solid rgba(255, 255, 255, 0.9);
      border-radius: 18px;
      padding: 0.9rem 1.2rem;
      box-shadow: 0 14px 36px rgba(15, 23, 42, 0.14);
    }

    .auth-notice-head {
      border-left: 3px solid var(--auth-brand);
      padding-left: 0.65rem;
      padding-bottom: 0.55rem;
      margin-bottom: 0.65rem;
      border-bottom: 1px solid rgba(15, 23, 42, 0.08);
    }

    .auth-hero-title {
      font-size: 0.98rem;
      font-weight: 800;
      line-height: 1.26;
      letter-spacing: -0.2px;
      margin: 0 0 0.14rem 0;
      color: #0f172a;
    }

    .auth-hero-desc {
      font-size: 0.77rem;
      line-height: 1.38;
      color: #475569;
      margin: 0;
    }

    .auth-bulletin-grid {
      display: grid;
      grid-template-columns: repeat(2, minmax(0, 1fr));
      gap: 1.25rem;
    }

    .auth-bulletin-card {
      display: flex;
      flex-direction: column;
      gap: 0.55rem;
      min-width: 0;
    }

    .auth-bulletin-card + .auth-bulletin-card {
      border-left: 1px solid rgba(15, 23, 42, 0.08);
      padding-left: 1.25rem;
    }

    .auth-bulletin-header {
      display: flex;
      align-items: center;
      gap: 0.45rem;
    }

    .auth-bulletin-dot {
      width: 7px;
      height: 7px;
      border-radius: 50%;
      flex-shrink: 0;
    }

    .auth-bulletin-title {
      font-size: 0.72rem;
      font-weight: 800;
      text-transform: uppercase;
      letter-spacing: 0.55px;
      color: #334155;
      margin: 0;
    }

    .auth-bulletin-list {
      display: flex;
      flex-direction: column;
      gap: 0.52rem;
    }

    .auth-bulletin-item {
      border-left: 3px solid #cbd5e1;
      padding: 0.12rem 0 0.12rem 0.65rem;
    }

    .auth-bulletin-item.is-warning {
      border-left-color: #d97706;
    }

    .auth-bulletin-item.is-info {
      border-left-color: #0284c7;
    }

    .auth-bulletin-item.is-danger {
      border-left-color: #dc2626;
    }

    .auth-bulletin-item-title {
      font-size: 0.81rem;
      font-weight: 700;
      color: #0f172a;
      line-height: 1.32;
      white-space: nowrap;
      overflow: hidden;
      text-overflow: ellipsis;
      margin-bottom: 0.16rem;
    }

    .auth-bulletin-meta {
      font-size: 0.71rem;
      color: #475569;
      line-height: 1.32;
      white-space: nowrap;
      overflow: hidden;
      text-overflow: ellipsis;
    }

    .auth-bulletin-status {
      font-weight: 700;
    }

    .auth-bulletin-item.is-warning .auth-bulletin-status {
      color: #b45309;
    }

    .auth-bulletin-item.is-info .auth-bulletin-status {
      color: #0369a1;
    }

    .auth-bulletin-item.is-danger .auth-bulletin-status {
      color: #b91c1c;
    }

    .auth-bulletin-empty {
      font-size: 0.77rem;
      color: #475569;
      padding: 0.25rem 0;
      display: flex;
      align-items: center;
      gap: 0.45rem;
    }

    /* Right Column Matching Frosted Daylight Form Card */
    .auth-card-wrap {
      display: flex;
      align-items: flex-end;
      justify-content: flex-end;
    }

    .auth-card {
      width: 100%;
      max-height: calc(100dvh - var(--auth-logo-safe-top) - var(--auth-safe-bottom));
      display: flex;
      flex-direction: column;
      justify-content: flex-start;
      background: rgba(255, 255, 255, 0.88);
      backdrop-filter: blur(16px) saturate(135%);
      -webkit-backdrop-filter: blur(16px) saturate(135%);
      border: 1px solid rgba(255, 255, 255, 0.9);
      border-radius: 18px;
      padding: 1.15rem 1.45rem;
      position: relative;
      overflow-x: hidden;
      overflow-y: auto;
      scrollbar-width: thin;
      box-shadow: 0 14px 36px rgba(15, 23, 42, 0.14);
      transition: all 0.2s ease;
    }

    .auth-card::-webkit-scrollbar,
    .auth-notice-board::-webkit-scrollbar {
      width: 5px;
    }

    .auth-card::-webkit-scrollbar-thumb,
    .auth-notice-board::-webkit-scrollbar-thumb {
      background: rgba(100, 116, 139, 0.35);
      border-radius: 999px;
    }

    .auth-card .alert-dismissible {
      padding-right: 2.5rem !important;
    }

    .auth-card .input-group {
      background-color: rgba(255, 255, 255, 0.92);
    }

    .auth-card .testing-box {
      background: rgba(255, 255, 255, 0.68);
      border-color: rgba(15, 23, 42, 0.12);
      margin-top: 0.7rem;
      padding: 0.55rem 0.8rem;
      font-size: 0.74rem;
    }

    /* Brand Header */
    .brand-badge {
      width: auto;
      height: 44px;
      padding: 8px 16px;
      background-color: #ffffff;
      border: 1px solid #d5e5e2;
      border-radius: 10px;
      box-shadow: 0 2px 6px rgba(15, 110, 102, 0.08);
      display: inline-flex;
      align-items: center;
      justify-content: center;
      margin: 0 auto 0.45rem auto;
    }

    .brand-badge img {
      height: 24px;
      width: auto;
      display: block;
      object-fit: contain;
    }

    .auth-title {
      font-weight: 800;
      font-size: 1.16rem;
      letter-spacing: -0.4px;
      color: var(--text-primary);
      margin-bottom: 0.1rem;
    }

    .auth-subtitle {
      font-size: 0.76rem;
      color: #475569;
    }

    .auth-brand-header {
      margin-bottom: 0.7rem;
    }

    /* Keep floating AI assistant compact on login so it never overlaps the form */
    .utc-ai-launcher {
      bottom: 14px;
      right: 14px;
    }

    .utc-ai-btn {
      width: 48px;
      height: 48px;
      font-size: 20px;
    }

    .utc-ai-pill-label {
      opacity: 0;
      pointer-events: none;
      transform: translateX(6px);
      transition: opacity 0.2s ease, transform 0.2s ease;
    }

    .utc-ai-launcher:hover .utc-ai-pill-label {
      opacity: 1;
      transform: translateX(0);
    }

    .auth-uth-logo-left {
      position: fixed;
      top: 18px;
      left: 22px;
      z-index: 4;
      height: clamp(46px, 6.2vh, 62px);
      width: auto;
      border-radius: 999px;
      box-shadow: 0 8px 24px rgba(15, 23, 42, 0.16);
      background: #ffffff;
      pointer-events: none;
    }

    @media (max-width: 1080px) {
      .auth-uth-logo-left {
        top: 12px;
        left: 14px;
        height: 44px;
      }

      .auth-wrapper {
        padding-top: 4.5rem !important;
      }
      html,
      body {
        height: auto;
        overflow-y: auto;
      }

      .auth-wrapper {
        height: auto;
        align-items: flex-start;
        padding: 1.25rem 1rem 5rem;
      }

      .auth-viewport {
        grid-template-columns: 1fr;
        gap: 1.25rem;
      }

      .auth-card-wrap {
        order: 1;
        justify-content: center;
      }

      .auth-card,
      .auth-notice-board {
        max-height: none;
        overflow: visible;
      }

      .auth-card {
        max-width: 520px;
      }

      .auth-stage-info {
        order: 2;
      }
    }

    @media (max-width: 640px) {
      .auth-bulletin-grid {
        grid-template-columns: 1fr;
        gap: 0.9rem;
      }

      .auth-bulletin-card + .auth-bulletin-card {
        border-left: none;
        padding-left: 0;
        border-top: 1px solid rgba(15, 23, 42, 0.08);
        padding-top: 0.85rem;
      }

      .auth-card {
        padding: 1.5rem 1.25rem;
      }

      .form-control,
      .form-select {
        font-size: 16px !important;
      }
    }

    /* Navigation Tab Pills */
    .auth-nav-pills {
      background: rgba(241, 245, 249, 0.8);
      border-radius: 11px;
      padding: 3px;
      display: flex;
      margin-bottom: 0.85rem;
      border: 1px solid rgba(15, 23, 42, 0.08);
      gap: 3px;
    }

    .auth-nav-link {
      flex: 1;
      text-align: center;
      border: none;
      background: transparent;
      color: var(--text-secondary);
      font-size: 0.79rem;
      font-weight: 600;
      padding: 0.44rem 0.35rem;
      border-radius: 8px;
      cursor: pointer;
      transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
      display: flex;
      align-items: center;
      justify-content: center;
      gap: 5px;
      text-decoration: none;
    }

    .auth-nav-link:hover {
      color: var(--auth-brand);
      background: rgba(255, 255, 255, 0.6);
    }

    .auth-nav-link.active {
      background: #ffffff;
      color: var(--auth-brand);
      box-shadow: 0 2px 8px rgba(0, 0, 0, 0.08);
      font-weight: 700;
    }

    /* Tab Panes */
    .tab-pane {
      display: none;
      animation: fadeInTab 0.25s ease-in-out forwards;
    }

    .tab-pane.active {
      display: block;
    }

    @keyframes fadeInTab {
      from {
        opacity: 0;
        transform: translateY(6px);
      }
      to {
        opacity: 1;
        transform: translateY(0);
      }
    }

    /* Form Inputs */
    .form-label {
      font-size: 0.73rem;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: 0.45px;
      color: var(--text-secondary);
      margin-bottom: 0.25rem;
    }

    .input-group {
      border-radius: 10px;
      overflow: hidden;
      border: 1px solid var(--border-color);
      transition: border-color 0.2s, box-shadow 0.2s;
      background-color: #ffffff;
    }

    .input-group:focus-within {
      border-color: var(--auth-brand-light);
      box-shadow: 0 0 0 3px rgba(13, 148, 136, 0.15);
    }

    .input-group-text {
      background-color: #f8fafc;
      border: none;
      color: #94a3b8;
      font-size: 0.88rem;
      padding-left: 0.75rem;
      padding-right: 0.75rem;
    }

    .form-control {
      border: none;
      font-size: 0.86rem;
      padding: 0.5rem 0.7rem;
      color: var(--text-primary);
      box-shadow: none !important;
    }

    .form-control::placeholder {
      color: #cbd5e1;
      font-size: 0.85rem;
    }

    .btn-toggle-pwd {
      background: transparent;
      border: none;
      color: #94a3b8;
      padding: 0 0.85rem;
      cursor: pointer;
      display: flex;
      align-items: center;
      transition: color 0.15s;
    }

    .btn-toggle-pwd:hover {
      color: var(--auth-brand);
    }

    /* Submit Button */
    .btn-auth-submit {
      background-color: var(--auth-brand);
      border: 1px solid var(--auth-brand);
      color: #ffffff;
      font-weight: 700;
      font-size: 0.88rem;
      padding: 0.58rem 1.1rem;
      border-radius: 10px;
      width: 100%;
      display: flex;
      align-items: center;
      justify-content: center;
      gap: 8px;
      box-shadow: 0 4px 12px rgba(0, 122, 120, 0.2);
      transition: all 0.2s;
    }

    .btn-auth-submit:hover {
      background-color: var(--auth-brand-dark);
      border-color: var(--auth-brand-dark);
      color: #ffffff;
      transform: translateY(-1px);
      box-shadow: 0 6px 16px rgba(0, 122, 120, 0.28);
    }

    .btn-auth-submit:active {
      transform: translateY(0);
    }

    /* Password Strength Meter */
    .strength-meter-container {
      margin-top: 0.4rem;
    }

    .strength-bars {
      display: flex;
      gap: 4px;
      height: 4px;
      margin-bottom: 0.35rem;
    }

    .strength-bar {
      flex: 1;
      height: 100%;
      background-color: #e2e8f0;
      border-radius: 2px;
      transition: background-color 0.3s ease;
    }

    .strength-text {
      font-size: 0.72rem;
      color: var(--text-muted);
      display: flex;
      justify-content: space-between;
      align-items: center;
    }

    .strength-label {
      font-weight: 700;
    }

    /* Match Feedback */
    .match-feedback {
      font-size: 0.73rem;
      margin-top: 0.35rem;
      font-weight: 600;
      display: flex;
      align-items: center;
      gap: 4px;
    }

    /* Role Hint & Testing Badge */
    .testing-box {
      background: #f8fafc;
      border: 1px dashed var(--border-color);
      border-radius: 12px;
      padding: 0.85rem 1rem;
      font-size: 0.77rem;
      color: var(--text-secondary);
      margin-top: 1.5rem;
    }

    .testing-pill {
      font-size: 0.72rem;
      padding: 0.2rem 0.5rem;
      border-radius: 6px;
      background: #ffffff;
      border: 1px solid #cbd5e1;
      color: var(--text-primary);
      cursor: pointer;
      transition: all 0.15s;
    }

    .testing-pill:hover {
      background: var(--auth-brand-soft);
      border-color: var(--auth-brand-light);
      color: var(--auth-brand-dark);
    }

    /* Step indicator for Forgot Password */
    .step-indicator {
      display: flex;
      align-items: center;
      justify-content: center;
      gap: 8px;
      margin-bottom: 1.25rem;
    }

    .step-dot {
      width: 28px;
      height: 28px;
      border-radius: 50%;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 0.75rem;
      font-weight: 700;
      background: #e2e8f0;
      color: var(--text-muted);
      transition: all 0.2s;
    }

    .step-dot.active {
      background: var(--auth-brand);
      color: #ffffff;
      box-shadow: 0 2px 6px rgba(0, 122, 120, 0.25);
    }

    .step-dot.completed {
      background: #10b981;
      color: #ffffff;
    }

    .step-line {
      width: 36px;
      height: 2px;
      background: #e2e8f0;
    }

    .step-line.active {
      background: var(--auth-brand);
    }

    .otp-input {
      font-family: ui-monospace, SFMono-Regular, Consolas, "Liberation Mono", monospace;
      letter-spacing: 8px;
      font-size: 1.4rem;
      font-weight: 700;
      text-align: center;
      padding: 0.75rem;
    }

    .tracking-wider {
      letter-spacing: 2px;
    }
  </style>
</head>
<body>

<?php
$heroCaptions = [
    'login'    => 'Theo dõi tình trạng hoạt động các dịch vụ CNTT trọng yếu, sự cố tức thời và lịch bảo trì hệ thống theo thời gian thực.',
    'register' => 'Đăng ký tài khoản Sinh viên UTH bằng email trường (@ut.edu.vn) và xác thực bằng mã OTP 6 chữ số để sử dụng đầy đủ tính năng.',
    'forgot'   => 'Khôi phục mật khẩu nhanh chóng và an toàn bằng mã OTP 6 chữ số gửi về email đã đăng ký.',
];
$initialHeroCaption = $heroCaptions[$activeTab] ?? $heroCaptions['login'];

$maintStatusMeta = [
    'in_progress' => ['label' => 'Đang bảo trì', 'class' => 'is-warning'],
    'scheduled'   => ['label' => 'Sắp diễn ra', 'class' => 'is-info'],
];
$incSeverityMeta = [
    'critical' => ['label' => 'Nghiêm trọng', 'class' => 'is-danger'],
    'major'    => ['label' => 'Ảnh hưởng', 'class' => 'is-warning'],
    'minor'    => ['label' => 'Lưu ý', 'class' => 'is-info'],
];
$incStatusLabels = [
    'investigating' => 'Đang điều tra',
    'identified'    => 'Đã xác định',
    'monitoring'    => 'Đang theo dõi',
];
?>
  <!-- Full-Screen UTH Campus Backdrop -->
  <div class="auth-bg-layer" aria-hidden="true">
    <img
      src="../assets/img/uth-campus.jpg"
      alt="Trường Đại học Giao thông Vận tải Thành phố Hồ Chí Minh (UTH)"
      class="auth-bg-img"
    />
    <div class="auth-bg-scrim"></div>
  </div>
  <img
    src="../assets/img/uth-logo-badge.png"
    alt="Logo Trường Đại học Giao thông Vận tải TP.HCM (UTH)"
    class="auth-uth-logo-left"
  />

  <div class="auth-wrapper">
    <div class="auth-viewport">

      <!-- Left Stage: Low-Profile Editorial Notice Card -->
      <section class="auth-stage-info" aria-label="Thông tin hệ thống UTH STATUS">
        <div class="auth-notice-board">
          <div class="auth-notice-head">
            <h2 class="auth-hero-title">Đại học Giao thông Vận tải TP.HCM</h2>
            <p class="auth-hero-desc" id="authHeroCaption"><?= htmlspecialchars($initialHeroCaption) ?></p>
          </div>

          <div class="auth-bulletin-grid">
            <!-- Upcoming / Active Maintenances -->
            <div class="auth-bulletin-card">
              <div class="auth-bulletin-header">
                <span class="auth-bulletin-dot" style="background:#d97706;"></span>
                <h3 class="auth-bulletin-title">Lịch bảo trì sắp tới</h3>
              </div>
              <div class="auth-bulletin-list">
                <?php if (empty($publicMaintenances)): ?>
                  <div class="auth-bulletin-empty">
                    <i class="fa-regular fa-circle-check text-success"></i>
                    <span>Hiện chưa có lịch bảo trì dự kiến nào.</span>
                  </div>
                <?php else: ?>
                  <?php foreach (array_slice($publicMaintenances, 0, 2) as $mItem):
                    $mMeta  = $maintStatusMeta[$mItem['status']] ?? ['label' => 'Dự kiến', 'class' => 'is-info'];
                    $mStart = !empty($mItem['scheduled_at']) ? date('d/m H:i', strtotime((string) $mItem['scheduled_at'])) : '';
                    $mEnd   = !empty($mItem['expected_end']) ? date('H:i d/m', strtotime((string) $mItem['expected_end'])) : '';
                    $mMetaParts = [$mMeta['label']];
                    if ($mStart !== '') {
                        $mMetaParts[] = $mStart . ($mEnd !== '' ? ' – ' . $mEnd : '');
                    }
                    if (!empty($mItem['affected_services'])) {
                        $mMetaParts[] = (string) $mItem['affected_services'];
                    }
                  ?>
                    <div class="auth-bulletin-item <?= $mMeta['class'] ?>">
                      <div class="auth-bulletin-item-title" title="<?= htmlspecialchars((string) $mItem['title']) ?>">
                        <?= htmlspecialchars((string) $mItem['title']) ?>
                      </div>
                      <div class="auth-bulletin-meta">
                        <span class="auth-bulletin-status"><?= htmlspecialchars($mMetaParts[0]) ?></span>
                        <?php if (count($mMetaParts) > 1): ?>
                          <span> &middot; <?= htmlspecialchars(implode(' · ', array_slice($mMetaParts, 1))) ?></span>
                        <?php endif; ?>
                      </div>
                    </div>
                  <?php endforeach; ?>
                <?php endif; ?>
              </div>
            </div>

            <!-- Active Incidents & Announcements -->
            <div class="auth-bulletin-card">
              <div class="auth-bulletin-header">
                <span class="auth-bulletin-dot" style="background:#0284c7;"></span>
                <h3 class="auth-bulletin-title">Thông báo &amp; Sự cố</h3>
              </div>
              <div class="auth-bulletin-list">
                <?php if (empty($publicIncidents)): ?>
                  <div class="auth-bulletin-empty">
                    <i class="fa-solid fa-shield-check text-success"></i>
                    <span>Mọi phân hệ CNTT hiện hoạt động bình thường.</span>
                  </div>
                <?php else: ?>
                  <?php foreach (array_slice($publicIncidents, 0, 2) as $incItem):
                    $iMeta   = $incSeverityMeta[$incItem['severity']] ?? ['label' => 'Thông báo', 'class' => 'is-info'];
                    $iStatus = $incStatusLabels[$incItem['status']] ?? 'Đang cập nhật';
                    $iTime   = !empty($incItem['started_at']) ? date('d/m H:i', strtotime((string) $incItem['started_at'])) : '';
                    $iMetaParts = [$iMeta['label'], $iStatus . ($iTime !== '' ? ' (' . $iTime . ')' : '')];
                    if (!empty($incItem['affected_services'])) {
                        $iMetaParts[] = (string) $incItem['affected_services'];
                    }
                  ?>
                    <div class="auth-bulletin-item <?= $iMeta['class'] ?>">
                      <div class="auth-bulletin-item-title" title="<?= htmlspecialchars((string) $incItem['title']) ?>">
                        <?= htmlspecialchars((string) $incItem['title']) ?>
                      </div>
                      <div class="auth-bulletin-meta">
                        <span class="auth-bulletin-status"><?= htmlspecialchars($iMetaParts[0]) ?></span>
                        <span> &middot; <?= htmlspecialchars(implode(' · ', array_slice($iMetaParts, 1))) ?></span>
                      </div>
                    </div>
                  <?php endforeach; ?>
                <?php endif; ?>
              </div>
            </div>
          </div>
        </div>
      </section>

      <!-- Right Column: Authentication Tabs & Forms -->
      <div class="auth-card-wrap">
        <div class="auth-card">
      
      <!-- Brand Header -->
      <div class="text-center auth-brand-header">
        <div class="brand-badge">
          <img src="../assets/img/uth-mark.png" alt="Logo UTH" />
        </div>
        <h1 class="auth-title">UTH STATUS</h1>
        <p class="auth-subtitle mb-0">Hệ Thống Theo Dõi Trạng Thái & Lịch Dịch Vụ</p>
      </div>

      <!-- Navigation Tabs -->
      <div class="auth-nav-pills" role="tablist">
        <button type="button" class="auth-nav-link <?= $activeTab === 'login' ? 'active' : '' ?>" id="tab-btn-login" onclick="switchAuthTab('login')">
          <i class="fa-solid fa-right-to-bracket"></i>
          <span>Đăng nhập</span>
        </button>
        <button type="button" class="auth-nav-link <?= $activeTab === 'register' ? 'active' : '' ?>" id="tab-btn-register" onclick="switchAuthTab('register')">
          <i class="fa-solid fa-user-plus"></i>
          <span>Đăng ký SV</span>
        </button>
        <button type="button" class="auth-nav-link <?= $activeTab === 'forgot' ? 'active' : '' ?>" id="tab-btn-forgot" onclick="switchAuthTab('forgot')">
          <i class="fa-solid fa-key"></i>
          <span>Quên MK</span>
        </button>
      </div>

      <!-- Flash Message Notification -->
      <?php if ($flash): ?>
        <div class="alert alert-<?= htmlspecialchars($flash['type']) ?> alert-dismissible fade show py-2 px-3 small d-flex align-items-start gap-2 mb-3 shadow-sm" role="alert">
          <div class="pt-1">
            <?php if ($flash['type'] === 'success'): ?>
              <i class="fa-solid fa-circle-check text-success fs-6"></i>
            <?php elseif ($flash['type'] === 'info'): ?>
              <i class="fa-solid fa-circle-info text-info fs-6"></i>
            <?php else: ?>
              <i class="fa-solid fa-circle-exclamation text-danger fs-6"></i>
            <?php endif; ?>
          </div>
          <div class="flex-grow-1">
            <?= htmlspecialchars((string) $flash['message'], ENT_QUOTES, 'UTF-8') ?>
          </div>
          <button type="button" class="btn-close py-2" data-bs-dismiss="alert" aria-label="Đóng"></button>
        </div>
      <?php endif; ?>

      <!-- ======================================================== -->
      <!-- TAB 1: ĐĂNG NHẬP (LOGIN)                                  -->
      <!-- ======================================================== -->
      <div class="tab-pane <?= $activeTab === 'login' ? 'active' : '' ?>" id="pane-login">
        <?php if (!empty($siteLockState['locked']) && $isAdminAccess): ?>
          <div class="alert alert-warning py-2 px-3 small mb-3 border-warning">
            <i class="fa-solid fa-lock me-1 text-danger"></i>
            <strong>Đang bảo trì hệ thống:</strong> Đường link công khai đang tạm khóa với sinh viên/khách. Chỉ Quản trị viên được phép đăng nhập.
          </div>
        <?php endif; ?>
        <form method="POST" action="login.php<?= $isAdminAccess ? '?admin_access=1' : '' ?>" novalidate>
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>" />
          <input type="hidden" name="action" value="login" />
          <?php if ($isAdminAccess): ?>
            <input type="hidden" name="admin_access" value="1" />
          <?php endif; ?>

          <!-- Email sinh viên hoặc MSSV -->
          <div class="mb-2">
            <label for="login_account" class="form-label">Email sinh viên hoặc MSSV</label>
            <div class="input-group">
              <span class="input-group-text"><i class="fa-regular fa-user"></i></span>
              <input 
                type="text" 
                id="login_account" 
                name="account" 
                class="form-control" 
                placeholder="annv0123@ut.edu.vn hoặc 2251120123" 
                required 
                autocomplete="username"
                autofocus
              />
            </div>
          </div>

          <!-- Password with Eye Toggle -->
          <div class="mb-2">
            <div class="d-flex justify-content-between align-items-center">
              <label for="login_password" class="form-label mb-0">Mật khẩu</label>
            </div>
            <div class="input-group mt-1">
              <span class="input-group-text"><i class="fa-solid fa-lock"></i></span>
              <input 
                type="password" 
                id="login_password" 
                name="password" 
                class="form-control" 
                placeholder="••••••••" 
                required 
                autocomplete="current-password"
              />
              <button type="button" class="btn-toggle-pwd" onclick="togglePasswordVisibility('login_password', this)" title="Ẩn/Hiện mật khẩu">
                <i class="fa-regular fa-eye"></i>
              </button>
            </div>
          </div>

          <!-- Remember Me & Forgot Password Link -->
          <div class="d-flex justify-content-between align-items-center mb-3">
            <div class="form-check small">
              <input class="form-check-input" type="checkbox" name="remember_me" id="remember_me" value="1" />
              <label class="form-check-label text-secondary user-select-none" for="remember_me">
                Ghi nhớ đăng nhập
              </label>
            </div>
            <a href="javascript:void(0)" onclick="switchAuthTab('forgot')" class="small text-decoration-none fw-600" style="color:var(--auth-brand)">
              Quên mật khẩu?
            </a>
          </div>

          <!-- Submit Button -->
          <button type="submit" class="btn-auth-submit">
            <i class="fa-solid fa-right-to-bracket"></i>
            <span>Đăng nhập hệ thống</span>
          </button>

          <!-- Switch to Register -->
          <div class="text-center mt-2 small text-muted">
            Chưa có tài khoản sinh viên? 
            <a href="javascript:void(0)" onclick="switchAuthTab('register')" class="fw-700 text-decoration-none" style="color:var(--auth-brand)">
              Đăng ký tài khoản Sinh viên
            </a>
          </div>
          <div class="text-center mt-2">
            <a href="../download_app.php" id="btnLoginDownloadApp" class="btn btn-sm btn-outline-success fw-700 w-100 rounded-pill">
              <i class="fa-solid fa-mobile-screen-button me-1"></i>Tải ứng dụng Mobile (Android &amp; iOS)
            </a>
          </div>
        </form>
      </div>

      <!-- ======================================================== -->
      <!-- TAB 2: ĐĂNG KÝ (REGISTER - Mặc định Role: 'student')      -->
      <!-- ======================================================== -->
      <div class="tab-pane <?= $activeTab === 'register' ? 'active' : '' ?>" id="pane-register">
        <?php if (!empty($pendingRegisterOtp)): ?>
          <div class="p-3 mb-3 rounded-3 border bg-light-subtle">
            <div class="d-flex align-items-center gap-2 mb-1 fw-700 text-dark">
              <i class="fa-solid fa-envelope-circle-check" style="color: var(--auth-brand);"></i>
              <span>Xác thực Email Đăng ký Sinh viên</span>
            </div>
            <div class="small text-muted">
              Họ tên: <strong><?= htmlspecialchars((string) ($pendingRegisterOtp['full_name'] ?? '')) ?></strong>
              (<code><?= htmlspecialchars((string) ($pendingRegisterOtp['username'] ?? '')) ?></code>)<br />
              Email nhận mã: <strong><?= htmlspecialchars(maskEmailAddress((string) ($pendingRegisterOtp['email'] ?? ''))) ?></strong>
            </div>
          </div>

          <form method="POST" action="login.php?tab=register&otp=1" novalidate id="verifyRegisterOtpForm">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>" />
            <input type="hidden" name="action" value="verify_register_otp" />

            <div class="mb-3">
              <label for="register_otp_code" class="form-label">Mã OTP 6 chữ số</label>
              <div class="input-group">
                <input
                  type="text"
                  class="form-control otp-input"
                  id="register_otp_code"
                  name="otp_code"
                  inputmode="numeric"
                  pattern="\d{6}"
                  maxlength="6"
                  placeholder="000000"
                  required
                  autofocus
                />
              </div>
              <div class="form-text small text-muted mt-1">Tài khoản Sinh viên sẽ được kích hoạt ngay sau khi xác thực OTP.</div>
            </div>

            <button type="submit" class="btn-auth-submit mb-2">
              <i class="fa-solid fa-user-check"></i>
              <span>Xác nhận OTP &amp; Hoàn tất đăng ký</span>
            </button>
          </form>

          <div class="d-flex justify-content-between align-items-center mt-2 gap-2">
            <form method="POST" action="login.php?tab=register&otp=1" class="m-0">
              <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>" />
              <input type="hidden" name="action" value="resend_register_otp" />
              <button type="submit" class="btn btn-sm btn-outline-secondary">
                <i class="fa-solid fa-paper-plane me-1"></i>Gửi lại mã OTP
              </button>
            </form>
            <form method="POST" action="login.php?tab=register" class="m-0">
              <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>" />
              <input type="hidden" name="action" value="cancel_register_otp" />
              <button type="submit" class="btn btn-sm btn-link text-decoration-none text-muted">
                <i class="fa-solid fa-arrow-left me-1"></i>Sửa thông tin đăng ký
              </button>
            </form>
          </div>
        <?php else:
          $regOld = is_array($_SESSION['register_old_input'] ?? null) ? $_SESSION['register_old_input'] : [];
          unset($_SESSION['register_old_input']);
        ?>
        <form method="POST" action="login.php" novalidate id="registerForm">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>" />
          <input type="hidden" name="action" value="register" />

          <!-- Full Name -->
          <div class="mb-3">
            <label for="reg_fullname" class="form-label">Họ và tên</label>
            <div class="input-group">
              <span class="input-group-text"><i class="fa-regular fa-id-card"></i></span>
              <input 
                type="text" 
                id="reg_fullname" 
                name="full_name" 
                class="form-control" 
                value="<?= htmlspecialchars((string) ($regOld['full_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                placeholder="Ví dụ: Nguyễn Văn An" 
                required 
              />
            </div>
          </div>

          <!-- Username / Mã SV -->
          <div class="mb-3">
            <label for="reg_username" class="form-label">Mã số sinh viên / Tên đăng nhập</label>
            <div class="input-group">
              <span class="input-group-text"><i class="fa-regular fa-user"></i></span>
              <input 
                type="text" 
                id="reg_username" 
                name="username" 
                class="form-control" 
                value="<?= htmlspecialchars((string) ($regOld['username'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                placeholder="Ví dụ: 2251120123" 
                required 
                autocomplete="username"
              />
            </div>
          </div>

          <!-- Email -->
          <div class="mb-3">
            <label for="reg_email" class="form-label">Email sinh viên UTH (nhận mã OTP)</label>
            <div class="input-group">
              <span class="input-group-text"><i class="fa-regular fa-envelope"></i></span>
              <input 
                type="email" 
                id="reg_email" 
                name="email" 
                class="form-control" 
                value="<?= htmlspecialchars((string) ($regOld['email'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                placeholder="Ví dụ: annv0123@ut.edu.vn" 
                required 
                autocomplete="email"
              />
            </div>
            <div id="reg-email-hint" class="form-text small text-muted mt-1">Cấu trúc: <code>&lt;tên&gt;&lt;chữ cái đầu họ đệm&gt;&lt;4 số cuối MSSV&gt;@ut.edu.vn</code> (VD: <code>annv0123@ut.edu.vn</code>)</div>
          </div>

          <!-- Password with Strength Meter -->
          <div class="mb-3">
            <label for="reg_password" class="form-label">Mật khẩu</label>
            <div class="input-group">
              <span class="input-group-text"><i class="fa-solid fa-lock"></i></span>
              <input 
                type="password" 
                id="reg_password" 
                name="password" 
                class="form-control" 
                placeholder="Tối thiểu 6 ký tự" 
                required 
                autocomplete="new-password"
                oninput="checkPasswordStrength(this.value)"
              />
              <button type="button" class="btn-toggle-pwd" onclick="togglePasswordVisibility('reg_password', this)" title="Ẩn/Hiện mật khẩu">
                <i class="fa-regular fa-eye"></i>
              </button>
            </div>
            
            <!-- Dynamic Strength Indicator -->
            <div class="strength-meter-container">
              <div class="strength-bars">
                <div class="strength-bar" id="str-bar-1"></div>
                <div class="strength-bar" id="str-bar-2"></div>
                <div class="strength-bar" id="str-bar-3"></div>
                <div class="strength-bar" id="str-bar-4"></div>
              </div>
              <div class="strength-text">
                <span id="strength-hint">Độ mạnh mật khẩu</span>
                <span class="strength-label" id="strength-label">Chưa nhập</span>
              </div>
            </div>
          </div>

          <!-- Confirm Password -->
          <div class="mb-3">
            <label for="reg_password_confirm" class="form-label">Nhập lại mật khẩu</label>
            <div class="input-group">
              <span class="input-group-text"><i class="fa-solid fa-shield-check"></i></span>
              <input 
                type="password" 
                id="reg_password_confirm" 
                name="password_confirm" 
                class="form-control" 
                placeholder="Nhập lại chính xác mật khẩu trên" 
                required 
                autocomplete="new-password"
                oninput="checkPasswordMatch()"
              />
              <button type="button" class="btn-toggle-pwd" onclick="togglePasswordVisibility('reg_password_confirm', this)" title="Ẩn/Hiện mật khẩu">
                <i class="fa-regular fa-eye"></i>
              </button>
            </div>
            <div id="match-feedback" class="match-feedback d-none"></div>
          </div>

          <!-- Role Notification Note -->
          <div class="p-2 mb-3 bg-light rounded border border-light-subtle small text-muted d-flex align-items-center gap-2">
            <i class="fa-solid fa-graduation-cap text-teal-primary fs-5"></i>
            <span>Tài khoản đăng ký mới sẽ mặc định mang vai trò <strong>Sinh viên (Student)</strong> để xem lịch dịch vụ.</span>
          </div>

          <!-- Submit Button -->
          <button type="submit" class="btn-auth-submit" id="btnSubmitRegister">
            <i class="fa-solid fa-user-plus"></i>
            <span>Tạo tài khoản Sinh viên</span>
          </button>

          <!-- Back to Login -->
          <div class="text-center mt-3 small text-muted">
            Đã có tài khoản? 
            <a href="javascript:void(0)" onclick="switchAuthTab('login')" class="fw-700 text-decoration-none" style="color:var(--auth-brand)">
              Đăng nhập ngay
            </a>
          </div>
        </form>
        <?php endif; ?>
      </div>

      <!-- ======================================================== -->
      <!-- TAB 3: QUÊN MẬT KHẨU & YÊU CẦU ADMIN CẤP MẬT KHẨU         -->
      <!-- ======================================================== -->
      <div class="tab-pane <?= $activeTab === 'forgot' ? 'active' : '' ?>" id="pane-forgot">
        
        <?php if (!empty($_SESSION['approved_reset'])): 
          $appr = $_SESSION['approved_reset'];
          unset($_SESSION['approved_reset']);
        ?>
          <!-- KẾT QUẢ: ADMIN ĐÃ CẤP MẬT KHẨU MỚI THÀNH CÔNG -->
          <div class="text-center mb-3">
            <div class="realtime-header-icon-box mx-auto mb-2" style="color:#10b981;border-color:#a7f3d0;width:50px;height:50px">
              <i class="fa-solid fa-circle-check fs-4"></i>
            </div>
            <h6 class="fw-700 text-dark mb-1">Quản Trị Viên Đã Cấp Mật Khẩu!</h6>
            <p class="text-muted small mb-3">Mật khẩu mới đã được cập nhật vào tài khoản sinh viên của bạn.</p>
          </div>

          <div class="p-3 bg-light rounded-3 border mb-3">
            <div class="small text-muted mb-1">Tài khoản sinh viên:</div>
            <div class="fw-700 text-dark mb-2"><?= htmlspecialchars($appr['full_name']) ?> <span class="text-secondary fw-normal">(<?= htmlspecialchars($appr['username']) ?>)</span></div>
            
            <div class="small text-muted mb-1">Mật khẩu đăng nhập mới do Admin cấp:</div>
            <div class="d-flex align-items-center justify-content-between p-2 bg-white rounded border">
              <span class="fs-5 fw-bold text-success font-monospace" id="displayNewPass"><?= htmlspecialchars($appr['new_password']) ?></span>
              <button type="button" class="btn btn-sm btn-outline-secondary py-1" onclick="navigator.clipboard.writeText('<?= htmlspecialchars($appr['new_password'], ENT_QUOTES) ?>'); alert('Đã sao chép mật khẩu mới vào bộ nhớ đệm!');">
                <i class="fa-regular fa-copy me-1"></i>Copy
              </button>
            </div>
            <div class="small text-muted mt-2">
              <i class="fa-solid fa-clock-rotate-left me-1"></i>Cấp lúc: <?= !empty($appr['processed_at']) ? date('d/m/Y H:i', strtotime($appr['processed_at'])) : date('d/m/Y H:i') ?>
            </div>
          </div>

          <button type="button" onclick="switchAuthTab('login')" class="btn-auth-submit">
            <i class="fa-solid fa-arrow-right-to-bracket"></i>
            <span>Chuyển Sang Đăng Nhập Ngay</span>
          </button>

          <div class="text-center mt-3">
            <a href="login.php?tab=forgot" class="small text-muted text-decoration-none">
              <i class="fa-solid fa-rotate-left me-1"></i> Tra cứu tài khoản khác
            </a>
          </div>

        <?php elseif (!empty($pendingForgotOtp)): ?>
          <!-- BƯỚC 2: NHẬP MÃ OTP EMAIL & ĐẶT LẠI MẬT KHẨU MỚI -->
          <div class="p-3 mb-3 rounded-3 border bg-light-subtle">
            <div class="d-flex align-items-center gap-2 mb-1 fw-700 text-dark">
              <i class="fa-solid fa-envelope-circle-check" style="color: var(--auth-brand);"></i>
              <span>Xác Thực OTP &amp; Đặt Lại Mật Khẩu</span>
            </div>
            <div class="small text-muted">
              Tài khoản: <strong><?= htmlspecialchars((string) ($pendingForgotOtp['username'] ?? '')) ?></strong> &bull;
              Email nhận mã: <strong><?= htmlspecialchars(maskEmailAddress((string) ($pendingForgotOtp['email'] ?? ''))) ?></strong>
            </div>
          </div>

          <form method="POST" action="login.php?tab=forgot&step=2" novalidate id="forgotResetOtpForm">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>" />
            <input type="hidden" name="action" value="forgot_reset" />

            <div class="mb-3">
              <label for="forgot_otp_code" class="form-label">Mã OTP 6 chữ số</label>
              <div class="input-group">
                <input
                  type="text"
                  class="form-control otp-input"
                  id="forgot_otp_code"
                  name="otp_code"
                  inputmode="numeric"
                  pattern="\d{6}"
                  maxlength="6"
                  placeholder="000000"
                  required
                  autofocus
                />
              </div>
              <div class="form-text small text-muted mt-1">Mã OTP có hiệu lực trong 5 phút và tối đa 5 lần nhập sai.</div>
            </div>

            <div class="mb-3">
              <label for="forgot_new_password" class="form-label">Mật khẩu mới</label>
              <div class="input-group">
                <span class="input-group-text"><i class="fa-solid fa-lock"></i></span>
                <input
                  type="password"
                  id="forgot_new_password"
                  name="new_password"
                  class="form-control"
                  placeholder="Tối thiểu 6 ký tự"
                  required
                  autocomplete="new-password"
                />
                <button type="button" class="btn-toggle-pwd" onclick="togglePasswordVisibility('forgot_new_password', this)" title="Ẩn/Hiện mật khẩu">
                  <i class="fa-regular fa-eye"></i>
                </button>
              </div>
            </div>

            <div class="mb-4">
              <label for="forgot_new_password_confirm" class="form-label">Nhập lại mật khẩu mới</label>
              <div class="input-group">
                <span class="input-group-text"><i class="fa-solid fa-shield-check"></i></span>
                <input
                  type="password"
                  id="forgot_new_password_confirm"
                  name="new_password_confirm"
                  class="form-control"
                  placeholder="Nhập lại chính xác mật khẩu mới"
                  required
                  autocomplete="new-password"
                />
                <button type="button" class="btn-toggle-pwd" onclick="togglePasswordVisibility('forgot_new_password_confirm', this)" title="Ẩn/Hiện mật khẩu">
                  <i class="fa-regular fa-eye"></i>
                </button>
              </div>
            </div>

            <button type="submit" class="btn-auth-submit mb-2">
              <i class="fa-solid fa-key"></i>
              <span>Xác nhận OTP &amp; Đặt lại mật khẩu</span>
            </button>
          </form>

          <div class="d-flex justify-content-between align-items-center mt-2 gap-2">
            <form method="POST" action="login.php?tab=forgot&step=2" class="m-0">
              <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>" />
              <input type="hidden" name="action" value="resend_forgot_otp" />
              <button type="submit" class="btn btn-sm btn-outline-secondary">
                <i class="fa-solid fa-paper-plane me-1"></i>Gửi lại mã OTP
              </button>
            </form>
            <form method="POST" action="login.php?tab=forgot" class="m-0">
              <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>" />
              <input type="hidden" name="action" value="cancel_forgot_otp" />
              <button type="submit" class="btn btn-sm btn-link text-decoration-none text-muted">
                <i class="fa-solid fa-arrow-left me-1"></i>Nhập lại tài khoản
              </button>
            </form>
          </div>

        <?php else: ?>
          <!-- FORM: XÁC MINH THÔNG TIN & GỬI MÃ OTP QUA EMAIL -->
          <div class="text-center mb-3">
            <h6 class="fw-700 text-secondary mb-1">Quên Mật Khẩu &amp; Khôi Phục Qua Email OTP</h6>
            <p class="text-muted small">Nhập Tên đăng nhập và Email đã đăng ký để nhận mã OTP 6 chữ số đặt lại mật khẩu.</p>
          </div>

          <div class="p-2-5 mb-3 rounded bg-light border small text-secondary d-flex align-items-center gap-2">
            <i class="fa-solid fa-circle-info text-teal fs-6 flex-shrink-0"></i>
            <div>
              Hệ thống sẽ kiểm tra <strong>Tên đăng nhập / Mã SV</strong> và gửi mã xác thực <strong>OTP</strong> tới email sinh viên (<code>@ut.edu.vn</code>) hoặc email bạn đã đăng ký.
            </div>
          </div>

          <form method="POST" action="login.php" novalidate>
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>" />
            <input type="hidden" name="action" value="forgot_request" />

            <!-- Username / Mã SV -->
            <div class="mb-3">
              <label for="forgot_username" class="form-label">Tên đăng nhập / Mã SV <span class="text-danger">*</span></label>
              <div class="input-group">
                <span class="input-group-text"><i class="fa-regular fa-user"></i></span>
                <input 
                  type="text" 
                  id="forgot_username" 
                  name="username" 
                  class="form-control" 
                  placeholder="Ví dụ: sinhvien hoặc 201200123" 
                  required 
                  autofocus
                />
              </div>
            </div>

            <!-- Email -->
            <div class="mb-4">
              <label for="forgot_email" class="form-label">Địa chỉ Email đã đăng ký <span class="text-danger">*</span></label>
              <div class="input-group">
                <span class="input-group-text"><i class="fa-regular fa-envelope"></i></span>
                <input 
                  type="email" 
                  id="forgot_email" 
                  name="email" 
                  class="form-control" 
                  placeholder="vd: annv0123@ut.edu.vn" 
                  required 
                />
              </div>
            </div>

            <button type="submit" class="btn-auth-submit">
              <i class="fa-solid fa-paper-plane"></i>
              <span>Gửi Mã OTP Đặt Lại Mật Khẩu</span>
            </button>

            <div class="text-center mt-3">
              <a href="javascript:void(0)" onclick="switchAuthTab('login')" class="small text-muted text-decoration-none">
                <i class="fa-solid fa-arrow-left me-1"></i> Quay lại Đăng nhập
              </a>
            </div>
          </form>

          <!-- Fallback: Không nhận được OTP / Mất email -> Gửi yêu cầu Quản trị viên CNTT cấp lại mật khẩu -->
          <div class="mt-3 pt-3 border-top">
            <button type="button" class="btn btn-sm btn-outline-secondary w-100 fw-600"
                    data-bs-toggle="collapse" data-bs-target="#collapseManualResetRequest" aria-expanded="false">
              <i class="fa-solid fa-headset me-1"></i>Không vào được Email nhận OTP? Nhờ CNTT cấp lại mật khẩu
            </button>
            <div class="collapse mt-2" id="collapseManualResetRequest">
              <form method="POST" action="login.php?tab=forgot" class="p-3 rounded-3 border bg-light-subtle" novalidate>
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>" />
                <input type="hidden" name="action" value="manual_reset_request" />
                <div class="small text-muted mb-2">
                  Dành cho sinh viên mất quyền truy cập email cũ. Quản trị viên CNTT sẽ đối chiếu thông tin và cấp mật khẩu mới gửi vào email liên hệ bên dưới.
                </div>
                <div class="mb-2">
                  <label for="manual_reset_username" class="form-label small fw-600 mb-1">MSSV / Tên đăng nhập <span class="text-danger">*</span></label>
                  <input type="text" id="manual_reset_username" name="username" class="form-control form-control-sm" placeholder="VD: 2251120123" required />
                </div>
                <div class="mb-2">
                  <label for="manual_reset_email" class="form-label small fw-600 mb-1">Email liên hệ nhận mật khẩu mới <span class="text-danger">*</span></label>
                  <input type="email" id="manual_reset_email" name="contact_email" class="form-control form-control-sm" placeholder="VD: gmailcanhan@gmail.com" required />
                </div>
                <div class="mb-2">
                  <label for="manual_reset_reason" class="form-label small fw-600 mb-1">Lý do hỗ trợ (tùy chọn)</label>
                  <input type="text" id="manual_reset_reason" name="reason" class="form-control form-control-sm" placeholder="VD: Quên mật khẩu email trường, đổi máy..." />
                </div>
                <button type="submit" class="btn btn-sm btn-warning fw-700 w-100 text-dark">
                  <i class="fa-solid fa-paper-plane me-1"></i>Gửi Yêu Cầu CNTT Cấp Lại Mật Khẩu
                </button>
              </form>
            </div>
          </div>
        <?php endif; ?>
      </div>

        </div>
      </div>
    </div>
  </div>

  <!-- JavaScript Framework & Interactive Logic -->
  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
  <script>
    /**
     * Chuyển đổi tab hiển thị mượt mà
     */
    function switchAuthTab(tabName, isAutoInit = false) {
      const validTabs = ['login', 'register', 'forgot'];
      if (!validTabs.includes(tabName)) tabName = 'login';

      if (!isAutoInit) {
        // Tự ẩn thông báo lỗi cũ khi người dùng chủ động chuyển tab
        document.querySelectorAll('.auth-card .alert-dismissible[role="alert"]').forEach(el => el.remove());
      }

      validTabs.forEach(t => {
        const btn = document.getElementById('tab-btn-' + t);
        const pane = document.getElementById('pane-' + t);
        if (btn) btn.classList.remove('active');
        if (pane) pane.classList.remove('active');
      });

      const activeBtn = document.getElementById('tab-btn-' + tabName);
      const activePane = document.getElementById('pane-' + tabName);
      if (activeBtn) activeBtn.classList.add('active');
      if (activePane) activePane.classList.add('active');

      const heroCaptions = {
        login: 'Theo dõi tình trạng hoạt động các dịch vụ CNTT trọng yếu, sự cố tức thời và lịch bảo trì hệ thống theo thời gian thực.',
        register: 'Đăng ký tài khoản Sinh viên UTH bằng email trường (@ut.edu.vn) và xác thực bằng mã OTP 6 chữ số để sử dụng đầy đủ tính năng.',
        forgot: 'Khôi phục mật khẩu nhanh chóng và an toàn bằng mã OTP 6 chữ số gửi về email đã đăng ký.'
      };
      const heroCaptionEl = document.getElementById('authHeroCaption');
      if (heroCaptionEl && heroCaptions[tabName]) {
        heroCaptionEl.textContent = heroCaptions[tabName];
      }

      if (history.pushState) {
        history.pushState(null, null, '#tab-' + tabName);
      } else {
        location.hash = '#tab-' + tabName;
      }
    }

    /**
     * Tự động nhận diện tab từ URL hash khi tải trang
     */
    window.addEventListener('DOMContentLoaded', () => {
      const hash = window.location.hash.replace('#tab-', '').replace('#', '');
      if (['login', 'register', 'forgot'].includes(hash)) {
        switchAuthTab(hash, true);
      }
    });

    /**
     * Ẩn / Hiện mật khẩu với nút con mắt
     */
    function togglePasswordVisibility(inputId, btn) {
      const input = document.getElementById(inputId);
      if (!input) return;

      const icon = btn.querySelector('i');
      if (input.type === 'password') {
        input.type = 'text';
        if (icon) {
          icon.classList.remove('fa-eye', 'fa-regular');
          icon.classList.add('fa-eye-slash', 'fa-solid');
        }
      } else {
        input.type = 'password';
        if (icon) {
          icon.classList.remove('fa-eye-slash', 'fa-solid');
          icon.classList.add('fa-eye', 'fa-regular');
        }
      }
    }

    /**
     * Điền nhanh thông tin tài khoản kiểm thử
     */
    function autofillLogin(user, pass) {
      const accountInput = document.getElementById('login_account');
      const passInput = document.getElementById('login_password');
      if (accountInput && passInput) {
        accountInput.value = user;
        passInput.value = pass;
        passInput.focus();
      }
    }

    /**
     * Tính toán và hiển thị thanh đo độ mạnh mật khẩu (Register)
     */
    function checkPasswordStrength(password) {
      let score = 0;
      if (!password) {
        updateStrengthUI(0, 'Chưa nhập', '#e2e8f0');
        return;
      }

      if (password.length >= 6) score += 1;
      if (password.length >= 10) score += 1;
      if (/[A-Z]/.test(password) && /[a-z]/.test(password)) score += 1;
      if (/[0-9]/.test(password)) score += 1;
      if (/[^A-Za-z0-9]/.test(password)) score += 1;

      let level = 1;
      let label = 'Rất yếu';
      let color = '#ef4444'; // Đỏ

      if (score >= 4) {
        level = 4;
        label = 'Rất mạnh';
        color = '#10b981'; // Xanh lá
      } else if (score === 3) {
        level = 3;
        label = 'Tốt';
        color = '#14b8a6'; // Teal
      } else if (score === 2) {
        level = 2;
        label = 'Trung bình';
        color = '#f59e0b'; // Vàng cam
      } else {
        level = 1;
        label = 'Yếu';
        color = '#ef4444'; // Đỏ
      }

      updateStrengthUI(level, label, color);
      checkPasswordMatch();
    }

    function updateStrengthUI(level, label, color) {
      const bars = [
        document.getElementById('str-bar-1'),
        document.getElementById('str-bar-2'),
        document.getElementById('str-bar-3'),
        document.getElementById('str-bar-4')
      ];
      const labelEl = document.getElementById('strength-label');
      if (labelEl) {
        labelEl.textContent = label;
        labelEl.style.color = color;
      }

      bars.forEach((bar, index) => {
        if (!bar) return;
        if (index < level) {
          bar.style.backgroundColor = color;
        } else {
          bar.style.backgroundColor = '#e2e8f0';
        }
      });
    }

    /**
     * Kiểm tra trùng khớp mật khẩu (Register)
     */
    function checkPasswordMatch() {
      const pwd = document.getElementById('reg_password')?.value || '';
      const confirmPwd = document.getElementById('reg_password_confirm')?.value || '';
      const feedback = document.getElementById('match-feedback');
      if (!feedback) return;

      if (!confirmPwd) {
        feedback.classList.add('d-none');
        return;
      }

      feedback.classList.remove('d-none');
      if (pwd === confirmPwd) {
        feedback.innerHTML = '<i class="fa-solid fa-circle-check text-success"></i> <span class="text-success">Mật khẩu trùng khớp</span>';
      } else {
        feedback.innerHTML = '<i class="fa-solid fa-circle-xmark text-danger"></i> <span class="text-danger">Mật khẩu chưa khớp</span>';
      }
    }

    /**
     * Kiểm tra độ mạnh mật khẩu khi đặt lại (Forgot Step 2)
     */
    function checkNewPasswordStrength(password) {
      const bars = [
        document.getElementById('new-str-bar-1'),
        document.getElementById('new-str-bar-2'),
        document.getElementById('new-str-bar-3'),
        document.getElementById('new-str-bar-4')
      ];

      let score = 0;
      if (password.length >= 6) score += 1;
      if (password.length >= 10) score += 1;
      if (/[A-Za-z]/.test(password) && /[0-9]/.test(password)) score += 1;
      if (/[^A-Za-z0-9]/.test(password)) score += 1;

      let color = score >= 3 ? '#10b981' : (score === 2 ? '#f59e0b' : '#ef4444');

      bars.forEach((bar, i) => {
        if (!bar) return;
        bar.style.backgroundColor = i < score ? color : '#e2e8f0';
      });

      checkNewPasswordMatch();
    }

    function checkNewPasswordMatch() {
      const pwd = document.getElementById('new_password')?.value || '';
      const confirmPwd = document.getElementById('new_password_confirm')?.value || '';
      const feedback = document.getElementById('new-match-feedback');
      if (!feedback) return;

      if (!confirmPwd) {
        feedback.classList.add('d-none');
        return;
      }

      feedback.classList.remove('d-none');
      if (pwd === confirmPwd) {
        feedback.innerHTML = '<i class="fa-solid fa-circle-check text-success"></i> <span class="text-success">Mật khẩu mới trùng khớp</span>';
      } else {
        feedback.innerHTML = '<i class="fa-solid fa-circle-xmark text-danger"></i> <span class="text-danger">Mật khẩu mới chưa khớp</span>';
      }
    }

    /**
     * Chuẩn hóa tiếng Việt sang ASCII và tự động gợi ý email sinh viên UTH (@ut.edu.vn)
     */
    function normalizeVietnameseAsciiJs(str) {
      return String(str || '')
        .replace(/đ/g, 'd')
        .replace(/Đ/g, 'd')
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase()
        .replace(/[^a-z]+/g, ' ')
        .trim();
    }

    function suggestUthEmailJs(fullName, username) {
      const normalized = normalizeVietnameseAsciiJs(fullName);
      if (!normalized) return null;
      const words = normalized.split(/\s+/).filter(Boolean);
      if (words.length < 2) return null;

      const last4Match = String(username || '').trim().match(/(\d{4})$/);
      if (!last4Match) return null;

      const givenName = words[words.length - 1];
      const initials = words.slice(0, -1).map(w => w.charAt(0)).join('');
      if (!givenName || !initials) return null;

      return givenName + initials + last4Match[1] + '@ut.edu.vn';
    }

    window.addEventListener('DOMContentLoaded', () => {
      const fullNameInput = document.getElementById('reg_fullname');
      const usernameInput = document.getElementById('reg_username');
      const emailInput    = document.getElementById('reg_email');
      const hintEl        = document.getElementById('reg-email-hint');
      if (!fullNameInput || !usernameInput || !emailInput || !hintEl) return;

      const defaultHintHtml = 'Cấu trúc: <code>&lt;tên&gt;&lt;chữ cái đầu họ đệm&gt;&lt;4 số cuối MSSV&gt;@ut.edu.vn</code> (VD: <code>annv0123@ut.edu.vn</code>)';

      function applySuggestion(suggested) {
        emailInput.value = suggested;
        delete emailInput.dataset.manualEdit;
        updateUthEmailSuggestion();
      }

      function updateUthEmailSuggestion() {
        hintEl.classList.remove('d-none');
        const suggested = suggestUthEmailJs(fullNameInput.value, usernameInput.value);
        if (!suggested) {
          hintEl.innerHTML = defaultHintHtml;
          return;
        }

        const currentVal = emailInput.value.trim().toLowerCase();
        if (emailInput.dataset.manualEdit !== '1' || currentVal === '') {
          emailInput.value = suggested;
          delete emailInput.dataset.manualEdit;
          hintEl.innerHTML = '<i class="fa-solid fa-circle-check text-success me-1"></i>Đã tự điền email trường: <code>' + suggested + '</code>';
          return;
        }

        if (currentVal === suggested) {
          delete emailInput.dataset.manualEdit;
          hintEl.innerHTML = '<i class="fa-solid fa-circle-check text-success me-1"></i>Email khớp đúng cấu trúc UTH: <code>' + suggested + '</code>';
          return;
        }

        hintEl.innerHTML = 'Gợi ý theo họ tên &amp; MSSV: <code>' + suggested + '</code> · <button type="button" class="btn btn-link btn-sm p-0 align-baseline text-decoration-none fw-600" id="btnApplySuggestedEmail">Dùng gợi ý</button>';
        const applyBtn = document.getElementById('btnApplySuggestedEmail');
        if (applyBtn) {
          applyBtn.addEventListener('click', () => applySuggestion(suggested));
        }
      }

      fullNameInput.addEventListener('input', updateUthEmailSuggestion);
      usernameInput.addEventListener('input', updateUthEmailSuggestion);
      emailInput.addEventListener('input', () => {
        if (emailInput.value.trim() === '') {
          delete emailInput.dataset.manualEdit;
        } else {
          emailInput.dataset.manualEdit = '1';
        }
        updateUthEmailSuggestion();
      });
    });
  </script>
  <!-- AI Assistant Chatbot JS -->
  <script src="../assets/js/ai_chat.js?v=3.0"></script>
  <script>
    if ('serviceWorker' in navigator) {
      window.addEventListener('load', function () {
        navigator.serviceWorker.register('../sw.js', { scope: '../' }).catch(function () {});
      });
    }
  </script>
</body>
</html>
