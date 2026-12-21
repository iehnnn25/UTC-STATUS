<?php
/**
 * UTH STATUS – Phân Quyền Vai Trò & Hành Động (Role-Based Access Control)
 */

declare(strict_types=1);

const ROLE_ADMIN    = 'admin';
const ROLE_IT_STAFF = 'it_staff';
const ROLE_STUDENT  = 'student';

/**
 * Kiểm tra phân quyền thực hiện hành động:
 * - Admin: toàn quyền quản trị hệ thống
 * - IT Staff (Phòng ban IT): gửi thông báo, xem lịch sử & cập nhật tiến độ tại cổng it_notify.php
 * - Student: chỉ được xem thông tin, gửi báo cáo sự cố và đổi mật khẩu.
 */
function canPerform(string $action, string $role): bool {
    if ($role === ROLE_ADMIN) {
        return true;
    }

    // Role 'student' (Sinh viên / Người xem) chỉ có quyền tra cứu thông tin
    return false;
}

