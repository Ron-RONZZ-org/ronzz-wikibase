# Decision: icon section toolbars, LLM-context submenu, add-above, and the attribution requirement

- **Status**: accepted (2027-01-02). Owner: ronzz.org.
- **Supersedes** the *rendering* of the per-section controls in
  `section-controls-and-editor.md` §1 (the `[ ]` bracket-pair text controls)
  and `section-controls-editpage-editor.md` §3 (the explicit-anchor rule is
  unchanged; only how the controls are drawn changes). The append/delete
  actions and the core-`EditPage` parity stand.

## Context

The per-section controls were text links in `[ ]` brackets next to the core
`[edit]` link: `[edit] [Copy internal mention] [Copy URL] [Add section below]
[Delete section]`. They crowded the heading line, hard-coded bracket markup,
and had no icon language. The image fullscreen viewer's attribution card
(shown on right-click) listed the credit line but gave no indication whether
the licence requires attribution, no copy button, and no warning for
proprietary/unknown licences.

## Decision

### 1. Icon section toolbars (Codex icons)

- The full `@wikimedia/codex-icons` v2.9.0 set (MIT) is vendored under
  `extensions/LibreScienceTools/resources/codex-icons/` (images + JSON path
  map + LICENSE) for future use; `resources/icons.css` exposes the masks used
  today (`.wb-icon-edit`, `.wb-icon-copy`, `.wb-icon-add`, `.wb-icon-trash`)
  as `currentColor` CSS masks, so they follow the Codex Light/Dark theme.
- `resources/sectionactions.js` renders, inside each `.mw-editsection`:
  - the core `[edit]` link transformed to a **pencil** icon (href/title kept,
    bracket spans removed);
  - a **copy** icon dropdown: Copy internal mention, Copy URL, Copy LLM
    context ▸;
  - a **+** icon dropdown: Add section above, Add section below;
  - a **trash** icon link: Delete section.
- The section-level copy-mentioned control no longer attaches the right-click
  "Capitalise first letter" menu; that remains on the page-level title
  toolbar (`contentpagetoolbar.js`) and `mention.js` only.
- Styles live in `resources/sectionactions.css` (theme tokens, audited by
  `ThemeTokensTest`); the old `.wb-section-action*` rules were removed from
  `gadget.css`.

### 2. Section-scoped Copy LLM context

- `llmcontext.js` exports `copyOption(key, url)` and `withToken(url)`; the
  page-level dropdown and the section flyout share them.
- The section flyout (hover to the right of the copy dropdown) offers the
  page-level options: Link only / Full text / Prompt snippet.
- Its target is the page's own wikitext section:
  `…?action=raw&templates=expand&section=<n>` (token appended when the page
  needs one). This is also the section content on `Source:` pages (whose
  page-level copy points at the raw source file instead).

### 3. Add section above

- `?action=appendsection&wbsection=<n>&wbplacement=above` inserts the typed
  block **before** the target section heading (`Spec\AppendSectionText::
  prepend()`), through the same `AppendSectionEditPage` core-`EditPage`
  surface (preview remains section-scoped). `wbplacement` defaults to
  `below`; `AppendSectionAction`/`AppendSectionEditPage` carry it across the
  POST and label the flow "Add section above".

### 4. Attribution requirement + viewer card

- New vocabulary property **`need attribution`** (string marker `yes`; no
  boolean datatype exists in Wikibase — verified via `Special:ListDatatypes`).
  The `preseed.csv` `attribution` column flags licence rows (all CC BY*,
  GPL/LGPL/AGPL/FDL, MIT/Apache/BSD/MPL/ISC/zlib/Boost/Artistic/EPL/CDDL/
  EUPL/ODbL, and Proprietary/All rights reserved); the seed writes the marker
  claim idempotently; `config_builder.py` emits `needAttributionProperty` and
  `LibreScienceToolsConfig::needAttributionPropertyId()` reads it.
- `Spec\AttributionRequirement::resolve()` (pure) computes
  `required`/`optional` and `licenseWarning`:
  - optional → an open licence is recorded and none is flagged
    `need attribution`;
  - required → otherwise (no licence, no open licence, or any flagged);
  - warning → no licence recorded or none of the licences is an open licence
    (so the warning always accompanies the required statement).
- `Media\ImageCredit::creditLinesFor()` resolves each licence item's marker
  and open-licence status and `Hooks::wireEmbeddedMediaOpenLinks()` adds
  `attribution` and `licenseWarning` to the `wbEmbeddedFiles` map.
- The viewer's right-click card now shows, in order: the requirement line
  ("You must attribute the author" / "You can attribute the author"), a red
  warning banner for proprietary/unknown licences (translated; English text
  "This image is shared under proprietary or an unknown license. With some
  exceptions, you need permission from the original author to share it
  publicly outside Libre Science."), an "Attribution" row with a Copy
  attribution icon button (copies the plain-text credit line), the credit
  line, and the Licensing / File page links.

## Consequences

- Deploy (after merge/CI): extension rsync + php-fpm restart; `importVocabulary.php
  --type=property` (new `need attribution` property); seed preseed re-run to
  add the marker claims to existing licence items; regenerate the config map
  (`needAttributionProperty`); message/objectcache purge; parser-cache purge
  so pages pick up the new `wbEmbeddedFiles` fields.
- `wbEmbeddedFiles` entries grow `attribution` / `licenseWarning`; the
  attribution card is dark-viewer chrome (like the rest of the viewer).
- No core-button icon change is bundled here; the proposed mapping (Edit →
  pencil, View history → history, Watch → star/unstar, Move → move, Delete →
  trash, Protect → lock/unlock, What links here → link, Related changes →
  recent-changes, Printable version → printer, Page information → info, Cite
  this page → reference) is implemented as a follow-up in
  `core-action-icons.md` (Watch stays core Vector's star; Cite this page is a
  dormant selector).

## References

- `extensions/LibreScienceTools/resources/codex-icons/`, `icons.css`,
  `sectionactions.js`, `sectionactions.css`, `llmcontext.js`,
  `mediaviewer.js`, `mediaviewer.css`
- `includes/Spec/AttributionRequirement.php`, `includes/Spec/AppendSectionText.php`,
  `includes/Media/ImageCredit.php`, `includes/Action/AppendSection{Action,EditPage}.php`,
  `includes/Hooks.php`
- `extensions/LibreScienceTools/manifests/{properties,preseed}.csv`,
  `seed/{manifest_loader,seed_instance,config_builder}.py`
- tests: `tests/Unit/Spec/AttributionRequirementTest.php`,
  `AppendSectionTextTest.php`, `tests/e2e/run_wiki_ux_e2e.mjs`,
  `run_section_actions_e2e.py`, `run_imagefacts_e2e.py`
