<?php

declare(strict_types=1);

namespace AudioLinter\Core;

// Prevent direct file access (WP-06).
defined( 'ABSPATH' ) || exit;

/**
 * Verwaltet zentral alle Datenbank- und State-Zugriffe des Plugins.
 */
class DataManager
{
    private const TARGET_PEAK_MAX = -1.0;

    /** Most decimals a true peak is printed with; see formatPeak(). */
    private const MAX_PEAK_DIGITS = 3;

    /**
     * Publication targets, mirroring the backend's app/core/loudness_targets.py
     * and the website's free check. The numbers are the platforms' published
     * delivery specifications; the -1 dBTP ceiling is the same everywhere
     * because it exists to survive the lossy re-encode every platform does.
     *
     * The acceptance band is half a LU either side, which is what the fix has
     * always aimed for.
     */
    private const TARGETS = array(
        'apple' => array('label' => 'Apple Podcasts', 'lufs' => -16.0),
        'spotify' => array('label' => 'Spotify', 'lufs' => -14.0),
        'youtube' => array('label' => 'YouTube', 'lufs' => -14.0),
        'ebu_r128' => array('label' => 'EBU R128 (broadcast)', 'lufs' => -23.0),
    );

    private const DEFAULT_TARGET = 'apple';
    private const TARGET_TOLERANCE_LU = 0.5;

    // Loudness Range (LRA, in LU) is informational only — it does not affect
    // the green/red QC status, since the cloud fix does not correct it and
    // flipping existing "Passed" posts to "Failed" on a metric users cannot
    // yet act on would be surprising. Thresholds follow industry guidance for
    // spoken word (TC Electronic's Thomas Lund: "not much higher than 8 LU"
    // for podcasts) cross-checked against Podnews editor James Cridland's
    // practical numbers (well-balanced shows ~5.5-7.5 LU, badly-mixed 12+).
    private const LRA_GOOD_MAX = 7.5;
    private const LRA_HIGH_MIN = 12.0;

    // HKDF-Info-Label fuer die Ableitung des Webhook-Signaturschluessels.
    // Muss identisch zu WEBHOOK_SIGNING_INFO in
    // backend/app/services/webhook_signing.py sein.
    private const WEBHOOK_SIGNATURE_INFO = 'audiolinter.webhook-signature.v1';

    /**
     * Liefert das im Plugin kommunizierte Upload-Hardlimit in Bytes.
     */
    public function getUploadMaxFileSizeBytes(): int
    {
        return (int) apply_filters('audiolinter_upload_max_file_size_bytes', 1073741824);
    }

    /**
     * Liefert die im Plugin kommunizierte Lebensdauer einer Upload-Session in Stunden.
     */
    public function getUploadSessionTtlHours(): int
    {
        return (int) apply_filters('audiolinter_upload_session_ttl_hours', 24);
    }

    /**
     * Liest und normalisiert die gespeicherten QC-Daten eines Beitrags.
     *
     * @param int $post_id Die ID des Beitrags.
     *
     * @return array|false Normalisierte QC-Daten oder false, falls keine Daten vorliegen.
     */
    public function getQcData(int $post_id)
    {
        $meta = get_post_meta($post_id, AUDIOLINTER_META_KEY_QC_RESULT, true);

        if (is_array($meta) && isset($meta['result'])) {
            $meta = $meta['result'];
        }

        if (!is_array($meta)) {
            return false;
        }

        // Judge against the post's own target. Without this the status pill
        // was computed against the site default while the recommendation next
        // to it followed the post — a file could read "within the target
        // range" under a pill saying it needed attention.
        $normalized = $this->normalizeQcResult($meta, $this->getTargetForPost($post_id));

        if (!isset($normalized['status']) || $normalized['status'] === '') {
            return false;
        }

        return $normalized;
    }

    /**
     * Liefert die im Plugin verwendeten Analyse-Zielwerte.
     *
     * Name und Label sind Strings, die Schwellen Fliesskommazahlen.
     *
     * @return array<string, float|string>
     */
    public function getAnalysisTargets(string $target = ''): array
    {
        $name = $this->resolveTargetName($target);
        $lufs = self::TARGETS[$name]['lufs'];

        return array(
            'target_name' => $name,
            'target_label' => self::TARGETS[$name]['label'],
            'target_lufs' => $lufs,
            'target_lufs_min' => $lufs - self::TARGET_TOLERANCE_LU,
            'target_lufs_max' => $lufs + self::TARGET_TOLERANCE_LU,
            'target_peak_max' => self::TARGET_PEAK_MAX,
            'target_lra_good_max' => self::LRA_GOOD_MAX,
            'target_lra_high_min' => self::LRA_HIGH_MIN,
        );
    }

