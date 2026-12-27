<?php
declare(strict_types=1);

/**
 * UTH STATUS – Autonomous Role-Aware AI Agent Engine (v3.0)
 * Hỗ trợ:
 *  - Multi-step Tool Execution trực tiếp trên MySQL (Sinh viên & Quản trị viên)
 *  - Gemini Native Function Calling + Deterministic Vietnamese Agentic Planner (chạy 100% nội bộ không cần API Key)
 *  - Multi-turn Slot Filling (tự hỏi bổ sung thông tin còn thiếu như phòng học Wi-Fi)
 *  - Signed Confirmation Cards (HMAC-SHA256) cho các thao tác ghi dữ liệu của Admin
 */

require_once __DIR__ . '/ai_config.php';
require_once __DIR__ . '/service_status.php';
require_once __DIR__ . '/maintenance_lock.php';
require_once __DIR__ . '/incident_media.php';
require_once __DIR__ . '/incident_dedup.php';
require_once __DIR__ . '/smtp_mailer.php';

/**
 * Xác định người dùng hiện tại đang trò chuyện với AI Agent (Session hoặc Bearer Token).
 *
 * @return array{authenticated:bool, user_id:?int, username:string, full_name:string, email:string, role:string}
 */
function resolveAgentActor(PDO $pdo): array
{
    $userId = isset($_SESSION['admin_id']) ? (int) $_SESSION['admin_id'] : 0;
    if ($userId <= 0) {
        return [
            'authenticated' => false,
            'user_id'       => null,
            'username'      => 'guest',
            'full_name'     => 'Khách',
            'email'         => '',
            'role'          => 'guest',
        ];
    }

    $stmt = $pdo->prepare('SELECT id, username, full_name, email, role, status FROM users WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row || ($row['status'] ?? 'active') !== 'active') {
        return [
            'authenticated' => false,
            'user_id'       => null,
            'username'      => 'guest',
            'full_name'     => 'Khách',
            'email'         => '',
            'role'          => 'guest',
        ];
    }

    $role = ((string) ($row['role'] ?? 'student')) === 'admin' ? 'admin' : 'student';
    return [
        'authenticated' => true,
        'user_id'       => (int) $row['id'],
        'username'      => (string) $row['username'],
        'full_name'     => trim((string) ($row['full_name'] ?? '')) ?: (string) $row['username'],
        'email'         => trim((string) ($row['email'] ?? '')),
        'role'          => $role,
    ];
}

function getAgentSigningSecret(): string
{
    $pass = defined('DB_PASS') ? (string) DB_PASS : '';
    $name = defined('DB_NAME') ? (string) DB_NAME : 'status_page_db';
    return hash('sha256', $pass . '|' . $name . '|uth_ai_agent_v3_secret');
}

