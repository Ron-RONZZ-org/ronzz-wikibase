# AGENTS.md — docs Agent Instructions

## Summary

Instance documentation for ronzz-wikibase (librescience.org): the stack,
endpoints, access control, admin/CLI operations, contribution rules and
ADR-style decisions. **Operational/server credentials never belong in this
repo** — they live in the private Nextcloud docs
(`RonzzIT:LinuxServer2` on the gated wiki).

## Purpose and Expected Behavior

This module is the human-readable companion to the code: how the instance is
deployed, how to operate it, and why it is designed the way it is.

- `docs/README.md` — public-safe pointer: official docs links, ADR pointers,
  contribution guide. **Instance deployment details (stack, endpoints,
  services, access control, uploads/media, CLI ops) moved to the gated wiki on
  2026-08-20**: `RonzzIT:Wikibase`, `RonzzIT:Wikibase/Reference`,
  `RonzzIT:Wikibase/CLI` (librescience.org, `it` group). On-wiki dev
  cheatsheets live in the `Cheatsheet:` namespace (issue #20,
  LocalSettings-only change) and technology dissections in the `HowItWorks:`
  namespace (issue #23, same mechanism, NS 2002) — incl. search behaviour
  (both namespaces searchable via `Special:Search`; API `list=search`
  `srnamespace` quirk).
- `docs/contribution-guide.md` — pointer: the editor-facing rules
  (properties/items, statements, API bulk editing, house rules) live on-wiki
  at the `Help:Contributing` family.
- `docs/wikibase-cli.md` — pointer stub: server-side admin/CLI operations now
  live on the gated wiki at `RonzzIT:Wikibase/CLI` (moved 2026-08-20).
- `docs/decisions/` — ADR-style decisions: `opaque-id.md` (opaque Q/P IDs,
  fork maintenance rejected), `ontology-alignment.md` (mirror properties +
  equivalence mappings, no storage-injection), `raw-rdf-in-blazegraph.md`
  (two-worlds: curated entities + native RDF under its own URI namespace),
  `cite-by-qid.md` (citations as a derived view over items — `{{#cite}}`/
  `{{#citations}}` parser functions, issues #24/#25; accepted but not yet
  implemented), `citation-engine-review.md` (systematic review of every
  citation surface + format; book `page(s)` → `number-of-pages` and BibTeX/RIS
  field coverage), `automatic-languages-bar.md` (the `{{Languages}}` bar is
  injected by default on content pages), `classic-page-citation-and-preview.md`
  (the classic-page "Copy citation" + page citation, the content-item preview
  mode, the Add* success popup + the "Copy internal mention" rename),
  `law-embed-code.md` (legal provisions embeddable through the quotation path
  — the Source-page "Copy embed code" button), `addsource-law-addmore.md` (the
  `law` form's "Add more" submit + success popup), `form-url-prefill.md` (URL
  query-param prefill for the Add*/Update* forms), `printable-version.md` (the
  "Download" toolbar menu: PDF / HTML / wikitext + cover page), and
  `classic-page-label-sync.md` (a direct label edit renames the sitelinked
  classic page, leaving a redirect; backtracking moves it back), and
  `math-note-split-and-page-actions.md` (the math pre/post-content notes, the
  per-section mention/URL copy controls, and the append "Add section" action
  — §2/§3 partly superseded), `section-controls-and-editor.md` (the bracketed
  per-section controls + "Add section below"/"Delete section" and the
  topmost-heading auto-summary — its scope + append-editor parts superseded),
  `section-controls-editpage-editor.md` (the controls extended to every classic
  article page, and the append editor rebuilt on core's `EditPage` for true
  Show preview / Show changes parity with only the minor-edit checkbox
  removed), `geogebra-inline-commands.md` (the `<geogebra>` tag rendering
  raw GeoGebra commands without an uploaded `.ggb`), and
  `curated-dataset-store.md` (curated scientific datasets: `Dataset:`
  namespace, manifest-as-source-of-truth, MySQL measurement store,
  `#dataset-*` parser functions, `action=datasetupsert`/`datasetquery`;
  **Cargo rejected** — the #6/#7 Cargo decision is superseded), and
  `llm-context-toolbar.md` (Copy LLM context button + recursive
  `action=raw&templates=expand`),
  `llm-context-source-raw.md` (Source: pages' LLM context points at the
  raw file endpoint; the page-range fields build `/page/N[-M]`),
  `source-raw-text-endpoint.md` (page-delimited PDF extraction, the
  `Special:SourceText/raw/…[/page/N[-M]]` plain-text endpoint, physical-page
  warning and large-file TOC rule), `source-llm-context-companion.md` (the
  canonical Source-level LLM-context companion `File:<Source label> (LLM
  context).txt`, the `Special:SourceText/raw/item/<Qid>` route shared with the
  File route, and `maintenance/buildSourceCompanions.php`),
  `source-text-conversion.md` (the companion's text conversion pipeline:
  `Spec\SourceTextFormat` tier order native → convertible → PDF,
  `Spec\PandocCommand`/`SourceText\PandocConverter` pandoc argv + JATS sniff,
  `Spec\TexSectionMarkers` `% wb-section:` comments,
  `SourceSectionMarkers::insertFromMarkdownHeadings`, and
  `SourceText\SourceTextBuilder` falling through tiers),
  `source-media.md` (the LLM-context media companions
  `File:<label> media <id>.<ext>`, `Spec\SourceMedia`/`Spec\SourcePageMedia`
  pure rules, `SourceText\MediaStore`, the
  `Special:SourceText/raw/item/<Qid>/media/[/<id>]` routes, the PDF media
  service client + `SourceText\PdfCompanionEnricher` outline/figures
  integration, `Spec\SourcePageBreaks` JATS `<pb>` page markers, and the
  open-licence gate `Spec\OpenLicence`/`SourceText\OpenLicenceCheck`),
  `pdf-chunked-extraction.md` (Ghostscript page batches
  + resumable state for large PDFs above Tika's 5-minute cap),
  `source-table-of-contents.md` (the Source `table of contents` string
  property, the collapsible `{{#source-toc:}}` Source-page section, and its
  use by the raw-text endpoint for large files), `search-title-suggestions.md` (CONTAINS title
  typeahead via `action=titlesuggest` for the header search and Portal
  home search box), `edit-metadata-action.md` ("Edit metadata"
  view action on every sitelinked page; File: Update metadata button retired),
  `copy-url-action.md` (page-level Copy URL view action next to View history),
  `dual-track-math-rendering.md` (KaTeX default
  / MathJax opt-in + KaTeX right-click menu), `cookie-consent.md` (vendored
  patched CookieConsent, CNIL Reject all + 180-day consent),
  `public-portal.md` (public home page, `Special:Browse` category browser,
  `wb_page_icon` page/category icon mechanism, anonymous Vector 2022
  Appearance/Page tools defaults; Forgejo issue #11), and
  `domain-migration.md` (rebrand to Libre Science at `librescience.org`,
  legacy `wikibase.ronzz.org` redirect, entity-URI namespace move), and
  `interactive-svg.md` (the `extensions/InteractiveSvg` parser-function
  extension replacing the pre-release `Template:Interactive SVG` gadget),
  and `page-move-item-merge.md` (a Main-namespace move over an existing page
  keeps the destination item, merges the source item's statements/terms/
  sitelinks into it and deletes the source item; the move-over deletion no
  longer orphan-deletes the target's item), and `extension-rename.md` (the
  EmbeddableContent extension renamed to LibreScienceTools; the transitional
  config and contract-action aliases were removed after the deploy), and
  `llm-context-mcp.md`
  (the shared `LlmContext` module and the `action=llmcontext` API for MCP
  agents), and `section-icon-toolbar-and-attribution-popup.md` (Codex-icon
  section toolbars + section LLM-context flyout + add-above; the
  `need attribution` licence marker and the viewer's attribution statement,
  copy button and proprietary-licence warning banner), and
  `core-action-icons.md` (icon-only core page-action/tools controls on
  Vector 2022 — Codex masks keyed on the stable core link ids, label-text
  hover tooltips, the Watch star untouched, the generated `icons.css`
  manifest, and the dormant Cite-this-page selector).

## Constraints and Invariants

- **No credentials in this repo** — server config, OCI identity, `.env`
  paths and bot passwords live in the private Nextcloud ops doc
  (`RonzzIT:LinuxServer2` on the gated wiki) or in
  `~/.config/mediawiki-mcp/ronzz-wikibase.json` (MCP bot credentials). Never
  copy them here.
- **Instance deployment details (paths, ports, accounts, uploads/media
  config) belong on the gated wiki** (`RonzzIT:Wikibase*`), not in this
  public repo — they were moved there 2026-08-20. Keep this repo's docs
  public-safe.
- The 127.0.0.1:8080 port belongs to **Nextcloud** (docker-proxy, since Aug
  14 2026); the wiki's internal nginx block is `127.0.0.1:8081`. Never put it
  back on 8080 — the WDQS updater would poll Nextcloud and crash.
- Decisions in `docs/decisions/` are already settled — do not relitigate;
  propose a new ADR instead.
- Document the *current* deployed state — update these files whenever a
  deploy or structural change lands (stale docs are worse than no docs).

## Input/Output Expectations

- **Input**: deployment reality (what is actually running on
  ronzz-linux-server-2), decisions, endpoint facts.
- **Output**: accurate markdown reference for humans and agents; nothing
  executable, nothing secret.

## Documentation Reference

- `docs/README.md` — public-safe pointer + official links + ADR pointers
- `docs/contribution-guide.md` — pointer to the on-wiki `Help:Contributing`
  family (see also `content-creation/AGENTS.md` for the live-wiki workflow)
- `docs/wikibase-cli.md` — pointer stub to the gated wiki
  (`RonzzIT:Wikibase/CLI`)
- `docs/decisions/` — ADR-style decisions
- `docs/AGENTS.md` — this file (module conventions)

## Domain-Specific Rules for Agents

- Keep instance facts (versions, endpoints, paths, service names) exact —
  they are copied into runbooks and troubleshooting.
- Mark gotchas prominently (port ownership, case-sensitive usernames,
  `$wgJobRunRate = 0;` + cron, render-job claims) — they are hard-won.
- When a docs change accompanies a code change, land them together (see
  Documentation Standards in the repo root AGENTS.md).
- If a documented behaviour diverges from reality, fix the doc *and* flag the
  discrepancy — do not silently pick one side.
