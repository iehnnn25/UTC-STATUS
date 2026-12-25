<?php
declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

class StudentOtpAuthTest extends TestCase {
    protected bool $useTransaction = false;

    public function setUp(): void {
        parent::setUp();
        require_once __DIR__ . '/../../config/auth_otp.php';
        require_once __DIR__ . '/../../config/login_rate_limit.php';
    }

    public function testStudentRegistrationRequiresOtpBeforeCreatingUser(): void {
        $rand4    = sprintf('%04d', random_int(1000, 9999));
        $username = '225112' . $rand4;
        $email    = "annv{$rand4}@ut.edu.vn";
        $csrf     = bin2hex(random_bytes(32));

        try {
            // Bước 1: Gửi form đăng ký -> tạo thử thách OTP, CHƯA insert vào users
            $this->callEndpoint(
                'admin/login.php',
                [],
                [
                    'csrf_token'       => $csrf,
                    'action'           => 'register',
                    'full_name'        => 'Nguyễn Văn An',
                    'username'         => $username,
                    'email'            => $email,
                    'password'         => 'StudentOtp@123',
                    'password_confirm' => 'StudentOtp@123',
                ],
                ['csrf_token' => $csrf],
                'POST'
            );

            $userCountStmt = $this->pdo->prepare('SELECT COUNT(*) FROM users WHERE username = :u');
            $userCountStmt->execute([':u' => $username]);
            $this->assertSame(0, (int) $userCountStmt->fetchColumn(), 'Tài khoản không được tạo trước khi xác thực OTP.');

            $otpStmt = $this->pdo->prepare(
                'SELECT id, consumed_at FROM auth_otps WHERE purpose = :p AND email = :e ORDER BY id DESC LIMIT 1'
            );
            $otpStmt->execute([':p' => 'student_register', ':e' => $email]);
            $challengeRow = $otpStmt->fetch();
            $this->assertTrue(is_array($challengeRow), 'Phải sinh bản ghi thử thách OTP đăng ký.');
            $this->assertNull($challengeRow['consumed_at']);

            $challengeId = (int) $challengeRow['id'];
            $knownOtp    = '654321';
            $this->pdo->prepare('UPDATE auth_otps SET otp_hash = :h WHERE id = :id')
                ->execute([':h' => hashAuthOtp($knownOtp, 'student_register', $email), ':id' => $challengeId]);

            // Bước 2: Xác thực OTP -> tạo mới tài khoản student và đánh dấu OTP đã dùng
            $this->callEndpoint(
                'admin/login.php',
                ['tab' => 'register', 'otp' => '1'],
                [
                    'csrf_token' => $csrf,
                    'action'     => 'verify_register_otp',
                    'otp_code'   => $knownOtp,
                ],
                [
                    'csrf_token'                   => $csrf,
                    'pending_student_register_otp' => [
                        'challenge_id' => $challengeId,
                        'username'     => $username,
                        'full_name'    => 'Nguyễn Văn An',
                        'email'        => $email,
                        'transport'    => 'log',
                    ],
                ],
                'POST'
            );

            $createdStmt = $this->pdo->prepare('SELECT id, role, email FROM users WHERE username = :u LIMIT 1');
            $createdStmt->execute([':u' => $username]);
            $createdUser = $createdStmt->fetch();
            $this->assertTrue(is_array($createdUser), 'Tài khoản Sinh viên phải được tạo sau khi nhập đúng OTP.');
            $this->assertSame('student', $createdUser['role']);
            $this->assertSame($email, $createdUser['email']);

            $consumedStmt = $this->pdo->prepare('SELECT consumed_at FROM auth_otps WHERE id = :id LIMIT 1');
            $consumedStmt->execute([':id' => $challengeId]);
            $this->assertNotNull($consumedStmt->fetchColumn());
        } finally {
            $this->pdo->prepare('DELETE FROM auth_otps WHERE email = :e')->execute([':e' => $email]);
            $this->pdo->prepare('DELETE FROM activity_logs WHERE username = :u')->execute([':u' => $username]);
            $this->pdo->prepare('DELETE FROM users WHERE username = :u')->execute([':u' => $username]);
        }
    }

