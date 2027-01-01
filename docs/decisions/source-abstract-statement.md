# Decision: the source abstract is a monolingual-text statement

- **Status**: Accepted (Jan 2027)
- **Scope**: `librescience.org` — source items (`scholarly-article`,
  `conference-paper`, `book-excerpt`), `Special:AddSource` /
  `Special:UpdateSource`, the classic `Source:` page, `{{#source-abstract:}}`
- **Decider**: Rongzhou (`ron@ronzz.org`)

## Context

The abstract of a scholarly article used to be written as page PROSE by the
AddSource content step (`SourcePageSkeleton` `== Abstract ==` section). Because
book excerpts create no page, they could carry none; the abstract was not
queryable, not language-tagged, and not visible on the item.

## Decision

1. **New monolingual-text property `abstract`** (fr *résumé*, eo *resumo*;
   align `http://schema.org/abstract`, no Wikidata alignment) in the D1
   manifest (`manifests/properties.csv`), the `sourceProperties.abstract`
   config key and `LibreScienceToolsConfig::sourcePropertyIds()`.
   **One statement per language** — the storage is the item; the page section
   renders it.
2. **New string property `content source`** (`sourceProperties.contentSource`)
   qualifying the abstract with the provider a fetched abstract came from
   (`openalex`, `crossref`, `wikipedia`, `site`) — the attribution the page
   prose carried before.
3. **Contract** (`Flow/SourceFieldMap`): `abstract` is exposed for
   `scholarly-article`, `conference-paper` and `book-excerpt`; the schema
   accepts a flat string (shorthand for one row in the source language — the
   primary `language` field when it is one BCP-47 code, else `labelLanguage`,
   default `en`) or a list of `{language, text}` rows. `contract/field-contract.json`
   is re-emitted. Text is escape-at-rest (`PayloadCodec`), decoded at render.
4. **Validation / write** (`Spec/AbstractValue` + `Flow/SourceFlowService`):
   `prepare()` normalizes the rows (invalid/duplicate languages rejected),
   `buildItem()` writes one monolingual claim per language with the
   `content source` qualifier, and `applyUpdate()` replaces PER LANGUAGE (a
   listed language is replaced — a blank text clears it — an unlisted language
   is kept; the row's provenance is authoritative (a blank provenance removes
   the qualifier — see `docs/decisions/source-single-form-step.md`); a
   present-but-empty list clears every abstract statement).
5. **Forms**: `Special:AddSource` review/manual forms gain a language-text
   cloner (`Fields/TranslationCloner`, subfields `language` + `text` +
   `provenanceKind` / `provenanceDetail`, the editable provenance) for the
   three classes; `Special:UpdateSource`
   prefills the rows and provenance (`recordFromItem` reads the statements)
   and rebuilds them (`addExtraUpdateStatements`). The former scholarly-article
   content-step abstract textarea is REMOVED — the cloner is the only
   abstract surface (`docs/decisions/source-single-form-step.md`); the
   abstract fetch prefills the cloner row directly.
6. **Render**: new `{{#source-abstract:}}` parser function
   (`ParserFunctions/SourceAbstract`, magic word `source-abstract`,
   en/fr/eo) renders each language block (wikitext-parsed, with the language
   name when several languages exist and the attribution line from the
   qualifier); the item is a parser-cache dependency. `SourcePageSkeleton`
   writes `== Abstract ==\n\n{{#source-abstract:}}`, never prose, and emits
   nothing when the record carries no abstract.
7. **Backfill**: `maintenance/backfillAbstractStatements.php` — dry-run by
   default, `--execute` to write, idempotent; for each `Source:` page whose
   `== Abstract ==` body is still prose: create the statement when the item
   has none (language = the item's label language, else the page content
   language, `Spec/AbstractSection` extracts the body) and rewrite the
   section to `{{#source-abstract:}}`. `--page=` and `--verify` are
   available.
8. **Documentation**: `extensions/AGENTS.md` bullet; MCP description updated
   (`source-add` tool).

## Deploy

Targeted `importVocabulary.php --type=property` for the two new properties
(loopback, create-only), seed re-emission (`sourceProperties.abstract`,
`sourceProperties.contentSource`), extension rsync + php-fpm restart,
message/parser-cache purge, then `backfillAbstractStatements.php --execute`
on the host loopback.
