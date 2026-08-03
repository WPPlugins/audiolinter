<?php

declare(strict_types=1);

namespace AudioLinter\Api;

// Prevent direct file access (WP-06).
defined( 'ABSPATH' ) || exit;

/**
 * Kapselt die gesamte Kommunikation mit dem AudioLinter-FastAPI-Backend.
 */
class ApiClient
{
    /**
     * HTTP-Status fuer "Quota aufgebraucht".
     *
     * @var int
     */
    private const HTTP_STATUS_QUOTA_EXCEEDED = 402;

    /**
     * Signaturschema, das dieses Plugin pruefen kann.
     *
     * Das Backend signiert Webhooks pro Request nach dieser Angabe: Version 2
     * nutzt einen aus dem API-Key abgeleiteten Schluessel, damit der Key nicht
     * mehr als Celery-Argument in den Broker wandert (AUD-B-003). Aeltere
     * Installationen senden das Feld nicht und bekommen weiterhin Version 1 —
     * ohne diese Fallunterscheidung wuerde deren Signaturpruefung fehlschlagen
     * und das Ergebnis nie im Beitrag ankommen.
     *
     * @var int
     */
    private const WEBHOOK_SIGNATURE_VERSION = 2;

    /**
     * Backend-Fehlercode fuer "Virus gefunden".
     *
     * @var string
     */
    private const API_ERROR_CODE_VIRUS_FOUND = 'VIRUS_FOUND';

    /**
     * Vollstaendige Basis-URL des FastAPI-Backends ohne abschliessenden Slash.
     *
     * @var string
     */
    private string $baseUrl;

    /**
     * API-Key fuer die Authentifizierung gegen das Backend.
     *
     * @var string
     */
    private string $apiKey;

    /**
     * Initialisiert den API-Client mit den in WordPress gespeicherten Zugangsdaten.
     */
    public function __construct()
    {
        $baseUrl = get_option('audiolinter_backend_url', '');
        if (!is_string($baseUrl) || trim($baseUrl) === '') {
            $legacyBaseUrl = get_option('audiolinter_api_url', '');
            $baseUrl = is_string($legacyBaseUrl) ? $legacyBaseUrl : '';
        }
        $apiKey = get_option('audiolinter_api_key', '');

        if (!is_string($baseUrl) || trim($baseUrl) === '') {
            $baseUrl = 'https://api.audiolinter.com';
        }

        $normalizedBaseUrl = esc_url_raw(trim($baseUrl), array('http', 'https'));

        $this->baseUrl = is_string($normalizedBaseUrl) && $normalizedBaseUrl !== ''
            ? untrailingslashit($normalizedBaseUrl)
            : 'https://api.audiolinter.com';
        $this->apiKey = is_string($apiKey) ? trim($apiKey) : '';
    }

    /**
     * Stoesst einen Audio-Fix fuer ein Anhangsobjekt im Backend an.
     *
     * @param int $attachment_id Die WordPress-Anhangs-ID der zu verarbeitenden Audiodatei.
     *
     * @return array|\WP_Error Dekodierte Backend-Antwort oder ein Fehlerobjekt.
     */
    public function triggerAudioFix(int $attachment_id)
    {
        if ($attachment_id <= 0) {
            return new \WP_Error(
                'audiolinter_invalid_attachment_id',
                'Die uebergebene Attachment-ID ist ungueltig.'
            );
        }

        $payload = array(
            'attachment_id' => $attachment_id,
        );

        return $this->makeRequest(
            '/api/v1/fix',
            array(
                'method' => 'POST',
                'body' => wp_json_encode($payload),
            )
        );
    }

