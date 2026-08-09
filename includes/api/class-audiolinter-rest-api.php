<?php

declare(strict_types=1);

namespace AudioLinter\Api;

use AudioLinter\Core\DataManager;
use AudioLinter\Services\UploadService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

// Prevent direct file access (WP-06).
defined( 'ABSPATH' ) || exit;

/**
 * Kapselt die WordPress-REST-API und AJAX-Endpunkte des AudioLinter-Plugins.
 */
class RestApi
{
    /**
     * Meta-Key fuer den Abschlussstatus einer Verarbeitung.
     *
     * @var string
     */
    private const COMPLETION_META_KEY = '_audiolinter_processing_state';

    /**
     * API-Client fuer die Kommunikation mit dem FastAPI-Backend.
     *
     * @var ApiClient
     */
    private ApiClient $apiClient;

    /**
     * Upload-Service fuer den neuen storage-basierten Upload-Flow.
     *
     * @var UploadService
     */
    private UploadService $uploadService;

    /**
     * Zentrale Datenzugriffsschicht des Plugins.
     *
     * @var DataManager
     */
    private DataManager $dataManager;

    /**
     * Initialisiert die REST-API-Klasse mit einem API-Client.
     *
     * @param ApiClient     $apiClient     Der zentral verwendete API-Client.
     * @param UploadService $uploadService Upload-Service fuer den neuen Flow.
     * @param DataManager   $dataManager   Zentrale Datenzugriffsschicht.
     */
    public function __construct(
        ApiClient $apiClient,
        UploadService $uploadService,
        DataManager $dataManager
    ) {
        $this->apiClient = $apiClient;
        $this->uploadService = $uploadService;
        $this->dataManager = $dataManager;
    }

    /**
     * Registriert alle REST-Routen des Plugins.
     */
    public function registerRoutes(): void
    {
        register_rest_route(
            'audiolinter/v1',
            '/save',
            array(
                'methods' => 'POST',
                'callback' => array($this, 'handleSaveResult'),
                'permission_callback' => array($this, 'canSaveResult'),
            )
        );

        register_rest_route(
            'audiolinter/v1',
            '/save-qc-result',
            array(
                'methods' => 'POST',
                'callback' => array($this, 'handleSaveResult'),
                'permission_callback' => array($this, 'canSaveResult'),
            )
        );

        register_rest_route(
            'audiolinter/v1',
            '/webhook',
            array(
                'methods' => 'POST',
                'callback' => array($this, 'handleWebhook'),
                'permission_callback' => '__return_true',
            )
        );

        register_rest_route(
            'audiolinter/v1',
            '/post-target',
            array(
                'methods' => 'POST',
                'callback' => array($this, 'handleSetPostTarget'),
                'permission_callback' => array($this, 'canEditPosts'),
            )
        );

        register_rest_route(
            'audiolinter/v1',
            '/bulk-status',
            array(
                'methods' => 'GET',
                'callback' => array($this, 'handleBulkStatus'),
                'permission_callback' => array($this, 'canEditPosts'),
            )
        );

        register_rest_route(
            'audiolinter/v1',
            '/task-status',
            array(
                'methods' => 'GET',
                'callback' => array($this, 'handleTaskStatus'),
                'permission_callback' => array($this, 'canEditPosts'),
            )
        );

        register_rest_route(
            'audiolinter/v1',
            '/diagnostics/backend-check',
            array(
                'methods' => 'GET',
                'callback' => array($this, 'handleBackendDiagnostic'),
                'permission_callback' => array($this, 'canManageOptions'),
            )
        );

        register_rest_route(
            'audiolinter/v1',
            '/account/usage',
            array(
                'methods' => 'GET',
                'callback' => array($this, 'handleAccountUsage'),
                'permission_callback' => array($this, 'canManageOptions'),
            )
        );

        register_rest_route(
            'audiolinter/v1',
            '/download-fixed',
            array(
                'methods' => 'GET',
                'callback' => array($this, 'handleDownloadFixedAudio'),
                'permission_callback' => array($this, 'canEditPosts'),
            )
        );

        register_rest_route(
            'audiolinter/v1',
            '/download-fixed-url',
            array(
                'methods' => 'GET',
                'callback' => array($this, 'handleFixedAudioPlaybackUrl'),
                'permission_callback' => array($this, 'canEditPosts'),
            )
        );

        register_rest_route(
            'audiolinter/v1',
            '/uploads/init',
            array(
                'methods' => 'POST',
                'callback' => array($this, 'handleInitUploadSession'),
                'permission_callback' => array($this, 'canEditPosts'),
            )
        );

        register_rest_route(
            'audiolinter/v1',
            '/uploads/import-media',
            array(
                'methods' => 'POST',
                'callback' => array($this, 'handleImportMediaUpload'),
                'permission_callback' => array($this, 'canEditPosts'),
            )
        );

        register_rest_route(
            'audiolinter/v1',
            '/uploads/parts',
            array(
                'methods' => 'POST',
                'callback' => array($this, 'handleGetUploadPartUrls'),
                'permission_callback' => array($this, 'canEditPosts'),
            )
        );

        register_rest_route(
            'audiolinter/v1',
            '/uploads/complete',
            array(
                'methods' => 'POST',
                'callback' => array($this, 'handleCompleteUploadSession'),
                'permission_callback' => array($this, 'canEditPosts'),
            )
        );

        register_rest_route(
            'audiolinter/v1',
            '/uploads/abort',
            array(
                'methods' => 'POST',
                'callback' => array($this, 'handleAbortUploadSession'),
                'permission_callback' => array($this, 'canEditPosts'),
            )
        );

        register_rest_route(
            'audiolinter/v1',
            '/uploads/analyze',
            array(
                'methods' => 'POST',
                'callback' => array($this, 'handleStartUploadAnalysis'),
                'permission_callback' => array($this, 'canEditPosts'),
            )
        );

        register_rest_route(
            'audiolinter/v1',
            '/trigger-fix',
            array(
                'methods' => 'POST',
                'callback' => array($this, 'handleTriggerFix'),
                'permission_callback' => array($this, 'canEditPosts'),
            )
        );

        register_rest_route(
            'audiolinter/v1',
            '/fixes/reanalyze',
            array(
                'methods' => 'POST',
                'callback' => array($this, 'handleReanalyzeFixedAudio'),
                'permission_callback' => array($this, 'canEditPosts'),
            )
        );

        register_rest_route(
            'audiolinter/v1',
            '/tasks/cancel',
            array(
                'methods' => 'POST',
                'callback' => array($this, 'handleCancelTask'),
                'permission_callback' => array($this, 'canEditPosts'),
            )
        );

        register_rest_route(
            'audiolinter/v1',
            '/fixes/insert-into-media',
            array(
                'methods' => 'POST',
                'callback' => array($this, 'handleInsertFixedIntoMedia'),
                'permission_callback' => array($this, 'canEditPosts'),
            )
        );

        // Upgrading changes what the site pays, so it needs the capability that
        // owns the licence — not merely edit_posts, which every author has.
        register_rest_route(
            'audiolinter/v1',
            '/billing/checkout',
            array(
                'methods' => 'POST',
                'callback' => array($this, 'handleCreateCheckout'),
                'permission_callback' => array($this, 'canManageOptions'),
            )
        );

        register_rest_route(
            'audiolinter/v1',
            '/webhook-token/rotate',
            array(
                'methods' => 'POST',
                'callback' => array($this, 'handleRotateWebhookToken'),
                'permission_callback' => array($this, 'canManageOptions'),
            )
        );
    }

