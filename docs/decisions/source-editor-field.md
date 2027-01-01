# Decision: editor field for book chapters + person resolution generalised

- **Status**: Accepted (Jan 2027)
- **Scope**: `librescience.org` — book / book-excerpt source items,
  `Special:AddSource` / `Special:UpdateSource`, the citation converter,
  `action=addsource`, `action=personresolve`
- **Decider**: Rongzhou (`ron@ronzz.org`)

## Context

A book chapter's citation names the chapter's editors ("In K. W. Spence &
J. T. Spence (Eds.), …"), and an edited volume has editors instead of
authors. The wiki had no editor field, and the read-only person-name
resolution endpoint was author-named although it resolves names the same way
for any person panel.

## Decision

1. **New wikibase-item property `editor(s)`** (fr *éditeur(s)*, eo
   *redaktisto(j)*; align P98) in `manifests/properties.csv`, the
   `sourceProperties.editors` config key and
   `LibreScienceToolsConfig::sourcePropertyIds()`.
2. **Contract** (`Flow/SourceFieldMap`): `editors` joins `ALL_FIELDS`,
   `ENTITY_FIELDS` and the `CLASS_FIELDS` of `book` and `book-excerpt`; the
   schema is a comma/semicolon-separated item-id string (like `authors`).
   `contract/field-contract.json` is re-emitted.
3. **Flow** (`Flow/SourceFlowService`): one item-valued statement per editor
   on the property (`statementSpecs`); `validateAgentField` (the generalised
   `validateAuthors`) rejects non-agent items. Blank keeps the existing
   statements (the shared no-clobber update contract).
4. **Form**: `Special:AddSource` gains an editors person panel (the shared
   `Fields/PersonPanelFields` + `resources/authorsearch.js`, prefix `editor`,
   target `editors`) and an agent-class entity combobox; the panel maps are
   centralised in `Flow/PersonPanel::targetField()`;
   `Special:UpdateSource::recordFromItem` prefills the ids.
5. **API / MCP**: `action=addsource` accepts `editorNames`,
   `editorNameFormat`, `editorDecisions`, `editorDetails`,
   `editorUpdateExisting` mirroring the author batch-resolution parameters
   (`Flow/PersonPanelPayload` with prefix `editor`). The read-only resolution
   endpoint is renamed **`action=personresolve`** (`Api/ApiPersonResolve`,
   result key `personresolve`); `action=authorresolve` stays as a legacy
   alias (`ApiAuthorResolve`, result key `authorresolve`). The MCP tool
   `source-resolve-person` replaces `source-resolve-authors` (kept as an
   alias), and `source-add` gains the editor batch arguments.
6. **Citation**: `manifests/citation-property-map.json` gains
   `"editor": "editor(s)"`, `manifests/citation-source-type-map.json` maps
   `"book excerpt": "chapter"`; `StatementToCslConverter` generalises
   `addAuthor` to `addNameList` and emits CSL `editor` too; the container
   title of a chapter falls back to the `part of` target's label (existing).
   `BibtexSerializer` emits `editor = {…}` and `RisSerializer` emits
   `A2  - …` for editors. APA renders `In K. W. Spence & J. T. Spence
   (Eds.), …` (citeproc APA 7).
7. **Tests**: flow statement/validation/exposure units, converter editor +
   chapter units, formatter APA/BibTeX/RIS chapter fixture, E2E book-excerpt
   editors assertion; ADR + `extensions/AGENTS.md`.

## Deploy

Targeted `importVocabulary.php --type=property` for `editor(s)` (loopback,
create-only), seed re-emission (`sourceProperties.editors`), extension
rsync + php-fpm restart, `importCitationMap.php --force` (new citation map
entries), message/parser-cache purge; mediawiki-mcp-server image refresh.
