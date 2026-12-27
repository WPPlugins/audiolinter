/**
 * The editor's inline cloud fix: trigger → poll → re-analyse the repaired
 * file → show it with Download / Insert / Add to Media Library, plus those
 * two actions. The DOM, REST calls and rendering come in as dependencies.
 */
(function (root) {
  "use strict";

  const stateApi =
    typeof module !== "undefined" && module.exports
      ? require("./editor-state.js")
      : root.AudioLinterEditorState;

  /**
   * @param {object} deps
   * @param {object} deps.state            editor/editor-state.js object
   * @param {object} deps.ui               { setFeedback(tone, text), setLoading(bool),
   *                                         showProgress(percent, label),
   *                                         renderResultCard(metrics, options),
   *                                         markButtonBusy(selector, label) }
   * @param {object} deps.api              editor/editor-api.js (triggerFix, insertFixedIntoMedia)
   * @param {Function} deps.parseFixStart  response → payload; throws QuotaExceededError
   * @param {Function} deps.startReanalysis ({ postId }) → { response, payload }
   * @param {Function} deps.readTarget     () → the post's target
   * @param {Function} deps.notifyPendingTask (taskId, actionType, postId)
   * @param {Function} deps.pollTask       taskId → final task result
   * @param {Function} deps.save           (data, fileUrl, options) → Promise
   * @param {Function} deps.refreshUsage   () → Promise
   * @param {Function} deps.showFixesLeft  remaining → updates the Fixes chip
   * @param {boolean} deps.fixUnlimited
   * @param {Function} deps.insertAudioBlock (attachmentId, url) → false without a block editor
   * @param {Function} deps.isTaskCancelled error → boolean
   * @param {Function} deps.cancelledMessage () → text (and holds it on screen)
   * @param {Function} [deps.QuotaExceededError]
   */
  function createFixFlow(deps) {
    const { state, ui } = deps;

    const repairedFilename = () => state.fixedFilename || state.lastAnalyzedFilename;

    function renderRepaired(metrics, drawNotes) {
      state.lastRenderKey = "";
      ui.renderResultCard(metrics, {
        caption: "Repaired",
        filename: repairedFilename(),
        ...(drawNotes ? { drawNotes: true } : {}),
      });
    }

    // Starting the re-analysis set the stored fix status to "reanalyzing";
    // put it back to "fixed" when that never completed. setFixArtifact merges,
    // so resending the file reference leaves the rest of the artifact intact.
    async function clearReanalyzingStatus() {
      if (!state.fixedFile) {
        return;
      }
      await deps
        .save(null, null, {
          fixResult: { status: "success", fix_status: "fixed", fixed_file: state.fixedFile },
        })
        .catch(() => {});
    }

    // Re-analyse the repaired file so the card shows its metrics. True when it
    // did. The repair already succeeded, so every failure here (quota, error,
    // cancel) only means the card keeps the old metrics: no upsell, no error.
    async function reanalyse() {
      try {
        const { response, payload } = await deps.startReanalysis({ postId: state.postId });
        const started = payload || {};
        if (!response || !response.ok || !started.task_id) {
          return false;
        }
        await deps.notifyPendingTask(started.task_id, "analyze", state.postId);
        const finalResult = await deps.pollTask(started.task_id);
        if (!finalResult || finalResult.status !== "success") {
          return false;
        }
        await deps.save(finalResult, null, { clearPending: true });
        renderRepaired(finalResult, true);
        return true;
      } catch (_error) {
        return false;
      }
    }

    async function repair() {
      ui.showProgress(8, "Preparing cloud fix…");
      const taskId = await deps.api.triggerFix({
        postId: state.postId,
        // Repair against whatever this post is set to, so the fix and the
        // verdict cannot disagree about which platform we are aiming at.
        target: deps.readTarget(),
        parse: deps.parseFixStart,
      });
      await deps.notifyPendingTask(taskId, "fix", state.postId);
      ui.showProgress(40, "Repairing loudness…");
      const fixResult = await deps.pollTask(taskId);
      if (!fixResult || fixResult.status !== "success" || !fixResult.fixed_file) {
        throw new Error((fixResult && fixResult.message) || "The fix did not return a valid result.");
      }
      return fixResult;
    }

    async function run() {
      if (state.isFixRunning || Number(state.postId || 0) <= 0) {
        return;
      }
      state.isFixRunning = true;
      ui.setLoading(true);
      try {
        const fixResult = await repair();
        stateApi.adoptFixedFile(state, fixResult);
        // Stored right away so Download/Insert survive a reload even if the
        // re-analysis below is interrupted.
        await deps.save(null, null, { fixResult }).catch(() => {});
        if (!deps.fixUnlimited && state.fixRemaining > 0) {
          state.fixRemaining -= 1;
          deps.showFixesLeft(state.fixRemaining);
        }

        ui.showProgress(72, "Re-analysing repaired file…");
        const repairedRendered = await reanalyse();
        if (!repairedRendered) {
          await clearReanalyzingStatus();
          if (state.lastRenderedMetrics) {
            renderRepaired(state.lastRenderedMetrics, false);
          }
        }
        deps.refreshUsage().catch(() => {});
      } catch (error) {
        if (deps.QuotaExceededError && error instanceof deps.QuotaExceededError) {
          return;
        }
        if (deps.isTaskCancelled(error)) {
          ui.setFeedback("orange", deps.cancelledMessage());
          return;
        }
        ui.setFeedback("red", (error && error.message) || "The audio fix could not be completed.");
      } finally {
        state.isFixRunning = false;
        ui.setLoading(false);
        if (state.cancelRequested) {
          deps.refreshUsage().catch(() => {});
        }
        stateApi.endRun(state);
      }
    }

    // Shared by "Insert into post" and "Add to Media Library": sideload the
    // repaired file, let `onAdded` record what happened, then repaint the card.
    async function addToLibrary(selector, busyLabel, fallbackError, onAdded) {
      state.fixedInsertError = "";
      ui.markButtonBusy(selector, busyLabel);
      try {
        onAdded(
          await deps.api.insertFixedIntoMedia({ postId: state.postId, filePath: state.fixedFile })
        );
      } catch (error) {
        state.fixedInsertError = (error && error.message) || fallbackError;
      } finally {
        state.lastRenderKey = "";
        if (state.lastRenderedMetrics) {
          renderRepaired(state.lastRenderedMetrics, false);
        }
      }
    }

    // Into the Media Library, then a core/audio block at the cursor. Without a
    // block editor the note points to the Media Library instead.
    function insertIntoPost() {
      if (!state.fixedFile || state.fixedInserted) {
        return Promise.resolve();
      }
      return addToLibrary(
        "[data-al-insert]",
        "Inserting…",
        "The repaired file could not be added to the post.",
        (data) => {
          const insertedAsBlock = deps.insertAudioBlock(
            Number(data.attachment_id),
            String(data.url || "")
          );
          state.fixedInserted = true;
          state.fixedSavedToLibrary = true;
          state.fixedInsertedNote = insertedAsBlock
            ? "Added to this post."
            : "Added to your Media Library — insert it from there.";
        }
      );
    }

    function saveToLibrary() {
      if (!state.fixedFile || state.fixedSavedToLibrary) {
        return Promise.resolve();
      }
      return addToLibrary(
        "[data-al-save-media]",
        "Saving…",
        "The repaired file could not be added to the media library.",
        () => {
          state.fixedSavedToLibrary = true;
        }
      );
    }

    return { run, insertIntoPost, saveToLibrary };
  }

  const api = { createFixFlow };

  if (typeof module !== "undefined" && module.exports) {
    module.exports = api;
  } else {
    root.AudioLinterFixFlow = api;
  }
})(typeof window !== "undefined" ? window : this);
