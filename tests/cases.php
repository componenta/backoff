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

$failure = static function (callable $call): Throwable {
    try {
        $call();
    } catch (Throwable $e) {
        return $e;
    }
    throw new LogicException('Expected an exception.');
};
$min = static fn (int $min, int $max): int => $min;
$max = static fn (int $min, int $max): int => $max;

$cases = [
    'fixed and linear sequences, zero and cap' => static function (callable $same): void {
        $same([25, 25, 25], array_map((new FixedBackoff(25))->delayFor(...), [1, 2, PHP_INT_MAX]));
        $same([10, 17, 24, 25, 25], array_map((new LinearBackoff(10, 7, 25))->delayFor(...), [1, 2, 3, 4, PHP_INT_MAX]));
        $same(0, (new FixedBackoff(0))->delayFor(1));
        $same(5, (new LinearBackoff(9, 1, 5))->delayFor(1));
        $same(4, (new LinearBackoff(4, 0, 5))->delayFor(PHP_INT_MAX));
        $same(0, (new LinearBackoff(1, 2, 0))->delayFor(PHP_INT_MAX));
        $same(PHP_INT_MAX - 1, (new LinearBackoff(1, 1, PHP_INT_MAX))->delayFor(PHP_INT_MAX - 1));
        $same(PHP_INT_MAX, (new LinearBackoff(2, PHP_INT_MAX, PHP_INT_MAX))->delayFor(2));
    },
    'exponential formula, fractional growth and separate iterative rounding' => static function (callable $same): void {
        $same([100, 200, 400, 750, 750], array_map((new ExponentialBackoff(100, 750))->delayFor(...), [1, 2, 3, 4, 5]));
        $backoff = new ExponentialBackoff(3, 100, 1.5);
        $same([3, 4, 6, 10], array_map($backoff->delayFor(...), [1, 2, 3, 4]));
        $steps = [$backoff->delayFor(1)];
        for ($i = 0; $i < 3; ++$i) {
            $steps[] = $backoff->nextDelay($steps[$i]);
        }
        $same([3, 4, 6, 9], $steps);
        $same(100, $backoff->nextDelay(99));
        $same(0, $backoff->nextDelay(0));
        $same(100, $backoff->nextDelay(PHP_INT_MAX));
        $same(1, (new ExponentialBackoff(1, 100, 1.01))->nextDelay(1));
    },
    'exponential exact integer arithmetic and saturation' => static function (callable $same): void {
        $backoff = new ExponentialBackoff(1, PHP_INT_MAX);
        $same(intdiv(PHP_INT_MAX, 2) + 1, $backoff->delayFor(PHP_INT_SIZE * 8 - 1));
        $same(PHP_INT_MAX, $backoff->delayFor(PHP_INT_SIZE * 8));
        $same(PHP_INT_MAX, $backoff->delayFor(PHP_INT_MAX));
        $same(PHP_INT_MAX - 1, (new ExponentialBackoff(PHP_INT_MAX - 1, PHP_INT_MAX, 1.0))->delayFor(PHP_INT_MAX));
        $same(PHP_INT_MAX - 1, (new ExponentialBackoff(intdiv(PHP_INT_MAX, 2), PHP_INT_MAX))->delayFor(2));
        $same(PHP_INT_MAX, (new ExponentialBackoff(PHP_INT_MAX - 1, PHP_INT_MAX, 1.5))->delayFor(2));
        $same(1000, (new ExponentialBackoff(2, 1000, PHP_FLOAT_MAX))->delayFor(2));
        // At the 32-bit maximum ordinal, this factor is still too close to
        // one for the interval to grow by a whole millisecond.
        $same(2, (new ExponentialBackoff(2, 1000, 1.0000000000000002))->delayFor(2147483647));
        if (PHP_INT_SIZE === 8) {
            $same(1000, (new ExponentialBackoff(2, 1000, 1.0000000000000002))->delayFor(PHP_INT_MAX));
        }
        $same(0, (new ExponentialBackoff(0, PHP_INT_MAX))->delayFor(PHP_INT_MAX));
        $same(0, (new ExponentialBackoff(5, 0))->delayFor(PHP_INT_MAX));
        $same(4, (new ExponentialBackoff(5, 4))->delayFor(PHP_INT_MAX));
    },
    'invalid configuration and ordinals' => static function (callable $same) use ($failure): void {
        foreach ([static fn () => new FixedBackoff(-1), static fn () => new LinearBackoff(-1, 1, 1), static fn () => new LinearBackoff(1, -1, 1), static fn () => new LinearBackoff(1, 1, -1), static fn () => new ExponentialBackoff(-1, 1), static fn () => new ExponentialBackoff(1, -1), static fn () => new SymmetricJitter(-1), static fn () => new SymmetricJitter(101), static fn () => (new ExponentialBackoff(1, 2))->nextDelay(-1), static fn () => new JitteredBackoff(new FixedBackoff(1), new FullJitter(), -1)] as $call) {
            $same(true, $failure($call) instanceof InvalidArgumentException);
        }
        foreach ([0.99, INF, -INF, NAN] as $multiplier) {
            $same(true, $failure(static fn () => new ExponentialBackoff(1, 2, $multiplier)) instanceof InvalidArgumentException);
        }
        foreach ([new FixedBackoff(1), new LinearBackoff(1, 1, 2), new ExponentialBackoff(1, 2), new JitteredBackoff(new FixedBackoff(1), new FullJitter(), 2)] as $backoff) {
            foreach ([0, -1, PHP_INT_MIN] as $ordinal) {
                $same(true, $failure(static fn () => $backoff->delayFor($ordinal)) instanceof InvalidArgumentException);
            }
        }
    },
    'full and equal jitter inclusive bounds including zero' => static function (callable $same) use ($min, $max): void {
        $bounds = [];
        $full = new FullJitter(static function (int $lo, int $hi) use (&$bounds): int {
            $bounds[] = [$lo, $hi];
            return intdiv($hi, 2);
        });
        $same(50, $full->apply(100, 200));
        $same(0, $full->apply(0, 0));
        $same([[0, 100], [0, 0]], $bounds);
        $same(0, (new FullJitter($min))->apply(PHP_INT_MAX, PHP_INT_MAX));
        $same(PHP_INT_MAX, (new FullJitter($max))->apply(PHP_INT_MAX, PHP_INT_MAX));
        $same(2, (new EqualJitter($min))->apply(5, 10));
        $same(5, (new EqualJitter($max))->apply(5, 10));
        $same(0, (new EqualJitter($max))->apply(0, 0));
    },
    'symmetric jitter samples signed range then clamps without overflow' => static function (callable $same) use ($min, $max): void {
        $bounds = [];
        $jitter = new SymmetricJitter(25, static function (int $lo, int $hi) use (&$bounds): int {
            $bounds[] = [$lo, $hi];
            return $hi;
        });
        $same(125, $jitter->apply(101, 125));
        $same(3, $jitter->apply(3, 10));
        $same(0, $jitter->apply(0, 10));
        $same([[-25, 25], [0, 0]], $bounds);
        $same(76, (new SymmetricJitter(25, $min))->apply(101, 200));
        $same(126, (new SymmetricJitter(25, $max))->apply(101, 200));
        $same(PHP_INT_MAX, (new SymmetricJitter(100, $max))->apply(PHP_INT_MAX, PHP_INT_MAX));
        $same(0, (new SymmetricJitter(100, $min))->apply(PHP_INT_MAX, PHP_INT_MAX));
        $same(PHP_INT_MAX - intdiv(PHP_INT_MAX, 4), (new SymmetricJitter(25, $min))->apply(PHP_INT_MAX, PHP_INT_MAX));
        $same(7, (new SymmetricJitter(0, $max))->apply(7, 10));
    },
    'invalid jitter input and malformed random callback outputs' => static function (callable $same) use ($failure): void {
        foreach ([FullJitter::class, EqualJitter::class, SymmetricJitter::class] as $class) {
            $make = static fn (callable $random): JitterInterface => $class === SymmetricJitter::class ? new SymmetricJitter(25, $random) : new $class($random);
            foreach ([[-1, 100], [1, -1], [101, 100]] as [$delay, $cap]) {
                $same(true, $failure(static fn () => $make(static fn () => throw new LogicException('RNG must not run'))->apply($delay, $cap)) instanceof InvalidArgumentException);
            }
            foreach (['50', 50.0, true, null, [], PHP_INT_MIN, PHP_INT_MAX] as $result) {
                $same(true, $failure(static fn () => $make(static fn () => $result)->apply(100, 200)) instanceof UnexpectedValueException);
            }
        }
        $same(true, $failure(static fn () => (new FullJitter(static function (int &$lo, int &$hi): int { $hi = 1000; return 1000; }))->apply(100, 200)) instanceof UnexpectedValueException);
        $error = new RuntimeException('random failure');
        $same($error, $failure(static fn () => (new FullJitter(static fn () => throw $error))->apply(100, 200)));
    },
    'decorator composes strategies, clamps base and rejects bad collaborators' => static function (callable $same) use ($failure, $max): void {
        $backoff = new JitteredBackoff(new ExponentialBackoff(100, 750), new FullJitter($max), 750);
        $same([100, 200, 400, 750, 750], array_map($backoff->delayFor(...), [1, 2, 3, 4, 5]));
        $same(50, (new JitteredBackoff(new FixedBackoff(100), new FullJitter($max), 50))->delayFor(1));
        $badBackoff = new class implements BackoffInterface { public function delayFor(int $retryOrdinal): int { return -1; } };
        $same(true, $failure(static fn () => (new JitteredBackoff($badBackoff, new FullJitter(), 10))->delayFor(1)) instanceof UnexpectedValueException);
        foreach ([-1, 11] as $result) {
            $badJitter = new class($result) implements JitterInterface {
                public function __construct(private int $result) {}
                public function apply(int $delayMilliseconds, int $maximumDelayMilliseconds): int { return $this->result; }
            };
            $same(true, $failure(static fn () => (new JitteredBackoff(new FixedBackoff(5), $badJitter, 10))->delayFor(1)) instanceof UnexpectedValueException);
        }
        $spy = new class implements BackoffInterface { public function delayFor(int $retryOrdinal): int { throw new LogicException('Must not delegate'); } };
        $same(true, $failure(static fn () => (new JitteredBackoff($spy, new FullJitter(), 10))->delayFor(0)) instanceof InvalidArgumentException);
    },
    'bounded default randomness and small exact mathematical reference' => static function (callable $same): void {
        for ($i = 0; $i < 32; ++$i) {
            $value = (new FullJitter())->apply(10, 10);
            $same(true, $value >= 0 && $value <= 10);
        }
        foreach ([0, 1, 3, 11] as $initial) {
            foreach ([0, 1, 5, 100, 1000] as $cap) {
                foreach ([1, 2, 3, 4] as $factor) {
                    $strategy = new ExponentialBackoff($initial, $cap, (float) $factor);
                    for ($n = 1; $n <= 8; ++$n) {
                        $same(min($cap, $initial * $factor ** ($n - 1)), $strategy->delayFor($n));
                    }
                }
            }
        }
    },
];

foreach (['regressions.php', 'contracts.php', 'properties.php', 'truncated.php'] as $file) {
    $additional = require __DIR__ . '/' . $file;
    $duplicates = array_intersect_key($cases, $additional);
    if ($duplicates !== []) {
        throw new LogicException('Duplicate test case: ' . array_key_first($duplicates));
    }

    $cases += $additional;
}

return $cases;
