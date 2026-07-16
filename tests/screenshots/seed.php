<?php
/**
 * Seed honest, representative tracking data so the WordPress.org screenshots show the
 * differentiator instead of an empty store: verified vs. filtered carts (with the REAL
 * classifier reason strings), reconciled recovered revenue, and honest rejections.
 * Also activates the Pro license so the dashboard shows the full 3-step email editor.
 *
 * Run via: wp eval-file (inside the cli container). HCR_TEST_KEY = ephemeral lifetime key.
 */

global $wpdb;
$carts = $wpdb->prefix . 'cartright_carts';
$recov = $wpdb->prefix . 'cartright_recoveries';
$now = time();

$wpdb->query("DELETE FROM {$carts}");
$wpdb->query("DELETE FROM {$recov}");

$cid = 0;
$insert_cart = static function (array $r) use ($wpdb, $carts, &$cid, $now): int {
    $cid++;
    $wpdb->insert($carts, array_merge([
        'session_id'   => 'sess_' . $cid . '_' . substr(md5((string) $cid), 0, 8),
        'product_id'   => 100 + ($cid % 7),
        'score'        => 0,
        'recoverable'  => 0,
        'reasons'      => null,
        'email'        => null,
        'abandoned_at' => $now - ($cid * 3600),
        'steps_sent'   => 0,
        'recovered'    => 0,
        'opted_out'    => 0,
        'updated'      => $now - ($cid * 1800),
    ], $r));
    return (int) $wpdb->insert_id;
};

// --- verified: real human sessions (counted & mailed) ---
for ($i = 0; $i < 27; $i++) {
    $insert_cart([
        'status'      => 'verified',
        'score'       => 75 + ($i % 20),
        'recoverable' => 1,
        'reasons'     => '+40 js-token-valid, +25 prior-pageview, +15 human-interaction, +10 realistic-dwell',
        'email'       => 'customer' . $i . '@example.com',
    ]);
}

// --- started: low-confidence (e.g. JS disabled) — held, not mailed aggressively ---
for ($i = 0; $i < 5; $i++) {
    $insert_cart([
        'status'  => 'started',
        'score'   => 30 + $i,
        'reasons' => '+25 prior-pageview (no js-token — JavaScript disabled)',
    ]);
}

// --- suspicious: bot / direct-API noise — filtered OUT of the numbers (the money shot) ---
$suspicious = [
    ['score' => -70, 'reasons' => '-40 datacenter-asn, -30 known-bot-ua'],
    ['score' => -50, 'reasons' => '-30 impossible-fast-dwell, -20 high-velocity'],
    ['score' => -40, 'reasons' => '-40 datacenter-asn'],
    ['score' => -30, 'reasons' => '-30 known-bot-ua'],
    ['score' => -50, 'reasons' => '-30 impossible-fast-dwell, -20 high-velocity'],
    ['score' => -40, 'reasons' => '-40 datacenter-asn (no pageview, no interaction, no token)'],
    ['score' => -30, 'reasons' => '-30 known-bot-ua'],
    ['score' => -60, 'reasons' => '-40 datacenter-asn, -20 high-velocity'],
    ['score' => -30, 'reasons' => '-30 impossible-fast-dwell'],
];
foreach ($suspicious as $s) {
    $insert_cart(['status' => 'suspicious'] + $s);
}

// --- recovered orders: reconciled against real order status + valid token ---
$recoveries = [
    ['amount' => 8900,  'order_status' => 'completed',  'token_valid' => 1], // eligible
    ['amount' => 12400, 'order_status' => 'processing', 'token_valid' => 1], // eligible
    ['amount' => 4900,  'order_status' => 'completed',  'token_valid' => 1], // eligible
    ['amount' => 6750,  'order_status' => 'completed',  'token_valid' => 1], // eligible
    ['amount' => 9900,  'order_status' => 'pending',    'token_valid' => 1], // rejected: unpaid
    ['amount' => 5500,  'order_status' => 'completed',  'token_valid' => 0], // rejected: no valid token
    ['amount' => 7200,  'order_status' => 'refunded',   'token_valid' => 1], // rejected: not money-received
];
$oid = 5000;
$rcart = 0;
foreach ($recoveries as $r) {
    $oid++;
    $rcart++;
    $wpdb->insert($recov, [
        'cart_id'      => $rcart, // unique per recovery — reconciler dedups by cart
        'order_id'     => $oid,
        'amount_cents' => $r['amount'],
        'order_status' => $r['order_status'],
        'token_valid'  => $r['token_valid'],
        'recovered_at' => $now - ($oid % 10) * 3600,
    ]);
}

// --- activate Pro license so the dashboard shows the full 3-step sequence + license box ---
$key = getenv('HCR_TEST_KEY');
$licenseMsg = 'no key in env';
if (is_string($key) && $key !== '' && class_exists('\HonestCartRecoveryPro\License\LicenseManager')) {
    $lm = new \HonestCartRecoveryPro\License\LicenseManager();
    $ok = $lm->activate($key);
    $licenseMsg = $ok ? ('active plan=' . $lm->plan()) : ('FAILED status=' . $lm->status());
}

echo "SEED_DONE carts=" . $cid . " recoveries=" . count($recoveries) . " license=" . $licenseMsg . "\n";
