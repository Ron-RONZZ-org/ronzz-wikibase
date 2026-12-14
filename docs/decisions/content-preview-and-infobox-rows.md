# Decision: Content-item preview, wikitext Note preview, conditional infobox rows, Person quotations

- **Status**: Accepted (Oct 5 2026)
- **Scope**: `wikibase.ronzz.org` — the EmbeddableContent extension
  (AddMath preview, Item: pages, the classic-page infobox templates,
  `Special:QuotationsOf`) and the on-wiki infobox templates
- **Decider**: Rongzhou (`ron@ronzz.org`)

## Context

Four related gaps / requests:

1. **`Special:AddMath` Note preview did not render wikitext.** The Note is
   stored as full wikitext and rendered as such on the real page
   (`ContentWikitext::math` → the parser; `RichTextRenderer` on the embed
   surfaces), but the client-side live preview (`resources/contentformpreview.js`)
   rendered it as **plain text with inline `$…$` KaTeX only** — links,
   emphasis, `[[File:…]]` and templates showed literally.
2. **Content items had no rendered preview on their Item page.**
   Quotation / math / code-snippet items carry NO classic page; the Item
   page showed only the statements, so a reader had to copy the embed code
   to see the actual content.
3. **Infoboxes showed labelled empty rows.** The classic-page templates
   (`Template:Person`, `Collective`, `FOSS/Infobox`, `Software/Infobox`, and
   every Source per-class template) are plain wikitables whose data rows are
   `| Label || {{#statements:property}}`. A property with no statement renders
   an empty cell — the row stays visible with its label and a blank value.
4. **Person: pages had no "Quotations" row.** The Source: pages auto-link
   their quotations through `{{#quotations-of:}}` (the `source` statement),
   but a person has no equivalent row (quotations link to them through
   `attributed to`).

The empty-row hiding is constrained by the instance: **ParserFunctions'
`#if` is NOT installed**, so the existing house pattern is a parser function
that emits a complete row conditionally (`{{#quotations-of:}}`,
`{{#child-items-of:}}`).

## Decision

### 1. The AddMath Note preview renders wikitext through `action=parse`

`resources/contentformpreview.js` now renders the Note by calling the MediaWiki parse
API (`action=parse`, `contentmodel=wikitext`) and injecting the returned HTML,
then typesetting the inline `$…$` segments over the parsed text nodes with the
same vendored KaTeX (SimpleMathJax does not run inside the preview). A
latest-wins sequence guard discards stale responses; any failure degrades to
the previous plain-text rendering — the preview never goes blank.

### 1b. The live preview is shared by all three content forms (2026-12)

