/**
 * UTH STATUS – Interactive JavaScript Application
 * Trường Đại học Giao thông Vận tải
 *
 * Implements:
 *  - Live Polling (30s) + Realtime Countdown
 *  - Dynamic SVG Donut Chart for "x/y hoạt động"
 *  - Interactive Monthly Calendar with incident & maintenance indicators
 *  - Dynamic Service Grid with Status dots and Icons
 *  - Rich Modals for every clicked feature / title
 */

'use strict';

const API_BASE = 'api';

function formatIncidentStatusVi(st) {
  switch (String(st || '').toLowerCase()) {
    case 'investigating': return 'Đang điều tra';
    case 'identified':    return 'Đã xác định';
    case 'monitoring':    return 'Đang theo dõi';
    case 'resolved':      return 'Đã giải quyết';
    default:              return 'Đang xử lý';
  }
}

function formatIncidentSeverityVi(sev) {
  switch (String(sev || '').toLowerCase()) {
    case 'critical': return 'Nghiêm trọng';
    case 'major':    return 'Lớn';
    case 'minor':    return 'Nhẹ';
    default:         return 'Nhẹ';
  }
}
const POLL_INTERVAL = 30000; // 30s
let pollTimer = null;
let countdownTimer = null;
let countdownSeconds = 30;

// Global Cache
let systemData = null;
let currentCalendarDate = new Date();

// Bootstrap Modal Instances
let modals = {};

// ══════════════════════════════════════════════════════════════
//  INITIALIZATION
// ══════════════════════════════════════════════════════════════
document.addEventListener('DOMContentLoaded', () => {
  // Init Modals
  [
    'modalServiceDetail',
    'modalIncidentsDetail',
    'modalMaintenancesDetail',
    'modalDayEvents',
    'modalSubscribe',
    'modalRealtimeOverview',
    'modalUptimeHistory',
    'modalUserReport',
    'modalNotificationsCenter',
    'modalMyReports',
    'modalDownloadApp',
    'modalChangePassword',
    'modalCommander',
    'modalCreateIncidentQuick',
    'modalCreateMaintenanceQuick'
  ].forEach(id => {
    const el = document.getElementById(id);
    if (el) modals[id] = new bootstrap.Modal(el);
  });

  // Enable Stacked Modals management for multi-layer popups
  initStackedModals();

  // Initial Data Load
  loadStatusData();
  refreshNotificationsAndMyReports();
  loadItChannelAnnouncements();

  // Polling & Countdown
  startPolling();
  startCountdown();

  // Attach Header & Quick Actions
  document.getElementById('btnNavCalendar')?.addEventListener('click', (e) => {
    e.preventDefault();
    openMaintenancesModal();
  });

  document.getElementById('btnNavBell')?.addEventListener('click', (e) => {
    e.preventDefault();
    openNotificationsModal();
  });

  document.getElementById('btnNavDownloadApp')?.addEventListener('click', (e) => {
    e.preventDefault();
    openDownloadAppModal();
  });

  document.getElementById('cardIncidentAction')?.addEventListener('click', () => {
    openIncidentsModal();
  });

  document.getElementById('cardMaintenanceAction')?.addEventListener('click', () => {
    openMaintenancesModal();
  });

  document.getElementById('calPrevMonth')?.addEventListener('click', () => {
    currentCalendarDate.setMonth(currentCalendarDate.getMonth() - 1);
    renderCalendar();
  });

  document.getElementById('calNextMonth')?.addEventListener('click', () => {
    currentCalendarDate.setMonth(currentCalendarDate.getMonth() + 1);
    renderCalendar();
  });

  // Subscribe Form Handler
  document.getElementById('formSubscribe')?.addEventListener('submit', handleSubscribe);
  document.getElementById('subType')?.addEventListener('change', () => {
    syncSubscribeEndpointLock();
  });

  // User Incident Report Form Handler & Auto-grow Textarea & Multi-Screenshot / Conditional Wi-Fi Location / Duplicate Detection
  document.getElementById('formUserReport')?.addEventListener('submit', handleUserReportSubmit);
  document.getElementById('repServiceId')?.addEventListener('change', () => {
    syncReportLocationVisibility();
    scheduleCheckSimilarReports(true);
  });
  document.getElementById('repTitle')?.addEventListener('input', () => scheduleCheckSimilarReports(false));
  document.getElementById('btnRemoveRepScreenshot')?.addEventListener('click', resetReportScreenshot);
  document.getElementById('repDesc')?.addEventListener('input', (e) => autoGrowTextarea(e.target));
  document.getElementById('repDesc')?.addEventListener('paste', (e) => {
    setTimeout(() => autoGrowTextarea(e.target), 0);
  });
  document.getElementById('repScreenshot')?.addEventListener('change', async (e) => {
    const files = Array.from(e.target.files || []);
    if (!files.length) return;
    await handleReportScreenshotFiles(files);
    e.target.value = '';
  });
  document.getElementById('modalUserReport')?.addEventListener('paste', async (e) => {
    const items = e.clipboardData?.items || [];
    const pastedImages = [];
    for (const item of items) {
      if (item.type && item.type.startsWith('image/')) {
        const blob = item.getAsFile();
        if (blob) pastedImages.push(blob);
      }
    }
    if (pastedImages.length > 0) {
      e.preventDefault();
      await handleReportScreenshotFiles(pastedImages);
    }
  });
  document.getElementById('modalUserReport')?.addEventListener('show.bs.modal', prepareUserReportModalState);
  document.getElementById('modalUserReport')?.addEventListener('shown.bs.modal', () => {
    autoGrowTextarea(document.getElementById('repDesc'));
  });

  // Theme Switcher
  initThemeSwitcher();

  // Modern Sidebar Drawer (Mobile) & Live Search Filter & Flash Toast
  initModernSidebarDrawer();
  initServiceSearchFilter();

  const flashToast = document.getElementById('uthFlashToast');
  if (flashToast) {
    setTimeout(() => {
      flashToast.style.transition = 'opacity 0.35s ease, transform 0.35s ease';
      flashToast.style.opacity = '0';
      flashToast.style.transform = 'translateY(-8px)';
      setTimeout(() => flashToast.remove(), 380);
    }, 6000);
  }
});

function initModernSidebarDrawer() {
  const sidebar = document.getElementById('uthSidebar');
  const backdrop = document.getElementById('uthSidebarBackdrop');
  const openBtn = document.getElementById('btnMobileSidebar');
  const closeBtn = document.getElementById('btnCloseSidebar');

  if (!sidebar || !backdrop) return;

  const openDrawer = () => {
    sidebar.classList.add('is-open');
    backdrop.classList.add('show');
    document.body.style.overflow = 'hidden';
  };
  const closeDrawer = () => {
    sidebar.classList.remove('is-open');
    backdrop.classList.remove('show');
    document.body.style.overflow = '';
  };

  openBtn?.addEventListener('click', openDrawer);
  closeBtn?.addEventListener('click', closeDrawer);
  backdrop.addEventListener('click', closeDrawer);
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && sidebar.classList.contains('is-open')) {
      closeDrawer();
    }
  });

  window.closeUthSidebarDrawer = closeDrawer;
}

function handleSidebarFeature(featureId, btnEl) {
  document.querySelectorAll('.uth-sidebar-nav .uth-nav-item').forEach(el => {
    el.classList.remove('active');
  });
  if (btnEl) btnEl.classList.add('active');
  if (typeof window.closeUthSidebarDrawer === 'function') {
    window.closeUthSidebarDrawer();
  }
  handleFeatureAction(featureId);
}
window.handleSidebarFeature = handleSidebarFeature;

function initServiceSearchFilter() {
  const input = document.getElementById('serviceSearchInput');
  const clearBtn = document.getElementById('btnClearSearch');
  if (!input) return;

  const syncSearch = () => {
    const q = input.value.trim();
    if (clearBtn) {
      clearBtn.classList.toggle('visible', q.length > 0);
    }
    if (systemData && Array.isArray(systemData.services)) {
      renderLiveServicesList(systemData.services, q);
    }
  };

  input.addEventListener('input', syncSearch);
  clearBtn?.addEventListener('click', () => {
    input.value = '';
    syncSearch();
    input.focus();
  });
}

// ══════════════════════════════════════════════════════════════
//  DATA FETCHING
// ══════════════════════════════════════════════════════════════
async function loadStatusData() {
  try {
    const res = await fetch(`${API_BASE}/status.php?t=${Date.now()}`);
    if (!res.ok) throw new Error('HTTP ' + res.status);
    const data = await res.json();
    systemData = data;

    renderDonutChart(data.summary.operational_count, data.summary.total_services, data.summary.avg_uptime_90d);
    renderUptimeSparkline(data.summary.uptime_sparkline);
    renderStatusSummary(data);
    renderMetricCards(data);
    renderCalendar();

    // Render Live Services List (with active search query if any)
    const searchQuery = document.getElementById('serviceSearchInput')?.value?.trim() || '';
    renderLiveServicesList(data.services || [], searchQuery);

    // Render Status Page Feature Ecosystem & Sidebar Badges
    updateFeatureStatuses(data);
    updateSidebarBadges(data);
    renderFeatureEcosystem(STATUS_PAGE_FEATURES);

    // Update time
    const now = new Date();
    const hh = String(now.getHours()).padStart(2, '0');
    const mm = String(now.getMinutes()).padStart(2, '0');
    const updatedEl = document.getElementById('statUpdatedTime');
    if (updatedEl) updatedEl.textContent = `${hh}:${mm}`;

  } catch (err) {
    console.error('Fetch status error:', err);
  }
}

// ══════════════════════════════════════════════════════════════
//  RENDER DONUT CHART (DUAL-RING SVG) & SPARKLINE
// ══════════════════════════════════════════════════════════════
function renderDonutChart(operational, total, avgUptime = 99.9) {
  const ratioEl = document.getElementById('donutRatio');
  const pathEl  = document.getElementById('donutValuePath');
  const outerEl = document.getElementById('donutOuterPath');

  if (ratioEl) ratioEl.textContent = `${operational}/${total}`;

  if (pathEl) {
    // Inner circle r=32 => circumference = 2 * PI * 32 = 201.06
    const innerCircumference = 201.06;
    const pct = total > 0 ? Math.max(0, Math.min(1, operational / total)) : 1;
    pathEl.setAttribute('stroke-dasharray', String(innerCircumference));
    pathEl.style.strokeDashoffset = String((innerCircumference * (1 - pct)).toFixed(2));
  }

  if (outerEl) {
    // Outer circle r=42 => circumference = 2 * PI * 42 = 263.89
    const outerCircumference = 263.89;
    const upPct = Math.max(0, Math.min(1, (parseFloat(avgUptime) || 100) / 100));
    outerEl.setAttribute('stroke-dasharray', String(outerCircumference));
    outerEl.style.strokeDashoffset = String((outerCircumference * (1 - upPct)).toFixed(2));
  }
}

function renderUptimeSparkline(points) {
  const lineEl = document.getElementById('uptimeSparkLine');
  const areaEl = document.getElementById('uptimeSparkArea');
  if (!lineEl || !areaEl || !Array.isArray(points) || points.length < 2) return;

  const width = 220;
  const height = 44;
  const padTop = 6;
  const padBottom = 6;
  const minVal = Math.min(...points, 97.5);
  const maxVal = 100;
  const range = Math.max(0.5, maxVal - minVal);

  const coords = points.map((val, idx) => {
    const x = (idx / (points.length - 1)) * width;
    const norm = (val - minVal) / range;
    const y = (height - padBottom) - norm * (height - padTop - padBottom);
    return [x.toFixed(1), y.toFixed(1)];
  });

  const lineD = coords.map((pt, i) => `${i === 0 ? 'M' : 'L'}${pt[0]},${pt[1]}`).join(' ');
  const areaD = `${lineD} L${width},${height} L0,${height} Z`;

  lineEl.setAttribute('d', lineD);
  areaEl.setAttribute('d', areaD);
}

// ══════════════════════════════════════════════════════════════
//  RENDER LIVE SERVICES LIST (BETTERSTACK / LINEAR STYLE)
// ══════════════════════════════════════════════════════════════
function renderLiveServicesList(services, searchQuery = '') {
  const container = document.getElementById('liveServicesList');
  const countBadge = document.getElementById('liveServicesCountBadge');
  if (!container) return;

  const q = (searchQuery || '').toLowerCase();
  const filtered = q
    ? services.filter(s => {
        const hay = `${s.name || ''} ${s.group_name || ''} ${s.description || ''} ${s.status_label || ''}`.toLowerCase();
        return hay.includes(q);
      })
    : services;

  if (countBadge) {
    countBadge.textContent = q
      ? `${filtered.length}/${services.length} dịch vụ`
      : `${services.length} dịch vụ`;
  }

  if (!filtered.length) {
    container.innerHTML = `
      <div class="uth-services-empty">
        <i class="fa-solid fa-magnifying-glass mb-2 d-block fs-4 opacity-50"></i>
        Không tìm thấy dịch vụ nào khớp với "<strong>${escHtml(searchQuery)}</strong>".
      </div>`;
    return;
  }

  container.innerHTML = filtered.map(svc => {
    const st = svc.status || 'operational';
    let pillCls = 'is-operational';
    let pillText = 'Hoạt động';
    if (st === 'major_outage' || st === 'partial_outage') {
      pillCls = 'is-outage';
      pillText = 'Đang gặp sự cố';
    } else if (st === 'maintenance') {
      pillCls = 'is-maintenance';
      pillText = 'Đang bảo trì';
    } else if (st === 'degraded') {
      pillCls = 'is-degraded';
      pillText = 'Hiệu năng giảm';
    }

    let uptimeNum = typeof svc.uptime_90d === 'number'
      ? svc.uptime_90d
      : parseFloat(svc.uptime_90d);
    if (Number.isNaN(uptimeNum)) {
      if (Array.isArray(svc.uptime_bars) && svc.uptime_bars.length) {
        const sum = svc.uptime_bars.reduce((acc, b) => acc + (parseFloat(b.pct ?? 100) || 0), 0);
        uptimeNum = sum / svc.uptime_bars.length;
      } else {
        uptimeNum = 100;
      }
    }
    const uptimeStr = uptimeNum.toFixed(1);
    const descText = (svc.description || '').trim() || 'Dịch vụ CNTT trực thuộc Trường ĐH Giao thông Vận tải TP.HCM';
    const crowd = svc.crowd_signal || {};
    const hotspotHtml = crowd.is_hotspot
      ? `<div class="mt-1"><span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle rounded-pill" style="font-size:0.72rem;" title="Nhiều sinh viên vừa báo lỗi dù trạng thái chính thức chưa đổi"><i class="fa-solid fa-fire-flame-curved me-1"></i>Đang có ${Number(crowd.recent_affected_count)} phản ánh gần đây</span></div>`
      : '';
    const locChipsHtml = Array.isArray(crowd.top_locations) && crowd.top_locations.length
      ? `<div class="d-flex flex-wrap gap-1 mt-1">${crowd.top_locations.map(l => `<span class="badge bg-teal-soft text-teal border border-teal-subtle" style="font-size:0.7rem;"><i class="fa-solid fa-location-dot me-1"></i>${escHtml(l.location)} (${Number(l.count)})</span>`).join('')}</div>`
      : '';

    return `
      <div class="uth-service-card" role="button" tabindex="0" onclick="openServiceDetailModal(${svc.id})">
        <div class="uth-service-card-top">
          <div class="uth-service-name-line">
            <span class="uth-service-mini-icon">
              <i class="fa-solid ${escHtml(svc.icon || 'fa-server')}"></i>
            </span>
            <div class="uth-service-name">${escHtml(svc.name)}</div>
          </div>
          <span class="uth-status-pill ${pillCls}">${pillText}</span>
        </div>
        <p class="uth-service-desc">${escHtml(descText)}</p>
        ${hotspotHtml}${locChipsHtml}
        <div class="uth-service-card-foot">
          <span class="uth-service-group-tag">${escHtml(svc.group_name || 'Hệ thống chung')}</span>
          <span class="uth-service-uptime-meta">
            Ổn định <strong>${uptimeStr}%</strong>
            <i class="fa-solid fa-chevron-right ms-1" style="font-size: 0.65rem; opacity: 0.65;"></i>
          </span>
        </div>
      </div>`;
  }).join('');
}

function updateSidebarBadges(data) {
  if (!data || !data.summary) return;
  const s = data.summary;

  const rtDot = document.getElementById('sidebarBadge-realtime-monitoring');
  if (rtDot) {
    rtDot.style.backgroundColor = s.outage_count > 0 ? '#EF4444' : (s.degraded_count > 0 ? '#F59E0B' : '#10B981');
  }

  const upBadge = document.getElementById('sidebarBadge-uptime-history');
  if (upBadge && s.avg_uptime_90d !== undefined) {
    upBadge.textContent = `${s.avg_uptime_90d}%`;
  }

  const maintBadge = document.getElementById('sidebarBadge-scheduled-maintenance');
  if (maintBadge) {
    const cnt = s.upcoming_maintenances_count || 0;
    maintBadge.textContent = cnt;
    maintBadge.className = `uth-nav-badge ${cnt > 0 ? 'is-warning' : 'd-none'}`;
  }

  const cmdBadge = document.getElementById('sidebarBadge-admin-commander');
  if (cmdBadge) {
    const cnt = s.active_incidents_count || 0;
    cmdBadge.textContent = cnt;
    cmdBadge.className = `uth-nav-badge ${cnt > 0 ? 'is-danger' : 'd-none'}`;
  }
}

