<?php

declare(strict_types=1);

use Componenta\Backoff\EqualJitter;
use Componenta\Backoff\ExponentialBackoff;
use Componenta\Backoff\FixedBackoff;
use Componenta\Backoff\FullJitter;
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

// The driver translates the public API to JSON Lines; it contains no reference arithmetic.
while (($line = fgets(STDIN)) !== false) {
    [$kind, $initial, $cap, $parameter, $argument] = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
    $bounds = [];
    $random = static function (int $minimum, int $maximum) use (&$bounds, $argument): int {
        $bounds[] = [$minimum, $maximum];
        return $argument;
    };
    $result = match ($kind) {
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
