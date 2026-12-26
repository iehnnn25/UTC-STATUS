<?php
/**
 * Notification Dispatcher Helper for UTH STATUS
 * Dispatches real Email and Slack Webhook alerts to verified subscribers.
 */

declare(strict_types=1);

require_once __DIR__ . '/smtp_mailer.php';

/**
 * Resolve the base site URL for links included in alerts.
 */
function resolveNotificationSiteUrl(?string $siteUrl = null): string
{
    return detectAppBaseUrl($siteUrl);
}

/**
 * Validate Slack Incoming Webhook URL strictly to prevent SSRF.
 */
function isValidSlackWebhookUrl(string $url): bool
{
    $url = trim($url);
    if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
        return false;
    }

    $parts = parse_url($url);
    if (!is_array($parts)) {
        return false;
    }

    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $host = strtolower((string) ($parts['host'] ?? ''));
    $path = (string) ($parts['path'] ?? '');

    if ($scheme !== 'https') {
        return false;
    }

    if (isset($parts['user']) || isset($parts['pass'])) {
        return false;
    }

    if (!in_array($host, ['hooks.slack.com', 'hooks.slack-gov.com'], true)) {
        return false;
    }

    return str_starts_with($path, '/services/') && strlen($path) > strlen('/services/');
}

/**
 * Append a line to a notification log file inside storage/.
 */
function appendNotificationLog(string $filename, string $line): bool
{
    $logDir = dirname(__DIR__) . '/storage';
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0777, true);
    }

    $logFile = $logDir . '/' . $filename;
    return @file_put_contents($logFile, $line . "\n", FILE_APPEND) !== false;
}

/**
 * Mask secret suffix of a Slack webhook URL before writing to logs.
 */
function maskSlackWebhookUrl(string $url): string
{
    $parts = parse_url(trim($url));
    if (!is_array($parts)) {
        return 'invalid-webhook-url';
    }

    $host = (string) ($parts['host'] ?? 'hooks.slack.com');
    $path = (string) ($parts['path'] ?? '');
    $segments = array_values(array_filter(explode('/', $path), static fn(string $seg): bool => $seg !== ''));
    if (count($segments) >= 2) {
        $lastIdx = count($segments) - 1;
        $tail = $segments[$lastIdx];
        $segments[$lastIdx] = strlen($tail) > 4 ? str_repeat('*', 4) . substr($tail, -4) : '****';
    }

    return 'https://' . $host . '/' . implode('/', $segments);
}

/**
 * Send an HTML status alert email and record delivery details in storage/mail_notifications.log.
 *
 * @param array<string, string> $details Key-value detail rows shown in email summary card
 * @return array{success: bool, channel: string, mail_sent: bool, logged: bool, message: string}
 */
