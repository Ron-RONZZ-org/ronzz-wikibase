# Decision: RawHtmlSandboxRenderer — generic HTML document pages

- **Status**: Accepted (Dec 21 2026). Owner: ronzz.org.
- **Scope**: `extensions/RawHtmlSandboxRenderer`, `extensions/Animations`, `extensions/Lego`, the
  `Special:RawHtmlFrame` endpoint and the `Lego:<page>/manual` pages.

## Context

Rendering complete HTML documents stored as wiki pages (sandboxed iframe,
CSP, revision-pinned serving, edit preview) was implemented inside
`extensions/Animations`. The LEGO build manuals need the same treatment
(`Lego:<page>/manual`), so copying that code into another extension would
duplicate the security-critical part (sandbox/CSP/caching).

## Decision

1. Extract the generic renderer into **`extensions/RawHtmlSandboxRenderer`**
   (`DocumentMetadata`/`DocumentEmbed`/`DocumentCsp`, `DocumentRule` +
   registry, `Special:RawHtmlFrame`, `Hooks` for page view/preview) with no
   Wikibase or namespace knowledge.
2. Extensions register document kinds via `RawHtmlSandboxRendererRegisterRules`:
   `Animations` registers all `NS_ANIMATION` pages; `Lego` registers `NS_LEGO`
   titles ending `/manual` (info link → parent set page).
3. The canonical endpoint is `Special:RawHtmlFrame`; `Special:AnimationFrame`
   remains a special-page alias so old embeds/URLs keep working.
4. Security invariants are unchanged and centralized: sandbox
   `allow-scripts allow-popups` (never `allow-same-origin`), CSP default-src
   none with explicit origins, revision-pin ownership check, permission check,
   `public, immutable` cache only for pinned + anonymous-readable + versioned
   credit, `X-Robots-Tag: noindex`.
5. Credit/info HTML is supplied through `RawHtmlSandboxRendererDocumentInfo`
   by EmbeddableContent's generic entity-credit service; embedded extensions
   supply page-view extras through `RawHtmlSandboxRendererPageView`.

## Consequences

`Animations\Hooks` keeps only `{{#animation:}}`, the namespace move guard and
its toolbar hook. Config keys are `RawHtmlSandboxRenderer*` with fallback to
the legacy `Animation*` values. Existing animation URLs/embeds keep working.

## Amendment (Dec 2026): "Open in new tab" below the rendered document

The document page view (`Hooks::onArticleViewHeader`) renders an **Open in new
tab** link directly below the sandboxed iframe, pointing at
`Special:RawHtmlFrame/<Title>?rev=…&full=1` (the full-size frame, same as the
Animations title-bar action). It reuses the shared `.wb-embed-toolbar-btn`
primitive (`ext.embeddableContent.toolbarbutton`) and the new i18n message
`rawhtmlsandboxrenderer-open-newtab` (en/fr/eo). It applies to every
registered document page (`Animation:` and `Lego:<page>/manual`); the
Animation title-bar button remains unchanged.
