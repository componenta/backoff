<?php

declare(strict_types=1);

namespace Componenta\Backoff;

use Componenta\Backoff\Internal\Bounds;
use InvalidArgumentException;

final readonly class ExponentialBackoff implements BackoffInterface
{
    public function __construct(
        private int $initialDelayMilliseconds,
        private int $maximumDelayMilliseconds,
        private int|float $multiplier = 2.0,
    ) {
        Bounds::nonNegative($initialDelayMilliseconds);
        Bounds::nonNegative($maximumDelayMilliseconds);
        if (!is_finite($multiplier) || $multiplier < 1.0) {
            throw new InvalidArgumentException('Backoff multiplier must be finite and at least one.');
        }
    }

    /** Round only the final capped interval. */
    public function delayFor(int $retryOrdinal): int
    {
        Bounds::ordinal($retryOrdinal);

        return $this->scale(min($this->initialDelayMilliseconds, $this->maximumDelayMilliseconds), $retryOrdinal - 1);
    }

    /**
     * Scale a caller-owned, unjittered interval by one step, rounding down
     * within native arithmetic precision. Values above the cap are clamped.
     * Repeated calls intentionally round at every step, unlike delayFor().
     * @throws InvalidArgumentException If the current delay is negative.
     */
    public function nextDelay(int $currentDelayMilliseconds): int
    {
        Bounds::nonNegative($currentDelayMilliseconds);

        return $this->scale(min($currentDelayMilliseconds, $this->maximumDelayMilliseconds), 1);
    }

    private function scale(int $initial, int $exponent): int
    {
        $maximum = $this->maximumDelayMilliseconds;
        $factor = $this->multiplier;
        if ($exponent === 0 || $initial === 0 || $initial === $maximum || $factor == 1) {
            return $initial;
        }

        // Integral factors use exact, saturating integer arithmetic.
        if (is_int($factor) || ($factor < (float) PHP_INT_MAX && floor($factor) === $factor)) {
            $integerFactor = (int) $factor;
            $interval = $initial;
            while ($exponent > 0) {
                if (($exponent & 1) === 1) {
                    $interval = self::multiply($interval, $integerFactor, $maximum);
                    if ($interval === $maximum) {
                        return $maximum;
                    }
                }
                $exponent = intdiv($exponent, 2);
                if ($exponent > 0) {
                    $integerFactor = self::multiply($integerFactor, $integerFactor, $maximum);
                }
            }

            return $interval;
        }

        // A fractional factor uses native float precision, with bounded work and
        // saturation before any unsafe float-to-int conversion.
        $limit = (float) $maximum;
        $value = (float) $initial;
        $factor = min($factor, $limit);
        while ($exponent > 0) {
            if (($exponent & 1) === 1) {
                if ($value >= $limit / $factor) {
                    return $maximum;
                }
                $value *= $factor;
            }
            $exponent = intdiv($exponent, 2);
            if ($exponent > 0) {
                $factor = $factor >= $limit / $factor ? $limit : $factor * $factor;
            }
        }

        return $value >= $limit ? $maximum : (int) $value;
    }

    private static function multiply(int $value, int $factor, int $maximum): int
    {
        return $value > intdiv($maximum, $factor) ? $maximum : $value * $factor;
    }
}
