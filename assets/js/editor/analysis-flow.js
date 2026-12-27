/**
 * The editor's analysis run: upload (or media import) → cloud job → result,
 * and resuming a job that was still running when the editor was reloaded.
 * The DOM, REST calls and rendering come in as dependencies, so the
 * branches (cancel, quota, unreachable backend, refused start) can be tested
 * without WordPress.
 */
(function (root) {
  "use strict";

  const stateApi =
    typeof module !== "undefined" && module.exports
      ? require("./editor-state.js")
      : root.AudioLinterEditorState;

  const DRAFT_FIRST_MESSAGE =
    "⚠️ Please save this post as a draft first before starting the audio analysis.";
  const NOTHING_SELECTED_MESSAGE =
    "Please choose an audio file or pick one from the media library first.";
  const FRESH_RESULT = { caption: "Just analyzed", drawNotes: true };

  const errorText = (error) => (error instanceof Error ? error.message : "Unknown error.");

  /**
   * @param {object} deps
   * @param {object} deps.state            editor/editor-state.js object
   * @param {object} deps.ui               { setFeedback(tone, text), setLoading(bool),
   *                                         showProgress(percent, label),
   *                                         showResult(metrics, options), clearFileSelection() }
   * @param {Function} deps.readFileInput  () => { file, value } of the file input
   * @param {Function} deps.uploadFile     File → { response, payload } of the analysis start
   * @param {Function} deps.importMedia    media item → { response, payload }
   * @param {Function} deps.save           (data, fileUrl, options) → Promise
   * @param {Function} deps.notifyPendingTask (taskId, actionType, postId)
   * @param {Function} deps.pollTask       taskId → final task result
   * @param {Function} deps.refreshUsage   () → Promise
   * @param {Function} deps.handleQuotaPayload (response, payload, options) → payload;
   *                                         throws QuotaExceededError
   * @param {Function} deps.resolveUploadError (payload, fallback) → text
   * @param {Function} deps.isTaskCancelled error → boolean
   * @param {Function} deps.cancelledMessage () → text (and holds it on screen)
   * @param {Function} deps.QuotaExceededError
   * @param {object} deps.messages         editor/analysis-messages.js
   * @param {number} deps.maxUploadBytes
   * @param {string} deps.maxUploadLabel
   * @param {boolean} deps.consentGranted
   * @param {object} deps.pendingTask      { read() → { taskId, action }, clear() }
   */
  function createAnalysisFlow(deps) {
    const { state, ui, messages } = deps;
    const { BACKEND_UNREACHABLE_MESSAGE, isBackendFetchError } = messages;

    // Says why nothing starts, or null when the run can go ahead.
    function refuseStart(file, mediaItem) {
      if (!file && !mediaItem) {
        // Says what is actually wrong. "Unsupported file format" sent people
        // looking for a problem with their audio when nothing was selected.
        return NOTHING_SELECTED_MESSAGE;
      }
      return messages.oversizeMessage({
        file,
        mediaItem,
        maxBytes: deps.maxUploadBytes,
        maxLabel: deps.maxUploadLabel,
      });
    }

    // Upload or import, then ask for the cloud job. Returns its task id, or
    // null when the panel already says why there is none.
    async function startCloudJob(file, mediaItem, fileUrl) {
      let started;
      try {
        started = file ? await deps.uploadFile(file) : await deps.importMedia(mediaItem);
      } catch (error) {
        if (isBackendFetchError(error)) {
          ui.setFeedback("red", BACKEND_UNREACHABLE_MESSAGE);
          return null;
        }
        throw error;
      }

      const { response } = started;
      const payload = deps.handleQuotaPayload(response, started.payload, {
        title: "Upgrade to continue analysis",
        message:
          "Your free AudioLinter quota is exhausted. Upgrade now to continue analyzing audio files.",
      });

      const refusal = messages.analysisStartFailure(response.status, (fallback) =>
        deps.resolveUploadError(payload, fallback)
      );
      if (refusal) {
        ui.setFeedback("red", refusal);
        return null;
      }
      if (!response.ok || !payload.task_id) {
        throw new Error(
          deps.resolveUploadError(payload, "The cloud analysis job could not be created.")
        );
      }

      await deps.notifyPendingTask(payload.task_id, "analyze", state.postId);
      await deps.save({ status: "processing" }, fileUrl);
      return payload.task_id;
    }

    // Wait for the job. Returns the result, or null when the panel already
    // says why there is none (cancelled, timed out, failed in the cloud).
    async function awaitResult(taskId) {
      try {
        return await deps.pollTask(taskId);
      } catch (error) {
        if (error instanceof deps.QuotaExceededError || deps.isTaskCancelled(error)) {
          throw error;
        }
        const failure = messages.pollFailureMessage(error);
        if (failure) {
          ui.setFeedback("red", failure);
          return null;
        }
        throw error;
      }
    }

    async function showAndStore(finalResult) {
      if (!finalResult || finalResult.status !== "success") {
        throw new Error(finalResult?.message || "Analysis did not return a valid result.");
      }
      ui.showResult(finalResult, { ...FRESH_RESULT, filename: state.lastAnalyzedFilename });
      // The exact backend result, so it matches what the webhook stores.
      await deps.save(finalResult, null, { clearPending: true });
      await deps.refreshUsage().catch(() => {});
    }

    async function start() {
      if (state.isProcessing || (state.isStatusLocked && state.isSaveLock)) {
        return;
      }
      if (state.isStatusLocked || Number(state.postId || 0) <= 0) {
        ui.setFeedback("red", DRAFT_FIRST_MESSAGE);
        state.lockMessageVisible = true;
        return;
      }

      const input = deps.readFileInput();
      const file = input.file;
      const mediaItem = state.selectedMediaItem;
      if (file && file.name) {
        state.lastAnalyzedFilename = String(file.name).trim();
      } else if (mediaItem && mediaItem.filename) {
        state.lastAnalyzedFilename = String(mediaItem.filename).trim();
      }
      const refusal = refuseStart(file, mediaItem);
      if (refusal) {
        ui.setFeedback("red", refusal);
        return;
      }

      ui.setLoading(true);
      ui.showProgress(2, "Preparing upload…");
      stateApi.startNewUpload(state);

      let succeeded = false;
      let quotaExceeded = false;
      try {
        const fileUrl = file ? input.value : mediaItem ? mediaItem.url : "";
        // Stored right away so the file reference survives leaving the page.
        await deps.save({ status: "processing" }, fileUrl);

        const taskId = await startCloudJob(file, mediaItem, fileUrl);
        if (!taskId) {
          return;
        }
        // Upload done; the cloud phases fill the rest of the bar.
        ui.showProgress(50, "Upload complete. Queued in the cloud…");
        const finalResult = await awaitResult(taskId);
        if (!finalResult) {
          return;
        }
        await showAndStore(finalResult);

        ui.clearFileSelection();
        state.selectedMediaItem = null;
        succeeded = true;
      } catch (error) {
        if (error instanceof deps.QuotaExceededError) {
          quotaExceeded = true;
        } else if (deps.isTaskCancelled(error)) {
          // The user asked for this: a completed action, not a failure.
          ui.setFeedback("orange", deps.cancelledMessage());
        } else if (isBackendFetchError(error)) {
          ui.setFeedback("red", BACKEND_UNREACHABLE_MESSAGE);
        } else {
          ui.setFeedback("red", `Analysis failed: ${errorText(error)}`);
        }
      } finally {
        ui.setLoading(false);
        // A cancellation is not a failure. Storing status="error" for one made
        // the next poll paint "Analysis failed or was aborted" over the cancel
        // message, for good, since the status survives reloads.
        if (!succeeded && !quotaExceeded && !state.cancelRequested) {
          deps.save({ status: "error" }, null, { clearPending: true }).catch(() => {});
        }
        if (state.cancelRequested) {
          deps.refreshUsage().catch(() => {});
        }
        stateApi.endRun(state);
      }
    }

    // A job recorded on the post (the editor was reloaded while it ran).
    async function resume() {
      if (!deps.consentGranted) {
        return;
      }
      const { taskId, action } = deps.pendingTask.read();
      if (!taskId || action !== "analyze") {
        return;
      }

      ui.setLoading(true);
      ui.setFeedback("orange", "Resuming cloud analysis...");

      let resumed = false;
      let quotaExceeded = false;
      try {
        await showAndStore(await deps.pollTask(taskId));
        resumed = true;
      } catch (error) {
        if (error instanceof deps.QuotaExceededError) {
          quotaExceeded = true;
          return;
        }
        // Cancel works here as in start(): a completed action, no stored error.
        if (deps.isTaskCancelled(error)) {
          ui.setFeedback("orange", deps.cancelledMessage());
          return;
        }
        ui.setFeedback("red", `Analysis failed: ${errorText(error)}`);
        await deps.save({ status: "error" }, null, { clearPending: true }).catch(() => {});
      } finally {
        ui.setLoading(false);
        deps.pendingTask.clear();
        if (!resumed && !quotaExceeded) {
          ui.clearFileSelection();
        }
        if (state.cancelRequested) {
          deps.refreshUsage().catch(() => {});
        }
        // A cancel left set would stop the next upload before its first part.
        stateApi.endRun(state);
      }
    }

    return { start, resume };
  }

  const api = { createAnalysisFlow, DRAFT_FIRST_MESSAGE };

  if (typeof module !== "undefined" && module.exports) {
    module.exports = api;
  } else {
    root.AudioLinterAnalysisFlow = api;
  }
})(typeof window !== "undefined" ? window : this);
