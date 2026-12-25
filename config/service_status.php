<?php
declare(strict_types=1);

function reconcileServiceStatus(
    PDO $pdo,
    int $serviceId,
    ?int $changedBy,
    string $reason,
    ?string $observedStatus = null,
    bool $forceObserved = false
): ?array {
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }

    try {
        $serviceStmt = $pdo->prepare('SELECT status FROM services WHERE id = :id FOR UPDATE');
        $serviceStmt->execute([':id' => $serviceId]);
        $currentStatus = $serviceStmt->fetchColumn();

        if ($currentStatus === false) {
            if ($ownsTransaction) {
                $pdo->commit();
            }
            return null;
        }

        if ($forceObserved && $observedStatus !== null) {
            // Khi Admin / Editor can thiệp trực tiếp, áp dụng trạng thái được chỉ định
            $newStatus = $observedStatus;
        } else {
            $incidentStmt = $pdo->prepare(
                'SELECT i.severity
                 FROM incidents i
                 INNER JOIN incident_services ix ON ix.incident_id = i.id
                 WHERE ix.service_id = :service_id AND i.status <> "resolved"'
            );
            $incidentStmt->execute([':service_id' => $serviceId]);
            $severityRank = ['minor' => 1, 'major' => 2, 'critical' => 3];
            $incidentStatus = null;
            $highestSeverity = 0;

            foreach ($incidentStmt->fetchAll(PDO::FETCH_COLUMN) as $severity) {
                $rank = $severityRank[$severity] ?? 0;
                if ($rank > $highestSeverity) {
                    $highestSeverity = $rank;
                    $incidentStatus = match ($severity) {
                        'critical' => 'major_outage',
                        'major' => 'partial_outage',
                        default => 'degraded',
                    };
                }
            }

            if ($incidentStatus !== null) {
                $newStatus = $incidentStatus;
            } else {
                $maintenanceStmt = $pdo->prepare(
                    'SELECT 1
                     FROM maintenances m
                     INNER JOIN maintenance_services mx ON mx.maintenance_id = m.id
                     WHERE mx.service_id = :service_id AND m.status = "in_progress"
                     LIMIT 1'
                );
                $maintenanceStmt->execute([':service_id' => $serviceId]);
                $newStatus = $maintenanceStmt->fetchColumn() !== false
                    ? 'maintenance'
                    : ($observedStatus ?? 'operational');
            }
        }

        if ($newStatus === $currentStatus) {
            if ($ownsTransaction) {
                $pdo->commit();
            }
            return null;
        }

        $updateStmt = $pdo->prepare('UPDATE services SET status = :status, updated_at = NOW() WHERE id = :id');
        $updateStmt->execute([':status' => $newStatus, ':id' => $serviceId]);

        $historyStmt = $pdo->prepare(
            'INSERT INTO service_status_history (service_id, old_status, new_status, changed_by, reason, created_at)
             VALUES (:service_id, :old_status, :new_status, :changed_by, :reason, NOW())'
        );
        $historyStmt->execute([
            ':service_id' => $serviceId,
            ':old_status' => $currentStatus,
            ':new_status' => $newStatus,
            ':changed_by' => $changedBy,
            ':reason' => mb_substr($reason, 0, 255),
        ]);

        if ($ownsTransaction) {
            $pdo->commit();
        }

        return ['old_status' => $currentStatus, 'new_status' => $newStatus];
    } catch (Throwable $e) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Tính toán đồng bộ độ khả dụng (Uptime SLA 90 ngày) cho từng dịch vụ và toàn hệ thống.
 * Dùng chung cho cả trang Sinh viên, API status.php và trang Quản trị Admin để đảm bảo
 * không lệch số liệu giữa các vai trò.
 *
 * @param array<int, array<string, mixed>> $services
 * @return array{per_service: array<int, array<string, mixed>>, system_avg_uptime: float, total_downtime_min: int}
 */
