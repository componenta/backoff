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

    public function apply(int $delayMilliseconds, int $maximumDelayMilliseconds): int
    {
        Bounds::jitter($delayMilliseconds, $maximumDelayMilliseconds);

        return $this->random->pick(intdiv($delayMilliseconds, 2), $delayMilliseconds);
    }
}
