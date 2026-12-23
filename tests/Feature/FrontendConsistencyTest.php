<?php
declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

class FrontendConsistencyTest extends TestCase {
    protected bool $useTransaction = false;

    public function testIndexPhpRedirectsUnauthenticatedUser(): void {
        $res = $this->callEndpoint('index.php', [], [], []);
        // Không có session admin_id -> redirect login hoặc không render nội dung chính
        $headersText = implode(' | ', $res['headers']);
        $isRedirected = str_contains($headersText, 'Location: admin/login.php') || empty($res['stdout']);
        $this->assertTrue($isRedirected, 'Người dùng chưa đăng nhập phải bị chuyển hướng hoặc chặn hiển thị portal.');
        $this->assertFalse(str_contains($res['stdout'], 'Danh mục chức năng hệ thống'), 'Tuyệt đối không render nội dung trang khi chưa đăng nhập.');
    }

    public function testAdminPortalBlocksStudentRole(): void {
        $studentSession = [
            'admin_id'   => 8,
            'admin_name' => 'Nguyễn Minh Ngọc',
            'admin_role' => 'student'
        ];

        $res = $this->callEndpoint('admin/index.php', [], [], $studentSession);
        // Student vào admin/index.php -> redirect ../index.php hoặc không render dashboard admin
        $headersText = implode(' | ', $res['headers']);
        $isBlocked = str_contains($headersText, 'Location: ../index.php') || empty($res['stdout']);
        $this->assertTrue($isBlocked, 'Sinh viên không được phép truy cập Dashboard Quản trị.');
        $this->assertFalse(str_contains($res['stdout'], 'Bảng Điều Khiển Quản Trị'), 'Tuyệt đối không render trang admin cho sinh viên.');
    }

