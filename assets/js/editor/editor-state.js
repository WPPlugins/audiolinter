/**
 * The editor panel's state in one object. The panel (admin-audiolinter.js)
 * and the flows (editor/analysis-flow.js, editor/fix-flow.js) all read and
 * write this same object instead of sharing closure variables, so every
 * piece of state has one name and the transitions below have one place.
 */
(function (root) {
  "use strict";

  /**
   * @param {object} seed  what the server rendered into the panel
   * @param {number} [seed.postId]
   * @param {string} [seed.analyzedFilename]  file of the stored result
   * @param {number} [seed.fixRemaining]
   * @param {boolean} [seed.hasUploadSession]  a fix needs the original upload
   * @param {string} [seed.fixedFile]          storage key of a repaired file
   * @param {string} [seed.fixedFilename]
   */
  function createEditorState(seed) {
    const values = seed || {};
    return {
      // A running analysis or fix. Cancel is read by both phases of a run: the
      // uploader between parts, the task monitor at every poll.
      isProcessing: false,
      cancelRequested: false,
      cancelRefunded: false,
      activeUploader: null,
      // A message the user just caused (a cancellation) stays readable until
      // then; the background poll would otherwise paint the old result over it.
      holdFeedbackUntil: 0,

      // Controls locked: consent missing, post not saved yet, or a save running.
      isStatusLocked: false,
      lockMessageVisible: false,
      // The lock only covers a running save: no message, and an analysis
      // started meanwhile (auto-analyze) just waits for the next try.
      isSaveLock: false,

      postId: Number(values.postId || 0),
      selectedMediaItem: null,
      // The file the current or last analysis ran on, for the result card.
      lastAnalyzedFilename: String(values.analyzedFilename || "").trim(),

      // Fix availability and the repaired file with its actions.
      fixRemaining: Number(values.fixRemaining) || 0,
      hasUploadSession: Boolean(values.hasUploadSession),
      fixedFile: String(values.fixedFile || ""),
      fixedFilename: String(values.fixedFilename || ""),
      isFixRunning: false,
      fixedInserted: false,
      fixedInsertedNote: "",
      fixedInsertError: "",
      fixedSavedToLibrary: false,

      // What the feedback area shows: a cache key so identical repaints are
      // skipped, and the metrics of the last result card.
      lastRenderKey: null,
      lastRenderedMetrics: null,
    };
  }

  /**
   * A fresh analysis makes a new upload session and supersedes any repaired
   * file, so the fix applies to the new result. The repaired file's name is
   * kept: it only shows next to a repaired file.
   */
  function startNewUpload(state) {
    state.fixedFile = "";
    state.fixedInserted = false;
    state.fixedInsertedNote = "";
    state.fixedInsertError = "";
    state.fixedSavedToLibrary = false;
    state.hasUploadSession = true;
  }

  /** A fix produced a file: its Insert / Add to Media Library start over. */
  function adoptFixedFile(state, fixResult) {
    state.fixedFile = fixResult.fixed_file;
    state.fixedFilename = fixResult.fixed_filename || "";
    state.fixedInserted = false;
    state.fixedInsertedNote = "";
    state.fixedInsertError = "";
    state.fixedSavedToLibrary = false;
  }

  /** After a run, the next one starts without the old cancellation. */
  function endRun(state) {
    state.cancelRequested = false;
    state.cancelRefunded = false;
  }

  const api = { createEditorState, startNewUpload, adoptFixedFile, endRun };

  if (typeof module !== "undefined" && module.exports) {
    module.exports = api;
  } else {
    root.AudioLinterEditorState = api;
  }
})(typeof window !== "undefined" ? window : this);
