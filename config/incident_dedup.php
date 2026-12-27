<?php
/**
 * UTH STATUS – Phát Hiện Trùng Lặp & Gộp Báo Cáo Sự Cố ("Tôi cũng gặp lỗi này +1")
 * File: config/incident_dedup.php
 */

declare(strict_types=1);

const INCIDENT_DEDUP_WINDOW_HOURS = 24;
const INCIDENT_DEDUP_AUTO_MERGE_THRESHOLD = 0.45;
const INCIDENT_DEDUP_SUGGEST_THRESHOLD = 0.25;
const INCIDENT_REPORT_RATE_WINDOW_MINUTES = 5;
const INCIDENT_REPORT_MAX_NEW_PER_WINDOW = 3;

/**
 * Đảm bảo bảng `incident_report_supporters` tồn tại (không gây implicit commit trong transaction).
 */
function ensureIncidentReportSupportersTable(PDO $pdo): bool
{
    static $ensured = false;
    if ($ensured) {
        return true;
    }

    try {
        $chk = $pdo->query(
            "SELECT 1 FROM information_schema.tables
             WHERE table_schema = DATABASE() AND table_name = 'incident_report_supporters' LIMIT 1"
        );
        if ($chk && $chk->fetchColumn() !== false) {
            $ensured = true;
            return true;
        }

        if ($pdo->inTransaction()) {
            return false;
        }

        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `incident_report_supporters` (
                `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `report_id`       INT UNSIGNED NOT NULL,
                `user_id`         INT UNSIGNED DEFAULT NULL,
                `student_code`    VARCHAR(50) DEFAULT NULL,
                `supporter_name`  VARCHAR(100) NOT NULL,
                `supporter_email` VARCHAR(150) NOT NULL,
                `note`            VARCHAR(255) DEFAULT NULL,
                `created_at`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_irs_report_email` (`report_id`, `supporter_email`),
                KEY `idx_irs_email` (`supporter_email`),
                KEY `idx_irs_code` (`student_code`),
                CONSTRAINT `fk_irs_report`
                    FOREIGN KEY (`report_id`) REFERENCES `incident_reports` (`id`)
                    ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $ensured = true;
        return true;
    } catch (Throwable $e) {
        error_log('[Incident Dedup Schema Error] ' . $e->getMessage());
        return false;
    }
}

/**
 * Chuyển chuỗi tiếng Việt có dấu sang chữ thường không dấu, bỏ ký tự thừa để so khớp tương đồng.
 */
function normalizeIncidentMatchText(string $text): string
{
    $s = mb_strtolower(trim($text), 'UTF-8');
    if ($s === '') {
        return '';
    }

    $map = [
        'a' => ['á','à','ả','ã','ạ','ă','ắ','ằ','ẳ','ẵ','ặ','â','ấ','ầ','ẩ','ẫ','ậ'],
        'd' => ['đ'],
        'e' => ['é','è','ẻ','ẽ','ẹ','ê','ế','ề','ể','ễ','ệ'],
        'i' => ['í','ì','ỉ','ĩ','ị'],
        'o' => ['ó','ò','ỏ','õ','ọ','ô','ố','ồ','ổ','ỗ','ộ','ơ','ớ','ờ','ở','ỡ','ợ'],
        'u' => ['ú','ù','ủ','ũ','ụ','ư','ứ','ừ','ử','ữ','ự'],
        'y' => ['ý','ỳ','ỷ','ỹ','ỵ'],
    ];
    foreach ($map as $ascii => $chars) {
        $s = str_replace($chars, $ascii, $s);
    }

    $s = preg_replace('/[^a-z0-9\s]+/u', ' ', $s) ?? $s;
    $s = preg_replace('/\s+/', ' ', trim($s)) ?? '';
    return $s;
}

/**
 * Tách từ khóa có nghĩa sau khi loại bỏ các hư từ phổ biến tiếng Việt.
 *
 * @return string[]
 */
function extractIncidentKeywords(string $text): array
{
    $norm = normalizeIncidentMatchText($text);
    if ($norm === '') {
        return [];
    }

    static $stopwords = [
        'bi', 'co', 'cho', 'cua', 'da', 'dang', 'de', 'den', 'di', 'em',
        'gap', 'gi', 'hay', 'he', 'la', 'lai', 'lam', 'luc', 'ma', 'minh',
        'moi', 'mot', 'nay', 'nen', 'nguoi', 'nhu', 'nhung', 'o', 'qua',
        'ra', 'rat', 'roi', 'sinh', 'tai', 'thi', 'thong', 'thoi', 'toi',
        'trong', 'tren', 'tu', 'va', 'van', 've', 'vien', 'voi', 'xin',
        'bao', 'cao', 'su', 'co',
    ];
    $stopMap = array_flip($stopwords);

    $tokens = [];
    foreach (explode(' ', $norm) as $tok) {
        if (strlen($tok) < 2) {
            continue;
        }
        if (isset($stopMap[$tok])) {
            continue;
        }
        $tokens[$tok] = true;
    }

    return array_keys($tokens);
}

/**
 * Tính điểm tương đồng [0.0..1.0] giữa hai tiêu đề sự cố tiếng Việt (hỗ trợ có/không dấu).
 */
function computeIncidentTitleSimilarity(string $titleA, string $titleB): float
{
    $normA = normalizeIncidentMatchText($titleA);
    $normB = normalizeIncidentMatchText($titleB);
    if ($normA === '' || $normB === '') {
        return 0.0;
    }
    if ($normA === $normB) {
        return 1.0;
    }

    // Kiểm tra chứa nguyên cụm có nghĩa (>= 8 ký tự)
    if ((strlen($normA) >= 8 && str_contains($normB, $normA)) || (strlen($normB) >= 8 && str_contains($normA, $normB))) {
        return 0.85;
    }

    $kwA = extractIncidentKeywords($normA);
    $kwB = extractIncidentKeywords($normB);
    $jaccard = 0.0;
    if (!empty($kwA) && !empty($kwB)) {
        $intersect = count(array_intersect($kwA, $kwB));
        $union = count(array_unique(array_merge($kwA, $kwB)));
        $jaccard = $union > 0 ? ($intersect / $union) : 0.0;
        // Overlap coefficient giúp bắt câu ngắn vs câu dài (vd: "LMS sập" vs "Không vào được LMS bị sập")
        $minLen = min(count($kwA), count($kwB));
        $overlap = $minLen > 0 ? ($intersect / $minLen) : 0.0;
        $tokenScore = (0.55 * $jaccard) + (0.45 * $overlap);
    } else {
        $tokenScore = 0.0;
    }

    similar_text($normA, $normB, $pct);
    $charScore = $pct / 100.0;

    return round(min(1.0, max($tokenScore, (0.65 * $tokenScore) + (0.35 * $charScore))), 4);
}

/**
 * Lấy số lượng người cùng báo (+1) cho danh sách report_id bằng 1 câu GROUP BY duy nhất.
 *
 * @param int[] $reportIds
 * @return array<int,int>
 */
function getSupporterCountsMap(PDO $pdo, array $reportIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $reportIds), static fn($v) => $v > 0)));
    if (empty($ids) || !ensureIncidentReportSupportersTable($pdo)) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare(
        "SELECT report_id, COUNT(*) AS cnt
         FROM incident_report_supporters
         WHERE report_id IN ({$placeholders})
         GROUP BY report_id"
    );
    $stmt->execute($ids);

    $map = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $map[(int) $row['report_id']] = (int) $row['cnt'];
    }
    return $map;
}

