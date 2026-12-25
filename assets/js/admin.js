/**
 * UTH STATUS – Admin Dashboard UI & Filter Helpers
 */

function applyUtcTheme(theme) {
  const isDark = theme === 'dark';
  document.documentElement.setAttribute('data-theme', theme);
  document.documentElement.setAttribute('data-bs-theme', theme);
  if (document.body) {
    document.body.setAttribute('data-theme', theme);
    document.body.setAttribute('data-bs-theme', theme);
  }
  try {
    localStorage.setItem('utc_theme', theme);
  } catch (error) {}

  document.querySelectorAll('.utc-theme-switch-checkbox, #adminThemeSwitchCheckbox, #themeSwitchCheckbox').forEach(cb => {
    cb.checked = isDark;
  });
  document.querySelectorAll('#iconThemeToggle, .icon-theme-toggle').forEach(icon => {
    icon.className = isDark ? 'fa-solid fa-sun text-warning' : 'fa-regular fa-moon';
    if (icon.parentElement) {
      icon.parentElement.setAttribute('title', isDark ? 'Chuyển sang Giao diện Sáng (Light Mode)' : 'Chuyển sang Giao diện Tối (Dark Mode)');
    }
  });
  if (window.__utcStatusPieChart?.data?.datasets[0]) {
    window.__utcStatusPieChart.data.datasets[0].borderColor = isDark ? '#1a1d21' : '#ffffff';
    window.__utcStatusPieChart.update('none');
  }
}

function toggleUtcTheme(forcedTheme) {
  const current = document.documentElement.getAttribute('data-theme') || 'light';
  const next = typeof forcedTheme === 'string' ? forcedTheme : (current === 'dark' ? 'light' : 'dark');
  applyUtcTheme(next);
}

function generateRandomPassword() {
  const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789!@#$%';
  let password = 'Uth@';
  for (let i = 0; i < 6; i++) {
    password += chars.charAt(Math.floor(Math.random() * chars.length));
  }
  return password;
}

function openResetPasswordModal(userId, username, fullName) {
  document.getElementById('resetPwdUserId').value = userId;
  document.getElementById('resetPwdUsername').textContent = username + (fullName ? ' (' + fullName + ')' : '');
  document.getElementById('resetPwdInput').value = generateRandomPassword();
  new bootstrap.Modal(document.getElementById('modalResetUserPassword')).show();
}

function openChangeRoleModal(userId, username, currentRole) {
  document.getElementById('changeRoleUserId').value = userId;
  document.getElementById('changeRoleUsername').textContent = username;
  document.getElementById('changeRoleSelect').value = currentRole;
  new bootstrap.Modal(document.getElementById('modalChangeUserRole')).show();
}

function openApproveResetModal(reqId, userId, username, fullName, email) {
  document.getElementById('appReqId').value = reqId;
  document.getElementById('appReqUsername').textContent = username + (fullName ? ' (' + fullName + ')' : '');
  document.getElementById('appReqEmail').textContent = email;
  document.getElementById('appReqPassword').value = generateRandomPassword();
  new bootstrap.Modal(document.getElementById('modalApproveResetRequest')).show();
}

(function initAdminThemeFromStorage() {
  let saved = 'light';
  try {
    saved = localStorage.getItem('utc_theme') || 'light';
  } catch (error) {}
  document.documentElement.setAttribute('data-theme', saved);
  document.documentElement.setAttribute('data-bs-theme', saved);
  document.addEventListener('DOMContentLoaded', () => applyUtcTheme(saved));
})();

// ── Navigation & Deep-Link Hash Tabs ─────────────────────────
function toggleAdminSidebar(forceClose) {
  if (typeof forceClose === 'boolean') {
    document.body.classList.toggle('admin-sidebar-open', !forceClose);
  } else {
    document.body.classList.toggle('admin-sidebar-open');
  }
}

function updateAdminSectionTitle(triggerBtn) {
  const titleEl = document.getElementById('adminCurrentSectionTitle');
  if (!titleEl || !triggerBtn) return;
  const labelEl = triggerBtn.querySelector('.admin-nav-label');
  const rawText = labelEl ? labelEl.textContent : triggerBtn.textContent;
  const cleanTitle = (rawText || '').trim();
  if (cleanTitle) {
    titleEl.textContent = cleanTitle;
  }
}

