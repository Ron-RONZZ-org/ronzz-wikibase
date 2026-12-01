# Decision: the auto-appended `== Subpages ==` section

- **Status**: Accepted (Dec 2026)
- **Scope**: classic article pages (Main and the content namespaces), the
  `OutputPageBeforeHTML` pass
- **Decider**: Rongzhou (`ron@ronzz.org`)

## Context

MediaWiki's subpage support is title-derived and per namespace (see
`subpages.md`), but it only renders a breadcrumb on the CHILD. A parent page
did not link its children: `Ordinary derivative` had a
`Ordinary derivative/Practice/Calculation and plotting with Python` tree with
no path to it from the parent.

## Decision

1. **Every classic article page with subpages gets a `== Subpages ==` section**,
   inserted immediately before the page's References heading (end of content
   when there is none).
2. **Direct subpages keep their path relative to the parent**; the one
   hierarchy that needs grouping — the exercise tree — puts `/Practice/*`
   descendants under a `=== Practice ===` subsection with leaf labels
   (`Calculation and plotting with Python`, not the full path). Only `Practice`
   is special-cased.
3. **Translation copies (`/fr`, `/eo`, …) and the Source access archive
   (`/archivedText`) are not content children** and are skipped.
4. **Injected in `OutputPageBeforeHTML`, not the parser** — the list depends on
   other pages, so a parser-cache entry would go stale when a subpage is
   created or deleted. The pass runs per view on the cached article HTML.
   Consequence: the section is not in the server-rendered table of contents.

## Consequences

- A new subpage is visible on the parent immediately (no cache purge).
- The section carries no `.mw-editsection`, so the section controls (Copy
  mention/URL, Add below, Delete) never attach to it.
- Heading ids are made unique against the ids already on the page.

## References

- `extensions/EmbeddableContent/includes/Spec/SubpagesSection.php`
- `extensions/EmbeddableContent/includes/Hooks.php`
  (`onOutputPageBeforeHTML`)
- `docs/decisions/subpages.md`
