<?php

declare(strict_types=1);

namespace Componenta\Backoff;

use Componenta\Backoff\Internal\Bounds;
use Componenta\Backoff\Internal\RandomRange;
use InvalidArgumentException;

final readonly class SymmetricJitter implements JitterInterface
{
    private RandomRange $random;

    /** @param (callable(int, int): int)|null $randomInt */
    public function __construct(private int $percentage = 25, ?callable $randomInt = null)
    {
        if ($percentage < 0 || $percentage > 100) {
            throw new InvalidArgumentException('Jitter percentage must be between zero and 100.');
        }
        $this->random = new RandomRange($randomInt);
    }

    public function apply(int $delayMilliseconds, int $maximumDelayMilliseconds): int
    {
        Bounds::jitter($delayMilliseconds, $maximumDelayMilliseconds);
        if ($delayMilliseconds === 0) {
            return 0;
        }

        // Compute floor(delay * percentage / 100) without overflowing.
        $range = intdiv($delayMilliseconds, 100) * $this->percentage
            + intdiv(($delayMilliseconds % 100) * $this->percentage, 100);
        $offset = $this->random->pick(-$range, $range);

        // Sample the entire symmetric range before clamping, preserving its distribution.
        return $offset > $maximumDelayMilliseconds - $delayMilliseconds
            ? $maximumDelayMilliseconds
            : $delayMilliseconds + $offset;
    }
}
