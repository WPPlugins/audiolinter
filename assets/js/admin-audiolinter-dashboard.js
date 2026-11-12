// Shared with audiolinter-core.js; the local fallback keeps this file safe if
// core is ever not enqueued on a screen (AUD-C-002).
const escapeHtml =
  window.AudioLinterEscapeHtml ||
  ((value) =>
    String(value === null || value === undefined ? '' : value).replace(
      /[&<>"']/g,
      (char) =>
        ({
          '&': '&amp;',
          '<': '&lt;',
          '>': '&gt;',
          '"': '&quot;',
          "'": '&#39;',
        })[char]
    ));

let lufsChartInstance = null;
let currentInsights = null;
let currentPostId = null;
let chartVisibility = { lufs: true, peak: true, deadair: true };
let isDashboardProcessing = false;
let dashboardProcessingMessage = '';
// Signature of what the insights modal currently shows. The 5s background poll
// only re-renders when this changes, so a finished result no longer rebuilds
// the chart / fix box / <audio> every tick (which reset playback to 0:00 and
// flickered the table).
let lastModalRenderSig = null;
// Guards against overlapping background polls: if a bulk-status request runs
// longer than the 5s interval, the next tick is skipped instead of racing it,
// so a slower earlier response cannot overwrite a newer one (F-10).
let dashboardPollInFlight = false;

(function () {
  const config = window.audiolinterData || {};
  const restBaseUrl = (config.wpRestBaseUrl || '/wp-json/').replace(/\/?$/, '/');
  const nonce = config.wpRestNonce || config.nonce || '';
  const buildRestRoute = window.AudioLinterBuildRestRoute;
  const buildFixedAudioDownloadUrl = (fixedFile) =>
    buildRestRoute(
      restBaseUrl,
      `audiolinter/v1/download-fixed?file_path=${encodeURIComponent(fixedFile)}&` +
        `_wpnonce=${encodeURIComponent(nonce)}`
    );

  const overlay = document.getElementById('audiolinterModal');
  const closeBtn = overlay ? overlay.querySelector('.audiolinter-close-btn') : null;
  const modalContent = overlay ? overlay.querySelector('.audiolinter-modal-content') : null;
  const chartCanvas = document.getElementById('lufsChart');
  let pendingResumeStarted = false;
  const tabInfo = document.getElementById('audiolinterTabInfo');
  const actionList = document.getElementById('audiolinterActionList');
  const tabButtons = document.querySelectorAll('.audiolinter-tab-btn');

  if (!overlay || !closeBtn || !modalContent || !chartCanvas || !tabInfo || !actionList) {
    return;
  }

  function getInsightsButtons() {
    return document.querySelectorAll('.audiolinter-insights-btn');
  }

  function sleep(ms) {
    return new Promise((resolve) => window.setTimeout(resolve, ms));
  }

  function getActiveTabName() {
    const activeTab = document.querySelector('.audiolinter-tab-btn.active');
    return activeTab ? activeTab.getAttribute('data-tab') || 'overview' : 'overview';
  }

  // mm:ss (or h:mm:ss for long files) from a seconds value.
  function formatDuration(seconds) {
    const total = Math.max(0, Math.round(Number(seconds) || 0));
    const mins = Math.floor(total / 60);
    const secs = total % 60;
    if (mins >= 60) {
      const hours = Math.floor(mins / 60);
      const remMins = mins % 60;
      return `${hours}:${String(remMins).padStart(2, '0')}:${String(secs).padStart(2, '0')}`;
    }
    return `${mins}:${String(secs).padStart(2, '0')}`;
  }

  // Fingerprint of everything the modal render depends on, so the background
  // poll can detect "nothing changed" and skip a destructive re-render.
  function buildModalRenderSignature(insights, tabName) {
    const data = insights && typeof insights === 'object' ? insights : {};
    const timeline = Array.isArray(data.loudness_over_time)
      ? data.loudness_over_time.length
      : 0;
    const deadAir = Array.isArray(data.dead_air_details)
      ? data.dead_air_details.length
      : 0;
    return [
      tabName,
      data.status ?? '',
      data.lufs ?? '',
      data.true_peak ?? data.peak ?? '',
      data.dead_air_incidents ?? '',
      data.duration_seconds ?? '',
      data.fixed_file ?? '',
      data.fix_status ?? '',
      data.download_expires_at ?? '',
      data.source_filename ?? '',
      timeline,
      deadAir,
    ].join('|');
  }

  function isBackendFetchError(error) {
    return error instanceof TypeError;
  }

  const parseJsonSafely = window.AudioLinterParseJsonSafely;
  const AudioLinterQuotaExceededError = window.AudioLinterQuotaExceededError;
  const AudioLinterTaskMonitorApi = window.AudioLinterTaskMonitorApi;
  const AudioLinterTaskMonitorUI = window.AudioLinterTaskMonitorUI;
  const AudioLinterTaskMonitor = window.AudioLinterTaskMonitor;
  const AudioLinterUploadApiClient = window.AudioLinterUploadApiClient;
  const AudioLinterMultipartUploader = window.AudioLinterMultipartUploader;
  const AudioLinterFormatBytes = window.AudioLinterFormatBytes;
  const AudioLinterResolveApiError = window.AudioLinterResolveApiError;
  const AudioLinterResolvePeakDbfs = window.AudioLinterResolvePeakDbfs;
  const AudioLinterEvaluateAnalysisMetrics = window.AudioLinterEvaluateAnalysisMetrics;
  const AudioLinterStatusPillLabel = window.AudioLinterStatusPillLabel;
  const upsellManager = window.AudioLinterUpsell;

  if (
    typeof parseJsonSafely !== 'function' ||
    typeof AudioLinterQuotaExceededError !== 'function' ||
    typeof AudioLinterTaskMonitorApi !== 'function' ||
    typeof AudioLinterTaskMonitorUI !== 'function' ||
    typeof AudioLinterTaskMonitor !== 'function' ||
    typeof AudioLinterUploadApiClient !== 'function' ||
    typeof AudioLinterMultipartUploader !== 'function' ||
    typeof AudioLinterFormatBytes !== 'function' ||
    typeof AudioLinterResolveApiError !== 'function' ||
    typeof AudioLinterResolvePeakDbfs !== 'function' ||
    typeof AudioLinterEvaluateAnalysisMetrics !== 'function' ||
    !upsellManager
  ) {
    return;
  }

  const uploadMaxFileSizeBytes = Number(config.uploadMaxFileSizeBytes || 0);

  function formatTime(seconds) {
    const total = Math.max(0, Math.floor(Number(seconds) || 0));
    const minutes = String(Math.floor(total / 60)).padStart(2, '0');
    const secs = String(total % 60).padStart(2, '0');
    return `${minutes}:${secs}`;
  }

  function getAudioState(data) {
    const evaluation = AudioLinterEvaluateAnalysisMetrics(data);

    return {
      hasMetrics: evaluation.hasMetrics,
      status: evaluation.status,
      isGreen: evaluation.status === 'green',
      isLoudnessCompliant: evaluation.isLoudnessCompliant,
      recommendation: evaluation.recommendation,
      lufs: evaluation.lufs,
      peak: evaluation.peakDbfs,
      deadAir: evaluation.deadAir,
      lra: evaluation.lra,
      hasLra: evaluation.hasLra,
      lraTier: evaluation.lraTier,
      targets: evaluation.targets,
    };
  }

  function normalizeInsights(data) {
    const next = { ...(data || {}) };
    const audioState = getAudioState(next);

    if (audioState.hasMetrics) {
      next.status = audioState.status;
      next.peak = audioState.peak;
      next.peak_dbfs = audioState.peak;
    }

    return next;
  }

  function getFixArtifactState(data) {
    const fixStatus = String(data?.fix_status || '').trim();
    const fixedFile = String(data?.fixed_file || '').trim();
    const fixedFilename = String(data?.fixed_filename || '').trim();
    const downloadAvailable = data?.download_available !== false && fixedFile !== '';
    const expiresAt = String(data?.download_expires_at || '').trim();
    let expired = false;
    let expiresLabel = '';

    if (expiresAt) {
      const expiresDate = new Date(expiresAt);
      if (!Number.isNaN(expiresDate.getTime())) {
        expired = expiresDate.getTime() <= Date.now();
        expiresLabel = expiresDate.toLocaleString();
      }
    }

    return {
      fixStatus: expired && fixStatus === 'fixed' ? 'expired' : fixStatus,
      fixedFile,
      fixedFilename: fixedFilename || (fixedFile ? String(fixedFile).split('/').pop() : ''),
      downloadAvailable: downloadAvailable && !expired,
      expiresAt,
      expiresLabel,
      expired,
    };
  }

  function ensureProcessingNotice() {
    let notice = document.getElementById('audiolinterProcessingNotice');
    if (!notice) {
      notice = document.createElement('div');
      notice.id = 'audiolinterProcessingNotice';
      notice.className = 'audiolinter-processing-notice';
      actionList.insertAdjacentElement('beforebegin', notice);
    }
    return notice;
  }

  function setDashboardBusyState(isBusy, message = '', percent = null) {
    isDashboardProcessing = isBusy;
    dashboardProcessingMessage = isBusy ? message : '';

    const notice = ensureProcessingNotice();
    if (isBusy) {
      const hasPercent = typeof percent === 'number' && Number.isFinite(percent);
      if (hasPercent) {
        // Determinate upload: a branded continuous bar that matches the editor
        // and the cloud-poll phase. Built once, then patched (no flash).
        let fill = notice.querySelector('.audiolinter-busy-bar__fill');
        if (!fill) {
          notice.innerHTML =
            '<div class="audiolinter-processing-inline">' +
            '<span class="audiolinter-spinner" aria-hidden="true"></span>' +
            '<span class="audiolinter-processing-text"></span>' +
            '</div>' +
            '<div class="audiolinter-busy-bar" aria-hidden="true">' +
            '<div class="audiolinter-busy-bar__fill"></div>' +
            '</div>';
          fill = notice.querySelector('.audiolinter-busy-bar__fill');
        }
        notice.querySelector('.audiolinter-processing-text').textContent =
          message || 'Uploading…';
        fill.style.width = `${Math.max(0, Math.min(100, Math.round(percent)))}%`;
      } else if (!notice.querySelector('.audiolinter-processing-text') ||
        notice.querySelector('.audiolinter-busy-bar')) {
        // Indeterminate busy: spinner + text (rebuild only when switching away
        // from the determinate bar layout, so steady-state messages don't flash).
        notice.innerHTML =
          '<span class="audiolinter-spinner" aria-hidden="true"></span>' +
          '<span class="audiolinter-processing-text"></span>';
        notice.querySelector('.audiolinter-processing-text').textContent =
          message || 'Processing audio in the cloud...';
      } else {
        notice.querySelector('.audiolinter-processing-text').textContent =
          message || 'Processing audio in the cloud...';
      }
      notice.classList.add('is-active');
      modalContent.classList.add('is-busy');
    } else {
      notice.classList.remove('is-active');
      notice.innerHTML = '';
      modalContent.classList.remove('is-busy');
    }

    tabButtons.forEach((button) => {
      button.disabled = isBusy;
    });

    getInsightsButtons().forEach((button) => {
      button.disabled = isBusy;
    });

    const triggerButton = document.getElementById('btnTriggerFix');
    if (triggerButton) {
      triggerButton.disabled = isBusy;
    }
  }

  function showQuotaUpsell(payload = {}, options = {}) {
    setDashboardBusyState(false, '');

    const notice = ensureProcessingNotice();
    upsellManager.handleQuotaExceeded({
      response: { status: 402 },
      payload,
      mountNode: notice,
      title: options.title || 'Upgrade to continue with AudioLinter',
      message: options.message || 'Your current AudioLinter quota has been exhausted. Upgrade to continue without leaving WordPress.',
      buttonLabel: options.buttonLabel || 'Upgrade now',
      autoOpen: options.autoOpen !== false,
    });

    return new AudioLinterQuotaExceededError(
      payload?.message || options.message || 'Your AudioLinter quota has been reached.'
    );
  }

  async function parseJsonWithQuotaHandling(response, options = {}) {
    const payload = await parseJsonSafely(response);

    if (upsellManager.isQuotaExceeded(response, payload)) {
      throw showQuotaUpsell(payload, options);
    }

    return payload;
  }

  function renderStatusCell(cell, data) {
    if (data.status === 'processing') {
      cell.innerHTML = '<span class="spinner is-active audiolinter-spinner-align"></span> Processing...';
      cell.setAttribute('data-status', 'processing');
      return;
    }

    if (data.status === 'error') {
      cell.innerHTML = '<span class="audiolinter-badge-failed">⚠️ Aborted</span>';
      cell.setAttribute('data-status', 'done');
      return;
    }

    const audioState = getAudioState(data);
    // Loudness target met (LUFS + True Peak) = what the cloud fix controls.
    // Dead air alone no longer marks a repaired file as Failed in the list.
    const statusHtml = audioState.isLoudnessCompliant
      ? '<span class="audiolinter-badge-passed">🟢 Passed</span>'
      : '<span class="audiolinter-badge-failed">🔴 Failed</span>';

    cell.innerHTML = statusHtml;
    cell.setAttribute('data-status', 'done');
  }

  function updateInsightsButton(postId, data) {
    const button = document.querySelector(`.audiolinter-insights-btn[data-post-id="${postId}"]`);
    if (!button) {
      return;
    }

    try {
      button.setAttribute('data-insights', JSON.stringify(data));
    } catch (_error) {
      // Ignore serialization edge cases.
    }
  }

  // The row's own target (its post may be judged against Spotify or EBU,
  // not the site default); falls back to the site targets.
  function rowTargets(tr, fallback) {
    const min = Number(tr?.getAttribute('data-target-min'));
    const max = Number(tr?.getAttribute('data-target-max'));
    const peak = Number(tr?.getAttribute('data-target-peak'));
    return {
      targetLufsMin: Number.isFinite(min) && tr?.hasAttribute('data-target-min') ? min : fallback.targetLufsMin,
      targetLufsMax: Number.isFinite(max) && tr?.hasAttribute('data-target-max') ? max : fallback.targetLufsMax,
      targetPeakMax: Number.isFinite(peak) && tr?.hasAttribute('data-target-peak') ? peak : fallback.targetPeakMax,
    };
  }

  // Targets for one post, from its row; the insights modal and its chart
  // judge the same post and must use the same numbers.
  function targetsForPost(postId, fallback) {
    const cell = document.querySelector(`.audiolinter-table-cell[data-post-id="${postId}"]`);
    const own = rowTargets(cell ? cell.closest('tr') : null, fallback);
    return { ...fallback, ...own, targetLufs: (own.targetLufsMin + own.targetLufsMax) / 2 };
  }

  // Channel strip: a compact loudness screen with the one note that matters.
  function renderMiniScreen(tr, data) {
    const screen = window.AudioLinterScreen;
    const labels = window.AudioLinterScreenL10n;
    const container = tr?.querySelector('[data-audiolinter-mini-screen]');
    if (!screen || !labels || !container || !data) {
      return;
    }
    const min = Number(tr.getAttribute('data-target-min'));
    const max = Number(tr.getAttribute('data-target-max'));
    if (!Number.isFinite(min) || !Number.isFinite(max)) {
      return;
    }
    screen.render(
      container,
      { history: data.loudness_over_time, deadAir: data.dead_air_details, duration: data.duration_seconds },
      { lufs: (min + max) / 2, toleranceLu: (max - min) / 2 },
      labels,
      { compact: true }
    );
  }

  function updateTableRow(postId, rawData) {
    const data = normalizeInsights(rawData);
    const statusCell = document.querySelector(`.audiolinter-table-cell[data-post-id="${postId}"]`);
    if (!statusCell) {
      return;
    }

    renderStatusCell(statusCell, data);

    const tr = statusCell.closest('tr');
    if (!tr) {
      return;
    }

    if (data.status === 'processing') {
      if (tr.querySelector('.column-audiolinter_lufs')) {
        tr.querySelector('.column-audiolinter_lufs').textContent = '…';
      }
      if (tr.querySelector('.column-audiolinter_peak')) {
        tr.querySelector('.column-audiolinter_peak').textContent = '…';
      }
      if (tr.querySelector('.column-audiolinter_deadair')) {
        tr.querySelector('.column-audiolinter_deadair').textContent = '…';
      }
      return;
    }

    if (!Object.prototype.hasOwnProperty.call(data, 'lufs')) {
      return;
    }

    const audioState = getAudioState(data);
    const targets = rowTargets(tr, audioState.targets);
    // Colour each metric by its own validity so a good LUFS isn't shown red
    // just because of dead air elsewhere.
    const lufsOk =
      audioState.lufs >= targets.targetLufsMin &&
      audioState.lufs <= targets.targetLufsMax;
    const peakOk = audioState.peak <= targets.targetPeakMax;
    renderMiniScreen(tr, data);
    const lufsClass = lufsOk ? 'is-green' : 'is-red';
    const peakClass = peakOk ? 'is-green' : 'is-red';
    const lufsTooltip =
      data.lufs < targets.targetLufsMin
        ? 'Average loudness is below the recommended podcast range.'
        : (data.lufs > targets.targetLufsMax
          ? 'Average loudness is above the recommended podcast range.'
          : 'Within the recommended loudness range.');
    const peakTooltip =
      data.peak !== undefined && Number(data.peak) > targets.targetPeakMax
        ? 'Peak level is above the safe ceiling and may clip on some players.'
        : 'Peak level is within the recommended range.';
    const deadAirTooltip =
      data.dead_air_incidents !== undefined && Number(data.dead_air_incidents) > 0
        ? 'Silent sections were detected and may sound like playback interruptions.'
        : 'No silent sections were detected.';

    if (tr.querySelector('.column-audiolinter_lufs')) {
      tr.querySelector('.column-audiolinter_lufs').innerHTML =
        `<span class="audiolinter-metric-value ${lufsClass} audiolinter-tooltip" title="${lufsTooltip}">${Number(data.lufs).toFixed(1)}</span>`;
    }

    if (tr.querySelector('.column-audiolinter_peak')) {
      const peakValue = data.peak !== undefined ? Number(data.peak).toFixed(1) + ' dBTP' : 'N/A';
      tr.querySelector('.column-audiolinter_peak').innerHTML =
        `<span class="audiolinter-metric-value ${peakClass} audiolinter-tooltip" title="${peakTooltip}">${peakValue}</span>`;
    }

    if (tr.querySelector('.column-audiolinter_deadair')) {
      const deadAirValue = data.dead_air_incidents !== undefined ? data.dead_air_incidents : '0';
      tr.querySelector('.column-audiolinter_deadair').innerHTML =
        `<span class="audiolinter-tooltip" title="${deadAirTooltip}">${deadAirValue}</span>`;
    }
  }

  function closeModal() {
    if (isDashboardProcessing) {
      return;
    }
    overlay.style.display = 'none';
    lastModalRenderSig = null;
  }

  function deadAirAnnotations(deadAirDetails) {
    return deadAirDetails.reduce((acc, segment, idx) => {
      const start = Number(segment.start ?? 0);
      const end = Number(segment.end ?? start);
      acc[`deadair_${idx}`] = {
        id: `deadair_${idx}`,
        type: 'box',
        xMin: start,
        xMax: end,
        yMin: -70,
        yMax: 6,
        backgroundColor: 'rgba(186, 26, 26, 0.14)',
        borderWidth: 0,
      };
      return acc;
    }, {});
  }

  function renderActionItems(tabName) {
    const audioTargets = targetsForPost(
      currentPostId,
      AudioLinterEvaluateAnalysisMetrics(currentInsights || {}).targets
    );
    const timeline = Array.isArray(currentInsights?.loudness_over_time)
      ? currentInsights.loudness_over_time
      : [];
    const deadAirDetails = Array.isArray(currentInsights?.dead_air_details)
      ? currentInsights.dead_air_details
      : [];
    const items = [];

    timeline.forEach((block) => {
      const timestamp = Number(block.timestamp ?? 0);
      const lufsVal = Number(block.short_term_lufs ?? block.lufs ?? -70);
      const peakVal = AudioLinterResolvePeakDbfs(block);

      if (
        chartVisibility.lufs === true &&
        (tabName === 'overview' || tabName === 'lufs') &&
        (lufsVal < audioTargets.targetLufsMin || lufsVal > audioTargets.targetLufsMax)
      ) {
        items.push(
          `<div class="audiolinter-action-item item-lufs"><span class="audiolinter-time-badge">${formatTime(timestamp)}</span><span>Average loudness outside the target range (${lufsVal.toFixed(1)} LUFS)</span></div>`
        );
      }

      if (
        chartVisibility.peak === true &&
        (tabName === 'overview' || tabName === 'peak') &&
        peakVal > audioTargets.targetPeakMax
      ) {
        items.push(
          `<div class="audiolinter-action-item item-peak"><span class="audiolinter-time-badge">${formatTime(timestamp)}</span><span>True peak above the safe ceiling (${peakVal.toFixed(1)} dBTP)</span></div>`
        );
      }
    });

    if (chartVisibility.deadair === true && (tabName === 'overview' || tabName === 'deadair')) {
      deadAirDetails.forEach((segment) => {
        const start = Number(segment.start ?? 0);
        const end = Number(segment.end ?? start);
        const duration = Number(segment.duration ?? 0);
        items.push(
          `<div class="audiolinter-action-item item-deadair"><span class="audiolinter-time-badge">${formatTime(start)}-${formatTime(end)}</span><span>Silent section detected (${duration.toFixed(2)}s)</span></div>`
        );
      });
    }

    if (items.length === 0) {
      actionList.innerHTML = '<div class="audiolinter-action-item">No critical action required ✅</div>';
      return;
    }

    actionList.innerHTML = items.join('');
  }

  async function saveResultToWordPress(qcResult, options = {}) {
    const bodyPayload = {
      post_id: currentPostId,
      qc_result: qcResult,
    };
    if (options.clearPending) {
      bodyPayload.clear_pending = true;
    }
    if (options.fixResult) {
      bodyPayload.fix_result = options.fixResult;
    }

    const response = await fetch(`${restBaseUrl}audiolinter/v1/save-qc-result`, {
      method: 'POST',
      headers: {
        'X-WP-Nonce': nonce,
        'Content-Type': 'application/json',
      },
      body: JSON.stringify(bodyPayload),
    });

    if (!response.ok) {
      throw new Error('Could not save analysis result to WordPress.');
    }

    return parseJsonSafely(response);
  }

  const uploadApiClient = new AudioLinterUploadApiClient({
    restBaseUrl,
    nonce,
  });

  async function uploadAudioViaStorage(audioFile) {
    const uploadLabel = audioFile && audioFile.name
      ? `Uploading ${audioFile.name}`
      : 'Uploading audio';
    const uploader = new AudioLinterMultipartUploader({
      apiClient: uploadApiClient,
      maxParallelUploads: 4,
      onProgress: ({ percent }) => {
        setDashboardBusyState(
          true,
          `${uploadLabel} … ${Math.round(percent)}%`,
          percent
        );
      },
    });

    const uploadResult = await uploader.uploadFile({
      file: audioFile,
      postId: currentPostId,
    });

    return uploadApiClient.startUploadAnalysis({
      postId: currentPostId,
      uploadSessionId: uploadResult.uploadSessionId,
    });
  }

  function resolveUploadErrorMessage(payload, fallbackMessage) {
    const error = AudioLinterResolveApiError(payload, fallbackMessage);

    switch (error.code) {
      case 'UPLOAD_TOO_LARGE':
        return `This file exceeds the maximum upload size of ${AudioLinterFormatBytes(uploadMaxFileSizeBytes)}.`;
      case 'UNSUPPORTED_MEDIA_TYPE':
        return 'This file format is not supported. Please choose an MP3, WAV, M4A, or AAC file.';
      case 'UPLOAD_SESSION_EXPIRED':
        return 'This upload took too long and the secure upload session expired. Please start again.';
      case 'UPLOAD_SESSION_INVALID_STATE':
        return 'This upload is no longer in a valid state. Please restart the analysis from the beginning.';
      case 'OBJECT_STORAGE_UNAVAILABLE':
      case 'OBJECT_STORAGE_DOWNLOAD_FAILED':
        return 'AudioLinter\'s upload storage is temporarily unavailable. Please try again in a moment.';
      case 'ANALYSIS_ALREADY_STARTED':
        return 'Analysis has already started for this file.';
      default:
        return error.message || fallbackMessage;
    }
  }

  async function notifyWordPressAboutPendingTask(taskId, actionType, pendingPostId = 0) {
    if (!taskId || !actionType || typeof ajaxurl === 'undefined') {
      return;
    }

    const formData = new FormData();
    formData.append('action', 'audiolinter_save_pending_task');
    if (typeof audiolinterData !== 'undefined' && audiolinterData.pendingTaskNonce) {
      formData.append('nonce', audiolinterData.pendingTaskNonce);
    }
    formData.append('task_id', taskId);
    formData.append('action_type', actionType);

    if (pendingPostId > 0) {
      formData.append('pending_post_id', String(pendingPostId));
    }

    try {
      await fetch(ajaxurl, { method: 'POST', body: formData });
    } catch (_error) {
      // Best-effort persistence for page reloads.
    }
  }

  async function fetchBulkStatusForPost(postId) {
    const response = await fetch(buildRestRoute(restBaseUrl, `audiolinter/v1/bulk-status?ids=${encodeURIComponent(postId)}`), {
      method: 'GET',
      headers: {
        'X-WP-Nonce': nonce,
      },
    });

    if (!response.ok) {
      throw new Error('Status could not be loaded.');
    }

    const payload = await response.json();
    return payload && typeof payload === 'object' ? payload[String(postId)] || null : null;
  }

  // Seeded from the server-rendered wrapper, then kept current by the usage
  // snapshot. Reading it from the fetch alone was not enough: refreshUsageCards
  // only runs *after* an analysis or fix, so on a plain page load the tier was
  // unknown and the insights panel showed free accounts a repair button that
  // could only fail.
  let accountTier = (
    document.querySelector('[data-audiolinter-tier]')?.getAttribute('data-audiolinter-tier') || ''
  ).toLowerCase();

  // Share of today's quota already used, 0…1, for the LED meter. Mirrors
  // usageLevel() in class-audiolinter-admin-ui.php.
  function usageLevel(used, capacity) {
    if (!(capacity > 0)) {
      return 0;
    }
    return Math.max(0, Math.min(1, used / capacity));
  }

  function buildUsageCardState(snapshot, cardType) {
    const resetAtRaw = typeof snapshot?.reset_at === 'string' ? snapshot.reset_at : '';
    const resetDate = resetAtRaw ? new Date(resetAtRaw) : null;
    const resetLabel =
      resetDate && !Number.isNaN(resetDate.getTime())
        ? `Resets at ${resetDate.toLocaleString()}.`
        : 'Resets daily.';

    if (cardType === 'plan') {
      const tier = String(snapshot?.tier || 'free').toLowerCase();
      const planLabels = {
        free: 'Free plan',
        pro: 'Pro plan',
        enterprise: 'Enterprise plan',
      };

      return {
        value: planLabels[tier] || 'Free plan',
        meta: String(snapshot?.site_url || 'Connected to your current WordPress site.'),
        detail: resetLabel,
      };
    }

    const entry = snapshot && typeof snapshot === 'object' ? snapshot[cardType] : null;
    if (!entry || typeof entry !== 'object') {
      return {
        value: 'Not available',
        meta: 'Usage data could not be loaded right now.',
        detail: resetLabel,
      };
    }

    if (entry.unlimited) {
      return {
        value: 'Unlimited',
        meta: 'No daily cap is enforced for this action.',
        detail: resetLabel,
      };
    }

    const used = Number(entry.used ?? 0);
    const limit = Number(entry.limit ?? 0);
    const bonusUnits = Number(entry.bonus_units ?? 0);
    const remaining = Number(entry.remaining ?? 0);

    if (bonusUnits > 0) {
      return {
        value: `${remaining} available / ${limit} base`,
        meta: `${bonusUnits} bonus granted today, ${used} used`,
        detail: resetLabel,
        level: usageLevel(used, limit + bonusUnits),
      };
    }

    return {
      value: `${used} / ${limit} used`,
      meta: `${remaining} remaining today`,
      detail: resetLabel,
      level: usageLevel(used, limit),
    };
  }

  function updateUsageCards(snapshot) {
    document.querySelectorAll('[data-account-usage-card]').forEach((card) => {
      const cardType = String(card.getAttribute('data-account-usage-card') || '').trim();
      if (!cardType) {
        return;
      }

      const nextState = buildUsageCardState(snapshot, cardType);
      const valueNode = card.querySelector('[data-account-usage-value]');
      const metaNode = card.querySelector('[data-account-usage-meta]');
      const detailNode = card.querySelector('[data-account-usage-detail]');

      if (valueNode) {
        valueNode.textContent = nextState.value;
      }
      if (metaNode) {
        metaNode.textContent = nextState.meta;
      }
      if (detailNode) {
        detailNode.textContent = nextState.detail;
      }
      const meterNode = card.querySelector('[data-account-usage-meter]');
      if (meterNode) {
        meterNode.style.setProperty('--al-level', String(nextState.level || 0));
      }
    });
  }

  async function refreshUsageCards() {
    const response = await fetch(`${restBaseUrl}audiolinter/v1/account/usage`, {
      method: 'GET',
      headers: {
        'X-WP-Nonce': nonce,
      },
    });

    if (!response.ok) {
      throw new Error('Usage could not be loaded.');
    }

    const payload = await response.json();
    const snapshot = payload && typeof payload === 'object' && payload.data
      ? payload.data
      : payload;

    if (snapshot && typeof snapshot === 'object') {
      accountTier = String(snapshot.tier || '').toLowerCase();
      updateUsageCards(snapshot);
    }
  }

  const taskMonitor = new AudioLinterTaskMonitor({
    api: new AudioLinterTaskMonitorApi({ restBaseUrl, nonce }),
    ui: new AudioLinterTaskMonitorUI({
      getCurrentPostId: () => currentPostId,
      updateTableRow,
      ensureProcessingNotice,
    }),
    sleep,
    onQuotaExceeded: ({ payload }) => {
      showQuotaUpsell(payload, {
        title: 'Upgrade to resume monitoring',
        message: 'Your quota has been reached. Upgrade to continue tracking audio jobs in real time.',
      });
    },
  });

  async function pollTaskUntilFinished(taskId) {
    return taskMonitor.waitForCompletion(taskId);
  }

  async function waitForFixedFile(postId, previousFixedFile) {
    const timeoutAt = Date.now() + 180000;

    while (Date.now() < timeoutAt) {
      const data = await fetchBulkStatusForPost(postId);
      if (data && data.fixed_file && data.fixed_file !== previousFixedFile) {
        return data.fixed_file;
      }
      await sleep(2500);
    }

    throw new Error('The repaired file was not provided in time.');
  }

  async function analyzeFixedAudio(fixedFile, resumeTaskId = "") {
    await saveResultToWordPress({ status: 'processing' });
    updateTableRow(currentPostId, { status: 'processing' });
    currentInsights = {
      ...(currentInsights || {}),
      status: 'processing',
      fix_status: 'reanalyzing',
      fixed_file: fixedFile,
      post_id: currentPostId,
    };
    updateInsightsButton(currentPostId, currentInsights);

    let analyzeResponse;
    let analyzePayload;
    try {
      const analyzeResult = await uploadApiClient.startFixedReanalysis({
        postId: currentPostId,
      });
      analyzeResponse = analyzeResult.response;
      analyzePayload = analyzeResult.payload;
    } catch (error) {
      if (isBackendFetchError(error)) {
        throw new Error('BACKEND_UNREACHABLE');
      }
      throw error;
    }

    if (upsellManager.isQuotaExceeded(analyzeResponse, analyzePayload)) {
      upsellManager.handleQuotaExceeded({
        response: analyzeResponse,
        payload: analyzePayload,
        mountNode: ensureProcessingNotice(),
        title: 'Upgrade to continue re-analysis',
        message: 'Your current quota does not cover another cloud analysis. Upgrade to continue instantly.',
        autoOpen: true,
      });

      throw new AudioLinterQuotaExceededError(
        analyzePayload?.message || 'Your AudioLinter quota has been reached.'
      );
    }

    analyzePayload = analyzePayload || {};

    if (analyzeResponse.status === 401 || analyzeResponse.status === 403) {
      throw new Error('Your WordPress session is not authorized for re-analysis.');
    }

    if (analyzeResponse.status === 410) {
      throw new Error('The repaired file is no longer available for re-analysis.');
    }

    if (analyzeResponse.status === 503) {
      throw new Error(resolveUploadErrorMessage(analyzePayload, 'The upload service is temporarily unavailable.'));
    }

    if (analyzeResponse.status === 400 || analyzeResponse.status === 422) {
      throw new Error(resolveUploadErrorMessage(analyzePayload, 'The repaired file could not be re-analyzed.'));
    }

    if (!analyzeResponse.ok || !analyzePayload.task_id) {
      throw new Error(resolveUploadErrorMessage(analyzePayload, 'The re-analysis job for the repaired file could not be created.'));
    }

    await notifyWordPressAboutPendingTask(analyzePayload.task_id, 'analyze', currentPostId);

    await saveResultToWordPress({ status: 'processing' });

    let finalResult;
    try {
      finalResult = await pollTaskUntilFinished(analyzePayload.task_id);
      if (!finalResult || finalResult.status !== 'success') {
        throw new Error(finalResult?.message || 'The re-analysis did not return a valid result.');
      }
    } catch (error) {
      // Starting the re-analysis persisted "reanalyzing"; only the successful
      // save below cleared it. A timeout, a failed job or an exhausted quota
      // therefore left the post permanently claiming a re-analysis was still
      // running — visible after a reload, with no path back.
      await clearReanalyzingStatus(fixedFile);
      throw error;
    }

    const normalizedResult = normalizeInsights(finalResult);
    await saveResultToWordPress(normalizedResult, { clearPending: true });

    currentInsights = {
      ...normalizedResult,
      fix_status: 'fixed',
      fixed_file: fixedFile,
      post_id: currentPostId,
    };

    updateInsightsButton(currentPostId, currentInsights);
    updateTableRow(currentPostId, currentInsights);
    await refreshUsageCards();
  }

  // The repaired file survives a failed re-analysis; only the transient status
  // needs putting back. setFixArtifact merges, so resending the file reference
  // leaves filename, expiry and session id untouched.
  async function clearReanalyzingStatus(fixedFile) {
    if (!fixedFile) {
      return;
    }

    currentInsights = {
      ...(currentInsights || {}),
      fix_status: 'fixed',
      fixed_file: fixedFile,
      post_id: currentPostId,
    };

    try {
      await saveResultToWordPress(null, {
        fixResult: {
          status: 'success',
          fix_status: 'fixed',
          fixed_file: fixedFile,
        },
      });
    } catch (_error) {
      // Best-effort: the in-memory state above already unblocks this tab.
    }
  }

  async function refreshCurrentPostState() {
    if (!currentPostId) {
      return;
    }

    try {
      const data = await fetchBulkStatusForPost(currentPostId);
      if (!data) {
        return;
      }

      const nextInsights = {
        ...(currentInsights || {}),
        ...normalizeInsights(data),
        post_id: currentPostId,
      };
      currentInsights = nextInsights;
      updateInsightsButton(currentPostId, nextInsights);
      updateTableRow(currentPostId, nextInsights);
      renderTab(getActiveTabName());
    } catch (_error) {
      // Best-effort refresh.
    }
  }

  async function resumePendingTask(button) {
    if (pendingResumeStarted || !button) {
      return;
    }

    const pendingTaskId = String(button.dataset.pendingTask || "").trim();
    const pendingAction = String(button.dataset.pendingAction || "").trim();
    const postId = Number(button.getAttribute("data-post-id") || 0);

    if (!pendingTaskId || !pendingAction || !postId) {
      return;
    }

    pendingResumeStarted = true;
    currentPostId = postId;

    try {
      currentInsights = normalizeInsights(JSON.parse(button.getAttribute("data-insights") || "{}"));
    } catch (_error) {
      currentInsights = {};
    }
    currentInsights.post_id = currentPostId;

    overlay.style.display = "flex";
    renderTab("overview");

    try {
      if (pendingAction === "fix") {
        setDashboardBusyState(true, "Resuming cloud analysis...");
        const fixResult = await pollTaskUntilFinished(pendingTaskId);
        if (!fixResult || fixResult.status !== "success" || !fixResult.fixed_file) {
          throw new Error(fixResult?.message || "Fix did not return a valid result.");
        }

        currentInsights = {
          ...(currentInsights || {}),
          fix_status: 'fixed',
          fixed_file: fixResult.fixed_file,
          ...(fixResult.fixed_filename ? { fixed_filename: fixResult.fixed_filename } : {}),
          ...(fixResult.download_expires_at ? { download_expires_at: fixResult.download_expires_at } : {}),
          ...(Object.prototype.hasOwnProperty.call(fixResult, 'download_available') ? { download_available: fixResult.download_available } : {}),
          post_id: currentPostId,
        };
        updateInsightsButton(currentPostId, currentInsights);
        button.dataset.pendingTask = "";
        button.dataset.pendingAction = "";

        setDashboardBusyState(true, "Fix completed. Starting automatic re-analysis...");
        await analyzeFixedAudio(fixResult.fixed_file);
      } else if (pendingAction === "analyze") {
        setDashboardBusyState(true, "Resuming cloud analysis...");
        const finalResult = await pollTaskUntilFinished(pendingTaskId);
        if (!finalResult || finalResult.status !== "success") {
          throw new Error(finalResult?.message || "Analysis did not return a valid result.");
        }

        const normalizedResult = normalizeInsights(finalResult);
        await saveResultToWordPress(normalizedResult, { clearPending: true });
        currentInsights = {
          ...normalizedResult,
          fix_status: 'fixed',
          ...(currentInsights?.fixed_file ? { fixed_file: currentInsights.fixed_file } : {}),
          ...(currentInsights?.fixed_filename ? { fixed_filename: currentInsights.fixed_filename } : {}),
          ...(currentInsights?.download_expires_at ? { download_expires_at: currentInsights.download_expires_at } : {}),
          ...(Object.prototype.hasOwnProperty.call(currentInsights || {}, 'download_available') ? { download_available: currentInsights.download_available } : {}),
          post_id: currentPostId,
        };
        updateInsightsButton(currentPostId, currentInsights);
        updateTableRow(currentPostId, currentInsights);
        await refreshUsageCards();
      }

      renderTab(getActiveTabName());
    } catch (error) {
      console.error("AudioLinter pending resume error:", error);
      if (error instanceof AudioLinterQuotaExceededError) {
        return;
      }
      const message = error instanceof Error ? error.message : "Unknown error while resuming.";
      setDashboardBusyState(false, "");
      await refreshCurrentPostState();
      const notice = ensureProcessingNotice();
      notice.innerHTML = `<span class="audiolinter-processing-text">${escapeHtml(message)}</span>`;
      notice.classList.add("is-active");
      notice.classList.add("is-error");
      return;
    }

    setDashboardBusyState(false, "");
    const notice = ensureProcessingNotice();
    notice.classList.remove("is-error");
  }

  async function handleFixRequest() {
    if (!currentInsights || !currentPostId || isDashboardProcessing) {
      return;
    }

    setDashboardBusyState(true, 'Preparing cloud audio fix...');
    updateTableRow(currentPostId, { status: 'processing' });
    currentInsights = {
      ...(currentInsights || {}),
      fix_status: 'fixing',
      post_id: currentPostId,
    };
    updateInsightsButton(currentPostId, currentInsights);

    try {
      const response = await fetch(`${restBaseUrl}audiolinter/v1/trigger-fix`, {
        method: 'POST',
        headers: {
          'X-WP-Nonce': nonce,
          'Content-Type': 'application/json',
        },
        body: JSON.stringify({ post_id: currentPostId }),
      });

      const payload = await parseJsonWithQuotaHandling(response, {
        title: 'Upgrade to unlock audio fixing',
        message: 'Your quota is exhausted. Upgrade now to continue with cloud fixing and re-analysis.',
      });
      const responseData = payload && typeof payload === 'object' && payload.data
        ? payload.data
        : payload;

      if (!response.ok || !payload.success || !responseData?.task_id) {
        throw new Error(responseData?.message || payload?.message || 'Fix job could not be started.');
      }

      const triggerButton = document.getElementById("btnTriggerFix");
      if (triggerButton) {
        triggerButton.dataset.pendingTask = responseData.task_id;
        triggerButton.dataset.pendingAction = "fix";
      }

      await notifyWordPressAboutPendingTask(responseData.task_id, 'fix', currentPostId);

      const fixResult = await pollTaskUntilFinished(responseData.task_id);
      if (!fixResult || fixResult.status !== "success" || !fixResult.fixed_file) {
        throw new Error(fixResult?.message || 'Fix did not return a valid result.');
      }

      const fixedFile = fixResult.fixed_file;
      currentInsights = {
        ...(currentInsights || {}),
        fix_status: 'fixed',
        fixed_file: fixedFile,
        ...(fixResult.fixed_filename ? { fixed_filename: fixResult.fixed_filename } : {}),
        ...(fixResult.download_expires_at ? { download_expires_at: fixResult.download_expires_at } : {}),
        ...(Object.prototype.hasOwnProperty.call(fixResult, 'download_available') ? { download_available: fixResult.download_available } : {}),
        post_id: currentPostId,
      };
      updateInsightsButton(currentPostId, currentInsights);

      setDashboardBusyState(true, 'Fix completed. Starting automatic re-analysis...');
      await analyzeFixedAudio(fixedFile);
      await refreshUsageCards();
      renderTab(getActiveTabName());
    } catch (error) {
      console.error('AudioLinter dashboard fix flow error:', error);
      if (error instanceof AudioLinterQuotaExceededError) {
        return;
      }
      const message = error instanceof Error ? error.message : 'Unknown error during audio fix.';
      setDashboardBusyState(false, '');
      await refreshCurrentPostState();
      const notice = ensureProcessingNotice();
      notice.innerHTML = `<span class="audiolinter-processing-text">${escapeHtml(message)}</span>`;
      notice.classList.add('is-active');
      notice.classList.add('is-error');
      return;
    }

    setDashboardBusyState(false, '');
    const notice = ensureProcessingNotice();
    notice.classList.remove('is-error');
  }

  function renderFixBox(tabName) {
    let fixContainer = document.getElementById('audiolinterFixContainer');
    if (!fixContainer) {
      fixContainer = document.createElement('div');
      fixContainer.id = 'audiolinterFixContainer';
      actionList.insertAdjacentElement('afterend', fixContainer);
    }

    const audioState = getAudioState(currentInsights);
    const fixState = getFixArtifactState(currentInsights);
    // The cloud fix only adjusts loudness (LUFS + True Peak), so the fix box and
    // the re-fix button track loudness compliance — not the overall status,
    // which also fails on dead air (which the fix cannot remove).
    const loudnessOk = audioState.isLoudnessCompliant;
    const deadAirRemaining = audioState.hasMetrics && audioState.deadAir > 0;
    const needsFix = !loudnessOk;
    const hasFixedFile = Boolean(fixState.fixedFile);
    const downloadUrl = hasFixedFile
      ? buildFixedAudioDownloadUrl(fixState.fixedFile)
      : '';

    let html = '';

    // Summary card: status pill + 2x2 metric chips. Mirrors the editor result
    // card so the metric language is consistent across screens. Lives in the
    // left sidebar column and is shown on every tab (not just Overview).
    if (audioState.hasMetrics) {
      const modalTargets = targetsForPost(currentPostId, audioState.targets);
      const lufsBad = !(
        audioState.lufs >= modalTargets.targetLufsMin &&
        audioState.lufs <= modalTargets.targetLufsMax
      );
      const peakBad = audioState.peak > modalTargets.targetPeakMax;
      const deadBad = audioState.deadAir > 0;
      // severity: '' (neutral) | 'warning' (amber) | 'bad' (red). Booleans
      // from the existing call sites still map true -> 'bad'.
      const insightsChip = (label, value, severity) => {
        const severityClass = severity === true ? 'bad' : (severity || '');
        return '<div class="audiolinter-insights-chip' + (severityClass ? ' is-' + severityClass : '') + '">' +
          '<span class="audiolinter-insights-chip__label">' + label + '</span>' +
          '<span class="audiolinter-insights-chip__value">' + value + '</span>' +
          '</div>';
      };
      const lraSeverity = audioState.lraTier === 'high' ? 'bad' : (audioState.lraTier === 'warning' ? 'warning' : '');
      html +=
        '<div class="audiolinter-insights-summary state-' +
        audioState.status +
        '">' +
        '<span class="audiolinter-insights-pill">' +
        escapeHtml(AudioLinterStatusPillLabel(audioState.status)) +
        '</span>' +
        '<div class="audiolinter-insights-metrics">' +
        insightsChip('LUFS', audioState.lufs.toFixed(1), lufsBad) +
        insightsChip('True Peak', audioState.peak.toFixed(1) + ' dBTP', peakBad) +
        insightsChip('Duration', formatDuration(Number(currentInsights.duration_seconds)), false) +
        insightsChip('Dead-air', String(audioState.deadAir), deadBad) +
        (audioState.hasLra
          ? insightsChip('Loudness Range', audioState.lra.toFixed(1) + ' LU', lraSeverity)
          : '') +
        '</div>' +
        (currentInsights.source_filename
          ? '<div class="audiolinter-insights-filename" title="' +
            escapeHtml(currentInsights.source_filename) +
            '"><span class="dashicons dashicons-format-audio" aria-hidden="true"></span>' +
            escapeHtml(currentInsights.source_filename) +
            '</div>'
          : '') +
        '</div>';
    }

    if (isDashboardProcessing) {
      html +=
        '<div class="audiolinter-fix-box is-processing">' +
        '<div class="audiolinter-processing-inline">' +
        '<span class="audiolinter-spinner" aria-hidden="true"></span>' +
        `<span class="audiolinter-processing-text">${escapeHtml(dashboardProcessingMessage || 'Processing audio in the cloud...')}</span>` +
        '</div>' +
        '</div>';
      fixContainer.innerHTML = html;
      return;
    }

    html += `<div class="audiolinter-fix-box ${loudnessOk ? 'is-green' : 'is-red'}">`;

    if (loudnessOk) {
      html += '<h4>✅ Loudness meets the target range</h4><p>LUFS and True Peak are within the desired podcast range.</p>';
    } else {
      html += '<h4>🔴 Audio needs correction</h4><p>Cloud repair normalizes to -16 LUFS and limits True Peak to a maximum of -1.0 dBTP.</p>';
    }

    // Dead air is a separate, content-level issue the cloud fix cannot solve —
    // surface it as an advisory so a loudness-compliant repaired file is not
    // mislabelled as still needing a loudness correction.
    if (deadAirRemaining) {
      const gapWord = audioState.deadAir === 1 ? 'gap' : 'gaps';
      html +=
        '<p class="audiolinter-fix-deadair-note">' +
        '🔇 ' + audioState.deadAir + ' dead-air ' + gapWord +
        ' detected. The cloud fix only adjusts loudness — trim silent gaps in your audio editor.' +
        '</p>';
    }

    if (hasFixedFile) {
      const availabilityText = fixState.expired
        ? 'The repaired file was automatically removed after the retention period.'
        : (fixState.expiresLabel
          ? `Available until ${fixState.expiresLabel}.`
          : 'Available for download for a limited time.');
      html +=
        '<div class="audiolinter-fix-download">' +
        `<div class="audiolinter-fix-status is-${fixState.fixStatus || 'fixed'}">` +
        (fixState.fixStatus === 'reanalyzing'
          ? 'Re-analysis is running for the repaired file.'
          : (fixState.fixStatus === 'expired'
            ? 'Repaired file expired'
            : 'Repaired file ready')) +
        '</div>' +
        `<p class="audiolinter-fix-meta">${availabilityText}</p>` +
        (fixState.downloadAvailable
          ? ('<audio controls src="' + downloadUrl + '"></audio>' +
            '<a href="' + downloadUrl + '" download class="button button-secondary">Download repaired file</a>')
          : '<button class="button button-secondary" disabled>Download no longer available</button>') +
        '</div>';
    }

    if (fixState.fixStatus === 'fixing') {
      html += '<div class="audiolinter-fix-status is-fixing">AudioLinter is currently repairing this file in the cloud.</div>';
    } else if (fixState.fixStatus === 'reanalyzing') {
      html += '<div class="audiolinter-fix-status is-reanalyzing">AudioLinter is re-analyzing the repaired file.</div>';
    } else if (needsFix && accountTier === 'free') {
      // Offering an action that is certain to fail is worse than not offering
      // it: the button used to render for everyone and only explained itself
      // after the click. Say it up front, and give the way out.
      html +=
        '<div class="audiolinter-upsell">' +
        '<span class="audiolinter-upsell__lead">' +
        '<span class="dashicons dashicons-lock" aria-hidden="true"></span>Repair is a Pro feature</span>' +
        '<p class="audiolinter-upsell__sub">Normalize loudness automatically and download the repaired file.</p>' +
        '<button type="button" class="audiolinter-action-btn audiolinter-action-btn--fix" data-audiolinter-upgrade="pro_monthly">Upgrade to Pro</button>' +
        '</div>';
    } else if (needsFix) {
      html +=
        '<div class="audiolinter-fix-actions">' +
        '<button id="btnTriggerFix" class="button button-primary">🪄 Automatically fix audio (LUFS & Peak)</button>' +
        '</div>';
    }

    html += '</div>';
    fixContainer.innerHTML = html;

    // Upgrade the player to a seekable presigned URL. The proxy src above plays
    // but can't seek (no HTTP Range); object storage presigned URLs support it.
    if (hasFixedFile && fixState.downloadAvailable) {
      const audioEl = fixContainer.querySelector('.audiolinter-fix-download audio');
      if (audioEl) {
        upgradeAudioToSeekableUrl(audioEl, fixState.fixedFile);
      }
    }

    const triggerButton = document.getElementById('btnTriggerFix');
    if (triggerButton) {
      triggerButton.addEventListener('click', handleFixRequest);
    }
  }

  // Cache presigned playback URLs per fixed file so re-renders don't refetch.
  const playbackUrlCache = {};

  async function upgradeAudioToSeekableUrl(audioEl, fixedFile) {
    try {
      let url = playbackUrlCache[fixedFile];
      if (!url) {
        const response = await fetch(
          buildRestRoute(
            restBaseUrl,
            `audiolinter/v1/download-fixed-url?file_path=${encodeURIComponent(fixedFile)}`
          ),
          { method: 'GET', headers: { 'X-WP-Nonce': nonce } }
        );
        if (!response.ok) {
          return;
        }
        const payload = await response.json();
        url = payload && payload.data ? payload.data.url : null;
        if (!url) {
          return;
        }
        playbackUrlCache[fixedFile] = url;
      }
      // Only swap before playback starts, so we never yank the source from under
      // a user who is already listening.
      if (audioEl.src !== url && audioEl.currentTime === 0 && audioEl.paused) {
        audioEl.src = url;
      }
    } catch (_error) {
      // Keep the proxy src (plays, just can't seek).
    }
  }

  function renderTab(tabName) {
    if (!currentInsights || typeof currentInsights !== 'object') {
      return;
    }

    tabButtons.forEach((btn) => {
      btn.classList.toggle('active', btn.getAttribute('data-tab') === tabName);
    });

    const infoMap = {
      overview:
        '<details class="audiolinter-info-details"><summary><span class="dashicons dashicons-welcome-learn-more"></span> Show explanation & tips</summary><div class="audiolinter-explainer-grid"><div class="audiolinter-explainer-col"><h4>Welcome to AudioLinter</h4><p>Here you can view all your audio metrics at a glance. Click the tabs above to see detailed explanations and filters for LUFS, Peak, or Dead Air.</p></div></div></details>',
      lufs:
        '<details class="audiolinter-info-details"><summary><span class="dashicons dashicons-welcome-learn-more"></span> Show explanation & tips</summary><div class="audiolinter-explainer-grid"><div class="audiolinter-explainer-col"><h4>What is LUFS?</h4><p>The perceived loudness of your audio. We analyze two types of LUFS: <strong>Integrated LUFS</strong> represents the average loudness of the entire file (target: -16 LUFS), while the chart shows <strong>Short-term LUFS</strong> measured in sliding 3-second windows to trace volume changes over time.</p></div><div class="audiolinter-explainer-col"><h4>Target values</h4><p>Target: <span class="audiolinter-badge-target">-16 LUFS</span>.<br>Green: <span class="audiolinter-badge-target">-16.5 to -15.5</span>.</p></div><div class="audiolinter-explainer-col"><h4>Solution</h4><p>Use a compressor in your editor or the cloud fix to reach the target loudness faster.</p></div></div></details>',
      peak:
        '<details class="audiolinter-info-details"><summary><span class="dashicons dashicons-welcome-learn-more"></span> Show explanation & tips</summary><div class="audiolinter-explainer-grid"><div class="audiolinter-explainer-col"><h4>What is True Peak?</h4><p>True Peak (measured in <strong>dBTP</strong>) shows the absolute loudest spike, taking inter-sample peaks into account to prevent clipping on digital-to-analog conversion. Standard sample peak meters often miss these peaks. Values above 0 dBTP cause distortion.</p></div><div class="audiolinter-explainer-col"><h4>Target values</h4><p>Target: Max. <span class="audiolinter-badge-target">-1.0 dBTP</span>.<br>Critical: Anything above that.</p></div><div class="audiolinter-explainer-col"><h4>Solution</h4><p>Use a True Peak limiter or the automatic fix in the dashboard.</p></div></div></details>',
      deadair:
        '<details class="audiolinter-info-details"><summary><span class="dashicons dashicons-welcome-learn-more"></span> Show explanation & tips</summary><div class="audiolinter-explainer-grid"><div class="audiolinter-explainer-col"><h4>What is Dead Air?</h4><p>Moments of complete silence in your audio. This can make listeners think the player has stopped.</p></div><div class="audiolinter-explainer-col"><h4>Target values</h4><p>Target: <span class="audiolinter-badge-target">No dead pauses</span>.</p></div><div class="audiolinter-explainer-col"><h4>Solution</h4><p>Cut marked pauses manually or use features like "Remove Silence" in your editor.</p></div></div></details>',
    };
    tabInfo.innerHTML = infoMap[tabName] || infoMap.overview;

    const timeline = Array.isArray(currentInsights.loudness_over_time)
      ? currentInsights.loudness_over_time
      : [];
    const deadAirDetails = Array.isArray(currentInsights.dead_air_details)
      ? currentInsights.dead_air_details
      : [];

    const lufsPoints = timeline.map((point) => ({
      x: Number(point.timestamp ?? 0),
      y: Number(point.short_term_lufs ?? point.lufs ?? -70),
    }));
    const peakPoints = timeline.map((point) => ({
      x: Number(point.timestamp ?? 0),
      y: Number(point.true_peak ?? point.peak ?? -70),
    }));

    const datasets = [];
    if (tabName === 'overview' || tabName === 'lufs' || tabName === 'deadair') {
      datasets.push({
        label: 'Short-term LUFS (3s window)',
        data: lufsPoints,
        borderColor: '#b94f22',
        backgroundColor: 'rgba(185, 79, 34, 0.15)',
        pointRadius: 2,
        tension: 0.25,
        fill: false,
        hidden: chartVisibility.lufs === false,
      });
    }
    if (tabName === 'overview' || tabName === 'peak') {
      datasets.push({
        label: 'True Peak (dBTP)',
        data: peakPoints,
        borderColor: '#ba1a1a',
        backgroundColor: 'rgba(186, 26, 26, 0.15)',
        pointRadius: 2,
        tension: 0.25,
        fill: false,
        hidden: chartVisibility.peak === false,
      });
    }

    const annotations = {};
    const audioTargets = targetsForPost(
      currentPostId,
      AudioLinterEvaluateAnalysisMetrics(currentInsights || {}).targets
    );
    if (tabName === 'overview' || tabName === 'lufs') {
      annotations.baselineLufs = {
        id: 'baselineLufs',
        type: 'line',
        yMin: audioTargets.targetLufs,
        yMax: audioTargets.targetLufs,
        borderColor: '#1f8f4d',
        borderWidth: 2,
        borderDash: [6, 4],
        display: chartVisibility.lufs,
      };
    }
    if (tabName === 'overview' || tabName === 'peak') {
      annotations.baselinePeak = {
        id: 'baselinePeak',
        type: 'line',
        yMin: audioTargets.targetPeakMax,
        yMax: audioTargets.targetPeakMax,
        borderColor: '#d63636',
        borderWidth: 2,
        borderDash: [6, 4],
        display: chartVisibility.peak,
      };
    }
    if (tabName === 'overview' || tabName === 'deadair') {
      Object.assign(annotations, deadAirAnnotations(deadAirDetails));
      Object.keys(annotations).forEach((key) => {
        if (key.startsWith('deadair_')) {
          annotations[key].display = chartVisibility.deadair;
        }
      });
    }

    if (lufsChartInstance) {
      lufsChartInstance.destroy();
    }

    const ctx = chartCanvas.getContext('2d');
    if (!ctx) {
      return;
    }

    lufsChartInstance = new Chart(ctx, {
      type: 'line',
      data: {
        datasets,
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        plugins: {
          legend: {
            display: true,
            onClick: function (_e, legendItem, legend) {
              const chart = legend.chart;
              const label = legendItem.text.toLowerCase();

              if (label.includes('lufs')) {
                chartVisibility.lufs = !chartVisibility.lufs;
                chart.data.datasets.forEach((ds, i) => {
                  if (ds.label.toLowerCase().includes('lufs')) {
                    chart.setDatasetVisibility(i, chartVisibility.lufs);
                  }
                });
                if (chart.options.plugins.annotation.annotations.baselineLufs) {
                  chart.options.plugins.annotation.annotations.baselineLufs.display = chartVisibility.lufs;
                }
              } else if (label.includes('peak') || label.includes('peak level')) {
                chartVisibility.peak = !chartVisibility.peak;
                chart.data.datasets.forEach((ds, i) => {
                  if (ds.label.toLowerCase().includes('peak') || ds.label.toLowerCase().includes('spitzenpegel')) {
                    chart.setDatasetVisibility(i, chartVisibility.peak);
                  }
                });
                if (chart.options.plugins.annotation.annotations.baselinePeak) {
                  chart.options.plugins.annotation.annotations.baselinePeak.display = chartVisibility.peak;
                }
              } else if (label.includes('dead air')) {
                chartVisibility.deadair = !chartVisibility.deadair;
                Object.keys(chart.options.plugins.annotation.annotations).forEach((key) => {
                  if (key.startsWith('deadair_')) {
                    chart.options.plugins.annotation.annotations[key].display = chartVisibility.deadair;
                  }
                });
              }

              chart.update();
              renderActionItems(getActiveTabName());
            },
          },
          zoom: {
            zoom: {
              wheel: { enabled: true },
              pinch: { enabled: true },
              mode: 'x',
            },
            pan: {
              enabled: true,
              mode: 'x',
            },
          },
          annotation: {
            annotations,
          },
        },
        scales: {
          x: {
            type: 'linear',
            title: {
              display: true,
              text: 'Time (seconds)',
            },
          },
          y: {
            title: {
              display: true,
              text: 'Level (dB)',
            },
          },
        },
      },
    });

    renderActionItems(tabName);
    renderFixBox(tabName);
    setDashboardBusyState(isDashboardProcessing, dashboardProcessingMessage);
    lastModalRenderSig = buildModalRenderSignature(currentInsights, tabName);
  }

  function bindInsightsButtons() {
    getInsightsButtons().forEach((button) => {
      if (button.dataset.boundClick === '1') {
        return;
      }

      button.dataset.boundClick = '1';
      button.addEventListener('click', (event) => {
        event.preventDefault();

        currentPostId = Number(button.getAttribute('data-post-id') || 0);
        const raw = button.getAttribute('data-insights') || '{}';
        try {
          currentInsights = normalizeInsights(JSON.parse(raw));
        } catch (_err) {
          currentInsights = {};
        }
        currentInsights.post_id = currentPostId;

        overlay.style.display = 'flex';
        renderTab('overview');
      });
    });
  }

  async function pollDashboardStatus() {
    if (isDashboardProcessing || dashboardPollInFlight) {
      return;
    }

    const trackedCells = document.querySelectorAll('.audiolinter-table-cell[data-post-id]');
    if (trackedCells.length === 0) {
      return;
    }

    const ids = Array.from(
      new Set(
        Array.from(trackedCells)
          .map((cell) => cell.getAttribute('data-post-id'))
          .filter(Boolean)
      )
    ).join(',');

    if (!ids) {
      return;
    }

    dashboardPollInFlight = true;
    try {
      const response = await fetch(buildRestRoute(restBaseUrl, `audiolinter/v1/bulk-status?ids=${encodeURIComponent(ids)}`), {
        method: 'GET',
        headers: {
          'X-WP-Nonce': nonce,
        },
      });

      if (!response.ok) {
        return;
      }

      const payload = await response.json();
      if (!payload || typeof payload !== 'object') {
        return;
      }

      Object.keys(payload).forEach((id) => {
        const data = payload[id];
        if (!data || typeof data !== 'object') {
          return;
        }

        if (data.status === 'processing') {
          updateTableRow(id, data);
          updateInsightsButton(id, data);
          return;
        }

        if (data.status === 'error') {
          updateTableRow(id, data);
          return;
        }

        if (!Object.prototype.hasOwnProperty.call(data, 'lufs')) {
          return;
        }

        const normalizedData = {
          ...normalizeInsights(data),
          post_id: Number(id),
        };

        updateTableRow(id, normalizedData);
        updateInsightsButton(id, normalizedData);

        const modal = document.getElementById('audiolinterModal');
        if (modal && modal.style.display === 'flex' && currentInsights && Number(id) === Number(currentInsights.post_id)) {
          currentInsights = {
            ...currentInsights,
            ...normalizedData,
          };
          // Only re-render when the visible content actually changed — avoids
          // rebuilding the chart/fix box/<audio> (and resetting playback) every
          // 5s while a finished result is open.
          const nextSig = buildModalRenderSignature(currentInsights, getActiveTabName());
          if (nextSig !== lastModalRenderSig) {
            renderTab(getActiveTabName());
          }
        }
      });
    } catch (_error) {
      // Best-effort refresh; ignore transient polling errors.
    } finally {
      dashboardPollInFlight = false;
    }
  }

  tabButtons.forEach((btn) => {
    btn.addEventListener('click', () => {
      if (isDashboardProcessing) {
        return;
      }
      const tabName = btn.getAttribute('data-tab') || 'overview';
      renderTab(tabName);
    });
  });

  bindInsightsButtons();

  const pendingButton = document.querySelector('.audiolinter-insights-btn[data-pending-task]:not([data-pending-task=""])');
  if (pendingButton) {
    resumePendingTask(pendingButton).catch(() => {});
  }

  window.setInterval(() => {
    pollDashboardStatus();
  }, 5000);

  const insightsAside = document.querySelector('.audiolinter-insights-aside');
  const insightsToggle = document.querySelector('[data-audiolinter-insights-toggle]');
  if (insightsAside && insightsToggle) {
    insightsToggle.addEventListener('click', () => {
      const collapsed = insightsAside.classList.toggle('is-collapsed');
      insightsToggle.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
    });
  }

  closeBtn.addEventListener('click', closeModal);

  overlay.addEventListener('click', (event) => {
    if (event.target === overlay) {
      closeModal();
    }
  });

  // Draw every channel strip's screen from the row's stored insights.
  getInsightsButtons().forEach((button) => {
    let insights = null;
    try {
      insights = JSON.parse(button.getAttribute('data-insights') || 'null');
    } catch (error) {
      insights = null;
    }
    renderMiniScreen(button.closest('tr'), insights);
  });

  const urlParams = new URLSearchParams(window.location.search);
  const openInsightsId = urlParams.get('open_insights');
  if (openInsightsId) {
    const targetBtn = document.querySelector(`.audiolinter-insights-btn[data-post-id="${openInsightsId}"]`);
    if (targetBtn) {
      targetBtn.click();
      const cleanUrl = window.location.href.split('&open_insights=')[0];
      window.history.replaceState(null, '', cleanUrl);
    }
  }
})();
