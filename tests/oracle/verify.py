"""Deterministic, independent contract oracle; Python standard library only."""

import json
import os
import random
import subprocess
from collections import Counter
from fractions import Fraction
from pathlib import Path

from verify_composition import verify_composition
from verify_exact import verify_exact
from verify_precision import verify_precision


PHP = os.environ.get("BACKOFF_PHP_BINARY", "php")
DRIVER = Path(__file__).with_name("driver.php")
MAX = int(subprocess.check_output([PHP, "-r", "echo PHP_INT_MAX;"], text=True))
RNG = random.Random(79336)
cases = []


def add(kind, initial, cap, parameter, argument, expected, bounds=()):
    cases.append(([kind, initial, cap, parameter, argument], [expected, list(bounds)]))


def pick(*values):
    return RNG.choice([value for value in values if 0 <= value <= MAX])


# Arbitrary-precision integer multiplication, independent of PHP's overflow checks.
for _ in range(2500):
    initial = pick(0, 1, 2, 3, 2**53 - 1, 2**53 + 1, MAX - 1, MAX, RNG.randrange(MAX + 1))
    cap = pick(0, 1, 1000, MAX, MAX - 1, 2**53 + 1, RNG.randrange(MAX + 1))
    factor = pick(1, 2, 3, 5, 17, 2**53 + 1, MAX, RNG.randrange(1, MAX + 1))
    ordinal = pick(1, 2, 3, 4, 5, 31, 32, 63, 64, MAX, RNG.randrange(1, MAX + 1))
    exponent = ordinal - 1
    # For positive initial and factor >= 2, this bound proves saturation;
    # do not materialize an integer with billions of digits in the oracle.
    if initial == 0 or factor == 1:
        expected = min(cap, initial)
    elif exponent >= MAX.bit_length():
        expected = cap
    else:
        expected = min(cap, initial * factor**exponent)
    add("exponential", initial, cap, factor, ordinal, expected)
    add("step", initial, cap, factor, 0, min(cap, initial * factor))
    add("fixed", initial, cap, 0, ordinal, initial)
    increment = pick(0, 1, 2, MAX, RNG.randrange(MAX + 1))
    add("linear", initial, cap, increment, ordinal, min(cap, initial + increment * exponent))

# Binary rational factors: require exactly representable intermediate power
# and product, so tests do not mistake permitted floating rounding for a defect.
for numerator, denominator in [(3, 2), (5, 4), (7, 4), (9, 8), (5, 2), (17, 16)]:
    factor = Fraction(numerator, denominator)
    for ordinal in range(1, 13):
        power = factor ** (ordinal - 1)
        if Fraction(float(power)) != power:
            continue
        for initial in [1, 3, 9, 100, 2**22, denominator ** (ordinal - 1)]:
            product = initial * power
            if initial > MAX or initial > 2**53 or product > MAX or Fraction(float(product)) != product:
                continue
            expected = int(product)
            for cap in sorted({max(0, expected - 1), expected, min(MAX, expected + 1), MAX}):
                add("exponential", initial, cap, float(factor), ordinal, min(cap, expected))
                if ordinal == 2:
                    add("step", initial, cap, float(factor), 0, min(cap, expected))

# Exact integer cap must not be replaced by its binary64 representation.
if MAX > 2**53:
    initial = 7205759403792800
    product = int(Fraction(initial) * Fraction(5, 4))
    for cap in [product - 1, product, product + 1, product + 2, MAX]:
        add("exponential", initial, cap, 1.25, 2, min(cap, product))
        add("step", initial, cap, 1.25, 0, min(cap, product))

# Check the exact requested random range and the result for both endpoints
# and an interior draw. No statistical assertions or system RNG dependencies.
for _ in range(1500):
    delay = pick(0, 1, 2, 99, 100, 101, 2**53 + 1, MAX - 1, MAX, RNG.randrange(MAX + 1))
    cap = RNG.randrange(delay, MAX + 1)
    percentage = pick(0, 1, 25, 33, 50, 99, 100, RNG.randrange(101))
    radius = delay * percentage // 100
    for kind, minimum, maximum, parameter in [
        ("full", 0, delay, 0),
        ("equal", delay // 2, delay, 0),
        ("symmetric", -radius, radius, percentage),
        ("truncated", -radius, min(radius, cap - delay), percentage),
    ]:
        draws = {minimum, maximum, RNG.randrange(minimum, maximum + 1)}
        for draw in sorted(draws):
            if kind == "symmetric":
                expected = min(cap, delay + draw)
                bounds = [] if delay == 0 else [[minimum, maximum]]
            elif kind == "truncated":
                expected = delay + draw
                bounds = [] if delay == 0 else [[minimum, maximum]]
            else:
                expected = draw
                bounds = [[minimum, maximum]]
            add(kind, delay, cap, parameter, draw, expected, bounds)

payload = "".join(json.dumps(inputs, allow_nan=False) + "\n" for inputs, _ in cases)
result = subprocess.run([PHP, str(DRIVER)], input=payload, text=True, capture_output=True, timeout=60)
if result.returncode != 0 or result.stderr:
    raise SystemExit(f"PHP oracle driver failed ({result.returncode}):\n{result.stderr}")
lines = result.stdout.splitlines()
if len(lines) != len(cases):
    raise SystemExit(f"Expected {len(cases)} results, received {len(lines)}")
for index, ((inputs, expected), line) in enumerate(zip(cases, lines), 1):
    actual = json.loads(line)
    if type(actual[0]) is not int or actual != expected:
        raise SystemExit(f"Case {index}: {inputs!r}\nexpected {expected!r}\nreceived {actual!r}")

counts = Counter(inputs[0] for inputs, _ in cases)
print(f"Independent arithmetic oracle: {len(cases)} cases passed (PHP_INT_MAX={MAX})")
for kind, count in sorted(counts.items()):
    print(f"  {kind}: {count}")

verify_precision(PHP, DRIVER, MAX)
verify_exact(PHP, DRIVER, MAX)
verify_composition(PHP, DRIVER, MAX)
