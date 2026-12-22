# Decision: Find and replace (Special:FindReplace)

- **Status**: Accepted (2026-12-09)
- **Scope**: `librescience.org` — one page (any logged-in editor) or many
  content pages (administrators)
- **Decider**: Rong Zhou (`ron@ronzz.org`)

## Context

The wiki had `Special:ReplaceText` available through the vendored ReplaceText
extension, but it is a page-level, administrator-only form: no per-occurrence
selection, no case-aware replacement, no approximate matching, and no page
toolbar entry.

The requested tool: find a term (exact or regex, optionally ignoring case and
with a fuzzy score), list every occurrence with a checkbox, select all /
deselect all, replace the selected occurrences with a new term, and keep
"Auto capitalisation" (`number sequence` → `scalar sequence`, `Number sequence`
→ `Scalar sequence`, `NUMBER SEQUENCE` → `SCALAR SEQUENCE`). A partial-case
match (`Number Sequence`) is never guessed at: it is listed after the
automatic pass for a per-entry or exact-capitalisation replacement.

## Decision

A new house extension, **FindReplace** (`extensions/FindReplace`), with the
vendored ReplaceText (`extensions/ReplaceText`, REL1_46 v1.8, GPL-2.0-or-later)
as its search engine.

- **ReplaceText unmodified.** `PageFinder` calls its `Search::doSearchQuery`
  for the case-sensitive exact/regex path. Ignore-case needs both sides
  lowered (the Text table stores `old_text` as a blob), which that method does
  not do, so that path uses the same query shape with explicit `LOWER(...)`.
  MediaWiki 1.46 removed `Database::escapeLike()`; the literal path escapes
  `!`, `%`, `_` itself and declares `ESCAPE '!'` (mirroring EntityTermSearch /
  ApiFileSearch), while regex terms are quoted without LIKE escaping.
- **Engine.** `Matcher` is pure: occurrence discovery (literal, regex,
  `similar_text` fuzzy windows), case-variant classification and
  case-aware replacement. Unit-tested without MediaWiki.
- **Rights.** `findreplace-page` is granted to the `user` group (single-page
  mode); `findreplace-bulk` is `sysop` (all content pages / selected
  namespaces). The special page's restriction is `findreplace-page`.
- **Toolbar.** `SkinTemplateNavigation::Universal` inserts the action into
  the page's More menu directly below **Move**.
- **Apply.** Single page: synchronous `WikiPage::doUserEditContent` under the
  editor's `edit` right. Multi-page: synchronous up to 20 pages; above that,
  one `findReplace` job per page, each re-finding the selected indices on the
  current revision and replacing only those whose matched text is unchanged.
  This hybrid avoids the up-to-5-minute job-queue delay on production
  (`$wgJobRunRate = 0`, cron every 5 min) for typical batches while bounding
  request time for large ones. Failed saves are surfaced in an error box; the
  success banner ("Done.") uses `Html::successBox`.
- **Fuzzy.** The score slider adds approximate windows within the candidate
  pages (the SQL prefilter still selects pages containing the term), so a
  fuzzy match never turns into a full-wiki scan.

## Consequences

- Adding a second extension pair (ReplaceText + FindReplace) to
  `dev/config/Extensions.php` and the production config map; deploy is the
  usual extension rsync + `wfLoadExtension` + php-fpm restart + purges. New
  rights land in the site-wide groups at load time.
- Regex on a single page is available to any logged-in editor; the PCRE
  backtrack limit bounds it. Bulk regex is admin-only.
- The vendored ReplaceText is upgraded by re-vendoring the matching
  `REL1_46` tree (never edited in place).

## Tests

- `tests/Unit/FindReplace/MatcherTest.php` — exact/regex/ignore-case/fuzzy
  discovery, auto-capitalisation and the partial-case null.
- `tests/Unit/FindReplace/PageFinderTest.php` — the ignore-case query builds
  the explicit `ESCAPE '!'` pattern (with stubbed RDBMS/config contracts, so
  a removed `Database` method would fatal the test as it did in production).
- `php -l` + `node --check` for the shipped files; the full suite runs in CI.
- `tests/e2e/run_findreplace_ux_e2e.mjs` — Playwright browser UX E2E: search
  results render, select all / deselect all work (`ext.findreplace` loads),
  replace applies the edit immediately, and the "Done." banner is a success
  box.

## Resource module paths (2026-12)

`FindReplace/extension.json` must declare `ResourceFileModulePaths`
(`localBasePath: ""`, `remoteExtPath: "FindReplace"`). Without it
`resources/findreplace.js` resolved against core `$IP/resources` and
`load.php` returned `package file not found`, so the select-all/deselect-all
module (and the page CSS) never loaded.

## Bot passwords and grants (2026-12)

The bot-login smoke of the special page found two platform constraints:

- **Bot passwords are API-only.** `action=login` with a bot password sets the
  `wikibase_BPsession` cookie; the web `wikibase_session` remains anonymous.
  A bot cannot open a web Special page (`Special:FindReplace`,
  `Special:ReplaceText`), so the interactive form is human-only and must be
  tested with a normal browser/Playwright login.
- **A bot password can only use rights in its grants.** The session's effective
  rights are the intersection of the user's group rights and the password's
  grant list. A new extension right is unreachable from a bot until it belongs
  to a grant. On this MediaWiki build `extension.json` `Grants` is ignored, so
  the grants are set in `$wgGrantPermissions` (`dev/config/Extensions.php` and
  `LocalSettings.php`):
  `findreplace` (read/edit/createpage/minoredit/writeapi + findreplace-page)
  and `findreplace-admin` (+ findreplace-bulk). They are self-contained, so a
  bot password created with just `findreplace-admin` can read/edit and use the
  API-side rights.

The reusable client is `tools/wiki_client.py`; the full credential map,
loopback endpoint and the Special-page form pattern are in
`RonzzIT:Runbook/WikibaseCLI`.
