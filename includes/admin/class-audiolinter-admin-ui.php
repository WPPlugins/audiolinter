<?php

declare(strict_types=1);

namespace AudioLinter\Admin;

use AudioLinter\Core\DataManager;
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
     * Plan and quota cards and the account snapshot behind them.
     *
     * @var UsageView
     */
    private UsageView $usageView;

    /**
     * The "Report a problem" dialog.
     *
     * @var SupportDialog
     */
    private SupportDialog $supportDialog;

    /**
     * The settings screen.
     *
     * @var SettingsPage
     */
    private SettingsPage $settingsPage;

    /**
     * The help screen.
     *
     * @var HelpPage
     */
    private HelpPage $helpPage;

    /**
     * Initialisiert die Admin-UI mit Referenz auf die Plugin-Hauptdatei.
     *
     * @param string        $pluginFile    Absolute Pfadangabe zur Plugin-Hauptdatei.
     * @param DataManager   $dataManager   Zentrale Datenzugriffsschicht.
     * @param UsageView     $usageView     Plan and quota cards.
     * @param SupportDialog $supportDialog The "Report a problem" dialog.
     */
    public function __construct(
        string $pluginFile,
        DataManager $dataManager,
        UsageView $usageView,
        SupportDialog $supportDialog
    ) {
        $this->pluginFile = $pluginFile;
        $this->dataManager = $dataManager;
        $this->usageView = $usageView;
        $this->supportDialog = $supportDialog;
        $this->settingsPage = new SettingsPage($dataManager);
        $this->helpPage = new HelpPage($dataManager, $supportDialog);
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
            array($this->helpPage, 'render')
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
        $usageSnapshot = $this->usageView->snapshot();
        $planCard = $this->usageView->buildPlanCardData($usageSnapshot);
        $analysisUsageCard = $this->usageView->buildUsageCardData($usageSnapshot, 'analysis');
        $fixUsageCard = $this->usageView->buildUsageCardData($usageSnapshot, 'fix');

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
                        <?php $this->usageView->renderPlanUpgradeLink($planCard); ?>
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
                                        . esc_html(DataManager::formatPeak($peakVal, (float) $rowTargets['target_peak_max']))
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
                                        <?php echo wp_kses($statusHtml, $this->usageView->allowedAdminFragmentTags()); ?>
                                    </div>
                                </td>
                                <td class="column-audiolinter_lufs">
                                    <?php echo wp_kses($lufsHtml, $this->usageView->allowedAdminFragmentTags()); ?>
                                </td>
                                <td class="column-audiolinter_peak">
                                    <?php echo wp_kses($peakHtml, $this->usageView->allowedAdminFragmentTags()); ?>
                                </td>
                                <td class="column-audiolinter_deadair">
                                    <?php echo wp_kses($deadairHtml, $this->usageView->allowedAdminFragmentTags()); ?>
                                </td>
                                <td class="column-audiolinter_lra">
                                    <?php echo wp_kses($lraHtml, $this->usageView->allowedAdminFragmentTags()); ?>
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
        $this->supportDialog->render();
        wp_reset_postdata();
    }

    /**
     * Rendert die Einstellungsseite des Plugins.
     */
    public function renderSettingsPage(): void
    {
        $this->settingsPage->render();
        $this->supportDialog->render();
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

        // Plan/quota cards and stat chips (UsageView in the browser). Only
        // registered: the dashboard and editor scripts pull it in as a
        // dependency.
        wp_register_script(
            'audiolinter-usage-view',
            plugin_dir_url($this->pluginFile) . 'assets/js/usage-view.js',
            array(),
            AUDIOLINTER_VERSION,
            true
        );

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
                $this->supportDialog->scriptData()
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
                    'audiolinter-usage-view',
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
            'audiolinter-editor-lock',
            plugin_dir_url($this->pluginFile) . 'assets/js/editor/editor-lock.js',
            array(),
            AUDIOLINTER_VERSION,
            true
        );

        wp_enqueue_script(
            'audiolinter-result-card',
            plugin_dir_url($this->pluginFile) . 'assets/js/editor/result-card.js',
            array('audiolinter-core'),
            AUDIOLINTER_VERSION,
            true
        );

        wp_enqueue_script(
            'audiolinter-analysis-messages',
            plugin_dir_url($this->pluginFile) . 'assets/js/editor/analysis-messages.js',
            array(),
            AUDIOLINTER_VERSION,
            true
        );

        wp_enqueue_script(
            'audiolinter-editor-api',
            plugin_dir_url($this->pluginFile) . 'assets/js/editor/editor-api.js',
            array(),
            AUDIOLINTER_VERSION,
            true
        );

        wp_enqueue_script(
            'audiolinter-editor-state',
            plugin_dir_url($this->pluginFile) . 'assets/js/editor/editor-state.js',
            array(),
            AUDIOLINTER_VERSION,
            true
        );

        // Both flows read AudioLinterEditorState when they load.
        wp_enqueue_script(
            'audiolinter-analysis-flow',
            plugin_dir_url($this->pluginFile) . 'assets/js/editor/analysis-flow.js',
            array('audiolinter-editor-state'),
            AUDIOLINTER_VERSION,
            true
        );

        wp_enqueue_script(
            'audiolinter-fix-flow',
            plugin_dir_url($this->pluginFile) . 'assets/js/editor/fix-flow.js',
            array('audiolinter-editor-state'),
            AUDIOLINTER_VERSION,
            true
        );

        wp_enqueue_script(
            'audiolinter-admin-js',
            plugin_dir_url($this->pluginFile)
                . 'assets/js/admin-audiolinter.js',
            array(
                'audiolinter-multipart-uploader',
                'audiolinter-loudness-screen',
                'audiolinter-editor-lock',
                'audiolinter-usage-view',
                'audiolinter-result-card',
                'audiolinter-analysis-messages',
                'audiolinter-editor-api',
                'audiolinter-editor-state',
                'audiolinter-analysis-flow',
                'audiolinter-fix-flow',
            ),
            AUDIOLINTER_VERSION,
            true
        );

        if ($screen->is_block_editor()) {
            wp_enqueue_script(
                'audiolinter-editor-sidebar',
                plugin_dir_url($this->pluginFile) . 'assets/js/editor/editor-sidebar.js',
                array('wp-plugins', 'wp-element', 'wp-i18n', 'wp-data', 'wp-components', 'wp-edit-post', 'wp-editor'),
                AUDIOLINTER_VERSION,
                true
            );
            wp_set_script_translations('audiolinter-editor-sidebar', 'audiolinter');
        }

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