    /**
     * Liefert alle waehlbaren Ziele fuer die Oberflaeche.
     *
     * @return array<string, array{label: string, lufs: float}>
     */
    /**
     * A true peak as text next to its ceiling. The verdict compares the
     * unrounded peak, so -0.998 dBTP fails a -1 ceiling, but one decimal
     * prints "-1.0" and reads as a pass. A peak over the ceiling gets as many
     * decimals as it takes to print above it, at most three; past that it is
     * rounded up to the next thousandth. Mirrors formatPeakDbtp() in
     * audiolinter-core.js.
     */
    public static function formatPeak(float $peak, float $ceiling = self::TARGET_PEAK_MAX): string
    {
        if ($peak <= $ceiling) {
            return number_format($peak, 1, '.', '');
        }
        for ($digits = 1; $digits <= self::MAX_PEAK_DIGITS; $digits++) {
            $text = number_format($peak, $digits, '.', '');
            if ((float) $text > $ceiling) {
                return $text;
            }
        }
        $scale = 10 ** self::MAX_PEAK_DIGITS;

        return number_format(ceil($peak * $scale) / $scale, self::MAX_PEAK_DIGITS, '.', '');
    }

    public function getAvailableTargets(): array
    {
        return self::TARGETS;
    }

    /**
     * Liefert das site-weite Standardziel.
     */
    public function getDefaultTargetName(): string
    {
        return $this->resolveTargetName(
            (string) get_option(AUDIOLINTER_OPTION_TARGET, self::DEFAULT_TARGET)
        );
    }

    /**
     * Liefert das Ziel eines Beitrags: Override, sonst Site-Standard.
     *
     * Der Override haengt am Beitrag, nicht am Anhang: der Beitrag ist das,
     * was veroeffentlicht wird, und die eine Datei daran kann sich noch
     * aendern.
     */
    public function getTargetForPost(int $postId): string
    {
        if ($postId > 0) {
            $override = get_post_meta($postId, AUDIOLINTER_META_KEY_TARGET, true);
            if (is_string($override) && isset(self::TARGETS[$override])) {
                return $override;
            }
        }

        return $this->getDefaultTargetName();
    }

    /**
     * Speichert oder loescht den Ziel-Override eines Beitrags.
     *
     * Ein leerer Wert entfernt den Override, damit der Beitrag wieder dem
     * Site-Standard folgt statt ihn stillschweigend einzufrieren.
     */
    public function setTargetForPost(int $postId, string $target): void
    {
        if ($postId <= 0) {
            return;
        }

        $trimmed = trim($target);
        if ($trimmed === '' || !isset(self::TARGETS[$trimmed])) {
            delete_post_meta($postId, AUDIOLINTER_META_KEY_TARGET);
            return;
        }

        update_post_meta($postId, AUDIOLINTER_META_KEY_TARGET, $trimmed);
    }

    /**
     * Bereinigt einen Zielnamen aus einem Formular oder einer Anfrage.
     *
     * @param mixed $input Der uebergebene Einstellungswert.
     */
    public function sanitizeTarget($input): string
    {
        return $this->resolveTargetName(is_string($input) ? $input : '');
    }

    /**
     * Loest einen Zielnamen auf; Unbekanntes faellt auf den Standard zurueck.
     */
    private function resolveTargetName(string $target): string
    {
        $key = strtolower(str_replace('-', '_', trim($target)));

        return isset(self::TARGETS[$key]) ? $key : self::DEFAULT_TARGET;
    }

    /**
     * Klassifiziert einen LRA-Wert (Loudness Range, in LU) informativ.
     * Beeinflusst NICHT den Gesamtstatus (grün/rot) eines Analyseergebnisses.
     */
    public function getLraTier(?float $lra): string
    {
        if ($lra === null || !is_finite($lra)) {
            return '';
        }

        if ($lra > self::LRA_HIGH_MIN) {
            return 'high';
        }

        if ($lra > self::LRA_GOOD_MAX) {
            return 'warning';
        }

        return 'good';
    }

    /**
     * Normalisiert ein gespeichertes Analyseergebnis auf die im Plugin verwendete Form.
     *
     * @param array<string, mixed> $meta Rohdaten aus Meta, REST oder Webhook.
     *
     * @return array<string, mixed>
     */
    public function normalizeQcResult(array $meta, string $target = ''): array
    {
        $status = isset($meta['status']) ? (string) $meta['status'] : '';

        if ($status === 'processing') {
            return array('status' => 'processing');
        }

        if ($status === 'error') {
            return array('status' => 'error');
        }

        if (!isset($meta['lufs']) || !is_numeric($meta['lufs'])) {
            return array();
        }

        $lufs = (float) $meta['lufs'];
        $peakDbfs = $this->resolvePeakDbfs($meta);

        if (!is_finite($peakDbfs)) {
            $peakDbfs = -70.0;
        }

        $deadAir = isset($meta['dead_air_incidents']) && is_numeric($meta['dead_air_incidents'])
            ? (int) $meta['dead_air_incidents']
            : 0;
        $duration = isset($meta['duration_seconds']) && is_numeric($meta['duration_seconds'])
            ? (float) $meta['duration_seconds']
            : null;
        $lra = isset($meta['lra']) && is_numeric($meta['lra']) && is_finite((float) $meta['lra'])
            ? (float) $meta['lra']
            : null;

        $normalized = $meta;
        $normalized['lufs'] = $lufs;
        $normalized['peak'] = $peakDbfs;
        $normalized['peak_dbfs'] = $peakDbfs;
        $normalized['dead_air_incidents'] = $deadAir;
        $normalized['lra'] = $lra;
        $normalized['status'] = $this->evaluateQcResultStatus(
            array(
                'lufs' => $lufs,
                'peak_dbfs' => $peakDbfs,
                'dead_air_incidents' => $deadAir,
            ),
            $target
        );

        if ($duration !== null) {
            $normalized['duration_seconds'] = $duration;
        }

        return $normalized;
    }

