"""Unit tests for tools/ci_scope.py — the CI path-scope classifier.

Run with: python3 -m unittest discover -s tools/tests

License: GPL-2.0-or-later
"""

from __future__ import annotations

import io
import sys
import tempfile
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent.parent))

import ci_scope  # noqa: E402


class ClassifyPathTest(unittest.TestCase):
    def test_docs_paths(self) -> None:
        for path in (
            "README.md",
            "docs/README.md",
            "docs/design/public-portal.html",
            "content-creation/glossary.md",
            "LICENSE",
        ):
            with self.subTest(path=path):
                self.assertEqual(ci_scope.classify(path), "docs")

    def test_unit_only_paths(self) -> None:
        for path in (
            "tools/ci_scope.py",
            "tools/tests/test_ci_scope.py",
            "tools/owui-writer/docker-compose.mcp-writer.yml",
            "tests/Unit/Law/EurlexParserTest.php",
            "wiki_pages/MediaWiki/Addagent.wiki",
            "wiki_pages/Template/Book.wiki",
        ):
            with self.subTest(path=path):
                self.assertEqual(ci_scope.classify(path), "unit-only")

    def test_runtime_paths(self) -> None:
        for path in (
            "extensions/LibreScienceTools/includes/Hooks.php",
            "extensions/SimpleMathJax/extension.json",
            "seed/seed_instance.py",
            "dev/docker-compose.ci.yml",
            "dev/config/Extensions.php",
            "tools/install-geogebra.sh",
            "tools/install-plantuml.sh",
            "tests/e2e/run_e2e.py",
            "tests/fixtures/eurlex/example.xml",
            "Dockerfile.test",
            "composer.json",
            "phpunit.xml.dist",
            ".github/workflows/ci.yml",
            "unknown-root-file.txt",
        ):
            with self.subTest(path=path):
                self.assertEqual(ci_scope.classify(path), "runtime")


class ScopeAggregationTest(unittest.TestCase):
    def test_empty_scope_is_docs(self) -> None:
        self.assertEqual(ci_scope.scope_for([]), "docs")

    def test_docs_only(self) -> None:
        scope = ci_scope.scope_for(["README.md", "docs/README.md"])
        self.assertEqual(scope, "docs")
        self.assertEqual(
            ci_scope.outputs_for(scope),
            {"unit": "false", "integration": "false", "scope": "docs"},
        )

    def test_unit_only(self) -> None:
        scope = ci_scope.scope_for(["tools/ci_scope.py", "README.md"])
        self.assertEqual(scope, "unit-only")
        self.assertEqual(
            ci_scope.outputs_for(scope),
            {"unit": "true", "integration": "false", "scope": "unit-only"},
        )

    def test_runtime_wins_over_other_classes(self) -> None:
        scope = ci_scope.scope_for(
            ["README.md", "tools/ci_scope.py", "extensions/Portal/src/Hooks.php"]
        )
        self.assertEqual(scope, "runtime")
        self.assertEqual(
            ci_scope.outputs_for(scope),
            {"unit": "true", "integration": "true", "scope": "runtime"},
        )

    def test_full(self) -> None:
        self.assertEqual(
            ci_scope.outputs_for("full"),
            {"unit": "true", "integration": "true", "scope": "full"},
        )

    def test_cli_reads_changed_file(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            changed = Path(tmp) / "changed.txt"
            changed.write_text("README.md\ntools/foo.py\n", encoding="utf-8")
            out = io.StringIO()
            old_stdout, sys.stdout = sys.stdout, out
            try:
                rc = ci_scope.main(["--changed", str(changed)])
            finally:
                sys.stdout = old_stdout
            self.assertEqual(rc, 0)
            self.assertEqual(
                out.getvalue().splitlines(),
                ["unit=true", "integration=false", "scope=unit-only"],
            )

    def test_incremental_docs_delta_skips_integration(self) -> None:
        # Runtime PR + content-only delta from a green head: the runtime
        # tree is unchanged, so only the cheap unit layer runs.
        for delta_scope in ("docs", "unit-only"):
            with self.subTest(delta_scope=delta_scope):
                self.assertEqual(
                    ci_scope.outputs_for("runtime", delta_scope),
                    {
                        "unit": "true",
                        "integration": "false",
                        "scope": "runtime",
                        "incremental": "true",
                        "delta_scope": delta_scope,
                    },
                )

    def test_incremental_runtime_delta_keeps_integration(self) -> None:
        self.assertEqual(
            ci_scope.outputs_for("runtime", "runtime"),
            {"unit": "true", "integration": "true", "scope": "runtime"},
        )

    def test_incremental_no_scope_change_for_docs_pr(self) -> None:
        self.assertEqual(
            ci_scope.outputs_for("docs", "docs"),
            {"unit": "false", "integration": "false", "scope": "docs"},
        )

    def test_cli_with_delta_docs_only(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            changed = Path(tmp) / "changed.txt"
            changed.write_text("extensions/Portal/src/Hooks.php\n", encoding="utf-8")
            delta = Path(tmp) / "delta.txt"
            delta.write_text("wiki_pages/state.json\n", encoding="utf-8")
            out = io.StringIO()
            old_stdout, sys.stdout = sys.stdout, out
            try:
                rc = ci_scope.main(["--changed", str(changed), "--delta", str(delta)])
            finally:
                sys.stdout = old_stdout
            self.assertEqual(rc, 0)
            self.assertEqual(
                out.getvalue().splitlines(),
                [
                    "unit=true",
                    "integration=false",
                    "scope=runtime",
                    "incremental=true",
                    "delta_scope=unit-only",
                ],
            )

    def test_cli_with_delta_runtime_keeps_integration(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            changed = Path(tmp) / "changed.txt"
            changed.write_text("extensions/Portal/src/Hooks.php\n", encoding="utf-8")
            delta = Path(tmp) / "delta.txt"
            delta.write_text("extensions/Portal/src/Hooks.php\n", encoding="utf-8")
            out = io.StringIO()
            old_stdout, sys.stdout = sys.stdout, out
            try:
                rc = ci_scope.main(["--changed", str(changed), "--delta", str(delta)])
            finally:
                sys.stdout = old_stdout
            self.assertEqual(rc, 0)
            self.assertEqual(
                out.getvalue().splitlines(),
                ["unit=true", "integration=true", "scope=runtime"],
            )

    def test_cli_full_rejects_delta(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            delta = Path(tmp) / "delta.txt"
            delta.write_text("README.md\n", encoding="utf-8")
            self.assertEqual(ci_scope.main(["--full", "--delta", str(delta)]), 2)

    def test_cli_full(self) -> None:
        out = io.StringIO()
        old_stdout, sys.stdout = sys.stdout, out
        try:
            rc = ci_scope.main(["--full"])
        finally:
            sys.stdout = old_stdout
        self.assertEqual(rc, 0)
        self.assertEqual(
            out.getvalue().splitlines(),
            ["unit=true", "integration=true", "scope=full"],
        )


if __name__ == "__main__":
    unittest.main()