    /**
     * Erzeugt den Webhook-Token neu.
     *
     * Ohne diesen Weg liess sich ein einmal offengelegter Token nur per
     * Datenbankeingriff wechseln — auf Managed Hosting ohne WP-CLI faktisch
     * gar nicht (SEC-14).
     *
     * @param WP_REST_Request $request Die aktuelle REST-Anfrage.
     *
     * @return WP_REST_Response Die REST-Antwort mit dem neuen Token.
     */
    public function handleRotateWebhookToken(WP_REST_Request $request): WP_REST_Response
    {
        unset($request);

        return new WP_REST_Response(
            array(
                'success' => true,
                'webhook_token' => $this->dataManager->rotateWebhookToken(),
                'message' => __('A new webhook token has been generated.', 'audiolinter'),
            ),
            200
        );
    }

    /**
     * Laesst das Backend eine Checkout-URL fuer dieses Konto erzeugen.
     *
     * Ersetzt die frueheren statischen Checkout-URLs aus den Plugin-Settings:
     * leer gelassen war der Upgrade-Button tot, und ein handgepflegter Wert
     * trug nicht die Konto-Zuordnung, die der Webhook zwingend braucht
     * (AUD-E-002, siehe docs/plugin-settings-policy.md).
     *
     * @param WP_REST_Request $request Die aktuelle REST-Anfrage.
     *
     * @return WP_REST_Response Die REST-Antwort.
     */
    public function handleCreateCheckout(WP_REST_Request $request): WP_REST_Response
    {
        $this->assertLegalConsentGranted();

        $plan = (string) $request->get_param('plan');
        if ($plan === '') {
            $plan = 'pro_monthly';
        }

        $adminEmail = get_option('admin_email', '');
        $email = is_string($adminEmail) ? trim($adminEmail) : '';

        $response = $this->apiClient->createCheckout(
            $plan,
            $email,
            admin_url('admin.php?page=audiolinter-settings')
        );

        if (is_wp_error($response)) {
            return $this->errorToRestResponse($response);
        }

        $checkoutUrl = isset($response['checkout_url']) && is_string($response['checkout_url'])
            ? $response['checkout_url']
            : '';

        if ($checkoutUrl === '') {
            return new WP_REST_Response(
                array(
                    'success' => false,
                    'message' => __(
                        'The upgrade page could not be prepared. Please try again in a moment.',
                        'audiolinter'
                    ),
                ),
                502
            );
        }

        return new WP_REST_Response(
            array(
                'success' => true,
                'checkout_url' => $checkoutUrl,
            ),
            200
        );
    }

    /**
     * Prueft, ob der aktuelle Benutzer Beitraege bearbeiten darf.
     *
     * @param WP_REST_Request $request Die aktuelle REST-Anfrage.
     *
     * @return bool True bei ausreichenden Rechten.
     */
    public function canEditPosts(WP_REST_Request $request): bool
    {
        unset($request);

        return current_user_can('edit_posts');
    }

    /**
     * Prueft, ob der aktuelle Benutzer Plugin-Diagnosen ausfuehren darf.
     *
     * @param WP_REST_Request $request Die aktuelle REST-Anfrage.
     *
     * @return bool True bei ausreichenden Rechten.
     */
    public function canManageOptions(WP_REST_Request $request): bool
    {
        unset($request);

        return current_user_can('manage_options');
    }

    /**
     * Prueft, ob ein QC-Ergebnis fuer den angegebenen Beitrag gespeichert werden darf.
     *
     * @param WP_REST_Request $request Die aktuelle REST-Anfrage.
     *
     * @return bool True bei ausreichenden Rechten.
     */
    public function canSaveResult(WP_REST_Request $request): bool
    {
        if (!current_user_can('edit_posts')) {
            return false;
        }

        $postId = (int) $request->get_param('post_id');

        if ($postId > 0 && !current_user_can('edit_post', $postId)) {
            return false;
        }

        return true;
    }

    /**
     * Speichert das Analyseergebnis fuer einen Beitrag.
     *
     * @param WP_REST_Request $request Die aktuelle REST-Anfrage.
     *
     * @return WP_REST_Response Die REST-Antwort.
     */
    public function handleSaveResult(WP_REST_Request $request): WP_REST_Response
    {
        $payload = $request->get_json_params();

        $postId = isset($payload['post_id']) ? (int) $payload['post_id'] : 0;
        $qcResult = $payload['qc_result'] ?? null;
        $fixResult = $payload['fix_result'] ?? null;
        $clearPending = !empty($payload['clear_pending']);

        if ($postId <= 0) {
            return new WP_REST_Response(array('message' => 'Invalid post_id.'), 400);
        }

        // The editor persists the fix artifact on its own (without metrics)
        // right after the repair succeeds, so fix_result alone is a valid save.
        $hasValidFixResult = is_array($fixResult)
            && isset($fixResult['status'])
            && $fixResult['status'] === 'success'
            && !empty($fixResult['fixed_file'])
            && is_string($fixResult['fixed_file']);

        if (!is_array($qcResult) && !$hasValidFixResult) {
            return new WP_REST_Response(
                array('message' => 'Invalid qc_result payload.'),
                400
            );
        }

        if (isset($payload['file_url']) && !empty($payload['file_url'])) {
            $this->dataManager->setAudioFile($postId, (string) $payload['file_url']);
        }

        if ($hasValidFixResult) {
            $this->dataManager->setFixArtifact($postId, $fixResult);
        }

        if (!is_array($qcResult)) {
            return new WP_REST_Response(
                array(
                    'success' => true,
                    'post_id' => $postId,
                ),
                200
            );
        }

        $this->dataManager->setQcData($postId, $qcResult);

        $existingFixArtifact = $this->dataManager->getFixArtifact($postId);
        if (!empty($existingFixArtifact['fixed_file'])) {
            $this->dataManager->setFixArtifact(
                $postId,
                array(
                    'fix_status' => 'fixed',
                )
            );
        }

        if (
            $clearPending
            || (isset($qcResult['status']) && $qcResult['status'] !== 'processing')
        ) {
            $this->markProcessingCompleted($postId);
            $this->dataManager->clearPendingTask($postId);
        } else {
            $this->clearProcessingCompleted($postId);
        }

        return new WP_REST_Response(
            array(
                'success' => true,
                'post_id' => $postId,
            ),
            200
        );
    }

