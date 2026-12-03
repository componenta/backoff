<?php

declare(strict_types=1);

use Componenta\Backoff\FixedBackoff;
use Componenta\Backoff\JitterInterface;
use Componenta\Backoff\JitteredBackoff;
use Componenta\Backoff\SymmetricJitter;
use Componenta\Backoff\TruncatedSymmetricJitter;

return [
    'truncated symmetric jitter samples each feasible offset exactly once at the cap' => static function (callable $same): void {
        $draw = 0;
        $bounds = [];
        $random = static function (int $minimum, int $maximum) use (&$draw, &$bounds): int {
            $bounds = [$minimum, $maximum];
            return $draw;
        };
        $jitter = new TruncatedSymmetricJitter(randomInt: $random);
        $same(true, $jitter instanceof JitterInterface);
        $counts = [];
        for ($draw = -25; $draw <= 0; ++$draw) {
            $result = $jitter->apply(delayMilliseconds: 100, maximumDelayMilliseconds: 100);
            $same([-25, 0], $bounds);
            $counts[$result] = ($counts[$result] ?? 0) + 1;
        }
        $same(array_fill_keys(range(75, 100), 1), $counts);

        // The original clipping strategy deliberately has a different law.
        $legacy = new SymmetricJitter(25, $random);
        $counts = [];
        for ($draw = -25; $draw <= 25; ++$draw) {
            $result = $legacy->apply(100, 100);
            $counts[$result] = ($counts[$result] ?? 0) + 1;
        }
        $same(26, $counts[100]);
    },
    'truncated symmetric jitter matches exact independent bounds and draws' => static function (callable $same): void {
        $draw = 0;
        $bounds = [];
        $random = static function (int $minimum, int $maximum) use (&$draw, &$bounds): int {
            $bounds[] = [$minimum, $maximum];
            return $draw;
        };
        foreach ([0, 1, 25, 33, 50, 99, 100] as $percentage) {
            $jitter = new TruncatedSymmetricJitter($percentage, $random);
            foreach ([0, 1, 3, 17, 99, 100, 101] as $delay) {
                $radius = intdiv($delay * $percentage, 100);
                foreach (array_unique([$delay, $delay + 1, $delay + $radius, $delay + $radius + 1]) as $cap) {
                    $lower = -$radius;
                    $upper = min($radius, $cap - $delay);
                    foreach (array_unique([$lower, $upper, intdiv($lower + $upper, 2)]) as $draw) {
                        $bounds = [];
                        $same($delay + $draw, $jitter->apply($delay, $cap));
                        $same($delay === 0 ? [] : [[$lower, $upper]], $bounds);
                    }
                }
            }
        }

        $same(0, (new TruncatedSymmetricJitter(100, static fn (int $lo, int $hi): int => $lo))->apply(PHP_INT_MAX, PHP_INT_MAX));
        $same(PHP_INT_MAX, (new TruncatedSymmetricJitter(100, static fn (int $lo, int $hi): int => $hi))->apply(PHP_INT_MAX, PHP_INT_MAX));
        $same(PHP_INT_MAX, (new TruncatedSymmetricJitter(100, static fn (int $lo, int $hi): int => $hi))->apply(PHP_INT_MAX - 1, PHP_INT_MAX));
        $same(PHP_INT_MAX - intdiv(PHP_INT_MAX, 4), (new TruncatedSymmetricJitter(25, static fn (int $lo, int $hi): int => $lo))->apply(PHP_INT_MAX, PHP_INT_MAX));
        $value = (new TruncatedSymmetricJitter(100))->apply(PHP_INT_MAX, PHP_INT_MAX);
        $same(true, 0 <= $value && $value <= PHP_INT_MAX);
    },
    'truncated symmetric jitter validates inputs and preserves callback contracts' => static function (callable $same): void {
        $failure = static function (callable $call): Throwable {
            try {
                $call();
            } catch (Throwable $e) {
                return $e;
            }
            throw new LogicException('Expected an exception.');
        };
        foreach ([-1, 101, PHP_INT_MIN, PHP_INT_MAX] as $percentage) {
            $same(true, $failure(static fn () => new TruncatedSymmetricJitter($percentage)) instanceof InvalidArgumentException);
        }
        $calls = 0;
        $error = new RuntimeException('source failure');
        $jitter = new TruncatedSymmetricJitter(0, static function () use (&$calls, $error): never {
            ++$calls;
            throw $error;
        });
        foreach ([[-1, 10], [0, -1], [11, 10]] as [$delay, $cap]) {
            $same(true, $failure(static fn () => $jitter->apply($delay, $cap)) instanceof InvalidArgumentException);
        }
        $same(0, $calls);
        $same(0, $jitter->apply(0, 0));
        $same(0, $calls);
        $same($error, $failure(static fn () => $jitter->apply(1, 1)));
        $same(1, $calls);

        foreach ([-26, 1, '0', 0.0, null, false, []] as $result) {
            $invalid = new TruncatedSymmetricJitter(25, static fn () => $result);
            $same(true, $failure(static fn () => $invalid->apply(100, 100)) instanceof UnexpectedValueException);
        }
        $mutating = new TruncatedSymmetricJitter(25, static function (int &$lo, int &$hi): int {
            $hi = 50;
            return $hi;
        });
        $same(true, $failure(static fn () => $mutating->apply(100, 100)) instanceof UnexpectedValueException);

        $decorator = new JitteredBackoff(new FixedBackoff(100), new TruncatedSymmetricJitter(25, static fn (int $lo, int $hi): int => $lo), 80);
        $same(60, $decorator->delayFor(1));
    },
];