function canonicalizeAgentArgs(array $args): string
{
    ksort($args);
    foreach ($args as $k => $v) {
        if (is_array($v)) {
            ksort($v);
            $args[$k] = $v;
        }
    }
    return (string) json_encode($args, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function signAgentConfirmation(int $userId, string $tool, array $args, int $expiresTs): string
{
    $payload = $userId . '|' . $tool . '|' . $expiresTs . '|' . canonicalizeAgentArgs($args);
    return hash_hmac('sha256', $payload, getAgentSigningSecret());
}

function buildPendingConfirmation(int $userId, string $tool, array $args, string $title, string $summary): array
{
    $expiresAt = time() + 300;
    return [
        'title'      => $title,
        'summary'    => $summary,
        'tool'       => $tool,
        'args'       => $args,
        'expires_at' => $expiresAt,
        'token'      => signAgentConfirmation($userId, $tool, $args, $expiresAt),
    ];
}

/**
 * Xác minh chữ ký xác nhận thao tác Admin.
 *
 * @return ?array{tool:string, args:array<string, mixed>}
 */
function verifyAgentConfirmation(array $confirmPayload, int $userId): ?array
{
    if ($userId <= 0) {
        return null;
    }
    $tool      = trim((string) ($confirmPayload['tool'] ?? ''));
    $args      = is_array($confirmPayload['args'] ?? null) ? $confirmPayload['args'] : [];
    $expiresAt = (int) ($confirmPayload['expires_at'] ?? 0);
    $token     = trim((string) ($confirmPayload['token'] ?? ''));

    if ($tool === '' || $token === '' || $expiresAt < time()) {
        return null;
    }

    $expected = signAgentConfirmation($userId, $tool, $args, $expiresAt);
    if (!hash_equals($expected, $token)) {
        return null;
    }

    return ['tool' => $tool, 'args' => $args];
}

/**
 * Danh sách công cụ hiển thị cho UI / Gemini Function Calling theo phân quyền.
 *
 * @return string[]
 */
function getAgentToolNamesForRole(string $role): array
{
    $tools = ['check_service_status', 'get_maintenance_schedule'];
    if ($role === 'student' || $role === 'admin') {
        $tools = array_merge($tools, ['check_my_reports', 'get_my_notifications', 'create_incident_report', 'subscribe_notifications']);
    }
    if ($role === 'admin') {
        $tools = array_merge($tools, [
            'list_fifo_queue',
            'list_it_announcements',
            'get_system_health_report',
            'update_service_status',
            'resolve_fifo_report',
            'quick_reply_fifo_report',
            'toggle_maintenance_lock',
            'create_maintenance_plan',
        ]);
    }
    return $tools;
}

/**
 * Tìm dịch vụ khớp tên người dùng nhắc tới trong DB.
 *
 * @return ?array<string, mixed>
 */
function matchServiceByName(PDO $pdo, string $query): ?array
{
    $stmt = $pdo->query('SELECT id, name, status, description FROM services ORDER BY sort_order ASC, id ASC');
    $services = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (empty($services)) {
        return null;
    }

    $qNorm = removeVietnameseAccents($query);
    if ($qNorm === '') {
        return null;
    }

    // 1. Exact/substring match
    foreach ($services as $svc) {
        $sNorm = removeVietnameseAccents((string) $svc['name']);
        if ($sNorm !== '' && (str_contains($qNorm, $sNorm) || str_contains($sNorm, $qNorm))) {
            return $svc;
        }
    }

    // 2. Alias matching cho tên dịch vụ phổ biến của UTH
    $aliases = [
        'wifi'        => ['wifi', 'wi-fi', 'eduroam', 'mang khong day'],
        'lms'         => ['lms', 'moodle', 'bai giang', 'elearning'],
        'email'       => ['email', 'thu dien tu', 'hom thu', 'mail sv', 'mail sinh vien'],
        'cong'        => ['cong thong tin', 'portal', 'thong tin sinh vien'],
        'dang ky'     => ['dang ky hoc phan', 'tin chi', 'dkhp'],
        'hoc phi'     => ['hoc phi', 'thanh toan'],
        'thu vien'    => ['thu vien', 'tai lieu'],
        'website'     => ['website', 'trang chu', 'web truong'],
        'teams'       => ['teams', 'microsoft teams', 'hop truc tuyen'],
    ];

    foreach ($aliases as $canonical => $keywords) {
        $matchedQuery = false;
        foreach ($keywords as $kw) {
            if (str_contains($qNorm, $kw)) {
                $matchedQuery = true;
                break;
            }
        }
        if ($matchedQuery) {
            foreach ($services as $svc) {
                $sNorm = removeVietnameseAccents((string) $svc['name']);
                if (str_contains($sNorm, $canonical)) {
                    return $svc;
                }
            }
        }
    }

    return null;
}

function formatServiceStatusVi(string $status): string
{
    return match ($status) {
        'operational'    => '🟢 Hoạt động tốt',
        'degraded'       => '🟡 Hiệu năng giảm',
        'partial_outage' => '🟠 Gián đoạn một phần',
        'major_outage'   => '🔴 Sự cố nghiêm trọng',
        'maintenance'    => '🛠️ Đang bảo trì',
        default          => $status,
    };
}

/**
 * Thực thi 1 Agent Tool với kiểm tra phân quyền RBAC chặt chẽ.
 *
 * @param array<string, mixed> $actor
 * @param array<string, mixed> $args
 * @return array<string, mixed>
 */
function executeAgentTool(
    PDO $pdo,
    array $actor,
    string $toolName,
    array $args = [],
    bool $isConfirmed = false
): array {
    $role   = (string) ($actor['role'] ?? 'guest');
    $userId = isset($actor['user_id']) ? (int) $actor['user_id'] : 0;

    switch ($toolName) {
        case 'check_service_status': {
            $query = trim((string) ($args['service_query'] ?? ''));
            if ($query !== '') {
                $svc = matchServiceByName($pdo, $query);
                if ($svc) {
                    $upStmt = $pdo->prepare(
                        'SELECT ROUND(AVG(uptime_pct), 2) FROM service_daily_uptime
                         WHERE service_id = :sid AND snapshot_date >= DATE(NOW()) - INTERVAL 89 DAY'
                    );
                    $upStmt->execute([':sid' => (int) $svc['id']]);
                    $avgUp = $upStmt->fetchColumn();
                    $avgPct = $avgUp !== false && $avgUp !== null ? (float) $avgUp : 100.0;

                    return [
                        'ok'      => true,
                        'trace'   => [
                            'tool'    => 'check_service_status',
                            'label'   => "Kiểm tra dịch vụ: {$svc['name']}",
                            'status'  => 'ok',
                            'summary' => formatServiceStatusVi((string) $svc['status']) . " • Uptime 90d: {$avgPct}%",
                        ],
                        'data'    => ['service' => $svc, 'uptime_90d' => $avgPct],
                        'message' => "📡 **TRẠNG THÁI DỊCH VỤ: {$svc['name']}**\n\n"
                            . "• Tình trạng hiện tại: **" . formatServiceStatusVi((string) $svc['status']) . "**\n"
                            . "• Độ ổn định 90 ngày: **{$avgPct}%**\n"
                            . (!empty($svc['description']) ? "• Mô tả: {$svc['description']}\n" : ''),
                    ];
                }
            }

            $metrics = getSystemMetrics($pdo);
            return [
                'ok'      => true,
                'trace'   => [
                    'tool'    => 'check_service_status',
                    'label'   => 'Quét trạng thái toàn bộ dịch vụ',
                    'status'  => 'ok',
                    'summary' => "{$metrics['operational_count']}/{$metrics['total_services']} hoạt động • {$metrics['effective_active_incidents']} sự cố",
                ],
                'data'    => [
                    'total'       => $metrics['total_services'],
                    'operational' => $metrics['operational_count'],
                    'incidents'   => $metrics['effective_active_incidents'],
                    'maintenance' => $metrics['effective_maintenances_count'],
                ],
                'message' => "📊 **TRẠNG THÁI TOÀN BỘ DỊCH VỤ UTH STATUS**\n\n"
                    . "• Hoạt động bình thường: **{$metrics['operational_count']}/{$metrics['total_services']}** dịch vụ\n"
                    . "• Sự cố đang xử lý: **{$metrics['effective_active_incidents']}**\n"
                    . "• Lịch bảo trì đang/sắp chạy: **{$metrics['effective_maintenances_count']}**\n"
                    . "• Uptime SLA 90 ngày: **{$metrics['avg_uptime_90d']}%**",
            ];
        }

        case 'get_maintenance_schedule': {
            $scope = trim((string) ($args['scope'] ?? 'upcoming'));
            $where = $scope === 'past'
                ? 'WHERE m.status = "completed"'
                : ($scope === 'all' ? '' : 'WHERE m.status IN ("in_progress", "scheduled")');
            $stmt = $pdo->query(
                "SELECT m.id, m.title, m.description, m.status, m.scheduled_at, m.expected_end,
                        GROUP_CONCAT(DISTINCT s.name ORDER BY s.name SEPARATOR ', ') AS affected_services
                 FROM maintenances m
                 LEFT JOIN maintenance_services ms ON ms.maintenance_id = m.id
                 LEFT JOIN services s ON s.id = ms.service_id
                 {$where}
                 GROUP BY m.id
                 ORDER BY m.scheduled_at DESC
                 LIMIT 8"
            );
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $msg = "🛠️ **LỊCH BẢO TRÌ HỆ THỐNG CNTT UTH**\n\n";
            if (empty($rows)) {
                $msg .= "🟢 Hiện không có lịch bảo trì nào trong danh sách.";
            } else {
                foreach ($rows as $r) {
                    $stTag = $r['status'] === 'in_progress' ? '⚙️ Đang thực hiện' : ($r['status'] === 'completed' ? '✅ Hoàn tất' : '🗓️ Sắp diễn ra');
                    $msg .= "• **[#{$r['id']}] {$r['title']}** ({$stTag})\n";
                    if (!empty($r['affected_services'])) {
                        $msg .= "  Dịch vụ: {$r['affected_services']}\n";
                    }
                    $msg .= "  Thời gian: `{$r['scheduled_at']}` -> `{$r['expected_end']}`\n";
                }
            }

            return [
                'ok'      => true,
                'trace'   => [
                    'tool'    => 'get_maintenance_schedule',
                    'label'   => 'Tra cứu lịch bảo trì MySQL',
                    'status'  => 'ok',
                    'summary' => count($rows) . ' kế hoạch',
                ],
                'data'    => ['maintenances' => $rows],
                'message' => $msg,
            ];
        }

        case 'check_my_reports': {
            if (empty($actor['authenticated'])) {
                return [
                    'ok'      => false,
                    'trace'   => [
                        'tool'    => 'check_my_reports',
                        'label'   => 'Tra cứu báo cáo cá nhân',
                        'status'  => 'denied',
                        'summary' => 'Chưa đăng nhập',
                    ],
                    'message' => '🔒 Bạn cần **đăng nhập tài khoản** để AI Agent tra cứu danh sách báo cáo sự cố bạn đã gửi.',
                ];
            }

            $allStmt = $pdo->query(
                "SELECT ir.id, ir.title, ir.status, ir.severity, ir.location, ir.admin_note, ir.student_code, ir.reporter_email, ir.created_at,
                        COALESCE(s.name, 'Hệ thống chung') AS service_name
                 FROM incident_reports ir
                 LEFT JOIN services s ON s.id = ir.service_id
                 ORDER BY CASE WHEN ir.status NOT IN ('resolved', 'rejected') THEN 0 ELSE 1 END ASC, ir.created_at ASC"
            );
            $allRows = $allStmt->fetchAll(PDO::FETCH_ASSOC);

            $fifoRank = 0;
            $mine     = [];
            $uName    = strtolower((string) $actor['username']);
            $uEmail   = strtolower((string) $actor['email']);

            foreach ($allRows as $r) {
                $isUnresolved = !in_array((string) $r['status'], ['resolved', 'rejected'], true);
                if ($isUnresolved) {
                    $fifoRank++;
                }
                $matchCode  = $uName !== '' && strtolower((string) ($r['student_code'] ?? '')) === $uName;
                $matchEmail = $uEmail !== '' && strtolower((string) ($r['reporter_email'] ?? '')) === $uEmail;
                if ($matchCode || $matchEmail) {
                    $r['fifo_rank'] = $isUnresolved ? ('#' . $fifoRank) : '-';
                    $mine[]         = $r;
                }
            }

            $msg = "📋 **DANH SÁCH BÁO CÁO SỰ CỐ CỦA BẠN ({$actor['username']})**\n\n";
            if (empty($mine)) {
                $msg .= "Bạn chưa gửi báo cáo sự cố nào trong hệ thống FIFO.\n\n💡 Bạn có thể nhắn trực tiếp cho tôi: *\"Báo lỗi Wifi eduroam mất mạng ở Phòng A7.204\"* để tạo báo cáo ngay.";
            } else {
                $recent = array_slice(array_reverse($mine), 0, 6);
                foreach ($recent as $rep) {
                    $stIcon = match ($rep['status']) {
                        'resolved'    => '🟢 Đã hoàn thành',
                        'in_progress' => '🔵 Đang xử lý',
                        'rejected'    => '⚪ Đã từ chối',
                        default       => '🟡 Chờ xử lý',
                    };
                    $msg .= "• **[#{$rep['id']}] {$rep['title']}** ({$stIcon})\n";
                    $msg .= "  Dịch vụ: {$rep['service_name']} • Vị trí: {$rep['location']} • Thứ tự FIFO: **{$rep['fifo_rank']}**\n";
                    if (!empty($rep['admin_note'])) {
                        $msg .= "  Ghi chú IT: *{$rep['admin_note']}*\n";
                    }
                }
            }

            return [
                'ok'      => true,
                'trace'   => [
                    'tool'    => 'check_my_reports',
                    'label'   => 'Tra cứu hàng đợi FIFO cá nhân',
                    'status'  => 'ok',
                    'summary' => count($mine) . ' báo cáo',
                ],
                'data'    => ['reports' => $mine],
                'message' => $msg,
            ];
        }

        case 'create_incident_report': {
            if (empty($actor['authenticated'])) {
                return [
                    'ok'      => false,
                    'trace'   => [
                        'tool'    => 'create_incident_report',
                        'label'   => 'Tạo báo cáo sự cố FIFO',
                        'status'  => 'denied',
                        'summary' => 'Chưa đăng nhập',
                    ],
                    'message' => '🔒 Vui lòng **đăng nhập tài khoản Sinh viên** để AI Agent gửi báo cáo sự cố vào hàng đợi FIFO.',
                ];
            }

            $serviceName = trim((string) ($args['service_name'] ?? ''));
            $location    = trim((string) ($args['location'] ?? ''));
            $title       = trim((string) ($args['title'] ?? ''));
            $description = trim((string) ($args['description'] ?? ''));
            $severity    = trim((string) ($args['severity'] ?? 'medium'));
            if (!in_array($severity, ['low', 'medium', 'high', 'critical'], true)) {
                $severity = 'medium';
            }

            $matchedSvc = $serviceName !== '' ? matchServiceByName($pdo, $serviceName) : matchServiceByName($pdo, $title . ' ' . $description);
            $serviceId  = $matchedSvc ? (int) $matchedSvc['id'] : null;
            $svcLabel   = $matchedSvc ? (string) $matchedSvc['name'] : 'Hệ thống chung';

            $svcLower = strtolower($svcLabel);
            $isWifi   = str_contains($svcLower, 'wifi') || str_contains($svcLower, 'wi-fi') || str_contains($svcLower, 'eduroam');
            if ($isWifi && $location === '') {
                return [
                    'ok'            => false,
                    'needs_input'   => true,
                    'missing_field' => 'location',
                    'trace'         => [
                        'tool'    => 'create_incident_report',
                        'label'   => "Chuẩn bị báo sự cố ({$svcLabel})",
                        'status'  => 'needs_input',
                        'summary' => 'Thiếu vị trí / phòng học Wi-Fi',
                    ],
                    'message'       => "📶 Để gửi báo cáo lỗi **{$svcLabel}** chuẩn xác cho đội kỹ thuật IT, vui lòng cho biết **vị trí / phòng học cụ thể bị mất Wi-Fi** (ví dụ: *Phòng A7.204* hoặc *Thư viện Tầng 3*).",
                    'suggestions'   => [
                        'Phòng A7.204',
                        'Thư viện Tầng 3',
                        'Giảng đường B2.105',
                    ],
                ];
            }

            if ($title === '') {
                $title = $isWifi ? "Mất kết nối {$svcLabel} tại {$location}" : "Sự cố {$svcLabel}";
            }
            if ($description === '') {
                $description = $title;
            }
            $finalLocation = $location !== '' ? $location : 'Hệ thống trực tuyến';
            $reporterEmail = mb_substr((string) ($actor['email'] ?: ($actor['username'] . '@student.uth.edu.vn')), 0, 150);

            ensureIncidentReportSupportersTable($pdo);

            // Tự động gộp nếu trùng báo cáo đang mở (cùng dịch vụ, tiêu đề tương đồng, vị trí tương thích trong 24h)
            $mergeTarget = findAutoMergeTarget($pdo, $serviceId, $title, INCIDENT_DEDUP_WINDOW_HOURS, $finalLocation);
            if ($mergeTarget !== null) {
                $joinRes = addIncidentReportSupporter($pdo, (int) $mergeTarget['id'], [
                    'user_id'      => $userId > 0 ? $userId : null,
                    'student_code' => (string) $actor['username'],
                    'name'         => (string) $actor['full_name'],
                    'email'        => $reporterEmail,
                    'note'         => mb_substr($description, 0, 240, 'UTF-8'),
                ]);
                if (!empty($joinRes['ok'])) {
                    try {
                        $ip = function_exists('getClientIpAddress') ? getClientIpAddress() : ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
                        $pdo->prepare(
                            'INSERT INTO activity_logs (user_id, username, action, target_type, target_id, details, ip_address, created_at)
                             VALUES (:uid, :uname, "auto_merge_incident_report", "incident_report", :tid, :det, :ip, NOW())'
                        )->execute([
                            ':uid'   => $userId > 0 ? $userId : null,
                            ':uname' => mb_substr((string) $actor['username'], 0, 80),
                            ':tid'   => (int) $joinRes['report_id'],
                            ':det'   => "AI Agent tự động gộp báo cáo trùng '{$title}' vào [#{$joinRes['report_id']}] ({$svcLabel}) — tổng {$joinRes['affected_count']} người bị ảnh hưởng",
                            ':ip'    => substr((string) $ip, 0, 45),
                        ]);
                    } catch (Throwable $e) {
                        error_log('[AI Agent AutoMerge Log Error] ' . $e->getMessage());
                    }

                    return [
                        'ok'         => true,
                        'refresh_ui' => true,
                        'trace'      => [
                            'tool'    => 'create_incident_report',
                            'label'   => "Gộp vào báo cáo có sẵn (#{$joinRes['report_id']})",
                            'status'  => 'ok',
                            'summary' => "{$svcLabel} • {$joinRes['affected_count']} người bị ảnh hưởng",
                        ],
                        'data'       => [
                            'report_id'      => (int) $joinRes['report_id'],
                            'merged'         => true,
                            'affected_count' => (int) $joinRes['affected_count'],
                            'fifo_rank'      => (string) $joinRes['fifo_rank'],
                            'service'        => (string) $joinRes['service_name'],
                            'location'       => $finalLocation,
                        ],
                        'message'    => "🔁 **ĐÃ GỘP VÀO BÁO CÁO SỰ CỐ CÓ SẴN ([#{$joinRes['report_id']}])!**\n\n"
                            . "• Hệ thống phát hiện lỗi tương tự ở dịch vụ **{$svcLabel}** đã được ghi nhận trước đó (tránh trùng hàng đợi FIFO).\n"
                            . "• Tổng số sinh viên cùng gặp lỗi hiện tại: **{$joinRes['affected_count']} người**\n"
                            . "• Thứ tự ưu tiên FIFO: **{$joinRes['fifo_rank']}**\n\n"
                            . "Khi đội ngũ IT xử lý xong báo cáo `[#{$joinRes['report_id']}]`, hệ thống sẽ gửi thông báo tới email `{$reporterEmail}` của bạn.",
                    ];
                }
            }

            // Chống spam tạo quá nhiều báo cáo sự cố MỚI riêng biệt qua AI Agent
            $waitSecs = getIncidentReportRateLimitWaitSeconds($pdo, $reporterEmail);
            if ($waitSecs > 0) {
                $waitMins = (int) ceil($waitSecs / 60);
                return [
                    'ok'      => false,
                    'trace'   => [
                        'tool'    => 'create_incident_report',
                        'label'   => 'Giới hạn chống spam báo cáo',
                        'status'  => 'rate_limited',
                        'summary' => "Chờ {$waitMins} phút",
                    ],
                    'data'    => ['retry_after_seconds' => $waitSecs],
                    'message' => "⏳ Bạn đã gửi quá nhiều báo cáo sự cố mới liên tiếp (tối đa " . INCIDENT_REPORT_MAX_NEW_PER_WINDOW . " báo cáo / " . INCIDENT_REPORT_RATE_WINDOW_MINUTES . " phút). Vui lòng chờ khoảng **{$waitMins} phút** hoặc bấm **\"Tôi cũng gặp lỗi này (+1)\"** vào báo cáo đang mở.",
                ];
            }

            $hasShotCol = ensureIncidentReportScreenshotColumn($pdo);
            $sql = $hasShotCol
                ? 'INSERT INTO incident_reports (service_id, location, reporter_name, student_code, reporter_email, title, description, screenshot_data, severity, status, created_at, updated_at)
                   VALUES (:sid, :loc, :rname, :scode, :remail, :title, :descr, NULL, :sev, "pending", NOW(), NOW())'
                : 'INSERT INTO incident_reports (service_id, location, reporter_name, student_code, reporter_email, title, description, severity, status, created_at, updated_at)
                   VALUES (:sid, :loc, :rname, :scode, :remail, :title, :descr, :sev, "pending", NOW(), NOW())';

            $ins = $pdo->prepare($sql);
            $ins->execute([
                ':sid'    => $serviceId,
                ':loc'    => mb_substr($finalLocation, 0, 150),
                ':rname'  => mb_substr((string) $actor['full_name'], 0, 100),
                ':scode'  => mb_substr((string) $actor['username'], 0, 50),
                ':remail' => $reporterEmail,
                ':title'  => mb_substr($title, 0, 255),
                ':descr'  => $description,
                ':sev'    => $severity,
            ]);
            $reportId = (int) $pdo->lastInsertId();

            $rankCount = (int) $pdo->query("SELECT COUNT(*) FROM incident_reports WHERE status NOT IN ('resolved', 'rejected')")->fetchColumn();

            try {
                $ip = function_exists('getClientIpAddress') ? getClientIpAddress() : ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
                $pdo->prepare(
                    'INSERT INTO activity_logs (user_id, username, action, target_type, target_id, details, ip_address, created_at)
                     VALUES (:uid, :uname, "user_incident_report", "incident_report", :tid, :det, :ip, NOW())'
                )->execute([
                    ':uid'   => $userId > 0 ? $userId : null,
                    ':uname' => mb_substr((string) $actor['username'], 0, 80),
                    ':tid'   => $reportId,
                    ':det'   => "AI Agent tạo báo cáo sự cố [#{$reportId}]: {$title} - {$svcLabel}",
                    ':ip'    => substr((string) $ip, 0, 45),
                ]);
            } catch (Throwable $e) {
                error_log('[AI Agent Log Error] ' . $e->getMessage());
            }

            return [
                'ok'         => true,
                'refresh_ui' => true,
                'trace'      => [
                    'tool'    => 'create_incident_report',
                    'label'   => "Tạo báo cáo sự cố FIFO (#{$reportId})",
                    'status'  => 'ok',
                    'summary' => "{$svcLabel} • Thứ tự #{$rankCount}",
                ],
                'data'       => [
                    'report_id' => $reportId,
                    'fifo_rank' => '#' . $rankCount,
                    'service'   => $svcLabel,
                    'location'  => $finalLocation,
                ],
                'message'    => "✅ **ĐÃ TẠO BÁO CÁO SỰ CỐ THÀNH CÔNG!**\n\n"
                    . "• Mã tiếp nhận: **[#{$reportId}]**\n"
                    . "• Dịch vụ ảnh hưởng: **{$svcLabel}**\n"
                    . "• Vị trí / Phạm vi: **{$finalLocation}**\n"
                    . "• Tiêu đề: {$title}\n"
                    . "• Thứ tự ưu tiên FIFO hiện tại: **#{$rankCount}**\n\n"
                    . "Đội ngũ IT sẽ tiếp nhận và gửi thông báo tới email `{$actor['email']}` ngay khi khắc phục xong.",
            ];
        }

        case 'subscribe_notifications': {
            if (empty($actor['authenticated'])) {
                return [
                    'ok'      => false,
                    'trace'   => [
                        'tool'    => 'subscribe_notifications',
                        'label'   => 'Đăng ký nhận thông báo',
                        'status'  => 'denied',
                        'summary' => 'Chưa đăng nhập',
                    ],
                    'message' => '🔒 Vui lòng **đăng nhập** trước để AI Agent đăng ký nhận thông báo tự động cho tài khoản của bạn.',
                ];
            }

            $channel  = trim((string) ($args['channel'] ?? 'email'));
            $endpoint = trim((string) ($args['endpoint'] ?? ''));
            if (!in_array($channel, ['email', 'slack'], true)) {
                $channel = 'email';
            }
            if ($channel === 'email') {
                $actorEmail = trim((string) ($actor['email'] ?? ''));
                if ($actorEmail !== '' && filter_var($actorEmail, FILTER_VALIDATE_EMAIL)) {
                    if ($endpoint !== '' && strtolower($endpoint) !== strtolower($actorEmail)) {
                        return [
                            'ok'      => false,
                            'trace'   => ['tool' => 'subscribe_notifications', 'label' => 'Đăng ký thông báo', 'status' => 'denied', 'summary' => 'Khác email tài khoản'],
                            'message' => "Bạn chỉ có thể đăng ký nhận thông báo bằng email của chính tài khoản đang đăng nhập (**{$actorEmail}**).",
                        ];
                    }
                    $endpoint = $actorEmail;
                }
            }

            if ($channel === 'email' && !filter_var($endpoint, FILTER_VALIDATE_EMAIL)) {
                return [
                    'ok'      => false,
                    'trace'   => ['tool' => 'subscribe_notifications', 'label' => 'Đăng ký thông báo', 'status' => 'error', 'summary' => 'Email không hợp lệ'],
                    'message' => '⚠️ Không tìm thấy địa chỉ email hợp lệ để đăng ký. Vui lòng ghi rõ email trong câu lệnh (ví dụ: *Đăng ký nhận thông báo tới annv0123@ut.edu.vn*).',
                ];
            }
            if ($channel === 'slack' && (!filter_var($endpoint, FILTER_VALIDATE_URL) || !str_starts_with($endpoint, 'https://hooks.slack.com/'))) {
                return [
                    'ok'      => false,
                    'trace'   => ['tool' => 'subscribe_notifications', 'label' => 'Đăng ký Slack', 'status' => 'error', 'summary' => 'Webhook không hợp lệ'],
                    'message' => '⚠️ URL Slack Webhook phải bắt đầu bằng `https://hooks.slack.com/`.',
                ];
            }

            $chk = $pdo->prepare('SELECT id, verified FROM subscriptions WHERE endpoint = :ep LIMIT 1');
            $chk->execute([':ep' => $endpoint]);
            $existing = $chk->fetch(PDO::FETCH_ASSOC);

            if ($existing && (int) ($existing['verified'] ?? 0) === 1) {
                return [
                    'ok'      => true,
                    'trace'   => [
                        'tool'    => 'subscribe_notifications',
                        'label'   => 'Kiểm tra đăng ký thông báo',
                        'status'  => 'ok',
                        'summary' => "Đã kích hoạt: {$endpoint}",
                    ],
                    'message' => "🟢 Địa chỉ **{$endpoint}** đã được đăng ký và kích hoạt nhận thông báo tự động từ trước!",
                ];
            }

            $token   = bin2hex(random_bytes(32));
            $baseUrl = detectAppBaseUrl();
            if ($existing) {
                $pdo->prepare('UPDATE subscriptions SET token = :tok, type = :tp WHERE id = :id')
                    ->execute([':tok' => $token, ':tp' => $channel, ':id' => (int) $existing['id']]);
            } else {
                $pdo->prepare('INSERT INTO subscriptions (type, endpoint, token, verified, created_at) VALUES (:tp, :ep, :tok, 0, NOW())')
                    ->execute([':tp' => $channel, ':ep' => $endpoint, ':tok' => $token]);
            }

            $verifyUrl = "{$baseUrl}/verify.php?token={$token}";
            $emailSent = false;
            if ($channel === 'email') {
                $safeEp  = htmlspecialchars($endpoint, ENT_QUOTES, 'UTF-8');
                $safeUrl = htmlspecialchars($verifyUrl, ENT_QUOTES, 'UTF-8');
                $logoUrl = htmlspecialchars(
                    (str_starts_with($baseUrl, 'https://') ? $baseUrl : 'https://www.uthstatus.id.vn') . '/assets/img/uth-email-avatar.png',
                    ENT_QUOTES,
                    'UTF-8'
                );
                $htmlBody = <<<HTML
<!DOCTYPE html>
<html lang="vi">
<head><meta charset="UTF-8" /></head>
<body style="margin:0;padding:24px;background:#f4f7f9;font-family:Arial,Helvetica,sans-serif;color:#111827;">
  <div style="max-width:540px;margin:0 auto;background:#ffffff;border:1px solid #e5e7eb;border-radius:12px;overflow:hidden;">
    <div style="background:#00696b;color:#ffffff;padding:16px 24px;">
      <table role="presentation" cellpadding="0" cellspacing="0" border="0">
        <tr>
          <td style="padding-right:12px;vertical-align:middle;">
            <img src="{$logoUrl}" alt="UTH" width="42" height="42" style="display:block;width:42px;height:42px;border-radius:50%;background:#ffffff;object-fit:contain;" />
          </td>
          <td style="vertical-align:middle;">
            <div style="font-size:18px;font-weight:700;line-height:1.2;">UTH STATUS</div>
            <div style="font-size:12px;opacity:0.92;margin-top:2px;">Cổng Đăng Ký Tự Động Nhận Thông Báo — ĐH GTVT TP.HCM</div>
          </td>
        </tr>
      </table>
    </div>
    <div style="padding:24px;">
      <p style="margin:0 0 12px 0;font-size:14px;">Xin chào,</p>
      <p style="margin:0 0 16px 0;font-size:14px;line-height:1.6;">
        Địa chỉ email <strong>{$safeEp}</strong> vừa yêu cầu đăng ký tự động nhận thông báo sự cố và lịch bảo trì từ hệ thống <strong>UTH STATUS</strong>.
      </p>
      <p style="margin:0 0 16px 0;font-size:14px;line-height:1.6;">
        Vui lòng nhấn nút <strong>Xác nhận đăng ký</strong> bên dưới để hoàn tất đăng ký.
      </p>
      <div style="margin:24px 0;text-align:center;">
        <a href="{$safeUrl}" target="_blank" style="display:inline-block;background:#00696b;color:#ffffff;text-decoration:none;font-weight:700;font-size:15px;padding:13px 28px;border-radius:10px;">
          Xác nhận đăng ký
        </a>
      </div>
      <p style="margin:0;font-size:12px;color:#6b7280;word-break:break-all;">
        Hoặc sao chép liên kết sau vào trình duyệt: {$safeUrl}
      </p>
    </div>
  </div>
</body>
</html>
HTML;
                $textBody = "Xin chào,\n\nĐịa chỉ email {$endpoint} vừa yêu cầu đăng ký nhận thông báo từ UTH STATUS.\nVui lòng mở liên kết sau để xác nhận đăng ký và hoàn tất:\n{$verifyUrl}";
                $mailRes = sendAppEmail(
                    $endpoint,
                    (string) $actor['full_name'],
                    '[UTH STATUS] Xác nhận đăng ký nhận thông báo qua Email',
                    $htmlBody,
                    $textBody
                );
                $emailSent = !empty($mailRes['ok']) && in_array($mailRes['transport'], ['resend', 'smtp', 'http_relay'], true);
            }

            return [
                'ok'      => true,
                'trace'   => [
                    'tool'    => 'subscribe_notifications',
                    'label'   => 'Đăng ký kênh nhận thông báo',
                    'status'  => 'ok',
                    'summary' => $endpoint,
                ],
                'data'    => $channel === 'email'
                    ? ['endpoint' => $endpoint, 'email_sent' => $emailSent, 'requires_email_confirmation' => true]
                    : ['endpoint' => $endpoint, 'verification_url' => $verifyUrl, 'email_sent' => false],
                'message' => $channel === 'email'
                    ? ("🔔 **ĐÃ GỬI YÊU CẦU ĐĂNG KÝ NHẬN THÔNG BÁO CHO `{$endpoint}`!**\n\n"
                        . ($emailSent
                            ? "Hệ thống đã gửi email xác nhận tới hộp thư **{$endpoint}**. Vui lòng mở Gmail và nhấn nút **\"Xác nhận đăng ký\"** trong email để hoàn tất nhé!"
                            : "Đã tạo yêu cầu đăng ký cho **{$endpoint}**. Vui lòng kiểm tra email xác nhận và nhấn nút **\"Xác nhận đăng ký\"** để hoàn tất."))
                    : "🔔 **ĐÃ ĐĂNG KÝ KÊNH SLACK!**\n\nLiên kết kích hoạt của bạn đã sẵn sàng (`{$verifyUrl}`).",
            ];
        }

        // ─────────────────────────────────────────────────────────────
        // ADMIN-ONLY TOOLS (Kiểm tra phân quyền tuyệt đối)
        // ─────────────────────────────────────────────────────────────
        case 'list_fifo_queue': {
            if ($role !== 'admin') {
                return [
                    'ok'      => false,
                    'trace'   => ['tool' => 'list_fifo_queue', 'label' => 'Xem hàng đợi FIFO', 'status' => 'denied', 'summary' => 'Chỉ dành cho Admin'],
                    'message' => '🚫 Quyền truy cập bị từ chối: Chỉ **Quản trị viên (Admin)** mới có thể xem toàn bộ hàng đợi báo cáo FIFO.',
                ];
            }

            $statusFilter = trim((string) ($args['status'] ?? 'unresolved'));
            $where = $statusFilter === 'all'
                ? ''
                : ($statusFilter === 'resolved'
                    ? 'WHERE ir.status = "resolved"'
                    : 'WHERE ir.status NOT IN ("resolved", "rejected")');

            $stmt = $pdo->query(
                "SELECT ir.id, ir.title, ir.severity, ir.status, ir.location, ir.reporter_name, ir.created_at,
                        COALESCE(s.name, 'Hệ thống chung') AS service_name
                 FROM incident_reports ir
                 LEFT JOIN services s ON s.id = ir.service_id
                 {$where}
                 ORDER BY CASE WHEN ir.status NOT IN ('resolved', 'rejected') THEN 0 ELSE 1 END ASC, ir.created_at ASC
                 LIMIT 10"
            );
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $msg = "📥 **HÀNG ĐỢI BÁO CÁO SỰ CỐ FIFO (" . count($rows) . " mục)**\n\n";
            if (empty($rows)) {
                $msg .= "🟢 Không có báo cáo sự cố nào đang tồn đọng trong hàng đợi.";
            } else {
                $rank = 1;
                foreach ($rows as $r) {
                    $prefix = in_array((string) $r['status'], ['resolved', 'rejected'], true) ? '✅' : ('#' . $rank++);
                    $msg .= "• **{$prefix} [ID #{$r['id']}] {$r['title']}**\n";
                    $msg .= "  Dịch vụ: {$r['service_name']} • Vị trí: {$r['location']} • SV: {$r['reporter_name']} • Trạng thái: `{$r['status']}`\n";
                }
                $msg .= "\n💡 *Bạn có thể ra lệnh: \"Xử lý xong báo cáo #<ID> với ghi chú đã khắc phục\"*";
            }

            return [
                'ok'      => true,
                'trace'   => [
                    'tool'    => 'list_fifo_queue',
                    'label'   => 'Truy vấn hàng đợi FIFO Admin',
                    'status'  => 'ok',
                    'summary' => count($rows) . ' báo cáo',
                ],
                'data'    => ['incidents' => $rows],
                'message' => $msg,
            ];
        }

        case 'get_system_health_report': {
            if ($role !== 'admin') {
                return [
                    'ok'      => false,
                    'trace'   => ['tool' => 'get_system_health_report', 'label' => 'Báo cáo quản trị hệ thống', 'status' => 'denied', 'summary' => 'Chỉ dành cho Admin'],
                    'message' => '🚫 Chỉ **Quản trị viên (Admin)** mới có quyền xem báo cáo tổng hợp vận hành quản trị.',
                ];
            }

            $metrics   = getSystemMetrics($pdo);
            $lockState = getActiveMaintenanceLockState($pdo);
            $fifoCnt   = (int) $pdo->query("SELECT COUNT(*) FROM incident_reports WHERE status NOT IN ('resolved', 'rejected')")->fetchColumn();
            $usersCnt  = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
            $subsCnt   = (int) $pdo->query('SELECT COUNT(*) FROM subscriptions WHERE verified = 1')->fetchColumn();

            $msg = "📊 **BÁO CÁO VẬN HÀNH QUẢN TRỊ UTH STATUS**\n\n"
                . "• Dịch vụ hoạt động: **{$metrics['operational_count']}/{$metrics['total_services']}** (Uptime SLA: **{$metrics['avg_uptime_90d']}%**)\n"
                . "• Sự cố công bố đang mở: **{$metrics['effective_active_incidents']}**\n"
                . "• Lịch bảo trì đang/sắp chạy: **{$metrics['effective_maintenances_count']}**\n"
                . "• Báo cáo SV chờ xử lý (FIFO): **{$fifoCnt}**\n"
                . "• Khóa bảo trì cổng Sinh viên: **" . (!empty($lockState['locked']) ? '🔴 ĐANG BẬT KHÓA' : '🟢 Đang mở bình thường') . "**\n"
                . "• Tổng tài khoản: **{$usersCnt}** • Kênh nhận tin đã xác thực: **{$subsCnt}**";

            return [
                'ok'      => true,
                'trace'   => [
                    'tool'    => 'get_system_health_report',
                    'label'   => 'Tổng hợp chỉ số vận hành Admin',
                    'status'  => 'ok',
                    'summary' => "{$metrics['operational_count']}/{$metrics['total_services']} OK • FIFO: {$fifoCnt}",
                ],
                'data'    => ['metrics' => $metrics, 'fifo_pending' => $fifoCnt, 'locked' => !empty($lockState['locked'])],
                'message' => $msg,
            ];
        }

        case 'update_service_status': {
            if ($role !== 'admin') {
                return [
                    'ok'      => false,
                    'trace'   => ['tool' => 'update_service_status', 'label' => 'Đổi trạng thái dịch vụ', 'status' => 'denied', 'summary' => 'Chỉ dành cho Admin'],
                    'message' => '🚫 Quyền truy cập bị từ chối: Sinh viên/Khách không được phép thay đổi trạng thái hệ thống CNTT.',
                ];
            }

            $serviceName = trim((string) ($args['service_name'] ?? ''));
            $newStatus   = trim((string) ($args['new_status'] ?? ''));
            $note        = trim((string) ($args['note'] ?? 'Điều phối qua UTH AI Agent'));
            $allowed     = ['operational', 'degraded', 'partial_outage', 'major_outage', 'maintenance'];

            $svc = matchServiceByName($pdo, $serviceName);
            if (!$svc || !in_array($newStatus, $allowed, true)) {
                return [
                    'ok'      => false,
                    'trace'   => ['tool' => 'update_service_status', 'label' => 'Đổi trạng thái dịch vụ', 'status' => 'error', 'summary' => 'Không rõ dịch vụ/trạng thái'],
                    'message' => '⚠️ Không xác định được dịch vụ hoặc trạng thái hợp lệ. Ví dụ: *"Chuyển dịch vụ Thư viện số sang bảo trì"*.',
                ];
            }

            $cleanArgs = [
                'service_id'   => (int) $svc['id'],
                'service_name' => (string) $svc['name'],
                'new_status'   => $newStatus,
                'note'         => $note,
            ];

            if (!$isConfirmed) {
                $stLabel = formatServiceStatusVi($newStatus);
                return [
                    'ok'                   => true,
                    'trace'                => [
                        'tool'    => 'update_service_status',
                        'label'   => "Đề xuất đổi trạng thái: {$svc['name']}",
                        'status'  => 'pending',
                        'summary' => "Chờ xác nhận -> {$stLabel}",
                    ],
                    'pending_confirmation' => buildPendingConfirmation(
                        $userId,
                        'update_service_status',
                        $cleanArgs,
                        "Xác nhận cập nhật trạng thái dịch vụ",
                        "Chuyển dịch vụ \"{$svc['name']}\" từ [" . formatServiceStatusVi((string) $svc['status']) . "] sang [{$stLabel}]."
                    ),
                    'message'              => "⚠️ **YÊU CẦU XÁC NHẬN THAY ĐỔI TRẠNG THÁI**\n\n"
                        . "• Dịch vụ: **{$svc['name']}**\n"
                        . "• Trạng thái hiện tại: " . formatServiceStatusVi((string) $svc['status']) . "\n"
                        . "• Trạng thái mới: **{$stLabel}**\n\n"
                        . "Bấm nút **\"✅ Xác nhận thực thi\"** bên dưới để áp dụng thay đổi lên toàn hệ thống.",
                ];
            }

            reconcileServiceStatus($pdo, (int) $svc['id'], $userId, $note, $newStatus, true);
            try {
                $ip = function_exists('getClientIpAddress') ? getClientIpAddress() : ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
                $pdo->prepare(
                    'INSERT INTO activity_logs (user_id, username, action, target_type, target_id, details, ip_address, created_at)
                     VALUES (:uid, :uname, "update_service", "service", :tid, :det, :ip, NOW())'
                )->execute([
                    ':uid'   => $userId,
                    ':uname' => mb_substr((string) $actor['username'], 0, 80),
                    ':tid'   => (int) $svc['id'],
                    ':det'   => "AI Agent đổi trạng thái '{$svc['name']}' sang [{$newStatus}]",
                    ':ip'    => substr((string) $ip, 0, 45),
                ]);
            } catch (Throwable $e) {
                error_log('[AI Agent Admin Log] ' . $e->getMessage());
            }

            return [
                'ok'         => true,
                'refresh_ui' => true,
                'trace'      => [
                    'tool'    => 'update_service_status',
                    'label'   => "Đã đổi trạng thái: {$svc['name']}",
                    'status'  => 'ok',
                    'summary' => formatServiceStatusVi($newStatus),
                ],
                'message'    => "✅ **ĐÃ CẬP NHẬT DỊCH VỤ THÀNH CÔNG!**\n\nDịch vụ **{$svc['name']}** đã chuyển sang trạng thái **" . formatServiceStatusVi($newStatus) . "**.",
            ];
        }

        case 'resolve_fifo_report': {
            if ($role !== 'admin') {
                return [
                    'ok'      => false,
                    'trace'   => ['tool' => 'resolve_fifo_report', 'label' => 'Xử lý báo cáo FIFO', 'status' => 'denied', 'summary' => 'Chỉ dành cho Admin'],
                    'message' => '🚫 Chỉ **Quản trị viên (Admin)** mới được phép xử lý báo cáo sự cố FIFO.',
                ];
            }

            $reportId  = (int) ($args['report_id'] ?? 0);
            $newStatus = trim((string) ($args['status'] ?? 'resolved'));
            $adminNote = trim((string) ($args['admin_note'] ?? 'Đã kiểm tra và khắc phục sự cố.'));
            if (!in_array($newStatus, ['in_progress', 'resolved', 'rejected'], true)) {
                $newStatus = 'resolved';
            }

            $findStmt = $pdo->prepare(
                'SELECT ir.id, ir.title, ir.status, ir.reporter_name, ir.reporter_email,
                        COALESCE(s.name, "Hệ thống chung") AS service_name
                 FROM incident_reports ir
                 LEFT JOIN services s ON s.id = ir.service_id
                 WHERE ir.id = :id LIMIT 1'
            );
            $findStmt->execute([':id' => $reportId]);
            $rep = $findStmt->fetch(PDO::FETCH_ASSOC);

            if (!$rep) {
                return [
                    'ok'      => false,
                    'trace'   => ['tool' => 'resolve_fifo_report', 'label' => "Tìm báo cáo #{$reportId}", 'status' => 'error', 'summary' => 'Không tồn tại'],
                    'message' => "⚠️ Không tìm thấy báo cáo sự cố FIFO mã **#{$reportId}** trong cơ sở dữ liệu.",
                ];
            }

            $cleanArgs = [
                'report_id'  => $reportId,
                'status'     => $newStatus,
                'admin_note' => $adminNote,
            ];

            if (!$isConfirmed) {
                return [
                    'ok'                   => true,
                    'trace'                => [
                        'tool'    => 'resolve_fifo_report',
                        'label'   => "Đề xuất xử lý FIFO #{$reportId}",
                        'status'  => 'pending',
                        'summary' => "Chờ xác nhận -> {$newStatus}",
                    ],
                    'pending_confirmation' => buildPendingConfirmation(
                        $userId,
                        'resolve_fifo_report',
                        $cleanArgs,
                        "Xác nhận xử lý báo cáo FIFO #{$reportId}",
                        "Cập nhật báo cáo \"{$rep['title']}\" ({$rep['service_name']}) sang [{$newStatus}] với ghi chú: \"{$adminNote}\"."
                    ),
                    'message'              => "⚠️ **XÁC NHẬN CẬP NHẬT BÁO CÁO FIFO #{$reportId}**\n\n"
                        . "• Tiêu đề: **{$rep['title']}**\n"
                        . "• Sinh viên gửi: {$rep['reporter_name']} (`{$rep['reporter_email']}`)\n"
                        . "• Trạng thái mới: **{$newStatus}**\n"
                        . "• Ghi chú gửi SV: *{$adminNote}*\n\n"
                        . "Nhấn **\"✅ Xác nhận thực thi\"** để lưu vào MySQL và gửi thông báo tới sinh viên.",
                ];
            }

            $prevStatus = (string) ($rep['status'] ?? '');
            $pdo->prepare('UPDATE incident_reports SET status = :st, admin_note = :note, updated_at = NOW() WHERE id = :id')
                ->execute([':st' => $newStatus, ':note' => $adminNote, ':id' => $reportId]);

            $emailInfo = '';
            $repEmail  = trim((string) ($rep['reporter_email'] ?? ''));
            if ($newStatus === 'resolved' && $prevStatus !== 'resolved' && filter_var($repEmail, FILTER_VALIDATE_EMAIL)) {
                $mailRes = sendFifoResolvedEmail(
                    $repEmail,
                    (string) ($rep['reporter_name'] ?? 'Sinh viên UTH'),
                    $reportId,
                    (string) $rep['title'],
                    (string) $rep['service_name'],
                    $adminNote
                );
                if (!empty($mailRes['ok'])) {
                    $emailInfo = "\n• Đã gửi email báo hoàn thành tới `{$repEmail}`.";
                }
            }

            try {
                $ip = function_exists('getClientIpAddress') ? getClientIpAddress() : ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
                $pdo->prepare(
                    'INSERT INTO activity_logs (user_id, username, action, target_type, target_id, details, ip_address, created_at)
                     VALUES (:uid, :uname, "update_incident_fifo", "incident_report", :tid, :det, :ip, NOW())'
                )->execute([
                    ':uid'   => $userId,
                    ':uname' => mb_substr((string) $actor['username'], 0, 80),
                    ':tid'   => $reportId,
                    ':det'   => "AI Agent cập nhật FIFO [#{$reportId}] sang [{$newStatus}]",
                    ':ip'    => substr((string) $ip, 0, 45),
                ]);
            } catch (Throwable $e) {
                error_log('[AI Agent FIFO Log] ' . $e->getMessage());
            }

            return [
                'ok'         => true,
                'refresh_ui' => true,
                'trace'      => [
                    'tool'    => 'resolve_fifo_report',
                    'label'   => "Đã xử lý báo cáo FIFO #{$reportId}",
                    'status'  => 'ok',
                    'summary' => "Trạng thái: {$newStatus}",
                ],
                'message'    => "✅ **ĐÃ CẬP NHẬT BÁO CÁO FIFO #{$reportId} THÀNH CÔNG!**\n\n• Trạng thái mới: **{$newStatus}**\n• Ghi chú: *{$adminNote}*{$emailInfo}",
            ];
        }

        case 'toggle_maintenance_lock': {
            if ($role !== 'admin') {
                return [
                    'ok'      => false,
                    'trace'   => ['tool' => 'toggle_maintenance_lock', 'label' => 'Khóa bảo trì tổng', 'status' => 'denied', 'summary' => 'Chỉ dành cho Admin'],
                    'message' => '🚫 Quyền truy cập bị từ chối: Chỉ **Quản trị viên (Admin)** mới được phép bật/tắt khóa bảo trì cổng web.',
                ];
            }

            $locked = filter_var($args['locked'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $msgArg = trim((string) ($args['custom_message'] ?? ''));
            $cleanArgs = [
                'locked'         => $locked,
                'custom_message' => $msgArg,
            ];

            if (!$isConfirmed) {
                $actionTxt = $locked ? 'BẬT KHÓA BẢO TRÌ TỔNG (HTTP 503)' : 'MỞ KHÓA HỆ THỐNG BÌNH THƯỜNG';
                return [
                    'ok'                   => true,
                    'trace'                => [
                        'tool'    => 'toggle_maintenance_lock',
                        'label'   => $locked ? 'Đề xuất BẬT khóa bảo trì tổng' : 'Đề xuất MỞ khóa bảo trì tổng',
                        'status'  => 'pending',
                        'summary' => 'Chờ xác nhận Admin',
                    ],
                    'pending_confirmation' => buildPendingConfirmation(
                        $userId,
                        'toggle_maintenance_lock',
                        $cleanArgs,
                        "Xác nhận {$actionTxt}",
                        $locked
                            ? 'Khóa toàn bộ cổng Sinh viên và API (HTTP 503). Chỉ tài khoản Admin truy cập được.'
                            : 'Mở lại cổng Sinh viên và các API hoạt động bình thường.'
                    ),
                    'message'              => "🔐 **XÁC NHẬN {$actionTxt}**\n\nThao tác này ảnh hưởng trực tiếp đến toàn bộ người dùng đang truy cập UTH STATUS. Bấm **\"✅ Xác nhận thực thi\"** để áp dụng.",
                ];
            }

            $currentSettings = getMaintenanceLockSettings($pdo);
            saveMaintenanceLockSettings($pdo, [
                'manual_lock'              => $locked,
                'auto_lock_on_in_progress' => false,
                'maintenance_id'           => null,
                'scheduled_start'          => $locked ? ($currentSettings['scheduled_start'] ?? null) : null,
                'scheduled_end'            => $locked ? ($currentSettings['scheduled_end'] ?? null) : null,
                'custom_message'           => $msgArg !== '' ? $msgArg : ($currentSettings['custom_message'] ?? ''),
            ], $userId);

            try {
                $ip = function_exists('getClientIpAddress') ? getClientIpAddress() : ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
                $pdo->prepare(
                    'INSERT INTO activity_logs (user_id, username, action, target_type, target_id, details, ip_address, created_at)
                     VALUES (:uid, :uname, "maintenance_lock_toggle", "site_settings", NULL, :det, :ip, NOW())'
                )->execute([
                    ':uid'   => $userId,
                    ':uname' => mb_substr((string) $actor['username'], 0, 80),
                    ':det'   => 'AI Agent ' . ($locked ? 'BẬT' : 'MỞ') . ' khóa bảo trì cổng Sinh viên',
                    ':ip'    => substr((string) $ip, 0, 45),
                ]);
            } catch (Throwable $e) {
                error_log('[AI Agent Lock Log] ' . $e->getMessage());
            }

            return [
                'ok'         => true,
                'refresh_ui' => true,
                'trace'      => [
                    'tool'    => 'toggle_maintenance_lock',
                    'label'   => $locked ? 'Đã BẬT khóa bảo trì tổng' : 'Đã MỞ khóa hệ thống',
                    'status'  => 'ok',
                    'summary' => $locked ? 'HTTP 503 Active' : 'Online',
                ],
                'message'    => $locked
                    ? '🔴 **ĐÃ BẬT KHÓA BẢO TRÌ TỔNG!** Cổng Sinh viên và các API công cộng hiện đang trả về màn hình bảo trì HTTP 503.'
                    : '🟢 **ĐÃ MỞ KHÓA HỆ THỐNG!** Cổng Sinh viên và toàn bộ API đã hoạt động trở lại bình thường.',
            ];
        }

        case 'create_maintenance_plan': {
            if ($role !== 'admin') {
                return [
                    'ok'      => false,
                    'trace'   => ['tool' => 'create_maintenance_plan', 'label' => 'Tạo lịch bảo trì', 'status' => 'denied', 'summary' => 'Chỉ dành cho Admin'],
                    'message' => '🚫 Chỉ **Quản trị viên (Admin)** mới được phép tạo lịch bảo trì hệ thống.',
                ];
            }

            $title       = trim((string) ($args['title'] ?? ''));
            $serviceName = trim((string) ($args['service_name'] ?? ''));
            $description = trim((string) ($args['description'] ?? 'Bảo trì nâng cấp định kỳ hệ thống UTH.'));
            $hoursFromNow = max(1, min(168, (int) ($args['hours_from_now'] ?? 2)));
            $durationHrs  = max(1, min(24, (int) ($args['duration_hours'] ?? 2)));

            if ($title === '') {
                $title = $serviceName !== '' ? "Bảo trì nâng cấp {$serviceName}" : 'Bảo trì hệ thống CNTT UTH';
            }

            $matchedSvc = $serviceName !== '' ? matchServiceByName($pdo, $serviceName) : matchServiceByName($pdo, $title);
            $cleanArgs  = [
                'title'          => $title,
                'service_id'     => $matchedSvc ? (int) $matchedSvc['id'] : null,
                'service_name'   => $matchedSvc ? (string) $matchedSvc['name'] : 'Hệ thống chung',
                'description'    => $description,
                'hours_from_now' => $hoursFromNow,
                'duration_hours' => $durationHrs,
            ];

            if (!$isConfirmed) {
                return [
                    'ok'                   => true,
                    'trace'                => [
                        'tool'    => 'create_maintenance_plan',
                        'label'   => "Đề xuất tạo lịch bảo trì: {$title}",
                        'status'  => 'pending',
                        'summary' => $cleanArgs['service_name'],
                    ],
                    'pending_confirmation' => buildPendingConfirmation(
                        $userId,
                        'create_maintenance_plan',
                        $cleanArgs,
                        'Xác nhận tạo lịch bảo trì mới',
                        "Lên lịch \"{$title}\" cho [{$cleanArgs['service_name']}] sau {$hoursFromNow} giờ (kéo dài {$durationHrs} giờ)."
                    ),
                    'message'              => "🗓️ **XÁC NHẬN TẠO LỊCH BẢO TRÌ MỚI**\n\n"
                        . "• Tiêu đề: **{$title}**\n"
                        . "• Dịch vụ ảnh hưởng: **{$cleanArgs['service_name']}**\n"
                        . "• Bắt đầu sau: {$hoursFromNow} giờ (kéo dài {$durationHrs} giờ)\n\n"
                        . "Nhấn **\"✅ Xác nhận thực thi\"** để công bố lịch bảo trì.",
                ];
            }

            $schedAt = date('Y-m-d H:i:s', time() + $hoursFromNow * 3600);
            $expEnd  = date('Y-m-d H:i:s', time() + ($hoursFromNow + $durationHrs) * 3600);

            $ins = $pdo->prepare(
                'INSERT INTO maintenances (title, description, status, scheduled_at, expected_end, created_by, created_at, updated_at)
                 VALUES (:t, :d, "scheduled", :sa, :ee, :cb, NOW(), NOW())'
            );
            $ins->execute([
                ':t'  => mb_substr($title, 0, 255),
                ':d'  => $description,
                ':sa' => $schedAt,
                ':ee' => $expEnd,
                ':cb' => $userId,
            ]);
            $maintId = (int) $pdo->lastInsertId();

            if (!empty($cleanArgs['service_id'])) {
                $pdo->prepare('INSERT IGNORE INTO maintenance_services (maintenance_id, service_id) VALUES (:mid, :sid)')
                    ->execute([':mid' => $maintId, ':sid' => (int) $cleanArgs['service_id']]);
            }

            return [
                'ok'         => true,
                'refresh_ui' => true,
                'trace'      => [
                    'tool'    => 'create_maintenance_plan',
                    'label'   => "Đã tạo lịch bảo trì #{$maintId}",
                    'status'  => 'ok',
                    'summary' => $cleanArgs['service_name'],
                ],
                'message'    => "✅ **ĐÃ TẠO LỊCH BẢO TRÌ #{$maintId} THÀNH CÔNG!**\n\n• Tiêu đề: **{$title}**\n• Thời gian: `{$schedAt}` -> `{$expEnd}`",
            ];
        }

        case 'get_my_notifications': {
            if (empty($actor['authenticated'])) {
                return [
                    'ok'      => false,
                    'trace'   => ['tool' => 'get_my_notifications', 'label' => 'Xem thông báo cá nhân', 'status' => 'denied', 'summary' => 'Chưa đăng nhập'],
                    'message' => '🔒 Vui lòng **đăng nhập tài khoản** để xem trung tâm thông báo và phản hồi từ Quản trị viên.',
                ];
            }

            $lines = [];
            $uName = strtolower((string) ($actor['username'] ?? ''));
            $uEmail = strtolower((string) ($actor['email'] ?? ''));

            // 1. Sự cố công bố đang mở
            $incStmt = $pdo->query("SELECT id, title, status FROM incidents WHERE status <> 'resolved' ORDER BY started_at DESC LIMIT 3");
            if ($incStmt) {
                foreach ($incStmt->fetchAll(PDO::FETCH_ASSOC) as $inc) {
                    $lines[] = "🔴 **Sự cố hệ thống:** {$inc['title']}";
                }
            }
            // 2. Bảo trì đang chạy / sắp tới
            $mStmt = $pdo->query("SELECT id, title, status, scheduled_at FROM maintenances WHERE status IN ('in_progress','scheduled') ORDER BY scheduled_at ASC LIMIT 3");
            if ($mStmt) {
                foreach ($mStmt->fetchAll(PDO::FETCH_ASSOC) as $m) {
                    $tag = $m['status'] === 'in_progress' ? 'Đang bảo trì' : 'Sắp bảo trì';
                    $lines[] = "🛠️ **{$tag}:** {$m['title']} (`{$m['scheduled_at']}`)";
                }
            }
            // 3. Phản hồi mới từ Admin trên báo cáo của người dùng
            $rStmt = $pdo->prepare(
                "SELECT id, title, status, admin_note FROM incident_reports
                 WHERE ((:ue1 <> '' AND LOWER(TRIM(reporter_email)) = :ue2)
                        OR (:un1 <> '' AND LOWER(TRIM(student_code)) = :un2))
                 ORDER BY updated_at DESC, id DESC LIMIT 4"
            );
            $rStmt->execute([':ue1' => $uEmail, ':ue2' => $uEmail, ':un1' => $uName, ':un2' => $uName]);
            foreach ($rStmt->fetchAll(PDO::FETCH_ASSOC) as $rr) {
                $note = trim((string) ($rr['admin_note'] ?? ''));
                if ($note !== '') {
                    $lines[] = "💬 **Phản hồi Admin cho báo cáo #{$rr['id']} ({$rr['title']}):** {$note}";
                }
            }

            $msg = "🔔 **THÔNG BÁO MỚI NHẤT CỦA BẠN**\n\n";
            if (empty($lines)) {
                $msg .= "Hiện chưa có sự cố, lịch bảo trì hay phản hồi mới nào dành cho bạn.";
            } else {
                foreach ($lines as $ln) {
                    $msg .= "• {$ln}\n";
                }
            }

            return [
                'ok'      => true,
                'trace'   => ['tool' => 'get_my_notifications', 'label' => 'Đọc thông báo cá nhân', 'status' => 'ok', 'summary' => count($lines) . ' mục'],
                'data'    => ['count' => count($lines)],
                'message' => $msg,
            ];
        }

        case 'list_it_announcements': {
            if ($role !== 'admin') {
                return [
                    'ok'      => false,
                    'trace'   => ['tool' => 'list_it_announcements', 'label' => 'Xem thông báo Phòng IT', 'status' => 'denied', 'summary' => 'Chỉ dành cho Admin'],
                    'message' => '🚫 Quyền truy cập bị từ chối: Chỉ **Quản trị viên (Admin)** mới xem được danh sách thông báo nội bộ từ Phòng ban IT.',
                ];
            }

            $rows = [];
            try {
                $stmt = $pdo->query(
                    "SELECT a.id, a.source_name, a.category, a.priority, a.title, a.status, a.created_at,
                            COALESCE(s.name, 'Hệ thống chung') AS service_name
                     FROM it_channel_announcements a
                     LEFT JOIN services s ON s.id = a.service_id
                     ORDER BY a.created_at DESC, a.id DESC LIMIT 6"
                );
                if ($stmt) {
                    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                }
            } catch (Throwable $e) {
                $rows = [];
            }

            $msg = "📨 **THÔNG BÁO TỪ PHÒNG BAN IT**\n\n";
            if (empty($rows)) {
                $msg .= "Hiện chưa có thông báo nào từ Phòng ban IT gửi về.";
            } else {
                $stViMap = ['received' => 'Mới nhận', 'published' => 'Đã công bố', 'completed' => 'Hoàn thành', 'archived' => 'Lưu trữ'];
                foreach ($rows as $row) {
                    $stVi = $stViMap[$row['status'] ?? ''] ?? (string) ($row['status'] ?? '');
                    $msg .= "• **[#{$row['id']}] {$row['title']}** ({$stVi} • {$row['service_name']})\n";
                }
            }

            return [
                'ok'      => true,
                'trace'   => ['tool' => 'list_it_announcements', 'label' => 'Đọc kênh Phòng ban IT', 'status' => 'ok', 'summary' => count($rows) . ' thông báo'],
                'data'    => ['items' => $rows],
                'message' => $msg,
            ];
        }

        case 'quick_reply_fifo_report': {
            if ($role !== 'admin') {
                return [
                    'ok'      => false,
                    'trace'   => ['tool' => 'quick_reply_fifo_report', 'label' => 'Phản hồi nhanh báo cáo FIFO', 'status' => 'denied', 'summary' => 'Chỉ dành cho Admin'],
                    'message' => '🚫 Quyền truy cập bị từ chối: Chỉ **Quản trị viên (Admin)** mới có thể gửi phản hồi nhanh cho báo cáo sinh viên.',
                ];
            }

            $reportId     = (int) ($args['report_id'] ?? 0);
            $replyMessage = trim((string) ($args['reply_message'] ?? ''));
            $newStatus    = trim((string) ($args['status'] ?? 'resolved'));
            if (!in_array($newStatus, ['resolved', 'in_progress', 'pending', 'rejected'], true)) {
                $newStatus = 'resolved';
            }
            if ($reportId <= 0 || $replyMessage === '') {
                return [
                    'ok'          => false,
                    'needs_input' => true,
                    'trace'       => ['tool' => 'quick_reply_fifo_report', 'label' => 'Phản hồi nhanh FIFO', 'status' => 'needs_input', 'summary' => 'Thiếu mã báo cáo hoặc nội dung'],
                    'message'     => 'Để gửi phản hồi nhanh, bạn hãy cung cấp **mã báo cáo `#ID`** và **nội dung phản hồi**, ví dụ: *"Phản hồi nhanh báo cáo #18 là lỗi do bộ nhớ đệm trình duyệt, bạn thử mở tab ẩn danh nhé."*',
                ];
            }

            $fStmt = $pdo->prepare(
                'SELECT ir.id, ir.title, ir.reporter_name, ir.reporter_email, COALESCE(s.name, "Hệ thống chung") AS service_name
                 FROM incident_reports ir
                 LEFT JOIN services s ON s.id = ir.service_id
                 WHERE ir.id = :id LIMIT 1'
            );
            $fStmt->execute([':id' => $reportId]);
            $rep = $fStmt->fetch(PDO::FETCH_ASSOC);
            if (!$rep) {
                return [
                    'ok'      => false,
                    'trace'   => ['tool' => 'quick_reply_fifo_report', 'label' => "Tìm báo cáo #{$reportId}", 'status' => 'error', 'summary' => 'Không tìm thấy'],
                    'message' => "⚠️ Không tìm thấy báo cáo FIFO mã **#{$reportId}** trong hệ thống.",
                ];
            }

            $cleanArgs = [
                'report_id'     => $reportId,
                'reply_message' => $replyMessage,
                'status'        => $newStatus,
            ];
            if (!$isConfirmed) {
                return [
                    'ok'                   => true,
                    'trace'                => [
                        'tool'    => 'quick_reply_fifo_report',
                        'label'   => "Đề xuất phản hồi nhanh #{$reportId}",
                        'status'  => 'pending',
                        'summary' => (string) $rep['reporter_name'],
                    ],
                    'pending_confirmation' => buildPendingConfirmation(
                        $userId,
                        'quick_reply_fifo_report',
                        $cleanArgs,
                        "Xác nhận gửi phản hồi nhanh cho báo cáo #{$reportId}",
                        "Gửi tới {$rep['reporter_name']} ({$rep['reporter_email']}): \"{$replyMessage}\" [Trạng thái: {$newStatus}] — không công bố sự cố hệ thống."
                    ),
                    'message'              => "💬 **XÁC NHẬN PHẢN HỒI NHANH BÁO CÁO #{$reportId}**\n\n"
                        . "• Sinh viên: **{$rep['reporter_name']}** (`{$rep['reporter_email']}`)\n"
                        . "• Nội dung gửi: *\"{$replyMessage}\"*\n"
                        . "• Trạng thái sau phản hồi: **{$newStatus}** *(không công bố sự cố toàn hệ thống)*\n\n"
                        . "Nhấn **\"✅ Xác nhận thực thi\"** để lưu và gửi email cho sinh viên.",
                ];
            }

            $pdo->prepare('UPDATE incident_reports SET admin_note = :note, status = :st, updated_at = NOW() WHERE id = :id')
                ->execute([':note' => $replyMessage, ':st' => $newStatus, ':id' => $reportId]);

            $emailSent = false;
            $repEmail = trim((string) ($rep['reporter_email'] ?? ''));
            if (filter_var($repEmail, FILTER_VALIDATE_EMAIL)) {
                $mailRes = sendFifoQuickReplyEmail(
                    $repEmail,
                    (string) ($rep['reporter_name'] ?? 'Sinh viên UTH'),
                    $reportId,
                    (string) ($rep['title'] ?? ''),
                    (string) ($rep['service_name'] ?? 'Hệ thống chung'),
                    $replyMessage,
                    $newStatus
                );
                $emailSent = !empty($mailRes['ok']);
            }

            try {
                $ip = function_exists('getClientIpAddress') ? getClientIpAddress() : ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
                $pdo->prepare(
                    'INSERT INTO activity_logs (user_id, username, action, target_type, target_id, details, ip_address, created_at)
                     VALUES (:uid, :uname, "quick_reply_fifo_incident", "incident_report", :tid, :det, :ip, NOW())'
                )->execute([
                    ':uid'   => $userId > 0 ? $userId : null,
                    ':uname' => mb_substr((string) ($actor['username'] ?? 'admin'), 0, 80),
                    ':tid'   => $reportId,
                    ':det'   => "Trợ lý UTH gửi phản hồi nhanh cho báo cáo #{$reportId}: {$replyMessage}",
                    ':ip'    => substr((string) $ip, 0, 45),
                ]);
            } catch (Throwable $e) {
                error_log('[AI QuickReply Log Error] ' . $e->getMessage());
            }

            return [
                'ok'         => true,
                'refresh_ui' => true,
                'trace'      => [
                    'tool'    => 'quick_reply_fifo_report',
                    'label'   => "Đã phản hồi nhanh #{$reportId}",
                    'status'  => 'ok',
                    'summary' => $emailSent ? 'Đã gửi email SV' : 'Đã lưu phản hồi',
                ],
                'message'    => "✅ **ĐÃ GỬI PHẢN HỒI NHANH CHO BÁO CÁO #{$reportId}!**\n\n"
                    . "• Nội dung: *\"{$replyMessage}\"*\n"
                    . ($emailSent ? "• Đã gửi email thông báo tới `{$repEmail}` và cập nhật trong mục **Báo cáo đã gửi** của sinh viên." : "• Đã lưu phản hồi trong mục **Báo cáo đã gửi** của sinh viên."),
            ];
        }
    }

    return [
        'ok'      => false,
        'trace'   => ['tool' => $toolName, 'label' => $toolName, 'status' => 'error', 'summary' => 'Công cụ không hợp lệ'],
        'message' => '⚠️ Công cụ được yêu cầu không tồn tại.',
    ];
}

/**
 * Schema khai báo Function Calling gửi tới Google Gemini API theo quyền hạn vai trò.
 */
function buildGeminiFunctionDeclarations(string $role): array
{
    $all = [
        'check_service_status' => [
            'name'        => 'check_service_status',
            'description' => 'Kiểm tra trạng thái hoạt động trực tiếp và uptime 90 ngày của một dịch vụ hoặc toàn bộ dịch vụ CNTT UTH.',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'service_query' => ['type' => 'STRING', 'description' => 'Tên dịch vụ cần tra cứu (ví dụ: Wifi eduroam, LMS, Email). Để trống để xem tổng quan.'],
                ],
            ],
        ],
        'get_maintenance_schedule' => [
            'name'        => 'get_maintenance_schedule',
            'description' => 'Lấy lịch bảo trì hệ thống CNTT sắp tới, đang diễn ra hoặc đã hoàn tất.',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'scope' => ['type' => 'STRING', 'description' => 'upcoming, past hoặc all'],
                ],
            ],
        ],
        'check_my_reports' => [
            'name'        => 'check_my_reports',
            'description' => 'Tra cứu các báo cáo sự cố FIFO mà người dùng hiện tại đã gửi và thứ tự xử lý.',
        ],
        'create_incident_report' => [
            'name'        => 'create_incident_report',
            'description' => 'Tạo mới báo cáo sự cố vào hàng đợi FIFO. Bắt buộc hỏi vị trí/phòng học nếu sự cố thuộc Wifi eduroam.',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'service_name' => ['type' => 'STRING', 'description' => 'Tên dịch vụ bị sự cố'],
                    'title'        => ['type' => 'STRING', 'description' => 'Tiêu đề tóm tắt sự cố'],
                    'description'  => ['type' => 'STRING', 'description' => 'Mô tả chi tiết hiện tượng'],
                    'location'     => ['type' => 'STRING', 'description' => 'Phòng học / khu vực (bắt buộc với Wi-Fi)'],
                    'severity'     => ['type' => 'STRING', 'description' => 'low, medium, high hoặc critical'],
                ],
                'required'   => ['service_name', 'title'],
            ],
        ],
        'subscribe_notifications' => [
            'name'        => 'subscribe_notifications',
            'description' => 'Đăng ký nhận thông báo tự động qua email hoặc Slack Webhook cho người dùng hiện tại.',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'channel'  => ['type' => 'STRING', 'description' => 'email hoặc slack'],
                    'endpoint' => ['type' => 'STRING', 'description' => 'Địa chỉ email hoặc URL Slack'],
                ],
            ],
        ],
        'list_fifo_queue' => [
            'name'        => 'list_fifo_queue',
            'description' => '[Admin] Xem danh sách báo cáo sự cố trong hàng đợi ưu tiên FIFO.',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'status' => ['type' => 'STRING', 'description' => 'unresolved, resolved hoặc all'],
                ],
            ],
        ],
        'get_system_health_report' => [
            'name'        => 'get_system_health_report',
            'description' => '[Admin] Tổng hợp báo cáo vận hành hệ thống: SLA, dịch vụ, FIFO, khóa bảo trì, tài khoản.',
        ],
        'update_service_status' => [
            'name'        => 'update_service_status',
            'description' => '[Admin] Đề xuất đổi trạng thái dịch vụ CNTT (yêu cầu Admin bấm xác nhận).',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'service_name' => ['type' => 'STRING', 'description' => 'Tên dịch vụ'],
                    'new_status'   => ['type' => 'STRING', 'description' => 'operational, degraded, partial_outage, major_outage hoặc maintenance'],
                    'note'         => ['type' => 'STRING', 'description' => 'Lý do thay đổi'],
                ],
                'required'   => ['service_name', 'new_status'],
            ],
        ],
        'resolve_fifo_report' => [
            'name'        => 'resolve_fifo_report',
            'description' => '[Admin] Đề xuất cập nhật/hoàn thành báo cáo FIFO theo mã ID (yêu cầu Admin bấm xác nhận).',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'report_id'  => ['type' => 'INTEGER', 'description' => 'ID báo cáo FIFO'],
                    'status'     => ['type' => 'STRING', 'description' => 'in_progress, resolved hoặc rejected'],
                    'admin_note' => ['type' => 'STRING', 'description' => 'Ghi chú xử lý gửi cho sinh viên'],
                ],
                'required'   => ['report_id', 'status'],
            ],
        ],
        'toggle_maintenance_lock' => [
            'name'        => 'toggle_maintenance_lock',
            'description' => '[Admin] Đề xuất bật hoặc tắt khóa bảo trì tổng HTTP 503 cho cổng Sinh viên.',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'locked' => ['type' => 'BOOLEAN', 'description' => 'true để bật khóa, false để mở khóa'],
                ],
                'required'   => ['locked'],
            ],
        ],
        'create_maintenance_plan' => [
            'name'        => 'create_maintenance_plan',
            'description' => '[Admin] Đề xuất tạo lịch bảo trì mới cho dịch vụ.',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'title'        => ['type' => 'STRING', 'description' => 'Tiêu đề bảo trì'],
                    'service_name' => ['type' => 'STRING', 'description' => 'Dịch vụ ảnh hưởng'],
                    'description'  => ['type' => 'STRING', 'description' => 'Mô tả công việc'],
                ],
                'required'   => ['title'],
            ],
        ],
        'get_my_notifications' => [
            'name'        => 'get_my_notifications',
            'description' => 'Lấy các thông báo mới nhất của người dùng (sự cố đang mở, lịch bảo trì và phản hồi nhanh từ Admin trên báo cáo đã gửi).',
        ],
        'list_it_announcements' => [
            'name'        => 'list_it_announcements',
            'description' => '[Admin] Xem danh sách thông báo nội bộ do Phòng ban IT gửi về hệ thống.',
        ],
        'quick_reply_fifo_report' => [
            'name'        => 'quick_reply_fifo_report',
            'description' => '[Admin] Gửi phản hồi nhanh cho báo cáo sinh viên #ID khi lỗi nằm ở phía sinh viên (không công bố sự cố hệ thống). Luôn tạo thẻ xác nhận trước khi thực thi.',
            'parameters'  => [
                'type'       => 'OBJECT',
                'properties' => [
                    'report_id'     => ['type' => 'INTEGER', 'description' => 'ID báo cáo FIFO của sinh viên'],
                    'reply_message' => ['type' => 'STRING', 'description' => 'Nội dung giải đáp / hướng dẫn gửi cho sinh viên'],
                    'status'        => ['type' => 'STRING', 'description' => 'resolved, in_progress hoặc pending'],
                ],
                'required'   => ['report_id', 'reply_message'],
            ],
        ],
    ];

    $allowedNames = getAgentToolNamesForRole($role);
    $declarations = [];
    foreach ($allowedNames as $name) {
        if (isset($all[$name])) {
            $declarations[] = $all[$name];
        }
    }
    return $declarations;
}

