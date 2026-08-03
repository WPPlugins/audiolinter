<?php

declare(strict_types=1);

namespace AudioLinter\Services;

use AudioLinter\Api\ApiClient;

// Prevent direct file access (WP-06).
defined( 'ABSPATH' ) || exit;

/**
 * Kapselt den neuen WordPress-seitigen Upload-Orchestrierungs-Flow.
 */
class UploadService
{
    /**
     * API-Client fuer Backend-Metadaten-Requests.
     *
     * @var ApiClient
     */
    private ApiClient $apiClient;

    /**
     * Initialisiert den Upload-Service mit dem zentralen API-Client.
     *
     * @param ApiClient $apiClient Der zentrale Backend-Client.
     */
    public function __construct(ApiClient $apiClient)
    {
        $this->apiClient = $apiClient;
    }

    /**
     * Initialisiert eine neue Upload-Session fuer einen Beitrag.
     *
     * @return array|\WP_Error
     */
    public function initUploadSession(
        int $postId,
        string $filename,
        int $fileSizeBytes,
        string $mimeType
    ) {
        return $this->apiClient->initUploadSession(
            $postId,
            $filename,
            $fileSizeBytes,
            $mimeType
        );
    }

    /**
     * Importiert eine Mediathek-Datei serverseitig in den Storage-basierten Upload-Flow.
     *
     * @return array|\WP_Error
     */
    public function importMediaUpload(
        int $postId,
        string $sourceUrl,
        string $filename,
        int $fileSizeBytes,
        string $mimeType
    ) {
        return $this->apiClient->importMediaUpload(
            $postId,
            $sourceUrl,
            $filename,
            $fileSizeBytes,
            $mimeType
        );
    }

    /**
     * Holt presigned Part-URLs fuer einen Upload ab.
     *
     * @param string $uploadSessionId Die Upload-Session-ID.
     * @param array  $partNumbers     Die anzufordernden Partnummern.
     *
     * @return array|\WP_Error
     */
    public function getUploadPartUrls(string $uploadSessionId, array $partNumbers)
    {
        return $this->apiClient->getUploadPartUrls($uploadSessionId, $partNumbers);
    }

    /**
     * Meldet einen erfolgreich abgeschlossenen Multipart-Upload.
     *
     * @param string $uploadSessionId Die Upload-Session-ID.
     * @param array  $parts           Liste der Part-Metadaten.
     *
     * @return array|\WP_Error
     */
    public function completeUploadSession(string $uploadSessionId, array $parts)
    {
        return $this->apiClient->completeUploadSession($uploadSessionId, $parts);
    }

    /**
     * Bricht eine Upload-Session serverseitig ab.
     *
     * @return array|\WP_Error
     */
    public function abortUploadSession(string $uploadSessionId)
    {
        return $this->apiClient->abortUploadSession($uploadSessionId);
    }

    /**
     * Startet die Analyse fuer eine bereits hochgeladene Session.
     *
     * @return array|\WP_Error
     */
    public function startAnalysisFromUploadSession(
        string $uploadSessionId,
        string $webhookUrl,
        string $webhookToken
    ) {
        return $this->apiClient->startAnalysisFromUploadSession(
            $uploadSessionId,
            $webhookUrl,
            $webhookToken
        );
    }

    /**
     * Startet die Reanalyse eines bereits erzeugten Fix-Artefakts.
     *
     * @return array|\WP_Error
     */
    public function reanalyzeFixedUploadSession(
        string $uploadSessionId,
        string $webhookUrl,
        string $webhookToken
    ) {
        return $this->apiClient->reanalyzeFixedUploadSession(
            $uploadSessionId,
            $webhookUrl,
            $webhookToken
        );
    }

    /**
     * Bricht einen laufenden Analyse- oder Fix-Job ab.
     *
     * @return array|\WP_Error
     */
    public function cancelTask(string $taskId)
    {
        return $this->apiClient->cancelTask($taskId);
    }
}
