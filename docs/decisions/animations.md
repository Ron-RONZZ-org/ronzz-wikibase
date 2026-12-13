# Decision: JS/SVG animations as content (`{{#animation:}}` + sandboxed frame)

- **Status**: Accepted (Nov 2026)
- **Scope**: `wikibase.ronzz.org` — `Animation:` namespace (2020/2021),
  `extensions/Animations`, `LocalSettings.php` / `dev/config/Extensions.php`
- **Decider**: Rongzhou (`ron@ronzz.org`)

## Context

A growing set of teaching pages need **interactive JS/SVG animations** (the
DoITPoMS polymer-basics animations are the motivating case; DoITPoMS content is
CC BY-NC-SA 4.0, the same licence as this wiki, so its files can be ported
verbatim with attribution).

The requirement was structural, not one-off: **adding an animation must not
require a code change or a deploy.** Functionally an animation is content.

MediaWiki's sanitiser strips `<script>` from wikitext, and the instance runs no
RawHtml/Widgets. The available channels are therefore:

| Channel | Per-animation work | Trust model |
|---|---|---|
| `MediaWiki:Common.js` / Gadgets | new code each time | code; site-wide; needs `editsitejs` |
| Extension:Widgets (upstream) | new `Widget:` page | content, but the author can XSS every reader's session |
| **a content namespace served into a sandboxed iframe** | new page | content, author **unprivileged** |

Extension:Widgets was rejected on the trust model: widgets render **inline**,
so animation JS would run with the reader's session and could read gated
`RonzzIT:` pages or act as the reader. That is acceptable only if every
animation author is trusted with full wiki XSS — which contradicts treating
animations as content.

## Decision

1. **An animation is a page** in the `Animation:` namespace (NS 2020, talk
   2021), content model `text`, so the wikitext parser never touches its
   `<script>`/`<style>`. Ported HTML files paste in verbatim.
2. **`{{#animation:Page|width=|height=}}`** embeds it as
   `iframe.animation-frame` + a caption, served by
   `Special:AnimationFrame/<page>?rev=<id>`.
3. **Isolation is the sandbox**: `sandbox="allow-scripts"`, never
   `allow-same-origin`. The frame gets an opaque origin — no cookies, no parent
   DOM, no credential-bearing requests, no form submission, no top navigation.
   The frame document adds a CSP that closes the remaining exfiltration paths
   (`connect-src`/`form-action`/`base-uri` `'none'`, `default-src 'none'`,
   `frame-ancestors <wiki origin>`) while allowing inline scripts.
4. **`'unsafe-eval'` is allowed** inside the frame. The author already owns the
   whole document; eval is not a privilege boundary there. Blocking it would
   only break ordinary graphing libraries and the legacy animation code.
5. **`'self'` is never used** in the CSP: a sandboxed document's origin is
   opaque, so the wiki and CDN origins are listed explicitly.
6. **Size is declared once**: `<meta name="animation-viewport" content="720x520">`
   in the page; `width=`/`height=` override per embed; then the instance
   defaults. Embeds normally need no arguments.
7. **Libraries are content too**: `Animation:Lib/<name>.js` is served as
   `text/javascript`, so an animation can load a library from the wiki's own
   origin offline. External CDN origins are allowlisted via
   `$wgAnimationScriptSources` — see the exception below.
8. **Cache invalidation**: the revision is pinned into the `src` and registered
   with `ParserOutput::addTemplate()`, so editing or creating an animation
   purges every embedding article. A `?rev=` pin belonging to another page is
   404.
9. **No namespace protection** (revised 2026-11-29). The sandbox, not a
   right, caps an author's blast radius, so editing an animation needs the same
   `edit`/`createpage` as any page. A custom `editanim` right was tried first
   and removed: a bot password's rights are its user's groups **intersected
   with its grant list**, and a custom right belongs to no grant, so the gate
   silently locked LLM agents (`SeedBot@MCP`) out of the one thing this
   framework exists to let them do. Registration is closed, so every editor —
   human or agent — is vetted, and the frame stays sandboxed either way.
