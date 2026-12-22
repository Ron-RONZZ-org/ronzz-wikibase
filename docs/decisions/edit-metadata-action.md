# Decision: "Edit metadata" view action on every sitelinked page

- **Status**: Accepted (2026-12-22)
- **Scope**: `librescience.org` — `extensions/EmbeddableContent`
  (`Hooks::onSkinTemplateNavigation__Universal`, `resources/updatebutton.js`)
- **Decider**: Rongzhou (`ron@ronzz.org`)

## Context

Only the media namespaces (`Animation:`, `GeoGebra:`) carried an "Edit
metadata" page action next to Edit. `File:` pages used a separate "Update
metadata" button in the title toolbar (wired by `Hooks::onBeforePageDisplay`
via `wbUpdateBasicInfoUrl`/`updatebutton.js`), and classic content pages
(`Source:`, `Person:`, …) / Main-namespace pages sitelinked to an item had no
view action at all — only the block toolbar's "Update basic information"
button (class-based, so it never appears for an item whose class has no
`Special:Update*` page).

## Decision

1. **One generic view action**, `addEditMetadataAction`, runs for every
   existing non-Special, non-talk, non-entity-namespace page:
   - media namespace (`Animation:`/`GeoGebra:`) → `Special:UpdateAnimationInfo`
     / `Special:UpdateMediaInfo` (unchanged);
   - `File:` → `Special:UpdateFile` — **always**, including legacy files with
     no sitelinked item (the form can create the item);
   - any other page sitelinked to an item → `updateTargetForItem($id, true)`:
     the class's `Special:Update*` page with the `frompage=1` marker (the
     save returns to the page), or the `Item:Q…` entity page when the item's
     class has no `Special:Update*` mechanism.
2. It renders as the single view key `editmetadata`, class
   `ca-wb-editmetadata`, label `embeddablecontent-editmetadata` (en/fr/eo),
   inserted after `edit` (fallbacks `ve-edit` / `viewsource`, e.g. protected
   media pages; appended otherwise). The entity namespaces `Item:`/`Property:`
   are excluded — the page IS the entity and already carries Edit + the
   "Update basic information"/"Edit content" toolbar button.
3. The `File:` title-toolbar **"Update metadata" button is retired**:
   `Hooks::onBeforePageDisplay` no longer sets `wbUpdateBasicInfoUrl` /
   `wbUpdateBasicInfoLabel` or loads `updatebutton` on `File:` pages, the
   File-specific branch is removed from `resources/updatebutton.js`, and the
   `embeddablecontent-update-metadata` message and media-specific
   `*-editmetadata` keys are removed. The `File:` edit-page banner still links
   to `Special:UpdateFile` directly.
4. The existing "Update basic information" / "Edit content" block-toolbar
   buttons stay unchanged on `Item:` and classic per-kind pages.

## Consequences

- Every sitelinked page gets a consistent metadata entry next to Edit, with
  one selector (`ca-wb-editmetadata`) and one message key.
- A `File:` page without an image item keeps its route to `Special:UpdateFile`
  (no regression from retiring the toolbar button).
- Tests: `run_animations_e2e.py` (generic action → `UpdateAnimationInfo`),
  `run_pages_e2e.py` (Source: → `UpdateSource` with `frompage=1` next to Edit;
  a Main page's auto-created unmanaged item → `Item:Q…`), and
  `run_imagefacts_e2e.py` / `run_wiki_ux_e2e.mjs` (File: → `UpdateFile`, no
  retired Update metadata button).
- No vocabulary/config-map/LocalSettings/parser-cache change; deploy =
  extension rsync + php-fpm restart + message blob purge (changed i18n keys).
