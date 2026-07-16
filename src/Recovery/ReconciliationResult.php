<?php

declare(strict_types=1);

namespace HonestCartRecovery\Recovery;

/**
 * Output of {@see RevenueReconciler::reconcile()}. The audit array is the whole point:
 * every euro of "recovered revenue" traces to a cartId ↔ orderId ↔ real order status.
 */
final class ReconciliationResult
{
    /** @param array<int,array{cartId:int,orderId:int,amountCents:int,status:string}> $audit */
    public function __construct(
        public readonly int $recoveredRevenueCents,
        public readonly int $recoveredCount,
        public readonly array $audit,
        public readonly int $rejectedCount,
    ) {
    }

    public function recoveredRevenue(): float
    {
        return round($this->recoveredRevenueCents / 100, 2);
    }
}
