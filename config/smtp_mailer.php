<?php
/**
 * UTH STATUS — Pure-PHP Gmail SMTP Mailer cho OTP xác thực Sinh viên.
 *
 * Sử dụng socket TLS/SSL chuẩn PHP (không cần Composer/PHPMailer) và tự động
 * fallback sang `storage/otp_mail.log` khi chưa cấu hình thông tin Gmail SMTP.
 */

declare(strict_types=1);

/**
 * Tải cấu hình SMTP theo thứ tự ưu tiên:
 * 1) Giá trị mặc định
 * 2) File `config/mail_config.local.php` (nếu tồn tại)
 * 3) Biến môi trường `UTH_SMTP_*`
 * 4) Mảng `$override` truyền trực tiếp (dùng trong test/runtime override)
 *
 * @param array<string, mixed>|null $override
 * @return array<string, mixed>
 */
function loadSmtpMailConfig(?array $override = null): array
{
    $config = [
        'host'           => 'smtp.gmail.com',
        'port'           => 587,
        'encryption'     => 'tls',
        'username'       => '',
        'password'       => '',
        'from_email'     => '',
        'from_name'      => 'UTH STATUS',
        'timeout'        => 15,
        'resend_api_key' => '',
    ];

    $localFile = __DIR__ . '/mail_config.local.php';
    if (is_file($localFile)) {
        $loaded = require $localFile;
        if (is_array($loaded)) {
            $config = array_merge($config, $loaded);
        }
    }

    $envMap = [
        'UTH_SMTP_HOST'       => 'host',
        'UTH_SMTP_PORT'       => 'port',
        'UTH_SMTP_ENCRYPTION' => 'encryption',
        'UTH_SMTP_USER'       => 'username',
        'UTH_SMTP_PASS'       => 'password',
        'UTH_SMTP_FROM_EMAIL' => 'from_email',
        'UTH_SMTP_FROM_NAME'  => 'from_name',
        'UTH_SMTP_TIMEOUT'    => 'timeout',
        'UTH_RESEND_API_KEY'  => 'resend_api_key',
        'RESEND_API_KEY'      => 'resend_api_key',
    ];

    foreach ($envMap as $envKey => $cfgKey) {
        $val = getenv($envKey);
        if ($val !== false && $val !== '') {
            $config[$cfgKey] = ($cfgKey === 'port' || $cfgKey === 'timeout') ? (int) $val : $val;
        }
    }

    if (is_array($override)) {
        $config = array_merge($config, $override);
    }

    $config['host']       = trim((string) ($config['host'] ?? 'smtp.gmail.com'));
    $config['port']       = (int) ($config['port'] ?? 587);
    $config['encryption'] = strtolower(trim((string) ($config['encryption'] ?? 'tls')));
    $config['username']   = trim((string) ($config['username'] ?? ''));
    $config['password']   = str_replace(' ', '', trim((string) ($config['password'] ?? '')));
    $config['from_email'] = trim((string) ($config['from_email'] ?? ''));
    if ($config['from_email'] === '') {
        $config['from_email'] = $config['username'];
    }
    $config['from_name'] = trim((string) ($config['from_name'] ?? 'UTH STATUS')) ?: 'UTH STATUS';
    $config['timeout']   = max(5, (int) ($config['timeout'] ?? 15));
    $config['resend_api_key'] = trim((string) ($config['resend_api_key'] ?? ''));

    return $config;
}

/**
 * Kiểm tra cấu hình SMTP đã có đủ host, username và App Password chưa.
 *
 * @param array<string, mixed> $config
 */
function isSmtpConfigured(array $config): bool
{
    return !empty($config['host'])
        && !empty($config['username'])
        && !empty($config['password'])
        && filter_var((string) ($config['from_email'] ?: $config['username']), FILTER_VALIDATE_EMAIL) !== false;
}

/**
 * Làm sạch chuỗi header email để chống header injection.
 */
function sanitizeMailHeaderValue(string $value): string
{
    return trim(str_replace(["\r", "\n", "\0"], '', $value));
}

/**
 * Mã hóa header UTF-8 theo RFC 2047 (Base64).
 */
function encodeMailHeaderUtf8(string $value): string
{
    $clean = sanitizeMailHeaderValue($value);
    if ($clean === '') {
        return '';
    }
    if (preg_match('/^[\x20-\x7E]+$/', $clean) === 1) {
        return $clean;
    }
    return '=?UTF-8?B?' . base64_encode($clean) . '?=';
}

/**
 * Đọc phản hồi đa dòng từ kết nối SMTP và kiểm tra mã trạng thái kỳ vọng.
 *
 * @param resource $socket
 * @param int[]    $expectedCodes
 * @return array{code:int, message:string}
 */
function smtpReadResponse($socket, array $expectedCodes): array
{
    $lines = [];
    $code = 0;

    while (!feof($socket)) {
        $line = fgets($socket, 2048);
        if ($line === false) {
            throw new RuntimeException('Không đọc được phản hồi từ máy chủ SMTP.');
        }
        $lines[] = rtrim($line, "\r\n");
        if (preg_match('/^(\d{3})([\s-])/', $line, $m) === 1) {
            $code = (int) $m[1];
            if ($m[2] === ' ') {
                break;
            }
        } else {
            break;
        }
    }

    $message = implode("\n", $lines);
    if (!in_array($code, $expectedCodes, true)) {
        throw new RuntimeException("SMTP lỗi (mã {$code}): {$message}");
    }

    return ['code' => $code, 'message' => $message];
}

