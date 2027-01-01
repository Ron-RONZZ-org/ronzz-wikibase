# AGENTS.md — Animations

## Purpose

`extensions/Animations` turns **JS/SVG animations into wiki content**: an
animation is a complete HTML document in the `Animation:` namespace, embedded
with `{{#animation:Page}}` and served into a sandboxed iframe by
`Special:AnimationFrame`. Adding an animation is a page edit — no code change,
no deploy.

The page content is pasted **verbatim** (content model `text`), so ported
animation files (e.g. the DoITPoMS teaching animations, CC BY-NC-SA 4.0 — the
same licence as this wiki) keep their markup untouched.

## How it works

- `Hooks::onParserFirstCallInit` registers `{{#animation:Page|width=|height=}}`
  (`Hooks::renderAnimation`).
- `i18n/Animations.i18n.magic.php` (wired through
  `ExtensionMessagesFiles`) registers the **`animation` magic word**:
  `Parser::setFunctionHook` resolves the function name through the
  language's magic-word list, and without it the installer dies with
  `invalid magic word 'animation'` (`Could not insert main page`) and the
  wiki never boots.
- The function loads the page, reads its metadata
  (`AnimationDocument`), resolves the size (`AnimationEmbed::resolveSize`) and
  emits `div.animation-embed` → `iframe.animation-frame` + a caption.
- The iframe carries an inline **`aspect-ratio: W / H`**. An `<iframe>`'s
  HTML `width`/`height` attributes do **not** establish an intrinsic ratio
  (unlike `<img>`): with `width:100%; height:auto` the used height collapsed
  to the 150 px iframe default, so the reported 720×520 animation rendered
  ~100 px tall. The ratio is derived from the resolved size, so the CSS only
  makes the frame fill the column.
- The "open full size" caption link opens in a **new tab**
  (`target="_blank"` + `rel="noopener noreferrer"`). The link carries
  `full=1`; `Special:AnimationFrame` then injects a centering stylesheet
  (`AnimationDocument::withCenteringStyle`) so the document is centred in the
  tab instead of sitting at the top-left. The inline embed (no `full`) is
  served untouched at its native size.
- **Animation info** is the uniform next step from both surfaces: the embed
  caption groups it with "Open full size" in one nowrap row, and the `full=1`
  tab appends the same link below the document
  (`AnimationDocument::withPageLink`). It targets the corresponding
  `Animation:` page. Inline embeds (no `full`) never carry the page link.
- **The namespace is closed (2026-12).** `MovePageIsValidMove`
  (`Hooks::onMovePageIsValidMove`) rejects any move into or out of
  `Animation:`; a rename within the namespace is handled by
  LibreScienceTools's `PageMoveComplete` sync, which keeps the sitelinked
  item on the page (see `docs/decisions/animation-entities.md`).
- `Special:AnimationFrame/<page>` (`SpecialAnimationFrame`) serves the page
  text as its own document with the isolation headers
  (`AnimationCsp::build`).
- **The `Animation:` page renders the animation itself** (2026-12): the
  `ArticleViewHeader` hook (`Hooks::onArticleViewHeader`) replaces the raw
  source `<pre>` with the same sandboxed frame the embeds use, and sets
  `$outputDone = true`. Below the frame it renders the item's facts as a
  centred metadata infobox (`MediaCredit::metadataHtml`, via
  `AnimationCredit`); the embed caption keeps the compact credit line. The
  source stays available through **Edit** and `action=raw` (unchanged). Only a complete HTML document is treated this
  way (`AnimationDocument::looksLikeHtml`); a `.js` library and a plain docs
  page keep the normal raw view.
- **The page toolbar** (`ext.animations.page`, `resources/page.js|css`) adds
  "Copy internal embed code" (`{{#animation:Page}}`) and "Download source"
  (the raw document through `action=raw`, named by
  `AnimationDocument::downloadName`). It is standalone (no
  LibreScienceTools ResourceLoader dependency) and uses the same theme
  tokens/button shape. LibreScienceTools prepends the generated provenance
  comment to that raw output (see below).