// ══════════════════════════════════════════════════════════════
//  RENDER SUMMARY
// ══════════════════════════════════════════════════════════════
function renderStatusSummary(data) {
  const overallMsg = document.getElementById('statGeneralMsg');
  const overallMsgText = document.getElementById('statGeneralMsgText');
  if (overallMsg) {
    const isOk = data.overall.status === 'operational';
    overallMsg.className = 'uth-status-live-pill ' + (isOk ? 'green-ok' : 'red-alert');
    const dot = overallMsg.querySelector('.uth-refresh-dot');
    if (dot) dot.style.background = isOk ? '#10B981' : '#EF4444';
    if (overallMsgText) {
      overallMsgText.textContent = data.overall.message;
    } else {
      overallMsg.textContent = data.overall.message;
    }
  }

  const setText = (id, val) => {
    const el = document.getElementById(id);
    if (el) el.textContent = val;
  };

  setText('statTotalServices', data.summary.total_services);
  setText('statOperationalCount', data.summary.operational_count);
  setText('statOutageCount', data.summary.outage_count + data.summary.degraded_count);
  setText('statAvgUptime', data.summary.avg_uptime_90d + '%');
  setText('statActiveIncidents', data.summary.active_incidents_count ?? 0);
  setText('statUpcomingMaint', data.summary.scheduled_count !== undefined ? data.summary.scheduled_count : (data.summary.upcoming_maintenances_count ?? 0));
  setText('statInProgressMaint', data.summary.in_progress_count ?? 0);
}

// ══════════════════════════════════════════════════════════════
//  RENDER 2 METRIC CARDS
// ══════════════════════════════════════════════════════════════
function renderMetricCards(data) {
  const incCount = Number(data.summary.active_incidents_count || 0);
  const maintCount = Number(data.summary.upcoming_maintenances_count || 0);
  const incNum = document.getElementById('metricIncidentsCount');
  if (incNum) incNum.textContent = incCount;
  const incCard = document.getElementById('cardIncidentAction');
  if (incCard) incCard.classList.toggle('has-alert', incCount > 0);
  const maintCard = document.getElementById('cardMaintenanceAction');
  if (maintCard) maintCard.classList.toggle('has-alert', maintCount > 0);

  const maintNum = document.getElementById('metricMaintenancesCount');
  if (maintNum) maintNum.textContent = data.summary.upcoming_maintenances_count;

  // Nav badge synced with live notifications center
  updateNotificationBellBadge();
}

// ══════════════════════════════════════════════════════════════
//  RENDER MONTHLY CALENDAR
// ══════════════════════════════════════════════════════════════
function renderCalendar() {
  const labelEl = document.getElementById('calMonthLabel');
  const tbody   = document.getElementById('calTableBody');
  if (!labelEl || !tbody) return;

  const year  = currentCalendarDate.getFullYear();
  const month = currentCalendarDate.getMonth(); // 0-based

  labelEl.textContent = `Lịch Tháng ${month + 1} ${year}`;

  const firstDayIndex = new Date(year, month, 1).getDay(); // 0 = Sunday
  const daysInMonth   = new Date(year, month + 1, 0).getDate();
  const prevDaysInMonth = new Date(year, month, 0).getDate();

  const today = new Date();
  const isCurrentMonth = (today.getFullYear() === year && today.getMonth() === month);
  const todayDateNum   = today.getDate();

  const eventsMap = systemData?.calendar_events || {};

  let html = '';
  let dayCount = 1;
  let nextMonthDay = 1;

  for (let row = 0; row < 6; row++) {
    html += '<tr>';
    for (let col = 0; col < 7; col++) {
      const cellIndex = row * 7 + col;

      if (cellIndex < firstDayIndex) {
        // Previous month days
        const prevDate = prevDaysInMonth - (firstDayIndex - cellIndex - 1);
        html += `<td class="calendar-day-cell other-month">${prevDate}</td>`;
      } else if (dayCount <= daysInMonth) {
        // Current month days
        const dateStr = `${year}-${String(month + 1).padStart(2, '0')}-${String(dayCount).padStart(2, '0')}`;
        const eventData = eventsMap[dateStr];
        const hasIncidents = eventData && eventData.incidents > 0;
        const hasMaints    = eventData && eventData.maintenances > 0;
        const hasEvents    = hasIncidents || hasMaints;
        const isToday      = isCurrentMonth && (dayCount === todayDateNum);

        let classes = 'calendar-day-cell';
        if (hasEvents) classes += ' has-events';
        if (isToday)   classes += ' is-today';

        let dotsHtml = '';
        let tagHtml = '';
        let cellTitle = '';
        if (hasIncidents && hasMaints) {
          dotsHtml = '<span class="cal-dot cal-dot-incident"></span><span class="cal-dot cal-dot-maint"></span>';
          tagHtml = `<span class="uth-cal-tag is-incident">${eventData.incidents}+${eventData.maintenances}</span>`;
          cellTitle = `${eventData.incidents} sự cố, ${eventData.maintenances} bảo trì`;
        } else if (hasIncidents) {
          dotsHtml = '<span class="cal-dot cal-dot-incident"></span>';
          tagHtml = `<span class="uth-cal-tag is-incident">${eventData.incidents}</span>`;
          cellTitle = `${eventData.incidents} sự cố`;
        } else if (hasMaints) {
          dotsHtml = '<span class="cal-dot cal-dot-maint"></span>';
          tagHtml = `<span class="uth-cal-tag is-maint">${eventData.maintenances}</span>`;
          cellTitle = `${eventData.maintenances} bảo trì`;
        }

        html += `
          <td class="${classes}" data-date="${dateStr}"${cellTitle ? ` title="${escHtml(cellTitle)}"` : ''} onclick="openDayEventsModal('${dateStr}')">
            <span class="uth-cal-day-num">${dayCount}</span>
            ${hasEvents ? `<div class="uth-cal-events-mini"><div class="uth-cal-dots-row">${dotsHtml}</div>${tagHtml}</div>` : ''}
          </td>`;
        dayCount++;
      } else {
        // Next month days
        html += `<td class="calendar-day-cell other-month">${nextMonthDay}</td>`;
        nextMonthDay++;
      }
    }
    html += '</tr>';
    if (dayCount > daysInMonth) break;
  }

  tbody.innerHTML = html;
}

// ══════════════════════════════════════════════════════════════
//  STATUS PAGE FEATURE ECOSYSTEM REGISTRY (MÀU SẮC ĐẶC TRƯNG TỪNG LOGO)
// ══════════════════════════════════════════════════════════════
const STATUS_PAGE_FEATURES = [
  {
    id: 'realtime-monitoring',
    code: 'MONITORING',
    title: 'Real-time Status',
    subtitle: 'Giám sát tức thời',
    description: 'Giám sát trạng thái hoạt động tức thời của các dịch vụ, node máy chủ và cụm ứng dụng trong toàn trường.',
    icon: 'fa-heart-pulse',
    iconColor: '#e11d48', // Màu đỏ hồng nhịp tim / sự sống (Heartbeat Pulse)
    status: 'operational',
    badgeColor: '#22c55e',
    badgeText: '',
    tooltip: 'Giám sát tức thời: Ma trận trạng thái hoạt động thời gian thực',
    actionRoute: '#realtime-monitoring',
    handler: 'openRealtimeMonitoringModal'
  },
  {
    id: 'uptime-history',
    code: 'UPTIME_SLA',
    title: 'Lịch sử & Độ ổn định',
    subtitle: 'Lịch sử & độ ổn định 90 ngày',
    description: 'Thống kê lịch sử sự cố 90 ngày, tỷ lệ ổn định tổng quan và thời gian khắc phục trung bình.',
    icon: 'fa-chart-line',
    iconColor: '#2563eb', // Màu xanh dương biểu đồ phân tích độ ổn định
    status: 'operational',
    badgeColor: '#22c55e',
    badgeText: '',
    tooltip: 'Lịch sử & độ ổn định: Báo cáo tỷ lệ ổn định 90 ngày và thời gian phục hồi',
    actionRoute: '#uptime-history',
    handler: 'openUptimeHistoryModal'
  },
  {
    id: 'scheduled-maintenance',
    code: 'MAINTENANCE',
    title: 'Lịch bảo trì',
    subtitle: 'Lịch trình bảo trì',
    description: 'Lịch trình bảo trì định kỳ, thời gian tạm ngưng dự kiến và phạm vi ảnh hưởng các phân hệ.',
    icon: 'fa-calendar-check',
    iconColor: '#d97706', // Màu vàng hổ phách lịch trình bảo dưỡng / bảo trì
    status: 'operational',
    badgeColor: '#22c55e',
    badgeText: '',
    tooltip: 'Lịch bảo trì: Danh sách kế hoạch bảo dưỡng và nâng cấp hệ thống',
    actionRoute: '#scheduled-maintenance',
    handler: 'openMaintenancesModal'
  },
  {
    id: 'automated-alerts',
    code: 'ALERTS',
    title: 'Thông báo tự động',
    subtitle: 'Thông báo tự động',
    description: 'Hệ thống thông báo tự động đa kênh qua email và các kênh liên lạc của nhà trường.',
    icon: 'fa-bell',
    iconColor: '#7c3aed', // Màu tím chuông thông báo đa kênh
    status: 'operational',
    badgeColor: '#22c55e',
    badgeText: '',
    tooltip: 'Đăng ký thông báo: Nhận cảnh báo tức thì qua email',
    actionRoute: '#automated-alerts',
    handler: 'openSubscribeModal'
  },
  {
    id: 'user-reporting',
    code: 'USER_TRIAGE',
    title: 'Báo cáo sự cố',
    subtitle: 'Báo cáo sự cố',
    description: 'Kênh tiếp nhận báo cáo lỗi từ giảng viên, sinh viên với quy trình phân loại nhanh.',
    icon: 'fa-triangle-exclamation',
    iconColor: '#ea580c', // Màu cam cảnh báo sự cố / phản ánh lỗi người dùng
    status: 'operational',
    badgeColor: '#22c55e',
    badgeText: '',
    tooltip: 'Báo cáo sự cố: Gửi phản ánh lỗi trực tiếp đến đội ngũ CNTT',
    actionRoute: '#user-reporting',
    handler: 'openUserReportingModal'
  },
  {
    id: 'my-reports',
    code: 'MY_REPORTS',
    title: 'Báo cáo đã gửi',
    subtitle: 'Báo cáo đã gửi',
    description: 'Theo dõi trạng thái xử lý theo thứ tự tiếp nhận, ghi chú phản hồi CNTT và ảnh đính kèm các sự cố bạn đã gửi.',
    icon: 'fa-clipboard-list',
    iconColor: '#0f6e66',
    status: 'operational',
    badgeColor: '#22c55e',
    badgeText: '',
    tooltip: 'Xem lại lịch sử các báo cáo sự cố đã gửi của bạn',
    actionRoute: '#my-reports',
    handler: 'openMyReportsModal'
  },
  {
    id: 'download-app',
    code: 'MOBILE_APP',
    title: 'Ứng dụng di động',
    subtitle: 'Tải ứng dụng',
    description: 'Tải trực tiếp tệp cài đặt Android hoặc cài đặt lối tắt iOS lên màn hình chính điện thoại.',
    icon: 'fa-mobile-screen-button',
    iconColor: '#0d9488',
    status: 'operational',
    badgeColor: '#22c55e',
    badgeText: '',
    tooltip: 'Tải ứng dụng cho Android & iOS',
    actionRoute: '#download-app',
    handler: 'openDownloadAppModal'
  },
  {
    id: 'admin-commander',
    code: 'COMMANDER',
    title: 'Chỉ huy sự cố',
    subtitle: 'Chỉ huy vận hành',
    description: 'Bảng điều khiển quản trị viên: phát hiện cảnh báo sớm, tạo thông báo sự cố và cập nhật tiến độ.',
    icon: 'fa-shield-halved',
    iconColor: '#0284c7', // Màu xanh lam an ninh / khiên bảo vệ trung tâm chỉ huy
    status: 'operational',
    badgeColor: '#22c55e',
    badgeText: '',
    tooltip: 'Chỉ huy sự cố: Điều phối quy trình xử lý và tổng kết sau sự cố',
    actionRoute: '#admin-commander',
    handler: 'openIncidentCommanderModal'
  }
];

// Tooltips Management
let activeBootstrapTooltips = [];
function initTooltips() {
  activeBootstrapTooltips.forEach(t => {
    try { t.dispose(); } catch (_) {}
  });
  activeBootstrapTooltips = [];

  const tooltipTriggerList = document.querySelectorAll('[data-bs-toggle="tooltip"]');
  tooltipTriggerList.forEach(el => {
    activeBootstrapTooltips.push(new bootstrap.Tooltip(el, { trigger: 'hover' }));
  });
}

/**
 * Động hóa trạng thái các Feature Card dựa trên số liệu thực tế từ MySQL
 */
function updateFeatureStatuses(data) {
  if (!data || !data.summary) return;

  const s = data.summary;

  // 1. Real-time Monitoring Status
  const featMon = STATUS_PAGE_FEATURES.find(f => f.id === 'realtime-monitoring');
  if (featMon) {
    if (s.outage_count > 0) {
      featMon.status = 'critical';
      featMon.badgeColor = '#ef4444';
      featMon.badgeText = `${s.outage_count} Sự cố`;
      featMon.tooltip = `Gián đoạn: Có ${s.outage_count} dịch vụ đang gặp sự cố`;
    } else if (s.degraded_count > 0) {
      featMon.status = 'warning';
      featMon.badgeColor = '#eab308';
      featMon.badgeText = 'Hiệu năng giảm';
      featMon.tooltip = 'Hiệu năng: Một số dịch vụ có tốc độ phản hồi chậm';
    } else {
      featMon.status = 'operational';
      featMon.badgeColor = '#22c55e';
      featMon.badgeText = '';
      featMon.tooltip = 'Tất cả các dịch vụ đang vận hành bình thường';
    }
  }

  // 2. Scheduled Maintenance Status
  const featMaint = STATUS_PAGE_FEATURES.find(f => f.id === 'scheduled-maintenance');
  if (featMaint) {
    if (s.upcoming_maintenances_count > 0) {
      featMaint.status = 'warning';
      featMaint.badgeColor = '#f59e0b';
      featMaint.badgeText = `${s.upcoming_maintenances_count} Kế hoạch`;
      featMaint.tooltip = `Bảo trì: Có ${s.upcoming_maintenances_count} kế hoạch bảo trì sắp diễn ra`;
    } else {
      featMaint.status = 'operational';
      featMaint.badgeColor = '#22c55e';
      featMaint.badgeText = '';
      featMaint.tooltip = 'Không có kế hoạch bảo trì nào trong thời gian tới';
    }
  }

  // 3. Uptime SLA Status
  const featUptime = STATUS_PAGE_FEATURES.find(f => f.id === 'uptime-history');
  if (featUptime) {
    const uptimeVal = s.avg_uptime_90d || 99.88;
    featUptime.badgeText = `Ổn định ${uptimeVal}%`;
    featUptime.tooltip = `Độ ổn định trung bình 90 ngày đạt ${uptimeVal}%`;
  }

  // 4. Incident Commander Status
  const featCmd = STATUS_PAGE_FEATURES.find(f => f.id === 'admin-commander');
  if (featCmd) {
    if (s.active_incidents_count > 0) {
      featCmd.status = 'critical';
      featCmd.badgeColor = '#ef4444';
      featCmd.badgeText = 'Đang xử lý';
      featCmd.tooltip = `Chỉ huy sự cố: Đang điều phối ${s.active_incidents_count} sự cố hệ thống`;
    } else {
      featCmd.status = 'operational';
      featCmd.badgeColor = '#22c55e';
      featCmd.badgeText = '';
      featCmd.tooltip = 'Chỉ huy sự cố: Hệ thống an toàn, đội ngũ trực 24/7';
    }
  }
}

/**
 * Render Danh sách Thẻ Chức Năng Hệ Sinh Thái (Minimal & Clean Dashboard)
 */
function renderFeatureEcosystem(features) {
  const container = document.getElementById('servicesGridContainer');
  if (!container || !features) return;

  container.innerHTML = features.map(feat => {
    const isPulse = feat.status === 'critical' ? 'pulse' : '';
    const dotBg = feat.badgeColor || '#22c55e';

    // Dòng sub-text: Bình thường hiển thị font 12px màu trung tính #64748b,
    // chỉ gắn badge nhỏ nhẹ khi có sự cố hoặc bảo trì cần cảnh báo
    let subHtml = '';
    if (feat.status === 'critical' && feat.badgeText) {
      subHtml = `<span class="service-badge-pill pill-alert"><i class="fa-solid fa-circle-exclamation me-1"></i>${escHtml(feat.badgeText)}</span>`;
    } else if (feat.status === 'warning' && feat.badgeText) {
      subHtml = `<span class="service-badge-pill pill-warn"><i class="fa-regular fa-clock me-1"></i>${escHtml(feat.badgeText)}</span>`;
    } else if (feat.badgeText) {
      subHtml = `<span class="service-badge-pill pill-success"><i class="fa-solid fa-shield-check me-1"></i>${escHtml(feat.badgeText)}</span>`;
    } else {
      subHtml = `<div class="service-card-subtitle">${escHtml(feat.subtitle)}</div>`;
    }

    return `
      <div class="service-icon-card" 
           id="card-feat-${feat.id}"
           data-bs-toggle="tooltip" 
           data-bs-placement="top" 
           data-bs-title="${escHtml(feat.tooltip)}"
           onclick="handleFeatureAction('${feat.id}')"
           role="button"
           tabindex="0">
        <span class="service-card-dot ${isPulse}" style="background-color: ${dotBg}"></span>
        <i class="fa-solid ${feat.icon} service-big-icon" style="color: ${feat.iconColor || 'var(--green-brand)'};"></i>
        <div class="service-card-name">${escHtml(feat.title)}</div>
        ${subHtml}
      </div>`;
  }).join('');

  initTooltips();
}

