# Decision: bound chunked PDF extraction by a wall-clock budget (deadline, split cache, text-layer fast path)

- **Status**: Accepted (2026-12-29)
- **Scope**: `librescience.org` — `extensions/EmbeddableContent`
  (`Pdf\PdfTextExtractor`, `Pdf\PdfPageSplitter`, `Pdf\PdfChunkState`,
  `Pdf\TikaClient`, `Pdf\ExtractionBudget`, `Pdf\ExtractionBudgetException`,
  `Jobs\ExtractPdfTextJob`, `EmbeddableContentConfig`)
- **Decider**: Rongzhou (`ron@ronzz.org`)
- **Related**: `pdf-chunked-extraction.md`, `pdf-text-extraction.md`,
  `pdf-text-extraction-queue.md`, `source-raw-text-endpoint.md`

## Context

The chunked extraction path (ADR `pdf-chunked-extraction.md`) was
unbounded inside one batch. `ExtractPdfTextJob` checked
`pdfChunkWorkerBudget` (240 s) only **between** `PdfTextExtractor::extract()`
calls, never inside `extractRange()`. Per batch it:

1. ran Ghostscript `pdfwrite -dFirstPage -dLastPage` on the whole PDF to
   split out a chunk (a re-encode of a 57 MB scan);
2. sent the chunk to Tika `/tika/html` (OCR auto → Tesseract on a scanned
   page) with a 180 s timeout;
3. on **any** Tika exception halved the range and re-split both halves from
   the original PDF, recursively (depth 8), re-running the whole-PDF split
   for each half.

