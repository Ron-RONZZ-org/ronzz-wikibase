# SimpleMathJax (vendored)

Third-party MediaWiki extension, vendored as a plain file copy (the instance
deploy model — extensions are file copies rsynced from the repo, not git
checkouts).

| | |
|---|---|
| Upstream | https://github.com/jmnote/SimpleMathJax (mediawiki.org: https://www.mediawiki.org/wiki/Extension:SimpleMathJax) |
| Version | 0.9.0 |
| Vendored commit | `6fe10e1836d5377577e679b99ca6cc02f17598c3` (tag `v0.9.0`, 2026-08-01) |
| License | MIT (`LICENSE`, Copyright (c) 2020 Jmnote) — ⚠️ `extension.json` declares `GPL-2.0+`; the file headers carry no notice. Both are permissive/compatible for this repo (house code is GPL-2.0-or-later) |
| MW requirement | `>= 1.43.0` (instance runs 1.46) — uses the 1.43 `MediaWiki\Html\Html` / `MediaWiki\Parser\Sanitizer` namespaces |
| PHP requirement | 8.1+ (instance runs 8.3) |
| DB changes | none |
| Composer runtime deps | none — plain file-copy install works |

Scope of the vendor: runtime files only (`SimpleMathJax.php`,
`SimpleMathJaxHooks.php`, `resources/ext.SimpleMathJax.js`, `extension.json`,
`LICENSE`, `README.md`). Upstream dev tooling (`.github/`, `.editorconfig`)
and the MathJax **submodule pointer** (`.gitmodules` → `resources/MathJax`)
are intentionally not vendored.

## MathJax assets — installed, never committed

The extension renders math client-side with **MathJax 4.1.3**, whose
combined-component tree (~20 MB unpacked) lives at `resources/MathJax/`
(the upstream git submodule) and whose font data comes from the separate
`@mathjax/mathjax-newcm-font` package under
`resources/MathJax/fonts/chtml/` (~2.4 MB). This repo does **not** commit
those assets — like the pinned PlantUML jar
(`tools/install-plantuml.sh`), they are installed into each environment
(dev/CI/production) by:

```bash
tools/install-mathjax.sh
```

which fetches the **pinned** `mathjax@4.1.3` and
`@mathjax/mathjax-newcm-font@4.1.3` npm tarballs (both sha256-checked),
extracts the MathJax package into
`extensions/SimpleMathJax/resources/MathJax/` and the CHTML font tree into
`extensions/SimpleMathJax/resources/MathJax/fonts/chtml/`. The script
verifies `tex-chtml.js` + a font sentinel and replaces the whole generated
tree (a v3 install used `es5/`; the layouts differ). Run it on the host of
any checkout before booting the dev stack, and on the server after rsyncing
the extension (see `RonzzIT:Runbook/Wikibase`). `resources/MathJax/` is
gitignored (root `.gitignore`).