/**
 * Gemini Native Function-Calling Agent Loop (tối đa 3 vòng gọi tool).
 *
 * @return ?array<string, mixed>
 */
function runGeminiAgentLoop(PDO $pdo, array $actor, string $userMessage, array $ctx, string $apiKey, array $history, string $model): ?array
{
    $contextText = buildAiContextSummary($ctx);
    $roleLabel   = $actor['role'] === 'admin' ? 'QUẢN TRỊ VIÊN' : ($actor['role'] === 'it_staff' ? 'PHÒNG BAN IT' : ($actor['role'] === 'student' ? "SINH VIÊN ({$actor['username']})" : 'KHÁCH'));

    $systemInstruction = <<<TEXT
Bạn là "Trợ lý UTH" – Trợ lý thông minh chính thức của Hệ thống UTH STATUS (Trường ĐH Giao thông Vận tải TP.HCM).
Người đang trò chuyện: {$roleLabel}.
Nguyên tắc bắt buộc:
1. Trò chuyện tự nhiên, thân thiện, hiểu linh hoạt tiếng Việt đời thường, viết tắt hoặc gõ sai chính tả nhẹ — KHÔNG bao giờ trả lời máy móc lặp lại 1 mẫu câu cứng nhắc.
2. Trong phạm vi quyền hạn của người dùng, hãy chủ động gọi công cụ (tool) đã cấp để tra cứu dữ liệu thật, kiểm tra thông báo, tạo báo cáo sự cố, đăng ký nhận thông báo hoặc điều phối hệ thống Admin (kể cả gửi phản hồi nhanh cho sinh viên khi lỗi xuất phát từ thiết bị cá nhân).
3. Không bịa đặt mã ID, số liệu hay sự cố ngoài kết quả từ dữ liệu hệ thống / tool. KHÔNG dùng nhãn trạng thái tiếng Anh thô (dùng: "Đang điều tra", "Đã xác định", "Đang theo dõi", "Đã giải quyết", "Nhẹ", "Lớn", "Nghiêm trọng").
4. Với thao tác ghi của Admin (đổi trạng thái dịch vụ, xử lý báo cáo FIFO, phản hồi nhanh, khóa tổng 503, tạo lịch bảo trì), gọi tool tương ứng — backend sẽ tạo thẻ xác nhận an toàn cho Admin bấm.
5. Nếu người dùng chỉ đang hỏi han bình thường, tâm sự nhẹ nhàng hoặc nhờ tư vấn cách tự khắc phục lỗi phía thiết bị, hãy trò chuyện linh hoạt, dễ hiểu, từng bước cụ thể.

BỐI CẢNH HIỆN TẠI:
{$contextText}
TEXT;

    $contents = [];
    foreach (array_slice($history, -8) as $turn) {
        $tRole = (($turn['role'] ?? '') === 'user') ? 'user' : 'model';
        $tText = trim((string) ($turn['text'] ?? ''));
        if ($tText !== '') {
            $contents[] = ['role' => $tRole, 'parts' => [['text' => $tText]]];
        }
    }
    $contents[] = ['role' => 'user', 'parts' => [['text' => $userMessage]]];

    $preferredModel = trim($model) !== '' ? trim($model) : 'gemini-3.5-flash-lite';
    $modelChain     = array_values(array_unique([$preferredModel, 'gemini-3.5-flash-lite', 'gemini-3.8-flash', 'gemini-2.5-flash', 'gemini-2.5-pro']));
    $declarations   = buildGeminiFunctionDeclarations((string) $actor['role']);
    $traces         = [];
    $refreshUi      = false;

    foreach ($modelChain as $activeModel) {
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . urlencode($activeModel) . ':generateContent?key=' . urlencode($apiKey);
        $stepContents = $contents;
        $stepTraces   = $traces;
        $modelFailed  = false;

        for ($step = 0; $step < 3; $step++) {
            $payload = [
                'contents'          => $stepContents,
                'systemInstruction' => ['parts' => [['text' => $systemInstruction]]],
                'tools'             => [['functionDeclarations' => $declarations]],
                'generationConfig'  => ['temperature' => 0.35, 'maxOutputTokens' => 2048],
            ];

            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER     => ['Content-Type: application/json; charset=UTF-8'],
                CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
                CURLOPT_TIMEOUT        => 25,
                CURLOPT_CONNECTTIMEOUT => 6,
                CURLOPT_SSL_VERIFYPEER => false,
            ]);
            $rawResp  = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($httpCode !== 200 || !is_string($rawResp)) {
                $errSnippet = '';
                if (is_string($rawResp) && $rawResp !== '') {
                    $errJson = json_decode($rawResp, true);
                    if (is_array($errJson) && !empty($errJson['error']['message'])) {
                        $errSnippet = ' - ' . mb_substr((string) $errJson['error']['message'], 0, 200, 'UTF-8');
                    }
                }
                error_log("[UTH AI Agent] Gemini model {$activeModel} returned HTTP {$httpCode}{$errSnippet}");
                $modelFailed = true;
                break;
            }
            $json = json_decode($rawResp, true);
            $parts = $json['candidates'][0]['content']['parts'] ?? null;
            if (!is_array($parts) || empty($parts)) {
                $modelFailed = true;
                break;
            }

            $functionCalls = [];
            $textBuffer    = [];
            foreach ($parts as $p) {
                if (!empty($p['functionCall']['name'])) {
                    $functionCalls[] = $p['functionCall'];
                } elseif (!empty($p['text'])) {
                    $textBuffer[] = (string) $p['text'];
                }
            }

            if (empty($functionCalls)) {
                $finalText = trim(implode("\n", $textBuffer));
                if ($finalText === '') {
                    $modelFailed = true;
                    break;
                }
                if (empty($stepTraces)) {
                    $stepTraces[] = [
                        'tool'    => 'read_live_system_context',
                        'label'   => 'Đọc ngữ cảnh hệ thống trực tiếp',
                        'status'  => 'ok',
                        'summary' => "{$ctx['services']['operational']}/{$ctx['services']['total']} dịch vụ hoạt động",
                    ];
                }
                return [
                    'success'     => true,
                    'message'     => $finalText,
                    'provider'    => 'gemini_agent',
                    'model'       => $activeModel,
                    'tool_traces' => $stepTraces,
                    'refresh_ui'  => $refreshUi,
                    'suggestions' => defaultSuggestionsForRole((string) $actor['role']),
                ];
            }

            $stepContents[] = ['role' => 'model', 'parts' => $parts];
            $responseParts = [];

            foreach ($functionCalls as $fc) {
                $fcName = (string) $fc['name'];
                $fcArgs = is_array($fc['args'] ?? null) ? $fc['args'] : [];
                $toolRes = executeAgentTool($pdo, $actor, $fcName, $fcArgs, false);

                if (!empty($toolRes['trace'])) {
                    $stepTraces[] = $toolRes['trace'];
                }
                if (!empty($toolRes['refresh_ui'])) {
                    $refreshUi = true;
                }
                if (!empty($toolRes['pending_confirmation']) || !empty($toolRes['needs_input'])) {
                    return [
                        'success'              => true,
                        'message'              => (string) ($toolRes['message'] ?? ''),
                        'provider'             => 'gemini_agent',
                        'model'                => $activeModel,
                        'tool_traces'          => $stepTraces,
                        'pending_confirmation' => $toolRes['pending_confirmation'] ?? null,
                        'refresh_ui'           => false,
                        'suggestions'          => $toolRes['suggestions'] ?? defaultSuggestionsForRole((string) $actor['role']),
                    ];
                }

                $responseParts[] = [
                    'functionResponse' => [
                        'name'     => $fcName,
                        'response' => [
                            'ok'      => !empty($toolRes['ok']),
                            'message' => (string) ($toolRes['message'] ?? ''),
                            'data'    => $toolRes['data'] ?? null,
                        ],
                    ],
                ];
            }

            $stepContents[] = ['role' => 'user', 'parts' => $responseParts];
        }

        if (!$modelFailed) {
            break;
        }
    }

    return null;
}

