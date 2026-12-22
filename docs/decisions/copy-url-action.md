# Decision: page-level "Copy URL" view action

- **Status**: Accepted (2026-12-22)
- **Scope**: `librescience.org` — `extensions/EmbeddableContent`
  (`Hooks::onSkinTemplateNavigation__Universal`, `resources/copyurl.js`)
- **Decider**: Rongzhou (`ron@ronzz.org`)

## Context

Copying the canonical URL of a page required selecting the address bar. The
per-section controls have a "Copy URL" action (copying the section anchor
URL), but the page itself had no one-click copy action in the Views toolbar.

## Decision

1. **`Hooks::addCopyUrlAction`** inserts a `copyurl` view action
   (`class="ca-wb-copyurl"`, label `embeddablecontent-copyurl`, hint
   `embeddablecontent-copyurl-hint`, en/fr/eo) **immediately before the
   `history` key** in `$links['views']`, on every page whose default Views
   toolbar has a View history action (`isset($links['views']['history'])`).
   Special pages without a history action keep none.
2. The action's **`href` is `Title::getFullURL()`** — the canonical page URL
   (no query string or fragment) — so it is a real link (middle/modified
   click opens the page; no JS still yields a usable link). It loads
   `ext.embeddableContent.copyurl`.
3. **`resources/copyurl.js`** intercepts a plain left click on the action's
   anchor, calls `preventDefault()`, copies the link's own `href` to the
   clipboard (Clipboard API + legacy textarea fallback), and notifies
   `embeddablecontent-gadget-copied` (or `embeddablecontent-copyurl-failed`
   on failure). Ctrl/Cmd/Shift/Alt and middle clicks are left to the browser.

## Consequences

- One consistent "Copy URL" next to "View history" on content, File:, media
  namespace, template, category, item and other pages with history.
- No server-config/vocabulary/LocalSettings/parser-cache change; deploy =
  extension rsync + php-fpm restart + message blob purge (new i18n keys).
- Tests: `tests/e2e/run_copyurl_ux_e2e.mjs` (Playwright, CI): the action is
  immediately left of View history, its href targets the page, and clicking
  copies that canonical URL on a scratch content page and a scratch Item:
  page (self-cleaning).