    /**
     * Ermittelt den Produktstatus fuer ein normalisiertes Analyseergebnis.
     *
     * @param array<string, mixed> $metrics Normalisierte Analysemetriken.
     */
    public function evaluateQcResultStatus(array $metrics, string $target = ''): string
    {
        $lufs = isset($metrics['lufs']) && is_numeric($metrics['lufs'])
            ? (float) $metrics['lufs']
            : null;
        $peakDbfs = isset($metrics['peak_dbfs']) && is_numeric($metrics['peak_dbfs'])
            ? (float) $metrics['peak_dbfs']
            : null;
        $deadAir = isset($metrics['dead_air_incidents']) && is_numeric($metrics['dead_air_incidents'])
            ? (int) $metrics['dead_air_incidents']
            : 0;

        if ($lufs === null || $peakDbfs === null) {
            return 'red';
        }

        $targets = $this->getAnalysisTargets($target);
        $isWithinTargetRange = $lufs >= $targets['target_lufs_min']
            && $lufs <= $targets['target_lufs_max'];
        if (!$isWithinTargetRange || $peakDbfs > $targets['target_peak_max']) {
            return 'red';
        }

        // Loudness is on target — everything AudioLinter controls is done.
        // Dead air is content the cloud fix deliberately never touches, so it
        // cannot make the result red: that painted a successful repair as a
        // failure. It gets its own state instead. Mirrors
        // evaluateAnalysisMetrics() in audiolinter-core.js; the two must agree,
        // because the server renders the first card and JS renders every one
        // after it.
        return $deadAir === 0 ? 'green' : 'warning';
    }

    /**
     * Liefert die nutzergerichtete Empfehlung fuer ein Analyseergebnis.
     *
     * @param array<string, mixed> $metrics Normalisierte Analysemetriken.
     */
    public function getQcRecommendation(array $metrics, string $target = ''): string
    {
        $lufs = isset($metrics['lufs']) && is_numeric($metrics['lufs'])
            ? (float) $metrics['lufs']
            : null;

        if ($lufs === null) {
            return __('Analysis metrics are unavailable.', 'audiolinter');
        }

        $targets = $this->getAnalysisTargets($target);
        if ($lufs >= $targets['target_lufs_min'] && $lufs <= $targets['target_lufs_max']) {
            // In the warning state the loudness sentence alone would read as
            // an all-clear next to an amber pill — name the one thing still
            // open instead.
            if ($this->evaluateQcResultStatus($metrics, $target) === 'warning') {
                $deadAir = isset($metrics['dead_air_incidents']) && is_numeric($metrics['dead_air_incidents'])
                    ? (int) $metrics['dead_air_incidents']
                    : 0;

                return $deadAir === 1
                    ? __('Loudness is on target. One silent section remains — trim it in your editor.', 'audiolinter')
                    : sprintf(
                        /* translators: %d: number of detected silent sections. */
                        __('Loudness is on target. %d silent sections remain — trim them in your editor.', 'audiolinter'),
                        $deadAir
                    );
            }

            // Loudness on target but peaks over the ceiling is red; say so
            // instead of an all-clear next to "Needs attention". Mirrors
            // evaluateAnalysisMetrics() in audiolinter-core.js.
            $peakDbfs = isset($metrics['peak_dbfs']) && is_numeric($metrics['peak_dbfs'])
                ? (float) $metrics['peak_dbfs']
                : null;
            if ($peakDbfs !== null && $peakDbfs > $targets['target_peak_max']) {
                return sprintf(
                    /* translators: 1: measured true peak in dBTP, 2: true-peak ceiling in dBTP. */
                    __('Loudness is on target, but peaks reach %1$s dBTP, above the %2$.1f dBTP ceiling. A limiter or Fix loudness brings them down.', 'audiolinter'),
                    self::formatPeak($peakDbfs, (float) $targets['target_peak_max']),
                    $targets['target_peak_max']
                );
            }

            return __('Your post is within the target range.', 'audiolinter');
        }

        $adjustment = $targets['target_lufs'] - $lufs;
        $adjustmentAbs = number_format(abs($adjustment), 1);

        if ($adjustment > 0.1) {
            return sprintf(
                /* translators: 1: measured integrated loudness in LUFS, 2: recommended gain change in dB. */
                __('Your post is too quiet (%1$.1f LUFS). Please raise the track by %2$s dB.', 'audiolinter'),
                $lufs,
                $adjustmentAbs
            );
        }

        if ($adjustment < -0.1) {
            return sprintf(
                /* translators: 1: measured integrated loudness in LUFS, 2: recommended gain change in dB. */
                __('Your post is too loud (%1$.1f LUFS). Please lower the track by %2$s dB.', 'audiolinter'),
                $lufs,
                $adjustmentAbs
            );
        }

        return __('Your post is within the target range.', 'audiolinter');
    }

