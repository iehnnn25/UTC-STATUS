<?php
declare(strict_types=1);

namespace Tests\Feature;

use PDO;
use Tests\TestCase;

require_once __DIR__ . '/../../api/health_check_runner.php';
require_once __DIR__ . '/../../config/incident_dedup.php';
require_once __DIR__ . '/../../config/ai_agent.php';
require_once __DIR__ . '/../../config/notifier.php';

class SecurityHardeningTest extends TestCase
{
    public function testHealthCheckUrlValidationBlocksSsrfTargets(): void
    {
        $blockedUrls = [
            '',
            'ftp://example.com',
            'file:///etc/passwd',
            'http://user:pass@example.com',
            'http://localhost/health',
            'http://sub.localhost/',
            'http://printer.local/',
            'http://metadata.internal/',
            'http://127.0.0.1/',
            'http://127.0.0.1:8080/admin',
            'http://0.0.0.0/',
            'http://10.0.0.1/',
            'http://172.16.0.5/',
            'http://192.168.1.1/',
            'http://169.254.169.254/latest/meta-data/',
            'http://[::1]/',
            'http://8.8.8.8:99999/',
        ];

        foreach ($blockedUrls as $url) {
            $res = validateHealthCheckUrl($url);
            $this->assertFalse(
                !empty($res['ok']),
                "URL nguy hiểm / nội bộ phải bị chặn chống SSRF: {$url}"
            );
        }

        // Direct public IPv4 literal should pass validation without relying on external DNS
        $valid = validateHealthCheckUrl('https://1.1.1.1/');
        $this->assertTrue(!empty($valid['ok']), 'IP công khai hợp lệ phải được chấp nhận');
        $this->assertSame('1.1.1.1', $valid['resolved_ip'] ?? '');
        $this->assertSame(443, $valid['port'] ?? 0);

        // Ensure runHealthChecks rejects an SSRF service check_url without making a network request
        $groupId = (int) $this->pdo->query('SELECT id FROM service_groups ORDER BY id ASC LIMIT 1')->fetchColumn();
        $this->pdo->prepare(
            'INSERT INTO services (group_id, name, description, icon, status, sort_order, check_url, created_at, updated_at)
             VALUES (:gid, "SSRF Probe Service", "Test", "fa-server", "operational", 999, "http://127.0.0.1:80/secret", NOW(), NOW())'
        )->execute([':gid' => $groupId]);
        $svcId = (int) $this->pdo->lastInsertId();

        $probe = runHealthChecks($this->pdo, $svcId, false, null);
        $this->assertSame('invalid_url', $probe['results'][0]['check_status'] ?? '');
        $this->assertStringContainsString('SSRF', (string) ($probe['results'][0]['error'] ?? ''));
    }

    public function testLocationAwareAutoMergeDoesNotMixDistinctRooms(): void
    {
        $this->assertFalse(areIncidentLocationsCompatible('Phòng A7.204', 'Phòng B2.105'));
        $this->assertFalse(areIncidentLocationsCompatible('Khu B dãy 3', 'Khu D tầng 1'));
        $this->assertTrue(areIncidentLocationsCompatible('Phòng A7.204', 'A7.204'));
        $this->assertTrue(areIncidentLocationsCompatible('Khu B dãy 3', 'Khu B'));
        $this->assertTrue(areIncidentLocationsCompatible('Hệ thống trực tuyến', 'Phòng A7.204'));

        $svcId = (int) $this->pdo->query('SELECT id FROM services ORDER BY id ASC LIMIT 1')->fetchColumn();
        $this->pdo->prepare(
            'INSERT INTO incident_reports (service_id, location, reporter_name, student_code, reporter_email, title, description, severity, status, created_at, updated_at)
             VALUES (:sid, "Phòng A7.204", "SV Một", "SV001", "sv1.loc@student.uth.edu.vn", "Mất kết nối Wifi eduroam", "Không kết nối được", "medium", "pending", NOW(), NOW())'
        )->execute([':sid' => $svcId]);
        $firstId = (int) $this->pdo->lastInsertId();

        // Different room MUST NOT auto-merge
        $otherRoom = findAutoMergeTarget($this->pdo, $svcId, 'Mất kết nối Wifi eduroam', 24, 'Phòng B2.105');
        $this->assertSame(null, $otherRoom);

        // Same room (without "Phòng" prefix) MUST auto-merge
        $sameRoom = findAutoMergeTarget($this->pdo, $svcId, 'Mất kết nối Wifi eduroam', 24, 'A7.204');
        $this->assertTrue(is_array($sameRoom) && (int) ($sameRoom['id'] ?? 0) === $firstId);
    }