    /**
     * Verarbeitet Backend-Webhooks, validiert Signatur und verhindert doppelte Verarbeitung.
     *
     * @param WP_REST_Request $request Die aktuelle REST-Anfrage.
     *
     * @return WP_REST_Response|WP_Error Die REST-Antwort oder ein Fehler.
     */
    public function handleWebhook(WP_REST_Request $request)
    {
        if (!$this->isValidWebhookSignature($request)) {
            return new WP_Error(
                'rest_forbidden',
                'Invalid Signature',
                array('status' => 401)
            );
        }

        $params = $request->get_json_params();
        $receivedToken = isset($params['token'])
            ? sanitize_text_field((string) $params['token'])
            : '';
        $expectedToken = $this->dataManager->getWebhookToken();

        if (
            $receivedToken === ''
            || $expectedToken === ''
            || !hash_equals($expectedToken, $receivedToken)
        ) {
            return new WP_Error(
                'rest_forbidden',
                'Invalid Token',
                array('status' => 401)
            );
        }

        $postId = isset($params['post_id']) ? (int) $params['post_id'] : 0;
        $resultData = $params['result'] ?? null;

        if ($postId <= 0) {
            return new WP_REST_Response(array('message' => 'Invalid post_id.'), 400);
        }

        if ($this->isProcessingCompleted($postId)) {
            return new WP_REST_Response(
                array(
                    'success' => true,
                    'post_id' => $postId,
                    'duplicate' => true,
                ),
                200
            );
        }

        if ($resultData !== null && !is_array($resultData)) {
            return new WP_REST_Response(array('message' => 'Invalid result payload.'), 400);
        }

        if (is_array($resultData)) {
            $this->dataManager->setQcData($postId, $resultData);
            $existingFixArtifact = $this->dataManager->getFixArtifact($postId);
            if (!empty($existingFixArtifact['fixed_file'])) {
                $this->dataManager->setFixArtifact(
                    $postId,
                    array(
                        'fix_status' => 'fixed',
                    )
                );
            }
            $this->markProcessingCompleted($postId);
            $this->dataManager->clearPendingTask($postId);
        }

        if (
            isset($params['fix_result']) &&
            is_array($params['fix_result']) &&
            isset($params['fix_result']['status']) &&
            $params['fix_result']['status'] === 'success' &&
            isset($params['fix_result']['fixed_file'])
        ) {
            $this->dataManager->setFixArtifact($postId, $params['fix_result']);
            $this->markProcessingCompleted($postId);
            $this->dataManager->clearPendingTask($postId);
        }

        return new WP_REST_Response(array('success' => true, 'post_id' => $postId), 200);
    }

    /**
     * Speichert eine ausstehende Task-ID ueber den klassischen AJAX-Endpunkt.
     */
    public function handleSavePendingTask(): void
    {
        // CSRF protection: this cookie-authenticated admin-ajax endpoint requires
        // a valid action-scoped nonce, not just a capability check (WP-02).
        check_ajax_referer('audiolinter_pending_task', 'nonce');

        if (!current_user_can('upload_files')) {
            wp_send_json_error(array('message' => 'Not authorized'), 403);
        }

        $taskId = isset($_POST['task_id']) ? sanitize_text_field(wp_unslash($_POST['task_id'])) : '';
        $actionType = isset($_POST['action_type']) ? sanitize_text_field(wp_unslash($_POST['action_type'])) : '';
        $postId = isset($_POST['post_id']) ? (int) $_POST['post_id'] : 0;
        $pendingPostId = isset($_POST['pending_post_id']) ? (int) $_POST['pending_post_id'] : 0;

        // Ownership check (AUD-C-001). `upload_files` above is a site-wide
        // capability: every Author holds it, so on its own it let one user write
        // pending-task meta onto a post belonging to someone else. handleTriggerFix
        // already guards this (WP-01) — this handler was missed. Whichever id the
        // write below actually targets is the one that has to be editable.
        $targetPostId = $postId > 0 ? $postId : $pendingPostId;
        if ($targetPostId > 0) {
            $this->assertEditablePost($targetPostId);
        }

        if ($taskId !== '' && in_array($actionType, array('analyze', 'fix'), true)) {
            if ($postId > 0) {
                $this->clearProcessingCompleted($postId);
                $this->dataManager->setPendingTask($taskId, $actionType, $postId);
            } else {
                $this->dataManager->setPendingTask($taskId, $actionType, 0, $pendingPostId);
            }
        }

        wp_send_json_success();
    }

    /**
     * Speichert das Ziel eines einzelnen Beitrags.
     *
     * @param WP_REST_Request $request Die aktuelle REST-Anfrage.
     */
    public function handleSetPostTarget(WP_REST_Request $request): void
    {
        $payload = $request->get_json_params();
        $postId = isset($payload['post_id']) ? (int) $payload['post_id'] : 0;

        if ($postId <= 0) {
            wp_send_json_error(array('message' => 'Die uebergebene Beitrag-ID ist ungueltig.'), 400);
        }

        $this->assertEditablePost($postId);

        $target = isset($payload['target']) && is_string($payload['target'])
            ? $this->dataManager->sanitizeTarget($payload['target'])
            : '';
        $this->dataManager->setTargetForPost($postId, $target);

        wp_send_json_success(
            array('target' => $this->dataManager->getTargetForPost($postId))
        );
    }

    /**
     * Stoesst einen Audio-Fix fuer einen Beitrag an.
     *
     * @param WP_REST_Request $request Die aktuelle REST-Anfrage.
     */
    public function handleTriggerFix(WP_REST_Request $request): void
    {
        $payload = $request->get_json_params();
        $postId = isset($payload['post_id']) ? (int) $payload['post_id'] : 0;
        $attachmentId = isset($payload['attachment_id']) ? (int) $payload['attachment_id'] : 0;
        $uploadSessionId = $this->dataManager->getUploadSessionId($postId);
        $webhookConfig = $this->dataManager->getWebhookConfig();

        if ($postId <= 0) {
            wp_send_json_error(array('message' => 'Die uebergebene Beitrag-ID ist ungueltig.'), 400);
        }

        // Ownership check: without it any user with the edit_posts capability could
        // trigger a fix (and burn quota) on a post they do not own (WP-01).
        $this->assertEditablePost($postId);

        $this->assertLegalConsentGranted();

        // A caller may name the target for this one file; otherwise the
        // attachment's stored override applies, and failing that the site
        // default. Whatever it resolves to is persisted, so the result card
        // and a later re-check judge the file against the same numbers it was
        // repaired to.
        $requestedTarget = isset($payload['target']) && is_string($payload['target'])
            ? $this->dataManager->sanitizeTarget($payload['target'])
            : '';
        if ($requestedTarget !== '') {
            $this->dataManager->setTargetForPost($postId, $requestedTarget);
        }
        $target = $requestedTarget !== ''
            ? $requestedTarget
            : $this->dataManager->getTargetForPost($postId);

        if ($uploadSessionId !== '') {
            $result = $this->apiClient->startAudioFixFromUploadSession(
                $uploadSessionId,
                is_string($webhookConfig['url']) ? $webhookConfig['url'] : '',
                is_string($webhookConfig['token']) ? $webhookConfig['token'] : '',
                $target
            );
        } else {
            // Without an upload session there is nothing in cloud storage to
            // repair. This used to fall back to POST /api/v1/fix with just an
            // attachment id — a route from before storage uploads existed,
            // which now answers 422 with a field-validation list. The user saw
            // a technical error instead of being told what to do.
            wp_send_json_error(
                array(
                    'message' => 'Für diesen Beitrag liegt keine aktuelle Analyse vor. '
                        . 'Bitte analysiere die Datei erneut und starte den Fix danach.',
                ),
                409
            );
        }

        if (is_wp_error($result)) {
            $this->logRestEvent(
                'trigger_fix_error',
                array(
                    'post_id' => (string) $postId,
                    'upload_session' => $uploadSessionId,
                    'attachment_id' => (string) $attachmentId,
                    'error_code' => (string) $result->get_error_code(),
                )
            );

            $this->sendApiErrorResponse($result);
        }

        $taskId = isset($result['task_id']) ? sanitize_text_field((string) $result['task_id']) : '';

        if ($taskId !== '') {
            $this->clearProcessingCompleted($postId);
            $this->dataManager->setPendingTask($taskId, 'fix', $postId);
            $this->dataManager->setFixArtifact(
                $postId,
                array(
                    'fix_status' => 'fixing',
                    'upload_session_id' => $uploadSessionId,
                )
            );
        }

        // Reaching here means an upload session existed — the branch above is
        // the only other way out, and it returns.
        $result['post_id'] = $postId;
        $result['attachment_id'] = $attachmentId;
        $result['upload_session_id'] = $uploadSessionId;

        wp_send_json_success($result);
    }

