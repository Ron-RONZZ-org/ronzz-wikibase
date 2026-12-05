# AGENTS.md — GeoGebra extension

## Summary

Standalone MediaWiki extension that renders **interactive GeoGebra
worksheets** (`[[File:name.ggb]]`) on classic wiki pages. A `.ggb` is a
renamed ZIP (containing `geogebra.xml`); the extension registers the
`application/geogebra` MIME + a media handler so `[[File:name.ggb|600px]]`
embeds an applet instead of a file link. Upload/versioning use the standard
`Special:Upload` + `File:` machinery.

A second surface, the **`<geogebra>` parser tag**, renders RAW GeoGebra
commands (one per line, no upload) through the same sandboxed player iframe —
see `../../docs/decisions/geogebra-inline-commands.md`.

The third surface is the **`GeoGebra:` namespace** (2022; `Geogebra:` alias;
content model `text`): a page holds reusable raw commands and
`{{#geogebra:Page}}` embeds it. The page commands are served by
`Special:GeoGebraCommands/<page>?rev=<id>` (text/plain, CORS for the player
origin) and fetched by the player, so the command set is not bounded by the
player URL. `command=` / `commands=` add per-embed extras and `view=` frames
the graphics view. See `../../docs/decisions/geogebra-namespace.md`.

Design rationale: `../../docs/decisions/geogebra.md`. App-bundle provenance +
licence: [`ASSETS.md`](ASSETS.md).

## How it works

1. **MIME** (`Hooks`): `MimeMagicInit` teaches the analyzer
   `application/geogebra` ↔ `ggb` and maps the MIME to media type `DRAWING`;
   `MimeMagicImproveFromExtension` rewrites the ZIP-detected `application/zip`
   back to `application/geogebra` for `.ggb` uploads. `$wgFileExtensions[] =
   'ggb'` + `$wgTrustedMediaFormats[] = 'application/geogebra'` are set in the
   instance config (extension.json cannot append to those arrays).
2. **Handler** (`GeoGebraHandler`, an `ImageHandler`): `canRender()` is always
   true (a `.ggb` has no intrinsic pixel size); `normaliseParams()` applies the
   configured default size / aspect ratio; `doTransform()` returns
   `GeoGebraOutput`; `parserTransformHook()` adds `ext.geogebra.styles`.
3. **Output** (`GeoGebraOutput`, a `MediaTransformOutput`): `toHtml()` emits a
   **sandboxed `<iframe>`** whose `src` is `$wgGeoGebraPlayerUrl` carrying the
   file URL + size + app. With no player URL configured it degrades to a plain
   file link.
4. **Player** (`resources/player/`, served from the cookie-less origin): loads
   the self-hosted app (`GeoGebra/deployggb.js`) and the file, building the
   applet with `disableJavaScript: true` + `useBrowserForJS: true` (Layer 1
   hardening).

   The app bundle must include `GeoGebra/HTML5/5.0/css/` — the applet loads
   its stylesheet bundles from that sibling directory. `install-geogebra.sh`
   extracts it and its idempotency check requires the css marker, so a
   pre-2026-09-24 web3d-only install self-heals (without the css the applet
   never renders — blank iframe).
5. **`<geogebra>` tag** (`Hooks::onParserFirstCallInit` + `renderGeoGebra`):
   takes raw GeoGebra commands (one per line) plus optional
   `width`/`height`/`app`/`view` attributes and emits the SAME sandboxed iframe
   with the commands in the `commands` query parameter. The player evaluates
   each line via `api.evalCommand()` in `appletOnLoad`. `GeoGebraEmbed::commandPlayerSrc`
   / `commandIframeAttributes` are the pure builders; `$wgGeoGebraEnableCommands`
   + `$wgGeoGebraCommandMaxLength` bound it.
6. **`{{#geogebra:Page}}`** (`Hooks::renderGeogebraPage`): reads the
   `GeoGebra:` page's `TextContent`, checks the command cap, builds
   `Special:GeoGebraCommands/<dbkey>?rev=<id>` and the player iframe with
   `commandsUrl`; `command=` (repeatable), `commands=` (newline block) and
   `view=` are parsed and passed through. `ParserOutput::addTemplate` makes an
   edit purge every embed. The parser function needs the `geogebra` magic
   word (`i18n/GeoGebra.i18n.magic.php`).
