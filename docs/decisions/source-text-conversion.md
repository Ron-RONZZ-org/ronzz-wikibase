# Decision: convert native and convertible source text to the canonical companion

- **Status**: Accepted (2026-12-29)
- **Scope**: `librescience.org` — `extensions/EmbeddableContent`
  (`Spec\SourceTextFormat`, `Spec\PandocCommand`, `Spec\TexSectionMarkers`,
  `Spec\SourceSectionMarkers::insertFromMarkdownHeadings`,
  `SourceText\PandocConverter`, `SourceText\SourceTextBuilder`,
  `EmbeddableContentConfig::pandocBinary`/`pandocTimeout`,
  `maintenance/buildSourceCompanions.php`)
- **Decider**: Rongzhou (`ron@ronzz.org`)
- **Related**: `source-llm-context-companion.md`, `source-section-markers.md`,
  `source-raw-text-endpoint.md`, `pdf-text-extraction.md`,
  `source-archive-page.md` (the pandoc HTML → wikitext precedent)

## Context

PR #324 gave a Source item one canonical LLM-context companion
(`File:<label> (LLM context).txt`) and the `Special:SourceText/raw/item/<Qid>`
route, but `maintenance/buildSourceCompanions.php` only copied an existing
PDF Tika extraction: a Source whose text is Markdown, TeX, HTML, EPUB or a
JATS XML article had no companion at all, and a Source with both a native
text file and a PDF got the PDF's lossy extraction.

## Decision

1. **Tier rule — `Spec\SourceTextFormat` (pure).** A file title/extension
   maps to a preference tier:
   - **1 native**: `.md`, `.markdown`, `.txt`, `.tex`;
   - **2 convertible**: `.html`, `.htm`, `.xhtml`, `.xml`, `.epub`;
   - **3 pdf**: `.pdf`;
   - anything else → `null` (never a text source).

   `choose()` returns the first candidate index of the lowest tier present
   ("best tier first, then the item's statement order"). Native text is the
   author's own bytes, so it always wins over a conversion, which always
   wins over a PDF extraction.
2. **No conversion for native text.** `.md`/`.markdown` and `.txt` are read
   verbatim. A `.tex` file keeps its TeX and gains section comments
   (`Spec\TexSectionMarkers::injectComments`):
   `% wb-section:<anchor> (<n>) <title>` **before** each
   `\part`/`\chapter`/`\section`/`\subsection`/`\subsubsection` (starred
   forms included) at line start. `<n>` is the sequential 1-based number in
   document order; `<anchor>` is the section's `\label{…}` when there is one
   (same line or the following non-empty line), else the heading slug;
   `<title>` is the braced argument with simple TeX markup stripped —
   control sequences and grouping braces dropped, escaped characters
   unescaped, `~` read as a space, `$…$` math kept verbatim — then
   `SourceSectionMarkers::sanitizeTitle`. The marker is a `%` comment (not an
   HTML comment) so the `.tex` companion stays compilable; injection is
   idempotent.