    /**
     * Startet die direkte Reanalyse des aktuellen Fix-Artefakts.
     *
     * @param WP_REST_Request $request Die aktuelle REST-Anfrage.
     */
    public function handleReanalyzeFixedAudio(WP_REST_Request $request): void
    {
        $payload = $request->get_json_params();
        $postId = isset($payload['post_id']) ? (int) $payload['post_id'] : 0;

        $this->assertEditablePost($postId);
        $this->assertLegalConsentGranted();

        $uploadSessionId = $this->dataManager->getUploadSessionId($postId);
        if ($uploadSessionId === '') {
            wp_send_json_error(
                array('message' => 'Es ist keine Upload-Session fuer die Reanalyse verfuegbar.'),
                400
            );
        }

        $webhookConfig = $this->dataManager->getWebhookConfig();
        $result = $this->uploadService->reanalyzeFixedUploadSession(
            $uploadSessionId,
            is_string($webhookConfig['url']) ? $webhookConfig['url'] : '',
            is_string($webhookConfig['token']) ? $webhookConfig['token'] : ''
        );

        if (is_wp_error($result)) {
            $this->logRestEvent(
                'fix_reanalysis_failed',
                array(
                    'post_id' => (string) $postId,
                    'upload_session_id' => $uploadSessionId,
                    'error_code' => $result->get_error_code(),
                )
            );

            $this->sendApiErrorResponse($result);
        }

        $taskId = isset($result['task_id']) ? sanitize_text_field((string) $result['task_id']) : '';
        if ($taskId !== '') {
            $this->clearProcessingCompleted($postId);
            $this->dataManager->setPendingTask($taskId, 'analyze', $postId);
            $this->dataManager->setFixArtifact(
                $postId,
                array(
                    'fix_status' => 'reanalyzing',
                    'upload_session_id' => $uploadSessionId,
                )
            );
        }

        $this->logRestEvent(
            'fix_reanalysis_started',
            array(
                'post_id' => (string) $postId,
                'upload_session_id' => $uploadSessionId,
                'task_id' => $taskId,
            )
        );

        wp_send_json_success($result, 202);
    }

    /**
     * Bricht den laufenden Job eines Beitrags ab.
     *
     * Der Task wird nicht direkt aus dem Request uebernommen: `edit_posts` ist
     * eine seitenweite Capability, jeder Autor besitzt sie. Ohne Abgleich mit
     * dem gespeicherten Pending-Task koennte ein Autor mit geratener Task-ID
     * den Job eines fremden Beitrags stoppen — und dessen Kontingent
     * zurueckbuchen lassen. Abgebrochen wird nur, was fuer genau diesen
     * Beitrag vermerkt ist (AUD-C-001).
     *
     * @param WP_REST_Request $request Die aktuelle REST-Anfrage.
     */
    public function handleCancelTask(WP_REST_Request $request): void
    {
        $payload = $request->get_json_params();
        $postId = isset($payload['post_id']) ? (int) $payload['post_id'] : 0;

        $this->assertEditablePost($postId);

        $pendingTask = $this->dataManager->getPendingTask($postId);
        $taskId = isset($pendingTask['task_id']) ? (string) $pendingTask['task_id'] : '';

        if ($taskId === '') {
            wp_send_json_error(
                array('message' => 'Fuer diesen Beitrag laeuft kein abbrechbarer Job.'),
                404
            );
        }

        $result = $this->uploadService->cancelTask($taskId);

        if (is_wp_error($result)) {
            $this->logRestEvent(
                'task_cancel_failed',
                array(
                    'post_id' => (string) $postId,
                    'task_id' => $taskId,
                    'error_code' => $result->get_error_code(),
                )
            );

            $this->sendApiErrorResponse($result);
        }

        // The job is gone either way; leaving the post marked as processing
        // would keep the editor showing a spinner for work that stopped.
        $this->dataManager->clearPendingTask($postId);
        $this->markProcessingCompleted($postId);

        $this->logRestEvent(
            'task_cancelled',
            array(
                'post_id' => (string) $postId,
                'task_id' => $taskId,
                'refunded' => !empty($result['refunded']) ? '1' : '0',
            )
        );

        wp_send_json_success($result);
    }

    /**
     * Initialisiert eine Upload-Session fuer den neuen Storage-Upload-Flow.
     *
     * @param WP_REST_Request $request Die aktuelle REST-Anfrage.
     */
    public function handleInitUploadSession(WP_REST_Request $request): void
    {
        $payload = $request->get_json_params();
        $postId = isset($payload['post_id']) ? (int) $payload['post_id'] : 0;

        $this->assertEditablePost($postId);
        $this->assertLegalConsentGranted();

        $filename = isset($payload['filename']) && is_string($payload['filename'])
            ? sanitize_file_name($payload['filename'])
            : '';
        $fileSizeBytes = isset($payload['file_size_bytes']) ? (int) $payload['file_size_bytes'] : 0;
        $mimeType = isset($payload['mime_type']) && is_string($payload['mime_type'])
            ? sanitize_text_field($payload['mime_type'])
            : '';

        $result = $this->uploadService->initUploadSession(
            $postId,
            $filename,
            $fileSizeBytes,
            $mimeType
        );

        if (is_wp_error($result)) {
            $this->logRestEvent(
                'upload_init_failed',
                array(
                    'post_id' => (string) $postId,
                    'filename' => $filename,
                    'file_size_bytes' => (string) $fileSizeBytes,
                    'mime_type' => $mimeType,
                    'error_code' => $result->get_error_code(),
                )
            );

            $this->sendApiErrorResponse($result);
        }

        $this->logRestEvent(
            'upload_init_succeeded',
            array(
                'post_id' => (string) $postId,
                'upload_session_id' => isset($result['upload_session_id']) && is_string($result['upload_session_id'])
                    ? $result['upload_session_id']
                    : '',
            )
        );

        wp_send_json_success($result, 200);
    }

