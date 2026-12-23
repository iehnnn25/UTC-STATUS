<?php
/**
 * UTH STATUS – Trung Tâm Tải Ứng Dụng Mobile (Android Native APK & iOS Web App Profile)
 * File: download_app.php
 */

declare(strict_types=1);
session_start();

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/maintenance_lock.php';
require_once __DIR__ . '/config/smtp_mailer.php';

try {
    $pdo = Database::getInstance();
    $siteLockState = getActiveMaintenanceLockState($pdo);
    if (!empty($siteLockState['locked']) && (($_SESSION['admin_role'] ?? '') !== 'admin')) {
        renderMaintenanceLockPage($siteLockState, '', 'admin/login.php?admin_access=1');
    }
} catch (Throwable $e) {
    error_log('[Download App Lock Check Error] ' . $e->getMessage());
}

$baseUrl = rtrim(detectAppBaseUrl(), '/');
$apkPath = __DIR__ . '/downloads/UTH-STATUS-native.apk';
$hasApk  = is_file($apkPath) && filesize($apkPath) > 0;
$apkSizeMb = $hasApk ? number_format(filesize($apkPath) / (1024 * 1024), 1) : null;

$action = strtolower(trim((string) ($_GET['download'] ?? '')));

if ($action === 'android') {
    if (!$hasApk) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'Tệp cài đặt Android APK hiện chưa sẵn sàng trên máy chủ. Vui lòng thử lại sau hoặc cài đặt trực tiếp từ trình duyệt Chrome (Thêm vào màn hình chính).';
        exit;
    }

    header('Content-Type: application/vnd.android.package-archive');
    header('Content-Disposition: attachment; filename="UTH-STATUS-v3.2.apk"');
    header('Content-Length: ' . filesize($apkPath));
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('X-Content-Type-Options: nosniff');
    readfile($apkPath);
    exit;
}

