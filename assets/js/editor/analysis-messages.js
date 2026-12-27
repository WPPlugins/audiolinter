/**
 * What the editor panel says when an analysis cannot start, fails, is
 * cancelled or gets a file it cannot take, plus the checks that decide it.
 * Pure functions: admin-audiolinter.js passes in what it knows (status codes,
 * resolved API errors, the media attachment), so every message is testable
 * without WordPress (website/tests/plugin-analysis-messages.test.ts).
 *
 * Plain JS without a build step: a browser global and a CommonJS export.
 */
(function (root) {
  "use strict";

  const BACKEND_UNREACHABLE_MESSAGE =
    "Critical error: The audio backend is unreachable. Please contact the administrator.";

  // Mirrors ALLOWED_UPLOAD_EXTENSIONS in the backend config. Kept here so the
  // media picker can reject a format before uploading it rather than after.
  const SUPPORTED_AUDIO_EXTENSIONS = ["MP3", "WAV", "M4A", "AAC"];

  // The task monitor rejects with these messages; anything else is unexpected.
  const POLL_FAILURES = {
    BACKEND_UNREACHABLE: BACKEND_UNREACHABLE_MESSAGE,
    POLL_TIMEOUT:
      "Analysis is taking longer than expected. The file may be very large or could not be processed cleanly.",
    BACKEND_ANALYSIS_FAILURE: "The cloud analysis failed before a usable result was returned.",
  };

  function isSupportedAudioFilename(filename) {
    const extension = String(filename || "").split(".").pop().toUpperCase();
    return SUPPORTED_AUDIO_EXTENSIONS.includes(extension);
  }

  /** fetch() rejects with this when the request never reached a server. */
  function isBackendFetchError(error) {
    return error instanceof TypeError && /failed to fetch/i.test(String(error.message));
  }

  /**
   * A resolved API error ({code, message}, from AudioLinterResolveApiError) in
   * words a podcaster can act on.
   */
  function uploadErrorMessage(error, fallback, maxUploadLabel) {
    switch (error && error.code) {
      case "UPLOAD_TOO_LARGE":
        return `This file exceeds the maximum upload size of ${maxUploadLabel}.`;
      case "UNSUPPORTED_MEDIA_TYPE":
        return "This file format is not supported. Please choose an MP3, WAV, M4A, or AAC file.";
      case "UPLOAD_SESSION_EXPIRED":
        return "This upload took too long and the secure upload session expired. Please start again.";
      case "UPLOAD_SESSION_INVALID_STATE":
        return "This upload is no longer in a valid state. Please restart the analysis from the beginning.";
      case "OBJECT_STORAGE_UNAVAILABLE":
      case "OBJECT_STORAGE_DOWNLOAD_FAILED":
        return "AudioLinter's upload storage is temporarily unavailable. Please try again in a moment.";
      case "ANALYSIS_ALREADY_STARTED":
        return "Analysis has already started for this file.";
      default:
        return (error && error.message) || fallback;
    }
  }

  /**
   * Why the analysis could not start, from the start request's HTTP status.
   * `uploadMessage(fallback)` turns the response payload into words. Returns
   * null for a status that is not one of these known refusals.
   */
  function analysisStartFailure(status, uploadMessage) {
    if (status === 503) {
      return uploadMessage("AudioLinter is temporarily unavailable. Please try again shortly.");
    }
    if (status === 400 || status === 406 || status === 422) {
      return uploadMessage("The selected file could not be prepared for analysis.");
    }
    if (status === 401 || status === 403) {
      return "Error: Your WordPress session is not authorized for audio analysis.";
    }
    return null;
  }

  /** A known task-monitor failure in words, or null to let it propagate. */
  function pollFailureMessage(error) {
    if (!(error instanceof Error)) {
      return null;
    }
    return Object.prototype.hasOwnProperty.call(POLL_FAILURES, error.message)
      ? POLL_FAILURES[error.message]
      : null;
  }

  // Say whether the unit came back. "Cancelled" alone leaves the user checking
  // their quota to find out what it cost them.
  function cancelledMessage(refunded) {
    return refunded
      ? "Cancelled. The unit was credited back to today's quota."
      : "Cancelled. Nothing was charged.";
  }

  /** Refuse a selection over the upload limit before anything is sent. */
  function oversizeMessage({ file, mediaItem, maxBytes, maxLabel }) {
    if (!(maxBytes > 0)) {
      return null;
    }
    if (file && file.size > maxBytes) {
      return `Error: This file is too large. Maximum upload size is ${maxLabel}.`;
    }
    if (mediaItem && mediaItem.fileSizeBytes > maxBytes) {
      return `Error: This media library file is too large. Maximum upload size is ${maxLabel}.`;
    }
    return null;
  }

  /**
   * A media-library attachment as the analysis needs it, or the reason it
   * cannot be used. The picker lists every audio attachment, including formats
   * the analysis does not accept (OGG, FLAC, …); rejecting them here names the
   * problem at the moment of choosing instead of after a full upload.
   */
  function mediaItemFromAttachment(attachment) {
    const source = attachment || {};
    const item = {
      id: Number(source.id || 0),
      url: String(source.url || "").trim(),
      filename: String(source.filename || source.title || source.name || "media-library-audio").trim(),
      fileSizeBytes: Number(source.filesizeInBytes || source.filesize || 0),
      mimeType: String(source.mime || "").trim(),
    };

    if (!item.url || !item.filename || item.fileSizeBytes <= 0 || !item.mimeType) {
      return { item: null, error: "The selected media item does not expose the required audio metadata." };
    }
    if (!isSupportedAudioFilename(item.filename)) {
      return {
        item: null,
        error: `This format is not supported. Please choose a ${SUPPORTED_AUDIO_EXTENSIONS.join(", ")} file.`,
      };
    }
    return { item, error: "" };
  }

  const api = {
    BACKEND_UNREACHABLE_MESSAGE,
    SUPPORTED_AUDIO_EXTENSIONS,
    isSupportedAudioFilename,
    isBackendFetchError,
    uploadErrorMessage,
    analysisStartFailure,
    pollFailureMessage,
    cancelledMessage,
    oversizeMessage,
    mediaItemFromAttachment,
  };

  if (typeof module !== "undefined" && module.exports) {
    module.exports = api;
  } else {
    root.AudioLinterAnalysisMessages = api;
  }
})(typeof window !== "undefined" ? window : this);
