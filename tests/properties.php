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
    'linear backoff agrees with an independent bounded arithmetic reference' => static function (callable $same): void {
        foreach ([0, 1, 3, 17] as $initial) {
            foreach ([0, 1, 4, 11] as $increment) {
                foreach ([0, 1, 4, 10, 100] as $cap) {
                    $backoff = new LinearBackoff($initial, $increment, $cap);
                    // All products here fit into an integer, so the reference
                    // needs no overflow logic from the implementation.
                    foreach ([1, 2, 3, 8, 20] as $ordinal) {
                        $same(min($cap, $initial + $increment * ($ordinal - 1)), $backoff->delayFor($ordinal));
                    }
                }
            }
        }
    },
    'each possible jitter draw produces the intended discrete distribution' => static function (callable $same): void {
        $draw = 0;
        $bounds = [];
        $source = static function (int $minimum, int $maximum) use (&$draw, &$bounds): int {
            $bounds = [$minimum, $maximum];
            return $draw;
        };

        // Exhaustively enumerate the uniform source's small integer domains.
        // This tests the transformation, not the statistical quality of an RNG.
        $scenarios = [
            [new FullJitter($source), 5, 9, 0, 5, [0 => 1, 1 => 1, 2 => 1, 3 => 1, 4 => 1, 5 => 1]],
            [new EqualJitter($source), 5, 9, 2, 5, [2 => 1, 3 => 1, 4 => 1, 5 => 1]],
            [new SymmetricJitter(50, $source), 8, 12, -4, 4, [4 => 1, 5 => 1, 6 => 1, 7 => 1, 8 => 1, 9 => 1, 10 => 1, 11 => 1, 12 => 1]],
            [new SymmetricJitter(50, $source), 8, 9, -4, 4, [4 => 1, 5 => 1, 6 => 1, 7 => 1, 8 => 1, 9 => 4]],
        ];
        foreach ($scenarios as [$jitter, $delay, $cap, $minimum, $maximum, $expected]) {
            $counts = [];
            // The ordered expansion of the reference histogram also checks
            // each draw-to-result mapping, not just aggregate frequencies.
            $reference = [];
            foreach ($expected as $value => $count) {
                for ($i = 0; $i < $count; ++$i) {
                    $reference[] = $value;
                }
            }

            for ($draw = $minimum; $draw <= $maximum; ++$draw) {
                $value = $jitter->apply($delay, $cap);
                $same([$minimum, $maximum], $bounds);
                $same($reference[$draw - $minimum], $value);
                $counts[$value] = ($counts[$value] ?? 0) + 1;
            }
            ksort($counts);
            $same($expected, $counts);
        }
    },
    'the default random source supports the entire signed integer jitter range' => static function (callable $same): void {
        foreach ([new FullJitter(), new EqualJitter(), new SymmetricJitter(100)] as $jitter) {
            // No test expects a particular random result, or that all outcomes
            // occur. The maximum supported domain must always be accepted.
            $value = $jitter->apply(PHP_INT_MAX, PHP_INT_MAX);
            $minimum = $jitter instanceof EqualJitter ? intdiv(PHP_INT_MAX, 2) : 0;
            $same(true, $value >= $minimum && $value <= PHP_INT_MAX);
        }
    },
    'malformed adjacent random values are rejected rather than clipped' => static function (callable $same): void {
        $draw = 0;
        $source = static function (int $minimum, int $maximum) use (&$draw): int {
            return $draw;
        };
        foreach ([
            [new FullJitter($source), -1, 11],
            [new EqualJitter($source), 4, 11],
            [new SymmetricJitter(25, $source), -3, 3],
        ] as [$jitter, $below, $above]) {
            foreach ([$below, $above] as $invalid) {
                $draw = $invalid;
                $error = null;
                try {
                    $jitter->apply(10, 20);
                } catch (Throwable $failure) {
                    $error = $failure;
                }
                $same(true, $error instanceof UnexpectedValueException);
            }
        }
    },
    'rejected base results do not delegate to a stateful jitter' => static function (callable $same): void {
        $base = new class implements BackoffInterface {
            public function delayFor(int $retryOrdinal): int { return -1; }
        };
        $jitter = new class implements JitterInterface {
            public int $calls = 0;
            public function apply(int $delayMilliseconds, int $maximumDelayMilliseconds): int
            {
                ++$this->calls;
                return 0;
            }
        };
        $error = null;
        try {
            (new JitteredBackoff($base, $jitter, 10))->delayFor(1);
        } catch (Throwable $failure) {
            $error = $failure;
        }
        $same(true, $error instanceof UnexpectedValueException);
        $same(0, $jitter->calls);
    },
    'reentrant random callbacks do not replace outer bounds or retained configuration' => static function (callable $same): void {
        $jitter = null;
        $nested = false;
        $innerResult = null;
        $jitter = new FullJitter(static function (int $minimum, int $maximum) use (&$jitter, &$nested, &$innerResult): int {
            if (!$nested) {
                $nested = true;
                $innerResult = $jitter->apply(2, 3);
                $nested = false;
            }
            return $maximum;
        });
        $same(10, $jitter->apply(10, 20));
        $same(2, $innerResult);
        $same(5, $jitter->apply(5, 20));
        $same(2, $innerResult);
    },
    'large integer powers agree with independently calculated exact reference values' => static function (callable $same): void {
        // Values calculated using arbitrary-precision integer arithmetic,
        // independent of PHP's exponentiation and the implementation's cap logic.
        $vectors = [
            [1, 3, 20, 1162261467],
            [3, 7, 11, 847425747],
            [1, 17, 8, 410338673],
            [1, 2147483647, 2, 2147483647],
        ];

        if (PHP_INT_SIZE === 8) {
            $vectors[] = [3, 3, 39, 4052555153018976267];
            $vectors[] = [17, 5, 25, 1013278961181640625];
            $vectors[] = [9007199254740993, 31, 2, 279223176896970783];
            $vectors[] = [1, 9007199254740993, 2, 9007199254740993];
        }

        foreach ($vectors as [$initial, $factor, $ordinal, $expected]) {
            // The integral float path has the same contract whenever the
            // factor itself is exactly representable as a float.
            $multipliers = [$factor];
            if ($factor <= 2147483647) {
                $multipliers[] = (float) $factor;
            }

            $caps = [$expected - 1, $expected, PHP_INT_MAX];
            if ($expected < PHP_INT_MAX) {
                $caps[] = $expected + 1;
            }

            foreach ($multipliers as $multiplier) {
                foreach (array_unique($caps) as $cap) {
                    $backoff = new ExponentialBackoff($initial, $cap, $multiplier);
                    $same(min($expected, $cap), $backoff->delayFor($ordinal));

                    // A cap close to the reference value must be reached by
                    // the next interval. Do not assume the largest cap is reached.
                    if ($cap <= $expected || ($expected < PHP_INT_MAX && $cap === $expected + 1)) {
                        $same($cap, $backoff->delayFor($ordinal + 1));
                    }
                    if ($ordinal === 2) {
                        $same(min($expected, $cap), $backoff->nextDelay($initial));
                    }
                }
            }
        }
    },
];
