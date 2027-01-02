# Libre Science — librescience.org

Self-hosted **Wikibase** (structured-data wiki, the software behind Wikidata) on
`ronzz-linux-server-2` (158.178.193.231). Re-enabled Aug 15 2026; renamed and
moved to `librescience.org` on Dec 17 2026 (the legacy host
`wikibase.ronzz.org` redirects to the canonical domain — see
`docs/decisions/domain-migration.md`).

> **Instance deployment details (stack, endpoints, services, access control,
> uploads, media, CLI operations) are documented on the gated wiki** at
> **`RonzzIT:Wikibase`** · **`RonzzIT:Wikibase/Reference`** ·
> **`RonzzIT:Wikibase/CLI`** (librescience.org, `it` user group).
> They were moved out of this public repo on 2026-08-20 — update the wiki pages,
> not this file.

## What stays public (this repo)

- Extension code: LibreScienceTools, WikibaseCitation, LanguageBar (+ the
  shared entity model);
  **DPLforum** (third-party forum, vendored at `extensions/DPLforum/`) +
  **InputBox** (third-party thread-creation field, `extensions/InputBox/`) —
  see their `VENDORED.md` + `docs/decisions/forum-dplforum.md`);
  **LabeledSectionTransclusion** (third-party named-section transclusion —
  `{{#lst:}}` / `{{#lsth:}}` plus `<section begin/end>` markers, vendored at
  `extensions/LabeledSectionTransclusion/` — see `VENDORED.md` +
  `docs/decisions/section-transclusion.md`); **Diagrams**
  (third-party diagram extension — PlantUML/GraphViz/Mscgen server-side +
  Mermaid client-side — vendored at `extensions/Diagrams/` — see
  `VENDORED.md` + `docs/decisions/diagrams.md`); **SimpleMathJax** (third-party
  inline-LaTeX-math extension, dual-track `$…$`/`$$…$$` rendering: KaTeX
  default, MathJax 4 opt-in — vendored at `extensions/SimpleMathJax/` — see
  `VENDORED.md` + `docs/decisions/inline-latex-math.md` +
  `docs/decisions/dual-track-math-rendering.md`); **CookieConsent** (third-party
  GDPR/CNIL cookie notice, patched — Reject all + 180-day consent — vendored at
  `extensions/CookieConsent/` — see `VENDORED.md` +
  `docs/decisions/cookie-consent.md`); **CSVTable** (house media handler,
  `[[File:data.csv]]` rendered as a wikitable — `extensions/CSVTable/` —
  see `docs/decisions/csv-table-embed.md`); **InteractiveSvg** (house
  parser-function extension, `{{#interactive-svg:File.svg|300px|center|Caption}}`
  inlines an uploaded SVG whose `inkscape:label` hotspot/bubble groups are
  interactive, with image-style width/alignment/caption, animation-style
  actions and the automatic credit — `extensions/InteractiveSvg/` — see
  `docs/decisions/interactive-svg.md`); **Pyodide4MediaWiki** (house
  extension, client-side Python execution of `class="pyodide"` code blocks via
  Pyodide/WASM — `extensions/Pyodide4MediaWiki/` — see
  `docs/decisions/pyodide4mediawiki.md`); **ThemeToggle** (house extension,
  Vector 2022 sun/moon quick toggle for the skin's native day/night theme —
  `extensions/ThemeToggle/` — see `docs/decisions/vector-2022-theme-toggle.md`);
  **Animations** (house extension, JS/SVG animations as CONTENT — an HTML
  document in the `Animation:` namespace shown on its own page in the same
  sandboxed frame, embedded with `{{#animation:Page}}`, with a copy-embed /
  download-source toolbar and native-width-capped embeds —
  `extensions/Animations/` — see `docs/decisions/animations.md`); **CloudflarePurge** (house
  extension, purges a file's unversioned `/images/…` URL from Cloudflare after
  an upload — `extensions/CloudflarePurge/` — see
  `docs/decisions/cloudflare-purge.md`)
- seed/ (bootstrap orchestrator), tools/, tests/, dev/ (CI stack)
- `wiki_pages/` — the tracked production `MediaWiki:` / `Template:` page
  mirror (manifest + state + `tools/wiki_pages.py`; see
  `docs/decisions/wiki-pages-parity.md`)
