(function () {
  const audiolinterData = window.audiolinterData || window.audiolinterConfig || {};
  const config = audiolinterData;
  const restBaseUrl = (config.wpRestBaseUrl || "/wp-json/").replace(/\/?$/, "/");
  const POLL_INTERVAL_MS = 3000;
  const MAX_POLL_ATTEMPTS = 60;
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
  const renderScreen = (metrics, targetRange, drawNotes = false) => {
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
      labels,
      { draw: drawNotes }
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

  if (
    !fileInput ||
    !uploadButton ||
    !mediaButton ||
    !feedbackEl ||
    !spinnerEl ||
    !window.AudioLinterEditorState
  ) {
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

  // ----- Fix availability, read once from the metabox root data-* ----------
  const metaBoxRoot = document.querySelector(".audiolinter-meta-box");
  const readRootFlag = (name) =>
    metaBoxRoot ? metaBoxRoot.getAttribute(name) === "1" : false;
  const editorTier = String(
    (metaBoxRoot && metaBoxRoot.getAttribute("data-tier")) || "free"
  ).toLowerCase();
  const fixLimit = metaBoxRoot
    ? Number(metaBoxRoot.getAttribute("data-fix-limit")) || 0
    : 0;
  const fixUnlimited = readRootFlag("data-fix-unlimited");
  const fixTierAllowsFix =
    (editorTier === "pro" || editorTier === "enterprise") &&
    (fixUnlimited || fixLimit > 0);
  const checkoutUrl = String(config.checkoutUrl || "").trim();

  // Everything the panel and its flows change while the editor is open, in
  // one object: editor/editor-state.js.
  const editorState = window.AudioLinterEditorState.createEditorState({
    postId: config.postId,
    analyzedFilename: config.analyzedFilename,
    fixRemaining: metaBoxRoot ? metaBoxRoot.getAttribute("data-fix-remaining") : 0,
    hasUploadSession: readRootFlag("data-has-upload-session"),
    // The persisted fix artifact, so Download/Insert survive a reload.
    fixedFile: wrapperEl ? wrapperEl.dataset.fixedFile : "",
    fixedFilename: wrapperEl ? wrapperEl.dataset.fixedFilename : "",
  });
  // How long a message the user just caused (a cancellation) stays up.
  const FEEDBACK_HOLD_MS = 10000;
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
    editorState.isProcessing = isLoading;
    uploadButton.disabled = isLoading;
    fileInput.disabled = isLoading;
    mediaButton.disabled = isLoading;
    spinnerEl.classList.toggle("is-hidden", !isLoading);
  };

  // editorState.lastRenderKey is the cache key of whatever is painted into
  // #audiolinter-feedback. The text renderer (setFeedback) and the result card
  // share it so polls that resolve to the same content skip the DOM write —
  // rewriting innerHTML on every tick caused a visible "refresh flash". The
  // live progress bar patches nodes in place (see editorProgress) and sets the
  // key so the next text/card render always repaints.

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
    if (nextKey === editorState.lastRenderKey) {
      // Identical to what is already on screen — skip the DOM write (no flash).
      return;
    }
    editorState.lastRenderKey = nextKey;

    feedbackEl.className = "audiolinter-feedback";
    if (state) {
      feedbackEl.classList.add(`state-${state}`);
    }
    feedbackEl.innerHTML = html;
  };

  // Result-card HTML (chips, actions) and the repaint identity: editor/result-card.js.
  const resultCard = window.AudioLinterResultCard;
  const metricsIdentity = resultCard.metricsIdentity;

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

  const buildResultActionsHtml = (evaluation) =>
    resultCard.buildActionsHtml(evaluation, {
      fixedFile: editorState.fixedFile,
      fixedInserted: editorState.fixedInserted,
      fixedInsertedNote: editorState.fixedInsertedNote,
      fixedSavedToLibrary: editorState.fixedSavedToLibrary,
      fixedInsertError: editorState.fixedInsertError,
      tierAllowsFix: fixTierAllowsFix,
      checkoutUrl,
      settingsUrl,
      hasUploadSession: editorState.hasUploadSession,
      fixUnlimited,
      fixRemaining: editorState.fixRemaining,
    });

  // ----- U1: structured result card (status pill + 2x2 metric chips + line) --
  const evaluateMetrics = window.AudioLinterEvaluateAnalysisMetrics;
  const formatPeak = window.AudioLinterFormatPeakDbtp;
  const AudioLinterStatusPillLabel =
    window.AudioLinterStatusPillLabel || ((state) => (state === "green" ? "Within range" : "Needs attention"));

  const buildMetricChip = resultCard.buildMetricChip;

  // Renders the finished/previous analysis as a compact card. Caches on the
  // resolved data so the 5s background refresh never re-paints identical state.
  // `options.drawNotes` is only for a result that has just arrived (analysis or
  // repair): the screen then pencils its notes in instead of showing them.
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

    editorState.lastRenderedMetrics = metrics;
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
    if (nextKey === editorState.lastRenderKey) {
      return true;
    }
    editorState.lastRenderKey = nextKey;

    const chips =
      buildMetricChip("LUFS", evaluation.lufs.toFixed(1), lufsBad) +
      buildMetricChip(
        "True Peak",
        `${formatPeak(evaluation.peakDbfs, evaluation.targets.targetPeakMax)} dBTP`,
        peakBad
      ) +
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
    renderScreen(
      metrics,
      {
        min: evaluation.targets.targetLufsMin,
        max: evaluation.targets.targetLufsMax,
      },
      Boolean(options.drawNotes)
    );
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
        editorState.lastRenderKey = "progress";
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
    editorState.isStatusLocked = true;
    editorState.isSaveLock = !message;
    uploadButton.disabled = true;
    fileInput.disabled = true;
    mediaButton.disabled = true;
    // A save can happen while an analysis runs; its spinner stays.
    if (!editorState.isProcessing) {
      spinnerEl.classList.add("is-hidden");
    }
    if (message) {
      setFeedback("red", message);
      editorState.lockMessageVisible = true;
    }
  };

  const unlockAnalysisUi = () => {
    editorState.isStatusLocked = false;
    editorState.isSaveLock = false;
    if (!editorState.isProcessing) {
      uploadButton.disabled = false;
      fileInput.disabled = false;
      mediaButton.disabled = false;
      spinnerEl.classList.add("is-hidden");
    }
    if (editorState.lockMessageVisible) {
      setFeedback(null, "");
      editorState.lockMessageVisible = false;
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
    !upsellManager ||
    !window.AudioLinterAnalysisMessages ||
    !window.AudioLinterEditorApi ||
    !window.AudioLinterAnalysisFlow ||
    !window.AudioLinterFixFlow
  ) {
    return;
  }

  // What the panel says and the selection checks: editor/analysis-messages.js.
  // Calls to the plugin's REST routes: editor/editor-api.js.
  const messages = window.AudioLinterAnalysisMessages;
  const { BACKEND_UNREACHABLE_MESSAGE, isBackendFetchError } = messages;
  const editorApi = window.AudioLinterEditorApi.createEditorApi({
    restBaseUrl,
    restNonce: config.wpRestNonce || config.nonce || "",
    saveNonce: config.nonce,
    ajaxUrl: typeof ajaxurl === "undefined" ? "" : ajaxurl,
    pendingTaskNonce: audiolinterData.pendingTaskNonce || "",
    fetch: (...args) => window.fetch(...args),
    parseJson: parseJsonSafely,
    buildRoute: window.AudioLinterBuildRestRoute,
  });

  const uploadMaxFileSizeBytes = Number(config.uploadMaxFileSizeBytes || 0);

  // Plan/quota cards and stat chips: usage-view.js.
  const usageView = window.AudioLinterUsageView;

  const refreshUsageCards = async () => {
    const snapshot = await editorApi.fetchUsage();
    if (snapshot) {
      usageView.updateCards(snapshot);
      usageView.updateStatChips(snapshot);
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

  // options: { clearPending, fixResult }
  const saveResultToWordPress = (data, fileUrl = null, options = {}) =>
    editorApi.saveResult({ postId: config.postId, data, fileUrl, ...options });

  const uploadApiClient = new AudioLinterUploadApiClient({
    restBaseUrl: (config.wpRestBaseUrl || "/wp-json/").replace(/\/?$/, "/"),
    nonce: config.wpRestNonce || config.nonce || "",
  });

  const uploadAudioViaStorage = async (file) => {
    const uploader = new AudioLinterMultipartUploader({
      apiClient: uploadApiClient,
      maxParallelUploads: 4,
      shouldCancel: () => editorState.cancelRequested,
      onProgress: ({ percent }) => {
        // Upload occupies the first half of the continuous bar (0-50%); the
        // cloud poll phases fill the remainder.
        const namePart = editorState.lastAnalyzedFilename ? ` ${editorState.lastAnalyzedFilename}` : " audio";
        editorProgress.show(
          (Number(percent) || 0) * 0.5,
          `Uploading${namePart} … ${Math.round(percent)}%`
        );
      },
    });

    // Held so Cancel can abort the request that is in flight right now.
    editorState.activeUploader = uploader;
    let uploadResult;
    try {
      uploadResult = await uploader.uploadFile({
        file,
        postId: editorState.postId,
      });
    } finally {
      editorState.activeUploader = null;
    }

    return uploadApiClient.startUploadAnalysis({
      postId: editorState.postId,
      uploadSessionId: uploadResult.uploadSessionId,
    });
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
      postId: editorState.postId,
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
      postId: editorState.postId,
      uploadSessionId: importResult.payload.upload_session_id,
    });
  };

  const resolveUploadErrorMessage = (payload, fallbackMessage) =>
    messages.uploadErrorMessage(
      AudioLinterResolveApiError(payload, fallbackMessage),
      fallbackMessage,
      AudioLinterFormatBytes(uploadMaxFileSizeBytes)
    );

  const notifyWordPressAboutPendingTask = (taskId, actionType, postId = 0) =>
    editorApi.notifyPendingTask({ taskId, actionType, postId });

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
    editorState.cancelRequested ||
    (AudioLinterTaskCancelledError && error instanceof AudioLinterTaskCancelledError);

  // The message says whether the unit came back; it stays up past the next poll.
  const buildCancelledMessage = () => {
    editorState.holdFeedbackUntil = Date.now() + FEEDBACK_HOLD_MS;
    return messages.cancelledMessage(editorState.cancelRefunded);
  };

  const requestCancel = async (button) => {
    if (!editorState.isProcessing || editorState.cancelRequested) {
      return;
    }

    editorState.cancelRequested = true;
    editorTaskMonitor.requestCancel();
    if (editorState.activeUploader) {
      editorState.activeUploader.abortActiveRequests();
    }

    if (button) {
      button.disabled = true;
      button.textContent = "Cancelling…";
    }

    try {
      // The client already unwraps WordPress's {success, data} envelope, so the
      // refund flag sits at the top level.
      const { payload } = await uploadApiClient.cancelTask({
        postId: editorState.postId,
      });
      // No pending task recorded means the job never reached the cloud — the
      // upload is being stopped locally and there is nothing to refund.
      editorState.cancelRefunded = Boolean(payload?.refunded);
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

  const fetchBulkStatusForCurrentPost = () => editorApi.fetchPostStatus(editorState.postId);

  const hasPendingSelection = () =>
    Boolean(editorState.selectedMediaItem || (fileInput.files && fileInput.files[0]));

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
    if (editorState.isProcessing || hasPendingSelection() || Date.now() < editorState.holdFeedbackUntil) {
      return;
    }

    if (data.status === "processing") {
      if (!editorState.isProcessing) {
        setFeedback("orange", "Analysis is still running in the cloud...");
      }
      return;
    }

    if (data.status === "error") {
      if (!editorState.isProcessing) {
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
      Boolean(editorState.lastRenderedMetrics) &&
      identity !== "" &&
      identity === metricsIdentity(editorState.lastRenderedMetrics);

    if (
      !alreadyOnScreen &&
      !renderResultCard(data, {
        caption: "Previous result",
        filename: editorState.lastAnalyzedFilename,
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
    if (Number(editorState.postId || 0) <= 0 || editorState.isProcessing) {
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
        await editorApi.savePostTarget({
          postId: editorState.postId,
          target: postTargetSelect.value,
        });
        window.location.reload();
      } catch (error) {
        postTargetSelect.disabled = false;
      }
    });
  }

  // Drop a core/audio block for the repaired file at the cursor. Returns false
  // without a block editor, so the fix flow points to the Media Library instead.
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

  // ----- Analysis and fix runs: editor/analysis-flow.js, editor/fix-flow.js --
  const panelUi = {
    setFeedback,
    setLoading,
    showProgress: (percent, label) => editorProgress.show(percent, label),
    renderResultCard,
    // A fresh result; the plain-text feedback stands in if the card cannot render.
    showResult: (metrics, options) => {
      if (!renderResultCard(metrics, options)) {
        const feedback = AudioLinterBuildAnalysisFeedback(metrics);
        setFeedback(feedback.state, feedback.message);
      }
    },
    clearFileSelection: () => {
      fileInput.value = "";
      setDropzoneFilename("");
    },
    markButtonBusy: (selector, label) => {
      const button = feedbackEl.querySelector(selector);
      if (button) {
        button.disabled = true;
        button.textContent = label;
      }
    },
  };

  const runDeps = {
    state: editorState,
    ui: panelUi,
    save: saveResultToWordPress,
    notifyPendingTask: notifyWordPressAboutPendingTask,
    pollTask: pollTaskUntilFinished,
    refreshUsage: refreshUsageCards,
    isTaskCancelled: isTaskCancelledError,
    cancelledMessage: buildCancelledMessage,
    QuotaExceededError: AudioLinterQuotaExceededError,
  };

  const analysisFlow = window.AudioLinterAnalysisFlow.createAnalysisFlow({
    ...runDeps,
    readFileInput: () => ({
      file: fileInput.files && fileInput.files[0],
      value: fileInput.value,
    }),
    uploadFile: uploadAudioViaStorage,
    importMedia: importMediaAndStartAnalysis,
    handleQuotaPayload,
    resolveUploadError: resolveUploadErrorMessage,
    messages,
    maxUploadBytes: uploadMaxFileSizeBytes,
    maxUploadLabel: AudioLinterFormatBytes(uploadMaxFileSizeBytes),
    consentGranted: legalConsentGranted,
    // A job recorded on the post, rendered into the panel by the server.
    pendingTask: {
      read: () => ({
        taskId: wrapperEl ? String(wrapperEl.dataset.pendingTask || "").trim() : "",
        action: wrapperEl ? String(wrapperEl.dataset.pendingAction || "").trim() : "",
      }),
      clear: () => {
        if (wrapperEl) {
          wrapperEl.dataset.pendingTask = "";
          wrapperEl.dataset.pendingAction = "";
        }
      },
    },
  });

  const fixFlow = window.AudioLinterFixFlow.createFixFlow({
    ...runDeps,
    api: editorApi,
    parseFixStart: (response) =>
      parseJsonWithQuotaHandling(response, {
        title: "Upgrade to unlock audio fixing",
        message: "Your quota is exhausted. Upgrade now to continue with cloud fixing.",
      }),
    startReanalysis: (args) => uploadApiClient.startFixedReanalysis(args),
    readTarget: readPostTarget,
    showFixesLeft: (remaining) =>
      usageView.applyStatChip("fix", { remaining, limit: fixLimit }, "Fixes"),
    fixUnlimited,
    insertAudioBlock,
  });

  // Delegated actions for the JS-rendered result card (fix + download + insert).
  feedbackEl.addEventListener("click", (event) => {
    const fixButton = event.target.closest("[data-al-fix]");
    if (fixButton) {
      event.preventDefault();
      void fixFlow.run();
      return;
    }
    const insertButton = event.target.closest("[data-al-insert]");
    if (insertButton) {
      event.preventDefault();
      void fixFlow.insertIntoPost();
      return;
    }
    const saveMediaButton = event.target.closest("[data-al-save-media]");
    if (saveMediaButton) {
      event.preventDefault();
      void fixFlow.saveToLibrary();
      return;
    }
    const downloadButton = event.target.closest("[data-al-download]");
    if (downloadButton) {
      event.preventDefault();
      const url = buildFixedDownloadUrl(editorState.fixedFile);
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

    if (editorState.isProcessing) {
      return;
    }

    editorState.selectedMediaItem = null;
    resetFeedbackForReanalyze();

    const hasFile = fileInput.files && fileInput.files.length > 0;
    setDropzoneFilename(hasFile ? fileInput.files[0].name : "");

    if (autoAnalyzeEnabled && hasFile) {
      void analysisFlow.start();
    }
  });

  uploadButton.addEventListener("click", (event) => {
    event.preventDefault();

    if (!legalConsentGranted) {
      setFeedback("red", buildConsentMessage());
      return;
    }

    void analysisFlow.start();
  });

  mediaButton.addEventListener("click", (event) => {
    event.preventDefault();

    if (!legalConsentGranted) {
      setFeedback("red", buildConsentMessage());
      return;
    }

    if (editorState.isProcessing || editorState.isStatusLocked || !window.wp || !wp.media) {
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

      // Missing metadata or a format the analysis does not take is refused
      // here, at the moment of choosing, not after a full upload.
      const picked = messages.mediaItemFromAttachment(selection.toJSON());
      if (!picked.item) {
        editorState.selectedMediaItem = null;
        setFeedback("red", picked.error);
        return;
      }
      editorState.selectedMediaItem = picked.item;

      fileInput.value = "";
      setDropzoneFilename(editorState.selectedMediaItem.filename);
      resetFeedbackForReanalyze();
      setFeedback(
        "green",
        // The filename comes from the Media Library, i.e. from whoever uploaded
        // it — escape it even though the surrounding string is our own markup.
        `Selected from media library: <strong>${escapeHtml(editorState.selectedMediaItem.filename)}</strong><br><small>${escapeHtml(AudioLinterFormatBytes(editorState.selectedMediaItem.fileSizeBytes))}</small>`,
        { isHtml: true }
      );

      if (autoAnalyzeEnabled) {
        void analysisFlow.start();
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

    const decision = window.AudioLinterEditorLock.decide({
      status: editor.getEditedPostAttribute("status"),
      // Autosaves change neither status nor post id; locking for them only
      // made the buttons flicker every minute.
      isSaving: editor.isSavingPost() === true && editor.isAutosavingPost() !== true,
      consent: legalConsentGranted,
    });

    if (decision.disabled) {
      if (decision.reason === "consent") {
        lockAnalysisUi(buildConsentMessage());
      } else if (decision.reason === "draft") {
        lockAnalysisUi(
          "⚠️ Please save this post as a draft first before starting the audio analysis."
        );
      } else if (!editorState.isStatusLocked) {
        // Saving: controls off for the moment, the panel keeps its content.
        lockAnalysisUi(null);
      }
      return;
    }

    const editorPostId = Number(editor.getCurrentPostId() || 0);
    if (editorPostId > 0) {
      editorState.postId = editorPostId;
      config.postId = editorPostId;
    }

    unlockAnalysisUi();
  };

  analysisFlow.resume().catch(() => {});

  updateUIState();
  if (window.wp && wp.data && typeof wp.data.subscribe === "function") {
    wp.data.subscribe(updateUIState);
  }

  window.setInterval(() => {
    refreshEditorStatus();
  }, 5000);
})();
