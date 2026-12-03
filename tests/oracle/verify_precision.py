"""Independent exact-step and approximate-ordinal checks for binary64 factors."""

import json
import math
import random
import subprocess
import struct
from decimal import Decimal, localcontext
from fractions import Fraction


def verify_precision(php, driver, maximum):
    rng = random.Random(44)
    cases = []
    pairs = []

    def add(kind, initial, cap, factor, ordinal, expected):
        # One millisecond for floor discontinuities; four binary64 ULPs for
        # input conversion, power and multiplication. This is a regression
        # threshold on these vectors, not a universal accuracy guarantee.
        tolerance = 0 if kind == 'exact-step' else max(1, math.ceil(4 * math.ulp(float(expected))))
        cases.append(([kind, initial, cap, factor, ordinal], expected, tolerance))

    for _ in range(3000):
        initial = rng.choice([0, 1, 3, 100, maximum, rng.randrange(maximum + 1)])
        factor = rng.choice([1.01, 1.2, 1.4, 1.5, 1.6, 2.1, math.nextafter(1., 2.), math.nextafter(2., 1.)])
        ordinal = rng.randrange(1, 100)
        rational = Fraction(factor)
        expected = int(initial * rational ** (ordinal - 1))
        cap = rng.choice([maximum, rng.randrange(maximum + 1), max(0, min(maximum, expected - 1))])
        add('exponential', initial, cap, factor, ordinal, min(cap, expected))
        add('step', initial, cap, factor, 0, min(cap, int(initial * rational)))
        add('exact-step', initial, cap, factor, initial, min(cap, int(initial * rational)))

    # Arbitrary positive binary64 encodings >= 1, with extra weight near
    # one, fractional/integral boundaries, and the largest finite exponents.
    # The exact step uses the full rational value, not decimal formatting.
    bit_rng = random.Random(9202)
    for _ in range(6000):
        exponent = bit_rng.choice([1023, 1024, 1025, 1030, 1045, 1054, 1074, 1085, 2046,
                                   bit_rng.randrange(1023, 2047)])
        encoded = (exponent << 52) | bit_rng.getrandbits(52)
        factor = struct.unpack('>d', encoded.to_bytes(8, 'big'))[0]
        current = bit_rng.choice([0, 1, 3, maximum - 1, maximum, bit_rng.randrange(maximum + 1)])
        initial = bit_rng.randrange(maximum + 1)
        cap = bit_rng.choice([0, 1, maximum - 1, maximum, bit_rng.randrange(maximum + 1)])
        rational = Fraction(factor)
        expected = min(cap, int(current * rational))
        add('exact-step', initial, cap, factor, current, expected)
        add('step', current, cap, factor, 0, expected)
        ordinal = bit_rng.randrange(1, 17)
        add('exponential', current, cap, factor, ordinal, min(cap, int(current * rational ** (ordinal - 1))))

    # Keep the product unsaturated in a substantial share of cases so all
    # limbs, carries and exact floor boundaries of the single-step path
    # are exercised. Randomize the constructor's independent initial value.
    limb_rng = random.Random(826)
    radix = 1 << 26
    denominator = 1 << 52
    boundaries = [value for boundary in (1, radix, radix ** 2, 1 << 53, maximum // 2)
                  for value in (boundary - 1, boundary, boundary + 1)
                  if 0 <= value <= maximum // 2]
    for _ in range(8000):
        numerator = limb_rng.choice([1, radix - 1, radix, radix + 1, denominator - 1,
                                     limb_rng.randrange(1, denominator),
                                     limb_rng.randrange(1, denominator),
                                     limb_rng.randrange(1, radix) * radix])
        factor = 1 + numerator / denominator
        current = limb_rng.choice(boundaries + [limb_rng.randrange(1, maximum // 2 + 1),
                                                limb_rng.randrange(1, maximum // 2 + 1)])
        expected = int(current * Fraction(factor))
        cap = limb_rng.choice([maximum, maximum, max(0, expected - 1), expected, expected + 1,
                               limb_rng.randrange(maximum + 1)])
        add('exact-step', limb_rng.randrange(maximum + 1), cap, factor, current, min(cap, expected))

    with localcontext() as context:
        context.prec = 100
        factors = [1. + 2. ** -52, 1. + 2. ** -51]
        logs = {factor: Decimal.from_float(factor).ln() for factor in factors}

        def pair(initial, factor, ordinal):
            pairs.append(len(cases))
            for current in (ordinal, ordinal + 1):
                growth = logs[factor] * (current - 1)
                limit = (Decimal(maximum) / initial).ln()
                expected = maximum if growth >= limit else int(Decimal(initial) * growth.exp())
                add('exponential', initial, maximum, factor, current, expected)

        for _ in range(6000):
            factor = rng.choice(factors)
            initial = rng.choice([1, 2, 3, 7, 17, 100, rng.randrange(1, min(maximum, 10**7))])
            limit = int((Decimal(maximum) / initial).ln() / logs[factor])
            ordinal = rng.randrange(1, min(maximum - 1, limit + 2) + 1)
            pair(initial, factor, ordinal)

        if maximum > 2**53:
            # Directed former regressions, plus adjacent exponents at the split
            # threshold and block boundaries. Use the same cap within each pair.
            pair(2, factors[1], 90501852455088601)
            pair(2, factors[1], 96726733226704841)
            for boundary in (2**53, 2**53 + 2048, 2**54, 2**55, 2**56, 2**57):
                for factor in factors:
                    pair(1, factor, boundary)
                    pair(1, factor, boundary + 1)
            for _ in range(2000):
                boundary = (rng.randrange(2**53, 2 * 10**17) // 2048) * 2048
                pair(rng.choice([1, 2, 7, rng.randrange(1, 10**7)]), rng.choice(factors), boundary)

        if maximum > 2**53:
            # Exercise all near-one binary64 factors that can remain below
            # int64 saturation beyond the exact-integer exponent boundary.
            extended_rng = random.Random(3302)
            extended_factors = [1 + k * 2.0 ** -52 for k in range(1, 22)]
            extended_logs = {factor: Decimal.from_float(factor).ln() for factor in extended_factors}
            for _ in range(3000):
                factor = extended_rng.choice(extended_factors)
                log = extended_logs[factor]
                initial = extended_rng.choice([1, 2, 7, extended_rng.randrange(1, 1000),
                                              extended_rng.randrange(1, 10**7)])
                limit = int((Decimal(maximum) / initial).ln() / log)
                if limit < 2**53 + 1:
                    initial = 1
                    limit = int(Decimal(maximum).ln() / log)
                exponent = extended_rng.randrange(2**53 + 1, limit + 1)
                block = exponent & ~2047
                exponent = max(2**53, extended_rng.choice([exponent, block, block - 1, block + 1, 2**53 + 1]))
                cap = extended_rng.choice([maximum, maximum, extended_rng.randrange(1, maximum + 1)])
                saturation_log = (Decimal(cap) / initial).ln()
                pairs.append(len(cases))
                for current in (exponent, exponent + 1):
                    growth = log * current
                    expected = cap if growth >= saturation_log else int(Decimal(initial) * growth.exp())
                    add('exponential', initial, cap, factor, current + 1, expected)

    payload = ''.join(json.dumps(inputs, allow_nan=False) + '\n' for inputs, _, _ in cases)
    result = subprocess.run([php, str(driver)], input=payload, text=True, capture_output=True, timeout=60)
    if result.returncode or result.stderr:
        raise SystemExit(f'Precision oracle driver failed ({result.returncode}):\n{result.stderr}')
    lines = result.stdout.splitlines()
    if len(lines) != len(cases):
        raise SystemExit(f'Expected {len(cases)} results, received {len(lines)}')
    values = []
    for (inputs, expected, tolerance), line in zip(cases, lines):
        actual, bounds = json.loads(line)
        if (type(actual) is not int or bounds != [] or not 0 <= actual <= inputs[2]
                or (expected == 0 and actual != 0) or abs(actual - expected) > tolerance):
            raise SystemExit(f'Precision case {inputs!r}: expected {expected} +/- {tolerance}, received {actual!r}')
        values.append(actual)
    for index in pairs:
        if values[index] > values[index + 1]:
            raise SystemExit(f'Nonmonotonic adjacent delays: {cases[index][0]!r}, {values[index:index + 2]!r}')
    print(f'Independent precision oracle: {len(cases)} cases passed, {len(pairs)} adjacent pairs')
