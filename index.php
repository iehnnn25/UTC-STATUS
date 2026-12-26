<?php
/**
 * UTH STATUS – Trang Trạng thái Dịch vụ CNTT Đại học Giao thông Vận tải (UTH)
 * Main Frontend Portal - Hệ thống Khép kín (Private Status Page)
 */
declare(strict_types=1);
session_start();
header('Content-Type: text/html; charset=UTF-8');

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/maintenance_lock.php';
require_once __DIR__ . '/config/account_expiry.php';

$pdo = Database::getInstance();
purgeExpiredStudentAccounts($pdo);
$siteLockState = getActiveMaintenanceLockState($pdo);

// Khóa toàn cổng public & sinh viên khi hệ thống đang bật chế độ bảo trì
if (!empty($siteLockState['locked']) && (($_SESSION['admin_role'] ?? '') !== 'admin')) {
    renderMaintenanceLockPage($siteLockState, '', 'admin/login.php?admin_access=1');
}

// Bắt buộc đăng nhập toàn hệ thống: Tuyệt đối chặn khách vãng lai
if (!isset($_SESSION['admin_id'])) {
    header('Location: admin/login.php');
    exit;
}

$adminId   = (int) $_SESSION['admin_id'];
$adminName = $_SESSION['admin_name'] ?? 'Thành viên UTH';
$adminRole = $_SESSION['admin_role'] ?? 'student'; // 'student' or 'admin'
$flash     = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

require_once __DIR__ . '/config/service_status.php';

// Khởi tạo các chỉ số dịch vụ, sự cố & bảo trì
$currentUserEmail = '';
$currentUsername  = (string) ($_SESSION['admin_username'] ?? '');
$totalServices = 0;
$operationalCount = 0;
$outageCount = 0;
$degradedCount = 0;
$troubledServicesCount = 0;
$overallStatus = 'operational';
$overallMessage = 'Tất cả hệ thống đang hoạt động bình thường';
$overallColor = '#22c55e';
$avgUptime = 99.3;
$effectiveActiveIncidentsCount = 0;
$effectiveMaintenanceCount = 0;
$scheduledMaintCount = 0;
$inProgressMaintCount = 0;
$totalAlerts = 0;

try {
    $pdo = Database::getInstance();

    // Nạp toàn bộ chỉ số sự cố, bảo trì và trạng thái hệ thống chuẩn xác từ máy chủ
    $metrics = getSystemMetrics($pdo);
    $totalServices                 = (int) $metrics['total_services'];
    $operationalCount              = (int) $metrics['operational_count'];
    $outageCount                   = (int) $metrics['outage_count'];
    $degradedCount                 = (int) $metrics['degraded_count'];
    $troubledServicesCount         = (int) $metrics['troubled_services_count'];
    $overallStatus                 = $metrics['overall_status'];
    $overallMessage                = $metrics['overall_message'];
    $overallColor                  = $metrics['overall_color'];
    $avgUptime                     = (float) $metrics['avg_uptime_90d'];
    $effectiveActiveIncidentsCount = (int) $metrics['effective_active_incidents'];
    $effectiveMaintenanceCount     = (int) $metrics['effective_maintenances_count'];
    $scheduledMaintCount           = (int) $metrics['scheduled_maint_count'];
    $inProgressMaintCount          = (int) $metrics['in_progress_maint_count'];
    $totalAlerts                   = $effectiveActiveIncidentsCount + $inProgressMaintCount;

    $stmtInitSvc = $pdo->query(
        'SELECT s.id, s.name, s.description, s.icon, s.status, g.name AS group_name,
                COALESCE(ROUND(u.avg_pct, 2), 100.00) AS uptime_90d
         FROM services s
         LEFT JOIN service_groups g ON g.id = s.group_id
         LEFT JOIN (
             SELECT service_id, AVG(uptime_pct) AS avg_pct
             FROM service_daily_uptime
             WHERE snapshot_date >= DATE(NOW()) - INTERVAL 89 DAY
             GROUP BY service_id
         ) u ON u.service_id = s.id
         ORDER BY s.sort_order ASC, s.id ASC'
    );
    $initialServices = $stmtInitSvc->fetchAll(PDO::FETCH_ASSOC);

    $userInfoStmt = $pdo->prepare('SELECT username, full_name, email FROM users WHERE id = :id LIMIT 1');
    $userInfoStmt->execute([':id' => $adminId]);
    $uRow = $userInfoStmt->fetch(PDO::FETCH_ASSOC);
    if (is_array($uRow)) {
        $currentUsername  = (string) ($uRow['username'] ?? $currentUsername);
        $currentUserEmail = (string) ($uRow['email'] ?? '');
        if (!empty($uRow['full_name'])) {
            $adminName = (string) $uRow['full_name'];
        }
    }
} catch (\Throwable $e) {
    $initialServices = [];
}

// Tính thông tin hiển thị người dùng & vòng tròn Donut SVG phía máy chủ
$nameParts = preg_split('/\s+/u', trim($adminName)) ?: ['U'];
$userInitials = mb_strtoupper(
    mb_substr($nameParts[0], 0, 1, 'UTF-8') .
    (count($nameParts) > 1 ? mb_substr($nameParts[count($nameParts) - 1], 0, 1, 'UTF-8') : ''),
    'UTF-8'
);
$roleLabelMap = [
    'admin'   => 'Quản trị viên',
    'student' => 'Sinh viên',
];
$userRoleLabel = $roleLabelMap[$adminRole] ?? 'Thành viên UTH';

$innerCircumference = 201.06; // 2 * PI * 32
$outerCircumference = 263.89; // 2 * PI * 42
$serviceRatioPct    = $totalServices > 0 ? ($operationalCount / $totalServices) : 1.0;
$innerDashOffset    = round($innerCircumference * (1 - $serviceRatioPct), 2);
$outerDashOffset    = round($outerCircumference * (1 - min(1.0, max(0.0, $avgUptime / 100))), 2);
?>
<!DOCTYPE html>
<html lang="vi">

<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover" />
  <title>UTH STATUS – Trạng thái dịch vụ Đại học GTVT (UTH)</title>
  <meta name="description"
    content="Trang trạng thái dịch vụ CNTT theo thời gian thực Trường Đại học Giao thông Vận tải (UTH)." />
  <meta name="theme-color" content="#0F6E66" />
  <meta name="mobile-web-app-capable" content="yes" />
  <meta name="apple-mobile-web-app-capable" content="yes" />
  <meta name="apple-mobile-web-app-status-bar-style" content="default" />
  <meta name="apple-mobile-web-app-title" content="UTH STATUS" />
  <link rel="manifest" href="manifest.json" />
  <link rel="icon" type="image/x-icon" href="favicon.ico" />
  <link rel="apple-touch-icon" sizes="180x180" href="assets/img/icons/apple-touch-icon.png" />
  <!-- Google Fonts: Plus Jakarta Sans (chuẩn tiếng Việt) -->
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet" />
  <!-- Bootstrap 5.3 CDN -->
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" />
  <!-- Font Awesome 6 -->
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" />
  <!-- Base & Modal Stylesheet -->
  <link rel="stylesheet" href="assets/css/style.css?v=4.2" />
  <!-- AI Chatbot Stylesheet -->
  <link rel="stylesheet" href="assets/css/ai_chat.css?v=3.1" />
  <!-- Modern Dashboard Stylesheet -->
  <link rel="stylesheet" href="assets/css/uth-modern.css?v=2.5" />
  <!-- Compact Student Layout Override -->
  <link rel="stylesheet" href="assets/css/uth-compact.css?v=1.0" />
  <script>
    function applyUtcTheme(theme) {
      var isDark = (theme === 'dark');
      document.documentElement.setAttribute('data-theme', theme);
      document.documentElement.setAttribute('data-bs-theme', theme);
      if (document.body) {
        document.body.setAttribute('data-theme', theme);
        document.body.setAttribute('data-bs-theme', theme);
      }
      try { localStorage.setItem('utc_theme', theme); } catch (e) {}

      var cbs = document.querySelectorAll('.utc-theme-switch-checkbox, #themeSwitchCheckbox');
      cbs.forEach(function(cb) {
        cb.checked = isDark;
      });

      var icons = document.querySelectorAll('#iconThemeToggle, .icon-theme-toggle');
      icons.forEach(function(icon) {
        if (isDark) {
          icon.className = 'fa-solid fa-sun text-warning';
          if (icon.parentElement) icon.parentElement.setAttribute('title', 'Chuyển sang Giao diện Sáng (Light Mode)');
        } else {
          icon.className = 'fa-regular fa-moon';
          if (icon.parentElement) icon.parentElement.setAttribute('title', 'Chuyển sang Giao diện Tối (Dark Mode)');
        }
      });
    }

    function toggleUtcTheme(forcedTheme) {
      var current = document.documentElement.getAttribute('data-theme') || 'light';
      var next = (typeof forcedTheme === 'string') ? forcedTheme : (current === 'dark' ? 'light' : 'dark');
      applyUtcTheme(next);
    }

    function openIncidentsModal() {
      var modalEl = document.getElementById('modalIncidentsDetail');
      if (modalEl && window.bootstrap && bootstrap.Modal) {
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
      }
    }

    function openMaintenancesModal() {
      var modalEl = document.getElementById('modalMaintenancesDetail');
      if (modalEl && window.bootstrap && bootstrap.Modal) {
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
      }
    }

    function openIncidentReportModal() {
      var modalEl = document.getElementById('modalUserReport');
      if (modalEl && window.bootstrap && bootstrap.Modal) {
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
      }
    }

    function openNotificationsModal() {
      var modalEl = document.getElementById('modalNotificationsCenter');
      if (modalEl && window.bootstrap && bootstrap.Modal) {
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
      }
    }

    function openMyReportsModal() {
      var modalEl = document.getElementById('modalMyReports');
      if (modalEl && window.bootstrap && bootstrap.Modal) {
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
      }
    }

    function openDownloadAppModal() {
      var modalEl = document.getElementById('modalDownloadApp');
      if (modalEl && window.bootstrap && bootstrap.Modal) {
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
      }
    }

    (function() {
      var saved = 'light';
      try { saved = localStorage.getItem('utc_theme') || 'light'; } catch (e) {}
      document.documentElement.setAttribute('data-theme', saved);
      document.documentElement.setAttribute('data-bs-theme', saved);
      document.addEventListener('DOMContentLoaded', function() {
        applyUtcTheme(saved);
      });
    })();
  </script>