- `docs/decisions/` — ADR-style design rationale (opaque IDs, ontology alignment,
  raw RDF in Blazegraph, cite-by-QID, static LLM translation, automatic
  languages bar, forum via DPLforum, diagrams via Extension:Diagrams, inline
  LaTeX math via SimpleMathJax, rich content + math note, content-page
  reference toolbar, copy internal mention + quotation attribution,
  fictional-character aliases, source language field, client-side Python via
  Pyodide, JS/SVG animations as sandboxed content, inferred content sources
  from inline citations, media URL cache-busting, File page bulk version
  delete, LLM context toolbar + recursive citation expansion, dual-track
  KaTeX/MathJax rendering, cookie consent notice, interactive SVG figures,
  named-section transclusion via LabeledSectionTransclusion, icon-only core
  page-action/tools controls on Vector 2022)
- `docs/contribution-guide.md` — pointer to the on-wiki `Help:Contributing` family
- Editor-facing rules live on-wiki at `Help:Contributing` (public)

## Official documentation & tutorials

- **MediaWiki** — https://www.mediawiki.org/wiki/MediaWiki · Manual: https://www.mediawiki.org/wiki/Manual:Contents
- **Wikibase** — https://www.mediawiki.org/wiki/Wikibase · API docs: https://doc.wikimedia.org/Wikibase/master/php/
- **Wikidata intro** — https://www.wikidata.org/wiki/Wikidata:Introduction
- **SPARQL 1.1 spec** — https://www.w3.org/TR/sparql11-query/
- **Wikidata SPARQL tutorial** — https://www.wikidata.org/wiki/Wikidata:SPARQL_tutorial
- **WDQS** — https://www.mediawiki.org/wiki/Wikidata_Query_Service
- **MediaWiki API** — https://www.mediawiki.org/wiki/API:Main_page
- **Wikibase API** (entity CRUD) — https://www.wikidata.org/w/api.php
- **wikibase-docker** (reference deployment) — https://github.com/wmde/wikibase-docker

## Decisions

Architecture/design choices (ADR-style) live in `docs/decisions/`:
`opaque-id.md` (entity IDs stay opaque Q/P), `ontology-alignment.md` (mirror
properties + equivalence mappings), `raw-rdf-in-blazegraph.md` (two-worlds:
curated entities + native RDF), `cite-by-qid.md` (citations as a derived view),
`citation-engine-review.md` (citation-engine audit: book `page(s)` mapping and
BibTeX/RIS field coverage),
`static-llm-translation.md` (static LLM-maintained copies, no translation markup),
`automatic-languages-bar.md` (the languages bar is injected by default on
content pages),
`owui-wiki-writer.md` (Open WebUI as the LLM writer studio — MCP endpoint +
least-privilege writer bot), `reuse-file-subdomain-sourcecite.md` (reuse-file
CONTAINS search, subdomain parent inference, Source-page internal citation),
`zotero-source-classes.md` (Zotero/CSL-aligned source classes + class-scoped
entity comboboxes), `addsource-improvements.md` (title-only required fields,
multi-value territorial jurisdiction + international marker, the `text`
catch-all class, and the `bool|string` return-type fix),
`add-forms-fixes-2026-09.md` (case-insensitive entity search, infusion-safe
combobox class scope, `Special:UpdateSoftware` prefill, page-title
normalization, `Special:NewItem` Main-namespace pages),
`classic-page-toolbar.md` (the classic per-kind pages render the same action
toolbar as the Item: page; the Item page also gains the "Copy internal
mention" button linking to the classic page — `mention-and-quotation-attribution.md`
§Item-page toolbar parity), `csv-table-embed.md` (uploaded CSV rendered as a
wikitable via `[[File:data.csv]]` + the existing-extension survey),
`wiki-bug-fixes-2026-09c.md` (OpenAlex author name split, the clipboard-blocked
upload-copy fallback, and the multiline-display-math `gathered` wrap),
`label-title-and-page-item-linking.md` (the label→title first-letter
capitalization fix + the Main-page→item reverse hook), `upload-enhancements.md`
(`Special:Upload` + Add\* portrait/logo uploads — Wikimedia metadata fetch +
429 blob fallback, semantic license combobox, item-per-upload; round 5: the
Wikimedia SVG-thumbnail source fix + the converted-upload source-radio
preservation), `subpages.md`
(subpages in every namespace, Main included; the breadcrumb needs an existing
parent page), `userspace-title.md` (`User:<name>/<page>` renders as
`<page> by @<name>` with a linked author), `upload-image-tools-and-plain-content.md` (local-file upload
preview + client-side resize + extension auto-correction; `{{#content:}}`
expands to plain wikitext — math via SimpleMathJax, no `.wb-embed` chrome;
the AddMath note sits below Content and shows in the preview),
`semantic-entity-label-language.md` (the AddSource `labelLanguage` field
extended to every semantic-entity Add\*/Update\* form + `addsemanticentity`),
`upload-source-memory-dragpaste.md` (`Special:Upload` remembers the File/Url
source across "upload another"; the dependency-free `uploadpaste.js` binds
the drop/paste intake before the heavy upload modules load, so a paste is
never lost to a cold cache; the Add\* image dialog paste works too),
`printable-version.md` (namespace/subpage-stripped print title, centered
authors, the "Download" toolbar menu (PDF / HTML / expanded wikitext), the
cover-page popup, and the browser Save-as-PDF filename),
`law-embed-code.md` (legal provisions are embeddable — the `law` class in
`ContentRenderer`; the Source-page "Copy embed code" button),
`addsource-law-addmore.md` (the `law` form's "Add more" submit + success
popup, parent legislation preserved), `classic-page-label-sync.md` (a direct
label edit renames the sitelinked classic page, a redirect left behind;
backtracking moves it back), `wiki-bug-fixes-2026-10.md` (the self-cited-book
citation duplication + class-suffix strip, the AddMath Note `$$…$$` preview
fix, the defensive AddPerson date normalization, bookExcerpt language
inheritance from the parent book, the content-page "Add section" action, and
the label/description fallback that makes `fr`/`eo`-only items visible in the
search results and on their Item: pages),
`upload-another-fetch.md` (the "upload another" destination tab + same-origin
fetch POST; inline error recovery, file preservation, CSRF refresh),
`wikimedia-file-page-upload.md` (a Wikipedia/Wikimedia `File:` DESCRIPTION
page URL resolves to the file's own bytes through its wiki API — metadata
AND image; own-wiki API, `imageinfo.url`, the preview thumb), `vector-2022-theme-toggle.md` (Vector 2022 as the default skin +
the sun/moon quick toggle using the native `vector-theme` preference), and
`namespace-rename-cheatsheet.md` (`Cheatsheets` → `Cheatsheet`, namespace
alias as the redirect-equivalent, sitelink and content-link updates).