    public function testStudentLogsInDirectlyWithoutOtp(): void {
        $suffix      = bin2hex(random_bytes(5));
        $studentUser = 'sv_login_' . $suffix;
        $studentMail = "sv.login.{$suffix}@gmail.com";
        $password    = 'StudentLogin@123';
        $csrf        = bin2hex(random_bytes(32));

        $this->pdo->prepare(
            'INSERT INTO users (username, full_name, email, password, role, status, created_at)
             VALUES (:u, :fn, :e, :p, "student", "active", NOW())'
        )->execute([
            ':u'  => $studentUser,
            ':fn' => 'Sinh Viên Direct Login',
            ':e'  => $studentMail,
            ':p'  => password_hash($password, PASSWORD_DEFAULT),
        ]);
        $studentId = (int) $this->pdo->lastInsertId();

        try {
            $this->callEndpoint(
                'admin/login.php',
                [],
                [
                    'csrf_token' => $csrf,
                    'action'     => 'login',
                    'account'    => $studentUser,
                    'password'   => $password,
                ],
                ['csrf_token' => $csrf],
                'POST'
            );

            $otpCountStmt = $this->pdo->prepare('SELECT COUNT(*) FROM auth_otps WHERE email = :e');
            $otpCountStmt->execute([':e' => $studentMail]);
            $this->assertSame(0, (int) $otpCountStmt->fetchColumn(), 'Đăng nhập Sinh viên không được tạo OTP.');

            $loginAuditStmt = $this->pdo->prepare(
                'SELECT COUNT(*) FROM activity_logs WHERE username = :u AND action = "login"'
            );
            $loginAuditStmt->execute([':u' => $studentUser]);
            $this->assertSame(1, (int) $loginAuditStmt->fetchColumn(), 'Sinh viên phải đăng nhập trực tiếp thành công.');
        } finally {
            $this->pdo->prepare('DELETE FROM auth_otps WHERE email = :e')->execute([':e' => $studentMail]);
            $this->pdo->prepare('DELETE FROM activity_logs WHERE username = :u')->execute([':u' => $studentUser]);
            $this->pdo->prepare('DELETE FROM login_attempts WHERE identifier_hash = :h')
                ->execute([':h' => loginRateLimitHash($studentUser)]);
            $this->pdo->prepare('DELETE FROM users WHERE id = :id')->execute([':id' => $studentId]);
        }
    }

    public function testAdminLogsInDirectlyWithoutOtp(): void {
        $suffix    = bin2hex(random_bytes(5));
        $adminUser = 'adm_direct_' . $suffix;
        $adminMail = "adm.direct.{$suffix}@uth.edu.vn";
        $password  = 'AdminDirect@123';
        $csrf      = bin2hex(random_bytes(32));

        $this->pdo->prepare(
            'INSERT INTO users (username, full_name, email, password, role, status, created_at)
             VALUES (:u, :fn, :e, :p, "admin", "active", NOW())'
        )->execute([
            ':u'  => $adminUser,
            ':fn' => 'Admin Direct Login',
            ':e'  => $adminMail,
            ':p'  => password_hash($password, PASSWORD_DEFAULT),
        ]);
        $adminId = (int) $this->pdo->lastInsertId();

        try {
            $this->callEndpoint(
                'admin/login.php',
                [],
                [
                    'csrf_token' => $csrf,
                    'action'     => 'login',
                    'account'    => $adminUser,
                    'password'   => $password,
                ],
                ['csrf_token' => $csrf],
                'POST'
            );

            $otpCountStmt = $this->pdo->prepare('SELECT COUNT(*) FROM auth_otps WHERE email = :e');
            $otpCountStmt->execute([':e' => $adminMail]);
            $this->assertSame(0, (int) $otpCountStmt->fetchColumn(), 'Admin không được tạo OTP khi đăng nhập.');

            $loginAuditStmt = $this->pdo->prepare(
                'SELECT COUNT(*) FROM activity_logs WHERE username = :u AND action = "login"'
            );
            $loginAuditStmt->execute([':u' => $adminUser]);
            $this->assertSame(1, (int) $loginAuditStmt->fetchColumn(), 'Admin phải đăng nhập trực tiếp thành công.');
        } finally {
            $this->pdo->prepare('DELETE FROM auth_otps WHERE email = :e')->execute([':e' => $adminMail]);
            $this->pdo->prepare('DELETE FROM activity_logs WHERE username = :u')->execute([':u' => $adminUser]);
            $this->pdo->prepare('DELETE FROM login_attempts WHERE identifier_hash = :h')
                ->execute([':h' => loginRateLimitHash($adminUser)]);
            $this->pdo->prepare('DELETE FROM users WHERE id = :id')->execute([':id' => $adminId]);
        }
    }