    /**
     * Startet einen storage-basierten Audio-Fix anhand einer Upload-Session.
     *
     * @return array|\WP_Error
     */
    public function startAudioFixFromUploadSession(
        string $uploadSessionId,
        string $webhookUrl,
        string $webhookToken
    ) {
        $uploadSessionId = trim($uploadSessionId);
        if ($uploadSessionId === '') {
            return new \WP_Error(
                'audiolinter_invalid_upload_session',
                'Die Upload-Session-ID fuer den Audio-Fix ist ungueltig.',
                array('status' => 400)
            );
        }

        return $this->makeRequest(
            '/api/v1/fixes/start',
            array(
                'method' => 'POST',
                'body' => wp_json_encode(
                    array(
                        'upload_session_id' => $uploadSessionId,
                        'webhook_url' => $webhookUrl,
                        'webhook_token' => $webhookToken,
                        'webhook_signature_version' => self::WEBHOOK_SIGNATURE_VERSION,
                    )
                ),
            )
        );
    }

    /**
     * Startet eine direkte Reanalyse des aktuellen Fix-Artefakts.
     *
     * @return array|\WP_Error
     */
    public function reanalyzeFixedUploadSession(
        string $uploadSessionId,
        string $webhookUrl,
        string $webhookToken
    ) {
        $uploadSessionId = trim($uploadSessionId);
        if ($uploadSessionId === '') {
            return new \WP_Error(
                'audiolinter_invalid_upload_session',
                'Die Upload-Session-ID fuer die Reanalyse ist ungueltig.',
                array('status' => 400)
            );
        }

        return $this->makeRequest(
            '/api/v1/fixes/reanalyze',
            array(
                'method' => 'POST',
                'body' => wp_json_encode(
                    array(
                        'upload_session_id' => $uploadSessionId,
                        'webhook_url' => $webhookUrl,
                        'webhook_token' => $webhookToken,
                        'webhook_signature_version' => self::WEBHOOK_SIGNATURE_VERSION,
                    )
                ),
            )
        );
    }

    /**
     * Bricht einen laufenden Analyse- oder Fix-Job ab.
     *
     * Das Backend stoppt den Worker und schreibt die verbrauchte Einheit
     * zurueck, sofern der Job noch nicht fertig war.
     *
     * @return array|\WP_Error
     */
    public function cancelTask(string $taskId)
    {
        $taskId = trim($taskId);
        if ($taskId === '') {
            return new \WP_Error(
                'audiolinter_invalid_task_id',
                'Die Task-ID fuer den Abbruch ist ungueltig.',
                array('status' => 400)
            );
        }

        return $this->makeRequest(
            '/api/v1/tasks/' . rawurlencode($taskId) . '/cancel',
            array(
                'method' => 'POST',
            )
        );
    }

    /**
     * Laedt eine reparierte Audiodatei serverseitig aus dem Backend.
     *
     * @return array|\WP_Error Antwortdaten mit body, content_type und filename.
     */
    public function downloadFixedAudio(string $filePath)
    {
        $configurationError = $this->validateConfiguration();
        if (is_wp_error($configurationError)) {
            return $configurationError;
        }

        if ($filePath === '') {
            return new \WP_Error(
                'audiolinter_invalid_file_path',
                'Der Pfad zur reparierten Datei ist ungueltig.',
                array('status' => 400)
            );
        }

        $url = $this->baseUrl . '/api/v1/download?file_path=' . rawurlencode($filePath);
        $response = wp_remote_get(
            $url,
            array(
                'timeout' => 60,
                'headers' => $this->buildBackendHeaders(
                    array(
                        'Accept' => 'audio/mpeg,application/octet-stream',
                    )
                ),
            )
        );

        if (is_wp_error($response)) {
            return new \WP_Error(
                'audiolinter_api_request_failed',
                'Die Verbindung zum AudioLinter-Backend ist fehlgeschlagen.',
                array(
                    'status' => 502,
                    'details' => $response->get_error_message(),
                )
            );
        }

        $statusCode = (int) wp_remote_retrieve_response_code($response);
        if ($statusCode < 200 || $statusCode >= 300) {
            return $this->mapHttpError($statusCode, wp_remote_retrieve_body($response));
        }

        $contentDisposition = (string) wp_remote_retrieve_header($response, 'content-disposition');
        $filename = basename($filePath);
        if (
            preg_match('/filename="?([^";]+)"?/i', $contentDisposition, $matches) === 1
            && isset($matches[1])
        ) {
            $filename = sanitize_file_name($matches[1]);
        }

        return array(
            'body' => (string) wp_remote_retrieve_body($response),
            'content_type' => (string) wp_remote_retrieve_header($response, 'content-type'),
            'filename' => $filename !== '' ? $filename : 'audiolinter-fixed.mp3',
        );
    }

