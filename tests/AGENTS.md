# AGENTS.md — tests Agent Instructions

## Summary

Test suites for ronzz-wikibase: pure-PHP PHPUnit unit tests (`tests/Unit/`)
with no MediaWiki runtime, and Python E2E suites (`tests/e2e/`) that curl the
live endpoints of a seeded instance (acceptance, XSS, issue-#7 page flows),
plus the Playwright browser UX suite for the query GUI (query.librescience.org).

## Purpose and Expected Behavior

- **`tests/Unit/`** — pure-PHP logic tests: renderers and the
  FragmentSanitizer (LibreScienceTools), manifest readers, citation
  converters/serializers (CitationFormatter, BibtexSerializer,
  RisSerializer, StatementToCslConverter, CitationMapReader), plus the
  `Fetch/` provider layer.
- **`tests/e2e/run_e2e.py`** — acceptance checks against a seeded instance:
  3 embed surfaces (quote/code/math), 5 citation styles, SPARQL
  (`--sparql-wait` retry, `--allow-sparql-fail` for the workflow_dispatch
  diagnostic, `--skip-sparql` on PRs where the deterministic SPARQL/prefix
  contract is gated by `run_query_gui_e2e.py`); and the **XSS
  suite** (`xss` subcommand) — injections must not survive rendering. It also
  asserts **field-contract parity**: every field an `action=*-fields` endpoint
  advertises must be an accepted param of that flow's write module
  (`action=paraminfo`), so the "advertised but silently dropped" drift cannot
  recur.
- **`tests/e2e/run_pages_e2e.py`** — issue-#7 page flows:
  `Special:AddPerson` / `AddSource` / `AddCollective` + the AddQuotation
  form; **self-cleaning** (removes what it creates). An automatic pre-run
  **sweep** deletes stale scratch pages/items (matching the known
  `Page-flow E2E` / `Manual E2E` / `Example Domain (E2E` / `PR42 verify` /
  `API-created page` prefixes with an embedded unix timestamp older than
  `--sweep-age-hours`, default 6 h) so a cancelled run cannot leak debris;
  `--sweep-only [--sweep-dry-run]` runs just that sweep. Cleanup failures now
  fail the suite (previously they only printed a warning); cleanup resolves
  one CSRF token and deletes pages/items in parallel (`delete_titles`).
  Optional CI-only flags: `--sparql-url`/`--prop-direct` (read-only WDQS
  readiness poll before the duplicate-guard submit) and `--wdqs-data-url`
  (explicitly load a freshly created entity's RDF into the dev Blazegraph so
  WDQS-dependent assertions do not wait on the 0.3.156 updater). The printable-
  version fixture (`flow_print_module`) also asserts the Userspace title
  wiring (`wbUserPageTitle` config, module load, `<title> by @PrintE2E`).
  The Main-namespace subpage runtime check is in the production browser E2E
  (the WBS dev stack builds `NamespaceInfo` before `Extensions.php`, so the
  dev flag cannot apply there); its config mirror is guarded by
  `tools/tests/test_instance_config.py`. The Nov 2026 batch adds read-only
  smart-mention `action=parse` checks, page-deletion orphan cleanup,
  exact-label collision warning + reuse (browser) and the API collision
  result + `collisionAction=duplicate`, and source-only AddQuotation
  author inheritance. The Dec 2026 `flow_move_over_item_merge` moves a Main
  page over an existing page via `Special:MovePage` delete-and-move and
  asserts the destination item survives with the source's statement migrated
  and the source item deleted.
- **`tests/e2e/run_animations_e2e.py`** — the Animations extension: creates a
  scratch `Animation:` page (its generic `ca-wb-editmetadata` action →
  `Special:UpdateAnimationInfo`), asserts the embed's sandbox/caption/viewport/
  native-width-cap, the frame document's isolation headers/CSP/revision pin,
  the `Animation:` page rendering the sandboxed frame (not the raw `<pre>`)
  with the copy-embed/download-source config, `action=raw`, the `*.js`
  library raw view and the error path; the `full=1` full-size centring (the
  embed stays native-size), the `download=1` centring (plain `action=raw` is
  untouched), the in-namespace move item sync (default label refreshed, a
  custom label conserved), the create-on-move when no item is sitelinked, and
  the cross-namespace move guard; **self-cleaning**.
- **`tests/e2e/run_interactivesvg_e2e.py`** — the InteractiveSvg extension:
  uploads an SVG fixture, creates a scratch page with a captioned
  `123px|left` `{{#interactive-svg:}}` embed and a default centred embed, and
  asserts the container/caption/action/credit-row markup, the ResourceLoader
  modules, the parser error paths, the max-width boundary and the raw SVG
  served via `Special:Redirect/file`; **self-cleaning**.
- **`tests/e2e/run_forum_e2e.py`** — DPLforum forum: `Forum:` namespace
  registration (NS 110/111) + a board's `<forum>` listing showing a created
  thread; **self-cleaning** (deletes its scratch board/thread pages).
- **`tests/e2e/run_lst_e2e.py`** — vendored LabeledSectionTransclusion:
  extension loaded (siteinfo); `<section begin/end>` markers render nothing
  on the source page; `{{#lst:}}` transcludes only the labelled span,
  `{{#lsth:}}` a heading section, `{{#lstx:}}` the span minus an excluded
  sub-section; `?action=raw&templates=expand` expands `#lst`; **self-cleaning**.
- **`tests/e2e/run_diagrams_e2e.py`** — vendored Diagrams: siteinfo loads the
  extension; the `<uml>`/`<graphviz>`/`<mscgen>` server-side tags render
  cached SVG files under `/images/diagrams/` (HTTP 200); `<mermaid>` emits
  its container + hidden source + the bundled `ext.diagrams.mermaid` module;
  a broken GraphViz source and a PlantUML `!include /etc/passwd` probe each
  render a graceful error span (the latter proves the SANDBOX security
  profile is active); XSS payloads do not survive rendering;
  **self-cleaning**. Needs the diagram renderers in the wiki container (apt
  `graphviz`/`mscgen` + the pinned PlantUML jar via
  `tools/install-plantuml.sh` — see `dev/README.md` step 0b / ci.yml).
- **`tests/e2e/run_geogebra_e2e.py`** — the GeoGebra extension: `ggb` is an
  allowed upload extension, a `.ggb` uploads as `application/geogebra` (the
  MIME hooks), `[[File:name.ggb|600px]]` renders the sandboxed player iframe
  (class + player URL + file/size params + `sandbox`/`allow`/`loading`), the
  `<geogebra>` parser tag renders raw commands (the `commands` param, no
  `file` param), the player origin serves the player page + the installed
  GeoGebra app (`GeoGebra/deployggb.js`), the wiki serves the `.ggb` with a
  CORS header for the player origin, and injections do not survive;
  **self-cleaning**. Needs the app bundle (`tools/install-geogebra.sh`) and
  the CORS step on the wiki (see ci.yml / `dev/README.md`). The browser render
  is verified by `tests/e2e/run_geogebra_ux_e2e.mjs` (Playwright,
  manual/production like the math UX suite).
- **`tests/e2e/run_section_actions_e2e.py`** — the classic-page section
  actions (LibreScienceTools): GETs the rendered `?action=appendsection` /
  `?action=deletesection` forms, parses their fields (CSRF token, timestamps,
  texts) and POSTs them back like a browser — asserting the append editor is
  core's built-in edit surface (form id `editform`, `wpTextbox1`, Summary,
  Save / Show preview / Show changes) with NO minor-edit checkbox; the
  page-end append preserves content; Show preview renders **only the typed
  section** (never the assembled article) while Show changes diffs the
  assembled page; "Add section below" (`wbsection`) inserts below the target
  section and shares the section-only preview contract; a blank Summary
  auto-infers the section-edit comment (`/* Heading */`); "Delete section"
  removes the whole section; the controls + Add section action also load on
  a non-content classic page (`Help:`); and the `{{#statement-row:}}` cache
  purge flow adds then removes a claim on a scratch classic page's sitelinked
  item and asserts the rendered row appears/disappears on the very next view
  (no manual purge; the page stays parser-cacheable); **self-cleaning**
  (pages + auto-created item).
