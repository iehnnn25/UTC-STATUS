<?php
/**
 * UTH STATUS – Quản Lý Thời Hạn 6 Năm Tài Khoản Sinh Viên
 * File: config/account_expiry.php
 */

declare(strict_types=1);

const STUDENT_ACCOUNT_LIFETIME_YEARS = 6;

/**
 * Đảm bảo bảng `users` có cột `expires_at` mà không gây implicit commit trong transaction kiểm thử.
 */
function ensureUsersExpiryColumn(PDO $pdo): bool
{
    static $ensured = false;
    if ($ensured) {
        return true;
    }

    try {
        $chk = $pdo->query(
            "SELECT 1 FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = 'expires_at' LIMIT 1"
        );
        if ($chk && $chk->fetchColumn() !== false) {
            $ensured = true;
            return true;
        }

        if ($pdo->inTransaction()) {
            return false;
        }

        $pdo->exec(
            "ALTER TABLE `users`
             ADD COLUMN `expires_at` DATETIME DEFAULT NULL COMMENT 'Hạn sử dụng tài khoản SV (6 năm)' AFTER `status`,
             ADD KEY `idx_users_expires_at` (`expires_at`)"
        );
        $pdo->exec(
            "UPDATE `users`
             SET `expires_at` = DATE_ADD(`created_at`, INTERVAL " . STUDENT_ACCOUNT_LIFETIME_YEARS . " YEAR)
             WHERE `role` = 'student' AND `expires_at` IS NULL"
        );
        $ensured = true;
        return true;
    } catch (Throwable $e) {
        error_log('[Users Expiry Schema Error] ' . $e->getMessage());
        return false;
    }
}

/**
 * Tự động xóa các tài khoản Sinh viên đã quá hạn sử dụng (>= 6 năm).
 *
 * @return array{deleted_count:int, usernames:string[]}
 */
function purgeExpiredStudentAccounts(PDO $pdo): array
{
    $hasCol = ensureUsersExpiryColumn($pdo);
    if (!$hasCol) {
        return ['deleted_count' => 0, 'usernames' => []];
    }

    try {
        // Bổ sung expires_at cho tài khoản sinh viên cũ chưa được gán hạn
        $pdo->exec(
            "UPDATE `users`
             SET `expires_at` = DATE_ADD(`created_at`, INTERVAL " . STUDENT_ACCOUNT_LIFETIME_YEARS . " YEAR)
             WHERE `role` = 'student' AND `expires_at` IS NULL"
        );

        $stmt = $pdo->query(
            "SELECT id, username, email
             FROM users
             WHERE role = 'student'
               AND (
                 (expires_at IS NOT NULL AND expires_at <= NOW())
                 OR created_at <= DATE_SUB(NOW(), INTERVAL " . STUDENT_ACCOUNT_LIFETIME_YEARS . " YEAR)
               )"
        );
        $expired = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        if (empty($expired)) {
            return ['deleted_count' => 0, 'usernames' => []];
        }

        $hasMobileTokensTable = false;
        try {
            $chkTok = $pdo->query(
                "SELECT 1 FROM information_schema.tables
                 WHERE table_schema = DATABASE() AND table_name = 'mobile_api_tokens' LIMIT 1"
            );
            $hasMobileTokensTable = (bool) ($chkTok && $chkTok->fetchColumn() !== false);
        } catch (Throwable $ignore) {
            $hasMobileTokensTable = false;
        }

        $deletedUsernames = [];
        $delTokens = $hasMobileTokensTable
            ? $pdo->prepare('DELETE FROM mobile_api_tokens WHERE user_id = :id')
            : null;
        $delReset = $pdo->prepare('DELETE FROM password_reset_requests WHERE user_id = :id');
        $delOtp   = $pdo->prepare('DELETE FROM auth_otps WHERE user_id = :id OR email = :email');
        $delUser  = $pdo->prepare("DELETE FROM users WHERE id = :id AND role = 'student'");

        foreach ($expired as $row) {
            $uid   = (int) ($row['id'] ?? 0);
            $uname = (string) ($row['username'] ?? '');
            $email = (string) ($row['email'] ?? '');
            if ($uid <= 0) {
                continue;
            }
            if ($delTokens !== null) {
                $delTokens->execute([':id' => $uid]);
            }
            $delReset->execute([':id' => $uid]);
            $delOtp->execute([':id' => $uid, ':email' => $email]);
            $delUser->execute([':id' => $uid]);
            if ($delUser->rowCount() > 0 && $uname !== '') {
                $deletedUsernames[] = $uname;
            }
        }

        if ($deletedUsernames !== []) {
            $logStmt = $pdo->prepare(
                'INSERT INTO activity_logs (user_id, username, action, target_type, target_id, details, ip_address, created_at)
                 VALUES (NULL, "System", "auto_purge_expired_students", "user", NULL, :details, :ip, NOW())'
            );
            $logStmt->execute([
                ':details' => 'Tự động xóa ' . count($deletedUsernames) . ' tài khoản Sinh viên hết hạn (sau 6 năm): ' . implode(', ', $deletedUsernames),
                ':ip'      => function_exists('getClientIpAddress') ? getClientIpAddress() : ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'),
            ]);
        }

        return [
            'deleted_count' => count($deletedUsernames),
            'usernames'     => $deletedUsernames,
        ];
    } catch (Throwable $e) {
        error_log('[Purge Expired Students Error] ' . $e->getMessage());
        return ['deleted_count' => 0, 'usernames' => []];
    }
}

