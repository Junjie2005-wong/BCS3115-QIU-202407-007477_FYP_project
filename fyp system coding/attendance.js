document.addEventListener('DOMContentLoaded', () => {
  const readerElement = document.getElementById('qr-reader');
  const scannerIdle = document.getElementById('scanner-idle');
  const scannerButton = document.getElementById('scanner-button');
  const statusElement = document.getElementById('scan-status');
  const resultElement = document.getElementById('scan-result');
  const activitySelect = document.getElementById('activity');
  if (!readerElement || !scannerButton || !statusElement || !resultElement || !activitySelect) return;

  document.body.classList.add('page-attendance');
  const endpoint = 'qr-attendance.php';
  const scanner = window.Html5Qrcode ? new Html5Qrcode(readerElement.id) : null;
  let csrfToken = '';
  let cameraRunning = false;
  let processingScan = false;

  // Backup Method (Method 2): Training Class QR elements
  const classActivitySelect = document.getElementById('class-qr-activity');
  const classTypeWrap = document.getElementById('class-qr-type-wrap');
  const classTypeSelect = document.getElementById('class-qr-type');
  const classDurationSelect = document.getElementById('class-qr-duration');
  const classGenerateBtn = document.getElementById('class-qr-generate');
  const classFullscreenBtn = document.getElementById('class-qr-fullscreen');
  const classCopyBtn = document.getElementById('class-qr-copy');
  const classCloseBtn = document.getElementById('class-qr-close');
  const classStatusEl = document.getElementById('class-qr-status');
  const classIdleEl = document.getElementById('class-qr-idle');
  const classActiveEl = document.getElementById('class-qr-active');
  const classMetaLabel = document.getElementById('class-qr-meta-label');
  const classCountdownEl = document.getElementById('class-qr-countdown');
  const classCountEl = document.getElementById('class-qr-count');
  const classCanvasEl = document.getElementById('class-qr-canvas');
  const classUrlEl = document.getElementById('class-qr-url');
  const classFeedWrap = document.getElementById('class-qr-feed-wrap');
  const classFeedEl = document.getElementById('class-qr-feed');
  const classModalEl = document.getElementById('class-qr-modal');
  const classModalCloseBtn = document.getElementById('class-qr-modal-close');
  const classModalLabel = document.getElementById('class-qr-modal-label');
  const classModalTimer = document.getElementById('class-qr-modal-timer');
  const classModalCount = document.getElementById('class-qr-modal-count');
  const classModalCanvas = document.getElementById('class-qr-modal-canvas');

  let activeClassSession = null;
  let countdownInterval = null;
  let pollInterval = null;
  let renderedClassUrl = '';
  let rotatingClassQr = false;

  const showStatus = (message, isError = false) => {
    statusElement.textContent = message;
    statusElement.className = `notice ${isError ? 'notice-yellow' : 'notice-green'}`;
  };

  const showClassStatus = (message, isError = false) => {
    if (!classStatusEl) return;
    classStatusEl.textContent = message;
    classStatusEl.className = `notice ${isError ? 'notice-yellow' : 'notice-green'}`;
  };

  const showResult = (title, detail) => {
    resultElement.replaceChildren();
    const heading = document.createElement('strong');
    heading.textContent = title;
    const description = document.createElement('span');
    description.textContent = detail;
    resultElement.append(heading, description);
  };

  const formatCountdown = totalSeconds => {
    const secs = Math.max(0, Math.floor(totalSeconds));
    const hrs = Math.floor(secs / 3600);
    const mins = Math.floor((secs % 3600) / 60);
    const rem = secs % 60;
    const pad = n => String(n).padStart(2, '0');
    return hrs > 0 ? `${hrs}:${pad(mins)}:${pad(rem)}` : `${pad(mins)}:${pad(rem)}`;
  };

  const renderQrInto = (container, text, size) => {
    if (!container) return;
    container.replaceChildren();
    if (!window.QRCode) {
      container.textContent = 'QR code library failed to load. Check internet connection.';
      return;
    }
    new QRCode(container, {
      text,
      width: size,
      height: size,
      colorDark: '#121212',
      colorLight: '#ffffff',
      correctLevel: QRCode.CorrectLevel.M
    });
  };

  const stopClassTimers = () => {
    if (countdownInterval) {
      clearInterval(countdownInterval);
      countdownInterval = null;
    }
    if (pollInterval) {
      clearInterval(pollInterval);
      pollInterval = null;
    }
  };

  const renderCheckinFeed = recent => {
    if (!classFeedEl || !classFeedWrap) return;
    classFeedEl.replaceChildren();
    if (!Array.isArray(recent) || recent.length === 0) {
      const empty = document.createElement('div');
      empty.className = 'class-qr-feed-empty';
      empty.textContent = 'Waiting for students to scan the class QR code…';
      classFeedEl.append(empty);
      return;
    }
    recent.forEach(item => {
      const row = document.createElement('div');
      row.className = 'class-qr-feed-row';
      const left = document.createElement('strong');
      left.textContent = `${item.student_name} (${item.student_code})`;
      const right = document.createElement('small');
      right.textContent = item.recorded_at ? item.recorded_at.slice(11, 16) : item.attended_on;
      row.append(left, right);
      classFeedEl.append(row);
    });
  };

  const updateCountdownUI = () => {
    if (!activeClassSession) return;
    const left = Math.max(0, Math.round((activeClassSession.expiresAtMs - Date.now()) / 1000));
    const text = left > 0 ? `New QR in ${formatCountdown(left)}` : 'Refreshing QR…';
    if (classCountdownEl) classCountdownEl.textContent = text;
    if (classModalTimer) classModalTimer.textContent = text;
    if (left <= 0 && !rotatingClassQr) {
      void createClassQr(true);
    }
  };

  const clearClassQrDisplay = (statusMsg = 'No active training class QR code. Click "Show class QR" to start.', isError = false) => {
    stopClassTimers();
    activeClassSession = null;
    renderedClassUrl = '';
    if (classIdleEl) classIdleEl.hidden = false;
    if (classActiveEl) classActiveEl.hidden = true;
    if (classFullscreenBtn) classFullscreenBtn.hidden = true;
    if (classCopyBtn) classCopyBtn.hidden = true;
    if (classCloseBtn) classCloseBtn.hidden = true;
    if (classFeedWrap) classFeedWrap.hidden = true;
    if (classModalEl) classModalEl.hidden = true;
    if (classGenerateBtn) classGenerateBtn.textContent = 'Show class QR';
    showClassStatus(statusMsg, isError);
  };

  const applyClassQrSession = (payload, statusMsg = null) => {
    if (!payload || !payload.active) {
      clearClassQrDisplay();
      return;
    }
    const expiresAtMs = Date.now() + (Number(payload.remaining_seconds || 0) * 1000);
    activeClassSession = {
      ...payload,
      expiresAtMs
    };

    const labelText = payload.activity === 'Training'
      ? `Training (${payload.training_type}) · ${payload.session_date}`
      : `${payload.activity} · ${payload.session_date}`;
    const countText = `${payload.checkin_count || 0} checked in`;

    if (classMetaLabel) classMetaLabel.textContent = labelText;
    if (classModalLabel) classModalLabel.textContent = labelText;
    if (classCountEl) classCountEl.textContent = countText;
    if (classModalCount) classModalCount.textContent = countText;
    if (classUrlEl) classUrlEl.textContent = payload.checkin_url || '';

    if (payload.checkin_url && payload.checkin_url !== renderedClassUrl) {
      renderQrInto(classCanvasEl, payload.checkin_url, 224);
      renderQrInto(classModalCanvas, payload.checkin_url, 320);
      renderedClassUrl = payload.checkin_url;
    }

    if (classIdleEl) classIdleEl.hidden = true;
    if (classActiveEl) classActiveEl.hidden = false;
    if (classFullscreenBtn) classFullscreenBtn.hidden = false;
    if (classCopyBtn) classCopyBtn.hidden = false;
    if (classCloseBtn) classCloseBtn.hidden = false;
    if (classFeedWrap) classFeedWrap.hidden = false;
    if (classGenerateBtn) classGenerateBtn.textContent = 'Refresh QR';

    renderCheckinFeed(payload.recent_checkins || []);
    if (statusMsg) {
      showClassStatus(statusMsg, false);
    } else {
      const mins = classDurationSelect ? Number(classDurationSelect.value) : 2;
      showClassStatus(`Training class QR is live and automatically refreshes every ${mins} minutes.`, false);
    }

    updateCountdownUI();
    if (!countdownInterval) {
      countdownInterval = setInterval(updateCountdownUI, 1000);
    }
    if (!pollInterval) {
      pollInterval = setInterval(() => { void loadClassQrStatus(true); }, 5000);
    }
  };

  const loadClassQrStatus = async (silent = false) => {
    if (!classGenerateBtn) return;
    try {
      const response = await fetch(`${endpoint}?api=class_qr_status`, { credentials: 'same-origin' });
      const payload = await response.json();
      if (!response.ok) throw new Error(payload.error || 'Could not load class QR status.');
      if (payload.active) {
        applyClassQrSession(payload);
      } else if (!silent) {
        clearClassQrDisplay('Ready. Click "Show class QR" whenever camera/scanner is unavailable.', false);
      } else if (activeClassSession) {
        clearClassQrDisplay('Training class QR session is no longer active.', true);
      }
    } catch (error) {
      if (!silent) {
        showClassStatus(error.message || 'Could not check class QR status.', true);
      }
    }
  };

  const createClassQr = async (isRotation = false) => {
    if (!csrfToken || !classGenerateBtn) return;
    if (isRotation) {
      if (rotatingClassQr || !activeClassSession) return;
      rotatingClassQr = true;
    }
    classGenerateBtn.disabled = true;
    if (!isRotation) {
      showClassStatus('Generating secure training class QR code…', false);
    }
    try {
      const response = await fetch(`${endpoint}?api=create_class_qr`, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-Token': csrfToken
        },
        body: JSON.stringify({
          activity: classActivitySelect ? classActivitySelect.value : 'Training',
          training_type: classTypeSelect ? classTypeSelect.value : 'Regular',
          duration_minutes: classDurationSelect ? Number(classDurationSelect.value) : 2,
          is_rotation: isRotation
        })
      });
      const payload = await response.json();
      if (!response.ok) throw new Error(payload.error || 'Could not generate class QR.');
      applyClassQrSession(payload, payload.message || 'Training class QR code is live.');
    } catch (error) {
      showClassStatus(error.message || 'Failed to generate class QR code.', true);
    } finally {
      rotatingClassQr = false;
      classGenerateBtn.disabled = false;
    }
  };

  const closeClassQr = async () => {
    if (!csrfToken || !classCloseBtn) return;
    classCloseBtn.disabled = true;
    try {
      const response = await fetch(`${endpoint}?api=close_class_qr`, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-Token': csrfToken
        },
        body: '{}'
      });
      const payload = await response.json();
      if (!response.ok) throw new Error(payload.error || 'Could not close class QR.');
      clearClassQrDisplay(payload.message || 'Training class QR closed.', false);
    } catch (error) {
      showClassStatus(error.message || 'Could not close class QR.', true);
    } finally {
      classCloseBtn.disabled = false;
    }
  };

  const stopCamera = async () => {
    if (!cameraRunning) return;
    await scanner.stop();
    cameraRunning = false;
    await scanner.clear();
    if (scannerIdle) scannerIdle.hidden = false;
  };

  const saveAttendance = async qrToken => {
    if (processingScan) return;
    processingScan = true;
    scannerButton.disabled = true;
    try {
      await stopCamera();
      showStatus('QR detected. Verifying student…');
      const response = await fetch(`${endpoint}?api=scan`, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-Token': csrfToken
        },
        body: JSON.stringify({
          qr_token: qrToken,
          activity: activitySelect.value
        })
      });
      const payload = await response.json();
      if (!response.ok) throw new Error(payload.error || 'Attendance could not be saved.');

      showStatus('Student verified and attendance recorded.');
      showResult(
        `${payload.student_name} (${payload.student_code})`,
        `${payload.activity} attendance recorded on ${payload.attended_on}.`
      );
      if (activeClassSession) {
        void loadClassQrStatus(true);
      }
    } catch (error) {
      console.error('QR attendance scan failed.', error);
      showStatus(error.message || 'Unable to verify this QR code.', true);
      showResult('Attendance not recorded', error.message || 'Try again, use Method 2 (Training Class QR), or manual attendance.');
    } finally {
      processingScan = false;
      scannerButton.disabled = false;
      scannerButton.textContent = 'Scan next student';
    }
  };

  const startCamera = async () => {
    if (!scanner || !csrfToken) return;
    scannerButton.disabled = true;
    try {
      await scanner.start(
        { facingMode: 'environment' },
        { fps: 10, qrbox: { width: 250, height: 250 } },
        decodedText => { void saveAttendance(decodedText); },
        () => {}
      );
      cameraRunning = true;
      if (scannerIdle) scannerIdle.hidden = true;
      scannerButton.textContent = 'Stop camera';
      showStatus('Camera is on. Position the student QR code inside the frame.');
    } catch (error) {
      console.error('QR attendance camera could not start.', error);
      showStatus('Camera unavailable. Use Method 2 (Show training class QR) on the right so students can scan from their own device.', true);
    } finally {
      scannerButton.disabled = false;
    }
  };

  const initialize = async () => {
    try {
      const response = await fetch(`${endpoint}?api=csrf`, { credentials: 'same-origin' });
      const payload = await response.json();
      if (!response.ok) throw new Error(payload.error || 'Sign in to use QR attendance.');
      csrfToken = payload.csrf_token;

      if (classGenerateBtn) {
        classGenerateBtn.disabled = false;
        void loadClassQrStatus(false);
      }

      if (!scanner) {
        showStatus('Camera scanner library unavailable. You can still use Method 2 (Show training class QR).', true);
      } else {
        scannerButton.disabled = false;
        showStatus('Scanner ready. Choose an activity and start the camera.');
      }
    } catch (error) {
      showStatus(error.message || 'Scanner setup failed. Reload the page and try again.', true);
      showClassStatus(error.message || 'Setup failed. Reload the page.', true);
    }
  };

  scannerButton.addEventListener('click', () => {
    if (cameraRunning) {
      stopCamera()
        .then(() => {
          scannerButton.textContent = 'Start camera';
          showStatus('Camera stopped.');
        })
        .catch(error => {
          console.error('QR attendance camera could not stop.', error);
          showStatus('Camera could not be stopped cleanly. Reload the page.', true);
        });
      return;
    }
    void startCamera();
  });

  if (classActivitySelect && classTypeWrap) {
    const syncTypeVisibility = () => {
      classTypeWrap.hidden = classActivitySelect.value !== 'Training';
    };
    classActivitySelect.addEventListener('change', syncTypeVisibility);
    syncTypeVisibility();
  }

  if (classGenerateBtn) {
    classGenerateBtn.addEventListener('click', () => { void createClassQr(false); });
  }
  if (classCloseBtn) {
    classCloseBtn.addEventListener('click', () => { void closeClassQr(); });
  }
  if (classFullscreenBtn && classModalEl) {
    classFullscreenBtn.addEventListener('click', () => {
      classModalEl.hidden = false;
    });
  }
  if (classModalCloseBtn && classModalEl) {
    classModalCloseBtn.addEventListener('click', () => {
      classModalEl.hidden = true;
    });
  }
  if (classModalEl) {
    classModalEl.addEventListener('click', event => {
      if (event.target === classModalEl) {
        classModalEl.hidden = true;
      }
    });
  }
  if (classCopyBtn) {
    classCopyBtn.addEventListener('click', async () => {
      if (!activeClassSession || !activeClassSession.checkin_url) return;
      try {
        await navigator.clipboard.writeText(activeClassSession.checkin_url);
        showClassStatus('Check-in link copied to clipboard.', false);
      } catch {
        showClassStatus('Copy failed — select and copy the link shown below the QR code.', true);
      }
    });
  }

  void initialize();
});
