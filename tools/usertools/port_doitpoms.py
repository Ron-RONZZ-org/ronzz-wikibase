#!/usr/bin/env python3
"""Prepare a DoITPoMS teaching animation for the wiki's `Animation:` namespace.

DoITPoMS (https://www.doitpoms.ac.uk) ships its HTML5 teaching animations as
self-contained HTML+SVG+JavaScript files under each TLP's `HTML5/` directory.
They are licensed CC BY-NC-SA 4.0, the same licence as this wiki, so they can
be ported verbatim — this script produces the wiki-ready document, which is
then saved as an `Animation:` page (content model `text`) and embedded with
`{{#animation:Page}}`. No code change and no deploy is involved: the page is
content.

What the script changes (deliberately minimal — the closer to upstream, the
easier a re-port):

1. the DoITPoMS `#cc` logo block (two relative-path images that do not exist
   here, and the animation frame's CSP allows no external images) becomes a
   text licence badge (hover still reveals the CC notice) plus a text
   attribution;
2. the `.dbutton` control sprites (`/images/{menu,previous,next,restart,
   start,continue,reset}.png`, same problem — without this the "next" arrow renders
   invisible and the page logs a CSP error) become inline SVG data URIs. Each
   file's expected control set is declared in SPECS (or defaults to next/
   restart/reset) and a mismatch fails loudly;
3. local images the document references (`../imagesT/*.jpg`, `../imagesS/*.jpg`
   — any `../images<X>/` directory) become data URIs, because the frame CSP is
   `img-src data:` only. Static `src` attributes are replaced directly; a
   dynamic expression such as `picsrcM.src = "../imagesT/p"+imgNum+".jpg"` is
   pointed at a generated `ANIMATION_IMAGES` map. This is the one place the
   JavaScript is edited. The map carries only files that are *not* already
   inlined in a static `src` (otherwise the same bytes would be stored twice,
   which can push a large port past `Maxarticlesize`);
4. `<meta name="animation-viewport">` and `<meta name="description">` are added,
   so the embed needs no size arguments and gets a proper caption, and the
   root element is labelled `lang="en"` (upstream ships a bare `<html>`; every
   animation is English prose);
5. a provenance comment (TLP page + source URL + licence + the changes) is
   prepended.

Three opt-in SPECS keys cover the cases a wiki-specific reason forces:

* `replacements` — literal `[old, new]` pairs applied to the document (the
  brittle-fracture port shows the displayed zero-potential distance as the
  standard `σ` instead of the TLP's `β`, aligns the graph's tick labels to the
  plotted scale, raises the opening `σ` to 0.4 nm so the well is visible,
  shortens the cover headline and hyphenates "Lennard-Jones"); each `old` that
  matches nothing is upstream drift and raises. An optional `notation_note`
  supplies the wording the provenance comment uses.
* `mathjax_svg` — switch the MathJax bundle from CHTML to SVG output. The frame
  CSP is `font-src data:` only, so CHTML's web fonts are blocked (and log a
  CSP error); SVG output draws glyphs as paths and needs no font download.
* `extra_script` — a self-contained script appended just before `</body>` for
  a wiki-side addition (the brittle-fracture port draws σ and ε guides on the
  graph that follow the sliders, and auto-scales the force graph to its curve
  in pN per bond). Optional `extra_script_note` words the provenance entry.

The SVG and the rest of the JavaScript are left byte-for-byte upstream.

The wedging animation's entry uses all three keys for a correctness fix the
TLP itself carries: its strain term and its surface term are on different unit
scales, so its dU/dc = 0 puts the equilibrium crack length 10^(1/4) short of
the physical value. The replacement restores the scaling, labels each slider
with the symbol it sets (d, h, R, E), fixes the surface-energy unit (J/m²) and
drops a stray leader line; the appended script plots the true energies in mJ
for the strip (the file's otherwise unused width constant b = 50, read as
millimetres), auto-scales the y axis and its tick labels, clips the curves to
the plot box, and reads out U, U_E and U_S at the current crack length. Record such a correction in `notation_note`/`extra_script_note` — a
re-port must not silently drop it.

Usage::

    # 1. download the animation's HTML file(s) from the TLP page's HTML5/ dir
    mkdir -p ~/tmp/polymerbasics && cd ~/tmp/polymerbasics
    curl -O https://www.doitpoms.ac.uk/tlplib/polymerbasics/HTML5/newman4.html
    #    and, when the animation uses images, its image directory too
    #    (the TLP uses imagesT/ and imagesS/; mirror whichever the markup names)
    mkdir -p imagesT
    curl -O https://www.doitpoms.ac.uk/tlplib/polymerbasics/imagesT/it0001.jpg ...

    # 2. patch it
    python3 tools/usertools/port_doitpoms.py \\
        --src ~/tmp/polymerbasics --out ~/tmp/polymerbasics/port

    # 3. create the page with the patched file's contents, content model "text"
    #    (Special:Import, the API's action=edit&contentmodel=text, or an MCP
    #    create-page call), then embed it:
    #      {{#animation:PolymerBasics/Butane Newman projection}}

The animations ported on 2026-11-29 (the TLP "Polymer Basics", page
"Shape, size & structure I"), 2026-11-30 (page "Polymer identification"),
2026-12-01 (page "Synthesis"), the two "Brittle Fracture" animations of page
"When do atomic bonds break?", the wedging animation of page "Can we
calculate the energy changes?" (2026-12-05) and the tension animation of page
"What about tension?" (2026-12-06) are in SPECS; pass
--title/--description/--viewport for any other file.

The tension entry defines the surface term as cR, with R the fracture energy
(the work per unit area of the new crack surface pair), matching the wedging
animation; the TLP's 2cR used R for a single new surface, so the coefficient
halves and the unstable equilibrium sits at c_e = E R / (2 * pi * sigma^2)
(the physics is unchanged — the symbol is now consistent across the TLP). It
also auto-scales the energy axis, which the TLP fixed at +/-200 mJ, and reads
out c_e, U, U_E and U_S.

Requires the standard library only. The pure transform is covered by
tools/tests/test_port_doitpoms.py and
tools/tests/test_port_doitpoms_tension.py.

License: GPL-2.0-or-later
"""

from __future__ import annotations

import argparse
import base64
import json
import pathlib
import re
import sys
from typing import Mapping