    /**
     * Fordert eine kurzlebige presigned Wiedergabe-URL fuer eine reparierte
     * Audiodatei an (Object Storage, mit Range-Support fuers Spulen).
     *
     * @return array|\WP_Error Antwort mit 'url' und 'expires_in' oder Fehler.
     */
    public function getFixedAudioPlaybackUrl(string $filePath)
    {
        if ($filePath === '') {
            return new \WP_Error(
                'audiolinter_invalid_file_path',
                'Der Pfad zur reparierten Datei ist ungueltig.',
                array('status' => 400)
            );
        }

        return $this->makeRequest(
            '/api/v1/download-url?file_path=' . rawurlencode($filePath)
        );
    }

    /**
     * Ruft den aktuellen Status und die Audio-Insights zu einem Backend-Task ab.
     *
     * @param string $task_id Die eindeutige Task-ID aus dem FastAPI-Backend.
     *
     * @return array|\WP_Error Dekodierte Backend-Antwort oder ein Fehlerobjekt.
     */
    public function getAudioInsights(string $task_id)
    {
        $task_id = trim($task_id);

        if ($task_id === '') {
            return new \WP_Error(
                'audiolinter_invalid_task_id',
                'Die uebergebene Task-ID ist ungueltig.'
            );
        }

        return $this->makeRequest('/api/v1/status/' . rawurlencode($task_id));
    }

    /**
     * Liefert Plan- und Tagesnutzung der aktuellen Site.
     *
     * @return array|\WP_Error
     */
    public function getAccountUsage()
    {
        return $this->makeRequest('/api/v1/account/usage');
    }

    /**
     * Laesst das Backend eine Checkout-URL fuer das eigene Konto erzeugen.
     *
     * Frueher lag die Checkout-URL als statischer Wert in den Plugin-Settings.
     * Das war doppelt kaputt: leer gelassen war der Upgrade-Button tot, und
     * ausgefuellt fehlte `checkout[custom][api_key]`, ohne das der Webhook die
     * Zahlung keinem Konto zuordnen kann. Das Backend erzeugt die URL jetzt
     * selbst und haengt die Zuordnung an (AUD-E-002).
     *
     * @param string $plan       'pro_monthly' oder 'pro_yearly'.
     * @param string $email      Rechnungs-E-Mail (nur genutzt, wenn das Konto keine hat).
     * @param string $successUrl Rueckkehrziel nach erfolgreicher Zahlung.
     *
     * @return array|\WP_Error Dekodierte Backend-Antwort oder ein Fehlerobjekt.
     */
    public function createCheckout(string $plan, string $email, string $successUrl)
    {
        $plan = trim($plan);
        if (!in_array($plan, array('pro_monthly', 'pro_yearly'), true)) {
            return new \WP_Error(
                'audiolinter_invalid_plan',
                'Der angeforderte Tarif ist unbekannt.',
                array('status' => 400)
            );
        }

        return $this->makeRequest(
            '/api/v1/billing/create-checkout',
            array(
                'method' => 'POST',
                'body' => wp_json_encode(
                    array(
                        'plan' => $plan,
                        'email' => $email,
                        'api_key' => $this->apiKey,
                        'success_url' => $successUrl,
                        'source' => 'wordpress_plugin',
                    )
                ),
            )
        );
    }

