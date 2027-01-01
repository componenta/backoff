<?php

declare(strict_types=1);

namespace Componenta\Backoff\Benchmarks;

use Componenta\Backoff\EqualJitter;
use Componenta\Backoff\ExponentialBackoff;
use Componenta\Backoff\FixedBackoff;
use Componenta\Backoff\FullJitter;
use Componenta\Backoff\JitteredBackoff;
use Componenta\Backoff\LinearBackoff;
use Componenta\Backoff\SymmetricJitter;
use Componenta\Backoff\TruncatedSymmetricJitter;
use PhpBench\Attributes as Bench;

#[Bench\Revs(1000)]
#[Bench\Iterations(5)]
final class BackoffBench
{
    private FixedBackoff $fixed;
    private LinearBackoff $linear;
    private ExponentialBackoff $integer;
    private ExponentialBackoff $fractional;
    private ExponentialBackoff $integerNonBinary;
    private ExponentialBackoff $longMantissa;
    private ExponentialBackoff $wideLongMantissa;
    private FullJitter $customJitter;
    private JitteredBackoff $jittered;
    private ExponentialBackoff $nearOne;
    private FullJitter $full;
    private EqualJitter $equal;
    private SymmetricJitter $symmetric;
    private TruncatedSymmetricJitter $truncated;

    public function __construct()
    {
        $this->fixed = new FixedBackoff(100);
        $this->linear = new LinearBackoff(100, 50, 30000);
        $this->integer = new ExponentialBackoff(100, 30000);
        $this->fractional = new ExponentialBackoff(100, 30000, 1.25);
        $this->integerNonBinary = new ExponentialBackoff(100, 30000, 3);
        $this->longMantissa = new ExponentialBackoff(100, 30000, 1.2);
        $this->wideLongMantissa = new ExponentialBackoff(100, PHP_INT_MAX, 1.2);
        $this->customJitter = new FullJitter(static fn (int $minimum, int $maximum): int => $minimum);
        $this->jittered = new JitteredBackoff($this->integer, new FullJitter(), 30000);
        $this->nearOne = new ExponentialBackoff(1, PHP_INT_MAX, 1.0000000000000002);
        $this->full = new FullJitter();
        $this->equal = new EqualJitter();
        $this->symmetric = new SymmetricJitter(25);
        $this->truncated = new TruncatedSymmetricJitter(25);

        // Attempt five has an unjittered delay of 100 * 2^4 milliseconds.
        foreach ([
            'benchFullJitterOnly' => [0, 1000],
            'benchEqualJitter' => [500, 1000],
            'benchSymmetricJitterAtCap' => [22500, 30000],
            'benchTruncatedSymmetricJitterAtCap' => [22500, 30000],
            'benchFullJitter' => [0, 1600],
        ] as $subject => [$minimum, $maximum]) {
            for ($sample = 0; $sample < 8; ++$sample) {
                $delay = $this->$subject();
                if ($delay < $minimum || $delay > $maximum) {
                    throw new \RuntimeException("$subject produced $delay outside [$minimum, $maximum].");
                }
            }
        }
    }

    public function benchIntegerNonBinary(): void
    {
        $this->integerNonBinary->delayFor(5);
    }

    public function benchLinearSaturated(): void
    {
        $this->linear->delayFor(PHP_INT_MAX);
    }

    public function benchFractionalStep(): void
    {
        $this->fractional->nextDelay(100);
    }

    public function benchExactFractionalStep(): void
    {
        $this->fractional->nextDelayExact(100);
    }

    public function benchExactLongMantissaStep(): void
    {
        $this->longMantissa->nextDelayExact(100);
    }

    public function benchExactMultiLimbStep(): void
    {
        $this->wideLongMantissa->nextDelayExact(intdiv(PHP_INT_MAX, 3));
    }

    public function benchCustomJitter(): void
    {
        $this->customJitter->apply(1000, 30000);
    }

    public function benchLinearConstruction(): void
    {
        new LinearBackoff(100, 50, 30000);
    }

    public function benchExponentialConstruction(): void
    {
        new ExponentialBackoff(100, 30000);
    }

    public function benchFixed(): void
    {
        $this->fixed->delayFor(5);
    }

    public function benchLinear(): void
    {
        $this->linear->delayFor(5);
    }

    public function benchExponential(): void
    {
        $this->integer->delayFor(5);
    }

    public function benchIntegerStep(): void
    {
        $this->integer->nextDelay(100);
    }

    public function benchIntegerExtremeOrdinal(): void
    {
        $this->integer->delayFor(PHP_INT_MAX);
    }

    public function benchFractionalExponential(): void
    {
        $this->fractional->delayFor(5);
    }

    public function benchExtremeOrdinal(): void
    {
        $this->fractional->delayFor(PHP_INT_MAX);
    }

    public function benchFractionalLargeExponent(): void
    {
        $this->nearOne->delayFor(PHP_INT_SIZE === 8 ? 36028797018963983 : PHP_INT_MAX);
    }

    public function benchFullJitterOnly(): int
    {
        return $this->full->apply(1000, 30000);
    }

    public function benchEqualJitter(): int
    {
        return $this->equal->apply(1000, 30000);
    }

    public function benchSymmetricJitterAtCap(): int
    {
        return $this->symmetric->apply(30000, 30000);
    }

    public function benchTruncatedSymmetricJitterAtCap(): int
    {
        return $this->truncated->apply(30000, 30000);
    }

    public function benchFullJitter(): int
    {
        return $this->jittered->delayFor(5);
    }
}
