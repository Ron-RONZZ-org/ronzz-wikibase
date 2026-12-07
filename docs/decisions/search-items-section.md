# Decision: surface Wikibase items in Special:Search

- **Status**: Accepted (Oct 2026)
- **Scope**: `wikibase.ronzz.org` — the site search box / `Special:Search`
- **Decider**: Rongzhou (`ron@ronzz.org`)

## Context

Searching `Ring` in the site search box did not show **Q2204** (`2.2: Rings
(Webpage)`), even though its label contains the term.

Two independent limits caused this:

1. **Core SearchMySQL indexes page text only.** `Item:` pages carry no page
   text, so item labels never enter the normal text index. The Item namespace
   is not in the default search set, and adding it would not help — there is
   nothing to index.
2. **`wbsearchentities` is prefix-only.** The term store has the label, but
   the API matches exact/prefix. `search=Rings` returns nothing because the
   label starts with `2.2: `; `search=Ring` finds the exact-label `Q2163`
   but not `Q2204`.

The instance already has a CONTAINS search over the Wikibase term store
(`action=entitysearch`) used by the entity comboboxes. Verified live:
`action=entitysearch&search=Ring` returns `Q2204`.

## Decision

Append an **Items** section to `Special:Search`, backed by the same
CONTAINS search:

- Extract the term-store matching from `ApiEntitySearch` into the shared
  `Search\EntityTermSearch` service (read-only; same `wbt_*` SQL, case-
  insensitive `CONVERT(wbx_text USING utf8mb4)`, label + alias term types,
  configured language fallback). `action=entitysearch` delegates to it — no
  behaviour change for the comboboxes.
- `Hooks::onSpecialSearchResultsAppend` runs when:
  - the term is non-empty and this is not a prefix search;
  - the profile is `default`/`all`/empty, or the resolved namespace set
    includes Item, or it is the normal `advanced` landing page with no
    explicit `ns*` selection. The site search (a `fulltext=1` request with no
    profile) lands on `advanced`; showing the section there does not require
    the user to have ticked a namespace checkbox.
  A search restricted to an explicit namespace set without Item keeps core's
  results only.
- Render up to 10 items with label + description + a link to
  `Special:EntityPage/Q…`, reusing the core `.mw-search-result-heading` /
  `.searchresult` classes; a tiny `search.css` module adds the section
  spacing and list reset.
- No CirrusSearch/Elasticsearch: the term-store CONTAINS search is
  proportionate for this instance's size and is already the documented
  combobox path. CirrusSearch + WikibaseCirrusSearch remains the upgrade
  path if the instance grows.

## Consequences

- Searching a label fragment now finds the item even when the fragment is
  not a prefix (the reported `Ring` → Q2204 case).
- The Items section is additive: page-text results are unchanged, and a
  namespace-scoped search is not polluted with items.
- `action=entitysearch` and `Special:Search` share one matching
  implementation, so a future change cannot make them diverge.
- Tests: `tests/e2e/run_search_e2e.py` creates a scratch item whose label
  does not start with the search term, searches a mid-label fragment, and
  asserts the item link + `wb-search-items` markup; self-cleaning.

## References

- `extensions/EmbeddableContent/includes/Search/EntityTermSearch.php`
- `extensions/EmbeddableContent/includes/Api/ApiEntitySearch.php`
- `extensions/EmbeddableContent/includes/Hooks.php`
  (`onSpecialSearchResultsAppend`)
- `extensions/EmbeddableContent/resources/search.css`
- `tests/e2e/run_search_e2e.py`
- `docs/decisions/foss-software-page-split.md` (the `action=entitysearch`
  rationale)

## Follow-up (2026-10-21) — the on-type dropdown goes back to classic pages

Wikibase's `enableEntitySearchUI` (default `true`) replaces Vector 2022's
page-title typeahead with `action=wbsearchentities&type=item`: the dropdown
suggested entities only and never classic pages. The instance now sets
`$wgWBRepoSettings['enableEntitySearchUI'] = false` (dev config + production
LocalSettings), restoring core `action=opensearch` suggestions over the user's
search namespaces. Item pages do not appear there (their titles are
`Item:Q…`, which do not match labels), so the dropdown shows classic pages
only — exactly the requested split: entities remain in the Special:Search
"Items" section below the results, which is unaffected. Regression check:
`run_wiki_ux_e2e.mjs` types a page-title fragment and asserts a classic-page
suggestion, an `action=opensearch` request and the absence of
`wbsearchentities` requests.

### 2026-10-21 follow-up 2 — the skin's default client needs a custom module

Vector 2022's default typeahead client calls the REST search route
(`/rest.php/v1/search/title`). This wiki does not route `rest.php`: the
request falls through to the normal page controller and 404s
(`Rest.php/v1/search/title` rendered as a page), so with Wikibase's entity
client disabled the dropdown was stuck on "Loading search suggestions".
`ext.embeddableContent.searchclient` (`resources/searchclient/`) is now the
`searchModule` for Vector 2022 / Minerva via
`Hooks::onSkinPageReadyConfig`: it implements the Vector client interface
(`fetchByTitle`/`loadMore`) over `action=opensearch` for the reader's
`searchNs*` namespaces, minus the entity namespaces (`Item:`/`Property:`).
The module is lazy-loaded by the skin on focus; `loadMore` returns an empty
page (opensearch has no continuation). The E2E now also asserts the
`action=opensearch` request.

## Follow-up (2026-12) — ranked, description-aware Items search + typo fallback

The Items section (and the shared `EntityTermSearch` service) now:

- **matches item descriptions** as well as labels/aliases — the global search
  passes `includeDescriptions=true`; the Add* comboboxes keep labels + aliases
  only (`action=entitysearch`), so a description-only match does not pollute
  typeahead;
- **ranks the results** (`Search\SearchRank`): exact label > label prefix >
  label CONTAINS > alias exact/prefix/CONTAINS > description CONTAINS, then
  shorter labels, then alphabetical. The previous order was raw DB order;
- **falls back to a bounded typo-tolerant match** when the direct CONTAINS
  match finds nothing: candidate terms sharing the search's first character
  (≤ 500), scored by Levenshtein distance (≤ 1 for short terms, ≤ 2 otherwise),
  closest first.

The term-store fetch orders label/alias rows before description rows so the
bounded over-fetch cannot let description-only matches crowd out label
matches. `tests/e2e/run_search_e2e.py` now asserts the description match, the
prefix < contains < description ordering, and the typo fallback;
`tests/Unit/SearchRankTest.php` covers the scoring tiers.

Limits: this is still not BM25/Elasticsearch. The page-text results stay on
core `SearchMySQL` (no typo tolerance there); CirrusSearch + Elasticsearch
remains the upgrade path, but this host (11 GiB RAM, 556 MiB free, 3.4 GiB
swap used, 91% disk) cannot take another ~1.5–2 GB daemon without freeing
resources first.
