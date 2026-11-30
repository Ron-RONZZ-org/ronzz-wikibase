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
  (`target="_blank"` + `rel="noopener noreferrer"`).
- `Special:AnimationFrame/<page>` (`SpecialAnimationFrame`) serves the page
  text as its own document with the isolation headers
  (`AnimationCsp::build`).
- The revision is pinned into the iframe `src` (`?rev=<id>`) and registered as
  a parser dependency (`ParserOutput::addTemplate`), so editing an animation
  purges every article that embeds it.

## Constraints

- **Never add `allow-same-origin` to the sandbox.** The opaque origin is the
  entire isolation model: no cookies, no parent DOM, no credential-bearing
  requests, no form submission, no top navigation. `AnimationEmbed::SANDBOX`
  is the single source of truth and `AnimationEmbedTest` guards it.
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
  extraction, `.js` MIME, the head-scan bound.
- `tests/Unit/AnimationCspTest.php` — required closed directives, CDN
  allowlist, explicit `frame-ancestors`, no `'self'`, origin validation.
- `tests/e2e/run_animations_e2e.py` (CI integration job) — creates a scratch
  animation page, embeds it, asserts the sandbox/caption/viewport/CSP/MIME/
  revision-pin/error paths, then deletes everything.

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
php-fpm restart; no DB, seed or config-map step. After deploy, verify
`Special:AnimationFrame/<page>` returns 200 with the CSP header and that
`{{#animation:...}}` renders the iframe.