#: The wiki-side script appended to the wedging animation: correct the graph
#: and add the energy readout. Kept as a constant so the SPECS entry stays
#: readable; see the entry's comments for the reasoning.
WEDGING_SCRIPT = """<script>
/* Wiki port: the TLP plotted the raw slider integers against the Flash
   version's axis; the true energies are E d^3 h^2 / (8 c^3) and c R, per
   unit width, so for a strip b wide: 1e-4 * b * E d^3 h^2 / (8 c^3) and
   1e-5 * b * c * SE joule, i.e. 0.1 * b * ... and 0.01 * b * ... mJ with b
   in metres. Plot those, auto-scale and relabel the axis, and read out the
   energy at the current crack length. */
(function () {
  var strip = b * 1e-3;   /* the file's width constant b = 50, in metres */
  function energy(c) {
    var strain = 0.1 * strip * E * d * d * d * h * h / (8 * c * c * c);
    var surface = 0.01 * strip * c * SE;
    return { strain: strain, surface: surface, total: strain + surface };
  }
  function cstar() {
    return Math.pow(30 * E * d * d * d * h * h / (8 * SE), 1 / 4);
  }
  function num(v) {
    return v >= 10 ? v.toFixed(0) : v >= 1 ? v.toFixed(1) : v.toFixed(2);
  }
  function niceStep(x) {
    var p = Math.pow(10, Math.floor(Math.log(x) / Math.LN10));
    var m = x / p, c = [1, 2, 2.5, 5, 10];
    for (var i = 0; i < c.length; i++) if (m <= c[i]) return c[i] * p;
    return 10 * p;
  }

  /* The eleven y-tick labels live in the shared graticule group. */
  var yTicks = null;
  function axisTicks() {
    if (yTicks) return yTicks;
    var g = document.querySelector('#p2 #graff');
    if (!g) return null;
    yTicks = Array.prototype.filter.call(g.querySelectorAll('text'), function (t) {
      return t.getAttribute('x') === '257';
    }).sort(function (a, b) { return +a.getAttribute('y') - +b.getAttribute('y'); });
    return yTicks;
  }

  /* Scale the axis to the well, its right-hand branch (the total at four
     times c*, or the axis end) and the point being marked, so the marker
     stays on the visible curve while the wedge is pulled out. */
  var focusC = null;
  function setScale() {
    var cs = cstar();
    var top = Math.max(
      energy(cs).total,
      energy(Math.min(4 * cs, xMax)).total,
      energy(focusC === null ? cs : focusC).total
    );
    yMax = 10 * niceStep(top / 10);
    var ticks = axisTicks();
    if (ticks) for (var i = 0; i < ticks.length; i++) {
      ticks[i].textContent = String(Math.round(yMax * (1 - i / (ticks.length - 1)) * 100) / 100);
    }
  }

  function px(c) { return graph_mc_x + graph_mc_width * (c / xMax); }
  function py(v) { return graph_mc_y + graph_mc_height * (1 - v / yMax); }

  /* The curves are clipped to the plot box, so a value above the axis simply
     leaves the graph instead of being drawn over the panel. */
  function plot(el, f) {
    var pts = [];
    for (var x = 1; x <= graph_mc_width; x++) {
      pts.push(px(x) + ',' + py(Math.min(f(x), 2 * yMax)));
    }
    el.setAttribute('points', pts.join(' '));
  }

  var clipped = false;
  function clipCurves() {
    if (clipped) return;
    var svg = document.querySelector('#p6 svg');
    var defs = document.createElementNS('http://www.w3.org/2000/svg', 'defs');
    var clip = document.createElementNS('http://www.w3.org/2000/svg', 'clipPath');
    clip.setAttribute('id', 'wikiPlotClip');
    var rect = document.createElementNS('http://www.w3.org/2000/svg', 'rect');
    rect.setAttribute('x', graph_mc_x);
    rect.setAttribute('y', graph_mc_y);
    rect.setAttribute('width', graph_mc_width);
    rect.setAttribute('height', graph_mc_height);
    clip.appendChild(rect);
    defs.appendChild(clip);
    svg.insertBefore(defs, svg.firstChild);
    [TEG, SG, SEG].forEach(function (el) {
      el.setAttribute('clip-path', 'url(#wikiPlotClip)');
    });
    clipped = true;
  }

  function marker(c) {
    var u = Math.min(energy(c).total, yMax);
    document.getElementById('point_mc').setAttribute('cx', px(c));
    document.getElementById('point_mc').setAttribute('cy', py(u));
  }

  var readoutEl = null;
  function readout(c) {
    if (!readoutEl) {
      readoutEl = document.createElement('div');
      readoutEl.id = 'energy_readout';
      readoutEl.style.cssText = 'position:absolute;left:70px;top:330px;width:260px;' +
        'font:12px Arial,sans-serif;line-height:1.3;color:#036;';
      document.getElementById('p6').appendChild(readoutEl);
    }
    var u = energy(c);
    readoutEl.innerHTML = 'U = ' + num(u.total) + ' mJ at c = ' + (c / 10).toFixed(2) + ' mm<br>' +
      'U<sub>E</sub> = ' + num(u.strain) + ', U<sub>S</sub> = ' + num(u.surface) + ' mJ';
  }

  var TEG = document.getElementById('TEG_mc');
  var SG = document.getElementById('SG_mc');
  var SEG = document.getElementById('SEG_mc');
  window.doStrainGraph = function () { setScale(); plot(SG, function (c) { return energy(c).strain; }); };
  window.doSEGraph = function () { setScale(); plot(SEG, function (c) { return energy(c).surface; }); };
  window.doTotalEnergyGraph = function () {
    setScale();
    plot(TEG, function (c) { return energy(c).total; });
    plot(SG, function (c) { return energy(c).strain; });
    plot(SEG, function (c) { return energy(c).surface; });
  };
  window.placePoint = function () {
    focusC = cstar();
    wedgeposition();
    marker(focusC);
    readout(focusC);
  };
  window.placePoint2 = function () {
    wedge2position();
    focusC = cstar() - (WP2 - WP);
    doTotalEnergyGraph();
    marker(focusC);
    readout(focusC);
  };

  clipCurves();
  doTotalEnergyGraph();
  placePoint();
})();
</script>"""

#: The wiki-side script appended to the tension animation: the TLP fixes the
#: energy axis to +/-200 mJ, which leaves the default +/-25 mJ curves in the
#: bottom eighth of the frame, and its readout is a single dot. Auto-scale the
#: axis to the plotted curves, relabel its ticks in mJ per metre of crack
#: front, and read out c_e, U, U_E and U_S. Kept as a constant so the SPECS
#: entry stays readable.
TENSION_SCRIPT = """<script>
/* Wiki port: the TLP's y axis is fixed at +/-200 mJ (yMax = 0.2 J), so the
   curves of the default parameters (+/-25 mJ) sit in the bottom eighth of
   the frame and every other slider setting is misread; the only readout is
   the dot on the graph. Scale the axis to the plotted curves, relabel its
   ticks in mJ per metre of crack front, and give c_e, U, U_E and U_S at the
   current crack length. */
(function () {
  var svg = document.querySelector('#p1 svg');
  var yTicks = Array.prototype.filter.call(svg.querySelectorAll('text'), function (t) {
    return t.getAttribute('x') === '304';
  }).sort(function (a, b) { return +a.getAttribute('y') - +b.getAttribute('y'); });

  function strainMax() { return Math.PI * stress * stress * cMax * cMax / E; }
  function surfaceMax() { return cMax * SE; }
  function cEquil() { return SE * E / (2 * Math.PI * stress * stress); }

  function niceCeil(x) {
    var p = Math.pow(10, Math.floor(Math.log(x) / Math.LN10));
    var m = x / p, c = [1, 2, 2.5, 5, 10];
    for (var i = 0; i < c.length; i++) if (m <= c[i]) return c[i] * p;
    return 10 * p;
  }
  function num(v) {
    var a = Math.abs(v);
    return a >= 100 ? v.toFixed(0) : a >= 10 ? v.toFixed(1) : v.toFixed(2);
  }
  function tick(v) {
    return String(Number(Math.abs(v) >= 10 ? v.toFixed(0) : v.toFixed(1)));
  }
  function mm(v) { return (v * 1000).toFixed(2); }

  function setScale() {
    yMax = niceCeil(Math.max(strainMax(), surfaceMax(), cEquil() * SE / 2));
    for (var i = 0; i < yTicks.length; i++) {
      yTicks[i].textContent = tick(yMax * (1 - 2 * i / (yTicks.length - 1)) * 1000);
    }
    doTotalEnergyGraph();
  }

  function readout() {
    var el = document.getElementById('energy_readout');
    if (!el) {
      el = document.createElement('div');
      el.id = 'energy_readout';
      el.style.cssText = 'position:absolute;left:314px;top:22px;width:170px;' +
        'font:10px Arial,sans-serif;line-height:1.35;color:#009;pointer-events:none;';
      document.getElementById('kanvas').appendChild(el);
    }
    var onPage2 = document.getElementById('page2').style.visibility === 'visible';
    var x = onPage2 ? c : cEquil();
    var uE = -Math.PI * stress * stress * x * x / E;
    var uS = x * SE;
    el.innerHTML = 'c<sub>e</sub> = ' + mm(cEquil()) + ' mm<br>' +
      'U = ' + num((uE + uS) * 1000) + ' mJ/m at c = ' + mm(x) + ' mm<br>' +
      'U<sub>E</sub> = ' + num(uE * 1000) + ', U<sub>S</sub> = ' + num(uS * 1000);
  }

  function wrap(name, after) {
    var original = window[name];
    window[name] = function () {
      var result = original.apply(this, arguments);
      after();
      return result;
    };
  }
  wrap('SE_sb_change', function () { setScale(); readout(); });
  wrap('stress_sb_change', function () { setScale(); readout(); });
  wrap('E_sb_change', function () { setScale(); readout(); });
  wrap('placePoint', readout);
  wrap('resett', function () { setScale(); readout(); });

  setScale();
  readout();
})();
</script>"""

