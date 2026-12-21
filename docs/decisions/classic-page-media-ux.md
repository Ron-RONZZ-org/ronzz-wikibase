# Decision: classic-page media UX — player share, image viewer, tall figures, selection links

- **Status**: Accepted (Nov 2026)
- **Scope**: classic article pages (main/Help/Cheatsheet/HowItWorks/Forum/
  RonzzIT/RonzzInt and the per-kind classic namespaces) + `File:` pages for
  the player control
- **Decider**: Rongzhou (`ron@ronzz.org`)
- **Amends**: `content-tables-and-fullscreen.md` (image viewer, table icon),
  `media-credits-all-embeds.md` (image links, gallery credit paragraph),
  `fullscreen-removed-open-newtab.md` (viewer element)

## Context

Five reader reports against the classic page:

1. **TimedMediaHandler's end card** — at the end of a video (and when paused/
   idle) the player overlays *"Link to this media"* and *"Embed this media in
   your website"* (`videojs-endcard-share-title` /
   `videojs-endcard-embed-title`, `resources/mw-endcard/mw-endcard.js`,
   registered from `ext.tmh.player.inline`'s `globalConfig.plugins.endCard`).
   The reader wants the popup gone and the same two actions behind a share
   icon in the player's own toolbar.
2. **The image viewer did not match English Wikipedia** — the visible
   "Open in a new tab · File page" text links under every image are noise;
   the file page and the raw media should be reachable from a right-click,
   and the fullscreen view should have Wikipedia-style chrome (file name,
   close, caption, auto-hiding) with authorship/attribution on right click.
   The browser's own right-click menu must keep working (Wikimedia
   behaviour), not be replaced by a custom menu.
3. **A tall thumbnail with little text beside it** left a large empty column
   instead of being arranged below the text.
4. The table fullscreen control was a **text button**; it should be a
   four-corner icon, and a close cross while fullscreen.
5. **No way to link to a precise passage** — editors wanted to select text on
   a page and copy an internal `[[…]]` link (or a URL) that scrolls to and
   highlights the selection.

## Decision

### 1. Player share control (`resources/videoshare.js`)

- Hide `.vjs-mw-endcard` (video **and** audio) with a module style.
- Hook `mw.hook( 'tmh.player.loaded' )` — TMH fires it with the video.js
  player — and insert a share button in the control bar before the
  fullscreen toggle. Players narrower than 200 px are skipped (TMH's tiny
  audio breakpoint would clip it).
- The button opens an OOUI dialog with the File: page link (copy + native
  `navigator.share` when available) and the iframe embed code
  (`<File: page>?embedplayer=true`, sized from the player).
- Loaded on classic pages (via `wireContentLayout`) and `File:` pages
  (including `?embedplayer=true`). **No TMH fork.**

### 2. Image viewer (`resources/mediaviewer.js` + `mediaviewer.css`)

- A plain left click on a File:-linked content image opens a dedicated
  `.wb-media-viewer` layer requested through the **native Fullscreen API**
  (the accepted decision in `fullscreen-removed-open-newtab.md`; the layer is
  fixed-positioned so a refused request degrades to an in-page overlay).
- Dark, English-Wikipedia-style chrome: file name linked to its `File:` page,
  a close cross, and for a gallery the position + prev/next (arrow keys
  too). Caption/credit below the image. **All chrome auto-hides after 5 s**
  without pointer/keyboard activity and reappears on mouse move, touch or
  focus.
- **Right click never calls `preventDefault`**: the browser's native image
  menu (Open image in a new tab, Save image as, Copy image) stays available,
  as on Wikimedia. The `contextmenu` event reveals the attribution card:
  the credit line (author / licence / source), a **Licensing** link to
  `File:…#Licensing` and a **File page** link.
- The viewer swaps to the ORIGINAL media URL (`data-wb-media-url`, recorded
  by `mediaopen.js`), falling back to the thumbnail on error.
- Content images lose the visible `Open in a new tab` / `File page` text
  links: `Media\FileOpenLink` skips `image/*` (audio/video/PDF keep them) and
  `mediaopen.js` skips them for `img`. Galleries keep one credit paragraph
  (now printable, no navigation links).

