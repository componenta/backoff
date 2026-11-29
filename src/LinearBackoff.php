<?php

declare(strict_types=1);

namespace Componenta\Backoff;

use Componenta\Backoff\Internal\Bounds;

final readonly class LinearBackoff implements BackoffInterface
{
    public function __construct(
        private int $initialDelayMilliseconds,
        private int $incrementMilliseconds,
        private int $maximumDelayMilliseconds,
    ) {
        Bounds::nonNegative($initialDelayMilliseconds);
        Bounds::nonNegative($incrementMilliseconds);
        Bounds::nonNegative($maximumDelayMilliseconds);
    }

    public function delayFor(int $retryOrdinal): int
    {
        Bounds::ordinal($retryOrdinal);
        $initial = min($this->initialDelayMilliseconds, $this->maximumDelayMilliseconds);
        $steps = $retryOrdinal - 1;
        $increment = $this->incrementMilliseconds;
        $remaining = $this->maximumDelayMilliseconds - $initial;

        if ($increment === 0 || $steps === 0 || $remaining === 0) {
            return $initial;
        }

        if ($steps > intdiv($remaining, $increment)) {
            return $this->maximumDelayMilliseconds;
        }

        return $initial + $steps * $increment;
    }
}
