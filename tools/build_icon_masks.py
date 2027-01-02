#!/usr/bin/env python3
"""Generate the Codex icon-mask stylesheet from the vendored SVG set.

``extensions/LibreScienceTools/resources/icons.css`` exposes the Codex icons
used by the house toolbars as ``currentColor`` CSS masks. The glyph markup is
the vendored ``@wikimedia/codex-icons`` SVG set (MIT, see
``resources/codex-icons/README.md``), so this generator turns each manifest
entry into:

* a ``--wb-icon-<name>`` custom property on ``:root`` carrying the
  percent-encoded SVG data URI (reusable by pseudo-element masks such as the
  core page-action icons in ``pageactions.css``), and
* a ``.wb-icon-<name>`` class that applies the mask to an element.

Icons whose Codex definition has ``shouldFlip`` get a ``transform:
scaleX(-1)`` rule under ``[dir="rtl"]``; icons with separate LTR/RTL SVGs
(``recentChanges``) get an RTL mask override instead.

Workflow
--------
1. Add an icon to ``ICONS`` (class suffix, vendored SVG stem, optional RTL
   SVG stem, flip-in-RTL flag).
2. Regenerate::

       python3 tools/build_icon_masks.py

3. Verify the committed file is current (CI runs this)::

       python3 tools/build_icon_masks.py --check
"""

from __future__ import annotations

import argparse
import re
import sys
from pathlib import Path
from urllib.parse import quote

REPO_ROOT = Path(__file__).resolve().parent.parent
ICONS_CSS = REPO_ROOT / "extensions" / "LibreScienceTools" / "resources" / "icons.css"
ICON_DIR = (
    REPO_ROOT / "extensions" / "LibreScienceTools" / "resources" / "codex-icons" / "images"
)

# (class suffix, vendored SVG stem, optional RTL SVG stem, flip in RTL)
ICONS = [
    ("edit", "edit", None, False),
    ("copy", "copy", None, True),
    ("add", "add", None, False),
    ("trash", "trash", None, False),
    ("history", "history", None, False),
    ("move", "move", None, False),
    ("lock", "lock", None, False),
    ("unlock", "unLock", None, False),
    ("link", "link", None, False),
    ("recentchanges", "recentChanges-ltr", "recentChanges-rtl", False),
    ("printer", "printer", None, False),
    ("info", "info", None, False),
    ("reference", "reference", None, True),
]

HEADER = """/*
 * Shared Codex icon masks (see resources/codex-icons/README.md).
 *
 * Every glyph is a CSS mask painted with the host's currentColor, so the icon
 * follows the active Codex theme (Vector 2022 Light/Dark). Host surfaces set
 * a Codex colour token (e.g. var(--color-progressive, #36c)); the masks
 * themselves carry no colour.
 *
 * GENERATED FILE — edit the manifest in tools/build_icon_masks.py (or the
 * vendored SVGs) and run: python3 tools/build_icon_masks.py
 * (`--check` verifies the committed file is current).
 */
"""

PATH_TAG = re.compile(r"<path\b[^>]*/>")


def svg_data_uri(stem: str) -> str:
    """Percent-encoded CSS `url()` for one vendored SVG icon."""
    source = ICON_DIR / f"{stem}.svg"
    if not source.is_file():
        raise SystemExit(f"build_icon_masks: missing vendored SVG {source}")
    raw = source.read_text(encoding="utf-8")
    paths = [re.sub(r"\s+", " ", tag).strip() for tag in PATH_TAG.findall(raw)]
    if not paths:
        raise SystemExit(f"build_icon_masks: no <path> elements in {source}")
    markup = "".join(paths)
    svg = (
        '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" '
        f'viewBox="0 0 20 20"> {markup} </svg>'
    )
    encoded = quote(svg, safe="-._~")
    return f'url( "data:image/svg+xml,{encoded}" )'


def render() -> str:
    variables = []
    classes = []
    rtl_classes = []
    flips = []
    for suffix, stem, rtl_stem, flip in ICONS:
        variables.append(f"\t--wb-icon-{suffix}: {svg_data_uri(stem)};")
        if rtl_stem:
            variables.append(f"\t--wb-icon-{suffix}-rtl: {svg_data_uri(rtl_stem)};")
        classes.append(
            f".wb-icon-{suffix} {{\n"
            f"\t-webkit-mask-image: var( --wb-icon-{suffix} );\n"
            f"\tmask-image: var( --wb-icon-{suffix} );\n"
            f"}}\n"
        )
        if rtl_stem:
            rtl_classes.append(
                f'[dir="rtl"] .wb-icon-{suffix} {{\n'
                f"\t-webkit-mask-image: var( --wb-icon-{suffix}-rtl );\n"
                f"\tmask-image: var( --wb-icon-{suffix}-rtl );\n"
                f"}}\n"
            )
        if flip:
            flips.append(f'[dir="rtl"] .wb-icon-{suffix}')

    parts = [
        HEADER,
        ":root {\n" + "\n".join(variables) + "\n}\n",
        """.wb-icon {
\tdisplay: inline-block;
\twidth: 1.25em;
\theight: 1.25em;
\tvertical-align: middle;
\tbackground-color: currentColor;
\t-webkit-mask-repeat: no-repeat;
\tmask-repeat: no-repeat;
\t-webkit-mask-position: center;
\tmask-position: center;
\t-webkit-mask-size: contain;
\tmask-size: contain;
}
""",
        "\n".join(classes),
    ]
    if rtl_classes:
        parts.append("\n".join(rtl_classes))
    if flips:
        parts.append(",\n".join(flips) + " {\n\ttransform: scaleX( -1 );\n}\n")
    return "\n".join(part.rstrip("\n") + "\n" for part in parts if part)


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument(
        "--check",
        action="store_true",
        help="verify the committed icons.css matches the generator output",
    )
    args = parser.parse_args()
    expected = render()
    current = ICONS_CSS.read_text(encoding="utf-8") if ICONS_CSS.is_file() else ""
    if args.check:
        if current != expected:
            print(
                "build_icon_masks: icons.css is out of date; "
                "run python3 tools/build_icon_masks.py",
                file=sys.stderr,
            )
            return 1
        print("icons.css is up to date")
        return 0
    ICONS_CSS.write_text(expected, encoding="utf-8")
    print(f"build_icon_masks: wrote {ICONS_CSS.relative_to(REPO_ROOT)}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
