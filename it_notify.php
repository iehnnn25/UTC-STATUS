<?php
/**
 * UTH STATUS – Cổng Gửi Thông Báo & Theo Dõi Xử Lý Dành Cho Phòng Ban IT
 * File: it_notify.php
 *
 * Luồng vận hành:
 *  - Tài khoản Phòng ban IT (`role = 'it_staff'`, mẫu: `phongit` / `PhongIT@123`) đăng nhập
 *    tại `admin/login.php` sẽ được chuyển thẳng vào trang này.
 *  - Gửi thông báo Sự cố / Kế hoạch Bảo trì / Khôi phục / Cảnh báo tới Trang Quản trị Admin UTH STATUS.
 *  - Xem danh sách toàn bộ thông báo đã gửi và trạng thái cập nhật mới nhất từ Admin UTH STATUS.
 *  - Tự cập nhật tiến độ hoặc đánh dấu "Đã khắc phục hoàn toàn / Đã hoàn tất bảo trì" để hệ thống
 *    tự động đồng bộ sang Sự cố / Lịch bảo trì / Trạng thái dịch vụ bên Admin & Trang Sinh viên.
 */

declare(strict_types=1);
session_start();
header('Content-Type: text/html; charset=UTF-8');

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/it_channel.php';
require_once __DIR__ . '/config/incident_dedup.php';
require_once __DIR__ . '/config/incident_meta.php';

$pdo = Database::getInstance();
$pdo->exec('SET NAMES utf8mb4');
ensureItChannelAnnouncementsTable($pdo);
ensureItStaffRoleAndDefaultAccount($pdo);
$cfg = getItChannelConfig($pdo);

