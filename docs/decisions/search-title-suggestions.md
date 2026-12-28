# Decision: partial-title typing suggestions for the search bars

- **Status**: Accepted (2026-12-28)
- **Scope**: `librescience.org` — Vector 2022 / Minerva search typeahead and
  the Portal home-page / `Special:Browse` search form
- **Decider**: Rongzhou (`ron@ronzz.org`)
- **Related**: `search-items-section.md`, `public-portal.md`

## Context

The main search typeahead (`ext.embeddableContent.searchclient`, overriding
Vector's search client) called core `action=opensearch`, which only suggests
PREFIX matches: typing "entropy" returned nothing even though pages such as
`Thermodynamic entropy` and `Shannon information entropy` exist. The Portal
home search box had no typing suggestions at all.

## Decision

1. **New API module `action=titlesuggest`** (EmbeddableContent,
   `Api\ApiTitleSuggest` + `Search\TitleSuggestionSearch`): case-insensitive
   `LIKE '%term%'` over `page_title` in the requested namespaces
   (`CONVERT(... USING utf8mb4)`, escaped `%`/`_`), capped scan (300 rows),
   read-permission filtered (`PermissionManager::userCan('read')`), entity
   namespaces (`Item:`/`Property:`) excluded, ranked by the pure
   `Search\TitleSuggestionRanker` (exact > prefix > contains, earlier match
   position, shorter title, alphabetical).
2. **Search client** (`resources/searchclient/searchClient.js`) calls
   `action=titlesuggest` instead of `action=opensearch`; it passes the
   reader's `searchNs*` namespaces (entity namespaces excluded) and maps
   `{title, url}` to the Vector search-client result shape.
3. **Portal search form** (`extensions/Portal/resources/searchsuggest.js`,
   module `ext.portal.searchsuggest`, loaded by `{{#portal-home:}}` and
   `Special:Browse`) wires the same API to `.wb-portal-search-input` with an
   accessible listbox (ArrowUp/ArrowDown/Enter/Escape), styled with the
   existing Portal/Codex tokens.

## Consequences

- Typing any substring of a title suggests matching pages; namespace and
  read-permission gates still hold (gated namespaces never appear).
- No new dependencies; pure ranking is unit-tested
  (`TitleSuggestionRankerTest`), the API is covered by `run_search_e2e.py`.
- Client-side JS + one new API module; deploy = extension rsync + php-fpm
  restart.
