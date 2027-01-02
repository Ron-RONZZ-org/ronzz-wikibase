#!/usr/bin/env python3
"""Retry transient infrastructure failures in CI setup commands.

CI setup steps fetch things from the internet (Docker base images, apk/apt
packages, Composer/npm packages, pinned asset tarballs, the Wikibase fork
patch). A transient DNS/connection/5xx failure in one of those steps used to
fail the whole job and force a manual Re-run — which replays the complete
job (7-10 minutes for the integration stack) even though nothing in the
runtime tree changed.

This helper runs one setup command and retries ONLY transient
infrastructure failures, in the same job, at the failure point:

* the command's output is streamed live and captured for classification;
* a failure is retryable when its output carries a known transient-infra
  signature (DNS/name resolution, connection timeout/reset, TLS handshake,
  registry/CDN 429/5xx, apt/apk/composer/npm/git download failures) — or
  when the caller passes ``--retry-all`` for a pure, idempotent fetch step
  (e.g. a pinned-checksum asset installer);
* any other failure is deterministic and fails on attempt 1 — the same rule
  as the E2E runner's fixture-miss rule: fix the cause, do not retry it;
* at most ``--attempts`` (default 3) attempts with exponential backoff
  (``--delay`` base, default 5 s → 5 s, 10 s);
* a pass on a retry is reported loudly (``::warning title=CI RETRY::`` and a
  ``$GITHUB_STEP_SUMMARY`` line) so a flaky dependency never becomes
  invisible; exhausted attempts fail the step with a ``::error`` annotation.

It wraps setup commands only — never tests, assertions, seed/importers or
fixture validation (those are deterministic and must fail fast).

Usage::

    python3 tools/ci_retry.py -- docker build -f Dockerfile.test -t img .
    python3 tools/ci_retry.py --attempts 4 --retry-all -- bash tools/install-mathjax.sh
    # multi-line step body:
    python3 tools/ci_retry.py -- bash -c "$CI_RETRY_SCRIPT"

License: GPL-2.0-or-later
"""

from __future__ import annotations

import argparse
import os
import re
import subprocess
import sys
import time
from typing import Callable, Sequence

DEFAULT_ATTEMPTS = 3
DEFAULT_DELAY = 5.0


class RetryUsageError(Exception):
    """Invalid invocation of the retry helper."""


# Curated transient-infra signatures (case-insensitive). Unmatched failures
# are deterministic and never retried — extend this table when a new
# legitimate transient wording appears in CI logs.
TRANSIENT_PATTERNS: tuple[tuple[str, re.Pattern[str]], ...] = (
    (
        "DNS name resolution",
        re.compile(
            r"temporary failure in name resolution"
            r"|could not resolve host(?:name)?"
            r"|name or service not known"
            r"|no such host"
            r"|eai_again|eai_nodata|enotfound"
            r"|server misbehaving"
            r"|dns: transient error",
            re.IGNORECASE,
        ),
    ),
    (
        "connection timeout/reset",
        re.compile(
            r"i/o timeout"
            r"|connection timed out"
            r"|connect(?:ion)? timeout"
            r"|read timed out|readtimeout|operation timed out"
            r"|connection reset by peer"
            r"|connection refused"
            r"|broken pipe|unexpected eof|early eof|socket hang up"
            r"|remote end hung up unexpectedly|rpc failed"
            r"|ssl_error_syscall|openssl ssl_(?:read|write)"
            r"|tls handshake timeout"
            r"|net/http: request canceled"
            r"|http: server closed idle connection",
            re.IGNORECASE,
        ),
    ),
    (
        "transient HTTP status",
        re.compile(
            r"returned error: (?:429|5\d\d)"
            r"|http[^0-9\n]{0,20}(?:429|5\d\d)\b"
            r"|too many requests"
            r"|bad gateway"
            r"|service unavailable"
            r"|gateway time-?out",
            re.IGNORECASE,
        ),
    ),
    (
        "package-manager/composer/npm fetch failure",
        re.compile(
            r"temporary failure resolving"
            r"|failed to fetch"
            r"|network is unreachable"
            r"|network error"
            r"|temporary error \(try again later\)"
            r"|try again later"
            r"|curl error (?:6|7|18|28|35|52|56)"
            r"|could not be downloaded"
            r"|npm err! network"
            r"|etimedout|econnreset"
            r"|request to .* failed, reason:",
            re.IGNORECASE,
        ),
    ),
    (
        "docker registry fetch failure",
        re.compile(
            r"error pulling image configuration"
            r"|failed to resolve reference"
            r"|dial tcp",
            re.IGNORECASE,
        ),
    ),
)


def transient_category(log_text: str) -> str | None:
    """Label of the transient-infra signature found in `log_text`, or None."""
    for label, pattern in TRANSIENT_PATTERNS:
        if pattern.search(log_text):
            return label
    return None


