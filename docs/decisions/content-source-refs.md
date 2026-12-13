# Decision: infer content sources from inline `#cite` refs

- **Status**: Accepted (2026-12-08)
- **Scope**: `Special:AddMath` / `Special:UpdateMath`,
  `Special:AddQuotation` / `Special:UpdateQuotation`, the
  `action=addspecialcontent` API and its MCP tool
- **Decider**: Rongzhou (`ron@ronzz.org`)

## Context

A math expression or quotation often cites the works it comes from in the
content itself:

```wikitext
$K_c=\sqrt{ER}$<ref>{{#cite:Q4666}}</ref>
```

The `source` provenance statements were still entered by hand, duplicating a
fact the text already carries. The rendered footnote is the citation; the
item's `source` values should follow it.

## Decision

- `Spec\ContentSourceRefs::extract()` (pure, unit-tested) returns the distinct
  item ids of every `<ref>{{#cite:Q…}}</ref>` in a text. It tolerates
  `name=`/`group=` attributes, pipe arguments (`{{#cite:Q1|loc=…}}`) and
  lowercase ids; a bare `{{#cite:Q…}}` **outside** a `<ref>` is not inferred.
- `SpecialContentFlowService::prepare()` scans:
  - **math** — the payload, `note` and `preNote`;
  - **quotation** — the payload and every translation text.
  The ids ride an internal `inferredSource` key (not part of the public field
  vocabulary) and `statementSpecs()` merges them with the submitted `source`
  values.
- On **create**, an inferred source satisfies the quotation's
  "author or source" rule, so a quoted passage that cites its work needs no
  duplicate Source field.
- On **update**, inference is additive: when the caller did not provide a
  `source` field, `applyUpdate()` reads the item's existing source statements
  and re-writes them together with the refs. A provided `source` (the forms
  always submit their prefilled value) stays authoritative.
- The API (`action=addspecialcontent`) and the MCP
  `embeddable-add-special-content` tool get the same behaviour; no public
  field changed. The field contract is unchanged.
- `maintenance/backfillContentSourceRefs.php --qid=Q4747` (default dry run)
  lists what would change; `--apply` writes. It backfills existing items
  (idempotent; only missing source statements are added). `--verify` is the
  post-run gate.

## Consequences

- Q4747 ("Formula: Brittle fracture") gains the six works its content cites:
  `Q4719, Q4702, Q4666, Q4710, Q4709, Q4717`.
- The on-wiki Source/Person quotation auto-link invalidation sees the new
  source ids (the flow already invalidates them).
- Removing a ref does not remove a source statement: inference is additive,
  and the author can still clear a source through the form's explicit blank
  (the page-open snapshot clear) — the refs in the current content are then
  re-added.

## References

- `extensions/EmbeddableContent/includes/Spec/ContentSourceRefs.php`
- `extensions/EmbeddableContent/includes/Flow/SpecialContentFlowService.php`
- `extensions/EmbeddableContent/maintenance/backfillContentSourceRefs.php`
- On-wiki: `Help:Contributing/math`, `Help:Contributing/quotation`
