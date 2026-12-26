<?php
declare(strict_types=1);

namespace Tests\Unit;

use Tests\TestCase;

class MaintenanceLockUnitTest extends TestCase {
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

    public function testSaveSettingsNormalizesFieldsAndClampsCustomMessage(): void {
        $prevRow = $this->captureSiteLockRow();

        try {
            $longMessage = '  ' . str_repeat('BảoTrì', 90) . '  ';
            saveMaintenanceLockSettings($this->pdo, [
                'manual_lock'              => false,
                'auto_lock_on_in_progress' => true,
                'maintenance_id'           => 99,
                'scheduled_start'          => '2026-12-27T10:00',
                'scheduled_end'            => '2026-12-27T12:00',
                'custom_message'           => $longMessage,
            ], 1);

            $saved = getMaintenanceLockSettings($this->pdo);
            $this->assertFalse($saved['manual_lock']);
            $this->assertFalse($saved['auto_lock_on_in_progress'], 'Không còn tự khóa theo lịch bảo trì dịch vụ khác.');
            $this->assertNull($saved['maintenance_id'], 'Khóa cổng UTH STATUS độc lập với ID lịch bảo trì dịch vụ.');
            $this->assertSame('2026-12-27 10:00:00', $saved['scheduled_start']);
            $this->assertSame('2026-12-27 12:00:00', $saved['scheduled_end']);
            $this->assertSame(500, mb_strlen($saved['custom_message']));
            $this->assertFalse(str_starts_with($saved['custom_message'], ' '));

            $defaults = defaultMaintenanceLockSettings();
            $this->assertFalse($defaults['manual_lock']);
            $this->assertNull($defaults['scheduled_start']);
            $this->assertNull($defaults['scheduled_end']);
            $this->assertSame('', $defaults['custom_message']);
        } finally {
            $this->restoreSiteLockRow($prevRow);
        }
    }

    public function testGetActiveLockStateProvidesFallbackMessageWhenCustomMessageEmpty(): void {
        $prevRow = $this->captureSiteLockRow();

        try {
            saveMaintenanceLockSettings($this->pdo, [
                'manual_lock'              => true,
                'auto_lock_on_in_progress' => false,
                'maintenance_id'           => -5,
                'custom_message'           => '',
            ], 1);

            $state = getActiveMaintenanceLockState($this->pdo);
            $this->assertTrue($state['locked']);
            $this->assertSame('manual', $state['reason']);
            $this->assertTrue(trim($state['message']) !== '');
        } finally {
            $this->restoreSiteLockRow($prevRow);
        }
    }
}
