# Decision: LEGO set vocabulary and package uploads

- **Status**: Accepted (Dec 21 2026)
- **Scope**: `librescience.org` — upload allow-list and MIME normalisation,
  the EmbeddableContent LEGO vocabulary, the seed config map, and the first
  LEGO set entity (Veramiko Lego Builder)
- **Decider**: Rong Zhou (`ron@ronzz.org`)

## Context

The Veramiko Lego Builder (brickcad) exports each finished model as an LDraw
model (`.mpd`), a ZIP package (model, render, instruction booklet, parts
list, BrickLink wanted list, stickers) and a PDF booklet. Publishing a model
on the wiki needs two things the instance did not have:

1. **Uploads.** `.zip` was rejected: MediaWiki 1.46's MimeAnalyzer magic table
   maps the ZIP magic (`PK\x03\x04`) to `application/epub+zip`, so the `.zip`
   extension and the detected MIME disagree. `.mpd`/`.ldr` were rejected too:
   fileinfo detects `text/plain`, but no MimeMap entry maps the extensions.
2. **A semantic class.** No class described a LEGO set, and no property
   attached a model file or a ZIP package to an entity.

## Decision

1. **Upload allow-list** (production `LocalSettings.php` and dev/CI
   `dev/config/Extensions.php`): add `zip`, `mpd`, `ldr` to
   `$wgFileExtensions`. A `MimeMagicInit` hook registers
   `text/plain mpd ldr`; a `MimeMagicImproveFromExtension` hook normalises a
   `.zip` whose detected type is `application/epub+zip` back to
   `application/zip` (the same hook pair the `.m4a` normalisation uses).
2. **Vocabulary** (`extensions/EmbeddableContent/manifests/`):
   - class **`LEGO set`** (aligned to Wikidata [Q6518582]); config key
     `legoClasses.legoSet`;
   - properties: **`designer`** (item, aligned to Wikidata P287),
     **`number of pieces`** (quantity), **`brick system`** (string),
     **`intended age`** (string), **`set number`** (string),
     **`model file`** (item — the File item of the `.mpd`), **`design
     package`** (item — the File item of the ZIP package); config map
     `legoProperties` also carries the shared licence/access keys
     (`license`, `licenseInfo`, `image`, `hasAccessFile`, `accessUrl`,
     `file`, `accessStatus`, `archivedText`, `language`).
   - `EmbeddableContentConfig::legoClasses()` / `legoPropertyIds()` read the
     emitted maps; `seed/config_builder.py` emits them from the manifests.
3. **Facts reuse shared properties**: the entity carries `designer`
   (instead of `attributed to`, which would duplicate it), `license` +
   `additional license information`, `image` (the render's File: URL), and
   the manual through the **Source access-file model** (`has access file` to
   an `access file` item with `access status` / `language` qualifiers). No
   second manual/file property vocabulary.
4. **First entity** (Christmas market stall, 48 pieces): `design package`
   links the uploaded ZIP File item, `model file` links the uploaded `.mpd`
   File item, and the PDF booklet is an `access file` linked via
   `has access file`.

## What this does NOT do (and why)

- **No `Lego:` namespace, form, API or MCP tool yet** — the namespace,
  auto-created entity and `lego-publish` / `lego-manual-update` flow are the
  next step; this change only makes the files uploadable and the semantic
  entity attachable.
- **No second file property for the manual** — it reuses the Source
  access-file items (`access file` class + `has access file`).
- **No datatype change for existing properties** — the model file and the
  design package are new item-valued properties, never overloaded on the
  manual/file URL property.

## Consequences

- Re-seed required: the D1 `importVocabulary.php` run creates the seven
  properties and one class (create-only), then a full seed re-emission
  (`--only=properties,classes,languages,preseed,config`, never `--only=config`)
  emits `legoClasses`/`legoProperties`; php-fpm restart + objectcache purge
  follows.
- The uploaded file items keep the upload-file item-per-upload class
  (`image`); the semantic role is carried by the linking property
  (`model file` / `design package` / `has access file`).

## References

- `extensions/EmbeddableContent/manifests/classes.csv` ·
  `extensions/EmbeddableContent/manifests/properties.csv`
- `seed/config_builder.py` · `seed/config_builder.py` LEGO maps
- `extensions/EmbeddableContent/includes/EmbeddableContentConfig.php`
- `dev/config/Extensions.php` (upload hooks mirror)
