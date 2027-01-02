# AGENTS.md — ronzz-wikibase

This is the canonical, repo-wide instruction file for AI agents working on
**ronzz-wikibase** (the Wikibase customization for librescience.org).

## Hierarchical Context Model

Agents **must** follow this rule:

> When working inside a directory, load the nearest `AGENTS.md` file and merge it with parent `AGENTS.md` files up to root.
> Local rules override global rules.

Context resolution order (highest priority first):
1. `AGENTS.md` in module directories (e.g. `content-creation/AGENTS.md`) — module-specific context
2. `AGENTS.md` in current working directory (if present)
3. Root `AGENTS.md` — global project rules

---
## Project Overview

ronzz-wikibase is the customization and maintenance project for the
self-hosted Wikibase (structured-data wiki) at **librescience.org** (brand:
*Libre Science*; the former host `wikibase.ronzz.org` redirects to the
canonical domain). This
repo tracks the v1 plan and follow-up issues, holds the instance
documentation (`docs/`), and hosts the custom extension code
(LibreScienceTools, WikibaseCitation, LanguageBar) plus the vendored
third-party DPLforum forum extension, and the seed tooling that bootstrapped
the instance.

---

## Tooling — check `tools/` before writing a new script

`tools/` holds the developer tooling (stdlib-only Python) that already solves most
wiki automation tasks. Read `tools/AGENTS.md` for the inventory, then reuse rather
than reimplement:

- **`tools/wiki_client.py`** — the reusable bot/API client. `WikiClient.from_mcp_config()`
  loads `~/.config/mediawiki-mcp/ronzz-wikibase.json`; `user_rights()` reports the
  session's groups and effective rights (its grant list); `get_html()` / `post_form()`
  drive Special pages; `require_csrf()` is the CSRF token. It documents two platform
  rules: **bot passwords are API-only** (a bot cannot open a web Special page — use a
  human login/Playwright for that), and a bot password can only use rights in its
  **grants** (this MediaWiki build ignores `extension.json` `Grants`; set
  `$wgGrantPermissions` in `LocalSettings.php` / `dev/config/Extensions.php`).
- **`seed/wikibase_api.py`** — the underlying API client (`login`, tokens, reads,
  writes) that `wiki_client.py` extends.
- **Existing tools** — `backfill_*.py`, `migrate_*.py`, `tools/usertools/port_doitpoms.py`,
  `wiki_pages.py`, `wiki_content_mirror.py`, `add-copy-to-syntaxhighlight.py`,
  `install-*.sh`. Skim `tools/AGENTS.md` and the tool's `--help`/`--dry-run` before
  adding a new script.

Credentials come from the MCP config / `seed/.seedbot.pass` / the OWUI writer config;
never print them. Server-side scripts use the loopback
`http://127.0.0.1:8081/api.php`. Full credential/grant/loopback details:
`RonzzIT:Runbook/WikibaseCLI`; deploy sequences: `RonzzIT:Runbook/Wikibase`.

## Deployment

- **Production is deployed on `ronzz-linux-server-2`** (158.178.193.231),
  serving librescience.org. All server-wide operations — the OS, services
  (nginx, php-fpm, WDQS/Blazegraph + updater, MySQL), OCI identity, `.env`
  paths, credentials and maintenance runbooks — are documented in the
  **private ops doc**
  `librescience.org/wiki/RonzzIT:LinuxServer2` (gated wiki page).
- **Operational/server credentials never belong in this repo** — anything
  server-wide lives in that ops doc, never here. Instance-specific facts
  (stack, endpoints, access control, decisions) live in `docs/` in this
  repo.
- Never develop directly on the production server — extension work targets
  the dev/CI wikibase-docker stack (see Coding Guidelines #6 and
  `dev/AGENTS.md`).
- **Deployments follow the runbook sequence exactly** (`RonzzIT:Runbook/Wikibase`
  §Update): backups first (LocalSettings.php + extension/seed tarballs + the
  config map), then rsync + chown, D1 importers, seed re-emission with the
  FULL vocabulary set **including `dogfood`** (never `--only=config`), any
  LocalSettings namespace blocks (`php -l` after), restart php-fpm, purge
  objectcache + message blob store, and `rebuildtextindex.php` for custom
  namespaces (not searched by default). Verify each layer live afterwards
  (siteinfo namespaces, Special: pages 200, forms render the new fields).
- **Never re-rsync byte-identical content to the server.** When the deployed
  files already match the target state (e.g. synced from a branch/worktree
  before the merge, so the merge brings the same bytes into `main`), **skip
  the deploy** — fewer server ops, less downtime. Verify equality with a
  read-only checksum compare (`md5sum` both sides) instead of re-syncing;
  only rsync what actually differs.
