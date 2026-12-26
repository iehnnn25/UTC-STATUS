<?php
/**
 * UTH STATUS – Kênh Tiếp Nhận Thông Báo Tự Động Từ Phòng Ban IT Nhà Trường
 * File: config/it_channel.php
 *
 * Luồng vận hành chuẩn:
 *  1. Phòng ban IT (Zabbix/NOC/Cổng Phòng IT) gửi thông báo Sự cố, Bảo trì hoặc Hoàn thành về Admin UTH STATUS.
 *  2. Admin xem bản tin trong mục "Kênh Tin CNTT" và bấm 1 chạm:
 *     - "Công bố Sự cố": Tạo sự cố chính thức & cập nhật trạng thái dịch vụ.
 *     - "Lên lịch Bảo trì": Tạo kế hoạch bảo trì (sắp tới / đang bảo trì) cho dịch vụ.
 *     - "Khôi phục bình thường" (khi Phòng IT báo Hoàn thành): Đóng sự cố, hoàn tất lịch bảo trì & đưa dịch vụ về "Hoạt động tốt".
 */

declare(strict_types=1);

require_once __DIR__ . '/maintenance_lock.php';
require_once __DIR__ . '/service_status.php';
require_once __DIR__ . '/incident_meta.php';

const IT_CHANNEL_CONFIG_KEY = 'it_channel_inbound_config';

/**
 * Đảm bảo bảng `it_channel_announcements` tồn tại đầy đủ cột nghiệp vụ mà không gây implicit commit trong transaction test.
 */