10. **Indexing is off** (`X-Robots-Tag: noindex`). `robots.txt` already
    disallows `/wiki/Special/`; a frame document is a document, not article
    prose, and the embedding article carries the text that ranks.

### Page view, toolbar and sizing (2026-12)

1. **The `Animation:` page shows the animation, not its source.** The
   `ArticleViewHeader` hook renders the document in the same
   `sandbox="allow-scripts"` frame the embeds use and suppresses the raw-text
   `<pre>` (`$outputDone = true`). The source is still reachable through
   **Edit** and `action=raw`. Only a complete HTML document is treated this
   way (`AnimationDocument::looksLikeHtml`); `.js` libraries and plain docs
   pages keep the raw view.
2. **The page toolbar** offers "Copy internal embed code"
   (`{{#animation:Page}}`) and "Download source" (the raw document, named
   from the page db key). There is **no external-embed flavour**: the frame
   CSP's `frame-ancestors` lists the wiki origin only, so a third-party page
   cannot frame the document. Relaxing that is a deliberate, security-relevant
   CSP change, not a client-side option.
3. **Embeds never upscale past the native width.** The embed container is
   capped at the resolved animation width and centred
   (`AnimationEmbed::containerStyle`), so a wide content column no longer
   stretches the fixed-size document into a mostly-empty frame. The iframe's
   decorative 1px border was removed; the documents carry their own chrome.
4. The generic `EmbeddableContent` article chrome (the "Add section" action,
   per-section controls, the PDF/HTML/wikitext Download menu) is **not**
   applied to `NS_ANIMATION` (`EmbeddableContent\Hooks::isClassicArticleTitle`
   and `wirePrintModule` exclude it) — the Animations extension owns the page
   view and toolbar.

Deploy: extension rsync + php-fpm restart + message/objectcache purge (new
toolbar messages) + parser-cache purge (the embed container markup changed).

### Policy exception: CDN origins for animation libraries

The instance's rule is *never a runtime CDN* (`$wgSmjUseCdn = false` for
MathJax, local Pyodide/GeoGebra assets). Animation libraries are the explicit
exception: some are large, and the CDN's global mirrors are faster than this
single EU origin and offload bandwidth for free. The exception is scoped to the
**animation frame only** — `$wgAnimationScriptSources` / `$wgAnimationStyleSources`
add script/style origins inside the iframe, nothing else on the wiki may load
from a CDN. The frame's CSP still keeps `connect-src 'none'`, so an allowlisted
CDN can serve code but no data can be posted out.

### Semantic item, credits and provenance (2026-12)

Each complete-HTML `Animation:` page now gets a sitelinked item
(`<leaf title> (Animation)`, `instance of animation`) holding the authorship
facts (author entities or free text, source/source URL, year, licence,
additional licence information, topic). `action=addanimation` and the MCP
`animation-create`/`animation-update` tools create/update the page and the item
together; `Special:UpdateAnimationInfo` edits the facts with the page-open
snapshot diff; a banner names a missing author or licence. The embed caption
and page view carry the `author · licence · source` credit, and `action=raw`
gets a generated provenance comment after the doctype (never before it — that
would trigger quirks mode). See `docs/decisions/animation-entities.md`.

## Consequences

- New animations are page edits (history, diffs, watchlists, protection,
  rollback, subpages all work).
- Ported third-party files must keep their attribution and licence notice on the
  page; the wiki's CC BY-NC-SA 4.0 satisfies BY-NC-SA's share-alike.
- The frame document is not indexed and not searchable; the `Animation:`
  namespace is not a content namespace.
- A future need for gated animations would require re-thinking the public
  caching rule (`private, no-store` is already the fallback when an anonymous
  reader cannot read the page).