A 57 MB / 755-page scanned OpenStax PDF (*Psychology 2e*) therefore ran past
the worker's outer `timeout 540` every cron. PHP was killed mid-job: the job
row stayed claimed in the `job` table (the next cron printed "Job queue is
empty"), the chunk state never advanced (`nextPage` stayed 1) and no
extraction ever completed.

Separately, born-digital (text-layer) chunks paid Tika's OCR strategy cost
even though they had no scanned page, and a large PDF could be queued for
automatic extraction with no operational ceiling.

## Decision

### 1. Deadline propagation (`Pdf\ExtractionBudget`)

- `ExtractionBudget` (pure, unit-tested) owns the wall-clock arithmetic over
  a `microtime( true )` deadline: `remaining()`, `expired()`, `hasTimeFor()`,
  `clampTimeout()` and `MIN_SPLIT_SECONDS = 30.0`. `null` means unlimited
  (the maintenance script).
- `PdfTextExtractor::extract()` gained an optional `?float $deadline = null`
  passed through `extractChunked()` → `extractRange()` → the chunk helpers.
  `ExtractPdfTextJob` passes `microtime( true ) + $budget` (the remaining
  worker budget) on every iteration.
- The deadline is checked **before every split**, **after every Tika call**
  (including after the no-OCR pass and after a Tika failure, before
  recursing into halves), and every Tika request's timeout is clamped to the
  remaining budget (`min(configured, remaining)`; at least 1 s because a 0 s
  cURL timeout means "no timeout"). `TikaClient` gained an optional
  per-request `$timeout` that can only shorten the configured timeout.
- On expiry `extractRange()` throws the internal
  `ExtractionBudgetException`; `extractChunked()` catches it and returns
  `status: progress` **with the chunk state untouched** — never `error` — so
  the job acks and the continuation job (or the next cron) resumes from the
  same `nextPage`. A single job run cannot exceed the budget (the 240 s
  budget leaves a 300 s margin under the outer 540 s timeout).

### 2. Halving cost guard

After a Tika failure the range is only halved when the remaining budget
covers at least one more split + Tika call
(`ExtractionBudget::hasTimeFor( $deadline, ExtractionBudget::MIN_SPLIT_SECONDS )`,
30 s); otherwise the failure is treated as budget expiry (progress, state
unchanged). The recursive split for genuine parse failures (HTTP 422) is
kept when time allows.

### 3. Split cache (`<key>.pages-<from>-<to>.pdf`)

`PdfPageSplitter` output is now cached in the chunk state directory next to
the state files: `<key>.pages-<from>-<to>.pdf`, where `key` is the existing
per-PDF state key (`sha1(prefixed title|timestamp|size)`). A cached
non-empty file is reused instead of re-running the splitter, so retries and
halving re-splits no longer re-run the whole-PDF `pdfwrite`. Splits write to
`<cache>.tmp.<pid>` and are renamed into place (a partial write is never
reused). The cache files are removed by `cleanupChunkState()` (glob
`<key>.pages-*`) and whenever the state is reset/invalidated (including a
`--force` re-extraction).

### 4. Optional `qpdf` splitter (`pdfSplitTool`)

`PdfPageSplitter` accepts a split tool: `gs` (default) or `qpdf` (config key
`pdfSplitTool`, default `gs`; an unknown value falls back to `gs`). With
`qpdf` it runs `qpdf --empty --pages <input> <from>-<to> -- <output>`
(object copy, no re-encode) and falls back to Ghostscript when qpdf fails or
is not installed; page counting always uses Ghostscript. The argv builders
(`gsSplitArgs` / `qpdfSplitArgs`) are pure and unit-tested with an injected
runner — no binaries in CI.

### 5. Text-layer fast path (no OCR for born-digital chunks)

`TikaClient::extractPaginatedMarkdown()` gained an OCR strategy
(`TikaClient::OCR_AUTO` default — backwards compatible — and
`TikaClient::OCR_NO`) plus the pure `TikaClient::hasTextLayer()` threshold:
the no-OCR Markdown is kept only when it carries at least
`TikaClient::MIN_TEXT_CHARS_PER_PAGE` (120) non-whitespace characters per
page after stripping HTML comments (the page/section markers) and
whitespace. Otherwise the same chunk is re-extracted with `OCR_AUTO`.

**Tika 4 finding (verified on the host Tika 4.2.0 at `127.0.0.1:9998`).**
The originally proposed `X-Tika-PDFOcrStrategy: no_ocr` header is **silently
ignored**: a scanned one-page probe (`convert` image → PDF) returned the
same Tesseract text with and without the header (and with a bogus value),
matching Tika's migration guide ("the `X-Tika-OCR*` and `X-Tika-PDF*`
header families were removed earlier in the 4.x line"). The documented
Tika 4 alternatives are:

- a **named preset route** — `PUT /tika/preset/<name>/html` — defined in
  `tika-config.json`, no server flag required:
  `"presets": { "no-ocr": { "pages": { "text": "EXTRACT" } } }`;
- per-request config via `POST /tika/config/html` with a multipart
  `config` part, which needs `"server": { "allowPerRequestConfig": true }`.

On the host Tika, `/tika/preset/no-ocr/html` currently answers **404** (no
preset defined) and `POST /tika/config/html` **403** (`allowPerRequestConfig`
is off). The code therefore uses the **preset route**
(`TikaClient::DEFAULT_NO_OCR_PRESET = 'no-ocr'`): the no-OCR call targets
`/tika/preset/no-ocr/html`, and a 404/403 (or any failure) is remembered on
the client (`supportsNoOcr()` / `noOcrFailure()`), logged once per batch by
the extractor and silently degraded to the regular `/tika/html` OCR-auto
extraction for the rest of that batch. With the preset added to
`tika-config.json` the fast path activates without a code change; without
it nothing regresses beyond one cheap 404 probe per batch.

### 6. Automatic-extraction guard (`pdfExtractMaxPages`)

Config key `pdfExtractMaxPages` (default 0 = unlimited). When > 0 and the
PDF's physical page count exceeds it, `PdfTextExtractor::extract()` returns
`status: skip` with the message
`too large for automatic extraction (N pages > limit)` (logged at WARNING,
no job error/retry). `--force` still attempts it; a forced extraction that
already started (chunk state `nextPage > 1`) is allowed to continue across
its continuation jobs.

### 7. Stuck-claim note (operational)

A worker killed mid-job (OOM, a deploy restart, a timeout) leaves its row
claimed in the `job` table; the next job-runner cycles then report "Job
queue is empty" and the PDF is never retried. The deadline propagation above
is the prevention; when it does happen, an operator clears the row (e.g.
`DELETE FROM job WHERE job_cmd LIKE '%extractPdfText%';` on the wiki DB) and
re-enqueues the file (`maintenance/enqueuePdfExtractions.php --scan=500` or a
page re-save). Chunk state in `wfTempDir()/wikibase-pdftext-state-<euid>/`
is safe to delete; a missing state restarts from page 1.

## Config keys (all optional, defaults in code — no seed change)

| Key | Default | Meaning |
|---|---|---|
| `pdfSplitTool` | `gs` | Page-range splitter: `gs` or `qpdf` (`qpdf` falls back to `gs`) |
| `pdfExtractMaxPages` | `0` | Automatic-extraction page cap (`0` = unlimited); `--force` bypasses |

Existing keys (`pdfChunkPages` 25, `pdfChunkTimeout` 180 s,
`pdfChunkWorkerBudget` 240 s, `pdfGsBinary` `gs`) are unchanged.

A sibling bounded-request fix lives in the media enricher (ADR
`source-media.md` §4/§5): `PdfCompanionEnricher::extractMedia()` now
requests a bounded page window per `/v1/extract` call
(`pdfMediaPageWindow` default 20, `min(start + window - 1, totalPages)`)
with a per-request timeout `min(remaining budget, pdfMediaRequestTimeout
default 120 s)`.

## Deploy

- Extension rsync + php-fpm restart + object cache purge (no i18n change).
- Optional: `apt install qpdf` and
  `$wgEmbeddableContentConfig['pdfSplitTool'] = 'qpdf'`.
- Optional (activates the born-digital fast path on Tika 4): add
  `"presets": { "no-ocr": { "pages": { "text": "EXTRACT" } } }` to the host
  Tika config (`/opt/openwebui/tika-config.json`) and restart the Tika
  container.
- Re-enqueue the stuck job after clearing the claimed row (Q5206 / the
  755-page OpenStax scan).

## Consequences

- One job run finishes within `pdfChunkWorkerBudget`; a budget cut returns
  `progress` with `nextPage` intact, so the next cron resumes instead of the
  state staying at page 1.
- Retries and halving reuse cached split chunks (no repeated whole-PDF
  Ghostscript pass).
- Born-digital chunks skip OCR when the Tika `no-ocr` preset is configured.
- Unit tests: `ExtractionBudgetTest`, `PdfChunkStateTest`
  (cache filename), `PdfPageSplitterTest` (qpdf argv + fallback),
  `TikaClientTest` (preset route, text-layer threshold, no-OCR failure
  memory, per-request timeout clamp), `EmbeddableContentConfigTest`
  (`pdfSplitTool`, `pdfExtractMaxPages`). No Tika/gs binary in CI.