SOURCE_URL = "https://www.doitpoms.ac.uk/tlplib/polymerbasics/flexibility.php"

#: Upstream files already ported, with the metadata their pages carry.
#: `controls` lists the `.dbutton` sprite kinds the file defines; `images`
#: names the directory (relative to --src) holding its referenced images.
SPECS: dict[str, dict[str, object]] = {
    "newman4.html": {
        "viewport": "720x520",
        "title": "Butane Newman projection",
        "description": (
            "Drag the molecule to change the torsion angle of butane and watch "
            "the potential-energy curve."
        ),
        "page": "Shape, size & structure I",
        "source_url": "https://www.doitpoms.ac.uk/tlplib/polymerbasics/flexibility.php",
        "controls": ["next", "restart", "reset"],
    },
    "3D_PE_3.html": {
        "viewport": "680x420",
        "title": "Polyethene chain conformation",
        "description": (
            "Build a poly(ethene) chain and choose trans, gauche+ or gauche- "
            "for each C-C backbone bond."
        ),
        "page": "Shape, size & structure I",
        "source_url": "https://www.doitpoms.ac.uk/tlplib/polymerbasics/flexibility.php",
        "controls": ["next", "restart", "reset"],
    },
    "identification_test3.html": {
        "viewport": "620x560",
        "title": "Polymer identification",
        "description": (
            "Identify seven common polymers step by step using density, flame, "
            "solvent, heat and scratch tests."
        ),
        "page": "Polymer identification",
        "source_url": "https://www.doitpoms.ac.uk/tlplib/polymerbasics/identification.php",
        "controls": ["previous", "next", "start", "restart"],
        "images": "imagesT",
    },
    "synthesis.html": {
        "viewport": "580x420",
        "title": "Polymerisation mechanisms",
        "description": (
            "Follow chain growth and step growth polymerisation, stage by stage."
        ),
        "page": "Synthesis",
        "source_url": "https://www.doitpoms.ac.uk/tlplib/polymerbasics/synthesis.php",
        "controls": ["menu", "next", "previous", "start"],
        "images": "imagesS",
    },
    "LJ_potential.html": {
        "viewport": "590x450",
        "title": "Lennard-Jones potential",
        "description": (
            "Vary the bond energy \u03b5 and the zero-potential separation \u03c3 "
            "(the equilibrium separation is 2^(1/6)\u03c3 \u2248 1.12\u03c3) to see the "
            "Lennard-Jones energy and force curves and the theoretical breaking "
            "stress."
        ),
        "page": "When do atomic bonds break?",
        "tlp": "Brittle Fracture",
        "source_url": "https://www.doitpoms.ac.uk/tlplib/brittle_fracture/bond_break.php",
        "controls": ["start"],
        # The TLP calls the zero-potential distance β; the standard symbol is σ.
        "replacements": [
            [r"\beta ^{12}", r"\sigma ^{12}"],
            [r"\beta ^{6}", r"\sigma ^{6}"],
            ["<i>&beta;</i>", "<i>&sigma;</i>"],
            # The x-tick labels are left over from the Flash graph geometry and
            # do not match the plotted scale (the SVG width is 174 px for 1 nm,
            # so 0.1-0.8 nm sit at 324.4 .. 446.2 px in 17.4 px steps, which is
            # the σ slider's range). 9 px keeps them from touching at that pitch.
            ['font-size="12" text-anchor="end" y="178" x="340"', 'font-size="9" text-anchor="middle" y="178" x="324.4"'],
            ['font-size="12" text-anchor="end" y="178" x="377"', 'font-size="9" text-anchor="middle" y="178" x="341.8"'],
            ['font-size="12" text-anchor="end" y="178" x="414"', 'font-size="9" text-anchor="middle" y="178" x="359.2"'],
            ['font-size="12" text-anchor="end" y="178" x="451"', 'font-size="9" text-anchor="middle" y="178" x="376.6"'],
            ['font-size="12" text-anchor="end" y="178" x="488"', 'font-size="9" text-anchor="middle" y="178" x="394.0"'],
            # The y-tick labels are spaced for the original ±5000 scale; align
            # them to the plotted energy scale (y = 161 - 58*U): 2 -> 49 ... -2
            # -> 281 (baseline, 4 px below the visual centre).
            ['y="23" x="304"', 'y="49" x="304"'],
            ['y="52" x="304"', 'y="72" x="304"'],
            ['y="81" x="304"', 'y="95" x="304"'],
            ['y="110" x="304"', 'y="119" x="304"'],
            ['y="139" x="304"', 'y="142" x="304"'],
            ['y="168" x="304"', 'y="165" x="304"'],
            ['y="197" x="304"', 'y="188" x="304"'],
            ['y="226" x="304"', 'y="211" x="304"'],
            ['y="255" x="304"', 'y="235" x="304"'],
            ['y="284" x="304"', 'y="258" x="304"'],
            ['y="313" x="304"', 'y="281" x="304"'],
            # Extend the labelled range to the σ slider's maximum (0.8 nm).
            [
                '>0.5</text>\n',
                '>0.5</text>\n'
                '      <text font-family="sans-serif" font-size="9" text-anchor="middle" y="178" x="411.4"  fill="#009">0.6</text>\n'
                '      <text font-family="sans-serif" font-size="9" text-anchor="middle" y="178" x="428.8"  fill="#009">0.7</text>\n'
                '      <text font-family="sans-serif" font-size="9" text-anchor="middle" y="178" x="446.2"  fill="#009">0.8</text>\n',
            ],
            # The animation opened with σ = 0.1 nm, squeezing the well against
            # the left edge of the 0-1 nm axis; start at 0.4 nm instead.
            ["var b = 10;", "var b = 40;"],
            ['document.getElementById("b_sb").value = 100;',
             'document.getElementById("b_sb").value = 400;'],
            # The axis title still sat at the old label centre; centre it on the
            # graph (307..481 -> 394; width 120 -> left 334).
            ["left: 412px;", "left: 334px;"],
            # The cover page headline repeated the whole explanation; the TLP's
            # own short title is enough.
            [
                "The Lennard-Jones Potential and how it is used to calculate\n"
                "        the theoretical ultimate tensile strength of a chain of atoms.",
                "Lennard Jones Potential",
            ],
            # The TLP spells the name without a hyphen in three places; the
            # page uses the correct hyphenated form throughout.
            ["Lennard Jones Potential", "Lennard-Jones Potential"],
        ],
        "notation_note": (
            "the displayed zero-potential distance was relabelled \u03c3 instead of\n"
            "  \u03b2, so the animation matches standard Lennard-Jones notation; the\n"
            "  cover headline was shortened to 'Lennard-Jones Potential' and the\n"
            "  remaining spellings were hyphenated; the graph's x-axis tick labels\n"
            "  were repositioned to the plotted scale and extended to 0.8 nm, the\n"
            "  y-axis tick labels were aligned to the plotted scale, the axis title\n"
            "  centred, and the opening σ raised from 0.1 to 0.4 nm;"
        ),
        # Mark σ on the energy/force graph, following the b slider.
        "extra_script": """<script>
/* Wiki port: mark \u03c3 and \u03b5, and scale the force graph to its curve. */
(function () {
  var svg = document.querySelector('#p2 svg');
  if (!svg) return;
  var NS = 'http://www.w3.org/2000/svg';
  function el(tag, attrs) {
    var e = document.createElementNS(NS, tag);
    for (var k in attrs) e.setAttribute(k, attrs[k]);
    return e;
  }

  /* \u03c3: vertical guide at r = \u03c3, where U = 0 */
  var sigma = el('line', { id: 'sigma-guide', stroke: '#c00', 'stroke-width': 1,
    'stroke-dasharray': '4,3', 'stroke-opacity': 0.7, y1: 17, y2: 307 });
  var sigmaLabel = el('text', { id: 'sigma-label', 'font-family': 'sans-serif',
    'font-size': 12, 'text-anchor': 'middle', y: 322, fill: '#c00' });
  sigmaLabel.textContent = '\u03c3';
  svg.appendChild(sigma);
  svg.appendChild(sigmaLabel);

  /* \u03b5: dimension at r = 2^(1/6)\u03c3, from U = 0 down to the well minimum */
  var group = el('g', { id: 'epsilon-marker' });
  var vert = el('line', { id: 'epsilon-line', stroke: '#080', 'stroke-width': 1 });
  var capTop = el('line', { stroke: '#080', 'stroke-width': 1 });
  var capBot = el('line', { stroke: '#080', 'stroke-width': 1 });
  var epsLabel = el('text', { id: 'epsilon-label', 'font-family': 'sans-serif',
    'font-size': 12, 'font-style': 'italic', 'text-anchor': 'middle', fill: '#080' });
  epsLabel.textContent = '\u03b5';
  group.appendChild(vert);
  group.appendChild(capTop);
  group.appendChild(capBot);
  group.appendChild(epsLabel);
  svg.appendChild(group);

  function place() {
    var xs = Number(graph_mc_x) + Number(b) * graph_mc_width / xMax;
    sigma.setAttribute('x1', xs);
    sigma.setAttribute('x2', xs);
    sigmaLabel.setAttribute('x', xs);

    var xm = Number(graph_mc_x) + Math.pow(2, 1 / 6) * Number(b) * graph_mc_width / xMax;
    var y0 = Number(graph_mc_y) + Number(graph_mc_height) * 0.5 - 1;
    var y1 = y0 + Number(a) * Number(graph_mc_height) / Number(yMax);
    vert.setAttribute('x1', xm);
    vert.setAttribute('x2', xm);
    vert.setAttribute('y1', y0);
    vert.setAttribute('y2', y1);
    capTop.setAttribute('x1', xm - 4);
    capTop.setAttribute('x2', xm + 4);
    capTop.setAttribute('y1', y0);
    capTop.setAttribute('y2', y0);
    capBot.setAttribute('x1', xm - 4);
    capBot.setAttribute('x2', xm + 4);
    capBot.setAttribute('y1', y1);
    capBot.setAttribute('y2', y1);
    epsLabel.setAttribute('x', xm);
    epsLabel.setAttribute('y', Math.max(y1 + 12, 212));
  }

  /* The force curve is dU/dx in kJ mol-1 per 0.01 nm; the graph plots it
     against a fixed yMax of 5, so it hugs the axis and the upstream
     5000..-5000 ticks are meaningless. Scale the axis to the curve and label
     it per bond: 1 kJ mol-1 nm-1 = 1.6605 pN per bond, so F_pN = 166.054*y
     and the maximum is 397.9*a/b pN. The top tick (0.8 of the half-range)
     is that maximum. */
  var ENERGY_YMAX = Number(yMax);

  function niceStep(x) {
    var p = Math.pow(10, Math.floor(Math.log(x) / Math.LN10));
    var m = x / p;
    var c = [1, 1.5, 2, 2.5, 3, 4, 5, 10];
    for (var i = 0; i < c.length; i++) if (m <= c[i]) return c[i] * p;
    return 10 * p;
  }

  function forceScale() {
    var fmax = 397.9 * Number(a) / Number(b);   // pN per bond
    var step = niceStep(fmax / 5);
    var top = 5 * step;
    yMax = 2.5 * top / 166.054;                 // code units for +/-top pN
    return { step: step, top: top };
  }

  function setForceLabels(sc) {
    for (var i = 1; i <= 11; i++) {
      document.getElementById('yy' + i).textContent = String(+((6 - i) * sc.step).toFixed(2));
    }
    document.getElementById('scale_mc').innerHTML = 'Force /pN per bond';
  }

  place();

  function afterSlider() {
    if (gchoice == 1) {
      var sc = forceScale();
      doForceGraph();
      setForceLabels(sc);
    }
    place();
  }

  function wrapSlider(name) {
    var original = window[name];
    window[name] = function (v) { original(v); afterSlider(); };
  }
  wrapSlider('bsb_sb_change');
  wrapSlider('asb_sb_change');

  function showEps(show) { group.style.display = show ? '' : 'none'; }
  var energy = window.energy_btn_onRelease;
  window.energy_btn_onRelease = function () {
    yMax = ENERGY_YMAX;
    energy();
    place();
    showEps(true);
  };
  var force = window.force_btn_onRelease;
  window.force_btn_onRelease = function () {
    var sc = forceScale();
    force();
    setForceLabels(sc);
    showEps(false);
  };
  showEps(true);
})();
</script>""",
        "extra_script_note": (
            "a small appended script marks the zero-potential separation \u03c3 and\n"
            "  the well depth \u03b5 on the graph (guides that follow the sliders), and\n"
            "  auto-scales the force graph to its curve in pN per bond;"
        ),
        # The frame CSP is font-src data: only, so CHTML web fonts are blocked.
        "mathjax_svg": True,
    },
    "planecrack.html": {
        "viewport": "590x450",
        "title": "Plane crack",
        "description": (
            "Break a whole plane of bonds at once, then watch a crack break "
            "successive bonds — and why real breaking stresses are far lower."
        ),
        "page": "When do atomic bonds break?",
        "tlp": "Brittle Fracture",
        "source_url": "https://www.doitpoms.ac.uk/tlplib/brittle_fracture/bond_break.php",
        "controls": ["start"],
    },
    "wedging_diagram.html": {
        "viewport": "590x450",
        "title": "Wedging energies",
        "description": (
            "Drive a wedge under a peeling layer: vary the wedge position, layer "
            "thickness and height, surface energy and Young's modulus to see the "
            "strain, surface and total energy and the equilibrium crack length."
        ),
        "page": "Can we calculate the energy changes?",
        "tlp": "Brittle Fracture",
        "source_url": "https://www.doitpoms.ac.uk/tlplib/brittle_fracture/calculate.php",
        "controls": ["start", "continue", "next"],
        # The equations are \\[ ... \\] but the frame CSP is font-src data:
        # only, so CHTML's web fonts would be blocked.
        "mathjax_svg": True,
        # Each of the three story pages defines the same arrowhead marker; the
        # path is malformed (`L3,3 3` leaves the line-to short) and Chromium
        # logs an SVG parse error per definition. The marker is never used
        # (no marker-end in the file), so closing the triangle is enough.
        #
        # The unit mismatch: `U_E = E d^3 h^2 / (8 c^3)` and `U_S = c R` are
        # both per unit width (J/m), but the code drops the SI conversions that
        # differ between the two terms (1e-4 for the strain term, 1e-5 for the
        # surface term), so its dU/dc = 0 sits at (3 E d^3 h^2 / 8 SE)^(1/4) —
        # 10^(1/4) shorter than the physical equilibrium. Restoring the factor
        # makes the drawn crack length and the marked point correct; the
        # appended script below then plots the true energies.
        "replacements": [
            ["d='M0,0 V6 L3,3 3'", "d='M0,0 V6 L3,3 Z'"],
            ["(3*E*Math.pow(d, 3)*Math.pow(h, 2))/(8*SE)",
             "(30*E*Math.pow(d, 3)*Math.pow(h, 2))/(8*SE)"],
            # The axis title sits 10 px from the left edge; the last x tick is
            # left over from the Flash geometry. The leader line on the "+cR"
            # page runs from the text across the axis into the plot.
            ['y="80" x="220"', 'y="80" x="230"'],
            ['y="300" x="468"', 'y="300" x="460"'],
            ['<line y1="165" x1="150" y2="260" x2="280"  stroke-width="1" stroke="#000" fill="none"/>', ""],
            # Name each slider's symbol in the formula; the surface energy is
            # R (J/m^2), and its readout lost the exponent.
            ["Peeling layer thickness<br>", "Peeling layer thickness, <i>d</i><br>"],
            ["Wedge height<br>", "Wedge height, <i>h</i><br>"],
            ["Surface energy<br>", "Surface energy, <i>R</i><br>"],
            ["Young's modulus<br>", "Young's modulus, <i>E</i><br>"],
            ['SE/10+" J/m"', 'SE/10+" J/m\u00b2"'],
            # 20 px more canvas so the energy readout clears the licence footer.
            ["setAnimDimensions(550,400);", "setAnimDimensions(550,420);"],
        ],
        "notation_note": (
            "the unused arrowhead marker's malformed path, which logged an SVG\n"
            "  parse error on each of the three story pages, was closed into a\n"
            "  valid triangle; the equilibrium crack length was restored to its\n"
            "  physical value (the code mixed the two energy terms' unit scales,\n"
            "  which put dU/dc = 0 at 10^(1/4) of the correct c); the last\n"
            "  x-axis tick was moved onto the plotted scale, the stray leader\n"
            "  line on the '+cR' page was dropped, each slider now names the\n"
            "  symbol it sets (d, h, R, E) and the surface energy reads J/m^2;"
        ),
        "extra_script": WEDGING_SCRIPT,
        "extra_script_note": (
            "the energy graph is redrawn from the corrected SI formulas as the\n"
            "  energy of the strip, whose width is the file's otherwise unused\n"
            "  constant b = 50 read as millimetres (the TLP plotted the raw\n"
            "  slider integers against the Flash axis); its y axis auto-scales\n"
            "  and its tick labels follow, and a readout under the figure gives\n"
            "  U, U_E and U_S at the current crack length;"
        ),
    },
    "tension_energies.html": {
        "viewport": "590x450",
        "title": "Tension energies",
        "description": (
            "Grow a crack in a plate held under a constant tensile stress: the "
            "elastic strain energy released and the fracture energy consumed, "
            "their sum, and the unstable equilibrium crack length."
        ),
        "page": "What about tension?",
        "tlp": "Brittle Fracture",
        "source_url": "https://www.doitpoms.ac.uk/tlplib/brittle_fracture/tension.php",
        "controls": ["start", "continue", "next"],
        # The TLP writes the surface term as 2cR, using R for the energy of one
        # new surface. This wiki's wedging animation defines R as the fracture
        # energy (the work per unit area of the new crack surface pair), so the
        # term is cR and dU/dc = 0 at c_e = E R / (2 pi sigma^2). The physics
        # is unchanged -- only the symbol's definition, now consistent across
        # the TLP's two energy animations.
        "replacements": [
            # U = -pi sigma^2 c^2 / E + cR (the TLP also doubled the exponent).
            [
                r"\[ U=-\frac{\pi \sigma ^{2}c^{^{2}}}{E}+2cR \]",
                r"\[ U=-\frac{\pi \sigma ^{2}c^{2}}{E}+cR \]",
            ],
            # The surface-energy term, its sum and the marker on the graph.
            ["\t\ty = 2*x*SE;", "\t\ty = x*SE;"],
            [
                "var y = 2*x*SE-(Math.PI*Math.pow(x, 2)*Math.pow(stress, 2))/E;",
                "var y = x*SE-(Math.PI*Math.pow(x, 2)*Math.pow(stress, 2))/E;",
            ],
            [
                "(SE*E)/(Math.PI*Math.pow(stress, 2))",
                "(SE*E)/(2*Math.PI*Math.pow(stress, 2))",
            ],
            ["(0.5-((2*c*SE)-", "(0.5-((c*SE)-"],
            # Each slider names the quantity it sets; R is the fracture energy.
            [
                '<div id="lab1">Surface Energy</div>',
                '<div id="lab1">Fracture energy</div>',
            ],
            # The energy is per unit length of crack front, so the axis reads
            # mJ per metre (the TLP's "Energy /mJ" is per unit thickness).
            ['fill="#009">Energy\n      /mJ</text>',
             'fill="#009">Energy\n      /mJ per m</text>'],
            # The x-tick labels are left over from the Flash graph geometry:
            # the SVG is 174 px wide for 20 mm, so 4/8/12/16/20 mm sit at
            # 341.8/376.6/411.4/446.2/481.0 px (the old 340..488 drifted by
            # up to 7 px and the last ran past the plot box).
            ['font-size="12" text-anchor="end" y="178" x="340"',
             'font-size="12" text-anchor="middle" y="178" x="341.8"'],
            ['font-size="12" text-anchor="end" y="178" x="377"',
             'font-size="12" text-anchor="middle" y="178" x="376.6"'],
            ['font-size="12" text-anchor="end" y="178" x="414"',
             'font-size="12" text-anchor="middle" y="178" x="411.4"'],
            ['font-size="12" text-anchor="end" y="178" x="451"',
             'font-size="12" text-anchor="middle" y="178" x="446.2"'],
            ['font-size="12" text-anchor="end" y="178" x="488"',
             'font-size="12" text-anchor="middle" y="178" x="481.0"'],
            # The restart handler clears the misspelt `brokem`, so after one
            # fracture the crack could never move again on a second run.
            ["\tbrokem = false;", "\tbroken = false;"],
            # The arrowhead marker's path is malformed (`L3,3 3` leaves the
            # line-to short), so Chromium logs an SVG parse error and draws
            # none of the crack's three arrows; closing the triangle fixes both.
            ["d='M0,0 V6 L3,3 3'", "d='M0,0 V6 L3,3 Z'"],
            # The x-axis title sat across the plotted curves (the Flash layout
            # had a wider plot); put it under the frame, centred on the axis.
            [
                "#txt25  {\n\t\t  \ttop: 180px;\n\t\t  \tleft: 425px;\n\t\t\twidth:120px;",
                "#txt25  {\n\t\t  \ttop: 310px;\n\t\t  \tleft: 310px;\n"
                "\t\t\twidth:170px;\n\t\t\ttext-align:center;",
            ],
        ],
        "notation_note": (
            "the surface term is cR with R the fracture energy (the work per\n"
            "  unit area of the new crack surface pair), as in the TLP's wedging\n"
            "  animation; the TLP's 2cR used R for one new surface, so the\n"
            "  coefficient halves and the unstable equilibrium sits at\n"
            "  c_e = E R / (2 pi sigma^2) (the physics is unchanged); the\n"
            "  doubled superscript in the displayed formula was corrected, the\n"
            "  surface-energy slider is labelled 'Fracture energy', the y axis\n"
            "  is in mJ per metre of crack front, the x-tick labels sit on the\n"
            "  plotted scale and its title under the frame (it ran across the\n"
            "  curves), the arrowhead marker's malformed path (an SVG\n"
            "  parse error, and no arrowheads, in Chromium) was closed into a\n"
            "  valid triangle, and a misspelt reset flag that stopped the crack\n"
            "  moving on a second run was fixed;"
        ),
        "extra_script": TENSION_SCRIPT,
        "extra_script_note": (
            "the energy axis auto-scales to the plotted curves and its tick\n"
            "  labels follow (the TLP fixed it to +/-200 mJ, leaving the default\n"
            "  +/-25 mJ curves in the bottom eighth of the frame), and a readout\n"
            "  over the graph gives c_e, U, U_E and U_S at the current crack\n"
            "  length;"
        ),
        # The frame CSP is font-src data: only, so CHTML web fonts are blocked.
        "mathjax_svg": True,
    },
}

