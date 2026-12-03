"""Independent integer oracle for nested jitter decorators with distinct caps."""

import json
import random
import subprocess


def verify_composition(php, driver, maximum):
    rng = random.Random(83017)
    cases = []
    total_layers = 0
    total_draws = 0

    def value(*extra):
        return rng.choice([n for n in (0, 1, 2, 99, 100, 101, 2**53 - 1, 2**53 + 1,
                                       maximum - 1, maximum, rng.randrange(maximum + 1), *extra)
                           if 0 <= n <= maximum])

    def add(kind, initial, cap, parameter, ordinal, layer_specs):
        nonlocal total_layers, total_draws
        steps = ordinal - 1
        if kind == 'fixed':
            delay = initial
        elif kind == 'linear':
            delay = min(cap, initial + parameter * steps)
        elif initial == 0 or parameter == 1:
            delay = min(cap, initial)
        elif steps >= maximum.bit_length():
            delay = cap
        else:
            delay = min(cap, initial * parameter**steps)

        layers = []
        calls = []
        for index, (jitter, percentage, outer_cap, selection) in enumerate(layer_specs):
            bounded = min(delay, outer_cap)
            if jitter == 'full':
                low, high = 0, bounded
            elif jitter == 'equal':
                low, high = bounded // 2, bounded
            else:
                radius = bounded * percentage // 100
                low = -radius
                high = radius if jitter == 'symmetric' else min(radius, outer_cap - bounded)
            if selection == 'low':
                draw = low
            elif selection == 'high':
                draw = high
            else:
                draw = rng.randrange(low, high + 1)
            if jitter in ('full', 'equal') or bounded != 0:
                calls.append([index, low, high])
            delay = min(outer_cap, bounded + draw) if jitter in ('symmetric', 'truncated') else draw
            layers.append([jitter, percentage, outer_cap, draw])

        total_layers += len(layers)
        total_draws += len(calls)
        cases.append((['composition', initial, cap, [kind, parameter, layers], ordinal], [delay, calls]))

    # Directed chains exercise a smaller outer cap followed by a larger
    # one, zero-delay callback policies, and native integer boundaries.
    add('exponential', 100, 100, 2, 1,
        [('symmetric', 100, 200, 'high'), ('truncated', 50, 80, 'low'),
         ('symmetric', 100, 200, 'high'), ('equal', 0, 50, 'high')])
    add('fixed', maximum, maximum, 0, 1,
        [('full', 0, 0, 'high'), ('symmetric', 100, maximum, 'high'),
         ('equal', 0, maximum, 'low'), ('truncated', 100, maximum, 'high')])
    add('linear', maximum, maximum, maximum, maximum,
        [('symmetric', 100, maximum, 'low'), ('full', 0, maximum, 'high')])

    for _ in range(6000):
        kind = rng.choice(['fixed', 'linear', 'exponential'])
        initial = value()
        cap = value(initial)
        parameter = max(1, value(3, 5, 17)) if kind == 'exponential' else value()
        ordinal = max(1, value(3, 4, 5, 31, 32, 63, 64))
        layer_specs = [(rng.choice(['full', 'equal', 'symmetric', 'truncated']),
                        rng.choice([0, 1, 25, 50, 99, 100, rng.randrange(101)]),
                        value(initial, cap), rng.choice(['low', 'high', 'interior']))
                       for _ in range(rng.randrange(1, 9))]
        add(kind, initial, cap, parameter, ordinal, layer_specs)

    payload = ''.join(json.dumps(inputs, allow_nan=False) + '\n' for inputs, _ in cases)
    result = subprocess.run([php, str(driver)], input=payload, text=True, capture_output=True, timeout=60)
    if result.returncode or result.stderr:
        raise SystemExit(f'Composition oracle driver failed ({result.returncode}):\n{result.stderr}')
    lines = result.stdout.splitlines()
    if len(lines) != len(cases):
        raise SystemExit(f'Expected {len(cases)} compositions, received {len(lines)}')
    for (inputs, expected), line in zip(cases, lines):
        actual = json.loads(line)
        if type(actual[0]) is not int or actual != expected:
            raise SystemExit(f'Composition case {inputs!r}:\nexpected {expected!r}\nreceived {actual!r}')
    print(f'Independent composition oracle: {len(cases)} chains passed, '
          f'{total_layers} layers, {total_draws} random-source calls')