- **`tests/e2e/run_movecategory_e2e.py`** — MoveCategory: checks the
  `Template:` namespace is checked by default on `Special:MoveCategory`,
  POSTs preview + confirm like a browser, waits for the job runner, and
  asserts the category page moved without a redirect, the member page keeps
  its sort key, the template category link is rewritten, and the batch status
  page lists the items; **self-cleaning**. Needs the `movecategory_*` schema
  installed (`maintenance/installSchema.php` in ci.yml).
- **`tests/e2e/run_search_e2e.py`** — `Special:Search`'s **Items** section
  (LibreScienceTools): creates a scratch item whose label does not start
  with the search term, searches a mid-label fragment, and asserts the item
  link + `wb-search-items` markup render (the entity-label gap core
  SearchMySQL cannot cover); **self-cleaning**.
- **`tests/e2e/run_codeblock_spaces_e2e.py`** — the CodeBlockSpaces
  extension: read-only (`action=parse` of inline `text=` payloads — no page,
  no login, safe against production) asserts that `<pre>`/`<code>` and
  SyntaxHighlight blocks carry plain spaces (no `&#160;`/`&nbsp;`) for
  `lang="text"`, `lang="vim"`, plain `<pre>`/`<code>` and the katex command,
  while prose keeps its French-space armoring (the fix is scoped to code).
  The reported clipboard flow is exercised end to end by
  `tests/e2e/run_codeblock_spaces_ux_e2e.mjs` (Playwright, manual/production
  like the wiki UX suite): it creates a scratch page with a
  `<syntaxhighlight lang="text" copy>` block, clicks the copy button and
  asserts the clipboard is byte-for-byte the command (no NBSP), then deletes
  the page.
