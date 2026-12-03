"""Deterministic tests of the paired benchmark's decisions, not wall-clock timing."""

import contextlib
import importlib.util
import io
import json
from pathlib import Path
import subprocess
import tempfile
import unittest
from unittest.mock import patch


SPEC = importlib.util.spec_from_file_location('backoff_benchmark_compare',
                                              Path(__file__).resolve().parents[1] / 'benchmarks' / 'compare.py')
compare = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(compare)


def run_data(ns=100, sample=None, **metadata):
    return {'php': '8.4.0', 'int_size': 8, 'opcache_cli': '0', 'iterations': 1000,
            'scenarios': {'fixed': {'ns': ns, 'sample': [1] * 8 if sample is None else sample}},
            **metadata}


class BenchmarkCompareTest(unittest.TestCase):
    def setUp(self):
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        self.roots = [Path(temporary.name) / label for label in ('baseline', 'candidate')]
        for root in self.roots:
            (root / 'src').mkdir(parents=True)
            (root / 'src' / 'BackoffInterface.php').touch()

    def compare_runs(self, baseline, candidate, *options):
        pending = [iter(baseline), iter(candidate)]
        order = []

        def worker(command, **kwargs):
            index = self.roots.index(Path(command[-2]))
            order.append(index)
            result = next(pending[index])
            if isinstance(result, subprocess.CompletedProcess):
                return result
            return subprocess.CompletedProcess(command, 0, json.dumps(result), '')

        argv = ['compare.py', *(str(root) for root in self.roots), '--rounds', '3', '--iterations', '1000', *options]
        output = io.StringIO()
        with patch.object(compare.subprocess, 'run', side_effect=worker), patch('sys.argv', argv), \
                contextlib.redirect_stdout(output), contextlib.redirect_stderr(io.StringIO()):
            compare.main()
        return output.getvalue(), order

    def test_exact_threshold_is_inclusive(self):
        for baseline, candidate, threshold in ((100, 110, '10'), (0.1, 0.11, '10'), (100, 100, '0')):
            with self.subTest(baseline=baseline, candidate=candidate, threshold=threshold):
                self.compare_runs([run_data(baseline)] * 3, [run_data(candidate)] * 3,
                                  '--max-regression', threshold)

    def test_regression_above_threshold_fails(self):
        with self.assertRaisesRegex(SystemExit, 'Median paired regression exceeds threshold: fixed'):
            self.compare_runs([run_data()] * 3, [run_data(110.0001)] * 3, '--max-regression', '10')

    def test_median_of_paired_changes_not_ratio_of_medians(self):
        output, order = self.compare_runs([run_data(n) for n in (100, 1000, 100)],
                                          [run_data(n) for n in (200, 900, 80)],
                                          '--max-regression', '0')
        self.assertIn('-10.0%', output)
        self.assertEqual(order, [0, 1, 1, 0, 0, 1])

    def test_new_scenario_is_reported_without_baseline_threshold(self):
        candidate = run_data()
        candidate['scenarios']['new-case'] = {'ns': 500, 'sample': None}
        output, _ = self.compare_runs([run_data()] * 3, [candidate] * 3, '--max-regression', '0')
        self.assertRegex(output, r'new-case\s+new\s+500\.0')

    def test_missing_scenario_is_rejected(self):
        candidate = run_data(scenarios={})
        with self.assertRaisesRegex(SystemExit, 'Missing baseline scenarios: fixed'):
            self.compare_runs([run_data()] * 3, [candidate] * 3)

    def test_changed_deterministic_sample_is_rejected(self):
        with self.assertRaisesRegex(SystemExit, 'Behavior changed in deterministic sample: fixed'):
            self.compare_runs([run_data()] * 3, [run_data(sample=[2] * 8)] * 3)

    def test_inconsistent_round_is_rejected(self):
        for bad, message in ((run_data(sample=[2] * 8), 'Nondeterministic reference sample'),
                             (run_data(scenarios={}), 'Benchmark scenarios changed between rounds'),
                             (run_data(int_size=4), 'PHP runtime/settings changed')):
            with self.subTest(message=message), self.assertRaisesRegex(SystemExit, message):
                self.compare_runs([run_data()] * 3, [run_data(), bad, run_data()])

    def test_invalid_measurements_are_rejected(self):
        for ns in (0, -1, float('inf'), float('nan')):
            with self.subTest(ns=ns), self.assertRaisesRegex(SystemExit, 'Invalid measurement: fixed'):
                self.compare_runs([run_data()] * 3, [run_data(ns)] * 3)

    def test_worker_failure_is_rejected(self):
        for status, stderr in ((1, ''), (0, 'warning')):
            bad = subprocess.CompletedProcess([], status, '', stderr)
            with self.subTest(status=status), self.assertRaisesRegex(SystemExit, 'Benchmark worker failed'):
                self.compare_runs([bad], [run_data()] * 3)


if __name__ == '__main__':
    unittest.main()
