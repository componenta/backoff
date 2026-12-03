<?php

declare(strict_types=1);

use Componenta\Backoff\BackoffInterface;
use Componenta\Backoff\EqualJitter;
use Componenta\Backoff\ExponentialBackoff;
use Componenta\Backoff\FixedBackoff;
use Componenta\Backoff\FullJitter;
use Componenta\Backoff\JitterInterface;
use Componenta\Backoff\JitteredBackoff;
use Componenta\Backoff\LinearBackoff;
use Componenta\Backoff\SymmetricJitter;

return [
    'integer multiplier retains its exact value above float precision' => static function (callable $same): void {
        $factor = PHP_INT_MAX - 1;
        $backoff = new ExponentialBackoff(1, PHP_INT_MAX, $factor);
        $same($factor, $backoff->delayFor(2));
        $same($factor, $backoff->nextDelay(1));
        $same(PHP_INT_MAX, $backoff->delayFor(3));
        if (PHP_INT_SIZE === 8) {
            $factor = 9007199254740993;
            $same($factor, (new ExponentialBackoff(1, PHP_INT_MAX, $factor))->delayFor(2));
        }
    },
    'fractional ordinal and step delays agree with independent rational arithmetic' => static function (callable $same): void {
        foreach ([[5, 4], [3, 2], [7, 4], [5, 2]] as [$numerator, $denominator]) {
            foreach ([1, 3, 16, 101] as $initial) {
                $cap = 999;
                $backoff = new ExponentialBackoff($initial, $cap, $numerator / $denominator);
                $step = $initial;
                $n = $initial;
                $d = 1;
                for ($ordinal = 1; $ordinal <= 8; ++$ordinal) {
                    $same(min($cap, intdiv($n, $d)), $backoff->delayFor($ordinal));
                    $n *= $numerator;
                    $d *= $denominator;
                    $next = min($cap, intdiv($step * $numerator, $denominator));
                    $same($next, $backoff->nextDelay($step));
                    $step = $next;
                }
            }
        }
    },
    'linear and exponential strategies are independent of call order' => static function (callable $same): void {
        foreach ([new LinearBackoff(3, 7, 100), new ExponentialBackoff(3, 100, 1.5)] as $backoff) {
            $first = $backoff->delayFor(1);
            $second = $backoff->delayFor(2);
            $same(100, $backoff->delayFor(PHP_INT_MAX));
            $same($second, $backoff->delayFor(2));
            $same($first, $backoff->delayFor(1));
            $same($second, $backoff->delayFor(2));
        }
    },
    'jitter strategies pass exact bounds and preserve valid signed or interior choices' => static function (callable $same): void {
        $calls = [];
        $select = static function (int $min, int $max) use (&$calls): int {
            $calls[] = [$min, $max];
            return $min + intdiv($max - $min, 3);
        };
        $same(3, (new FullJitter($select))->apply(11, 20));
        $same(7, (new EqualJitter($select))->apply(11, 20));
        $same(10, (new SymmetricJitter(25, $select))->apply(11, 20));
        $same([[0, 11], [5, 11], [-2, 2]], $calls);
    },
    'invalid input never consults a random source and source errors keep identity' => static function (callable $same): void {
        $calls = 0;
        $failure = new RuntimeException('source failure');
        $random = static function () use (&$calls, $failure): never {
            ++$calls;
            throw $failure;
        };
        foreach ([new FullJitter($random), new EqualJitter($random), new SymmetricJitter(25, $random)] as $jitter) {
            $error = null;
            try {
                $jitter->apply(11, 10);
            } catch (InvalidArgumentException $e) {
                $error = $e;
            }
            $same(true, $error instanceof InvalidArgumentException);
        }
        $same(0, $calls);
        foreach ([new FullJitter($random), new EqualJitter($random), new SymmetricJitter(25, $random)] as $jitter) {
            $error = null;
            try {
                $jitter->apply(5, 10);
            } catch (RuntimeException $e) {
                $error = $e;
            }
            $same($failure, $error);
        }
        $same(3, $calls);
    },
    'decorator forwards one ordinal and one clamped delay per call' => static function (callable $same): void {
        $backoff = new class implements BackoffInterface {
            public array $calls = [];
            public function delayFor(int $retryOrdinal): int {
                $this->calls[] = $retryOrdinal;
                return $retryOrdinal * 10;
            }
        };
        $jitter = new class implements JitterInterface {
            public array $calls = [];
            public function apply(int $delayMilliseconds, int $maximumDelayMilliseconds): int {
                $this->calls[] = [$delayMilliseconds, $maximumDelayMilliseconds];
                return $delayMilliseconds - 1;
            }
        };
        $decorator = new JitteredBackoff($backoff, $jitter, 25);
        $same(24, $decorator->delayFor(3));
        $same(9, $decorator->delayFor(1));
        $same([3, 1], $backoff->calls);
        $same([[25, 25], [10, 25]], $jitter->calls);
    },
    'decorator does not call jitter when its base fails' => static function (callable $same): void {
        $failure = new RuntimeException('base failure');
        $backoff = new class($failure) implements BackoffInterface {
            public function __construct(private RuntimeException $failure) {}
            public function delayFor(int $retryOrdinal): int { throw $this->failure; }
        };
        $jitter = new class implements JitterInterface {
            public function apply(int $delayMilliseconds, int $maximumDelayMilliseconds): int {
                throw new LogicException('Jitter must not run');
            }
        };
        $error = null;
        try {
            (new JitteredBackoff($backoff, $jitter, 10))->delayFor(1);
        } catch (RuntimeException $e) {
            $error = $e;
        }
        $same($failure, $error);
    },
    'zero cap accepts a zero delay and forbids a positive custom jitter result' => static function (callable $same): void {
        $same(0, (new JitteredBackoff(new FixedBackoff(PHP_INT_MAX), new FullJitter(), 0))->delayFor(1));
        $jitter = new class implements JitterInterface {
            public function apply(int $delayMilliseconds, int $maximumDelayMilliseconds): int { return 1; }
        };
        $error = null;
        try {
            (new JitteredBackoff(new FixedBackoff(1), $jitter, 0))->delayFor(1);
        } catch (UnexpectedValueException $e) {
            $error = $e;
        }
        $same(true, $error instanceof UnexpectedValueException);
    },
    'linear delay reaches a cap exactly one millisecond above its initial value' => static function (callable $same): void {
        $backoff = new LinearBackoff(9, 1, 10);
        $same([9, 10, 10], array_map($backoff->delayFor(...), [1, 2, 3]));
    },
    'the first exponential interval preserves the original integer even for fractional growth' => static function (callable $same): void {
        $backoff = new ExponentialBackoff(PHP_INT_MAX - 1, PHP_INT_MAX, 1.5);
        $same(PHP_INT_MAX - 1, $backoff->delayFor(1));
        $same(PHP_INT_MAX, $backoff->delayFor(2));
        $same(PHP_INT_MAX, $backoff->nextDelay(PHP_INT_MAX - 1));
    },
    'a multiplier at the floating representation of PHP_INT_MAX saturates without an unsafe integer cast' => static function (callable $same): void {
        $backoff = new ExponentialBackoff(1, PHP_INT_MAX, (float) PHP_INT_MAX);
        $same(1, $backoff->delayFor(1));
        $same(PHP_INT_MAX, $backoff->delayFor(2));
        $same(PHP_INT_MAX, $backoff->nextDelay(1));
        $same(PHP_INT_MAX, $backoff->delayFor(PHP_INT_MAX));
    },
    'symmetric jitter defaults to 25 percent and uses exact percentage bounds' => static function (callable $same): void {
        $bounds = [];
        $upper = static function (int $min, int $max) use (&$bounds): int {
            $bounds = [$min, $max];
            return $max;
        };
        $same(125, (new SymmetricJitter(randomInt: $upper))->apply(100, 200));
        $same([-25, 25], $bounds);

        foreach ([0, 1, 25, 33, 50, 99, 100] as $percentage) {
            $jitter = new SymmetricJitter($percentage, $upper);
            foreach ([1, 3, 99, 100, 101, 199, 200] as $delay) {
                $radius = intdiv($delay * $percentage, 100);
                $same($delay + $radius, $jitter->apply($delay, 400));
                $same([-$radius, $radius], $bounds);
            }
        }
    },
    'zero underlying delay is valid with both zero and positive decorator caps' => static function (callable $same): void {
        $calls = [];
        $random = static function (int $min, int $max) use (&$calls): int {
            $calls[] = [$min, $max];
            return $min;
        };
        foreach ([0, 10] as $cap) {
            $backoff = new JitteredBackoff(new FixedBackoff(0), new FullJitter($random), $cap);
            $same(0, $backoff->delayFor(1));
        }
        $same([[0, 0], [0, 0]], $calls);
    },
    'a random source cannot invalidate its original bounds by changing its arguments' => static function (callable $same): void {
        $random = static function (int &$min, int &$max): int {
            $min = 100;
            $max = 100;
            return 5;
        };
        $same(5, (new FullJitter($random))->apply(10, 10));
    },
    'decorator propagates a jitter failure unchanged' => static function (callable $same): void {
        $failure = new RuntimeException('jitter failure');
        $jitter = new class($failure) implements JitterInterface {
            public function __construct(private RuntimeException $failure) {}
            public function apply(int $delayMilliseconds, int $maximumDelayMilliseconds): int {
                throw $this->failure;
            }
        };
        $error = null;
        try {
            (new JitteredBackoff(new FixedBackoff(5), $jitter, 10))->delayFor(1);
        } catch (RuntimeException $e) {
            $error = $e;
        }
        $same($failure, $error);
    },
    'fractional products just below the cap are not prematurely saturated' => static function (callable $same): void {
        // The division 8 / 1.5999999999999999 rounds to 5, whereas the product
        // is 7.999999999999999. Per-step and ordinal growth must return 7.
        $below = new ExponentialBackoff(5, 8, 1.5999999999999999);
        $same(7, $below->delayFor(2));
        $same(7, $below->nextDelay(5));

        // The same rounding issue occurs while squaring an exponent factor.
        $squared = new ExponentialBackoff(1, 105, 10.246950765959598);
        $same(104, $squared->delayFor(3));
        $same(105, $squared->delayFor(4));

        // Negative controls: exact boundary, overflow of the cap and a
        // nearby integral factor retain their expected results.
        foreach ([1.6, 1.6000000000000003] as $factor) {
            $atOrAbove = new ExponentialBackoff(5, 8, $factor);
            $same(8, $atOrAbove->delayFor(2));
            $same(8, $atOrAbove->nextDelay(5));
        }
        $same(105, (new ExponentialBackoff(1, 105, 10.25))->delayFor(3));
        $same(100, (new ExponentialBackoff(1, 105, 10.0))->delayFor(3));
    },
    'fractional growth near one preserves adjacent interval order and numerical accuracy' => static function (callable $same): void {
        if (PHP_INT_SIZE !== 8) {
            $strategy = new ExponentialBackoff(1, PHP_INT_MAX, 1.0000000000000002);
            $same(1, $strategy->delayFor(2));
            $same(1, $strategy->delayFor(PHP_INT_MAX));
            return;
        }

        $strategy = new ExponentialBackoff(2273142132684147935, 7891374457335287692, 1.0000000000000002);
        $ordinal = 137438953472;
        $before = $strategy->delayFor($ordinal);
        $after = $strategy->delayFor($ordinal + 1);
        $same(true, $after >= $before);

        // Independent 100-decimal-digit reference for the exact binary64 factor
        // 1 + 2^-52. Allow a few ULPs for conversion, power and multiplication.
        $same(true, abs($before - 2273211504535295907) <= 1024);
        $same(true, abs($after - 2273211504535296412) <= 1024);
        $same($before, $strategy->delayFor($ordinal));

        // Positive floating-point overflow must saturate rather than wrap.
        $same(PHP_INT_MAX, (new ExponentialBackoff(2, PHP_INT_MAX, PHP_FLOAT_MAX))->delayFor(2));
        $same(PHP_INT_MAX, (new ExponentialBackoff(1, PHP_INT_MAX, 1.0000000000000002))->delayFor(PHP_INT_MAX));
    },
    'fractional growth respects the exact integer cap rather than its rounded float representation' => static function (callable $same): void {
        // 1.25 = 5/4 exactly. The expected product is independently
        // calculated in integer arithmetic and is exactly representable.
        $initial = PHP_INT_SIZE === 8 ? 7205759403792800 : 800;
        $product = intdiv($initial, 4) * 5;
        foreach ([$product - 1, $product, $product + 1, $product + 2, PHP_INT_MAX] as $cap) {
            $expected = min($product, $cap);
            $backoff = new ExponentialBackoff($initial, $cap, 1.25);
            $same($expected, $backoff->delayFor(2));
            $same($expected, $backoff->nextDelay($initial));
        }
    },
    'fractional power preserves low exponent bits beyond binary64 integer precision' => static function (callable $same): void {
        if (PHP_INT_SIZE !== 8) {
            $same(1, (new ExponentialBackoff(1, PHP_INT_MAX, 1.0000000000000002))->delayFor(PHP_INT_MAX));
            return;
        }

        $strategy = new ExponentialBackoff(2, PHP_INT_MAX, 1.0000000000000004);
        // Independent 100-digit decimal references for the represented factor.
        // Old pow() conversion loses low exponent bits by rounding to binary64.
        foreach ([
            [90501852455088601, 569789464684963767, 256],
            [96726733226704841, 9042304248705708024, 4096],
        ] as [$ordinal, $reference, $tolerance]) {
            $delay = $strategy->delayFor($ordinal);
            $same(true, abs($delay - $reference) <= $tolerance);
            $same(true, $strategy->delayFor($ordinal + 1) >= $delay);
        }
    },
    'integral exponent saturation shortcuts preserve exact boundary and step results' => static function (callable $same): void {
        $bits = PHP_INT_SIZE * 8;
        foreach ([2, 2.0] as $factor) {
            $backoff = new ExponentialBackoff(1, PHP_INT_MAX, $factor);
            $same(1 << ($bits - 2), $backoff->delayFor($bits - 1));
            $same(PHP_INT_MAX, $backoff->delayFor($bits));
            $same(2, $backoff->nextDelay(1));
            $same(PHP_INT_MAX - 1, $backoff->nextDelay(intdiv(PHP_INT_MAX, 2)));
            $same(PHP_INT_MAX, $backoff->nextDelay(intdiv(PHP_INT_MAX, 2) + 1));
        }

        // Even exponents exercise saturation during squaring, without first
        // multiplying the original interval by the factor.
        foreach ([3, 3.0] as $factor) {
            $same(8, (new ExponentialBackoff(1, 8, $factor))->delayFor(3));
            $same(9, (new ExponentialBackoff(1, 9, $factor))->delayFor(3));
            $same(9, (new ExponentialBackoff(1, 10, $factor))->delayFor(3));
        }
        foreach ([1, 1.0] as $factor) {
            $same(7, (new ExponentialBackoff(7, PHP_INT_MAX, $factor))->delayFor(PHP_INT_MAX));
        }
    },
    'native integer powers and binary shifts saturate at exact boundaries' => static function (callable $same): void {
        $bits = PHP_INT_SIZE * 8;
        foreach ([2, 2.0] as $factor) {
            $same(1 << ($bits - 2), (new ExponentialBackoff(1, PHP_INT_MAX, $factor))->delayFor($bits - 1));
            $same(3 << ($bits - 3), (new ExponentialBackoff(3, PHP_INT_MAX, $factor))->delayFor($bits - 2));
            $same(8, (new ExponentialBackoff(1, 9, $factor))->delayFor(4));
            $same(8, (new ExponentialBackoff(1, 8, $factor))->delayFor(4));
            $same(7, (new ExponentialBackoff(1, 7, $factor))->delayFor(4));
            $same(9, (new ExponentialBackoff(2, 9, $factor))->delayFor(4));
        }
        foreach ([3, 3.0] as $factor) {
            $same(1162261467, (new ExponentialBackoff(1, PHP_INT_MAX, $factor))->delayFor(20));
            $same(1162261466, (new ExponentialBackoff(1, 1162261466, $factor))->delayFor(20));
        }
        $same(PHP_INT_MAX, (new ExponentialBackoff(1, PHP_INT_MAX, PHP_INT_MAX - 1))->delayFor(3));
    },
    'linear cached saturation preserves exact steps and constant delays' => static function (callable $same): void {
        $backoff = new LinearBackoff(initialDelayMilliseconds: 5, incrementMilliseconds: 3, maximumDelayMilliseconds: 12);
        $same([5, 8, 11, 12, 12], array_map($backoff->delayFor(...), [1, 2, 3, 4, PHP_INT_MAX]));
        $same([5, 8, 11, 11], array_map((new LinearBackoff(5, 3, 11))->delayFor(...), [1, 2, 3, 4]));
        $same(4, (new LinearBackoff(4, 0, PHP_INT_MAX))->delayFor(PHP_INT_MAX));
        $same(4, (new LinearBackoff(9, 0, 4))->delayFor(PHP_INT_MAX));
        $same(PHP_INT_MAX - 1, (new LinearBackoff(0, PHP_INT_MAX - 1, PHP_INT_MAX))->delayFor(2));
        $same(PHP_INT_MAX, (new LinearBackoff(0, PHP_INT_MAX - 1, PHP_INT_MAX))->delayFor(3));
    },
    'default and injected random sources preserve singleton and failure semantics' => static function (callable $same): void {
        $same(0, (new FullJitter())->apply(0, 0));
        $same(0, (new EqualJitter())->apply(0, PHP_INT_MAX));
        $same(PHP_INT_MAX, (new SymmetricJitter(0))->apply(PHP_INT_MAX, PHP_INT_MAX));

        $failure = new RuntimeException('singleton callback failure');
        $calls = 0;
        $random = static function (int $minimum, int $maximum) use (&$calls, $failure): never {
            ++$calls;
            throw $failure;
        };
        foreach ([new FullJitter($random), new EqualJitter($random)] as $jitter) {
            $error = null;
            try {
                $jitter->apply(0, 0);
            } catch (RuntimeException $e) {
                $error = $e;
            }
            $same($failure, $error);
        }
        $same(0, (new SymmetricJitter(0, $random))->apply(0, 0));
        $same(2, $calls);
        $error = null;
        try {
            (new SymmetricJitter(0, $random))->apply(1, 1);
        } catch (RuntimeException $e) {
            $error = $e;
        }
        $same($failure, $error);
        $same(3, $calls);
    },
    'exact step floors the represented binary64 factor without changing native step semantics' => static function (callable $same): void {
        $backoff = new ExponentialBackoff(1, PHP_INT_MAX, 1.2);
        $same(11, $backoff->nextDelayExact(currentDelayMilliseconds: 10));
        $same(12, $backoff->nextDelay(10));
        $same(0, $backoff->nextDelayExact(0));
        $same(PHP_INT_MAX, $backoff->nextDelayExact(PHP_INT_MAX));
        $same(22, (new ExponentialBackoff(1, PHP_INT_MAX, 1.15))->nextDelayExact(20));
        $same(12, (new ExponentialBackoff(1, 100, 1.75))->nextDelayExact(7));
        $same(9, (new ExponentialBackoff(1, 100, 1.875))->nextDelayExact(5));
        $same(11, (new ExponentialBackoff(1, 11, 1.75))->nextDelayExact(7));
        $same(7, (new ExponentialBackoff(1, 7, 1.75))->nextDelayExact(6));
        $same(10, (new ExponentialBackoff(1, 10, 1.75))->nextDelayExact(100));
        $same(0, (new ExponentialBackoff(1, 0, 1.25))->nextDelayExact(100));
        $same(8, (new ExponentialBackoff(1, 100, 2))->nextDelayExact(4));
        $same(4, (new ExponentialBackoff(1, 100, 1.0))->nextDelayExact(4));
        $same(1, (new ExponentialBackoff(1, 100, 1.0000000000000002))->nextDelayExact(1));
        $same(PHP_INT_MAX, (new ExponentialBackoff(1, PHP_INT_MAX, PHP_FLOAT_MAX))->nextDelayExact(1));
        $same(PHP_INT_MAX, (new ExponentialBackoff(1, PHP_INT_MAX, (float) PHP_INT_MAX))->nextDelayExact(1));
        $error = null;
        try {
            $backoff->nextDelayExact(-1);
        } catch (Throwable $failure) {
            $error = $failure;
        }
        $same(true, $error instanceof InvalidArgumentException);
        if (PHP_INT_SIZE === 8) {
            $same(13510798882111489, (new ExponentialBackoff(1, PHP_INT_MAX, 1.5))->nextDelayExact(9007199254740993));
            $nearOne = new ExponentialBackoff(1, PHP_INT_MAX, 1.0000000000000002);
            $same(PHP_INT_MAX - 1, $nearOne->nextDelayExact(PHP_INT_MAX - 2048));
            $same(PHP_INT_MAX, $nearOne->nextDelayExact(PHP_INT_MAX - 2047));
        } else {
            $same(PHP_INT_MAX - 1, (new ExponentialBackoff(1, PHP_INT_MAX, 1.0000000000000002))->nextDelayExact(PHP_INT_MAX - 1));
        }
    },
    'exact step preserves zero with huge factors and exact products at saturation boundaries' => static function (callable $same): void {
        foreach ([PHP_FLOAT_MAX, (float) PHP_INT_MAX, PHP_INT_MAX - 1] as $factor) {
            $backoff = new ExponentialBackoff(1, PHP_INT_MAX, $factor);
            $same(0, $backoff->nextDelayExact(0));
        }
        $same(PHP_INT_MAX - 1, (new ExponentialBackoff(1, PHP_INT_MAX, PHP_INT_MAX - 1))->nextDelayExact(1));
        $same(3, (new ExponentialBackoff(1, 100, 1.5))->nextDelayExact(2));
        $same(15, (new ExponentialBackoff(1, 15, 2.5))->nextDelayExact(10));
        $same(20, (new ExponentialBackoff(1, 20, 2.5))->nextDelayExact(10));
        $same(25, (new ExponentialBackoff(1, 30, 2.5))->nextDelayExact(10));

        // Independent, overflow-free integer oracle for exactly represented
        // factors. Exercise both odd/even operands and every fractional bit.
        for ($numerator = 8; $numerator < 32; ++$numerator) {
            for ($current = 0; $current <= 32; ++$current) {
                $expected = intdiv($current * $numerator, 8);
                foreach ([0, max(0, $expected - 1), $expected, $expected + 1, 200] as $cap) {
                    $backoff = new ExponentialBackoff(1, $cap, $numerator / 8.0);
                    $same(min($cap, $expected), $backoff->nextDelayExact($current));
                }
            }
        }
    },
    'exact fractional limb multiplication handles carries across all native integer words' => static function (callable $same): void {
        // Reference values independently calculated using exact rational arithmetic.
        $vectors = [
            [67108863, 1.9999999999999998, 134217725],
            [1073741823, 1.9999999999999998, 2147483645],
            [1073741823, 1.9999999850988388, 2147483630],
            [1073741823, 1.0000000149011612, 1073741838],
            [1073741823, 1.0000000149011614, 1073741839],
            [1073741823, 1.500000014901161, 1610612750],
        ];
        if (PHP_INT_SIZE === 8) {
            $vectors[] = [4611686018427387903, 1.9999999999999998, 9223372036854774782];
            $vectors[] = [4611686018427387903, 1.9999999850988388, 9223371968135299070];
            $vectors[] = [4611686018427387903, 1.000000014901161, 4611686087146863614];
            $vectors[] = [4611686018427387903, 1.0000000149011612, 4611686087146864638];
            $vectors[] = [4611686018427387903, 1.0000000149011614, 4611686087146865662];
            $vectors[] = [2310346608908173311, 1.5000000149011614, 3465519947789107712];
            $vectors[] = [2310346608908173311, 1.5, 3465519913362259966];
            $vectors[] = [2310346608908173311, 1.0000000000000002, 2310346608908173824];
        }

        foreach ($vectors as [$initial, $factor, $expected]) {
            foreach ([$expected - 1, $expected, $expected + 1, PHP_INT_MAX] as $cap) {
                $backoff = new ExponentialBackoff(1, $cap, $factor);
                $same(min($cap, $expected), $backoff->nextDelayExact($initial));
            }
        }
    },
    'fractional exponent retains odd low bits immediately above the binary64 integer boundary' => static function (callable $same): void {
        if (PHP_INT_SIZE !== 8) {
            $same(1, (new ExponentialBackoff(1, PHP_INT_MAX, 1.0000000000000036))->delayFor(PHP_INT_MAX));
            return;
        }

        // 1 + 16 * 2^-52. Losing a single exponent bit here produces
        // an error larger than the four-ULP tolerance, unlike some vectors
        // using only the two closest binary64 values above one.
        $backoff = new ExponentialBackoff(1000, PHP_INT_MAX, 1.0000000000000036);
        foreach ([
            [9007199254740993, 78962960182676206],
            [9007199254740994, 78962960182676487],
            [9007199254743040, 78962960183250457],
            [9007199254743042, 78962960183251018],
        ] as [$ordinal, $expected]) {
            $same(true, abs($backoff->delayFor($ordinal) - $expected) <= 64);
            $same(true, $backoff->delayFor($ordinal + 1) >= $backoff->delayFor($ordinal));
        }
    },
    'exact step agrees at the transition from one to multiple delay limbs' => static function (callable $same): void {
        // Independent rational references for the actual binary64 factors.
        // Include both short and long numerators, a non-unit integer part,
        // and a fraction just below the next integer.
        $vectors = [
            [1.2, [80530634, 80530635, 80530636, 80530637, 80530639]],
            [1.0000000149011614, [67108862, 67108863, 67108865, 67108866, 67108867]],
            [1.9999999999999998, [134217723, 134217725, 134217727, 134217729, 134217731]],
            [1.25, [83886077, 83886078, 83886080, 83886081, 83886082]],
            [2.1, [140928610, 140928612, 140928614, 140928616, 140928618]],
            [1.0000000000000002, [67108862, 67108863, 67108864, 67108865, 67108866]],
        ];
        foreach ($vectors as [$factor, $expected]) {
            $backoff = new ExponentialBackoff(1, PHP_INT_MAX, $factor);
            foreach ($expected as $index => $delay) {
                $current = 67108862 + $index;
                $same($delay, $backoff->nextDelayExact($current));
                foreach ([$delay - 1, $delay, $delay + 1] as $cap) {
                    $same(min($cap, $delay), (new ExponentialBackoff(1, $cap, $factor))->nextDelayExact($current));
                }
            }
        }
    },
];