/**
 * Gợi ý câu lệnh Agent theo vai trò người dùng.
 *
 * @return string[]
 */
function defaultSuggestionsForRole(string $role): array
{
    if ($role === 'admin') {
        return [
            'Xem hàng đợi FIFO chờ xử lý',
            'Báo cáo tổng quan hệ thống hôm nay',
            'Thông báo từ Phòng ban IT',
            'Phản hồi nhanh báo cáo #1',
        ];
    }
    if ($role === 'student') {
        return [
            'Mình không vào được LMS',
            'Kiểm tra báo cáo của tôi',
            'Thông báo mới nhất của tôi',
            'Báo lỗi Wifi eduroam mất mạng ở Phòng A7.204',
        ];
    }
    return [
        '🎓 Cổng đăng ký tín chỉ có ổn định không?',
        '⚠️ Có dịch vụ nào đang gặp sự cố không?',
        '🛠️ Lịch bảo trì trong tuần tới?',
        '📶 Hướng dẫn kết nối Wi-Fi eduroam?',
    ];
}

/**
 * Trích xuất vị trí/phòng học từ câu lệnh tiếng Việt nếu có.
 */
function extractLocationFromCommand(string $rawMessage): string
{
    if (preg_match('/(?:ở|tại|khu\s+vực|tòa|phòng|tầng|\bo\b|\btai\b|\bkhu\s+vuc\b|\btoa\b|\bphong\b|\btang\b)\s+([^\n,;]{2,45})/iu', $rawMessage, $m)) {
        $full = trim((string) $m[0]);
        $loc  = preg_replace('/^(?:ở|tại|o|tai)\s+/iu', '', $full) ?? $full;
        $loc  = preg_split('/(,|;|với mô tả|với nội dung|voi mo ta|voi noi dung|\bdo bị\b|\bdo bi\b)/iu', $loc)[0] ?? $loc;
        return trim($loc);
    }
    return '';
}

