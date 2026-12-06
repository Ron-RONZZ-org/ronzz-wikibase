# Decision: scope the content forms' Source combobox to Source:/Person:/Agent:

- **Status**: Accepted (2026-12-06)
- **Scope**: `wikibase.ronzz.org` — `Special:AddQuotation` / `AddMath` /
  `AddCodeSnippet` (and their Update siblings), the shared entity combobox,
  and `action=entitysearch`
- **Decider**: Rong Zhou (`ron@ronzz.org`)

## Context

The content forms' **Source** field was an unscoped entity combobox. Typing a
word suggested every matching item on the instance, including a `document`
source item (the Q2413 report) that is not a valid quotation source. The
field points at a work **or** the person/agent who said it, so the useful
suggestion set is the entities with a classic page in `Source:`, `Person:` or
`Agent:`.

`attributedTo` is already scoped by the agent **classes**; that is a
different axis (the author of the content, not the work it came from).

## Decision

1. `action=entitysearch` gains a `namespaces` parameter — pipe-separated
   namespace ids. On the item's `wikibase` sitelink page name, the module
   resolves the namespace and drops non-members; an item with no sitelink is
   not in any namespace (the contract is "pages in these namespaces").
2. The shared `Fields\EntityCombobox` / `Fields\OOUIComboboxField` carry the
   scope as `wbNamespaces` on the OOUI widget data (the auto-infusion-safe
   path the class scope already uses); `resources/entitysuggest.js` sends it.
3. `SpecialAddContentItem` passes `[NS_SOURCE, NS_PERSON, NS_AGENT]` for the
   `source` field (defined-guarded, so an instance without the Agent
   namespace still works).
4. **Typed Q-ids remain accepted** — the server's item-id validation is
   unchanged; only the suggestions are scoped.

## Consequences

- A quotation/math/code source no longer suggests unrelated items, while a
  direct Q-id for an unlinked item still works.
- No vocabulary, seed or config-map change; the filter is code + a Resource
  Loader script. Deploy = extension rsync + php-fpm restart (+ objectcache
  purge for the changed parser output if the rendered form is cached).
- The `Agent:` part depends on the Agent namespace (2024), deployed in the
  same release cycle; an older instance simply gets Source+Person.

## Tests

- Page-flow E2E: `action=entitysearch&namespaces=2010|2024` includes the
  E2E Person:/Agent: items; `namespaces=2012` excludes them; the AddQuotation
  source widget carries `wbNamespaces`.
