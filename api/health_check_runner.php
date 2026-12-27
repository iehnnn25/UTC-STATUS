<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/service_status.php';
require_once __DIR__ . '/../config/incident_meta.php';

/**
 * Thử kết nối bắt tay TCP (Layer 4) tới cổng dịch vụ (vd: 443 hoặc 80).
 * Hữu ích khi trang trường chặn bot HTTP (403/405) hoặc timeout ở tầng HTTP.
 *
 * @return array{reachable:bool, port:int, latency_ms:float, error:?string}
 */
function runTcpPortProbe(string $host, int $port, float $timeoutSec = 3.0): array
{
    $t0 = microtime(true);
    $errno = 0;
    $errstr = '';
    $fp = @fsockopen($host, $port, $errno, $errstr, $timeoutSec);
    $latencyMs = round((microtime(true) - $t0) * 1000, 1);
    if (is_resource($fp)) {
        fclose($fp);
        return [
            'reachable'  => true,
            'port'       => $port,
            'latency_ms' => $latencyMs,
            'error'      => null,
        ];
    }
    return [
        'reachable'  => false,
        'port'       => $port,
        'latency_ms' => $latencyMs,
        'error'      => $errstr !== '' ? "TCP {$port}: {$errstr}" : "TCP {$port} không phản hồi",
    ];
}

/**
 * Kiểm tra an toàn URL Health Check chống SSRF và ghim IP công khai (chống DNS rebinding).
 * Chặn loopback (127.0.0.1 / ::1), dải IP nội bộ/reserved (10.x, 172.16.x, 192.168.x, 169.254.x...),
 * và các tên miền nội bộ (.local, .internal, localhost).
 *
 * @return array{ok:bool, host?:string, port?:int, scheme?:string, resolved_ip?:string, error?:string}
 */
function validateHealthCheckUrl(string $url): array
{
    $url = trim($url);
    $parts = parse_url($url);
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $rawHost = trim((string) ($parts['host'] ?? ''));
    $host = strtolower(rtrim(trim($rawHost, '[]'), '.'));

    if (
        $url === '' ||
        !filter_var($url, FILTER_VALIDATE_URL) ||
        !in_array($scheme, ['http', 'https'], true) ||
        $host === '' ||
        isset($parts['user']) ||
        isset($parts['pass'])
    ) {
        return ['ok' => false, 'error' => 'URL kiểm tra không hợp lệ.'];
    }

    if (
        $host === 'localhost' ||
        str_ends_with($host, '.localhost') ||
        str_ends_with($host, '.local') ||
        str_ends_with($host, '.internal')
    ) {
        return ['ok' => false, 'error' => 'URL kiểm tra không được trỏ tới tên miền nội bộ hoặc localhost.'];
    }

    $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
    if ($port <= 0 || $port > 65535) {
        return ['ok' => false, 'error' => 'Cổng URL kiểm tra không hợp lệ.'];
    }

    $candidateIps = [];
    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
        $candidateIps[] = $host;
    } else {
        $dnsRecords = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (is_array($dnsRecords)) {
            foreach ($dnsRecords as $rec) {
                if (!empty($rec['ip'])) {
                    $candidateIps[] = (string) $rec['ip'];
                } elseif (!empty($rec['ipv6'])) {
                    $candidateIps[] = (string) $rec['ipv6'];
                }
            }
        }
        if ($candidateIps === []) {
            $ipv4List = @gethostbynamel($host);
            if (is_array($ipv4List)) {
                $candidateIps = $ipv4List;
            }
        }
    }

    $candidateIps = array_values(array_unique(array_filter($candidateIps)));
    if ($candidateIps === []) {
        return ['ok' => false, 'error' => 'Không thể phân giải địa chỉ IP công khai cho URL kiểm tra.'];
    }

    $publicFlags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
    foreach ($candidateIps as $ip) {
        if (filter_var($ip, FILTER_VALIDATE_IP, $publicFlags) === false) {
            return ['ok' => false, 'error' => 'URL kiểm tra trỏ tới địa chỉ IP nội bộ/dành riêng nên bị chặn (chống SSRF).'];
        }
    }

    // Ưu tiên IPv4 nếu có để tương thích tốt hơn với hạ tầng hosting
    $resolvedIp = $candidateIps[0];
    foreach ($candidateIps as $ip) {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $resolvedIp = $ip;
            break;
        }
    }

    return [
        'ok'          => true,
        'host'        => $host,
        'port'        => $port,
        'scheme'      => $scheme,
        'resolved_ip' => $resolvedIp,
    ];
}

