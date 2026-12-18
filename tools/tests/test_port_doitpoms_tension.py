"""Unit tests for the "Tension energies" SPECS entry — the pure transform.

The fixture mirrors the upstream file's shape: the CHTML MathJax bundle, a
start/continue/next storyboard, the total-energy formula and the three
functions that plot the curves. No network.

Run with:

    python3 -m unittest discover -s tools/tests

License: GPL-2.0-or-later
"""

from __future__ import annotations

import sys
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent.parent / "usertools"))

import port_doitpoms as port  # noqa: E402

SPEC = port.SPECS["tension_energies.html"]

FIXTURE = r"""<!DOCTYPE html>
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
		#continue2, #continue3, #continue4 {
			width: 118px;
			background-image: url('../../../images/continue.png');
		}
		#next {
			width: 72px;
			background-image: url('../../../images/next.png');
		}
		#txt25  {
		  	top: 180px;
		  	left: 425px;
			width:120px;
			font-size: 10px;
			color: #008;
		}
		</style>
	</head>
	<body>
<div id="kanvas">
    <div id="cc" > <img src = "../../../images/by-nc-sa.svg" alt="creative commons" height=40 width=120 />
      <img src = "../../../images/roo.png" alt="DoITPoMS logo" height=40 width=180 style="float:right"; />
    </div>
    <div class="payj" id="p1">
      <svg><defs> <marker id='arrow' markerWidth='3' markerHeight='6'>
      <path d='M0,0 V6 L3,3 3' fill='black' /> </marker> </defs>
      <text font-family="sans-serif" font-size="11" text-anchor="end" y="20" x="270"  fill="#009">Energy
      /mJ</text>
      <text font-family="sans-serif" font-size="12" text-anchor="end" y="178" x="340"  fill="#009">4</text>
      <text font-family="sans-serif" font-size="12" text-anchor="end" y="178" x="377"  fill="#009">8</text>
      <text font-family="sans-serif" font-size="12" text-anchor="end" y="178" x="414"  fill="#009">12</text>
      <text font-family="sans-serif" font-size="12" text-anchor="end" y="178" x="451"  fill="#009">16</text>
      <text font-family="sans-serif" font-size="12" text-anchor="end" y="178" x="488"  fill="#009">20</text>
      <text font-family="sans-serif" font-size="12" text-anchor="end" y="23" x="304"  fill="#009">200</text>
      </svg>
      <div id="nav1"> \[ U=-\frac{\pi \sigma ^{2}c^{^{2}}}{E}+2cR \] </div>
      <div id="lab1">Surface Energy</div>
      <div id="txt25">crack length /mm</div>
      <script>
var yMax = 0.2;
var stress = 1000000;
var E = 50000000000;
var c = 1;
var broken = false;
doSAGraph = function () {
	for (x=0; x<xMax; x += 0.0001) {
		y = 2*x*SE;
	}
};
var ccrit = (SE*E)/(Math.PI*Math.pow(stress, 2));
doTotalEnergyGraph = function () {
		var y = 2*x*SE-(Math.PI*Math.pow(x, 2)*Math.pow(stress, 2))/E;
	ccrit = (SE*E)/(Math.PI*Math.pow(stress, 2));
};
placePoint = function () {
	py = Number(graph_mc_y)+Number(graph_mc_height)*(0.5-((2*c*SE)-(Math.PI*Math.pow(c, 2)*Math.pow(stress, 2))/E)/yMax);
};
function resett() {
	brokem = false;
}
</script>
    </div>
</div>
</body>
</html>
"""


class TensionSpecTest(unittest.TestCase):
    def setUp(self) -> None:
        self.out = port.patch_document(
            FIXTURE, SPEC, "https://example.org/tension", None
        )

    def test_the_surface_term_is_cR_not_2cR(self) -> None:
        self.assertIn(r"\frac{\pi \sigma ^{2}c^{2}}{E}+cR", self.out)
        self.assertNotIn(r"+2cR", self.out)
        self.assertNotIn("c^{^{2}}", self.out)

    def test_the_plotted_curves_use_the_same_surface_term(self) -> None:
        self.assertIn("\t\ty = x*SE;", self.out)
        self.assertIn("var y = x*SE-(Math.PI*Math.pow(x, 2)", self.out)
        self.assertIn("(0.5-((c*SE)-", self.out)
        self.assertNotIn("2*x*SE", self.out)
        self.assertNotIn("(2*c*SE)", self.out)

    def test_the_equilibrium_crack_length_is_halved(self) -> None:
        self.assertEqual(self.out.count("(SE*E)/(2*Math.PI*Math.pow(stress, 2))"), 2)
        self.assertNotIn("(SE*E)/(Math.PI", self.out)

    def test_the_axis_is_in_mj_per_metre_and_ticked_on_scale(self) -> None:
        self.assertIn("/mJ per m</text>", self.out)
        self.assertIn('text-anchor="middle" y="178" x="341.8"', self.out)
        self.assertIn('text-anchor="middle" y="178" x="481.0"', self.out)
        self.assertNotIn('y="178" x="440"', self.out)
        self.assertIn("top: 310px;", self.out)
        self.assertIn("left: 310px;", self.out)
        self.assertIn("text-align:center;", self.out)
        self.assertNotIn("left: 425px;", self.out)

    def test_the_slider_label_and_the_reset_flag_are_fixed(self) -> None:
        self.assertIn('<div id="lab1">Fracture energy</div>', self.out)
        self.assertNotIn("Surface Energy", self.out)
        self.assertIn("\tbroken = false;", self.out)
        self.assertNotIn("brokem", self.out)

    def test_the_malformed_arrowhead_is_closed(self) -> None:
        self.assertIn("d='M0,0 V6 L3,3 Z'", self.out)
        self.assertNotIn("d='M0,0 V6 L3,3 3'", self.out)

    def test_the_mathjax_bundle_is_svg(self) -> None:
        self.assertIn(port.MATHJAX_SVG_URL, self.out)
        self.assertIn("svg: { displayAlign: 'left' }", self.out)

    def test_the_extra_script_is_appended_before_body(self) -> None:
        self.assertIn("energy_readout", self.out)
        self.assertLess(self.out.index("energy_readout"), self.out.index("</body>"))
        self.assertIn("mJ/m at c = ", self.out)

    def test_the_provenance_names_the_page_and_the_R_definition(self) -> None:
        self.assertIn("page 'What about tension?'", self.out)
        self.assertIn("as in the TLP's wedging", self.out)
        self.assertIn("c_e = E R / (2 pi sigma^2)", self.out)

    def test_the_spec_entry_records_the_tlp_and_its_url(self) -> None:
        self.assertEqual(SPEC["tlp"], "Brittle Fracture")
        self.assertEqual(
            SPEC["source_url"],
            "https://www.doitpoms.ac.uk/tlplib/brittle_fracture/tension.php",
        )
        self.assertEqual(SPEC["controls"], ["start", "continue", "next"])

    def test_upstream_drift_is_an_error(self) -> None:
        drifted = FIXTURE.replace(r"+2cR", "+3cR")
        with self.assertRaises(ValueError) as ctx:
            port.patch_document(drifted, SPEC, "https://example.org/tension", None)
        self.assertIn("matched nothing", str(ctx.exception))


if __name__ == "__main__":
    unittest.main()
