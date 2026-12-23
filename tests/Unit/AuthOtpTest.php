<?php
declare(strict_types=1);

namespace Tests\Unit;

use Tests\TestCase;

class AuthOtpTest extends TestCase {
    protected bool $useTransaction = true;

    public function setUp(): void {
        parent::setUp();
        require_once __DIR__ . '/../../config/auth_otp.php';
        require_once __DIR__ . '/../../config/smtp_mailer.php';
        require_once __DIR__ . '/../../config/student_email.php';
    }

    public function testGenerateSixDigitOtpAndMaskEmailAddress(): void {
        for ($i = 0; $i < 10; $i++) {
            $otp = generateSixDigitOtp();
            $this->assertSame(6, strlen($otp));
            $this->assertSame(1, preg_match('/^\d{6}$/', $otp));
        }

        $masked = maskEmailAddress('nguyenvana@gmail.com');
        $this->assertTrue(str_ends_with($masked, '@gmail.com'));
        $this->assertTrue(str_contains($masked, '*'));
        $this->assertFalse(str_contains($masked, 'nguyenvana'));

        $this->assertSame('a*@uth.edu.vn', maskEmailAddress('ab@uth.edu.vn'));
    }

    public function testCreateAndVerifyStudentOtpConsumesChallengeOnce(): void {
        $email = 'otp-unit-' . bin2hex(random_bytes(5)) . '@gmail.com';
        $challenge = createAuthOtpChallenge(
            $this->pdo,
            'student_register',
            $email,
            null,
            ['username' => 'svtest01', 'full_name' => 'Sinh Vien Test'],
            '127.0.0.1'
        );

        $this->assertGreaterThanOrEqual(1, $challenge['id']);
        $this->assertSame(1, preg_match('/^\d{6}$/', $challenge['otp']));

        $firstVerify = verifyAuthOtpChallenge(
            $this->pdo,
            $challenge['id'],
            'student_register',
            $email,
            $challenge['otp']
        );
        $this->assertTrue($firstVerify['ok']);
        $this->assertNull($firstVerify['error']);
        $this->assertSame('svtest01', $firstVerify['payload']['username'] ?? null);

        // OTP chỉ dùng được đúng 1 lần
        $secondVerify = verifyAuthOtpChallenge(
            $this->pdo,
            $challenge['id'],
            'student_register',
            $email,
            $challenge['otp']
        );
        $this->assertFalse($secondVerify['ok']);
        $this->assertTrue($secondVerify['locked']);
    }

    public function testVerifyAuthOtpLocksChallengeAfterFiveWrongAttempts(): void {
        $email = 'otp-lock-' . bin2hex(random_bytes(5)) . '@gmail.com';
        $challenge = createAuthOtpChallenge($this->pdo, 'student_login', $email, null, [], '127.0.0.1');
        $wrongOtp = $challenge['otp'] === '000000' ? '111111' : '000000';

        for ($i = 1; $i < AUTH_OTP_MAX_ATTEMPTS; $i++) {
            $res = verifyAuthOtpChallenge($this->pdo, $challenge['id'], 'student_login', $email, $wrongOtp);
            $this->assertFalse($res['ok']);
            $this->assertFalse($res['locked']);
            $this->assertSame(AUTH_OTP_MAX_ATTEMPTS - $i, $res['remaining_attempts']);
        }

        $fifth = verifyAuthOtpChallenge($this->pdo, $challenge['id'], 'student_login', $email, $wrongOtp);
        $this->assertFalse($fifth['ok']);
        $this->assertTrue($fifth['locked']);
        $this->assertSame(0, $fifth['remaining_attempts']);

        // Sau khi khóa, kể cả nhập đúng OTP vẫn bị từ chối
        $afterLock = verifyAuthOtpChallenge($this->pdo, $challenge['id'], 'student_login', $email, $challenge['otp']);
        $this->assertFalse($afterLock['ok']);
        $this->assertTrue($afterLock['locked']);
    }

    public function testOtpResendCooldownReflectsRecentChallenge(): void {
        $email = 'otp-cool-' . bin2hex(random_bytes(5)) . '@gmail.com';
        $this->assertSame(0, getOtpResendCooldownRemaining($this->pdo, 'student_login', $email));

        $challenge = createAuthOtpChallenge($this->pdo, 'student_login', $email, null, [], '127.0.0.1');
        $remaining = getOtpResendCooldownRemaining($this->pdo, 'student_login', $email);
        $this->assertGreaterThanOrEqual(50, $remaining);

        // Giả lập đã trôi qua hơn 60 giây
        $this->pdo->prepare('UPDATE auth_otps SET created_at = DATE_SUB(NOW(), INTERVAL 65 SECOND) WHERE id = :id')
            ->execute([':id' => $challenge['id']]);
        $this->assertSame(0, getOtpResendCooldownRemaining($this->pdo, 'student_login', $email));
    }

