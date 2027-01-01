<?php

declare(strict_types=1);

use Componenta\Backoff\EqualJitter;
use Componenta\Backoff\ExponentialBackoff;
use Componenta\Backoff\FixedBackoff;
use Componenta\Backoff\FullJitter;
use Componenta\Backoff\JitteredBackoff;
use Componenta\Backoff\LinearBackoff;
use Componenta\Backoff\SymmetricJitter;
use Componenta\Backoff\TruncatedSymmetricJitter;

// Standalone worker shared by both revisions. Only compare trusted checkouts.
if ($argc !== 3 || ($root = realpath($argv[1])) === false || !is_dir($root . '/src')) {
    fwrite(STDERR, "Usage: php measure.php <checkout> <iterations>\n");
    exit(2);
}
$iterations = filter_var($argv[2], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1000, 'max_range' => 10000000]]);
if ($iterations === false) {
    fwrite(STDERR, "Iterations must be between 1000 and 10000000.\n");
    exit(2);
}
error_reporting(E_ALL);
set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
    if ((error_reporting() & $level) === 0) {
        return false;
    }
    throw new ErrorException($message, 0, $level, $file, $line);
});
spl_autoload_register(static function (string $class) use ($root): void {
    $prefix = 'Componenta\\Backoff\\';
    if (str_starts_with($class, $prefix)) {
        $file = $root . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

$fixed = new FixedBackoff(100);
$linear = new LinearBackoff(100, 50, 30000);
$binary = new ExponentialBackoff(100, 30000);
$integer = new ExponentialBackoff(100, 30000, 3);
$fractional = new ExponentialBackoff(100, 30000, 1.2);
$wide = new ExponentialBackoff(100, PHP_INT_MAX, 1.2);
$nearOne = new ExponentialBackoff(1, PHP_INT_MAX, 1.0000000000000002);
$full = new FullJitter();
$equal = new EqualJitter();
$symmetric = new SymmetricJitter();
$upper = static fn (int $minimum, int $maximum): int => $maximum;
$custom = new FullJitter($upper);
$decorator = new JitteredBackoff($binary, $custom, 30000);
$scenarios = [
    'fixed' => [true, static fn (int $i): int => $fixed->delayFor(1 + ($i & 7))],
    'linear' => [true, static fn (int $i): int => $linear->delayFor(1 + ($i & 7))],
    'linear-saturated' => [true, static fn (int $i): int => $linear->delayFor(PHP_INT_MAX - ($i & 7))],
    'exponential-binary' => [true, static fn (int $i): int => $binary->delayFor(1 + ($i & 7))],
    'exponential-integer' => [true, static fn (int $i): int => $integer->delayFor(1 + ($i & 7))],
    'exponential-saturated' => [true, static fn (int $i): int => $integer->delayFor(PHP_INT_MAX - ($i & 7))],
    'exponential-fractional' => [true, static fn (int $i): int => $fractional->delayFor(1 + ($i & 7))],
    'exponential-near-one' => [true, static fn (int $i): int => $nearOne->delayFor((PHP_INT_SIZE === 8 ? 36028797018963983 : PHP_INT_MAX) - ($i & 7))],
    'native-step' => [true, static fn (int $i): int => $fractional->nextDelay(100 + ($i & 7))],
    'full-jitter' => [false, static fn (int $i): int => $full->apply(1000 + ($i & 7), 30000)],
    'equal-jitter' => [false, static fn (int $i): int => $equal->apply(1000 + ($i & 7), 30000)],
    'symmetric-jitter' => [false, static fn (int $i): int => $symmetric->apply(30000 - ($i & 7), 30000)],
    'custom-jitter' => [true, static fn (int $i): int => $custom->apply(1000 + ($i & 7), 30000)],
    'decorator-custom' => [true, static fn (int $i): int => $decorator->delayFor(1 + ($i & 7))],
    'linear-construction' => [true, static fn (int $i): int => (new LinearBackoff(100 + ($i & 7), 50, 30000))->delayFor(1)],
    'exponential-construction' => [true, static fn (int $i): int => (new ExponentialBackoff(100 + ($i & 7), 30000))->delayFor(1)],
];
if (method_exists($fractional, 'nextDelayExact')) {
    $scenarios['exact-step'] = [true, static fn (int $i): int => $fractional->nextDelayExact(100 + ($i & 7))];
    $scenarios['exact-step-wide'] = [true, static fn (int $i): int => $wide->nextDelayExact(intdiv(PHP_INT_MAX, 3) + ($i & 7))];
}
if (class_exists(TruncatedSymmetricJitter::class)) {
    $truncated = new TruncatedSymmetricJitter();
    $scenarios['truncated-jitter'] = [false, static fn (int $i): int => $truncated->apply(30000 - ($i & 7), 30000)];
}

$results = [];
foreach ($scenarios as $name => [$deterministic, $operation]) {
    $sample = null;
    if ($deterministic) {
        $sample = array_map($operation, range(0, 7));
    } else {
        // Check a complete input cycle without comparing random draws across runs.
        for ($i = 0; $i < 8; ++$i) {
            [$minimum, $maximum] = match ($name) {
                'full-jitter' => [0, 1000 + $i],
                'equal-jitter' => [500 + intdiv($i, 2), 1000 + $i],
                // ceil(75% of the input delay), clipped at the configured cap.
                'symmetric-jitter', 'truncated-jitter' => [intdiv(3 * (30000 - $i) + 3, 4), 30000],
            };
            $delay = $operation($i);
            if ($delay < $minimum || $delay > $maximum) {
                throw new RuntimeException("$name input $i produced $delay outside [$minimum, $maximum].");
            }
        }
    }
    $sink = 0;
    for ($i = 0; $i < 2000; ++$i) {
        $sink ^= $operation($i);
    }
    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        $sink ^= $operation($i);
    }
    $results[$name] = [
        'ns' => (hrtime(true) - $start) / $iterations,
        'sample' => $sample,
        'sink' => $sink,
    ];
}
echo json_encode([
    'php' => PHP_VERSION,
    'int_size' => PHP_INT_SIZE,
    'opcache_cli' => ini_get('opcache.enable_cli'),
    'iterations' => $iterations,
    'scenarios' => $results,
], JSON_THROW_ON_ERROR), PHP_EOL;
