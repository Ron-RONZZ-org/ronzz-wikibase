# Decision: theme-adaptive templates and the content lint

- **Status**: Accepted (2027-01)
- **Scope**: `librescience.org` — `wiki_pages/` (Common.css + 43 templates),
  `extensions/ThemeToggle`, `extensions/SimpleMathJax` (neutral
  `MathDelimiterScan`), `extensions/LibreScienceTools` (content lint, API,
  Special page, banners, toolbar badge, maintenance script), `tools/`,
  `tests/`
- **Decider**: Rongzhou (`ron@ronzz.org`)
- **Related**: `docs/decisions/content-lint.md`,
  `docs/decisions/vector-2022-theme-toggle.md`

## Context

The Vector 2022 night theme remaps the surface palette through Codex tokens.
The house CSS guard (`tests/Unit/ThemeTokensTest.php`) audits a fixed list of
extension CSS files, but the wiki's own templates carry inline styles with
fixed colours:

- `Template:Style layer` — `border-left:4px solid #36c; background:#eaf3ff`
  (used by the 4 `Help:Contributing/styleGuide*` pages). In the night theme
  light text sits on a fixed light-blue panel: unreadable.
- 41 source/collection templates (Book, Person, FOSS, …) and
  `Template:Translation` — `border:1px solid #c8ccd1; background:#f8f9fa`
  and the infobox header `background:#f8f9fa`. These only looked right at
  night because `extensions/ThemeToggle/resources/themeToggle.css` injected
  `[style*="background:#f8f9fa"] { … !important }` / `[style*="border:1px
  solid #c8ccd1"]` — a substring hack that breaks on any spelling/spacing
  change, covers only those two literals, and duplicates for `night`/`os`.
- The repo guard could not catch any of this: `wiki_pages/` was not scanned
  by any test, `tools/ci_scope.py` classified `wiki_pages/` as **docs** (the
  unit job was a no-op), and the hourly wiki→repo pull can commit straight to
  `main` — while the normative style guide (LW layer) had no rule about
  colours or themes, so a non-coding editor creating a template on the wiki
  got no signal at all.

## Decision

1. **Move the shared look into token-based classes** in
   `wiki_pages/MediaWiki/Common.css` (same shape as `.curiosity`):
   - `.wb-source-banner` — the source/collection banner block;
   - `.wb-infobox-title` — the infobox title cell;
   - `.wb-style-layer` — the progressive left-border `{{style layer}}` banner
     (`--border-color-progressive`, `--background-color-progressive-subtle`);
   - `.translation-banner` (existing class name kept — LanguageBar recognises
     translated pages by that text) now carries the token-based styling.
2. **Replace the inline colour styles** in the 43 templates with those
   classes (layout-only inline styles like `float/width/margin` stay;
   `Template:Doc` remains the inline `var(--token, fallback)` precedent).
3. **Delete the `[style*=…]` override blocks** from
   `extensions/ThemeToggle/resources/themeToggle.css` (both `night` and
   `os`): dead once no template carries the literals, and hazardous
   (`!important` wildcards).
4. **One shared lint engine** for both sides (see
   `docs/decisions/content-lint.md`): `LibreScienceTools\Spec\ContentLint`
   (pure PHP) flags `theme-literal` (colour literal in an inline style not
   wrapped in `var(`), `style-important` (`!important` in an inline style)
   and `math-unbalanced`. The repo guard is
   `tests/Unit/WikiPagesContentLintTest.php` (+ `tools/wiki_content_lint.php`
   CLI, run by the wiki sync workflow); the wiki surfaces are the edit-form
   banner, the read-view banner + toolbar badge (editors only, warn-only),
   `action=wbcontentlint`, `Special:ContentLint` and
   `maintenance/lintContent.php`. A page can opt out with
   `[[Category:noLint]]`.
5. **CI scope**: `wiki_pages/` is classified `unit-only` in
   `tools/ci_scope.py`, so the unit job (and the guard test) runs on
   template-only PRs; `wiki-pages.yml` runs the CLI after every sync so a
   wiki-side edit that bypasses the repo is flagged too.
6. **Document the rule** where authors read it: a "Theme adaptation" clause
   (LW rule 3) in
   `Help:Contributing/styleGuide/librescience-wikitext-rules`, plus the
   `Category:noLint` and `Category:Pages with lint problems` pages.
7. `wiki_pages/MediaWiki/Common.css` and the new `contentlint.css` are added
   to `ThemeTokensTest::AUDITED_FILES`.

## Consequences

- All 43 templates render correctly in day and night themes through tokens;
  no template carries a colour literal.
- Recurrence is blocked at both entry points: a repo edit fails
  `WikiPagesContentLintTest`; a wiki-side edit is reported in the edit form
  (before saving) and on the page (after saving) to editors, and fails the
  sync workflow's lint step.
- The `[style*=…]` overrides are gone from ThemeToggle; night-mode styling of
  the templates now comes from the same tokens as `.curiosity`.
- `Template:Style layer` etc. no longer depend on `MediaWiki:Common.css`
  being stale: classes live next to `.curiosity` and are deployed by the
  wiki page sync.

## Testing

- `tests/Unit/ContentLintTest.php` — rules, line/column/excerpt, opt-out.
- `tests/Unit/WikiPagesContentLintTest.php` — the tracked pages are clean and
  use the token classes.
- `tests/Unit/ThemeTokensTest.php` — Common.css + contentlint.css audited.
- `tools/tests/test_ci_scope.py` — `wiki_pages/` is `unit-only`.
- `tests/e2e/run_contentlint_e2e.py` — end-to-end API/Special/banner/E2E.

## References

- `wiki_pages/MediaWiki/Common.css`, `wiki_pages/Template/`
- `extensions/ThemeToggle/resources/themeToggle.css`
- `extensions/LibreScienceTools/includes/Spec/ContentLint.php`
- `docs/decisions/content-lint.md`
