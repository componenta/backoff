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
| `ExponentialBackoff(int $initialDelayMilliseconds, int $maximumDelayMilliseconds, int|float $multiplier = 2.0)` | `min(maximum, floor(initial × multiplier^(ordinal − 1)))`, using bounded integer exponentiation or native floating-point power. |
| `ExponentialBackoff::nextDelay(int $currentDelayMilliseconds): int` | Scale an unjittered current delay by one step using native arithmetic, round down and cap. Used when rounding is required at every step. |
| `ExponentialBackoff::nextDelayExact(int $currentDelayMilliseconds): int` | Scale one unjittered interval with an exact mathematical floor for the represented multiplier and cap. |
| `JitteredBackoff(BackoffInterface $backoff, JitterInterface $jitter, int $maximumDelayMilliseconds)` | Clamp the underlying delay to the decorator cap, apply jitter, and validate the final result. The decorator cap is authoritative: if higher than the inner cap, upward jitter can exceed the inner cap. |
| `JitterInterface::apply(int $delayMilliseconds, int $maximumDelayMilliseconds): int` | Apply jitter to an already bounded delay. Requires `0 <= delay <= maximum`. |
| `FullJitter(?callable $randomInt = null)` | Uniform integer in `[0, delay]`. |
| `EqualJitter(?callable $randomInt = null)` | Uniform integer in `[floor(delay / 2), delay]`. |
| `SymmetricJitter(int $percentage = 25, ?callable $randomInt = null)` | Sample a signed offset in `[-floor(delay × percentage / 100), +floor(delay × percentage / 100)]`, add it and cap. Percentage is an integer in `[0, 100]`. |
| `TruncatedSymmetricJitter(int $percentage = 25, ?callable $randomInt = null)` | Sample a signed offset uniformly in `[-radius, min(radius, maximum − delay)]`, where `radius = floor(delay × percentage / 100)`, then add it. Percentage is in `[0, 100]`. |

A zero cap or zero initial exponential delay is valid. Initial delays above the configured cap are clamped, including the first retry. Multipliers must be finite and at least one. Integer multipliers are preserved exactly, including above the precision of a float. Integral float multipliers within the integer range also use exact integer arithmetic for their represented value; fractional growth uses PHP native floating-point power and multiplication, avoiding accumulated repeated-squaring drift. For ordinals whose exponent exceeds 2^53, exponentiation splits off the low bits before evaluating two native powers, avoiding loss of integer exponent precision. Fractional calculations remain approximate: the multiplier is its represented binary64 value, intermediate rounding may change the final floor by milliseconds (more at very large delays), and there is no universal exact-floor or ULP guarantee. The computed product is checked against the representable integer range before conversion. The configured cap is applied in integer arithmetic, even when the cap itself is not exactly representable as a float. Positive floating-point overflow saturates safely. All arithmetic saturates safely at the configured cap, including `PHP_INT_MAX`. Linear calculation is constant time; integer exponential calculation uses a guarded bit shift for multiplier two and native integer exponentiation for other integral factors, with constant-time saturation for exponents at least the signed integer bit width minus one. A positive integer power that exceeds the native integer range necessarily saturates any nonzero initial delay. Integral multiplier classification is computed once at construction. The fractional path performs one or two native powers and multiplication without a retry-ordinal loop.

`nextDelayExact()` is an opt-in exact single-step operation, with no extension dependencies. For fractional factors it decomposes the represented binary64 value into an integer part and a dyadic fraction, then computes the exact floor using a fixed number of 26-bit limb products and carries, without looping over the fractional bits. Small delays occupying one 26-bit limb need only two partial products; short fractions retain their own fast path. The intermediate binary64 values are exact integers below 2^53; native integer shifts and the final combination are bounded by the input delay. It works on 32-bit and 64-bit PHP. For example, `nextDelayExact(10)` with factor `1.2` returns 11, because that binary64 value is slightly below the mathematical rational 6/5; the ordinary native `nextDelay(10)` returns 12. The method is not a decimal arithmetic API and does not change `delayFor()` or `nextDelay()`. Exact per-step rounding and exact final-ordinal rounding are different operations.

