# AGENTS.md — CloudflarePurge

Purges Cloudflare's cached copy of a file's public URLs when the wiki replaces
them.

## Why

MediaWiki serves uploaded files with `Cache-Control: public, max-age=1209600,
immutable`, and `wikibase.ronzz.org` runs behind Cloudflare. The wiki's own
media URLs are versioned (`?_=<file timestamp>`, see the 2026-12-11 media
cache-busting decision), so pages are never stale — but the **bare**
`/images/…` URL (hand-typed links, API clients such as the wiki-writer MCP)
keeps returning the previous revision for up to 14 days.

## Hooks

| Hook | Action |
|------|--------|
| `UploadComplete` | `Purger::purge([ $file->getUrl() ])` — the original URL, once per successful upload |
| `LocalFilePurgeThumbnails` | `Purger::purge($urls)` — MediaWiki's own rendition URLs, fired during the same upload |

## Rules

- **The token is never logged, committed or written to a wiki page.** It lives
  at `$wgRonzzCloudflarePurgeTokenFile` (default
  `/etc/cloudflare/wikibase-purge.token`, `0640 root:www-data`) and must be
  scoped to **Zone → Cache Purge** only.
- The purge is best-effort: `Purger::purge()` never throws, so an upload (or a
  thumbnail purge) cannot fail because Cloudflare is slow, erroring or
  unconfigured. A missing token leaves the hook inert (debug log only).
- Only purge URLs the wiki itself computed (`$file->getUrl()`, MediaWiki's
  rendition list). Never purge a caller-supplied URL.
- Config: `$wgRonzzCloudflarePurgeEnabled`, `…ZoneId`, `…TokenFile`,
  `…Timeout` (`extension.json` defaults; ZoneId is set in `LocalSettings.php`).
- The hook runs as `www-data` (php-fpm). The manual maintenance script must
  also run as `www-data` — `ronzz` cannot read the token file.

## Manual purge

```bash
sudo -u www-data php maintenance/run.php \
  extensions/CloudflarePurge/maintenance/PurgeFileUrl.php \
  --title="File:<name>" [--dry-run]
```

## Verify

`curl -sI 'https://wikibase.ronzz.org/images/f/fc/<name>'` → `cf-cache-status:
MISS`, then a fresh `last-modified`; the body sha1 equals `imageinfo.sha1`.
