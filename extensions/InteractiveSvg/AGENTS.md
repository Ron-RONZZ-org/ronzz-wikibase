# AGENTS.md — InteractiveSvg extension

## Purpose

`extensions/InteractiveSvg` inlines an uploaded SVG figure with **numbered
hotspots that open info bubbles** on hover, keyboard focus or tap. One
parser function, `{{#interactive-svg:Name.svg|300px|center|Caption}}`,
replaces the pre-release `Template:Interactive SVG` + `MediaWiki:InteractiveSvg.js`
gadget (deleted at cut-over).

## How it works

- `Hooks::onParserFirstCallInit` registers the `interactive-svg` parser
  function (magic word id `interactivesvg`; `i18n/InteractiveSvg.i18n.magic.php`).
- `InteractiveSvgEmbed::parseArgs` (pure, unit-tested) parses the positional
  options like `[[File:…]]`: a `NNN` / `NNNpx` token is the width (last wins),
  `left|right|center|none` is the alignment (last wins, default **center**),
  and the last other token is the caption (wikitext).
- `Hooks::renderInteractiveSvg` resolves the `File:` title, requires an
  existing `image/svg+xml` file, registers the file as a parser/image
  dependency (`ParserOutput::addImage`), parses the caption with
  `recursiveTagParse`, and renders:
  - the container `.interactive-svg.isvg-align-<align>` with
    `data-interactive-svg="File:Name.svg"` and `data-isvg-src` (the raw SVG
    URL, versioned with `?_=<timestamp>` via `MediaUrl::version` when
    EmbeddableContent is present), plus `data-isvg-width` +
    `style="width: Npx;"` when a width is given;
  - the `.isvg-warning` no-JS note (hidden once the module mounts);
  - the `.isvg-caption` row: caption text, **Open full size** (raw SVG URL,
    new tab, `rel="nofollow noopener noreferrer"`) + **File page**, and the
    file's automatic credit line via `EmbeddableContent\Media\ImageCredit::creditLineFor`
    (guarded by `class_exists`, as Animations does for its credit).
- The `ext.interactiveSvg` ResourceLoader module loads `resources/purify.min.js`
  (DOMPurify 3.5.1, Apache-2.0/MPL-2.0) then `resources/interactiveSvg.js`:
  it fetches the SVG from `data-isvg-src` (falling back to the versioned caption
  link, then `Special:Redirect/file/…` for old containers) — never the
  unversioned `/images/…` URL, which is `immutable` for two weeks and stays
  stale after a re-upload — sanitises it (SVG + SVG
  filters profile; forbids script/foreignObject/iframe/embed/object), checks
  styles/links, stops svg-mcp `tour` motion tracks, and wires the
  `inkscape:label="hotspot-<key>"` / `"bubble-<key>"` groups.
- The server-side styles live in `resources/interactiveSvg.css`
  (`ext.interactiveSvg.styles`), using Codex theme tokens (audited by
  `tests/Unit/ThemeTokensTest.php`).
- **Detection** — `InteractiveSvgEmbed::hasInteractiveHotspots( string $svg )`
  (pure, unit-tested) reports whether raw SVG markup carries a start-tag
  `inkscape:label="hotspot-<key>"` attribute (comments stripped first; the
  literal `inkscape:` prefix is deliberate because `mount()` restores the
  namespace declaration after DOMPurify). `InteractiveSvgDetector::isInteractiveFile(
  File $file )` reads the local file for an `image/svg+xml` File and is used
  by `EmbeddableContent\Hooks` to export `wbFileIsInteractiveSvg` on File:
  pages; `filepage.js` then copies `{{#interactive-svg:Name.svg}}` (and an
  interactive-specific hint) instead of `[[File:Name.svg]]`. Read/resolve
  failures are logged as warnings and treated as non-interactive.

## Constraints and Invariants

- **Never inline an unsanitised SVG.** The DOMPurify config, `safeUri`,
  `checkStyles` and `checkLinks` in `resources/interactiveSvg.js` are the
  XSS/egress boundary — keep them when touching the module.
- **No JS, no figure.** There is no `<img>` fallback (approved decision): the
  warning note is all a no-JS reader sees.
- **Only `image/svg+xml` files embed.** Non-SVG or missing files render an
  escaped `span.error.isvg-embed-error`, never a broken container.
- Width is bounded by `$wgInteractiveSvgMaxWidth` (default 4000); a larger
  value renders an error notice.
- The SVG contract is external: `inkscape:label="hotspot-<key>"` and
  `inkscape:label="bubble-<key>"` (the bubble has base `opacity:0`; the
  module adds the `opacity:1 !important` rule for the active key).
  A bubble may be nested inside its hotspot group; the module's
  `mouseenter`/`mouseleave` stays active while the pointer is over the bubble,
  and figure-authored CSS can include `:hover`/active-key pointer-events rules.
- **URL policy (`safeUri`)**: fragments and embedded raster data URIs are
  always allowed; HTTP(S) same-origin content URLs are allowed automatically
  (any path by default), and `$wgInteractiveSvgAllowlist` adds safe origins or
  URL prefixes (same-origin or cross-origin). Optional
  `$wgInteractiveSvgPathRestrictions` limits resolved path prefixes (empty by
  default: LibreScience content is trusted). Both configs are exported as
  `wgInteractiveSvgAllowlist` / `wgInteractiveSvgPathRestrictions`; the same
  `safeUri` is used for `href`/`xlink:href`/`src` and CSS `url()` (`@import`
  stays banned, `data:image/svg+xml` stays rejected). Navigation `<a href>`
  keeps its http(s) exception.
- i18n in en/fr/eo (+ qqq); messages use escaped output only.

## Tests

- `tests/Unit/InteractiveSvgEmbedTest.php` — pure argument parsing
  (width/align/caption, last-wins, defaults, size bounds), markup
  building/escaping, and `hasInteractiveHotspots()` (quotes, multiline tags,
  undeclared prefix, bubble-only/bare/commented/CDATA/text negatives).
- `tests/e2e/run_interactivesvg_e2e.py` — uploads an interactive SVG fixture
  and a plain SVG, creates a scratch page with a captioned `123px|left` embed
  and a default centered embed, asserts the container/caption/actions/credit
  row markup, the ResourceLoader modules, the error paths and the max-width
  boundary, checks `Special:Redirect/file` serves the raw SVG, and verifies
  the File: page `wbFileIsInteractiveSvg` flag (true vs false) + filepage
  module snippet; self-cleaning.

## Deployment

`wfLoadExtension( 'InteractiveSvg' );` in `LocalSettings.php` (and
`dev/config/Extensions.php` for CI parity). No DB/seed/config-map change;
deploy = extension rsync + `wfLoadExtension` + php-fpm restart + message-blob
and parser-cache purge. The cut-over that removes the old wiki-page gadget is
one-time: delete `Template:Interactive SVG` and `MediaWiki:InteractiveSvg.js`
on the wiki (the sync tool never deletes automatically), and remove the
`.interactive-svg`/loader blocks from `MediaWiki:Common.css`/`Common.js`
(tracked in `wiki_pages/`).
