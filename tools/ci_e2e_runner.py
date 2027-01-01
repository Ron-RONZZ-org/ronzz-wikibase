#!/usr/bin/env python3
"""Catalogue-driven runner for the integration job's E2E suites.

Replaces the wall of hand-written per-suite workflow steps in
`.github/workflows/ci.yml` with one step that reads `tests/e2e/ci-suites.json`
(the single source of truth for suite order, names and commands):

* `only=<key>` (workflow_dispatch-only, validated here) runs one suite on the
  already-booted stack for debugging — unknown keys abort, skipped suites are
  reported as SKIP and a partial run labels itself loudly;
* a failed suite is retried ONCE in the same job (same booted stack — no
  second 7-10 minute job): a pass on retry is reported as FLAKY with a
  warning annotation, a second failure is a hard FAIL;
* deterministic failures are never retried: exit code 2, or an output
  carrying the HTTP-fixture-miss marker ("FixtureMissingException" /
  "No HTTP fixture for") — those are test bugs to fix, not timing races;
* suites listed in `tests/e2e/quarantine.json` with an unexpired `expires`
  date are downgraded: the suite still RUNS and reports QUARANTINED FAIL
  (warning annotation, job failure suppressed) so a known flake does not
  block merges while its issue is open. An EXPIRED entry is a validation
  error (the unit job's `--validate` step fails): fix the flake or renew it
  in a reviewed PR — quarantine is never a permanent hiding place.

Results are printed as a summary table and written to `$GITHUB_STEP_SUMMARY`.
Exit code: 0 when no suite FAILed, 1 on validation errors or FAIL, 2 on an
unknown `only` key.

Stdlib only (like the rest of tools/).
"""

from __future__ import annotations

import argparse
import datetime as dt
import json
import os
import re
import subprocess
import sys
from pathlib import Path

REPO_ROOT = Path(__file__).resolve().parent.parent
DEFAULT_CATALOGUE = REPO_ROOT / "tests" / "e2e" / "ci-suites.json"
DEFAULT_QUARANTINE = REPO_ROOT / "tests" / "e2e" / "quarantine.json"

# Output markers of a deterministic (non-retryable) failure.
DETERMINISTIC_MARKERS = ("FixtureMissingException", "No HTTP fixture for")

PASS = "PASS"
FLAKY = "FLAKY"
FAIL = "FAIL"
QUARANTINED_FAIL = "QUARANTINED FAIL"
SKIP = "SKIP"

ISSUE_RE = re.compile(r"^#\d+$")
DATE_RE = re.compile(r"^\d{4}-\d{2}-\d{2}$")


class RunnerError(Exception):
    """A catalogue/quarantine format or configuration error."""


# --------------------------------------------------------------- loading


def load_catalogue(path: Path) -> list[dict]:
    """The ordered suite list from the catalogue file (validated)."""
    try:
        data = json.loads(path.read_text(encoding="utf-8"))
    except (OSError, ValueError) as exc:
        raise RunnerError(f"cannot read suite catalogue {path}: {exc}") from None
    suites = data.get("suites") if isinstance(data, dict) else None
    if not isinstance(suites, list) or not suites:
        raise RunnerError(f"suite catalogue {path}: missing non-empty 'suites' list")
    seen: set[str] = set()
    for index, suite in enumerate(suites):
        if not isinstance(suite, dict):
            raise RunnerError(f"suite catalogue {path}: entry {index} is not an object")
        key = suite.get("key")
        name = suite.get("name")
        run = suite.get("run")
        if not isinstance(key, str) or not re.fullmatch(r"[a-z0-9_]+", key):
            raise RunnerError(f"suite catalogue {path}: entry {index} has an invalid key {key!r}")
        if key in seen:
            raise RunnerError(f"suite catalogue {path}: duplicate suite key {key!r}")
        seen.add(key)
        if not isinstance(name, str) or not name.strip():
            raise RunnerError(f"suite catalogue {path}: suite {key!r} has no name")
        if not isinstance(run, str) or not run.strip():
            raise RunnerError(f"suite catalogue {path}: suite {key!r} has no command")
    return suites


