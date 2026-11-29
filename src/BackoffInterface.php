<?php

declare(strict_types=1);

namespace Componenta\Backoff;

interface BackoffInterface
{
    /**
     * Return a non-negative integer delay in milliseconds for the one-based retry ordinal.
     * The ordinal is the number of the upcoming retry, excluding the initial attempt.
     * Does not wait or execute a retry. Implementations may use randomness or
     * other state; identical ordinals need not produce identical results.
     *
     * @throws \InvalidArgumentException If the ordinal is less than one.
     * @throws \UnexpectedValueException If a collaborator violates its result contract.
     */
    public function delayFor(int $retryOrdinal): int;
}
