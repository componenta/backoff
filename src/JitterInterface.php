<?php

declare(strict_types=1);

namespace Componenta\Backoff;

interface JitterInterface
{
    /**
     * Apply a jitter policy to an already bounded delay in milliseconds.
     * Both inputs must be non-negative and delay must not exceed maximum.
     * The result must be between zero and maximum (inclusive); it may be
     * above or below the input delay. Repeatability is not guaranteed.
     *
     * @throws \InvalidArgumentException Unless 0 <= delay <= maximum.
     * @throws \UnexpectedValueException If a collaborator violates its result contract.
     */
    public function apply(int $delayMilliseconds, int $maximumDelayMilliseconds): int;
}