function switchAdminTab(targetSelector) {
  const aliasMap = {
    '#services': '#tab-services',
    '#tab-logs': '#tab-audit'
  };
  const resolved = aliasMap[targetSelector] || targetSelector;
  const triggerBtn = document.querySelector(`#adminTabs button[data-bs-target="${resolved}"]`);
  const targetPane = document.querySelector(resolved);
  if (triggerBtn && targetPane) {
    // Đồng bộ dứt điểm class active/show tránh race condition sau redirect POST
    document.querySelectorAll('#adminTabs button.nav-link').forEach(btn => {
      const isMatch = btn === triggerBtn;
      btn.classList.toggle('active', isMatch);
      btn.setAttribute('aria-selected', isMatch ? 'true' : 'false');
    });
    document.querySelectorAll('#adminTabsContent > .tab-pane, #adminTabContent > .tab-pane, .admin-content-body > .tab-content > .tab-pane').forEach(pane => {
      const isMatch = pane === targetPane;
      pane.classList.toggle('active', isMatch);
      pane.classList.toggle('show', isMatch);
    });
    if (window.bootstrap && bootstrap.Tab) {
      try {
        bootstrap.Tab.getOrCreateInstance(triggerBtn).show();
      } catch (e) {}
    }
    updateAdminSectionTitle(triggerBtn);
    if (history.replaceState) {
      history.replaceState(null, '', resolved);
    }
    triggerBtn.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    toggleAdminSidebar(true);
  }
}

function initAdminTabHashNavigation() {
  document.querySelectorAll('#adminTabs button[data-bs-toggle="pill"]').forEach(btn => {
    btn.addEventListener('shown.bs.tab', (e) => {
      updateAdminSectionTitle(e.target);
      toggleAdminSidebar(true);
      const target = e.target.getAttribute('data-bs-target');
      if (target && history.replaceState) {
        history.replaceState(null, '', target);
      }
    });
  });

  if (window.location.hash) {
    switchAdminTab(window.location.hash);
  } else {
    const activeBtn = document.querySelector('#adminTabs button.nav-link.active');
    if (activeBtn) updateAdminSectionTitle(activeBtn);
  }

  window.addEventListener('hashchange', () => {
    if (window.location.hash) {
      switchAdminTab(window.location.hash);
    }
  });
}

// ── Filter Helpers (Services, Incidents, Maintenances, Groups, Users, Audit, Subscribers) ──
function filterServicesTable() {
  const searchVal = (document.getElementById('svcSearchInput')?.value || '').trim().toLowerCase();
  const groupVal = document.getElementById('svcGroupFilter')?.value || 'all';
  const statusVal = document.getElementById('svcStatusFilter')?.value || 'all';
  const rows = document.querySelectorAll('#servicesTable tbody tr.service-row');
  let visible = 0;

  rows.forEach(r => {
    const rGroup = r.getAttribute('data-group') || '';
    const rStatus = r.getAttribute('data-status') || '';
    const rSearch = r.getAttribute('data-search') || '';

    let show = true;
    if (groupVal !== 'all' && rGroup !== groupVal) show = false;
    if (statusVal !== 'all' && rStatus !== statusVal) show = false;
    if (searchVal && !rSearch.includes(searchVal)) show = false;

    r.style.display = show ? '' : 'none';
    if (show) visible++;
  });

  const badge = document.getElementById('svcVisibleCount');
  if (badge) badge.textContent = `${visible}/${rows.length}`;
}

function resetServiceFilters() {
  const q = document.getElementById('svcSearchInput');
  const g = document.getElementById('svcGroupFilter');
  const s = document.getElementById('svcStatusFilter');
  if (q) q.value = '';
  if (g) g.value = 'all';
  if (s) s.value = 'all';
  filterServicesTable();
}

