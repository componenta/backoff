<?php

declare(strict_types=1);

namespace Componenta\Backoff;

use Componenta\Backoff\Internal\Bounds;
use InvalidArgumentException;

final readonly class ExponentialBackoff implements BackoffInterface
{
    private ?int $integerMultiplier;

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
        $this->integerMultiplier = is_int($multiplier)
            ? $multiplier
            : ($multiplier < (float) PHP_INT_MAX && floor($multiplier) === $multiplier ? (int) $multiplier : null);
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
        $integerFactor = $this->integerMultiplier;
        if ($integerFactor !== null) {
            // Every positive integer interval multiplied by 2^(word bits - 1)
            // exceeds PHP_INT_MAX; all supported integral factors here are >= 2.
            if ($exponent >= PHP_INT_SIZE * 8 - 1) {
                return $maximum;
            }
            if ($exponent === 1) {
                return self::multiply($initial, $integerFactor, $maximum);
            }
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
                    if ($integerFactor === $maximum) {
                        return $maximum;
                    }
                }
            }

            return $interval;
        }

        // Native exponentiation avoids the rounding drift of repeatedly
        // squaring fractional factors. Positive overflow yields +INF, which
        // saturates before any conversion to int. Exponent 1 is a direct step.
        // PHP converts a large integer exponent to binary64 for pow(). Split
        // only exponents beyond the exact integer range to retain their low
        // bits. Multiples of 2048 are exactly representable across int64.
        if ($exponent > 9007199254740992) {
            $remainder = $exponent & 2047;
            $power = ($factor ** ($exponent - $remainder)) * ($factor ** $remainder);
        } else {
            $power = $factor ** $exponent;
        }
        $value = (float) $initial * $power;

        // Guard the cast against the integer type's upper bound, not the
        // configured cap: a cap above 2^53 may round down as a float.
        if ($value >= (float) PHP_INT_MAX) {
            return $maximum;
        }

        return min($maximum, (int) $value);
    }

    private static function multiply(int $value, int $factor, int $maximum): int
    {
        return $value > intdiv($maximum, $factor) ? $maximum : $value * $factor;
    }
}
