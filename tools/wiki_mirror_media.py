#!/usr/bin/env python3
"""Media layer of the public content mirror: the files behind ``[[File:…]]``.

The classic-page layer copies the ``File:`` page text; this module copies the
**binaries** those pages point at.

Licence gate (the whole point of the module): the mirror repository is
**public**, so a file is mirrored only when its licence allows redistribution.
The licence is not on the file page but on the file's Wikibase item
(``P34`` license), with the optional ``P86`` rights basis, ``P61`` author
name, ``P6`` attributed to, ``P28`` source and ``P7`` source URL.

- ``REDISTRIBUTABLE_LICENCES`` holds the licences accepted here (CC BY, CC BY-SA,
  CC0, public domain, GPL). Everything else — non-commercial, no-derivatives,
  "all rights reserved", proprietary, or *no licence recorded* — is **not**
  copied into the public repository; those files stay reachable through the
  live wiki and are mirrored by the private ``ronzz-it-runbooks`` repository.
- No size cap: a redistributable file is mirrored whatever its size.

Sync model: every run lists the files with their sha1; a file is downloaded
only when its sha1 differs from the mirrored copy.

License: GPL-2.0-or-later
"""

from __future__ import annotations

import json
import time
from pathlib import Path

from wiki_pages_lib import SyncError, WikiApi, now_iso

#: Licences whose media may be republished in the public mirror.
REDISTRIBUTABLE_LICENCES = {
    "Q311": "GNU GPL-3.0",
    "Q318": "CC0 1.0",
    "Q319": "CC BY 4.0",
    "Q320": "CC BY-SA 4.0",
    "Q3663": "public domain",
    "Q610": "public domain",
    "Q615": "CC BY 3.0",
    "Q616": "CC BY-SA 3.0",
}

LICENCE_PROPERTY = "P34"
RIGHTS_BASIS_PROPERTY = "P86"
AUTHOR_PROPERTY = "P61"
ATTRIBUTED_TO_PROPERTY = "P6"
SOURCE_PROPERTY = "P28"
SOURCE_URL_PROPERTY = "P7"
PACE_SECONDS = 1.0


def media_path(file_name: str) -> str:
    """Mirror path of one media file (``media/<name>``)."""
    from wiki_content_mirror import safe_component

    parts = [safe_component(part) for part in file_name.split("/")]
    return "/".join(["media"] + parts)


def is_redistributable(licence_id: str | None) -> bool:
    """True when the licence allows redistribution in a public repository."""
    return licence_id in REDISTRIBUTABLE_LICENCES


def claim_value(entity: dict, property_id: str) -> str | None:
    """First value of ``property_id`` as a plain string (entity id or text)."""
    for statement in (entity.get("claims") or {}).get(property_id, []):
        value = ((statement.get("mainsnak") or {}).get("datavalue") or {}).get("value")
        if isinstance(value, dict):
            value = value.get("id") or value.get("text")
        if value:
            return str(value)
    return None


def collect_licences(api: WikiApi, files: list[dict]) -> dict[str, dict]:
    """Canonical ``File:`` title -> licence facts taken from its Wikibase item.

    ``{"File:X.png": {"item": "Q1", "licence": "Q320", "author": "…", …}}``
    """
    item_ids = sorted({entry["item"] for entry in files if entry.get("item")})
    facts: dict[str, dict] = {}
    for start in range(0, len(item_ids), 50):
        chunk = item_ids[start:start + 50]
        entities = api.wb_entities(chunk, "claims")
        for eid, entity in entities.items():
            licence = claim_value(entity, LICENCE_PROPERTY)
            facts[eid] = {
                "licence": licence,
                "licence_label": REDISTRIBUTABLE_LICENCES.get(licence or "", ""),
                "rights_basis": claim_value(entity, RIGHTS_BASIS_PROPERTY),
                "author": claim_value(entity, AUTHOR_PROPERTY),
                "attributed_to": claim_value(entity, ATTRIBUTED_TO_PROPERTY),
                "source": claim_value(entity, SOURCE_PROPERTY),
                "source_url": claim_value(entity, SOURCE_URL_PROPERTY),
            }
        time.sleep(PACE_SECONDS)

    by_title: dict[str, dict] = {}
    for entry in files:
        eid = entry.get("item")
        if not eid:
            continue
        fact = dict(facts.get(eid, {}))
        fact["item"] = eid
        by_title[entry["title"]] = fact
    return by_title


