# Decision: "Copy LLM context" button + recursive expanded-wikitext URL

- **Status**: Accepted (2026-12-16)
- **Scope**: `wikibase.ronzz.org` — classic article-page toolbars (inline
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
   `https://wikibase.ronzz.org/wiki/<Page>?action=raw&templates=expand`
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
3. **"Copy LLM context" button** joins the shared page toolbar on classic
   article pages (the same scope as the print module:
   `isClassicArticleTitle`; ordinary content pages use the inline title row,
   classic per-kind pages the block row). `Hooks::wirePrintModule` sets
   `wbLLMContextUrl` = `Title::getFullURL([ 'action' => 'raw', 'templates' => 'expand' ])`
   and loads `ext.embeddableContent.llmcontext`. The button copies exactly
   `Reference: <url>` (clipboard API + fallback) and sits at toolbar rank
   `55` (`Copy citation` 50 → **LLM context** 55 → `Download` 60).
4. **Gated namespaces:** the same permission rules as normal page views apply
   (Lockdown returns the login page for anonymous requests on `RonzzIT:`/
   `RonzzInt:` pages); an LLM fetching a gated URL needs credentials.

## Consequences

- Templates, parser functions, `{{#content:}}`, `{{#animation:}}`,
  `{{#geogebra:}}` and `{{#cite:}}` references expand in one request.
- `<pre>`/`<nowiki>`/code examples remain raw as authored.
- Unit tests: `tests/Unit/Spec/NestedRefExpansionTest.php`.
- E2E: `tests/e2e/run_llm_context_e2e.py` (raw vs expanded, protected tags,
  `{{#cite:}}` with `--cite-item`) and `tests/e2e/run_llm_context_ux_e2e.mjs`
  (button clipboard equals the exact Reference line).
- No vocabulary/config-map/LocalSettings change.

## References

- `extensions/EmbeddableContent/includes/Hooks.php` (`wirePrintModule`,
  `onRawPageViewBeforeOutput`, `expandNestedRefs`)
- `extensions/EmbeddableContent/includes/Spec/NestedRefExpansion.php`
- `extensions/EmbeddableContent/resources/llmcontext.js`
- `extensions/EmbeddableContent/resources/toolbar.js` (`ORDER.llmContext`)
