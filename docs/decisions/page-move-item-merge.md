# Decision: move-over page keeps the destination item and merges the source item

- **Status**: Accepted (2026-12-29)
- **Scope**: `librescience.org` — Main-namespace classic pages and their
  Wikibase items (`Hooks::onPageDeleteComplete`, `Hooks::onPageMoveComplete`,
  `Flow/ClassicPageMoveSync`, `Flow/OrphanItemDeleter`, `Spec/ItemMerger`)
- **Decider**: Rong Zhou (`ron@ronzz.org`)

## Context

The "Fluid mechanics" → "Fluid" move (2026-12-29) exposed two gaps around a
page move that **replaces an existing page**:

1. A move over an existing target deletes the target page first
   (`Special:MovePage` "delete and move" calls `vacateTitle`;
   `MovePage::moveToInternal` deletes a single-revision redirect), firing
   `PageDeleteComplete` before the move completes. `Flow/OrphanItemDeleter`
   saw the target page's auto-created item shell (label + sitelink only) and
   **deleted it** — so the new page lost the destination entity ("Fluid",
   Q5214). The source item (Q5222, created for "Fluid mechanics") was left
   behind and the page ended up linked to it.
2. `Hooks::onPageMoveComplete` only handled the custom page-entity
   namespaces (`PageEntityLifecycle`). A Main-namespace move did not touch
   sitelinks or merge items at all (the Wikibase client
   `UpdateRepoOnMove`/`UpdateRepoOnDelete` jobs run late and cannot merge
   or delete items).

The expected semantics: the destination page keeps the **destination item**,
the **source item** is merged into it (statements migrated, other terms/
sitelinks filled where missing), and the source item is deleted.

## Decision

### 1. Do not orphan-delete a page vacated for a move

`ClassicPageMoveSync::recordTargetDeletion()` runs from
`Hooks::onPageDeleteComplete` for Main-namespace deletions and detects a
move-over deletion from `ManualLogEntry::getSubtype()` (`delete_redir` /
`delete_redir2`, the move paths) or from the localised
`delete_and_move_reason` message shape (the "delete and move" path logs a
plain `delete`). The vacated target title is recorded for the current
request and `OrphanItemDeleter` is skipped; an ordinary deletion still
orphan-deletes a bare shell item.

### 2. One move sync on `PageMoveComplete` (Main namespace)

`Flow/ClassicPageMoveSync::onPageMoveComplete()` (wired from
`Hooks::onPageMoveComplete`) applies:

- **vacated target + both items exist** → merge the source item into the
  target item (`Spec/ItemMerger`), keep the target item sitelinked to the
  new title, then delete the source item;
- **only the target item exists** → leave it (the page stays linked to it);
- **only the source item exists** → re-point its `wikibase` sitelink
  old→new synchronously (also covers ordinary moves; a late client
  `UpdateRepoOnMove` job verifies the old sitelink and no-ops);
- **neither** → no-op;
- a destination title owned by another item without a move-over deletion is
  never stolen (WARNING logged).

### 3. Merge rules: destination wins (`Spec/ItemMerger`)

- statements copied to the target with **fresh target-entity GUIDs**
  (rank, qualifiers and references preserved; exact duplicates — rank +
  main snak + qualifiers + references equal — skipped);
- labels/descriptions copied only for languages the target lacks;
- aliases unioned per language (target aliases first);
- sitelinks copied for sites the target lacks, except the local page
  sitelink (the page identity is the move's).

The merged target is saved first; the source item is deleted only after the
save succeeds. Every failure is logged at WARNING (never fatal to the move).

## Consequences

- A move over an existing page leaves the page linked to the destination
  item, with the source item's statements preserved on it and the source
  item deleted.
- The late Wikibase client jobs remain harmless: `UpdateRepoOnDelete` for a
  vacated title sees the title exists again (`normalizePageName` succeeds)
  and skips; `UpdateRepoOnMove` for a merged source finds no item or a
  changed sitelink and skips.
- No vocabulary/seed/manifest/config change; deploy = extension rsync +
  php-fpm restart + message/objectcache purge (new i18n keys).
- Production repair for the incident: restore Q5214 ("Fluid"), delete Q5222
  (empty), keep the page `Fluid` and the Q5215 `topic` reference valid —
  done after this deploy.

## Tests

- `tests/Unit/ItemMergerTest.php` — statement copy/GUID/qualifier/reference/
  rank, duplicate skip, term/alias/sitelink merge and target precedence.
- `tests/Unit/ClassicPageMoveSyncTest.php` — move-over deletion detection
  (localised reason template + redirect subtypes).
- `tests/e2e/run_pages_e2e.py` (`flow_move_over_item_merge`) — creates a
  bare target item + a source page with a statement, moves the source over
  the target via `Special:MovePage` delete-and-move, asserts the target item
  survives and links the page, the statement migrated, and the source item
  is gone.
