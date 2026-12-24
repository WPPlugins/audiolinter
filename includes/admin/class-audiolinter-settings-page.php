<?php

declare(strict_types=1);

namespace AudioLinter\Admin;

use AudioLinter\Core\DataManager;

// Prevent direct file access (WP-06).
defined( 'ABSPATH' ) || exit;

/**
 * The settings screen, laid out as the console (docs/design/DESIGN-2026-09-pult.md):
 * connection first (key + status lamp), then how the site works (target keys,
 * post types, auto-check, consent), everything technical folded under
 * "Advanced". Plan and quota live on the overview, not here.
 *
 * What may be shown and edited follows docs/plugin-settings-policy.md.
 */
class SettingsPage
{
    private const HEALTH_TIMEOUT_SECONDS = 10;

    private DataManager $dataManager;

    public function __construct(DataManager $dataManager)
    {
        $this->dataManager = $dataManager;
    }

    public function render(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $apiKey = $this->dataManager->getApiKey();
        $health = $this->probeBackend($this->dataManager->getBackendUrl());
        ?>
        <div class="wrap audiolinter-admin-shell">
            <div class="audiolinter-page-hero">
                <div>
                    <h1><?php echo esc_html__('AudioLinter Settings', 'audiolinter'); ?></h1>
                    <p class="audiolinter-page-intro">
                        <?php echo esc_html__('Connect your account and set how loudness checks work on this site.', 'audiolinter'); ?>
                    </p>
                    <p class="audiolinter-page-actions">
                        <button type="button" class="button" data-audiolinter-report-trigger="settings">
                            <?php echo esc_html__('Report a problem', 'audiolinter'); ?>
                        </button>
                    </p>
                </div>
            </div>
            <?php settings_errors(); ?>
            <div class="audiolinter-settings-grid">
                <form method="post" action="options.php" class="audiolinter-settings-form">
                    <?php
                    settings_fields('audiolinter_settings_group');
                    if ($apiKey === '') {
                        $this->renderGetStarted();
                    }
                    $this->renderConnectionPanel($apiKey, $health);
                    $this->renderWorkflowPanel();
                    $this->renderAdvanced($health);
                    submit_button(__('Save', 'audiolinter'));
                    ?>
                </form>
            </div>
        </div>
        <?php
    }

    /**
     * Asks the backend's health endpoint whether WordPress can reach it.
     *
     * @return array{state: string, summary: string, details: string}
     */
    private function probeBackend(string $backendUrl): array
    {
        $response = wp_remote_get(
            $backendUrl . '/health',
            array(
                'timeout' => self::HEALTH_TIMEOUT_SECONDS,
                'headers' => array('Accept' => 'application/json'),
            )
        );

        if (is_wp_error($response)) {
            return array(
                'state' => 'down',
                'summary' => __('Not reachable from WordPress', 'audiolinter'),
                'details' => $response->get_error_message(),
            );
        }

        $statusCode = (int) wp_remote_retrieve_response_code($response);
        $body = trim((string) wp_remote_retrieve_body($response));
        $details = sprintf('HTTP %d%s', $statusCode, $body !== '' ? ' - ' . $body : '');

        if ($statusCode >= 200 && $statusCode < 300) {
            return array(
                'state' => 'ok',
                'summary' => __('Connected', 'audiolinter'),
                'details' => $details,
            );
        }

        return array(
            'state' => 'warn',
            'summary' => __('Service answered with an error', 'audiolinter'),
            'details' => $details,
        );
    }

