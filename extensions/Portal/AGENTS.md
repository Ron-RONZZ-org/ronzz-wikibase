# AGENTS.md — Portal

## Purpose

`extensions/Portal` provides the Libre Science public surfaces:

- **Home page**: `{{#portal-home:}}` (site logo from `$wgLogos` above the
  enlarged title, search bar, "I am feeling lucky", "Browse by category",
  client-side "May we suggest" random main-namespace pages).
- **`Special:Browse`**: category browser — root categories are categories not
  belonging to any other category (hidden and empty categories excluded);
  subcategories are square tiles, pages are cards, with a breadcrumb, parent
  links, pagination and a global search form at the top.
- **Page/category icons**: `{{#page-icon:File:Name.svg}}` or
  `{{#page-icon:icon-name}}` stores the `wb_page_icon` page property.
  Content pages with no explicit icon fall back to the literally first `File:`
  image in the parsed article. Icons come from uploaded files or the on-wiki
  `Module:Icon` catalog (see `IconCatalog`).
- **Anonymous Vector 2022 default** (via config in `LocalSettings.php`):
  `$wgDefaultUserOptions['vector-appearance-pinned'] = 0` unpins Appearance
  to the header icon while Contents stays pinned and Page tools remains
  accessible in the header dropdown. The hook adds the `wb-anon` class on
  `<html>` for anonymous views and `wb-portal-main-page` on the main page.

## How it works

- `resources/searchsuggest.js` (module `ext.portal.searchsuggest`, loaded
  by `{{#portal-home:}}` and `Special:Browse`) wires `action=titlesuggest`
  (LibreScienceTools) to `.wb-portal-search-input` as an accessible listbox
  (partial-title suggestions, exact > prefix > contains).
- `src/Hooks.php` registers `pageicon`/`portalhome` parser functions, runs
  `PageIcon::applyDefaultImage()` on `ParserAfterTidy`, and sets the html/body
  classes in `BeforePageDisplay`.
- `src/PageIcon.php` stores `wb_page_icon` in page props. Values are either a
  canonical `File:<dbkey>` or a catalog icon name. The auto fallback only
  applies to content pages (not `Category:`), in ParserOutput media link order
  (literally the first existing `File:` image).
- `src/IconCatalogParser.php` parses `Module:Icon/data` JSON or the legacy
  `Module:Icon` Lua `PATHS`/`ALT` tables. `src/IconCatalog.php` reads the wiki
  page once per request. The module stays the single wiki-editable source of
  truth; no deploy is needed to add/change an icon.
- `src/IconResolver.php` renders an icon value as an `<img>` (uploaded file,
  via `createThumb`) or inline `<svg>` (catalog/fallback) with validated path
  data only.
- `src/CategoryRepository.php` queries the replica DB (`category`,
  `categorylinks`, `page`, `page_props`) for roots/members/icons.
- `src/SpecialBrowse.php` filters page members with
  `PermissionManager::userCan('read', …)` so gated namespaces
  (`RonzzIT:`/`RonzzInt:`) never leak; it returns an error for invalid
  categories.
- `src/HomeRenderer.php` + `resources/home.js` render the home widget and
  fetch random suggestions client-side (`generator=random`, NS0) so the page
  remains parser-cacheable.
- `maintenance/backfillPageIcons.php` reparses content pages and runs a
  `LinksUpdate` to backfill `wb_page_icon` for pre-existing pages (`--dry-run`
  lists changes without writing; the default writes only changed props).

## Constraints

- Pure classes (`PortalHtml`, `CategoryTree`, `IconCatalogParser`) must stay
  free of MediaWiki imports for the pure-PHP unit suite.
- Icon path data is validated (`[0-9A-Za-z.,+\-\s]` only) before entering an
  SVG attribute — never relax this without escaping.
- Do not rely on direct SQL for writes; the repository is read-only.
- Page/category icons are page properties (`wb_page_icon`), not Wikibase
  statements; categories have no items.
- CSS colours use Codex theme tokens with light-mode fallbacks (guarded by
  `ThemeTokensTest`).
- All user-supplied labels/URLs are escaped in `PortalHtml` / must be escaped
  when building HTML.

## Tests

- `tests/Unit/PortalIconCatalogTest.php`, `PortalCategoryTreeTest.php`,
  `PortalHtmlTest.php` — pure PHP helpers.
- `tests/e2e/run_portal_e2e.py` — anonymous home/browse/icon/gated/Vector
  checks and a scratch category hierarchy (self-cleaning; needs edit, upload
  and delete rights).

## Deployment

`wfLoadExtension( 'Portal' );` in `LocalSettings.php` (and
`dev/config/Extensions.php` for CI parity), plus
`$wgDefaultUserOptions['vector-appearance-pinned'] = 0;`.
After deploying, run `maintenance/run.php
extensions/Portal/maintenance/backfillPageIcons.php --dry-run`, then without
`--dry-run` to populate default icons for existing content pages.