def parse_expiry(value: object, where: str) -> dt.date:
    if not isinstance(value, str) or not DATE_RE.match(value):
        raise RunnerError(f"{where}: 'expires' must be a YYYY-MM-DD date, got {value!r}")
    try:
        return dt.date.fromisoformat(value)
    except ValueError as exc:
        raise RunnerError(f"{where}: invalid 'expires' date {value!r}: {exc}") from None


def load_quarantine(path: Path) -> dict[str, dict]:
    """Quarantine entries keyed by suite key (schema-validated)."""
    if not path.exists():
        return {}
    try:
        data = json.loads(path.read_text(encoding="utf-8"))
    except (OSError, ValueError) as exc:
        raise RunnerError(f"cannot read quarantine file {path}: {exc}") from None
    entries = data.get("suites") if isinstance(data, dict) else None
    if not isinstance(entries, dict):
        raise RunnerError(f"quarantine file {path}: missing 'suites' object")
    for key, entry in entries.items():
        where = f"quarantine file {path}: suite {key!r}"
        if not isinstance(entry, dict):
            raise RunnerError(f"{where}: entry must be an object")
        issue = entry.get("issue")
        if not isinstance(issue, str) or not ISSUE_RE.match(issue):
            raise RunnerError(f"{where}: 'issue' must be an issue reference like '#123', got {issue!r}")
        reason = entry.get("reason")
        if not isinstance(reason, str) or not reason.strip():
            raise RunnerError(f"{where}: 'reason' must be a non-empty string")
        parse_expiry(entry.get("expires"), where)
    return entries


def active_quarantine(entries: dict[str, dict], today: dt.date | None = None) -> dict[str, dict]:
    """Only the entries whose expiry is today or later (expired = ignored)."""
    today = today or dt.date.today()
    return {
        key: entry for key, entry in entries.items()
        if dt.date.fromisoformat(entry["expires"]) >= today
    }


def validate(catalogue_path: Path, quarantine_path: Path, today: dt.date | None = None) -> list[str]:
    """Catalogue/quarantine consistency and expiry errors ([] when valid)."""
    today = today or dt.date.today()
    errors: list[str] = []
    try:
        suites = load_catalogue(catalogue_path)
    except RunnerError as exc:
        return [str(exc)]
    keys = {suite["key"] for suite in suites}
    try:
        entries = load_quarantine(quarantine_path)
    except RunnerError as exc:
        return [str(exc)]
    for key, entry in entries.items():
        if key not in keys:
            errors.append(
                f"quarantine file {quarantine_path}: suite {key!r} is not in the suite catalogue "
                f"({catalogue_path})"
            )
            continue
        expires = dt.date.fromisoformat(entry["expires"])
        if expires < today:
            errors.append(
                f"quarantine file {quarantine_path}: suite {key!r} ({entry['issue']}) expired on "
                f"{entry['expires']} — fix the flake or renew the expiry in a reviewed PR"
            )
    return errors


# -------------------------------------------------------------- execution


def is_deterministic_failure(returncode: int, log_text: str) -> bool:
    """Exit code 2 = deterministic configuration/contract failure; the HTTP
    fixture-miss markers are a fixture gap (a test bug) — neither is retried."""
    if returncode == 2:
        return True
    return any(marker in log_text for marker in DETERMINISTIC_MARKERS)


def run_suite(key: str, command: str) -> tuple[int, str]:
    """Run one suite's shell command, streaming its output prefixed with the
    suite key; returns (exit code, captured output)."""
    print(f"::group::{key}", flush=True)
    proc = subprocess.Popen(
        ["bash", "-c", command],
        cwd=str(REPO_ROOT),
        env=dict(os.environ),
        stdout=subprocess.PIPE,
        stderr=subprocess.STDOUT,
        text=True,
        errors="replace",
        bufsize=1,
    )
    assert proc.stdout is not None
    chunks: list[str] = []
    for line in proc.stdout:
        sys.stdout.write(f"[{key}] {line}")
        sys.stdout.flush()
        chunks.append(line)
    returncode = proc.wait()
    print("::endgroup::", flush=True)
    return returncode, "".join(chunks)


