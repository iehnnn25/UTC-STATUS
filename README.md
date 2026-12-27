# UTH STATUS – TRANG TRẠNG THÁI DỊCH VỤ THEO THỜI GIAN THỰC
### Trung tâm Ứng dụng CNTT – Trường Đại học Giao thông Vận tải TP.HCM (UTH)

Hệ thống theo dõi trạng thái hoạt động theo thời gian thực (Status Page) của toàn bộ các dịch vụ công nghệ thông tin trong trường: Email sinh viên, LMS (Moodle), Cổng thông tin sinh viên, Đăng ký học phần, Học phí trực tuyến, Wi-Fi eduroam, Thư viện số, Website trường, Microsoft Teams.

- **Trang xem nhanh công khai (không cần đăng nhập):** [https://www.uthstatus.id.vn/status.php](https://www.uthstatus.id.vn/status.php)
- **Website chính thức:** [https://www.uthstatus.id.vn](https://www.uthstatus.id.vn) *(tên miền gốc `uthstatus.id.vn` chuyển hướng 301 sang `www`)*
- **Tên miền dự phòng (Railway):** [https://uth.up.railway.app](https://uth.up.railway.app)
- **Healthcheck container:** `/health.php` (`{"status":"ok","service":"uth-status"}`)
- **Kiểm thử tự động:** **120/120 PASS** (`1,153 assertions`, 0 lỗi, 26 bộ Unit & Feature)

---

## 1. CÔNG NGHỆ SỬ DỤNG
- **Frontend Web:** HTML5, CSS3 (Teal-Pearl Theme, hỗ trợ Light Mode & Dark Mode), Bootstrap 5.3, FontAwesome 6, Chart.js, PWA (`manifest.json`, `sw.js`, `offline.html`).
- **Backend:** PHP 8.2+ thuần (`strict_types=1`), PDO Prepared Statements chống SQL Injection, CSRF Token, Session Security, Anti-brute force, chữ ký HMAC-SHA256 cho thao tác xác nhận AI Agent, phân quyền RBAC 3 vai trò (`student`, `it_staff`, `admin`).
- **Cơ sở dữ liệu:** MySQL / MariaDB (`utf8mb4_unicode_ci`).
- **Email Production:** **Resend HTTPS API** gửi từ tên miền đã xác minh `UTH STATUS <thongbao@uthstatus.id.vn>` (dự phòng theo thứ tự `resend` → `http_relay` → `smtp` → `log`).
- **Trợ lý thông minh (`Trợ lý UTH`):** Google Gemini Function Calling (**`gemini-3.5-flash-lite`** → **`gemini-3.8-flash`** → fallback **`gemini-2.5-flash` / `gemini-2.5-pro`**) kết hợp động cơ hội thoại nội bộ **`smart_offline`**.
- **Ứng dụng Di động:** Android Native Jetpack Compose (`android-native/`) và iOS WebClip (`.mobileconfig`) qua trang tải ứng dụng `download_app.php`.

---

## 2. TÀI KHOẢN MẶC ĐỊNH (MÔI TRƯỜNG KIỂM THỬ)
| Vai trò | Tên đăng nhập | Mật khẩu mặc định | Quyền hạn |
| :--- | :--- | :--- | :--- |
| **Quản trị viên (`admin`)** | `admin` | `Admin@123` | Toàn quyền trên `admin/index.php`: Quản lý Dịch vụ/Nhóm, Sự cố & Bảo trì (tự động chuyển trạng thái theo lịch), Hàng đợi báo cáo FIFO & **Phản hồi nhanh**, Kênh Phòng ban IT, **Quản lý tài khoản** (bấm trực tiếp badge vai trò để phân quyền, menu bánh răng `⚙` gom Cấp MK / Khóa / Xóa) & Yêu cầu cấp lại mật khẩu, Khóa bảo trì tổng HTTP 503, Cấu hình `Trợ lý UTH`, Nhật ký Audit. |
| **Phòng ban IT (`it_staff`)** | `phongit` | `PhongIT@123` | Đăng nhập thẳng vào Cổng Phòng ban IT (`it_notify.php`, miễn khóa bảo trì 503): gửi thông báo Sự cố/Bảo trì/Khôi phục **và tự động công bố ngay lên trang Sinh viên (bỏ bước chờ Admin duyệt)**; xem lịch sử đã gửi & bấm **Tiếp nhận / Giải quyết** đồng bộ 2 chiều sang Admin và Sinh viên. |
| **Sinh viên (`student`)** | `sinhvien` | `SinhVien@123` | Xem nhanh không cần đăng nhập tại `status.php` hoặc đăng nhập vào `index.php` để theo dõi 9 dịch vụ, độ ổn định 90 ngày, **ETA & hướng dẫn xử lý tạm**, **cảnh báo điểm nóng Wi-Fi theo phòng học**, gửi báo cáo sự cố kèm tối đa 5 ảnh hoặc bấm **`Tôi cũng gặp lỗi này (+1)`** tránh trùng hàng đợi FIFO, theo dõi *Báo cáo đã gửi* (gồm báo cáo *Báo cùng*), nhận phản hồi nhanh, đăng ký email thông báo (double opt-in), tự đổi mật khẩu và trò chuyện với `Trợ lý UTH`. |

> Đổi toàn bộ mật khẩu mẫu trước khi vận hành chính thức và không dùng thông tin mặc định trên môi trường công khai.

---

## 3. CẤU TRÚC THƯ MỤC CHÍNH
```text
UTC-STATUS/
├── admin/                      # Xác thực & Bảng điều khiển Quản trị
│   ├── index.php               # Dashboard Admin (CRUD, FIFO, Phản hồi nhanh, IT Channel, AI, Logs)
│   ├── login.php               # Trang đăng nhập hợp nhất Teal-Pearl, Đăng ký SV (OTP), Quên MK (OTP + nhờ Quản trị viên)
│   ├── links.php               # Trang tổng hợp liên kết vận hành (nội bộ staff/admin)
│   └── logout.php              # Đăng xuất an toàn
├── api/                        # RESTful JSON API Endpoints
│   ├── status.php              # Trạng thái tổng quan, dịch vụ (ETA/workaround, crowd_signal) & sự kiện lịch tháng
│   ├── public_status.php       # API công khai CHỈ ĐỌC (không cần đăng nhập, không rò rỉ PII)
│   ├── incidents.php           # Danh sách sự cố (kèm ETA & hướng dẫn tạm) & dòng thời gian cập nhật
│   ├── maintenances.php        # Lịch bảo trì sắp tới / đang diễn ra / đã hoàn tất
│   ├── uptime.php              # Tỉ lệ Uptime & lịch sử 90 ngày từng dịch vụ
│   ├── check_similar_reports.php # Phát hiện sự cố chính thức & báo cáo FIFO tương tự trước khi gửi
│   ├── join_incident_report.php  # API "Tôi cũng gặp lỗi này (+1)" (gộp người bị ảnh hưởng, idempotent)
│   ├── report_incident.php     # Tiếp nhận báo cáo sự cố (tự gộp trùng, rate limit 429, khóa định danh SV, 1–5 ảnh)
│   ├── my_reports.php          # Báo cáo đã gửi của SV (gồm báo cáo Báo cùng) & Trung tâm thông báo
│   ├── incident_queue.php      # Hàng đợi FIFO, số người ảnh hưởng & gửi email hàng loạt khi Phản hồi/Giải quyết
│   ├── it_channel.php          # API Kênh tin Phòng ban IT (tự động công bố ngay, chống trùng external_ref)
│   ├── subscribe.php           # Đăng ký nhận thông báo (cố định email tài khoản, double opt-in qua email)
│   ├── change_password.php     # Tự đổi mật khẩu (áp dụng chính sách mật khẩu mạnh 6 điều kiện)
│   ├── ai_chat.php             # API Trợ lý UTH (Gemini 3.5 Flash-Lite / 3.8 Flash + Function Calling)
│   ├── health_check.php        # Bộ quét HTTP/Latency cho các dịch vụ (thủ công Admin)
│   ├── health_check_runner.php # Bộ quét HTTP/HTTPS + dự phòng TCP Port Check (443/80)
│   ├── health_check_cron.php   # Endpoint Cron định kỳ (CRON_TOKEN, ngưỡng lỗi >= 2 lần liên tiếp)
│   ├── mobile_auth.php         # Auth/OTP/Bearer token cho ứng dụng di động
│   └── mobile_admin.php        # Quản trị từ ứng dụng di động
├── assets/
│   ├── css/                    # style.css (v4.2), admin.css (v3.5), uth-modern.css (v2.5), uth-compact.css (v1.0), ai_chat.css (v3.1)
│   ├── img/                    # Logo chính thức UTH STATUS (light/dark SVG), uth-campus.jpg, uth-email-avatar.png
│   └── js/                     # app.js (v5.4), admin.js (v2.2), ai_chat.js (v3.3)
├── config/
│   ├── database.php            # PDO Singleton, auto-seed, getClientIpAddress() sau reverse proxy
│   ├── password_policy.php     # Chính sách mật khẩu mạnh 6 điều kiện (validateStrongPassword)
│   ├── incident_media.php      # Kiểm duyệt, mã hóa & giải mã 1–5 ảnh chụp màn hình báo cáo
│   ├── incident_dedup.php      # Phát hiện trùng không dấu, gộp người ảnh hưởng (+1), rate limit & crowd signals
│   ├── incident_meta.php       # Metadata sự cố: ETA (expected_resolved_at) & hướng dẫn xử lý tạm (workaround_note)
│   ├── ai_config.php           # Cấu hình Gemini 3.5 Flash-Lite / 3.8 Flash & động cơ hội thoại nội bộ
│   ├── ai_agent.php            # Tool Execution, RBAC & HMAC Confirmation Cards cho Trợ lý UTH
│   ├── ai_settings.json        # Thiết lập mặc định Trợ lý UTH
│   ├── smtp_mailer.php         # Bộ gửi email đa transport (Resend -> Relay -> SMTP -> Log)
│   ├── mailer.php              # Email kích hoạt / hoàn tất đăng ký nhận thông báo
│   ├── it_channel.php          # Đồng bộ 2 chiều Phòng ban IT <-> Admin
│   ├── maintenance_lock.php    # Khóa bảo trì toàn cổng HTTP 503
│   ├── auth_otp.php            # OTP 6 số (5 phút, tối đa 5 lần sai, cooldown 60s)
│   ├── student_email.php       # Kiểm tra & gợi ý cấu trúc email sinh viên @ut.edu.vn
│   ├── account_expiry.php      # Tự động dọn tài khoản sinh viên hết hạn (6 năm)
│   ├── service_status.php      # Tính toán Uptime/SLA 90 ngày hợp nhất & tự động đồng bộ vòng đời lịch bảo trì
│   ├── login_rate_limit.php    # Chống dò mật khẩu (khóa 5 phút sau 5 lần sai)
│   └── mobile_auth.php         # Quản lý Bearer token SHA-256
├── tests/                      # Bộ kiểm thử tự động (Unit & Feature) — 120/120 PASS
├── status.php                  # Trang xem trực tiếp trạng thái 9 dịch vụ công khai (không cần đăng nhập)
├── index.php                   # Cổng trạng thái dành cho Sinh viên
├── it_notify.php               # Cổng Báo Tin Phòng Ban IT (2 cột đồng bộ 2 chiều)
├── download_app.php            # Trang tải ứng dụng Android APK & hồ sơ iOS WebClip
├── verify.php                  # Trang xác nhận hoàn tất đăng ký nhận thông báo qua nút trong email
├── unsubscribe.php             # Trang hủy đăng ký nhận thông báo
└── health.php                  # Healthcheck container Railway
```

---

## 4. CÁC TÍNH NĂNG NỔI BẬT ĐÃ HOÀN THIỆN

### Xác thực, OTP & Chính sách mật khẩu
- **Đăng nhập trực tiếp** bằng Email/MSSV và mật khẩu (không bắt nhập OTP khi đăng nhập). Ghi nhớ Email/MSSV ở trình duyệt (`localStorage`), **không lưu mật khẩu thô**.
- **Đăng ký SV & Quên mật khẩu** xác thực mã OTP 6 chữ số gửi qua **Resend HTTPS API** từ `UTH STATUS <thongbao@uthstatus.id.vn>`. Email sinh viên chuẩn hóa theo cấu trúc `<tên><chữ cái đầu họ đệm><4 số cuối MSSV>@ut.edu.vn`.
- **Quên mật khẩu dự phòng:** Có khung *"Không vào được Email nhận OTP? Nhờ Quản trị viên cấp lại mật khẩu"* — khi bấm mở sẽ tự động cuộn mượt xuống hiển thị trọn bộ form.
- **Chính sách mật khẩu mạnh (`config/password_policy.php`)** áp dụng đồng bộ ở Đăng ký, Quên mật khẩu, Đổi mật khẩu và Mobile API kèm **checklist trực quan 2 cột**:
  1. Từ **8 đến 128 ký tự**
  2. Có ít nhất 1 **chữ in hoa (`A-Z`)**
  3. Có ít nhất 1 **chữ in thường (`a-z`)**
  4. Có ít nhất 1 **chữ số (`0-9`)**
  5. Có ít nhất 1 **ký tự đặc biệt (`@#$!...`)**
  6. **Không chứa khoảng trắng**
- **Tự động hết hạn tài khoản sinh viên** sau 6 năm kể từ ngày tạo.

### Báo cáo sự cố FIFO & Phản hồi nhanh của Quản trị viên
- **Khóa định danh sinh viên:** Khi sinh viên mở biểu mẫu *Tiếp Nhận Báo Cáo Sự Cố*, 3 ô **Họ và tên**, **Email liên hệ** và **Mã sinh viên** tự điền sẵn, đặt `readonly` và được backend (`api/report_incident.php`) ép đối chiếu lại từ bảng `users`.
- **Ô mô tả tự động giãn theo dòng (`#repDesc`):** Đã bỏ tay cầm kéo dãn (`resize: none; overflow-y: hidden;`), tự tăng/giảm chiều cao theo đúng số dòng khi nhập/dán văn bản.
- **Đính kèm nhiều ảnh chụp màn hình (tối đa 5 ảnh):** Hỗ trợ chọn nhiều ảnh cùng lúc (`multiple`), chọn thêm nhiều đợt hoặc dán `Ctrl+V` nhiều lần; xem trước dạng lưới, xóa từng ảnh hoặc xóa tất cả; hiển thị đầy đủ ở *Báo cáo đã gửi* (SV) và *Chi tiết báo cáo FIFO* (Admin).
- **Phản hồi nhanh (Admin):** Nút **`Phản hồi nhanh`** mở `#modalQuickReplyFifo` với 4 mẫu câu trả lời sẵn (lỗi trình duyệt/cache, Wi-Fi thiết bị, đăng nhập, nhờ gửi ảnh lỗi) — gửi email phản hồi và cập nhật trong *Báo cáo đã gửi* cho **người báo gốc + toàn bộ người cùng báo (`+1`)** mà không cần công bố sự cố toàn hệ thống.
- **Chống trùng lặp, gộp báo cáo & "Tôi cũng gặp lỗi này (+1)" (`config/incident_dedup.php`):**
  - Bảng **`incident_report_supporters`** (tổng **20 bảng MySQL**) với ràng buộc `UNIQUE(report_id, supporter_email)` và `ON DELETE CASCADE`.
  - Khi chọn dịch vụ hoặc gõ tiêu đề (hỗ trợ tiếng Việt có/không dấu), form tự động gọi `api/check_similar_reports.php` cảnh báo sự cố chính thức hoặc báo cáo FIFO tương tự kèm nút **`Tôi cũng gặp lỗi này (+1)`**.
  - Gộp trùng có **phân biệt phòng / tòa nhà** (`areIncidentLocationsCompatible()`): không gộp nhầm 2 sự cố Wi-Fi khác phòng (vd `Phòng A7.204` ≠ `Phòng B2.105`); áp dụng đồng nhất cho cả form báo cáo lẫn **Trợ lý UTH (`create_incident_report`)** — tự gộp (`similarity >= 0.45`, cùng dịch vụ trong 24h) và chặn spam quá 3 báo cáo *mới khác nhau* / 5 phút / email (`HTTP 429`).
  - Trang *Báo cáo đã gửi* của SV hiển thị cả báo cáo *Báo cùng*; bảng FIFO Admin giữ 1 dòng duy nhất kèm badge **`X người ảnh hưởng (+Y)`**, bảng danh sách người báo cùng trong modal chi tiết, xuất Excel có cột `Số Người Ảnh Hưởng` và tự gửi email hàng loạt khi hoàn thành / phản hồi nhanh.

### Trải nghiệm Sinh viên, Trang Công Khai & Giám sát TCP Dự phòng
- **Trang công khai không cần đăng nhập (`status.php` & `api/public_status.php`):** Nút **`Xem trực tiếp 9 dịch vụ →`** đặt ngay trên `admin/login.php`; tự làm mới 30 giây, hỗ trợ Sáng/Tối, **không rò rỉ email/MSSV**. (`index.php` và `api/status.php` vẫn giữ nguyên bắt đăng nhập bảo mật.)
- **Giao diện Sinh viên tinh gọn (`assets/css/uth-compact.css?v=1.0`, `app.js?v=5.4`):** Hiển thị 8/9 dịch vụ ngay màn đầu `1440×900` (mô tả 1 dòng), lược nút `Tải ứng dụng` trùng ở topbar desktop, nhãn sidebar gọn 1 dòng (`Nhận thông báo`), 4 thẻ KPI trung tính chỉ tô đỏ/vàng khi có sự cố/bảo trì (`has-alert` > 0), lịch tháng chấm màu + số nhỏ kèm tooltip (không cắt chữ & **không bị nút `Trợ lý UTH` che ngày 25–26**).
- **Dự kiến khắc phục (ETA) & Hướng dẫn xử lý tạm (`config/incident_meta.php`):** Cột `expected_resolved_at` và `workaround_note` trên bảng `incidents`, nhập/sửa tại Admin và hiển thị trực tiếp trên `status.php` + cổng Sinh viên.
- **Chống *"xanh giả"* & Điểm nóng Wi-Fi theo khu vực:** Thẻ dịch vụ tự cảnh báo **`Đang có X phản ánh trong 60 phút qua`** khi có `>= 3` người phản ánh/bấm `+1` dù trạng thái chính thức chưa đổi, kèm chip tòa/phòng học bị báo nhiều nhất.
- **TCP Port Check dự phòng, Cron Endpoint & Chống SSRF:** `api/health_check_runner.php` xác thực chặt `check_url` qua `validateHealthCheckUrl()` (chặn `localhost`, `*.local`, `*.internal`, IP loopback/nội bộ/reserved và ghim IP công khai bằng `CURLOPT_RESOLVE` chống DNS rebinding), đồng thời tự thử bắt tay TCP cổng `443`/`80` bằng `fsockopen()` khi HTTP trả `403`/`405` (chặn bot) hoặc timeout. Endpoint `api/health_check_cron.php` khóa mặc định bằng `CRON_TOKEN` (`HTTP 503` khi chưa cấu hình), chỉ tự đổi sang trạng thái lỗi khi thất bại `>= 2` lần liên tiếp.
- **Ẩn danh người báo & Việt hóa email công bố (`config/notifier.php`, `assets/js/admin.js?v=2.2`):** Khi Admin duyệt báo cáo sự cố của sinh viên A để công bố cho toàn trường, hệ thống **không chèn tên sinh viên A** (chỉ giữ `Vị trí:` nếu có), tự lọc sạch `Người báo:` ở cả Email/Slack lẫn API/trang web công khai (`api/incidents.php`, `api/uptime.php`, `api/public_status.php`, `status.php`), đồng thời Việt hóa nhãn mức độ & tiến trình (`Nhẹ`, `Lớn`, `Nghiêm trọng`, `Đang điều tra`, `Đã giải quyết`...).

### Đăng ký nhận thông báo Double Opt-in
- Cố định ô email theo chính tài khoản đang đăng nhập (backend chặn HTTP `403` nếu gửi email khác).
- Khi bấm đăng ký qua email, API **không trả trực tiếp link kích hoạt** ra trình duyệt mà gửi email có nút **`Xác nhận đăng ký`**; sinh viên nhấn nút trong Gmail để hoàn tất kích hoạt (`verify.php` chuyển `verified = 1` và gửi thư xác nhận hoàn tất).
- Đã loại bỏ các nút *Nhận thông báo dịch vụ* / *Đăng ký nhận Email* thừa bên trong modal chi tiết dịch vụ và modal thông báo.

### `Trợ lý UTH` (Gemini 3.5 Flash-Lite / 3.8 Flash)
- Nút nổi **`Trợ lý UTH`** góc phải dưới cổng sinh viên sử dụng **màu xanh lá `#16a34a`** chữ trắng đậm kèm chấm trạng thái xanh nhạt (`uth-modern.css?v=2.5`, `ai_chat.css?v=3.1`), nổi bật rõ ràng trên cả **Light Mode** lẫn **Dark Mode**.
- Hỗ trợ hội thoại tự nhiên ngoài kịch bản bằng **Google Gemini Function Calling** (`gemini-3.5-flash-lite` mặc định, dự phòng `gemini-3.8-flash` → `gemini-2.5-flash` → `gemini-2.5-pro` → `smart_offline` nâng cấp).
- **Phân quyền công cụ (RBAC):**
  - *Sinh viên & Admin:* `check_service_status`, `get_maintenance_schedule`, `check_my_reports`, `get_my_notifications`, `create_incident_report`, `subscribe_notifications`.
  - *Chỉ Admin:* `list_fifo_queue`, `list_it_announcements`, `get_system_health_report`, `update_service_status`, `resolve_fifo_report`, `quick_reply_fifo_report`, `toggle_maintenance_lock`, `create_maintenance_plan` (mọi thao tác ghi đều có **thẻ xác nhận HMAC-SHA256**).

### Kênh Phòng ban IT, Tự động Vòng đời Bảo trì & Vận hành Admin
- **Cổng `it_notify.php` 2 cột (tự động công bố ngay — bỏ chờ Admin duyệt):** Mọi thông báo sự cố (kể cả toàn hệ thống), lịch bảo trì, cảnh báo hoặc xác nhận khôi phục do Phòng ban IT gửi qua `it_notify.php` / `api/it_channel.php` được **tự động phát hành trực tiếp** lên trang Sinh viên & đồng bộ sang `incidents`, `maintenances`, `services` ngay lập tức (vẫn có chống trùng `external_ref` và ghi Audit Log đầy đủ). Bổ sung trực tiếp trên `it_notify.php`: ô **`ETA` (`expected_resolved_at`) & `Hướng dẫn xử lý tạm` (`workaround_note`)**, nút **`Sửa nhanh`** & **`Thu hồi`** bản tin gửi nhầm (tự đóng sự cố/hủy bảo trì liên kết, khôi phục dịch vụ và ghi Audit Log), và panel **`Điểm nóng sinh viên phản ánh (2 giờ gần nhất)`** kèm phòng học.
- **Bảng Hàng đợi FIFO Admin gọn gàng (`#tab-fifo-incidents`):** Gom cột `THAO TÁC` thành nút **`Xử lý`** + **menu bánh răng (`⚙`)** (`strategy: 'fixed'`, đủ 4 mục: *Xem chi tiết*, *Phản hồi nhanh*, *Tạo Sự Cố chính thức*, *Xóa báo cáo*) và thêm dropdown **`#fifoSortSelect`** chuyển nhanh giữa **`FIFO thuần`** ↔ **`Ưu tiên ảnh hưởng (+1 & mức độ)`**.
- **Tách bạch 2 phạm vi Bảo trì & Tự động vòng đời (`syncScheduledMaintenanceStatuses`):**
  - *Phạm vi 1 — Khóa & bảo trì chính trang web `UTH STATUS`:* Có lịch bắt đầu/kết thúc độc lập, tự khóa HTTP 503 và tự mở khóa khi hết giờ (miễn trừ `admin`, `it_staff` và `/health.php`).
  - *Phạm vi 2 — Lịch thông báo bảo trì các dịch vụ CNTT khác:* Chỉ đăng thông báo & tự chuyển trạng thái `scheduled` → `in_progress` → `completed` theo múi giờ `Asia/Ho_Chi_Minh` (không bao giờ khóa nhầm trang web `UTH STATUS`, đã gỡ nút khóa ổ khóa trên bảng lịch bảo trì dịch vụ).
- **Quản lý tài khoản gọn gàng (`admin/index.php#tab-subscribers`):** Đổi tên đồng bộ thành **`Quản lý tài khoản`** (kèm bộ lọc `Phòng IT`); gộp thao tác đổi vai trò trực tiếp vào **badge vai trò màu** (`.admin-role-pill-btn`) để bấm sửa ngay; gom 3 thao tác (**`Cấp mật khẩu`**, **`Khóa / Mở khóa tài khoản`**, **`Xóa tài khoản`**) vào duy nhất **1 nút bánh răng (`⚙`)** với Popper `strategy: 'fixed'` không bị cắt viền bảng.
- **Điều hướng hash URL Admin** (`assets/js/admin.js?v=2.1`) sửa chuẩn `#adminTabsContent > .tab-pane` và hỗ trợ `hashchange` (vd mở thẳng `/admin/index.php#tab-fifo-incidents` chỉ hiển thị đúng tab FIFO).
- **Tối giản giao diện:** Chip topbar Admin hiển thị gọn **`Admin`**, nút Sửa/Xóa bảng dịch vụ xếp thẳng hàng ngang, ẩn ô kỹ thuật `Icon FontAwesome` & `Thứ tự sắp xếp` khỏi modal dịch vụ, mô tả dịch vụ trong modal chi tiết xuống dòng gọn dưới nhãn nhóm, logo trang đăng nhập nằm trong khung trắng `.auth-topbar-logo-box`.

---

## 5. CÀI ĐẶT CỤC BỘ & KIỂM THỬ

### Khởi chạy trên Windows / XAMPP
1. Đặt mã nguồn tại thư mục web (hoặc chạy `run_xampp.bat`).
2. Khởi động **Apache** & **MySQL** (mặc định `127.0.0.1:3306`, DB `status_page_db`, `utf8mb4_unicode_ci`).
3. Import `database/schema.sql` và chạy seeder CLI:
   ```powershell
   & "C:\xampp\php\php.exe" database\seed_uth.php
   ```
4. Cấu hình mail local (tùy chọn): sao chép `config/mail_config.example.php` thành `config/mail_config.local.php` (đã nằm trong `.gitignore`).

### Biến môi trường chính trên Production (Railway)
- **CSDL:** `MYSQL_URL` / `DATABASE_URL` hoặc `UTH_STATUS_DB_*`
- **URL gốc:** `UTH_STATUS_BASE_URL` (vd `https://www.uthstatus.id.vn`)
- **Email Resend:** `UTH_RESEND_API_KEY`, `UTH_SMTP_FROM_EMAIL=thongbao@uthstatus.id.vn`, `UTH_SMTP_FROM_NAME=UTH STATUS`
- **AI Gemini:** `GEMINI_API_KEY` (hoặc cấu hình trong tab *Trợ lý UTH* của Admin)
- **Auto Health Check Cron (tùy chọn):** `CRON_TOKEN` (nếu chưa cấu hình, `/api/health_check_cron.php` mặc định trả `HTTP 503`)

### Chạy kiểm thử tự động
```powershell
php run_tests.php
# hoặc chạy run_tests.bat
```
Kết quả hiện tại: **`120/120 PASS` (`1,153 assertions`, 0 lỗi, 26 bộ Unit & Feature)**.