    public function testForgotPasswordRequiresOtpAndResetsPassword(): void {
        $suffix      = bin2hex(random_bytes(5));
        $studentUser = 'sv_forgot_' . $suffix;
        $studentMail = "sv.forgot.{$suffix}@gmail.com";
        $oldPassword = 'OldStudent@123';
        $newPassword = 'NewStudent@456';
        $csrf        = bin2hex(random_bytes(32));

        $this->pdo->prepare(
            'INSERT INTO users (username, full_name, email, password, role, status, created_at)
             VALUES (:u, :fn, :e, :p, "student", "active", NOW())'
        )->execute([
            ':u'  => $studentUser,
            ':fn' => 'Sinh Viên Quên MK',
            ':e'  => $studentMail,
            ':p'  => password_hash($oldPassword, PASSWORD_DEFAULT),
        ]);
        $studentId = (int) $this->pdo->lastInsertId();

        try {
            // Bước 1: Yêu cầu đặt lại mật khẩu -> sinh thử thách OTP password_reset
            $this->callEndpoint(
                'admin/login.php',
                [],
                [
                    'csrf_token' => $csrf,
                    'action'     => 'forgot_request',
                    'username'   => $studentUser,
                    'email'      => $studentMail,
                ],
                ['csrf_token' => $csrf],
                'POST'
            );

            $otpStmt = $this->pdo->prepare(
                'SELECT id, user_id, consumed_at FROM auth_otps WHERE purpose = :p AND email = :e ORDER BY id DESC LIMIT 1'
            );
            $otpStmt->execute([':p' => 'password_reset', ':e' => $studentMail]);
            $challengeRow = $otpStmt->fetch();
            $this->assertTrue(is_array($challengeRow), 'Phải sinh bản ghi OTP đặt lại mật khẩu.');
            $this->assertSame($studentId, (int) $challengeRow['user_id']);
            $this->assertNull($challengeRow['consumed_at']);

            $challengeId = (int) $challengeRow['id'];
            $knownOtp    = '135790';
            $this->pdo->prepare('UPDATE auth_otps SET otp_hash = :h WHERE id = :id')
                ->execute([':h' => hashAuthOtp($knownOtp, 'password_reset', $studentMail), ':id' => $challengeId]);

            $pendingForgot = [
                'challenge_id' => $challengeId,
                'user_id'      => $studentId,
                'username'     => $studentUser,
                'full_name'    => 'Sinh Viên Quên MK',
                'email'        => $studentMail,
                'transport'    => 'log',
            ];

            // Nhập sai OTP -> không đổi mật khẩu, tăng attempts
            $this->callEndpoint(
                'admin/login.php',
                ['tab' => 'forgot', 'step' => '2'],
                [
                    'csrf_token'           => $csrf,
                    'action'               => 'forgot_reset',
                    'otp_code'             => '000000',
                    'new_password'         => $newPassword,
                    'new_password_confirm' => $newPassword,
                ],
                [
                    'csrf_token'                 => $csrf,
                    'pending_password_reset_otp' => $pendingForgot,
                ],
                'POST'
            );

            $pwdCheckBefore = $this->pdo->prepare('SELECT password FROM users WHERE id = :id LIMIT 1');
            $pwdCheckBefore->execute([':id' => $studentId]);
            $this->assertTrue(password_verify($oldPassword, (string) $pwdCheckBefore->fetchColumn()));

            // Bước 2: Nhập đúng OTP -> đặt lại mật khẩu mới & tiêu thụ challenge
            $this->callEndpoint(
                'admin/login.php',
                ['tab' => 'forgot', 'step' => '2'],
                [
                    'csrf_token'           => $csrf,
                    'action'               => 'forgot_reset',
                    'otp_code'             => $knownOtp,
                    'new_password'         => $newPassword,
                    'new_password_confirm' => $newPassword,
                ],
                [
                    'csrf_token'                 => $csrf,
                    'pending_password_reset_otp' => $pendingForgot,
                ],
                'POST'
            );

            $pwdCheckAfter = $this->pdo->prepare('SELECT password FROM users WHERE id = :id LIMIT 1');
            $pwdCheckAfter->execute([':id' => $studentId]);
            $this->assertTrue(
                password_verify($newPassword, (string) $pwdCheckAfter->fetchColumn()),
                'Mật khẩu phải được cập nhật thành mật khẩu mới sau khi xác thực OTP.'
            );

            $consumedStmt = $this->pdo->prepare('SELECT consumed_at FROM auth_otps WHERE id = :id LIMIT 1');
            $consumedStmt->execute([':id' => $challengeId]);
            $this->assertNotNull($consumedStmt->fetchColumn());
        } finally {
            $this->pdo->prepare('DELETE FROM auth_otps WHERE email = :e')->execute([':e' => $studentMail]);
            $this->pdo->prepare('DELETE FROM activity_logs WHERE username = :u')->execute([':u' => $studentUser]);
            $this->pdo->prepare('DELETE FROM login_attempts WHERE identifier_hash IN (:h1, :h2)')
                ->execute([
                    ':h1' => loginRateLimitHash($studentUser),
                    ':h2' => loginRateLimitHash($studentMail),
                ]);
            $this->pdo->prepare('DELETE FROM users WHERE id = :id')->execute([':id' => $studentId]);
        }
    }

