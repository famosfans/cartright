<?php

declare(strict_types=1);

namespace HonestCartRecovery\Recovery;

/**
 * WordPress glue for the recovery-attribution flow (the reconciler is pure + tested).
 *
 *   1. capture: a recovery-link click carries ?cartright_rt=<token>; verify + stash in WC session
 *   2. attribute: when the resulting order is placed, write an cartright_recoveries row binding
 *      cart ↔ order ↔ real amount ↔ status ↔ token-validity
 *   3. reconcile: read those rows → RevenueReconciler → trustworthy recovered revenue
 */
final class Recovery
{
    private RecoveryToken $tokens;

    public function __construct(string $secret)
    {
        $this->tokens = new RecoveryToken($secret);
    }

    public function register(): void
    {
        add_action('init', [$this, 'captureToken']);
        add_action('woocommerce_checkout_order_processed', [$this, 'attributeOrder'], 10, 1);
        add_action('woocommerce_order_status_changed', [$this, 'syncOrderStatus'], 10, 3);
    }

    /** Recovery-link landing: verify the signed token and remember it for this session. */
    public function captureToken(): void
    {
        if (empty($_GET['cartright_rt']) || !function_exists('WC') || !WC()->session) {
            return;
        }
        $decoded = $this->tokens->verify(sanitize_text_field(wp_unslash($_GET['cartright_rt'])), time());
        if ($decoded !== null) {
            WC()->session->set('cartright_recovery_cart', $decoded['cartId']);
        }
    }

    /** Order placed: if it came from a recovery click, record the attribution. */
    public function attributeOrder(int $orderId): void
    {
        if (!function_exists('WC') || !WC()->session) {
            return;
        }
        $cartId = (int) WC()->session->get('cartright_recovery_cart');
        if ($cartId <= 0) {
            return;
        }

        $order = wc_get_order($orderId);
        if (!$order) {
            return;
        }

        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'cartright_recoveries', [
            'cart_id'      => $cartId,
            'order_id'     => $orderId,
            'amount_cents' => (int) round(((float) $order->get_total()) * 100),
            'order_status' => $order->get_status(),
            'token_valid'  => 1,
            'recovered_at' => time(),
        ]);

        // Stop the sequence for this cart.
        $wpdb->update($wpdb->prefix . 'cartright_carts', ['recovered' => 1], ['id' => $cartId]);
        WC()->session->set('cartright_recovery_cart', null);
    }

    /** Keep the attribution row's status in sync (e.g. processing → completed, or refunded). */
    public function syncOrderStatus(int $orderId, string $old, string $new): void
    {
        global $wpdb;
        $wpdb->update(
            $wpdb->prefix . 'cartright_recoveries',
            ['order_status' => $new],
            ['order_id' => $orderId]
        );
    }

    /** Read attribution rows → trustworthy recovered revenue (for the dashboard). */
    public function reconcileAll(): ReconciliationResult
    {
        global $wpdb;
        $rows = $wpdb->get_results("SELECT * FROM {$wpdb->prefix}cartright_recoveries", ARRAY_A) ?: [];

        $attributions = array_map(static fn(array $r): Attribution => new Attribution(
            cartId: (int) $r['cart_id'],
            orderId: (int) $r['order_id'],
            orderTotalCents: (int) $r['amount_cents'],
            orderStatus: (string) $r['order_status'],
            tokenValid: (bool) $r['token_valid'],
            recoveredAt: (int) $r['recovered_at'],
        ), $rows);

        return (new RevenueReconciler())->reconcile($attributions);
    }
}