def write_summary(line: str, stream=None) -> None:
    """Append a line to $GITHUB_STEP_SUMMARY when running in Actions."""
    path = os.environ.get("GITHUB_STEP_SUMMARY")
    if not path:
        return
    try:
        with open(path, "a", encoding="utf-8") as handle:
            handle.write(f"- ci_retry: {line}\n")
    except OSError as exc:
        # Non-fatal: the annotation/log line already carries the signal.
        print(f"ci_retry: warning: cannot write step summary {path}: {exc}", file=stream or sys.stderr)


def run_once(command: Sequence[str]) -> tuple[int, str]:
    """Run one attempt, streaming its output; returns (exit code, output)."""
    try:
        proc = subprocess.Popen(
            list(command),
            stdout=subprocess.PIPE,
            stderr=subprocess.STDOUT,
            text=True,
            errors="replace",
            bufsize=1,
        )
    except OSError as exc:
        print(f"ci_retry: cannot execute {command[0]!r}: {exc}", flush=True)
        return 127, ""
    assert proc.stdout is not None
    chunks: list[str] = []
    for line in proc.stdout:
        sys.stdout.write(line)
        sys.stdout.flush()
        chunks.append(line)
    returncode = proc.wait()
    return returncode, "".join(chunks)


def retry_command(
    command: Sequence[str],
    *,
    attempts: int = DEFAULT_ATTEMPTS,
    delay: float = DEFAULT_DELAY,
    retry_all: bool = False,
    sleep: Callable[[float], None] = time.sleep,
    run: Callable[[Sequence[str]], tuple[int, str]] = run_once,
    emit: Callable[[str], None] = print,
) -> int:
    """Run `command`, retrying only retryable failures; returns the exit code."""
    if not command:
        raise RetryUsageError("no command given (use: ci_retry.py [options] -- <command...>)")
    if attempts < 1:
        raise RetryUsageError(f"--attempts must be >= 1, got {attempts}")
    if delay < 0:
        raise RetryUsageError(f"--delay must be >= 0, got {delay}")

    for attempt in range(1, attempts + 1):
        returncode, log_text = run(command)
        if returncode == 0:
            if attempt > 1:
                emit(
                    f"::warning title=CI RETRY::command passed on attempt "
                    f"{attempt}/{attempts} after a transient infra failure"
                )
                write_summary(
                    f"passed on attempt {attempt}/{attempts} after a transient infra failure"
                )
            return 0

        category = transient_category(log_text)
        if not retry_all and category is None:
            emit(
                f"ci_retry: attempt {attempt}/{attempts} failed (exit {returncode}) "
                "with no transient-infra signature — not retrying"
            )
            return returncode

        label = category or "retry-all (pure fetch)"
        if attempt == attempts:
            emit(
                f"::error title=CI RETRY::command failed after {attempts} attempts "
                f"(exit {returncode}; last failure: {label})"
            )
            write_summary(
                f"FAILED after {attempts} attempts (exit {returncode}; last failure: {label})"
            )
            return returncode

        wait = delay * (2 ** (attempt - 1))
        emit(
            f"::warning title=CI RETRY::attempt {attempt}/{attempts} failed "
            f"transiently ({label}, exit {returncode}); retrying in {wait:g}s"
        )
        write_summary(
            f"attempt {attempt}/{attempts} failed transiently ({label}, exit {returncode}); "
            f"retrying in {wait:g}s"
        )
        if wait > 0:
            sleep(wait)
    # Unreachable: the final attempt returns in the loop.
    raise AssertionError("retry loop exited without a result")


def parse_args(argv: list[str] | None = None) -> argparse.Namespace:
    parser = argparse.ArgumentParser(
        description=__doc__.splitlines()[0],
        epilog="Example: python3 tools/ci_retry.py --attempts 3 -- docker build .",
    )
    parser.add_argument("--attempts", type=int, default=DEFAULT_ATTEMPTS,
                        help=f"maximum attempts (default {DEFAULT_ATTEMPTS})")
    parser.add_argument("--delay", type=float, default=DEFAULT_DELAY,
                        help=f"base backoff delay in seconds, doubled per retry (default {DEFAULT_DELAY:g})")
    parser.add_argument("--retry-all", action="store_true",
                        help="retry any failure of a pure, idempotent fetch step "
                             "regardless of the output signature")
    parser.add_argument("command", nargs=argparse.REMAINDER,
                        help="the command to run (after --)")
    return parser.parse_args(argv)


def main(argv: list[str] | None = None) -> int:
    args = parse_args(argv)
    command = list(args.command)
    if command and command[0] == "--":
        command = command[1:]
    try:
        return retry_command(
            command,
            attempts=args.attempts,
            delay=args.delay,
            retry_all=args.retry_all,
        )
    except RetryUsageError as exc:
        print(f"ci_retry: {exc}", file=sys.stderr)
        return 2


if __name__ == "__main__":
    sys.exit(main())
