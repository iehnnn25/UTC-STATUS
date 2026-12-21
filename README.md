# UTH STATUS – TRANG TRẠNG THÁI DỊCH VỤ THEO THỜI GIAN THỰC
### Trung tâm Ứng dụng CNTT – Trường Đại học Giao thông Vận tải (UTH)

Hệ thống theo dõi trạng thái hoạt động theo thời gian thực (Status Page) của toàn bộ các dịch vụ công nghệ thông tin trong trường: Cổng thông tin sinh viên, Đăng ký học phần, LMS (Moodle), Học phí trực tuyến, Email sinh viên, Wifi eduroam, Thư viện số, Website trường, v.v.

---

## 1. CÔNG NGHỆ SỬ DỤNG
- **Frontend:** HTML5, CSS3 Glassmorphism, Bootstrap 5.3 CDN, FontAwesome 6, Chart.js.
- **Backend:** PHP thuần (Kiến trúc hướng dịch vụ, chuẩn bị sẵn Prepared Statements chống SQL Injection, CSRF Token, Session Security, Anti-brute force, RBAC).
- **Cơ sở dữ liệu:** MySQL / MariaDB (Bộ mã `utf8mb4_unicode_ci`, quan hệ khóa ngoại RDBMS chuẩn).
- **Giao diện:** Thiết kế theo chuẩn giao diện mẫu UTH STATUS (Donut Chart SVG tỷ lệ hoạt động, 2 thẻ KPI sự cố & bảo trì, Lịch theo tháng tương tác mốc sự cố/bảo trì, Lưới 9 dịch vụ với biểu tượng trực quan).

---

## 2. TÀI KHOẢN HỆ THỐNG
| Vai trò | Tên đăng nhập | Mật khẩu mặc định | Quyền hạn |
| :--- | :--- | :--- | :--- |
| **Quản trị viên (Admin)** | `admin` | `Admin@123` | Toàn quyền: Thêm/Sửa/Xóa Dịch vụ & Nhóm, Quản lý Sự cố & Bảo trì, Health Check, Xem Nhật ký Audit |
| **Phòng ban IT (IT Staff)** | `phongit` | `PhongIT@123` | Đăng nhập vào Cổng Phòng ban IT (`it_notify.php`): gửi thông báo Sự cố/Bảo trì/Khôi phục, xem danh sách đã gửi & trạng thái Admin, tự cập nhật tiến độ đồng bộ trực tiếp sang Admin |
| **Sinh viên (Student)** | `sinhvien` | `SinhVien@123` | Tra cứu trạng thái dịch vụ, xem lịch bảo trì và gửi báo cáo sự cố |

> Đổi các mật khẩu mẫu ngay sau khi cài đặt và không dùng tài khoản mặc định trên hệ thống công khai.

---

## 3. CẤU TRÚC THƯ MỤC
```text
UTH-STATUS/
├── admin/                      # Module Quản trị viên
│   ├── index.php               # Bảng điều khiển Quản trị (Dashboard CRUD, Charts, Logs)
│   ├── login.php               # Đăng nhập bảo mật (CSRF, Anti-brute force, Audit log)
│   └── logout.php              # Đăng xuất an toàn, hủy Session
├── api/                        # RESTful API JSON Endpoints
│   ├── status.php              # Trạng thái tổng quan, dịch vụ & mốc sự kiện lịch tháng
│   ├── incidents.php           # Danh sách sự cố & các bước điều tra theo mốc thời gian
│   ├── maintenances.php        # Kế hoạch bảo trì tương lai & tiến độ
│   ├── uptime.php              # Tỉ lệ Uptime & lịch sử 90 ngày cho từng dịch vụ
│   ├── health_check.php        # Bộ quét tự động kiểm tra HTTP/Latency cho các dịch vụ
│   └── subscribe.php           # Đăng ký nhận thông báo có xác thực email an toàn
├── assets/
│   ├── css/style.css           # Bảng phong cách CSS giao diện chuẩn UTH STATUS
│   └── js/app.js               # Logic Client: Polling 30s, SVG Donut, Lịch tháng, Modals
├── config/
│   └── database.php            # Kết nối PDO Singleton (UTF-8, Prepared Statements)
├── database/
│   ├── schema.sql              # Cấu trúc CSDL hoàn chỉnh (Version 2.0)
│   ├── update_v2.sql           # Script nâng cấp CSDL (Chạy nếu đã có CSDL cũ)
│   └── seed_uth.php            # Khởi tạo dữ liệu mẫu UTH
├── index.php                   # Giao diện người dùng theo dõi trạng thái hệ thống
├── verify.php                  # Trang kích hoạt xác minh Email đăng ký nhận thông báo
├── unsubscribe.php             # Trang hủy đăng ký nhận thông báo
└── README.md                   # Hướng dẫn chi tiết triển khai & sử dụng
```

