<?php

declare(strict_types=1);

namespace Componenta\Backoff;

use Componenta\Backoff\Internal\Bounds;

final readonly class FixedBackoff implements BackoffInterface
{
    public function __construct(private int $delayMilliseconds)
    {
        Bounds::nonNegative($delayMilliseconds);
    }

    public function delayFor(int $retryOrdinal): int
    {
        Bounds::ordinal($retryOrdinal);

        return $this->delayMilliseconds;
    }
}
