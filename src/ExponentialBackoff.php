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

    /**
     * Scale one unjittered interval with an exact mathematical floor for the
     * represented multiplier (including the exact binary64 value of a float).
     * This is intentionally separate from the faster native nextDelay().
     * @throws InvalidArgumentException If the current delay is negative.
     */
    public function nextDelayExact(int $currentDelayMilliseconds): int
    {
        Bounds::nonNegative($currentDelayMilliseconds);
        $maximum = $this->maximumDelayMilliseconds;
        $initial = min($currentDelayMilliseconds, $maximum);
        if ($this->integerMultiplier !== null || $initial === 0 || $initial === $maximum) {
            return $this->scale($initial, 1);
        }

        $factor = $this->multiplier;
        if ($factor >= (float) PHP_INT_MAX) {
            return $maximum;
        }

        $whole = (int) $factor;
        $base = self::multiply($initial, $whole, $maximum);
        if ($base === $maximum) {
            return $maximum;
        }

        $extra = self::fractionalProduct($initial, (float) $factor - (float) $whole);

        return $extra > $maximum - $base ? $maximum : $base + $extra;
    }

    /** Exact floor(initial * fraction), for a binary64 fraction in [0, 1). */
    private static function fractionalProduct(int $initial, float $fraction): int
    {
        // A finite binary64 multiplier >= 1 has at most 52 fractional bits.
        // Doubling recovers an exact integer numerator in at most 52 steps;
        // keep it as float so it is also representable on 32-bit PHP.
        $numerator = $fraction;
        $bits = 0;
        while ($numerator !== floor($numerator)) {
            $numerator *= 2.0;
            ++$bits;
        }

        // Read numerator bits from low to high. For each bit b, the new
        // quotient is floor((previous quotient + b * initial) / 2).
        // Divide each addend first so the sum cannot overflow PHP_INT_MAX.
        $quotient = 0;
        $halfInitial = $initial >> 1;
        for ($i = 0; $i < $bits; ++$i) {
            $half = $numerator * 0.5;
            $numerator = floor($half);
            $quotient = $half === $numerator
                ? $quotient >> 1
                : ($quotient >> 1) + $halfInitial + ($quotient & $initial & 1);
        }

        return $quotient;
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
            if ($integerFactor === 2) {
                return $initial > ($maximum >> $exponent)
                    ? $maximum
                    : $initial << $exponent;
            }

            // PHP keeps an integral power as int whenever it fits. A float
            // here means the positive power overflowed, so even initial=1 caps.
            $power = $integerFactor ** $exponent;

            return is_int($power) ? self::multiply($initial, $power, $maximum) : $maximum;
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
