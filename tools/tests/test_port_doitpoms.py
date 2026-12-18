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

    def test_a_file_both_static_and_dynamic_is_not_duplicated_in_the_map(self) -> None:
        # p1 is inlined by the static `src`; the map must not carry it again.
        html = IMAGE_FIXTURE.replace('src="../imagesT/a.jpg"', 'src="../imagesT/p1.jpg"')
        out = port.patch_document(html, IMAGE_SPEC, "https://example.org/tlp", IMAGES)
        map_line = next(line for line in out.splitlines() if "var ANIMATION_IMAGES" in line)
        self.assertNotIn('"p1.jpg"', map_line)
        self.assertIn('"p2.jpg"', map_line)


#: The switchable-page shape used by DoITPoMS "Synthesis": a menu control, an
#: `imagesS/` directory, a static page image and a (here dead) sequence loader.
SYNTHESIS_SPEC = {
    "viewport": "580x420",
    "title": "Polymerisation mechanisms",
    "description": "Follow chain growth and step growth polymerisation.",
    "page": "Synthesis",
    "controls": ["menu", "next", "previous", "start"],
}

SYNTHESIS_FIXTURE = """<!DOCTYPE html>
<html>
	<head>
		<meta charset="utf-8" />
		<title>upstream title</title>
		<style>
		#menu1, #menu2 {
			width: 84px;
			background-image:  url("../../../images/menu.png");
		}
		#next2, #next3 {
			width: 74px;
			background-image:  url("../../../images/../images/next.png");
		}
		#previous1 {
			width: 115px;
			background-image:  url("../../../images/previous.png");
		}
		#start1, #start2 {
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
    <img id="picsrc2" src="../imagesS/Synthesis0002.jpg" width="540" height="363">
    <script>
pic2 = "../imagesS/Synthesis0"+n+".jpg";
    </script>
</div>
</body>
</html>
"""

SYNTHESIS_IMAGES = {
    "Synthesis0002.jpg": b"\xff\xd8static-and-dynamic",
    "Synthesis0003.jpg": b"\xff\xd8dynamic-only",
    "Synthesis0010.jpg": b"\xff\xd8dynamic-only-too",
}


class MenuAndImagesSTest(unittest.TestCase):
    def setUp(self) -> None:
        self.out = port.patch_document(
            SYNTHESIS_FIXTURE, SYNTHESIS_SPEC, "https://example.org/tlp", SYNTHESIS_IMAGES
        )

    def test_menu_is_a_known_control(self) -> None:
        self.assertEqual(self.out.count("background-image: url(data:image/svg+xml;base64,"), 4)

    def test_imagesS_static_src_becomes_a_data_uri(self) -> None:
        self.assertIn('src="data:image/jpeg;base64,', self.out)
        self.assertNotIn("../imagesS/Synthesis0002.jpg", self.out)

    def test_imagesS_dynamic_load_uses_the_generated_map(self) -> None:
        self.assertIn('pic2 = ANIMATION_IMAGES["Synthesis0" + n + ".jpg"];', self.out)

    def test_map_holds_dynamic_only_files(self) -> None:
        map_line = next(line for line in self.out.splitlines() if "var ANIMATION_IMAGES" in line)
        self.assertNotIn('"Synthesis0002.jpg"', map_line)
        self.assertIn('"Synthesis0003.jpg"', map_line)
        self.assertIn('"Synthesis0010.jpg"', map_line)

    def test_map_is_empty_when_every_dynamic_candidate_is_static(self) -> None:
        out = port.patch_document(
            SYNTHESIS_FIXTURE,
            SYNTHESIS_SPEC,
            "https://example.org/tlp",
            {"Synthesis0002.jpg": b"\xff\xd8only"},
        )
        self.assertIn("var ANIMATION_IMAGES = {};", out)


