(function (window) {
  class AudioLinterMultipartUploader {
    constructor({
      apiClient,
      maxParallelUploads = 4,
      onProgress = null,
      shouldCancel = null,
    } = {}) {
      if (!apiClient) {
        throw new Error('AudioLinterMultipartUploader requires an apiClient.');
      }

      this.apiClient = apiClient;
      this.maxParallelUploads = Math.max(1, Number(maxParallelUploads) || 1);
      this.onProgress = typeof onProgress === 'function' ? onProgress : null;
      // Checked before each part rather than mid-request: parts are bounded in
      // size, so the wait is short, and throwing here reuses the existing
      // failure path that aborts the multipart session server-side. Without
      // that abort the storage would keep the orphaned parts.
      this.shouldCancel = typeof shouldCancel === 'function' ? shouldCancel : null;
      this.activeRequests = new Set();
    }

    // Aborts whatever is in flight. The rejected part propagates out of
    // runPartUploads, and the existing failure path aborts the multipart
    // session so storage does not keep orphaned parts.
    abortActiveRequests() {
      this.activeRequests.forEach((request) => {
        try {
          request.abort();
        } catch (_error) {
          // Already finished — nothing to abort.
        }
      });
      this.activeRequests.clear();
    }

    async uploadFile({ file, postId }) {
      if (!(file instanceof window.File)) {
        throw new Error('A valid file is required for multipart upload.');
      }

      const initResult = await this.apiClient.initUploadSession({
        postId,
        filename: file.name,
        fileSizeBytes: file.size,
        mimeType: file.type || 'application/octet-stream',
      });

      if (!initResult.response.ok || !initResult.payload?.upload_session_id) {
        throw this.buildApiError(initResult.payload, 'Upload session could not be created.');
      }

      const uploadSessionId = String(initResult.payload.upload_session_id);
      const partSizeBytes = Number(initResult.payload.part_size_bytes || 0);
      if (!Number.isFinite(partSizeBytes) || partSizeBytes <= 0) {
        throw new Error('The backend returned an invalid multipart part size.');
      }

      const parts = this.buildParts(file, partSizeBytes);
      const partUrlResult = await this.apiClient.getUploadPartUrls({
        postId,
        uploadSessionId,
        partNumbers: parts.map((part) => part.partNumber),
      });

      if (!partUrlResult.response.ok || !Array.isArray(partUrlResult.payload?.parts)) {
        await this.abortUpload(postId, uploadSessionId);
        throw this.buildApiError(partUrlResult.payload, 'Upload part URLs could not be loaded.');
      }

      const uploadUrls = new Map();
      partUrlResult.payload.parts.forEach((part) => {
        uploadUrls.set(Number(part.part_number), String(part.url || ''));
      });

      const partProgress = new Map();
      const completedParts = [];

      try {
        await this.runPartUploads(parts, async (part) => {
          if (this.shouldCancel && this.shouldCancel()) {
            throw new (window.AudioLinterTaskCancelledError || Error)(
              'The upload was cancelled.'
            );
          }

          const uploadUrl = uploadUrls.get(part.partNumber);
          if (!uploadUrl) {
            throw new Error(`Missing upload URL for part ${part.partNumber}.`);
          }

          const etag = await this.uploadPart(part, uploadUrl, (loadedBytes) => {
            partProgress.set(part.partNumber, loadedBytes);
            this.emitProgress(file.size, partProgress);
          });

          partProgress.set(part.partNumber, part.blob.size);
          this.emitProgress(file.size, partProgress);
          completedParts.push({
            part_number: part.partNumber,
            etag,
          });
        });
      } catch (error) {
        await this.abortUpload(postId, uploadSessionId);
        throw error;
      }

      const completeResult = await this.apiClient.completeUploadSession({
        postId,
        uploadSessionId,
        parts: completedParts.sort((left, right) => left.part_number - right.part_number),
      });

      if (!completeResult.response.ok) {
        await this.abortUpload(postId, uploadSessionId);
        throw this.buildApiError(completeResult.payload, 'Upload completion failed.');
      }

      return {
        uploadSessionId,
        initResult: initResult.payload,
        completeResult: completeResult.payload,
      };
    }

    buildParts(file, partSizeBytes) {
      const parts = [];
      let partNumber = 1;

      for (let start = 0; start < file.size; start += partSizeBytes) {
        const end = Math.min(start + partSizeBytes, file.size);
        parts.push({
          partNumber,
          start,
          end,
          blob: file.slice(start, end),
        });
        partNumber += 1;
      }

      return parts;
    }

    async runPartUploads(parts, worker) {
      const queue = parts.slice();
      const concurrency = Math.min(this.maxParallelUploads, queue.length);
      const runners = [];

      for (let index = 0; index < concurrency; index += 1) {
        runners.push(
          (async () => {
            while (queue.length > 0) {
              const part = queue.shift();
              if (!part) {
                return;
              }

              await worker(part);
            }
          })()
        );
      }

      await Promise.all(runners);
    }

    uploadPart(part, uploadUrl, onPartProgress) {
      return new Promise((resolve, reject) => {
        const request = new window.XMLHttpRequest();
        request.open('PUT', uploadUrl, true);

        // Checking between parts is not enough to cancel: anything below the
        // part size is a single request, so by the time the user reaches the
        // button the only part is already in flight and the upload runs to
        // completion. Tracking the request lets cancellation abort it.
        this.activeRequests.add(request);
        const forget = () => this.activeRequests.delete(request);
        request.addEventListener('loadend', forget);

        request.upload.addEventListener('progress', (event) => {
          if (!event.lengthComputable) {
            return;
          }

          onPartProgress(event.loaded);
        });

        request.addEventListener('load', () => {
          if (request.status < 200 || request.status >= 300) {
            reject(new Error(`Part ${part.partNumber} upload failed with status ${request.status}.`));
            return;
          }

          const etag = String(request.getResponseHeader('ETag') || '').replace(/^"+|"+$/g, '');
          if (etag === '') {
            reject(new Error(`Part ${part.partNumber} upload did not return an ETag.`));
            return;
          }

          resolve(etag);
        });

        request.addEventListener('error', () => {
          reject(new Error(`Part ${part.partNumber} upload failed.`));
        });

        request.addEventListener('abort', () => {
          reject(new Error(`Part ${part.partNumber} upload was aborted.`));
        });

        request.send(part.blob);
      });
    }

    emitProgress(totalBytes, partProgress) {
      if (!this.onProgress || totalBytes <= 0) {
        return;
      }

      let uploadedBytes = 0;
      partProgress.forEach((loadedBytes) => {
        uploadedBytes += Math.max(0, Number(loadedBytes) || 0);
      });

      this.onProgress({
        uploadedBytes,
        totalBytes,
        ratio: Math.min(1, uploadedBytes / totalBytes),
        percent: Math.min(100, (uploadedBytes / totalBytes) * 100),
      });
    }

    async abortUpload(postId, uploadSessionId) {
      try {
        await this.apiClient.abortUploadSession({ postId, uploadSessionId });
      } catch (_error) {
        // Best-effort abort only.
      }
    }

    buildApiError(payload, fallbackMessage) {
      const detailMessage =
        payload?.message ||
        payload?.detail?.message ||
        payload?.detail ||
        fallbackMessage;

      return new Error(String(detailMessage || fallbackMessage));
    }
  }

  window.AudioLinterMultipartUploader = AudioLinterMultipartUploader;
})(window);
