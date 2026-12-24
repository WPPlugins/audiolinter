<?php

declare(strict_types=1);

namespace AudioLinter\Admin;

use AudioLinter\Core\DataManager;


// Prevent direct file access (WP-06).
defined( 'ABSPATH' ) || exit;

/**
 * The "Report a problem" dialog shared by every AudioLinter admin screen,
 * and the data its script needs.
 */
class SupportDialog
{
    private DataManager $dataManager;

    public function __construct(DataManager $dataManager)
    {
        $this->dataManager = $dataManager;
    }

    /**
     * Liefert die fuer den Support-/Bugreport-Dialog benoetigten Daten.
     *
     * @return array<string, string>
     */
    public function scriptData(): array
    {
        return array(
            'supportUrl' => $this->dataManager->getSupportUrl(),
            'pluginVersion' => AUDIOLINTER_VERSION,
        );
    }

    /**
     * Rendert den globalen Support-/Bugreport-Dialog fuer AudioLinter-Adminseiten.
     */
    public function render(): void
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
}