/**
 * Gửi một lệnh SMTP và đọc phản hồi.
 *
 * @param resource $socket
 * @param int[]    $expectedCodes
 * @return array{code:int, message:string}
 */
function smtpSendCommand($socket, string $command, array $expectedCodes): array
{
    $written = fwrite($socket, $command . "\r\n");
    if ($written === false) {
        throw new RuntimeException('Không thể gửi dữ liệu tới máy chủ SMTP.');
    }
    return smtpReadResponse($socket, $expectedCodes);
}

/**
 * Gửi email qua giao thức SMTP (hỗ trợ Gmail STARTTLS cổng 587 hoặc SSL cổng 465).
 *
 * @param array<string, mixed>|null $configOverride
 * @return array{ok:bool, error:?string}
 */
function sendEmailViaSmtp(
    string $toEmail,
    string $toName,
    string $subject,
    string $htmlBody,
    string $textBody = '',
    ?array $configOverride = null
): array {
    $config    = loadSmtpMailConfig($configOverride);
    $toEmail   = sanitizeMailHeaderValue($toEmail);
    $toName    = sanitizeMailHeaderValue($toName);
    $subject   = sanitizeMailHeaderValue($subject);
    $fromEmail = sanitizeMailHeaderValue((string) $config['from_email']);
    $fromName  = sanitizeMailHeaderValue((string) $config['from_name']);

    if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => 'Địa chỉ email người nhận không hợp lệ.'];
    }
    if (!isSmtpConfigured($config)) {
        return ['ok' => false, 'error' => 'Chưa cấu hình tài khoản/mật khẩu ứng dụng SMTP Gmail.'];
    }

    $transport = ($config['encryption'] === 'ssl') ? 'ssl' : 'tcp';
    $remote    = "{$transport}://{$config['host']}:{$config['port']}";
    $context   = stream_context_create([
        'ssl' => [
            'verify_peer'       => true,
            'verify_peer_name'  => true,
            'allow_self_signed' => false,
        ],
    ]);

    $errno  = 0;
    $errstr = '';
    $socket = @stream_socket_client($remote, $errno, $errstr, (int) $config['timeout'], STREAM_CLIENT_CONNECT, $context);
    if (!is_resource($socket)) {
        return ['ok' => false, 'error' => "Không thể kết nối SMTP ({$errno}): {$errstr}"];
    }

    stream_set_timeout($socket, (int) $config['timeout']);

    try {
        smtpReadResponse($socket, [220]);

        $ehloHost = preg_replace('/[^a-zA-Z0-9.-]/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost')) ?: 'localhost';
        smtpSendCommand($socket, "EHLO {$ehloHost}", [250]);

        if ($config['encryption'] === 'tls') {
            smtpSendCommand($socket, 'STARTTLS', [220]);
            $cryptoOk = @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT);
            if ($cryptoOk !== true) {
                throw new RuntimeException('Không thể bật mã hóa STARTTLS với máy chủ SMTP.');
            }
            smtpSendCommand($socket, "EHLO {$ehloHost}", [250]);
        }

        smtpSendCommand($socket, 'AUTH LOGIN', [334]);
        smtpSendCommand($socket, base64_encode((string) $config['username']), [334]);
        smtpSendCommand($socket, base64_encode((string) $config['password']), [235]);

        smtpSendCommand($socket, "MAIL FROM:<{$fromEmail}>", [250]);
        smtpSendCommand($socket, "RCPT TO:<{$toEmail}>", [250, 251]);
        smtpSendCommand($socket, 'DATA', [354]);

        if ($textBody === '') {
            $textBody = trim(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>', '</div>'], "\n", $htmlBody)));
        }

        $boundary = '=_uth_otp_' . bin2hex(random_bytes(12));
        $fromHeader = $fromName !== ''
            ? encodeMailHeaderUtf8($fromName) . " <{$fromEmail}>"
            : "<{$fromEmail}>";
        $toHeader = $toName !== ''
            ? encodeMailHeaderUtf8($toName) . " <{$toEmail}>"
            : "<{$toEmail}>";
        $messageId = sprintf('<%s.%d@uth-status.local>', bin2hex(random_bytes(8)), time());

        $headers = [
            'Date: ' . date('r'),
            'From: ' . $fromHeader,
            'To: ' . $toHeader,
            'Subject: ' . encodeMailHeaderUtf8($subject),
            'Message-ID: ' . $messageId,
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
        ];

        $bodyParts = [
            "--{$boundary}",
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            '',
            rtrim(chunk_split(base64_encode($textBody), 76, "\r\n")),
            "--{$boundary}",
            'Content-Type: text/html; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            '',
            rtrim(chunk_split(base64_encode($htmlBody), 76, "\r\n")),
            "--{$boundary}--",
        ];

        $rawMessage = implode("\r\n", $headers) . "\r\n\r\n" . implode("\r\n", $bodyParts);
        // Dot-stuffing theo RFC 5321
        $rawMessage = preg_replace('/(?m)^\./', '..', $rawMessage);

        $written = fwrite($socket, $rawMessage . "\r\n.\r\n");
        if ($written === false) {
            throw new RuntimeException('Không thể gửi nội dung email qua SMTP.');
        }

        smtpReadResponse($socket, [250]);
        @smtpSendCommand($socket, 'QUIT', [221]);
        @fclose($socket);

        return ['ok' => true, 'error' => null];
    } catch (Throwable $e) {
        @fclose($socket);
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

/**
 * Kiểm tra phản hồi trả về từ HTTPS mail relay để phát hiện trang HTML đăng nhập hoặc JSON báo lỗi.
 *
 * @return array{ok:bool, error:?string}
 */
function parseHttpRelayResponseBody(string $body): array {
    $trimmed = trim($body);
    if ($trimmed !== '' && (stripos($trimmed, '<html') !== false || stripos($trimmed, 'accounts.google.com') !== false)) {
        return ['ok' => false, 'error' => 'HTTPS mail relay trả về trang HTML/đăng nhập thay vì JSON (kiểm tra quyền truy cập Anyone của Web App).'];
    }

    $decoded = json_decode($trimmed, true);
    if (is_array($decoded) && array_key_exists('ok', $decoded) && $decoded['ok'] !== true) {
        return ['ok' => false, 'error' => (string) ($decoded['error'] ?? 'HTTPS mail relay báo lỗi khi gửi email.')];
    }

    return ['ok' => true, 'error' => null];
}

/**
 * Gửi email qua HTTPS webhook relay (dự phòng khi hosting cloud chặn cổng SMTP 587/465).
 *
 * @return array{ok:bool, error:?string}
 */
function sendEmailViaHttpRelay(
    string $toEmail,
    string $toName,
    string $subject,
    string $htmlBody,
    string $textBody,
    string $webhookUrl,
    string $secret = '',
    string $replyTo = ''
): array {
    $toEmail    = sanitizeMailHeaderValue($toEmail);
    $toName     = sanitizeMailHeaderValue($toName);
    $subject    = sanitizeMailHeaderValue($subject);
    $webhookUrl = trim($webhookUrl);
    $replyTo    = sanitizeMailHeaderValue($replyTo);

    if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => 'Địa chỉ email người nhận không hợp lệ.'];
    }
    if (!filter_var($webhookUrl, FILTER_VALIDATE_URL) || stripos($webhookUrl, 'https://') !== 0) {
        return ['ok' => false, 'error' => 'URL webhook relay phải dùng giao thức HTTPS hợp lệ.'];
    }

    $bodyData = [
        'to_email' => $toEmail,
        'to_name'  => $toName,
        'subject'  => $subject,
        'html'     => $htmlBody,
        'text'     => $textBody,
        'secret'   => $secret,
    ];
    if ($replyTo !== '' && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
        $bodyData['reply_to'] = $replyTo;
    }

    $payload = json_encode($bodyData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    if ($payload === false) {
        return ['ok' => false, 'error' => 'Không thể mã hóa dữ liệu email JSON.'];
    }

    if (function_exists('curl_init')) {
        $ch = curl_init($webhookUrl);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json; charset=UTF-8'],
        ]);
        $respBody = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr  = curl_error($ch);
        curl_close($ch);

        if ($respBody === false || $httpCode < 200 || $httpCode >= 300) {
            return ['ok' => false, 'error' => $curlErr !== '' ? $curlErr : "HTTP relay lỗi mã {$httpCode}"];
        }
        return parseHttpRelayResponseBody((string) $respBody);
    }

    $ctx = stream_context_create([
        'http' => [
            'method'  => 'POST',
            'header'  => "Content-Type: application/json; charset=UTF-8\r\n",
            'content' => $payload,
            'timeout' => 15,
        ],
    ]);
    $raw = @file_get_contents($webhookUrl, false, $ctx);
    if ($raw === false) {
        return ['ok' => false, 'error' => 'Không thể gửi yêu cầu tới HTTPS mail relay.'];
    }
    return parseHttpRelayResponseBody((string) $raw);
}

