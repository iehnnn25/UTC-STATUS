<?php
/**
 * UTH STATUS – Trang Xem Trực Tiếp Trạng Thái Dịch Vụ Công Khai (Không cần đăng nhập)
 * File: status.php
 */

declare(strict_types=1);
session_start();
header('Content-Type: text/html; charset=UTF-8');

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/service_status.php';
require_once __DIR__ . '/config/incident_meta.php';
require_once __DIR__ . '/config/incident_dedup.php';
require_once __DIR__ . '/config/maintenance_lock.php';
require_once __DIR__ . '/config/notifier.php';

$pdo = Database::getInstance();
$pdo->exec('SET NAMES utf8mb4');
ensureIncidentEtaWorkaroundColumns($pdo);
syncScheduledMaintenanceStatuses($pdo);

$isLoggedIn = !empty($_SESSION['admin_id']);
$siteLock = getActiveMaintenanceLockState($pdo);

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
$metrics = getSystemMetrics($pdo);

$statusMeta = [
    'operational'    => ['label' => 'Hoạt động tốt',      'cls' => 'is-ok'],
    'degraded'       => ['label' => 'Hiệu năng giảm',     'cls' => 'is-warn'],
    'partial_outage' => ['label' => 'Gián đoạn một phần', 'cls' => 'is-warn'],
    'major_outage'   => ['label' => 'Sự cố nghiêm trọng', 'cls' => 'is-err'],
    'maintenance'    => ['label' => 'Đang bảo trì',       'cls' => 'is-maint'],
];

$servicesByGroup = [];
foreach ($services as $svc) {
    $sid = (int) $svc['id'];
    $svc['uptime_90d'] = (float) ($unifiedUptime['per_service'][$sid]['uptime_pct'] ?? 100.0);
    $svc['crowd_signal'] = $crowdSignals[$sid] ?? [
        'open_report_count'     => 0,
        'recent_affected_count' => 0,
        'is_hotspot'            => false,
        'top_locations'         => [],
    ];
    $servicesByGroup[(int) ($svc['group_id'] ?? 0)][] = $svc;
}

$activeIncidents = $metrics['active_incidents'] ?? [];
$upcomingMaintenances = $metrics['active_maintenances'] ?? [];
$overallStatus = (string) ($metrics['overall_status'] ?? 'operational');
$overallBannerCls = $overallStatus === 'operational'
    ? 'is-ok'
    : ($overallStatus === 'major_outage' || $overallStatus === 'partial_outage' ? 'is-err' : 'is-warn');
