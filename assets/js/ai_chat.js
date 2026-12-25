/**
 * UTH STATUS – Autonomous AI Agent Client Script v3.0
 * Hỗ trợ: Tool Execution Traces, Role-Aware Agent (Student & Admin),
 *         Human-in-the-Loop Confirmation Cards, Auto UI Refresh
 */

(function () {
  'use strict';

  const getApiUrl = () => {
    const isInsideAdmin = window.location.pathname.includes('/admin');
    return isInsideAdmin ? '../api/ai_chat.php' : 'api/ai_chat.php';
  };

  function escapeHtml(str) {
    if (str === null || str === undefined) return '';
    return String(str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');
  }

  function renderMarkdown(rawText) {
    if (!rawText) return '';
    let escaped = escapeHtml(rawText);
    escaped = escaped.replace(/\*\*(.*?)\*\*/g, '<strong>$1</strong>');
    escaped = escaped.replace(/\*(.*?)\*/g, '<em>$1</em>');
    escaped = escaped.replace(/`([^`]+)`/g, '<code class="bg-light px-1 py-0.5 rounded border text-danger small font-monospace">$1</code>');
    escaped = escaped.replace(/\n/g, '<br>');
    return escaped;
  }

  const STORAGE_KEY = 'uth_ai_agent_history_v3';
  let currentUserRole = window.location.pathname.includes('/admin') ? 'admin' : 'student';

  function loadHistory() {
    try {
      const data = sessionStorage.getItem(STORAGE_KEY);
      return data ? JSON.parse(data) : [];
    } catch (e) {
      return [];
    }
  }

  function saveHistory(messages) {
    try {
      sessionStorage.setItem(STORAGE_KEY, JSON.stringify(messages.slice(-25)));
    } catch (e) {}
  }

  let audioCtx = null;
  function playNotificationChime() {
    try {
      const soundEnabled = localStorage.getItem('uth_ai_sound') !== 'false';
      if (!soundEnabled) return;
      if (!audioCtx) {
        const AudioContextClass = window.AudioContext || window.webkitAudioContext;
        if (AudioContextClass) audioCtx = new AudioContextClass();
      }
      if (!audioCtx) return;
      if (audioCtx.state === 'suspended') audioCtx.resume();

      const now = audioCtx.currentTime;
      const osc1 = audioCtx.createOscillator();
      const gain1 = audioCtx.createGain();
      osc1.type = 'sine';
      osc1.frequency.setValueAtTime(587.33, now);
      gain1.gain.setValueAtTime(0.08, now);
      gain1.gain.exponentialRampToValueAtTime(0.001, now + 0.22);
      osc1.connect(gain1);
      gain1.connect(audioCtx.destination);
      osc1.start(now);
      osc1.stop(now + 0.22);

      const osc2 = audioCtx.createOscillator();
      const gain2 = audioCtx.createGain();
      osc2.type = 'sine';
      osc2.frequency.setValueAtTime(880, now + 0.08);
      gain2.gain.setValueAtTime(0.09, now + 0.08);
      gain2.gain.exponentialRampToValueAtTime(0.001, now + 0.35);
      osc2.connect(gain2);
      gain2.connect(audioCtx.destination);
      osc2.start(now + 0.08);
      osc2.stop(now + 0.35);
    } catch (e) {}
  }

  function triggerLiveUiRefresh() {
    const isInsideAdmin = window.location.pathname.includes('/admin');
    try {
      if (!isInsideAdmin && typeof window.fetchStatusData === 'function') {
        window.fetchStatusData();
      } else if (isInsideAdmin && typeof window.loadFifoIncidents === 'function') {
        window.loadFifoIncidents();
      }
      window.dispatchEvent(new CustomEvent('uth-agent-refreshed'));
    } catch (e) {}
  }

  function handleActionClick(actionName, optionalQuestion) {
    if (actionName === 'askSuggestion' || optionalQuestion) {
      if (optionalQuestion) {
        window.utcAiAskSuggestion(optionalQuestion);
        return;
      }
    }

    if (actionName === 'reloadPage') {
      window.location.reload();
      return;
    }

    const isLoginPage = window.location.pathname.includes('/login.php');
    const isInsideAdmin = window.location.pathname.includes('/admin') && !isLoginPage;

    if (actionName === 'openIncidentModal') {
      if (isLoginPage) {
        appendBotMessage(
          '🔒 Vui lòng **đăng nhập tài khoản Sinh viên** để mở biểu mẫu gửi báo cáo sự cố FIFO.',
          [],
          [],
          [],
          null,
          false
        );
        const accInput = document.getElementById('login_account');
        if (typeof switchAuthTab === 'function') switchAuthTab('login');
        if (accInput) {
          setTimeout(() => accInput.focus(), 120);
        }
        return;
      }
      if (isInsideAdmin) {
        const fifoTabBtn = document.querySelector('button[data-bs-target="#tab-fifo-incidents"]');
        if (fifoTabBtn && typeof bootstrap !== 'undefined') {
          bootstrap.Tab.getOrCreateInstance(fifoTabBtn).show();
          window.utcAiToggle(false);
          return;
        }
      } else {
        const modalEl = document.getElementById('modalUserReport') || document.getElementById('modalIncidentsDetail');
        if (modalEl && typeof bootstrap !== 'undefined') {
          bootstrap.Modal.getOrCreateInstance(modalEl).show();
          window.utcAiToggle(false);
          return;
        }
      }
    }

    if (actionName === 'openMaintenanceModal') {
      if (isLoginPage) {
        const publicMaint = document.querySelector('.auth-bulletins-panel, .auth-bulletin-grid, #authPublicBulletins');
        window.utcAiToggle(false);
        if (publicMaint) {
          publicMaint.scrollIntoView({ behavior: 'smooth', block: 'center' });
          publicMaint.classList.add('border-warning');
          setTimeout(() => publicMaint.classList.remove('border-warning'), 1800);
        } else {
          window.utcAiToggle(true);
          appendBotMessage(
            'ℹ️ Vui lòng xem khung **Lịch bảo trì sắp tới** trên màn hình đăng nhập hoặc đăng nhập để xem chi tiết.',
            [],
            [],
            [],
            null,
            false
          );
        }
        return;
      }
      if (isInsideAdmin) {
        const maintTabBtn = document.querySelector('button[data-bs-target="#tab-maintenances"]');
        if (maintTabBtn && typeof bootstrap !== 'undefined') {
          bootstrap.Tab.getOrCreateInstance(maintTabBtn).show();
          window.utcAiToggle(false);
          return;
        }
      } else {
        const modalEl = document.getElementById('modalMaintenancesDetail');
        if (modalEl && typeof bootstrap !== 'undefined') {
          bootstrap.Modal.getOrCreateInstance(modalEl).show();
          window.utcAiToggle(false);
          return;
        }
      }
    }

    if (actionName === 'openUptimeModal' && !isInsideAdmin) {
      const modalEl = document.getElementById('modalUptimeHistory');
      if (modalEl && typeof bootstrap !== 'undefined') {
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
        window.utcAiToggle(false);
      }
    }
  }

  function copyMessageText(btnEl, rawText) {
    if (!navigator.clipboard) {
      const ta = document.createElement('textarea');
      ta.value = rawText;
      document.body.appendChild(ta);
      ta.select();
      document.execCommand('copy');
      document.body.removeChild(ta);
    } else {
      navigator.clipboard.writeText(rawText);
    }
    const origHtml = btnEl.innerHTML;
    btnEl.innerHTML = '<i class="fa-solid fa-check text-success"></i> Đã chép!';
    setTimeout(() => { btnEl.innerHTML = origHtml; }, 1800);
  }

  function buildWelcomePayload(role) {
    if (role === 'admin') {
      return {
        text: "**Xin chào Quản trị viên!**\n\nMình là **Trợ lý UTH** — có thể trò chuyện tự nhiên và trực tiếp hỗ trợ bạn:\n• Xem **hàng đợi FIFO**, **báo cáo tổng quan** & **thông báo từ Phòng ban IT**.\n• **Phản hồi nhanh báo cáo `#ID`** gửi trực tiếp cho sinh viên khi lỗi nằm ở phía sinh viên.\n• **Đổi trạng thái dịch vụ**, **tạo lịch bảo trì** hoặc **bật/tắt khóa tổng 503** (luôn có bước bấm Xác nhận an toàn).\n\nBạn muốn trò chuyện hay thực hiện tác vụ nào?",
        suggestions: [
          "Xem hàng đợi FIFO chờ xử lý",
          "Báo cáo tổng quan hệ thống hôm nay",
          "Thông báo từ Phòng ban IT",
          "Bạn làm được những gì?"
        ],
        actions: [
          { label: "Mở danh sách báo cáo chờ xử lý", action: "openIncidentModal" },
          { label: "Quản lý bảo trì", action: "openMaintenanceModal" }
        ]
      };
    }

    if (role === 'student') {
      return {
        text: "**Xin chào!**\n\nMình là **Trợ lý UTH** — bạn cứ trò chuyện tự nhiên với mình nhé! Mình có thể:\n• Kiểm tra giúp bạn lỗi đang ở **phía hệ thống trường hay do thiết bị cá nhân** (vd: *\"Mình không vào được LMS\"*).\n• **Tạo báo cáo sự cố FIFO**, **kiểm tra tiến độ & phản hồi từ Admin**, **xem thông báo mới** và **đăng ký email thông báo**.\n\nHôm nay bạn cần mình hỗ trợ gì?",
        suggestions: [
          "Mình không vào được LMS",
          "Kiểm tra báo cáo của tôi",
          "Thông báo mới nhất của tôi",
          "Báo lỗi Wifi eduroam mất mạng ở Phòng A7.204"
        ],
        actions: [
          { label: "Mở biểu mẫu báo sự cố", action: "openIncidentModal" },
          { label: "Lịch bảo trì", action: "openMaintenanceModal" }
        ]
      };
    }

    return {
      text: "**Xin chào!**\n\nMình là **Trợ lý UTH**. Hãy hỏi mình về tình trạng **LMS Moodle, Wi-Fi eduroam, Cổng tín chỉ**, lịch bảo trì hoặc hướng dẫn liên hệ CNTT (đăng nhập để trợ lý tạo báo cáo & kiểm tra tiến độ trực tiếp!).",
      suggestions: [
        "🎓 Cổng đăng ký tín chỉ có ổn định không?",
        "⚠️ Có dịch vụ nào đang gặp sự cố không?",
        "🛠️ Lịch bảo trì trong tuần tới?",
        "📶 Hướng dẫn kết nối Wi-Fi eduroam?"
      ],
      actions: []
    };
  }

  function updateHeaderRoleSubtitle(role) {
    const statusEl = document.getElementById('utcAiStatusSubtitle');
    if (!statusEl) return;
    const roleText = role === 'admin'
      ? 'Trợ lý Quản trị • Điều phối trực tiếp'
      : (role === 'student' ? 'Trợ lý Sinh viên • Hỗ trợ tự động' : 'Trực tuyến • Hỗ trợ 24/7');
    statusEl.innerHTML = `<span class="badge bg-success p-1 rounded-circle" style="width:7px;height:7px;"></span> ${roleText}`;
  }

  function initAiChatWidget() {
    if (document.getElementById('utcAiChatLauncher')) return;

    const launcher = document.createElement('div');
    launcher.id = 'utcAiChatLauncher';
    launcher.className = 'utc-ai-launcher';
    launcher.innerHTML = `
      <div class="utc-ai-pill-label" id="utcAiPill" onclick="window.utcAiToggle(true)">
        <span>Trợ lý UTH</span>
      </div>
      <button class="utc-ai-btn" id="utcAiBtn" title="Trợ lý UTH (Tự động tra cứu & hỗ trợ)" onclick="window.utcAiToggle()">
        <i class="fa-solid fa-robot"></i>
        <span class="utc-ai-online-dot"></span>
      </button>
    `;
    document.body.appendChild(launcher);

    const isSoundOn = localStorage.getItem('uth_ai_sound') !== 'false';
    const windowEl = document.createElement('div');
    windowEl.id = 'utcAiChatWindow';
    windowEl.className = 'utc-ai-window';
    windowEl.innerHTML = `
      <div class="utc-ai-header">
        <div class="utc-ai-bot-info">
          <div class="utc-ai-avatar">
            <i class="fa-solid fa-robot"></i>
          </div>
          <div class="utc-ai-title-group">
            <h6>Trợ lý UTH</h6>
            <div class="utc-ai-status-text" id="utcAiStatusSubtitle">
              <span class="badge bg-success p-1 rounded-circle" style="width:7px;height:7px;"></span>
              Trợ lý tự động • Hỗ trợ 24/7
            </div>
          </div>
        </div>
        <div class="utc-ai-header-actions">
          <button class="utc-ai-tool-btn ${isSoundOn ? 'active' : ''}" id="utcAiSoundBtn" onclick="window.utcAiToggleSound()" title="${isSoundOn ? 'Tắt âm thanh' : 'Bật âm thanh'}">
            <i class="fa-solid ${isSoundOn ? 'fa-volume-high' : 'fa-volume-xmark'}"></i>
          </button>
          <button class="utc-ai-tool-btn" id="utcAiMaxBtn" onclick="window.utcAiToggleMaximize()" title="Phóng to / Thu nhỏ">
            <i class="fa-solid fa-up-right-and-down-left-from-center"></i>
          </button>
          <button class="utc-ai-tool-btn" onclick="window.utcAiClearChat()" title="Làm mới cuộc trò chuyện">
            <i class="fa-solid fa-trash-can"></i>
          </button>
          <button class="utc-ai-tool-btn" onclick="window.utcAiToggle(false)" title="Đóng cửa sổ">
            <i class="fa-solid fa-xmark"></i>
          </button>
        </div>
      </div>

      <div class="utc-ai-messages" id="utcAiMessages"></div>

      <div class="utc-ai-footer">
        <input 
          type="text" 
          id="utcAiInput" 
          class="utc-ai-input" 
          placeholder="Nhập yêu cầu hoặc hỏi Trợ lý UTH (vd: Báo lỗi Wi-Fi...)" 
          maxlength="500" 
          autocomplete="off"
        />
        <button class="utc-ai-send-btn" id="utcAiSendBtn" onclick="window.utcAiSendMessage()" title="Gửi yêu cầu">
          <i class="fa-solid fa-paper-plane"></i>
        </button>
      </div>
    `;
    document.body.appendChild(windowEl);

    const inputEl = document.getElementById('utcAiInput');
    inputEl.addEventListener('keydown', function (e) {
      if (e.key === 'Enter') {
        e.preventDefault();
        window.utcAiSendMessage();
      }
    });

    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') {
        const win = document.getElementById('utcAiChatWindow');
        if (win && win.classList.contains('open')) {
          window.utcAiToggle(false);
        }
      }
    });

    // Truy vấn role thực tế của phiên hiện tại trước khi hiển thị lời chào Agent
    fetch(getApiUrl(), { method: 'GET', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
      .then((res) => (res.ok ? res.json() : null))
      .then((meta) => {
        if (meta && meta.user_role) {
          currentUserRole = meta.user_role;
        }
        updateHeaderRoleSubtitle(currentUserRole);
        renderInitialMessages();
      })
      .catch(() => {
        updateHeaderRoleSubtitle(currentUserRole);
        renderInitialMessages();
      });
  }

  function renderInitialMessages() {
    const history = loadHistory();
    const container = document.getElementById('utcAiMessages');
    if (!container) return;
    container.innerHTML = '';

    if (history.length === 0) {
      const welcome = buildWelcomePayload(currentUserRole);
      appendBotMessage(welcome.text, welcome.suggestions, welcome.actions, [], null, false, false);
    } else {
      history.forEach((m) => {
        if (m.role === 'user') {
          appendUserMessage(m.text, false);
        } else {
          appendBotMessage(
            m.text,
            m.suggestions || [],
            m.actions || [],
            m.tool_traces || [],
            null,
            false,
            false
          );
        }
      });
      scrollToBottom();
    }
  }

  function appendUserMessage(text, save = true) {
    const container = document.getElementById('utcAiMessages');
    const timeStr = new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });

    const group = document.createElement('div');
    group.className = 'utc-ai-msg-group user';
    group.innerHTML = `
      <div class="utc-ai-bubble">${escapeHtml(text)}</div>
      <div class="utc-ai-time">${timeStr}</div>
    `;
    container.appendChild(group);
    scrollToBottom();

    if (save) {
      const history = loadHistory();
      history.push({ role: 'user', text: text, time: timeStr });
      saveHistory(history);
    }
  }

  function submitAgentConfirmation(confirmationPayload, cardEl) {
    if (!confirmationPayload) return;
    cardEl.querySelectorAll('button').forEach((b) => { b.disabled = true; });
    showTypingIndicator();

    fetch(getApiUrl(), {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json; charset=UTF-8',
        'X-Requested-With': 'XMLHttpRequest'
      },
      body: JSON.stringify({ confirm_action: confirmationPayload })
    })
      .then((res) => res.json())
      .then((data) => {
        removeTypingIndicator();
        cardEl.querySelectorAll('.utc-ai-confirm-actions').forEach((el) => {
          el.innerHTML = `<span class="small fw-semibold text-success">✓ Đã gửi xác nhận thực thi</span>`;
        });
        if (data && data.success && data.message) {
          appendBotMessage(
            data.message,
            data.suggestions || [],
            data.actions || [],
            data.tool_traces || [],
            null,
            true,
            !!data.refresh_ui
          );
        } else {
          appendBotMessage(
            '⚠️ ' + ((data && data.error) || 'Không thể thực thi thao tác xác nhận.'),
            [],
            [],
            (data && data.tool_traces) || [],
            null,
            true,
            false
          );
        }
      })
      .catch(() => {
        removeTypingIndicator();
        appendBotMessage('❌ Mất kết nối khi xác nhận thực thi.', [], [], [], null, true, false);
      });
  }

  function appendBotMessage(
    markdownText,
    suggestions = [],
    actions = [],
    toolTraces = [],
    pendingConfirmation = null,
    save = true,
    refreshUi = false
  ) {
    const container = document.getElementById('utcAiMessages');
    const timeStr = new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });

    const group = document.createElement('div');
    group.className = 'utc-ai-msg-group bot';

    let tracesHtml = '';
    if (Array.isArray(toolTraces) && toolTraces.length > 0) {
      tracesHtml = `<div class="utc-ai-traces">`;
      toolTraces.forEach((tr) => {
        const st = escapeHtml(tr.status || 'ok');
        const lbl = escapeHtml(tr.label || tr.tool || 'Tác vụ hệ thống');
        const sum = tr.summary ? `: ${escapeHtml(tr.summary)}` : '';
        tracesHtml += `<span class="utc-ai-trace-pill status-${st}">⚡ ${lbl}${sum}</span>`;
      });
      tracesHtml += `</div>`;
    }

    let confirmHtml = '';
    if (pendingConfirmation && pendingConfirmation.tool && pendingConfirmation.token) {
      confirmHtml = `
        <div class="utc-ai-confirm-card">
          <div class="utc-ai-confirm-title">🔐 ${escapeHtml(pendingConfirmation.title || 'Xác nhận thao tác')}</div>
          <div class="utc-ai-confirm-summary">${escapeHtml(pendingConfirmation.summary || '')}</div>
          <div class="utc-ai-confirm-actions">
            <button type="button" class="utc-ai-confirm-btn confirm">✅ Xác nhận thực thi</button>
            <button type="button" class="utc-ai-confirm-btn cancel">❌ Hủy</button>
          </div>
        </div>
      `;
    }

    let actionsHtml = '';
    if (actions && actions.length > 0) {
      actionsHtml = `<div class="utc-ai-actions-container">`;
      actions.forEach((act) => {
        actionsHtml += `<button type="button" class="utc-ai-action-btn" data-act="${escapeHtml(act.action || '')}" data-q="${escapeHtml(act.question || '')}">${escapeHtml(act.label || 'Xem chi tiết')}</button>`;
      });
      actionsHtml += `</div>`;
    }

    if (refreshUi && window.location.pathname.includes('/admin')) {
      actionsHtml += `<div class="utc-ai-actions-container"><button type="button" class="utc-ai-action-btn" data-act="reloadPage" data-q="">🔄 Tải lại giao diện quản trị để cập nhật bảng</button></div>`;
    }

    let chipsHtml = '';
    if (suggestions && suggestions.length > 0) {
      chipsHtml = `<div class="utc-ai-chips-container">`;
      suggestions.forEach((s) => {
        const safeS = escapeHtml(s);
        chipsHtml += `<button type="button" class="utc-ai-chip" data-suggest="${safeS}">${safeS}</button>`;
      });
      chipsHtml += `</div>`;
    }

    group.innerHTML = `
      <div class="utc-ai-bubble">
        ${tracesHtml}
        ${renderMarkdown(markdownText)}
        ${confirmHtml}
        ${actionsHtml}
        ${chipsHtml}
      </div>
      <div class="utc-ai-time-row">
        <span class="utc-ai-time">${timeStr} • Trợ lý UTH</span>
        <button type="button" class="utc-ai-copy-btn" title="Sao chép tin nhắn">
          <i class="fa-regular fa-copy"></i> Chép
        </button>
      </div>
    `;

    group.querySelectorAll('.utc-ai-chip').forEach((chipBtn) => {
      chipBtn.addEventListener('click', function () {
        window.utcAiAskSuggestion(this.getAttribute('data-suggest') || this.textContent);
      });
    });

    const confirmCard = group.querySelector('.utc-ai-confirm-card');
    if (confirmCard && pendingConfirmation) {
      const btnConfirm = confirmCard.querySelector('.utc-ai-confirm-btn.confirm');
      const btnCancel = confirmCard.querySelector('.utc-ai-confirm-btn.cancel');
      if (btnConfirm) {
        btnConfirm.addEventListener('click', () => submitAgentConfirmation(pendingConfirmation, confirmCard));
      }
      if (btnCancel) {
        btnCancel.addEventListener('click', () => {
          confirmCard.querySelector('.utc-ai-confirm-actions').innerHTML =
            '<span class="small text-muted">Đã hủy thao tác.</span>';
        });
      }
    }

    group.querySelectorAll('.utc-ai-action-btn').forEach((btn) => {
      btn.addEventListener('click', function () {
        handleActionClick(this.getAttribute('data-act'), this.getAttribute('data-q'));
      });
    });

    const copyBtn = group.querySelector('.utc-ai-copy-btn');
    if (copyBtn) {
      copyBtn.addEventListener('click', function () {
        copyMessageText(this, markdownText);
      });
    }

    container.appendChild(group);
    scrollToBottom();

    if (refreshUi) {
      triggerLiveUiRefresh();
    }

    if (save) {
      const history = loadHistory();
      history.push({
        role: 'bot',
        text: markdownText,
        suggestions: suggestions,
        actions: actions,
        tool_traces: toolTraces,
        time: timeStr
      });
      saveHistory(history);
      playNotificationChime();
    }
  }

  function showTypingIndicator() {
    removeTypingIndicator();
    const container = document.getElementById('utcAiMessages');
    const typing = document.createElement('div');
    typing.id = 'utcAiTyping';
    typing.className = 'utc-ai-typing';
    typing.innerHTML = '<div class="utc-ai-dot"></div><div class="utc-ai-dot"></div><div class="utc-ai-dot"></div>';
    container.appendChild(typing);
    scrollToBottom();
  }

  function removeTypingIndicator() {
    const typing = document.getElementById('utcAiTyping');
    if (typing) typing.remove();
  }

  function scrollToBottom() {
    const container = document.getElementById('utcAiMessages');
    if (container) container.scrollTop = container.scrollHeight;
  }

  window.utcAiToggle = function (forceState) {
    const win = document.getElementById('utcAiChatWindow');
    if (!win) return;
    const isOpen = win.classList.contains('open');
    const shouldOpen = typeof forceState === 'boolean' ? forceState : !isOpen;
    const pill = document.getElementById('utcAiPill');

    if (shouldOpen) {
      win.classList.add('open');
      if (pill) pill.style.display = 'none';
      setTimeout(() => {
        document.getElementById('utcAiInput')?.focus();
        scrollToBottom();
      }, 150);
    } else {
      win.classList.remove('open');
      if (pill) pill.style.display = '';
    }
  };

  window.utcAiToggleMaximize = function () {
    const win = document.getElementById('utcAiChatWindow');
    const maxBtn = document.getElementById('utcAiMaxBtn');
    if (!win || !maxBtn) return;
    const isMax = win.classList.toggle('maximized');
    maxBtn.innerHTML = isMax
      ? '<i class="fa-solid fa-down-left-and-up-right-to-center"></i>'
      : '<i class="fa-solid fa-up-right-and-down-left-from-center"></i>';
    maxBtn.title = isMax ? 'Thu nhỏ kích thước' : 'Phóng to kích thước';
    scrollToBottom();
  };

  window.utcAiToggleSound = function () {
    const soundBtn = document.getElementById('utcAiSoundBtn');
    const current = localStorage.getItem('uth_ai_sound') !== 'false';
    const newState = !current;
    localStorage.setItem('uth_ai_sound', newState ? 'true' : 'false');
    if (soundBtn) {
      soundBtn.classList.toggle('active', newState);
      soundBtn.innerHTML = newState
        ? '<i class="fa-solid fa-volume-high"></i>'
        : '<i class="fa-solid fa-volume-xmark"></i>';
      soundBtn.title = newState ? 'Tắt âm thanh' : 'Bật âm thanh';
      if (newState) playNotificationChime();
    }
  };

  window.utcAiClearChat = function () {
    if (confirm('Bạn có muốn xóa toàn bộ lịch sử trò chuyện với Trợ lý UTH không?')) {
      sessionStorage.removeItem(STORAGE_KEY);
      renderInitialMessages();
    }
  };

  window.utcAiAskSuggestion = function (question) {
    const input = document.getElementById('utcAiInput');
    if (input) {
      input.value = question;
      window.utcAiSendMessage();
    }
  };

  window.utcAiSendMessage = function () {
    const input = document.getElementById('utcAiInput');
    const sendBtn = document.getElementById('utcAiSendBtn');
    if (!input || !sendBtn) return;

    const message = input.value.trim();
    if (!message) return;

    appendUserMessage(message, true);
    input.value = '';
    input.disabled = true;
    sendBtn.disabled = true;
    showTypingIndicator();

    const history = loadHistory().slice(-6);

    fetch(getApiUrl(), {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json; charset=UTF-8',
        'X-Requested-With': 'XMLHttpRequest'
      },
      body: JSON.stringify({ message: message, history: history })
    })
      .then((res) => res.json())
      .then((data) => {
        removeTypingIndicator();
        input.disabled = false;
        sendBtn.disabled = false;
        input.focus();

        if (data && data.success && data.message) {
          appendBotMessage(
            data.message,
            data.suggestions || [],
            data.actions || [],
            data.tool_traces || [],
            data.pending_confirmation || null,
            true,
            !!data.refresh_ui
          );
        } else {
          appendBotMessage(
            '⚠️ ' + ((data && data.error) || 'Hệ thống đang bận. Vui lòng thử lại sau giây lát!'),
            defaultSuggestionsFallback(),
            [{ label: '⚠️ Báo Cáo Sự Cố', action: 'openIncidentModal' }],
            (data && data.tool_traces) || [],
            null,
            true,
            false
          );
        }
      })
      .catch(() => {
        removeTypingIndicator();
        input.disabled = false;
        sendBtn.disabled = false;
        input.focus();
        appendBotMessage(
          '❌ Không thể kết nối tới máy chủ. Vui lòng kiểm tra lại kết nối mạng hoặc thử lại sau!',
          ['🎓 Cổng đăng ký tín chỉ', '🛠️ Lịch bảo trì'],
          [{ label: '🛠️ Lịch Bảo Trì', action: 'openMaintenanceModal' }],
          [],
          null,
          true,
          false
        );
      });
  };

  function defaultSuggestionsFallback() {
    return currentUserRole === 'admin'
      ? ['Xem hàng đợi FIFO chờ xử lý', 'Báo cáo tổng quan hệ thống hôm nay']
      : ['🎓 Cổng đăng ký tín chỉ', '⚠️ Dịch vụ nào lỗi?'];
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initAiChatWidget);
  } else {
    initAiChatWidget();
  }
})();
