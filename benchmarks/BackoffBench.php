<?php

declare(strict_types=1);

namespace Componenta\Backoff\Benchmarks;

use Componenta\Backoff\ExponentialBackoff;
use Componenta\Backoff\FullJitter;
use Componenta\Backoff\JitteredBackoff;
use Componenta\Backoff\LinearBackoff;
use PhpBench\Attributes as Bench;

#[Bench\Revs(1000)]
#[Bench\Iterations(5)]
final class BackoffBench
{
    private LinearBackoff $linear;
    private ExponentialBackoff $integer;
    private ExponentialBackoff $fractional;
    private JitteredBackoff $jittered;

    public function __construct()
    {
        $this->linear = new LinearBackoff(100, 50, 30000);
        $this->integer = new ExponentialBackoff(100, 30000);
        $this->fractional = new ExponentialBackoff(100, 30000, 1.25);
        $this->jittered = new JitteredBackoff($this->integer, new FullJitter(), 30000);
    }

    public function benchLinear(): void
    {
        $this->linear->delayFor(5);
    }

    public function benchExponential(): void
    {
        $this->integer->delayFor(5);
    }

    public function benchFractionalExponential(): void
    {
        $this->fractional->delayFor(5);
    }

    public function benchExtremeOrdinal(): void
    {
        $this->fractional->delayFor(PHP_INT_MAX);
    }

    public function benchFullJitter(): void
    {
        $this->jittered->delayFor(5);
    }
}