#: The Lennard-Jones animation shape: CHTML MathJax, a `start` button, the
#: zero-potential distance shown as β (the port relabels it σ), and an appended
#: script that marks σ on the graph.
FRACTURE_SPEC = {
    "viewport": "590x450",
    "title": "Lennard-Jones potential",
    "description": "A fixture with MathJax.",
    "page": "When do atomic bonds break?",
    "tlp": "Brittle Fracture",
    "controls": ["start"],
    "mathjax_svg": True,
    "replacements": [
        [r"\beta ^{12}", r"\sigma ^{12}"],
        ["<i>&beta;</i>", "<i>&sigma;</i>"],
        ['font-size="12" text-anchor="end" y="178" x="340"', 'font-size="9" text-anchor="middle" y="178" x="324.4"'],
        ['font-size="12" text-anchor="end" y="178" x="377"', 'font-size="9" text-anchor="middle" y="178" x="341.8"'],
        ['font-size="12" text-anchor="end" y="178" x="488"', 'font-size="9" text-anchor="middle" y="178" x="394.0"'],
        [
            ">0.5</text>\n",
            ">0.5</text>\n"
            '      <text font-family="sans-serif" font-size="9" text-anchor="middle" y="178" x="446.2"  fill="#009">0.8</text>\n',
        ],
        ["left: 412px;", "left: 334px;"],
        [
            "The Lennard-Jones Potential and how it is used to calculate\n"
            "        the theoretical ultimate tensile strength of a chain of atoms.",
            "Lennard Jones Potential",
        ],
        ['y="23" x="304"', 'y="49" x="304"'],
        ["Lennard Jones Potential", "Lennard-Jones Potential"],
        ["var b = 10;", "var b = 40;"],
        ['document.getElementById("b_sb").value = 100;',
         'document.getElementById("b_sb").value = 400;'],
    ],
    "notation_note": "the zero-potential distance is shown as σ, not β;",
    "extra_script": "<script>/* sigma marker */</script>",
    "extra_script_note": "a marker script was appended;",
}

FRACTURE_FIXTURE = """<!DOCTYPE html>
<html>
	<head>
		<meta charset="utf-8" />
		<title>upstream title</title>
		<script id="MathJax-script" async src="https://cdn.jsdelivr.net/npm/mathjax@3/es5/tex-mml-chtml.js">
</script>
<script>
MathJax = {
  chtml: { displayAlign: 'left' }
};
</script>
		<style>
		#start {
			width: 76px;
			background-image: url('../../../images/start.png');
		}
		</style>
	</head>
	<body>
<div id="kanvas">
    <div id="cc" > <img src = "../../../images/by-nc-sa.svg" alt="creative commons" height=40 width=120 />
      <img src = "../../../images/roo.png" alt="DoITPoMS logo" height=40 width=180 style="float:right"; />
    </div>
    <div>\\[ U(r)=\\frac{\\beta ^{12}}{r^{12}} \\]</div>
      <text font-family="sans-serif" font-size="12" text-anchor="end" y="178" x="340"  fill="#009">0.1</text>
      <text font-family="sans-serif" font-size="12" text-anchor="end" y="178" x="377"  fill="#009">0.2</text>
      <text font-family="sans-serif" font-size="12" text-anchor="end" y="178" x="488"  fill="#009">0.5</text>
    <div id="txt1">The Lennard-Jones Potential and how it is used to calculate
        the theoretical ultimate tensile strength of a chain of atoms.</div>
    <text id="yy1" font-family="sans-serif" font-size="12" text-anchor="end" y="23" x="304"  fill="#009">5000</text>
    <script>var b = 10;</script>
    <script>document.getElementById("b_sb").value = 100;</script>
    <div id="txt22">Lennard Jones Potential</div>
    <i>&beta;</i><br>
    <style>#txt25 { top: 183px; left: 412px; width:120px; }</style>
</div>
</body>
</html>
"""


