#!/usr/bin/env bash
# Install the checkout as a simulated stable package into a clean consumer.
# This tests Composer metadata and autoloading, not Packagist publication.
set -euo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
workspace="$(mktemp -d)"
trap 'rm -rf -- "$workspace"' EXIT

php -r '
echo json_encode([
    "name" => "componenta/backoff-consumer-smoke",
    "require" => ["componenta/backoff" => "^1.1.1"],
    "minimum-stability" => "stable",
    "repositories" => [
        [
            "type" => "path",
            "url" => $argv[1],
            "options" => [
                "versions" => ["componenta/backoff" => "1.1.1"],
                "symlink" => false,
            ],
        ],
        ["packagist.org" => false],
    ],
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
' "$root" > "$workspace/composer.json"

COMPOSER_DISABLE_NETWORK=1 composer --working-dir="$workspace" install --no-interaction --no-progress --no-plugins --no-scripts

php -r '
declare(strict_types=1);
require $argv[1] . "/vendor/autoload.php";

use Componenta\Backoff\EqualJitter;
use Componenta\Backoff\ExponentialBackoff;
use Componenta\Backoff\FixedBackoff;
use Componenta\Backoff\FullJitter;
use Componenta\Backoff\JitteredBackoff;
use Componenta\Backoff\LinearBackoff;
use Componenta\Backoff\SymmetricJitter;
use Componenta\Backoff\TruncatedSymmetricJitter;

$upper = static fn (int $minimum, int $maximum): int => $maximum;
$backoff = new JitteredBackoff(new ExponentialBackoff(100, 1000), new FullJitter($upper), 1000);

if (\Composer\InstalledVersions::getPrettyVersion("componenta/backoff") !== "1.1.1"
    || $backoff->delayFor(3) !== 400
    || (new ExponentialBackoff(1, 1000, 1.2))->nextDelayExact(10) !== 11
    || (new FixedBackoff(5))->delayFor(1) !== 5
    || (new LinearBackoff(5, 5, 20))->delayFor(3) !== 15
    || (new EqualJitter($upper))->apply(5, 10) !== 5
    || (new SymmetricJitter(50, $upper))->apply(8, 20) !== 12
    || (new TruncatedSymmetricJitter(50, $upper))->apply(8, 9) !== 9) {
    throw new \RuntimeException("Installed backoff package violated its smoke-test contract.");
}

echo "Stable consumer install and autoload smoke test passed\n";
' "$workspace"
