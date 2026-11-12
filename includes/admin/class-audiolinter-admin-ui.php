<?php

declare(strict_types=1);

namespace AudioLinter\Admin;

use AudioLinter\Api\ApiClient;
use AudioLinter\Core\DataManager;
use WP_Post;
use WP_Query;

// Prevent direct file access (WP-06).
defined( 'ABSPATH' ) || exit;

/**
 * Kapselt die gesamte Admin-Benutzeroberflaeche des AudioLinter-Plugins.
 */
class AdminUi
{
    /**
     * Absolute Pfadangabe zur Hauptdatei des Plugins.
     *
     * @var string
     */
    private string $pluginFile;

    /**
     * Zentrale Datenzugriffsschicht des Plugins.
     *
     * @var DataManager
     */
    private DataManager $dataManager;

    /**
     * API-Client fuer serverseitige Account- und Backend-Abfragen.
     *
     * @var ApiClient
     */
    private ApiClient $apiClient;

    /**
     * Initialisiert die Admin-UI mit Referenz auf die Plugin-Hauptdatei.
     *
     * @param string     $pluginFile  Absolute Pfadangabe zur Plugin-Hauptdatei.
     * @param DataManager $dataManager Zentrale Datenzugriffsschicht.
     * @param ApiClient  $apiClient   API-Client fuer serverseitige Account-Abfragen.
     */
    public function __construct(string $pluginFile, DataManager $dataManager, ApiClient $apiClient)
    {
        $this->pluginFile = $pluginFile;
        $this->dataManager = $dataManager;
        $this->apiClient = $apiClient;
    }

    /**
     * Registriert die Plugin-Einstellungen fuer die Admin-Oberflaeche.
     */
    public function registerSettings(): void
    {
        $this->dataManager->getWebhookToken();

        register_setting(
            'audiolinter_settings_group',
            AUDIOLINTER_OPTION_ACTIVE_POST_TYPES,
            array(
                'type' => 'array',
                'sanitize_callback' => array($this->dataManager, 'sanitizeActivePostTypes'),
                'default' => array('post'),
            )
        );

        register_setting(
            'audiolinter_settings_group',
            AUDIOLINTER_OPTION_BACKEND_URL,
            array(
                'type' => 'string',
                'sanitize_callback' => array($this->dataManager, 'sanitizeBackendUrl'),
                'default' => 'https://api.audiolinter.com',
            )
        );

        register_setting(
            'audiolinter_settings_group',
            AUDIOLINTER_OPTION_AUTO_ANALYZE,
            array(
                'type' => 'boolean',
                'sanitize_callback' => array($this->dataManager, 'sanitizeAutoAnalyze'),
                'default' => false,
            )
        );

        register_setting(
            'audiolinter_settings_group',
            AUDIOLINTER_OPTION_TARGET,
            array(
                'type' => 'string',
                'sanitize_callback' => array($this->dataManager, 'sanitizeTarget'),
                'default' => 'apple',
            )
        );

        register_setting(
            'audiolinter_settings_group',
            AUDIOLINTER_OPTION_API_KEY,
            array(
                'type' => 'string',
                'sanitize_callback' => 'sanitize_text_field',
                'default' => '',
            )
        );

        register_setting(
            'audiolinter_settings_group',
            AUDIOLINTER_OPTION_LEGAL_CONSENT,
            array(
                'type' => 'boolean',
                'sanitize_callback' => array($this->dataManager, 'sanitizeLegalConsent'),
                'default' => false,
            )
        );

        register_setting(
            'audiolinter_settings_group',
            AUDIOLINTER_OPTION_LEMON_CHECKOUT_URL,
            array(
                'type' => 'string',
                'sanitize_callback' => array($this->dataManager, 'sanitizeLemonCheckoutUrl'),
                'default' => '',
            )
        );

        register_setting(
            'audiolinter_settings_group',
            AUDIOLINTER_OPTION_LEMON_CHECKOUT_MONTHLY_URL,
            array(
                'type' => 'string',
                'sanitize_callback' => array($this->dataManager, 'sanitizeLemonCheckoutUrl'),
                'default' => '',
            )
        );

        register_setting(
            'audiolinter_settings_group',
            AUDIOLINTER_OPTION_LEMON_CHECKOUT_YEARLY_URL,
            array(
                'type' => 'string',
                'sanitize_callback' => array($this->dataManager, 'sanitizeLemonCheckoutUrl'),
                'default' => '',
            )
        );

        register_setting(
            'audiolinter_settings_group',
            AUDIOLINTER_OPTION_ENTERPRISE_CONTACT_URL,
            array(
                'type' => 'string',
                'sanitize_callback' => array($this->dataManager, 'sanitizeLemonCheckoutUrl'),
                'default' => '',
            )
        );

        register_setting(
            'audiolinter_settings_group',
            AUDIOLINTER_OPTION_SUPPORT_URL,
            array(
                'type' => 'string',
                'sanitize_callback' => array($this->dataManager, 'sanitizeLemonCheckoutUrl'),
                'default' => '',
            )
        );
    }

    /**
     * Registriert die Menueeintraege im WordPress-Admin.
     */
    /**
     * Haengt einen "Settings"-Link an die Plugin-Zeile.
     *
     * Der konventionelle Weg, den jeder WordPress-Nutzer kennt — und der
     * einzige, der ohne Umweg ueber das Menue funktioniert. Ein Redirect nach
     * der Aktivierung waere die Alternative, bricht aber die Massen-Aktivierung
     * mehrerer Plugins und ist deshalb ausgeschlossen.
     *
     * @param array<int, string> $links Die bestehenden Aktions-Links.
     *
     * @return array<int, string> Die erweiterten Aktions-Links.
     */
    public function addPluginActionLinks(array $links): array
    {
        $settingsLink = sprintf(
            '<a href="%s">%s</a>',
            esc_url(admin_url('admin.php?page=audiolinter-settings')),
            esc_html__('Settings', 'audiolinter')
        );

        array_unshift($links, $settingsLink);

        return $links;
    }

    /**
     * Zeigt den Einrichtungs-Hinweis, solange kein API-Key hinterlegt ist.
     *
     * Ohne Key kann das Plugin nichts tun, und aus dem wordpress.org-Verzeichnis
     * kommend hat der Nutzer die Website nie gesehen — es sagt ihm also niemand,
     * dass er einen braucht. Der Hinweis verschwindet von selbst, sobald ein Key
     * gespeichert ist, kann also nicht zur Dauerbelaestigung werden
     * (wp.org-Richtlinie 11), und ist zusaetzlich manuell schliessbar.
     */
    public function renderSetupNotice(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        // Self-dismissing: with a key on file there is nothing to prompt for.
        if ($this->dataManager->getApiKey() !== '') {
            return;
        }

        $screen = get_current_screen();
        $screenId = $screen instanceof \WP_Screen ? $screen->id : '';

        // Scoped, not site-wide: the dashboard (the first screen an admin sees
        // after logging in, and the only one they are guaranteed to visit), the
        // plugins list (where activation happens), and AudioLinter's own
        // screens. Nowhere else.
        //
        // The dashboard was initially left out to avoid adding to the notice
        // pile there. That was the wrong trade: someone who activates via
        // WP-CLI, or simply logs in a day later, never passes the plugins list
        // and so never learns a key is needed. The notice is dismissible and
        // disappears for good once a key is saved.
        $isRelevantScreen = $screenId === 'dashboard'
            || $screenId === 'plugins'
            || strpos($screenId, 'audiolinter') !== false;

        if (!$isRelevantScreen) {
            return;
        }

        // On the settings screen the setup panel already says all of this.
        if (strpos($screenId, 'audiolinter-settings') !== false) {
            return;
        }

        ?>
        <div class="notice notice-info is-dismissible">
            <p>
                <strong><?php echo esc_html__('AudioLinter is almost ready.', 'audiolinter'); ?></strong>
                <?php
                echo esc_html__(
                    'Add a free API key to start analysing audio — it takes about two minutes.',
                    'audiolinter'
                );
                ?>
            </p>
            <p>
                <a
                    class="button button-primary"
                    href="<?php echo esc_url(admin_url('admin.php?page=audiolinter-settings')); ?>"
                >
                    <?php echo esc_html__('Set up AudioLinter', 'audiolinter'); ?>
                </a>
            </p>
        </div>
        <?php
    }

    public function addAdminMenu(): void
    {
        add_menu_page(
            __('AudioLinter', 'audiolinter'),
            __('AudioLinter', 'audiolinter'),
            'manage_options',
            'audiolinter-dashboard',
            array($this, 'renderDashboardPage'),
            // Brand mark (tilted-to-straight wave + dot) as base64 SVG;
            // WP's svg-painter recolors it to match the admin scheme.
            'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCA2NCA2NCIgcm9sZT0iaW1nIiBhcmlhLWxhYmVsPSJBdWRpb0xpbnRlciI+PHBvbHlnb24gcG9pbnRzPSI1LjI5LDI0LjU3IDExLjIxLDIzLjYzIDEzLjcxLDM5LjQzIDcuNzksNDAuMzciIGZpbGw9ImJsYWNrIi8+PHBvbHlnb24gcG9pbnRzPSIxNC4wMywxMy40MiAyMC4wMCwxMi43OSAyMy45Nyw1MC41OCAxOC4wMCw1MS4yMSIgZmlsbD0iYmxhY2siLz48cG9seWdvbiBwb2ludHM9IjI0LjgyLDE5LjE3IDMwLjgyLDE4Ljg2IDMyLjE4LDQ0LjgzIDI2LjE4LDQ1LjE0IiBmaWxsPSJibGFjayIvPjxyZWN0IHg9IjM1LjAiIHk9IjgiIHdpZHRoPSI2IiBoZWlnaHQ9IjQ4IiByeD0iMy4wIiBmaWxsPSJibGFjayIvPjxyZWN0IHg9IjQ0LjUiIHk9IjIwIiB3aWR0aD0iNiIgaGVpZ2h0PSIyNCIgcng9IjMuMCIgZmlsbD0iYmxhY2siLz48Y2lyY2xlIGN4PSI1Ni41IiBjeT0iNDEiIHI9IjQuNSIgZmlsbD0iYmxhY2siLz48L3N2Zz4=',
            30
        );

        add_submenu_page(
            'audiolinter-dashboard',
            __('Dashboard', 'audiolinter'),
            __('Dashboard', 'audiolinter'),
            'manage_options',
            'audiolinter-dashboard',
            array($this, 'renderDashboardPage')
        );

        add_submenu_page(
            'audiolinter-dashboard',
            __('Settings', 'audiolinter'),
            __('Settings', 'audiolinter'),
            'manage_options',
            'audiolinter-settings',
            array($this, 'renderSettingsPage')
        );

        add_submenu_page(
            'audiolinter-dashboard',
            __('Help', 'audiolinter'),
            __('Help', 'audiolinter'),
            'manage_options',
            'audiolinter-help',
            array($this, 'renderHelpPage')
        );
    }