function computeServicesUptimeAnalytics(PDO $pdo, array $services): array
{
    $totalPeriodMinutes = 90 * 24 * 60; // 129,600 phút
    $perService = [];
    $stmtUptime = $pdo->prepare(
        'SELECT COALESCE(AVG(uptime_pct), 100) AS avg_uptime
         FROM service_daily_uptime
         WHERE service_id = :id AND snapshot_date >= DATE(NOW()) - INTERVAL 89 DAY'
    );
    $stmtDt = $pdo->prepare(
        'SELECT
            COUNT(*) AS inc_count,
            COALESCE(SUM(TIMESTAMPDIFF(MINUTE, i.started_at, COALESCE(i.resolved_at, NOW()))), 0) AS downtime_min
         FROM incidents i
         JOIN incident_services isc ON isc.incident_id = i.id
         WHERE isc.service_id = :id AND i.started_at >= NOW() - INTERVAL 90 DAY'
    );

    $sumUptime = 0.0;
    $totalDowntimeMin = 0;

    foreach ($services as $svc) {
        $sid = (int) $svc['id'];
        $stmtUptime->execute([':id' => $sid]);
        $avgUptime = (float) $stmtUptime->fetchColumn();

        $stmtDt->execute([':id' => $sid]);
        $dtStats = $stmtDt->fetch(PDO::FETCH_ASSOC) ?: [];
        $downtimeMin = max(0, (int) ($dtStats['downtime_min'] ?? 0));
        $incCount = (int) ($dtStats['inc_count'] ?? 0);

        $calculatedUptime = $downtimeMin > 0
            ? round(max(0.0, 100.0 - ($downtimeMin / $totalPeriodMinutes * 100.0)), 2)
            : 100.00;

        $effectiveUptime = round(max(0.0, min(100.0, min($avgUptime, $calculatedUptime))), 2);
        $sumUptime += $effectiveUptime;
        $totalDowntimeMin += $downtimeMin;

        $perService[$sid] = [
            'id'             => $sid,
            'name'           => (string) ($svc['name'] ?? ''),
            'icon'           => (string) (($svc['icon'] ?? '') ?: 'fa-server'),
            'group'          => (string) ($svc['group_name'] ?? 'Chung'),
            'status'         => (string) ($svc['status'] ?? 'operational'),
            'uptime_pct'     => $effectiveUptime,
            'incident_count' => $incCount,
            'downtime_min'   => $downtimeMin,
            'mttr_min'       => $incCount > 0 ? (int) round($downtimeMin / $incCount) : 0,
        ];
    }

    $systemAvgUptime = $perService !== []
        ? round($sumUptime / count($perService), 2)
        : 100.00;

    return [
        'per_service'        => $perService,
        'system_avg_uptime'  => $systemAvgUptime,
        'total_downtime_min' => $totalDowntimeMin,
    ];
}

/**
 * Tự động đồng bộ vòng đời lịch bảo trì theo thời gian thực (Asia/Ho_Chi_Minh):
 *  1. Hết thời gian (`expected_end <= NOW`) khi đang `scheduled` / `in_progress` -> tự động chuyển `completed`,
 *     gọi reconcileServiceStatus() khôi phục dịch vụ về `operational` (nếu không còn sự cố/bảo trì khác đang mở),
 *     và tự mở khóa web nếu khóa bảo trì đang gắn trực tiếp với kế hoạch đó.
 *  2. Đến giờ bắt đầu (`scheduled_at <= NOW < expected_end`) khi đang `scheduled` -> tự động chuyển `in_progress`
 *     và chuyển dịch vụ liên kết sang `maintenance` (nếu không có sự cố nghiêm trọng hơn đang mở).
 *
 * @return array{started:int, completed:int, unlocked:bool}
 */
