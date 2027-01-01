# Decision: wiki-side content lint (non-blocking, editors-first)

- **Status**: Accepted (2027-01)
- **Scope**: `librescience.org` — `extensions/SimpleMathJax` (neutral
  `MathDelimiterScan`), `extensions/LibreScienceTools` (rules, API, special
  page, banners, toolbar badge, maintenance script), `tests/`
- **Decider**: Rongzhou (`ron@ronzz.org`)
- **Related**: `docs/decisions/theme-adaptive-templates.md`

## Context

The repo-side CI only sees the `wiki_pages/` mirror (`MediaWiki:` /
`Template:` pages, hourly pull). Pages created or edited directly on the wiki
— articles, `Help:`, `User:`, templates — get no signal, and the repo tests
are invisible to non-coding editors. A pure wikitext checker is needed: a
string scan, so (unlike the Animation test runner) it needs no Playwright
host service — only the same trio of engine + API + Special page, plus
surfaces where editors actually look.

## Decision

### One pure rule engine — `LibreScienceTools\Spec\ContentLint`

Rules (all `severity: warning`, never blocking):

| rule | detects | notes |
|---|---|---|
| `math-unbalanced` | unclosed `$…$` / `$$…$$` / `<math>` / `\begin{env}…\end{env}` | uses the neutral `MathDelimiterScan` scanner (`extensions/SimpleMathJax/MathDelimiterScan.php`), the SAME MathJax FindTeX semantics the renderer uses: longest-first openers, braced groups, `\$`/`\\` escapes, blank-line stop. Delimiters come from `$wgSmjExtraInlineMath` / `$wgSmjDisplayMath` / `$wgSmjDirectMathJax`. Skipped and reported in `rulesSkipped` when the scanner class is absent. |
| `theme-literal` | colour literal (`#hex`, `rgb()`, `hsl()`, named colour) in a `style="…"` declaration (colour properties) or `bgcolor="…"` **not** wrapped in `var(` | `<nowiki>`, `<pre>`, `<code>`, `<syntaxhighlight>`, `<source>`, HTML comments are masked. Hint: use a `Common.css` class or `var(--token, fallback)`. |
| `style-important` | `!important` in an inline style | it overrides the theme's Codex tokens. |

Every problem: `rule`, `severity`, `line`, `column` (1-based **character**
column), `offset`/`length` (byte offset and token length in the page text),
`excerpt` (trimmed window of the offending source line), `highlightStart`/
`highlightLength` (the offending token's byte span inside the excerpt),
`messageKey` + params, `hintKey` + params (i18n rendered per surface). Reports
mark the exact position: `ContentLintService::excerptHtml()` wraps the token in
`<mark class="wb-contentlint-mark">`; the public/API shape exposes
`highlightStart`/`highlightLength` as character offsets.

**Opt-out**: `[[Category:noLint]]` in the page's own source (also a sortkey;
category name matched case-insensitively; `:Category:noLint` is NOT an
opt-out). All surfaces are suppressed; `action=wbcontentlint` returns
`optedOut: true` with an empty `problems` unless `raw=1`.

### Neutral math scanner — `extensions/SimpleMathJax/MathDelimiterScan.php`

Owns the ONE implementation of the MathJax delimiter semantics:
`scan()` returns `['spans' => [...], 'unbalanced' => [...]]` (byte offsets for
each span and each unmatched opener / unclosed environment), `mapSpans()`
runs a transform over span contents, `findClose()` keeps the FindTeX closing
search. `SimpleMathJaxQuotes` (quotes/pipes guard) and
`SimpleMathJaxMultiline` (multiline display wrapper) are thin adapters over
it; `LibreScienceTools\Spec\ContentLint` consumes `scan()` for
`math-unbalanced`. Verified byte-identical against the pre-refactor quote /
multiline tests.

Behaviour is otherwise locked by `tests/Unit/MathDelimiterScanTest.php`
(spans, offsets, escapes, braced groups, environments, paragraph-break stop,
diagnostics).

### Surfaces (warn-only; editors only on-page)

- **Edit form** (`EditPage::showEditForm:initial`): warning box above the
  form with the problems of the current textbox (also after Preview). Never
  blocks saving.
- **Read view** (`BeforePageDisplay`): if the viewer may edit the page and it
  is not opted out, a collapsible warning banner is prepended above the
  content and `wbContentLint` JS config is exported. Readers / anonymous
  users see nothing.
- **Toolbar badge** (`resources/contentlint.js`): `Lint (N)` button in the
  page-title toolbar (editors only, only when problems exist), opening a
  popup with the same list (line, message, hint, excerpt) and a link to
  `Special:ContentLint/<page>`.
- **Hidden tracking category** `Category:Pages with lint problems`
  (`ParserAfterTidy`: `ParserOutput::addCategory`, skipped in preview/message
  parses; the category page carries `__HIDDENCAT__`).
- **API** `action=wbcontentlint` (`ApiContentLint`): exactly one of `page=`,
  `revid=`, `text=` (draft); `raw=1` includes opted-out problems. Read rights
  enforced per title (Lockdown-gated `RonzzIT:` stays gated). Returns
  `{ wbcontentlint: { title?, revid?, clean, optedOut, rulesSkipped,
  problems: [{ rule, severity, line, column, excerpt, message, hint }] } }`.
- **Special:ContentLint** (`SpecialContentLint`): `/Title` lists one page's
  problems with an Edit link; the base page has a title form and a "scan
  recent changes" worklist (pages modified in the last N days, capped at
  200, that still carry problems; opted-out pages counted separately).
