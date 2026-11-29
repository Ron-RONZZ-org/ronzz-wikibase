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
2. the `.dbutton` control sprites (`/images/{next,restart,reset}.png`, same
   problem — without this the "next" arrow renders invisible and the page logs
   a CSP error) become inline SVG data URIs;
3. `<meta name="animation-viewport">` and `<meta name="description">` are added,
   so the embed needs no size arguments and gets a proper caption;
4. a provenance comment (source URL + licence + the changes) is prepended.

The SVG and the JavaScript are left byte-for-byte upstream.

Usage::

    # 1. download the animation's HTML file(s) from the TLP page's HTML5/ dir
    mkdir -p ~/tmp/polymerbasics && cd ~/tmp/polymerbasics
    curl -O https://www.doitpoms.ac.uk/tlplib/polymerbasics/HTML5/newman4.html

    # 2. patch it
    python3 tools/usertools/port_doitpoms.py \\
        --src ~/tmp/polymerbasics --out ~/tmp/polymerbasics/port

    # 3. create the page with the patched file's contents, content model "text"
    #    (Special:Import, the API's action=edit&contentmodel=text, or an MCP
    #    create-page call), then embed it:
    #      {{#animation:PolymerBasics/Butane Newman projection}}

The two animations ported on 2026-11-29 (the TLP "Polymer Basics", page
"Shape, size & structure I") are in SPECS; pass --title/--description/
--viewport for any other file.

Requires the standard library only. The pure transform is covered by
tools/tests/test_port_doitpoms.py.

License: GPL-2.0-or-later
"""

from __future__ import annotations

import argparse
import base64
import pathlib
import re
import sys

SOURCE_URL = "https://www.doitpoms.ac.uk/tlplib/polymerbasics/flexibility.php"

#: Upstream files already ported, with the metadata their pages carry.
SPECS: dict[str, dict[str, str]] = {
    "newman4.html": {
        "viewport": "720x520",
        "title": "Butane Newman projection",
        "description": (
            "Drag the molecule to change the torsion angle of butane and watch "
            "the potential-energy curve."
        ),
    },
    "3D_PE_3.html": {
        "viewport": "680x420",
        "title": "Polyethene chain conformation",
        "description": (
            "Build a poly(ethene) chain and choose trans, gauche+ or gauche- "
            "for each C-C backbone bond."
        ),
    },
}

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
    "next": ("Next \u25b6", 75),
    "restart": ("\u21ba Restart", 98),
    "reset": ("Reset", 84),
}

PROVENANCE = (
    "<!--\n"
    "  Ported from the DoITPoMS Teaching and Learning Package 'Polymer Basics',\n"
    "  page 'Shape, size & structure I' (University of Cambridge, Department of\n"
    "  Materials Science & Metallurgy):\n"
    "    {url}\n"
    "  Licensed CC BY-NC-SA 4.0 -- the same licence as this wiki. Changes made\n"
    "  for the wiki port: the two external logo images became text (relative\n"
    "  paths that do not exist here, and the frame CSP allows no external\n"
    "  images); the control-button CSS sprites became inline SVG data URIs; and\n"
    "  the size/description metadata below was added. The SVG and JavaScript are\n"
    "  unmodified.\n"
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


def replace_control_images(html: str) -> tuple[str, int]:
    """Point the `.dbutton` sprites at inline data URIs; returns (html, count).

    The rules look like::

        #next, #next3, #next4, #next5, #next6 {
            width: 75px;
            background-image:  url("../../../images/next.png");
        }

    so the selector line carries the kind and the next `background-image:`
    line inside that rule is replaced.
    """
    out: list[str] = []
    kind: str | None = None
    replaced = 0
    for line in html.splitlines(keepends=True):
        stripped = line.strip()
        for name in CONTROL_IMAGES:
            if stripped.startswith("#" + name):
                kind = name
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
    return "".join(out), replaced


def patch_document(html: str, spec: dict[str, str], source_url: str = SOURCE_URL) -> str:
    """Return the wiki-ready document. Raises ValueError if upstream changed."""
    patched, logos = OLD_LOGOS.subn(NEW_LOGOS, html)
    if logos != 1:
        raise ValueError(
            f"the DoITPoMS #cc logo block matched {logos} times, expected 1 — "
            "upstream markup changed; re-check the source file"
        )

    patched, controls = replace_control_images(patched)
    if controls != len(CONTROL_IMAGES):
        raise ValueError(
            f"replaced {controls} control-button images, expected {len(CONTROL_IMAGES)} — "
            "upstream CSS changed; re-check the source file"
        )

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
        "<!DOCTYPE html>", "<!DOCTYPE html>\n" + PROVENANCE.format(url=source_url), 1
    )


def spec_for(name: str, args: argparse.Namespace) -> dict[str, str]:
    """Metadata for one file: the built-in spec, overridden by any CLI flag."""
    spec = dict(SPECS.get(name, {}))
    for key in ("viewport", "title", "description"):
        value = getattr(args, key, None)
        if value:
            spec[key] = value
    missing = [key for key in ("viewport", "title", "description") if not spec.get(key)]
    if missing:
        raise SystemExit(
            f"{name}: no built-in spec and no --{'/--'.join(missing)} given "
            f"(known files: {', '.join(SPECS)})"
        )
    if not re.fullmatch(r"\d{1,5}x\d{1,5}", spec["viewport"]):
        raise SystemExit(f"{name}: --viewport must look like 720x520")
    return spec


def main() -> int:
    parser = argparse.ArgumentParser(
        description="Prepare DoITPoMS HTML5 animations for the Animation: namespace."
    )
    parser.add_argument("--src", required=True, help="directory holding the downloaded HTML files")
    parser.add_argument("--out", default=None, help="output directory (default: <src>/port)")
    parser.add_argument("--title", default=None, help="override <title> / iframe title / caption")
    parser.add_argument("--description", default=None, help="override the <meta name=description>")
    parser.add_argument("--viewport", default=None, help="override the declared size, e.g. 720x520")
    parser.add_argument(
        "--source-url", default=SOURCE_URL, help="TLP page the files come from (recorded in the header)"
    )
    args = parser.parse_args()

    src = pathlib.Path(args.src)
    out = pathlib.Path(args.out) if args.out else src / "port"
    files = sorted(src.glob("*.html"))
    if not files:
        print(f"no .html files in {src}", file=sys.stderr)
        return 1
    out.mkdir(parents=True, exist_ok=True)

    failures = 0
    for path in files:
        try:
            spec = spec_for(path.name, args)
            patched = patch_document(path.read_text(encoding="utf-8"), spec, args.source_url)
        except ValueError as exc:
            failures += 1
            print(f"FAIL {path.name}: {exc}", file=sys.stderr)
            continue
        dest = out / path.name
        dest.write_text(patched, encoding="utf-8")
        print(
            f"ok   {path.name} -> {dest} ({len(patched)} bytes, "
            f"viewport {spec['viewport']}, title {spec['title']!r})"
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