    /**
     * Holt presigned Part-URLs fuer den Browser-Multipart-Upload.
     *
     * @param WP_REST_Request $request Die aktuelle REST-Anfrage.
     */
    public function handleGetUploadPartUrls(WP_REST_Request $request): void
    {
        $payload = $request->get_json_params();
        $postId = isset($payload['post_id']) ? (int) $payload['post_id'] : 0;

        $this->assertEditablePost($postId);
        $this->assertLegalConsentGranted();

        $uploadSessionId = isset($payload['upload_session_id']) && is_string($payload['upload_session_id'])
            ? sanitize_text_field($payload['upload_session_id'])
            : '';
        $partNumbers = isset($payload['part_numbers']) && is_array($payload['part_numbers'])
            ? array_map('intval', $payload['part_numbers'])
            : array();

        $result = $this->uploadService->getUploadPartUrls($uploadSessionId, $partNumbers);

        if (is_wp_error($result)) {
            $this->logRestEvent(
                'upload_parts_failed',
                array(
                    'post_id' => (string) $postId,
                    'upload_session_id' => $uploadSessionId,
                    'part_count' => (string) count($partNumbers),
                    'error_code' => $result->get_error_code(),
                )
            );

            $this->sendApiErrorResponse($result);
        }

        $this->logRestEvent(
            'upload_parts_succeeded',
            array(
                'post_id' => (string) $postId,
                'upload_session_id' => $uploadSessionId,
                'part_count' => isset($result['parts']) && is_array($result['parts'])
                    ? (string) count($result['parts'])
                    : '0',
            )
        );

        wp_send_json_success($result, 200);
    }

    /**
     * Importiert eine bestehende Mediathek-Datei in den Storage-basierten Upload-Flow.
     *
     * @param WP_REST_Request $request Die aktuelle REST-Anfrage.
     */
    public function handleImportMediaUpload(WP_REST_Request $request): void
    {
        $payload = $request->get_json_params();
        $postId = isset($payload['post_id']) ? (int) $payload['post_id'] : 0;

        $this->assertEditablePost($postId);
        $this->assertLegalConsentGranted();

        $sourceUrl = isset($payload['source_url']) && is_string($payload['source_url'])
            ? esc_url_raw($payload['source_url'])
            : '';
        $filename = isset($payload['filename']) && is_string($payload['filename'])
            ? sanitize_file_name($payload['filename'])
            : '';
        $fileSizeBytes = isset($payload['file_size_bytes']) ? (int) $payload['file_size_bytes'] : 0;
        $mimeType = isset($payload['mime_type']) && is_string($payload['mime_type'])
            ? sanitize_text_field($payload['mime_type'])
            : '';

        $result = $this->uploadService->importMediaUpload(
            $postId,
            $sourceUrl,
            $filename,
            $fileSizeBytes,
            $mimeType
        );

        if (is_wp_error($result)) {
            $this->logRestEvent(
                'media_import_failed',
                array(
                    'post_id' => (string) $postId,
                    'filename' => $filename,
                    'error_code' => $result->get_error_code(),
                )
            );

            $this->sendApiErrorResponse($result);
        }

        $this->logRestEvent(
            'media_import_succeeded',
            array(
                'post_id' => (string) $postId,
                'upload_session_id' => isset($result['upload_session_id']) && is_string($result['upload_session_id'])
                    ? $result['upload_session_id']
                    : '',
            )
        );

        wp_send_json_success($result, 200);
    }

    /**
     * Markiert einen Multipart-Upload serverseitig als abgeschlossen.
     *
     * @param WP_REST_Request $request Die aktuelle REST-Anfrage.
     */
    public function handleCompleteUploadSession(WP_REST_Request $request): void
    {
        $payload = $request->get_json_params();
        $postId = isset($payload['post_id']) ? (int) $payload['post_id'] : 0;

        $this->assertEditablePost($postId);
        $this->assertLegalConsentGranted();

        $uploadSessionId = isset($payload['upload_session_id']) && is_string($payload['upload_session_id'])
            ? sanitize_text_field($payload['upload_session_id'])
            : '';
        $parts = isset($payload['parts']) && is_array($payload['parts'])
            ? $this->sanitizeCompletedUploadParts($payload['parts'])
            : array();

        $result = $this->uploadService->completeUploadSession($uploadSessionId, $parts);

        if (is_wp_error($result)) {
            $this->logRestEvent(
                'upload_complete_failed',
                array(
                    'post_id' => (string) $postId,
                    'upload_session_id' => $uploadSessionId,
                    'part_count' => (string) count($parts),
                    'error_code' => $result->get_error_code(),
                )
            );

            $this->sendApiErrorResponse($result);
        }

        $this->logRestEvent(
            'upload_complete_succeeded',
            array(
                'post_id' => (string) $postId,
                'upload_session_id' => $uploadSessionId,
                'status' => isset($result['status']) && is_string($result['status'])
                    ? $result['status']
                    : '',
            )
        );

        wp_send_json_success($result, 200);
    }

    /**
     * Bricht eine bestehende Upload-Session ab.
     *
     * @param WP_REST_Request $request Die aktuelle REST-Anfrage.
     */
    public function handleAbortUploadSession(WP_REST_Request $request): void
    {
        $payload = $request->get_json_params();
        $postId = isset($payload['post_id']) ? (int) $payload['post_id'] : 0;

        $this->assertEditablePost($postId);

        $uploadSessionId = isset($payload['upload_session_id']) && is_string($payload['upload_session_id'])
            ? sanitize_text_field($payload['upload_session_id'])
            : '';

        $result = $this->uploadService->abortUploadSession($uploadSessionId);

        if (is_wp_error($result)) {
            $this->logRestEvent(
                'upload_abort_failed',
                array(
                    'post_id' => (string) $postId,
                    'upload_session_id' => $uploadSessionId,
                    'error_code' => $result->get_error_code(),
                )
            );

            $this->sendApiErrorResponse($result);
        }

        $this->logRestEvent(
            'upload_abort_succeeded',
            array(
                'post_id' => (string) $postId,
                'upload_session_id' => $uploadSessionId,
            )
        );

        wp_send_json_success($result, 200);
    }

