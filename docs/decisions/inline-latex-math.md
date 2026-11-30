# Decision: Inline LaTeX math (`$…$`) via SimpleMathJax (vendored)

- **Status**: Accepted (Sep 4 2026); **updated Nov 30 2026** — accessibility
  is now opt-in via the MathJax contextual menu and mhchem is enabled; see
  `docs/decisions/math-rendering-engine.md` for the decision not to
  standardise on KaTeX.
- **Scope**: `wikibase.ronzz.org` — typeset mathematical formulas **inline in
  wiki page prose** with LaTeX-style `$…$` delimiters, client-side
- **Decider**: Rongzhou (`ron@ronzz.org`)

## Context

Editors asked to "enable MathJAX inline latex math support" on the wiki.
Today math exists on the instance only as **structured content items** —
`Special:AddMath` stores a "math snippet" entity (class + payload statement)
rendered with **KaTeX** via `{{#content:Q…}}`/embed surfaces. There is **no
way to write a formula inline in a normal page** (Help:, FOSS:/Source:/
Person: prose, Cheatsheets:, discussion). The request was clarified to mean
**`$…$`-delimiter authoring** (LaTeX/Markdown style) rather than the stock
`<math>`-tag-only Math extension.

Options evaluated (MW 1.46):

| Option | Verdict |
|--------|---------|
| **Extension:SimpleMathJax** (jmnote, v0.9.0, MIT, MW ≥ 1.43, no DB) | **Chosen.** Actively maintained (0.8.8 Dec 2025; 0.9.0 Aug 2026). Renders MathJax client-side; `$wgSmjExtraInlineMath = [['$','$']]` enables `$…$` in prose and `$wgSmjDisplayMath` `$$…$$` block math; `<math>`/`<chem>` tags work too (server-side inert markers). MathJax's `skipHtmlTags` (`pre`/`code`/…) keeps code blocks literal. Small (8 runtime files, no composer deps) → plain file-copy install like DPLforum/Diagrams. |
| **MediaWiki Math extension** (`<math>` tags only) | The maintained standard, but its syntax is `<math>…</math>` — no `$…$` authoring. Rejected against the clarified requirement (its `mathjax` mode would not deliver `$…$`). |
| **Extension:MathJax** (xeyownt, v1.1, 2019) | Explicitly **unmaintained** on mediawiki.org; v1.1 disabled single-`$` support; pre-extension.json parser hooks. Rejected. |
| **House-written parser hook** for `$…$` | Reinventing SimpleMathJax (delimiter safety, escapes, diff/summary skipping, revision config) — against the repo rule to prefer maintained libraries. |

## Decision

