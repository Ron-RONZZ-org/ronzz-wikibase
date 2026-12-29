# Decision: `open licence` class and the preseed `open` flag

- **Status**: Accepted (2026-12-29)
- **Scope**: `extensions/EmbeddableContent/manifests/{classes,preseed}.csv`,
  `seed/{manifest_loader,seed_instance}.py`, `seed/tests/test_seed.py`
- **Decider**: Rongzhou (`ron@ronzz.org`)

## Context

The LLM-context gate needs to answer one question about a licence item: **is
this licence an open licence?** — i.e. does it grant the reuse of the work
(reuse, modification, redistribution)? Today the seed only carries the `foss`
flag, which marks the software licences that qualify as free/open-source (used
by the `FOSS:` vs `Software:` classic-page split on `Special:AddSoftware`).

`foss` is too narrow for that question: a Creative Commons **BY-NC** or
**BY-ND** licence *is* an open licence (it grants reuse) while it is **not**
a FOSS licence (no commercial use / no derivatives). Conversely a proprietary
licence is neither. Reusing `foss` would misclassify exactly those CC items.

## Decision

1. **New class `open licence`** in `classes.csv` — `open licence` / `licence
   ouverte` / `malferma permesilo`, one-line descriptions in the three
   instance languages, **unaligned on purpose** (no Wikidata QID: the class is
   a local classification predicate, not an imported ontology term — same
   choice as `free software license`).
2. **New `open` column** in `preseed.csv` (after `foss`). `true` for every
   software-licence row that grants reuse of the work:
   - the Creative Commons licences — CC0 1.0, CC BY / BY-SA / BY-ND / BY-NC /
     BY-NC-SA / BY-NC-ND at 4.0 and 3.0;
   - GNU FDL-1.3, The Unlicense, Public domain, Open Database License 1.0;
   - every row whose `foss` is `true` (GPL/LGPL/AGPL, MIT, Apache, BSD, ISC,
     zlib, Boost, MPL, EPL, CDDL, EUPL, Artistic, 0BSD, …).
   `false` for `Proprietary`, `All rights reserved`, and every non-licence
   row (operating system, user interface, rights basis, review status,
   extraction method).
3. **Seed**: `manifest_loader.load_preseed` parses `open` into each row as a
   boolean (same parsing as `foss`). `phase_preseed` adds `instance of → open
   licence` to every `open`-flagged software-licence item — newly created items
   and pre-existing ones alike (idempotent: `add_claims` skips claims already
   present, so re-running converges, exactly like the `foss` case). The
   dry-run plan prints the extra class.

The class item is resolved by `self.class_ids.get("open licence")` — the same
label-derived lookup as every other class; no ids are hardcoded.

## Consequences

- A licence item carries `instance of open licence` — the gate inspects that
  statement instead of maintaining its own licence allow-list.
- `foss` and `open` stay independent predicates: `foss` drives the
  `FOSS:`/`Software:` page kind (unchanged behaviour), `open` answers reuse.
- Idempotent and re-runnable: `--only=classes,preseed` on an already seeded
  instance adds the class and backfills the statement on existing items; no
  data migration and no config-map change (the gate queries the item's
  statements directly).
- Requiring `open` on a new licence row is enforced by the seed tests: every
  `open` row must be a `software license` row, and every `foss` row must be
  `open`.