#: The TLP a SPECS entry belongs to, when it does not name one.
DEFAULT_TLP = "Polymer Basics"

#: The MathJax combined components: CHTML (external fonts) and SVG (paths).
MATHJAX_CHTML_URL = "https://cdn.jsdelivr.net/npm/mathjax@3/es5/tex-mml-chtml.js"
MATHJAX_SVG_URL = "https://cdn.jsdelivr.net/npm/mathjax@3/es5/tex-svg.js"

#: The default control set for a file whose SPECS entry does not list one.
DEFAULT_CONTROLS = ("next", "restart", "reset")

#: `data:` MIME types for the local images a ported animation references.
IMAGE_MIME = {
    ".gif": "image/gif",
    ".jpeg": "image/jpeg",
    ".jpg": "image/jpeg",
    ".png": "image/png",
    ".svg": "image/svg+xml",
    ".webp": "image/webp",
}

#: `src="../imagesT/name.ext"` / `src="../imagesS/name.ext"` in the markup
#: (single or double quotes, any `images<X>/` directory).
IMAGE_SRC = re.compile(
    r'(\bsrc\s*=\s*)(["\'])(\.\./images[A-Za-z0-9_]*/[^"\']+)\2'
)

#: `picsrcM.src = "../imagesT/p"+imgNum+".jpg"` or
#: `pic2 = "../imagesS/Synthesis0"+n+".jpg"` in the script (any image dir).
DYNAMIC_IMAGE = re.compile(
    r'"\.\./images[A-Za-z0-9_]*/([^"]*)"\s*\+\s*([A-Za-z_$][\w$]*)\s*\+\s*"([^"]*)"'
)

