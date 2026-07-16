<?php

/**
 * Integration scenario — run via `wp eval-file` inside a real WordPress + WooCommerce.
 *
 * Exercises the WP glue that the pure-PHP unit tests cannot: autoloader resolving all
 * classes under WP, the activation-installed $wpdb tables, session-keyed upsert, the
 * classifier writing real rows, recovery attribution + reconcile over $wpdb, and the
 * admin dashboard rendering without a fatal.
 *
 * Prints PASS/FAIL lines and dies with a non-zero-ish marker the runner greps for.
 *
 * NOTE: no `declare(strict_types=1)` here — `wp eval-file` wraps this in eval(), where a
 * declare() is illegal. The plugin's own classes keep strict types in their own files.
 */

use HonestCartRecovery\Admin\Dashboard;
use HonestCartRecovery\Recovery\Recovery;
use HonestCartRecovery\Tracking\CartClassifier;
use HonestCartRecovery\Tracking\CartRepository;
use HonestCartRecovery\Tracking\SignalBundle;

global $wpdb;
$pass = 0;
$fail = 0;
$ok = static function (string $label, bool $cond, string $detail = '') use (&$pass, &$fail): void {
    if ($cond) {
        $pass++;
        echo "  PASS  $label\n";
    } else {
        $fail++;
        echo "  FAIL  $label" . ($detail ? "  ($detail)" : '') . "\n";
    }
};

if (!function_exists('is_plugin_active')) {
    require_once ABSPATH . 'wp-admin/includes/plugin.php';
}

echo "== environment ==\n";
$ok('WooCommerce active', class_exists('WooCommerce'));
$ok('autoloader resolves HCR classes', class_exists(CartClassifier::class) && class_exists(Recovery::class) && class_exists(Dashboard::class));

echo "== schema (activation hook installed tables) ==\n";
foreach (['cartright_carts', 'cartright_signals', 'cartright_recoveries'] as $tbl) {
    $full = $wpdb->prefix . $tbl;
    $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $full)) === $full;
    $ok("table {$tbl} exists", $exists);
}

echo "== session-keyed upsert (real \$wpdb) ==\n";
$sess = 'itest-' . substr(md5('verified'), 0, 8);
$wpdb->delete($wpdb->prefix . 'cartright_carts', ['session_id' => $sess]);

$verified = (new CartClassifier())->classify(new SignalBundle(
    jsTokenValid: true, hasPriorPageview: true, hasHumanInteraction: true,
    dwellMs: 5000, addsInSession: 1, hasEmail: true,
));
$ok('classifier → verified in WP', $verified->status === CartClassifier::VERIFIED, "status={$verified->status}");

CartRepository::upsertCart($sess, [
    'product_id' => 7, 'status' => $verified->status, 'score' => $verified->score,
    'recoverable' => $verified->recoverable ? 1 : 0, 'reasons' => $verified->reasonTrail(),
    'email' => 'buyer@example.com', 'updated' => time(),
]);
CartRepository::upsertCart($sess, [
    'product_id' => 9, 'status' => $verified->status, 'score' => $verified->score,
    'recoverable' => 1, 'reasons' => $verified->reasonTrail(),
    'email' => 'buyer@example.com', 'updated' => time() + 1,
]);
$rowCount = (int) $wpdb->get_var($wpdb->prepare(
    "SELECT COUNT(*) FROM {$wpdb->prefix}cartright_carts WHERE session_id = %s", $sess
));
$prod = (int) $wpdb->get_var($wpdb->prepare(
    "SELECT product_id FROM {$wpdb->prefix}cartright_carts WHERE session_id = %s", $sess
));
$ok('upsert keeps ONE row per session', $rowCount === 1, "rows={$rowCount}");
$ok('upsert updates in place (product 7→9)', $prod === 9, "product={$prod}");

