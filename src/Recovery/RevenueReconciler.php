<?php

declare(strict_types=1);

namespace HonestCartRecovery\Recovery;

/**
 * Turns raw attribution claims into TRUSTWORTHY recovered-revenue.
 *
 * The whole product promise ("the numbers you see are the money you actually made")
 * lives here. Rules, all enforced deterministically and unit-tested:
 *
 *   1. Count only attributions with a VALID recovery token (provable link to our mail).
 *   2. Count only orders in a money-received status (default: completed, processing).
 *      Pending / failed / cancelled / refunded do NOT count as recovered revenue.
 *   3. Dedupe: one cart can be recovered at most once (first valid attribution wins),
 *      and one order is attributed at most once — no double counting inflation.
 *
 * Everything else is dropped and counted as rejected (visible in the transparent bucket).
 * Pure PHP — no WordPress.
 */
final class RevenueReconciler
{
    /** @var string[] */
    private array $paidStatuses;

    /** @param string[] $paidStatuses */
    public function __construct(array $paidStatuses = ['completed', 'processing'])
    {
        $this->paidStatuses = $paidStatuses;
    }

    /**
     * @param Attribution[] $attributions
     */
    public function reconcile(array $attributions): ReconciliationResult
    {
        $revenue = 0;
        $count = 0;
        $rejected = 0;
        $audit = [];
        $seenCarts = [];
        $seenOrders = [];

        foreach ($attributions as $a) {
            $eligible = $a->tokenValid
                && in_array($a->orderStatus, $this->paidStatuses, true)
                && $a->orderTotalCents > 0
                && !isset($seenCarts[$a->cartId])
                && !isset($seenOrders[$a->orderId]);

            if (!$eligible) {
                $rejected++;
                continue;
            }

            $seenCarts[$a->cartId] = true;
            $seenOrders[$a->orderId] = true;
            $revenue += $a->orderTotalCents;
            $count++;
            $audit[] = [
                'cartId'      => $a->cartId,
                'orderId'     => $a->orderId,
                'amountCents' => $a->orderTotalCents,
                'status'      => $a->orderStatus,
            ];
        }

        return new ReconciliationResult($revenue, $count, $audit, $rejected);
    }
}
