# LabeledSectionTransclusion (vendored)

Third-party MediaWiki extension, vendored as a plain file copy (the instance
deploy model — extensions are file copies rsynced from the repo, not git
checkouts).

| | |
|---|---|
| Upstream | https://gerrit.wikimedia.org/r/mediawiki/extensions/LabeledSectionTransclusion (GitHub mirror: https://github.com/wikimedia/mediawiki-extensions-LabeledSectionTransclusion) |
| Version | REL1_46 branch |
| Vendored commit | `163e0ec295109ed0984913cdbadc82bcc67db40e` (REL1_46, 2026-12-25) |
| License | GPL-2.0-or-later (`COPYING`) |
| MW requirement | `>= 1.46` (instance runs 1.46) |
| DB changes | none |

Scope of the vendor: runtime files only (`includes/`, `i18n/`,
`extension.json`, `LabeledSectionTransclusion.i18n.magic.php`,
`composer.json`, `COPYING`). Upstream dev tooling (`Gruntfile.js`,
`package.json`, `package-lock.json`, `.phpcs.xml`, `.phan/`, `tests/`,
`CODE_OF_CONDUCT.md`) is intentionally not vendored.

LabeledSectionTransclusion provides the `{{#lst:Page|label}}`,
`{{#lsth:Page|Heading}}` and `{{#lstx:Page|label|replacement}}` parser
functions plus marker tags — named-section transclusion that expands at parse
time (so the `?action=raw&templates=expand` LLM-context URL expands it too).
Used by `Help:Contributing/styleGuide/reviewRubric`, which transcludes the
review-relevant sections of the LLM guide pages instead of duplicating their
text. See `docs/decisions/section-transclusion.md`.

## Local patches

1. **Marker tag renamed to `<lstsection>`** (`includes/Hooks.php`,
   `includes/LabeledSectionTransclusion.php`). Upstream registers a
   `<section>` tag hook whose `noop` renderer returns an empty string. On this
   instance HTML5 `<section>` elements are real content: Portal's home page
   (`HomeRenderer` → `<section class="wb-portal-suggestions">…</section>`)
   emits one inside parser-function HTML, so the tag hook swallowed the
   element and the "May we suggest" block (CI Portal E2E
   `home page missing 'May we suggest'`). The hook now claims only
   `<lstsection begin=… />` / `<lstsection end=… />`; HTML5 `<section>`
   passes through untouched. Re-apply this rename when re-vendoring.