class ReplacementAndMathJaxTest(unittest.TestCase):
    def setUp(self) -> None:
        self.out = port.patch_document(FRACTURE_FIXTURE, FRACTURE_SPEC, "https://example.org/tlp")

    def test_mathjax_loads_the_svg_bundle_and_config(self) -> None:
        self.assertIn(port.MATHJAX_SVG_URL, self.out)
        self.assertNotIn("tex-mml-chtml.js", self.out)
        self.assertIn("svg: { displayAlign: 'left' }", self.out)
        self.assertNotIn("chtml: {", self.out)

    def test_replacements_relabel_the_zero_potential_distance(self) -> None:
        self.assertIn(r"\frac{\sigma ^{12}}{r^{12}}", self.out)
        self.assertIn("<i>&sigma;</i>", self.out)
        self.assertNotIn(r"\beta", self.out)
        self.assertNotIn("&beta;", self.out)

    def test_x_axis_ticks_are_centred_on_the_plotted_scale(self) -> None:
        self.assertIn('font-size="9" text-anchor="middle" y="178" x="324.4"', self.out)
        self.assertIn('font-size="9" text-anchor="middle" y="178" x="341.8"', self.out)
        self.assertNotIn('y="178" x="340"', self.out)
        self.assertNotIn('y="178" x="377"', self.out)
        self.assertIn("left: 334px;", self.out)
        self.assertNotIn("left: 412px;", self.out)
        self.assertIn('x="446.2"  fill="#009">0.8</text>', self.out)

    def test_the_cover_headline_is_shortened_and_hyphenated(self) -> None:
        self.assertIn('<div id="txt1">Lennard-Jones Potential</div>', self.out)
        self.assertNotIn("ultimate tensile strength of a chain of atoms", self.out)
        self.assertIn('<div id="txt22">Lennard-Jones Potential</div>', self.out)
        self.assertNotIn("Lennard Jones", self.out)

    def test_y_axis_tick_is_aligned_to_the_plotted_scale(self) -> None:
        self.assertIn('y="49" x="304"', self.out)
        self.assertNotIn('y="23" x="304"', self.out)

    def test_default_sigma_is_raised_so_the_well_is_visible(self) -> None:
        self.assertIn("var b = 40;", self.out)
        self.assertNotIn("var b = 10;", self.out)
        self.assertIn('document.getElementById("b_sb").value = 400;', self.out)

    def test_the_provenance_names_the_tlp_and_the_notation_change(self) -> None:
        self.assertIn("Package 'Brittle Fracture'", self.out)
        self.assertIn("page 'When do atomic bonds break?'", self.out)
        self.assertIn("shown as σ, not β", self.out)
        self.assertIn("a marker script was appended", self.out)
        self.assertIn("SVG output", self.out)

    def test_a_replacement_that_matches_nothing_is_an_error(self) -> None:
        with self.assertRaises(ValueError) as ctx:
            port.apply_replacements("nothing here", [[r"\beta ^{12}", "r_0"]])
        self.assertIn("matched nothing", str(ctx.exception))

    def test_a_missing_mathjax_bundle_is_an_error(self) -> None:
        with self.assertRaises(ValueError) as ctx:
            port.switch_mathjax_to_svg("<html><head></head></html>")
        self.assertIn("MathJax", str(ctx.exception))

    def test_the_extra_script_is_appended_before_body(self) -> None:
        self.assertIn("</script>\n</body>", self.out)
        self.assertTrue(self.out.index("/* sigma marker */") < self.out.index("</body>"))

    def test_a_missing_body_anchor_is_an_error(self) -> None:
        with self.assertRaises(ValueError) as ctx:
            port.append_extra_script("<html></html>", "<script></script>")
        self.assertIn("body", str(ctx.exception))

    def test_a_plain_file_carries_no_mathjax_or_replacement_notice(self) -> None:
        out = port.patch_document(FIXTURE, SPEC, "https://example.org/tlp")
        self.assertNotIn("SVG output", out)
        self.assertNotIn("zero-potential distance", out)
        self.assertNotIn("marker script", out)
        self.assertIn("Package 'Polymer Basics'", out)


#: The "Wedging energies" shape: a start / continue / next storyboard, the
#: continue rule shared by several ids (`#continue2, #continue3, …`).
WEDGING_SPEC = {
    "viewport": "590x450",
    "title": "Wedging energies",
    "description": "Drive a wedge under a peeling layer.",
    "page": "Can we calculate the energy changes?",
    "tlp": "Brittle Fracture",
    "controls": ["start", "continue", "next"],
}