MathJax 4.1.3 and `@mathjax/mathjax-newcm-font@4.1.3` are **Apache-2.0**
(permissive, compatible with the repo's GPL-2.0-or-later).

### Why MathJax 4 (the `\overline` fix)

MathJax 3's CHTML output draws `\overline`/`\underline` with a single
CSS-scaled extender glyph; at some browser zoom levels/device pixel ratios
the line falls below one device pixel and is not painted (invisible
overline, also missing in Firefox print). Upstream tracks this as
[mathjax/MathJax#2701](https://github.com/mathjax/MathJax/issues/2701),
[#2795](https://github.com/mathjax/MathJax/issues/2795) and
[#3357](https://github.com/mathjax/MathJax/issues/3357) and fixed it in
**v4.0** by changing the stretched-glyph mechanism to repeated copies.
v4 is therefore the long-term fix, not the SVG-output workaround.

## Syntax (enabled on every page)

Math is typeset **client-side** by MathJax; the server never builds HTML
from the TeX (XSS-inert — only the `<math>`/`<chem>` *tags* produce
server-side markup, escaped via `Html::Element` + `markerType=nowiki`):

- `$…$` — inline math (configured via `$wgSmjExtraInlineMath`)
- `$$…$$` — display math (configured via `$wgSmjDisplayMath`)
- `[math]…[/math]` — always-on inline delimiters (upstream default)
- `<math>…</math>` / `<chem>…</chem>` — tag form (server-side marker; chem
  disabled on this instance). `<math display="block">` gives block math —
  requires `$wgSmjEnableHtmlAttributes = true` (upstream drops all tag
  attributes otherwise)
- `\$` — literal dollar (escape, `SmjDirectMathJax=full`)

`<pre>`/`<code>`/SyntaxHighlight blocks are skipped by MathJax's
`skipHtmlTags`, so code samples with `$` are untouched. Instance config
lives in `dev/config/Extensions.php` (mirrored in production
LocalSettings); see `docs/decisions/inline-latex-math.md` for the choice
rationale and the `$…$`-vs-currency false-positive risk.

Upgrade = re-vendor the upstream tag + bump `tools/install-mathjax.sh`'s
MathJax pin only if the new upstream requires it. Do not modify the vendored
`src/` without a documented reason.

## Local patch — MathJax 4 (output + accessibility + mhchem)

**Modified files**: `resources/ext.SimpleMathJax.js`,
`SimpleMathJaxHooks.php` (exports `wgSmjUseChem` to the client).

**Why**: MathJax 4 needs the font package path (the font data is no longer
bundled with the library), and it enables semantic enrichment + speech +
Braille in every combined component by default — which loads the SRE
worker/mathmaps and adds large `data-semantic-*` attributes to the output
(one formula: ~27 KB of HTML versus ~3 KB). The instance keeps the output
small by default while leaving the accessibility tools **opt-in through the
contextual menu** (they were previously greyed out because enrichment was
off):

- `enrich: true` is the prerequisite for the Speech/Braille/Explorer menu
  items (disabling it disables nearly all a11y tools).
- `speech: false`, `braille: false` — no generated speech/Braille attributes
  by default (that is the ~9× HTML growth); a reader turns them on in the
  right-click menu and MathJax's `checkLoading` render action loads the
  needed components on demand.
- `assistiveMml: true` — hidden MathML for screen readers stays on.
- `options.enableMenu` is wired to `$wgSmjEnableMenu` (upstream exported the
  var but never read it, so the menu could not be disabled).

**mhchem**: `$wgSmjUseChem = true` now loads `[tex]/mhchem` for math in
prose, not only for the `<chem>`/`<math chem>` tags (which set
`wgSmjPreloadChem` per page). `\ce{}` / `\pu{}` therefore work in `$…$` /
`$$…$$` as well.

**Config**:

- `output: { font: 'mathjax-newcm', fontPath: '<assets>/SimpleMathJax/resources/MathJax/fonts' }`
- `options.enableMenu = mw.config.get('wgSmjEnableMenu')`
- `options.menuOptions.settings = { enrich: true, speech: false, braille: false, assistiveMml: true }`
- `packages` / `loader.load` add `[tex]/mhchem` when `wgSmjUseChem` (or the
  per-page `wgSmjPreloadChem`) is set.
- local script URL `…/resources/MathJax/tex-chtml.js` (v4 layout; no `es5/`);
  the CDN branch (unused — `$wgSmjUseCdn = false`) points at
  `mathjax@4/tex-chtml.js`.

**Verified**: v4.1.3 renders inline/display/tag math, the instance's custom
macros (`\R`, `\unicodeInt`, …), `gathered` multiline blocks and TeX primes;
`\overline` renders through the new repeated-extender mechanism; `\ce{}`
renders with the vendored `input/tex/extensions/mhchem.js` component.

## Local patch — disable on Wikibase entity pages

**Modified files**: `extension.json` (+`SmjDisableNamespaces` config),
`SimpleMathJaxHooks.php` (skip `$wgOut->addModules('ext.SimpleMathJax')` when
the parser title's namespace is listed).

**Why**: Wikibase Item:/Property: pages render their content preview with the
extension's KaTeX helper. The page-wide MathJax scan also sees the injected
`$$…$$` span and re-typesets it (on MathJax 3.2.2 this recursed —
`RangeError: Maximum call stack size exceeded` in `tex-chtml.js`, with the
`No version information available for component [tex]/autoload` warning).
The preview module also
marks its subtree `mathjax_ignore`; the namespace list keeps the page-wide
module off entirely.

**Config**: `$wgSmjDisableNamespaces = [ 120, 122 ];` (Item/Property) and
`$wgSmjDisablePages = [ 'Special:Upload' ];` (a page with no math; the
page-wide MathJax script was loaded twice there) in `LocalSettings.php` /
`dev/config/Extensions.php`. Content pages keep SimpleMathJax; the other
Special: pages (including `Special:Embed`) keep it for rich quotation math.

## Local patch — quote guard for `''`/`'''` inside `$…$` math

**Modified files** (vs upstream tag `v0.9.0`, `6fe10e18`): `extension.json`
(+`InternalParseBeforeLinks` hook, +`SimpleMathJaxQuotes`/
`SimpleMathJaxMultiline` autoload), `SimpleMathJaxHooks.php`
(+`onInternalParseBeforeLinks`), plus the new files `SimpleMathJaxQuotes.php`
and `SimpleMathJaxMultiline.php`. Regenerate the diff against the upstream tag
with `git diff 6fe10e1836d5377577e679b99ca6cc02f17598c3 -- extensions/SimpleMathJax/`.

**Why**: MediaWiki parses `''`/`'''` in wikitext as italics/bold markup. Inside
MathJax-delimited math they are TeX **primes** (`y''`, `f'''(x)`): the parser
inserted `<i>`/`<b>` inside the delimited text, splitting it so MathJax could
no longer find the closing `$` — the dangling delimiter then swallowed the
surrounding prose as math (hit live on the Power_series page, 2026-09-04).
Single primes (`y'`) are not wikitext markup and were never affected.

**Fix**: an `InternalParseBeforeLinks` handler (runs after nowiki/tag
stripping, before `handleAllQuotes`) that mirrors MathJax v3 `FindTeX`'s
delimiter scanning (longest-first starts, brace/control-sequence skipping,
`processEscapes` `\$`/`\\` skip, `\begin…\end` environments) and replaces
every run of 2+ apostrophes inside math spans with a `Parser::insertStripItem()`
marker — the emphasis pass skips them and the literal `''` is re-inserted
into the final HTML for MathJax to parse as primes. Prose `''italic''` is
untouched. Gated to `$wgSmjDirectMathJax !== 'none'` and to the configured
`$wgSmjExtraInlineMath`/`$wgSmjDisplayMath` delimiter pairs.

**Paragraph-break stop (2026-09-27, `fix/math-quote-guard` follow-up)**: the
delimiter search now stops at a blank line (a wikitext paragraph break).
MathJax scans each rendered **DOM text node** independently, so a delimiter
can never pair across a paragraph break — and neither may the scanner.
Without the stop, an **unbalanced** delimiter (`$$1\ amu=…$` on the
`Atom` page, missing its second `$`) paired with a much later delimiter and
the resulting ~1900-char "span" swallowed several paragraphs; their prose
`'''element'''` was protected as if it were a TeX prime and rendered
literally instead of bold (the `Atom#Elements` report). The scanner's
`findClose()` returns "unbalanced" at the first blank line, so the stray
delimiter is ignored and the following prose parses normally. Regression
tests: `tests/Unit/SimpleMathJaxQuotesTest.php` (unbalanced `$$…$` + prose
bold, single-newline math still paired, blank-line pair rejected) and the
`assert_apostrophe_guard` case in `tests/e2e/run_math_e2e.py`.

**Testing**: pure-PHP unit tests `tests/Unit/SimpleMathJaxQuotesTest.php`
(scanner against a fake protector) + server-side E2E assertions in
`tests/e2e/run_math_e2e.py` (`''` survives inside `$…$`/`$$…$$`, prose
italics still renders).

**Status**: proposed upstream as PR to `jmnote/SimpleMathJax` (this is the
same change). On re-vendor, re-apply the patch or drop it once upstream
merges a version containing it.

## Local patch — multiline display math (`\\` line breaks)

**Modified files**: the same `InternalParseBeforeLinks` handler (it now runs
this pass first, then the quote guard) + the new file
`SimpleMathJaxMultiline.php` (+ its `extension.json` autoload entry).

**Why**: MathJax does **not** break a line at a top-level `\\` — at the top
level of a math expression the `\\` control sequence produces an empty
`<mspace>` (a space), so `$$a \\ b$$` renders on ONE line. This is
MathJax's documented design (multiline display math must use an environment
such as `gather`/`aligned`/`array`), not a KaTeX/SimpleMathJax bug — but
authors naturally write the standard-LaTeX top-level `\\` form (hit on the
`Logical_proof` page, 2026-09-28).

**Fix**: before MathJax sees the text, wrap a **display** span whose content
carries a **top-level** `\\` in `\begin{gathered}…\end{gathered}` (the
centered multiline environment, part of the always-loaded `ams` package).
"Top-level" means outside every `\begin{env}…\end{env}` environment and
outside every braced group, so content that already breaks lines
(`\begin{cases}…\\…\end{cases}`, `aligned`, …) is left untouched. The
delimiter search is shared with the quote guard
(`SimpleMathJaxQuotes::findClose`, now public) — same MathJax `FindTeX`
semantics (braced groups, control sequences, blank-line stop). The pass is
idempotent (a wrapped span's `\\` is inside the outer environment, so a second
run does not re-wrap).

**Tagged equations (2026-10-22)**: `\tag{…}` is only allowed in a taggable
**outer** environment — inside the inner `gathered` it throws
`\tag not allowed in gathered environment` (the `Cubic_spline_interpolation`
report). When the content carries a **top-level `\tag`**, the pass therefore
wraps it in `\begin{gather}…\end{gather}` (the outer, taggable form) instead;
plain multiline content keeps `gathered`. Idempotent for both environments.
Verified against the MathJax ams implementation: `gathered`+`\tag` yields a
`merror`, while `gather`+`\tag` renders an `mlabeledtr` with the tag (and
`\tag` at the top level of display math works without any wrapper).

**Labelled equations (2026-11-11)**: a top-level `\label{…}` needs a taggable
outer environment too. The pass now also scans for a top-level `\label` and
wraps the span in `gather` — both a multiline block and a SINGLE-LINE
`$$x = 1 \label{eq:x}$$` span (the configuration sets `tex.tags = 'ams'`, so
`gather` is numbered and the label registers). A span with a top-level `\tag`
but no `\label` still needs no wrapper (the display-math finalizer tags it);
a `\label` inside a braced group or an explicit environment is not top-level
and is left alone. The `Chinchilla_prescription` report: `\eqref` rendered
`??` because `tags` defaulted to `'none'` and the labelled equations carried
no `\tag`.

**Leading-blank strip (2026-09-29)**: the same pass removes per-line leading
blanks from every display span. A wikitext line that begins with a space is
MediaWiki's preformatted-text marker (`<pre>`); when it sits inside a
`$$…$$` span, the block-level pass splits the span across a `<p>` and a
`<pre>`, so MathJax never finds the closing delimiter and the raw LaTeX is
shown (the `Sandbox:Temp` report — an indented continuation line under a
`\\`). TeX ignores leading whitespace in math, so stripping it is safe.

**Testing**: pure-PHP unit tests `tests/Unit/SimpleMathJaxMultilineTest.php`
(the reported block, `cases`/`aligned` untouched, braced-group `\\`
untouched, inline untouched, idempotency, `\tag` → `gather`), a server-side
assertion in `tests/e2e/run_math_e2e.py` (the wrapped `\begin{gathered}` /
`\begin{gather}` appears in the rendered HTML) and a browser assertion in
`tests/e2e/run_math_ux_e2e.mjs` (a `\\` block renders two MathJax rows, not
one; a tagged block renders its `(2)` tag without an error).

**Status**: house patch (not (yet) proposed upstream — the upstream quote
guard PR covers the companion change only). On re-vendor, re-apply or drop.

## Local patch — pipes inside math in wikitables (2026-11-11)

**Modified files**: the same `InternalParseBeforeLinks` handler
(`SimpleMathJaxHooks.php`) + `SimpleMathJaxQuotes.php` (the scanner gained
`protectPipesInMath()`; the span walk was factored into a shared
`mapMathSpans()` so the `''` and `|` passes use ONE MathJax `FindTeX`-shaped
delimiter search).

**Why**: MediaWiki's table parser treats a raw `|` on a cell line as the
attribute/content separator. `Parser::internalParse()` calls
`onInternalParseBeforeLinks` and THEN `handleTables()`, so a formula such as
`! $ |\theta|$` in a wikitable header was split at the first pipe (`$ ` →
attributes, `\theta|$` → content) and the math broke; `\|` does not help
because wikitext does not honour the backslash. The `{{!}}` workaround was
the only option (reported on `Chinchilla_prescription`'s worked-examples
table, 2026-11-11).

**Fix**: the same handler now replaces every `|` inside a math span with a
`Parser::insertStripItem()` marker before `handleTables()` runs. The table
parser never sees the pipe; the marker is restored to `|` in the final HTML
before MathJax reads the text node. Only the pipe character is hidden — the
backslash of `\|` stays, so MathJax still receives `\|`. Non-math pipes
(table separators, links) are untouched. The pass is a no-op when the span
contains no pipe.

The guard also covers **wikilink and `[[File:…]]` text**: `InternalParseBeforeLinks`
runs before `handleInternalLinks()`, and a file caption is split into image
options by every `|` (`Parser::makeImageInternal`), so
`[[File:X.png|thumb|$D \approx 20\,|\theta|$ …]]` used to truncate its caption
to `$ …` (the `Chinchilla_prescription#Empirical_determination` report). The
same strip-marker pass keeps the caption whole.

**Testing**: `tests/Unit/SimpleMathJaxQuotesTest.php` (`$|\theta|$`,
`$\|x\|$`, `||`, display math, an environment span, non-math pipes
untouched) and a server-side assertion in `tests/e2e/run_math_e2e.py` (a
wikitable with `$|\theta|$` parses to one cell and the pipe survives in the
math span).

## Local patch — dual-track renderer + per-request module selection (2026-12)

**Modified files**: `extension.json` (+`SimpleMathJaxFeatures` autoload,
+`OutputPageParserOutput` hook), `SimpleMathJaxHooks.php`, new pure
`SimpleMathJaxFeatures.php`.

**Why**: the instance's dual-track renderer defaults classic content pages to
KaTeX (with MathJax as the opt-in compatibility/accessibility renderer; see
`docs/decisions/dual-track-math-rendering.md`). Upstream SimpleMathJax added
`ext.SimpleMathJax` to the global OutputPage in `ParserFirstCallInit` (and to
ParserOutput in the `<math>` tag hooks) on every page, so a reader preference
could not be honoured per request and pages without math still shipped
MathJax. Module loading must also be per-request (parser cache is
per-page, not per-reader).

**Fix**:

- `SimpleMathJaxFeatures` (pure) detects `hasMath()` and
  `isKatexIncompatible()` (`\label`, `\eqref`, `\ref`, `\unicode{`);
  `onInternalParseBeforeLinks` and the tag hooks record the page-level
  ParserOutput extension data `smj-has-math` / `smj-katex-incompatible`;
- `onParserFirstCallInit` no longer adds modules/client config vars; the
  `<math>`/`<chem>` tag hooks no longer call `ParserOutput::addModules`;
- `onOutputPageParserOutput` runs per request (including parser-cache hits),
  skips pages without math and the configured disabled namespaces/pages,
  then asks the `SimpleMathJaxResourceModules` hook which module(s) to load
  (default `['ext.SimpleMathJax']` when no handler responds; EmbeddableContent
  returns `['ext.embeddableContent.contentmath']` for KaTeX pages);
- `exportClientConfig()` exports the existing `wgSmj*` vars whenever a
  renderer module is loaded (the contentmath renderer reads the configured
  delimiters too).

**Testing**: `tests/Unit/SimpleMathJaxFeaturesTest.php`,
`tests/e2e/run_math_e2e.py` (default KaTeX module, `?wbmath=mathjax`,
`\label` fallback, no renderer on no-math pages) and
`tests/e2e/run_math_ux_e2e.mjs`.
