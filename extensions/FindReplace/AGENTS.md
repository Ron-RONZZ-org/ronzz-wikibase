# AGENTS.md — FindReplace

`Special:FindReplace` — per-occurrence find/replace with case-aware replacement.

- **Entry**: the page More menu gets "Find and replace" directly below Move
  (`Hooks`, `SkinTemplateNavigation::Universal`); it opens the special page
  prefilled with the current title.
- **Rights**: `findreplace-page` (granted to `user`) is the special page's
  restriction — single-page mode. `findreplace-bulk` (`sysop`) is required for
  the all-content / selected-namespace scope.
- **Engine**: `src/Matcher.php` is pure (no MediaWiki) — literal/regex
  occurrence discovery, `similar_text` fuzzy windows above the slider score,
  case-variant classification and `replacementFor()` (null = partial case,
  handled manually). Unit tests live in `tests/Unit/FindReplace/`;
  `PageFinderTest.php` uses RDBMS stubs to guard the ignore-case query's
  explicit LIKE escaping.
- **Search**: `src/PageFinder.php` reuses the vendored ReplaceText
  `Search::doSearchQuery` for the case-sensitive exact/regex path; the
  ignore-case path lowers both sides (the Text table is a blob) and escapes
  the literal term with `!` (`ESCAPE '!'`, the EntityTermSearch /
  ApiFileSearch convention) — MediaWiki 1.46 has no `Database::escapeLike()`.
  Do not edit `extensions/ReplaceText` — it is vendored (see its `VENDORED.md`).
- **Apply**: single page is synchronous under the editor's `edit` right.
  Multi-page applies synchronously too up to `SYNC_PAGE_LIMIT` (20 pages)
  and enqueues one `findReplace` `Job` per page above that (re-finds the
  selected indices on the current revision, replaces only unchanged
  matches). Save failures are reported, never swallowed; the success banner
  is `Html::successBox` (`mediawiki.codex.messagebox.styles` is loaded so the
  box is styled).
- **UI**: server-rendered results (checkbox per occurrence, score, case
  variant) + `resources/findreplace.js` for select all / deselect all. The
  partial-case matches are listed after the automatic pass with a per-entry
  replacement field.
- **ResourceLoader gotcha**: `ResourceModules` paths resolve against
  `ResourceFileModulePaths` (`localBasePath: ""`, `remoteExtPath:
  "FindReplace"`). Without that block they resolve against core `$IP/resources`
  and `load.php` returns `package file not found` — the JS/CSS silently never
  load (the select-all/deselect-all bug, Dec 2026).
- **Tests**: `tests/e2e/run_findreplace_ux_e2e.mjs` (Playwright: search,
  select/deselect all, replace, success banner, page text changed).
- **Docs**: `docs/decisions/findreplace.md`.

## Bot passwords and grants

- The human rights are `findreplace-page` (`user`) and `findreplace-bulk`
  (`sysop`). A bot password can only use rights in its **grants**; the
  `findreplace` / `findreplace-admin` grants are defined in
  `$wgGrantPermissions` in `dev/config/Extensions.php` (this MW build ignores
  `extension.json` `Grants`). `findreplace-admin` is self-contained
  (read/edit/createpage/minoredit/writeapi + both FindReplace rights).
- **Bot passwords are API-only**: `action=login` sets the `wikibase_BPsession`
  cookie, not the web `wikibase_session`. A bot therefore cannot open the
  Special page; test the form with a normal browser/Playwright human login.
  The API/job path can be tested with a bot password.
