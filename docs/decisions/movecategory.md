# MoveCategory — sysop category rename wrapper around ReplaceText

## Decision

Category renames use a small house extension, **MoveCategory** (`extensions/MoveCategory`,
GPL-2.0-or-later), rather than modifying the vendored ReplaceText tree or
installing BlueSpiceCategoryManager (which requires BlueSpiceFoundation +
OOJSPlus and performs client-side edits without a job queue). ReplaceText
stays unmodified (`extensions/ReplaceText/VENDORED.md`); MoveCategory reuses
its `Search` class for discovery and keeps ReplaceText-compatible regex
replacement semantics.

## Behavior

- `Special:MoveCategory` is restricted to the new `movecategory` right
  (granted to `sysop`). A dry-run preview is mandatory before confirmation.
- The category page is moved with `MovePage` and **no redirect**. If no
  category page exists but `categorylinks` members exist, only links are
  rewritten (`mcb_move_status = no_source_page`) and no target page is
  created automatically.
- `Template:` is included in the default namespace selection. The preview
  warns that template/parser-function-generated memberships are not edited
  directly; pages whose wikitext contains a matching link are queued.
- Category link matching (`CategoryLinkPattern`) recognises namespace
  aliases/case, space/underscore variants and first-letter title case; it
  preserves `|sortkey` and trailing syntax, and ignores prose, `Category:Older`
  and `[[:Category:Old]]`.
- Batches and items are stored in `movecategory_batch` / `movecategory_item`.
  Each matching page is a `moveCategory` job updated through `PageUpdater`
  and tagged `movecategory`; `LinksUpdate` migrates `categorylinks`.
  `Special:MoveCategory/<id>` shows move status, item statuses/attempts/errors
  and auto-refreshes while active. `Special:Log/movecategory` records the
  batch start.
- Category link search is capped by `$wgMoveCategoryPageLimit` (default
  1000); hitting the limit blocks confirmation with an explicit warning.

## Tests and deployment

- Unit: `tests/Unit/MoveCategory/CategoryLinkPatternTest.php`.
- E2E: `tests/e2e/run_movecategory_e2e.py` (preview → confirm → jobs →
  no-redirect target content, sort key/template rewrite, status page).
- Schema: `update.php` (`LoadExtensionSchemaUpdates`) or
  `maintenance/installSchema.php` (idempotent, used by CI).
