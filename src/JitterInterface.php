<?php

declare(strict_types=1);

namespace Componenta\Backoff;

interface JitterInterface
{
    /**
     * Return a delay in milliseconds between zero and the supplied maximum (inclusive).
     * @throws \InvalidArgumentException Unless 0 <= delay <= maximum.
     * @throws \UnexpectedValueException If the random source violates its contract.
     */
    public function apply(int $delayMilliseconds, int $maximumDelayMilliseconds): int;
}