</head>

<body>

  <!-- Mobile Sidebar Backdrop -->
  <div id="uthSidebarBackdrop" class="uth-sidebar-backdrop" aria-hidden="true"></div>

  <!-- Modern Flash / Welcome Toast -->
  <?php if ($flash): ?>
    <div id="uthFlashToast" class="uth-toast-stack" role="status" aria-live="polite">
      <div class="uth-toast-card">
        <div class="uth-toast-icon">
          <i class="fa-solid <?= $flash['type'] === 'success' ? 'fa-circle-check' : 'fa-circle-info' ?>"></i>
        </div>
        <div class="uth-toast-content"><?= $flash['message'] ?></div>
        <button type="button" class="uth-toast-close" aria-label="Đóng thông báo"
          onclick="document.getElementById('uthFlashToast')?.remove()">
          <i class="fa-solid fa-xmark"></i>
        </button>
      </div>
    </div>
  <?php endif; ?>

  <div class="uth-app-shell">

    <!-- ══════════════════════════════════════════════════════════
       FIXED LEFT SIDEBAR (260px Desktop / Slide-over Drawer Mobile)
    ══════════════════════════════════════════════════════════ -->
    <aside id="uthSidebar" class="uth-sidebar" aria-label="Điều hướng chính">
      <div class="uth-sidebar-header">
        <a href="index.php" class="uth-sidebar-brand">
          <div class="uth-brand-wordmark-wrap">
            <img src="assets/img/uth-status-logo.svg?v=2" alt="UTH STATUS" class="uth-logo-light" />
            <img src="assets/img/uth-status-logo-dark.svg?v=2" alt="UTH STATUS" class="uth-logo-dark" />
            <span class="visually-hidden">UTH STATUS</span>
            <div class="uth-sidebar-brand-sub">Đại học GTVT (UTH)</div>
          </div>
        </a>
        <button type="button" id="btnCloseSidebar" class="uth-sidebar-close-btn" aria-label="Đóng menu">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <line x1="18" y1="6" x2="6" y2="18"></line>
            <line x1="6" y1="6" x2="18" y2="18"></line>
          </svg>
        </button>
      </div>

      <!-- 7 System Feature Modules (Lucide-style thin line icons) -->
      <nav class="uth-sidebar-nav" aria-label="6 phân hệ hệ thống">
        <div class="uth-nav-section-label">Hệ thống giám sát</div>

        <button type="button" class="uth-nav-item active" data-feature-id="realtime-monitoring"
          onclick="handleSidebarFeature('realtime-monitoring', this)">
          <span class="uth-nav-item-left">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
              <path d="M22 12h-4l-3 9L9 3l-3 9H2"></path>
            </svg>
            <span>Trạng thái tức thời</span>
          </span>
          <span id="sidebarBadge-realtime-monitoring" class="uth-nav-dot"></span>
        </button>

        <?php if ($adminRole === 'admin'): ?>
        <button type="button" class="uth-nav-item" data-feature-id="uptime-history"
          onclick="handleSidebarFeature('uptime-history', this)">
          <span class="uth-nav-item-left">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
              <path d="M3 3v18h18"></path>
              <path d="m19 9-5 5-4-4-3 3"></path>
            </svg>
            <span>Lịch sử &amp; Độ ổn định</span>
          </span>
          <span id="sidebarBadge-uptime-history" class="uth-nav-badge is-emerald"><?= $avgUptime ?>%</span>
        </button>
        <?php endif; ?>

        <button type="button" class="uth-nav-item" data-feature-id="scheduled-maintenance"
          onclick="handleSidebarFeature('scheduled-maintenance', this)">
          <span class="uth-nav-item-left">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
              <rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect>
              <line x1="16" y1="2" x2="16" y2="6"></line>
              <line x1="8" y1="2" x2="8" y2="6"></line>
              <line x1="3" y1="10" x2="21" y2="10"></line>
              <path d="m9 16 2 2 4-4"></path>
            </svg>
            <span>Lịch bảo trì</span>
          </span>
          <span id="sidebarBadge-scheduled-maintenance" class="uth-nav-badge <?= $effectiveMaintenanceCount > 0 ? 'is-warning' : 'd-none' ?>"><?= $effectiveMaintenanceCount ?></span>
        </button>

        <button type="button" class="uth-nav-item" data-feature-id="automated-alerts"
          onclick="handleSidebarFeature('automated-alerts', this)">
          <span class="uth-nav-item-left">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
              <path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"></path>
              <path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"></path>
            </svg>
            <span>Nhận thông báo</span>
          </span>
        </button>

        <button type="button" class="uth-nav-item" data-feature-id="user-reporting"
          onclick="handleSidebarFeature('user-reporting', this)">
          <span class="uth-nav-item-left">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
              <path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"></path>
              <line x1="12" y1="9" x2="12" y2="13"></line>
              <line x1="12" y1="17" x2="12.01" y2="17"></line>
            </svg>
            <span>Báo cáo sự cố</span>
          </span>
        </button>

        <button type="button" class="uth-nav-item" data-feature-id="my-reports"
          onclick="handleSidebarFeature('my-reports', this)">
          <span class="uth-nav-item-left">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
              <path d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2"></path>
              <rect x="9" y="3" width="6" height="4" rx="1"></rect>
              <path d="M9 12h6"></path>
              <path d="M9 16h4"></path>
            </svg>
            <span>Báo cáo đã gửi</span>
          </span>
          <span id="sidebarBadge-my-reports" class="uth-nav-badge d-none">0</span>
        </button>

        <button type="button" class="uth-nav-item" data-feature-id="download-app"
          onclick="handleSidebarFeature('download-app', this)">
          <span class="uth-nav-item-left">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
              <rect x="5" y="2" width="14" height="20" rx="2" ry="2"></rect>
              <line x1="12" y1="18" x2="12.01" y2="18"></line>
            </svg>
            <span>Tải ứng dụng</span>
          </span>
          <span class="uth-nav-badge">Di động</span>
        </button>

        <?php if ($adminRole === 'admin'): ?>
        <button type="button" class="uth-nav-item" data-feature-id="admin-commander"
          onclick="handleSidebarFeature('admin-commander', this)">
          <span class="uth-nav-item-left">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
              <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path>
            </svg>
            <span>Chỉ huy sự cố</span>
          </span>
          <span id="sidebarBadge-admin-commander" class="uth-nav-badge <?= $effectiveActiveIncidentsCount > 0 ? 'is-danger' : 'd-none' ?>"><?= $effectiveActiveIncidentsCount ?></span>
        </button>
        <?php endif; ?>
      </nav>

      <?php if ($adminRole === 'admin'): ?>
      <!-- Shortcuts: Khu vực Quản trị -->
      <div class="uth-sidebar-links">
        <a href="admin/index.php" class="uth-sidebar-link-mini">
          <i class="fa-solid fa-gauge-high text-success"></i>
          <span>Khu vực Quản trị</span>
        </a>
      </div>
      <?php endif; ?>

      <!-- Footer Sidebar: User Info & Logout -->
      <div class="uth-sidebar-footer">
        <div class="uth-user-profile">
          <div class="uth-user-avatar" title="<?= htmlspecialchars($adminName) ?>">
            <?= htmlspecialchars($userInitials) ?>
          </div>
          <div class="uth-user-meta">
            <div class="uth-user-name"><?= htmlspecialchars($adminName) ?></div>
            <div class="uth-user-role"><?= htmlspecialchars($userRoleLabel) ?></div>
          </div>
        </div>
        <a href="admin/logout.php" class="uth-logout-btn" title="Đăng xuất khỏi hệ thống" aria-label="Đăng xuất">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path>
            <polyline points="16 17 21 12 16 7"></polyline>
            <line x1="21" y1="12" x2="9" y2="12"></line>
          </svg>
        </a>
      </div>
    </aside>

    <!-- ══════════════════════════════════════════════════════════
       MAIN CONTENT COLUMN
    ══════════════════════════════════════════════════════════ -->
    <div class="uth-main-wrap">

      <!-- TOP HEADER BAR (64px) -->
      <header class="uth-topbar">
        <div class="uth-topbar-left">
          <button type="button" id="btnMobileSidebar" class="uth-mobile-menu-btn" aria-label="Mở menu điều hướng">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <line x1="3" y1="12" x2="21" y2="12"></line>
              <line x1="3" y1="6" x2="21" y2="6"></line>
              <line x1="3" y1="18" x2="21" y2="18"></line>
            </svg>
          </button>

          <div class="uth-search-box">
            <span class="uth-search-icon" aria-hidden="true">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="11" cy="11" r="8"></circle>
                <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
              </svg>
            </span>
            <input type="search" id="serviceSearchInput" class="uth-search-input"
              placeholder="Tìm kiếm dịch vụ, phân hệ..." autocomplete="off" aria-label="Tìm kiếm dịch vụ" />
            <button type="button" id="btnClearSearch" class="uth-search-clear" aria-label="Xóa từ khóa tìm kiếm">
              <i class="fa-solid fa-xmark"></i>
            </button>
          </div>
        </div>

        <div class="uth-topbar-right">
          <!-- Auto-refresh countdown pill -->
          <div class="uth-refresh-pill" title="Tự động cập nhật dữ liệu mỗi 30 giây">
            <span class="uth-refresh-dot"></span>
            <span class="uth-refresh-text">Làm mới sau</span>
            <span><strong id="statCountdown">30</strong>s</span>
          </div>

          <!-- Light / Dark Theme Toggle -->
          <button type="button" id="btnThemeToggle" class="uth-icon-btn" onclick="toggleUtcTheme()"
            title="Chuyển đổi giao diện Sáng / Tối" aria-label="Chuyển đổi Sáng / Tối">
            <i id="iconThemeToggle" class="fa-regular fa-moon"></i>
          </button>

          <!-- Tải ứng dụng Android & iOS Quick Button (chỉ hiện trên mobile/tablet vì desktop đã có ở sidebar) -->
          <button type="button" id="btnNavDownloadApp" class="btn btn-sm btn-outline-teal fw-700 d-inline-flex d-lg-none align-items-center gap-1 rounded-pill px-2 px-sm-3"
                  title="Tải ứng dụng Android &amp; iOS" aria-label="Tải ứng dụng di động">
            <i class="fa-solid fa-mobile-screen-button"></i>
            <span class="d-none d-sm-inline">Tải ứng dụng</span>
          </button>

          <!-- Notification Bell -->
          <button type="button" id="btnNavBell" class="uth-icon-btn" title="Trung tâm thông báo" aria-label="Trung tâm thông báo">
            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
              <path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"></path>
              <path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"></path>
            </svg>
            <span id="navBellBadge" class="uth-bell-badge <?= $totalAlerts > 0 ? '' : 'd-none' ?>"><?= $totalAlerts ?></span>
          </button>

          <!-- Online Avatar Dropdown -->
          <div class="dropdown">
            <button type="button" class="uth-topbar-avatar-wrap" data-bs-toggle="dropdown" aria-expanded="false"
              title="<?= htmlspecialchars($adminName) ?> • Trực tuyến">
              <?= htmlspecialchars($userInitials) ?>
              <span class="uth-avatar-online-dot"></span>
            </button>
            <ul class="dropdown-menu dropdown-menu-end shadow border-0 py-2 mt-2" style="border-radius:14px; min-width: 230px;">
              <li class="px-3 py-2 border-bottom mb-1">
                <div class="fw-700 text-dark"><?= htmlspecialchars($adminName) ?></div>
                <div class="small text-muted"><?= htmlspecialchars($userRoleLabel) ?></div>
              </li>
              <?php if ($adminRole === 'admin'): ?>
                <li>
                  <a class="dropdown-item py-2 fw-600 text-success" href="admin/index.php">
                    <i class="fa-solid fa-gauge-high me-2"></i>Khu vực Quản trị
                  </a>
                </li>
              <?php endif; ?>
              <li>
                <button type="button" class="dropdown-item py-2" onclick="openNotificationsModal()">
                  <i class="fa-regular fa-bell me-2 text-primary"></i>Trung tâm thông báo
                </button>
              </li>
              <li>
                <button type="button" class="dropdown-item py-2" onclick="openChangePasswordModal()">
                  <i class="fa-solid fa-key me-2 text-secondary"></i>Đổi mật khẩu
                </button>
              </li>
              <li><hr class="dropdown-divider my-1" /></li>
              <li>
                <a class="dropdown-item py-2 text-danger fw-600" href="admin/logout.php">
                  <i class="fa-solid fa-right-from-bracket me-2"></i>Đăng xuất
                </a>
              </li>
            </ul>
          </div>
        </div>
      </header>

      <!-- MAIN WORKSPACE -->
      <main class="uth-workspace">
        <!-- Mobile / App Download Banner (hiện trên điện thoại Android & iOS) -->
        <div id="uthPwaInstallBar" class="uth-pwa-banner d-none" role="region" aria-label="Tải ứng dụng UTH STATUS Android và iOS">
          <div class="d-flex align-items-center gap-2 min-w-0">
            <img src="assets/img/icons/icon-192.png" alt="UTH STATUS" class="uth-pwa-banner-icon" />
            <div class="min-w-0">
              <div class="uth-pwa-banner-title">Tải ứng dụng UTH STATUS (Android &amp; iOS)</div>
              <div id="uthPwaBannerSub" class="uth-pwa-banner-sub">Cài APK Android hoặc mở toàn màn hình trên iPhone</div>
            </div>
          </div>
          <div class="d-flex align-items-center gap-2 flex-shrink-0">
            <button type="button" id="btnPwaInstallNow" class="btn btn-sm btn-teal px-3">Tải ứng dụng</button>
            <button type="button" id="btnPwaInstallDismiss" class="btn btn-sm btn-outline-secondary" aria-label="Đóng gợi ý tải ứng dụng">
              <i class="fa-solid fa-xmark"></i>
            </button>
          </div>
        </div>

        <?php if (!empty($siteLockState['locked']) && $adminRole === 'admin'): ?>
          <div class="alert alert-warning d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3 shadow-sm" role="alert">
            <div>
              <i class="fa-solid fa-lock me-2 text-danger"></i>
              <strong>Chế độ khóa bảo trì đang bật:</strong> Đường dẫn công khai hiện đang hiển thị trang bảo trì cho sinh viên và khách truy cập.
            </div>
            <a href="admin/index.php#tab-maintenances" class="btn btn-sm btn-danger fw-600">Quản lý Khóa Bảo Trì</a>
          </div>
        <?php endif; ?>

        <!-- Live System Overall Status Strip -->
        <div class="uth-status-header-strip">
          <div id="statGeneralMsg" class="uth-status-live-pill <?= $overallStatus === 'operational' ? 'green-ok' : 'red-alert' ?>">
            <span class="uth-refresh-dot" style="<?= $overallStatus === 'operational' ? '' : 'background:#dc2626' ?>"></span>
            <span id="statGeneralMsgText"><?= htmlspecialchars($overallMessage) ?></span>
          </div>
          <div class="uth-status-meta-inline">
            <span>Tổng: <strong id="statTotalServices"><?= $totalServices ?></strong></span>
            <span>Hoạt động: <strong id="statOperationalCount"><?= $operationalCount ?></strong></span>
            <span>Gián đoạn: <strong id="statOutageCount" class="<?= $troubledServicesCount > 0 ? 'text-danger' : '' ?>"><?= $troubledServicesCount ?></strong></span>
            <span class="d-none">Sự cố: <strong id="statActiveIncidents"><?= $effectiveActiveIncidentsCount ?></strong></span>
            <span class="d-none">Sắp bảo trì: <strong id="statUpcomingMaint"><?= $scheduledMaintCount ?></strong></span>
            <span class="d-none">Đang bảo trì: <strong id="statInProgressMaint"><?= $inProgressMaintCount ?></strong></span>
            <span>Cập nhật: <strong id="statUpdatedTime"><?= date('H:i') ?></strong></span>
          </div>
        </div>

        <!-- ROW 1: 4 BENTO KPI CARDS -->
        <section class="uth-kpi-grid" aria-label="Chỉ số tổng quan hệ thống">
          <!-- KPI 1: Dịch vụ hoạt động + Dual Ring SVG -->
          <div class="uth-kpi-card is-clickable" role="button" tabindex="0" onclick="openRealtimeMonitoringModal()">
            <div class="uth-kpi-services-body">
              <div>
                <div id="donutRatio" class="uth-kpi-number"><?= $operationalCount ?>/<?= $totalServices ?></div>
                <div class="uth-kpi-label">Dịch vụ hoạt động</div>
                <div class="uth-kpi-sub">Giám sát 24/7 theo thời gian thực</div>
              </div>
              <div class="uth-dual-donut" aria-hidden="true">
                <svg viewBox="0 0 100 100">
                  <circle class="uth-donut-outer-track" cx="50" cy="50" r="42" />
                  <circle id="donutOuterPath" class="uth-donut-outer-val" cx="50" cy="50" r="42"
                    stroke-dasharray="<?= $outerCircumference ?>" stroke-dashoffset="<?= $outerDashOffset ?>" />
                  <circle class="uth-donut-inner-track" cx="50" cy="50" r="32" />
                  <circle id="donutValuePath" class="uth-donut-inner-val" cx="50" cy="50" r="32"
                    stroke-dasharray="<?= $innerCircumference ?>" stroke-dashoffset="<?= $innerDashOffset ?>" />
                </svg>
              </div>
            </div>
          </div>

          <!-- KPI 2: Uptime 90 ngày + Emerald SVG Sparkline -->
          <div class="uth-kpi-card is-clickable" role="button" tabindex="0" onclick="openUptimeHistoryModal()">
            <div>
              <div id="statAvgUptime" class="uth-kpi-number"><?= $avgUptime ?>%</div>
              <div class="uth-kpi-label">Độ ổn định 90 ngày</div>
            </div>
            <div class="uth-sparkline-wrap" aria-hidden="true">
              <svg id="uptimeSparklineSvg" viewBox="0 0 220 44" preserveAspectRatio="none">
                <defs>
                  <linearGradient id="uthSparkGrad" x1="0" y1="0" x2="0" y2="1">
                    <stop offset="0%" stop-color="#0F6E66" stop-opacity="0.16" />
                    <stop offset="100%" stop-color="#0F6E66" stop-opacity="0.0" />
                  </linearGradient>
                </defs>
                <path id="uptimeSparkArea" d="M0,18 L20,16 L40,14 L60,15 L80,12 L100,13 L120,10 L140,11 L160,9 L180,10 L200,8 L220,7 L220,44 L0,44 Z" fill="url(#uthSparkGrad)" />
                <path id="uptimeSparkLine" d="M0,18 L20,16 L40,14 L60,15 L80,12 L100,13 L120,10 L140,11 L160,9 L180,10 L200,8 L220,7" fill="none" stroke="#0F6E66" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
              </svg>
            </div>
          </div>

          <!-- KPI 3: Sự cố đang xử lý (chỉ tô đỏ khi > 0) -->
          <div id="cardIncidentAction" class="uth-kpi-card kpi-incident is-clickable<?= $effectiveActiveIncidentsCount > 0 ? ' has-alert' : '' ?>" role="button" tabindex="0">
            <div class="uth-kpi-top-row">
              <div>
                <div id="metricIncidentsCount" class="uth-kpi-number"><?= $effectiveActiveIncidentsCount ?></div>
                <div class="uth-kpi-label">Sự cố đang xử lý</div>
              </div>
              <div class="uth-kpi-icon-badge" aria-hidden="true">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round">
                  <path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"></path>
                  <line x1="12" y1="9" x2="12" y2="13"></line>
                  <line x1="12" y1="17" x2="12.01" y2="17"></line>
                </svg>
              </div>
            </div>
            <div class="uth-kpi-cta">
              <span>Xem chi tiết sự cố</span>
              <i class="fa-solid fa-arrow-right"></i>
            </div>
          </div>

          <!-- KPI 4: Bảo trì trong tuần (chỉ tô vàng khi > 0) -->
          <div id="cardMaintenanceAction" class="uth-kpi-card kpi-maintenance is-clickable<?= $effectiveMaintenanceCount > 0 ? ' has-alert' : '' ?>" role="button" tabindex="0">
            <div class="uth-kpi-top-row">
              <div>
                <div id="metricMaintenancesCount" class="uth-kpi-number"><?= $effectiveMaintenanceCount ?></div>
                <div class="uth-kpi-label">Bảo trì trong tuần</div>
              </div>
              <div class="uth-kpi-icon-badge" aria-hidden="true">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round">
                  <rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect>
                  <line x1="16" y1="2" x2="16" y2="6"></line>
                  <line x1="8" y1="2" x2="8" y2="6"></line>
                  <line x1="3" y1="10" x2="21" y2="10"></line>
                </svg>
              </div>
            </div>
            <div class="uth-kpi-cta">
              <span>Xem lịch bảo trì</span>
              <i class="fa-solid fa-arrow-right"></i>
            </div>
          </div>
        </section>

        <!-- ROW 2: ASYMMETRIC CONTENT GRID (1.85fr Left / 1fr Right) -->
        <section class="uth-content-grid" aria-label="Chi tiết trạng thái và lịch tháng">

          <!-- Left Column: Trạng thái dịch vụ trực tiếp -->
          <div class="uth-panel-card">
            <div class="uth-panel-header">
              <div>
                <h2 class="uth-panel-title">
                  <span>Trạng thái dịch vụ trực tiếp</span>
                </h2>
                <div class="uth-panel-subtitle">Nhấp vào từng dịch vụ để xem chi tiết và thông tin hoạt động</div>
              </div>
              <span id="liveServicesCountBadge" class="uth-status-pill is-operational">
                <?= $totalServices ?> dịch vụ
              </span>
            </div>

            <div id="liveServicesList" class="uth-services-list">
              <?php foreach ($initialServices as $svc):
                $st = $svc['status'] ?? 'operational';
                if (in_array($st, ['major_outage', 'partial_outage'], true)) {
                    $pillCls = 'is-outage';
                    $pillText = 'Đang gặp sự cố';
                } elseif ($st === 'maintenance') {
                    $pillCls = 'is-maintenance';
                    $pillText = 'Đang bảo trì';
                } elseif ($st === 'degraded') {
                    $pillCls = 'is-degraded';
                    $pillText = 'Hiệu năng giảm';
                } else {
                    $pillCls = 'is-operational';
                    $pillText = 'Hoạt động';
                }
                $svcDesc = trim((string) ($svc['description'] ?? ''));
                if ($svcDesc === '') {
                    $svcDesc = 'Dịch vụ CNTT trực thuộc Trường ĐH Giao thông Vận tải TP.HCM';
                }
                $svcUptime = number_format((float) ($svc['uptime_90d'] ?? 100.0), 1);
              ?>
                <div class="uth-service-card" role="button" tabindex="0" onclick="openServiceDetailModal(<?= (int) $svc['id'] ?>)">
                  <div class="uth-service-card-top">
                    <div class="uth-service-name-line">
                      <span class="uth-service-mini-icon">
                        <i class="fa-solid <?= htmlspecialchars($svc['icon'] ?: 'fa-server') ?>"></i>
                      </span>
                      <div class="uth-service-name"><?= htmlspecialchars($svc['name']) ?></div>
                    </div>
                    <span class="uth-status-pill <?= $pillCls ?>"><?= $pillText ?></span>
                  </div>
                  <p class="uth-service-desc"><?= htmlspecialchars($svcDesc) ?></p>
                  <div class="uth-service-card-foot">
                    <span class="uth-service-group-tag"><?= htmlspecialchars($svc['group_name'] ?: 'Hệ thống chung') ?></span>
                    <span class="uth-service-uptime-meta">
                      Ổn định <strong><?= $svcUptime ?>%</strong>
                      <i class="fa-solid fa-chevron-right ms-1" style="font-size: 0.65rem; opacity: 0.65;"></i>
                    </span>
                  </div>
                </div>
              <?php endforeach; ?>
            </div>
          </div>

          <!-- Right Column: Lịch Tháng -->
          <div class="uth-panel-card">
            <div class="uth-panel-header">
              <h2 id="calMonthLabel" class="uth-panel-title">Lịch Tháng <?= date('n Y') ?></h2>
              <div class="uth-calendar-nav">
                <button type="button" id="calPrevMonth" class="uth-cal-btn" aria-label="Tháng trước">
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                    <polyline points="15 18 9 12 15 6"></polyline>
                  </svg>
                </button>
                <button type="button" id="calNextMonth" class="uth-cal-btn" aria-label="Tháng sau">
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                    <polyline points="9 18 15 12 9 6"></polyline>
                  </svg>
                </button>
              </div>
            </div>

            <div class="uth-calendar-body">
              <table class="uth-calendar-table">
                <thead>
                  <tr>
                    <th>CN</th>
                    <th>T2</th>
                    <th>T3</th>
                    <th>T4</th>
                    <th>T5</th>
                    <th>T6</th>
                    <th>T7</th>
                  </tr>
                </thead>
                <tbody id="calTableBody">
                  <!-- Rendered via JavaScript -->
                </tbody>
              </table>

              <div class="uth-calendar-legend">
                <div class="uth-legend-items">
                  <span><span class="cal-dot cal-dot-incident me-1"></span>Sự cố</span>
                  <span><span class="cal-dot cal-dot-maint me-1"></span>Bảo trì</span>
                </div>
                <span>Nhấp vào ngày để xem</span>
              </div>
            </div>
          </div>

        </section>

        <!-- Kênh Thông Báo Từ Bộ Phận CNTT Nhà Trường -->
        <section id="itChannelFeedSection" class="uth-panel-card mt-3 d-none" aria-label="Thông báo từ Bộ phận CNTT">
          <div class="uth-panel-header">
            <div>
              <h2 class="uth-panel-title">
                <i class="fa-solid fa-tower-broadcast text-success me-2"></i><span>Thông báo từ Bộ phận CNTT</span>
              </h2>
              <div class="uth-panel-subtitle">Bản tin tiếp nhận trực tiếp từ Trung tâm CNTT Đại học GTVT TP.HCM</div>
            </div>
            <span id="itChannelCountBadge" class="uth-status-pill is-operational">0 bản tin</span>
          </div>
          <div id="itChannelFeedList" class="d-flex flex-column gap-2"></div>
        </section>

      </main>

      <!-- FOOTER -->
      <footer class="uth-footer">
        <div>
          <strong>UTH STATUS</strong> &bull; Trung tâm CNTT – Trường Đại học Giao thông Vận tải (UTH)
        </div>
        <?php if ($adminRole === 'admin'): ?>
        <div class="d-flex align-items-center gap-3">
          <a href="admin/index.php">
            <i class="fa-solid fa-shield-halved me-1"></i>Khu vực Quản trị
          </a>
        </div>
        <?php endif; ?>
      </footer>

    </div>
  </div>

  <!-- Mobile Bottom Navigation Bar (< 992px) -->
  <nav id="uthMobileBottomNav" class="uth-mobile-bottom-nav d-lg-none" aria-label="Điều hướng ứng dụng di động">
    <button type="button" class="uth-bottom-nav-item active" data-mobile-nav="status" onclick="handleMobileNavAction('status', this)">
      <i class="fa-solid fa-signal"></i>
      <span>Trạng thái</span>
    </button>
    <button type="button" class="uth-bottom-nav-item" data-mobile-nav="maintenance" onclick="handleMobileNavAction('maintenance', this)">
      <i class="fa-regular fa-calendar-check"></i>
      <span>Bảo trì</span>
    </button>
    <button type="button" class="uth-bottom-nav-item is-cta" data-mobile-nav="report" onclick="handleMobileNavAction('report', this)">
      <span class="uth-bottom-cta-pill">
        <i class="fa-solid fa-triangle-exclamation"></i>
      </span>
      <span>Báo sự cố</span>
    </button>
    <button type="button" class="uth-bottom-nav-item" data-mobile-nav="alerts" onclick="handleMobileNavAction('alerts', this)">
      <i class="fa-regular fa-bell"></i>
      <span>Thông báo</span>
    </button>
    <button type="button" class="uth-bottom-nav-item" data-mobile-nav="ai" onclick="handleMobileNavAction('ai', this)">
      <i class="fa-solid fa-robot"></i>
      <span>Trợ lý UTH</span>
    </button>
  </nav>

  <!-- ══════════════════════════════════════════════════════════
     MODALS (CLICK ON ANY FEATURE TO SHOW DETAIL)
  ══════════════════════════════════════════════════════════════ -->

  <!-- 1. Modal: Chi tiết Dịch Vụ & 90 ngày Uptime (Datadog / Statuspage Style - Stacked Modal Support) -->
  <div class="modal fade" id="modalServiceDetail" tabindex="-1" aria-labelledby="svcModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
      <div class="modal-content utc-modal modal-uptime-pro shadow-lg">
        <div class="modal-header py-3 px-4 d-flex align-items-center justify-content-between border-bottom">
          <div class="d-flex align-items-center gap-3">
            <div id="svcModalIconBox" class="svc-icon-avatar">
              <i class="fa-solid fa-server fs-5 text-teal"></i>
            </div>
            <div>
              <div class="d-flex align-items-center gap-2 flex-wrap">
                <h5 id="svcModalTitle" class="modal-title fw-700 mb-0 text-dark">Chi tiết Dịch vụ</h5>
                <span id="svcModalStatusBadge"></span>
              </div>
              <div id="svcModalGroupSub" class="small text-muted mt-1">
                <!-- Group name & ID code populated dynamically -->
              </div>
            </div>
          </div>
          <div class="d-flex align-items-center gap-2">
            <button type="button" class="btn btn-sm btn-outline-secondary d-inline-flex align-items-center gap-1 rounded-pill px-3 py-1-5" id="btnBackToRealtime" data-bs-dismiss="modal" title="Quay lại danh sách">
              <i class="fa-solid fa-arrow-left"></i>
              <span class="d-none d-sm-inline">Quay lại danh sách</span>
            </button>
            <button type="button" class="btn-close ms-1" data-bs-dismiss="modal" aria-label="Đóng"></button>
          </div>
        </div>
        <div id="svcModalBody" class="modal-body p-4">
          <!-- Dynamically populated -->
        </div>
        <div id="svcModalFooter" class="modal-footer py-2 px-4 bg-light border-top d-flex align-items-center justify-content-between">
          <!-- Quick actions footer populated dynamically -->
        </div>
      </div>
    </div>
  </div>

  <!-- 2. Modal: Chi tiết Sự Cố Đang Xử Lý -->
  <div class="modal fade" id="modalIncidentsDetail" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
      <div class="modal-content utc-modal">
        <div class="modal-header">
          <h5 class="modal-title fw-700 text-danger"><i class="fa-solid fa-triangle-exclamation me-2"></i>Sự cố Hệ thống
            & Tiến trình Xử lý</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <div id="incidentsModalList"></div>
        </div>
      </div>
    </div>
  </div>

  <!-- 3. Modal: Kế Hoạch Bảo Trì (Đồng bộ chuẩn Pro & Màu xanh web) -->
  <div class="modal fade" id="modalMaintenancesDetail" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
      <div class="modal-content utc-modal modal-maintenance-pro shadow-lg">
        <div class="modal-header py-3 px-4 d-flex align-items-center justify-content-between">
          <div class="d-flex align-items-center gap-3">
            <div class="realtime-header-icon-box" style="color: #d97706; border-color: #fde68a;">
              <i class="fa-solid fa-calendar-check fs-5"></i>
            </div>
            <div>
              <h5 class="modal-title mb-0 fw-700" style="color: var(--green-dark);">
                Kế Hoạch &amp; Lịch Trình Bảo Trì
              </h5>
              <div class="small text-muted mt-0-5">
                Lịch Nâng Cấp Kỹ Thuật Định Kỳ – Trung Tâm CNTT Đại Học Giao Thông Vận Tải
              </div>
            </div>
          </div>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
        </div>
        <div class="modal-body p-4">
          <!-- 3 Maintenance KPI Cards -->
          <div class="row g-3 mb-4" id="maintenanceKpiCards">
            <div class="col-4">
              <div class="stats-card-minimal h-100">
                <div class="d-flex align-items-center justify-content-between mb-2">
                  <span class="stats-card-label">Đang diễn ra</span>
                  <div class="stats-card-icon-box text-warning bg-warning-subtle-box"><i class="fa-solid fa-spinner fa-spin"></i></div>
                </div>
                <div id="maintKpiInProgress" class="stats-card-value text-warning">0</div>
                <div class="stats-card-meta"><i class="fa-solid fa-clock-rotate-left text-warning me-1"></i>Đang diễn ra</div>
              </div>
            </div>
            <div class="col-4">
              <div class="stats-card-minimal h-100">
                <div class="d-flex align-items-center justify-content-between mb-2">
                  <span class="stats-card-label">Kế hoạch sắp tới</span>
                  <div class="stats-card-icon-box text-teal bg-teal-subtle-box"><i class="fa-regular fa-calendar-clock"></i></div>
                </div>
                <div id="maintKpiUpcoming" class="stats-card-value text-teal">0</div>
                <div class="stats-card-meta"><i class="fa-solid fa-calendar-check text-teal me-1"></i>Đã xếp lịch</div>
              </div>
            </div>
            <div class="col-4">
              <div class="stats-card-minimal h-100">
                <div class="d-flex align-items-center justify-content-between mb-2">
                  <span class="stats-card-label">Lịch sử hoàn tất</span>
                  <div class="stats-card-icon-box text-success bg-success-subtle-box"><i class="fa-solid fa-circle-check"></i></div>
                </div>
                <div id="maintKpiCompleted" class="stats-card-value text-success">0</div>
                <div class="stats-card-meta"><i class="fa-solid fa-check-double text-success me-1"></i>Đúng tiến độ</div>
              </div>
            </div>
          </div>

          <!-- Filter Tabs & Title -->
          <div class="d-flex align-items-center justify-content-between mb-3 flex-wrap gap-2 pt-2 border-top">
            <h6 class="fw-700 text-dark mb-0 d-flex align-items-center gap-2">
              <i class="fa-solid fa-screwdriver-wrench text-teal"></i>
              <span>Danh Sách Cửa Sổ Bảo Trì &amp; Nâng Cấp Hệ Thống</span>
            </h6>
            <div id="maintenanceFilterTabs" class="d-flex gap-1"></div>
          </div>

          <div id="maintenancesModalList"></div>
        </div>
      </div>
    </div>
  </div>

  <!-- 4. Modal: Sự Kiện Ngày Trong Lịch -->
  <div class="modal fade" id="modalDayEvents" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content utc-modal">
        <div class="modal-header">
          <h5 id="dayEventsModalTitle" class="modal-title fw-700">Sự kiện ngày</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div id="dayEventsModalBody" class="modal-body"></div>
      </div>
    </div>
  </div>

  <!-- 6. Modal: Đăng ký Nhận Thông Báo -->
  <div class="modal fade" id="modalSubscribe" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content utc-modal">
        <div class="modal-header">
          <h5 class="modal-title fw-700"><i class="fa-regular fa-bell me-2" style="color:var(--teal-primary)"></i>Đăng ký tự động nhận thông báo</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <form id="formSubscribe">
          <div class="modal-body">
            <p id="subNote" class="small text-muted mb-3">Hệ thống sẽ gửi email xác nhận đăng ký tới hộp thư của bạn. Vui lòng mở email và nhấn nút "Xác nhận đăng ký" để hoàn tất.</p>
            <div class="mb-3">
              <label class="form-label small fw-600">Hình thức nhận thông báo:</label>
              <select id="subType" class="form-select">
                <option value="email">Hộp thư Email</option>
                <option value="slack">Kênh Slack</option>
              </select>
            </div>
            <div class="mb-3">
              <label class="form-label small fw-600" for="subEndpoint">Địa chỉ Email hoặc liên kết Slack:</label>
              <input type="text" id="subEndpoint"
                class="form-control<?= $currentUserEmail !== '' ? ' bg-body-secondary' : '' ?>"
                value="<?= htmlspecialchars($currentUserEmail, ENT_QUOTES, 'UTF-8') ?>"
                placeholder="vd: annv0123@ut.edu.vn"
                <?= $currentUserEmail !== '' ? 'readonly' : '' ?>
                required />
              <div id="subEndpointHint" class="form-text small text-muted mt-1">
                <?= $currentUserEmail !== ''
                  ? 'Mặc định sử dụng và cố định theo email tài khoản đang đăng nhập của bạn.'
                  : 'Nhập địa chỉ email của bạn để nhận thông báo tự động.' ?>
              </div>
            </div>
            <div id="subFeedback"></div>
          </div>
          <div class="modal-footer border-0">
            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Đóng</button>
            <button type="submit" id="btnSubmitSub" class="btn btn-primary"
              style="background-color:var(--teal-primary);border-color:var(--teal-primary)">Đăng ký ngay</button>
          </div>
        </form>
      </div>
    </div>
  </div>

  <!-- 7. Modal: Real-time Monitoring & Status (Giám sát toàn bộ dịch vụ - Đồng bộ màu xanh web) -->
  <div class="modal fade" id="modalRealtimeOverview" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
      <div class="modal-content utc-modal modal-realtime-pro shadow-lg">
        <div class="modal-header py-3 px-4 d-flex align-items-center justify-content-between">
          <div class="d-flex align-items-center gap-3">
            <div class="realtime-header-icon-box">
              <i class="fa-solid fa-heart-pulse fs-5"></i>
            </div>
            <div>
              <h5 class="modal-title mb-0">
                Giám Sát Trạng Thái Tức Thời
              </h5>
              <div class="small text-muted mt-0-5">
                Hệ Thống Dịch Vụ CNTT – Đại Học Giao Thông Vận Tải TP.HCM
              </div>
            </div>
          </div>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
        </div>
        <div class="modal-body p-4">
          <div class="realtime-matrix-banner d-flex align-items-center justify-content-between mb-4 flex-wrap gap-2">
            <div>
              <div class="fw-700 fs-6 text-dark d-flex align-items-center gap-2">
                <i class="fa-solid fa-network-wired text-teal"></i>
                <span>Ma trận trạng thái dịch vụ</span>
              </div>
              <div class="text-muted small mt-0-5">
                <i class="fa-solid fa-arrows-rotate me-1 text-teal"></i>Cập nhật tự động theo thời gian thực mỗi 30 giây
              </div>
            </div>
            <div id="realtimeFilterBadges" class="d-flex gap-2"></div>
          </div>
          <div id="realtimeServicesList" class="row g-3">
            <!-- Dynamically populated -->
          </div>
        </div>
      </div>
    </div>
  </div>

  <!-- 8. Modal: Uptime & Incident History (SLA / SLI Analytics - Đồng bộ màu xanh web) -->
  <div class="modal fade" id="modalUptimeHistory" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
      <div class="modal-content utc-modal modal-uptime-history-pro shadow-lg">
        <div class="modal-header py-3 px-4 d-flex align-items-center justify-content-between">
          <div class="d-flex align-items-center gap-3">
            <div class="realtime-header-icon-box" style="color: #2563eb; border-color: #bfdbfe;">
              <i class="fa-solid fa-chart-line fs-5"></i>
            </div>
            <div>
              <h5 class="modal-title mb-0 fw-700" style="color: var(--green-dark);">
                Lịch Sử Hoạt Động &amp; Sự Cố
              </h5>
              <div class="small text-muted mt-0-5">
                Thống Kê Độ Ổn Định 90 Ngày &amp; Lịch Sử Xử Lý Sự Cố Hệ Thống
              </div>
            </div>
          </div>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
        </div>
        <div class="modal-body p-4">
          <!-- 4 SLA KPI Cards -->
          <div class="row g-3 mb-4" id="uptimeKpiCards">
            <div class="col-6 col-md-3">
              <div class="stats-card-minimal h-100">
                <div class="d-flex align-items-center justify-content-between mb-2">
                  <span class="stats-card-label">Độ ổn định 90 ngày</span>
                  <div class="stats-card-icon-box text-success bg-success-subtle-box"><i class="fa-solid fa-shield-check"></i></div>
                </div>
                <div id="uptimeKpiSla" class="stats-card-value text-success">99.88%</div>
                <div class="stats-card-meta"><i class="fa-solid fa-circle-check text-success me-1"></i>Đạt chuẩn ổn định UTH</div>
              </div>
            </div>
            <div class="col-6 col-md-3">
              <div class="stats-card-minimal h-100">
                <div class="d-flex align-items-center justify-content-between mb-2">
                  <span class="stats-card-label">Sự cố 90 ngày</span>
                  <div class="stats-card-icon-box text-danger bg-danger-subtle-box"><i class="fa-solid fa-triangle-exclamation"></i></div>
                </div>
                <div id="uptimeTotalIncidents" class="stats-card-value text-danger">7</div>
                <div class="stats-card-meta">100% Đã giải quyết</div>
              </div>
            </div>
            <div class="col-6 col-md-3">
              <div class="stats-card-minimal h-100">
                <div class="d-flex align-items-center justify-content-between mb-2">
                  <span class="stats-card-label">Thời gian xử lý TB</span>
                  <div class="stats-card-icon-box text-primary bg-teal-subtle-box"><i class="fa-solid fa-stopwatch"></i></div>
                </div>
                <div id="uptimeKpiMttr" class="stats-card-value text-primary">58 phút</div>
                <div class="stats-card-meta"><i class="fa-solid fa-bolt text-warning me-1"></i>Dưới mục tiêu 2h</div>
              </div>
            </div>
            <div class="col-6 col-md-3">
              <div class="stats-card-minimal h-100">
                <div class="d-flex align-items-center justify-content-between mb-2">
                  <span class="stats-card-label">Khả dụng</span>
                  <div class="stats-card-icon-box text-teal bg-teal-subtle-box"><i class="fa-solid fa-server"></i></div>
                </div>
                <div id="uptimeKpiHours" class="stats-card-value text-teal">2,153h</div>
                <div class="stats-card-meta">Giám sát 24/7</div>
              </div>
            </div>
          </div>

          <!-- Filter Tabs & Timeline -->
          <div class="d-flex align-items-center justify-content-between mb-3 flex-wrap gap-2 pt-2 border-top">
            <h6 class="fw-700 text-dark mb-0 d-flex align-items-center gap-2">
              <i class="fa-solid fa-timeline text-teal"></i>
              <span>Nhật ký Sự cố &amp; Tiến trình Giải quyết</span>
            </h6>
            <div id="uptimeIncidentFilterTabs" class="d-flex gap-1"></div>
          </div>
          <div id="uptimeIncidentTimeline"></div>
        </div>
      </div>
    </div>
  </div>

  <!-- 9. Modal: Tiếp nhận báo cáo sự cố -->
  <div class="modal fade" id="modalUserReport" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
      <div class="modal-content utc-modal">
        <div class="modal-header">
          <h5 class="modal-title fw-700" style="color:#d97706">
            <i class="fa-solid fa-triangle-exclamation me-2"></i>Tiếp Nhận Báo Cáo Sự Cố
          </h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <form id="formUserReport">
          <?php $isStudentReportLocked = ($adminRole === 'student'); ?>
          <div class="modal-body p-4" id="repFields">
            <div class="alert alert-info py-2 small mb-3">
              <i class="fa-solid fa-circle-info me-1"></i>
              Nếu bạn phát hiện sự cố gián đoạn dịch vụ, hãy gửi thông tin mô tả bên dưới. Phía nhà trường sẽ
              tiếp nhận và tiến hành quy trình phân loại xử lý ngay.
              <?php if ($isStudentReportLocked): ?>
                <div class="mt-1 fw-600"><i class="fa-solid fa-lock me-1"></i>Họ tên, Email và Mã sinh viên đã được tự động điền và cố định theo tài khoản của bạn.</div>
              <?php endif; ?>
            </div>

            <div class="row g-3 mb-3">
              <div class="col-md-6">
                <label class="form-label small fw-600">Họ và tên người báo cáo <span
                    class="text-danger">*</span></label>
                <input type="text" id="repName"
                  class="form-control<?= $isStudentReportLocked ? ' bg-body-secondary' : '' ?>"
                  value="<?= $isStudentReportLocked ? htmlspecialchars($adminName, ENT_QUOTES, 'UTF-8') : '' ?>"
                  placeholder="Nguyễn Văn An"
                  <?= $isStudentReportLocked ? 'readonly' : '' ?> required />
              </div>
              <div class="col-md-6">
                <label class="form-label small fw-600">Email liên hệ nhận phản hồi <span
                    class="text-danger">*</span></label>
                <input type="email" id="repEmail"
                  class="form-control<?= $isStudentReportLocked ? ' bg-body-secondary' : '' ?>"
                  value="<?= $isStudentReportLocked ? htmlspecialchars($currentUserEmail, ENT_QUOTES, 'UTF-8') : '' ?>"
                  placeholder="vd: annv0123@ut.edu.vn"
                  <?= $isStudentReportLocked ? 'readonly' : '' ?> required />
              </div>
            </div>

            <div class="row g-3 mb-3">
              <div class="col-md-6">
                <label class="form-label small fw-600">Mã sinh viên / Cán bộ <span class="text-muted">(nếu có)</span></label>
                <input type="text" id="repStudentCode"
                  class="form-control<?= $isStudentReportLocked ? ' bg-body-secondary' : '' ?>"
                  value="<?= $isStudentReportLocked ? htmlspecialchars($currentUsername, ENT_QUOTES, 'UTF-8') : '' ?>"
                  placeholder="VD: 2251120123"
                  <?= $isStudentReportLocked ? 'readonly' : '' ?> />
              </div>
              <div class="col-md-6">
                <label class="form-label small fw-600">Mức độ ảnh hưởng dự kiến</label>
                <select id="repSeverity" class="form-select">
                  <option value="low">Thấp (Chậm nhẹ, không chặn thao tác)</option>
                  <option value="medium" selected>Trung bình (Một số tính năng bị gián đoạn)</option>
                  <option value="high">Cao (Không thể đăng nhập/nộp bài)</option>
                  <option value="critical">Nghiêm trọng (Toàn bộ dịch vụ sập hoàn toàn)</option>
                </select>
              </div>
            </div>

            <div class="row g-3 mb-3">
              <div class="col-md-6">
                <label class="form-label small fw-600">Dịch vụ bị ảnh hưởng</label>
                <select id="repServiceId" class="form-select">
                  <option value="">-- Chọn dịch vụ gặp lỗi --</option>
                  <!-- Populated from systemData.services -->
                </select>
              </div>
              <div class="col-md-6 d-none" id="repLocationGroup">
                <label class="form-label small fw-600">Vị trí / Phòng học bị mất Wi-Fi <span
                    class="text-danger">*</span></label>
                <input type="text" id="repLocation" class="form-control" placeholder="VD: Khu A7 - P302, Thư viện..." />
              </div>
            </div>

            <div class="mb-3">
              <label class="form-label small fw-600">Tiêu đề sự cố tóm tắt <span class="text-danger">*</span></label>
              <input type="text" id="repTitle" class="form-control"
                placeholder="Ví dụ: Không tải được danh sách thi trắc nghiệm trên LMS" required />
            </div>

            <div id="repSimilarAlertBox" class="mb-3 d-none" role="region" aria-live="polite" aria-label="Cảnh báo báo cáo sự cố tương tự"></div>

            <div class="mb-3">
              <label for="repDesc" class="form-label small fw-600">Mô tả chi tiết hiện tượng / Mã lỗi (nếu có) <span
                  class="text-danger">*</span></label>
              <textarea id="repDesc" class="form-control" rows="3"
                style="resize: none; overflow-y: hidden;"
                placeholder="Mô tả cụ thể thời điểm xảy ra lỗi, đường link và mã lỗi xuất hiện trên màn hình (có thể dán ảnh chụp Ctrl+V trực tiếp)..."
                required></textarea>
            </div>

            <div class="mb-2">
              <label for="repScreenshot" class="form-label small fw-600">Ảnh chụp màn hình lỗi <span class="text-muted fw-normal">(tùy chọn, tối đa 5 ảnh)</span></label>
              <input type="file" id="repScreenshot" class="form-control form-control-sm" accept="image/png,image/jpeg,image/webp,image/gif" multiple />
              <div class="form-text small text-muted">Có thể chọn cùng lúc nhiều ảnh (hoặc chọn thêm nhiều lần) hay nhấn <code>Ctrl+V</code> để dán ảnh chụp màn hình vào khung báo cáo (tối đa <strong>5 ảnh</strong>, mỗi ảnh ≤ 5MB).</div>
              <div id="repScreenshotPreviewWrap" class="mt-2 d-none border rounded p-2 bg-light">
                <div class="d-flex align-items-center justify-content-between mb-2">
                  <span class="small fw-600 text-success"><i class="fa-regular fa-images me-1"></i>Ảnh chụp màn hình đính kèm <span id="repScreenshotCountBadge" class="badge bg-success-subtle text-success border border-success-subtle ms-1">0/5</span></span>
                  <button type="button" id="btnRemoveRepScreenshot" class="btn btn-sm btn-outline-danger py-0 px-2" style="font-size:0.75rem;">Xóa tất cả</button>
                </div>
                <div id="repScreenshotPreviewGrid" class="row g-2"></div>
              </div>
            </div>

          </div>
          <div id="repFeedback" class="px-4" role="status" aria-atomic="true"></div>
          <div class="modal-footer border-0 justify-content-between flex-wrap gap-2">
            <button type="button" class="btn btn-outline-teal btn-sm fw-600" onclick="modals['modalUserReport']?.hide(); openMyReportsModal();">
              <i class="fa-solid fa-clipboard-list me-1"></i>Xem báo cáo đã gửi
            </button>
            <div class="d-flex gap-2 ms-auto">
              <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Đóng</button>
              <button type="submit" id="btnSubmitReport" class="btn btn-warning fw-600 text-dark">
                <i class="fa-solid fa-paper-plane me-1"></i>Gửi Báo Cáo Sự Cố
              </button>
            </div>
          </div>
        </form>
      </div>
    </div>
  </div>

  <!-- 9B. Modal: Trung tâm Thông Báo Sinh Viên -->
  <div class="modal fade" id="modalNotificationsCenter" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
      <div class="modal-content utc-modal">
        <div class="modal-header">
          <div>
            <h5 class="modal-title fw-700 mb-0">
              <i class="fa-regular fa-bell me-2" style="color:var(--teal-primary)"></i>Thông Báo Hệ Thống &amp; Phản Hồi
            </h5>
            <div class="small text-muted">Cập nhật sự cố đang xử lý, lịch bảo trì và phản hồi từ đội ngũ IT</div>
          </div>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
        </div>
        <div class="modal-body p-4">
          <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
            <span id="notifCenterSummary" class="small text-muted fw-600">Đang đồng bộ thông báo...</span>
            <div class="d-flex gap-2 flex-wrap">
              <button type="button" class="btn btn-sm btn-outline-secondary" onclick="markAllNotificationsRead()">
                <i class="fa-solid fa-check-double me-1"></i>Đánh dấu đã đọc
              </button>
            </div>
          </div>
          <div id="notificationsFeedList" class="d-flex flex-column gap-2"></div>
        </div>
      </div>
    </div>
  </div>

  <!-- 9C. Modal: Lịch Sử Báo Cáo Sự Cố Đã Gửi Của Sinh Viên -->
  <div class="modal fade" id="modalMyReports" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
      <div class="modal-content utc-modal">
        <div class="modal-header">
          <div>
            <h5 class="modal-title fw-700 mb-0">
              <i class="fa-solid fa-clipboard-list me-2" style="color:var(--teal-primary)"></i>Báo Cáo Sự Cố Đã Gửi Của Tôi
            </h5>
            <div class="small text-muted">Theo dõi tiến độ xử lý theo thứ tự tiếp nhận và ghi chú phản hồi từ Trung tâm CNTT</div>
          </div>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
        </div>
        <div class="modal-body p-4">
          <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
            <div class="btn-group btn-group-sm" role="group" aria-label="Lọc trạng thái báo cáo">
              <button type="button" class="btn btn-outline-teal active myrep-filter-btn" data-filter="all" onclick="setMyReportFilter('all', this)">Tất cả</button>
              <button type="button" class="btn btn-outline-teal myrep-filter-btn" data-filter="pending" onclick="setMyReportFilter('pending', this)">Chờ xử lý</button>
              <button type="button" class="btn btn-outline-teal myrep-filter-btn" data-filter="in_progress" onclick="setMyReportFilter('in_progress', this)">Đang xử lý</button>
              <button type="button" class="btn btn-outline-teal myrep-filter-btn" data-filter="resolved" onclick="setMyReportFilter('resolved', this)">Đã hoàn thành</button>
            </div>
            <div class="d-flex gap-2">
              <button type="button" class="btn btn-sm btn-outline-secondary" onclick="loadMyReports(true)">
                <i class="fa-solid fa-rotate-right me-1"></i>Làm mới
              </button>
              <button type="button" class="btn btn-sm btn-warning fw-600 text-dark" onclick="modals['modalMyReports']?.hide(); openUserReportingModal();">
                <i class="fa-solid fa-plus me-1"></i>Gửi báo cáo mới
              </button>
            </div>
          </div>
          <div id="myReportsSummaryRow" class="small text-muted mb-3"></div>
          <div id="myReportsContainer" class="d-flex flex-column gap-3"></div>
        </div>
      </div>
    </div>
  </div>

  <!-- 9D. Modal: Trung Tâm Tải Ứng Dụng Mobile (Android & iOS) -->
  <div class="modal fade" id="modalDownloadApp" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
      <div class="modal-content utc-modal">
        <div class="modal-header">
          <div>
            <h5 class="modal-title fw-700 mb-0">
              <i class="fa-solid fa-mobile-screen-button me-2" style="color:var(--teal-primary)"></i>Tải Ứng Dụng UTH STATUS (Android &amp; iOS)
            </h5>
            <div class="small text-muted">Sử dụng mượt mà trên cả điện thoại Android và iPhone / iPad</div>
          </div>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
        </div>
        <div class="modal-body p-4">
          <div class="row g-3">
            <div class="col-md-6">
              <div class="p-3 rounded-3 border h-100 d-flex flex-column justify-content-between">
                <div>
                  <div class="d-flex align-items-center gap-2 mb-2">
                    <i class="fa-brands fa-android fs-4 text-success"></i>
                    <h6 class="fw-700 mb-0">Android (Tệp cài đặt APK v3.2)</h6>
                  </div>
                  <p class="small text-muted mb-3">Cài đặt trực tiếp tệp APK gốc với lưu mật khẩu, thông báo CNTT, lịch sử báo sự cố &amp; Trợ lý AI.</p>
                </div>
                <div class="d-grid gap-2">
                  <a href="download_app.php?download=android" class="btn btn-teal btn-sm fw-700 py-2">
                    <i class="fa-solid fa-download me-1"></i>Tải tệp cài đặt Android (.apk)
                  </a>
                  <button type="button" id="btnModalPwaInstall" class="btn btn-outline-success btn-sm fw-600 d-none">
                    <i class="fa-solid fa-bolt me-1"></i>Cài nhanh từ trình duyệt
                  </button>
                </div>
              </div>
            </div>
            <div class="col-md-6">
              <div class="p-3 rounded-3 border h-100 d-flex flex-column justify-content-between">
                <div>
                  <div class="d-flex align-items-center gap-2 mb-2">
                    <i class="fa-brands fa-apple fs-4"></i>
                    <h6 class="fw-700 mb-0">iPhone / iPad (iOS)</h6>
                  </div>
                  <p class="small text-muted mb-2">Tải hồ sơ cài đặt nhanh hoặc mở bằng <strong>Safari</strong> &rarr; <strong>Chia sẻ</strong> &rarr; <strong>Thêm vào Màn hình chính</strong>.</p>
                </div>
                <div class="d-grid gap-2">
                  <a href="download_app.php?download=ios_profile" class="btn btn-dark btn-sm fw-700 py-2">
                    <i class="fa-brands fa-apple me-1"></i>Tải Hồ Sơ iOS (.mobileconfig)
                  </a>
                  <a href="download_app.php" class="btn btn-outline-secondary btn-sm fw-600">
                    <i class="fa-solid fa-book-open me-1"></i>Mở trang hướng dẫn chi tiết
                  </a>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>

  <!-- 9E. Modal: Đổi mật khẩu tài khoản sinh viên / người dùng -->
  <div class="modal fade" id="modalChangePassword" tabindex="-1" aria-labelledby="modalChangePasswordTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content utc-modal">
        <div class="modal-header">
          <div>
            <h5 class="modal-title fw-700 mb-0" id="modalChangePasswordTitle">
              <i class="fa-solid fa-key me-2"></i>Đổi mật khẩu tài khoản
            </h5>
            <div class="small text-muted">Cập nhật mật khẩu đăng nhập cho tài khoản <strong><?= htmlspecialchars($currentUsername ?: $adminName) ?></strong></div>
          </div>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
        </div>
        <form id="formChangePassword" autocomplete="off">
          <div class="modal-body p-4">
            <div id="cpFeedback" class="mb-3" role="status" aria-live="polite"></div>
            <div class="mb-3">
              <label for="cpCurrentPassword" class="form-label small fw-600">Mật khẩu hiện tại <span class="text-danger">*</span></label>
              <div class="input-group">
                <input type="password" id="cpCurrentPassword" name="current_password" class="form-control" placeholder="Nhập mật khẩu đang dùng" required />
                <button type="button" class="btn btn-outline-secondary" onclick="toggleCpVisibility('cpCurrentPassword', this)" aria-label="Hiện hoặc ẩn mật khẩu">
                  <i class="fa-regular fa-eye"></i>
                </button>
              </div>
            </div>
            <div class="mb-3">
              <label for="cpNewPassword" class="form-label small fw-600">Mật khẩu mới <span class="text-danger">*</span></label>
              <div class="input-group">
                <input type="password" id="cpNewPassword" name="new_password" class="form-control" placeholder="Tối thiểu 8 ký tự (VD: Uth@2026)" minlength="8" required />
                <button type="button" class="btn btn-outline-secondary" onclick="toggleCpVisibility('cpNewPassword', this)" aria-label="Hiện hoặc ẩn mật khẩu">
                  <i class="fa-regular fa-eye"></i>
                </button>
              </div>
              <div class="form-text small text-muted mt-1">Gồm tối thiểu 8 ký tự, chữ in hoa (A-Z), chữ in thường (a-z), chữ số (0-9), ký tự đặc biệt (@, #, $, !...) và không chứa khoảng trắng.</div>
            </div>
            <div class="mb-2">
              <label for="cpConfirmPassword" class="form-label small fw-600">Xác nhận mật khẩu mới <span class="text-danger">*</span></label>
              <div class="input-group">
                <input type="password" id="cpConfirmPassword" name="confirm_password" class="form-control" placeholder="Nhập lại mật khẩu mới" minlength="8" required />
                <button type="button" class="btn btn-outline-secondary" onclick="toggleCpVisibility('cpConfirmPassword', this)" aria-label="Hiện hoặc ẩn mật khẩu">
                  <i class="fa-regular fa-eye"></i>
                </button>
              </div>
            </div>
            <div class="form-text small text-muted">Sau khi đổi mật khẩu, hãy dùng mật khẩu mới cho lần đăng nhập tiếp theo.</div>
          </div>
          <div class="modal-footer border-0">
            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Đóng</button>
            <button type="submit" id="btnSubmitChangePassword" class="btn btn-teal fw-600">Lưu mật khẩu mới</button>
          </div>
        </form>
      </div>
    </div>
  </div>

  <!-- 10. Modal: Trung tâm chỉ huy sự cố -->
  <div class="modal fade" id="modalCommander" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
      <div class="modal-content utc-modal">
        <div class="modal-header">
          <h5 class="modal-title fw-700 text-danger">
            <i class="fa-solid fa-shield-halved me-2"></i>Trung Tâm Chỉ Huy Sự Cố
          </h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body p-4">
          <!-- Incident Workflow Roadmap -->
          <div class="mb-4">
            <div class="fw-700 text-dark mb-2">Quy Trình Xử Lý Sự Cố Chuẩn</div>
            <div class="d-flex align-items-center justify-content-between p-3 rounded bg-light border flex-wrap gap-2">
              <div class="text-center">
                <span class="badge bg-danger px-3 py-2 mb-1 d-inline-block">1. Đang điều tra</span>
                <div class="small fw-600">Điều tra sơ bộ</div>
              </div>
              <i class="fa-solid fa-arrow-right text-muted d-none d-sm-inline"></i>
              <div class="text-center">
                <span class="badge bg-warning text-dark px-3 py-2 mb-1 d-inline-block">2. Đã xác định</span>
                <div class="small fw-600">Xác định lỗi</div>
              </div>
              <i class="fa-solid fa-arrow-right text-muted d-none d-sm-inline"></i>
              <div class="text-center">
                <span class="badge bg-primary px-3 py-2 mb-1 d-inline-block">3. Đang theo dõi</span>
                <div class="small fw-600">Giám sát bản vá</div>
              </div>
              <i class="fa-solid fa-arrow-right text-muted d-none d-sm-inline"></i>
              <div class="text-center">
                <span class="badge bg-success px-3 py-2 mb-1 d-inline-block">4. Đã khắc phục</span>
                <div class="small fw-600">Hoàn tất xử lý</div>
              </div>
            </div>
          </div>

          <!-- Current Outage / Commander Alert -->
          <div id="commanderActiveAlertBox" class="mb-4"></div>

          <!-- Incident Postmortem Checklist -->
          <div class="p-3 rounded border mb-4">
            <div class="fw-700 mb-2 text-dark"><i class="fa-solid fa-file-shield me-2 text-primary"></i>Quy chuẩn Tổng kết Sau sự cố</div>
            <ul class="small text-muted mb-0 ps-3">
              <li><strong>Phát hiện &amp; Phân loại:</strong> Thời gian phát hiện và mức độ ảnh hưởng.
              </li>
              <li><strong>Phân tích Nguyên nhân Gốc rễ:</strong> Xác định mã nguồn, cơ sở dữ liệu hay hạ tầng mạng
                gây lỗi.</li>
              <li><strong>Biện pháp Khắc phục Triệt để:</strong> Các đầu việc ngăn ngừa tái diễn và bản vá hệ thống.</li>
            </ul>
          </div>

          <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
            <span class="small text-muted">Dành riêng cho cán bộ kỹ thuật và quản trị viên Trung tâm CNTT</span>
            <a href="admin/login.php" class="btn btn-danger fw-600">
              <i class="fa-solid fa-arrow-right-to-bracket me-1"></i>Vào Bảng Điều Khiển Quản Trị
            </a>
          </div>
        </div>
      </div>
    </div>
  </div>

  <!-- 7. Offcanvas: Sidebar Menu -->
  <div class="offcanvas offcanvas-start" tabindex="-1" id="offcanvasSidebar" aria-labelledby="offcanvasSidebarLabel">
    <div class="offcanvas-header border-bottom">
      <h5 class="offcanvas-title fw-800 text-danger" id="offcanvasSidebarLabel">UTH <span
          style="color:var(--teal-primary)">STATUS</span></h5>
      <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Đóng"></button>
    </div>
    <div class="offcanvas-body d-flex flex-direction-column justify-content-between">
      <ul class="nav nav-pills flex-column gap-2">
        <li class="nav-item">
          <a class="nav-link active" style="background-color:var(--teal-primary)" href="index.php"><i
              class="fa-solid fa-house me-2"></i>Trang chủ Tổng quan</a>
        </li>
        <li class="nav-item">
          <a class="nav-link text-dark" href="#" onclick="openIncidentsModal(); return false;"><i
              class="fa-solid fa-triangle-exclamation me-2 text-danger"></i>Sự cố Đang xử lý</a>
        </li>
        <li class="nav-item">
          <a class="nav-link text-dark" href="#" onclick="openMaintenancesModal(); return false;"><i
              class="fa-solid fa-screwdriver-wrench me-2 text-warning"></i>Kế hoạch Bảo trì</a>
        </li>
        <li class="nav-item">
          <a class="nav-link text-dark" href="#" onclick="openMyReportsModal(); return false;"><i
              class="fa-solid fa-clipboard-list me-2 text-success"></i>Báo cáo đã gửi</a>
        </li>
        <li class="nav-item">
          <a class="nav-link text-dark" href="download_app.php"><i
              class="fa-solid fa-mobile-screen-button me-2 text-primary"></i>Tải ứng dụng (Android &amp; iOS)</a>
        </li>
        <li class="nav-item">
          <a class="nav-link text-dark" href="#" onclick="openChangePasswordModal(); return false;"><i
              class="fa-solid fa-key me-2 text-secondary"></i>Đổi mật khẩu</a>
        </li>
        <?php if ($adminRole === 'admin'): ?>
        <li class="nav-item">
          <a class="nav-link text-dark" href="admin/index.php"><i class="fa-solid fa-gauge-high me-2 text-primary"></i>Trang Quản trị Hệ thống</a>
        </li>
        <?php endif; ?>
        <li class="nav-item">
          <a class="nav-link text-danger fw-600" href="admin/logout.php"><i class="fa-solid fa-right-from-bracket me-2"></i>Đăng xuất tài khoản</a>
        </li>
      </ul>
      <div class="text-muted small border-top pt-3">
        Phiên bản 2.0 &bull; Đại học GTVT (UTH)
      </div>
    </div>
  </div>

  <!-- Global App Config -->
  <script>
    window.CURRENT_USER_ROLE = '<?= htmlspecialchars($adminRole, ENT_QUOTES, 'UTF-8') ?>';
    window.CURRENT_USER_NAME = '<?= htmlspecialchars($adminName, ENT_QUOTES, 'UTF-8') ?>';
    window.UTH_CURRENT_USER = <?= json_encode([
        'name'     => $adminName,
        'username' => $currentUsername,
        'email'    => $currentUserEmail,
        'role'     => $adminRole,
    ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;
  </script>

  <!-- Bootstrap 5 Bundle JS -->
  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
  <!-- Application JS -->
  <script src="assets/js/app.js?v=5.4"></script>
  <!-- AI Assistant Chatbot JS -->
  <script src="assets/js/ai_chat.js?v=3.3"></script>
  <script>
    if ('serviceWorker' in navigator) {
      window.addEventListener('load', function () {
        navigator.serviceWorker.register('sw.js', { scope: './' }).catch(function () {});
      });
    }
  </script>
</body>

</html>