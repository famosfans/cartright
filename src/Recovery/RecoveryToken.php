<?php

declare(strict_types=1);

namespace HonestCartRecovery\Recovery;

/**
 * One-time, signed recovery token embedded in a recovery email link.
 *
 * Binds {cartId, sessionId} so a click can be attributed back to exactly the abandoned
 * cart that triggered the mail. HMAC-signed + TTL'd → not forgeable, not replayable past
 * expiry. Pure PHP (hash_hmac only) → unit-testable without WordPress.
 *
 * This is what makes "recovered revenue" auditable rather than estimated: the completed
 * order carries a token that provably maps to a real recovery mail we sent.
 *
 * Format: base64url("<cartId>.<sessionId>.<expires>") . "." . base64url(hmac)
 */
final class RecoveryToken
{
    public function __construct(
        private readonly string $secret,
        private readonly int $ttlSeconds = 604800, // 7 days: recovery window
    ) {
    }

    public function issue(int $cartId, string $sessionId, int $now): string
    {
        $payload = $cartId . '.' . $sessionId . '.' . ($now + $this->ttlSeconds);
        $sig = hash_hmac('sha256', $payload, $this->secret, true);

        return $this->b64($payload) . '.' . $this->b64($sig);
    }

    /**
     * Verify and decode. Returns ['cartId' => int, 'sessionId' => string] on success,
     * or null if the signature is bad or the token has expired.
     */
    public function verify(string $token, int $now): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 2) {
            return null;
        }
        $payload = $this->unb64($parts[0]);
        $sig = $this->unb64($parts[1]);
        if ($payload === null || $sig === null) {
            return null;
        }
        $expected = hash_hmac('sha256', $payload, $this->secret, true);
        if (!hash_equals($expected, $sig)) {
            return null;
        }
        $seg = explode('.', $payload);
        if (count($seg) !== 3) {
            return null;
        }
        [$cartId, $sessionId, $expires] = $seg;
        if ((int) $expires < $now) {
            return null;
        }

        return ['cartId' => (int) $cartId, 'sessionId' => $sessionId];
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
