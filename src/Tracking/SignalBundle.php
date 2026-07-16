<?php

declare(strict_types=1);

namespace HonestCartRecovery\Tracking;

/**
 * Immutable bundle of the raw signals observed for a single cart / add-to-cart event.
 *
 * Deliberately pure PHP (no WordPress) so the classification logic can be unit-tested
 * in isolation — this is the Go/No-Go core of the "honest tracking" wedge.
 *
 * Signal reference (Cartright tracking engine):
 *  1 jsTokenValid        JS-execution proof: signed nonce set on real page render, HMAC-verified.
 *  2 hasPriorPageview    Add-to-cart preceded by ≥1 real server-rendered pageview in the session.
 *  3 hasHumanInteraction Scroll / mouse / focus / keydown beacon fired before add-to-cart.
 *  4 dwellMs / addsInSession   Timing + velocity heuristics.
 *  5 hasEmail            Contact captured (checkout field or logged-in) → recoverable at all.
 *  6 datacenterAsn / knownBotUa   IP/UA reputation.
 */
final class SignalBundle
{
    public function __construct(
        public readonly bool $jsTokenValid,
        public readonly bool $hasPriorPageview,
        public readonly bool $hasHumanInteraction,
        public readonly int $dwellMs,
        public readonly int $addsInSession,
        public readonly bool $hasEmail,
        public readonly bool $datacenterAsn = false,
        public readonly bool $knownBotUa = false,
    ) {
    }

    /**
     * Convenience factory from a loose associative array (e.g. decoded REST payload).
     * Unknown keys are ignored; missing keys fall back to the safe default.
     */
    public static function fromArray(array $d): self
    {
        return new self(
            jsTokenValid: (bool) ($d['jsTokenValid'] ?? false),
            hasPriorPageview: (bool) ($d['hasPriorPageview'] ?? false),
            hasHumanInteraction: (bool) ($d['hasHumanInteraction'] ?? false),
            dwellMs: (int) ($d['dwellMs'] ?? 0),
            addsInSession: (int) ($d['addsInSession'] ?? 1),
            hasEmail: (bool) ($d['hasEmail'] ?? false),
            datacenterAsn: (bool) ($d['datacenterAsn'] ?? false),
            knownBotUa: (bool) ($d['knownBotUa'] ?? false),
        );
    }
}
