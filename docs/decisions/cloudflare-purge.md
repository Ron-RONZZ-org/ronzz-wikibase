# Decision: purge a file's unversioned URL from Cloudflare on upload

- **Status**: Accepted (2026-12-13)
- **Scope**: `wikibase.ronzz.org` — `extensions/CloudflarePurge`,
  `LocalSettings.php`, `/etc/cloudflare/wikibase-purge.token`
- **Decider**: Rongzhou (`ron@ronzz.org`)

## Context

`/images/` is served `Cache-Control: public, max-age=1209600, immutable`
(14 days) by nginx and cached at the Cloudflare edge. The 2026-12-11 media
cache-busting work (`docs/decisions/media-url-cache-busting.md`) appends
`?_=<file timestamp>` to every wiki-rendered media URL, so content pages, the
viewer and galleries are always fresh — that is the load-bearing design and it
stays.

Two gaps remained:

1. A **hand-typed or API-built** bare `/images/…` URL has no version query and
   is a cache hit on the old object for the whole TTL. This is not theoretical:
   the wiki-writer MCP reads file bytes through `action=query&prop=imageinfo`'s
   unversioned `url`, so an agent that uploaded a new SVG and read it back saw
   the **previous revision**, concluded the upload had failed, and re-uploaded
   in a loop. The same runbook follow-up was left open on 2026-12-11.
2. A manual purge meant the Cloudflare dashboard.

Alternatives considered:

- **Drop `immutable`** or shorten the TTL: loses the CDN win for every static
  asset and does not fix a browser that already cached the object.
- **A Cloudflare cache rule bypassing `/images/`**: correct but sends every
  file request to the origin; no purge token needed. Kept as the fallback if
  the token is not installed.
- **MediaWiki's native `$wgUseCdn` purge**: Cloudflare has no `PURGE` verb, so
  the native CDN purge cannot reach it; a hook calling the Cloudflare API is
  required.

## Decision

1. Add `extensions/CloudflarePurge` (house extension, plain-file deploy):
   - `UploadComplete` purges the original file URL;
   - `LocalFilePurgeThumbnails` purges MediaWiki's own rendition URLs (fired
     during the same upload).
2. The purge is **best-effort**: failures are logged to the `CloudflarePurge`
   channel and never fail the upload. With no token the hook is inert, so the
   extension can ship before the credential exists.
3. A Cloudflare API token scoped to **Zone → Cache Purge** only lives at
   `/etc/cloudflare/wikibase-purge.token` (`0640 root:www-data`); the zone id
   is non-secret and lives in `LocalSettings.php`.
4. Add `maintenance/PurgeFileUrl.php` for a one-off invalidation (replaces the
   dashboard step).
5. Keep the versioned-URL design; the purge only covers the unversioned form.

## Consequences

- Re-uploads refresh the bare URL within seconds; the MCP and hand-typed links
  stop seeing stale bytes.
- A purge cannot evict a browser that already cached the bare URL for its own
  TTL — versioned URLs (or a hard reload) remain the way to guarantee freshness.
- The token was installed on 2026-12-15 (account token `ronzz-wikibase-purge`,
  scoped to Zone → Cache Purge only, created via the account-token API from
  the workstation full-access token) and the one-off purge of
  `File:Cantons-experimental-setup.svg` was verified (`cf-cache-status: MISS`
  → `HIT`; body sha1 matches `imageinfo.sha1`). The runbook and deployment
  page record the provisioning.
- If the token cannot be provisioned, the documented fallback is a Cloudflare
  cache rule bypassing `/images/` (correctness over CDN efficiency).