/**
 * Tương thích ngược: Alias cho renderServiceGrid
 */
function renderServiceGrid(services) {
  if (systemData) {
    updateFeatureStatuses(systemData);
  }
  renderFeatureEcosystem(STATUS_PAGE_FEATURES);
}

/**
 * Dispatcher kích hoạt hành động khi người dùng nhấp vào từng thẻ chức năng
 */
function handleFeatureAction(featureId) {
  const feat = STATUS_PAGE_FEATURES.find(f => f.id === featureId);
  if (!feat) return;

  const fnName = feat.handler;
  if (typeof window[fnName] === 'function') {
    window[fnName]();
  } else {
    console.warn(`Handler [${fnName}] chưa được định nghĩa.`);
  }
}

// ══════════════════════════════════════════════════════════════
//  STACKED MODALS HANDLER (Bootstrap 5 Multi-Layer Popups)
// ══════════════════════════════════════════════════════════════
function initStackedModals() {
  const baseZIndex = 1055;
  const zIndexStep = 20;

  // Khi 1 modal chuẩn bị hiển thị
  document.addEventListener('show.bs.modal', (e) => {
    const modalEl = e.target;
    // Đếm số lượng modal đang hiển thị (ngoại trừ modal hiện tại)
    const openModals = Array.from(document.querySelectorAll('.modal.show')).filter(m => m !== modalEl);
    const stackLevel = openModals.length;

    if (stackLevel > 0) {
      const modalZIndex = baseZIndex + (stackLevel * zIndexStep);
      modalEl.style.zIndex = modalZIndex;
      modalEl.setAttribute('data-stack-level', stackLevel);

      // Định vị z-index và làm dịu màu backdrop mới thêm vào
      setTimeout(() => {
        const backdrops = document.querySelectorAll('.modal-backdrop');
        if (backdrops.length > 1) {
          const topBackdrop = backdrops[backdrops.length - 1];
          topBackdrop.style.zIndex = modalZIndex - 5;
          topBackdrop.classList.add('modal-backdrop-stacked');
        }
      }, 10);
    }
  });

  // Khi modal đã hiển thị xong
  document.addEventListener('shown.bs.modal', (e) => {
    const modalEl = e.target;
    const backBtn = modalEl.querySelector('#btnBackToRealtime');
    if (backBtn) {
      const realtimeModal = document.getElementById('modalRealtimeOverview');
      const isRealtimeOpen = realtimeModal && realtimeModal.classList.contains('show');
      backBtn.style.display = isRealtimeOpen ? 'inline-flex' : 'none';
    }
  });

  // Khi 1 modal bị đóng
  document.addEventListener('hidden.bs.modal', (e) => {
    const modalEl = e.target;
    modalEl.style.zIndex = '';
    modalEl.removeAttribute('data-stack-level');

    // Nếu vẫn còn modal khác đang mở (ví dụ: modal real-time bên dưới)
    const remainingOpenModals = document.querySelectorAll('.modal.show');
    if (remainingOpenModals.length > 0) {
      // Bootstrap mặc định bỏ .modal-open khỏi body, ta phải thêm lại ngay
      document.body.classList.add('modal-open');
      document.body.style.overflow = 'hidden';
      document.body.style.paddingRight = '0';
    }
  });
}

// ══════════════════════════════════════════════════════════════
//  1. MODAL: REAL-TIME MONITORING & STATUS MATRIX
// ══════════════════════════════════════════════════════════════
function openRealtimeMonitoringModal() {
  const modalEl = document.getElementById('modalRealtimeOverview');
  if (!modalEl || !systemData) return;

  const listEl = document.getElementById('realtimeServicesList');
  const filterBadgesEl = document.getElementById('realtimeFilterBadges');

  const services = systemData.services || [];
  const summary  = systemData.summary  || {};

  // Badges count
  if (filterBadgesEl) {
    filterBadgesEl.innerHTML = `
      <span class="badge bg-success-subtle text-success border border-success-subtle px-2 py-1"><i class="fa-solid fa-circle-check me-1"></i>${summary.operational_count || 0} Hoạt động</span>
      <span class="badge bg-danger-subtle text-danger border border-danger-subtle px-2 py-1"><i class="fa-solid fa-circle-xmark me-1"></i>${summary.outage_count || 0} Sự cố</span>
      <span class="badge bg-warning-subtle text-warning border border-warning-subtle px-2 py-1"><i class="fa-solid fa-wrench me-1"></i>${summary.maintenance_count || 0} Bảo trì</span>
    `;
  }

  const statusLabels = {
    operational:    { label: 'Hoạt động tốt',      cls: 'operational' },
    degraded:       { label: 'Hiệu năng giảm',     cls: 'degraded' },
    partial_outage: { label: 'Gián đoạn 1 phần',   cls: 'partial_outage' },
    major_outage:   { label: 'Sự cố nghiêm trọng', cls: 'major_outage' },
    maintenance:    { label: 'Đang bảo trì',       cls: 'maintenance' }
  };

  listEl.innerHTML = services.map(svc => {
    const meta = statusLabels[svc.status] || statusLabels.operational;
    return `
      <div class="col-md-6 col-lg-4">
        <div class="realtime-card-item">
          <div>
            <div class="d-flex align-items-center justify-content-between mb-3">
              <span class="realtime-group-badge">
                <i class="fa-solid fa-layer-group me-1 opacity-75"></i>${escHtml(svc.group_name || 'Hệ thống')}
              </span>
              <span class="status-pill-pulse ${meta.cls}" style="font-size:0.72rem; padding: 2px 8px;">
                <span class="pulse-dot"></span><span>${meta.label}</span>
              </span>
            </div>
            <div class="d-flex align-items-center gap-2-5 mb-2">
              <div class="realtime-svc-icon-box">
                <i class="fa-solid ${svc.icon || 'fa-server'}"></i>
              </div>
              <strong class="fs-6 text-dark">${escHtml(svc.name)}</strong>
            </div>
            <p class="text-muted small mb-3" style="min-height: 38px; line-height: 1.45;">${escHtml(svc.description || '')}</p>
          </div>
          <button class="btn btn-sm btn-realtime-uptime w-100 d-flex align-items-center justify-content-center gap-1-5 shadow-2xs"
                  onclick="openServiceDetailModal(${svc.id})">
            <i class="fa-solid fa-chart-simple text-teal"></i>
            <span>Xem Biểu Đồ Độ Ổn Định 90 Ngày</span>
          </button>
        </div>
      </div>`;
  }).join('');

  modals['modalRealtimeOverview'].show();
}

// ══════════════════════════════════════════════════════════════
//  2. MODAL: UPTIME & INCIDENT HISTORY (SLA ANALYTICS)
// ══════════════════════════════════════════════════════════════
let loadedUptimeIncidents = [];
let currentUptimeFilter = 'all';

async function openUptimeHistoryModal() {
  const modalEl = document.getElementById('modalUptimeHistory');
  if (!modalEl) return;

  const timelineEl = document.getElementById('uptimeIncidentTimeline');
  if (timelineEl) {
    timelineEl.innerHTML = '<div class="text-center py-4"><i class="fa-solid fa-spinner fa-spin fa-2x text-teal mb-2"></i><div class="small text-muted">Đang phân tích số liệu SLA và lịch sử sự cố 90 ngày...</div></div>';
  }

  modals['modalUptimeHistory'].show();

  try {
    const res = await fetch(`${API_BASE}/incidents.php?per_page=50`);
    const data = await res.json();
    const rawIncidents = data.data || data.incidents || [];
    loadedUptimeIncidents = rawIncidents;

    // Tính toán số liệu thống kê SLA & MTTR
    let totalDowntimeMinutes = 0;
    let resolvedCount = 0;

    loadedUptimeIncidents.forEach(inc => {
      if (inc.status === 'resolved') {
        resolvedCount++;
      }
      if (inc.started_at && inc.resolved_at) {
        const tStart = new Date(inc.started_at.replace(' ', 'T')).getTime();
        const tEnd = new Date(inc.resolved_at.replace(' ', 'T')).getTime();
        if (!isNaN(tStart) && !isNaN(tEnd) && tEnd > tStart) {
          const diffMins = Math.round((tEnd - tStart) / 60000);
          inc._durationMinutes = diffMins;
          totalDowntimeMinutes += diffMins;
        }
      }
    });

    const totalIncidents = loadedUptimeIncidents.length;
    // Tổng số phút trong 90 ngày = 90 * 24 * 60 = 129,600 phút
    const totalPeriodMinutes = 90 * 24 * 60;
    const effectiveDowntime = totalDowntimeMinutes > 0 ? totalDowntimeMinutes : (totalIncidents * 45);
    const calculatedSla = Math.max(99.00, Math.min(100.00, ((totalPeriodMinutes - effectiveDowntime) / totalPeriodMinutes) * 100)).toFixed(2);
    
    const avgMttrMins = resolvedCount > 0 ? Math.round(totalDowntimeMinutes / resolvedCount) : 58;
    const avgMttrText = avgMttrMins >= 60 
      ? `${Math.floor(avgMttrMins / 60)} giờ ${avgMttrMins % 60} phút` 
      : `${avgMttrMins} phút`;
    const availableHours = (90 * 24 - Math.round(effectiveDowntime / 60)).toLocaleString('vi-VN');

    // Cập nhật 4 thẻ KPI
    const slaEl = document.getElementById('uptimeKpiSla');
    if (slaEl) slaEl.textContent = `${calculatedSla}%`;

    const totalEl = document.getElementById('uptimeTotalIncidents');
    if (totalEl) totalEl.textContent = totalIncidents;

    const mttrEl = document.getElementById('uptimeKpiMttr');
    if (mttrEl) mttrEl.textContent = avgMttrText;

    const hrsEl = document.getElementById('uptimeKpiHours');
    if (hrsEl) hrsEl.textContent = `${availableHours}h`;

    // Render Filter Tabs
    renderUptimeFilterTabs();

    // Render Timeline
    renderUptimeIncidentTimeline('all');

  } catch (e) {
    console.error('Error fetching uptime incidents:', e);
    if (timelineEl) {
      timelineEl.innerHTML = '<div class="alert alert-danger small"><i class="fa-solid fa-circle-exclamation me-1"></i>Không thể tải dữ liệu lịch sử sự cố. Vui lòng kiểm tra phiên đăng nhập và thử lại.</div>';
    }
  }
}

function renderUptimeFilterTabs() {
  const tabsContainer = document.getElementById('uptimeIncidentFilterTabs');
  if (!tabsContainer) return;

  const countAll = loadedUptimeIncidents.length;
  const countCrit = loadedUptimeIncidents.filter(i => i.severity === 'critical').length;
  const countMajor = loadedUptimeIncidents.filter(i => i.severity === 'major').length;
  const countMinor = loadedUptimeIncidents.filter(i => i.severity === 'minor').length;

  const tabs = [
    { key: 'all', label: `Tất cả (${countAll})` },
    { key: 'critical', label: `Critical (${countCrit})` },
    { key: 'major', label: `Major (${countMajor})` },
    { key: 'minor', label: `Minor (${countMinor})` }
  ];

  tabsContainer.innerHTML = tabs.map(t => {
    const isActive = currentUptimeFilter === t.key;
    const btnCls = isActive ? 'btn-teal' : 'btn-outline-teal';
    return `<button type="button" class="btn btn-xs ${btnCls}" onclick="filterUptimeIncidents('${t.key}', this)">${t.label}</button>`;
  }).join('');
}

function filterUptimeIncidents(severityKey, btnEl) {
  currentUptimeFilter = severityKey;
  renderUptimeFilterTabs();
  renderUptimeIncidentTimeline(severityKey);
}

function renderUptimeIncidentTimeline(severityKey) {
  const timelineEl = document.getElementById('uptimeIncidentTimeline');
  if (!timelineEl) return;

  const filtered = severityKey === 'all'
    ? loadedUptimeIncidents
    : loadedUptimeIncidents.filter(i => i.severity === severityKey);

  if (filtered.length === 0) {
    timelineEl.innerHTML = `
      <div class="p-4 rounded-3 border text-center bg-white shadow-sm my-2">
        <i class="fa-solid fa-shield-heart fa-2x text-teal mb-2"></i>
        <div class="fw-700 text-dark">Không có sự cố nào thuộc phân loại này trong 90 ngày qua.</div>
        <div class="small text-muted mt-1">Toàn bộ dịch vụ vận hành ổn định và đạt cam kết chất lượng SLA.</div>
      </div>`;
    return;
  }

  const severityBadges = {
    critical: '<span class="badge bg-danger text-white"><i class="fa-solid fa-circle-exclamation me-1"></i>Rất nghiêm trọng (Critical)</span>',
    major:    '<span class="badge bg-warning-subtle text-warning border border-warning-subtle"><i class="fa-solid fa-triangle-exclamation me-1"></i>Nghiêm trọng (Major)</span>',
    minor:    '<span class="badge bg-info-subtle text-info border border-info-subtle"><i class="fa-solid fa-circle-info me-1"></i>Sự cố nhẹ (Minor)</span>'
  };

  const statusProgressBadge = {
    investigating: '<span class="badge bg-danger-subtle text-danger border border-danger-subtle">Đang điều tra</span>',
    identified:    '<span class="badge bg-warning-subtle text-warning border border-warning-subtle">Đã tìm ra nguyên nhân</span>',
    monitoring:    '<span class="badge bg-info-subtle text-info border border-info-subtle">Đang giám sát</span>',
    resolved:      '<span class="badge bg-success-subtle text-success border border-success-subtle">Đã xử lý hoàn tất</span>'
  };

  timelineEl.innerHTML = filtered.map(inc => {
    const sevBadge = severityBadges[inc.severity] || severityBadges.minor;
    const isResolved = inc.status === 'resolved';
    const statusPill = isResolved
      ? '<span class="badge bg-success-subtle text-success border border-success-subtle"><i class="fa-solid fa-check me-1"></i>Đã khắc phục hoàn tất</span>'
      : '<span class="badge bg-danger-subtle text-danger border border-danger-subtle"><i class="fa-solid fa-spinner fa-spin me-1"></i>Đang trong tiến trình xử lý</span>';

    // Tính thời gian xử lý
    let durationText = '';
    if (inc._durationMinutes) {
      const h = Math.floor(inc._durationMinutes / 60);
      const m = inc._durationMinutes % 60;
      durationText = h > 0 ? `${h} giờ ${m > 0 ? m + ' phút' : ''}` : `${m} phút`;
    }

    // Border màu theo severity
    const borderAccent = inc.severity === 'critical' ? 'border-danger' : (inc.severity === 'major' ? 'border-warning' : 'border-info');

    // Badges dịch vụ ảnh hưởng
    const affectedServicesHtml = (inc.affected_services || 'Toàn bộ hệ thống')
      .split(',')
      .map(s => `<span class="badge bg-teal-soft text-teal border border-teal-subtle me-1"><i class="fa-solid fa-server me-1"></i>${escHtml(s.trim())}</span>`)
      .join('');

    // Dòng thời gian chi tiết các bước cập nhật
    const updatesHtml = (inc.updates && inc.updates.length > 0) ? inc.updates.map((u, idx) => {
      const stBadge = statusProgressBadge[u.status] || `<span class="badge bg-secondary-subtle text-dark">${formatIncidentStatusVi(u.status)}</span>`;
      return `
        <div class="ps-3 border-start border-2 border-teal py-1 mb-2 position-relative">
          <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 small">
            <div>${stBadge}</div>
            <div class="text-muted"><i class="fa-regular fa-clock me-1"></i>${u.created_at}</div>
          </div>
          <div class="small text-dark mt-1" style="line-height:1.45;">${escHtml(u.message)}</div>
        </div>`;
    }).join('') : '';

    return `
      <div class="p-3 rounded-3 border mb-3 bg-white shadow-sm border-start border-4 ${borderAccent}">
        <div class="d-flex align-items-start justify-content-between flex-wrap gap-2 mb-2">
          <div>
            <div class="d-flex align-items-center gap-2 mb-1 flex-wrap">
              ${sevBadge}
              ${statusPill}
            </div>
            <h6 class="fw-700 text-dark mb-1 fs-6">${escHtml(inc.title)}</h6>
          </div>
        </div>

        <div class="d-flex flex-wrap gap-3 small text-muted bg-light p-2 rounded-2 mb-2">
          <div><i class="fa-regular fa-calendar-check me-1 text-secondary"></i>Bắt đầu: <strong>${inc.started_at}</strong></div>
          ${inc.expected_resolved_at && !inc.resolved_at ? `<div><i class="fa-regular fa-clock me-1 text-warning"></i>Dự kiến xong (ETA): <strong class="text-dark">${escHtml(inc.expected_resolved_at)}</strong></div>` : ''}
          ${inc.resolved_at ? `<div><i class="fa-solid fa-flag-checkered me-1 text-success"></i>Đã đóng: <strong>${inc.resolved_at}</strong></div>` : ''}
          ${durationText ? `<div><i class="fa-solid fa-stopwatch me-1 text-primary"></i>Khắc phục sau: <strong class="text-dark">${durationText}</strong></div>` : ''}
        </div>
        ${inc.workaround_note ? `<div class="small p-2 px-3 rounded-2 mb-2 border border-teal-subtle bg-teal-soft text-dark"><i class="fa-solid fa-lightbulb me-1 text-warning"></i><strong>Hướng dẫn tạm trong lúc chờ:</strong> ${escHtml(inc.workaround_note)}</div>` : ''}

        <div class="small mb-2 d-flex align-items-center flex-wrap gap-1">
          <span class="text-secondary fw-600 me-1">Dịch vụ ảnh hưởng:</span>
          ${affectedServicesHtml}
        </div>

        ${updatesHtml ? `
          <div class="mt-2 pt-2 border-top">
            <div class="small fw-700 text-secondary mb-2"><i class="fa-solid fa-list-check me-1 text-teal"></i>Tiến trình kỹ thuật:</div>
            <div class="ms-1">${updatesHtml}</div>
          </div>` : ''}
      </div>`;
  }).join('');
}

