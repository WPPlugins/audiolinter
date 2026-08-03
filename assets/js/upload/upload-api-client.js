(function (window) {
  const parseJsonSafely = window.AudioLinterParseJsonSafely;

  class AudioLinterUploadApiClient {
    constructor({ restBaseUrl, nonce } = {}) {
      this.restBaseUrl = String(restBaseUrl || '/wp-json/').replace(/\/?$/, '/');
      this.nonce = String(nonce || '');
    }

    async initUploadSession({ postId, filename, fileSizeBytes, mimeType }) {
      return this.request('uploads/init', {
        post_id: postId,
        filename,
        file_size_bytes: fileSizeBytes,
        mime_type: mimeType,
      });
    }

    async getUploadPartUrls({ postId, uploadSessionId, partNumbers }) {
      return this.request('uploads/parts', {
        post_id: postId,
        upload_session_id: uploadSessionId,
        part_numbers: partNumbers,
      });
    }

    async importMediaUpload({ postId, sourceUrl, filename, fileSizeBytes, mimeType }) {
      return this.request('uploads/import-media', {
        post_id: postId,
        source_url: sourceUrl,
        filename,
        file_size_bytes: fileSizeBytes,
        mime_type: mimeType,
      });
    }

    async completeUploadSession({ postId, uploadSessionId, parts }) {
      return this.request('uploads/complete', {
        post_id: postId,
        upload_session_id: uploadSessionId,
        parts,
      });
    }

    async abortUploadSession({ postId, uploadSessionId }) {
      return this.request('uploads/abort', {
        post_id: postId,
        upload_session_id: uploadSessionId,
      });
    }

    async startUploadAnalysis({ postId, uploadSessionId }) {
      return this.request('uploads/analyze', {
        post_id: postId,
        upload_session_id: uploadSessionId,
      });
    }

    async startFixedReanalysis({ postId }) {
      return this.request('fixes/reanalyze', {
        post_id: postId,
      });
    }

    // The task id comes from the post's stored pending task, not from here —
    // see handleCancelTask() for why the caller is not trusted to name it.
    async cancelTask({ postId }) {
      return this.request('tasks/cancel', {
        post_id: postId,
      });
    }

    async request(path, body) {
      const response = await window.fetch(
        `${this.restBaseUrl}audiolinter/v1/${String(path || '').replace(/^\/+/, '')}`,
        {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            'X-WP-Nonce': this.nonce,
          },
          body: JSON.stringify(body || {}),
        }
      );

      const payload =
        typeof parseJsonSafely === 'function'
          ? await parseJsonSafely(response)
          : {};
      const normalizedPayload =
        payload && typeof payload === 'object' && payload.success === true && payload.data
          ? payload.data
          : payload;

      return { response, payload: normalizedPayload };
    }
  }

  window.AudioLinterUploadApiClient = AudioLinterUploadApiClient;
})(window);
