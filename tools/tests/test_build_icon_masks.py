"""Unit tests for tools/build_icon_masks.py — the Codex icon-mask generator.

Run with: python3 -m unittest discover -s tools/tests

License: GPL-2.0-or-later
"""

from __future__ import annotations

import sys
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent.parent))

import build_icon_masks  # noqa: E402


class BuildIconMasksTest(unittest.TestCase):
    def test_committed_icons_css_is_current(self) -> None:
        committed = build_icon_masks.ICONS_CSS.read_text(encoding="utf-8")
        self.assertEqual(
            committed,
            build_icon_masks.render(),
            "resources/icons.css is out of date; run python3 tools/build_icon_masks.py",
        )

    def test_every_manifest_icon_resolves(self) -> None:
        for suffix, stem, rtl_stem, flip in build_icon_masks.ICONS:
            with self.subTest(icon=suffix):
                self.assertTrue(
                    (build_icon_masks.ICON_DIR / f"{stem}.svg").is_file(),
                    f"missing vendored SVG for {suffix}: {stem}.svg",
                )
                if rtl_stem:
                    self.assertTrue(
                        (build_icon_masks.ICON_DIR / f"{rtl_stem}.svg").is_file(),
                        f"missing RTL vendored SVG for {suffix}: {rtl_stem}.svg",
                    )
                    self.assertFalse(flip, "an icon has both an RTL SVG and a CSS flip")
                uri = build_icon_masks.svg_data_uri(stem)
                self.assertTrue(uri.startswith('url( "data:image/svg+xml,'))
                self.assertTrue(uri.endswith('" )'))

    def test_core_action_icons_are_generated(self) -> None:
        css = build_icon_masks.render()
        for suffix in (
            "edit", "trash", "history", "move", "lock", "unlock",
            "link", "recentchanges", "printer", "info", "reference",
        ):
            with self.subTest(icon=suffix):
                self.assertIn(f"--wb-icon-{suffix}:", css)
                self.assertIn(f".wb-icon-{suffix} {{", css)
        self.assertIn("--wb-icon-recentchanges-rtl:", css)
        self.assertIn('[dir="rtl"] .wb-icon-recentchanges', css)
        self.assertIn('[dir="rtl"] .wb-icon-reference', css)

    def test_rtl_flip_is_emitted_once_for_flip_icons(self) -> None:
        css = build_icon_masks.render()
        flips = [suffix for suffix, _, _, flip in build_icon_masks.ICONS if flip]
        self.assertIn("copy", flips)
        self.assertIn("reference", flips)
        self.assertIn(
            '[dir="rtl"] .wb-icon-copy,\n[dir="rtl"] .wb-icon-reference {',
            css,
        )


if __name__ == "__main__":
    unittest.main()
