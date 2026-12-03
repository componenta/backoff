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

error_reporting(E_ALL);
set_error_handler(static function (int $level, string $message, string $file, int $line): never {
    throw new ErrorException($message, 0, $level, $file, $line);
});

spl_autoload_register(static function (string $class): void {
    $prefix = 'Componenta\\Backoff\\';
    if (str_starts_with($class, $prefix)) {
        require dirname(__DIR__, 2) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});

/** Build a chain from the supplied configuration; no reference arithmetic. */
function composedDelay(int $initial, int $cap, array $configuration, int $ordinal, array &$calls): int
{
    [$kind, $parameter, $layers] = $configuration;
    $backoff = match ($kind) {
        'fixed' => new FixedBackoff($initial),
        'linear' => new LinearBackoff($initial, $parameter, $cap),
        'exponential' => new ExponentialBackoff($initial, $cap, $parameter),
    };
    foreach ($layers as $index => [$kind, $percentage, $cap, $draw]) {
        $random = static function (int $minimum, int $maximum) use (&$calls, $index, $draw): int {
            $calls[] = [$index, $minimum, $maximum];
            return $draw;
        };
        $jitter = match ($kind) {
            'full' => new FullJitter($random),
            'equal' => new EqualJitter($random),
            'symmetric' => new SymmetricJitter($percentage, $random),
            'truncated' => new TruncatedSymmetricJitter($percentage, $random),
        };
        $backoff = new JitteredBackoff($backoff, $jitter, $cap);
    }

    return $backoff->delayFor($ordinal);
}

// Optional verification for runs that explicitly require tracing JIT.
$jitBufferFree = null;
if (getenv('BACKOFF_REQUIRE_JIT') === '1') {
    $status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
    $jit = $status === false ? [] : ($status['jit'] ?? []);
    if (($jit['on'] ?? false) !== true || ini_get('opcache.jit') !== 'tracing') {
        throw new RuntimeException('Arithmetic oracle requires active tracing JIT.');
    }
    $jitBufferFree = $jit['buffer_free'];
}

// The driver translates the public API to JSON Lines; it contains no reference arithmetic.
while (($line = fgets(STDIN)) !== false) {
    [$kind, $initial, $cap, $parameter, $argument] = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
    $bounds = [];
    $random = static function (int $minimum, int $maximum) use (&$bounds, $argument): int {
        $bounds[] = [$minimum, $maximum];
        return $argument;
    };
    $result = match ($kind) {
        'composition' => composedDelay($initial, $cap, $parameter, $argument, $bounds),
        'fixed' => (new FixedBackoff($initial))->delayFor($argument),
        'linear' => (new LinearBackoff($initial, $parameter, $cap))->delayFor($argument),
        'exponential' => (new ExponentialBackoff($initial, $cap, $parameter))->delayFor($argument),
        'step' => (new ExponentialBackoff($initial, $cap, $parameter))->nextDelay($initial),
        'exact-step' => (new ExponentialBackoff($initial, $cap, $parameter))->nextDelayExact($argument),
        'full' => (new FullJitter($random))->apply($initial, $cap),
        'equal' => (new EqualJitter($random))->apply($initial, $cap),
        'symmetric' => (new SymmetricJitter($parameter, $random))->apply($initial, $cap),
        'truncated' => (new TruncatedSymmetricJitter($parameter, $random))->apply($initial, $cap),
    };
    echo json_encode([$result, $bounds], JSON_THROW_ON_ERROR), "\n";
}

if ($jitBufferFree !== null && opcache_get_status(false)['jit']['buffer_free'] >= $jitBufferFree) {
    throw new RuntimeException('Arithmetic oracle did not generate JIT machine code.');
}