function filterIncidentsTable() {
  const searchVal = (document.getElementById('incSearchInput')?.value || '').trim().toLowerCase();
  const severityVal = document.getElementById('incSeverityFilter')?.value || 'all';
  const statusVal = document.getElementById('incStatusFilter')?.value || 'all';
  const rows = document.querySelectorAll('#incidentsTable tbody tr.incident-row');
  let visible = 0;

  rows.forEach(r => {
    const rSeverity = r.getAttribute('data-severity') || '';
    const rStatus = r.getAttribute('data-status') || '';
    const rSearch = r.getAttribute('data-search') || '';

    const show = (severityVal === 'all' || rSeverity === severityVal)
      && (statusVal === 'all' || rStatus === statusVal)
      && (!searchVal || rSearch.includes(searchVal));

    r.style.display = show ? '' : 'none';
    if (show) visible++;
  });

  const badge = document.getElementById('incVisibleCount');
  if (badge) badge.textContent = `${visible}/${rows.length}`;
}

function resetIncidentFilters() {
  const q = document.getElementById('incSearchInput');
  const sev = document.getElementById('incSeverityFilter');
  const st = document.getElementById('incStatusFilter');
  if (q) q.value = '';
  if (sev) sev.value = 'all';
  if (st) st.value = 'all';
  filterIncidentsTable();
}

function filterMaintenancesTable() {
  const searchVal = (document.getElementById('maintSearchInput')?.value || '').trim().toLowerCase();
  const statusVal = document.getElementById('maintStatusFilter')?.value || 'all';
  const rows = document.querySelectorAll('#maintenancesTable tbody tr.maintenance-row');
  let visible = 0;

  rows.forEach(r => {
    const rStatus = r.getAttribute('data-status') || '';
    const rSearch = r.getAttribute('data-search') || '';
    const show = (statusVal === 'all' || rStatus === statusVal)
      && (!searchVal || rSearch.includes(searchVal));

    r.style.display = show ? '' : 'none';
    if (show) visible++;
  });

  const badge = document.getElementById('maintVisibleCount');
  if (badge) badge.textContent = `${visible}/${rows.length}`;
}

function resetMaintenanceFilters() {
  const q = document.getElementById('maintSearchInput');
  const st = document.getElementById('maintStatusFilter');
  if (q) q.value = '';
  if (st) st.value = 'all';
  filterMaintenancesTable();
}

function filterGroupsTable() {
  const searchVal = (document.getElementById('grpSearchInput')?.value || '').trim().toLowerCase();
  const rows = document.querySelectorAll('#groupsTable tbody tr.group-row');
  let visible = 0;

  rows.forEach(r => {
    const rSearch = r.getAttribute('data-search') || '';
    const show = !searchVal || rSearch.includes(searchVal);
    r.style.display = show ? '' : 'none';
    if (show) visible++;
  });

  const badge = document.getElementById('grpVisibleCount');
  if (badge) badge.textContent = `${visible}/${rows.length}`;
}

function resetGroupFilters() {
  const q = document.getElementById('grpSearchInput');
  if (q) q.value = '';
  filterGroupsTable();
}

function filterStatusHistoryTable() {
  const searchVal = (document.getElementById('statusHistSearchInput')?.value || '').trim().toLowerCase();
  document.querySelectorAll('#statusHistoryTable tbody tr.status-history-row').forEach(r => {
    const rSearch = r.getAttribute('data-search') || '';
    r.style.display = (!searchVal || rSearch.includes(searchVal)) ? '' : 'none';
  });
}

function filterUsersTable() {
  const searchVal = (document.getElementById('userSearchInput')?.value || '').trim().toLowerCase();
  const roleVal = document.getElementById('userRoleFilter')?.value || 'all';

  document.querySelectorAll('#usersTable tbody tr.user-row').forEach(r => {
    const rRole = r.getAttribute('data-role') || '';
    const rSearch = r.getAttribute('data-search') || '';

    let show = true;
    if (roleVal !== 'all' && rRole !== roleVal) show = false;
    if (searchVal && !rSearch.includes(searchVal)) show = false;

    r.style.display = show ? '' : 'none';
  });
}

function resetUserFilters() {
  const q = document.getElementById('userSearchInput');
  const r = document.getElementById('userRoleFilter');
  if (q) q.value = '';
  if (r) r.value = 'all';
  filterUsersTable();
}

