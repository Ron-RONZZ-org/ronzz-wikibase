# Decision: ` (File)` suffix on File: page item labels

- **Status**: Accepted (Dec 2026)
- **Scope**: `wikibase.ronzz.org` — image/access-file items, the AddMath
  `describes`/`topic` combobox
- **Decider**: Rongzhou (`ron@ronzz.org`)

## Context

The item created for `File:Logic.png` is labelled `Logic` — the same label a
Main-namespace article item can carry. Two consequences:

- item lists and search results are ambiguous (`Logic` the article vs the
  image);
- `Special:AddMath`'s subject combobox suggested image items as the concept a
  mathematical expression describes.

## Decision

1. **Create file items with the ` (File)` suffix** (`ImageItemCreator`,
   `AccessFileItemCreator`), e.g. `Logic (File)`. The suffix helper is
   idempotent and empty-safe (`Spec/FileLabelSuffix`).
2. **Identity stays the File: page sitelink** — the label is presentation, not
   identity. The label-reuse path also tries the legacy un-suffixed label so
   an upload can adopt an item the backfill has not reached yet.
3. **Backfill** `maintenance/backfillFileItemLabels.php` (`--dry-run` default,
   `--apply`, `--verify`): iterate the `page_props` (`NS_FILE` +
   `wikibase_item`) rows and append the suffix to the English label. Only the
   label changes; statements, descriptions, sitelinks and the File: page are
   untouched. Idempotent.
4. **`describes` excludes File entities.** A File item is never a content
   subject: the combobox asks `action=entitysearch&exclude=file` (sitelink to a
   File: page, or the image class for a legacy link-less item), and every write
   path (web create/update, API/MCP) rejects a submitted File id with a clear
   error — the autocomplete is a convenience, not the gate.

## Consequences

- The `(File)` suffix makes the item label differ from the File page title
  (which is unchanged); the label is not used as a page title.
- Search by the old bare label stops finding file items; the File: page remains
  the searchable handle.
- The exclusion is by identity (sitelink), so an item created before the
  prefix/suffix conventions is covered too.

## References

- `extensions/EmbeddableContent/includes/Spec/FileLabelSuffix.php`
- `extensions/EmbeddableContent/includes/Media/FileEntity.php`
- `extensions/EmbeddableContent/maintenance/backfillFileItemLabels.php`
- `extensions/EmbeddableContent/includes/Upload/ImageItemCreator.php`
