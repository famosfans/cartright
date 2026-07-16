<?php

declare(strict_types=1);

/**
 * Tests the trust core of "recovered revenue": RecoveryToken + RevenueReconciler.
 * Runs WITHOUT WordPress.
 *
 * Run:  docker run --rm -v "$PWD":/app -w /app php:8.2-cli php tests/reconcile_test.php
 */

$base = dirname(__DIR__) . '/src/Recovery/';
require $base . 'RecoveryToken.php';
require $base . 'Attribution.php';
require $base . 'ReconciliationResult.php';
require $base . 'RevenueReconciler.php';

use HonestCartRecovery\Recovery\Attribution;
use HonestCartRecovery\Recovery\RecoveryToken;
use HonestCartRecovery\Recovery\RevenueReconciler;

$pass = 0;
$fail = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  \033[32mPASS\033[0m  $label\n"; }
    else { $fail++; echo "  \033[31mFAIL\033[0m  $label" . ($detail ? "  ($detail)" : '') . "\n"; }
}

echo "\n== RecoveryToken ==\n";
$rt = new RecoveryToken('install-secret', 604800);
$now = 1_700_000_000;
$tok = $rt->issue(42, 'sess-9', $now);
$dec = $rt->verify($tok, $now);
check('valid token decodes cartId + session', $dec !== null && $dec['cartId'] === 42 && $dec['sessionId'] === 'sess-9');
check('wrong-secret token rejected', (new RecoveryToken('other'))->verify($tok, $now) === null);
check('expired token rejected', $rt->verify($tok, $now + 604800 + 10) === null);
check('tampered token rejected', $rt->verify($tok . 'x', $now) === null);

echo "\n== RevenueReconciler (trustworthy recovered revenue) ==\n";
$r = new RevenueReconciler();

// Mixed batch exercising every rule.
$result = $r->reconcile([
    new Attribution(cartId: 1, orderId: 100, orderTotalCents: 5000, orderStatus: 'completed',  tokenValid: true),  // ✓ count 50.00
    new Attribution(cartId: 2, orderId: 101, orderTotalCents: 3000, orderStatus: 'processing', tokenValid: true),  // ✓ count 30.00
    new Attribution(cartId: 3, orderId: 102, orderTotalCents: 9000, orderStatus: 'pending',    tokenValid: true),  // ✗ not paid
    new Attribution(cartId: 4, orderId: 103, orderTotalCents: 9000, orderStatus: 'failed',     tokenValid: true),  // ✗ not paid
    new Attribution(cartId: 5, orderId: 104, orderTotalCents: 9000, orderStatus: 'cancelled',  tokenValid: true),  // ✗ not paid
    new Attribution(cartId: 6, orderId: 105, orderTotalCents: 9000, orderStatus: 'refunded',   tokenValid: true),  // ✗ not paid
    new Attribution(cartId: 7, orderId: 106, orderTotalCents: 4000, orderStatus: 'completed',  tokenValid: false), // ✗ no valid token
    new Attribution(cartId: 1, orderId: 107, orderTotalCents: 5000, orderStatus: 'completed',  tokenValid: true),  // ✗ dup cart 1
    new Attribution(cartId: 8, orderId: 100, orderTotalCents: 5000, orderStatus: 'completed',  tokenValid: true),  // ✗ dup order 100
    new Attribution(cartId: 9, orderId: 108, orderTotalCents: 0,    orderStatus: 'completed',  tokenValid: true),  // ✗ zero total
]);

check('recovered revenue = 80.00 (only real paid+token)', $result->recoveredRevenueCents === 8000, "got {$result->recoveredRevenueCents}");
check('recovered count = 2', $result->recoveredCount === 2, "got {$result->recoveredCount}");
check('rejected count = 8', $result->rejectedCount === 8, "got {$result->rejectedCount}");
check('audit trail has 2 rows', count($result->audit) === 2);
check('audit maps cart→order', $result->audit[0]['cartId'] === 1 && $result->audit[0]['orderId'] === 100);
check('recoveredRevenue() float = 80.0', $result->recoveredRevenue() === 80.0);

// Empty + all-rejected edge cases.
check('empty batch = 0', $r->reconcile([])->recoveredRevenueCents === 0);
$allBad = $r->reconcile([
    new Attribution(1, 1, 5000, 'pending', true),
    new Attribution(2, 2, 5000, 'completed', false),
]);
check('all-rejected = 0 revenue, 2 rejected', $allBad->recoveredRevenueCents === 0 && $allBad->rejectedCount === 2);

echo "\n----------------------------------------\n";
echo "  $pass passed, $fail failed\n\n";
exit($fail === 0 ? 0 : 1);
