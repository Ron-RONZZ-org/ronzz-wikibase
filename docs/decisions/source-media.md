# Decision: Source LLM-context media, PDF outline/figure integration and the open-licence gate

- **Status**: Accepted (2026-12-29)
- **Scope**: `librescience.org` — `extensions/EmbeddableContent`
  (`Spec\OpenLicence`, `Spec\SourceMedia`, `Spec\SourcePageMedia`,
  `Spec\SourcePageBreaks`, `Spec\SourceTextRoute`,
  `Spec\SpecialSourceText`, `SourceText\OpenLicenceCheck`,
  `SourceText\MediaStore`, `SourceText\PdfMediaClient`,
  `SourceText\PdfCompanionEnricher`, `SourceText\SourceTextBuilder`,
  `SourceText\PandocConverter`, `EmbeddableContentConfig`,
  `maintenance/buildSourceCompanions.php`, i18n en/fr/eo)
- **Decider**: Rongzhou (`ron@ronzz.org`)
- **Related**: `open-licence-vocabulary.md`,
  `source-llm-context-companion.md`, `source-text-conversion.md`,
  `source-section-markers.md`, `pdf-text-extraction.md`,
  `internal-use-files.md`
- **Service**: the standalone PDF media HTTP service in
  `ronzz-pdf-figures-mcp` (`python -m pdf_figures.media.service`, image
  `Dockerfile.media`), `README.md` §Media service.

## Context

PR #323/#324/#325/#326 gave a Source item one canonical LLM-context
companion (`File:<label> (LLM context).txt`) built from its best text source
in `Spec\SourceTextFormat` tier order, with canonical `/page/` and
`/section/` ranges. Four gaps remained:

1. **The companion's internal gate was stricter than the data**: an access
   entry marked login-only forced the companion to internal-use even when
   the work (or the access-file item) carried an open licence. The instance
   now classifies every open licence `instance of open licence` (PR #325,
   class item **Q5265**), so the gate can ask the data instead of assuming.
2. **A PDF's figures and tables were lost**: the Tika text carries the
   captions but not the images, and its outline headings have no canonical
   section markers (nor does Tika's text carry the outline at all when a
   PDF has one).
3. **Derived media had no canonical home or URL**: an LLM reading the
   companion needs stable media ids (`![Figure 3.2: …](media/fig-3-2)`)
   and a plain-bytes route under the same gate as the companion.
4. **Converted JATS/TEI articles had no page boundaries**: pandoc drops
   `<pb/>` page-break elements, so `/page/N` did not apply.

## Decision

### 1. Open-licence gate (`Spec\OpenLicence` + `SourceText\OpenLicenceCheck`)

- `Spec\OpenLicence` (pure) is the rule: a licence item is open when one of
  its `instance of` targets has the English label `open licence`
  (`isOpenLicenceStatement( $instanceOfQids, $labelByQid, $resolvedClassId )`),
  with the resolved class item id honoured directly as a cheap match (no
  target-item load) — default `Q5265`, overridable via the optional config
  key `openLicenceClass`. A label match still works for any other target
  item whose English label is `open licence`.
- `companionInternal( bool $entryPublic, bool $sourceLicenceOpen, bool $entryLicenceOpen )`
  is the pure gate: **internal iff the derivation access entry is NOT
  public AND neither the work's own `license` statement nor the derivation
  access entry's licence (`$entry['license']`, which `AccessEntries::fromItem`
  fills from the access-file item's `license`, mirroring
  `AccessEntries::licenseOfItem`/`topLevelLicense`) is an open licence.**
- `SourceText\OpenLicenceCheck` is the MediaWiki-bound half: it loads the
  licence item (`WikibaseRepo::getEntityLookup()`, cached per request),
  reads its `instance of` targets (`$config->instanceOfPropertyId()`), reads
  the English labels of those targets (cached per request) and delegates to
  `Spec\OpenLicence`. `SourceTextBuilder::build()` uses it, so the
  companion's `Spec\InternalFile` marker follows the widened gate on every
  build (the maintenance script included).

