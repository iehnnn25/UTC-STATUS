<?php
declare(strict_types=1);

namespace Tests\Feature;

use PDO;
use Tests\TestCase;

class ItChannelAndDownloadTest extends TestCase
{
    protected bool $useTransaction = false;

    public function testItChannelInboundWebhookStudentFeedAndBellNotifications(): void
    {
        require_once __DIR__ . '/../../config/it_channel.php';
        ensureItChannelAnnouncementsTable($this->pdo);
        $cfg = getItChannelConfig($this->pdo);
        $key = (string) ($cfg['webhook_key'] ?? '');
        $this->assertTrue($key !== '');

        $extRef = 'QA-ITC-' . time();
        $createdId = 0;

        try {
            // 1. Gửi bản tin từ Bộ phận CNTT bằng channel_key hợp lệ (không cần đăng nhập session)
            $postRes = $this->callEndpoint('api/it_channel.php', [], [
                'channel_key'    => $key,
                'source_channel' => 'noc_monitor',
                'source_name'    => 'Trung tâm CNTT QA',
                'category'       => 'warning',
                'priority'       => 'high',
                'title'          => 'QA Bảo trì đường truyền Wifi Khu A7',
                'content'        => 'Kênh CNTT thông báo tạm ngưng 15 phút để tối ưu phát sóng.',
                'external_ref'   => $extRef,
                'auto_publish'   => true,
            ], [], 'POST');

            $this->assertTrue($postRes['is_json']);
            $this->assertSame(201, $postRes['http_code']);
            $this->assertTrue((bool) ($postRes['json']['success'] ?? false));
            $createdId = (int) ($postRes['json']['announcement_id'] ?? 0);
            $this->assertTrue($createdId > 0);

            // 2. Sinh viên GET /api/it_channel.php thấy tin đã phát hành
            $studentSession = ['admin_id' => 3, 'admin_name' => 'Sinh viên QA', 'admin_role' => 'student'];
            $stuGet = $this->callEndpoint('api/it_channel.php', [], [], $studentSession, 'GET');
            $this->assertSame(200, $stuGet['http_code']);
            $matched = array_values(array_filter(
                $stuGet['json']['announcements'] ?? [],
                fn($a) => (int) ($a['id'] ?? 0) === $createdId
            ));
            $this->assertSame(1, count($matched));
            $this->assertSame('QA Bảo trì đường truyền Wifi Khu A7', $matched[0]['title'] ?? '');

            // 3. Trung tâm chuông thông báo (my_reports.php?include_notifications=1) có bản tin Bộ phận CNTT
            $bellRes = $this->callEndpoint('api/my_reports.php', ['include_notifications' => '1'], [], $studentSession, 'GET');
            $this->assertSame(200, $bellRes['http_code']);
            $itNotifs = array_values(array_filter(
                $bellRes['json']['notifications'] ?? [],
                fn($n) => ($n['category'] ?? '') === 'it_channel' && str_contains((string) ($n['title'] ?? ''), 'QA Bảo trì đường truyền Wifi Khu A7')
            ));
            $this->assertTrue(count($itNotifs) >= 1);

            // 4. Admin lưu trữ tin -> Sinh viên không còn thấy tin đã lưu trữ
            unset($_SERVER['HTTP_X_IT_CHANNEL_KEY']);
            $adminSession = ['admin_id' => 1, 'admin_name' => 'Admin', 'admin_role' => 'admin'];
            $archRes = $this->callEndpoint('api/it_channel.php', [], [
                'action'          => 'update_status',
                'announcement_id' => $createdId,
                'status'          => 'archived',
            ], $adminSession, 'POST');
            $this->assertSame(200, $archRes['http_code']);

            $stuGetAfter = $this->callEndpoint('api/it_channel.php', [], [], $studentSession, 'GET');
            $stillThere = array_values(array_filter(
                $stuGetAfter['json']['announcements'] ?? [],
                fn($a) => (int) ($a['id'] ?? 0) === $createdId
            ));
            $this->assertSame(0, count($stillThere));
        } finally {
            unset($_SERVER['HTTP_X_IT_CHANNEL_KEY']);
            if ($createdId > 0) {
                $this->pdo->prepare('DELETE FROM it_channel_announcements WHERE id = :id')->execute([':id' => $createdId]);
                $this->pdo->prepare('DELETE FROM activity_logs WHERE target_type = "it_channel" AND target_id = :id')->execute([':id' => $createdId]);
            }
        }
    }

