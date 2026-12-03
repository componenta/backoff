"""Compare trusted checkouts with the same PHP worker and alternating run order."""

import argparse
import json
import math
import os
import statistics
import subprocess
from fractions import Fraction
from pathlib import Path


WORKER = Path(__file__).with_name('measure.php')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('baseline', type=Path, help='path to the baseline checkout')
    parser.add_argument('candidate', type=Path, nargs='?', default=WORKER.parent.parent)
    parser.add_argument('--iterations', type=int, default=100_000)
    parser.add_argument('--rounds', type=int, default=7)
    parser.add_argument('--max-regression', type=float, help='optional maximum median slowdown, in percent')
    args = parser.parse_args()
    if not 1000 <= args.iterations <= 10_000_000 or not 3 <= args.rounds <= 31:
        parser.error('iterations must be 1000..10000000 and rounds 3..31')
    if args.max_regression is not None and (not math.isfinite(args.max_regression) or args.max_regression < 0):
        parser.error('max-regression must be finite and non-negative')
    roots = [args.baseline.resolve(), args.candidate.resolve()]
    for root in roots:
        if not (root / 'src' / 'BackoffInterface.php').is_file():
            parser.error(f'not a backoff checkout: {root}')
    php = os.environ.get('BACKOFF_PHP_BINARY', 'php')
    runs = [[], []]
    for round_index in range(args.rounds):
        for index in ((0, 1) if round_index % 2 == 0 else (1, 0)):
            result = subprocess.run(
                [php, '-d', 'opcache.enable_cli=0', '-d', 'opcache.jit=0', str(WORKER), str(roots[index]), str(args.iterations)],
                text=True, capture_output=True, timeout=300,
            )
            if result.returncode or result.stderr:
                raise SystemExit(f'Benchmark worker failed for {roots[index]} ({result.returncode}):\n{result.stderr}')
            runs[index].append(json.loads(result.stdout))

    reference = runs[0][0]
    metadata = ('php', 'int_size', 'opcache_cli', 'iterations')
    for group in runs:
        for run in group:
            if any(run[key] != reference[key] for key in metadata):
                raise SystemExit('PHP runtime/settings changed between benchmark runs')
            if run['scenarios'].keys() != group[0]['scenarios'].keys():
                raise SystemExit('Benchmark scenarios changed between rounds')
            for name, scenario in run['scenarios'].items():
                if scenario['sample'] != group[0]['scenarios'][name]['sample']:
                    raise SystemExit(f'Nondeterministic reference sample: {name}')
                if not math.isfinite(scenario['ns']) or scenario['ns'] <= 0:
                    raise SystemExit(f'Invalid measurement: {name}')

    baseline = reference['scenarios']
    candidate = runs[1][0]['scenarios']
    missing = baseline.keys() - candidate.keys()
    if missing:
        raise SystemExit('Missing baseline scenarios: ' + ', '.join(sorted(missing)))
    for name in baseline:
        if baseline[name]['sample'] != candidate[name]['sample']:
            raise SystemExit(f'Behavior changed in deterministic sample: {name}')

    print(f"PHP {reference['php']}, {8 * reference['int_size']}-bit, OPcache CLI disabled; "
          f"{args.rounds} paired rounds, {args.iterations:,} iterations per scenario")
    print(f'Baseline:  {roots[0]}\nCandidate: {roots[1]}')
    print(f"{'Scenario':<28} {'Baseline ns':>12} {'Candidate ns':>12} {'Change':>10} {'Pair range':>19}")
    regressions = []
    for name in candidate:
        after = [run['scenarios'][name]['ns'] for run in runs[1]]
        if name not in baseline:
            print(f'{name:<28} {"new":>12} {statistics.median(after):12.1f}')
            continue
        before = [run['scenarios'][name]['ns'] for run in runs[0]]
        # Compare the reported decimal measurements exactly; binary64
        # division can make a slowdown of exactly 10% exceed a 10% threshold.
        changes = [100 * (Fraction(str(b)) / Fraction(str(a)) - 1) for a, b in zip(before, after)]
        change = statistics.median(changes)
        print(f'{name:<28} {statistics.median(before):12.1f} {statistics.median(after):12.1f} '
              f'{float(change):+9.1f}% {float(min(changes)):+8.1f}%..{float(max(changes)):+6.1f}%')
        if args.max_regression is not None and change > Fraction(str(args.max_regression)):
            regressions.append(name)
    if regressions:
        raise SystemExit('Median paired regression exceeds threshold: ' + ', '.join(regressions))


if __name__ == '__main__':
    main()