The random source is an optional `callable(int $minimum, int $maximum): int` with inclusive bounds. The default is `random_int()`. Custom sources may be deterministic for testing; production sources should be uniform. Invalid results raise `UnexpectedValueException`; source exceptions propagate unchanged. Full and equal jitter invoke the source even for a singleton interval. Both symmetric strategies return zero without calling the source when the base delay is zero and otherwise sample once, even for singleton ranges. `SymmetricJitter` samples the entire signed interval before clipping, so clipping can increase probability mass at the cap. `TruncatedSymmetricJitter` passes the already truncated signed offset range to the source; all feasible delays are equiprobable with a uniform source.

Invalid arguments raise `InvalidArgumentException`. A custom backoff that returns a negative delay or custom jitter that returns an out-of-bounds delay raises `UnexpectedValueException` in the decorator. Exceptions from custom strategies are not suppressed. The built-in scalar configuration is immutable. Injected strategies and callable objects are retained by reference; their state is intentionally shared, including when reused across decorators. A jittered result is not necessarily deterministic or monotonic, and the library does not roll back collaborator side effects on failure. Invalid inputs to built-in strategies are rejected before delegation or drawing randomness. A successful calculation returns a scalar value and does not wait or execute a retry. Serialization of strategy instances is not part of the public contract.

## Choosing jitter

Use `FullJitter` for independent distributed retries when zero delay is acceptable: it spreads draws uniformly across the entire bounded interval. `EqualJitter` keeps the lower half of the interval but may still return zero for a base delay of one millisecond. Use `SymmetricJitter` when preserving the nominal delay is more important than dispersion. Clipping is deliberate: with a 100 ms delay, a 100 ms cap and 25% symmetric jitter, 26 of the 51 equiprobable offsets yield exactly 100 ms. That concentration can synchronize clients at the cap. Choose `TruncatedSymmetricJitter` to retain the percentage-based window without this concentration: in the same example every delay from 75 to 100 ms has probability 1/26, including the cap. Near the cap its mean is lower than the original clipping strategy because excess draws are excluded rather than mapped to the cap. Use full jitter when the widest possible dispersion is desired. A consumer that requires strictly positive waiting must enforce its own minimum delay.

## Integration semantics

- Queue: compose exponential delay with full jitter; fractional growth is rounded only at the final ordinal.
- CQRS Retry: start with `delayFor(1)` and advance the **unjittered** interval with `nextDelay()`. Apply `SymmetricJitter` separately to each interval, preserving per-step truncation and the original 25% signed sampling range. For example, initial 3 and multiplier 1.5 yield `3, 4, 6, 10` by ordinal but `3, 4, 6, 9` with per-step rounding.

### Compatibility boundary

The two rounding policies describe the intended mathematical behavior, not bit-for-bit equivalence with every legacy floating-point implementation. Queue's former exponential calculation converted even integral factors and large initial delays to floats. CQRS Retry's former multiplication and percentage calculation likewise used floats. Exact integer multiplication and integer percentage bounds intentionally correct their precision loss at large values (notably above the exact integer range of binary64). Native fractional multiplication remains approximate. The shared library also rejects malformed random-source results instead of clipping or coercing them. Verify these differences explicitly when migrating each consumer; retry classification, attempt accounting, and scheduling remain their responsibilities.

The library does not define retry limits, exception classification, sleeping, timeout budgets, clocks, retry-after handling, or asynchronous scheduling. Those concerns remain with consumers. Callers must separately ensure delays are safe for their chosen sleep or scheduling API (e.g. before converting milliseconds to microseconds).

## Development

```sh
php tests/run.php          # dependency-free contract suite
python3 tests/oracle/verify.py  # independent arithmetic oracle; Python 3 standard library
bash tests/jit.sh           # repeat standalone tests and all arithmetic oracles with tracing JIT
composer install
bash tests/consumer.sh      # clean simulated stable dependency install (Bash + Composer)
composer check             # same contract scenarios through Pest + PHPStan
composer coverage          # 95% minimum line coverage; PCOV or Xdebug required
composer mutate            # mutation testing of all source classes, minimum score 90%
composer bench
```

The benchmarks cover fixed and linear strategies, integer and fractional exponential calculations, the one-step API, extreme ordinals, each jitter strategy and decorator composition. Compare runs using the same PHP version, machine and settings; hosted CI smoke timings are not hard performance guarantees.

