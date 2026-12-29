# Decision: canonical Source-level LLM-context companion + Source-level raw route

- **Status**: Accepted (2026-12-29)
- **Scope**: `librescience.org` — `extensions/EmbeddableContent`
  (`Spec\SourceCompanion`, `Spec\SourceTextRoute`,
  `SourceText\CompanionStore`, `SourceText\SourceTextResolver`,
  `Special:SourceText` item route, `Hooks::wireLLMContext`,
  `maintenance/buildSourceCompanions.php`)
- **Decider**: Rongzhou (`ron@ronzz.org`)
- **Related**: `source-section-markers.md`, `source-raw-text-endpoint.md`,
  `pdf-text-extraction.md`, `llm-context-source-raw.md`, `internal-use-files.md`

## Context

The Source LLM context addressed ONE access File
(`Special:SourceText/raw/File:X.pdf`): the URL was derived from the PDF's
name, so a rename broke it, and the Source item itself had no canonical text.
Sources whose text is not a PDF (`Markdown`/plain text companions) had none
either, and the Source-level route had to exist before converters (HTML/EPUB
via pandoc) and media extraction could be added without another URL shape.

## Decision

1. **Canonical companion File named deterministically.**
   `Spec\SourceCompanion::titleForLabel()` is the one pure naming rule:
   ```
   File:<Source item English label> (LLM context).txt
   ```
   The label is sanitized exactly like a classic page title
   (`LabelSanitizer::normalizeForTitle`); a label that already ends with
   `(LLM context)` never grows the suffix twice; a label that sanitizes to
   empty yields no companion. `.txt` (not `.md`) because `txt` is already an
   upload-allowed extension on every instance and needs no MIME-map change.
   The companion is found by NAME — **no Wikibase item, no sitelink**: a
   derived artifact must not be able to drift from its Source.
2. **`SourceText\CompanionStore`** reads the companion's bytes (a plain read
   of the local file, like `Pdf\PdfTextExtractor::read`) and writes it
   (`FileRepo::OVERWRITE`, text content). The File page prose states the
   provenance the caller supplies — the sentence is embedded verbatim, so the
   page never claims "OCR" unless the extraction really was one. The
   internal-use state mirrors the origin through `Spec\InternalFile`
   (`setInternal`), so an internal companion is gated to logged-in readers
   exactly like the access file.
3. **`SourceText\SourceTextResolver::forItem(Item)`** returns
   `{text, title, internal}` — today only the companion File, `null` when it
   is absent. Later PRs (pandoc conversion, media extraction) add alternatives
   HERE with the same shape, so the route, the toolbar and the tests do not
   change. `tableOfContents(Item)` returns the Source's recorded
   `table of contents` (`PdfTextExtractor::tableOfContentsOfItem`, factored
   out of the PDF-keyed lookup) without a WDQS round trip.
4. **Source-level raw route**:
   `Special:SourceText/raw/item/<Qid>[/page/N[-M] | /section/N[-M]]`.
   `Spec\SourceTextRoute` (pure) splits the subpage parameter into the target
   kind (`file` | `item`) plus the existing `Spec\SourceTextSuffix` range
   suffix, so `/page/` and `/section/` and the `both`/`number` errors are the
   same on both routes. The item is resolved through
   `WikibaseRepo::getEntityLookup()`; the gate is the companion's own:
   an internal companion requires a logged-in session (403 plain text) plus
   the normal `read` permission check on the companion page. The response is
   composed by ONE shared `composeRaw()` — the same APA citation
   (`Spec\SourceCitation::apaForItem`), headers, page/section ranges and 400
   reasons as the File route. The existing `/raw/File:…` route is unchanged.
5. **The Source: page LLM-context URL prefers the item route.**
   `Hooks::sourceRawTextInfo()` points `wbLLMContextUrl` at
   `Special:SourceText/raw/item/<Qid>` whenever the Source item has a
   companion, and computes `wbLLMContextPageRangeMax` /
   `wbLLMContextSectionRange( Max)` from that companion text; without a
   companion the PDF-file route stays (existing behaviour). The URL carries no
   range suffix — `resources/llmcontext.js` appends `/page/…` or
   `/section/…`.
6. **Backfill: `maintenance/buildSourceCompanions.php`.**
   - `--source=Q…` — one Source item;
   - default scan — the newest `--scan=N` (default 200) PDFs that have a
     `.extracted.txt` extraction, resolving the Source items linking each
     through the existing WDQS `has access file` reverse lookup
     (`PdfTextExtractor::sourceItemIdsForPdf`);
   - `--dry-run` — print without writing.
   For each Source item the FIRST file access entry that is a PDF with an
   extraction wins (statement order, matching the route). The companion text
   is that extraction verbatim; the provenance is
   `Markdown extracted from the attached PDF (Apache Tika)` (plus
   ` — partial extraction` when Tika timed out, as the File route's own page
   text does) — no acquisition route.
7. **Gate rule**: the companion is internal iff the deriving access entry is
   not public (`$entry['public']` empty). **Amended 2026-12-29 (open-licence
   gate, `source-media.md` §1)**: the companion is internal iff the deriving
   access entry is NOT public **AND** neither the work's own `license`
   statement nor the access-file entry's licence is `instance of open
   licence` (`Spec\OpenLicence` + `SourceText\OpenLicenceCheck`; the class
   item is the config `openLicenceClass`, default `Q5265`).

## Consequences

- A Source item's LLM context is addressed by the item id, so renaming a
  companion File (or the Source label) cannot break an existing link — the
  companion is re-derived from the label and the old File is orphaned.
- One companion per Source item: a Source with several PDFs gets the text of
  its FIRST PDF access entry (documented, not configurable yet).
- A Source item without an English label has no companion (`null` from
  `CompanionStore::titleForItem`); the maintenance script reports it and the
  route answers 404.
- The Source item route needs no WDQS lookup (the item is known), so the
  large-document table of contents comes straight from the item's
  `table of contents` statement.
- Deploy: extension rsync + php-fpm restart + message blob purge (three new
  i18n keys, en/fr/eo), then
  `maintenance/buildSourceCompanions.php --dry-run` (default scan) and a real
  run to backfill. No vocabulary, seed or LocalSettings change.
- Not covered yet: an on-wiki UI to regenerate a companion. HTML/EPUB → text
  conversion (pandoc) landed in `source-text-conversion.md`; open-licence
  widening of the internal gate and media extraction in `source-media.md`.
- Tests: `tests/Unit/Spec/SourceCompanionTest.php`,
  `tests/Unit/Spec/SourceTextRouteTest.php`, and the `companion_flow` case in
  `tests/e2e/run_source_raw_e2e.py` (item route full text, `/section/2`,
  `/page/2`, the 400 reasons, unknown-item 404, the Source: page URL and the
  range maxima; self-cleaning).
