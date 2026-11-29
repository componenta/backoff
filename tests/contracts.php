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
    'each backoff implementation satisfies the same ordinal and nonnegative result contract' => static function (callable $same): void {
        $upper = static fn (int $minimum, int $maximum): int => $maximum;
        $strategies = [
            new FixedBackoff(PHP_INT_MAX),
            new LinearBackoff(0, 1, PHP_INT_MAX),
            new ExponentialBackoff(1, PHP_INT_MAX, 1.25),
            new JitteredBackoff(new FixedBackoff(PHP_INT_MAX), new FullJitter($upper), PHP_INT_MAX),
        ];

        $calculate = static fn (BackoffInterface $strategy, int $ordinal): int => $strategy->delayFor(retryOrdinal: $ordinal);
        foreach ($strategies as $strategy) {
            foreach ([1, 2, 3, PHP_INT_MAX] as $ordinal) {
                $same(true, $calculate($strategy, $ordinal) >= 0);
            }
            foreach ([0, -1, PHP_INT_MIN] as $ordinal) {
                $error = null;
                try {
                    $calculate($strategy, $ordinal);
                } catch (Throwable $failure) {
                    $error = $failure;
                }
                $same(true, $error instanceof InvalidArgumentException);
            }
        }
    },
    'the outer decorator cap is authoritative even when its inner cap is different' => static function (callable $same): void {
        $upper = static fn (int $minimum, int $maximum): int => $maximum;
        $base = new ExponentialBackoff(10, 10);
        $jitter = new SymmetricJitter(100, $upper);
        $same(20, (new JitteredBackoff($base, $jitter, 20))->delayFor(1));
        $same(10, (new JitteredBackoff($base, $jitter, 10))->delayFor(1));
        $same(5, (new JitteredBackoff($base, $jitter, 5))->delayFor(1));
        $same(10, $base->delayFor(1));
    },
    'jitter implementations obey the shared result bound but have distinct singleton effects' => static function (callable $same): void {
        $bounds = [];
        $upper = static function (int $minimum, int $maximum) use (&$bounds): int {
            $bounds[] = [$minimum, $maximum];
            return $maximum;
        };

        $apply = static fn (JitterInterface $jitter, int $delay, int $cap): int => $jitter->apply(
            delayMilliseconds: $delay,
            maximumDelayMilliseconds: $cap,
        );

        $full = new FullJitter($upper);
        $equal = new EqualJitter($upper);
        $symmetric = new SymmetricJitter(0, $upper);
        foreach ([$full, $equal, $symmetric] as $jitter) {
            $same(0, $apply($jitter, 0, 10));
            $same(1, $apply($jitter, 1, 10));
        }
        $same([[0, 0], [0, 1], [0, 0], [0, 1], [0, 0]], $bounds);
        $same(0, (new EqualJitter(static fn (int $minimum, int $maximum): int => $minimum))->apply(1, 10));
    },
    'retained collaborators share state and a rejected callback result does not roll it back' => static function (callable $same): void {
        $source = new class {
            public int $calls = 0;
            public function __invoke(int $minimum, int $maximum): int
            {
                return match (++$this->calls) {
                    1 => $maximum + 1,
                    2 => $minimum,
                    default => $maximum,
                };
            }
        };

        $jitter = new FullJitter($source);
        $first = new JitteredBackoff(new FixedBackoff(10), $jitter, 10);
        $second = new JitteredBackoff(new FixedBackoff(20), $jitter, 20);
        try {
            $first->delayFor(1);
            throw new LogicException('Invalid source result was accepted.');
        } catch (UnexpectedValueException) {
            $same(1, $source->calls);
        }
        $same(0, $second->delayFor(1));
        $same(10, $first->delayFor(1));
        $same(3, $source->calls);
    },
    'integer growth and percentage bounds remain exact at legacy float precision boundaries' => static function (callable $same): void {
        if (PHP_INT_SIZE !== 8) {
            $start = intdiv(PHP_INT_MAX, 3);
            $backoff = new ExponentialBackoff($start, PHP_INT_MAX, 3.0);
            $same($start * 3, $backoff->delayFor(2));
            $same($start * 3, $backoff->nextDelay($start));
            $same(PHP_INT_MAX, $backoff->delayFor(3));
            return;
        }

        $queue = new ExponentialBackoff(9007199254740993, PHP_INT_MAX, 2.0);
        $same(18014398509481986, $queue->delayFor(2));

        // These values are within CQRS Retry's safe millisecond-to-microsecond range.
        $cap = intdiv(PHP_INT_MAX, 1000);
        $cqrs = new ExponentialBackoff(3002399751580331, $cap, 3.0);
        $same(9007199254740993, $cqrs->nextDelay(3002399751580331));

        $bounds = [];
        $symmetric = new SymmetricJitter(25, static function (int $minimum, int $maximum) use (&$bounds): int {
            $bounds = [$minimum, $maximum];
            return $minimum;
        });
        $same(6755399441055747, $symmetric->apply(9007199254740995, $cap));
        $same([-2251799813685248, 2251799813685248], $bounds);
    },
];
