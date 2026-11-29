<?php

declare(strict_types=1);

foreach (require __DIR__ . '/cases.php' as $name => $case) {
    it($name, static function () use ($case): void {
        $case(static function (mixed $expected, mixed $actual): void {
            expect($actual)->toBe($expected);
        });
    });
}
