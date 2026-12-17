# Public portal: home page, category browser, page icons

Status: accepted (RonzzWikiBase public début prep, Forgejo issue #11).

## Context

RonzzWikiBase (wikibase.ronzz.org) is preparing its public début. The wiki has
247 categories, most without a category page and 105 with no parent, and the
default `Main Page` is a short list of links. Anonymous visitors see the
Vector 2022 Appearance panel pinned, while Page tools is already unpinned
(logged-in only feature) but remains in the header dropdown.

The requirements:

- anonymous Vector 2022 defaults: Appearance unpinned to the header icon,
  Contents stays pinned; Page tools stays accessible (unpinned);
- a home page with a search bar, random "May we suggest" main-namespace
  suggestions, "I am feeling lucky", and "Browse by category" (no languages
  section — the wiki is mostly English);
- a category browser: global search bar at the top, top-level categories are
  those with no parent, square tiles with SVG icon + name, drill-down into
  subcategories and pages, recursively;
- an optional icon/title image per category/page, using uploaded SVG files
  or `Module:Icon` names; pages default to the literally first image in the
  article.

## Decision

### Extension boundary

New standalone house extension **`extensions/Portal/`** (pattern:
ThemeToggle/Animations), not a bolt-on inside EmbeddableContent. It has its
own `AGENTS.md`, unit tests and E2E suite.

### Browse model

- `Special:Browse` is server-rendered:
  - root = categories with no parent category (`categorylinks` where the
    child page is in the Category namespace), excluding hidden categories
    (`__HIDDENCAT__` → `page_props.hiddencat`) and empty categories;
  - a category view lists its parent links, subcategories as tiles and pages
    as cards, with limit/offset pagination and the search form always at top.
- **Listing scope**: every readable namespace except gated ones. Permission
  filtering uses `PermissionManager::userCan('read', …)` per title, so
  `RonzzIT:`/`RonzzInt:` and any future gated namespace never leak.
- Search reuses core `Special:Search` (`search=` GET form); no new search
  backend.
- Categories are curated on-wiki: maintenance/tracking categories and entity
  buckets are marked hidden with `__HIDDENCAT__`; topic categories get parent
  links so the browse root is a small domain set. Category clean-up is an
  on-wiki content pass tracked by `tools/category_audit.py`.

### Icons

- `{{#page-icon:File:Name.svg}}` and `{{#page-icon:proof}}` (Module:Icon
  name) set the `wb_page_icon` page property via `ParserOutput::setPageProperty`.
- Content pages without an explicit icon get the literally first existing
  `File:` image from `ParserOutput`'s media link list (parse order), also via
  `wb_page_icon`. Categories have no automatic fallback.
- The icon catalog is read from `Module:Icon/data` (JSON content model,
  `mw.loadJsonData`) when present, else parsed from the legacy `Module:Icon`
  Lua `PATHS`/`ALT` tables. Adding/changing an icon remains a wiki edit.
- Renderer validates path data (`[0-9A-Za-z.,+\-\s]`), renders uploaded files
  as thumbnails and named icons as inline SVG (`currentColor`); fallback is a
  built-in folder icon.
- Existing content pages need a one-off `backfillPageIcons.php` pass (fresh
  parse + `LinksUpdate`) to populate `wb_page_icon`.

### Home page

- `Main Page` stays an editable wiki page calling `{{#portal-home:}}`.
- Renders the search form, "I am feeling lucky" (`Special:Random`), "Browse
  by category" (`Special:Browse`) and "May we suggest".
- Suggestions are loaded client-side with `generator=random`
  (`grnnamespace=0`, limit 6) and `prop=pageprops|info`; file icons are
  resolved in a second batched `imageinfo` call. The home page stays
  parser-cacheable and suggestions vary per visit.
- The home widget supplies the `RonzzWikiBase` heading; the wiki page title
  is hidden on the main page via `.wb-portal-main-page` CSS.

### Anonymous Vector 2022

- `$wgDefaultUserOptions['vector-appearance-pinned'] = 0` in
  `LocalSettings.php` (and `dev/config/Extensions.php`): Vector renders the
  Appearance menu in the header (unpinned) and keeps Contents pinned. Users
  can still re-pin via the Appearance menu; saved preferences are respected.
- Page tools stays accessible: anonymous users already cannot pin Page tools
  (the feature requires a logged-in user) and use the header dropdown; the
  extension does not hide it.
- `BeforePageDisplay` adds `wb-anon` on `<html>` for anonymous views (and
  `wb-portal-main-page` on the main page). No JS is required for the skin
  defaults.

## Consequences / tradeoffs

- Server-rendered browse pages are cacheless Special pages; category queries
  hit the replica DB per view. Category sizes are small (hundreds of pages)
  and the root list is cached per request; pagination bounds large categories.
- Page props are parser-derived: existing pages need the backfill pass after
  deploy, and further edits update the icon automatically.
- Category clean-up is content work, reviewed via the audit report and
  applied in batches through the MediaWiki API (no direct SQL).
- The appearance default applies to all users without a saved preference
  (including new accounts); existing logged-in preferences are unchanged.
