// DY Patil Polytechnic, Ambi — Online Examination Platform JS
(function () {
  'use strict';

  // ---------- Theme Toggle (non-exam screens) ----------
  const savedTheme = localStorage.getItem('dypp-theme') || 'light';
  if (!document.body.classList.contains('exam-focus-mode')) {
    document.documentElement.setAttribute('data-bs-theme', savedTheme);
  } else {
    document.documentElement.setAttribute('data-bs-theme', 'light');
  }

  const themeBtn = document.getElementById('themeToggle');
  if (themeBtn) {
    const updateIcon = () => {
      const t = document.documentElement.getAttribute('data-bs-theme');
      themeBtn.innerHTML = t === 'dark' ? '<i class="bi bi-sun"></i>' : '<i class="bi bi-moon-stars"></i>';
    };
    updateIcon();
    themeBtn.addEventListener('click', () => {
      const cur = document.documentElement.getAttribute('data-bs-theme');
      const next = cur === 'dark' ? 'light' : 'dark';
      document.documentElement.setAttribute('data-bs-theme', next);
      localStorage.setItem('dypp-theme', next);
      updateIcon();
    });
  }

  // Unique client event identifier for server-side idempotent deduplication
  const genEventId = () => {
    if (window.crypto && typeof window.crypto.randomUUID === 'function') {
      return window.crypto.randomUUID();
    }
    return 'ev-' + Date.now() + '-' + Math.random().toString(36).slice(2, 12);
  };

  // ---------- Distraction-Free Lab Examination Engine (No CDN Dependency) ----------
  const timerEl = document.getElementById('examTimer');
  const form = document.getElementById('examForm');
  if (timerEl && form) {
    const display = timerEl.querySelector('[data-display]');
    const quizId = parseInt(form.dataset.quizId || '0', 10);
    const attemptId = parseInt(form.dataset.attemptId || '0', 10);
    const totalQuestions = parseInt(form.dataset.totalQuestions || '0', 10);
    const csrf = form.querySelector('input[name="csrf_token"]')?.value || '';
    const autosaveUrl = form.dataset.autosaveUrl || '';
    const interruptUrl = form.dataset.interruptUrl || '';
    const maxSwitches = parseInt(form.dataset.maxSwitches || '3', 10);
    const policy = form.dataset.integrityPolicy || 'warn';
    const singleMode = form.dataset.singleMode === '1';

    let remaining = parseInt(timerEl.dataset.seconds || '0', 10);
    let isSubmitting = false;
    let isFinalized = false;
    let currentIndex = 0;

    // Retry queues for transient network hiccups
    const pendingSaves = new Map();
    const pendingNetEvents = [];
    let flushing = false;

    const saveStatusEl = document.getElementById('autosaveStatus');
    const switchBadgeEl = document.getElementById('interruptionCount');
    const warningModalEl = document.getElementById('integrityModal');
    const warningTextEl = document.getElementById('integrityModalText');
    const submitModalEl = document.getElementById('submitConfirmModal');
    const submitSummaryEl = document.getElementById('submitSummaryText');

    // Lazy modal instances so app.js NEVER depends on Bootstrap CDN loading first
    let warningModalInst = null;
    let submitModalInst = null;
    const getWarningModal = () => {
      if (!warningModalInst && warningModalEl && window.bootstrap?.Modal) {
        warningModalInst = new window.bootstrap.Modal(warningModalEl);
      }
      return warningModalInst;
    };
    const getSubmitModal = () => {
      if (!submitModalInst && submitModalEl && window.bootstrap?.Modal) {
        submitModalInst = new window.bootstrap.Modal(submitModalEl);
      }
      return submitModalInst;
    };

    const showWarningNotice = (text) => {
      if (policy === 'log' || isFinalized) return;
      const modal = getWarningModal();
      if (modal && warningTextEl) {
        warningTextEl.textContent = text;
        modal.show();
        return;
      }
      // Offline / CDN-unavailable fallback banner (never loses the warning!)
      let bar = document.getElementById('integrityFallbackBar');
      if (!bar) {
        bar = document.createElement('div');
        bar.id = 'integrityFallbackBar';
        bar.className = 'alert alert-warning py-2 small container mt-2';
        bar.setAttribute('role', 'alert');
        form.parentElement?.insertBefore(bar, form);
      }
      bar.textContent = text;
    };

    const setSaveStatus = (html) => {
      if (saveStatusEl) saveStatusEl.innerHTML = html;
    };

    const redirectToResult = (url) => {
      if (isFinalized) return;
      isFinalized = true;
      isSubmitting = true;
      form.dataset.submitting = '1';
      window.location.replace(url);
    };

    const submitExam = (reason) => {
      if (isSubmitting || isFinalized) return;
      isSubmitting = true;
      form.dataset.submitting = '1';
      if (reason === 'time_expired') {
        const flag = document.createElement('input');
        flag.type = 'hidden';
        flag.name = 'auto_submit_reason';
        flag.value = reason;
        form.appendChild(flag);
      }
      form.submit();
    };

    // Single-question navigation
    const panels = Array.from(document.querySelectorAll('.exam-q-panel'));
    const paletteBtns = Array.from(document.querySelectorAll('[data-jump-index]'));
    const prevBtn = document.getElementById('prevQBtn');
    const nextBtn = document.getElementById('nextQBtn');

    const showQuestion = (idx) => {
      if (!singleMode || panels.length === 0) return;
      const targetIdx = Math.max(0, Math.min(panels.length - 1, idx));
      panels[currentIndex]?.classList.remove('active');
      paletteBtns[currentIndex]?.classList.remove('current');
      currentIndex = targetIdx;
      panels[currentIndex]?.classList.add('active');
      paletteBtns[currentIndex]?.classList.add('current');
      if (prevBtn) prevBtn.disabled = (currentIndex === 0);
      if (nextBtn) nextBtn.disabled = (currentIndex === panels.length - 1);
      paletteBtns[currentIndex]?.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    };

    if (prevBtn) prevBtn.addEventListener('click', () => showQuestion(currentIndex - 1));
    if (nextBtn) nextBtn.addEventListener('click', () => showQuestion(currentIndex + 1));
    paletteBtns.forEach((b) => {
      b.addEventListener('click', () => showQuestion(parseInt(b.dataset.jumpIndex || '0', 10)));
    });

    document.addEventListener('keydown', (e) => {
      if (!singleMode) return;
      if (e.altKey && e.key === 'ArrowRight') showQuestion(currentIndex + 1);
      if (e.altKey && e.key === 'ArrowLeft') showQuestion(currentIndex - 1);
    });

    // Final submission modal (with offline/no-CDN confirm fallback)
    const openSubmitBtn = document.getElementById('openSubmitModalBtn');
    const confirmSubmitBtn = document.getElementById('confirmFinalSubmitBtn');
    if (openSubmitBtn) {
      openSubmitBtn.addEventListener('click', () => {
        const answered = document.querySelectorAll('.question-card.answered').length;
        const left = Math.max(0, totalQuestions - answered);
        const modal = getSubmitModal();
        if (modal && submitSummaryEl) {
          submitSummaryEl.innerHTML = `You have answered <strong>${answered}</strong> of <strong>${totalQuestions}</strong> questions.`
            + (left > 0 ? ` <span class="text-danger fw-semibold">${left} unanswered.</span>` : ' All questions answered.');
          modal.show();
        } else if (window.confirm(`Submit examination now? Answered ${answered} of ${totalQuestions} (${left} unanswered).`)) {
          submitExam('');
        }
      });
    }
    if (confirmSubmitBtn) {
      confirmSubmitBtn.addEventListener('click', () => submitExam(''));
    }

    // Display countdown from server-authoritative `data-seconds` loaded in HTML
    let timerInt = null;
    if (Number.isFinite(remaining) && remaining > 0) {
      const tick = () => {
        const m = String(Math.floor(Math.max(0, remaining) / 60)).padStart(2, '0');
        const s = String(Math.max(0, remaining) % 60).padStart(2, '0');
        if (display) display.textContent = `${m}:${s}`;
        if (remaining <= 60) {
          timerEl.classList.remove('warning');
          timerEl.classList.add('danger');
        } else if (remaining <= 180) {
          timerEl.classList.add('warning');
        }
        if (remaining <= 0) {
          clearInterval(timerInt);
          submitExam('time_expired');
        }
        remaining--;
      };
      tick();
      timerInt = setInterval(tick, 1000);
    }

    // Autosave with retry queue
    const flushSaves = () => {
      if (isFinalized || flushing || pendingSaves.size === 0 || !autosaveUrl || attemptId <= 0) return;
      flushing = true;
      const [qid, oid] = pendingSaves.entries().next().value;
      setSaveStatus('<i class="bi bi-arrow-repeat"></i> Saving…');

      const body = new URLSearchParams({
        csrf_token: csrf,
        attempt_id: String(attemptId),
        quiz_id: String(quizId),
        question_id: String(qid),
        option_id: String(oid),
      });

      fetch(autosaveUrl, {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json', 'X-CSRF-Token': csrf },
        body,
        credentials: 'same-origin',
      })
        .then((r) => r.json().then((d) => ({ status: r.status, data: d })))
        .then(({ data }) => {
          flushing = false;
          if (data.finalized && data.redirect_url) {
            redirectToResult(data.redirect_url);
            return;
          }
          if (data.expired) {
            submitExam('time_expired');
            return;
          }
          if (data.ok) {
            if (pendingSaves.get(qid) === oid) pendingSaves.delete(qid);
            if (pendingSaves.size === 0) {
              setSaveStatus('<span class="text-success"><i class="bi bi-cloud-check"></i> Saved</span>');
            } else {
              flushSaves();
            }
          } else {
            setSaveStatus('<span class="text-warning"><i class="bi bi-exclamation-circle"></i> Retrying…</span>');
            setTimeout(flushSaves, 2500);
          }
        })
        .catch(() => {
          flushing = false;
          setSaveStatus('<span class="text-danger"><i class="bi bi-wifi-off"></i> Offline — queued</span>');
          setTimeout(flushSaves, 3000);
        });
    };

    const updateProgress = () => {
      const answeredCount = document.querySelectorAll('.question-card.answered').length;
      const progEl = document.getElementById('answeredProgress');
      if (progEl) progEl.textContent = `${answeredCount} / ${totalQuestions} answered`;
    };

    form.querySelectorAll('input[type="radio"][data-qid]').forEach((radio) => {
      radio.addEventListener('change', () => {
        if (isFinalized) return;
        const qid = radio.dataset.qid;
        const oid = radio.value;
        document.getElementById('q-' + qid)?.classList.add('answered');
        document.querySelector(`[data-jump-question="${qid}"]`)?.classList.add('answered');
        updateProgress();
        pendingSaves.set(qid, oid);
        flushSaves();
      });
    });

    // Server-authoritative event reporting (client NEVER self-increments badge!)
    const eventLabels = {
      visibility_hidden: 'Tab switch / hidden window detected',
      window_blur: 'Examination window lost focus',
      fullscreen_exit: 'Fullscreen mode exited',
      page_reload: 'Examination page reload recorded',
    };

    const sendEvent = (eventType, details, useBeacon = false, eventId = null) => {
      if (isFinalized || !interruptUrl || attemptId <= 0) return;
      const payload = new URLSearchParams({
        csrf_token: csrf,
        attempt_id: String(attemptId),
        quiz_id: String(quizId),
        event_type: eventType,
        client_event_id: eventId || genEventId(),
        details: details || '',
        client_time: new Date().toISOString(),
      });

      if (useBeacon && navigator.sendBeacon) {
        navigator.sendBeacon(interruptUrl, payload);
        return;
      }

      fetch(interruptUrl, {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json', 'X-CSRF-Token': csrf },
        body: payload,
        credentials: 'same-origin',
        keepalive: true,
      })
        .then((r) => r.json())
        .then((data) => {
          if (!data || !data.ok) return;
          if (typeof data.count === 'number' && switchBadgeEl) {
            switchBadgeEl.textContent = String(data.count);
          }
          if (data.auto_submitted && data.redirect_url) {
            redirectToResult(data.redirect_url);
            return;
          }
          if (data.already_closed && data.redirect_url) {
            redirectToResult(data.redirect_url);
            return;
          }
          if (data.warn && data.counted) {
            const limitText = maxSwitches > 0 ? ` (${data.count} of ${maxSwitches})` : ` (Total: ${data.count})`;
            showWarningNotice(`${eventLabels[eventType] || 'Interruption recorded'}${limitText}. Your saved answers are intact. This event has been logged.`);
          }
        })
        .catch(() => {
          if (eventType === 'network_offline') {
            pendingNetEvents.push({ eventType, details, eventId: payload.get('client_event_id') });
          }
        });
    };

    const flushNetEvents = () => {
      while (pendingNetEvents.length > 0 && !isFinalized) {
        const ev = pendingNetEvents.shift();
        sendEvent(ev.eventType, ev.details, false, ev.eventId);
      }
    };

    let lastClientDepAt = 0;
    const reportDeparture = (eventType, details, useBeacon = false) => {
      if (isSubmitting || isFinalized) return;
      const now = Date.now();
      // Coalesce simultaneous browser blur + visibilitychange + pagehide into one request
      if (!useBeacon && now - lastClientDepAt < 900) return;
      lastClientDepAt = now;
      sendEvent(eventType, details, useBeacon);
    };

    document.addEventListener('visibilitychange', () => {
      if (document.hidden) reportDeparture('visibility_hidden', 'Document hidden or tab switched');
    });
    window.addEventListener('blur', () => {
      setTimeout(() => {
        if (!document.hasFocus() && !document.hidden) reportDeparture('window_blur', 'Browser lost focus');
      }, 250);
    });
    window.addEventListener('focus', () => {
      if (!isSubmitting && !isFinalized) sendEvent('window_focus', 'Returned to examination window');
    });
    window.addEventListener('offline', () => {
      setSaveStatus('<span class="text-danger"><i class="bi bi-wifi-off"></i> Offline — queued</span>');
      sendEvent('network_offline', 'Network connection lost', false, genEventId());
    });
    window.addEventListener('online', () => {
      flushNetEvents();
      sendEvent('network_online', 'Network connection restored');
      flushSaves();
    });
    const fsPromptBar = document.getElementById('fsPromptBar');
    const requireFs = form.dataset.requireFullscreen === '1';
    const syncFsPrompt = () => {
      if (!fsPromptBar || !requireFs) return;
      if (document.fullscreenElement) {
        fsPromptBar.classList.add('d-none');
      } else {
        fsPromptBar.classList.remove('d-none');
      }
    };
    syncFsPrompt();
    document.addEventListener('fullscreenchange', () => {
      syncFsPrompt();
      if (!document.fullscreenElement && !isSubmitting && !isFinalized) {
        sendEvent('fullscreen_exit', 'Exited fullscreen');
      }
    });
    const reqFs = () => document.documentElement.requestFullscreen?.().then(syncFsPrompt).catch(() => {});
    document.getElementById('enterFullscreenBtn')?.addEventListener('click', reqFs);
    document.getElementById('fsPromptEnterBtn')?.addEventListener('click', reqFs);

    // Detect browser reload during an active attempt
    try {
      const navEntry = performance.getEntriesByType?.('navigation')?.[0];
      if (navEntry && navEntry.type === 'reload' && interruptUrl && attemptId > 0) {
        sendEvent('page_reload', 'Examination page reloaded');
      }
    } catch (_) {}

    window.addEventListener('pagehide', () => {
      if (!isSubmitting && !isFinalized && !form.dataset.submitting) {
        reportDeparture('session_terminated', 'Page closed or navigated away', true);
      }
    });
    window.addEventListener('beforeunload', (e) => {
      if (!isSubmitting && !isFinalized && !form.dataset.submitting) {
        e.preventDefault();
        e.returnValue = '';
      }
    });
    form.addEventListener('submit', () => {
      isSubmitting = true;
      form.dataset.submitting = '1';
    });

    // Mark exam listeners initialized immediately (before any external CDN completes)
    form.dataset.ready = '1';
  }

  // ---------- Confirm Destructive Actions ----------
  document.querySelectorAll('[data-confirm]').forEach((el) => {
    el.addEventListener('click', (e) => {
      if (!window.confirm(el.dataset.confirm)) e.preventDefault();
    });
  });
  document.querySelectorAll('form[data-confirm-submit]').forEach((f) => {
    f.addEventListener('submit', (e) => {
      if (!window.confirm(f.dataset.confirmSubmit)) e.preventDefault();
    });
  });

  // ---------- Score Ring Animation (staff views only) ----------
  document.querySelectorAll('.score-ring').forEach((ring) => {
    const target = Math.max(0, Math.min(100, parseFloat(ring.dataset.value) || 0));
    let cur = 0;
    const step = Math.max(2, target / 24);
    const id = setInterval(() => {
      cur += step;
      if (cur >= target) { cur = target; clearInterval(id); }
      ring.style.setProperty('--val', cur);
    }, 22);
  });

  // ---------- Auto-grow Textareas ----------
  document.querySelectorAll('textarea[data-autogrow]').forEach((t) => {
    const grow = () => { t.style.height = 'auto'; t.style.height = t.scrollHeight + 'px'; };
    t.addEventListener('input', grow);
    grow();
  });
})();