#: The root element, with or without attributes (DoITPoMS ships a bare `<html>`).
HTML_TAG = re.compile(r"<html([^>]*)>")

#: The `#cc` block: the CC badge + the DoITPoMS (Roo) logo, both relative paths.
OLD_LOGOS = re.compile(
    r'<div id="cc" >\s*<img src = "\.\./\.\./\.\./images/by-nc-sa\.svg"[^>]*/>\s*'
    r'<img src = "\.\./\.\./\.\./images/roo\.png"[^>]*/>\s*</div>',
    re.S,
)

NEW_LOGOS = (
    '<div id="cc"> <span class="wb-licence-badge" '
    'onmouseover="showTxt()" onmouseout="hideTxt()" '
    'style="font:bold 12px Verdana,sans-serif;border:1px solid #000;'
    'background:#fff;color:#000;padding:0 8px;height:38px;line-height:38px;'
    'display:inline-block">CC BY-NC-SA 4.0</span> '
    '<span style="float:right;font:11px Verdana,sans-serif;color:#333;'
    'line-height:38px">DoITPoMS &middot; University of Cambridge</span>'
    "</div>"
)

#: `.dbutton` background sprites: label shown on the button, and its CSS width.
CONTROL_IMAGES: dict[str, tuple[str, int]] = {
    "menu": ("Menu", 84),
    "previous": ("\u25c0 Previous", 115),
    "next": ("Next \u25b6", 75),
    "restart": ("\u21ba Restart", 98),
    "start": ("Start \u25b6", 76),
    "continue": ("Continue \u25b6", 118),
    "reset": ("Reset", 84),
}