    /**
     * Startet die Analyse fuer eine abgeschlossene Upload-Session.
     *
     * @param WP_REST_Request $request Die aktuelle REST-Anfrage.
     */
    public function handleStartUploadAnalysis(WP_REST_Request $request): void
    {
        $payload = $request->get_json_params();
        $postId = isset($payload['post_id']) ? (int) $payload['post_id'] : 0;

        $this->assertEditablePost($postId);
        $this->assertLegalConsentGranted();

        $uploadSessionId = isset($payload['upload_session_id']) && is_string($payload['upload_session_id'])
            ? sanitize_text_field($payload['upload_session_id'])
            : '';
        $webhookConfig = $this->dataManager->getWebhookConfig();

        $result = $this->uploadService->startAnalysisFromUploadSession(
            $uploadSessionId,
            is_string($webhookConfig['url']) ? $webhookConfig['url'] : '',
            is_string($webhookConfig['token']) ? $webhookConfig['token'] : ''
        );

        if (is_wp_error($result)) {
            $this->logRestEvent(
                'upload_analysis_failed',
                array(
                    'post_id' => (string) $postId,
                    'upload_session_id' => $uploadSessionId,
                    'error_code' => $result->get_error_code(),
                )
            );

            $this->sendApiErrorResponse($result);
        }

        $taskId = isset($result['task_id']) ? sanitize_text_field((string) $result['task_id']) : '';
        if ($taskId !== '') {
            $this->clearProcessingCompleted($postId);
            $this->dataManager->setPendingTask($taskId, 'analyze', $postId);
        }

        if ($uploadSessionId !== '') {
            $this->dataManager->setUploadSessionId($postId, $uploadSessionId);
        }

        $this->logRestEvent(
            'upload_analysis_started',
            array(
                'post_id' => (string) $postId,
                'upload_session_id' => $uploadSessionId,
                'task_id' => $taskId,
            )
        );

        wp_send_json_success($result, 202);
    }

    /**
     * Fuehrt einen serverseitigen Connectivity- und TLS-Check gegen das Backend aus.
     *
     * @param WP_REST_Request $request Die aktuelle REST-Anfrage.
     *
     * @return WP_REST_Response
     */
    public function handleBackendDiagnostic(WP_REST_Request $request): WP_REST_Response
    {
        unset($request);

        $backendUrl = $this->dataManager->getBackendUrl();
        $healthUrl = $backendUrl . '/health';

        $response = wp_remote_get(
            $healthUrl,
            array(
                'timeout' => 20,
                'headers' => array(
                    'Accept' => 'application/json',
                ),
            )
        );

        if (is_wp_error($response)) {
            return new WP_REST_Response(
                array(
                    'ok' => false,
                    'backend_url' => $backendUrl,
                    'health_url' => $healthUrl,
                    'wp_error_code' => $response->get_error_code(),
                    'wp_error_message' => $response->get_error_message(),
                    'wp_error_data' => $response->get_error_data(),
                ),
                502
            );
        }

        $statusCode = (int) wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $headers = wp_remote_retrieve_headers($response);

        return new WP_REST_Response(
            array(
                'ok' => $statusCode >= 200 && $statusCode < 300,
                'backend_url' => $backendUrl,
                'health_url' => $healthUrl,
                'status' => $statusCode,
                'body' => $body,
                'headers' => array(
                    'content-type' => $headers['content-type'] ?? '',
                    'server' => $headers['server'] ?? '',
                ),
            ),
            $statusCode >= 200 && $statusCode < 300 ? 200 : 502
        );
    }

    /**
     * Gibt den aktuellen Plan- und Usage-Snapshot der verbundenen Site zurueck.
     */
    public function handleAccountUsage(WP_REST_Request $request): WP_REST_Response
    {
        unset($request);

        $result = $this->apiClient->getAccountUsage();

        if (is_wp_error($result)) {
            return $this->errorToRestResponse($result);
        }

        return new WP_REST_Response(
            array(
                'success' => true,
                'data' => $result,
            ),
            200
        );
    }

