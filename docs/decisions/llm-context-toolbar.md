# Decision: "Copy LLM context" button + recursive expanded-wikitext URL

- **Status**: Accepted (2026-12-16)
- **Scope**: `librescience.org` — classic article-page toolbars (inline
  `.wb-content-page-toolbar` and block `.wb-embed-toolbar`)
- **Decider**: Rongzhou (`ron@ronzz.org`)

## Context

An LLM needs a stable URL that returns a content page's raw wikitext with
templates and embeddable contents expanded. MediaWiki 1.46 core's
`action=raw&templates=expand` calls `Parser::preprocess()` (OT_PREPROCESS):
templates and parser functions (`{{#content:Q…}}`) expand, but extension-tag
bodies are left untouched — so `<ref>{{#cite:Q…}}</ref>` stays unexpanded.
The request asked for recursive citation expansion and a one-click
"Copy LLM context" button copying the sentence `Reference: {url}`.

## Decision

1. **LLM-friendly URL** = the existing core endpoint
   `https://librescience.org/wiki/<Page>?action=raw&templates=expand`
   (`Content-Type: text/x-wiki`). No new endpoint is added.
2. **Recursive `<ref>` expansion** via the existing
   `RawPageViewBeforeOutput` hook (`EmbeddableContent\Hooks::onRawPageViewBeforeOutput`),
   only when `templates=expand` is requested:
   - `Spec\NestedRefExpansion` walks the text, invokes `Parser::preprocess()`
     on every `<ref>…</ref>` body, and recurses on `<ref>` tags produced by
     the expansion (max depth 8);
   - protected regions (`<nowiki>`, `<pre>`, `<code>`, `<syntaxhighlight>`,
     `<math>`, `<chem>`, `<script>`, `<style>`, `<textarea>`, HTML comments)
     stay byte-identical; self-closing `<ref …/>` tags are untouched;
   - a preprocessing failure is logged at warning level and the original body
     is kept (one malformed reference must not break the whole page output).
3. **"Copy LLM context" dropdown** joins the page toolbar on **every
   existing non-Special page** (content pages, `File:`, `Template:`, media
   namespaces, classic per-kind and entity pages). `Hooks::wireLLMContext`
   sets `wbLLMContextUrl` = `Title::getFullURL([ 'action' => 'raw',
   'templates' => 'expand' ])` and `wbLLMContextToolbar` (`file` → the File:
   inline title toolbar, `embed` → the shared block `.wb-embed-toolbar` row
   on classic per-kind/entity pages, `content` → the inline title row), and
   loads `ext.embeddableContent.llmcontext` (+ `llmcontext.css`).
   `Item:`/`Property:` pages point at `Special:EntityData/<id>.json`
   instead: their entity content models reject `action=raw` (HTTP 415).
   The button opens a menu (OOUI `PopupWidget`, the Download-menu pattern)
   with three options:
   - **Link only** — the LLM-friendly URL;
   - **Full text** — the fetched response body (the expanded wikitext, or
     the entity JSON on entity pages);
   - **Prompt snippet** — `Reference: <url>` (the original format).

   It sits at toolbar rank `55` (`Copy citation` 50 → **LLM context** 55 →
   `Download` 60).
4. **Gated namespaces:** the same permission rules as normal page views apply
   (Lockdown returns the login page for anonymous requests on `RonzzIT:`/
   `RonzzInt:` pages); an LLM fetching a gated URL needs credentials.

## Consequences

- Templates, parser functions, `{{#content:}}`, `{{#animation:}}`,
  `{{#geogebra:}}` and `{{#cite:}}` references expand in one request.
- `<pre>`/`<nowiki>`/code examples remain raw as authored.
- Unit tests: `tests/Unit/Spec/NestedRefExpansionTest.php`.
- E2E: `tests/e2e/run_llm_context_e2e.py` (raw vs expanded, protected tags,
  `{{#cite:}}` with `--cite-item`, Template: + Item: EntityData config) and
  `tests/e2e/run_llm_context_ux_e2e.mjs` (the three dropdown options, an
  `Item:` page's EntityData JSON URL and an uploaded `File:` page's inline
  toolbar).
- No vocabulary/config-map/LocalSettings change; deploy = extension rsync +
  php-fpm restart + message blob purge (new i18n keys).

## References

- `extensions/EmbeddableContent/includes/Hooks.php` (`wireLLMContext`,
  `onRawPageViewBeforeOutput`, `expandNestedRefs`)
- `extensions/EmbeddableContent/includes/Spec/NestedRefExpansion.php`
- `extensions/EmbeddableContent/resources/llmcontext.js` + `llmcontext.css`
- `extensions/EmbeddableContent/resources/toolbar.js` (`ORDER.llmContext`)

## Amendment (Dec 2026): Source: pages use the raw source file

On `Source:` pages with an extracted access file the LLM context URL is now
the raw file text endpoint (`Special:SourceText/raw/File:…`) instead of the
Source: page wikitext, and the dropdown gains optional **Page range**
fields (`/page/N` or `/page/N-M` suffixes). Pages without an extracted
access file keep the behaviour above. See `llm-context-source-raw.md`.
