<?php

// Asserts the honest-tracking wedge in a real browser vs curl. Run via `wp eval-file`
// (no declare(strict_types) — eval-file wraps this in eval()).

global $wpdb;
$t = $wpdb->prefix . 'cartright_carts';

$rows = $wpdb->get_results("SELECT session_id, status, score, reasons FROM {$t} ORDER BY updated DESC", ARRAY_A) ?: [];
foreach ($rows as $r) {
    echo '  row: ' . str_pad($r['status'], 11) . ' score=' . str_pad($r['score'], 3)
        . ' sid=' . substr($r['session_id'], 0, 18) . ' :: ' . $r['reasons'] . "\n";
}

$verified = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t} WHERE status = 'verified'");
$suspicious = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t} WHERE status = 'suspicious'");

echo "verified={$verified} suspicious={$suspicious}\n";
echo ($verified >= 1 && $suspicious >= 1) ? "E2E_OK\n" : "E2E_FAIL\n";