/**
 * Bộ lập kế hoạch AI Agent nội bộ (chạy tức thì trên MySQL, không cần API key).
 *
 * @return array<string, mixed>
 */
function planAndRunDeterministicAgent(PDO $pdo, array $actor, string $message, array $ctx, array $history): array
{
    $norm = removeVietnameseAccents($message);
    $role = (string) ($actor['role'] ?? 'guest');

    // 1. Multi-turn slot filling: nếu lượt trước Agent vừa hỏi vị trí Wi-Fi và lượt này user nhập phòng/tầng
    if (!empty($history) && is_array($history)) {
        $lastBotText = '';
        for ($i = count($history) - 1; $i >= 0; $i--) {
            if (($history[$i]['role'] ?? '') !== 'user') {
                $lastBotText = removeVietnameseAccents((string) ($history[$i]['text'] ?? ''));
                break;
            }
        }
        $wasAskingWifiLocation = str_contains($lastBotText, 'vi tri') && str_contains($lastBotText, 'wi-fi');
        $looksLikeQuestionOrCmd = str_contains($norm, 'bao tri') || str_contains($norm, 'hoc phan') || str_contains($norm, 'hotline') || str_contains($norm, 'sla') || str_contains($norm, 'trang thai');
        if ($wasAskingWifiLocation && !$looksLikeQuestionOrCmd && mb_strlen(trim($message), 'UTF-8') <= 80) {
            $origTitle = '';
            for ($i = count($history) - 1; $i >= 0; $i--) {
                if (($history[$i]['role'] ?? '') === 'user') {
                    $origTitle = trim((string) ($history[$i]['text'] ?? ''));
                    break;
                }
            }
            $res = executeAgentTool($pdo, $actor, 'create_incident_report', [
                'service_name' => 'Wifi eduroam',
                'location'     => trim($message),
                'title'        => $origTitle !== '' ? mb_substr($origTitle, 0, 120) . ' - ' . trim($message) : ('Mất Wi-Fi eduroam tại ' . trim($message)),
                'description'  => ($origTitle !== '' ? $origTitle . ' | ' : '') . 'Vị trí: ' . trim($message),
                'severity'     => 'medium',
            ], false);

            return [
                'success'     => true,
                'message'     => (string) $res['message'],
                'provider'    => 'agent_planner',
                'model'       => 'UTH AI Agent v3.0',
                'tool_traces' => [$res['trace']],
                'refresh_ui'  => !empty($res['refresh_ui']),
                'actions'     => [['label' => '📋 Xem Báo Cáo Của Tôi', 'action' => 'askSuggestion', 'question' => 'Kiểm tra báo cáo của tôi']],
                'suggestions' => defaultSuggestionsForRole($role),
            ];
        }
    }

    // 2. ADMIN INTENTS (kiểm tra trước để chặn học viên cố gọi lệnh quản trị qua RBAC)
    // 2a. Bật / tắt Khóa bảo trì tổng
    if (
        preg_match('/\b(bat|mo|tat|huy)\b/', $norm)
        && (str_contains($norm, 'khoa bao tri') || str_contains($norm, 'khoa tong') || str_contains($norm, 'khoa web') || str_contains($norm, 'khoa cong'))
    ) {
        $turnOn = preg_match('/\b(tat|mo khoa|huy|go)\b/', $norm) !== 1;
        $res = executeAgentTool($pdo, $actor, 'toggle_maintenance_lock', ['locked' => $turnOn], false);
        return [
            'success'              => true,
            'message'              => (string) $res['message'],
            'provider'             => 'agent_planner',
            'model'                => 'UTH AI Agent v3.0',
            'tool_traces'          => [$res['trace']],
            'pending_confirmation' => $res['pending_confirmation'] ?? null,
            'refresh_ui'           => !empty($res['refresh_ui']),
            'suggestions'          => defaultSuggestionsForRole($role),
        ];
    }

    // 2a-bis. Phản hồi nhanh báo cáo sinh viên #ID (Admin)
    if (
        (str_contains($norm, 'phan hoi nhanh') || str_contains($norm, 'tra loi bao cao') || str_contains($norm, 'phan hoi bao cao'))
        && preg_match('/#?(\d{1,6})\b/', $message, $qrMatch)
    ) {
        $qrReportId = (int) $qrMatch[1];
        $replyText  = 'Qua kiểm tra, hệ thống UTH hoạt động bình thường. Bạn vui lòng xóa cache trình duyệt hoặc đăng nhập lại bằng tab ẩn danh để khắc phục.';
        if (preg_match('/(?:là|la|nội dung|noi dung|:)\s*(.+)$/iu', $message, $txtMatch)) {
            $candidate = trim((string) $txtMatch[1]);
            if ($candidate !== '') {
                $replyText = $candidate;
            }
        }
        $res = executeAgentTool($pdo, $actor, 'quick_reply_fifo_report', [
            'report_id'     => $qrReportId,
            'reply_message' => $replyText,
            'status'        => 'resolved',
        ], false);
        return [
            'success'              => true,
            'message'              => (string) $res['message'],
            'provider'             => 'agent_planner',
            'model'                => 'UTH AI Agent v3.0',
            'tool_traces'          => [$res['trace']],
            'pending_confirmation' => $res['pending_confirmation'] ?? null,
            'refresh_ui'           => !empty($res['refresh_ui']),
            'suggestions'          => defaultSuggestionsForRole($role),
        ];
    }

    // 2a-ter. Xem thông báo từ Phòng ban IT (Admin)
    if (str_contains($norm, 'thong bao phong it') || str_contains($norm, 'tin phong it') || str_contains($norm, 'thong bao tu phong ban it') || str_contains($norm, 'kenh phong it')) {
        $res = executeAgentTool($pdo, $actor, 'list_it_announcements', [], false);
        return [
            'success'     => true,
            'message'     => (string) $res['message'],
            'provider'    => 'agent_planner',
            'model'       => 'UTH AI Agent v3.0',
            'tool_traces' => [$res['trace']],
            'suggestions' => defaultSuggestionsForRole($role),
        ];
    }

    // 2b. Xử lý / hoàn thành báo cáo FIFO #ID
    if (
        preg_match('/\b(xu ly|hoan thanh|duyet|dong|tu choi)\b/', $norm)
        && (str_contains($norm, 'bao cao') || str_contains($norm, 'fifo') || preg_match('/#\d+/', $norm))
        && preg_match('/#?(\d{1,6})\b/', $message, $idMatch)
    ) {
        $reportId = (int) $idMatch[1];
        $newStatus = str_contains($norm, 'tu choi') ? 'rejected' : (str_contains($norm, 'dang xu ly') ? 'in_progress' : 'resolved');
        $adminNote = 'Đã kiểm tra và khắc phục xong.';
        if (preg_match('/(?:với ghi chú|voi ghi chu|ghi chú|ghi chu|note|nội dung|noi dung)\s*:?\s*(.+)$/iu', $message, $noteMatch)) {
            $adminNote = trim((string) $noteMatch[1]);
        }

        $res = executeAgentTool($pdo, $actor, 'resolve_fifo_report', [
            'report_id'  => $reportId,
            'status'     => $newStatus,
            'admin_note' => $adminNote,
        ], false);

        return [
            'success'              => true,
            'message'              => (string) $res['message'],
            'provider'             => 'agent_planner',
            'model'                => 'UTH AI Agent v3.0',
            'tool_traces'          => [$res['trace']],
            'pending_confirmation' => $res['pending_confirmation'] ?? null,
            'refresh_ui'           => !empty($res['refresh_ui']),
            'suggestions'          => defaultSuggestionsForRole($role),
        ];
    }

    // 2c. Đổi trạng thái dịch vụ ("Chuyển dịch vụ LMS sang bảo trì")
    if (
        preg_match('/\b(chuyen|dat|doi|cap nhat|set)\b/', $norm)
        && preg_match('/\b(sang|thanh|ve|to)\b/', $norm)
        && (str_contains($norm, 'bao tri') || str_contains($norm, 'hoat dong') || str_contains($norm, 'su co') || str_contains($norm, 'gian doan') || str_contains($norm, 'giam hieu nang') || str_contains($norm, 'maintenance') || str_contains($norm, 'operational'))
    ) {
        $newStatus = 'operational';
        if (str_contains($norm, 'bao tri') || str_contains($norm, 'maintenance')) {
            $newStatus = 'maintenance';
        } elseif (str_contains($norm, 'nghiem trong') || str_contains($norm, 'su co') || str_contains($norm, 'major')) {
            $newStatus = 'major_outage';
        } elseif (str_contains($norm, 'gian doan') || str_contains($norm, 'partial')) {
            $newStatus = 'partial_outage';
        } elseif (str_contains($norm, 'giam') || str_contains($norm, 'cham') || str_contains($norm, 'degraded')) {
            $newStatus = 'degraded';
        }

        $res = executeAgentTool($pdo, $actor, 'update_service_status', [
            'service_name' => $message,
            'new_status'   => $newStatus,
            'note'         => 'Điều phối qua UTH AI Agent',
        ], false);

        return [
            'success'              => true,
            'message'              => (string) $res['message'],
            'provider'             => 'agent_planner',
            'model'                => 'UTH AI Agent v3.0',
            'tool_traces'          => [$res['trace']],
            'pending_confirmation' => $res['pending_confirmation'] ?? null,
            'refresh_ui'           => !empty($res['refresh_ui']),
            'suggestions'          => defaultSuggestionsForRole($role),
        ];
    }

    // 2d. Tạo lịch bảo trì mới ("Tạo lịch bảo trì LMS ...")
    if (
        preg_match('/\b(tao|len lich|them)\b/', $norm)
        && str_contains($norm, 'bao tri')
        && !str_contains($norm, 'xem')
    ) {
        $res = executeAgentTool($pdo, $actor, 'create_maintenance_plan', [
            'title'        => trim($message),
            'service_name' => $message,
        ], false);

        return [
            'success'              => true,
            'message'              => (string) $res['message'],
            'provider'             => 'agent_planner',
            'model'                => 'UTH AI Agent v3.0',
            'tool_traces'          => [$res['trace']],
            'pending_confirmation' => $res['pending_confirmation'] ?? null,
            'refresh_ui'           => !empty($res['refresh_ui']),
            'suggestions'          => defaultSuggestionsForRole($role),
        ];
    }

    // 2e. Xem hàng đợi FIFO (Admin)
    if (
        (str_contains($norm, 'hang doi fifo') || str_contains($norm, 'fifo cho') || str_contains($norm, 'danh sach bao cao') || str_contains($norm, 'xem fifo'))
        && !str_contains($norm, 'cua toi')
    ) {
        $res = executeAgentTool($pdo, $actor, 'list_fifo_queue', ['status' => 'unresolved'], false);
        return [
            'success'     => true,
            'message'     => (string) $res['message'],
            'provider'    => 'agent_planner',
            'model'       => 'UTH AI Agent v3.0',
            'tool_traces' => [$res['trace']],
            'actions'     => [['label' => '📋 Mở Tab FIFO', 'action' => 'openIncidentModal']],
            'suggestions' => defaultSuggestionsForRole($role),
        ];
    }

    // 2f. Báo cáo tổng quan quản trị (bao gồm số lượng báo cáo FIFO đang chờ)
    if (
        str_contains($norm, 'bao cao tong quan')
        || str_contains($norm, 'suc khoe he thong')
        || str_contains($norm, 'thong ke quan tri')
        || (str_contains($norm, 'thong ke') && (str_contains($norm, 'he thong') || str_contains($norm, 'trang thai') || str_contains($norm, 'fifo')))
        || (str_contains($norm, 'fifo') && (str_contains($norm, 'bao nhieu') || str_contains($norm, 'so bao cao') || str_contains($norm, 'so luong') || str_contains($norm, 'dang cho')))
    ) {
        $res = executeAgentTool($pdo, $actor, 'get_system_health_report', [], false);
        return [
            'success'     => true,
            'message'     => (string) $res['message'],
            'provider'    => 'agent_planner',
            'model'       => 'UTH AI Agent v3.0',
            'tool_traces' => [$res['trace']],
            'suggestions' => defaultSuggestionsForRole($role),
        ];
    }

    // 3. STUDENT / USER AGENT TOOLS
    // 3a. Tra cứu báo cáo của tôi
    if (
        str_contains($norm, 'bao cao cua toi')
        || str_contains($norm, 'tien do bao cao')
        || str_contains($norm, 'bao cao toi da gui')
        || str_contains($norm, 'kiem tra bao cao')
    ) {
        $res = executeAgentTool($pdo, $actor, 'check_my_reports', [], false);
        return [
            'success'     => true,
            'message'     => (string) $res['message'],
            'provider'    => 'agent_planner',
            'model'       => 'UTH AI Agent v3.0',
            'tool_traces' => [$res['trace']],
            'actions'     => [['label' => '⚠️ Gửi Báo Cáo Mới', 'action' => 'openIncidentModal']],
            'suggestions' => defaultSuggestionsForRole($role),
        ];
    }

    // 3a-bis. Xem thông báo mới nhất / phản hồi của Admin
    if (
        str_contains($norm, 'thong bao cua toi')
        || str_contains($norm, 'thong bao moi')
        || str_contains($norm, 'phan hoi cua admin')
        || str_contains($norm, 'phan hoi moi')
    ) {
        $res = executeAgentTool($pdo, $actor, 'get_my_notifications', [], false);
        return [
            'success'     => true,
            'message'     => (string) $res['message'],
            'provider'    => 'agent_planner',
            'model'       => 'UTH AI Agent v3.0',
            'tool_traces' => [$res['trace']],
            'suggestions' => defaultSuggestionsForRole($role),
        ];
    }

    // 3b. Đăng ký nhận thông báo tự động
    if (
        preg_match('/\b(dang ky|bat|kich hoat)\b/', $norm)
        && (str_contains($norm, 'nhan thong bao') || str_contains($norm, 'thong bao email') || str_contains($norm, 'thong bao qua email') || str_contains($norm, 'slack'))
        && !str_contains($norm, 'huong dan')
        && !str_contains($norm, 'cach')
    ) {
        $channel  = str_contains($norm, 'slack') ? 'slack' : 'email';
        $endpoint = '';
        if ($channel === 'email' && preg_match('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', $message, $emMatch)) {
            $endpoint = $emMatch[0];
        } elseif ($channel === 'slack' && preg_match('#https://hooks\.slack\.com/\S+#', $message, $slMatch)) {
            $endpoint = $slMatch[0];
        }

        $res = executeAgentTool($pdo, $actor, 'subscribe_notifications', [
            'channel'  => $channel,
            'endpoint' => $endpoint,
        ], false);

        return [
            'success'     => true,
            'message'     => (string) $res['message'],
            'provider'    => 'agent_planner',
            'model'       => 'UTH AI Agent v3.0',
            'tool_traces' => [$res['trace']],
            'suggestions' => defaultSuggestionsForRole($role),
        ];
    }

    // 3c. Tạo báo cáo sự cố trực tiếp từ câu lệnh tự nhiên (chỉ khi có ý định hành động rõ ràng)
    $isQuestionGuide = str_contains($norm, 'huong dan') || str_contains($norm, 'cach ') || str_contains($norm, 'the nao') || str_contains($norm, 'gi khong') || str_contains($norm, 'on khong');
    $isReportCommand = !$isQuestionGuide && preg_match('/\b(bao loi|bao su co|bao hong|tao bao cao|gui bao cao|phan anh loi|bao mat mang)\b/', $norm) === 1;
    if ($isReportCommand) {
        $matchedSvc = matchServiceByName($pdo, $message);
        $svcName    = $matchedSvc ? (string) $matchedSvc['name'] : '';
        $location   = extractLocationFromCommand($message);

        $severity = 'medium';
        if (str_contains($norm, 'nghiem trong') || str_contains($norm, 'mat hoan toan') || str_contains($norm, 'sap')) {
            $severity = 'high';
        }

        $res = executeAgentTool($pdo, $actor, 'create_incident_report', [
            'service_name' => $svcName,
            'location'     => $location,
            'title'        => mb_substr(trim($message), 0, 140),
            'description'  => trim($message),
            'severity'     => $severity,
        ], false);

        return [
            'success'     => true,
            'message'     => (string) $res['message'],
            'provider'    => 'agent_planner',
            'model'       => 'UTH AI Agent v3.0',
            'tool_traces' => [$res['trace']],
            'refresh_ui'  => !empty($res['refresh_ui']),
            'actions'     => [['label' => '📋 Kiểm tra báo cáo của tôi', 'action' => 'askSuggestion', 'question' => 'Kiểm tra báo cáo của tôi']],
            'suggestions' => $res['suggestions'] ?? defaultSuggestionsForRole($role),
        ];
    }

    // 4. Fallback về Smart Live Context Engine (hiểu hội thoại tự nhiên & dữ liệu MySQL trực tiếp)
    $fallback = querySmartOfflineEngine($message, $ctx, $history, $actor);
    $fallback['tool_traces'] = [
        [
            'tool'    => 'read_live_system_context',
            'label'   => 'Truy vấn trạng thái MySQL trực tiếp',
            'status'  => 'ok',
            'summary' => "{$ctx['services']['operational']}/{$ctx['services']['total']} hoạt động • " . count($ctx['active_incidents']) . ' sự cố',
        ],
    ];
    return $fallback;
}

