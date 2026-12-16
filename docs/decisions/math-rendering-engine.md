# Decision: keep MathJax for classic-page math; KaTeX for semantic math items

- **Status**: Accepted (Nov 30 2026); **superseded in part (2026-12-16)** by
  `dual-track-math-rendering.md` — classic pages now default to KaTeX with
  MathJax as the opt-in compatibility/accessibility renderer, with a KaTeX
  right-click menu; MathJax remains the fallback for `\label`/`\eqref` pages.
- **Scope**: `wikibase.ronzz.org` — in-page math (`$…$`, `$$…$$`, `<math>`)
  on classic pages; semantic math items (`Special:AddMath`,
  `{{#content:Q…}}`, live preview)
- **Decider**: Rongzhou (`ron@ronzz.org`)
- **Relates to**: `docs/decisions/inline-latex-math.md` (the SimpleMathJax
  choice), `docs/decisions/rich-content-and-math-note.md`

## Context

A proposal was made to standardise all math rendering on **KaTeX** (one
engine, faster synchronous render, ~268 KB vs MathJax's ~1.2 MB combined
component, and no two-engine split). The motivation was partly an
inconsistency: `Special:AddMath`'s preview and `{{#content:Q…}}` semantic
items render with KaTeX, while classic-page `$…$`/`$$…$$` prose renders with
SimpleMathJax/MathJax.

Switching classic pages to KaTeX would have been an **accessibility
regression**:

- MathJax 4 ships a complete accessibility subsystem: semantic enrichment
  (SRE), speech generation, Braille output, the expression explorer, and a
  localisable contextual menu that toggles them. These cannot be reproduced
  by KaTeX.
- KaTeX emits accessible MathML (`htmlAndMathml`) and a hidden annotation,
  and its official `copy-tex` contrib recovers TeX. That is a good baseline,
  but it is not MathJax's speech/Braille/explorer feature set. Porting SRE
  onto KaTeX would be a large, MathJax-specific project.
- KaTeX is a strict subset of LaTeX; MathJax additionally supports the
  documented `\label`/`\eqref` automatic equation numbering and cross-refs
  (`Help:Contributing/math` §12), which KaTeX does not implement.

Separately, MathJax's accessibility tools were effectively **off and
unreachable**: `menuOptions.settings` disabled enrichment (`enrich: false`),
which greys out the Speech/Braille menu items, and `$wgSmjEnableMenu = false`
was exported to JS but never read.

## Decision

1. **Do not replace MathJax with KaTeX for classic pages.** Keep
   SimpleMathJax as the in-page math renderer. This prevents the
   accessibility regression (speech, Braille, explorer, semantic enrichment)
   and keeps `\label`/`\eqref` working.
2. **Keep KaTeX for semantic math items** (`Special:AddMath`,
   `{{#content:Q…}}`, embeds, the live preview). This is the existing
   structured-math pipeline; it already emits accessible MathML.
3. **Upgrade the vendored KaTeX to 0.19.1** and vendor its official
   `mhchem` contrib. 0.19.1 fixes the `KaTeX parse error: Got group of
   unknown type: 'internal'` class (a spacing command immediately before a
   superscript, e.g. `80\,^{\circ}\mathrm{C}`); mhchem adds `\ce{}` / `\pu{}`
   for the semantic items.
4. **Enable mhchem on MathJax too** (`$wgSmjUseChem = true`), loading
   `[tex]/mhchem` for `$…$` prose (not only the `<chem>` tag), so chemistry
   works on both surfaces.
5. **Make MathJax accessibility opt-in through the contextual menu**:
   `enableMenu = true`; defaults `{ enrich: true, speech: false,
   braille: false, assistiveMml: true }`. `enrich` is the prerequisite for
   the menu items; speech/Braille stay off by default to avoid the ~9× HTML
   growth, and a reader turns them on from the menu (the setting is sticky
   per site). `$wgSmjEnableMenu` is now actually wired to
   `options.enableMenu`.
6. **Do not ship a KaTeX context menu now.** With MathJax retained, its
   native menu already provides "Show Math As / Copy to Clipboard". KaTeX's
   official `copy-tex` remains available if the semantic-item surfaces need
   it later.

## Consequences

- Two engines remain: pages that embed a semantic math item load both
  MathJax and KaTeX. This is the price of the accessibility guarantee.
- Classic-page math keeps `\label`/`\eqref`, AMS numbering, the full MathJax
  macro set, and gains `\ce{}`/`\pu{}`.
- Semantic math items gain the KaTeX 0.19.1 parser fixes and `\ce`/`\pu`.
- The MathJax menu is now a real control surface; speech/Braille are opt-in
  per reader and are generated (and the SRE components loaded) on demand.
  Pages without opt-in keep the smaller default output.
- The help page (`Help:Contributing/math`) and the prompt hub's math rules
  document `\ce{}` and the spacing-before-superscript pitfall for older
  KaTeX (Open WebUI ships 0.16.x).

## Alternatives considered

- **Full KaTeX standardisation** — rejected: loses SRE-based speech/Braille/
  explorer and `\label`/`\eqref`; would need a page-scoped numbering shim and
  a reimplementation of SimpleMathJax's wikitext-integration passes.
- **KaTeX + a ported MathJax menu** — rejected: `mj-context-menu` is only
  the menu widget; the a11y options and their SRE backing live in MathJax
  itself, and the standalone menu package is archived.
- **Keep MathJax accessibility fully off** — rejected: it is an
  accessibility regression and leaves the menu options greyed out; opt-in
  via the menu is the low-cost middle ground.

## References

- `docs/decisions/inline-latex-math.md`
- `extensions/SimpleMathJax/VENDORED.md` (local patch: menu/enrichment/mhchem)
- `extensions/EmbeddableContent/resources/katex/VENDORED.md` (0.19.1)
- MathJax 4 docs: accessibility options, contextual menu options
- `Help:Contributing/math`
