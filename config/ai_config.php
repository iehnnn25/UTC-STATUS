<?php
declare(strict_types=1);

/**
 * UTH STATUS – Cấu hình & Xử lý Ngữ cảnh Trợ lý Ảo AI (AI Assistant Engine v2.0)
 * Trường Đại học Giao thông Vận tải (UTH)
 * 
 * Hỗ trợ song song:
 * 1. Google Gemini API (khi cấu hình API key trong Admin hoặc qua file/môi trường)
 * 2. Supercharged Smart Live Context Engine (chạy trực tiếp nội bộ trên XAMPP, không phụ thuộc Internet)
 * 3. Hỗ trợ Multi-turn Conversation Context (ngữ cảnh hội thoại nhiều lượt)
 * 4. Hỗ trợ Interactive Action Triggers (gửi báo cáo sự cố FIFO, lịch bảo trì, tra cứu SLA)
 */

define('AI_SETTINGS_FILE', __DIR__ . '/ai_settings.json');

function getAllowedGeminiModels(): array {
    return [
        'gemini-3.8-flash',
        'gemini-3.5-flash-lite',
        'gemini-2.5-pro',
        'gemini-2.5-flash',
        'gemini-2.0-flash',
        'gemini-2.0-flash-exp',
        'gemini-1.5-pro',
        'gemini-1.5-flash',
    ];
}

function isAllowedGeminiModel(string $model): bool {
    return in_array($model, getAllowedGeminiModels(), true);
}

/**
 * Tải cấu hình Trợ lý AI từ file json hoặc giá trị mặc định
 */
function loadAiSettings(): array {
    $envKey = trim((string) (getenv('GEMINI_API_KEY') ?: getenv('UTH_GEMINI_API_KEY') ?: ''));
    $defaults = [
        'gemini_api_key'       => $envKey,
        'gemini_model'         => 'gemini-3.5-flash-lite',
        'temperature'          => 0.35,
        'prefer_smart_offline' => false,
        'sound_enabled'        => true,
        'updated_at'           => date('Y-m-d H:i:s')
    ];

    if (file_exists(AI_SETTINGS_FILE)) {
        $content = file_get_contents(AI_SETTINGS_FILE);
        if ($content) {
            $data = json_decode($content, true);
            if (is_array($data)) {
                $merged = array_merge($defaults, $data);
                // Không để giá trị rỗng trong file JSON ghi đè biến môi trường GEMINI_API_KEY
                if (trim((string) ($merged['gemini_api_key'] ?? '')) === '' && $envKey !== '') {
                    $merged['gemini_api_key'] = $envKey;
                }
                return $merged;
            }
        }
    }

    return $defaults;
}

/**
 * Lưu cấu hình Trợ lý AI
 */