// ══════════════════════════════════════════════════════════════
//  3. MODAL: USER INCIDENT REPORTING (TRIAGE FORM)
// ══════════════════════════════════════════════════════════════
const MAX_REPORT_SCREENSHOTS = 5;
let repScreenshots = [];
let repScreenshotDataUrl = '';

function autoGrowTextarea(el) {
  if (!el) return;
  el.style.resize = 'none';
  el.style.overflowY = 'hidden';
  el.style.height = 'auto';
  el.style.height = Math.max(el.scrollHeight, 86) + 'px';
}

function syncReportLocationVisibility() {
  const selectEl   = document.getElementById('repServiceId');
  const locGroup   = document.getElementById('repLocationGroup');
  const locInput   = document.getElementById('repLocation');
  if (!selectEl || !locGroup || !locInput) return;

  const selectedOpt = selectEl.options[selectEl.selectedIndex];
  const labelText   = selectedOpt ? (selectedOpt.textContent || '') : '';
  const isWifiSvc   = /wifi|wi-fi|eduroam/i.test(labelText);

  if (isWifiSvc) {
    locGroup.classList.remove('d-none');
    locInput.required = true;
  } else {
    locGroup.classList.add('d-none');
    locInput.required = false;
    locInput.value = '';
  }
}

function resetReportScreenshot() {
  repScreenshots = [];
  repScreenshotDataUrl = '';
  const fileEl = document.getElementById('repScreenshot');
  if (fileEl) fileEl.value = '';
  renderReportScreenshotPreviews();
}

function removeReportScreenshotAt(index) {
  if (index >= 0 && index < repScreenshots.length) {
    repScreenshots.splice(index, 1);
  }
  repScreenshotDataUrl = repScreenshots[0] || '';
  renderReportScreenshotPreviews();
}

function renderReportScreenshotPreviews() {
  const wrapEl  = document.getElementById('repScreenshotPreviewWrap');
  const gridEl  = document.getElementById('repScreenshotPreviewGrid');
  const badgeEl = document.getElementById('repScreenshotCountBadge');
  if (!wrapEl || !gridEl) return;

  repScreenshotDataUrl = repScreenshots[0] || '';
  if (badgeEl) badgeEl.textContent = `${repScreenshots.length}/${MAX_REPORT_SCREENSHOTS}`;

  if (!repScreenshots.length) {
    gridEl.innerHTML = '';
    wrapEl.classList.add('d-none');
    return;
  }

  gridEl.innerHTML = repScreenshots.map((src, idx) => `
    <div class="col-6 col-sm-4">
      <div class="position-relative border rounded bg-white p-1 h-100 d-flex align-items-center justify-content-center" style="min-height: 92px;">
        <img src="${src}" alt="Ảnh lỗi ${idx + 1}" class="img-fluid rounded" style="max-height: 110px; width: 100%; object-fit: cover;" />
        <button type="button" class="btn btn-sm btn-danger position-absolute top-0 end-0 m-1 rounded-circle d-inline-flex align-items-center justify-content-center p-0" style="width: 22px; height: 22px; font-size: 12px; line-height: 1;" onclick="removeReportScreenshotAt(${idx})" title="Xóa ảnh ${idx + 1}" aria-label="Xóa ảnh ${idx + 1}">&times;</button>
      </div>
    </div>
  `).join('');
  wrapEl.classList.remove('d-none');
}

function readBlobAsDataUrl(file) {
  return new Promise((resolve, reject) => {
    const reader = new FileReader();
    reader.onload = () => resolve(String(reader.result || ''));
    reader.onerror = () => reject(new Error('Không thể đọc tệp ảnh.'));
    reader.readAsDataURL(file);
  });
}

async function compressScreenshotToDataUrl(file) {
  const rawUrl = await readBlobAsDataUrl(file);
  return new Promise((resolve) => {
    const img = new Image();
    img.onload = () => {
      try {
        const maxSide = 1280;
        let { width, height } = img;
        if (width > maxSide || height > maxSide) {
          const ratio = Math.min(maxSide / width, maxSide / height);
          width = Math.max(1, Math.round(width * ratio));
          height = Math.max(1, Math.round(height * ratio));
        }
        const canvas = document.createElement('canvas');
        canvas.width = width;
        canvas.height = height;
        const ctx = canvas.getContext('2d');
        if (!ctx) {
          resolve(rawUrl);
          return;
        }
        ctx.drawImage(img, 0, 0, width, height);
        resolve(canvas.toDataURL('image/jpeg', 0.82));
      } catch {
        resolve(rawUrl);
      }
    };
    img.onerror = () => resolve(rawUrl);
    img.src = rawUrl;
  });
}

async function handleReportScreenshotFiles(files) {
  const feedback = document.getElementById('repFeedback');
  const warnings = [];

  for (const file of files) {
    if (repScreenshots.length >= MAX_REPORT_SCREENSHOTS) {
      warnings.push(`Chỉ được đính kèm tối đa ${MAX_REPORT_SCREENSHOTS} ảnh chụp màn hình.`);
      break;
    }
    if (!file || !file.type || !file.type.startsWith('image/')) {
      warnings.push('Đã bỏ qua tệp không phải hình ảnh (chỉ hỗ trợ PNG, JPG, WEBP, GIF).');
      continue;
    }
    if (file.size > 5 * 1024 * 1024) {
      warnings.push(`Ảnh "${file.name || 'dán từ clipboard'}" vượt quá 5MB.`);
      continue;
    }

    try {
      const compressedUrl = await compressScreenshotToDataUrl(file);
      if (compressedUrl) {
        repScreenshots.push(compressedUrl);
      }
    } catch {
      warnings.push(`Không thể đọc ảnh "${file.name || 'dán từ clipboard'}".`);
    }
  }

  renderReportScreenshotPreviews();
  if (feedback && warnings.length > 0) {
    feedback.innerHTML = `<div class="alert alert-warning py-2 small mb-2">${warnings.map(escHtml).join('<br>')}</div>`;
  } else if (feedback && feedback.querySelector('.alert-warning')) {
    feedback.replaceChildren();
  }
}

let similarCheckTimer = null;
let similarCheckSeq = 0;

function clearSimilarReportsBox() {
  if (similarCheckTimer) {
    clearTimeout(similarCheckTimer);
    similarCheckTimer = null;
  }
  const box = document.getElementById('repSimilarAlertBox');
  if (box) {
    box.classList.add('d-none');
    box.replaceChildren();
  }
}

function scheduleCheckSimilarReports(immediate = false) {
  if (similarCheckTimer) {
    clearTimeout(similarCheckTimer);
    similarCheckTimer = null;
  }
  const delay = immediate ? 0 : 280;
  similarCheckTimer = setTimeout(() => {
    checkSimilarOpenReports();
  }, delay);
}

async function checkSimilarOpenReports() {
  const box = document.getElementById('repSimilarAlertBox');
  const fieldsEl = document.getElementById('repFields');
  if (!box || (fieldsEl && fieldsEl.hidden)) return;

  const serviceEl = document.getElementById('repServiceId');
  const titleEl = document.getElementById('repTitle');
  const emailEl = document.getElementById('repEmail');

  const serviceId = serviceEl ? serviceEl.value.trim() : '';
  const titleVal = titleEl ? titleEl.value.trim() : '';
  const emailVal = emailEl ? emailEl.value.trim() : '';

  if (!serviceId && titleVal.length < 4) {
    box.classList.add('d-none');
    box.replaceChildren();
    return;
  }

  const seq = ++similarCheckSeq;
  const params = new URLSearchParams();
  if (serviceId) params.set('service_id', serviceId);
  if (titleVal) params.set('title', titleVal);
  if (emailVal) params.set('email', emailVal);

  try {
    const res = await fetch(`api/check_similar_reports.php?${params.toString()}`, { cache: 'no-store' });
    if (seq !== similarCheckSeq || !res.ok) return;
    const json = await res.json();
    if (seq !== similarCheckSeq || !json.success) return;

    const activeList = Array.isArray(json.active_incidents) ? json.active_incidents : [];
    const similarList = Array.isArray(json.similar_reports) ? json.similar_reports : [];

    if (!activeList.length && !similarList.length) {
      box.classList.add('d-none');
      box.replaceChildren();
      return;
    }

    let html = '';

    if (activeList.length > 0) {
      html += `
        <div class="alert alert-danger py-2 px-3 small mb-2">
          <div class="fw-700 mb-1"><i class="fa-solid fa-bullhorn me-1"></i>Dịch vụ này đang có sự cố chính thức được IT xử lý</div>
          ${activeList.map((inc) => `
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-1">
              <span>• <strong>${escHtml(inc.title)}</strong> <span class="text-muted">(${escHtml(inc.status_label)})</span></span>
              ${inc.started_fmt ? `<span class="text-muted" style="font-size:0.75rem;">Từ ${escHtml(inc.started_fmt)}</span>` : ''}
            </div>
          `).join('')}
        </div>`;
    }

    if (similarList.length > 0) {
      html += `
        <div class="border border-warning-subtle rounded-3 p-3 bg-warning-subtle">
          <div class="fw-700 small text-dark mb-1">
            <i class="fa-solid fa-users-viewfinder me-1 text-warning-emphasis"></i>Phát hiện ${similarList.length} báo cáo sự cố tương tự đang mở
          </div>
          <div class="small text-muted mb-2">Để tránh trùng lặp hàng đợi FIFO, nếu bạn gặp cùng lỗi hãy bấm <strong>"Tôi cũng gặp lỗi này (+1)"</strong> — hệ thống vẫn gửi thông báo cho bạn khi IT xử lý xong.</div>
          <div class="d-flex flex-column gap-2">
            ${similarList.map((r) => {
              const btnHtml = r.is_original_reporter
                ? `<span class="badge bg-secondary-subtle text-secondary-emphasis border px-2 py-1">Bạn là người báo</span>`
                : (r.already_joined
                    ? `<span class="badge bg-success-subtle text-success border border-success-subtle px-2 py-1"><i class="fa-solid fa-check me-1"></i>Đã báo cùng</span>`
                    : `<button type="button" class="btn btn-sm btn-warning fw-700 text-dark text-nowrap" onclick="joinExistingIncidentReport(${Number(r.id)}, this)"><i class="fa-solid fa-hand-point-up me-1"></i>Tôi cũng gặp lỗi này (+1)</button>`);
              return `
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 p-2 rounded-2 bg-white border">
                  <div class="flex-grow-1" style="min-width: 180px;">
                    <div class="d-flex align-items-center flex-wrap gap-1 mb-1">
                      <span class="badge bg-dark-subtle text-dark-emphasis">FIFO ${escHtml(r.fifo_rank || '-')}</span>
                      <span class="badge ${Number(r.affected_count) >= 5 ? 'bg-danger-subtle text-danger border border-danger-subtle' : 'bg-info-subtle text-info-emphasis border border-info-subtle'}">
                        <i class="fa-solid fa-users me-1"></i>${Number(r.affected_count) || 1} người bị ảnh hưởng
                      </span>
                      ${r.is_strong_match ? '<span class="badge bg-warning text-dark">Khớp rất cao</span>' : ''}
                    </div>
                    <div class="fw-600 small text-dark">${escHtml(r.title)}</div>
                    <div class="text-muted" style="font-size:0.75rem;">#${Number(r.id)} • ${escHtml(r.service_name)} • ${escHtml(r.created_at_fmt || '')}</div>
                  </div>
                  <div>${btnHtml}</div>
                </div>`;
            }).join('')}
          </div>
        </div>`;
    }

    box.innerHTML = html;
    box.classList.remove('d-none');
  } catch {
    // Im lặng khi kiểm tra nền lỗi mạng
  }
}

async function joinExistingIncidentReport(reportId, btnEl) {
  const feedback = document.getElementById('repFeedback');
  const nameEl = document.getElementById('repName');
  const emailEl = document.getElementById('repEmail');
  const codeEl = document.getElementById('repStudentCode');
  const descEl = document.getElementById('repDesc');
  const submitBtn = document.getElementById('btnSubmitReport');

  if (btnEl) {
    btnEl.disabled = true;
    btnEl.innerHTML = '<i class="fa-solid fa-spinner fa-spin me-1"></i>Đang ghi nhận...';
  }

  try {
    const res = await fetch('api/join_incident_report.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        report_id: reportId,
        supporter_name: nameEl ? nameEl.value.trim() : '',
        supporter_email: emailEl ? emailEl.value.trim() : '',
        student_code: codeEl ? codeEl.value.trim() : '',
        note: descEl ? descEl.value.trim().slice(0, 240) : ''
      })
    });
    const json = await res.json();

    if (res.ok && json.success) {
      if (feedback) {
        feedback.innerHTML = `
          <div class="alert alert-success mt-3 mb-0">
            <p class="fw-700 mb-2"><i class="fa-solid fa-users me-2"></i>Đã ghi nhận bạn cùng gặp sự cố</p>
            <p class="small mb-2">${escHtml(json.message || '')}</p>
            <dl class="row small mb-0">
              <dt class="col-sm-4">Mã báo cáo gốc</dt><dd class="col-sm-8 fw-700">#${escHtml(json.report_id)} (FIFO ${escHtml(json.fifo_rank || '-')})</dd>
              <dt class="col-sm-4">Người bị ảnh hưởng</dt><dd class="col-sm-8 fw-700 text-danger">${escHtml(json.affected_count)} người</dd>
              <dt class="col-sm-4">Dịch vụ</dt><dd class="col-sm-8 mb-0">${escHtml(json.service_name || '')}</dd>
            </dl>
          </div>`;
      }
      document.getElementById('formUserReport')?.reset();
      resetReportScreenshot();
      clearSimilarReportsBox();
      syncReportLocationVisibility();
      autoGrowTextarea(document.getElementById('repDesc'));
      const fieldsEl = document.getElementById('repFields');
      if (fieldsEl) fieldsEl.hidden = true;
      if (submitBtn) submitBtn.hidden = true;
      refreshNotificationsAndMyReports();
    } else {
      if (feedback) {
        feedback.innerHTML = `<div class="alert alert-danger py-2 small">${escHtml(json.error || 'Không thể ghi nhận báo cùng.')}</div>`;
      }
      if (btnEl) {
        btnEl.disabled = false;
        btnEl.innerHTML = '<i class="fa-solid fa-hand-point-up me-1"></i>Tôi cũng gặp lỗi này (+1)';
      }
    }
  } catch {
    if (feedback) {
      feedback.innerHTML = '<div class="alert alert-danger py-2 small">Không thể kết nối đến máy chủ.</div>';
    }
    if (btnEl) {
      btnEl.disabled = false;
      btnEl.innerHTML = '<i class="fa-solid fa-hand-point-up me-1"></i>Tôi cũng gặp lỗi này (+1)';
    }
  }
}

function prepareUserReportModalState() {
  const fieldsEl = document.getElementById('repFields');
  const btnEl    = document.getElementById('btnSubmitReport');
  const feedEl   = document.getElementById('repFeedback');
  if (fieldsEl) fieldsEl.hidden = false;
  if (btnEl) {
    btnEl.hidden = false;
    btnEl.disabled = false;
  }
  if (feedEl) feedEl.replaceChildren();

  const u = window.UTH_CURRENT_USER || {};
  const isStudent = (window.CURRENT_USER_ROLE || u.role || 'student') === 'student';
  const nameEl = document.getElementById('repName');
  const emailEl = document.getElementById('repEmail');
  const codeEl = document.getElementById('repStudentCode');

  if (isStudent) {
    if (nameEl) {
      if (u.name) nameEl.value = u.name;
      nameEl.readOnly = true;
      nameEl.classList.add('bg-body-secondary');
    }
    if (emailEl) {
      if (u.email) emailEl.value = u.email;
      emailEl.readOnly = true;
      emailEl.classList.add('bg-body-secondary');
    }
    if (codeEl) {
      if (u.username && u.username !== 'admin') codeEl.value = u.username;
      codeEl.readOnly = true;
      codeEl.classList.add('bg-body-secondary');
    }
  } else {
    if (nameEl && !nameEl.value.trim() && u.name) nameEl.value = u.name;
    if (emailEl && !emailEl.value.trim() && u.email) emailEl.value = u.email;
    if (codeEl && !codeEl.value.trim() && u.username && u.username !== 'admin') {
      codeEl.value = u.username;
    }
  }

  resetReportScreenshot();
  clearSimilarReportsBox();
  syncReportLocationVisibility();
  autoGrowTextarea(document.getElementById('repDesc'));
}

function openUserReportingModal() {
  const modalEl = document.getElementById('modalUserReport');
  if (!modalEl) return;

  // Điền dropdown dịch vụ
  const selectEl = document.getElementById('repServiceId');
  if (selectEl && systemData && systemData.services) {
    selectEl.innerHTML = '<option value="">-- Toàn bộ hệ thống / Chưa rõ --</option>' +
      systemData.services.map(s => `<option value="${s.id}">${escHtml(s.name)}</option>`).join('');
  }

  prepareUserReportModalState();
  modals['modalUserReport'].show();
}

