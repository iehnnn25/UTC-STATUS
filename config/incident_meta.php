<?php
/**
 * UTH STATUS – Metadata Bổ Sung Cho Sự Cố Công Bố (ETA dự kiến & Hướng dẫn xử lý tạm)
 * File: config/incident_meta.php
 */

declare(strict_types=1);

/**
 * Đảm bảo bảng `incidents` có 2 cột `expected_resolved_at` và `workaround_note`
 * mà không gây implicit commit khi đang trong transaction.
 */
function ensureIncidentEtaWorkaroundColumns(PDO $pdo): bool
{
    static $ensured = false;
    if ($ensured) {
        return true;
    }

    try {
        $stmt = $pdo->query(
            "SELECT column_name FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = 'incidents'
               AND column_name IN ('expected_resolved_at', 'workaround_note')"
        );
        $existing = $stmt ? array_map('strtolower', $stmt->fetchAll(PDO::FETCH_COLUMN)) : [];
        $hasEta = in_array('expected_resolved_at', $existing, true);
        $hasWorkaround = in_array('workaround_note', $existing, true);

        if ($hasEta && $hasWorkaround) {
            $ensured = true;
            return true;
        }

        if ($pdo->inTransaction()) {
            return false;
        }

        if (!$hasEta) {
            $pdo->exec(
                "ALTER TABLE `incidents`
                 ADD COLUMN `expected_resolved_at` DATETIME DEFAULT NULL COMMENT 'Thời gian dự kiến khắc phục (ETA)' AFTER `resolved_at`"
            );
        }
        if (!$hasWorkaround) {
            $pdo->exec(
                "ALTER TABLE `incidents`
                 ADD COLUMN `workaround_note` VARCHAR(500) DEFAULT NULL COMMENT 'Hướng dẫn xử lý tạm cho sinh viên trong lúc chờ' AFTER `expected_resolved_at`"
            );
        }
        $ensured = true;
        return true;
    } catch (Throwable $e) {
        error_log('[Incident Meta Schema Error] ' . $e->getMessage());
        return false;
    }
}

/**
 * Chuẩn hóa chuỗi ngày giờ từ input datetime-local về 'Y-m-d H:i:s' (hoặc null).
 */
function parseOptionalEtaDatetime(?string $raw): ?string
{
    $s = trim((string) $raw);
    if ($s === '') {
        return null;
    }
    $s = str_replace('T', ' ', $s);
    $ts = strtotime($s);
    if ($ts === false || $ts <= 0) {
        return null;
    }
    return date('Y-m-d H:i:s', $ts);
}

/**
 * Làm sạch chuỗi hướng dẫn xử lý tạm (tối đa 500 ký tự).
 */
function sanitizeWorkaroundNote(?string $raw): ?string
{
    $s = trim((string) $raw);
    if ($s === '') {
        return null;
    }
    return mb_substr($s, 0, 500, 'UTF-8');
}
