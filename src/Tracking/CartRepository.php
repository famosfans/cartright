<?php

declare(strict_types=1);

namespace HonestCartRecovery\Tracking;

/**
 * Persistence layer (WordPress / $wpdb). Everything lives in the store's own DB — no
 * external service, so the plugin stays a pay-once, self-hosted product.
 *
 * Two tables:
 *   cartright_signals  short-lived per-session evidence (pageview, interaction, token, first-seen)
 *   cartright_carts    one row per tracked cart with its classification + reason trail
 *
 * WordPress-dependent glue; the decision logic it feeds lives in CartClassifier (tested).
 */
final class CartRepository
{
    public static function installTable(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();

        dbDelta("CREATE TABLE {$wpdb->prefix}cartright_signals (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            session_id VARCHAR(191) NOT NULL,
            first_seen INT UNSIGNED NOT NULL,
            pageview TINYINT(1) NOT NULL DEFAULT 0,
            interaction TINYINT(1) NOT NULL DEFAULT 0,
            token_valid TINYINT(1) NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            UNIQUE KEY session_id (session_id)
        ) $charset;");

        dbDelta("CREATE TABLE {$wpdb->prefix}cartright_carts (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            session_id VARCHAR(191) NOT NULL,
            product_id BIGINT UNSIGNED NOT NULL,
            status VARCHAR(20) NOT NULL,
            score SMALLINT NOT NULL,
            recoverable TINYINT(1) NOT NULL DEFAULT 0,
            reasons TEXT NULL,
            email VARCHAR(191) NULL,
            abandoned_at INT UNSIGNED NOT NULL,
            steps_sent TINYINT UNSIGNED NOT NULL DEFAULT 0,
            recovered TINYINT(1) NOT NULL DEFAULT 0,
            opted_out TINYINT(1) NOT NULL DEFAULT 0,
            updated INT UNSIGNED NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY session_id (session_id),
            KEY status (status)
        ) $charset;");

        dbDelta("CREATE TABLE {$wpdb->prefix}cartright_recoveries (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            cart_id BIGINT UNSIGNED NOT NULL,
            order_id BIGINT UNSIGNED NOT NULL,
            amount_cents INT UNSIGNED NOT NULL,
            order_status VARCHAR(20) NOT NULL,
            token_valid TINYINT(1) NOT NULL DEFAULT 0,
            recovered_at INT UNSIGNED NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY order_id (order_id),
            KEY cart_id (cart_id)
        ) $charset;");
    }

    public static function recordSignal(string $sessionId, array $data): void
    {
        global $wpdb;
        $t = $wpdb->prefix . 'cartright_signals';

        $existing = $wpdb->get_row(
            $wpdb->prepare("SELECT id, pageview, interaction, token_valid FROM {$t} WHERE session_id = %s", $sessionId)
        );

        // token_valid is passed in already cryptographically verified by the caller
        // (the beacon endpoint runs TokenIssuer::verify before persisting) — never trust a
        // raw token here.
        $tokenValid = !empty($data['token_valid']) ? 1 : 0;

        if ($existing) {
            $wpdb->update($t, [
                'pageview'    => (int) ($existing->pageview || !empty($data['pageview'])),
                'interaction' => (int) ($existing->interaction || !empty($data['interaction'])),
                'token_valid' => (int) ($existing->token_valid || $tokenValid),
            ], ['session_id' => $sessionId]);
        } else {
            $wpdb->insert($t, [
                'session_id'  => $sessionId,
                'first_seen'  => (int) ($data['ts'] ?? time()),
                'pageview'    => (int) !empty($data['pageview']),
                'interaction' => (int) !empty($data['interaction']),
                'token_valid' => $tokenValid,
            ]);
        }
    }

    /**
     * Assemble the SignalBundle for a session at add-to-cart time. Reads the recorded
     * browser evidence (token already verified at beacon time), computes dwell/velocity,
     * checks reputation.
     */
    public static function gatherSignals(string $sessionId): SignalBundle
    {
        global $wpdb;
        $t = $wpdb->prefix . 'cartright_signals';
        $row = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$t} WHERE session_id = %s", $sessionId)
        );

        $now = time();
        $dwellMs = $row ? max(0, ($now - (int) $row->first_seen) * 1000) : 0;

        $addsInSession = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}cartright_carts WHERE session_id = %s",
            $sessionId
        ));

        return new SignalBundle(
            jsTokenValid: (bool) ($row->token_valid ?? false),
            hasPriorPageview: (bool) ($row->pageview ?? false),
            hasHumanInteraction: (bool) ($row->interaction ?? false),
            dwellMs: $dwellMs,
            addsInSession: $addsInSession + 1,
            hasEmail: self::hasContact(),
            datacenterAsn: false, // TODO: optional ASN lookup (kept off by default, no external call)
            knownBotUa: self::isKnownBotUa(),
        );
    }

    /**
     * One active cart row per session. Updates the classification on every add-to-cart;
     * sets abandoned_at + email once (first seen). Recovery/mail state is left untouched.
     */
    public static function upsertCart(string $sessionId, array $data): void
    {
        global $wpdb;
        $t = $wpdb->prefix . 'cartright_carts';
        $now = (int) ($data['updated'] ?? time());

        $exists = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$t} WHERE session_id = %s", $sessionId));
        if ($exists) {
            $wpdb->update($t, [
                'product_id'  => (int) ($data['product_id'] ?? 0),
                'status'      => (string) ($data['status'] ?? ''),
                'score'       => (int) ($data['score'] ?? 0),
                'recoverable' => (int) ($data['recoverable'] ?? 0),
                'reasons'     => (string) ($data['reasons'] ?? ''),
                'email'       => $data['email'] ?? null,
                'updated'     => $now,
            ], ['session_id' => $sessionId]);
        } else {
            $wpdb->insert($t, [
                'session_id'   => $sessionId,
                'product_id'   => (int) ($data['product_id'] ?? 0),
                'status'       => (string) ($data['status'] ?? ''),
                'score'        => (int) ($data['score'] ?? 0),
                'recoverable'  => (int) ($data['recoverable'] ?? 0),
                'reasons'      => (string) ($data['reasons'] ?? ''),
                'email'        => $data['email'] ?? null,
                'abandoned_at' => $now,
                'updated'      => $now,
            ]);
        }
    }

    private static function hasContact(): bool
    {
        if (is_user_logged_in()) {
            return true;
        }
        if (function_exists('WC') && WC()->customer) {
            return (bool) WC()->customer->get_billing_email();
        }

        return false;
    }

    private static function isKnownBotUa(): bool
    {
        $ua = strtolower((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
        if ($ua === '') {
            return true;
        }
        foreach (['bot', 'crawler', 'spider', 'curl', 'wget', 'python-requests', 'headless'] as $needle) {
            if (str_contains($ua, $needle)) {
                return true;
            }
        }

        return false;
    }
}