/**
 * Tạo nội dung email OTP và gửi cho sinh viên (SMTP Gmail nếu đã cấu hình,
 * hoặc fallback sang `storage/otp_mail.log` khi chưa thiết lập App Password).
 *
 * @param array<string, mixed> $options Hỗ trợ: 'dry_run' => bool, 'log_path' => string, 'smtp_config' => array
 * @return array{ok:bool, transport:string, subject:string, html:string, text:string, error:?string}
 */
function sendStudentOtpEmail(
    string $toEmail,
    string $toName,
    string $otpCode,
    string $purpose,
    int $ttlMinutes = 5,
    array $options = []
): array {
    $purposeMeta = [
        'student_register' => [
            'action_label' => 'Đăng ký tài khoản Sinh viên',
            'subject'      => '[UTH STATUS] Mã OTP xác thực đăng ký tài khoản',
        ],
        'password_reset'   => [
            'action_label' => 'Đặt lại mật khẩu tài khoản',
            'subject'      => '[UTH STATUS] Mã OTP đặt lại mật khẩu',
        ],
        'student_login'    => [
            'action_label' => 'Đăng nhập tài khoản Sinh viên',
            'subject'      => '[UTH STATUS] Mã OTP xác thực đăng nhập',
        ],
    ];
    $meta        = $purposeMeta[$purpose] ?? $purposeMeta['student_login'];
    $actionLabel = $meta['action_label'];
    $subject     = $meta['subject'];

    $safeName = htmlspecialchars($toName !== '' ? $toName : 'Sinh viên UTH', ENT_QUOTES, 'UTF-8');
    $safeOtp  = htmlspecialchars($otpCode, ENT_QUOTES, 'UTF-8');
    $safeAct  = htmlspecialchars($actionLabel, ENT_QUOTES, 'UTF-8');

    $baseUrlForLogo = detectAppBaseUrl();
    $logoUrl = htmlspecialchars(
        (str_starts_with($baseUrlForLogo, 'https://') ? $baseUrlForLogo : 'https://www.uthstatus.id.vn') . '/assets/img/uth-email-avatar.png',
        ENT_QUOTES,
        'UTF-8'
    );

    $htmlBody = <<<HTML
<!DOCTYPE html>
<html lang="vi">
<head><meta charset="UTF-8" /></head>
<body style="margin:0;padding:24px;background:#f4f7f9;font-family:Arial,Helvetica,sans-serif;color:#111827;">
  <div style="max-width:520px;margin:0 auto;background:#ffffff;border:1px solid #e5e7eb;border-radius:12px;overflow:hidden;">
    <div style="background:#00696b;color:#ffffff;padding:16px 24px;">
      <table role="presentation" cellpadding="0" cellspacing="0" border="0">
        <tr>
          <td style="padding-right:12px;vertical-align:middle;">
            <img src="{$logoUrl}" alt="UTH" width="42" height="42" style="display:block;width:42px;height:42px;border-radius:50%;background:#ffffff;object-fit:contain;" />
          </td>
          <td style="vertical-align:middle;">
            <div style="font-size:18px;font-weight:700;line-height:1.2;">UTH STATUS</div>
            <div style="font-size:12px;opacity:0.92;margin-top:2px;">Hệ thống Lịch &amp; Trạng thái Dịch vụ CNTT — ĐH GTVT TP.HCM</div>
          </td>
        </tr>
      </table>
    </div>
    <div style="padding:24px;">
      <p style="margin:0 0 12px 0;font-size:14px;">Xin chào <strong>{$safeName}</strong>,</p>
      <p style="margin:0 0 16px 0;font-size:14px;line-height:1.5;">
        Bạn vừa yêu cầu <strong>{$safeAct}</strong> trên cổng UTH STATUS. Vui lòng nhập mã xác thực OTP gồm 6 chữ số bên dưới để tiếp tục:
      </p>
      <div style="margin:20px 0;padding:16px;background:#f0fdfa;border:1px dashed #008285;border-radius:10px;text-align:center;">
        <span style="font-size:30px;font-weight:700;letter-spacing:8px;color:#00696b;font-family:'Courier New',monospace;">{$safeOtp}</span>
      </div>
      <p style="margin:0 0 10px 0;font-size:13px;color:#4b5563;">
        • Mã OTP có hiệu lực trong <strong>{$ttlMinutes} phút</strong> và chỉ sử dụng được một lần.<br />
        • Tuyệt đối không chia sẻ mã này cho bất kỳ ai. Nếu không phải bạn thực hiện, vui lòng bỏ qua email này.
      </p>
    </div>
    <div style="padding:12px 24px;background:#f9fafb;border-top:1px solid #e5e7eb;font-size:12px;color:#6b7280;">
      Email được gửi tự động từ hệ thống UTH STATUS.
    </div>
  </div>
</body>
</html>
HTML;

    $displayName = $toName !== '' ? $toName : 'Sinh viên UTH';
    $textBody = implode("\n", [
        "Xin chào {$displayName},",
        '',
        "Bạn vừa yêu cầu {$actionLabel} trên UTH STATUS.",
        "Mã OTP xác thực của bạn là: {$otpCode}",
        "Mã có hiệu lực trong {$ttlMinutes} phút và chỉ dùng một lần.",
        'Không chia sẻ mã này cho người khác.',
    ]);

    if (!empty($options['dry_run'])) {
        return [
            'ok'        => true,
            'transport' => 'dry_run',
            'subject'   => $subject,
            'html'      => $htmlBody,
            'text'      => $textBody,
            'error'     => null,
        ];
    }

    $logEntry = sprintf(
        "[%s] TO=%s | PURPOSE=%s | SUBJECT=%s | OTP=%s\n",
        date('Y-m-d H:i:s'),
        $toEmail,
        $purpose,
        $subject,
        $otpCode
    );
    $sendRes = sendAppEmail($toEmail, $displayName, $subject, $htmlBody, $textBody, [
        'dry_run'     => !empty($options['dry_run']),
        'smtp_config' => $options['smtp_config'] ?? null,
        'log_path'    => $options['log_path'] ?? (__DIR__ . '/../storage/otp_mail.log'),
        'log_line'    => $logEntry,
    ]);

    return [
        'ok'        => $sendRes['ok'],
        'transport' => $sendRes['transport'],
        'subject'   => $subject,
        'html'      => $htmlBody,
        'text'      => $textBody,
        'error'     => $sendRes['error'],
    ];
}

