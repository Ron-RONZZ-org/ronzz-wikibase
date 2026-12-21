# Decision: the public content mirror carries entities and only redistributable media

- **Status**: Accepted (Dec 21 2026)
- **Scope**: `librescience.org` — the public content mirror (`Ron-RONZZ-org/ronzzwikibase-public-mirror`)
- **Decider**: Rongzhou (`ron@ronzz.org`)

## Context

The public mirror was a snapshot of the classic **text** namespaces only (Main,
Cheatsheet, HowItWorks, FOSS, Person, Source, Collective, Software). Two gaps
followed from that:

1. **The semantic content was missing.** A `Person:` or `Source:` page is a thin
   classic page — a label, a template call, a link. The substance (ORCID, DOI,
   licence, authorship, the statements themselves) lives in the Wikibase entity
   behind the page. A text-only snapshot therefore carried the labels without
   the facts: 3,944 entities (3,840 items + 104 properties) were absent.
2. **No media was mirrored.** Every `[[File:…]]` in the snapshot pointed at
   `librescience.org/images/…`, so an image was a dead link whenever the wiki
   was unreachable — exactly the situation the mirror exists for.

The obvious fix for both is to copy the entities and the binaries. The second
one is not a copy decision but a **legal** one: the mirror repository is
**public**. The wiki hosts 797 files (472 MB), among them scanned books and
scholarly articles, and the instance records the licence of a file **not** on
the file page but on the file's Wikibase item (`P34` license, `P86` rights
basis, `P61` author name, `P6` attributed to, `P28` source, `P7` source URL).
Only 659 of the 806 `File:` pages carry such an item.

## Decision

The public mirror grows **three layers**, and the media layer is behind a
**licence gate**:

1. **Classic pages** — the public text namespaces, plus the namespaces that
   were missing (`File:` page text, `MediaWiki:`, `Template:`, `Help:`,
   `Category:`, `Forum:`, `Module:`, `Dataset:`, `Animation:`, `GeoGebra:`,
   `Agent:`). `RonzzIT:` and `RonzzInt:` stay refused: the mirror tool raises
   on them by design.
2. **Entities** — one JSON file per Wikibase item/property
   (`entities/<Q-id>.json`) plus a compact `entities/index.json`. Only the
   entities whose revision changed are refetched.
3. **Media** — the binaries behind `[[File:…]]`, **only** when the licence
   recorded on the file's item allows redistribution: CC BY, CC BY-SA, CC0,
   public domain, GPL. No size cap. Everything else — non-commercial,
   no-derivatives, "all rights reserved", proprietary, and *no licence
   recorded* — is refused and stays reachable through the live wiki; the
   private `ronzz-it-runbooks` mirror carries those files for offline use.

`media/index.json` records every file with its licence, author, source, sha1
and upstream URL, so a consumer can tell a mirrored file from a link-only one.

## Why

- **The facts live in the entities.** Without them the snapshot is
  structurally incomplete: the interesting part of a `Person:` page is not on
  the page. One JSON file per entity also keeps git diffs small — only the
  changed entity changes.
- **A public repository may only redistribute what the licence allows.** The
  instance's own licence data is the authority, not a hand-maintained list of
  file names. The gate reads `P34` from the file's item, so a licence change
  on the wiki takes effect on the next run (15 minutes).
- **The licence is already data, so the mirror needs no second source of
  truth.** The same item carries the author, the rights basis and the source
  URL — the attribution a redistribution needs. Copying the file *and* its
  facts keeps them consistent.
- **The split keeps both mirrors useful.** The public one stays small enough
  to clone and carries only what may be republished; the private one stays
  complete for offline recovery. Neither has to be a compromise.

## Consequences

- The public mirror grows by roughly **175 MB of media** (343 redistributable
  files) and **~8 MB of entity JSON**. The largest mirrored file is 19 MB —
  comfortably under GitHub's per-file limit.
- 454 files are **link-only** in the public mirror (451 with a recorded
  non-redistributable licence, plus the files without any licence fact). They
  are listed in `media/index.json` with their licence, so nothing is silently
  dropped.
- The accepted-licence list is a constant in
  `tools/wiki_mirror_media.py`. A new licence on the instance is refused
  until the list is extended — fail-closed, which is the safe direction for a
  public repository.
- The mirror tool still never writes to the wiki and still refuses the gated
  namespaces; the public/private split is unchanged.

## Alternatives rejected

- **Copy every file, filter by size.** A size cap is not a licence filter: the
  largest non-redistributable files are the scanned books, and a public
  repository holding them would be redistributing them.
- **Mirror the files by URL only** (the status quo). Keeps the repository
  small, but the mirror stays broken for the one thing it exists for — reading
  a runbook with its diagram while the wiki is down.
- **Import the whole wiki into a local MediaWiki** (`dumpBackup.php --full`
  plus the wikibase-docker stack). The most complete answer, but an
  operational project of its own: a 16 GB stack, a nightly dump and a
  restore path. The layered mirror covers the same ground for a fraction of
  the cost.