    /**
     * Liefert kurze fachliche Hinweise zu den erkannten Analyseproblemen.
     *
     * @param array<string, mixed> $metrics Normalisierte Analysemetriken.
     *
     * @return array<int, string>
     */
    public function getQcIssueHints(array $metrics, string $target = ''): array
    {
        $hints = array();

        $lufs = isset($metrics['lufs']) && is_numeric($metrics['lufs'])
            ? (float) $metrics['lufs']
            : null;
        $peakDbfs = isset($metrics['peak_dbfs']) && is_numeric($metrics['peak_dbfs'])
            ? (float) $metrics['peak_dbfs']
            : null;
        $deadAir = isset($metrics['dead_air_incidents']) && is_numeric($metrics['dead_air_incidents'])
            ? (int) $metrics['dead_air_incidents']
            : 0;
        $lra = isset($metrics['lra']) && is_numeric($metrics['lra'])
            ? (float) $metrics['lra']
            : null;

        if ($lufs === null || $peakDbfs === null) {
            return array(__('The analysis result is incomplete.', 'audiolinter'));
        }

        $targets = $this->getAnalysisTargets($target);
        if ($lufs < $targets['target_lufs_min']) {
            $hints[] = __('Average loudness is below the recommended podcast range.', 'audiolinter');
        } elseif ($lufs > $targets['target_lufs_max']) {
            $hints[] = __('Average loudness is above the recommended podcast range.', 'audiolinter');
        }

        if ($peakDbfs > $targets['target_peak_max']) {
            $hints[] = __('Peak level is above the safe ceiling and may clip on some players.', 'audiolinter');
        }

        if ($deadAir > 0) {
            $hints[] = __('Silent sections were detected and may sound like playback interruptions.', 'audiolinter');
        }

        if ($this->getLraTier($lra) === 'high') {
            $hints[] = __(
                'Loudness range is wide — some parts may sound much louder than others.',
                'audiolinter'
            );
        }

        return $hints;
    }

    /**
     * Ermittelt den Peak-Wert in dBFS aus alten oder neuen Ergebnisformaten.
     *
     * @param array<string, mixed> $meta Rohdaten aus Meta, REST oder Webhook.
     */
    public function resolvePeakDbfs(array $meta): float
    {
        if (isset($meta['peak_dbfs']) && is_numeric($meta['peak_dbfs'])) {
            return (float) $meta['peak_dbfs'];
        }

        if (isset($meta['peak']) && is_numeric($meta['peak'])) {
            return (float) $meta['peak'];
        }

        return -70.0;
    }

    /**
     * Liefert die aktiven Post Types fuer AudioLinter.
     *
     * @return array Die aktiven, bereinigten Post-Type-Slugs.
     */
    public function getActivePostTypes(): array
    {
        $active_post_types = get_option(AUDIOLINTER_OPTION_ACTIVE_POST_TYPES, array('post'));

        if (!is_array($active_post_types) || empty($active_post_types)) {
            return array('post');
        }

        return array_values(array_filter(array_map('sanitize_key', $active_post_types)));
    }

    /**
     * Bereinigt die Post-Type-Auswahl aus den Plugin-Einstellungen.
     *
     * @param mixed $input Der uebergebene Einstellungswert.
     *
     * @return array Die bereinigten Post-Type-Slugs.
     */
    public function sanitizeActivePostTypes($input): array
    {
        $all_public_post_types = get_post_types(array('public' => true), 'names');
        $allowed = array_map('sanitize_key', $all_public_post_types);

        if (!is_array($input)) {
            return array('post');
        }

        $sanitized = array_values(array_intersect($allowed, array_map('sanitize_key', $input)));

        if (empty($sanitized)) {
            return array('post');
        }

        return $sanitized;
    }

    /**
     * Liefert die konfigurierte Backend-URL ohne abschliessenden Slash.
     */
    public function getBackendUrl(): string
    {
        $backend_url = get_option(AUDIOLINTER_OPTION_BACKEND_URL, '');

        if (!is_string($backend_url) || trim($backend_url) === '') {
            $legacy_backend_url = get_option('audiolinter_api_url', '');
            $backend_url = is_string($legacy_backend_url) ? $legacy_backend_url : '';
        }

        if (!is_string($backend_url) || trim($backend_url) === '') {
            return 'https://api.audiolinter.com';
        }

        return $this->normalizeBackendUrl($backend_url);
    }

    /**
     * Bereinigt die Backend-URL aus den Plugin-Einstellungen.
     *
     * @param mixed $input Der uebergebene Einstellungswert.
     */
    public function sanitizeBackendUrl($input): string
    {
        if (!is_string($input)) {
            return 'https://api.audiolinter.com';
        }

        return $this->normalizeBackendUrl($input);
    }