### 3. Tall figures (`contentlayout.js`)

Measure the text lines actually beside a floated figure (Range client rects
restricted to the figure's vertical band and to the side of the float). When
the text ends **more than 100 px** above the figure's bottom, unfloat the
figure and move it **below the text run**, wrapping consecutive qualifying
figures in ONE centred `.wb-figure-row`. Positions are restored from a
placeholder comment before every debounced resize re-measure.

### 4. Table fullscreen icon

The toolbar button is icon-only: the OOUI `fullScreen` four-corners glyph
normally, a close cross (X) with an "Exit full screen" label while
fullscreen. The glyphs are OOUI SVGs used as CSS masks (theme `currentColor`).

### 5. Precise interlinking (`resources/selectionlinks.js`)

- Selecting text on a classic page shows a two-button icon toolbar:
  **link** (copy the bare `[[Page#wb-sel=<payload>]]`) and **share** (copy the
  absolute URL). The copy-wikitext action was **dropped**: the legacy parser
  output has no DOM→source offset map, so a selection cannot be copied as
  exact source wikitext without silently copying the wrong region.
- The payload is base64url JSON `{ t: text ≤200 chars, p/s: ~30 chars of
  context, h: nearest heading id }`. A custom fragment is required because
  MediaWiki normalizes a native `#:~:text=` fragment (spaces become
  underscores) and the browser then matches nothing; `#wb-sel=` + base64url
  characters survive the parser unchanged.
- On arrival the module decodes the fragment, finds the text
  (whitespace-/case-normalized, scored by the context and heading), scrolls
  it into view and wraps it in `.wb-sel-highlight`. The highlight persists
  until a click or Esc.
- Selection extraction and arrival indexing use the same ignored-node
  predicate (`script`, `style`, `noscript`, the toolbar, the media viewer,
  `.katex-mathml`, `mjx-assistive-mml`). Hidden KaTeX/MathJax accessibility
  MathML duplicates the visible glyph text; excluding it on both sides (and
  from `highlightMatch`) makes selections spanning inline `$…$` math encode
  text that arrival can find and highlight. Covered by
  `tests/e2e/run_wiki_ux_e2e.mjs` (plain + inline-math selection links).

## Follow-up: figures inside separate collapsed blocks (2026-12)

The tall-figure grouping keyed only on the next run break. Two figures inside
two `{{Hidden solution}}` blocks each have no following sibling (`anchor=null`),
so the second block's figure was moved into the FIRST block's centred row. The
grouping now requires BOTH the same run break and the same parent container.
See `extensions/EmbeddableContent/resources/contentlayout.js`.

## Consequences

- **Server output changed** (`FileOpenLink` skips images): a parser-cache
  purge is required on deploy. New i18n keys need a message-blob purge.
- No TMH fork; the end card is suppressed by a module style and its actions
  are re-implemented against the player's own file title.
- No-JS readers keep the File: link (the anchor is not intercepted without
  JS); the viewer's right-click card is a progressive enhancement.
- The table fullscreen control no longer carries visible text; its
  `title`/`aria-label` carries "Full screen"/"Exit full screen".
- Galleries keep one credit paragraph (`wb-gallery-credits`), which prints
  (attribution is not navigation chrome).

## References

- `resources/videoshare.js|css`, `resources/mediaviewer.js|css`,
  `resources/selectionlinks.js|css`, `resources/contentlayout.js|css`,
  `resources/mediaopen.js`, `resources/fileviewer.css`
- `includes/Media/FileOpenLink.php`, `includes/Spec/MediaOpenLink.php`
  (`isImageMime`), `includes/Hooks.php` (`wireContentLayout`, File branch)
- Tests: `tests/Unit/Spec/MediaOpenLinkTest.php` (mime guard), the
  module-source guards and the Playwright checks in
  `tests/e2e/run_pages_e2e.py` / `tests/e2e/run_wiki_ux_e2e.mjs`
- Upstream: `mediawiki-extensions-TimedMediaHandler` REL1_46
  (`resources/mw-endcard/mw-endcard.js`,
  `resources/ext.tmh.player.inline.js`)