---

## 4. HƯỚNG DẪN CÀI ĐẶT TRÊN XAMPP

### Bước 1: Đặt mã nguồn vào thư mục XAMPP
- Đặt project tại `C:\xampp\htdocs\UTH-STATUS` (hoặc dùng VirtualHost riêng).

### Bước 2: Khởi động dịch vụ XAMPP
- Mở **XAMPP Control Panel** và nhấn **Start** cho cả hai dịch vụ:
  - **Apache** (Cổng 80 hoặc 443)
  - **MySQL** (Cổng 3306)

### Bước 3: Nhập cơ sở dữ liệu (Import Database)
- Cách 1: Truy cập `http://localhost/phpmyadmin/`
  - Tạo mới cơ sở dữ liệu: `status_page_db` (Collation: `utf8mb4_unicode_ci`).
  - Chọn thẻ **Import** và tải lên file `database/schema.sql`.
- Cách 2: Sử dụng dòng lệnh Terminal:
  ```powershell
  & "C:\xampp\mysql\bin\mysql.exe" -u root -e "CREATE DATABASE IF NOT EXISTS status_page_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
  & "C:\xampp\mysql\bin\mysql.exe" --default-character-set=utf8mb4 -u root status_page_db < "C:\xampp\htdocs\UTH-STATUS\database\schema.sql"
  ```

  Khi đã nhập SQL bằng client chưa cấu hình UTF-8 và nội dung tiếng Việt bị lỗi, có thể khôi phục các chuỗi CP850 bị ảnh hưởng mà không thay đổi trạng thái dịch vụ hoặc lịch sự cố:
  ```powershell
  & "C:\xampp\php\php.exe" "C:\xampp\htdocs\UTH-STATUS\database\repair_encoding.php" --dry-run
  & "C:\xampp\php\php.exe" "C:\xampp\htdocs\UTH-STATUS\database\repair_encoding.php"
  ```

### Bước 4: Khởi tạo dữ liệu mẫu UTH
- Chỉ chạy seeder từ PowerShell/CLI (không chạy qua trình duyệt):
  ```powershell
  & "C:\xampp\php\php.exe" "C:\xampp\htdocs\UTH-STATUS\database\seed_uth.php"
  ```
- Lệnh cũ `php database/seed_utc.php` cũng chạy `seed_uth.php` và nhận cùng tùy chọn `--force`.
- Khi chạy lại, seeder bổ sung dữ liệu còn thiếu và cập nhật một số trường của bản ghi mẫu, kể cả trạng thái sự cố và bảo trì. Trạng thái dịch vụ và các bản ghi uptime đã có được giữ lại. Tùy chọn `--force` sẽ xóa dữ liệu dịch vụ, sự cố, bảo trì, báo cáo, lịch sử trạng thái và uptime trước khi tạo lại dữ liệu mẫu; chỉ dùng trên database có thể khôi phục.

### Cấu hình database và URL
- Mặc định XAMPP dùng `127.0.0.1:3306`, database `status_page_db`, user `root` không mật khẩu. Nên dùng tài khoản database riêng có quyền tối thiểu khi triển khai thật.
- Có thể cấu hình qua biến môi trường `UTH_STATUS_DB_HOST`, `UTH_STATUS_DB_PORT`, `UTH_STATUS_DB_NAME`, `UTH_STATUS_DB_USER`, `UTH_STATUS_DB_PASS`.
- Múi giờ ứng dụng/database mặc định là `Asia/Ho_Chi_Minh` (GMT+7). Nếu chạy sau reverse proxy hoặc domain khác, đặt `UTH_STATUS_BASE_URL` thành URL gốc công khai, ví dụ `https://status.example.edu.vn`.
- Khôi phục mật khẩu gửi OTP bằng PHP `mail()`; cần cấu hình mail transport trong PHP/XAMPP và đặt `UTH_STATUS_MAIL_FROM` thành địa chỉ gửi hợp lệ. OTP chỉ được lưu dạng băm, không hiển thị trên trang.