function runHealthChecks(PDO $pdo, ?int $serviceId, bool $autoUpdate, ?int $changedBy): array
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('PHP cURL extension is required for health checks.');
    }

    if ($serviceId !== null) {
        $stmt = $pdo->prepare('SELECT id, name, status, check_url FROM services WHERE id = :id');
        $stmt->execute([':id' => $serviceId]);
        $services = $stmt->fetchAll();
    } else {
        $services = $pdo->query(
            'SELECT id, name, status, check_url FROM services ORDER BY sort_order ASC, id ASC'
        )->fetchAll();
    }

    $results = [];
    foreach ($services as $service) {
        $id = (int) $service['id'];
        $url = trim((string) ($service['check_url'] ?? ''));
        if ($url === '') {
            $results[] = [
                'service_id' => $id,
                'name' => $service['name'],
                'check_url' => null,
                'current_status' => $service['status'],
                'check_status' => 'skipped',
                'message' => 'Không cấu hình URL kiểm tra (Dịch vụ nội bộ/phần cứng)',
            ];
            continue;
        }

        $urlCheck = validateHealthCheckUrl($url);
        if (empty($urlCheck['ok'])) {
            $results[] = [
                'service_id' => $id,
                'name' => $service['name'],
                'check_url' => $url,
                'current_status' => $service['status'],
                'check_status' => 'invalid_url',
                'error' => (string) ($urlCheck['error'] ?? 'URL kiểm tra không hợp lệ.'),
            ];
            continue;
        }

        $safeHost = (string) $urlCheck['host'];
        $port = (int) $urlCheck['port'];
        $resolvedIp = (string) $urlCheck['resolved_ip'];
        $formattedIp = str_contains($resolvedIp, ':') ? "[{$resolvedIp}]" : $resolvedIp;

        $startedAt = microtime(true);
        $curl = curl_init($url);
        if ($curl === false) {
            throw new RuntimeException('Unable to initialize cURL health check.');
        }

        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_NOBODY => true,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'UTH-StatusPage-HealthCheck/2.0',
            // Ghim đúng IP công khai đã kiểm tra nhằm ngăn tấn công DNS rebinding
            CURLOPT_RESOLVE => ["{$safeHost}:{$port}:{$formattedIp}"],
        ]);

        $response = curl_exec($curl);
        $httpCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $curlError = $response === false ? curl_error($curl) : null;
        curl_close($curl);
        $latencyMs = round((microtime(true) - $startedAt) * 1000, 1);

        $isBotBlocked = in_array($httpCode, [403, 405], true);
        $tcpProbe = null;
        $probeMethod = 'http';

        if ($httpCode === 0 || $isBotBlocked) {
            $tcpProbe = runTcpPortProbe($formattedIp, $port, 3.0);
            $probeMethod = 'http+tcp_fallback';
        }

        if ($httpCode >= 200 && $httpCode < 400) {
            $isHealthy = true;
            $observedStatus = 'operational';
        } elseif ($isBotBlocked && $tcpProbe !== null && $tcpProbe['reachable']) {
            // Máy chủ & cổng 443/80 vẫn mở bình thường, chỉ chặn bot HTTP HEAD -> tránh báo sập giả
            $isHealthy = true;
            $observedStatus = 'operational';
        } else {
            $isHealthy = false;
            $observedStatus = ($httpCode >= 500 || ($httpCode === 0 && ($tcpProbe === null || !$tcpProbe['reachable'])))
                ? 'major_outage'
                : 'degraded';
        }
        $statusChange = null;

        $reasonNote = ($isBotBlocked && $tcpProbe !== null && $tcpProbe['reachable'])
            ? "HTTP {$httpCode} (có thể chặn bot), TCP cổng {$port} vẫn mở ({$tcpProbe['latency_ms']}ms)"
            : "Tự động phát hiện qua Health Check (HTTP {$httpCode}, {$latencyMs}ms)";

        if ($autoUpdate) {
            $pdo->beginTransaction();
            try {
                $statusChange = reconcileServiceStatus(
                    $pdo,
                    $id,
                    $changedBy,
                    $reasonNote,
                    $observedStatus
                );

                if ($statusChange !== null) {
                    $activityStmt = $pdo->prepare(
                        'INSERT INTO activity_logs
                            (user_id, username, action, target_type, target_id, details, ip_address, created_at)
                         VALUES (:user_id, :username, "auto_health_check", "service", :service_id, :details, :ip, NOW())'
                    );
                    $activityStmt->execute([
                        ':user_id' => $changedBy,
                        ':username' => 'HealthCheckBot',
                        ':service_id' => $id,
                        ':details' => "Health Check đổi trạng thái dịch vụ \"{$service['name']}\" từ {$statusChange['old_status']} sang {$statusChange['new_status']} (HTTP {$httpCode})",
                        ':ip' => '127.0.0.1',
                    ]);
                }

                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        }

        $results[] = [
            'service_id' => $id,
            'name' => $service['name'],
            'check_url' => $url,
            'probe_method' => $probeMethod,
            'http_code' => $httpCode,
            'latency_ms' => $latencyMs,
            'tcp_port' => $tcpProbe['port'] ?? null,
            'tcp_reachable' => $tcpProbe['reachable'] ?? null,
            'tcp_latency_ms' => $tcpProbe['latency_ms'] ?? null,
            'bot_blocked_tcp_ok' => ($isBotBlocked && $tcpProbe !== null && $tcpProbe['reachable']),
            'is_healthy' => $isHealthy,
            'current_status' => $service['status'],
            'suggested_status' => $observedStatus,
            'effective_status' => $statusChange['new_status'] ?? $service['status'],
            'status_updated' => $statusChange !== null,
            'error' => $curlError ?: ($tcpProbe['error'] ?? null),
        ];
    }

    return [
        'success' => true,
        'checked_count' => count($results),
        'timestamp' => date('c'),
        'results' => $results,
    ];
}