    /**
     * Rendert die Dashboard-Seite mit der Uebersicht aller analysierten Beitraege.
     */
    public function renderDashboardPage(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $processingSpinnerHtml =
            '<span class="spinner is-active audiolinter-spinner-no-float"></span> ';
        $passedBadgeHtml =
            '<span class="audiolinter-badge-passed">';
        $failedBadgeHtml =
            '<span class="audiolinter-badge-failed">';
        $tooltipSpanPrefix =
            '<span title="%s" class="audiolinter-tooltip">';

        $dashboardPendingTask = $this->dataManager->getPendingTask();
        $webhookConfig = $this->dataManager->getWebhookConfig();
        $uploadLimitLabel = size_format($this->dataManager->getUploadMaxFileSizeBytes(), 1);
        $uploadSessionTtlHours = $this->dataManager->getUploadSessionTtlHours();
        $usageSnapshot = $this->getAccountUsageSnapshot();
        $planCard = $this->buildPlanCardData($usageSnapshot);
        $analysisUsageCard = $this->buildUsageCardData($usageSnapshot, 'analysis');
        $fixUsageCard = $this->buildUsageCardData($usageSnapshot, 'fix');

        $query = new WP_Query(
            array(
                'post_type' => 'any',
                'post_status' => 'any',
                'posts_per_page' => 200,
                'meta_query' => array(
                    array(
                        'key' => AUDIOLINTER_META_KEY_QC_RESULT,
                        'compare' => 'EXISTS',
                    ),
                ),
            )
        );
        ?>
        <div
            class="wrap audiolinter-admin-shell"
            <?php
            // The tier is already known here; emitting it saves the dashboard
            // script a round trip and, more importantly, removes a race. Its
            // usage snapshot is only fetched *after* an analysis or fix, so on a
            // plain page load the tier was unknown — and the insights panel then
            // fell back to showing a repair button to free accounts.
            ?>
            data-audiolinter-tier="<?php echo esc_attr($planCard['tier'] ?? ''); ?>"
        >
            <div class="audiolinter-page-hero">
                <div>
                    <p class="audiolinter-eyebrow">
                        <?php echo esc_html__('Audio QC Workspace', 'audiolinter'); ?>
                    </p>
                    <h1><?php echo esc_html__('AudioLinter Dashboard', 'audiolinter'); ?></h1>
                        <p class="audiolinter-page-intro">
                            <?php
                            echo esc_html__(
                                'Every checked episode at a glance: its loudness over time, where it leaves the target, and today\'s quota.',
                                'audiolinter'
                            );
                            ?>
                    </p>
                    <p class="audiolinter-page-actions">
                        <button type="button" class="button" data-audiolinter-report-trigger="dashboard">
                            <?php echo esc_html__('Report a problem', 'audiolinter'); ?>
                        </button>
                    </p>
                </div>
                <?php
                // Plan and today's quota only. Upload limit, delivery mode and
                // session lifetime are setup facts, shown in Settings under
                // "Connection & Delivery"; the overview is for the episodes.
                ?>
                <div class="audiolinter-stat-grid audiolinter-quota">
                    <div class="audiolinter-stat-card" data-account-usage-card="plan">
                        <span class="audiolinter-stat-label">
                            <?php echo esc_html__('Current plan', 'audiolinter'); ?>
                        </span>
                        <strong class="audiolinter-stat-value" data-account-usage-value>
                            <?php echo esc_html($planCard['value']); ?>
                        </strong>
                        <span class="audiolinter-stat-meta" data-account-usage-meta>
                            <?php echo esc_html($planCard['meta']); ?>
                        </span>
                        <span class="audiolinter-stat-detail" data-account-usage-detail>
                            <?php echo esc_html($planCard['detail']); ?>
                        </span>
                        <?php $this->renderPlanUpgradeLink($planCard); ?>
                    </div>
                    <?php foreach (array('analysis' => array(__('Analyses today', 'audiolinter'), $analysisUsageCard), 'fix' => array(__('Fixes today', 'audiolinter'), $fixUsageCard)) as $usageKey => $usageRow) : ?>
                        <div class="audiolinter-stat-card" data-account-usage-card="<?php echo esc_attr($usageKey); ?>">
                            <span class="audiolinter-stat-label"><?php echo esc_html($usageRow[0]); ?></span>
                            <strong class="audiolinter-stat-value" data-account-usage-value>
                                <?php echo esc_html($usageRow[1]['value']); ?>
                            </strong>
                            <span
                                class="audiolinter-meter"
                                data-account-usage-meter
                                style="<?php echo esc_attr('--al-level: ' . number_format((float) $usageRow[1]['level'], 3, '.', '')); ?>"
                                aria-hidden="true"
                            ></span>
                            <span class="audiolinter-stat-meta" data-account-usage-meta>
                                <?php echo esc_html($usageRow[1]['meta']); ?>
                            </span>
                            <span class="audiolinter-stat-detail" data-account-usage-detail>
                                <?php echo esc_html($usageRow[1]['detail']); ?>
                            </span>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="audiolinter-card audiolinter-card-spacious">
                <div class="audiolinter-card-header">
                    <div>
                        <h2 class="audiolinter-card-title">
                            <?php echo esc_html__('Recent analysis results', 'audiolinter'); ?>
                        </h2>
                        <p class="audiolinter-card-copy">
                            <?php
                            echo esc_html__(
                                'Open a post to inspect loudness, peaks, Dead Air, and any available repair actions.',
                                'audiolinter'
                            );
                            ?>
                        </p>
                    </div>
                </div>
                <div class="audiolinter-table-wrap">
                    <table class="widefat striped audiolinter-results-table">
                <thead>
                    <tr>
                        <th><?php echo esc_html__('Post', 'audiolinter'); ?></th>
                        <th><?php echo esc_html__('History', 'audiolinter'); ?></th>
                        <th><?php echo esc_html__('Status', 'audiolinter'); ?></th>
                        <th><?php echo esc_html__('LUFS', 'audiolinter'); ?></th>
                        <th><?php echo esc_html__('Peak', 'audiolinter'); ?></th>
                        <th><?php echo esc_html__('Dead Air', 'audiolinter'); ?></th>
                        <th><?php echo esc_html__('Loudness Range', 'audiolinter'); ?></th>
                        <th><?php echo esc_html__('Action', 'audiolinter'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$query->have_posts()) : ?>
                        <tr>
                            <td colspan="8">
                                <div class="audiolinter-empty-state">
                                    <span
                                        class="audiolinter-empty-state__icon dashicons dashicons-format-audio"
                                        aria-hidden="true"
                                    ></span>
                                    <p class="audiolinter-empty-state__title">
                                        <?php echo esc_html__('No analyzed posts yet', 'audiolinter'); ?>
                                    </p>
                                    <p class="audiolinter-empty-state__copy">
                                        <?php
                                        echo esc_html__(
                                            'Run an analysis on any post and the results will appear here.',
                                            'audiolinter'
                                        );
                                        ?>
                                    </p>
                                </div>
                            </td>
                        </tr>
                    <?php else : ?>
                        <?php while ($query->have_posts()) : ?>
                            <?php $query->the_post(); ?>
                            <?php
                            $postId = get_the_ID();
                            $qcData = $this->dataManager->getQcData((int) $postId);
                            // Each post is judged against its own target (Apple, Spotify, EBU…),
                            // so the hints below must not assume the Apple numbers.
                            $rowTargets = $this->dataManager->getAnalysisTargets(
                                $this->dataManager->getTargetForPost((int) $postId)
                            );
                            $insightsPayload = is_array($qcData) ? $qcData : array();
                            $fixArtifact = $this->dataManager->getFixArtifact((int) $postId);

                            if (!empty($fixArtifact['fixed_file'])) {
                                $insightsPayload['fixed_file'] = $fixArtifact['fixed_file'];
                            }
                            if (!empty($fixArtifact['fix_status'])) {
                                $insightsPayload['fix_status'] = $fixArtifact['fix_status'];
                            }
                            if (!empty($fixArtifact['fixed_filename'])) {
                                $insightsPayload['fixed_filename'] = $fixArtifact['fixed_filename'];
                            }
                            if (array_key_exists('download_available', $fixArtifact)) {
                                $insightsPayload['download_available'] = (bool) $fixArtifact['download_available'];
                            }
                            if (!empty($fixArtifact['download_expires_at'])) {
                                $insightsPayload['download_expires_at'] = $fixArtifact['download_expires_at'];
                            }
                            $analyzedAudioUrl = $this->dataManager->getAudioFile((int) $postId);
                            if ($analyzedAudioUrl !== '') {
                                $insightsPayload['source_filename'] = basename(
                                    (string) wp_parse_url($analyzedAudioUrl, PHP_URL_PATH)
                                );
                            }

                            $statusHtml = esc_html__('Not checked', 'audiolinter');
                            $lufsHtml = '&#8212;';
                            $peakHtml = 'N/A';
                            $deadairHtml = '0';
                            $lraHtml = '&#8212;';
                            $cellStatus = 'done';

                            if (
                                is_array($qcData)
                                && isset($qcData['status'])
                                && $qcData['status'] === 'processing'
                            ) {
                                $statusHtml = $processingSpinnerHtml
                                    . esc_html__('Analyzing...', 'audiolinter');
                                $cellStatus = 'processing';
                            } elseif (is_array($qcData) && isset($qcData['status'])) {
                                $cellStatus = 'done';

                                if ($qcData['status'] === 'error') {
                                    $statusHtml = $failedBadgeHtml
                                        . esc_html__('Aborted', 'audiolinter')
                                        . '</span>';
                                } elseif (
                                    $qcData['status'] === 'green'
                                    || $this->isQcLoudnessCompliant($qcData)
                                ) {
                                    // Loudness target met (LUFS + True Peak);
                                    // dead air alone no longer reads as Failed.
                                    $statusHtml = $passedBadgeHtml
                                        . esc_html__('Passed', 'audiolinter')
                                        . '</span>';
                                } else {
                                    $statusHtml = $failedBadgeHtml
                                        . esc_html__('Failed', 'audiolinter')
                                        . '</span>';
                                }

                                $lufsVal = isset($qcData['lufs']) ? (float) $qcData['lufs'] : null;
                                $peakVal = isset($qcData['peak_dbfs']) ? (float) $qcData['peak_dbfs'] : null;
                                $deadAirVal = isset($qcData['dead_air_incidents'])
                                    ? intval($qcData['dead_air_incidents'])
                                    : 0;

                                if ($lufsVal !== null) {
                                    if ($lufsVal < $rowTargets['target_lufs_min']) {
                                        $lufsTooltip = __(
                                            'Average loudness is below the recommended podcast range.',
                                            'audiolinter'
                                        );
                                    } elseif ($lufsVal > $rowTargets['target_lufs_max']) {
                                        $lufsTooltip = __(
                                            'Average loudness is above the recommended podcast range.',
                                            'audiolinter'
                                        );
                                    } else {
                                        $lufsTooltip = __('Within the recommended loudness range.', 'audiolinter');
                                    }

                                    $lufsHtml = sprintf(
                                        $tooltipSpanPrefix,
                                        esc_attr($lufsTooltip)
                                    )
                                        . esc_html(number_format($lufsVal, 1))
                                        . '</span>';
                                }

                                if ($peakVal !== null) {
                                    $peakTooltip = $peakVal > $rowTargets['target_peak_max']
                                        ? __(
                                            'Peak level is above the safe ceiling and may clip on some players.',
                                            'audiolinter'
                                        )
                                        : __('Peak level is within the recommended range.', 'audiolinter');
                                    $peakHtml = sprintf(
                                        $tooltipSpanPrefix,
                                        esc_attr($peakTooltip)
                                    )
                                        . esc_html(number_format($peakVal, 1))
                                        . ' dBTP</span>';
                                }

                                $deadAirTooltip = $deadAirVal > 0
                                    ? __(
                                        'Silent sections were detected and may sound like playback interruptions.',
                                        'audiolinter'
                                    )
                                    : __('No silent sections were detected.', 'audiolinter');

                                $deadairHtml = sprintf(
                                    $tooltipSpanPrefix,
                                    esc_attr($deadAirTooltip)
                                )
                                    . esc_html((string) $deadAirVal)
                                    . '</span>';

                                $lraVal = isset($qcData['lra']) && is_numeric($qcData['lra'])
                                    ? (float) $qcData['lra']
                                    : null;

                                if ($lraVal !== null) {
                                    $lraTooltip = $this->dataManager->getLraTier($lraVal) === 'high'
                                        ? __(
                                            'Loudness range is wide — some parts may sound much louder than others.',
                                            'audiolinter'
                                        )
                                        : __('Loudness range is informational and does not affect pass/fail status.', 'audiolinter');

                                    $lraHtml = sprintf(
                                        $tooltipSpanPrefix,
                                        esc_attr($lraTooltip)
                                    )
                                        . esc_html(number_format($lraVal, 1))
                                        . ' LU</span>';
                                }
                            }

                            $pendingTask = (
                                !empty($dashboardPendingTask['post_id'])
                                && (int) $dashboardPendingTask['post_id'] === $postId
                            )
                                ? $dashboardPendingTask
                                : array();

                            if (!empty($pendingTask['task_id'])) {
                                $statusHtml = $processingSpinnerHtml
                                    . esc_html__('Processing...', 'audiolinter');
                                $cellStatus = 'processing';
                            }
                            ?>
                            <tr
                                class="audiolinter-channel"
                                data-target-min="<?php echo esc_attr((string) $rowTargets['target_lufs_min']); ?>"
                                data-target-max="<?php echo esc_attr((string) $rowTargets['target_lufs_max']); ?>"
                                data-target-peak="<?php echo esc_attr((string) $rowTargets['target_peak_max']); ?>"
                            >
                                <td>
                                    <a href="<?php echo esc_url(get_edit_post_link($postId)); ?>">
                                        <?php echo esc_html(get_the_title()); ?>
                                    </a>
                                </td>
                                <td class="column-audiolinter_history">
                                    <div
                                        class="audiolinter-screen audiolinter-screen--compact"
                                        data-audiolinter-mini-screen
                                        data-post-id="<?php echo esc_attr((string) $postId); ?>"
                                        hidden
                                    ></div>
                                </td>
                                <td>
                                    <div
                                        class="audiolinter-table-cell"
                                        data-post-id="<?php echo esc_attr((string) $postId); ?>"
                                        data-status="<?php echo esc_attr($cellStatus); ?>"
                                        data-field="status"
                                    >
                                        <?php echo wp_kses($statusHtml, $this->allowedAdminFragmentTags()); ?>
                                    </div>
                                </td>
                                <td class="column-audiolinter_lufs">
                                    <?php echo wp_kses($lufsHtml, $this->allowedAdminFragmentTags()); ?>
                                </td>
                                <td class="column-audiolinter_peak">
                                    <?php echo wp_kses($peakHtml, $this->allowedAdminFragmentTags()); ?>
                                </td>
                                <td class="column-audiolinter_deadair">
                                    <?php echo wp_kses($deadairHtml, $this->allowedAdminFragmentTags()); ?>
                                </td>
                                <td class="column-audiolinter_lra">
                                    <?php echo wp_kses($lraHtml, $this->allowedAdminFragmentTags()); ?>
                                </td>
                                <td>
                                    <a
                                        href="#"
                                        class="button button-primary audiolinter-insights-btn"
                                        data-post-id="<?php echo esc_attr((string) $postId); ?>"
                                        data-insights="<?php echo esc_attr(wp_json_encode($insightsPayload)); ?>"
                                        data-pending-task="<?php echo esc_attr($pendingTask['task_id'] ?? ''); ?>"
                                        data-pending-action="<?php echo esc_attr($pendingTask['action'] ?? ''); ?>"
                                    >
                                        <?php
                                        echo esc_html__(
                                            'Detailed Insights',
                                            'audiolinter'
                                        );
                                        ?>
                                    </a>
                                </td>
                            </tr>
                        <?php endwhile; ?>
                    <?php endif; ?>
                </tbody>
            </table>
                </div>
            </div>
            <div id="audiolinterModal" class="audiolinter-modal-overlay">
                <div class="audiolinter-modal-content">
                    <span class="audiolinter-close-btn">&times;</span>
                    <h2>
                        <?php echo esc_html__('Detailed Audio Insights', 'audiolinter'); ?>
                        <span
                            class="dashicons dashicons-info-outline"
                            title="<?php
                                   echo esc_attr__(
                                       'Tip: Use the mouse wheel to zoom and drag the graph to scroll.',
                                       'audiolinter'
                                   );
                                    ?>"
                        ></span>
                    </h2>
                    <div class="audiolinter-insights-layout">
                        <aside class="audiolinter-insights-aside">
                            <button
                                type="button"
                                class="audiolinter-insights-toggle"
                                data-audiolinter-insights-toggle
                                aria-expanded="true"
                            >
                                <span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span>
                                <span class="audiolinter-insights-toggle__label">
                                    <?php echo esc_html__('Summary', 'audiolinter'); ?>
                                </span>
                            </button>
                            <div class="audiolinter-insights-aside__body">
                                <div id="audiolinterFixContainer"></div>
                            </div>
                        </aside>
                        <div class="audiolinter-insights-main">
                            <div class="audiolinter-tabs">
                                <button class="audiolinter-tab-btn active" data-tab="overview">
                                    <?php echo esc_html__('Overview', 'audiolinter'); ?>
                                </button>
                                <button class="audiolinter-tab-btn" data-tab="lufs">
                                    <?php echo esc_html__('LUFS (Loudness)', 'audiolinter'); ?>
                                </button>
                                <button class="audiolinter-tab-btn" data-tab="peak">
                                    <?php echo esc_html__('Peak Level', 'audiolinter'); ?>
                                </button>
                                <button class="audiolinter-tab-btn" data-tab="deadair">
                                    <?php echo esc_html__('Dead Air', 'audiolinter'); ?>
                                </button>
                            </div>
                            <div id="audiolinterTabInfo" class="audiolinter-tab-info"></div>
                            <div class="audiolinter-chart-container">
                                <canvas id="lufsChart"></canvas>
                            </div>
                            <h3><?php echo esc_html__('Critical Sections (Action Required)', 'audiolinter'); ?></h3>
                            <div id="audiolinterActionList" class="audiolinter-action-list"></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <?php
        $this->renderSupportDialog();
        wp_reset_postdata();
    }