if ($action === 'ios_profile') {
    $iconPath = __DIR__ . '/assets/img/icons/apple-touch-icon.png';
    $iconB64  = (is_file($iconPath) && is_readable($iconPath))
        ? base64_encode((string) file_get_contents($iconPath))
        : '';

    $appUrl = htmlspecialchars($baseUrl . '/index.php', ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $iconXml = $iconB64 !== ''
        ? "\n      <key>Icon</key>\n      <data>{$iconB64}</data>"
        : '';

    $mobileConfig = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
  <key>PayloadContent</key>
  <array>
    <dict>
      <key>FullScreen</key>
      <true/>
      <key>IgnoreManifestScope</key>
      <false/>
      <key>IsRemovable</key>
      <true/>
      <key>Label</key>
      <string>UTH STATUS</string>
      <key>PayloadDescription</key>
      <string>Ứng dụng theo dõi trạng thái dịch vụ CNTT &amp; báo sự cố Đại học GTVT TP.HCM (UTH)</string>
      <key>PayloadDisplayName</key>
      <string>UTH STATUS</string>
      <key>PayloadIdentifier</key>
      <string>vn.edu.uth.status.webclip</string>
      <key>PayloadType</key>
      <string>com.apple.webClip.managed</string>
      <key>PayloadUUID</key>
      <string>7B5A2D6F-4E3A-4E6D-9B2A-112233445566</string>
      <key>PayloadVersion</key>
      <integer>1</integer>
      <key>Precomposed</key>
      <true/>
      <key>URL</key>
      <string>{$appUrl}</string>{$iconXml}
    </dict>
  </array>
  <key>PayloadDescription</key>
  <string>Cài đặt biểu tượng ứng dụng UTH STATUS lên màn hình chính iPhone / iPad</string>
  <key>PayloadDisplayName</key>
  <string>UTH STATUS (iOS App)</string>
  <key>PayloadIdentifier</key>
  <string>vn.edu.uth.status.profile</string>
  <key>PayloadOrganization</key>
  <string>Đại học Giao thông Vận tải TP.HCM (UTH)</string>
  <key>PayloadRemovalDisallowed</key>
  <false/>
  <key>PayloadType</key>
  <string>Configuration</string>
  <key>PayloadUUID</key>
  <string>9A4E11B2-77F0-4C5E-8E91-AABBCCDDEEFF</string>
  <key>PayloadVersion</key>
  <integer>1</integer>
</dict>
</plist>
XML;

    header('Content-Type: application/x-apple-aspen-config; charset=UTF-8');
    header('Content-Disposition: attachment; filename="UTH-STATUS-iOS.mobileconfig"');
    header('Content-Length: ' . strlen($mobileConfig));
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo $mobileConfig;
    exit;
}

header('Content-Type: text/html; charset=UTF-8');
$backUrl = isset($_SESSION['admin_id']) ? 'index.php' : 'admin/login.php';
$backLabel = isset($_SESSION['admin_id']) ? 'Quay lại Bảng trạng thái' : 'Quay lại Đăng nhập';
?>
<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover" />
  <title>Tải Ứng Dụng UTH STATUS (Android &amp; iOS)</title>
  <meta name="theme-color" content="#0F6E66" />
  <link rel="manifest" href="manifest.json" />
  <link rel="icon" type="image/x-icon" href="favicon.ico" />
  <link rel="apple-touch-icon" sizes="180x180" href="assets/img/icons/apple-touch-icon.png" />
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" />
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" />
  <style>
    :root { --uth-teal: #0F6E66; --uth-teal-dark: #0b5750; }
    body {
      min-height: 100vh;
      background: linear-gradient(145deg, #f0f9f8 0%, #f8fafc 60%, #eef2ff 100%);
      font-family: system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif;
      color: #0f172a;
    }
    .dl-shell { max-width: 960px; margin: 0 auto; padding: 24px 16px 48px; }
    .dl-hero {
      background: #ffffff;
      border: 1px solid rgba(15, 110, 102, 0.14);
      border-radius: 20px;
      padding: 24px;
      box-shadow: 0 12px 30px rgba(15, 23, 42, 0.06);
    }
    .dl-card {
      background: #ffffff;
      border: 1px solid #e2e8f0;
      border-radius: 18px;
      padding: 22px;
      height: 100%;
      box-shadow: 0 6px 20px rgba(15, 23, 42, 0.04);
      transition: transform 0.18s ease, border-color 0.18s ease;
    }
    .dl-card.is-recommended {
      border: 2px solid var(--uth-teal);
      box-shadow: 0 10px 26px rgba(15, 110, 102, 0.14);
    }
    .btn-uth { background: var(--uth-teal); color: #fff; border: 0; font-weight: 700; }
    .btn-uth:hover { background: var(--uth-teal-dark); color: #fff; }
  </style>
</head>
<body>
  <div class="dl-shell">
    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
      <div class="d-flex align-items-center gap-2">
        <a href="download_app.php" class="text-decoration-none d-inline-flex flex-column">
          <img src="assets/img/uth-status-logo.svg?v=2" alt="UTH STATUS" style="height:28px;width:auto;max-width:210px;display:block;object-fit:contain;" />
          <span class="small text-muted" style="font-size:0.75rem;">Đại học Giao thông Vận tải TP.HCM</span>
        </a>
      </div>
      <a href="<?= htmlspecialchars($backUrl) ?>" class="btn btn-sm btn-outline-secondary rounded-pill px-3 fw-semibold">
        <i class="fa-solid fa-arrow-left me-1"></i><?= htmlspecialchars($backLabel) ?>
      </a>
    </div>

    <div class="dl-hero mb-4">
      <div class="d-flex align-items-start justify-content-between flex-wrap gap-3">
        <div>
          <span class="badge bg-success-subtle text-success border border-success-subtle mb-2">Hỗ trợ Android &amp; iOS</span>
          <h1 class="h4 fw-bold mb-1">Tải &amp; Cài Đặt Ứng Dụng UTH STATUS Trên Điện Thoại</h1>
          <p class="text-muted small mb-0">
            Theo dõi trạng thái dịch vụ CNTT 24/7, nhận thông báo từ Bộ phận CNTT, gửi báo cáo sự cố kèm ảnh chụp và hỏi đáp với Trợ lý AI Agent ngay trên màn hình chính điện thoại.
          </p>
        </div>
        <div id="osDetectedPill" class="badge text-bg-light border px-3 py-2 align-self-center">
          <i class="fa-solid fa-mobile-screen-button me-1 text-success"></i>Đang nhận diện thiết bị...
        </div>
      </div>
    </div>

    <div class="row g-4">
      <!-- Android Card -->
      <div class="col-md-6">
        <div id="cardAndroid" class="dl-card d-flex flex-column justify-content-between">
          <div>
            <div class="d-flex align-items-center justify-content-between mb-3">
              <div class="d-flex align-items-center gap-2">
                <div>
                  <h2 class="h5 fw-bold mb-0">Android (APK Native)</h2>
                  <div class="small text-muted">Phiên bản 3.2 • Android 7.0+</div>
                </div>
              </div>
              <span id="badgeAndroidRec" class="badge bg-success d-none">Khuyên dùng cho máy bạn</span>
            </div>

            <p class="small text-muted mb-3">
              Ứng dụng Android gốc (Jetpack Compose) tích hợp lưu tài khoản &amp; mật khẩu tự động điền, xem báo cáo sự cố đã gửi, nhận tin Bộ phận CNTT và AI Agent.
            </p>

            <div class="d-grid gap-2 mb-3">
              <?php if ($hasApk): ?>
                <a href="download_app.php?download=android" class="btn btn-uth py-2 rounded-3">
                  <i class="fa-solid fa-download me-2"></i>Tải APK Android Native (<?= htmlspecialchars((string) $apkSizeMb) ?> MB)
                </a>
              <?php else: ?>
                <button type="button" class="btn btn-secondary py-2 rounded-3" disabled>APK đang cập nhật</button>
              <?php endif; ?>
              <button type="button" id="btnPagePwaInstall" class="btn btn-outline-success py-2 rounded-3 fw-semibold d-none">
                <i class="fa-solid fa-bolt me-1"></i>Cài nhanh Web App từ Chrome
              </button>
            </div>

            <ol class="small text-muted ps-3 mb-0">
              <li>Bấm <strong>Tải APK Android Native</strong> để tải file <code>UTH-STATUS-v3.2.apk</code>.</li>
              <li>Mở file vừa tải trong thông báo hoặc trình quản lý tệp.</li>
              <li>Chọn <strong>Cài đặt</strong> (bật cho phép nguồn tin cậy nếu máy hỏi).</li>
            </ol>
          </div>
        </div>
      </div>

      <!-- iOS Card -->
      <div class="col-md-6">
        <div id="cardIos" class="dl-card d-flex flex-column justify-content-between">
          <div>
            <div class="d-flex align-items-center justify-content-between mb-3">
              <div class="d-flex align-items-center gap-2">
                <div>
                  <h2 class="h5 fw-bold mb-0">iPhone / iPad (iOS)</h2>
                  <div class="small text-muted">WebClip App toàn màn hình • iOS 14+</div>
                </div>
              </div>
              <span id="badgeIosRec" class="badge bg-primary d-none">Khuyên dùng cho máy bạn</span>
            </div>

            <p class="small text-muted mb-3">
              Chạy độc lập toàn màn hình trên iPhone/iPad với biểu tượng UTH STATUS ngoài Màn hình chính (không cần TestFlight hay App Store).
            </p>

            <div class="d-grid gap-2 mb-3">
              <a href="download_app.php?download=ios_profile" class="btn btn-dark py-2 rounded-3 fw-bold">
                <i class="fa-brands fa-apple me-2"></i>Tải Hồ Sơ Cài App iOS (.mobileconfig)
              </a>
            </div>

            <div class="p-3 rounded-3 bg-light border small mb-2">
              <div class="fw-bold mb-1">Cách cài trực tiếp trên Safari (nhanh 10 giây):</div>
              <ol class="ps-3 mb-0 text-muted">
                <li>Mở trang <strong>UTH STATUS</strong> bằng trình duyệt <strong>Safari</strong>.</li>
                <li>Nhấn biểu tượng <strong>Chia sẻ</strong> <i class="fa-solid fa-arrow-up-from-bracket"></i> ở thanh dưới cùng.</li>
                <li>Chọn <strong>Thêm vào Màn hình chính (Add to Home Screen)</strong> &rarr; nhấn <strong>Thêm</strong>.</li>
              </ol>
            </div>
            <div class="text-muted" style="font-size:0.78rem;">
              Nếu tải file <code>.mobileconfig</code>: vào <strong>Cài đặt &rarr; Đã tải về hồ sơ &rarr; Cài đặt</strong>.
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>

  <script>
    (function () {
      var ua = navigator.userAgent || '';
      var isAndroid = /Android/i.test(ua);
      var isIos = /iPhone|iPad|iPod/i.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
      var pill = document.getElementById('osDetectedPill');
      if (isAndroid) {
        document.getElementById('cardAndroid')?.classList.add('is-recommended');
        document.getElementById('badgeAndroidRec')?.classList.remove('d-none');
        if (pill) pill.innerHTML = '<i class="fa-brands fa-android me-1 text-success"></i>Thiết bị Android — Sẵn sàng tải APK';
      } else if (isIos) {
        document.getElementById('cardIos')?.classList.add('is-recommended');
        document.getElementById('badgeIosRec')?.classList.remove('d-none');
        if (pill) pill.innerHTML = '<i class="fa-brands fa-apple me-1"></i>Thiết bị iPhone/iPad (iOS)';
      } else {
        if (pill) pill.innerHTML = '<i class="fa-solid fa-laptop me-1 text-secondary"></i>Trình duyệt Máy tính';
      }

      var deferredPrompt = null;
      var pwaBtn = document.getElementById('btnPagePwaInstall');
      window.addEventListener('beforeinstallprompt', function (e) {
        e.preventDefault();
        deferredPrompt = e;
        pwaBtn?.classList.remove('d-none');
      });
      pwaBtn?.addEventListener('click', async function () {
        if (!deferredPrompt) return;
        deferredPrompt.prompt();
        try { await deferredPrompt.userChoice; } catch (err) {}
        deferredPrompt = null;
        pwaBtn.classList.add('d-none');
      });
    })();
  </script>
</body>
</html>
