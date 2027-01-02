# Decision: icon-only core page-action and tools controls

- **Status**: accepted (2027-01-02). Owner: ronzz.org.
- **Follow-up** to `section-icon-toolbar-and-attribution-popup.md` (the Codex
  icon language and the tracked core-button mapping).

## Context

The core Vector 2022 page actions and page tools (Edit, View history, Move,
Delete, Protect, What links here, Related changes, Printable version, Page
information, Cite this page) were plain text links, while the house section
toolbar already uses Codex icon-only controls with a hover tooltip. The
previous ADR deferred the core-button icons; this decision implements the
proposed mapping.

The instance's core page actions live in Vector 2022's stable link ids:
`#p-views` (`#ca-edit` / `#ca-viewsource`, `#ca-history`), the More-menu
mirrors cloned by Vector into `#p-cactions` (`#ca-more-edit`,
`#ca-more-viewsource`, `#ca-more-history`), the actions
(`#ca-move`, `#ca-delete`, `#ca-protect` / `#ca-unprotect`), and the Tools
menu `#p-tb` (`#t-whatlinkshere`, `#t-recentchangeslinked`, `#t-print`,
`#t-info`, `#t-cite`). Core gives the tabs/tools links a localized `title`
tooltip already, but the More-menu mirrors are cloned without one.

## Decision

### 1. Icon-only masks keyed on core link ids (CSS + tiny progressive JS)

- `resources/pageactions.css` turns each mapped core link into an icon-only
  control, scoped to `html.wb-core-action-icons body.skin-vector-2022`:
  the label `<span>` is visually hidden (clip/1px, **not** `display: none`,
  so the accessible name and the localized text remain in the DOM), the
  glyph is drawn on the link's `::before` from the generated
  `--wb-icon-*` variables, and the link/hover box uses the Codex theme tokens
  (`--color-progressive`, `--background-color-interactive-subtle`).
- `resources/pageactions.js` (small, progressive) fills the missing `title`
  tooltip from the link's own label text (the More-menu mirrors), keeps an
  existing core `title` untouched, and only then adds the
  `wb-core-action-icons` root class. Without JS (or if the module fails) the
  plain text labels remain visible — no markup or core `SkinTemplate`
  changes.
- The mapping:
  Edit / View source → `edit` (reuses the existing icon);
  View history → `history`;
  Move → `move`;
  Delete → `trash` (existing);
  Protect / Unprotect → `lock` / `unlock`;
  What links here → `link`;
  Related changes → `recentChanges` (LTR/RTL pair);
  Printable version → `printer`;
  Page information → `info`;
  Cite this page → `reference` (flipped in RTL).
- The **Watch star is untouched**: core Vector already renders
  `#ca-watch` / `#ca-unwatch` as an icon (its `.mw-watchlink` star), so no
  mask or rule targets it.
- **Cite this page** is a dormant selector only: `CiteThisPage` is not
  loaded on the instance, and the house "Copy citation" title-toolbar button
  (`contentpagetoolbar.js` → `citationPopup`, `wbCitePage`) already covers
  citation copying. If the extension is enabled later, the selector is
  already styled.
- The module loads on `vector-2022` only (`Hooks::wireCoreActionIcons`),
  desktop target.

### 2. Generated icon-mask stylesheet

- `tools/build_icon_masks.py` reads a manifest (`.wb-icon-<name>` class,
  vendored SVG stem, optional RTL SVG stem, flip-in-RTL flag) and generates
  `resources/icons.css`: `:root` custom properties `--wb-icon-<name>` holding
  the percent-encoded SVG data URI plus `.wb-icon-<name>` mask classes. The
  custom properties are what `pageactions.css` (and any future pseudo-element
  mask) consumes; the classes keep the existing span-based consumers
  (`sectionactions`, `mediaviewer`) working.
- `--check` verifies the committed file is current; CI runs it in the unit
  job and `tools/tests/test_build_icon_masks.py` locks the same parity.

## Consequences

- Deploy (after merge/CI): extension rsync + php-fpm restart only — no
  vocabulary, seed, config map, message or parser-cache work.
- The icon-only controls are scoped under the JS-added root class, so
  no-JS/JS-failure keeps the readable labels.
- Unmapped core tabs (Read/View, Copy URL, namespace/talk tabs) keep their
  text labels; in the tab row an unmapped text tab sits beside the icon-only
  mapped tabs (as specified by the mapping).
- `themeTokensTest` audits `pageactions.css`; the generated `icons.css`
  carries no colour literals (masks are `currentColor`).

## References

- `tools/build_icon_masks.py`, `tools/tests/test_build_icon_masks.py`,
  `extensions/LibreScienceTools/resources/codex-icons/README.md`
- `extensions/LibreScienceTools/resources/icons.css`,
  `pageactions.css`, `pageactions.js`
- `extensions/LibreScienceTools/extension.json` (module
  `ext.libreScienceTools.pageactions`), `includes/Hooks.php`
  (`wireCoreActionIcons`)
- tests: `tests/Unit/IconMasksTest.php`,
  `tests/Unit/ResourceModuleDependenciesTest.php`,
  `tests/Unit/ThemeTokensTest.php`,
  `tests/e2e/run_core_action_icons_ux_e2e.mjs`
  (catalogue key `core_action_icons_ux`)