/**
 * Định dạng thông tin hạn sử dụng tài khoản để hiển thị trong bảng Quản trị.
 *
 * @return array{label:string, sublabel:string, badge_class:string}
 */
function formatStudentExpiryInfo(?string $expiresAt, string $role): array
{
    if ($role === 'admin') {
        return [
            'label'       => 'Vĩnh viễn',
            'sublabel'    => 'Tài khoản Quản trị',
            'badge_class' => 'bg-light text-secondary border',
        ];
    }

    if ($role === 'it_staff') {
        return [
            'label'       => 'Vĩnh viễn',
            'sublabel'    => 'Tài khoản Phòng ban IT',
            'badge_class' => 'bg-info-subtle text-info-emphasis border border-info-subtle',
        ];
    }

    $ts = ($expiresAt !== null && trim($expiresAt) !== '') ? strtotime($expiresAt) : false;
    if ($ts === false) {
        return [
            'label'       => '6 năm kể từ ngày tạo',
            'sublabel'    => 'Đang đồng bộ hạn',
            'badge_class' => 'bg-info-subtle text-info-emphasis border border-info-subtle',
        ];
    }

    $now = time();
    $dateStr = date('d/m/Y', $ts);
    if ($ts <= $now) {
        return [
            'label'       => 'Hết hạn (' . $dateStr . ')',
            'sublabel'    => 'Chờ tự động xóa',
            'badge_class' => 'bg-danger-subtle text-danger border border-danger-subtle',
        ];
    }

    $nowDt = new DateTimeImmutable('today');
    $expDt = (new DateTimeImmutable())->setTimestamp($ts)->setTime(0, 0, 0);
    $diff = $nowDt->diff($expDt);
    $daysLeft = max(1, (int) $diff->days);
    $yearsLeft = (int) $diff->y;
    $monthsLeft = (int) $diff->m;
    $remainText = $yearsLeft > 0
        ? "Còn {$yearsLeft} năm" . ($monthsLeft > 0 ? " {$monthsLeft} tháng" : '')
        : ($monthsLeft > 0 ? "Còn {$monthsLeft} tháng" : "Còn {$daysLeft} ngày");

    return [
        'label'       => $dateStr,
        'sublabel'    => $remainText,
        'badge_class' => $daysLeft <= 90
            ? 'bg-warning-subtle text-warning-emphasis border border-warning-subtle'
            : 'bg-success-subtle text-success border border-success-subtle',
    ];
}