/**
 * Lấy danh sách người cùng báo cho 1 báo cáo cha.
 *
 * @return array<int,array<string,mixed>>
 */
function getReportSupporters(PDO $pdo, int $reportId): array
{
    if ($reportId <= 0 || !ensureIncidentReportSupportersTable($pdo)) {
        return [];
    }

    $stmt = $pdo->prepare(
        'SELECT id, report_id, user_id, student_code, supporter_name, supporter_email, note, created_at
         FROM incident_report_supporters
         WHERE report_id = :rid
         ORDER BY created_at ASC, id ASC'
    );
    $stmt->execute([':rid' => $reportId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    return array_map(static function (array $r): array {
        $ts = strtotime((string) ($r['created_at'] ?? ''));
        return [
            'id'              => (int) $r['id'],
            'report_id'       => (int) $r['report_id'],
            'user_id'         => $r['user_id'] !== null ? (int) $r['user_id'] : null,
            'student_code'    => (string) ($r['student_code'] ?? ''),
            'supporter_name'  => (string) ($r['supporter_name'] ?? ''),
            'supporter_email' => (string) ($r['supporter_email'] ?? ''),
            'note'            => (string) ($r['note'] ?? ''),
            'created_at'      => (string) ($r['created_at'] ?? ''),
            'created_at_fmt'  => $ts ? date('H:i d/m/Y', $ts) : '',
        ];
    }, $rows);
}

/**
 * Lấy toàn bộ danh sách người cùng báo nhóm theo report_id (dùng cho Admin Dashboard, tránh N+1).
 *
 * @param int[] $reportIds
 * @return array<int,array<int,array<string,mixed>>>
 */
function getSupportersMapByReportIds(PDO $pdo, array $reportIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $reportIds), static fn($v) => $v > 0)));
    if (empty($ids) || !ensureIncidentReportSupportersTable($pdo)) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare(
        "SELECT id, report_id, student_code, supporter_name, supporter_email, note, created_at
         FROM incident_report_supporters
         WHERE report_id IN ({$placeholders})
         ORDER BY created_at ASC, id ASC"
    );
    $stmt->execute($ids);

    $grouped = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rid = (int) $r['report_id'];
        $ts = strtotime((string) ($r['created_at'] ?? ''));
        $grouped[$rid][] = [
            'id'              => (int) $r['id'],
            'student_code'    => (string) ($r['student_code'] ?? ''),
            'supporter_name'  => (string) ($r['supporter_name'] ?? ''),
            'supporter_email' => (string) ($r['supporter_email'] ?? ''),
            'note'            => (string) ($r['note'] ?? ''),
            'created_at_fmt'  => $ts ? date('H:i d/m/Y', $ts) : '',
        ];
    }
    return $grouped;
}

