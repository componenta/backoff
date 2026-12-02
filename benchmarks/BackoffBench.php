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
use PhpBench\Attributes as Bench;

#[Bench\Revs(1000)]
#[Bench\Iterations(5)]
final class BackoffBench
{
    private FixedBackoff $fixed;
    private LinearBackoff $linear;
    private ExponentialBackoff $integer;
    private ExponentialBackoff $fractional;
    private JitteredBackoff $jittered;
    private ExponentialBackoff $nearOne;
    private FullJitter $full;
    private EqualJitter $equal;
    private SymmetricJitter $symmetric;

    public function __construct()
    {
        $this->fixed = new FixedBackoff(100);
        $this->linear = new LinearBackoff(100, 50, 30000);
        $this->integer = new ExponentialBackoff(100, 30000);
        $this->fractional = new ExponentialBackoff(100, 30000, 1.25);
        $this->jittered = new JitteredBackoff($this->integer, new FullJitter(), 30000);
        $this->nearOne = new ExponentialBackoff(1, PHP_INT_MAX, 1.0000000000000002);
        $this->full = new FullJitter();
        $this->equal = new EqualJitter();
        $this->symmetric = new SymmetricJitter(25);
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

    public function benchFullJitterOnly(): void
    {
        $this->full->apply(1000, 30000);
    }

    public function benchEqualJitter(): void
    {
        $this->equal->apply(1000, 30000);
    }

    public function benchSymmetricJitterAtCap(): void
    {
        $this->symmetric->apply(30000, 30000);
    }

    public function benchFullJitter(): void
    {
        $this->jittered->delayFor(5);
    }
}
