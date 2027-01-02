# AGENTS.md — tools Agent Instructions

## Summary

Developer tooling for ronzz-wikibase: the language-manifest generator
(Pygments-derived language items), the live fetch-layer smoke test, the
`owui-writer/` deploy kit (Open WebUI wiki writer — MCP endpoint + least-privilege
bot), and the syntaxhighlight `copy` standardizer/auditor, and the pre-deploy snapshot
helper. Small helpers that
feed the D1 manifests, prove the integration layer end-to-end, wire the wiki
into the LLM writing studio, or keep the wiki content conformant.

`tools/usertools/` collects personal, local-only helpers — not part of the CI
surface: the LibreTexts → wikitext draft converter, an Inkscape SVG-text
fixer, and the DoITPoMS animation porter (Content ships its tests, so `unit`
does cover it).

## Purpose and Expected Behavior

- **`tools/ci_scope.py`** — classifies a PR's changed files for the GitHub
  Actions change-scope gate (`docs` / `unit-only` / `runtime`; unknown paths
  default to `runtime`) and emits `unit=` / `integration=` booleans for
  `$GITHUB_OUTPUT`. `--delta FILE` (the `previous-head...HEAD` diff of a PR
  synchronize whose previous head was green) adds the incremental-delta
  shortcut: a docs-only/unit-only delta drops `integration`
  (`incremental=true`, `delta_scope=…`) while `unit` keeps the PR's own
  scope. Used by both CI jobs' "Detect change scope" step; unit tests in
  `tools/tests/test_ci_scope.py`. See root AGENTS.md CI section.
- **`tools/ci_retry.py`** — transient-infrastructure retry helper for CI
  setup commands: streams the command's output; retries up to `--attempts`
  (default 3) with exponential backoff (`--delay`, default 5 s) **only** for
  failures matching a curated transient-infra signature (DNS, connection
  timeout/reset, TLS handshake, 429/5xx, apt/apk/composer/npm/git fetch
  failures); deterministic failures fail on attempt 1. `--retry-all` retries
  any failure of a pure idempotent fetch step. A pass on retry emits
  `::warning title=CI RETRY::` + a `$GITHUB_STEP_SUMMARY` line; exhausted
  attempts emit `::error title=CI RETRY::`. Used by `ci.yml` around the
  network-bearing setup steps only (never tests/seed/fixtures); unit tests in
  `tools/tests/test_ci_retry.py` (including the ci.yml wiring drift check).
  See root AGENTS.md CI section.
- **`tools/ci_e2e_runner.py`** — the catalogue-driven E2E runner for the CI
  integration job: reads `tests/e2e/ci-suites.json` (ordered suite keys,
  names, shell commands) and runs each suite in order with an in-job single
  retry (`FLAKY` warning on a retry pass; deterministic failures — exit 2 or
  the HTTP fixture-miss markers — are never retried), the
  `tests/e2e/quarantine.json` register (unexpired entry → `QUARANTINED FAIL`
  warning; expired entry → validation error), and the dispatch-only
  `only=<key>` filter (unknown key exits 2; partial runs warn in the
  summary). `--validate` checks the catalogue/quarantine consistency and
  expiries (run in the unit job). Unit tests:
  `tools/tests/test_ci_e2e_runner.py` (includes the ci.yml `only` choices ↔
  catalogue drift check). See root AGENTS.md CI section.
- **`tools/build_icon_masks.py`** — generates
  `extensions/LibreScienceTools/resources/icons.css` (Codex icon-mask classes
  + `--wb-icon-*` custom properties) from the vendored
  `resources/codex-icons/images/*.svg` files according to the `ICONS`
  manifest (class suffix, SVG stem, optional RTL SVG stem, flip-in-RTL flag).
  `--check` verifies the committed stylesheet is current (CI runs it in the
  unit job; `tools/tests/test_build_icon_masks.py` locks the parity).