    /**
     * Normalisiert die Backend-URL fuer Browser- und Server-Kommunikation.
     */
    private function normalizeBackendUrl(string $input): string
    {
        $candidate = trim($input);

        if ($candidate === '') {
            return 'https://api.audiolinter.com';
        }

        if (!preg_match('#^https?://#i', $candidate)) {
            $candidate = 'https://' . ltrim($candidate, '/');
        }

        $parts = wp_parse_url($candidate);
        $host = isset($parts['host']) && is_string($parts['host']) ? strtolower($parts['host']) : '';
        $scheme = isset($parts['scheme']) && is_string($parts['scheme']) ? strtolower($parts['scheme']) : 'https';

        $isLocalHost = in_array($host, array('localhost', '127.0.0.1'), true);

        if ($host !== '' && !$isLocalHost && $scheme !== 'https') {
            $candidate = preg_replace('#^http://#i', 'https://', $candidate) ?? $candidate;
        }

        $sanitized = esc_url_raw($candidate, array('http', 'https'));

        if ($sanitized === '') {
            return 'https://api.audiolinter.com';
        }

        return rtrim($sanitized, '/');
    }

    /**
     * Liefert die konfigurierte Lemon-Squeezy-Checkout-URL.
     */
    public function getLemonCheckoutUrl(): string
    {
        $checkout_url = get_option(AUDIOLINTER_OPTION_LEMON_CHECKOUT_URL, '');

        if (!is_string($checkout_url)) {
            return '';
        }

        return trim($checkout_url);
    }

    public function getLemonCheckoutMonthlyUrl(): string
    {
        $checkoutUrl = get_option(AUDIOLINTER_OPTION_LEMON_CHECKOUT_MONTHLY_URL, '');
        if (!is_string($checkoutUrl) || trim($checkoutUrl) === '') {
            return $this->getLemonCheckoutUrl();
        }

        return trim($checkoutUrl);
    }

    public function getLemonCheckoutYearlyUrl(): string
    {
        $checkoutUrl = get_option(AUDIOLINTER_OPTION_LEMON_CHECKOUT_YEARLY_URL, '');
        if (!is_string($checkoutUrl)) {
            return '';
        }

        return trim($checkoutUrl);
    }

    public function getEnterpriseContactUrl(): string
    {
        $contactUrl = get_option(AUDIOLINTER_OPTION_ENTERPRISE_CONTACT_URL, '');
        if (!is_string($contactUrl)) {
            return '';
        }

        return trim($contactUrl);
    }

    public function getSupportUrl(): string
    {
        $supportUrl = get_option(AUDIOLINTER_OPTION_SUPPORT_URL, '');
        if (is_string($supportUrl) && trim($supportUrl) !== '') {
            return trim($supportUrl);
        }

        return (string) admin_url('admin.php?page=audiolinter-help');
    }

    /**
     * Liefert die im Plugin verwendeten Upgrade- und Kontakt-URLs.
     *
     * @return array<string, string>
     */
    public function getUpgradeOptions(): array
    {
        return array(
            'monthly_url' => $this->getLemonCheckoutMonthlyUrl(),
            'yearly_url' => $this->getLemonCheckoutYearlyUrl(),
            'enterprise_url' => $this->getEnterpriseContactUrl(),
        );
    }

    /**
     * Bereinigt die Checkout-URL fuer das Upgrade-Overlay.
     *
     * @param mixed $input Der uebergebene Einstellungswert.
     */
    public function sanitizeLemonCheckoutUrl($input): string
    {
        if (!is_string($input)) {
            return '';
        }

        return esc_url_raw(trim($input));
    }

    /**
     * Liefert die Einstellung fuer automatisches Analysieren.
     */
    public function getAutoAnalyze(): bool
    {
        return (bool) get_option(AUDIOLINTER_OPTION_AUTO_ANALYZE, false);
    }

    /**
     * Bereinigt den Schalter fuer automatisches Analysieren.
     *
     * @param mixed $input Der uebergebene Einstellungswert.
     */
    public function sanitizeAutoAnalyze($input): bool
    {
        return (bool) $input;
    }

    /**
     * Liefert, ob der notwendige Rechts- und Upload-Consent erteilt wurde.
     */
    public function getLegalConsent(): bool
    {
        return (bool) get_option(AUDIOLINTER_OPTION_LEGAL_CONSENT, false);
    }

    /**
     * Bereinigt den Consent-Schalter aus den Plugin-Einstellungen.
     *
     * @param mixed $input Der uebergebene Einstellungswert.
     */
    public function sanitizeLegalConsent($input): bool
    {
        return (bool) $input;
    }

    /**
     * Erzeugt einen neuen Webhook-Token.
     */
    public function generateWebhookToken(): string
    {
        return wp_generate_password(32, false);
    }

    /**
     * Liefert den persistierten Webhook-Token und erzeugt ihn bei Bedarf.
     */
    public function getWebhookToken(): string
    {
        $token = get_option(AUDIOLINTER_OPTION_WEBHOOK_TOKEN, '');

        if (!is_string($token) || trim($token) === '') {
            $token = $this->generateWebhookToken();
            update_option(AUDIOLINTER_OPTION_WEBHOOK_TOKEN, $token);
        }

        return $token;
    }

