# Decision: rename the EmbeddableContent extension to LibreScienceTools

- **Status**: Accepted (2026-12-29)
- **Scope**: `ronzz-wikibase` — `extensions/LibreScienceTools/` (was
  `extensions/EmbeddableContent/`), its sibling-extension consumers, seed,
  dev stack, CI, tests and current-state docs
- **Decider**: Rongzhou (`ron@ronzz.org`)
- **Related**: all earlier ADRs that name EmbeddableContent (kept as written —
  they record the state at their date)

## Context

`EmbeddableContent` started as the embeddable-content extension (quotation,
math, code-snippet items and the embed renderer) but now hosts the whole house
platform: source ingestion and access files, semantic-entity authoring,
curated datasets, the law corpus, media handling and internal-use gates, page
toolbars (including "Copy LLM context"), and the field contract the MediaWiki
MCP server compiles its add-tool schemas from. The name is no longer
descriptive, and the MCP side had inherited the same non-domain prefix on
unrelated tool packs.

## Decision

Rename the extension to **`LibreScienceTools`** — the house platform name,
without a hyphen (MediaWiki extension names/PHP identifiers are CamelCase).

| Identifier | New value |
|---|---|
| Extension name / directory | `LibreScienceTools` — `extensions/LibreScienceTools/` |
| PHP namespace / config class | `LibreScienceTools\` / `LibreScienceToolsConfig` |
| Config globals | `$wgLibreScienceToolsConfig`, `$wgLibreScienceToolsMediaAuthSecret`, `$wgLibreScienceToolsMediaMarkerDirectory`, `$wgLibreScienceToolsInternalFileCategory`, `$wgLibreScienceToolsDatasetInternalGroups`, `$wgLibreScienceToolsSourceTextTocThreshold`, `$wgLibreScienceToolsLLMContextSecret`, `$wgLibreScienceToolsLLMContextTokenTtl` |
| Service names | `LibreScienceTools.*` |
| Resource modules | `ext.libreScienceTools.*` |
| i18n prefix / magic file | `libresciencetools-*` / `LibreScienceTools.i18n.magic.php` (`LibreScienceToolsMagic`) |
| Contract API action | `libresciencetools-contract` (result key `libresciencetoolscontract`) |

Unchanged: Special page names, job names, namespaces 2018/2019 (`Dataset`),
DB tables, `wb-*` JS/CSS globals, Wikibase item IDs, permission names.

### Transitional compatibility (one release, removed 2026-12-30)

- **Old contract action**: `action=embeddable-contract`
  (`ApiLegacyEmbeddableContract`) keeps serving the same contract under the old
  `embeddablecontract` result key; removed in a follow-up release.
- **Old config globals**: `Hooks::onSetupAfterCache` copies a legacy
  `$wgEmbeddableContent*` global into its `$wgLibreScienceTools*` counterpart
  when the new one still holds its extension.json default and the legacy one is
  set, logging a deprecation warning. Removed once `LocalSettings.php` is
  updated.
- **MCP extension gate**: the mediawiki-mcp-server packs accept both
  `LibreScienceTools` and `EmbeddableContent` in siteinfo during the rollout
  (deployed before this wiki change).

## Consequences

- `LocalSettings.php` on production must switch `wfLoadExtension('EmbeddableContent')`
  to `wfLoadExtension('LibreScienceTools')` and the config globals to the new
  names; the generated seed config map (`seed/generated/ronzz-wikibase.config.php`)
  and the seed emitter (`seed/config_builder.py`) use the new name.
- The extension directory is moved (`git mv`); deploy rsyncs the new directory,
  removes the old one, restarts php-fpm and purges objectcache + message blob
  store (new message prefix).
- The mediawiki-mcp-server pack split (tool names lose the `embeddable-`
  prefix) lands in its own repository; see its changelog.
- Historical ADRs in `docs/decisions/` keep the old name as history; this ADR
  is the mapping for current-state references.

## References

- `extensions/LibreScienceTools/extension.json` (`name`, config keys, APIModules)
- `extensions/LibreScienceTools/includes/Api/ApiLibreScienceToolsContract.php`
- `extensions/LibreScienceTools/includes/Api/ApiLegacyEmbeddableContract.php`
- `extensions/LibreScienceTools/includes/Hooks.php` (`onSetupAfterCache`)