    /**
     * Proxied Download fuer reparierte Audiodateien.
     *
     * @param WP_REST_Request $request Die aktuelle REST-Anfrage.
     */
    public function handleDownloadFixedAudio(WP_REST_Request $request): void
    {
        $filePath = sanitize_text_field((string) $request->get_param('file_path'));
        if ($filePath === '') {
            wp_send_json_error(array('message' => 'Der Dateipfad ist ungueltig.'), 400);
        }

        $result = $this->apiClient->downloadFixedAudio($filePath);
        if (is_wp_error($result)) {
            $this->sendApiErrorResponse($result);
        }

        $hasContentType = isset($result['content_type'])
            && is_string($result['content_type'])
            && $result['content_type'] !== '';
        $contentType = $hasContentType
            ? $result['content_type']
            : 'audio/mpeg';
        $hasFilename = isset($result['filename'])
            && is_string($result['filename'])
            && $result['filename'] !== '';
        $filename = $hasFilename
            ? $result['filename']
            : 'audiolinter-fixed.mp3';
        // The filename comes from the backend response. Strip path separators
        // and quotes so it cannot break out of the quoted Content-Disposition
        // parameter (F-6); sanitize_file_name also removes control characters.
        $filename = sanitize_file_name($filename);
        if ($filename === '') {
            $filename = 'audiolinter-fixed.mp3';
        }

        nocache_headers();
        header('Content-Type: ' . $contentType);
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        echo $result['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        exit;
    }

    /**
     * Importiert die reparierte Audiodatei in die WordPress-Mediathek, damit sie
     * direkt als core/audio-Block in den Beitrag eingefuegt werden kann.
     *
     * Nutzt die kurzlebige presigned Cloud-URL + download_url()/media_handle_sideload()
     * (der WordPress-sanktionierte Sideload-Pfad).
     *
     * @param WP_REST_Request $request Die aktuelle REST-Anfrage.
     */
    public function handleInsertFixedIntoMedia(WP_REST_Request $request): void
    {
        $payload = $request->get_json_params();
        $postId = isset($payload['post_id']) ? (int) $payload['post_id'] : 0;

        if ($postId <= 0) {
            wp_send_json_error(array('message' => 'Die uebergebene Beitrag-ID ist ungueltig.'), 400);
        }

        // Ownership + consent, consistent with the fix flow (WP-01).
        $this->assertEditablePost($postId);
        $this->assertLegalConsentGranted();

        if (!current_user_can('upload_files')) {
            wp_send_json_error(
                array('message' => 'Dir fehlt die Berechtigung, Dateien in die Mediathek hochzuladen.'),
                403
            );
        }

        // The repaired file path is provided by the client (same trusted path the
        // download uses); the stored fix artifact is a fallback. The backend scopes
        // file access to this site's account, exactly like /download-fixed.
        $fixArtifact = $this->dataManager->getFixArtifact($postId);
        $fixedFile = isset($payload['file_path']) ? sanitize_text_field((string) $payload['file_path']) : '';
        if ($fixedFile === '' && isset($fixArtifact['fixed_file'])) {
            $fixedFile = (string) $fixArtifact['fixed_file'];
        }
        if ($fixedFile === '') {
            wp_send_json_error(
                array('message' => 'Es ist keine reparierte Datei zum Einfuegen verfuegbar.'),
                404
            );
        }

        $urlResult = $this->apiClient->getFixedAudioPlaybackUrl($fixedFile);
        if (is_wp_error($urlResult)) {
            $this->sendApiErrorResponse($urlResult);
        }

        $directUrl = is_array($urlResult) && isset($urlResult['url']) ? (string) $urlResult['url'] : '';
        if ($directUrl === '') {
            wp_send_json_error(
                array('message' => 'Die reparierte Datei konnte nicht abgerufen werden.'),
                502
            );
        }

        $filename = isset($fixArtifact['fixed_filename'])
            && is_string($fixArtifact['fixed_filename'])
            && $fixArtifact['fixed_filename'] !== ''
            ? sanitize_file_name($fixArtifact['fixed_filename'])
            : sanitize_file_name(basename($fixedFile));
        if ($filename === '') {
            $filename = 'audiolinter-fixed.mp3';
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $tmpName = download_url($directUrl, 120);
        if (is_wp_error($tmpName)) {
            wp_send_json_error(
                array('message' => 'Die reparierte Datei konnte nicht geladen werden.'),
                502
            );
        }

        // media_handle_sideload uses $file['name'] for the mime/extension check and
        // $file['tmp_name'] for the bytes; the presigned URL's query args are irrelevant.
        $fileArray = array(
            'name' => $filename,
            'tmp_name' => $tmpName,
        );

        $attachmentId = media_handle_sideload($fileArray, $postId);
        if (is_wp_error($attachmentId)) {
            if (file_exists($tmpName)) {
                wp_delete_file($tmpName);
            }
            wp_send_json_error(
                array('message' => $attachmentId->get_error_message()),
                422
            );
        }

        wp_send_json_success(
            array(
                'attachment_id' => (int) $attachmentId,
                'url' => (string) wp_get_attachment_url((int) $attachmentId),
                'filename' => $filename,
            )
        );
    }

    /**
     * Liefert eine kurzlebige presigned URL fuer die reparierte Audiodatei.
     *
     * Object Storage liefert presigned URLs mit HTTP-Range-Support, daher kann
     * der Player im Insights-Dialog damit spulen (anders als der gepufferte
     * Proxy-Download).
     */
    public function handleFixedAudioPlaybackUrl(WP_REST_Request $request): WP_REST_Response
    {
        $filePath = sanitize_text_field((string) $request->get_param('file_path'));
        if ($filePath === '') {
            return new WP_REST_Response(
                array('success' => false, 'message' => 'Der Dateipfad ist ungueltig.'),
                400
            );
        }

        $result = $this->apiClient->getFixedAudioPlaybackUrl($filePath);
        if (is_wp_error($result)) {
            return $this->errorToRestResponse($result);
        }

        return new WP_REST_Response(
            array('success' => true, 'data' => $result),
            200
        );
    }

    /**
     * Gibt den aktuellen Task-Status zurueck und behandelt temporaere Backend-Ausfaelle resilient.
     *
     * @param WP_REST_Request $request Die aktuelle REST-Anfrage.
     *
     * @return WP_REST_Response Die REST-Antwort.
     */
    public function handleTaskStatus(WP_REST_Request $request): WP_REST_Response
    {
        $taskId = sanitize_text_field((string) $request->get_param('task_id'));

        if ($taskId === '') {
            return new WP_REST_Response(
                array(
                    'success' => false,
                    'message' => 'Die uebergebene Task-ID ist ungueltig.',
                ),
                400
            );
        }

        $result = $this->apiClient->getAudioInsights($taskId);

        if (is_wp_error($result)) {
            $this->logRestEvent(
                'task_status_transient_error',
                array(
                    'task_id' => $taskId,
                    'error_code' => $result->get_error_code(),
                )
            );

            if ($result->get_error_code() === 'audiolinter_quota_exceeded') {
                return new WP_REST_Response(
                    array(
                        'success' => false,
                        'code' => 'audiolinter_quota_exceeded',
                        'message' => $result->get_error_message(),
                        'task_id' => $taskId,
                    ),
                    402
                );
            }

            return new WP_REST_Response(
                array(
                    'success' => true,
                    'status' => 'PROCESSING',
                    'result' => null,
                    'task_id' => $taskId,
                    'transient' => true,
                ),
                200
            );
        }

        if (!isset($result['status'])) {
            $result['status'] = 'PROCESSING';
        }

        $result['task_id'] = $taskId;

        return new WP_REST_Response($result, 200);
    }

    /**
     * Liefert den aktuellen Status mehrerer Beitraege fuer Tabellen- und Dashboard-Ansichten.
     *
     * @param WP_REST_Request $request Die aktuelle REST-Anfrage.
     *
     * @return WP_REST_Response Die REST-Antwort.
     */
    public function handleBulkStatus(WP_REST_Request $request): WP_REST_Response
    {
        $idsParam = (string) $request->get_param('ids');
        $ids_raw = array_filter(array_map('trim', explode(',', $idsParam)));
        $results = array();

        foreach ($ids_raw as $idRaw) {
            $id = (int) $idRaw;

            if ($id <= 0) {
                continue;
            }

            // Per-object authorization (WP-08): the route only checks the generic
            // edit_posts capability, so verify edit rights on each requested post
            // to avoid disclosing QC results for posts the user cannot edit.
            if (!current_user_can('edit_post', $id)) {
                continue;
            }

            $data = $this->dataManager->getQcData($id);
            $fixArtifact = $this->dataManager->getFixArtifact($id);

            if (!is_array($data)) {
                $data = array();
            }

            if (!empty($fixArtifact['fixed_file'])) {
                $data['fixed_file'] = $fixArtifact['fixed_file'];
            }

            if (!empty($fixArtifact['fix_status'])) {
                $data['fix_status'] = $fixArtifact['fix_status'];
            }

            if (!empty($fixArtifact['fixed_filename'])) {
                $data['fixed_filename'] = $fixArtifact['fixed_filename'];
            }

            if (array_key_exists('download_available', $fixArtifact)) {
                $data['download_available'] = (bool) $fixArtifact['download_available'];
            }

            if (!empty($fixArtifact['download_expires_at'])) {
                $data['download_expires_at'] = $fixArtifact['download_expires_at'];
            }

            $results[(string) $id] = $data;
        }

        return new WP_REST_Response($results, 200);
    }

    /**
     * Validiert die HMAC-Signatur des Webhooks gegen den lokal gespeicherten API-Key.
     *
     * @param WP_REST_Request $request Die aktuelle REST-Anfrage.
     *
     * @return bool True, wenn die Signatur gueltig ist.
     */
    /**
     * Prueft die HMAC-Signatur des eingehenden Webhooks.
     *
     * Signiert wird seit AUD-B-003 mit einem aus dem API-Key abgeleiteten
     * Schluessel, damit der API-Key selbst nicht mehr als Celery-Argument in den
     * Broker wandert. Das Backend entscheidet pro Request anhand der vom Plugin
     * gemeldeten Version, welches Schema es verwendet — nach einem Rollback des
     * Backends kaeme also wieder die alte Signatur an. Beide werden akzeptiert;
     * das schwaecht nichts ab, weil der abgeleitete Schluessel ohnehin nur aus
     * dem API-Key entsteht. Die Legacy-Variante faellt weg, sobald das Backend
     * sie nicht mehr sendet.
     */
    private function isValidWebhookSignature(WP_REST_Request $request): bool
    {
        $apiKey = $this->dataManager->getApiKey();
        $receivedSignature = trim((string) $request->get_header('X-AudioLinter-Signature'));
        $rawBody = (string) $request->get_body();

        if ($apiKey === '' || $receivedSignature === '' || $rawBody === '') {
            return false;
        }

        $candidates = array(
            $this->dataManager->getWebhookSignatureKey(),
            $apiKey,
        );

        foreach ($candidates as $signingKey) {
            if ($signingKey === '') {
                continue;
            }

            if (hash_equals(hash_hmac('sha256', $rawBody, $signingKey), $receivedSignature)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Schreibt strukturierte REST-Logs fuer den Plugin-Betrieb.
     *
     * @param string               $event   Kurzname des Ereignisses.
     * @param array<string,string> $context Strukturierter Kontext fuer Support und Betrieb.
     */
    private function logRestEvent(string $event, array $context = array()): void
    {
        if (!defined('WP_DEBUG') || !WP_DEBUG) {
            return;
        }

        $parts = array('AudioLinter REST API:', $event);

        foreach ($context as $key => $value) {
            if ($value === '') {
                continue;
            }

            $parts[] = sprintf('%s=%s', $key, $value);
        }

        error_log(implode(' ', $parts)); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- WP_DEBUG-gated support logging.
    }

    /**
     * Stellt sicher, dass ein Beitrag editiert werden darf.
     *
     * @param int $postId Die zu pruefende Beitrag-ID.
     */
    private function assertEditablePost(int $postId): void
    {
        if ($postId <= 0 || !current_user_can('edit_post', $postId)) {
            wp_send_json_error(array('message' => 'Die uebergebene Beitrag-ID ist ungueltig.'), 403);
        }
    }

    /**
     * Erzwingt den expliziten Rechts- und Upload-Consent vor externer Verarbeitung.
     */
    private function assertLegalConsentGranted(): void
    {
        if ($this->dataManager->getLegalConsent()) {
            return;
        }

        wp_send_json_error(
            array(
                'code' => 'audiolinter_legal_consent_required',
                'message' => 'Audio analysis is disabled until the Terms of Service, Privacy Policy, and external processing consent are accepted in AudioLinter Settings.',
            ),
            403
        );
    }

    /**
     * Normalisiert abgeschlossene Upload-Parts fuer die Backend-Anfrage.
     *
     * @param array $parts Die rohen Partdaten aus dem Request.
     *
     * @return array
     */
    private function sanitizeCompletedUploadParts(array $parts): array
    {
        $normalizedParts = array();

        foreach ($parts as $part) {
            if (!is_array($part)) {
                continue;
            }

            $partNumber = isset($part['part_number']) ? (int) $part['part_number'] : 0;
            $etag = isset($part['etag']) && is_string($part['etag'])
                ? sanitize_text_field($part['etag'])
                : '';

            if ($partNumber <= 0 || $etag === '') {
                continue;
            }

            $normalizedParts[] = array(
                'part_number' => $partNumber,
                'etag' => $etag,
            );
        }

        return $normalizedParts;
    }

    /**
     * Prueft, ob der Beitrag bereits als abgeschlossen markiert wurde.
     *
     * @param int $postId Die ID des Beitrags.
     *
     * @return bool True, wenn bereits eine abgeschlossene Verarbeitung vorliegt.
     */
    private function isProcessingCompleted(int $postId): bool
    {
        return get_post_meta($postId, self::COMPLETION_META_KEY, true) === 'completed';
    }

    /**
     * Markiert einen Beitrag als erfolgreich abgeschlossen.
     *
     * @param int $postId Die ID des Beitrags.
     */
    private function markProcessingCompleted(int $postId): void
    {
        update_post_meta($postId, self::COMPLETION_META_KEY, 'completed');
    }

    /**
     * Entfernt die Abschlussmarkierung, sobald eine neue Verarbeitung startet.
     *
     * @param int $postId Die ID des Beitrags.
     */
    private function clearProcessingCompleted(int $postId): void
    {
        delete_post_meta($postId, self::COMPLETION_META_KEY);
    }

    /**
     * Uebersetzt ein WP_Error des API-Clients in eine REST-Antwort.
     *
     * Gegenstueck zu sendApiErrorResponse() fuer Routen, die ihre Antwort
     * zurueckgeben statt sie via wp_send_json_error() direkt auszuliefern.
     *
     * @param WP_Error $error Das vom API-Client gelieferte Fehlerobjekt.
     */
    private function errorToRestResponse(WP_Error $error): WP_REST_Response
    {
        $errorData = $error->get_error_data();
        $status = (is_array($errorData) && isset($errorData['status']) && (int) $errorData['status'] > 0)
            ? (int) $errorData['status']
            : 502;

        return new WP_REST_Response(
            array(
                'success' => false,
                'message' => $error->get_error_message(),
            ),
            $status
        );
    }

    /**
     * Uebersetzt bekannte API-Fehler in eine praezise REST-Fehlerantwort fuer das Frontend.
     *
     * @param WP_Error $error Das vom API-Client gelieferte Fehlerobjekt.
     */
    private function sendApiErrorResponse(WP_Error $error): void
    {
        $errorData = $error->get_error_data();
        $statusCode = (is_array($errorData) && isset($errorData['status']))
            ? (int) $errorData['status']
            : 0;
        $message = $error->get_error_message();
        $details = (
            is_array($errorData)
            && isset($errorData['details'])
            && is_string($errorData['details'])
        )
            ? $errorData['details']
            : '';
        $backendErrorCode = (
            is_array($errorData)
            && isset($errorData['backend_error_code'])
            && is_string($errorData['backend_error_code'])
        )
            ? $errorData['backend_error_code']
            : '';

        if ($error->get_error_code() === 'audiolinter_quota_exceeded') {
            wp_send_json_error(
                array(
                    'code' => $backendErrorCode !== '' ? $backendErrorCode : 'audiolinter_quota_exceeded',
                    'message' => $message !== '' ? $message : 'Das AudioLinter-Kontingent wurde aufgebraucht.',
                ),
                402
            );
        }

        if ($error->get_error_code() === 'audiolinter_virus_found') {
            wp_send_json_error(
                array(
                    'code' => 'audiolinter_virus_found',
                    'message' => $message !== '' ? $message : 'Die Audiodatei wurde aus Sicherheitsgruenden abgelehnt.',
                ),
                406
            );
        }

        wp_send_json_error(
            array(
                'code' => $backendErrorCode !== '' ? $backendErrorCode : (string) $error->get_error_code(),
                'message' => $message !== ''
                    ? $message
                    : 'Das Audio-Backend ist aktuell nicht erreichbar. Bitte versuchen Sie es spaeter erneut.',
                'details' => $details,
            ),
            $statusCode > 0 ? $statusCode : 502
        );
    }
}