def provenance(tlp: str, page: str, source_url: str, spec: Mapping[str, object]) -> str:
    """The attribution comment prepended to a ported document."""
    changes = [
        "the two external logo images became text (relative paths that do not\n"
        "  exist here, and the frame CSP allows no external images);",
        "the control-button CSS sprites became inline SVG data URIs;",
        "local images became data URIs (the frame CSP is img-src data: only;\n"
        "  a dynamic image load points at the generated ANIMATION_IMAGES map);",
        'the root element declares lang="en" (the document is English prose);',
    ]
    if spec.get("mathjax_svg"):
        changes.append(
            "MathJax was switched to its SVG output (the frame CSP is\n"
            "  font-src data: only, so CHTML's external web fonts are blocked);"
        )
    if spec.get("replacements"):
        changes.append(
            str(
                spec.get(
                    "notation_note",
                    "declared literal text substitutions were applied where the\n"
                    "  article's notation differs from the TLP's;",
                )
            )
        )
    if spec.get("extra_script"):
        changes.append(
            str(
                spec.get(
                    "extra_script_note",
                    "a small appended script adds the wiki-side annotation;",
                )
            )
        )
    changes.append("and the size/description metadata below was added.")
    return (
        "<!--\n"
        f"  Ported from the DoITPoMS Teaching and Learning Package '{tlp}',\n"
        f"  page '{page}' (University of Cambridge, Department of\n"
        "  Materials Science & Metallurgy):\n"
        f"    {source_url}\n"
        "  Licensed CC BY-NC-SA 4.0 -- the same licence as this wiki. Changes made\n"
        "  for the wiki port: " + "\n  ".join(changes) + "\n"
        "  The SVG and the rest of the JavaScript are unmodified.\n"
        "-->\n"
    )