/**
 * Tính vị trí hàng đợi FIFO hiện tại của 1 báo cáo.
 */
function getFifoRankForReport(PDO $pdo, int $reportId): string
{
    if ($reportId <= 0) {
        return '-';
    }
    $stmt = $pdo->query(
        "SELECT id FROM incident_reports
         WHERE status NOT IN ('resolved', 'rejected')
         ORDER BY created_at ASC, id ASC"
    );
    if (!$stmt) {
        return '-';
    }
    $rank = 1;
    while ($fid = $stmt->fetchColumn()) {
        if ((int) $fid === $reportId) {
            return '#' . $rank;
        }
        $rank++;
    }
    return '-';
}

/**
 * Tìm sự cố chính thức đang mở (bảng `incidents`) liên quan tới dịch vụ.
 *
 * @return array<int,array<string,mixed>>
 */
function findActiveOfficialIncidentsForService(PDO $pdo, ?int $serviceId): array
{
    try {
        if ($serviceId !== null && $serviceId > 0) {
            $stmt = $pdo->prepare(
                "SELECT i.id, i.title, i.severity, i.status, i.started_at
                 FROM incidents i
                 INNER JOIN incident_services isc ON isc.incident_id = i.id
                 WHERE isc.service_id = :sid AND i.status <> 'resolved'
                 ORDER BY i.started_at DESC
                 LIMIT 3"
            );
            $stmt->execute([':sid' => $serviceId]);
        } else {
            $stmt = $pdo->query(
                "SELECT i.id, i.title, i.severity, i.status, i.started_at
                 FROM incidents i
                 WHERE i.status <> 'resolved'
                 ORDER BY i.started_at DESC
                 LIMIT 3"
            );
        }

        $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        $statusLabels = [
            'investigating' => 'Đang điều tra',
            'identified'    => 'Đã xác định nguyên nhân',
            'monitoring'    => 'Đang theo dõi khắc phục',
        ];
        return array_map(static function (array $r) use ($statusLabels): array {
            $ts = strtotime((string) ($r['started_at'] ?? ''));
            return [
                'id'           => (int) $r['id'],
                'title'        => (string) ($r['title'] ?? ''),
                'severity'     => (string) ($r['severity'] ?? 'minor'),
                'status'       => (string) ($r['status'] ?? 'investigating'),
                'status_label' => $statusLabels[(string) ($r['status'] ?? '')] ?? 'Đang xử lý',
                'started_fmt'  => $ts ? date('H:i d/m/Y', $ts) : '',
            ];
        }, $rows);
    } catch (Throwable $e) {
        error_log('[Dedup Official Incident Lookup Error] ' . $e->getMessage());
        return [];
    }
}