async function handleUserReportSubmit(e) {
  e.preventDefault();

  const nameEl        = document.getElementById('repName');
  const studentCodeEl = document.getElementById('repStudentCode');
  const emailEl       = document.getElementById('repEmail');
  const locationEl    = document.getElementById('repLocation');
  const serviceEl     = document.getElementById('repServiceId');
  const sevEl         = document.getElementById('repSeverity');
  const titleEl       = document.getElementById('repTitle');
  const descEl        = document.getElementById('repDesc');
  const feedback      = document.getElementById('repFeedback');
  const btn           = document.getElementById('btnSubmitReport');
  if (btn.disabled || btn.hidden) return;

  const isLocRequired = Boolean(locationEl && locationEl.required);
  const locationVal   = locationEl ? locationEl.value.trim() : '';

  const payload = {
    reporter_name:   nameEl.value.trim(),
    student_code:    studentCodeEl ? studentCodeEl.value.trim() : '',
    reporter_email:  emailEl.value.trim(),
    location:        locationVal || (isLocRequired ? '' : 'Hệ thống trực tuyến'),
    service_id:      serviceEl.value ? parseInt(serviceEl.value, 10) : null,
    severity:        sevEl.value,
    title:           titleEl.value.trim(),
    description:     descEl.value.trim(),
    screenshots:     repScreenshots.slice(0, MAX_REPORT_SCREENSHOTS),
    screenshot_data: repScreenshots[0] || null
  };

  if (!payload.reporter_name || !payload.reporter_email || !payload.title || !payload.description || (isLocRequired && !locationVal)) {
    feedback.innerHTML = '<div class="alert alert-warning py-2 small">Vui lòng điền đầy đủ các thông tin bắt buộc (*).</div>';
    return;
  }

  btn.disabled = true;
  feedback.replaceChildren();
  btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin me-1"></i>Đang gửi báo cáo…';

  try {
    const res = await fetch('api/report_incident.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload)
    });
    const json = await res.json();

    if (res.ok && json.success) {
      const statusLabel = json.status === 'pending' ? 'Chờ xử lý' : (json.status === 'in_progress' ? 'Đang xử lý' : json.status);
      const isMerged = Boolean(json.merged);
      const affectedLine = Number(json.affected_count) > 1
        ? `<dt class="col-sm-4">Người bị ảnh hưởng</dt><dd class="col-sm-8 fw-700 text-danger">${escHtml(json.affected_count)} người</dd>`
        : '';
      const heading = isMerged
        ? `<p class="fw-700 mb-2"><i class="fa-solid fa-code-merge me-2" aria-hidden="true"></i>Đã gộp vào báo cáo sự cố sẵn có #${escHtml(json.report_id)}</p><p class="small mb-2">${escHtml(json.message || '')}</p>`
        : `<p class="fw-700 mb-2"><i class="fa-solid fa-circle-check me-2" aria-hidden="true"></i>Đã tiếp nhận báo cáo sự cố</p>`;
      feedback.innerHTML = `
          <div class="alert ${isMerged ? 'alert-info' : 'alert-success'} mt-3 mb-0">
          ${heading}
          <dl class="row small mb-0">
            <dt class="col-sm-4">Mã báo cáo</dt><dd class="col-sm-8 fw-700">#${escHtml(json.report_id)}${json.fifo_rank ? ` (FIFO ${escHtml(json.fifo_rank)})` : ''}</dd>
            ${affectedLine}
            <dt class="col-sm-4">Trạng thái</dt><dd class="col-sm-8">${escHtml(statusLabel)}</dd>
            <dt class="col-sm-4">Dịch vụ</dt><dd class="col-sm-8 mb-0">${escHtml(json.service_name)}</dd>
          </dl>
        </div>`;
      document.getElementById('formUserReport').reset();
      resetReportScreenshot();
      clearSimilarReportsBox();
      syncReportLocationVisibility();
      autoGrowTextarea(document.getElementById('repDesc'));
      document.getElementById('repFields').hidden = true;
      btn.hidden = true;
      refreshNotificationsAndMyReports();
    } else {
      feedback.innerHTML = `<div class="alert alert-danger py-2 small">${escHtml(json.error || 'Lỗi khi gửi báo cáo.')}</div>`;
    }
  } catch (err) {
    feedback.innerHTML = '<div class="alert alert-danger py-2 small">Không thể kết nối đến máy chủ.</div>';
  } finally {
    btn.disabled = false;
    btn.innerHTML = '<i class="fa-solid fa-paper-plane me-1"></i>Gửi Báo Cáo Sự Cố';
  }
}

// ══════════════════════════════════════════════════════════════
//  4. MODAL: INCIDENT COMMANDER (ADMIN CONTROL OVERVIEW)
// ══════════════════════════════════════════════════════════════
function openIncidentCommanderModal() {
  const modalEl = document.getElementById('modalCommander');
  if (!modalEl || !systemData) return;

  const alertBox = document.getElementById('commanderActiveAlertBox');
  const activeInc = systemData.active_incidents || [];

  if (activeInc.length > 0) {
    alertBox.innerHTML = `
      <div class="p-3 rounded border border-danger bg-danger-subtle text-danger">
        <div class="d-flex align-items-center justify-content-between mb-2">
          <strong class="fs-6"><i class="fa-solid fa-triangle-exclamation me-2"></i>CẢNH BÁO SỰ CỐ ĐANG KÍCH HOẠT</strong>
          <span class="badge bg-danger text-white">Đang điều tra</span>
        </div>
        <div class="fw-700 mb-1 text-dark">${escHtml(activeInc[0].title)}</div>
        <div class="small text-muted">Dịch vụ ảnh hưởng: <strong>${escHtml(activeInc[0].affected_services)}</strong> &bull; Ghi nhận lúc: ${activeInc[0].started_at}</div>
      </div>`;
  } else {
    alertBox.innerHTML = `
      <div class="p-3 rounded border border-success bg-success-subtle text-success">
        <div class="d-flex align-items-center gap-2">
          <i class="fa-solid fa-circle-check fa-lg"></i>
          <div>
            <strong>Toàn bộ hệ thống trong tầm kiểm soát</strong>
            <div class="small text-muted">Không phát hiện sự cố khẩn cấp. Chỉ số vận hành bình thường.</div>
          </div>
        </div>
      </div>`;
  }

  modals['modalCommander'].show();
}

// ══════════════════════════════════════════════════════════════
//  HELPER: FORMAT DOWNTIME
// ══════════════════════════════════════════════════════════════
function formatDowntime(mins) {
  mins = parseInt(mins, 10) || 0;
  if (mins === 0) return '0m';
  if (mins < 60) return `${mins}m`;
  const hours = Math.floor(mins / 60);
  const remainingMins = mins % 60;
  if (remainingMins === 0) return `${hours}h`;
  return `${hours}h ${remainingMins}m`;
}

// ══════════════════════════════════════════════════════════════
//  MODAL: SERVICE DETAIL & 90 DAYS UPTIME (DATADOG / STATUSPAGE STYLE)
// ══════════════════════════════════════════════════════════════
async function openServiceDetailModal(serviceId) {
  const modalEl = document.getElementById('modalServiceDetail');
  if (!modalEl) return;

  const titleEl    = document.getElementById('svcModalTitle');
  const badgeEl    = document.getElementById('svcModalStatusBadge');
  const groupSubEl = document.getElementById('svcModalGroupSub');
  const iconBoxEl  = document.getElementById('svcModalIconBox');
  const bodyEl     = document.getElementById('svcModalBody');
  const footerEl   = document.getElementById('svcModalFooter');
  const backBtn    = document.getElementById('btnBackToRealtime');

  // Kiểm tra nếu modal Real-time bên dưới đang mở thì hiện nút 'Quay lại danh sách'
  const realtimeModal = document.getElementById('modalRealtimeOverview');
  const isRealtimeOpen = realtimeModal && realtimeModal.classList.contains('show');
  if (backBtn) {
    backBtn.style.display = isRealtimeOpen ? 'inline-flex' : 'none';
  }

  // Trạng thái chờ nạp dữ liệu
  if (titleEl) titleEl.textContent = 'Đang tải thông tin dịch vụ…';
  if (badgeEl) badgeEl.innerHTML = '';
  if (groupSubEl) groupSubEl.textContent = '';
  if (iconBoxEl) iconBoxEl.innerHTML = '<i class="fa-solid fa-circle-notch fa-spin fs-4 text-teal"></i>';
  if (bodyEl) {
    bodyEl.innerHTML = `
      <div class="text-center py-5">
        <div class="spinner-border text-teal mb-3" role="status" style="width: 2.5rem; height: 2.5rem;"></div>
        <div class="text-muted small fw-500">Đang đồng bộ dữ liệu độ ổn định 90 ngày...</div>
      </div>`;
  }
  if (footerEl) footerEl.innerHTML = '';

  // Hiển thị modal Uptime ngay lập tức (sẽ tự động nằm đè lên lớp trên nhờ Stacked Modal Handler)
  modals['modalServiceDetail'].show();

  try {
    const res = await fetch(`${API_BASE}/uptime.php?service_id=${serviceId}`);
    const data = await res.json();
    if (!res.ok) throw new Error(data.error || 'Lỗi tải dữ liệu dịch vụ');

    const svc       = data.service   || {};
    const summary   = data.summary   || {};
    const daily     = data.daily     || [];
    const incidents = data.incidents || [];

    // ── 1. Cập nhật Header & Avatar ─────────────────────────
    if (titleEl) titleEl.textContent = svc.name || 'Dịch vụ';
    if (iconBoxEl) {
      iconBoxEl.innerHTML = `<i class="fa-solid ${svc.icon || 'fa-server'} fs-4 text-teal"></i>`;
    }

    const statusConfig = {
      operational:    { label: 'Hoạt động tốt',        cls: 'operational',    color: '#10b981' },
      degraded:       { label: 'Hiệu năng giảm',       cls: 'degraded',       color: '#f59e0b' },
      partial_outage: { label: 'Gián đoạn một phần',  cls: 'partial_outage', color: '#f97316' },
      major_outage:   { label: 'Sự cố nghiêm trọng',   cls: 'major_outage',   color: '#ef4444' },
      maintenance:    { label: 'Đang bảo trì',         cls: 'maintenance',    color: '#3b82f6' }
    };
    const statusMeta = statusConfig[svc.status] || statusConfig.operational;

    if (badgeEl) {
      badgeEl.innerHTML = `
        <span class="status-pill-pulse ${statusMeta.cls}">
          <span class="pulse-dot"></span>
          <span>${statusMeta.label}</span>
        </span>`;
    }

    if (groupSubEl) {
      groupSubEl.innerHTML = `
        <div class="d-flex align-items-center flex-wrap gap-2">
          <span class="badge bg-light text-secondary border">${escHtml(svc.group_name || 'Hệ thống')}</span>
          <span>Mã dịch vụ: <code>#${svc.id}</code></span>
        </div>
        ${svc.description ? `<div class="text-secondary mt-1 lh-sm">${escHtml(svc.description)}</div>` : ''}
      `;
    }

    // ── 2. Thẻ số liệu tổng quan (Stats Cards - Flat Minimalist) ──
    const avgUptime      = parseFloat(summary.avg_uptime_pct || 100).toFixed(2);
    const totalIncidents = parseInt(summary.total_incidents_90d, 10) || 0;
    const totalDowntime  = parseInt(summary.total_downtime_minutes, 10) || 0;

    const statsCardsHtml = `
      <div class="row g-3 mb-4">
        <!-- Card 1: Uptime TB -->
        <div class="col-12 col-md-4">
          <div class="stats-card-minimal h-100">
            <div class="d-flex align-items-center justify-content-between mb-2">
              <span class="stats-card-label">Độ ổn định TB (90 ngày)</span>
              <div class="stats-card-icon-box text-teal bg-teal-subtle-box">
                <i class="fa-solid fa-chart-line"></i>
              </div>
            </div>
            <div class="stats-card-value text-teal">${avgUptime}%</div>
            <div class="stats-card-meta">
              ${avgUptime >= 99.5 
                ? '<i class="fa-solid fa-circle-check text-success me-1"></i>Đạt chuẩn ổn định (≥ 99.5%)' 
                : '<i class="fa-solid fa-circle-exclamation text-warning me-1"></i>Dưới ngưỡng ổn định'}
            </div>
          </div>
        </div>

        <!-- Card 2: Số sự cố -->
        <div class="col-6 col-md-4">
          <div class="stats-card-minimal h-100">
            <div class="d-flex align-items-center justify-content-between mb-2">
              <span class="stats-card-label">Tổng số sự cố</span>
              <div class="stats-card-icon-box ${totalIncidents > 0 ? 'text-danger bg-danger-subtle-box' : 'text-success bg-success-subtle-box'}">
                <i class="fa-solid fa-triangle-exclamation"></i>
              </div>
            </div>
            <div class="stats-card-value ${totalIncidents > 0 ? 'text-danger' : 'text-success'}">${totalIncidents}</div>
            <div class="stats-card-meta">
              ${totalIncidents === 0 ? 'Không có gián đoạn' : `${totalIncidents} sự cố trong 90 ngày`}
            </div>
          </div>
        </div>

        <!-- Card 3: Thời gian gián đoạn -->
        <div class="col-6 col-md-4">
          <div class="stats-card-minimal h-100">
            <div class="d-flex align-items-center justify-content-between mb-2">
              <span class="stats-card-label">Thời gian gián đoạn</span>
              <div class="stats-card-icon-box ${totalDowntime > 0 ? 'text-warning bg-warning-subtle-box' : 'text-success bg-success-subtle-box'}">
                <i class="fa-regular fa-clock"></i>
              </div>
            </div>
            <div class="stats-card-value ${totalDowntime > 0 ? 'text-warning' : 'text-dark'}">${formatDowntime(totalDowntime)}</div>
            <div class="stats-card-meta">
              Tổng thời gian tạm ngưng
            </div>
          </div>
        </div>
      </div>
    `;

    // ── 3. Biểu đồ thanh 90 ngày (90-day Uptime Bars + Bootstrap Tooltips) ──
    const barsHtml = daily.map(d => {
      const pct = parseFloat(d.uptime_pct);
      const incCount = parseInt(d.incident_count, 10) || 0;
      let barClass = 'bar-emerald';
      let dotColor = '#10b981';
      let statusDesc = 'Hoạt động bình thường (100%)';

      if (pct < 90 || incCount > 0) {
        barClass = 'bar-rose';
        dotColor = '#ef4444';
        statusDesc = `Sự cố gián đoạn (${pct}%) • ${incCount} sự cố`;
      } else if (pct < 99.5) {
        barClass = 'bar-amber';
        dotColor = '#f59e0b';
        statusDesc = `Hiệu năng suy giảm (${pct}%)`;
      }

      // Format Ngày: DD/MM/YYYY
      const parts = d.date.split('-');
      const formattedDate = parts.length === 3 ? `${parts[2]}/${parts[1]}/${parts[0]}` : d.date;
      const tooltipContent = `<div class='text-start'><strong>Ngày: ${formattedDate}</strong><br><span style='color:${dotColor}'>● ${statusDesc}</span></div>`;

      return `<div class="uptime-bar-col ${barClass}" 
                   data-bs-toggle="tooltip" 
                   data-bs-html="true" 
                   data-bs-placement="top" 
                   data-bs-custom-class="utc-bar-tooltip" 
                   title="${tooltipContent.replace(/"/g, '&quot;')}"></div>`;
    }).join('');

    const todayDay = daily.length > 0 ? daily[daily.length - 1] : { uptime_pct: 100 };
    const todayPct = parseFloat(todayDay.uptime_pct).toFixed(0);

    const barsSectionHtml = `
      <div class="mb-4">
        <div class="d-flex align-items-center justify-content-between mb-2">
          <h6 class="fw-700 text-dark small text-uppercase mb-0 d-flex align-items-center gap-2">
            <i class="fa-solid fa-chart-simple text-teal"></i>
            <span>Biểu đồ độ ổn định 90 ngày liên tiếp</span>
          </h6>
          <span class="small text-muted">90 ngày qua</span>
        </div>

        <div class="uptime-bars-wrapper p-2 bg-light-subtle rounded border">
          <div class="uptime-bars-container">${barsHtml}</div>
        </div>

        <div class="d-flex align-items-center justify-content-between text-muted small mt-2 px-1 fw-500" style="font-size:0.78rem;">
          <span><i class="fa-regular fa-calendar me-1"></i>90 ngày trước</span>
          <span class="text-secondary d-none d-sm-inline">Độ ổn định: <strong class="text-teal">${avgUptime}%</strong></span>
          <span>Hôm nay (${todayPct}%) <i class="fa-solid fa-circle-check text-success ms-1"></i></span>
        </div>
      </div>
    `;

    // ── 4. Nhật ký Sự cố 90 ngày (Incident History Tab / List) ──
    let incidentsSectionHtml = '';
    if (incidents.length === 0) {
      incidentsSectionHtml = `
        <div class="incident-history-block pt-3 border-top">
          <div class="d-flex align-items-center justify-content-between mb-3">
            <h6 class="fw-700 text-dark mb-0 d-flex align-items-center gap-2">
              <i class="fa-solid fa-clock-rotate-left text-teal"></i>
              <span>Nhật ký Sự cố & Gián đoạn (90 ngày)</span>
            </h6>
            <span class="badge bg-success-subtle text-success border border-success-subtle small px-2 py-1">
              <i class="fa-solid fa-check me-1"></i>Ổn định 100%
            </span>
          </div>

          <div class="empty-incident-box text-center py-4 px-3 rounded-3 border border-dashed bg-white">
            <div class="d-inline-flex align-items-center justify-content-center p-3 rounded-circle bg-success-subtle text-success mb-2 shadow-xs">
              <i class="fa-solid fa-circle-check fs-3"></i>
            </div>
            <div class="fw-700 text-dark">Không ghi nhận sự cố nào trong 90 ngày qua</div>
            <div class="text-muted small mt-1 max-w-md mx-auto">
              Dịch vụ hoạt động ổn định, liên tục đáp ứng các chỉ tiêu chất lượng và cam kết SLA của Trường Đại học Giao thông Vận tải.
            </div>
          </div>
        </div>
      `;
    } else {
      const incidentItems = incidents.map(inc => {
        const isResolved = inc.status === 'resolved';
        const sevClass = {
          critical: 'bg-danger text-white',
          major:    'bg-danger-subtle text-danger border border-danger-subtle',
          minor:    'bg-warning-subtle text-warning-emphasis border border-warning-subtle'
        }[inc.severity] || 'bg-secondary text-white';

        return `
          <div class="incident-item-card p-3 rounded-3 border bg-white shadow-2xs mb-2">
            <div class="d-flex align-items-start justify-content-between gap-2 flex-wrap mb-2">
              <div class="d-flex align-items-center gap-2 flex-wrap">
                <span class="badge ${sevClass} small px-2">${formatIncidentSeverityVi(inc.severity)}</span>
                <strong class="text-dark fs-6">${escHtml(inc.title)}</strong>
              </div>
              <span class="badge ${isResolved ? 'bg-success-subtle text-success border border-success-subtle' : 'bg-danger-subtle text-danger border border-danger-subtle'} px-2 py-1 small">
                <i class="fa-solid ${isResolved ? 'fa-circle-check' : 'fa-spinner fa-spin'} me-1"></i>${isResolved ? 'Đã khắc phục' : 'Đang xử lý'}
              </span>
            </div>
            <div class="d-flex align-items-center gap-3 text-muted small flex-wrap mb-2">
              <span><i class="fa-regular fa-clock me-1"></i>Bắt đầu: ${inc.started_at}</span>
              ${inc.resolved_at ? `<span><i class="fa-solid fa-check-double text-success me-1"></i>Khắc phục: ${inc.resolved_at}</span>` : ''}
              ${inc.duration_minutes ? `<span><i class="fa-solid fa-stopwatch text-warning me-1"></i>Thời gian: ${formatDowntime(inc.duration_minutes)}</span>` : ''}
            </div>
            ${inc.latest_update ? `
              <div class="p-2-5 rounded bg-light-subtle border-start border-3 border-teal small text-secondary">
                <i class="fa-regular fa-comment-dots text-teal me-1"></i>${escHtml(inc.latest_update)}
              </div>` : ''}
          </div>
        `;
      }).join('');

      incidentsSectionHtml = `
        <div class="incident-history-block pt-3 border-top">
          <div class="d-flex align-items-center justify-content-between mb-3">
            <h6 class="fw-700 text-dark mb-0 d-flex align-items-center gap-2">
              <i class="fa-solid fa-clock-rotate-left text-teal"></i>
              <span>Nhật ký Sự cố & Gián đoạn (90 ngày)</span>
            </h6>
            <span class="badge bg-danger-subtle text-danger border border-danger-subtle small px-2 py-1">
              ${incidents.length} sự cố ghi nhận
            </span>
          </div>
          <div class="incident-list-container">${incidentItems}</div>
        </div>
      `;
    }

    bodyEl.innerHTML = statsCardsHtml + barsSectionHtml + incidentsSectionHtml;

    // ── 5. Footer Quick Actions (Theo phân quyền người dùng) ──
    if (footerEl) {
      const userRole = window.CURRENT_USER_ROLE || 'student';
      const isPrivileged = userRole === 'admin';

      if (isPrivileged) {
        footerEl.innerHTML = `
          <div class="d-flex align-items-center gap-2">
            <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle px-2 py-1">
              <i class="fa-solid fa-user-shield me-1"></i>Thao tác nhanh quản trị
            </span>
            <span class="small text-muted d-none d-md-inline">Phân quyền Quản trị / Biên tập</span>
          </div>
          <div class="d-flex align-items-center gap-2">
            <a href="admin/index.php#tab-services" class="btn btn-sm btn-outline-teal d-inline-flex align-items-center gap-1" target="_blank">
              <i class="fa-solid fa-pen-to-square"></i><span>Cấu hình dịch vụ</span>
            </a>
          </div>
        `;
      } else {
        footerEl.innerHTML = `
          <div class="small text-muted d-flex align-items-center gap-2">
            <i class="fa-solid fa-circle-check text-success"></i>
            <span>Dữ liệu giám sát trực tuyến 24/7 từ Trung tâm CNTT UTH.</span>
          </div>
        `;
      }
    }

    // ── 6. Kích hoạt Bootstrap Tooltips cho 90 thanh ─────────
    const tooltipEls = bodyEl.querySelectorAll('[data-bs-toggle="tooltip"]');
    tooltipEls.forEach(el => new bootstrap.Tooltip(el, { trigger: 'hover' }));

  } catch (err) {
    if (bodyEl) {
      bodyEl.innerHTML = `
        <div class="alert alert-danger d-flex align-items-center gap-2 my-4">
          <i class="fa-solid fa-triangle-exclamation fs-4"></i>
          <div>${escHtml(err.message)}</div>
        </div>`;
    }
  }
}