    /**
     * Initialisiert eine neue Upload-Session fuer den direkten Storage-Upload.
     *
     * @return array|\WP_Error Dekodierte Backend-Antwort oder ein Fehlerobjekt.
     */
    public function initUploadSession(
        int $postId,
        string $filename,
        int $fileSizeBytes,
        string $mimeType
    ) {
        if ($postId <= 0) {
            return new \WP_Error(
                'audiolinter_invalid_post_id',
                'Die uebergebene Beitrag-ID ist ungueltig.',
                array('status' => 400)
            );
        }

        if ($filename === '' || $fileSizeBytes <= 0 || $mimeType === '') {
            return new \WP_Error(
                'audiolinter_invalid_upload_metadata',
                'Die Upload-Metadaten sind unvollstaendig.',
                array('status' => 400)
            );
        }

        return $this->makeRequest(
            '/api/v1/uploads/init',
            array(
                'method' => 'POST',
                'body' => wp_json_encode(
                    array(
                        'post_id' => $postId,
                        'filename' => $filename,
                        'file_size_bytes' => $fileSizeBytes,
                        'mime_type' => $mimeType,
                    )
                ),
            )
        );
    }

    /**
     * Importiert eine bereits in WordPress vorhandene Mediathek-Datei in den Upload-Flow.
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
        if ($postId <= 0 || $sourceUrl === '' || $filename === '' || $fileSizeBytes <= 0 || $mimeType === '') {
            return new \WP_Error(
                'audiolinter_invalid_media_import_request',
                'Die Angaben fuer den Mediathek-Import sind unvollstaendig.',
                array('status' => 400)
            );
        }

        return $this->makeRequest(
            '/api/v1/uploads/import-media',
            array(
                'method' => 'POST',
                // The backend downloads the media file from the WordPress site
                // and streams it into object storage synchronously, so this call
                // can take much longer than the 10s default — large episodes
                // otherwise time out at the proxy and surface as
                // "The media library file could not be imported."
                'timeout' => 120,
                'body' => wp_json_encode(
                    array(
                        'post_id' => $postId,
                        'source_url' => $sourceUrl,
                        'filename' => $filename,
                        'file_size_bytes' => $fileSizeBytes,
                        'mime_type' => $mimeType,
                    )
                ),
            )
        );
    }

    /**
     * Fordert presigned Part-URLs fuer einen Multipart-Upload an.
     *
     * @param string $uploadSessionId Die serverseitige Upload-Session-ID.
     * @param array  $partNumbers     Die anzufordernden Partnummern.
     *
     * @return array|\WP_Error
     */
    public function getUploadPartUrls(string $uploadSessionId, array $partNumbers)
    {
        $uploadSessionId = trim($uploadSessionId);
        if ($uploadSessionId === '' || empty($partNumbers)) {
            return new \WP_Error(
                'audiolinter_invalid_upload_request',
                'Die Upload-Session oder Partliste ist ungueltig.',
                array('status' => 400)
            );
        }

        return $this->makeRequest(
            '/api/v1/uploads/' . rawurlencode($uploadSessionId) . '/parts',
            array(
                'method' => 'POST',
                'body' => wp_json_encode(
                    array(
                        'part_numbers' => array_values($partNumbers),
                    )
                ),
            )
        );
    }

    /**
     * Markiert einen Multipart-Upload im Backend als abgeschlossen.
     *
     * @param string $uploadSessionId Die serverseitige Upload-Session-ID.
     * @param array  $parts           Liste der abgeschlossenen Upload-Parts mit ETags.
     *
     * @return array|\WP_Error
     */
    public function completeUploadSession(string $uploadSessionId, array $parts)
    {
        $uploadSessionId = trim($uploadSessionId);
        if ($uploadSessionId === '' || empty($parts)) {
            return new \WP_Error(
                'audiolinter_invalid_upload_completion',
                'Die Upload-Abschlussdaten sind ungueltig.',
                array('status' => 400)
            );
        }

        return $this->makeRequest(
            '/api/v1/uploads/' . rawurlencode($uploadSessionId) . '/complete',
            array(
                'method' => 'POST',
                'body' => wp_json_encode(
                    array(
                        'parts' => array_values($parts),
                    )
                ),
            )
        );
    }