- **`tests/e2e/run_pyodide_e2e.py`** — the Pyodide4MediaWiki extension:
  read-only (`action=parse` of inline `text=` payloads — no page, no login,
  safe against production) asserts the server-side contract the browser
  runner depends on — `siteinfo` loads the extension; a `class="pyodide"`
  SyntaxHighlight block is queued the `ext.pyodide4mediawiki.run` module and
  exports `wgPyodide4MediaWikiIndexUrl` (the local asset URL); a plain block
  loads nothing extra; and code text is HTML-escaped. The worker itself is
  exercised by `tests/e2e/run_pyodide_worker_test.mjs` (Node, no browser; CI
  integration job, needs the installed distribution): it serializes the real
  worker body and drives `init`/`run` messages — `plt.show()` and
  `Figure.show()` must produce a valid PNG data URL, close the figures, keep
  stderr clean, and leave the backend on `agg`; a plain cell still runs.
  The browser path is exercised by `tests/e2e/run_pyodide_ux_e2e.mjs`
  (Playwright; CI integration job against the dev stack, or
  manual/production with a real login): it creates a three-cell scratch page,
  runs them and asserts the second sees the first's variable (shared
  interpreter) and the third renders a matplotlib PNG in the output panel,
  then deletes the page.
- **`tests/e2e/run_wiki_ux_e2e.mjs`** — Playwright browser UX suite for the
  Sep-2026 UX batch B (manual/production, needs `--user` + `--password-file`
  for Special:Upload; the Nov 2026 batch adds the Special:Upload source
  toggle preview clearing): the File: page copy buttons write `[[File:xxx]]` /
  the media URL to the clipboard; the AddSource picker and the AddCollective
  class select are alphabetical (the latter with human labels); the
  Special:Upload file picker is gated on the File radio, an empty
  Author/License warns (cancellable), and "upload another" opens the upload
  in a new tab. It also covers the Vector 2022 page action (the **visible**
  `#ca-appendsection` Views item — not only the `#ca-more-appendsection`
  clone — and no Vector `#ca-addsection` `section=new` substitute), the
  explicit `{{anchor|…}}` section mention/URL, the `User:` subpage H1
  (`<leaf> by @<user>` + author link), and a read-only Main-namespace
  `{{SUBPAGENAME}}` probe (production — the WBS dev stack cannot apply the
  subpage flag before its `NamespaceInfo` snapshot). The 2026-12 batch adds
  the duplicate-name upload warning (the stock warning page appears
  immediately, no Review click) and the section **return** on cancel
  (core `[edit]`, "Add section below", page-level "Add section", delete
  cancel/success). It also covers the selection toolbar and `#wb-sel=`
  arrival highlight for a plain paragraph and a selection spanning inline
  `$…$` math (hidden KaTeX MathML must not enter the payload/index). Zero
  tolerance for page/console errors.
