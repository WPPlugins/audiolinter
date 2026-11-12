(function () {
  const audiolinterData = window.audiolinterData || window.audiolinterConfig || {};
  const config = audiolinterData;
  const restBaseUrl = (config.wpRestBaseUrl || "/wp-json/").replace(/\/?$/, "/");
  const POLL_INTERVAL_MS = 3000;
  const MAX_POLL_ATTEMPTS = 60;
  const BACKEND_UNREACHABLE_MESSAGE =
    "Critical error: The audio backend is unreachable. Please contact the administrator.";
  const autoAnalyzeEnabled =
    config.autoAnalyze === true ||
    config.autoAnalyze === 1 ||
    config.autoAnalyze === "1" ||
    config.autoAnalyze === "true";
  const legalConsentGranted =
    config.legalConsent === true ||
    config.legalConsent === 1 ||
    config.legalConsent === "1" ||
    config.legalConsent === "true";

  const wrapperEl = document.querySelector(".audiolinter-meta-box");
  const fileInput = document.getElementById("audiolinter-audio-file");
  const uploadButton = document.getElementById("audiolinter-upload-button");
  const mediaButton = document.getElementById("audiolinter-media-button");
  const feedbackEl = document.getElementById("audiolinter-feedback");
  const screenEl = document.querySelector("[data-audiolinter-screen]");

  const parseJsonAttribute = (element, name) => {
    try {
      return JSON.parse(element.getAttribute(name) || "[]");
    } catch (error) {
      return [];
    }
  };

  // Draw the loudness screen from a result (or the stored history on load).
  // The target band is the middle of the accepted range, its width the range.
  const renderScreen = (metrics, targetRange) => {
    const screen = window.AudioLinterScreen;
    const labels = window.AudioLinterScreenL10n;
    if (!screenEl || !screen || !labels || !metrics) {
      return;
    }
    const min = Number(targetRange && targetRange.min);
    const max = Number(targetRange && targetRange.max);
    if (!Number.isFinite(min) || !Number.isFinite(max)) {
      return;
    }
    screen.render(
      screenEl,
      {
        history: metrics.loudness_over_time,
        deadAir: metrics.dead_air_details,
        duration: metrics.duration_seconds,
      },
      { lufs: (min + max) / 2, toleranceLu: (max - min) / 2 },
      labels
    );
  };

  if (screenEl) {
    renderScreen(
      {
        loudness_over_time: parseJsonAttribute(screenEl, "data-history"),
        dead_air_details: parseJsonAttribute(screenEl, "data-dead-air"),
        duration_seconds: Number(screenEl.getAttribute("data-duration")),
      },
      {
        min: screenEl.getAttribute("data-target-min"),
        max: screenEl.getAttribute("data-target-max"),
      }
    );
  }
  const spinnerEl = document.getElementById("audiolinter-spinner");
  // Optional (U2): branded dropzone chrome around the real file input. Absent
  // markup must not break the core flow, so these stay nullable.
  const dropzoneEl = document.querySelector("[data-audiolinter-dropzone]");
  const dropzoneFilenameEl = document.querySelector(
    "[data-audiolinter-dropzone-filename]"
  );

  if (!fileInput || !uploadButton || !mediaButton || !feedbackEl || !spinnerEl) {
    return;
  }

  // Reflect the chosen file in the dropzone (chip + success icon). Pass an
  // empty value to clear it (e.g. after a reset or programmatic value="").
  const setDropzoneFilename = (name) => {
    if (!dropzoneEl || !dropzoneFilenameEl) {
      return;
    }
    const label = String(name || "").trim();
    if (label) {
      dropzoneFilenameEl.textContent = label;
      dropzoneFilenameEl.hidden = false;
      dropzoneEl.classList.add("has-file");
    } else {
      dropzoneFilenameEl.textContent = "";
      dropzoneFilenameEl.hidden = true;
      dropzoneEl.classList.remove("has-file");
    }
  };

  // Drag-over highlight only. The transparent <input> on top handles the actual
  // drop natively (sets .files + fires change), so no DataTransfer juggling and
  // it degrades gracefully when JS is unavailable.
  if (dropzoneEl) {
    ["dragenter", "dragover"].forEach((eventName) => {
      dropzoneEl.addEventListener(eventName, (event) => {
        event.preventDefault();
        dropzoneEl.classList.add("is-dragover");
      });
    });
    dropzoneEl.addEventListener("dragleave", (event) => {
      if (!dropzoneEl.contains(event.relatedTarget)) {
        dropzoneEl.classList.remove("is-dragover");
      }
    });
    dropzoneEl.addEventListener("drop", () => {
      dropzoneEl.classList.remove("is-dragover");
    });
  }

  let isProcessing = false;
  // Set by the Cancel button and read by both phases of a run: the uploader
  // checks it between parts, the task monitor at every poll.
  let cancelRequested = false;
  let cancelRefunded = false;
  let activeUploader = null;
  // A message the user just caused (cancellation) must stay readable. Without
  // this the next background poll repainted the previous result over it within
  // a couple of seconds and the user never learned whether the unit came back.
  let holdFeedbackUntil = 0;
  const FEEDBACK_HOLD_MS = 10000;
  let isStatusLocked = false;
  let lockMessageVisible = false;
  let currentPostId = Number(config.postId || 0);
  let selectedMediaItem = null;
  // Name of the file the current/last analysis ran on, so the result card can
  // show "what was analyzed". Seeds from the server (previous result on load),
  // then updated to the live selection when a new analysis starts.
  let lastAnalyzedFilename = String(config.analyzedFilename || "").trim();
  const supportUrl = String(config.supportUrl || "").trim();
  const settingsUrl = String(config.settingsUrl || "").trim();
  const legalConsentMessage = String(
    config.legalConsentMessage ||
      "Audio analysis is disabled until an administrator accepts the Terms of Service and Privacy Policy in AudioLinter Settings."
  ).trim();

  const buildConsentMessage = () => {
    if (!settingsUrl) {
      return legalConsentMessage;
    }

    return `${legalConsentMessage}<br><br><a class="audiolinter-support-link" href="${settingsUrl}">Open AudioLinter Settings</a>`;
  };

  const setLoading = (isLoading) => {
    isProcessing = isLoading;
    uploadButton.disabled = isLoading;
    fileInput.disabled = isLoading;
    mediaButton.disabled = isLoading;
    spinnerEl.classList.toggle("is-hidden", !isLoading);
  };

  // Cache key of whatever is currently painted into #audiolinter-feedback. Both
  // the text/error renderer (setFeedback) and the structured result card share
  // it so repeated polls/refreshes that resolve to the same content skip the
  // DOM write — rewriting innerHTML on every tick caused a visible "refresh
  // flash". The live progress bar patches nodes in place (see editorProgress)
  // and clears this key so the next text/card render always repaints.
  let lastRenderKey = null;

  // Shared with audiolinter-core.js; the local fallback keeps this file safe if
  // core is ever not enqueued on a screen (AUD-C-002).
  const escapeHtml =
    window.AudioLinterEscapeHtml ||
    ((value) =>
      String(value === null || value === undefined ? "" : value).replace(
        /[&<>"']/g,
        (char) =>
          ({
            "&": "&amp;",
            "<": "&lt;",
            ">": "&gt;",
            '"': "&quot;",
            "'": "&#39;",
          })[char]
      ));

  // mm:ss (or h:mm:ss for long files) from a seconds value.
  const formatDuration = (seconds) => {
    const total = Math.max(0, Math.round(Number(seconds) || 0));
    const mins = Math.floor(total / 60);
    const secs = total % 60;
    if (mins >= 60) {
      const hours = Math.floor(mins / 60);
      const remMins = mins % 60;
      return `${hours}:${String(remMins).padStart(2, "0")}:${String(secs).padStart(2, "0")}`;
    }
    return `${mins}:${String(secs).padStart(2, "0")}`;
  };

  /**
   * Renders feedback text.
   *
   * `message` is treated as **plain text** and escaped: most callers pass a
   * backend error string, and client code must not assume those can never
   * contain markup (AUD-C-002). The few callers that genuinely need markup pass
   * `isHtml: true` and are responsible for escaping their own interpolations —
   * see the media-library case, where the filename is user-controlled.
   */
  const setFeedback = (state, message, { isHtml = false } = {}) => {
    let html = isHtml ? String(message || "") : escapeHtml(message);
    if (state === "red" && supportUrl && !html.includes("audiolinter-support-link")) {
      html +=
        `<br><br><a class="audiolinter-support-link" href="${escapeHtml(supportUrl)}" target="_blank" rel="noopener noreferrer">` +
        "Need help or want to report a problem?" +
        "</a>";
    }

    const nextKey = `text|${state || ""}|${html}`;
    if (nextKey === lastRenderKey) {
      // Identical to what is already on screen — skip the DOM write (no flash).
      return;
    }
    lastRenderKey = nextKey;

    feedbackEl.className = "audiolinter-feedback";
    if (state) {
      feedbackEl.classList.add(`state-${state}`);
    }
    feedbackEl.innerHTML = html;
  };

  // ----- Inline fix flow: availability read from the metabox root data-* ------
  const metaBoxRoot = document.querySelector(".audiolinter-meta-box");
  const readRootFlag = (name) =>
    metaBoxRoot ? metaBoxRoot.getAttribute(name) === "1" : false;
  const editorTier = String(
    (metaBoxRoot && metaBoxRoot.getAttribute("data-tier")) || "free"
  ).toLowerCase();
  const fixLimit = metaBoxRoot
    ? Number(metaBoxRoot.getAttribute("data-fix-limit")) || 0
    : 0;
  let fixRemaining = metaBoxRoot
    ? Number(metaBoxRoot.getAttribute("data-fix-remaining")) || 0
    : 0;
  const fixUnlimited = readRootFlag("data-fix-unlimited");
  let hasUploadSessionForPost = readRootFlag("data-has-upload-session");
  const fixTierAllowsFix =
    (editorTier === "pro" || editorTier === "enterprise") &&
    (fixUnlimited || fixLimit > 0);
  const checkoutUrl = String(config.checkoutUrl || "").trim();

  // Restore the persisted fix artifact so Download/Insert survive a reload.
  let currentFixedFile = wrapperEl ? String(wrapperEl.dataset.fixedFile || "") : "";
  let currentFixedFilename = wrapperEl ? String(wrapperEl.dataset.fixedFilename || "") : "";
  let isFixRunning = false;
  let fixedInserted = false;
  let fixedInsertedNote = "";
  let fixedInsertError = "";
  let fixedSavedToLibrary = false;
  let lastRenderedMetrics = null;

  // Identity of a result, independent of how it is labelled. The background
  // poll re-renders the panel every 5 seconds with the caption "Previous
  // result"; without this, a freshly finished analysis was relabelled as an old
  // one five seconds later while showing the very same numbers. The caption is
  // part of the render key, so the changed caption alone forced the repaint.
  const metricsIdentity = (metrics) => {
    if (!metrics || typeof metrics !== "object") {
      return "";
    }
    const num = (value) =>
      typeof value === "number" && isFinite(value) ? value.toFixed(2) : "NA";
    return [
      num(metrics.lufs),
      num(typeof metrics.peak === "number" ? metrics.peak : metrics.peak_dbfs),
      num(metrics.duration_seconds),
      metrics.dead_air_incidents === undefined
        ? "NA"
        : String(metrics.dead_air_incidents),
    ].join("|");
  };

  const buildFixedDownloadUrl = (fixedFile) => {
    if (!fixedFile) {
      return "";
    }
    const downloadNonce = config.wpRestNonce || config.nonce || "";
    return window.AudioLinterBuildRestRoute(
      restBaseUrl,
      `audiolinter/v1/download-fixed` +
        `?file_path=${encodeURIComponent(fixedFile)}` +
        `&_wpnonce=${encodeURIComponent(downloadNonce)}`
    );
  };

  // Action area inside the result card: download (repaired file ready), inline
  // fix (Pro with quota), disabled + hint (quota spent), or upsell (Free).
  const buildResultActionsHtml = (evaluation) => {
    if (currentFixedFile) {
      const deadAirNote =
        evaluation && evaluation.deadAir > 0
          ? '<div class="audiolinter-result__note">' +
            '<span class="dashicons dashicons-info-outline" aria-hidden="true"></span>' +
            "<span>Dead-air stays: trim silence in your own editor — the fix only adjusts loudness.</span>" +
            "</div>"
          : "";
      const insertAction = fixedInserted
        ? '<div class="audiolinter-result__meta">✓ ' +
          escapeHtml(fixedInsertedNote || "Added to this post.") +
          "</div>"
        : '<button type="button" class="audiolinter-action-btn audiolinter-action-btn--insert" data-al-insert>' +
          '<span class="dashicons dashicons-insert" aria-hidden="true"></span>Insert into post</button>';
      // Inserting already sideloads into the library, so the extra action only
      // shows while neither has happened yet.
      const libraryAction = fixedInserted
        ? ""
        : fixedSavedToLibrary
          ? '<div class="audiolinter-result__meta">✓ Saved to Media Library.</div>'
          : '<button type="button" class="audiolinter-action-btn audiolinter-action-btn--insert" data-al-save-media>' +
            '<span class="dashicons dashicons-admin-media" aria-hidden="true"></span>Add to Media Library</button>';
      const insertError = fixedInsertError
        ? '<div class="audiolinter-result__note audiolinter-result__note--error">' +
          '<span class="dashicons dashicons-warning" aria-hidden="true"></span>' +
          `<span>${escapeHtml(fixedInsertError)}</span></div>`
        : "";
      return (
        '<div class="audiolinter-result__actions">' +
        '<button type="button" class="audiolinter-action-btn audiolinter-action-btn--download" data-al-download>' +
        '<span class="dashicons dashicons-download" aria-hidden="true"></span>Download</button>' +
        insertAction +
        libraryAction +
        "</div>" +
        insertError +
        deadAirNote
      );
    }

    if (!evaluation || evaluation.isWithinTargetRange) {
      return "";
    }

    if (!fixTierAllowsFix) {
      const upgradeHref = checkoutUrl || settingsUrl || "#";
      const external = checkoutUrl
        ? ' target="_blank" rel="noopener noreferrer"'
        : "";
      return (
        '<div class="audiolinter-upsell">' +
        '<span class="audiolinter-upsell__lead">' +
        '<span class="dashicons dashicons-lock" aria-hidden="true"></span>Repair is a Pro feature</span>' +
        '<p class="audiolinter-upsell__sub">Normalize loudness automatically and download the repaired file.</p>' +
        `<a class="audiolinter-action-btn audiolinter-action-btn--fix" href="${escapeHtml(
          upgradeHref
        )}"${external}>Upgrade to Pro</a>` +
        "</div>"
      );
    }

    if (!hasUploadSessionForPost) {
      return "";
    }

    if (!fixUnlimited && fixRemaining <= 0) {
      return (
        '<div class="audiolinter-result__actions">' +
        '<button type="button" class="audiolinter-action-btn audiolinter-action-btn--fix" disabled>' +
        '<span class="dashicons dashicons-admin-tools" aria-hidden="true"></span>Fix loudness</button>' +
        '<div class="audiolinter-result__meta">Daily fix limit reached — resets at midnight.</div>' +
        "</div>"
      );
    }

    return (
      '<div class="audiolinter-result__actions">' +
      '<button type="button" class="audiolinter-action-btn audiolinter-action-btn--fix" data-al-fix>' +
      '<span class="dashicons dashicons-admin-tools" aria-hidden="true"></span>Fix loudness</button>' +
      "</div>"
    );
  };

  // ----- U1: structured result card (status pill + 2x2 metric chips + line) --
  const evaluateMetrics = window.AudioLinterEvaluateAnalysisMetrics;
  const AudioLinterStatusPillLabel =
    window.AudioLinterStatusPillLabel || ((state) => (state === "green" ? "Within range" : "Needs attention"));

  // severity: "" (neutral) | "warning" (amber) | "bad" (red). Accepts a plain
  // boolean too (legacy call sites) so `true` maps to "bad".
  const buildMetricChip = (label, value, severity) => {
    const severityClass = severity === true ? "bad" : severity;
    return `<div class="audiolinter-result__chip${severityClass ? ` is-${severityClass}` : ""}">` +
      `<span class="audiolinter-result__chip-label">${escapeHtml(label)}</span>` +
      `<span class="audiolinter-result__chip-value">${escapeHtml(value)}</span>` +
      "</div>";
  };

  // Renders the finished/previous analysis as a compact card. Caches on the
  // resolved data so the 5s background refresh never re-paints identical state.
  const renderResultCard = (metrics, options = {}) => {
    const evaluation =
      typeof evaluateMetrics === "function" ? evaluateMetrics(metrics) : null;
    if (!evaluation || !evaluation.hasMetrics) {
      return false;
    }

    const state = evaluation.status;
    const caption = String(options.caption || "").trim();
    const filename = String(options.filename || "").trim();
    const pillLabel = AudioLinterStatusPillLabel(state);

    const peakBad = evaluation.peakDbfs > evaluation.targets.targetPeakMax;
    const deadAirBad = evaluation.deadAir > 0;
    const lufsBad = !evaluation.isWithinTargetRange;
    const lraSeverity = evaluation.lraTier === "high" ? "bad" : (evaluation.lraTier === "warning" ? "warning" : "");

    lastRenderedMetrics = metrics;
    const actionsHtml = buildResultActionsHtml(evaluation);

    const nextKey = [
      "card",
      state,
      caption,
      filename,
      evaluation.lufs.toFixed(2),
      evaluation.peakDbfs.toFixed(2),
      Math.round(evaluation.durationSeconds),
      evaluation.deadAir,
      evaluation.hasLra ? evaluation.lra.toFixed(1) : "NA",
      evaluation.recommendation,
      actionsHtml,
    ].join("|");
    if (nextKey === lastRenderKey) {
      return true;
    }
    lastRenderKey = nextKey;

    const chips =
      buildMetricChip("LUFS", evaluation.lufs.toFixed(1), lufsBad) +
      buildMetricChip("True Peak", `${evaluation.peakDbfs.toFixed(1)} dBTP`, peakBad) +
      buildMetricChip("Duration", formatDuration(evaluation.durationSeconds), false) +
      buildMetricChip("Dead-air", String(evaluation.deadAir), deadAirBad) +
      (evaluation.hasLra
        ? buildMetricChip("Loudness Range", `${evaluation.lra.toFixed(1)} LU`, lraSeverity)
        : "");

    feedbackEl.className = `audiolinter-feedback state-${state}`;
    feedbackEl.innerHTML =
      '<div class="audiolinter-result">' +
      '<div class="audiolinter-result__head">' +
      `<span class="audiolinter-result__pill">${escapeHtml(pillLabel)}</span>` +
      (caption
        ? `<span class="audiolinter-result__caption">${escapeHtml(caption)}</span>`
        : "") +
      "</div>" +
      `<div class="audiolinter-result__grid">${chips}</div>` +
      `<p class="audiolinter-result__rec">${escapeHtml(evaluation.recommendation)}</p>` +
      (filename
        ? `<div class="audiolinter-result__file" title="${escapeHtml(filename)}">` +
          '<span class="dashicons dashicons-format-audio" aria-hidden="true"></span>' +
          `<span>${escapeHtml(filename)}</span></div>`
        : "") +
      actionsHtml +
      "</div>";
    renderScreen(metrics, {
      min: evaluation.targets.targetLufsMin,
      max: evaluation.targets.targetLufsMax,
    });
    return true;
  };

  // ----- U1: live progress (continuous brand bar + phase label) -------------
  // Mounts its markup once, then patches the label text and bar width in place
  // on every subsequent tick. No innerHTML rebuild during polling => no flash.
  const editorProgress = {
    show(percent, label) {
      const clamped = Math.max(0, Math.min(100, Math.round(Number(percent) || 0)));
      let root = feedbackEl.querySelector(".audiolinter-progress");
      if (!root) {
        // Taking over the surface from a text/card render — rebuild once and
        // drop the shared cache key so the next render repaints cleanly.
        lastRenderKey = "progress";
        feedbackEl.className = "audiolinter-feedback state-orange";
        feedbackEl.innerHTML =
          '<div class="audiolinter-progress" role="status" aria-live="polite">' +
          '<div class="audiolinter-progress__head">' +
          '<span class="audiolinter-progress__spinner" aria-hidden="true"></span>' +
          '<span class="audiolinter-progress__label"></span>' +
          "</div>" +
          '<div class="audiolinter-progress__track">' +
          '<div class="audiolinter-progress__bar"></div>' +
          "</div>" +
          '<button type="button" class="audiolinter-progress__cancel" data-audiolinter-cancel>Cancel</button>' +
          "</div>";
        root = feedbackEl.querySelector(".audiolinter-progress");
      }
      const labelNode = root.querySelector(".audiolinter-progress__label");
      const barNode = root.querySelector(".audiolinter-progress__bar");
      if (labelNode) {
        labelNode.textContent = String(label || "");
      }
      if (barNode) {
        barNode.style.width = `${clamped}%`;
      }
      // Bar carries the motion; suppress the standalone spinner to avoid two.
      spinnerEl.classList.add("is-hidden");
    },
  };

  // Adapter so the shared AudioLinterTaskMonitor drives the branded editor
  // progress bar instead of the WP-blue dashboard markup. Maps task states to a
  // continuous fill that picks up where the upload phase (0-50%) left off.
  const POLL_PHASE = {
    PENDING: { percent: 55, label: "Queued in the cloud…" },
    STARTED: { percent: 72, label: "Analyzing audio…" },
    PROCESSING: { percent: 90, label: "Processing results…" },
    SUCCESS: { percent: 100, label: "Analysis complete." },
    FAILURE: { percent: 100, label: "Analysis failed." },
  };

  const editorProgressMonitorUi = {
    getDefaultTaskMessage(taskState) {
      const phase = POLL_PHASE[String(taskState || "").toUpperCase()];
      return phase ? phase.label : "Processing audio in the cloud…";
    },
    renderTaskState({ taskState, message, retryAttempt = 0, retryDelayMs = 0 }) {
      const normalized = String(taskState || "PROCESSING").toUpperCase();
      const phase = POLL_PHASE[normalized] || { percent: 60, label: "Working…" };
      let label = message || phase.label;
      if (retryAttempt > 0) {
        label += ` (retry ${retryAttempt}/5 in ${Math.ceil(retryDelayMs / 1000)}s)`;
      }
      editorProgress.show(phase.percent, label);
    },
    renderTaskFailure(message) {
      setFeedback("red", String(message || "The analysis task failed."));
    },
  };

  const lockAnalysisUi = (message) => {
    isStatusLocked = true;
    uploadButton.disabled = true;
    fileInput.disabled = true;
    mediaButton.disabled = true;
    spinnerEl.classList.add("is-hidden");
    if (message) {
      setFeedback("red", message);
      lockMessageVisible = true;
    }
  };

  const unlockAnalysisUi = () => {
    isStatusLocked = false;
    if (!isProcessing) {
      uploadButton.disabled = false;
      fileInput.disabled = false;
      mediaButton.disabled = false;
      spinnerEl.classList.add("is-hidden");
    }
    if (lockMessageVisible) {
      setFeedback(null, "");
      lockMessageVisible = false;
    }
  };

  const postStatus = String(config.postStatus || "").toLowerCase();
  if (!legalConsentGranted) {
    lockAnalysisUi(buildConsentMessage());
  } else if (postStatus === "auto-draft") {
    lockAnalysisUi(
      "⚠️ Please save this post as a draft first before starting the audio analysis."
    );
  }

  const resetFeedbackForReanalyze = () => {
    setFeedback(null, "");
  };

  const isBackendFetchError = (error) => {
    return error instanceof TypeError && /failed to fetch/i.test(String(error.message));
  };

  const parseJsonSafely = window.AudioLinterParseJsonSafely;
  const AudioLinterQuotaExceededError = window.AudioLinterQuotaExceededError;
  const AudioLinterTaskMonitorApi = window.AudioLinterTaskMonitorApi;
  const AudioLinterTaskMonitorUI = window.AudioLinterTaskMonitorUI;
  const AudioLinterTaskMonitor = window.AudioLinterTaskMonitor;
  const AudioLinterUploadApiClient = window.AudioLinterUploadApiClient;
  const AudioLinterMultipartUploader = window.AudioLinterMultipartUploader;
  const AudioLinterFormatBytes = window.AudioLinterFormatBytes;
  const AudioLinterResolveApiError = window.AudioLinterResolveApiError;
  const AudioLinterBuildAnalysisFeedback = window.AudioLinterBuildAnalysisFeedback;
  const upsellManager = window.AudioLinterUpsell;

  if (
    typeof parseJsonSafely !== "function" ||
    typeof AudioLinterQuotaExceededError !== "function" ||
    typeof AudioLinterTaskMonitorApi !== "function" ||
    typeof AudioLinterTaskMonitorUI !== "function" ||
    typeof AudioLinterTaskMonitor !== "function" ||
    typeof AudioLinterUploadApiClient !== "function" ||
    typeof AudioLinterMultipartUploader !== "function" ||
    typeof AudioLinterFormatBytes !== "function" ||
    typeof AudioLinterResolveApiError !== "function" ||
    typeof AudioLinterBuildAnalysisFeedback !== "function" ||
    !upsellManager
  ) {
    return;
  }

  const uploadMaxFileSizeBytes = Number(config.uploadMaxFileSizeBytes || 0);

  const buildUsageCardState = (snapshot, cardType) => {
    const resetAtRaw = typeof snapshot?.reset_at === "string" ? snapshot.reset_at : "";
    const resetDate = resetAtRaw ? new Date(resetAtRaw) : null;
    const resetLabel =
      resetDate && !Number.isNaN(resetDate.getTime())
        ? `Resets at ${resetDate.toLocaleString()}.`
        : "Resets daily.";

    if (cardType === "plan") {
      const tier = String(snapshot?.tier || "free").toLowerCase();
      const planLabels = {
        free: "Free plan",
        pro: "Pro plan",
        enterprise: "Enterprise plan",
      };

      return {
        value: planLabels[tier] || "Free plan",
        meta: String(snapshot?.site_url || "Connected to your current WordPress site."),
        detail: resetLabel,
      };
    }

    const entry = snapshot && typeof snapshot === "object" ? snapshot[cardType] : null;
    if (!entry || typeof entry !== "object") {
      return {
        value: "Not available",
        meta: "Usage data could not be loaded right now.",
        detail: resetLabel,
      };
    }

    if (entry.unlimited) {
      return {
        value: "Unlimited",
        meta: "No daily cap is enforced for this action.",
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
      };
    }

    return {
      value: `${used} / ${limit} used`,
      meta: `${remaining} remaining today`,
      detail: resetLabel,
    };
  };

  const updateUsageCards = (snapshot) => {
    document.querySelectorAll("[data-account-usage-card]").forEach((card) => {
      const cardType = String(card.getAttribute("data-account-usage-card") || "").trim();
      if (!cardType) {
        return;
      }

      const nextState = buildUsageCardState(snapshot, cardType);
      const valueNode = card.querySelector("[data-account-usage-value]");
      const metaNode = card.querySelector("[data-account-usage-meta]");
      const detailNode = card.querySelector("[data-account-usage-detail]");

      if (valueNode) {
        valueNode.textContent = nextState.value;
      }
      if (metaNode) {
        metaNode.textContent = nextState.meta;
      }
      if (detailNode) {
        detailNode.textContent = nextState.detail;
      }
    });

    updateUsageSummaryLine(snapshot);
  };

  // Recompute a stat chip's colour from remaining/limit (mirrors PHP statColorClass):
  // >=50% left = green, 20-50% = orange, <20% = red.
  const statChipColorClass = (remaining, limit) => {
    if (!limit || limit <= 0) {
      return "is-ok";
    }
    const ratio = remaining / limit;
    if (ratio < 0.2) {
      return "is-bad";
    }
    if (ratio < 0.5) {
      return "is-warn";
    }
    return "is-ok";
  };

  // Patch one stat chip in place (number, colour, tooltip) — no DOM teardown, no flash.
  const applyStatChip = (action, entry, unitLabel) => {
    const node = document.querySelector(
      `.audiolinter-stat[data-al-stat="${action}"]`
    );
    if (!node || !entry || typeof entry !== "object") {
      return;
    }
    const numNode = node.querySelector(".audiolinter-stat__n");
    node.classList.remove("is-ok", "is-warn", "is-bad");

    if (entry.unlimited) {
      if (numNode) {
        numNode.textContent = "∞";
      }
      node.classList.add("is-ok");
      const unlimitedTip = `Unlimited ${unitLabel.toLowerCase()} today`;
      node.setAttribute("data-tip", unlimitedTip);
      node.setAttribute("aria-label", unlimitedTip);
      return;
    }

    const remaining = Number(entry.remaining ?? 0);
    const limit = Number(entry.limit ?? 0);
    if (numNode) {
      numNode.textContent = String(remaining);
    }
    node.classList.add(statChipColorClass(remaining, limit));
    const tip = `${remaining} of ${limit} ${unitLabel.toLowerCase()} left today`;
    node.setAttribute("data-tip", tip);
    node.setAttribute("aria-label", tip);
    node.setAttribute("data-remaining", String(remaining));
    node.setAttribute("data-limit", String(limit));
  };

  // Editor usage chips: refresh plan label + analyses/fixes counts and colours.
  const updateUsageSummaryLine = (snapshot) => {
    if (!snapshot || typeof snapshot !== "object") {
      return;
    }
    const planNode = document.querySelector(
      '.audiolinter-stat[data-al-stat="plan"]'
    );
    if (planNode) {
      const tier = String(snapshot.tier || "free").toLowerCase();
      planNode.textContent =
        tier === "pro" ? "Pro" : tier === "enterprise" ? "Enterprise" : "Free";
    }
    applyStatChip("analysis", snapshot.analysis, "Analyses");
    applyStatChip("fix", snapshot.fix, "Fixes");
  };

  const refreshUsageCards = async () => {
    const response = await fetch(`${restBaseUrl}audiolinter/v1/account/usage`, {
      method: "GET",
      headers: {
        "X-WP-Nonce": config.wpRestNonce || config.nonce || "",
      },
    });

    if (!response.ok) {
      throw new Error("Usage could not be loaded.");
    }

    const payload = await parseJsonSafely(response);
    const snapshot =
      payload && typeof payload === "object" && payload.data ? payload.data : payload;

    if (snapshot && typeof snapshot === "object") {
      updateUsageCards(snapshot);
    }
  };

  const showQuotaUpsell = (payload = {}, options = {}) => {
    setLoading(false);

    upsellManager.handleQuotaExceeded({
      response: { status: 402 },
      payload,
      mountNode: feedbackEl,
      title: options.title || "Upgrade to continue",
      message:
        options.message ||
        "Your current AudioLinter quota has been reached. Upgrade to continue without leaving this editor.",
      buttonLabel: options.buttonLabel || "Upgrade now",
      autoOpen: options.autoOpen !== false,
    });

    throw new AudioLinterQuotaExceededError(
      payload?.message || options.message || "Your AudioLinter quota has been reached."
    );
  };

  const parseJsonWithQuotaHandling = async (response, options = {}) => {
    const payload = await parseJsonSafely(response);

    if (upsellManager.isQuotaExceeded(response, payload)) {
      showQuotaUpsell(payload, options);
    }

    return payload;
  };

  const handleQuotaPayload = (response, payload, options = {}) => {
    if (upsellManager.isQuotaExceeded(response, payload)) {
      showQuotaUpsell(payload, options);
    }

    return payload;
  };

  const saveResultToWordPress = (data, fileUrl = null, options = {}) => {
    const bodyPayload = { post_id: config.postId };
    if (data) { bodyPayload.qc_result = data; }
    if (fileUrl) { bodyPayload.file_url = fileUrl; }
    if (options.clearPending) { bodyPayload.clear_pending = true; }
    if (options.fixResult) { bodyPayload.fix_result = options.fixResult; }

    return fetch(restBaseUrl + 'audiolinter/v1/save', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': config.nonce },
        body: JSON.stringify(bodyPayload)
    });
  };

  // Put the stored fix status back to "fixed" after a re-analysis that never
  // completed. The repaired file itself is unaffected — only the transient
  // status needs clearing, and setFixArtifact merges, so resending the file
  // reference leaves the rest of the artifact intact.
  const clearReanalyzingStatus = async () => {
    if (!currentFixedFile) {
      return;
    }

    await saveResultToWordPress(null, null, {
      fixResult: {
        status: "success",
        fix_status: "fixed",
        fixed_file: currentFixedFile,
      },
    }).catch(() => {});
  };

  const uploadApiClient = new AudioLinterUploadApiClient({
    restBaseUrl: (config.wpRestBaseUrl || "/wp-json/").replace(/\/?$/, "/"),
    nonce: config.wpRestNonce || config.nonce || "",
  });

  const uploadAudioViaStorage = async (file) => {
    const uploader = new AudioLinterMultipartUploader({
      apiClient: uploadApiClient,
      maxParallelUploads: 4,
      shouldCancel: () => cancelRequested,
      onProgress: ({ percent }) => {
        // Upload occupies the first half of the continuous bar (0-50%); the
        // cloud poll phases fill the remainder.
        const namePart = lastAnalyzedFilename ? ` ${lastAnalyzedFilename}` : " audio";
        editorProgress.show(
          (Number(percent) || 0) * 0.5,
          `Uploading${namePart} … ${Math.round(percent)}%`
        );
      },
    });

    // Held so Cancel can abort the request that is in flight right now.
    activeUploader = uploader;
    let uploadResult;
    try {
      uploadResult = await uploader.uploadFile({
        file,
        postId: currentPostId,
      });
    } finally {
      activeUploader = null;
    }

    return uploadApiClient.startUploadAnalysis({
      postId: currentPostId,
      uploadSessionId: uploadResult.uploadSessionId,
    });
  };

  // Mirrors ALLOWED_UPLOAD_EXTENSIONS in the backend config. Kept here so the
  // media picker can reject a format before uploading it rather than after.
  const SUPPORTED_AUDIO_EXTENSIONS = ["MP3", "WAV", "M4A", "AAC"];

  const isSupportedAudioFilename = (filename) => {
    const extension = String(filename || "").split(".").pop().toUpperCase();
    return SUPPORTED_AUDIO_EXTENSIONS.includes(extension);
  };

  // Read a media-library attachment in the browser, where the admin session
  // already has access to it.
  //
  // The alternative — and the only path this used to take — is asking the
  // backend to download the file from the site's own URL. That works for a
  // public site and fails everywhere else: local and staging installs,
  // intranet sites, HTTP basic auth, maintenance mode, bot protection. The
  // backend gets a connection error or an HTML error page, and the editor
  // reports "The media library file could not be imported." for a file that
  // is sitting right there.
  //
  // The MIME type still comes from WordPress rather than the response, so
  // only the source of the bytes changes, not what the upload declares.
  const fetchMediaAttachmentAsFile = async (mediaItem) => {
    const response = await fetch(mediaItem.url, { credentials: "same-origin" });
    if (!response.ok) {
      throw new Error(`Media request failed with status ${response.status}.`);
    }

    const blob = await response.blob();
    if (!blob || blob.size <= 0) {
      throw new Error("The media library file is empty.");
    }

    return new File([blob], mediaItem.filename, {
      type: mediaItem.mimeType || blob.type || "application/octet-stream",
    });
  };

  const importMediaAndStartAnalysis = async (mediaItem) => {
    // Only a failure to *read* the file falls back to the server-side import —
    // the remaining case it covers is media offloaded to a CDN that the
    // browser may not fetch cross-origin but the backend can. A failure of the
    // upload itself is a real error and must surface instead of silently
    // starting a second upload.
    let mediaFile = null;
    try {
      mediaFile = await fetchMediaAttachmentAsFile(mediaItem);
    } catch (_error) {
      mediaFile = null;
    }

    if (mediaFile) {
      return uploadAudioViaStorage(mediaFile);
    }

    const importResult = await uploadApiClient.importMediaUpload({
      postId: currentPostId,
      sourceUrl: mediaItem.url,
      filename: mediaItem.filename,
      fileSizeBytes: mediaItem.fileSizeBytes,
      mimeType: mediaItem.mimeType,
    });

    if (!importResult.response.ok || !importResult.payload?.upload_session_id) {
      throw new Error(
        resolveUploadErrorMessage(
          importResult.payload,
          "The media library file could not be imported."
        )
      );
    }

    return uploadApiClient.startUploadAnalysis({
      postId: currentPostId,
      uploadSessionId: importResult.payload.upload_session_id,
    });
  };

  const resolveUploadErrorMessage = (payload, fallbackMessage) => {
    const error = AudioLinterResolveApiError(payload, fallbackMessage);

    switch (error.code) {
      case "UPLOAD_TOO_LARGE":
        return `This file exceeds the maximum upload size of ${AudioLinterFormatBytes(uploadMaxFileSizeBytes)}.`;
      case "UNSUPPORTED_MEDIA_TYPE":
        return "This file format is not supported. Please choose an MP3, WAV, M4A, or AAC file.";
      case "UPLOAD_SESSION_EXPIRED":
        return "This upload took too long and the secure upload session expired. Please start again.";
      case "UPLOAD_SESSION_INVALID_STATE":
        return "This upload is no longer in a valid state. Please restart the analysis from the beginning.";
      case "OBJECT_STORAGE_UNAVAILABLE":
      case "OBJECT_STORAGE_DOWNLOAD_FAILED":
        return "AudioLinter's upload storage is temporarily unavailable. Please try again in a moment.";
      case "ANALYSIS_ALREADY_STARTED":
        return "Analysis has already started for this file.";
      default:
        return error.message || fallbackMessage;
    }
  };

  const notifyWordPressAboutPendingTask = async (taskId, actionType, postId = 0) => {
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

    if (postId > 0) {
      formData.append('post_id', String(postId));
    }

    try {
      await fetch(ajaxurl, { method: 'POST', body: formData });
    } catch (_error) {
      // Best-effort persistence for page reloads.
    }
  };

  const editorTaskMonitor = new AudioLinterTaskMonitor({
    api: new AudioLinterTaskMonitorApi({
      restBaseUrl,
      nonce: config.wpRestNonce || config.nonce || "",
      parseJson: parseJsonSafely,
    }),
    ui: editorProgressMonitorUi,
    sleep: (ms) => new Promise((resolve) => window.setTimeout(resolve, ms)),
    onQuotaExceeded: ({ payload }) => {
      showQuotaUpsell(payload, {
        title: "Upgrade to resume monitoring",
        message: "Your current quota has been reached. Upgrade to continue monitoring this job in the editor.",
      });
    },
  });

  const pollTaskUntilFinished = async (taskId) => {
    return editorTaskMonitor.waitForCompletion(taskId);
  };

  // Cancel covers two phases with different consequences. During the upload
  // nothing has been charged yet, so stopping is purely local (plus the
  // multipart abort the uploader already performs). Once the cloud job runs the
  // unit is spent, so the backend has to be told: it stops the worker and puts
  // the unit back.
  const AudioLinterTaskCancelledError = window.AudioLinterTaskCancelledError;

  const isTaskCancelledError = (error) =>
    cancelRequested ||
    (AudioLinterTaskCancelledError && error instanceof AudioLinterTaskCancelledError);

  // Say whether the unit came back. "Cancelled" alone leaves the user checking
  // their quota to find out what it cost them.
  const buildCancelledMessage = () => {
    holdFeedbackUntil = Date.now() + FEEDBACK_HOLD_MS;
    return cancelRefunded
      ? "Cancelled. The unit was credited back to today's quota."
      : "Cancelled. Nothing was charged.";
  };

  const requestCancel = async (button) => {
    if (!isProcessing || cancelRequested) {
      return;
    }

    cancelRequested = true;
    editorTaskMonitor.requestCancel();
    if (activeUploader) {
      activeUploader.abortActiveRequests();
    }

    if (button) {
      button.disabled = true;
      button.textContent = "Cancelling…";
    }

    try {
      // The client already unwraps WordPress's {success, data} envelope, so the
      // refund flag sits at the top level.
      const { payload } = await uploadApiClient.cancelTask({
        postId: currentPostId,
      });
      // No pending task recorded means the job never reached the cloud — the
      // upload is being stopped locally and there is nothing to refund.
      cancelRefunded = Boolean(payload?.refunded);
    } catch (_error) {
      // The local stop above already happened; a failed call must not leave
      // the editor stuck behind a spinner.
    }
  };

  feedbackEl.addEventListener("click", (event) => {
    const cancelButton = event.target.closest("[data-audiolinter-cancel]");
    if (!cancelButton) {
      return;
    }

    event.preventDefault();
    requestCancel(cancelButton);
  });

  const fetchBulkStatusForCurrentPost = async () => {
    const response = await fetch(
      window.AudioLinterBuildRestRoute(restBaseUrl, `audiolinter/v1/bulk-status?ids=${encodeURIComponent(currentPostId)}`),
      {
        method: "GET",
        headers: {
          "X-WP-Nonce": config.wpRestNonce || config.nonce || "",
        },
      }
    );

    if (!response.ok) {
      throw new Error("Status could not be loaded.");
    }

    const payload = await parseJsonSafely(response);
    return payload && typeof payload === "object"
      ? payload[String(currentPostId)] || null
      : null;
  };

  const hasPendingSelection = () =>
    Boolean(selectedMediaItem || (fileInput.files && fileInput.files[0]));

  const applyEditorStatus = (data) => {
    if (!data || typeof data !== "object") {
      return;
    }

    // This runs on a background poll every few seconds. Repainting while the
    // user has just picked a file replaced the "Selected from media library"
    // confirmation with the *previous* result seconds after choosing — and the
    // result branch below also cleared the selection, so clicking Analyze then
    // reported "Unsupported file format" for a file the user had visibly
    // selected. A poll is not allowed to discard a pending user action.
    if (isProcessing || hasPendingSelection() || Date.now() < holdFeedbackUntil) {
      return;
    }

    if (data.status === "processing") {
      if (!isProcessing) {
        setFeedback("orange", "Analysis is still running in the cloud...");
      }
      return;
    }

    if (data.status === "error") {
      if (!isProcessing) {
        setFeedback("red", "Analysis failed or was aborted.");
      }
      return;
    }

    if (!Object.prototype.hasOwnProperty.call(data, "lufs")) {
      return;
    }

    // The result on screen may already be this one — repainting would only swap
    // "Just analyzed" for "Previous result" and call a fresh reading old.
    const identity = metricsIdentity(data);
    const alreadyOnScreen =
      Boolean(lastRenderedMetrics) &&
      identity !== "" &&
      identity === metricsIdentity(lastRenderedMetrics);

    if (
      !alreadyOnScreen &&
      !renderResultCard(data, {
        caption: "Previous result",
        filename: lastAnalyzedFilename,
      })
    ) {
      const feedback = AudioLinterBuildAnalysisFeedback(data, {
        heading: "Previous analysis result",
      });
      setFeedback(feedback.state, feedback.message);
    }
    // Only reached when nothing is selected (see the guard above), so this
    // just keeps the dropzone label in step with the rendered result.
    fileInput.value = "";
    setDropzoneFilename("");
  };

  const refreshEditorStatus = async () => {
    if (Number(currentPostId || 0) <= 0 || isProcessing) {
      return;
    }

    try {
      const [data] = await Promise.all([
        fetchBulkStatusForCurrentPost(),
        refreshUsageCards().catch(() => {}),
      ]);
      applyEditorStatus(data);
    } catch (_error) {
      // Best-effort refresh for cross-screen updates.
    }
  };

  const startAnalysis = async () => {
    if (isProcessing) {
      return;
    }
    if (isStatusLocked || Number(currentPostId || 0) <= 0) {
      setFeedback(
        "red",
        "⚠️ Please save this post as a draft first before starting the audio analysis."
      );
      lockMessageVisible = true;
      return;
    }

    const file = fileInput.files && fileInput.files[0];
    const mediaItem = selectedMediaItem;
    if (!file && !mediaItem) {
      // Says what is actually wrong. "Unsupported file format" sent people
      // looking for a problem with their audio when nothing was selected.
      setFeedback(
        "red",
        "Please choose an audio file or pick one from the media library first."
      );
      return;
    }

    if (file && file.name) {
      lastAnalyzedFilename = String(file.name).trim();
    } else if (mediaItem && mediaItem.filename) {
      lastAnalyzedFilename = String(mediaItem.filename).trim();
    }

    if (file && uploadMaxFileSizeBytes > 0 && file.size > uploadMaxFileSizeBytes) {
      setFeedback(
        "red",
        `Error: This file is too large. Maximum upload size is ${AudioLinterFormatBytes(uploadMaxFileSizeBytes)}.`
      );
      return;
    }

    if (
      mediaItem &&
      uploadMaxFileSizeBytes > 0 &&
      mediaItem.fileSizeBytes > uploadMaxFileSizeBytes
    ) {
      setFeedback(
        "red",
        `Error: This media library file is too large. Maximum upload size is ${AudioLinterFormatBytes(uploadMaxFileSizeBytes)}.`
      );
      return;
    }

    setLoading(true);
    editorProgress.show(2, "Preparing upload…");
    // A fresh analysis creates a new upload session and supersedes any prior
    // repaired file, so the inline fix becomes available on the new result.
    currentFixedFile = "";
    fixedInserted = false;
    fixedInsertedNote = "";
    fixedInsertError = "";
    fixedSavedToLibrary = false;
    hasUploadSessionForPost = true;

    let analysisSucceeded = false;
    let quotaExceeded = false;
    try {
      const fileUrl = file ? fileInput.value : (mediaItem ? mediaItem.url : "");
      // Save the file URL to WordPress immediately so it is not lost if the user leaves the page
      await saveResultToWordPress({ status: 'processing' }, fileUrl);

      let analyzeResponse;
      let analyzePayload;
      try {
        const analyzeResult = file
          ? await uploadAudioViaStorage(file)
          : await importMediaAndStartAnalysis(mediaItem);
        analyzeResponse = analyzeResult.response;
        analyzePayload = analyzeResult.payload;
      } catch (error) {
        if (isBackendFetchError(error)) {
          setFeedback("red", BACKEND_UNREACHABLE_MESSAGE);
          return;
        }
        throw error;
      }

      analyzePayload = handleQuotaPayload(
        analyzeResponse,
        analyzePayload,
        {
        title: "Upgrade to continue analysis",
        message: "Your free AudioLinter quota is exhausted. Upgrade now to continue analyzing audio files.",
        }
      );

      if (analyzeResponse.status === 503) {
        setFeedback("red", resolveUploadErrorMessage(analyzePayload, "AudioLinter is temporarily unavailable. Please try again shortly."));
        return;
      }

      if (analyzeResponse.status === 400 || analyzeResponse.status === 406 || analyzeResponse.status === 422) {
        setFeedback("red", resolveUploadErrorMessage(analyzePayload, "The selected file could not be prepared for analysis."));
        return;
      }

      if (analyzeResponse.status === 401 || analyzeResponse.status === 403) {
        setFeedback("red", "Error: Your WordPress session is not authorized for audio analysis.");
        return;
      }

      if (!analyzeResponse.ok || !analyzePayload.task_id) {
        throw new Error(resolveUploadErrorMessage(analyzePayload, "The cloud analysis job could not be created."));
      }

      await notifyWordPressAboutPendingTask(analyzePayload.task_id, 'analyze', currentPostId);

      await saveResultToWordPress(
        { status: "processing" },
        fileUrl
      );

      // Upload finished; hand the bar to the cloud-poll phases. Remaining quota
      // is reflected in the usage chips (refreshed on completion below).
      editorProgress.show(50, "Upload complete. Queued in the cloud…");

      let finalResult;
      try {
        finalResult = await pollTaskUntilFinished(analyzePayload.task_id);
      } catch (error) {
        if (error instanceof AudioLinterQuotaExceededError) {
          quotaExceeded = true;
          return;
        }

        if (isTaskCancelledError(error)) {
          setFeedback("orange", buildCancelledMessage());
          return;
        }

        if (error instanceof Error && error.message === "BACKEND_UNREACHABLE") {
          setFeedback("red", BACKEND_UNREACHABLE_MESSAGE);
          return;
        }

        if (error instanceof Error && error.message === "POLL_TIMEOUT") {
          setFeedback(
            "red",
            "Analysis is taking longer than expected. The file may be very large or could not be processed cleanly."
          );
          return;
        }

        if (error instanceof Error && error.message === "BACKEND_ANALYSIS_FAILURE") {
          setFeedback("red", "The cloud analysis failed before a usable result was returned.");
          return;
        }

        throw error;
      }

      if (!finalResult || finalResult.status !== "success") {
        throw new Error(finalResult?.message || "Analysis did not return a valid result.");
      }

      if (!renderResultCard(finalResult, { caption: "Just analyzed", filename: lastAnalyzedFilename })) {
        const feedback = AudioLinterBuildAnalysisFeedback(finalResult);
        setFeedback(feedback.state, feedback.message);
      }

      // Save the exact original Python result so it matches the webhook payload
      await saveResultToWordPress(finalResult, null, { clearPending: true });
      await refreshUsageCards().catch(() => {});

      fileInput.value = "";
      setDropzoneFilename("");
      selectedMediaItem = null;
      analysisSucceeded = true;
    } catch (error) {
      if (error instanceof AudioLinterQuotaExceededError) {
        quotaExceeded = true;
        return;
      }

      // The user asked for this — report it as a completed action, not as a
      // failure they need to do something about.
      if (isTaskCancelledError(error)) {
        setFeedback("orange", buildCancelledMessage());
        return;
      }

      if (isBackendFetchError(error)) {
        setFeedback("red", BACKEND_UNREACHABLE_MESSAGE);
        return;
      }

      const message = error instanceof Error ? error.message : "Unknown error.";
      setFeedback("red", `Analysis failed: ${message}`);
    } finally {
      setLoading(false);
      // A cancellation is not a failure. Recording one stored status="error"
      // on the post, and the next background poll painted "Analysis failed or
      // was aborted" over the cancel confirmation — permanently, since the
      // status survives reloads.
      if (!analysisSucceeded && !quotaExceeded && !cancelRequested) {
        saveResultToWordPress({ status: "error" }, null, { clearPending: true }).catch(() => {});
      }
      if (cancelRequested) {
        refreshUsageCards().catch(() => {});
      }
      cancelRequested = false;
      cancelRefunded = false;
    }
  };


  const resumePendingAnalysis = async () => {
    if (!legalConsentGranted) {
      return;
    }

    const pendingTaskId = wrapperEl ? String(wrapperEl.dataset.pendingTask || "").trim() : "";
    const pendingAction = wrapperEl ? String(wrapperEl.dataset.pendingAction || "").trim() : "";

    if (!pendingTaskId || pendingAction !== "analyze") {
      return;
    }

    setLoading(true);
    setFeedback("orange", "Resuming cloud analysis...");

    let resumedSuccessfully = false;
    let quotaExceeded = false;
    try {
      const finalResult = await pollTaskUntilFinished(pendingTaskId);
      if (!finalResult || finalResult.status !== "success") {
        throw new Error(finalResult?.message || "Analysis did not return a valid result.");
      }

      if (!renderResultCard(finalResult, { caption: "Just analyzed", filename: lastAnalyzedFilename })) {
        const feedback = AudioLinterBuildAnalysisFeedback(finalResult);
        setFeedback(feedback.state, feedback.message);
      }
      await saveResultToWordPress(finalResult, null, { clearPending: true });
      await refreshUsageCards().catch(() => {});
      resumedSuccessfully = true;
    } catch (error) {
      if (error instanceof AudioLinterQuotaExceededError) {
        quotaExceeded = true;
        return;
      }

      const message = error instanceof Error ? error.message : "Unknown error.";
      setFeedback("red", `Analysis failed: ${message}`);
      await saveResultToWordPress({ status: "error" }, null, { clearPending: true }).catch(() => {});
    } finally {
      setLoading(false);
      if (wrapperEl) {
        wrapperEl.dataset.pendingTask = "";
        wrapperEl.dataset.pendingAction = "";
      }
      if (!resumedSuccessfully && !quotaExceeded) {
        fileInput.value = "";
        setDropzoneFilename("");
      }
    }
  };

  const postTargetSelect = document.querySelector("[data-audiolinter-post-target]");

  const readPostTarget = () =>
    postTargetSelect instanceof HTMLSelectElement ? postTargetSelect.value : "";

  // Changing the target changes what "passed" means, so the whole card has to
  // be re-rendered against the new numbers. Saving and reloading keeps the
  // server-rendered verdict and the live one in agreement by construction.
  if (postTargetSelect instanceof HTMLSelectElement) {
    postTargetSelect.addEventListener("change", async () => {
      postTargetSelect.disabled = true;
      try {
        await fetch(`${restBaseUrl}audiolinter/v1/post-target`, {
          method: "POST",
          headers: {
            "X-WP-Nonce": config.wpRestNonce || config.nonce || "",
            "Content-Type": "application/json",
          },
          body: JSON.stringify({
            post_id: currentPostId,
            target: postTargetSelect.value,
          }),
        });
        window.location.reload();
      } catch (error) {
        postTargetSelect.disabled = false;
      }
    });
  }

  // Inline cloud fix: trigger → poll → re-analyse → show repaired result + download.
  const runEditorFix = async () => {
    if (isFixRunning || Number(currentPostId || 0) <= 0) {
      return;
    }
    isFixRunning = true;
    setLoading(true);
    try {
      editorProgress.show(8, "Preparing cloud fix…");
      const response = await fetch(`${restBaseUrl}audiolinter/v1/trigger-fix`, {
        method: "POST",
        headers: {
          "X-WP-Nonce": config.wpRestNonce || config.nonce || "",
          "Content-Type": "application/json",
        },
        // Repair against whatever this post is set to, so the fix and the
        // verdict cannot disagree about which platform we are aiming at.
        body: JSON.stringify({
          post_id: currentPostId,
          target: readPostTarget(),
        }),
      });

      const payload = await parseJsonWithQuotaHandling(response, {
        title: "Upgrade to unlock audio fixing",
        message:
          "Your quota is exhausted. Upgrade now to continue with cloud fixing.",
      });
      const responseData =
        payload && typeof payload === "object" && payload.data
          ? payload.data
          : payload;
      if (
        !response.ok ||
        !payload ||
        !payload.success ||
        !responseData ||
        !responseData.task_id
      ) {
        throw new Error(
          (responseData && responseData.message) ||
            (payload && payload.message) ||
            "The fix job could not be started."
        );
      }

      await notifyWordPressAboutPendingTask(
        responseData.task_id,
        "fix",
        currentPostId
      );
      editorProgress.show(40, "Repairing loudness…");
      const fixResult = await pollTaskUntilFinished(responseData.task_id);
      if (
        !fixResult ||
        fixResult.status !== "success" ||
        !fixResult.fixed_file
      ) {
        throw new Error(
          (fixResult && fixResult.message) ||
            "The fix did not return a valid result."
        );
      }

      currentFixedFile = fixResult.fixed_file;
      currentFixedFilename = fixResult.fixed_filename || "";
      fixedInserted = false;
      fixedInsertedNote = "";
      fixedInsertError = "";
      fixedSavedToLibrary = false;
      // Persist the artifact right away so Download/Insert survive a reload
      // even if the re-analysis below is interrupted (setFixArtifact merges,
      // so the "reanalyzing" status update keeps fixed_file).
      await saveResultToWordPress(null, null, { fixResult }).catch(() => {});
      if (!fixUnlimited && fixRemaining > 0) {
        fixRemaining -= 1;
        applyStatChip(
          "fix",
          { remaining: fixRemaining, limit: fixLimit },
          "Fixes"
        );
      }

      // Re-analyse the repaired file so the card shows the improved metrics.
      editorProgress.show(72, "Re-analysing repaired file…");
      let repairedRendered = false;
      try {
        const reanalyzeResult = await uploadApiClient.startFixedReanalysis({
          postId: currentPostId,
        });
        const reResponse = reanalyzeResult.response;
        const rePayload = reanalyzeResult.payload || {};
        // The repair already succeeded; re-analysis only refreshes the metrics.
        // If it can't run (quota exhausted or an error), fall through and still
        // surface the download on the existing metrics — no upsell here, since
        // showing the repaired file is the right outcome.
        if (reResponse && reResponse.ok && rePayload.task_id) {
          await notifyWordPressAboutPendingTask(
            rePayload.task_id,
            "analyze",
            currentPostId
          );
          const finalResult = await pollTaskUntilFinished(rePayload.task_id);
          if (finalResult && finalResult.status === "success") {
            await saveResultToWordPress(finalResult, null, {
              clearPending: true,
            });
            lastRenderKey = "";
            renderResultCard(finalResult, {
              caption: "Repaired",
              filename: currentFixedFilename || lastAnalyzedFilename,
            });
            repairedRendered = true;
          }
        }
      } catch (_reError) {
        // Re-analysis failed — fall through and still surface the download.
      }

      if (!repairedRendered) {
        // Starting the re-analysis flipped the stored fix status to
        // "reanalyzing", and only a successful save flipped it back. Every
        // failure path above is swallowed on purpose, so the post was left
        // claiming a re-analysis was running forever — the status survives a
        // reload and there is no second attempt to clear it.
        await clearReanalyzingStatus();
      }

      if (!repairedRendered && lastRenderedMetrics) {
        lastRenderKey = "";
        renderResultCard(lastRenderedMetrics, {
          caption: "Repaired",
          filename: currentFixedFilename || lastAnalyzedFilename,
        });
      }

      refreshUsageCards().catch(() => {});
    } catch (error) {
      if (
        AudioLinterQuotaExceededError &&
        error instanceof AudioLinterQuotaExceededError
      ) {
        return;
      }

      if (isTaskCancelledError(error)) {
        setFeedback("orange", buildCancelledMessage());
        return;
      }

      setFeedback(
        "red",
        (error && error.message) || "The audio fix could not be completed."
      );
    } finally {
      isFixRunning = false;
      setLoading(false);
      if (cancelRequested) {
        refreshUsageCards().catch(() => {});
      }
      cancelRequested = false;
      cancelRefunded = false;
    }
  };

  // Insert the repaired file into the post: sideload into the Media Library, then
  // drop a core/audio block at the cursor (block editor). Returns false when no
  // block editor is present so the caller can fall back to a Media Library note.
  const insertAudioBlock = (attachmentId, url) => {
    try {
      const wpGlobal = window.wp;
      if (
        wpGlobal &&
        wpGlobal.blocks &&
        typeof wpGlobal.blocks.createBlock === "function" &&
        wpGlobal.data &&
        typeof wpGlobal.data.dispatch === "function"
      ) {
        const blockEditor = wpGlobal.data.dispatch("core/block-editor");
        if (blockEditor && typeof blockEditor.insertBlocks === "function") {
          blockEditor.insertBlocks(
            wpGlobal.blocks.createBlock("core/audio", {
              id: attachmentId,
              src: url,
            })
          );
          return true;
        }
      }
    } catch (_error) {
      // Fall through to the Media Library fallback below.
    }
    return false;
  };

  // Sideload the repaired file into the Media Library via the plugin REST
  // route; shared by "Insert into post" and "Add to Media Library".
  const sideloadFixedIntoLibrary = async () => {
    const response = await fetch(
      `${restBaseUrl}audiolinter/v1/fixes/insert-into-media`,
      {
        method: "POST",
        headers: {
          "X-WP-Nonce": config.wpRestNonce || config.nonce || "",
          "Content-Type": "application/json",
        },
        body: JSON.stringify({
          post_id: currentPostId,
          file_path: currentFixedFile,
        }),
      }
    );
    const payload = await parseJsonSafely(response);
    const data =
      payload && typeof payload === "object" && payload.data
        ? payload.data
        : payload;
    if (
      !response.ok ||
      !payload ||
      !payload.success ||
      !data ||
      !data.attachment_id
    ) {
      throw new Error(
        (data && data.message) ||
          (payload && payload.message) ||
          "The repaired file could not be added to the media library."
      );
    }
    return data;
  };

  const rerenderRepairedCard = () => {
    lastRenderKey = "";
    if (lastRenderedMetrics) {
      renderResultCard(lastRenderedMetrics, {
        caption: "Repaired",
        filename: currentFixedFilename || lastAnalyzedFilename,
      });
    }
  };

  const runInsertFixedIntoPost = async () => {
    if (!currentFixedFile || fixedInserted) {
      return;
    }
    fixedInsertError = "";
    const clicked = feedbackEl.querySelector("[data-al-insert]");
    if (clicked) {
      clicked.disabled = true;
      clicked.textContent = "Inserting…";
    }
    try {
      const data = await sideloadFixedIntoLibrary();
      const insertedAsBlock = insertAudioBlock(
        Number(data.attachment_id),
        String(data.url || "")
      );
      fixedInserted = true;
      fixedSavedToLibrary = true;
      fixedInsertedNote = insertedAsBlock
        ? "Added to this post."
        : "Added to your Media Library — insert it from there.";
    } catch (error) {
      fixedInsertError =
        (error && error.message) ||
        "The repaired file could not be added to the post.";
    } finally {
      rerenderRepairedCard();
    }
  };

  const runSaveFixedToLibrary = async () => {
    if (!currentFixedFile || fixedSavedToLibrary) {
      return;
    }
    fixedInsertError = "";
    const clicked = feedbackEl.querySelector("[data-al-save-media]");
    if (clicked) {
      clicked.disabled = true;
      clicked.textContent = "Saving…";
    }
    try {
      await sideloadFixedIntoLibrary();
      fixedSavedToLibrary = true;
    } catch (error) {
      fixedInsertError =
        (error && error.message) ||
        "The repaired file could not be added to the media library.";
    } finally {
      rerenderRepairedCard();
    }
  };

  // Delegated actions for the JS-rendered result card (fix + download + insert).
  feedbackEl.addEventListener("click", (event) => {
    const fixButton = event.target.closest("[data-al-fix]");
    if (fixButton) {
      event.preventDefault();
      void runEditorFix();
      return;
    }
    const insertButton = event.target.closest("[data-al-insert]");
    if (insertButton) {
      event.preventDefault();
      void runInsertFixedIntoPost();
      return;
    }
    const saveMediaButton = event.target.closest("[data-al-save-media]");
    if (saveMediaButton) {
      event.preventDefault();
      void runSaveFixedToLibrary();
      return;
    }
    const downloadButton = event.target.closest("[data-al-download]");
    if (downloadButton) {
      event.preventDefault();
      const url = buildFixedDownloadUrl(currentFixedFile);
      if (url) {
        // A dedicated <a download> is more robust than navigating the editor
        // tab: it honours the endpoint's attachment filename and never leaves
        // the page even if the response were served inline.
        const link = document.createElement("a");
        link.href = url;
        link.rel = "noopener";
        document.body.appendChild(link);
        link.click();
        link.remove();
      }
    }
  });

  fileInput.addEventListener("change", () => {
    if (!legalConsentGranted) {
      setFeedback("red", buildConsentMessage());
      fileInput.value = "";
      setDropzoneFilename("");
      return;
    }

    if (isProcessing) {
      return;
    }

    selectedMediaItem = null;
    resetFeedbackForReanalyze();

    const hasFile = fileInput.files && fileInput.files.length > 0;
    setDropzoneFilename(hasFile ? fileInput.files[0].name : "");

    if (autoAnalyzeEnabled && hasFile) {
      void startAnalysis();
    }
  });

  uploadButton.addEventListener("click", (event) => {
    event.preventDefault();

    if (!legalConsentGranted) {
      setFeedback("red", buildConsentMessage());
      return;
    }

    void startAnalysis();
  });

  mediaButton.addEventListener("click", (event) => {
    event.preventDefault();

    if (!legalConsentGranted) {
      setFeedback("red", buildConsentMessage());
      return;
    }

    if (isProcessing || isStatusLocked || !window.wp || !wp.media) {
      return;
    }

    const mediaFrame = wp.media({
      title: "Choose audio from the media library",
      library: {
        type: ["audio"],
      },
      button: {
        text: "Use this audio file",
      },
      multiple: false,
    });

    mediaFrame.on("select", () => {
      const selection = mediaFrame.state().get("selection").first();
      if (!selection) {
        return;
      }

      const attachment = selection.toJSON();
      selectedMediaItem = {
        id: Number(attachment.id || 0),
        url: String(attachment.url || "").trim(),
        filename: String(
          attachment.filename ||
          attachment.title ||
          attachment.name ||
          "media-library-audio"
        ).trim(),
        fileSizeBytes: Number(attachment.filesizeInBytes || attachment.filesize || 0),
        mimeType: String(attachment.mime || "").trim(),
      };

      if (
        !selectedMediaItem.url ||
        !selectedMediaItem.filename ||
        selectedMediaItem.fileSizeBytes <= 0 ||
        !selectedMediaItem.mimeType
      ) {
        selectedMediaItem = null;
        setFeedback(
          "red",
          "The selected media item does not expose the required audio metadata."
        );
        return;
      }

      // The media picker lists every audio attachment, including formats the
      // analysis does not accept (OGG, FLAC, …). Rejecting them here names the
      // problem at the moment of choosing; letting them through meant a full
      // upload first and then a bare "unsupported file format".
      if (!isSupportedAudioFilename(selectedMediaItem.filename)) {
        selectedMediaItem = null;
        setFeedback(
          "red",
          `This format is not supported. Please choose a ${SUPPORTED_AUDIO_EXTENSIONS.join(", ")} file.`
        );
        return;
      }

      fileInput.value = "";
      setDropzoneFilename(selectedMediaItem.filename);
      resetFeedbackForReanalyze();
      setFeedback(
        "green",
        // The filename comes from the Media Library, i.e. from whoever uploaded
        // it — escape it even though the surrounding string is our own markup.
        `Selected from media library: <strong>${escapeHtml(selectedMediaItem.filename)}</strong><br><small>${escapeHtml(AudioLinterFormatBytes(selectedMediaItem.fileSizeBytes))}</small>`,
        { isHtml: true }
      );

      if (autoAnalyzeEnabled) {
        void startAnalysis();
      }
    });

    mediaFrame.open();
  });

  const updateUIState = () => {
    if (!window.wp || !wp.data) {
      return;
    }

    const editor = wp.data.select("core/editor");
    if (!editor) {
      return;
    }

    const currentStatus = editor.getEditedPostAttribute("status");
    const isSaving = editor.isSavingPost();

    if (currentStatus === "auto-draft" || isSaving === true) {
      lockAnalysisUi(
        "⚠️ Please save this post as a draft first before starting the audio analysis."
      );
      return;
    }

    if (!legalConsentGranted) {
      lockAnalysisUi(buildConsentMessage());
      return;
    }

    const editorPostId = Number(editor.getCurrentPostId() || 0);
    if (editorPostId > 0) {
      currentPostId = editorPostId;
      config.postId = editorPostId;
    }

    unlockAnalysisUi();
  };

  resumePendingAnalysis().catch(() => {});

  updateUIState();
  if (window.wp && wp.data && typeof wp.data.subscribe === "function") {
    wp.data.subscribe(updateUIState);
  }

  window.setInterval(() => {
    refreshEditorStatus();
  }, 5000);
})();
