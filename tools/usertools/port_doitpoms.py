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
2. the `.dbutton` control sprites (`/images/{previous,next,restart,start,
   reset}.png`, same problem — without this the "next" arrow renders invisible
   and the page logs a CSP error) become inline SVG data URIs. Each file's
   expected control set is declared in SPECS (or defaults to next/restart/
   reset) and a mismatch fails loudly;
3. local images the document references (`../imagesT/*.jpg`) become data URIs,
   because the frame CSP is `img-src data:` only. Static `src` attributes are
   replaced directly; a dynamic expression such as
   `picsrcM.src = "../imagesT/p"+imgNum+".jpg"` is pointed at a generated
   `ANIMATION_IMAGES` map. This is the one place the JavaScript is edited;
4. `<meta name="animation-viewport">` and `<meta name="description">` are added,
   so the embed needs no size arguments and gets a proper caption;
5. a provenance comment (TLP page + source URL + licence + the changes) is
   prepended.

The SVG and the rest of the JavaScript are left byte-for-byte upstream.

Usage::

    # 1. download the animation's HTML file(s) from the TLP page's HTML5/ dir
    mkdir -p ~/tmp/polymerbasics && cd ~/tmp/polymerbasics
    curl -O https://www.doitpoms.ac.uk/tlplib/polymerbasics/HTML5/newman4.html
    #    and, when the animation uses images, the imagesT/ directory too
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
"Shape, size & structure I") and 2026-11-30 (page "Polymer identification")
are in SPECS; pass --title/--description/--viewport for any other file.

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
}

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

#: `src="../imagesT/name.ext"` in the markup (single or double quotes).
IMAGE_SRC = re.compile(r'(\bsrc\s*=\s*)(["\'])(\.\./imagesT/[^"\']+)\2')

#: `picsrcM.src = "../imagesT/p"+imgNum+".jpg"` in the script.
DYNAMIC_IMAGE = re.compile(
    r'"\.\./imagesT/([^"]*)"\s*\+\s*([A-Za-z_$][\w$]*)\s*\+\s*"([^"]*)"'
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
    "previous": ("\u25c0 Previous", 115),
    "next": ("Next \u25b6", 75),
    "restart": ("\u21ba Restart", 98),
    "start": ("Start \u25b6", 76),
    "reset": ("Reset", 84),
}


def provenance(page: str, source_url: str) -> str:
    """The attribution comment prepended to a ported document."""
    return (
        "<!--\n"
        "  Ported from the DoITPoMS Teaching and Learning Package 'Polymer Basics',\n"
        f"  page '{page}' (University of Cambridge, Department of\n"
        "  Materials Science & Metallurgy):\n"
        f"    {source_url}\n"
        "  Licensed CC BY-NC-SA 4.0 -- the same licence as this wiki. Changes made\n"
        "  for the wiki port: the two external logo images became text (relative\n"
        "  paths that do not exist here, and the frame CSP allows no external\n"
        "  images); the control-button CSS sprites became inline SVG data URIs;\n"
        "  local images became data URIs (the frame CSP is img-src data: only;\n"
        "  a dynamic image load points at the generated ANIMATION_IMAGES map); and\n"
        "  the size/description metadata below was added. The SVG and the rest of\n"
        "  the JavaScript are unmodified.\n"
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

    The frame CSP is `img-src data:` only, so a relative `../imagesT/…` path
    never loads. Static `src` attributes are replaced; a dynamic expression
    such as `"../imagesT/p"+imgNum+".jpg"` is rewritten to read the generated
    `ANIMATION_IMAGES` map. `images` maps a bare filename to its bytes.
    """
    if not images:
        raise ValueError("embed_images needs a non-empty image mapping")
    missing: list[str] = []

    def lookup(name: str) -> str | None:
        base = pathlib.PurePosixPath(name).name
        data = images.get(base)
        if data is None:
            missing.append(base)
            return None
        return image_data_uri(base, data)

    def replace_src(match: re.Match[str]) -> str:
        uri = lookup(match.group(3))
        if uri is None:
            return match.group(0)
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
        # The map carries only the dynamically loaded files; statically
        # referenced images are already inlined in their `src` attribute.
        mapping = {
            name: image_data_uri(name, data)
            for name, data in sorted(images.items())
            if any(name.startswith(prefix) and name.endswith(suffix) for prefix, _, suffix in dynamic_specs)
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
        "<!DOCTYPE html>\n" + provenance(str(spec.get("page", "Polymer Basics")), source_url),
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
