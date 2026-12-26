<?php
declare(strict_types=1);

namespace Tests\Feature;

use Database;
use Tests\TestCase;

require_once __DIR__ . '/../../config/incident_meta.php';
require_once __DIR__ . '/../../config/incident_dedup.php';
require_once __DIR__ . '/../../api/health_check_runner.php';

class StudentUxUpgradesTest extends TestCase
{
    protected bool $useTransaction = false;

    public function testPublicStatusApiAndPageWorkWithoutLoginAndHidePii(): void
    {
        $api = $this->callEndpoint('api/public_status.php', [], [], [], 'GET');
        $this->assertTrue($api['is_json']);
        $this->assertSame(200, $api['http_code']);
        $this->assertArrayHasKey('overall', $api['json']);
        $this->assertArrayHasKey('services', $api['json']);
        $this->assertArrayHasKey('service_groups', $api['json']);
        $this->assertArrayHasKey('active_incidents', $api['json']);

        $rawJson = json_encode($api['json'], JSON_UNESCAPED_UNICODE);
        $this->assertFalse(str_contains($rawJson, 'reporter_email'), 'API công khai không được rò rỉ email cá nhân.');
        $this->assertFalse(str_contains($rawJson, 'student_code'), 'API công khai không được rò rỉ mã sinh viên.');

        if (!empty($api['json']['services'])) {
            $firstSvc = $api['json']['services'][0];
            $this->assertArrayHasKey('crowd_signal', $firstSvc);
            $this->assertArrayHasKey('uptime_90d', $firstSvc);
        }

        $page = $this->callEndpoint('status.php', [], [], [], 'GET');
        $this->assertStringContainsString('UTH STATUS', $page['stdout']);
        $this->assertStringContainsString('Xem nhanh không cần đăng nhập', $page['stdout']);
        $this->assertStringContainsString('api/public_status.php', $page['stdout']);
    }

    public function testIncidentEtaWorkaroundAndCrowdHotspots(): void
    {
        $pdo = Database::getInstance();
        ensureIncidentEtaWorkaroundColumns($pdo);
        ensureIncidentReportSupportersTable($pdo);

        $tag = uniqid('ux_', true);
        $incId = 0;
        $repId = 0;
        $svcId = (int) ($pdo->query('SELECT id FROM services ORDER BY id ASC LIMIT 1')->fetchColumn() ?: 1);

        try {
            $etaStr = date('Y-m-d H:i:s', time() + 3600);
            $ins = $pdo->prepare(
                "INSERT INTO incidents (title, severity, status, started_at, expected_resolved_at, workaround_note, created_at, updated_at)
                 VALUES (:t, 'major', 'investigating', NOW(), :eta, :wa, NOW(), NOW())"
            );
            $ins->execute([
                ':t'   => "Sự cố kiểm thử UX {$tag}",
                ':eta' => $etaStr,
                ':wa'  => 'Thử dùng 4G hoặc chế độ ẩn danh tạm thời.',
            ]);
            $incId = (int) $pdo->lastInsertId();
            $pdo->prepare('INSERT INTO incident_services (incident_id, service_id) VALUES (:i, :s)')
                ->execute([':i' => $incId, ':s' => $svcId]);

            $rIns = $pdo->prepare(
                "INSERT INTO incident_reports (service_id, location, reporter_name, student_code, reporter_email, title, description, severity, status, created_at, updated_at)
                 VALUES (:s, 'Phòng A7.204', 'SV UX 1', 'SVUX1', 'ux1@test.ut.edu.vn', :t, 'Lỗi kết nối', 'high', 'pending', NOW(), NOW())"
            );
            $rIns->execute([':s' => $svcId, ':t' => "Mất mạng A7 {$tag}"]);
            $repId = (int) $pdo->lastInsertId();

            $sIns = $pdo->prepare(
                "INSERT INTO incident_report_supporters (report_id, student_code, supporter_name, supporter_email, created_at)
                 VALUES (:rid, :code, :name, :email, NOW())"
            );
            $sIns->execute([':rid' => $repId, ':code' => 'SVUX2', ':name' => 'SV UX 2', ':email' => 'ux2@test.ut.edu.vn']);
            $sIns->execute([':rid' => $repId, ':code' => 'SVUX3', ':name' => 'SV UX 3', ':email' => 'ux3@test.ut.edu.vn']);

            $pub = $this->callEndpoint('api/public_status.php', [], [], [], 'GET');
            $this->assertSame(200, $pub['http_code']);

            $matchedInc = array_values(array_filter(
                $pub['json']['active_incidents'] ?? [],
                static fn($x) => (int) ($x['id'] ?? 0) === $incId
            ));
            $this->assertSame(1, count($matchedInc));
            $this->assertStringContainsString('chế độ ẩn danh', (string) ($matchedInc[0]['workaround_note'] ?? ''));
            $this->assertTrue(!empty($matchedInc[0]['expected_resolved_fmt'] ?? ''));

            $matchedSvc = array_values(array_filter(
                $pub['json']['services'] ?? [],
                static fn($x) => (int) ($x['id'] ?? 0) === $svcId
            ));
            $this->assertSame(1, count($matchedSvc));
            $sig = $matchedSvc[0]['crowd_signal'] ?? [];
            $this->assertTrue(!empty($sig['is_hotspot']), 'Dịch vụ có >= 3 người ảnh hưởng gần đây phải bật is_hotspot.');
            $locs = array_column($sig['top_locations'] ?? [], 'location');
            $this->assertTrue(in_array('Phòng A7.204', $locs, true), 'Phải trả về điểm nóng khu vực Phòng A7.204.');
        } finally {
            if ($incId > 0) {
                $pdo->prepare('DELETE FROM incidents WHERE id = :id')->execute([':id' => $incId]);
            }
            if ($repId > 0) {
                $pdo->prepare('DELETE FROM incident_reports WHERE id = :id')->execute([':id' => $repId]);
            }
        }
    }

    public function testCronEndpointRequiresTokenAndTcpHelperHandlesInvalidHost(): void
    {
        $cron = $this->callEndpoint('api/health_check_cron.php', [], [], [], 'GET');
        $this->assertTrue(in_array($cron['http_code'], [403, 503], true), 'Cron endpoint phải chặn khi thiếu/sai CRON_TOKEN.');

        $tcpRes = runTcpPortProbe('127.0.0.1', 59999, 0.5);
        $this->assertFalse($tcpRes['reachable']);
        $this->assertSame(59999, $tcpRes['port']);
    }

    public function testLoginPageLinksToPublicStatusPage(): void
    {
        $login = $this->callEndpoint('admin/login.php', [], [], [], 'GET');
        $this->assertStringContainsString('../status.php', $login['stdout']);
        $this->assertStringContainsString('Xem trực tiếp 9 dịch vụ', $login['stdout']);
    }
}
