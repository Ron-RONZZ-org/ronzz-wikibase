"""Unit tests for tools/category_audit.py (pure graph/report logic).

Run with: python3 -m unittest discover -s tools/tests

License: GPL-2.0-or-later
"""

from __future__ import annotations

import sys
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent.parent))

import category_audit as audit  # noqa: E402


class CycleDetectionTest(unittest.TestCase):

    def test_simple_cycle_is_reported(self):
        cycles = audit.find_cycles({
            "A": ["B"],
            "B": ["A"],
            "C": ["A"],
        })
        self.assertEqual({"A", "B"}, cycles)

    def test_self_parent_is_a_cycle(self):
        self.assertEqual({"A"}, audit.find_cycles({"A": ["A"]}))

    def test_acyclic_tree_has_no_cycle(self):
        self.assertEqual(set(), audit.find_cycles({
            "Mathematics": ["Science"],
            "Calculus": ["Mathematics"],
            "Science": [],
        }))


class BuildReportTest(unittest.TestCase):

    def test_roots_hidden_flags_and_gated_members(self):
        categories = [
            {"*": "Mathematics", "size": 2, "subcats": 1, "files": 0},
            {"*": "Topic", "size": 1, "subcats": 0, "files": 0},
            {"*": "HiddenBucket", "size": 1, "subcats": 0, "files": 0},
        ]
        metadata = {
            "Mathematics": {"exists": True, "hidden": False, "parents": [],
                            "pages": 0, "subcats": 1, "files": 0},
            "Topic": {"exists": True, "hidden": False, "parents": ["Mathematics"],
                      "pages": 1, "subcats": 0, "files": 0},
            "HiddenBucket": {"exists": False, "hidden": True, "parents": [],
                             "pages": 0, "subcats": 0, "files": 0},
        }
        members = {
            "Mathematics": [{"ns": 14, "title": "Category:Topic"}],
            "Topic": [
                {"ns": 0, "title": "Topic page"},
                {"ns": 2006, "title": "RonzzIT:Log/Topic"},
            ],
            "HiddenBucket": [],
        }
        report = audit.build_report(categories, metadata, members, {2006})
        self.assertEqual(
            ["HiddenBucket", "Mathematics"],
            report["roots"],
        )
        self.assertEqual(["Mathematics"], report["visible_roots"])
        rows = {r["category"]: r for r in report["rows"]}
        self.assertIn("gated-member", rows["Topic"]["flags"])
        self.assertIn("missing-page", rows["HiddenBucket"]["flags"])
        self.assertIn("empty", rows["HiddenBucket"]["flags"])
        self.assertEqual(
            ["RonzzIT:Log/Topic"], rows["Topic"]["gated_members"]
        )


if __name__ == "__main__":
    unittest.main()
