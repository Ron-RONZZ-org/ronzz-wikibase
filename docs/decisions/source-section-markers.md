# Decision: section markers, numbered outline and `/section/` ranges

- **Status**: Accepted (2026-12-29)
- **Scope**: `librescience.org` — `extensions/EmbeddableContent`
  (`Spec\SourceSectionMarkers`, `Spec\SourceTextSuffix`, `Pdf\SourceRawTextView`,
  `Special:SourceText` raw route, `Hooks::wireLLMContext`, `resources/llmcontext.js`)
- **Decider**: Rongzhou (`ron@ronzz.org`)
- **Related**: `source-raw-text-endpoint.md`, `llm-context-source-raw.md`

## Context

The raw source-text endpoint already slices page-delimited Markdown by
physical page (`/page/N[-M]`), but sources without a page concept (HTML,
PreTeXt, LaTeX) and long PDFs whose sections are easier to address than pages
had no section-level access. `/section/<anchor>` by slug was rejected as
ambiguous against `/section/<n>-<m>`.

## Decision

1. **Section markers** in the canonical text:
   `<!-- wb-section:<anchor> (<n>) <title> -->` — one line opening a section;
   `<n>` is the sequential 1-based section number in document order, `<title>`
   is the single-line heading text (`--` sanitised). Parsed by the pure-PHP
   `Spec\SourceSectionMarkers` (`parse`, `outline`, `slice`, `max`, `hasMarkers`,
   `marker`, `sanitizeTitle`, `sanitizeAnchor`). The **TeX line-comment form**
   `% wb-section:<anchor> (<n>) <title>` (written by `Spec\TexSectionMarkers`
   for a native `.tex` companion, where a `%` comment keeps the source
   compilable) is the same marker: `parse()`/`hasMarkers()` accept it when it
   starts a line (leading whitespace allowed, title to the end of the line),
   the marker line stays in slices, and the two forms may be mixed in one
   text — so a `.tex` companion has the same outline and `/section/` ranges
   as a Markdown one (added with `source-text-conversion.md`).
2. **Routes**: `/section/<n>` and `/section/<n>-<m>` only (no anchor route;
   the number is the address). `Spec\SourceTextSuffix` parses the subpage
   parameter into the file plus one optional range suffix and reports `both`
   (a page and a section suffix in one URL) or `number` (non-numeric or
   duplicate suffix); the caller turns the reason into a message.
3. **Unsuffixed response**: when the text has section markers, an outline
   (`Sections: N …` with the `/section/<n>` instruction and one `(n) title` line
   per section) is placed after the APA citation and page header, before the
   body. A large document whose text has sections now returns the section
   outline instead of the Source item's recorded table of contents.
4. **Section slice**: blocks from `$from` to `$to` inclusive in document
   order, end clamped to the last section; marker lines kept in the slice
   (a page marker sitting between two sections is dropped).
   400 plain-text errors by reason: out-of-range (`Enter valid section numbers
   between 1 and N.`) or order (`Section range end must be equal to or larger
   than the section range start.`). The page range error texts use the same
   wording.
5. **Toolbar**: `Hooks::wireLLMContext` reads the companion once and sets
   `wbLLMContextPageRangeMax` (page count) and, when the companion has
   sections, `wbLLMContextSectionRange` + `wbLLMContextSectionRangeMax`.
   The dropdown shows a **Page range** and/or **Section range** row with
   `(Max: N)` on the label, a "Use one range at a time." hint, rejects both
   filled (`Enter either a page range or a section range, not both. …`) and
   validates each row by reason against the max.

## Consequences

- The raw endpoint keeps the existing File-keyed URL; the Source item level
  route and the converters that emit the markers are a follow-up — the
  Source-level route landed in `source-llm-context-companion.md`
  (`Special:SourceText/raw/item/<Qid>`); the converters are still open.
- Old page-range error messages (`Invalid page range: …`, `Page N is outside
  this document …`) were replaced by the reason-specific texts; the e2e
  assertion follows.
- No vocabulary, seed or LocalSettings change.
- Tests: `tests/Unit/Spec/SourceSectionMarkersTest.php`,
  `tests/Unit/Spec/SourceTextSuffixTest.php`, extended
  `tests/Unit/Pdf/SourceRawTextViewTest.php`; E2E
  `tests/e2e/run_source_raw_e2e.py`.
