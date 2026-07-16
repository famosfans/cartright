<?php

declare(strict_types=1);

namespace HonestCartRecovery\Tracking;

/**
 * JS-execution proof (Signal 1).
 *
 * On a real page render the browser runs beacon.js, which asks the server to mint a
 * short-lived, session-bound, HMAC-signed token. The token is echoed back with the
 * add-to-cart event; the server re-verifies it. A bot that POSTs straight to the
 * add-to-cart endpoint never executed the JS, so it has no valid token.
 *
 * Pure PHP (uses only hash_hmac) → unit-testable without WordPress. In the plugin the
 * secret comes from a per-install random key stored in wp_options.
 *
 * Token format: base64url("<sessionId>.<expiresTs>") . "." . base64url(hmac)
 */
final class TokenIssuer
{
    public function __construct(
        private readonly string $secret,
        private readonly int $ttlSeconds = 1800,
    ) {
    }

    public function issue(string $sessionId, int $now): string
    {
        $expires = $now + $this->ttlSeconds;
        $payload = $sessionId . '.' . $expires;
        $sig = hash_hmac('sha256', $payload, $this->secret, true);

        return $this->b64($payload) . '.' . $this->b64($sig);
    }

    /**
     * Constant-time verify. Returns true only if signature matches, the token is bound
     * to the same session, and it has not expired.
     */
    public function verify(string $token, string $sessionId, int $now): bool
    {
        $parts = explode('.', $token);
        if (count($parts) !== 2) {
            return false;
        }
        $payload = $this->unb64($parts[0]);
        $sig = $this->unb64($parts[1]);
        if ($payload === null || $sig === null) {
            return false;
        }

        $expected = hash_hmac('sha256', $payload, $this->secret, true);
        if (!hash_equals($expected, $sig)) {
            return false;
        }

        $seg = explode('.', $payload);
        if (count($seg) !== 2) {
            return false;
        }
        [$boundSession, $expires] = $seg;

        return hash_equals($boundSession, $sessionId) && (int) $expires >= $now;
    }

    private function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private function unb64(string $enc): ?string
    {
        $out = base64_decode(strtr($enc, '-_', '+/'), true);

        return $out === false ? null : $out;
    }
}
