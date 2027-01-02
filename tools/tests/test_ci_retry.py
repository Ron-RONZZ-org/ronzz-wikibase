"""Unit tests for tools/ci_retry.py — the transient infra retry helper.

Run with: python3 -m unittest discover -s tools/tests

License: GPL-2.0-or-later
"""

from __future__ import annotations

import os
import re
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent.parent))

import ci_retry  # noqa: E402

REPO_ROOT = Path(__file__).resolve().parent.parent.parent
CI_YML = REPO_ROOT / ".github" / "workflows" / "ci.yml"


class TransientClassificationTest(unittest.TestCase):
    def test_transient_signatures(self) -> None:
        # Each real-world CI log fragment must be recognised as transient.
        samples = [
            # The real unit-job Docker build failure (apk DNS error).
            "WARNING: fetching https://dl-cdn.alpinelinux.org/alpine/v3.21/main/aarch64/APKINDEX.tar.gz: "
            "DNS: transient error (try again later)",
            "ERROR: https://dl-cdn.alpinelinux.org/alpine/v3.21/main: temporary error (try again later)",
            "curl: (6) Could not resolve host: raw.githubusercontent.com",
            "fatal: unable to access 'https://github.com/wikimedia/mediawiki-extensions-Cite.git/': "
            "Could not resolve host: github.com",
            "getaddrinfo EAI_AGAIN registry.npmjs.org",
            "lookup cdn.alpinelinux.org: no such host",
            "Get \"https://registry-1.docker.io/v2/\": net/http: TLS handshake timeout",
            "dial tcp 104.16.1.1:443: i/o timeout",
            "fatal: early EOF",
            "npm ERR! socket hang up",
            "curl: (28) Operation timed out after 60000 milliseconds",
            "HTTP 503 Service Unavailable",
            "The requested URL returned error: 502",
            "HTTP 429 Too Many Requests",
            "E: Failed to fetch http://deb.debian.org/debian/dists/noble/InRelease "
            "Temporary failure resolving 'deb.debian.org'",
            "ERROR: https://dl-cdn.alpinelinux.org/alpine/v3.21/main: network error "
            "(check Internet connection and firewall)",
            "The \"https://repo.packagist.org/packages.json\" file could not be downloaded",
            "npm ERR! network request to https://registry.npmjs.org/playwright failed, reason: "
            "connect ETIMEDOUT 104.16.1.1:443",
            "curl: (56) Recv failure: Connection reset by peer",
            "Error response from daemon: Get \"https://registry-1.docker.io/v2/\": "
            "net/http: request canceled while waiting for connection",
            "failed to resolve reference \"docker.io/library/composer:2\"",
            "error pulling image configuration: download failed after attempts=6: unexpected EOF",
        ]
        for text in samples:
            with self.subTest(text=text[:60]):
                self.assertIsNotNone(ci_retry.transient_category(text))

    def test_each_category_is_reachable(self) -> None:
        cases = {
            "DNS name resolution": "Could not resolve host: cdn.alpinelinux.org",
            "connection timeout/reset": "Connection reset by peer",
            "transient HTTP status": "HTTP 503 Service Unavailable",
            "package-manager/composer/npm fetch failure": "E: Failed to fetch http://deb.debian.org/x",
            "docker registry fetch failure": "error pulling image configuration",
        }
        for expected_label, text in cases.items():
            with self.subTest(label=expected_label):
                self.assertEqual(ci_retry.transient_category(text), expected_label)

    def test_deterministic_failures_are_not_classified(self) -> None:
        texts = [
            "Parse error: syntax error, unexpected token",
            "E: Unable to locate package pandoc",
            "fatal: destination path 'Cite' already exists and is not an empty directory.",
            "install-plantuml.sh: checksum mismatch — expected abc, got def",
            "FixtureMissingException: No HTTP fixture for GET https://example.org/",
            "ERROR: Unable to lock database: Permission denied",
            "The requested URL returned error: 404",
            "phpunit: 2 tests failed",
            "",
        ]
        for text in texts:
            with self.subTest(text=text[:60]):
                self.assertIsNone(ci_retry.transient_category(text))


