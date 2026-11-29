<?php

declare(strict_types=1);

namespace Componenta\Backoff;

use Componenta\Backoff\Internal\Bounds;
use Componenta\Backoff\Internal\RandomRange;

final readonly class EqualJitter implements JitterInterface
{
    private RandomRange $random;

    /** @param (callable(int, int): int)|null $randomInt */
    public function __construct(?callable $randomInt = null)
    {
        $this->random = new RandomRange($randomInt);
    }

    /**
     * Consult the random source once, even for a singleton interval.
     * Callback exceptions propagate unchanged; callback-owned state is shared.
     *
     * @throws \InvalidArgumentException Unless 0 <= delay <= maximum.
     * @throws \UnexpectedValueException If the random source returns an invalid result.
     */
    public function apply(int $delayMilliseconds, int $maximumDelayMilliseconds): int
    {
        Bounds::jitter($delayMilliseconds, $maximumDelayMilliseconds);

        return $this->random->pick(intdiv($delayMilliseconds, 2), $delayMilliseconds);
    }
}
