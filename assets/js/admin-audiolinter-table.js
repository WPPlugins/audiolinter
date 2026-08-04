(function () {
  const config = window.audiolinterData || {};
  const restBaseUrl = (config.wpRestBaseUrl || "/wp-json/").replace(/\/?$/, "/");
  const nonce = config.wpRestNonce || "";
  const AudioLinterEvaluateAnalysisMetrics = window.AudioLinterEvaluateAnalysisMetrics;

  if (typeof AudioLinterEvaluateAnalysisMetrics !== "function") {
    return;
  }

  const buildCellHtml = (data, postId) => {
    const evaluation = AudioLinterEvaluateAnalysisMetrics(data);
    let state = evaluation.status;
    let label = "Failed";
    let color = "#ba1a1a";

    if (data.status === "processing") {
      return {
        state: "processing",
        html: '<span class="spinner is-active" style="float:none; margin-top:0; margin-right:4px;"></span> Analyzing...',
      };
    }

    if (data.status === "error") {
      state = "red";
      label = "Aborted";
      color = "#842029";
    } else if (
      data.status === "green" ||
      evaluation.status === "green" ||
      evaluation.isLoudnessCompliant
    ) {
      // Loudness target met (LUFS + True Peak) — what the cloud fix controls.
      // Dead air alone no longer marks a repaired file as Failed.
      state = "green";
      label = "Passed";
      color = "#0f5132";
    } else {
      state = "red";
      label = "Failed";
      color = "#ba1a1a";
    }
    // postId originates from a data attribute; coerce to a number so it cannot
    // carry a quote that would break out of the href attribute (F-5).
    const dashboardUrl =
      'admin.php?page=audiolinter-dashboard&open_insights=' + (Number(postId) || 0);
    return {
        state,
        html: `<a href="${dashboardUrl}" style="text-decoration:none; color:inherit; font-weight:600;"><span style="display:inline-block;width:10px;height:10px;border-radius:50%;margin-right:6px;background:${color};"></span>${label}</a>`,
    };
  };

  let pollInFlight = false;
  setInterval(async () => {
    // Skip a tick if the previous request is still outstanding, so a response
    // slower than the 5s interval cannot overlap with — and be overwritten by —
    // a later one (F-10).
    if (pollInFlight) {
      return;
    }
    const trackedCells = document.querySelectorAll('.audiolinter-table-cell[data-post-id]');
    if (trackedCells.length === 0) {
      return;
    }
    pollInFlight = true;
    try {
      const ids = Array.from(new Set(Array.from(trackedCells)
        .map((cell) => cell.getAttribute("data-post-id"))
        .filter(Boolean)
      )).join(",");

      if (!ids) {
        return;
      }

      const response = await fetch(window.AudioLinterBuildRestRoute(restBaseUrl, `audiolinter/v1/bulk-status?ids=${encodeURIComponent(ids)}`), {
        method: "GET",
        headers: {
          "X-WP-Nonce": nonce,
        },
      });

      if (!response.ok) {
        return;
      }

      const payload = await response.json();

      ids.split(",").forEach((postId) => {
        if (!postId || !payload || typeof payload !== "object") {
          return;
        }

        const data = payload[postId];
        if (!data || typeof data !== "object") {
          return;
        }
        const statusCell = document.querySelector(
          '.audiolinter-table-cell[data-post-id="' + postId + '"]'
        );
        if (!statusCell) {
          return;
        }

        const rendered = buildCellHtml(data, postId);
        statusCell.innerHTML = rendered.html;
        statusCell.dataset.status =
          rendered.state === "processing" ? "processing" : "done";
      });
    } catch (_error) {
      // Best-effort refresh; ignore transient polling errors.
    } finally {
      pollInFlight = false;
    }
  }, 5000);
})();
