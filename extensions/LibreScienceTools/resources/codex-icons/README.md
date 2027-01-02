# Codex icon set (vendored)

The complete `@wikimedia/codex-icons` package, vendored so future UI work can
reuse any icon without a network fetch at runtime.

| Path | Contents |
|------|----------|
| `images/<name>.svg` | Every SVG icon shipped by the package (20×20 viewBox) |
| `codex-icons.json` | The package's canonical `cdxIcon<Name>` → SVG path map |
| `LICENSE` | The package's MIT licence text |
| `UPSTREAM-README.md` | The package README, unmodified |

Source: <https://www.npmjs.com/package/@wikimedia/codex-icons> (pinned
version **2.9.0**, tarball
<https://registry.npmjs.org/@wikimedia/codex-icons/-/codex-icons-2.9.0.tgz>).

Licence: MIT — Copyright (c) 2011-2022 Wikimedia Design & OOUI team and other
contributors (see `LICENSE`).

## Using an icon

`resources/icons.css` is **generated** by `tools/build_icon_masks.py` from the
vendored `images/*.svg` files. It exposes for every manifest icon:

- a `:root` custom property `--wb-icon-<name>` holding the percent-encoded SVG
  data URI (usable by pseudo-element masks such as `pageactions.css`), and
- a `.wb-icon-<name>` CSS-mask class applying that variable (used by the
  section toolbar, media viewer, etc.).

A mask is painted with `background-color: currentColor`, so the glyph follows
the active Codex theme (Light/Dark) automatically — use a colour token on the
host element.

To add another icon, add an entry to the `ICONS` manifest in
`tools/build_icon_masks.py` (class suffix, SVG stem, optional RTL SVG stem,
flip-in-RTL flag) and run `python3 tools/build_icon_masks.py`;
`python3 tools/build_icon_masks.py --check` verifies the committed file is
current (CI runs it). Do not edit `icons.css` by hand. Never connect to a CDN
at runtime.
