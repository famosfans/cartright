<?php

declare(strict_types=1);

namespace HonestCartRecovery;

use HonestCartRecovery\Admin\Dashboard;
use HonestCartRecovery\Mail\Mailer;
use HonestCartRecovery\Recovery\Recovery;
use HonestCartRecovery\Tracking\CartClassifier;
use HonestCartRecovery\Tracking\CartRepository;
use HonestCartRecovery\Tracking\SignalBundle;
use HonestCartRecovery\Tracking\TokenIssuer;

/**
 * WordPress glue. Wires the (pure, tested) tracking core into WooCommerce:
 *
 *   1. enqueue beacon.js on the storefront
 *   2. REST: mint a session token on real page render (JS-execution proof)
 *   3. REST: receive the interaction/pageview beacon
 *   4. hook woocommerce_add_to_cart → build SignalBundle → classify → persist
 *
 * The classification logic itself lives in Tracking\CartClassifier and is unit-tested
 * without WordPress (tests/classify_test.php). This file is deliberately thin.
 */
final class Plugin
{
    private TokenIssuer $tokens;

    public function boot(): void
    {
        $secret = $this->secret();
        $this->tokens = new TokenIssuer($secret);

        // Tracking core.
        add_action('wp_enqueue_scripts', [$this, 'enqueueBeacon']);
        add_action('rest_api_init', [$this, 'registerRoutes']);
        add_action('woocommerce_add_to_cart', [$this, 'onAddToCart'], 10, 6);

        // Recovery attribution (reconciler is pure + tested).
        (new Recovery($secret))->register();

        // Recovery mail sequence via wp_mail (BYO-SMTP) — driven by WP-Cron, no infra.
        // Free core sends a single reminder; the Pro add-on filters `cartright_mail_sequence`
        // to return the full multi-step sequence when a Lifetime license is active.
        add_action('cartright_process_queue', static function () use ($secret): void {
            /** @var int[] $delays */
            $delays = apply_filters('cartright_mail_sequence', [60]);
            (new Mailer($secret, $delays))->processQueue();
        });
        if (!wp_next_scheduled('cartright_process_queue')) {
            wp_schedule_event(time() + 300, 'hourly', 'cartright_process_queue');
        }

        // Admin dashboard (the transparent trust surface).
        if (is_admin()) {
            (new Dashboard($secret))->register();
        }
    }

    public function enqueueBeacon(): void
    {
        wp_enqueue_script('cartright-beacon', CARTRIGHT_URL . 'assets/beacon.js', [], CARTRIGHT_VERSION, true);
        wp_localize_script('cartright-beacon', 'CARTRIGHT', [
            'rest'  => esc_url_raw(rest_url('cartright/v1')),
            'nonce' => wp_create_nonce('wp_rest'),
        ]);
    }

    public function registerRoutes(): void
    {
        register_rest_route('cartright/v1', '/token', [
            'methods'             => 'POST',
            'permission_callback' => '__return_true',
            'callback'            => function () {
                return ['token' => $this->tokens->issue($this->sessionId(), time())];
            },
        ]);

        register_rest_route('cartright/v1', '/beacon', [
            'methods'             => 'POST',
            'permission_callback' => '__return_true',
            'callback'            => function (\WP_REST_Request $req) {
                // Record real page render + interaction for the current session. The token
                // is CRYPTOGRAPHICALLY VERIFIED here (HMAC, session-bound, unexpired) before
                // token_valid is persisted — a forged/absent token can never set it, so the
                // public endpoint cannot be used to fake the JS-execution proof.
                $sid   = $this->sessionId();
                $token = (string) $req->get_param('token');
                $tokenValid = $token !== '' && $this->tokens->verify($token, $sid, time());

                CartRepository::recordSignal($sid, [
                    'pageview'     => (bool) $req->get_param('pageview'),
                    'interaction'  => (bool) $req->get_param('interaction'),
                    'token_valid'  => $tokenValid,
                    'ts'           => time(),
                ]);

                return ['ok' => true];
            },
        ]);
    }

    /**
     * @param string $cartItemKey
     * @param int    $productId
     */
    public function onAddToCart($cartItemKey, $productId, $quantity, $variationId, $variation, $cartItemData): void
    {
        $sig = CartRepository::gatherSignals($this->sessionId());
        $result = (new CartClassifier())->classify($sig);

        CartRepository::upsertCart($this->sessionId(), [
            'product_id'  => (int) $productId,
            'status'      => $result->status,
            'score'       => $result->score,
            'recoverable' => $result->recoverable ? 1 : 0,
            'reasons'     => $result->reasonTrail(),
            'updated'     => time(),
        ]);
    }

    /** Per-install random secret, created once, stored in wp_options. */
    private function secret(): string
    {
        $s = get_option('cartright_hmac_secret');
        if (!is_string($s) || $s === '') {
            $s = bin2hex(random_bytes(32));
            update_option('cartright_hmac_secret', $s, false);
        }

        return $s;
    }

    private function sessionId(): string
    {
        // Prefer the stable first-party id beacon.js sets on the real page render, so the
        // pageview/interaction/token signals correlate with the later add-to-cart even if
        // the WooCommerce session id shifts between requests. A bot with no beacon has no
        // cartright_sid → it can't accumulate signals and stays "suspicious".
        $sid = isset($_COOKIE['cartright_sid']) ? sanitize_text_field(wp_unslash($_COOKIE['cartright_sid'])) : '';
        if ($sid !== '') {
            return substr($sid, 0, 64);
        }
        if (function_exists('WC') && WC()->session) {
            $cust = WC()->session->get_customer_id();
            if (is_string($cust) && $cust !== '') {
                return 'wc_' . $cust;
            }
        }

        return 'anon';
    }
}
