<?php

declare(strict_types=1);

namespace HonestCartRecovery\Mail;

/**
 * Decides WHICH recovery mail (if any) is due for a cart right now. Pure PHP → tested.
 *
 * A sequence is a list of delays in minutes after abandonment, e.g. [60, 1440, 4320]
 * = 1h, 24h, 72h. Given how long ago the cart was abandoned and how many steps have
 * already been sent, it returns the next step index that is due, or null.
 *
 * Guards baked in (all the ways incumbents annoy people / waste sends):
 *   - never send a step whose delay hasn't elapsed
 *   - never re-send a step already sent (idempotent on stepsSent)
 *   - never send once the cart is recovered or the customer opted out
 */
final class SequencePlanner
{
    /** @param int[] $delaysMinutes ascending */
    public function __construct(private readonly array $delaysMinutes)
    {
    }

    /**
     * @return int|null zero-based index of the step to send now, or null if nothing due
     */
    public function dueStep(int $abandonedAt, int $now, int $stepsSent, bool $recovered, bool $optedOut): ?int
    {
        if ($recovered || $optedOut) {
            return null;
        }
        if ($stepsSent >= count($this->delaysMinutes)) {
            return null; // sequence exhausted
        }

        $ageMinutes = (int) floor(($now - $abandonedAt) / 60);
        $nextIndex = $stepsSent; // steps are sent in order
        $requiredDelay = $this->delaysMinutes[$nextIndex];

        return $ageMinutes >= $requiredDelay ? $nextIndex : null;
    }

    public function stepCount(): int
    {
        return count($this->delaysMinutes);
    }
}
