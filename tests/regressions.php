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
];