### Cấu hình Gmail SMTP gửi OTP cho Sinh viên
- Khi **Đăng ký tài khoản Sinh viên** (`admin/register.php`) hoặc **Quên mật khẩu / Cấp lại mật khẩu** (`admin/forgot_password.php`), hệ thống yêu cầu xác thực mã OTP 6 chữ số qua email (hiệu lực 5 phút, tối đa 5 lần nhập sai, chờ 60 giây giữa các lần gửi lại). Khi **Đăng nhập** (`admin/login.php`), cả Sinh viên và Admin đều đăng nhập trực tiếp bằng tên đăng nhập/email và mật khẩu.
- Nếu nâng cấp từ CSDL cũ, chạy migration tạo bảng `auth_otps`:
  ```powershell
  Get-Content database\auth_otp_migration.sql | & "C:\xampp\mysql\bin\mysql.exe" -u root status_page_db
  ```
- Để gửi OTP thật tới Gmail của người dùng:
  1. Bật **Xác minh 2 bước (2-Step Verification)** trên tài khoản Google gửi thư và tạo **Mật khẩu ứng dụng (App Password)** 16 ký tự.
  2. Sao chép `config/mail_config.example.php` thành `config/mail_config.local.php` (file này đã được `.gitignore`, không bị commit lên Git) và điền `username`, `password`.
  3. Hoặc cấu hình qua biến môi trường: `UTH_SMTP_HOST`, `UTH_SMTP_PORT`, `UTH_SMTP_ENCRYPTION`, `UTH_SMTP_USER`, `UTH_SMTP_PASS`, `UTH_SMTP_FROM_EMAIL`, `UTH_SMTP_FROM_NAME`.
- Khi chưa cấu hình `config/mail_config.local.php` hoặc biến môi trường SMTP, hệ thống tự động ghi OTP ra `storage/otp_mail.log` để phục vụ kiểm thử cục bộ.

---

