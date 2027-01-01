# AGENTS.md — extensions Agent Instructions

## Summary

The custom MediaWiki extensions of ronzz-wikibase: **LibreScienceTools**
(D3 + issue #7: embeddable quotation/code/math content, external-authority
entity creation, embed skin, toolbar gadget), **WikibaseCitation** (D4:
citation formatting from Wikibase statements) and **LanguageBar** (the
automatic `{{Languages}}` static-translation bar on content pages). All are
standalone extensions — never forks of Wikibase.

Plus **GeoGebra** (a standalone house extension, not vendored): interactive
GeoGebra worksheets — upload a `.ggb` and embed it with
`[[File:name.ggb|600px]]`. A `ggb` media handler emits a **sandboxed,
cross-origin `<iframe>`** served from the cookie-less `ggb.librescience.org` player
origin; the GeoGebra app is installed per environment by
`tools/install-geogebra.sh` (non-commercial-licensed, never committed). See
`GeoGebra/AGENTS.md` + `../docs/decisions/geogebra.md`.

Plus **CSVTable** (a standalone house extension): upload a `.csv` and embed
it with `[[File:data.csv]]` — a `text/csv` media handler renders the parsed
file as a `<table class="wikitable csv-table">` (the GeoGebra pattern, but
server-side HTML with no assets). Every cell is escaped; size/row/column
caps degrade to an error notice. See `CSVTable/AGENTS.md` +
`../docs/decisions/csv-table-embed.md`.

Plus **InteractiveSvg** (a standalone house extension):
`{{#interactive-svg:File.svg|300px|center|Caption}}` inlines an uploaded SVG
whose `inkscape:label` hotspot/bubble groups are interactive, with
image-style width/alignment options, an animation-style caption row (Open
full size + File page + the automatic credit) and a ResourceLoader module
carrying the existing DOMPurify-based sanitiser and hotspot wiring. See
`InteractiveSvg/AGENTS.md` + `../docs/decisions/interactive-svg.md`.

Plus **Pyodide4MediaWiki** (a standalone house extension): a code block marked
with `class="pyodide"` (typically a `<syntaxhighlight lang="python"
class="pyodide">`) gains a Run button and an output panel and executes Python
**in the reader's browser** via Pyodide (CPython/WASM) — no server execution.

Plus **Portal** (a standalone house extension): the public Libre Science
surfaces — `Special:Browse` (server-rendered category browser, roots =
unparented non-hidden categories, permission-filtered listings),
`{{#portal-home:}}` (home search + random "May we suggest"), and the
`{{#page-icon:...}}` page/category icon mechanism (`wb_page_icon` page
property; uploaded `File:` icons or `Module:Icon` catalog names; content pages
fall back to the literally first article image). See `Portal/AGENTS.md` +
`../docs/decisions/public-portal.md`.

Plus **ThemeToggle** (a standalone house extension): a sun/moon quick toggle
next to the Vector 2022 Appearance menu. It writes the skin's own
`vector-theme` client preference (logged-in users via `action=options`,
anonymous users via `mw.user.clientPrefs`) and toggles the same
`skin-theme-clientpref-*` classes as the Appearance menu — no filter-based
dark mode, no separate palette. See `ThemeToggle/AGENTS.md` +
`../docs/decisions/vector-2022-theme-toggle.md`.
The distribution is installed per environment by `tools/install-pyodide.sh`
(pinned core + sha256-checked wheels, gitignored) and served from the wiki's
own origin. See `Pyodide4MediaWiki/AGENTS.md` +
`../docs/decisions/pyodide4mediawiki.md`.

Plus **FindReplace** (a standalone house extension): `Special:FindReplace`
— per-occurrence find/replace with a case-aware replacement (`number
sequence` → `scalar sequence`, `Number sequence` → `Scalar sequence`, `NUMBER
SEQUENCE` → `SCALAR SEQUENCE`), a fuzzy score, single-page mode for logged-in
editors and multi-page mode for administrators (applied synchronously up to
20 pages, job-queued above; save failures reported; "Done." is a success
box). It reuses the vendored **ReplaceText** engine (`extensions/ReplaceText`,
see its `VENDORED.md`) for its case-sensitive search path, and declares
`ResourceFileModulePaths` so its ResourceLoader module actually loads. See
`FindReplace/AGENTS.md` + `../docs/decisions/findreplace.md`.

Plus **MoveCategory** (a standalone house extension wrapping ReplaceText):
`Special:MoveCategory` — sysop category rename (`movecategory` right) with a
dry-run preview, category-page move **without** a redirect, ReplaceText-style
wikitext rewrites through the `moveCategory` job queue (`Template:` included
by default), and a persisted batch/status page (`Special:MoveCategory/<id>`).
It keeps vendored ReplaceText unmodified and reuses its `Search` query; the
two `movecategory_*` tables are created by `update.php` or the extension's
`maintenance/installSchema.php`. See `MoveCategory/AGENTS.md` +
`../docs/decisions/movecategory.md`.

Plus **CloudflarePurge** (a standalone house extension): purges a file's **unversioned** `/images/…` URL (original + renditions) from Cloudflare after an upload. The wiki's own media URLs are versioned and safe; this covers hand-typed links and API clients, which otherwise see the previous revision for the 14-day `immutable` TTL. Best-effort: a missing token leaves the hook inert and a failed purge never fails the upload. See `CloudflarePurge/AGENTS.md` + `../docs/decisions/cloudflare-purge.md`.

Plus **vendored third-party** extensions: **DPLforum** (the forum — see
`DPLforum/VENDORED.md` for provenance and `../docs/decisions/forum-dplforum.md`
for the choice rationale), **InputBox** (the `<inputbox type=create>`
thread-creation field on forum boards — `InputBox/VENDORED.md`) and
**LabeledSectionTransclusion** (named-section transclusion for the review
rubric: `{{#lst:}}` / `{{#lsth:}}` and `<section begin/end>` markers —
`LabeledSectionTransclusion/VENDORED.md` and
`../docs/decisions/section-transclusion.md`). They are
upstream code copied into this repo (the instance deploy model), NOT
house-written extensions: do not modify their `src/`/`includes/` without a
documented reason; treat upgrades as re-vendoring the upstream commit.
DPLforum registers the `Forum:` (110) / `Forum_talk:` (111) namespaces via
its `extension.json` and provides the `<forum>` parser tag + `#forumlink`;
boards and threads are ordinary wiki pages.

Plus a **vendored third-party** cookie consent extension: **CookieConsent**
(v2.2.0, GPL-2.0-or-later, patched — see `CookieConsent/VENDORED.md` and
`../docs/decisions/cookie-consent.md`): GDPR/CNIL notice with Accept all /
Reject all / Manage preferences, 180-day consent and refusal cookies, and the
footer "Manage cookie preferences" link. Only the `preference` category is
enabled; geolocation is off.