    public function testAiAgentCreateIncidentReportUsesDedupAndRateLimit(): void
    {
        $svc = $this->pdo->query('SELECT id, name FROM services WHERE LOWER(name) LIKE "%lms%" OR LOWER(name) LIKE "%moodle%" LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        if (!$svc) {
            $svc = $this->pdo->query('SELECT id, name FROM services ORDER BY id ASC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        }
        $svcName = (string) $svc['name'];
        $email = 'ai.guard.test.' . bin2hex(random_bytes(4)) . '@student.uth.edu.vn';

        $actor = [
            'authenticated' => true,
            'user_id'       => 0,
            'username'      => 'svaiguard',
            'full_name'     => 'SV AI Guard',
            'email'         => $email,
            'role'          => 'student',
        ];

        // 1. Distinct report #1 succeeds
        $r1 = executeAgentTool($this->pdo, $actor, 'create_incident_report', [
            'service_name' => $svcName,
            'title'        => 'Lỗi nộp bài tập PDF quá dung lượng mã 101',
            'description'  => 'Chi tiết 1',
            'severity'     => 'medium',
        ]);
        $this->assertTrue(!empty($r1['ok']));
        $this->assertTrue(empty($r1['data']['merged']));

        // 2. Duplicate report via AI Agent MUST auto-merge instead of inserting duplicate row
        $rDup = executeAgentTool($this->pdo, $actor, 'create_incident_report', [
            'service_name' => $svcName,
            'title'        => 'Lỗi nộp bài tập PDF quá dung lượng mã 101',
            'description'  => 'Tôi cũng gặp giống hệt',
            'severity'     => 'medium',
        ]);
        $this->assertTrue(!empty($rDup['ok']));
        $this->assertTrue(!empty($rDup['data']['merged']), 'AI Agent phải tự động gộp báo cáo trùng lặp');
        $this->assertSame((int) $r1['data']['report_id'], (int) $rDup['data']['report_id']);

        // 3. Two more distinct reports hit quota (total 3 distinct), 4th distinct MUST be rate-limited
        $r2 = executeAgentTool($this->pdo, $actor, 'create_incident_report', [
            'service_name' => $svcName,
            'title'        => 'Không mở được bảng điểm học kỳ cuối cùng',
            'description'  => 'Chi tiết 2',
            'severity'     => 'low',
        ]);
        $this->assertTrue(!empty($r2['ok']));

        $r3 = executeAgentTool($this->pdo, $actor, 'create_incident_report', [
            'service_name' => $svcName,
            'title'        => 'Video bài giảng chương tám bị đen màn hình',
            'description'  => 'Chi tiết 3',
            'severity'     => 'low',
        ]);
        $this->assertTrue(!empty($r3['ok']));

        $r4 = executeAgentTool($this->pdo, $actor, 'create_incident_report', [
            'service_name' => $svcName,
            'title'        => 'Quên mật khẩu tài khoản thư viện trực tuyến',
            'description'  => 'Chi tiết 4',
            'severity'     => 'low',
        ]);
        $this->assertFalse(!empty($r4['ok']), 'Báo cáo thứ 4 khác nhau trong 5 phút qua AI Agent phải bị chặn spam');
        $this->assertSame('rate_limited', $r4['trace']['status'] ?? '');
    }

    public function testPublicAndStudentApisSanitizeLegacyReporterName(): void
    {
        $svcId = (int) $this->pdo->query('SELECT id FROM services ORDER BY id ASC LIMIT 1')->fetchColumn();
        $this->pdo->prepare(
            'INSERT INTO incidents (title, severity, status, started_at, workaround_note, created_at, updated_at)
             VALUES ("Test privacy incident", "minor", "investigating", NOW(), "Khởi động lại (Người báo: Lê Văn Leak | Vị trí: Phòng C1.02)", NOW(), NOW())'
        )->execute();
        $incId = (int) $this->pdo->lastInsertId();

        $this->pdo->prepare(
            'INSERT INTO incident_services (incident_id, service_id) VALUES (:iid, :sid)'
        )->execute([':iid' => $incId, ':sid' => $svcId]);

        $this->pdo->prepare(
            'INSERT INTO incident_updates (incident_id, status, message, created_at)
             VALUES (:iid, "investigating", "Mạng chập chờn\n(Người báo: Nguyễn Kỳ Anh | Vị trí: Khu B dãy 3)", NOW())'
        )->execute([':iid' => $incId]);

        // Verify sanitizer handles both incident updates and workaround note patterns directly
        $cleanUpd = sanitizePublicNotificationMessage("Mạng chập chờn\n(Người báo: Nguyễn Kỳ Anh | Vị trí: Khu B dãy 3)");
        $this->assertSame("Mạng chập chờn\n(Vị trí: Khu B dãy 3)", $cleanUpd);
        $this->assertFalse(str_contains($cleanUpd, 'Nguyễn Kỳ Anh'));

        // Verify API files invoke sanitizePublicNotificationMessage
        $incApi = (string) file_get_contents(__DIR__ . '/../../api/incidents.php');
        $uptimeApi = (string) file_get_contents(__DIR__ . '/../../api/uptime.php');
        $pubApi = (string) file_get_contents(__DIR__ . '/../../api/public_status.php');
        $statusPhp = (string) file_get_contents(__DIR__ . '/../../status.php');
        $this->assertStringContainsString('sanitizePublicNotificationMessage', $incApi);
        $this->assertStringContainsString('sanitizePublicNotificationMessage', $uptimeApi);
        $this->assertStringContainsString('sanitizePublicNotificationMessage', $pubApi);
        $this->assertStringContainsString('sanitizePublicNotificationMessage', $statusPhp);
    }
}