// ══════════════════════════════════════════════════════════════
//  MODAL: INCIDENTS DETAIL
// ══════════════════════════════════════════════════════════════
async function openIncidentsModal() {
  modals['modalIncidentsDetail'].show();
  const listEl = document.getElementById('incidentsModalList');
  listEl.innerHTML = '<div class="text-center py-4"><i class="fa-solid fa-spinner fa-spin fa-2x text-teal"></i></div>';

  try {
    const res = await fetch(`${API_BASE}/incidents.php?per_page=20`);
    const json = await res.json();
    const incidents = json.data || [];

    if (incidents.length === 0) {
      listEl.innerHTML = '<div class="text-center py-4 text-muted"><i class="fa-solid fa-circle-check text-success fa-2x mb-2"></i><br>Không có sự cố nào được ghi nhận.</div>';
      return;
    }

    listEl.innerHTML = incidents.map(inc => {
      const isResolved = inc.status === 'resolved';
      const statusBadge = isResolved ? 'badge-operational' : 'badge-major_outage';
      const statusLabel = formatIncidentStatusVi(inc.status);

      const updatesHtml = (inc.updates || []).map(u => `
        <div class="timeline-item">
          <span class="timeline-dot ${u.status === 'resolved' ? 'resolved' : 'active'}"></span>
          <div class="d-flex justify-content-between small text-muted">
            <span class="fw-700 text-secondary">${formatIncidentStatusVi(u.status)}</span>
            <span>${u.created_at}</span>
          </div>
          <div class="mt-1 text-dark small">${escHtml(u.message)}</div>
        </div>`).join('');

      return `
        <div class="border rounded p-3 mb-3 bg-white shadow-sm">
          <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
            <div>
              <h6 class="fw-700 mb-1 text-danger"><i class="fa-solid fa-triangle-exclamation me-1"></i>${escHtml(inc.title)}</h6>
              <div class="small text-muted">
                <i class="fa-solid fa-server me-1"></i>Dịch vụ: <strong>${escHtml(inc.affected_services || 'Tất cả')}</strong>
                &bull; Bắt đầu: ${inc.started_at}
                ${inc.expected_resolved_at ? ` &bull; <span class="text-warning-emphasis"><i class="fa-regular fa-clock me-1"></i>ETA: <strong>${escHtml(inc.expected_resolved_at)}</strong></span>` : ''}
              </div>
              ${inc.workaround_note ? `<div class="small mt-1 p-2 rounded bg-teal-soft border border-teal-subtle text-dark"><i class="fa-solid fa-lightbulb me-1 text-warning"></i><strong>Hướng dẫn tạm:</strong> ${escHtml(inc.workaround_note)}</div>` : ''}
            </div>
            <span class="utc-badge-status ${statusBadge}">${statusLabel}</span>
          </div>
          ${updatesHtml ? `<div class="mt-3 pt-2 border-top">${updatesHtml}</div>` : ''}
        </div>`;
    }).join('');

  } catch (err) {
    listEl.innerHTML = `<div class="alert alert-danger">${err.message}</div>`;
  }
}

// ══════════════════════════════════════════════════════════════
//  MODAL: MAINTENANCES DETAIL
// ══════════════════════════════════════════════════════════════
let loadedMaintenancesData = { all: [], upcoming: [], past: [], counts: {} };
let currentMaintenanceTab = 'all';

async function openMaintenancesModal() {
  modals['modalMaintenancesDetail'].show();
  const listEl = document.getElementById('maintenancesModalList');
  if (listEl) {
    listEl.innerHTML = '<div class="text-center py-4"><i class="fa-solid fa-spinner fa-spin fa-2x text-teal mb-2"></i><div class="small text-muted">Đang tải danh sách kế hoạch bảo trì...</div></div>';
  }

  try {
    const res = await fetch(`${API_BASE}/maintenances.php?tab=all&limit=50`);
    const json = await res.json();
    
    loadedMaintenancesData = {
      all: json.data || [],
      upcoming: json.upcoming || [],
      past: json.past || [],
      counts: json.counts || {
        total: (json.data || []).length,
        in_progress: (json.data || []).filter(m => m.status === 'in_progress').length,
        scheduled: (json.data || []).filter(m => m.status === 'scheduled').length,
        past: (json.past || []).length
      }
    };

    // Cập nhật 3 thẻ KPI
    const inProgEl = document.getElementById('maintKpiInProgress');
    if (inProgEl) inProgEl.textContent = loadedMaintenancesData.counts.in_progress || 0;

    const upcomEl = document.getElementById('maintKpiUpcoming');
    if (upcomEl) upcomEl.textContent = loadedMaintenancesData.counts.scheduled || 0;

    const compEl = document.getElementById('maintKpiCompleted');
    if (compEl) compEl.textContent = loadedMaintenancesData.counts.past || 0;

    // Render Filter Tabs
    renderMaintenanceFilterTabs();

    // Render Danh sách
    renderMaintenanceModalList('all');

  } catch (err) {
    console.error('Error fetching maintenances:', err);
    if (listEl) {
      listEl.innerHTML = `<div class="alert alert-danger small"><i class="fa-solid fa-circle-exclamation me-1"></i>${err.message || 'Không thể tải dữ liệu bảo trì. Vui lòng thử lại sau.'}</div>`;
    }
  }
}

function renderMaintenanceFilterTabs() {
  const tabsContainer = document.getElementById('maintenanceFilterTabs');
  if (!tabsContainer) return;

  const totalAll = loadedMaintenancesData.all.length;
  const totalUpcoming = loadedMaintenancesData.upcoming.length;
  const totalPast = loadedMaintenancesData.past.length;

  const tabs = [
    { key: 'all', label: `Tất cả (${totalAll})` },
    { key: 'upcoming', label: `Sắp tới & Đang diễn ra (${totalUpcoming})` },
    { key: 'past', label: `Đã xong (${totalPast})` }
  ];

  tabsContainer.innerHTML = tabs.map(t => {
    const isActive = currentMaintenanceTab === t.key;
    const btnCls = isActive ? 'btn-teal' : 'btn-outline-teal';
    return `<button type="button" class="btn btn-xs ${btnCls}" onclick="filterMaintenancesTab('${t.key}', this)">${t.label}</button>`;
  }).join('');
}

function filterMaintenancesTab(tabKey, btnEl) {
  currentMaintenanceTab = tabKey;
  renderMaintenanceFilterTabs();
  renderMaintenanceModalList(tabKey);
}

function renderMaintenanceModalList(tabKey) {
  const listEl = document.getElementById('maintenancesModalList');
  if (!listEl) return;

  let items = [];
  if (tabKey === 'upcoming') {
    items = loadedMaintenancesData.upcoming;
  } else if (tabKey === 'past') {
    items = loadedMaintenancesData.past;
  } else {
    items = loadedMaintenancesData.all;
  }

  if (items.length === 0) {
    listEl.innerHTML = `
      <div class="text-center py-4 bg-white rounded-3 border p-4 shadow-sm my-2">
        <i class="fa-solid fa-calendar-check text-success fa-2x mb-2"></i>
        <div class="fw-700 text-dark">Không có kế hoạch bảo trì nào trong danh mục này.</div>
        <div class="small text-muted mt-1">Toàn bộ hệ thống kỹ thuật đang vận hành ổn định 24/7.</div>
      </div>`;
    return;
  }

  listEl.innerHTML = items.map(m => {
    const isProgress = m.status === 'in_progress';
    const isCompleted = m.status === 'completed';

    // Status Pill
    let badgeHtml = '';
    let borderAccent = 'border-teal';
    if (isProgress) {
      badgeHtml = '<span class="utc-badge-status badge-maintenance"><i class="fa-solid fa-spinner fa-spin me-1"></i>Đang tiến hành trực tiếp</span>';
      borderAccent = 'border-warning';
    } else if (isCompleted) {
      badgeHtml = '<span class="utc-badge-status badge-operational"><i class="fa-solid fa-check me-1"></i>Đã hoàn thành</span>';
      borderAccent = 'border-success';
    } else {
      badgeHtml = '<span class="badge bg-primary-subtle text-primary border border-primary-subtle px-2 py-1"><i class="fa-regular fa-calendar-clock me-1"></i>Đã lên lịch</span>';
      borderAccent = 'border-teal';
    }

    // Thời lượng bảo trì
    let durationText = '';
    if (m.scheduled_at && m.expected_end) {
      const tStart = new Date(m.scheduled_at.replace(' ', 'T')).getTime();
      const tEnd = new Date(m.expected_end.replace(' ', 'T')).getTime();
      if (!isNaN(tStart) && !isNaN(tEnd) && tEnd > tStart) {
        const diffMins = Math.round((tEnd - tStart) / 60000);
        const h = Math.floor(diffMins / 60);
        const remM = diffMins % 60;
        durationText = h > 0 ? `${h} giờ ${remM > 0 ? remM + ' phút' : ''}` : `${diffMins} phút`;
      }
    }

    // Badges dịch vụ ảnh hưởng
    const affectedChips = (m.affected_services || 'Toàn trường / Toàn hệ thống')
      .split(',')
      .map(s => `<span class="badge bg-teal-soft text-teal border border-teal-subtle me-1"><i class="fa-solid fa-server me-1"></i>${escHtml(s.trim())}</span>`)
      .join('');

    return `
      <div class="border rounded-3 p-3 mb-3 bg-white shadow-sm border-start border-4 ${borderAccent}">
        <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
          <h6 class="fw-700 mb-0 fs-6 text-dark">
            <i class="fa-solid fa-screwdriver-wrench me-2 text-teal"></i>${escHtml(m.title)}
          </h6>
          <div>${badgeHtml}</div>
        </div>

        ${isProgress ? `
          <div class="alert alert-warning py-2 px-3 small mb-2 d-flex align-items-center gap-2">
            <i class="fa-solid fa-triangle-exclamation text-warning fs-5"></i>
            <div><strong>Cửa sổ bảo trì đang diễn ra:</strong> Một số chức năng thuộc dịch vụ dưới đây có thể gián đoạn tạm thời trong khung giờ này.</div>
          </div>` : ''}

        <p class="small text-secondary mb-2" style="line-height:1.45;">${escHtml(m.description || 'Bảo trì định kỳ hệ thống.')}</p>

        <div class="d-flex flex-wrap gap-3 small text-muted bg-light p-2 rounded-2 mb-2">
          <div><i class="fa-regular fa-clock me-1 text-secondary"></i>Bắt đầu: <strong>${m.scheduled_at}</strong></div>
          <div><i class="fa-solid fa-hourglass-end me-1 text-secondary"></i>Dự kiến xong: <strong>${m.expected_end}</strong></div>
          ${durationText ? `<div><i class="fa-solid fa-stopwatch me-1 text-primary"></i>Thời lượng: <strong class="text-dark">${durationText}</strong></div>` : ''}
        </div>

        <div class="small d-flex align-items-center flex-wrap gap-1">
          <span class="text-secondary fw-600 me-1">Dịch vụ ảnh hưởng:</span>
          ${affectedChips}
        </div>
      </div>`;
  }).join('');
}

// ══════════════════════════════════════════════════════════════
//  MODAL: DAY EVENTS IN CALENDAR
// ══════════════════════════════════════════════════════════════
function openDayEventsModal(dateStr) {
  const modalEl = document.getElementById('modalDayEvents');
  const titleEl = document.getElementById('dayEventsModalTitle');
  const bodyEl  = document.getElementById('dayEventsModalBody');
  if (!modalEl) return;

  const eventsMap = systemData?.calendar_events || {};
  const ev = eventsMap[dateStr];

  titleEl.innerHTML = `<i class="fa-regular fa-calendar-days me-2" style="color:var(--teal-primary)"></i>Sự kiện ngày ${dateStr}`;

  if (!ev || (!ev.incidents && !ev.maintenances)) {
    bodyEl.innerHTML = `
      <div class="text-center py-4 text-muted">
        <i class="fa-solid fa-circle-check text-success fa-2x mb-2"></i>
        <div>Không có sự cố hoặc lịch bảo trì nào ghi nhận trong ngày ${dateStr}.</div>
        <div class="small text-success mt-1">Toàn bộ hệ thống hoạt động ổn định 100%.</div>
      </div>`;
  } else {
    let html = '';
    if (ev.incidents > 0) {
      html += `
        <div class="alert alert-danger mb-3">
          <div class="fw-700 mb-1"><i class="fa-solid fa-triangle-exclamation me-1"></i>Có ${ev.incidents} sự cố trong ngày:</div>
          <div class="small">${escHtml(ev.incident_titles || 'Sự cố hệ thống')}</div>
        </div>`;
    }
    if (ev.maintenances > 0) {
      html += `
        <div class="alert alert-warning mb-3">
          <div class="fw-700 mb-1"><i class="fa-solid fa-wrench me-1"></i>Có ${ev.maintenances} kế hoạch bảo trì:</div>
          <div class="small">${escHtml(ev.maintenance_titles || 'Bảo trì kỹ thuật')}</div>
        </div>`;
    }
    bodyEl.innerHTML = html;
  }

  modals['modalDayEvents'].show();
}