Plus a second **vendored third-party** extension: **Diagrams** (integrated
diagram rendering — see `Diagrams/VENDORED.md` for provenance and
`../docs/decisions/diagrams.md` for the choice rationale). Same rules:
upstream code, do not modify, upgrade = re-vendor. It provides the `<uml>`
(PlantUML), `<graphviz>` and `<mscgen>` tags rendered **server-side** by
local binaries — apt `graphviz`/`mscgen` plus the **pinned PlantUML jar**
from `tools/install-plantuml.sh` (NOT the apt `plantuml` package: Ubuntu
noble's 1.2020.2 predates PlantUML security profiles), running under the
**SANDBOX** profile (no local-file access, no URL fetching) — and the
`<mermaid>` tag rendered **client-side** by the bundled mermaid.js. Rendered
SVG/PNG files are cached in the wiki file store under `images/diagrams/`
(per-source-hash). The config lives in `dev/config/Extensions.php` /
production LocalSettings (`$wgDiagramsDefaultFormat = 'svg'` +
`$wgDiagramsLocalCommands['plantuml'] = 'env PLANTUML_SECURITY_PROFILE=SANDBOX /usr/local/bin/plantuml'`).

Plus a third **vendored third-party** extension: **SimpleMathJax** (inline
LaTeX math — see `SimpleMathJax/VENDORED.md` for provenance and
`../docs/decisions/inline-latex-math.md` for the choice rationale). Same
rules: upstream code, do not modify, upgrade = re-vendor. It typesets
`$…$` (inline) / `$$…$$` (display) / `<math>…</math>` **client-side** with
**MathJax 4.1.3**, served locally (`$wgSmjUseCdn = false`) from
`extensions/SimpleMathJax/resources/MathJax/` with its NewCM font data under
`resources/MathJax/fonts/chtml/` — the ~22 MB tree is **not committed**;
install it per environment with `tools/install-mathjax.sh` (two pinned,
sha256-checked npm tarballs), on the host of a dev/CI checkout before the
stack boots and on the server after rsync. v4.1.3 (not v3) fixes the
CHTML stretched-extender bug that hid `\overline`/`\underline` at some zoom
levels and in Firefox print (`mathjax/MathJax#2701`, `#2795`, `#3357`); the
extension's JS sets `output.font`/`fontPath` and exports the accessibility
defaults through `options.menuOptions.settings`: enrichment on (the
prerequisite for the menu's Speech/Braille/Explorer items), speech/Braille
off by default (no ~9× speech-attribute HTML growth), assistive MathML on;
readers opt in from the MathJax contextual menu. `$wgSmjUseChem = true` also
loads `[tex]/mhchem` for `$…$` prose, so `\ce{}`/`\pu{}` work on classic
pages. The server never
builds HTML from the TeX (inert `[math]…[/math]` markers for the tags; `$…$`
content is plain escaped page text), so the XSS surface stays server-side
inert. KaTeX renders the structured math-snippet items (`Special:AddMath`
→ `{{#content:}}`), now at **0.19.1** with the official **mhchem** contrib
(`\ce`/`\pu`); the two engines coexist by decision
(`docs/decisions/math-rendering-engine.md` — MathJax stays for classic pages
because it is the accessibility renderer).
**Local patch (2026-09-04, `fix/math-quote-guard`):** the vendored copy
carries one documented modification — an `InternalParseBeforeLinks`
quote-guard (`SimpleMathJaxQuotes` + `onInternalParseBeforeLinks`) that
protects `''`/`'''` (TeX primes: `y''`, `f'''(x)`) inside `$…$`/`$$…$$` math
from MediaWiki's wikitext italics/bold parsing (which otherwise inserts
`<i>`/`<b>` inside the delimited text and breaks MathJax's closing-delimiter
search). Prose `''italic''` is untouched. **Paragraph-break stop
(2026-09-27):** the guard's delimiter search now stops at a blank line —
MathJax scans each DOM text node, so a delimiter never pairs across a
paragraph break; without it an *unbalanced* delimiter (`$$1 amu=…$` on the
`Atom` page) swallowed whole paragraphs and protected their prose
`'''bold'''` (rendered literally, the `Atom#Elements` regression). See
`SimpleMathJax/VENDORED.md` §Local patch; the same change is proposed
upstream (jmnote/SimpleMathJax PR #66) — drop the patch on re-vendor once
upstream merges it.
**Multiline display math (2026-09-28):** a second documented patch
(`SimpleMathJaxMultiline`, same `InternalParseBeforeLinks` handler, runs
first) wraps a DISPLAY span whose content carries a **top-level `\\`** in
`\begin{gathered}…\end{gathered}` — MathJax renders a top-level `\\` as a
space, not a line break, so `$$a \\ b$$` collapsed to one line (the
`Logical_proof` report). A `\\` inside an environment or braced group is
left alone (those already break lines). The same pass strips **per-line
leading blanks** from display spans: a wikitext line starting with a space
is core's preformatted-text marker (`<pre>`), which splits the `$$…$$` span
across block elements and stops MathJax rendering (the `Sandbox:Temp`
report). **Tagged equations (2026-10-22):** a top-level `\tag{…}` forces the
wrapper to `\begin{gather}…\end{gather}` instead — MathJax permits `\tag`
only in a taggable OUTER environment and errors with "`\\tag` not allowed in
gathered environment" inside `gathered` (the `Cubic_spline_interpolation`
report). See `SimpleMathJax/VENDORED.md`.

Plus a fourth **vendored third-party** extension: **Scribunto** (Lua modules,
`extensions/Scribunto/`). The unmodified tree from the
`wikibase/wikibase:mw1.46.0` image — see `Scribunto/VENDORED.md`. It provides
the **`mw.svg` SVG library** (MediaWiki 1.45+) behind `Module:Icon` /
`Template:Icon`; `mw.svg` output is an `<img>` in secure animated mode (no
page CSS/`currentColor`), so theme-adaptive toggle chrome uses a CSS mask
instead (`Template:Hidden proof` → `.wb-hidden-proof` → `MediaWiki:Common.css`).
Dev/CI load Scribunto with the `luastandalone` engine (`/usr/bin/lua`, Lua
5.1); production installs `php-luasandbox` and uses the `luasandbox` engine
(see `RonzzIT:Deployment/Wikibase`). Do not modify the vendored tree: upgrade
by re-vendoring the matching MW release.

## Purpose and Expected Behavior

### LibreScienceTools

- **Partial-title typeahead (2026-12-28)**: `action=titlesuggest` (`Api\ApiTitleSuggest` + `Search\TitleSuggestionSearch` + pure `Search\TitleSuggestionRanker`) runs a permission-filtered CONTAINS `LIKE '%term%'` over `page_title` in the reader's namespaces (entity namespaces excluded), ranked exact > prefix > contains; `resources/searchclient/searchClient.js` uses it instead of prefix-only `action=opensearch`, and Portal's `ext.portal.searchsuggest` wires it to the home-page / `Special:Browse` search form. See `docs/decisions/search-title-suggestions.md`.
- **LLM context toolbar + dual-track math renderer (2026-12)**:
  - **Canonical Source-level LLM-context companion + Source-level raw route (2026-12-29)**: `Spec\SourceCompanion` is the ONE pure naming rule — `File:<Source item en label> (LLM context).txt` (`.txt`, already upload-allowed), found by name (no item, no sitelink); `SourceText\CompanionStore` reads/writes it (File page prose = the caller's provenance verbatim, internal-use mirrored via `Spec\InternalFile`) and `SourceText\SourceTextResolver::forItem()` returns `{text,title,internal}` (today only the companion; pandoc/media converters land there later); `Spec\SourceTextRoute` splits `raw/item/<Qid>` from `raw/File:…` and reuses `SourceTextSuffix`; `Special:SourceText` gains the **item route** `Special:SourceText/raw/item/<Qid>[/page/N[-M] | /section/N[-M]]` sharing ONE `composeRaw()` with the File route (same citation, headers, ranges and 400 reasons; companion's own internal-login + `read` gate); `Hooks::sourceRawTextInfo` points `wbLLMContextUrl` at the item route (range maxima from the companion text) when the companion exists, else keeps the PDF-file route; `maintenance/buildSourceCompanions.php` (`--source=Q…`, default PDF scan, `--dry-run`) writes the companion from the access file's Tika extraction (first PDF entry wins; internal iff that entry is not public). See `docs/decisions/source-llm-context-companion.md`.
  - **Source section markers + `/section/` ranges (2026-12-29)**: `Spec\SourceSectionMarkers` parses `<!-- wb-section:<anchor> (<n>) <title> -->` and the equivalent TeX line comment `% wb-section:<anchor> (<n>) <title>` (at line start, leading whitespace allowed — the form `Spec\TexSectionMarkers` writes into a native `.tex` companion), builds the numbered outline and slices blocks (marker line kept); `Spec\SourceTextSuffix` parses `/page/N[-M]` and `/section/N[-M]` and reports `both`/`number`; `Pdf\SourceRawTextView` prepends the outline and serves section slices; `SpecialSourceText::executeRaw` routes it; `Hooks::wireLLMContext` sets `wbLLMContextPageRangeMax` + `wbLLMContextSectionRange( Max)`; `llmcontext.js` shows `(Max: N)` and reason-specific errors. See `docs/decisions/source-section-markers.md`.
  - **Source text conversion pipeline (2026-12-29)**: `Spec\SourceTextFormat` (pure) classifies a file title into tiers — 1 native (`.md`/`.markdown`/`.txt`/`.tex`), 2 convertible (`.html`/`.htm`/`.xhtml`/`.xml`/`.epub`), 3 PDF (`.pdf`), else `null` — and `choose()` picks the first candidate of the best tier (statement order within a tier). `Spec\TexSectionMarkers::injectComments()` inserts `% wb-section:<anchor> (<n>) <title>` before every `\part`/`\chapter`/`\section`/`\subsection`/`\subsubsection` (starred) line, anchor from the section's `\label{…}` (same or next non-empty line) else the heading slug, title with TeX markup stripped and `$…$` math kept (that TeX comment form is parsed by `SourceSectionMarkers` like the HTML-comment marker, so a `.tex` companion has the same outline and `/section/` ranges). `SourceSectionMarkers::insertFromMarkdownHeadings()` adds the canonical `<!-- wb-section:… -->` markers before ATX headings outside fenced code blocks (no-op when the text already has a marker), anchor = `SourceSectionMarkers::slug()` (≤48 chars, `sec-<n>` fallback). `Spec\PandocCommand` builds the argv `[binary, --from=<fmt>, --to=gfm+tex_math_dollars, --wrap=none, path]`, maps `.html`/`.htm`/`.xhtml`→`html`, `.epub`→`epub`, `.xml`→`jats` only when the root element is JATS `<article` (PreTeXt/unknown → null, never a guess), and parses the `pandoc --version` banner; `SourceText\PandocConverter` runs it via `proc_open` with `pandocBinary()`/`pandocTimeout()` (config, defaults `/usr/bin/pandoc` and 120 s), kills on timeout and throws `SourceText\PandocException` with a stderr excerpt (logged). `SourceText\SourceTextBuilder::build()` tries tier 1 (read, `.tex` comments) → tier 2 (pandoc + heading markers) → tier 3 (`PdfTextExtractor::read`), falling through candidate/tier on failure, and returns `{text,internal,provenance,tier,fileTitle}` (`internal` iff the deriving access entry is not public; provenance `native Markdown`/`native plain text`/`native TeX source (section comments added) — no conversion`/`Markdown converted from HTML with pandoc 3.1.3`/`Markdown extracted from the attached PDF (Apache Tika)`). `maintenance/buildSourceCompanions.php` uses the builder; its scan also covers the newest `--scan=N` native/convertible File pages (`SourceTextBuilder::textFileTitles`) beside the PDFs with an extraction. See `docs/decisions/source-text-conversion.md`.
  - **Source LLM-context media + open-licence gate (2026-12-29)**: `Spec\OpenLicence` (pure) is the open-licence rule (`instance of` → a target whose English label is `open licence`, the resolved class item `Q5265`/config `openLicenceClass` matched directly); `SourceText\OpenLicenceCheck` (per-request cached item/label loads) is the companion gate — **internal iff the deriving access entry is NOT public AND neither the work's `license` statement nor the access-file entry's licence is an open licence** — used by `SourceTextBuilder::build()`. `Spec\SourceMedia` (pure) owns the media companion naming `File:<Source en label> media <id>.<ext>` (png/jpg/webp images, txt/md text), id validation `[a-z0-9][a-z0-9._-]*`, caption→id (`Figure 3.2`→`fig-3-2`, `Table 2.1`→`tab-2-1`), auto ids `fig-p<page>-<ord>`/`tab-p<page>-<ord>`, `isMediaTitle`/`mediaIdFromTitle`, the File-page manifest record (`pageText`/`parsePageText`/`manifestJson`); `Spec\SourcePageMedia` (pure) inserts outline `<!-- wb-section:… -->` markers at page-block starts and `![caption](media/<id>)` tokens (at the caption when found in the block, else the block top). `SourceText\MediaStore` writes/reads/lists the media Files (companion `InternalFile` marker, `FileRepo::OVERWRITE`); `Special:SourceText/raw/item/<Qid>/media/` returns the manifest JSON and `…/media/<id>` the bytes with the right `Content-Type`, under the companion gate (internal + anon → 403; bad id 400; unknown 404). `SourceText\PdfMediaClient` talks to the `ronzz-pdf-figures-mcp` media service (`POST /v1/outline` → `[{level,title,page}]`, `POST /v1/extract?pages=&max_items=` → `{items:[{id,kind,page,bbox,caption,caption_found,png,…}],next_page,pages}`; optional Bearer `pdfMediaToken`; every failure logs a warning → text-only companion) with config `pdfMediaUrl` (default `http://127.0.0.1:8094`), `pdfMediaToken`, `pdfMediaMaxSeconds` (300), `pdfMediaMaxFigures` (250), `pdfMediaPageWindow` (20), `pdfMediaRequestTimeout` (120); `SourceText\PdfCompanionEnricher` adds the PDF outline as section markers and saves each rendered figure/table PNG as a media File + token (batch loop honouring the budget/cap, `truncated` reported; **each `/v1/extract` call is a bounded page window** `pageRange()` `pages=<start>-<min(start+window-1,totalPages)>` with timeout `min(remaining budget, pdfMediaRequestTimeout)` — the old unbounded `<next>-<totalPages>` range timed out on a 536-page scanned book because the service OCRs whole pages; a failed/timed-out call logs a warning and keeps the partial media). `Spec\SourcePageBreaks` turns JATS/TEI `<pb>` elements into `<!-- wb-page:N -->` markers around pandoc (EPUB page-list **deferred**); `maintenance/buildSourceCompanions.php` gains `--no-media`/`--no-outline`. See `docs/decisions/source-media.md`.
  - **Self-cleaning Source media prune (2026-12-30)**: a tier switch (PDF `.png` → converted `.jpeg`) leaves the old extension beside the new one, and ids the new companion no longer references linger in the media manifest. `Spec\SourceMediaPrune` (pure) extracts the canonical `![…](media/<id>)` tokens and selects the stale entries (unreferenced ids; duplicate extensions of a referenced id except the newest upload — tie-break extension then title). `SourceText\MediaPruner` (MW-bound) reads the companion text (or the just-built text), lists media on `DB_PRIMARY` (`MediaStore::listMedia($source, DB_PRIMARY)`; entries now carry `timestamp`/`bytes`) and deletes each stale File via `LocalFile::deleteFile()` + `DeletePage::deleteUnsafe()` (skips a Source with no readable companion; failures logged + counted). `maintenance/buildSourceCompanions.php` prunes **by default** after each successful write (`--no-prune` off; `--prune-only` = prune selected Sources without rebuilding; honours `--dry-run`), gated on `SourceTextBuilder::build()['mediaComplete']` (false after `--no-media`, a text-only fallback, or an unreachable/failed/truncated pdf-media run; `PdfCompanionEnricher` now reports `mediaComplete`). `MediaStore::listMedia()` is paged on `img_name` (`LIST_BATCH` 2000-row batches) instead of one fixed `LIMIT 2000`: a >2000-media book (Organic Chemistry, 4,537) otherwise truncated the manifest and 404'd ids past the cap. See `docs/decisions/source-media.md` §8.
  - **Source LLM context APA citation (2026-12-28)**: `Spec\SourceCitation` resolves the Source item and calls `WikibaseCitation.CitationEngine` (`apa`/`text`); `Pdf\SourceRawTextView` prepends the citation above the `This document has N pages.` header for full, TOC-only and `/page/N[-M]` responses (`Special:SourceText::executeRaw`), `Hooks::onRawPageViewBeforeOutput` prepends it to the fallback Source: page `?action=raw&templates=expand` body, and the Source page sets `wbLLMContextCitation` so **Prompt snippet** copies `<citation>\n\nReference: <url>`. See `docs/decisions/llm-context-source-raw.md`.
  - **Access-gated LLM context tokens + File: media link (2026-12-29)**:
    `Spec\LLMContextToken` is the stateless HMAC-SHA256 token (`wbllmtoken`,
    payload resource key + owner uid + expiry + 128-bit nonce; resource keys
    `page:<PrefixedTitle>` / `item:<Qid>`; TTL `LibreScienceToolsLLMContextTokenTtl`
    default 1800 s; secret `LibreScienceToolsLLMContextSecret` or
    domain-separated fallback to `LibreScienceToolsMediaAuthSecret`).
    `Hooks::wireLLMContext` mints one only for access-gated resources
    (anonymous cannot `read` the page, internal-use File: page, or an
    internal Source raw companion/PDF) when the viewer is registered with
    access, exposing `wbLLMContextToken` + `wbLLMContextTokenValidity`;
    `resources/llmcontext.js` appends `wbllmtoken` to every copied URL (after
    any `/page/`/`/section/` suffix) and shows the hint
    "Access link valid for {lifetime}". `LLMContextGate::onBeforeInitialize`
    (the `BeforeInitialize` hook) verifies the token on the allow-listed
    read-only raw endpoints only (`action=raw` on the bound page,
    `Special:SourceText/raw/item/<Qid>[/page|/section|/media]` and
    `raw/File:<name>[/media]`), re-checks the owner's `read` right and
    delegates the request context user to the owner so Lockdown / core /
    internal-file gates pass. `Spec\LLMContextHeader` builds the HTML-comment
    header prepended to `action=raw&templates=expand` (token + validity +
    scope + `curl` examples on tokenized access-gated fetches; on File:
    pages a `Media:` link — canonical versioned file URL for public files,
    token-gated `Special:SourceText/raw/File:<name>/media` for internal-use
    files; ordinary public pages stay header-free, plain `action=raw`
    byte-identical). `SourceTextRoute::parseFileMedia` +
    `SpecialSourceText::executeRawFileMedia` serve the original bytes of a
    File page under the same gate; `SourceRawTextView` gained an optional
    `$accessBlock` (token/validity/examples after the citation on tokenized
    responses). See `docs/decisions/llm-context-access-token.md`.
  - **Self-service LLM context (`LlmContext` module + `action=llmcontext`, 2026-12-29)**: `includes/LlmContext/` is the shared domain layer — pure `LlmContextRequest`/`LlmContextRange`/`LlmContextResult`/`LlmContextError`/`LlmContextException`/`PageExpansion`, MW-bound `LlmContextLocator`, `PageContextComposer`, `SourceContextComposer`, `LlmContextService` (wired as `LibreScienceTools.LlmContextService`). `Hooks::wireLLMContext`, `RawPageViewBeforeOutput` and `Special:SourceText` are thin adapters over it. `action=llmcontext` (`title` or `item`, `pagefrom`/`pageto`, `sectionfrom`/`sectionto`, `section`, `media`) serves the same text under the API session's read rights (no `wbllmtoken`), returning `llmcontext: {kind,title,text,contentType,url,citation?,pageCount?,sectionCount?,media?}` or `llmcontext-<reason>` errors. See `docs/decisions/llm-context-mcp.md`.
  - `Hooks::wireLLMContext` (every existing non-Special page) sets `wbLLMContextUrl` (`?action=raw&templates=expand` with recursive `<ref>` citation expansion in `RawPageViewBeforeOutput` via `Spec\NestedRefExpansion`; `Special:EntityData/<id>.json` on `Item:`/`Property:`, whose content models reject `action=raw` with HTTP 415) and `wbLLMContextToolbar` (`file`/`embed`/`content`), and loads `resources/llmcontext.js` + `llmcontext.css`; the "Copy LLM context" dropdown copies **Link only** (the URL), **Full text** (the fetched expanded wikitext/entity JSON) or **Prompt snippet** (`Reference: <url>`) at toolbar order `llmContext = 55`. See `docs/decisions/llm-context-toolbar.md`.
  - Math renderer preference `wb-math-renderer` (`katex` default / `mathjax`): logged-in user option (`GetPreferences` api pref), anonymous cookie after preference consent (or `?wbmath=` temporary). Appearance toggle in `resources/mathrenderer.js`; `onSimpleMathJaxResourceModules` selects `ext.libreScienceTools.contentmath` (KaTeX; `resources/contentmath.js` mirrors SimpleMathJax delimiters/macros + mhchem and renders both `#mw-content-text` and the Vector 2022 Contents sidebar `#vector-toc`/`#toc` so heading math typesets in the TOC) vs the SimpleMathJax default, skipping renderers on no-math pages; `\label`/`\eqref`/`\ref`/`\unicode` pages fall back to MathJax (`smj-katex-incompatible`). KaTeX right-click menu (`resources/mathmenu.js`) offers Show/Copy TeX code. See `docs/decisions/dual-track-math-rendering.md`.
  - `extensions/CookieConsent/` (vendored + patched) provides the cookie notice: Reject all, 180-day `given`/`denied` consent cookies, only the `preference` category enabled; anonymous ThemeToggle and math renderer cookies are gated on `cookieConsent.isConsentGiven('preference')`. See `docs/decisions/cookie-consent.md` and `extensions/CookieConsent/VENDORED.md`.
  - **"Edit metadata" view action (2026-12)**: `Hooks::addEditMetadataAction` renders one generic `editmetadata` / `ca-wb-editmetadata` action next to Edit on every existing non-Special/non-talk/non-entity page: media namespaces → UpdateAnimationInfo/UpdateMediaInfo, `File:` → Special:UpdateFile (even without an item), sitelinked pages → `updateTargetForItem($id, true)` (the class's `Special:Update*`, else the `Item:Q…` page). The File: title-toolbar **Update metadata** button is retired (`wbUpdateBasicInfo*` / `updatebutton` NS_FILE wiring + `libresciencetools-update-metadata` message removed). See `docs/decisions/edit-metadata-action.md`.
  - **"Copy URL" view action (2026-12)**: `Hooks::addCopyUrlAction` inserts `copyurl` / `ca-wb-copyurl` immediately before `history` in `$links['views']` on every page with a View history action; its `href` is `Title::getFullURL()` and `resources/copyurl.js` intercepts plain clicks to copy that canonical URL (modified/middle clicks keep the link). See `docs/decisions/copy-url-action.md`.
- **Media namespaces (2026-12)**: the `Animation:` item/credit machinery is
  now descriptor-driven. `Media/MediaNamespace` + `MediaNamespaceRegistry`
  describe each media namespace (`animation`, `geogebra`); `Media/MediaCredit`,
  `Flow/MediaItemWriter|MediaItemCreator|MediaPageMover|MediaFlowService|MediaFieldMap`,
  `Spec/SpecialUpdateMediaInfo` and `Api/ApiAddMediaInfo|ApiAddMediaInfoFields`
  implement the generic layer. The legacy `Animation*` classes are thin
  compatibility wrappers/subclasses, and `Special:UpdateAnimationInfo` /
  `action=addanimation` keep working. The seed emits `mediaClasses`
  (`animation`/`geogebra`) + `geogebraClasses` and adds the
  `GeoGebra worksheet` class; `animationClasses` remains for older instances.
  See `../docs/decisions/media-namespace-registry.md`.
- **Entity-mode API modules (the MCP contract, `includes/Flow/` + `includes/Api/`)**: the
  Add* flows are also exposed as write API modules for machine clients (bot sessions,
  the MCP embeddable tools): `action=addsource` (citation sources), `action=addspecialcontent`
  (quotation/math/code-snippet), `action=addsemanticentity` (person/software/collective/
  fictional-character/other) — each with a read-only `-fields` discovery sibling
  (`action=addsource-fields`, …) reporting the accepted fields, required-on-create rules
  and resolved property ids. The field contracts live in `Flow/SourceFieldMap`,
  `Flow/SpecialContentFieldMap`, `Flow/SemanticEntityFieldMap` (one publisher per flow —
  the MCP tools and the discovery endpoints read them, so the "webpage rejects authors
  yet demands one" drift of 2026-08-30 cannot recur); the pipelines live in the
  `Flow/*FlowService` classes (pure PHP, unit-tested): validation (field whitelist,
  agent-class authors, parent exists + right class, date/URL/duration formats),
  book-excerpt year/authors/description inference, payload handling (math delimiter
  stripping, backslash-escaping), label derivation (person given/family,
  fictional-character suffix), collectiveClass preset resolution, no-clobber update
  (`qid`), and classic-page + sitelink creation via `Flow/ClassicPageCreator`. The
  browser forms keep their own field vocabulary and browser-only steps (external-authority
  search, URL-first metadata fetch, content review, image/file uploads); delegating the
  forms' statement building to the services is a documented follow-up.
- **Canonical field contract (`extensions/LibreScienceTools/contract/field-contract.json`)**:
  `Flow/FieldContract` aggregates the three `Flow/*FieldMap` classes into a versioned
  JSON document; `maintenance/emitFieldContract.php` writes it (a PURE script — the maps
  carry no MW dependency), and `tests/Unit/FieldContractTest` fails if the committed file
  is not the exact projection of the maps. The API modules' `fieldParams()` now derive
  from the maps (`ApiAddSource`/`ApiAddSpecialContent` return `FieldMap::ALL_FIELDS`;
  `ApiAddSemanticEntity` returns `SemanticEntityFieldMap::apiParamFields()` = `ALL_FIELDS`
  minus `API_TYPED_FIELDS`/`pageKind`) — no hardcoded copy, so the `note` (advertised by
  `addspecialcontent-fields`, dropped by the write module) and `alias` (advertised,
  dropped) drifts cannot recur; `statements` is no longer a flow field (it was advertised
  for `other` but never accepted). Downstream clients consume the artifact: the MediaWiki
  MCP server pins a verbatim copy and generates its embeddable add tools' schemas from it.
  Web-published field lists (`action=*-fields`) and the JSON share one emitter, so the
  discovery contract and the write path cannot disagree.
- **Dataset manifest contract (`extensions/LibreScienceTools/contract/dataset-manifest.schema.json`)**:
  `Spec/DatasetSchema` (manifest) + `Spec/DatasetSqlSchema` (DDL) are the single definition;
  `maintenance/emitDatasetContract.php` (a PURE script) emits the manifest/envelope/validation-report schemas, the store field
  map (`dataset-store-fields.json`), the envelope example and `sql/dataset-schema.sql`
  (the `wb_dataset_*` DDL). `tests/Unit/DatasetSchemaTest` fails if any committed file
  drifts. The same files are pinned verbatim in `mediawiki-mcp-server` (TypeScript
  projection) and `ronzz-pdf-figures-mcp` (extractor builder + `jsonschema` test); the
  extractor returns `{ manifest, validation_report, manifest_path }` and the MCP
  `embeddable-dataset-upsert` forwards it unchanged. The wiki side lives in
  `Store/` (`DatasetStore`, `DatasetManifestValidator`, `DatasetItemWriter`,
  `DatasetPageRenderer`, `DatasetApplyService`), `Api/ApiDataset*`,
  `Jobs/DatasetApplyJob`, `ParserFunctions/Dataset*`, the `Dataset:` namespace
  (2018/2019), the seed vocabulary (`data table`, `review status`,
  `extraction method` + properties/preseed) and
  `maintenance/installDatasetSchema.php`. See
  `docs/decisions/curated-dataset-store.md`.
- **Vocabulary manifests** (`manifests/`: `properties.csv`, `classes.csv`,
  `languages.csv`) + `maintenance/importVocabulary.php` — the D1 importer.
  Includes the issue-#7 ExternalId authority + citation-metadata properties
  and agent/work classes.
- **D3 renderers** (`includes/Content/`): QuoteRenderer, CodeRenderer,
  MathRenderer + FragmentSanitizer (XSS boundary).
- **Surfaces**: `Special:Embed` (bare-fragment embeds through a minimal
  `embed` skin; vendored KaTeX + highlight.js for math/code),
  `api.php?action=embed`, oEmbed, and the content pages
  (`Special:AddQuotation` / `AddCodeSnippet` / `AddMath` — all-language
  quotation input, `describes`/`implementation of` subject fields,
  code language combobox, math KaTeX preview + delimiter auto-strip,
  redirect-to-created-item). The AddMath preview strips delimiters
  IDENTICALLY to the submit path: `MathRenderer::stripDelimiters` (and the
  `contentformpreview.js` mirror) trim surrounding whitespace before the whole-string
  wrapper match, and the preview renders with `throwOnError: true` so a
  malformed expression shows the TeX renderer's error message
  (`.wb-form-preview-error`) instead of a red span whose message is only a
  tooltip.
- **Math Content format (ADR
  `docs/decisions/addmath-free-wikitext.md`)**: `Special:AddMath` /
  `Special:UpdateMath` carry a **Content format** radio toggle (KaTeX default /
  Wikitext) below Content, with the short help "Parse the content as wikitext
  instead of LaTeX". Choosing Wikitext stores the payload verbatim
  (`contentIsWikitext` marker property = `yes`, string — the instance has no
  boolean datatype) and parses it as wikitext (tables, links, `$…$`) by
  `ContentRenderer` / `{{#content:}}` instead of KaTeX; the live preview
  switches from KaTeX to `action=parse`. The field key stays
  `contentIsWikitext` (values `katex`/`wikitext` in the form; `1`/`''` in the
  flow), and the API/MCP flow accepts the same field. Choosing KaTeX removes
  the marker via the Update form's snapshot clear.
- **Content sources inferred from `#cite` refs (ADR
  `docs/decisions/content-source-refs.md`)**: a
  `<ref>{{#cite:Q…}}</ref>` in a math payload / `note` / `preNote` or a
  quotation payload / translation adds the cited item to the item's `source`
  statements (`Spec\ContentSourceRefs` + `SpecialContentFlowService`, internal
  `inferredSource` key). On create it satisfies the quotation author-or-source
  rule; on update it is additive (existing sources are preserved unless the
  form provides its prefilled `source`). Backfill:
  `maintenance/backfillContentSourceRefs.php --qid=Q4747` (dry-run default;
  `--apply` writes).
- **Issue #7 external authorities** (`includes/Fetch/`): provider layer
  (Wikidata hub + dblp SPARQL, OpenAlex, Crossref, Open Library, ORCID —
  SSRF-allowlisted) driving `Special:AddPerson` / `AddSource` /
  `AddCollective` (login-gated, search → select → review → create, manual
  fallback, detailed candidates incl. descriptions + a "see record details"
  link to the canonical authority page; `Special:AddSource` also searches by
  author — free-text name or Wikidata Q-ids via a mode toggle). Page LOADS
  are not login-gated (bot-password sessions are API-only by MW design) —
  the search/manual SUBMIT handlers enforce login (the external-fetch /
  item-creation abuse surface). **A 404/410 on an identifier/hub lookup is a
  "not found", not a warning** (`ProviderClient::isNotFound`): a missing
  ISBN/DOI/VIAF yields an empty result (the cascade falls through to the next
  provider; the caller's own no-results message stands) instead of surfacing
  the raw "OpenLibraryProvider: HTTP 404 from …" text on the search page
  (the AddSource report). **Relevance ranking (2026-11-05)**:
  `Fetch/RecordRanker` sorts the merged records before the 10-result cap
  (exact title → prefix/subtitle → substring → all tokens in order → all
  tokens → partial, stable provider-order tie-break), so a later provider's
  exact title beats an earlier provider's loose matches. Author-only searches
  keep provider order; title-scoped author searches rank by the title.
  **Dev/CI fixture replay (2026-12-30)**: `Fetch/FetchHttpClientFactory`
  replaces the live rate-limited cURL client with `Fetch/FixtureHttpClient`
  when `$wgLibreScienceToolsFetchFixtureDirectory` is set (dev config defaults
  to replay from `extensions/LibreScienceTools/fixtures/fetch/`; production
  leaves it empty for live calls). Replay serves recorded provider JSON and
  throws loudly on a missing fixture; record mode delegates live and writes
  `fetch-fixtures.json` (the CI `record_fetch_fixtures` workflow_dispatch
  artifact). Provider parsing remains covered by the mocked unit tests and
  live smoke by `tools/fetch-smoke.php`.
- **Special:AddSoftware (issue #26)**: FOSS item + `FOSS:` page + sitelink;
  entity-combobox facts (developer/license/OS/user-interface/has-use,
  multi-value), programming language via the shared lexer combobox,
  validated URL facts (website, repository, documentation URL), optional
  logo upload (local file or pasted URL → `File:<Name>-logo.<ext>`, `image`
  statement + rendered in the FOSS infobox), `beforeCreate` hook on the
  base class for pre-creation side effects. Preseeded vocabulary
  (`manifests/preseed.csv` + seed `preseed` phase): common operating
  systems, FOSS licenses and user interfaces classified under their parent
  classes.
- **FOSS:/Software: page split (ADR `docs/decisions/foss-software-page-split.md`)**:
  the classic page for a software item is a **FOSS:** page when its license
  qualifies as free/open-source, a **Software:** page otherwise — the
  review/manual form carries a **Page kind radio** (defaulting from the
  license: ANY chosen license classified `instance of` the new
  `free software license` class → FOSS:; **no license, or an unresolved
  harvested label, now defaults to Software:** — the Q2721 correction
  (2026-11-05); a missing license never implies FOSS. The AddSoftware
  license field is required on create, with an **Unknown license** opt-out;
  the preseed gains a `Proprietary` license item). The preseed license rows
  gain a **`foss` flag** (the
  FSF/OSI line — everything except the CC BY-NC*/ND* variants) and the seed
  classifies `foss`-flagged licenses `instance of` BOTH `software license`
  (the license-combobox class) and `free software license` (re-classifying
  existing items idempotently); the seed emits `fossLicenseClasses`
  (`LibreScienceToolsConfig::fossLicenseClasses()`). The base-class page
  machinery reads record-aware `pageNamespaceForRecord()` /
  `pageTemplateForRecord()` (default = the old `pageNamespace()` /
  `pageTemplate()` contract), so create, update-heal and update-rename all
  honor the per-record kind; `Software:` (NS 2016/2017) mirrors the FOSS
  namespace in dev config + production LocalSettings, `Template:Software`
  mirrors `Template:FOSS`. `Special:UpdateSoftware` recomputes the kind
  from the updated license and **moves** the page across namespaces on a
  flip (`renameClassicPage` derives the old title from the sitelink);
  `action=addsemanticentity` kind=software accepts an optional `pageKind`
  (default = license) via the shared `SoftwarePageKind` helper;
  `tools/backfill_classic_pages.py` accepts `{"software": true}` ns-map
  entries resolved per item (`--license-property` +
  `--software-license-ids`). **The item CLASS follows the page kind**: a
  FOSS: page writes `instance of` → `free and open-source software`, a
  Software: page writes `instance of` → the new plain **`software`** class
  (`softwareClasses` config, Q7397-aligned) — a non-FOSS item never carries
  the FOSS class. The class is written by `SemanticEntityFlowService` from
  the record's `pageKind` (a flow field in `SemanticEntityFieldMap`, not a
  statement), resolved by the form's `beforeCreate` / the API module before
  statement building.
- **Classic pages for Person/Source/Collective (issue follow-up, ADR
  `docs/decisions/pages-and-fields.md`)**: the AddSoftware page machinery
  (afterCreate → sitelink → `complete/<id>` finalize) moved into the base
  class; `Special:AddPerson` creates a `Person:` page (Template:Person),
  `Special:AddCollective` a `Collective:` page (Template:Collective),
  `Special:AddSource` a `Source:` page with a per-class template
  (Book/ScholarlyArticle/Website/Song/Film/Video/YouTubeChannel/
  YouTubeVideo/Webpage/BookExcerpt). **bookExcerpt gets a `Source:` page too**
  (Template:BookExcerpt) since 2027-01 — it was previously page-less ("part
  of a book"), which left book excerpts without an item-backed prose mention
  (LW8); the page links the parent book through `part of`.
  Namespaces Person (2010/2011), Source (2012/2013), Collective (2014/2015),
  Software (2016/2017 — the non-FOSS software pages, see the FOSS:/Software:
  split bullet) in dev config + production LocalSettings. **Classic-page
  toolbar parity (ADR `docs/decisions/classic-page-toolbar.md`)**: a classic
  page sitelinked to an item renders the SAME action toolbar as the item's
  Item: page — `Hooks::wireItemToolbar` (reached via the site-link store)
  loads the embed/citation gadget (the item id rides `wbEmbedItem`, because
  on a classic page `wgTitle` is the page title, not the Q-id), the "Update
  basic information" / "Edit content" button (class → `Special:Update*`) and
  — for source classes — the "Copy internal citation" button.
- **AddPerson lifecycle fields**: VIAF/ISNI search (Wikidata-hub-only),
  day-precision date of birth/death + a "This person is deceased" toggle
  revealing the death fields; `personProperties` config section (P569/P19/
  P570/P20-aligned + the OSM external-id keys). The label field is gone
  (issue #35): the label is the full name, auto-derived from given/family
  (`primaryLabel`); a harvested label-only candidate keeps its label. The
  search `name` box autofills the manual form as given/family (every word
  except the last = given, last word = family — pure `NameSplitter`).
  **OpenAlex author names** (`OpenAlexProvider::mapAuthors`) are split the
  same way from `display_name`: OpenAlex author objects carry no structured
  given/family, and an author with no Wikidata Q-id is never hub-harvested,
  so without the split the review form's name fields were blank (the
  `A5083194223` report).
- **AddPerson places live in OpenStreetMap (osm-places, ADR
  `docs/decisions/osm-places.md`)**: the place-of-birth/death fields are OOUI
  comboboxes (cssclass `wb-osm-combobox`) wired by `resources/osmsuggest.js`
  to the **Nominatim search API browser-first** (CORS-open, per Nominatim's
  client-side guidance; the server never proxies search-as-you-type), picking
  a suggestion fills the field with the canonical **`node|way|relation/<id>`**
  value (the formatter URL `https://www.openstreetmap.org/$1` dereferences
  it). The statements write the NEW external-id properties `place of birth
  (OSM)` / `place of death (OSM)` (manifest + `personProperties` config keys
  `placeOfBirthOsm`/`placeOfDeathOsm`); the item-typed P19/P20 properties
  stay in the vocabulary but the forms no longer write them (production had 0
  statements — no migration). **Harvested Wikidata place LABELS are
  auto-matched on Nominatim at harvest-on-pick** (`NominatimProvider`, fixed
  host allowlist + the shared rate limiter at Nominatim's 1 req/s minimum,
  invoked from `SpecialAddPerson::harvestContent`): a top match prefills the
  field AND renders the fetch-match-confirm [Yes, that's right] / [No, let me
  correct] banner (the portrait-license pattern); no match → the "External
  record: {place} — search OpenStreetMap to confirm" hint (`-osm-hint`
  messages); a stored id (the Update flow) prefills unchanged, no banner.
  Server-side `OsmPlace::isValidId` gates the submitted value — a raw place
  NAME is a form error in `beforeCreate`, never a silent drop.
  `Template:Person` renders the OSM rows (`{{#statements:place of birth
  (OSM)}}` / `…(OSM)}}`) as openstreetmap.org links, matching the
  VIAF/ORCID/ISNI row pattern.
- **AddSource bookExcerpt**: optional chapters (new string property,
  P2635-aligned) + volume fields; blank description auto-generates as
  "Pages a-b (Volume c) of {book}"; blank year/authors infer from the
  parent book's `date`/`attributed to` statements. The class picker says
  "Source type" + "Continue". Persistence fixes: the description is stored
  as the item's en term and the year as a `date` statement (both were
  discarded before).
- **Special:AddSource class-first (issue follow-up, ADR
  `docs/decisions/class-first-addsource.md`)**: the root page is a class
  picker routing to class-scoped subpages (`/<classKey>`, `/<classKey>/manual`,
  `/<classKey>/<token>[/review/<i>]`). Per-class search and review fields;
  child classes (`bookExcerpt→book`, `webpage→website`,
  `youtubeVideo→youtubeChannel`) require an existing parent-class item
  (entity combobox + "import it yourself" link, server-side validated) and
  auto-write a `part of` statement. Every class that exposes authors requires
  ≥1 author entity (agent-class validated → `attributed to` statements); the
  legal texts (legalCase/legislation/bill/treaty) expose none — the
  court/jurisdiction carry the attribution. `website`/`webpage`/
  `bookExcerpt` are manual-only classes. Duration is entered as
  `(HH):MM:SS` and stored as seconds in the `quantity`-datatype property.
  YouTube import (Data API v3, key deploy-injected + IP-restricted, never
  in the repo): name search capped at 10, URL lookups exact-only.
- **Zotero/CSL-aligned source classes + class-scoped comboboxes (ADR
  `docs/decisions/zotero-source-classes.md`)**: sixteen new source classes
  (newspaper/magazine article, conference paper, report, document, thesis,
  manuscript, patent, legal case, legislation, bill, treaty, interview, map,
  presentation, dataset) plus the `publisher` / `scholarly journal` domain
  classes. New properties: `court` (P4884), `territorial jurisdiction (OSM)`
  + `(label)` (the place-of-birth OSM shape — Nominatim combobox + hidden
  label, `{{#osm-place:jurisdiction}}`), `case number`, `patent number`
  (P1246), `report number`, `legislation number`. The seed emits a
  `domainClasses` map, and every entity combobox is now **class-scoped**
  (with a union fallback where the vocabulary class has no items yet — see
  the 2026-10-21 follow-up: publisher = publisher + agent classes, journal =
  scholarly journal + source classes):
  `action=entitysearch` takes a `classes=Q…|Q…` filter (over-fetch + PHP
  `instance-of` filter, bounded), the shared `Fields\OOUIComboboxField` emits
  `data-wb-classes`, `Fields\EntityCombobox` is the one builder (the four
  license implementations collapse into `licenseSpec()`), and
  `EntityClassFilter` is the one `instance-of` helper. Legal classes omit
  authors; the citation source-type map gains the CSL types.
- **AddSource Wikidata search is class-scoped (ADR
  `docs/decisions/addsource-class-scoped-search.md`)**: the seed emits
  `sourceClassSearchClasses` (form class key → Wikidata QID list; `book` =
  `Q571` + `Q7725634` literary work, deliberately not `Q47461344` written
  work, which contains video games). `WikidataWorkProvider` implements
  `ClassFilteredWorkProvider`; title search uses the Wikidata MWAPI SPARQL
  service joined to `P31/P279*`, author searches add the same class clause.
  `ProviderClient` passes the scope only to that provider — OpenLibrary/
  OpenAlex/Crossref results stay unfiltered because they are already
  class-appropriate. `LibreScienceToolsConfig::sourceClassSearchClasses()`
  validates the list and falls back to the single aligned QID on a config
  emitted before this key.
- **AddSource round 4 — optional fields, multi-value jurisdiction,
  international marker, `text` class (ADR
  `docs/decisions/addsource-improvements.md`)**: (a) **title is the ONLY
  required field** — `SourceFieldMap::requiredOnCreate()` drops `authors`
  (kept: `parent` for the child classes); the form's `authors` `required`
  flag, `SpecialAddSource::validateAuthors` and
  `SourceFlowService::validateAuthors` validate only supplied ids, so a text
  of unknown authorship creates. (b) **Territorial jurisdiction is
  MULTI-value**: the legal texts' combobox takes a comma-separated list of
  OSM ids, the hidden label sibling stores a JSON map `{id: display name}`
  (legacy plain labels still render, attached to the first id), and
  `Spec/JurisdictionList` (pure, unit-tested: `segments`/`allValid`/`split`/
  `labels`/`encodeLabels`/`links`) is the one helper shared by the form's
  `beforeCreate`, `SourceFlowService::statementSpecs`, the
  `{{#osm-place:jurisdiction}}` renderer and the Update prefill; one
  `territorial jurisdiction (OSM)` statement per id + one JSON `(label)`
  statement. (c) **International marker**: new **string** property
  `international` (marker value `yes`; Wikibase 1.46 has NO boolean
  datatype — a boolean claim stores but fails to serialize) + a per-class
  checkbox on legalCase/legislation/bill/treaty that REPLACES the
  jurisdiction (hidden + cleared server-side, localized "International" in
  the rendered cell); the form always manages the checkbox (an unchecked
  submit emits an empty spec — an update removes the stale marker; switching
  on update removes stale jurisdiction statements via empty-array specs).
  (d) **`text` catch-all class** (Q234460-aligned,
  manual-only, `Source:` page → `Template:Text`, CSL `document`). (e) The
  **`Special:AddSource/treaty/manual` `TypeError` 500 fix**:
  `SpecialAddExternalEntity::createItemAndRedirect()` and
  `onDuplicateCreateSubmit()` now return `bool|string` (a form-error string
  is a valid HTMLForm callback result); a regression E2E posts a 5-digit
  `wpissuedYear` and asserts the form-error page. **Re-seed required** (new
  class + property + config map); `Template:Text` is a content-creation
  deploy task.
- **AddSource publisher is entity-only (issue #35)**: book/scholarlyArticle
  take the publisher as an entity combobox (item-typed `publisher (entity)`
  property, P123-aligned) — no free-text mode. A harvested STRING publisher
  resolves to an existing item by exact label, otherwise shown as context
  with a "create the item first" hint. The legacy string `publisher`
  property is no longer written; `tools/migrate_string_publishers.py`
  converts existing string statements (find-or-create publisher item →
  entity statement → remove string statement; `--dry-run`/`--verify`).
- **Multi-access editor (Nov 2026, replaces the single accessMode field)**:
  the AddSource/UpdateSource access section is a repeatable list
  (`resources/accesseditor.js` + hidden `accessEntries` JSON): zero-to-many
  entries, each URL or file. URL entries are always public and can optionally
  fetch and archive their text content; file entries upload locally or fetch
  from a URL through `action=accessupload` (`AccessUploadHelper`), with a
  per-entry licence (public) or "No public access" (internal; the card status
  reads "internal", stored as `access status = login`). The
  "Add access" control is an OOUI `ButtonWidget` mounted by the editor JS
  (never a raw `<button>`), the dialog's type/file-source radios are
  `RadioSelectInputWidget` **`options`** (not `items` — the latter is silently
  ignored and yields an empty value), and the save handler validates the
  chosen source client-side (file required for an upload, http(s) URL for a
  fetch) and sends the API's `file`/`url` mode before `action=accessupload`.
  The legacy single-access fields remain accepted as a fallback for API/older
  forms.
  Storage (Nov 2026 access-file entities): a file entry creates/reuses a
  sitelinked `access file` item (`AccessFileItemCreator`: `instance of access
  file`, `file` = File: URL, `license`) and the source writes `has access
  file` (item-valued) with `access status` + `language` qualifiers. A URL
  entry keeps `access URL` with `access status`, `language` and `archived
  text` (the `Source:<label>/archivedText[/n]` title). Legacy `file` URL
  statements remain readable (deduped by file title) and are written only
  when the access-file vocabulary is absent. The license combobox in the
  dialog is the classic entity combobox; language defaults to the source
  language. `{{#source-access:}}` groups files by extension (`PDF: en|fr`).
  `tools/backfill_access_files.py` migrates legacy `file` statements. The
  seed manifests/config map gained `has access file` + `access file`
  (re-seed required). The UpdateSource "I will update the resource access
  instructions" gate is **removed** — the editor is always visible; an empty
  list clears the access statements.
  **Machine clients (ADR `docs/decisions/mcp-access-files.md`)**: the
  field contract gains an append-only `accessFile` object on `action=addsource`
  (one `File:` page per call; `internal` defaults the licence to the seeded
  "All rights reserved", public requires a licence Q-id; a file already
  linked is a no-op). `Spec/AccessFileRequest` normalizes it; `ApiAddSource`
  then runs `AccessEntries::validate` → `applyFileMarkers` →
  `resolveFileItems` → `addStatements` (append, never the form's
  replace-list `accessEntries`). The MCP `embeddable-add-citation-source`
  tool runs create → `accessupload` → attach so an OWUI chat attachment can
  become a source's access file; the OWUI fork's `list_chat_files` builtin
  supplies the stored path.
- **AddSource/Source: access rendering (multi-access)**: `{{#source-access:}}`
  lists the visible entries as `url1 | pdf | epub` links (URLs numbered,
  files labelled by extension); with a language, file groups render
  `PDF: en|fr` (each code links to its `Special:SourceFile`) and URL entries
  render `url1: en`. Every link `target=_blank`. Login-only
  entries are omitted for anonymous readers and the cell appends
  "Login to view additional access modes"; logged-in readers see every
  entry, and the parser cache is bypassed when hidden entries exist.
  `{{#source-archive:}}` reads each URL entry's `archivedText` qualifier
  (plus the legacy `/archivedText` subpage) and joins the existing archives.
  Archived subpages are created per entry after create/update
  (`SourceArchive::createAt`; `/archivedText`, `/archivedText/2`, …).
- **Source: access row + Special:SourceFile (follow-up, ADR
  `docs/decisions/add-flow-followup-2.md`)**: the `{{#source-access:}}` parser
  function (magic word `sourceaccess`, spelling `source-access`, en/fr/eo)
  renders the "Access" infobox cell of a Source: page from the sitelinked
  item's statements — `file` (linked to `Special:SourceFile?item=<Q>&file=<File:`
  `title>`), else `access URL` (clickable link), else localized "N/A" — with
  the item registered as a parser-cache dependency (the WikibaseCitation
  `addTemplate` pattern). `Special:SourceFile` renders a self-hosted PDF
  iframe preview (no PdfHandler needed), the licence from the item's
  `license` statement (label + licence-text URL), and a download button gated
  on a required licence-acceptance checkbox (server-side; login-gated submit,
  public load). The 4 access-field templates that create pages
  (Book/ScholarlyArticle/Song/Film) gain `| Access || {{#source-access:}}` on
  the wiki.
- **Internal-use access files (ADR `docs/decisions/internal-use-files.md`)**:
  the AddSource/UpdateSource access field gains a **“No public licence
  (internal use only)”** checkbox (`internalUse`, shown for `file`/`download`).
  It hides the licence field, removes the licence requirement and records the
  seeded **“All rights reserved”** licence (a `software license` preseed row;
  resolved by label, never a hardcoded Q-id). The file is gated to logged-in
  readers without a PHP request per image: `Spec\InternalFile` writes a marker
  at `<markerDir>/images/<hash>/<name>` and sets a short-lived signed
  `wb_media_auth` cookie; nginx checks the marker with `stat()` and the cookie
  with `secure_link`. Public files have no marker and are untouched. Direct
  `thumb.php`/`img_auth.php` are blocked (the 404 thumb handler calls the
  script through FastCGI), so the gate cannot be bypassed. Anonymous readers
  get the copyright message + login link on the File: page (description stays
  visible), `Special:SourceFile` and `[[File:…]]` (an `ImageBeforeProduceHTML`
  placeholder; internal files disable the parser cache). Logged-in readers
  keep the normal File: page, embeds, thumbnails and the preview/download.
  Config: `$wgLibreScienceToolsMediaAuthSecret`,
  `$wgLibreScienceToolsMediaMarkerDirectory` (outside the web root),
  `$wgLibreScienceToolsInternalFileCategory`. The marker root is outside the
  web root; `maintenance/syncInternalFileMarkers.php` rebuilds it from the
  category after a restore. The page-flow E2E covers the app side;
  `--media-gate` additionally verifies the production nginx gate.
- **Entity descriptions up to 2000 chars (follow-up)**: the term store's
  `wbt_text.wbx_text` column is widened to `VARBINARY(2000)` (production ALTER
  + a CI step after first-boot install) and
  `$wgWBRepoSettings['string-limits']['multilang']['length']` is raised to
  2000 (production + dev config). The shared `multilang` limit applies to
  labels/aliases too at the storage level, but the Add* forms keep the label
  field at 250 (page titles) and raise only the description field
  (`descriptionFieldSpec` maxlength 2000).
- **Class selection moved to the review step (follow-up)**: the search
  selection step dropped its "Class" field (it only picks the record); the
  review step's class field (pre-selected by the harvest inference) is where
  the class is chosen. **The chosen class is propagated to the semantic flow**
  (`withChosenClass()` hook on the base class, overridden by
  `SpecialAddCollective` to set `collectiveClass`) — before, the browser
  form's generic `class` value never reached the shared service and every
  collective was saved as `instance of: organization` (the Q2019 report).
- **AddSource language field group (ADR
  `docs/decisions/source-language-field.md`, revised 2026-10-06)**: the
  original single `language` combobox (which also drove the term language) is
  now a **field group** on the AddSource review/manual forms (all non-law
  classes) and `Special:UpdateSource`:
  - **`language`** — the PRIMARY source language, a combobox over the committed
    **ISO 639 catalog** (`data/iso639.csv`, generated from the ISO 639-2
    registration authority / LoC list by `tools/generate_iso_language_fields.py`:
    639-1 + 639-2/B + 639-2/T), labelled `"{code} — {English name}"` so it
    partial-matches the 2/3-char code AND the English name, plus an **Other**
    option revealing the free-text `otherLanguage` (statement-only).
  - **`additionalLanguages`** — a comma-separated multi-value combobox
    (`resources/languagemulti.js`); one `language` statement per code.
  - **`labelLanguage`** — the SEPARATE term language the label/description are
    stored under, default `en` (MediaWiki's own language set — valid term
    languages); chosen-language-only, moved on change by UpdateSource.
  The statement(s) still surface as CSL `language`; the source language no
  longer drives the term language. `law` is unchanged (inherited). The
  `/webpage` URL-first flow defaults its primary language from the resolved
  parent website's `language` statement (`inheritWebpageLanguage`). The label
  reuse and duplicate-guard label signal stay language-aware. No re-seed (no
  new property/class/config key); the field contract is re-emitted and the MCP
  server's pinned copy + generated tools refreshed.
- **AddSource `law` class — legal provision (ADR
  `docs/decisions/addsource-law-class.md`)**: a new manual-only source class
  `law` (Wikidata Q139959926-aligned "legal provision"), a **child of
  `legislation`** (a `part of` statement), modelling one clause of an act. The
  new string property **`reference code`** (P958-aligned) holds the provision's
  identifier ("Article 5"); the clause text is a **monolingualtext** claim on
  the existing `content text` property (`PayloadCodec`-escaped at rest) with
  optional **`translations`** on the existing `translation` property (the
  AddQuotation cloner shape, now a shared `Fields/TranslationCloner` +
  `Spec/TranslationList`); the payload + term language are **inherited** from
  the parent legislation's `language` statement (no `language` statement is
  written on the provision). No title field — the label is derived as
  `{reference code} of {parent label}` by the shared service (create, page
  title and update all use it). `{{#content:}}` recognizes the law class and
  renders it through the quotation monolingual path; the **no-arg** form has a
  law-specific behaviour — it renders the clause **and every available
  translation** (quotations keep language negotiation). The `Source:` page
  skeleton is `{{Law}}` + a `Text` section with `{{#content:}}`. Required on
  create: `referenceCode` + `content` + `parent`. **Re-seed required** (class +
  property + config keys); on-wiki `Template:Law` + the `Template:Legislation`
  child row are deploy tasks. The MCP server's pinned field contract is
  re-copied + regenerated.
- **Legal provisions are embeddable (`law` in `ContentRenderer`; ADR
  `docs/decisions/law-embed-code.md`)**: the framed embed path now recognizes
  the `law` class exactly like `{{#content:}}` does — `ContentRenderer::detectKind()`
  accepts `config->lawClass()`, `extractPayload()` reads the quotation payload
  property + the `translation` property (so `lang=fr|eo|all` work as for
  quotations), `renderKind()` renders through the quotation blockquote path,
  and `preview=1` uses the quotation preview plus the article + parent-law
  attribution line (since Dec 2026; see below). Consequence: the classic-page
  toolbar gadget's `action=embed` probe succeeds on a provision's `Source:`
  page, so its **"Copy embed code"** button (internal `{{#content:Q}}` +
  external iframe) renders alongside "Copy internal citation"/"Copy internal
  mention". A `legislation` item itself stays non-embeddable (no payload). No
  vocabulary/config change.
- **Dec 2026 law-item UX + shared attribution + page toolbars + Wikibase fork
  (ADRs `docs/decisions/law-item-page-and-embed.md` and
  `wikibase-fork.md`)**: (a) **GUID-less law statements fixed** — the law
  corpus writers (`LawItemWriter`, `createLawCourtItems.php`,
  `refreshLawProvisionItems.php`) now call `StatementGuidAssigner::ensureGuids()`
  (save-twice on create), and existing claims are backfilled with
  `maintenance/assignStatementGuids.php`; (b) `Hooks::contentKindForItem()`
  recognizes `config->lawClass()`, so law items get the Item-page preview;
  (c) **shared attribution** — new `Content/Attribution.php` resolves quotation
  provenance once for `ContentPayload` and `ContentRenderer`, and resolves a
  law provision to `-Article N, ''[[Special:Law/<law_key>/<ref>|Law label]]''`
  (article label from `reference code`, parent from `part of`); the line is
  appended to `{{#content:}}` (after translations), the preview, and the
  external embed footer (`wb-embed-law-source`); the client-side attribution
  DOM is shared via `ext.libreScienceTools.attribution`; (d) **section
  controls**: `ext.libreScienceTools.sectionactions` depends on
  `ext.libreScienceTools.mentioncontext` (without it the right-click
  `mentionContext.attach()` threw on pages not loading `mentioncontext`, so
  `User:`/`Help:` had no controls), and the page-level inline toolbar
  (`contentpagetoolbar.js`: mention/citation/print) now loads on every classic
  article page (including `User:` and `Help:`), with `wbPrintToolbar` using
  the inline `content` surface; (e) **redirect tracking category** fixed in the
  narrow upstreamable Wikibase echo fork (Forgejo canonical
  `ronzz-org/mediawiki-extensions-Wikibase`, branch `ronzz/patches`, GitHub
  mirror for CI): `updateTrackingCategories()` checks `$content->isRedirect()`
  instead of the stale `$title->isRedirect()`; CI applies the two patched files
  to the dev stack; existing stale category rows repaired with
  `refreshLinks --category="Redirects connected to a Wikibase item"`.
- **Law corpus v2 — constitutional bloc, CONSTIT, CASS, JADE (ADR
  `docs/decisions/law-corpus-v2.md`)**: `LawSourceParser` is the source
  boundary (LegiParser, ConstitParser, CassParser, JadeParser) and
  `importLawCorpus.php --source=legi|constit|cass|jade` the one importer.
  **Version policy fix**: the LEGI tree carries every article version, and v1
  kept the last iterated one (Code civil art. 9 was the 1927 abrogated text);
  `LawVersionPolicy` now keeps `ETAT=VIGUEUR` + the latest `DATE_DEBUT`, and
  `--prune` deletes the non-in-force rows (the v1 repair halves the store).
  Schema 1.1 adds `laws.number`, `laws.court` and `articles.source_url`
  (`upgradeLawSchema.php`); `laws.source` names the corpus. A court decision
  is cited as its **decision item** (no "provision of a law" child):
  `law-cite` returns the `legal case` item, and `article` is optional for
  case law. The new **`legal identifier`** property carries the corpus key on
  every legal item; `LegalItemLink` accepts `legal case`/`treaty` and reads it
  (fallback `legislation number`). The new `court` class (Q41487) and the
  items created by `createLawCourtItems.php` back the `court` statement;
  `citation-source-property-map.json` gains `authority`/`jurisdiction`/
  `number` (`court`/`territorial jurisdiction (label)`/`case number`), and
  `formatLegalCase` renders the French case citation. Bulk items are limited
  to LEGI; jurisprudence items are created on first citation. EU waits for
  the full EUR-Lex dump; JADE `inedit` waits for a second volume.
- **AddSource/law "Add more" (ADR
  `docs/decisions/addsource-law-addmore.md`)**: the legal-provision manual form
  (`Special:AddSource/law/manual`) gains the content pages' second **"Add
  more"** submit. On `wpaddMore` the provision + its `Source:` page are created
  (through the usual `complete/<id>` finalize), then the flow reopens the form
  at `?addmore=1&created=<Qid>&parent=<Qid>` — the **parent legislation is
  preserved**, the reference code/clause/translations reset — and shows the
  shared `resources/addmore.js` success popup (preview + "Update basic
  information" → `Special:UpdateSource/<Qid>` / "Copy embed code" / "Copy
  citation"). The generic plumbing lives on `SpecialAddExternalEntity`
  (`manualExtraSubmits()`, `addMoreReturnStep()`, `addMoreCarryFields()`, a
  session-flag intent that survives the duplication-guard confirm round-trip,
  and `maybeWireAddMorePopup()`), activated for `law` by `SpecialAddSource`.
  The popup's primary label is now `wbJustAddedEditLabel`-driven, so a content
  item still says "Edit content" while a provision says "Update basic
  information". No vocabulary/config change.
- **AddSource/law "Add more" fixes + popup parity (ADR
  `docs/decisions/addsource-law-addmore.md` §Follow-up)**: four defects in the
  shipped popup — (a) the primary button rendered the RAW
  `libresciencetools-update-button` key: `wbJustAddedEditLabel` carries a
  message KEY resolved client-side, and the key was missing from the
  `ext.libreScienceTools.addmore` `messages` list (now declared); (b) the popup
  now also offers **"Copy internal citation"** (`<ref>{{#cite:Q…}}</ref>`) via
  the shared `entityActions.internalCitationControls` (also used by
  `sourcecite.js`), gated by `wbJustAddedInternalCitation` (a source-class
  item); (c) the popup's Update button marks
  `Special:UpdateSource/<Qid>?fromaddmore=1&parent=<parent>` and the Update form
  (hidden `fromaddmore` field + `UpdateExternalEntityFlow`) returns to the
  reopened `Special:AddSource/law/manual?addmore=1&parent=<parent>` on **submit
  AND cancel** (`SpecialAddExternalEntity::updateAddMoreReturnUrl`, overridden
  by `SpecialAddSource`); (d) the "Copy citation" `PopupWidget` now carries
  `.wb-citation-popup-widget` (`gadget.css` → `z-index: 500`) so it stacks
  above the "Item added" `ProcessDialog` (OOUI popup `z-index: 1` vs dialog
  `450`) instead of hiding behind it. Deploy = rsync + php-fpm + a message
  purge (the new addmore message).
- **URL query-param prefill for the Add* / Update* forms (ADR
  `docs/decisions/form-url-prefill.md`)**: a pure `Spec/RequestPrefill::apply(
  $fields, $query )` sets a field's default from an identically-named request
  query parameter, so a deep link such as
  `Special:AddSource/law/manual?parent=Q2048&referenceCode=Article%209` opens
  the form prefilled — the GUI made reachable as a "web API". Applied at every
  Add* / Update* form assembly point (`SpecialAddExternalEntity` review /
  content / manual, `SpecialAddSource` URL-entry + class picker,
  `SpecialAddContentItem::buildFields`, `UpdateExternalEntityFlow::execute`).
  Hidden/submit/info/html/cloner fields are skipped, a non-scalar value is
  ignored, and the URL wins over the builder default only when non-empty. POST
  is unaffected (HTMLForm's action URL carries no query on POST; the submitted
  values are `wp`-prefixed) and prefilled values are re-validated on submit, so
  no write surface is opened. Unit-tested
  (`tests/Unit/Spec/RequestPrefillTest`). No vocabulary/config change.
- **Direct label edit renames the classic page (ADR
  `docs/decisions/classic-page-label-sync.md`)**: a new `PageSaveComplete`
  handler (`Flow/ClassicPageLabelSync`) keeps a classic page's title in sync
  with its item on a **direct** label edit (the Item page's label field,
  `wbeditentity`, the MCP `wikibase-edit-entity`) — the `Special:Update*`
  forms already renamed. When an Item: save (not a create) has a `wikibase`
  sitelink in a **classic per-kind namespace** (`Source:`/`Person:`/
  `Collective:`/`FOSS:`/`Software:` — never a Main-namespace page) whose title
  differs from the item's **English label** (fallback: its term-language
  label), the page is moved to the new title — **a redirect is left behind** —
  and the sitelink is re-pointed. The move is the shared
  `Flow/ClassicPageRenamer` primitive (also used by
  `UpdateExternalEntityFlow::renameClassicPage`, so the two can never drift),
  and it moves over the single-revision redirect a previous rename left behind
  (label backtracking), never clobbering a real page. A static suppression
  guard keeps the Update* flow's own label-changing save from double-moving.
  No vocabulary/config change.
- **Move-over keeps the destination item and merges the source item (ADR
  `docs/decisions/page-move-item-merge.md`)**: a Main-namespace move that
  replaces an existing page deletes the target first; `ClassicPageMoveSync`
  (wired in `Hooks::onPageDeleteComplete` / `onPageMoveComplete`) detects the
  move-over deletion via the `delete_redir`/`delete_redir2` subtype or the
  localised `delete_and_move_reason` text, skips `OrphanItemDeleter` for the
  vacated target, and on `PageMoveComplete` keeps the destination item,
  merges the source item into it (`Spec/ItemMerger`: statements with fresh
  target GUIDs + missing terms/aliases/other sitelinks; target wins), and
  deletes the source item. A move with only the source item re-points its
  sitelink old→new synchronously. No vocabulary/config change; i18n en/fr/eo.
- **Classic-page "Update basic information" return (ADR
  `docs/decisions/classic-page-update-return.md`)**: the toolbar button on a
  classic per-kind page marks its Update URL `?frompage=1`; the Update form
  carries the marker as a hidden field and, on success, redirects to the
  item's **current `wikibase` sitelink page** (the classic page) instead of
  `Item:`. The target is read from the sitelink after the update (never a
  supplied URL), so a label-driven rename still lands on the right page; the
  `Item:` page's own button is unchanged; the missing-page heal still wins.


- **AddCollective parent organization + logo (follow-up)**: new P749-aligned
  `parent organization` property (manifest + `collectiveProperties` config
  section); the AddCollective review/manual form has an optional entity
  combobox writing the statement (empty = none, unparseable = skipped), plus
  an optional **logo** (local file or pasted URL → `File:<label>-logo.<ext>`,
  `image` + mandatory `license` statements — the AddSoftware logo pattern).
- **AddSoftware logo license (follow-up)**: the logo upload now requires a
  license (the AddPerson portrait contract) — the new `Logo license` entity
  combobox writes the shared P275 license statement alongside the software's
  own license facts; validated in `beforeCreate` (required only when a logo
  is provided).
- **Manual-addition entry points + search autofill (issue #35)**: the
  "No matching record? Create the item manually instead" link appears on
  the zero-hit search page AND the candidate-selection step (both carry
  `?token=`); the AddSource class picker has a "create manually instead"
  checkbox routing to `/<classKey>/manual`. Search inputs are stored in the
  session under the token and prefill the manual forms: AddPerson
  name→given/family (`NameSplitter`), AddSource title/author(entity)/
  isbn/doi, AddSoftware/AddCollective name→label. (Follow-up: the picker
  checkbox was removed — the link says just "Create the item manually
  instead", and the titles match their URLs, e.g. `Special:AddSource`.)
- **Website/webpage URL-first flow (follow-up)**: `/<classKey>` for
  website/webpage is a URL entry page; the submit runs an SSRF-guarded
  metadata fetch (`SsrfGuard` literal checks + MW `rejectLocalUrls`
  transport; `HtmlMetadataParser` regex extraction of `<title>`/`og:*`/
  `meta description`/first paragraph) and autofills the manual form via the
  session token. A `/website` URL collapses to its site root; `/website`
  has no year field.
- **Fetched page-content review step + per-class pages (follow-up)**: page
  content — scholarlyArticle abstract+keywords (OpenAlex inverted-index
  reconstruction, Crossref fallback), book/song/film/person Wikipedia lead
  intros and `== Plot ==`/`== Lyrics ==` sections (fixed-host
  `WikipediaContentProvider`, SSRF-safe), website/webpage site metadata —
  is fetched at harvest-on-pick (`harvestContent` hook, best-effort),
  reviewed on a dedicated `/review/<i>/content` (and `/manual/content`)
  step of multi-line textareas with `from {source}:` attributions, then
  written to content-driven per-class `Source:`/`Person:` page skeletons
  (sections only when content exists; no blank scaffolds, no See also).
  When NO content was fetched, the item description is the page's
  placeholder lead — `== Overview ==` for Person/Collective/FOSS and the
  section-based Source classes, a heading-less intro for
  website/youtubeChannel (`pageSkeleton` contract, E2E-asserted).
- **Systematic abstract/summary + API page-prose parity (ADR
  `docs/decisions/addsource-abstract-summary.md`; the content step was
  later REMOVED by `docs/decisions/source-single-form-step.md`)**: the
  prose stays page-side; the shared
  `Spec\SourcePageSkeleton` owns the class→section map and is used by both
  `SpecialAddSource::pageSkeleton` (with the pending marker + message
  lookup) and `ClassicPageCreator` (API/MCP create). The API fields are
  `abstract` (scholarly-article) and **`bookSummary`** (book — `summary` is
  already the edit-summary parameter; `ApiAddSource` maps it to the
  page-skeleton `summary` key; `SourceFlowService` accepts `summary` as an
  internal page-only field). The field contract/`contract/field-contract.json`
  was re-emitted and the MCP pinned copy + generated schema refreshed.
  `SourceFlowService::pageSpecFor` also gained the `transcript`/`text`
  templates the form already had.
- **AddSource scholarlyArticle (follow-up)**: entity-only **Journal**
  (new `journal (entity)` property, P1433-aligned; the citation source map
  `container-title` points at it), access toggle gains an **N/A** mode,
  and the license combobox is pre-populated from the seed's `licenses`
  config map. OpenAlex ids are stored **bare** (`W2741809807`), and
  `OpenAlex author ID` (P5092-aligned) covers persons.
- **Special:AddFictionalCharacter (follow-up)**: Wikidata search → review →
  create (item-only); given/family + multi-value `present in work`
  ("Appears in", P1441); label autogen `{given} {family} (fictional
  character)`, description autogen `fictional character in {…}`.
- **`Agent:` namespace + Special:AddAgent/UpdateAgent (2026-12)**: a
  non-human, non-fictional agentic personality (AI model, chatbot, bot) is a
  label-driven semantic item (`label` required; description, label language,
  aliases, multi-value `developer`, `official website`, images, Wikidata ID)
  with the fixed **`agent`** class (new `classes.csv` row, unaligned; joins
  `agentClasses` so Agent: items are accepted authors) and an
  `Agent:<label>` classic page (`Template:Agent`, the description as
  `== Overview ==`). `Special:AddAgent` mirrors AddCollective's Wikidata
  search → select → review → create flow; `Special:UpdateAgent` mirrors
  UpdatePerson. The API/MCP `addsemanticentity kind=agent` follows; the field
  contract is re-emitted/pinned. `agentProperties` config key
  (developer/officialWebsite/image) reuses existing property rows. The
  AddCollective class picker, `UpdateCollective` class detection,
  AddPerson's `affiliatedWith` and the author panel's collective scope skip
  the agent class. ADR `docs/decisions/agent-namespace.md`.
- **Combobox autocomplete fix (follow-up)**: the entity-suggest module
  targets `.wb-entity-combobox.oo-ui-comboBoxInputWidget` (not the
  FieldLayout wrapper, whose data-ooui is a different type), reads the text
  input via `combo.$input` (no `.input` sub-widget in this OOUI), and
  queries raw + title-cased + uppercase variants of the typed text because
  the instance's `wbsearchentities` is case-sensitive (upstream T242644).
- **Source combobox namespace scope (2026-12)**: the content forms'
  `source` field (`Special:AddQuotation`/`AddMath`/`AddCodeSnippet` + the
  Update siblings) suggests only items whose `wikibase` sitelink is a
  `Source:`/`Person:`/`Agent:` page. `action=entitysearch` gains a
  `namespaces` (pipe-separated ids) filter over the sitelink namespace; the
  shared `EntityCombobox`/`OOUIComboboxField` carry it as `wbNamespaces` on
  the widget data and `resources/entitysuggest.js` sends it. Typed Q-ids stay
  accepted. ADR `docs/decisions/source-combobox-namespaces.md`.
- **Fulltext combobox search (ADR `docs/decisions/foss-software-page-split.md`)**:
  the entity comboboxes (Add\* pages, Special:Upload, the sitelink-tab
  dialog) now query the extension's **`action=entitysearch`** module, not
  `wbsearchentities` — the instance's term store (no CirrusSearch) only
  matches exact/prefix, so "AGPL" could never find "GNU AGPL-3.0" and
  "Einstein" never "Albert Einstein". The module runs a CONTAINS match
  (`LIKE %term%`) over the same `wbt_*` term tables Wikibase's
  `DatabaseMatchingTermsLookup` reads (label + alias, term-type ids
  hardcoded per upstream `TermTypeIds`), matching **case-insensitively**
  via `CONVERT(wbx_text USING utf8mb4)` (the VARBINARY term column is
  case-sensitive, upstream T242644 — the earlier raw/title/upper variant
  probing missed uppercase/mixed-case input), and resolving display
  labels/descriptions with the configured fallback order; result shape
  mirrors `wbsearchentities` (`search[].id/label/description`). The direct
  `wbt_*` SQL is a documented deviation from the stable-API rule
  (read-only, in-process, schema stable across 1.4x); CirrusSearch +
  WikibaseCirrusSearch (real token fulltext, needs Elasticsearch ~1–1.5 GB)
  is the documented upgrade path for a larger instance.
- **Site search now surfaces items (ADR `docs/decisions/search-items-section.md`)**:
  `Special:Search` appends an **Items** section (`Hooks::onSpecialSearchResultsAppend`)
  for the default/all profiles (or an explicit Item: selection), using the
  same `Search\EntityTermSearch` CONTAINS matching as `action=entitysearch`.
  Core SearchMySQL indexes page text only, and Item: pages have no text, so
  labels were invisible to the site search box; `wbsearchentities` is
  prefix-only and is used by the comboboxes, not `Special:Search`. The
  section renders label + description + a `Special:EntityPage/Q…` link and a
  small `search.css` module; no CirrusSearch/Elasticsearch needed. The
  on-type dropdown itself suggests **classic page titles**:
  `$wgWBRepoSettings['enableEntitySearchUI'] = false` (2026-10-21) removes
  Wikibase's entity-only typeahead replacement, and
  `ext.libreScienceTools.searchclient` (set as the `searchModule` by
  `Hooks::onSkinPageReadyConfig`) implements the Vector 2022 client over
  `action=opensearch` — the skin's default client calls the unrouted
  `/rest.php/v1/search/title` route (404) and cannot be used. The client
  excludes the entity namespaces; entities are surfaced by the results-page
  section, not the suggestion box.
- **Ranked, description-aware Items search + typo fallback (ADR
  `docs/decisions/search-items-section.md` §Follow-up 2026-12)**: the Items
  section searches item **descriptions** too and ranks by match quality
  (`Search\SearchRank`: exact label > prefix > CONTAINS > alias > description;
  shorter labels break ties), then falls back to a bounded Levenshtein typo
  match (shared first character, distance ≤ 2) when CONTAINS finds nothing.
  The comboboxes (`action=entitysearch`) keep labels + aliases only and no
  fuzzy fallback. Not BM25 — CirrusSearch remains the upgrade path.
- **Add* form fixes batch (ADR `docs/decisions/add-forms-fixes-2026-09.md`)**:
  (a) **Combobox search is case-insensitive** (above) — `action=entitysearch`
  now `CONVERT`s the term column, so `APACHE`/`aPaChE` find "Apache License
  2.0". (b) **The class scope rides the OOUI widget DATA**, not a DOM
  attribute: the HTMLForm auto-infusion re-creates widgets from `data-ooui`
  and drops server-rendered attributes, so the old `data-wb-classes`
  attribute never reached `entitysuggest.js` and every scoped combobox
  searched the whole instance (the OS field suggested "The Linux
  Foundation"). `OOUIComboboxField::getInputOOUI` now `setData()`s the
  scope (serialized into `data-ooui`) and the JS reads
  `combo.getData().wbClasses` after infusing. (c) **`Special:UpdateSoftware`
  prefills the entity comboboxes + programming language** (the entity fields
  had no `default`; the lexer read `fossProperties` instead of the global
  `programmingLanguagePropertyId()`) and the `pageKind` radio follows the
  stored class. (d) **Page-title auto-normalization**:
  `LabelSanitizer::normalizeForTitle` maps `# < > [ ] { } |` to `-` (label
  unchanged, `/` kept), used by both `SpecialAddExternalEntity::pageTitleForRecord`
  and `ClassicPageCreator`, so "C#"/"A|B" labels get a page. (e)
  **`Special:NewItem` auto-creates a Main-namespace sitelinked page** titled
  with the label (`Flow/NewItemPageCreator` + a `PageSaveComplete` hook,
  gated to the `Special:NewItem` request; the Add* flows, API-created items
  and items with an explicit sitelink are skipped). The hook's params are
  UNTYPED (MW 1.46's `PageSaveCompleteHook` is untyped; entity saves pass
  null for summary/revision/editResult — typed hints throw). **Existing
  target page → link, never clobber**: the NewItem hook sitelinks to the
  existing Main page (no UI to ask; never steals a page linked to another
  item); the Add* browser flows store a pending link and route to the
  routable `complete/<id>` step, which renders a confirmation panel
  ("A page named X already exists …?" — [Yes] links, [No] leaves it
  unlinked). No vocabulary/config-map change.
- **Label→title capitalization + the Main-page→item reverse hook (ADR
  `docs/decisions/label-title-and-page-item-linking.md`, the Q1862 bug)**:
  (a) **`Spec/PageTitle::fromLabel`** is the ONE label→title contract
  (`LabelSanitizer::normalizeForTitle` → `Title::capitalize($label, $ns)` →
  `Title::makeTitle` + namespace/validity check) — `makeTitle` does NOT
  capitalize the first letter and `isValid()` rejects a lowercase-initial
  title, so a "vector space" label silently produced no page and no sitelink
  (the item label keeps its case; only the derived page title is
  capitalized). All four sites route through it
  (`ClassicPageCreator::pageTitleFor`, `NewItemPageCreator::createMainPage`,
  `SpecialAddExternalEntity::pageTitleForRecord`,
  `UpdateExternalEntityFlow::renameClassicPage`). (b) **`Flow/PageItemCreator`**
  — the reverse direction: a NEW Main-namespace page (EDIT_NEW, not a
  redirect) that is not already sitelinked gets an item (label = the page
  title in the content language, no description), or is linked to an existing
  item with the same label. The NewItem hook's own page is already sitelinked
  (its sitelink is written before the page), so it is skipped; Add* pages
  (custom namespaces), redirects and Item: saves are skipped; a failure is
  logged at WARNING and never breaks the page save.
  `tools/backfill_page_items.py` heals the pages created before the hook
  (dry-run default, `--exclude` regex, `--verify`).
- **Instance data rights are CC BY-SA 4.0** (seed `dataRightsUrl` /
  `rdfDataRightsUrl`), matching the CC BY-SA sourced page content and
  contributor licensing.
- **Easy-sitelinking redirect directives (2026-12)**: `#ITEMREDIRECT
  [[Target]]` (the redirect page gets its own item, label = page title,
  sitelinked to it) and `#ALIASREDIRECT [[Target]]` (the page title is added
  as an alias of the target page's item, creating the target item first when
  missing; no own item). `Spec/RedirectDirective` is the pure grammar +
  `#REDIRECT` rewrite; `Flow/RedirectDirectiveHandler` runs the side effect
  synchronously and queues the normalization to `#REDIRECT` as a PRESEND
  deferred save. Hooked first in `Hooks::onPageSaveComplete`; a handled page
  skips `PageItemCreator`. Main-namespace side effect only; idempotent.
  `PageItemCreator::ensureItemForTitle` is the reusable create/reuse
  primitive. The Sitelink dialog's safe Cancel action now has NO `action`
  property (OOUI's default close; the named safe action was dead). ADR
  `docs/decisions/redirect-directives.md`.
- **Sitelink tab (issue follow-up)**: `SkinTemplateNavigation::Universal`
  adds a red/blue **Sitelink** tab next to Page/Discussion on every content
  page — red = not linked (click → OOUI dialog, `wbsearchentities` search or
  direct Q-id → `wbsetsitelink`), blue = linked (→ Item page).
- **Upload enhancements (todo.md batch)**: `Special:Upload` + the Add\*
  portrait/logo sections share one upload model. Fetch layer: the whole
  provider cascade + Wikipedia content run through `RateLimitedHttpClient`
  (WMF min-interval throttle + 429 `Retry-After`/backoff — the `fceb99d`
  fix); `ProviderException` carries status + `Retry-After`. Upload metadata
  ("Validate" button, `resources/uploadmeta.js` + `api.php?action=uploadmeta`):
  Wikimedia hosts are fetched from the **browser** (`commons.wikimedia.org/
  w/api.php?origin=*` — CORS-open, residential IP) with server-side fallback;
  other hosts use the SSRF-guarded server API. A Wikimedia URL-mode upload is
  converted at submit time into a browser-supplied file upload (429 blob
  fallback, 100 MB client-side cap — `MAX_BLOB_BYTES`, matched to
  `$wgMaxUploadSize['url']`). The modules driving this (entitysuggest +
  uploadmeta) are loaded on the Add\* pages AND on Special:Upload
  (`Hooks::onBeforePageDisplay`, `$title->isSpecial('Upload')`) — without
  that the validate button never rendered and the blob fallback never fired
  on Special:Upload (follow-up fix; the submit-time URL-mode check is
  case-normalised because Special:Upload's core radios are `Url`/`File`, not
  lowercase `url`). PR #51 follow-up: the submit handler now parses
  `new URL(url).hostname` before `isWikimediaHost` (passing the full URL made
  the host check always false and the blob fallback never fired — the 429's
  real root cause); the fetched description is capped at 2000
  (`DESCRIPTION_CAP`, sentence-boundary cut — never mid-sentence) and the
  dest-name autofill is normalized via `normalizeDestName` (lowercase, any
  word separator — space/underscore/camelCase/dash — → dash, unicode-aware;
  extension appended by MW core from MIME). `includes/Upload/ImageUploadHelper` owns
  the shared portrait/logo field specs + upload path (mode toggle, collapse
  "I will upload a {image}" checkbox, license combobox, free-text author +
  license-info, dest naming, verify+performUpload) — AddPerson portrait and
  AddSoftware logo use it; AddSoftware's logo gained the mandatory license.
  `UploadHooks` (Special:Upload): semantic license combobox replacing the
  core dropdown, author/license-info fields, single max-size note + a URL-cap
  note (per-key `$wgMaxUploadSize`: `'*'`/file 1 GiB, url 100 MB — MW 1.46's
  array form needs the `'*'` wildcard for the general default), File-page
  attribution block (`[[Q42|label]]`, never a `{{Q42}}` template call), and
  marker-gated `UploadComplete` item-per-upload via `ImageItemCreator`
  (sitelinked `image`-class item with image/license/imageAuthor/
  imageLicenseInfo/source statements). **A re-upload replaces the provided
  facts** (Nov 2026): the new `UploadVerifyUpload` handler records the
  pre-write file existence and `onUploadComplete` passes it as
  `replaceExistingFacts` (blank fields keep the old value); the re-upload
  form (`wpDestFile` exists, or core's overwrite-warning re-render) is
  prefilled from the current item via the new `Upload/ImageFactsRecord`
  (the read half also used by `Special:UpdateFile`) with an info notice
  explaining replace-vs-keep. The author entity field is
  **multi-value** (comma/semicolon Q-ids) on Special:Upload, UpdateFile, the
  Add\* sections and the Add-image dialog; an empty author + a source entity
  inherits the source's `attributed to` authors (create AND update). The
  pre-submit warning only fires for author+source empty (license unchanged).
  Vocabulary: `image` class +
  `image author` (P2093) + `additional license information` (unaligned)
  properties, config `imageClasses`/`imageProperties` + person/FOSS keys.
  MsUpload (production-only, not in dev/CI) coexistence is a deploy-time
  verification item.
- **Entity-page toolbar gadget + shared citation popup (ADR
  `docs/decisions/classic-page-citation-and-preview.md`)**: the toolbar
  controls live in `resources/entityactions.js` (embed chooser with
  internal `{{#content:}}` / external `<iframe>` flavours + language
  selector; "Copy citation") and are used by both the entity / classic-page
  toolbar (`gadget.js`) and the Add* success popup. "Copy citation" now
  opens the shared `resources/citationpopup.js` popup (OOUI `PopupWidget`:
  format dropdown APA default / Vancouver / BibTeX / RIS, live preview, copy
  button) instead of copying the current format from an inline selector;
  the popup cites either an item ({ entity }) or a wiki page ({ page }).
  Entity-combobox autocomplete unchanged.

- **Classic content-page toolbar: mention + page citation (ADR
  `docs/decisions/classic-page-citation-and-preview.md` +
  `content-page-reference-toolbar.md`)**: the ordinary content-page toolbar
  renders "Copy internal mention" (the renamed "Copy internal reference" —
  the snippet is resolved by the pure `Spec\MentionSnippet`: `[[Page name]]`
  with the Main-namespace first letter lowercased unless the page is in
  `Category:Proper name`; other namespaces kept) and "Copy citation", which opens the
  citation popup for the PAGE itself (`action=citation&page=<title>` — type
  `webpage`, title + canonical URL + last-revision date, no author,
  `PageCitationBuilder` + `CitationEngine::renderPage`). The item citation
  now reads the SOURCE item's `URL` property (a content item's own `source
  URL` wins) and its LAST-edition year (the latest `date`), and the source
  type map maps `web page` → `webpage` (re-publish the citation maps on
  deploy).
- **Template-page title toolbar (2026-12)**: `Hooks::onBeforePageDisplay`
  sets `wbTemplateSnippet` for `NS_TEMPLATE` and loads the existing
  `ext.libreScienceTools.contentpagetoolbar`; the inline row gains a **Copy
  embed code** button (`ca-wb-template-copyembed`) that copies
  `{{<template name>}}` (reusing `libresciencetools-gadget-copyembed`). The
  printable-version Download button joins the same row
  (`wirePrintModule` treats `NS_TEMPLATE` as the content surface). E2E:
  `run_wiki_ux_e2e.mjs` (Template:Hidden proof) and the Hidden-proof CSS mask
  icon (`.wb-hidden-proof` in `MediaWiki:Common.css`).
- **Category: page title toolbar (2026-12)**: `Hooks::wireMentionToolbar`
  sets `wbCategoryTag` on `NS_CATEGORY` (`[[Category:Foo]]`, NO leading
  colon — the mention keeps `[[:Category:Foo]]`) and
  `resources/contentpagetoolbar.js` renders **Copy category tag**
  (`ca-wb-content-copycategory`, rank 35 in `ext.libreScienceTools.toolbar`)
  next to **Copy internal mention**. i18n
  `libresciencetools-contentpage-copycategory` / `-hint` (en/fr/eo). E2E:
  `run_section_actions_e2e.py` (`category_tag_flow`) and
  `run_wiki_ux_e2e.mjs` (Category:Proper name).
- **In-frame media credit (2026-12)**: `MediaCredit::frameCredit()` is the
  self-contained `author(s) (year) — licence` line the Animations extension
  injects into its frame (the item-derived caption credit is unchanged). It
  registers the item as a parser dependency and returns a version hash the
  frame URL pins; see the Animations section.
- **Automatic section anchors + `Category:Proper name` (ADR
  `docs/decisions/section-auto-anchors-and-proper-name-category.md`)**:
  `Spec\SectionAnchor` (pure) derives a linkable anchor from a heading id —
  it strips rendered footnote markers (`[1]`, `[nb 1]`, …) and balanced
  `$…$` (keeping the math when the heading is math only), then replaces
  `# < > [ ] | { }` with `_`; `Spec\HeadingAnchors` (pure, run
  from `Hooks::onParserAfterTidy`) injects `<span
  class="wb-section-auto-anchor" id="…">` for headings WITHOUT an explicit
  `{{anchor}}` — it reads `data-mw-anchor` in MW 1.46's raw ParserAfterTidy
  markup and `id` in the final markup (the heading's own id is unchanged; new
  ids dedupe `_2`/`_3` case-insensitively).
  `resources/sectionactions.js` prefers explicit `{{anchor}}` → automatic
  anchor → heading id, so the per-section mention/URL work on math and cited
  headings (`=== History<ref>…</ref> ===` → `#History`, never `#History_1`)
  without a hand-written anchor. Separately, `Spec\MentionSnippet` lowercases
  the Main-namespace first letter unless the page is in the hidden
  `Category:Proper name` (the old "every word uppercase" heuristic is gone);
  `Hooks::wireSectionControls` reads `OutputPage::getCategories()`. Deploy =
  extension rsync + php-fpm restart + **parser cache purge** (ParserAfterTidy
  output changed) + the category page/backfill on-wiki. Tests:
  `SectionAnchorTest`/`HeadingAnchorsTest`/`MentionSnippetTest` +
  `run_wiki_ux_e2e.mjs`.
- **Autofill confirm + Special:Update\* pages (autofill-confirm-update
  batch, ADR `docs/decisions/autofill-confirm-update.md`)**: entity-typed
  fields auto-filled from fetched source data (license on Special:Upload /
  Add\* portrait/logo validate; harvested publisher/journal on AddSource;
  harvested developer/license/programming-language on AddSoftware; a
  free-text author NAME in the AddSource search) are matched — exact label
  first, then fuzzy (`EntityLabelMatcher`, pure-PHP scorer: exact → prefix →
  token-containment → Levenshtein, threshold 0.75, over the same
  `EntitySearchHelper` the combobox uses, case-variant queries for the
  instance's case-sensitive term store) — and a good match PREFILLS the
  combobox AND renders a confirmation banner in the field row
  (`entityConfirmHtml` server-side / `uploadmeta.js` client-side;
  `entityconfirm.js` wires the buttons): "{field} fetched from source:
  {value}, we think this corresponds to {label} (Q#)." [Yes, that's right]
  / [No, let me correct] (No clears + focuses the combobox). No good match
  → the plain hint flow. ⚠️ `uploadmeta.js` field targets are HTMLForm
  field NAMES — the lookup is id → inner input → `input[name=…]` (the OOUI
  forms give the `<input>` an auto-generated id and the explicit id lands on
  the widget wrapper; without the name fallback the Add\* validate button
  never rendered and the Special:Upload license autofill silently no-opped).
  New **Special:Update\* pages** (UpdatePerson/UpdateSource/UpdateCollective/
  UpdateSoftware/UpdateFictionalCharacter, URL `Special:UpdatePerson/Q42`):
  each extends its Add\* counterpart and mixes in `UpdateExternalEntityFlow`
  — the exact same review fields prefilled from the item's statements
  (`recordFromItem`, the reverse of `statementSpecs`), submit re-runs the
  Add\* validation then replaces the managed statements **for which the form
  provides a NEW non-empty value**, plus the explicit clears approved by the
  hidden page-open snapshot (`Spec\StatementSnapshot`): a blank field removes
  its statements only when the item is unchanged since form-open, so a
  concurrent edit keeps its newer value. Terms (`label`/`description`/
  `aliases`) keep no-clobber; the class and the portrait/logo list are never
  blank-cleared. The API/MCP partial update still treats blank/absent fields
  as keep. Every Update\* form also loads `resources/clearfields.js` — a × per
  editable field that becomes an indefinite ↶ undo restoring the form-open
  value (a warning if it would discard new content). Uploads
  are opt-in (an existing portrait/logo survives; the AddSource access file
  is kept via a relaxed access validation); a label change
  best-effort-renames the classic page (MovePage + sitelink update). The
  Update\* include toggles say the image is REPLACED ("I will upload a NEW
  portrait/logo image … (replacing existing)" — per-kind message keys via
  `portraitIncludeMsgKey()`/`logoIncludeMsgKey()` hooks on the Add\* classes).
  The Item page ("Update basic information" button under the title,
  `updatebutton.js` + the config-derived class→Update map in
  `Hooks::onBeforePageDisplay`) links to the Update page for any item whose
  class has one.
- **Content-item "Edit content" (issue #80, ADR
  `docs/decisions/content-item-edit-pages.md`)**: quotation/math/code-snippet
  items — created via `Special:AddQuotation`/`AddMath`/`AddCodeSnippet`,
  which carry NO classic page — get three new Update pages
  (`Special:UpdateQuotation`/`UpdateMath`/`UpdateCodeSnippet`, URL
  `Special:UpdateQuotation/Q42`) extending `SpecialAddContentItem` via the
  new `SpecialUpdateContentItem` base. The edit form is the EXACT same form
  as Add (`buildFields` minus the "Add more" button), prefilled from the
  item (`recordFromItem` — the reverse of `SpecialContentFlowService::statementSpecs`)
  with the payload **decoded** (`PayloadCodec`) so multi-line content
  appears exactly as entered in Add, the quotation language and the code
  lexer pre-selected, and the subject lists (`describes`/`implementation
  of`)/provenance carrying their ids. Submit = the shared flow service
  `prepare(creating:false)` + `applyUpdate` — the same pipeline the
  `action=addspecialcontent` qid update runs. The Update page passes the
  page-open snapshot's explicit clears (`applyUpdate`'s `$clearProperties`):
  a blank field removes its statement when the item is unchanged since
  form-open, while a blank label/payload is rejected (required) and a
  quotation must keep an author or a source. The API path passes no clear
  list, so its no-clobber partial-update contract is unchanged; the
  label is written back in the term language it was prefilled from and the
  class never changes. The class→Update map (`Hooks::updateTargetForItem`,
  the renamed `updateUrlForItem`) now also covers the content classes and
  sets a per-kind button label — content items render an **"Edit content"**
  button (`wbUpdateBasicInfoLabel` + `libresciencetools-update-content-button`,
  en/fr/eo), the semantic entities keep "Update basic information". The
  form→record conversion of the Add* submit was extracted to
  `SpecialAddContentItem::flowRecordFromForm()` so the Add and the Update
  forms share one vocabulary (drift-proof, the API/forms contract rule).
  **"Edit content" launched from the "Add more" popup returns to the
  reopened form**: `addMoreEditUrl()` marks the popup's Update URL
  `?fromaddmore=1`; `SpecialUpdateContentItem` carries it as a hidden field
  and, on submit, redirects back to the Add* page with
  `?addmore=1&created=<Qid>` (plus the carried provenance fields), so the
  success popup reopens showing the just-edited item — Cancel returns to
  the same reopened form. The AddSource law-flow contract, applied to the
  content kinds.

- **Upload UX fixes (upload-ux-fixes ADR, todo.md batch)**: (a)
  `uploadmeta.js` validate is latest-wins — a per-URL-field generation
  counter (`validateSeq`) discards stale responses (double-clicking
  Validate no longer lets the first fetch overwrite the second) and the
  license-confirmation banner is deduped by `data-field` (only the LATEST
  dialog shows); the `licenseInfo` "only when empty" guard is gone — the
  latest fetch overwrites the auto-filled fields. (b) `SpecialAddCollective`/
  `SpecialAddPerson` page skeletons pass `|logo=`/`|portrait=` to their
  templates, so the uploaded image renders in the classic-page infobox
  (  requires the on-wiki Template:Collective/Person image cell — deploy
  checklist item). (c) The portrait/logo **mode radio is file | url |
  existing with NO default** — a leading "Choose a source…" placeholder
  option carries the `''` value (OOUI resets an unmatched empty value to
  the FIRST option, so the placeholder is what keeps the group visibly
  unselected) — the user picks the source themselves (the
  file/url/existing inputs stay hidden until then); `existing` is a **File:
  search combobox** (`existingField`, `resources/fileselect.js`:
  `action=query&generator=search&gsrnamespace=6` + `iiurlwidth=64`
  thumbnails, 220 px preview on selection) whose `File:<name>` value is
  validated server-side (`reuseExistingFile`) — no upload, the
  image/license statements + infobox param work exactly as for an upload.
  (d) The manual-form legend is context-aware: "Item details" when prefilled
  from fetched URL metadata (the website/webpage URL-first flow), "Create
  the item manually" otherwise. (e) `Special:Upload`'s source radio defaults
  to **Url** on a fresh load (`onUploadFormSourceDescriptors` flips the
  checked flag when no `wpSourceType` is posted).

- **Semantic-first image facts + Add\* upload fixes (image-facts-semantics
  batch, issue report)**: the logo/portrait **license, author and
  additional-license-info now attach to the FILE, never to the entity using
  the image**. A NEW Add\* upload (file/url mode) creates the sitelinked
  `image`-class item via `ImageItemCreator` (the Special:Upload
  item-per-upload service — `handleUpload` gained a `$config` parameter)
  holding those facts + the file description page text carries the
  `== License ==` (`[[Q42|label]]`, never a `{{Q42}}` call) and
  `== Attribution ==` blocks (`pageText()`, mirroring `UploadHooks`); the
  consumer `statementSpecs` (AddCollective/AddPerson/AddSoftware) write ONLY
  the `image` statement. **Reuse-existing mode** (mode=existing) hides the
  license/author/license-info fields (their hide-if gained
  `Mode !== existing`) and needs no license — the reused file already
  carries its facts; the consumer still gets just the `image` statement.
  Destination file names are **whitespace→dash normalized**
  (`destName()`/`accessDestName()`: `\s+` → `-`, so "European Space Agency"
  uploads as `File:European-Space-Agency-logo.png`), matching the
  Special:Upload `normalizeDestName` convention. The Add\* uploads' file
  page now records the pasted URL as the Source when the browser-blob path
  carried none. `Special:AddSource`'s **access file survives the content
  review step**: `validateAccessField` re-runs `beforeCreate` on
  `/review/<i>/content` without the browser file — a stored `fileTitle`
  (uploaded at the record-review step) is kept instead of erroring
  ("Select a file to upload." regression), on the review AND manual paths.
  The upload validate **probe reads dimensions per format**
  (`UploadMetadataFetcher::readImageDimensions`): `getimagesize()` first,
  then SVG width/height/viewBox (PHP has no SVG support — the reported
  "could not read the image dimensions (the probe is capped at 131072
  bytes)" logo-URL warning), JPEG SOF-marker scan (a huge EXIF APP1 pushes
  SOF past the cap), PNG IHDR / GIF / BMP / WebP header parses on the capped
  body; the warning names the cap only when the transfer was truncated.
  New **`intergovernmental organization`** agent class
  (`classes.csv` Q245398 + `AGENT_CLASS_KINDS` + `agentClasses()` keys) on
  `Special:AddCollective` (UN/WHO-type collectives).

- **Statement-driven infobox image cell (`{{#item-image:}}`, ADR
  `docs/decisions/infobox-image-from-statement.md`)**: the classic-page
  logo/portrait is now rendered from the item's `image` statement, not only
  from the creation-time page param — `Template:Collective`/`Person`/
  `FOSS-Infobox` cells are `{{{logo|{{#item-image:}}}}}` /
  `{{{portrait|{{#item-image:}}}}}` (param wins when hand-set, statement
  fallback otherwise), fixing pages created before the param existed (e.g.
  `Collective:National Geographic Partners`, item Q880) without a backfill.
  The parser function resolves the page's sitelinked item (or an explicit
  `{{#item-image:Q42}}`), reads **every** `image` statement (union of the
  configured image property ids across the person/collective/foss/image
  config sections), renders a one-at-a-time **gallery** with previous/next
  buttons (`resources/imagegallery.js` + `.css`; a single image has no
  buttons) and registers the item as a parser-cache dependency — the
  `{{#source-access:}}` pattern. The URL→title extraction percent-decodes
  the path segment. E2E: a scratch page transcluding
  `{{#item-image:<qid>}}` must render the uploaded file (the CI stack has no
  page templates, hence the explicit-id argument).
- **Multi-image Add/Update editor (Nov 2026)**: AddPerson/AddCollective/
  AddSoftware replace the single portrait/logo include toggle with a
  repeatable image list (`resources/mediaeditor.js` + hidden
  `imageEntries` JSON). Each entry is uploaded through
  `action=imageupload` (`ApiImageUpload` → `ImageUploadHelper`), which
  creates the File page + image item with the licence/author facts; an
  "existing file" mode reuses a File: page. The form writes one `image`
  statement per entry (`MediaEntries`; `SemanticEntityFlowService` accepts
  `imageFileUrls`). Update* prefills every image statement and an empty
  list clears them (the image property is managed). The legacy
  `portraitFileTitle`/`logoFileTitle` path remains a fallback for old
  forms.

- **Source quotation listing + auto-link (issue #79, ADR
  `docs/decisions/source-quotations-listing.md`)**: quotation items whose
  `source` statement points at a source item are listed on
  **`Special:QuotationsOf/<Qid>`** — an always-live page (never a stored
  `Source:xxx/quotation` subpage that can go stale): WDQS SPARQL per load,
  class filter (`instance of` quotation), each row shows the **decoded**
  payload (`PayloadCodec`, real multi-line) + an item link. `QuotationFinder`
  is pure (query building + row parsing, injected SPARQL runner — the
  `DuplicateFinder` shape, unit-tested); `QuotationLookup` is the
  MW-bound facade (the `DuplicateChecker` shape: POST to the config
  `sparqlUrl` endpoint). Exception-safe: a WDQS failure shows an explicit
  "unavailable" notice on the page, never a 500. The Source pages
  **auto-link** through `{{#quotations-of:}}` (magic word `quotations-of`,
  en/fr/eo): it resolves the page's sitelinked item (or an explicit
  `{{#quotations-of:Q42}}`), counts via the same lookup and renders a
  COMPLETE wikitext table row `| Quotations || [[Special:QuotationsOf/Q42|N]]`
  when N ≥ 1 and nothing otherwise (ParserFunctions `#if` is not installed,
  so the empty-row hiding lives in the function) — the per-class Source
  templates gain one line. The source item is a parser-cache dependency
  (`ParserOutput::addTemplate`); quotation creations/updates **invalidate
  the source's classic page** explicitly (`Title::invalidateCache`,
  best-effort) from `SpecialAddContentItem` and `ApiAddSpecialContent`,
  because adding a quotation does not touch the source item's revision.
  WDQS is eventually consistent — a fresh quotation joins the listing after
  the updater polls it. **Query-building footgun (2026-09-03 incident)**: a
  SINGLE-quoted `'\n'` in a SPARQL query string is a literal backslash-n —
  Blazegraph 400s it ("Lexical error … Encountered: '\\'") and the lookup
  silently degraded to "unavailable" on production (CLI reproductions
  passed because manual test queries were hand-built). The regression test
  bans any backslash from the generated query. The WDQS lookups run through
  `Spec/SparqlRunner` (direct cURL GET with the query as an
  `http_build_query` URL parameter, failures logged) — not MediaWiki's
  HttpRequestFactory, whose php-fpm body transport mangled multi-line
  queries in testing; production overrides the config-map `sparqlUrl` in
  LocalSettings to the runbook's local WDQS endpoint
  (`http://127.0.0.1:9999/bigdata/namespace/wdq/sparql`) for server-side
  reads.

- **Wikimedia blob fallback fixes on the Add\* pages (follow-up, same ADR)**: the
  shared `uploadmeta.js` submit-time blob fallback had a chain of latent bugs
  that   only manifest on the OOUI Add\* forms (Special:Upload's php-mode form
  was unaffected) — "Logo upload failed: unreachable or unsupported URL" on
  AddCollective with a Wikimedia URL. Fixed: (1) the submit handler resolved
  the URL field at WIRING time, but the OOUI hide-if removes/re-inserts the
  collapsed fields, so the closure read a detached input — resolve from the
  CURRENT DOM at submit; (2) the OOUI radio groups strip the name from the
  visible radios and carry the value in the widget's hidden value input
  (`:checked` never matched, `modeVal` was always empty) — fall back to the
  non-radio value input, and set it to `file` in the converted resubmit (the
  form submits the hidden input, not the visible radios); (3) the file input
  is removed from the DOM while url mode is active — switch the mode first
  and wait for the input to reappear; (4) SERVER case mismatch: the server
  read the upload as `'wp' . ucfirst($prefix) . 'File'` (`wpLogoFile`) but
  the forms submit `wp+key` as-is (`wplogoFile`) — every real-browser Add\*
  file upload was silently dropped (the E2E masked it by posting the
  uppercase names); aligned server + E2E to the rendered names; (5) the
  browser's Accept header makes Wikimedia serve WEBP at `.png` thumbnail
  URLs — name the blob file after its actual MIME extension (and reject an
  HTML error page served with HTTP 200 before filling the upload).
- **Wikimedia file-title percent-decoding (fix)**: the extracted Commons
  file title was never percent-decoded — a thumb URL like
   `…/Magnus-manske-2024_%28cropped%29.jpg/250px-….jpg` yielded the literal
   `%28` title, which the Commons `imageinfo` query cannot match; the browser
   metadata path then fell back to the server-side probe and drew Wikimedia's
   server-IP 429/403 ("image metadata warning: fetch failed: HTTP
   http-bad-status"). `WikimediaFileUrl::fileTitle()` and the JS
   `extractFileTitle()` mirror now decode each extracted path segment
   (`rawurldecode` / `decodeURIComponent`, `+` stays literal — path segments
   encode spaces as `%20`) in every branch (`/wiki/File:`, `Special:FilePath`,
   upload.wikimedia.org original + thumb).
- **Wikimedia SVG-thumbnail source + source-radio preservation (fix,
  round 5 of the upload ADR)**: a pasted SVG THUMBNAIL URL
  (`…/thumb/…/Name.svg/NNNpx-Name.svg.png`) is a raster rendition of the
  vector original — fetching it uploaded a PNG under the `.svg` destination
  name derived from the file title (`filetype-mime-mismatch`) and scaled
  worse. New pure `Fetch/WikimediaFileUrl::originalSvgUrl()` resolves the
  original CDN URL (canonical `upload.wikimedia.org`; `thumb.wikimedia.org`
  301s originals there) and is applied in the browser blob fallback
  (`resources/uploadmeta.js`, mirrored `originalSvgUrl`), the server-side
  `ImageUploadHelper::uploadFromUrl` and the `UploadMetadataFetcher` probe
  (which also fixes `thumb.wikimedia.org` metadata — `fileTitle()` is
  host-gated). The original SVG URL is recorded as the File-page Source.
  Separately, the blob fallback's internal file-mode conversion used to leak
  into the MIME-mismatch error re-render (the source radio reset to "Source
  filename"); it now records the user's original mode in
  `wbUploadmetaSourceType`, restored by
  `UploadHooks::onUploadFormSourceDescriptors` (Special:Upload) and
  `SpecialAddExternalEntity::showForm()` (the Add\*/Update\* portrait/logo
  forms). No config/vocabulary change (svg is already allowed).
- **Wikimedia transcoded audio/video URLs (fix)**: a downstream video/audio
  URL (`…/transcoded/<a>/<ab>/<Name>.<ext>/<Name>.<ext>.<NNN>p.<codec>.<ext>`)
  resolved its title to the DERIVATIVE name, so the Commons `imageinfo`
  lookup missed and the browser fell back to the server-side probe (the
  Wikimedia 429 again). `WikimediaFileUrl::fileTitle()` now treats
  `/transcoded/` like `/thumb/` (`renditionName()`: the original name is the
  segment before the rendition), and the JS `extractFileTitle()` mirrors it.
  New `WikimediaFileUrl::isTranscodedUrl()` (JS mirror) keeps the pasted
  rendition as the BYTES source: `resources/uploadmeta.js`
  `resolveBytesUrl()` never substitutes the metadata's original `fileUrl`,
  and `applyMeta()` force-corrects the destination extension to the
  rendition's own (an `.ogg` original's `.ogg.mp3` rendition uploads as
  `.mp3`). The dev/CI `$wgFileExtensions` gains ogg/ogv/oga/webm/mp4/m4a for
  parity with production's TimedMediaHandler; production already allows
  them. PHPUnit: `WikimediaFileUrlTest` (video + audio shapes, `fileQuery`).
- **Add-flow round 3 (ADR `docs/decisions/addflow-round3.md`)**: (a)
  **Official website on AddPerson/AddCollective** — the shared P856-aligned
  `official website` URL property joins the `personProperties`/
  `collectiveProperties` config maps (one property, three entity kinds —
  AddSoftware already had it); the shared `websiteFieldSpec()`/
  `websiteStatementValue()` helpers (base class) feed a plain URL field on
  all three review forms, written as a validated string statement;
  `UpdatePerson`/`UpdateCollective` prefill it from the item. (b)
  **Webpage→website parent inference** — the `webpage` URL-entry submit
  fetches the site root's metadata, resolves the site name against
  website-class items (exact→fuzzy autofill-confirm; the exact branch is
  class-rechecked and falls through to the class-filtered fuzzy matcher —
  stale term-store hits for deleted items are skipped), prefills the parent
  combobox with the confirmation banner, or stores the "No record found for
  {root} — add the website first" hint (the site is real, our record isn't);
  `parentFieldSpec` renders banner/hint, `part of` + `validateParent`
  unchanged. **(follow-up: normalized-host auto-assign)** — the root URL's
  normalized host is matched FIRST against website items' URL statements via
  one WDQS query (`sparqlUrl` config key, seed-emitted with
  `--config-sparql-url` for the dev/CI container; entity prefix derived from
  `$wgServer . '/entity/'` like Wikibase's default `entitySources`); an exact
  host match **auto-assigns the parent silently** (no [Yes/No] banner — the
  combobox stays editable, `part of` + `validateParent` unchanged). The
  site-name inference above remains the fallback when WDQS is unavailable or
  stale (a website created minutes ago). `SiteRootMatcher` (pure, unit-tested)
  normalizes hosts (lowercase, trailing dot, `www.` collapse) and matches
  SPARQL rows; the whole host-match path is exception-safe — any failure
  degrades, never 500s the URL-entry flow. (c) **Source-label class
  disambiguation** — the review/manual
  title default AND `primaryLabel()` carry ` ({English class label})`
  ("The Hobbit (Book)", "Example Domain (Website)") — idempotent
  (case-insensitive ends-with), English because labels are `en` terms;
  `Special:UpdateSource` overrides `applyLabelSuffix()=false` so updates
  keep the stored label as-is. (d) **Item toolbar one row + citation format
  chooser** — `updatebutton.js` and `gadget.js` share one
  `.wb-embed-toolbar` flex row (create-or-reuse
  `mw.libreScienceTools.toolbar.getRow()`, update button prepends); copy
  citation gains an APA (default)/Vancouver/BibTeX/
  RIS selector (`wb-embed-toolbar-style`), fetched lazily and cached per
  format (the APA probe doubles as the first text).
- **Content-page "Add more" + label prefill (ADR
  `docs/decisions/add-more-and-access-collapse.md`)**: `Special:AddQuotation`/
  `AddCodeSnippet`/`AddMath` prefill the `label` field with the parenthetical
  class marker (`(quotation)` / `(code snippet)` / `(math snippet)` — the
  AddSource label convention) and gain a second **"Add more"** submit button
  (`submitbutton` field `addMore`, distinguishable via the `wpaddmore`
  request value): the submit creates the item, then redirects back to the
  page with `?addmore=1` and the submitted provenance fields as query params
  (attributedTo/source/sourceUrl/date/language/lexer/describes/
  implementationOf) — **label resets to the default prefill, payload to
  empty** (`carryOverParams()` gates the prefill to the addmore return
  trip). The content-page submit is now **login-gated** (the write surface;
  page loads stay open). The return trip also carries `?created=<Qid>` and
  `resources/addmore.js` opens the **success popup** (the just-added item's
  in-wiki preview + Edit content / Copy Embed code / Copy citation) — ADR
  `docs/decisions/classic-page-citation-and-preview.md`.
- **Label sanitization for page titles (fix, same ADR — the Q1232 bug)**:
  harvested titles carry HTML markup (OpenAlex `<i>…</i>` italics), which was
  stored verbatim in the item label and made the classic-page title invalid
  (`Title::isValid()` rejects `< >`) — `afterCreate()` silently fell back to
  the item redirect (item Q1232 "Planck 2018 results (Scholarly article)"
  has statements but no `Source:` page). New pure `LabelSanitizer::stripMarkup`
  (decode entities → strip tags → collapse whitespace, unit-tested) is
  applied in `SpecialAddSource::disambiguatedTitle()` and — defense-in-depth —
  in `pageTitleForRecord()`; `afterCreate()` now renders a **warning + link
  to the item** instead of a silent redirect when the page namespace exists
  but the title is unusable. The afterCreate sitelink/page block was
  refactored into `linkPageToItem()` / `createClassicPage()` (no behavior
  change).
- **Update* missing-page heal (fix, same ADR)**: after a successful update,
  when the kind declares a page namespace, the item has no wikibase sitelink
  and the label is a usable title, the classic page is created (sitelink
  first + marked page, the `afterCreate` pattern) and the flow routes through
  the `complete/<id>` finalize (`executeComplete` routing added to the
  Update `execute()`). Heals Q1232-class damage through the normal update
  flow; `tools/backfill_classic_pages.py` heals the already-orphaned items
  (stdlib, `--ns-map` class → namespace/template, `wbsetsitelink` first so
  the separate page-creation request sets `wikibase_item` immediately).
- **UpdateSource access collapse (UX, same ADR)**: the access section
  (`accessMode` radio + accessUrl/downloadUrl/accessFile/license) is hidden
  behind an **"I will update the resource access instructions"** checkbox
  (`accessInclude`, default unchecked — the `ImageUploadHelper::includeField`
  hide-if pattern; `accessFieldSpec` is now protected so `SpecialUpdateSource`
  can gate the parent's fields). An unchecked submit **neutralizes the
  access record keys** in `beforeCreate`, so `statementSpecs` writes nothing
  and `applyUpdate` removes nothing — the item's access statements survive
  byte-identical (no re-upload, no GUID churn). The Add* flow keeps the
  section always visible.
- **Statement GUIDs on flow-created items (fix, 2026-08-31)**: the flow
  services (`SemanticEntityFlowService`/`SourceFlowService`/
  `SpecialContentFlowService`) built statements via `addNewStatement()`
  WITHOUT a GUID, bypassing Wikibase's ChangeOps (which auto-assign GUIDs in
  `ChangeOpStatement::apply`). The entity-page client matches server-rendered
  statement DOM to the entity JSON **BY GUID**
  (`ViewFactory.getStatementGroupListView` → `getStatementForGuid`), so a
  GUID-less statement never matched and rendered as an **EMPTY edit-mode row
  for logged-in users** — "item page in edit mode with content gone"
  (anon users get read-mode rendering, hence the anon-OK/logged-in-broken
  split; every flow-created item since the delegation refactor was affected,
  e.g. Q1402/Q1428 `claim id = None`). Fix: `Flow/StatementGuidAssigner`
  (pure, idempotent) + **create paths save twice** — the first save assigns
  the item id, GUIDs are generated from it (`GuidGenerator::newGuid`), the
  second persists them (the `ImageItemCreator` pattern) — and `applyUpdate`
  assigns GUIDs inline (item id known). `maintenance/assignStatementGuids.php`
  backfills existing GUID-less claims (idempotent, `--dry-run`/`--verify`).
  E2E regression net: every flow-created item's claims must carry ids
  (`assert_claim_ids` in `run_pages_e2e.py`). The law-corpus writers
  (`LawItemWriter`, the court/provision maintenance scripts) missed the helper
  and were fixed 2026-12-15 (`Q4951` had five GUID-less claims; see
  `docs/decisions/law-item-page-and-embed.md`).
- **Duplication guard on the Add* flows (ADR
  `docs/decisions/duplicate-guard.md`)**: an existing item carrying an
  identical authority external id (Wikidata/OpenAlex/ORCID/DOI/ISBN/VIAF/
  ISNI/YouTube) or web URL (official website/source repo/docs URL/access
  URL), or a highly similar (≥ 0.75, class-filtered) label, triggers the
  confirm panel "We think this item may be a duplicate of
  [[Item:Qxxx|label]]" — [Yes, that's right] → the existing item page; [No]
  → the flow continues and the create gate **force-creates** (the previous
  silent exact-label reuse in `createOrSkipItem`/`createViaSemanticFlow`/
  `createViaFlow` is bypassed). Trigger points, earliest-first: the
  **search-pick** step (a picked record whose authority id exists →
  `/<token>/duplicate/<index>/<Qid>`), the **URL-entry** step (website/
  webpage/YouTube — an existing URL warns inline with an acknowledge
  checkbox), and the **create gate** (every review/manual/content submit
  re-checks the final record). The API modules (`addsemanticentity`/
  `addsource`/`addspecialcontent`) return `{ duplicate: 1, duplicateOf,
  duplicateLabel, match }` instead of creating; `confirmDuplicate=1`
  force-creates. `Spec/DuplicateFinder` (pure — one `VALUES (?p ?v)` WDQS
  query + `EntityLabelMatcher`), `Spec/DuplicateGuard` (record → pairs,
  shared by forms + API), `Spec/DuplicateChecker` (MW facade, `sparqlUrl`).
  **Exception-safe**: a WDQS/term-store failure yields no warning, creation
  never blocks. The create-anyway POST is CSRF-gated; warning labels pass
  `LabelSanitizer::stripMarkup`. No vocabulary/config-map change.

- **Reuse-file CONTAINS search, subdomain parent inference, Source-page
  internal citation (ADR `docs/decisions/reuse-file-subdomain-sourcecite.md`)**:
  (a) **`action=filesearch`** (new read-only `Api/ApiFileSearch` module) —
  the reuse-file combobox's autocomplete source, replacing
  `generator=search`: the wiki's search matches whole WORD TOKENS ("astro"
  finds nothing although `Astronomy and Astrophysics-logo.svg` exists), the
  module runs a CONTAINS (`LIKE %term%`) match over the File namespace's
  `page_title` — the page-table analogue of `action=entitysearch` — where
  whitespace/`_`/`-` split into tokens that may match any text in between
  and prefix matches rank first; no case variants needed (page_title
  collation is case-insensitive, unlike the VARBINARY entity term store).
  `resources/fileselect.js` queries it and batch-fetches the 64 px
  thumbnails via one `imageinfo` call (latest-wins `searchSeq` guard, raw
  in-flight requests kept for abort). It exposes
  `mw.libreScienceTools.fileselect.wireWidget(combo)` so JS-created
  comboboxes reuse the same search/preview (the Add\* multi-image dialog's
  "existing file" field does). (b) **Subdomain parent inference** —
  `SiteRootMatcher::findByHost` matches a recorded website whose host is the
  page host OR an **ancestor domain** of it ("univ-lorraine.fr" is the site
  of "scifa.univ-lorraine.fr"); the longest (most specific) matching host
  wins, the reverse direction never matches; one WDQS query + silent
  auto-assign + exception-safe degradation unchanged. (c) **Source: pages
  "Copy internal citation"** — `Hooks::onBeforePageDisplay`'s `NS_SOURCE`
  branch resolves the page→item id (site-link store) and sets
  `wbInternalCiteItem` + loads `ext.libreScienceTools.sourcecite`
  (`resources/sourcecite.js`), which renders ONE `.wb-embed-toolbar` button
  under the title copying `<ref>{{#cite:Q42}}</ref>` (the gadget row +
  "Copied to clipboard." primitives). i18n keys
  `libresciencetools-sourcecite-button`/`-hint` (en/fr/eo).

- **Sep-2026 UX batch (ADR `docs/decisions/ux-batch-2026-09.md`)**:
  (a) **Autofill-confirm banner buttons are DELEGATED** (`resources/
  entityconfirm.js`): the OOUI HTMLForm re-creates autoinfuse field layouts
  client-side from `data-ooui`, replacing the server-rendered
  `.wb-entity-confirm` node — a per-node handler bound at module load was
  orphaned and every banner's [Yes]/[No] was dead (the AddPerson
  place-of-birth report). Binding is now at `document` level, resolving the
  banner + field input at click time; [No] re-syncs the OOUI widget with
  native change/input events. (b) **Copy internal citation on Item pages
  of source-class items** — `Hooks::onBeforePageDisplay`'s Item branch
  detects source classes over instance-of (`isSourceClassItem`) and loads
  `sourcecite` too (bookExcerpt has no classic page; the Item page is the
  only cite surface). (c) **Embed-code chooser** (`resources/gadget.js`):
  "Copy embed code" opens two flavours — internal `{{#content:Q42}}`
  (parser-function wikitext, page-language negotiated) vs the existing
  external `<iframe>` snippet; language selector unchanged. (d) **AddSource
  live label preview** (`resources/addsource-labelpreview.js`,
  `SpecialAddSource::enableLabelPreview`): a read-only "Final label" field
  beside the Title field mirrors the idempotent `disambiguatedTitle` rule
  live on class-scoped manual/review steps (`wbLabelSuffix` config; never
  on the class-picker root or `Special:UpdateSource`).
  (e) **`Special:QuotationsOf` blockquotes** — each quotation renders as
  `<blockquote class="wb-embed wb-embed-quotation">` with the decoded
  multi-line text (`white-space: pre-line`), the item link below, and
  margin-spaced entries (the requested blank line between quotations).

- **Source child-items listing (ADR
  `docs/decisions/source-children-listing.md`)**:
  `Special:ChildItemsOf/<Qid>` lists every item that `part of` the parent
  AND is classified under one of its class's child classes (book →
  bookExcerpt, youtubeChannel → youtubeVideo — config-driven over
  `sourceParents()`), grouped by child class under its plural label
  message; each child links to its own page (classic Source: page when it
  has one, Item page otherwise). `ChildItemFinder` (pure, unit-tested, the
  `QuotationFinder` shape incl. the no-backslash regression) +
  `ChildItemLookup` (MW facade, exception-safe). `{{#child-items-of:}}`
  (magic word `child-items-of`, en/fr/eo) renders one complete table row
  per child class with children on the Source templates
  (`| Book excerpts || N`), nothing otherwise; the parent is a
  parser-cache dependency. Child creation/re-parenting invalidates the
  parent's classic page from the AddSource form + API + Update paths
  (`ChildItemLookup::invalidateParentPages`).

- **OSM place labels (ADR `docs/decisions/place-labels.md`)**:
  `Template:Person`'s place rows render a HUMAN-READABLE label linked to
  openstreetmap.org, not the raw `relation/…` id. Two new string
  properties `place of birth (label)` / `place of death (label)`
  (manifests + `personProperties` keys `placeOfBirthLabel`/
  `placeOfDeathLabel`) capture the Nominatim display name at
  create/update: the harvest auto-match (`harvestContent`), the combobox
  pick (`osmsuggest.js` writes the hidden `placeOfBirthOsmLabel`/
  `placeOfDeathOsmLabel` fields, cleared when the id changes off a pick),
  and the Update prefill (`SpecialUpdatePerson::recordFromItem`).
  `SemanticEntityFlowService` writes a label statement only with its OSM
  id; `UpdateExternalEntityFlow::afterUpdate` drops a stored label when
  its id was replaced without a fresh one (a blanked field keeps both —
  no-clobber). `{{#osm-place:birth|death}}` (magic word `osm-place`,
  en/fr/eo) renders the cell: label linked to the OSM map, raw-id
  fallback. `tools/backfill_osm_place_labels.py` reverse-geocodes the
  existing OSM statements lacking labels (Nominatim reverse, 1 req/s,
  idempotent, `--verify`).

- **Sep-2026 UX batch B (ADR `docs/decisions/ux-batch-2026-09b.md`)**:
  (a) **File: page copy toolbar** — `Hooks::onBeforePageDisplay`'s `NS_FILE`
  branch resolves the file name + media URL into `wbFileName`/`wbFileUrl`
  and loads `ext.libreScienceTools.filepage`, which renders two buttons
  inline right of the file-name title: "Copy internal embed code"
  (`[[File:xxx]]`, or `{{#interactive-svg:xxx}}` when the SVG carries
  `inkscape:label="hotspot-…"` — `wbFileIsInteractiveSvg` from
  `InteractiveSvgDetector`) and "Copy direct link" (the media URL). The same
  module completes the `Special:Upload` hand-off (below). The File page's update
  button is **"Update metadata"** (Special:UpdateFile) and joins this same
  file toolbar instead of a separate block row. PDF uploads keep a
  browser-native iframe viewer (no third-party PDF library) with **no
  custom fullscreen control** — the fixed-position wrapper caused layout
  regressions and the browser viewer has its own (native fullscreen was
  later reinstated for content tables/images; see the content-layout bullet
  below). The **Open in a new tab**
  link is generalised: the File toolbar carries it for every file type,
  `Special:SourceFile` renders it for every preview, and content-page embeds
  get a small `noprint` link (`Media\FileOpenLink` for captioned
  thumbnails/frames; `resources/mediaopen.js` + the `wbEmbeddedFiles` JS
  config map for captionless images, audio/video, PDF/EPUB/DJVU link embeds
  and galleries — one paragraph below a gallery). The client-side caption
  path skips a caption that already carries the server link
  (`.wb-media-open`), so a thumbnail shows it once. Infoboxes
  (`.wb-infobox`, `.wb-image-gallery`) are excluded. The viewer styles live
  in `resources/fileviewer.css` (module `ext.libreScienceTools.fileviewer`);
  the old `pdfviewer.js`/`pdfviewer.css` module is gone.
  (b) **Alphabetical pickers** — `Spec/LabelSorter` (ICU `Collator`,
  locale-aware) sorts Special:AddSource's source-type radio picker and
  Special:AddCollective's class select; the latter also gains localized
  human labels (`libresciencetools-agent-class-*`, en/fr/eo) instead of the
  raw camelCase config keys (the field VALUE stays the class item id, so the
  harvest inference / duplicate guard / statement building are unchanged).
  (c) **Special:Upload** — a second submit button ("Submit and upload
  another image from same author"; `name=wpUpload value=another`, the only
  name core processes) plus the "Copy internal embed code" checkbox (options
  section, default on) and an empty Author/License warning (cancellable —
  attached to the buttons' click so a cancel also stops uploadmeta's async
  resubmit); `Hooks::onBeforePageRedirect` hands off
  `wbuploadcopy`/`wbanother` + the preserved fields to the destination File
  page, `resources/uploadform.js` gates the file picker on the "Source
  filename" (File) radio, opens a **destination tab** for "another" and
  submits the POST through a **same-origin fetch in the original tab**; `resources/filepage.js` signals the opener back to a fresh,
  prefilled upload form on success. On failure the destination tab closes,
  the server error is shown inline, the selected file/fields are kept and a
  stale CSRF token is refreshed; the same fetch is **retried automatically
  once** after the refresh (2026-11-05), and a second failure shows the
  "file still selected" message instead of looping (ADR
  `docs/decisions/upload-another-fetch.md`). A **duplicate/exists warning
  shows the stock warning page immediately**: the response's own stash form
  (`wpSessionKey`) is re-submitted in this tab with a hidden `wpUpload`; the
  old "Review" interstitial re-submitted the ORIGINAL form (no submit
  button → no `wpUpload`, so core cancelled the upload) and was removed.
  **Clipboard-blocked copy fallback (2026-09-28):** a page-load
  clipboard write is not allowed without a user gesture (Firefox rejects it,
  Chromium only auto-grants a focused tab), so `filepage.js` attempts the
  copy best-effort and, on failure, renders a persistent one-click
  `[[File:xxx]]` notice (`wb-uploadcopy-notice` + `libresciencetools-upload-copyembed-notice`,
  en/fr/eo) — the copy can never be silently forced on page load. See
  `SimpleMathJax/VENDORED.md` for the companion quote-guard
  paragraph-break fix (the `Atom#Elements` bold regression).

- **Oct-2026 upload-another recovery (ADR `docs/decisions/upload-another-fetch.md`)**:
  the "Submit and upload another image from same author" flow no longer
  POSTs into the pre-opened blank tab (which could lose the MediaWiki
  session and show `session_fail_preview`). `resources/uploadform.js` posts
  through a same-origin `fetch` POST in the original tab,
  keeps the form/file on failure, shows the server error inline, refreshes a
  stale CSRF token via `action=query&meta=tokens&type=csrf`, and closes the
  destination tab. `Hooks::onBeforePageDisplay` adds the
  `wb-upload-token-failed` body class the response reader uses;
  `resources/uploadmeta.js` fires `libreScienceTools.uploadmeta.failed` when
  its Wikimedia blob conversion aborts; `filepage.js` renders an explicit
  "Upload another from same author" link for a reopened File: page.

- **Rich content + math note + content-page reference toolbar (ADR
  `docs/decisions/rich-content-and-math-note.md` +
  `docs/decisions/content-page-reference-toolbar.md`)**: (a) **Quotation
  payloads are full wikitext** — `[[File:…]]` media, links, emphasis and
  `$…$` render on `{{#content:}}`, `Special:QuotationsOf` and the embed
  surfaces via the new `Content/RichTextRenderer` (parser-context
  `recursiveTagParse`; parser-less `ParserFactory` + a `RichTextResult`
  carrying the parser-output modules). The embed renderer substitutes the
  parser HTML AFTER its `removeSomeTags` re-pass (a per-render token), and
  `RenderResult` now carries the extra modules/styles that `Special:Embed`
  loads (e.g. SimpleMathJax for a note's `$…$`). `video`/`audio`/`svg`
  remain barred. (b) **The math accompanying note** — new `note` string
  property (manifest + seed `note` config key, nullable for pre-seed
  instances), a math-only `note` textarea on Add/Update (prefilled decoded),
  rendered below the expression in a `.wb-embed-note` block;
  `{{#content:Q…|noNote}}` (`ParserFunctions/ContentArgs::noNote`,
  case-insensitive) suppresses it. (c) **Classic content-page toolbar** —
  `resources/contentpagetoolbar.js` renders "Copy internal mention"
  (formerly the misnomer "Copy internal reference") and "Copy citation"
  inline next to the title on ordinary content pages (the
  `Hooks::onBeforePageDisplay` branch sets `wbReferenceSnippet` via
  `Spec\MentionSnippet` and `wbCitePage`), copying the normalized
  `[[Page name]]` snippet / opening the page-citation popup;
  File:/per-kind/entity pages keep their own toolbars (see the
  classic-page-citation ADR).
  **Re-seed required** (new property). Tests: `run_e2e.py rich`
  (self-cleaning), `run_wiki_ux_e2e.mjs`, `run_addmath_ux_e2e.mjs`,
  `SpecialContentFlowServiceTest`/`FieldMapTest`/`ContentArgsTest`.

- **Upload image tools + plain-wikitext `{{#content:}}` + AddMath note (ADR
  `docs/decisions/upload-image-tools-and-plain-content.md`)**:
  (a) **`{{#content:}}` expands to REGULAR WIKITEXT** — `ContentPayload`
  returns `noparse=false, isHTML=false` (the default `noparse=true` would
  render links/`[[File:…]]` literally) and no longer loads the embed module:
  quotation → its wikitext (the consumer wraps it in `<blockquote>`), math →
  a display `$$…$$` span rendered by SimpleMathJax (the reported broken
  `.wb-embed` left border on an inline math span), code → a stock
  `<syntaxhighlight>` block. `Content/ContentWikitext` is the pure assembly
  (unit-tested). Embed surfaces (`Special:Embed`/`action=embed`/
  `Special:QuotationsOf`) keep their framed chrome.
  (b) **AddMath note** — the math-only `note` field now sits directly BELOW
  the Content field, and the live preview (`contentformpreview.js`) shows both the
  KaTeX expression and the note (inline `$…$` typeset by the same KaTeX).
  (c) **Upload image tools** — new shared `resources/uploadimage.js`
  (Special:Upload + Add\*/Update\* portrait/logo, discovered from the file
  field's name): a local-file preview (thumbnail + pixel/byte size, the URL
  mode already had one), a client-side **Canvas resize** (downscale-only to
  a 2000 px longest edge, JPEG/PNG/WebP, EXIF-aware) and **extension
  auto-correction** (the file extension follows the MIME). No maintained
  MediaWiki extension does pre-upload resize (mediawiki.org survey), so the
  resize is a small Canvas implementation — no new dependency. Options
  default ON. Server-side auto-correct: Add\* via
  `ImageUploadHelper::destName(..., preferMime: true)`, Special:Upload via
  the new `UploadForm:BeforeProcessing` handler
  (`UploadHooks::onUploadForm_BeforeProcessing`, relabels the destination
  from the sniffed MIME before verification — covers JS-off). i18n keys
  `libresciencetools-upload-resize`/`-autoext`/`-resizing` (en/fr/eo). No
  vocabulary/seed/config-map change; deploy = extension rsync + php-fpm
  restart + parser-cache purge.

- **Source editor field + person resolution (ADR
  `docs/decisions/source-editor-field.md`, Jan 2027)**: new wikibase-item
  property **`editor(s)`** (fr *éditeur(s)*, eo *redaktisto(j)*; align P98;
  `sourceProperties.editors`), exposed on `book` and `book-excerpt`
  (`SourceFieldMap` ALL_FIELDS/ENTITY_FIELDS/CLASS_FIELDS, schema = comma
  item ids). `SourceFlowService` writes one statement per editor and
  validates them with the generalised `validateAgentField` (shared with
  authors). `Special:AddSource` gains an editors person panel
  (`Fields/PersonPanelFields`, prefix `editor`, target `editors`) +
  agent-class combobox; `Flow/PersonPanel::targetField()` centralises the
  prefix→field map; `Special:UpdateSource` prefills the ids.
  `action=addsource` accepts `editorNames`/`editorNameFormat`/
  `editorDecisions`/`editorDetails`/`editorUpdateExisting`; the read-only
  resolver is **`action=personresolve`** (`Api/ApiPersonResolve`, result key
  `personresolve`) with `authorresolve` kept as a legacy alias
  (`Api/ApiAuthorResolve`). Citation: `citation-property-map.json` gains
  `editor` → `editor(s)`, `citation-source-type-map.json` maps
  `book excerpt` → `chapter`; `StatementToCslConverter::addNameList`
  generalises the author loader (CSL `editor`); `BibtexSerializer` emits
  `editor = {…}`, `RisSerializer` `A2  - …`. Tests: flow/converter/formatter
  units + E2E book-excerpt editors. Deploy = property import + re-seed +
  extension rsync + `importCitationMap.php --force` + parser-cache purge.
- **Source abstract as a monolingual-text statement (ADR
  `docs/decisions/source-abstract-statement.md`, Jan 2027)**: the scholarly
  abstract is no longer page prose. New monolingual-text property
  **`abstract`** (fr *résumé*, eo *resumo*; `sourceProperties.abstract`) —
  one statement per language — plus the string qualifier property
  **`content source`** (`sourceProperties.contentSource`). `abstract`
  is exposed for scholarly-article, conference-paper and book-excerpt
  (`SourceFieldMap` schema: flat string shorthand in the source language —
  the `language` field when one BCP-47 code, else `labelLanguage` — or a
  `{language, text, provenance}` row list); `Spec/AbstractValue` normalizes
  and reads the rows, `SourceFlowService` writes one claim per language
  (escape-at-rest `PayloadCodec`, qualifier attached) and `applyUpdate`
  replaces PER LANGUAGE (listed language replaced, blank text clears it,
  unlisted kept). The AddSource review/manual form carries a language+text
  cloner (`Fields/TranslationCloner`, subfields `language`/`text` +
  `provenanceKind`/`provenanceDetail`) for the three classes — the ONLY
  abstract surface (the content-step textarea was removed, see
  `docs/decisions/source-single-form-step.md`). UpdateSource prefills the
  rows and provenance and rebuilds them (a blank provenance removes the
  qualifier). New `{{#source-abstract:}}` parser function (magic
  word `source-abstract`, en/fr/eo; `ParserFunctions/SourceAbstract`) renders
  the blocks + attribution line; `SourcePageSkeleton` writes
  `== Abstract ==\n\n{{#source-abstract:}}`. Backfill:
  `maintenance/backfillAbstractStatements.php` (dry-run default, `--execute`,
  `--page=`, `--verify`, idempotent; `Spec/AbstractSection`). Deploy =
  property import + re-seed + extension rsync + parser-cache purge + the
  backfill run.
- **One form step + editable provenance + fetch-abstract button (ADR
  `docs/decisions/source-single-form-step.md`, Jan 2027)**: the separate
  content review step is REMOVED from every Add* flow (`/review/<i>/content`,
  `/manual/content` routes and their machinery deleted). Page prose lives
  on the main review/manual form: `Spec\ContentFieldMap` (class→keys) +
  `Fields\ContentProseFields` (textarea + provenance controls); classes:
  scholarlyArticle keywords; book summary+keywords; song intro+lyrics; film
  intro+plot; webpage summary+keywords; website/youtubeChannel intro;
  video/youtubeVideo keywords; Person biography (Update* forms do not edit
  page prose). Webpage summary comes from the URL-first `description`
  (blank stays blank). `Spec\ContentProvenance` is the ONE provenance rule:
  known provider keys (openalex/crossref/wikipedia; legacy `site` read),
  an http(s) URL, or a short single-line free text; forms collect a kind
  select (none/OpenAlex/Crossref/Wikipedia/URL/other) + detail text;
  labels "Abstract provenance" / "<Field> provenance"; the abstract row key
  is `provenance` (qualifier `content source`); a blank provenance on update
  REMOVES the qualifier (no preservation fallback); attribution rendering
  links URLs and escapes free text. The pick-time OpenAlex/Crossref fetch
  still prefills; a DOI/OpenAlex id typed for the first time on the form
  reveals a **Fetch abstract** button (`resources/abstractfetch.js`) that
  calls the new login-gated read-only `action=sourceabstract`
  (`Api\ApiSourceAbstract` → ProviderClient) and fills the cloner row +
  keywords + provenance. API: `keywords` + `keywordsProvenance` fields
  (page prose) for scholarly-article, book, webpage, video, youtube-video;
  contract re-emitted + MCP pinned copy refreshed. `resources/provenance.js`
  toggles cloner-row provenance details. Deploy = extension rsync +
  php-fpm restart + message/objectcache purge + parser-cache purge (no
  vocabulary/seed change).
- **Source table of contents (ADR `docs/decisions/source-table-of-contents.md`)**:
  the new **`table of contents`** string property (fr *table des matières*,
  eo *enhavtabelo*; `sourceProperties.tableOfContents`, re-seed required) is
  exposed by the long-content source classes (book, book-excerpt,
  scholarly-article, conference-paper, report, document, thesis, manuscript,
  transcript, legislation, bill, treaty, video, film, youtube-video,
  interview, presentation, text) as a multiline textarea on
  `Special:AddSource` / `Special:UpdateSource`; stored as a string statement
  by `SourceFlowService::statementSpecs` and included in the field contract.
  `{{#source-toc:}}` (magic word `source-toc`, en/fr/eo) renders a
  collapsible `<details class="wb-source-toc">` block on the Source: page
  (parser-cache dependent; nothing when empty), styled by
  `ext.libreScienceTools.sourcetoc`; the long-class Source templates carry
  the function after the infobox.
- **Source LLM context + page range (ADR
  `docs/decisions/llm-context-source-raw.md`)**: `Hooks::wireLLMContext`
  points a `Source:` page's LLM context at `Special:SourceText/raw/File:…`
  when the item links a PDF with an extracted companion (`wbLLMContextUrl`)
  and sets `wbLLMContextPageRange`; the dropdown gains optional page-range
  number fields building `/page/N` or `/page/N-M` for Link only / Full text /
  Prompt snippet (invalid input shows a localized error; HTTP 403 shows the
  permission-denied message).
- **Raw source text endpoint + page-delimited extraction (ADR
  `docs/decisions/source-raw-text-endpoint.md`)**: `PdfTextExtractor` stores
  page-delimited Markdown (`<!-- wb-page:N -->` markers from Tika's HTML
  `<div class="page">` output, `Pdf\PageDelimitedMarkdown`); a marker-less
  old companion counts as stale so the existing `extractPdfText` queue
  backfills it. `Special:SourceText/raw/File:X.pdf[/page/N | /page/N-M]`
  returns plain text with the access file's gate (internal-use files require
  login), the physical-page warning and — for documents above
  `LibreScienceToolsSourceTextTocThreshold` (10) pages with no page suffix —
  the Source item's `table of contents` plus the `/page/<start>-<end>`
  instruction (fallback: full text).
- **Chunked large-PDF Tika extraction (ADR `docs/decisions/pdf-chunked-extraction.md`)**:
  `Pdf\PdfPageSplitter` (Ghostscript page count + `proc_open` argv split),
  `Pdf\PdfChunkState` (pure state transitions), and `PdfTextExtractor`
  resumable chunking above `pdfChunkPages` (default 25): one batch per
  `extract()` call returns `progress`; `ExtractPdfTextJob` loops within
  `pdfChunkWorkerBudget` and pushes a continuation; per-batch Tika failures
  split recursively. Small PDFs / no `gs` keep the one-shot path. Q5206 and
  other pre-existing large PDFs need `enqueuePdfExtractions.php --scan=500`
  after deploy.
- **Bounded PDF extraction: deadline, split cache, text-layer fast path, page
  cap (ADR `docs/decisions/pdf-extraction-budget.md`, 2026-12-29)**: the
  chunked path is bounded by a wall-clock deadline — pure
  `Pdf\ExtractionBudget` (30 s minimum split window, timeout clamping) is
  threaded through `PdfTextExtractor::extract( …, ?float $deadline )` →
  `extractChunked()` → `extractRange()` and `ExtractPdfTextJob` passes
  `microtime(true) + pdfChunkWorkerBudget`; deadline expiry throws the
  internal `Pdf\ExtractionBudgetException`, caught as `status: progress`
  with the state untouched (never `error`), and halving only recurses when
  ≥ 30 s remain. Split chunks are cached next to the state files
  (`PdfChunkState::chunkCacheName` `<key>.pages-<from>-<to>.pdf`, cleaned by
  `cleanupChunkState()` and on state reset). `pdfSplitTool` (`gs` default /
  `qpdf` object copy via `qpdf --empty --pages`, gs fallback + page count;
  pure `qpdfSplitArgs`/`gsSplitArgs`). `TikaClient::extractPaginatedMarkdown`
  takes an OCR strategy (`OCR_AUTO`/`OCR_NO`): the no-OCR pass uses Tika 4's
  named preset route `/tika/preset/<no-ocr>/html` (the `X-Tika-PDFOcrStrategy`
  header is silently ignored by Tika 4.2.0 — verified on the host), keeps the
  result only when `TikaClient::hasTextLayer` sees ≥ 120 non-whitespace
  chars/page, else re-extracts with OCR auto; a missing preset (404) is
  remembered per client and degraded to OCR auto (warned once per batch).
  `pdfExtractMaxPages` (default 0 = unlimited) makes `extract()` return
  `skip` "too large for automatic extraction (N pages > limit)" (forced /
  in-progress runs continue). No seed change; a killed worker leaves the job
  claimed (operator clears the row).
- **PDF → Markdown extraction (ADR `docs/decisions/pdf-text-extraction.md`)**:
  Apache Tika 4 (host loopback `127.0.0.1:9998`, OCR `AUTO`) extracts every
  access-file PDF to a deterministic `<name>.extracted.txt` companion File
  (Markdown; `.txt` avoids a per-instance MIME map). The companion carries
  the source PDF's `InternalFile` marker/category, so nginx gates internal
  extractions identically. A sitelinked `access file` item for the `.txt`
  page is pointed at by the new **`extracted text`** (wikibase-item)
  qualifier on the Source's `has access file` statement
  (`AccessEntries::attachExtractedText`; WDQS reverse lookup or `--source`).
  `Special:SourceText?file=File:X.pdf` and `action=sourcefiletext` read it
  with the source file's access rule (public = anyone, internal = login);
  `Special:SourceFile`, the File toolbar and `{{#source-access:}}` link it.
  Every PDF upload (Special:Upload, `action=upload`, `action=accessupload`,
  AddSource/UpdateSource access files) enqueues one **extractPdfText** job
  (`Jobs/ExtractPdfTextJob`, deduplicated; `lazyPush`); after every Source
  create/update `PdfTextExtractor::reconcileSourceExtractions()` attaches an
  existing companion's `extracted text` qualifier immediately or enqueues a
  job with `source => Q…` (the job's link-only branch handles a current
  companion); `UpdateSource` keeps unchanged access statements and preserves
  the qualifier across same-file metadata changes. The type is excluded from the
  default queue and drained by a dedicated 10-minute worker
  (`runJobs.php --type=extractPdfText --maxjobs=1 --maxtime=480`), so OCR
  never occupies the shared `runJobs.php` cycle. A failed extraction is
  retried up to `maxTries` (3) then pruned.
  `maintenance/extractPdfText.php` stays the manual/backfill tool;
  `maintenance/enqueuePdfExtractions.php` remains the repair/backfill tool.
  The MCP
  `get-file-text` tool calls the API and
  returns the Markdown; `get-file-content` stays the local/bytes path.
  Deploy: D1 property importer + full seed re-emission
  (`sourceProperties.extractedText`), `$wgFileExtensions[] = 'txt'`, the
  Tika loopback publish, the queue settings + worker cron, and a
  parser-cache purge.
- **Pre-upload image editor (ADR `docs/decisions/upload-image-editor.md`)**:
  a vendored **TOAST UI Image Editor** 3.15.3 + `tui-color-picker` 2.2.8
  (`resources/tui-image-editor/`, MIT, SHA-256 + refresh in `VENDORED.md`)
  gives crop / flip / rotate / filter on `Special:Upload`, the Add\*/Update\*
  portrait/logo fields and the Add\* multi-image dialog. The bundle is loaded
  **on demand** (`ext.libreScienceTools.imageeditor`) only when the user clicks
  **Edit image**; the editor's Google Analytics ping is disabled by
  `resources/tui-telemetry-off.js` (loaded first) and
  `usageStatistics: false`. Apply exports `editor.toDataURL()` into a new
  `File` that replaces the input's file and re-enters the existing
  preview/resize/auto-extension pipeline. Raster only (JPEG/PNG/WebP); SVG and
  animated GIF are deliberately untouched. The dialog tints its chrome with
  Codex theme tokens and inverts icons in night mode. No page loads the module
  by default; deploy = extension rsync + php-fpm restart + message-blob purge
  (new i18n keys) + cache purge. **Entry points:** on `Special:Upload` the
  **Edit image** button sits under the local preview; on Add\*/Update\* it is
  inside the **Add image** dialog (`mediaeditor.js`). That dialog used to
  throw `ReferenceError: urlInput is not defined` on open (OOUI "Something
  went wrong"), making the editor unreachable there — fixed 2026-11-23 (see
  the source-memory ADR too).

- **Media URL cache-busting + File page bulk version delete (ADRs
  `docs/decisions/media-url-cache-busting.md`,
  `docs/decisions/file-page-bulk-version-delete.md`, Dec 2026)**:
  (a) `Media\MediaUrl` versions every wiki-generated media URL with the
  file timestamp (`?_=<TS_MW>`, core's parameter). The new
  `ThumbnailBeforeProduceHTML` handler rewrites `src`, every `srcset`
  candidate and the `file-link` href (content embeds, galleries, infoboxes,
  the File page `fullImageLink`, file-history thumbs); `wbEmbeddedFiles.url`,
  `wbFileUrl` and the `{{#item-image:}}` gallery are versioned explicitly.
  `/images/` is `public, immutable`, so a re-upload now changes the URL
  instead of leaving the old bytes in Cloudflare/browser caches for 14 days.
  Foreign repos, already-versioned URLs and wiki-page links are skipped.
  Deploy needs the parser-cache purge so cached pages re-render with the
  new URLs. Tests: `tests/Unit/MediaUrlTest.php`,
  `tests/e2e/run_media_cache_e2e.py`.
  (b) `resources/filepage.js` adds **Delete all previous versions** to the
  left of the re-upload link for users with the `delete` right
  (`wbFileCanDeleteVersions`): a destructive OOUI confirmation, then one
  `action=delete&oldimage=<archivename>` per archived revision (current
  kept), progress via `mw.notify`, i18n en/fr/eo. Irreversible from the
  interface; admin undelete remains. Browser test:
  `tests/e2e/run_media_ux_e2e.mjs` (also asserts the image editor canvas is
  non-empty and the dialog fits the viewport — the editor now initializes in
  the READY phase with pixel sizing instead of a 0×0 `getSetupProcess`).

- **Copy internal mention + quotation attribution + fictional-character
  aliases (ADR `docs/decisions/mention-and-quotation-attribution.md`,
  `docs/decisions/fictional-character-alias.md`)**: (a) every classic per-kind
  page (`Source:`/`Person:`/`Collective:`/`FOSS:`/`Software:`) gains a "Copy
  internal mention" button — `Hooks::wireMentionButton` sets `wbMentionLink`
  and loads `ext.libreScienceTools.mention` (`resources/mention.js`), which
  copies the bare `[[<page>]]` and sits to the right of the "Copy internal
  citation" button when present. `Hooks::onHtmlPageLinkRendererBegin` renders
  an UNPIPED classic-namespace link with the namespace stripped (and Source
  italicised); `Spec/InternalMention` owns those rules. Piped links keep
  their caption.
  (b) `{{#content:}}` quotations
  gain an attribution line `-author, ''[[Source:page|label]]''` below the
  payload — `ContentWikitext::quotationAttribution` (pure) assembled in
  `ContentPayload` from the `attributed to` / `source` statements (plain
  italic label when the source has no page; the author/source pages are
  parser-cache dependencies). (c) `Special:AddFictionalCharacter` gains a
  comma-separated `alias` field (the fictional-character field-map kind),
  harvested from Wikidata aliases (`WikidataCore::aliasValues` →
  `PersonRecord::aliases`) and written as item aliases (create; no-clobber
  update — `Item::setAliases` takes a `string[]`), prefilled by
  `Special:UpdateFictionalCharacter`. No vocabulary/seed change (aliases are
  terms, not statements); deploy = rsync + php-fpm + parser-cache/message
  purge; the `MediaWiki:Sidebar` semantic-tools entry is an on-wiki deploy
  step.

- **Quotation translations + IDN URLs (ADR
  `docs/decisions/quotation-translations.md`)**: (a) a NEW monolingualtext
  **`translation` property** (manifest + config map `translation` +
  `LibreScienceToolsConfig::translationPropertyId()`) holds the ADDED
  translations of a quotation; the `content text` claim stays the ORIGINAL.
  `Special:AddQuotation` (quotation only) gains an HTMLForm **`cloner`**
  "Add translation" field (language combobox + translated-text textarea per
  row; `resources/translations.js` guards the `✕` delete control with an
  `OO.ui.confirm()` capture-phase listener). `SpecialContentFieldMap` gains
  `translations` (quotation only); `SpecialContentFlowService::prepare()`
  validates each language (blank/duplicate/same-as-original rejected) and
  escapes the text; `statementSpecs()` writes base → payload property,
  translations → `translation` (separate properties make the update
  no-clobber clean: an absent key preserves, a present-empty list clears).
  `action=addspecialcontent` accepts `translations` as a JSON array string;
  `Special:UpdateQuotation` prefills the rows (decoded).
  `{{#content:Q|fr|en}}` renders the original followed by one
  `'''fr translation:'''` block per requested language, or the localized
  `{code} translation not found` fallback; `ContentArgs::languages()` parses
  the codes, `ContentWikitext::quotationTranslations()` assembles the blocks,
  and `ContentPayload` negotiates over base+translations when no language is
  given. `ContentRenderer::extractPayload()` unions the translation claims so
  the embed surfaces' `lang=fr|eo|all` keep working. Seed dogfood = base en +
  fr/eo translations; `tools/migrate_quotation_translations.py` migrates the
  existing multi-claim `content text` items (**re-seed required**; no
  LocalSettings change). (b) **IDN URL hosts** — `SsrfGuard::isPublicHost()`
  accepted only ASCII hosts, so `Special:AddSource/website|webpage` rejected
  `https://républiquedeslettres.fr/…`; `SsrfGuard::hostToAscii()` (ext-intl
  `idn_to_ascii`) now checks the punycode form and `asciiUrl()` punycodes the
  host for the fetchers while the stored/displayed URL stays Unicode.

- **Content preview + conditional infobox rows + Person quotations (ADR
  `docs/decisions/content-preview-and-infobox-rows.md`)**:
  (a) **Content-form live preview** — `resources/contentformpreview.js`
  parses the Note through `action=parse` (injecting the HTML) and typesets
  inline `$…$` over the parsed text nodes; a latest-wins guard + a
  plain-text fallback keep the preview robust. `mediawiki.api` joined the
  module deps.
  (b) **Content-item Item: page preview** — `Hooks::onBeforePageDisplay`'s
  Item branch detects the content kind (the `updateTargetForItem` scan) and
  loads `ext.libreScienceTools.contentpreview`
  (`resources/contentpreview.js`, `wbContentPreviewItem`): it fetches
  `action=embed` and injects the framed fragment into `.wb-content-preview`
  directly below `.wb-embed-toolbar` (order-independent insertion via the
  shared `toolbar.getRow()`), then
  fires `ext.libreScienceTools.embedContentAdded` — `math.js`/`code.js` now
  (re-)render on that hook (`code.js` skips already-highlighted blocks).
  (c) **`{{#statement-row:Label|property}}`** (magic word `statement-row`,
  en/fr/eo; `includes/ParserFunctions/StatementRow.php`) — the
  `{{#quotations-of:}}` pattern for ordinary infobox rows: resolves the
  sitelinked item (or an explicit id), resolves the property label through
  the WikibaseClient property-label resolver (or takes a `P…` id, or the OSM
  keywords `osm-birth`/`osm-death`/`osm-jurisdiction`), and emits a COMPLETE
  `\n|-\n| Label || {{#statements:P…}}` row only when the item has data —
  nothing otherwise (ParserFunctions `#if` is not installed). Resolver
  failures fail OPEN; an unknown label hides. The nested `{{#statements}}`
  carries `|from=Q…` for an explicit item; the value renders exactly as
  before. The on-wiki infobox templates are migrated by
  `tools/rewrite_infobox_templates.py` (dry-run default, `--apply`; pure
  `rewrite_template`/`add_quotations_by_row` unit-tested) — a POST-deploy
  step (the function must exist first). The image cell and the Access cell
  are left untouched.
  (d) **Person: "Quotations" row** — `QuotationFinder::findForPredicate()`
  (a thin `findForSource()` wrapper) + `QuotationLookup::findByAuthor()`
  (the `attributed to` provenance) back the new `{{#quotations-by:}}`
  (magic word `quotations-by`, en/fr/eo),
  `Special:QuotationsOf/<Qid>/author`, and
  `QuotationLookup::invalidateClassicPages()` (the renamed
  `invalidateSourcePages`, called with source + author ids by the content
  create/update paths). `Template:Person` gains the row via the migration
  tool. No vocabulary/seed/config change; the two deploy steps are the
  extension rsync + parser-cache purge, then the template migration.
  (e) **Preview mode + richer previews (ADR
  `docs/decisions/classic-page-citation-and-preview.md`)**:
  `action=embed` gains `preview=1` (used by the Item-page preview +
  the Add* success popup; the framed embed surfaces are unchanged). A
  quotation preview renders the ORIGINAL + the reader-language translation
  (when present) + the `-author, ''source''` attribution line (the shared
  `Content/ProvenanceWikitext`, also used by `{{#content:}}`); the math
  note now carries a PLAIN `.wb-embed-note` wrapper (no `.wb-embed` chrome
  — the stray line) and the Item page typesets its inline `$…$` with the
  vendored KaTeX (`resources/inlinekatex.js`). The Add* "Add more" submit
  appends `?created=<Qid>`, and `resources/addmore.js` opens a success
  dialog with the same preview + the entity actions.

- **Oct-2026 UX batch (ADRs `docs/decisions/semantic-entity-label-language.md`,
  `upload-source-memory-dragpaste.md`, `printable-version.md`)**:
  (a) **Label language on every semantic-entity Add\* form** — the AddSource
  `labelLanguage` contract (the separate term language the label/description/
  aliases are stored under, default `en`) is added to
  `SemanticEntityFieldMap::ALL_FIELDS` + every `KIND_FIELDS` entry (person/
  software/collective/fictional-character/other) and to the
  `action=addsemanticentity` API; `SemanticEntityFlowService::buildItem` /
  `applyUpdate` write the terms under it (move-on-change,
  chosen-language-only) and a blank update keeps the item's current language
  (`UpdateExternalEntityFlow::updateTermLanguage` is now the generic
  contract). The shared `SpecialAddExternalEntity::labelLanguageFieldSpec`
  combobox is exposed by the four Add\* forms; `Update*` `recordFromItem`
  prefills the item's language. Field contract re-emitted + MCP server
  pinned copy/validators refreshed.
  (b) **Special:Upload source memory + drag/paste** — `wbsourcetype`
  (the blob fallback's original selection wins over the converted
  `wpSourceType`) preserves the source radio across "upload another";
  the **dependency-free** `resources/uploadpaste.js` (RL module
  `ext.libreScienceTools.uploadpaste`, NO dependencies) owns the intake: a
  dropped image on the Source-filename area and a pasted image **anywhere
  on the page**. Both switch to File, enable the file input explicitly (core's
  radio handler may not be bound yet; a disabled control is excluded from
  `FormData`), fill the picker and fire `change`, so the shared
  preview/resize runs. The paste listener is document-level because a paste
  event fires on the focused element and a fresh load focuses `<body>`; the
  image is read from `clipboardData.files` or `items`. A file pasted before
  the form is parsed is queued and filled at DOM ready. A hint + drop
  highlight (`uploadform.css`) and a notification fallback when `FileList`
  is not settable (or the file input is missing) accompany it; a paste is
  ignored while an image editor dialog is open. **Why dependency-free
  (2026-11-23):** `uploadform.js` statically depends on `uploadmeta`
  (→ `oojs-ui`) and `uploadimage`, so it only executed ~0.4 s after
  `DOMContentLoaded` (longer cold) — a paste in that window was silently
  dropped ("paste works only some of the time"). `uploadform.js` now keeps
  the submission/enhancement logic, retries its init at `DOMContentLoaded`,
  and the page-flow E2E asserts the intake module has no `dependencies`.
  The Add\* multi-image dialog (`mediaeditor.js`) gained the same
  `files`-or-`items` fallback and a document-level paste while open; it also
  declares the previously missing `urlInput`/`existingInput` widgets (the
  existing-file one wired through the shared `fileselect.js`
  `wireWidget()`), fixing the `ReferenceError` that made "Add image" show
  OOUI "Something went wrong".
  **Clipboard submission fix (2026-11-08):** OOUI submits the
  source through a hidden `wpSourceType` input; the paste path switched only
  the visible File radio, so the hidden value stayed `Url` and the pasted
  file was posted as a URL upload (submission never landed).
  `selectSourceType()` now updates both. `uploadimage.js::syncDest()` no
  longer dispatches a `change` on `#wpDestFile` when the name is unchanged,
  and its submit-button sync is silent — core inserts an uploadwarning
  spinner on every `change`, so repeated clicks accumulated spinners and
  aborted API calls.
  (c) **Printable-version enhancements** — `ext.libreScienceTools.print`
  (loaded on existing article pages; Special:/Item:/Property:/File:
  excluded) sets `wbPrintTitle = Title::getSubpageText()` (namespace +
  subpage parent dropped), hides the subpage breadcrumb and injected
  toolbars in print, prints a centered `by A, B, and C` line from the
  registered, non-bot contributors ordered by revision count
  (`prop=contributors&pcexcludegroup=bot` + a capped revision-count walk;
  Oxford comma, localized separators), adds a **Download** button that
  **joins the page's existing action toolbar** (one row): the inline
  `.wb-content-page-toolbar` on ordinary content pages, else the shared
  `.wb-embed-toolbar` row (`Hooks::wirePrintModule` sets `wbPrintToolbar`;
  `print.js` creates-or-reuses the row; `contentpagetoolbar.js` appends to the
  same inline row). Its menu offers **PDF** (the print popup / cover page),
  **HTML** (standalone `action=parse` document with absolute links), and
  **Wikitext** (raw wikitext expanded through `action=expandtemplates`, so
  `{{#content:}}`/templates become actual wikitext). The module intercepts the
  core sidebar `javascript:print();` link **in the capture phase** (core's
  `mediawiki.page.ready` binds its own `#t-print a` handler that calls
  `window.print()`; a bubble-phase listener ran too late and the print dialog
  opened alongside the popup — capture + `stopPropagation` beats it), and
  opens an "Add a cover page" popup option for the PDF path (centered serif
  cover, `page-break-after: always`). Ctrl-P without either entry point keeps
  the browser default (`body.wb-printing` gates the title swap).

- **Nov-2026 index/print batch (ADR
  `docs/decisions/nov-2026-source-index-archive-print-citations.md`)**:
  (a) content-page H1s render the namespace name as an index link —
  `NamespacePageTitle::html()` emits muted `wb-namespace-in` /
  `wb-namespace-name` spans (the page-title sanitizer strips `<a>`), and
  `resources/namespacepagetitle.js` wraps the name in an `<a>`;
  (b) new `Special:EntityIndex/<namespace>` lists top-level, non-redirect
  pages alphabetically with `from` cursor pagination and a 10–200 `limit`
  (default 100, `Spec/EntityIndexPaging`), reached from that H1;
  (c) archive pages (`Source:*/archivedText`) carry `<br><a>Dismiss</a>`
  (theme-token banner colours) and a special print cover
  (`wbPrintArchive`, `Spec/ArchiveCover`) naming the source work + archive
  provenance, with no contributor line and a source-title PDF filename; the
  cover option is default-checked;
  (d) the AddSource archive-help line is removed.
  No vocabulary/seed/config-map change; deploy = extension rsync + php-fpm
  restart (+ the runbook's objectcache/message purge).
- **Canonical page-action-toolbar order (ADR
  `docs/decisions/page-toolbar-order.md`)**: a new shared
  `ext.libreScienceTools.toolbar` module (`resources/toolbar.js`) ranks each
  toolbar control (`data-wb-order`) and re-sorts the row, so the block
  `.wb-embed-toolbar` (entity + classic per-kind pages) and the inline
  `.wb-content-page-toolbar` render ONE deterministic left→right order —
  update basic information / edit content (10) → copy internal citation (20)
  → copy internal mention (30) → copy embed code (40; flavour chooser 41,
  language select 42) → copy citation (50) → print this page (60) —
  regardless of module load order and the asynchronous embed/citation probes.
  The sort moves DOM nodes, so the keyboard tab order matches the visual
  order; a no-op sort is skipped, so a live popup/focused control is never
  detached. `updatebutton.js`, `entityactions.js` (embed/citation/internal
  citation), `mention.js`, `sourcecite.js`, `contentpagetoolbar.js`,
  `print.js` and `addmore.js` all route through it, and the Add\* success popup
  row shares the same ranks. **Placement (2026-10-22)**: `getRow()` /
  `insertBelowTitle()` insert the block row (and the content preview) INSIDE
  `#bodyContent`, immediately before `#mw-content-text` — below the whole
  title chrome. Do NOT insert after `#firstHeading`: Vector 2022 wraps it in
  the flex `.vector-page-titlebar`, so the row became a flex item beside the
  title and a long preview squeezed the h1 to one character per line (the
  Item:Q2274 report). Neither may the row be a SIBLING of `#bodyContent`:
  `main#content` is a CSS grid in Vector 2022, and an unplaced child lands in
  the spare column, squeezing the content column (found live on the first
  deploy). No server/config change; deploy = extension rsync + php-fpm
  restart. Regression: `run_wiki_ux_e2e.mjs` asserts the DOM order on a
  provision `Source:` page (all six), on a Main-namespace content page
  (mention → citation → print), and that the Item-page preview + toolbar
  sit inside `#bodyContent` before `#mw-content-text`, never in
  `.vector-page-titlebar`, with an unsqueezed title.

- **Oct-2026 bug + language batch (ADR `docs/decisions/wiki-bug-fixes-2026-10.md`)**:
  (a) **AddMath Note `$$…$$` preview** — `resources/inlinekatex.js`
  `typesetInlineMath` now matches delimiters LONGEST-FIRST (`$$…$$`/`\[…\]`
  display before `$…$`/`\(…\)` inline; an unbalanced opener is skipped whole),
  fixing the note where the inner `$…$` was rendered and the outer `$` left
  literal (`contentformpreview.js` `renderNotePlain` and `contentpreview.js` share the
  helper). (b) **Date fields** — `UpdateExternalEntityFlow::timeValueForProperty`
  normalizes year/month `00`→`01` (matching the harvest). The
  `resources/datefields.js` date-widget normalizer of this batch was
  **superseded** by the signed text fields in the October 2026 Add\* UX batch
  (`add-ux-batch-2026-10.md` §4); the widget module is removed. (c) **bookExcerpt language inheritance**
  — `SpecialAddSource::inheritBookExcerptLanguage` defaults the
  language/additionalLanguages/labelLanguage fields from the parent book's
  `language` statement(s) + label term language at FORM LOAD when the parent
  is known (the `?parent=` deep link or a previous submit); `youtubeVideo`
  is out of scope. (d) **"Add section" page action** —
  `Hooks::addSectionAction` inserts the `appendsection` view
  (`ca-appendsection`, `?action=appendsection`) between Edit/View source and
  View history on classic article pages (core only renders its own
  `addsection` item for talk pages / `__NEWSECTIONLINK__`); i18n
  `libresciencetools-addsection` (en/fr/eo). (e) **Label/description
  fallback** — `Hooks::onMediaWikiServices` decorates Wikibase's
  `LanguageFallbackChainFactory` (repo + client, when present) so the term
  chain appends the instance `fallbackLanguages` (`[en, fr, eo, mul]` for an
  `en` reader), fixing the empty search-result label and the "No label
  defined" Item: page for `fr`/`eo`-only items; the pure `Spec/FallbackChain`
  is unit-tested, and the global message fallback is untouched (deploy adds a
  message + parser/object cache purge).

- **Math pre/post-content notes + per-section copy controls + append "Add
  section" (ADR `docs/decisions/math-note-split-and-page-actions.md`)**:
  (a) the math accompanying note is SPLIT — a NEW string property
  **`pre-content note`** (config key `preNote`, `preNotePropertyId()`) renders
  ABOVE the expression while the existing `note` renders below it; the math
  Add/Update form gains a `preNote` textarea above Content, `{{#content:}}` /
  the embed surfaces (`ContentRenderer`, `.wb-embed-note-pre`) / the AddMath
  live preview render pre → expression → post, `ContentWikitext::math()` takes
  the pre-note first, and `ContentArgs` gains the bare flags
  `noPreNote`/`noPostNote` (`noNote` still hides both). No data migration
  (existing `note` statements ARE the post-notes); **re-seed required** for the
  new property, the field contract is re-emitted (`preNote` joins
  `action=addspecialcontent`) and the MCP server's pinned contract/tools
  refreshed. (b) every content-page heading's `[edit]` link gains two
  same-style controls inside it (`resources/sectionactions.js`, module
  `ext.libreScienceTools.sectionactions`, loaded on the content-page branch):
  "Copy internal mention" (`[[Page#section|`, no closing brackets; the page
  part reused from `wbReferenceSnippet`) and "Copy URL" (the absolute section
  URL). (c) the "Add section" page action is now `?action=appendsection`
  (`extension.json` `Actions` → `Action/AppendSectionAction extends
  FormAction`; `Hooks::addSectionAction` links to it) — an OOUI form
  (Content + Summary + Watch, no minor edit, no subject) whose save APPENDS
  the wikitext to the end of the page (`Spec/AppendSectionText`, pure; via
  `WikiPage::doUserEditContent`, so edit filters/AbuseFilter/hooks apply) —
  replacing the core `section=new` heading editor. No vocabulary/class
  change; deploy = rsync + php-fpm + message/objectcache purge.
  **Partly superseded (2026-10-14)** for §2/§3 by
  `docs/decisions/section-controls-and-editor.md`: the section controls are
  each in their own `[ ]` bracket pair and gain "Add section below" /
  "Delete section" (a new `deletesection` action), and the append editor
  uses a plain `wpTextbox1` textarea so WikiEditor attaches the Edit-parity
  toolbar, plus a Preview button (`action=parse`) and an auto-inferred
  summary (`Spec/SectionSummary::infer`). §1 (the math notes) stands.
  **Further superseded (2026-10-14)** by
  `docs/decisions/section-controls-editpage-editor.md`: the controls now load
  on **every classic article page** (`Hooks::isClassicArticleTitle` +
  `wireSectionControls`; the classic per-kind namespaces no longer return
  before them, and the "Add section" page action is gated the same way), and
  the append editor is core's own `EditPage`
  (  `Action/AppendSectionEditPage`; `AppendSectionAction extends EditAction`) —
  built-in Show preview / Show changes, no minor-edit checkbox — with the
  target section carried in `wbsection` (not core's `section`).
  `resources/sectionform.js` and its module are removed. **⚠️ `NS_MODULE` is a
  Scribunto constant, not core** — the CI/WBS stack loads Scribunto but
  production does not, so guard any non-core `NS_*` constant with `defined()`
  (the unguarded use in `isClassicArticleTitle` fataled every page render on
  the 2026-10-15 deploy; fixed by the follow-up hotfix).
  **Again updated (2026-10-18, Vector 2022)**: the view key/class is
  `appendsection`/`ca-appendsection` — not `addsection`/`ca-addsection` —
  because `SkinVector22::removeAddTopicButton()` strips the latter from the
  Views menu and substitutes a title-bar button heading to core
  `section=new`. The section controls now prefer an explicit `{{anchor|…}}`
  empty span over the generated heading id (`resources/sectionactions.js`).
  **Return-to-section (2026-12):** saving already jumps to the edited /
  added section (core's `sectionanchor`; `AppendSectionEditPage` for the
  append flows); cancelling now does too — `Hooks::wireSectionReturnAnchor`
  resolves the anchor server-side and `resources/sectionreturn.js` points
  the Cancel link and Read tab at it. The page-level "Add section" returns
  to the last existing heading; "Delete section" cancels to the deleted
  section and redirects (after the save) to the next remaining heading (else
  the previous one).

- **Userspace subpage titles (ADR `docs/decisions/userspace-title.md`)**:
  `User:<name>/<subpage>` renders its H1 as `<subpage> by @<name>`
  (`Hooks::applyUserPageTitle` sets the server title; the `by` message is
  `libresciencetools-userpagetitle-by` in the page language;
  `resources/userpagetitle.js` wraps `@<name>` in a link to
  `User:<name>`). Root user pages and non-view requests keep the real title;
  nested subpages keep the full remainder (`A/B by @User`); the breadcrumb
  is unchanged. Pure split in `Spec/UserPageTitle`, unit-tested; module
  `ext.libreScienceTools.userpagetitle` + `userpagetitle.css`.

- **October 2026 Add\* UX batch (ADR
  `../docs/decisions/add-ux-batch-2026-10.md`)**: (a) **the append editor
  redirects to the new section** — `AppendSectionEditPage::attemptSave` sets
  `$resultDetails['sectionanchor']` from the typed block's topmost heading
  (`SectionSummary::topmostHeading`), falling back to the target section's
  heading; a heading-less page-end append has no anchor. (b) **AddQuotation's
  "Attributed to" typeahead is scoped to the agent classes**
  (`EntityCombobox` + `$config->agentClasses()`), so source items (the Q2413
  `document`) are never suggested; typed Q-ids still work, `source` stays
  unscoped. (c) **house CSS uses Codex theme tokens** — the `.wb-entity-confirm-line`
  fixed `#202122` was invisible on the night-theme remapped banner; the
  audited files now use `var(…, fallback)` and `tests/Unit/ThemeTokensTest`
  fails on a new hard-coded colour. (d) **BCE dates are signed day strings**
  (`YYYY-MM-DD` / `-YYYY-MM-DD`): the date widgets became text fields,
  `WikidataCore::timeValue` keeps the sign, `WikibaseTime` validates/parses
  it, and `SemanticEntityFlowService` writes a negative TimeValue with the
  proleptic Julian calendar model (Q1985786); `resources/datefields.js` is
  removed. (e) **new `transcript` source class** (manual-only, metadata-only:
  title/description/language/authors/year/access; CSL `document`;
  `Template:Transcript`). Deploy = re-seed (new class + config map) + citation
  map import + wiki-page sync + message/objectcache/parser purges.

- **Nov-2026 entity-page toolbar parity (ADR
  `docs/decisions/mention-and-quotation-attribution.md` §Item-page toolbar
  parity)**: an `Item:` page whose item is sitelinked to a classic per-kind
  page (`Source:`/`Person:`/`Collective:`/`FOSS:`/`Software:`) now renders the
  same "Copy internal mention" button as that page —
  `Hooks::classicPageTitleForItem()` resolves the item's `wikibase` sitelink
  via `SiteLinkLookup::getSiteLinksForItem()` (namespace + existence
  checked), and the Item branch calls `wireMentionButton()` with the CLASSIC
  title, so the copied snippet is `[[Person:Carl David Anderson|Carl David
  Anderson]]` (italic on `Source:`), never `[[Item:Q…]]`. An item with no
  classic page (quotation/math/code, API-created) renders none. The mention
  tooltip is now "Copies a link to the entity's page …" (en/fr/eo). Same
  batch: new `Spec/ItemPageTitle::forItem()` is the ONE item→page resolver
  (`getSiteLinksForItem()`); four sites called the nonexistent
  `getLinkForItemId()` inside `Throwable` catches and silently degraded —
  `SpecialChildItemsOf::childLink()` linked every child to `Item:`, and
  `QuotationLookup::invalidateClassicPages()` /
  `ChildItemLookup::invalidateParentPages()` never invalidated the parent
  page. Deploy = extension rsync + php-fpm + a message/localisation purge
  (changed i18n text).

- **Nov-2026 Wikimedia file DESCRIPTION page uploads (ADR
  `docs/decisions/wikimedia-file-page-upload.md`)**: a pasted
  `…/wiki/File:X` URL is an HTML description page — metadata validated but
  the image never uploaded (the blob fallback fetched HTML; `UploadFromUrl`
  rejected it). `WikimediaFileUrl` gains `isFilePage()` + `fileApi()` /
  `fileQuery()` (a file page queries its OWN wiki's API — Commons AND
  locally hosted non-free files; a CDN URL still queries Commons, and
  `commonsQuery()` is renamed `fileQuery()`). `ImageMetadata` gains `fileUrl`
  (`imageinfo.url`, exposed on `action=uploadmeta`); `UploadMetadataFetcher`
  requests `iiurlwidth=640` (the preview thumb) and adds
  `resolveDirectFileUrl()` (file pages only; a no-op, no request, for CDN /
  foreign URLs); `ImageUploadHelper::uploadFromUrl()` resolves the direct URL
  before `originalSvgUrl()`/`UploadFromUrl` (covers JS-off). The
  `resources/uploadmeta.js` mirror (`isFilePage`/`imageInfoTarget`/
  `resolveBytesUrl`, exposed on `mw.libreScienceTools.uploadmeta`) uses the
  same-wiki API, previews `thumbUrl || fileUrl || sourceUrl`, and resolves at
  submit time (cached from Validate; one API call at most). No
  vocabulary/config/DB change; deploy = extension rsync + php-fpm restart.

### Nov 2026 author-resolution / semantic-file batch

- **Author-name resolution** (ADR `docs/decisions/nov-2026-author-file-updates.md`):
  `Special:AddSource` can paste a whole author list into the Author names
  panel; `Spec/AuthorNameList` parses it, `Spec/AuthorNameMatcher` scores
  local Person candidates, `Flow/AuthorResolver` + `action=authorresolve`
  return the batch (with group-of-humans name-list suggestions), and
  `Flow/AuthorCreator` creates/reuses/updates Person items (+ `Person:`
  pages) only after explicit per-name decisions. The review step runs the
  read-only `validateDecisions`; the create step runs `applyDecisions` after
  the duplicate guard. `action=addsource` accepts `authorNames`,
  `authorNameFormat`, `authorDecisions`, `authorDetails`,
  `authorUpdateExisting`, `allowCollectiveAuthor`; the MCP server adds
  `embeddable-resolve-authors` and the same parameters. Legacy cleanup:
  `tools/report_group_authors.py` + `tools/backfill_group_members.py`.

- **Author-panel UX + ORG: collectives** (ADR
  `docs/decisions/nov-2026-author-panel-ux-org.md`): the panel now renders in
  a `Fields/RawHtmlField` (an OOUI `info` field is a `<label>`; clicking a
  result row activated the Search button — the "row refresh" bug), updates
  rows **progressively** (confirmed rows keep their DOM node and stay on
  top), blocks submit only while a row is neither confirmed nor removed, and
  creates new Persons/Collectives **immediately** through
  `action=addsemanticentity` (Q-id injected into the Author entity ID(s)
  field; duplicate/collision guards get a choice dialog). The chooser and
  creation dialogs are named `OO.ui.ProcessDialog` subclasses with the body
  built in `initialize()` — a bare `OO.ui.Dialog` has an empty
  `static.name` (rejected by `WindowManager.addWindows`) and no `$body`
  until it is opened, so the original code threw on every row click and no
  dialog ever appeared. The whole result row (including the "No local match
  found — add one" status) is the activation target; only the ✕/↶ button is
  excluded. The author list
  supports `ORG:name` (no literal parentheses; use semicolons when the name
  contains a comma): `AuthorNameList` returns `kind=person|collective`,
  `AuthorResolver` searches the collective agent classes,
  `AuthorCreator` creates/reuses/updates a collective (+ `Collective:`
  page). The "genuinely an organisation" checkbox and the
  `allowCollectiveAuthor` API parameter are **removed**; the explicit ORG:
  row is the declaration, and its Q-ids ride `collectiveAuthorIds` so the
  legacy group-of-humans name-list guard still blocks accidental direct
  Q-id bindings. The group-of-humans banner's "Add all members at once"
  expands only that group. Additional-statements help is split Add*/
  Update* (`-help-update`).

- **Parent-creation dialog + multi-parent** (ADR
  `docs/decisions/nov-2026-author-panel-ux-org.md` §Parent-creation dialog):
  the child-source `parent` field and AddCollective `parentOrganization`
  show an always-visible "Create it now" link. It opens an OOUI dialog with
  a same-origin iframe running the REAL `Special:AddSource/<parentKey>` /
  `Special:AddCollective` flow (`resources/parentdialog.js` + `.css`): the
  website parent auto-fetches the known root metadata
  (`?url=<root>&autofetch=1`), book/YouTube show search first, legislation
  the manual form. `wbparentdialog=1` marks a short-lived session flow;
  `afterCreate()` returns `parentdone/<Qid>`, which posts the Q-id to the
  opener (existing-item links are intercepted in the frame too) and the
  opener appends it to the multi-value field. The dialog uses the same
  named-`ProcessDialog` pattern as the author panel (a bare `OO.ui.Dialog`
  never opened here either). Both parent fields now accept
  comma-separated lists, one `part of`/`parent organization` statement per
  id; Update* prefills every stored id and a blank value keeps them
  (no-clobber), while book-excerpt/law inference uses the first parent.

  **Framing + author parity (2026-11-08):** the iframe only works when the
  instance sends `X-Frame-Options: SAMEORIGIN`, not MediaWiki's default
  `DENY` (`$wgEditPageFrameOptions = 'SAMEORIGIN'` in production
  LocalSettings and `dev/config/Extensions.php` — otherwise the browser
  shows the "page cannot be displayed in another site" error). The author
  panel's CREATE path now opens the REAL `Special:AddPerson/manual` /
  `Special:AddCollective/manual` page in the same dialog
  (`authorsearch-dialogs.js::openRealCreateDialog`), so it has the dedicated
  pages' full field set incl. portrait/logo upload; `givenName`,
  `familyName` and the collective `label` ride the URL prefill.
  `wbdialogkind=author` selects the author message; the parent path is
  unchanged. The compact API form remains for editing an existing
  candidate and for the batch "Add all members" path.
- **Semantic-first File pages**: `{{#image-facts:}}` renders
  Licensing/Attribution from the sitelinked image item (parser-cache
  dependent); itemized uploads write it instead of static text. New
  `Special:UpdateFile` edits the item facts and uploads a new version from a
  local file or URL (`ImageUploadHelper::replaceFile`, page text preserved).
  File edit pages show a warning banner with “Update basic information” /
  Dismiss. `maintenance/backfillImageFacts.php` migrates the existing static
  blocks. Item identity for an upload is the File: page **sitelink**, never a
  bare label match: a same-label article/other item is not reused (the
  collision is logged) and the upload gets its own image item
  (`ItemIdentityPolicy`; the reverse `PageItemCreator` skips image/File: items
  the same way). Without this, `File:Logic.png` reused the article item
  "Logic" and silently dropped every fact (fixed 2026-11-08).
- **`Special:UpdateCollective`** shows an editable Class select
  (reclassification via `withChosenClass()` → `instance of` replacement).
- **`affiliated with`** (P1416-aligned, multi-value) joins the person
  vocabulary (`personProperties.affiliatedWith`), Add/UpdatePerson field and
  `SemanticEntityFlowService`; **re-seed required**.
- **Group-of-humans members**: new `has member` (P527-aligned,
  `collectiveProperties.hasMember`). Add/UpdateCollective (class = group of
  humans) gain a Person-scoped Members combobox (removable), a Member names
  panel (the author panel generalized via `authorsearch.js` initPanel), and
  an optional label auto-generated from member names (`Spec/GroupLabel`,
  `et al.` on overflow). AddSource expands a group author to its
  `has member` Persons (UI `action=groupmembers`, server form +
  `action=addsource`); a memberless group with a name-list label is blocked
  unless `authorCollectiveOk`. `action=addsemanticentity` + the MCP
  `embeddable-add-semantic-entity` accept `members` and batch member params.
  Legacy backfill: `tools/report_group_authors.py` +
  `tools/backfill_group_members.py` (keep the group, add members, relink
  sources, rename to the auto-label). **Re-seed required.**
- **Additional semantic statements**: an `additionalStatements` cloner on
  every Add*/Update* form (`Fields/AdditionalStatementsCloner` +
  `Spec/AdditionalStatements`). The Property field is a combobox over
  `Search/PropertyCatalog` (P-id + label, supported datatypes only); the
  Value field is the shared entity-search combobox for item-valued
  properties and a free-text datatype-aware combobox for literals.
  Supported datatypes: wikibase-item, string, external-id, url, quantity,
  time. On Update* the cloner is prefilled with
  the item's non-managed supported statements and applied as a diff
  (unchanged rows keep their GUID/qualifiers/references). Managed properties
  and `instance of` are rejected. Form-only; the API/MCP contracts are
  unchanged. **UpdateSource fix (2026-11-08):** `PropertyInfoLookup::
  getPropertyInfo()` returns an info ARRAY in Wikibase 1.43+, not an object;
  `datatype()` read `getDataTypeId()` on it and fataled with "Call to a
  member function getDataTypeId() on array". The `instance of` property is
  also added to the update cloner's managed set (Source statementSpecs omit
  it, so it leaked in as an extra row and reached `applyDiff()`).
- **Author-year mention**: Source pages copy `[[Source:X|name-author]]`;
  `Spec/AuthorYearMention` derives the current caption and
  `onHtmlPageLinkRendererBegin` renders it italic, tagging the link so
  `onParserAfterTidy` registers the source item as a parser-cache
  dependency. The caption follows the author count: one author
  `Family (Year)`, two or three `Family1-Family2[-Family3] (Year)`, four or
  more `Family1 et al. (Year)` (`formatFamilies()`). This keeps a 20-author
  clinical report from flooding the page.
- **Source link snippets in action=addsource (2027-01)**: every
  `action=addsource` outcome (create, update, duplicate refusal, collision,
  collision reuse) now carries a `links` block built by
  `Spec\SourceLinkSnippets` (pure; `Spec\SourceLinkResolver` supplies the
  sitelink title, canonical URLs and `AuthorYearMention::caption()`):
  `qid`, `sourcePage`, `mention` (`[[Source:<page title>|name-author]]`),
  `mentionPlain`, `authorYear` (omitted when the item has no author/year),
  `cite` (`<ref>{{#cite:Q…}}</ref>`), `pageUrl` (canonical URL of the
  `Source:` page) and `itemUrl`. The update outcome also returns `pageTitle`
  (create-only before), resolved through `Spec\ItemPageTitle`. The MCP
  `source-add` tool forwards `links`; the LW8 rule in the wiki style guide
  makes the author-year mention the way prose refers to a source.
- **Search-first author creation + content/upload author panels (Nov 2026,
  ADR `docs/decisions/nov-2026-author-panel-search-first.md`)**: the
  AddSource author/member create dialog now opens the REAL
  `Special:AddPerson`/`AddCollective` **search step** in its iframe
  (`?name=<row>&autofetch=1&wbparentdialog=1`); `executeSearch()` applies
  `Spec/RequestPrefill` and auto-calls `onSearchSubmit()` when the
  parent-dialog marker + `autofetch=1` are set, and the "create manually
  instead" link is always present (token-prefilled on the zero-hit/selection
  paths). The panel has one renderer (`Fields/PersonPanelFields`, Search
  button `data-target`), one server half (`Flow/PersonPanel` — the
  AddSource/AddCollective `applyPersonPanel` delegates to it) and one JS
  writer (`resources/authorsearch.js` writes to any `data-target` field).
  `Special:AddQuotation/AddMath/AddCodeSnippet` (and the Update* siblings)
  gain the same panel + a **multi-value `attributedTo`** — one `attributed
  to` statement per confirmed author; `SpecialContentFlowService`
  validates/writes the list, `recordFromItem` prefills every author, and
  `invalidateClassicPages` splits the list. Special:Upload shows the panel
  only in "specify the author as a semantic entity" mode; the confirmed ids
  land in the existing multi-value `wpUploadAuthorEntity` field. The field
  contract is unchanged (field names only; a single Q-id stays valid).
  Deploy = rsync + php-fpm + message/parser-cache purge.

### WikibaseCitation


- **Citation map manifests** (`manifests/`) + `maintenance/importCitationMap.php`
  (publishes the 4 admin-editable `MediaWiki:Citation-*` pages).
- **D4 `api.php?action=citation`** with **citeproc-php** (APA/Vancouver,
  vendored CSL styles in `styles/`) and native BibTeX/RIS serializers.
- Issue #7: CSL type follows the **source** class; harvested source fields
  (published in, publisher, pages, volume, issue, DOI, ISBN). No Node sidecar.
- **Multi-author + serial article (Nov 2026)**: `addAuthor()` emits EVERY
  non-deprecated `attributed to` statement in the item's stored order (each
  statement is one author; GUIDs are random, never sort by them) — the Q2937
  report (22 authors rendered as one). `citation-source-type-map.json` maps
  `scholarly article` to `article-journal` (APA renders the serial source,
  not an "In … (Vols. …)" monograph). The style decides the display: APA 7
  truncates 21+ authors to first 19 + … + last; Vancouver 6 + et al.;
  BibTeX/RIS list all. Deploy = `importCitationMap.php --force`.
- **Cite-by-QID (issues #24 v1 + #25 v2, spec `docs/decisions/cite-by-qid.md`)**:
  `{{#cite:Q42|style=|output=}}` parser function (usable inside `<ref>` with the
  stock Cite extension) + `{{#citations:}}` bibliography collector, both backed
  by the shared `CitationEngine` service (the single rendering path — entity id
  → item → CSL-JSON → formatted string with the revId-keyed BagOStuff cache).
  `{{#citations:}}` accumulates source ids via ParserOutput extension data
  (deduped by source item) and substitutes its placeholder in `ParserAfterTidy`;
  explicit `{{#citations:Q42|Q7}}` renders immediately. v2: multi-entity refs
  (`{{#cite:Q42|Q7}}`), ParserCache invalidation via `ParserOutput::addTemplate()`
  on cited entities + sources (templatelinks/RefreshLinksJob — the 1.46
  substitute for the non-existent `addCacheDependency()`), embed auto-collect
  (HTML scan at ParserAfterTidy for `Special:Embed`/`action=embed` ids), and a
  `page(s)` qualifier on the `source` statement → CSL locator.
  The `html` output is allowlist-sanitized (`CitationSanitizer`) before it
  reaches any caller. Self-cite prerequisite: a source-class item cited
  directly reads source-level fields from itself
  (`WikibaseCitationSourceClasses` config, defaulted from
  `LibreScienceToolsConfig['sourceClasses']`).
- **Duplicate-footnote merge (fix)**: stock Cite merges only *name*-attributed
  refs — an unnamed `<ref>{{#cite:Q985}}</ref>` used several times on a page
  rendered one footnote per use (the classic Manske page: 5 identical
  footnotes for the same source). `ReferencesMerger::mergeDuplicateFootnotes`
  post-processes the rendered references list in the existing `ParserAfterTidy`
  hook (which runs after Cite's `ParserAfterParse` auto-append): footnotes with
  identical reference text collapse into the first occurrence, the merged
  in-text superscripts are re-pointed at the surviving footnote, and the
  surviving footnote gains one ↑ backlink per merged usage. The collapse is
  followed by a **consecutive renumbering pass**: the references `<ol>`'s
  markers are POSITIONAL (the browser numbers the surviving `<li>`s 1..K no
  matter their `cite_note-N` ids), so each survivor is assigned its final
  list position and EVERY superscript label (survivor and duplicate alike)
  is rewritten to the position it points at — the output numbers exactly
  like a page written with Cite *named* refs. Without it the body kept the
  survivors' original numbers while the list collapsed (survivors 1/3/9
  displayed 1. 2. 3. next to superscripts [1][3][9] — the UFR-SciFA report:
  clicking [3] highlighted the entry shown as "2.", the list "had no 9").
  Gated to pages that
  cited entities (extension data non-empty), so plain pages keep stock Cite
  behavior; only the default group's numeric-id footnotes merge (named refs and
  `group=` lists are untouched — they pass through in place and still consume
  a list position, which the renumbering accounts for).
- **Collective authors render as family-only names (fix, ADR
  `docs/decisions/foss-software-page-split.md`)**: an item-typed author whose
  `instance of` classes do NOT include the person class (a collective /
  organization — Wikimedia Foundation, a band, an institution) renders as a
  FAMILY-ONLY CSL name, never a split given/family ("Foundation, W."). ⚠️ The
  CSL `literal` field is dropped by the in-process citeproc-php processor
  (v2.7.1 — verified: a literal author renders NO author), so the family form
  is the rendering-correct one (all five styles). The
  person class id comes from the new `WikibaseCitationPersonClass` config
  (fallback: `LibreScienceToolsConfig['agentClasses']['person']`); an author
  item with NO class statements keeps the legacy person-name split (no signal
  to contradict it); string-valued authors keep the legacy split (no class
  information); the single-word string fallback is family-only too (a literal
  would render an empty author).
- **Footnote → Source: page link (2026-09 UX batch B, ADR
  `docs/decisions/ux-batch-2026-09b.md`)**: a single-entity `{{#cite}}`
  whose source item has a classic page (a `wikibase` sitelink —
  Source:/Book:…) is wrapped in an anchor to it — `SourcePageResolver`
  resolves the sitelink over the Wikibase `SiteLinkLookup` and
  `SourceLink::wrap()` wraps the citation, applied AFTER the engine's
  sanitizer so the cached and `action=citation` outputs stay link-free and
  the href follows the current sitelink (a page rename is never stale).
  Multi-entity refs and source items without a page render unchanged;
  `{{#citations:}}` (the aggregated bibliography) is untouched.
- **Page citation + source URL/last-edition year (ADR
  `docs/decisions/classic-page-citation-and-preview.md`)**: `action=citation`
  accepts `page=<title>` (mutually exclusive with `entity`): the WIKI PAGE
  itself is cited as a CSL `webpage` — `PageCitationBuilder` (pure) from the
  title, `$wgSitename`, the canonical URL and the last-revision date (the
  page's "last edition"); `CitationEngine::renderPage` formats + caches it,
  no author. The ITEM citation reads the cited SOURCE item's `URL` property
  (a content item's own `source URL` wins) and its LAST-edition year (the
  latest `date` statement); the source type map maps `web page` → `webpage`
  and the source property map gains `URL` — re-run
  `maintenance/importCitationMap.php` on deploy.
- **Self-cited book + class-suffix citation fix (ADR
  `docs/decisions/wiki-bug-fixes-2026-10.md` §1)**: citing a source-class item
  directly (self-cite) no longer echoes its own label as `container-title`
  (APA rendered "Title. In Title. Publisher." for the Q1982 book), and the
  AddSource class-disambiguation suffix (" (Book)") is stripped from the CSL
  `title` and `container-title` — a single trailing parenthetical group,
  mirroring `LabelSanitizer::stripParentheticalSuffix` locally. Test:
  `tests/Unit/StatementToCslConverterTest.php`.

### LanguageBar

- **Automatic languages bar** (`extensions/LanguageBar/`): the
  static-translation switcher (`{{Languages}}`) is included by default on
  every content page — `Hooks::onOutputPageBeforeHTML` prepends it at render
  time on article views in `$wgLanguageBarNamespaces` (the instance sets
  Main/Help/Cheatsheet/HowItWorks/FOSS/Person/Source/Collective/Software;
  entity, Template, Category, MediaWiki, Special, talk, Forum and the gated
  RonzzIT:/RonzzInt: namespaces are excluded). It skips a page already
  rendering a bar (an explicit `{{Languages}}`), a `/fr`/`/eo` translation
  copy (the `{{Translation}}` banner) and diffs, so no page is double-barred.
  `Template:Languages` wraps the same builder (`{{#languagebar:}}`), so the
  automatic bar and an explicit call render identically. The language names
  are autonyms; the `Languages` label follows the reader's interface language
  (en/fr/eo). No DB/seed/manifest/config-map surface — see
  `LanguageBar/AGENTS.md` + `../docs/decisions/automatic-languages-bar.md`.

### CodeBlockSpaces

- **Literal spaces inside `<pre>`/`<code>`** (`extensions/CodeBlockSpaces/`,
  a standalone house extension): MediaWiki core's French-space armoring
  (`Sanitizer::armorFrenchSpaces()`, applied unconditionally by
  `Parser::internalParse()`) rewrites the space before `! ? : ; % » ›` into
  `&#160;` (U+00A0) across the whole parse output — code included. The NBSP
  then leaks into copied code (the SyntaxHighlight copy button copies
  `textContent`) and silently corrupts pasted commands: a Vim `\=`
  replacement expression aborts with `E488: Trailing characters` and the
  match is replaced with an empty string (the katex-content bug on
  `User:Rongzhou/Nvim_Regex`). `SpaceRestorer::restore()` (pure) replaces
  `&#160;`/`&nbsp;` with a plain space **inside `<pre>`/`<code>` only**, run
  from `Hooks::onParserAfterTidy()` — after core's armoring, so the restored
  text is what lands in the parser cache. Prose keeps its French typography.
  No DB/seed/manifest/config-map surface; a deploy is a file rsync +
  `wfLoadExtension` + a parser-cache purge (parser output changed) — see
  `CodeBlockSpaces/AGENTS.md` + `../docs/decisions/code-block-spaces.md`.

### GeoGebra

- **Interactive `[[File:x.ggb]]` worksheets** (`extensions/GeoGebra/`, a
  standalone house extension — NOT vendored): a `.ggb` is a renamed ZIP, so
  the extension registers the `application/geogebra` MIME
  (`MimeMagicInit` + `MimeMagicImproveFromExtension` — the ZIP sniffer reports
  `application/zip`, the extension hook corrects it) + a media handler
  (`GeoGebraHandler extends ImageHandler`) so `[[File:name.ggb|600px]]` embeds
  an applet. `GeoGebraOutput` (a `MediaTransformOutput`) emits a **sandboxed
  cross-origin `<iframe>`** pointing at `$wgGeoGebraPlayerUrl` — the
  cookie-less `ggb.librescience.org` player origin in production — carrying the file
  URL + size + app. Rendering is CLIENT-SIDE: the player loads the
  self-hosted GeoGebra app and the file. **Security**: origin isolation via
  the cross-origin iframe (`sandbox="allow-scripts allow-same-origin …"` is a
  real sandbox only across origins) + Layer-1 app flags
  `disableJavaScript: true` + `useBrowserForJS: true` (no JS from material
  files). **Assets**: the GeoGebra Math Apps Bundle (non-commercial licence)
  is installed by `tools/install-geogebra.sh` (pinned, sha256-checked,
  gitignored) — never committed; see `GeoGebra/ASSETS.md`. The install
  extracts `deployggb.js` + `HTML5/5.0/web3d/` + `HTML5/5.0/css/` — the
  stylesheets live in that sibling dir and the applet renders blank without
  them (fixed 2026-09-24; the idempotency check requires the css marker, so
  an old web3d-only install self-heals). The wiki serves
  `.ggb` with `Access-Control-Allow-Origin` for the player origin (production
  nginx rule; a CI step). No DB/seed/manifest/config-map surface — see
  `GeoGebra/AGENTS.md` + `../docs/decisions/geogebra.md`.
- **Raw GeoGebra commands (`<geogebra>` tag, ADR
  `../docs/decisions/geogebra-inline-commands.md`)**: a new parser tag
  (`Hooks::onParserFirstCallInit` + `renderGeoGebra`, registered in
  `extension.json`) renders `commands` — one GeoGebra command per line —
  through the SAME sandboxed cross-origin player iframe, carrying the
  commands in the `commands` query parameter instead of a `file`. The player
  (`resources/player/player.js`) builds the applet without a `filename` and,
  in `appletOnLoad`, runs each non-empty line through `api.evalCommand()`;
  the Layer-1 hardening (`disableJavaScript` + `useBrowserForJS`) is
  unchanged, so the `.ggb` threat model is unchanged. Config
  `$wgGeoGebraEnableCommands` (default on) +
  `$wgGeoGebraCommandMaxLength` (20000 bytes; over-long input renders an
  error notice). `GeoGebraEmbed::commandPlayerSrc`/`commandIframeAttributes`
  are the pure builders (unit-tested). No DB/seed/manifest change; deploy =
  rsync + php-fpm + message/objectcache purge.

- **Reusable `GeoGebra:` pages + `{{#geogebra:}}` (2026-12)**: a page in the
  `GeoGebra:` namespace (2022; `Geogebra:` alias; content model `wikitext`) holds
  raw commands. `{{#geogebra:Page|width=|height=|app=|view=|command=|commands=}}`
  reads the page, serves it through `Special:GeoGebraCommands/<page>?rev=<id>`
  (text/plain, CORS for the player origin, revision-pinned, noindex) and emits
  the sandboxed player iframe with `commandsUrl`; `command=` (repeatable) and
  `commands=` (newline block) are per-embed extras evaluated after the page
  commands, and `view=` sets the graphics view. `player.js` fetches the
  endpoint cross-origin and pins the applet language to English. The page
  view renders the applet + copy-embed toolbar; Edit/action=raw keep the
  commands. The generic media registry creates the `GeoGebra worksheet`
  item + credit (raw commands are not decorated with a comment). See
  `../docs/decisions/geogebra-namespace.md`.

### CSVTable

- **Uploaded CSV → wiki table** (`extensions/CSVTable/`, a standalone house
  extension): `[[File:data.csv]]` renders a
  `<table class="wikitable csv-table">`. `text/csv` is a core MimeMagic type
  (a `.csv` detected as `text/plain` is improved to `text/csv` by core's
  textual-type rule), so no MIME hook is needed; the instance sets
  `$wgFileExtensions[] = 'csv'`. `CSVTableHandler` (an `ImageHandler`)
  reports `canRender() = true` — the parser's inline-display gate — and a
  nominal size (a CSV has no pixel size) and returns `CSVTableOutput`, which
  reads the file's local path at render time, parses it with the pure
  `CSVTableParser` (RFC-4180 quoting, UTF-8 BOM strip, delimiter
  auto-detection over `,` `;` tab `|`) and renders the table. **Every cell
  is `htmlspecialchars`-escaped — the XSS boundary**; size/row/column caps
  (`CSVTableMaxBytes`/`Rows`/`Cols`) degrade to an error notice. No
  thumbnail file is written; the `[[File:…]]` usage is the parser-cache
  dependency. No maintained upstream extension renders an uploaded CSV as a
  table (survey in the ADR). Config: `CSVTableDelimiter` (`auto`),
  `CSVTableFirstRowHeader` (`true`) + the caps. See `CSVTable/AGENTS.md` +
  `../docs/decisions/csv-table-embed.md`.

### InteractiveSvg

- **Interactive SVG figures** (`extensions/InteractiveSvg/`, a standalone
  house extension): `{{#interactive-svg:File.svg|300px|center|Caption}}`
  (magic word `interactive-svg`) inlines an uploaded `image/svg+xml` file
  into `.interactive-svg` so its `inkscape:label="hotspot-<key>"` /
  `"bubble-<key>"` groups open info bubbles on hover/focus/tap. Parameters
  mimic `[[File:…]]` (order-independent positional options: `NNN`/`NNNpx`
  width, `left|right|center|none` alignment — default center — and the last
  other token as wikitext caption); a width above `InteractiveSvgMaxWidth`
  (4000) renders an error notice. The server renders an animation-style
  caption row (caption + **Open full size** raw-SVG new-tab link + **File
  page** + the `ImageCredit::creditLineFor` credit, guarded by
  `class_exists`) and queues `ext.interactiveSvg.styles` +
  `ext.interactiveSvg` (DOMPurify 3.5.1 + the fetch/sanitise/wire module).
  `ParserOutput::addImage()` makes a re-upload purge embedding pages; no
  `<img>` fallback (the `.isvg-warning` note is all a no-JS reader sees).
  The extension replaces the pre-release `Template:Interactive SVG` +
  `MediaWiki:InteractiveSvg.js` gadget (removed). Its single content-URI
  policy (`safeUri`) allows fragments, embedded raster data URIs, same-origin
  HTTP(S) URLs (any path by default) and optional
  `InteractiveSvgAllowlist` origins/prefixes, with optional
  `InteractiveSvgPathRestrictions`; this enables same-origin File: SVG
  references and popup diagrams (``<image href>``) in inline figures. Config:
  `InteractiveSvgMaxWidth`, `InteractiveSvgAllowlist`,
  `InteractiveSvgPathRestrictions`. Server-side detection
  (`InteractiveSvgEmbed::hasInteractiveHotspots` +
  `InteractiveSvgDetector::isInteractiveFile`) drives the File: page's
  `wbFileIsInteractiveSvg` and the `{{#interactive-svg:…}}` embed snippet.
  No DB/seed/manifest surface. See
  `InteractiveSvg/AGENTS.md` + `../docs/decisions/interactive-svg.md`.

### Pyodide4MediaWiki

- **Client-side Python execution** (`extensions/Pyodide4MediaWiki/`, a
  standalone house extension): a block marked `class="pyodide"` (typically a
  `<syntaxhighlight lang="python" class="pyodide" copy>`) gains a Run button
  and an output panel and runs its code in the reader's browser via **Pyodide**
  (CPython compiled to WebAssembly) — no server execution. `Hooks::onParserAfterTidy`
  detects the marker in the assembled HTML (`PyodideBlockDetector`, pure — an
  exact whitespace-delimited token; both quote styles) and, only then, queues
  the small module `ext.pyodide4mediawiki.run` + exports **site-wide** config
  via `ParserOutput::setJsConfigVar` (local asset URL, package list,
  login-gate flag). The bootstrap runs the block in a **module Web Worker**
  (Pyodide 314 dropped classic workers: the worker body is serialized via
  `Function.prototype.toString()` and instantiated from a Blob URL with a
  module-level `import { loadPyodide } from "<indexUrl>pyodide.mjs"`); **one
  interpreter per page** (variables persist across cells). `stdout`/`stderr`
  stream to the panel, the last expression's value is shown, tracebacks render
  as text (never `innerHTML`). **Matplotlib plotting** works too: the worker
  has no DOM, so it pins the headless **Agg** backend (the Pyodide build's
  default `webagg` backend needs `window` and raised
  `ReferenceError: window is not defined`) and replaces `pyplot.show` /
  `Figure.show` with a hook that rasterises each open figure to a PNG data URL
  posted to the page, then closes it (inline-notebook semantics). The panel
  renders the PNG as an `<img>` (PNG data URLs only). The hook is installed
  lazily, when the cell's imports made `importlib.util.find_spec('matplotlib')`
  succeed, so non-plotting cells download nothing extra. Output is static:
  no interactivity/animations. The distribution is installed by
  `tools/install-pyodide.sh` (pinned core tarball + the transitive dependency
  closure of the configured packages, sha256-checked from the distribution's
  own `pyodide-lock.json`; ~49 MB, gitignored) and served from the wiki's own
  origin (`packageBaseUrl` pinned locally — never a runtime CDN). Execution is
  open to all readers by default (content is trusted; every editor is vetted);
  `$wgPyodide4MediaWikiRequireLogin` opts into a client-side login gate. A
  `<syntaxhighlight>`-level `class` attribute and the `copy` feature are
  upstream (verified on the instance). No existing MediaWiki extension runs
  client-side Python (survey in the ADR). No DB/seed/manifest/config-map
  surface — deploy = rsync + the install script + `wfLoadExtension` + php-fpm
  restart / parser-cache purge. See `Pyodide4MediaWiki/AGENTS.md` +
  `../docs/decisions/pyodide4mediawiki.md`.

### Animations

- **JS/SVG animations as content** (`extensions/Animations/`, a standalone
  house extension): an animation is a **complete HTML document living on a wiki
  page** in the `Animation:` namespace (NS 2020, content model `wikitext` so the
  wikitext parser never touches its `<script>`/`<style>`). Adding an animation
  is therefore a page edit — **never a code change and never a deploy**. The
  article embeds it with `{{#animation:PolymerBasics/Newman}}`; the parser
  function emits a **sandboxed `<iframe>`** pointing at
  `Special:AnimationFrame/<page>?rev=<id>`, a caption carrying the page's own
  `<title>`/`<meta name="description">`, and an "open full size" link.
- **Isolation is the whole design.** The sandbox is
  `allow-scripts allow-popups` **without `allow-same-origin`**
  (`AnimationEmbed::SANDBOX` — the frame gets an opaque origin: no cookies, no
  parent DOM, no credential-bearing API calls, no forms, no top navigation).
  `allow-popups` exists only for the wiki-injected authorship line's
  `<a target="_blank">`; the popup inherits the sandbox (no
  `allow-popups-to-escape-sandbox`). `Special:AnimationFrame` additionally sends
  `Content-Security-Policy: default-src 'none'; … connect-src 'none';
  form-action 'none'; base-uri 'none'; script-src 'unsafe-inline'
  'unsafe-eval' <origins>; style-src …; frame-ancestors <wiki origin>`
  (`AnimationCsp`, pure). `'unsafe-eval'` is deliberate: the author already owns
  the whole document, so eval is not a privilege boundary here — the sandbox
  is. Origins are listed explicitly (never `'self'`: the sandboxed document's
  origin is opaque).
- **Size is declared once.** `<meta name="animation-viewport" content="720x520">`
  in the animation page sets the default; `{{#animation:Page|width=|height=}}`
  overrides it per embed; `$wgAnimationDefaultWidth/Height` are the last
  fallback. So embeds normally need no arguments.
- **Libraries are content too.** `Animation:Lib/<name>.js` is served as
  `text/javascript` by the same endpoint, so an animation can `importScript`
  from the wiki's own origin with no repo change and no CDN. External CDN
  origins are allowlisted through `$wgAnimationStyleSources` /
  `$wgAnimationScriptSources` — the **documented no-CDN policy exception** for
  animation libraries only (see `RonzzIT:Deployment/Wikibase`); that is why
  `AnimationCsp` takes the instance allowlist rather than hard-coding origins.
- **Dependency + cache invalidation.** The parser function registers
  `ParserOutput::addTemplate( $title, $pageId, $revId )` (page id 0 for a
  redlink), so editing — or creating — an animation purges every article that
  embeds it, and the pinned `?rev=` keeps the rendered embed consistent with
  the revision the parser saw. The frame document is `public, max-age=1y,
  immutable` when revision-pinned and anonymously readable, `private, no-store`
  otherwise (a shared cache must never store a permission-dependent response).
  A `?rev=` pin is refused with 404 unless the revision belongs to the
  requested page.
- **In-frame authorship credit (2026-12).** `LibreScienceTools\Media\MediaCredit::frameCredit()`
  renders `author(s) (year) — licence` from the sitelinked item; the Animations
  extension injects it as a fixed bottom overlay
  (`AnimationDocument::withFrameCredit`) in the embed (not the full-size tab,
  which keeps the "Animation info" page link; `.js` libraries are never
  decorated). The parser appends `credit=<sha1>` to the iframe `src`; a
  mismatched/absent `credit` (direct open, stale URL) is `private, no-store`,
  and the item is a parser dependency, so an item edit re-parses embedding
  articles. The old hand-rolled lines were removed from the existing
  animations; the prompt hub forbids new ones. The bar is a ~25 px fixed
  overlay at the bottom (`#wb-animation-credit`): a document that sizes itself
  to `100vh` should reserve it (`padding-bottom:26px`, stage against
  `100vh − 26px`). The frame document also carries an empty `data:` icon
  (`<link id="wb-animation-favicon" rel="icon">`) so the browser stops asking
  the wiki for `/favicon.ico` (a 404 that showed as a console error).
- **Namespace config lives in LocalSettings** (`dev/config/Extensions.php`
  mirrors production): `NS_ANIMATION` 2020 + `NS_ANIMATION_TALK` 2021,
  `$wgNamespacesWithSubpages` (also covered by the `array_fill_keys(range(…))`
  fill), `$wgNamespaceContentModels[NS_ANIMATION] = 'text'`. Deliberately
  **no `$wgNamespaceProtection`**: the sandbox is the boundary, and a custom
  right is unholdable by a bot password (groups ∩ grants), which would lock LLM
  agents out. The namespace is **not** a content namespace and is not
  searchable: it holds documents, not prose.
- **Indexing is off by default** (`$wgAnimationAllowIndexing = false`,
  `X-Robots-Tag: noindex`) — `robots.txt` already disallows `/wiki/Special/`,
  and a frame document is not article text; the embedding article carries the
  prose that ranks. The caption exists for humans, accessibility and that text.
- **The Animation: page shows the animation itself (2026-12).**
  `Hooks::onArticleViewHeader` renders the document in the same sandboxed
  frame (with a generic **Open in new tab** link below the frame from
  `RawHtmlSandboxRenderer`, pointing at `Special:RawHtmlFrame/<Title>?rev=…&full=1`)
  and suppresses the raw-text `<pre>`; the source stays on **Edit** /
  `action=raw`. Below the frame it renders the item facts as a centred
  metadata infobox (description, author, source, year, license, additional
  license information, topic), and the embed caption groups **Open full size**
  with **Animation info** (the full-view tab carries the same link below the
  document). `resources/page.js|css` (module `ext.animations.page`) adds
  "Copy internal embed code" (`{{#animation:Page}}`) and "Download source"
  (`action=raw`, named from the db key). There is **no external-embed
  flavour** — `frame-ancestors` lists the wiki origin only. Embeds are
  capped at the declared native width (`AnimationEmbed::containerStyle`,
  centred) so a wide column no longer stretches a fixed-size document; the
  iframe's decorative border is gone. The generic LibreScienceTools article
  chrome (Add section, section controls, PDF/HTML/wikitext Download) excludes
  `NS_ANIMATION` (`isClassicArticleTitle` / `wirePrintModule`).
- No DB/seed/manifest/config-map surface. See `Animations/AGENTS.md`.

## Constraints and Invariants

- **Standalone extensions, never forks of Wikibase** — deep integration via
  the stable Wikibase service API (`WikibaseRepo::getEntityLookup()`,
  `WikibaseRepoEntityTypes` hooks), like WikibaseMediaInfo / EntitySchema.
- Upstreamable from day one: `extension.json`, i18n (**en/fr/eo**), MediaWiki
  coding conventions, PHPUnit + MediaWiki integration tests,
  **GPL-2.0-or-later**.
- **No Node sidecars/services** — the citation sidecar was removed; D4 is
  in-process citeproc-php.
- **No number-mirroring of Wikidata P-numbers** — ontology alignment as data
  (mirror properties + equivalent-property statements).
- Vendored third-party assets (`resources/katex/`, `resources/highlight/`,
  `styles/*.csl`) — never re-fetch from CDNs at runtime. The GeoGebra app
  bundle is likewise never a runtime CDN: it is installed per environment by
  `tools/install-geogebra.sh` and served from the cookie-less player origin.
  The Pyodide distribution is likewise never a runtime CDN: it is installed by
  `tools/install-pyodide.sh` and served from the wiki's own origin
  (`packageBaseUrl` pinned locally so `loadPackage` cannot fall back to
  Pyodide's bundled jsDelivr default).
- The fetch providers must stay **SSRF-allowlisted** (no arbitrary URLs).
- The XSS suite is mandatory for LibreScienceTools — injections must not
  survive rendering on any embed surface.

## Input/Output Expectations

- **Input**: manifest CSV/JSON (vocabulary, citation maps), Wikibase
  entities (statements), user input on the `Special:` pages / embed API.
- **Output**: rendered embed fragments (quote/code/math), formatted
  citations (APA/Vancouver/BibTeX/RIS), created entities from external
  authorities, oEmbed responses.
- **Unit-test surface**: `tests/Unit/` (pure-PHP, no MediaWiki runtime) —
  renderers, sanitizer, manifest readers, citation converters/serializers.

## Documentation Reference

- `docs/README.md` — stack table (installed extensions + skins/Translate)
- `docs/decisions/` — `opaque-id.md` (fork maintenance rejected),
  `ontology-alignment.md`, `raw-rdf-in-blazegraph.md`
- `docs/contribution-guide.md` — pointer to the on-wiki `Help:Contributing`
  family (editor-facing usage of the content pages)
- `composer.json` — dev-only PHPUnit/data-model deps; WikibaseCitation's
  own `composer.json` (citeproc-php) installs its `vendor/` in the
  extension dir

## Domain-Specific Rules for Agents

- Never modify Wikibase itself — if integration needs more surface, use the
  service API or hooks; document why in a decision.
- Keep the fetch layer boundary clean: providers implement
  `HttpClientInterface` and return `ProviderResult`/`*Record` DTOs — mock
  providers only at that boundary in tests.
- Sanitize all user content before rendering (FragmentSanitizer) — the XSS
  suite is the gate.
- i18n changes must ship all three languages (en/fr/eo).
- Manifest changes are data, not code: review them like schema migrations
  (they feed D1 importers and the seed's exact-label skip).

### Nov 2026 smart-mention / collision / upload batch

- **Smart internal mention** (ADR
  `docs/decisions/nov-2026-smart-mentions-collisions-uploads.md`):
  `Hooks::onHtmlPageLinkRendererBegin` rewrites only UNPIPED links to the
  five classic namespaces (caption = `Title::getText()`, Source wrapped in
  `<i>`), skips comment-rendered links, and leaves piped/self links alone.
  `mention.js` copies `[[<page>]]`. No `wbMentionLabel`/`wbMentionItalic`.
- **Add\* exact-label collision**: `Spec/CollisionFinder` detects an existing
  exact-label item whose `wikibase` sitelink points at a different page
  (the class-filtered duplicate guard cannot see an unclassified item). The
  browser routes to `<token>/collision` with reuse/delete/duplicate
  (`Spec/LabelSuffix`); the API returns `{ collision: 1, collisionOf, … }`
  and accepts `collisionAction=reuse|delete|duplicate`. A target page
  already owned by another item keeps the existing duplicate/link-confirm
  flow. `confirmDuplicate=1` uses the next suffix when an exact label
  exists.
- **Orphan cleanup**: `Hooks::onPageDeleteComplete` (Main namespace) deletes
  the sitelinked item only when it has no statements/description/aliases and
  its only sitelink is the deleted page (`Flow/OrphanItemDeleter`).
- **Sandbox housekeeping (`maintenance/purgeSandboxPages.php`)**: the house
  sandbox — `User:RonzzWikiCowriterAI/Sandbox/<Model>`, `GeoGebra:Sandbox/<Name>`
  and `Animation:Sandbox/<Name>` — holds throwaway validation pages produced by
  the Veramiko models. A daily cron runs the script with `--apply
  --age-days=7`: a page whose latest revision is older than the window is
  deleted, then its sitelinked item is deleted only when the item's sole
  sitelink is that page (`Spec/SandboxPagePolicy`, pure/unit-tested).
  `--dry-run` is the default and `--verify` exits 1 when a stale page was not
  deleted. This keeps the sandbox from accumulating without granting any model
  the `delete` right.
- **Upload UX**: URL-mode uploads arm a 1 s delayed modal overlay
  (`uploadform.js`); the source toggle clears the deselected source's
  preview (`mw.libreScienceTools.uploadImage.clearPreview/refresh`).
- **GIF**: `$wgMaxAnimatedGifArea = 60 MP` in production and the dev mirror;
  stale static GIF thumbs must be regenerated after the config change.
- **AddQuotation attribution**: `attributedTo` is optional; the flow errors
  only when both `attributedTo` and `source` are blank. `Spec/QuotationSourceAuthor`
  inherits the UNION of every selected source's authors (several `source`
  items are allowed, one statement each; deduplicated, order-preserving) and
  accepts a source without an author. The
  canonical contract exposes `requiredAnyOf`; the pinned MCP contract and
  tools were regenerated.

### Nov 2026 follow-up batch — mention capitalisation, automatic retries, ranking, proprietary license

- **Right-click "Capitalise first letter"**: `Spec/MentionSnippet` gains
  `capitalizePrefixedTitle()` / `capitalizedFromPrefixedTitle()` (page name
  after the namespace, UTF-8 aware). `Hooks` emits
  `wbReferenceSnippetCapitalized` / `wbMentionLinkCapitalized`;
  `resources/mentioncontext.js` attaches a context menu to every "Copy
  internal mention" button (content toolbar, section controls, classic/Item
  page). A normal click is unchanged. ADR
  `docs/decisions/nov-2026-mention-retry-ranking-license.md`.
- **Automatic token retry**: upload auto-retries the same fetch once after
  refreshing a stale CSRF token. Edit-page recovery is same-origin guarded:
  `Spec/SameOrigin` + `Hooks::wireEditSessionRetry` mark the forced-preview
  page (`wb-edit-token-refreshed`) only for a same-origin POST from a
  logged-in user, and `resources/editsessionretry.js` resubmits once with
  `wbTokenRetry=1` (no loop). Cross-site POSTs keep core's preview.
- **Add\* relevance ranking**: `Fetch/RecordRanker` (above).
- **Proprietary license + non-FOSS default**: the preseed gains a
  `software license`-class **Proprietary** item (`foss=false`); the
  AddSoftware license field is required on create, pre-populated with the
  known licenses and paired with an **Unknown license** checkbox
  (`resources/softwarelicense.js` disables/clears the combobox; the server
  clears the license and defaults to Software:). `SoftwarePageKind` no
  longer treats an empty/unresolved license as FOSS. Update keeps the
  no-clobber rule (license optional, no checkbox). **Q2721 repair**: add
  P34 → Proprietary and fix the `Software:` page's `{{FOSS}}` template to
  `{{Software}}`.

### Nov 2026 — namespace titles, AddSource module fix, upload author/source, thumbnail credit

- **Namespace display titles**: a content page in a non-main, non-user
  namespace (`Source:Beloved`, `FOSS:…`) renders its H1 + browser title as
  "Beloved in Source" (`Spec/NamespacePageTitle`; message
  `libresciencetools-namespacepagetitle-in` en/fr/eo). `Hooks::applyDisplayTitle`
  is the ONE article-view guard and calls the existing User-subpage branch
  (`UserPageTitle` + `resources/userpagetitle.js`) or the namespace branch.
- **AddSource autofill-confirm fix**: `SpecialAddSource::execute()` overrides
  the base `execute()` with class-scoped routing and never registered the
  shared modules, so `entityconfirm.js` (and `uploadmeta`, `fileselect`,
  `languagemulti`, `uploadimage`) never loaded on AddSource/UpdateSource —
  the server-rendered "we think this corresponds to …" banner's
  `[Yes]`/`[No]` buttons were dead. The list now lives in
  `SpecialAddExternalEntity::registerCommonModules()`; both `execute()`
  methods call it. E2E asserts the scholarlyArticle review page loads them.
- **Special:Upload semantic author/source**: `UploadHooks` adds an "Author"
  free-text field + "Specify the author as a semantic entity" checkbox
  (agent-class `EntityCombobox` → `attributed to`), and a "Source" entity
  combobox (source-class scoped) + "Specify the source as plain text"
  checkbox. New string property **`image source`**
  (`manifests/properties.csv` + `IMAGE_PROPERTY_KINDS` +
  `imagePropertyIds()['imageSource']`; re-seed required). The server reads
  the mode the checkbox selects (`UploadHooks::authorFieldValues` /
  `sourceFieldValues`); `resources/uploadform.js` swaps the rows and the
  empty-author warning follows the active mode. An entity source with a
  blank author inherits the source's `attributed to` authors
  (`ImageItemCreator::attributedToIds`). The File: page attribution block
  links entity values (`[[:Item:Q…|label]]`) and escapes plain text.
  `action=imagefacts` gains `authorEntity`/`sourceEntity`/`sourceText` and
  the matching `clear` tokens; `imagefacts-fields` exposes the provenance
  ids. The MCP image-facts tools mirror the fields (`dist/` rebuilt).
- **Automatic media credit (ADR `docs/decisions/media-credits-all-embeds.md`)**:
  `Media/ImageCredit` (the `ImageBeforeProduceHTML` handler) appends a compact
  "Image: author · license · source" `<div class="wb-image-credit">` to the
  caption of ANY captioned file embed on a content page — images, audio,
  video and PDF (the old bitmap/drawing media-type guard is gone). The credit
  resolves from the file's sitelinked item (entity labels link to their
  classic/Item pages; missing facts degrade silently). The image item page is
  a parser-cache dependency (the `ItemImage` pattern) and
  `resources/imagecredit.css` uses Codex tokens. **Captionless embeds**
  (plain image, audio/video player, PDF/EPUB/DJVU link) get the same credit
  client-side: `Hooks::wireEmbeddedMediaOpenLinks` resolves
  `ImageCredit::creditLineFor()` into `wbEmbeddedFiles` (plus `internal`),
  and `resources/mediaopen.js` appends it with the open link. **Galleries**
  get ONE paragraph below the gallery for all images; **infoboxes**
  (`.wb-infobox`, `.wb-image-gallery`) are skipped (the on-wiki templates
  carry `wb-infobox`). Suppression: `class=noCredit` (stripped, leaving a
  `wb-no-credit` marker the client-side path also honours) and a bare
  `noCredit` caption (`Spec/ImageCredit`, unit-tested). Internal files skip
  the client-side link/credit for anonymous readers. **Wikitables** (Nov
  2026): the server emits a `tableCredit` line
  (`Image: <file> · <author> · <source> · <licence>`, `ImageCredit::
  creditLinesFor`) and `resources/mediaopen.js` moves every
  `.wb-image-credit` out of the cells into ONE `.wb-table-credits` paragraph
  below the table — a credit in an 80 px cell forced the table to 1432 px in
  a 752 px column (`Crystal`). Parser-output change — purge the parser cache
  on deploy. See `docs/decisions/content-tables-and-fullscreen.md`.
- **Content-page layout + click-to-fullscreen (ADR
  `docs/decisions/content-tables-and-fullscreen.md`)**: a new module
  `ext.libreScienceTools.contentlayout` (`resources/contentlayout.js` +
  `.css`, loaded on classic article pages by `Hooks::wireContentLayout`)
  wraps each content `table.wikitable` (infoboxes excluded) in
  `.wb-table-block > .wb-table-tools + .wb-table-scroll` so a wide table
  scrolls instead of overflowing; pins a thumb/frame's width to its media's
  declared width (a long caption/credit otherwise widened a 250 px video to
  542 px on `Solid oxide fuel cell`); adds `clear: both` to content
  headings/tables/galleries/references (a tall float overlapped the next
  `h4` on `Crystal#Defect`); and gives each table an icon-only fullscreen
  control (four corners / close cross). A plain left click on a
  File:-linked content image opens the **native Fullscreen API** viewer
  (see `resources/mediaviewer.js` below); Ctrl/Cmd/Shift/middle click keeps
  the File: link. Native fullscreen only — no fixed-position wrapper (the
  reason the old PDF control was removed). Infoboxes are excluded.

- **Classic-page media UX (ADR `docs/decisions/classic-page-media-ux.md`,
  Nov 2026)**:
  - **Player share** — `ext.libreScienceTools.videoshare`
    (`resources/videoshare.js|css`) hides TimedMediaHandler's
    `.vjs-mw-endcard` (video AND audio) and adds a share icon to the
    video.js control bar before the fullscreen toggle (skipped under 200 px).
    It hooks `mw.hook( 'tmh.player.loaded' )` and opens an OOUI dialog with
    the File: link (copy + `navigator.share`) and the
    `?embedplayer=true` iframe code. Loaded on classic pages
    (`wireContentLayout`) and `File:` pages (including `?embedplayer=true`).
    No TMH fork. The end card's messages/plugin live in upstream
    `resources/mw-endcard/mw-endcard.js`.
  - **Image viewer** — `ext.libreScienceTools.mediaviewer`
    (`resources/mediaviewer.js|css`, depends on contentlayout) fullscreens a
    dedicated `.wb-media-viewer` layer: dark Wikipedia-style chrome (file
    name → File: page, close cross, caption/credit), 5-second auto-hiding
    chrome, gallery prev/next + arrow keys, and a right-click attribution
    card (credit line + Licensing/File page links). The `contextmenu`
    handler does **not** `preventDefault` — the browser's native image menu
    stays available. The viewer shows the ORIGINAL media URL
    (`data-wb-media-url`), falling back to the thumbnail. Content images no
    longer show the visible open/File-page links: `Media\FileOpenLink`
    skips `image/*` (`Spec\MediaOpenLink::isImageMime`, unit-tested) and
    `mediaopen.js` skips `img`. Galleries keep ONE printable credit
    paragraph (`.wb-gallery-credits`, no open links).
  - **Tall figures** — `contentlayout.js` measures the text lines beside a
    float (Range client rects in the float's vertical band) and moves the
    figure below the text into ONE centred `.wb-figure-row` when the text
    ends >100 px above the figure's bottom; qualifying figures share a row
    only when they share BOTH the next run break and the parent container (a
    figure inside a collapsed block has no following sibling — grouping on
    the null anchor alone merged figures from different blocks). Original
    positions are restored from a placeholder comment before every debounced
    resize re-measure.
  - **Selection interlinking** — `ext.libreScienceTools.selectionlinks`
    (`resources/selectionlinks.js|css`) shows a two-button toolbar on a text
    selection (link / share; the copy-wikitext action was dropped — the
    legacy parser output has no DOM→source map). It copies a bare
    `[[Page#wb-sel=<base64url>]]` or the absolute URL; a custom fragment is
    used because MediaWiki normalizes a native `#:~:text=` fragment
    (spaces → underscores). On arrival the module decodes the payload
    (`{t,p,s,h}`), finds the text (whitespace/case-normalized, context- and
    heading-scored), scrolls it into view and wraps it in
    `.wb-sel-highlight` until a click or Esc. Selection extraction and
    arrival indexing share one ignored-node predicate (script/style/noscript,
    toolbar, media viewer, `.katex-mathml`, `mjx-assistive-mml`): the hidden
    KaTeX/MathJax accessibility MathML duplicates the visible glyph text, so
    skipping it on both sides lets selections spanning inline `$…$` math
    match and highlight.

## 2026-12 batch: File labels, classic-page subpages, animation entities

- **File: item labels** carry a ` (File)` suffix (`Spec/FileLabelSuffix`;
  `ImageItemCreator` / `AccessFileItemCreator`), with
  `maintenance/backfillFileItemLabels.php` (`--dry-run`/`--apply`/`--verify`)
  for the existing items. Identity stays the File: page sitelink; the label
  lookup also tries the legacy un-suffixed label.
- **`Special:AddMath`'s subject field excludes File entities**: the combobox
  sends `action=entitysearch&exclude=file` (`EntityTermSearch` skips items
  sitelinked to a File: page, or `instance of` the image class), and the web /
  API / MCP write paths reject a File id (`Media/FileEntity`). The property
  formerly labelled `describes` is now **topic** (alias `describes`);
  `maintenance/renameVocabularyTerms.php` performs the production rename
  before re-seeding, and the AddMath field is labelled Topic.
- **Classic pages list their subpages** in an auto-appended `== Subpages ==`
  section before References (`Spec/SubpagesSection` +
  `Hooks::onOutputPageBeforeHTML`). Direct subpages keep their relative path;
  `/Practice/*` descendants go under `=== Practice ===` with leaf labels;
  translation copies and `/archivedText` are skipped.
- **Animation entities**: every complete-HTML `Animation:` page gets a
  sitelinked item (`<leaf> (Animation)`, `instance of animation`) holding the
  authorship facts (author free text/entities, source/source URL, year,
  licence, additional licence information, topic). The layer is in
  LibreScienceTools: `Flow/AnimationItemWriter`, `Flow/AnimationFlowService`,
  `Api/ApiAddAnimation` (`action=addanimation` + `-fields`, in the canonical
  field contract), `Spec/SpecialUpdateAnimationInfo` (snapshot diff + blank
  clears), `Media/AnimationCredit` (the credit line and the `action=raw`
  provenance comment, inserted after the doctype), the missing-authorship
  banner + Edit metadata action in `Hooks`, and
  `maintenance/backfillAnimationItems.php` for the existing pages. The
  Animations extension renders the credit in the embed caption and the page
  view (guarded `class_exists`). A rename WITHIN `Animation:` keeps the item
  on the page (`Flow/AnimationPageMover` via `PageMoveComplete`): the item is
  found by the OLD title's sitelink (never a title/label match), the sitelink
  is re-pointed, and the `<leaf> (Animation)` label is refreshed only while it
  is still the default for the old title (a custom label is conserved); a page
  with no sitelinked item gets one created as a new animation would. A move
  into or out of the namespace is refused by the Animations extension's
  `MovePageIsValidMove` guard. See `docs/decisions/animation-entities.md`.
- **Author name**: the free-text author property (`image author`) is now
  labelled **author name** with `image author` as an alias, shared by image
  and animation facts (same rename script; config key `imageAuthor`).

## 2026-12 batch: proper-name inheritance, media toolbars, credit toggle, upload describes

- **`Category:Proper name` is inherited**: `Spec\MentionSnippet::ancestorPrefixedTitles()`
  + `Hooks::isProperNameTitle()` treat a Main-namespace page as a proper name
  when it OR any `/`-ancestor is categorised; the category is resolved at
  read time (`WikiPage::getCategories()`), request-cached. See the
  `section-auto-anchors-and-proper-name-category.md` amendment.
- **`{{#statement-row:}}` invalidation**: the item is registered as a parser
  dependency BEFORE the data check (so adding a property to a previously
  empty row invalidates it); `Hooks::purgeStatementRowDependents()` runs from
  `PageSaveComplete` + `WikibaseChangeNotification`, deferred with
  `DeferredUpdates::PRESEND` (the notification fires before the commit), and
  `doPurge()`s the sitelinked classic page + invalidates `Item:Q`, then
  deletes the parser-cache entries explicitly (`ParserCache::deleteOptionsKey`)
  because `page_touched` has 1-second granularity. Pages using the function
  stay parser-cacheable (the earlier `updateCacheExpiry(0)` disable was
  removed 2026-12-14 — it forced a full re-parse of every infobox page on
  every view). Verified on production (add/remove ORCID on Q4524) and by
  `run_section_actions_e2e.py`'s claim add/remove flow. See the
  `content-preview-and-infobox-rows.md` amendment.
- **GeoGebra / Animations page toolbars** moved inline into the Vector 2022
  title bar and gained **Open in new tab** (GeoGebra player `full=1` sizes to
  the tab; Animation opens the `full=1` frame). **Show preview** now renders
  the worksheet/animation: GeoGebra reuses the `<geogebra>` tag; Animation
  renders the unsaved document in a sandboxed `srcdoc` frame with the
  `Special:AnimationFrame` CSP injected as a meta tag
  (`AnimationDocument::withCspMeta`, `AnimationCsp::forConfigValues`).
- **Table/gallery image credits** are collapsed behind a "Show image credits"
  text button (`resources/mediaopen.js`); the `.wb-table-credits` /
  `.wb-gallery-credits` wrappers are unchanged.
- **Special:Upload** shows the Rights basis field only for Proprietary / All
  rights reserved, and adds a multi-value **Describes (semantic entity)**
  combobox writing the existing `describes` property through
  `ImageItemCreator` (read back by `ImageFactsRecord` for re-upload prefill).
- Tests: `MentionSnippetTest` (ancestors), `AnimationDocumentTest` /
  `AnimationCspTest` (CSP meta / shared policy), `ImageFactsRecordTest`
  (describes), and the CI E2E additions in
  `run_geogebra_namespace_e2e.py`, `run_animations_e2e.py`,
  `run_imagefacts_e2e.py` / `run_pages_e2e.py`; the statement-row cache purge
  is covered in CI by `run_section_actions_e2e.py` (add/remove a claim on a
  scratch classic page's item; the row must follow on the very next view).

## 2027-01: theme-adaptive templates and the content lint

- **Neutral math scanner (`extensions/SimpleMathJax/MathDelimiterScan.php`)**:
  the ONE implementation of the MathJax FindTeX delimiter semantics
  (longest-first openers, braced groups, `\$`/`\\` escapes, blank-line stop,
  `\begin{env}`) — `scan()` returns spans + unmatched delimiters, `mapSpans()`
  transforms span contents, `findClose()` the closing search.
  `SimpleMathJaxQuotes` and `SimpleMathJaxMultiline` are thin adapters over it
  (existing tests unchanged); `ContentLint` consumes `scan()` for
  `math-unbalanced`. `AutoloadClasses` entry added.
- **Content lint (`LibreScienceTools\Spec\ContentLint`, pure)**: rules
  `math-unbalanced`, `theme-literal` (colour literal in an inline style /
  `bgcolor` not wrapped in `var(`; masked blocks skipped), `style-important`.
  Opt-out `[[Category:noLint]]`. `Lint\ContentLintService` is the MW glue
  (delims from `$wgSmjExtraInlineMath`/`$wgSmjDisplayMath`/`$wgSmjDirectMathJax`,
  `isEligibleTitle` = content model `wikitext`, namespace filter
  `$wgLibreScienceToolsContentLintNamespaces` (default all), message rendering,
  banner/worklist HTML). **Position highlight + Repair (2027-01)**: every
  problem carries `offset`/`length` and the token's span inside the excerpt
  (`highlightStart`/`highlightLength`, rendered as `<mark class="wb-contentlint-mark">`;
  `column` is a character column). `Spec\ContentLintRepair` (pure) +
  `Lint\LintRepair` (MW) build ONE "Repair" link per banner/Special page from
  core's `Parser::getFlatSectionInfo()` section definition: single-section
  problems → `action=edit&section=N`, multi-section → full-page `action=edit`,
  with `wblint=1`, `wblintline`/`wblintend` (contiguous first→last offending
  line span), `wblintrules` and a prefilled `summary`
  (`Repair content lint: <rules>`). The edit form opened via Repair lints the
  FULL page (section textbox spliced with `Parser::replaceSection()`, so
  section edits no longer lint only their section) and
  `resources/contentlintedit.js` selects the line span from `wbContentLintEdit`.
- **Surfaces**: `Hooks::wireEditFormContentLint` (edit-form warning box from
  the textbox, also after preview, never blocks),
  `Hooks::wireContentLint` (read-view collapsible banner +
  `wbContentLint` JS config + `ext.libreScienceTools.contentlint` toolbar
  badge `Lint (N)` — editors only via `PermissionManager::userCan('edit')`),
  `Hooks::wireContentLintCategory` (hidden `Category:Pages with lint problems`
  via `ParserOutput::addCategory` in `ParserAfterTidy`, skipped in
  preview/message parses), `action=wbcontentlint` (`ApiContentLint`: `page=`,
  `revid=`, `text=`, `raw=1`; read rights enforced), `Special:ContentLint`
  (`/Title` + recent-changes worklist, capped 200), and
  `maintenance/lintContent.php` (sweep, `--namespace`, `--limit`, `--json`).
- **Repo side**: `tests/Unit/WikiPagesContentLintTest.php` (wiki_pages guard),
  `tests/Unit/ContentLintTest.php`, `tests/Unit/MathDelimiterScanTest.php`;
  `tools/wiki_content_lint.php` CLI (no Composer) run by
  `.github/workflows/wiki-pages.yml`; `tools/ci_scope.py` now classifies
  `wiki_pages/` as `unit-only`. `WikiPagesContentLintTest` + the CLI honour the
  `[[Category:noLint]]` opt-out.
- **Templates/Common.css**: `wb-source-banner`, `wb-infobox-title`,
  `wb-style-layer` (token classes) replace the inline colour styles in 43
  templates; the `[style*=…] !important` overrides are removed from
  `ThemeToggle/resources/themeToggle.css`; `Common.css` + `contentlint.css`
  joined `ThemeTokensTest::AUDITED_FILES`.
- **Theme adaptation rule** (LW rule 3 in `Help:Contributing/styleGuide/...`):
  no colour literals in inline styles; Common.css class or `var(--token, …)`.
- E2E: `tests/e2e/run_contentlint_e2e.py` (API, Special page, edit-form and
  read-view banners, editor vs anonymous visibility, tracking category,
  opt-out). Decision records: `docs/decisions/content-lint.md`,
  `docs/decisions/theme-adaptive-templates.md`.
