# Decision: classic content-page action toolbar ("Copy internal mention")

- **Status**: Accepted (Oct 1 2026; renamed + normalized Oct 7 2026; the
  proper-name rule replaced by `Category:Proper name` on Oct 19 2026 — see
  `section-auto-anchors-and-proper-name-category.md`)
- **Scope**: `librescience.org` — ordinary content pages (Main, Help,
  Cheatsheets, HowItWorks, …), `includes/Hooks.php` + a new
  `resources/contentpagetoolbar.js`
- **Decider**: Rongzhou (`ron@ronzz.org`)

## Context

The File: page renders two copy buttons inline next to the file-name title
("Copy internal embed code" → `[[File:xxx]]`, or `{{#interactive-svg:xxx}}`
for an interactive SVG with hotspot labels, "Copy direct link" → the media
URL) — `resources/filepage.js` + `Hooks::onBeforePageDisplay`'s `NS_FILE`
branch. Ordinary wiki pages had no equivalent: an editor wanting to link to
the page they were reading had to type `[[Page name]]` by hand (or copy the
URL and convert it).

## Decision

Ordinary content pages render a **classic content-page action toolbar**
inline to the right of the page title (the File: page pattern, `.wb-file-toolbar`
styling). Its first action is **"Copy internal mention"** (renamed from the
misleading "Copy internal reference" — it copies an internal *link*), which
copies the page's `[[…]]` snippet to the clipboard.

- `Hooks::onBeforePageDisplay` adds a branch for existing content pages that
  are NOT entity pages (`Item:`/`Property:`), `Special:`, `File:` or the
  per-kind classic namespaces (`Source:`/`FOSS:`/`Person:`/`Collective:`/
  `Software:`, which already carry the item action toolbar). It resolves the
  snippet through `Spec\MentionSnippet::fromPrefixedTitle()` and sets
  `wbReferenceSnippet`, then loads
  `ext.embeddableContent.contentpagetoolbar`.
- `Spec\MentionSnippet` (pure, unit-tested) builds `[[Page name]]`: in the
  **Main namespace** the first letter is lowercased (sentence case) UNLESS
  the page is in **`Category:Proper name`** — the explicit opt-out added
  Oct 19 2026, which replaced the old "every word starts uppercase"
  heuristic (that kept every capitalised single word, e.g. `Permutation`).
  Titles in every other namespace are left exactly as the page title reads
  (`Help:Contributing`). MediaWiki's capital-links rule makes the Main
  first letter case-insensitive, so the lowercased form resolves identically.
- `resources/contentpagetoolbar.js` renders the button with the same
  copy/fallback primitives as `filepage.js` and reuses the
  `embeddablecontent-gadget-copied` notification. The module is deliberately
  a **content-page toolbar** (not a copy-only module): future page-level
  actions join the same inline row. Its controls are ranked through the shared
  `ext.embeddableContent.toolbar` primitive, so the inline row renders in the
  canonical order **mention → citation → print** (ADR `page-toolbar-order.md`).
- i18n keys `embeddablecontent-contentpage-copymention` / `-hint` (en/fr/eo).
- **Category: pages (Dec 2026)**: `Hooks::wireMentionToolbar()` additionally
  sets `wbCategoryTag = "[[Category:Foo]]"` (no leading colon) and
  `contentpagetoolbar.js` renders a **Copy category tag** button
  (`ca-wb-content-copycategory`, rank 35) beside **Copy internal mention**
  (`[[:Category:Foo]]`). i18n
  `embeddablecontent-contentpage-copycategory` / `-hint` (en/fr/eo).

## Consequences

- Every ordinary content page now makes a tiny extra ResourceLoader request;
  the module is desktop+mobile and needs no API roundtrip (the snippet
  rides a JS config var).
- Entity pages and the per-kind classic pages keep their own toolbars (no
  duplicate button); `File:` keeps its two copy buttons.
- No DB / vocabulary / config-map change.
- Regression coverage: `run_wiki_ux_e2e.mjs` asserts the button is inline
  in the title and copies the normalized snippet byte-for-byte
  (`[[classical mechanics]]` — sentence case; a `Category:Proper name`
  scratch page keeps its capital initial), and `MentionSnippetTest` covers
  the normalization rule.
