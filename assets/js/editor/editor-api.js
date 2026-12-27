/**
 * The editor panel's calls to the plugin's own REST routes and its one
 * admin-ajax action, including the response unwrapping every caller used to
 * repeat. admin-audiolinter.js keeps the state and decides what to show; this
 * file only talks HTTP, so it can be tested with a fake fetch
 * (website/tests/plugin-editor-api.test.ts).
 *
 * Plain JS without a build step: a browser global and a CommonJS export.
 */
(function (root) {
  "use strict";

  // Plugin routes answer {success, data}; a few answer flat.
  const unwrap = (payload) =>
    payload && typeof payload === "object" && payload.data ? payload.data : payload;

  const failureMessage = (payload, data, fallback) =>
    (data && data.message) || (payload && payload.message) || fallback;

  const plainRoute = (restBaseUrl, route) => restBaseUrl + route;

  /**
   * @param {object} options
   * @param {string} options.restBaseUrl   ends in "/" (pretty permalinks or ?rest_route=/)
   * @param {string} options.restNonce     X-WP-Nonce for the REST routes
   * @param {string} options.saveNonce     X-WP-Nonce for /save (config.nonce, as before)
   * @param {string} [options.ajaxUrl]     admin-ajax.php; empty disables notifyPendingTask
   * @param {string} [options.pendingTaskNonce]
   * @param {Function} options.fetch
   * @param {Function} options.parseJson   response → payload, never throws on bad JSON
   * @param {Function} [options.buildRoute] for routes with a query string
   */
  function createEditorApi(options) {
    const restBaseUrl = options.restBaseUrl;
    const restNonce = options.restNonce || "";
    const saveNonce = options.saveNonce || "";
    const ajaxUrl = options.ajaxUrl || "";
    const pendingTaskNonce = options.pendingTaskNonce || "";
    const fetchImpl = options.fetch;
    const parseJson = options.parseJson;
    const buildRoute = options.buildRoute || plainRoute;

    const postJson = (route, body, nonce) =>
      fetchImpl(restBaseUrl + route, {
        method: "POST",
        headers: { "X-WP-Nonce": nonce, "Content-Type": "application/json" },
        body: JSON.stringify(body),
      });

    /** Plan and quota snapshot, or null when the answer carries none. */
    async function fetchUsage() {
      const response = await fetchImpl(`${restBaseUrl}audiolinter/v1/account/usage`, {
        method: "GET",
        headers: { "X-WP-Nonce": restNonce },
      });
      if (!response.ok) {
        throw new Error("Usage could not be loaded.");
      }
      const snapshot = unwrap(await parseJson(response));
      return snapshot && typeof snapshot === "object" ? snapshot : null;
    }

    /** The stored status of one post (the same route the overview polls). */
    async function fetchPostStatus(postId) {
      const response = await fetchImpl(
        buildRoute(restBaseUrl, `audiolinter/v1/bulk-status?ids=${encodeURIComponent(postId)}`),
        { method: "GET", headers: { "X-WP-Nonce": restNonce } }
      );
      if (!response.ok) {
        throw new Error("Status could not be loaded.");
      }
      const payload = await parseJson(response);
      return payload && typeof payload === "object" ? payload[String(postId)] || null : null;
    }

    /**
     * Store a result, a file URL, a fix artifact or a cleared pending task on
     * the post. Resolves to the raw response; callers decide whether to wait.
     */
    function saveResult({ postId, data = null, fileUrl = null, clearPending = false, fixResult = null }) {
      const body = { post_id: postId };
      if (data) body.qc_result = data;
      if (fileUrl) body.file_url = fileUrl;
      if (clearPending) body.clear_pending = true;
      if (fixResult) body.fix_result = fixResult;
      return fetchImpl(restBaseUrl + "audiolinter/v1/save", {
        method: "POST",
        headers: { "Content-Type": "application/json", "X-WP-Nonce": saveNonce },
        body: JSON.stringify(body),
      });
    }

    function savePostTarget({ postId, target }) {
      return postJson("audiolinter/v1/post-target", { post_id: postId, target }, restNonce);
    }

    /**
     * Start the cloud fix and return its task id. `parse` lets the caller put
     * quota handling in front of the payload (it may throw to stop here).
     */
    async function triggerFix({ postId, target, parse = parseJson }) {
      const response = await postJson("audiolinter/v1/trigger-fix", { post_id: postId, target }, restNonce);
      const payload = await parse(response);
      const data = unwrap(payload);
      if (!response.ok || !payload || !payload.success || !data || !data.task_id) {
        throw new Error(failureMessage(payload, data, "The fix job could not be started."));
      }
      return data.task_id;
    }

    /** Sideload the repaired file into the Media Library; {attachment_id, url}. */
    async function insertFixedIntoMedia({ postId, filePath }) {
      const response = await postJson(
        "audiolinter/v1/fixes/insert-into-media",
        { post_id: postId, file_path: filePath },
        restNonce
      );
      const payload = await parseJson(response);
      const data = unwrap(payload);
      if (!response.ok || !payload || !payload.success || !data || !data.attachment_id) {
        throw new Error(
          failureMessage(payload, data, "The repaired file could not be added to the media library.")
        );
      }
      return data;
    }

    /**
     * Record a running task on the post so a reload can resume it. Best
     * effort: a failure only costs the resume, never the analysis.
     */
    async function notifyPendingTask({ taskId, actionType, postId = 0 }) {
      if (!taskId || !actionType || !ajaxUrl) {
        return;
      }
      const form = new FormData();
      form.append("action", "audiolinter_save_pending_task");
      if (pendingTaskNonce) form.append("nonce", pendingTaskNonce);
      form.append("task_id", taskId);
      form.append("action_type", actionType);
      if (postId > 0) form.append("post_id", String(postId));
      try {
        await fetchImpl(ajaxUrl, { method: "POST", body: form });
      } catch (_error) {
        // Best-effort persistence for page reloads.
      }
    }

    return {
      fetchUsage,
      fetchPostStatus,
      saveResult,
      savePostTarget,
      triggerFix,
      insertFixedIntoMedia,
      notifyPendingTask,
    };
  }

  const api = { createEditorApi };

  if (typeof module !== "undefined" && module.exports) {
    module.exports = api;
  } else {
    root.AudioLinterEditorApi = api;
  }
})(typeof window !== "undefined" ? window : this);