class RetryCommandTest(unittest.TestCase):
    def _run(self, outcomes, **kwargs):
        """Drive retry_command with a scripted sequence of (code, text)."""
        calls: list[tuple[str, ...]] = []
        sleeps: list[float] = []
        emitted: list[str] = []
        script = list(outcomes)

        def fake_run(command):
            calls.append(tuple(command))
            return script[min(len(calls) - 1, len(script) - 1)]

        code = ci_retry.retry_command(
            ["fake-command"],
            run=fake_run,
            sleep=sleeps.append,
            emit=emitted.append,
            **kwargs,
        )
        return code, calls, sleeps, emitted

    def test_success_first_attempt(self) -> None:
        code, calls, sleeps, emitted = self._run([(0, "ok\n")])
        self.assertEqual(code, 0)
        self.assertEqual(len(calls), 1)
        self.assertEqual(sleeps, [])
        self.assertFalse(any("::warning" in line for line in emitted))

    def test_transient_failure_then_success_is_flagged(self) -> None:
        code, calls, sleeps, emitted = self._run([
            (1, "curl: (6) Could not resolve host: example.org\n"),
            (0, "ok\n"),
        ])
        self.assertEqual(code, 0)
        self.assertEqual(len(calls), 2)
        self.assertEqual(sleeps, [5.0])
        self.assertTrue(any("DNS name resolution" in line for line in emitted))
        self.assertTrue(any("passed on attempt 2/3" in line for line in emitted))

    def test_deterministic_failure_is_not_retried(self) -> None:
        code, calls, sleeps, emitted = self._run([(1, "E: Unable to locate package pandoc\n")])
        self.assertEqual(code, 1)
        self.assertEqual(len(calls), 1)
        self.assertEqual(sleeps, [])
        self.assertTrue(any("not retrying" in line for line in emitted))

    def test_exhausted_transient_failures_fail_with_error_annotation(self) -> None:
        dns = "fatal: unable to access: Could not resolve host: github.com\n"
        code, calls, sleeps, emitted = self._run([(1, dns), (1, dns), (1, dns)])
        self.assertEqual(code, 1)
        self.assertEqual(len(calls), 3)
        self.assertEqual(sleeps, [5.0, 10.0])
        self.assertTrue(any("::error title=CI RETRY::" in line for line in emitted))

    def test_single_attempt_does_not_sleep(self) -> None:
        code, calls, sleeps, emitted = self._run(
            [(1, "Could not resolve host: example.org\n")], attempts=1
        )
        self.assertEqual(code, 1)
        self.assertEqual(len(calls), 1)
        self.assertEqual(sleeps, [])
        self.assertTrue(any("after 1 attempts" in line for line in emitted))

    def test_retry_all_retries_any_failure(self) -> None:
        code, calls, sleeps, emitted = self._run(
            [(1, "checksum mismatch — expected a, got b\n"), (0, "ok\n")],
            retry_all=True,
        )
        self.assertEqual(code, 0)
        self.assertEqual(len(calls), 2)
        self.assertEqual(sleeps, [5.0])
        self.assertTrue(any("retry-all" in line for line in emitted))

    def test_retry_all_still_fails_after_attempts(self) -> None:
        code, calls, _sleeps, _emitted = self._run(
            [(2, "deterministic-looking failure\n")], retry_all=True
        )
        self.assertEqual(code, 2)
        self.assertEqual(len(calls), 3)

    def test_invalid_usage_raises(self) -> None:
        with self.assertRaises(ci_retry.RetryUsageError):
            ci_retry.retry_command([], run=lambda c: (0, ""))
        with self.assertRaises(ci_retry.RetryUsageError):
            ci_retry.retry_command(["x"], attempts=0, run=lambda c: (0, ""))
        with self.assertRaises(ci_retry.RetryUsageError):
            ci_retry.retry_command(["x"], delay=-1, run=lambda c: (0, ""))


class StepSummaryTest(unittest.TestCase):
    def test_writes_summary_when_env_set(self) -> None:
        with tempfile.NamedTemporaryFile("r", suffix=".md") as handle:
            old = os.environ.get("GITHUB_STEP_SUMMARY")
            os.environ["GITHUB_STEP_SUMMARY"] = handle.name
            try:
                ci_retry.write_summary("attempt 1/3 failed transiently (DNS name resolution)")
                content = Path(handle.name).read_text(encoding="utf-8")
            finally:
                if old is None:
                    os.environ.pop("GITHUB_STEP_SUMMARY", None)
                else:
                    os.environ["GITHUB_STEP_SUMMARY"] = old
        self.assertIn("ci_retry: attempt 1/3 failed transiently", content)


