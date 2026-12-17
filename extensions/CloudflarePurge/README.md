# CloudflarePurge

Purge Cloudflare's cached copy of a file's public URLs when the wiki replaces
them.

## Why

MediaWiki serves uploaded files with
`Cache-Control: public, max-age=1209600, immutable`, and
**librescience.org runs behind Cloudflare**, so a bare
`/images/…` URL can keep returning a previous revision for up to 14 days after
a re-upload. The wiki's own media URLs are versioned with
`?_=<file timestamp>` (see `RonzzIT:Runbook/Cloudflare` §Caching), so pages are
never stale; the unversioned URL is what hand-typed links and API clients use.

## What it does

| Hook | Purges |
|------|--------|
| `UploadComplete` | the original file URL, once per successful upload |
| `LocalFilePurgeThumbnails` | MediaWiki's own list of rendition URLs, during the same upload (and on a manual thumbnail purge) |

The purge is best-effort: a missing token or a Cloudflare error is logged and
never fails the upload.

## Configuration

In `LocalSettings.php` (after `wfLoadExtension( 'CloudflarePurge' )`):

```php
$wgRonzzCloudflarePurgeZoneId = '525fbc175ed07be953fe4d4164d9cf7d'; // librescience.org
```

The token file defaults to `/etc/cloudflare/wikibase-purge.token`. It must hold
a **single Cloudflare API token with Zone → Cache Purge** for the configured
zone (and nothing else),
`0640 root:www-data`. The canonical copy lives on the server; never commit it
and never paste it into a wiki page, an issue or a chat.

## One-off invalidation

```bash
sudo -u ronzz php maintenance/run.php \
  extensions/CloudflarePurge/maintenance/PurgeFileUrl.php \
  --title="File:Cantons-experimental-setup.svg" [--dry-run]
```

## Verify

```bash
curl -sI 'https://librescience.org/images/f/fc/<name>' \
  | grep -iE 'cf-cache-status|age|last-modified'   # MISS, then a fresh object
```