## 5. ĐƯỜNG DẪN TRUY CẬP HỆ THỐNG
1. **Trang trạng thái (yêu cầu đăng nhập):**
   - URL: [http://localhost/UTH-STATUS/index.php](http://localhost/UTH-STATUS/index.php)
2. **Trang đăng nhập Quản trị (Admin Panel):**
   - URL: [http://localhost/UTH-STATUS/admin/login.php](http://localhost/UTH-STATUS/admin/login.php)
3. **API JSON Endpoints:**
   - Tổng quan & Dịch vụ: `http://localhost/UTH-STATUS/api/status.php`
   - Sự cố: `http://localhost/UTH-STATUS/api/incidents.php`
   - Bảo trì: `http://localhost/UTH-STATUS/api/maintenances.php`
   - Chi tiết Uptime 90 ngày: `http://localhost/UTH-STATUS/api/uptime.php?service_id=2`
   - Health Check (đọc): `GET http://localhost/UTH-STATUS/api/health_check.php`
   - Health Check (cập nhật trạng thái): `POST` kèm session, CSRF header `X-CSRF-Token` và vai trò admin.


4. **Cổng Xác Thực Quản Trị & Vận Hành (Auth System):**
   - Đăng nhập (Login): [http://localhost/UTH-STATUS/admin/login.php](http://localhost/UTH-STATUS/admin/login.php)
   - Đăng ký (Register): [http://localhost/UTH-STATUS/admin/register.php](http://localhost/UTH-STATUS/admin/register.php)
   - Quên mật khẩu OTP (Forgot Password): [http://localhost/UTH-STATUS/admin/forgot_password.php](http://localhost/UTH-STATUS/admin/forgot_password.php)

---

## 6. TRỢ LÝ ẢO THÔNG MINH (UTH AI ASSISTANT v2.0)

Hệ thống tích hợp Trợ lý số thông minh (Floating Widget) với khả năng tra cứu thời gian thực:
- **Động cơ kép (Hybrid Architecture):**
  - **Google Gemini Cloud AI:** Kết nối `gemini-1.5-flash`, `gemini-2.0-flash-exp` qua API Key khi có mạng.
  - **Supercharged Smart Offline Engine v2.0:** Chạy 100% nội bộ trên XAMPP không cần Internet hay API key bên ngoài, phản hồi siêu tốc (< 40ms) dựa trên Live Context MySQL.
- **Tính năng nổi bật:**
  - 🟢 **Trạng thái dịch vụ CNTT:** LMS Moodle, Cổng đăng ký tín chỉ (`tinchi.uth.edu.vn`), Cổng học phí trực tuyến (`hocphi.uth.edu.vn`), Thư viện số (`thuvien.uth.edu.vn`), Cổng thông tin sinh viên (`sv.uth.edu.vn`).
  - 📶 **Hướng dẫn kết nối Wi-Fi eduroam:** Chuẩn PEAP + MSCHAPV2, cách xử lý khi báo lỗi xác thực trên Android, iOS, Windows, macOS.
  - 🛠️ **Sự cố & Bảo trì:** Danh sách sự cố đang mở, sự cố vừa khắc phục, kế hoạch bảo trì trong tuần.
  - 🎯 **Nút hành động trực tiếp (Action Triggers):** Bấm trực tiếp từ chat để gửi báo cáo sự cố hàng đợi FIFO, xem lịch bảo trì, hướng dẫn hệ thống.
  - 🔔 **Hiệu ứng âm thanh chuông báo (Web Audio Chime):** Chuông thông báo du dương 0-byte không cần file tải ngoài, hỗ trợ bật/tắt âm thanh.
  - ⛶ **Chế độ phóng to / thu nhỏ:** Chuyển đổi linh hoạt giữa giao diện gọn (400x580px) và giao diện mở rộng (580x720px).
  - 📋 **Sao chép tin nhắn:** Nút copy nhanh tin nhắn kèm phản hồi trực quan.
  - ⚙️ **Quản lý cấu hình tại Admin:** Tab "Trợ Lý Ảo AI" trong Admin Panel cho phép thiết lập API Key, chọn model, ưu tiên offline và chạy thử prompt (Live Sandbox).

---

## 7. TRIỂN KHAI RAILWAY, EMAIL SINH VIÊN UTH & KHÓA BẢO TRÌ

### Triển khai đám mây (Railway + Docker + MySQL)
- **URL công khai:** `https://uth.up.railway.app`
- **Healthcheck container:** `/health.php` (luôn trả về HTTP `200` `{"status":"ok","service":"uth-status"}`, kể cả khi bật khóa bảo trì).
- Cấu hình đóng gói nằm tại `Dockerfile`, `railway.json`, `docker/entrypoint.sh`, `docker/bootstrap_db.php` và `docker/apache-security.conf`; hỗ trợ `MYSQL_URL`, `DATABASE_URL` hoặc các biến `MYSQL*`.

### Gửi OTP qua HTTPS Relay (Google Apps Script)
- Trên các nền tảng cloud chặn cổng SMTP outbound `587`/`465`, thiết lập `UTH_MAIL_WEBHOOK_URL` (trỏ tới Web App triển khai từ mẫu `docker/google_apps_script_mail_relay.gs`) và `UTH_MAIL_WEBHOOK_SECRET` để gửi email OTP qua giao thức HTTPS (`443`).

### Quy tắc Email Sinh viên UTH khi đăng ký
- Form đăng ký sinh viên (`admin/login.php#tab-register`) áp dụng định dạng:
  - `<tên><chữ cái đầu họ đệm><4 số cuối MSSV>@ut.edu.vn` (ví dụ: `Nguyễn Văn An`, MSSV `2251120123` -> `annv0123@ut.edu.vn`).
- Được xử lý đồng bộ phía client (tự gợi ý/điền) và server (`config/student_email.php`).

### Chế độ Khóa Trang Web Khi Bảo Trì (HTTP 503)
- Admin có thể bật/tắt khóa đường link web trong `admin/index.php#tab-maintenances` (bấm **Khóa Web Ngay**, tích khóa ngay khi tạo lịch bảo trì, hoặc bật **Tự khóa khi có lịch Đang bảo trì**).
- Khi khóa đang bật, khách vãng lai, sinh viên, `verify.php`, `unsubscribe.php` và các API JSON nhận phản hồi HTTP `503` kèm thông tin lịch bảo trì; riêng Quản trị viên vẫn đăng nhập và mở khóa qua `/admin/login.php?admin_access=1`.
