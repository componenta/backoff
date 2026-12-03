"""Directed exact-step vectors for floor boundaries and multiplier classification."""

import json
import random
import struct
import subprocess
from fractions import Fraction


def verify_exact(php, driver, maximum):
    rng = random.Random(4601)
    cases = []
    boundary_cases = 0
    unsaturated_cases = 0

    def add(factor, rational, current, cap):
        nonlocal boundary_cases, unsaturated_cases
        product, remainder = divmod(current * rational.numerator, rational.denominator)
        expected = min(cap, product)
        if cap > product and current > 0:
            unsaturated_cases += 1
            if rational.denominator > 1 and remainder in (0, 1, rational.denominator - 1):
                boundary_cases += 1
        # Constructor initial and current are independent public arguments.
        cases.append((['exact-step', rng.randrange(maximum + 1), cap, factor, current], expected))

    def exercise(factor):
        rational = Fraction(factor)
        numerator, denominator = rational.numerator, rational.denominator
        # Largest current whose mathematical floor still fits in int.
        limit = ((maximum + 1) * denominator - 1) // numerator
        limit = min(limit, maximum)
        currents = {0, 1, maximum, limit, max(0, limit - 1), min(maximum, limit + 1),
                    rng.randrange(limit + 1)}
        if denominator > 1:
            # The numerator of a reduced dyadic fraction is odd. Its modular
            # inverse gives products exactly on or one denominator unit from
            # an integer boundary, instead of hoping random inputs hit them.
            inverse = pow(numerator, -1, denominator)
            for residue in (0, 1, denominator - 1):
                first = (residue * inverse) % denominator
                if first <= limit:
                    last = first + ((limit - first) // denominator) * denominator
                    currents.update((first, last))
                    if first + denominator <= limit:
                        currents.add(first + denominator)
        for current in sorted(currents):
            product = current * numerator // denominator
            for cap in sorted({maximum, min(maximum, max(0, product - 1)),
                               min(maximum, product), min(maximum, product + 1)}):
                add(factor, rational, current, cap)

    # Preserve the actual integer argument, including factors that cannot be
    # represented by a double; test its float counterpart independently.
    integers = {1, 2, 3, maximum}
    for bit in range(1, maximum.bit_length() + 1):
        integers.update(n for n in (2**bit - 1, 2**bit, 2**bit + 1) if 1 <= n <= maximum)
    for factor in sorted(integers):
        exercise(factor)
        exercise(float(factor))

    # Directed binary64 mantissas in every exponent bin that can contain a
    # non-integral multiplier, plus values at the finite binary64 extremes.
    for exponent in range(52):
        for mantissa in (0, 1, (1 << 26) - 1, 1 << 26, (1 << 51) - 1,
                         1 << 51, (1 << 52) - 1, rng.getrandbits(52)):
            encoded = ((1023 + exponent) << 52) | mantissa
            exercise(struct.unpack('>d', encoded.to_bytes(8, 'big'))[0])
    exercise(float.fromhex('0x1.fffffffffffffp+1023'))

    payload = ''.join(json.dumps(inputs, allow_nan=False) + '\n' for inputs, _ in cases)
    result = subprocess.run([php, str(driver)], input=payload, text=True, capture_output=True, timeout=60)
    if result.returncode or result.stderr:
        raise SystemExit(f'Exact-step oracle driver failed ({result.returncode}):\n{result.stderr}')
    lines = result.stdout.splitlines()
    if len(lines) != len(cases):
        raise SystemExit(f'Expected {len(cases)} exact-step results, received {len(lines)}')
    for (inputs, expected), line in zip(cases, lines):
        actual, bounds = json.loads(line)
        if type(actual) is not int or actual != expected or bounds != []:
            raise SystemExit(f'Exact-step case {inputs!r}: expected {expected}, received {line}')
    print(f'Directed exact-step oracle: {len(cases)} cases passed, '
          f'{unsaturated_cases} unsaturated positive results, {boundary_cases} floor-boundary cases')
