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

  // ---------- Distraction-Free 250-MCQ Lab Examination Engine ----------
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
    let interruptionCount = parseInt(form.dataset.initialInterruptions || '0', 10);
    let isSubmitting = false;
    let currentIndex = 0;

    // In-memory retry queue for transient network hiccups
    const pendingSaves = new Map();
    let flushing = false;

    const saveStatusEl = document.getElementById('autosaveStatus');
    const switchBadgeEl = document.getElementById('interruptionCount');
    const warningModalEl = document.getElementById('integrityModal');
    const warningTextEl = document.getElementById('integrityModalText');
    const submitModalEl = document.getElementById('submitConfirmModal');
    const submitSummaryEl = document.getElementById('submitSummaryText');

    const warningModal = (warningModalEl && window.bootstrap) ? new window.bootstrap.Modal(warningModalEl) : null;
    const submitModal = (submitModalEl && window.bootstrap) ? new window.bootstrap.Modal(submitModalEl) : null;

    const setSaveStatus = (html) => {
      if (saveStatusEl) saveStatusEl.innerHTML = html;
    };

    const submitExam = (reason) => {
      if (isSubmitting) return;
      isSubmitting = true;
      form.dataset.submitting = '1';
      if (reason) {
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

    // Keyboard navigation (Left/Right arrow keys when not inside text inputs)
    document.addEventListener('keydown', (e) => {
      if (!singleMode) return;
      if (e.altKey && e.key === 'ArrowRight') showQuestion(currentIndex + 1);
      if (e.altKey && e.key === 'ArrowLeft') showQuestion(currentIndex - 1);
    });

    // Final submission modal
    const openSubmitBtn = document.getElementById('openSubmitModalBtn');
    const confirmSubmitBtn = document.getElementById('confirmFinalSubmitBtn');
    if (openSubmitBtn && submitModal) {
      openSubmitBtn.addEventListener('click', () => {
        const answered = document.querySelectorAll('.question-card.answered').length;
        const left = Math.max(0, totalQuestions - answered);
        if (submitSummaryEl) {
          submitSummaryEl.innerHTML = `You have answered <strong>${answered}</strong> of <strong>${totalQuestions}</strong> questions.`
            + (left > 0 ? ` <span class="text-danger fw-semibold">${left} unanswered.</span>` : ' All questions answered.');
        }
        submitModal.show();
      });
    }
    if (confirmSubmitBtn) {
      confirmSubmitBtn.addEventListener('click', () => submitExam(''));
    }

    // Server-authoritative display countdown (real deadline is enforced on PHP server)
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
    const timerInt = setInterval(tick, 1000);

    // Autosave with retry queue
    const flushSaves = () => {
      if (flushing || pendingSaves.size === 0 || !autosaveUrl || attemptId <= 0) return;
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
        const qid = radio.dataset.qid;
        const oid = radio.value;
        document.getElementById('q-' + qid)?.classList.add('answered');
        document.querySelector(`[data-jump-question="${qid}"]`)?.classList.add('answered');
        updateProgress();
        pendingSaves.set(qid, oid);
        flushSaves();
      });
    });

    // Interruption Monitoring (honest browser-level events)
    let lastLogAt = 0;
    const logInterruption = (eventType, details) => {
      if (isSubmitting || !interruptUrl || attemptId <= 0) return;
      const now = Date.now();
      if (now - lastLogAt < 1200 && eventType !== 'session_terminated') return;
      lastLogAt = now;

      interruptionCount++;
      if (switchBadgeEl) switchBadgeEl.textContent = String(interruptionCount);

      const payload = new URLSearchParams({
        csrf_token: csrf,
        attempt_id: String(attemptId),
        quiz_id: String(quizId),
        event_type: eventType,
        details: details || '',
        client_time: new Date().toISOString(),
      });

      if (eventType === 'session_terminated' && navigator.sendBeacon) {
        navigator.sendBeacon(interruptUrl, payload);
        return;
      }

      fetch(interruptUrl, {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json', 'X-CSRF-Token': csrf },
        body: payload,
        credentials: 'same-origin',
        keepalive: true,
      }).catch(() => {});

      const labels = {
        visibility_hidden: 'Tab switch / hidden window detected',
        window_blur: 'Examination window lost focus',
        fullscreen_exit: 'Fullscreen mode exited',
      };
      if (policy === 'auto_submit' && maxSwitches > 0 && interruptionCount >= maxSwitches) {
        submitExam('interruption_limit');
        return;
      }
      if (policy !== 'log' && warningModal && warningTextEl) {
        const limitText = maxSwitches > 0 ? ` (${interruptionCount} of ${maxSwitches})` : ` (Total: ${interruptionCount})`;
        warningTextEl.textContent = `${labels[eventType] || 'Interruption recorded'}${limitText}. Your saved answers are intact. This event has been logged.`;
        warningModal.show();
      }
    };

    document.addEventListener('visibilitychange', () => {
      if (document.hidden) logInterruption('visibility_hidden', 'Document hidden or tab switched');
    });
    window.addEventListener('blur', () => {
      setTimeout(() => {
        if (!document.hasFocus() && !document.hidden) logInterruption('window_blur', 'Browser lost focus');
      }, 250);
    });
    window.addEventListener('focus', () => {
      if (interruptUrl && attemptId > 0 && !isSubmitting) {
        const p = new URLSearchParams({ csrf_token: csrf, attempt_id: String(attemptId), quiz_id: String(quizId), event_type: 'window_focus', details: 'Returned to examination window', client_time: new Date().toISOString() });
        fetch(interruptUrl, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': csrf }, body: p, credentials: 'same-origin', keepalive: true }).catch(() => {});
      }
    });
    window.addEventListener('offline', () => {
      setSaveStatus('<span class="text-danger"><i class="bi bi-wifi-off"></i> Offline — queued</span>');
    });
    window.addEventListener('online', () => {
      flushSaves();
      if (interruptUrl && attemptId > 0 && !isSubmitting) {
        const p = new URLSearchParams({ csrf_token: csrf, attempt_id: String(attemptId), quiz_id: String(quizId), event_type: 'network_online', details: 'Network connection restored', client_time: new Date().toISOString() });
        fetch(interruptUrl, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': csrf }, body: p, credentials: 'same-origin', keepalive: true }).catch(() => {});
      }
    });
    // Detect browser reload during an active attempt
    try {
      const navEntry = performance.getEntriesByType?.('navigation')?.[0];
      if (navEntry && navEntry.type === 'reload' && interruptUrl && attemptId > 0) {
        const p = new URLSearchParams({ csrf_token: csrf, attempt_id: String(attemptId), quiz_id: String(quizId), event_type: 'page_reload', details: 'Examination page reloaded', client_time: new Date().toISOString() });
        fetch(interruptUrl, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': csrf }, body: p, credentials: 'same-origin', keepalive: true }).catch(() => {});
      }
    } catch (_) {}
    document.addEventListener('fullscreenchange', () => {
      if (!document.fullscreenElement && !isSubmitting) logInterruption('fullscreen_exit', 'Exited fullscreen');
    });
    document.getElementById('enterFullscreenBtn')?.addEventListener('click', () => {
      document.documentElement.requestFullscreen?.().catch(() => {});
    });

    window.addEventListener('pagehide', () => {
      if (!isSubmitting && !form.dataset.submitting) {
        logInterruption('session_terminated', 'Page closed or navigated away');
      }
    });
    window.addEventListener('beforeunload', (e) => {
      if (!isSubmitting && !form.dataset.submitting) {
        e.preventDefault();
        e.returnValue = '';
      }
    });
    form.addEventListener('submit', () => {
      isSubmitting = true;
      form.dataset.submitting = '1';
    });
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