/**
 * Tìm các báo cáo sự cố FIFO đang mở có cùng dịch vụ và tiêu đề tương đồng trong cửa sổ thời gian.
 *
 * @return array<int,array<string,mixed>>
 */
function findSimilarOpenReports(
    PDO $pdo,
    ?int $serviceId,
    string $title = '',
    string $currentEmail = '',
    int $windowHours = INCIDENT_DEDUP_WINDOW_HOURS,
    int $limit = 5
): array {
    ensureIncidentReportSupportersTable($pdo);

    $params = [':win' => max(1, $windowHours)];
    if ($serviceId !== null && $serviceId > 0) {
        $svcClause = 'ir.service_id = :sid';
        $params[':sid'] = $serviceId;
    } else {
        $svcClause = 'ir.service_id IS NULL';
    }

    $stmt = $pdo->prepare(
        "SELECT ir.id, ir.service_id, ir.title, ir.location, ir.severity, ir.status,
                ir.reporter_email, ir.created_at,
                COALESCE(s.name, 'Hệ thống chung') AS service_name
         FROM incident_reports ir
         LEFT JOIN services s ON s.id = ir.service_id
         WHERE ir.status NOT IN ('resolved', 'rejected')
           AND {$svcClause}
           AND ir.created_at >= DATE_SUB(NOW(), INTERVAL :win HOUR)
         ORDER BY ir.created_at ASC, ir.id ASC
         LIMIT 50"
    );
    $stmt->bindValue(':win', max(1, $windowHours), PDO::PARAM_INT);
    if ($serviceId !== null && $serviceId > 0) {
        $stmt->bindValue(':sid', $serviceId, PDO::PARAM_INT);
    }
    $stmt->execute();
    $candidates = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (empty($candidates)) {
        return [];
    }

    $ids = array_map(static fn($r) => (int) $r['id'], $candidates);
    $supporterCounts = getSupporterCountsMap($pdo, $ids);

    // Đọc danh sách report_id mà email hiện tại đã bấm +1
    $joinedMap = [];
    $normEmail = strtolower(trim($currentEmail));
    if ($normEmail !== '' && ensureIncidentReportSupportersTable($pdo)) {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $jStmt = $pdo->prepare(
            "SELECT report_id FROM incident_report_supporters
             WHERE LOWER(TRIM(supporter_email)) = ? AND report_id IN ({$placeholders})"
        );
        $jStmt->execute(array_merge([$normEmail], $ids));
        while ($jid = $jStmt->fetchColumn()) {
            $joinedMap[(int) $jid] = true;
        }
    }

    // Tính bản đồ FIFO toàn cục 1 lần
    $fifoRanks = [];
    $rankStmt = $pdo->query(
        "SELECT id FROM incident_reports
         WHERE status NOT IN ('resolved', 'rejected')
         ORDER BY created_at ASC, id ASC"
    );
    if ($rankStmt) {
        $rno = 1;
        while ($fid = $rankStmt->fetchColumn()) {
            $fifoRanks[(int) $fid] = '#' . $rno++;
        }
    }

    $trimmedTitle = trim($title);
    $statusLabels = [
        'pending'     => 'Chờ xử lý',
        'in_progress' => 'Đang xử lý',
        'triaged'     => 'Đang xử lý',
        'confirmed'   => 'Đang xử lý',
    ];

    $scored = [];
    foreach ($candidates as $row) {
        $rid = (int) $row['id'];
        $sim = $trimmedTitle !== '' ? computeIncidentTitleSimilarity($trimmedTitle, (string) $row['title']) : 0.0;

        // Nếu người dùng đã nhập tiêu đề dài >= 5 ký tự, chỉ hiển thị báo cáo cùng dịch vụ liên quan (hoặc top tồn đọng khi rỗng)
        if ($trimmedTitle !== '' && mb_strlen($trimmedTitle, 'UTF-8') >= 5 && $sim < INCIDENT_DEDUP_SUGGEST_THRESHOLD) {
            continue;
        }

        $supCnt = $supporterCounts[$rid] ?? 0;
        $affected = 1 + $supCnt;
        $ts = strtotime((string) $row['created_at']);
        $isOrig = ($normEmail !== '' && strtolower(trim((string) ($row['reporter_email'] ?? ''))) === $normEmail);
        $isJoined = isset($joinedMap[$rid]);

        $scored[] = [
            'id'                   => $rid,
            'fifo_rank'            => $fifoRanks[$rid] ?? '-',
            'service_id'           => $row['service_id'] !== null ? (int) $row['service_id'] : null,
            'service_name'         => (string) ($row['service_name'] ?? 'Hệ thống chung'),
            'title'                => (string) ($row['title'] ?? ''),
            'location'             => (string) ($row['location'] ?? ''),
            'severity'             => (string) ($row['severity'] ?? 'medium'),
            'status'               => (string) ($row['status'] ?? 'pending'),
            'status_label'         => $statusLabels[(string) ($row['status'] ?? '')] ?? 'Chờ xử lý',
            'supporter_count'      => $supCnt,
            'affected_count'       => $affected,
            'similarity'           => $sim,
            'is_strong_match'      => ($trimmedTitle !== '' && $sim >= INCIDENT_DEDUP_AUTO_MERGE_THRESHOLD),
            'is_original_reporter' => $isOrig,
            'already_joined'       => $isOrig || $isJoined,
            'created_at'           => (string) ($row['created_at'] ?? ''),
            'created_at_fmt'       => $ts ? date('H:i d/m/Y', $ts) : '',
        ];
    }

    usort($scored, static function (array $a, array $b) use ($trimmedTitle): int {
        if ($trimmedTitle !== '' && $a['similarity'] !== $b['similarity']) {
            return $b['similarity'] <=> $a['similarity'];
        }
        if ($a['affected_count'] !== $b['affected_count']) {
            return $b['affected_count'] <=> $a['affected_count'];
        }
        return strcmp($a['created_at'], $b['created_at']);
    });

    return array_slice($scored, 0, max(1, $limit));
}

