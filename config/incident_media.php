<?php
/**
 * UTH STATUS – Quản Lý Ảnh Chụp Màn Hình Đính Kèm Báo Cáo Sự Cố
 * File: config/incident_media.php
 */

declare(strict_types=1);

const INCIDENT_SCREENSHOT_MAX_BYTES = 3145728; // 3 MB / ảnh
const INCIDENT_SCREENSHOT_MAX_COUNT = 5;       // Tối đa 5 ảnh / báo cáo

/**
 * Đảm bảo bảng `incident_reports` có cột `screenshot_data` mà không gây implicit commit trong transaction.
 */
function ensureIncidentReportScreenshotColumn(PDO $pdo): bool
{
    static $ensured = false;
    if ($ensured) {
        return true;
    }

    try {
        $chk = $pdo->query(
            "SELECT 1 FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = 'incident_reports' AND column_name = 'screenshot_data' LIMIT 1"
        );
        if ($chk && $chk->fetchColumn() !== false) {
            $ensured = true;
            return true;
        }

        if ($pdo->inTransaction()) {
            return false;
        }

        $pdo->exec(
            "ALTER TABLE `incident_reports`
             ADD COLUMN `screenshot_data` MEDIUMTEXT DEFAULT NULL COMMENT 'Ảnh chụp màn hình lỗi (Data URI hoặc JSON mảng Data URI)' AFTER `description`"
        );
        $ensured = true;
        return true;
    } catch (Throwable $e) {
        error_log('[Incident Screenshot Schema Error] ' . $e->getMessage());
        return false;
    }
}

/**
 * Kiểm tra và làm sạch ảnh chụp màn hình dạng Data URI base64 (PNG/JPEG/WEBP/GIF).
 */
function sanitizeIncidentScreenshotData(?string $raw): ?string
{
    if ($raw === null) {
        return null;
    }

    $trimmed = trim($raw);
    if ($trimmed === '') {
        return null;
    }

    if (!preg_match('#^data:image/(png|jpeg|jpg|webp|gif);base64,([A-Za-z0-9+/=]+)$#i', $trimmed, $m)) {
        return null;
    }

    $mimeType = strtolower($m[1]) === 'jpg' ? 'jpeg' : strtolower($m[1]);
    $decoded = base64_decode($m[2], true);
    if ($decoded === false || $decoded === '' || strlen($decoded) > INCIDENT_SCREENSHOT_MAX_BYTES) {
        return null;
    }

    return 'data:image/' . $mimeType . ';base64,' . base64_encode($decoded);
}

/**
 * Làm sạch danh sách nhiều ảnh chụp màn hình (tối đa INCIDENT_SCREENSHOT_MAX_COUNT ảnh).
 *
 * @param mixed $rawList Mảng Data URI hoặc chuỗi JSON mảng Data URI
 * @return string[]
 */
function sanitizeIncidentScreenshots(mixed $rawList, ?string $legacySingle = null): array
{
    $candidates = [];

    if (is_array($rawList)) {
        foreach ($rawList as $item) {
            if (is_string($item)) {
                $candidates[] = $item;
            }
        }
    } elseif (is_string($rawList) && trim($rawList) !== '') {
        $trimmed = trim($rawList);
        if (str_starts_with($trimmed, '[')) {
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                foreach ($decoded as $item) {
                    if (is_string($item)) {
                        $candidates[] = $item;
                    }
                }
            }
        } else {
            $candidates[] = $trimmed;
        }
    }

    if (empty($candidates) && $legacySingle !== null && trim($legacySingle) !== '') {
        $candidates = sanitizeIncidentScreenshots($legacySingle, null);
        return array_slice($candidates, 0, INCIDENT_SCREENSHOT_MAX_COUNT);
    }

    $clean = [];
    foreach ($candidates as $cand) {
        $valid = sanitizeIncidentScreenshotData($cand);
        if ($valid !== null) {
            $clean[] = $valid;
            if (count($clean) >= INCIDENT_SCREENSHOT_MAX_COUNT) {
                break;
            }
        }
    }

    return $clean;
}

/**
 * Mã hóa danh sách ảnh để lưu tương thích ngược vào cột `screenshot_data`:
 * - 0 ảnh: null
 * - 1 ảnh: Data URI gốc
 * - >=2 ảnh: JSON array của các Data URI
 *
 * @param string[] $screenshots
 */
function encodeIncidentScreenshotsForStorage(array $screenshots): ?string
{
    $clean = sanitizeIncidentScreenshots($screenshots);
    if (empty($clean)) {
        return null;
    }
    if (count($clean) === 1) {
        return $clean[0];
    }
    $json = json_encode(array_values($clean), JSON_UNESCAPED_SLASHES);
    return is_string($json) ? $json : $clean[0];
}

/**
 * Giải mã cột `screenshot_data` thành mảng Data URI ảnh hợp lệ.
 *
 * @return string[]
 */
function decodeIncidentScreenshotsFromStorage(?string $stored): array
{
    if ($stored === null) {
        return [];
    }
    $trimmed = trim($stored);
    if ($trimmed === '') {
        return [];
    }
    if (str_starts_with($trimmed, '[')) {
        $decoded = json_decode($trimmed, true);
        if (!is_array($decoded)) {
            return [];
        }
        $clean = [];
        foreach ($decoded as $item) {
            if (is_string($item) && preg_match('#^data:image/(png|jpeg|jpg|webp|gif);base64,#i', trim($item))) {
                $clean[] = trim($item);
            }
        }
        return array_slice($clean, 0, INCIDENT_SCREENSHOT_MAX_COUNT);
    }
    if (preg_match('#^data:image/(png|jpeg|jpg|webp|gif);base64,#i', $trimmed)) {
        return [$trimmed];
    }
    return [];
}