function sendStatusAlertEmail(
    string $recipientEmail,
    string $subject,
    string $badgeText,
    string $badgeColor,
    string $headline,
    array $details,
    string $bodyMessage,
    string $unsubscribeToken,
    ?string $siteUrl = null,
    bool $dryRun = false
): array {
    $recipientEmail = trim($recipientEmail);
    if (!filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
        return [
            'success' => false,
            'channel' => 'email',
            'mail_sent' => false,
            'logged' => false,
            'message' => 'Địa chỉ email người nhận không hợp lệ.',
        ];
    }

    $baseUrl = resolveNotificationSiteUrl($siteUrl);
    $statusPageUrl = htmlspecialchars("{$baseUrl}/index.php", ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $unsubscribeUrlRaw = "{$baseUrl}/unsubscribe.php?token=" . urlencode($unsubscribeToken);
    $unsubscribeUrl = htmlspecialchars($unsubscribeUrlRaw, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    $safeEmail = htmlspecialchars($recipientEmail, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeBadgeText = htmlspecialchars($badgeText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeBadgeColor = preg_match('/^#[0-9a-fA-F]{6}$/', $badgeColor) ? $badgeColor : '#0f766e';
    $safeHeadline = htmlspecialchars($headline, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeBody = nl2br(htmlspecialchars($bodyMessage !== '' ? $bodyMessage : 'Vui lòng theo dõi thêm chi tiết trên trang trạng thái dịch vụ UTH STATUS.', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));

    $detailRowsHtml = '';
    foreach ($details as $label => $value) {
        if ((string) $value === '') {
            continue;
        }
        $safeLabel = htmlspecialchars((string) $label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeValue = htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $detailRowsHtml .= "<tr><td style=\"padding:6px 10px 6px 0;color:#64748b;font-size:13px;white-space:nowrap;vertical-align:top;\"><strong>{$safeLabel}:</strong></td><td style=\"padding:6px 0;color:#0f172a;font-size:13px;\">{$safeValue}</td></tr>";
    }

    $htmlBody = <<<HTML
<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>{$safeHeadline}</title>
</head>
<body style="margin:0; padding:0; background-color:#f1f5f9; font-family:'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; color:#1e293b; line-height:1.6;">
  <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background-color:#f1f5f9; padding:28px 10px;">
    <tr>
      <td align="center">
        <table role="presentation" width="100%" style="max-width:620px; background-color:#ffffff; border-radius:16px; overflow:hidden; border:1px solid #e2e8f0;" cellspacing="0" cellpadding="0">
          <tr>
            <td style="background: linear-gradient(135deg, #007a78 0%, #004d40 100%); padding:26px 28px; text-align:center; color:#ffffff;">
              <h1 style="margin:0; font-size:24px; font-weight:800; letter-spacing:0.5px;">UTH <span style="color:#a7f3d0;">STATUS</span></h1>
              <p style="margin:6px 0 0 0; font-size:13px; opacity:0.9;">Hệ Thống Giám Sát &amp; Cảnh Báo Trạng Thái Dịch Vụ CNTT</p>
            </td>
          </tr>
          <tr>
            <td style="padding:28px;">
              <div style="display:inline-block; background-color:{$safeBadgeColor}; color:#ffffff; font-size:12px; font-weight:700; padding:4px 12px; border-radius:999px; margin-bottom:14px;">
                {$safeBadgeText}
              </div>
              <h2 style="margin:0 0 12px 0; font-size:19px; color:#0f172a; font-weight:700;">{$safeHeadline}</h2>
              <p style="margin:0 0 16px 0; font-size:14px; color:#334155;">{$safeBody}</p>
              <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background-color:#f8fafc; border-radius:10px; border-left:4px solid {$safeBadgeColor}; padding:12px 16px; margin:16px 0;">
                {$detailRowsHtml}
              </table>
              <table role="presentation" cellspacing="0" cellpadding="0" style="margin:22px 0 12px 0;">
                <tr>
                  <td align="center" style="border-radius:10px; background-color:#007a78;">
                    <a href="{$statusPageUrl}" target="_blank" style="font-size:14px; font-weight:700; color:#ffffff; text-decoration:none; padding:11px 24px; display:inline-block; border-radius:10px;">
                      Xem Trang Trạng Thái UTH &rarr;
                    </a>
                  </td>
                </tr>
              </table>
              <p style="margin:12px 0 0 0; font-size:12px; color:#64748b;">
                Người nhận: <strong>{$safeEmail}</strong>
              </p>
            </td>
          </tr>
          <tr>
            <td style="background-color:#f8fafc; padding:16px 28px; text-align:center; border-top:1px solid #e2e8f0; font-size:12px; color:#64748b;">
              Trường Đại học Giao thông Vận tải TP. Hồ Chí Minh &ndash; UTH STATUS<br />
              <a href="{$unsubscribeUrl}" target="_blank" style="color:#dc2626; text-decoration:underline;">Hủy nhận cảnh báo</a>
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
HTML;

    $sendRes = sendAppEmail($recipientEmail, 'Người đăng ký UTH STATUS', $subject, $htmlBody, '', [
        'dry_run' => $dryRun,
    ]);
    $mailSent  = !$dryRun && !empty($sendRes['ok']) && in_array($sendRes['transport'], ['resend', 'http_relay', 'smtp'], true);
    $statusTag = $dryRun ? 'DRY_RUN' : ($mailSent ? strtoupper((string) $sendRes['transport']) : 'LOGGED_LOCAL_SIMULATION');

    $logged = appendNotificationLog(
        'mail_notifications.log',
        sprintf(
            '[%s] [STATUS_ALERT_EMAIL] [%s] To: %s | Subject: %s | Headline: %s',
            date('Y-m-d H:i:s'),
            $statusTag,
            $recipientEmail,
            $subject,
            $headline
        )
    );

    return [
        'success'   => !empty($sendRes['ok']),
        'channel'   => 'email',
        'mail_sent' => $mailSent,
        'logged'    => $logged,
        'message'   => !empty($sendRes['ok'])
            ? "Đã xử lý gửi email cảnh báo tới {$recipientEmail}."
            : ('Lỗi gửi email cảnh báo: ' . ($sendRes['error'] ?? 'Không rõ nguyên nhân.')),
    ];
}

/**
 * Send a Slack Webhook alert message with short timeout and log output.
 *
 * @param array<string, string> $fields
 * @return array{success: bool, channel: string, http_code: int, logged: bool, message: string}
 */
function sendSlackWebhookAlert(
    string $webhookUrl,
    string $title,
    string $message,
    array $fields = [],
    string $level = 'info',
    bool $dryRun = false
): array {
    $webhookUrl = trim($webhookUrl);
    if (!isValidSlackWebhookUrl($webhookUrl)) {
        return [
            'success' => false,
            'channel' => 'slack',
            'http_code' => 0,
            'logged' => false,
            'message' => 'Slack Webhook URL không hợp lệ hoặc không được phép.',
        ];
    }

    $colorMap = [
        'critical' => '#dc2626',
        'error'    => '#dc2626',
        'major'    => '#ea580c',
        'warning'  => '#f59e0b',
        'success'  => '#16a34a',
        'resolved' => '#16a34a',
        'info'     => '#0f766e',
    ];
    $attachmentColor = $colorMap[strtolower($level)] ?? '#0f766e';

    $slackFields = [];
    foreach ($fields as $label => $value) {
        if ((string) $value === '') {
            continue;
        }
        $slackFields[] = [
            'title' => (string) $label,
            'value' => (string) $value,
            'short' => strlen((string) $value) <= 40,
        ];
    }

    $payloadJson = json_encode([
        'text' => "[UTH STATUS] {$title}",
        'attachments' => [
            [
                'color' => $attachmentColor,
                'title' => $title,
                'text' => $message,
                'fields' => $slackFields,
                'footer' => 'UTH STATUS Notification Dispatcher',
                'ts' => time(),
            ],
        ],
    ], JSON_UNESCAPED_UNICODE);

    $httpCode = 0;
    $curlError = '';
    if (!$dryRun) {
        if (!function_exists('curl_init')) {
            return [
                'success' => false,
                'channel' => 'slack',
                'http_code' => 0,
                'logged' => false,
                'message' => 'PHP cURL extension chưa được bật để gửi Slack Webhook.',
            ];
        }

        $ch = curl_init($webhookUrl);
        if ($ch === false) {
            return [
                'success' => false,
                'channel' => 'slack',
                'http_code' => 0,
                'logged' => false,
                'message' => 'Không thể khởi tạo kết nối cURL tới Slack.',
            ];
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payloadJson ?: '{}',
            CURLOPT_HTTPHEADER => ['Content-Type: application/json; charset=UTF-8'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 4,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'UTH-StatusPage-Notifier/1.0',
        ]);

        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = $response === false ? curl_error($ch) : '';
        curl_close($ch);
    }

    $maskedUrl = maskSlackWebhookUrl($webhookUrl);
    $statusTag = $dryRun
        ? 'DRY_RUN'
        : (($httpCode >= 200 && $httpCode < 300) ? "HTTP_{$httpCode}_OK" : "HTTP_{$httpCode}_FAIL");

    $logged = appendNotificationLog(
        'slack_notifications.log',
        sprintf(
            '[%s] [SLACK_ALERT] [%s] Webhook: %s | Title: %s%s',
            date('Y-m-d H:i:s'),
            $statusTag,
            $maskedUrl,
            $title,
            $curlError !== '' ? " | Error: {$curlError}" : ''
        )
    );

    if ($dryRun) {
        return [
            'success' => true,
            'channel' => 'slack',
            'http_code' => 0,
            'logged' => $logged,
            'message' => 'Đã kiểm tra định dạng Slack Webhook (dry-run).',
        ];
    }

    $ok = $httpCode >= 200 && $httpCode < 300;
    return [
        'success' => $ok,
        'channel' => 'slack',
        'http_code' => $httpCode,
        'logged' => $logged,
        'message' => $ok
            ? "Đã gửi Slack Webhook (HTTP {$httpCode})."
            : "Gửi Slack Webhook thất bại (HTTP {$httpCode}" . ($curlError !== '' ? ": {$curlError}" : '') . ').',
    ];
}

/**
 * Format affected services array or comma-separated string into readable text.
 *
 * @param array<int, string>|string $services
 */
function formatNotificationServicesList(array|string $services): string
{
    if (is_string($services)) {
        $trimmed = trim($services);
        return $trimmed !== '' ? $trimmed : 'Toàn hệ thống / Chưa xác định';
    }

    $clean = array_values(array_filter(array_map(
        static fn($name): string => trim((string) $name),
        $services
    ), static fn(string $name): bool => $name !== ''));

    return $clean !== [] ? implode(', ', $clean) : 'Toàn hệ thống / Chưa xác định';
}

/**
 * Strip student reporter identity metadata from outbound public broadcast messages
 * while preserving location hints and the rest of the incident description.
 */
function sanitizePublicNotificationMessage(string $message): string
{
    $text = str_replace(["\r\n", "\r"], "\n", trim($message));
    if ($text === '') {
        return '';
    }

    // Remove parenthesized reporter segment when paired with other segments (e.g. location)
    $text = (string) preg_replace('/\(\s*Người\s*báo\s*:[^|\n\)]*\|\s*/iu', '(', $text);
    $text = (string) preg_replace('/\s*\|\s*Người\s*báo\s*:[^|\n\)]*/iu', '', $text);
    // Remove standalone parenthesized reporter metadata (e.g. "(Người báo: Nguyễn Văn A)")
    $text = (string) preg_replace('/[ \t]*\(\s*Người\s*báo\s*:[^\n\)]*\)[ \t]*/iu', '', $text);

    // Clean any unparenthesized "Người báo: ..." fragments line-by-line
    $lines = explode("\n", $text);
    $cleanLines = [];
    foreach ($lines as $line) {
        $cleaned = (string) preg_replace('/^\s*Người\s*báo\s*:[^|\n]*\|\s*/iu', '', $line);
        $cleaned = (string) preg_replace('/^\s*Người\s*báo\s*:[^\n]*$/iu', '', $cleaned);
        $cleaned = trim($cleaned);
        if ($cleaned === '' || preg_match('/^\(\s*\)$/', $cleaned) === 1) {
            continue;
        }
        $cleanLines[] = $cleaned;
    }

    return trim(implode("\n", $cleanLines));
}

function formatNotificationSeverityLabel(string $severity): string
{
    return match (strtolower(trim($severity))) {
        'critical' => 'Nghiêm trọng',
        'major'    => 'Lớn',
        'minor'    => 'Nhẹ',
        default    => strtoupper(trim($severity)),
    };
}

function formatNotificationStatusLabel(string $status): string
{
    $normalized = strtolower(trim($status));
    return match ($normalized) {
        'investigating'     => 'Đang điều tra',
        'identified'        => 'Đã xác định',
        'monitoring'        => 'Đang theo dõi',
        'resolved'          => 'Đã giải quyết',
        'scheduled'         => 'Đã lên lịch',
        'in_progress'       => 'Đang bảo trì',
        'completed'         => 'Đã hoàn tất',
        'cancelled'         => 'Đã hủy',
        'operational'       => 'Hoạt động bình thường',
        'degraded'          => 'Hoạt động chậm',
        'partial_outage'    => 'Gián đoạn một phần',
        'major_outage'      => 'Gián đoạn nghiêm trọng',
        'under_maintenance' => 'Đang bảo trì',
        default             => trim($status),
    };
}

function notifierUpperUtf8(string $text): string
{
    return function_exists('mb_strtoupper') ? mb_strtoupper($text, 'UTF-8') : strtoupper($text);
}

/**
 * Build standardized Email and Slack notification payload for supported event types.
 *
 * @param array<string, mixed> $payload
 * @return array{subject: string, title: string, badge_text: string, badge_color: string, level: string, details: array<string, string>, message: string}
 */
function buildNotificationEventContent(string $eventType, array $payload): array
{
    $id = isset($payload['id']) ? (int) $payload['id'] : 0;
    $idTag = $id > 0 ? "#{$id} " : '';
    $rawTitle = trim((string) ($payload['title'] ?? 'Thông báo trạng thái dịch vụ UTH'));
    $servicesText = formatNotificationServicesList($payload['services'] ?? []);
    $message = sanitizePublicNotificationMessage((string) ($payload['message'] ?? ''));

    switch ($eventType) {
        case 'incident_created':
            $severity = strtolower(trim((string) ($payload['severity'] ?? 'major')));
            $severityLabel = formatNotificationSeverityLabel($severity);
            $status = trim((string) ($payload['status'] ?? 'investigating'));
            $statusLabel = formatNotificationStatusLabel($status);
            $isCritical = $severity === 'critical';
            return [
                'subject' => "[UTH STATUS] Sự cố mới {$idTag}- {$rawTitle}",
                'title' => "Sự cố mới {$idTag}: {$rawTitle}",
                'badge_text' => 'SỰ CỐ MỚI (' . notifierUpperUtf8($severityLabel) . ')',
                'badge_color' => $isCritical ? '#dc2626' : ($severity === 'major' ? '#ea580c' : '#d97706'),
                'level' => $isCritical ? 'critical' : 'warning',
                'details' => [
                    'Mã sự cố' => $id > 0 ? "#{$id}" : 'Mới ghi nhận',
                    'Mức độ' => $severityLabel,
                    'Tiến trình' => $statusLabel,
                    'Dịch vụ ảnh hưởng' => $servicesText,
                    'Thời điểm' => date('d/m/Y H:i'),
                ],
                'message' => $message !== '' ? $message : 'Đội ngũ kỹ thuật CNTT đang kiểm tra và khắc phục sự cố.',
            ];

        case 'incident_updated':
            $severity = strtolower(trim((string) ($payload['severity'] ?? 'major')));
            $severityLabel = formatNotificationSeverityLabel($severity);
            $status = trim((string) ($payload['status'] ?? 'monitoring'));
            $statusLabel = formatNotificationStatusLabel($status);
            return [
                'subject' => "[UTH STATUS] Cập nhật sự cố {$idTag}- {$rawTitle}",
                'title' => "Cập nhật sự cố {$idTag}: {$rawTitle}",
                'badge_text' => 'CẬP NHẬT SỰ CỐ (' . notifierUpperUtf8($statusLabel) . ')',
                'badge_color' => '#d97706',
                'level' => 'warning',
                'details' => [
                    'Mã sự cố' => $id > 0 ? "#{$id}" : 'Đang xử lý',
                    'Mức độ' => $severityLabel,
                    'Tiến trình mới' => $statusLabel,
                    'Dịch vụ ảnh hưởng' => $servicesText,
                    'Thời điểm' => date('d/m/Y H:i'),
                ],
                'message' => $message !== '' ? $message : 'Đã có bản tin cập nhật tiến độ xử lý sự cố mới.',
            ];

        case 'incident_resolved':
            return [
                'subject' => "[UTH STATUS] Đã khắc phục sự cố {$idTag}- {$rawTitle}",
                'title' => "Đã khắc phục sự cố {$idTag}: {$rawTitle}",
                'badge_text' => 'ĐÃ KHẮC PHỤC',
                'badge_color' => '#16a34a',
                'level' => 'resolved',
                'details' => [
                    'Mã sự cố' => $id > 0 ? "#{$id}" : 'Đã đóng',
                    'Trạng thái' => 'Đã giải quyết',
                    'Dịch vụ liên quan' => $servicesText,
                    'Thời điểm hoàn tất' => date('d/m/Y H:i'),
                ],
                'message' => $message !== '' ? $message : 'Sự cố đã được khắc phục. Các dịch vụ đã được đồng bộ trạng thái hoạt động trở lại.',
            ];

        case 'maintenance_created':
            $scheduledAt = trim((string) ($payload['scheduled_at'] ?? ''));
            $expectedEnd = trim((string) ($payload['expected_end'] ?? ''));
            $statusLabel = formatNotificationStatusLabel((string) ($payload['status'] ?? 'scheduled'));
            return [
                'subject' => "[UTH STATUS] Lịch bảo trì mới {$idTag}- {$rawTitle}",
                'title' => "Kế hoạch bảo trì {$idTag}: {$rawTitle}",
                'badge_text' => 'LỊCH BẢO TRÌ HỆ THỐNG',
                'badge_color' => '#0284c7',
                'level' => 'info',
                'details' => [
                    'Mã bảo trì' => $id > 0 ? "#{$id}" : 'Mới lên lịch',
                    'Trạng thái' => $statusLabel,
                    'Bắt đầu' => $scheduledAt !== '' ? $scheduledAt : date('d/m/Y H:i'),
                    'Dự kiến hoàn tất' => $expectedEnd !== '' ? $expectedEnd : 'Chưa xác định',
                    'Dịch vụ ảnh hưởng' => $servicesText,
                ],
                'message' => $message !== '' ? $message : 'Trung tâm CNTT thông báo kế hoạch bảo trì hệ thống để chủ động sắp xếp công việc.',
            ];

        case 'maintenance_updated':
            $status = trim((string) ($payload['status'] ?? 'in_progress'));
            $statusLabel = formatNotificationStatusLabel($status);
            $isDone = $status === 'completed';
            return [
                'subject' => "[UTH STATUS] Cập nhật bảo trì {$idTag}({$statusLabel}) - {$rawTitle}",
                'title' => "Cập nhật bảo trì {$idTag}: {$rawTitle}",
                'badge_text' => 'BẢO TRÌ: ' . notifierUpperUtf8($statusLabel),
                'badge_color' => $isDone ? '#16a34a' : '#0284c7',
                'level' => $isDone ? 'resolved' : 'info',
                'details' => [
                    'Mã bảo trì' => $id > 0 ? "#{$id}" : 'Đang cập nhật',
                    'Trạng thái mới' => $statusLabel,
                    'Dịch vụ ảnh hưởng' => $servicesText,
                    'Thời điểm' => date('d/m/Y H:i'),
                ],
                'message' => $message !== '' ? $message : "Trạng thái kế hoạch bảo trì đã chuyển sang [{$statusLabel}].",
            ];

        case 'health_check_alert':
            $observedStatus = trim((string) ($payload['status'] ?? 'major_outage'));
            $statusLabel = formatNotificationStatusLabel($observedStatus);
            return [
                'subject' => "[UTH STATUS] Cảnh báo Health Check: {$rawTitle}",
                'title' => "Cảnh báo Health Check: {$rawTitle}",
                'badge_text' => 'CẢNH BÁO GIÁM SÁT TỰ ĐỘNG',
                'badge_color' => $observedStatus === 'operational' ? '#16a34a' : '#dc2626',
                'level' => $observedStatus === 'operational' ? 'resolved' : 'critical',
                'details' => [
                    'Dịch vụ' => $servicesText,
                    'Trạng thái phát hiện' => $statusLabel,
                    'HTTP / Độ trễ' => trim((string) ($payload['probe_info'] ?? 'Kiểm tra định kỳ')),
                    'Thời điểm' => date('d/m/Y H:i'),
                ],
                'message' => $message !== '' ? $message : 'Hệ thống Health Check định kỳ phát hiện thay đổi trạng thái dịch vụ.',
            ];

        case 'test_notification':
        default:
            $actor = trim((string) ($payload['triggered_by'] ?? 'Quản trị viên'));
            return [
                'subject' => '[UTH STATUS] Kiểm tra kênh nhận cảnh báo sự cố & bảo trì',
                'title' => 'Thông báo kiểm tra kết nối từ UTH STATUS',
                'badge_text' => 'KIỂM TRA KÊNH CẢNH BÁO',
                'badge_color' => '#0f766e',
                'level' => 'info',
                'details' => [
                    'Loại thông báo' => 'Gửi thử từ Bảng Quản trị',
                    'Người thực hiện' => $actor,
                    'Thời điểm gửi' => date('d/m/Y H:i:s'),
                ],
                'message' => $message !== '' ? $message : 'Đây là thông báo kiểm tra xác nhận kênh Email / Slack Webhook của bạn đang hoạt động bình thường.',
            ];
    }
}

/**
 * Dispatch an event alert to all verified subscribers (Email & Slack).
 *
 * @param array<string, mixed> $payload
 * @param array{subscription_id?: int, dry_run?: bool, site_url?: string} $options
 * @return array{event_type: string, total: int, email_sent: int, slack_sent: int, failed: int, errors: array<int, string>}
 */
function notifyVerifiedSubscribers(PDO $pdo, string $eventType, array $payload, array $options = []): array
{
    $dryRun = !empty($options['dry_run']);
    $siteUrl = isset($options['site_url']) ? (string) $options['site_url'] : null;
    $targetSubscriptionId = isset($options['subscription_id']) ? (int) $options['subscription_id'] : 0;

    if ($targetSubscriptionId > 0) {
        $stmt = $pdo->prepare(
            'SELECT id, type, endpoint, token
             FROM subscriptions
             WHERE verified = 1 AND id = :id
             ORDER BY id ASC'
        );
        $stmt->execute([':id' => $targetSubscriptionId]);
    } else {
        $stmt = $pdo->query(
            'SELECT id, type, endpoint, token
             FROM subscriptions
             WHERE verified = 1
             ORDER BY id ASC'
        );
    }

    $subscribers = $stmt ? $stmt->fetchAll() : [];
    $content = buildNotificationEventContent($eventType, $payload);

    $stats = [
        'event_type' => $eventType,
        'total' => count($subscribers),
        'email_sent' => 0,
        'slack_sent' => 0,
        'failed' => 0,
        'errors' => [],
    ];

    foreach ($subscribers as $sub) {
        $subId = (int) ($sub['id'] ?? 0);
        $type = strtolower(trim((string) ($sub['type'] ?? 'email')));
        $endpoint = trim((string) ($sub['endpoint'] ?? ''));
        $token = (string) ($sub['token'] ?? '');

        try {
            if ($type === 'slack') {
                $res = sendSlackWebhookAlert(
                    $endpoint,
                    $content['title'],
                    $content['message'],
                    $content['details'],
                    $content['level'],
                    $dryRun
                );
                if ($res['success']) {
                    $stats['slack_sent']++;
                } else {
                    $stats['failed']++;
                    $stats['errors'][] = "Slack #{$subId}: {$res['message']}";
                }
            } else {
                $res = sendStatusAlertEmail(
                    $endpoint,
                    $content['subject'],
                    $content['badge_text'],
                    $content['badge_color'],
                    $content['title'],
                    $content['details'],
                    $content['message'],
                    $token,
                    $siteUrl,
                    $dryRun
                );
                if ($res['success']) {
                    $stats['email_sent']++;
                } else {
                    $stats['failed']++;
                    $stats['errors'][] = "Email #{$subId}: {$res['message']}";
                }
            }
        } catch (Throwable $e) {
            $stats['failed']++;
            $stats['errors'][] = "Subscriber #{$subId}: {$e->getMessage()}";
            error_log('[Notifier Error] ' . $e->getMessage());
        }
    }

    return $stats;
}

/**
 * Format delivery statistics into a concise Vietnamese summary for flash/audit logs.
 *
 * @param array{total?: int, email_sent?: int, slack_sent?: int, failed?: int} $stats
 */
function formatNotificationSummary(array $stats): string
{
    $total = (int) ($stats['total'] ?? 0);
    if ($total === 0) {
        return '';
    }

    $emailSent = (int) ($stats['email_sent'] ?? 0);
    $slackSent = (int) ($stats['slack_sent'] ?? 0);
    $failed = (int) ($stats['failed'] ?? 0);

    $parts = [];
    if ($emailSent > 0) {
        $parts[] = "{$emailSent} Email";
    }
    if ($slackSent > 0) {
        $parts[] = "{$slackSent} Slack";
    }

    $delivered = $parts !== [] ? implode(', ', $parts) : '0 kênh';
    if ($failed > 0) {
        return "Đã gửi cảnh báo ({$delivered}; lỗi {$failed}/{$total} kênh).";
    }

    return "Đã gửi cảnh báo tới {$total} kênh ({$delivered}).";
}
