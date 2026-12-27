<?php
/**
 * API Endpoint: GET /api/public_status.php
 * Trạng thái dịch vụ công khai CHỈ ĐỌC (không yêu cầu đăng nhập, không chứa dữ liệu cá nhân/PII).
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/service_status.php';
require_once __DIR__ . '/../config/incident_meta.php';
require_once __DIR__ . '/../config/incident_dedup.php';
require_once __DIR__ . '/../config/notifier.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    echo json_encode(['error' => 'Phương thức không được hỗ trợ.'], JSON_UNESCAPED_UNICODE);
    exit;
}

const PUB_STATUS_LABELS = [
    'operational'    => ['label' => 'Hoạt động tốt',      'color' => '#16a34a'],
    'degraded'       => ['label' => 'Hiệu năng giảm',     'color' => '#eab308'],
    'partial_outage' => ['label' => 'Gián đoạn một phần', 'color' => '#f97316'],
    'major_outage'   => ['label' => 'Sự cố nghiêm trọng', 'color' => '#ef4444'],
    'maintenance'    => ['label' => 'Đang bảo trì',       'color' => '#f59e0b'],
];

try {
    $pdo = Database::getInstance();
    $pdo->exec('SET NAMES utf8mb4');
    ensureIncidentEtaWorkaroundColumns($pdo);
    syncScheduledMaintenanceStatuses($pdo);

    $groups = $pdo->query('SELECT id, name, description, sort_order FROM service_groups ORDER BY sort_order ASC, id ASC')->fetchAll(PDO::FETCH_ASSOC);
    $services = $pdo->query(
        'SELECT s.id, s.group_id, s.name, s.description, s.icon, s.status, s.sort_order,
                g.name AS group_name
         FROM services s
         LEFT JOIN service_groups g ON g.id = s.group_id
         ORDER BY s.sort_order ASC, s.id ASC'
    )->fetchAll(PDO::FETCH_ASSOC);

    $unifiedUptime = computeServicesUptimeAnalytics($pdo, $services);
    $crowdSignals = getServiceCrowdSignals($pdo, 60, 3);

    foreach ($services as &$svc) {
        $sid = (int) $svc['id'];
        $st = (string) ($svc['status'] ?? 'operational');
        $meta = PUB_STATUS_LABELS[$st] ?? PUB_STATUS_LABELS['operational'];
        $svc['id'] = $sid;
        $svc['group_id'] = (int) ($svc['group_id'] ?? 0);
        $svc['status_label'] = $meta['label'];
        $svc['status_color'] = $meta['color'];
        $svc['uptime_90d'] = (float) ($unifiedUptime['per_service'][$sid]['uptime_pct'] ?? 100.0);
        $sig = $crowdSignals[$sid] ?? [
            'open_report_count'     => 0,
            'recent_affected_count' => 0,
            'is_hotspot'            => false,
            'top_locations'         => [],
        ];
        $svc['crowd_signal'] = $sig;
    }
    unset($svc);

    $metrics = getSystemMetrics($pdo);
    $activeIncidents = array_map(static function (array $inc): array {
        $eta = !empty($inc['expected_resolved_at']) ? (string) $inc['expected_resolved_at'] : null;
        $started = (string) ($inc['started_at'] ?? '');
        return [
            'id'                    => (int) $inc['id'],
            'title'                 => (string) ($inc['title'] ?? ''),
            'severity'              => (string) ($inc['severity'] ?? 'minor'),
            'status'                => (string) ($inc['status'] ?? 'investigating'),
            'started_at'            => $started,
            'started_fmt'           => $started !== '' ? date('H:i d/m/Y', strtotime($started)) : '',
            'expected_resolved_at'  => $eta,
            'expected_resolved_fmt' => $eta ? date('H:i d/m/Y', strtotime($eta)) : null,
            'workaround_note'       => !empty($inc['workaround_note']) ? sanitizePublicNotificationMessage((string) $inc['workaround_note']) : null,
            'affected_services'     => (string) ($inc['affected_services'] ?? 'Hệ thống chung'),
        ];
    }, $metrics['active_incidents'] ?? []);

    $maintenances = array_map(static function (array $m): array {
        return [
            'id'                => (int) $m['id'],
            'title'             => (string) ($m['title'] ?? ''),
            'description'       => (string) ($m['description'] ?? ''),
            'status'            => (string) ($m['status'] ?? 'scheduled'),
            'scheduled_at'      => (string) ($m['scheduled_at'] ?? ''),
            'expected_end'      => (string) ($m['expected_end'] ?? ''),
            'affected_services' => (string) ($m['affected_services'] ?? 'Toàn hệ thống'),
        ];
    }, $metrics['active_maintenances'] ?? []);

    $byGroup = [];
    foreach ($services as $svc) {
        $byGroup[$svc['group_id']][] = $svc;
    }
    $groupsPayload = [];
    foreach ($groups as $g) {
        $groupsPayload[] = [
            'id'          => (int) $g['id'],
            'name'        => (string) $g['name'],
            'description' => (string) ($g['description'] ?? ''),
            'services'    => $byGroup[(int) $g['id']] ?? [],
        ];
    }

    echo json_encode([
        'overall' => [
            'status'  => $metrics['overall_status'],
            'color'   => $metrics['overall_color'],
            'message' => $metrics['overall_message'],
            'label'   => PUB_STATUS_LABELS[$metrics['overall_status']]['label'] ?? 'Hoạt động',
        ],
        'summary' => [
            'total_services'              => $metrics['total_services'],
            'operational_count'           => $metrics['operational_count'],
            'outage_count'                => $metrics['outage_count'],
            'maintenance_count'           => $metrics['maintenance_services_count'],
            'degraded_count'              => $metrics['degraded_count'],
            'avg_uptime_90d'              => $metrics['avg_uptime_90d'],
            'active_incidents_count'      => count($activeIncidents),
            'upcoming_maintenances_count' => count($maintenances),
        ],
        'services'              => $services,
        'service_groups'        => $groupsPayload,
        'active_incidents'      => $activeIncidents,
        'upcoming_maintenances' => $maintenances,
        'generated_at'          => date('c'),
        'server_time'           => date('H:i'),
        'server_datetime'       => date('H:i d/m/Y'),
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
} catch (Throwable $e) {
    error_log('[API/public_status] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Không thể tải trạng thái hệ thống lúc này.'], JSON_UNESCAPED_UNICODE);
}