    public function testStudentRegistrationRejectsInvalidStudentEmailFormat(): void {
        $rand4    = sprintf('%04d', random_int(1000, 9999));
        $username = '225199' . $rand4;
        $badEmail = "invalid{$rand4}@gmail.com";
        $csrf     = bin2hex(random_bytes(32));

        try {
            $this->callEndpoint(
                'admin/login.php',
                [],
                [
                    'csrf_token'       => $csrf,
                    'action'           => 'register',
                    'full_name'        => 'Nguyễn Văn An',
                    'username'         => $username,
                    'email'            => $badEmail,
                    'password'         => 'StudentOtp@123',
                    'password_confirm' => 'StudentOtp@123',
                ],
                ['csrf_token' => $csrf],
                'POST'
            );

            $otpCountStmt = $this->pdo->prepare('SELECT COUNT(*) FROM auth_otps WHERE email = :e');
            $otpCountStmt->execute([':e' => $badEmail]);
            $this->assertSame(0, (int) $otpCountStmt->fetchColumn(), 'Không được tạo OTP khi email sai cấu trúc @ut.edu.vn.');

            $userCountStmt = $this->pdo->prepare('SELECT COUNT(*) FROM users WHERE username = :u');
            $userCountStmt->execute([':u' => $username]);
            $this->assertSame(0, (int) $userCountStmt->fetchColumn(), 'Không được tạo user khi email sai cấu trúc @ut.edu.vn.');
        } finally {
            $this->pdo->prepare('DELETE FROM auth_otps WHERE email = :e')->execute([':e' => $badEmail]);
            $this->pdo->prepare('DELETE FROM users WHERE username = :u')->execute([':u' => $username]);
        }
    }

    public function testStudentRegistrationRejectsWeakPassword(): void {
        $rand4    = sprintf('%04d', random_int(1000, 9999));
        $username = '225188' . $rand4;
        $email    = "annv{$rand4}@ut.edu.vn";
        $csrf     = bin2hex(random_bytes(32));

        try {
            $this->callEndpoint(
                'admin/login.php',
                [],
                [
                    'csrf_token'       => $csrf,
                    'action'           => 'register',
                    'full_name'        => 'Nguyễn Văn An',
                    'username'         => $username,
                    'email'            => $email,
                    'password'         => '123456',
                    'password_confirm' => '123456',
                ],
                ['csrf_token' => $csrf],
                'POST'
            );

            $otpCountStmt = $this->pdo->prepare('SELECT COUNT(*) FROM auth_otps WHERE email = :e');
            $otpCountStmt->execute([':e' => $email]);
            $this->assertSame(0, (int) $otpCountStmt->fetchColumn(), 'Không được tạo OTP khi mật khẩu chưa đạt điều kiện bảo mật.');

            $userCountStmt = $this->pdo->prepare('SELECT COUNT(*) FROM users WHERE username = :u');
            $userCountStmt->execute([':u' => $username]);
            $this->assertSame(0, (int) $userCountStmt->fetchColumn(), 'Không được tạo user khi mật khẩu chưa đạt điều kiện bảo mật.');
        } finally {
            $this->pdo->prepare('DELETE FROM auth_otps WHERE email = :e')->execute([':e' => $email]);
            $this->pdo->prepare('DELETE FROM users WHERE username = :u')->execute([':u' => $username]);
        }
    }
}