- **`tests/e2e/run_llm_context_e2e.py`** — LLM context URL: `action=raw`
  unchanged vs `action=raw&templates=expand` (templates + recursive
  `<ref>`/`{{#cite:}}` expansion, `<pre>`/`<nowiki>` untouched), rendered page
  carries `wbLLMContextUrl` + `wbLLMContextToolbar` + `ext.libreScienceTools.llmcontext`,
  Template: pages carry the same config, and an Item: page points at
  `Special:EntityData/<id>.json`; self-cleaning.
  **`run_llm_context_ux_e2e.mjs`** (Playwright) — Copy LLM context dropdown:
  menu labels, "Link only" URL, "Full text" fetched body, "Prompt snippet"
  Reference line; generalised to an Item: page (EntityData JSON) and an
  uploaded File: page (inline title toolbar).
- **Source section ranges (2026-12)**: `tests/Unit/Spec/SourceSectionMarkersTest.php`
  and `tests/Unit/Spec/SourceTextSuffixTest.php` cover the marker grammar,
  outline, section slicing and the `/page/`-`/section/` suffix parser;
  `run_source_raw_e2e.py` checks the `/section/` range and the new
  out-of-range error text.
- **Source LLM-context companion + Source-level raw route (2026-12)**:
  `tests/Unit/Spec/SourceCompanionTest.php` (the canonical companion title
  rule `File:<label> (LLM context).txt`, its sanitization/no-double-suffix
  cases, `isCompanionTitle`, and the File page prose carrying the provenance
  verbatim — never an inherited "OCR" claim) and
  `tests/Unit/Spec/SourceTextRouteTest.php` (`raw/item/<Qid>` vs
  `raw/File:…` plus the `/page/`-`/section/` suffix hand-off) are the pure
  unit layer; `run_source_raw_e2e.py`'s `companion_flow` uploads a scratch
  `File:<label> (LLM context).txt`, asserts the item route's full text,
  `/section/2`, `/page/2`, the 400 reasons, the unknown-item 404 and the
  Source: page's `wbLLMContextUrl` + page/section maxima (self-cleaning).
  The internal-companion login gate is not E2E-covered (the marker is a
  filesystem write only a maintenance run can produce).
- **Source text conversion pipeline (2026-12)**: the pure layer is
  `tests/Unit/Spec/SourceTextFormatTest.php` (tier classification of every
  extension, case/multi-dot names, `choose()` preferring the best tier then
  document order), `tests/Unit/Spec/PandocCommandTest.php` (the exact pandoc
  argv array, the extension → input-format map, the JATS root sniff —
  declaration/doctype/comments/BOM tolerated, PreTeXt and unknown roots
  refused — and the `--version` banner parsing),
  `tests/Unit/Spec/TexSectionMarkersTest.php` (`% wb-section:` comments
  before every sectioning level, `\label` anchor on the same or the next
  non-empty line, markup-stripped titles with math kept, idempotency) and
  the `insertFromMarkdownHeadings` cases and the TeX line-comment marker
  cases in `tests/Unit/Spec/SourceSectionMarkersTest.php` (sequential
  markers, fenced code blocks skipped, already-marked text untouched, slug
  fallback; TeX `% wb-section:` markers parsed, outlined and sliced, a
  round trip through `TexSectionMarkers::injectComments`, both forms mixed,
  a mid-line `% wb-section:` not a marker);
  `tests/Unit/LibreScienceToolsConfigTest.php` covers the
  `pandocBinary`/`pandocTimeout` defaults and overrides. No pandoc binary is
  needed in CI — the process glue (`SourceText\PandocConverter`,
  `SourceText\SourceTextBuilder`) is not unit-tested; `php -l` plus a
  standalone smoke script on the host cover it, and the real conversion was
  smoked against pandoc 3.1.3 (HTML → Markdown + markers).