    /**
     * Leitet den Schluessel ab, mit dem das Backend eingehende Webhooks signiert.
     *
     * Frueher signierte das Backend mit dem API-Key selbst — der musste dazu als
     * Celery-Argument an den Worker und lag damit im Broker (AUD-B-003). Der
     * abgeleitete Schluessel taugt nicht zum Aufruf der API, also ist es
     * unkritisch, dass er dort auftaucht.
     *
     * Beide Seiten rechnen ihn unabhaengig aus; ausgetauscht wird nichts. Die
     * Konstruktion muss deshalb exakt der Python-Seite entsprechen
     * (backend/app/services/webhook_signing.py) — eine Abweichung wirft keinen
     * Fehler, sondern laesst jede Signaturpruefung stillschweigend scheitern.
     */
    public function getWebhookSignatureKey(): string
    {
        $apiKey = $this->getApiKey();

        if ($apiKey === '') {
            return '';
        }

        return hash_hmac('sha256', self::WEBHOOK_SIGNATURE_INFO, $apiKey);
    }

    /**
     * Erzeugt den Webhook-Token neu und persistiert ihn.
     *
     * Der Token wurde bisher nur erzeugt, wenn er fehlte — es gab also keinen
     * Weg, ihn zu rotieren, ausser einem manuellen Eingriff in die Datenbank.
     * Ein Secret, das man nicht wechseln kann, ist ein Problem, sobald es
     * einmal sichtbar war, etwa in einem Screenshot oder Support-Ticket
     * (SEC-14). Das Backend braucht keinen Abgleich: der neue Token wird bei
     * jedem Request mitgeschickt und nur gegen den zurueckkommenden Callback
     * geprueft.
     *
     * @return string Der neue Token.
     */
    public function rotateWebhookToken(): string
    {
        $token = $this->generateWebhookToken();
        update_option(AUDIOLINTER_OPTION_WEBHOOK_TOKEN, $token);

        return $token;
    }

    /**
     * Liefert die Webhook-Konfiguration fuer externe Worker-Rueckrufe.
     *
     * Lokale Entwicklungsdomains werden bewusst ohne Webhook betrieben, damit
     * lokale Tests stabil ueber den Polling-Fallback funktionieren.
     *
     * @return array<string, string|bool>
     */
    public function getWebhookConfig(): array
    {
        $webhookUrl = rest_url('audiolinter/v1/webhook');
        $isPublicWebhook = $this->isPublicWebhookUrl($webhookUrl);

        return array(
            'enabled' => $isPublicWebhook,
            'url' => $isPublicWebhook ? $webhookUrl : '',
            'token' => $isPublicWebhook ? $this->getWebhookToken() : '',
            'mode' => $isPublicWebhook ? 'public' : 'local',
            'label' => $isPublicWebhook ? 'Webhook' : 'Polling only',
            'message' => $isPublicWebhook
                ? 'Webhook delivery is enabled for this site.'
                : 'Webhook delivery is disabled for local/private domains. Polling remains active.',
        );
    }

    /**
     * Liefert den gespeicherten AudioLinter-API-Key.
     */
    public function getApiKey(): string
    {
        $api_key = get_option(AUDIOLINTER_OPTION_API_KEY, '');

        if (!is_string($api_key)) {
            return '';
        }

        return trim($api_key);
    }

    /**
     * Prueft, ob die aktuelle WordPress-REST-URL von externen Workern erreichbar sein sollte.
     */
    private function isPublicWebhookUrl(string $webhookUrl): bool
    {
        $parts = wp_parse_url($webhookUrl);
        $host = isset($parts['host']) && is_string($parts['host']) ? strtolower($parts['host']) : '';
        $scheme = isset($parts['scheme']) && is_string($parts['scheme']) ? strtolower($parts['scheme']) : '';

        if ($host === '' || !in_array($scheme, array('http', 'https'), true)) {
            return false;
        }

        if (
            $host === 'localhost'
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.test')
            || str_ends_with($host, '.invalid')
            || str_ends_with($host, '.example')
        ) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return (bool) filter_var(
                $host,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            );
        }

