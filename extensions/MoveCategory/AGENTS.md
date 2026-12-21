# MoveCategory — extension agent instructions

`Special:MoveCategory` (sysop, right `movecategory`) renames a category:

- validates source/target and moves the `Category:` page through `MovePage`
  with `createRedirect = false` (no redirect left at the old title);
- if the category page is missing (only `categorylinks` members), rewrites
  links and records `no_source_page` without creating a target page;
- previews matching category links with ReplaceText's `Search::doSearchQuery`
  in regex mode (namespace `Template:` is selected by default) and shows
  direct member counts plus unmatched/template-generated members;
- creates a `movecategory_batch` / `movecategory_item` row per page and
  queues a `moveCategory` job (`src/Job/MoveCategoryJob.php`) that applies
  `CategoryLinkPattern` via `PageUpdater` (`LinksUpdate` updates
  `categorylinks`), tagged `movecategory`;
- shows progress and failures at `Special:MoveCategory/<batchId>` (auto-
  refreshes while active).

Key invariants:

- **Do not modify vendored `extensions/ReplaceText`** — wrap it.
- `CategoryLinkPattern` anchors to `[[Category:…]]` link syntax, preserves
  `|sort` keys/whitespace, and matches namespace/title case rules; it must
  not match `Category:Older`, prose, or `[[:Category:…]]`.
- The preview hash is compared at confirm time; a changed match set forces
  another preview.
- Schema: `sql/mysql/movecategory_batch.sql`, `movecategory_item.sql`;
  `SchemaHooks` registers them with `LoadExtensionSchemaUpdates`, and
  `maintenance/installSchema.php` is the idempotent CI/dev installer.
- Status/log text lives in `i18n/en.json`; add matching `qqq.json` entries.

Tests: `tests/Unit/MoveCategory/CategoryLinkPatternTest.php` (pattern and
replacement rules) and `tests/e2e/run_movecategory_e2e.py` (preview, move,
job rewrites, status page).