- **Bounded PDF extraction (2026-12)**: the pure layer is
  `tests/Unit/Pdf/ExtractionBudgetTest.php` (remaining/expiry, 30 s split
  window, timeout clamping), `tests/Unit/Pdf/PdfChunkStateTest.php`
  (chunk-cache filename + glob), `tests/Unit/Pdf/PdfPageSplitterTest.php`
  (`qpdfSplitArgs`/`gsSplitArgs` argv, qpdf fallback to Ghostscript), and
  `tests/Unit/Pdf/TikaClientTest.php` (preset `/tika/preset/no-ocr/html`
  route, `presetEndpoint` validation, `hasTextLayer` threshold, remembered
  no-OCR failure → OCR-auto fallback, per-request timeout clamp). Config
  defaults (`pdfSplitTool`, `pdfExtractMaxPages`) are covered in
  `tests/Unit/LibreScienceToolsConfigTest.php`. No Tika, Ghostscript or qpdf
  binary is needed in CI — all argv/transport logic is injected.
- **Source LLM-context media + open-licence gate (2026-12)**:
  `tests/Unit/Spec/OpenLicenceTest.php` (the label/resolved-id rule + the
  companion gate truth table), `tests/Unit/Spec/SourceMediaTest.php`
  (deterministic titles, id validation, caption→id, auto ids, unique ids,
  content types, manifest page-text round trip + JSON keys),
  `tests/Unit/Spec/SourcePageMediaTest.php` (outline markers at page-block
  starts, token insertion with/without the caption found, unknown-page
  append, idempotency), `tests/Unit/Spec/SourcePageBreaksTest.php`
  (JATS/TEI `<pb>` → placeholders → canonical page markers, round trip
  through `PageDelimitedMarkdown`), the media-route cases in
  `tests/Unit/Spec/SourceTextRouteTest.php`, the bounded `/v1/extract`
  page-window helper in `tests/Unit/SourceText/PdfMediaClientTest.php`
  (`pageRange`), and the PDF-media +
  open-licence config cases in `tests/Unit/LibreScienceToolsConfigTest.php`
  (`pdfMediaPageWindow` 20, `pdfMediaRequestTimeout` 120 s).
  The HTTP client (`SourceText\PdfMediaClient`), `MediaStore`,
  `OpenLicenceCheck` and `PdfCompanionEnricher` are MediaWiki/service-bound
  and not unit-tested (CI has no media service); `php -l` + the host smoke
  script cover the pure classes.
- **`tests/e2e/run_copyurl_ux_e2e.mjs`** (Playwright, CI) — the page-level
  Copy URL view action sits immediately left of View history, targets the
  canonical page URL and copies it on click (scratch content page + Item:
  page; self-cleaning).
- **`tests/e2e/run_findreplace_ux_e2e.mjs`** (Playwright, CI) —
  Special:FindReplace: search results render with the `ext.findreplace`
  module loaded, select all / deselect all flip every occurrence checkbox,
  replacing only the checked occurrences applies immediately and shows the
  "Done." banner as a Codex success box, and a small multi-page (scope=all)
  replacement also applies synchronously (self-cleaning scratch pages).
