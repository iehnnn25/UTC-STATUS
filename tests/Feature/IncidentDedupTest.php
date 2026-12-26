<?php
declare(strict_types=1);

namespace Tests\Feature;

use Database;
use Tests\TestCase;

require_once __DIR__ . '/../../config/incident_dedup.php';

class IncidentDedupTest extends TestCase
{
    protected bool $useTransaction = false;

    /** @var int[] */
    private array $createdReportIds = [];

    public function tearDown(): void
    {
        try {
            $pdo = Database::getInstance();
            if (!empty($this->createdReportIds)) {
                $ph = implode(',', array_fill(0, count($this->createdReportIds), '?'));
                $pdo->prepare("DELETE FROM incident_reports WHERE id IN ({$ph})")->execute($this->createdReportIds);
            }
            $pdo->exec("DELETE FROM incident_reports WHERE reporter_email LIKE '%dedup.test.%@ut.edu.vn'");
            $pdo->exec("DELETE FROM activity_logs WHERE username LIKE '%dedup.test.%@ut.edu.vn'");
        } catch (\Throwable $e) {
            // ignore cleanup errors
        }
        $this->createdReportIds = [];
    }

    public function testDuplicateDetectionAutoMergeUpvoteAndRateLimit(): void
    {
        $pdo = Database::getInstance();
        ensureIncidentReportSupportersTable($pdo);

        // Xóa dữ liệu test sót (nếu lần trước lỗi giữa chừng)
        $pdo->exec("DELETE FROM incident_reports WHERE reporter_email LIKE '%dedup.test.%@ut.edu.vn'");

        $student1 = [
            'admin_id'   => 9991,
            'admin_name' => 'SV Test Mot',
            'admin_role' => 'admin', // bypass DB identity lock for synthetic email
        ];
        $student2 = [
            'admin_id'   => 9992,
            'admin_name' => 'SV Test Hai',
            'admin_role' => 'admin',
        ];
        $student3 = [
            'admin_id'   => 9993,
            'admin_name' => 'SV Test Ba',
            'admin_role' => 'admin',
        ];

        $tag = uniqid('dedup_', true);
        $email1 = "dedup.test.1@ut.edu.vn";
        $email2 = "dedup.test.2@ut.edu.vn";
        $email3 = "dedup.test.3@ut.edu.vn";

        // 1. SV1 tạo báo cáo gốc trên LMS (service_id = 5)
        $r1 = $this->callEndpoint('api/report_incident.php', [], [
            'reporter_name'  => 'SV Mot',
            'student_code'   => 'SV_DEDUP_1',
            'reporter_email' => $email1,
            'service_id'     => 5,
            'severity'       => 'high',
            'title'          => "Không đăng nhập được hệ thống LMS {$tag}",
            'description'    => 'Báo lỗi 502 Bad Gateway khi bấm đăng nhập LMS.',
        ], $student1, 'POST');

        $this->assertTrue($r1['is_json']);
        $this->assertSame(201, $r1['http_code']);
        $this->assertFalse($r1['json']['merged'] ?? true);
        $parentId = (int) ($r1['json']['report_id'] ?? 0);
        $this->assertGreaterThanOrEqual(1, $parentId);
        $this->createdReportIds[] = $parentId;
        $this->assertSame(1, (int) ($r1['json']['affected_count'] ?? 0));

        // 2. check_similar_reports phát hiện được báo cáo gốc dù gõ tiếng Việt không dấu
        $chk = $this->callEndpoint('api/check_similar_reports.php', [
            'service_id' => 5,
            'title'      => "khong dang nhap duoc lms {$tag}",
            'email'      => $email2,
        ], [], $student2, 'GET');

        $this->assertTrue($chk['is_json']);
        $this->assertSame(200, $chk['http_code']);
        $foundIds = array_map(static fn($x) => (int) $x['id'], $chk['json']['similar_reports'] ?? []);
        $this->assertTrue(in_array($parentId, $foundIds, true), 'Phải phát hiện báo cáo tương tự dù gõ không dấu.');

        // 3. SV1 tự bấm +1 vào chính báo cáo của mình -> không tăng số người
        $selfJoin = $this->callEndpoint('api/join_incident_report.php', [], [
            'report_id'       => $parentId,
            'supporter_name'  => 'SV Mot',
            'supporter_email' => $email1,
            'student_code'    => 'SV_DEDUP_1',
        ], $student1, 'POST');
        $this->assertSame(200, $selfJoin['http_code']);
        $this->assertTrue($selfJoin['json']['is_original_reporter'] ?? false);
        $this->assertSame(1, (int) ($selfJoin['json']['affected_count'] ?? 0));

        // 4. SV2 bấm "Tôi cũng gặp lỗi này (+1)" -> affected_count = 2
        $join2 = $this->callEndpoint('api/join_incident_report.php', [], [
            'report_id'       => $parentId,
            'supporter_name'  => 'SV Hai',
            'supporter_email' => $email2,
            'student_code'    => 'SV_DEDUP_2',
            'note'            => 'Em cũng bị 502 trên Chrome.',
        ], $student2, 'POST');
        $this->assertSame(200, $join2['http_code']);
        $this->assertTrue($join2['json']['success'] ?? false);
        $this->assertFalse($join2['json']['already_joined'] ?? true);
        $this->assertSame(2, (int) ($join2['json']['affected_count'] ?? 0));

        // 5. SV2 bấm lại lần 2 -> idempotent, vẫn 2 người
        $join2Again = $this->callEndpoint('api/join_incident_report.php', [], [
            'report_id'       => $parentId,
            'supporter_name'  => 'SV Hai',
            'supporter_email' => $email2,
            'student_code'    => 'SV_DEDUP_2',
        ], $student2, 'POST');
        $this->assertSame(200, $join2Again['http_code']);
        $this->assertTrue($join2Again['json']['already_joined'] ?? false);
        $this->assertSame(2, (int) ($join2Again['json']['affected_count'] ?? 0));

        // 6. SV3 gửi thẳng báo cáo trùng qua API -> tự động gộp vào parentId (merged=true, affected_count=3)
        $r3 = $this->callEndpoint('api/report_incident.php', [], [
            'reporter_name'  => 'SV Ba',
            'student_code'   => 'SV_DEDUP_3',
            'reporter_email' => $email3,
            'service_id'     => 5,
            'severity'       => 'high',
            'title'          => "Không đăng nhập được LMS {$tag}",
            'description'    => 'LMS sập rồi ạ.',
        ], $student3, 'POST');
        $this->assertSame(200, $r3['http_code']);
        $this->assertTrue($r3['json']['merged'] ?? false);
        $this->assertSame($parentId, (int) ($r3['json']['report_id'] ?? 0));
        $this->assertSame(3, (int) ($r3['json']['affected_count'] ?? 0));

        // 7. incident_queue.php trả affected_count=3 & supporter_count=2 (chỉ 1 dòng duy nhất)
        $qRes = $this->callEndpoint('api/incident_queue.php', ['include_supporters' => '1'], [], $student1, 'GET');
        $this->assertSame(200, $qRes['http_code']);
        $matched = array_values(array_filter($qRes['json']['incidents'] ?? [], static fn($it) => (int) $it['id'] === $parentId));
        $this->assertSame(1, count($matched));
        $this->assertSame(3, (int) ($matched[0]['affected_count'] ?? 0));
        $this->assertSame(2, (int) ($matched[0]['supporter_count'] ?? 0));
        $this->assertSame(2, count($matched[0]['supporters'] ?? []));

        // 8. getReportAllRecipients khử trùng & chứa đủ 3 người
        $rcps = getReportAllRecipients($pdo, $parentId);
        $this->assertSame(3, count($rcps));

        // 9. Báo cáo ở dịch vụ KHÁC (service_id=6) không bị gộp nhầm
        $other1 = $this->callEndpoint('api/report_incident.php', [], [
            'reporter_name'  => 'SV Mot',
            'student_code'   => 'SV_DEDUP_1',
            'reporter_email' => $email1,
            'service_id'     => 6,
            'severity'       => 'medium',
            'title'          => "Wi-Fi phòng B203 mất tín hiệu {$tag}",
            'description'    => 'Không bắt được eduroam.',
        ], $student1, 'POST');
        $this->assertSame(201, $other1['http_code']);
        $this->assertFalse($other1['json']['merged'] ?? true);
        $this->createdReportIds[] = (int) ($other1['json']['report_id'] ?? 0);

        // 10. Anti-spam rate limit: email1 đã gửi 2 báo cáo mới (r1 + other1); tạo thêm cái thứ 3 ok, cái thứ 4 -> 429!
        $other2 = $this->callEndpoint('api/report_incident.php', [], [
            'reporter_name'  => 'SV Mot',
            'student_code'   => 'SV_DEDUP_1',
            'reporter_email' => $email1,
            'service_id'     => 7,
            'severity'       => 'low',
            'title'          => "Thư viện số không tải được PDF {$tag}",
            'description'    => 'Trang trắng khi mở giáo trình.',
        ], $student1, 'POST');
        $this->assertSame(201, $other2['http_code']);
        $this->createdReportIds[] = (int) ($other2['json']['report_id'] ?? 0);

        $spam4 = $this->callEndpoint('api/report_incident.php', [], [
            'reporter_name'  => 'SV Mot',
            'student_code'   => 'SV_DEDUP_1',
            'reporter_email' => $email1,
            'service_id'     => 8,
            'severity'       => 'low',
            'title'          => "Website trường chậm tải ảnh {$tag}",
            'description'    => 'Thử kiểm tra giới hạn tần suất.',
        ], $student1, 'POST');
        $this->assertSame(429, $spam4['http_code']);
        $this->assertFalse($spam4['json']['success'] ?? true);

        // 11. Xác nhận my_reports.php trả cả báo cáo đã báo cùng cho 1 user thật trong DB (tạo tạm user nếu chưa có)
        $origName = 'SV Dedup Test';
        $insUser = $pdo->prepare(
            "INSERT INTO users (username, password, full_name, email, role, status, created_at)
             VALUES (:u, 'x', :fn, :em, 'student', 'active', NOW())"
        );
        $testUname = 'dedup_u_' . rand(10000, 99999);
        $insUser->execute([':u' => $testUname, ':fn' => $origName, ':em' => $email2]);
        $testUid = (int) $pdo->lastInsertId();
        try {
            $mr = $this->callEndpoint('api/my_reports.php', [], [], [
                'admin_id'   => $testUid,
                'admin_name' => $origName,
                'admin_role' => 'student',
            ], 'GET');
            $this->assertSame(200, $mr['http_code']);
            $myMatch = array_values(array_filter($mr['json']['reports'] ?? [], static fn($it) => (int) $it['id'] === $parentId));
            $this->assertSame(1, count($myMatch), 'SV2 phải thấy báo cáo #parentId trong Báo cáo của tôi.');
            $this->assertTrue($myMatch[0]['is_co_reporter'] ?? false);
            $this->assertSame(3, (int) ($myMatch[0]['affected_count'] ?? 0));
        } finally {
            $pdo->prepare('DELETE FROM users WHERE id = :id')->execute([':id' => $testUid]);
        }

        // Cleanup explicitly
        $this->tearDown();
    }
}
