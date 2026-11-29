<?php

declare(strict_types=1);

namespace Componenta\Backoff\Internal;

use InvalidArgumentException;

/** @internal */
final class Bounds
{
    private function __construct() {}

    public static function nonNegative(int $value): void
    {
        if ($value < 0) {
            throw new InvalidArgumentException('Backoff delays and increments must be non-negative.');
        }
    }

    public static function ordinal(int $retryOrdinal): void
    {
        if ($retryOrdinal < 1) {
            throw new InvalidArgumentException('Retry ordinal must be positive.');
        }
    }

    public static function jitter(int $delay, int $maximum): void
    {
        if ($delay < 0 || $maximum < $delay) {
            throw new InvalidArgumentException('Jitter requires a non-negative delay no greater than the maximum.');
        }
    }
}