    /**
     * Bricht eine Upload-Session serverseitig ab.
     *
     * @return array|\WP_Error
     */
    public function abortUploadSession(string $uploadSessionId)
    {
        $uploadSessionId = trim($uploadSessionId);
        if ($uploadSessionId === '') {
            return new \WP_Error(
                'audiolinter_invalid_upload_session',
                'Die Upload-Session-ID ist ungueltig.',
                array('status' => 400)
            );
        }

        return $this->makeRequest(
            '/api/v1/uploads/' . rawurlencode($uploadSessionId) . '/abort',
            array(
                'method' => 'POST',
                'body' => wp_json_encode(new \stdClass()),
            )
        );
    }

    /**
     * Startet eine Analyse anhand einer bereits hochgeladenen Upload-Session.
     *
     * @return array|\WP_Error
     */
    public function startAnalysisFromUploadSession(
        string $uploadSessionId,
        string $webhookUrl,
        string $webhookToken
    ) {
        $uploadSessionId = trim($uploadSessionId);
        if ($uploadSessionId === '') {
            return new \WP_Error(
                'audiolinter_invalid_upload_session',
                'Die Upload-Session-ID ist ungueltig.',
                array('status' => 400)
            );
        }

        return $this->makeRequest(
            '/api/v1/analyses/from-upload',
            array(
                'method' => 'POST',
                'body' => wp_json_encode(
                    array(
                        'upload_session_id' => $uploadSessionId,
                        'webhook_url' => $webhookUrl,
                        'webhook_token' => $webhookToken,
                        'webhook_signature_version' => self::WEBHOOK_SIGNATURE_VERSION,
                    )
                ),
            )
        );
    }

    /**
     * Fuehrt eine HTTP-Anfrage gegen das FastAPI-Backend aus.
     *
     * Die Methode verwaltet zentrale Header, Authentifizierung, Timeouts und die
     * Fehlerbehandlung fuer Verbindungsprobleme sowie Gateway-Timeouts.
     *
     * @param string $endpoint Relativer API-Pfad ab Basis-URL.
     * @param array  $args     Optionale Request-Argumente wie Methode, Body oder Timeout.
     *
     * @return array|\WP_Error Dekodierte JSON-Antwort oder ein Fehlerobjekt.
     */
    private function makeRequest(string $endpoint, array $args = array())
    {
        $configurationError = $this->validateConfiguration();
        if (is_wp_error($configurationError)) {
            return $configurationError;
        }

        $method = isset($args['method']) && is_string($args['method'])
            ? strtoupper($args['method'])
            : 'GET';

        if (!in_array($method, array('GET', 'POST'), true)) {
            return new \WP_Error(
                'audiolinter_invalid_http_method',
                'Die angeforderte HTTP-Methode wird nicht unterstuetzt.'
            );
        }

        $requestArgs = $args;
        unset($requestArgs['method']);

        $requestArgs = wp_parse_args(
            $requestArgs,
            array(
                'timeout' => 10,
                'headers' => array(),
            )
        );

        $requestArgs['headers'] = array_merge(
            $this->buildBackendHeaders(
                array(
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                )
            ),
            is_array($requestArgs['headers']) ? $requestArgs['headers'] : array()
        );

        $url = $this->baseUrl . '/' . ltrim($endpoint, '/');

        $response = $method === 'POST'
            ? wp_remote_post($url, $requestArgs)
            : wp_remote_get($url, $requestArgs);

        if (is_wp_error($response)) {
            $this->logClientEvent(
                'backend_request_failed',
                array(
                    'method' => $method,
                    'url' => $url,
                    'wp_error' => $response->get_error_message(),
                )
            );

            return new \WP_Error(
                'audiolinter_api_request_failed',
                'Die Verbindung zum AudioLinter-Backend ist fehlgeschlagen.',
                array(
                    'status' => 502,
                    'details' => $response->get_error_message(),
                )
            );
        }

        $statusCode = (int) wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);

