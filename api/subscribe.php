<?php


declare(strict_types=1);
require_once __DIR__ . '/auth_guard.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/smtp_mailer.php';

/**
 * Gửi email kèm liên kết xác thực đăng ký nhận thông báo tự động.
 *
 * @return array{ok:bool, transport:string, error:?string}
 */
function sendSubscriptionVerifyEmail(string $toEmail, string $verifyUrl): array
{
    $baseUrlForLogo = detectAppBaseUrl();
    $logoUrl = htmlspecialchars(
        (str_starts_with($baseUrlForLogo, 'https://') ? $baseUrlForLogo : 'https://www.uthstatus.id.vn') . '/assets/img/uth-email-avatar.png',
        ENT_QUOTES,
        'UTF-8'
    );
    $safeEmail = htmlspecialchars($toEmail, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeUrl   = htmlspecialchars($verifyUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $subject   = '[UTH STATUS] Xác nhận đăng ký nhận thông báo qua Email';
    $htmlBody  = <<<HTML
<!DOCTYPE html>
<html lang="vi">
<head><meta charset="UTF-8" /></head>
<body style="margin:0;padding:24px;background:#f4f7f9;font-family:Arial,Helvetica,sans-serif;color:#111827;">
  <div style="max-width:540px;margin:0 auto;background:#ffffff;border:1px solid #e5e7eb;border-radius:12px;overflow:hidden;">
    <div style="background:#00696b;color:#ffffff;padding:16px 24px;">
      <table role="presentation" cellpadding="0" cellspacing="0" border="0">
        <tr>
          <td style="padding-right:12px;vertical-align:middle;">
            <img src="{$logoUrl}" alt="UTH" width="42" height="42" style="display:block;width:42px;height:42px;border-radius:50%;background:#ffffff;object-fit:contain;" />
          </td>
          <td style="vertical-align:middle;">
            <div style="font-size:18px;font-weight:700;line-height:1.2;">UTH STATUS</div>
            <div style="font-size:12px;opacity:0.92;margin-top:2px;">Cổng Đăng Ký Tự Động Nhận Thông Báo — ĐH GTVT TP.HCM</div>
          </td>
        </tr>
      </table>
    </div>
    <div style="padding:24px;">
      <p style="margin:0 0 12px 0;font-size:14px;">Xin chào,</p>
      <p style="margin:0 0 16px 0;font-size:14px;line-height:1.6;">
        Địa chỉ email <strong>{$safeEmail}</strong> vừa yêu cầu đăng ký tự động nhận thông báo sự cố và lịch bảo trì từ hệ thống <strong>UTH STATUS</strong>.
      </p>
      <p style="margin:0 0 16px 0;font-size:14px;line-height:1.6;">
        Vui lòng nhấn nút <strong>Xác nhận đăng ký</strong> bên dưới để hoàn tất đăng ký. Sau khi xác nhận, hệ thống sẽ tự động gửi thông báo mỗi khi có sự cố hoặc lịch bảo trì mới.
      </p>
      <div style="margin:24px 0;text-align:center;">
        <a href="{$safeUrl}" target="_blank" style="display:inline-block;background:#00696b;color:#ffffff;text-decoration:none;font-weight:700;font-size:15px;padding:13px 28px;border-radius:10px;">
          Xác nhận đăng ký
        </a>
      </div>
      <p style="margin:0 0 10px 0;font-size:12px;color:#6b7280;line-height:1.5;">
        Nếu nút trên không hoạt động, bạn có thể sao chép liên kết sau vào trình duyệt:
      </p>
      <p style="margin:0 0 14px 0;font-size:12px;color:#00696b;word-break:break-all;">
        {$safeUrl}
      </p>
      <p style="margin:0;font-size:12px;color:#6b7280;line-height:1.5;">
        Nếu bạn không thực hiện yêu cầu này, vui lòng bỏ qua email.
      </p>
    </div>
  </div>
</body>
</html>
HTML;

    $textBody = implode("\n", [
        'Xin chào,',
        '',
        "Địa chỉ email {$toEmail} vừa yêu cầu đăng ký nhận thông báo từ hệ thống UTH STATUS.",
        'Vui lòng nhấn hoặc mở liên kết sau để xác nhận đăng ký và hoàn tất:',
        $verifyUrl,
        '',
        'Nếu bạn không thực hiện yêu cầu này, vui lòng bỏ qua email.',
    ]);

    return sendAppEmail($toEmail, 'Thành viên UTH', $subject, $htmlBody, $textBody);
}

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

function jsonOut(int $code, array $data): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonOut(405, ['error' => 'Phương thức không được hỗ trợ (Method Not Allowed).']);
}

// ── Đọc và giải mã dữ liệu đầu vào ──────────────────────────
$rawInput = file_get_contents('php://input');
$data = is_string($rawInput) && trim($rawInput) !== '' ? json_decode($rawInput, true) : null;
if (!is_array($data) && !empty($_POST)) {
    $data = $_POST;
}

if (!is_array($data)) {
    jsonOut(400, ['error' => 'Dữ liệu JSON không hợp lệ.']);
}

$type = trim((string) ($data['type'] ?? 'email'));
$endpoint = trim((string) ($data['endpoint'] ?? ''));

// ── Kiểm tra tính hợp lệ của dữ liệu ────────────────────────
if (!in_array($type, ['email', 'slack'], true)) {
    jsonOut(400, ['error' => 'Loại thông báo không hợp lệ. Chỉ chấp nhận email hoặc slack.']);
}

try {
    $pdo = Database::getInstance();
    $pdo->exec("SET NAMES utf8mb4");

    // Nếu đăng ký bằng Email, bắt buộc sử dụng chính email của tài khoản đang đăng nhập
    if ($type === 'email') {
        $accountEmail = '';
        $sessionUserId = (int) ($_SESSION['admin_id'] ?? 0);
        if ($sessionUserId > 0) {
            $uStmt = $pdo->prepare('SELECT email FROM users WHERE id = :id LIMIT 1');
            $uStmt->execute([':id' => $sessionUserId]);
            $fetchedEmail = trim((string) ($uStmt->fetchColumn() ?: ''));
            if ($fetchedEmail !== '' && filter_var($fetchedEmail, FILTER_VALIDATE_EMAIL)) {
                $accountEmail = $fetchedEmail;
            }
        }

        if ($accountEmail !== '') {
            if ($endpoint === '') {
                $endpoint = $accountEmail;
            } elseif (strtolower($endpoint) !== strtolower($accountEmail)) {
                jsonOut(403, [
                    'error' => "Bạn chỉ có thể đăng ký nhận thông báo bằng email của chính tài khoản đang đăng nhập ({$accountEmail})."
                ]);
            }
        }
    }

    if ($endpoint === '') {
        jsonOut(400, ['error' => 'Vui lòng cung cấp địa chỉ email hoặc URL Slack Webhook.']);
    }

    if ($type === 'email') {
        if (!filter_var($endpoint, FILTER_VALIDATE_EMAIL)) {
            jsonOut(400, ['error' => 'Địa chỉ email không đúng định dạng.']);
        }
    } elseif ($type === 'slack') {
        if (!filter_var($endpoint, FILTER_VALIDATE_URL) || !str_starts_with($endpoint, 'https://hooks.slack.com/')) {
            jsonOut(400, ['error' => 'Webhook URL Slack phải bắt đầu bằng https://hooks.slack.com/']);
        }
    }

    // Kiểm tra xem endpoint đã tồn tại trong CSDL chưa
    $stmtCheck = $pdo->prepare('SELECT id, verified, token FROM subscriptions WHERE endpoint = :ep LIMIT 1');
    $stmtCheck->execute([':ep' => $endpoint]);
    $existing = $stmtCheck->fetch();

    $baseUrl = detectAppBaseUrl();

    $baseUrlParts = parse_url($baseUrl);
    if (
        !is_array($baseUrlParts) ||
        !in_array(strtolower((string) ($baseUrlParts['scheme'] ?? '')), ['http', 'https'], true) ||
        empty($baseUrlParts['host']) ||
        isset($baseUrlParts['user']) ||
        isset($baseUrlParts['pass']) ||
        isset($baseUrlParts['query']) ||
        isset($baseUrlParts['fragment'])
    ) {
        throw new RuntimeException('UTC_STATUS_BASE_URL must be an absolute HTTP(S) URL.');
    }

    if ($existing) {
        if ((int) $existing['verified'] === 1) {
            jsonOut(200, [
                'success' => true,
                'verified' => true,
                'message' => 'Email này đã được đăng ký và xác nhận nhận thông báo thành công trước đó!',
                'type' => $type
            ]);
        } else {
            // Chưa xác minh -> tái tạo token mới
            $token = bin2hex(random_bytes(32));
            $stmtUpdate = $pdo->prepare('UPDATE subscriptions SET token = :token, type = :type WHERE id = :id');
            $stmtUpdate->execute([':token' => $token, ':type' => $type, ':id' => $existing['id']]);
            $verifyUrl = "{$baseUrl}/verify.php?token={$token}";
            $mailRes = $type === 'email'
                ? sendSubscriptionVerifyEmail($endpoint, $verifyUrl)
                : ['ok' => false, 'transport' => 'slack', 'error' => null];

            $emailDispatched = $type === 'email' && !empty($mailRes['ok']) && in_array($mailRes['transport'], ['resend', 'http_relay', 'smtp'], true);
            $payload = [
                'success' => true,
                'verified' => false,
                'requires_email_confirmation' => ($type === 'email'),
                'email_sent' => $emailDispatched,
                'transport' => (string) ($mailRes['transport'] ?? 'none'),
                'message' => $type === 'email'
                    ? ($emailDispatched
                        ? "Đã gửi email xác nhận đăng ký tới {$endpoint}. Vui lòng mở hộp thư Gmail và nhấn nút \"Xác nhận đăng ký\" trong email để hoàn tất."
                        : "Đã tạo yêu cầu đăng ký cho {$endpoint}. Vui lòng kiểm tra email xác nhận và nhấn nút \"Xác nhận đăng ký\" để hoàn tất.")
                    : 'Đăng ký kênh Slack thành công! Vui lòng truy cập liên kết kích hoạt bên dưới để hoàn tất.',
                'type' => $type
            ];
            if ($type === 'slack') {
                $payload['verification_url'] = $verifyUrl;
            }
            jsonOut(200, $payload);
        }
    } else {
        // Đăng ký mới -> verified = 0 (chưa kích hoạt)
        $token = bin2hex(random_bytes(32));
        $stmtInsert = $pdo->prepare(
            'INSERT INTO subscriptions (type, endpoint, token, verified, created_at)
             VALUES (:type, :endpoint, :token, 0, NOW())'
        );
        $stmtInsert->execute([
            ':type' => $type,
            ':endpoint' => $endpoint,
            ':token' => $token,
        ]);

        $verifyUrl = "{$baseUrl}/verify.php?token={$token}";
        $mailRes = $type === 'email'
            ? sendSubscriptionVerifyEmail($endpoint, $verifyUrl)
            : ['ok' => false, 'transport' => 'slack', 'error' => null];

        // Ghi nhật ký hệ thống
        $subId = (int) $pdo->lastInsertId();
        $actorUsername = trim((string) ($_SESSION['admin_username'] ?? $_SESSION['admin_name'] ?? 'Student'));
        $stmtLog = $pdo->prepare(
            'INSERT INTO activity_logs (user_id, username, action, target_type, target_id, details, ip_address, created_at)
             VALUES (:uid, :uname, "subscribe", "subscription", :sid, :details, :ip, NOW())'
        );
        $ip = function_exists('getClientIpAddress') ? getClientIpAddress() : ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
        $stmtLog->execute([
            ':uid' => isset($_SESSION['admin_id']) ? (int) $_SESSION['admin_id'] : null,
            ':uname' => $actorUsername !== '' ? $actorUsername : 'Student',
            ':sid' => $subId,
            ':details' => "Đăng ký tự động nhận thông báo ({$type}): {$endpoint} (Chờ xác minh)",
            ':ip' => $ip
        ]);

        $emailDispatched = $type === 'email' && !empty($mailRes['ok']) && in_array($mailRes['transport'], ['resend', 'http_relay', 'smtp'], true);
        $payload = [
            'success' => true,
            'verified' => false,
            'requires_email_confirmation' => ($type === 'email'),
            'email_sent' => $emailDispatched,
            'transport' => (string) ($mailRes['transport'] ?? 'none'),
            'message' => $type === 'email'
                ? ($emailDispatched
                    ? "Đã gửi email xác nhận đăng ký tới {$endpoint}. Vui lòng mở hộp thư Gmail và nhấn nút \"Xác nhận đăng ký\" trong email để hoàn tất."
                    : "Đã tạo yêu cầu đăng ký cho {$endpoint}. Vui lòng kiểm tra email xác nhận và nhấn nút \"Xác nhận đăng ký\" để hoàn tất.")
                : 'Đăng ký kênh Slack thành công! Vui lòng bấm vào liên kết kích hoạt bên dưới để hoàn tất.',
            'type' => $type
        ];
        if ($type === 'slack') {
            $payload['verification_url'] = $verifyUrl;
        }
        jsonOut(200, $payload);
    }

} catch (Throwable $e) {
    error_log('[API/subscribe] ' . $e->getMessage());
    jsonOut(500, ['error' => 'Lỗi máy chủ nội bộ. Vui lòng thử lại sau.']);
}
