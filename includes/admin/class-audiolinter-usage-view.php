<?php

declare(strict_types=1);

namespace AudioLinter\Admin;

use AudioLinter\Api\ApiClient;


// Prevent direct file access (WP-06).
defined( 'ABSPATH' ) || exit;

/**
 * Plan and quota as the admin screens show them: the account snapshot from
 * the backend, the plan and usage cards on the overview and the stat chips
 * in the editor panel.
 */
class UsageView
{
    private ApiClient $apiClient;

    public function __construct(ApiClient $apiClient)
    {
        $this->apiClient = $apiClient;
    }

    /**
     * Laedt den aktuellen Plan- und Quota-Snapshot fuer die aktive Site.
     *
     * @return array<string, mixed>|null
     */
    public function snapshot(): ?array
    {
        $result = $this->apiClient->getAccountUsage();
        if (is_wp_error($result) || !is_array($result)) {
            return null;
        }

        return $result;
    }

    /**
     * Bereitet ein kleines Anzeigeobjekt fuer Analysis- oder Fix-Nutzung auf.
     *
     * @param array<string, mixed>|null $usageSnapshot Der aktuelle Backend-Snapshot.
     *
     * @return array{value: string, meta: string, detail: string, level: float}
     */
    public function buildUsageCardData(?array $usageSnapshot, string $action): array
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
     * Formatiert den aktuellen Produktplan fuer Dashboard und Settings.
     *
     * @param array<string, mixed>|null $usageSnapshot Der aktuelle Backend-Snapshot.
     *
     * @return array<string, string>
     */
    public function buildPlanCardData(?array $usageSnapshot): array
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
    public function renderPlanUpgradeLink(array $planCard): void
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

    public function renderUsageStats(?array $usageSnapshot): string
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
    public function allowedAdminFragmentTags(): array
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
}
