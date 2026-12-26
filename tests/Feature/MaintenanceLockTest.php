<?php
declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

class MaintenanceLockTest extends TestCase {
    protected bool $useTransaction = false;

    public function setUp(): void {
        parent::setUp();
        require_once __DIR__ . '/../../config/maintenance_lock.php';
        ensureSiteSettingsTable($this->pdo);
    }

    private function captureSiteLockRow(): mixed {
        $stmt = $this->pdo->prepare('SELECT setting_value, updated_by FROM site_settings WHERE setting_key = :k LIMIT 1');
        $stmt->execute([':k' => SITE_MAINTENANCE_LOCK_KEY]);
        return $stmt->fetch();
    }

    private function restoreSiteLockRow(mixed $prevRow): void {
        if (is_array($prevRow)) {
            $restore = $this->pdo->prepare(
                'INSERT INTO site_settings (setting_key, setting_value, updated_by, updated_at)
                 VALUES (:k, :v, :ub, NOW())
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by), updated_at = NOW()'
            );
            $restore->execute([
                ':k'  => SITE_MAINTENANCE_LOCK_KEY,
                ':v'  => $prevRow['setting_value'],
                ':ub' => $prevRow['updated_by'],
            ]);
            return;
        }
        $this->pdo->prepare('DELETE FROM site_settings WHERE setting_key = :k')->execute([':k' => SITE_MAINTENANCE_LOCK_KEY]);
    }

    public function testMaintenanceLockBlocksVisitorsAndStudentsWhileAllowingAdminAndHealthcheck(): void {
        $prevRow = $this->captureSiteLockRow();

        try {
            // Đảm bảo mặc định đang mở
            saveMaintenanceLockSettings($this->pdo, [
                'manual_lock'              => false,
                'auto_lock_on_in_progress' => false,
                'maintenance_id'           => null,
                'custom_message'           => '',
            ], 1);

            $unlockedIndex = $this->callEndpoint('index.php');
            $this->assertFalse(
                str_contains($unlockedIndex['stdout'], 'ĐANG BẢO TRÌ HỆ THỐNG'),
                'Khi chưa bật khóa bảo trì, index.php không được hiển thị trang bảo trì.'
            );

            // Bật khóa thủ công ngay lập tức
            saveMaintenanceLockSettings($this->pdo, [
                'manual_lock'              => true,
                'auto_lock_on_in_progress' => false,
                'maintenance_id'           => 1,
                'custom_message'           => 'Đang nâng cấp máy chủ CSDL lúc 22:30.',
            ], 1);

            // 1. Khách vãng lai vào index.php -> trang bảo trì (và không lộ link Đăng nhập Quản trị viên)
            $guestIndex = $this->callEndpoint('index.php');
            $this->assertStringContainsString('Trang web UTH STATUS hiện đang tạm khóa để bảo trì', $guestIndex['stdout']);
            $this->assertStringContainsString('Đang nâng cấp máy chủ CSDL lúc 22:30.', $guestIndex['stdout']);
            $this->assertFalse(str_contains($guestIndex['stdout'], 'Đăng nhập Quản trị viên'));

            // 2. Sinh viên đã có session vào index.php -> trang bảo trì
            $studentSession = ['admin_id' => 3, 'admin_name' => 'Sinh Viên Test', 'admin_role' => 'student'];
            $studentIndex = $this->callEndpoint('index.php', [], [], $studentSession);
            $this->assertStringContainsString('ĐANG BẢO TRÌ HỆ THỐNG', $studentIndex['stdout']);
            $this->assertFalse(str_contains($studentIndex['stdout'], 'Đăng nhập Quản trị viên'));

            // 3. Truy cập admin/login.php không có ?admin_access=1 -> trang bảo trì
            $loginPage = $this->callEndpoint('admin/login.php');
            $this->assertStringContainsString('ĐANG BẢO TRÌ HỆ THỐNG', $loginPage['stdout']);
            $this->assertFalse(str_contains($loginPage['stdout'], 'Đăng nhập Quản trị viên'));

            // 4. Các API JSON và trang verify/unsubscribe bị chặn khi khóa bảo trì
            $studentApi = $this->callEndpoint('api/status.php', [], [], $studentSession);
            $apiJson = json_decode($studentApi['stdout'], true);
            $this->assertTrue(is_array($apiJson));
            $this->assertSame('maintenance', $apiJson['status'] ?? null);
            $this->assertSame(503, $apiJson['code'] ?? null);

            foreach (['api/ai_chat.php', 'api/incident_queue.php'] as $lockedApi) {
                $lockedRes = $this->callEndpoint($lockedApi, [], [], $studentSession);
                $lockedJson = json_decode($lockedRes['stdout'], true);
                $this->assertTrue(is_array($lockedJson), "API {$lockedApi} phải trả JSON khi khóa bảo trì.");
                $this->assertSame('maintenance', $lockedJson['status'] ?? null);
                $this->assertSame(503, $lockedJson['code'] ?? null);
            }

            foreach (['verify.php', 'unsubscribe.php'] as $lockedPage) {
                $pageRes = $this->callEndpoint($lockedPage, ['token' => 'test'], [], $studentSession);
                $this->assertStringContainsString('ĐANG BẢO TRÌ HỆ THỐNG', $pageRes['stdout']);
            }

            // 5. Thử đăng nhập sinh viên tại ?admin_access=1 -> bị từ chối do đang bảo trì
            $csrf = bin2hex(random_bytes(32));
            $this->callEndpoint(
                'admin/login.php',
                ['admin_access' => '1'],
                [
                    'csrf_token'   => $csrf,
                    'action'       => 'login',
                    'admin_access' => '1',
                    'account'      => 'sinhvien',
                    'password'     => 'SinhVien@123',
                ],
                ['csrf_token' => $csrf],
                'POST'
            );
            $blockedAudit = $this->pdo->prepare(
                "SELECT COUNT(*) FROM activity_logs WHERE username = 'sinhvien' AND action = 'login_blocked_maintenance'"
            );
            $blockedAudit->execute();
            $this->assertGreaterThanOrEqual(1, (int) $blockedAudit->fetchColumn());

            // 6. Admin truy cập admin/login.php?admin_access=1, admin/index.php, index.php và health.php vẫn bình thường
            $adminLoginPage = $this->callEndpoint('admin/login.php', ['admin_access' => '1']);
            $this->assertStringContainsString('Chỉ Quản trị viên được phép đăng nhập', $adminLoginPage['stdout']);

            $adminSession = ['admin_id' => 1, 'admin_name' => 'Admin User', 'admin_role' => 'admin'];
            $adminDash = $this->callEndpoint('admin/index.php', [], [], $adminSession);
            $this->assertStringContainsString('Bảo Trì &amp; Khóa Chính Trang Web UTH STATUS', $adminDash['stdout']);
            $this->assertStringContainsString('Lịch Thông Báo Bảo Trì Các Dịch Vụ CNTT Khác', $adminDash['stdout']);
            $this->assertFalse(str_contains($adminDash['stdout'], 'Tự khóa khi có lịch Đang bảo trì'), 'Đã bỏ checkbox tự khóa theo lịch dịch vụ khác.');
            $this->assertFalse(str_contains($adminDash['stdout'], 'lock_site_immediately'), 'Đã bỏ checkbox khóa web khỏi modal thêm thông báo bảo trì dịch vụ.');

            $adminHome = $this->callEndpoint('index.php', [], [], $adminSession);
            $this->assertStringContainsString('Chế độ khóa bảo trì đang bật', $adminHome['stdout']);

            $healthRes = $this->callEndpoint('health.php');
            $healthJson = json_decode($healthRes['stdout'], true);
            $this->assertSame('ok', $healthJson['status'] ?? null);
        } finally {
            $this->pdo->prepare("DELETE FROM activity_logs WHERE username = 'sinhvien' AND action = 'login_blocked_maintenance'")->execute();
            $this->restoreSiteLockRow($prevRow);
        }
    }

    public function testPortalScheduleLocksAndAutoUnlocksIndependentlyOfServiceMaintenances(): void {
        $prevRow = $this->captureSiteLockRow();

        $this->pdo->prepare(
            "INSERT INTO maintenances (title, description, status, scheduled_at, expected_end, created_by, created_at, updated_at)
             VALUES ('Service Maint Independence Test', 'Bảo trì dịch vụ LMS không được khóa trang Status', 'in_progress', NOW(), DATE_ADD(NOW(), INTERVAL 2 HOUR), 1, NOW(), NOW())"
        )->execute();
        $maintId = (int) $this->pdo->lastInsertId();

        try {
            // 1. Có lịch dịch vụ đang in_progress, nhưng cổng UTH STATUS KHÔNG khóa
            saveMaintenanceLockSettings($this->pdo, [
                'manual_lock'              => false,
                'auto_lock_on_in_progress' => true,
                'maintenance_id'           => $maintId,
                'scheduled_start'          => null,
                'scheduled_end'            => null,
                'custom_message'           => '',
            ], 1);

            $independentState = getActiveMaintenanceLockState($this->pdo);
            $this->assertFalse($independentState['locked'], 'Bảo trì dịch vụ khác không được khóa cổng UTH STATUS.');

            // 2. Đặt lịch hẹn bảo trì riêng cho cổng UTH STATUS đang trong khung giờ -> tự khóa
            saveMaintenanceLockSettings($this->pdo, [
                'manual_lock'     => false,
                'scheduled_start' => date('Y-m-d H:i:s', time() - 600),
                'scheduled_end'   => date('Y-m-d H:i:s', time() + 3600),
                'custom_message'  => 'Nâng cấp mã nguồn UTH STATUS.',
            ], 1);

            $activePortalState = getActiveMaintenanceLockState($this->pdo);
            $this->assertTrue($activePortalState['locked']);
            $this->assertSame('scheduled_portal', $activePortalState['reason']);

            $guestPage = $this->callEndpoint('index.php');
            $this->assertStringContainsString('Lịch bảo trì cổng thông tin UTH STATUS', $guestPage['stdout']);
            $this->assertStringContainsString('Nâng cấp mã nguồn UTH STATUS.', $guestPage['stdout']);

            // 3. Đặt lịch hẹn đã quá giờ kết thúc -> tự mở khóa & ghi log
            saveMaintenanceLockSettings($this->pdo, [
                'manual_lock'     => true,
                'scheduled_start' => date('Y-m-d H:i:s', time() - 7200),
                'scheduled_end'   => date('Y-m-d H:i:s', time() - 300),
                'custom_message'  => 'Test tự mở khóa.',
            ], 1);

            $afterExpired = getActiveMaintenanceLockState($this->pdo);
            $this->assertFalse($afterExpired['locked'], 'Hết lịch bảo trì cổng UTH STATUS phải tự động mở khóa.');
            $this->assertNull($afterExpired['scheduled_end']);

            // 4. Đặt lịch đang chạy và Admin bấm Mở Khóa Web Ngay -> mở ngay và xóa lịch
            saveMaintenanceLockSettings($this->pdo, [
                'manual_lock'     => false,
                'scheduled_start' => date('Y-m-d H:i:s', time() - 300),
                'scheduled_end'   => date('Y-m-d H:i:s', time() + 3600),
                'custom_message'  => '',
            ], 1);
            $this->assertTrue(getActiveMaintenanceLockState($this->pdo)['locked']);

            $csrf = bin2hex(random_bytes(32));
            $this->callEndpoint(
                'admin/index.php',
                [],
                [
                    'csrf_token' => $csrf,
                    'action'     => 'update_maintenance_lock',
                    'lock_mode'  => 'unlock_now',
                ],
                [
                    'admin_id'   => 1,
                    'admin_name' => 'Admin User',
                    'admin_role' => 'admin',
                    'csrf_token' => $csrf,
                ],
                'POST'
            );

            $afterUnlock = getActiveMaintenanceLockState($this->pdo);
            $this->assertFalse($afterUnlock['locked']);
            $this->assertNull($afterUnlock['scheduled_start']);
            $this->assertNull($afterUnlock['scheduled_end']);
        } finally {
            $this->pdo->prepare("DELETE FROM activity_logs WHERE action IN ('update_maintenance_lock', 'auto_portal_maintenance_unlock') AND details LIKE '%UTH STATUS%'")->execute();
            $this->pdo->prepare('DELETE FROM maintenances WHERE id = :id')->execute([':id' => $maintId]);
            $this->restoreSiteLockRow($prevRow);
        }
    }
}
