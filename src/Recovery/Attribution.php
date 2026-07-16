<?php

declare(strict_types=1);

namespace HonestCartRecovery\Recovery;

/**
 * A single "this order came from that recovery mail" claim, fed into the reconciler.
 * Pure data — no WordPress.
 */
final class Attribution
{
    public function __construct(
        public readonly int $cartId,
        public readonly int $orderId,
        public readonly int $orderTotalCents,
        public readonly string $orderStatus,   // WooCommerce status slug, e.g. 'completed'
        public readonly bool $tokenValid,       // did the order carry a valid recovery token?
        public readonly int $recoveredAt = 0,
    ) {
    }
}
