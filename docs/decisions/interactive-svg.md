# ADR — Interactive SVG figures (`extensions/InteractiveSvg`)

Status: accepted (2026-12-20). Owner: ronzz.org.

## Context

The pre-release `Template:Interactive SVG` + `MediaWiki:InteractiveSvg.js`
gadget inlined an uploaded SVG whose `inkscape:label="hotspot-<key>"` /
`"bubble-<key>"` groups open info bubbles on hover, keyboard focus or tap.
It accepted only the file name: no width, alignment, caption, attribution
credit or action links, and the JS was a raw wiki page loaded by
`MediaWiki:Common.js` via `mw.loader.load` (an unversioned/unminified request
with a 38 KB DOMPurify copy inlined, no ResourceLoader cache, hardcoded English
warnings).

The request: make it behave like other images on the wiki — resize by `NNN px`,
position `center` / `left` / `right`, display a caption, "Open in new tab" /
"File page" actions and the file's automatic credit — and move the mechanism
out of the template/gadget pair into a proper house extension.

Why a template cannot finish the job: the standard credit line
(`author · licence · source`) comes from server-side lookup of the File's
sitelinked Wikibase item (`EmbeddableContent\Media\ImageCredit`), and the
existing `{{#image-facts:}}` parser function resolves only the current File:
page (or an explicit Q-id), not an arbitrary filename passed to a template.

## Decision

Build a small standalone house extension, `extensions/InteractiveSvg/`, and
retire the template + gadget:

1. **Parser function** `{{#interactive-svg:Name.svg|300px|center|Caption}}`
   (magic word `interactive-svg`). Arguments mimic `[[File:…]]`: positional,
   order-independent options — `NNN`/`NNNpx` width, `left|right|center|none`
   alignment (last wins; default **center**), the last other token is the
   caption (wikitext, parsed via `recursiveTagParse`). Width defaults to the
   current behaviour (natural SVG size capped at the content column); a width
   above `$wgInteractiveSvgMaxWidth` (4000) renders an error notice.
2. **Server-rendered markup**: a `.interactive-svg.isvg-align-<align>`
   container carrying `data-interactive-svg="File:Name.svg"`, `data-isvg-src`
   (the raw SVG URL, versioned via `MediaUrl::version` when EmbeddableContent
   is present so the module fetches the current revision) and (when given)
   `data-isvg-width` + `style="width: Npx;"`; the `.isvg-warning` no-JS note;
   a `.isvg-caption` row with the parsed caption, **Open full size** (raw SVG
   URL, versioned via `MediaUrl::version` when EmbeddableContent is present,
   `target="_blank" rel="nofollow noopener noreferrer"`) and **File page**,
   and the file's credit line (`ImageCredit::creditLineFor`, guarded by
   `class_exists`) — the `{{#animation:}}` caption shape.
3. **ResourceLoader module** `ext.interactiveSvg`: `resources/purify.min.js`
   (DOMPurify 3.5.1, Apache-2.0/MPL-2.0) followed by
   `resources/interactiveSvg.js`, which keeps the existing fetch → sanitise →
   wire logic and reads its runtime warnings from i18n. Styles move to
   `ext.interactiveSvg.styles` (`resources/interactiveSvg.css`, Codex theme
   tokens) instead of `MediaWiki:Common.css`.
4. **Parser/image cache dependency**: `ParserOutput::addImage()` on the file
   (re-upload purges embedding pages); the credit helper registers the image
   item as a dependency when a credit is rendered.
5. **No `<img>` fallback** (approved): without JS only the warning note is
   shown. No nested-code fallback.
6. **Retire the template/gadget**: remove `Template:Interactive SVG` and
   `MediaWiki:InteractiveSvg.js` (and their `wiki_pages/` manifest/state
   entries), drop the loader from `MediaWiki:Common.js` and the CSS block from
   `MediaWiki:Common.css`.

## Consequences

- Interactive SVG embeds get width/alignment/caption, animation-style actions
  and the standard credit line; editing the file's item re-renders the pages
  through the registered parser dependency.
- The extension is testable (pure `InteractiveSvgEmbed` unit tests + E2E) and
  delivered through ResourceLoader (versioned, cached).
- Config: `$wgInteractiveSvgMaxWidth` (4000). No DB/seed/config-map surface.
- Deploy: rsync + `wfLoadExtension( 'InteractiveSvg' )` + php-fpm restart +
  message-blob and parser-cache purge; one-time deletion of the old wiki pages
  on production (the wiki-pages sync tool never deletes automatically).
- No-JS readers see only the warning note (same as before).
- The SVG authoring contract is unchanged (`inkscape:label` hotspot-/bubble-
  pairs; svg-mcp `tour` tracks are stopped).

## Alternatives considered

- **Extend the template + site JS only** — width/alignment/caption are easy in
  wikitext, but the credit line still needs PHP; the JS stays a raw wiki page
  with no ResourceLoader/messages/tests. Rejected.
- **Add an `interactive` keyword to `[[File:X.svg|thumb|…]]`** — core's image
  parser does not expose unknown options to hooks (they become caption text),
  and it would collide with the SVG media handler. Rejected.
- **Add it to EmbeddableContent** — that extension already owns classic-page
  media UX, but a small standalone extension keeps the feature and its tests
  self-contained and follows the Animations/GeoGebra house pattern.

## Amendment — same-origin File: references (2026-12-21)

`safeUri(uri)` is now the single content-URI policy shared by `checkLinks`
(`href`/`xlink:href`/`src` on non-navigation elements) and `checkStyles`
(`url()`). It allows fragments, embedded raster data URIs, same-origin HTTP(S)
URLs (any path by default) and origins/prefixes in
`$wgInteractiveSvgAllowlist`. `$wgInteractiveSvgPathRestrictions` is an
optional path-prefix restriction (empty by default: LibreScience content is
trusted). `<image href="/wiki/Special:Redirect/file/Name.svg">` (or `/images/…`)
therefore renders another uploaded File: SVG inside the figure, and a bubble
nested in its hotspot stays open while the pointer is over the popup (the
extension's active key is cleared on hotspot `mouseleave`; nesting keeps the
pointer inside the hotspot subtree). Navigation `<a href>` keeps its separate
http(s) exception; `data:image/svg+xml` stays rejected. The svg-mcp companion
tools emit this contract automatically (`add_hotspot`, `add_bubble`,
`add_popup_tour`, `add_svg_embed`).

## Amendment — File: page internal embed code (2026-12-22)

The File: page's **Copy internal embed code** button always copied
`[[File:Name.svg]]`, which does not render an interactive figure (the
`interactiveSvg.js` module only mounts on `{{#interactive-svg:…}}`
containers). A figure is detected server-side as interactive when its SVG
source contains a start-tag `inkscape:label="hotspot-<key>"` marker — the
same minimum contract the client module enforces (`collectParts()` rejects a
figure with no labelled hotspot; a `bubble-*` alone is not enough).
`InteractiveSvgEmbed::hasInteractiveHotspots()` is the pure regex check
(comments stripped; literal `inkscape:label` matches what survives DOMPurify
+ `mount()`'s namespace restoration), and
`InteractiveSvgDetector::isInteractiveFile()` reads the local file.
`EmbeddableContent\Hooks` exports `wbFileIsInteractiveSvg` on File: pages;
`filepage.js` copies `{{#interactive-svg:Name.svg}}` (and an interactive
hint) when true, `[[File:Name.svg]]` otherwise. The `Special:Upload`
"Copy internal embed code" hand-off reuses the same snippet, so newly
uploaded interactive figures get the parser-function code too.