7. **`Special:GeoGebraCommands`** (`SpecialGeoGebraCommands`): serves the
   page commands as `text/plain`, only from `GeoGebra:`, with a revision that
   belongs to the page, a read check, CORS for the `$wgGeoGebraPlayerUrl`
   origin, `Cache-Control` immutable only for pinned anonymous reads, and
   `X-Robots-Tag: noindex`. `ArticleViewHeader` renders the applet on the
   page itself; `resources/page.js` adds "Copy embed code" and "Open
   commands". `MovePageIsValidMove` keeps the namespace closed.

## Constraints and Invariants

- **Never commit the GeoGebra app bundle** — it is non-commercial-licensed and
  installed per environment by `tools/install-geogebra.sh` (gitignored). See
  `ASSETS.md`.
- **The player origin must differ from the wiki origin.** The iframe sandbox
  includes `allow-same-origin`, which is only a sandbox across origins; on a
  same-origin iframe it would be no isolation at all.
- **The wiki must serve `.ggb` with CORS for the player origin** — the applet
  fetches the file cross-origin. Production: an nginx rule; CI: the
  `Enable CORS for .ggb` step.
- **Layer 1 hardening is not optional** — `disableJavaScript: true` +
  `useBrowserForJS: true` must stay in the applet config.
- i18n ships en/fr/eo (+ qqq).
- No DB, seed, manifest or config-map surface — a deploy is an rsync + the
  install script + `wfLoadExtension` + a php-fpm restart/cache purge.

## Input/Output Expectations

- **Input**: an uploaded `.ggb`; `[[File:…]]` options (width/height);
  `<geogebra>` raw commands + `width`/`height`/`app`/`view` attributes;
  `{{#geogebra:Page|width=|height=|app=|view=|command=|commands=}}`.
- **Output**: a sandboxed player `<iframe>` (HTML); the `GeoGebra:` page view
  and its `Special:GeoGebraCommands` text/plain source.
- **Unit-test surface**: `tests/Unit/GeoGebraEmbedTest.php` covers the pure
  `GeoGebraEmbed` builders (file + command modes). The MW-bound paths (MIME
  hooks, handler, the `<geogebra>` tag, rendered iframe) are covered by
  `tests/e2e/run_geogebra_e2e.py` (dev-stack CI + live) and the browser
  render by `tests/e2e/run_geogebra_ux_e2e.mjs`.

## Documentation Reference

- `../../docs/decisions/geogebra.md` — the design decision + security model
- `../../docs/decisions/geogebra-inline-commands.md` — the `<geogebra>` tag
- `../../docs/decisions/geogebra-namespace.md` — the `GeoGebra:` namespace,
  `{{#geogebra:}}`, the source endpoint and the player `commandsUrl` mode
- `ASSETS.md` — the app-bundle provenance/licence
- On-wiki: `Help:Contributing/richMediaContent`
- `RonzzIT:Deployment/Wikibase` + `RonzzIT:Runbook/Wikibase` — instance ops

## Domain-Specific Rules for Agents

- Do not add a server-side rasterizer (headless browser) — rendering is
  client-side by design; the `.ggb`'s embedded `geogebra_thumbnail.png`
  extraction is the documented follow-up for a File-page preview.
- Keep the player origin a **separate origin** — never "simplify" it to a
  same-origin iframe or an inline applet (that removes the sandbox).
- Update `tools/install-geogebra.sh` (version + three sha256 values) and
  `ASSETS.md` together when bumping the bundle.

## 2026-12: title toolbar, full tab, edit preview

- The `GeoGebra:` page toolbar is server-rendered next to the applet and
  moved inline into `#firstHeading` by `resources/page.js` (no-JS readers
  keep it below the applet).
- **Open in new tab** opens the player with `full=1`; `resources/player/
  player.js` sizes the applet to the viewport and follows resizes
  (`api.setSize`).
- `EditPageGetPreviewContent` replaces a `GeoGebra:` preview with the
  `<geogebra>` tag, so "Show preview" renders the worksheet instead of the
  raw command source.