    /**
     * First run: lead with the one thing that has to happen, and name the free
     * tier's limit before signup rather than after.
     */
    private function renderGetStarted(): void
    {
        ?>
        <div class="audiolinter-settings-panel audiolinter-setup-panel">
            <div class="audiolinter-settings-panel-header">
                <h2><?php echo esc_html__('Get started', 'audiolinter'); ?></h2>
                <p>
                    <?php echo esc_html__('AudioLinter analyses your audio on our servers, so it needs a free API key. Two steps, about two minutes.', 'audiolinter'); ?>
                </p>
            </div>
            <ol class="audiolinter-setup-steps">
                <li>
                    <?php echo esc_html__('Request a free key with your email address — it arrives by email.', 'audiolinter'); ?>
                    <p>
                        <a
                            class="button button-primary"
                            href="https://audiolinter.com/download#free-key"
                            target="_blank"
                            rel="noopener noreferrer"
                        >
                            <?php echo esc_html__('Get a free API key', 'audiolinter'); ?>
                        </a>
                    </p>
                </li>
                <li>
                    <?php echo esc_html__('Paste it below, tick the processing consent, and save.', 'audiolinter'); ?>
                </li>
            </ol>
            <p class="audiolinter-setting-help">
                <?php echo esc_html__('The free tier covers a set number of analyses per day. Repairs are part of the Pro plan — you can upgrade later from inside WordPress, and your key stays the same.', 'audiolinter'); ?>
            </p>
        </div>
        <?php
    }

    /**
     * @param array{state: string, summary: string, details: string} $health
     */
    private function renderConnectionPanel(string $apiKey, array $health): void
    {
        $host = (string) wp_parse_url($this->dataManager->getBackendUrl(), PHP_URL_HOST);
        $lampState = $apiKey === '' ? 'off' : $health['state'];
        $lampText = $apiKey === '' ? __('No API key yet', 'audiolinter') : $health['summary'];
        ?>
        <section class="audiolinter-settings-panel" aria-labelledby="audiolinter-connection-title">
            <div class="audiolinter-settings-panel-header audiolinter-settings-panel-header--row">
                <h2 id="audiolinter-connection-title"><?php echo esc_html__('Connection', 'audiolinter'); ?></h2>
                <p class="audiolinter-connection-status" role="status">
                    <span class="audiolinter-lamp is-<?php echo esc_attr($lampState); ?>">
                        <?php echo esc_html($lampText); ?>
                    </span>
                    <?php if ($host !== '') : ?>
                        <span class="audiolinter-connection-host"><?php echo esc_html($host); ?></span>
                    <?php endif; ?>
                </p>
            </div>
            <div class="audiolinter-setting-field">
                <label for="audiolinter_api_key" class="audiolinter-setting-label">
                    <?php echo esc_html__('API key', 'audiolinter'); ?>
                </label>
                <p class="audiolinter-setting-help">
                    <?php echo esc_html__('Connects this site to your AudioLinter account. Plan and daily quota are on the overview.', 'audiolinter'); ?>
                </p>
                <?php
                // Masked by default: the API key is the only credential a
                // customer has (SEC-14).
                $this->renderSecretField('audiolinter_api_key', $apiKey, AUDIOLINTER_OPTION_API_KEY);
                ?>
            </div>
        </section>
        <?php
    }

    private function renderWorkflowPanel(): void
    {
        ?>
        <section class="audiolinter-settings-panel" aria-labelledby="audiolinter-workflow-title">
            <div class="audiolinter-settings-panel-header">
                <h2 id="audiolinter-workflow-title"><?php echo esc_html__('How this site works', 'audiolinter'); ?></h2>
            </div>
            <?php
            $this->renderTargetKeys();
            $this->renderPostTypeSwitches();
            $this->renderAutoAnalyze();
            $this->renderConsent();
            ?>
        </section>
        <?php
    }

