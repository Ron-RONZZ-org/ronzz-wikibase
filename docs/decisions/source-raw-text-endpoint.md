# Decision: page-delimited PDF extraction + raw source-text endpoint

- **Status**: Accepted (Dec 2026)
- **Scope**: `librescience.org` — `extensions/EmbeddableContent` (PDF
  extraction, `Special:SourceText`), the LLM-context URL for `Source:` pages
- **Decider**: Rongzhou (`ron@ronzz.org`)
- **Related**: `pdf-text-extraction.md`, `source-table-of-contents.md`

## Context

An LLM handed a `Source:` page (the "Copy LLM context" toolbar) needs the raw
text of the actual source file, not the Source: page wikitext. Scanned PDFs
already get automatic OCR text storage through Apache Tika and the dedicated
`extractPdfText` queue (prerequisite, deployed). Two gaps remained:

1. Tika's Markdown output has no page boundaries, so page-specific access was
   impossible; Tika's HTML output (`/tika/html`) does carry one
   `<div class="page">` per physical PDF page.
2. The raw text needed a plain-text endpoint with the same permission gate as
   the access file, a physical-page warning, and a table of contents for large
   files.

## Decision

1. **Page-delimited extraction.** `TikaClient::extractPaginatedMarkdown()`
   requests `/tika/html` (OCR included), injects `WBPAGEMARK<n>END` after each
   `<div class="page">`, converts that HTML through `/tika/json/md` and
   normalizes the markers into canonical `<!-- wb-page:N -->` lines
   (`Pdf\PageDelimitedMarkdown`). `PdfTextExtractor` stores that companion
   `.extracted.txt` as before (same File, item, `extracted text` qualifier).
2. **Old-format companions are re-extracted through the existing queue.**
   `PdfTextExtractor::needsExtraction()` treats a companion without page
   markers as stale, so `maintenance/enqueuePdfExtractions.php --scan=500`
   enqueues the existing PDFs and the 10-minute `extractPdfText` worker
   drains them (no new script, no change to the worker). Tika re-runs OCR for
   image-only PDFs because page boundaries cannot be recovered from the flat
   Markdown.
3. **Raw endpoint.** `Special:SourceText/raw/File:Name.pdf` returns plain
   text (`text/plain; charset=utf-8`, no HTML chrome):
   - `…/raw/File:Name.pdf/page/3` → physical page 3 only;
   - `…/raw/File:Name.pdf/page/3-5` → inclusive range;
   - invalid/out-of-range ranges → 400 plain-text error (the end is clamped to
     the page count).
   Access is the source file's gate: public PDFs are readable by anyone;
   `InternalFile` PDFs require a logged-in session (403 plain text otherwise),
   plus the normal `read` permission check. Responses are `private, no-store`,
   `nosniff`, `noindex`.
4. **Large-file table of contents.** Config
   `EmbeddableContentSourceTextTocThreshold` (default 10 physical pages). When
   a document is larger and no `/page/` suffix is given, the endpoint returns
   the `table of contents` statement of the Source item linking the PDF
   (WDQS reverse lookup of `has access file`, first non-empty):
   ```
   This document has N pages.
   Page numbering is based on the physical page number in the file, which may differ from the logical page number printed in the source.
   Append /page/<page-number-range-start>-<page-number-range-end> to this URL to access specific pages.
   Table of contents:
   ```
   When no TOC is recorded (or the Source link cannot be resolved) it falls
   back to the full text.
5. **Every raw response header** carries the page count and the physical-page
   warning; full text keeps the canonical page markers, page-range responses
   carry the markers of the returned pages plus `Showing pages X–Y.` Every
   200 response is prefixed with the APA citation of the Source item linking
   the PDF (above the page-count header); resolution/render failures are
   logged and omitted without breaking the response.

## Consequences

- Page ranges are physical PDF page numbers, not printed logical numbers —
  the warning is always in the response.
- Existing `.extracted.txt` files render unchanged in `Special:SourceText` and
  `action=sourcefiletext` (markers are harmless Markdown comments).
- Deploy: extension rsync + php-fpm restart + message blob purge; then run
  `maintenance/enqueuePdfExtractions.php --scan=500` (the queue drains in the
  background). No new vocabulary/config-map change; the TOC threshold is a
  LocalSettings-overridable config key.
- Tests: `tests/Unit/Pdf/PageDelimitedMarkdownTest`,
  `tests/Unit/Pdf/TikaClientTest` (paginated envelope + fallback),
  `tests/e2e/run_source_raw_e2e.py` (self-cleaning E2E in CI: full text,
  `/page/2`, `/page/1-2`, out-of-range 400, anonymous public access).
- The Source: page LLM-context wiring that points at this endpoint is the
  follow-up ADR `llm-context-source-raw.md`.