    /**
     * Rendert die Einstellungsseite des Plugins.
     */
    public function renderSettingsPage(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $allPostTypes = get_post_types(array('public' => true), 'objects');
        $activePostTypes = $this->dataManager->getActivePostTypes();
        $backendUrl = $this->dataManager->getBackendUrl();
        $autoAnalyze = $this->dataManager->getAutoAnalyze();
        $availableTargets = $this->dataManager->getAvailableTargets();
        $defaultTarget = $this->dataManager->getDefaultTargetName();
        $webhookToken = $this->dataManager->getWebhookToken();
        $apiKey = $this->dataManager->getApiKey();
        $legalConsent = $this->dataManager->getLegalConsent();
        $lemonCheckoutUrl = $this->dataManager->getLemonCheckoutUrl();
        $lemonCheckoutMonthlyUrl = $this->dataManager->getLemonCheckoutMonthlyUrl();
        $lemonCheckoutYearlyUrl = $this->dataManager->getLemonCheckoutYearlyUrl();
        $enterpriseContactUrl = $this->dataManager->getEnterpriseContactUrl();
        $supportUrl = $this->dataManager->getSupportUrl();
        $webhookConfig = $this->dataManager->getWebhookConfig();
        $uploadLimitLabel = size_format($this->dataManager->getUploadMaxFileSizeBytes(), 1);
        $uploadSessionTtlHours = $this->dataManager->getUploadSessionTtlHours();
        $usageSnapshot = $this->getAccountUsageSnapshot();
        $planCard = $this->buildPlanCardData($usageSnapshot);
        $analysisUsageCard = $this->buildUsageCardData($usageSnapshot, 'analysis');
        $fixUsageCard = $this->buildUsageCardData($usageSnapshot, 'fix');
        $diagnosticResponse = wp_remote_get(
            $backendUrl . '/health',
            array(
                'timeout' => 10,
                'headers' => array(
                    'Accept' => 'application/json',
                ),
            )
        );

        $backendHealthSummary = __('Backend status could not be determined.', 'audiolinter');
        $backendHealthDetails = '';

        if (is_wp_error($diagnosticResponse)) {
            $backendHealthSummary = __('Backend is currently unreachable from WordPress.', 'audiolinter');
            $backendHealthDetails = $diagnosticResponse->get_error_message();
        } else {
            $statusCode = (int) wp_remote_retrieve_response_code($diagnosticResponse);
            $body = trim((string) wp_remote_retrieve_body($diagnosticResponse));

            if ($statusCode >= 200 && $statusCode < 300) {
                $backendHealthSummary = __('Backend connection is healthy.', 'audiolinter');
            } else {
                $backendHealthSummary = __('Backend responded, but not with a healthy status.', 'audiolinter');
            }

            $backendHealthDetails = sprintf(
                'HTTP %d%s',
                $statusCode,
                $body !== '' ? ' - ' . $body : ''
            );
        }
        ?>
        <div class="wrap audiolinter-admin-shell">
            <div class="audiolinter-page-hero">
                <div>
                    <p class="audiolinter-eyebrow">
                        <?php echo esc_html__('Plugin configuration', 'audiolinter'); ?>
                    </p>
                    <h1><?php echo esc_html__('AudioLinter Settings', 'audiolinter'); ?></h1>
                    <p class="audiolinter-page-intro">
                        <?php
                        echo esc_html__(
                            'Connect WordPress to your AudioLinter backend, choose where the QC tools appear, and keep the delivery setup easy to understand for editors.',
                            'audiolinter'
                        );
                        ?>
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
                <div class="audiolinter-settings-summary">
                    <div class="audiolinter-stat-card">
                        <span class="audiolinter-stat-label">
                            <?php echo esc_html__('Connected backend', 'audiolinter'); ?>
                        </span>
                        <strong class="audiolinter-stat-value">
                            <?php echo esc_html($backendHealthSummary); ?>
                        </strong>
                        <span class="audiolinter-stat-meta">
                            <?php echo esc_html($backendUrl); ?>
                        </span>
                    </div>
                    <div class="audiolinter-stat-card">
                        <span class="audiolinter-stat-label">
                            <?php echo esc_html__('Delivery mode', 'audiolinter'); ?>
                        </span>
                        <strong class="audiolinter-stat-value">
                            <?php echo esc_html((string) $webhookConfig['label']); ?>
                        </strong>
                        <span class="audiolinter-stat-meta">
                            <?php echo esc_html((string) $webhookConfig['message']); ?>
                        </span>
                    </div>
                    <div class="audiolinter-stat-card">
                        <span class="audiolinter-stat-label">
                            <?php echo esc_html__('Upload policy', 'audiolinter'); ?>
                        </span>
                        <strong class="audiolinter-stat-value">
                            <?php echo esc_html($uploadLimitLabel); ?>
                        </strong>
                        <span class="audiolinter-stat-meta">
                            <?php
                            echo esc_html(
                                sprintf(
                                    /* translators: %d: upload session lifetime in hours. */
                                    __('Sessions expire after %d hours', 'audiolinter'),
                                    $uploadSessionTtlHours
                                )
                            );
                            ?>
                        </span>
                    </div>
                    <div class="audiolinter-stat-card">
                        <span class="audiolinter-stat-label">
                            <?php echo esc_html__('Current plan', 'audiolinter'); ?>
                        </span>
                        <strong class="audiolinter-stat-value">
                            <?php echo esc_html($planCard['value']); ?>
                        </strong>
                        <span class="audiolinter-stat-meta">
                            <?php echo esc_html($planCard['meta']); ?>
                        </span>
                        <span class="audiolinter-stat-detail">
                            <?php echo esc_html($planCard['detail']); ?>
                        </span>
                        <?php $this->renderPlanUpgradeLink($planCard); ?>
                    </div>
                    <div class="audiolinter-stat-card">
                        <span class="audiolinter-stat-label">
                            <?php echo esc_html__('Analyses today', 'audiolinter'); ?>
                        </span>
                        <strong class="audiolinter-stat-value">
                            <?php echo esc_html($analysisUsageCard['value']); ?>
                        </strong>
                        <span class="audiolinter-stat-meta">
                            <?php echo esc_html($analysisUsageCard['meta']); ?>
                        </span>
                        <span class="audiolinter-stat-detail">
                            <?php echo esc_html($analysisUsageCard['detail']); ?>
                        </span>
                    </div>
                    <div class="audiolinter-stat-card">
                        <span class="audiolinter-stat-label">
                            <?php echo esc_html__('Fixes today', 'audiolinter'); ?>
                        </span>
                        <strong class="audiolinter-stat-value">
                            <?php echo esc_html($fixUsageCard['value']); ?>
                        </strong>
                        <span class="audiolinter-stat-meta">
                            <?php echo esc_html($fixUsageCard['meta']); ?>
                        </span>
                        <span class="audiolinter-stat-detail">
                            <?php echo esc_html($fixUsageCard['detail']); ?>
                        </span>
                    </div>
                </div>
                <div class="audiolinter-card audiolinter-card-spacious">
                    <div class="audiolinter-card-header">
                        <div>
                            <h2 class="audiolinter-card-title">
                                <?php echo esc_html__('Core configuration', 'audiolinter'); ?>
                            </h2>
                                <p class="audiolinter-card-copy">
                                    <?php
                                    echo esc_html__(
                                        'These settings define how AudioLinter connects, where it is available, and how quickly editors can start an analysis.',
                                        'audiolinter'
                                    );
                                    ?>
                            </p>
                        </div>
                    </div>
                    <form method="post" action="options.php" class="audiolinter-settings-form">
                        <?php settings_fields('audiolinter_settings_group'); ?>

                        <?php if ($apiKey === '') : ?>
                            <?php
                            // First run: lead with the one thing that has to
                            // happen, and name the free tier's limit before
                            // signup rather than after. Everything below this
                            // panel is configuration for people who are already
                            // set up.
                            ?>
                            <div class="audiolinter-settings-panel audiolinter-setup-panel">
                                <div class="audiolinter-settings-panel-header">
                                    <h3><?php echo esc_html__('Get started', 'audiolinter'); ?></h3>
                                    <p>
                                        <?php
                                        echo esc_html__(
                                            'AudioLinter analyses your audio on our servers, so it needs a free API key. Two steps, about two minutes.',
                                            'audiolinter'
                                        );
                                        ?>
                                    </p>
                                </div>

                                <ol class="audiolinter-setup-steps">
                                    <li>
                                        <?php
                                        echo esc_html__(
                                            'Request a free key with your email address — it arrives by email.',
                                            'audiolinter'
                                        );
                                        ?>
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
                                        <?php
                                        echo esc_html__(
                                            'Paste it below, tick the processing consent, and save.',
                                            'audiolinter'
                                        );
                                        ?>
                                    </li>
                                </ol>

                                <p class="audiolinter-setting-help">
                                    <?php
                                    echo esc_html__(
                                        'The free tier covers a set number of analyses per day. Repairs are part of the Pro plan — you can upgrade later from inside WordPress, and your key stays the same.',
                                        'audiolinter'
                                    );
                                    ?>
                                </p>
                            </div>
                        <?php endif; ?>

                        <div class="audiolinter-settings-panel">
                            <div class="audiolinter-settings-panel-header">
                                <h3><?php echo esc_html__('License & editor behavior', 'audiolinter'); ?></h3>
                                <p>
                                    <?php
                                    echo esc_html__(
                                        'These are the day-to-day settings editors and site owners usually care about.',
                                        'audiolinter'
                                    );
                                    ?>
                                </p>
                            </div>

                            <div class="audiolinter-setting-field">
                                <label for="audiolinter_api_key" class="audiolinter-setting-label">
                                    <?php echo esc_html__('Your AudioLinter API key', 'audiolinter'); ?>
                                </label>
                                <p class="audiolinter-setting-help">
                                    <?php
                                    echo esc_html__(
                                        'This connects your WordPress site to your licensed AudioLinter account.',
                                        'audiolinter'
                                    );
                                    ?>
                                </p>
                                <?php
                                // Masked by default: the API key is the only
                                // credential a customer has, and it was rendered
                                // as plain text — visible in screenshots, screen
                                // shares and over-the-shoulder (SEC-14).
                                $this->renderSecretField(
                                    'audiolinter_api_key',
                                    $apiKey,
                                    AUDIOLINTER_OPTION_API_KEY
                                );
                                ?>
                            </div>

                            <div class="audiolinter-setting-field">
                                <span class="audiolinter-setting-label">
                                    <?php echo esc_html__('Active post types', 'audiolinter'); ?>
                                </span>
                                <p class="audiolinter-setting-help">
                                    <?php
                                    echo esc_html__(
                                        'Choose where the AudioLinter metabox should be available in the WordPress editor.',
                                        'audiolinter'
                                    );
                                    ?>
                                </p>
                                <div class="audiolinter-choice-grid">
                                    <?php foreach ($allPostTypes as $post_type) : ?>
                                        <label class="audiolinter-choice-card">
                                            <input
                                                type="checkbox"
                                                name="<?php echo esc_attr(AUDIOLINTER_OPTION_ACTIVE_POST_TYPES); ?>[]"
                                                value="<?php echo esc_attr($post_type->name); ?>"
                                                <?php checked(in_array($post_type->name, $activePostTypes, true)); ?>
                                            />
                                            <span class="audiolinter-choice-card-copy">
                                                <strong>
                                                    <?php echo esc_html($post_type->labels->singular_name); ?>
                                                </strong>
                                                <span><?php echo esc_html($post_type->name); ?></span>
                                            </span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            </div>

                            <div class="audiolinter-setting-field">
                                <label class="audiolinter-toggle-row">
                                    <span class="audiolinter-toggle-copy">
                                        <strong>
                                            <?php echo esc_html__('Auto-analyze after selection', 'audiolinter'); ?>
                                        </strong>
                                        <span>
                                            <?php
                                            echo esc_html__(
                                                'Start the analysis automatically as soon as an editor chooses a file.',
                                                'audiolinter'
                                            );
                                            ?>
                                        </span>
                                    </span>
                                    <span class="audiolinter-toggle-control">
                                        <input
                                            type="checkbox"
                                            name="<?php echo esc_attr(AUDIOLINTER_OPTION_AUTO_ANALYZE); ?>"
                                            value="1"
                                            <?php checked($autoAnalyze); ?>
                                        />
                                    </span>
                                </label>
                            </div>

                            <div class="audiolinter-setting-field">
                                <div class="audiolinter-toggle-row">
                                    <span class="audiolinter-toggle-copy">
                                        <strong><?php echo esc_html__('Publication target', 'audiolinter'); ?></strong>
                                        <span>
                                            <?php
                                            echo esc_html__(
                                                'Which platform this site publishes to. It decides the loudness a file is judged against and repaired to. Individual posts can be set differently.',
                                                'audiolinter'
                                            );
                                            ?>
                                        </span>
                                    </span>
                                    <label class="screen-reader-text" for="audiolinter-target">
                                        <?php echo esc_html__('Publication target', 'audiolinter'); ?>
                                    </label>
                                    <select
                                        id="audiolinter-target"
                                        name="<?php echo esc_attr(AUDIOLINTER_OPTION_TARGET); ?>"
                                    >
                                        <?php foreach ($availableTargets as $targetKey => $targetSpec) : ?>
                                            <option
                                                value="<?php echo esc_attr($targetKey); ?>"
                                                <?php selected($defaultTarget, $targetKey); ?>
                                            >
                                                <?php
                                                printf(
                                                    /* translators: 1: platform name, 2: loudness target in LUFS. */
                                                    esc_html__('%1$s — %2$s LUFS', 'audiolinter'),
                                                    esc_html($targetSpec['label']),
                                                    esc_html(number_format((float) $targetSpec['lufs'], 0))
                                                );
                                                ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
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
                            </div>

                            <div class="audiolinter-setting-field audiolinter-consent-field<?php echo $legalConsent ? '' : ' audiolinter-consent-field--required'; ?>">
                                <?php if (!$legalConsent) : ?>
                                    <p class="audiolinter-consent-required-badge" role="alert">
                                        <?php
                                        echo esc_html__(
                                            'Action required: AudioLinter stays blocked until you accept this consent below and save.',
                                            'audiolinter'
                                        );
                                        ?>
                                    </p>
                                <?php endif; ?>
                                <label class="audiolinter-toggle-row" for="audiolinter_legal_consent">
                                    <span class="audiolinter-toggle-copy">
                                        <strong>
                                            <?php echo esc_html__('External processing consent', 'audiolinter'); ?>
                                        </strong>
                                        <span>
                                            <?php
                                            $legalConsentLabel = __(
                                                'I agree to the <a href="https://audiolinter.com/terms" target="_blank" rel="noopener noreferrer">Terms of Service</a> and <a href="https://audiolinter.com/datenschutz" target="_blank" rel="noopener noreferrer">Privacy Policy</a>, and consent to sending audio files to AudioLinter servers for processing.',
                                                'audiolinter'
                                            );
                                            echo wp_kses(
                                                $legalConsentLabel,
                                                array(
                                                    'a' => array(
                                                        'href' => array(),
                                                        'target' => array(),
                                                        'rel' => array(),
                                                    ),
                                                )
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
                                    <?php
                                    echo esc_html__(
                                        'AudioLinter sends selected audio files to the external service at api.audiolinter.com. Analysis and upload actions stay blocked until this consent is saved.',
                                        'audiolinter'
                                    );
                                    ?>
                                </p>
                            </div>
                        </div>

                        <details class="audiolinter-settings-advanced">
                            <summary>
                                <?php echo esc_html__('Advanced configuration', 'audiolinter'); ?>
                            </summary>
                            <div class="audiolinter-settings-panel audiolinter-settings-panel-muted">
                                <div class="audiolinter-settings-panel-header">
                                    <h3><?php echo esc_html__('Technical integration', 'audiolinter'); ?></h3>
                                    <p>
                                        <?php
                                        echo esc_html__(
                                            'These settings are mainly useful when you are changing infrastructure or maintaining the plugin setup.',
                                            'audiolinter'
                                        );
                                        ?>
                                    </p>
                                </div>

                                <div class="audiolinter-setting-field">
                                    <label for="audiolinter_backend_url" class="audiolinter-setting-label">
                                        <?php echo esc_html__('AudioLinter service URL', 'audiolinter'); ?>
                                    </label>
                                    <p class="audiolinter-setting-help">
                                        <?php
                                        echo esc_html__(
                                            'Leave this as it is. It only changes for a self-hosted or staging AudioLinter service; pointing it anywhere else stops analyses from working.',
                                            'audiolinter'
                                        );
                                        ?>
                                    </p>
                                    <input
                                        type="text"
                                        id="audiolinter_backend_url"
                                        name="<?php echo esc_attr(AUDIOLINTER_OPTION_BACKEND_URL); ?>"
                                        value="<?php echo esc_attr($backendUrl); ?>"
                                        class="regular-text"
                                    />
                                </div>

                                <div class="audiolinter-setting-field">
                                    <label for="audiolinter_support_url" class="audiolinter-setting-label">
                                        <?php echo esc_html__('Support / report URL', 'audiolinter'); ?>
                                    </label>
                                    <p class="audiolinter-setting-help">
                                        <?php
                                        echo esc_html__(
                                            'Optional external help, support, or bug-report page used by in-plugin CTAs.',
                                            'audiolinter'
                                        );
                                        ?>
                                    </p>
                                    <input
                                        type="url"
                                        id="audiolinter_support_url"
                                        name="<?php echo esc_attr(AUDIOLINTER_OPTION_SUPPORT_URL); ?>"
                                        value="<?php echo esc_attr($supportUrl); ?>"
                                        class="regular-text"
                                        placeholder="https://your-site.example.com/support"
                                    />
                                </div>

                                <div class="audiolinter-setting-field">
                                    <label for="audiolinter_webhook_token" class="audiolinter-setting-label">
                                        <?php echo esc_html__('Webhook secret token', 'audiolinter'); ?>
                                    </label>
                                    <p class="audiolinter-setting-help">
                                        <?php
                                        echo esc_html__(
                                            'Readonly token used to verify incoming delivery callbacks from the AudioLinter backend.',
                                            'audiolinter'
                                        );
                                        ?>
                                    </p>
                                    <?php
                                    // Same treatment as the API key: this is a
                                    // shared secret, so it must not sit on screen
                                    // in the clear just because it is readonly.
                                    $this->renderSecretField(
                                        'audiolinter_webhook_token',
                                        $webhookToken,
                                        null
                                    );
                                    ?>
                                    <p>
                                        <button
                                            type="button"
                                            class="button"
                                            data-audiolinter-rotate-token
                                        >
                                            <?php echo esc_html__('Generate a new token', 'audiolinter'); ?>
                                        </button>
                                        <span
                                            class="audiolinter-rotate-feedback"
                                            role="status"
                                            aria-live="polite"
                                        ></span>
                                    </p>
                                    <p class="audiolinter-setting-help">
                                        <?php
                                        echo esc_html__(
                                            'Generate a new token if this one may have been exposed — in a screenshot, a screen share or a support ticket. No backend change is needed.',
                                            'audiolinter'
                                        );
                                        ?>
                                    </p>
                                </div>
                            </div>
                        </details>

                        <?php submit_button(__('Save', 'audiolinter')); ?>
                    </form>
                </div>
                <div class="audiolinter-card audiolinter-card-spacious">
                    <h2 class="audiolinter-card-title">
                        <?php echo esc_html__('Connection & Delivery', 'audiolinter'); ?>
                    </h2>
                    <p class="audiolinter-card-copy">
                        <?php
                        echo esc_html__(
                            'This section explains how status updates arrive in WordPress and what upload rules your editors should expect.',
                            'audiolinter'
                        );
                        ?>
                    </p>
                    <div class="audiolinter-notice-list">
                        <div class="audiolinter-inline-notice">
                            <strong><?php echo esc_html__('Delivery mode:', 'audiolinter'); ?></strong>
                            <?php echo esc_html((string) $webhookConfig['message']); ?>
                        </div>
                        <div class="audiolinter-inline-notice">
                            <strong><?php echo esc_html__('Backend connection:', 'audiolinter'); ?></strong>
                            <?php echo esc_html($backendHealthSummary); ?>
                        </div>
                            <div class="audiolinter-inline-notice">
                                <?php
                                echo esc_html__(
                                    'Public sites use webhook delivery. Local and private development URLs automatically use polling-only mode.',
                                    'audiolinter'
                                );
                                ?>
                        </div>
                        <div class="audiolinter-inline-notice">
                            <?php
                                echo esc_html(
                                    sprintf(
                                        /* translators: %d: upload session lifetime in hours. */
                                        __(
                                            'Secure upload sessions expire automatically after %d hours if an upload is not completed.',
                                            'audiolinter'
                                        ),
                                        $this->dataManager->getUploadSessionTtlHours()
                                    )
                                );
                            ?>
                        </div>
                        <div class="audiolinter-inline-notice">
                            <?php
                            echo esc_html(
                                sprintf(
                                    /* translators: %s: maximum upload size per file, e.g. "1 GB". */
                                    __('Current upload limit: %s per audio file.', 'audiolinter'),
                                    size_format($this->dataManager->getUploadMaxFileSizeBytes(), 1)
                                )
                            );
                            ?>
                        </div>
                    </div>
                <details style="margin-top: 16px;">
                    <summary><strong><?php echo esc_html__('Advanced diagnostics', 'audiolinter'); ?></strong></summary>
                    <div style="margin-top: 12px;">
                        <p>
                            <strong><?php echo esc_html__('Webhook URL:', 'audiolinter'); ?></strong>
                            <?php
                            echo esc_html(
                                is_string($webhookConfig['url']) && $webhookConfig['url'] !== ''
                                    ? $webhookConfig['url']
                                    : __('Disabled for local/private site URLs', 'audiolinter')
                            );
                            ?>
                        </p>
                        <p>
                            <strong><?php echo esc_html__('Backend health details:', 'audiolinter'); ?></strong>
                            <?php echo esc_html($backendHealthDetails); ?>
                        </p>
                        <p>
                            <strong><?php echo esc_html__('Upload limit:', 'audiolinter'); ?></strong>
                            <?php
                            /* translators: %s: maximum upload size per file, e.g. "1 GB". */
                            echo esc_html(sprintf(__('%s per audio file', 'audiolinter'), $uploadLimitLabel));
                            ?>
                        </p>
                        <p>
                            <strong><?php echo esc_html__('Upload session lifetime:', 'audiolinter'); ?></strong>
                            <?php
                            /* translators: %d: upload session lifetime in hours. */
                            echo esc_html(sprintf(__('%d hours', 'audiolinter'), $uploadSessionTtlHours));
                            ?>
                        </p>
                    </div>
                </details>
                </div>
            </div>
        </div>
        <?php
        $this->renderSupportDialog();
    }

    /**
     * Rendert die Hilfeseite mit Produkt-Einstieg und Troubleshooting.
     */
    public function renderHelpPage(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $supportUrl = $this->dataManager->getSupportUrl();

        ?>
        <div class="wrap audiolinter-admin-shell">
            <div class="audiolinter-page-hero">
                <div>
                    <p class="audiolinter-eyebrow">
                        <?php echo esc_html__('Guides & troubleshooting', 'audiolinter'); ?>
                    </p>
                    <h1><?php echo esc_html__('AudioLinter Help', 'audiolinter'); ?></h1>
                        <p class="audiolinter-page-intro">
                            <?php
                            echo esc_html__(
                                'Understand what AudioLinter checks, what the results mean, and what to do when a file is too loud, too quiet, or contains Dead Air.',
                                'audiolinter'
                            );
                            ?>
                    </p>
                </div>
                <div class="audiolinter-stat-grid">
                    <div class="audiolinter-stat-card">
                        <span class="audiolinter-stat-label">
                            <?php echo esc_html__('Target loudness', 'audiolinter'); ?>
                        </span>
                        <strong class="audiolinter-stat-value">
                            <?php echo esc_html__('-16 LUFS', 'audiolinter'); ?>
                        </strong>
                        <span class="audiolinter-stat-meta">
                            <?php
                            echo esc_html__(
                                'recommended podcast target range: -16.5 to -15.5 LUFS',
                                'audiolinter'
                            );
                            ?>
                        </span>
                    </div>
                    <div class="audiolinter-stat-card">
                        <span class="audiolinter-stat-label">
                            <?php echo esc_html__('Peak ceiling', 'audiolinter'); ?>
                        </span>
                        <strong class="audiolinter-stat-value">
                            <?php echo esc_html__('-1.0 dBTP', 'audiolinter'); ?>
                        </strong>
                        <span class="audiolinter-stat-meta">
                            <?php
                            echo esc_html__(
                                'helps avoid clipping and harsh playback on some players',
                                'audiolinter'
                            );
                            ?>
                        </span>
                    </div>
                    <div class="audiolinter-stat-card">
                        <span class="audiolinter-stat-label">
                            <?php echo esc_html__('Dead Air goal', 'audiolinter'); ?>
                        </span>
                        <strong class="audiolinter-stat-value">
                            <?php echo esc_html__('0 segments', 'audiolinter'); ?>
                        </strong>
                        <span class="audiolinter-stat-meta">
                            <?php
                            echo esc_html__(
                                'silent gaps should be intentional, not accidental dropouts',
                                'audiolinter'
                            );
                            ?>
                        </span>
                    </div>
                </div>
            </div>

            <div class="audiolinter-help-grid">
                <div class="audiolinter-card audiolinter-card-spacious">
                    <div class="audiolinter-card-header">
                        <div>
                            <h2 class="audiolinter-card-title">
                                <?php echo esc_html__('How AudioLinter fits into your workflow', 'audiolinter'); ?>
                            </h2>
                            <p class="audiolinter-card-copy">
                                <?php
                                echo esc_html__(
                                    'AudioLinter checks a source file, explains the important metrics, and can optionally create a repaired version. It does not automatically replace your post audio unless you explicitly choose a later workflow for that.',
                                    'audiolinter'
                                );
                                ?>
                            </p>
                        </div>
                    </div>
                    <div class="audiolinter-help-steps">
                        <div class="audiolinter-help-step">
                            <span class="audiolinter-help-step-number">1</span>
                            <div>
                                <h3><?php echo esc_html__('Choose a file', 'audiolinter'); ?></h3>
                                <p>
                                    <?php
                                    echo esc_html__(
                                        'Upload from your computer or pick an item from the WordPress Media Library.',
                                        'audiolinter'
                                    );
                                    ?>
                                </p>
                            </div>
                        </div>
                        <div class="audiolinter-help-step">
                            <span class="audiolinter-help-step-number">2</span>
                            <div>
                                <h3><?php echo esc_html__('Review the result', 'audiolinter'); ?></h3>
                                <p>
                                    <?php
                                    echo esc_html__(
                                        'Check loudness, peak level, duration, and whether accidental silent gaps were found.',
                                        'audiolinter'
                                    );
                                    ?>
                                </p>
                            </div>
                        </div>
                        <div class="audiolinter-help-step">
                            <span class="audiolinter-help-step-number">3</span>
                            <div>
                                <h3><?php echo esc_html__('Repair if needed', 'audiolinter'); ?></h3>
                                <p>
                                    <?php
                                    echo esc_html__(
                                        'If the file fails, AudioLinter can create a repaired version and re-analyze that output.',
                                        'audiolinter'
                                    );
                                    ?>
                                </p>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="audiolinter-card audiolinter-card-spacious">
                    <h2 class="audiolinter-card-title">
                        <?php echo esc_html__('What each result means', 'audiolinter'); ?>
                    </h2>
                    <div class="audiolinter-help-topic-list">
                        <div class="audiolinter-help-topic">
                            <h3><?php echo esc_html__('Too loud', 'audiolinter'); ?></h3>
                            <p>
                                <?php
                                echo esc_html__(
                                    'The average loudness is above the recommended podcast range. Lower the overall gain slightly and export again, or use Fix loudness to create a repaired version.',
                                    'audiolinter'
                                );
                                ?>
                            </p>
                        </div>
                        <div class="audiolinter-help-topic">
                            <h3><?php echo esc_html__('Too quiet', 'audiolinter'); ?></h3>
                            <p>
                                <?php
                                echo esc_html__(
                                    'The average loudness is below the target range. Raise the track level carefully and check that you still stay below the peak ceiling.',
                                    'audiolinter'
                                );
                                ?>
                            </p>
                        </div>
                        <div class="audiolinter-help-topic">
                            <h3><?php echo esc_html__('Peak too high', 'audiolinter'); ?></h3>
                            <p>
                                <?php
                                echo esc_html__(
                                    'Short spikes can clip even when the overall file feels quiet enough. Use a true-peak limiter or lower the master level until the true peak sits below -1.0 dBTP.',
                                    'audiolinter'
                                );
                                ?>
                            </p>
                        </div>
                        <div class="audiolinter-help-topic">
                            <h3><?php echo esc_html__('Dead Air found', 'audiolinter'); ?></h3>
                            <p>
                                <?php
                                echo esc_html__(
                                    'Dead Air usually means unintended silence, missing audio, or abrupt gaps. Review the flagged sections and remove or repair them before publishing.',
                                    'audiolinter'
                                );
                                ?>
                            </p>
                        </div>
                    </div>
                </div>

                <div class="audiolinter-card audiolinter-card-spacious">
                    <h2 class="audiolinter-card-title">
                        <?php echo esc_html__('Troubleshooting', 'audiolinter'); ?>
                    </h2>
                    <div class="audiolinter-notice-list">
                        <div class="audiolinter-inline-notice">
                            <strong><?php echo esc_html__('Upload failed', 'audiolinter'); ?></strong>
                            <?php
                            echo esc_html__(
                                'Check the file size, supported format, and your current connection. Large files may also fail when a storage session expires before the upload completes.',
                                'audiolinter'
                            );
                            ?>
                        </div>
                        <div class="audiolinter-inline-notice">
                            <strong><?php echo esc_html__('Analysis is still queued', 'audiolinter'); ?></strong>
                            <?php
                            echo esc_html__(
                                'This usually means the upload has finished and the cloud worker is waiting to process the file. On local sites, status updates continue through polling instead of webhooks.',
                                'audiolinter'
                            );
                            ?>
                        </div>
                        <div class="audiolinter-inline-notice">
                            <strong><?php echo esc_html__('Repair file is missing later', 'audiolinter'); ?></strong>
                            <?php
                            echo esc_html__(
                                'Repaired files are temporary delivery artifacts. If a file expired, run the repair flow again or save the repaired version while it is still available.',
                                'audiolinter'
                            );
                            ?>
                        </div>
                        <div class="audiolinter-inline-notice">
                            <strong><?php echo esc_html__('Quota reached', 'audiolinter'); ?></strong>
                            <?php
                            echo esc_html__(
                                'When your analysis or fix quota is exhausted, the plugin will show an upgrade path instead of silently failing.',
                                'audiolinter'
                            );
                            ?>
                        </div>
                    </div>
                </div>

                <div class="audiolinter-card audiolinter-card-spacious">
                    <h2 class="audiolinter-card-title">
                        <?php echo esc_html__('Editor checklist before publishing', 'audiolinter'); ?>
                    </h2>
                    <ul class="audiolinter-help-checklist">
                        <li>
                            <?php
                            echo esc_html__(
                                'The final result is green or the remaining warning is editorially intentional.',
                                'audiolinter'
                            );
                            ?>
                        </li>
                        <li><?php echo esc_html__('True peak stays below -1.0 dBTP.', 'audiolinter'); ?></li>
                        <li>
                            <?php
                            echo esc_html__(
                                'No accidental Dead Air remains in the flagged timestamps.',
                                'audiolinter'
                            );
                            ?>
                        </li>
                        <li>
                            <?php
                            echo esc_html__(
                                'If you used Fix loudness, you downloaded or saved the repaired version you actually want to publish.',
                                'audiolinter'
                            );
                            ?>
                        </li>
                    </ul>
                </div>

                <div class="audiolinter-card audiolinter-card-spacious">
                    <div class="audiolinter-card-header">
                        <div>
                            <h2 class="audiolinter-card-title">
                                <?php echo esc_html__('Need help or found a bug?', 'audiolinter'); ?>
                            </h2>
                            <p class="audiolinter-card-copy">
                                <?php
                                echo esc_html__(
                                    'Use the support link below if something looks wrong, a result feels inconsistent, or you want to report a bug from the plugin UI.',
                                    'audiolinter'
                                );
                                ?>
                            </p>
                        </div>
                    </div>
                    <p>
                        <a class="button button-primary" href="<?php echo esc_url($supportUrl); ?>">
                            <?php echo esc_html__('Open help & report page', 'audiolinter'); ?>
                        </a>
                        <button type="button" class="button" data-audiolinter-report-trigger="help">
                            <?php echo esc_html__('Report a problem', 'audiolinter'); ?>
                        </button>
                    </p>
                </div>
            </div>
        </div>
        <?php
        $this->renderSupportDialog();
    }

    /**
     * Rendert ein maskiertes Secret-Feld mit Sichtbarkeits-Umschalter.
     *
     * Secrets (API-Key, Webhook-Token) standen zuvor als `type="text"` offen im
     * Formular und landeten damit in Screenshots, Screen-Sharings und
     * Support-Tickets. Sie werden jetzt wie Passwoerter maskiert; der
     * Umschalter deckt sie bei Bedarf auf (SEC-14).
     *
     * @param string      $fieldId    Die DOM-/Label-ID des Feldes.
     * @param string      $value      Der anzuzeigende Secret-Wert.
     * @param string|null $optionName Options-Name, oder null fuer Readonly-Felder,
     *                                die nicht mitgespeichert werden.
     */
    private function renderSecretField(
        string $fieldId,
        string $value,
        ?string $optionName
    ): void {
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

    /**
     * Liefert die fuer JS benoetigten Analyse-Zielwerte.
     *
     * upgradeOptions und analysisTargets sind verschachtelte Arrays, targets ist
     * eine Tabelle davon, canUpgrade ist ein Capability-Flag, der Rest sind
     * Strings — daher der breite Wert-Typ.
     *
     * @return array<string, array<string, array<string, float|string>|float|string>|bool|string>
     */
    private function getCoreScriptData(): array
    {
        return array(
            'restBaseUrl' => esc_url_raw(rest_url()),
            'nonce' => wp_create_nonce('wp_rest'),
            'lemonCheckoutUrl' => $this->dataManager->getLemonCheckoutUrl(),
            'upgradeOptions' => $this->dataManager->getUpgradeOptions(),
            // Only the capability that owns the licence may start a checkout;
            // authors hitting the quota wall are told to ask an administrator.
            'canUpgrade' => current_user_can('manage_options'),
            'supportUrl' => $this->dataManager->getSupportUrl(),
            'analysisTargets' => $this->dataManager->getAnalysisTargets(),
            // Keyed by target name, so a screen that names a per-file override
            // resolves the same thresholds the server used.
            'targets' => $this->targetThresholdTable(),
        );
    }

    /**
     * Liefert die Schwellenwerte aller Ziele, nach Zielnamen indiziert.
     *
     * @return array<string, array<string, float|string>>
     */
    private function targetThresholdTable(): array
    {
        $table = array();
        foreach (array_keys($this->dataManager->getAvailableTargets()) as $name) {
            $table[$name] = $this->dataManager->getAnalysisTargets($name);
        }

        return $table;
    }

    /**
     * Registriert die AudioLinter-Meta-Box fuer aktive Post Types.
     */
    public function addMetaBox(): void
    {
        add_meta_box(
            'audiolinter_meta_box',
            __('AudioLinter QC', 'audiolinter'),
            array($this, 'renderMetaBox'),
            $this->dataManager->getActivePostTypes(),
            'side',
            'high'
        );
    }

    /**
     * Rendert die AudioLinter-Meta-Box im Post-Editor.
     *
     * @param WP_Post $post Der aktuelle Beitrag.
     */
    public function renderMetaBox(WP_Post $post): void
    {
        wp_nonce_field('audiolinter_meta_box', 'audiolinter_meta_box_nonce');

        $postStatus = get_post_status($post->ID);
        if (!is_string($postStatus)) {
            $postStatus = '';
        }

        $qcData = $this->dataManager->getQcData((int) $post->ID);
        if (is_array($qcData) && isset($qcData['status']) && $qcData['status'] === 'processing') {
            $qcData = false;
        }

        // Which numbers this post is judged against. The server renders the
        // first result card and the editor JS renders every one after it, so
        // both read this same name.
        $postTarget = $this->dataManager->getTargetForPost((int) $post->ID);

        $pendingTask = $this->dataManager->getPendingTask((int) $post->ID);
        $uploadLimitLabel = size_format($this->dataManager->getUploadMaxFileSizeBytes(), 1);
        $uploadSessionTtlHours = $this->dataManager->getUploadSessionTtlHours();
        $supportUrl = $this->dataManager->getSupportUrl();
        $legalConsent = $this->dataManager->getLegalConsent();
        $usageSnapshot = $this->getAccountUsageSnapshot();
        // Fix availability for the inline "Fix loudness" action, surfaced to JS as
        // data-* on the metabox root (no second backend call needed).
        $fixEntry = is_array($usageSnapshot['fix'] ?? null) ? $usageSnapshot['fix'] : null;
        $fixLimit = is_array($fixEntry) && isset($fixEntry['limit']) ? (int) $fixEntry['limit'] : 0;
        $fixRemaining = is_array($fixEntry) && isset($fixEntry['remaining']) ? (int) $fixEntry['remaining'] : 0;
        $fixUnlimited = is_array($fixEntry) && !empty($fixEntry['unlimited']);
        $editorTier = is_array($usageSnapshot) && isset($usageSnapshot['tier'])
            ? strtolower((string) $usageSnapshot['tier'])
            : 'free';
        $hasUploadSession = $this->dataManager->getUploadSessionId((int) $post->ID) !== '';
        // Persisted fix artifact, surfaced as data-* so the editor JS restores
        // the Download/Insert actions after a reload (they otherwise exist
        // only in the in-memory state of the tab that ran the fix).
        $fixArtifact = $this->dataManager->getFixArtifact((int) $post->ID);
        $restoredFixedFile = !empty($fixArtifact['download_available'])
            ? (string) $fixArtifact['fixed_file']
            : '';
        $restoredFixedFilename = $restoredFixedFile !== ''
            ? (string) $fixArtifact['fixed_filename']
            : '';
        $hasQcResult = $qcData !== false;
        $initialFeedbackClass = 'audiolinter-feedback';
        $initialFeedbackHtml = '';
        $buttonLabel = __('Analyze Audio', 'audiolinter');

        if (!$legalConsent) {
            $initialFeedbackClass .= ' state-red';
            $consentSettingsMessage = __(
                'Audio analysis is disabled until an administrator agrees to the <a href="admin.php?page=audiolinter-settings">Terms of Service, Privacy Policy, and external processing consent</a> in AudioLinter Settings.',
                'audiolinter'
            );
            $initialFeedbackHtml = wp_kses(
                $consentSettingsMessage,
                array(
                    'a' => array(
                        'href' => array(),
                    ),
                )
            );
        }

        if ($legalConsent && $hasQcResult && is_array($qcData)) {
            $state = isset($qcData['status']) ? (string) $qcData['status'] : 'red';
            $initialFeedbackClass .= ' state-' . sanitize_html_class($state);

            $lufs = isset($qcData['lufs']) ? (float) $qcData['lufs'] : 0.0;
            $peakDbfs = null;

            if (isset($qcData['peak_dbfs'])) {
                $peakDbfs = (float) $qcData['peak_dbfs'];
            } elseif (isset($qcData['peak'])) {
                $peakDbfs = (float) $qcData['peak'];
            }

            $dead_air = isset($qcData['dead_air_incidents']) ? (int) $qcData['dead_air_incidents'] : 0;
            $duration = isset($qcData['duration_seconds']) ? (float) $qcData['duration_seconds'] : null;
            $lra = isset($qcData['lra']) && is_numeric($qcData['lra']) ? (float) $qcData['lra'] : null;
            $recommendation = $this->dataManager->getQcRecommendation($qcData, $postTarget);

            // Server-render the same result card the JS produces (status pill +
            // 2x2 metric chips + recommendation) so the first paint matches the
            // live render exactly — no flash when the editor JS reconciles.
            $targets = $this->dataManager->getAnalysisTargets($postTarget);
            $lufsBad = !($lufs >= $targets['target_lufs_min'] && $lufs <= $targets['target_lufs_max']);
            $peakBad = ($peakDbfs !== null && $peakDbfs > $targets['target_peak_max']);
            $deadBad = ($dead_air > 0);

            $durationLabel = '—';
            if ($duration !== null) {
                $totalSeconds = max(0, (int) round($duration));
                $mins = intdiv($totalSeconds, 60);
                $secs = $totalSeconds % 60;
                if ($mins >= 60) {
                    $hours = intdiv($mins, 60);
                    $mins = $mins % 60;
                    $durationLabel = sprintf('%d:%02d:%02d', $hours, $mins, $secs);
                } else {
                    $durationLabel = sprintf('%d:%02d', $mins, $secs);
                }
            }

            $peakLabel = $peakDbfs !== null
                ? sprintf('%.1f dBTP', $peakDbfs)
                : '—';
            if ($state === 'green') {
                $pillLabel = __('Within range', 'audiolinter');
            } elseif ($state === 'warning') {
                $pillLabel = __('Loudness fixed', 'audiolinter');
            } else {
                $pillLabel = __('Needs attention', 'audiolinter');
            }

            // severity: '' (neutral) | 'warning' (amber) | 'bad' (red).
            $renderChip = static function (string $label, string $value, string $severity = ''): string {
                return '<div class="audiolinter-result__chip' . ($severity !== '' ? ' is-' . $severity : '') . '"><span class="audiolinter-result__chip-label">' . esc_html($label) . '</span><span class="audiolinter-result__chip-value">' . esc_html($value) . '</span></div>';
            };

            $lraTier = $this->dataManager->getLraTier($lra);
            $lraSeverity = $lraTier === 'high' ? 'bad' : ($lraTier === 'warning' ? 'warning' : '');
            $lraChipHtml = $lra !== null
                ? $renderChip(__('Loudness Range', 'audiolinter'), sprintf('%.1f LU', $lra), $lraSeverity)
                : '';

            $initialFeedbackHtml = '<div class="audiolinter-result"><div class="audiolinter-result__head"><span class="audiolinter-result__pill">' . esc_html($pillLabel) . '</span><span class="audiolinter-result__caption">'
                . esc_html__('Previous result', 'audiolinter') . '</span></div><div class="audiolinter-result__grid">'
                . $renderChip(__('LUFS', 'audiolinter'), sprintf('%.1f', $lufs), $lufsBad ? 'bad' : '')
                . $renderChip(__('True Peak', 'audiolinter'), $peakLabel, $peakBad ? 'bad' : '')
                . $renderChip(__('Duration', 'audiolinter'), $durationLabel, '')
                . $renderChip(__('Dead-air', 'audiolinter'), (string) $dead_air, $deadBad ? 'bad' : '')
                . $lraChipHtml
                . '</div><p class="audiolinter-result__rec">' . esc_html($recommendation) . '</p></div>';
            $buttonLabel = __('Analyze New File', 'audiolinter');
        }
        ?>
        <div
            class="audiolinter-meta-box"
            data-post-id="<?php echo esc_attr((string) $post->ID); ?>"
            data-post-status="<?php echo esc_attr($postStatus); ?>"
            data-pending-task="<?php echo esc_attr($pendingTask['task_id'] ?? ''); ?>"
            data-pending-action="<?php echo esc_attr($pendingTask['action'] ?? ''); ?>"
            data-tier="<?php echo esc_attr($editorTier); ?>"
            data-fix-remaining="<?php echo esc_attr((string) $fixRemaining); ?>"
            data-fix-limit="<?php echo esc_attr((string) $fixLimit); ?>"
            data-fix-unlimited="<?php echo esc_attr($fixUnlimited ? '1' : '0'); ?>"
            data-has-upload-session="<?php echo esc_attr($hasUploadSession ? '1' : '0'); ?>"
            data-fixed-file="<?php echo esc_attr($restoredFixedFile); ?>"
            data-fixed-filename="<?php echo esc_attr($restoredFixedFilename); ?>"
            data-audiolinter-target="<?php echo esc_attr($postTarget); ?>"
        >
            <div class="audiolinter-meta-box-panel">
                <p class="audiolinter-target-row">
                    <label for="audiolinter-post-target">
                        <?php echo esc_html__('Target', 'audiolinter'); ?>
                    </label>
                    <select id="audiolinter-post-target" data-audiolinter-post-target>
                        <?php foreach ($this->dataManager->getAvailableTargets() as $targetKey => $targetSpec) : ?>
                            <option
                                value="<?php echo esc_attr($targetKey); ?>"
                                <?php selected($postTarget, $targetKey); ?>
                            >
                                <?php
                                printf(
                                    /* translators: 1: platform name, 2: loudness target in LUFS. */
                                    esc_html__('%1$s — %2$s LUFS', 'audiolinter'),
                                    esc_html($targetSpec['label']),
                                    esc_html(number_format((float) $targetSpec['lufs'], 0))
                                );
                                ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <span class="audiolinter-target-row__hint">
                        <?php
                        echo esc_html__(
                            'Applies to this post. Everything else follows the site setting.',
                            'audiolinter'
                        );
                        ?>
                    </span>
                </p>
                <div class="audiolinter-dropzone" data-audiolinter-dropzone>
                    <input
                        id="audiolinter-audio-file"
                        type="file"
                        accept="audio/mpeg, audio/wav"
                        class="audiolinter-dropzone__input"
                        aria-label="<?php echo esc_attr__('Choose an audio file to analyze', 'audiolinter'); ?>"
                        aria-describedby="audiolinter-dropzone-hint"
                    />
                    <div class="audiolinter-dropzone__inner">
                        <span class="audiolinter-dropzone__icon dashicons dashicons-upload"></span>
                        <span class="audiolinter-dropzone__primary">
                            <?php echo esc_html__('Drop audio here or ', 'audiolinter'); ?>
                            <span class="audiolinter-dropzone__browse"><?php
                                echo esc_html__('browse', 'audiolinter');
                            ?></span>
                        </span>
                        <span class="audiolinter-dropzone__hint" id="audiolinter-dropzone-hint">
                            <?php
                            echo esc_html(
                                sprintf(
                                    /* translators: %s: maximum upload size, e.g. "1 GB". */
                                    __('MP3 or WAV · up to %s', 'audiolinter'),
                                    $uploadLimitLabel
                                )
                            );
                            ?>
                        </span>
                        <span
                            class="audiolinter-dropzone__file"
                            data-audiolinter-dropzone-filename
                            hidden
                        ></span>
                    </div>
                </div>
                <div class="audiolinter-meta-actions">
                    <button type="button" class="button button-primary" id="audiolinter-upload-button">
                        <?php echo esc_html($buttonLabel); ?>
                    </button>
                    <button type="button" class="button" id="audiolinter-media-button">
                        <?php echo esc_html__('Choose from Media Library', 'audiolinter'); ?>
                    </button>
                </div>
            </div>
            <?php
            // Usage as centred, colour-coded stat chips (plan · analyses · fixes).
            echo wp_kses($this->renderUsageStats($usageSnapshot), $this->allowedAdminFragmentTags());
            ?>
            <details class="audiolinter-meta-details">
                <summary><?php echo esc_html__('Upload rules & help', 'audiolinter'); ?></summary>
            <div class="audiolinter-notice-list">
                <div class="audiolinter-inline-notice">
                    <strong><?php echo esc_html__('Upload rule:', 'audiolinter'); ?></strong>
                    <?php
                    echo esc_html(
                        sprintf(
                            /* translators: %d: upload session lifetime in hours. */
                            __('Unfinished secure upload sessions expire automatically after %d hours.', 'audiolinter'),
                            $uploadSessionTtlHours
                        )
                    );
                    ?>
                </div>
                <div class="audiolinter-inline-notice">
                    <strong><?php echo esc_html__('Need help?', 'audiolinter'); ?></strong>
                    <a href="<?php echo esc_url($supportUrl); ?>">
                        <?php echo esc_html__('Open help or report a problem.', 'audiolinter'); ?>
                    </a>
                    <button type="button" class="button-link" data-audiolinter-report-trigger="editor">
                        <?php echo esc_html__('Report here', 'audiolinter'); ?>
                    </button>
                </div>
            </div>
            </details>
            <?php
            // The screen draws itself from the stored history; the result card
            // below keeps its own container because it is re-rendered wholesale.
            $screenHistory = ($legalConsent && is_array($qcData) && isset($qcData['loudness_over_time']) && is_array($qcData['loudness_over_time']))
                ? $qcData['loudness_over_time']
                : array();
            $screenDeadAir = (is_array($qcData) && isset($qcData['dead_air_details']) && is_array($qcData['dead_air_details']))
                ? $qcData['dead_air_details']
                : array();
            $screenTargets = $this->dataManager->getAnalysisTargets($postTarget);
            ?>
            <div
                class="audiolinter-screen"
                data-audiolinter-screen
                data-history="<?php echo esc_attr((string) wp_json_encode($screenHistory)); ?>"
                data-dead-air="<?php echo esc_attr((string) wp_json_encode($screenDeadAir)); ?>"
                data-duration="<?php echo esc_attr(is_array($qcData) && isset($qcData['duration_seconds']) ? (string) (float) $qcData['duration_seconds'] : ''); ?>"
                data-target-min="<?php echo esc_attr((string) $screenTargets['target_lufs_min']); ?>"
                data-target-max="<?php echo esc_attr((string) $screenTargets['target_lufs_max']); ?>"
                hidden
            ></div>
            <div
                id="audiolinter-feedback"
                class="<?php echo esc_attr($initialFeedbackClass); ?>"
            >
                <?php echo wp_kses($initialFeedbackHtml, $this->allowedAdminFragmentTags()); ?>
            </div>
            <div id="audiolinter-spinner" class="audiolinter-spinner is-hidden"></div>
        </div>
        <?php
        $this->renderSupportDialog();
    }

    /**
     * Wording for the loudness screen. {time}, {delta}, {seconds}, {lufs},
     * {duration} and {count} are filled in by the screen script.
     *
     * @return array<string, mixed>
     */
    private function getScreenLabels(): array
    {
        return array(
            'caption' => __('History · short-term loudness', 'audiolinter'),
            /* translators: {lufs} is the loudness target, e.g. -16. Keep the braces. */
            'targetBand' => __('Target {lufs}', 'audiolinter'),
            /* translators: {duration} is the episode length, {count} the number of notes. Keep the braces. */
            'summary' => __('Loudness over {duration}, {count} notes.', 'audiolinter'),
            'notes' => array(
                /* translators: {time} is a timecode, {delta} a value in LU. Keep the braces. */
                'loud' => __('{time} · {delta} LU too loud!', 'audiolinter'),
                /* translators: {time} is a timecode, {delta} a value in LU. Keep the braces. */
                'quiet' => __('{time} · {delta} LU too quiet', 'audiolinter'),
                /* translators: {time} is a timecode, {seconds} a length in seconds. Keep the braces. */
                'gap' => __('{time} · {seconds} s gap, missed cut?', 'audiolinter'),
                'clean' => __('runs clean ✓', 'audiolinter'),
            ),
        );
    }

    /**
     * Laedt den aktuellen Plan- und Quota-Snapshot fuer die aktive Site.
     *
     * @return array<string, mixed>|null
     */
    private function getAccountUsageSnapshot(): ?array
    {
        $result = $this->apiClient->getAccountUsage();
        if (is_wp_error($result) || !is_array($result)) {
            return null;
        }

        return $result;
    }

    /**
     * Liefert die fuer den Support-/Bugreport-Dialog benoetigten Daten.
     *
     * @return array<string, string>
     */
    private function getSupportScriptData(): array
    {
        return array(
            'supportUrl' => $this->dataManager->getSupportUrl(),
            'pluginVersion' => AUDIOLINTER_VERSION,
        );
    }

    /**
     * Rendert den globalen Support-/Bugreport-Dialog fuer AudioLinter-Adminseiten.
     */
    private function renderSupportDialog(): void
    {
        $supportSummaryPlaceholder = __(
            'What were you trying to do, and what went wrong?',
            'audiolinter'
        );
        ?>
        <div id="audiolinterSupportDialog" class="audiolinter-support-dialog" hidden>
            <div class="audiolinter-support-dialog__backdrop" data-audiolinter-support-close></div>
            <div
                class="audiolinter-support-dialog__panel"
                role="dialog"
                aria-modal="true"
                aria-labelledby="audiolinterSupportDialogTitle"
            >
                <button
                    type="button"
                    class="audiolinter-support-dialog__close"
                    data-audiolinter-support-close
                    aria-label="<?php echo esc_attr__('Close support dialog', 'audiolinter'); ?>"
                >
                    ×
                </button>
                <p class="audiolinter-eyebrow">
                    <?php echo esc_html__('Support & bug reports', 'audiolinter'); ?>
                </p>
                <h2 id="audiolinterSupportDialogTitle">
                    <?php echo esc_html__('Report a problem', 'audiolinter'); ?>
                </h2>
                <p class="audiolinter-card-copy">
                    <?php
                    echo esc_html__(
                        'Describe what happened, then copy the context below or continue to your help and report page.',
                        'audiolinter'
                    );
                    ?>
                </p>
                <label class="audiolinter-setting-label" for="audiolinterSupportCategory">
                    <?php echo esc_html__('Category', 'audiolinter'); ?>
                </label>
                <select id="audiolinterSupportCategory" class="audiolinter-support-dialog__select">
                    <option value="bug"><?php echo esc_html__('Bug', 'audiolinter'); ?></option>
                    <option value="ux"><?php echo esc_html__('UX / confusing behavior', 'audiolinter'); ?></option>
                    <option value="billing">
                        <?php echo esc_html__('Billing / quota / upgrade', 'audiolinter'); ?>
                    </option>
                    <option value="other"><?php echo esc_html__('Other', 'audiolinter'); ?></option>
                </select>
                <label class="audiolinter-setting-label" for="audiolinterSupportSummary">
                    <?php echo esc_html__('What happened?', 'audiolinter'); ?>
                </label>
                <textarea
                    id="audiolinterSupportSummary"
                    class="audiolinter-support-dialog__textarea"
                    rows="5"
                    placeholder="<?php echo esc_attr($supportSummaryPlaceholder); ?>"
                ></textarea>
                <label class="audiolinter-setting-label" for="audiolinterSupportContext">
                    <?php echo esc_html__('Technical context', 'audiolinter'); ?>
                </label>
                <textarea
                    id="audiolinterSupportContext"
                    class="audiolinter-support-dialog__textarea audiolinter-support-dialog__textarea--mono"
                    rows="8"
                    readonly
                ></textarea>
                <div class="audiolinter-support-dialog__actions">
                    <button type="button" class="button" id="audiolinterCopySupportContext">
                        <?php echo esc_html__('Copy details', 'audiolinter'); ?>
                    </button>
                    <a
                        class="button button-primary"
                        id="audiolinterOpenSupportLink"
                        href="<?php echo esc_url($this->dataManager->getSupportUrl()); ?>"
                        target="_blank"
                        rel="noopener noreferrer"
                    >
                        <?php echo esc_html__('Open help & report page', 'audiolinter'); ?>
                    </a>
                </div>
                <p class="audiolinter-support-dialog__status" id="audiolinterSupportStatus"></p>
            </div>
        </div>
        <?php
    }

    /**
     * Formatiert den im Backend gelieferten Reset-Zeitpunkt fuer die Admin-UI.
     */
    private function formatUsageResetLabel(?string $resetAt): string
    {
        if (!is_string($resetAt) || trim($resetAt) === '') {
            return __('Resets daily.', 'audiolinter');
        }

        $timestamp = strtotime($resetAt);
        if ($timestamp === false) {
            return __('Resets daily.', 'audiolinter');
        }

        return sprintf(
            /* translators: %s: formatted date and time of the next quota reset. */
            __('Resets at %s.', 'audiolinter'),
            wp_date(get_option('date_format') . ' ' . get_option('time_format'), $timestamp)
        );
    }

    /**
     * Bereitet ein kleines Anzeigeobjekt fuer Analysis- oder Fix-Nutzung auf.
     *
     * @param array<string, mixed>|null $usageSnapshot Der aktuelle Backend-Snapshot.
     *
     * @return array{value: string, meta: string, detail: string, level: float}
     */
    private function buildUsageCardData(?array $usageSnapshot, string $action): array
    {
        $entry = is_array($usageSnapshot[$action] ?? null) ? $usageSnapshot[$action] : null;
        $resetLabel = $this->formatUsageResetLabel(
            is_array($usageSnapshot) && isset($usageSnapshot['reset_at'])
                ? (string) $usageSnapshot['reset_at']
                : null
        );

        if (!is_array($entry)) {
            return array(
                'value' => __('Not available', 'audiolinter'),
                'meta' => __('Usage data could not be loaded right now.', 'audiolinter'),
                'detail' => $resetLabel,
                'level' => 0.0,
            );
        }

        $isUnlimited = !empty($entry['unlimited']);
        if ($isUnlimited) {
            return array(
                'value' => __('Unlimited', 'audiolinter'),
                'meta' => __('No daily cap is enforced for this action.', 'audiolinter'),
                'detail' => $resetLabel,
                'level' => 0.0,
            );
        }

        $used = isset($entry['used']) ? (int) $entry['used'] : 0;
        $limit = isset($entry['limit']) ? (int) $entry['limit'] : 0;
        $bonusUnits = isset($entry['bonus_units'])
            ? (int) $entry['bonus_units']
            : 0;
        $remaining = isset($entry['remaining']) ? (int) $entry['remaining'] : 0;

        if ($bonusUnits > 0) {
            return array(
                'value' => sprintf(
                    /* translators: 1: remaining quota units, 2: base daily quota. */
                    __('%1$d available / %2$d base', 'audiolinter'),
                    $remaining,
                    $limit
                ),
                'meta' => sprintf(
                    /* translators: 1: bonus quota units granted today, 2: bonus units already used. */
                    __('%1$d bonus unit(s) granted today, %2$d used.', 'audiolinter'),
                    $bonusUnits,
                    $used
                ),
                'detail' => $resetLabel,
                'level' => $this->usageLevel($used, $limit + $bonusUnits),
            );
        }

        return array(
            /* translators: 1: quota units used today, 2: daily quota limit. */
            'value' => sprintf(__('%1$d / %2$d used', 'audiolinter'), $used, $limit),
            /* translators: %d: remaining quota units today. */
            'meta' => sprintf(__('%d remaining today', 'audiolinter'), $remaining),
            'detail' => $resetLabel,
            'level' => $this->usageLevel($used, $limit),
        );
    }

    /**
     * Share of today's quota already used, 0…1, for the LED meter. Mirrors
     * usageLevel() in admin-audiolinter-dashboard.js.
     */
    private function usageLevel(int $used, int $capacity): float
    {
        if ($capacity <= 0) {
            return 0.0;
        }

        return max(0.0, min(1.0, $used / $capacity));
    }

    /**
     * Formatiert den aktuellen Produktplan fuer Dashboard und Settings.
     *
     * @param array<string, mixed>|null $usageSnapshot Der aktuelle Backend-Snapshot.
     *
     * @return array<string, string>
     */
    private function buildPlanCardData(?array $usageSnapshot): array
    {
        if (!is_array($usageSnapshot)) {
            return array(
                'value' => __('Unavailable', 'audiolinter'),
                'meta' => __('Plan data could not be loaded from the backend.', 'audiolinter'),
                'detail' => '',
            );
        }

        $tier = isset($usageSnapshot['tier']) ? strtolower((string) $usageSnapshot['tier']) : 'free';
        $siteUrl = isset($usageSnapshot['site_url']) ? (string) $usageSnapshot['site_url'] : '';
        $planLabels = array(
            'free' => __('Free plan', 'audiolinter'),
            'pro' => __('Pro plan', 'audiolinter'),
            'enterprise' => __('Enterprise plan', 'audiolinter'),
        );

        return array(
            'value' => $planLabels[$tier] ?? __('Free plan', 'audiolinter'),
            'meta' => $siteUrl !== '' ? $siteUrl : __('Connected to your current WordPress site.', 'audiolinter'),
            'detail' => $this->formatUsageResetLabel(
                isset($usageSnapshot['reset_at']) ? (string) $usageSnapshot['reset_at'] : null
            ),
            'tier' => $tier,
        );
    }


    /**
     * Daten fuer das Settings-Skript (Secret-Toggles, Token-Rotation, Upgrade).
     *
     * @return array<string, string>
     */
    private function getSettingsScriptData(): array
    {
        return array(
            'restBaseUrl' => esc_url_raw(rest_url()),
            'nonce' => wp_create_nonce('wp_rest'),
            'rotatingLabel' => __('Generating…', 'audiolinter'),
            'checkoutLoadingLabel' => __('Opening checkout…', 'audiolinter'),
            'checkoutFailedLabel' => __(
                'Could not open the checkout. Please try again.',
                'audiolinter'
            ),
            'rotateFailedLabel' => __(
                'Could not generate a new token. Please try again.',
                'audiolinter'
            ),
        );
    }

    /**
     * Rendert den dauerhaften Upgrade-Einstieg unter der Tarif-Karte.
     *
     * Bis hierher gab es nur den situativen Weg: der Upgrade-Dialog erschien,
     * wenn ein Kontingent erschoepft war oder eine Pro-Aktion angestossen wurde.
     * Wer bewusst zahlen wollte, fand im Plugin also keinen Weg dorthin, ohne
     * vorher gegen eine Grenze zu laufen.
     *
     * Bewusst zurueckhaltend: eine Zeile unter der Karte, nur im Free-Tarif, und
     * kein Wort, das Druck aufbaut. Zahlende Nutzer sehen hier gar nichts.
     *
     * @param array<string, string> $planCard Ergebnis von buildPlanCardData().
     */
    private function renderPlanUpgradeLink(array $planCard): void
    {
        $tier = isset($planCard['tier']) ? (string) $planCard['tier'] : '';
        if ($tier !== 'free') {
            return;
        }

        ?>
        <p class="audiolinter-plan-upgrade">
            <button
                type="button"
                class="button button-secondary"
                data-audiolinter-upgrade="pro_monthly"
            >
                <?php echo esc_html__('Upgrade to Pro', 'audiolinter'); ?>
            </button>
            <span class="audiolinter-plan-upgrade__hint">
                <?php
                echo esc_html__(
                    'Adds one-click loudness repair and a higher daily limit. Your API key stays the same.',
                    'audiolinter'
                );
                ?>
            </span>
            <span
                class="audiolinter-plan-upgrade__status"
                role="status"
                aria-live="polite"
            ></span>
        </p>
        <?php
    }

    /**
     * Waehlt die Chip-Farbklasse nach verbleibendem Tageskontingent.
     *
     * >=50% frei = gruen, 20-50% = orange, <20% = rot.
     */
    private function statColorClass(int $remaining, int $limit): string
    {
        if ($limit <= 0) {
            return 'is-ok';
        }

        $ratio = $remaining / $limit;
        if ($ratio < 0.2) {
            return 'is-bad';
        }
        if ($ratio < 0.5) {
            return 'is-warn';
        }

        return 'is-ok';
    }

    /**
     * Rendert einen einzelnen Nutzungs-Chip (analysis/fix) mit Tooltip.
     *
     * @param array<string, mixed>|null $usageSnapshot Der Backend-Snapshot.
     */
    private function renderUsageStatChip(
        ?array $usageSnapshot,
        string $action,
        string $unitLabel
    ): string {
        $entry = is_array($usageSnapshot[$action] ?? null) ? $usageSnapshot[$action] : null;
        if (!is_array($entry)) {
            return '';
        }

        if (!empty($entry['unlimited'])) {
            $tip = sprintf(
                /* translators: %s: unit, e.g. analyses. */
                __('Unlimited %s today', 'audiolinter'),
                strtolower($unitLabel)
            );

            return sprintf(
                '<span class="audiolinter-stat is-ok" tabindex="0" data-al-stat="%1$s" data-unlimited="1" data-tip="%2$s" aria-label="%2$s"><span class="audiolinter-stat__n">&#8734;</span><span class="audiolinter-stat__u">%3$s</span></span>',
                esc_attr($action),
                esc_attr($tip),
                esc_html($unitLabel)
            );
        }

        $limit = isset($entry['limit']) ? (int) $entry['limit'] : 0;
        $remaining = isset($entry['remaining']) ? (int) $entry['remaining'] : 0;
        $tip = sprintf(
            /* translators: 1: remaining count, 2: daily limit, 3: unit e.g. analyses. */
            __('%1$d of %2$d %3$s left today', 'audiolinter'),
            $remaining,
            $limit,
            strtolower($unitLabel)
        );

        return sprintf(
            '<span class="audiolinter-stat %1$s" tabindex="0" data-al-stat="%2$s" data-remaining="%3$d" data-limit="%4$d" data-tip="%5$s" aria-label="%5$s"><span class="audiolinter-stat__n">%3$d</span><span class="audiolinter-stat__u">%6$s</span></span>',
            esc_attr($this->statColorClass($remaining, $limit)),
            esc_attr($action),
            $remaining,
            $limit,
            esc_attr($tip),
            esc_html($unitLabel)
        );
    }

    /**
     * Baut die zentrierte Chip-Zeile (Plan / Analysen / Fixes) fuer das Editor-Panel.
     *
     * @param array<string, mixed>|null $usageSnapshot Der Backend-Snapshot.
     */
    /**
     * Allowed tags for pre-assembled admin HTML fragments (status cells,
     * usage chips, result cards). Used with wp_kses at output time, so
     * everything else — including any script — is stripped late.
     *
     * @return array<string, array<string, array<mixed>>>
     */
    private function allowedAdminFragmentTags(): array
    {
        return array(
            'div' => array('class' => array()),
            'span' => array(
                'class' => array(),
                'title' => array(),
                'tabindex' => array(),
                'aria-label' => array(),
                'aria-hidden' => array(),
                'data-al-stat' => array(),
                'data-tip' => array(),
            ),
            'p' => array('class' => array()),
            'a' => array('href' => array(), 'class' => array()),
            'strong' => array(),
            'em' => array(),
        );
    }

    private function renderUsageStats(?array $usageSnapshot): string
    {
        if (!is_array($usageSnapshot)) {
            return '<div class="audiolinter-stats"><span class="audiolinter-stat is-locked">'
                . esc_html__('Usage unavailable', 'audiolinter') . '</span></div>';
        }

        $tier = isset($usageSnapshot['tier']) ? strtolower((string) $usageSnapshot['tier']) : 'free';
        $planLabels = array(
            'free' => __('Free', 'audiolinter'),
            'pro' => __('Pro', 'audiolinter'),
            'enterprise' => __('Enterprise', 'audiolinter'),
        );
        $planLabel = $planLabels[$tier] ?? __('Free', 'audiolinter');

        $planChip = sprintf(
            '<span class="audiolinter-stat is-plan" data-al-stat="plan">%s</span>',
            esc_html($planLabel)
        );

        $analysisChip = $this->renderUsageStatChip(
            $usageSnapshot,
            'analysis',
            __('Analyses', 'audiolinter')
        );

        // Free plan has no fix quota — a locked "Fixes: Pro" chip nudges the upgrade.
        $fixEntry = is_array($usageSnapshot['fix'] ?? null) ? $usageSnapshot['fix'] : null;
        $fixLimit = is_array($fixEntry) && isset($fixEntry['limit']) ? (int) $fixEntry['limit'] : 0;
        $fixUnlimited = is_array($fixEntry) && !empty($fixEntry['unlimited']);

        if ($tier === 'free' || (!$fixUnlimited && $fixLimit <= 0)) {
            $fixChip = sprintf(
                '<span class="audiolinter-stat is-locked" tabindex="0" data-al-stat="fix-locked" data-tip="%1$s" aria-label="%1$s"><span class="dashicons dashicons-lock" aria-hidden="true"></span><span class="audiolinter-stat__u">%2$s</span></span>',
                esc_attr__('Repairs are available on the Pro plan', 'audiolinter'),
                esc_html__('Fixes: Pro', 'audiolinter')
            );
        } else {
            $fixChip = $this->renderUsageStatChip($usageSnapshot, 'fix', __('Fixes', 'audiolinter'));
        }

        return '<div class="audiolinter-stats">' . $planChip . $analysisChip . $fixChip . '</div>';
    }

    /**
     * Laedt Admin-Assets fuer Dashboard, Editor und Listenansichten.
     *
     * @param string $hook Der aktuelle Admin-Hook.
     */
    public function enqueueAdminAssets(string $hook): void
    {
        $screen = get_current_screen();
        $webhookConfig = $this->dataManager->getWebhookConfig();
        if (!$screen) {
            return;
        }

        // Enqueued on every screen that renders the plan card, because the
        // permanent upgrade entry point lives there — dashboard included, not
        // just settings. Every handler inside guards its own selector, so the
        // script is a no-op on a screen without those controls.
        $registerSettingsScript = function (): void {
            wp_enqueue_script(
                'audiolinter-settings',
                plugin_dir_url($this->pluginFile) . 'assets/js/admin-audiolinter-settings.js',
                array(),
                AUDIOLINTER_VERSION,
                true
            );

            wp_localize_script(
                'audiolinter-settings',
                'AudioLinterSettingsData',
                $this->getSettingsScriptData()
            );
        };

        $registerSupportScript = function (): void {
            wp_enqueue_script(
                'audiolinter-support-dialog',
                plugin_dir_url($this->pluginFile) . 'assets/js/admin-audiolinter-support.js',
                array(),
                AUDIOLINTER_VERSION,
                true
            );

            wp_localize_script(
                'audiolinter-support-dialog',
                'AudioLinterSupportData',
                $this->getSupportScriptData()
            );
        };

        if ($hook === 'toplevel_page_audiolinter-dashboard') {
            $registerSettingsScript();
            wp_enqueue_style(
                'audiolinter-admin-css',
                plugin_dir_url($this->pluginFile) . 'assets/css/admin-audiolinter.css',
                array(),
                AUDIOLINTER_VERSION
            );

            wp_enqueue_script(
                'chartjs',
                plugin_dir_url($this->pluginFile) . 'assets/vendor/chart.umd.min.js',
                array(),
                AUDIOLINTER_VERSION,
                true
            );
            wp_enqueue_script(
                'chartjs-plugin-annotation',
                plugin_dir_url($this->pluginFile) . 'assets/vendor/chartjs-plugin-annotation.min.js',
                array('chartjs'),
                AUDIOLINTER_VERSION,
                true
            );
            wp_enqueue_script(
                'chartjs-zoom',
                plugin_dir_url($this->pluginFile) . 'assets/vendor/chartjs-plugin-zoom.min.js',
                array('chartjs'),
                AUDIOLINTER_VERSION,
                true
            );

            wp_enqueue_script(
                'audiolinter-core',
                plugin_dir_url($this->pluginFile) . 'assets/js/audiolinter-core.js',
                array(),
                AUDIOLINTER_VERSION,
                true
            );

            wp_localize_script(
                'audiolinter-core',
                'AudioLinterCoreData',
                $this->getCoreScriptData()
            );

            wp_enqueue_script(
                'audiolinter-upload-api-client',
                plugin_dir_url($this->pluginFile) . 'assets/js/upload/upload-api-client.js',
                array('audiolinter-core'),
                AUDIOLINTER_VERSION,
                true
            );

            wp_enqueue_script(
                'audiolinter-multipart-uploader',
                plugin_dir_url($this->pluginFile) . 'assets/js/upload/multipart-uploader.js',
                array('audiolinter-upload-api-client'),
                AUDIOLINTER_VERSION,
                true
            );

            // Channel strips draw a compact loudness screen per episode.
            wp_enqueue_script(
                'audiolinter-loudness-screen',
                plugin_dir_url($this->pluginFile) . 'assets/js/editor/loudness-screen.js',
                array(),
                AUDIOLINTER_VERSION,
                true
            );

            wp_localize_script(
                'audiolinter-loudness-screen',
                'AudioLinterScreenL10n',
                $this->getScreenLabels()
            );

            wp_enqueue_script(
                'audiolinter-admin-dashboard-js',
                plugin_dir_url($this->pluginFile)
                    . 'assets/js/admin-audiolinter-dashboard.js',
                array(
                    'audiolinter-multipart-uploader',
                    'audiolinter-loudness-screen',
                    'chartjs',
                    'chartjs-plugin-annotation',
                    'chartjs-zoom',
                ),
                AUDIOLINTER_VERSION,
                true
            );

            wp_localize_script(
                'audiolinter-admin-dashboard-js',
                'audiolinterData',
                array(
                    'wpRestBaseUrl' => esc_url_raw(rest_url()),
                    'wpRestNonce' => wp_create_nonce('wp_rest'),
                    'nonce' => wp_create_nonce('wp_rest'),
                    'pendingTaskNonce' => wp_create_nonce('audiolinter_pending_task'),
                    'fastApiUrl' => $this->dataManager->getBackendUrl(),
                    // apiKey/webhookToken deliberately NOT localized (WP-05): they
                    // are secrets and are never read client-side (all backend calls
                    // go through the server-side REST proxy).
                    'webhookUrl' => $webhookConfig['url'],
                    'webhookMode' => $webhookConfig['mode'],
                    'uploadMaxFileSizeBytes' => $this->dataManager->getUploadMaxFileSizeBytes(),
                )
            );
            $registerSupportScript();
            return;
        }

        if (
            $hook === 'audiolinter_page_audiolinter-settings'
            || $hook === 'audiolinter_page_audiolinter-help'
        ) {
            wp_enqueue_style(
                'audiolinter-admin-css',
                plugin_dir_url($this->pluginFile) . 'assets/css/admin-audiolinter.css',
                array(),
                AUDIOLINTER_VERSION
            );

            $registerSettingsScript();

            $registerSupportScript();
            return;
        }

        if ($hook === 'edit.php') {
            $activePostTypes = $this->dataManager->getActivePostTypes();
            if (!in_array($screen->post_type, $activePostTypes, true)) {
                return;
            }

            // table.js uses core globals (AudioLinterBuildRestRoute,
            // AudioLinterEvaluateAnalysisMetrics); core must be registered on
            // this screen or the dependency silently drops table.js.
            wp_enqueue_script(
                'audiolinter-core',
                plugin_dir_url($this->pluginFile) . 'assets/js/audiolinter-core.js',
                array(),
                AUDIOLINTER_VERSION,
                true
            );

            wp_enqueue_script(
                'audiolinter-admin-table-js',
                plugin_dir_url($this->pluginFile)
                    . 'assets/js/admin-audiolinter-table.js',
                array('audiolinter-core'),
                AUDIOLINTER_VERSION,
                true
            );

            wp_localize_script(
                'audiolinter-admin-table-js',
                'audiolinterData',
                array(
                    'wpRestBaseUrl' => esc_url_raw(rest_url()),
                    'wpRestNonce' => wp_create_nonce('wp_rest'),
                )
            );
            return;
        }

        if ($hook !== 'post.php' && $hook !== 'post-new.php') {
            return;
        }

        $activePostTypes = $this->dataManager->getActivePostTypes();
        if (!in_array($screen->post_type, $activePostTypes, true)) {
            return;
        }

        wp_enqueue_media();

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only enqueue hook: reads the current edit-screen post id (int-cast), performs no state change.
        $postId = isset($_GET['post']) ? (int) $_GET['post'] : 0;
        $postStatus = '';

        if ($postId > 0) {
            $status = get_post_status($postId);
            if (is_string($status)) {
                $postStatus = $status;
            }
        }

        wp_enqueue_style(
            'audiolinter-admin-css',
            plugin_dir_url($this->pluginFile) . 'assets/css/admin-audiolinter.css',
            array(),
            AUDIOLINTER_VERSION
        );

        wp_enqueue_script(
            'audiolinter-core',
            plugin_dir_url($this->pluginFile) . 'assets/js/audiolinter-core.js',
            array(),
            AUDIOLINTER_VERSION,
            true
        );

        wp_localize_script(
            'audiolinter-core',
            'AudioLinterCoreData',
            $this->getCoreScriptData()
        );

        wp_enqueue_script(
            'audiolinter-upload-api-client',
            plugin_dir_url($this->pluginFile) . 'assets/js/upload/upload-api-client.js',
            array('audiolinter-core'),
            AUDIOLINTER_VERSION,
            true
        );

        wp_enqueue_script(
            'audiolinter-multipart-uploader',
            plugin_dir_url($this->pluginFile) . 'assets/js/upload/multipart-uploader.js',
            array('audiolinter-upload-api-client'),
            AUDIOLINTER_VERSION,
            true
        );

        // The loudness screen (trace + grease-pencil notes), drawn by the
        // editor JS after every analysis and from the stored history on load.
        wp_enqueue_script(
            'audiolinter-loudness-screen',
            plugin_dir_url($this->pluginFile) . 'assets/js/editor/loudness-screen.js',
            array(),
            AUDIOLINTER_VERSION,
            true
        );

        wp_localize_script(
            'audiolinter-loudness-screen',
            'AudioLinterScreenL10n',
            $this->getScreenLabels()
        );

        wp_enqueue_script(
            'audiolinter-admin-js',
            plugin_dir_url($this->pluginFile)
                . 'assets/js/admin-audiolinter.js',
            array('audiolinter-multipart-uploader', 'audiolinter-loudness-screen'),
            AUDIOLINTER_VERSION,
            true
        );

        wp_localize_script(
            'audiolinter-admin-js',
            'audiolinterData',
            array(
                'postId' => $postId,
                'postStatus' => $postStatus,
                'wpRestBaseUrl' => esc_url_raw(rest_url()),
                'wpRestNonce' => wp_create_nonce('wp_rest'),
                'nonce' => wp_create_nonce('wp_rest'),
                'pendingTaskNonce' => wp_create_nonce('audiolinter_pending_task'),
                'fastApiUrl' => $this->dataManager->getBackendUrl(),
                // apiKey deliberately NOT localized (WP-05): it is a secret and is
                // never read client-side; edit_posts roles must not see it in HTML.
                'autoAnalyze' => $this->dataManager->getAutoAnalyze(),
                'legalConsent' => $this->dataManager->getLegalConsent(),
                'legalConsentMessage' => __(
                    'Audio analysis is disabled until an administrator agrees to the Terms of Service, Privacy Policy, and external processing consent in AudioLinter Settings.',
                    'audiolinter'
                ),
                'settingsUrl' => admin_url('admin.php?page=audiolinter-settings'),
                'checkoutUrl' => $this->dataManager->getLemonCheckoutUrl(),
                // webhookToken deliberately NOT localized (WP-05): secret, unused
                // client-side.
                'webhookUrl' => $webhookConfig['url'],
                'webhookMode' => $webhookConfig['mode'],
                'uploadMaxFileSizeBytes' => $this->dataManager->getUploadMaxFileSizeBytes(),
                'analyzedFilename' => $postId > 0
                    ? basename(
                        (string) wp_parse_url($this->dataManager->getAudioFile($postId), PHP_URL_PATH)
                    )
                    : '',
            )
        );
        $registerSupportScript();
    }

    /**
     * Fuegt die AudioLinter-Statusspalte zur Beitragsliste hinzu.
     *
     * @param array $columns Vorhandene Spalten.
     *
     * @return array Erweiterte Spaltenliste.
     */
    public function addQcColumn(array $columns): array
    {
        $columns['audiolinter_status'] = __('AudioLinter Status', 'audiolinter');

        return $columns;
    }

    /**
     * Rendert den Inhalt der AudioLinter-Statusspalte.
     *
     * @param string $column  Aktueller Spaltenschluessel.
     * @param int    $postId Die ID des aktuellen Beitrags.
     */
    public function renderQcColumn(string $column, int $postId): void
    {
        if ($column !== 'audiolinter_status') {
            return;
        }

        $data = $this->dataManager->getQcData($postId);
        $statusAttr = (is_array($data) && isset($data['status']))
            ? (string) $data['status']
            : 'done';

        echo '<div class="audiolinter-table-cell" data-post-id="' . esc_attr((string) $postId) . '" data-status="' . esc_attr($statusAttr) . '">';

        if ($data === false) {
            echo esc_html__('Not checked', 'audiolinter');
            echo '</div>';
            return;
        }

        if (isset($data['status']) && $data['status'] === 'processing') {
            echo '<span class="spinner is-active audiolinter-spinner-align"></span> '
                . esc_html__('Analyzing...', 'audiolinter');
            echo '</div>';
            return;
        }

        $stateLabel = __('Failed', 'audiolinter');
        $dotClass = 'is-failed';

        $statusValue = isset($data['status']) ? $data['status'] : '';

        if ($statusAttr === 'error' || $statusValue === 'error') {
            $stateLabel = __('Aborted', 'audiolinter');
            $dotClass = 'is-aborted';
        } elseif (
            $statusValue === 'green'
            || $this->isQcLoudnessCompliant($data)
        ) {
            // Loudness target met (LUFS + True Peak) — what the fix controls.
            // Dead air alone no longer marks a repaired file as Failed.
            $stateLabel = __('Passed', 'audiolinter');
            $dotClass = 'is-passed';
        }

        $dashboardUrl = admin_url(
            'admin.php?page=audiolinter-dashboard&open_insights=' . $postId
        );

        echo '<a href="' . esc_url($dashboardUrl) . '" class="audiolinter-status-link">';
        echo '<span class="audiolinter-status-dot ' . esc_attr($dotClass) . '"></span>';
        echo esc_html($stateLabel);
        echo '</a>';
        echo '</div>';
    }

    /**
     * Whether a quality-control record meets the loudness target (LUFS + True
     * Peak) — exactly what the cloud fix controls. Dead air is intentionally
     * excluded so a loudness-fixed file is not shown as "Failed" in list views,
     * mirroring the insights dialog.
     *
     * @param mixed $data The stored QC record.
     */
    private function isQcLoudnessCompliant($data): bool
    {
        if (!is_array($data)) {
            return false;
        }

        $lufs = isset($data['lufs']) && is_numeric($data['lufs'])
            ? (float) $data['lufs']
            : null;

        $peak = null;
        foreach (array('true_peak', 'peak_dbfs', 'peak') as $peakKey) {
            if (isset($data[$peakKey]) && is_numeric($data[$peakKey])) {
                $peak = (float) $data[$peakKey];
                break;
            }
        }

        if ($lufs === null || $peak === null) {
            return false;
        }

        return $lufs >= -16.5 && $lufs <= -15.5 && $peak <= -1.0;
    }
}
