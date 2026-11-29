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

    /**
     * Validate the ordinal, calculate one base delay, clamp it to this
     * decorator's cap and apply jitter once. The cap is the final bound;
     * jitter may exceed the inner strategy's own cap if this cap is higher.
     * Collaborator instances are retained, not copied. Their exceptions
     * propagate unchanged; their state changes are not rolled back.
     *
     * @throws \InvalidArgumentException If the ordinal is less than one.
     * @throws UnexpectedValueException If a collaborator returns an invalid delay.
     */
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