- Anyone who can edit a page can author an animation. The residual risk is
  bounded by the sandbox plus the frame CSP (no cookies, no DOM access, no
  network egress, no forms, no top navigation); the abuse cases are content
  defacement and a fake UI inside the frame, which the CSP's `form-action
  'none'` and `connect-src 'none'` make harmless.
- If the gate is ever wanted again, the sanctioned form is a **custom grant**
  (`$wgGrantPermissions['editanimation']` including `editanim`), not a bare
  custom right — otherwise every bot password loses the right by design.

### Title toolbar, open-in-new-tab and edit preview (2026-12)

1. **The page toolbar is inline in the title bar.** `resources/page.js`
   appends the action row to `#firstHeading` (fallback: below the title) —
   the File:/classic content-page placement, not a block below the article.
2. **Open in new tab** links to the same `full=1` view the embed caption's
   "Open full size" uses (`Hooks` sets `wbAnimationOpenUrl`).
3. **Show preview renders the animation.** `EditPageGetPreviewContent`
   replaces the `text` preview with the internal `<animation-preview>` tag;
   the tag renders the unsaved document in a sandboxed `srcdoc` iframe with
   the frame CSP injected as a `<meta>` (`AnimationDocument::withCspMeta`,
   `AnimationCsp::forConfigValues`, shared with Special:AnimationFrame). The
   marker renders an error outside a preview request.

Deploy: extension rsync + php-fpm restart + message/objectcache purge.

### Centring the full-size view and the downloaded source (2026-12)

The "Open full size" tab and the downloaded source showed the document at the
top-left of a large window (some documents fill the width; the fixed-size
ports sit in a ~720 px box at the top). `Special:AnimationFrame` injects
`AnimationDocument::withCenteringStyle` when the link carries `full=1`, and
EmbeddableContent's raw hook injects the same style when the Download button
requests `download=1`. The inline embed (no `full`) and the plain
`action=raw` source stay untouched. The style is

```css
html{min-height:100%;display:flex;align-items:safe center;justify-content:safe center}
body{margin:auto;flex:none}
```

`safe` keeps a document larger than the viewport anchored at the start edge
(no clipping), and `flex:none` stops a fixed-width body from shrinking.

Wikitable fullscreen gets the same treatment: a table that fits is centred on
both axes, and a larger table keeps its scroll from the start edge.

## Alternatives considered

- **Extension:Widgets** — zero code, but inline raw JS: full wiki XSS surface
  for every animation author. Rejected.
- **Raw HTML in wikitext** — sanitiser strips it; no RawHtml installed.
- **`MediaWiki:Common.js` / Gadgets** — that is code, site-wide, and needs an
  edit per animation. Rejected on the core requirement.
- **Gitea/Forgejo-hosted static files** — a deploy (or a repo change) per
  animation; loses wiki history/review. Rejected.
- **GeoGebra** — interactive, but a rewrite of the physics, not a port.

## Amendment (2026-12-08): Animation info link + metadata infobox

- The `{{#animation:}}` caption groups **Open full size** and the new
  **Animation info** link in one `.animation-caption-actions` span, so the
  two actions stay on one line (`white-space: nowrap`). The info link targets
  the corresponding `Animation:<page>`.
- The `full=1` frame view carries the **same "Animation info"** action below
  the document (`AnimationDocument::withPageLink()`), because that tab has no
  wiki chrome. Inline embeds (no `full`) never receive it.
- The `Animation:` page view renders the item's facts as a **centred
  metadata infobox** below the frame (`MediaCredit::metadataHtml()`): title
  caption, description, author, source, year, license, additional license
  information, topic. Empty rows are omitted; a page with no item keeps the
  existing credit line fallback.
- No vocabulary, seed or LocalSettings change. The page-view infobox is
  rendered by `ArticleViewHeader` (not the parser), so it reads the item at
  request time.

## References (amendment)

- `extensions/Animations/src/Hooks.php`,
  `extensions/Animations/src/SpecialAnimationFrame.php`,
  `extensions/Animations/src/AnimationDocument.php`
- `extensions/EmbeddableContent/includes/Media/MediaCredit.php`
  (`metadataHtml`) and `Media/AnimationCredit.php`
- E2E: `tests/e2e/run_animations_e2e.py`
