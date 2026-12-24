/**
 * Pieces of the editor panel's result card that only turn data into HTML:
 * the metric chips, the action area under them and the identity used to skip
 * repainting an unchanged result. admin-audiolinter.js passes in the state it
 * keeps (fix artifact, tier, quota), so these stay pure and testable
 * (website/tests/plugin-result-card.test.ts).
 *
 * Plain JS without a build step: a browser global and a CommonJS export.
 */
(function (root) {
  "use strict";

  // Same as audiolinter-core.js; the fallback keeps the file usable on its own.
  const escapeHtml =
    (root && root.AudioLinterEscapeHtml) ||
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

  // Identity of a result, independent of how it is labelled. The background
  // poll re-renders the panel every 5 seconds with the caption "Previous
  // result"; without this, a freshly finished analysis was relabelled as an old
  // one five seconds later while showing the very same numbers. The caption is
  // part of the render key, so the changed caption alone forced the repaint.
  function metricsIdentity(metrics) {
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
  }

  // severity: "" (neutral) | "warning" (amber) | "bad" (red). Accepts a plain
  // boolean too (legacy call sites) so `true` maps to "bad".
  function buildMetricChip(label, value, severity) {
    const severityClass = severity === true ? "bad" : severity;
    return `<div class="audiolinter-result__chip${severityClass ? ` is-${severityClass}` : ""}">` +
      `<span class="audiolinter-result__chip-label">${escapeHtml(label)}</span>` +
      `<span class="audiolinter-result__chip-value">${escapeHtml(value)}</span>` +
      "</div>";
  }

  function buildRepairedActionsHtml(evaluation, state) {
    const deadAirNote =
      evaluation && evaluation.deadAir > 0
        ? '<div class="audiolinter-result__note">' +
          '<span class="dashicons dashicons-info-outline" aria-hidden="true"></span>' +
          "<span>Dead-air stays: trim silence in your own editor — the fix only adjusts loudness.</span>" +
          "</div>"
        : "";
    const insertAction = state.fixedInserted
      ? '<div class="audiolinter-result__meta">✓ ' +
        escapeHtml(state.fixedInsertedNote || "Added to this post.") +
        "</div>"
      : '<button type="button" class="audiolinter-action-btn audiolinter-action-btn--insert" data-al-insert>' +
        '<span class="dashicons dashicons-insert" aria-hidden="true"></span>Insert into post</button>';
    // Inserting already sideloads into the library, so the extra action only
    // shows while neither has happened yet.
    const libraryAction = state.fixedInserted
      ? ""
      : state.fixedSavedToLibrary
        ? '<div class="audiolinter-result__meta">✓ Saved to Media Library.</div>'
        : '<button type="button" class="audiolinter-action-btn audiolinter-action-btn--insert" data-al-save-media>' +
          '<span class="dashicons dashicons-admin-media" aria-hidden="true"></span>Add to Media Library</button>';
    const insertError = state.fixedInsertError
      ? '<div class="audiolinter-result__note audiolinter-result__note--error">' +
        '<span class="dashicons dashicons-warning" aria-hidden="true"></span>' +
        `<span>${escapeHtml(state.fixedInsertError)}</span></div>`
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

  // Action area inside the result card: download (repaired file ready), inline
  // fix (Pro with quota), disabled + hint (quota spent), or upsell (Free).
  //
  // state: { fixedFile, fixedInserted, fixedInsertedNote, fixedSavedToLibrary,
  //   fixedInsertError, tierAllowsFix, checkoutUrl, settingsUrl,
  //   hasUploadSession, fixUnlimited, fixRemaining }
  function buildActionsHtml(evaluation, state) {
    if (state.fixedFile) {
      return buildRepairedActionsHtml(evaluation, state);
    }

    // Loudness compliance (LUFS and true peak) is exactly what the fix
    // controls. Checking LUFS alone hid the fix for files that are on target
    // but peak over the ceiling, right under advice to use it.
    if (!evaluation || evaluation.isLoudnessCompliant) {
      return "";
    }

    if (!state.tierAllowsFix) {
      const upgradeHref = state.checkoutUrl || state.settingsUrl || "#";
      const external = state.checkoutUrl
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

    if (!state.hasUploadSession) {
      return "";
    }

    if (!state.fixUnlimited && state.fixRemaining <= 0) {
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
  }

  const api = { metricsIdentity, buildMetricChip, buildActionsHtml };

  if (typeof module !== "undefined" && module.exports) {
    module.exports = api;
  } else {
    root.AudioLinterResultCard = api;
  }
})(typeof window !== "undefined" ? window : this);
