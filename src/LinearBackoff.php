<?php

declare(strict_types=1);

namespace Componenta\Backoff;

use Componenta\Backoff\Internal\Bounds;

final readonly class LinearBackoff implements BackoffInterface
{
    private int $initialDelayMilliseconds;
    private int $maximumSteps;

    public function __construct(
        int $initialDelayMilliseconds,
        private int $incrementMilliseconds,
        private int $maximumDelayMilliseconds,
    ) {
        Bounds::nonNegative($initialDelayMilliseconds);
        Bounds::nonNegative($incrementMilliseconds);
        Bounds::nonNegative($maximumDelayMilliseconds);

        $this->initialDelayMilliseconds = min($initialDelayMilliseconds, $maximumDelayMilliseconds);
        $this->maximumSteps = $incrementMilliseconds === 0
            ? PHP_INT_MAX
            : intdiv($maximumDelayMilliseconds - $this->initialDelayMilliseconds, $incrementMilliseconds);
    }

    public function delayFor(int $retryOrdinal): int
    {
        Bounds::ordinal($retryOrdinal);
        $steps = $retryOrdinal - 1;

        return $steps > $this->maximumSteps
            ? $this->maximumDelayMilliseconds
            : $this->initialDelayMilliseconds + $steps * $this->incrementMilliseconds;
    }
}
