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

        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (
            !filter_var($url, FILTER_VALIDATE_URL) ||
            !in_array($scheme, ['http', 'https'], true) ||
            empty($parts['host']) ||
            isset($parts['user']) ||
            isset($parts['pass'])
        ) {
            $results[] = [
                'service_id' => $id,
                'name' => $service['name'],
                'check_url' => $url,
                'current_status' => $service['status'],
                'check_status' => 'invalid_url',
                'error' => 'URL kiểm tra không hợp lệ.',
            ];
            continue;
        }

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
        ]);

        $response = curl_exec($curl);
        $httpCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $curlError = $response === false ? curl_error($curl) : null;
        curl_close($curl);
        $latencyMs = round((microtime(true) - $startedAt) * 1000, 1);

        $isBotBlocked = in_array($httpCode, [403, 405], true);
        $tcpProbe = null;
        $probeMethod = 'http';
        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);

        if ($httpCode === 0 || $isBotBlocked) {
            $tcpProbe = runTcpPortProbe((string) $parts['host'], $port, 3.0);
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
