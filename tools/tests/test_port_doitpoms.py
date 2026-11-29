"""Unit tests for tools/usertools/port_doitpoms.py — the pure transform.

No network: the fixture mirrors the upstream markup shape (the `#cc` logo block
and the three `.dbutton` sprite rules). Run with:

    python3 -m unittest discover -s tools/tests

License: GPL-2.0-or-later
"""

from __future__ import annotations

import sys
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent.parent / "usertools"))

import port_doitpoms as port  # noqa: E402

SPEC = {
    "viewport": "640x480",
    "title": "Fixture animation",
    "description": "A fixture.",
}

FIXTURE = """<!DOCTYPE html>
<html>
	<head>
		<meta charset="utf-8" />
		<title>upstream title</title>
		<style>
		#next, #next3 {
			width: 75px;
			background-image:  url("../../../images/next.png");
		}
		#restart, #restart3 {
			width: 98px;
			background-image:  url(../%27images/restart.png%27);
		}
		#reset {
			width: 84px;
			background-image:  url(../images/reset.png%27);
		}
		</style>
	</head>
	<body>
<div id="kanvas">
    <div id="cc" > <img src = "../../../images/by-nc-sa.svg" alt="creative commons" onmouseover="showTxt()" onmouseout="hideTxt()" height=40 width=120 />
      <img src = "../../../images/roo.png" alt="DoITPoMS logo" height=40 width=180 style="float:right"; />
    </div>
    <script>setAnimDimensions(640,480);</script>
</div>
</body>
</html>
"""


class PatchDocumentTest(unittest.TestCase):
    def setUp(self) -> None:
        self.out = port.patch_document(FIXTURE, SPEC, "https://example.org/tlp")

    def test_provenance_is_prepended_with_the_source_url(self) -> None:
        self.assertTrue(self.out.startswith("<!DOCTYPE html>\n<!--\n"))
        self.assertIn("https://example.org/tlp", self.out)
        self.assertIn("CC BY-NC-SA 4.0", self.out)

    def test_logo_images_are_gone_and_replaced_by_text(self) -> None:
        self.assertNotIn("<img src", self.out)
        self.assertNotIn("by-nc-sa.svg", self.out)
        self.assertNotIn("roo.png", self.out)
        self.assertIn("wb-licence-badge", self.out)
        self.assertIn("DoITPoMS &middot; University of Cambridge", self.out)
        # the hover handlers that reveal the CC notice survive
        self.assertIn('onmouseover="showTxt()"', self.out)

    def test_control_sprites_become_data_uris(self) -> None:
        self.assertEqual(self.out.count("background-image: url(data:image/svg+xml;base64,"), 3)
        self.assertNotIn("images/next.png", self.out)
        self.assertNotIn("images/restart.png", self.out)
        self.assertNotIn("images/reset.png", self.out)
        self.assertIn("background-repeat: no-repeat;", self.out)

    def test_metadata_and_title_are_set(self) -> None:
        self.assertIn('<meta name="animation-viewport" content="640x480">', self.out)
        self.assertIn('<meta name="description" content="A fixture.">', self.out)
        self.assertIn("<title>Fixture animation</title>", self.out)
        self.assertNotIn("upstream title", self.out)

    def test_script_and_markup_are_untouched(self) -> None:
        self.assertIn("<script>setAnimDimensions(640,480);</script>", self.out)
        self.assertIn('<div id="kanvas">', self.out)

    def test_upstream_logo_drift_is_an_error(self) -> None:
        drifted = FIXTURE.replace('<div id="cc" >', '<div id="licence" >')
        with self.assertRaises(ValueError) as ctx:
            port.patch_document(drifted, SPEC)
        self.assertIn("logo block", str(ctx.exception))

    def test_missing_control_rule_is_an_error(self) -> None:
        # rename the rule so it no longer starts with a known control id
        drifted = FIXTURE.replace("#reset {", "#back {")
        with self.assertRaises(ValueError) as ctx:
            port.patch_document(drifted, SPEC)
        self.assertIn("control-button", str(ctx.exception))

    def test_a_document_without_doctype_is_an_error(self) -> None:
        with self.assertRaises(ValueError):
            port.patch_document(FIXTURE.replace("<!DOCTYPE html>", ""), SPEC)


class ControlImageUriTest(unittest.TestCase):
    def test_uri_is_a_base64_svg_of_the_asked_width(self) -> None:
        uri = port.control_image_uri("Next", 75)
        self.assertTrue(uri.startswith("data:image/svg+xml;base64,"))
        import base64

        svg = base64.b64decode(uri.split(",", 1)[1]).decode()
        self.assertIn('width="75"', svg)
        self.assertIn(">Next</text>", svg)


if __name__ == "__main__":
    unittest.main()
