# GeoGebra (house extension)

Interactive GeoGebra worksheets on classic wiki pages: upload a `.ggb` and
embed it with `[[File:name.ggb|600px]]` — or write raw GeoGebra commands
directly with the `<geogebra>` parser tag (no upload needed), e.g.
`<geogebra width=640>A = (1, 2)\nf(x) = x^2</geogebra>`.

For a reusable construction, put the commands on a `GeoGebra:` page
(content model `text`, one command per line) and embed it with
`{{#geogebra:Page|width=640|app=graphing|view=-5,5,-1.5,4}}`. Per-embed
`command=` (repeatable) or `commands=` (newline block) arguments are appended
after the page commands; `view=xmin,xmax,ymin,ymax` frames the graphics view.
The page commands are served by `Special:GeoGebraCommands` to the player, so
they are not limited by the player URL. See
`../../docs/decisions/geogebra-namespace.md`.

Standalone MediaWiki extension (`type: media`, GPL-2.0-or-later, MW ≥ 1.46).
See [`AGENTS.md`](AGENTS.md) for the module contract, [`ASSETS.md`](ASSETS.md)
for the app-bundle provenance/licence, and
`../../docs/decisions/geogebra.md` for the design rationale.

## Components

| File | Role |
|------|------|
| `extension.json` | MIME + media-handler registration, the `<geogebra>` tag hook, config, RL module |
| `src/Hooks.php` | `MimeMagicInit` + `MimeMagicImproveFromExtension` (`.ggb` → `application/geogebra`) + `ParserFirstCallInit` (the `<geogebra>` tag) |
| `src/GeoGebraHandler.php` | `ImageHandler` subclass — client-side transform |
| `src/GeoGebraOutput.php` | `MediaTransformOutput` — emits the sandboxed player iframe |
| `src/GeoGebraEmbed.php` | pure URL/attribute builders (unit-tested) |
| `src/GeoGebraContent.php` / `GeoGebraNamespaces.php` | raw-command helpers + the `GeoGebra:` namespace id |
| `src/SpecialGeoGebraCommands.php` | the revision-pinned `text/plain` command source |
| `resources/page.js` / `page.css` | the `GeoGebra:` page toolbar (copy embed / open commands) |
| `resources/player/` | the cookie-less player page (`player.html`/`.js`/`.css`) |
| `resources/player/GeoGebra/` | the app bundle — installed by `tools/install-geogebra.sh` (gitignored) |

## Install (each environment)

```bash
tools/install-geogebra.sh                      # into the repo player dir (dev/CI)
tools/install-geogebra.sh --dest /var/www/ggb  # production static root
```

## Configure

```php
wfLoadExtension( 'GeoGebra' );
$wgGeoGebraPlayerUrl = 'https://ggb.librescience.org/player.html'; // '' disables embedding
$wgFileExtensions[] = 'ggb';
$wgTrustedMediaFormats[] = 'application/geogebra';

// GeoGebra: namespace (raw reusable commands)
define( 'NS_GEOGEBRA', 2022 );
define( 'NS_GEOGEBRA_TALK', 2023 );
$wgExtraNamespaces[NS_GEOGEBRA] = 'GeoGebra';
$wgExtraNamespaces[NS_GEOGEBRA_TALK] = 'GeoGebra_talk';
$wgNamespacesWithSubpages[NS_GEOGEBRA] = true;
$wgNamespaceContentModels[NS_GEOGEBRA] = 'text';
$wgNamespaceAliases['Geogebra'] = NS_GEOGEBRA;
```

The wiki must also serve `.ggb` with `Access-Control-Allow-Origin` for the
player origin (the applet fetches the file cross-origin). The
`Special:GeoGebraCommands` endpoint sends its own CORS header for the
configured player origin.
