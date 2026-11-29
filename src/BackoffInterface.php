<?php

declare(strict_types=1);

namespace Componenta\Backoff;

interface BackoffInterface
{
    /**
     * Return a non-negative delay in milliseconds for the one-based retry ordinal.
     * Does not wait or execute an operation.
     * @throws \InvalidArgumentException If the ordinal is less than one.
     */
    public function delayFor(int $retryOrdinal): int;
}
