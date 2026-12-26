<?php
declare(strict_types=1);

namespace Tests\Feature;

use PDO;
use Tests\TestCase;

class QaFixesTest extends TestCase
{
    protected bool $useTransaction = false;

    public function testReconcileServiceStatusForceObservedOverridesOpenIncident(): void
    {
        require_once __DIR__ . '/../../config/service_status.php';

        $this->pdo->beginTransaction();
        try {
            // Tìm 1 dịch vụ đang có sự cố chưa resolved hoặc tạo sự cố tạm trong transaction
            $svcId = (int) $this->pdo->query('SELECT id FROM services ORDER BY id ASC LIMIT 1')->fetchColumn();
            $this->assertTrue($svcId > 0);

            $incStmt = $this->pdo->prepare(
                'INSERT INTO incidents (title, severity, status, started_at, created_by, created_at, updated_at)
                 VALUES ("QA Temp Incident", "critical", "investigating", NOW(), 1, NOW(), NOW())'
            );
            $incStmt->execute();
            $incId = (int) $this->pdo->lastInsertId();

            $linkStmt = $this->pdo->prepare('INSERT INTO incident_services (incident_id, service_id) VALUES (:iid, :sid)');
            $linkStmt->execute([':iid' => $incId, ':sid' => $svcId]);

            // Nếu forceObserved = false -> bị kẹt về major_outage
            reconcileServiceStatus($this->pdo, $svcId, 1, 'QA forced off', 'operational', false);
            $stAfterAuto = $this->pdo->query("SELECT status FROM services WHERE id = {$svcId}")->fetchColumn();
            $this->assertSame('major_outage', $stAfterAuto);

            // Nếu forceObserved = true (Admin chủ động đổi trên Dashboard) -> đổi được ngay lập tức
            $res = reconcileServiceStatus($this->pdo, $svcId, 1, 'Admin manual status update', 'operational', true);
            $this->assertTrue(is_array($res));
            $this->assertSame('operational', $res['new_status'] ?? null);

            $stAfterForced = $this->pdo->query("SELECT status FROM services WHERE id = {$svcId}")->fetchColumn();
            $this->assertSame('operational', $stAfterForced);
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testIncidentReportSupportsScreenshotAndNonWifiDefaultLocation(): void
    {
        require_once __DIR__ . '/../../config/incident_media.php';
        ensureIncidentReportScreenshotColumn($this->pdo);

        $lmsSvcId = (int) $this->pdo->query("SELECT id FROM services WHERE name NOT LIKE '%Wi-Fi%' AND name NOT LIKE '%Wifi%' LIMIT 1")->fetchColumn();
        $this->assertTrue($lmsSvcId > 0);

        // 1x1 PNG base64 hợp lệ
        $tinyPngDataUri = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=';

        $studentSession = [
            'admin_id'   => 8,
            'admin_name' => 'Sinh Viên QA',
            'admin_role' => 'student',
        ];

        $reportId = 0;
        try {
            $res = $this->callEndpoint('api/report_incident.php', [], [
                'reporter_name'   => 'Sinh Viên QA',
                'student_code'    => 'SVQA2026',
                'reporter_email'  => 'qa.student@ut.edu.vn',
                'location'        => '',
                'title'           => 'QA Test Screenshot & Non-WiFi Location',
                'description'     => 'Mô tả lỗi kèm ảnh chụp màn hình.',
                'service_id'      => $lmsSvcId,
                'severity'        => 'medium',
                'screenshot_data' => $tinyPngDataUri,
            ], $studentSession, 'POST');

            $this->assertTrue($res['is_json']);
            $this->assertSame(201, $res['http_code']);
            $reportId = (int) ($res['json']['report_id'] ?? 0);
            $this->assertTrue($reportId > 0);

            $rowStmt = $this->pdo->prepare('SELECT location, screenshot_data FROM incident_reports WHERE id = :id');
            $rowStmt->execute([':id' => $reportId]);
            $row = $rowStmt->fetch(PDO::FETCH_ASSOC);

            $this->assertSame('Hệ thống trực tuyến', $row['location'] ?? '');
            $this->assertStringContainsString('data:image/png;base64,', (string) ($row['screenshot_data'] ?? ''));

            // Admin GET queue cũng nhận được screenshot_data và has_screenshot=true
            $adminSession = [
                'admin_id'   => 1,
                'admin_name' => 'Admin User',
                'admin_role' => 'admin',
            ];
            $queueRes = $this->callEndpoint('api/incident_queue.php', [], [], $adminSession, 'GET');
            $this->assertTrue($queueRes['is_json']);
            $found = array_values(array_filter($queueRes['json']['incidents'] ?? [], fn($it) => (int) ($it['id'] ?? 0) === $reportId));
            $this->assertSame(1, count($found));
            $this->assertTrue((bool) ($found[0]['has_screenshot'] ?? false));
            $this->assertStringContainsString('data:image/png;base64,', (string) ($found[0]['screenshot_data'] ?? ''));

            // Admin POST đánh dấu resolved -> trả email_sent = true (log transport trong test env)
            $resolveRes = $this->callEndpoint('api/incident_queue.php', [], [
                'report_id'  => $reportId,
                'status'     => 'resolved',
                'admin_note' => 'Đã khắc phục xong qua QA test.',
            ], $adminSession, 'POST');
            $this->assertTrue($resolveRes['is_json']);
            $this->assertTrue((bool) ($resolveRes['json']['success'] ?? false));
            $this->assertTrue((bool) ($resolveRes['json']['email_sent'] ?? false));
        } finally {
            if ($reportId > 0) {
                $this->pdo->prepare('DELETE FROM incident_reports WHERE id = :id')->execute([':id' => $reportId]);
                $this->pdo->prepare('DELETE FROM activity_logs WHERE target_type = "incident_report" AND target_id = :id')->execute([':id' => $reportId]);
            }
        }
    }

    public function testResolvedAndPasswordIssuedEmailsAndHttpsBaseUrlDetection(): void
    {
        require_once __DIR__ . '/../../config/smtp_mailer.php';

        $origProto = $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? null;
        $origHost  = $_SERVER['HTTP_HOST'] ?? null;
        $origPort  = $_SERVER['SERVER_PORT'] ?? null;
        $origName  = $_SERVER['SCRIPT_NAME'] ?? null;
        $origUrl   = getenv('UTH_STATUS_BASE_URL');

        putenv('UTH_STATUS_BASE_URL=');
        putenv('UTH_MAIL_DISABLE_SMTP=1');
        putenv('UTH_MAIL_WEBHOOK_URL=');

        $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
        $_SERVER['HTTP_HOST']              = 'uth.up.railway.app';
        $_SERVER['SERVER_PORT']            = '8080';
        $_SERVER['SCRIPT_NAME']            = '/api/subscribe.php';

        try {
            $detected = detectAppBaseUrl();
            $this->assertSame('https://uth.up.railway.app', $detected);

            $resFifo = sendFifoResolvedEmail(
                'qa.sv@ut.edu.vn',
                'Nguyễn Văn QA',
                999,
                'Lỗi đăng nhập LMS',
                'LMS (Moodle)',
                'Đã reset phiên máy chủ.'
            );
            $this->assertTrue($resFifo['ok']);

            $resPass = sendAdminPasswordIssuedEmail(
                'qa.sv@ut.edu.vn',
                'Nguyễn Văn QA',
                'qa_sv_user',
                'NewPass#2026'
            );
            $this->assertTrue($resPass['ok']);
        } finally {
            if ($origProto === null) {
                unset($_SERVER['HTTP_X_FORWARDED_PROTO']);
            } else {
                $_SERVER['HTTP_X_FORWARDED_PROTO'] = $origProto;
            }
            if ($origHost === null) {
                unset($_SERVER['HTTP_HOST']);
            } else {
                $_SERVER['HTTP_HOST'] = $origHost;
            }
            if ($origPort === null) {
                unset($_SERVER['SERVER_PORT']);
            } else {
                $_SERVER['SERVER_PORT'] = $origPort;
            }
            if ($origName === null) {
                unset($_SERVER['SCRIPT_NAME']);
            } else {
                $_SERVER['SCRIPT_NAME'] = $origName;
            }
            putenv($origUrl === false ? 'UTH_STATUS_BASE_URL' : "UTH_STATUS_BASE_URL={$origUrl}");
        }
    }

    public function testPurgeExpiredStudentAccountsDeletesOnlyExpiredStudents(): void
    {
        require_once __DIR__ . '/../../config/account_expiry.php';
        ensureUsersExpiryColumn($this->pdo);

        $suffix = (string) time() . '_' . random_int(100, 999);
        $expiredUser = 'qa_expired_' . $suffix;
        $activeUser  = 'qa_active_' . $suffix;
        $hash = password_hash('TestPass@123', PASSWORD_DEFAULT);

        $this->pdo->beginTransaction();
        try {
            $ins = $this->pdo->prepare(
                'INSERT INTO users (username, full_name, email, password, role, status, expires_at, created_at)
                 VALUES (:u, :fn, :e, :p, "student", "active", :exp, NOW())'
            );
            $ins->execute([
                ':u'   => $expiredUser,
                ':fn'  => 'Expired Student',
                ':e'   => $expiredUser . '@ut.edu.vn',
                ':p'   => $hash,
                ':exp' => '2020-01-01 00:00:00',
            ]);
            $ins->execute([
                ':u'   => $activeUser,
                ':fn'  => 'Active Student',
                ':e'   => $activeUser . '@ut.edu.vn',
                ':p'   => $hash,
                ':exp' => date('Y-m-d H:i:s', strtotime('+6 years')),
            ]);

            $res = purgeExpiredStudentAccounts($this->pdo);
            $this->assertTrue(($res['deleted_count'] ?? 0) >= 1);
            $this->assertTrue(in_array($expiredUser, $res['usernames'] ?? [], true));

            $chkExpired = $this->pdo->prepare('SELECT COUNT(*) FROM users WHERE username = :u');
            $chkExpired->execute([':u' => $expiredUser]);
            $this->assertSame(0, (int) $chkExpired->fetchColumn());

            $chkActive = $this->pdo->prepare('SELECT COUNT(*) FROM users WHERE username = :u');
            $chkActive->execute([':u' => $activeUser]);
            $this->assertSame(1, (int) $chkActive->fetchColumn());
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function testAdminDashboardHidesLinksAndShowsMasterLockAndStudentExpiryUi(): void
    {
        $adminRes = $this->callEndpoint('admin/index.php', [], [], [
            'admin_id'   => 1,
            'admin_name' => 'Admin User',
            'admin_role' => 'admin',
        ], 'GET');

        $html = $adminRes['stdout'];
        $this->assertSame(200, $adminRes['http_code']);
        $this->assertFalse(str_contains($html, 'Địa chỉ Web &amp; Admin'), 'Sidebar Admin không còn link Địa chỉ Web & Admin');
        $this->assertStringContainsString('btnTopbarMasterLock', $html);
        $this->assertStringContainsString('Bảo trì', $html);
        $this->assertFalse(str_contains($html, 'Dọn TK hết hạn'), 'Không còn nút xóa thủ công tài khoản hết hạn 6 năm');
        $this->assertStringContainsString('Tự động xóa TK SV từ 6 năm', $html);
        $this->assertStringContainsString('max: 100,', $html);
        $this->assertFalse(str_contains($html, 'max: 100.2'), 'Trục Y biểu đồ Uptime không hiển thị 100.2%');
        $this->assertStringContainsString('Hạn sử dụng', $html);
        $this->assertStringContainsString('modalViewFifoDetail', $html);
        $this->assertStringContainsString('Xuất Excel', $html);
        $this->assertStringContainsString('adminMobileBottomNav', $html);
        $this->assertStringContainsString('manifest.json', $html);
    }

    public function testPwaAssetsAndStudentMobileBottomNavigationArePresent(): void
    {
        $root = dirname(__DIR__, 2);
        foreach ([
            'manifest.json',
            'sw.js',
            'offline.html',
            'favicon.ico',
            'assets/img/icons/icon-192.png',
            'assets/img/icons/icon-512.png',
            'assets/img/icons/icon-maskable-512.png',
            'assets/img/icons/apple-touch-icon.png',
        ] as $relPath) {
            $this->assertTrue(is_file($root . '/' . $relPath), "Thiếu tệp PWA: {$relPath}");
        }

        $manifest = json_decode((string) file_get_contents($root . '/manifest.json'), true);
        $this->assertTrue(is_array($manifest));
        $this->assertSame('standalone', $manifest['display'] ?? null);

        $stuRes = $this->callEndpoint('index.php', [], [], [
            'admin_id'   => 3,
            'admin_name' => 'Sinh viên Test',
            'admin_role' => 'student',
        ], 'GET');
        $stuHtml = $stuRes['stdout'];
        $this->assertSame(200, $stuRes['http_code']);
        $this->assertStringContainsString('uthMobileBottomNav', $stuHtml);
        $this->assertStringContainsString('uthPwaInstallBar', $stuHtml);
        $this->assertStringContainsString('manifest.json', $stuHtml);
        $this->assertStringContainsString('modalNotificationsCenter', $stuHtml);
        $this->assertStringContainsString('modalMyReports', $stuHtml);
        $this->assertStringContainsString('Báo cáo đã gửi', $stuHtml);

        $loginRes = $this->callEndpoint('admin/login.php', [], [], [], 'GET');
        $this->assertSame(200, $loginRes['http_code']);
        $this->assertStringContainsString('manifest.json', $loginRes['stdout']);
        $this->assertStringContainsString('Email sinh viên hoặc MSSV', $loginRes['stdout']);
        $this->assertFalse(str_contains($loginRes['stdout'], 'sinhvien, admin'));
    }

    public function testMyReportsAndNotificationsApiFlow(): void
    {
        $studentRow = $this->pdo->query("SELECT id, username, full_name, email FROM users WHERE role = 'student' ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $this->assertTrue(is_array($studentRow) && (int) ($studentRow['id'] ?? 0) > 0, 'Phải có ít nhất 1 tài khoản student để test my_reports.');

        $studentId       = (int) $studentRow['id'];
        $studentUsername = (string) $studentRow['username'];
        $studentName     = (string) ($studentRow['full_name'] ?: $studentUsername);
        $studentEmail    = (string) ($studentRow['email'] ?: ($studentUsername . '@ut.edu.vn'));

        $studentSession = [
            'admin_id'       => $studentId,
            'admin_name'     => $studentName,
            'admin_username' => $studentUsername,
            'admin_role'     => 'student',
        ];

        $tinyPngDataUri = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=';
        $reportId = 0;

        try {
            $createRes = $this->callEndpoint('api/report_incident.php', [], [
                'reporter_name'   => $studentName,
                'student_code'    => '',
                'reporter_email'  => $studentEmail,
                'location'        => '',
                'title'           => 'QA Test My Reports Flow',
                'description'     => 'Kiểm thử API xem lại báo cáo sự cố đã gửi của sinh viên.',
                'severity'        => 'high',
                'screenshot_data' => $tinyPngDataUri,
            ], $studentSession, 'POST');

            $this->assertSame(201, $createRes['http_code']);
            $reportId = (int) ($createRes['json']['report_id'] ?? 0);
            $this->assertTrue($reportId > 0);

            $myRes1 = $this->callEndpoint('api/my_reports.php', ['include_notifications' => '1'], [], $studentSession, 'GET');
            $this->assertSame(200, $myRes1['http_code']);
            $this->assertTrue((bool) ($myRes1['json']['success'] ?? false));
            $this->assertTrue((int) ($myRes1['json']['counts']['total'] ?? 0) >= 1);
            $this->assertTrue(is_array($myRes1['json']['notifications'] ?? null));

            $matched1 = array_values(array_filter($myRes1['json']['reports'] ?? [], fn($r) => (int) ($r['id'] ?? 0) === $reportId));
            $this->assertSame(1, count($matched1));
            $this->assertSame('Chờ xử lý', $matched1[0]['status_label'] ?? '');
            $this->assertTrue(str_starts_with((string) ($matched1[0]['fifo_rank'] ?? ''), '#'));
            $this->assertTrue((bool) ($matched1[0]['has_screenshot'] ?? false));

            $adminSession = [
                'admin_id'   => 1,
                'admin_name' => 'Admin User',
                'admin_role' => 'admin',
            ];
            $resolveRes = $this->callEndpoint('api/incident_queue.php', [], [
                'report_id'  => $reportId,
                'status'     => 'resolved',
                'admin_note' => 'Đã khắc phục kiểm thử my_reports.',
            ], $adminSession, 'POST');
            $this->assertTrue((bool) ($resolveRes['json']['success'] ?? false));

            $myRes2 = $this->callEndpoint('api/my_reports.php', ['include_notifications' => '1'], [], $studentSession, 'GET');
            $matched2 = array_values(array_filter($myRes2['json']['reports'] ?? [], fn($r) => (int) ($r['id'] ?? 0) === $reportId));
            $this->assertSame(1, count($matched2));
            $this->assertSame('resolved', $matched2[0]['status'] ?? '');
            $this->assertSame('Đã hoàn thành', $matched2[0]['status_label'] ?? '');
            $this->assertSame('Đã khắc phục kiểm thử my_reports.', $matched2[0]['admin_note'] ?? '');
        } finally {
            if ($reportId > 0) {
                $this->pdo->prepare('DELETE FROM incident_reports WHERE id = :id')->execute([':id' => $reportId]);
                $this->pdo->prepare('DELETE FROM activity_logs WHERE target_type = "incident_report" AND target_id = :id')->execute([':id' => $reportId]);
            }
        }
    }

    public function testAuditRound2RegressionFixes(): void
    {
        // 1. formatStudentExpiryInfo never outputs "12 tháng"
        $sixYearsExact = (new \DateTimeImmutable('today'))->modify('+6 years')->format('Y-m-d H:i:s');
        $sixYearsMinusDay = (new \DateTimeImmutable('today'))->modify('+6 years -1 day')->format('Y-m-d H:i:s');
        $infoExact = formatStudentExpiryInfo($sixYearsExact, 'student');
        $infoMinus = formatStudentExpiryInfo($sixYearsMinusDay, 'student');
        $this->assertFalse(str_contains($infoExact['sublabel'], '12 tháng'), 'Không được hiển thị 5 năm 12 tháng: ' . $infoExact['sublabel']);
        $this->assertFalse(str_contains($infoMinus['sublabel'], '12 tháng'), 'Không được hiển thị 5 năm 12 tháng: ' . $infoMinus['sublabel']);

        // 2. getClientIpAddress prefers valid public X-Forwarded-For over CGNAT proxy IP
        $origXff = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null;
        $origRemote = $_SERVER['REMOTE_ADDR'] ?? null;
        try {
            $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.10, 100.64.0.9';
            $_SERVER['REMOTE_ADDR'] = '100.64.0.9';
            $this->assertSame('203.0.113.10', getClientIpAddress());
        } finally {
            if ($origXff === null) unset($_SERVER['HTTP_X_FORWARDED_FOR']); else $_SERVER['HTTP_X_FORWARDED_FOR'] = $origXff;
            if ($origRemote === null) unset($_SERVER['REMOTE_ADDR']); else $_SERVER['REMOTE_ADDR'] = $origRemote;
        }

        // 3. Unified uptime analytics matches getSystemMetrics()
        $services = $this->pdo->query('SELECT s.id, s.name, s.status, s.icon, g.name AS group_name FROM services s LEFT JOIN service_groups g ON g.id = s.group_id ORDER BY s.sort_order ASC, s.id ASC')->fetchAll(PDO::FETCH_ASSOC);
        $analytics = computeServicesUptimeAnalytics($this->pdo, $services);
        $metrics = getSystemMetrics($this->pdo);
        $this->assertSame($metrics['avg_uptime_90d'], $analytics['system_avg_uptime']);
        $this->assertTrue($analytics['system_avg_uptime'] >= 0.0 && $analytics['system_avg_uptime'] <= 100.0);

        // 4. Security & UX checks in source files
        $root = dirname(__DIR__, 2);
        $adminSrc = (string) file_get_contents($root . '/admin/index.php');
        $this->assertStringContainsString('name="send_notifications" value="0"', $adminSrc);
        $this->assertFalse(str_contains($adminSrc, 'it_notify.php?key='), 'Không được lộ X-IT-Channel-Key qua URL');
        $this->assertStringContainsString('Email liên hệ gửi yêu cầu', $adminSrc);
        $this->assertStringContainsString('renderSafeAiMarkdown', $adminSrc);

        $itNotifySrc = (string) file_get_contents($root . '/it_notify.php');
        $this->assertStringContainsString('action="it_notify.php"', $itNotifySrc);
        $this->assertStringContainsString('type="password" id="itChannelKey"', $itNotifySrc);

        $loginSrc = (string) file_get_contents($root . '/admin/login.php');
        $this->assertStringContainsString('register_old_input', $loginSrc);
        $this->assertFalse(str_contains($loginSrc, 'gửi trực tiếp qua Gmail'), 'Không còn ghi nhầm Gmail');

        // 5. Admin AI Agent answers system status + FIFO pending count prompt
        $aiRes = $this->callEndpoint('api/ai_chat.php', [], [
            'message' => 'Thống kê trạng thái hệ thống và số báo cáo FIFO đang chờ',
        ], [
            'admin_id'       => 1,
            'admin_name'     => 'Admin User',
            'admin_username' => 'admin',
            'admin_role'     => 'admin',
        ], 'POST');
        $this->assertSame(200, $aiRes['http_code']);
        $this->assertTrue((bool) ($aiRes['json']['success'] ?? false));
        $this->assertStringContainsString('FIFO', (string) ($aiRes['json']['message'] ?? ''));
    }

    public function testStudentChangePasswordApiAndChatboxToggleFix(): void
    {
        $root = dirname(__DIR__, 2);

        // 1. Chatbox close button restores launcher pill on desktop
        $aiJs = (string) file_get_contents($root . '/assets/js/ai_chat.js');
        $this->assertStringContainsString("if (pill) pill.style.display = 'none';", $aiJs);
        $this->assertStringContainsString("if (pill) pill.style.display = '';", $aiJs);
        $this->assertStringContainsString('Trợ lý UTH', $aiJs);
        $this->assertFalse(str_contains($aiJs, 'Trợ lý AI UTH'), 'Không còn nhãn Trợ lý AI UTH trong ai_chat.js');

        $loginHtml = (string) file_get_contents($root . '/admin/login.php');
        $this->assertStringContainsString('auth-topbar-logo-box', $loginHtml);

        $adminSrc = (string) file_get_contents($root . '/admin/index.php');
        $this->assertStringContainsString('badge-role-admin">Admin<', $adminSrc);
        $this->assertStringContainsString('flex-nowrap', $adminSrc);
        $this->assertFalse(str_contains($adminSrc, 'Icon FontAwesome'), 'Đã ẩn trường Icon FontAwesome trong modal dịch vụ');
        $this->assertTrue((bool) preg_match('/id="modalEditService.*?<\/form>/s', $adminSrc, $editModal), 'Tìm thấy modal sửa dịch vụ');
        $this->assertFalse(str_contains($editModal[0], 'Thứ Tự Sắp Xếp'), 'Đã ẩn trường Thứ Tự Sắp Xếp trong modal sửa dịch vụ');
        $this->assertStringContainsString('type="hidden" name="icon"', $editModal[0]);
        $this->assertStringContainsString('type="hidden" name="sort_order"', $editModal[0]);
        $this->assertTrue((bool) preg_match('/id="modalAddService".*?<\/form>/s', $adminSrc, $addModal), 'Tìm thấy modal thêm dịch vụ');
        $this->assertFalse(str_contains($addModal[0], 'Thứ tự sắp xếp'), 'Đã ẩn trường Thứ tự sắp xếp trong modal thêm dịch vụ');
        $this->assertStringContainsString('type="hidden" name="icon" value="fa-server"', $addModal[0]);
        $this->assertStringContainsString('type="hidden" name="sort_order"', $addModal[0]);

        // 2. Student page renders change password modal & localized Vietnamese labels
        $stuRes = $this->callEndpoint('index.php', [], [], [
            'admin_id'   => 8,
            'admin_name' => 'Sinh Viên QA',
            'admin_role' => 'student',
        ], 'GET');
        $stuHtml = $stuRes['stdout'];
        $this->assertStringContainsString('openChangePasswordModal', $stuHtml);
        $this->assertStringContainsString('modalChangePassword', $stuHtml);
        foreach (['User Incident Reporting', 'Sinh viên (Student)', 'Datadog Component Matrix', 'Submit Triage'] as $removed) {
            $this->assertFalse(str_contains($stuHtml, $removed), "Trang sinh viên không còn chuỗi tiếng Anh: {$removed}");
        }

        // 3. api/change_password.php validation & success flow with temp student account
        $suffix = bin2hex(random_bytes(4));
        $tmpUser = 'qa_cp_' . $suffix;
        $origPass = 'OldPass@123';
        $newPass  = 'NewPass@456';
        $ins = $this->pdo->prepare(
            'INSERT INTO users (username, full_name, email, password, role, status, created_at)
             VALUES (:u, :fn, :e, :p, "student", "active", NOW())'
        );
        $ins->execute([
            ':u'  => $tmpUser,
            ':fn' => 'QA Change Password',
            ':e'  => $tmpUser . '@ut.edu.vn',
            ':p'  => password_hash($origPass, PASSWORD_DEFAULT),
        ]);
        $tmpId = (int) $this->pdo->lastInsertId();
        $sess = [
            'admin_id'       => $tmpId,
            'admin_name'     => 'QA Change Password',
            'admin_username' => $tmpUser,
            'admin_role'     => 'student',
        ];

        try {
            $wrongRes = $this->callEndpoint('api/change_password.php', [], [
                'current_password' => 'WrongPass@0',
                'new_password'     => $newPass,
                'confirm_password' => $newPass,
            ], $sess, 'POST');
            $this->assertSame(422, $wrongRes['http_code']);
            $this->assertFalse((bool) ($wrongRes['json']['success'] ?? true));

            $mismatchRes = $this->callEndpoint('api/change_password.php', [], [
                'current_password' => $origPass,
                'new_password'     => $newPass,
                'confirm_password' => 'Mismatch@789',
            ], $sess, 'POST');
            $this->assertSame(422, $mismatchRes['http_code']);

            $sameRes = $this->callEndpoint('api/change_password.php', [], [
                'current_password' => $origPass,
                'new_password'     => $origPass,
                'confirm_password' => $origPass,
            ], $sess, 'POST');
            $this->assertSame(422, $sameRes['http_code']);

            $okRes = $this->callEndpoint('api/change_password.php', [], [
                'current_password' => $origPass,
                'new_password'     => $newPass,
                'confirm_password' => $newPass,
            ], $sess, 'POST');
            $this->assertSame(200, $okRes['http_code']);
            $this->assertTrue((bool) ($okRes['json']['success'] ?? false));

            $hashStmt = $this->pdo->prepare('SELECT password FROM users WHERE id = :id');
            $hashStmt->execute([':id' => $tmpId]);
            $storedHash = (string) $hashStmt->fetchColumn();
            $this->assertTrue(password_verify($newPass, $storedHash));
        } finally {
            $this->pdo->prepare('DELETE FROM activity_logs WHERE user_id = :id')->execute([':id' => $tmpId]);
            $this->pdo->prepare('DELETE FROM users WHERE id = :id')->execute([':id' => $tmpId]);
        }
    }

    public function testWebhookBoxHiddenBadgesVietnameseAndGeminiModelsUpgraded(): void
    {
        require_once __DIR__ . '/../../config/ai_config.php';

        $root = dirname(__DIR__, 2);
        $adminSrc = (string) file_get_contents($root . '/admin/index.php');
        $this->assertStringContainsString('id="itWebhookConfigBox"', $adminSrc);
        $this->assertStringContainsString('d-none" id="itWebhookConfigBox"', $adminSrc);
        $this->assertFalse(str_contains($adminSrc, 'strtoupper($inc[\'severity\'])'), 'Không còn hiển thị nhãn mức độ tiếng Anh in hoa');
        $this->assertFalse(str_contains($adminSrc, '<?= $inc[\'status\'] ?>'), 'Không còn hiển thị nhãn trạng thái sự cố tiếng Anh thô');
        $this->assertFalse(str_contains($adminSrc, 'text-uppercase"><?= htmlspecialchars($u[\'status\']) ?>'), 'Không còn hiển thị nhãn timeline tiếng Anh thô');

        $appJs = (string) file_get_contents($root . '/assets/js/app.js');
        $this->assertStringContainsString('formatIncidentStatusVi', $appJs);
        $this->assertStringContainsString('formatIncidentSeverityVi', $appJs);

        $models = getAllowedGeminiModels();
        $this->assertTrue(in_array('gemini-3.5-flash-lite', $models, true));
        $this->assertTrue(in_array('gemini-3.8-flash', $models, true));

        $origEnv = getenv('GEMINI_API_KEY');
        try {
            putenv('GEMINI_API_KEY=test-env-key-123');
            $settings = loadAiSettings();
            $this->assertSame('test-env-key-123', $settings['gemini_api_key']);
            $this->assertSame('gemini-3.5-flash-lite', $settings['gemini_model']);
        } finally {
            putenv($origEnv === false ? 'GEMINI_API_KEY' : "GEMINI_API_KEY={$origEnv}");
        }
    }

    public function testRememberMeAccountAutofillAndProxySecureCookie(): void
    {
        $res = $this->callEndpoint('admin/login.php', [], [], []);
        $html = $res['stdout'];

        $this->assertStringContainsString('uth_status_remember_account', $html);
        $this->assertStringContainsString('id="remember_me"', $html);
        $this->assertFalse(
            str_contains($html, "localStorage.setItem('uth_status_remember_password"),
            'Không được lưu mật khẩu thô vào localStorage'
        );
        $this->assertFalse(
            str_contains($html, 'localStorage.setItem(REMEMBER_ACCOUNT_KEY, password'),
            'Không được lưu giá trị ô mật khẩu vào localStorage'
        );

        $root = dirname(__DIR__, 2);
        $loginSrc = (string) file_get_contents($root . '/admin/login.php');
        $logoutSrc = (string) file_get_contents($root . '/admin/logout.php');
        $this->assertStringContainsString('function isHttpsRequest(): bool', $loginSrc);
        $this->assertStringContainsString('HTTP_X_FORWARDED_PROTO', $loginSrc);
        $this->assertStringContainsString('isHttpsRequest()', $loginSrc);
        $this->assertStringContainsString('HTTP_X_FORWARDED_PROTO', $logoutSrc);
        $this->assertStringContainsString("'secure'   => \$isSecure", $logoutSrc);
    }

    public function testStudentDropdownTrimmedAndSubscribeLockedToOwnEmail(): void
    {
        $studentRow = $this->pdo->query(
            "SELECT id, username, full_name, email
             FROM users
             WHERE role = 'student' AND status = 'active' AND email IS NOT NULL AND email != ''
             ORDER BY id ASC LIMIT 1"
        )->fetch(PDO::FETCH_ASSOC);
        $this->assertTrue(is_array($studentRow) && !empty($studentRow['email']), 'Cần ít nhất 1 tài khoản student có email.');

        $stuId    = (int) $studentRow['id'];
        $stuEmail = trim((string) $studentRow['email']);
        $sess = [
            'admin_id'       => $stuId,
            'admin_name'     => (string) ($studentRow['full_name'] ?: $studentRow['username']),
            'admin_username' => (string) $studentRow['username'],
            'admin_role'     => 'student',
        ];

        // 1. Kiểm tra dropdown avatar trên index.php chỉ giữ Thông báo, Đổi mật khẩu, Đăng xuất
        $html = $this->callEndpoint('index.php', [], [], $sess, 'GET')['stdout'];
        $this->assertTrue((bool) preg_match('/<ul class="dropdown-menu dropdown-menu-end[\s\S]*?<\/ul>/', $html, $m), 'Phải tìm thấy dropdown menu avatar.');
        $dropdownHtml = $m[0];
        $this->assertStringContainsString('openNotificationsModal()', $dropdownHtml);
        $this->assertStringContainsString('openChangePasswordModal()', $dropdownHtml);
        $this->assertStringContainsString('admin/logout.php', $dropdownHtml);
        $this->assertFalse(str_contains($dropdownHtml, 'openMyReportsModal()'), 'Không còn nút Báo cáo đã gửi trong dropdown avatar');
        $this->assertFalse(str_contains($dropdownHtml, 'openDownloadAppModal()'), 'Không còn nút Tải ứng dụng trong dropdown avatar');
        $this->assertFalse(str_contains($dropdownHtml, 'openSubscribeModal()'), 'Không còn nút Đăng ký nhận thông báo trong dropdown avatar');

        // 2. Ô email đăng ký nhận thông báo được điền sẵn và readonly đúng bằng email tài khoản
        $this->assertTrue((bool) preg_match('/<input[^>]*id="subEndpoint"[^>]*>/', $html, $im), 'Phải có ô #subEndpoint');
        $this->assertStringContainsString('value="' . htmlspecialchars($stuEmail, ENT_QUOTES, 'UTF-8') . '"', $im[0]);
        $this->assertStringContainsString('readonly', $im[0]);

        // 3. API subscribe.php chặn đăng ký email người khác (403) và cho phép đăng ký email chính mình (200)
        $origSub = $this->pdo->prepare('SELECT id FROM subscriptions WHERE endpoint = :ep LIMIT 1');
        $origSub->execute([':ep' => $stuEmail]);
        $existedBefore = (bool) $origSub->fetchColumn();

        $origDisable = getenv('UTH_MAIL_DISABLE_SMTP');
        putenv('UTH_MAIL_DISABLE_SMTP=1');
        try {
            $otherRes = $this->callEndpoint('api/subscribe.php', [], [
                'type'     => 'email',
                'endpoint' => 'someone.else.qa@ut.edu.vn',
            ], $sess, 'POST');
            $this->assertSame(403, $otherRes['http_code']);
            $this->assertStringContainsString('email của chính tài khoản', (string) ($otherRes['json']['error'] ?? ''));

            $ownRes = $this->callEndpoint('api/subscribe.php', [], [
                'type'     => 'email',
                'endpoint' => $stuEmail,
            ], $sess, 'POST');
            $this->assertSame(200, $ownRes['http_code']);
            $this->assertTrue((bool) ($ownRes['json']['success'] ?? false));
            $this->assertFalse(isset($ownRes['json']['verification_url']), 'Email subscribe không được trả trực tiếp verification_url ra trình duyệt.');
            $this->assertTrue((bool) ($ownRes['json']['requires_email_confirmation'] ?? false));

            if (!$existedBefore) {
                $subRowStmt = $this->pdo->prepare('SELECT token, verified FROM subscriptions WHERE endpoint = :ep LIMIT 1');
                $subRowStmt->execute([':ep' => $stuEmail]);
                $subRow = $subRowStmt->fetch(PDO::FETCH_ASSOC);
                $this->assertTrue(is_array($subRow));
                $this->assertSame(0, (int) $subRow['verified'], 'Đăng ký mới qua email phải chờ sinh viên bấm xác nhận trong email.');
                $tok = (string) ($subRow['token'] ?? '');
                $this->assertSame(64, strlen($tok));

                $verifyRes = $this->callEndpoint('verify.php', ['token' => $tok, 'format' => 'json'], [], [], 'GET');
                $this->assertSame(200, $verifyRes['http_code']);
                $this->assertSame('success', (string) ($verifyRes['json']['status'] ?? ''));

                $subRowStmt->execute([':ep' => $stuEmail]);
                $this->assertSame(1, (int) ($subRowStmt->fetch(PDO::FETCH_ASSOC)['verified'] ?? 0), 'Sau khi bấm nút xác nhận trong email, trạng thái verified phải là 1.');
            }

            $appJs = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/js/app.js');
            $this->assertFalse(str_contains($appJs, 'Xác nhận Email ngay (Liên kết kích hoạt)'), 'Không còn nút kích hoạt trực tiếp trong modal đăng ký email.');
        } finally {
            putenv($origDisable === false ? 'UTH_MAIL_DISABLE_SMTP' : "UTH_MAIL_DISABLE_SMTP={$origDisable}");
            if (!$existedBefore) {
                $this->pdo->prepare('DELETE FROM subscriptions WHERE endpoint = :ep')->execute([':ep' => $stuEmail]);
                $this->pdo->prepare('DELETE FROM activity_logs WHERE action = "verify_email" AND details LIKE :pat')
                    ->execute([':pat' => '%' . $stuEmail . '%']);
            }
            $this->pdo->prepare('DELETE FROM activity_logs WHERE action = "subscribe" AND user_id = :uid AND details LIKE :pat')
                ->execute([':uid' => $stuId, ':pat' => '%' . $stuEmail . '%']);
        }
    }

    public function testStrongPasswordPolicyAndChecklistUi(): void
    {
        require_once dirname(__DIR__, 2) . '/config/password_policy.php';

        foreach (['123456', 'abcdefgh', 'Abcdefgh', 'Abcdef12', 'Abc@ 123'] as $weak) {
            $res = validateStrongPassword($weak);
            $this->assertFalse($res['ok'], "Mật khẩu yếu '{$weak}' phải bị từ chối.");
            $this->assertNotNull($res['error']);
        }

        $strongRes = validateStrongPassword('Student@123');
        $this->assertTrue($strongRes['ok'], 'Mật khẩu mạnh Student@123 phải hợp lệ.');
        $this->assertNull($strongRes['error']);

        $loginSrc = (string) file_get_contents(dirname(__DIR__, 2) . '/admin/login.php');
        $this->assertStringContainsString('id="regPasswordRules"', $loginSrc);
        $this->assertStringContainsString('validateStrongPassword', $loginSrc);
    }

    public function testPdfUpgradesSmartAiLockedReportFieldsQuickReplyAndRemovedModalSubscribe(): void
    {
        $root = dirname(__DIR__, 2);

        // 1. Kiểm tra đã bỏ nút "Nhận thông báo dịch vụ" trong modal chi tiết dịch vụ & modal thông báo
        $appJs = (string) file_get_contents($root . '/assets/js/app.js');
        $this->assertFalse(str_contains($appJs, 'Nhận thông báo dịch vụ'), 'Đã bỏ nút Nhận thông báo dịch vụ trong #modalServiceDetail');
        $this->assertFalse(str_contains($appJs, 'Đăng ký nhận tin'), 'Đã bỏ nút Đăng ký nhận tin trong #modalServiceDetail (admin)');

        // 2. Lấy tài khoản sinh viên thật trong DB
        $stuRow = $this->pdo->query(
            "SELECT id, username, full_name, email
             FROM users
             WHERE role = 'student' AND status = 'active' AND email IS NOT NULL AND email != ''
             ORDER BY id ASC LIMIT 1"
        )->fetch(PDO::FETCH_ASSOC);
        $this->assertTrue(is_array($stuRow) && !empty($stuRow['email']));

        $stuSess = [
            'admin_id'       => (int) $stuRow['id'],
            'admin_name'     => (string) ($stuRow['full_name'] ?: $stuRow['username']),
            'admin_username' => (string) $stuRow['username'],
            'admin_role'     => 'student',
        ];

        // 3. Form báo cáo sự cố khóa chặt 3 ô họ tên, email, MSSV
        $stuHtml = $this->callEndpoint('index.php', [], [], $stuSess, 'GET')['stdout'];
        foreach (['repName', 'repEmail', 'repStudentCode'] as $fid) {
            $this->assertTrue((bool) preg_match('/<input[^>]*id="' . $fid . '"[^>]*>/', $stuHtml, $fm), "Tìm thấy ô #{$fid}");
            $this->assertStringContainsString('readonly', $fm[0], "Ô #{$fid} phải bị khóa readonly với sinh viên.");
        }
        $this->assertFalse(str_contains($stuHtml, 'Đăng ký nhận Email'), 'Đã bỏ nút Đăng ký nhận Email thừa trong modal thông báo.');

        // 4. API report_incident.php ép dùng định danh tài khoản sinh viên từ DB dù client gửi giả mạo
        $reportId = 0;
        $origDisable = getenv('UTH_MAIL_DISABLE_SMTP');
        putenv('UTH_MAIL_DISABLE_SMTP=1');
        try {
            $repRes = $this->callEndpoint('api/report_incident.php', [], [
                'reporter_name'  => 'Tên Giả Mạo',
                'student_code'   => 'FAKE999999',
                'reporter_email' => 'fake.spoof@ut.edu.vn',
                'title'          => 'QA PDF Test Khóa Định Danh & Phản Hồi Nhanh',
                'description'    => 'Em không vào được LMS.',
                'severity'       => 'medium',
            ], $stuSess, 'POST');
            $this->assertSame(201, $repRes['http_code']);
            $reportId = (int) ($repRes['json']['report_id'] ?? 0);
            $this->assertTrue($reportId > 0);

            $rowStmt = $this->pdo->prepare('SELECT reporter_name, student_code, reporter_email FROM incident_reports WHERE id = :id');
            $rowStmt->execute([':id' => $reportId]);
            $repDb = $rowStmt->fetch(PDO::FETCH_ASSOC);
            $this->assertSame((string) ($stuRow['full_name'] ?: $stuRow['username']), (string) ($repDb['reporter_name'] ?? ''));
            $this->assertSame((string) $stuRow['username'], (string) ($repDb['student_code'] ?? ''));
            $this->assertSame((string) $stuRow['email'], (string) ($repDb['reporter_email'] ?? ''));

            // 5. Admin gửi phản hồi nhanh qua API (không công bố sự cố hệ thống) -> lưu admin_note & gửi email
            $adminSess = ['admin_id' => 1, 'admin_name' => 'Admin', 'admin_username' => 'admin', 'admin_role' => 'admin'];
            $qrRes = $this->callEndpoint('api/incident_queue.php', [], [
                'report_id'   => $reportId,
                'status'      => 'resolved',
                'admin_note'  => 'Hệ thống bình thường, bạn xóa cache trình duyệt rồi thử lại nhé.',
                'quick_reply' => 1,
            ], $adminSess, 'POST');
            $this->assertSame(200, $qrRes['http_code']);
            $this->assertTrue((bool) ($qrRes['json']['success'] ?? false));
            $this->assertTrue((bool) ($qrRes['json']['email_sent'] ?? false));

            // Sinh viên thấy phản hồi trong api/my_reports.php
            $myRes = $this->callEndpoint('api/my_reports.php', ['include_notifications' => '1'], [], $stuSess, 'GET');
            $this->assertSame(200, $myRes['http_code']);
            $matched = array_values(array_filter($myRes['json']['reports'] ?? [], fn($r) => (int) ($r['id'] ?? 0) === $reportId));
            $this->assertSame(1, count($matched));
            $this->assertStringContainsString('xóa cache trình duyệt', (string) ($matched[0]['admin_note'] ?? ''));

            // 6. Admin AI Agent đề xuất thẻ xác nhận cho lệnh phản hồi nhanh
            $aiQr = $this->callEndpoint('api/ai_chat.php', [], [
                'message' => "Phản hồi nhanh báo cáo #{$reportId} là lỗi do mạng cá nhân",
            ], $adminSess, 'POST');
            $this->assertSame(200, $aiQr['http_code']);
            $this->assertTrue((bool) ($aiQr['json']['success'] ?? false));
            $this->assertSame('quick_reply_fifo_report', (string) ($aiQr['json']['pending_confirmation']['tool'] ?? ''));

            // 7. Trợ lý UTH hội thoại tự nhiên (không trả thông báo cứng nhắc cũ)
            $aiGreet = $this->callEndpoint('api/ai_chat.php', [], ['message' => 'Chào bạn'], $stuSess, 'POST');
            $this->assertSame(200, $aiGreet['http_code']);
            $this->assertStringContainsString('Chào', (string) ($aiGreet['json']['message'] ?? ''));
            $this->assertFalse(str_contains((string) ($aiGreet['json']['message'] ?? ''), 'Mình là Trợ lý Ảo UTH STATUS.'));

            $aiTrouble = $this->callEndpoint('api/ai_chat.php', [], ['message' => 'Mình không vào được LMS'], $stuSess, 'POST');
            $this->assertSame(200, $aiTrouble['http_code']);
            $this->assertStringContainsString('LMS', (string) ($aiTrouble['json']['message'] ?? ''));

            $aiNotif = $this->callEndpoint('api/ai_chat.php', [], ['message' => 'Thông báo mới nhất của tôi'], $stuSess, 'POST');
            $this->assertSame(200, $aiNotif['http_code']);
            $this->assertStringContainsString('THÔNG BÁO MỚI NHẤT', (string) ($aiNotif['json']['message'] ?? ''));

            // 8. Admin Dashboard có modal Phản hồi nhanh
            $adminSrc = (string) file_get_contents($root . '/admin/index.php');
            $this->assertStringContainsString('id="modalQuickReplyFifo"', $adminSrc);
            $this->assertStringContainsString("case 'quick_reply_fifo_incident':", $adminSrc);

            // 9. Gemini function declarations không chứa properties rỗng (tránh lỗi HTTP 400 của Gemini v1beta)
            require_once $root . '/config/ai_agent.php';
            $decls = buildGeminiFunctionDeclarations('admin');
            $paramlessChecked = [];
            foreach ($decls as $decl) {
                if (in_array($decl['name'], ['check_my_reports', 'get_system_health_report', 'get_my_notifications', 'list_it_announcements'], true)) {
                    $this->assertFalse(isset($decl['parameters']), "Tool không tham số {$decl['name']} không được gửi parameters rỗng cho Gemini v1beta.");
                    $paramlessChecked[] = $decl['name'];
                }
            }
            $this->assertSame(4, count($paramlessChecked));

            // 10. assets/js/admin.js dùng đúng selector #adminTabsContent và lắng nghe hashchange
            $adminJs = (string) file_get_contents($root . '/assets/js/admin.js');
            $this->assertStringContainsString('#adminTabsContent > .tab-pane', $adminJs);
            $this->assertStringContainsString("addEventListener('hashchange'", $adminJs);
        } finally {
            putenv($origDisable === false ? 'UTH_MAIL_DISABLE_SMTP' : "UTH_MAIL_DISABLE_SMTP={$origDisable}");
            if ($reportId > 0) {
                $this->pdo->prepare('DELETE FROM incident_reports WHERE id = :id')->execute([':id' => $reportId]);
                $this->pdo->prepare('DELETE FROM activity_logs WHERE target_type = "incident_report" AND target_id = :id')->execute([':id' => $reportId]);
            }
        }
    }

    public function testManualResetWordingAutoScrollServiceSubtitleAndReportBanner(): void
    {
        $root = dirname(__DIR__, 2);

        $loginSrc = (string) file_get_contents($root . '/admin/login.php');
        $this->assertStringContainsString('Không vào được Email nhận OTP? Nhờ Quản trị viên cấp lại mật khẩu', $loginSrc);
        $this->assertStringContainsString('Quản trị viên sẽ đối chiếu thông tin và cấp mật khẩu mới', $loginSrc);
        $this->assertStringContainsString('Gửi Yêu Cầu Quản Trị Viên Cấp Lại Mật Khẩu', $loginSrc);
        $this->assertFalse(str_contains($loginSrc, 'Nhờ CNTT cấp lại mật khẩu'), 'Đã đổi Nhờ CNTT sang Nhờ Quản trị viên');
        $this->assertFalse(str_contains($loginSrc, 'Gửi Yêu Cầu CNTT Cấp Lại Mật Khẩu'), 'Đã đổi nút gửi yêu cầu sang Quản Trị Viên');
        $this->assertStringContainsString('shown.bs.collapse', $loginSrc);
        $this->assertStringContainsString('scrollToManualReset', $loginSrc);

        $appJs = (string) file_get_contents($root . '/assets/js/app.js');
        $this->assertStringContainsString('<div class="text-secondary mt-1 lh-sm">${escHtml(svc.description)}</div>', $appJs);
        $this->assertFalse(str_contains($appJs, '<span class="mx-1 text-muted">&bull;</span><span class="text-secondary">${escHtml(svc.description)}</span>'), 'Mô tả dịch vụ đã được xuống dòng dưới nhãn nhóm');

        $indexSrc = (string) file_get_contents($root . '/index.php');
        $this->assertStringContainsString('Phía nhà trường sẽ', $indexSrc);
        $this->assertFalse(str_contains($indexSrc, 'Đội ngũ IT Trung tâm CNTT'), 'Đã đổi Đội ngũ IT Trung tâm CNTT sang Phía nhà trường');
    }

    public function testReportModalAutoGrowTextareaAndMultipleScreenshots(): void
    {
        require_once __DIR__ . '/../../config/incident_media.php';
        ensureIncidentReportScreenshotColumn($this->pdo);

        $root = dirname(__DIR__, 2);
        $indexSrc = (string) file_get_contents($root . '/index.php');
        $this->assertStringContainsString('resize: none; overflow-y: hidden;', $indexSrc);
        $this->assertStringContainsString('id="repScreenshot" class="form-control form-control-sm" accept="image/png,image/jpeg,image/webp,image/gif" multiple', $indexSrc);

        $appJs = (string) file_get_contents($root . '/assets/js/app.js');
        $this->assertStringContainsString('function autoGrowTextarea(', $appJs);
        $this->assertStringContainsString('const MAX_REPORT_SCREENSHOTS = 5;', $appJs);

        $tinyPng = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=';

        // 1. Helpers unit checks
        $this->assertSame([], decodeIncidentScreenshotsFromStorage(null));
        $this->assertSame(1, count(decodeIncidentScreenshotsFromStorage(encodeIncidentScreenshotsForStorage([$tinyPng]))));
        $encoded3 = encodeIncidentScreenshotsForStorage([$tinyPng, $tinyPng, $tinyPng]);
        $this->assertTrue(is_string($encoded3) && str_starts_with($encoded3, '['));
        $this->assertSame(3, count(decodeIncidentScreenshotsFromStorage($encoded3)));
        $this->assertSame(5, count(sanitizeIncidentScreenshots(array_fill(0, 7, $tinyPng))));

        // 2. API rejects > 5 images (HTTP 422) and accepts 3 images (HTTP 201)
        $stuRow = $this->pdo->query(
            "SELECT id, username, full_name, email FROM users WHERE role = 'student' AND status = 'active' AND email IS NOT NULL AND email != '' ORDER BY id ASC LIMIT 1"
        )->fetch(PDO::FETCH_ASSOC);
        $this->assertTrue(is_array($stuRow));
        $stuSess = [
            'admin_id'       => (int) $stuRow['id'],
            'admin_name'     => (string) ($stuRow['full_name'] ?: $stuRow['username']),
            'admin_username' => (string) $stuRow['username'],
            'admin_role'     => 'student',
        ];

        $tooManyRes = $this->callEndpoint('api/report_incident.php', [], [
            'reporter_name'  => 'SV',
            'reporter_email' => (string) $stuRow['email'],
            'title'          => 'QA Too Many Screenshots',
            'description'    => 'Test vượt quá giới hạn 5 ảnh.',
            'screenshots'    => array_fill(0, 6, $tinyPng),
        ], $stuSess, 'POST');
        $this->assertSame(422, $tooManyRes['http_code']);

        $reportId = 0;
        try {
            $okRes = $this->callEndpoint('api/report_incident.php', [], [
                'reporter_name'  => 'SV',
                'reporter_email' => (string) $stuRow['email'],
                'title'          => 'QA Multi Screenshot Report',
                'description'    => "Dòng 1\nDòng 2\nDòng 3",
                'screenshots'    => [$tinyPng, $tinyPng, $tinyPng],
            ], $stuSess, 'POST');
            $this->assertSame(201, $okRes['http_code']);
            $this->assertSame(3, (int) ($okRes['json']['screenshot_count'] ?? 0));
            $reportId = (int) ($okRes['json']['report_id'] ?? 0);
            $this->assertTrue($reportId > 0);

            $adminSess = ['admin_id' => 1, 'admin_name' => 'Admin', 'admin_role' => 'admin'];
            $queueRes = $this->callEndpoint('api/incident_queue.php', [], [], $adminSess, 'GET');
            $foundQ = array_values(array_filter($queueRes['json']['incidents'] ?? [], fn($it) => (int) ($it['id'] ?? 0) === $reportId));
            $this->assertSame(1, count($foundQ));
            $this->assertSame(3, (int) ($foundQ[0]['screenshot_count'] ?? 0));
            $this->assertSame(3, count($foundQ[0]['screenshots'] ?? []));

            $myRes = $this->callEndpoint('api/my_reports.php', [], [], $stuSess, 'GET');
            $foundM = array_values(array_filter($myRes['json']['reports'] ?? [], fn($it) => (int) ($it['id'] ?? 0) === $reportId));
            $this->assertSame(1, count($foundM));
            $this->assertSame(3, (int) ($foundM[0]['screenshot_count'] ?? 0));
            $this->assertSame(3, count($foundM[0]['screenshots'] ?? []));
        } finally {
            if ($reportId > 0) {
                $this->pdo->prepare('DELETE FROM incident_reports WHERE id = :id')->execute([':id' => $reportId]);
                $this->pdo->prepare('DELETE FROM activity_logs WHERE target_type = "incident_report" AND target_id = :id')->execute([':id' => $reportId]);
            }
        }
    }

    public function testScheduledMaintenanceAutoStartsCompletesRestoresServicesAndUnlocks(): void
    {
        require_once __DIR__ . '/../../config/service_status.php';
        require_once __DIR__ . '/../../config/maintenance_lock.php';

        $prevLockRow = $this->pdo->query(
            "SELECT setting_value, updated_by, updated_at FROM site_settings WHERE setting_key = '" . SITE_MAINTENANCE_LOCK_KEY . "' LIMIT 1"
        )->fetch(PDO::FETCH_ASSOC);

        $svc1Id = 0;
        $svc2Id = 0;
        $maintStartId = 0;
        $maintExpId = 0;
        $maintIncId = 0;
        $incId = 0;

        try {
            // Tạo 2 dịch vụ test riêng biệt để không ảnh hưởng dữ liệu mẫu
            $this->pdo->prepare(
                'INSERT INTO services (group_id, name, description, icon, status, sort_order, created_at, updated_at)
                 VALUES (1, "QA AutoMaint Svc 1", "Test", "fa-server", "operational", 240, NOW(), NOW())'
            )->execute();
            $svc1Id = (int) $this->pdo->lastInsertId();

            $this->pdo->prepare(
                'INSERT INTO services (group_id, name, description, icon, status, sort_order, created_at, updated_at)
                 VALUES (1, "QA AutoMaint Svc 2", "Test", "fa-server", "maintenance", 241, NOW(), NOW())'
            )->execute();
            $svc2Id = (int) $this->pdo->lastInsertId();

            // 1. Lịch scheduled đã tới giờ bắt đầu, chưa hết hạn -> tự chuyển in_progress & dịch vụ -> maintenance
            $this->pdo->prepare(
                'INSERT INTO maintenances (title, description, status, scheduled_at, expected_end, created_by, created_at, updated_at)
                 VALUES ("QA Due Start Maint", "Test", "scheduled", :sa, :ee, 1, NOW(), NOW())'
            )->execute([
                ':sa' => date('Y-m-d H:i:s', time() - 600),
                ':ee' => date('Y-m-d H:i:s', time() + 3600),
            ]);
            $maintStartId = (int) $this->pdo->lastInsertId();
            $this->pdo->prepare('INSERT INTO maintenance_services (maintenance_id, service_id) VALUES (:m, :s)')
                ->execute([':m' => $maintStartId, ':s' => $svc1Id]);

            // 2. Lịch in_progress đã hết thời gian -> tự chuyển completed, khôi phục dịch vụ về operational & gỡ khóa gắn kèm
            $this->pdo->prepare(
                'INSERT INTO maintenances (title, description, status, scheduled_at, expected_end, created_by, created_at, updated_at)
                 VALUES ("QA Expired Maint", "Test", "in_progress", :sa, :ee, 1, NOW(), NOW())'
            )->execute([
                ':sa' => date('Y-m-d H:i:s', time() - 7200),
                ':ee' => date('Y-m-d H:i:s', time() - 60),
            ]);
            $maintExpId = (int) $this->pdo->lastInsertId();
            $this->pdo->prepare('INSERT INTO maintenance_services (maintenance_id, service_id) VALUES (:m, :s)')
                ->execute([':m' => $maintExpId, ':s' => $svc2Id]);

            saveMaintenanceLockSettings($this->pdo, [
                'manual_lock'     => true,
                'scheduled_start' => date('Y-m-d H:i:s', time() - 7200),
                'scheduled_end'   => date('Y-m-d H:i:s', time() - 60),
                'custom_message'  => 'Khóa cổng tự mở khi hết giờ',
            ], 1);

            $syncRes = syncScheduledMaintenanceStatuses($this->pdo);
            $this->assertTrue($syncRes['started'] >= 1, 'Phải tự động bắt đầu lịch dịch vụ đã tới giờ.');
            $this->assertTrue($syncRes['completed'] >= 1, 'Phải tự động hoàn tất lịch dịch vụ đã hết thời gian.');
            $this->assertTrue($syncRes['unlocked'], 'Phải tự động mở khóa riêng cổng UTH STATUS khi scheduled_end hết hạn.');

            $this->assertSame('in_progress', (string) $this->pdo->query("SELECT status FROM maintenances WHERE id = {$maintStartId}")->fetchColumn());
            $this->assertSame('maintenance', (string) $this->pdo->query("SELECT status FROM services WHERE id = {$svc1Id}")->fetchColumn());
            $this->assertSame('completed', (string) $this->pdo->query("SELECT status FROM maintenances WHERE id = {$maintExpId}")->fetchColumn());
            $this->assertSame('operational', (string) $this->pdo->query("SELECT status FROM services WHERE id = {$svc2Id}")->fetchColumn());

            $lockAfter = getMaintenanceLockSettings($this->pdo);
            $this->assertFalse($lockAfter['manual_lock'], 'Khóa cổng UTH STATUS hết lịch phải tự tắt.');
            $this->assertNull($lockAfter['scheduled_end']);

            // 3. Nếu dịch vụ còn sự cố đang mở, hết bảo trì phải giữ trạng thái theo sự cố (không ghi đè operational)
            $this->pdo->prepare(
                'INSERT INTO incidents (title, severity, status, started_at, created_by, created_at, updated_at)
                 VALUES ("QA Active Incident During Maint", "major", "investigating", NOW(), 1, NOW(), NOW())'
            )->execute();
            $incId = (int) $this->pdo->lastInsertId();
            $this->pdo->prepare('INSERT INTO incident_services (incident_id, service_id) VALUES (:i, :s)')
                ->execute([':i' => $incId, ':s' => $svc2Id]);

            $this->pdo->prepare(
                'INSERT INTO maintenances (title, description, status, scheduled_at, expected_end, created_by, created_at, updated_at)
                 VALUES ("QA Expired With Incident", "Test", "in_progress", :sa, :ee, 1, NOW(), NOW())'
            )->execute([
                ':sa' => date('Y-m-d H:i:s', time() - 3600),
                ':ee' => date('Y-m-d H:i:s', time() - 30),
            ]);
            $maintIncId = (int) $this->pdo->lastInsertId();
            $this->pdo->prepare('INSERT INTO maintenance_services (maintenance_id, service_id) VALUES (:m, :s)')
                ->execute([':m' => $maintIncId, ':s' => $svc2Id]);

            // 4. Khóa thủ công độc lập (maintenance_id = null) không được tự mở
            saveMaintenanceLockSettings($this->pdo, [
                'manual_lock'              => true,
                'auto_lock_on_in_progress' => false,
                'maintenance_id'           => null,
                'custom_message'           => 'Khóa độc lập',
            ], 1);

            syncScheduledMaintenanceStatuses($this->pdo);
            $this->assertSame('completed', (string) $this->pdo->query("SELECT status FROM maintenances WHERE id = {$maintIncId}")->fetchColumn());
            $this->assertSame('partial_outage', (string) $this->pdo->query("SELECT status FROM services WHERE id = {$svc2Id}")->fetchColumn());
            $this->assertTrue(getMaintenanceLockSettings($this->pdo)['manual_lock'], 'Khóa thủ công độc lập phải được giữ nguyên.');

            // 5. api/maintenances.php trả lịch vừa hết hạn trong tab past
            $apiRes = $this->callEndpoint('api/maintenances.php', ['tab' => 'past'], [], ['admin_id' => 1, 'admin_role' => 'admin'], 'GET');
            $this->assertSame(200, $apiRes['http_code']);
            $pastIds = array_map(fn($r) => (int) ($r['id'] ?? 0), $apiRes['json']['past'] ?? []);
            $this->assertTrue(in_array($maintExpId, $pastIds, true));
        } finally {
            foreach ([$maintStartId, $maintExpId, $maintIncId] as $mid) {
                if ($mid > 0) {
                    $this->pdo->prepare('DELETE FROM maintenance_services WHERE maintenance_id = :id')->execute([':id' => $mid]);
                    $this->pdo->prepare('DELETE FROM maintenances WHERE id = :id')->execute([':id' => $mid]);
                    $this->pdo->prepare('DELETE FROM activity_logs WHERE target_id = :id AND action IN ("auto_maintenance_start","auto_maintenance_complete","auto_maintenance_unlock")')->execute([':id' => $mid]);
                }
            }
            if ($incId > 0) {
                $this->pdo->prepare('DELETE FROM incident_services WHERE incident_id = :id')->execute([':id' => $incId]);
                $this->pdo->prepare('DELETE FROM incidents WHERE id = :id')->execute([':id' => $incId]);
            }
            foreach ([$svc1Id, $svc2Id] as $sid) {
                if ($sid > 0) {
                    $this->pdo->prepare('DELETE FROM service_status_history WHERE service_id = :id')->execute([':id' => $sid]);
                    $this->pdo->prepare('DELETE FROM services WHERE id = :id')->execute([':id' => $sid]);
                }
            }
            if (is_array($prevLockRow)) {
                $this->pdo->prepare(
                    "UPDATE site_settings SET setting_value = :v, updated_by = :u, updated_at = :t WHERE setting_key = '" . SITE_MAINTENANCE_LOCK_KEY . "'"
                )->execute([':v' => $prevLockRow['setting_value'], ':u' => $prevLockRow['updated_by'], ':t' => $prevLockRow['updated_at']]);
            } else {
                $this->pdo->prepare("DELETE FROM site_settings WHERE setting_key = '" . SITE_MAINTENANCE_LOCK_KEY . "'")->execute();
            }
        }
    }

    public function testGreenAiLauncherAndCompactAccountManagementUi(): void
    {
        $root = dirname(__DIR__, 2);

        $modernCss = (string) file_get_contents($root . '/assets/css/uth-modern.css');
        $aiChatCss = (string) file_get_contents($root . '/assets/css/ai_chat.css');
        $adminCss  = (string) file_get_contents($root . '/assets/css/admin.css');
        $indexSrc  = (string) file_get_contents($root . '/index.php');

        // 1. Nút nổi Trợ lý UTH màu xanh lá nổi bật trên cả uth-modern.css và ai_chat.css
        $this->assertStringContainsString('background: #16a34a !important;', $modernCss);
        $this->assertStringContainsString('color: #ffffff !important;', $modernCss);
        $this->assertStringContainsString('background: #16a34a;', $aiChatCss);
        $this->assertStringContainsString('color: #ffffff;', $aiChatCss);
        $this->assertStringContainsString('assets/css/ai_chat.css?v=3.1', $indexSrc);
        $this->assertStringContainsString('assets/css/uth-modern.css?v=2.5', $indexSrc);

        // 2. CSS cho badge vai trò bấm được & menu bánh răng
        $this->assertStringContainsString('.admin-role-pill-btn', $adminCss);
        $this->assertStringContainsString('.admin-gear-btn', $adminCss);
        $this->assertStringContainsString('.admin-gear-menu', $adminCss);

        // 3. Render Admin Dashboard và kiểm chứng UI Quản lý tài khoản
        $adminRes = $this->callEndpoint('admin/index.php', [], [], [
            'admin_id'   => 1,
            'admin_name' => 'Admin User',
            'admin_role' => 'admin',
        ]);
        $html = $adminRes['stdout'];

        $this->assertStringContainsString('Quản lý tài khoản', $html);
        $this->assertFalse(str_contains($html, 'Tài Khoản &amp; Sinh Viên'), 'Đã đổi sang Quản lý tài khoản.');
        $this->assertFalse(str_contains($html, 'Quản Lý Tài Khoản &amp; Sinh Viên'), 'Đã đổi tiêu đề sang Quản lý tài khoản.');
        $this->assertStringContainsString('admin-role-pill-btn', $html);
        $this->assertStringContainsString('onclick="openChangeRoleModal(', $html);
        $this->assertFalse(str_contains($html, 'fa-user-gear me-1"></i>Vai trò'), 'Đã gộp nút xám Vai trò vào badge màu.');
        $this->assertStringContainsString('admin-gear-btn', $html);
        $this->assertStringContainsString('fa-gear', $html);
        $this->assertStringContainsString('data-bs-popper-config=\'{"strategy":"fixed"}\'', $html);
        $this->assertStringContainsString('Cấp mật khẩu', $html);
        $this->assertStringContainsString('Khóa tài khoản', $html);
        $this->assertStringContainsString('Xóa tài khoản', $html);
        $this->assertStringContainsString('assets/css/ai_chat.css?v=3.1', $html);
        $this->assertStringContainsString('assets/css/admin.css?v=3.5', $html);
    }
}