if (empty($_SESSION['it_notify_csrf'])) {
    $_SESSION['it_notify_csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['it_notify_csrf'];

$sessionUserId   = (int) ($_SESSION['admin_id'] ?? 0);
$sessionUserName = (string) ($_SESSION['admin_username'] ?? '');
$sessionFullName = (string) ($_SESSION['admin_name'] ?? $sessionUserName);
$sessionRole     = (string) ($_SESSION['admin_role'] ?? '');

$isAdminSession   = $sessionUserId > 0 && $sessionRole === 'admin';
$isItStaffSession = $sessionUserId > 0 && $sessionRole === 'it_staff';
$isAuthorizedDept = $isAdminSession || $isItStaffSession;

$services = [];
try {
    $services = $pdo->query('SELECT id, name, status FROM services ORDER BY sort_order ASC, id ASC')->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $services = [];
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$feedback = is_array($flash) ? $flash : null;

$defaultSourceName = ($isItStaffSession && $sessionFullName !== '')
    ? $sessionFullName
    : 'Phòng Hạ tầng & Mạng CNTT UTH';

// Giữ lại dữ liệu người dùng nhập khi xảy ra lỗi xác thực / validate
$formState = [
    'source_name'          => $defaultSourceName,
    'category'             => 'outage',
    'priority'             => 'high',
    'service_id'           => '',
    'scheduled_at'         => date('Y-m-d\TH:i'),
    'expected_end'         => date('Y-m-d\TH:i', strtotime('+2 hours')),
    'expected_resolved_at' => '',
    'workaround_note'      => '',
    'title'                => '',
    'content'              => '',
];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $postAction = trim((string) ($_POST['action'] ?? 'send_announcement'));

    if (!hash_equals($csrf, (string) ($_POST['csrf_token'] ?? ''))) {
        $feedback = ['type' => 'danger', 'message' => 'Phiên làm việc hết hạn. Vui lòng tải lại trang và thử lại.'];
    } elseif ($postAction === 'update_published_incident') {
        if (!$isAuthorizedDept) {
            $feedback = ['type' => 'danger', 'message' => 'Vui lòng đăng nhập tài khoản Phòng ban IT hoặc Admin để xử lý sự cố.'];
        } else {
            $incId     = (int) ($_POST['incident_id'] ?? 0);
            $newStatus = trim((string) ($_POST['incident_status'] ?? 'resolved'));
            $note      = trim((string) ($_POST['incident_note'] ?? ''));

            if ($incId <= 0) {
                $feedback = ['type' => 'danger', 'message' => 'Mã sự cố không hợp lệ.'];
            } else {
                $incRes = updatePublishedIncidentFromItDepartment(
                    $pdo,
                    $incId,
                    $newStatus,
                    $note,
                    $sessionUserId,
                    $sessionFullName !== '' ? $sessionFullName : ($sessionUserName !== '' ? $sessionUserName : 'Phòng ban IT UTH')
                );
                if (!empty($incRes['ok'])) {
                    $restoredMsg = !empty($incRes['restored_services'])
                        ? ' Đã tự động đồng bộ lại trạng thái cho ' . (int) $incRes['restored_services'] . ' dịch vụ.'
                        : '';
                    $feedback = [
                        'type'    => 'success',
                        'message' => "Đã cập nhật sự cố #{$incId} sang \"" . mapItProgressStatusLabel($newStatus) . "\" và đồng bộ ngay sang trang Quản trị & Sinh viên!{$restoredMsg}",
                    ];
                } else {
                    $feedback = ['type' => 'danger', 'message' => $incRes['error'] ?? 'Không thể cập nhật sự cố.'];
                }
            }
        }
    } elseif ($postAction === 'edit_it_announcement') {
        if (!$isAuthorizedDept) {
            $feedback = ['type' => 'danger', 'message' => 'Vui lòng đăng nhập tài khoản Phòng ban IT hoặc Admin để chỉnh sửa thông báo.'];
        } else {
            $aid = (int) ($_POST['announcement_id'] ?? 0);
            $editRes = editItAnnouncementFromDepartment(
                $pdo,
                $aid,
                [
                    'title'                => (string) ($_POST['title'] ?? ''),
                    'content'              => (string) ($_POST['content'] ?? ''),
                    'expected_resolved_at' => (string) ($_POST['expected_resolved_at'] ?? ''),
                    'workaround_note'      => (string) ($_POST['workaround_note'] ?? ''),
                ],
                $sessionUserId,
                $sessionFullName !== '' ? $sessionFullName : ($sessionUserName !== '' ? $sessionUserName : 'Phòng ban IT UTH')
            );
            $feedback = !empty($editRes['ok'])
                ? ['type' => 'success', 'message' => "Đã cập nhật nhanh bản tin [#{$aid}] và đồng bộ tức thì sang Sự cố / Bảo trì & Cổng Sinh viên!"]
                : ['type' => 'danger', 'message' => $editRes['error'] ?? 'Không thể chỉnh sửa thông báo.'];
        }
    } elseif ($postAction === 'retract_it_announcement') {
        if (!$isAuthorizedDept) {
            $feedback = ['type' => 'danger', 'message' => 'Vui lòng đăng nhập tài khoản Phòng ban IT hoặc Admin để thu hồi thông báo.'];
        } else {
            $aid = (int) ($_POST['announcement_id'] ?? 0);
            $reason = trim((string) ($_POST['retract_reason'] ?? ''));
            $retRes = retractItAnnouncementFromDepartment(
                $pdo,
                $aid,
                $reason,
                $sessionUserId,
                $sessionFullName !== '' ? $sessionFullName : ($sessionUserName !== '' ? $sessionUserName : 'Phòng ban IT UTH')
            );
            if (!empty($retRes['ok'])) {
                $rc = (int) ($retRes['restored_services'] ?? 0);
                $feedback = [
                    'type'    => 'warning',
                    'message' => "Đã thu hồi bản tin gửi nhầm [#{$aid}] khỏi trang Sinh viên" . ($rc > 0 ? " và đồng bộ lại {$rc} dịch vụ liên quan." : '.') . ' (Đã ghi Audit Log.)',
                ];
            } else {
                $feedback = ['type' => 'danger', 'message' => $retRes['error'] ?? 'Không thể thu hồi thông báo.'];
            }
        }
    } elseif ($postAction === 'update_it_progress') {
        if (!$isAuthorizedDept) {
            $feedback = ['type' => 'danger', 'message' => 'Vui lòng đăng nhập tài khoản Phòng ban IT hoặc Admin để cập nhật trạng thái thông báo.'];
        } else {
            $aid       = (int) ($_POST['announcement_id'] ?? 0);
            $newStatus = trim((string) ($_POST['progress_status'] ?? ''));
            $note      = trim((string) ($_POST['progress_note'] ?? ''));

            if ($aid <= 0) {
                $feedback = ['type' => 'danger', 'message' => 'Mã thông báo cần cập nhật không hợp lệ.'];
            } else {
                $updRes = updateItAnnouncementProgressFromDepartment(
                    $pdo,
                    $aid,
                    $newStatus,
                    $note,
                    $sessionUserId,
                    $sessionFullName !== '' ? $sessionFullName : ($sessionUserName !== '' ? $sessionUserName : 'Phòng ban IT UTH')
                );
                if (!empty($updRes['ok'])) {
                    $syncMsg = !empty($updRes['synced_target'])
                        ? ' Hệ thống đã tự động đồng bộ: ' . $updRes['synced_target'] . '.'
                        : '';
                    $restoredMsg = !empty($updRes['restored_services'])
                        ? ' Đã cập nhật lại trạng thái cho ' . (int) $updRes['restored_services'] . ' dịch vụ.'
                        : '';
                    $feedback = [
                        'type'    => 'success',
                        'message' => "Đã cập nhật trạng thái thông báo [#{$aid}] sang \"" . mapItProgressStatusLabel($newStatus) . "\" thành công!{$syncMsg}{$restoredMsg}",
                    ];
                } else {
                    $feedback = ['type' => 'danger', 'message' => $updRes['error'] ?? 'Không thể cập nhật trạng thái.'];
                }
            }
        }
    } else {
        $formState = [
            'source_name'          => trim((string) ($_POST['source_name'] ?? $defaultSourceName)),
            'category'             => trim((string) ($_POST['category'] ?? 'outage')),
            'priority'             => trim((string) ($_POST['priority'] ?? 'high')),
            'service_id'           => trim((string) ($_POST['service_id'] ?? '')),
            'scheduled_at'         => trim((string) ($_POST['scheduled_at'] ?? date('Y-m-d\TH:i'))),
            'expected_end'         => trim((string) ($_POST['expected_end'] ?? date('Y-m-d\TH:i', strtotime('+2 hours')))),
            'expected_resolved_at' => trim((string) ($_POST['expected_resolved_at'] ?? '')),
            'workaround_note'      => trim((string) ($_POST['workaround_note'] ?? '')),
            'title'                => trim((string) ($_POST['title'] ?? '')),
            'content'              => trim((string) ($_POST['content'] ?? '')),
        ];

        if (empty($cfg['enabled'])) {
            $feedback = ['type' => 'warning', 'message' => 'Kênh tiếp nhận tin từ Phòng ban IT đang tạm tắt trong cấu hình Admin.'];
        } else {
            $providedKey = trim((string) ($_POST['channel_key'] ?? ''));
            if (!$isAuthorizedDept && ($providedKey === '' || !hash_equals((string) $cfg['webhook_key'], $providedKey))) {
                $feedback = ['type' => 'danger', 'message' => 'Mã xác thực Kênh IT (X-IT-Channel-Key) không chính xác.'];
            } else {
                $res = submitAndAutoPublishItAnnouncement($pdo, [
                    'source_channel'       => 'it_department_portal',
                    'source_name'          => $formState['source_name'],
                    'category'             => $formState['category'],
                    'priority'             => $formState['priority'],
                    'service_id'           => $formState['service_id'] !== '' ? (int) $formState['service_id'] : null,
                    'title'                => $formState['title'],
                    'content'              => $formState['content'],
                    'scheduled_at'         => $formState['scheduled_at'] ?: null,
                    'expected_end'         => $formState['expected_end'] ?: null,
                    'expected_resolved_at' => $formState['expected_resolved_at'] ?: null,
                    'workaround_note'      => $formState['workaround_note'] ?: null,
                ], $isAuthorizedDept ? $sessionUserId : null, $formState['source_name']);

                if ($res['ok']) {
                    $autoAction = (string) ($res['auto_action'] ?? 'published_notice');
                    if ($autoAction === 'incident_created') {
                        $msg = "Đã công bố NGAY Sự cố #{$res['incident_id']} (bản tin #{$res['id']}) lên UTH STATUS và Cổng Sinh viên — không cần chờ Admin duyệt!";
                    } elseif ($autoAction === 'maintenance_created') {
                        $mStLabel = ($res['maintenance_status'] ?? 'scheduled') === 'in_progress' ? 'Đang bảo trì' : 'Đã lên lịch';
                        $msg = "Đã đăng NGAY Lịch bảo trì #{$res['maintenance_id']} ({$mStLabel}, bản tin #{$res['id']}) lên UTH STATUS — không cần chờ Admin duyệt và không khóa trang web!";
                    } elseif ($autoAction === 'restored_operational') {
                        $msg = "Đã khôi phục NGAY (bản tin #{$res['id']}): đóng {$res['resolved_incidents']} sự cố, hoàn tất {$res['completed_maintenances']} lịch bảo trì và khôi phục {$res['restored_services']} dịch vụ về Hoạt động tốt!";
                    } else {
                        $msg = "Đã phát hành NGAY thông báo [#{$res['id']}] tới Cổng Sinh viên — không cần chờ Admin duyệt!";
                    }
                    $feedback = [
                        'type'    => 'success',
                        'message' => $msg,
                    ];
                    $formState['title'] = '';
                    $formState['content'] = '';
                    $formState['expected_resolved_at'] = '';
                    $formState['workaround_note'] = '';
                } else {
                    $feedback = ['type' => 'danger', 'message' => $res['error'] ?? 'Không thể gửi thông báo.'];
                }
            }
        }
    }
}

$sentList = [];
$publishedIncidents = [];
$approvedIncOpenCount = 0;
$approvedIncResolvedCount = 0;
$statsTotal = 0;
$statsPending = 0;
$statsActive = 0;
$statsDone = 0;

$crowdHotspots = [];
$serviceNameById = [];
foreach ($services as $svRow) {
    $serviceNameById[(int) $svRow['id']] = (string) $svRow['name'];
}

if ($isAuthorizedDept) {
    $rawSignals = getServiceCrowdSignals($pdo, 120, 3);
    foreach ($rawSignals as $sidKey => $sigData) {
        if ((int) ($sigData['recent_affected_count'] ?? 0) > 0) {
            $crowdHotspots[] = [
                'service_id'            => (int) $sidKey,
                'service_name'          => $serviceNameById[(int) $sidKey] ?? ('Dịch vụ #' . $sidKey),
                'open_report_count'     => (int) $sigData['open_report_count'],
                'recent_affected_count' => (int) $sigData['recent_affected_count'],
                'is_hotspot'            => !empty($sigData['is_hotspot']),
                'top_locations'         => $sigData['top_locations'] ?? [],
            ];
        }
    }
    usort($crowdHotspots, static fn($a, $b) => $b['recent_affected_count'] <=> $a['recent_affected_count']);

    $publishedIncidents = fetchPublishedIncidentsForItDepartment($pdo, 60);
    foreach ($publishedIncidents as $pi) {
        if (($pi['status'] ?? '') === 'resolved') {
            $approvedIncResolvedCount++;
        } else {
            $approvedIncOpenCount++;
        }
    }
    $sentList = fetchItDepartmentAnnouncements($pdo, $isAdminSession ? null : $sessionUserId, 80);
    $statsTotal = count($sentList);
    foreach ($sentList as $row) {
        $act = (string) ($row['action_taken'] ?? '');
        $st  = (string) ($row['status'] ?? 'new');
        $incSt = (string) ($row['linked_incident_status'] ?? '');
        $mSt   = (string) ($row['linked_maintenance_status'] ?? '');
        $isCompleted = ($act === 'restored_operational')
            || ($st === 'archived')
            || ($incSt === 'resolved' && $mSt === '')
            || ($mSt === 'completed' && $incSt === '');
        if ($isCompleted) {
            $statsDone++;
        } elseif ($st === 'new' && empty($row['linked_incident_id']) && empty($row['linked_maintenance_id'])) {
            $statsPending++;
        } else {
            $statsActive++;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Cổng Báo Tin Phòng Ban IT – UTH STATUS</title>
  <link rel="icon" type="image/x-icon" href="favicon.ico" />
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" />
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" />
  <style>
    :root {
      --uth-teal: #0F6E66;
      --uth-teal-dark: #0b5750;
      --uth-teal-soft: #eef7f6;
      --uth-bg: #f4f7f7;
      --uth-border: #e2e8e9;
      --uth-text: #0f172a;
      --uth-muted: #64748b;
    }
    body {
      min-height: 100vh;
      background: var(--uth-bg);
      color: var(--uth-text);
      font-family: system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif;
    }
    .it-topbar {
      position: sticky;
      top: 0;
      z-index: 1020;
      background: rgba(255, 255, 255, 0.94);
      backdrop-filter: blur(8px);
      border-bottom: 1px solid var(--uth-border);
    }
    .it-topbar-inner {
      max-width: 1360px;
      margin: 0 auto;
      padding: 10px 20px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 12px;
      flex-wrap: wrap;
    }
    .it-shell { max-width: 1360px; margin: 0 auto; padding: 18px 20px 48px; }
    .it-card {
      background: #ffffff;
      border-radius: 14px;
      border: 1px solid var(--uth-border);
      box-shadow: 0 2px 10px rgba(15, 23, 42, 0.03);
      padding: 18px 20px;
    }
    .it-card-head {
      display: flex;
      align-items: flex-start;
      justify-content: space-between;
      gap: 12px;
      flex-wrap: wrap;
      padding-bottom: 12px;
      margin-bottom: 14px;
      border-bottom: 1px solid #eef2f3;
    }
    .it-kpi-grid {
      display: grid;
      grid-template-columns: repeat(4, minmax(0, 1fr));
      gap: 12px;
    }
    @media (max-width: 767.98px) {
      .it-kpi-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
      .it-topbar-inner, .it-shell { padding-left: 14px; padding-right: 14px; }
    }
    .it-stat {
      background: #fff;
      border-radius: 12px;
      border: 1px solid var(--uth-border);
      padding: 12px 16px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 10px;
      text-decoration: none;
      color: inherit;
      transition: border-color 0.15s ease;
    }
    a.it-stat:hover { border-color: rgba(15, 110, 102, 0.4); }
    .it-stat-label { font-size: 0.78rem; font-weight: 600; color: var(--uth-muted); margin-bottom: 2px; }
    .it-stat-val { font-size: 1.45rem; font-weight: 700; line-height: 1.1; font-variant-numeric: tabular-nums; color: var(--uth-text); }
    .it-stat.has-alert { border-left: 3px solid #dc2626; }
    .it-stat.has-alert .it-stat-val { color: #b91c1c; }
    .it-stat.is-teal { border-left: 3px solid var(--uth-teal); }
    .it-stat.is-teal .it-stat-val { color: var(--uth-teal); }
    .it-hotspot-bar {
      background: #ffffff;
      border: 1px solid var(--uth-border);
      border-left: 3px solid #d97706;
      border-radius: 12px;
      padding: 12px 16px;
    }
    .it-hotspot-chip {
      background: #f8fafb;
      border: 1px solid #e2e8e9;
      border-radius: 10px;
      padding: 7px 10px;
      font-size: 0.8rem;
    }
    .it-hotspot-chip.is-hot { border-color: #f59e0b; background: #fffbeb; }
    .it-form-label {
      font-size: 0.78rem;
      font-weight: 600;
      color: #334155;
      margin-bottom: 4px;
    }
    .it-card .form-control,
    .it-card .form-select {
      font-size: 0.875rem;
      border-color: #d6dfe0;
      border-radius: 9px;
      padding: 0.48rem 0.72rem;
    }
    .it-card .form-control:focus,
    .it-card .form-select:focus {
      border-color: var(--uth-teal);
      box-shadow: 0 0 0 3px rgba(15, 110, 102, 0.12);
    }
    .it-optional-box {
      background: #f8fafb;
      border: 1px solid #e6ecec;
      border-radius: 10px;
      padding: 10px 12px;
    }
    .approved-inc-scroll {
      max-height: 455px;
      overflow-y: auto;
      padding-right: 6px;
      padding-bottom: 4px;
      scrollbar-width: thin;
      scrollbar-color: #cbd5e1 transparent;
    }
    .approved-inc-scroll::-webkit-scrollbar { width: 6px; }
    .approved-inc-scroll::-webkit-scrollbar-track { background: transparent; }
    .approved-inc-scroll::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 999px; }
    .approved-inc-scroll::-webkit-scrollbar-thumb:hover { background: #94a3b8; }
    .approved-inc-item {
      border: 1px solid #e6ecec;
      border-radius: 10px;
      padding: 11px 13px;
      background: #fbfdfd;
      transition: border-color 0.15s ease, background 0.15s ease;
    }
    .approved-inc-item:hover { border-color: rgba(15, 110, 102, 0.35); background: #ffffff; }
    .approved-inc-item.is-open { border-left: 3px solid #dc2626; }
    .approved-inc-item.is-resolved { border-left: 3px solid #16a34a; }
    .btn-uth { background: var(--uth-teal); color: #fff; border: 0; font-weight: 600; border-radius: 9px; }
    .btn-uth:hover { background: var(--uth-teal-dark); color: #fff; }
    .btn-outline-uth { color: var(--uth-teal); border: 1px solid rgba(15, 110, 102, 0.35); background: #fff; font-weight: 600; }
    .btn-outline-uth:hover { background: var(--uth-teal-soft); color: var(--uth-teal-dark); }
    .it-table thead th {
      font-size: 0.72rem;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: 0.04em;
      color: #475569;
      background: #f4f7f7;
      border-bottom: 1px solid var(--uth-border);
      padding: 10px 12px;
      white-space: nowrap;
    }
    .it-table tbody td {
      font-size: 0.855rem;
      vertical-align: top;
      padding: 12px;
      border-bottom-color: #eef2f3;
    }
    .it-table tbody tr:last-child td { border-bottom: 0; }
    .it-table tbody tr:hover td { background: #f9fcfc; }
    .filter-pill, .inc-filter-pill {
      font-size: 0.76rem;
      font-weight: 600;
      padding: 0.28rem 0.72rem;
      border-color: #d6dfe0;
      color: #475569;
    }
    .filter-pill.active, .inc-filter-pill.active {
      background: var(--uth-teal) !important;
      color: #fff !important;
      border-color: var(--uth-teal) !important;
    }
    .it-search-input {
      max-width: 240px;
      font-size: 0.8rem !important;
      padding: 0.28rem 0.65rem 0.28rem 1.85rem !important;
      border-radius: 999px !important;
    }
    .it-search-wrap { position: relative; }
    .it-search-wrap i {
      position: absolute;
      left: 10px;
      top: 50%;
      transform: translateY(-50%);
      font-size: 0.72rem;
      color: #94a3b8;
      pointer-events: none;
    }
    .it-note-box {
      background: var(--uth-teal-soft);
      border: 1px solid rgba(15, 110, 102, 0.16);
      border-radius: 8px;
      padding: 7px 10px;
      font-size: 0.79rem;
      color: #134e4a;
    }
    .it-row-actions {
      display: inline-flex;
      flex-direction: column;
      align-items: stretch;
      gap: 5px;
      min-width: 146px;
    }
  </style>
</head>
<body>
  <!-- Sticky Topbar -->
  <header class="it-topbar">
    <div class="it-topbar-inner">
      <div class="d-flex align-items-center gap-3">
        <a href="it_notify.php" class="text-decoration-none d-inline-flex align-items-center gap-2">
          <img src="assets/img/uth-status-logo.svg?v=2" alt="UTH STATUS" style="height:26px;width:auto;max-width:190px;display:block;object-fit:contain;" />
        </a>
        <span class="vr d-none d-sm-inline-block" style="height:20px;opacity:0.2;"></span>
        <span class="small fw-semibold d-none d-sm-inline" style="color:var(--uth-teal);">Cổng Báo Tin Phòng Ban IT</span>
      </div>

      <div class="d-flex align-items-center flex-wrap gap-2">
        <?php if ($isItStaffSession): ?>
          <span class="small text-muted d-none d-md-inline me-1">
            <?= htmlspecialchars($sessionFullName) ?>
          </span>
          <a href="#sentHistorySection" class="btn btn-sm btn-outline-uth rounded-pill px-3" style="font-size:0.78rem;">
            Lịch sử đã gửi (<?= $statsTotal ?>)
          </a>
          <a href="admin/logout.php" class="btn btn-sm btn-outline-danger rounded-pill px-3 fw-semibold" style="font-size:0.78rem;">
            Đăng xuất
          </a>
        <?php elseif ($isAdminSession): ?>
          <a href="admin/index.php#tab-it-channel" class="btn btn-sm btn-outline-secondary rounded-pill px-3 fw-semibold" style="font-size:0.78rem;">
            Về trang Admin
          </a>
        <?php else: ?>
          <a href="admin/login.php" class="btn btn-sm btn-uth rounded-pill px-3" style="font-size:0.78rem;">
            Đăng nhập Phòng IT
          </a>
        <?php endif; ?>
      </div>
    </div>
  </header>

  <div class="it-shell">
    <?php if ($feedback): ?>
      <div class="alert alert-<?= htmlspecialchars((string) $feedback['type']) ?> alert-dismissible fade show small fw-semibold mb-3" role="alert">
        <?= htmlspecialchars((string) $feedback['message']) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Đóng"></button>
      </div>
    <?php endif; ?>

    <?php if ($isAuthorizedDept): ?>
      <!-- Thanh KPI tổng quan gọn ngay đầu trang -->
      <div class="it-kpi-grid mb-3">
        <a href="#sentHistorySection" class="it-stat is-teal">
          <div>
            <div class="it-stat-label">Tổng tin IT đã gửi</div>
            <div class="it-stat-val"><?= $statsTotal ?></div>
          </div>
        </a>
        <a href="#approvedIncidentsSection" class="it-stat <?= $approvedIncOpenCount > 0 ? 'has-alert' : '' ?>">
          <div>
            <div class="it-stat-label">Sự cố đang mở</div>
            <div class="it-stat-val"><?= $approvedIncOpenCount ?></div>
          </div>
        </a>
        <a href="#sentHistorySection" class="it-stat">
          <div>
            <div class="it-stat-label">Tin IT đang mở</div>
            <div class="it-stat-val"><?= $statsActive ?></div>
          </div>
        </a>
        <a href="#sentHistorySection" class="it-stat">
          <div>
            <div class="it-stat-label">Tin IT đã hoàn tất</div>
            <div class="it-stat-val"><?= $statsDone ?></div>
          </div>
        </a>
      </div>
    <?php endif; ?>

    <?php if ($isAuthorizedDept && !empty($crowdHotspots)): ?>
      <div class="it-hotspot-bar mb-3" id="itCrowdHotspotsPanel">
        <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
          <div class="fw-bold small" style="color:#92400e;">
            <i class="fa-solid fa-fire-flame-curved me-1 text-danger"></i>Điểm nóng sinh viên phản ánh (2 giờ gần nhất)
          </div>
          <span class="small text-muted" style="font-size:0.75rem;">Ưu tiên kiểm tra các khu vực có nhiều phản ánh</span>
        </div>
        <div class="d-flex flex-wrap gap-2">
          <?php foreach ($crowdHotspots as $hs): ?>
            <div class="it-hotspot-chip <?= $hs['is_hotspot'] ? 'is-hot' : '' ?>">
              <div class="d-flex align-items-center gap-2 <?= !empty($hs['top_locations']) ? 'mb-1' : '' ?>">
                <strong class="text-dark"><?= htmlspecialchars($hs['service_name']) ?></strong>
                <span class="badge <?= $hs['is_hotspot'] ? 'bg-danger-subtle text-danger border border-danger-subtle' : 'bg-warning-subtle text-warning-emphasis border border-warning-subtle' ?>" style="font-size:0.7rem;">
                  <?= (int) $hs['recent_affected_count'] ?> phản ánh
                </span>
              </div>
              <?php if (!empty($hs['top_locations'])): ?>
                <div class="d-flex flex-wrap gap-1">
                  <?php foreach ($hs['top_locations'] as $loc): ?>
                    <span class="badge bg-white text-dark border fw-normal" style="font-size:0.7rem;">
                      <i class="fa-solid fa-location-dot me-1 text-danger"></i><?= htmlspecialchars((string) $loc['location']) ?> (<?= (int) $loc['count'] ?>)
                    </span>
                  <?php endforeach; ?>
                </div>
              <?php else: ?>
                <div class="text-muted" style="font-size:0.7rem;"><?= (int) $hs['open_report_count'] ?> báo cáo mở trên hàng đợi FIFO</div>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    <?php endif; ?>

    <!-- Hàng chính: 2 cột song song (Gửi Thông Báo | Sự Cố Đang Công Bố) -->
    <div class="row g-3 align-items-stretch mb-3">
      <div class="col-lg-7">
        <!-- Khối 1: Form Gửi Thông Báo -->
        <div class="it-card h-100">
          <div class="it-card-head">
            <div>
              <h1 class="h6 fw-bold mb-1" style="color:var(--uth-teal)">Gửi &amp; Công Bố Thông Báo Vận Hành</h1>
              <p class="small text-muted mb-0" style="font-size:0.8rem;">
                Tự động công bố ngay lên UTH STATUS (Sự cố / Bảo trì / Trang Sinh viên).
              </p>
            </div>
            <?php if ($isAuthorizedDept): ?>
              <span class="badge bg-success-subtle text-success border border-success-subtle fw-semibold" style="font-size:0.72rem;padding:5px 9px;">
                Phiên <?= $isAdminSession ? 'Admin' : 'Phòng IT' ?>
              </span>
            <?php endif; ?>
          </div>

          <form method="POST" action="it_notify.php">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>" />
            <input type="hidden" name="action" value="send_announcement" />

            <?php if ($isAuthorizedDept): ?>
              <input type="hidden" id="itChannelKey" name="channel_key" value="" />
              <div class="mb-3">
                <label for="itSourceName" class="form-label it-form-label">Đơn vị / Phòng ban IT gửi <span class="text-danger">*</span></label>
                <input type="text" id="itSourceName" name="source_name" class="form-control" value="<?= htmlspecialchars($formState['source_name']) ?>" required />
              </div>
            <?php else: ?>
              <div class="row g-2 mb-3">
                <div class="col-md-6">
                  <label for="itSourceName" class="form-label it-form-label">Đơn vị / Phòng ban IT gửi <span class="text-danger">*</span></label>
                  <input type="text" id="itSourceName" name="source_name" class="form-control" value="<?= htmlspecialchars($formState['source_name']) ?>" required />
                </div>
                <div class="col-md-6">
                  <label for="itChannelKey" class="form-label it-form-label">Mã xác thực Kênh IT (Key) <span class="text-danger">*</span></label>
                  <div class="input-group">
                    <input type="password" id="itChannelKey" name="channel_key" class="form-control font-monospace" value="" placeholder="Nhập X-IT-Channel-Key" autocomplete="off" required />
                    <button type="button" class="btn btn-outline-secondary" onclick="toggleItKeyVis()" aria-label="Ẩn/hiện Key">
                      <i id="itChannelKeyIcon" class="fa-regular fa-eye"></i>
                    </button>
                  </div>
                </div>
              </div>
            <?php endif; ?>

            <div class="row g-2 mb-3">
              <div class="col-md-4">
                <label for="itCategory" class="form-label it-form-label">Loại thông báo <span class="text-danger">*</span></label>
                <select id="itCategory" name="category" class="form-select" onchange="syncItCategoryFields()">
                  <option value="outage" <?= $formState['category'] === 'outage' ? 'selected' : '' ?>>Báo Sự cố dịch vụ</option>
                  <option value="maintenance" <?= $formState['category'] === 'maintenance' ? 'selected' : '' ?>>Báo Kế hoạch Bảo trì</option>
                  <option value="recovery" <?= $formState['category'] === 'recovery' ? 'selected' : '' ?>>Báo Đã Hoàn thành / Khôi phục</option>
                  <option value="warning" <?= $formState['category'] === 'warning' ? 'selected' : '' ?>>Cảnh báo sớm</option>
                </select>
              </div>
              <div class="col-md-5">
                <label for="itServiceId" class="form-label it-form-label">Dịch vụ liên quan</label>
                <select id="itServiceId" name="service_id" class="form-select">
                  <option value="">-- Toàn hệ thống --</option>
                  <?php foreach ($services as $s): ?>
                    <option value="<?= (int) $s['id'] ?>" <?= $formState['service_id'] === (string) $s['id'] ? 'selected' : '' ?>><?= htmlspecialchars((string) $s['name']) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="col-md-3">
                <label for="itPriority" class="form-label it-form-label">Ưu tiên</label>
                <select id="itPriority" name="priority" class="form-select">
                  <option value="normal" <?= $formState['priority'] === 'normal' ? 'selected' : '' ?>>Bình thường</option>
                  <option value="high" <?= $formState['priority'] === 'high' ? 'selected' : '' ?>>Cao</option>
                  <option value="urgent" <?= $formState['priority'] === 'urgent' ? 'selected' : '' ?>>Khẩn cấp</option>
                  <option value="low" <?= $formState['priority'] === 'low' ? 'selected' : '' ?>>Thấp</option>
                </select>
              </div>
            </div>

            <div class="it-optional-box mb-3 d-none" id="itMaintWindowRow">
              <div class="row g-2">
                <div class="col-md-6">
                  <label for="itSchedAt" class="form-label it-form-label">Bắt đầu dự kiến</label>
                  <input type="datetime-local" id="itSchedAt" name="scheduled_at" class="form-control" value="<?= htmlspecialchars($formState['scheduled_at']) ?>" />
                </div>
                <div class="col-md-6">
                  <label for="itExpEnd" class="form-label it-form-label">Dự kiến hoàn thành</label>
                  <input type="datetime-local" id="itExpEnd" name="expected_end" class="form-control" value="<?= htmlspecialchars($formState['expected_end']) ?>" />
                </div>
              </div>
            </div>

            <div class="mb-3">
              <label for="itTitle" class="form-label it-form-label">Tiêu đề thông báo <span class="text-danger">*</span></label>
              <input type="text" id="itTitle" name="title" class="form-control" value="<?= htmlspecialchars($formState['title']) ?>" placeholder="VD: Sự cố gián đoạn kết nối LMS / Thư viện số" required />
            </div>

            <div class="it-optional-box mb-3" id="itOutageMetaRow">
              <div class="row g-2">
                <div class="col-md-5">
                  <label for="itEtaAt" class="form-label it-form-label">Dự kiến xong (ETA, tùy chọn)</label>
                  <input type="datetime-local" id="itEtaAt" name="expected_resolved_at" class="form-control" value="<?= htmlspecialchars($formState['expected_resolved_at']) ?>" />
                </div>
                <div class="col-md-7">
                  <label for="itWorkaround" class="form-label it-form-label">Hướng dẫn tạm cho SV (tùy chọn)</label>
                  <input type="text" id="itWorkaround" name="workaround_note" maxlength="500" class="form-control" value="<?= htmlspecialchars($formState['workaround_note']) ?>" placeholder="VD: Dùng ẩn danh / 4G tạm..." />
                </div>
              </div>
            </div>

            <div class="mb-3">
              <label for="itContent" class="form-label it-form-label">Nội dung chi tiết / Kết quả khắc phục <span class="text-danger">*</span></label>
              <textarea id="itContent" name="content" class="form-control" rows="3" placeholder="Mô tả ngắn gọn tình trạng sự cố, phạm vi bảo trì hoặc xác nhận đã hoàn thành..." required><?= htmlspecialchars($formState['content']) ?></textarea>
            </div>

            <button type="submit" class="btn btn-uth w-100 py-2">
              Gửi &amp; Công Bố Ngay Lên UTH STATUS
            </button>
          </form>
        </div>
      </div>

      <!-- Cột phải: Danh sách sự cố đang công bố để Phòng IT kiểm tra & giải quyết -->
      <div class="col-lg-5" id="approvedIncidentsSection">
        <div class="it-card h-100 d-flex flex-column">
          <div class="it-card-head">
            <div>
              <h2 class="h6 fw-bold mb-1" style="color:var(--uth-teal)">Sự Cố Đang Công Bố</h2>
              <p class="small text-muted mb-0" style="font-size:0.8rem;">
                Cập nhật tiến độ hoặc đánh dấu đã khắc phục trực tiếp tại đây.
              </p>
            </div>
            <?php if ($isAuthorizedDept): ?>
              <span class="badge <?= $approvedIncOpenCount > 0 ? 'bg-danger-subtle text-danger border border-danger-subtle' : 'bg-success-subtle text-success border border-success-subtle' ?>" style="font-size:0.72rem;padding:5px 9px;">
                <?= $approvedIncOpenCount > 0 ? "{$approvedIncOpenCount} đang mở" : 'Ổn định' ?>
              </span>
            <?php endif; ?>
          </div>

          <?php if (!$isAuthorizedDept): ?>
            <div class="text-center py-5 px-3 rounded-3 bg-light border my-auto">
              <div class="fw-bold mb-1">Cần đăng nhập tài khoản Phòng ban IT</div>
              <p class="small text-muted mb-3">Đăng nhập để xem sự cố đang công bố và cập nhật tiến độ khắc phục.</p>
              <a href="admin/login.php" class="btn btn-sm btn-uth rounded-pill px-4">Đăng nhập Phòng IT</a>
            </div>
          <?php else:
            $defaultIncTab = $approvedIncOpenCount > 0 ? 'open' : 'all';
          ?>
            <div class="d-flex flex-wrap align-items-center gap-1 mb-2">
              <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill inc-filter-pill <?= $defaultIncTab === 'open' ? 'active' : '' ?>" onclick="filterApprovedIncidents('open', this)">
                Đang mở (<?= $approvedIncOpenCount ?>)
              </button>
              <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill inc-filter-pill" onclick="filterApprovedIncidents('resolved', this)">
                Đã xong (<?= $approvedIncResolvedCount ?>)
              </button>
              <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill inc-filter-pill <?= $defaultIncTab === 'all' ? 'active' : '' ?>" onclick="filterApprovedIncidents('all', this)">
                Tất cả (<?= count($publishedIncidents) ?>)
              </button>
              <button type="button" class="btn btn-sm btn-outline-uth rounded-pill ms-auto px-2 py-1" onclick="window.location.reload()" title="Làm mới danh sách sự cố" aria-label="Làm mới">
                <i class="fa-solid fa-rotate" style="font-size:0.75rem;"></i>
              </button>
            </div>

            <div class="approved-inc-scroll d-flex flex-column gap-2 flex-grow-1" id="approvedIncList">
              <?php if (empty($publishedIncidents)): ?>
                <div class="text-center py-5 text-muted small border rounded-3 bg-light my-auto">
                  Hiện chưa có sự cố nào đang công bố trên hệ thống.
                </div>
              <?php else: foreach ($publishedIncidents as $inc):
                $iSt = (string) ($inc['status'] ?? 'investigating');
                $iSev = (string) ($inc['severity'] ?? 'minor');
                $iIsResolved = ($iSt === 'resolved');
                $iSevBadge = match ($iSev) {
                  'critical' => 'bg-danger',
                  'major'    => 'bg-warning text-dark',
                  default    => 'bg-secondary-subtle text-secondary-emphasis border',
                };
                $iStBadge = $iIsResolved ? 'bg-success-subtle text-success border border-success-subtle' : 'bg-danger-subtle text-danger border border-danger-subtle';
                $iGroup = $iIsResolved ? 'resolved' : 'open';
                $iHideStyle = ($defaultIncTab !== 'all' && $iGroup !== $defaultIncTab) ? 'display:none;' : '';
                $iModalPayload = htmlspecialchars(json_encode([
                    'id'       => (int) $inc['id'],
                    'title'    => (string) ($inc['title'] ?? ''),
                    'services' => (string) ($inc['affected_services'] ?? 'Hệ thống chung'),
                    'severity' => mapIncidentSeverityLabelVi($iSev),
                    'status'   => $iSt,
                ], JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8');
              ?>
                <div class="approved-inc-item <?= $iIsResolved ? 'is-resolved' : 'is-open' ?>" data-inc-group="<?= $iGroup ?>" style="<?= $iHideStyle ?>">
                  <div class="d-flex align-items-start justify-content-between gap-2 mb-1">
                    <div class="fw-semibold text-dark" style="font-size:0.86rem;">
                      <span class="text-muted me-1">#<?= (int) $inc['id'] ?></span><?= htmlspecialchars((string) $inc['title']) ?>
                    </div>
                    <span class="badge <?= $iSevBadge ?> flex-shrink-0" style="font-size:0.68rem;"><?= htmlspecialchars(mapIncidentSeverityLabelVi($iSev)) ?></span>
                  </div>
                  <div class="text-muted mb-2" style="font-size:0.76rem;">
                    <strong class="text-dark fw-semibold"><?= htmlspecialchars((string) ($inc['affected_services'] ?: 'Toàn hệ thống')) ?></strong>
                    &bull; <?= date('H:i d/m/Y', strtotime((string) $inc['started_at'])) ?>
                  </div>
                  <?php if (!empty($inc['latest_update_msg'])): ?>
                    <div class="text-secondary bg-white border rounded px-2 py-1 mb-2" style="font-size:0.78rem;line-height:1.4;">
                      <?= nl2br(htmlspecialchars((string) $inc['latest_update_msg'])) ?>
                    </div>
                  <?php endif; ?>
                  <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                    <span class="badge <?= $iStBadge ?>" style="font-size:0.7rem;"><?= htmlspecialchars(mapItProgressStatusLabel($iSt)) ?></span>
                    <?php if (!$iIsResolved): ?>
                      <button type="button" class="btn btn-sm btn-uth py-1 px-2" style="font-size:0.75rem"
                              data-inc="<?= $iModalPayload ?>"
                              onclick="openItResolveIncidentModal(this)">
                        Tiếp nhận / Giải quyết
                      </button>
                    <?php else: ?>
                      <span class="text-success fw-semibold" style="font-size:0.75rem;">Đã xử lý xong</span>
                    <?php endif; ?>
                  </div>
                </div>
              <?php endforeach; endif; ?>
            </div>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <!-- Khối 2: Danh Sách Thông Báo Đã Gửi & Đồng Bộ Trạng Thái -->
    <div id="sentHistorySection">
      <?php if (!$isAuthorizedDept): ?>
        <div class="it-card text-center py-4">
          <h2 class="h6 fw-bold mb-1">Danh Sách Đã Gửi &amp; Đồng Bộ Trạng Thái</h2>
          <p class="small text-muted mb-3">
            Đăng nhập bằng <strong>tài khoản Phòng ban IT</strong> để xem lại toàn bộ thông báo đã gửi và cập nhật tiến độ khắc phục.
          </p>
          <a href="admin/login.php" class="btn btn-uth rounded-pill px-4">Đăng nhập tài khoản Phòng ban IT</a>
        </div>
      <?php else: ?>
        <div class="it-card">
          <div class="it-card-head">
            <div>
              <h2 class="h6 fw-bold mb-1" style="color:var(--uth-teal)">Lịch Sử Thông Báo Đã Gửi</h2>
              <div class="small text-muted" style="font-size:0.8rem;">
                Chọn <strong>Đã khắc phục hoàn toàn</strong> để tự đóng sự cố và khôi phục trạng thái dịch vụ ngay lập tức.
              </div>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2">
              <div class="it-search-wrap">
                <i class="fa-solid fa-magnifying-glass"></i>
                <input type="search" id="itSentSearch" class="form-control it-search-input" placeholder="Tìm mã, tiêu đề, dịch vụ..." oninput="applySentFilters()" />
              </div>
              <div class="d-flex flex-wrap gap-1">
                <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill filter-pill active" data-group="all" onclick="filterSentRows('all', this)">Tất cả</button>
                <?php if ($statsPending > 0): ?>
                  <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill filter-pill" data-group="pending" onclick="filterSentRows('pending', this)">Chờ cũ (<?= $statsPending ?>)</button>
                <?php endif; ?>
                <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill filter-pill" data-group="active" onclick="filterSentRows('active', this)">Đang mở</button>
                <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill filter-pill" data-group="done" onclick="filterSentRows('done', this)">Đã xong</button>
                <button type="button" class="btn btn-sm btn-outline-uth rounded-pill px-2 py-1" onclick="window.location.reload()" title="Làm mới trạng thái mới nhất" aria-label="Làm mới">
                  <i class="fa-solid fa-rotate" style="font-size:0.75rem;"></i>
                </button>
              </div>
            </div>
          </div>

          <div class="table-responsive border rounded-3">
            <table class="table it-table mb-0" id="itSentTable">
              <thead>
                <tr>
                  <th style="width:92px">Mã / Lúc gửi</th>
                  <th style="width:175px">Loại &amp; Dịch vụ</th>
                  <th>Nội dung &amp; Tiến độ</th>
                  <th style="width:195px">Trạng thái hệ thống</th>
                  <th class="text-end" style="width:170px">Thao tác</th>
                </tr>
              </thead>
              <tbody>
                <?php if (empty($sentList)): ?>
                  <tr>
                    <td colspan="5" class="text-center py-4 text-muted">
                      Chưa có thông báo nào được gửi. Sử dụng biểu mẫu phía trên để tạo thông báo đầu tiên.
                    </td>
                  </tr>
                <?php else: foreach ($sentList as $row):
                  $meta = mapItAnnouncementMeta($row);
                  $cat = (string) ($row['category'] ?? 'notice');
                  $act = (string) ($row['action_taken'] ?? '');
                  $st  = (string) ($row['status'] ?? 'new');
                  $incId = !empty($row['linked_incident_id']) ? (int) $row['linked_incident_id'] : 0;
                  $incSt = (string) ($row['linked_incident_status'] ?? '');
                  $mId   = !empty($row['linked_maintenance_id']) ? (int) $row['linked_maintenance_id'] : 0;
                  $mSt   = (string) ($row['linked_maintenance_status'] ?? '');
                  $isDoneRow = ($act === 'restored_operational')
                      || ($st === 'archived')
                      || ($incId > 0 && $incSt === 'resolved' && $mId === 0)
                      || ($mId > 0 && $mSt === 'completed' && $incId === 0);
                  $rowGroup = $isDoneRow ? 'done' : (($st === 'new' && $incId === 0 && $mId === 0) ? 'pending' : 'active');

                  $defaultNextStatus = 'resolved';
                  if ($cat === 'maintenance' || ($mId > 0 && $incId === 0)) {
                      $defaultNextStatus = 'completed';
                  }

                  $modalData = htmlspecialchars(json_encode([
                      'id'         => (int) $row['id'],
                      'title'      => (string) ($row['title'] ?? ''),
                      'content'    => (string) ($row['content'] ?? ''),
                      'eta'        => !empty($row['linked_incident_eta']) ? date('Y-m-d\TH:i', strtotime((string) $row['linked_incident_eta'])) : '',
                      'workaround' => (string) ($row['linked_incident_workaround'] ?? ''),
                      'service'    => (string) ($row['service_name'] ?? 'Hệ thống chung'),
                      'category'   => $cat,
                      'linked_inc' => $incId,
                      'linked_m'   => $mId,
                      'default_st' => $defaultNextStatus,
                      'cur_note'   => (string) ($row['it_progress_note'] ?? ''),
                  ], JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8');

                  $rowSearchText = htmlspecialchars(mb_strtolower(
                      '#' . (int) $row['id'] . ' ' . (string) ($row['title'] ?? '') . ' ' . (string) ($row['content'] ?? '') . ' ' . (string) ($row['service_name'] ?? ''),
                      'UTF-8'
                  ), ENT_QUOTES, 'UTF-8');
                ?>
                  <tr class="it-sent-row" data-group="<?= $rowGroup ?>" data-search="<?= $rowSearchText ?>">
                    <td style="white-space:nowrap">
                      <div class="fw-bold" style="color:var(--uth-teal)">#<?= (int) $row['id'] ?></div>
                      <div class="text-muted" style="font-size:0.73rem"><?= date('H:i d/m/Y', strtotime((string) $row['created_at'])) ?></div>
                    </td>
                    <td>
                      <div class="d-flex flex-wrap gap-1 mb-1">
                        <span class="badge <?= $meta['category_badge'] ?>" style="font-size:0.69rem;"><?= htmlspecialchars($meta['category_label']) ?></span>
                      </div>
                      <div class="small fw-semibold text-dark"><?= htmlspecialchars((string) $row['service_name']) ?></div>
                      <div class="mt-1"><span class="badge <?= $meta['priority_badge'] ?>" style="font-size:0.67rem;"><?= htmlspecialchars($meta['priority_label']) ?></span></div>
                    </td>
                    <td>
                      <div class="fw-semibold text-dark mb-1"><?= htmlspecialchars((string) $row['title']) ?></div>
                      <div class="text-muted" style="font-size:0.81rem;line-height:1.45;"><?= nl2br(htmlspecialchars((string) $row['content'])) ?></div>
                      <?php if (!empty($row['it_progress_status']) || !empty($row['it_progress_note'])): ?>
                        <div class="it-note-box mt-2">
                          <strong>Cập nhật IT:</strong>
                          <?= htmlspecialchars(mapItProgressStatusLabel((string) ($row['it_progress_status'] ?? ''))) ?>
                          <?php if (!empty($row['it_progress_note'])): ?>
                            <div class="mt-1 text-dark" style="opacity:0.85;"><?= nl2br(htmlspecialchars((string) $row['it_progress_note'])) ?></div>
                          <?php endif; ?>
                        </div>
                      <?php endif; ?>
                    </td>
                    <td>
                      <span class="badge <?= $meta['status_badge'] ?>" style="font-size:0.71rem;"><?= htmlspecialchars($meta['status_label']) ?></span>
                      <?php if ($incId > 0): ?>
                        <div class="mt-1">
                          <span class="badge bg-light text-danger border" style="font-size:0.69rem;font-weight:600;">
                            Sự cố #<?= $incId ?><?= $incSt !== '' ? ' · ' . htmlspecialchars(mapItProgressStatusLabel($incSt)) : '' ?>
                          </span>
                        </div>
                      <?php endif; ?>
                      <?php if ($mId > 0): ?>
                        <div class="mt-1">
                          <span class="badge bg-light text-warning-emphasis border" style="font-size:0.69rem;font-weight:600;">
                            Bảo trì #<?= $mId ?><?= $mSt !== '' ? ' · ' . htmlspecialchars(mapItProgressStatusLabel($mSt)) : '' ?>
                          </span>
                        </div>
                      <?php endif; ?>
                      <?php if (!empty($row['processed_by_name'])): ?>
                        <div class="text-muted mt-1" style="font-size:0.71rem"><?= htmlspecialchars((string) $row['processed_by_name']) ?></div>
                      <?php endif; ?>
                    </td>
                    <td class="text-end" style="white-space:nowrap">
                      <?php if (!$isDoneRow): ?>
                        <div class="it-row-actions">
                          <button type="button" class="btn btn-sm btn-uth py-1 px-2" style="font-size:0.76rem"
                                  data-item="<?= $modalData ?>"
                                  onclick="openItProgressModal(this)"
                                  title="Cập nhật trạng thái &amp; đồng bộ sang Admin">
                            Cập nhật trạng thái
                          </button>
                          <div class="d-flex gap-1">
                            <button type="button" class="btn btn-sm btn-outline-secondary flex-fill py-0 px-2" style="font-size:0.72rem;border-radius:7px;"
                                    data-item="<?= $modalData ?>"
                                    onclick="openItEditModal(this)"
                                    title="Chỉnh sửa nhanh tiêu đề, nội dung, ETA hoặc hướng dẫn tạm">
                              Sửa nhanh
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-danger flex-fill py-0 px-2" style="font-size:0.72rem;border-radius:7px;"
                                    data-item="<?= $modalData ?>"
                                    onclick="openItRetractModal(this)"
                                    title="Thu hồi bản tin gửi nhầm khỏi trang Sinh viên">
                              Thu hồi
                            </button>
                          </div>
                        </div>
                      <?php else: ?>
                        <span class="badge <?= $act === 'retracted' ? 'bg-secondary-subtle text-secondary-emphasis border' : 'bg-success-subtle text-success border border-success-subtle' ?> py-1 px-2" style="font-size:0.72rem;">
                          <?= $act === 'retracted' ? 'Đã thu hồi' : 'Đã đồng bộ xong' ?>
                        </span>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      <?php endif; ?>
    </div>
  </div>

  <!-- Modal: Phòng ban IT cập nhật tiến độ / đánh dấu đã khắc phục -->
  <?php if ($isAuthorizedDept): ?>
  <div class="modal fade" id="modalItProgressUpdate" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content border-0 shadow-lg" style="border-radius:16px">
        <form method="POST" action="it_notify.php">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>" />
          <input type="hidden" name="action" value="update_it_progress" />
          <input type="hidden" id="itProgAid" name="announcement_id" value="0" />
          <div class="modal-header border-bottom">
            <h5 class="modal-title h6 fw-bold mb-0" style="color:var(--uth-teal)">
              <i class="fa-solid fa-arrows-rotate me-2"></i>Cập Nhật Trạng Thái &amp; Đồng Bộ Sang Admin
            </h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
          </div>
          <div class="modal-body">
            <div class="p-2 px-3 rounded-3 bg-light border small mb-3">
              <div class="fw-bold text-dark" id="itProgTitle"></div>
              <div class="text-muted mt-1" id="itProgMeta"></div>
            </div>
            <div class="mb-3">
              <label for="itProgStatus" class="form-label small fw-bold">Trạng thái mới <span class="text-danger">*</span></label>
              <select id="itProgStatus" name="progress_status" class="form-select" required>
                <option value="investigating">Đang kiểm tra / điều tra</option>
                <option value="identified">Đã xác định nguyên nhân</option>
                <option value="monitoring">Đang theo dõi ổn định</option>
                <option value="in_progress">Đang thực hiện bảo trì</option>
                <option value="resolved">Đã khắc phục hoàn toàn (Tự khôi phục bên Admin)</option>
                <option value="completed">Đã hoàn tất bảo trì (Tự khôi phục bên Admin)</option>
              </select>
            </div>
            <div class="mb-2">
              <label for="itProgNote" class="form-label small fw-bold">Ghi chú tiến độ / Kết quả khắc phục</label>
              <textarea id="itProgNote" name="progress_note" class="form-control" rows="3" placeholder="VD: Đã thay thế nguồn dự phòng và khởi động lại dịch vụ. Hệ thống đã ổn định..."></textarea>
            </div>
            <div class="alert alert-info py-2 px-3 small mb-0">
              <i class="fa-solid fa-circle-info me-1"></i>
              Trạng thái này sẽ <strong>tự động đồng bộ ngay</strong> sang Sự cố / Lịch bảo trì liên kết bên trang Quản trị Admin UTH STATUS và Cổng Sinh viên.
            </div>
          </div>
          <div class="modal-footer border-0 pt-0">
            <button type="button" class="btn btn-light border" data-bs-dismiss="modal">Hủy</button>
            <button type="submit" class="btn btn-uth px-4">
              <i class="fa-solid fa-floppy-disk me-1"></i>Lưu &amp; Đồng bộ sang Admin
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>
  <?php endif; ?>

  <!-- Modal: Phòng ban IT xử lý trực tiếp sự cố đang công bố -->
  <?php if ($isAuthorizedDept): ?>
  <div class="modal fade" id="modalItResolveIncident" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content border-0 shadow-lg" style="border-radius:16px">
        <form method="POST" action="it_notify.php">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>" />
          <input type="hidden" name="action" value="update_published_incident" />
          <input type="hidden" id="itResIncId" name="incident_id" value="0" />
          <div class="modal-header border-bottom">
            <h5 class="modal-title h6 fw-bold mb-0" style="color:var(--uth-teal)">
              <i class="fa-solid fa-screwdriver-wrench me-2"></i>Cập Nhật / Giải Quyết Sự Cố Đang Công Bố
            </h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
          </div>
          <div class="modal-body">
            <div class="p-2 px-3 rounded-3 bg-light border small mb-3">
              <div class="fw-bold text-dark" id="itResIncTitle"></div>
              <div class="text-muted mt-1" id="itResIncMeta"></div>
            </div>
            <div class="mb-3">
              <label for="itResIncStatus" class="form-label small fw-bold">Trạng thái xử lý <span class="text-danger">*</span></label>
              <select id="itResIncStatus" name="incident_status" class="form-select" required>
                <option value="investigating">Đang điều tra</option>
                <option value="identified">Đã xác định nguyên nhân</option>
                <option value="monitoring">Đang theo dõi ổn định</option>
                <option value="resolved" selected>Đã khắc phục hoàn toàn (tự khôi phục dịch vụ)</option>
              </select>
            </div>
            <div class="mb-2">
              <label for="itResIncNote" class="form-label small fw-bold">Ghi chú kết quả / Biện pháp xử lý</label>
              <textarea id="itResIncNote" name="incident_note" class="form-control" rows="3" placeholder="VD: Phòng IT đã xử lý xong lỗi và kiểm tra dịch vụ hoạt động ổn định trở lại..."></textarea>
            </div>
            <div class="alert alert-info py-2 px-3 small mb-0">
              <i class="fa-solid fa-circle-info me-1"></i>
              Cập nhật sẽ <strong>đồng bộ tức thì</strong> lên bảng Sự cố bên Admin, Kênh Tin CNTT và Cổng Sinh viên.
            </div>
          </div>
          <div class="modal-footer border-0 pt-0">
            <button type="button" class="btn btn-light border" data-bs-dismiss="modal">Hủy</button>
            <button type="submit" class="btn btn-uth px-4">
              <i class="fa-solid fa-check me-1"></i>Lưu &amp; Đồng bộ ngay
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>
  <?php endif; ?>

  <!-- Modal: Chỉnh sửa nhanh bản tin đã phát hành -->
  <?php if ($isAuthorizedDept): ?>
  <div class="modal fade" id="modalItEditAnnouncement" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content border-0 shadow-lg" style="border-radius:16px">
        <form method="POST" action="it_notify.php">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>" />
          <input type="hidden" name="action" value="edit_it_announcement" />
          <input type="hidden" id="itEditAid" name="announcement_id" value="0" />
          <div class="modal-header border-bottom">
            <h5 class="modal-title h6 fw-bold mb-0" style="color:var(--uth-teal)">
              <i class="fa-solid fa-pen me-2"></i>Chỉnh Sửa Nhanh Bản Tin Đã Công Bố
            </h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
          </div>
          <div class="modal-body">
            <div class="mb-3">
              <label for="itEditTitle" class="form-label small fw-bold">Tiêu đề <span class="text-danger">*</span></label>
              <input type="text" id="itEditTitle" name="title" class="form-control" required />
            </div>
            <div class="mb-3">
              <label for="itEditContent" class="form-label small fw-bold">Nội dung chi tiết <span class="text-danger">*</span></label>
              <textarea id="itEditContent" name="content" class="form-control" rows="3" required></textarea>
            </div>
            <div id="itEditIncFields">
              <div class="mb-3">
                <label for="itEditEta" class="form-label small fw-bold">Dự kiến khắc phục (ETA)</label>
                <input type="datetime-local" id="itEditEta" name="expected_resolved_at" class="form-control" />
              </div>
              <div class="mb-2">
                <label for="itEditWorkaround" class="form-label small fw-bold">Hướng dẫn xử lý tạm cho SV</label>
                <input type="text" id="itEditWorkaround" name="workaround_note" maxlength="500" class="form-control" placeholder="VD: Thử chế độ ẩn danh hoặc dùng 4G tạm..." />
              </div>
            </div>
          </div>
          <div class="modal-footer border-0 pt-0">
            <button type="button" class="btn btn-light border" data-bs-dismiss="modal">Hủy</button>
            <button type="submit" class="btn btn-uth px-4">Lưu thay đổi</button>
          </div>
        </form>
      </div>
    </div>
  </div>

  <!-- Modal: Thu hồi bản tin gửi nhầm -->
  <div class="modal fade" id="modalItRetractAnnouncement" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content border-0 shadow-lg" style="border-radius:16px">
        <form method="POST" action="it_notify.php">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>" />
          <input type="hidden" name="action" value="retract_it_announcement" />
          <input type="hidden" id="itRetractAid" name="announcement_id" value="0" />
          <div class="modal-header border-bottom">
            <h5 class="modal-title h6 fw-bold mb-0 text-danger">
              <i class="fa-solid fa-rotate-left me-2"></i>Thu Hồi Bản Tin Gửi Nhầm
            </h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
          </div>
          <div class="modal-body">
            <div class="alert alert-warning py-2 px-3 small">
              <strong>Lưu ý:</strong> Bản tin <span id="itRetractTitle" class="fw-bold"></span> sẽ được gỡ khỏi trang Sinh viên, tự đóng sự cố / hủy lịch bảo trì liên kết và khôi phục lại trạng thái dịch vụ (vẫn lưu lịch sử Audit Log).
            </div>
            <div class="mb-2">
              <label for="itRetractReason" class="form-label small fw-bold">Lý do thu hồi</label>
              <input type="text" id="itRetractReason" name="retract_reason" class="form-control" placeholder="VD: Chọn nhầm dịch vụ / nhập sai thời gian bảo trì" />
            </div>
          </div>
          <div class="modal-footer border-0 pt-0">
            <button type="button" class="btn btn-light border" data-bs-dismiss="modal">Hủy</button>
            <button type="submit" class="btn btn-danger px-4 fw-semibold">Xác nhận thu hồi</button>
          </div>
        </form>
      </div>
    </div>
  </div>
  <?php endif; ?>

  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
  <script>
    function filterApprovedIncidents(group, btn) {
      document.querySelectorAll('.inc-filter-pill').forEach(function (el) {
        el.classList.remove('active', 'btn-uth');
      });
      if (btn) btn.classList.add('active');
      document.querySelectorAll('#approvedIncList .approved-inc-item').forEach(function (card) {
        var g = card.getAttribute('data-inc-group');
        card.style.display = (group === 'all' || g === group) ? '' : 'none';
      });
    }
    function openItResolveIncidentModal(btn) {
      var raw = btn.getAttribute('data-inc');
      if (!raw) return;
      var item = JSON.parse(raw);
      document.getElementById('itResIncId').value = item.id || 0;
      document.getElementById('itResIncTitle').textContent = '#' + item.id + ' · ' + (item.title || '');
      document.getElementById('itResIncMeta').textContent = 'Dịch vụ: ' + (item.services || 'Hệ thống chung') + ' • Mức độ: ' + (item.severity || 'Nhẹ');
      var stEl = document.getElementById('itResIncStatus');
      if (stEl) stEl.value = 'resolved';
      var noteEl = document.getElementById('itResIncNote');
      if (noteEl) noteEl.value = '';
      bootstrap.Modal.getOrCreateInstance(document.getElementById('modalItResolveIncident')).show();
    }
    function toggleItKeyVis() {
      var inp = document.getElementById('itChannelKey');
      var ico = document.getElementById('itChannelKeyIcon');
      if (!inp) return;
      if (inp.type === 'password') {
        inp.type = 'text';
        if (ico) ico.className = 'fa-regular fa-eye-slash';
      } else {
        inp.type = 'password';
        if (ico) ico.className = 'fa-regular fa-eye';
      }
    }
    function syncItCategoryFields() {
      var cat = document.getElementById('itCategory')?.value || 'outage';
      var row = document.getElementById('itMaintWindowRow');
      var outageRow = document.getElementById('itOutageMetaRow');
      var titleEl = document.getElementById('itTitle');
      if (row) row.classList.toggle('d-none', cat !== 'maintenance');
      if (outageRow) outageRow.classList.toggle('d-none', cat !== 'outage');
      if (titleEl && !titleEl.value.trim()) {
        if (cat === 'outage') titleEl.placeholder = 'VD: Sự cố gián đoạn kết nối LMS / Thư viện số';
        else if (cat === 'maintenance') titleEl.placeholder = 'VD: Bảo trì định kỳ nâng cấp hạ tầng mạng';
        else if (cat === 'recovery') titleEl.placeholder = 'VD: Đã hoàn tất xử lý & khôi phục dịch vụ bình thường';
      }
    }
    function openItEditModal(btn) {
      var raw = btn.getAttribute('data-item');
      if (!raw) return;
      var item = JSON.parse(raw);
      document.getElementById('itEditAid').value = item.id || 0;
      document.getElementById('itEditTitle').value = item.title || '';
      document.getElementById('itEditContent').value = item.content || '';
      document.getElementById('itEditEta').value = item.eta || '';
      document.getElementById('itEditWorkaround').value = item.workaround || '';
      var incWrap = document.getElementById('itEditIncFields');
      if (incWrap) incWrap.classList.toggle('d-none', !(item.linked_inc > 0));
      bootstrap.Modal.getOrCreateInstance(document.getElementById('modalItEditAnnouncement')).show();
    }
    function openItRetractModal(btn) {
      var raw = btn.getAttribute('data-item');
      if (!raw) return;
      var item = JSON.parse(raw);
      document.getElementById('itRetractAid').value = item.id || 0;
      document.getElementById('itRetractTitle').textContent = '#' + (item.id || '') + ' (' + (item.title || '') + ')';
      document.getElementById('itRetractReason').value = '';
      bootstrap.Modal.getOrCreateInstance(document.getElementById('modalItRetractAnnouncement')).show();
    }
    var activeSentGroup = 'all';
    function applySentFilters() {
      var q = (document.getElementById('itSentSearch')?.value || '').trim().toLowerCase();
      document.querySelectorAll('#itSentTable tbody tr.it-sent-row').forEach(function (tr) {
        var g = tr.getAttribute('data-group');
        var hay = (tr.getAttribute('data-search') || '').toLowerCase();
        var groupOk = (activeSentGroup === 'all' || g === activeSentGroup);
        var searchOk = (q === '' || hay.indexOf(q) !== -1);
        tr.style.display = (groupOk && searchOk) ? '' : 'none';
      });
    }
    function filterSentRows(group, btn) {
      activeSentGroup = group || 'all';
      document.querySelectorAll('.filter-pill').forEach(function (el) {
        el.classList.remove('active');
      });
      if (btn) btn.classList.add('active');
      applySentFilters();
    }
    function openItProgressModal(btn) {
      var raw = btn.getAttribute('data-item');
      if (!raw) return;
      var item = JSON.parse(raw);
      document.getElementById('itProgAid').value = item.id || 0;
      document.getElementById('itProgTitle').textContent = '#' + item.id + ' · ' + (item.title || '');
      var meta = 'Dịch vụ: ' + (item.service || 'Hệ thống chung');
      if (item.linked_inc > 0) meta += ' • Liên kết Sự cố #' + item.linked_inc;
      if (item.linked_m > 0) meta += ' • Liên kết Bảo trì #' + item.linked_m;
      document.getElementById('itProgMeta').textContent = meta;
      var stEl = document.getElementById('itProgStatus');
      if (stEl) stEl.value = item.default_st || 'resolved';
      var noteEl = document.getElementById('itProgNote');
      if (noteEl) noteEl.value = '';
      bootstrap.Modal.getOrCreateInstance(document.getElementById('modalItProgressUpdate')).show();
    }
    syncItCategoryFields();
  </script>
</body>
</html>
