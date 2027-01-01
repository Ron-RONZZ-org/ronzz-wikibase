# ronzz-wikibase dev/CI stack

Reference-deployment dev instance (issue #6, D6) for validating the
integration layer: extension loading, seed, D1 importers, E2E + XSS suites.
Wikibase Suite (WBS) architecture pinned to production-equivalent versions
(MW 1.46, WDQS 0.3.156, MariaDB 10.11). **WDQS/Blazegraph is ON** — this is
for CI (16 GB runners) or machines with RAM to spare (~2.5 GiB total).

## How it works

The WBS image requires a configuration volume at `/config` (host dir
`dev/config/`). On first boot it generates `InstanceSettings.php` +
`LocalSettings.php` there; the generated `LocalSettings.php` loads
`dev/config/Extensions.php`, which enables our extensions (LibreScienceTools,
WikibaseCitation, vendored DPLforum, vendored Diagrams, ThemeToggle,
Animations, Portal, InteractiveSvg) and —
once the seed has emitted it — the seed config map
(`dev/config/ronzz-wikibase-config.php`). The dev stack also mirrors
production's modern Vector 2022 default (`$wgDefaultSkin = 'vector-2022'`), so
the ThemeToggle sun/moon button and the skin's native day/night theme are
exercised. A `jobrunner` container shares the config volume (the WBS image
requires it).

## Quick start (local)

```bash
mkdir -p dev/config
docker compose -f dev/docker-compose.ci.yml up -d
# wait until the wiki answers (first boot installs MediaWiki+Wikibase; ~2-5 min):
for i in $(seq 1 300); do curl -sf -o /dev/null http://127.0.0.1:8082/api.php && break; sleep 2; done

# 0. Install the stock Cite extension (issue #24: {{#cite}} inside <ref>).
#    The WBS image does not bundle Cite; Extensions.php loads it only when
#    the directory exists, so install it now and restart:
docker compose -f dev/docker-compose.ci.yml exec -T -u root wikibase bash -c '
  set -e
  if [ ! -d /var/www/html/extensions/Cite ]; then
    git clone --depth 1 -b REL1_46 \
      https://github.com/wikimedia/mediawiki-extensions-Cite.git \
      /var/www/html/extensions/Cite
  fi'
docker compose -f dev/docker-compose.ci.yml restart wikibase
for i in $(seq 1 300); do curl -sf -o /dev/null http://127.0.0.1:8082/api.php && break; sleep 2; done

# 0b. Diagram rendering binaries (Extension:Diagrams): the <uml>/<graphviz>/
#     <mscgen> tags render server-side. graphviz + mscgen from apt (dot is
#     also what PlantUML uses internally for non-sequence diagrams); the
#     pinned PlantUML jar + SANDBOX wrapper from tools/install-plantuml.sh —
#     NOT the apt `plantuml` package (Ubuntu noble's 1.2020.2 predates
#     PlantUML's security profiles). The wiki boots without these (the tags
#     render a graceful error span); they are needed for the diagrams E2E.
docker compose -f dev/docker-compose.ci.yml exec -T -u root wikibase bash -c '
  set -e
  if ! command -v dot >/dev/null 2>&1 || ! command -v mscgen >/dev/null 2>&1; then
    apt-get update && apt-get install -y --no-install-recommends graphviz mscgen default-jre-headless
  fi'
docker compose -f dev/docker-compose.ci.yml cp tools/install-plantuml.sh wikibase:/tmp/install-plantuml.sh
docker compose -f dev/docker-compose.ci.yml exec -T -u root wikibase bash /tmp/install-plantuml.sh

# 0c. Register the local repo site in the `sites` table. Production has it;
#     the WBS image does not. Without it the RDF dump
#     (Special:EntityData/<id>.ttl) emits PHP warnings for every sitelink,
#     which corrupt the Turtle and make the WDQS updater SKIP the entity —
#     any WDQS-dependent check on a sitelinked item then fails.
docker compose -f dev/docker-compose.ci.yml exec -T mysql \
  mysql -u wikiuser -psqlpass my_wiki -e \
  "INSERT IGNORE INTO sites (site_id, site_global_key, site_type, site_group, site_source, site_language, site_protocol, site_domain, site_data, site_forward, site_config) VALUES (1, 'wikibase', 'mediawiki', 'ronzz', 'local', 'en', 'http', 'wikibase', 'a:0:{}', 1, 'a:0:{}');"

# 0d. GeoGebra app bundle + CORS (the [[File:x.ggb]] sandboxed player). The
#     ~48 MB app is NOT in git — install it on the HOST (the nginx `ggb`
#     service bind-mounts the checkout's player dir). The wiki must serve
#     .ggb with CORS for the player origin (http://127.0.0.1:8083); the WBS
#     image's Apache needs mod_headers + a conf snippet (production does this
#     in nginx).
tools/install-geogebra.sh
docker compose -f dev/docker-compose.ci.yml exec -T -u root wikibase bash -c '
  set -e
  a2enmod headers >/dev/null
  printf "<FilesMatch \"\\.ggb$\">\n\tHeader set Access-Control-Allow-Origin \"*\"\n\tHeader set Cross-Origin-Resource-Policy \"cross-origin\"\n</FilesMatch>\n" > /etc/apache2/conf-enabled/zz-geogebra-cors.conf'
docker compose -f dev/docker-compose.ci.yml restart wikibase
for i in $(seq 1 300); do curl -sf -o /dev/null http://127.0.0.1:8082/api.php && break; sleep 2; done

# 0e. Pyodide distribution (Pyodide4MediaWiki — client-side Python execution).
#     ~49 MB (core + a curated set of pre-built wheels), NOT in git — install
#     it on the HOST before `up -d` (the extension dir is a read-only bind
#     mount). Served from the wiki's own origin; no runtime CDN.
tools/install-pyodide.sh

# 1. D1 importers (vocabulary via maintenance scripts)
docker compose -f dev/docker-compose.ci.yml exec -T wikibase \
  php maintenance/run.php extensions/LibreScienceTools/maintenance/importVocabulary.php --type=property
docker compose -f dev/docker-compose.ci.yml exec -T wikibase \
  php maintenance/run.php extensions/LibreScienceTools/maintenance/importVocabulary.php --type=class
docker compose -f dev/docker-compose.ci.yml exec -T wikibase \
  php maintenance/run.php extensions/LibreScienceTools/maintenance/importVocabulary.php --type=language

# 1b. D1 citation maps (issue #24: {{#cite}}/{{#citations:}} read them at
#     request time — without them citations render title-only):
docker compose -f dev/docker-compose.ci.yml exec -T wikibase \
  php maintenance/run.php extensions/WikibaseCitation/maintenance/importCitationMap.php --force

# 2. Seed: dogfood entities + config emission into the /config volume
python3 -m seed.seed_instance \
  --user CIAdmin --password ci-admin-pass-2026 \
  --api-url http://127.0.0.1:8082/api.php \
  --base-url http://127.0.0.1:8082 \
  --sparql-url http://127.0.0.1:9999/bigdata/namespace/wdq/sparql \
  --config-out dev/config/ronzz-wikibase-config.php \
  --ids-out seed/generated/ids.json \
  --only=properties,classes,languages,preseed,dogfood,config

# 3. Restart the wiki so the emitted config map is loaded
docker compose -f dev/docker-compose.ci.yml restart wikibase
# wait for api.php again

# 3b. Start the WDQS updater NOW (after all entities exist): its time-based
# backoff mode skips changes created while it is mid-catch-up.
docker compose -f dev/docker-compose.ci.yml --profile updater up -d wdqs-updater

# 4. E2E acceptance + XSS
python3 tests/e2e/run_e2e.py check --api-url http://127.0.0.1:8082/api.php \
  --base-url http://127.0.0.1:8082 --sparql-url http://127.0.0.1:9999/bigdata/namespace/wdq/sparql \
  --quote "$(jq -r .dogfood.quotation seed/generated/ids.json)" \
  --code "$(jq -r .dogfood.code seed/generated/ids.json)" \
  --math "$(jq -r .dogfood.math seed/generated/ids.json)" \
  --instance-of "$(jq -r '."properties"."instance of"' seed/generated/ids.json)" \
  --quotation-class "$(jq -r '."classes"."quotation content"' seed/generated/ids.json)" \
  --sparql-wait 180
python3 tests/e2e/run_e2e.py xss --api-url http://127.0.0.1:8082/api.php \
  --base-url http://127.0.0.1:8082 --user CIAdmin --password ci-admin-pass-2026

# 5. Page-flow E2E (issue-#7 Special pages; self-cleaning)
python3 tests/e2e/run_pages_e2e.py --base-url http://127.0.0.1:8082 \
  --api-url http://127.0.0.1:8082/api.php \
  --user CIAdmin --password-file <(echo -n ci-admin-pass-2026)

# 5b. Diagrams E2E (vendored Diagrams — <uml>/<graphviz>/<mscgen>/<mermaid>
#     tags, SANDBOX probe, XSS; needs step 0b's binaries)
python3 tests/e2e/run_diagrams_e2e.py --base-url http://127.0.0.1:8082 \
  --api-url http://127.0.0.1:8082/api.php \
  --user CIAdmin --password-file <(echo -n ci-admin-pass-2026)

# 5c. GeoGebra E2E ([[File:x.ggb]] sandboxed embed + cross-origin player;
#     needs step 0d's bundle + CORS)
python3 tests/e2e/run_geogebra_e2e.py --base-url http://127.0.0.1:8082 \
  --api-url http://127.0.0.1:8082/api.php \
  --user CIAdmin --password-file <(echo -n ci-admin-pass-2026) \
  --player-url http://127.0.0.1:8083/player.html

# Clean reset (keeps nothing):
docker compose -f dev/docker-compose.ci.yml down -v
```

## Notes

- The extensions are bind-mounted read-only from the repo — code edits are
  picked up by `docker compose restart wikibase` (no image rebuild).
- `dev/config/` is mostly generated by the image (gitignored except
  `Extensions.php`); `mkdir -p dev/config` before `up -d` so the mount is
  writable by your user.
- The seed writes the config map into `dev/config/ronzz-wikibase-config.php`
  (gitignored, generated).
- The SPARQL acceptance check needs the WDQS updater to sync — allow a couple
  of minutes (the E2E/verify scripts retry with `--sparql-wait`). PR CI
  skips that updater-sync check (`run_e2e.py check --skip-sparql`) and gates
  the deterministic SPARQL/prefix contract with `run_query_gui_e2e.py`.
- CI caches the WBS first-boot state (`dev/ci-stack-state.sh`): a warm run
  restores the pre-seed `my_wiki` dump + generated `dev/config` files instead
  of re-running the ~10-minute MediaWiki install; cold runs snapshot that
  state for the next run.
- External-authority lookups are replayed from committed fixtures in the
  dev/CI stack (`extensions/LibreScienceTools/fixtures/fetch/fetch-fixtures.json`,
  via `$wgLibreScienceToolsFetchFixtureDirectory` in `Extensions.php`); set
  `LST_FETCH_FIXTURE_MODE=record` + `LST_FETCH_FIXTURE_DIR=/tmp/fetch-fixtures`
  for a recording run (Apache as www-data writes container /tmp; copy the
  file out with `docker compose cp wikibase:/tmp/fetch-fixtures/fetch-fixtures.json …`),
  or leave the global empty/unset in a real deployment to use live provider
  calls. Missing fixtures fail loudly.
- Outbound HTTP through MediaWiki core's `HttpRequestFactory` (the AddSource
  webpage metadata fetch and the `UploadFromUrl` download) replays from
  `http-fixtures.json` in the same fixture directory, wired by a
  `MediaWikiServices` hook (`FixtureHttpRequestFactory`); set
  `LST_HTTP_FIXTURE_MODE=record` + `LST_HTTP_FIXTURE_DIR=/tmp/http-fixtures`
  to record (`docker compose cp wikibase:/tmp/http-fixtures/http-fixtures.json
  …`, or the `record_http_fixtures` workflow dispatch input). A missing entry
  raises `FixtureMissingException` loudly — record the fixture, do not rerun.
- RAM: the full stack (incl. Blazegraph) needs ~2.5 GiB. On a tight machine,
  run only `wikibase` + `mysql` (drop the `wdqs*` services, remove the
  `wdqs-updater` dependency) and skip the SPARQL check.

## Animated GIF thumbnails (Nov 2026)

`dev/config/Extensions.php` sets `$wgMaxImageArea = 60000000` and
`$wgMaxAnimatedGifArea = $wgMaxImageArea`, mirroring production. MediaWiki
freezes a GIF thumbnail to its first frame when the total frame area exceeds
`$wgMaxAnimatedGifArea` (default 12.5 MP); the instance's large animations
are 21–31 MP. After changing the cap in production, delete the stale static
GIF thumbnails (or bump the thumbnail epoch) so they regenerate on demand.