Later content-page UX: `section-controls-and-editor.md` (each per-section
control in its own `[ ]` bracket pair + "Add section below"/"Delete section",
and the topmost-heading auto-summary), `section-controls-editpage-editor.md`
(the controls extended to every classic article page, and the append editor
rebuilt on core's `EditPage` — built-in Show preview / Show changes, minus the
minor-edit checkbox) and `geogebra-inline-commands.md` (the
`<geogebra>` parser tag: raw GeoGebra commands rendered by the sandboxed
player without an uploaded `.ggb`).

Sync/search follow-ups: `search-items-section.md` (Special:Search surfaces
Wikibase item labels through the shared CONTAINS term search), `search-title-suggestions.md`
(partial-title typeahead for the header search and Portal home search box),
`addsource-class-scoped-search.md` (AddSource Wikidata candidates are scoped
to the selected class — book also accepts literary works), and
`wiki-pages-parity.md` (two-way repo ↔ production sync for
`MediaWiki:`/`Template:` pages, with conflict detection and a dedicated bot).

October 2026 Add\* UX batch: `add-ux-batch-2026-10.md` (the append editor
redirects to the section just added; the AddQuotation "Attributed to"
typeahead is scoped to agent classes; house CSS uses Codex theme tokens; BCE
dates are signed `-YYYY-MM-DD` values stored with the Julian calendar model;
the metadata-only `transcript` source class).

Nov 2026 access-file entities / upload multi-author / File PDF viewer:
`access-file-entities.md` (per-file `access file` items + `has access file`
links, per-access language, `PDF: en|fr` Source rendering, backfill),
`upload-multi-author-inference.md` (multi-value author entity + source author
inference on Special:Upload/UpdateFile), `file-pdf-viewer.md` (browser-native PDF viewer on File: pages and
Special:SourceFile; the custom fullscreen control was later removed — see
`fullscreen-removed-open-newtab.md`; native fullscreen was then added for
content tables/images in `content-tables-and-fullscreen.md`).