    /**
     * The publication target as a row of console keys (a radio group): one
     * is lit, and the label says what it measures against.
     */
    private function renderTargetKeys(): void
    {
        $defaultTarget = $this->dataManager->getDefaultTargetName();
        ?>
        <fieldset class="audiolinter-setting-field">
            <legend class="audiolinter-setting-label"><?php echo esc_html__('Publication target', 'audiolinter'); ?></legend>
            <p class="audiolinter-setting-help">
                <?php echo esc_html__('Where this site publishes. It sets the loudness a file is judged against and repaired to. Single posts can choose differently.', 'audiolinter'); ?>
            </p>
            <div class="audiolinter-keys">
                <?php foreach ($this->dataManager->getAvailableTargets() as $targetKey => $targetSpec) : ?>
                    <label class="audiolinter-key">
                        <input
                            type="radio"
                            name="<?php echo esc_attr(AUDIOLINTER_OPTION_TARGET); ?>"
                            value="<?php echo esc_attr($targetKey); ?>"
                            <?php checked($defaultTarget, $targetKey); ?>
                        />
                        <span class="audiolinter-key__name"><?php echo esc_html($targetSpec['label']); ?></span>
                        <span class="audiolinter-key__value">
                            <?php
                            printf(
                                /* translators: %s: loudness target, e.g. "-16". */
                                esc_html__('%s LUFS', 'audiolinter'),
                                esc_html(number_format((float) $targetSpec['lufs'], 0))
                            );
                            ?>
                        </span>
                    </label>
                <?php endforeach; ?>
            </div>
            <p class="audiolinter-setting-aside">
                <?php
                printf(
                    /* translators: %s: link to the free browser-based loudness check. */
                    esc_html__('Need to check a file that is not in WordPress? %s measures against the same targets, in your browser.', 'audiolinter'),
                    '<a href="https://audiolinter.com/tools/loudness-check" target="_blank" rel="noopener noreferrer">'
                    . esc_html__('The free check on audiolinter.com', 'audiolinter')
                    . '</a>'
                );
                ?>
            </p>
        </fieldset>
        <?php
    }

    private function renderPostTypeSwitches(): void
    {
        $activePostTypes = $this->dataManager->getActivePostTypes();
        ?>
        <fieldset class="audiolinter-setting-field">
            <legend class="audiolinter-setting-label"><?php echo esc_html__('Show the panel on', 'audiolinter'); ?></legend>
            <p class="audiolinter-setting-help">
                <?php echo esc_html__('The editor screens that get the AudioLinter panel.', 'audiolinter'); ?>
            </p>
            <div class="audiolinter-switches">
                <?php foreach (get_post_types(array('public' => true), 'objects') as $postType) : ?>
                    <label class="audiolinter-switch">
                        <input
                            type="checkbox"
                            name="<?php echo esc_attr(AUDIOLINTER_OPTION_ACTIVE_POST_TYPES); ?>[]"
                            value="<?php echo esc_attr($postType->name); ?>"
                            <?php checked(in_array($postType->name, $activePostTypes, true)); ?>
                        />
                        <span><?php echo esc_html($postType->labels->singular_name); ?></span>
                    </label>
                <?php endforeach; ?>
            </div>
        </fieldset>
        <?php
    }

    private function renderAutoAnalyze(): void
    {
        ?>
        <div class="audiolinter-setting-field">
            <label class="audiolinter-toggle-row">
                <span class="audiolinter-toggle-copy">
                    <strong><?php echo esc_html__('Check right after choosing a file', 'audiolinter'); ?></strong>
                    <span><?php echo esc_html__('The loudness check starts as soon as an editor picks an audio file.', 'audiolinter'); ?></span>
                </span>
                <span class="audiolinter-toggle-control">
                    <input
                        type="checkbox"
                        name="<?php echo esc_attr(AUDIOLINTER_OPTION_AUTO_ANALYZE); ?>"
                        value="1"
                        <?php checked($this->dataManager->getAutoAnalyze()); ?>
                    />
                </span>
            </label>
        </div>
        <?php
    }

