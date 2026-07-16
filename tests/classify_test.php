<?php

declare(strict_types=1);

/**
 * Go/No-Go trennschärfe test for the Honest-Tracking-Engine.
 *
 * Runs WITHOUT WordPress. Proves the classifier cleanly separates:
 *   (a) real browser        → verified
 *   (b) curl direct POST     → suspicious   (the fake-abandonment noise)
 *   (c) headless-with-JS     → suspicious
 * and — critically — does NOT hard-filter:
 *   (d) real no-JS user      → started (low-confidence), still salvageable
 *
 * Run:  docker run --rm -v "$PWD":/app -w /app php:8.2-cli php tests/classify_test.php
 */

$base = dirname(__DIR__) . '/src/Tracking/';
require $base . 'SignalBundle.php';
require $base . 'Classification.php';
require $base . 'CartClassifier.php';
require $base . 'TokenIssuer.php';

use HonestCartRecovery\Tracking\CartClassifier;
use HonestCartRecovery\Tracking\SignalBundle;
use HonestCartRecovery\Tracking\TokenIssuer;

$pass = 0;
$fail = 0;

function check(string $label, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "  \033[32mPASS\033[0m  $label\n";
    } else {
        $fail++;
        echo "  \033[31mFAIL\033[0m  $label" . ($detail ? "  ($detail)" : '') . "\n";
    }
}

echo "\n== TokenIssuer (JS-execution proof) ==\n";
$iss = new TokenIssuer('per-install-secret-abc', 1800);
$now = 1_700_000_000;
$tok = $iss->issue('sess-1', $now);
check('valid token verifies', $iss->verify($tok, 'sess-1', $now));
check('wrong session rejected', !$iss->verify($tok, 'sess-2', $now));
check('expired token rejected', !$iss->verify($tok, 'sess-1', $now + 2000));
check('tampered signature rejected', !$iss->verify($tok . 'x', 'sess-1', $now));

echo "\n== CartClassifier trennschärfe (the Go/No-Go) ==\n";
$c = new CartClassifier();

// (a) real browser: JS token + pageview + interaction + realistic dwell
$a = $c->classify(new SignalBundle(
    jsTokenValid: true, hasPriorPageview: true, hasHumanInteraction: true,
    dwellMs: 4200, addsInSession: 2, hasEmail: true,
));
check('(a) real browser → verified', $a->status === CartClassifier::VERIFIED, "score={$a->score} {$a->reasonTrail()}");
check('(a) verified + email → recoverable', $a->recoverable);

// (b) curl direct add-to-cart POST: no JS, no pageview, no interaction, instant
$b = $c->classify(new SignalBundle(
    jsTokenValid: false, hasPriorPageview: false, hasHumanInteraction: false,
    dwellMs: 40, addsInSession: 1, hasEmail: false,
));
check('(b) curl direct → suspicious', $b->status === CartClassifier::SUSPICIOUS, "score={$b->score} {$b->reasonTrail()}");
check('(b) curl direct → NOT recoverable', !$b->recoverable);

// (c) headless-with-JS but robotic: token forged/valid, but no pageview/interaction, fast
$cc = $c->classify(new SignalBundle(
    jsTokenValid: true, hasPriorPageview: false, hasHumanInteraction: false,
    dwellMs: 120, addsInSession: 1, hasEmail: false,
));
check('(c) headless-with-JS → suspicious', $cc->status === CartClassifier::SUSPICIOUS, "score={$cc->score} {$cc->reasonTrail()}");

// (d) THE false-positive guard: real human, JS disabled/blocked.
//     No token, but genuine pageview + interaction + realistic dwell.
$d = $c->classify(new SignalBundle(
    jsTokenValid: false, hasPriorPageview: true, hasHumanInteraction: true,
    dwellMs: 3100, addsInSession: 1, hasEmail: true,
));
check('(d) real no-JS user → NOT hard-filtered', $d->status !== CartClassifier::SUSPICIOUS, "status={$d->status} score={$d->score}");
check('(d) real no-JS user → started (low-confidence)', $d->status === CartClassifier::STARTED, "status={$d->status}");

// (e) datacenter bot that forged JS+pageview+interaction → reputation caps it out
$e = $c->classify(new SignalBundle(
    jsTokenValid: true, hasPriorPageview: true, hasHumanInteraction: true,
    dwellMs: 2000, addsInSession: 1, hasEmail: true, datacenterAsn: true,
));
check('(e) datacenter-forged → suspicious (hard cap)', $e->status === CartClassifier::SUSPICIOUS, "score={$e->score}");

// (f) velocity: many adds in one session = scripted
$f = $c->classify(new SignalBundle(
    jsTokenValid: true, hasPriorPageview: true, hasHumanInteraction: true,
    dwellMs: 600, addsInSession: 80, hasEmail: false,
));
check('(f) high-velocity dampened', $f->score < $a->score, "velocity score={$f->score} vs clean={$a->score}");

// (g) headless-but-real: executed JS + browsed + interacted, UA says "HeadlessChrome".
//     UA is only a weight — the JS-execution proof wins. Regression guard for the bug
//     the real-browser E2E surfaced (headless Chromium was being hard-killed).
$g = $c->classify(new SignalBundle(
    jsTokenValid: true, hasPriorPageview: true, hasHumanInteraction: true,
    dwellMs: 3000, addsInSession: 1, hasEmail: true, knownBotUa: true,
));
check('(g) headless-real (bot UA + JS proof) → verified', $g->status === CartClassifier::VERIFIED, "status={$g->status} score={$g->score}");

// (h) bot UA WITHOUT any browser evidence → suspicious (UA weight sinks it, no proof lifts it).
$h = $c->classify(new SignalBundle(
    jsTokenValid: false, hasPriorPageview: false, hasHumanInteraction: false,
    dwellMs: 0, addsInSession: 1, hasEmail: false, knownBotUa: true,
));
check('(h) bot UA + no JS → suspicious', $h->status === CartClassifier::SUSPICIOUS, "status={$h->status} score={$h->score}");

echo "\n----------------------------------------\n";
echo "  $pass passed, $fail failed\n\n";

exit($fail === 0 ? 0 : 1);
