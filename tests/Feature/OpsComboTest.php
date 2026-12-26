<?php
declare(strict_types=1);

namespace Tests\Feature;

use Database;
use Tests\TestCase;

require_once __DIR__ . '/../../config/it_channel.php';
require_once __DIR__ . '/../../config/incident_meta.php';
require_once __DIR__ . '/../../config/incident_dedup.php';

class OpsComboTest extends TestCase
{
    protected bool $useTransaction = false;

    public function testItEtaWorkaroundEditAndRetractFlow(): void
    {
        $pdo = Database::getInstance();
        ensureItChannelAnnouncementsTable($pdo);
        ensureIncidentEtaWorkaroundColumns($pdo);

        $tag = uniqid('ops_', true);
        $svcId = (int) ($pdo->query('SELECT id FROM services ORDER BY id ASC LIMIT 1')->fetchColumn() ?: 1);
        $origSvcStatus = (string) ($pdo->query("SELECT status FROM services WHERE id = {$svcId}")->fetchColumn() ?: 'operational');
        $aid = 0;
        $incId = 0;

        try {
            // 1. IT sends outage WITH ETA & workaround -> auto-published immediately
            $eta1 = date('Y-m-d\TH:i', time() + 3600);
            $res = submitAndAutoPublishItAnnouncement($pdo, [
                'source_channel'       => 'it_department_portal',
                'source_name'          => 'Phòng IT Test',
                'category'             => 'outage',
                'priority'             => 'high',
                'service_id'           => $svcId,
                'title'                => "Sự cố kiểm thử combo {$tag}",
                'content'              => 'Mất kết nối tạm thời.',
                'expected_resolved_at' => $eta1,
                'workaround_note'      => 'Dùng 4G tạm thời.',
            ], null, 'Phòng IT Test');

            $this->assertTrue(!empty($res['ok']));
            $this->assertSame('incident_created', $res['auto_action'] ?? null);
            $aid = (int) $res['id'];
            $incId = (int) $res['incident_id'];

            $incRow = $pdo->query("SELECT title, status, expected_resolved_at, workaround_note FROM incidents WHERE id = {$incId}")->fetch(\PDO::FETCH_ASSOC);
            $this->assertTrue(is_array($incRow));
            $this->assertTrue(!empty($incRow['expected_resolved_at']));
            $this->assertSame('Dùng 4G tạm thời.', (string) ($incRow['workaround_note'] ?? ''));

            // 2. IT quick-edits title, content, ETA, and workaround
            $eta2 = date('Y-m-d\TH:i', time() + 7200);
            $edit = editItAnnouncementFromDepartment($pdo, $aid, [
                'title'                => "Sự cố đã cập nhật {$tag}",
                'content'              => 'Đã xác định do switch tầng 2.',
                'expected_resolved_at' => $eta2,
                'workaround_note'      => 'Chuyển sang cổng dự phòng.',
            ], 0, 'Phòng IT Test');
            $this->assertTrue(!empty($edit['ok']));

            $incRow2 = $pdo->query("SELECT title, workaround_note FROM incidents WHERE id = {$incId}")->fetch(\PDO::FETCH_ASSOC);
            $this->assertStringContainsString('đã cập nhật', (string) ($incRow2['title'] ?? ''));
            $this->assertSame('Chuyển sang cổng dự phòng.', (string) ($incRow2['workaround_note'] ?? ''));

            // 3. IT retracts mistaken announcement -> hides from students, resolves incident, restores service
            $ret = retractItAnnouncementFromDepartment($pdo, $aid, 'Chọn nhầm dịch vụ thử nghiệm', 0, 'Phòng IT Test');
            $this->assertTrue(!empty($ret['ok']));

            $annRow = $pdo->query("SELECT status, published_to_students, action_taken FROM it_channel_announcements WHERE id = {$aid}")->fetch(\PDO::FETCH_ASSOC);
            $this->assertSame('archived', $annRow['status'] ?? null);
            $this->assertSame(0, (int) ($annRow['published_to_students'] ?? 1));
            $this->assertSame('retracted', $annRow['action_taken'] ?? null);

            $incRow3 = $pdo->query("SELECT status FROM incidents WHERE id = {$incId}")->fetchColumn();
            $this->assertSame('resolved', (string) $incRow3);
        } finally {
            if ($incId > 0) {
                $pdo->prepare('DELETE FROM incidents WHERE id = :id')->execute([':id' => $incId]);
            }
            if ($aid > 0) {
                $pdo->prepare('DELETE FROM it_channel_announcements WHERE id = :id')->execute([':id' => $aid]);
            }
            $pdo->prepare('UPDATE services SET status = :st WHERE id = :id')->execute([':st' => $origSvcStatus, ':id' => $svcId]);
            $pdo->exec("DELETE FROM activity_logs WHERE details LIKE '%{$tag}%'");
        }
    }

    public function testItNotifyHotspotsCleanCopyAndAdminFifoGearSort(): void
    {
        $itSession = [
            'admin_id'       => 239,
            'admin_username' => 'phongit',
            'admin_name'     => 'Phòng Hạ tầng & Mạng CNTT UTH',
            'admin_role'     => 'it_staff',
        ];
        $itPage = $this->callEndpoint('it_notify.php', [], [], $itSession, 'GET');
        $this->assertStringContainsString('expected_resolved_at', $itPage['stdout']);
        $this->assertStringContainsString('workaround_note', $itPage['stdout']);
        $this->assertStringContainsString('modalItEditAnnouncement', $itPage['stdout']);
        $this->assertStringContainsString('modalItRetractAnnouncement', $itPage['stdout']);
        $this->assertFalse(str_contains($itPage['stdout'], 'được Quản trị viên duyệt'), 'Không còn câu chữ cũ "được Quản trị viên duyệt".');
        $this->assertFalse(str_contains($itPage['stdout'], 'để Admin cập nhật trạng thái'), 'Không còn câu chữ cũ "để Admin cập nhật trạng thái".');
        $this->assertFalse(str_contains($itPage['stdout'], 'được Admin công bố'), 'Không còn câu chữ cũ "được Admin công bố".');

        $adminSrc = (string) file_get_contents(__DIR__ . '/../../admin/index.php');
        $this->assertStringContainsString('id="fifoSortSelect"', $adminSrc);
        $this->assertStringContainsString('function sortFifoTable()', $adminSrc);
        $this->assertStringContainsString('Thao tác thêm cho báo cáo #', $adminSrc);
        $this->assertStringContainsString('data-bs-popper-config=\'{"strategy":"fixed"}\'', $adminSrc);
    }
}