### Paired performance comparison

For before/after measurements without Composer dependencies, use two trusted local checkouts and the same benchmark worker:

```sh
git worktree add --detach ../backoff-baseline <baseline-commit>
python3 benchmarks/compare.py ../backoff-baseline . --rounds 7 --iterations 100000
# Optional threshold on a dedicated, stable benchmark machine:
python3 benchmarks/compare.py ../backoff-baseline . --max-regression 15
git worktree remove ../backoff-baseline
```

The comparator disables CLI OPcache and JIT, warms each scenario, alternates baseline/candidate order and reports median nanoseconds per operation, the median paired percentage change and the range of paired changes. Negative percentages mean lower latency. New scenarios are shown separately; missing baseline scenarios or changed deterministic output samples cause failure. The timing includes the shared measurement loop and callback overhead; construction scenarios include a first delay calculation. Default random-source scenarios are timed but their random values are not compared. Set `BACKOFF_PHP_BINARY` to select the PHP executable. Run on an otherwise idle machine, with the same runtime and settings; use the arithmetic oracles for correctness. The optional threshold is a local performance guard, not a statistical guarantee. Relative changes and threshold decisions use rational arithmetic on the reported decimal timings; equality with the threshold is accepted. Deterministic unit tests for the comparator cover the threshold boundary, paired medians, invalid measurements, worker failures and changed scenarios. CI smoke-tests the comparator against the same checkout without a timing threshold.

The standalone and Pest runners execute the same named cases with strict equality; duplicate names across case files are rejected. The standalone runner treats reported PHP warnings and notices as failures. Arithmetic reference vectors are independent of the implementation, and jitter is tested by enumerating deterministic draws rather than using statistical or wall-clock timing assertions.

The independent oracle runs in CI on both supported PHP versions, derives the integer range from PHP, uses a fixed input seed and Python arbitrary-precision integer and rational arithmetic, and checks exact callback bounds and results. The exact fractional reference cases are restricted to exactly representable intermediate powers and products. A separate precision oracle uses Python rational arithmetic and 100-digit decimal arithmetic for ordinary and extreme fractional growth, including adjacent exponents beyond 2^53 and arbitrary positive binary64 encodings. It additionally checks exact single-step results against Python rational arithmetic with zero tolerance. A directed exact-step oracle covers integer multiplier classification around every power of two, binary64 mantissas across all fractional exponent bins, exact saturation boundaries and products exactly on or one dyadic denominator unit away from an integer. It uses modular inverses to construct floor-boundary inputs and reports the number of unsaturated and floor-boundary results separately. An independent composition oracle checks chains of one to eight jitter decorators with distinct caps, all four jitter strategies, exact integer base delays, callback order and the actual bounds passed to every random source, including zero-delay policies. For native approximate operations it checks bounds, adjacent ordering and errors within max(1 ms, 4 binary64 ULPs) on its deterministic vectors; this is a tested regression threshold, not a universal error guarantee. Python 3.9+ is required for the precision oracle. Python is a development-only tool; the package and its ordinary PHP tests do not require it. Set `BACKOFF_PHP_BINARY` to an alternative PHP executable or executable wrapper when testing another platform. CI also runs the dependency-free suite and arithmetic oracles in the official 32-bit PHP 8.4 image, explicitly verifying `PHP_INT_SIZE === 4`. Additional dependency-free portability jobs verify the native 64-bit runtime and execute the same standalone suite and arithmetic oracles on Linux ARM64 (PHP 8.5) and Windows x64 (PHP 8.4). On PHP 8.5, CI repeats the standalone suite and all independent arithmetic oracles with tracing JIT enabled and PCOV disabled. The driver requires JIT to be active and checks that the JIT buffer is consumed during each oracle run; this confirms machine-code generation, not compilation of every arithmetic branch. The local JIT runner requires OPcache with JIT support and a CLI without conflicting debugging extensions. It respects `BACKOFF_PHP_BINARY`.

The consumer smoke test uses a local path repository with a simulated stable `1.0.0` version and Packagist disabled. It verifies installability and runtime autoloading from an isolated consumer, not availability of a published stable version. For a release, tag a verified commit and check the real `composer require componenta/backoff:^1.0` in a clean project after Packagist indexes the tag.