The AddMath live preview (`resources/addmath.js`) is now the shared
`resources/contentformpreview.js` (module
`ext.embeddableContent.contentformpreview`), loaded on **Add/Update Math,
Quotation and CodeSnippet**. It renders by kind — KaTeX for math (with the
pre/post notes), a parsed blockquote for a quotation, a
highlight.js-highlighted `<pre>` for code — and appends the item's
**attributed-to / source** labels: the embed footer shape for math/code, the
`-Author, ''Source''` line for a quotation. The ids come from the form's
entity comboboxes, resolved through `action=wbgetentities` (labels, and the
source's classic page as a link; an unknown id falls back to the id). This
closes the gap between the live preview and the saved item's render; the
Item-page / Add-more preview already showed the provenance.

### 2. A content item's Item: page renders the embed fragment below the toolbar

`Hooks::onBeforePageDisplay`'s Item branch detects the content kind
(quotation / math / code-snippet — the same instance-of scan
`updateTargetForItem` uses) and loads the new
`ext.embeddableContent.contentpreview` module with `wbContentPreviewItem`.
`resources/contentpreview.js` fetches `action=embed&entity=Q…&output=html`
(the exact framed fragment the embed surfaces render), injects it into a
`.wb-content-preview` container directly below the `.wb-embed-toolbar` row,
and fires `ext.embeddableContent.embedContentAdded` so `math.js` / `code.js`
(re-)render the injected KaTeX / highlighted code. The toolbar ordering is
order-independent through the shared `toolbar.getRow()` primitive: it
creates-or-reuses the `.wb-embed-toolbar` row and both it and the preview are
inserted **inside `#bodyContent`, immediately before `#mw-content-text`** —
below the whole page-title chrome. **Superseded placements (2026-10-22)**:
the original code inserted after `#firstHeading`; Vector 2022 puts that h1
inside the flex `.vector-page-titlebar`, so the preview became a flex item
beside the title and a long expression squeezed the heading to one character
per line (the `Item:Q2274` report). A sibling of `#bodyContent` is equally
wrong — `main#content` is a CSS grid in Vector 2022, so an unplaced child
lands in the spare column and squeezes the content column (caught by the live
verification of the first fix). Do not reintroduce either form for these
block elements.

`math.js` / `code.js` now expose the re-render on the
`ext.embeddableContent.embedContentAdded` hook; `code.js` skips
already-highlighted elements so the re-fire is idempotent.

### 3. `{{#statement-row:Label|property}}` — the conditional infobox row

New parser function (`includes/ParserFunctions/StatementRow.php`, magic word
`statement-row`, en/fr/eo) — the `{{#quotations-of:}}` pattern for ordinary
infobox rows:

- resolves the page's sitelinked item (or an explicit third argument);
- resolves the property label through the **WikibaseClient property-label
  resolver** (the same one `{{#statements:}}` uses) — a `P…` id is accepted
  directly; the OSM keywords `osm-birth` / `osm-death` / `osm-jurisdiction`
  render the `{{#osm-place:}}` cell and check its backing config property
  (including the legal-text international marker);
- emits a **complete table row** `\n|-\n| Label || {{#statements:P…}}`
  (with `|from=Q…` for an explicit item) only when the item carries a
  statement for the property, and **nothing** otherwise;
- never hides data it cannot verify: a resolver failure fails OPEN (emits the
  row); an unknown property label (the row would be empty) hides it;
- registers the item as a parser-cache dependency.

The nested `{{#statements:}}` is expanded by the parser (a `noparse=false`
function return is `preprocessToDom`-ed — the `{{#content:}}` contract), so
the value formatting/linking is unchanged.

The image cell (`{{#item-image:}}`, a colspan row the template's
`logo`/`portrait` parameter may override) and the Access cell
(`{{#source-access:}}`, which renders a localized "N/A") are deliberately left
untouched.

### 4. Person: pages gain the "Quotations" row

- `QuotationFinder::findForPredicate()` generalizes the SPARQL query over the
  linking property; `findForSource()` is a wrapper, and
  `QuotationLookup::findByAuthor()` uses the `attributed to` provenance.
- New `{{#quotations-by:}}` parser function (magic word `quotations-by`,
  en/fr/eo) mirrors `{{#quotations-of:}}`, emitting `| Quotations || N` linked
  to `Special:QuotationsOf/<Qid>/author`.
- `Special:QuotationsOf` accepts the `<Qid>/author` subpage and lists
  quotations attributed to the item (mode-specific title/intro/back/none
  messages, en/fr/eo).
- `QuotationLookup::invalidateClassicPages()` (the renamed
  `invalidateSourcePages`) is called with the source **and** author ids by the
  content create/update paths, so the source's and the author's classic pages
  both refresh (the linked item's own revision does not change).

### 5. The Item-page preview refreshes after an edit (fix, 2026-10-06)

The embed cache key (`ContentRenderer::render`) was
`… : {revisionId} : …`, but callers that pass **no `rev`** — `action=embed`
(used by `contentpreview.js` on the Item page), oEmbed and `Special:Embed`
without `?rev` — built the fragment from the item's *latest* revision while
keying the cache at revision **`0`**. The entry was therefore never
invalidated by an edit and was served from the 30-day stash TTL, so the
Item-page preview kept showing the pre-edit content (the Q2039 math-snippet
report). `render()` now resolves the latest revision id when no explicit
`rev` is given and keys the cache on it, so a new revision naturally misses
the old entry. `{{#content:}}` (which reads statements directly) was already
unaffected. Regression: the `rich` E2E suite creates a math item without a
note, embeds it, adds the note (a new revision) and asserts the second embed
carries the note.

## Deployment

Two ordered steps:

1. **Extension deploy** — rsync the EmbeddableContent files, restart php-fpm,
   purge the parser cache (the new parser functions change output). No
   re-seed: no new properties/classes/config keys.
2. **Template migration** — the `{{#statement-row:}}` function must exist
   before the templates use it (an unknown function is a wikitext error), so
   `tools/rewrite_infobox_templates.py` rewrites the ~30 infobox templates
   (dry-run by default, `--apply` writes) and adds `{{#quotations-by:}}` to
   `Template:Person`. Then purge the affected pages' parser cache.

## Alternatives considered

- **Install ParserFunctions and use `#if` in the templates** — a new
  extension dependency, and every data row doubles the `{{#statements:}}`
  render (one for the test, one for the value); the house already hides
  conditional rows in parser functions.
- **A `ParserAfterTidy` DOM pass that strips empty rows** — server-side and
  template-independent, but implicit (applies to every wikitable on those
  namespaces) and harder to reason about than an explicit per-row call.
- **Client-side JS to hide empty rows** — no-JS readers keep the empty rows;
  the project favors server-side rendering.

## Consequences

- `Special:AddMath`'s Note preview and the real page agree (both wikitext).
- Content items are readable on their Item page without copying embed code.
- Infoboxes no longer show labelled empty rows; a row appears exactly when the
  item has data (and the `{{#quotations-by:}}` / `{{#quotations-of:}}` rows
  already behaved that way).
- The template migration is a one-off, idempotent, unit-tested tool; future
  templates use `{{#statement-row:}}` directly.

## Amendment (2026-12): immediate cache invalidation

`StatementRow` used to register the item as a parser-cache dependency only
on the branch that RENDERED the row. A row hidden because the item lacked
the property therefore left no dependency: adding the property later did not
invalidate the page until a manual purge.

- `registerCacheDependency()` now runs as soon as the item resolves, before
  the data check, so both "row shown" and "row hidden" pages are invalidated
  by an item edit.
- `Hooks::purgeStatementRowDependents()` runs from `PageSaveComplete` (the
  UI save path) AND `Hooks::onWikibaseChangeNotification()` (the repo-side
  hook fired for every entity save, including `wbcreateclaim`). The purge is
  scheduled with `DeferredUpdates::PRESEND`: the notification fires BEFORE
  the entity save is committed, and a synchronous `doPurge()` could let a
  parse in the same request re-cache the OLD row. It `doPurge()`s the item's
  `wikibase`-sitelinked classic page (the infobox consumer) and invalidates
  the `Item:Q` title (the template dependency registered by `StatementRow`).
- **Parser cache stays enabled** (amendment 2026-12-14): the earlier
  `ParserOutput::updateCacheExpiry( 0 )` fix disabled the parser cache for
  every page using `{{#statement-row:}}` — every classic infobox page — so
  every view re-parsed the whole page. The purge now deletes the parser-cache
  entry explicitly (`ParserCache::deleteOptionsKey()` on both the classic
  page and `Item:Q`) after the post-commit `doPurge()`. `doPurge()` /
  `Title::invalidateCache()` only bumps `page_touched`, which has 1-second
  granularity: an entry rendered in the same second as the touch has
  `cache_time == touched`, and `CacheTime::expired()` (`cache_time < touched`)
  keeps it fresh; the explicit delete is what makes the invalidation reliable
  (the same pattern as `UpdateExternalEntityFlow::purgeClassicPage` and
  `Action=imagefacts`).
- Verified by the parse-level `run_e2e.py` statement-row test, the
  `run_section_actions_e2e.py` claim add/remove cache-purge flow (CI), and on
  production (`Person:A. Miadonna`, Q4524): add ORCID → the row appears in
  0.42 s; remove → the row disappears in 0.38 s.
