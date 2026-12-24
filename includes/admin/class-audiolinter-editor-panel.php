<?php

declare(strict_types=1);

namespace AudioLinter\Admin;

use AudioLinter\Core\DataManager;
use WP_Post;


// Prevent direct file access (WP-06).
defined( 'ABSPATH' ) || exit;

/**
 * The loudness panel on the post edit screen: a meta box in the classic
 * editor, a hidden holder that editor-sidebar.js moves into the AudioLinter
 * sidebar in the block editor.
 */
class EditorPanel
{
    private DataManager $dataManager;

    private UsageView $usageView;

    private SupportDialog $supportDialog;

    public function __construct(DataManager $dataManager, UsageView $usageView, SupportDialog $supportDialog)
    {
        $this->dataManager = $dataManager;
        $this->usageView = $usageView;
        $this->supportDialog = $supportDialog;
    }

    /**
     * Registriert die AudioLinter-Meta-Box fuer aktive Post Types.
     */
    public function addMetaBox(): void
    {
        // Classic editor only: the block editor shows the same panel in the
        // AudioLinter sidebar (renderBlockEditorPanel + editor-sidebar.js).
        add_meta_box(
            'audiolinter_meta_box',
            __('AudioLinter QC', 'audiolinter'),
            array($this, 'renderMetaBox'),
            $this->dataManager->getActivePostTypes(),
            'side',
            'high',
            array('__back_compat_meta_box' => true)
        );
    }

    /**
     * Rendert die AudioLinter-Meta-Box im klassischen Editor.
     *
     * @param WP_Post $post Der aktuelle Beitrag.
     */
    public function renderMetaBox(WP_Post $post): void
    {
        $this->renderEditorPanel($post);
        $this->supportDialog->render();
    }

    /**
     * Block editor: renders the panel into a hidden holder at the end of the
     * page. editor-sidebar.js moves that one node into the AudioLinter sidebar
     * while it is open and back when it closes, so the panel's state (and the
     * editor script's references to it) survive closing the sidebar.
     */
    public function renderBlockEditorPanel(): void
    {
        $post = $this->getBlockEditorPost();
        if ($post === null) {
            return;
        }

        echo '<div id="audiolinter-editor-panel-holder" hidden>';
        $this->renderEditorPanel($post);
        echo '</div>';
        // Outside the holder: a dialog inside a hidden element cannot show.
        $this->supportDialog->render();
    }

    /**
     * The post being edited when this is a block editor screen for an active
     * post type, otherwise null.
     */
    private function getBlockEditorPost(): ?WP_Post
    {
        $screen = get_current_screen();
        if (!$screen || $screen->base !== 'post' || !$screen->is_block_editor()) {
            return null;
        }
        if (!in_array($screen->post_type, $this->dataManager->getActivePostTypes(), true)) {
            return null;
        }

        $post = get_post();

        return $post instanceof WP_Post ? $post : null;
    }

    /**
     * The analysis panel itself, shared by the meta box and the sidebar.
     *
     * @param WP_Post $post Der aktuelle Beitrag.
     */
    private function renderEditorPanel(WP_Post $post): void
    {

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
        $usageSnapshot = $this->usageView->snapshot();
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
                ? DataManager::formatPeak($peakDbfs, (float) $targets['target_peak_max']) . ' dBTP'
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
            echo wp_kses($this->usageView->renderUsageStats($usageSnapshot), $this->usageView->allowedAdminFragmentTags());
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
                <?php echo wp_kses($initialFeedbackHtml, $this->usageView->allowedAdminFragmentTags()); ?>
            </div>
            <div id="audiolinter-spinner" class="audiolinter-spinner is-hidden"></div>
        </div>
        <?php
    }
}