    public function testAdminDashboardTerminatesSessionsForLockedAccounts(): void {
        $suffix = bin2hex(random_bytes(8));
        $stmt = $this->pdo->prepare(
            'INSERT INTO users (username, full_name, email, password, role, status, remember_token)
             VALUES (:username, :full_name, :email, :password, "admin", "locked", :remember_token)'
        );
        $stmt->execute([
            ':username' => 'locked-' . $suffix,
            ':full_name' => 'Locked test account',
            ':email' => 'locked-' . $suffix . '@example.test',
            ':password' => password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT),
            ':remember_token' => password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT),
        ]);
        $userId = (int) $this->pdo->lastInsertId();

        try {
            $response = $this->callEndpoint('admin/index.php', [], [], [
                'admin_id' => $userId,
                'admin_name' => 'Locked test account',
                'admin_role' => 'admin',
            ]);

            $this->assertFalse(
                str_contains($response['stdout'], 'Bảng Điều Khiển Quản Trị'),
                'A locked account must not render the admin dashboard.'
            );

            $token = $this->pdo->prepare('SELECT remember_token FROM users WHERE id = :id');
            $token->execute([':id' => $userId]);
            $this->assertNull($token->fetchColumn());

            $audit = $this->pdo->prepare(
                'SELECT COUNT(*) FROM activity_logs
                 WHERE user_id = :user_id AND action = :action'
            );
            $audit->execute([
                ':user_id' => $userId,
                ':action' => 'locked_session_terminated',
            ]);
            $this->assertSame(1, (int) $audit->fetchColumn());
        } finally {
            $this->pdo->prepare('DELETE FROM activity_logs WHERE user_id = :id')->execute([':id' => $userId]);
            $this->pdo->prepare('DELETE FROM users WHERE id = :id')->execute([':id' => $userId]);
        }
    }

    public function testAdminFormsHaveMatchingPostHandlers(): void {
        $adminSource = file_get_contents(__DIR__ . '/../../admin/index.php');
        $this->assertTrue(is_string($adminSource), 'Không thể đọc trang quản trị để kiểm tra các action.');

        preg_match_all('/name="action"\s+value="([^"]+)"/', $adminSource, $formMatches);
        preg_match_all("/case\\s+'([^']+)'\\s*:/", $adminSource, $handlerMatches);

        $formActions = array_values(array_unique($formMatches[1]));
        $handlers = array_values(array_unique($handlerMatches[1]));
        $unhandledActions = array_values(array_diff($formActions, $handlers));

        $this->assertSame(
            [],
            $unhandledActions,
            'Mọi action của form admin phải có handler POST tương ứng.'
        );
    }

    public function testAdminActionErrorsAreLoggedButShownGenerically(): void {
        $adminSource = file_get_contents(__DIR__ . '/../../admin/index.php');
        $this->assertTrue(is_string($adminSource));
        $this->assertStringContainsString(
            "error_log('[Admin Index Action Error] ' . \$e->getMessage());",
            $adminSource
        );
        $this->assertStringContainsString(
            "setFlash('danger', 'Lỗi hệ thống khi xử lý thao tác. Vui lòng thử lại sau.');",
            $adminSource
        );
        $this->assertFalse(
            str_contains($adminSource, "setFlash('danger', 'Lỗi hệ thống: ' . \$e->getMessage());"),
            'Raw database exception messages must not be sent to the browser.'
        );
    }

    public function testPreRenderedMetricsConsistencyAcrossAllThreeRoles(): void {
        $roles = [
            'admin'   => ['admin_id' => 1, 'admin_name' => 'Admin User', 'admin_role' => 'admin'],
            'student' => ['admin_id' => 8, 'admin_name' => 'Nguyễn Minh Ngọc', 'admin_role' => 'student'],
        ];

        $capturedData = [];

        foreach ($roles as $roleKey => $sessionData) {
            $res = $this->callEndpoint('index.php', [], [], $sessionData);
            $html = $res['stdout'];

            $this->assertStringContainsString('UTH STATUS', $html);
            $this->assertStringContainsString('metricIncidentsCount', $html);
            $this->assertStringContainsString('metricMaintenancesCount', $html);

            preg_match('/id="metricIncidentsCount"[^>]*>([^<]+)<\/div>/', $html, $incMatch);
            preg_match('/id="metricMaintenancesCount"[^>]*>([^<]+)<\/div>/', $html, $maintMatch);
            preg_match('/id="statActiveIncidents"[^>]*>([^<]+)<\/strong>/', $html, $statIncMatch);

            $capturedData[$roleKey] = [
                'incidents'    => trim($incMatch[1] ?? ''),
                'maintenances' => trim($maintMatch[1] ?? ''),
                'statInc'      => trim($statIncMatch[1] ?? '')
            ];
        }

        // Kiểm tra tính nhất quán 100% giữa Admin và Student
        $this->assertEquals(
            $capturedData['admin']['incidents'],
            $capturedData['student']['incidents'],
            'Số sự cố hiển thị cho Admin và Student phải hoàn toàn giống nhau'
        );

        $this->assertEquals(
            $capturedData['admin']['maintenances'],
            $capturedData['student']['maintenances'],
            'Số bảo trì hiển thị cho Admin và Student phải hoàn toàn giống nhau'
        );
    }

    public function testAdminDashboardRendersFiltersEditIncidentAndCsvExports(): void {
        $adminSession = [
            'admin_id'   => 1,
            'admin_name' => 'Admin User',
            'admin_role' => 'admin'
        ];

        $res = $this->callEndpoint('admin/index.php', [], [], $adminSession);
        $html = $res['stdout'];

        $expectedTokens = [
            'incSearchInput',
            'incSeverityFilter',
            'incStatusFilter',
            'maintSearchInput',
            'maintStatusFilter',
            'auditActionFilter',
            'auditDateFilter',
            'auditPageSize',
            'subSearchInput',
            'subStatusFilter',
            'exportIncidentsCsv',
            'exportMaintenancesCsv',
            'exportSubscribersCsv',
            'filterIncidentsTable',
            'filterMaintenancesTable',
            'filterSubscribersTable',
        ];

        foreach ($expectedTokens as $token) {
            $this->assertStringContainsString(
                $token,
                $html,
                "Dashboard Admin phải chứa thành phần mới: {$token}"
            );
        }

        $adminSource = file_get_contents(__DIR__ . '/../../admin/index.php');
        $this->assertTrue(is_string($adminSource));
        $this->assertStringContainsString("case 'update_incident':", $adminSource);
        $this->assertStringContainsString('name="action" value="update_incident"', $adminSource);
    }

    public function testAdminDashboardRendersProfileModalRefactoredAssetsAndNewExports(): void {
        $adminSession = [
            'admin_id'   => 1,
            'admin_name' => 'Admin User',
            'admin_role' => 'admin'
        ];

        $res = $this->callEndpoint('admin/index.php', [], [], $adminSession);
        $html = $res['stdout'];

        $expectedTokens = [
            'modalAdminProfile',
            'assets/css/admin.css',
            'assets/js/admin.js',
            'exportFifoReportsCsv',
            'exportGroupsCsv',
            'exportStatusHistoryCsv',
            'grpSearchInput',
            'statusHistSearchInput',
            'svcVisibleCount',
            'Sự cố Công bố',
            'Báo cáo Sinh viên',
        ];

        foreach ($expectedTokens as $token) {
            $this->assertStringContainsString(
                $token,
                $html,
                "Dashboard Admin phải chứa thành phần mới: {$token}"
            );
        }

        $adminSource = file_get_contents(__DIR__ . '/../../admin/index.php');
        $this->assertTrue(is_string($adminSource));
        $this->assertStringContainsString("case 'update_own_profile':", $adminSource);
        $this->assertStringContainsString("case 'change_own_password':", $adminSource);
        $this->assertStringContainsString('isAllowedGeminiModel($model)', $adminSource);
        $this->assertStringContainsString('autocomplete="off"', $adminSource);
        $this->assertStringContainsString('body.admin-dashboard', file_get_contents(__DIR__ . '/../../assets/css/admin.css'));
    }

    public function testAdminDashboardRendersNotificationControlsAndHandlers(): void {
        $adminSession = [
            'admin_id'   => 1,
            'admin_name' => 'Admin User',
            'admin_role' => 'admin'
        ];

        $res = $this->callEndpoint('admin/index.php', [], [], $adminSession);
        $html = $res['stdout'];

        $this->assertStringContainsString('notify_subscribers', $html);
        $this->assertStringContainsString('send_test_notification', $html);

        $adminSource = file_get_contents(__DIR__ . '/../../admin/index.php');
        $this->assertTrue(is_string($adminSource));
        $this->assertStringContainsString("config/notifier.php", $adminSource);
        $this->assertStringContainsString("case 'send_test_notification':", $adminSource);
        $this->assertStringContainsString('notifyVerifiedSubscribers(', $adminSource);
    }

    public function testAdminDashboardRendersEnterpriseSidebarAndMetricsStrip(): void {
        $adminSession = [
            'admin_id'   => 1,
            'admin_name' => 'Admin User',
            'admin_role' => 'admin'
        ];

        $res = $this->callEndpoint('admin/index.php', [], [], $adminSession);
        $html = $res['stdout'];

        $expectedTokens = [
            'admin-sidebar',
            'admin-topbar',
            'admin-metrics-strip',
            'admin-status-pill',
            'adminCurrentSectionTitle',
            'toggleAdminSidebar',
        ];

        foreach ($expectedTokens as $token) {
            $this->assertStringContainsString(
                $token,
                $html,
                "Dashboard Admin mới phải chứa thành phần giao diện: {$token}"
            );
        }
    }

    public function testStudentStatusPageHidesHistoryCommanderAndAdminAreaLinks(): void {
        $studentRes = $this->callEndpoint('index.php', [], [], [
            'admin_id'   => 8,
            'admin_name' => 'Sinh Viên Test',
            'admin_role' => 'student',
        ]);
        $studentHtml = $studentRes['stdout'];

        $hiddenForStudents = [
            'Lịch sử &amp; Độ ổn định',
            'data-feature-id="uptime-history"',
            'Chỉ huy sự cố',
            'data-feature-id="admin-commander"',
            'Khu vực Quản trị',
        ];
        foreach ($hiddenForStudents as $token) {
            $this->assertFalse(
                str_contains($studentHtml, $token),
                "Trang hiển thị của Sinh viên không được chứa mục: {$token}"
            );
        }

        $visibleForStudents = [
            'Trạng thái tức thời',
            'Lịch bảo trì',
            'Đăng ký tự động nhận thông báo',
            'Báo cáo sự cố',
        ];
        foreach ($visibleForStudents as $token) {
            $this->assertStringContainsString($token, $studentHtml);
        }

        $adminRes = $this->callEndpoint('index.php', [], [], [
            'admin_id'   => 1,
            'admin_name' => 'Admin User',
            'admin_role' => 'admin',
        ]);
        $adminHtml = $adminRes['stdout'];
        $this->assertStringContainsString('Lịch sử &amp; Độ ổn định', $adminHtml);
        $this->assertStringContainsString('Chỉ huy sự cố', $adminHtml);
        $this->assertStringContainsString('Khu vực Quản trị', $adminHtml);
    }

    public function testLoginPageRendersFullScreenCampusAndPublicBulletins(): void {
        $res  = $this->callEndpoint('admin/login.php', [], [], []);
        $html = $res['stdout'];

        $expectedTokens = [
            'auth-bg-layer',
            '../assets/img/uth-campus.jpg',
            'auth-notice-board',
            'Lịch bảo trì sắp tới',
            'Thông báo &amp; Sự cố',
            'authHeroCaption',
        ];
        foreach ($expectedTokens as $token) {
            $this->assertStringContainsString(
                $token,
                $html,
                "Trang đăng nhập nền toàn màn hình phải chứa: {$token}"
            );
        }

        $removedTokens = [
            'auth-live-pills',
            'dịch vụ ổn định',
        ];
        foreach ($removedTokens as $token) {
            $this->assertFalse(
                str_contains($html, $token),
                "Trang đăng nhập không được chứa cụm pill trạng thái đã bỏ: {$token}"
            );
        }
    }
}