def control_image_uri(label: str, width: int) -> str:
    """A self-contained data-URI image for a DoITPoMS-style control button."""
    svg = (
        f'<svg xmlns="http://www.w3.org/2000/svg" width="{width}" height="25">'
        f'<rect x="0.5" y="0.5" width="{width - 1}" height="24" rx="4" '
        'fill="#f8f9fa" stroke="#336"/'
        f'><text x="{width / 2}" y="17" font-family="Verdana,sans-serif" '
        'font-size="12" text-anchor="middle" fill="#036">'
        f"{label}</text></svg>"
    )
    return "data:image/svg+xml;base64," + base64.b64encode(svg.encode()).decode()


def replace_control_images(html: str, expected: object = None) -> tuple[str, int, set[str]]:
    """Point the `.dbutton` sprites at inline data URIs; returns (html, count, kinds).

    The rules look like::

        #next, #next3, #next4, #next5, #next6 {
            width: 75px;
            background-image:  url("../../../images/next.png");
        }

    so the selector line carries the kind and the next `background-image:`
    line inside that rule is replaced. `expected` is the set of kinds the file
    should define; a mismatch is upstream drift and raises.
    """
    wanted = set(DEFAULT_CONTROLS if expected is None else expected)
    out: list[str] = []
    kind: str | None = None
    replaced = 0
    found: set[str] = set()
    for line in html.splitlines(keepends=True):
        stripped = line.strip()
        for name in CONTROL_IMAGES:
            if stripped.startswith("#" + name):
                kind = name
                found.add(name)
                break
        if kind and "background-image" in stripped:
            label, width = CONTROL_IMAGES[kind]
            indent = line[: len(line) - len(line.lstrip())]
            out.append(
                f"{indent}background-image: url({control_image_uri(label, width)});\n"
                f"{indent}background-repeat: no-repeat;\n"
            )
            replaced += 1
            continue
        if stripped == "}":
            kind = None
        out.append(line)
    if found != wanted:
        raise ValueError(
            f"control-button rules define {sorted(found)}, expected {sorted(wanted)} — "
            "upstream CSS changed (or the file needs a SPECS entry); re-check the source file"
        )
    if replaced != len(wanted):
        raise ValueError(
            f"replaced {replaced} control-button images, expected {len(wanted)} — "
            "upstream CSS changed; re-check the source file"
        )
    return "".join(out), replaced, found


def image_data_uri(name: str, data: bytes) -> str:
    """A `data:` URI for one local image, MIME from its suffix."""
    mime = IMAGE_MIME.get(pathlib.PurePosixPath(name).suffix.lower())
    if mime is None:
        raise ValueError(f"no data: MIME type for image {name!r}")
    return f"data:{mime};base64," + base64.b64encode(data).decode("ascii")


def embed_images(html: str, images: Mapping[str, bytes]) -> tuple[str, int]:
    """Inline the local images the document references as data URIs.

    The frame CSP is `img-src data:` only, so a relative `../imagesX/…` path
    never loads. Static `src` attributes are replaced; a dynamic expression
    such as `"../imagesT/p"+imgNum+".jpg"` is rewritten to read the generated
    `ANIMATION_IMAGES` map. `images` maps a bare filename to its bytes.

    A file that a static `src` already inlines is left out of the map: the
    bytes are already on the page, and repeating them in the map is the usual
    reason a large port exceeds `Maxarticlesize`.
    """
    if not images:
        raise ValueError("embed_images needs a non-empty image mapping")
    missing: list[str] = []
    static_names: set[str] = set()

    def lookup(name: str) -> str | None:
        base = pathlib.PurePosixPath(name).name
        data = images.get(base)
        if data is None:
            missing.append(base)
            return None
        return image_data_uri(base, data)

    def replace_src(match: re.Match[str]) -> str:
        base = pathlib.PurePosixPath(match.group(3)).name
        uri = lookup(match.group(3))
        if uri is None:
            return match.group(0)
        static_names.add(base)
        return f"{match.group(1)}{match.group(2)}{uri}{match.group(2)}"

    # Rewrite the dynamic expression first: `picsrcM.src = "../imagesT/p"+…`
    # otherwise the static-src pattern below would match its quoted prefix.
    dynamic_specs = DYNAMIC_IMAGE.findall(html)
    patched = html
    if dynamic_specs:
        patched = DYNAMIC_IMAGE.sub(
            lambda m: 'ANIMATION_IMAGES["' + m.group(1) + '" + ' + m.group(2) + ' + "' + m.group(3) + '"]',
            patched,
        )
        for prefix, _, suffix in dynamic_specs:
            if not any(name.startswith(prefix) and name.endswith(suffix) for name in images):
                missing.append(f"{prefix}*{suffix}")

    patched = IMAGE_SRC.sub(replace_src, patched)
    if missing:
        raise ValueError(
            "referenced images not found in the image directory: " + ", ".join(sorted(set(missing)))
        )

    if dynamic_specs:
        # The map carries only the dynamically loaded files that a static
        # `src` did not already inline — duplicating those bytes is the usual
        # reason a large port exceeds Maxarticlesize.
        mapping = {
            name: image_data_uri(name, data)
            for name, data in sorted(images.items())
            if name not in static_names
            and any(name.startswith(prefix) and name.endswith(suffix) for prefix, _, suffix in dynamic_specs)
        }
        prelude = (
            "<script>\nvar ANIMATION_IMAGES = "
            + json.dumps(mapping, ensure_ascii=True, separators=(",", ":"))
            + ";\n</script>\n"
        )
        if "</head>" not in patched:
            raise ValueError("no </head> to anchor the inlined-image map")
        patched = patched.replace("</head>", prelude + "</head>", 1)

    return patched, len(images)


def switch_mathjax_to_svg(html: str) -> str:
    """Load MathJax's SVG output instead of CHTML.

    The frame CSP is `font-src data:` only, so CHTML's web fonts never load
    (and log a CSP violation). SVG output carries the glyphs as paths. The
    config key `chtml:` is renamed to `svg:` so `displayAlign` still applies.
    """
    urls = html.count(MATHJAX_CHTML_URL)
    if urls != 1:
        raise ValueError(
            f"the MathJax CHTML bundle URL matched {urls} times, expected 1 — "
            "upstream changed; re-check the source file"
        )
    config = html.count("chtml: {")
    if config != 1:
        raise ValueError(
            f"the MathJax `chtml: {{` config key matched {config} times, expected 1 — "
            "upstream changed; re-check the source file"
        )
    return html.replace(MATHJAX_CHTML_URL, MATHJAX_SVG_URL, 1).replace("chtml: {", "svg: {", 1)