        return str_contains($host, '.');
    }

    /**
     * Liefert den gespeicherten Audio-Dateipfad bzw. die URL eines Beitrags.
     */
    public function getAudioFile(int $post_id): string
    {
        $audio_file = get_post_meta($post_id, '_audiolinter_audio_file', true);

        return is_string($audio_file) ? $audio_file : '';
    }

    /**
     * Speichert den Audio-Dateipfad bzw. die URL eines Beitrags.
     */
    public function setAudioFile(int $post_id, string $file_url): void
    {
        update_post_meta($post_id, '_audiolinter_audio_file', sanitize_text_field($file_url));
    }

    /**
     * Speichert QC-Daten fuer einen Beitrag.
     *
     * @param int   $post_id  Die ID des Beitrags.
     * @param array $qc_data  Die zu speichernden QC-Daten.
     */
    public function setQcData(int $post_id, array $qc_data): void
    {
        update_post_meta(
            $post_id,
            AUDIOLINTER_META_KEY_QC_RESULT,
            $this->normalizeQcResult($qc_data)
        );
    }

    /**
     * Liefert die zuletzt bekannte Upload-Session-ID eines Beitrags.
     */
    public function getUploadSessionId(int $post_id): string
    {
        $uploadSessionId = get_post_meta($post_id, '_audiolinter_upload_session_id', true);

        return is_string($uploadSessionId) ? trim($uploadSessionId) : '';
    }

    /**
     * Speichert die zuletzt bekannte Upload-Session-ID eines Beitrags.
     */
    public function setUploadSessionId(int $post_id, string $upload_session_id): void
    {
        $normalizedUploadSessionId = trim($upload_session_id);

        if ($normalizedUploadSessionId === '') {
            delete_post_meta($post_id, '_audiolinter_upload_session_id');
            return;
        }

        update_post_meta($post_id, '_audiolinter_upload_session_id', sanitize_text_field($normalizedUploadSessionId));

        $artifact = get_post_meta($post_id, '_audiolinter_fix_artifact', true);
        if (is_array($artifact)) {
            $artifact['upload_session_id'] = sanitize_text_field($normalizedUploadSessionId);
            update_post_meta($post_id, '_audiolinter_fix_artifact', $artifact);
        }
    }

    /**
     * Liefert das gespeicherte Fix-Artefakt eines Beitrags.
     *
     * @return array<string, mixed>
     */
    public function getFixArtifact(int $post_id): array
    {
        $artifact = get_post_meta($post_id, '_audiolinter_fix_artifact', true);
        $fixedFile = get_post_meta($post_id, '_audiolinter_fixed_file', true);
        $uploadSessionId = get_post_meta($post_id, '_audiolinter_upload_session_id', true);

        if (!is_array($artifact)) {
            $artifact = array();
        }

        if (is_string($fixedFile) && $fixedFile !== '' && !isset($artifact['fixed_file'])) {
            $artifact['fixed_file'] = $fixedFile;
        }

        if (
            is_string($uploadSessionId)
            && $uploadSessionId !== ''
            && !isset($artifact['upload_session_id'])
        ) {
            $artifact['upload_session_id'] = $uploadSessionId;
        }

        $normalized = array();
        $normalized['fix_status'] = isset($artifact['fix_status']) && is_string($artifact['fix_status'])
            ? sanitize_key($artifact['fix_status'])
            : '';
        $normalized['fixed_file'] = isset($artifact['fixed_file']) && is_string($artifact['fixed_file'])
            ? sanitize_text_field($artifact['fixed_file'])
            : '';
        $normalized['fixed_filename'] = isset($artifact['fixed_filename']) && is_string($artifact['fixed_filename'])
            ? sanitize_file_name($artifact['fixed_filename'])
            : '';
        $normalized['fixed_mime_type'] = isset($artifact['fixed_mime_type']) && is_string($artifact['fixed_mime_type'])
            ? sanitize_text_field($artifact['fixed_mime_type'])
            : '';
        $normalized['download_expires_at'] = isset($artifact['download_expires_at'])
            && is_string($artifact['download_expires_at'])
            ? sanitize_text_field($artifact['download_expires_at'])
            : '';
        $normalized['upload_session_id'] = isset($artifact['upload_session_id'])
            && is_string($artifact['upload_session_id'])
            ? sanitize_text_field($artifact['upload_session_id'])
            : '';
        $normalized['download_available'] = !empty($normalized['fixed_file']);

        if ($normalized['fixed_filename'] === '' && $normalized['fixed_file'] !== '') {
            $normalized['fixed_filename'] = sanitize_file_name((string) basename($normalized['fixed_file']));
        }

        if ($normalized['download_expires_at'] !== '') {
            try {
                $expiresAt = new \DateTimeImmutable($normalized['download_expires_at']);
                if ($expiresAt <= new \DateTimeImmutable('now', new \DateTimeZone('UTC'))) {
                    $normalized['download_available'] = false;
                    if ($normalized['fix_status'] === 'fixed') {
                        $normalized['fix_status'] = 'expired';
                    }
                }
            } catch (\Exception $exception) {
                unset($exception);
            }
        }

        if ($normalized['fix_status'] === '' && $normalized['fixed_file'] !== '') {
            $normalized['fix_status'] = 'fixed';
        }

        return $normalized;
    }

    /**
     * Speichert das aktuelle Fix-Artefakt eines Beitrags.
     *
     * @param array<string, mixed> $artifact
     */
    public function setFixArtifact(int $post_id, array $artifact): void
    {
        $currentArtifact = $this->getFixArtifact($post_id);
        $mergedArtifact = array_merge($currentArtifact, $artifact);

        $normalizedArtifact = array(
            'fix_status' => isset($mergedArtifact['fix_status']) && is_string($mergedArtifact['fix_status'])
                ? sanitize_key($mergedArtifact['fix_status'])
                : '',
            'fixed_file' => isset($mergedArtifact['fixed_file']) && is_string($mergedArtifact['fixed_file'])
                ? sanitize_text_field($mergedArtifact['fixed_file'])
                : '',
            'fixed_filename' => isset($mergedArtifact['fixed_filename']) && is_string($mergedArtifact['fixed_filename'])
                ? sanitize_file_name($mergedArtifact['fixed_filename'])
                : '',
            'fixed_mime_type' => isset($mergedArtifact['fixed_mime_type'])
                && is_string($mergedArtifact['fixed_mime_type'])
                ? sanitize_text_field($mergedArtifact['fixed_mime_type'])
                : '',
            'download_expires_at' => isset($mergedArtifact['download_expires_at'])
                && is_string($mergedArtifact['download_expires_at'])
                ? sanitize_text_field($mergedArtifact['download_expires_at'])
                : '',
            'upload_session_id' => isset($mergedArtifact['upload_session_id'])
                && is_string($mergedArtifact['upload_session_id'])
                ? sanitize_text_field($mergedArtifact['upload_session_id'])
                : '',
        );

        update_post_meta($post_id, '_audiolinter_fix_artifact', $normalizedArtifact);

        if ($normalizedArtifact['fixed_file'] !== '') {
            update_post_meta($post_id, '_audiolinter_fixed_file', $normalizedArtifact['fixed_file']);
        } else {
            delete_post_meta($post_id, '_audiolinter_fixed_file');
        }

        if ($normalizedArtifact['upload_session_id'] !== '') {
            update_post_meta($post_id, '_audiolinter_upload_session_id', $normalizedArtifact['upload_session_id']);
        }
    }

    /**
     * Liefert die gespeicherte Fixed-File-Referenz eines Beitrags.
     */
    public function getFixedFile(int $post_id): string
    {
        $artifact = $this->getFixArtifact($post_id);
        return isset($artifact['fixed_file']) && is_string($artifact['fixed_file'])
            ? $artifact['fixed_file']
            : '';
    }

    /**
     * Speichert die Fixed-File-Referenz eines Beitrags.
     */
    public function setFixedFile(int $post_id, string $fixed_file): void
    {
        $this->setFixArtifact(
            $post_id,
            array(
                'fixed_file' => $fixed_file,
            )
        );
    }

    /**
     * Speichert eine ausstehende Task fuer Beitrag oder globalen Dashboard-Kontext.
     */
    public function setPendingTask(string $task_id, string $action, int $post_id = 0, int $pending_post_id = 0): void
    {
        $task_id = trim($task_id);
        $action = trim($action);

        if ($task_id === '' || !in_array($action, array('analyze', 'fix'), true)) {
            return;
        }

        if ($post_id > 0) {
            update_post_meta($post_id, AUDIOLINTER_META_KEY_PENDING_TASK_ID, $task_id);
            update_post_meta($post_id, AUDIOLINTER_META_KEY_PENDING_ACTION, $action);
            return;
        }

        update_option(AUDIOLINTER_OPTION_PENDING_TASK_ID, $task_id);
        update_option(AUDIOLINTER_OPTION_PENDING_ACTION, $action);
        update_option(AUDIOLINTER_OPTION_PENDING_POST_ID, max(0, $pending_post_id));
    }

    /**
     * Entfernt eine ausstehende Task fuer einen Beitrag oder global.
     */
    public function clearPendingTask(int $post_id = 0): void
    {
        if ($post_id > 0) {
            delete_post_meta($post_id, AUDIOLINTER_META_KEY_PENDING_TASK_ID);
            delete_post_meta($post_id, AUDIOLINTER_META_KEY_PENDING_ACTION);

            $global_pending_post_id = (int) get_option(AUDIOLINTER_OPTION_PENDING_POST_ID, 0);

            if ($global_pending_post_id === $post_id) {
                delete_option(AUDIOLINTER_OPTION_PENDING_TASK_ID);
                delete_option(AUDIOLINTER_OPTION_PENDING_ACTION);
                delete_option(AUDIOLINTER_OPTION_PENDING_POST_ID);
            }

            return;
        }

        delete_option(AUDIOLINTER_OPTION_PENDING_TASK_ID);
        delete_option(AUDIOLINTER_OPTION_PENDING_ACTION);
        delete_option(AUDIOLINTER_OPTION_PENDING_POST_ID);
    }

    /**
     * Liefert die aktuell gespeicherte Pending-Task fuer Beitrag oder global.
     *
     * @param int $post_id Optional die ID eines Beitrags.
     *
     * @return array Die Task-Daten oder ein leeres Array.
     */
    public function getPendingTask(int $post_id = 0): array
    {
        if ($post_id > 0) {
            $task_id = get_post_meta($post_id, AUDIOLINTER_META_KEY_PENDING_TASK_ID, true);
            $action = get_post_meta($post_id, AUDIOLINTER_META_KEY_PENDING_ACTION, true);

            if (!is_string($task_id) || trim($task_id) === '') {
                return array();
            }

            if (!is_string($action) || !in_array($action, array('analyze', 'fix'), true)) {
                return array();
            }

            return array(
                'task_id' => trim($task_id),
                'action' => $action,
            );
        }

        $task_id = get_option(AUDIOLINTER_OPTION_PENDING_TASK_ID, '');
        $action = get_option(AUDIOLINTER_OPTION_PENDING_ACTION, '');
        $pending_post_id = (int) get_option(AUDIOLINTER_OPTION_PENDING_POST_ID, 0);

        if (!is_string($task_id) || trim($task_id) === '') {
            return array();
        }

        if (!is_string($action) || !in_array($action, array('analyze', 'fix'), true)) {
            return array();
        }

        return array(
            'task_id' => trim($task_id),
            'action' => $action,
            'post_id' => $pending_post_id,
        );
    }
}