- **Maintenance** `maintenance/lintContent.php`: all-pages sweep
  (`--namespace`, `--limit`, `--json`), exit status 1 when violations exist.
- **Agents**: mediawiki-mcp `content-lint` tool wraps `action=wbcontentlint`.

### Scope and configuration

Every wikitext page (content model `wikitext`) in every namespace — articles,
`Template:`, `Help:`, `User:`, `Category:`, talk namespaces, `MediaWiki:`
wikitext — excluding CSS/JS/JSON pages by content model.
`$wgLibreScienceToolsContentLintNamespaces` (default `[]` = all) restricts to
a namespace list when needed. `Special:`, entity pages and non-text models
are out of scope (styles/TeX emitted by Scribunto/PHP are not wikitext and
remain covered by the CSS guard/tests, not by this lint).

### Repo-side guards (same engine, no second implementation)

- `tests/Unit/WikiPagesContentLintTest.php` lints `wiki_pages/**` (opt-out
  honoured) and checks the token classes are in use.
- `tools/wiki_content_lint.php` — standalone CLI (no Composer needed) used
  by `.github/workflows/wiki-pages.yml` after every sync; exits 1 on
  violations before bad content is committed/PR'd.
- `tools/ci_scope.py` classifies `wiki_pages/` as `unit-only` so template-only
  PRs run the unit job.

## Consequences

- Non-coding editors are told about problems where they look: the edit form
  before saving, the page banner + toolbar badge after saving; patrollers can
  browse `Special:ContentLint` or the tracking category.
- Warn-only keeps the house rule ("never blocks the wikitext edit"); fixes
  stay editorial decisions.
- `MathDelimiterScan` is now the only delimiter scanner; a future consumer
  (e.g. a Lua/JS port) must follow the same semantics (the JS renderer's
  MathJax FindTeX mirror remains the renderer's own contract).

## Testing

- `tests/Unit/MathDelimiterScanTest.php`, `ContentLintTest.php`,
  `WikiPagesContentLintTest.php`; existing `SimpleMathJaxQuotesTest` /
  `SimpleMathJaxMultilineTest` unchanged.
- `tests/e2e/run_contentlint_e2e.py` (CI integration job): create a scratch
  page with an unclosed `$$` and a `style="background:#f8f9fa"`, assert the
  API, `Special:ContentLint/<page>`, the edit-form banner, editor vs
  anonymous visibility, the `[[Category:noLint]]` suppression, delete the
  page.

## Deployment

LibreScienceTools: new `Spec/ContentLint.php`, `Lint/ContentLintService.php`,
`Api/ApiContentLint.php`, `Spec/SpecialContentLint.php`, hook wiring in
existing handlers, `resources/contentlint.js|css`, i18n, `extension.json`
(ApiModules, SpecialPages, ResourceModules, config), maintenance script.
SimpleMathJax: `MathDelimiterScan.php` + `AutoloadClasses`, refactored
`SimpleMathJaxQuotes`/`SimpleMathJaxMultiline`. No DB schema, no new rights;
rsync + php-fpm restart. After deploy: create `Category:noLint` and
`Category:Pages with lint problems` (`__HIDDENCAT__`), and the LW rule in
the style guide.

## Amendment (2027-01): position highlight and the Repair button

- **Highlight** — each problem carries the offending token's span inside its
  excerpt; every surface (banner, toolbar popup, Special:ContentLint, edit-form
  banner) renders it as `<mark class="wb-contentlint-mark">`. `column` is a
  character column, not a byte column.
- **Repair (Option A — core section editing, no new write path)** — the banner
  (and Special:ContentLint) carries ONE "Repair" link. Scope comes from core's
  `Parser::getFlatSectionInfo()` (the same section definition section editing
  uses): when every problem lies in one section the link is
  `action=edit&section=N`; when the problems span several sections it falls
  back to the full-page `action=edit`. The link carries `wblint=1`,
  `wblintline`/`wblintend` (page-global contiguous first→last offending line
  span) and `wblintrules`, plus a prefilled `summary`
  (`Repair content lint: <rules>`, content language) via core's `&summary=`
  edit parameter. `Spec\ContentLintRepair` owns the pure decisions, `Lint\LintRepair`
  the section lookup and URL.
- **Edit page opened via Repair** — `wireEditFormContentLint` lints the FULL
  page text (a section edit's textbox is spliced into the base revision with
  `Parser::replaceSection()`), so the report's problems, line numbers and
  marked columns match the read-view report; `wbContentLintEdit` +
  `resources/contentlintedit.js` select the offending line span (one line or
  the contiguous first→last span — a textarea has one selection) and scroll
  the editor to it. Also fixes the previous section-only lint on section edits.
- **Tests** — `ContentLintTest` (offsets, highlight spans per rule, character
  column, long/multibyte lines), `ContentLintRepairTest` (pure), and
  `run_contentlint_e2e.py` (marked excerpt, Repair link, section scope,
  edit-page report + `wbContentLintEdit` + prefilled summary).

## References

- `extensions/LibreScienceTools/includes/Spec/ContentLint.php`
- `extensions/LibreScienceTools/includes/Spec/ContentLintRepair.php`
- `extensions/LibreScienceTools/includes/Lint/ContentLintService.php`
- `extensions/LibreScienceTools/includes/Lint/LintRepair.php`
- `extensions/SimpleMathJax/MathDelimiterScan.php`
- `docs/decisions/theme-adaptive-templates.md`
