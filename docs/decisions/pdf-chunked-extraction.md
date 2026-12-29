# Decision: chunked Tika extraction for large PDFs

- **Status**: Accepted (2026-12-28)
- **Scope**: `Pdf\PdfTextExtractor`, `Pdf\PdfPageSplitter`, `Pdf\PdfChunkState`,
  `Jobs\ExtractPdfTextJob`, `maintenance/extractPdfText.php`
- **Decider**: Rongzhou (`ron@ronzz.org`)
- **Related**: `pdf-text-extraction.md`, `pdf-text-extraction-queue.md`,
  `source-raw-text-endpoint.md`, `pdf-extraction-budget.md` (bounded runs:
  deadline propagation, split cache, text-layer fast path, page cap — a
  later amendment to this decision)

## Context

Large scanned PDFs never got extracted text. Tika's parse context is capped
at 5 minutes (`totalTaskTimeoutMillis: 300000` in
`/opt/openwebui/tika-config.json`), so a request for the whole PDF returns
HTTP 422 after ~315–327 s (observed on *Metamathematics of Computer
Programming* and the *Peer-Produced Peer Learning* thesis). The 82.5 MB /
536-page *Physical Fluid Dynamics* (Q5206) was also never queued: it was
uploaded through the AddSource access-file path, which deliberately skips
job enqueueing to avoid aborting the form, and the 2026-12-27 backfill ran
before the upload.

## Decision

1. **Chunk large PDFs** with Ghostscript (`gs`, `PdfPageSplitter`): count
   pages via `runpdfbegin pdfpagecount` and split each batch with
   `-dFirstPage/-dLastPage -sDEVICE=pdfwrite` using `proc_open` argv arrays
   (no shell interpolation). PDFs above `pdfChunkPages` (default 25) take
   the chunked path; smaller PDFs — and environments without `gs` (CI) —
   keep the existing one-shot extraction unchanged.
2. **Resumable state** (`PdfChunkState` + temp files under
   `wfTempDir()/wikibase-pdftext-state-<euid>/`): the next physical page,
   total pages, batch size and partial flag live in JSON; accumulated
   page-delimited Markdown lives in a sibling `.md` file. Each batch is
   renumbered to absolute physical pages via
   `PageDelimitedMarkdown::offsetMarkers()`. A per-PDF `flock` prevents two
   concurrent batches; the state key includes the PDF timestamp/size so a
   replaced PDF restarts extraction.
3. **One batch per `PdfTextExtractor::extract()` call** returning
   `status: progress` until the last batch, then uploading/linking the
   companion and returning `ok`. `ExtractPdfTextJob` loops batches within
   `pdfChunkWorkerBudget` (default 240 s, under the 540 s worker timeout)
   and pushes a continuation job (`removeDuplicates`) when a batch budget
   ends; a Tika error returns false so the runner retries with state
   intact. `maintenance/extractPdfText.php` loops until done.
4. **Per-batch failure split**: `extractRange()` recursively halves a batch
   on `TikaException` (down to a single page), so one slow page does not
   fail the whole book; a single-page failure still errors.
5. **Config** (optional `$wgEmbeddableContentConfig` keys, code defaults):
   `pdfChunkPages` (25), `pdfChunkTimeout` (180 s), `pdfChunkWorkerBudget`
   (240 s), `pdfGsBinary` (`gs`).
6. **AddSource/UpdateSource uploads now enqueue normally**:
   `UploadHooks::onUploadComplete` no longer skips accessupload / source
   form POSTs, and `PdfTextExtractor::reconcileSourceExtractions()` enqueues
   with `source` => the Source item id (or attaches an existing companion's
   qualifier immediately). `enqueuePdfExtractions.php --scan=N` stays the
   repair/backfill tool for pre-queue files.

## Consequences

- An 82 MB 536-page scan progresses in 25-page batches (about 22 batches),
  saved between job runs; a cron cycle can drain several batches within the
  240 s budget. Q5206 requires the backfill enqueue after deploy.
- No LocalSettings or vocabulary change; Ghostscript must be installed on
  the host (it is: `/usr/bin/gs` 10.02.1). CI without `gs` keeps the old
  one-shot path, so the integration queue tests are unchanged.
- Unit tests: `PdfPageSplitterTest`, `PdfChunkStateTest`,
  `PageDelimitedMarkdownTest` (`offsetMarkers`), `AccessEntriesTest`
  (update statement reconciliation keeps unchanged statements and preserves
  the server-managed `extracted text` qualifier for same-file metadata
  changes, drops it for a changed file).