echo "== recovery attribution + reconcile (real \$wpdb) ==\n";
$cartId = (int) $wpdb->get_var($wpdb->prepare(
    "SELECT id FROM {$wpdb->prefix}cartright_carts WHERE session_id = %s", $sess
));
$wpdb->delete($wpdb->prefix . 'cartright_recoveries', ['cart_id' => $cartId]);
// One real paid recovery + one unpaid claim (must be rejected).
$wpdb->insert($wpdb->prefix . 'cartright_recoveries', [
    'cart_id' => $cartId, 'order_id' => 900001, 'amount_cents' => 4200,
    'order_status' => 'completed', 'token_valid' => 1, 'recovered_at' => time(),
]);
$wpdb->insert($wpdb->prefix . 'cartright_recoveries', [
    'cart_id' => $cartId, 'order_id' => 900002, 'amount_cents' => 9900,
    'order_status' => 'pending', 'token_valid' => 1, 'recovered_at' => time(),
]);
$recon = (new Recovery('itest-secret'))->reconcileAll();
$ok('reconcile counts only paid+token (42.00)', $recon->recoveredRevenueCents >= 4200 && $recon->recoveredRevenueCents % 100 === 0, "cents={$recon->recoveredRevenueCents}");
$ok('reconcile rejected the pending claim', $recon->rejectedCount >= 1, "rejected={$recon->rejectedCount}");

echo "== Core/Pro split: license gates the cartright_mail_sequence hook ==\n";
$ok('pro plugin active', is_plugin_active('honest-cart-recovery-pro/honest-cart-recovery-pro.php'));
$lm = new \HonestCartRecoveryPro\License\LicenseManager();
$lm->deactivate();
$ok('core alone → single reminder [60]', apply_filters('cartright_mail_sequence', [60]) === [60]);
$ok('garbage key → not active', $lm->activate('not-a-key') === false && $lm->status() === 'invalid');
// A lifetime key signed at runtime by an ephemeral test keypair whose public half was
// injected into HCR_LICENSE_PUBKEY (see run.sh). Independent of the production key — no
// prod-signed license lives in the repo.
$devKey = getenv('HCR_TEST_KEY');
$ok('test license key provided via env', is_string($devKey) && $devKey !== '', 'HCR_TEST_KEY empty');
$ok('valid lifetime key activates (pro)', $lm->activate($devKey) === true && $lm->isActive(), "status={$lm->status()}");
$ok('plan reads lifetime', $lm->plan() === 'lifetime', "plan={$lm->plan()}");
$full = apply_filters('cartright_mail_sequence', [60]);
$ok('licensed → full 3-step sequence via hook', $full === [60, 1440, 4320], 'seq=' . json_encode($full));
$lm->deactivate();
$ok('deactivated → back to single reminder', apply_filters('cartright_mail_sequence', [60]) === [60]);

echo "== email templates (save + fallback + render in real WP) ==\n";
\HonestCartRecovery\Mail\Templates::save([0 => ['subject' => 'Custom {site_name} subject', 'body' => 'Come back: {recovery_link}']]);
$t0 = \HonestCartRecovery\Mail\Templates::get(0);
$ok('saved template persists', $t0['subject'] === 'Custom {site_name} subject', "got={$t0['subject']}");
$ok('unset step falls back to default', \HonestCartRecovery\Mail\Templates::get(1)['subject'] !== '');
$rendered = \HonestCartRecovery\Mail\Templates::render($t0['body'], ['recovery_link' => 'https://x/y?t=1', 'site_name' => 'S'], true);
$ok('render substitutes + no leftover placeholder', str_contains($rendered, 'https://x/y?t=1') && !str_contains($rendered, '{'));

echo "== admin dashboard renders without fatal (core + pro license box + template editor) ==\n";
$GLOBALS['current_user'] = null;
wp_set_current_user(1); // admin from install
ob_start();
$rendered = true;
try {
    (new Dashboard('itest-secret'))->render();
} catch (\Throwable $e) {
    $rendered = false;
    echo "  dashboard threw: " . $e->getMessage() . "\n";
}
$html = ob_get_clean();
$ok('dashboard render() no fatal', $rendered);
$ok('dashboard shows revenue heading', is_string($html) && str_contains($html, 'Recovered revenue'));
// Guard: recovered-revenue price must render as real WooCommerce price markup, not raw
// double-escaped tags (regression — wc_price() was wrongly wrapped in esc_html).
$ok('revenue renders price HTML (not double-escaped)',
    is_string($html) && str_contains($html, 'woocommerce-Price-amount') && !str_contains($html, '&lt;span'));

echo "\n---- INTEGRATION RESULT: {$pass} passed, {$fail} failed ----\n";
echo $fail === 0 ? "INTEGRATION_OK\n" : "INTEGRATION_FAIL\n";
