# UTH STATUS – TRANG TRẠNG THÁI DỊCH VỤ THEO THỜI GIAN THỰC
### Trung tâm Ứng dụng CNTT – Trường Đại học Giao thông Vận tải TP.HCM (UTH)

Hệ thống theo dõi trạng thái hoạt động theo thời gian thực (Status Page) của toàn bộ các dịch vụ công nghệ thông tin trong trường: Email sinh viên, LMS (Moodle), Cổng thông tin sinh viên, Đăng ký học phần, Học phí trực tuyến, Wi-Fi eduroam, Thư viện số, Website trường, Microsoft Teams.

- **Website chính thức:** [https://www.uthstatus.id.vn](https://www.uthstatus.id.vn) *(tên miền gốc `uthstatus.id.vn` chuyển hướng 301 sang `www`)*
- **Tên miền dự phòng (Railway):** [https://uth.up.railway.app](https://uth.up.railway.app)
- **Healthcheck container:** `/health.php` (`{"status":"ok","service":"uth-status"}`)
- **Kiểm thử tự động:** **107/107 PASS** (`980 assertions`, 0 lỗi)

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
| **Phòng ban IT (`it_staff`)** | `phongit` | `PhongIT@123` | Đăng nhập thẳng vào Cổng Phòng ban IT (`it_notify.php`, miễn khóa bảo trì 503): gửi thông báo Sự cố/Bảo trì/Khôi phục, xem danh sách đã gửi & trạng thái Admin duyệt, tự bấm **Tiếp nhận / Giải quyết** đồng bộ 2 chiều sang Admin và Sinh viên. |
| **Sinh viên (`student`)** | `sinhvien` | `SinhVien@123` | Tra cứu trạng thái 9 dịch vụ & độ ổn định 90 ngày, xem lịch bảo trì/sự cố, gửi báo cáo sự cố kèm tối đa 5 ảnh, theo dõi *Báo cáo đã gửi*, nhận thông báo & phản hồi nhanh từ Quản trị viên, đăng ký email thông báo (xác nhận qua nút trong email), tự đổi mật khẩu và trò chuyện với `Trợ lý UTH`. |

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
│   ├── status.php              # Trạng thái tổng quan, dịch vụ & sự kiện lịch tháng
│   ├── incidents.php           # Danh sách sự cố & dòng thời gian cập nhật
│   ├── maintenances.php        # Lịch bảo trì sắp tới / đang diễn ra / đã hoàn tất
│   ├── uptime.php              # Tỉ lệ Uptime & lịch sử 90 ngày từng dịch vụ
│   ├── report_incident.php     # Tiếp nhận báo cáo sự cố (khóa định danh SV từ DB, hỗ trợ 1–5 ảnh)
│   ├── my_reports.php          # Báo cáo đã gửi của SV & Trung tâm thông báo
│   ├── incident_queue.php      # Hàng đợi FIFO & API Phản hồi nhanh của Admin
│   ├── it_channel.php          # API Kênh tin Phòng ban IT (Inbound Webhook X-IT-Channel-Key)
│   ├── subscribe.php           # Đăng ký nhận thông báo (cố định email tài khoản, double opt-in qua email)
│   ├── change_password.php     # Tự đổi mật khẩu (áp dụng chính sách mật khẩu mạnh 6 điều kiện)
│   ├── ai_chat.php             # API Trợ lý UTH (Gemini 3.5 Flash-Lite / 3.8 Flash + Function Calling)
│   ├── health_check.php        # Bộ quét HTTP/Latency cho các dịch vụ
│   ├── mobile_auth.php         # Auth/OTP/Bearer token cho ứng dụng di động
│   └── mobile_admin.php        # Quản trị từ ứng dụng di động
├── assets/
│   ├── css/                    # style.css (v4.2), admin.css (v3.5), uth-modern.css (v2.5), ai_chat.css (v3.1)
│   ├── img/                    # Logo chính thức UTH STATUS (light/dark SVG), uth-campus.jpg, uth-email-avatar.png
│   └── js/                     # app.js (v5.1), admin.js (v2.1), ai_chat.js (v3.3)
├── config/
│   ├── database.php            # PDO Singleton, auto-seed, getClientIpAddress() sau reverse proxy
│   ├── password_policy.php     # Chính sách mật khẩu mạnh 6 điều kiện (validateStrongPassword)
│   ├── incident_media.php      # Kiểm duyệt, mã hóa & giải mã 1–5 ảnh chụp màn hình báo cáo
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
├── tests/                      # Bộ kiểm thử tự động (Unit & Feature) — 107/107 PASS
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
- **Phản hồi nhanh (Admin):** Nút **`Phản hồi nhanh`** mở `#modalQuickReplyFifo` với 4 mẫu câu trả lời sẵn (lỗi trình duyệt/cache, Wi-Fi thiết bị, đăng nhập, nhờ gửi ảnh lỗi) — gửi email phản hồi và cập nhật trong *Báo cáo đã gửi* **mà không cần công bố sự cố toàn hệ thống**.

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
- **Cổng `it_notify.php` 2 cột:** gửi sự cố/bảo trì/hoàn thành và theo dõi danh sách *Sự cố đã được Admin duyệt* để bấm *Tiếp nhận / Giải quyết* đồng bộ 2 chiều.
- **Tự động cập nhật trạng thái lịch bảo trì (`syncScheduledMaintenanceStatuses`):** Tự động chuyển lịch từ `scheduled` → `in_progress` khi tới giờ bắt đầu (đưa dịch vụ sang `maintenance`) và tự động chuyển sang `completed` khi hết thời gian bảo trì (theo múi giờ `Asia/Ho_Chi_Minh`), tự khôi phục dịch vụ qua `reconcileServiceStatus()` (vẫn bảo toàn trạng thái sự cố nếu đang có sự cố mở khác), tự mở khóa chế độ bảo trì gắn với lịch vừa hết hạn và ghi nhật ký `activity_logs` mà Admin không cần bấm thủ công.
- **Khóa bảo trì toàn trang HTTP 503** (`admin/index.php#tab-maintenances`), miễn trừ `admin`, `it_staff` và `/health.php`.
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

### Chạy kiểm thử tự động
```powershell
php run_tests.php
# hoặc chạy run_tests.bat
```
Kết quả hiện tại: **`107/107 PASS` (`980 assertions`, 0 lỗi)**.
