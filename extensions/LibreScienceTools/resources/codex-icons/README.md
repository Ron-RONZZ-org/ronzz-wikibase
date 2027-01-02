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

`resources/icons.css` exposes CSS-mask classes (`.wb-icon-edit`, `.wb-icon-copy`,
…) generated from the vendored SVG paths. A mask is painted with
`background-color: currentColor`, so the glyph follows the active Codex theme
(Light/Dark) automatically — use a colour token on the host element.

To add another icon, copy its `d` path from `images/<name>.svg` (or
`codex-icons.json`) into a new `.wb-icon-<name>` rule in `icons.css`, encoding
the SVG as a `data:image/svg+xml,…` mask-image (both `-webkit-mask-image` and
`mask-image`). Never connect to a CDN at runtime.
