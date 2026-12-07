# Decision: Wikimedia transcoded audio/video URLs in the upload flow

- **Status**: Accepted (2026-12-06)
- **Scope**: `wikibase.ronzz.org` — `Special:Upload` URL mode, the shared
  upload metadata path, and the dev/CI upload allow-list
- **Decider**: Rong Zhou (`ron@ronzz.org`)

## Context

A contributor pasted a Wikipedia **transcoded** video URL:

```
https://upload.wikimedia.org/wikipedia/commons/transcoded/8/82/<Name>.webm/<Name>.webm.480p.vp9.webm
```

`WikimediaFileUrl::fileTitle()` only understood the original and `/thumb/`
CDN shapes, so it returned the **derivative** name (`File:<Name>.webm.480p.vp9.webm`)
instead of `File:<Name>.webm`. The Commons `imageinfo` query therefore missed,
the browser path fell back to the server-side probe from the shared
Oracle-Cloud IP, and Wikimedia rate-limited it — the same failure class the
2026-08 upload work fixed for images. Audio renditions have the same shape
(`<Name>.ogg/<Name>.ogg.mp3`).

The bytes the user pasted are the **rendition**; the metadata (author,
licence, description, canonical title) lives on the **original** file. The
two must not be conflated: using the original's URL would upload a large,
possibly unsupported source file, and using the original's MIME for the
destination name mismatches the rendition's bytes (an `.ogg` original's
`.mp3` rendition).

## Decision

1. **Title resolution follows the rendition shape.** `fileTitle()` treats
   `/transcoded/` exactly like `/thumb/`: the original file name is the path
   segment before the rendition file (`renditionName()`). The JS mirror
   `extractFileTitle()` does the same, so the CORS browser `imageinfo` call
   succeeds and the server-side probe is not needed.
2. **The pasted rendition remains the bytes source.** New
   `WikimediaFileUrl::isTranscodedUrl()` (JS mirror). `resolveBytesUrl()`
   returns the pasted URL before the cached metadata `fileUrl`, so the
   browser blob fallback uploads the 480p/audio rendition, not the original.
3. **The destination extension follows the rendition.** `applyMeta()` uses
   the URL's own extension first and force-corrects the autofilled name even
   when the "auto-correct extension" option is off. The server-side
   `UploadForm:BeforeProcessing` MIME relabel remains the final guard.
4. **MIME metadata stays the original's.** Author/licence/description come
   from the original `imageinfo` response; the file itself is the rendition.
   The upload's MIME is sniffed from the bytes server-side.
5. **Dev/CI parity.** `dev/config/Extensions.php` declares
   `ogg/ogv/oga/webm/mp4/m4a` for the dev/CI stack (no TimedMediaHandler
   there). Production already allows them via TMH.

## Consequences

- A pasted transcoded video/audio URL validates, autofills the original's
  attribution, and uploads the rendition with a matching extension.
- The original file is not fetched; a very large source video cannot exhaust
  the 100 MB URL cap.
- No new vocabulary, config-map key, or production `LocalSettings` change.
  Deploy = extension rsync + php-fpm restart (+ message/objectcache purge if
  the i18n text changes — it does not in this change).

## Tests

`tests/Unit/Fetch/WikimediaFileUrlTest.php`:

- `/transcoded/` video and audio URLs resolve to the original title;
- `isTranscodedUrl()` true for renditions, false for originals/thumbs/other
  hosts;
- `fileQuery()` for a transcoded URL returns the Commons API and the original
  title.
