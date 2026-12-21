<?php
/**
 * Database Configuration & PDO Connection
 * Status Page - Trung tâm CNTT Trường Đại học
 *
 * @author  System Architect
 * @version 1.0.0
 */

date_default_timezone_set('Asia/Ho_Chi_Minh');

$dbUrlRaw = getenv('MYSQL_URL') ?: getenv('DATABASE_URL') ?: '';
$dbUrlParts = $dbUrlRaw !== '' ? @parse_url($dbUrlRaw) : false;
$urlHost = is_array($dbUrlParts) ? ($dbUrlParts['host'] ?? '') : '';
$urlPort = is_array($dbUrlParts) && isset($dbUrlParts['port']) ? (string) $dbUrlParts['port'] : '';
$urlName = is_array($dbUrlParts) && isset($dbUrlParts['path']) ? ltrim((string) $dbUrlParts['path'], '/') : '';
$urlUser = is_array($dbUrlParts) && isset($dbUrlParts['user']) ? rawurldecode((string) $dbUrlParts['user']) : '';
$urlPass = is_array($dbUrlParts) && isset($dbUrlParts['pass']) ? rawurldecode((string) $dbUrlParts['pass']) : '';

$pickDbConfig = static function (array $envNames, string $fallback): string {
    foreach ($envNames as $name) {
        $val = getenv($name);
        if ($val !== false && $val !== '') {
            return (string) $val;
        }
    }
    return $fallback;
};

define('DB_HOST', $pickDbConfig(['UTH_STATUS_DB_HOST', 'UTC_STATUS_DB_HOST', 'MYSQLHOST'], $urlHost !== '' ? $urlHost : '127.0.0.1'));
define('DB_PORT', $pickDbConfig(['UTH_STATUS_DB_PORT', 'UTC_STATUS_DB_PORT', 'MYSQLPORT'], $urlPort !== '' ? $urlPort : '3306'));
define('DB_NAME', $pickDbConfig(['UTH_STATUS_DB_NAME', 'UTC_STATUS_DB_NAME', 'MYSQLDATABASE'], $urlName !== '' ? $urlName : 'status_page_db'));
define('DB_USER', $pickDbConfig(['UTH_STATUS_DB_USER', 'UTC_STATUS_DB_USER', 'MYSQLUSER'], $urlUser !== '' ? $urlUser : 'root'));

$resolvedDbPass = '';
foreach (['UTH_STATUS_DB_PASS', 'UTC_STATUS_DB_PASS', 'MYSQLPASSWORD'] as $passEnvName) {
    $passVal = getenv($passEnvName);
    if ($passVal !== false) {
        $resolvedDbPass = (string) $passVal;
        break;
    }
}
if ($resolvedDbPass === '' && $urlPass !== '') {
    $resolvedDbPass = $urlPass;
}
define('DB_PASS', $resolvedDbPass);
define('DB_CHARSET', 'utf8mb4');
define('DB_SSL_ENABLED', getenv('UTH_STATUS_DB_SSL') === '1');
define('DB_SSL_CA', (string) (getenv('UTH_STATUS_DB_SSL_CA') ?: ''));

class Database
{
    private static ?PDO $instance = null;

    /**
     * Private constructor – singleton pattern.
     */
    private function __construct() {}

    /**
     * Returns the single PDO instance (lazy initialization).
     *
     * @return PDO
     * @throws RuntimeException if connection fails.
     */
    public static function getInstance(): PDO
    {
        if (self::$instance === null) {
            $dsn = sprintf(
                'mysql:host=%s;port=%s;dbname=%s;charset=%s',
                DB_HOST,
                DB_PORT,
                DB_NAME,
                DB_CHARSET
            );

            $options = [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci, time_zone = '+07:00'",
            ];
            if (DB_SSL_ENABLED) {
                if (DB_SSL_CA !== '' && is_file(DB_SSL_CA)) {
                    $options[PDO::MYSQL_ATTR_SSL_CA] = DB_SSL_CA;
                }
                $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = (DB_SSL_CA !== '' && is_file(DB_SSL_CA));
            }

            try {
                self::$instance = new PDO($dsn, DB_USER, DB_PASS, $options);
                self::$instance->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
            } catch (PDOException $e) {
                // In production, log this and never expose raw messages.
                error_log('[DB ERROR] ' . $e->getMessage());
                throw new RuntimeException('Không thể kết nối cơ sở dữ liệu. Vui lòng thử lại sau.');
            }
        }

        return self::$instance;
    }

    /** Prevent cloning */
    private function __clone() {}
}

/**
 * Lấy địa chỉ IP thực của client phía sau reverse proxy (Railway / Cloudflare / Nginx).
 */
if (!function_exists('getClientIpAddress')) {
    function getClientIpAddress(): string
    {
        $candidates = [];

        if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
            $candidates[] = trim((string) $_SERVER['HTTP_CF_CONNECTING_IP']);
        }
        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            foreach (explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR']) as $part) {
                $candidates[] = trim($part);
            }
        }
        if (!empty($_SERVER['HTTP_X_REAL_IP'])) {
            $candidates[] = trim((string) $_SERVER['HTTP_X_REAL_IP']);
        }
        if (!empty($_SERVER['REMOTE_ADDR'])) {
            $candidates[] = trim((string) $_SERVER['REMOTE_ADDR']);
        }

        $firstValid = null;
        foreach ($candidates as $ip) {
            if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
                continue;
            }
            if ($firstValid === null) {
                $firstValid = $ip;
            }
            // Ưu tiên IP công khai hợp lệ (tránh dải CGNAT/private proxy như Railway 100.64.x.x)
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
                return substr($ip, 0, 45);
            }
        }

        return $firstValid !== null ? substr($firstValid, 0, 45) : '127.0.0.1';
    }
}