// ══════════════════════════════════════════════════════════════
//  MODAL: SUBSCRIBE FOR NOTIFICATIONS
// ══════════════════════════════════════════════════════════════
function syncSubscribeEndpointLock() {
  const typeEl = document.getElementById('subType');
  const endpointEl = document.getElementById('subEndpoint');
  const hintEl = document.getElementById('subEndpointHint');
  if (!typeEl || !endpointEl) return;

  const ownEmail = (window.UTH_CURRENT_USER?.email || '').trim();
  if (typeEl.value === 'email') {
    endpointEl.placeholder = 'vd: annv0123@ut.edu.vn';
    if (ownEmail !== '') {
      endpointEl.value = ownEmail;
      endpointEl.readOnly = true;
      endpointEl.classList.add('bg-body-secondary');
      if (hintEl) hintEl.textContent = 'Mặc định sử dụng và cố định theo email tài khoản đang đăng nhập của bạn.';
    } else {
      endpointEl.readOnly = false;
      endpointEl.classList.remove('bg-body-secondary');
      if (hintEl) hintEl.textContent = 'Nhập địa chỉ email của bạn để nhận thông báo tự động.';
    }
  } else {
    endpointEl.readOnly = false;
    endpointEl.classList.remove('bg-body-secondary');
    endpointEl.placeholder = 'https://hooks.slack.com/services/...';
    if (ownEmail !== '' && endpointEl.value.trim() === ownEmail) {
      endpointEl.value = '';
    }
    if (hintEl) hintEl.textContent = 'Nhập liên kết Slack Incoming Webhook của bạn.';
  }
}

function openSubscribeModal(prefillService = '') {
  document.getElementById('subFeedback').innerHTML = '';
  const typeEl = document.getElementById('subType');
  if (typeEl) {
    typeEl.value = 'email';
  }
  syncSubscribeEndpointLock();
  if (prefillService) {
    document.getElementById('subNote').textContent = `Đăng ký nhận thông báo sự cố cho dịch vụ "${prefillService}". Hệ thống sẽ gửi email xác nhận — nhấn nút "Xác nhận đăng ký" trong email để hoàn tất.`;
  } else {
    document.getElementById('subNote').textContent = 'Hệ thống sẽ gửi email xác nhận đăng ký tới hộp thư của bạn. Vui lòng mở email và nhấn nút "Xác nhận đăng ký" để hoàn tất.';
  }
  modals['modalSubscribe'].show();
}

async function handleSubscribe(e) {
  e.preventDefault();
  const type     = document.getElementById('subType').value;
  const endpoint = document.getElementById('subEndpoint').value.trim();
  const feedback = document.getElementById('subFeedback');
  const btn      = document.getElementById('btnSubmitSub');

  if (!endpoint) {
    feedback.innerHTML = '<div class="alert alert-warning py-1 small">Vui lòng nhập Email hoặc Webhook Slack.</div>';
    return;
  }

  btn.disabled = true;
  btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin me-1"></i>Đang đăng ký…';

  try {
    const res = await fetch('api/subscribe.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ type, endpoint })
    });
    const json = await res.json();

    if (res.ok && json.success) {
      if (json.verified) {
        feedback.innerHTML = `<div class="alert alert-success py-2 small"><i class="fa-solid fa-circle-check me-1"></i>${escHtml(json.message || '')}</div>`;
      } else if (type === 'email' || json.requires_email_confirmation) {
        feedback.innerHTML = `
          <div class="alert alert-info py-2 px-3 small mb-0">
            <div class="fw-bold mb-1">
              <i class="fa-solid fa-envelope-circle-check me-1"></i>Kiểm tra hộp thư để xác nhận đăng ký
            </div>
            <div>${escHtml(json.message || 'Vui lòng mở email xác nhận và nhấn nút "Xác nhận đăng ký" để hoàn tất.')}</div>
            <div class="text-muted mt-1" style="font-size:11.5px;">Nếu chưa thấy email sau 1–2 phút, vui lòng kiểm tra thư mục Spam hoặc Quảng cáo.</div>
          </div>`;
      } else if (json.verification_url) {
        const extraHtml = `<div class="mt-2 pt-2 border-top"><a href="${escHtml(json.verification_url)}" target="_blank" class="btn btn-sm btn-success w-100 text-white"><i class="fa-solid fa-circle-check me-1"></i>Xác nhận kênh Slack ngay</a></div>`;
        feedback.innerHTML = `<div class="alert alert-success py-2 small"><i class="fa-solid fa-circle-check me-1"></i>${escHtml(json.message || '')}${extraHtml}</div>`;
      } else {
        feedback.innerHTML = `<div class="alert alert-success py-2 small"><i class="fa-solid fa-circle-check me-1"></i>${escHtml(json.message || '')}</div>`;
      }
      if (type === 'email' && (window.UTH_CURRENT_USER?.email || '').trim() !== '') {
        syncSubscribeEndpointLock();
      } else {
        document.getElementById('subEndpoint').value = '';
      }
    } else {
      feedback.innerHTML = `<div class="alert alert-danger py-2 small">${escHtml(json.error || 'Lỗi đăng ký.')}</div>`;
    }
  } catch {
    feedback.innerHTML = '<div class="alert alert-danger py-2 small">Lỗi kết nối máy chủ.</div>';
  } finally {
    btn.disabled = false;
    btn.innerHTML = 'Đăng ký ngay';
  }
}

// ══════════════════════════════════════════════════════════════
//  COUNTDOWN & POLLING
// ══════════════════════════════════════════════════════════════
function startCountdown() {
  countdownSeconds = POLL_INTERVAL / 1000;
  const el = document.getElementById('statCountdown');
  if (el) el.textContent = countdownSeconds;

  clearInterval(countdownTimer);
  countdownTimer = setInterval(() => {
    countdownSeconds--;
    const counterEl = document.getElementById('statCountdown');
    if (counterEl) counterEl.textContent = countdownSeconds;
    if (countdownSeconds <= 0) {
      countdownSeconds = POLL_INTERVAL / 1000;
    }
  }, 1000);
}

function startPolling() {
  clearInterval(pollTimer);
  pollTimer = setInterval(async () => {
    await loadStatusData();
    await refreshNotificationsAndMyReports();
    await loadItChannelAnnouncements();
    startCountdown();
  }, POLL_INTERVAL);
}

// ══════════════════════════════════════════════════════════════
//  UTILITY
// ══════════════════════════════════════════════════════════════
function escHtml(str) {
  if (!str) return '';
  return String(str)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#039;');
}

// ══════════════════════════════════════════════════════════════
//  LIGHT / DARK MODE THEME SWITCHER
// ══════════════════════════════════════════════════════════════
function initThemeSwitcher() {
  const savedTheme = localStorage.getItem('utc_theme') || 'light';
  applyTheme(savedTheme);

  // Hook change on slider switches
  document.querySelectorAll('.utc-theme-switch-checkbox, #themeSwitchCheckbox').forEach(cb => {
    cb.addEventListener('change', (e) => {
      const targetTheme = e.target.checked ? 'dark' : 'light';
      applyTheme(targetTheme);
    });
  });

  // Backward compatibility click handler for legacy buttons if any
  const toggleBtn = document.getElementById('btnThemeToggle');
  if (toggleBtn && !toggleBtn.hasAttribute('onclick')) {
    toggleBtn.addEventListener('click', (e) => {
      e.preventDefault();
      const currentTheme = document.documentElement.getAttribute('data-theme') || 'light';
      const newTheme = currentTheme === 'dark' ? 'light' : 'dark';
      applyTheme(newTheme);
    });
  }
}

function applyTheme(theme) {
  const isDark = (theme === 'dark');
  document.documentElement.setAttribute('data-theme', theme);
  document.documentElement.setAttribute('data-bs-theme', theme);
  if (document.body) {
    document.body.setAttribute('data-theme', theme);
    document.body.setAttribute('data-bs-theme', theme);
  }
  try { localStorage.setItem('utc_theme', theme); } catch (e) {}

  // Synchronize all switch checkboxes
  document.querySelectorAll('.utc-theme-switch-checkbox, #themeSwitchCheckbox').forEach(cb => {
    cb.checked = isDark;
  });

  const icons = document.querySelectorAll('#iconThemeToggle, .icon-theme-toggle');
  icons.forEach((iconEl) => {
    if (isDark) {
      iconEl.className = 'fa-solid fa-sun text-warning';
      iconEl.parentElement?.setAttribute('title', 'Chuyển sang Giao diện Sáng (Light Mode)');
    } else {
      iconEl.className = 'fa-regular fa-moon';
      iconEl.parentElement?.setAttribute('title', 'Chuyển sang Giao diện Tối (Dark Mode)');
    }
  });
}

// Expose functions globally for inline HTML onclick attributes
window.applyUtcTheme = applyTheme;
if (typeof window.toggleUtcTheme !== 'function') {
  window.toggleUtcTheme = function() {
    const currentTheme = document.documentElement.getAttribute('data-theme') || 'light';
    const newTheme = currentTheme === 'dark' ? 'light' : 'dark';
    applyTheme(newTheme);
    localStorage.setItem('utc_theme', newTheme);
  };
}

function setMobileNavActive(key) {
  document.querySelectorAll('#uthMobileBottomNav .uth-bottom-nav-item').forEach((item) => {
    item.classList.toggle('active', item.getAttribute('data-mobile-nav') === key);
  });
}

