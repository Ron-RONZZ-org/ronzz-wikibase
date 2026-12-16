# Vendored KaTeX

- **Version**: 0.19.1
- **Upstream**: <https://github.com/KaTeX/KaTeX> (npm `katex@0.19.1`)
- **Licence**: MIT (see the upstream `LICENSE`; the vendored files keep their
  upstream headers where present)
- **Files**:
  - `katex.min.js` — the renderer
  - `katex.min.css` — the stylesheet (loads `fonts/`)
  - `fonts/` — the KaTeX font tree (browser-cached, lazy)
  - `contrib/mhchem.min.js` — the official mhchem contrib: adds `\ce{}` and
    `\pu{}` (chemical formulas/equations and physical units)
- **Loading**: the `ext.embeddableContent.katex` ResourceLoader module loads
  `katex.min.js` then `contrib/mhchem.min.js` (mhchem is a UMD extension that
  reads the global `katex`; order matters) and depends on
  `ext.embeddableContent.mathmenu` (the KaTeX right-click Show/Copy TeX
  menu). `resources/math.js` and `resources/inlinekatex.js` render
  `.wb-embed-math` spans and preview/Item-page inline math; the dual-track
  classic-page renderer `resources/contentmath.js` (module
  `ext.embeddableContent.contentmath`, the default renderer) mirrors
  SimpleMathJax's delimiters/server markers and the supported SimpleMathJax
  macro table; `docs/decisions/dual-track-math-rendering.md`.

## Why 0.19.1

0.16.11 (the previous vendored build) rejects a spacing command immediately
before a superscript — e.g. `80\,^{\circ}\mathrm{C}` or `x\,^2` — with
`KaTeX parse error: Got group of unknown type: 'internal'` (upstream KaTeX
issues #3878, #3900, #3801, #3576). 0.19.1 parses those forms. It also keeps
the `htmlAndMathml` output (the `<annotation encoding="application/x-tex">`
that copy handlers read) and the API used here (`katex.render` /
`renderToString` with `throwOnError` / `displayMode`).

## Re-vendoring

```bash
npm pack katex@<version>
tar -xzf katex-<version>.tgz
cp package/dist/katex.min.js package/dist/katex.min.css \
   extensions/EmbeddableContent/resources/katex/
rm -rf extensions/EmbeddableContent/resources/katex/fonts
cp -a package/dist/fonts extensions/EmbeddableContent/resources/katex/
mkdir -p extensions/EmbeddableContent/resources/katex/contrib
cp package/dist/contrib/mhchem.min.js \
   extensions/EmbeddableContent/resources/katex/contrib/
```

Then bump the version here, run the content-item/math E2E, and check
`math.js` / `inlinekatex.js` still use only the stable API.