def ensure_document_language(html: str, lang: str = "en") -> str:
    """Declare the document language on the root element.

    The DoITPoMS files ship a bare `<html>`; every animation here is English
    prose, so the root element is labelled `lang="en"` (screen readers pick the
    right voice, and the wiki's animation pages all carry it). A root element
    that already declares a language is left alone.
    """
    found = HTML_TAG.findall(html)
    if len(found) != 1:
        raise ValueError(
            f"the root <html> element matched {len(found)} times, expected 1 — "
            "upstream markup changed; re-check the source file"
        )
    attrs = found[0]
    if re.search(r"\blang\s*=", attrs):
        return html
    return html.replace(f"<html{attrs}>", f'<html{attrs} lang="{lang}">', 1)


def apply_replacements(html: str, replacements: object) -> str:
    """Apply the declared literal substitutions, failing on upstream drift.

    Every `[old, new]` pair must match at least once; a pair that matches
    nothing means the upstream wording changed, so the port would silently
    keep the old notation.
    """
    patched = html
    for old, new in replacements:  # type: ignore[misc]
        if old not in patched:
            raise ValueError(
                f"text replacement {old!r} matched nothing — upstream changed; "
                "re-check the source file"
            )
        patched = patched.replace(old, new)
    return patched


def append_extra_script(html: str, script: str) -> str:
    """Insert a declared per-animation script just before `</body>`.

    Used sparingly, for a wiki-side addition the article needs (the
    brittle-fracture port marks σ on its graph). The script is self-contained
    and must fail loudly if the anchor moved.
    """
    if html.count("</body>") != 1:
        raise ValueError(
            f"the `</body>` anchor matched {html.count('</body>')} times, expected 1 — "
            "upstream markup changed; re-check the source file"
        )
    return html.replace("</body>", script + "\n</body>", 1)


def patch_document(
    html: str,
    spec: Mapping[str, object],
    source_url: str = SOURCE_URL,
    images: Mapping[str, bytes] | None = None,
) -> str:
    """Return the wiki-ready document. Raises ValueError if upstream changed."""
    patched, logos = OLD_LOGOS.subn(NEW_LOGOS, html)
    if logos != 1:
        raise ValueError(
            f"the DoITPoMS #cc logo block matched {logos} times, expected 1 — "
            "upstream markup changed; re-check the source file"
        )

    patched, _, _ = replace_control_images(patched, spec.get("controls"))
    patched = ensure_document_language(patched)

    if spec.get("mathjax_svg"):
        patched = switch_mathjax_to_svg(patched)
    if spec.get("replacements"):
        patched = apply_replacements(patched, spec["replacements"])
    if spec.get("extra_script"):
        patched = append_extra_script(patched, str(spec["extra_script"]))

    if images is not None:
        patched, embedded = embed_images(patched, images)
        if embedded == 0:
            raise ValueError("--images was given but the image directory is empty")

    head_tags = (
        f'<meta name="description" content="{spec["description"]}">\n'
        f'<meta name="animation-viewport" content="{spec["viewport"]}">\n'
    )
    for charset in ('<meta charset="utf-8" />', '<meta charset="utf-8">'):
        if charset in patched:
            patched = patched.replace(charset, charset + "\n" + head_tags, 1)
            break
    else:
        raise ValueError("no <meta charset> to anchor the head metadata")

    patched = re.sub(
        r"<title>.*?</title>",
        f"<title>{spec['title']}</title>",
        patched,
        count=1,
        flags=re.S,
    )
    if f"<title>{spec['title']}</title>" not in patched:
        raise ValueError("no <title> element to replace")

    if "<!DOCTYPE html>" not in patched:
        raise ValueError("not a complete HTML document (no <!DOCTYPE html>)")
    return patched.replace(
        "<!DOCTYPE html>",
        "<!DOCTYPE html>\n"
        + provenance(
            str(spec.get("tlp", DEFAULT_TLP)),
            str(spec.get("page", "Polymer Basics")),
            source_url,
            spec,
        ),
        1,
    )


def spec_for(name: str, args: argparse.Namespace) -> dict[str, object]:
    """Metadata for one file: the built-in spec, overridden by any CLI flag."""
    spec = dict(SPECS.get(name, {}))
    for key in ("viewport", "title", "description", "page", "source_url"):
        value = getattr(args, key, None)
        if value:
            spec[key] = value
    missing = [key for key in ("viewport", "title", "description") if not spec.get(key)]
    if missing:
        raise SystemExit(
            f"{name}: no built-in spec and no --{'/--'.join(missing)} given "
            f"(known files: {', '.join(SPECS)})"
        )
    if not re.fullmatch(r"\d{1,5}x\d{1,5}", str(spec["viewport"])):
        raise SystemExit(f"{name}: --viewport must look like 720x520")
    return spec


def load_images(directory: pathlib.Path) -> dict[str, bytes]:
    """Read every image file directly under `directory` into a name -> bytes map."""
    if not directory.is_dir():
        raise SystemExit(f"image directory not found: {directory}")
    images: dict[str, bytes] = {}
    for path in sorted(directory.iterdir()):
        if path.is_file() and path.suffix.lower() in IMAGE_MIME:
            images[path.name] = path.read_bytes()
    if not images:
        raise SystemExit(f"no image files in {directory}")
    return images


def main() -> int:
    parser = argparse.ArgumentParser(
        description="Prepare DoITPoMS HTML5 animations for the Animation: namespace."
    )
    parser.add_argument("--src", required=True, help="directory holding the downloaded HTML files")
    parser.add_argument("--out", default=None, help="output directory (default: <src>/port)")
    parser.add_argument("--title", default=None, help="override <title> / iframe title / caption")
    parser.add_argument("--description", default=None, help="override the <meta name=description>")
    parser.add_argument("--viewport", default=None, help="override the declared size, e.g. 720x520")
    parser.add_argument("--page", default=None, help="override the TLP page name in the header")
    parser.add_argument(
        "--images",
        default=None,
        help="directory of local images to inline (default: the SPECS entry's `images` dir under --src)",
    )
    parser.add_argument(
        "--source-url", default=None, help="override the TLP page URL recorded in the header"
    )
    args = parser.parse_args()

    src = pathlib.Path(args.src)
    out = pathlib.Path(args.out) if args.out else src / "port"
    files = sorted(src.glob("*.html"))
    if not files:
        print(f"no .html files in {src}", file=sys.stderr)
        return 1
    out.mkdir(parents=True, exist_ok=True)
    cli_images = pathlib.Path(args.images) if args.images else None

    failures = 0
    for path in files:
        try:
            spec = spec_for(path.name, args)
            if cli_images is not None:
                images = load_images(cli_images)
            elif spec.get("images"):
                images = load_images(src / str(spec["images"]))
            else:
                images = None
            patched = patch_document(
                path.read_text(encoding="utf-8"), spec, str(spec.get("source_url", SOURCE_URL)), images
            )
        except (ValueError, SystemExit) as exc:
            failures += 1
            print(f"FAIL {path.name}: {exc}", file=sys.stderr)
            continue
        dest = out / path.name
        dest.write_text(patched, encoding="utf-8")
        image_note = f", {len(images)} images inlined" if images else ""
        print(
            f"ok   {path.name} -> {dest} ({len(patched)} bytes, "
            f"viewport {spec['viewport']}, title {spec['title']!r}{image_note})"
        )

    if failures:
        print(f"\n{failures} file(s) failed", file=sys.stderr)
        return 1
    print(
        "\nNext: create each patched file as an Animation: page with content model "
        "'text', then embed it with {{#animation:Page}} — see Help:Contributing/animations."
    )
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