        if (in_array($statusCode, array(502, 504), true)) {
            $this->logClientEvent(
                'backend_gateway_timeout',
                array(
                    'method' => $method,
                    'url' => $url,
                    'status_code' => $statusCode,
                )
            );

            return new \WP_Error(
                'audiolinter_api_gateway_timeout',
                'Das AudioLinter-Backend ist aktuell nicht erreichbar. Bitte spaeter erneut versuchen.',
                array(
                    'status' => $statusCode,
                )
            );
        }

        if ($statusCode < 200 || $statusCode >= 300) {
            $this->logClientEvent(
                'backend_http_error',
                array(
                    'method' => $method,
                    'url' => $url,
                    'status_code' => $statusCode,
                    'backend_error_code' => $this->extractErrorCode($body),
                )
            );

            return $this->mapHttpError($statusCode, $body);
        }

        if ($body === '') {
            return array();
        }

        $decodedBody = json_decode($body, true);

        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decodedBody)) {
            $this->logClientEvent(
                'backend_invalid_json',
                array(
                    'method' => $method,
                    'url' => $url,
                    'json_error' => json_last_error_msg(),
                )
            );

            return new \WP_Error(
                'audiolinter_api_invalid_json',
                'Das AudioLinter-Backend hat eine ungueltige JSON-Antwort geliefert.',
                array(
                    'status' => $statusCode,
                )
            );
        }

        return $decodedBody;
    }

    /**
     * Validiert die benoetigte Backend-Konfiguration.
     */
    private function validateConfiguration()
    {
        if ($this->baseUrl === '') {
            $this->logClientEvent('backend_configuration_missing', array('field' => 'base_url'));

            return new \WP_Error(
                'audiolinter_missing_api_url',
                'Die AudioLinter API-URL ist nicht konfiguriert.'
            );
        }

        if ($this->apiKey === '') {
            $this->logClientEvent('backend_configuration_missing', array('field' => 'api_key'));

            return new \WP_Error(
                'audiolinter_missing_api_key',
                'Der AudioLinter API-Key ist nicht konfiguriert.'
            );
        }

        return true;
    }

    /**
     * Baut die Standard-Header fuer serverseitige Requests an das Backend.
     *
     * Das FastAPI-Backend bindet API-Keys an die anfragende Site via Origin/Referer.
     * Diese Header muessen daher auch bei WordPress-Server-zu-Server-Requests gesetzt sein.
     *
     * @param array<string, string> $headers Zusätzliche oder überschreibende Header.
     *
     * @return array<string, string>
     */
    private function buildBackendHeaders(array $headers = array()): array
    {
        $siteUrl = home_url('/');

        return array_merge(
            array(
                'X-API-Key' => $this->apiKey,
                'Origin' => $siteUrl,
                'Referer' => $siteUrl,
            ),
            $headers
        );
    }

    /**
     * Uebersetzt bekannte Backend-HTTP-Status in praezise WordPress-Fehlerobjekte.
     *
     * @param int    $statusCode Der HTTP-Statuscode des Backends.
     * @param string $body        Der rohe Antwort-Body des Backends.
     *
     * @return \WP_Error Das gemappte Fehlerobjekt.
     */
    private function mapHttpError(int $statusCode, string $body): \WP_Error
    {
        $errorMessage = $this->extractErrorMessage($body);
        $backendErrorCode = $this->extractErrorCode($body);

        if ($statusCode === self::HTTP_STATUS_QUOTA_EXCEEDED) {
            return new \WP_Error(
                'audiolinter_quota_exceeded',
                $errorMessage !== ''
                    ? $errorMessage
                    : 'Das AudioLinter-Kontingent wurde aufgebraucht.',
                array(
                    'status' => $statusCode,
                    'body' => $body,
                    'backend_error_code' => $backendErrorCode,
                )
            );
        }

        if ($backendErrorCode === self::API_ERROR_CODE_VIRUS_FOUND) {
            return new \WP_Error(
                'audiolinter_virus_found',
                $errorMessage !== ''
                    ? $errorMessage
                    : 'Die hochgeladene Audiodatei wurde aus Sicherheitsgruenden abgelehnt.',
                array(
                    'status' => $statusCode,
                    'body' => $body,
                    'backend_error_code' => $backendErrorCode,
                )
            );
        }

        return new \WP_Error(
            'audiolinter_api_http_error',
            $errorMessage !== ''
                ? $errorMessage
                : 'Das AudioLinter-Backend hat einen unerwarteten HTTP-Status zurueckgegeben.',
            array(
                'status' => $statusCode,
                'body' => $body,
                'backend_error_code' => $backendErrorCode,
            )
        );
    }

    /**
     * Extrahiert nach Moeglichkeit eine menschenlesbare Fehlermeldung aus dem JSON-Body.
     *
     * @param string $body Der rohe Antwort-Body des Backends.
     *
     * @return string Die extrahierte Fehlermeldung oder ein leerer String.
     */
    private function extractErrorMessage(string $body): string
    {
        if ($body === '') {
            return '';
        }

        $decodedBody = json_decode($body, true);

        if (!is_array($decodedBody)) {
            return '';
        }

        if (isset($decodedBody['message']) && is_string($decodedBody['message'])) {
            return trim($decodedBody['message']);
        }

        if (isset($decodedBody['detail']) && is_string($decodedBody['detail'])) {
            return trim($decodedBody['detail']);
        }

        if (
            isset($decodedBody['detail']) &&
            is_array($decodedBody['detail']) &&
            isset($decodedBody['detail']['message']) &&
            is_string($decodedBody['detail']['message'])
        ) {
            return trim($decodedBody['detail']['message']);
        }

        return '';
    }

    /**
     * Extrahiert einen strukturierten Backend-Fehlercode aus dem JSON-Body.
     */
    private function extractErrorCode(string $body): string
    {
        if ($body === '') {
            return '';
        }

        $decodedBody = json_decode($body, true);

        if (!is_array($decodedBody)) {
            return '';
        }

        if (
            isset($decodedBody['detail']) &&
            is_array($decodedBody['detail']) &&
            isset($decodedBody['detail']['error_code']) &&
            is_string($decodedBody['detail']['error_code'])
        ) {
            return trim($decodedBody['detail']['error_code']);
        }

        if (isset($decodedBody['error_code']) && is_string($decodedBody['error_code'])) {
            return trim($decodedBody['error_code']);
        }

        return '';
    }

    /**
     * Schreibt strukturierte Plugin-Logs fuer Backend-Kommunikation.
     *
     * @param string               $event   Kurzname des Ereignisses.
     * @param array<string,scalar> $context Strukturierter Kontext fuer Support und Betrieb
     *                                      (Werte werden per sprintf %s serialisiert).
     */
    private function logClientEvent(string $event, array $context = array()): void
    {
        if (!defined('WP_DEBUG') || !WP_DEBUG) {
            return;
        }

        $parts = array('AudioLinter API Client:', $event);

        foreach ($context as $key => $value) {
            if ($value === '') {
                continue;
            }

            $parts[] = sprintf('%s=%s', $key, $value);
        }

        error_log(implode(' ', $parts)); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- WP_DEBUG-gated support logging.
    }
}