/**
 * Xác định Base URL công khai của ứng dụng (hỗ trợ reverse proxy Railway HTTPS).
 */
function detectAppBaseUrl(?string $override = null): string
{
    if ($override !== null && trim($override) !== '') {
        return rtrim(trim($override), '/');
    }

    $configured = rtrim((string) (getenv('UTH_STATUS_BASE_URL') ?: getenv('UTC_STATUS_BASE_URL') ?: ''), '/');
    if ($configured !== '') {
        return $configured;
    }

    if (PHP_SAPI === 'cli' && empty($_SERVER['HTTP_HOST'])) {
        return 'http://localhost/UTC-STATUS';
    }

    $forwardedProto = strtolower(trim((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')));
    $isHttps = $forwardedProto === 'https'
        || (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || (int) ($_SERVER['SERVER_PORT'] ?? 80) === 443;
    $protocol = $isHttps ? 'https' : 'http';
    $host = trim((string) ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'localhost'));
    $scriptName = (string) ($_SERVER['SCRIPT_NAME'] ?? '/');
    $scriptDir = dirname($scriptName);
    $cleanDir = preg_replace('#/(admin|api|cron)$#i', '', str_replace('\\', '/', $scriptDir));
    $cleanDir = trim((string) $cleanDir, '/.');
    $pathPrefix = $cleanDir !== '' ? "/{$cleanDir}" : '';

    return rtrim("{$protocol}://{$host}{$pathPrefix}", '/');
}

/**
 * Kiểm tra phản hồi JSON trả về từ Resend HTTPS API (`POST https://api.resend.com/emails`).
 *
 * @return array{ok:bool, id?:string, error:?string}
 */
function parseResendResponseBody(int $httpCode, string $body): array {
    $trimmed = trim($body);
    $decoded = $trimmed !== '' ? json_decode($trimmed, true) : null;
    if ($httpCode >= 200 && $httpCode < 300 && is_array($decoded) && !empty($decoded['id'])) {
        return ['ok' => true, 'id' => (string) $decoded['id'], 'error' => null];
    }
    if (is_array($decoded)) {
        $msg = (string) ($decoded['message'] ?? $decoded['error'] ?? '');
        if ($msg !== '') {
            return ['ok' => false, 'error' => $msg];
        }
    }
    return ['ok' => false, 'error' => "Resend API lỗi mã HTTP {$httpCode}"];
}

/**
 * Gửi email trực tiếp qua Resend HTTPS API (hỗ trợ tên miền riêng như `@uthstatus.id.vn`, không bị chặn cổng SMTP).
 *
 * @return array{ok:bool, id?:string, error:?string}
 */
function sendEmailViaResendApi(
    string $toEmail,
    string $toName,
    string $subject,
    string $htmlBody,
    string $textBody,
    string $apiKey,
    string $fromEmail,
    string $fromName = 'UTH STATUS',
    string $replyTo = ''
): array {
    $toEmail   = sanitizeMailHeaderValue($toEmail);
    $toName    = sanitizeMailHeaderValue($toName);
    $subject   = sanitizeMailHeaderValue($subject);
    $apiKey    = trim($apiKey);
    $fromEmail = sanitizeMailHeaderValue($fromEmail);
    $fromName  = sanitizeMailHeaderValue($fromName) ?: 'UTH STATUS';
    $replyTo   = sanitizeMailHeaderValue($replyTo);

    if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => 'Địa chỉ email người nhận không hợp lệ.'];
    }
    if ($apiKey === '') {
        return ['ok' => false, 'error' => 'Chưa cấu hình Resend API Key.'];
    }
    if (!filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
        $fromEmail = 'thongbao@uthstatus.id.vn';
    }

    $bodyData = [
        'from'    => "{$fromName} <{$fromEmail}>",
        'to'      => [$toEmail],
        'subject' => $subject,
        'html'    => $htmlBody,
        'text'    => $textBody,
    ];
    if ($replyTo !== '' && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
        $bodyData['reply_to'] = $replyTo;
    }

    $payload = json_encode($bodyData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($payload === false) {
        return ['ok' => false, 'error' => 'Không thể mã hóa dữ liệu email JSON.'];
    }

    $apiUrl = 'https://api.resend.com/emails';
    if (function_exists('curl_init')) {
        $ch = curl_init($apiUrl);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $apiKey,
                'Content-Type: application/json; charset=UTF-8',
            ],
        ]);
        $respBody = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr  = curl_error($ch);
        curl_close($ch);

        if ($respBody === false) {
            return ['ok' => false, 'error' => $curlErr !== '' ? $curlErr : 'Không thể kết nối Resend API.'];
        }
        return parseResendResponseBody($httpCode, (string) $respBody);
    }

    $ctx = stream_context_create([
        'http' => [
            'method'        => 'POST',
            'header'        => "Authorization: Bearer {$apiKey}\r\nContent-Type: application/json; charset=UTF-8\r\n",
            'content'       => $payload,
            'timeout'       => 15,
            'ignore_errors' => true,
        ],
    ]);
    $raw = @file_get_contents($apiUrl, false, $ctx);
    if ($raw === false) {
        return ['ok' => false, 'error' => 'Không thể gửi yêu cầu tới Resend API.'];
    }
    $httpCode = 0;
    if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
        $httpCode = (int) $m[1];
    }
    return parseResendResponseBody($httpCode, (string) $raw);
}

