# Decision: Source table of contents field + collapsible section

- **Status**: Accepted (Dec 2026)
- **Scope**: `librescience.org` — `Source:` items, `Special:AddSource` /
  `Special:UpdateSource`, the `Template:*` Source templates, the raw-text
  endpoint (see `source-raw-text-endpoint.md`)
- **Decider**: Rongzhou (`ron@ronzz.org`)

## Context

Long sources (books, videos, documents, reports, …) need a recorded table of
contents so readers can see the structure on the `Source:` page and so an LLM
fetching the raw text of a large file can be handed the table of contents
first and then request a page range instead of the whole document.

## Decision

1. **New string property `table of contents`** (fr *table des matières*, eo
   *enhavtabelo*; multiline plain text, one entry per line) in the D1
   manifests (`extensions/EmbeddableContent/manifests/properties.csv`), the
   `sourceProperties.tableOfContents` config key and
   `EmbeddableContentConfig::sourcePropertyIds()`.
2. **Exposed for the long-content source classes**: book, book-excerpt,
   scholarly-article, conference-paper, report, document, thesis, manuscript,
   transcript, legislation, bill, treaty, video, film, youtube-video,
   interview, presentation, text. `SourceFieldMap::ALL_FIELDS` +
   `CLASS_FIELDS` + `fieldSchemas()` publish the field to the API/MCP
   contract (`contract/field-contract.json` re-emitted); short/structured
   classes (website, webpage, song, youtube-channel, patent, legal-case, map,
   dataset, law, newspaper-article, magazine-article) do not expose it.
3. **Forms**: a multiline textarea on the `Special:AddSource` review/manual
   forms and `Special:UpdateSource` for those classes (prefilled from the
   statement; stored as a string statement by
   `SourceFlowService::statementSpecs()`; blank values follow the shared
   no-clobber + page-open-snapshot clear contract). Wikibase string values
   reject vertical whitespace/tabs, so the multiline text is stored
   escape-at-rest with `Content\PayloadCodec` and decoded by the
   `{{#source-toc:}}` renderer, the Update form prefill and the raw-text
   endpoint.
4. **Visible on the Source: page**: the new `{{#source-toc:}}` parser function
   (`ParserFunctions/SourceTableOfContents`, magic word `source-toc`,
   en/fr/eo) reads the sitelinked item's statement and renders a collapsible
   `<details class="wb-source-toc">` block with the text preserved
   (`white-space: pre-wrap`, HTML-escaped). It emits nothing when the
   statement is missing, registers the item as a parser-cache dependency, and
   loads `ext.embeddableContent.sourcetoc`. The 17 existing long-class Source
   templates (all except book-excerpt, which has no classic page) gain
   `{{#source-toc:}}` after the infobox table.
5. The table of contents is the content the raw-text endpoint returns for a
   large file (more than 10 pages) when no `/page/…` suffix is given.

## Consequences

- Re-seed required (new property + config key); D1 property importer + full
  seed re-emission on deploy.
- `contract/field-contract.json` is re-emitted; the MCP server fetches it
  live (`action=embeddable-contract`), so the new field appears without an
  MCP release.
- Templates are synced through `wiki_pages/` (the repo→wiki sync workflow).
- Tests: `FieldMapTest` (exposure per class), `SourceFlowServiceTest`
  (accepted, string statement, blank = no statement), `FieldContractTest`
  (contract parity).