- **`tests/e2e/run_cookie_consent_e2e.py`** — CookieConsent server contract
  (extension loaded, `ext.CookieConsent` + footer link, only `preference`
  category, no consent cookie before choice). **`run_cookie_consent_ux_e2e.mjs`**
  (Playwright) — Accept all / Reject all equal-format first-level dialog,
  180-day `given`/`denied` cookies, footer manage link reopens the detailed
  dialog, preference toggles write no cookie before consent and persist after.
  `cookie_consent_ux_helpers.mjs` dismisses the notice in unrelated Playwright
  suites.
- **`tests/e2e/run_math_ux_e2e.mjs`** — dual-track browser UX: default KaTeX
  rendering (`$…$`/`$$…$$`/`\ce{}`/code skip), KaTeX right-click Show/Copy TeX
  menu, Appearance Math renderer toggle to MathJax, and a `\label` page's
  MathJax fallback (MathJax 4, v4 `\overline`, assistive MathML, multiline,
  tags, label resolution). `run_math_e2e.py` covers the server contract
  (default contentmath module, `?wbmath=mathjax`, fallback, no renderer on
  no-math pages).
- **`tests/e2e/run_addmath_ux_e2e.mjs`** — Playwright browser UX suite for the
  shared content-form live preview (manual/production; the Add pages are
  public and the preview is client-side): the KaTeX delimiter auto-strip /
  error message / wikitext notes, and the **attributed-to / source** line on
  AddMath, AddQuotation and AddCodeSnippet (the labels resolve through
  `action=wbgetentities`). Zero tolerance for page/console errors.
- **`tests/e2e/run_query_gui_e2e.py`** — HTTP-level acceptance for the
  query.librescience.org frontend stack (read-only): bare `wd:`/`wdt:` prefixes
  (the store's `prefixes.conf`) and explicit `PREFIX` clauses both return
  the instance's entity URIs; the `/sparql` read-only guard (`?update=` /
  `application/sparql-update` → 403, production proxy only);
  `wbsearchentities` CORS `*` for the GUI origin (the autocomplete API
  contract); the GUI's runtime config merge (`custom-config.json` values);
  the public `SPARQL examples` page parses anonymously (the Examples
  dialog); the Query Builder at `/querybuilder/`. Checks self-skip when the
  endpoint they need wasn't provided — production runs everything, CI runs
  the SPARQL + API parts against the dev stack.
- **`tests/e2e/run_query_gui_ux_e2e.mjs`** — Playwright browser UX suite for
  the query GUI (read-only, never writes): ctrl+space entity/property
  autocomplete (the regression test for the entity-autocomplete patch
  `dev/query-gui/patches/0002-entity-autocomplete.patch`), keyword/variable
  hints, run-a-query with result links carrying the instance's entity URIs,
  the Examples dialog and the Query Builder navbar link, zero page/console
  errors. **Run it whenever the query frontends are touched** (patch,
  `custom-config.json`, `query-builder.env.production`, the
  `frontends-deploy.yml` workflow): it is the frontends-deploy post-deploy
  gate (red = rollback from `/var/backups/wdqs-frontends`), and it runs
  against any base URL, so it can also smoke a local GUI build before
  pushing. Needs `playwright` installed where the script runs (npm scratch
  dir on CI, `~/node_modules` locally).
- **`tests/e2e/ci-suites.json`**, **`tests/e2e/ci/*.sh`** — the CI suite
  catalogue (ordered `{key, name, run}` entries, one per integration-job E2E
  suite) consumed by `tools/ci_e2e_runner.py`; the two multi-line bash suites
  (acceptance, PDF extraction queue) live as scripts under `tests/e2e/ci/`.
  Add a new E2E suite here (not as a new workflow step) and mirror its key in
  the workflow's `only` choices (`tools/tests/test_ci_e2e_runner.py` fails on
  drift).
- **`tests/e2e/quarantine.json`** — known non-fixture flaky suites
  (`{issue, reason, expires}`); read by the runner (unexpired entry → the
  failing suite is reported `QUARANTINED FAIL` instead of failing the job) and
  validated by `tools/ci_e2e_runner.py --validate` (expired entry fails the
  unit job). Keep it empty when possible.