function syncScheduledMaintenanceStatuses(PDO $pdo, ?string $nowStr = null): array
{
    $now = $nowStr !== null && trim($nowStr) !== '' ? trim($nowStr) : date('Y-m-d H:i:s');
    $startedCount = 0;
    $completedIds = [];
    $unlocked = false;

    try {
        // 1. Tự động hoàn tất các lịch bảo trì đã hết thời gian dự kiến
        $expStmt = $pdo->prepare(
            "SELECT id, title FROM maintenances
             WHERE status IN ('scheduled', 'in_progress')
               AND expected_end IS NOT NULL
               AND expected_end <= :now_ts"
        );
        $expStmt->execute([':now_ts' => $now]);
        $expiredRows = $expStmt->fetchAll(PDO::FETCH_ASSOC);

        if (!empty($expiredRows)) {
            $updComplete = $pdo->prepare("UPDATE maintenances SET status = 'completed', updated_at = :now_upd WHERE id = :id");
            $svcLookup   = $pdo->prepare('SELECT service_id FROM maintenance_services WHERE maintenance_id = :mid');
            $logStmt     = $pdo->prepare(
                'INSERT INTO activity_logs (user_id, username, action, target_type, target_id, details, ip_address, created_at)
                 VALUES (NULL, "SystemScheduler", "auto_maintenance_complete", "maintenance", :tid, :det, "127.0.0.1", :now_log)'
            );

            foreach ($expiredRows as $mRow) {
                $mid = (int) $mRow['id'];
                $title = (string) ($mRow['title'] ?? ('#' . $mid));

                $updComplete->execute([':now_upd' => $now, ':id' => $mid]);
                $completedIds[] = $mid;

                $svcLookup->execute([':mid' => $mid]);
                foreach ($svcLookup->fetchAll(PDO::FETCH_COLUMN) as $sidRaw) {
                    $sid = (int) $sidRaw;
                    if ($sid > 0) {
                        reconcileServiceStatus(
                            $pdo,
                            $sid,
                            null,
                            "Tự động hoàn tất bảo trì khi hết thời gian (#{$mid}): {$title}",
                            'operational',
                            false
                        );
                    }
                }

                try {
                    $logStmt->execute([
                        ':tid'     => $mid,
                        ':det'     => mb_substr("Tự động chuyển lịch bảo trì #{$mid} ({$title}) sang Hoàn thành khi hết thời gian dự kiến.", 0, 255),
                        ':now_log' => $now,
                    ]);
                } catch (Throwable $logErr) {
                    error_log('[Auto Maintenance Complete Log Error] ' . $logErr->getMessage());
                }
            }

            // Nếu đang khóa web thủ công gắn riêng với kế hoạch vừa kết thúc thì tự động mở khóa
            if (!empty($completedIds) && is_file(__DIR__ . '/maintenance_lock.php')) {
                require_once __DIR__ . '/maintenance_lock.php';
                if (function_exists('getMaintenanceLockSettings') && function_exists('saveMaintenanceLockSettings')) {
                    $lockSettings = getMaintenanceLockSettings($pdo);
                    $linkedId = $lockSettings['maintenance_id'] !== null ? (int) $lockSettings['maintenance_id'] : 0;
                    if ($linkedId > 0 && in_array($linkedId, $completedIds, true) && !empty($lockSettings['manual_lock'])) {
                        $lockSettings['manual_lock'] = false;
                        $lockSettings['maintenance_id'] = null;
                        saveMaintenanceLockSettings($pdo, $lockSettings, null);
                        $unlocked = true;

                        try {
                            $pdo->prepare(
                                'INSERT INTO activity_logs (user_id, username, action, target_type, target_id, details, ip_address, created_at)
                                 VALUES (NULL, "SystemScheduler", "auto_maintenance_unlock", "site_settings", :tid, :det, "127.0.0.1", :now_log)'
                            )->execute([
                                ':tid'     => $linkedId,
                                ':det'     => "Tự động mở khóa website vì lịch bảo trì #{$linkedId} đã hết thời gian.",
                                ':now_log' => $now,
                            ]);
                        } catch (Throwable $logErr) {
                            error_log('[Auto Maintenance Unlock Log Error] ' . $logErr->getMessage());
                        }
                    }
                }
            }
        }

        // 2. Tự động bắt đầu các lịch bảo trì đã tới giờ bắt đầu và chưa hết hạn
        $dueStmt = $pdo->prepare(
            "SELECT id, title FROM maintenances
             WHERE status = 'scheduled'
               AND scheduled_at <= :now_start
               AND (expected_end IS NULL OR expected_end > :now_end)"
        );
        $dueStmt->execute([':now_start' => $now, ':now_end' => $now]);
        $dueRows = $dueStmt->fetchAll(PDO::FETCH_ASSOC);

        if (!empty($dueRows)) {
            $updStart  = $pdo->prepare("UPDATE maintenances SET status = 'in_progress', updated_at = :now_upd WHERE id = :id");
            $svcLookup = $pdo->prepare('SELECT service_id FROM maintenance_services WHERE maintenance_id = :mid');
            $logStmt   = $pdo->prepare(
                'INSERT INTO activity_logs (user_id, username, action, target_type, target_id, details, ip_address, created_at)
                 VALUES (NULL, "SystemScheduler", "auto_maintenance_start", "maintenance", :tid, :det, "127.0.0.1", :now_log)'
            );

            foreach ($dueRows as $dRow) {
                $mid = (int) $dRow['id'];
                $title = (string) ($dRow['title'] ?? ('#' . $mid));

                $updStart->execute([':now_upd' => $now, ':id' => $mid]);
                $startedCount++;

                $svcLookup->execute([':mid' => $mid]);
                foreach ($svcLookup->fetchAll(PDO::FETCH_COLUMN) as $sidRaw) {
                    $sid = (int) $sidRaw;
                    if ($sid > 0) {
                        reconcileServiceStatus(
                            $pdo,
                            $sid,
                            null,
                            "Tự động bắt đầu bảo trì theo lịch (#{$mid}): {$title}",
                            null,
                            false
                        );
                    }
                }

                try {
                    $logStmt->execute([
                        ':tid'     => $mid,
                        ':det'     => mb_substr("Tự động chuyển lịch bảo trì #{$mid} ({$title}) sang Đang bảo trì khi đến giờ bắt đầu.", 0, 255),
                        ':now_log' => $now,
                    ]);
                } catch (Throwable $logErr) {
                    error_log('[Auto Maintenance Start Log Error] ' . $logErr->getMessage());
                }
            }
        }
    } catch (Throwable $e) {
        error_log('[Auto Maintenance Sync Error] ' . $e->getMessage());
    }

    return [
        'started'   => $startedCount,
        'completed' => count($completedIds),
        'unlocked'  => $unlocked,
    ];
}