function handleMobileNavAction(key, btnEl) {
  setMobileNavActive(key);
  if (key === 'status') {
    window.scrollTo({ top: 0, behavior: 'smooth' });
    const list = document.getElementById('liveServicesList');
    if (list && window.scrollY > 120) {
      list.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
    return;
  }
  if (key === 'maintenance') {
    openMaintenancesModal();
    return;
  }
  if (key === 'report') {
    if (typeof openUserReportingModal === 'function') {
      openUserReportingModal();
    } else {
      openIncidentReportModal();
    }
    return;
  }
  if (key === 'alerts') {
    if (typeof openNotificationsModal === 'function') {
      openNotificationsModal();
    }
    return;
  }
  if (key === 'ai') {
    if (typeof window.utcAiToggle === 'function') {
      window.utcAiToggle();
    }
  }
}

window.handleMobileNavAction = handleMobileNavAction;

// ══════════════════════════════════════════════════════════════
//  NOTIFICATIONS CENTER & MY SUBMITTED REPORTS (Items 5 & 9)
// ══════════════════════════════════════════════════════════════
const NOTIF_READ_STORAGE_KEY = 'uth_read_notifications_v1';
let cachedNotifications = [];
let cachedMyReports = [];
let cachedMyReportCounts = { total: 0, pending: 0, in_progress: 0, resolved: 0, rejected: 0 };
let currentMyReportFilter = 'all';

function getReadNotificationSet() {
  try {
    const raw = localStorage.getItem(NOTIF_READ_STORAGE_KEY);
    const arr = raw ? JSON.parse(raw) : [];
    return new Set(Array.isArray(arr) ? arr : []);
  } catch {
    return new Set();
  }
}

function saveReadNotificationSet(setObj) {
  try {
    localStorage.setItem(NOTIF_READ_STORAGE_KEY, JSON.stringify(Array.from(setObj).slice(-120)));
  } catch {}
}

function buildFallbackNotifications() {
  if (!systemData) return [];
  const items = [];
  (systemData.active_incidents || []).forEach((inc) => {
    items.push({
      id: `inc_${inc.id}_${inc.status || 'open'}`,
      category: 'incident',
      title: `Sự cố hệ thống: ${inc.title || 'Sự cố CNTT'}`,
      message: (inc.affected_services ? `Ảnh hưởng: ${inc.affected_services}. ` : '') + 'Đội ngũ CNTT đang xử lý.',
      level: 'danger',
      time_fmt: inc.started_at || '',
      action: 'openIncidentsModal',
      action_lbl: 'Xem sự cố'
    });
  });
  (systemData.upcoming_maintenances || []).forEach((m) => {
    const isLive = m.status === 'in_progress';
    items.push({
      id: `maint_${m.id}_${m.status || 'scheduled'}`,
      category: 'maintenance',
      title: `${isLive ? 'Đang bảo trì' : 'Lịch bảo trì sắp tới'}: ${m.title || ''}`,
      message: m.affected_services ? `Phạm vi: ${m.affected_services}` : (m.description || ''),
      level: 'warning',
      time_fmt: m.scheduled_at || '',
      action: 'openMaintenancesModal',
      action_lbl: 'Xem bảo trì'
    });
  });
  return items;
}

function updateNotificationBellBadge() {
  const badge = document.getElementById('navBellBadge');
  if (!badge) return;

  const items = cachedNotifications.length ? cachedNotifications : buildFallbackNotifications();
  const readSet = getReadNotificationSet();
  const unreadCount = items.filter((n) => !readSet.has(String(n.id))).length;

  if (unreadCount > 0) {
    badge.textContent = unreadCount > 99 ? '99+' : String(unreadCount);
    badge.classList.remove('d-none');
  } else {
    badge.classList.add('d-none');
  }

  const myRepBadge = document.getElementById('sidebarBadge-my-reports');
  if (myRepBadge) {
    const total = Number(cachedMyReportCounts.total || cachedMyReports.length || 0);
    if (total > 0) {
      myRepBadge.textContent = String(total);
      myRepBadge.classList.remove('d-none');
    } else {
      myRepBadge.classList.add('d-none');
    }
  }
}

async function refreshNotificationsAndMyReports() {
  try {
    const res = await fetch(`${API_BASE}/my_reports.php?include_notifications=1`);
    if (!res.ok) return null;
    const json = await res.json();
    if (!json || !json.success) return null;

    cachedMyReports = Array.isArray(json.reports) ? json.reports : [];
    cachedMyReportCounts = json.counts || cachedMyReportCounts;
    if (Array.isArray(json.notifications)) {
      cachedNotifications = json.notifications;
    }
    updateNotificationBellBadge();
    return json;
  } catch {
    updateNotificationBellBadge();
    return null;
  }
}

function renderNotificationsCenter() {
  const listEl = document.getElementById('notificationsFeedList');
  const summaryEl = document.getElementById('notifCenterSummary');
  if (!listEl) return;

  const items = cachedNotifications.length ? cachedNotifications : buildFallbackNotifications();
  const readSet = getReadNotificationSet();
  const unreadCount = items.filter((n) => !readSet.has(String(n.id))).length;

  if (summaryEl) {
    summaryEl.textContent = items.length
      ? `${items.length} thông báo (${unreadCount} chưa đọc)`
      : 'Hiện chưa có thông báo mới.';
  }

  if (!items.length) {
    listEl.innerHTML = `
      <div class="text-center py-4 text-muted">
        <i class="fa-regular fa-bell-slash fa-2x mb-2 opacity-50"></i>
        <div>Mọi hệ thống đang ổn định và chưa có thông báo mới nào.</div>
      </div>`;
    return;
  }

  const levelMeta = {
    danger: { icon: 'fa-triangle-exclamation text-danger', pill: 'bg-danger-subtle text-danger' },
    warning: { icon: 'fa-screwdriver-wrench text-warning', pill: 'bg-warning-subtle text-warning-emphasis' },
    success: { icon: 'fa-circle-check text-success', pill: 'bg-success-subtle text-success' },
    info: { icon: 'fa-circle-info text-primary', pill: 'bg-primary-subtle text-primary' },
    secondary: { icon: 'fa-ban text-secondary', pill: 'bg-secondary-subtle text-secondary' }
  };

  listEl.innerHTML = items.map((n) => {
    const isUnread = !readSet.has(String(n.id));
    const meta = levelMeta[n.level] || levelMeta.info;
    const actionBtn = (n.action && typeof window[n.action] === 'function')
      ? `<button type="button" class="btn btn-xs btn-outline-teal fw-600 text-nowrap" onclick="triggerNotificationAction('${escHtml(n.id)}', '${escHtml(n.action)}')">${escHtml(n.action_lbl || 'Xem chi tiết')}</button>`
      : '';

    return `
      <div class="p-3 rounded-3 border ${isUnread ? 'border-primary-subtle bg-body-tertiary' : ''}">
        <div class="d-flex align-items-start justify-content-between gap-2">
          <div class="d-flex align-items-start gap-2 min-w-0">
            <div class="mt-1"><i class="fa-solid ${meta.icon}"></i></div>
            <div class="min-w-0">
              <div class="fw-700 small d-flex align-items-center flex-wrap gap-2">
                <span>${escHtml(n.title || '')}</span>
                ${isUnread ? '<span class="badge bg-primary" style="font-size:0.65rem">Mới</span>' : ''}
              </div>
              <div class="small text-muted mt-1">${escHtml(n.message || '')}</div>
              ${n.time_fmt ? `<div class="text-muted mt-1" style="font-size:0.75rem"><i class="fa-regular fa-clock me-1"></i>${escHtml(n.time_fmt)}</div>` : ''}
            </div>
          </div>
          ${actionBtn}
        </div>
      </div>`;
  }).join('');
}

function triggerNotificationAction(notifId, fnName) {
  const readSet = getReadNotificationSet();
  readSet.add(String(notifId));
  saveReadNotificationSet(readSet);
  updateNotificationBellBadge();
  modals['modalNotificationsCenter']?.hide();
  if (typeof window[fnName] === 'function') {
    window[fnName]();
  }
}

function markAllNotificationsRead() {
  const items = cachedNotifications.length ? cachedNotifications : buildFallbackNotifications();
  const readSet = getReadNotificationSet();
  items.forEach((n) => readSet.add(String(n.id)));
  saveReadNotificationSet(readSet);
  updateNotificationBellBadge();
  renderNotificationsCenter();
}

async function openNotificationsModal() {
  const listEl = document.getElementById('notificationsFeedList');
  if (listEl && !cachedNotifications.length) {
    listEl.innerHTML = '<div class="text-center py-4"><i class="fa-solid fa-spinner fa-spin fa-2x text-teal"></i></div>';
  }
  const modalEl = document.getElementById('modalNotificationsCenter');
  if (modals['modalNotificationsCenter']) {
    modals['modalNotificationsCenter'].show();
  } else if (modalEl && window.bootstrap && bootstrap.Modal) {
    bootstrap.Modal.getOrCreateInstance(modalEl).show();
  }

  await refreshNotificationsAndMyReports();
  renderNotificationsCenter();
}

function setMyReportFilter(filterKey, btnEl) {
  currentMyReportFilter = filterKey || 'all';
  document.querySelectorAll('#modalMyReports .myrep-filter-btn').forEach((btn) => {
    btn.classList.toggle('active', btn.getAttribute('data-filter') === currentMyReportFilter);
  });
  renderMyReportsList();
}

function renderMyReportsList() {
  const container = document.getElementById('myReportsContainer');
  const summaryEl = document.getElementById('myReportsSummaryRow');
  if (!container) return;

  const c = cachedMyReportCounts || { total: 0, pending: 0, in_progress: 0, resolved: 0 };
  if (summaryEl) {
    summaryEl.innerHTML = `Tổng: <strong>${c.total || 0}</strong> báo cáo &bull; Chờ xử lý: <strong>${c.pending || 0}</strong> &bull; Đang xử lý: <strong>${c.in_progress || 0}</strong> &bull; Đã hoàn thành: <strong class="text-success">${c.resolved || 0}</strong>`;
  }

  const filtered = cachedMyReports.filter((r) => {
    if (currentMyReportFilter === 'all') return true;
    if (currentMyReportFilter === 'in_progress') {
      return ['in_progress', 'triaged', 'confirmed'].includes(r.status);
    }
    return r.status === currentMyReportFilter;
  });

  if (!filtered.length) {
    container.innerHTML = `
      <div class="text-center py-5 text-muted border rounded-3">
        <i class="fa-regular fa-folder-open fa-2x mb-2 opacity-50"></i>
        <div class="fw-600 mb-1">Chưa có báo cáo sự cố nào trong mục này</div>
        <div class="small mb-3">Bạn có thể gửi báo cáo sự cố để đội ngũ CNTT tiếp nhận theo thứ tự FIFO.</div>
        <button type="button" class="btn btn-sm btn-warning fw-600 text-dark" onclick="modals['modalMyReports']?.hide(); openUserReportingModal();">
          <i class="fa-solid fa-plus me-1"></i>Tạo báo cáo sự cố ngay
        </button>
      </div>`;
    return;
  }

  container.innerHTML = filtered.map((r) => {
    const fifoBadge = r.is_unresolved && r.fifo_rank && r.fifo_rank !== '-'
      ? `<span class="badge bg-dark-subtle text-dark-emphasis border">FIFO ${escHtml(r.fifo_rank)}</span>`
      : '';
    const coRepBadge = r.is_co_reporter
      ? `<span class="badge bg-info-subtle text-info-emphasis border border-info-subtle"><i class="fa-solid fa-code-merge me-1"></i>Báo cùng</span>`
      : '';
    const affectedBadge = Number(r.affected_count) >= 2
      ? `<span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle"><i class="fa-solid fa-users me-1"></i>${Number(r.affected_count)} người ảnh hưởng</span>`
      : '';
    const noteHtml = r.admin_note
      ? `<div class="mt-2 p-2 px-3 rounded border border-success-subtle bg-success-subtle small">
           <div class="d-flex justify-content-between align-items-center flex-wrap gap-1 mb-1">
             <strong><i class="fa-solid fa-reply me-1 text-success"></i>Phản hồi từ Quản trị viên CNTT:</strong>
             ${r.updated_at_fmt ? `<span class="text-muted" style="font-size:11px;">${escHtml(r.updated_at_fmt)}</span>` : ''}
           </div>
           <div style="white-space: pre-line;">${escHtml(r.admin_note)}</div>
         </div>`
      : '';
    const repShotList = Array.isArray(r.screenshots) && r.screenshots.length
      ? r.screenshots.filter((u) => typeof u === 'string' && u.startsWith('data:image/'))
      : (r.has_screenshot && r.screenshot_data && String(r.screenshot_data).startsWith('data:image/') ? [r.screenshot_data] : []);
    const shotHtml = repShotList.length
      ? `<div class="mt-2">
           <div class="small text-muted mb-1"><i class="fa-regular fa-images me-1"></i>${repShotList.length} ảnh đính kèm:</div>
           <div class="row g-2">
             ${repShotList.map((src, idx) => `
               <div class="${repShotList.length === 1 ? 'col-12 col-sm-6' : 'col-6 col-sm-4'}">
                 <img src="${src}" alt="Ảnh chụp báo cáo #${r.id} (${idx + 1})" class="img-fluid rounded border bg-light" style="max-height: 150px; width: 100%; object-fit: cover;" />
               </div>
             `).join('')}
           </div>
         </div>`
      : '';

    return `
      <div class="p-3 rounded-3 border">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-2">
          <div class="d-flex align-items-center flex-wrap gap-2">
            <span class="fw-800 text-teal">#${escHtml(r.id)}</span>
            ${fifoBadge}
            ${coRepBadge}
            ${affectedBadge}
            <span class="badge ${escHtml(r.status_badge_class || 'bg-secondary')}">${escHtml(r.status_label || r.status)}</span>
            <span class="badge ${escHtml(r.severity_badge_class || 'bg-light text-dark')}">Mức độ: ${escHtml(r.severity_label || r.severity)}</span>
          </div>
          <span class="small text-muted"><i class="fa-regular fa-clock me-1"></i>${escHtml(r.created_at_fmt || r.created_at || '')}</span>
        </div>
        <h6 class="fw-700 mb-1">${escHtml(r.title || '')}</h6>
        <div class="small text-muted mb-2">
          <i class="fa-solid fa-server me-1"></i><strong>${escHtml(r.service_name || 'Hệ thống chung')}</strong>
          ${r.location ? ` &bull; <i class="fa-solid fa-location-dot me-1"></i>${escHtml(r.location)}` : ''}
        </div>
        <p class="small mb-0">${escHtml(r.description || '')}</p>
        ${shotHtml}
        ${noteHtml}
      </div>`;
  }).join('');
}

async function loadMyReports(showSpinner = false) {
  const container = document.getElementById('myReportsContainer');
  if (showSpinner && container) {
    container.innerHTML = '<div class="text-center py-4"><i class="fa-solid fa-spinner fa-spin fa-2x text-teal"></i></div>';
  }
  await refreshNotificationsAndMyReports();
  renderMyReportsList();
}

async function openMyReportsModal() {
  const modalEl = document.getElementById('modalMyReports');
  if (modals['modalMyReports']) {
    modals['modalMyReports'].show();
  } else if (modalEl && window.bootstrap && bootstrap.Modal) {
    bootstrap.Modal.getOrCreateInstance(modalEl).show();
  }
  await loadMyReports(!cachedMyReports.length);
}

window.openNotificationsModal = openNotificationsModal;
window.markAllNotificationsRead = markAllNotificationsRead;
window.triggerNotificationAction = triggerNotificationAction;
window.openMyReportsModal = openMyReportsModal;
window.loadMyReports = loadMyReports;
window.setMyReportFilter = setMyReportFilter;

function openDownloadAppModal() {
  const modalEl = document.getElementById('modalDownloadApp');
  if (modals['modalDownloadApp']) {
    modals['modalDownloadApp'].show();
  } else if (modalEl && window.bootstrap && bootstrap.Modal) {
    bootstrap.Modal.getOrCreateInstance(modalEl).show();
  } else {
    window.location.href = 'download_app.php';
  }
}

function scrollToItChannelFeed() {
  const sec = document.getElementById('itChannelFeedSection');
  if (sec && !sec.classList.contains('d-none')) {
    sec.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }
}

async function loadItChannelAnnouncements() {
  const sec = document.getElementById('itChannelFeedSection');
  const list = document.getElementById('itChannelFeedList');
  const badge = document.getElementById('itChannelCountBadge');
  if (!sec || !list) return;

  try {
    const res = await fetch(`${API_BASE}/it_channel.php`);
    if (!res.ok) return;
    const json = await res.json();
    const items = Array.isArray(json.announcements) ? json.announcements : [];

    if (!items.length) {
      sec.classList.add('d-none');
      list.replaceChildren();
      return;
    }

    sec.classList.remove('d-none');
    if (badge) badge.textContent = `${items.length} bản tin`;

    list.innerHTML = items.map((a) => `
      <div class="p-3 rounded-3 border bg-body-tertiary">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-1">
          <div class="d-flex align-items-center flex-wrap gap-2">
            <span class="badge ${escHtml(a.category_badge || 'bg-primary-subtle text-primary')}">${escHtml(a.category_label || 'Thông báo CNTT')}</span>
            <span class="badge ${escHtml(a.priority_badge || 'bg-info-subtle text-info-emphasis')}">${escHtml(a.priority_label || 'Bình thường')}</span>
            <span class="small fw-600 text-muted">${escHtml(a.service_name || 'Hệ thống chung')}</span>
          </div>
          <span class="small text-muted"><i class="fa-regular fa-clock me-1"></i>${escHtml(a.created_at_fmt || a.created_at || '')}</span>
        </div>
        <h6 class="fw-700 mb-1">${escHtml(a.title || '')}</h6>
        <div class="small text-muted mb-1">${escHtml(a.content || '')}</div>
        <div class="text-muted" style="font-size:0.75rem"><i class="fa-solid fa-building-shield me-1 text-teal"></i>Nguồn: ${escHtml(a.source_name || 'Bộ phận CNTT UTH')}</div>
      </div>`).join('');
  } catch {}
}

window.openDownloadAppModal = openDownloadAppModal;
window.scrollToItChannelFeed = scrollToItChannelFeed;
window.loadItChannelAnnouncements = loadItChannelAnnouncements;

(function initPwaMobileExperience() {
  let deferredInstallPrompt = null;

  document.addEventListener('DOMContentLoaded', () => {
    const params = new URLSearchParams(window.location.search);
    const openTarget = params.get('open');
    if (openTarget === 'report') {
      setTimeout(() => handleMobileNavAction('report'), 250);
    } else if (openTarget === 'maintenances') {
      setTimeout(() => handleMobileNavAction('maintenance'), 250);
    }
    const serviceHistoryId = parseInt(params.get('service_history') || '0', 10);
    if (serviceHistoryId > 0 && typeof openServiceDetailModal === 'function') {
      setTimeout(() => openServiceDetailModal(serviceHistoryId), 300);
    }
    document.addEventListener('keydown', (evt) => {
      if (evt.key === 'Escape') {
        const svcModal = document.getElementById('modalServiceDetail');
        if (svcModal && svcModal.classList.contains('show') && modals['modalServiceDetail']) {
          modals['modalServiceDetail'].hide();
        }
      }
    });

    const bar = document.getElementById('uthPwaInstallBar');
    const installBtn = document.getElementById('btnPwaInstallNow');
    const modalPwaBtn = document.getElementById('btnModalPwaInstall');
    const dismissBtn = document.getElementById('btnPwaInstallDismiss');
    const bannerSub = document.getElementById('uthPwaBannerSub');
    const ua = navigator.userAgent || '';
    const isAndroid = /Android/i.test(ua);
    const isIos = /iPhone|iPad|iPod/i.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    const isMobileViewport = window.innerWidth <= 991 || isAndroid || isIos;
    const isStandalone = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
    const isCapacitor = !!window.Capacitor;
    const isDismissed = (() => {
      try { return localStorage.getItem('uth_pwa_dismissed') === '1'; } catch (err) { return false; }
    })();

    if (bannerSub) {
      if (isAndroid) {
        bannerSub.textContent = 'Tải trực tiếp APK Android Native hoặc cài đặt từ Chrome';
      } else if (isIos) {
        bannerSub.textContent = 'Cài đặt ứng dụng toàn màn hình cho iPhone / iPad (iOS)';
      }
    }

    if (bar && isMobileViewport && !isStandalone && !isCapacitor && !isDismissed) {
      bar.classList.remove('d-none');
    }

    if (bar && installBtn && dismissBtn && !isStandalone && !isCapacitor) {
      installBtn.addEventListener('click', async () => {
        if (isAndroid && !deferredInstallPrompt) {
          openDownloadAppModal();
          return;
        }
        if (deferredInstallPrompt) {
          deferredInstallPrompt.prompt();
          try { await deferredInstallPrompt.userChoice; } catch (e) {}
          deferredInstallPrompt = null;
          return;
        }
        openDownloadAppModal();
      });

      modalPwaBtn?.addEventListener('click', async () => {
        if (!deferredInstallPrompt) return;
        deferredInstallPrompt.prompt();
        try { await deferredInstallPrompt.userChoice; } catch (e) {}
        deferredInstallPrompt = null;
        modalPwaBtn.classList.add('d-none');
      });

      dismissBtn.addEventListener('click', () => {
        bar.classList.add('d-none');
        try { localStorage.setItem('uth_pwa_dismissed', '1'); } catch (e) {}
      });
    }
  });

  window.addEventListener('beforeinstallprompt', (e) => {
    e.preventDefault();
    deferredInstallPrompt = e;
    document.getElementById('btnModalPwaInstall')?.classList.remove('d-none');
    const isDismissed = (() => {
      try { return localStorage.getItem('uth_pwa_dismissed') === '1'; } catch (err) { return false; }
    })();
    const bar = document.getElementById('uthPwaInstallBar');
    if (bar && !isDismissed) {
      bar.classList.remove('d-none');
    }
  });

  window.addEventListener('appinstalled', () => {
    deferredInstallPrompt = null;
    document.getElementById('uthPwaInstallBar')?.classList.add('d-none');
  });
})();

// ══════════════════════════════════════════════════════════════
//  ĐỔI MẬT KHẨU CÁ NHÂN (SINH VIÊN / NGƯỜI DÙNG)
// ══════════════════════════════════════════════════════════════
window.openChangePasswordModal = function () {
  const form = document.getElementById('formChangePassword');
  const fb = document.getElementById('cpFeedback');
  if (form) form.reset();
  if (fb) fb.innerHTML = '';
  ['cpCurrentPassword', 'cpNewPassword', 'cpConfirmPassword'].forEach((id) => {
    const inp = document.getElementById(id);
    if (inp) inp.type = 'password';
  });
  const modalEl = document.getElementById('modalChangePassword');
  if (modalEl && typeof bootstrap !== 'undefined') {
    bootstrap.Modal.getOrCreateInstance(modalEl).show();
  }
};

window.toggleCpVisibility = function (inputId, btn) {
  const inp = document.getElementById(inputId);
  if (!inp) return;
  const isPwd = inp.type === 'password';
  inp.type = isPwd ? 'text' : 'password';
  const icon = btn?.querySelector('i');
  if (icon) {
    icon.className = isPwd ? 'fa-regular fa-eye-slash' : 'fa-regular fa-eye';
  }
};

document.addEventListener('DOMContentLoaded', () => {
  const form = document.getElementById('formChangePassword');
  if (!form) return;

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const fb = document.getElementById('cpFeedback');
    const btn = document.getElementById('btnSubmitChangePassword');
    const currentPassword = document.getElementById('cpCurrentPassword')?.value || '';
    const newPassword = document.getElementById('cpNewPassword')?.value || '';
    const confirmPassword = document.getElementById('cpConfirmPassword')?.value || '';

    if (newPassword.length < 6) {
      if (fb) fb.innerHTML = '<div class="alert alert-warning py-2 small mb-0">Mật khẩu mới phải có ít nhất 6 ký tự.</div>';
      return;
    }
    if (newPassword !== confirmPassword) {
      if (fb) fb.innerHTML = '<div class="alert alert-warning py-2 small mb-0">Xác nhận mật khẩu mới không khớp.</div>';
      return;
    }

    if (btn) {
      btn.disabled = true;
      btn.textContent = 'Đang lưu...';
    }
    if (fb) fb.innerHTML = '';

    try {
      const resp = await fetch('api/change_password.php', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json; charset=UTF-8',
          'X-Requested-With': 'XMLHttpRequest'
        },
        body: JSON.stringify({
          current_password: currentPassword,
          new_password: newPassword,
          confirm_password: confirmPassword
        })
      });
      const data = await resp.json().catch(() => ({}));
      if (resp.ok && data.success) {
        if (fb) fb.innerHTML = '<div class="alert alert-success py-2 small mb-0">' + escHtml(data.message || 'Đổi mật khẩu thành công!') + '</div>';
        form.reset();
      } else {
        if (fb) fb.innerHTML = '<div class="alert alert-danger py-2 small mb-0">' + escHtml(data.error || 'Không thể đổi mật khẩu. Vui lòng thử lại.') + '</div>';
      }
    } catch (err) {
      if (fb) fb.innerHTML = '<div class="alert alert-danger py-2 small mb-0">Mất kết nối máy chủ. Vui lòng thử lại sau.</div>';
    } finally {
      if (btn) {
        btn.disabled = false;
        btn.textContent = 'Lưu mật khẩu mới';
      }
    }
  });
});
