"""Unit tests for tools/usertools/port_doitpoms.py — the pure transform.

No network: the fixtures mirror the upstream markup shapes (the `#cc` logo
block, the `.dbutton` sprite rules, and the static + dynamic image
references). Run with:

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


IMAGE_SPEC = {
    "viewport": "600x500",
    "title": "Image fixture",
    "description": "A fixture with images.",
    "page": "Fixture page",
    "controls": ["previous", "next", "restart", "start"],
}

IMAGE_FIXTURE = """<!DOCTYPE html>
<html>
	<head>
		<meta charset="utf-8" />
		<title>upstream title</title>
		<style>
		#previous2 {
			width: 115px;
			background-image:  url("../../../images/previous.png");
		}
		#next2 {
			width: 75px;
			background-image:  url("../../../images/next.png");
		}
		#restart {
			width: 98px;
			background-image:  url("../../../images/restart.png");
		}
		#start {
			width: 76px;
			background-image:  url("../../../images/start.png");
		}
		</style>
	</head>
	<body>
<div id="kanvas">
    <div id="cc" > <img src = "../../../images/by-nc-sa.svg" alt="creative commons" height=40 width=120 />
      <img src = "../../../images/roo.png" alt="DoITPoMS logo" height=40 width=180 style="float:right"; />
    </div>
    <img id="picsrc1" src="../imagesT/a.jpg" width="10" height="10">
    <script>picsrcM.src = "../imagesT/p"+imgNum+".jpg";</script>
</div>
</body>
</html>
"""

IMAGES = {
    "a.jpg": b"\xff\xd8static",
    "p1.jpg": b"\xff\xd8p1",
    "p2.jpg": b"\xff\xd8p2",
    "unused.jpg": b"\xff\xd8unused",
}


class EmbedImagesTest(unittest.TestCase):
    def setUp(self) -> None:
        self.out = port.patch_document(IMAGE_FIXTURE, IMAGE_SPEC, "https://example.org/tlp", IMAGES)

    def test_all_four_control_kinds_become_data_uris(self) -> None:
        self.assertEqual(self.out.count("background-image: url(data:image/svg+xml;base64,"), 4)
        self.assertNotIn("images/previous.png", self.out)
        self.assertNotIn("images/start.png", self.out)

    def test_static_image_becomes_a_data_uri(self) -> None:
        self.assertIn('src="data:image/jpeg;base64,', self.out)
        self.assertNotIn("../imagesT/a.jpg", self.out)

    def test_dynamic_image_load_uses_the_generated_map(self) -> None:
        self.assertIn('picsrcM.src = ANIMATION_IMAGES["p" + imgNum + ".jpg"];', self.out)
        self.assertNotIn('"../imagesT/p"', self.out)

    def test_map_carries_only_dynamic_matches(self) -> None:
        self.assertIn('var ANIMATION_IMAGES = {"p1.jpg":', self.out)
        self.assertIn('"p2.jpg":', self.out)
        # a.jpg is static-only, unused.jpg is unreferenced: neither belongs in
        # the JS map (they would duplicate the bytes on the page).
        map_line = next(line for line in self.out.splitlines() if "var ANIMATION_IMAGES" in line)
        self.assertNotIn('"a.jpg"', map_line)
        self.assertNotIn('"unused.jpg"', map_line)

    def test_page_name_is_recorded_in_the_provenance(self) -> None:
        self.assertIn("page 'Fixture page'", self.out)

    def test_a_missing_static_image_is_an_error(self) -> None:
        with self.assertRaises(ValueError) as ctx:
            port.patch_document(IMAGE_FIXTURE, IMAGE_SPEC, images={"p1.jpg": b"x"})
        self.assertIn("a.jpg", str(ctx.exception))

    def test_a_missing_dynamic_image_prefix_is_an_error(self) -> None:
        with self.assertRaises(ValueError) as ctx:
            port.patch_document(IMAGE_FIXTURE, IMAGE_SPEC, images={"a.jpg": b"x"})
        self.assertIn("p*.jpg", str(ctx.exception))

    def test_control_drift_for_a_declared_set_is_an_error(self) -> None:
        drifted = IMAGE_FIXTURE.replace("#start {", "#go {")
        with self.assertRaises(ValueError):
            port.patch_document(drifted, IMAGE_SPEC, images=IMAGES)


if __name__ == "__main__":
    unittest.main()
