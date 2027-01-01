"""Unit tests for tools/ci_e2e_runner.py (the catalogue-driven E2E runner)
and the CI suite catalogue / quarantine register integrity.

Run with: python3 -m unittest discover -s tools/tests

License: GPL-2.0-or-later
"""

from __future__ import annotations

import datetime as dt
import json
import re
import sys
import tempfile
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent.parent))

import ci_e2e_runner as runner  # noqa: E402

REPO_ROOT = Path(__file__).resolve().parent.parent.parent
CI_YML = REPO_ROOT / ".github" / "workflows" / "ci.yml"


class CatalogueIntegrityTest(unittest.TestCase):
    def setUp(self) -> None:
        self.suites = runner.load_catalogue(runner.DEFAULT_CATALOGUE)

    def test_every_suite_command_references_existing_scripts(self) -> None:
        self.assertGreater(len(self.suites), 20)
        for suite in self.suites:
            command = suite["run"]
            for path in re.findall(r"tests/e2e/[\w./-]+\.(?:py|mjs|sh)", command):
                self.assertTrue(
                    (REPO_ROOT / path).is_file(),
                    f"suite {suite['key']!r} references missing script {path}",
                )

    def test_ci_only_input_choices_match_the_catalogue(self) -> None:
        # The workflow's dispatch-only `only` choice list must stay in step
        # with the catalogue keys — drift would offer a key the runner
        # rejects (or omit a suite).
        text = CI_YML.read_text(encoding="utf-8")
        m = re.search(
            r"\n      only:\n(?:        .*\n)*?        options:\n((?:          - .*\n)+)",
            text,
        )
        self.assertIsNotNone(m, "ci.yml has no workflow_dispatch `only` options list")
        options = [line.strip()[2:].strip() for line in m.group(1).splitlines()]
        keys = [suite["key"] for suite in self.suites]
        self.assertEqual(["all"] + keys, options)

    def test_ci_yml_runs_the_runner_and_exports_only(self) -> None:
        text = CI_YML.read_text(encoding="utf-8")
        self.assertIn("tools/ci_e2e_runner.py", text)
        self.assertIn("ONLY_SUITE", text)
        self.assertIn("--validate", text)


class QuarantineTest(unittest.TestCase):
    def test_default_quarantine_file_is_valid(self) -> None:
        self.assertEqual(runner.validate(runner.DEFAULT_CATALOGUE, runner.DEFAULT_QUARANTINE), [])

    def _write(self, directory: Path, name: str, payload: dict) -> Path:
        path = directory / name
        path.write_text(json.dumps(payload), encoding="utf-8")
        return path

    def test_unknown_suite_key_is_rejected(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            q = self._write(Path(tmp), "q.json", {"suites": {
                "nope": {"issue": "#1", "reason": "x", "expires": "2999-01-01"},
            }})
            errors = runner.validate(runner.DEFAULT_CATALOGUE, q)
            self.assertTrue(any("not in the suite catalogue" in e for e in errors))

    def test_expired_entry_is_a_validation_error(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            q = self._write(Path(tmp), "q.json", {"suites": {
                "pages": {"issue": "#363", "reason": "race", "expires": "2020-01-01"},
            }})
            errors = runner.validate(runner.DEFAULT_CATALOGUE, q, today=dt.date(2027, 1, 1))
            self.assertTrue(any("expired on 2020-01-01" in e for e in errors))

    def test_bad_issue_and_missing_reason_rejected(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            q = self._write(Path(tmp), "q.json", {"suites": {
                "pages": {"issue": "363", "reason": "", "expires": "2999-01-01"},
            }})
            with self.assertRaises(runner.RunnerError):
                runner.load_quarantine(q)

    def test_active_quarantine_ignores_expired_entries(self) -> None:
        entries = {
            "pages": {"issue": "#1", "reason": "r", "expires": "2027-01-15"},
            "xss": {"issue": "#2", "reason": "r", "expires": "2026-12-31"},
        }
        active = runner.active_quarantine(entries, today=dt.date(2027, 1, 1))
        self.assertEqual(list(active), ["pages"])


class DecisionTest(unittest.TestCase):
    def test_pass_is_pass_without_retry(self) -> None:
        calls = []
        status, attempts, _ = runner.decide("k", 0, "", None, lambda: calls.append(1))
        self.assertEqual((status, attempts), (runner.PASS, 1))
        self.assertEqual(calls, [])

    def test_deterministic_exit_code_is_not_retried(self) -> None:
        calls = []
        status, attempts, note = runner.decide(
            "k", 2, "", {"issue": "#1", "reason": "r", "expires": "2999-01-01"},
            lambda: calls.append(1),
        )
        self.assertEqual(status, runner.FAIL)
        self.assertEqual(attempts, 1)
        self.assertEqual(calls, [])
        self.assertIn("deterministic", note)

    def test_fixture_miss_marker_is_not_retried(self) -> None:
        calls = []
        status, attempts, _ = runner.decide(
            "k", 1,
            "[k] FlowError: FixtureMissingException: No HTTP fixture for GET https://x/",
            None,
            lambda: calls.append(1),
        )
        self.assertEqual((status, attempts), (runner.FAIL, 1))
        self.assertEqual(calls, [])

    def test_quarantined_failure_is_downgraded_without_retry(self) -> None:
        calls = []
        q = {"issue": "#363", "reason": "race", "expires": "2999-01-01"}
        status, attempts, note = runner.decide("k", 1, "boom", q, lambda: calls.append(1))
        self.assertEqual(status, runner.QUARANTINED_FAIL)
        self.assertEqual(attempts, 1)
        self.assertEqual(calls, [])
        self.assertIn("#363", note)

    def test_retry_pass_is_flaky(self) -> None:
        status, attempts, note = runner.decide("k", 1, "boom", None, lambda: (0, "fine"))
        self.assertEqual((status, attempts), (runner.FLAKY, 2))
        self.assertIn("passed on retry", note)

    def test_retry_fail_is_fail(self) -> None:
        status, attempts, note = runner.decide("k", 1, "boom", None, lambda: (1, "boom again"))
        self.assertEqual((status, attempts), (runner.FAIL, 2))
        self.assertIn("failed twice", note)


class OnlyFilterTest(unittest.TestCase):
    def test_unknown_only_key_exits_2(self) -> None:
        rc = runner.main(["--only", "no-such-suite"])
        self.assertEqual(rc, 2)

    def test_only_skips_other_suites(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            catalogue = Path(tmp) / "cat.json"
            catalogue.write_text(json.dumps({"suites": [
                {"key": "one", "name": "first", "run": "true"},
                {"key": "two", "name": "second", "run": "exit 3"},
            ]}), encoding="utf-8")
            quarantine = Path(tmp) / "q.json"
            quarantine.write_text('{"suites": {}}', encoding="utf-8")
            rc = runner.main(["--catalogue", str(catalogue), "--quarantine", str(quarantine),
                              "--only", "one"])
            self.assertEqual(rc, 0)


if __name__ == "__main__":
    unittest.main()