    /**
     * Consent stays an explicit admin action — that is the point of the gate.
     */
    private function renderConsent(): void
    {
        $legalConsent = $this->dataManager->getLegalConsent();
        $consentLabel = __(
            'I agree to the <a href="https://audiolinter.com/terms" target="_blank" rel="noopener noreferrer">Terms of Service</a> and <a href="https://audiolinter.com/datenschutz" target="_blank" rel="noopener noreferrer">Privacy Policy</a>, and consent to sending audio files to AudioLinter servers for processing.',
            'audiolinter'
        );
        ?>
        <div class="audiolinter-setting-field audiolinter-consent-field<?php echo $legalConsent ? '' : ' audiolinter-consent-field--required'; ?>">
            <?php if (!$legalConsent) : ?>
                <p class="audiolinter-consent-required-badge" role="alert">
                    <?php echo esc_html__('Action required: AudioLinter stays blocked until you accept this consent below and save.', 'audiolinter'); ?>
                </p>
            <?php endif; ?>
            <label class="audiolinter-toggle-row" for="audiolinter_legal_consent">
                <span class="audiolinter-toggle-copy">
                    <strong><?php echo esc_html__('External processing consent', 'audiolinter'); ?></strong>
                    <span>
                        <?php
                        echo wp_kses(
                            $consentLabel,
                            array('a' => array('href' => array(), 'target' => array(), 'rel' => array()))
                        );
                        ?>
                    </span>
                </span>
                <span class="audiolinter-toggle-control">
                    <input
                        type="checkbox"
                        id="audiolinter_legal_consent"
                        name="<?php echo esc_attr(AUDIOLINTER_OPTION_LEGAL_CONSENT); ?>"
                        value="1"
                        <?php checked($legalConsent); ?>
                    />
                </span>
            </label>
            <p class="audiolinter-setting-help">
                <?php echo esc_html__('AudioLinter sends selected audio files to the external service at api.audiolinter.com. Analysis and upload actions stay blocked until this consent is saved.', 'audiolinter'); ?>
            </p>
        </div>
        <?php
    }

    /**
     * Infrastructure fields and diagnostics, folded away: most sites never
     * touch them.
     *
     * @param array{state: string, summary: string, details: string} $health
     */
    private function renderAdvanced(array $health): void
    {
        ?>
        <details class="audiolinter-settings-advanced">
            <summary><?php echo esc_html__('Advanced', 'audiolinter'); ?></summary>
            <div class="audiolinter-settings-advanced__body">
                <div class="audiolinter-setting-field">
                    <label for="audiolinter_backend_url" class="audiolinter-setting-label">
                        <?php echo esc_html__('AudioLinter service URL', 'audiolinter'); ?>
                    </label>
                    <p class="audiolinter-setting-help">
                        <?php echo esc_html__('Leave this as it is. It only changes for a self-hosted or staging AudioLinter service; pointing it anywhere else stops analyses from working.', 'audiolinter'); ?>
                    </p>
                    <input
                        type="text"
                        id="audiolinter_backend_url"
                        name="<?php echo esc_attr(AUDIOLINTER_OPTION_BACKEND_URL); ?>"
                        value="<?php echo esc_attr($this->dataManager->getBackendUrl()); ?>"
                        class="regular-text"
                    />
                </div>
                <div class="audiolinter-setting-field">
                    <label for="audiolinter_support_url" class="audiolinter-setting-label">
                        <?php echo esc_html__('Support / report URL', 'audiolinter'); ?>
                    </label>
                    <p class="audiolinter-setting-help">
                        <?php echo esc_html__('Optional external help, support, or bug-report page used by in-plugin CTAs.', 'audiolinter'); ?>
                    </p>
                    <input
                        type="url"
                        id="audiolinter_support_url"
                        name="<?php echo esc_attr(AUDIOLINTER_OPTION_SUPPORT_URL); ?>"
                        value="<?php echo esc_attr($this->dataManager->getSupportUrl()); ?>"
                        class="regular-text"
                        placeholder="https://your-site.example.com/support"
                    />
                </div>
                <?php
                $this->renderWebhookToken();
                $this->renderDiagnostics($health);
                ?>
            </div>
        </details>
        <?php
    }

