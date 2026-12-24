(function (window) {
  const coreConfig = window.AudioLinterCoreData || {};
  // Thresholds follow the target this screen is judging against: the site
  // default, unless the file carries its own override. The server renders the
  // first result card and this file renders every one after it, so both have
  // to resolve the same numbers — hence the per-screen lookup rather than a
  // single hardcoded set.
  const targetTable = coreConfig.targets || {};
  const screenTarget = document.querySelector('[data-audiolinter-target]');
  const screenTargetName = screenTarget
    ? screenTarget.getAttribute('data-audiolinter-target')
    : '';
  const analysisTargets = (screenTargetName && targetTable[screenTargetName])
    || coreConfig.analysisTargets
    || {};
  const TARGET_LUFS = Number(analysisTargets.target_lufs ?? -16);
  const TARGET_LUFS_MIN = Number(analysisTargets.target_lufs_min ?? -16.5);
  const TARGET_LUFS_MAX = Number(analysisTargets.target_lufs_max ?? -15.5);
  const TARGET_PEAK_MAX = Number(analysisTargets.target_peak_max ?? -1.0);
  // LRA (Loudness Range) is informational only — see class-audiolinter-data-manager.php
  // for the rationale behind these thresholds.
  const TARGET_LRA_GOOD_MAX = Number(analysisTargets.target_lra_good_max ?? 7.5);
  const TARGET_LRA_HIGH_MIN = Number(analysisTargets.target_lra_high_min ?? 12.0);

  // With plain permalinks rest_url() is "/?rest_route=/", so a route that
  // carries its own query string ("task-status?task_id=x") must join with
  // "&" — a second "?" makes WordPress read the whole tail as the route name
  // and answer rest_no_route.
  /**
   * Escapes a value for safe interpolation into innerHTML.
   *
   * Backend `message`/`detail` strings reach innerHTML in the error, status and
   * upsell paths. Nothing our own backend puts there is attacker-controlled
   * today, but client code must not depend on that staying true — a future
   * error message that quotes a filename, or a compromised backend, would turn
   * these into live HTML in a privileged wp-admin context (AUD-C-002).
   */
  const KNOWN_TASK_STATES = new Set([
    'PENDING',
    'STARTED',
    'PROCESSING',
    'SUCCESS',
    'FAILURE',
  ]);

  function escapeHtml(value) {
    return String(value === null || value === undefined ? '' : value).replace(
      /[&<>"']/g,
      (char) =>
        ({
          '&': '&amp;',
          '<': '&lt;',
          '>': '&gt;',
          '"': '&quot;',
          "'": '&#39;',
        })[char]
    );
  }

  function buildRestRoute(restBaseUrl, routeWithQuery) {
    const base = String(restBaseUrl || '/wp-json/').replace(/\/?$/, '/');
    if (!base.includes('?')) {
      return base + routeWithQuery;
    }
    return base + routeWithQuery.replace('?', '&');
  }

  async function parseJsonSafely(response) {
    if (!response || typeof response.text !== 'function') {
      return {};
    }

    const text = await response.text();
    if (!text || !text.trim()) {
      return {};
    }

    try {
      return JSON.parse(text);
    } catch (_error) {
      return {};
    }
  }

  function formatBytes(bytes) {
    const numericBytes = Number(bytes);
    if (!Number.isFinite(numericBytes) || numericBytes <= 0) {
      return '0 B';
    }

    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    const exponent = Math.min(
      Math.floor(Math.log(numericBytes) / Math.log(1024)),
      units.length - 1
    );
    const value = numericBytes / (1024 ** exponent);
    return `${value.toFixed(exponent === 0 ? 0 : 1)} ${units[exponent]}`;
  }

  const MAX_PEAK_DIGITS = 3;

  /**
   * A true peak as text next to its ceiling. The verdict compares the
   * unrounded peak, so -0.998 dBTP fails a -1 ceiling, but toFixed(1) prints
   * "-1.0" and it reads as a pass. A peak over the ceiling gets as many
   * decimals as it takes to print above it, at most three; past that it is
   * rounded up to the next thousandth. Mirrors peakDisplay() in the website's
   * lib/audio/labels.ts and DataManager::formatPeak().
   */
  function formatPeakDbtp(value, ceiling = TARGET_PEAK_MAX) {
    if (!(value > ceiling)) {
      return value.toFixed(1);
    }
    for (let digits = 1; digits <= MAX_PEAK_DIGITS; digits += 1) {
      const text = value.toFixed(digits);
      if (Number(text) > ceiling) {
        return text;
      }
    }
    const scale = 10 ** MAX_PEAK_DIGITS;
    return (Math.ceil(value * scale) / scale).toFixed(MAX_PEAK_DIGITS);
  }

  function resolveApiError(payload, fallbackMessage = 'The request could not be completed.') {
    const code =
      payload?.code ||
      payload?.detail?.error_code ||
      payload?.data?.code ||
      '';
    const message =
      payload?.message ||
      payload?.detail?.message ||
      payload?.detail ||
      fallbackMessage;

    return {
      code: typeof code === 'string' ? code.trim() : '',
      message: typeof message === 'string' && message.trim() !== ''
        ? message.trim()
        : fallbackMessage,
    };
  }

  function resolvePeakDbfs(metrics) {
    const truePeak = Number(metrics?.true_peak);
    if (Number.isFinite(truePeak)) {
      return truePeak;
    }

    const explicitPeakDbfs = Number(metrics?.peak_dbfs);
    if (Number.isFinite(explicitPeakDbfs)) {
      return explicitPeakDbfs;
    }

    const rawPeak = Number(metrics?.peak);
    if (Number.isFinite(rawPeak)) {
      return rawPeak;
    }

    return Number.NEGATIVE_INFINITY;
  }

  // Tri-state, informational-only classification (does not affect `status`).
  function classifyLra(lra) {
    if (!Number.isFinite(lra)) {
      return '';
    }
    if (lra > TARGET_LRA_HIGH_MIN) {
      return 'high';
    }
    if (lra > TARGET_LRA_GOOD_MAX) {
      return 'warning';
    }
    return 'good';
  }

  function evaluateAnalysisMetrics(metrics = {}) {
    const lufs = Number(metrics?.lufs);
    const peakDbfs = resolvePeakDbfs(metrics);
    const deadAir = Number(metrics?.dead_air_incidents ?? 0);
    const durationSeconds = Number(metrics?.duration_seconds ?? 0);
    const lra = Number(metrics?.lra);
    const hasLra = Number.isFinite(lra);
    const lraTier = classifyLra(lra);
    const hasMetrics = Number.isFinite(lufs) && Number.isFinite(peakDbfs);
    const isWithinTargetRange = hasMetrics
      && lufs >= TARGET_LUFS_MIN
      && lufs <= TARGET_LUFS_MAX;

    let recommendation = 'Analysis metrics are unavailable.';
    if (hasMetrics) {
      const adjustment = TARGET_LUFS - lufs;
      const adjustmentAbs = Math.abs(adjustment).toFixed(1);

      if (isWithinTargetRange) {
        recommendation = 'Your post is within the target range.';
      } else if (adjustment > 0.1) {
        recommendation =
          `Your post is too quiet (${lufs.toFixed(1)} LUFS). `
          + `Please raise the track by ${adjustmentAbs} dB.`;
      } else if (adjustment < -0.1) {
        recommendation =
          `Your post is too loud (${lufs.toFixed(1)} LUFS). `
          + `Please lower the track by ${adjustmentAbs} dB.`;
      } else {
        recommendation = 'Your post is within the target range.';
      }
    }

    // Loudness compliance = exactly what the cloud fix controls (LUFS + True
    // Peak). Kept separate from the overall `status`, which also requires no
    // dead air. The cloud fix does not touch content, so a repaired file can be
    // loudness-compliant while still having dead air.
    const isLoudnessCompliant = hasMetrics
      && isWithinTargetRange
      && peakDbfs <= TARGET_PEAK_MAX;

    // Three states, because two could not describe a repaired file honestly.
    // A successful fix leaves loudness on target but never touches silence, so
    // a binary green/red painted that result red and captioned it "Needs
    // attention" — directly above a sentence saying the post was within range
    // and a note explaining that the fix deliberately leaves silence alone.
    // `warning` is that outcome: nothing left for AudioLinter to do, one thing
    // left for the author to do.
    let status = 'red';
    if (isLoudnessCompliant) {
      status = deadAir === 0 ? 'green' : 'warning';
    }

    // Loudness on target but peaks over the ceiling is red, and the loudness
    // sentence alone would read as an all-clear next to "Needs attention".
    if (status === 'red' && isWithinTargetRange && peakDbfs > TARGET_PEAK_MAX) {
      recommendation =
        `Loudness is on target, but peaks reach ${formatPeakDbtp(peakDbfs)} dBTP, `
        + `above the ${TARGET_PEAK_MAX.toFixed(1)} dBTP ceiling. A limiter or Fix loudness brings them down.`;
    }

    if (status === 'warning') {
      recommendation = deadAir === 1
        ? 'Loudness is on target. One silent section remains — trim it in your editor.'
        : `Loudness is on target. ${deadAir} silent sections remain — trim them in your editor.`;
    }

    return {
      status,
      hasMetrics,
      lufs,
      peakDbfs,
      deadAir,
      durationSeconds,
      lra,
      hasLra,
      lraTier,
      isWithinTargetRange,
      isLoudnessCompliant,
      recommendation,
      targets: {
        targetLufs: TARGET_LUFS,
        targetLufsMin: TARGET_LUFS_MIN,
        targetLufsMax: TARGET_LUFS_MAX,
        targetPeakMax: TARGET_PEAK_MAX,
        targetLraGoodMax: TARGET_LRA_GOOD_MAX,
        targetLraHighMin: TARGET_LRA_HIGH_MIN,
      },
    };
  }

  function describeAnalysisIssues(metrics = {}) {
    const evaluation = evaluateAnalysisMetrics(metrics);
    const issues = [];

    if (!evaluation.hasMetrics) {
      issues.push('The analysis result is incomplete.');
      return issues;
    }

    if (evaluation.lufs < evaluation.targets.targetLufsMin) {
      issues.push('Average loudness is below the recommended podcast range.');
    } else if (evaluation.lufs > evaluation.targets.targetLufsMax) {
      issues.push('Average loudness is above the recommended podcast range.');
    }

    if (evaluation.peakDbfs > evaluation.targets.targetPeakMax) {
      issues.push('Peak level is above the safe ceiling and may clip on some players.');
    }

    if (evaluation.deadAir > 0) {
      issues.push('Silent sections were detected and may sound like playback interruptions.');
    }

    if (evaluation.lraTier === 'high') {
      issues.push('Loudness range is wide — some parts may sound much louder than others.');
    }

    return issues;
  }

  // One vocabulary for the three states, shared by the editor card, the
  // dashboard row and the insights summary. Defined once so the surfaces
  // cannot drift apart the way the pill and the recommendation sentence did.
  function statusPillLabel(status) {
    if (status === 'green') {
      return 'Within range';
    }
    if (status === 'warning') {
      return 'Loudness fixed';
    }
    return 'Needs attention';
  }

  function buildAnalysisFeedback(metrics = {}, options = {}) {
    const evaluation = evaluateAnalysisMetrics(metrics);
    const heading = options.heading || 'Analysis completed';
    const deadAirText = evaluation.deadAir > 0
      ? `${evaluation.deadAir} Dead Air segments were detected.`
      : 'No Dead Air segments detected.';
    const issues = describeAnalysisIssues(metrics);
    // statusSummary only consumes issues[0] when status is red (it substitutes
    // a fixed sentence for the other two) — remainingIssues must reflect that,
    // or an issue that doesn't affect status (e.g. a high LRA on an otherwise
    // green file) would be silently dropped instead of listed.
    const isRed = evaluation.status === 'red';
    let statusSummary = 'This file is within the recommended loudness and peak range.';
    if (isRed) {
      statusSummary = issues[0] || 'This file still needs attention before publication.';
    } else if (evaluation.status === 'warning') {
      statusSummary = 'Loudness and peak are on target; only silent sections remain.';
    }
    const remainingIssues = isRed ? issues.slice(1) : issues;

    return {
      state: evaluation.status,
      recommendation: evaluation.recommendation,
      issues,
      metrics: {
        lufs: evaluation.lufs,
        peak: evaluation.peakDbfs,
        peak_dbfs: evaluation.peakDbfs,
        duration_seconds: evaluation.durationSeconds,
        dead_air_incidents: evaluation.deadAir,
        lra: evaluation.lra,
      },
      message: [
        `<strong>${heading} (${evaluation.status.toUpperCase()})</strong>`,
        statusSummary,
        `LUFS: ${evaluation.lufs.toFixed(2)}`,
        `Peak: ${evaluation.peakDbfs.toFixed(2)} dBFS`,
        `Duration: ${evaluation.durationSeconds.toFixed(2)} seconds`,
        deadAirText,
        evaluation.hasLra ? `Loudness Range: ${evaluation.lra.toFixed(1)} LU` : null,
        ...remainingIssues,
        evaluation.recommendation,
      ].filter(Boolean).join('<br>'),
    };
  }

  class AudioLinterQuotaExceededError extends Error {
    constructor(message = 'Your AudioLinter quota has been reached.') {
      super(message);
      this.name = 'AudioLinterQuotaExceededError';
    }
  }

  // Distinguishes "the user stopped this" from a real failure, so the UI can
  // report it calmly instead of as an error the user needs to act on.
  class AudioLinterTaskCancelledError extends Error {
    constructor(message = 'The job was cancelled.') {
      super(message);
      this.name = 'AudioLinterTaskCancelledError';
    }
  }

  class AudioLinterUpsellManager {
    constructor({
      checkoutUrl = '',
      upgradeOptions = {},
      restBaseUrl = '',
      nonce = '',
      canUpgrade = false,
    } = {}) {
      this.checkoutUrl = String(checkoutUrl || '').trim();
      this.upgradeOptions = {
        monthlyUrl: String(upgradeOptions.monthlyUrl || this.checkoutUrl || '').trim(),
        yearlyUrl: String(upgradeOptions.yearlyUrl || '').trim(),
        enterpriseUrl: String(upgradeOptions.enterpriseUrl || '').trim(),
      };
      // The backend mints the checkout URL on demand, so a working upgrade no
      // longer depends on a static URL having been pasted into the settings
      // (AUD-E-002). The stored URLs stay as an emergency fallback only.
      this.restBaseUrl = String(restBaseUrl || '').trim();
      this.nonce = String(nonce || '').trim();
      this.canUpgrade = canUpgrade === true;
    }

    hasCheckoutUrl() {
      return (
        this.canBuildCheckout() ||
        this.upgradeOptions.monthlyUrl !== '' ||
        this.checkoutUrl !== ''
      );
    }

    canBuildCheckout() {
      return this.canUpgrade && this.restBaseUrl !== '' && this.nonce !== '';
    }

    /**
     * Asks the backend for a checkout URL bound to this site's account.
     *
     * Returns '' on any failure so callers can fall back to a stored URL rather
     * than dead-ending the user.
     */
    async requestCheckoutUrl(plan) {
      if (!this.canBuildCheckout()) {
        return '';
      }

      try {
        const response = await window.fetch(
          buildRestRoute(this.restBaseUrl, 'audiolinter/v1/billing/checkout'),
          {
            method: 'POST',
            headers: {
              'Content-Type': 'application/json',
              'X-WP-Nonce': this.nonce,
            },
            credentials: 'same-origin',
            body: JSON.stringify({ plan: plan || 'pro_monthly' }),
          }
        );

        const payload = await parseJsonSafely(response);
        if (!response.ok || !payload || payload.success !== true) {
          return '';
        }

        return String(payload.checkout_url || '').trim();
      } catch (error) {
        return '';
      }
    }

    getPrimaryCheckoutUrl() {
      return this.upgradeOptions.monthlyUrl || this.checkoutUrl;
    }

    /** Backend-minted URL first, stored URL only as a fallback. */
    async resolveCheckoutUrl(plan) {
      const mintedUrl = await this.requestCheckoutUrl(plan);
      if (mintedUrl !== '') {
        return mintedUrl;
      }

      return plan === 'pro_yearly'
        ? this.upgradeOptions.yearlyUrl
        : this.getPrimaryCheckoutUrl();
    }

    isQuotaExceeded(response, payload) {
      const payloadCode = payload?.code || payload?.data?.code;
      return response?.status === 402 || payloadCode === 'audiolinter_quota_exceeded';
    }

    getQuotaMessage(payload, fallbackMessage = 'Your AudioLinter quota has been reached.') {
      const candidateMessage =
        payload?.message ||
        payload?.data?.message ||
        payload?.detail?.message ||
        payload?.detail;

      return typeof candidateMessage === 'string' && candidateMessage.trim() !== ''
        ? candidateMessage.trim()
        : fallbackMessage;
    }

    async openCheckout() {
      return this.openUrl(await this.resolveCheckoutUrl('pro_monthly'));
    }

    openUrl(url) {
      const normalizedUrl = String(url || '').trim();
      if (!normalizedUrl) {
        return false;
      }

      // Open the Lemon Squeezy hosted checkout in a new tab. The lemon.js
      // overlay was removed for wp.org compliance (no external scripts), so we
      // navigate to the hosted checkout URL directly.
      window.open(normalizedUrl, '_blank', 'noopener,noreferrer');
      return true;
    }

    createUpsellMarkup({ title, message, buttonLabel }) {
      const monthlyHref = this.upgradeOptions.monthlyUrl || '#';
      const yearlyHref = this.upgradeOptions.yearlyUrl || '#';
      const enterpriseHref = this.upgradeOptions.enterpriseUrl || '#';
      const monthlyTargetAttrs = this.upgradeOptions.monthlyUrl
        ? 'target="_blank" rel="noopener noreferrer"'
        : '';
      const yearlyTargetAttrs = this.upgradeOptions.yearlyUrl
        ? 'target="_blank" rel="noopener noreferrer"'
        : '';
      const enterpriseTargetAttrs = this.upgradeOptions.enterpriseUrl
        ? 'target="_blank" rel="noopener noreferrer"'
        : '';

      return `
        <div class="audiolinter-quota-upsell">
          <div class="audiolinter-upsell-body">
            <div aria-hidden="true" class="audiolinter-upsell-icon">&#9889;</div>
            <div class="audiolinter-upsell-content">
              <div class="audiolinter-upsell-title">${escapeHtml(title)}</div>
              <p class="audiolinter-upsell-message">${escapeHtml(message)}</p>
              <div class="audiolinter-upsell-actions-container">
                <div class="audiolinter-upsell-buttons">
                  <button type="button" class="button button-primary audiolinter-upsell-trigger-monthly">${escapeHtml(buttonLabel)}</button>
                  ${this.upgradeOptions.yearlyUrl ? '<button type="button" class="button button-secondary audiolinter-upsell-trigger-yearly">Save with yearly</button>' : ''}
                  ${this.upgradeOptions.enterpriseUrl ? '<button type="button" class="button audiolinter-upsell-trigger-enterprise">Enterprise</button>' : ''}
                </div>
                <div class="audiolinter-upsell-links">
                  <a class="audiolinter-upsell-fallback-link-monthly" href="${escapeHtml(monthlyHref)}" ${monthlyTargetAttrs}>Open monthly checkout</a>
                  ${this.upgradeOptions.yearlyUrl ? `<a class="audiolinter-upsell-fallback-link-yearly" href="${escapeHtml(yearlyHref)}" ${yearlyTargetAttrs}>Open yearly checkout</a>` : ''}
                  ${this.upgradeOptions.enterpriseUrl ? `<a class="audiolinter-upsell-fallback-link-enterprise" href="${escapeHtml(enterpriseHref)}" ${enterpriseTargetAttrs}>Contact enterprise sales</a>` : ''}
                </div>
              </div>
            </div>
          </div>
        </div>
      `;
    }

    renderFallback({
      mountNode,
      title = 'Upgrade to continue',
      message = 'Your current plan has reached its quota.',
      buttonLabel = 'Upgrade now',
    } = {}) {
      if (!(mountNode instanceof window.HTMLElement)) {
        return;
      }

      mountNode.innerHTML = this.createUpsellMarkup({ title, message, buttonLabel });
      mountNode.classList.add('is-active');
      mountNode.classList.remove('is-error');

      const monthlyButton = mountNode.querySelector('.audiolinter-upsell-trigger-monthly');
      const yearlyButton = mountNode.querySelector('.audiolinter-upsell-trigger-yearly');
      const enterpriseButton = mountNode.querySelector('.audiolinter-upsell-trigger-enterprise');
      const monthlyLink = mountNode.querySelector('.audiolinter-upsell-fallback-link-monthly');
      const yearlyLink = mountNode.querySelector('.audiolinter-upsell-fallback-link-yearly');
      const enterpriseLink = mountNode.querySelector('.audiolinter-upsell-fallback-link-enterprise');

      if (monthlyButton) {
        monthlyButton.addEventListener('click', async () => {
          const url = await this.resolveCheckoutUrl('pro_monthly');
          const didOpenOverlay = this.openUrl(url);
          if (!didOpenOverlay && monthlyLink instanceof window.HTMLAnchorElement) {
            monthlyLink.focus();
            monthlyLink.click();
          }
        });
      }

      if (yearlyButton) {
        yearlyButton.addEventListener('click', async () => {
          const url = await this.resolveCheckoutUrl('pro_yearly');
          const didOpenOverlay = this.openUrl(url);
          if (!didOpenOverlay && yearlyLink instanceof window.HTMLAnchorElement) {
            yearlyLink.focus();
            yearlyLink.click();
          }
        });
      }

      if (enterpriseButton) {
        enterpriseButton.addEventListener('click', () => {
          const didOpenOverlay = this.openUrl(this.upgradeOptions.enterpriseUrl);
          if (!didOpenOverlay && enterpriseLink instanceof window.HTMLAnchorElement) {
            enterpriseLink.focus();
            enterpriseLink.click();
          }
        });
      }

      if (!this.getPrimaryCheckoutUrl() && monthlyLink instanceof window.HTMLAnchorElement) {
        monthlyLink.setAttribute('aria-disabled', 'true');
        monthlyLink.classList.add('is-disabled');
      }
    }

    handleQuotaExceeded({
      response,
      payload,
      mountNode = null,
      title = 'Upgrade to keep going',
      message = '',
      buttonLabel = 'Upgrade now',
      autoOpen = true,
    } = {}) {
      if (!this.isQuotaExceeded(response, payload)) {
        return false;
      }

      const resolvedMessage = this.getQuotaMessage(
        payload,
        message || 'Your AudioLinter quota has been reached.'
      );

      if (mountNode) {
        this.renderFallback({
          mountNode,
          title,
          message: resolvedMessage,
          buttonLabel,
        });
      }

      if (autoOpen) {
        this.openCheckout();
      }

      window.dispatchEvent(
        new window.CustomEvent('audiolinter:quota-exceeded', {
          detail: {
            message: resolvedMessage,
            checkoutUrl: this.getPrimaryCheckoutUrl(),
            upgradeOptions: this.upgradeOptions,
          },
        })
      );

      return true;
    }
  }

  class AudioLinterTaskMonitorApi {
    constructor({ restBaseUrl, nonce, parseJson = parseJsonSafely }) {
      this.restBaseUrl = restBaseUrl;
      this.nonce = nonce;
      this.parseJson = parseJson;
    }

    async fetchTaskStatus(taskId) {
      const response = await fetch(
        buildRestRoute(this.restBaseUrl, `audiolinter/v1/task-status?task_id=${encodeURIComponent(taskId)}`),
        {
          method: 'GET',
          headers: {
            'X-WP-Nonce': this.nonce,
          },
        }
      );

      const payload = await this.parseJson(response);
      return { response, payload };
    }
  }

  class AudioLinterTaskMonitorUI {
    constructor({ getCurrentPostId, updateTableRow, ensureProcessingNotice }) {
      this.getCurrentPostId = getCurrentPostId;
      this.updateTableRow = updateTableRow;
      this.ensureProcessingNotice = ensureProcessingNotice;
    }

    getProgressValue(taskState) {
      switch (taskState) {
        case 'PENDING':
          return 15;
        case 'STARTED':
          return 60;
        case 'PROCESSING':
          return 85;
        case 'SUCCESS':
          return 100;
        case 'FAILURE':
          return 100;
        default:
          return 10;
      }
    }

    getStatusLabel(taskState) {
      switch (taskState) {
        case 'PENDING':
          return 'Queued';
        case 'STARTED':
          return 'Analyzing';
        case 'PROCESSING':
          return 'Processing';
        case 'SUCCESS':
          return 'Completed';
        case 'FAILURE':
          return 'Failed';
        default:
          return 'Working';
      }
    }

    getDefaultTaskMessage(taskState) {
      switch (taskState) {
        case 'PENDING':
          return 'Upload complete. Analysis queued in the cloud...';
        case 'STARTED':
          return 'Analyzing audio in the cloud...';
        case 'PROCESSING':
          return 'Processing audio results in the cloud...';
        case 'SUCCESS':
          return 'Task completed. Refreshing audio insights...';
        case 'FAILURE':
          return 'The background task failed. Please retry the operation.';
        default:
          return 'Processing audio in the cloud...';
      }
    }

    renderTaskState({ taskState, message, retryAttempt = 0, retryDelayMs = 0 }) {
      const notice = this.ensureProcessingNotice();
      const progressValue = this.getProgressValue(taskState);
      const normalizedTaskState = String(taskState || 'PROCESSING').toUpperCase();
      // The state is interpolated into a class attribute below, so it is
      // restricted to known values rather than escaped: an unexpected string
      // from the backend can then never break out of the attribute.
      const taskStateModifier = KNOWN_TASK_STATES.has(normalizedTaskState)
        ? normalizedTaskState.toLowerCase()
        : 'processing';
      const statusLabel = this.getStatusLabel(normalizedTaskState);
      const resolvedMessage = message || this.getDefaultTaskMessage(normalizedTaskState);
      const retryHtml =
        retryAttempt > 0
          ? `<div class="audiolinter-processing-meta">Retry ${retryAttempt}/5 in ${Math.ceil(retryDelayMs / 1000)}s</div>`
          : '';

      notice.innerHTML = `
        <div class="audiolinter-task-monitor">
          <div class="audiolinter-task-monitor__header">
            <span class="audiolinter-spinner" aria-hidden="true"></span>
            <span class="audiolinter-processing-text">${escapeHtml(resolvedMessage)}</span>
            <span class="audiolinter-task-badge audiolinter-task-badge--${taskStateModifier}">${escapeHtml(statusLabel)}</span>
          </div>
          <div class="audiolinter-task-progress" aria-hidden="true" style="margin-top:8px; height:8px; border-radius:999px; background:rgba(185,79,34,0.15); overflow:hidden;">
            <div class="audiolinter-task-progress__bar" style="width:${progressValue}%; height:100%; background:linear-gradient(90deg, #853313 0%, #b94f22 100%); transition:width 240ms ease;"></div>
          </div>
          ${retryHtml}
        </div>
      `;
      notice.classList.add('is-active');
      notice.classList.remove('is-error');

      const postId = Number(this.getCurrentPostId() || 0);
      if (postId > 0 && normalizedTaskState !== 'SUCCESS') {
        this.updateTableRow(postId, { status: 'processing' });
      }
    }

    renderTaskFailure(message) {
      const notice = this.ensureProcessingNotice();
      notice.innerHTML = `<span class="audiolinter-processing-text">${escapeHtml(message)}</span>`;
      notice.classList.add('is-active');
      notice.classList.add('is-error');

      const postId = Number(this.getCurrentPostId() || 0);
      if (postId > 0) {
        this.updateTableRow(postId, { status: 'error' });
      }
    }
  }

  class AudioLinterTaskMonitor {
    constructor({ api, ui, sleep, onQuotaExceeded = null }) {
      this.api = api;
      this.ui = ui;
      this.sleep = sleep;
      this.onQuotaExceeded = onQuotaExceeded;
      this.maxRetryAttempts = 5;
      this.timeoutMs = 180000;
      this.pollIntervalMs = 2500;
      this.backoffScheduleMs = [1000, 2000, 4000, 8000, 16000];
      this.cancelRequested = false;
    }

    // Cancelling is a request from the UI, not something the loop can detect.
    // The flag is read at the top of every iteration, so the loop stops at the
    // next poll instead of running to completion behind a dismissed spinner.
    requestCancel() {
      this.cancelRequested = true;
    }

    resetCancelState() {
      this.cancelRequested = false;
    }

    getRetryDelayMs(attemptNumber) {
      return this.backoffScheduleMs[Math.min(attemptNumber - 1, this.backoffScheduleMs.length - 1)];
    }

    async waitWithBackoff(attemptNumber, message) {
      const retryDelayMs = this.getRetryDelayMs(attemptNumber);

      // Traefik/Gateway hiccups are usually short-lived during deploys or worker restarts.
      // We intentionally do not hammer the proxy with a fixed interval after a 502.
      // Instead, each failed retry waits progressively longer: 1s, 2s, 4s, 8s, 16s.
      // This gives the backend time to recover while keeping the UI alive and transparent.
      this.ui.renderTaskState({
        taskState: 'PROCESSING',
        message,
        retryAttempt: attemptNumber,
        retryDelayMs,
      });

      await this.sleep(retryDelayMs);
    }

    async handleRetryableFailure(attemptNumber, message) {
      if (attemptNumber > this.maxRetryAttempts) {
        throw new Error('The audio backend is currently unstable. Please try again in a moment.');
      }

      await this.waitWithBackoff(attemptNumber, message);
    }

    async waitForCompletion(taskId) {
      const timeoutAt = Date.now() + this.timeoutMs;
      let retryAttempts = 0;
      this.resetCancelState();

      while (Date.now() < timeoutAt) {
        if (this.cancelRequested) {
          throw new AudioLinterTaskCancelledError();
        }

        try {
          const { response, payload } = await this.api.fetchTaskStatus(taskId);
          const taskState = String(payload?.status || 'PROCESSING').toUpperCase();

          if (response.status === 401 || response.status === 403) {
            throw new Error('Your session is no longer authorized to monitor this task.');
          }

          if (response.status === 402 || payload?.code === 'audiolinter_quota_exceeded') {
            if (typeof this.onQuotaExceeded === 'function') {
              this.onQuotaExceeded({ response, payload });
            }

            throw new AudioLinterQuotaExceededError(
              payload?.message || 'Your AudioLinter quota has been reached.'
            );
          }

          if (response.status === 502 || payload?.transient === true) {
            retryAttempts += 1;
            await this.handleRetryableFailure(retryAttempts, 'Temporary gateway issue. Retrying task status...');
            continue;
          }

          if (!response.ok) {
            throw new Error(payload?.message || 'Task status could not be loaded.');
          }

          retryAttempts = 0;

          if (taskState === 'SUCCESS') {
            this.ui.renderTaskState({
              taskState,
              message: this.ui.getDefaultTaskMessage(taskState),
            });
            return payload.result;
          }

          if (taskState === 'FAILURE') {
            throw new Error('The background task failed. Please retry the operation.');
          }

          this.ui.renderTaskState({
            taskState,
            message: this.ui.getDefaultTaskMessage(taskState),
          });

          await this.sleep(this.pollIntervalMs);
        } catch (error) {
          if (error instanceof TypeError) {
            retryAttempts += 1;
            await this.handleRetryableFailure(retryAttempts, 'Network hiccup while monitoring the task...');
            continue;
          }

          if (error instanceof AudioLinterQuotaExceededError) {
            throw error;
          }

          this.ui.renderTaskFailure(
            error instanceof Error ? error.message : 'Unknown error while monitoring the task.'
          );
          throw error;
        }
      }

      const timeoutError = new Error('The task is taking longer than expected. Please check again shortly.');
      this.ui.renderTaskFailure(timeoutError.message);
      throw timeoutError;
    }
  }

  const upsellManager = new AudioLinterUpsellManager({
    checkoutUrl: coreConfig.lemonCheckoutUrl || '',
    upgradeOptions: {
      monthlyUrl: coreConfig.upgradeOptions?.monthly_url || '',
      yearlyUrl: coreConfig.upgradeOptions?.yearly_url || '',
      enterpriseUrl: coreConfig.upgradeOptions?.enterprise_url || '',
    },
    restBaseUrl: coreConfig.restBaseUrl || '',
    nonce: coreConfig.nonce || '',
    canUpgrade: coreConfig.canUpgrade === true,
  });

  window.AudioLinterEscapeHtml = escapeHtml;
  window.AudioLinterBuildRestRoute = buildRestRoute;
  window.AudioLinterParseJsonSafely = parseJsonSafely;
  window.AudioLinterFormatBytes = formatBytes;
  window.AudioLinterResolveApiError = resolveApiError;
  window.AudioLinterResolvePeakDbfs = resolvePeakDbfs;
  window.AudioLinterFormatPeakDbtp = formatPeakDbtp;
  window.AudioLinterEvaluateAnalysisMetrics = evaluateAnalysisMetrics;
  window.AudioLinterStatusPillLabel = statusPillLabel;
  window.AudioLinterDescribeAnalysisIssues = describeAnalysisIssues;
  window.AudioLinterBuildAnalysisFeedback = buildAnalysisFeedback;
  window.AudioLinterQuotaExceededError = AudioLinterQuotaExceededError;
  window.AudioLinterTaskCancelledError = AudioLinterTaskCancelledError;
  window.AudioLinterUpsellManager = AudioLinterUpsellManager;
  window.AudioLinterUpsell = upsellManager;
  window.AudioLinterTaskMonitorApi = AudioLinterTaskMonitorApi;
  window.AudioLinterTaskMonitorUI = AudioLinterTaskMonitorUI;
  window.AudioLinterTaskMonitor = AudioLinterTaskMonitor;
})(window);