/**
 * Xác định chuỗi vị trí có phải chung chung (không chỉ định phòng/tòa cụ thể) hay không.
 */
function isGenericIncidentLocation(string $location): bool
{
    $norm = normalizeIncidentMatchText($location);
    if ($norm === '') {
        return true;
    }
    return in_array($norm, [
        'he thong truc tuyen',
        'toan he thong',
        'online',
        'tat ca',
        'khong xac dinh',
        'chung',
    ], true);
}

/**
 * Kiểm tra hai vị trí sự cố có tương thích để tự động gộp hay không.
 * Tránh gộp nhầm hai sự cố Wi-Fi ở hai phòng/tòa khác nhau (VD: Phòng A7.204 vs Phòng B2.105).
 */
function areIncidentLocationsCompatible(string $locA, string $locB): bool
{
    if (isGenericIncidentLocation($locA) || isGenericIncidentLocation($locB)) {
        return true;
    }
    $normA = normalizeIncidentMatchText($locA);
    $normB = normalizeIncidentMatchText($locB);
    if ($normA === $normB || str_contains($normA, $normB) || str_contains($normB, $normA)) {
        return true;
    }
    // Bỏ tiền tố chung để so sánh phần định danh phòng/tòa chính xác hơn
    $stripPrefix = static fn(string $s): string => trim((string) preg_replace('/\b(phong|giang duong|lau|khu vuc)\b/u', ' ', $s));
    $cleanA = (string) preg_replace('/\s+/u', ' ', $stripPrefix($normA));
    $cleanB = (string) preg_replace('/\s+/u', ' ', $stripPrefix($normB));
    if ($cleanA !== '' && $cleanB !== '' && ($cleanA === $cleanB || str_contains($cleanA, $cleanB) || str_contains($cleanB, $cleanA))) {
        return true;
    }
    return false;
}