function ensureItChannelAnnouncementsTable(PDO $pdo): bool
{
    static $ensured = false;
    if ($ensured) {
        return true;
    }

    try {
        $chk = $pdo->query(
            "SELECT 1 FROM information_schema.tables
             WHERE table_schema = DATABASE() AND table_name = 'it_channel_announcements' LIMIT 1"
        );
        $tableExists = ($chk && $chk->fetchColumn() !== false);

        if (!$tableExists) {
            if ($pdo->inTransaction()) {
                return false;
            }
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS `it_channel_announcements` (
                    `id`                    INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `source_channel`        VARCHAR(60)  NOT NULL DEFAULT 'webhook',
                    `source_name`           VARCHAR(120) NOT NULL DEFAULT 'Phòng ban IT UTH',
                    `category`              ENUM('notice','warning','outage','maintenance','recovery') NOT NULL DEFAULT 'notice',
                    `priority`              ENUM('low','normal','high','urgent') NOT NULL DEFAULT 'normal',
                    `service_id`            INT UNSIGNED DEFAULT NULL,
                    `title`                 VARCHAR(220) NOT NULL,
                    `content`               TEXT         NOT NULL,
                    `scheduled_at`          DATETIME     DEFAULT NULL,
                    `expected_end`          DATETIME     DEFAULT NULL,
                    `external_ref`          VARCHAR(120) DEFAULT NULL,
                    `status`                ENUM('new','published','archived') NOT NULL DEFAULT 'new',
                    `published_to_students` TINYINT(1)   NOT NULL DEFAULT 0,
                    `action_taken`          VARCHAR(50)  DEFAULT NULL,
                    `linked_incident_id`    INT UNSIGNED DEFAULT NULL,
                    `linked_maintenance_id` INT UNSIGNED DEFAULT NULL,
                    `it_progress_status`    VARCHAR(30)  DEFAULT NULL,
                    `it_progress_note`      TEXT         DEFAULT NULL,
                    `created_by`            INT UNSIGNED DEFAULT NULL,
                    `processed_by`          INT UNSIGNED DEFAULT NULL,
                    `created_at`            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `updated_at`            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uq_it_channel_ext_ref` (`external_ref`),
                    KEY `idx_it_channel_status` (`status`, `published_to_students`, `created_at`),
                    KEY `idx_it_channel_service` (`service_id`),
                    CONSTRAINT `fk_it_channel_service`
                        FOREIGN KEY (`service_id`) REFERENCES `services` (`id`)
                        ON DELETE SET NULL ON UPDATE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
            $ensured = true;
            return true;
        }

        // Bổ sung các cột mới nếu bảng đã được tạo từ phiên bản trước
        $colStmt = $pdo->query(
            "SELECT column_name FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = 'it_channel_announcements'"
        );
        $existingCols = $colStmt ? array_map('strtolower', $colStmt->fetchAll(PDO::FETCH_COLUMN)) : [];
        $neededCols = [
            'scheduled_at'          => 'DATETIME DEFAULT NULL AFTER `content`',
            'expected_end'          => 'DATETIME DEFAULT NULL AFTER `scheduled_at`',
            'action_taken'          => 'VARCHAR(50) DEFAULT NULL AFTER `published_to_students`',
            'linked_incident_id'    => 'INT UNSIGNED DEFAULT NULL AFTER `action_taken`',
            'linked_maintenance_id' => 'INT UNSIGNED DEFAULT NULL AFTER `linked_incident_id`',
            'it_progress_status'    => 'VARCHAR(30) DEFAULT NULL AFTER `linked_maintenance_id`',
            'it_progress_note'      => 'TEXT DEFAULT NULL AFTER `it_progress_status`',
        ];
        $alterParts = [];
        foreach ($neededCols as $col => $def) {
            if (!in_array($col, $existingCols, true)) {
                $alterParts[] = "ADD COLUMN `{$col}` {$def}";
            }
        }
        if ($alterParts !== []) {
            if ($pdo->inTransaction()) {
                return false;
            }
            $pdo->exec('ALTER TABLE `it_channel_announcements` ' . implode(', ', $alterParts));
        }

        $ensured = true;
        return true;
    } catch (Throwable $e) {
        error_log('[IT Channel Schema Error] ' . $e->getMessage());
        return false;
    }
}

/**
 * Sinh hoặc đọc cấu hình Kênh tiếp nhận tin Phòng ban IT từ bảng `site_settings`.
 *
 * @return array{enabled:bool, auto_publish_trusted:bool, webhook_key:string}
 */
function getItChannelConfig(PDO $pdo): array
{
    $fallbackKey = hash('sha256', 'uth-status-it-channel-' . (defined('DB_NAME') ? DB_NAME : 'uth'));
    $defaults = [
        'enabled'              => true,
        'auto_publish_trusted' => true,
        'webhook_key'          => substr($fallbackKey, 0, 32),
    ];

    if (!ensureSiteSettingsTable($pdo)) {
        return $defaults;
    }

    try {
        $stmt = $pdo->prepare('SELECT setting_value FROM site_settings WHERE setting_key = :k LIMIT 1');
        $stmt->execute([':k' => IT_CHANNEL_CONFIG_KEY]);
        $raw = $stmt->fetchColumn();
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return [
                    'enabled'              => isset($decoded['enabled']) ? (bool) $decoded['enabled'] : true,
                    'auto_publish_trusted' => isset($decoded['auto_publish_trusted']) ? (bool) $decoded['auto_publish_trusted'] : false,
                    'webhook_key'          => !empty($decoded['webhook_key']) ? (string) $decoded['webhook_key'] : $defaults['webhook_key'],
                ];
            }
        }

        if (!$pdo->inTransaction()) {
            $defaults['webhook_key'] = bin2hex(random_bytes(16));
            saveItChannelConfig($pdo, $defaults, null);
        }
    } catch (Throwable $e) {
        error_log('[IT Channel Config Read Error] ' . $e->getMessage());
    }

    return $defaults;
}

/**
 * Lưu cấu hình kênh tiếp nhận tin Phòng ban IT.
 *
 * @return array{enabled:bool, auto_publish_trusted:bool, webhook_key:string}
 */
function saveItChannelConfig(PDO $pdo, array $cfg, ?int $userId = null): array
{
    ensureSiteSettingsTable($pdo);

    $clean = [
        'enabled'              => isset($cfg['enabled']) ? (bool) $cfg['enabled'] : true,
        'auto_publish_trusted' => isset($cfg['auto_publish_trusted']) ? (bool) $cfg['auto_publish_trusted'] : false,
        'webhook_key'          => trim((string) ($cfg['webhook_key'] ?? '')),
    ];
    if ($clean['webhook_key'] === '') {
        $clean['webhook_key'] = bin2hex(random_bytes(16));
    }

    $json = json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $stmt = $pdo->prepare(
        'INSERT INTO site_settings (setting_key, setting_value, updated_by, updated_at)
         VALUES (:k, :v, :ub, NOW())
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by), updated_at = NOW()'
    );
    $stmt->execute([
        ':k'  => IT_CHANNEL_CONFIG_KEY,
        ':v'  => $json,
        ':ub' => $userId,
    ]);

    return $clean;
}

/**
 * Nhãn tiếng Việt cho loại tin, mức độ, trạng thái và hành động xử lý của Admin.
 *
 * @return array<string, string>
 */
function mapItAnnouncementMeta(array $row): array
{
    $cat = (string) ($row['category'] ?? 'notice');
    $pri = (string) ($row['priority'] ?? 'normal');
    $st  = (string) ($row['status'] ?? 'new');
    $act = (string) ($row['action_taken'] ?? '');

    $catMap = [
        'notice'      => ['label' => 'Thông báo chung',      'badge' => 'bg-primary-subtle text-primary border border-primary-subtle', 'level' => 'info'],
        'warning'     => ['label' => 'Cảnh báo sớm',         'badge' => 'bg-warning-subtle text-warning-emphasis border border-warning-subtle', 'level' => 'warning'],
        'outage'      => ['label' => 'Báo Sự cố từ IT',      'badge' => 'bg-danger-subtle text-danger border border-danger-subtle', 'level' => 'danger'],
        'maintenance' => ['label' => 'Đề xuất Bảo trì IT',   'badge' => 'bg-warning-subtle text-warning-emphasis border border-warning-subtle', 'level' => 'warning'],
        'recovery'    => ['label' => 'IT báo Đã hoàn thành', 'badge' => 'bg-success-subtle text-success border border-success-subtle', 'level' => 'success'],
    ];
    $priMap = [
        'low'    => ['label' => 'Thấp',        'badge' => 'bg-secondary-subtle text-secondary-emphasis'],
        'normal' => ['label' => 'Bình thường', 'badge' => 'bg-info-subtle text-info-emphasis'],
        'high'   => ['label' => 'Cao',         'badge' => 'bg-warning-subtle text-warning-emphasis'],
        'urgent' => ['label' => 'Khẩn cấp',    'badge' => 'bg-danger text-white'],
    ];
    $stMap = [
        'new'       => ['label' => 'Chờ xử lý cũ', 'badge' => 'bg-warning text-dark'],
        'published' => ['label' => 'Đã công bố / Đang mở', 'badge' => 'bg-primary'],
        'archived'  => ['label' => 'Đã hoàn tất / Lưu trữ', 'badge' => 'bg-secondary'],
    ];
    $actMap = [
        'incident_created'     => 'Đã công bố Sự cố',
        'maintenance_created'  => 'Đã lên Lịch bảo trì',
        'restored_operational' => 'Đã khôi phục bình thường',
        'published_notice'     => 'Đã đăng bản tin SV',
        'retracted'            => 'Đã thu hồi',
    ];

    $cm = $catMap[$cat] ?? $catMap['notice'];
    $pm = $priMap[$pri] ?? $priMap['normal'];
    $sm = $stMap[$st] ?? $stMap['new'];
    $actLabel = $actMap[$act] ?? '';

    if ($act === 'retracted') {
        $sm = ['label' => 'Đã thu hồi do gửi nhầm', 'badge' => 'bg-secondary-subtle text-secondary-emphasis border'];
    } elseif ($act === 'restored_operational') {
        $sm = ['label' => 'Đã khôi phục bình thường', 'badge' => 'bg-success'];
    } elseif ($act === 'incident_created') {
        $sm = ['label' => 'Đã công bố Sự cố', 'badge' => 'bg-danger'];
    } elseif ($act === 'maintenance_created') {
        $sm = ['label' => 'Đã đăng Lịch bảo trì', 'badge' => 'bg-warning text-dark'];
    } elseif (((int) ($row['published_to_students'] ?? 0)) === 1 && $st === 'published') {
        $sm = ['label' => 'Đã công bố tới SV', 'badge' => 'bg-success'];
    }

    return [
        'category_label' => $cm['label'],
        'category_badge' => $cm['badge'],
        'level'          => ($pri === 'urgent' && $cat !== 'recovery') ? 'danger' : $cm['level'],
        'priority_label' => $pm['label'],
        'priority_badge' => $pm['badge'],
        'status_label'   => $sm['label'],
        'status_badge'   => $sm['badge'],
        'action_label'   => $actLabel,
    ];
}

function normalizeItChannelDatetime(mixed $raw): ?string
{
    $str = trim((string) ($raw ?? ''));
    if ($str === '') {
        return null;
    }
    $ts = strtotime($str);
    return $ts !== false ? date('Y-m-d H:i:s', $ts) : null;
}

/**
 * Tiếp nhận một thông báo đến từ Phòng ban IT (hoặc công cụ giám sát ngoài) đưa vào hàng chờ Admin.
 *
 * @return array{ok:bool, error?:string, id?:int, status?:string, published_to_students?:bool, deduplicated?:bool}
 */
function ingestItChannelAnnouncement(PDO $pdo, array $input, ?int $actorId = null, string $actorName = 'Phòng ban IT UTH'): array
{
    if (!ensureItChannelAnnouncementsTable($pdo)) {
        return ['ok' => false, 'error' => 'Bảng lưu trữ thông báo Phòng ban IT chưa sẵn sàng.'];
    }

    $title   = trim((string) ($input['title'] ?? ''));
    $content = trim((string) ($input['content'] ?? ($input['message'] ?? '')));
    if ($title === '' || $content === '') {
        return ['ok' => false, 'error' => 'Vui lòng cung cấp đầy đủ tiêu đề và nội dung thông báo từ Phòng ban IT.'];
    }

    $sourceChannel = substr(trim((string) ($input['source_channel'] ?? 'it_department')), 0, 60) ?: 'it_department';
    $sourceName    = substr(trim((string) ($input['source_name'] ?? 'Phòng ban IT UTH')), 0, 120) ?: 'Phòng ban IT UTH';

    $category = strtolower(trim((string) ($input['category'] ?? 'notice')));
    if (!in_array($category, ['notice', 'warning', 'outage', 'maintenance', 'recovery'], true)) {
        $category = 'notice';
    }

    $priority = strtolower(trim((string) ($input['priority'] ?? 'normal')));
    if (!in_array($priority, ['low', 'normal', 'high', 'urgent'], true)) {
        $priority = 'normal';
    }

    $serviceId = !empty($input['service_id']) ? (int) $input['service_id'] : null;
    if ($serviceId === null && !empty($input['service_name'])) {
        $svcName = trim((string) $input['service_name']);
        $sStmt = $pdo->prepare('SELECT id FROM services WHERE name = :sname LIMIT 1');
        $sStmt->execute([':sname' => $svcName]);
        $foundSid = $sStmt->fetchColumn();
        if ($foundSid) {
            $serviceId = (int) $foundSid;
        }
    } elseif ($serviceId !== null) {
        $chkSvc = $pdo->prepare('SELECT id FROM services WHERE id = :sid LIMIT 1');
        $chkSvc->execute([':sid' => $serviceId]);
        if (!$chkSvc->fetchColumn()) {
            $serviceId = null;
        }
    }

    $scheduledAt = normalizeItChannelDatetime($input['scheduled_at'] ?? null);
    $expectedEnd = normalizeItChannelDatetime($input['expected_end'] ?? null);

    $externalRef = trim((string) ($input['external_ref'] ?? ''));
    $externalRef = $externalRef !== '' ? substr($externalRef, 0, 120) : null;

    $cfg = getItChannelConfig($pdo);
    $autoPublish = isset($input['auto_publish'])
        ? filter_var($input['auto_publish'], FILTER_VALIDATE_BOOLEAN)
        : (bool) $cfg['auto_publish_trusted'];

    $status = $autoPublish ? 'published' : 'new';
    $publishedFlag = $autoPublish ? 1 : 0;

    if ($externalRef !== null) {
        $dupStmt = $pdo->prepare('SELECT id FROM it_channel_announcements WHERE external_ref = :eref LIMIT 1');
        $dupStmt->execute([':eref' => $externalRef]);
        $existingId = (int) $dupStmt->fetchColumn();
        if ($existingId > 0) {
            $up = $pdo->prepare(
                'UPDATE it_channel_announcements
                 SET source_channel = :sc, source_name = :sn, category = :cat, priority = :pri,
                     service_id = :sid, title = :title, content = :content,
                     scheduled_at = :sched, expected_end = :eend,
                     status = :st, published_to_students = :pub, updated_at = NOW()
                 WHERE id = :id'
            );
            $up->execute([
                ':sc'      => $sourceChannel,
                ':sn'      => $sourceName,
                ':cat'     => $category,
                ':pri'     => $priority,
                ':sid'     => $serviceId,
                ':title'   => substr($title, 0, 220),
                ':content' => $content,
                ':sched'   => $scheduledAt,
                ':eend'    => $expectedEnd,
                ':st'      => $status,
                ':pub'     => $publishedFlag,
                ':id'      => $existingId,
            ]);
            return [
                'ok'                    => true,
                'id'                    => $existingId,
                'status'                => $status,
                'published_to_students' => $publishedFlag === 1,
                'deduplicated'          => true,
            ];
        }
    }

    $ins = $pdo->prepare(
        'INSERT INTO it_channel_announcements
         (source_channel, source_name, category, priority, service_id, title, content, scheduled_at, expected_end, external_ref, status, published_to_students, action_taken, created_by, processed_by, created_at, updated_at)
         VALUES (:sc, :sn, :cat, :pri, :sid, :title, :content, :sched, :eend, :eref, :st, :pub, :act, :cby, :pby, NOW(), NOW())'
    );
    $ins->execute([
        ':sc'      => $sourceChannel,
        ':sn'      => $sourceName,
        ':cat'     => $category,
        ':pri'     => $priority,
        ':sid'     => $serviceId,
        ':title'   => substr($title, 0, 220),
        ':content' => $content,
        ':sched'   => $scheduledAt,
        ':eend'    => $expectedEnd,
        ':eref'    => $externalRef,
        ':st'      => $status,
        ':pub'     => $publishedFlag,
        ':act'     => $autoPublish ? 'published_notice' : null,
        ':cby'     => $actorId,
        ':pby'     => $autoPublish ? $actorId : null,
    ]);
    $newId = (int) $pdo->lastInsertId();

    try {
        $ip = function_exists('getClientIpAddress') ? getClientIpAddress() : ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
        $log = $pdo->prepare(
            'INSERT INTO activity_logs (user_id, username, action, target_type, target_id, details, ip_address, created_at)
             VALUES (:uid, :uname, "it_channel_inbound", "it_channel", :tid, :details, :ip, NOW())'
        );
        $log->execute([
            ':uid'     => $actorId,
            ':uname'   => substr($actorName !== '' ? $actorName : $sourceName, 0, 80),
            ':tid'     => $newId,
            ':details' => "Nhận thông báo Phòng ban IT [#{$newId}] ({$category}): {$title}",
            ':ip'      => substr((string) $ip, 0, 45),
        ]);
    } catch (Throwable $e) {
        error_log('[IT Channel Audit Error] ' . $e->getMessage());
    }

    return [
        'ok'                    => true,
        'id'                    => $newId,
        'status'                => $status,
        'published_to_students' => $publishedFlag === 1,
        'deduplicated'          => false,
    ];
}

/**
 * Admin bấm "Công bố Sự cố" từ thông báo Phòng ban IT -> Tạo bản ghi `incidents`, cập nhật trạng thái dịch vụ và đánh dấu tin đã xử lý.
 *
 * @return array{ok:bool, error?:string, incident_id?:int, service_ids?:int[]}
 */
function publishIncidentFromItAnnouncement(PDO $pdo, int $announcementId, int $adminId, string $adminName, array $overrides = []): array
{
    if (!ensureItChannelAnnouncementsTable($pdo)) {
        return ['ok' => false, 'error' => 'Bảng Kênh Tin CNTT chưa sẵn sàng.'];
    }

    $stmt = $pdo->prepare('SELECT * FROM it_channel_announcements WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $announcementId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return ['ok' => false, 'error' => "Không tìm thấy thông báo Phòng ban IT #{$announcementId}."];
    }

    $title = trim((string) ($overrides['title'] ?? $row['title'] ?? ''));
    $message = trim((string) ($overrides['message'] ?? $row['content'] ?? ''));
    if ($title === '' || $message === '') {
        return ['ok' => false, 'error' => 'Thiếu tiêu đề hoặc nội dung công bố sự cố.'];
    }

    $severity = strtolower(trim((string) ($overrides['severity'] ?? '')));
    if (!in_array($severity, ['minor', 'major', 'critical'], true)) {
        $pri = (string) ($row['priority'] ?? 'normal');
        $severity = match ($pri) {
            'urgent' => 'critical',
            'high'   => 'major',
            default  => 'minor',
        };
    }

    $incStatus = strtolower(trim((string) ($overrides['incident_status'] ?? 'investigating')));
    if (!in_array($incStatus, ['investigating', 'identified', 'monitoring'], true)) {
        $incStatus = 'investigating';
    }

    $serviceIds = [];
    if (!empty($overrides['service_ids']) && is_array($overrides['service_ids'])) {
        $serviceIds = array_values(array_unique(array_filter(array_map('intval', $overrides['service_ids']), fn($id) => $id > 0)));
    } elseif (!empty($overrides['service_id'])) {
        $serviceIds = [(int) $overrides['service_id']];
    } elseif (!empty($row['service_id'])) {
        $serviceIds = [(int) $row['service_id']];
    }

    $actorUserId = $adminId > 0 ? $adminId : null;
    $etaAt = parseOptionalEtaDatetime(isset($overrides['expected_resolved_at']) ? (string) $overrides['expected_resolved_at'] : null);
    $workaroundNote = sanitizeWorkaroundNote(isset($overrides['workaround_note']) ? (string) $overrides['workaround_note'] : null);
    $hasEtaCols = ensureIncidentEtaWorkaroundColumns($pdo);

    $ownsTx = !$pdo->inTransaction();
    if ($ownsTx) {
        $pdo->beginTransaction();
    }

    try {
        if ($hasEtaCols) {
            $insInc = $pdo->prepare(
                'INSERT INTO incidents (title, severity, status, started_at, expected_resolved_at, workaround_note, created_by, created_at, updated_at)
                 VALUES (:title, :sev, :st, NOW(), :eta_at, :workaround, :cby, NOW(), NOW())'
            );
            $insInc->execute([
                ':title'      => substr($title, 0, 200),
                ':sev'        => $severity,
                ':st'         => $incStatus,
                ':eta_at'     => $etaAt,
                ':workaround' => $workaroundNote,
                ':cby'        => $actorUserId,
            ]);
        } else {
            $insInc = $pdo->prepare(
                'INSERT INTO incidents (title, severity, status, started_at, created_by, created_at, updated_at)
                 VALUES (:title, :sev, :st, NOW(), :cby, NOW(), NOW())'
            );
            $insInc->execute([
                ':title' => substr($title, 0, 200),
                ':sev'   => $severity,
                ':st'    => $incStatus,
                ':cby'   => $actorUserId,
            ]);
        }
        $incidentId = (int) $pdo->lastInsertId();

        $insUpd = $pdo->prepare(
            'INSERT INTO incident_updates (incident_id, status, message, created_by, created_at)
             VALUES (:iid, :st, :msg, :cby, NOW())'
        );
        $insUpd->execute([
            ':iid' => $incidentId,
            ':st'  => $incStatus,
            ':msg' => $message,
            ':cby' => $actorUserId,
        ]);

        if ($serviceIds !== []) {
            $insLink = $pdo->prepare('INSERT INTO incident_services (incident_id, service_id) VALUES (:iid, :sid)');
            foreach ($serviceIds as $sid) {
                $insLink->execute([':iid' => $incidentId, ':sid' => $sid]);
                reconcileServiceStatus(
                    $pdo,
                    $sid,
                    $actorUserId,
                    "Công bố sự cố #{$incidentId} từ thông báo Phòng IT #{$announcementId}"
                );
            }
        }

        $alsoPublishFeed = !empty($overrides['also_publish_feed']) ? 1 : 0;
        $upIt = $pdo->prepare(
            'UPDATE it_channel_announcements
             SET status = "published", published_to_students = :pub,
                 action_taken = "incident_created", linked_incident_id = :iid,
                 processed_by = :pby, updated_at = NOW()
             WHERE id = :id'
        );
        $upIt->execute([
            ':pub' => $alsoPublishFeed,
            ':iid' => $incidentId,
            ':pby' => $actorUserId,
            ':id'  => $announcementId,
        ]);

        if ($ownsTx) {
            $pdo->commit();
        }

        try {
            $ip = function_exists('getClientIpAddress') ? getClientIpAddress() : ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
            $pdo->prepare(
                'INSERT INTO activity_logs (user_id, username, action, target_type, target_id, details, ip_address, created_at)
                 VALUES (:uid, :uname, "it_channel_publish_incident", "incident", :tid, :det, :ip, NOW())'
            )->execute([
                ':uid'   => $actorUserId,
                ':uname' => substr($adminName, 0, 80),
                ':tid'   => $incidentId,
                ':det'   => "Công bố sự cố #{$incidentId} từ thông báo Phòng IT #{$announcementId}: {$title}",
                ':ip'    => substr((string) $ip, 0, 45),
            ]);
        } catch (Throwable $ignore) {
        }

        return ['ok' => true, 'incident_id' => $incidentId, 'service_ids' => $serviceIds];
    } catch (Throwable $e) {
        if ($ownsTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[IT Channel Publish Incident Error] ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Không thể công bố sự cố từ thông báo CNTT.'];
    }
}

/**
 * Admin bấm "Lên lịch Bảo trì" từ thông báo Phòng ban IT -> Tạo bản ghi `maintenances`, cập nhật dịch vụ nếu đang bảo trì ngay.
 *
 * @return array{ok:bool, error?:string, maintenance_id?:int, service_ids?:int[]}
 */
function scheduleMaintenanceFromItAnnouncement(PDO $pdo, int $announcementId, int $adminId, string $adminName, array $overrides = []): array
{
    if (!ensureItChannelAnnouncementsTable($pdo)) {
        return ['ok' => false, 'error' => 'Bảng Kênh Tin CNTT chưa sẵn sàng.'];
    }

    $stmt = $pdo->prepare('SELECT * FROM it_channel_announcements WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $announcementId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return ['ok' => false, 'error' => "Không tìm thấy thông báo Phòng ban IT #{$announcementId}."];
    }

    $title = trim((string) ($overrides['title'] ?? $row['title'] ?? ''));
    $desc  = trim((string) ($overrides['description'] ?? $row['content'] ?? ''));
    if ($title === '') {
        return ['ok' => false, 'error' => 'Thiếu tiêu đề lịch bảo trì.'];
    }

    $sched = normalizeItChannelDatetime($overrides['scheduled_at'] ?? $row['scheduled_at'] ?? null) ?: date('Y-m-d H:i:s');
    $eend  = normalizeItChannelDatetime($overrides['expected_end'] ?? $row['expected_end'] ?? null) ?: date('Y-m-d H:i:s', strtotime($sched . ' +2 hours'));
    if (strtotime($eend) <= strtotime($sched)) {
        $eend = date('Y-m-d H:i:s', strtotime($sched . ' +1 hour'));
    }

    $mStatus = strtolower(trim((string) ($overrides['maintenance_status'] ?? 'in_progress')));
    if (!in_array($mStatus, ['scheduled', 'in_progress'], true)) {
        $mStatus = 'scheduled';
    }

    $serviceIds = [];
    if (!empty($overrides['service_ids']) && is_array($overrides['service_ids'])) {
        $serviceIds = array_values(array_unique(array_filter(array_map('intval', $overrides['service_ids']), fn($id) => $id > 0)));
    } elseif (!empty($overrides['service_id'])) {
        $serviceIds = [(int) $overrides['service_id']];
    } elseif (!empty($row['service_id'])) {
        $serviceIds = [(int) $row['service_id']];
    }

    $actorUserId = $adminId > 0 ? $adminId : null;
    $ownsTx = !$pdo->inTransaction();
    if ($ownsTx) {
        $pdo->beginTransaction();
    }

    try {
        $insM = $pdo->prepare(
            'INSERT INTO maintenances (title, description, status, scheduled_at, expected_end, created_by, created_at, updated_at)
             VALUES (:title, :desc, :st, :sched, :eend, :cby, NOW(), NOW())'
        );
        $insM->execute([
            ':title' => substr($title, 0, 200),
            ':desc'  => $desc,
            ':st'    => $mStatus,
            ':sched' => $sched,
            ':eend'  => $eend,
            ':cby'   => $actorUserId,
        ]);
        $maintId = (int) $pdo->lastInsertId();

        if ($serviceIds !== []) {
            $insLink = $pdo->prepare('INSERT INTO maintenance_services (maintenance_id, service_id) VALUES (:mid, :sid)');
            foreach ($serviceIds as $sid) {
                $insLink->execute([':mid' => $maintId, ':sid' => $sid]);
                if ($mStatus === 'in_progress') {
                    reconcileServiceStatus(
                        $pdo,
                        $sid,
                        $actorUserId,
                        "Chuyển bảo trì theo lịch #{$maintId} từ thông báo Phòng IT #{$announcementId}"
                    );
                }
            }
        }

        $alsoPublishFeed = !empty($overrides['also_publish_feed']) ? 1 : 0;
        $upIt = $pdo->prepare(
            'UPDATE it_channel_announcements
             SET status = "published", published_to_students = :pub,
                 action_taken = "maintenance_created", linked_maintenance_id = :mid,
                 processed_by = :pby, updated_at = NOW()
             WHERE id = :id'
        );
        $upIt->execute([
            ':pub' => $alsoPublishFeed,
            ':mid' => $maintId,
            ':pby' => $actorUserId,
            ':id'  => $announcementId,
        ]);

        if ($ownsTx) {
            $pdo->commit();
        }

        try {
            $ip = function_exists('getClientIpAddress') ? getClientIpAddress() : ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
            $pdo->prepare(
                'INSERT INTO activity_logs (user_id, username, action, target_type, target_id, details, ip_address, created_at)
                 VALUES (:uid, :uname, "it_channel_schedule_maintenance", "maintenance", :tid, :det, :ip, NOW())'
            )->execute([
                ':uid'   => $actorUserId,
                ':uname' => substr($adminName, 0, 80),
                ':tid'   => $maintId,
                ':det'   => "Tạo lịch bảo trì #{$maintId} ({$mStatus}) từ thông báo Phòng IT #{$announcementId}: {$title}",
                ':ip'    => substr((string) $ip, 0, 45),
            ]);
        } catch (Throwable $ignore) {
        }

        return ['ok' => true, 'maintenance_id' => $maintId, 'service_ids' => $serviceIds];
    } catch (Throwable $e) {
        if ($ownsTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[IT Channel Schedule Maintenance Error] ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Không thể lên lịch bảo trì từ thông báo CNTT.'];
    }
}

/**
 * Khi Phòng ban IT gửi thông báo Hoàn thành -> Admin bấm "Khôi phục bình thường":
 * Đóng các sự cố đang mở & hoàn tất các lịch bảo trì đang chạy/sắp tới của dịch vụ tương ứng, rồi đưa dịch vụ về "Hoạt động tốt".
 *
 * @return array{ok:bool, error?:string, resolved_incidents?:int, completed_maintenances?:int, restored_services?:int}
 */
function restoreNormalFromItAnnouncement(PDO $pdo, int $announcementId, int $adminId, string $adminName, array $overrides = []): array
{
    if (!ensureItChannelAnnouncementsTable($pdo)) {
        return ['ok' => false, 'error' => 'Bảng Kênh Tin CNTT chưa sẵn sàng.'];
    }

    $stmt = $pdo->prepare('SELECT * FROM it_channel_announcements WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $announcementId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return ['ok' => false, 'error' => "Không tìm thấy thông báo Phòng ban IT #{$announcementId}."];
    }

    $targetServiceId = !empty($overrides['service_id'])
        ? (int) $overrides['service_id']
        : (!empty($row['service_id']) ? (int) $row['service_id'] : null);
    $resolutionNote = trim((string) ($overrides['note'] ?? $row['content'] ?? ''));
    if ($resolutionNote === '') {
        $resolutionNote = 'Phòng ban IT đã xác nhận hoàn tất xử lý. Hệ thống hoạt động bình thường trở lại.';
    }

    $actorUserId = $adminId > 0 ? $adminId : null;
    $ownsTx = !$pdo->inTransaction();
    if ($ownsTx) {
        $pdo->beginTransaction();
    }

    try {
        // 1. Tìm sự cố đang mở liên quan tới dịch vụ (hoặc toàn hệ thống nếu không gắn service_id cụ thể)
        $openIncidents = [];
        if ($targetServiceId !== null) {
            $incStmt = $pdo->prepare(
                "SELECT DISTINCT i.id FROM incidents i
                 INNER JOIN incident_services isc ON isc.incident_id = i.id
                 WHERE isc.service_id = :sid AND i.status <> 'resolved'"
            );
            $incStmt->execute([':sid' => $targetServiceId]);
            $openIncidents = array_map('intval', $incStmt->fetchAll(PDO::FETCH_COLUMN));
        } else {
            $incStmt = $pdo->query("SELECT id FROM incidents WHERE status <> 'resolved'");
            $openIncidents = $incStmt ? array_map('intval', $incStmt->fetchAll(PDO::FETCH_COLUMN)) : [];
        }

        $affectedServiceIds = $targetServiceId !== null ? [$targetServiceId] : [];
        $updInc = $pdo->prepare("UPDATE incidents SET status = 'resolved', resolved_at = NOW(), updated_at = NOW() WHERE id = :id");
        $insIncUpd = $pdo->prepare(
            "INSERT INTO incident_updates (incident_id, status, message, created_by, created_at)
             VALUES (:iid, 'resolved', :msg, :cby, NOW())"
        );
        $incSvcStmt = $pdo->prepare('SELECT service_id FROM incident_services WHERE incident_id = :iid');

        foreach ($openIncidents as $iid) {
            $updInc->execute([':id' => $iid]);
            $insIncUpd->execute([':iid' => $iid, ':msg' => $resolutionNote, ':cby' => $actorUserId]);
            $incSvcStmt->execute([':iid' => $iid]);
            foreach ($incSvcStmt->fetchAll(PDO::FETCH_COLUMN) as $sid) {
                $affectedServiceIds[] = (int) $sid;
            }
        }

        // 2. Tìm lịch bảo trì đang chạy hoặc sắp tới liên quan tới dịch vụ
        $openMaintenances = [];
        if ($targetServiceId !== null) {
            $mStmt = $pdo->prepare(
                "SELECT DISTINCT m.id FROM maintenances m
                 INNER JOIN maintenance_services ms ON ms.maintenance_id = m.id
                 WHERE ms.service_id = :sid AND m.status IN ('in_progress', 'scheduled')"
            );
            $mStmt->execute([':sid' => $targetServiceId]);
            $openMaintenances = array_map('intval', $mStmt->fetchAll(PDO::FETCH_COLUMN));
        } else {
            $mStmt = $pdo->query("SELECT id FROM maintenances WHERE status IN ('in_progress', 'scheduled')");
            $openMaintenances = $mStmt ? array_map('intval', $mStmt->fetchAll(PDO::FETCH_COLUMN)) : [];
        }

        $updMaint = $pdo->prepare("UPDATE maintenances SET status = 'completed', updated_at = NOW() WHERE id = :id");
        $mSvcStmt = $pdo->prepare('SELECT service_id FROM maintenance_services WHERE maintenance_id = :mid');
        foreach ($openMaintenances as $mid) {
            $updMaint->execute([':id' => $mid]);
            $mSvcStmt->execute([':mid' => $mid]);
            foreach ($mSvcStmt->fetchAll(PDO::FETCH_COLUMN) as $sid) {
                $affectedServiceIds[] = (int) $sid;
            }
        }

        // Nếu không có service nào được ghi nhận từ incident/maintenance, kiểm tra các dịch vụ đang khác operational
        if ($targetServiceId === null && $affectedServiceIds === []) {
            $nonOpStmt = $pdo->query("SELECT id FROM services WHERE status <> 'operational'");
            if ($nonOpStmt) {
                foreach ($nonOpStmt->fetchAll(PDO::FETCH_COLUMN) as $sid) {
                    $affectedServiceIds[] = (int) $sid;
                }
            }
        }

        $affectedServiceIds = array_values(array_unique(array_filter($affectedServiceIds, fn($id) => $id > 0)));
        $restoredServices = 0;
        foreach ($affectedServiceIds as $sid) {
            $resRec = reconcileServiceStatus(
                $pdo,
                $sid,
                $actorUserId,
                "Khôi phục bình thường theo báo cáo hoàn thành từ Phòng IT #{$announcementId}",
                'operational',
                true
            );
            if ($resRec !== null) {
                $restoredServices++;
            }
        }

        // Đánh dấu thông báo IT đã được xử lý khôi phục hoàn tất (và không giữ bản tin cảnh báo nữa)
        $pdo->prepare(
            'UPDATE it_channel_announcements
             SET status = "archived", published_to_students = 0,
                 action_taken = "restored_operational", processed_by = :pby, updated_at = NOW()
             WHERE id = :id'
        )->execute([':pby' => $actorUserId, ':id' => $announcementId]);

        if ($ownsTx) {
            $pdo->commit();
        }

        try {
            $ip = function_exists('getClientIpAddress') ? getClientIpAddress() : ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
            $pdo->prepare(
                'INSERT INTO activity_logs (user_id, username, action, target_type, target_id, details, ip_address, created_at)
                 VALUES (:uid, :uname, "it_channel_restore_normal", "it_channel", :tid, :det, :ip, NOW())'
            )->execute([
                ':uid'   => $actorUserId,
                ':uname' => substr($adminName, 0, 80),
                ':tid'   => $announcementId,
                ':det'   => "Khôi phục bình thường từ thông báo Phòng IT #{$announcementId}: đóng " . count($openIncidents) . " sự cố, hoàn tất " . count($openMaintenances) . " lịch bảo trì, khôi phục {$restoredServices} dịch vụ.",
                ':ip'    => substr((string) $ip, 0, 45),
            ]);
        } catch (Throwable $ignore) {
        }

        return [
            'ok'                     => true,
            'resolved_incidents'     => count($openIncidents),
            'completed_maintenances' => count($openMaintenances),
            'restored_services'      => $restoredServices,
        ];
    } catch (Throwable $e) {
        if ($ownsTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[IT Channel Restore Normal Error] ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Không thể khôi phục trạng thái bình thường từ thông báo CNTT.'];
    }
}

/**
 * Đảm bảo cột `users.role` hỗ trợ vai trò `'it_staff'` và khởi tạo tài khoản mẫu Phòng ban IT (`phongit` / `PhongIT@123`).
 */
function ensureItStaffRoleAndDefaultAccount(PDO $pdo): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }

    try {
        if ($pdo->inTransaction()) {
            return;
        }

        $colStmt = $pdo->query(
            "SELECT COLUMN_TYPE FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = 'role' LIMIT 1"
        );
        $colType = strtolower((string) ($colStmt ? $colStmt->fetchColumn() : ''));
        if ($colType !== '' && !str_contains($colType, "'it_staff'")) {
            $pdo->exec("ALTER TABLE `users` MODIFY COLUMN `role` ENUM('admin','it_staff','student') NOT NULL DEFAULT 'student'");
        }

        $chk = $pdo->prepare("SELECT id FROM users WHERE username = 'phongit' LIMIT 1");
        $chk->execute();
        if (!$chk->fetchColumn()) {
            $hash = password_hash('PhongIT@123', PASSWORD_BCRYPT);
            $ins = $pdo->prepare(
                "INSERT INTO users (username, full_name, email, password, role, status, expires_at, created_at)
                 VALUES ('phongit', 'Phòng Hạ tầng & Mạng CNTT UTH', 'it.department@uth.edu.vn', :pass, 'it_staff', 'active', NULL, NOW())"
            );
            $ins->execute([':pass' => $hash]);
        }

        $ensured = true;
    } catch (Throwable $e) {
        error_log('[IT Staff Ensure Error] ' . $e->getMessage());
    }
}

/**
 * Nhãn tiếng Việt cho trạng thái tiến độ Phòng ban IT & trạng thái sự cố / bảo trì liên kết.
 */
function mapItProgressStatusLabel(string $status): string
{
    return match ($status) {
        'investigating' => 'Đang kiểm tra / điều tra',
        'identified'    => 'Đã xác định nguyên nhân',
        'monitoring'    => 'Đang theo dõi ổn định',
        'resolved'      => 'Đã khắc phục hoàn toàn',
        'scheduled'     => 'Đã lên lịch',
        'in_progress'   => 'Đang bảo trì',
        'completed'     => 'Đã hoàn tất bảo trì',
        'cancelled'     => 'Đã hủy',
        'retracted'     => 'Đã thu hồi do gửi nhầm',
        default         => $status,
    };
}

/**
 * Tiếp nhận thông báo tin cậy từ Phòng ban IT và TỰ ĐỘNG CÔNG BỐ / ÁP DỤNG NGAY (bỏ qua bước chờ Admin duyệt):
 *  - `outage`      -> Tự động tạo bản ghi `incidents`, cập nhật trạng thái dịch vụ & phát hành lên bảng tin Sinh viên.
 *  - `maintenance` -> Tự động tạo bản ghi `maintenances` (`scheduled` nếu giờ bắt đầu ở tương lai, `in_progress` nếu đã đến giờ) & phát hành lên bảng tin Sinh viên. KHÔNG khóa trang UTH STATUS.
 *  - `recovery`    -> Tự động đóng sự cố đang mở, hoàn tất lịch bảo trì & khôi phục dịch vụ về `operational`.
 *  - `warning`/`notice` -> Tự động phát hành ngay lên bảng tin Sinh viên.
 *
 * @return array<string, mixed>
 */
function submitAndAutoPublishItAnnouncement(PDO $pdo, array $input, ?int $actorId = null, string $actorName = 'Phòng ban IT UTH'): array
{
    $ingestInput = array_merge($input, ['auto_publish' => true]);
    $ingest = ingestItChannelAnnouncement($pdo, $ingestInput, $actorId, $actorName);
    if (empty($ingest['ok'])) {
        return $ingest;
    }

    $aid = (int) ($ingest['id'] ?? 0);
    $category = strtolower(trim((string) ($input['category'] ?? 'notice')));
    $uid = ($actorId !== null && $actorId > 0) ? $actorId : 0;

    if ($category === 'outage') {
        $pub = publishIncidentFromItAnnouncement($pdo, $aid, $uid, $actorName, [
            'also_publish_feed'    => true,
            'expected_resolved_at' => $input['expected_resolved_at'] ?? null,
            'workaround_note'      => $input['workaround_note'] ?? null,
        ]);
        if (!empty($pub['ok'])) {
            return [
                'ok'                    => true,
                'id'                    => $aid,
                'status'                => 'published',
                'published_to_students' => true,
                'deduplicated'          => !empty($ingest['deduplicated']),
                'auto_action'           => 'incident_created',
                'incident_id'           => (int) $pub['incident_id'],
                'service_ids'           => $pub['service_ids'] ?? [],
            ];
        }
        return [
            'ok'                    => true,
            'id'                    => $aid,
            'status'                => 'published',
            'published_to_students' => true,
            'deduplicated'          => !empty($ingest['deduplicated']),
            'auto_action'           => 'published_notice',
            'warning'               => $pub['error'] ?? null,
        ];
    }

    if ($category === 'maintenance') {
        $schedNorm = normalizeItChannelDatetime($input['scheduled_at'] ?? null);
        $mStatus = ($schedNorm !== null && strtotime($schedNorm) > time()) ? 'scheduled' : 'in_progress';
        $mRes = scheduleMaintenanceFromItAnnouncement($pdo, $aid, $uid, $actorName, [
            'maintenance_status' => $mStatus,
            'also_publish_feed'  => true,
        ]);
        if (!empty($mRes['ok'])) {
            return [
                'ok'                    => true,
                'id'                    => $aid,
                'status'                => 'published',
                'published_to_students' => true,
                'deduplicated'          => !empty($ingest['deduplicated']),
                'auto_action'           => 'maintenance_created',
                'maintenance_id'        => (int) $mRes['maintenance_id'],
                'maintenance_status'    => $mStatus,
                'service_ids'           => $mRes['service_ids'] ?? [],
            ];
        }
        return [
            'ok'                    => true,
            'id'                    => $aid,
            'status'                => 'published',
            'published_to_students' => true,
            'deduplicated'          => !empty($ingest['deduplicated']),
            'auto_action'           => 'published_notice',
            'warning'               => $mRes['error'] ?? null,
        ];
    }

    if ($category === 'recovery') {
        $recRes = restoreNormalFromItAnnouncement($pdo, $aid, $uid, $actorName, []);
        if (!empty($recRes['ok'])) {
            return [
                'ok'                     => true,
                'id'                     => $aid,
                'status'                 => 'archived',
                'published_to_students'  => false,
                'deduplicated'           => !empty($ingest['deduplicated']),
                'auto_action'            => 'restored_operational',
                'resolved_incidents'     => (int) ($recRes['resolved_incidents'] ?? 0),
                'completed_maintenances' => (int) ($recRes['completed_maintenances'] ?? 0),
                'restored_services'      => (int) ($recRes['restored_services'] ?? 0),
            ];
        }
    }

    return [
        'ok'                    => true,
        'id'                    => $aid,
        'status'                => (string) ($ingest['status'] ?? 'published'),
        'published_to_students' => true,
        'deduplicated'          => !empty($ingest['deduplicated']),
        'auto_action'           => 'published_notice',
    ];
}

/**
 * Truy vấn danh sách thông báo Phòng ban IT kèm trạng thái đồng bộ trực tiếp từ Admin UTH STATUS (Sự cố / Bảo trì liên kết).
 *
 * @return array<int, array<string, mixed>>
 */
function fetchItDepartmentAnnouncements(PDO $pdo, ?int $createdByUserId = null, int $limit = 80): array
{
    if (!ensureItChannelAnnouncementsTable($pdo)) {
        return [];
    }

    $limit = max(1, min(200, $limit));
    $whereSql = '';
    $params = [];
    if ($createdByUserId !== null && $createdByUserId > 0) {
        $whereSql = "WHERE (a.created_by = :uid OR a.source_channel = 'it_department_portal')";
        $params[':uid'] = $createdByUserId;
    }

    $hasEtaCols = ensureIncidentEtaWorkaroundColumns($pdo);
    $etaSelect = $hasEtaCols
        ? 'i.expected_resolved_at AS linked_incident_eta, i.workaround_note AS linked_incident_workaround,'
        : 'NULL AS linked_incident_eta, NULL AS linked_incident_workaround,';

    $sql = "SELECT a.*,
                   COALESCE(s.name, 'Hệ thống chung') AS service_name,
                   i.status AS linked_incident_status,
                   i.title AS linked_incident_title,
                   i.resolved_at AS linked_incident_resolved_at,
                   {$etaSelect}
                   m.status AS linked_maintenance_status,
                   m.title AS linked_maintenance_title,
                   u.username AS processed_by_name
            FROM it_channel_announcements a
            LEFT JOIN services s ON s.id = a.service_id
            LEFT JOIN incidents i ON i.id = a.linked_incident_id
            LEFT JOIN maintenances m ON m.id = a.linked_maintenance_id
            LEFT JOIN users u ON u.id = a.processed_by
            {$whereSql}
            ORDER BY (a.status = 'new') DESC, a.updated_at DESC, a.id DESC
            LIMIT {$limit}";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/**
 * Phòng ban IT cập nhật tiến độ hoặc đánh dấu Đã khắc phục / Hoàn tất ngay trên danh sách đã gửi.
 * Tự động đồng bộ sang bảng incidents / maintenances / services bên Admin UTH STATUS và Trang Sinh viên.
 *
 * @return array{ok:bool, error?:string, synced_target?:string, incident_status?:string, maintenance_status?:string, restored_services?:int}
 */
function updateItAnnouncementProgressFromDepartment(
    PDO $pdo,
    int $announcementId,
    string $newProgressStatus,
    string $note,
    int $actorId,
    string $actorName
): array {
    if (!ensureItChannelAnnouncementsTable($pdo)) {
        return ['ok' => false, 'error' => 'Bảng Kênh Tin CNTT chưa sẵn sàng.'];
    }

    $newProgressStatus = strtolower(trim($newProgressStatus));
    $validProgress = ['investigating', 'identified', 'monitoring', 'resolved', 'scheduled', 'in_progress', 'completed'];
    if (!in_array($newProgressStatus, $validProgress, true)) {
        return ['ok' => false, 'error' => 'Trạng thái cập nhật không hợp lệ.'];
    }

    $note = trim($note);
    if ($note === '') {
        $note = match ($newProgressStatus) {
            'resolved'    => 'Phòng ban IT đã khắc phục hoàn toàn sự cố. Hệ thống hoạt động bình thường trở lại.',
            'completed'   => 'Phòng ban IT đã hoàn tất đợt bảo trì. Hệ thống hoạt động bình thường trở lại.',
            'monitoring'  => 'Phòng ban IT đã xử lý tạm thời và đang theo dõi độ ổn định hệ thống.',
            'identified'  => 'Phòng ban IT đã xác định nguyên nhân gốc và đang tiến hành khắc phục.',
            'in_progress' => 'Phòng ban IT đang thực hiện bảo trì theo kế hoạch.',
            'scheduled'   => 'Lịch bảo trì đang chờ thực hiện theo khung giờ dự kiến.',
            default       => 'Phòng ban IT đang tiếp nhận kiểm tra và điều tra sự cố.',
        };
    }

    $stmt = $pdo->prepare('SELECT * FROM it_channel_announcements WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $announcementId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return ['ok' => false, 'error' => "Không tìm thấy thông báo #{$announcementId}."];
    }

    $linkedIncId   = !empty($row['linked_incident_id']) ? (int) $row['linked_incident_id'] : 0;
    $linkedMaintId = !empty($row['linked_maintenance_id']) ? (int) $row['linked_maintenance_id'] : 0;
    $targetSvcId   = !empty($row['service_id']) ? (int) $row['service_id'] : 0;
    $isDone        = in_array($newProgressStatus, ['resolved', 'completed'], true);

    $ownsTx = !$pdo->inTransaction();
    if ($ownsTx) {
        $pdo->beginTransaction();
    }

    try {
        $syncedParts = [];
        $restoredServices = 0;
        $affectedServiceIds = $targetSvcId > 0 ? [$targetSvcId] : [];
        $prefixedNote = '[Phòng ban IT cập nhật] ' . $note;

        // 1. Đồng bộ sang Sự cố công bố liên kết (nếu Admin đã công bố)
        $syncedIncidentStatus = null;
        if ($linkedIncId > 0) {
            $incTargetStatus = match ($newProgressStatus) {
                'completed', 'resolved' => 'resolved',
                'identified'            => 'identified',
                'monitoring'            => 'monitoring',
                default                 => 'investigating',
            };
            $syncedIncidentStatus = $incTargetStatus;
            if ($incTargetStatus === 'resolved') {
                $pdo->prepare("UPDATE incidents SET status = 'resolved', resolved_at = NOW(), updated_at = NOW() WHERE id = :id")
                    ->execute([':id' => $linkedIncId]);
            } else {
                $pdo->prepare("UPDATE incidents SET status = :st, updated_at = NOW() WHERE id = :id")
                    ->execute([':st' => $incTargetStatus, ':id' => $linkedIncId]);
            }
            $pdo->prepare(
                "INSERT INTO incident_updates (incident_id, status, message, created_by, created_at)
                 VALUES (:iid, :st, :msg, :cby, NOW())"
            )->execute([
                ':iid' => $linkedIncId,
                ':st'  => $incTargetStatus,
                ':msg' => $prefixedNote,
                ':cby' => $actorId > 0 ? $actorId : null,
            ]);

            $svcStmt = $pdo->prepare('SELECT service_id FROM incident_services WHERE incident_id = :iid');
            $svcStmt->execute([':iid' => $linkedIncId]);
            foreach ($svcStmt->fetchAll(PDO::FETCH_COLUMN) as $sid) {
                $affectedServiceIds[] = (int) $sid;
            }
            $syncedParts[] = "Sự cố #{$linkedIncId} -> " . mapItProgressStatusLabel($incTargetStatus);
        }

        // 2. Đồng bộ sang Lịch bảo trì liên kết (nếu Admin đã tạo)
        $syncedMaintStatus = null;
        if ($linkedMaintId > 0) {
            $mTargetStatus = match ($newProgressStatus) {
                'resolved', 'completed' => 'completed',
                'scheduled'             => 'scheduled',
                default                 => 'in_progress',
            };
            $syncedMaintStatus = $mTargetStatus;
            $pdo->prepare("UPDATE maintenances SET status = :st, updated_at = NOW() WHERE id = :id")
                ->execute([':st' => $mTargetStatus, ':id' => $linkedMaintId]);

            $mSvcStmt = $pdo->prepare('SELECT service_id FROM maintenance_services WHERE maintenance_id = :mid');
            $mSvcStmt->execute([':mid' => $linkedMaintId]);
            foreach ($mSvcStmt->fetchAll(PDO::FETCH_COLUMN) as $sid) {
                $affectedServiceIds[] = (int) $sid;
            }
            $syncedParts[] = "Bảo trì #{$linkedMaintId} -> " . mapItProgressStatusLabel($mTargetStatus);
        }

        // 3. Tự động đồng bộ lại trạng thái dịch vụ (đặc biệt khi IT khắc phục xong / hoàn tất bảo trì)
        $affectedServiceIds = array_values(array_unique(array_filter($affectedServiceIds, fn($id) => $id > 0)));
        if ($affectedServiceIds !== [] && ($isDone || $linkedMaintId > 0)) {
            foreach ($affectedServiceIds as $sid) {
                $rec = reconcileServiceStatus(
                    $pdo,
                    $sid,
                    $actorId > 0 ? $actorId : null,
                    "Đồng bộ tự động từ cập nhật Phòng ban IT #{$announcementId} (" . mapItProgressStatusLabel($newProgressStatus) . ")"
                );
                if ($rec !== null) {
                    $restoredServices++;
                }
            }
        }

        // 4. Cập nhật bản ghi it_channel_announcements
        if ($isDone) {
            $pdo->prepare(
                "UPDATE it_channel_announcements
                 SET status = 'archived', published_to_students = 0,
                     action_taken = 'restored_operational',
                     it_progress_status = :pst, it_progress_note = :pnote,
                     updated_at = NOW()
                 WHERE id = :id"
            )->execute([
                ':pst'   => $newProgressStatus,
                ':pnote' => $note,
                ':id'    => $announcementId,
            ]);
        } else {
            $pdo->prepare(
                "UPDATE it_channel_announcements
                 SET it_progress_status = :pst, it_progress_note = :pnote, updated_at = NOW()
                 WHERE id = :id"
            )->execute([
                ':pst'   => $newProgressStatus,
                ':pnote' => $note,
                ':id'    => $announcementId,
            ]);
        }

        if ($ownsTx) {
            $pdo->commit();
        }

        try {
            $ip = function_exists('getClientIpAddress') ? getClientIpAddress() : ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
            $syncText = $syncedParts !== [] ? ' | Đồng bộ: ' . implode(', ', $syncedParts) : '';
            $pdo->prepare(
                'INSERT INTO activity_logs (user_id, username, action, target_type, target_id, details, ip_address, created_at)
                 VALUES (:uid, :uname, "it_staff_update_progress", "it_channel", :tid, :det, :ip, NOW())'
            )->execute([
                ':uid'   => $actorId > 0 ? $actorId : null,
                ':uname' => substr($actorName, 0, 80),
                ':tid'   => $announcementId,
                ':det'   => "Phòng ban IT cập nhật tin #{$announcementId} sang [" . mapItProgressStatusLabel($newProgressStatus) . "]: {$note}{$syncText}",
                ':ip'    => substr((string) $ip, 0, 45),
            ]);
        } catch (Throwable $ignore) {
        }

        $res = [
            'ok'                => true,
            'synced_target'     => implode(', ', $syncedParts),
            'restored_services' => $restoredServices,
        ];
        if ($syncedIncidentStatus !== null) {
            $res['incident_status'] = $syncedIncidentStatus;
        }
        if ($syncedMaintStatus !== null) {
            $res['maintenance_status'] = $syncedMaintStatus;
        }
        return $res;
    } catch (Throwable $e) {
        if ($ownsTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[IT Staff Progress Update Error] ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Không thể cập nhật tiến độ thông báo. Vui lòng thử lại.'];
    }
}

/**
 * Lấy danh sách các sự cố chính thức đã được Admin duyệt / công bố
 * để Phòng ban IT theo dõi và trực tiếp xử lý nếu thuộc phạm vi chuyên môn.
 *
 * @return array<int, array<string, mixed>>
 */
function fetchPublishedIncidentsForItDepartment(PDO $pdo, int $limit = 60): array
{
    $limit = max(1, min(150, $limit));
    try {
        $sql = "
            SELECT i.id, i.title, i.severity, i.status, i.started_at, i.resolved_at, i.updated_at,
                   COALESCE(u.full_name, u.username, 'Quản trị viên') AS creator_name,
                   GROUP_CONCAT(DISTINCT s.name ORDER BY s.name SEPARATOR ', ') AS affected_services,
                   (SELECT iu.message FROM incident_updates iu WHERE iu.incident_id = i.id ORDER BY iu.created_at DESC, iu.id DESC LIMIT 1) AS latest_update_msg,
                   (SELECT iu.created_at FROM incident_updates iu WHERE iu.incident_id = i.id ORDER BY iu.created_at DESC, iu.id DESC LIMIT 1) AS latest_update_at
            FROM incidents i
            LEFT JOIN users u ON u.id = i.created_by
            LEFT JOIN incident_services isv ON isv.incident_id = i.id
            LEFT JOIN services s ON s.id = isv.service_id
            GROUP BY i.id, i.title, i.severity, i.status, i.started_at, i.resolved_at, i.updated_at, u.full_name, u.username
            ORDER BY CASE WHEN i.status = 'resolved' THEN 1 ELSE 0 END ASC, i.started_at DESC, i.id DESC
            LIMIT {$limit}
        ";
        $stmt = $pdo->query($sql);
        return $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    } catch (Throwable $e) {
        error_log('[IT Dept Fetch Published Incidents Error] ' . $e->getMessage());
        return [];
    }
}

/**
 * Nhãn tiếng Việt cho mức độ sự cố.
 */
function mapIncidentSeverityLabelVi(string $severity): string
{
    return match (strtolower(trim($severity))) {
        'critical' => 'Nghiêm trọng',
        'major'    => 'Lớn',
        default    => 'Nhẹ',
    };
}

/**
 * Phòng ban IT trực tiếp cập nhật / giải quyết một sự cố đã được Admin công bố.
 * Tự động ghi lịch sử `incident_updates`, khôi phục trạng thái dịch vụ và đồng bộ tin Kênh IT liên kết.
 *
 * @return array{ok:bool, error?:string, incident_status?:string, restored_services?:int}
 */
function updatePublishedIncidentFromItDepartment(
    PDO $pdo,
    int $incidentId,
    string $nextStatus,
    string $note,
    int $actorId,
    string $actorName
): array {
    $nextStatus = strtolower(trim($nextStatus));
    $valid = ['investigating', 'identified', 'monitoring', 'resolved'];
    if (!in_array($nextStatus, $valid, true)) {
        return ['ok' => false, 'error' => 'Trạng thái xử lý sự cố không hợp lệ.'];
    }

    $note = trim($note);
    if ($note === '') {
        $note = match ($nextStatus) {
            'resolved'   => 'Phòng ban IT đã khắc phục hoàn toàn sự cố. Hệ thống hoạt động bình thường trở lại.',
            'monitoring' => 'Phòng ban IT đã xử lý tạm thời và đang theo dõi độ ổn định của hệ thống.',
            'identified' => 'Phòng ban IT đã xác định nguyên nhân gốc và đang tiến hành khắc phục.',
            default      => 'Phòng ban IT đã tiếp nhận và đang kiểm tra, điều tra sự cố.',
        };
    }

    $stmt = $pdo->prepare('SELECT id, title, status FROM incidents WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $incidentId]);
    $incident = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$incident) {
        return ['ok' => false, 'error' => "Không tìm thấy sự cố #{$incidentId}."];
    }

    $ownsTx = !$pdo->inTransaction();
    if ($ownsTx) {
        $pdo->beginTransaction();
    }

    try {
        $prefixedNote = '[Phòng ban IT cập nhật] ' . $note;
        if ($nextStatus === 'resolved') {
            $pdo->prepare("UPDATE incidents SET status = 'resolved', resolved_at = NOW(), updated_at = NOW() WHERE id = :id")
                ->execute([':id' => $incidentId]);
        } else {
            $pdo->prepare("UPDATE incidents SET status = :st, resolved_at = NULL, updated_at = NOW() WHERE id = :id")
                ->execute([':st' => $nextStatus, ':id' => $incidentId]);
        }

        $pdo->prepare(
            "INSERT INTO incident_updates (incident_id, status, message, created_by, created_at)
             VALUES (:iid, :st, :msg, :cby, NOW())"
        )->execute([
            ':iid' => $incidentId,
            ':st'  => $nextStatus,
            ':msg' => $prefixedNote,
            ':cby' => $actorId > 0 ? $actorId : null,
        ]);

        // Đồng bộ lại các dịch vụ bị ảnh hưởng
        $svcStmt = $pdo->prepare('SELECT service_id FROM incident_services WHERE incident_id = :iid');
        $svcStmt->execute([':iid' => $incidentId]);
        $svcIds = array_values(array_unique(array_map('intval', $svcStmt->fetchAll(PDO::FETCH_COLUMN))));

        $restoredServices = 0;
        foreach ($svcIds as $sid) {
            if ($sid > 0) {
                $rec = reconcileServiceStatus(
                    $pdo,
                    $sid,
                    $actorId > 0 ? $actorId : null,
                    "Đồng bộ tự động từ Phòng ban IT giải quyết sự cố #{$incidentId} (" . mapItProgressStatusLabel($nextStatus) . ")"
                );
                if ($rec !== null) {
                    $restoredServices++;
                }
            }
        }

        // Đồng bộ ngược lại các bản tin Kênh IT liên kết với sự cố này
        if (ensureItChannelAnnouncementsTable($pdo)) {
            if ($nextStatus === 'resolved') {
                $pdo->prepare(
                    "UPDATE it_channel_announcements
                     SET status = 'archived', published_to_students = 0,
                         action_taken = 'restored_operational',
                         it_progress_status = 'resolved', it_progress_note = :note,
                         updated_at = NOW()
                     WHERE linked_incident_id = :iid"
                )->execute([':note' => $note, ':iid' => $incidentId]);
            } else {
                $pdo->prepare(
                    "UPDATE it_channel_announcements
                     SET it_progress_status = :pst, it_progress_note = :note,
                         updated_at = NOW()
                     WHERE linked_incident_id = :iid"
                )->execute([':pst' => $nextStatus, ':note' => $note, ':iid' => $incidentId]);
            }
        }

        if ($ownsTx) {
            $pdo->commit();
        }

        try {
            $ip = function_exists('getClientIpAddress') ? getClientIpAddress() : ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
            $pdo->prepare(
                'INSERT INTO activity_logs (user_id, username, action, target_type, target_id, details, ip_address, created_at)
                 VALUES (:uid, :uname, "it_staff_resolve_incident", "incident", :tid, :det, :ip, NOW())'
            )->execute([
                ':uid'   => $actorId > 0 ? $actorId : null,
                ':uname' => substr($actorName, 0, 80),
                ':tid'   => $incidentId,
                ':det'   => "Phòng ban IT cập nhật sự cố #{$incidentId} sang [" . mapItProgressStatusLabel($nextStatus) . "]: {$note}",
                ':ip'    => substr((string) $ip, 0, 45),
            ]);
        } catch (Throwable $ignore) {
        }

        return [
            'ok'                => true,
            'incident_status'   => $nextStatus,
            'restored_services' => $restoredServices,
        ];
    } catch (Throwable $e) {
        if ($ownsTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[IT Dept Resolve Incident Error] ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Không thể cập nhật sự cố. Vui lòng thử lại sau.'];
    }
}

/**
 * Phòng ban IT chỉnh sửa nhanh bản tin đã gửi (tiêu đề, nội dung, ETA, hướng dẫn tạm)
 * và đồng bộ ngay sang sự cố / lịch bảo trì liên kết.
 *
 * @return array{ok:bool, error?:string}
 */
function editItAnnouncementFromDepartment(
    PDO $pdo,
    int $announcementId,
    array $fields,
    int $actorId,
    string $actorName
): array {
    if (!ensureItChannelAnnouncementsTable($pdo)) {
        return ['ok' => false, 'error' => 'Bảng Kênh Tin CNTT chưa sẵn sàng.'];
    }

    $title = trim((string) ($fields['title'] ?? ''));
    $content = trim((string) ($fields['content'] ?? ''));
    if ($announcementId <= 0 || $title === '' || $content === '') {
        return ['ok' => false, 'error' => 'Vui lòng nhập đầy đủ tiêu đề và nội dung cập nhật.'];
    }

    $stmt = $pdo->prepare('SELECT * FROM it_channel_announcements WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $announcementId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return ['ok' => false, 'error' => "Không tìm thấy thông báo #{$announcementId}."];
    }

    $etaAt = parseOptionalEtaDatetime(isset($fields['expected_resolved_at']) ? (string) $fields['expected_resolved_at'] : null);
    $workaround = sanitizeWorkaroundNote(isset($fields['workaround_note']) ? (string) $fields['workaround_note'] : null);
    $hasEtaCols = ensureIncidentEtaWorkaroundColumns($pdo);
    $uid = $actorId > 0 ? $actorId : null;

    $ownsTx = !$pdo->inTransaction();
    if ($ownsTx) {
        $pdo->beginTransaction();
    }

    try {
        $pdo->prepare(
            'UPDATE it_channel_announcements
             SET title = :title, content = :content, updated_at = NOW()
             WHERE id = :id'
        )->execute([
            ':title'   => mb_substr($title, 0, 200, 'UTF-8'),
            ':content' => $content,
            ':id'      => $announcementId,
        ]);

        $incId = (int) ($row['linked_incident_id'] ?? 0);
        if ($incId > 0) {
            if ($hasEtaCols) {
                $pdo->prepare(
                    'UPDATE incidents
                     SET title = :title, expected_resolved_at = :eta_at, workaround_note = :workaround, updated_at = NOW()
                     WHERE id = :id'
                )->execute([
                    ':title'      => mb_substr($title, 0, 200, 'UTF-8'),
                    ':eta_at'     => $etaAt,
                    ':workaround' => $workaround,
                    ':id'         => $incId,
                ]);
            } else {
                $pdo->prepare('UPDATE incidents SET title = :title, updated_at = NOW() WHERE id = :id')
                    ->execute([':title' => mb_substr($title, 0, 200, 'UTF-8'), ':id' => $incId]);
            }
            $pdo->prepare(
                'INSERT INTO incident_updates (incident_id, status, message, created_by, created_at)
                 SELECT id, status, :msg, :cby, NOW() FROM incidents WHERE id = :id'
            )->execute([
                ':msg' => "[Chỉnh sửa từ {$actorName}] {$content}",
                ':cby' => $uid,
                ':id'  => $incId,
            ]);
        }

        $mId = (int) ($row['linked_maintenance_id'] ?? 0);
        if ($mId > 0) {
            $pdo->prepare(
                'UPDATE maintenances SET title = :title, description = :desc, updated_at = NOW() WHERE id = :id'
            )->execute([
                ':title' => mb_substr($title, 0, 200, 'UTF-8'),
                ':desc'  => $content,
                ':id'    => $mId,
            ]);
        }

        $pdo->prepare(
            'INSERT INTO activity_logs (user_id, username, action, target_type, target_id, details, ip_address, created_at)
             VALUES (:uid, :uname, "edit_it_announcement", "it_channel", :tid, :details, :ip, NOW())'
        )->execute([
            ':uid'     => $uid,
            ':uname'   => $actorName !== '' ? $actorName : 'Phòng ban IT',
            ':tid'     => $announcementId,
            ':details' => "Phòng IT chỉnh sửa nhanh bản tin #{$announcementId}: {$title}",
            ':ip'      => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
        ]);

        if ($ownsTx) {
            $pdo->commit();
        }
        return ['ok' => true];
    } catch (Throwable $e) {
        if ($ownsTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[IT Edit Announcement Error] ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Lỗi hệ thống khi chỉnh sửa thông báo.'];
    }
}

/**
 * Phòng ban IT thu hồi / hủy bản tin gửi nhầm (vì đã bỏ bước chờ Admin duyệt).
 * Tự động đóng sự cố/hủy lịch bảo trì liên kết, khôi phục dịch vụ và ghi đầy đủ Audit Log.
 *
 * @return array{ok:bool, error?:string, restored_services?:int}
 */
function retractItAnnouncementFromDepartment(
    PDO $pdo,
    int $announcementId,
    string $reason,
    int $actorId,
    string $actorName
): array {
    if (!ensureItChannelAnnouncementsTable($pdo)) {
        return ['ok' => false, 'error' => 'Bảng Kênh Tin CNTT chưa sẵn sàng.'];
    }
    if ($announcementId <= 0) {
        return ['ok' => false, 'error' => 'Mã thông báo cần thu hồi không hợp lệ.'];
    }

    $stmt = $pdo->prepare('SELECT * FROM it_channel_announcements WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $announcementId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return ['ok' => false, 'error' => "Không tìm thấy thông báo #{$announcementId}."];
    }

    $cleanReason = trim($reason) !== '' ? trim($reason) : 'Gửi nhầm thông tin, thu hồi bởi Phòng ban IT.';
    $uid = $actorId > 0 ? $actorId : null;
    $restored = 0;

    $ownsTx = !$pdo->inTransaction();
    if ($ownsTx) {
        $pdo->beginTransaction();
    }

    try {
        $pdo->prepare(
            'UPDATE it_channel_announcements
             SET status = "archived", published_to_students = 0,
                 action_taken = "retracted",
                 it_progress_status = "retracted",
                 it_progress_note = :note,
                 processed_by = :pby,
                 updated_at = NOW()
             WHERE id = :id'
        )->execute([
            ':note' => mb_substr("[Đã thu hồi] {$cleanReason}", 0, 1000, 'UTF-8'),
            ':pby'  => $uid,
            ':id'   => $announcementId,
        ]);

        $affectedSvcIds = [];
        if (!empty($row['service_id'])) {
            $affectedSvcIds[(int) $row['service_id']] = true;
        }

        $incId = (int) ($row['linked_incident_id'] ?? 0);
        if ($incId > 0) {
            $ls = $pdo->prepare('SELECT service_id FROM incident_services WHERE incident_id = :iid');
            $ls->execute([':iid' => $incId]);
            foreach ($ls->fetchAll(PDO::FETCH_COLUMN) as $sid) {
                $affectedSvcIds[(int) $sid] = true;
            }
            $pdo->prepare(
                'UPDATE incidents SET status = "resolved", resolved_at = COALESCE(resolved_at, NOW()), updated_at = NOW() WHERE id = :id'
            )->execute([':id' => $incId]);
            $pdo->prepare(
                'INSERT INTO incident_updates (incident_id, status, message, created_by, created_at)
                 VALUES (:iid, "resolved", :msg, :cby, NOW())'
            )->execute([
                ':iid' => $incId,
                ':msg' => "[Thu hồi từ {$actorName}] {$cleanReason}",
                ':cby' => $uid,
            ]);
        }

        $mId = (int) ($row['linked_maintenance_id'] ?? 0);
        if ($mId > 0) {
            $ls = $pdo->prepare('SELECT service_id FROM maintenance_services WHERE maintenance_id = :mid');
            $ls->execute([':mid' => $mId]);
            foreach ($ls->fetchAll(PDO::FETCH_COLUMN) as $sid) {
                $affectedSvcIds[(int) $sid] = true;
            }
            $pdo->prepare(
                'UPDATE maintenances SET status = "cancelled", updated_at = NOW() WHERE id = :id AND status IN ("scheduled", "in_progress")'
            )->execute([':id' => $mId]);
        }

        foreach (array_keys($affectedSvcIds) as $sid) {
            if ($sid > 0) {
                reconcileServiceStatus($pdo, $sid, $uid, "Thu hồi thông báo Phòng IT #{$announcementId}: {$cleanReason}");
                $restored++;
            }
        }

        $pdo->prepare(
            'INSERT INTO activity_logs (user_id, username, action, target_type, target_id, details, ip_address, created_at)
             VALUES (:uid, :uname, "retract_it_announcement", "it_channel", :tid, :details, :ip, NOW())'
        )->execute([
            ':uid'     => $uid,
            ':uname'   => $actorName !== '' ? $actorName : 'Phòng ban IT',
            ':tid'     => $announcementId,
            ':details' => "Phòng IT thu hồi bản tin gửi nhầm #{$announcementId} ({$row['title']}): {$cleanReason}",
            ':ip'      => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
        ]);

        if ($ownsTx) {
            $pdo->commit();
        }
        return ['ok' => true, 'restored_services' => $restored];
    } catch (Throwable $e) {
        if ($ownsTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[IT Retract Announcement Error] ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Lỗi hệ thống khi thu hồi thông báo.'];
    }
}
