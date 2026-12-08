# Decision: free-wikitext content for math snippets

- **Status**: Accepted (Dec 2026)
- **Scope**: `wikibase.ronzz.org` — `Special:AddMath` / `Special:UpdateMath`,
  the math embed surfaces and `{{#content:}}`
- **Decider**: Rongzhou (`ron@ronzz.org`)

## Context

Math snippets stored LaTeX and rendered it with KaTeX. Case-wise (piecewise)
formulas are naturally expressed as a wikitable, which forcing through LaTeX
(`\begin{cases}`, nested matrices) renders poorly and is hard to author.

## Decision

- Add a **`content is wikitext`** marker property (string, value `yes` — the
  `international` marker precedent; the instance has no boolean datatype),
  emitted by the seed as the `contentIsWikitext` config key.
- `Special:AddMath` / `Special:UpdateMath` render a **Content format**
  radio toggle (KaTeX default / Wikitext) directly below the Content field,
  only when the instance carries the marker property. The field key stays
  `contentIsWikitext` (KaTeX submits `katex`, Wikitext submits `wikitext`),
  so the API/contract vocabulary is unchanged; the help text is the short
  "Parse the content as wikitext instead of LaTeX".
- When set:
  - the payload is kept **verbatim** (no `$$…$$` delimiter stripping) and
    escaped at rest like every multi-line payload;
  - the embed surfaces (`ContentRenderer`) and `{{#content:}}`
    (`ContentWikitext::math`) parse the payload as **wikitext exactly like the
    post-content note** — tables, links and `$…$` math render;
  - the Add/Update form's live preview parses the payload through
    `action=parse` instead of KaTeX.
- The shared flow (`SpecialContentFlowService`) writes the `yes` marker; the
  API (`action=addspecialcontent`) and the MCP
  `embeddable-add-special-content` tool accept the same `contentIsWikitext`
  field. The canonical field contract is re-emitted from
  `SpecialContentFieldMap`.
- Choosing KaTeX removes the marker (the Update form's page-open snapshot
  clear); choosing Wikitext writes it.

## Consequences

- Formula tables render as tables; the accompanying notes and provenance are
  unchanged.
- Deployment runs the seed's property phase (and re-emits
  `$wgEmbeddableContentConfig`) so `contentIsWikitext` resolves. Instances
  without the property hide the checkbox and keep rendering LaTeX.

## References

- `extensions/EmbeddableContent/includes/Spec/SpecialAddContentItem.php`
- `extensions/EmbeddableContent/includes/Spec/SpecialUpdateContentItem.php`
- `extensions/EmbeddableContent/includes/Flow/SpecialContentFlowService.php`
- `extensions/EmbeddableContent/includes/Content/ContentRenderer.php`
- `extensions/EmbeddableContent/includes/Content/ContentWikitext.php`
- `extensions/EmbeddableContent/includes/ParserFunctions/ContentPayload.php`
- `extensions/EmbeddableContent/manifests/properties.csv`
