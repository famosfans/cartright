<?php

declare(strict_types=1);

namespace HonestCartRecovery\Tracking;

/**
 * Result of {@see CartClassifier::classify()}. Carries the human-readable reason trail
 * on purpose — transparency ("show me WHY this cart was filtered") is the trust wedge.
 */
final class Classification
{
    /** @param string[] $reasons */
    public function __construct(
        public readonly string $status,
        public readonly int $score,
        public readonly bool $recoverable,
        public readonly array $reasons,
    ) {
    }

    public function reasonTrail(): string
    {
        return implode(', ', $this->reasons);
    }
}