- **Rsync deploys the file that is ACTUALLY in the source — a stale source
  silently deploys nothing.** Rsync's quick-check (size + mtime) sees
  identical bytes and transfers zero bytes while reporting success, so a
  deploy from a checkout/worktree that lacks the intended commit leaves
  production on the OLD code with no error (hit twice Aug 28 2026: the
  merged `main` lacked the follow-up commit, so the "deploy" was a no-op).
  After a merge, `git pull --ff-only` the main checkout (or rsync from the
  worktree that holds the commit), then **md5-verify every deployed file
  against the intended commit** — never trust the rsync summary alone.
- **Page↔item properties are eventually consistent on production** —
  `$wgJobRunRate = 0` + the 5-min cron means a freshly created classic page's
  `wikibase_item` property (and its infobox) fills in up to a few minutes
  after creation — expected, not a regression.

---

## Language and Naming Conventions

- Code, comments, commit messages and documentation in **English**.
- PHP follows MediaWiki coding conventions; Python follows PEP 8; on-wiki
  content follows the instance language policy (en/fr/eo — see
  `content-creation/AGENTS.md`).
- Entity IDs are opaque `[A-Z]\d+` (Q/P) — never invent slugs.

## Tech Stack

| Layer | Technology |
|-------|-----------|
| Production host | `ronzz-linux-server-2` (158.178.193.231) — server-wide ops doc: `RonzzIT:LinuxServer2` (gated wiki page) |
| Wiki platform | MediaWiki 1.46 + Wikibase (repo), self-hosted at librescience.org |
| Query service | WDQS (Blazegraph SPARQL 0.3.156) |
| Database | MySQL / MariaDB |
| Custom extensions | LibreScienceTools (D3 + issue #7), WikibaseCitation (D4), LanguageBar (automatic `{{Languages}}` bar on content pages), CodeBlockSpaces (restores literal spaces inside `<pre>`/`<code>` — reverts core's French-space armoring for code) — standalone, never forks of Wikibase; DPLforum (vendored third-party forum, `extensions/DPLforum/`) + InputBox (vendored, thread-creation field, `extensions/InputBox/`); LabeledSectionTransclusion (vendored third-party named-section transclusion — `{{#lst:}}`/`{{#lsth:}}` + `<section begin/end>` markers; `extensions/LabeledSectionTransclusion/`); Diagrams (vendored third-party diagram extension — PlantUML/GraphViz/Mscgen server-side + Mermaid client-side, `extensions/Diagrams/`); SimpleMathJax (vendored third-party inline-LaTeX math — dual-track `$…$`/`$$…$$`/`<math>` rendering: KaTeX default, MathJax 4 opt-in via Appearance; `extensions/SimpleMathJax/`); CookieConsent (vendored third-party GDPR/CNIL cookie notice — Reject all + 180-day consent, `extensions/CookieConsent/`); LibreScienceTools also carries the "Copy LLM context" toolbar button (`?action=raw&templates=expand` with recursive `<ref>` expansion); Scribunto (vendored third-party Lua modules — the unmodified MediaWiki 1.46 release tree, providing the `mw.svg` icon library behind `Module:Icon`/`Template:Icon`, `extensions/Scribunto/`) — see their `VENDORED.md`; GeoGebra (interactive `[[File:x.ggb]]` worksheets — a house media handler rendering a sandboxed cross-origin player iframe, `extensions/GeoGebra/`); CSVTable (uploaded `[[File:x.csv]]` rendered as a wikitable — a house media handler, `extensions/CSVTable/`); InteractiveSvg (`{{#interactive-svg:}}` inlines an uploaded SVG with interactive hotspot/bubble groups — a house extension, `extensions/InteractiveSvg/`); Pyodide4MediaWiki (client-side Python execution of `class="pyodide"` code blocks via Pyodide/WASM — matplotlib figures rasterised to inline PNGs in the worker — a house extension, `extensions/Pyodide4MediaWiki/`); ThemeToggle (Vector 2022 sun/moon quick toggle for the skin's native day/night theme — a house extension, `extensions/ThemeToggle/`); Animations (JS/SVG animations as CONTENT — a complete HTML document in the `Animation:` namespace embedded with `{{#animation:Page}}` and served verbatim into a sandboxed iframe by `Special:AnimationFrame`; adding an animation is a page edit, never a code change or a deploy — a house extension, `extensions/Animations/`); CloudflarePurge (purges a file's unversioned `/images/…` URL from Cloudflare after an upload, so API clients and hand-typed links are not stale for the 14-day `immutable` TTL — a house extension, `extensions/CloudflarePurge/`); Portal (public home page `{{#portal-home:}}`, `Special:Browse` category browser, `{{#page-icon:...}}` page/category icons; a house extension, `extensions/Portal/`) |
| Seed/tooling | Python 3 (stdlib only) |
| Unit tests | PHPUnit 10 (pure-PHP) + Python `unittest` |
| E2E | Python suites in `tests/e2e/` (curl the live endpoints) |
| Dev/CI stack | wikibase-docker (WBS), Docker Compose (`dev/docker-compose.ci.yml`) |
| CI | GitHub Actions (public repo, unlimited minutes) — `.github/workflows/ci.yml` |

## Dependency management

- **PHP**: dependencies in the root `composer.json` (dev-only: phpunit,
  wikibase/data-model, data-values, seboettg/citeproc-php). The
  WikibaseCitation extension installs its own `vendor/` (citeproc-php) inside
  the extension dir (gitignored). DPLforum, InputBox, LabeledSectionTransclusion and Diagrams are
  vendored third-party code with **no composer runtime dependencies**
  (DPLforum's `composer.json` is dev-only: codesniffer/lint tooling; Diagrams
  needs only `ext-libxml`, a PHP core extension).
- **Diagram renderers**: the Diagrams extension's server-side tags need local
  binaries — `graphviz` + `mscgen` via apt, and the **pinned PlantUML jar**
  (not the apt `plantuml` package — Ubuntu noble's 1.2020.2 predates PlantUML
  security profiles) installed by `tools/install-plantuml.sh` with the
  **SANDBOX** security profile. See `docs/decisions/diagrams.md`.
- **Python**: seed, tools and E2E suites use the **standard library only**
  (urllib, json, csv, argparse) — no pip dependencies.
- Vendored third-party frontend assets live in
  `extensions/LibreScienceTools/resources/` (KaTeX, highlight.js, CSL styles) —
  never re-fetch from CDNs at runtime. SimpleMathJax's MathJax 4 assets + NewCM font
  (~22 MB) are NOT committed — installed per environment by
  `tools/install-mathjax.sh` (pinned sha256-checked tarballs; also never a
  runtime CDN — `$wgSmjUseCdn = false`). The **GeoGebra app bundle**
  (`tools/install-geogebra.sh`, pinned official bundle, ~48 MB) is likewise
  not committed — the app is non-commercial-licensed and served from the
  cookie-less player origin (`extensions/GeoGebra/ASSETS.md`). The
  **Pyodide distribution** (`tools/install-pyodide.sh`, pinned core tarball +
  sha256-checked pre-built wheels from the distribution's own lock file,
  ~49 MB) is likewise not committed — it is served from the wiki's own origin
  (never a runtime CDN, `packageBaseUrl` pinned locally).

## Coding Guidelines

1. **Standalone MediaWiki extensions; Wikibase only via the narrow upstreamable fork** — deep
   integration via the stable Wikibase service API
   (`WikibaseRepo::getEntityLookup()`, `WikibaseRepoEntityTypes` hooks), like
   WikibaseMediaInfo / EntitySchema. The one exception is the two-file,
   upstreamable `mediawiki-extensions-Wikibase` fork
   (`docs/decisions/wikibase-fork.md`, canonical Forgejo
   `ronzz-org/mediawiki-extensions-Wikibase`, replayed on each upgrade). See
   `docs/decisions/opaque-id.md` (fork maintenance rejected) and the citation
   acceptance criterion "no forked code".
2. **Opaque Q/P entity IDs** (no custom slugs; `[A-Z]\d+` contract).
3. **Ontology alignment as data** — mirror properties + equivalent-property
   statements; **no number-mirroring** of Wikidata P-numbers.
4. **Two-worlds**: entity-live data in Wikibase + raw RDF in the same
   Blazegraph store under its own URI namespace; raw data never uses
   `/entity/`.
5. **Upstreamable from day one**: `extension.json`, i18n (en/fr/eo), MediaWiki
   coding conventions, PHPUnit + MediaWiki integration tests,
   GPL-2.0-or-later.
6. Extension work targets a dev instance (wikibase-docker reference
   deployment) — **never develop directly on the production server**; CI's
   ephemeral stack is the sanctioned integration surface.
7. Content model: properties first, then items (house rule on the instance).

## Documentation Standards

- **Every module directory must have a corresponding `AGENTS.md`** (see the
  Module-Level table below).
- Instance documentation: ADRs + contribution pointers in `docs/`;
  deployment details (stack, endpoints, CLI ops) live on the gated wiki
  (`RonzzIT:Wikibase*`, moved 2026-08-20) — contribution guide, CLI ops,
  `decisions/` ADR-style decisions stay in the repo.
- On-wiki help lives on the instance itself (`Help:Contributing` family,
  multilingual) — see `content-creation/AGENTS.md`.
- Private ops/credentials stay out of this repo (see Project Overview).

---

## Commit Message Format

Use [Conventional Commits](https://www.conventionalcommits.org/):
- `feat:`, `fix:`, `docs:`, `chore:`, `test:`, `refactor:`
- Mention relevant GitHub issues (`#N`) in commit messages.
- One logical concern per commit.

---

## Testing Requirements

### Test Framework & Execution

| Aspect | Convention |
|--------|-----------|
| Framework | PHPUnit 10 (pure-PHP, no MediaWiki runtime) + Python `unittest` for seed tooling |
| Run all unit tests | `docker run --rm --user "$(id -u):$(id -g)" -e HOME=/tmp -v "$PWD":/app -w /app ronzz-wikibase-test vendor/bin/phpunit` (after `docker build -f Dockerfile.test -t ronzz-wikibase-test .`) |
| Seed unit tests | `python3 -m unittest discover -s seed/tests` |
| Seed dry-run (offline plan) | `python3 -m seed.seed_instance --dry-run` |
| E2E acceptance + XSS | `python3 tests/e2e/run_e2e.py check ...` / `python3 tests/e2e/run_e2e.py xss ...` (see `dev/README.md` for full flags) |
| Page-flow E2E (issue #7) | `python3 tests/e2e/run_pages_e2e.py --base-url ... --user SeedBot --password-file seed/.seedbot.pass` (self-cleaning) |
| CI | `gh workflow list` → `unit` job (fast) and `integration` job (full stack, 16 GB runners) |

**The local docker runs MUST use `--user "$(id -u):$(id -g)"` (and
`-e HOME=/tmp`).** The `composer:2`-based test image runs as root by default,
so a bare `docker run -v "$PWD":/app` creates root-owned `vendor/` and
`.phpunit.cache/` in the bind-mounted checkout. In a git worktree that makes
the eventual `worktree remove` fail on permissions (deregister-then-delete
half-state — see the 2026-08-30 worktree-orphan incident) and in the main
checkout it piles up root files that need `sudo` to clean. `--user` maps the
container to your uid, so every written file is yours. The image already sets
`COMPOSER_HOME=/tmp` (composer works as non-root without a writable `$HOME`);
`-e HOME=/tmp` is cheap insurance for any tool that pokes `~` (git global
config). With `--user`, git's `safe.directory` ownership check also passes
naturally — the CI `GIT_CONFIG_COUNT` workaround is for its root invocation
only. CI stays root: an ephemeral runner pollutes nothing on your host.

**`composer.lock` is gitignored** (library convention — `.gitignore:4`), so
the on-disk lock can go stale relative to `composer.json` and `composer install`
fails with `exit 4: package X is not present in the lock file` (hit
2026-08-30: `data-values/number` added to `require-dev` without regenerating
the root-owned lock). Fix: `composer update` as your user (removes the stale
lock first if it is root-owned). CI is unaffected — the checkout has no lock,
composer resolves fresh from `composer.json`.

**Production page-flow E2E runs use the main `SeedBot` account, never the
`SeedBot@MCP` bot password.** A bot-password session is API-only by MW
design — the API login succeeds (`userinfo` shows SeedBot) but the WEB
session stays anonymous, and the Add* search/submit handlers are login-gated
on the web session: every flow then fails with "Special:AddPerson search did
not redirect to a selection page" — a false alarm (the "all searches broken
on production" report of Aug 28 2026). The main password lives in
`seed/.seedbot.pass` (0600, on the server); the MCP config's bot password
(`~/.config/mediawiki-mcp/ronzz-wikibase.json`) is fine for API/docs edits
but cannot drive web-page flows.

### Testing Principles

1. **Test via the public API wherever possible** — the E2E suites curl the
   live endpoints (`api.php`, embed surfaces, citation API, SPARQL) against a
   seeded instance. Mock external services (fetch providers) only at system
   boundaries.
2. **Do not test directly via backend API alone** — the E2E suites verify the
   user-facing surfaces (3 embed surfaces, 5 citation styles, SPARQL, page
   flows on `Special:` pages).
3. **The XSS suite is mandatory for LibreScienceTools** — injections must not
   survive rendering (quote/code/math embed surfaces).
4. **Every bug fix must include a test that would have caught the regression**
   (e.g. the `Special:Embed` 500 and special-page-visibility fixes shipped
   with regression E2E).
5. **Console errors in browser tests indicate real bugs** — fix them even if
   tests pass.
6. **The pure-PHP unit suite cannot see MediaWiki-bound paths** — Special-page
   flows, entity saves and HTMLForm behavior are invisible to it (no MW
   runtime). Changes to the Add* flows or the page machinery must be validated
   by the dev-stack page-flow E2E or the CI integration job, not PHPUnit
   alone: a data-model API mismatch and an int-namespace title both passed the
   unit suite and only the dev-stack E2E caught them.
7. **Validate E2E helpers before blaming the extension** — the E2E suite is
   code under review: when an assertion fails, check the helper's response
   shape and regex capture first (a term-value dict compared to a string, and
   a title regex that dropped the namespace, both masqueraded as "feature
   broken" failures).
8. **Assert the expected outcome branch in E2E flows** — fallback branches in
   helpers silently mask regressions. A flow helper that resolved the created
   item "either from an Item: redirect or a classic page" let page-creation
   failures pass unnoticed; assert which branch was taken (e.g. the flow
   landed on a Person:/Source:/Collective: page).
9. **E2E environment prerequisites and external fetches** — page-flow runs
   need the dev-stack's full setup (dev/README steps 0/1b: Cite, citation
   maps, the jobrunner container); missing pieces masquerade as code bugs.
   External fetches replay from committed fixtures (`fetch-fixtures.json` +
   `http-fixtures.json`): a missing-fixture failure
   (`FixtureMissingException` / "No HTTP fixture for") is a **test bug** —
   record the fixture (dispatch `record_fetch_fixtures` /
   `record_http_fixtures`) and commit it; **never rerun the job to clear
   it**. An E2E must not introduce a live-internet host
   (`tools/tests/test_e2e_offline_guard.py` guards the allowlist). Only
   genuine infrastructure failures in *setup* steps (apt/npm/tarball
   installs) are rerunnable; a failing assertion is fixed — or, for a known
   non-fixture flake, quarantined with an issue and an expiry (see CI).
10. **Seed dogfood entities are E2E fixtures and production data** — keep them
    complete (the dogfood person must be classified `instance of` person, or
    author validation rejects it when parent-inference copies it). Seed phases
    are not independent: `--only=dogfood` alone leaves `class_ids` empty and
    silently no-ops guarded logic — run the dependency phases
    (properties/classes) when validating a phase in isolation.

### CI (GitHub Actions — public repo, unlimited minutes)

- **`unit` job** — pure-PHP PHPUnit (Dockerfile.test image) + seed tooling
  (unittest, `--dry-run`). Runs on every PR (and manual dispatch); ~1.5–3 min.
- **`integration` job** — full wikibase-docker stack (MW 1.46 + MariaDB +
  WDQS) on a 16 GB runner: D1 importers → D2 seed → wiki restart with the
  emitted config map → E2E acceptance (3 embed surfaces, 5 citation styles)
  → XSS suite → page-flow E2E (`run_pages_e2e.py`, issue-#7 Special pages)
  → forum E2E (`run_forum_e2e.py`, DPLforum: Forum: namespace +
  `<forum>` listing) → Query GUI E2E (the deterministic SPARQL/prefix
  contract) → the remaining extension suites. Runs in parallel with `unit`;
  `workflow_dispatch` always runs the full stack.
- **Change-scope gating (`tools/ci_scope.py`).** Both required jobs always
  start (branch protection requires the checks; a skipped job is not a
  success), but each job's first step diffs the PR against `base_ref` and
  every heavy step is gated on the scope:
  - `docs` — `**/*.md`, root `LICENSE`, `wiki_pages/**`, `docs/**`,
    `content-creation/**`: both jobs are quick no-ops;
  - `unit-only` — `tools/**` except `tools/install-*.sh`, `tests/Unit/**`:
    `unit` runs, the stack does not start;
  - `runtime` — everything else (including any unknown path):
    both jobs run the full suite as before.
  `workflow_dispatch` always reports `full`.
  **Incremental-delta shortcut:** on a PR `synchronize` where the previous
  head's required checks (`unit`, `integration`) were both green, the
  workflow diffs `previous-head...HEAD` and passes it to
  `ci_scope.py --delta`. A docs-only or unit-only delta (e.g. a
  `wiki_pages` sync-bot commit from `main` merged into the branch) leaves the
  runtime tree unchanged: `integration` is skipped and only `unit` runs, so
  merging a content-only base advance no longer costs a 7–10 minute stack
  run. A runtime path in the delta, a force-push (non-ancestor), a red
  previous head, or an unreadable delta runs the normal scope. The shortcut
  reads the previous head's check-runs via the `checks: read` job-token
  permission.
- **Cold-start cache.** The first boot runs the WBS installer (~10 min:
  MediaWiki/Wikibase schema + `createAndPromote`). After a successful cold
  boot, `dev/ci-stack-state.sh` snapshots the pre-seed `my_wiki` DB
  (`mysqldump`) + the generated `dev/config` files into `/tmp/ci-state` and
  the workflow saves it with `actions/cache/save` (key
  `wikibase-state-v1-<hash of compose, Extensions.php, extension.json>`).
  Later runs restore it: MySQL starts, the dump loads, the WBS
  `update --quick` path runs, and the API is validated (siteinfo + admin row
  + table count). A missing/invalid state falls back to the normal cold boot
  (`down -v`, wipe generated config, re-install) and still succeeds. Bump
  the `v1` key prefix to force invalidation when the restore protocol changes
  or a bad state is cached. The post-boot steps (ALTER, sites row, D1
  importers, D2 seed, schema installs) continue to run on every job, warm or
  cold. The script starts `wikibase` with `docker compose up -d --no-deps`
  and polls the API itself: the compose healthcheck never turns healthy in
  CI, so a plain `up -d` waited the full ~10-minute health timeout every boot
  (even when a warm restore was ready in seconds). The jobrunner starts once
  the API answers.
- **Restart/preload and page-flow timing.** The config-map restart step
  restarts the jobrunner with `-t 1` and batches the SPARQL preload (parallel
  TTL fetches, one `docker compose cp` of the directory, one multi-`LOAD`
  SPARQL Update with per-file fallback) instead of 327 serial curls/copies/
  requests. The page-flow E2E runs under `python3 -u` so CI logs carry
  per-flow timestamps; its deferred-update / WDQS polls use short early polls
  (0.25–0.5 s) backing off to 10–15 s instead of fixed sleeps, and the
  pre-run scratch sweep treats an empty `allpages` namespace as zero pages
  (CI's fresh namespaces no longer fail the sweep with `KeyError: 'query'`).
- **Page-flow cleanup, WDQS readiness and provider fixtures.** The page-flow
  cleanup (`delete_titles`) resolves one CSRF token and deletes pages then
  items in a 4-worker pool; the pre-run sweep reuses the token helper. The
  duplicate-guard and child-listing flows load the freshly created entity's
  RDF into Blazegraph directly in CI (`--wdqs-data-url`, dev-only WDQS
  `/data` endpoint) and poll read-only SPARQL (`--sparql-url`/`--prop-direct`)
  for the Wikidata-ID statement instead of resubmitting the create on every
  2 s retry. External-authority lookups replay from committed fixtures
  (`extensions/LibreScienceTools/fixtures/fetch/fetch-fixtures.json`):
  `Fetch/FixtureHttpClient` + `Fetch/FetchHttpClientFactory` wrap the
  `ProviderClient`, `WikipediaContent` and `Nominatim` clients when
  `$wgLibreScienceToolsFetchFixtureDirectory` is set (the dev config defaults
  to replay; production leaves it empty = live). Missing fixtures fail
  loudly (no silent live fallback). Refresh with
  `gh workflow run ci.yml --ref <branch> -f record_fetch_fixtures=true`,
  download the `fetch-fixtures` artifact, and commit it; live provider
  parsing stays covered by the unit tests and `tools/fetch-smoke.php`. The
  integration log also prints a PHP OPcache status diagnostic.
- **Outbound HTTP replay seam (dev/CI determinism).** The two live fetches
  that go through MediaWiki core's `HttpRequestFactory` (the AddSource
  webpage metadata fetch via `PageMetadataFetcher` and the download-mode
  access upload via `UploadFromUrl::fetchFile`) replay from
  `extensions/LibreScienceTools/fixtures/fetch/http-fixtures.json`. The dev
  config registers a `MediaWikiServices`-hook `addServiceManipulator` on
  `HttpRequestFactory` returning `Fetch/FixtureHttpRequestFactory` (config
  globals `$wgLibreScienceToolsHttpFixtureDirectory` / `...HttpFixtureMode`,
  dev env `LST_HTTP_FIXTURE_MODE` / `LST_HTTP_FIXTURE_DIR`; production leaves
  them empty = live). Replay mode answers from the recorded entry
  (status/headers/body or recorded transport error); a missing entry throws
  `Fetch/FixtureMissingException` loudly (PageMetadataFetcher rethrows it —
  never a silent null). Record mode performs the live request and stores it
  (`gh workflow run ci.yml --ref <branch> -f record_http_fixtures=true`,
  download the `http-fixtures` artifact, commit the file). Recording is run
  on the stack once after adding a fetch to an E2E. Requests to the stack
  itself (single-label Docker service hosts such as `wikibase`/`wdqs`, or
  loopback) bypass the seam and go live to the local stack — only external
  hosts are recorded/replayed (timestamps in a host label or path are
  normalized to `<timestamp>`).
- **E2E suites run from a catalogue with in-job retry, quarantine and
  `only`.** `tools/ci_e2e_runner.py` runs every E2E suite from the ordered
  catalogue `tests/e2e/ci-suites.json` (name, key, shell command; the two
  long bash suites live in `tests/e2e/ci/*.sh`) as ONE integration step:
  - a failed suite is retried **once in the same job** (the stack is
    already booted); a pass on retry reports `FLAKY` with a warning, a
    second failure is a hard `FAIL`. Deterministic failures (exit code 2, or
    output carrying `FixtureMissingException` / "No HTTP fixture for") are
    **never** retried — fix the fixture, not the retry;
  - `tests/e2e/quarantine.json` lists known non-fixture flakes as
    `{issue: "#N", reason, expires: YYYY-MM-DD}`: an unexpired entry
    downgrades a failing suite to `QUARANTINED FAIL` (the suite still RUNS
    and reports; the job does not fail). An **expired** entry is a
    validation error — the unit job's `tools/ci_e2e_runner.py --validate`
    step fails, forcing a fix or a reviewed renewal;
  - `workflow_dispatch` input `only=<suite>` (choice list mirrors the
    catalogue; `tools/tests/test_ci_e2e_runner.py` fails on drift) runs one
    suite on the booted stack for debugging. It is dispatch-only (PR events
    can never set it), unknown keys abort, and a partial run labels itself
    as NOT a full gate in the step summary;
  - results are printed as a summary table and written to
    `$GITHUB_STEP_SUMMARY`.
  `tests/e2e/quarantine.json` is empty by default; prefer fixing the flake.
- **Transient-infra setup retry (in-job, at the failure point).**
  `tools/ci_retry.py` wraps every network-bearing *setup* step in
  `ci.yml` (`docker build` / `compose pull`, composer / npm / apt / apk
  installs, the pinned asset `tools/install-*.sh` scripts, the Wikibase fork
  patch curl, Playwright browser download): up to 3 attempts with
  exponential backoff, **only** when the failure output carries a known
  transient-infra signature (DNS/name resolution, connection
  timeout/reset, TLS handshake, registry/CDN 429/5xx, package-manager fetch
  failures). Any other failure is deterministic and fails on attempt 1.
  Pure idempotent downloads pass `--retry-all`. A pass on retry reports
  `::warning title=CI RETRY::` plus a step-summary line; exhausted attempts
  fail with `::error title=CI RETRY::`. Tests, assertions, seed/importers
  and fixture validation are never wrapped — those fail fast. The
  `tools/install-*.sh` scripts also retry their own `curl` downloads
  (`--retry-all-errors`, which covers DNS) so local runs benefit too.
  `tools/tests/test_ci_retry.py` guards both the helper and the ci.yml
  wiring (network setup steps wrapped, test/seed steps not).
- **E2E offline guard.** `tools/tests/test_e2e_offline_guard.py` scans
  `tests/e2e/**` for literal http(s) URLs and fails the unit job when a host
  is not on its allowlist (each entry documents why it is not a live fetch).
  A new host means editing the allowlist in a reviewed PR — usually the
  answer is to record a fixture instead.
- **Deterministic page-flow waits.** `tests/e2e/run_pages_e2e.py` resolves
  labels through the house `action=entitysearch` (case-insensitive CONTAINS;
  items only — properties stay on `wbsearchentities`) instead of
  `wbsearchentities` (prefix-only over a case-sensitive VARBINARY term
  store), resolves freshly created items through the page sitelink
  (`item_for_page`/pageprops, not the term store), and polls server-side
  state through the shared `wait_until()` helper (quick early polls,
  exponential backoff, named timeout error). Do not add fixed `N x 1 s`
  loops; use `wait_until` on the authoritative signal.
- **The SPARQL updater-sync check is PR-skipped.** `run_e2e.py check` takes
  `--skip-sparql` on PR runs: the long wait asserts the fresh stack's WDQS
  updater picked up a seeded dogfood quotation, is known-flaky (WDQS 0.3.156
  backoff quirk) and used to burn 300 s for a warning that could never fail
  the job. PRs gate the deterministic SPARQL/prefix contract via
  `run_query_gui_e2e.py` (bare `wd:`/`wdt:` + explicit `PREFIX` rows);
  `workflow_dispatch` still runs the long `--sparql-wait 300
  --allow-sparql-fail` check as a diagnostic.
- **No `push` trigger.** A merge commit is the tree the PR's `pull_request`
  checks already tested, so `main` does not re-run CI. `main` has classic
  branch protection requiring a pull request (0 approvals) plus `strict`
  required checks `unit` + `integration` (and `enforce_admins`).
- **The wiki-pages sync publishes via an auto-merged PR.**
  `wiki-pages.yml` pushes `wiki-pages-pull` / `wiki-pages-push`, creates or
  updates the PR with `WIKI_SYNC_GH_TOKEN` (a fine-grained PAT: contents +
  pull requests write), and merges when the checks pass (auto-merge, with a
  polling direct-merge fallback for GitHub's stranded-auto-merge cases). A
  `GITHUB_TOKEN`-created PR would not trigger CI. The direct-push fallback
  exists only when the secret is missing; with PR-only protection it fails
  loudly. Sync merges carry `[wiki-sync]` and do not re-run the repo→wiki
  step.
- **Recommended loop on resource-tight machines** (this box: ~3.6 GiB free —
  the full stack needs ~2.5 GiB): edit → local unit tests → push → PR CI
  gate. Use `workflow_dispatch` for ad-hoc full validation; only run the
  stack locally (`dev/README.md`) when interactive debugging is needed.

### Known environment quirk (do not re-debug)

**WDQS updater quirk (0.3.156)**: on a *fresh* instance its backoff polling
can skip entities created while it is mid-catch-up. This is known, bounded
(catch-up only; steady-state production polling is unaffected), and
documented — see `dev/README.md`, issue #6, and the upstream ticket
(wmde/wikibase-suite#962). **Do not re-debug it.** PR CI no longer waits on
it (`run_e2e.py check --skip-sparql`; deterministic SPARQL checks live in
`run_query_gui_e2e.py`), `workflow_dispatch` runs it as a diagnostic
(`--sparql-wait 300 --allow-sparql-fail`), and the check is *fatal* in the
seed's self-verification — the production safety net for this quirk.

---

## What to Avoid

- Do not fork MediaWiki core or make ad-hoc patch edits to Wikibase — house extensions only; the single sanctioned exception is the narrow upstreamable `mediawiki-extensions-Wikibase` fork (`docs/decisions/wikibase-fork.md`).
- Do not add Node sidecars/services (the citation sidecar was removed; D4 is
  in-process citeproc-php).
- Do not add pip dependencies to seed/tools/E2E — stdlib only.
- Do not mirror Wikidata P-numbers; use equivalence statements instead.
- Do not develop directly on the production server.
- Do not put credentials, `.env` values or server secrets in this repo.

---

## Module-Level AGENTS Files

The following module-specific AGENTS files are located in their respective directories:

| Module | AGENTS File | Documentation |
|---|---|---|
| content-creation | `content-creation/AGENTS.md`, `content-creation/AGENTS-translation.md` (static LLM translation companion), `content-creation/glossary.md` | on-wiki `Help:Contributing` family (live pages; `docs/contribution-guide.md` is a pointer) |
| dev | `dev/AGENTS.md` | `dev/README.md` |
| docs | `docs/AGENTS.md` | `docs/README.md` (public-safe pointer); instance docs on gated wiki `RonzzIT:Wikibase*` |
| extensions | `extensions/AGENTS.md` | gated wiki `RonzzIT:Wikibase/Reference` (stack), `docs/decisions/` |
| seed | `seed/AGENTS.md` | `seed/README.md` |
| tests | `tests/AGENTS.md` | `tests/e2e/run_e2e.py`, `tests/e2e/run_pages_e2e.py` |
| tools | `tools/AGENTS.md` | gated wiki `RonzzIT:Wikibase/CLI` (pointer in `docs/wikibase-cli.md`) |

(Update this table as new modules are added)

---


## Dependency and Inheritance Map

```
Root AGENTS.md (global rules)
    │
    ├── content-creation/AGENTS.md  (wiki content via MCP — live pages, never local files)
    ├── dev/AGENTS.md               (dev/CI wikibase-docker stack)
    ├── docs/AGENTS.md              (instance documentation)
    ├── extensions/AGENTS.md        (LibreScienceTools + WikibaseCitation + LanguageBar + CodeBlockSpaces + GeoGebra + CSVTable + InteractiveSvg + Pyodide4MediaWiki + ThemeToggle + Animations + Portal + vendored DPLforum/InputBox/LabeledSectionTransclusion/Diagrams/SimpleMathJax)
    ├── seed/AGENTS.md              (instance bootstrap orchestrator)
    ├── tests/AGENTS.md             (PHPUnit unit + E2E/XSS/page-flow suites)
    └── tools/AGENTS.md             (manifest generators + fetch smoke test)
```

Local rules override global rules. Module-level files focus on domain-specific
behavior, constraints, and invariants.