def build_media_index(files: list[dict], licences: dict[str, dict]) -> dict:
    """``{File: title: {path, size, mime, sha1, licence, …}}`` for the index."""
    index: dict[str, dict] = {}
    for entry in files:
        title = entry["title"]
        facts = licences.get(title, {})
        licence_id = facts.get("licence")
        index[title] = {
            "name": entry.get("name", ""),
            "path": media_path(entry.get("name", "")),
            "size": entry.get("size", 0),
            "mime": entry.get("mime", ""),
            "sha1": entry.get("sha1", ""),
            "url": entry.get("url", ""),
            "uploader": entry.get("user", ""),
            "timestamp": entry.get("timestamp", ""),
            "licence": licence_id or "",
            "licence_label": REDISTRIBUTABLE_LICENCES.get(licence_id or "", ""),
            "rights_basis": facts.get("rights_basis") or "",
            "author": facts.get("author") or "",
            "attributed_to": facts.get("attributed_to") or "",
            "source": facts.get("source") or "",
            "source_url": facts.get("source_url") or "",
            "item": facts.get("item", ""),
            "redistributable": is_redistributable(licence_id),
            "mirrored": False,
        }
    return index


def write_media_index(root: Path, index: dict) -> str:
    """Write ``media/index.json``; returns its mirror path."""
    path = "media/index.json"
    dest = root / path
    dest.parent.mkdir(parents=True, exist_ok=True)
    dest.write_text(
        json.dumps(index, indent=2, sort_keys=True, ensure_ascii=False) + "\n",
        encoding="utf-8",
    )
    return path


def sync_media(
    api: WikiApi,
    root: Path,
    state: dict,
    *,
    full: bool = False,
    dry_run: bool = False,
) -> dict:
    """Mirror the media layer; mutates ``state['media']``.

    Returns a summary dict (mirrored / skipped / bytes).
    """
    files = api.all_files()
    licences = collect_licences(api, files)
    mirrored: list[str] = []
    present: set[str] = set()
    skipped: list[str] = []
    restricted: list[str] = []
    total_bytes = 0
    known = state.get("media", {}) if isinstance(state, dict) else {}

    for entry in files:
        title = entry["title"]
        facts = licences.get(title, {})
        licence_id = facts.get("licence")
        name = entry.get("name", "")
        if not is_redistributable(licence_id):
            skipped.append(title)
            continue
        sha1 = entry.get("sha1", "")
        path = media_path(name)
        dest = root / path
        previous = known.get(title, {})
        if not full and previous.get("sha1") == sha1 and dest.is_file():
            # Unchanged from the previous run: not downloaded again, but the
            # file is in the mirror and the index must say so.
            present.add(title)
            continue
        if dry_run:
            mirrored.append(title)
            present.add(title)
            total_bytes += entry.get("size", 0)
            continue
        if not entry.get("url"):
            raise SyncError(f"{title}: no file url returned")
        try:
            payload = api.download(entry["url"])
        except SyncError as exc:
            # Copyright-restricted files are served behind a signed media
            # cookie that an API session never gets. They are refused by the
            # licence gate anyway; a failure here means the gate and the
            # server disagree, so the file is skipped (not mirrored) and the
            # reason is kept in the index.
            print(f"[warn] {title}: {exc} — not mirrored")
            restricted.append(title)
            continue
        dest.parent.mkdir(parents=True, exist_ok=True)
        dest.write_bytes(payload)
        present.add(title)
        mirrored.append(title)
        total_bytes += len(payload)
        state.setdefault("media", {})[title] = {
            "sha1": sha1,
            "size": len(payload),
            "path": path,
            "licence": licence_id,
            "synced_at": now_iso(),
        }

    index = build_media_index(files, licences)
    for title, entry in index.items():
        entry["mirrored"] = title in present
    for title in restricted:
        index.setdefault(title, {})["restricted"] = True
    if not dry_run:
        write_media_index(root, index)
    return {
        "total": len(files),
        "mirrored": mirrored,
        "skipped": len(skipped),
        "restricted": len(restricted),
        "bytes": total_bytes,
        "redistributable": sum(1 for entry in index.values() if entry["redistributable"]),
        "synced_at": now_iso(),
    }
