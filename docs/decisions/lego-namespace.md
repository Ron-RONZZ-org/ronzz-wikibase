# Decision: `Lego:` namespace and LEGO set publication

- **Status**: Accepted (Dec 21 2026). Owner: ronzz.org.
- **Scope**: `extensions/Lego`, the `Lego:` namespace (2026/2027), `action=addlego`/`addlego-fields`,
  `Template:Lego`, MCP `lego-publish`/`lego-manual-update`.

## Decision

1. **Namespace** `Lego:` (NS_LEGO 2026, NS_LEGO_TALK 2027): content namespace,
   searchable, subpages enabled (production LocalSettings + dev mirror +
   LanguageBar).
2. **`Lego:<page>`** is a classic wikitext page (`{{Lego}}` infobox + prose),
   auto-sitelinked to a LEGO-set item (class `LEGO set`, Q6518582-aligned)
   through the generic EmbeddableContent page-entity kind registered by
   `extensions/Lego`. Subpages (including `/manual`) and `Lego:Main` are not
   itemized.
3. **`Lego:<page>/manual`** is a complete HTML build manual stored as
   content model `text`; `LegoDocumentRule` registers it with
   `RawHtmlSandboxRenderer`, which serves it via `Special:RawHtmlFrame` and
   renders the sandboxed page view/preview.
4. **Facts** (designer, number of pieces, brick system, intended age, set
   number, model file, design package, image, licence, additional licence
   information, year, source URL)
   use the new LEGO properties; credit uses `designer` (no duplicate
   `attributed to`). The manual is multi-access via the Source access-file
   model: an `access URL` entry for the HTML manual plus an `access file`
   item for the PDF booklet (`has access file`).
5. **Publication** is `action=addlego` (create/update page + item + statements
   + manual + access entries) and `addlego-fields`; MCP exposes
   `lego-publish` (optional local uploads of model/package/render/PDF + a
   read-back verification) and `lego-manual-update`. `embeddable-add-semantic-entity`
   gains `kind=lego-set`.

## Consequences

The first published set is `Lego:Christmas market stall` (item Q5081, 48
pieces) with its 11-step HTML manual, PDF booklet access file, `.mpd` model
file and `.zip` design package. Upload allow-list: `zip`, `mpd`, `ldr` (with
MIME normalisation).