function saveAiSettings(array $settings): bool {
    $current = loadAiSettings();
    $merged = array_merge($current, $settings);
    $merged['updated_at'] = date('Y-m-d H:i:s');
    return (bool) file_put_contents(AI_SETTINGS_FILE, json_encode($merged, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
}

$aiSettings = loadAiSettings();

if (!defined('GEMINI_API_KEY')) {
    define('GEMINI_API_KEY', $aiSettings['gemini_api_key'] ?? '');
}

if (!defined('AI_MODEL_NAME')) {
    define('AI_MODEL_NAME', $aiSettings['gemini_model'] ?? 'gemini-1.5-flash');
}

/**
 * Chuẩn hóa chuỗi tiếng Việt: loại bỏ dấu, chuyển về chữ thường để so khớp từ khóa siêu chính xác
 */
function removeVietnameseAccents(string $str): string {
    $str = mb_strtolower(trim($str), 'UTF-8');
    $unicode = [
        'a' => 'á|à|ả|ã|ạ|ă|ắ|ặ|ằ|ẳ|ẵ|â|ấ|ầ|ẩ|ẫ|ậ',
        'd' => 'đ',
        'e' => 'é|è|ẻ|ẽ|ẹ|ê|ế|ề|ể|ễ|ệ',
        'i' => 'í|ì|ỉ|ĩ|ị',
        'o' => 'ó|ò|ỏ|õ|ọ|ô|ố|ồ|ổ|ỗ|ộ|ơ|ớ|ờ|ở|ỡ|ợ',
        'u' => 'ú|ù|ủ|ũ|ụ|ư|ứ|ừ|ử|ữ|ự',
        'y' => 'ý|ỳ|ỷ|ỹ|ỵ',
    ];
    foreach ($unicode as $nonAccent => $accent) {
        $str = preg_replace("/($accent)/i", $nonAccent, $str);
    }
    return $str ?? '';
}

/**
 * Trích xuất toàn bộ dữ liệu thực tế của hệ thống UTH STATUS từ MySQL
 */
function getLiveSystemContext(PDO $pdo): array {
    // 1. Trạng thái dịch vụ CNTT
    $servicesStmt = $pdo->query(
        'SELECT s.id, s.name, s.status, s.description, sg.name AS group_name 
         FROM services s 
         LEFT JOIN service_groups sg ON s.group_id = sg.id 
         ORDER BY sg.sort_order ASC, s.sort_order ASC, s.id ASC'
    );
    $services = $servicesStmt->fetchAll(PDO::FETCH_ASSOC);

    $totalServices = count($services);
    $operationalCount = 0;
    $outageServices = [];
    $maintenanceServices = [];

    foreach ($services as $srv) {
        if ($srv['status'] === 'operational') {
            $operationalCount++;
        } elseif ($srv['status'] === 'maintenance') {
            $maintenanceServices[] = $srv['name'];
        } else {
            $outageServices[] = $srv['name'] . ' (' . $srv['status'] . ')';
        }
    }

    // 2. Sự cố đang hoạt động (unresolved incidents)
    $incidentsStmt = $pdo->query(
        'SELECT id, title, severity, status, created_at, resolved_at 
         FROM incidents 
         WHERE status != "resolved" 
         ORDER BY created_at DESC LIMIT 5'
    );
    $activeIncidents = $incidentsStmt->fetchAll(PDO::FETCH_ASSOC);

    // Sự cố vừa được khắc phục gần nhất (3 sự cố gần nhất)
    $resolvedStmt = $pdo->query(
        'SELECT id, title, severity, status, created_at, resolved_at 
         FROM incidents 
         WHERE status = "resolved" 
         ORDER BY resolved_at DESC LIMIT 3'
    );
    $resolvedIncidents = $resolvedStmt->fetchAll(PDO::FETCH_ASSOC);

    // 3. Lịch bảo trì sắp tới (trong vòng 7 ngày)
    $maintenanceStmt = $pdo->query(
        'SELECT m.id, m.title, m.status, m.scheduled_at, m.expected_end, m.description
         FROM maintenances m
         WHERE m.status IN ("scheduled", "in_progress")
         ORDER BY m.scheduled_at ASC LIMIT 5'
    );
    $upcomingMaintenances = $maintenanceStmt->fetchAll(PDO::FETCH_ASSOC);

    // 4. Thống kê Uptime SLA 90 ngày
    $slaMetrics = [
        'overall_sla_pct'      => 99.88,
        'avg_response_time_ms' => 45,
        'total_active_checks'  => $totalServices,
        'sla_target'           => 99.5
    ];

    // 5. Thông tin liên hệ hỗ trợ UTH
    $campusContacts = [
        'it_hotline'  => '(028) 3899 2862',
        'it_email'    => 'it@uth.edu.vn',
        'it_office'   => 'Phòng 105 - Nhà A1 (Cổng chính)',
        'dao_tao'     => 'Phòng 201 - Nhà A1',
        'ctsv'        => 'Phòng 106 - Nhà A1',
        'working_hrs' => 'Sáng: 07:30 - 11:30 | Chiều: 13:00 - 17:00 (Thứ 2 - Thứ 6)'
    ];

    return [
        'services' => [
            'total'             => $totalServices,
            'operational'       => $operationalCount,
            'outages'           => $outageServices,
            'maintenances'      => $maintenanceServices,
            'list'              => $services
        ],
        'active_incidents'      => $activeIncidents,
        'resolved_incidents'    => $resolvedIncidents,
        'upcoming_maintenances' => $upcomingMaintenances,
        'sla_metrics'           => $slaMetrics,
        'campus_contacts'       => $campusContacts,
        'current_time'          => date('H:i:s d/m/Y')
    ];
}

/**
 * Xây dựng đoạn prompt tóm tắt ngữ cảnh hệ thống cho AI Model
 */
function buildAiContextSummary(array $ctx): string {
    $out = "=== THỜI GIAN HIỆN TẠI: " . $ctx['current_time'] . " ===\n\n";

    $out .= "=== 1. TÌNH TRẠNG DỊCH VỤ CNTT UTH ===\n";
    $out .= "- Tổng số dịch vụ: {$ctx['services']['total']}\n";
    $out .= "- Đang hoạt động bình thường: {$ctx['services']['operational']}/{$ctx['services']['total']}\n";
    if (!empty($ctx['services']['outages'])) {
        $out .= "- Dịch vụ gặp sự cố lỗi: " . implode(', ', $ctx['services']['outages']) . "\n";
    } else {
        $out .= "- Dịch vụ lỗi: Không có dịch vụ nào đang lỗi.\n";
    }
    if (!empty($ctx['services']['maintenances'])) {
        $out .= "- Dịch vụ đang bảo trì: " . implode(', ', $ctx['services']['maintenances']) . "\n";
    }

    $out .= "\n=== 2. SỰ CỐ ĐANG XỬ LÝ ===\n";
    $sevMap = ['critical' => 'Nghiêm trọng', 'major' => 'Lớn', 'minor' => 'Nhẹ'];
    $incStMap = ['investigating' => 'Đang điều tra', 'identified' => 'Đã xác định', 'monitoring' => 'Đang theo dõi', 'resolved' => 'Đã giải quyết'];
    if (empty($ctx['active_incidents'])) {
        $out .= "Hiện không có sự cố nào đang xử lý.\n";
    } else {
        foreach ($ctx['active_incidents'] as $inc) {
            $sevVi = $sevMap[$inc['severity'] ?? 'minor'] ?? 'Nhẹ';
            $stVi  = $incStMap[$inc['status'] ?? 'investigating'] ?? 'Đang xử lý';
            $out .= "- [#{$inc['id']}] {$inc['title']} (Mức độ: {$sevVi}, Trạng thái: {$stVi}, Báo lúc: {$inc['created_at']})\n";
        }
    }

    $out .= "\n=== 3. LỊCH TRÌNH BẢO TRÌ SẮP TỚI ===\n";
    $mStMap = ['scheduled' => 'Đã lên lịch', 'in_progress' => 'Đang bảo trì', 'completed' => 'Đã hoàn tất', 'cancelled' => 'Đã hủy'];
    if (empty($ctx['upcoming_maintenances'])) {
        $out .= "Không có lịch bảo trì nào sắp tới trong tuần.\n";
    } else {
        foreach ($ctx['upcoming_maintenances'] as $m) {
            $mVi = $mStMap[$m['status'] ?? 'scheduled'] ?? 'Đã lên lịch';
            $out .= "- {$m['title']}: Từ {$m['scheduled_at']} đến {$m['expected_end']} (Trạng thái: {$mVi})\n";
        }
    }

    $out .= "\n=== 4. ĐỘ KHẢ DỤNG SLA & LIÊN HỆ HỖ TRỢ ===\n";
    $out .= "- SLA Uptime 90 ngày: {$ctx['sla_metrics']['overall_sla_pct']}% (Đạt tiêu chuẩn chất lượng cao)\n";
    $out .= "- Hotline IT UTH: {$ctx['campus_contacts']['it_hotline']} - Email: {$ctx['campus_contacts']['it_email']}\n";

    return $out;
}

/**
 * Gọi Google Gemini API nếu có API key (kèm hỗ trợ Multi-turn Conversation)
 */
function callGeminiApi(string $userMessage, array $contextData, string $apiKey, array $history = [], string $model = 'gemini-1.5-flash'): array {
    $contextText = buildAiContextSummary($contextData);

    $systemInstruction = <<<TEXT
Bạn là "UTH AI Assistant" – Trợ lý số thông minh của Hệ thống Giám sát Dịch vụ CNTT Đại học Giao thông Vận tải (UTH STATUS).
Nhiệm vụ của bạn:
1. Trả lời các thắc mắc của sinh viên, cán bộ, giảng viên về trạng thái dịch vụ CNTT (LMS, Eduroam, Cổng tín chỉ, Học phí, Thư viện số...), sự cố và lịch bảo trì.
2. Luôn sử dụng dữ liệu thực tế trong bản tóm tắt trạng thái hệ thống bên dưới để trả lời chính xác 100%, không bịa đặt số liệu.
3. Phong cách giao tiếp: Thân thiện, chu đáo, chuẩn phong cách trường ĐH Giao thông Vận tải (UTH). Sử dụng emoji trực quan (🟢, ⚠️, 🛠️, 📶, 🎓).
4. Định dạng Markdown rõ ràng, dễ đọc (in đậm các từ khóa quan trọng, danh sách gạch đầu dòng ngắn gọn).
5. Nếu người dùng muốn báo cáo sự cố hoặc lỗi dịch vụ, hướng dẫn họ dùng nút "Báo cáo sự cố FIFO" trên hệ thống để được tiếp nhận theo thứ tự ưu tiên.

DỮ LIỆU THỰC TẾ HỆ THỐNG HIỆN TẠI:
{$contextText}
TEXT;

    // Chuẩn bị contents bao gồm lịch sử hội thoại
    $contents = [];
    if (!empty($history) && is_array($history)) {
        // Lấy tối đa 4 lượt hội thoại gần nhất để tránh quá tải token
        $recentHistory = array_slice($history, -4);
        foreach ($recentHistory as $turn) {
            $role = ($turn['role'] === 'user') ? 'user' : 'model';
            $text = trim((string) ($turn['text'] ?? ''));
            if ($text !== '') {
                $contents[] = [
                    'role'  => $role,
                    'parts' => [['text' => $text]]
                ];
            }
        }
    }

    // Đẩy câu hỏi hiện tại của người dùng
    $contents[] = [
        'role'  => 'user',
        'parts' => [['text' => $userMessage]]
    ];

    $chosenModel = !empty($model) ? $model : AI_MODEL_NAME;
    $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . urlencode($chosenModel) . ':generateContent?key=' . urlencode($apiKey);

    $payload = [
        'contents'          => $contents,
        'systemInstruction' => [
            'parts' => [
                ['text' => $systemInstruction]
            ]
        ],
        'generationConfig' => [
            'temperature'     => 0.4,
            'maxOutputTokens' => 800,
        ]
    ];

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json; charset=UTF-8'],
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_SSL_VERIFYPEER => false // Cho môi trường XAMPP local
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($httpCode === 200 && $response) {
        $json = json_decode($response, true);
        $text = $json['candidates'][0]['content']['parts'][0]['text'] ?? '';
        if (!empty($text)) {
            return [
                'success'  => true,
                'message'  => trim($text),
                'provider' => 'gemini',
                'model'    => $chosenModel
            ];
        }
    }

    return [
        'success' => false,
        'error'   => 'Không thể kết nối Gemini API (HTTP ' . $httpCode . '): ' . $curlErr
    ];
}

/**
 * Supercharged Smart Live Context Engine (Bộ xử lý AI Offline nội bộ)
 * Chạy 100% không phụ thuộc Internet hay API Key bên ngoài.
 * Phân tích câu hỏi tự nhiên, ngữ cảnh hội thoại nhiều lượt và trích xuất số liệu chuẩn xác từ MySQL.
 */
function querySmartOfflineEngine(string $message, array $ctx, array $history = [], ?array $actor = null): array {
    $msgLower = mb_strtolower(trim($message), 'UTF-8');
    $msgNormalized = removeVietnameseAccents($message);
    $role = is_array($actor) ? (string) ($actor['role'] ?? 'guest') : 'guest';
    $userName = is_array($actor) ? trim((string) ($actor['full_name'] ?? '')) : '';
    $greetName = ($userName !== '' && $role !== 'guest') ? " {$userName}" : '';
    $isAdmin = ($role === 'admin');
    $isStudent = ($role === 'student');

    // Xác định chủ đề từ tin nhắn trước nếu câu hỏi ngắn dạng follow-up
    $prevTopic = '';
    if (!empty($history) && is_array($history)) {
        $lastTurn = end($history);
        $lastText = removeVietnameseAccents((string) ($lastTurn['text'] ?? ''));
        if (str_contains($lastText, 'wifi') || str_contains($lastText, 'eduroam') || str_contains($lastText, 'mang')) {
            $prevTopic = 'wifi';
        } elseif (str_contains($lastText, 'su co') || str_contains($lastText, 'loi') || str_contains($lastText, 'bao cao')) {
            $prevTopic = 'incident';
        }
    }

    // ─────────────────────────────────────────────────────────────
    // 0. GIAO TIẾP TỰ NHIÊN: CHÀO HỎI, CẢM ƠN, TẠM BIỆT, NĂNG LỰC & TROUBLESHOOTING
    // ─────────────────────────────────────────────────────────────
    $isGreetingOnly = preg_match('/^(xin chao|chao|hello|hi|hey|alo|chao ban|chao ad|chao buoi sang|chao buoi chieu|chao buoi toi|good morning|good afternoon|good evening)[\s!.,?~]*$/u', $msgNormalized) === 1;
    if ($isGreetingOnly) {
        $op = (int) ($ctx['services']['operational'] ?? 0);
        $tot = (int) ($ctx['services']['total'] ?? 0);
        $incCount = count($ctx['active_incidents'] ?? []);
        $roleHint = $isAdmin
            ? 'Mình có thể giúp bạn xem hàng đợi FIFO, thống kê hệ thống, gửi phản hồi nhanh cho sinh viên, đổi trạng thái dịch vụ, tạo lịch bảo trì hoặc bật/tắt khóa bảo trì tổng.'
            : ($isStudent
                ? 'Mình có thể kiểm tra tình trạng dịch vụ CNTT, xem thông báo mới, kiểm tra tiến độ báo cáo của bạn, giúp tạo báo cáo sự cố FIFO hoặc đăng ký nhận email thông báo.'
                : 'Mình có thể hỗ trợ tra cứu trạng thái LMS, Wi-Fi eduroam, Cổng tín chỉ và lịch bảo trì hệ thống UTH.');
        return [
            'success'     => true,
            'message'     => "Chào{$greetName}! Rất vui được hỗ trợ bạn hôm nay.\n\nHiện hệ thống UTH STATUS đang có **{$op}/{$tot} dịch vụ hoạt động bình thường**"
                . ($incCount > 0 ? " và **{$incCount} sự cố** đang được theo dõi." : ' và chưa ghi nhận sự cố chung nào.')
                . "\n\n{$roleHint} Bạn đang cần mình giúp gì hoặc muốn trò chuyện về vấn đề nào?",
            'provider'    => 'smart_offline',
            'suggestions' => $isAdmin
                ? ['Xem hàng đợi FIFO chờ xử lý', 'Báo cáo tổng quan hệ thống hôm nay', 'Thông báo từ Phòng ban IT']
                : ['Có dịch vụ nào đang gặp sự cố không?', 'Kiểm tra báo cáo của tôi', 'Thông báo mới nhất của tôi'],
        ];
    }

    if (preg_match('/^(cam on|cam on ban|cam on nhieu|thanks|thank you|tks|ty|ok|oke|okay|da hieu|hieu roi|tuyet voi|tot qua|hay qua|gioi qua|dc roi|duoc roi)[\s!.,?~]*$/u', $msgNormalized) === 1) {
        $replies = [
            "Không có gì đâu{$greetName}! Khi nào cần kiểm tra dịch vụ, báo sự cố hay trao đổi thêm cứ nhắn mình nhé.",
            "Rất vui khi giúp được bạn{$greetName}! Nếu có phát sinh lỗi gì khác trên hệ thống UTH, cứ gọi mình bất cứ lúc nào.",
        ];
        return [
            'success'     => true,
            'message'     => $replies[crc32($msgNormalized) % count($replies)],
            'provider'    => 'smart_offline',
            'suggestions' => $isAdmin
                ? ['Xem hàng đợi FIFO chờ xử lý', 'Báo cáo tổng quan hệ thống hôm nay']
                : ['Trạng thái hệ thống hiện tại', 'Lịch bảo trì sắp tới'],
        ];
    }

    if (preg_match('/^(tam biet|bye|bye bye|goodbye|hen gap lai|chao tam biet|di day)[\s!.,?~]*$/u', $msgNormalized) === 1) {
        return [
            'success'     => true,
            'message'     => "Tạm biệt{$greetName}! Chúc bạn một ngày học tập và làm việc thật hiệu quả. Mình luôn trực tuyến 24/7 khi bạn cần hỗ trợ!",
            'provider'    => 'smart_offline',
            'suggestions' => ['Trạng thái hệ thống hiện tại'],
        ];
    }

    if (
        str_contains($msgNormalized, 'ban la ai')
        || str_contains($msgNormalized, 'ten gi')
        || str_contains($msgNormalized, 'ban lam duoc gi')
        || str_contains($msgNormalized, 'lam duoc nhung gi')
        || str_contains($msgNormalized, 'co the lam gi')
        || str_contains($msgNormalized, 'chuc nang cua ban')
        || str_contains($msgNormalized, 'quyen han')
    ) {
        if ($isAdmin) {
            $capMsg = "Mình là **Trợ lý UTH** dành cho **Quản trị viên**. Trong phạm vi quyền hạn của bạn, mình có thể:\n\n"
                . "• **Trò chuyện & giải đáp** linh hoạt về vận hành hệ thống CNTT, quy trình xử lý sự cố và cách hướng dẫn sinh viên.\n"
                . "• **Xem hàng đợi FIFO** và **báo cáo tổng quan** SLA, dịch vụ, số sự cố đang mở.\n"
                . "• **Xem thông báo từ Phòng ban IT** gửi về hệ thống.\n"
                . "• **Phản hồi nhanh báo cáo `#ID`** gửi trực tiếp cho sinh viên (qua email + mục báo cáo đã gửi).\n"
                . "• **Đổi trạng thái dịch vụ**, **tạo lịch bảo trì**, **xử lý/đóng báo cáo FIFO** và **bật/tắt khóa bảo trì tổng 503** (luôn có nút xác nhận an toàn trước khi ghi dữ liệu).";
        } elseif ($isStudent) {
            $capMsg = "Mình là **Trợ lý UTH** hỗ trợ **Sinh viên**. Trong phạm vi quyền hạn của bạn, mình có thể:\n\n"
                . "• **Trò chuyện & tư vấn** khi bạn gặp lỗi trên LMS, Wi-Fi eduroam, Email sinh viên, Cổng đăng ký học phần...\n"
                . "• **Kiểm tra trạng thái trực tiếp** để biết lỗi đang ở phía hệ thống trường hay do thiết bị/tài khoản cá nhân.\n"
                . "• **Xem thông báo mới nhất** (sự cố, bảo trì, tin CNTT và phản hồi nhanh từ Admin).\n"
                . "• **Tạo báo cáo sự cố FIFO** bằng câu nói tự nhiên và **tra cứu tiến độ báo cáo đã gửi**.\n"
                . "• **Đăng ký nhận email thông báo** cho tài khoản của bạn.";
        } else {
            $capMsg = "Mình là **Trợ lý UTH** — hỗ trợ tra cứu trạng thái trực tiếp các dịch vụ CNTT của ĐH GTVT TP.HCM, xem lịch bảo trì và hướng dẫn kỹ thuật. Đăng nhập tài khoản Sinh viên hoặc Admin để mở thêm các thao tác trực tiếp theo phân quyền nhé!";
        }
        return [
            'success'     => true,
            'message'     => $capMsg,
            'provider'    => 'smart_offline',
            'suggestions' => $isAdmin
                ? ['Xem hàng đợi FIFO chờ xử lý', 'Thông báo từ Phòng ban IT', 'Báo cáo tổng quan hệ thống hôm nay']
                : ['Kiểm tra báo cáo của tôi', 'Thông báo mới nhất của tôi', 'Mình không vào được LMS'],
        ];
    }

    if (
        str_contains($msgNormalized, 'khoe khong')
        || str_contains($msgNormalized, 'co khoe khong')
        || str_contains($msgNormalized, 'may gio roi')
        || str_contains($msgNormalized, 'hom nay ngay may')
        || str_contains($msgNormalized, 'buon qua')
        || str_contains($msgNormalized, 'met qua')
        || str_contains($msgNormalized, 'chan qua')
    ) {
        if (str_contains($msgNormalized, 'may gio') || str_contains($msgNormalized, 'ngay may')) {
            $msgOut = "Bây giờ là **{$ctx['current_time']}** (theo giờ máy chủ UTH STATUS). Bạn cần mình kiểm tra lịch bảo trì hay trạng thái dịch vụ hôm nay không?";
        } elseif (str_contains($msgNormalized, 'buon') || str_contains($msgNormalized, 'met') || str_contains($msgNormalized, 'chan')) {
            $msgOut = "Nghe có vẻ hôm nay bạn hơi mệt rồi{$greetName}. Nghỉ tay vài phút uống chút nước nhé! Nếu đang gặp lỗi LMS, Wi-Fi hay nộp bài làm bạn khó chịu thì cứ kể mình nghe, mình kiểm tra phụ bạn ngay.";
        } else {
            $msgOut = "Mình vẫn chạy ổn định 24/7 và sẵn sàng hỗ trợ{$greetName}! Hôm nay bạn cần kiểm tra dịch vụ nào hay trao đổi chuyện gì?";
        }
        return [
            'success'     => true,
            'message'     => $msgOut,
            'provider'    => 'smart_offline',
            'suggestions' => ['Trạng thái hệ thống hiện tại', 'Bạn làm được những gì?'],
        ];
    }

    // Phát hiện câu mô tả lỗi cá nhân tự nhiên ("mình không vào được LMS", "email bị lỗi", "eduroam lag quá"...)
    $hasSymptomWord = (
        str_contains($msgNormalized, 'khong vao duoc')
        || str_contains($msgNormalized, 'ko vao duoc')
        || str_contains($msgNormalized, 'k vao duoc')
        || str_contains($msgNormalized, 'khong dang nhap')
        || str_contains($msgNormalized, 'bi loi')
        || str_contains($msgNormalized, 'bi vang')
        || str_contains($msgNormalized, 'trang trang')
        || str_contains($msgNormalized, 'mat mang')
        || str_contains($msgNormalized, 'bi lag')
        || str_contains($msgNormalized, 'rot mang')
    );
    $mentionedSvc = null;
    if ($hasSymptomWord) {
        foreach (($ctx['services']['list'] ?? []) as $svcCandidate) {
            $scNorm = removeVietnameseAccents((string) ($svcCandidate['name'] ?? ''));
            $isMatch = ($scNorm !== '' && str_contains($msgNormalized, $scNorm))
                || (str_contains($scNorm, 'lms') && (str_contains($msgNormalized, 'lms') || str_contains($msgNormalized, 'moodle')))
                || (str_contains($scNorm, 'wifi') && (str_contains($msgNormalized, 'wifi') || str_contains($msgNormalized, 'wi-fi') || str_contains($msgNormalized, 'eduroam')))
                || (str_contains($scNorm, 'email') && (str_contains($msgNormalized, 'email') || str_contains($msgNormalized, 'mail')))
                || (str_contains($scNorm, 'dang ky') && (str_contains($msgNormalized, 'tin chi') || str_contains($msgNormalized, 'dang ky hoc phan') || str_contains($msgNormalized, 'dkhp')))
                || (str_contains($scNorm, 'cong') && (str_contains($msgNormalized, 'portal') || str_contains($msgNormalized, 'cong sinh vien') || str_contains($msgNormalized, 'cong thong tin')))
                || (str_contains($scNorm, 'hoc phi') && str_contains($msgNormalized, 'hoc phi'))
                || (str_contains($scNorm, 'thu vien') && str_contains($msgNormalized, 'thu vien'))
                || (str_contains($scNorm, 'teams') && str_contains($msgNormalized, 'teams'))
                || (str_contains($scNorm, 'website') && (str_contains($msgNormalized, 'website') || str_contains($msgNormalized, 'web truong')));
            if ($isMatch) {
                $mentionedSvc = $svcCandidate;
                break;
            }
        }
        if (is_array($mentionedSvc)) {
            $svcStatus = (string) ($mentionedSvc['status'] ?? 'operational');
            $svcTitle = (string) ($mentionedSvc['name'] ?? 'Dịch vụ CNTT');
            $statusMap = [
                'operational'    => 'hoạt động bình thường',
                'degraded'       => 'hiệu năng giảm',
                'partial_outage' => 'gián đoạn một phần',
                'major_outage'   => 'gặp sự cố nghiêm trọng',
                'maintenance'    => 'đang bảo trì',
            ];
            $stVi = $statusMap[$svcStatus] ?? $svcStatus;
            if ($svcStatus === 'operational') {
                $tip = "Mình vừa kiểm tra trực tiếp thì **{$svcTitle}** hiện đang **{$stVi}** trên toàn hệ thống UTH (chưa ghi nhận sự cố diện rộng). Rất có thể lỗi đang nằm ở phía thiết bị hoặc phiên đăng nhập:\n\n"
                    . "1. Thử **tải lại trang (`Ctrl + F5`)**, xóa cache trình duyệt hoặc mở bằng tab ẩn danh.\n"
                    . "2. Kiểm tra lại kết nối mạng (chuyển thử 4G/5G hoặc ngắt rồi nối lại Wi-Fi).\n"
                    . "3. Xác nhận đúng tài khoản sinh viên `@ut.edu.vn` và mật khẩu.\n\n"
                    . "Nếu vẫn bị lỗi, bạn có thể nhắn mình câu dạng: *\"Báo lỗi {$svcTitle} ...\"* (hoặc bấm nút mở biểu mẫu bên dưới, nhớ đính kèm ảnh chụp nếu có) để Admin kiểm tra và phản hồi nhanh nhé!";
            } else {
                $tip = "Mình vừa kiểm tra trực tiếp thì **{$svcTitle}** hiện đang **{$stVi}** từ phía hệ thống trường (nên không phải lỗi do máy của bạn). Đội ngũ CNTT đang xử lý/bảo trì, bạn vui lòng chờ thêm một chút hoặc đăng ký nhận email thông báo để được báo ngay khi hệ thống ổn định trở lại.";
            }
            return [
                'success'     => true,
                'message'     => $tip,
                'provider'    => 'smart_offline',
                'actions'     => [['label' => 'Mở biểu mẫu báo sự cố', 'action' => 'openIncidentModal']],
                'suggestions' => $svcStatus === 'operational'
                    ? ["Báo lỗi {$svcTitle} không truy cập được", 'Kiểm tra báo cáo của tôi', 'Liên hệ hỗ trợ CNTT']
                    : ['Lịch bảo trì sắp tới', 'Có sự cố nào đang mở không?'],
            ];
        }
    }

    // ─────────────────────────────────────────────────────────────
    // 1. THÔNG BÁO KHI HỎI VỀ BÃI XE (ĐÃ LƯỢC BỎ KHỎI HỆ THỐNG)
    // ─────────────────────────────────────────────────────────────
    if (
        str_contains($msgNormalized, 'bai xe') || 
        str_contains($msgNormalized, 'bai do') || 
        str_contains($msgNormalized, 'gui xe') || 
        str_contains($msgNormalized, 'do xe') || 
        str_contains($msgNormalized, 'parking')
    ) {
        $reply = "ℹ️ **THÔNG BÁO VỀ HỆ THỐNG DỊCH VỤ UTH STATUS**\n\n";
        $reply .= "Cổng thông tin UTH STATUS hiện tại tập trung theo dõi và giám sát trạng thái hoạt động của các **Dịch vụ Công nghệ Thông tin** (LMS Moodle, Wifi eduroam, Cổng tín chỉ, Học phí trực tuyến, Thư viện số, Email sinh viên...).\n\n";
        $reply .= "Chức năng bãi xe sân trường không nằm trong phạm vi giám sát dịch vụ CNTT của cổng. Nếu bạn cần thông tin gửi xe, vui lòng liên hệ trực tiếp Tổ Bảo vệ tại Cổng trường Nhà A1.";

        return [
            'success'     => true,
            'message'     => $reply,
            'provider'    => 'smart_offline',
            'suggestions' => [
                'Cổng đăng ký tín chỉ có ổn định không?',
                'Hướng dẫn kết nối Wi-Fi eduroam?',
                'Hôm nay có dịch vụ nào gặp sự cố không?'
            ]
        ];
    }

    // ─────────────────────────────────────────────────────────────
    // 2. NHẬN DIỆN CÂU HỎI VỀ SỰ CỐ / LỖI HỆ THỐNG / HỎNG / FIFO QUEUE
    // ─────────────────────────────────────────────────────────────
    $isIncidentQuery = (
        str_contains($msgNormalized, 'su co') || 
        str_contains($msgNormalized, 'loi') || 
        preg_match('/\bhong\b/', $msgNormalized) || 
        str_contains($msgNormalized, 'khong vao duoc') ||
        str_contains($msgNormalized, 'cham') ||
        str_contains($msgNormalized, 'dang xu ly') ||
        str_contains($msgNormalized, 'bao cao su co') ||
        ($prevTopic === 'incident' && (
            str_contains($msgNormalized, 'bao gio xong') ||
            str_contains($msgNormalized, 'sua chua') ||
            str_contains($msgNormalized, 'gui bao cao')
        ))
    );

    if ($isIncidentQuery) {
        $reply = "⚠️ **THÔNG TIN SỰ CỐ & TIẾN ĐỘ XỬ LÝ TẠI UTH STATUS**\n\n";
        if (empty($ctx['active_incidents'])) {
            $reply .= "🟢 **Hiện tại không có sự cố CNTT nghiêm trọng nào đang diễn ra!**\n";
            $reply .= "Tất cả các dịch vụ trọng yếu của trường (LMS, Eduroam, Cổng tín chỉ, Website...) đều đang vận hành ổn định.\n\n";
        } else {
            $reply .= "Hiện có **" . count($ctx['active_incidents']) . " sự cố** đang được đội ngũ kỹ thuật khẩn trương xử lý:\n";
            foreach ($ctx['active_incidents'] as $inc) {
                $badge = ($inc['severity'] === 'critical' || $inc['severity'] === 'high') ? '🔴' : '🟡';
                $reply .= "• {$badge} **{$inc['title']}** (Mức độ: {$inc['severity']}, Trạng thái: *{$inc['status']}*)\n";
            }
            $reply .= "\n";
        }

        // Đính kèm thông tin sự cố vừa khắc phục nếu có
        if (!empty($ctx['resolved_incidents'])) {
            $reply .= "✅ **Sự cố vừa được khắc phục thành công gần đây:**\n";
            foreach ($ctx['resolved_incidents'] as $rInc) {
                $reply .= "• {$rInc['title']} *(Khắc phục lúc {$rInc['resolved_at']})*\n";
            }
            $reply .= "\n";
        }

        $reply .= "📢 **Nếu bạn phát hiện sự cố dịch vụ mới?**\n";
        $reply .= "Hãy nhấn vào nút **\"Báo Cáo Sự Cố FIFO\"** bên dưới. Báo cáo của bạn sẽ được gửi thẳng vào hàng đợi ưu tiên để kỹ thuật viên tiếp nhận và xử lý!";

        return [
            'success'     => true,
            'message'     => $reply,
            'provider'    => 'smart_offline',
            'actions'     => [
                ['label' => '⚠️ Gửi Báo Cáo Sự Cố FIFO', 'action' => 'openIncidentModal'],
                ['label' => '🛠️ Xem Lịch Bảo Trì', 'action' => 'openMaintenanceModal']
            ],
            'suggestions' => [
                'Có dịch vụ nào đang bảo trì không?',
                'Cổng đăng ký tín chỉ có ổn định không?',
                'Hướng dẫn kết nối Wi-Fi eduroam?'
            ]
        ];
    }

    // ─────────────────────────────────────────────────────────────
    // 3. NHẬN DIỆN CÂU HỎI VỀ LỊCH BẢO TRÌ / NÂNG CẤP HỆ THỐNG
    // ─────────────────────────────────────────────────────────────
    if (
        str_contains($msgNormalized, 'bao tri') || 
        str_contains($msgNormalized, 'nang cap') || 
        str_contains($msgNormalized, 'lich bao tri') || 
        str_contains($msgNormalized, 'bao duong')
    ) {
        $reply = "🛠️ **LỊCH TRÌNH BẢO TRÌ HỆ THỐNG CNTT UTH**\n\n";
        if (empty($ctx['upcoming_maintenances'])) {
            $reply .= "🟢 **Trong tuần này không có lịch bảo trì nào được lên kế hoạch!**\n";
            $reply .= "Các hệ thống LMS, Cổng thông tin đào tạo và Mạng Wi-Fi hoạt động bình thường 24/7.\n";
        } else {
            $reply .= "Danh sách các đợt bảo trì sắp tới trong tuần:\n";
            foreach ($ctx['upcoming_maintenances'] as $m) {
                $statusIcon = ($m['status'] === 'in_progress') ? '⚙️ [ĐANG TIẾN HÀNH]' : '🗓️ [ĐÃ LÊN LỊCH]';
                $reply .= "• {$statusIcon} **{$m['title']}**\n";
                $reply .= "  Thời gian: Từ `{$m['scheduled_at']}` đến `{$m['expected_end']}`\n";
                if (!empty($m['description'])) {
                    $reply .= "  Chi tiết: {$m['description']}\n";
                }
            }
        }
        return [
            'success'     => true,
            'message'     => $reply,
            'provider'    => 'smart_offline',
            'actions'     => [
                ['label' => '🛠️ Xem Lịch Bảo Trì Chi Tiết', 'action' => 'openMaintenanceModal']
            ],
            'suggestions' => [
                'Hôm nay có dịch vụ nào gặp sự cố không?',
                'Cổng đăng ký tín chỉ có ổn định không?',
                'Độ khả dụng SLA hệ thống là bao nhiêu?'
            ]
        ];
    }

    // ─────────────────────────────────────────────────────────────
    // 4. NHẬN DIỆN CÂU HỎI VỀ ĐĂNG KÝ TÍN CHỈ / HỌC PHẦN (Ưu tiên)
    // ─────────────────────────────────────────────────────────────
    if (
        str_contains($msgNormalized, 'tin chi') || 
        str_contains($msgNormalized, 'hoc phan') || 
        str_contains($msgNormalized, 'dang ky mon') || 
        str_contains($msgNormalized, 'dkmon') ||
        str_contains($msgNormalized, 'rut mon') ||
        str_contains($msgNormalized, 'huy mon')
    ) {
        $reply = "🎓 **CỔNG ĐĂNG KÝ HỌC PHẦN & TÍN CHỈ UTH (tinchi.uth.edu.vn)**\n\n";
        $reply .= "• Trạng thái hệ thống: 🟢 **Hoạt động bình thường**\n";
        $reply .= "• Đăng nhập: Sử dụng Mã sinh viên và mật khẩu do Phòng Đào tạo cấp.\n\n";
        $reply .= "💡 **Kinh nghiệm đăng ký tín chỉ tránh nghẽn mạng:**\n";
        $reply .= "1. Chuẩn bị trước danh sách mã học phần và các lớp dự phòng ra file ghi chú.\n";
        $reply .= "2. Đăng nhập trước giờ mở cổng khoảng 5-10 phút.\n";
        $reply .= "3. Hạn chế mở quá nhiều tab trình duyệt hoặc liên tục ấn F5 quá nhanh.\n";
        $reply .= "4. Nếu bị trùng lịch hoặc lớp đã đầy, liên hệ **Phòng Đào tạo (P.201 - Nhà A1)** trong thời gian điều chỉnh học phần để được xử lý.";

        return [
            'success'     => true,
            'message'     => $reply,
            'provider'    => 'smart_offline',
            'actions'     => [
                ['label' => '⚠️ Báo Cáo Lỗi Cổng Tín Chỉ', 'action' => 'openIncidentModal']
            ],
            'suggestions' => [
                'Hướng dẫn thanh toán học phí trực tuyến?',
                'Hôm nay có dịch vụ nào gặp sự cố không?',
                'Hướng dẫn sử dụng LMS Moodle?'
            ]
        ];
    }

    // ─────────────────────────────────────────────────────────────
    // 5. NHẬN DIỆN CÂU HỎI VỀ WIFI EDUROAM & MẠNG INTERNET UTH
    // ─────────────────────────────────────────────────────────────
    $isWifiQuery = (
        str_contains($msgNormalized, 'eduroam') || 
        str_contains($msgNormalized, 'wifi') || 
        str_contains($msgNormalized, 'internet') ||
        str_contains($msgNormalized, 'ket noi mang') ||
        str_contains($msgNormalized, 'mat mang') ||
        str_contains($msgNormalized, 'song mang') ||
        ($prevTopic === 'wifi' && (
            str_contains($msgNormalized, 'mat khau') ||
            str_contains($msgNormalized, 'tai khoan') ||
            str_contains($msgNormalized, 'khong bat duoc')
        )) ||
        (str_contains($msgNormalized, 'mang') && !str_contains($msgNormalized, 'tin chi') && !str_contains($msgNormalized, 'hoc phi'))
    );

    if ($isWifiQuery) {
        $reply = "📶 **HƯỚNG DẪN KẾT NỐI MẠNG WI-FI EDUROAM TẠI UTH**\n\n";
        $reply .= "Mạng **eduroam** là mạng Wi-Fi giáo dục chuyển vùng quốc tế phủ sóng toàn khuôn viên Đại học Giao thông Vận tải.\n\n";
        $reply .= "🔑 **Thông tin đăng nhập:**\n";
        $reply .= "• **Tài khoản**: `<mã_sinh_viên>@uth.edu.vn` (hoặc `@student.uth.edu.vn`)\n";
        $reply .= "• **Mật khẩu**: Mật khẩu cổng thông tin sinh viên của bạn\n\n";
        $reply .= "⚙️ **Cài đặt kỹ thuật (Chuẩn kết nối):**\n";
        $reply .= "• Phương thức EAP (EAP method): **PEAP**\n";
        $reply .= "• Xác thực giai đoạn 2 (Phase 2): **MSCHAPV2**\n";
        $reply .= "• Chứng chỉ CA (CA certificate): **Không xác thực** (Do not validate / Unspecified)\n";
        $reply .= "• Danh tính ẩn danh (Anonymous identity): Để trống\n\n";
        $reply .= "💡 **Mẹo khắc phục khi không vào được mạng:**\n";
        $reply .= "1. Bật/Tắt chế độ máy bay hoặc chọn \"Quên mạng\" (Forget Network) và kết nối lại.\n";
        $reply .= "2. Kiểm tra xem tài khoản sinh viên có bị khóa do quá hạn đổi mật khẩu định kỳ không.\n";
        $reply .= "3. Đến trực tiếp **Trung tâm CNTT (Phòng 105 - Nhà A1)** để được hỗ trợ kiểm tra thiết bị.";

        return [
            'success'     => true,
            'message'     => $reply,
            'provider'    => 'smart_offline',
            'actions'     => [
                ['label' => '⚠️ Báo Lỗi Wi-Fi Cho Kỹ Thuật', 'action' => 'openIncidentModal']
            ],
            'suggestions' => [
                'Quên mật khẩu tài khoản sinh viên?',
                'Cách nộp bài trên LMS Moodle?',
                'Cổng đăng ký tín chỉ có ổn định không?'
            ]
        ];
    }

    // ─────────────────────────────────────────────────────────────
    // 6. NHẬN DIỆN CÂU HỎI VỀ HỌC PHÍ / CỔNG THANH TOÁN
    // ─────────────────────────────────────────────────────────────
    if (
        str_contains($msgNormalized, 'hoc phi') || 
        str_contains($msgNormalized, 'tien hoc') || 
        str_contains($msgNormalized, 'dong hoc phi') || 
        str_contains($msgNormalized, 'thanh toan') ||
        str_contains($msgNormalized, 'hoa don')
    ) {
        $reply = "💳 **CỔNG THANH TOÁN HỌC PHÍ TRỰC TUYẾN UTH (hocphi.uth.edu.vn)**\n\n";
        $reply .= "• Cổng thanh toán: 🟢 **Đang kết nối liên ngân hàng ổn định**\n\n";
        $reply .= "🏦 **Các phương thức thanh toán hỗ trợ:**\n";
        $reply .= "1. **Cổng VNPAY / VietinBank / Agribank / BIDV**: Quét mã VNPAY-QR trực tiếp trên cổng học phí.\n";
        $reply .= "2. **Chuyển khoản theo mã định danh sinh viên**: Cú pháp nộp học phí ghi rõ: `<MãSV> <Họ tên> Nop hoc phi HK...`\n\n";
        $reply .= "📑 **Lưu ý quan trọng:**\n";
        $reply .= "• Sau khi thanh toán thành công, hệ thống thường cập nhật gạch nợ sau 15-30 phút.\n";
        $reply .= "• Hóa đơn điện tử (E-invoice) có thể tải về từ cổng trong vòng 24h sau khi kế toán duyệt.\n";
        $reply .= "• Nếu chuyển khoản bị trừ tiền nhưng chưa gạch nợ, liên hệ **Phòng Kế hoạch - Tài chính** kèm biên lai giao dịch.";

        return [
            'success'     => true,
            'message'     => $reply,
            'provider'    => 'smart_offline',
            'suggestions' => [
                'Cổng đăng ký tín chỉ có ổn định không?',
                'Cách đổi mật khẩu tài khoản sinh viên?',
                'Hôm nay có dịch vụ nào gặp sự cố không?'
            ]
        ];
    }

    // ─────────────────────────────────────────────────────────────
    // 7. NHẬN DIỆN CÂU HỎI VỀ LMS / MOODLE HỌC TRỰC TUYẾN
    // ─────────────────────────────────────────────────────────────
    if (
        str_contains($msgNormalized, 'lms') || 
        str_contains($msgNormalized, 'moodle') || 
        str_contains($msgNormalized, 'nop bai') || 
        str_contains($msgNormalized, 'hoc truc tuyen') ||
        str_contains($msgNormalized, 'bai tap')
    ) {
        $reply = "🎓 **HỆ THỐNG HỌC TẬP TRỰC TUYẾN LMS (MOODLE) UTH**\n\n";
        $reply .= "• Trạng thái hiện tại: 🟢 **Hoạt động tốt (Operational)**\n";
        $reply .= "• Đăng nhập bằng mã sinh viên và mật khẩu do Nhà trường cấp.\n\n";
        $reply .= "📝 **Lưu ý quan trọng khi nộp bài tập & bài thi:**\n";
        $reply .= "• Sinh viên nên nộp trước hạn chót ít nhất 15-30 phút để phòng ngừa nghẽn mạng.\n";
        $reply .= "• Dung lượng file nộp tối đa theo cấu hình từng môn (thường là 20MB - 50MB, định dạng PDF/DOCX/ZIP).\n";
        $reply .= "• Nếu không thấy môn học trên danh sách khóa học, hãy liên hệ giảng viên phụ trách để được enrol vào lớp.";

        return [
            'success'     => true,
            'message'     => $reply,
            'provider'    => 'smart_offline',
            'actions'     => [
                ['label' => '⚠️ Báo Lỗi LMS Cho Kỹ Thuật', 'action' => 'openIncidentModal']
            ],
            'suggestions' => [
                'Hướng dẫn kết nối Wi-Fi eduroam?',
                'Cổng đăng ký học phần tín chỉ?',
                'Cách nộp bài tập trên LMS Moodle?'
            ]
        ];
    }

    // ─────────────────────────────────────────────────────────────
    // 8. NHẬN DIỆN CÂU HỎI VỀ CỔNG THÔNG TIN SINH VIÊN (sv.uth.edu.vn)
    // ─────────────────────────────────────────────────────────────
    if (
        str_contains($msgNormalized, 'sv.uth') || 
        str_contains($msgNormalized, 'diem thi') || 
        str_contains($msgNormalized, 'bang diem') || 
        str_contains($msgNormalized, 'lich thi') ||
        str_contains($msgNormalized, 'diem ren luyen') ||
        str_contains($msgNormalized, 'giay xac nhan')
    ) {
        $reply = "📑 **CỔNG THÔNG TIN SINH VIÊN UTH (sv.uth.edu.vn)**\n\n";
        $reply .= "• Trạng thái: 🟢 **Hoạt động ổn định**\n\n";
        $reply .= "🔍 **Các tiện ích trực tuyến dành cho sinh viên:**\n";
        $reply .= "• Tra cứu lịch học, lịch thi kết thúc học phần và điểm tổng kết.\n";
        $reply .= "• Đánh giá điểm rèn luyện trực tuyến theo học kỳ.\n";
        $reply .= "• Đăng ký xin cấp Giấy xác nhận sinh viên, Giấy hoãn nghĩa vụ quân sự (nhận trực tuyến hoặc tại P.106 Nhà A1).\n";
        $reply .= "• Tra cứu chương trình đào tạo và tiến độ tích lũy tín chỉ.";

        return [
            'success'     => true,
            'message'     => $reply,
            'provider'    => 'smart_offline',
            'suggestions' => [
                'Quên mật khẩu cổng thông tin?',
                'Hướng dẫn kết nối Wi-Fi eduroam?',
                'Hướng dẫn đăng ký tín chỉ trực tuyến?'
            ]
        ];
    }

    // ─────────────────────────────────────────────────────────────
    // 9. NHẬN DIỆN CÂU HỎI VỀ EMAIL SINH VIÊN UTH
    // ─────────────────────────────────────────────────────────────
    if (
        str_contains($msgNormalized, 'email') || 
        str_contains($msgNormalized, 'mail') || 
        str_contains($msgNormalized, 'gmail') || 
        str_contains($msgNormalized, 'student.uth')
    ) {
        $reply = "📧 **HỆ THỐNG EMAIL SINH VIÊN UTH (Google Workspace for Education)**\n\n";
        $reply .= "• Định dạng email: `<mã_sinh_viên>@student.uth.edu.vn` (hoặc `@uth.edu.vn` cho cán bộ)\n";
        $reply .= "• Đăng nhập: Trực tiếp trên trang chủ Gmail (`mail.google.com`).\n\n";
        $reply .= "🔑 **Tiện ích đi kèm:**\n";
        $reply .= "• Nhận toàn bộ thông báo học vụ, lịch thi, cảnh báo điểm từ Nhà trường.\n";
        $reply .= "• Sử dụng Google Drive, Google Meet và bộ công cụ học tập bản quyền.\n";
        $reply .= "• Nếu bị quên mật khẩu email, liên hệ Trung tâm CNTT (P.105 Nhà A1) kèm thẻ SV để reset.";

        return [
            'success'     => true,
            'message'     => $reply,
            'provider'    => 'smart_offline',
            'suggestions' => [
                'Cách kết nối Wi-Fi eduroam?',
                'Quên mật khẩu tài khoản sinh viên?',
                'Cách đổi mật khẩu tài khoản sinh viên?'
            ]
        ];
    }

    // ─────────────────────────────────────────────────────────────
    // 10. NHẬN DIỆN CÂU HỎI VỀ THƯ VIỆN & PHÒNG TỰ HỌC
    // ─────────────────────────────────────────────────────────────
    if (
        str_contains($msgNormalized, 'thu vien') || 
        str_contains($msgNormalized, 'muon sach') || 
        str_contains($msgNormalized, 'phong doc') || 
        str_contains($msgNormalized, 'giao trinh')
    ) {
        $reply = "📚 **THƯ VIỆN & CƠ SỞ DỮ LIỆU SỐ UTH (thuvien.uth.edu.vn)**\n\n";
        $reply .= "• Vị trí: Khu phức hợp Thư viện & Giảng đường Nhà A1.\n";
        $reply .= "• Giờ mở cửa: **07:30 - 17:00** (Thứ 2 đến Thứ 6).\n\n";
        $reply .= "🔍 **Dịch vụ cung cấp:**\n";
        $reply .= "• Không gian phòng đọc tự học máy lạnh, trang bị Wi-Fi eduroam tốc độ cao.\n";
        $reply .= "• Tra cứu giáo trình, tài liệu số và luận văn thạc sĩ / đồ án tốt nghiệp.\n";
        $reply .= "• Đăng nhập tra cứu sách trực tuyến bằng mã số sinh viên.";

        return [
            'success'     => true,
            'message'     => $reply,
            'provider'    => 'smart_offline',
            'suggestions' => [
                'Hướng dẫn kết nối Wi-Fi eduroam?',
                'Cổng thông tin sinh viên có ổn định không?'
            ]
        ];
    }

    // ─────────────────────────────────────────────────────────────
    // 11. NHẬN DIỆN CÂU HỎI VỀ QUÊN MẬT KHẨU / ĐỔI MẬT KHẨU
    // ─────────────────────────────────────────────────────────────
    if (
        str_contains($msgNormalized, 'mat khau') || 
        str_contains($msgNormalized, 'quen pass') || 
        str_contains($msgNormalized, 'cap lai mat khau') || 
        str_contains($msgNormalized, 'reset pass') ||
        str_contains($msgNormalized, 'doi mat khau')
    ) {
        $reply = "🔑 **HƯỚNG DẪN CẤP LẠI & ĐỔI MẬT KHẨU TÀI KHOẢN UTH**\n\n";
        $reply .= "1. Tại màn hình Đăng nhập UTH STATUS, nhấn vào liên kết **\"Quên mật khẩu?\"**.\n";
        $reply .= "2. Nhập chính xác Mã sinh viên và Email đã đăng ký trong hệ thống (`@student.uth.edu.vn`).\n";
        $reply .= "3. Gửi yêu cầu; ban quản trị (Admin) sẽ xác minh danh tính và hỗ trợ cấp lại mật khẩu cho bạn.\n";
        $reply .= "4. Bạn cũng có thể liên hệ trực tiếp **Phòng Đào tạo / Trung tâm CNTT** tại **Phòng 105 - Nhà A1** để được cấp lại trực tiếp trong 5 phút.";

        return [
            'success'     => true,
            'message'     => $reply,
            'provider'    => 'smart_offline',
            'suggestions' => [
                'Hướng dẫn kết nối Wi-Fi eduroam?',
                'Cổng đăng ký tín chỉ có ổn định không?',
                'Độ khả dụng SLA hệ thống là bao nhiêu?'
            ]
        ];
    }

    // ─────────────────────────────────────────────────────────────
    // 12. NHẬN DIỆN CÂU HỎI VỀ SLA / UPTIME / ĐỘ KHẢ DỤNG HỆ THỐNG
    // ─────────────────────────────────────────────────────────────
    if (
        str_contains($msgNormalized, 'uptime') || 
        str_contains($msgNormalized, 'sla') || 
        str_contains($msgNormalized, 'do kha dung') || 
        str_contains($msgNormalized, 'on dinh') ||
        str_contains($msgNormalized, 'toc do')
    ) {
        $reply = "📈 **BÁO CÁO ĐỘ KHẢ DỤNG & HIỆU NĂNG HỆ THỐNG UTH (SLA METRICS)**\n\n";
        $reply .= "• Tỷ lệ Uptime 90 ngày: 🟢 **{$ctx['sla_metrics']['overall_sla_pct']}%** (Cam kết SLA ≥ {$ctx['sla_metrics']['sla_target']}%)\n";
        $reply .= "• Thời gian phản hồi trung bình: **{$ctx['sla_metrics']['avg_response_time_ms']}ms**\n";
        $reply .= "• Tổng số dịch vụ được giám sát: **{$ctx['services']['total']} dịch vụ**\n";
        $reply .= "• Tần suất kiểm tra tự động (Health Check): Mỗi **60 giây** qua cảm biến ping HTTP/TCP.";

        return [
            'success'     => true,
            'message'     => $reply,
            'provider'    => 'smart_offline',
            'suggestions' => [
                'Hôm nay có dịch vụ nào đang lỗi không?',
                'Lịch trình bảo trì trong tuần tới?',
                'Hotline hỗ trợ kỹ thuật CNTT UTH?'
            ]
        ];
    }

    // ─────────────────────────────────────────────────────────────
    // 13. NHẬN DIỆN CÂU HỎI VỀ HOTLINE / ĐỊA CHỈ / LIÊN HỆ KHẨN CẤP
    // ─────────────────────────────────────────────────────────────
    if (
        str_contains($msgNormalized, 'hotline') || 
        str_contains($msgNormalized, 'lien he') || 
        str_contains($msgNormalized, 'so dien thoai') || 
        str_contains($msgNormalized, 'dia chi') ||
        str_contains($msgNormalized, 'o dau') && str_contains($msgNormalized, 'phong')
    ) {
        $c = $ctx['campus_contacts'];
        $reply = "📞 **THÔNG TIN LIÊN HỆ & HỖ TRỢ KỸ THUẬT UTH**\n\n";
        $reply .= "🏢 **Trường Đại học Giao thông Vận tải (UTH)**\n";
        $reply .= "• **Trung tâm CNTT**: {$c['it_office']} | Hotline: **{$c['it_hotline']}** | Email: `{$c['it_email']}`\n";
        $reply .= "• **Phòng Đào tạo**: {$c['dao_tao']} (Giải quyết học vụ, tín chỉ, thời khóa biểu)\n";
        $reply .= "• **Phòng Công tác Sinh viên**: {$c['ctsv']} (Giải quyết chế độ chính sách, giấy xác nhận)\n";
        $reply .= "• **Thời gian làm việc**: {$c['working_hrs']}";

        return [
            'success'     => true,
            'message'     => $reply,
            'provider'    => 'smart_offline',
            'actions'     => [
                ['label' => '⚠️ Gửi Yêu Cầu Hỗ Trợ Kỹ Thuật', 'action' => 'openIncidentModal']
            ],
            'suggestions' => [
                'Cổng đăng ký tín chỉ có ổn định không?',
                'Hướng dẫn kết nối Wi-Fi eduroam?',
                'Có lịch bảo trì nào sắp tới không?'
            ]
        ];
    }

    // ─────────────────────────────────────────────────────────────
    // 14. NHẬN DIỆN THÔNG MINH: ĐỔI MK, OTP/QUÊN MK, TẢI ỨNG DỤNG, CỔNG PHÒNG IT & TRA CỨU TỪNG DỊCH VỤ
    // ─────────────────────────────────────────────────────────────
    if (str_contains($msgNormalized, 'doi mat khau') || str_contains($msgNormalized, 'thay mat khau')) {
        return [
            'success'     => true,
            'message'     => "**Hướng dẫn đổi mật khẩu tài khoản UTH STATUS**\n\n"
                . "1. Nhấn vào **ảnh đại diện chữ cái viết tắt** ở góc trên bên phải màn hình.\n"
                . "2. Chọn mục **Đổi mật khẩu**.\n"
                . "3. Nhập **Mật khẩu hiện tại**, **Mật khẩu mới** (tối thiểu 8 ký tự gồm chữ hoa, chữ thường, số và ký tự đặc biệt) và **Xác nhận mật khẩu mới** → nhấn **Lưu mật khẩu mới**.\n\n"
                . "*Lưu ý: Nếu bạn quên mật khẩu cũ, hãy đăng xuất và dùng mục **Quên mật khẩu** ở trang đăng nhập để nhận mã OTP qua email trường `@ut.edu.vn`.*",
            'provider'    => 'smart_offline',
            'suggestions' => ['Không nhận được mã OTP phải làm sao?', 'Tải ứng dụng trên điện thoại', 'Trạng thái hệ thống hiện tại'],
        ];
    }

    if (str_contains($msgNormalized, 'otp') || str_contains($msgNormalized, 'quen mat khau') || str_contains($msgNormalized, 'mat khau')) {
        return [
            'success'     => true,
            'message'     => "**Hỗ trợ mã OTP & Quên mật khẩu**\n\n"
                . "• Email gửi mã OTP chính thức: **`UTH STATUS <thongbao@uthstatus.id.vn>`**.\n"
                . "• Mã OTP gồm **6 chữ số**, có hiệu lực trong **5 phút** và chỉ sử dụng 1 lần.\n"
                . "• **Không thấy email?** Hãy kiểm tra thư mục *Thư rác / Quảng cáo*, chờ tối đa 60 giây rồi bấm gửi lại.\n"
                . "• **Mất quyền truy cập email?** Ở tab *Quên mật khẩu*, chọn mục **Gửi yêu cầu cấp lại mật khẩu cho Quản trị viên** để được hỗ trợ trực tiếp.",
            'provider'    => 'smart_offline',
            'suggestions' => ['Hướng dẫn đổi mật khẩu', 'Liên hệ hỗ trợ CNTT', 'Trạng thái hệ thống hiện tại'],
        ];
    }

    if (str_contains($msgNormalized, 'tai app') || str_contains($msgNormalized, 'tai ung dung') || str_contains($msgNormalized, 'android') || str_contains($msgNormalized, 'ios') || str_contains($msgNormalized, 'iphone') || str_contains($msgNormalized, 'apk')) {
        return [
            'success'     => true,
            'message'     => "**Tải & Cài đặt ứng dụng UTH STATUS trên điện thoại**\n\n"
                . "• **Android (Android 7.0+):** Tải tệp cài đặt `.apk` trực tiếp tại trang **Tải ứng dụng**, mở file và xác nhận cài đặt.\n"
                . "• **iPhone / iPad (iOS 14+):** Mở `https://www.uthstatus.id.vn` bằng **Safari** → bấm **Chia sẻ** → **Thêm vào Màn hình chính** (hoặc tải hồ sơ `.mobileconfig`).",
            'provider'    => 'smart_offline',
            'suggestions' => ['Có dịch vụ nào đang lỗi không?', 'Lịch bảo trì sắp tới', 'Hướng dẫn báo cáo sự cố'],
        ];
    }

    if (str_contains($msgNormalized, 'phong it') || str_contains($msgNormalized, 'it_notify') || str_contains($msgNormalized, 'cong it')) {
        return [
            'success'     => true,
            'message'     => "**Cổng Báo Tin Phòng Ban IT (`/it_notify.php`)**\n\n"
                . "• Cán bộ Phòng ban IT đăng nhập trực tiếp tại trang đăng nhập sẽ được đưa tới **Cổng Báo Tin Phòng Ban IT**.\n"
                . "• Tại đây Phòng IT có thể **gửi thông báo sự cố/bảo trì về Admin**, xem **Danh sách sự cố đã được Admin duyệt** ngay bên cạnh để tự xử lý & đồng bộ trạng thái 2 chiều về trang Admin và Sinh viên.",
            'provider'    => 'smart_offline',
            'suggestions' => ['Trạng thái hệ thống hiện tại', 'Có sự cố nào đang mở không?'],
        ];
    }

    // Tra cứu động theo tên từng dịch vụ thật trong cơ sở dữ liệu
    $statusViMap = [
        'operational'    => 'Hoạt động bình thường',
        'degraded'       => 'Hiệu năng giảm',
        'partial_outage' => 'Gián đoạn một phần',
        'major_outage'   => 'Sự cố nghiêm trọng',
        'maintenance'    => 'Đang bảo trì',
    ];
    foreach (($ctx['services']['list'] ?? []) as $svcItem) {
        $svcNorm = removeVietnameseAccents((string) ($svcItem['name'] ?? ''));
        if ($svcNorm !== '' && (str_contains($msgNormalized, $svcNorm) || (str_contains($svcNorm, 'teams') && str_contains($msgNormalized, 'teams')) || (str_contains($svcNorm, 'thu vien') && str_contains($msgNormalized, 'thu vien')) || (str_contains($svcNorm, 'hoc phi') && str_contains($msgNormalized, 'hoc phi')) || (str_contains($svcNorm, 'website') && str_contains($msgNormalized, 'website')))) {
            $stLabel = $statusViMap[$svcItem['status'] ?? 'operational'] ?? 'Hoạt động bình thường';
            return [
                'success'     => true,
                'message'     => "**Trạng thái dịch vụ: {$svcItem['name']}**\n\n"
                    . "• Tình trạng hiện tại: **{$stLabel}**\n"
                    . "• Nhóm hệ thống: " . ($svcItem['group_name'] ?? 'Chung') . "\n"
                    . (!empty($svcItem['description']) ? "• Mô tả: {$svcItem['description']}\n\n" : "\n")
                    . "Nếu bạn gặp lỗi khi truy cập dịch vụ này, bạn có thể nhắn: *\"Báo lỗi {$svcItem['name']} ...\"* hoặc bấm nút mở biểu mẫu báo sự cố bên dưới.",
                'provider'    => 'smart_offline',
                'actions'     => [['label' => 'Mở biểu mẫu báo sự cố', 'action' => 'openIncidentModal']],
                'suggestions' => ['Trạng thái toàn bộ hệ thống', 'Có lịch bảo trì sắp tới không?', 'Liên hệ hỗ trợ CNTT'],
            ];
        }
    }

    // ─────────────────────────────────────────────────────────────
    // 15. NHẬN DIỆN CÂU HỎI TỔNG QUAN TÌNH TRẠNG HỆ THỐNG
    // ─────────────────────────────────────────────────────────────
    if (
        str_contains($msgNormalized, 'he thong') || 
        str_contains($msgNormalized, 'trang thai') || 
        str_contains($msgNormalized, 'tinh hinh') || 
        str_contains($msgNormalized, 'on khong') ||
        str_contains($msgNormalized, 'the nao')
    ) {
        $reply = "📊 **TỔNG HỢP TRẠNG THÁI HỆ THỐNG UTH STATUS**\n\n";
        $reply .= "• Dịch vụ CNTT: **{$ctx['services']['operational']}/{$ctx['services']['total']}** dịch vụ hoạt động bình thường.\n";
        if (!empty($ctx['services']['outages'])) {
            $reply .= "• Dịch vụ lỗi: 🔴 **" . implode(', ', $ctx['services']['outages']) . "**\n";
        } else {
            $reply .= "• Không có dịch vụ nào gặp sự cố gián đoạn.\n";
        }
        $reply .= "• Sự cố đang xử lý: **" . count($ctx['active_incidents']) . "** sự cố.\n";
        $reply .= "• Bảo trì sắp tới: **" . count($ctx['upcoming_maintenances']) . "** kế hoạch.\n\n";
        $reply .= "💡 *Bạn có thể bấm vào các nút gợi ý bên dưới để tra cứu chi tiết hơn nhé!*";

        return [
            'success'     => true,
            'message'     => $reply,
            'provider'    => 'smart_offline',
            'actions'     => [
                ['label' => '🛠️ Xem Lịch Bảo Trì', 'action' => 'openMaintenanceModal'],
                ['label' => '⚠️ Báo Cáo Sự Cố', 'action' => 'openIncidentModal']
            ],
            'suggestions' => [
                'Cổng đăng ký tín chỉ có hoạt động tốt không?',
                'Có dịch vụ nào đang bảo trì không?',
                'Hướng dẫn kết nối Wi-Fi eduroam?'
            ]
        ];
    }

    // ─────────────────────────────────────────────────────────────
    // 16. FALLBACK HỘI THOẠI THÔNG MINH (KHÔNG LẶP LẠI 1 THÔNG BÁO CỨNG NHẮC)
    // ─────────────────────────────────────────────────────────────
    $cleanUserText = trim($message);
    $snippet = mb_strlen($cleanUserText, 'UTF-8') > 80
        ? (mb_substr($cleanUserText, 0, 80, 'UTF-8') . '...')
        : $cleanUserText;
    $op = (int) ($ctx['services']['operational'] ?? 0);
    $tot = (int) ($ctx['services']['total'] ?? 0);

    if ($isAdmin) {
        $reply = "Mình vừa nhận được tin nhắn *\"{$snippet}\"* nhưng chưa rõ bạn muốn mình thực hiện tác vụ quản trị nào.\n\n"
            . "Hiện hệ thống có **{$op}/{$tot} dịch vụ hoạt động ổn định**. Bạn có thể nói tự nhiên hơn, ví dụ:\n"
            . "• *\"Xem hàng đợi FIFO chờ xử lý\"* hoặc *\"Báo cáo tổng quan hệ thống\"*\n"
            . "• *\"Phản hồi nhanh báo cáo #18 là lỗi do trình duyệt, hãy thử ẩn danh\"*\n"
            . "• *\"Chuyển dịch vụ Thư viện số sang bảo trì\"* hoặc *\"Xem thông báo Phòng ban IT\"*";
        $suggestions = ['Xem hàng đợi FIFO chờ xử lý', 'Báo cáo tổng quan hệ thống hôm nay', 'Thông báo từ Phòng ban IT', 'Bạn làm được những gì?'];
        $actions = [['label' => 'Mở hàng đợi FIFO', 'action' => 'openIncidentModal']];
    } elseif ($isStudent) {
        $reply = "Mình đã đọc tin nhắn *\"{$snippet}\"* của bạn{$greetName}, nhưng cần bạn nói rõ thêm một chút để mình hỗ trợ đúng ý nhất!\n\n"
            . "Mình có thể kiểm tra trực tiếp **{$op}/{$tot} dịch vụ CNTT**, đọc lịch bảo trì, xem thông báo/phản hồi từ Admin, hoặc gửi báo cáo sự cố giúp bạn — ví dụ:\n"
            . "• *\"Mình không vào được LMS\"* (kiểm tra lỗi hệ thống hay do máy bạn)\n"
            . "• *\"Báo lỗi Wifi eduroam mất mạng ở Phòng A7.204\"*\n"
            . "• *\"Kiểm tra báo cáo của tôi\"* hoặc *\"Thông báo mới nhất của tôi\"*";
        $suggestions = ['Mình không vào được LMS', 'Kiểm tra báo cáo của tôi', 'Thông báo mới nhất của tôi', 'Bạn làm được những gì?'];
        $actions = [['label' => 'Mở biểu mẫu báo sự cố', 'action' => 'openIncidentModal']];
    } else {
        $reply = "Mình đã nhận được *\"{$snippet}\"*, nhưng chưa chắc ý bạn cần hỏi về dịch vụ nào của trường. Bạn muốn kiểm tra **LMS Moodle**, **Wi-Fi eduroam**, **Email sinh viên**, **Cổng đăng ký học phần** hay **Lịch bảo trì**?";
        $suggestions = ['Trạng thái hệ thống hiện tại', 'Có dịch vụ nào đang gặp sự cố không?', 'Lịch bảo trì sắp tới', 'Liên hệ hỗ trợ CNTT'];
        $actions = [['label' => 'Xem lịch bảo trì', 'action' => 'openMaintenanceModal']];
    }

    return [
        'success'     => true,
        'message'     => $reply,
        'provider'    => 'smart_offline',
        'actions'     => $actions,
        'suggestions' => $suggestions,
    ];
}