### 2. Media naming and ids (`Spec\SourceMedia`)

- **Deterministic File title**: `File:<Source en label> media <id>.<ext>`
  (label sanitized by `LabelSanitizer::normalizeForTitle`; an empty label
  yields `File:media <id>.<ext>`). Extensions: `png`/`jpg`/`jpeg`/`webp` for
  images, `txt`/`md` for text blocks (`txt` is the default — already an
  allowed upload extension on every instance).
- **Media id**: `[a-z0-9][a-z0-9._-]*`, max 80 chars (`isValidId`).
  - From a caption, mirroring the service's own rule (`idFromCaption`):
    `Figure 3.2:` → `fig-3-2`, `Table 2.1:` → `tab-2-1`; `Scheme`/`Chart`/
    `Diagram`/`Plate` count as figures; Roman numerals kept (`Figure III` →
    `fig-iii`); a digit-less caption yields `null`.
  - Auto id for an uncaptioned graphic: `fig-p<page>-<ordinal>` /
    `tab-p<page>-<ordinal>` (`autoId`), the ordinal counting the page's
    candidates in service order.
  - `uniqueId()` suffixes a duplicate within one document (`-2`, `-3`, …) —
    the service does not deduplicate ids.
- **`isMediaTitle()`** recognises a prefixed media File name, and
  `mediaIdFromTitle()` / `mediaExtensionFromTitle()` parse it back.
- **Manifest record**: the media File page prose IS its manifest entry —
  `SourceMedia::pageText()` writes `Media id:`, `Kind:`, `Page:`,
  `Caption:`, `Content type:` lines plus the caller's provenance sentence
  verbatim, and `SourceMedia::parsePageText()` reads them back (no extra
  storage). `manifestJson()` serialises a media list keeping only the
  documented keys (`id`, `kind`, `caption`, `page`, `contentType`).

### 3. Media store and the `/media/` route (`SourceText\MediaStore`, `Special:SourceText`)

- `MediaStore::write()` uploads a media companion File (`FileRepo::OVERWRITE`,
  text/bytes content) with the page prose above and the companion's
  `Spec\InternalFile` marker; `read()` returns its bytes and content type;
  `listMedia()` scans the `image` table for `<label base> media %` and
  parses each page's manifest record; `findMedia()` resolves one id;
  `manifest()` returns the documented rows.
- `Spec\SourceTextRoute::parseItemMedia()` recognises the new Source-item
  sub-routes; the existing text routes are unchanged:
  - `Special:SourceText/raw/item/<Qid>/media/` (or `/media`) — the manifest
    as JSON (`application/json; charset=utf-8`);
  - `Special:SourceText/raw/item/<Qid>/media/<id>` — the media bytes with
    its `Content-Type` (`image/png`, `image/jpeg`, `image/webp`, or
    `text/plain; charset=utf-8` for text blocks), `Content-Disposition:
    inline; filename="<id>.<ext>"`, `nosniff`, `private, no-store`, `noindex`.
- **Gate = the companion's gate**: the Qid must resolve, a companion must
  exist (`SourceTextResolver::forItem`), an internal companion requires a
  logged-in session (403 plain text), `read` on the companion page and on
  the media page is checked. A bad id is **400**, an unknown id **404**
  (both plain text).

### 4. PDF media service client + config (`SourceText\PdfMediaClient`)

The service contract actually relied on (from `ronzz-pdf-figures-mcp`,
`src/pdf_figures/media/`, merged):

| Request | Response |
|---|---|
| `GET /healthz` | `{"status":"ok","version":"…","ocr_available":bool}` |
| `POST /v1/outline` with raw PDF bytes, `Content-Type: application/pdf` | JSON array `[{"level":int,"title":str,"page":int\|null}]` |
| `POST /v1/extract?pages=<range>&max_items=<n>` with raw PDF bytes | `{"pages":int,"items":[{"id":str\|null,"kind":str,"page":int,"bbox":[x0,y0,x1,y1],"caption":str\|null,"caption_found":bool,"embedded_raster":bool,"png":"<base64 png>","width":int,"height":int,"dpi":number,"bytes":int}],"next_page":int\|null,"max_items":int,"scanned_pages":[int],"notes":[str]}` |