/**
 * Điểm vào chính cho UTH AI Agent:
 *  - Nếu có confirm_action -> xác thực HMAC & thực thi ngay
 *  - Ngược lại thử Gemini Native Function Calling (nếu có key) hoặc fallback Deterministic Agent Planner
 *
 * @param array<string, mixed>|null $confirmAction
 * @return array<string, mixed>
 */
function runUthAiAgent(
    PDO $pdo,
    array $actor,
    string $message,
    array $history,
    array $settings,
    ?array $confirmAction = null
): array {
    // Path 0: Xử lý xác nhận thao tác Admin (Human-in-the-Loop)
    if (is_array($confirmAction) && !empty($confirmAction['tool'])) {
        $verified = verifyAgentConfirmation($confirmAction, (int) ($actor['user_id'] ?? 0));
        if ($verified === null) {
            return [
                'success'     => false,
                'error'       => 'Mã xác nhận thao tác không hợp lệ hoặc đã hết hạn (quá 5 phút). Vui lòng yêu cầu AI Agent tạo lại.',
                'tool_traces' => [
                    ['tool' => 'verify_confirmation', 'label' => 'Xác minh chữ ký thao tác', 'status' => 'denied', 'summary' => 'Token hết hạn/sai'],
                ],
            ];
        }

        $toolRes = executeAgentTool($pdo, $actor, $verified['tool'], $verified['args'], true);
        return [
            'success'     => !empty($toolRes['ok']),
            'message'     => (string) ($toolRes['message'] ?? ''),
            'error'       => empty($toolRes['ok']) ? (string) ($toolRes['message'] ?? 'Không thể thực thi thao tác.') : null,
            'provider'    => 'agent_executor',
            'model'       => 'UTH AI Agent v3.0',
            'tool_traces' => !empty($toolRes['trace']) ? [$toolRes['trace']] : [],
            'refresh_ui'  => !empty($toolRes['refresh_ui']),
            'actions'     => [],
            'suggestions' => defaultSuggestionsForRole((string) ($actor['role'] ?? 'guest')),
        ];
    }

    $ctx           = getLiveSystemContext($pdo);
    $apiKey        = trim((string) ($settings['gemini_api_key'] ?? '')) ?: trim((string) (getenv('GEMINI_API_KEY') ?: getenv('UTH_GEMINI_API_KEY') ?: ''));
    $modelName     = trim((string) ($settings['gemini_model'] ?? '')) ?: 'gemini-3.5-flash-lite';
    $preferOffline = !empty($settings['prefer_smart_offline']);

    // Path 1: Gemini Function Calling (khi có API key & không ép offline)
    if ($apiKey !== '' && !$preferOffline) {
        $geminiAgentRes = runGeminiAgentLoop($pdo, $actor, $message, $ctx, $apiKey, $history, $modelName);
        if (is_array($geminiAgentRes) && !empty($geminiAgentRes['success'])) {
            return $geminiAgentRes;
        }
    }

    // Path 2: Built-in Deterministic Agent Planner (luôn hoạt động tức thì trên MySQL)
    return planAndRunDeterministicAgent($pdo, $actor, $message, $ctx, $history);
}
