# Decision: "Copy LLM context" for Source: uses the raw source file text

- **Status**: Accepted (Dec 2026)
- **Scope**: `librescience.org` — the "Copy LLM context" dropdown on
  `Source:` pages
- **Decider**: Rongzhou (`ron@ronzz.org`)
- **Related**: `llm-context-toolbar.md`, `source-raw-text-endpoint.md`,
  `source-table-of-contents.md`

## Context

On a `Source:` page the "Copy LLM context" dropdown pointed at the Source:
page's own wikitext (`?action=raw&templates=expand`). An LLM citing the work
needs the raw text of the actual source file (the extracted access-file
text) instead — with the same permission gate as the access file, and with
an optional page range for long documents.

## Decision

1. **Raw URL on Source: pages.** `Hooks::wireLLMContext` special-cases
   `NS_SOURCE` titles: it resolves the page's sitelinked item, scans its
   access entries (`AccessEntries::fromItem`) for the first file entry that
   is a PDF with an extracted companion (`PdfTextExtractor::hasExtraction`)
   and sets `wbLLMContextUrl` to
   `Special:SourceText/raw/File:<name>.pdf`. When no access file has
   extracted text the page keeps the existing Source: page wikitext URL.
2. **Page-range fields.** When the raw URL is in effect, the server sets
   `wbLLMContextPageRange = true`. The dropdown then shows optional
   **Page range** `[from]–[to]` fields (OOUI number inputs, physical page
   numbers). Filling them changes the target of **Link only**, **Full text**
   and **Prompt snippet** to `<raw-url>/page/<from>` or
   `<raw-url>/page/<from>-<to>`; blank leaves the default URL (which returns
   the table of contents for files above the configured threshold, see
   `source-raw-text-endpoint.md`). Invalid input (non-numeric, from < 1,
   to < from) shows a localized error and leaves the menu open.
3. **Permission gate.** The raw endpoint enforces the access file's gate
   (internal-use files require a logged-in session); an anonymous Full text
   on an internal-use file shows a dedicated "permission denied / log in"
   notification instead of a generic failure.
4. **APA citation first.** On every Source: page with a sitelinked item the
   server exposes the item's APA citation (`wbLLMContextCitation`): the raw
   source-text endpoint prepends it above `This document has N pages.` for
   full text, TOC-only and `/page/N[-M]` responses, the fallback Source:
   page `?action=raw&templates=expand` body starts with it, and **Prompt
   snippet** copies `<citation>\n\nReference: <url>` (Source pages only;
   other pages keep `Reference: <url>`).
5. **i18n**: five new `embeddablecontent-llmcontext-*` messages (en/fr/eo);
   the page-range row has a hint that the numbers are physical pages.

## Consequences

- An LLM given a Source: page with an extracted PDF gets the file text, not
  the wiki metadata; page ranges work with `/page/N` and `/page/N-M`.
- No vocabulary/seed/config-map change; deploy = extension rsync + php-fpm
  restart + message blob purge.
- Tests: `run_source_raw_e2e.py` (Source: page config var, raw URL, the
  collapsible TOC) and `run_llm_context_ux_e2e.mjs` (Playwright: page-range
  fields present, `/page/2` Link-only and `/page/1-2` Prompt-snippet copy
  the ranged URLs); `SourceRawTextViewTest` covers the TOC/range responses.