    public function testDownloadAppPageAndIosMobileconfigProfileAndUiHooks(): void
    {
        $dlPage = $this->callEndpoint('download_app.php');
        $this->assertSame(200, $dlPage['http_code']);
        $this->assertStringContainsString('Android', $dlPage['stdout']);
        $this->assertStringContainsString('iOS', $dlPage['stdout']);
        $this->assertStringContainsString('download_app.php?download=android', $dlPage['stdout']);
        $this->assertStringContainsString('download_app.php?download=ios_profile', $dlPage['stdout']);

        $iosProfile = $this->callEndpoint('download_app.php', ['download' => 'ios_profile']);
        $this->assertSame(200, $iosProfile['http_code']);
        $this->assertStringContainsString('com.apple.webClip.managed', $iosProfile['stdout']);
        $this->assertStringContainsString('UTH STATUS', $iosProfile['stdout']);

        $loginHtml = $this->callEndpoint('admin/login.php')['stdout'];
        $this->assertStringContainsString('download_app.php', $loginHtml);
        $this->assertStringContainsString('manual_reset_request', $loginHtml);

        $stuHtml = $this->callEndpoint('index.php', [], [], [
            'admin_id'   => 3,
            'admin_name' => 'Sinh viên QA',
            'admin_role' => 'student',
        ], 'GET')['stdout'];
        $this->assertStringContainsString('btnNavDownloadApp', $stuHtml);
        $this->assertStringContainsString('modalDownloadApp', $stuHtml);
        $this->assertStringContainsString('itChannelFeedSection', $stuHtml);

        $adminHtml = $this->callEndpoint('admin/index.php', [], [], [
            'admin_id'   => 1,
            'admin_name' => 'Admin',
            'admin_role' => 'admin',
        ], 'GET')['stdout'];
        $this->assertStringContainsString('tab-it-channel', $adminHtml);
        $this->assertStringContainsString('Kênh Tin CNTT', $adminHtml);
    }