    private function renderWebhookToken(): void
    {
        ?>
        <div class="audiolinter-setting-field">
            <label for="audiolinter_webhook_token" class="audiolinter-setting-label">
                <?php echo esc_html__('Webhook secret token', 'audiolinter'); ?>
            </label>
            <p class="audiolinter-setting-help">
                <?php echo esc_html__('Readonly token used to verify incoming delivery callbacks from the AudioLinter backend.', 'audiolinter'); ?>
            </p>
            <?php
            // A shared secret: it must not sit on screen in the clear just
            // because it is readonly.
            $this->renderSecretField('audiolinter_webhook_token', $this->dataManager->getWebhookToken(), null);
            ?>
            <p>
                <button type="button" class="button" data-audiolinter-rotate-token>
                    <?php echo esc_html__('Generate a new token', 'audiolinter'); ?>
                </button>
                <span class="audiolinter-rotate-feedback" role="status" aria-live="polite"></span>
            </p>
            <p class="audiolinter-setting-help">
                <?php echo esc_html__('Generate a new token if this one may have been exposed — in a screenshot, a screen share or a support ticket. No backend change is needed.', 'audiolinter'); ?>
            </p>
        </div>
        <?php
    }

    /**
     * @param array{state: string, summary: string, details: string} $health
     */
    private function renderDiagnostics(array $health): void
    {
        $webhookConfig = $this->dataManager->getWebhookConfig();
        $webhookUrl = is_string($webhookConfig['url'] ?? null) && $webhookConfig['url'] !== ''
            ? $webhookConfig['url']
            : __('Disabled for local/private site URLs', 'audiolinter');
        $rows = array(
            __('Delivery mode', 'audiolinter') => (string) $webhookConfig['label'] . ' — ' . (string) $webhookConfig['message'],
            __('Webhook URL', 'audiolinter') => $webhookUrl,
            __('Service health', 'audiolinter') => $health['summary'] . ($health['details'] !== '' ? ' (' . $health['details'] . ')' : ''),
            __('Upload limit', 'audiolinter') => sprintf(
                /* translators: %s: maximum upload size per file, e.g. "1 GB". */
                __('%s per audio file', 'audiolinter'),
                size_format($this->dataManager->getUploadMaxFileSizeBytes(), 1)
            ),
            __('Upload session lifetime', 'audiolinter') => sprintf(
                /* translators: %d: upload session lifetime in hours. */
                __('%d hours', 'audiolinter'),
                $this->dataManager->getUploadSessionTtlHours()
            ),
        );
        ?>
        <div class="audiolinter-setting-field">
            <span class="audiolinter-setting-label"><?php echo esc_html__('Diagnostics', 'audiolinter'); ?></span>
            <p class="audiolinter-setting-help">
                <?php echo esc_html__('Public sites receive results by webhook. Local and private development URLs fall back to polling.', 'audiolinter'); ?>
            </p>
            <dl class="audiolinter-diagnostics">
                <?php foreach ($rows as $label => $value) : ?>
                    <dt><?php echo esc_html($label); ?></dt>
                    <dd><?php echo esc_html($value); ?></dd>
                <?php endforeach; ?>
            </dl>
        </div>
        <?php
    }

    private function renderSecretField(string $fieldId, string $value, ?string $optionName): void
    {
        $isEditable = $optionName !== null;
        ?>
        <div class="audiolinter-secret-field">
            <input
                type="password"
                id="<?php echo esc_attr($fieldId); ?>"
                <?php if ($isEditable) : ?>
                    name="<?php echo esc_attr($optionName); ?>"
                <?php else : ?>
                    readonly
                <?php endif; ?>
                value="<?php echo esc_attr($value); ?>"
                class="regular-text"
                autocomplete="off"
                spellcheck="false"
                data-audiolinter-secret
            />
            <button
                type="button"
                class="button audiolinter-secret-toggle"
                data-audiolinter-secret-toggle="<?php echo esc_attr($fieldId); ?>"
                aria-controls="<?php echo esc_attr($fieldId); ?>"
                aria-pressed="false"
                data-label-show="<?php echo esc_attr__('Show', 'audiolinter'); ?>"
                data-label-hide="<?php echo esc_attr__('Hide', 'audiolinter'); ?>"
            >
                <?php echo esc_html__('Show', 'audiolinter'); ?>
            </button>
        </div>
        <?php
    }
}
