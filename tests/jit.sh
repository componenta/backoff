#!/usr/bin/env bash
# Exercise the same contracts and independent arithmetic oracles with tracing JIT.
set -euo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
cd "$root"
export BACKOFF_JIT_PHP_BINARY="${BACKOFF_PHP_BINARY:-php}"
wrapper="$(mktemp)"
trap 'rm -f -- "$wrapper"' EXIT

cat > "$wrapper" <<'SH'
#!/usr/bin/env bash
exec "$BACKOFF_JIT_PHP_BINARY" -d pcov.enabled=0 \
    -d opcache.enable_cli=1 -d opcache.jit_buffer_size=32M \
    -d opcache.jit=tracing "$@"
SH
chmod +x "$wrapper"

"$wrapper" -r '
$status = function_exists("opcache_get_status") ? opcache_get_status(false) : false;
if ($status === false || ($status["jit"]["on"] ?? false) !== true || ini_get("opcache.jit") !== "tracing") {
    throw new RuntimeException("Tracing JIT is unavailable; disable conflicting debugger or coverage extensions.");
}
echo "Tracing JIT is active on PHP ", PHP_VERSION, PHP_EOL;
'

"$wrapper" tests/run.php
BACKOFF_REQUIRE_JIT=1 BACKOFF_PHP_BINARY="$wrapper" python3 tests/oracle/verify.py