    public function testManualPasswordResetFallbackCreatesRequestForAdmin(): void
    {
        $student = $this->pdo->query("SELECT id, username FROM users WHERE role = 'student' AND status = 'active' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $this->assertTrue(is_array($student) && (int) ($student['id'] ?? 0) > 0);
        $uid = (int) $student['id'];
        $uname = (string) $student['username'];
        $contactEmail = 'qa_fallback_' . time() . '@gmail.com';

        // Dọn sẵn pending nếu có cho user test
        $this->pdo->prepare("DELETE FROM password_reset_requests WHERE user_id = :uid AND status = 'pending'")->execute([':uid' => $uid]);

        try {
            $csrf = bin2hex(random_bytes(32));
            $this->callEndpoint('admin/login.php', [], [
                'csrf_token'    => $csrf,
                'action'        => 'manual_reset_request',
                'username'      => $uname,
                'contact_email' => $contactEmail,
                'reason'        => 'QA test mất quyền truy cập email cũ',
            ], ['csrf_token' => $csrf], 'POST');

            $chk = $this->pdo->prepare("SELECT COUNT(*) FROM password_reset_requests WHERE user_id = :uid AND email = :em AND status = 'pending'");
            $chk->execute([':uid' => $uid, ':em' => $contactEmail]);
            $this->assertSame(1, (int) $chk->fetchColumn());
        } finally {
            $this->pdo->prepare('DELETE FROM password_reset_requests WHERE user_id = :uid AND email = :em')->execute([':uid' => $uid, ':em' => $contactEmail]);
            $this->pdo->prepare("DELETE FROM activity_logs WHERE action = 'manual_reset_requested' AND details LIKE :pat")->execute([':pat' => "%{$contactEmail}%"]);
        }
    }

    public function testItDepartmentOperationalLifecycleIncidentMaintenanceAndRecovery(): void
    {
        require_once __DIR__ . '/../../config/it_channel.php';
        ensureItChannelAnnouncementsTable($this->pdo);
        $cfg = getItChannelConfig($this->pdo);
        $key = (string) ($cfg['webhook_key'] ?? '');
        $this->assertTrue($key !== '');

        $svcRow = $this->pdo->query("SELECT id, status FROM services WHERE status = 'operational' ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $this->assertTrue(is_array($svcRow) && (int) ($svcRow['id'] ?? 0) > 0, 'Cần ít nhất 1 dịch vụ operational để test lifecycle Kênh IT.');
        $serviceId = (int) $svcRow['id'];

        $itNotifyHtml = $this->callEndpoint('it_notify.php')['stdout'];
        $this->assertStringContainsString('Báo Sự cố dịch vụ', $itNotifyHtml);
        $this->assertStringContainsString('Báo Kế hoạch Bảo trì', $itNotifyHtml);
        $this->assertStringContainsString('Báo Đã Hoàn thành / Khôi phục', $itNotifyHtml);

        $adminSession = ['admin_id' => 1, 'admin_name' => 'Admin', 'admin_role' => 'admin'];
        $aidOutage = 0;
        $aidMaint  = 0;
        $aidRec    = 0;
        $incId     = 0;
        $maintId   = 0;

        try {
            // Bước 1: Phòng IT gửi thông báo Sự cố về Admin (không tự công bố tới SV)
            $r1 = $this->callEndpoint('api/it_channel.php', [], [
                'channel_key'    => $key,
                'source_channel' => 'it_department_portal',
                'source_name'    => 'Phòng Hạ tầng CNTT',
                'category'       => 'outage',
                'priority'       => 'urgent',
                'service_id'     => $serviceId,
                'title'          => 'QA IT Outage Report',
                'content'        => 'Máy chủ gặp lỗi kết nối, chờ Admin công bố.',
                'auto_publish'   => false,
            ], [], 'POST');
            $this->assertSame(201, $r1['http_code']);
            $aidOutage = (int) ($r1['json']['announcement_id'] ?? 0);
            $this->assertTrue($aidOutage > 0);

            // Admin bấm "Công bố Sự cố"
            $p1 = $this->callEndpoint('api/it_channel.php', [], [
                'action'          => 'publish_incident',
                'announcement_id' => $aidOutage,
                'severity'        => 'critical',
            ], $adminSession, 'POST');
            $this->assertSame(200, $p1['http_code']);
            $incId = (int) ($p1['json']['incident_id'] ?? 0);
            $this->assertTrue($incId > 0);

            $svcAfterInc = $this->pdo->query("SELECT status FROM services WHERE id = {$serviceId}")->fetchColumn();
            $this->assertSame('major_outage', $svcAfterInc);

            // Bước 2: Phòng IT gửi thông báo Bảo trì -> Admin lên lịch Bảo trì
            $r2 = $this->callEndpoint('api/it_channel.php', [], [
                'channel_key'  => $key,
                'category'     => 'maintenance',
                'priority'     => 'high',
                'service_id'   => $serviceId,
                'title'        => 'QA IT Maint Schedule',
                'content'      => 'Thay card mạng dự phòng.',
                'scheduled_at' => date('Y-m-d H:i:s', strtotime('+1 hour')),
                'expected_end' => date('Y-m-d H:i:s', strtotime('+3 hours')),
                'auto_publish' => false,
            ], [], 'POST');
            $this->assertSame(201, $r2['http_code']);
            $aidMaint = (int) ($r2['json']['announcement_id'] ?? 0);

            $p2 = $this->callEndpoint('api/it_channel.php', [], [
                'action'             => 'schedule_maintenance',
                'announcement_id'    => $aidMaint,
                'maintenance_status' => 'scheduled',
            ], $adminSession, 'POST');
            $this->assertSame(200, $p2['http_code']);
            $maintId = (int) ($p2['json']['maintenance_id'] ?? 0);
            $this->assertTrue($maintId > 0);

            // Bước 3: Phòng IT gửi thông báo Hoàn thành -> Admin bấm "Khôi phục bình thường"
            $r3 = $this->callEndpoint('api/it_channel.php', [], [
                'channel_key'  => $key,
                'category'     => 'recovery',
                'priority'     => 'normal',
                'service_id'   => $serviceId,
                'title'        => 'QA IT Recovery Complete',
                'content'      => 'Phòng IT đã xử lý xong toàn bộ sự cố và bảo trì.',
                'auto_publish' => false,
            ], [], 'POST');
            $this->assertSame(201, $r3['http_code']);
            $aidRec = (int) ($r3['json']['announcement_id'] ?? 0);

            $p3 = $this->callEndpoint('api/it_channel.php', [], [
                'action'          => 'restore_normal',
                'announcement_id' => $aidRec,
            ], $adminSession, 'POST');
            $this->assertSame(200, $p3['http_code']);
            $this->assertTrue((int) ($p3['json']['resolved_incidents'] ?? 0) >= 1);
            $this->assertTrue((int) ($p3['json']['completed_maintenances'] ?? 0) >= 1);

            $incStateAfter = $this->pdo->query("SELECT status FROM incidents WHERE id = {$incId}")->fetchColumn();
            $mStateAfter   = $this->pdo->query("SELECT status FROM maintenances WHERE id = {$maintId}")->fetchColumn();
            $svcAfterRec   = $this->pdo->query("SELECT status FROM services WHERE id = {$serviceId}")->fetchColumn();
            $this->assertSame('resolved', $incStateAfter);
            $this->assertSame('completed', $mStateAfter);
            $this->assertSame('operational', $svcAfterRec);
        } finally {
            if ($incId > 0) {
                $this->pdo->prepare('DELETE FROM incident_updates WHERE incident_id = :id')->execute([':id' => $incId]);
                $this->pdo->prepare('DELETE FROM incident_services WHERE incident_id = :id')->execute([':id' => $incId]);
                $this->pdo->prepare('DELETE FROM incidents WHERE id = :id')->execute([':id' => $incId]);
            }
            if ($maintId > 0) {
                $this->pdo->prepare('DELETE FROM maintenance_services WHERE maintenance_id = :id')->execute([':id' => $maintId]);
                $this->pdo->prepare('DELETE FROM maintenances WHERE id = :id')->execute([':id' => $maintId]);
            }
            foreach ([$aidOutage, $aidMaint, $aidRec] as $aid) {
                if ($aid > 0) {
                    $this->pdo->prepare('DELETE FROM it_channel_announcements WHERE id = :id')->execute([':id' => $aid]);
                    $this->pdo->prepare('DELETE FROM activity_logs WHERE target_type = "it_channel" AND target_id = :id')->execute([':id' => $aid]);
                }
            }
            $this->pdo->prepare('DELETE FROM service_status_history WHERE service_id = :sid AND reason LIKE :pat')
                ->execute([':sid' => $serviceId, ':pat' => '%Phòng%IT%']);
            $this->pdo->prepare("UPDATE services SET status = 'operational', updated_at = NOW() WHERE id = :sid")
                ->execute([':sid' => $serviceId]);
        }
    }

    public function testItStaffLoginPortalListAndAutoSyncStatusToAdmin(): void
    {
        require_once dirname(__DIR__, 2) . '/config/it_channel.php';
        ensureItStaffRoleAndDefaultAccount($this->pdo);

        $itUser = $this->pdo->query("SELECT id, username, full_name, role FROM users WHERE username = 'phongit' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $this->assertTrue(is_array($itUser) && (int) ($itUser['id'] ?? 0) > 0, 'Phải có tài khoản mặc định phongit.');
        $this->assertSame('it_staff', $itUser['role'] ?? '');

        $itUserId = (int) $itUser['id'];
        $itSession = [
            'admin_id'       => $itUserId,
            'admin_username' => 'phongit',
            'admin_name'     => (string) ($itUser['full_name'] ?: 'Phòng Hạ tầng & Mạng CNTT UTH'),
            'admin_role'     => 'it_staff',
            'it_notify_csrf' => 'test-it-csrf-token-123',
        ];
        $adminSession = [
            'admin_id'   => 1,
            'admin_name' => 'Admin User',
            'admin_role' => 'admin',
        ];

        $serviceRow = $this->pdo->query(
            "SELECT s.id FROM services s
             WHERE s.status = 'operational'
               AND NOT EXISTS (
                   SELECT 1 FROM incident_services ix
                   JOIN incidents i ON i.id = ix.incident_id
                   WHERE ix.service_id = s.id AND i.status <> 'resolved'
               )
               AND NOT EXISTS (
                   SELECT 1 FROM maintenance_services mx
                   JOIN maintenances m ON m.id = mx.maintenance_id
                   WHERE mx.service_id = s.id AND m.status = 'in_progress'
               )
             ORDER BY s.id ASC LIMIT 1"
        )->fetch(PDO::FETCH_ASSOC);
        $serviceId = (int) ($serviceRow['id'] ?? 3);
        $aid = 0;
        $incId = 0;

        try {
            // 1. Tài khoản it_staff bị chặn khỏi trang Admin tổng (redirect ../it_notify.php)
            $admGuard = $this->callEndpoint('admin/index.php', [], [], $itSession, 'GET');
            $this->assertSame(302, $admGuard['http_code']);

            // 2. Tài khoản it_staff mở it_notify.php & gửi báo sự cố -> TỰ ĐỘNG CÔNG BỐ NGAY (không cần Admin duyệt)
            $sendRes = $this->callEndpoint('it_notify.php', [], [
                'csrf_token'  => 'test-it-csrf-token-123',
                'action'      => 'send_announcement',
                'source_name' => 'Phòng Hạ tầng & Mạng CNTT UTH',
                'category'    => 'outage',
                'priority'    => 'urgent',
                'service_id'  => $serviceId,
                'title'       => 'QA IT Staff Outage Sync',
                'content'     => 'Đang mất kết nối tạm thời ở máy chủ Thư viện số.',
            ], $itSession, 'POST');
            $this->assertSame(200, $sendRes['http_code']);
            $this->assertStringContainsString('QA IT Staff Outage Sync', $sendRes['stdout']);
            $this->assertStringContainsString('Đã công bố NGAY Sự cố #', $sendRes['stdout']);
            $this->assertStringContainsString('Đã công bố Sự cố', $sendRes['stdout']);

            $stmtFind = $this->pdo->prepare("SELECT id, status, published_to_students, action_taken, linked_incident_id FROM it_channel_announcements WHERE title = 'QA IT Staff Outage Sync' ORDER BY id DESC LIMIT 1");
            $stmtFind->execute();
            $createdAnn = $stmtFind->fetch(PDO::FETCH_ASSOC);
            $aid = (int) ($createdAnn['id'] ?? 0);
            $incId = (int) ($createdAnn['linked_incident_id'] ?? 0);
            $this->assertTrue($aid > 0);
            $this->assertTrue($incId > 0, 'Phòng IT gửi sự cố phải tự động tạo bản ghi incidents ngay mà không cần Admin duyệt.');
            $this->assertSame('published', $createdAnn['status'] ?? '');
            $this->assertSame(1, (int) ($createdAnn['published_to_students'] ?? 0));
            $this->assertSame('incident_created', $createdAnn['action_taken'] ?? '');

            $svcDuring = $this->pdo->query("SELECT status FROM services WHERE id = {$serviceId}")->fetchColumn();
            $this->assertSame('major_outage', $svcDuring);

            // 3. Phòng IT xem lại danh sách đã gửi -> thấy ngay Sự cố #incId đang công bố
            $listView = $this->callEndpoint('it_notify.php', [], [], $itSession, 'GET');
            $this->assertSame(200, $listView['http_code']);
            $this->assertStringContainsString("Sự cố #{$incId}", $listView['stdout']);

            // 4. Phòng IT cập nhật tiến độ sang 'monitoring' -> tự đồng bộ sang incidents
            $monRes = $this->callEndpoint('it_notify.php', [], [
                'csrf_token'      => 'test-it-csrf-token-123',
                'action'          => 'update_it_progress',
                'announcement_id' => $aid,
                'progress_status' => 'monitoring',
                'progress_note'   => 'Đã khởi động lại cụm máy chủ, đang theo dõi.',
            ], $itSession, 'POST');
            $this->assertSame(200, $monRes['http_code']);
            $incStatusMon = $this->pdo->query("SELECT status FROM incidents WHERE id = {$incId}")->fetchColumn();
            $this->assertSame('monitoring', $incStatusMon);

            // 6. Phòng IT cập nhật 'resolved' -> tự đóng sự cố bên Admin & khôi phục dịch vụ về operational
            $resDone = $this->callEndpoint('it_notify.php', [], [
                'csrf_token'      => 'test-it-csrf-token-123',
                'action'          => 'update_it_progress',
                'announcement_id' => $aid,
                'progress_status' => 'resolved',
                'progress_note'   => 'Đã khắc phục hoàn toàn, hệ thống ổn định.',
            ], $itSession, 'POST');
            $this->assertSame(200, $resDone['http_code']);

            $incStatusDone = $this->pdo->query("SELECT status FROM incidents WHERE id = {$incId}")->fetchColumn();
            $svcStatusDone = $this->pdo->query("SELECT status FROM services WHERE id = {$serviceId}")->fetchColumn();
            $annRowAfter   = $this->pdo->query("SELECT status, action_taken, it_progress_status FROM it_channel_announcements WHERE id = {$aid}")->fetch(PDO::FETCH_ASSOC);

            $this->assertSame('resolved', $incStatusDone);
            $this->assertSame('operational', $svcStatusDone);
            $this->assertSame('archived', $annRowAfter['status'] ?? '');
            $this->assertSame('restored_operational', $annRowAfter['action_taken'] ?? '');
            $this->assertSame('resolved', $annRowAfter['it_progress_status'] ?? '');
        } finally {
            if ($incId > 0) {
                $this->pdo->prepare('DELETE FROM incident_updates WHERE incident_id = :id')->execute([':id' => $incId]);
                $this->pdo->prepare('DELETE FROM incident_services WHERE incident_id = :id')->execute([':id' => $incId]);
                $this->pdo->prepare('DELETE FROM incidents WHERE id = :id')->execute([':id' => $incId]);
            }
            if ($aid > 0) {
                $this->pdo->prepare('DELETE FROM it_channel_announcements WHERE id = :id')->execute([':id' => $aid]);
                $this->pdo->prepare('DELETE FROM activity_logs WHERE target_type = "it_channel" AND target_id = :id')->execute([':id' => $aid]);
            }
            $this->pdo->prepare('DELETE FROM service_status_history WHERE service_id = :sid AND (reason LIKE :p1 OR reason LIKE :p2)')
                ->execute([':sid' => $serviceId, ':p1' => '%Phòng%IT%', ':p2' => '%tự động từ cập nhật Phòng%']);
            $this->pdo->prepare("UPDATE services SET status = 'operational', updated_at = NOW() WHERE id = :sid")
                ->execute([':sid' => $serviceId]);
        }
    }

    public function testItDepartmentCanDirectlyResolveAdminApprovedIncident(): void
    {
        require_once __DIR__ . '/../../config/it_channel.php';
        require_once __DIR__ . '/../../config/service_status.php';

        $svcRow = $this->pdo->query(
            "SELECT s.id FROM services s
             WHERE s.status = 'operational'
               AND NOT EXISTS (
                 SELECT 1 FROM incident_services isv
                 INNER JOIN incidents i ON i.id = isv.incident_id
                 WHERE isv.service_id = s.id AND i.status != 'resolved'
               )
               AND NOT EXISTS (
                 SELECT 1 FROM maintenance_services msv
                 INNER JOIN maintenances m ON m.id = msv.maintenance_id
                 WHERE msv.service_id = s.id AND m.status = 'in_progress'
               )
             ORDER BY s.id ASC LIMIT 1"
        )->fetch(PDO::FETCH_ASSOC);
        $this->assertTrue(is_array($svcRow) && (int) ($svcRow['id'] ?? 0) > 0);
        $serviceId = (int) $svcRow['id'];

        $incId = 0;
        try {
            $this->pdo->prepare(
                "INSERT INTO incidents (title, severity, status, started_at, created_by, created_at, updated_at)
                 VALUES ('QA Approved Incident for IT', 'major', 'investigating', NOW(), 1, NOW(), NOW())"
            )->execute();
            $incId = (int) $this->pdo->lastInsertId();
            $this->pdo->prepare('INSERT INTO incident_services (incident_id, service_id) VALUES (:iid, :sid)')
                ->execute([':iid' => $incId, ':sid' => $serviceId]);
            $this->pdo->prepare("UPDATE services SET status = 'partial_outage', updated_at = NOW() WHERE id = :sid")
                ->execute([':sid' => $serviceId]);

            $list = fetchPublishedIncidentsForItDepartment($this->pdo, 50);
            $matched = array_values(array_filter($list, fn($r) => (int) ($r['id'] ?? 0) === $incId));
            $this->assertSame(1, count($matched));

            $res = updatePublishedIncidentFromItDepartment(
                $this->pdo,
                $incId,
                'resolved',
                'Đã xử lý xong từ danh sách sự cố đã duyệt.',
                1,
                'Phòng ban IT QA'
            );
            $this->assertTrue(!empty($res['ok']));
            $this->assertSame('resolved', $res['incident_status'] ?? '');

            $incSt = $this->pdo->query("SELECT status FROM incidents WHERE id = {$incId}")->fetchColumn();
            $svcSt = $this->pdo->query("SELECT status FROM services WHERE id = {$serviceId}")->fetchColumn();
            $this->assertSame('resolved', $incSt);
            $this->assertSame('operational', $svcSt);

            $itHtml = $this->callEndpoint('it_notify.php', [], [], [
                'admin_id'       => 1,
                'admin_name'     => 'Phòng ban IT',
                'admin_username' => 'phongit',
                'admin_role'     => 'it_staff',
            ], 'GET')['stdout'];
            $this->assertStringContainsString('Sự Cố Đang Công Bố', $itHtml);
            $this->assertStringContainsString('modalItResolveIncident', $itHtml);
        } finally {
            if ($incId > 0) {
                $this->pdo->prepare('DELETE FROM incident_updates WHERE incident_id = :id')->execute([':id' => $incId]);
                $this->pdo->prepare('DELETE FROM incident_services WHERE incident_id = :id')->execute([':id' => $incId]);
                $this->pdo->prepare('DELETE FROM incidents WHERE id = :id')->execute([':id' => $incId]);
                $this->pdo->prepare('DELETE FROM activity_logs WHERE target_type = "incident" AND target_id = :id')->execute([':id' => $incId]);
            }
            $this->pdo->prepare('DELETE FROM service_status_history WHERE service_id = :sid AND reason LIKE :p')
                ->execute([':sid' => $serviceId, ':p' => '%Phòng ban IT giải quyết sự cố%']);
            $this->pdo->prepare("UPDATE services SET status = 'operational', updated_at = NOW() WHERE id = :sid")
                ->execute([':sid' => $serviceId]);
        }
    }

    public function testItDepartmentAutoPublishesGlobalOutageMaintenanceAndRecovery(): void
    {
        require_once __DIR__ . '/../../config/it_channel.php';
        require_once __DIR__ . '/../../config/maintenance_lock.php';

        $cfg = getItChannelConfig($this->pdo);
        $key = (string) ($cfg['webhook_key'] ?? '');
        $svcRow = $this->pdo->query("SELECT id FROM services WHERE status = 'operational' ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $serviceId = (int) ($svcRow['id'] ?? 1);

        $aIds = [];
        $incIds = [];
        $mIds = [];
        try {
            // 1. Webhook outage không chọn service_id (Hệ thống chung) & không gửi auto_publish -> vẫn tự động công bố ngay
            $rOut = $this->callEndpoint('api/it_channel.php', [], [
                'channel_key' => $key,
                'category'    => 'outage',
                'priority'    => 'high',
                'title'       => 'QA Global Auto Outage',
                'content'     => 'Sự cố toàn hệ thống tự động công bố ngay.',
            ], [], 'POST');
            $this->assertSame(201, $rOut['http_code']);
            $this->assertSame('incident_created', $rOut['json']['auto_action'] ?? '');
            $this->assertTrue((bool) ($rOut['json']['published_to_students'] ?? false));
            $aIds[] = (int) ($rOut['json']['announcement_id'] ?? 0);
            $incGlobalId = (int) ($rOut['json']['incident_id'] ?? 0);
            $this->assertTrue($incGlobalId > 0);
            $incIds[] = $incGlobalId;

            // 2. Maintenance tự tạo lịch scheduled (không khóa cổng UTH STATUS)
            $rMaint = $this->callEndpoint('api/it_channel.php', [], [
                'channel_key'  => $key,
                'category'     => 'maintenance',
                'priority'     => 'normal',
                'service_id'   => $serviceId,
                'title'        => 'QA Auto Service Maint',
                'content'      => 'Nâng cấp dịch vụ tương lai.',
                'scheduled_at' => date('Y-m-d H:i:s', time() + 7200),
                'expected_end' => date('Y-m-d H:i:s', time() + 10800),
            ], [], 'POST');
            $this->assertSame(201, $rMaint['http_code']);
            $this->assertSame('maintenance_created', $rMaint['json']['auto_action'] ?? '');
            $this->assertSame('scheduled', $rMaint['json']['maintenance_status'] ?? '');
            $aIds[] = (int) ($rMaint['json']['announcement_id'] ?? 0);
            $mIds[] = (int) ($rMaint['json']['maintenance_id'] ?? 0);
            $this->assertFalse(getActiveMaintenanceLockState($this->pdo)['locked'], 'Thông báo bảo trì dịch vụ từ IT không được khóa cổng UTH STATUS.');

            // 3. Recovery tự động đóng sự cố & hoàn tất bảo trì ngay lập tức
            $rRec = $this->callEndpoint('api/it_channel.php', [], [
                'channel_key' => $key,
                'category'    => 'recovery',
                'priority'    => 'normal',
                'title'       => 'QA Auto Global Recovery',
                'content'     => 'Hoàn tất khắc phục sự cố toàn hệ thống.',
            ], [], 'POST');
            $this->assertSame(201, $rRec['http_code']);
            $this->assertSame('restored_operational', $rRec['json']['auto_action'] ?? '');
            $this->assertTrue((int) ($rRec['json']['resolved_incidents'] ?? 0) >= 1);
            $this->assertTrue((int) ($rRec['json']['completed_maintenances'] ?? 0) >= 1);
            $aIds[] = (int) ($rRec['json']['announcement_id'] ?? 0);

            $this->assertSame('resolved', (string) $this->pdo->query("SELECT status FROM incidents WHERE id = {$incGlobalId}")->fetchColumn());
            $this->assertSame('completed', (string) $this->pdo->query("SELECT status FROM maintenances WHERE id = {$mIds[0]}")->fetchColumn());
        } finally {
            foreach ($incIds as $iid) {
                if ($iid > 0) {
                    $this->pdo->prepare('DELETE FROM incident_updates WHERE incident_id = :id')->execute([':id' => $iid]);
                    $this->pdo->prepare('DELETE FROM incident_services WHERE incident_id = :id')->execute([':id' => $iid]);
                    $this->pdo->prepare('DELETE FROM incidents WHERE id = :id')->execute([':id' => $iid]);
                    $this->pdo->prepare('DELETE FROM activity_logs WHERE target_type = "incident" AND target_id = :id')->execute([':id' => $iid]);
                }
            }
            foreach ($mIds as $mid) {
                if ($mid > 0) {
                    $this->pdo->prepare('DELETE FROM maintenance_services WHERE maintenance_id = :id')->execute([':id' => $mid]);
                    $this->pdo->prepare('DELETE FROM maintenances WHERE id = :id')->execute([':id' => $mid]);
                    $this->pdo->prepare('DELETE FROM activity_logs WHERE target_type = "maintenance" AND target_id = :id')->execute([':id' => $mid]);
                }
            }
            foreach ($aIds as $aid) {
                if ($aid > 0) {
                    $this->pdo->prepare('DELETE FROM it_channel_announcements WHERE id = :id')->execute([':id' => $aid]);
                    $this->pdo->prepare('DELETE FROM activity_logs WHERE target_type = "it_channel" AND target_id = :id')->execute([':id' => $aid]);
                }
            }
            $this->pdo->prepare('DELETE FROM service_status_history WHERE service_id = :sid AND reason LIKE "%Phòng IT%"')
                ->execute([':sid' => $serviceId]);
            $this->pdo->prepare("UPDATE services SET status = 'operational', updated_at = NOW() WHERE id = :sid")
                ->execute([':sid' => $serviceId]);
        }
    }
}