/**
 * Trả về toàn bộ chỉ số vận hành hệ thống (System Metrics) chuẩn xác,
 * đồng bộ giữa Server-side Pre-rendering và RESTful API.
 * Đảm bảo các cập nhật trực tiếp trạng thái dịch vụ (Quick Status / Service Edit)
 * và các sự cố / lịch bảo trì từ trang Quản trị đều được phản ánh đồng bộ tới
 * tất cả các loại tài khoản (Admin, Editor, Student).
 */
function getSystemMetrics(PDO $pdo): array {
    // Tự động chuyển trạng thái các lịch bảo trì đến giờ / hết hạn trước khi tổng hợp
    syncScheduledMaintenanceStatuses($pdo);

    // 1. Toàn bộ danh sách dịch vụ
    $stmtServices = $pdo->query('SELECT id, group_id, name, description, icon, status, sort_order, updated_at FROM services ORDER BY sort_order ASC, id ASC');
    $allServices = $stmtServices->fetchAll(PDO::FETCH_ASSOC);
    $totalServices = count($allServices);
    $operationalCount = 0;
    $outageCount = 0;
    $degradedCount = 0;
    $maintenanceServicesCount = 0;
    $troubledServiceName = '';
    $troubledServices = [];
    $maintenanceServices = [];

    foreach ($allServices as $svc) {
        $st = $svc['status'];
        if ($st === 'operational') {
            $operationalCount++;
        } elseif (in_array($st, ['major_outage', 'partial_outage'], true)) {
            $outageCount++;
            $troubledServices[$svc['id']] = $svc;
            if ($troubledServiceName === '') {
                $troubledServiceName = $svc['name'];
            }
        } elseif ($st === 'degraded') {
            $degradedCount++;
            $troubledServices[$svc['id']] = $svc;
            if ($troubledServiceName === '') {
                $troubledServiceName = $svc['name'];
            }
        } elseif ($st === 'maintenance') {
            $maintenanceServicesCount++;
            $maintenanceServices[$svc['id']] = $svc;
        }
    }
    $troubledServicesCount = $outageCount + $degradedCount;

    // Tổng quan trạng thái banner
    if ($outageCount > 0) {
        $overallStatus  = 'major_outage';
        $overallMessage = ($troubledServiceName !== '')
            ? "{$troubledServiceName} đang gặp sự cố"
            : "Một số hệ thống đang gặp sự cố";
        $overallColor   = '#ef4444';
    } elseif ($degradedCount > 0) {
        $overallStatus  = 'degraded';
        $overallMessage = ($troubledServiceName !== '')
            ? "{$troubledServiceName} có hiệu năng giảm sút"
            : "Một số hệ thống đang có hiệu năng giảm sút";
        $overallColor   = '#eab308';
    } elseif ($maintenanceServicesCount > 0) {
        $overallStatus  = 'maintenance';
        $overallMessage = "Một số hệ thống đang trong thời gian bảo trì";
        $overallColor   = '#3b82f6';
    } else {
        $overallStatus  = 'operational';
        $overallMessage = "Tất cả hệ thống đang hoạt động bình thường";
        $overallColor   = '#22c55e';
    }

    // 2. Uptime trung bình 90 ngày (dùng chung công thức chuẩn giữa Admin & Sinh viên)
    $uptimeAnalytics = computeServicesUptimeAnalytics($pdo, $allServices);
    $avgUptime = round((float) $uptimeAnalytics['system_avg_uptime'], 2);

    // 3. Sự cố đang hoạt động (Active incidents)
    $stmtInc = $pdo->query(
        'SELECT i.id, i.title, i.severity, i.status, i.started_at, i.resolved_at, i.updated_at,
                GROUP_CONCAT(DISTINCT s.name ORDER BY s.name SEPARATOR ", ") AS affected_services,
                GROUP_CONCAT(DISTINCT s.id) AS affected_service_ids
         FROM incidents i
         LEFT JOIN incident_services isc ON isc.incident_id = i.id
         LEFT JOIN services s            ON s.id = isc.service_id
         WHERE i.status != "resolved"
         GROUP BY i.id
         ORDER BY i.started_at DESC'
    );
    $activeIncidents = $stmtInc->fetchAll(PDO::FETCH_ASSOC);

    $coveredServiceIds = [];
    foreach ($activeIncidents as $inc) {
        if (!empty($inc['affected_service_ids'])) {
            foreach (explode(',', (string)$inc['affected_service_ids']) as $sid) {
                $coveredServiceIds[(int)trim($sid)] = true;
            }
        }
    }

    $standaloneTroubledServices = [];
    foreach ($troubledServices as $sid => $svc) {
        if (!isset($coveredServiceIds[$sid])) {
            $standaloneTroubledServices[] = $svc;
        }
    }

    $effectiveActiveIncidentsCount = count($activeIncidents) + count($standaloneTroubledServices);

    // 4. Lịch bảo trì (Maintenances)
    $stmtMaint = $pdo->query(
        'SELECT m.id, m.title, m.description, m.status, m.scheduled_at, m.expected_end, m.updated_at,
                GROUP_CONCAT(DISTINCT s.name ORDER BY s.name SEPARATOR ", ") AS affected_services,
                GROUP_CONCAT(DISTINCT s.id) AS affected_service_ids
         FROM maintenances m
         LEFT JOIN maintenance_services ms ON ms.maintenance_id = m.id
         LEFT JOIN services s              ON s.id = ms.service_id
         WHERE m.status IN ("scheduled", "in_progress")
         GROUP BY m.id
         ORDER BY (m.status = "in_progress") DESC, m.scheduled_at ASC'
    );
    $activeMaintenances = $stmtMaint->fetchAll(PDO::FETCH_ASSOC);

    $coveredMaintServiceIds = [];
    $scheduledMaintCount = 0;
    $inProgressMaintCount = 0;
    foreach ($activeMaintenances as $m) {
        if ($m['status'] === 'scheduled') {
            $scheduledMaintCount++;
        } elseif ($m['status'] === 'in_progress') {
            $inProgressMaintCount++;
        }
        if (!empty($m['affected_service_ids'])) {
            foreach (explode(',', (string)$m['affected_service_ids']) as $sid) {
                $coveredMaintServiceIds[(int)trim($sid)] = true;
            }
        }
    }

    $standaloneMaintServices = [];
    foreach ($maintenanceServices as $sid => $svc) {
        if (!isset($coveredMaintServiceIds[$sid])) {
            $standaloneMaintServices[] = $svc;
            $inProgressMaintCount++;
        }
    }

    $effectiveMaintenanceCount = count($activeMaintenances) + count($standaloneMaintServices);

    return [
        'all_services'                  => $allServices,
        'total_services'                => $totalServices,
        'operational_count'             => $operationalCount,
        'outage_count'                  => $outageCount,
        'degraded_count'                => $degradedCount,
        'troubled_services_count'       => $troubledServicesCount,
        'maintenance_services_count'    => $maintenanceServicesCount,
        'overall_status'                => $overallStatus,
        'overall_message'               => $overallMessage,
        'overall_color'                 => $overallColor,
        'avg_uptime_90d'                => $avgUptime,
        'active_incidents'              => $activeIncidents,
        'standalone_troubled_services'  => $standaloneTroubledServices,
        'effective_active_incidents'    => $effectiveActiveIncidentsCount,
        'active_maintenances'           => $activeMaintenances,
        'standalone_maint_services'     => $standaloneMaintServices,
        'effective_maintenances_count'  => $effectiveMaintenanceCount,
        'scheduled_maint_count'         => $scheduledMaintCount,
        'in_progress_maint_count'       => $inProgressMaintCount,
    ];
}
