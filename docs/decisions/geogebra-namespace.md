# Decision: the `GeoGebra:` namespace and `{{#geogebra:}}`

- **Status**: Accepted (2026-12-02). Owner: ronzz.org.
- **Extends**: `geogebra.md` (the `.ggb` media handler) and
  `geogebra-inline-commands.md` (the `<geogebra>` tag).
- **Depends on**: `media-namespace-registry.md` (the shared item/credit layer).

## Context

Editors wanted reusable GeoGebra constructions — one page per construction,
embedded on several articles — with per-article visibility/styling, instead
of retyping the same `<geogebra>` command block or uploading a `.ggb`.

The existing `<geogebra>` tag carries the commands in the player URL. The
live host returns **HTTP 414** above ~8,200 bytes of request line, so the
configured 20 000-byte command cap is not reachable through the URL (and
percent-encoding shrinks the practical raw limit to ~3–4 KB). A reusable
page may be larger, so the page commands must not ride the URL.

## Decision

1. **Namespace.** `GeoGebra:` (2022) / `GeoGebra_talk:` (2023), canonical
   brand spelling; `Geogebra:` / `Geogebra_talk:` are namespace aliases.
   Content model `text` (raw commands, one per line), subpages enabled,
   no `$wgNamespaceProtection` (same bot-password rationale as `Animation:`).
   Registered in `LocalSettings.php` (production) and `dev/config/Extensions.php`
   (CI).
2. **Page source.** A `GeoGebra:` page holds the shared commands. The page
   view (`ArticleViewHeader`) renders the applet; Edit and `action=raw` keep
   the raw commands.
3. **Embed.** `{{#geogebra:Page|width=|height=|app=|view=|command=|commands=}}`
   reads the page, builds a `Special:GeoGebraCommands/Page?rev=<id>` URL and
   a player iframe. `command=` is repeatable (one command each); `commands=`
   is a newline-separated block. Both are appended **after** the page
   commands, so an embed can override visibility/styling without editing the
   page. `view=xmin,xmax,ymin,ymax` sets the graphics view.
4. **Source endpoint.** `Special:GeoGebraCommands/<slug>?rev=<id>` serves the
   page commands as `text/plain`, only from the `GeoGebra:` namespace, with a
   revision that belongs to the page, a read-permission check, CORS for the
   player origin (`$wgGeoGebraPlayerUrl` origin), `X-Robots-Tag: noindex`,
   and `public, max-age=1y, immutable` only for pinned + anonymously
   readable responses. It is not a general raw-text endpoint.
5. **Player.** `player.js` accepts `commandsUrl` (fetch cross-origin,
   `credentials: 'omit'`) before `commands` (per-embed extras); both are
   evaluated in order. The applet language is pinned to English so the
   command syntax is stable; `disableJavaScript` + `useBrowserForJS` stay.
6. **Item/credit.** The page→item hook creates a `<leaf> (GeoGebra)` item,
   `instance of GeoGebra worksheet`, via the generic media registry.
   `Special:UpdateMediaInfo` edits the shared facts. The raw commands are
   **not** decorated with a provenance comment (a comment line would be
   evaluated as an invalid command); the credit line on the page/embed is the
   provenance.
7. **Toolbar.** The `GeoGebra:` page view offers "Copy embed code"
   (`{{#geogebra:Page}}`) and "Open commands" (`action=raw`).

## Security

The applet still runs in the cookie-less, cross-origin sandbox
(`ggb.librescience.org`) with the Layer-1 hardening (`disableJavaScript: true`,
`useBrowserForJS: true`). The endpoint is restricted to `GeoGebra:`,
revision-pinned, CORS-limited to the player origin, noindex and cookie-free.
Editing a `GeoGebra:` page uses the normal `edit`/`createpage` right, so
`SeedBot@MCP` and other agents keep working.

## Consequences

- Editors write the construction once; each article embeds it (optionally
  with `command=`/`commands=`/`view=`) and the page edits purge every embed
  (`ParserOutput::addTemplate`).
- The page view is interactive; `action=raw` is the clean command list.
- The `<geogebra>` tag remains for one-off snippets; the namespace is for
  reusable constructions.
- The `<geogebra>` tag's 20 KB cap is still bounded by the URL; the namespace
  avoids that path.
- The `GeoGebra worksheet` class has no exact Wikidata equivalent; the seed
  row leaves `align.wikidata` empty.

## Deployment

`LocalSettings.php`: the `NS_GEOGEBRA` block (2022/2023, alias, subpages,
`$wgNamespaceContentModels[NS_GEOGEBRA] = 'text'`). The seed adds the
`GeoGebra worksheet` class and emits `mediaClasses`/`geogebraClasses` on the
loopback. Deploy the `GeoGebra` extension + `player.js` to `/var/www/ggb`,
`php -l`, php-fpm restart, message/objectcache + parser-cache purge. No DB
schema change. Verify with `tests/e2e/run_geogebra_namespace_e2e.py`.

## References

- `extensions/GeoGebra/src/Hooks.php` · `SpecialGeoGebraCommands.php` ·
  `GeoGebraEmbed.php` · `GeoGebraContent.php` · `GeoGebraNamespaces.php`
- `extensions/GeoGebra/resources/player/player.js` · `resources/page.js`
- `extensions/EmbeddableContent/includes/Media/*` · `docs/decisions/media-namespace-registry.md`
- `tests/e2e/run_geogebra_namespace_e2e.py` ·
  `tests/Unit/GeoGebraEmbedTest.php` · `GeoGebraContentTest.php`
- `Help:Contributing/richMediaContent` (the `{{#geogebra:}}` section)