/**
 * Tìm báo cáo cha khớp mạnh nhất để tự động gộp khi gửi trực tiếp qua API hoặc AI Agent.
 *
 * @return array<string,mixed>|null
 */
function findAutoMergeTarget(
    PDO $pdo,
    ?int $serviceId,
    string $title,
    int $windowHours = INCIDENT_DEDUP_WINDOW_HOURS,
    string $location = ''
): ?array {
    $trimmedTitle = trim($title);
    if (mb_strlen($trimmedTitle, 'UTF-8') < 4) {
        return null;
    }

    $matches = findSimilarOpenReports($pdo, $serviceId, $trimmedTitle, $location, $windowHours, 5);
    foreach ($matches as $m) {
        if (empty($m['is_strong_match']) || $m['similarity'] < INCIDENT_DEDUP_AUTO_MERGE_THRESHOLD) {
            continue;
        }
        if (!areIncidentLocationsCompatible($location, (string) ($m['location'] ?? ''))) {
            continue;
        }
        return $m;
    }
    return null;
}

/**
 * Ghi nhận một sinh viên "Tôi cũng gặp lỗi này (+1)" vào báo cáo sự cố có sẵn (idempotent).
 *
 * @param array{user_id?:int|null, student_code?:string|null, name:string, email:string, note?:string} $supporter
 * @return array<string,mixed>
 */
function addIncidentReportSupporter(PDO $pdo, int $reportId, array $supporter): array
{
    if ($reportId <= 0) {
        return ['ok' => false, 'http_code' => 422, 'error' => 'Mã báo cáo sự cố không hợp lệ.'];
    }

    $name = trim((string) ($supporter['name'] ?? ''));
    $email = strtolower(trim((string) ($supporter['email'] ?? '')));
    $studentCode = trim((string) ($supporter['student_code'] ?? ''));
    $note = mb_substr(trim((string) ($supporter['note'] ?? '')), 0, 255, 'UTF-8');
    $userId = isset($supporter['user_id']) && (int) $supporter['user_id'] > 0 ? (int) $supporter['user_id'] : null;

    if ($name === '' || $email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'http_code' => 422, 'error' => 'Thông tin họ tên hoặc email người cùng báo không hợp lệ.'];
    }

    if (!ensureIncidentReportSupportersTable($pdo)) {
        return ['ok' => false, 'http_code' => 500, 'error' => 'Không thể khởi tạo bảng theo dõi người cùng báo.'];
    }

    $repStmt = $pdo->prepare(
        "SELECT ir.id, ir.title, ir.status, ir.reporter_email, ir.service_id,
                COALESCE(s.name, 'Hệ thống chung') AS service_name
         FROM incident_reports ir
         LEFT JOIN services s ON s.id = ir.service_id
         WHERE ir.id = :id LIMIT 1"
    );
    $repStmt->execute([':id' => $reportId]);
    $rep = $repStmt->fetch(PDO::FETCH_ASSOC);

    if (!$rep) {
        return ['ok' => false, 'http_code' => 404, 'error' => 'Không tìm thấy báo cáo sự cố này.'];
    }

    $st = (string) ($rep['status'] ?? 'pending');
    if (in_array($st, ['resolved', 'rejected'], true)) {
        return ['ok' => false, 'http_code' => 409, 'error' => 'Báo cáo sự cố này đã được đóng. Nếu lỗi vẫn xảy ra, vui lòng gửi báo cáo mới.'];
    }

    $origEmail = strtolower(trim((string) ($rep['reporter_email'] ?? '')));
    $isOriginal = ($origEmail !== '' && $origEmail === $email);
    $alreadyJoined = false;

    if (!$isOriginal) {
        $ins = $pdo->prepare(
            'INSERT IGNORE INTO incident_report_supporters
             (report_id, user_id, student_code, supporter_name, supporter_email, note, created_at)
             VALUES (:rid, :uid, :code, :name, :email, :note, NOW())'
        );
        $ins->execute([
            ':rid'   => $reportId,
            ':uid'   => $userId,
            ':code'  => $studentCode !== '' ? $studentCode : null,
            ':name'  => $name,
            ':email' => $email,
            ':note'  => $note !== '' ? $note : null,
        ]);
        $alreadyJoined = ($ins->rowCount() === 0);

        // Chạm nhẹ updated_at để Admin biết báo cáo vừa có thêm người ảnh hưởng
        if (!$alreadyJoined) {
            $pdo->prepare('UPDATE incident_reports SET updated_at = NOW() WHERE id = :id')->execute([':id' => $reportId]);
        }
    } else {
        $alreadyJoined = true;
    }

    $counts = getSupporterCountsMap($pdo, [$reportId]);
    $supCount = $counts[$reportId] ?? 0;
    $affected = 1 + $supCount;
    $fifoRank = getFifoRankForReport($pdo, $reportId);

    if ($isOriginal) {
        $msg = "Bạn là người đầu tiên gửi báo cáo [#{$reportId}]. Hiện có {$affected} người ghi nhận gặp cùng lỗi này.";
    } elseif ($alreadyJoined) {
        $msg = "Bạn đã bấm xác nhận cùng gặp lỗi cho báo cáo [#{$reportId}] trước đó rồi (tổng {$affected} người bị ảnh hưởng).";
    } else {
        $msg = "Đã ghi nhận bạn cũng gặp lỗi trên báo cáo [#{$reportId}]! Hệ thống sẽ thông báo cho bạn cùng {$affected} người bị ảnh hưởng khi IT xử lý xong.";
    }

    return [
        'ok'                   => true,
        'http_code'            => 200,
        'report_id'            => $reportId,
        'title'                => (string) ($rep['title'] ?? ''),
        'service_name'         => (string) ($rep['service_name'] ?? 'Hệ thống chung'),
        'status'               => $st,
        'fifo_rank'            => $fifoRank,
        'supporter_count'      => $supCount,
        'affected_count'       => $affected,
        'already_joined'       => $alreadyJoined,
        'is_original_reporter' => $isOriginal,
        'message'              => $msg,
    ];
}

