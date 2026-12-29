#!/usr/bin/env python3
"""Fingerprint a bot flood from the wiki's nginx access log.

Usage: nginx_flood_report.py [--log PATH] [--minutes N] [--top N]

Reads the last N minutes of the timed access log and reports the status
breakdown, the distinct client IPs and the most frequent request signatures
(the query arguments, normalised). A signature that takes a large share of the
window is the candidate for an nginx `map` block (or, better, a Cloudflare WAF
rule): this is how the 2026-12-29 `returnto`/`Special:Badtitle` flood, which
the wiki had already logged for hours, becomes a rule in one step.

License: GPL-2.0-or-later
"""

from __future__ import annotations

import argparse
import re
import sys
import time
import urllib.parse
from collections import Counter
from datetime import datetime, timezone
from pathlib import Path

MONTHS = {m: i for i, m in enumerate(
    "Jan Feb Mar Apr May Jun Jul Aug Sep Oct Nov Dec".split(), start=1)}

LINE = re.compile(
    r'^(\S+) \S+ \S+ \[(\d{2})/(\w{3})/(\d{4}):(\d{2}):(\d{2}):(\d{2}) [^\]]*\] '
    r'"(\S+) (\S+) [^"]*" (\d{3}) '
)


def parse_line(line: str) -> tuple[float, str, str, str, str] | None:
    """(timestamp, ip, method, url, status) for one timed access-log line."""
    match = LINE.match(line)
    if not match:
        return None
    ip, day, mon, year, hh, mm, ss, method, url, status = match.groups()
    try:
        ts = datetime(
            int(year), MONTHS[mon], int(day), int(hh), int(mm), int(ss),
            tzinfo=timezone.utc,
        ).timestamp()
    except (KeyError, ValueError):
        return None
    return ts, ip, method, url, status


def signature(url: str) -> str:
    """The request's shape: path plus its query arguments, values shortened.

    Digits collapse so a flood over random page titles or oldids groups under
    one signature instead of one per URL.
    """
    path, _, query = url.partition("?")
    if not query:
        return path
    params = urllib.parse.parse_qsl(query, keep_blank_values=True)
    parts = []
    for key, value in sorted(params):
        value = re.sub(r"\d+", "N", value)
        parts.append(f"{key}={value[:32]}{'…' if len(value) > 32 else ''}")
    return path + "?" + "&".join(parts)


def summarise(
    lines: list[str], since: float, top: int = 10
) -> dict[str, object]:
    statuses: Counter[str] = Counter()
    signatures: Counter[str] = Counter()
    ips: set[str] = set()
    total = 0
    for line in lines:
        parsed = parse_line(line)
        if parsed is None:
            continue
        ts, ip, _method, url, status = parsed
        if ts < since:
            continue
        total += 1
        statuses[status] += 1
        ips.add(ip)
        signatures[signature(url)] += 1
    return {
        "total": total,
        "statuses": statuses,
        "ips": len(ips),
        "signatures": signatures.most_common(top),
    }


def read_tail(path: Path, max_bytes: int = 32 * 1024 * 1024) -> list[str]:
    with path.open("rb") as handle:
        handle.seek(0, 2)
        size = handle.tell()
        handle.seek(max(0, size - max_bytes))
        data = handle.read()
    return data.decode("utf-8", "replace").splitlines()


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--log", default="/var/log/nginx/wikibase.access.log")
    parser.add_argument("--minutes", type=int, default=10)
    parser.add_argument("--top", type=int, default=10)
    args = parser.parse_args()

    since = time.time() - args.minutes * 60
    report = summarise(read_tail(Path(args.log)), since, args.top)
    print(f"last {args.minutes} min: {report['total']} requests from {report['ips']} IPs")
    print("statuses: " + ", ".join(
        f"{code}×{count}" for code, count in report["statuses"].most_common()))
    print("top signatures:")
    for sig, count in report["signatures"]:
        share = count / report["total"] if report["total"] else 0
        print(f"  {count:6d}  {share:5.0%}  {sig}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