- Auth: `Authorization: Bearer <token>` only when `pdfMediaToken` is
  configured (the service ignores it when it runs without
  `PDF_MEDIA_TOKEN`). `pdf_figures.media.config` defaults to port `8091`
  (the host loopback `8091` is Kroki on ronzz-linux-server-2), so the
  extension's default is **`http://127.0.0.1:8094`**.
- Transport: a PHP stream context (`file_get_contents` with
  `ignore_errors`), per-request socket timeout from the remaining budget.
  **Every** failure — unreachable service (e.g. CI has none), non-2xx
  (`{"error","message"}` body excerpted), invalid JSON — logs a
  `wfLogWarning` and returns `null`; the builder then writes the text-only
  companion. The token is never logged.
- New optional config keys in the seed-emitted `$wgEmbeddableContentConfig`
  map (all default safely — **no seed change needed to deploy**):
  `pdfMediaUrl` (`http://127.0.0.1:8094`), `pdfMediaToken` (``),
  `pdfMediaMaxSeconds` (300), `pdfMediaMaxFigures` (250),
  `pdfMediaPageWindow` (20), `pdfMediaRequestTimeout` (120).
  **Amendment (2026-12-29)**: the `/v1/extract` page range is bounded to a
  window per request (`pdfMediaPageWindow`, default 20 pages:
  `pages=<start>-<min(start + window - 1, totalPages)>`; the service clamps
  out-of-range page numbers) and each call's timeout is
  `min(remaining budget, pdfMediaRequestTimeout)` — the media service OCRs
  whole scanned pages, so the previous unbounded `<next>-<totalPages>` range
  with `max_items=50` made the wiki client's timeout expire on a 536-page
  scanned book (Q5206: "…/v1/extract?max_items=50 is unreachable; using the
  text-only companion").

### 5. `SourceText\PdfCompanionEnricher` (PDF tier)

Invoked by `SourceTextBuilder::build()` for the PDF tier after the Tika text
is available (options `noMedia`, `noOutline`, `dryRun`, `user`):

1. **Outline → section markers**: `POST /v1/outline`; every entry with a
   page gets the canonical marker `<!-- wb-section:<slug> (<n>) <title> -->`
   inserted at the start of its page block (right after the
   `<!-- wb-page:N -->` marker line); anchor = `SourceSectionMarkers::slug()`,
   title sanitised by `SourceSectionMarkers::sanitizeTitle()`, `n` sequential
   1-based in outline order over the page-bearing entries (entries without a
   page are skipped and consume no number). The text already carrying a
   section marker is left alone.
2. **Figures/tables → media Files + tokens**: `POST /v1/extract` in bounded
   page windows (`pages=<start>-<min(start + window - 1, totalPages)>`,
   `window = pdfMediaPageWindow` default 20; `max_items` = min(50,
   remaining); the call's timeout is `min(remaining budget,
   pdfMediaRequestTimeout)` default 120 s), looping on the service's
   `next_page` (a non-advancing `next_page` stops with a warning) and
   stopping when `pdfMediaMaxFigures` or `pdfMediaMaxSeconds` is exceeded or
   when there is no `next_page` (`truncated` is reported; the service's
   `next_page` pagination means a later run continues, and the next run
   starts from page 1 — existing tokens are a no-op and media Files are
   overwritten, so no resume state is persisted). A failed/timed-out call
   logs a warning and stops, keeping the partial tokens/media written so
   far. Per item:
   - id = the service `id` when valid, else `idFromCaption()`, else the
     auto `fig-p<page>-<ord>` / `tab-p<page>-<ord>`, then `uniqueId()`;
   - the PNG is base64-decoded and saved as a media companion File through
     `MediaStore::write()` with the companion's `internal` flag;
   - the token `![<caption or "Figure on p. N">](media/<id>)` (tables fall
     back to `Table on p. N`; a table keeps the same image token — the
     rendered PNG is an image and the alt text says "Table") is inserted in
     the owning page block — right after the caption's line when
     `caption_found` and the caption text is found verbatim in that block,
     else at the top of the block; a page whose marker is absent gets the
     token appended; an already present token is a no-op. **Tables use the
     image token, not `[[media:<id>]]`** (the token must stay valid
     Markdown).
3. An empty outline, an absent service or any failure leaves the text as
   it was.

`maintenance/buildSourceCompanions.php` gains `--no-media` and `--no-outline`
(diagnostics) and reports the media/outline counts; `--dry-run` counts the
media without writing Files. Provenance sentences are unchanged.

### 6. Page markers from JATS/TEI `<pb>` (`Spec\SourcePageBreaks`)

- A pure two-pass pre/post around pandoc: `injectPlaceholders( xml )`
  replaces every `<pb …>` (self-closing or paired) with the literal token
  `WBPAGEBREAK<n>END` before pandoc runs (a text token survives conversion
  where an XML element may not); `replacePlaceholders( markdown )` turns each
  token back into a canonical `<!-- wb-page:N -->` marker paragraph after
  pandoc. `n` comes from the `n` attribute when it is a positive integer,
  else the next sequential number (1-based).
- `SourceText\PandocConverter::convert()` applies both passes for the JATS
  input format (`PandocCommand::INPUT_JATS`; TEI has no input format and is
  not converted) using a throwaway temp copy of the file; the original is
  untouched.
- **Implemented (2026-12-30)**: EPUB page-list parsing lives in
  `Spec\EpubPageList` + `SourceText\PandocConverter` — EPUB3 nav
  (`<nav epub:type="page-list">`) and EPUB2 NCX (`<pageList><pageTarget>`)
  links are resolved to content document + fragment, `WBPAGEBREAK<N>END`
  placeholders are injected at those anchors in a throwaway zip copy before
  pandoc, and the existing `SourcePageBreaks::replacePlaceholders()` turns
  them into `<!-- wb-page:N -->`. Only positive integer labels are used;
  roman and non-numeric labels are skipped. Inline `epub:type="pagebreak"`
  spans are not parsed yet. Note: OpenStax's Enki EPUB output has only
  `toc`/`landmarks` navs (no page-list), so its companions stay
  section-based.

### 7. i18n

New messages (en/fr/eo): `embeddablecontent-source-media-upload-summary`,
`embeddablecontent-source-raw-media-invalidid`,
`embeddablecontent-source-raw-media-notfound`. No JS consumes them, so no
`extension.json` resource module change.

### 8. Self-cleaning media prune (2026-12-30)

The media companions of a Source are not garbage-collected by a rebuild:
`MediaStore::write()` keys a File by id **and extension**, so a companion
rebuilt from a different source tier leaves the previous tier's files beside
the new ones (a PDF-tier `.png` and a converted-tier `.jpeg` both named
`… media fig-1-1.*`, and ids the new text no longer references). The
manifest then lists every File under the `<label> media ` prefix (600 rows
for 350 referenced ids on the first affected book).

- **Pure selection (`Spec\SourceMediaPrune`)**: `referencedIds()` extracts
  the canonical `![<alt>](media/<id>)` tokens from the companion text (ids
  validated by `SourceMedia::isValidId`); `select()` marks every entry whose
  id is unreferenced stale, and for a referenced id keeps exactly ONE File —
  the newest upload (`img_timestamp` desc, deterministic tie-break by
  extension then File title).
- **`MediaStore::listMedia()` is paged, not capped (2026-12-30)**: the
  `image` listing is read in batches (`LIST_BATCH` = 2000 rows, `ORDER BY
  img_name ASC`, next page `img_name > last`). One fixed `LIMIT 2000`
  silently truncated the manifest and 404'd every id past 2000 on the
  `/media/<id>` route for a large book (Organic Chemistry: 4,537 media);
  the prune also needs the complete list.
- **MediaWiki-bound prune (`SourceText\MediaPruner`)**: reads the companion
  text (`CompanionStore::read()`, or the just-built text passed by the build
  script — the stored companion may lag on a replica), lists the media on the
  **PRIMARY** connection (`MediaStore::listMedia( $source, DB_PRIMARY )`,
  whose entries now carry `timestamp` and `bytes`), applies the pure
  selection and deletes each stale File like `maintenance/deleteBatch.php`
  does (`LocalFile::deleteFile()` + `DeletePage::forceImmediate(true)
  ->deleteUnsafe()`) so binary, File page and delete log stay consistent.
  A Source with no readable companion is skipped untouched; a failed
  deletion is logged at WARNING and counted, never fatal.
- **`maintenance/buildSourceCompanions.php`**: prune is **ON by default**
  after each successful companion write; `--no-prune` disables it;
  `--prune-only` skips building and prunes the selected Source(s) only (the
  one-off cleanup path, honours `--dry-run`). Prune is gated on the build's
  `mediaComplete` flag (`SourceTextBuilder::build()` — false after
  `--no-media`, a convertible text-only fallback, or an unreachable/failed/
  truncated pdf-media run, where `PdfCompanionEnricher` now reports
  `mediaComplete`): a transient extraction failure never deletes the media
  it failed to re-extract. `--dry-run` reports "would prune N stale media
  (X MB), keep K" without deleting.

## Consequences

- A Source with a login-only access entry whose work (or access-file item)
  is `instance of open licence` now gets a PUBLIC companion — the gate reads
  the data, not only the access flag. Re-running
  `maintenance/buildSourceCompanions.php` updates the `Spec\InternalFile`
  marker of existing companions accordingly.
- A PDF-tier companion gains its outline as `/section/` markers and its
  figures/tables as `![…](media/<id>)` tokens backed by media File pages
  served by `Special:SourceText/raw/item/<Qid>/media/<id>`; an LLM can
  enumerate them at `…/media/`.
- A JATS article converted from XML now carries `<!-- wb-page:N -->`
  markers, so `/page/N` ranges work on it.
- **Deploy**: extension rsync + php-fpm restart (three new i18n keys). The
  PDF media service is optional — without it, a companion build logs a
  warning and writes the text-only companion. `pdfMediaUrl` /
  `pdfMediaToken` / `pdfMediaMaxSeconds` / `pdfMediaMaxFigures` /
  `pdfMediaPageWindow` / `pdfMediaRequestTimeout` / `openLicenceClass` are
  optional config keys (defaults apply). Then
  `maintenance/buildSourceCompanions.php --dry-run` and a real run.
- Tests: `tests/Unit/Spec/OpenLicenceTest.php`,
  `tests/Unit/Spec/SourceMediaTest.php`,
  `tests/Unit/Spec/SourceMediaPruneTest.php` (token extraction + stale
  selection/keep-newest rules),
  `tests/Unit/Spec/SourcePageMediaTest.php`,
  `tests/Unit/Spec/SourcePageBreaksTest.php`,
  `tests/Unit/Spec/SourceTextRouteTest.php` (media routes),
  `tests/Unit/SourceText/PdfMediaClientTest.php` (the bounded `pageRange`
  window) and `tests/Unit/EmbeddableContentConfigTest.php` (pdf-media +
  open-licence config). The HTTP client and the MediaWiki-bound glue
  (`MediaStore`, `OpenLicenceCheck`, `PdfCompanionEnricher`) are not
  unit-tested — CI has no media service; a standalone host smoke script
  covers the pure classes and `php -l` the glue.
- Known limitations: an uncaptioned table's auto id uses the `tab` prefix
  and the image token; an outline entry whose page marker is absent from the
  Tika text is skipped; no resume state for a truncated media run; EPUB
  page breaks deferred; the `Special:SourceText` media route is not E2E
  covered (it needs a real upload + companion build).