    public function testSendStudentOtpEmailDryRunBuildsValidContent(): void {
        $loginMail = sendStudentOtpEmail(
            'sv.demo@gmail.com',
            'Nguyễn Văn A',
            '739204',
            'student_login',
            5,
            ['dry_run' => true]
        );
        $this->assertTrue($loginMail['ok']);
        $this->assertSame('dry_run', $loginMail['transport']);
        $this->assertTrue(str_contains($loginMail['subject'], 'đăng nhập'));
        $this->assertTrue(str_contains($loginMail['html'], '739204'));
        $this->assertTrue(str_contains($loginMail['text'], '739204'));

        $regMail = sendStudentOtpEmail(
            'sv.demo@gmail.com',
            'Nguyễn Văn A',
            '582910',
            'student_register',
            5,
            ['dry_run' => true]
        );
        $this->assertTrue($regMail['ok']);
        $this->assertTrue(str_contains($regMail['subject'], 'đăng ký'));
        $this->assertTrue(str_contains($regMail['html'], '582910'));
    }

    public function testPasswordResetOtpChallengeAndEmailTemplate(): void {
        $email = 'otp-reset-' . bin2hex(random_bytes(5)) . '@gmail.com';
        $challenge = createAuthOtpChallenge(
            $this->pdo,
            'password_reset',
            $email,
            null,
            ['username' => 'svreset01'],
            '127.0.0.1'
        );

        $this->assertGreaterThanOrEqual(1, $challenge['id']);
        $this->assertSame('password_reset', $challenge['purpose']);
        $this->assertSame(1, preg_match('/^\d{6}$/', $challenge['otp']));

        $mail = sendStudentOtpEmail(
            $email,
            'Sinh Viên Reset',
            $challenge['otp'],
            'password_reset',
            5,
            ['dry_run' => true]
        );
        $this->assertTrue($mail['ok']);
        $this->assertTrue(str_contains($mail['subject'], 'đặt lại mật khẩu'));
        $this->assertTrue(str_contains($mail['html'], $challenge['otp']));

        $verify = verifyAuthOtpChallenge($this->pdo, $challenge['id'], 'password_reset', $email, $challenge['otp']);
        $this->assertTrue($verify['ok']);
        $this->assertSame('svreset01', $verify['payload']['username'] ?? null);
    }

    public function testUthStudentEmailSuggestionAndValidation(): void {
        $this->assertSame('annv0123@ut.edu.vn', suggestUthStudentEmail('Nguyễn Văn An', '2251120123'));
        $this->assertSame('baodq0789@ut.edu.vn', suggestUthStudentEmail('Đặng Quốc Bảo', '054205000789'));
        $this->assertSame('thuntm2345@ut.edu.vn', suggestUthStudentEmail('Nguyễn Thị Minh Thư', '2251122345'));

        $valid = validateUthStudentEmail('annv0123@ut.edu.vn', 'Nguyễn Văn An', '2251120123');
        $this->assertTrue($valid['ok']);
        $this->assertNull($valid['error']);

        $wrongDomain = validateUthStudentEmail('annv0123@gmail.com', 'Nguyễn Văn An', '2251120123');
        $this->assertFalse($wrongDomain['ok']);

        $missingDigits = validateUthStudentEmail('annv@ut.edu.vn', 'Nguyễn Văn An', '2251120123');
        $this->assertFalse($missingDigits['ok']);

        $mismatchName = validateUthStudentEmail('binhnt0123@ut.edu.vn', 'Nguyễn Văn An', '2251120123');
        $this->assertFalse($mismatchName['ok']);

        $mismatchDigits = validateUthStudentEmail('annv9999@ut.edu.vn', 'Nguyễn Văn An', '2251120123');
        $this->assertFalse($mismatchDigits['ok']);
    }

    public function testParseHttpRelayResponseBodyHandlesJsonAndHtmlErrors(): void {
        $okRes = parseHttpRelayResponseBody('{"ok":true}');
        $this->assertTrue($okRes['ok']);
        $this->assertNull($okRes['error']);

        $deniedRes = parseHttpRelayResponseBody('{"ok":false,"error":"Unauthorized relay secret."}');
        $this->assertFalse($deniedRes['ok']);
        $this->assertSame('Unauthorized relay secret.', $deniedRes['error']);

        $htmlRes = parseHttpRelayResponseBody('<!DOCTYPE html><html><body>accounts.google.com</body></html>');
        $this->assertFalse($htmlRes['ok']);
        $this->assertStringContainsString('HTML', (string) $htmlRes['error']);
    }

    public function testParseResendResponseBodyHandlesSuccessAndErrors(): void {
        $okRes = parseResendResponseBody(200, '{"id":"re_123456789"}');
        $this->assertTrue($okRes['ok']);
        $this->assertSame('re_123456789', $okRes['id'] ?? null);
        $this->assertNull($okRes['error']);

        $errRes = parseResendResponseBody(403, '{"statusCode":403,"message":"Domain uthstatus.id.vn is not verified"}');
        $this->assertFalse($errRes['ok']);
        $this->assertStringContainsString('not verified', (string) $errRes['error']);

        $badRes = parseResendResponseBody(502, 'Bad Gateway');
        $this->assertFalse($badRes['ok']);
        $this->assertStringContainsString('502', (string) $badRes['error']);
    }
}
