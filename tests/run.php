<?php

declare(strict_types=1);

error_reporting(E_ALL);
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if ((error_reporting() & $severity) === 0) {
        return false;
    }

    throw new ErrorException($message, 0, $severity, $file, $line);
});

spl_autoload_register(static function (string $class): void {
    $prefix = 'Componenta\\Backoff\\';
    if (str_starts_with($class, $prefix)) {
        require __DIR__ . '/../src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});

$assertions = 0;
$cases = require __DIR__ . '/cases.php';
foreach ($cases as $name => $case) {
    $case(static function (mixed $expected, mixed $actual) use (&$assertions, $name): void {
        if ($actual !== $expected) {
            throw new RuntimeException($name . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
        }
        ++$assertions;
    });
    echo 'PASS ', $name, PHP_EOL;
}
printf("%d cases, %d assertions\n", count($cases), $assertions);
