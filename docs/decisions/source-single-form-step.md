# Decision: one form step for source content (content step merged, provenance, fetch-abstract button)

- **Status**: Accepted (Jan 2027)
- **Scope**: `librescience.org` — `Special:AddSource` / `Special:AddPerson`
  (and `Special:UpdateSource` abstract provenance), the classic `Source:` /
  `Person:` pages, `action=addsource` (`keywords` / `keywordsProvenance`),
  new `action=sourceabstract`
- **Decider**: Rongzhou (`ron@ronzz.org`)

## Context

After the abstract became a monolingual-text statement (#356), the
scholarly-article flow carried the abstract in two places: the review form's
language+text cloner and the still-systematic content step (which edited the
source-language row). Every other class still had a separate fetched-content
review step (`/review/<i>/content`, `/manual/content`) for page prose
(summary, keywords, intro, lyrics, plot, biography).

## Decision

1. **Every Add* flow has ONE editable form step.** The separate content step
   is removed (`executeContent`, `executeManualContent`, `onContentSubmit`,
   `contentFieldSpecs`, `contentKeys`, `recordHasContent`,
   `applyContentFields`, `contentStepTitle`, `contentStepLegend`, and the
   `/review/<i>/content` and `/manual/content` routes).
2. **Page prose lives on the main form** — `Spec\ContentFieldMap` is the one
   class→field map (`scholarlyArticle`: keywords; `book`: summary + keywords;
   `song`: intro + lyrics; `film`: intro + plot; `webpage`: summary +
   keywords; `website` / `youtubeChannel`: intro; `video` / `youtubeVideo`:
   keywords; Person: biography). `Fields\ContentProseFields` builds the
   textarea + provenance controls; fields are always present on the Add
   review/manual form (prefilled from the harvest). Update* forms do **not**
   edit page prose. `SourcePageSkeleton` unchanged (empty → no section).
3. **Webpage Summary comes from the page description** — the URL-first
   metadata maps `description` onto the webpage's `summary` content field
   too (blank description leaves it blank); the item description keeps it as
   before. URL-first metadata provenance is kind `url` with the fetched URL.
4. **Provenance is exposed and editable** (`Spec\ContentProvenance`):
   - The stored value is a known provider key (`openalex`, `crossref`,
     `wikipedia`; legacy `site` recognised on read), an http(s) URL, or a
     short single-line free text (≤ 200 chars).
   - The abstract's `content source` qualifier stores it per language row
     (row key renamed `source` → `provenance`; API row schema carries
     `provenance`); page-prose attribution stores it in
     `record['contentSources'][key]`.
   - Forms collect a KIND select (none / OpenAlex / Crossref / Wikipedia /
     URL / other) + a detail field (URL or text, shown only for url/other).
     Labels: "Abstract provenance" on the cloner rows, "<Field> provenance"
     for the page-prose fields.
   - `ContentProvenance::applyFormFields()` composes the page-prose fields
     into `contentSources` before `beforeCreate`; a blank kind writes no
     provenance.
   - **Blank provenance on update removes the qualifier** — the row's
     provenance is authoritative; the previous "preserve when text unchanged"
     fallback is gone (both `SourceFlowService::applyAbstractUpdate` and
     `SpecialUpdateSource::addExtraUpdateStatements`).
   - Attribution rendering (`SourcePageSkeleton`, the base `attributed()`,
     `ParserFunctions\SourceAbstract`) renders known keys with the existing
     messages, a URL as a link, and free text escaped (wikitext `<nowiki>`).
5. **Abstract fetch** — the pick-time OpenAlex/Crossref harvest stays and
   prefills the abstract cloner + keywords. For a DOI / OpenAlex id typed for
   the first time on the review/manual form, a **Fetch abstract** button
   (`resources/abstractfetch.js`) appears when either field is non-empty and
   calls the new login-gated read-only `action=sourceabstract`
   (`Api\ApiSourceAbstract`, ProviderClient-backed) returning
   `{abstract, keywords, source}`. It fills the abstract cloner's first
   empty row (asking before overwriting different text), the keywords
   textarea, and the provenance kinds to the returned provider.
6. **Keywords API fields** — `keywords` (page prose, the `== Key words ==`
   section) and `keywordsProvenance` are exposed on `action=addsource` for
   `scholarly-article`, `book`, `webpage`, `video`, `youtube-video`
   (`SourceFieldMap`, contract re-emitted). `ApiAddSource` maps
   `keywordsProvenance` into `contentSources['keywords']`.

## Tests

- Unit: `ContentProvenanceTest`, `ContentFieldMapTest`, updated
  `AbstractValueTest` / `SourceFlowServiceTest` / `SourcePageSkeletonTest`,
  `FieldMapTest` keywords exposure, field-contract re-emit.
- E2E (`run_pages_e2e.py`): scholarly-article review form (abstract cloner +
  keywords + provenance + fetch button, no content step), manual abstract
  cloner + keywords, book manual summary, `action=sourceabstract` API,
  webpage/website URL-first content fields + provenance, `keywords` API
  parity.

## Deploy

Extension rsync + php-fpm restart + message-bypass/objectcache purge +
parser-cache purge (attribution rendering changed). No vocabulary or seed
change; contract file re-emitted (refresh the MCP server's pinned copy).