/**
 * Gửi email chung của hệ thống UTH STATUS qua Resend API -> HTTPS Relay -> SMTP -> Log cục bộ.
 *
 * @param array<string, mixed> $options Hỗ trợ: 'dry_run', 'smtp_config', 'log_path', 'log_line'
 * @return array{ok:bool, transport:string, error:?string}
 */
function sendAppEmail(
    string $toEmail,
    string $toName,
    string $subject,
    string $htmlBody,
    string $textBody = '',
    array $options = []
): array {
    $toEmail = trim($toEmail);
    if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'transport' => 'invalid', 'error' => 'Địa chỉ email người nhận không hợp lệ.'];
    }

    $displayName = trim($toName) !== '' ? trim($toName) : 'Thành viên UTH';
    if ($textBody === '') {
        $plain = str_replace(['<br>', '<br/>', '<br />', '</p>', '</tr>', '</li>', '</h1>', '</h2>', '</h3>'], "\n", $htmlBody);
        $textBody = trim(html_entity_decode(strip_tags($plain), ENT_QUOTES, 'UTF-8'));
    }

    if (!empty($options['dry_run'])) {
        return ['ok' => true, 'transport' => 'dry_run', 'error' => null];
    }

    $disableSmtp  = (getenv('UTH_MAIL_DISABLE_SMTP') === '1');
    $smtpConfig   = loadSmtpMailConfig(is_array($options['smtp_config'] ?? null) ? $options['smtp_config'] : null);
    $resendApiKey = trim((string) ($smtpConfig['resend_api_key'] ?? ''));
    if (!$disableSmtp && $resendApiKey !== '') {
        $resendFrom = trim((string) ($smtpConfig['from_email'] ?? ''));
        if (!filter_var($resendFrom, FILTER_VALIDATE_EMAIL)) {
            $resendFrom = 'thongbao@uthstatus.id.vn';
        }
        $resendResult = sendEmailViaResendApi(
            $toEmail,
            $displayName,
            $subject,
            $htmlBody,
            $textBody,
            $resendApiKey,
            $resendFrom,
            (string) ($smtpConfig['from_name'] ?? 'UTH STATUS')
        );
        return [
            'ok'        => $resendResult['ok'],
            'transport' => 'resend',
            'error'     => $resendResult['error'],
        ];
    }

    $webhookUrl  = trim((string) (getenv('UTH_MAIL_WEBHOOK_URL') ?: ''));
    if (!$disableSmtp && $webhookUrl !== '') {
        $relayResult = sendEmailViaHttpRelay(
            $toEmail,
            $displayName,
            $subject,
            $htmlBody,
            $textBody,
            $webhookUrl,
            (string) (getenv('UTH_MAIL_WEBHOOK_SECRET') ?: ''),
            (string) ($smtpConfig['from_email'] ?? '')
        );
        return [
            'ok'        => $relayResult['ok'],
            'transport' => 'http_relay',
            'error'     => $relayResult['error'],
        ];
    }

    if (!$disableSmtp && isSmtpConfigured($smtpConfig)) {
        $smtpResult = sendEmailViaSmtp($toEmail, $displayName, $subject, $htmlBody, $textBody, $smtpConfig);
        return [
            'ok'        => $smtpResult['ok'],
            'transport' => 'smtp',
            'error'     => $smtpResult['error'],
        ];
    }

    $logPath = (string) ($options['log_path'] ?? (__DIR__ . '/../storage/mail_notifications.log'));
    $logDir  = dirname($logPath);
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0775, true);
    }

    $logLine = isset($options['log_line']) && is_string($options['log_line'])
        ? rtrim($options['log_line'], "\r\n") . "\n"
        : sprintf("[%s] TO=%s | SUBJECT=%s\n", date('Y-m-d H:i:s'), $toEmail, $subject);

    $written = @file_put_contents($logPath, $logLine, FILE_APPEND | LOCK_EX);
    return [
        'ok'        => $written !== false,
        'transport' => 'log',
        'error'     => $written === false ? 'Không thể ghi file log email cục bộ.' : null,
    ];
}

