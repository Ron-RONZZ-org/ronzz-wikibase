# Citation engine review (2026-12-28)

- **Status**: Accepted (2026-12-28)
- **Scope**: `extensions/WikibaseCitation` — every citation rendering path and
  output format
- **Decider**: Rongzhou (`ron@ronzz.org`)
- **Related**: `cite-by-qid.md`, `classic-page-citation-and-preview.md`

## Context

The `Source: Book` page for *Physical Fluid Dynamics* (Q5206) produced the
APA reference:

> Tritton, D. J. (1988). Physical Fluid Dynamics (p. xvii, 519). Oxford
> University Press.

Q5206 carries `page(s)` = `xvii, 519` (the book's total pagination). The
converter mapped every source `page(s)` value to CSL `page`, which the APA
CSL style renders as a page locator `(p. …)` on monographic types. A
systematic review of all citation engines (parser functions, API, page
citations, legal rendering and the five output formats) found this plus
several field-coverage gaps.

## Engines audited

| Surface | Entry point | Formats |
|---|---|---|
| Wikibase item citation | `CitationEngine::render` — `{{#cite:}}`, `action=citation` | json, apa, vancouver, bibtex, ris |
| Bibliography accumulation | `{{#citations:}}` (`Citations`) | apa/html |
| Classic page citation | `PageCitationBuilder` + `CitationEngine::renderPage` | json, apa, vancouver, bibtex, ris |
| Legal citation | `CitationFormatter::formatLegal` | apa/vancouver (text/html) |
| Copy-citation popup | `resources/citationpopup.js` → `action=citation` | apa, vancouver, bibtex, ris |
| Copy internal citation | `resources/sourcecite.js` → `<ref>{{#cite:Q…}}</ref>` | apa/html |
| Source LLM context | `Special:SourceText/raw` (APA on top) | apa/text |

## Findings and resolutions

1. **Book `page(s)` rendered as an APA locator.** CSL `page` is the page
   range/locator; a book's `page(s)` ("xvii, 519") is its total pagination
   (`number-of-pages`). **Fixed** in `StatementToCslConverter`: the source
   `page(s)` value maps to CSL `number-of-pages` unless the resolved CSL type
   is a page-range/serial type (`article`, `article-journal`,
   `article-magazine`, `article-newspaper`, `chapter`, `entry`,
   `entry-dictionary`, `entry-encyclopedia`, `paper-conference`, `review`,
   `review-book`). A `page(s)` **qualifier** on the content item's `source`
   statement remains the quote-level locator (`page`).
2. **Duplicate keys in the source property manifest.** `authority`,
   `jurisdiction` and `number` appeared twice in
   `manifests/citation-source-property-map.json`. **Fixed** (deduplicated).
3. **BibTeX field coverage.** `BibtexSerializer` emitted only
   author/title/journal/year/url. **Fixed**: publisher, volume, issue (`number`,
   falling back to CSL `number`), `pages`, `pagetotal`, `doi`, `isbn`,
   `language`, `section`, legal fields, `booktitle` for conference/chapter
   containers, and type mappings for the remaining CSL types.
4. **RIS field coverage.** `RisSerializer` emitted only TY/AU/TI/JO/PY/UR.
   **Fixed**: publisher (`PB`), volume (`VL`), issue (`IS`), start/end pages
   (`SP`/`EP`), DOI (`DO`), ISBN (`SN`), language (`LA`), number (`M1`),
   section (`M2`), authority (`A2`), jurisdiction note, `T2` for
   non-serial containers, and standard RIS types for all mapped source types.

## Remaining notes

- APA/Vancouver styles come from the vendored CSL files; fields the style
  does not print (e.g. `number-of-pages` in APA) are intentionally omitted.
- `CitationEngine` caches rendered apa/vancouver/html on the cited entity's
  revision id + style/format/language; a map or template change that alters
  the rendered string without a new cited-entity revision stays cached for the
  300 s TTL (accepted).
- Legal citations keep the deterministic `formatLegal` renderer for
  apa/vancouver; BibTeX/RIS serialize legal items through the generic field
  mapping (best-effort).
