#!/usr/bin/env python3
"""Classify a PR's changed files for GitHub Actions path gating.

The CI workflow runs two required checks on every PR (`unit` and
`integration`). This helper decides which of them actually need their heavy
steps, based on the files the PR touched:

* ``docs`` — markdown, ``LICENSE``, ``docs/``, ``content-creation/``:
  neither job runs its heavy steps.
* ``unit-only`` — ``tools/**`` (except ``tools/install-*.sh``),
  ``tests/Unit/**`` and ``wiki_pages/**``: the unit job runs, the 16 GB
  integration stack does not start. wiki_pages/ is unit-only because
  ``tests/Unit/WikiPagesContentLintTest`` guards the tracked templates/pages
  with the content lint (theme literals, unbalanced math).
* ``runtime`` — everything else (``extensions/**``, ``seed/**``,
  ``dev/**``, ``tests/e2e/**``, ``tests/fixtures/**``, install scripts,
  build/config files, ...): both jobs run.

Unknown paths are classified ``runtime`` — the conservative default so a
change that might affect the stack never silently skips it.

Output (appended to ``$GITHUB_OUTPUT`` by the workflow):

    unit=true|false
    integration=true|false
    scope=docs|unit-only|runtime|full

Usage::

    python3 tools/ci_scope.py --changed /tmp/changed-files.txt
    python3 tools/ci_scope.py --full

License: GPL-2.0-or-later
"""

from __future__ import annotations

import argparse
import re
import sys
from pathlib import Path

DOCS_ONLY_PATTERNS = (
    re.compile(r"\.md$"),
    re.compile(r"^LICENSE$"),
    re.compile(r"^docs/"),
    re.compile(r"^content-creation/"),
)

INSTALL_SCRIPT_PATTERN = re.compile(r"^tools/install-[^/]+\.sh$")


def classify(path: str) -> str:
    """Return ``docs``, ``unit-only`` or ``runtime`` for one changed path."""
    path = path.strip()
    if any(pattern.search(path) for pattern in DOCS_ONLY_PATTERNS):
        return "docs"
    # Install scripts are executed by the integration job — check before the
    # generic tools/ unit-only rule.
    if INSTALL_SCRIPT_PATTERN.match(path):
        return "runtime"
    if path.startswith("tools/") or path.startswith("tests/Unit/") or path.startswith("wiki_pages/"):
        return "unit-only"
    return "runtime"


def scope_for(paths: list[str]) -> str:
    """Aggregate path classifications into the PR-wide scope."""
    changed = [path.strip() for path in paths if path.strip()]
    if not changed:
        return "docs"
    classes = {classify(path) for path in changed}
    if "runtime" in classes:
        return "runtime"
    if "unit-only" in classes:
        return "unit-only"
    return "docs"


def outputs_for(scope: str) -> dict[str, str]:
    """Map a scope to the two job-gate booleans."""
    if scope == "full":
        return {"unit": "true", "integration": "true", "scope": "full"}
    return {
        "unit": "true" if scope in ("unit-only", "runtime") else "false",
        "integration": "true" if scope == "runtime" else "false",
        "scope": scope,
    }


def emit(outputs: dict[str, str], stream=None) -> None:
    if stream is None:
        stream = sys.stdout
    for key, value in outputs.items():
        print(f"{key}={value}", file=stream)


def parse_args(argv: list[str] | None = None) -> argparse.Namespace:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    group = parser.add_mutually_exclusive_group(required=True)
    group.add_argument(
        "--changed",
        type=Path,
        help="file with one changed path per line (git diff --name-only output)",
    )
    group.add_argument(
        "--full",
        action="store_true",
        help="manual dispatch / no PR base: run both jobs",
    )
    return parser.parse_args(argv)


def main(argv: list[str] | None = None) -> int:
    args = parse_args(argv)
    if args.full:
        emit(outputs_for("full"))
        return 0
    try:
        paths = args.changed.read_text(encoding="utf-8").splitlines()
    except OSError as exc:
        print(f"cannot read changed-files list {args.changed}: {exc}", file=sys.stderr)
        return 1
    emit(outputs_for(scope_for(paths)))
    return 0


if __name__ == "__main__":
    sys.exit(main())
