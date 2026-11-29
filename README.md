# Componenta Backoff

Bounded retry delays and composable jitter strategies for PHP 8.4+. No runtime dependencies other than PHP.

```sh
composer require componenta/backoff
```

```php
use Componenta\Backoff\ExponentialBackoff;
use Componenta\Backoff\FullJitter;
use Componenta\Backoff\JitteredBackoff;

$backoff = new JitteredBackoff(
    new ExponentialBackoff(100, 30_000, 2.0),
    new FullJitter(),
    30_000,
);

$delayMilliseconds = $backoff->delayFor(3); // 0..400 inclusive
```

## API

All delays and increments are non-negative integer **milliseconds**. Retry ordinals are one-based: `1` is the delay before the first retry, not before the initial operation.

| Contract / signature | Semantics |
|---|---|
| `BackoffInterface::delayFor(int $retryOrdinal): int` | Compute a delay, without sleeping or executing a retry. Implementations must reject ordinals below one and return a non-negative integer. |
| `FixedBackoff(int $delayMilliseconds)` | Constant delay. |
| `LinearBackoff(int $initialDelayMilliseconds, int $incrementMilliseconds, int $maximumDelayMilliseconds)` | `min(maximum, initial + increment × (ordinal − 1))`. |
| `ExponentialBackoff(int $initialDelayMilliseconds, int $maximumDelayMilliseconds, int|float $multiplier = 2.0)` | `min(maximum, floor(initial × multiplier^(ordinal − 1)))`, using bounded exponentiation by squaring. |
| `ExponentialBackoff::nextDelay(int $currentDelayMilliseconds): int` | Scale an unjittered current delay by one step, round down and cap. Used when rounding is required at every step. |
| `JitteredBackoff(BackoffInterface $backoff, JitterInterface $jitter, int $maximumDelayMilliseconds)` | Cap the underlying delay, apply jitter, and validate the final result. The decorator cap is explicit; use the same cap as the underlying strategy if one is configured. |
| `JitterInterface::apply(int $delayMilliseconds, int $maximumDelayMilliseconds): int` | Apply jitter to an already bounded delay. Requires `0 <= delay <= maximum`. |
| `FullJitter(?callable $randomInt = null)` | Uniform integer in `[0, delay]`. |
| `EqualJitter(?callable $randomInt = null)` | Uniform integer in `[floor(delay / 2), delay]`. |
| `SymmetricJitter(int $percentage = 25, ?callable $randomInt = null)` | Sample a signed offset in `[-floor(delay × percentage / 100), +floor(delay × percentage / 100)]`, add it and cap. Percentage is an integer in `[0, 100]`. |

A zero cap or zero initial exponential delay is valid. Initial delays above the configured cap are clamped, including the first retry. Multipliers must be finite and at least one. Integer multipliers are preserved exactly, including above the precision of a float. Integral float multipliers within the integer range also use exact integer arithmetic for their represented value; fractional growth uses PHP floating-point precision and may round near integer boundaries. All arithmetic saturates safely at the configured cap, including `PHP_INT_MAX`. Linear calculation is constant time; exponential calculation is logarithmic in the ordinal.

The random source is an optional `callable(int $minimum, int $maximum): int` with inclusive bounds. The default is `random_int()`. Custom sources may be deterministic for testing; production sources should be uniform. Invalid results raise `UnexpectedValueException`; source exceptions propagate unchanged. Full and equal jitter invoke the source even for a singleton interval. Symmetric jitter returns zero without calling the source when the base delay is zero; otherwise it samples the entire signed interval before clipping, so clipping can increase probability mass at the cap.

Invalid arguments raise `InvalidArgumentException`. A custom backoff that returns a negative delay or custom jitter that returns an out-of-bounds delay raises `UnexpectedValueException` in the decorator. Exceptions from custom strategies are not suppressed. The built-in strategy configuration is immutable; random sources can own state.

## Integration semantics

- Queue: compose exponential delay with full jitter; fractional growth is rounded only at the final ordinal.
- CQRS Retry: start with `delayFor(1)` and advance the **unjittered** interval with `nextDelay()`. Apply `SymmetricJitter` separately to each interval, preserving per-step truncation and the original 25% signed sampling range. For example, initial 3 and multiplier 1.5 yield `3, 4, 6, 10` by ordinal but `3, 4, 6, 9` with per-step rounding.

The library does not define retry limits, exception classification, sleeping, timeout budgets, clocks, retry-after handling, or asynchronous scheduling. Those concerns remain with consumers. Callers must separately ensure delays are safe for their chosen sleep or scheduling API (e.g. before converting milliseconds to microseconds).

## Development

```sh
php tests/run.php          # dependency-free contract suite
composer install
composer check             # same contract scenarios through Pest + PHPStan
composer coverage          # 95% minimum line coverage; PCOV or Xdebug required
composer mutate            # mutation testing of all source classes
composer bench
```

The standalone and Pest runners execute the same named cases with strict equality; no statistical or wall-clock timing assertions are used.
