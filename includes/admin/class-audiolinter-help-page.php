<?php

declare(strict_types=1);

namespace AudioLinter\Admin;

use AudioLinter\Core\DataManager;


// Prevent direct file access (WP-06).
defined( 'ABSPATH' ) || exit;

/**
 * The help screen: how the check works, what the targets mean and how to
 * report a problem.
 */
class HelpPage
{
    private DataManager $dataManager;

    private SupportDialog $supportDialog;

    public function __construct(DataManager $dataManager, SupportDialog $supportDialog)
    {
        $this->dataManager = $dataManager;
        $this->supportDialog = $supportDialog;
    }

    /**
     * Rendert die Hilfeseite mit Produkt-Einstieg und Troubleshooting.
     */
    public function render(): void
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
        $this->supportDialog->render();
    }
}