Dec 2026 chunked large-PDF OCR: `pdf-chunked-extraction.md` (Ghostscript
page batches + resumable state; large scans no longer hit Tika's 5-minute
HTTP 422).
Nov 2026 PDF text extraction: `pdf-text-extraction.md` (Tika 4 loopback →
Markdown `.extracted.txt` companion with the source file's internal marker;
`extracted text` qualifier on `has access file`; `Special:SourceText` +
`action=sourcefiletext`; MCP `get-file-text`; dedicated extraction job queue,
`pdf-text-extraction-queue.md`).
Nov 2026 AddSource abstract/summary: `addsource-abstract-summary.md` (the
content step is systematic for scholarly articles/books; the shared
`SourcePageSkeleton` gives the API/MCP the same page body; `abstract` /
`bookSummary` are page prose, not statements).
Nov 2026 pre-upload image editor: `upload-image-editor.md` (vendored TOAST UI
Image Editor, loaded on demand; crop/rotate/flip/filter; raster only; telemetry
disabled; `uploadimage.js` + `mediaeditor.js`; the Add\* "Add image" dialog —
the editor's entry point there — was fixed on 2026-11-23 after an
undeclared-variable `ReferenceError` made it unreachable).
Nov 2026 media credits: `media-credits-all-embeds.md` (credit every captioned
file type server-side; captionless images/audio/video/PDF links via
`wbEmbeddedFiles` + `mediaopen.js`; one paragraph per gallery; infoboxes
skipped; `noCredit` still suppresses). Nov 2026 content tables / figure width
/ fullscreen and the upload re-upload fix: `content-tables-and-fullscreen.md`
(wikitable credits move to one paragraph below the table; horizontal-scroll
table wrapper + **Full screen**; figures pinned to the media width; floats
cleared before headings/tables; plain image click opens the native fullscreen
viewer on the original media) and `upload-enhancements.md` §Follow-up (a new
file version replaces the image facts and the re-upload form is prefilled from
the current item).

Nov 2026 Update* clear semantics: `update-blank-clears-statements.md`
(a blank field on `Special:Update*` removes its statement when the item is
unchanged since form-open — the hidden `StatementSnapshot` guard; terms keep
no-clobber; the per-field ×/↶ clear/undo control).

Nov 2026 smart-mention / collision / upload batch:
`nov-2026-smart-mentions-collisions-uploads.md` (unpiped classic-namespace
mentions render the bare entity name and Source: is italic; the "Copy
internal mention" button copies the bare link; Add* exact-label collisions
offer reuse/delete/duplicate in the browser and return a `collision` result
from `addsemanticentity`/`addsource`; URL uploads show a delayed loading
overlay and the source toggle clears the deselected preview; animated GIF
thumbnails up to 60 MP; orphan Main-page items are deleted with their page;
AddQuotation inherits a single-author source when the author is blank).

Nov 2026 follow-up: `nov-2026-mention-retry-ranking-license.md` — the
right-click **Capitalise first letter** mention variant, automatic stale-
token retries for `Special:Upload` and the same-origin `action=edit` save,
relevance ranking of merged Add\* provider results, and the **Proprietary**
license + non-FOSS default (the Q2721 repair).

Nov 2026 curated scientific datasets: `curated-dataset-store.md` — the
`Dataset:` namespace, a manifest JSON page as the source of truth, a
purpose-built MySQL measurement store, `#dataset-table` / `#dataset-footnotes`
/ `#dataset-provenance`, and `action=datasetupsert` / `action=datasetquery`;
Wikibase + WDQS keep identity/provenance/citation. **Cargo is rejected** for
this use case (page-scoped write model, delete-then-reparse saves, 2 MB / 5 k
caps, no per-dataset access control); the original Cargo decision in #6/#7 is
superseded.

Dec 2026 move-over item merge: `page-move-item-merge.md` — moving a
Main-namespace page over an existing page keeps the destination item
(vacated titles are no longer orphan-deleted), merges the source item's
statements/missing terms/other sitelinks into it, and deletes the source item.

Nov 2026 classic-page media UX: `classic-page-media-ux.md` — TMH’s end card is
suppressed (video + audio) and replaced by a control-bar share icon; a
dedicated native-fullscreen image viewer (Wikipedia-style chrome, 5 s
auto-hide, gallery prev/next, a right-click attribution card that never
blocks the native menu) replaces the figure fullscreen; content images lose
the visible open/File-page links (audio/video/PDF keep them); tall floats move
below their text into one centred row (>100 px empty gap); the table
fullscreen control becomes an icon; and a selection toolbar copies a bare
`[[Page#wb-sel=…]]` link / the URL, with an arrival scroll+highlight.
