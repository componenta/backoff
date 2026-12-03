<?php

declare(strict_types=1);

namespace Componenta\Backoff\Internal;

use Closure;
use UnexpectedValueException;

/** @internal */
final readonly class RandomRange
{
    /** @var (Closure(int, int): mixed)|null */
    private ?Closure $randomInt;

    /** @param (callable(int, int): mixed)|null $randomInt */
    public function __construct(?callable $randomInt)
    {
        $this->randomInt = $randomInt === null ? null : Closure::fromCallable($randomInt);
    }

    public function pick(int $minimum, int $maximum): int
    {
        if ($this->randomInt === null) {
            return \random_int($minimum, $maximum);
        }

        // Custom callbacks can take references; do not let them change our bounds.
        $lower = $minimum;
        $upper = $maximum;
        // Validate the untrusted result before narrowing its type to int.
        $result = ($this->randomInt)($lower, $upper);
        if (!is_int($result) || $result < $minimum || $result > $maximum) {
            throw new UnexpectedValueException('Backoff random source returned a value outside the requested integer range.');
        }

        return $result;
    }
}