/**
 * Gửi email thông báo cho sinh viên khi báo cáo sự cố FIFO đã được xử lý xong.
 *
 * @return array{ok:bool, transport:string, error:?string}
 */
function sendFifoResolvedEmail(
    string $toEmail,
    string $toName,
    int $reportId,
    string $reportTitle,
    string $serviceName,
    string $adminNote = '',
    ?string $siteUrl = null
): array {
    $baseUrl       = detectAppBaseUrl($siteUrl);
    $logoUrl       = htmlspecialchars(
        (str_starts_with($baseUrl, 'https://') ? $baseUrl : 'https://www.uthstatus.id.vn') . '/assets/img/uth-email-avatar.png',
        ENT_QUOTES,
        'UTF-8'
    );
    $portalUrl     = htmlspecialchars("{$baseUrl}/index.php", ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeName      = htmlspecialchars($toName !== '' ? $toName : 'Sinh viên UTH', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeTitle     = htmlspecialchars($reportTitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeService   = htmlspecialchars($serviceName !== '' ? $serviceName : 'Hệ thống chung', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeNote      = $adminNote !== ''
        ? nl2br(htmlspecialchars($adminNote, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'))
        : 'Đội ngũ kỹ thuật CNTT đã kiểm tra và khắc phục xong sự cố bạn phản ánh.';
    $subject       = "[UTH STATUS] Sự cố #{$reportId} bạn báo cáo đã được hoàn thành";

    $htmlBody = <<<HTML
<!DOCTYPE html>
<html lang="vi">
<head><meta charset="UTF-8" /></head>
<body style="margin:0;padding:24px;background:#f4f7f9;font-family:Arial,Helvetica,sans-serif;color:#111827;">
  <div style="max-width:560px;margin:0 auto;background:#ffffff;border:1px solid #e5e7eb;border-radius:12px;overflow:hidden;">
    <div style="background:#0f766e;color:#ffffff;padding:16px 24px;">
      <table role="presentation" cellpadding="0" cellspacing="0" border="0">
        <tr>
          <td style="padding-right:12px;vertical-align:middle;">
            <img src="{$logoUrl}" alt="UTH" width="42" height="42" style="display:block;width:42px;height:42px;border-radius:50%;background:#ffffff;object-fit:contain;" />
          </td>
          <td style="vertical-align:middle;">
            <div style="font-size:18px;font-weight:700;line-height:1.2;">UTH STATUS</div>
            <div style="font-size:12px;opacity:0.92;margin-top:2px;">Thông Báo Hoàn Thành Xử Lý Sự Cố — ĐH GTVT TP.HCM</div>
          </td>
        </tr>
      </table>
    </div>
    <div style="padding:24px;">
      <div style="display:inline-block;background:#dcfce7;color:#15803d;font-size:12px;font-weight:700;padding:4px 12px;border-radius:999px;margin-bottom:14px;">
        ĐÃ HOÀN THÀNH
      </div>
      <p style="margin:0 0 12px 0;font-size:14px;">Xin chào <strong>{$safeName}</strong>,</p>
      <p style="margin:0 0 14px 0;font-size:14px;line-height:1.5;">
        Báo cáo sự cố <strong>#{$reportId}: {$safeTitle}</strong> (Dịch vụ: <strong>{$safeService}</strong>) của bạn đã được xử lý <strong>hoàn thành</strong>.
      </p>
      <div style="background:#f8fafc;border-left:4px solid #0f766e;border-radius:8px;padding:12px 16px;margin:16px 0;font-size:13px;color:#334155;">
        <strong>Phản hồi từ Quản trị viên / IT:</strong><br />
        {$safeNote}
      </div>
      <div style="margin-top:20px;">
        <a href="{$portalUrl}" target="_blank" style="display:inline-block;background:#0f766e;color:#ffffff;text-decoration:none;font-weight:700;font-size:13px;padding:10px 20px;border-radius:8px;">
          Truy cập cổng UTH STATUS
        </a>
      </div>
    </div>
  </div>
</body>
</html>
HTML;

    return sendAppEmail($toEmail, $toName, $subject, $htmlBody);
}

/**
 * Gửi email phản hồi nhanh của Quản trị viên cho sinh viên khi sự cố xuất phát từ phía sinh viên/thiết bị cá nhân.
 *
 * @return array{ok:bool, transport:string, error:?string}
 */
function sendFifoQuickReplyEmail(
    string $toEmail,
    string $toName,
    int $reportId,
    string $reportTitle,
    string $serviceName,
    string $replyMessage,
    string $newStatus = 'resolved',
    ?string $siteUrl = null
): array {
    $baseUrl      = detectAppBaseUrl($siteUrl);
    $logoUrl      = htmlspecialchars(
        (str_starts_with($baseUrl, 'https://') ? $baseUrl : 'https://www.uthstatus.id.vn') . '/assets/img/uth-email-avatar.png',
        ENT_QUOTES,
        'UTF-8'
    );
    $portalUrl    = htmlspecialchars("{$baseUrl}/index.php", ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeName     = htmlspecialchars($toName !== '' ? $toName : 'Sinh viên UTH', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeTitle    = htmlspecialchars($reportTitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeService  = htmlspecialchars($serviceName !== '' ? $serviceName : 'Hệ thống chung', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeReply    = nl2br(htmlspecialchars($replyMessage, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    $badgeText    = match ($newStatus) {
        'in_progress' => 'ĐANG KIỂM TRA & PHẢN HỒI',
        'pending'     => 'CẦN BỔ SUNG THÔNG TIN',
        'rejected'    => 'KHÔNG PHẢI SỰ CỐ HỆ THỐNG',
        default       => 'PHẢN HỒI NHANH TỪ QUẢN TRỊ VIÊN',
    };
    $subject      = "[UTH STATUS] Phản hồi nhanh cho báo cáo #{$reportId}: {$reportTitle}";

    $htmlBody = <<<HTML
<!DOCTYPE html>
<html lang="vi">
<head><meta charset="UTF-8" /></head>
<body style="margin:0;padding:24px;background:#f4f7f9;font-family:Arial,Helvetica,sans-serif;color:#111827;">
  <div style="max-width:560px;margin:0 auto;background:#ffffff;border:1px solid #e5e7eb;border-radius:12px;overflow:hidden;">
    <div style="background:#0f766e;color:#ffffff;padding:16px 24px;">
      <table role="presentation" cellpadding="0" cellspacing="0" border="0">
        <tr>
          <td style="padding-right:12px;vertical-align:middle;">
            <img src="{$logoUrl}" alt="UTH" width="42" height="42" style="display:block;width:42px;height:42px;border-radius:50%;background:#ffffff;object-fit:contain;" />
          </td>
          <td style="vertical-align:middle;">
            <div style="font-size:18px;font-weight:700;line-height:1.2;">UTH STATUS</div>
            <div style="font-size:12px;opacity:0.92;margin-top:2px;">Phản Hồi Nhanh Báo Cáo Sự Cố — ĐH GTVT TP.HCM</div>
          </td>
        </tr>
      </table>
    </div>
    <div style="padding:24px;">
      <div style="display:inline-block;background:#e0f2fe;color:#0369a1;font-size:12px;font-weight:700;padding:4px 12px;border-radius:999px;margin-bottom:14px;">
        {$badgeText}
      </div>
      <p style="margin:0 0 12px 0;font-size:14px;">Xin chào <strong>{$safeName}</strong>,</p>
      <p style="margin:0 0 14px 0;font-size:14px;line-height:1.5;">
        Quản trị viên đã kiểm tra báo cáo <strong>#{$reportId}: {$safeTitle}</strong> (Dịch vụ: <strong>{$safeService}</strong>) và gửi phản hồi nhanh cho bạn như sau:
      </p>
      <div style="background:#f8fafc;border-left:4px solid #0f766e;border-radius:8px;padding:14px 16px;margin:16px 0;font-size:14px;color:#1f2937;line-height:1.6;">
        {$safeReply}
      </div>
      <p style="margin:0 0 18px 0;font-size:13px;color:#4b5563;">
        Bạn cũng có thể xem lại phản hồi này bất cứ lúc nào trong mục <strong>Báo cáo đã gửi</strong> trên cổng UTH STATUS.
      </p>
      <a href="{$portalUrl}" target="_blank" style="display:inline-block;background:#0f766e;color:#ffffff;text-decoration:none;font-weight:700;font-size:13px;padding:10px 20px;border-radius:8px;">
        Mở cổng UTH STATUS
      </a>
    </div>
  </div>
</body>
</html>
HTML;

    $textBody = "Xin chào {$toName},\n\nQuản trị viên UTH STATUS đã phản hồi báo cáo #{$reportId} ({$reportTitle} - {$serviceName}):\n\n{$replyMessage}\n\nXem lại trong mục Báo cáo đã gửi: {$baseUrl}/index.php";
    return sendAppEmail($toEmail, $toName, $subject, $htmlBody, $textBody);
}

/**
 * Gửi email thông báo mật khẩu mới cho sinh viên khi Quản trị viên cấp lại mật khẩu.
 *
 * @return array{ok:bool, transport:string, error:?string}
 */
function sendAdminPasswordIssuedEmail(
    string $toEmail,
    string $toName,
    string $username,
    string $newPassword,
    ?string $siteUrl = null
): array {
    $baseUrl      = detectAppBaseUrl($siteUrl);
    $logoUrl      = htmlspecialchars(
        (str_starts_with($baseUrl, 'https://') ? $baseUrl : 'https://www.uthstatus.id.vn') . '/assets/img/uth-email-avatar.png',
        ENT_QUOTES,
        'UTF-8'
    );
    $loginUrl     = htmlspecialchars("{$baseUrl}/admin/login.php", ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeName     = htmlspecialchars($toName !== '' ? $toName : $username, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeUsername = htmlspecialchars($username, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safePass     = htmlspecialchars($newPassword, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $subject      = '[UTH STATUS] Quản trị viên đã cấp mật khẩu đăng nhập mới';

    $htmlBody = <<<HTML
<!DOCTYPE html>
<html lang="vi">
<head><meta charset="UTF-8" /></head>
<body style="margin:0;padding:24px;background:#f4f7f9;font-family:Arial,Helvetica,sans-serif;color:#111827;">
  <div style="max-width:540px;margin:0 auto;background:#ffffff;border:1px solid #e5e7eb;border-radius:12px;overflow:hidden;">
    <div style="background:#0f766e;color:#ffffff;padding:16px 24px;">
      <table role="presentation" cellpadding="0" cellspacing="0" border="0">
        <tr>
          <td style="padding-right:12px;vertical-align:middle;">
            <img src="{$logoUrl}" alt="UTH" width="42" height="42" style="display:block;width:42px;height:42px;border-radius:50%;background:#ffffff;object-fit:contain;" />
          </td>
          <td style="vertical-align:middle;">
            <div style="font-size:18px;font-weight:700;line-height:1.2;">UTH STATUS</div>
            <div style="font-size:12px;opacity:0.92;margin-top:2px;">Cấp Lại Mật Khẩu Tài Khoản — ĐH GTVT TP.HCM</div>
          </td>
        </tr>
      </table>
    </div>
    <div style="padding:24px;">
      <p style="margin:0 0 12px 0;font-size:14px;">Xin chào <strong>{$safeName}</strong>,</p>
      <p style="margin:0 0 14px 0;font-size:14px;line-height:1.5;">
        Quản trị viên hệ thống <strong>UTH STATUS</strong> đã cấp mật khẩu đăng nhập mới cho tài khoản <code>{$safeUsername}</code> của bạn:
      </p>
      <div style="margin:18px 0;padding:14px;background:#f0fdfa;border:1px dashed #0f766e;border-radius:10px;text-align:center;">
        <span style="font-size:24px;font-weight:700;letter-spacing:2px;color:#0f766e;font-family:'Courier New',monospace;">{$safePass}</span>
      </div>
      <p style="margin:0 0 16px 0;font-size:13px;color:#4b5563;">
        Vui lòng đăng nhập và đổi lại mật khẩu cá nhân để đảm bảo an toàn cho tài khoản.
      </p>
      <a href="{$loginUrl}" target="_blank" style="display:inline-block;background:#0f766e;color:#ffffff;text-decoration:none;font-weight:700;font-size:13px;padding:10px 20px;border-radius:8px;">
        Đăng nhập UTH STATUS
      </a>
    </div>
  </div>
</body>
</html>
HTML;

    return sendAppEmail($toEmail, $toName, $subject, $htmlBody);
}
