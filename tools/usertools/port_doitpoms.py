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
   start,reset}.png`, same problem — without this the "next" arrow renders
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
   so the embed needs no size arguments and gets a proper caption;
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
2026-12-01 (page "Synthesis") and the two "Brittle Fracture" animations of
page "When do atomic bonds break?" are in SPECS; pass --title/--description/
--viewport for any other file.

Requires the standard library only. The pure transform is covered by
tools/tests/test_port_doitpoms.py.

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
