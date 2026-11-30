mw.hook( 'wikipage.content' ).add( function ( $content ) {
// mhchem must be loaded for `\ce{}` inside `$…$`/`$$…$$` prose, not only for
// the <chem>/<math chem> tags (which set wgSmjPreloadChem per page). The
// instance config wgSmjUseChem is the authoritative switch.
var useChem = mw.config.get( 'wgSmjUseChem' ) || mw.config.exists( 'wgSmjPreloadChem' );
window.MathJax = {
  // MathJax 4 serves the NewCM font data from a separate package; the
  // installer puts it under resources/MathJax/fonts (see
  // tools/install-mathjax.sh). Without fontPath the loader would fall back
  // to a CDN package path — never allowed on this instance.
  output: {
    font: 'mathjax-newcm',
    fontPath: mw.config.get('wgExtensionAssetsPath') + '/SimpleMathJax/resources/MathJax/fonts'
  },
  tex: {
    inlineMath: mw.config.get('wgSmjExtraInlineMath').concat([['[math]','[/math]']]),
    displayMath: mw.config.get('wgSmjDisplayMath'),
    processEnvironments: true,
    processRefs: mw.config.get('wgSmjDirectMathJax') == 'full',
    processEscapes: mw.config.get('wgSmjDirectMathJax') == 'full',
    // AMS equation numbering. MathJax defaults to 'none', where a \label on
    // an untagged equation is never registered and \eqref renders "??".
    // 'ams' numbers unstarred AMS environments (equation/align/gather), and
    // SimpleMathJaxMultiline wraps a display block carrying a top-level
    // \label in a taggable gather, so `$$…\label{eq:x}$$` is numbered too.
    tags: 'ams',
    packages: useChem ? {'[+]': ['autoload','mhchem']} : {'[+]': ['autoload']},
    macros: {
      AA: "{\u00c5}",
      alef: "{\\aleph}",
      alefsym: "{\\aleph}",
      Alpha: "{\\mathrm{A}}",
      and: "{\\land}",
      ang: "{\\angle}",
      Bbb: "{\\mathbb}",
      Beta: "{\\mathrm{B}}",
      bold: "{\\mathbf}",
      bull: "{\\bullet}",
      C: "{\\mathbb{C}}",
      Chi: "{\\mathrm{X}}",
      clubs: "{\\clubsuit}",
      cnums: "{\\mathbb{C}}",
      Complex: "{\\mathbb{C}}",
      coppa: "{\u03D9}",
      Coppa: "{\u03D8}",
      Dagger: "{\\ddagger}",
      Digamma: "{\u03DC}",
      darr: "{\\downarrow}",
      dArr: "{\\Downarrow}",
      Darr: "{\\Downarrow}",
      dashint: "{\\unicodeInt{x2A0D}}",
      ddashint: "{\\unicodeInt{x2A0E}}",
      diamonds: "{\\diamondsuit}",
      empty: "{\\emptyset}",
      Epsilon: "{\\mathrm{E}}",
      Eta: "{\\mathrm{H}}",
      euro: "{\u20AC}",
      exist: "{\\exists}",
      geneuro: "{\u20AC}",
      geneuronarrow: "{\u20AC}",
      geneurowide: "{\u20AC}",
      H: "{\\mathbb{H}}",
      hAar: "{\\Leftrightarrow}",
      harr: "{\\leftrightarrow}",
      Harr: "{\\Leftrightarrow}",
      hearts: "{\\heartsuit}",
      image: "{\\Im}",
      infin: "{\\infty}",
      Iota: "{\\mathrm{I}}",
      isin: "{\\in}",
      Kappa: "{\\mathrm{K}}",
      koppa: "{\u03DF}",
      Koppa: "{\u03DE}",
      lang: "{\\langle}",
      larr: "{\\leftarrow}",
      Larr: "{\\Leftarrow}",
      lArr: "{\\Leftarrow}",
      lrarr: "{\\leftrightarrow}",
      Lrarr: "{\\Leftrightarrow}",
      lrArr: "{\\Leftrightarrow}",
      Mu: "{\\mathrm{M}}",
      N: "{\\mathbb{N}}",
      natnums: "{\\mathbb{N}}",
      Nu: "{\\mathrm{N}}",
      O: "{\\emptyset}",
      oiint: "{\\unicodeInt{x222F}}",
      oiiint: "{\\unicodeInt{x2230}}",
      ointctrclockwise: "{\\unicodeInt{x2233}}",
      officialeuro: "{\u20AC}",
      Omicron: "{\\mathrm{O}}",
      or: "{\\lor}",
      P: "{\u00B6}",
      pagecolor: ["",1],
      part: "{\\partial}",
      plusmn: "{\\pm}",
      Q: "{\\mathbb{Q}}",
      R: "{\\mathbb{R}}",
      rang: "{\\rangle}",
      rarr: "{\\rightarrow}",
      Rarr: "{\\Rightarrow}",
      rArr: "{\\Rightarrow}",
      real: "{\\Re}",
      reals: "{\\mathbb{R}}",
      Reals: "{\\mathbb{R}}",
      Rho: "{\\mathrm{P}}",
      sdot: "{\\cdot}",
      sampi: "{\u03E1}",
      Sampi: "{\u03E0}",
      sect: "{\\S}",
      spades: "{\\spadesuit}",
      stigma: "{\u03DB}",
      Stigma: "{\u03DA}",
      sub: "{\\subset}",
      sube: "{\\subseteq}",
      supe: "{\\supseteq}",
      Tau: "{\\mathrm{T}}",
      textvisiblespace: "{\u2423}",
      thetasym: "{\\vartheta}",
      uarr: "{\\uparrow}",
      uArr: "{\\Uparrow}",
      Uarr: "{\\Uparrow}",
      unicodeInt: ["{\\mathop{\\vcenter{\\mathchoice{\\huge\\unicode{#1}\\,}{\\unicode{#1}}{\\unicode{#1}}{\\unicode{#1}}}\\,}\\nolimits}", 1],
      varcoppa: "{\u03D9}",
      varstigma: "{\u03DB}",
      varointclockwise: "{\\unicodeInt{x2232}}",
      vline: ["{\\smash{\\large\\lvert #1}", 0],
      weierp: "{\\wp}",
      Z: "{\\mathbb{Z}}",
      Zeta: "{\\mathrm{Z}}"
    },
    environments: {
      displaymjx: ["", ""]
    }
  },
  options: {
    // The contextual menu is the accessibility control surface. Its settings
    // are DEFAULTS: a user can switch Speech/Braille/Explorer on from the
    // right-click menu, and MathJax's checkLoading render action loads the
    // needed a11y components on demand. Defaults are chosen to avoid the
    // ~9x HTML growth of generated speech/Braille attributes on every page:
    //   - enrich: true  — REQUIRED for the speech/Braille menu items to work
    //     (disabling enrichment greys them out; that was the old state).
    //   - speech/braille: false — opt-in; no speech attributes by default.
    //   - assistiveMml: true — hidden MathML for screen readers.
    enableMenu: mw.config.get('wgSmjEnableMenu'),
    menuOptions: {
      settings: {
        enrich: true,
        speech: false,
        braille: false,
        assistiveMml: true
      }
    },
    ignoreHtmlClass: mw.config.get('wgSmjIgnoreHtmlClass'),
    processHtmlClass: "mathjax_process|smj-container"
  },
  chtml: {
    scale: mw.config.get('wgSmjScale'),
    displayAlign: mw.config.get('wgSmjDisplayAlign')
  },
  loader: {
    load: ['ui/safe','[tex]/autoload'].concat(useChem ? ['[tex]/mhchem'] : [])
  },
  startup: {
    elements: mw.config.get('wgSmjDirectMathJax') == 'none' ? ["span.smj-container"] : null,
    pageReady: () => {
      return MathJax.startup.defaultPageReady().then(() => {
        $("span.smj-container > .MathJax").parent().css('opacity',1);
      });
    }
  }
};
(function () {
  var script = document.createElement('script');
  script.src = mw.config.get('wgSmjUseCdn')
    ? 'https://cdn.jsdelivr.net/npm/mathjax@4/tex-chtml.js'
    : mw.config.get('wgExtensionAssetsPath') + '/SimpleMathJax/resources/MathJax/tex-chtml.js';
  script.async = true;
  document.head.appendChild(script);
})();
});
