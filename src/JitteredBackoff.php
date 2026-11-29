<?php

declare(strict_types=1);

namespace Componenta\Backoff;

use Componenta\Backoff\Internal\Bounds;
use UnexpectedValueException;

final readonly class JitteredBackoff implements BackoffInterface
{
    public function __construct(
        private BackoffInterface $backoff,
        private JitterInterface $jitter,
        private int $maximumDelayMilliseconds,
    ) {
        Bounds::nonNegative($maximumDelayMilliseconds);
    }

    public function delayFor(int $retryOrdinal): int
    {
        Bounds::ordinal($retryOrdinal);
        $delay = $this->backoff->delayFor($retryOrdinal);
        if ($delay < 0) {
            throw new UnexpectedValueException('Backoff strategy returned a negative delay.');
        }

        $maximum = $this->maximumDelayMilliseconds;
        $result = $this->jitter->apply(min($delay, $maximum), $maximum);
        if ($result < 0 || $result > $maximum) {
            throw new UnexpectedValueException('Jitter strategy returned a delay outside the configured bounds.');
        }

        return $result;
    }
}
