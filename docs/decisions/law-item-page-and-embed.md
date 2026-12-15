# Decision: law item preview + article/law attribution (shared attribution helper)

- **Status**: Accepted (Dec 15 2026)
- **Scope**: `wikibase.ronzz.org` — `EmbeddableContent` law items (`Item:` preview,
  `{{#content:}}`, `Special:Embed`/`action=embed`), shared attribution helper,
  section-control dependency + classic-page title toolbar
- **Decider**: Rongzhou (`ron@ronzz.org`)

## Context

A legal provision item (e.g. `Q4951`, Article 4 of the GDPR) is an
entity-only law item: it has no `Source:` page. Three gaps were reported:

1. Its `Item:` page rendered every property field as an empty edit box for
   logged-in users. The claims were **GUID-less** — the law-corpus writers
   (`LawItemWriter`, `createLawCourtItems.php`, `refreshLawProvisionItems.php`)
   called `EntityStore::saveEntity()` directly, bypassing ChangeOps. The
   entity-page client matches statement DOM to entity JSON by GUID, so a
   GUID-less statement never matched and rendered as an empty edit-mode row
   (the 2026-08-31 flow-services bug, hit again).
2. The `Item:` page did not show the content preview that quotation / math /
   code items get: `Hooks::contentKindForItem()` only checked
   `config->classIds()`, not `config->lawClass()`.
3. Internal `{{#content:}}` and external `Special:Embed`/`action=embed`
   surfaces omitted the source (which article of which law). Quotation
   attribution already existed in two duplicated PHP paths
   (`ContentPayload::quotationAttribution()` and
   `ContentRenderer::quotationAttributionWikitext()`), plus a third
   client-side copy in `contentformpreview.js`.

## Decision

1. **Statement GUIDs**: `LawItemWriter::save()` saves twice (first save assigns
   the item id, `StatementGuidAssigner::ensureGuids()` generates GUIDs, second
   save persists them); `ensureLegalIdentifier()`/`ensureLegislationNumber()`
   and `createLawCourtItems.php`/`refreshLawProvisionItems.php` call
   `ensureGuids()` before saving. Existing items are backfilled with
   `maintenance/assignStatementGuids.php --dry-run` → apply → `--verify`.
2. **Item preview**: `Hooks::contentKindForItem()` returns `law` when the
   item's `instance of` includes `config->lawClass()`; the Item page loads
   `ext.embeddableContent.contentpreview` like quotation/math/code.
3. **Shared attribution helper**: new `Content/Attribution.php`:
   - `quotationWikitext()` / `quotationDependencyIds()` resolve the
     `attributed to` / `source` provenance once for both `ContentPayload` and
     `ContentRenderer` (removing the duplicated resolver);
   - `law()` resolves the provision's `reference code` + `part of` parent law
     (label and `legal identifier`/`legislation number` key);
   - `lawWikitext()` joins the article and parent law with the same
     `ContentWikitext::quotationAttribution()` as quotations:
     `-Article 4, ''[[Special:Law/32016R0679/4|General Data Protection
     Regulation (GDPR)]]''`;
   - `lawSubpage()`/`lawTarget()` build the `Special:Law/<law_key>/<ref>`
     target (reference normalized like `LawStore::normalizeReference`).
   `ContentPayload` appends the line after the clause and all translations;
   `ContentRenderer` appends it in preview mode and renders the law source as
   the first footer part (`wb-embed-law-source`) for the external embed.
   The client-side `-Author, ''Source''` / footer DOM shape is extracted to
   the shared `ext.embeddableContent.attribution` ResourceLoader module used
   by `contentformpreview.js`.
4. **Section controls + User: page toolbar**: `ext.embeddableContent.sectionactions`
   now depends on `ext.embeddableContent.mentioncontext` (without it
   `sectionactions.js`'s right-click `mentionContext.attach()` threw on
   pages that did not separately load `mentioncontext`, e.g. `User:`/`Help:`,
   so no per-section controls rendered), with a defensive guard in JS. The
   page-level title toolbar (`contentpagetoolbar.js`: Copy internal mention,
   Copy citation, print inline row) now loads on every classic article page
   (`isClassicArticleTitle`), not only `isContentPage()`; `wbPrintToolbar`
   uses the inline `content` surface there too.

## Consequences

- Law item `Item:` pages render statements normally and show the preview
  below the toolbar.
- Legal provisions carry article + parent-law attribution on internal and
  external embeds and in preview; quotation behaviour is unchanged.
- One PHP attribution resolver (plus one shared JS renderer) instead of three
  drifting copies.
- Deploy: rsync `extensions/EmbeddableContent/` + `tests/e2e/`, restart
  php-fpm, purge messages/objectcache; run the GUID backfill and
  `refreshLinks --category="Redirects connected to a Wikibase item"` (the
  latter needs the Wikibase fork patch deployed — see
  `wikibase-fork.md`).
