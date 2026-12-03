<?php

declare(strict_types=1);

namespace Componenta\Backoff;

use Componenta\Backoff\Internal\Bounds;
use Componenta\Backoff\Internal\RandomRange;
use InvalidArgumentException;

/** Sample uniformly over the feasible part of the symmetric offset range. */
final readonly class TruncatedSymmetricJitter implements JitterInterface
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

    /**
     * Truncate the signed offset range before sampling, rather than clipping
     * the sampled result. Zero delay skips the source; a positive delay
     * samples once, even for singleton ranges. Source exceptions propagate.
     *
     * @throws \InvalidArgumentException Unless 0 <= delay <= maximum.
     * @throws \UnexpectedValueException If the random source returns an invalid result.
     */
    public function apply(int $delayMilliseconds, int $maximumDelayMilliseconds): int
    {
        Bounds::jitter($delayMilliseconds, $maximumDelayMilliseconds);
        if ($delayMilliseconds === 0) {
            return 0;
        }

        // The radius never exceeds the delay; compute it without overflow.
        $radius = intdiv($delayMilliseconds, 100) * $this->percentage
            + intdiv(($delayMilliseconds % 100) * $this->percentage, 100);
        $upper = min($radius, $maximumDelayMilliseconds - $delayMilliseconds);

        return $delayMilliseconds + $this->random->pick(-$radius, $upper);
    }
}