- **The semantic item and credits (2026-12)** live in LibreScienceTools:
  `LibreScienceTools\Media\AnimationCredit` renders the
  `author · licence · source` line into the embed caption and the page view
  (guarded by `class_exists`, so this extension still works alone), and the
  missing-authorship banner + "Edit metadata" action are added by
  LibreScienceTools's hooks. The `Animation:` page's item (`<leaf> (Animation)`,
  `instance of animation`) is created on first save; see
  `docs/decisions/animation-entities.md`.
- **The in-frame authorship line (2026-12)** is injected by
  `SpecialAnimationFrame` (embed only) as a fixed bottom overlay:
  `MediaCredit::frameCredit()` renders `author(s) (year) — licence` from the
  item as an `<a target="_blank">`, and
  `AnimationDocument::withFrameCredit()` adds the stylesheet + line. The
  full-size tab keeps its "Animation info" page link instead (no duplicate
  fixed bar); a `.js` library is never decorated. The iframe `src` carries
  `credit=<sha1>`; a missing/mismatched version (direct open, stale URL) is
  `private, no-store`, and the item is a parser dependency, so an item edit
  re-parses embedding articles.
- **Embeds never upscale past the declared native width.** The container
  carries `max-width: <resolved width>px; margin-inline: auto;`
  (`AnimationEmbed::containerStyle`), so a wide content column shows the
  animation at its native size (centred) instead of a stretched iframe with
  large empty margins. The frame's own decorative 1px border was removed
  (the documents carry their own chrome).
- **No external embed flavour**: the frame CSP's `frame-ancestors` lists the
  wiki origin only, so the toolbar offers only the internal
  `{{#animation:…}}` snippet. Off-wiki framing would require a deliberate
  CSP change (security-relevant), not a client-side button.
- The revision is pinned into the iframe `src` (`?rev=<id>`) and registered as
  a parser dependency (`ParserOutput::addTemplate`), so editing an animation
  purges every article that embeds it.

## Constraints

- **Never add `allow-same-origin` to the sandbox.** The opaque origin is the
  entire isolation model: no cookies, no parent DOM, no credential-bearing
  requests, no form submission, no top navigation. `AnimationEmbed::SANDBOX`
  is the single source of truth (`allow-scripts allow-popups`; the popup is
  only for the injected authorship line's `target="_blank"` link and inherits
  the sandbox — never add `allow-popups-to-escape-sandbox`).
  `AnimationEmbedTest` guards it.
- **Never use `'self'` in the CSP.** A sandboxed document's origin is opaque;
  the wiki origin and CDN origins are listed explicitly.
- **`Special:AnimationFrame` serves only the `Animation:` namespace.** It is
  not a raw-text endpoint for other namespaces, and a `?rev=` pin must belong
  to the requested page (404 otherwise).
- **Cache-control follows readability.** `public, max-age=1y, immutable` only
  for a revision-pinned, anonymously readable document; anything
  permission-dependent is `private, no-store`.
- **Do not add per-animation code.** New animations are pages. A new *library*
  is either an `Animation:Lib/*.js` page or an entry in
  `$wgAnimationScriptSources` (the documented CDN exception) — never a PHP
  change.
- **Do not add `$wgNamespaceProtection` for `Animation:`, and do not add a
  custom right.** The sandbox is the security boundary. A custom right cannot
  be held by a bot password (its rights are the user's groups intersected with
  its grant list, and a custom right is in no grant), so it silently excludes
  every LLM agent — `SeedBot@MCP` fails with `protectednamespace`. If a gate is
  ever required, define a **custom grant** in `$wgGrantPermissions` that
  includes the right, and add it to the bot password's grants.
- The pure classes (`AnimationEmbed`, `AnimationDocument`, `AnimationCsp`,
  `AnimationNamespaces`) must stay free of MediaWiki imports; they are
  unit-tested without a MediaWiki runtime.