function escapeHtmlExcelCell(val) {
  return String(val ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');
}

function downloadExcelFile(filename, headers, rows, sheetTitle = 'UTH STATUS') {
  const safeName = String(filename || 'export.xls').replace(/\.csv$/i, '.xls');
  const xlsName  = safeName.toLowerCase().endsWith('.xls') ? safeName : (safeName + '.xls');
  const theadHtml = '<tr>' + headers.map(h =>
    `<th style="background:#0f766e;color:#ffffff;font-weight:700;padding:8px 10px;border:1px solid #cbd5e1;text-align:left;white-space:nowrap;">${escapeHtmlExcelCell(h)}</th>`
  ).join('') + '</tr>';

  const tbodyHtml = rows.map(row =>
    '<tr>' + row.map(cell =>
      `<td style="padding:7px 10px;border:1px solid #cbd5e1;vertical-align:top;mso-number-format:'\\@';">${escapeHtmlExcelCell(cell)}</td>`
    ).join('') + '</tr>'
  ).join('');

  const htmlWorkbook = `<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel" xmlns="http://www.w3.org/TR/REC-html40">
<head>
  <meta charset="UTF-8" />
  <!--[if gte mso 9]><xml><x:ExcelWorkbook><x:ExcelWorksheets><x:ExcelWorksheet><x:Name>${escapeHtmlExcelCell(sheetTitle)}</x:Name><x:WorksheetOptions><x:DisplayGridlines/></x:WorksheetOptions></x:ExcelWorksheet></x:ExcelWorksheets></x:ExcelWorkbook></xml><![endif]-->
</head>
<body>
  <table border="1" cellspacing="0" cellpadding="4" style="border-collapse:collapse;font-family:Arial,sans-serif;font-size:11pt;">
    <thead>${theadHtml}</thead>
    <tbody>${tbodyHtml}</tbody>
  </table>
</body>
</html>`;

  const blob = new Blob(['\uFEFF' + htmlWorkbook], { type: 'application/vnd.ms-excel;charset=utf-8;' });
  const url = URL.createObjectURL(blob);
  const link = document.createElement('a');
  link.setAttribute('href', url);
  link.setAttribute('download', xlsName);
  document.body.appendChild(link);
  link.click();
  document.body.removeChild(link);
  URL.revokeObjectURL(url);
}

function downloadCsvFile(filename, headers, rows) {
  downloadExcelFile(filename, headers, rows, 'UTH STATUS');
}

window.__auditCurrentPage = 1;

function getFilteredAuditRows() {
  const searchVal = (document.getElementById('auditSearchInput')?.value || '').trim().toLowerCase();
  const actionVal = document.getElementById('auditActionFilter')?.value || 'all';
  const dateVal = document.getElementById('auditDateFilter')?.value || '';

  return Array.from(document.querySelectorAll('#auditLogsTable tbody tr.audit-row')).filter(r => {
    const rAction = r.getAttribute('data-action') || '';
    const rDate = r.getAttribute('data-date') || '';
    const rSearch = r.getAttribute('data-search') || '';

    return (actionVal === 'all' || rAction === actionVal)
      && (!dateVal || rDate === dateVal)
      && (!searchVal || rSearch.includes(searchVal));
  });
}

function filterAuditTable(resetPage = false) {
  if (resetPage) window.__auditCurrentPage = 1;
  const allRows = Array.from(document.querySelectorAll('#auditLogsTable tbody tr.audit-row'));
  const matched = getFilteredAuditRows();
  const pageSizeRaw = document.getElementById('auditPageSize')?.value || '20';
  const pageSize = pageSizeRaw === 'all' ? Math.max(1, matched.length) : Math.max(1, parseInt(pageSizeRaw, 10) || 20);
  const totalPages = Math.max(1, Math.ceil(matched.length / pageSize));
  window.__auditCurrentPage = Math.min(Math.max(1, window.__auditCurrentPage), totalPages);

  const startIdx = (window.__auditCurrentPage - 1) * pageSize;
  const endIdx = startIdx + pageSize;
  const visibleSet = new Set(matched.slice(startIdx, endIdx));

  allRows.forEach(r => {
    r.style.display = visibleSet.has(r) ? '' : 'none';
  });

  const info = document.getElementById('auditPaginationInfo');
  if (info) {
    if (matched.length === 0) {
      info.textContent = 'Không có nhật ký phù hợp';
    } else {
      const shownFrom = startIdx + 1;
      const shownTo = Math.min(endIdx, matched.length);
      info.textContent = `Hiển thị ${shownFrom}–${shownTo} / ${matched.length} nhật ký (Trang ${window.__auditCurrentPage}/${totalPages})`;
    }
  }

  const prevBtn = document.getElementById('btnAuditPrev');
  const nextBtn = document.getElementById('btnAuditNext');
  if (prevBtn) prevBtn.disabled = window.__auditCurrentPage <= 1;
  if (nextBtn) nextBtn.disabled = window.__auditCurrentPage >= totalPages;
}

function changeAuditPage(delta) {
  window.__auditCurrentPage = (window.__auditCurrentPage || 1) + delta;
  filterAuditTable(false);
}

function resetAuditFilters() {
  const q = document.getElementById('auditSearchInput');
  const a = document.getElementById('auditActionFilter');
  const d = document.getElementById('auditDateFilter');
  const ps = document.getElementById('auditPageSize');
  if (q) q.value = '';
  if (a) a.value = 'all';
  if (d) d.value = '';
  if (ps) ps.value = '20';
  filterAuditTable(true);
}

function filterSubscribersTable() {
  const searchVal = (document.getElementById('subSearchInput')?.value || '').trim().toLowerCase();
  const typeVal = document.getElementById('subTypeFilter')?.value || 'all';
  const statusVal = document.getElementById('subStatusFilter')?.value || 'all';
  const rows = document.querySelectorAll('#subscribersTable tbody tr.subscriber-row');
  let visible = 0;

  rows.forEach(r => {
    const rType = r.getAttribute('data-type') || '';
    const rVerified = r.getAttribute('data-verified') || '';
    const rSearch = r.getAttribute('data-search') || '';

    const show = (typeVal === 'all' || rType === typeVal)
      && (statusVal === 'all' || rVerified === statusVal)
      && (!searchVal || rSearch.includes(searchVal));

    r.style.display = show ? '' : 'none';
    if (show) visible++;
  });

  const badge = document.getElementById('subVisibleCount');
  if (badge) badge.textContent = `${visible}/${rows.length}`;
}

function resetSubscriberFilters() {
  const q = document.getElementById('subSearchInput');
  const t = document.getElementById('subTypeFilter');
  const s = document.getElementById('subStatusFilter');
  if (q) q.value = '';
  if (t) t.value = 'all';
  if (s) s.value = 'all';
  filterSubscribersTable();
}

function promoteFifoToIncident(title, fifoSeverity, serviceId, description, reporterName, location) {
  const modalEl = document.getElementById('modalAddIncident');
  if (!modalEl) return;

  const titleInp = modalEl.querySelector('input[name="title"]');
  const sevSel = modalEl.querySelector('select[name="severity"]');
  const svcSel = modalEl.querySelector('select[name="service_ids[]"]');
  const msgTxt = modalEl.querySelector('textarea[name="message"]');

  if (titleInp) titleInp.value = title || '';
  if (sevSel) {
    const sevMap = { low: 'minor', medium: 'minor', high: 'major', critical: 'critical' };
    sevSel.value = sevMap[fifoSeverity] || 'major';
  }
  if (svcSel) {
    Array.from(svcSel.options).forEach(opt => {
      opt.selected = (serviceId > 0 && parseInt(opt.value, 10) === serviceId);
    });
  }
  if (msgTxt) {
    const meta = [reporterName ? `Người báo: ${reporterName}` : '', location ? `Vị trí: ${location}` : ''].filter(Boolean).join(' | ');
    msgTxt.value = (description || '') + (meta ? `\n(${meta})` : '');
  }

  bootstrap.Modal.getOrCreateInstance(modalEl).show();
}