WEDGING_FIXTURE = """<!DOCTYPE html>
<html>
	<head>
		<meta charset="utf-8" />
		<title>upstream title</title>
		<style>
		#start {
			width: 76px;
			background-image: url('../../../images/start.png');
		}
		#continue2, #continue3, #continue4 {
			width: 118px;
			background-image: url('../../../images/continue.png');
		}
		#next {
			width: 72px;
			background-image: url('../../../images/next.png');
		}
		</style>
	</head>
	<body>
<div id="kanvas">
    <div id="cc" > <img src = "../../../images/by-nc-sa.svg" alt="creative commons" height=40 width=120 />
      <img src = "../../../images/roo.png" alt="DoITPoMS logo" height=40 width=180 style="float:right"; />
    </div>
</div>
</body>
</html>
"""


class ContinueControlTest(unittest.TestCase):
    def setUp(self) -> None:
        self.out = port.patch_document(WEDGING_FIXTURE, WEDGING_SPEC, "https://example.org/tlp")

    def test_continue_is_a_known_control_kind(self) -> None:
        self.assertEqual(self.out.count("background-image: url(data:image/svg+xml;base64,"), 3)
        self.assertNotIn("images/continue.png", self.out)
        self.assertNotIn("images/start.png", self.out)

    def test_the_continue_button_carries_its_label_and_width(self) -> None:
        import base64

        uri = port.control_image_uri(*port.CONTROL_IMAGES["continue"])
        svg = base64.b64decode(uri.split(",", 1)[1]).decode()
        self.assertIn('width="118"', svg)
        self.assertIn(">Continue \u25b6</text>", svg)
        self.assertIn(uri, self.out)

    def test_a_missing_continue_rule_is_an_error(self) -> None:
        drifted = WEDGING_FIXTURE.replace("#continue2, #continue3, #continue4 {", "#more {")
        with self.assertRaises(ValueError) as ctx:
            port.patch_document(drifted, WEDGING_SPEC)
        self.assertIn("control-button", str(ctx.exception))


#: The upstream strings the wedging SPECS entry declares, in the shape the
#: real file has them; running the real entry against this fixture guards the
#: replacements (the ccrit formula, the axis title, the axes, the canvas) and
#: the appended energy script against a silent drift.
WEDGING_SPEC_FIXTURE = """<!DOCTYPE html>
<html>
	<head>
		<meta charset="utf-8" />
		<title>Wedging fiagram</title>
		<script id="MathJax-script" async src="https://cdn.jsdelivr.net/npm/mathjax@3/es5/tex-mml-chtml.js">
</script>
<script>
MathJax = {
  chtml: { displayAlign: 'left' }
};
</script>
		<style>
		#start {
			width: 76px;
			background-image: url('../../../images/start.png');
		}
		#continue2, #continue3, #continue4, #continue5 {
			width: 118px;
			background-image: url('../../../images/continue.png');
		}
		#next {
			width: 72px;
			background-image: url('../../../images/next.png');
		}
		</style>
	</head>
	<body>
<div id="kanvas">
    <div id="cc" > <img src = "../../../images/by-nc-sa.svg" alt="creative commons" height=40 width=120 />
      <img src = "../../../images/roo.png" alt="DoITPoMS logo" height=40 width=180 style="float:right"; />
    </div>
    <script>setAnimDimensions(550,400);</script>
    <svg><defs> <marker id='arrow' markerWidth='3' markerHeight='6'>
      <path d='M0,0 V6 L3,3 3' fill='black' /> </marker> </defs>
      <g id="graff"> <text font-family="sans-serif" font-size="11" text-anchor="end" y="80" x="220"  fill="#009">Energy
      /mJ</text>
      <text font-family="sans-serif" font-size="12" text-anchor="end" y="300" x="468"  fill="#009">20</text> </g>
      <line y1="165" x1="122" y2="200" x2="270"  stroke-width="1" stroke="#000" fill="none"/>
      <line y1="165" x1="150" y2="260" x2="280"  stroke-width="1" stroke="#000" fill="none"/>
      <style>#nav7 { top: 30px; }
      Wedge position<br>
      Peeling layer thickness<br>
      Wedge height<br>
      Surface energy<br>
      Young's modulus<br>
      </style>
      <script>document.getElementById("SEsb_txt").value = SE/10+" J/m";</script>
    </svg>
    <script>var ccrit = Math.pow((3*E*Math.pow(d, 3)*Math.pow(h, 2))/(8*SE), 1/4);</script>
</div>
</body>
</html>
"""