- **`tools/generate_language_manifest.py`** — dumps the installed Pygments
  lexers (`pygmentize -L lexers`), keeps a curated default subset of
  well-known languages, and writes the human-review manifest
  `extensions/LibreScienceTools/manifests/languages.csv`, which the seed (D2)
  later imports as language *items* (each `instance of` the `programming
  language` class). The renderer's canonical contract is the Pygments lexer
  name; unknown languages fall back to the `text` lexer at render time.
  - `--dry-run` prints the draft; plain run writes the CSV; `--all` dumps
    every installed lexer (583 on Pygments 2.17); `--include` / `--exclude`
    fine-tune the default set.
- **`tools/fetch-smoke.php`** — live smoke test for the fetch layer
  (issue #9): exercises the real `CurlHttpClient` + `ProviderClient` against
  the public endpoints (Wikidata hub + dblp, OpenAlex, Crossref, Open
  Library, ORCID). The unit suite stays mocked; this is the end-to-end proof.
  Run from the repo root in the test image:
  `docker run --rm --user "$(id -u):$(id -g)" -e HOME=/tmp -v "$PWD":/app -w /app ronzz-wikibase-test php tools/fetch-smoke.php`.
  Makes a handful of polite requests (one run, then stop).
- **`tools/owui-writer/`** — deploy kit for the Open WebUI wiki writer: runs the
  ProfessionalWiki mediawiki-mcp-server as a compose sibling (`mediawiki-mcp-writer`,
  MCP Streamable HTTP at `/mcp`) so Open WebUI can edit wiki pages through a
  least-privilege bot password (`RonzzWikiCowriterAI@Writer`). See
  [`owui-writer/README.md`](owui-writer/README.md) + ADR
  `docs/decisions/owui-wiki-writer.md`. Contains templates only — **no credentials**.
- **`tools/install-geogebra.sh`** — installs the pinned GeoGebra Math Apps
  Bundle for the GeoGebra extension (the `.ggb` applet), idempotently:
  downloads the sha256-checked official bundle and extracts `deployggb.js` +
  `HTML5/5.0/web3d/` + `HTML5/5.0/css/` into the player directory (`--dest`,
  default the repo's `extensions/GeoGebra/resources/player`). The `css/`
  sibling carries the applet's stylesheets — without it the applet never
  renders (blank iframe, 2026-09-24); the idempotency check requires the css
  marker, so an old web3d-only install self-heals on the next run. The app is
  non-commercial-licensed and never committed (see
  `extensions/GeoGebra/ASSETS.md`) — same pattern as `install-mathjax.sh` /
  `install-plantuml.sh`. Run it on the host of a dev/CI checkout before the
  stack boots, and on the server (`--dest /var/www/ggb`) after the extension
  rsync.
- **`tools/install-pyodide.sh`** — installs the pinned Pyodide distribution
  for the Pyodide4MediaWiki extension, idempotently: downloads the
  sha256-checked Pyodide **core** release tarball, then resolves the
  **transitive dependency closure** of the requested packages (`--packages`,
  default `numpy matplotlib pandas scipy sympy`) from the distribution's own
  `pyodide-lock.json` and fetches each wheel from the pinned release mirror,
  verifying every sha256 against the lock. Installs into the checkout's
  `extensions/Pyodide4MediaWiki/resources/pyodide` (or `--dest DIR` on the
  server, after the extension rsync) — the assets are gitignored and served
  from the wiki's own origin (never a runtime CDN; same pattern as
  `install-mathjax.sh` / `install-geogebra.sh`). Requires `curl` and `python3`
  (stdlib only; the core tarball is extracted with python3's built-in
  bz2/tarfile, so no `tar`/`bzip2` binary is needed). Bump the pinned version
  + core sha256 together when updating Pyodide.
- **`tools/backup.sh`** — consistent pre-deploy snapshot of a deployed wiki
  directory: rsyncs SOURCE into a temporary staging directory, then tars the
  staging copy (`<name>-<UTC timestamp>.tgz` under `/tmp`, or `--out DIR`),
  verifies the archive and prints `SNAPSHOT=<path>`. The tar reads the stable
  copy, so a deploy rsync running in parallel can no longer produce a partial
  archive (the 2027-01-02 race). `--exclude PATTERN` (repeatable) leaves a
  subtree out. Run it BEFORE the deploy rsync and delete the tarball once the
  deployment is verified; the routine whole-server backup stays the OCI
  boot-volume policy. Requires `rsync` and `tar`.
- **`tools/add-copy-to-syntaxhighlight.py`** — enforces the wiki content
  standard that every *block-mode* `<syntaxhighlight lang="...">` carries the
  `copy` attribute (copy button; `Help:Contributing/code` house rule). `inline`
  blocks and literal tag examples are left untouched. Modes: `--audit` (default;
  exit 0 = conform, 1 = violations — CI-usable), `--dry-run` (per-page unified
  diffs), `--apply` (bot edits, summary "Standardize: add copy button to block
  code snippets"). Logs in with the mediawiki MCP bot credentials from
  `~/.config/mediawiki-mcp/ronzz-wikibase.json` (or `--user`/`--password`) —
  never committed, never echoed. Used for the 2026-08-23 migration (179 tags,
  12 pages). Python stdlib only.
- **`tools/wiki_client.py`** — reusable `WikibaseApi` wrapper for scripts/agents:
  `WikiClient.from_mcp_config()` loads the mediawiki MCP config
  (`~/.config/mediawiki-mcp/ronzz-wikibase.json`), and `user_rights()`,
  `get_html()`, `post_form()` cover the calls ad-hoc scripts keep re-deriving.
  It documents the 2026-12 findings: **bot passwords are API-only** (a bot
  cannot open a web Special page — `action=login` sets `wikibase_BPsession`,
  not the web `wikibase_session`), and a bot password can only use rights in
  its **grants** (this MW build ignores `extension.json` `Grants`; set
  `$wgGrantPermissions` in `LocalSettings`/`dev/config/Extensions.php`).
  Unit tests: `python3 -m unittest discover -s tools/tests`.
- **`tools/category_audit.py`** — read-only category-hierarchy audit for the
  public `Special:Browse` cleanup (issue #11): lists every category with its
  parents, member namespace counts and flags (`root`, `hidden`,
  `missing-page`, `empty`, `cycle`, `multiple-parents`, `gated-member`,
  `missing-parent`), in markdown/json/csv. Run on the server host over the
  loopback API (`--api-url http://127.0.0.1:8081/api.php`). Unit tests:
  `python3 -m unittest discover -s tools/tests`.
- **`tools/nginx_flood_report.py`** — fingerprints a bot flood from the wiki's
  timed nginx access log: status breakdown, distinct client IPs and the most
  frequent request signatures (query arguments, digits collapsed, values
  shortened). A signature that takes a large share of the window is the
  candidate for an nginx `map` block or a Cloudflare WAF rule — the
  2026-12-29 `returnto`/`Special:Badtitle` flood turned into its `BeforeInitialize`
  guard this way. Run on the server host: `python3 tools/nginx_flood_report.py
  --minutes 10 --top 10` (`--log` defaults to
  `/var/log/nginx/wikibase.access.log`). Unit tests:
  `python3 -m unittest discover -s tools/tests`.
- **`tools/migrate_hidden_blocks.py`** — migrates the legacy
  `'''Proof''':` / `'''Solution''':` / `'''Example''':` labels (colon inside
  or outside the bold) to `{{Hidden proof}}` / `{{Hidden solution}}` /
  `{{Hidden example}}` … `{{End hidden}}` blocks. The body ends at the next
  heading, next legacy label, an existing Hidden directive, the matching
  `</blockquote>` (when the label sits inside one), or EOF; labels inside
  verbatim markup (`<nowiki>`, `<syntaxhighlight>`, `<pre>`, `<math>`, HTML
  comments) or an existing Hidden block are skipped. Descriptive variants
  (`'''Proof by induction''':`, `'''Example (homogeneous):'''`) are reported
  but not rewritten — a human decides whether the descriptor belongs inside
  the block. Modes: `--audit` (default; exit 1 = pending changes,
  CI-usable), `--dry-run` (per-page diffs + the descriptive-label list),
  `--apply` (bot edits, `baserevid`-guarded, summary "Migrate: wrap
  Proof/Solution/Example blocks in Hidden templates"). Credentials from the
  mediawiki MCP config (or `--user`/`--password`/`--password-file`) — never
  committed, never echoed. Used for the 2026-10-18 migration (30 blocks, 15
  pages). Python stdlib only. Unit tests:
  `python3 -m unittest discover -s tools/tests`.
- **`tools/backfill_image_items.py`** — one-off backfill for the
  image-facts-semantics batch: every existing Add\* image file gets its
  sitelinked `image`-class item + the File-page `== License ==` /
  `== Attribution ==` blocks (the flows now create these on new uploads).
  Finds the files via WDQS (items whose `image` statement references a
  `File:` URL), skips files that already have an image item, collects the
  facts (license / image author / additional license information + the
  Source line from the file page) from the referencing consumer entity, then
  creates the item + sitelink + attribution. **Dry-run by default**
  (`--apply` writes); the consumer's old statements are KEPT (copy, not
  move — an AddSoftware `license` mixes the software's own license with the
  old logo license and cannot be split safely). Python stdlib only.
- **`tools/backfill_classic_pages.py`** — heals items the Add\* flow created
  WITHOUT their classic page + sitelink (the Q1232 bug: a harvested title
  carrying HTML markup made the page title invalid, so afterCreate silently
  skipped the page). For each given item: skip when already sitelinked;
  sanitize the en label (the `LabelSanitizer` contract — strip markup,
  reject title-forbidden chars); look the instance-of class up in the
  required `--ns-map` (class id → `{"ns": "Source", "template":
  "ScholarlyArticle"}`); `wbsetsitelink` FIRST, then create the page
  (`{{Template}}` + the description as the `== Overview ==` lead) in a
  separate request so the `wikibase_item` page property is set immediately
  (the extension's marker/finalize round-trip is a same-request cache
  workaround, not needed here). **Dry-run by default** (`--apply` writes);
  `--verify` re-checks the sitelink + page + wikibase_item afterwards.
  Python stdlib only (reuses `seed/wikibase_api.py`).
- **`tools/backfill_page_items.py`** — the reverse of
  `backfill_classic_pages.py`: heals Main-namespace pages that predate the
  `Flow/PageItemCreator` hook (a page written directly by an editor had no
  item — the "gaps on prod"). Lists the Main-namespace non-redirect pages
  not sitelinked to an item, always drops namespace-collision ghosts (a page
  created before its namespace existed keeps an `Ns:Sub` title in ns-0 that
  MediaWiki now resolves into the namespace — unreachable, never content),
  then applies a `--exclude` regex for housekeeping/pseudo pages (default:
  `Main Page`, `Sandbox*`, `SPARQL examples`, the `/en|/fr|/eo` static
  translation copies and the `tests/e2e/*` scratch pages). Applies the hook's
  reuse-or-create rule (an existing same-label item is sitelinked, never
  duplicated), and creates the item (label = the page title, content
  language) + sitelink otherwise. **Dry-run by default** (`--apply` writes);
  `--verify` re-checks the sitelinks. **Review the dry-run list before
  applying.** Python stdlib only (reuses `seed/wikibase_api.py`). Unit tests:
  `python3 -m unittest discover -s tools/tests`.
- **`tools/wiki_pages.py`** — two-way sync for the production wiki-page
  customisations tracked in `wiki_pages/` (`MediaWiki:Common.css`, the
  `MediaWiki:` interface overrides, the custom `Template:` pages). Commands:
  `status` / `verify` (read-only drift checks, anonymous), `pull` (wiki →
  repo files + state), `push` (repo → wiki, `baserevid`-guarded),
  `resolve --accept-prod|--accept-repo` (explicit conflict resolution), and
  `discover` (list namespace pages as a manifest). `pull` **auto-discovers**
  new `MediaWiki:`/`Template:` pages (default on; `--no-discover` opts out):
  it merges missing titles into `manifest.json` (never drops or reorders an
  existing entry, so manual `model` overrides survive), then pulls them in
  the same run — a new template is tracked without a manifest edit. The
  state machine never auto-deletes and refuses the whole operation when both
  sides changed since the last synchronized state (exit 3 + a conflict
  report). Only titles in `wiki_pages/manifest.json` are writable. Push/resolve use
  `WIKI_SYNC_BOT_USER` / `WIKI_SYNC_BOT_PASS` (or `--user`/`--password-file`);
  credentials are never printed. The automated schedule/commit workflow is
  `.github/workflows/wiki-pages.yml`; see
  `docs/decisions/wiki-pages-parity.md`. Unit tests:
  `python3 -m unittest discover -s tools/tests`.
- **`tools/wiki_content_mirror.py`** — one-way wiki → repo snapshot tool for
  the public **content** namespaces: Main, File (page text), MediaWiki,
  Template, Help, Category, Forum, Module, Cheatsheet, HowItWorks, FOSS,
  Person, Source, Collective, Software, Dataset, Animation, GeoGebra, Agent.
  The **snapshot itself lives in the separate public repo
  `Ron-RONZZ-org/ronzzwikibase-public-mirror`**; this repo keeps the tool and
  its unit tests, and that repo's `.github/workflows/mirror.yml` clones this
  one and runs the tool with `--dir . --state state.json --prune` every 15
  minutes (auto-commit `[skip ci]`). `--dir` is required, so a local run can
  never accidentally write into this checkout. It never writes to the wiki;
  the wiki stays the source of truth. Each run lists the namespace titles,
  fetches the current `revid`s, and downloads content **only for pages whose
  revid/path changed** (`--full` refetches everything);
  `<dir>/state.json` records `{path, revid, sha256, synced_at}`. Deletions
  are reported as orphans and removed with `--prune` (git history keeps the
  old revision); a mass prune over 10% is refused without `--force-prune`.
  Paths are `<dir>/<Namespace>/<Title>.wiki` (main namespace → `Main/`,
  subpages → directories, illegal characters replaced, case-insensitive path
  collisions abort). **Gated `RonzzIT:` / `RonzzInt:` namespaces are refused**
  — the mirror repo is public and those are mirrored by `ronzz-it-runbooks`.
  Two sibling layers complete the snapshot (both can be skipped with
  `--no-entities` / `--no-media`): the Wikibase entities and the media
  binaries. Python stdlib only. Unit tests:
  `python3 -m unittest discover -s tools/tests`.
- **`tools/wiki_mirror_entities.py`** — the **entity layer** of the public
  content mirror: every Wikibase item and property as JSON
  (`<dir>/entities/<Q-id>.json` + `entities/index.json`). It exists because
  the semantic namespaces (Person:/Source:/Collective:/FOSS:) are thin classic
  pages — the substance (ORCID, DOI, licence) lives in the entity statements,
  so a text-only mirror is structurally incomplete. Sync model: the entity
  ids come from the `Item:`/`Property:` listings, every run fetches only the
  current revision (`props=info`) and downloads the full entity **only for
  the entities whose revision changed**; the index is rebuilt from the
  mirrored files so it cannot drift. Python stdlib only. Unit tests:
  `python3 -m unittest discover -s tools/tests`.
- **`tools/wiki_mirror_media.py`** — the **media layer** of the public content
  mirror: the binaries behind `[[File:…]]`. The mirror repository is
  **public**, so the module is a licence gate: a file is copied only when its
  licence allows redistribution. The licence is not on the file page but on
  the file's Wikibase item (`P34` license; `P86` rights basis, `P61` author
  name, `P6` attributed to, `P28` source, `P7` source URL). Accepted:
  CC BY, CC BY-SA, CC0, public domain, GPL. Refused: non-commercial, no-
  derivatives, "all rights reserved", proprietary and **no licence recorded**
  — those files stay on the live wiki and are mirrored by the private
  `ronzz-it-runbooks` repository. No size cap. `<dir>/media/index.json`
  records every file with its licence and attribution, so a consumer can tell
  mirrored files from link-only ones. Sync model: the file list carries the
  sha1, and a file is downloaded only when its sha1 changed. Python stdlib
  only. Unit tests: `python3 -m unittest discover -s tools/tests`.
- **`tools/usertools/libretexts2wikitext.py`** — converts a LibreTexts page into a
  `.wiki` draft for this wiki. LibreTexts runs MindTouch, not MediaWiki (no
  `action=raw`; the `@api/deki` REST API is token-gated), so it fetches the
  rendered HTML, extracts the `mt-content-container` section, runs
  `pandoc -f html -t mediawiki`, normalises LaTeX to the SimpleMathJax
  contract (inline `$…$`, display `$$…$$` each delimiter on its own line;
  `equation*`/`align*`/… collapse to `aligned`/`gathered`/…; alignment tabs
  around a relation are dropped — `x & = & y` → `x = y` — and per-line
  leading blanks are stripped so a block never hits MediaWiki's `<pre>`
  marker), expands the page's own `\newcommand` macros inline,
  and strips non-portable LibreTexts numbering/cross-reference macros
  (`\PageIndex`, `\ref`, `\label`, …). Images become `[[File:…]]` plus an
  upload manifest; provenance + the source attribution are prepended.
  **Verify the source licence before republishing.** Usage:
  `python3 tools/usertools/libretexts2wikitext.py <url> -o draft.wiki`. Requires the
  external **`pandoc`** binary (3.x) on PATH — the only tool here with a
  non-stdlib runtime dependency; its unit tests are pandoc-free. Unit tests:
  `python3 -m unittest discover -s tools/tests`.
- **`tools/usertools/svg_compatibility_preprocessing.py`** — makes downloaded SVG multi-line
  text editable in Inkscape. Generated SVGs (browsers, graph tools,
  Illustrator/draw.io exports) position each visual line with an absolute
  `x`/`y` on a bare `<tspan>` and no role, so Inkscape reads the `<text>` as a
  single line and pressing Enter inserts the next line overlapping the previous
  one. The script adds `sodipodi:role="line"` to every positioned `<tspan>`
  (converting single-value `dy` shifts to absolute `y`; per-glyph `dy` lists
  and inline styling are left untouched), declares the `sodipodi` namespace,
  seeds `x`/`y` onto the `<text>`, and sets `xml:space="preserve"`. To make the
  text edit like native Inkscape text it also strips the pretty-printed
  whitespace *between* `<tspan>` lines (leftover newlines/indentation become
  phantom, undeletable spaces while editing), moves presentation attributes
  (`font-size`, `fill`, …) into `style=""`, and assigns `id`s — rendering is
  unchanged. Takes local paths (in place, batch, `-o`) or `http(s)` URLs:
  a URL is downloaded into a temp dir (`--outdir`), normalised, and an
  interactive menu then opens it in Inkscape (`--inkscape`), renames/moves it,
  or exits. Stdlib only (`xml.etree`, `urllib`); the `inkscape` binary is
  needed only for the "open" action. Unit tests:
  `python3 -m unittest discover -s tools/tests`.

- **`tools/usertools/port_doitpoms.py`** — turns a downloaded DoITPoMS HTML5
  teaching animation into a wiki-ready document for the `Animation:` namespace
  (`--src DIR --out DIR`). DoITPoMS files are self-contained HTML+SVG+JS under
  each TLP's `HTML5/` directory and are **CC BY-NC-SA 4.0**, the wiki's own
  licence, so the port is a licence-compatible reproduction, not a rewrite.
  The transform is deliberately minimal so a re-port stays a small diff: the
  `#cc` logo block (two relative-path images that do not exist here, and the
  frame CSP allows no external images) becomes a text licence badge + text
  attribution; the `.dbutton` control sprites (`menu,previous,next,restart,
  start,continue,reset`) become inline SVG data URIs — **without that the "next" arrow renders
  invisible and the page logs a CSP error**, the one defect only a browser
  check catches; `<meta name="animation-viewport">` +
  `<meta name="description">` are added so the embed needs no arguments; the
  root element is labelled `lang="en"` (upstream ships a bare `<html>`, and
  every animation is English prose); and a provenance comment (TLP page + URL
  + licence + the changes) is prepended.
  Local images the document references (`../imagesT/*.jpg`, `../imagesS/*.jpg`
  — any `../images<X>/` directory) are inlined as data URIs because the frame
  CSP is `img-src data:` only: static `src` attributes are replaced directly,
  and a dynamic load such as `picsrcM.src = "../imagesT/p"+imgNum+".jpg"` is
  pointed at a generated `ANIMATION_IMAGES` map (the one JavaScript edit). The
  map carries only dynamically loaded files that a static `src` has not
  already inlined — repeating those bytes is the usual reason a large port
  exceeds `Maxarticlesize`. The SVG and the rest of
  the JavaScript are left byte-for-byte upstream. Upstream drift is an
  **error, not a warning** (the logo block and the file's declared control
  rules must each match), so a changed DoITPoMS page fails loudly instead of
  producing a subtly broken animation. Each `SPECS` entry carries its
  `controls` set, optional `images` directory, source `page` and `tlp`; the
  animations ported on 2026-11-29 (two), 2026-11-30 (imagesT) and 2026-12-01
  (`imagesS`) are built in, plus the two "Brittle Fracture" animations of
  page "When do atomic bonds break?" (2026-12-01), the wedging animation of
  page "Can we calculate the energy changes?" (2026-12-05) and the tension
  animation of page "What about tension?" (2026-12-06) — those use three further
  opt-in keys: `replacements` (declared literal `[old, new]` pairs; the
  brittle-fracture port shows the zero-potential distance as the standard σ
  instead of the TLP's β; repositions both axes' tick labels to the plotted
  scale and extends x to the slider's 0.8 nm maximum — they were left over
  from the Flash graph geometry — raises the opening σ to 0.4 nm, shortens the
  cover headline and hyphenates "Lennard-Jones"; a pair that matches nothing
  fails as drift),
  `mathjax_svg` (load MathJax's SVG output, because the frame CSP is
  `font-src data:` only and CHTML's web fonts would be blocked with a console
  CSP error) and `extra_script` (a self-contained script appended before
  `</body>`; the Lennard-Jones port draws σ and ε guides on the graph that
  follow the sliders and auto-scales the force graph in pN per bond). The
  control set of those two is just `start`; the wedging animation is a
  start/continue/next storyboard ending in a five-slider interactive. Its
  entry also corrects a defect in the TLP itself: the strain and surface
  energy terms are on different unit scales there, so its dU/dc = 0 puts the
  equilibrium crack length 10^(1/4) short — the replacement restores the
  scale; it also labels each slider with its symbol (E, d, h, R), fixes the
  surface-energy unit (J/m²) and drops a stray leader line on the +cR page.
  The appended script plots the true energies from the SI formulas as the
  energy of the strip (the file's otherwise unused width constant b = 50,
  read as millimetres) in mJ, auto-scales the axis and its tick labels, clips
  the curves to the plot box, and reads out U, U_E and U_S at the current
  crack length. A malformed,
  unused arrowhead path that logged an SVG parse error on each story page is
  closed at the same time.
  The tension animation's entry applies the same `cR` definition the wedging
  port uses: R is the fracture energy (the work per unit area of the new crack
  surface pair), so the TLP's `2cR` — which used R for a single new surface —
  becomes `cR`, the surface slider is labelled "Fracture energy" and the
  unstable equilibrium becomes c_e = E R / (2πσ²) (the physics is unchanged).
  Its replacements also correct the formula's doubled superscript, put the
  x-tick labels on the plotted scale (they drifted up to 7 px and the last ran
  past the box), read the axis in mJ per metre of crack front, close the
  malformed arrowhead path (an SVG parse error and no arrowheads in Chromium)
  and fix a misspelt reset flag (`brokem`) that stopped the crack moving after
  one fracture and a restart. Its appended script auto-scales the energy axis
  (the TLP fixed it at ±200 mJ, leaving the default ±25 mJ curves in the bottom
  eighth of the frame), relabels its ticks, and reads out c_e, U, U_E and U_S
  at the current crack length. Unit tests:
  `tools/tests/test_port_doitpoms_tension.py`.
  Any other file needs `--title/--description/--viewport` (and a
  `SPECS` entry when its control set differs). The patched document is then
  saved as an `Animation:` page (content model `text`) and embedded with
  `{{#animation:Page}}` — **the page is content, so no deploy follows**; see
  `Help:Contributing/animations`. Stdlib only. Unit tests:
  `tools/tests/test_port_doitpoms.py`.

## Constraints and Invariants

- **Python stdlib only** for the generator (argparse, csv, re, subprocess,
  sys) — no pip dependencies. The one exception is
  `tools/usertools/libretexts2wikitext.py`, which shells out to the external `pandoc`
  binary; its unit tests cover the pure helpers and skip the pandoc path when
  the binary is absent, so the stdlib-only `unit` CI job stays green without
  pandoc.
- The generated CSV is a **human-reviewed artifact**: after generation, edit
  `label.fr` / `label.eo` (labels default to the English human name in every
  language), adjust descriptions where "programming language" is not
  accurate, fill `wikidata_qid` from Wikidata (e.g. Python = Q9296), drop
  unwanted languages — then commit. The committed CSV is the source of truth
  for the seed.
- The smoke test is **live-network** — one polite run only; never point it at
  an endpoint that cannot take it (SSRF allowlist still applies to the
  provider layer).

## Input/Output Expectations

- **Input**: installed Pygments lexers (`pygmentize -L lexers`), the public
  provider endpoints (smoke test).
- **Output**: `languages.csv` (review draft) or per-provider smoke results on
  stdout.
- **Errors**: generator failures surface as non-zero exit with a message;
  smoke failures report which provider/endpoint failed (raise, never
  swallow).

## Documentation Reference

- `extensions/LibreScienceTools/manifests/languages.csv` — the produced
  artifact (committed)
- `seed/README.md` / `seed/AGENTS.md` — how the manifest feeds D2
- `extensions/LibreScienceTools/includes/Fetch/` — the layer the smoke test
  proves
- `docs/decisions/` — ontology alignment rules that constrain manifest
  content

## Domain-Specific Rules for Agents

- Never commit an *unreviewed* generated CSV — the human-review step is part
  of the workflow, not optional.
- Regenerating `languages.csv` must not silently drop languages already on
  the instance (the seed's exact-label skip depends on manifest continuity);
  prefer `--include`/`--exclude` over full rewrites.
- Keep the generator and the smoke test dependency-free — they run in
  minimal environments (test image, plain Python 3).
- The syntaxhighlight `copy` standardizer reads live wiki content — never run
  `--apply` without a prior `--dry-run` review; the transform is regex-based
  and deliberately conservative (only tags with `lang=`, no `inline`, no
  `copy`).
- The Hidden-block migrator (`migrate_hidden_blocks.py`) is likewise a live
  wiki migration: review `--dry-run` (including the descriptive-label list)
  before `--apply`. It never nests Hidden blocks and never rewrites labels
  inside verbatim markup; re-running it is idempotent.
