# Decision: `Agent:` namespace and `Special:AddAgent` / `UpdateAgent`

- **Status**: Accepted (2026-12-06)
- **Scope**: `wikibase.ronzz.org` — a new classic namespace, a semantic-entity
  kind, its forms/API, and the author vocabulary
- **Decider**: Rong Zhou (`ron@ronzz.org`)

## Context

The instance models people (`Person:`) and fictional characters as semantic
agents, but an agentic personality that is neither — an AI model, chatbot or
bot — had no home. It could only be squeezed into `Person:` (wrong: it is not
human) or `Software:` (wrong: it is a source/software work, not an author
persona). The bibliography flows validate authors against the `agentClasses`
map, so an AI model could not be credited as an author at all.

## Decision

1. **New namespace `Agent:` (2024) / `Agent_talk:` (2025)**, content,
   searchable, subpages (static translations), in `LanguageBar` — the same
   classic-page treatment as `Person:`/`Collective:`.
2. **New class `agent`** (manifest row, no Wikidata alignment — aligning a
   broad "agent" class would make harvest inference over-broad). It joins the
   `agentClasses` config map, so `Agent:` items are accepted as authors by
   `action=addsource` / `action=addspecialcontent` and the author panel.
3. **The item is label-driven** (no given/family name, no birth/death, no
   human authority ids). Fields: label (required), description, label
   language, aliases, developer (entity, multi-value), official website,
   images, Wikidata ID. The class is fixed to `agent`.
4. **`Special:AddAgent`** mirrors the `Special:AddCollective` search flow
   (Wikidata entity search → select → review → create; manual fallback) and
   creates the sitelinked `Agent:<label>` page through the base class
   (`Template:Agent` + the description as `== Overview ==`).
   **`Special:UpdateAgent`** mirrors `UpdatePerson`: the same fields prefilled
   from the item, a no-clobber update through the shared
   `SemanticEntityFlowService`, and the item toolbar's "Update basic
   information" target.
5. **The API/MCP contract follows**: `action=addsemanticentity` accepts
   `kind=agent` with the same fields; the canonical field contract is
   re-emitted and pinned in the MCP server, whose
   `embeddable-add-semantic-entity` gains the kind.
6. **Collective scopes exclude `agent`**: the AddCollective class picker,
   `UpdateCollective`'s class detection, `Special:AddPerson`'s
   `affiliatedWith` scope and the author panel's "collective" candidate scope
   skip the agent class. Author scopes (AddSource/AddSpecialContent, the
   AddSoftware developer, media credits) include it.

## Consequences

- A new vocabulary row + config key (`agentClasses.agent`,
  `agentProperties`), so a re-seed is required (`importVocabulary` + the full
  seed, never `--only=config`).
- `LocalSettings.php` gains the namespace block (2024/2025, content,
  searchable, subpages, LanguageBar list, the `range(0, 2025)` subpage fill);
  `rebuildtextindex.php` for the new namespace.
- On-wiki `Template:Agent`, `Category:Agents` (template category) and
  `Agent:Main`; `MediaWiki:Sidebar` gains `Special:AddAgent`.
- The MCP server's pinned field contract and generated schemas must be
  refreshed and the image redeployed; the prompt hub's entity guidance gains
  the Agent kind.

## Tests

- PHPUnit `SemanticEntityFlowServiceTest`: agent label, class, developer,
  website, Wikidata and image statements; label required.
- `FieldMapTest`/`FieldContractTest`: the agent kind is exposed with fields
  and the regenerated contract matches the maps.
- Page-flow E2E: `action=addsemanticentity kind=agent` and
  `Special:AddAgent/manual` create the item + `Agent:` page + sitelink;
  `Special:UpdateAgent/<qid>` updates the description and keeps the other
  statements. `CONTENT_NAMESPACES` includes 2024 for the scratch sweep.
