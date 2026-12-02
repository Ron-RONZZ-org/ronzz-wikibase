# Law corpus v3 — EU in-force acts (English) and the search rewrite

**Status:** implemented. **Date:** 2026-12-02.
**Supersedes:** the "EU deferred" decision in `law-corpus-v2.md`.

## Context

v2 stored France only (LEGI, CONSTIT, CASS, JADE). The EU corpus was deferred
because the EUR-Lex Data Dump needs EU Login. The dump has now been obtained
(`LEG_EN_FMX_20261129_01_00.zip`) and the scope is **EU, English only**.

The survey of the dump changed the cost estimate:

| Fact | Value |
|---|---|
| Compressed / uncompressed | 4.1 GB / 59 GB (57 GB is TIF scans) |
| Works | **30,546** (one Cellar work UUID per act) |
| XML | 2.15 GB; ~1.73 GB if only the ACT per work |
| Shape | one `<ACT>` + 0–N `<ANNEX>` XML per work; `.doc.*`/`.toc.*` skipped |
| Coverage | ~30.5k of the 47,314 in-force EN sector-3 works; acts without a Formex manifestation are absent |
| Text | **original OJ text**, CELEX `3…`; consolidated `0…` versions are not in the dump |
| Treaties | not in the dump (sector 1); TEU/TFEU/Charter need a separate Cellar fetch |

The UUID directory is the Cellar **work**, so CELEX/ELI/in-force metadata is
resolved with a public SPARQL query (no EU Login).

## Search rewrite (why it is part of this decision)

The existing search was a 58.8 s query: `searchArticles()` used a
leading-wildcard `LIKE` over 361k article rows, joined `laws`, sorted by the
joined title and selected `SUBSTRING(text)` in the same query. `laws.search_text`
had a FULLTEXT index that no importer populated.

Schema 1.2 adds the search indexes (`articles.reference_code`,
`articles(language, reference_code)`, `laws.title`, `laws.language`,
`laws(source, jurisdiction)`, `laws.eli`). The queries now use:

- `searchArticles()`: a normalised reference-code prefix (index range), no
  join, no text; law titles and snippets are fetched for the final rows only.
- `searchLaws()`: official-id equality → title prefix → `MATCH(search_text)`
  FULLTEXT; the substring scan is a bounded last resort.
- `laws.search_text` is written by the importer and backfilled by
  `backfillLawSearchText.php`; results are cached for 5 minutes.

## EU design

- `source = 'eurlex'`, `jurisdiction = 'EU'`, `language = 'en'`;
  `law_key = CELEX`; `number = CELEX`; `eli` from Cellar.
- **Metadata**: `fetchEurlexMetadata.php` batches 40 work UUIDs per public
  Cellar SPARQL GET, checkpoints after every batch, and can resume.
- **Parser** (`EurlexParser`): XMLReader over the ACT (the largest file is
  ~90 MB), DOM per article. One article row per `<ARTICLE>`; one `preamble`
  row with the recitals; one row per `<ANNEX>` (`annex I` …). The article
  reference comes from `<TI.ART>`; the text preserves paragraph numbering,
  list markers and table cells.
- **Importer** (`EurlexImporter`): reads the zip in place, groups entries by
  work, skips works with no CELEX or a non-sector-3 CELEX, and upserts in
  batches. No bulk item creation: legal items are still created on first
  citation.
- **UI/API**: `Special:Law` gains a jurisdiction filter and a language switch
  (fed by the languages stored for a law); `lawget` defaults to the law's
  language; `lawcite` accepts a language and can cite a whole act.
- **EU notice**: the law page states that the text is the OJ publication and
  that later amendments are not applied; EUR-Lex / `legal-eu-eurlex` remains
  the consolidated-text source.

## Limitations

- Original OJ text, not consolidated.
- ~65% of in-force EN acts (no Formex manifestation); the report is generated
  from the metadata pass.
- Treaties (sector 1) and CJEU case law (sector 6) are out of scope.
- No per-division sections yet; articles are listed in reference order.
- Recitals are one `preamble` row; `recital N` citation granularity is a
  follow-up.
- `laws.title` is single-language; adding FR later needs a per-language
  titles table (the `articles` table is already keyed by language).

## Operations

```bash
# 1. metadata (public SPARQL, resumable)
php maintenance/run.php .../fetchEurlexMetadata.php \
  --zip=/srv/law-corpus/eu/incoming/<date>/LEG_EN_FMX_<date>.zip \
  --out=/srv/law-corpus/eu/metadata/<date>.json [--resume]

# 2. schema + search backfill
php maintenance/run.php .../upgradeLawSchema.php
php maintenance/run.php .../backfillLawSearchText.php

# 3. pilot, then the full import
php maintenance/run.php .../importEurlexCorpus.php --zip=… --metadata=… --limit=500
php maintenance/run.php .../importEurlexCorpus.php --zip=… --metadata=…
```

The dump needs EU Login on the portal, so the refresh is a manual
download + import; there is no cron.