def decide(
    key: str,
    returncode: int,
    log_text: str,
    quarantined: dict | None,
    run_again,
) -> tuple[str, int, str]:
    """Turn a first attempt into a result row.

    `run_again()` returns (returncode, log_text) for the single retry.
    Returns (status, attempts, note).
    """
    if returncode == 0:
        return PASS, 1, ""
    if is_deterministic_failure(returncode, log_text):
        return FAIL, 1, "deterministic failure (not retried — fixture/contract error)"
    if quarantined is not None:
        return QUARANTINED_FAIL, 1, f"{quarantined['issue']} — {quarantined['reason']}"
    print(
        f"::warning title=RETRY::{key} failed (exit {returncode}); "
        "retrying once in the same job",
        flush=True,
    )
    returncode2, log_text2 = run_again()
    if returncode2 == 0:
        return FLAKY, 2, "failed once, passed on retry"
    del log_text2
    return FAIL, 2, f"failed twice (exit {returncode} then {returncode2})"


def write_summary(rows: list[tuple[str, str, str, int, str]], only: str) -> None:
    """Print the result table and append it to $GITHUB_STEP_SUMMARY."""
    partial = only not in ("", "all")
    header = "| Suite | Result | Attempts | Note |\n|---|---|---|---|"
    lines = [header]
    for key, name, status, attempts, note in rows:
        lines.append(f"| `{key}` | {status} | {attempts} | {note} |")
    table = "\n".join(lines)
    print("\n=== E2E suite results ===")
    print(table)
    summary_path = os.environ.get("GITHUB_STEP_SUMMARY")
    if not summary_path:
        return
    with open(summary_path, "a", encoding="utf-8") as handle:
        if partial:
            handle.write(
                f"> **Partial integration run** — only `{only}` was selected via "
                "`workflow_dispatch only=<suite>`; this is NOT a full gate.\n\n"
            )
        handle.write("## E2E suites\n\n" + table + "\n")


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--catalogue", type=Path, default=DEFAULT_CATALOGUE,
                        help="suite catalogue JSON (default: tests/e2e/ci-suites.json)")
    parser.add_argument("--quarantine", type=Path, default=DEFAULT_QUARANTINE,
                        help="quarantine JSON (default: tests/e2e/quarantine.json)")
    parser.add_argument("--only", default=os.environ.get("ONLY_SUITE", ""),
                        help="run only this suite key (or 'all' / empty for every suite)")
    parser.add_argument("--validate", action="store_true",
                        help="validate the catalogue and quarantine file, then exit")
    args = parser.parse_args(argv)

    errors = validate(args.catalogue, args.quarantine)
    if errors:
        for error in errors:
            print(f"::error title=CI CONFIG::{error}")
        if args.validate:
            return 1
        # An invalid quarantine entry (e.g. expired) must block a real run
        # too — otherwise the expiry gate is advisory only.
        return 1
    if args.validate:
        print("suite catalogue and quarantine file valid")
        return 0

    suites = load_catalogue(args.catalogue)
    quarantine = active_quarantine(load_quarantine(args.quarantine))
    only = (args.only or "").strip()
    if only and only != "all":
        known = {suite["key"] for suite in suites}
        if only not in known:
            print(
                f"::error title=ONLY SUITE::unknown suite key {only!r}; "
                f"known keys: {', '.join(sorted(known))}",
            )
            return 2
        print(
            f"::warning::Partial integration run — only '{only}' selected; NOT a full gate"
        )

    rows: list[tuple[str, str, str, int, str]] = []
    exit_code = 0
    for suite in suites:
        key, name, command = suite["key"], suite["name"], suite["run"]
        if only and only != "all" and key != only:
            rows.append((key, name, SKIP, 0, "not selected (only=" + only + ")"))
            continue
        print(f"\n===== {name} ({key}) =====", flush=True)
        returncode, log_text = run_suite(key, command)
        status, attempts, note = decide(
            key,
            returncode,
            log_text,
            quarantine.get(key),
            run_again=lambda: run_suite(key, command),
        )
        if status == FLAKY:
            print(f"::warning title=FLAKY::{key} failed once and passed on retry ({name})")
        elif status == QUARANTINED_FAIL:
            print(
                f"::warning title=QUARANTINED::{key} failed ({note}) — {name}"
            )
        elif status == FAIL:
            print(f"::error title=FAIL::{key} ({note}) — {name}")
            exit_code = 1
        rows.append((key, name, status, attempts, note))

    write_summary(rows, only)
    return exit_code


if __name__ == "__main__":
    try:
        sys.exit(main())
    except RunnerError as exc:
        print(f"::error title=CI RUNNER::{exc}")
        sys.exit(1)
