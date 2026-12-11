# Decision: "Delete all previous versions" on the File: page

- **Status**: Accepted (Dec 2026)
- **Scope**: `File:` pages (users with the `delete` right)
- **Decider**: Rongzhou (`ron@ronzz.org`)

## Context

Core renders one delete link per archived file revision and a "delete all"
link that deletes the whole file (page + every revision). There is no
single control that removes **all older revisions and keeps the current
one**, which is the routine cleanup after a series of uploads (the file
history accumulates every intermediate SVG/PNG). Deleting each revision one
by one from the history table is slow and easy to get wrong.

The API supports the operation: `action=delete` with
`oldimage=<archivename>` deletes one archived revision; `imageinfo` with
`iiprop=archivename` lists them (verified on the live instance). The right
is the same `delete` right core uses for the per-row links.

## Decision

1. **Server flag, client tool.** `Hooks::onBeforePageDisplay` (NS_FILE)
   exports `wbFileCanDeleteVersions` = `$user->isAllowed( 'delete' )`. The
   existing `ext.embeddableContent.filepage` module
   (`resources/filepage.js`) adds a "Delete all previous versions" button
   **immediately to the left of** `#mw-imagepage-reupload-link` (inside
   the same `<p>`, so the two are on one line) when older revisions exist.
2. **Destructive confirmation.** An OOUI `MessageDialog` states the count
   and that the action cannot be undone from the interface; the accept
   action is flagged `destructive`.
3. **Sequential API deletes.** Query every archived revision
   (`iiprop=timestamp|archivename`, `iilimit=max`, `iicontinue`
   pagination), then POST one `action=delete` per `archivename` with a
   fixed reason. Progress is shown with `mw.notify` (tagged, replaced);
   the first failure is reported and the count of remaining revisions is
   shown. The page reloads afterwards.
4. **Current version is never targeted.** Only rows with an `archivename`
   are deleted; the current revision has none.
5. **i18n en/fr/eo** and a Playwright E2E that uploads two versions,
   clicks the button, confirms, and asserts one revision remains.

## Consequences

- One click per file instead of one per revision; N revisions cost N API
  calls (bounded by the history size), acceptable for a small instance.
- The deletion is irreversible from the interface; an admin can still
  undelete a revision through `Special:Undelete` (the files stay in the
  archive until suppressed).
- Suppressed/oversight revisions are not returned by `imageinfo` and are
  left untouched.
- No schema, LocalSettings, vocabulary or seed change; deploy = extension
  rsync + php-fpm restart + message-blob purge (new i18n) + parser-cache
  purge.

## References

- `extensions/EmbeddableContent/resources/filepage.js`
  (`wireDeleteAllVersions`)
- `extensions/EmbeddableContent/includes/Hooks.php` (NS_FILE branch:
  `wbFileCanDeleteVersions`)
- `extensions/EmbeddableContent/extension.json`
  (`ext.embeddableContent.filepage` dependencies/messages)
- `tests/e2e/run_media_ux_e2e.mjs`