class WedgingSpecTest(unittest.TestCase):
    """The real SPECS entry for the wedging animation, end to end."""

    def setUp(self) -> None:
        self.spec = port.SPECS["wedging_diagram.html"]
        self.out = port.patch_document(
            WEDGING_SPEC_FIXTURE, self.spec, str(self.spec["source_url"])
        )

    def test_the_equilibrium_length_uses_the_corrected_scaling(self) -> None:
        self.assertIn("(30*E*Math.pow(d, 3)*Math.pow(h, 2))/(8*SE)", self.out)
        self.assertNotIn("(3*E*Math.pow(d, 3)*Math.pow(h, 2))/(8*SE)", self.out)

    def test_the_axis_title_and_ticks_are_fixed(self) -> None:
        # the title text is unchanged (mJ); it only moves off the left edge
        self.assertIn(">Energy\n      /mJ</text>", self.out)
        self.assertIn('y="80" x="230"', self.out)
        self.assertNotIn('x="220"', self.out)
        self.assertIn('y="300" x="460"', self.out)
        self.assertNotIn('y="300" x="468"', self.out)

    def test_the_stray_leader_line_is_dropped(self) -> None:
        self.assertNotIn('<line y1="165" x1="150" y2="260" x2="280"', self.out)
        # the other story pages keep their leader lines
        self.assertIn('<line y1="165" x1="122" y2="200" x2="270"', self.out)

    def test_each_slider_names_the_symbol_it_sets(self) -> None:
        self.assertIn("Peeling layer thickness, <i>d</i><br>", self.out)
        self.assertIn("Wedge height, <i>h</i><br>", self.out)
        self.assertIn("Surface energy, <i>R</i><br>", self.out)
        self.assertIn("Young's modulus, <i>E</i><br>", self.out)
        # wedge position has no symbol in the energy expression
        self.assertIn("Wedge position<br>", self.out)
        self.assertNotIn("Wedge position,", self.out)

    def test_the_surface_energy_unit_reads_joules_per_square_metre(self) -> None:
        self.assertIn('SE/10+" J/m\u00b2"', self.out)
        self.assertNotIn('SE/10+" J/m"', self.out)

    def test_the_arrowhead_path_is_closed(self) -> None:
        self.assertIn("d='M0,0 V6 L3,3 Z'", self.out)
        self.assertNotIn("L3,3 3", self.out)

    def test_the_canvas_gains_room_for_the_readout(self) -> None:
        self.assertIn("setAnimDimensions(550,420);", self.out)
        self.assertNotIn("setAnimDimensions(550,400);", self.out)

    def test_the_energy_script_is_appended(self) -> None:
        self.assertIn("energy_readout", self.out)
        self.assertIn("mJ at c =", self.out)
        self.assertIn("wikiPlotClip", self.out)

    def test_the_provenance_records_the_corrections(self) -> None:
        head = self.out.split("-->", 1)[0]
        self.assertIn("10^(1/4)", head)
        self.assertIn("read as millimetres", head)
        self.assertIn("readout", head)
        self.assertIn("Package 'Brittle Fracture'", head)
        self.assertIn("page 'Can we calculate the energy changes?'", head)


class DocumentLanguageTest(unittest.TestCase):
    def test_a_bare_root_element_gets_lang_en(self) -> None:
        self.assertIn('<html lang="en">', port.patch_document(FIXTURE, SPEC, "https://example.org/tlp"))

    def test_an_existing_language_is_kept(self) -> None:
        html = FIXTURE.replace("<html>", '<html lang="fr">')
        self.assertEqual(port.ensure_document_language(html), html)

    def test_the_provenance_records_the_language(self) -> None:
        out = port.patch_document(FIXTURE, SPEC, "https://example.org/tlp")
        self.assertIn('lang="en"', out.split("-->", 1)[0])

    def test_a_missing_root_element_is_an_error(self) -> None:
        with self.assertRaises(ValueError):
            port.ensure_document_language("<div></div>")


if __name__ == "__main__":
    unittest.main()