?>
<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Trạng Thái Trực Tiếp — UTH STATUS</title>
  <link rel="icon" type="image/png" href="assets/img/uth-mark.png" />
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet" />
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" />
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet" />
  <style>
    :root {
      --uth-teal: #0F6E66;
      --uth-teal-soft: #E6F4F2;
      --bg-page: #F4F7F6;
      --bg-card: #FFFFFF;
      --border-soft: #E2E8F0;
      --text-main: #0F172A;
      --text-muted: #64748B;
    }
    [data-theme="dark"] {
      --bg-page: #0B1120;
      --bg-card: #111827;
      --border-soft: #1E293B;
      --text-main: #F1F5F9;
      --text-muted: #94A3B8;
      --uth-teal-soft: rgba(15, 110, 102, 0.22);
    }
    body {
      font-family: 'Inter', system-ui, -apple-system, sans-serif;
      background: var(--bg-page);
      color: var(--text-main);
      margin: 0;
    }
    .pub-topbar {
      background: var(--bg-card);
      border-bottom: 1px solid var(--border-soft);
      position: sticky;
      top: 0;
      z-index: 30;
    }
    .pub-banner {
      border-radius: 16px;
      padding: 20px 24px;
      border: 1px solid var(--border-soft);
      background: var(--bg-card);
      display: flex;
      align-items: center;
      justify-content: space-between;
      flex-wrap: wrap;
      gap: 14px;
    }
    .pub-banner.is-ok { border-left: 6px solid #16a34a; }
    .pub-banner.is-warn { border-left: 6px solid #f59e0b; }
    .pub-banner.is-err { border-left: 6px solid #ef4444; }
    .pub-dot {
      width: 12px;
      height: 12px;
      border-radius: 50%;
      display: inline-block;
      flex-shrink: 0;
    }
    .pub-dot.is-ok { background: #16a34a; box-shadow: 0 0 0 4px rgba(22, 163, 74, 0.18); }
    .pub-dot.is-warn { background: #f59e0b; box-shadow: 0 0 0 4px rgba(245, 158, 11, 0.2); }
    .pub-dot.is-err { background: #ef4444; box-shadow: 0 0 0 4px rgba(239, 68, 68, 0.2); }
    .pub-kpi {
      background: var(--bg-card);
      border: 1px solid var(--border-soft);
      border-radius: 14px;
      padding: 14px 16px;
    }
    .pub-card {
      background: var(--bg-card);
      border: 1px solid var(--border-soft);
      border-radius: 14px;
      padding: 16px;
      height: 100%;
    }
    .pub-pill {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      font-size: 0.78rem;
      font-weight: 600;
      border-radius: 999px;
      padding: 4px 10px;
      white-space: nowrap;
    }
    .pub-pill.is-ok { background: rgba(22, 163, 74, 0.12); color: #15803d; }
    .pub-pill.is-warn { background: rgba(249, 115, 22, 0.14); color: #c2410c; }
    .pub-pill.is-err { background: rgba(239, 68, 68, 0.14); color: #b91c1c; }
    .pub-pill.is-maint { background: rgba(245, 158, 11, 0.16); color: #a16207; }
    [data-theme="dark"] .pub-pill.is-ok { color: #86efac; }
    [data-theme="dark"] .pub-pill.is-warn { color: #fdba74; }
    [data-theme="dark"] .pub-pill.is-err { color: #fca5a5; }
    [data-theme="dark"] .pub-pill.is-maint { color: #fcd34d; }
    .pub-hotspot-badge {
      display: inline-flex;
      align-items: center;
      gap: 5px;
      font-size: 0.73rem;
      font-weight: 600;
      padding: 3px 9px;
      border-radius: 999px;
      background: rgba(245, 158, 11, 0.16);
      color: #b45309;
      border: 1px solid rgba(245, 158, 11, 0.35);
    }
    [data-theme="dark"] .pub-hotspot-badge { color: #fcd34d; }
    .pub-loc-chip {
      display: inline-flex;
      align-items: center;
      gap: 4px;
      font-size: 0.72rem;
      padding: 2px 8px;
      border-radius: 6px;
      background: var(--uth-teal-soft);
      color: var(--uth-teal);
      font-weight: 600;
    }
    [data-theme="dark"] .pub-loc-chip { color: #5eead4; }
    .pub-incident-card {
      background: var(--bg-card);
      border: 1px solid rgba(239, 68, 68, 0.3);
      border-left: 5px solid #ef4444;
      border-radius: 14px;
      padding: 16px 18px;
    }
    .pub-maint-card {
      background: var(--bg-card);
      border: 1px solid rgba(245, 158, 11, 0.35);
      border-left: 5px solid #f59e0b;
      border-radius: 14px;
      padding: 14px 18px;
    }
    .btn-uth {
      background: var(--uth-teal);
      color: #fff;
      border: none;
    }
    .btn-uth:hover { background: #0c5851; color: #fff; }
    .text-muted-soft { color: var(--text-muted); }
    [data-theme="dark"] .btn-outline-secondary {
      color: #e2e8f0;
      border-color: #334155;
      background: transparent;
    }
    [data-theme="dark"] .btn-outline-secondary:hover,
    [data-theme="dark"] .btn-outline-secondary:focus {
      color: #ffffff;
      border-color: #475569;
      background: #1e293b;
    }
  </style>
</head>
<body>
  <header class="pub-topbar py-2">
    <div class="container d-flex align-items-center justify-content-between flex-wrap gap-2">
      <a href="status.php" class="text-decoration-none d-flex align-items-center gap-2">
        <img id="pubLogoImg" src="assets/img/uth-status-logo.svg?v=2" alt="UTH STATUS" style="height:28px;width:auto;" />
        <span class="badge rounded-pill border text-muted-soft fw-medium d-none d-sm-inline" style="font-size:0.7rem;">Xem nhanh không cần đăng nhập</span>
      </a>
      <div class="d-flex align-items-center gap-2">
        <span class="small text-muted-soft d-none d-md-inline" id="pubRefreshLabel">Tự cập nhật mỗi 30s</span>
        <button type="button" class="btn btn-sm btn-outline-secondary" id="pubThemeToggle" title="Chuyển Sáng / Tối">
          <i class="fa-solid fa-moon"></i>
        </button>
        <a href="download_app.php" class="btn btn-sm btn-outline-secondary d-none d-sm-inline-flex align-items-center gap-2">
          <i class="fa-solid fa-mobile-screen"></i><span>Tải app</span>
        </a>
        <a href="<?= $isLoggedIn ? 'index.php' : 'admin/login.php' ?>" class="btn btn-sm btn-uth fw-semibold d-inline-flex align-items-center gap-2">
          <i class="fa-solid <?= $isLoggedIn ? 'fa-gauge-high' : 'fa-right-to-bracket' ?>"></i>
          <span><?= $isLoggedIn ? 'Vào cổng sinh viên' : 'Đăng nhập báo lỗi' ?></span>
        </a>
      </div>
    </div>
  </header>

  <main class="container py-4" style="max-width:1080px;">
    <?php if (!empty($siteLock['locked'])): ?>
      <div class="alert alert-warning d-flex align-items-center gap-2 rounded-3 mb-3">
        <i class="fa-solid fa-screwdriver-wrench"></i>
        <div><strong>Cổng chính UTH STATUS đang bảo trì tạm thời.</strong> <?= htmlspecialchars((string) ($siteLock['custom_message'] ?? 'Bạn vẫn có thể xem bảng trạng thái công khai này.')) ?></div>
      </div>
    <?php endif; ?>

    <!-- Overall Banner -->
    <section class="pub-banner <?= $overallBannerCls ?> mb-3" id="pubOverallBanner">
      <div class="d-flex align-items-center gap-3">
        <span class="pub-dot <?= $overallBannerCls ?>" id="pubOverallDot"></span>
        <div>
          <h1 class="h5 fw-bold mb-1" id="pubOverallMsg"><?= htmlspecialchars((string) ($metrics['overall_message'] ?? 'Hệ thống hoạt động bình thường')) ?></h1>
          <div class="small text-muted-soft" id="pubOverallSub">Trường ĐH Giao thông Vận tải TP.HCM • Cập nhật lúc <?= date('H:i d/m/Y') ?></div>
        </div>
      </div>
      <div class="d-flex gap-2 flex-wrap">
        <a href="<?= $isLoggedIn ? 'index.php' : 'admin/login.php' ?>" class="btn btn-warning btn-sm fw-semibold text-dark">
          <i class="fa-solid fa-triangle-exclamation me-1"></i>Gặp lỗi? Báo sự cố / +1
        </a>
      </div>
    </section>

    <!-- Summary KPI Strip -->
    <section class="row g-3 mb-4">
      <div class="col-6 col-md-3">
        <div class="pub-kpi">
          <div class="small text-muted-soft mb-1">Dịch vụ hoạt động</div>
          <div class="h4 fw-bold mb-0" style="color:var(--uth-teal);" id="pubKpiOp"><?= (int) $metrics['operational_count'] ?>/<?= (int) $metrics['total_services'] ?></div>
        </div>
      </div>
      <div class="col-6 col-md-3">
        <div class="pub-kpi">
          <div class="small text-muted-soft mb-1">Độ ổn định 90 ngày</div>
          <div class="h4 fw-bold mb-0" id="pubKpiUptime"><?= number_format((float) $metrics['avg_uptime_90d'], 2) ?>%</div>
        </div>
      </div>
      <div class="col-6 col-md-3">
        <div class="pub-kpi">
          <div class="small text-muted-soft mb-1">Sự cố đang xử lý</div>
          <div class="h4 fw-bold mb-0 <?= count($activeIncidents) > 0 ? 'text-danger' : '' ?>" id="pubKpiInc"><?= count($activeIncidents) ?></div>
        </div>
      </div>
      <div class="col-6 col-md-3">
        <div class="pub-kpi">
          <div class="small text-muted-soft mb-1">Bảo trì sắp tới / đang chạy</div>
          <div class="h4 fw-bold mb-0 <?= count($upcomingMaintenances) > 0 ? 'text-warning' : '' ?>" id="pubKpiMaint"><?= count($upcomingMaintenances) ?></div>
        </div>
      </div>
    </section>

    <!-- Active Incidents (with ETA & Workaround) -->
    <section id="pubActiveIncSection" class="mb-4 <?= empty($activeIncidents) ? 'd-none' : '' ?>">
      <h2 class="h6 fw-bold text-uppercase text-danger mb-2">
        <i class="fa-solid fa-circle-exclamation me-1"></i>Sự cố đang được xử lý
      </h2>
      <div class="d-flex flex-column gap-2" id="pubActiveIncList">
        <?php foreach ($activeIncidents as $inc): ?>
          <div class="pub-incident-card">
            <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-1">
              <div class="fw-bold"><?= htmlspecialchars((string) $inc['title']) ?></div>
              <span class="pub-pill is-err">Đang xử lý</span>
            </div>
            <div class="small text-muted-soft mb-2">
              <i class="fa-solid fa-server me-1"></i>Ảnh hưởng: <strong><?= htmlspecialchars((string) ($inc['affected_services'] ?? 'Hệ thống chung')) ?></strong>
              &bull; Bắt đầu: <?= date('H:i d/m/Y', strtotime((string) $inc['started_at'])) ?>
            </div>
            <?php if (!empty($inc['expected_resolved_at'])): ?>
              <div class="small mb-1">
                <i class="fa-regular fa-clock me-1 text-warning"></i><strong>Dự kiến khắc phục (ETA):</strong> <?= date('H:i d/m/Y', strtotime((string) $inc['expected_resolved_at'])) ?>
              </div>
            <?php endif; ?>
            <?php if (!empty($inc['workaround_note'])): ?>
              <div class="small p-2 rounded mt-2" style="background:var(--uth-teal-soft);">
                <i class="fa-solid fa-lightbulb me-1 text-warning"></i><strong>Hướng dẫn tạm trong lúc chờ:</strong> <?= htmlspecialchars(sanitizePublicNotificationMessage((string) $inc['workaround_note'])) ?>
              </div>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    </section>

    <!-- Services Grid -->
    <section class="mb-4" id="pubServicesContainer">
      <?php foreach ($groups as $g): ?>
        <?php $gServices = $servicesByGroup[(int) $g['id']] ?? []; if (empty($gServices)) continue; ?>
        <div class="mb-4">
          <h2 class="h6 fw-bold mb-2 d-flex align-items-center justify-content-between">
            <span><?= htmlspecialchars((string) $g['name']) ?></span>
            <span class="small fw-normal text-muted-soft"><?= count($gServices) ?> dịch vụ</span>
          </h2>
          <div class="row g-3">
            <?php foreach ($gServices as $svc): ?>
              <?php
                $sm = $statusMeta[(string) $svc['status']] ?? $statusMeta['operational'];
                $sig = $svc['crowd_signal'];
              ?>
              <div class="col-12 col-md-6">
                <div class="pub-card d-flex flex-column justify-content-between gap-2">
                  <div>
                    <div class="d-flex justify-content-between align-items-start gap-2 mb-1">
                      <div class="fw-bold d-flex align-items-center gap-2">
                        <i class="fa-solid <?= htmlspecialchars((string) ($svc['icon'] ?: 'fa-server')) ?>" style="color:var(--uth-teal);"></i>
                        <span><?= htmlspecialchars((string) $svc['name']) ?></span>
                      </div>
                      <span class="pub-pill <?= $sm['cls'] ?>"><?= $sm['label'] ?></span>
                    </div>
                    <p class="small text-muted-soft mb-2"><?= htmlspecialchars((string) ($svc['description'] ?: 'Dịch vụ CNTT trực thuộc Trường ĐH Giao thông Vận tải TP.HCM')) ?></p>
                    <?php if (!empty($sig['is_hotspot'])): ?>
                      <div class="mb-2">
                        <span class="pub-hotspot-badge" title="Nhiều sinh viên vừa phản ánh lỗi dù trạng thái chính thức chưa đổi">
                          <i class="fa-solid fa-fire-flame-curved"></i>Đang có <?= (int) $sig['recent_affected_count'] ?> phản ánh trong 60 phút qua
                        </span>
                      </div>
                    <?php endif; ?>
                    <?php if (!empty($sig['top_locations'])): ?>
                      <div class="d-flex flex-wrap gap-1 mb-1">
                        <?php foreach ($sig['top_locations'] as $loc): ?>
                          <span class="pub-loc-chip">
                            <i class="fa-solid fa-location-dot"></i><?= htmlspecialchars($loc['location']) ?> (<?= (int) $loc['count'] ?>)
                          </span>
                        <?php endforeach; ?>
                      </div>
                    <?php endif; ?>
                  </div>
                  <div class="d-flex justify-content-between align-items-center pt-2 border-top small text-muted-soft" style="border-color:var(--border-soft)!important;">
                    <span>Ổn định 90 ngày</span>
                    <strong style="color:var(--text-main);"><?= number_format((float) $svc['uptime_90d'], 2) ?>%</strong>
                  </div>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      <?php endforeach; ?>
    </section>

    <!-- Upcoming Maintenances -->
    <section id="pubMaintSection" class="mb-4 <?= empty($upcomingMaintenances) ? 'd-none' : '' ?>">
      <h2 class="h6 fw-bold text-uppercase mb-2" style="color:#b45309;">
        <i class="fa-solid fa-screwdriver-wrench me-1"></i>Lịch bảo trì đang diễn ra / sắp tới
      </h2>
      <div class="d-flex flex-column gap-2" id="pubMaintList">
        <?php foreach ($upcomingMaintenances as $m): ?>
          <div class="pub-maint-card">
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-1">
              <div class="fw-bold"><?= htmlspecialchars((string) $m['title']) ?></div>
              <span class="pub-pill is-maint"><?= ($m['status'] ?? '') === 'in_progress' ? 'Đang bảo trì' : 'Sắp tới' ?></span>
            </div>
            <div class="small text-muted-soft">
              <i class="fa-regular fa-calendar me-1"></i><?= date('H:i d/m', strtotime((string) $m['scheduled_at'])) ?> – <?= date('H:i d/m/Y', strtotime((string) $m['expected_end'])) ?>
              &bull; <?= htmlspecialchars((string) ($m['affected_services'] ?? 'Toàn hệ thống')) ?>
            </div>
            <?php if (!empty($m['description'])): ?>
              <div class="small mt-1"><?= htmlspecialchars((string) $m['description']) ?></div>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    </section>

    <footer class="text-center small text-muted-soft py-3 border-top" style="border-color:var(--border-soft)!important;">
      UTH STATUS • Trang trạng thái công khai chỉ đọc — muốn <strong>gửi báo cáo sự cố</strong>, bấm <strong>"Tôi cũng gặp lỗi này (+1)"</strong> hoặc hỏi <strong>Trợ lý UTH</strong>, hãy <a href="admin/login.php" style="color:var(--uth-teal);font-weight:600;">đăng nhập bằng email @ut.edu.vn</a>.
    </footer>
  </main>

  <script>
    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const stMap = {
      operational: { label: 'Hoạt động tốt', cls: 'is-ok' },
      degraded: { label: 'Hiệu năng giảm', cls: 'is-warn' },
      partial_outage: { label: 'Gián đoạn một phần', cls: 'is-warn' },
      major_outage: { label: 'Sự cố nghiêm trọng', cls: 'is-err' },
      maintenance: { label: 'Đang bảo trì', cls: 'is-maint' },
    };

    const themeBtn = document.getElementById('pubThemeToggle');
    const logoImg = document.getElementById('pubLogoImg');
    function applyPubTheme(mode) {
      if (mode === 'dark') {
        document.documentElement.setAttribute('data-theme', 'dark');
        if (themeBtn) themeBtn.innerHTML = '<i class="fa-solid fa-sun"></i>';
        if (logoImg) logoImg.src = 'assets/img/uth-status-logo-dark.svg?v=2';
      } else {
        document.documentElement.removeAttribute('data-theme');
        if (themeBtn) themeBtn.innerHTML = '<i class="fa-solid fa-moon"></i>';
        if (logoImg) logoImg.src = 'assets/img/uth-status-logo.svg?v=2';
      }
    }
    applyPubTheme(localStorage.getItem('uth_pub_theme') || 'light');
    themeBtn?.addEventListener('click', () => {
      const next = document.documentElement.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
      localStorage.setItem('uth_pub_theme', next);
      applyPubTheme(next);
      themeBtn.blur();
    });

    async function refreshPublicStatus() {
      try {
        const res = await fetch('api/public_status.php', { cache: 'no-store' });
        if (!res.ok) return;
        const d = await res.json();
        const oCls = d.overall.status === 'operational' ? 'is-ok' : (['major_outage','partial_outage'].includes(d.overall.status) ? 'is-err' : 'is-warn');
        const banner = document.getElementById('pubOverallBanner');
        const dot = document.getElementById('pubOverallDot');
        if (banner) banner.className = `pub-banner ${oCls} mb-3`;
        if (dot) dot.className = `pub-dot ${oCls}`;
        document.getElementById('pubOverallMsg').textContent = d.overall.message || '';
        document.getElementById('pubOverallSub').textContent = `Trường ĐH Giao thông Vận tải TP.HCM • Cập nhật lúc ${d.server_datetime || d.server_time}`;
        document.getElementById('pubKpiOp').textContent = `${d.summary.operational_count}/${d.summary.total_services}`;
        document.getElementById('pubKpiUptime').textContent = `${Number(d.summary.avg_uptime_90d).toFixed(2)}%`;
        document.getElementById('pubKpiInc').textContent = d.summary.active_incidents_count;
        document.getElementById('pubKpiMaint').textContent = d.summary.upcoming_maintenances_count;

        const incSec = document.getElementById('pubActiveIncSection');
        const incList = document.getElementById('pubActiveIncList');
        if (d.active_incidents.length > 0) {
          incSec.classList.remove('d-none');
          incList.innerHTML = d.active_incidents.map((inc) => `
            <div class="pub-incident-card">
              <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-1">
                <div class="fw-bold">${esc(inc.title)}</div>
                <span class="pub-pill is-err">Đang xử lý</span>
              </div>
              <div class="small text-muted-soft mb-2">
                <i class="fa-solid fa-server me-1"></i>Ảnh hưởng: <strong>${esc(inc.affected_services)}</strong>${inc.started_fmt ? ` &bull; Bắt đầu: ${esc(inc.started_fmt)}` : ''}
              </div>
              ${inc.expected_resolved_fmt ? `<div class="small mb-1"><i class="fa-regular fa-clock me-1 text-warning"></i><strong>Dự kiến khắc phục (ETA):</strong> ${esc(inc.expected_resolved_fmt)}</div>` : ''}
              ${inc.workaround_note ? `<div class="small p-2 rounded mt-2" style="background:var(--uth-teal-soft);"><i class="fa-solid fa-lightbulb me-1 text-warning"></i><strong>Hướng dẫn tạm trong lúc chờ:</strong> ${esc(inc.workaround_note)}</div>` : ''}
            </div>
          `).join('');
        } else {
          incSec.classList.add('d-none');
          incList.innerHTML = '';
        }

        const svcWrap = document.getElementById('pubServicesContainer');
        svcWrap.innerHTML = d.service_groups.filter((g) => g.services.length > 0).map((g) => `
          <div class="mb-4">
            <h2 class="h6 fw-bold mb-2 d-flex align-items-center justify-content-between">
              <span>${esc(g.name)}</span>
              <span class="small fw-normal text-muted-soft">${g.services.length} dịch vụ</span>
            </h2>
            <div class="row g-3">
              ${g.services.map((svc) => {
                const sm = stMap[svc.status] || stMap.operational;
                const sig = svc.crowd_signal || {};
                const hot = sig.is_hotspot ? `<div class="mb-2"><span class="pub-hotspot-badge"><i class="fa-solid fa-fire-flame-curved"></i>Đang có ${Number(sig.recent_affected_count)} phản ánh trong 60 phút qua</span></div>` : '';
                const locs = (sig.top_locations || []).length ? `<div class="d-flex flex-wrap gap-1 mb-1">${sig.top_locations.map((l) => `<span class="pub-loc-chip"><i class="fa-solid fa-location-dot"></i>${esc(l.location)} (${Number(l.count)})</span>`).join('')}</div>` : '';
                return `
                  <div class="col-12 col-md-6">
                    <div class="pub-card d-flex flex-column justify-content-between gap-2">
                      <div>
                        <div class="d-flex justify-content-between align-items-start gap-2 mb-1">
                          <div class="fw-bold d-flex align-items-center gap-2">
                            <i class="fa-solid ${esc(svc.icon || 'fa-server')}" style="color:var(--uth-teal);"></i>
                            <span>${esc(svc.name)}</span>
                          </div>
                          <span class="pub-pill ${sm.cls}">${sm.label}</span>
                        </div>
                        <p class="small text-muted-soft mb-2">${esc(svc.description || 'Dịch vụ CNTT trực thuộc Trường ĐH Giao thông Vận tải TP.HCM')}</p>
                        ${hot}${locs}
                      </div>
                      <div class="d-flex justify-content-between align-items-center pt-2 border-top small text-muted-soft" style="border-color:var(--border-soft)!important;">
                        <span>Ổn định 90 ngày</span>
                        <strong style="color:var(--text-main);">${Number(svc.uptime_90d).toFixed(2)}%</strong>
                      </div>
                    </div>
                  </div>`;
              }).join('')}
            </div>
          </div>
        `).join('');
      } catch {}
    }
    setInterval(refreshPublicStatus, 30000);
  </script>
</body>
</html>
