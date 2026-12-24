/**
 * Decides when the editor panel locks its controls, and whether it should say
 * why (tested in website/tests/plugin-editor-lock.test.ts).
 *
 * A save (manual or autosave) only disables the controls for its duration. It
 * must not put a message in the panel: the message replaced the result card,
 * and clearing it after the save left the panel empty until a reload.
 *
 * Plain JS without a build step: a browser global and a CommonJS export.
 */
(function (root) {
  "use strict";

  function decide(state) {
    if (!state.consent) {
      return { disabled: true, reason: "consent" };
    }
    if (state.status === "auto-draft") {
      return { disabled: true, reason: "draft" };
    }
    if (state.isSaving) {
      return { disabled: true, reason: null };
    }
    return { disabled: false, reason: null };
  }

  var api = { decide: decide };

  if (typeof module !== "undefined" && module.exports) {
    module.exports = api;
  } else {
    root.AudioLinterEditorLock = api;
  }
})(typeof window !== "undefined" ? window : this);
