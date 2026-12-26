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

  const showStatus = (message, isError = false) => {
    statusElement.textContent = message;
    statusElement.className = `notice ${isError ? 'notice-yellow' : 'notice-green'} section-gap`;
  };

  const showResult = (title, detail) => {
    resultElement.replaceChildren();
    const heading = document.createElement('strong');
    heading.textContent = title;
    const description = document.createElement('span');
    description.textContent = detail;
    resultElement.append(heading, description);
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
    } catch (error) {
      console.error('QR attendance scan failed.', error);
      showStatus(error.message || 'Unable to verify this QR code.', true);
      showResult('Attendance not recorded', error.message || 'Try again or use manual attendance.');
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
      showStatus(error.message || 'Camera could not start. Check permissions and use HTTPS or localhost.', true);
    } finally {
      scannerButton.disabled = false;
    }
  };

  const initialize = async () => {
    if (!scanner) {
      showStatus('QR scanner could not load. Check your internet connection and reload.', true);
      return;
    }
    try {
      const response = await fetch(`${endpoint}?api=csrf`, { credentials: 'same-origin' });
      const payload = await response.json();
      if (!response.ok) throw new Error(payload.error || 'Sign in to use QR attendance.');
      csrfToken = payload.csrf_token;
      scannerButton.disabled = false;
      showStatus('Scanner ready. Choose an activity and start the camera.');
    } catch (error) {
      showStatus(error.message || 'Scanner setup failed. Reload the page and try again.', true);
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

  void initialize();
});