- i18n in en/fr/eo; messages use escaped output only (no raw HTML from
  message text).

## Tests

- `tests/Unit/AnimationEmbedTest.php` — frame URL encoding, revision pin,
  iframe attributes, sandbox has no `allow-same-origin`, size precedence.
- `tests/Unit/AnimationDocumentTest.php` — title/description/viewport
  extraction, `.js` MIME, the head-scan bound, `withPageLink` (insertion,
  escaping, idempotence).
- `tests/Unit/AnimationCspTest.php` — required closed directives, CDN
  allowlist, explicit `frame-ancestors`, no `'self'`, origin validation.
- `tests/e2e/run_animations_e2e.py` (CI integration job) — creates a scratch
  animation page, embeds it, asserts the sandbox/caption/viewport/CSP/MIME/
  revision-pin/error paths, the native-width cap, the Animation-page view
  (sandboxed frame, no raw `<pre>`, metadata infobox, toolbar config), the
  caption's two-action row + the full-view Animation-info link, `action=raw`, the
  `.js`-page raw view, the `full=1` full-size centering (the embed stays
  untouched), the `download=1` centering (plain `action=raw` stays
  untouched), the in-frame authorship line + `credit` cache versioning (the
  item facts are written via `action=addanimation`, then the article is
  purged; versioned `public` vs unversioned `no-store`, and the `.js` page is
  never decorated), the in-namespace move item sync (default label refreshed,
  a custom label conserved), the create-on-move when no item is sitelinked,
  the cross-namespace move guard (both directions), then deletes everything.

## Deployment

`wfLoadExtension( 'Animations' );` plus the namespace block and the
`$wgAnimationScriptSources` allowlist in `LocalSettings.php` (and
`dev/config/Extensions.php` for CI parity):

```php
define( 'NS_ANIMATION', 2020 );
define( 'NS_ANIMATION_TALK', 2021 );
$wgExtraNamespaces[NS_ANIMATION] = 'Animation';
$wgExtraNamespaces[NS_ANIMATION_TALK] = 'Animation_talk';
$wgNamespacesWithSubpages[NS_ANIMATION] = true;
$wgNamespaceContentModels[NS_ANIMATION] = 'text';
// NO $wgNamespaceProtection -- see Constraints.
wfLoadExtension( 'Animations' );
$wgAnimationScriptSources = [ 'https://cdn.jsdelivr.net', 'https://cdnjs.cloudflare.com' ];
```

`$wgNamespacesWithSubpages` must be set before the `NamespaceInfo` service is
constructed — put the block with the other namespace blocks, never in a late
hook. Deploy = extension rsync + `LocalSettings.php` change (`php -l`) +
php-fpm restart + a message/objectcache purge (the new toolbar i18n keys) +
a parser-cache purge (the embed markup gained the container max-width); no
DB, seed or config-map step. After deploy, verify
`Special:AnimationFrame/<page>` returns 200 with the CSP header,
`{{#animation:...}}` renders the capped iframe, and the `Animation:` page
itself shows the frame (not the raw source) with the toolbar.

## 2026-12: title toolbar, open-in-new-tab, edit preview

- `resources/page.js` places the page toolbar inline in `#firstHeading`
  (fallback: below the title) and adds **Open in new tab**, which opens the
  `full=1` `Special:AnimationFrame` view.
- `EditPageGetPreviewContent` replaces the plain-text preview with the internal
  `<animation-preview>` tag; the tag renders the unsaved document in a
  sandboxed `srcdoc` iframe whose CSP meta comes from
  `AnimationDocument::withCspMeta` + `AnimationCsp::forConfigValues` (the
  same policy `Special:AnimationFrame` sends as a header).

## 2026-12: in-frame authorship line

- The old hand-rolled credit lines were removed from the existing animations;
  the item is the single source of truth.
- `SpecialAnimationFrame` injects the line in the **embed** only; the
  full-size tab keeps the "Animation info" page link, and `.js` libraries are
  skipped.