- **`run_pages_e2e.py` waits/label resolution** — resolve labels via the
  house `action=entitysearch` (items), resolve freshly created items through
  the page sitelink (`item_for_page`/pageprops), and poll eventual state
  through `wait_until()` (quick early polls → backoff → named timeout). Never
  add fixed `N x 1 s` loops; a timeout is a test bug or a real lag to narrow.
- The `integration` CI job runs the full E2E stack on 16 GB runners — see
  root AGENTS.md for the recommended edit → unit → push → CI loop.

## Constraints and Invariants

- **Python standard library only** in the E2E suites (urllib, json, argparse)
  — no pip dependencies. The one exception is the Playwright browser UX
  suite (`run_query_gui_ux_e2e.mjs`): browser behavior (ctrl+space
  autocomplete, click-to-run rendering) cannot be exercised with curl, so it
  uses the `playwright` npm package — pinned in the CI workflows that run it.
- **Playwright browser UX suites — local setup**: the `.mjs` suites use
  `playwright` **1.55.0** (the CI pin, `frontends-deploy.yml`). Playwright
  pins each release to an exact browser build, so install it once per machine
  with `npx playwright install chromium` (for 1.55.0 that is `chromium-1187` +
  `chromium_headless_shell-1187`; the shared `~/.cache/ms-playwright` also
  holds other revisions from other projects, which is why a bare launch can
  fail with "Executable doesn't exist … revision N"). ⚠️ Run the installer
  under a **supported Node (18/20/22)** — on an unsupported Node (e.g. 26)
  Playwright 1.55.0's streaming unzip **hangs after the download** (writes the
  first zip entry, then stalls); pointing `CHROME_PATH` at another revision's
  binary is a workaround, not a fix. Re-run the install if the pinned version
  ever changes.
- **Test via the public API wherever possible** — curl the live endpoints
  (`api.php`, embed surfaces, citation API, SPARQL). Mock external services
  (fetch providers) only at system boundaries.
- **Do not test directly via backend API alone** — verify the user-facing
  surfaces (embed pages, `Special:` pages, rendered output).
- **The XSS suite is mandatory for LibreScienceTools** — injections must not
  survive rendering on any embed surface.
- E2E suites run against a seeded instance and need IDs (dogfood entities,
  `instance of`, quotation class) — fed from `seed/generated/ids.json` in CI.

## Input/Output Expectations

- **Input**: PHPUnit config (`phpunit.xml.dist`), seeded instance URLs +
  entity IDs, bot credentials for write flows (page-flow E2E is
  self-cleaning).
- **Output**: pass/fail per suite; console errors in browser contexts
  indicate real bugs — fix them even if tests pass.

## Documentation Reference

- `tests/e2e/run_e2e.py` / `run_pages_e2e.py` / `run_forum_e2e.py` /
  `run_diagrams_e2e.py` — usage/help in the scripts
- `dev/README.md` — full E2E command lines against the local stack
- `.github/workflows/ci.yml` — `unit` job (PHPUnit + seed unittest +
  `--dry-run`) and `integration` job (full E2E stack)
- `composer.json` — dev-only PHPUnit 10 + Wikibase data-model deps
  (`Tests\` autoload-dev)

## Domain-Specific Rules for Agents

- **Every bug fix must include a test that would have caught the regression**
  (precedent: the `Special:Embed` 500 and special-page-visibility fixes
  shipped with regression E2E).
- Run unit tests locally only when they stay fast (<30 s); delegate the full
  stack to CI (`gh workflow run ci.yml`) on tight machines.
- When changing a `tests/Unit/` test, keep it pure-PHP — no MediaWiki runtime
  (Dockerfile.test image provides PHP + composer deps only).
- Keep the E2E suites stdlib-only and self-cleaning; never point them at
  production with write credentials unless the flow cleans up after itself.
