# Decision: dual-track math rendering (KaTeX default, MathJax opt-in)

- **Status**: Accepted (2026-12-16); supersedes points 1 and 6 of
  `math-rendering-engine.md` (the "keep MathJax only" / "no KaTeX menu" parts)
- **Scope**: `librescience.org` — classic content pages' `$…$`/`$$…$$`/
  `<math>` math, plus KaTeX surfaces (AddMath preview, Item preview, embeds)
  for the right-click menu
- **Decider**: Rongzhou (`ron@ronzz.org`)

## Context

SimpleMathJax loaded `ext.SimpleMathJax` on every page (including pages without
math), costing ~1.2 MB of MathJax assets per page view. KaTeX is much faster
and smaller; MathJax remains superior for accessibility (SRE speech/Braille/
explorer) and supports `\label`/`\eqref` numbering, which KaTeX lacks. The
request asked for a dual-track renderer: default KaTeX for anonymous/new
users, an Appearance toggle remembered for logged-in users, and a KaTeX
right-click menu mirroring MathJax's TeX entries.

## Decision

1. **Renderer preference** `wb-math-renderer` (`katex` | `mathjax`), default
   **katex**:
   - logged-in: MediaWiki user option (hidden `api` pref via
     `GetPreferences`; saved by `action=options`);
   - anonymous: first-party cookie `wb-math-renderer` (180 days), written only
     after the **preference** cookie consent is granted; without consent the
     Appearance toggle applies for the current page only via the `wbmath`
     query parameter (`Spec\MathRendererPreference`).
2. **Appearance toggle** (`ext.embeddableContent.mathrenderer`) injects a
   "Math renderer" portlet into `#vector-appearance` with the same
   Codex/Vector client-preference DOM as the theme/width/font controls:
   **KaTeX (faster)** / **MathJax (compatibility/accessibility)**. It reuses
   `mw.util.addPortlet` + the existing `#vector-appearance form` styling and
   reloads on change.
3. **Per-request module selection** (local SimpleMathJax patch):
   - `onParserFirstCallInit`/`renderMath`/`renderChem` no longer load modules
     or add ParserOutput modules; they set ParserOutput extension data
     `smj-has-math` + `smj-katex-incompatible` (via pure
     `SimpleMathJaxFeatures`);
   - `OutputPageParserOutput` runs per request (including parser-cache hits)
     and asks the `SimpleMathJaxResourceModules` hook for modules; EmbeddableContent
     returns `['ext.embeddableContent.contentmath']` on classic article pages
     when the preference is KaTeX and the page is not incompatible; otherwise
     the default `['ext.SimpleMathJax']` applies;
   - pages **without math load no renderer at all** (performance win); pages in
     the disabled namespaces/pages keep their existing behavior.
4. **KaTeX content renderer** (`ext.embeddableContent.contentmath`):
   mirrors SimpleMathJax's server preprocessing contract (longest-first
   `$$`/`$`/`[math]` delimiters, escapes, braces, blank-line stop,
   `\begin{env}` environments, `span.smj-container` `<math>`/`<chem>`
   markers), skips pre/code/syntaxhighlight/mathjax_ignore/already-rendered
   nodes, uses the 90 supported macros from `ext.SimpleMathJax.js` and the
   vendored mhchem contrib. Parse errors leave the original TeX text visible.
   It renders both `#mw-content-text` and the Vector 2022 "Contents" sidebar
   (`#vector-toc`, legacy `#toc`/`.toc`), which sits outside the content
   container — math in section headings now typesets in the TOC too
   (2026-12-28 fix).
5. **Compatibility fallback**: a page containing `\label`, `\eqref`, `\ref`
   or `\unicode{` is flagged `smj-katex-incompatible` and loads MathJax even
   when the reader preference is KaTeX.
6. **KaTeX right-click menu** (`ext.embeddableContent.mathmenu`, loaded as a
   dependency of the `ext.embeddableContent.katex` module): right-click on
   any `.katex` element opens **Show TeX code** (modal with `<pre>` source)
   and **Copy TeX code** (clipboard + notification), reading the annotation
   or `data-wb-tex`. MathJax mode keeps MathJax's native menu.
7. **Content audit** (public content namespaces: 2,366 pages, 350 with math,
   6,295 spans tested against KaTeX 0.19.1 + mhchem): 6,261 spans parse OK,
   31 failed on 13 pages. `\label`/`\eqref` pages use the MathJax fallback;
   the strict-syntax/malformed-TeX pages are fixed in a content edit
   (brace `F_{\vec x}`, `\hat{A}_{\vec r}`, `C_{\min}`, `e^{\sqrt{…}}`,
   `Field (mathematical concept)`, `Tensor`, `Inertia matrix`, `Screw theory`);
   imported `Source:…/archivedText` pages are left untouched (they fall back
   via `\label`).

## Consequences

- Anonymous/new readers get KaTeX by default; MathJax is opt-in for
  compatibility/accessibility; logged-in choices persist across devices.
- Pages with no math stop shipping a renderer; MathJax-only pages still use
  the installed MathJax 4 assets.
- Search/parser results unchanged: the server still emits inert markers and
  protected pipes/quotes; no XSS surface added.
- Tests: `MathRendererPreferenceTest`, `SimpleMathJaxFeaturesTest`,
  updated `run_math_e2e.py`, `run_math_ux_e2e.mjs`.
- No LocalSettings/seed/vocabulary change beyond the SimpleMathJax patch.

## References

- `docs/decisions/math-rendering-engine.md` (superseded in part)
- `extensions/SimpleMathJax/VENDORED.md` (new local patch section)
- `extensions/EmbeddableContent/resources/katex/VENDORED.md`
- `extensions/EmbeddableContent/resources/contentmath.js`, `mathmenu.js`,
  `mathrenderer.js`