/**
 * Lấy danh sách tất cả người nhận thông báo (người gửi gốc + người cùng báo), khử trùng theo email.
 *
 * @return array<int,array{name:string,email:string,is_supporter:bool}>
 */
function getReportAllRecipients(PDO $pdo, int $reportId): array
{
    $stmt = $pdo->prepare('SELECT reporter_name, reporter_email FROM incident_reports WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $reportId]);
    $orig = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$orig) {
        return [];
    }

    $seen = [];
    $recipients = [];
    $origEmail = strtolower(trim((string) ($orig['reporter_email'] ?? '')));
    if ($origEmail !== '' && filter_var($origEmail, FILTER_VALIDATE_EMAIL)) {
        $seen[$origEmail] = true;
        $recipients[] = [
            'name'         => (string) ($orig['reporter_name'] ?? 'Sinh viên UTH'),
            'email'        => trim((string) $orig['reporter_email']),
            'is_supporter' => false,
        ];
    }

    foreach (getReportSupporters($pdo, $reportId) as $sup) {
        $se = strtolower(trim((string) ($sup['supporter_email'] ?? '')));
        if ($se !== '' && filter_var($se, FILTER_VALIDATE_EMAIL) && !isset($seen[$se])) {
            $seen[$se] = true;
            $recipients[] = [
                'name'         => (string) ($sup['supporter_name'] ?? 'Sinh viên UTH'),
                'email'        => trim((string) $sup['supporter_email']),
                'is_supporter' => true,
            ];
        }
    }

    return $recipients;
}

/**
 * Chống spam tạo quá nhiều báo cáo sự cố MỚI riêng biệt từ 1 email trong cửa sổ thời gian.
 * Trả về số giây còn lại cần chờ (0 nếu được phép gửi).
 */
