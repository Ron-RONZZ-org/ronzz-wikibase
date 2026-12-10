# Scribunto icons, Template-page toolbar, in-frame animation credit

Date: 2026-12-10.

## Context

Three UX gaps on the instance:

1. **Inline icons.** MediaWiki escapes raw `<svg>` in wikitext, so a template
   cannot carry an inline icon. Scribunto 1.45+ ships the Lua **SVG library**
   (`mw.svg.new()`), which builds an `<img>` at parse time. The instance did
   not load Scribunto.
2. **Template pages** had no page-title toolbar, although the content pages
   already carry an inline `.wb-content-page-toolbar` (mention / citation /
   print). A template's reusable snippet is its transclusion `{{Name}}`.
3. **Animation authorship.** Veramiko Interactive hand-rolled an authorship
   line into animation documents (probabilistic, and it teaches the pattern
   back at runtime). The correct source of truth is the page's sitelinked
   item; the credit must be rendered by the wiki.

## Decision

### Icons: Scribunto + `mw.svg`, CSS mask for the toggle

- Vendor the **unmodified** Scribunto tree from the `wikibase/wikibase:mw1.46.0`
  image (see `extensions/Scribunto/VENDORED.md`). Dev/CI load it with the
  `luastandalone` engine (`/usr/bin/lua`, Lua 5.1); production installs
  `php-luasandbox` (arm64 apt) and uses the `luasandbox` engine.
- `Module:Icon` + `Template:Icon` are the reusable icon library (`mw.svg`
  output is an `<img>`; no page CSS/`currentColor` reaches it, so icons use a
  fixed progressive blue).
- The **Hidden proof** toggle is rendered by `mw-collapsible`; an `<img>`
  inside the collapsed body would be hidden and the toggle text is generated
  by core. The toggle therefore carries a **CSS mask** icon
  (`MediaWiki:Common.css`, scoped by the new `wb-hidden-proof` class), which
  is theme-adaptive via `currentColor`. The Scribunto library is available for
  icons that live in the content, not in the toggle chrome.

### Template-page toolbar

`Hooks::onBeforePageDisplay` sets `wbTemplateSnippet` for `NS_TEMPLATE` and
loads the existing `ext.embeddableContent.contentpagetoolbar`; the inline row
gains a **Copy embed code** button that copies `{{<template name>}}` (the
existing `embeddablecontent-gadget-copyembed` message). The printable-version
Download button joins the same row (`wirePrintModule` treats `NS_TEMPLATE` as
the content surface).

### In-frame animation credit

- `EmbeddableContent\Media\MediaCredit::frameCredit()` renders
  `author(s) (year) — licence` from the sitelinked item's `attributed to` (or
  the free-text `author name`) and `license` / `date` statements, as a
  self-contained `<a target="_blank">`.
- `Animations\AnimationDocument::withFrameCredit()` injects it as a fixed
  bottom overlay (the animation documents often use
  `html,body{height:100%;overflow:hidden}`, so an in-flow footer would be
  clipped). The `.js` library pages are never decorated; the full-size tab
  keeps its existing "Animation info" page link instead.
- The iframe sandbox gains **`allow-popups`** (the credit link needs a new
  tab). It deliberately does **not** gain
  `allow-popups-to-escape-sandbox`: the popup inherits the opaque origin.
- **Cache:** the frame is `immutable` per URL, but the credit depends on the
  item. The parser appends `credit=<sha1>` to the iframe `src`; a request
  whose `credit` does not match the item's current version (including a direct
  open with no `credit`) is `private, no-store`, and the item is registered as
  a parser dependency so an item edit re-parses embedding articles.

Prompt hub: `veramiko-interactive` forbids hand-rolling the line;
`interactive-page` states the exact `animation-create` facts; the old
"visible attribution" instruction is removed.

## Consequences

- Production deploy: `apt install php-luasandbox`, the vendored Scribunto
  tree, `wfLoadExtension( 'Scribunto' )`, `$wgScribuntoDefaultEngine =
  'luasandbox'`, php-fpm restart, and a message/parser-cache purge.
- Every Animation frame with author+licence facts shows the credit; frames
  without facts render unchanged (the missing-authorship banner remains the
  editor-facing cue).
- The credit link opens an anonymous, sandboxed tab (no
  `allow-popups-to-escape-sandbox`). Documented in `Animations/AGENTS.md`.
- Tests: `AnimationDocumentTest` (injection/idempotence),
  `AnimationEmbedTest` (sandbox), the animation E2E (credit + cache
  versioning + `.js` skip), and the wiki UX E2E (Template toolbar).