class CliTest(unittest.TestCase):
    def _cli(self, *args: str) -> subprocess.CompletedProcess[str]:
        return subprocess.run(
            [sys.executable, str(REPO_ROOT / "tools" / "ci_retry.py"), *args],
            capture_output=True,
            text=True,
            timeout=30,
        )

    def test_successful_command(self) -> None:
        proc = self._cli("--delay", "0", "--", "bash", "-c", "echo hello; exit 0")
        self.assertEqual(proc.returncode, 0, proc.stderr)
        self.assertIn("hello", proc.stdout)

    def test_transient_failure_retried_in_process(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            counter = Path(tmp) / "count"
            script = (
                f"n=$(cat {counter} 2>/dev/null || echo 0); n=$((n+1)); "
                f"echo $n > {counter}; "
                "if [ \"$n\" = 1 ]; then echo 'Could not resolve host: example.org' >&2; exit 1; fi; "
                "echo ok"
            )
            proc = self._cli("--attempts", "2", "--delay", "0", "--", "bash", "-c", script)
            attempts = counter.read_text(encoding="utf-8").strip()
        self.assertEqual(proc.returncode, 0, proc.stderr)
        self.assertEqual(attempts, "2")
        self.assertIn("passed on attempt 2/2", proc.stdout)

    def test_deterministic_failure_not_retried(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            counter = Path(tmp) / "count"
            script = (
                f"n=$(cat {counter} 2>/dev/null || echo 0); n=$((n+1)); "
                f"echo $n > {counter}; echo 'syntax error'; exit 1"
            )
            proc = self._cli("--attempts", "3", "--delay", "0", "--", "bash", "-c", script)
            attempts = counter.read_text(encoding="utf-8").strip()
        self.assertEqual(proc.returncode, 1)
        self.assertEqual(attempts, "1")
        self.assertIn("not retrying", proc.stdout)

    def test_missing_command_exits_2(self) -> None:
        proc = self._cli()
        self.assertEqual(proc.returncode, 2)


class WorkflowWiringTest(unittest.TestCase):
    """ci.yml must wrap every network-bearing setup step and no test step."""

    WRAPPED_STEPS = (
        "Build test image",
        "Install dev dependencies",
        "Load or pull stack images",
        "Install WikibaseCitation composer deps (citeproc-php)",
        "Install the stock Cite extension (issue #24)",
        "Install diagram rendering binaries (graphviz mscgen + pinned plantuml jar)",
        "Install pandoc (source-page archive)",
        "Install MathJax assets (SimpleMathJax local mode)",
        "Install GeoGebra app bundle (GeoGebra local mode)",
        "Install Pyodide assets (Pyodide4MediaWiki local mode)",
        "Apply Wikibase fork patch (redirect tracking category)",
        "Install Playwright (browser UX E2E)",
    )
    FAIL_FAST_STEPS = (
        "PHPUnit (52 unit tests)",
        "Seed unit tests",
        "Tools unit tests",
        "Seed dry-run (offline plan)",
        "D1 importers — vocabulary (property, class, language)",
        "D2 seed — dogfood entities + config emission",
        "Run E2E suites (catalogue runner — retry / quarantine / only)",
    )

    @classmethod
    def setUpClass(cls) -> None:
        text = CI_YML.read_text(encoding="utf-8")
        cls.blocks: dict[str, str] = {}
        current_name: str | None = None
        current: list[str] = []
        for line in text.splitlines():
            match = re.match(r"^      - name: (.+)$", line)
            if match:
                if current_name is not None:
                    cls.blocks[current_name] = "\n".join(current)
                current_name = match.group(1).strip()
                current = [line]
            elif current_name is not None:
                current.append(line)
        if current_name is not None:
            cls.blocks[current_name] = "\n".join(current)

    def test_network_setup_steps_use_ci_retry(self) -> None:
        for name in self.WRAPPED_STEPS:
            with self.subTest(step=name):
                self.assertIn(name, self.blocks, f"ci.yml has no step {name!r}")
                self.assertIn("tools/ci_retry.py", self.blocks[name])

    def test_test_and_seed_steps_are_not_wrapped(self) -> None:
        for name in self.FAIL_FAST_STEPS:
            with self.subTest(step=name):
                self.assertIn(name, self.blocks, f"ci.yml has no step {name!r}")
                self.assertNotIn("tools/ci_retry.py", self.blocks[name])


if __name__ == "__main__":
    unittest.main()