function getIncidentReportRateLimitWaitSeconds(
    PDO $pdo,
    string $email,
    int $windowMinutes = INCIDENT_REPORT_RATE_WINDOW_MINUTES,
    int $maxPerWindow = INCIDENT_REPORT_MAX_NEW_PER_WINDOW
): int {
    $normEmail = strtolower(trim($email));
    if ($normEmail === '' || $maxPerWindow <= 0) {
        return 0;
    }

    $stmt = $pdo->prepare(
        "SELECT created_at
         FROM incident_reports
         WHERE LOWER(TRIM(reporter_email)) = :email
           AND created_at >= DATE_SUB(NOW(), INTERVAL :win MINUTE)
         ORDER BY created_at ASC"
    );
    $stmt->bindValue(':email', $normEmail, PDO::PARAM_STR);
    $stmt->bindValue(':win', max(1, $windowMinutes), PDO::PARAM_INT);
    $stmt->execute();
    $times = $stmt->fetchAll(PDO::FETCH_COLUMN);

    if (count($times) < $maxPerWindow) {
        return 0;
    }

    $oldestTs = strtotime((string) $times[0]);
    if (!$oldestTs) {
        return 60;
    }
    $unlockTs = $oldestTs + ($windowMinutes * 60);
    return max(1, $unlockTs - time());
}

/**
 * Tổng hợp tín hiệu phản ánh đám đông ("chống xanh giả") & điểm nóng theo khu vực (Wi-Fi/tòa nhà)
 * cho từng dịch vụ trong cửa sổ thời gian gần nhất.
 *
 * @return array<int,array{open_report_count:int,recent_affected_count:int,is_hotspot:bool,top_locations:array<int,array{location:string,count:int}>}>
 */
function getServiceCrowdSignals(PDO $pdo, int $windowMinutes = 60, int $alertThreshold = 3): array
{
    ensureIncidentReportSupportersTable($pdo);

    $stmt = $pdo->prepare(
        "SELECT ir.id, ir.service_id, ir.location, ir.created_at, ir.updated_at,
                COALESCE(sup.sup_cnt, 0) AS sup_cnt
         FROM incident_reports ir
         LEFT JOIN (
             SELECT report_id, COUNT(*) AS sup_cnt
             FROM incident_report_supporters
             GROUP BY report_id
         ) sup ON sup.report_id = ir.id
         WHERE ir.status NOT IN ('resolved', 'rejected')
           AND ir.service_id IS NOT NULL
           AND (ir.created_at >= DATE_SUB(NOW(), INTERVAL :win1 MINUTE)
                OR ir.updated_at >= DATE_SUB(NOW(), INTERVAL :win2 MINUTE))"
    );
    $win = max(5, $windowMinutes);
    $stmt->bindValue(':win1', $win, PDO::PARAM_INT);
    $stmt->bindValue(':win2', $win, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    static $genericLocations = [
        'he thong truc tuyen',
        'khuon vien truong',
        'chua ro',
        'online',
        'n a',
        '',
    ];

    $signals = [];
    $locBuckets = [];
    foreach ($rows as $row) {
        $sid = (int) ($row['service_id'] ?? 0);
        if ($sid <= 0) {
            continue;
        }
        $affected = 1 + (int) ($row['sup_cnt'] ?? 0);
        if (!isset($signals[$sid])) {
            $signals[$sid] = [
                'open_report_count'     => 0,
                'recent_affected_count' => 0,
                'is_hotspot'            => false,
                'top_locations'         => [],
            ];
        }
        $signals[$sid]['open_report_count']++;
        $signals[$sid]['recent_affected_count'] += $affected;

        $locRaw = trim((string) ($row['location'] ?? ''));
        $locNorm = normalizeIncidentMatchText($locRaw);
        if ($locRaw !== '' && !in_array($locNorm, $genericLocations, true)) {
            $locKey = mb_substr($locRaw, 0, 80, 'UTF-8');
            $locBuckets[$sid][$locKey] = ($locBuckets[$sid][$locKey] ?? 0) + $affected;
        }
    }

    foreach ($signals as $sid => &$sig) {
        $sig['is_hotspot'] = ($sig['recent_affected_count'] >= max(1, $alertThreshold));
        if (!empty($locBuckets[$sid])) {
            arsort($locBuckets[$sid]);
            foreach (array_slice($locBuckets[$sid], 0, 3, true) as $locName => $cnt) {
                $sig['top_locations'][] = [
                    'location' => (string) $locName,
                    'count'    => (int) $cnt,
                ];
            }
        }
    }
    unset($sig);

    return $signals;
}
