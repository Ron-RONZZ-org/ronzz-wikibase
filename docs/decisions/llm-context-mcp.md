# Decision: self-service LLM context for MCP agents (`LlmContext` module + `action=llmcontext`)

- **Status**: Accepted (2026-12-29)
- **Scope**: `librescience.org` — `extensions/LibreScienceTools`
  (`includes/LlmContext/`, `includes/Api/ApiLlmContext.php`, `Hooks`,
  `Special:SourceText`, `ServiceWiring.php`, `extension.json`)
- **Decider**: Rongzhou (`ron@ronzz.org`)
- **Related**: `llm-context-toolbar.md`, `llm-context-access-token.md`,
  `source-llm-context-companion.md`, `source-section-markers.md`,
  `extension-rename.md`

## Context

"Copy LLM context" gives a human a copyable URL for a page
(`?action=raw&templates=expand` with recursive `<ref>` expansion) or a
Source (`Special:SourceText/raw/item/<Qid>`), with short-lived `wbllmtoken`
links for access-gated resources. Agents connected through the MediaWiki MCP
server only had `get-page` (raw, unexpanded wikitext or HTML) and could not
self-serve the same LLM context: the human URL path is a web endpoint (bot
passwords are API-only), and gated pages/files need the API session's own
read rights.

The implementation also accumulated the LLM-context logic inside the
`Hooks` class and `SpecialSourceText`, so a new API consumer would have had
to depend on the "Copy LLM context" web path.

## Decision

1. **A first-class `LibreScienceTools\LlmContext` domain module** shared by
   every surface:
   - pure classes (unit-tested, no MediaWiki runtime): `LlmContextRequest`,
     `LlmContextRange`, `LlmContextResult`, `LlmContextError` (reason
     vocabulary), `LlmContextException`, `PageExpansion` (nested-ref
     expansion + Source citation prefix, moved out of `Hooks`);
   - MediaWiki-bound services (constructor-injected, wired in
     `ServiceWiring.php`): `LlmContextLocator` (title/item → delivery kind,
     canonical URL, range maxima, citation, internal flag, token resource),
     `PageContextComposer` (revision wikitext → `Parser::preprocess` →
     `PageExpansion`; `completeRawText()` for the RawAction post-process),
     `SourceContextComposer` (`SourceTextResolver` / PDF extraction →
     `SourceRawTextView::build` + range validation → `LlmContextResult`),
     and `LlmContextService` (`resolve`, `resolveSourceItem`,
     `resolveSourceFile`, `completeRawPage`, `describeTitle`).
   - `Hooks::wireLLMContext`, `Hooks::onRawPageViewBeforeOutput`,
     `Special:SourceText` and the new API module are thin adapters: they
     parse HTTP/API input, call the service, and present a result or a typed
     `LlmContextException`. Token minting/verification stays in
     `LLMContextGate`/`LLMContextToken` and only the web presenters use it.
2. **New read-only API action `action=llmcontext`**
   (`ApiLlmContext`): parameters `title` or `item`, optional
   `pagefrom`/`pageto`, `sectionfrom`/`sectionto` (Source texts), `section`
   (page wikitext section), `media` (include a Source item's media
   manifest). Returns `llmcontext: { kind, title, text, contentType, url,
   citation?, pageCount?, sectionCount?, media? }` where `kind` is `page`,
   `file`, `source`, or `source-file`.
   - Source: `title=<Source: page>` resolves exactly like the Copy LLM
     context URL (companion item route first, access-file route next,
     wikitext fallback); `item=<Qid>` addresses the companion directly.
   - Permissions: the API session's own authority (`read` check through
     `PermissionManager`, which includes Lockdown) plus the internal-use
     gate (logged-in session required). No `wbllmtoken` is minted, accepted
     or needed on the API path; a bot/OAuth session with read rights on the
     page/companion can fetch gated content.
   - Errors are `llmcontext-<reason>` codes with the matching HTTP status
     (400/403/404) and a plain-language message; reasons are the
     `LlmContextError` constants (`invalid-target`, `not-found`,
     `invalid-item`, `no-companion`, `invalid-file`, `missing-text`,
     `login-required`, `forbidden`, `both-ranges`, `invalid-range`,
     `page-out-of-range`, `section-out-of-range`, `page-order`,
     `section-order`, `range-not-applicable`, `unsupported`).
   - No token/header preamble: the web presentation (HTML-comment header
     for `action=raw`, token block for `Special:SourceText`) is added only by
     those HTTP adapters; API text equals the web body without those blocks.
3. **Source page/file route compatibility**: `Special:SourceText` now calls
   `LlmContextService::resolveSourceItem()` / `resolveSourceFile()` and maps
   `LlmContextException` back to its existing localized plain-text responses
   (same statuses, messages, token block and range semantics).

## Consequences

- The MediaWiki MCP server can expose an `llm-context-get` tool in its own
  `llm-context` pack (titles or Source items, ranges, media manifest)
  without relying on copied URLs or web sessions.
- One implementation of the expanded page text, Source citation, outline,
  ranges and error reasons; a new delivery surface is a thin adapter.
- Unit tests: `tests/Unit/LlmContext/*`; E2E:
  `tests/e2e/run_llm_context_api_e2e.py` (API equals web `action=raw` body
  for whole page and `section=0`, both sessions, error codes) wired into CI.
- No vocabulary, seed or LocalSettings change; deploy is the generic
  extension rsync + php-fpm restart + message/objectcache purge.

## References

- `extensions/LibreScienceTools/includes/LlmContext/`
- `extensions/LibreScienceTools/includes/Api/ApiLlmContext.php`
- `extensions/LibreScienceTools/includes/Spec/SpecialSourceText.php`
- `extensions/LibreScienceTools/includes/Hooks.php`
- `extensions/LibreScienceTools/includes/ServiceWiring.php`
