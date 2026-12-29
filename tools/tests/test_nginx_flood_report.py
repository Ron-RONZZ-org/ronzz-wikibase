"""Unit tests for tools/nginx_flood_report.py — pure helpers (no network).

Run with: python3 -m unittest discover -s tools/tests

License: GPL-2.0-or-later
"""

from __future__ import annotations

import sys
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent.parent))

import nginx_flood_report as report  # noqa: E402

LINE_429 = (
    '1.2.3.4 - - [29/Dec/2026:13:55:04 +0000] "GET /index.php?returnto=Special%3ABadtitle'
    "&returntoquery=returnto%3DSpecial%253ABadtitle&title=Special%3APasswordReset HTTP/1.1\" "
    '429 580 "-" "Mozilla/5.0"'
)
LINE_200 = (
    '5.6.7.8 - - [29/Dec/2026:13:55:05 +0000] "GET /wiki/Vector_area HTTP/2.0" '
    '200 12345 "-" "Mozilla/5.0"'
)


class ParseLineTest(unittest.TestCase):

    def test_parses_timed_log_line(self):
        parsed = report.parse_line(LINE_429)
        self.assertIsNotNone(parsed)
        ts, ip, method, url, status = parsed
        self.assertEqual("1.2.3.4", ip)
        self.assertEqual("GET", method)
        self.assertEqual("429", status)
        self.assertTrue(url.startswith("/index.php?"))
        self.assertIsInstance(ts, float)

    def test_rejects_non_log_lines(self):
        self.assertIsNone(report.parse_line("not a log line"))
        self.assertIsNone(report.parse_line(""))


class SignatureTest(unittest.TestCase):

    def test_collapses_digits_and_sorts_arguments(self):
        a = report.signature("/index.php?title=Special:PasswordReset&returnto=Item:Q1234")
        b = report.signature("/index.php?title=Special:PasswordReset&returnto=Item:Q9876")
        self.assertEqual(a, b)
        self.assertIn("returnto=Item:QN", a)
        self.assertTrue(a.startswith("/index.php?returnto="))

    def test_shortens_long_values(self):
        sig = report.signature("/index.php?returntoquery=" + "x" * 100)
        self.assertIn("…", sig)
        self.assertLess(len(sig), 80)

    def test_path_only_when_no_query(self):
        self.assertEqual("/wiki/Vector_area", report.signature("/wiki/Vector_area"))


class SummariseTest(unittest.TestCase):

    def test_counts_statuses_ips_and_signatures(self):
        lines = [LINE_429, LINE_429, LINE_200]
        result = report.summarise(lines, since=0, top=5)
        self.assertEqual(3, result["total"])
        self.assertEqual(2, result["statuses"]["429"])
        self.assertEqual(1, result["statuses"]["200"])
        self.assertEqual(2, result["ips"])
        self.assertEqual(2, result["signatures"][0][1])

    def test_window_filter_drops_older_lines(self):
        ts = report.parse_line(LINE_429)[0]
        self.assertEqual(0, report.summarise([LINE_429], since=ts + 1)["total"])
        self.assertEqual(1, report.summarise([LINE_429], since=ts - 1)["total"])


if __name__ == "__main__":
    unittest.main()
