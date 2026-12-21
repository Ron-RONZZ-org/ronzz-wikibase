#!/usr/bin/env python3
"""Entity layer of the public content mirror: Wikibase items and properties.

The classic-page layer (`wiki_content_mirror.py`) copies the public text
namespaces. This module copies the **structured** side of the wiki: every
Wikibase item and property, as the JSON the Wikibase API returns.

Why it matters: the semantic namespaces (Person:, Source:, Collective:,
FOSS:, Software:) are thin classic pages — the substance lives in the entity
statements. A mirror without entities is structurally incomplete: it has the
labels but not the ORCID, the licence, the DOI.

Sync model:

- the entity ids come from the ``Item:``/``Property:`` page listings (one
  page per entity);
- every run fetches the current revision id of each entity (``props=info``,
  a small payload) and downloads the full entity **only for the entities whose
  revision changed**;
- ``<dir>/entities/<Q-id>.json`` holds one entity per file (git-friendly: only
  the changed entities change), ``<dir>/entities/index.json`` is a compact
  index (id -> label, description, sitelinked page) for search and tooling.

License: GPL-2.0-or-later
"""

from __future__ import annotations

import json
import re
import time
from pathlib import Path

from wiki_pages_lib import SyncError, WikiApi, now_iso

ENTITY_NAMESPACES = [120, 122]  # Item, Property
ENTITY_PROPS = "info|labels|descriptions|claims|sitelinks|aliases"
WIKI_SITE_ID = "wikibase"  # the wiki's internal site id (sitelink key)
PACE_SECONDS = 1.0


def entity_id(title: str) -> str:
    """``Item:Q42`` / ``Property:P1`` -> ``Q42`` / ``P1``."""
    eid = title.split(":", 1)[-1].strip()
    if not re.fullmatch(r"[A-Z]\d+", eid):
        raise SyncError(f"not an entity id: {title!r}")
    return eid


def entity_path(eid: str) -> str:
    """Mirror path of one entity file."""
    return f"entities/{eid}.json"


def collect_ids(api: WikiApi, namespaces: list[int] | None = None) -> list[str]:
    """Every entity id on the wiki, sorted."""
    ids: set[str] = set()
    for namespace in namespaces or ENTITY_NAMESPACES:
        for title in api.allpages(namespace):
            ids.add(entity_id(title))
        time.sleep(PACE_SECONDS)
    return sorted(ids)


def current_revisions(api: WikiApi, ids: list[str]) -> dict[str, int]:
    """entity id -> current revision id (small payload: ``props=info``)."""
    revisions: dict[str, int] = {}
    for start in range(0, len(ids), 50):
        chunk = ids[start:start + 50]
        for eid, entity in api.wb_entities(chunk, "info").items():
            revisions[eid] = int(entity.get("lastrevid") or 0)
        time.sleep(PACE_SECONDS)
    return revisions


def changed_ids(state: dict, revisions: dict[str, int], full: bool = False) -> list[str]:
    """Entity ids whose content must be (re)fetched."""
    known = state.get("entities", {}) if isinstance(state, dict) else {}
    out: list[str] = []
    for eid, revid in sorted(revisions.items()):
        entry = known.get(eid)
        if full or entry is None or entry.get("revid") != revid:
            out.append(eid)
    return out


def fetch_entities(api: WikiApi, ids: list[str]) -> dict[str, dict]:
    """Full entity payloads for ``ids``."""
    entities: dict[str, dict] = {}
    for start in range(0, len(ids), 50):
        chunk = ids[start:start + 50]
        entities.update(api.wb_entities(chunk, ENTITY_PROPS))
        time.sleep(PACE_SECONDS)
    return entities


def label_of(entity: dict, language: str = "en") -> str:
    """Best-effort label: requested language, then any language."""
    labels = entity.get("labels") or {}
    if language in labels:
        return labels[language].get("value", "")
    for value in labels.values():
        if isinstance(value, dict) and value.get("value"):
            return value["value"]
    return ""


def description_of(entity: dict, language: str = "en") -> str:
    """Best-effort description."""
    descriptions = entity.get("descriptions") or {}
    if language in descriptions:
        return descriptions[language].get("value", "")
    for value in descriptions.values():
        if isinstance(value, dict) and value.get("value"):
            return value["value"]
    return ""


def sitelinked_titles(entity: dict) -> list[str]:
    """Pages sitelinked to the entity.

    The wiki's own site id is ``wikibase`` (a Wikibase repository is not
    keyed by its domain name), so the sitelinks of a File item read
    ``{"wikibase": {"title": "File:360-deg.png"}}`` while the classic pages
    read ``{"enwiki": {"title": "…"}}``.
    """
    titles: list[str] = []
    for site, link in (entity.get("sitelinks") or {}).items():
        title = link.get("title")
        if not title:
            continue
        titles.append(title if site == WIKI_SITE_ID else f"{site}:{title}")
    return sorted(titles)


def build_index(entities: dict[str, dict]) -> dict:
    """Compact index: id -> label, description, sitelinked pages."""
    index: dict[str, dict] = {}
    for eid, entity in entities.items():
        index[eid] = {
            "label": label_of(entity),
            "description": description_of(entity),
            "sitelinks": sitelinked_titles(entity),
        }
    return index


def write_entity(root: Path, eid: str, entity: dict) -> str:
    """Write one entity file; returns its mirror path."""
    path = entity_path(eid)
    dest = root / path
    dest.parent.mkdir(parents=True, exist_ok=True)
    dest.write_text(
        json.dumps(entity, indent=2, sort_keys=True, ensure_ascii=False) + "\n",
        encoding="utf-8",
    )
    return path


def write_index(root: Path, index: dict) -> str:
    """Write ``entities/index.json``; returns its mirror path."""
    path = "entities/index.json"
    dest = root / path
    dest.parent.mkdir(parents=True, exist_ok=True)
    dest.write_text(
        json.dumps(index, indent=2, sort_keys=True, ensure_ascii=False) + "\n",
        encoding="utf-8",
    )
    return path


def sync_entities(
    api: WikiApi,
    root: Path,
    state: dict,
    *,
    full: bool = False,
    dry_run: bool = False,
) -> dict:
    """Mirror the entity layer; mutates ``state['entities']``.

    Returns a summary dict (written / unchanged / counts).
    """
    ids = collect_ids(api)
    revisions = current_revisions(api, ids)
    changed = changed_ids(state, revisions, full=full)
    written: list[str] = []
    if dry_run:
        return {
            "total": len(ids),
            "changed": len(changed),
            "written": [],
            "unchanged": len(ids) - len(changed),
            "synced_at": now_iso(),
        }

    entities = fetch_entities(api, changed)
    for eid in changed:
        entity = entities.get(eid)
        if entity is None:
            print(f"[warn] {eid}: no entity returned (skipped)")
            continue
        write_entity(root, eid, entity)
        written.append(eid)
        state.setdefault("entities", {})[eid] = {
            "revid": revisions.get(eid, 0),
            "path": entity_path(eid),
            "synced_at": now_iso(),
        }

    # The index is rebuilt from the mirrored files so it never drifts from them.
    index: dict[str, dict] = {}
    for eid in ids:
        path = root / entity_path(eid)
        if not path.is_file():
            continue
        entity = json.loads(path.read_text(encoding="utf-8"))
        index[eid] = {
            "label": label_of(entity),
            "description": description_of(entity),
            "sitelinks": sitelinked_titles(entity),
        }
    write_index(root, index)
    return {
        "total": len(ids),
        "changed": len(changed),
        "written": written,
        "unchanged": len(ids) - len(changed),
        "synced_at": now_iso(),
    }
