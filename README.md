# ronzz-wikibase

Customization project for **Libre Science** (**librescience.org**) — the
self-hosted Wikibase (structured-data wiki). The former host
`wikibase.ronzz.org` redirects to `librescience.org`.

[![CI](https://github.com/Ron-RONZZ-org/ronzz-wikibase/actions/workflows/ci.yml/badge.svg)](https://github.com/Ron-RONZZ-org/ronzz-wikibase/actions/workflows/ci.yml)
[![License: GPL-2.0-or-later](https://img.shields.io/badge/license-GPL--2.0--or--later-blue.svg)](LICENSE)

The v1 plan lives in
[**GitHub issue #6**](https://github.com/Ron-RONZZ-org/ronzz-wikibase/issues/6)
(fresh-instance bootstrap + EmbeddableContent + WikibaseCitation).

## Status

| Deliverable | Status |
|---|---|
| D1 — vocabulary manifests + import scripts | implemented |
| D2 — seed orchestrator | implemented (`seed/`) |
| D3 — EmbeddableContent end-to-end | implemented |
| D4 — WikibaseCitation (citeproc-php) | implemented |
| D5 — tests & acceptance (unit + E2E + XSS + page flows) | implemented |
| D6 — deployment + docs | **deployed to production Aug 17 2026** (seeded + verified) |
| Issue #7 — external-authority entity creation | implemented + deployed (`Special:AddPerson` / `AddSource` / `AddCollective`, fetch layer, citation type/source overhaul) |
| Issue #11 — special-page visibility + `Special:Embed` 500 | fixed + deployed (`getDescription()`/`setHeaders()`, `showErrorPage()`, regression E2E) |
| Issue #12 — external-search UX | implemented + deployed (search → select → review → create, manual fallback, detailed candidates) |
| Embeds + autocomplete polish (PRs #15–#19) | implemented + deployed (visible toolbar w/ absolute snippet + language selector, bare-fragment embeds, KaTeX math + highlight.js code in a minimal embed skin, entity-combobox autocomplete, `describes`/`implementation of` fields, all-language quotation input, subdued provenance/printfooter) |
| Issue #26 — FOSS software documentation | implemented + deployed (FOSS namespace NS 2008/2009, 9 software properties + `free and open-source software` class Q179, `Template:FOSS`/`FOSS:Main`, `Special:AddSoftware` with Wikidata→GitHub fetch, creates item + `FOSS:` page + sitelink in one flow) |
| Add-flow follow-up — URL-first fetch, content review, per-class pages, fictional characters | implemented (awaiting deployment): website/webpage URL entry with SSRF-guarded metadata autofill, fetched page content (OpenAlex abstract/keywords, Wikipedia intros/Plot/Lyrics, site metadata) reviewed on a dedicated step and written to per-class `Source:`/`Person:` pages, `Special:AddFictionalCharacter`, entity-only Journal, access N/A mode, CC BY-SA data rights, combobox-autocomplete fix — see `docs/decisions/add-flow-followup.md` |
| Upload enhancements — `Special:Upload` + Add\* portrait/logo, Wikimedia 429 fix | implemented (awaiting deployment): browser-side Wikimedia metadata fetch + rate-limited server fetch layer (the `fceb99d` 429 fix), `api.php?action=uploadmeta`, semantic license combobox on `Special:Upload` (replacing the core dropdown), image author + additional-license-info fields, single max-size note, item-per-upload (sitelinked `image`-class items), shared `ImageUploadHelper` for the Add\* portrait/logo sections with the "I will upload a {image}" toggle + validate button + attribution statements — see `docs/decisions/upload-enhancements.md` |
| Diagrams (Extension:Diagrams, vendored) | implemented + CI green (awaiting deployment): `<uml>` (PlantUML) / `<graphviz>` / `<mscgen>` server-side (local binaries → SVG cached in the wiki file store) + `<mermaid>` client-side (bundled mermaid.js), PlantUML pinned jar (1.2026.6) running under the **SANDBOX** security profile, dedicated diagrams E2E — see `docs/decisions/diagrams.md` |
| Autofill confirm + Special:Update\* | implemented (awaiting deployment): entity-typed fields auto-filled from fetched source data are matched (exact label → fuzzy `EntityLabelMatcher`), prefilled AND confirmed with a "we think this corresponds to {label} (Q#)" banner ([Yes, that's right] / [No, let me correct]); the Add\* portrait/logo Validate button + Special:Upload license autofill wiring fixed (id → inner input → `input[name=…]`); new `Special:UpdatePerson` / `UpdateSource` / `UpdateCollective` / `UpdateSoftware` / `UpdateFictionalCharacter` pages re-edit an existing item with the exact same fields as its Add\* page (prefilled, update on submit, uploads preserved, classic page renamed on a label change), reachable via an "Update basic information" button under the Item-page title — see `docs/decisions/autofill-confirm-update.md` |
| Add\* image & place fixes | implemented (awaiting deployment): (1) **statement-driven infobox image** — `{{#item-image:}}` renders the item's `image` statement in `Template:Collective`/`Person`/`FOSS-Infobox` (`{{{logo|{{#item-image:}}}}}`), fixing classic pages whose skeleton predates the logo param (e.g. `Collective:National Geographic Partners`); (2) **Wikimedia URL percent-decoding** — encoded file names (`%28`/`%29`) in thumb URLs now reach the Commons API decoded, ending the "fetch failed: HTTP http-bad-status" fallback; (3) **AddPerson place of birth/death label match** — the harvested Wikidata QID is replaced by the place label, matched against local items with the [Yes]/[No] confirmation banner (no match → "External record: …" hint) — see `docs/decisions/infobox-image-from-statement.md` |
| Add-flow round 3 — official website, webpage parent, label suffix, toolbar | implemented (awaiting deployment): `Special:AddPerson`/`AddCollective` gain the shared **official website** URL field (P856-aligned, same property as AddSoftware; `Template:Person` gains the infobox row); `Special:AddSource/webpage` **auto-infers the parent Website** from the page URL's site root (autofill-confirm banner on a match, "No record found for {root} — add the website first" hint on none); `Special:AddSource` labels carry the **class disambiguation suffix** ("The Hobbit (Book)", "Example Domain (Website)") in the field default AND at creation (idempotent; updates keep the stored label as-is); the Item-page toolbar is **one row** ("Update basic information" + copy embed + copy citation) with a **citation format chooser** (APA/Vancouver/BibTeX/RIS) — see `docs/decisions/addflow-round3.md` |
| Aug 30 batch — duplicate-citation merge | implemented (awaiting deployment): `{{#cite:Q}}` cited several times on a page renders **one footnote per source** (N backlinks) instead of one footnote per use — stock Cite merges only named refs, so the rendered references list is post-processed (`ReferencesMerger` in WikibaseCitation's `ParserAfterTidy` hook, gated to pages that cited entities; named refs and `group=` lists untouched) — see the extensions AGENTS.md |
| Aug 30 batch — webpage parent host-match auto-assign | implemented (awaiting deployment): `Special:AddSource/webpage` now matches the **normalized root-URL host** against website items' URL statements via WDQS (one query; `sparqlUrl` config key, seed-emitted) and **auto-assigns the parent silently** on an exact host match — no [Yes/No] click, deterministic, works even when the site blocks metadata fetching. The site-name inference (banner/hint) remains the fallback when WDQS is unavailable or stale. `SiteRootMatcher` (pure, unit-tested) — see the extensions AGENTS.md |
| Aug 30 batch — OSM place fields | implemented (awaiting deployment): `Special:AddPerson`/`UpdatePerson` place-of-birth/death fields are **OpenStreetMap search comboboxes** (Nominatim, browser-first) storing the canonical `node|way|relation/<id>` on NEW external-id properties (`place of birth (OSM)` / `place of death (OSM)`, formatter URL → openstreetmap.org) — no more manually-created place items. Harvested Wikidata place labels are **auto-matched on Nominatim at harvest-on-pick** with the fetch-match-confirm [Yes/No] banner (the portrait-license pattern); no match → an OSM search hint. A raw place name is rejected on submit (`OsmPlace` server gate). `Template:Person` renders the rows as OSM links. See `docs/decisions/osm-places.md` |
| Aug 30 batch — semantic-first image facts + Add\* upload fixes | implemented (awaiting deployment): the logo/portrait **license/author/license-info now attach to the FILE** — every Add\* upload creates its sitelinked `image`-class item (`ImageItemCreator`, the Special:Upload model) and the File page carries the `== License ==`/`== Attribution ==` blocks; the consumer entity carries only the `image` statement. **Reuse-existing mode** hides the image-fact fields (the reused file already has them) and needs no license. Destination file names are **whitespace→dash normalized** (`European Space Agency` → `File:European-Space-Agency-logo.png`). The validate probe **reads SVG/JPEG-SOF/PNG/GIF/BMP/WebP dimensions** from the capped body (the "probe is capped at 131072 bytes" logo-URL warning is gone). `Special:AddSource`'s **access file survives the content review step** (beforeCreate is idempotent — no more "Select a file to upload."). New **`intergovernmental organization`** class on `Special:AddCollective` (UN/WHO) — see the extensions AGENTS.md |
| Content "Add more" + markup-label page fix + Update\* access collapse | implemented (awaiting deployment): the v1 content pages (`AddQuotation`/`AddCodeSnippet`/`AddMath`) prefill the **label with the parenthetical class marker** (`(quotation)`/`(code snippet)`/`(math snippet)`) and gain an **"Add more"** submit button — creates the item, reopens the page with the provenance carried over (label reset to the prefill, payload empty) for rapid entry from the same source/author. **Harvested titles with HTML markup (`<i>…</i>` from OpenAlex) are now stripped** before they become labels/page titles — the Q1232 bug: the markup made the `Source:` page title invalid, so the classic page was silently skipped (fix + a visible warning when a title is still unusable, + the Update* flow heals missing pages, + `tools/backfill_classic_pages.py` for already-orphaned items). `Special:UpdateSource` **collapses the access section** behind an "I will update the resource access instructions" checkbox (unchecked = access statements untouched). Content-page submits are login-gated. See `docs/decisions/add-more-and-access-collapse.md` |
| Inline LaTeX math — `$…$` (SimpleMathJax, vendored) | implemented + CI green (awaiting deployment): client-side **MathJax 4.1.3** typesetting of `$…$` inline and `$$…$$` display math in page prose (plus the `<math>` tag form); self-hosted MathJax 4 assets + NewCM font (`tools/install-mathjax.sh`, never a CDN); v4 fixes the invisible `\overline`/`\underline` bug; KaTeX rendering of the structured math-snippet items (`Special:AddMath`) unchanged — see `docs/decisions/inline-latex-math.md` |
| Sep 2026 UX batch | implemented + CI green (awaiting deployment): (1) the Add\* **autofill-confirm [Yes]/[No] buttons are delegated** at document level — the OOUI HTMLForm re-creates autoinfuse field layouts from `data-ooui`, orphaning per-node handlers (the dead AddPerson place-of-birth confirm); (2) **Item pages of source items gain "Copy internal citation"** (bookExcerpt has no classic page — the Item page is the cite surface); (3) the Item toolbar's **Copy embed code offers internal `{{#content:Q42}}` vs external iframe**; (4) **AddSource live label preview** (the class-suffix final label shown beside the Title field as you type); (5) **`Special:QuotationsOf` renders each quotation as a blockquote**; (6) **`Special:ChildItemsOf/<Qid>` + `{{#child-items-of:}}`** list a source's child items (book → excerpts, channel → videos); (7) **OSM place labels** — `Person:` pages show the human-readable Nominatim label linked to the OSM map, stored at create/update (`place of birth/death (label)` properties) with `tools/backfill_osm_place_labels.py` for existing items — see `docs/decisions/ux-batch-2026-09.md`, `source-children-listing.md`, `place-labels.md` |
| LanguageBar — automatic languages bar | implemented + CI green (awaiting deployment): the `{{Languages}}` static-translation bar is included by default on every content page (Main/Help/Cheatsheet/HowItWorks/FOSS/Person/Source/Collective/Software) via the `OutputPageBeforeHTML` hook; `Template:Languages` becomes `{{#languagebar:}}` (single markup source); entity/Template/Category/MediaWiki/Special/talk/Forum and the gated RonzzIT:/RonzzInt: namespaces excluded — see `extensions/LanguageBar/AGENTS.md` + `docs/decisions/automatic-languages-bar.md` |
| CodeBlockSpaces — literal spaces in code blocks | implemented + CI green (awaiting deployment): a `ParserAfterTidy` hook restores `&#160;`/`&nbsp;` → space inside `<pre>`/`<code>`, reverting MediaWiki core's **French-space armoring** (which turns the space before `! ? : ; %` into a non-breaking space everywhere — code included). The NBSP leaked into copied code (the SyntaxHighlight copy button copies `textContent`), so a pasted Vim `\=` command died with `E488: Trailing characters` and wiped the katex content; prose typography is untouched — see `extensions/CodeBlockSpaces/AGENTS.md` + `docs/decisions/code-block-spaces.md` |
| AddSource round 4 — optional fields, multi-value jurisdiction, international marker, `text` class | implemented (awaiting deployment): **title is the only required field** (authors optional everywhere — a text of unknown authorship is legitimate); the legal texts' **territorial jurisdiction is multi-value** (comma-separated OSM ids + a JSON label map, rendered by `{{#osm-place:jurisdiction}}`); a per-class **"This is an international …"** checkbox replaces the jurisdiction for international texts (new string `international` marker); a new **`text`** catch-all class (Q234460, `Source:` pages transclude `Template:Text`); and the `Special:AddSource/treaty/manual` **`TypeError` 500 fixed** (`createItemAndRedirect`/`onDuplicateCreateSubmit` now return `bool|string`) with a regression E2E — see `docs/decisions/addsource-improvements.md` |
| Add\* form fixes — case-insensitive search, combobox scope, Update prefill, title normalization, NewItem pages | implemented (awaiting deployment): (1) `action=entitysearch` matches labels/aliases **case-insensitively** (`CONVERT(wbx_text USING utf8mb4)`, anywhere in the term — `APACHE` now finds "Apache License 2.0"); (2) the entity-combobox **class scope rides the OOUI widget data** (survives the HTMLForm auto-infusion, which drops DOM attributes) so the operating-system field no longer suggests "The Linux Foundation"; (3) `Special:UpdateSoftware` **prefills the entity comboboxes + programming language** and the page-kind radio; (4) **page titles auto-normalize** (`# < > [ ] { } |` → `-`, label unchanged) so a "C#"/"A|B" label still gets a classic page; (5) **`Special:NewItem` auto-creates a Main-namespace sitelinked page** titled with the label (a `PageSaveComplete` hook gated to the NewItem request) — see `docs/decisions/add-forms-fixes-2026-09.md` |
| Label→title capitalization + Main-page→item reverse hook (the Q1862 bug) | implemented (awaiting deployment): (1) **`Spec/PageTitle::fromLabel`** is the ONE label→title contract — `Title::makeTitle` does not capitalize the first letter and `isValid()` rejects a lowercase-initial title, so a "vector space" label silently got no page and no sitelink; all four label→title sites (Add\*/Update\*/API + the NewItem hook) now capitalize per namespace while the item label keeps its case; (2) **`Flow/PageItemCreator`** — a NEW Main-namespace page auto-creates (or reuses) its sitelinked item (label = the page title, content language), the reverse of the NewItem hook; (3) `tools/backfill_page_items.py` heals the pages created before it (dry-run default) — see `docs/decisions/label-title-and-page-item-linking.md` |
| Upload SVG-thumbnail source + source-radio preservation | implemented (awaiting deployment): a pasted Wikimedia **SVG thumbnail** URL (`…/thumb/…/Name.svg/NNNpx-Name.svg.png`) now fetches the **original SVG** instead of the PNG rendition — better scaling, and no more `filetype-mime-mismatch` (a PNG under the `.svg` destination name derived from the file title). Applied in the browser blob fallback, the server-side URL upload and the metadata probe (`WikimediaFileUrl::originalSvgUrl`, mirrored in `resources/uploadmeta.js`); the **original SVG URL** is recorded as the File-page Source. A converted-upload **error re-render keeps the user's original source radio** (the `wbUploadmetaSourceType` marker + `UploadHooks`/`SpecialAddExternalEntity` restore) instead of falling back to "Source filename" — see `docs/decisions/upload-enhancements.md` (round 5) |
| Rich content + math note + content-page reference toolbar | implemented (awaiting deployment): quotation payloads are **full wikitext** — `[[File:…]]` media, links, emphasis and `$…$` render on `{{#content:}}`, `Special:QuotationsOf` and the embed surfaces via the new `Content/RichTextRenderer` (parser output substituted after the embed sanitizer; `RenderResult` carries the extra modules). Math items gain an optional **accompanying note** (new `note` string property, rendered below the expression; `{{#content:Q…|noNote}}` suppresses it). Ordinary content pages gain a **"Copy internal reference"** button (`[[Page name]]`) inline next to the title — see `docs/decisions/rich-content-and-math-note.md`, `content-page-reference-toolbar.md` |
| Content-item preview + conditional infobox rows + Person quotations | implemented (awaiting deployment): (1) the **`Special:AddMath` Note preview renders wikitext** through `action=parse` (links/emphasis/media now match the real page; inline `$…$` still KaTeX-typeset); (2) a **content item's Item: page renders its embed fragment below the entity toolbar** (quotation/math/code — `ext.embeddableContent.contentpreview` fetches `action=embed`); (3) new **`{{#statement-row:Label|property}}`** emits a complete infobox row only when the item has data (ParserFunctions `#if` is not installed) — the ~30 classic-page templates are migrated by `tools/rewrite_infobox_templates.py`; (4) new **`{{#quotations-by:}}`** + `Special:QuotationsOf/<Qid>/author` render a **"Quotations" row on Person: pages** (the `attributed to` predicate), with author-page cache invalidation — see `docs/decisions/content-preview-and-infobox-rows.md` |
| Label-sync + law "Add more" + law embed code | implemented (awaiting deployment): (1) a **direct label edit** (Item page / `wbeditentity` / MCP) on an item whose classic page exists **renames the page to the new label's title, leaving a redirect**, and re-points the sitelink (`PageSaveComplete` → `Flow/ClassicPageLabelSync`, sharing `Flow/ClassicPageRenamer` with the Update* forms; backtracking moves the page over the redirect); (2) **`Special:AddSource/law` gains the "Add more" submit** — creates the provision + its `Source:` page, reopens the form at `?addmore=1&created=<Qid>&parent=<Qid>` (parent preserved, reference code/clause/translations reset) and shows the success popup ("Update basic information" / "Copy embed code" / "Copy citation"); (3) **legal provisions are embeddable** — `ContentRenderer` recognizes the `law` class (quotation payload + `translation` claims), so the provision's `Source:` page carries the **"Copy embed code"** button (internal `{{#content:Q}}` vs external iframe), with the quotation `lang=fr|eo|all` syntax — see `docs/decisions/classic-page-label-sync.md`, `addsource-law-addmore.md`, `law-embed-code.md` |
| Dec 2026 — law-item UX + page toolbars + Wikibase fork | implemented: (1) law-corpus statement **GUID backfill/writer fix** (Q4951 claims); (2) **law Item: page preview** (`contentKindForItem` accepts `law`); (3) law attribution via the new shared `Content/Attribution` helper — internal `{{#content:}}`, external `Special:Embed` footer (`wb-embed-law-source`) and preview, plus shared JS `ext.embeddableContent.attribution`; (4) `sectionactions` now depends on `mentioncontext` (fixes missing per-section controls on User:/Help:), and the page-level mention/citation toolbar loads on all classic article pages; (5) narrow Wikibase extension fork patch for the connected-redirect tracking category (Forgejo canonical, GitHub mirror CI) — see `docs/decisions/law-item-page-and-embed.md`, `wikibase-fork.md` |

| Upload-another: destination tab + fetch POST | implemented: the "Submit and upload another" flow opens the File: page in a destination tab but POSTs through a same-origin `fetch` in the original tab (an iframe is impossible: Special:Upload sets `X-Frame-Options: DENY`); a failed upload shows the error inline, keeps the file, refreshes a stale CSRF token and closes the destination tab; a duplicate/exists warning shows the stock warning page immediately (no Review interstitial) — see `docs/decisions/upload-another-fetch.md` |
| Vector 2022 + sun/moon quick toggle | implemented: the default skin moves to `vector-2022` (native day/night/OS theme) and the new `extensions/ThemeToggle` house extension adds a sun/moon button next to the Appearance menu, persisting the skin's own `vector-theme` preference — see `docs/decisions/vector-2022-theme-toggle.md` |
| Animations — JS/SVG as content | implemented + CI green: the `Animation:` namespace (2020/2021, content model `text`, subpages) holds a **complete HTML document per animation**; `{{#animation:Page}}` embeds it in a `sandbox="allow-scripts"` (never `allow-same-origin`) iframe served by `Special:AnimationFrame`, with a no-egress CSP, the size declared once via `<meta name="animation-viewport">`, the caption from the page's own `<title>`/description, revision-pinned embeds purged on edit, `Animation:Lib/*.js` served as `text/javascript`, and the documented CDN allowlist (`$wgAnimationScriptSources`) — adding an animation is a page edit, never a deploy. The **Animation: page shows the animation itself** (not its raw source), with a **Copy internal embed code** / **Download source** toolbar; embeds are capped at the native width and centred — see `docs/decisions/animations.md` |
| Interactive SVG figures | implemented (awaiting deployment): `{{#interactive-svg:File.svg|300px|center|Caption}}` (a small `extensions/InteractiveSvg` parser-function extension) inlines an uploaded SVG whose `inkscape:label` hotspot/bubble groups open info bubbles on hover/focus/tap. Positions/options mimic `[[File:…]]` (width, `left|right|center|none` alignment, default centre; caption wikitext); the caption row follows `{{#animation:}}` (caption + **Open full size** raw-SVG new tab + **File page** + the automatic credit); the old `Template:Interactive SVG` + `MediaWiki:InteractiveSvg.js` gadget is retired — see `docs/decisions/interactive-svg.md` |
| Animation: move guard + item sync + centring (2026-12) | implemented: the namespace is **closed** (`MovePageIsValidMove` refuses a move into or out of `Animation:`); an in-namespace rename keeps the sitelinked item on the page (`Flow/AnimationPageMover` — the item is found by the OLD title's sitelink, the default `<leaf> (Animation)` label is refreshed only while it is still the default, a custom label is conserved, and a page with no item gets one created as a new animation); the **full-size tab** (`full=1`) and the **downloaded source** (`download=1`) centre the document while the inline embed and plain `action=raw` stay untouched; **wikitable fullscreen** centres a table that fits (a larger table keeps its scroll) — see `docs/decisions/animations.md`, `docs/decisions/animation-entities.md` |
| 2026-12 UX batch (upload / section return / content-form preview) | implemented: a duplicate/exists **Special:Upload warning shows the stock warning page immediately** (the response's stash form is re-submitted; the old "Review" click that silently cancelled the upload is gone); a section **Cancel** returns to the edited section (core `[edit]`, "Add section below", page-level "Add section"), and "Delete section" cancels to the deleted section / redirects to the next remaining heading; the **content-form live preview** is now shared by Add/Update Math, Quotation and CodeSnippet and shows the **attributed-to / source** labels — see `docs/decisions/upload-another-fetch.md`, `section-controls-editpage-editor.md`, `content-preview-and-infobox-rows.md` |
| Dec 2026 UX follow-up — cited-section anchors, Content format, inferred sources, animation info | implemented: (1) section **Copy internal mention / Copy URL** ignore rendered footnote markers, so `=== History<ref>{{#cite:Q4666}}</ref> ===` links `#History` (not `#History_1`) on every classic article page; (2) Add/UpdateMath replace the free-wikitext checkbox with a **Content format** radio (KaTeX default / Wikitext, short help); (3) Add/UpdateMath/Quotation **infer `source` items** from `<ref>{{#cite:Q…}}</ref>` in the content/notes/translations, with `maintenance/backfillContentSourceRefs.php` (Q4747 backfilled); (4) `{{#animation:}}` captions group **Open full size** + **Animation info**, the `full=1` tab carries the same Animation-info link, and the `Animation:` page shows a **centred metadata infobox** below the frame — see `docs/decisions/section-auto-anchors-and-proper-name-category.md`, `addmath-free-wikitext.md`, `content-source-refs.md`, `animations.md` |
| Vector 2022 page actions + explicit section anchors | implemented: the page-wide **Add section** action uses the `appendsection` view key/`ca-appendsection` class, so Vector 2022's `removeAddTopicButton()` no longer strips it from the Views row (the title-bar button it used to substitute pointed at core `section=new`); every section's **Copy internal mention / Copy URL** now prefers the explicit `{{anchor|…}}` target over the unlinkable generated heading id (math headings), falling back to the heading id — see `docs/decisions/section-controls-editpage-editor.md` |
| Userspace titles + Main-namespace subpages | implemented: `User:<name>/<page>` renders `<page> by @<name>` (the author links to the user page; `by` is i18n, root user pages unchanged) — see `docs/decisions/userspace-title.md`; `$wgNamespacesWithSubpages[NS_MAIN]` is now true, so nested content trees such as `Matrix/Practice/Matrix_multiplication` are real subpages — see `docs/decisions/subpages.md` |
| Wiki page sync bot login | fixed docs + tooling: bot passwords log in as `User@AppId`, so the secret is `RonzzWikiSync@GitHub` (the bare name produced "Incorrect username or password"); new `wiki_pages.py login` / workflow `mode=login` credential check; the rotation procedure deletes the `bot_passwords` row after invalidation — see `docs/decisions/wiki-pages-parity.md` |
| `Cheatsheets` → `Cheatsheet` namespace rename | implemented: namespace 2000 is renamed (canonical `Cheatsheet:`), with `$wgNamespaceAliases['Cheatsheets']` as the redirect-equivalent; Q55/Q77 sitelinks and in-content links updated, `Category:Cheatsheets` unchanged — see `docs/decisions/namespace-rename-cheatsheet.md` |
| October 2026 Add\* UX batch | implemented: (1) the append editor redirects to the **section just added** (topmost heading anchor, target-section fallback); (2) AddQuotation's **Attributed to** typeahead is scoped to the agent classes (no more Q2413 `document` suggestions); (3) **house CSS uses Codex theme tokens** — the AddPerson place-of-birth banner text is readable in night mode, with a `ThemeTokensTest` regression guard; (4) **BCE dates** are signed text values (`-0384-01-01`) stored as negative Julian-calendar TimeValues (the Q868 report); (5) new **`transcript`** AddSource class (manual-only, metadata-only: title/description/language/authors/year/access; CSL `document`) — see `docs/decisions/add-ux-batch-2026-10.md` |
| Nov 2026 — Item-page "Copy internal mention" | implemented: an `Item:` page whose item is sitelinked to a classic per-kind page (`Source:`/`Person:`/`Collective:`/`FOSS:`/`Software:`) renders the same **Copy internal mention** button as that page — the snippet targets the CLASSIC page (`[[Person:Carl David Anderson|Carl David Anderson]]`, italic on `Source:`), never `[[Item:Q…]]`; an item with no classic page renders none. Resolves the item→page link via the new `Spec/ItemPageTitle` (`getSiteLinksForItem()`) — also fixing four silently dead `getLinkForItemId()` call sites: `Special:ChildItemsOf`'s classic-page links and the quotation/child-listing parent-page cache invalidators — see `docs/decisions/mention-and-quotation-attribution.md` |
| Nov 2026 — Wikimedia file-page URLs upload the image | fixed: a Wikipedia/Wikimedia **`File:` description page** URL (e.g. `https://en.wikipedia.org/wiki/File:Standard_Model_of_Elementary_Particles.svg`) fetched metadata but never the image — the URL is HTML. The file's **own wiki API** is now queried (resolves Commons AND locally hosted non-free files) for `imageinfo.url` (the direct bytes URL) + a preview `thumburl`; the browser blob fallback and the server-side `UploadFromUrl` resolve that direct URL before fetching (`Special:Upload` URL mode and the Add\*/Update\* portrait/logo fields) — see `docs/decisions/wikimedia-file-page-upload.md` |
| Nov 2026 — author resolution + semantic File pages + collective class | implemented (awaiting deployment): **(1)** `Special:AddSource` accepts a pasted author list, resolves all names against Person items in one call (`action=authorresolve`), requires an explicit per-name decision, and creates/reuses/updates Persons in one write (`action=addsource` author params; MCP `embeddable-resolve-authors`); the 28 legacy “Group of humans” author items are backfilled with `has member` membership and their sources relinked to the individual Persons by `tools/backfill_group_members.py` (the groups are kept and relabelled to the auto-label style). `Special:AddCollective`/`UpdateCollective` gain the Members panel, and `Special:AddSource` expands a group author to its members. **(2)** File pages use `{{#image-facts:}}` (semantic-first), `Special:UpdateFile` edits the image item and uploads a new version from a local file/URL, and an edit-page banner points metadata edits there; `maintenance/backfillImageFacts.php` migrates the static blocks. **(3)** `Special:UpdateCollective` can reclassify. **(4)** new `affiliated with` (P1416) multi-value person field — see `docs/decisions/nov-2026-author-file-updates.md` |
| Nov 2026 — internal-use (copyright-restricted) access files | implemented: `Special:AddSource`/`UpdateSource` gain **“No public licence (internal use only)”** for `file`/`download`; the licence is auto-recorded as **All rights reserved** (new preseed), and the bytes are gated to logged-in readers with a signed cookie + a filesystem marker checked by nginx `secure_link` (no PHP per image; public files untouched). Anonymous readers see the copyright/login message on the File: page (description stays public), `Special:SourceFile` and `[[File:…]]`; logged-in readers keep the normal File: page, thumbnails, embeds and preview/download. Direct `thumb.php`/`img_auth.php` bypasses are blocked. `maintenance/syncInternalFileMarkers.php` rebuilds the markers after a restore — see `docs/decisions/internal-use-files.md` |
| Nov 2026 — access-file entities + multi-author upload + PDF viewer | implemented: each AddSource access **file** is now a sitelinked `access file` item (`instance of access file`, `file` URL, `license`); the source links via `has access file` with `access status` + **language** qualifiers (language defaults to the source language; the Source: page renders `PDF: en|fr`). The access licence is the classic semantic entity combobox. `Special:Upload`/`UpdateFile` and the Add-image dialog accept **multiple comma-separated author entities**, and an empty author + a source inherits the source's authors (warning only when author AND source are empty). `File:` PDFs render in the browser's native viewer (the fullscreen control was later removed — see `docs/decisions/fullscreen-removed-open-newtab.md`). Backfill: `tools/backfill_access_files.py` — see `docs/decisions/access-file-entities.md`, `upload-multi-author-inference.md`, `file-pdf-viewer.md` |
| Nov 2026 — namespace index + archive print + multi-author citations | implemented: content-page H1s render the namespace name as an **index link** (new `Special:EntityIndex/<namespace>`: top-level non-redirect pages, alphabetical, `from` cursor pagination, `limit` 10–200/default 100) with "in" muted; `Source:*/archivedText` gains a `<br><a>Dismiss</a>` banner (night-mode-safe theme tokens) and a **special print cover** naming the source work + archive provenance (no contributor line, source-title PDF filename; cover default-checked); the AddSource archive-help line is removed; WikibaseCitation now emits **all author statements** (Q2937's 22 authors) and maps `scholarly article` → `article-journal` — see `docs/decisions/nov-2026-source-index-archive-print-citations.md` |
| Nov 2026 — search-first author creation + content/upload author panels | implemented (awaiting deployment): the AddSource author/collective **create** dialog starts with the external-authority **search step** (the real `Special:AddPerson`/`AddCollective` page with `?name=…&autofetch=1`) instead of the manual form, and always keeps the "create manually instead" link; `Special:AddQuotation`/`AddMath`/`AddCodeSnippet` (and the Update* siblings) adopt the AddSource **name → match → confirm** panel, and their `attributedTo` becomes **multi-author** (one `attributed to` statement per confirmed author); `Special:Upload` shows the same panel only when "specify the author as a semantic entity" is checked — see `docs/decisions/nov-2026-author-panel-search-first.md` |
| Nov 2026 — Update* clear semantics | implemented: on `Special:Update*` a blanked field now **removes its statement** when the item is unchanged since form-open (hidden `StatementSnapshot` guid/value guard; a concurrent edit is kept), while terms (`label`/`description`/`aliases`) keep no-clobber; every editable field gains a × with an indefinite ↶ undo that restores the form-open value (warning before discarding new content); API/MCP partial updates remain no-clobber — see `docs/decisions/update-blank-clears-statements.md` |
| Nov 2026 — PDF → Markdown extraction | implemented: Apache Tika 4 (host loopback, OCR `AUTO`) extracts every access-file PDF to a Markdown `.extracted.txt` companion carrying the source file's internal-use marker; an `extracted text` qualifier links it from the Source's `has access file` statement; `Special:SourceText` + `action=sourcefiletext` serve it with the source file's login gate; the File/SourceFile/Source-access pages link it; a dedicated `maintenance/extractPdfText.php` cron handles backfill; MCP `get-file-text` gives models the text without downloading/OCRing the PDF — see `docs/decisions/pdf-text-extraction.md` |
| Nov 2026 — AddSource abstract/summary step + MCP parity | implemented: the content step is **systematic** for `scholarlyArticle` (abstract) and `book` (summary) — a manual create with no fetched prose still asks for it; one shared `Spec\SourcePageSkeleton` renders the same `Source:` page body for the form and the API/MCP (`action=addsource` accepts `abstract` and `bookSummary`; `bookSummary` avoids the edit-summary `summary` parameter); page prose, not item statements — see `docs/decisions/addsource-abstract-summary.md` |
| Nov 2026 — pre-upload image editor | implemented: **Edit image** on `Special:Upload`, Add\*/Update\* portrait/logo uploads and the Add\* multi-image dialog; a vendored **TOAST UI Image Editor** (3.15.3, MIT, loaded on demand, Google Analytics disabled) provides crop/rotate/flip/filter; Apply replaces the file input's file and re-runs the existing preview/resize/auto-extension flow; JPEG/PNG/WebP only (SVG/animated GIF untouched) — see `docs/decisions/upload-image-editor.md` |
| Nov 2026 — fullscreen removed + Open in a new tab everywhere | implemented: the PDF viewer's **fullscreen** control (and its fixed-position wrapper) is gone — the browser viewer has its own and the wrapper caused layout regressions; **Open in a new tab** is generalised to every `File:` page, `Special:SourceFile`, and files embedded on content pages (captions server-side; captionless images/audio/video/PDF links and galleries via `resources/mediaopen.js`, with one paragraph per gallery; infoboxes excluded) — see `docs/decisions/fullscreen-removed-open-newtab.md`. Native fullscreen was later added for content tables/images (`docs/decisions/content-tables-and-fullscreen.md`) |
| Nov 2026 — media credits on every embed | implemented: the thumbnail credit now covers **every** captioned file type (images, audio, video, PDF); captionless images/audio/video/PDF links get the same credit client-side via the `wbEmbeddedFiles` map + `resources/mediaopen.js`; **galleries** render one paragraph for all images; **infoboxes** are skipped; `class=noCredit` / bare `noCredit` still suppress — see `docs/decisions/media-credits-all-embeds.md` |
| Nov 2026 — content tables, figure width and fullscreen | implemented: wikitable image credits move out of the cells into **one paragraph below the table** (`Image: file · author · source · licence`; the per-cell credit forced a 1432 px table into a 752 px column on `Crystal`); wikitables are wrapped in a horizontal-scroll box and get a **Full screen** button; thumbnails/frames are pinned to their media width (a 250 px video render was 542 px on `Solid oxide fuel cell`); headings/tables clear floats (the `Defect` overlap); a plain click on a content image opens the **native fullscreen** viewer (original media, File: link kept for modifier clicks + a noprint **File page** link). Also fixes `Special:Upload` **re-upload**: the new-version authors/licence/info were silently dropped — the item facts now replace the provided fields, and the re-upload form is prefilled from the current item with an explanatory notice — see `docs/decisions/content-tables-and-fullscreen.md` and `docs/decisions/upload-enhancements.md` |
| Nov 2026 — classic-page media UX: player share, image viewer, tall figures, selection links | implemented: TimedMediaHandler’s **end card** ("Link to this media" / "Embed this media in your website") is hidden (video and audio) and replaced by a **share icon** in the player’s control bar (File: link + copy/native share + `?embedplayer=true` iframe code); a plain click on a content image opens a dedicated **native-fullscreen viewer** with Wikipedia-style chrome (file name + close, caption, gallery prev/next, 5 s auto-hiding chrome) and a **right-click attribution card** (credit line + Licensing/File page) that never suppresses the browser’s native menu; content images lose the visible "Open in a new tab · File page" links (server + client; audio/video/PDF keep them); a **tall thumbnail** whose beside-text ends >100 px above it moves below the text into one centred row; the table fullscreen control is the **four-corners icon / close cross**; and selecting text shows a **two-button toolbar** copying a bare `[[Page#wb-sel=…]]` internal link or the absolute URL, with arrival scroll+highlight (the `#wb-sel=` fragment survives MediaWiki where `#:~:text=` is mangled) — see `docs/decisions/classic-page-media-ux.md` |
| Nov 2026 — page Download menu + access/upload polish | implemented: the page-toolbar "Print this page" button is now **Download**, opening **PDF** (the existing cover-page print flow), **HTML** (standalone rendered article with absolute links), or **Wikitext** (raw wikitext expanded through `action=expandtemplates`, so `{{#content:Q…}}`/templates become actual wikitext); the AddSource access dialog's help icons sit after their labels (no scrollbar overlap) and the internal access card reads **internal**; the classic page return survives a failed UpdateSource submit; Special:Upload hides the author-list help until semantic-entity mode — see `docs/decisions/printable-version.md` |
| LLM context button + dual-track math + cookie consent (2026-12) | implemented: classic article toolbars gain **Copy LLM context** (copies `Reference: <url>` for `?action=raw&templates=expand`, which now recursively expands `<ref>` citation bodies while keeping code/nowiki intact); classic-page math defaults to **KaTeX** with an Appearance "Math renderer" toggle (**KaTeX (faster)** / **MathJax (compatibility/accessibility)**, remembered for logged-in users; `\label`/`\eqref` pages fall back to MathJax), a KaTeX right-click **Show/Copy TeX code** menu, no renderer loaded on no-math pages, and a vendored patched **CookieConsent** extension (Accept all / Reject all / Manage preferences, 180-day consent/refusal cookies, `Help:Cookies` policy) — see `docs/decisions/llm-context-toolbar.md`, `dual-track-math-rendering.md`, `cookie-consent.md` |
| Title toolbar: LLM context dropdown + all pages (2026-12) | implemented: **Copy LLM context** is now a dropdown — **Link only** (the LLM URL), **Full text** (the fetched expanded wikitext, or entity JSON on entity pages), **Prompt snippet** (the original `Reference: <url>` line) — and is generalised to every existing non-Special page: File: joins the inline file toolbar, content/media/template/category pages the inline title row, classic per-kind and `Item:`/`Property:` pages the block entity toolbar; entity pages use `Special:EntityData/<id>.json` because their content models reject `action=raw` (HTTP 415) — see `docs/decisions/llm-context-toolbar.md` |
| Source LLM context section ranges (2026-12) | implemented: the raw source-text endpoint understands section markers (`<!-- wb-section:<anchor> (<n>) <title> -->`) — unsuffixed responses carry a numbered section outline and `/section/N[-M]` returns sequential section blocks; the Copy LLM context dropdown shows Page range and/or Section range with `(Max: N)` and reason-specific errors for invalid ranges — see `docs/decisions/source-section-markers.md` |
| Source LLM context companion + Source-level raw route (2026-12) | implemented: a Source item now has a canonical text companion `File:<Source en label> (LLM context).txt` (named deterministically, found by name — no item/sitelink, internal-use marker mirrored from the access entry) and the raw endpoint gains the Source-level route `Special:SourceText/raw/item/<Qid>[/page/N[-M] \| /section/N[-M]]` sharing one response composition with the File route (same APA citation, headers, ranges, 400 reasons); the Source: page's Copy LLM context URL points at it (page/section maxima from the companion text) and falls back to the PDF-file route when no companion exists; `maintenance/buildSourceCompanions.php` (`--source=Q…`, default PDF scan, `--dry-run`) backfills the companion from the PDF's Tika extraction — see `docs/decisions/source-llm-context-companion.md` |
| Source text conversion pipeline (2026-12) | implemented: a Source's companion is now built from the BEST of its file access entries in tier order (`Spec\SourceTextFormat`) — **native** `.md`/`.markdown`/`.txt` read verbatim and `.tex` with `% wb-section:` section comments added (`Spec\TexSectionMarkers`), **convertible** `.html`/`.htm`/`.xhtml`/`.epub`/JATS `.xml` converted by pandoc (`SourceText\PandocConverter` + pure `Spec\PandocCommand`: argv array, `--from=<fmt> --to=gfm+tex_math_dollars --wrap=none`, JATS root sniff, `pandocBinary`/`pandocTimeout` config, timeout + stderr-excerpt error) with canonical section markers derived from the Markdown headings (`SourceSectionMarkers::insertFromMarkdownHeadings`, fenced code skipped), and **PDF** Tika extraction as the last tier; `SourceText\SourceTextBuilder` falls through tiers on a failed candidate and states the derivation honestly in the companion's provenance; `maintenance/buildSourceCompanions.php` uses it and scans native/convertible files as well as PDFs — see `docs/decisions/source-text-conversion.md` |
| Title toolbar: Edit metadata action (2026-12) | implemented: the media-namespace **Edit metadata** view action next to Edit is now generic (`ca-wb-editmetadata`) on every existing non-Special/non-talk page with a metadata target — media namespaces → `Special:UpdateAnimationInfo`/`UpdateMediaInfo`, `File:` → `Special:UpdateFile` (even for legacy files without an item), and pages sitelinked to an item → the class's `Special:Update*` page (`frompage=1`) or the `Item:Q…` page when the class has no Update form; the `File:` title-toolbar **Update metadata** button and its JS wiring are retired — see `docs/decisions/edit-metadata-action.md` |
| Title toolbar: Copy URL view action (2026-12) | implemented: a **Copy URL** page action sits immediately to the left of **View history** in the default Views toolbar on every page that has a history action; its href is the canonical page URL (`Title::getFullURL()`) and `resources/copyurl.js` intercepts a plain click to copy that URL (Clipboard API + fallback, notification; modified/middle clicks keep the link) — see `docs/decisions/copy-url-action.md` |
| Curated scientific datasets (epic #6, issues #7/#9) | implemented + deployed (2026-11-22, PR #211): the shared manifest schema/envelope/validation-report/store field map/golden example, the `Dataset:` namespace (2018/2019), the `wb_dataset_*` MySQL store + installer, `action=datasetupsert`/`datasetquery`/`datasetstatus`, the `datasetApply` job, `#dataset-table`/`-footnotes`/`-provenance`/`-cite`, the Wikibase dataset/table vocabulary + item writer, the `Dataset:` page renderer, the MCP `embeddable-dataset-*` tools and the extractor’s `extract_pdf_table` (text layer + OCR word clustering) all use one contract. **Cargo is rejected** — see `docs/decisions/curated-dataset-store.md` |
| Open licence vocabulary (2026-12) | implemented: a new **`open licence`** class (fr `licence ouverte`, eo `malferma permesilo`, unaligned) and a preseed **`open`** flag classify every licence item that grants reuse of the work as `instance of open licence` — the Creative Commons line (CC0, CC BY/BY-SA/BY-ND/BY-NC/BY-NC-SA/BY-NC-ND at 4.0 and 3.0), GNU FDL-1.3, the Unlicense, public domain and every FOSS licence; `Proprietary`, `All rights reserved` and the OS/UI/rights-basis rows stay unflagged. The seed adds the statement to new AND existing items (idempotent) so the LLM-context gate can ask “is this licence an open licence?” via one `instance of` statement — see `docs/decisions/open-licence-vocabulary.md` |

## Repository layout

- `extensions/ThemeToggle/` — Vector 2022 sun/moon quick toggle (writes the
  skin's native `vector-theme` client preference; no filter/palette fork) —
  see `extensions/ThemeToggle/AGENTS.md` +
  `docs/decisions/vector-2022-theme-toggle.md`
- `extensions/Animations/` — JS/SVG animations as CONTENT: a complete HTML
  document in the `Animation:` namespace (content model `text`) embedded with
  `{{#animation:Page}}` and served into a `sandbox="allow-scripts"` iframe by
  `Special:AnimationFrame` (opaque origin + a no-egress CSP); adding an
  animation is a page edit, never a code change or a deploy —
  see `extensions/Animations/AGENTS.md` + `docs/decisions/animations.md`
- `extensions/InteractiveSvg/` — `{{#interactive-svg:File.svg|300px|center|Caption}}`:
  inline an uploaded SVG with interactive `inkscape:label` hotspot/bubble
  groups, image-style width/alignment options and an animation-style caption
  row (Open full size, File page, automatic credit) — see
  `extensions/InteractiveSvg/AGENTS.md` + `docs/decisions/interactive-svg.md`
- `extensions/EmbeddableContent/` — vocabulary manifests (`manifests/`, incl.
  the issue-#7 ExternalId authority + citation-metadata properties and
  agent/work classes) + `maintenance/importVocabulary.php`; D3 renderer,
  `Special:Embed` (bare-fragment embeds rendered through a minimal `embed`
  skin; vendored KaTeX + highlight.js for math/code), `api.php?action=embed`,
  oEmbed, the content pages (`Special:AddQuotation` / `AddCodeSnippet` /
  `AddMath` — all-language quotation input, `describes`/`implementation of`
  subject fields, redirect-to-created-item), the issue-#7 external-authority
  pages (`Special:AddPerson` / `AddSource` / `AddCollective`, login-gated,
  search → select → review → create, manual fallback, detailed candidates
  incl. descriptions), the issue-#26 FOSS pages (`Special:AddSoftware`,
  login-gated, search → select → review → create, Wikidata + GitHub fetch
  via `SoftwareProvider`, creates the item + `FOSS:` page (Template:FOSS
  skeleton) + page↔item sitelink, manual fallback), the `includes/Fetch/`
  provider layer (Wikidata hub + dblp SPARQL, OpenAlex, Crossref, Open
  Library, ORCID, GitHub — SSRF-allowlisted),
  entity-page toolbar gadget (copy embed with absolute URL + language
  selector / copy citation) and entity-combobox autocomplete. Issue
  follow-up: `AddPerson`/`AddSource`/`AddCollective` create classic
  `Person:`/`Source:`/`Collective:` pages (per-class templates, sitelinked;
  `bookExcerpt` excluded) — see `docs/decisions/pages-and-fields.md`.
  Issue #35 follow-up: entity-only publisher (item-typed property + string
  migration tool), the AddSource `access` field (access URL / direct
  download / local file with license + uploads), manual-addition entry
  points with search autofill, and auto full-name person labels — see
  `docs/decisions/publisher-entity-access-manual.md`. Issue follow-up:
  website/webpage URL-first entry (SSRF-guarded metadata fetch), the
  fetched page-content review step (OpenAlex abstract/keywords, Wikipedia
  intros + Plot/Lyrics, site metadata), content-driven per-class
  `Source:`/`Person:` page skeletons, `Special:AddFictionalCharacter`,
  entity-only Journal, access N/A mode, license-combobox options, and the
  combobox-autocomplete fix — see
  `docs/decisions/add-flow-followup.md`. Upload enhancements: the
  rate-limited fetch layer (`RateLimitedHttpClient` — WMF throttle + 429
  `Retry-After` backoff), the upload metadata fetch (browser-side Wikimedia
  via `origin=*` + the SSRF-guarded `api.php?action=uploadmeta` for other
  hosts, `resources/uploadmeta.js` validate button with preview + 429
  blob fallback), the shared `includes/Upload/` module (`ImageUploadHelper`
  — the Add\* portrait/logo fields + upload path, `ImageItemCreator` +
  `UploadHooks` — Special:Upload's semantic license combobox, attribution
  fields and item-per-upload), and the image vocabulary (`image` class,
  `image author`/`additional license information` properties); a Wikimedia
  **SVG-thumbnail** URL now fetches the original SVG and a converted-upload
  error keeps the user's source radio — see
  `docs/decisions/upload-enhancements.md` (round 5).
- `extensions/WikibaseCitation/` — citation map manifests +
  `maintenance/importCitationMap.php` (publishes the 4 admin-editable
  `MediaWiki:Citation-*` pages); D4 `api.php?action=citation` with
  **citeproc-php** (APA/Vancouver, vendored CSL styles in `styles/`) and native
  BibTeX/RIS serializers. Issue #7: CSL type follows the **source** class;
  harvested source fields (published in, publisher, pages, volume, issue, DOI,
  ISBN). No Node sidecar.
- `extensions/Diagrams/` — vendored third-party diagram extension
  (PlantUML `<uml>` / GraphViz `<graphviz>` / Mscgen `<mscgen>` server-side,
  Mermaid `<mermaid>` client-side; SVG cached in the wiki file store) — see
  `extensions/Diagrams/VENDORED.md` + `docs/decisions/diagrams.md`. The
  server-side renderers are installed via apt (`graphviz`, `mscgen`) and the
  pinned PlantUML jar via `tools/install-plantuml.sh` (SANDBOX profile).
- `extensions/SimpleMathJax/` — vendored third-party inline-LaTeX-math
  extension (`$…$` / `$$…$$` / `<math>` typeset client-side by MathJax 4) —
  see `extensions/SimpleMathJax/VENDORED.md` +
  `docs/decisions/inline-latex-math.md`. The MathJax 4 assets + NewCM font (~22 MB, not
  committed) are installed per environment by `tools/install-mathjax.sh`
  (pinned, sha256-checked tarballs; never a CDN at runtime).
- `extensions/LanguageBar/` — automatic languages bar (static-translation
  switcher) on content pages — the `{{Languages}}` bar is injected
  server-side (`OutputPageBeforeHTML`), and `Template:Languages` wraps the
  `{{#languagebar:}}` parser function — see `extensions/LanguageBar/AGENTS.md`
  + `docs/decisions/automatic-languages-bar.md`.
- `extensions/CodeBlockSpaces/` — restores literal spaces inside
  `<pre>`/`<code>` (reverts MediaWiki core's French-space armoring for code,
  which otherwise corrupts copied code) — see
  `extensions/CodeBlockSpaces/AGENTS.md` +
  `docs/decisions/code-block-spaces.md`.
- `seed/` — instance bootstrap orchestrator (`seed_instance.py`), API client,
  dogfood entities, config/report emission, self-verification (idempotent,
  exact-label skip).
- `tools/` — manifest generators, `fetch-smoke.php` (live provider smoke
  test), `add-copy-to-syntaxhighlight.py` (block-mode `<syntaxhighlight>`
  `copy` standardizer), `wiki_pages.py` (two-way `MediaWiki:`/`Template:`
  sync, auto-discovering new interface pages) and `wiki_content_mirror.py`
  (one-way public-content snapshot tool, run by the separate
  [`ronzzwikibase-public-mirror`](https://github.com/Ron-RONZZ-org/ronzzwikibase-public-mirror)
  repo).
- `wiki_pages/` — git mirror of the interface pages (`manifest.json` allowlist
  + `state.json`), synced hourly from production and pushed on merge. This is
  the two-way config surface and stays here.
- Content pages are mirrored **outside this repo** in
  [`ronzzwikibase-public-mirror`](https://github.com/Ron-RONZZ-org/ronzzwikibase-public-mirror)
  (generated, refreshed every 15 minutes; do not edit by hand) so the code
  history is not polluted by content sync commits.
- `tests/` — PHPUnit unit tests (pure-PHP logic, no MediaWiki runtime) and the
  `tests/e2e/` suites against a seeded live instance: `run_e2e.py`
  (acceptance + XSS) and `run_pages_e2e.py` (issue-#7 page flows:
  AddPerson/AddSource/AddCollective + the AddQuotation form).
- `dev/` — reference-deployment dev/CI stack (wikibase-docker, WBS).
- `docs/` — instance documentation (stack, endpoints, contribution guide,
  CLI ops, ADR-style decisions).
- Each module directory carries its own `AGENTS.md` with module-specific
  agent instructions (see the table in `AGENTS.md` at the repo root).

## Development

### Unit tests (no MediaWiki — pure-PHP logic only)

```bash
docker build -f Dockerfile.test -t ronzz-wikibase-test .
docker run --rm --user "$(id -u):$(id -g)" -e HOME=/tmp -v "$PWD":/app -w /app ronzz-wikibase-test vendor/bin/phpunit
python3 -m unittest discover -s seed/tests
```

> The test image runs as root by default; `--user "$(id -u):$(id -g)"` keeps
> the bind-mounted `vendor/` and `.phpunit.cache/` owned by you (root-owned
> files there break `git worktree remove` later — see the root `AGENTS.md`
> Testing section). `-e HOME=/tmp` is insurance; the image already sets
> `COMPOSER_HOME=/tmp` for composer. If a fresh `composer install` exits 4
> ("package not present in the lock file"), the gitignored `composer.lock`
> went stale — run `composer update` instead.

### CI (recommended for the integration layer)

GitHub Actions runs **two required jobs on every pull request** (public repo →
unlimited minutes; the full stack runs on 16 GB runners, so it never touches
your machine):

- `unit` — PHPUnit + seed tooling (~1.5–3 min)
- `integration` — real wikibase-docker stack (MW 1.46 + WDQS): D1 importers →
  D2 seed → config-map restart → E2E acceptance → XSS suite → **page-flow E2E**
  (issue-#7 Special pages) → forum E2E → **diagrams E2E**
  (PlantUML/GraphViz/Mscgen/Mermaid tags + SANDBOX probe)

There is **no CI run on `push`**: the merge commit is the tree the PR checks
already tested, so `main` does not re-run the pipeline. Branch protection on
`main` requires a pull request (0 approvals) plus `unit` + `integration`
(strict). The hourly `wiki_pages/` sync publishes its changes through an
auto-merged PR (`WIKI_SYNC_GH_TOKEN`), so it is protected by the same rule.
**Docs-only PRs** (markdown, `LICENSE`, `wiki_pages/`) still report
`integration` but skip the stack — the job diffs the PR against its base and
gates every heavy step, so it finishes in seconds.

**Recommended loop** (especially on a resource-tight machine): edit → local
unit tests above → push branch → open PR → CI gate. For an on-demand full
validation without opening a PR, run the workflow manually:
[Actions → CI → Run workflow](https://github.com/Ron-RONZZ-org/ronzz-wikibase/actions)
(`workflow_dispatch` always runs the full stack). For interactive stack
debugging, see `dev/README.md` (local stack, ~2.5 GiB RAM).

E2E acceptance + XSS suite (against a seeded instance):

```bash
python3 tests/e2e/run_e2e.py check --base-url https://librescience.org \
    --quote Q5 --code Q6 --math Q7 --instance-of P1 --quotation-class Q1
python3 tests/e2e/run_e2e.py xss --api-url ... --user 'User@bot' --password '***'
python3 tests/e2e/run_pages_e2e.py --base-url https://librescience.org \
    --user SeedBot --password-file seed/.seedbot.pass   # page flows, self-cleaning
python3 tests/e2e/run_diagrams_e2e.py --base-url https://librescience.org \
    --user SeedBot --password-file seed/.seedbot.pass   # diagrams tags + SANDBOX probe + XSS
```

`--instance-of` is **P1** on production (`instance of`; P31 is *subclass of* — the
E2E example previously said P31). Property IDs are opaque and instance-specific:
CI and `dev/README.md` resolve them from `seed/generated/ids.json` instead.

`run_pages_e2e.py --media-gate` additionally verifies the **production nginx
internal-media gate** (an anonymous media request must end on the 403 copyright
message page; the logged-in request must be 200). The CI stack runs Apache and
serves `/images/` directly, so CI runs without the flag; the deploy procedure
runs it against production.

## Documentation

Instance documentation: design decisions and contribution pointers stay
**in this repo** under `docs/`:

- `docs/README.md` — public-safe pointer (official links, ADR pointers)
- `docs/contribution-guide.md` — pointer: editing rules live on-wiki at the
  `Help:Contributing` family (so non-coders find them)
- `docs/wikibase-cli.md` — pointer stub (full CLI ops moved to the gated wiki)
- `docs/decisions/` — ADR-style decisions (`opaque-id.md`, `ontology-alignment.md`,
  `raw-rdf-in-blazegraph.md`, `cite-by-qid.md`, `static-llm-translation.md`)

**Instance deployment details (stack, endpoints, access control, uploads,
CLI ops) live on the gated wiki** at `RonzzIT:Wikibase`,
`RonzzIT:Wikibase/Reference`, `RonzzIT:Wikibase/CLI` (librescience.org,
`it` group) — moved out of this public repo on 2026-08-20. Private
ops/credentials (server config, OCI identity, `.env` paths) stay there too.

## Conventions

- MediaWiki extension conventions: `extension.json`, i18n, PHPUnit +
  MediaWiki integration tests; **GPL-2.0-or-later** for extensions.
- Commit with [Conventional Commits](https://www.conventionalcommits.org/).
- See `AGENTS.md` in this repo for agent guidance.

## License

[GPL-2.0-or-later](LICENSE) — the custom extensions and tooling. Wikibase
itself and the Wikimedia software it runs on keep their own licenses.
| Smart mentions + Add\* collision recovery + upload/GIF UX | implemented (awaiting deployment): (1) unpiped `[[Person:…]]` / `[[Collective:…]]` / `[[FOSS:…]]` / `[[Software:…]]` links render the bare entity name, `[[Source:…]]` is italic, and "Copy internal mention" copies the bare link; (2) an exact-label Add\* collision (an existing item whose sitelink points at another page — the `Club of Rome` Q2655 report) shows a reuse / delete / duplicate-with-next-suffix warning in the browser and returns `{ collision, collisionOf, … }` from `addsemanticentity`/`addsource` (`collisionAction=reuse\|delete\|duplicate`); (3) Main-page deletion deletes its auto-created item when the item has no statements/description/aliases and no other sitelink; (4) URL uploads show a delayed loading overlay and the source toggle clears the deselected preview; (5) animated GIF thumbnails up to 60 MP; (6) AddQuotation inherits a single-author source when `attributedTo` is blank (a multi-author source asks the user to choose; both blank is an error) — see `docs/decisions/nov-2026-smart-mentions-collisions-uploads.md` |
| Nov 2026 follow-up — mention capitalisation, token retries, search ranking, proprietary license | implemented: (1) right-click on every "Copy internal mention" button offers **Capitalise first letter** (server-resolved `wbReferenceSnippetCapitalized` / `wbMentionLinkCapitalized`); (2) `Special:Upload` auto-retries once after a CSRF refresh, and a stale `action=edit` token is auto-retried once for same-origin POSTs only (`Spec/SameOrigin` + `wbTokenRetry` no-loop marker); (3) merged AddPerson/AddSource/AddCollective/AddSoftware results are relevance-ranked before the 10-result cap (`Fetch/RecordRanker`), so an exact OpenAlex title beats earlier Open Library noise; (4) the preseed gains a **Proprietary** license item, the AddSoftware license is required on create with an **Unknown license** opt-out, and a missing/unresolved license now defaults to a `Software:` page (the Q2721 correction) — see `docs/decisions/nov-2026-mention-retry-ranking-license.md` |