1. **Vendor Extension:SimpleMathJax v0.9.0** as a plain file copy at
   `extensions/SimpleMathJax/` (upstream tag `v0.9.0`, commit
   `6fe10e1836d5`; provenance in `extensions/SimpleMathJax/VENDORED.md`).
   Runtime files only, never modified (upgrade = re-vendor). Upstream
   `LICENSE` is MIT (its `extension.json` declares GPL-2.0+ — discrepancy
   documented in VENDORED.md, both compatible with the repo's GPL-2.0-or-later).
2. **MathJax 4.1.3 is self-hosted, never a CDN** (repo rule). The ~22 MB
   component tree and its NewCM font data are **not committed** —
   `tools/install-mathjax.sh` installs them (two pinned, sha256-checked npm
   tarballs) into `extensions/SimpleMathJax/resources/MathJax/` and
   `resources/MathJax/fonts/chtml/` in every environment (CI runner host
   before the stack boots; dev checkout; production after rsync), mirroring
   the PlantUML jar pattern.
   **Why 4.x (the `\overline` fix)**: MathJax 3's CHTML stretched-extender
   mechanism drops the overline/underline at some browser zoom levels and in
   Firefox print (`mathjax/MathJax#2701`, `#2795`, `#3357`); v4.0 replaced
   it with repeated extender copies and is the upstream fix (the SVG-output
   switch is only a workaround). The extension's JS points at the v4
   `tex-chtml.js`, sets `output.font`/`fontPath`, and exports the
   accessibility defaults through `options.menuOptions.settings` (see the
   Nov 2026 update: enrichment is on, speech/Braille default off and are
   opted into from the contextual menu).
3. **Syntax enabled on every page** (config in `dev/config/Extensions.php`,
   mirrored in production LocalSettings):
   - `$…$` inline, `$$…$$` display (centered), `<math>…</math>` as the
     inert tag form (usable in templates), `\$` for a literal dollar
     (`$wgSmjDirectMathJax = 'full'`).
   - `$wgSmjUseChem = true` — mhchem `\ce{}`/`\pu{}` loads for `$…$`/`$$…$$`
     prose (and the `<chem>` tag); `$wgSmjEnableMenu = true` — the
     contextual menu is the accessibility control surface.
4. **Client-side rendering only**: the server never builds HTML from TeX —
   `<math>` content is emitted as an escaped `[math]…[/math]` marker inside
   `span.smj-container` (nowiki), and `$…$` content is ordinary escaped page
   text that MathJax typesets in the browser. XSS surface is therefore inert
   server-side text; the XSS probes are in the math E2E.
5. **The structured-math pipeline is unchanged**: KaTeX keeps rendering math
   *snippet content items* (`Special:AddMath`/`{{#content:}}`/embed). The two
   engines coexist — content-item spans carry no `$`, so MathJax never
   double-typesets them.

## Consequences

- **Editors** write `$…$`/`$$…$$` in page prose; help material added in the
  `Help:Contributing` family. Structured, citable math snippets remain the
  `Special:AddMath` flow (data + provenance); free-form page math is
  editorial text.
- **Client-side weight**: every page view ships the `ext.SimpleMathJax`
  module + MathJax (`tex-chtml.js`, ~1.2 MB, browser-cached, fonts lazy).
  Acceptable on this low-traffic instance; upstream `'env'`/`'none'`
  `$wgSmjDirectMathJax` modes exist if we ever want to restrict MathJax to
  pages that actually use math.
- **`$` false positives** (currency `$5`, `$wg…` config talk, `$var`):
  `<pre>`/`<code>`/SyntaxHighlight blocks are skipped by MathJax; a literal
  dollar elsewhere is escaped `\$`. Verified live before/at deploy on pages
  that legitimately discuss `$`.
- **CI/E2E**: server-side contract (extension loaded, `<math>` markers,
  escaped XSS probes, page jsconfig `wgSmjUseCdn:false`, MathJax asset 200)
  runs in CI (`tests/e2e/run_math_e2e.py`); the client-side render itself is
  verified with `tests/e2e/run_math_ux_e2e.mjs` (Playwright) against the dev
  stack/production after deploy.
- **A display block must not start a line with a space.** MediaWiki treats a
  line beginning with a space as preformatted text (`<pre>`), which splits a
  `$$…$$` span across a `<p>` and a `<pre>` so MathJax never finds the
  closing delimiter (the `Sandbox:Temp` report: an indented continuation
  line under a `\\`). The `SimpleMathJaxMultiline` patch strips per-line
  leading blanks inside display spans before core's preformatted pass, and
  `tools/usertools/libretexts2wikitext.py` never emits them. Convention: `$$` sits on
  its own line.
- **A bare display block renders in a centred `gathered` environment**,
  which has no alignment column — a leftover `&` alignment tab in a block
  with no explicit environment fails with "Misplaced &". Use an explicit
  `\begin{aligned}…\end{aligned}` for alignment, or none.
- **`\tag{}` is supported in multiline display math** (2026-10-22). A
  top-level `\tag{…}` makes the multiline pass wrap the block in the outer,
  taggable `gather` environment instead of the inner `gathered` (MathJax
  reports "\tag not allowed in gathered environment" otherwise). Verified
  with the MathJax ams implementation; the rendered output carries the
  `(n)` tag on its row. A single-line `$$…\tag{…}$$` needs no wrapper.
- **Maintenance**: single-maintainer upstream — pinned vendored copy +
  VENDORED.md + install-script pin; re-vendor on upstream releases.

## References

- `extensions/SimpleMathJax/VENDORED.md`
- `tools/install-mathjax.sh` · `dev/config/Extensions.php`
- `tests/e2e/run_math_e2e.py` · `tests/e2e/run_math_ux_e2e.mjs`
- mediawiki.org: Extension:SimpleMathJax (maintained) vs Extension:MathJax
  (unmaintained) vs Extension:Math (tag-only)