3. **Canonical section markers from Markdown headings —
   `SourceSectionMarkers::insertFromMarkdownHeadings` (pure).** A Markdown
   text that already carries a `wb-section:` marker is returned unchanged
   (never re-marked). Otherwise every ATX heading (`#`…`######`) **outside a
   fenced code block** (` ``` ` / `~~~`) gets a
   `<!-- wb-section:<anchor> (<n>) <title> -->` line immediately before it:
   `n` counts headings 1-based in document order, the anchor is
   `SourceSectionMarkers::slug(heading, n)` — lower-case, runs outside
   `[a-z0-9]` collapsed to `-`, trimmed, max 48 chars, `sec-<n>` when empty —
   and the title is the heading text (trailing `#`s dropped, `--` sanitised).
   Fenced code blocks are skipped so a `# comment` in a shell snippet is
   never a section; everything else is left verbatim.
4. **Converters — `SourceText\PandocConverter` + `Spec\PandocCommand`.**
   - Input format by extension, decided by the pure
     `PandocCommand::inputFormatFor`: `.html`/`.htm`/`.xhtml` → `html`,
     `.epub` → `epub`, `.xml` → **sniff the root element**: JATS
     `<article …>` → `jats`; PreTeXt or any other root → **no format** and a
     clear error (never guess — a wrong assumption yields plausible but
     wrong text).
   - The argv is `[<binary>, --from=<fmt>, --to=gfm+tex_math_dollars,
     --wrap=none, <path>]` — an argv array through `proc_open`, never a
     shell string. GitHub-flavoured Markdown keeps `$…$` maths readable.
   - Binary and timeout come from the extension config: `pandocBinary()`
     (default `/usr/bin/pandoc`) and `pandocTimeout()` (default 120 s),
     mirroring `pdfGsBinary()`; the process is killed on timeout.
   - A non-zero exit, a timeout, unreadable bytes or empty output is logged
     (`wfLogWarning`) and raised as `SourceText\PandocException` carrying a
     one-line stderr excerpt.
   - The converter version is read from `pandoc --version` (first line,
     `PandocCommand::versionFromBanner`, cached per binary) and stated in the
     provenance.
5. **`SourceText\SourceTextBuilder`** is the ONE place that turns a Source
   item into companion text. It walks `AccessEntries::fromItem` file entries,
   tries the best tier first, and falls through candidate by candidate and
   tier by tier when a file is unreadable, empty or fails to convert — a
   single bad file never aborts a run. It returns
   `{text, internal, provenance, tier, fileTitle, mediaCount, outlineCount}`,
   where `internal` is the open-licence gate of `source-media.md` §1
   (internal iff the deriving entry is not public AND neither the work's nor
   the entry's licence is an open licence; `SourceText\OpenLicenceCheck`) and
   `provenance` states how the text was made, never which acquisition route
   the file came through:

   | source | provenance |
   |---|---|
   | `.md`/`.markdown` | `native Markdown` |
   | `.txt` | `native plain text` |
   | `.tex` | `native TeX source (section comments added) — no conversion` |
   | HTML/EPUB/JATS | `Markdown converted from HTML with pandoc 3.1.3` (etc.) |
   | PDF | `Markdown extracted from the attached PDF (Apache Tika)` (+ ` — partial extraction`) |
6. **`maintenance/buildSourceCompanions.php`** switches from PDF-only to
   `SourceTextBuilder`. `--source=Q…` and `--dry-run` are unchanged; the
   default scan now discovers Source items from the newest `--scan=N` PDFs
   with an extraction **and** the newest `--scan=N` native/convertible File
   pages (`SourceTextBuilder::textFileTitles`, per-extension `img_name`
   `LIKE`), each resolved through the WDQS `has access file` reverse lookup.
   A failing candidate logs a warning and the run continues with the next
   tier (ultimately the PDF extraction); it never crashes.

## Consequences

- A Source linking a Markdown/TeX/HTML/EPUB/JATS file now gets a companion,
  and a Source with both native text and a PDF gets the native text.
- Converted companions carry canonical `<!-- wb-section:… -->` markers
  derived from the document's headings, so the existing `/section/N[-M]`
  route, outline and toolbar range maxima work without any change to
  `Special:SourceText`, `SourceTextResolver` or `Hooks`.
- A `.tex` companion is TeX source with `% wb-section:` comments. Those
  comments ARE section markers: `SourceSectionMarkers::parse()` (and
  `hasMarkers()`) recognise the TeX line-comment form beside the HTML
  comment — `% wb-section:<anchor> (<n>) <title>` at the start of a line
  (leading whitespace allowed, title to the end of the line). A TeX companion
  therefore has the same numbered outline and `/section/N[-M]` slices as a
  Markdown one, and the marker line is kept in the slice as before. The two
  forms may be mixed in one text; a `% wb-section:` mid-line is not a marker.
- New optional config keys `pandocBinary` and `pandocTimeout` in the
  seed-emitted `$wgEmbeddableContentConfig` map; both default safely, so no
  seed change is required to deploy. The host must have pandoc installed
  (`pandoc` 3.1.3 present on ronzz-linux-server-2; CI's dev stack installs
  pandoc for the Source-archive flow).
- Deploy: extension rsync; then
  `maintenance/buildSourceCompanions.php --dry-run` and a real run. No
  vocabulary, seed, i18n or LocalSettings change.
- Page markers: JATS `<pb>` elements now become canonical
  `<!-- wb-page:N -->` markers via the pure `Spec\SourcePageBreaks` pre/post
  pass around pandoc (`source-media.md` §6). **Amendment (2026-12-30)**:
  EPUB page-list markers (`Spec\EpubPageList` + `PandocConverter` placeholder
  pass) and media extraction from converted documents
  (`Spec\ConvertedMediaMarkdown` + `SourceText\ConvertedMediaEnricher`:
  pandoc `--extract-media`, media Files via `MediaStore::write`, canonical
  `![…](media/<id>)` tokens) are implemented. Still deferred: EPUB
  pagebreak-span markers, and an on-wiki button to regenerate a companion.
  Open-licence widening of the internal gate and PDF media extraction landed
  in `source-media.md`.
- Tests: `tests/Unit/Spec/SourceTextFormatTest.php`,
  `tests/Unit/Spec/PandocCommandTest.php`,
  `tests/Unit/Spec/TexSectionMarkersTest.php`, the
  `insertFromMarkdownHeadings` and TeX-marker parsing/slicing/outline cases
  in `tests/Unit/Spec/SourceSectionMarkersTest.php`, and the pandoc settings
  cases in `tests/Unit/EmbeddableContentConfigTest.php`. No pandoc binary is
  needed in CI: only the pure argv/format classes are unit-tested.
