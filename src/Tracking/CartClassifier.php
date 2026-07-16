<?php

declare(strict_types=1);

namespace HonestCartRecovery\Tracking;

/**
 * THE core of the "honest tracking" wedge.
 *
 * Turns a {@see SignalBundle} into a confidence score (0..100) and a status. Pure PHP,
 * no WordPress — so the Go/No-Go trennschärfe test can exercise it directly.
 *
 * Design principle: a *layered confidence score*, NOT a single hard gate. A real user
 * with JS disabled must NOT be hard-filtered (that would burn genuine abandons); they
 * fall to "started" (low-confidence) via pageview + interaction + realistic timing, not
 * into "suspicious". Bots that skip the browser entirely (curl direct POST) collapse to
 * "suspicious" and are excluded from the headline metric and from recovery mail.
 */
final class CartClassifier
{
    // Status buckets.
    public const VERIFIED   = 'verified';    // real human session → counts + eligible for recovery mail
    public const STARTED    = 'started';     // low-confidence (e.g. real no-JS user) → held, no aggressive mail
    public const SUSPICIOUS = 'suspicious';  // bot / direct-API noise → filtered out, transparent bucket, no mail

    // Score thresholds.
    private const T_VERIFIED = 60;
    private const T_STARTED  = 25;

    // Velocity: more than this many add-to-carts in one session smells scripted.
    private const VELOCITY_LIMIT = 20;

    public function classify(SignalBundle $s): Classification
    {
        $score = 0;
        $reasons = [];

        // --- positive evidence of a real human session ---
        if ($s->jsTokenValid) {
            $score += 40;
            $reasons[] = '+40 js-token-valid';
        }
        if ($s->hasPriorPageview) {
            $score += 25;
            $reasons[] = '+25 prior-pageview';
        }
        if ($s->hasHumanInteraction) {
            $score += 15;
            $reasons[] = '+15 human-interaction';
        }
        if ($s->dwellMs >= 500) {
            $score += 10;
            $reasons[] = '+10 realistic-dwell';
        }

        // --- negative evidence: scripted / datacenter / bot ---
        if ($s->dwellMs > 0 && $s->dwellMs < 200) {
            $score -= 30;
            $reasons[] = '-30 impossible-fast-dwell';
        }
        if ($s->addsInSession > self::VELOCITY_LIMIT) {
            $score -= 20;
            $reasons[] = '-20 high-velocity';
        }
        if ($s->datacenterAsn) {
            $score -= 40;
            $reasons[] = '-40 datacenter-asn';
        }
        if ($s->knownBotUa) {
            $score -= 30;
            $reasons[] = '-30 known-bot-ua';
        }

        $score = max(0, min(100, $score));

        // Hard override: only a datacenter/server ORIGIN caps the ceiling — that's a
        // network fact the client cannot spoof. A bot-ish User-Agent (including a headless
        // browser) is only a WEIGHT (-30 above), never a hard kill: a session that actually
        // executed our JS + browsed + interacted is far stronger evidence than a UA
        // substring. (Surfaced by the real-browser E2E — headless Chromium carries
        // "HeadlessChrome" in its UA yet is a genuine rendered session.)
        $hardBot = $s->datacenterAsn;

        if (!$hardBot && $score >= self::T_VERIFIED) {
            $status = self::VERIFIED;
        } elseif (!$hardBot && $score >= self::T_STARTED) {
            $status = self::STARTED;
        } else {
            $status = self::SUSPICIOUS;
        }

        // Recoverable = we can and should email it: a trusted human session with contact info.
        $recoverable = $status === self::VERIFIED && $s->hasEmail;

        return new Classification($status, $score, $recoverable, $reasons);
    }
}
