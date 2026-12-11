# Scribunto (vendored)

Upstream: `mediawiki/extensions/Scribunto`, GPL-2.0-or-later.

Source: the **unmodified** tree bundled in the official
`wikibase/wikibase:mw1.46.0` image (the MediaWiki 1.46.0 release) at
`/var/www/html/extensions/Scribunto`. Vendored 2026-12-10.

Why: MediaWiki 1.45+ Scribunto ships the Lua **SVG library** (`mw.svg` —
`includes/Engines/LuaCommon/lualib/mw.svg.lua`), which lets `Module:Icon`
build small, editable SVG icons at parse time. `Template:Hidden proof` uses a
CSS mask for its toggle (the `mw.svg` output is an `<img>`, so it cannot sit in
the generated toggle text), but the reusable icon library is Scribunto's.

Do **not** modify `includes/`, `modules/`, `i18n/`, `maintenance/` or
`extension.json`: this is upstream code. Re-vendor the unmodified tree from the
next `wikibase/wikibase:mwX.Y.Z` image (or the matching Scribunto `REL1_XY`
tarball), then update the source line above.

Installation:
- Dev/CI: the WBS image already provides the tree and `/usr/bin/lua` (Lua
  5.1); `dev/config/Extensions.php` loads Scribunto with the `luastandalone`
  engine.
- Production: the tree is rsynced with `extensions/`; the host also needs the
  `php-luasandbox` PHP extension (arm64 apt) and
  `$wgScribuntoDefaultEngine = 'luasandbox'` in `LocalSettings.php`. See
  `RonzzIT:Deployment/Wikibase`.