- The sandbox gained `allow-popups` (the credit link opens a new tab). The
  popup inherits the opaque origin — do **not** add
  `allow-popups-to-escape-sandbox`.
- Cache: the iframe `src` carries `credit=<sha1>`; an absent/mismatched
  version is `private, no-store` (the full-size tab is unaffected). The item
  is a parser dependency, so editing the item re-parses embedding articles.
- Tests: `AnimationDocumentTest` (injection + idempotence), `AnimationEmbedTest`
  (sandbox), and the animation E2E's credit check (author/licence text,
  `target="_blank"`, versioned `public` vs unversioned `no-store`, `.js` skip).

## 2026-12: Libre Science Simulate assets — Special:Simulate

- `Special:Simulate/<path>` (`SpecialSimulate` + pure `Spec/SimulateAssets`) serves the vendored
  Libre Science Simulate runtime (`lssim-<x.y.z>.js`), `contract.json` and the self-hosted KaTeX
  assets (`katex-<ver>/katex.min.js|css`, `katex-<ver>/fonts/*.woff2`) from
  `resources/simulate/`. Strict filename allowlist + realpath containment; no arbitrary files.
  Headers: immutable cache, `Access-Control-Allow-Origin: *` (opaque-origin frame fonts),
  `X-Content-Type-Options: nosniff`, `X-Robots-Tag: noindex`.
- `scripts/vendor-simulate.sh <runtime-tag> <katex-version>` copies the release artefacts from
  `Ron-RONZZ-org/librescience-simulate` and KaTeX (woff2 only, CSS src trimmed) and rewrites
  `resources/simulate/MANIFEST.json` (sha256 per file). Files are never wiki pages.
- CSP `font-src` now allows the wiki origin plus `AnimationFontSources` /
  `RawHtmlSandboxRendererFontSources` (self-hosted KaTeX fonts are fetched cross-origin from the
  opaque-origin frame, so the endpoint sends CORS).
- Tests: `tests/Unit/SimulateAssetsTest.php` (allowlist, traversal, MIME),
  `tests/Unit/AnimationCspTest.php` (font-src).

## 2027-01: animation test runner

- `Animation:<Title>/test` — optional JSON manifest (name-keyed `cases`, unique names;
  `Spec/AnimationTestManifest` validates version 1, ≤ 20 cases, ≤ 40 steps, step verbs
  click/press/evaluate/waitForMs/drag/resize/emulateMedia/reload/screenshot). The runner's
  **baseline checks are implicit** (HTTP load, pageerror, console errors, blocked requests,
  metadata, runtime rendered, images decoded, first-frame screenshot, reduced-motion reload,
  narrow viewport) — manifests carry only animation-specific interaction cases.
- Host service: `extensions/Animations/runner/server.mjs` (Node + Playwright, loopback
  `127.0.0.1:8099`, `POST /run {frameUrl, manifest}`); deployed under
  `/opt/opencode/sw/simulate-test-runner` with `librescience-simulate-test-runner.service`.
- `AnimationTestService` loads the manifest, builds the internal loopback frame URL
  (`AnimationTestBaseUrl` default `http://127.0.0.1:8081` + `Special:RawHtmlFrame/…?rev=`),
  POSTs to `AnimationTestRunnerUrl`, and caches results by `(page, rev, testRev)` in
  `/tmp/wb-animation-test-cache/` (300 s).
- `Special:AnimationTest/<page>` — one-click run (POST form); `action=animationtest` — read API;
  `action=animationtestedit` — name-keyed manifest CRUD (`get`, `replace`, `append`, `insert`,
  `replace-case`, `set-viewport`, `remove` names / `all=1` delete subpage, `latestId` guard).
- MCP tools (mediawiki-mcp): `animation-test-get`, `animation-test-set`,
  `animation-test-remove`, `animation-test-run`.
- Tests: `tests/Unit/AnimationTestManifestTest.php`.
