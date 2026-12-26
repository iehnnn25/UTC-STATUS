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
    :root { --uth-teal: #0F6E66; --uth-teal-dark: #0b5750; }
    body {
      min-height: 100vh;
      background: linear-gradient(145deg, #f0f9f8 0%, #f8fafc 60%, #eef2ff 100%);
      font-family: system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif;
    }
    .it-shell { max-width: 1320px; margin: 0 auto; padding: 24px 16px 56px; }
    .approved-inc-scroll { max-height: 540px; overflow-y: auto; padding-right: 4px; }
    .approved-inc-item {
      border: 1px solid rgba(15, 23, 42, 0.1);
      border-radius: 14px;
      padding: 12px 14px;
      background: #f8fafc;
      transition: border-color 0.15s ease, background 0.15s ease;
    }
    .approved-inc-item:hover { border-color: rgba(15, 110, 102, 0.35); background: #ffffff; }
    .it-card {
      background: #ffffff;
      border-radius: 20px;
      border: 1px solid rgba(15, 110, 102, 0.14);
      box-shadow: 0 12px 32px rgba(15, 23, 42, 0.05);
      padding: 24px 26px;
    }
    .it-stat {
      background: #fff;
      border-radius: 14px;
      border: 1px solid rgba(15, 23, 42, 0.08);
      padding: 14px 16px;
      box-shadow: 0 4px 14px rgba(15, 23, 42, 0.03);
    }
    .btn-uth { background: var(--uth-teal); color: #fff; border: 0; font-weight: 700; }
    .btn-uth:hover { background: var(--uth-teal-dark); color: #fff; }
    .btn-outline-uth { color: var(--uth-teal); border: 1px solid rgba(15, 110, 102, 0.35); background: #fff; font-weight: 600; }
    .btn-outline-uth:hover { background: rgba(15, 110, 102, 0.08); color: var(--uth-teal-dark); }
    .it-table th { font-size: 0.78rem; text-transform: uppercase; letter-spacing: 0.03em; color: #475569; background: #f8fafc; }
    .it-table td { font-size: 0.87rem; vertical-align: top; }
    .filter-pill.active { background: var(--uth-teal) !important; color: #fff !important; border-color: var(--uth-teal) !important; }
  </style>
</head>
<body>
  <div class="it-shell">
    <!-- Topbar -->
    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
      <div class="d-flex align-items-center gap-2">
        <a href="it_notify.php" class="text-decoration-none d-inline-flex flex-column">
          <img src="assets/img/uth-status-logo.svg?v=2" alt="UTH STATUS" style="height:28px;width:auto;max-width:210px;display:block;object-fit:contain;" />
          <span class="small text-muted" style="font-size:0.75rem;">Cổng Báo Tin Phòng Ban IT</span>
        </a>
      </div>

      <div class="d-flex align-items-center flex-wrap gap-2">
        <?php if ($isItStaffSession): ?>
          <span class="small text-muted d-none d-md-inline"><i class="fa-solid fa-user-shield me-1 text-success"></i><?= htmlspecialchars($sessionFullName) ?></span>
          <a href="#sentHistorySection" class="btn btn-sm btn-outline-uth rounded-pill px-3">
            <i class="fa-solid fa-list-check me-1"></i>Đã gửi (<?= $statsTotal ?>)
          </a>
          <a href="admin/logout.php" class="btn btn-sm btn-outline-danger rounded-pill px-3 fw-semibold">
            <i class="fa-solid fa-right-from-bracket me-1"></i>Đăng xuất
          </a>
        <?php elseif ($isAdminSession): ?>
          <a href="admin/index.php#tab-it-channel" class="btn btn-sm btn-outline-secondary rounded-pill px-3 fw-semibold">
            <i class="fa-solid fa-gauge-high me-1"></i>Trang Admin
          </a>
        <?php else: ?>
          <a href="admin/login.php" class="btn btn-sm btn-uth rounded-pill px-3">
            <i class="fa-solid fa-right-to-bracket me-1"></i>Đăng nhập Phòng IT
          </a>
        <?php endif; ?>
      </div>
    </div>

    <?php if ($feedback): ?>
      <div class="alert alert-<?= htmlspecialchars((string) $feedback['type']) ?> alert-dismissible fade show small fw-semibold shadow-sm" role="alert">
        <?= htmlspecialchars((string) $feedback['message']) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Đóng"></button>
      </div>
    <?php endif; ?>

    <?php if ($isAuthorizedDept && !empty($crowdHotspots)): ?>
      <div class="it-card mb-4 py-3 px-4 border-warning-subtle" style="background: #fffbeb; border-color: #fcd34d !important;" id="itCrowdHotspotsPanel">
        <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
          <div class="fw-bold small" style="color:#92400e;">
            <i class="fa-solid fa-fire-flame-curved me-1 text-danger"></i>Điểm Nóng Sinh Viên Phản Ánh (2 giờ gần nhất)
          </div>
          <span class="small text-muted">Giúp kỹ thuật viên biết tòa nhà / dịch vụ nào cần ưu tiên xử lý ngay</span>
        </div>
        <div class="d-flex flex-wrap gap-2">
          <?php foreach ($crowdHotspots as $hs): ?>
            <div class="bg-white rounded-3 border px-3 py-2 small" style="border-color: <?= $hs['is_hotspot'] ? '#f59e0b' : '#e2e8f0' ?> !important;">
              <div class="d-flex align-items-center gap-2 mb-1">
                <strong class="text-dark"><?= htmlspecialchars($hs['service_name']) ?></strong>
                <span class="badge <?= $hs['is_hotspot'] ? 'bg-danger-subtle text-danger border border-danger-subtle' : 'bg-warning-subtle text-warning-emphasis border border-warning-subtle' ?>">
                  <?= (int) $hs['recent_affected_count'] ?> người báo / +1
                </span>
              </div>
              <?php if (!empty($hs['top_locations'])): ?>
                <div class="d-flex flex-wrap gap-1">
                  <?php foreach ($hs['top_locations'] as $loc): ?>
                    <span class="badge bg-light text-dark border" style="font-size:0.72rem;">
                      <i class="fa-solid fa-location-dot me-1 text-danger"></i><?= htmlspecialchars((string) $loc['location']) ?> (<?= (int) $loc['count'] ?>)
                    </span>
                  <?php endforeach; ?>
                </div>
              <?php else: ?>
                <div class="text-muted" style="font-size:0.72rem;"><?= (int) $hs['open_report_count'] ?> báo cáo mở trên hàng đợi FIFO</div>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    <?php endif; ?>

    <!-- Hàng 1: 2 cột song song (Gửi Thông Báo | Sự Cố Đang Công Bố) -->
    <div class="row g-4 align-items-start mb-4">
      <div class="col-lg-6">
    <!-- Khối 1: Form Gửi Thông Báo -->
    <div class="it-card h-100">
      <div class="d-flex align-items-start justify-content-between flex-wrap gap-2 mb-3">
        <div>
          <h1 class="h5 fw-bold mb-1">Gửi &amp; Công Bố Ngay Thông Báo Vận Hành</h1>
          <p class="small text-muted mb-0">
            Thông báo từ Phòng ban IT sẽ được <strong>tự động công bố ngay</strong> lên UTH STATUS (Sự cố / Lịch bảo trì / Thông báo Sinh viên) mà <strong>không cần chờ Admin duyệt</strong>.
          </p>
        </div>
        <?php if ($isAuthorizedDept): ?>
          <span class="badge bg-success-subtle text-success border border-success-subtle py-2 px-3">
            <i class="fa-solid fa-circle-check me-1"></i>Đã xác thực tài khoản <?= $isAdminSession ? 'Admin' : 'Phòng IT' ?>
          </span>
        <?php endif; ?>
      </div>

      <form method="POST" action="it_notify.php">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>" />
        <input type="hidden" name="action" value="send_announcement" />

        <div class="row g-3 mb-3">
          <div class="col-md-6">
            <label for="itSourceName" class="form-label small fw-bold">Đơn vị / Phòng ban IT gửi <span class="text-danger">*</span></label>
            <input type="text" id="itSourceName" name="source_name" class="form-control" value="<?= htmlspecialchars($formState['source_name']) ?>" required />
          </div>
          <div class="col-md-6">
            <label for="itChannelKey" class="form-label small fw-bold">Mã xác thực Kênh IT (Key) <?= $isAuthorizedDept ? '' : '<span class="text-danger">*</span>' ?></label>
            <?php if ($isAuthorizedDept): ?>
              <div class="form-control bg-success-subtle text-success border-success-subtle fw-semibold small d-flex align-items-center gap-2">
                <i class="fa-solid fa-shield-halved"></i>Đã xác thực bằng phiên đăng nhập <?= $isAdminSession ? 'Quản trị viên' : 'Phòng ban IT' ?> — không cần nhập Key
              </div>
              <input type="hidden" id="itChannelKey" name="channel_key" value="" />
            <?php else: ?>
              <div class="input-group">
                <input type="password" id="itChannelKey" name="channel_key" class="form-control font-monospace" value="" placeholder="Nhập X-IT-Channel-Key do Admin cấp" autocomplete="off" required />
                <button type="button" class="btn btn-outline-secondary" onclick="toggleItKeyVis()" aria-label="Ẩn/hiện Key">
                  <i id="itChannelKeyIcon" class="fa-regular fa-eye"></i>
                </button>
              </div>
            <?php endif; ?>
          </div>
        </div>

        <div class="row g-3 mb-3">
          <div class="col-md-4">
            <label for="itCategory" class="form-label small fw-bold">Loại thông báo <span class="text-danger">*</span></label>
            <select id="itCategory" name="category" class="form-select" onchange="syncItCategoryFields()">
              <option value="outage" <?= $formState['category'] === 'outage' ? 'selected' : '' ?>>Báo Sự cố dịch vụ</option>
              <option value="maintenance" <?= $formState['category'] === 'maintenance' ? 'selected' : '' ?>>Báo Kế hoạch Bảo trì</option>
              <option value="recovery" <?= $formState['category'] === 'recovery' ? 'selected' : '' ?>>Báo Đã Hoàn thành / Khôi phục</option>
              <option value="warning" <?= $formState['category'] === 'warning' ? 'selected' : '' ?>>Cảnh báo sớm</option>
            </select>
          </div>
          <div class="col-md-4">
            <label for="itServiceId" class="form-label small fw-bold">Dịch vụ liên quan</label>
            <select id="itServiceId" name="service_id" class="form-select">
              <option value="">-- Toàn hệ thống --</option>
              <?php foreach ($services as $s): ?>
                <option value="<?= (int) $s['id'] ?>" <?= $formState['service_id'] === (string) $s['id'] ? 'selected' : '' ?>><?= htmlspecialchars((string) $s['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-4">
            <label for="itPriority" class="form-label small fw-bold">Mức độ ưu tiên</label>
            <select id="itPriority" name="priority" class="form-select">
              <option value="normal" <?= $formState['priority'] === 'normal' ? 'selected' : '' ?>>Bình thường</option>
              <option value="high" <?= $formState['priority'] === 'high' ? 'selected' : '' ?>>Cao</option>
              <option value="urgent" <?= $formState['priority'] === 'urgent' ? 'selected' : '' ?>>Khẩn cấp</option>
              <option value="low" <?= $formState['priority'] === 'low' ? 'selected' : '' ?>>Thấp</option>
            </select>
          </div>
        </div>

        <div class="row g-3 mb-3 d-none" id="itMaintWindowRow">
          <div class="col-md-6">
            <label for="itSchedAt" class="form-label small fw-bold">Thời gian bắt đầu dự kiến</label>
            <input type="datetime-local" id="itSchedAt" name="scheduled_at" class="form-control" value="<?= htmlspecialchars($formState['scheduled_at']) ?>" />
          </div>
          <div class="col-md-6">
            <label for="itExpEnd" class="form-label small fw-bold">Dự kiến hoàn thành</label>
            <input type="datetime-local" id="itExpEnd" name="expected_end" class="form-control" value="<?= htmlspecialchars($formState['expected_end']) ?>" />
          </div>
        </div>

        <div class="mb-3">
          <label for="itTitle" class="form-label small fw-bold">Tiêu đề thông báo <span class="text-danger">*</span></label>
          <input type="text" id="itTitle" name="title" class="form-control" value="<?= htmlspecialchars($formState['title']) ?>" placeholder="VD: Sự cố gián đoạn kết nối LMS / Thư viện số" required />
        </div>

        <div class="row g-3 mb-3" id="itOutageMetaRow">
          <div class="col-md-5">
            <label for="itEtaAt" class="form-label small fw-bold">Dự kiến khắc phục (ETA, tùy chọn)</label>
            <input type="datetime-local" id="itEtaAt" name="expected_resolved_at" class="form-control" value="<?= htmlspecialchars($formState['expected_resolved_at']) ?>" />
          </div>
          <div class="col-md-7">
            <label for="itWorkaround" class="form-label small fw-bold">Hướng dẫn xử lý tạm cho SV (tùy chọn)</label>
            <input type="text" id="itWorkaround" name="workaround_note" maxlength="500" class="form-control" value="<?= htmlspecialchars($formState['workaround_note']) ?>" placeholder="VD: Dùng ẩn danh / 4G tạm..." />
          </div>
        </div>

        <div class="mb-4">
          <label for="itContent" class="form-label small fw-bold">Nội dung chi tiết / Kết quả khắc phục <span class="text-danger">*</span></label>
          <textarea id="itContent" name="content" class="form-control" rows="4" placeholder="Mô tả tình trạng sự cố, phạm vi bảo trì hoặc xác nhận đã hoàn thành để công bố ngay lên UTH STATUS..." required><?= htmlspecialchars($formState['content']) ?></textarea>
        </div>

        <button type="submit" class="btn btn-uth w-100 py-2 rounded-3">
          <i class="fa-solid fa-paper-plane me-2"></i>Gửi &amp; Công Bố Ngay Lên UTH STATUS
        </button>
      </form>
    </div>
      </div>

      <!-- Cột phải: Danh sách sự cố đang công bố để Phòng IT kiểm tra & giải quyết -->
      <div class="col-lg-6" id="approvedIncidentsSection">
        <div class="it-card h-100">
          <div class="d-flex align-items-start justify-content-between flex-wrap gap-2 mb-3">
            <div>
              <h2 class="h5 fw-bold mb-1" style="color:var(--uth-teal)">
                <i class="fa-solid fa-clipboard-check me-2"></i>Sự Cố Đang Công Bố
              </h2>
              <p class="small text-muted mb-0">
                Gồm các sự cố Phòng IT vừa gửi (tự động công bố ngay) và sự cố do Admin tạo. Cập nhật tiến độ hoặc đánh dấu hoàn tất trực tiếp tại đây.
              </p>
            </div>
            <?php if ($isAuthorizedDept): ?>
              <span class="badge bg-danger-subtle text-danger border border-danger-subtle px-2 py-1">
                <?= $approvedIncOpenCount ?> đang mở
              </span>
            <?php endif; ?>
          </div>

          <?php if (!$isAuthorizedDept): ?>
            <div class="text-center py-5 px-3 rounded-3 bg-light border">
              <div class="mb-2 text-muted"><i class="fa-solid fa-lock fa-2x" style="color:var(--uth-teal)"></i></div>
              <div class="fw-bold mb-1">Cần đăng nhập tài khoản Phòng ban IT</div>
              <p class="small text-muted mb-3">Đăng nhập để xem danh sách sự cố đang công bố và trực tiếp cập nhật tiến độ hoặc đánh dấu khắc phục xong.</p>
              <a href="admin/login.php" class="btn btn-sm btn-uth rounded-pill px-4">Đăng nhập Phòng IT</a>
            </div>
          <?php else:
            $defaultIncTab = $approvedIncOpenCount > 0 ? 'open' : 'all';
          ?>
            <div class="d-flex flex-wrap gap-1 mb-3">
              <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill inc-filter-pill <?= $defaultIncTab === 'open' ? 'active' : '' ?>" onclick="filterApprovedIncidents('open', this)">
                Đang mở (<?= $approvedIncOpenCount ?>)
              </button>
              <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill inc-filter-pill" onclick="filterApprovedIncidents('resolved', this)">
                Đã giải quyết (<?= $approvedIncResolvedCount ?>)
              </button>
              <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill inc-filter-pill <?= $defaultIncTab === 'all' ? 'active' : '' ?>" onclick="filterApprovedIncidents('all', this)">
                Tất cả (<?= count($publishedIncidents) ?>)
              </button>
              <button type="button" class="btn btn-sm btn-outline-uth rounded-pill ms-auto" onclick="window.location.reload()" title="Làm mới danh sách sự cố">
                <i class="fa-solid fa-rotate"></i>
              </button>
            </div>

            <div class="approved-inc-scroll d-flex flex-column gap-2" id="approvedIncList">
              <?php if (empty($publishedIncidents)): ?>
                <div class="text-center py-4 text-muted small border rounded-3 bg-light">
                  Hiện chưa có sự cố nào đang công bố trên hệ thống.
                </div>
              <?php else: foreach ($publishedIncidents as $inc):
                $iSt = (string) ($inc['status'] ?? 'investigating');
                $iSev = (string) ($inc['severity'] ?? 'minor');
                $iIsResolved = ($iSt === 'resolved');
                $iSevBadge = match ($iSev) {
                  'critical' => 'bg-danger',
                  'major'    => 'bg-warning text-dark',
                  default    => 'bg-secondary',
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
                <div class="approved-inc-item" data-inc-group="<?= $iGroup ?>" style="<?= $iHideStyle ?>">
                  <div class="d-flex align-items-start justify-content-between gap-2 mb-1">
                    <div class="fw-bold text-dark small">
                      <span class="text-muted me-1">#<?= (int) $inc['id'] ?></span><?= htmlspecialchars((string) $inc['title']) ?>
                    </div>
                    <span class="badge <?= $iSevBadge ?> flex-shrink-0"><?= htmlspecialchars(mapIncidentSeverityLabelVi($iSev)) ?></span>
                  </div>
                  <div class="small text-muted mb-2">
                    Dịch vụ: <strong class="text-dark"><?= htmlspecialchars((string) ($inc['affected_services'] ?: 'Toàn bộ hệ thống')) ?></strong>
                    &bull; <?= date('H:i d/m/Y', strtotime((string) $inc['started_at'])) ?>
                  </div>
                  <?php if (!empty($inc['latest_update_msg'])): ?>
                    <div class="small text-secondary bg-white border rounded p-2 mb-2" style="font-size:0.8rem">
                      <?= nl2br(htmlspecialchars((string) $inc['latest_update_msg'])) ?>
                    </div>
                  <?php endif; ?>
                  <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                    <span class="badge <?= $iStBadge ?>"><?= htmlspecialchars(mapItProgressStatusLabel($iSt)) ?></span>
                    <?php if (!$iIsResolved): ?>
                      <button type="button" class="btn btn-sm btn-uth py-1 px-2" style="font-size:0.78rem"
                              data-inc="<?= $iModalPayload ?>"
                              onclick="openItResolveIncidentModal(this)">
                        <i class="fa-solid fa-check me-1"></i>Tiếp nhận / Giải quyết
                      </button>
                    <?php else: ?>
                      <span class="small text-success fw-semibold"><i class="fa-solid fa-circle-check me-1"></i>Đã xử lý xong</span>
                    <?php endif; ?>
                  </div>
                </div>
              <?php endforeach; endif; ?>
            </div>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <!-- Khối 2: Danh Sách Thông Báo Đã Gửi & Cập Nhật Trạng Thái Đồng Bộ Sang Admin -->
    <div id="sentHistorySection">
      <?php if (!$isAuthorizedDept): ?>
        <div class="it-card text-center py-4">
          <div class="mb-2 text-muted"><i class="fa-solid fa-lock fa-2x" style="color:var(--uth-teal)"></i></div>
          <h2 class="h6 fw-bold mb-1">Xem Danh Sách Đã Gửi &amp; Tự Cập Nhật Trạng Thái Sự Cố</h2>
          <p class="small text-muted mb-3">
            Đăng nhập bằng <strong>tài khoản Phòng ban IT</strong> để xem lại toàn bộ thông báo đã gửi, theo dõi trạng thái Admin UTH STATUS phản hồi và cập nhật tiến độ khắc phục (tự động đồng bộ sang trang Admin).
          </p>
          <a href="admin/login.php" class="btn btn-uth rounded-pill px-4">
            <i class="fa-solid fa-right-to-bracket me-1"></i>Đăng nhập tài khoản Phòng ban IT
          </a>
        </div>
      <?php else: ?>
        <!-- 4 thẻ thống kê nhanh -->
        <div class="row g-3 mb-3">
          <div class="col-6 col-md-3">
            <div class="it-stat">
              <div class="small text-muted fw-semibold">Tổng đã gửi</div>
              <div class="fs-4 fw-bold" style="color:var(--uth-teal)"><?= $statsTotal ?></div>
            </div>
          </div>
          <div class="col-6 col-md-3">
            <div class="it-stat">
              <div class="small text-muted fw-semibold">Đã phát hành ngay</div>
              <div class="fs-4 fw-bold text-primary"><?= $statsActive ?></div>
            </div>
          </div>
          <div class="col-6 col-md-3">
            <div class="it-stat">
              <div class="small text-muted fw-semibold">Chờ xử lý cũ</div>
              <div class="fs-4 fw-bold text-warning-emphasis"><?= $statsPending ?></div>
            </div>
          </div>
          <div class="col-6 col-md-3">
            <div class="it-stat">
              <div class="small text-muted fw-semibold">Đã khắc phục / Xong</div>
              <div class="fs-4 fw-bold text-success"><?= $statsDone ?></div>
            </div>
          </div>
        </div>

        <div class="it-card">
          <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
            <div>
              <h2 class="h6 fw-bold mb-0" style="color:var(--uth-teal)">
                <i class="fa-solid fa-list-check me-2"></i>Danh Sách Thông Báo Đã Gửi &amp; Đồng Bộ Trạng Thái Với Admin
              </h2>
              <div class="small text-muted">Thông báo từ Phòng IT được <strong>tự động công bố ngay</strong> tới sinh viên. Khi chọn <strong>Đã khắc phục hoàn toàn</strong>, hệ thống tự đóng sự cố và khôi phục trạng thái dịch vụ ngay lập tức.</div>
            </div>
            <div class="d-flex flex-wrap gap-1">
              <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill filter-pill active" onclick="filterSentRows('all', this)">Tất cả</button>
              <?php if ($statsPending > 0): ?>
                <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill filter-pill" onclick="filterSentRows('pending', this)">Chờ xử lý cũ</button>
              <?php endif; ?>
              <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill filter-pill" onclick="filterSentRows('active', this)">Đang mở</button>
              <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill filter-pill" onclick="filterSentRows('done', this)">Đã xong</button>
              <button type="button" class="btn btn-sm btn-outline-uth rounded-pill ms-1" onclick="window.location.reload()" title="Làm mới trạng thái mới nhất">
                <i class="fa-solid fa-rotate"></i>
              </button>
            </div>
          </div>

          <div class="table-responsive border rounded-3">
            <table class="table table-hover it-table mb-0" id="itSentTable">
              <thead>
                <tr>
                  <th style="width:95px">Mã / Lúc gửi</th>
                  <th style="width:170px">Loại &amp; Dịch vụ</th>
                  <th>Nội dung &amp; Tiến độ IT</th>
                  <th style="width:210px">Trạng thái hệ thống</th>
                  <th class="text-end" style="width:155px">Cập nhật</th>
                </tr>
              </thead>
              <tbody>
                <?php if (empty($sentList)): ?>
                  <tr>
                    <td colspan="5" class="text-center py-4 text-muted">
                      Chưa có thông báo nào được gửi. Sử dụng biểu mẫu phía trên để gửi thông báo đầu tiên về Admin UTH STATUS.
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
                ?>
                  <tr class="it-sent-row" data-group="<?= $rowGroup ?>">
                    <td style="white-space:nowrap">
                      <div class="fw-bold" style="color:var(--uth-teal)">#<?= (int) $row['id'] ?></div>
                      <div class="text-muted" style="font-size:0.74rem"><?= date('H:i d/m/Y', strtotime((string) $row['created_at'])) ?></div>
                    </td>
                    <td>
                      <div class="d-flex flex-wrap gap-1 mb-1">
                        <span class="badge <?= $meta['category_badge'] ?>"><?= htmlspecialchars($meta['category_label']) ?></span>
                      </div>
                      <div class="small fw-semibold text-dark"><?= htmlspecialchars((string) $row['service_name']) ?></div>
                      <div class="mt-1"><span class="badge <?= $meta['priority_badge'] ?>"><?= htmlspecialchars($meta['priority_label']) ?></span></div>
                    </td>
                    <td>
                      <div class="fw-bold mb-1"><?= htmlspecialchars((string) $row['title']) ?></div>
                      <div class="text-muted small"><?= nl2br(htmlspecialchars((string) $row['content'])) ?></div>
                      <?php if (!empty($row['it_progress_status']) || !empty($row['it_progress_note'])): ?>
                        <div class="mt-2 p-2 rounded border bg-info-subtle text-info-emphasis small">
                          <strong><i class="fa-solid fa-wrench me-1"></i>Cập nhật từ IT:</strong>
                          <?= htmlspecialchars(mapItProgressStatusLabel((string) ($row['it_progress_status'] ?? ''))) ?>
                          <?php if (!empty($row['it_progress_note'])): ?>
                            <div class="mt-1"><?= nl2br(htmlspecialchars((string) $row['it_progress_note'])) ?></div>
                          <?php endif; ?>
                        </div>
                      <?php endif; ?>
                    </td>
                    <td>
                      <span class="badge <?= $meta['status_badge'] ?>"><?= htmlspecialchars($meta['status_label']) ?></span>
                      <?php if ($incId > 0): ?>
                        <div class="mt-1 small">
                          <span class="badge bg-danger-subtle text-danger border">
                            Sự cố #<?= $incId ?><?= $incSt !== '' ? ' · ' . htmlspecialchars(mapItProgressStatusLabel($incSt)) : '' ?>
                          </span>
                        </div>
                      <?php endif; ?>
                      <?php if ($mId > 0): ?>
                        <div class="mt-1 small">
                          <span class="badge bg-warning-subtle text-warning-emphasis border">
                            Bảo trì #<?= $mId ?><?= $mSt !== '' ? ' · ' . htmlspecialchars(mapItProgressStatusLabel($mSt)) : '' ?>
                          </span>
                        </div>
                      <?php endif; ?>
                      <?php if (!empty($row['processed_by_name'])): ?>
                        <div class="text-muted mt-1" style="font-size:0.72rem">Người thực hiện: <?= htmlspecialchars((string) $row['processed_by_name']) ?></div>
                      <?php endif; ?>
                    </td>
                    <td class="text-end" style="white-space:nowrap">
                      <?php if (!$isDoneRow): ?>
                        <div class="d-inline-flex flex-column align-items-end gap-1">
                          <button type="button" class="btn btn-sm btn-uth fw-semibold px-2 py-1" style="font-size:0.78rem"
                                  data-item="<?= $modalData ?>"
                                  onclick="openItProgressModal(this)">
                            <i class="fa-solid fa-pen-to-square me-1"></i>Cập nhật trạng thái
                          </button>
                          <div class="d-flex gap-1">
                            <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" style="font-size:0.72rem"
                                    data-item="<?= $modalData ?>"
                                    onclick="openItEditModal(this)"
                                    title="Chỉnh sửa nhanh tiêu đề, nội dung, ETA hoặc hướng dẫn tạm">
                              <i class="fa-solid fa-pen me-1"></i>Sửa nhanh
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-danger py-0 px-2" style="font-size:0.72rem"
                                    data-item="<?= $modalData ?>"
                                    onclick="openItRetractModal(this)"
                                    title="Thu hồi bản tin gửi nhầm khỏi trang Sinh viên">
                              <i class="fa-solid fa-rotate-left me-1"></i>Thu hồi
                            </button>
                          </div>
                        </div>
                      <?php else: ?>
                        <span class="badge <?= $act === 'retracted' ? 'bg-secondary-subtle text-secondary-emphasis border' : 'bg-success-subtle text-success border border-success-subtle' ?> py-2 px-2">
                          <i class="fa-solid <?= $act === 'retracted' ? 'fa-ban' : 'fa-circle-check' ?> me-1"></i><?= $act === 'retracted' ? 'Đã thu hồi' : 'Đã đồng bộ xong' ?>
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
    function filterSentRows(group, btn) {
      document.querySelectorAll('.filter-pill').forEach(function (el) {
        el.classList.remove('active');
      });
      if (btn) btn.classList.add('active');
      document.querySelectorAll('#itSentTable tbody tr.it-sent-row').forEach(function (tr) {
        var g = tr.getAttribute('data-group');
        tr.style.display = (group === 'all' || g === group) ? '' : 'none';
      });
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
