# Decision: Named-section transclusion via Extension:LabeledSectionTransclusion

- **Status**: Accepted (2026-12-30)
- **Scope**: `librescience.org` — named-section transclusion on wiki pages
- **Decider**: Rongzhou (`ron@ronzz.org`)

## Context

`Help:Contributing/styleGuide/reviewRubric` is the canonical review rubric for
both human editors and the `ronzzwikireviewer` LLM agent. Its Sourcing and
Mathematics sections must carry the detailed guidance that already lives on
`Help:Contributing/LLMGuide/Citations`, `Help:Contributing/LLMGuide/Math`,
`Help:Contributing/LLMGuide/SemanticEntities` and `Help:Contributing/claims`
— copied text would drift.

MediaWiki core only offers whole-page transclusion (`{{:Page}}`) and
`<onlyinclude>` selection; the instance has no `LabeledSectionTransclusion`
installed and no equivalent section-selection extension. Whole-page
transclusion would pull in 12–18 KB pages (procedure sections unrelated to
reviewing) and inject their headings and `See also` sections.

## Decision

1. **Vendor and enable `Extension:LabeledSectionTransclusion`** (REL1_46,
   commit `163e0ec295109ed0984913cdbadc82bcc67db40e`) at
   `extensions/LabeledSectionTransclusion/` with a `VENDORED.md` provenance
   record, and load it in `dev/config/Extensions.php` (mirrored in production
   `LocalSettings.php`). No database changes.
2. **Use `<lstsection begin="…" />` … `<lstsection end="…" />` markers plus
   `{{#lst:Page|label}}`** on the rubric (excerpt markers on the source
   pages), so the rubric nests cleanly without duplicating headings. `#lst` is
   a parser function and therefore expands in the
   `?action=raw&templates=expand` LLM-context URL.
   - **Local patch**: upstream claims the `<section>` tag hook and discards
     its content, which collided with the HTML5 `<section>` element in
     Portal's home output (`wb-portal-suggestions` block swallowed → CI
     Portal E2E failure). The vendored copy renames the marker tag to
     `<lstsection>` (see `extensions/LabeledSectionTransclusion/VENDORED.md`
     §Local patches); `#lsth:` heading transclusion and the parser functions
     are unchanged.
3. The transcluded excerpts stay owned by the source pages; editing those
   pages updates the rubric immediately (single source of truth).

## Consequences

- `{{#lst:}}`, `{{#lsth:}}`, `{{#lstx:}}` and the `<section>` noop tag become
  available wiki-wide.
- The rubric page remains compact and has no copied sourcing/maths prose.
- Production deployment must rsync the extension directory and add
  `wfLoadExtension( 'LabeledSectionTransclusion' );` to `LocalSettings.php`
  (see `RonzzIT:Runbook/Wikibase` §Update).

## References

- `extensions/LabeledSectionTransclusion/VENDORED.md`
- `dev/config/Extensions.php`
- `tests/e2e/run_lst_e2e.py`
