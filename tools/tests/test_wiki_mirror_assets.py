"""Unit tests for the entity and media layers of the content mirror.

Covers tools/wiki_mirror_entities.py and tools/wiki_mirror_media.py — pure
helpers plus the API-shaped seams (no network).

Run with: python3 -m unittest discover -s tools/tests

License: GPL-2.0-or-later
"""

from __future__ import annotations

import json
import sys
import tempfile
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent.parent))

import wiki_content_mirror as wm  # noqa: E402
import wiki_mirror_entities as we  # noqa: E402
import wiki_mirror_media as wmm  # noqa: E402


class FakeApi:
    """Minimal stand-in for WikiApi (wb_entities)."""

    def __init__(self, entities: dict[str, dict]):
        self._entities = entities

    def wb_entities(self, ids, props):
        return {eid: self._entities[eid] for eid in ids if eid in self._entities}


class EntityIdTest(unittest.TestCase):

    def test_item_page_title(self):
        self.assertEqual("Q42", we.entity_id("Item:Q42"))

    def test_property_page_title(self):
        self.assertEqual("P1", we.entity_id("Property:P1"))

    def test_non_entity_title_is_refused(self):
        with self.assertRaises(wm.SyncError):
            we.entity_id("Main:Set")

    def test_entity_path(self):
        self.assertEqual("entities/Q42.json", we.entity_path("Q42"))


class ChangedIdsTest(unittest.TestCase):

    def _state(self, eid, revid):
        return {"entities": {eid: {"revid": revid}}}

    def test_new_entity_is_changed(self):
        self.assertEqual(
            ["Q1"],
            we.changed_ids({"entities": {}}, {"Q1": 5}),
        )

    def test_same_revid_is_unchanged(self):
        self.assertEqual(
            [],
            we.changed_ids(self._state("Q1", 5), {"Q1": 5}),
        )

    def test_new_revid_is_changed(self):
        self.assertEqual(
            ["Q1"],
            we.changed_ids(self._state("Q1", 5), {"Q1": 6}),
        )

    def test_full_refetches_everything(self):
        self.assertEqual(
            ["Q1"],
            we.changed_ids(self._state("Q1", 5), {"Q1": 5}, full=True),
        )


class LabelTest(unittest.TestCase):

    def test_english_label(self):
        entity = {"labels": {"en": {"value": "GraphQL"}}}
        self.assertEqual("GraphQL", we.label_of(entity))

    def test_falls_back_to_any_language(self):
        entity = {"labels": {"fr": {"value": "GraphQL"}}}
        self.assertEqual("GraphQL", we.label_of(entity))

    def test_description(self):
        entity = {"descriptions": {"en": {"value": "query language"}}}
        self.assertEqual("query language", we.description_of(entity))

    def test_missing_label_is_empty(self):
        self.assertEqual("", we.label_of({}))


class EntityIndexTest(unittest.TestCase):

    def test_index_shape(self):
        entities = {
            "Q42": {
                "labels": {"en": {"value": "GraphQL"}},
                "descriptions": {"en": {"value": "query language"}},
                "sitelinks": {"wikibase": {"title": "GraphQL"}},
            }
        }
        index = we.build_index(entities)
        self.assertEqual("GraphQL", index["Q42"]["label"])
        self.assertEqual("query language", index["Q42"]["description"])
        self.assertEqual(["GraphQL"], index["Q42"]["sitelinks"])

    def test_file_sitelink_keeps_the_namespace_prefix(self):
        entity = {"sitelinks": {"wikibase": {"title": "File:360-deg.png"}}}
        self.assertEqual(["File:360-deg.png"], we.sitelinked_titles(entity))


class MediaPathTest(unittest.TestCase):

    def test_plain_name(self):
        self.assertEqual("media/Veramiko-login.png", wmm.media_path("Veramiko-login.png"))

    def test_spaces_are_kept(self):
        self.assertEqual("media/a file.png", wmm.media_path("a file.png"))

    def test_slash_becomes_a_directory(self):
        self.assertEqual("media/dir/file.png", wmm.media_path("dir/file.png"))


class LicenceGateTest(unittest.TestCase):

    def test_cc_by_sa_is_redistributable(self):
        self.assertTrue(wmm.is_redistributable("Q320"))

    def test_public_domain_is_redistributable(self):
        self.assertTrue(wmm.is_redistributable("Q610"))

    def test_non_commercial_is_not(self):
        self.assertFalse(wmm.is_redistributable("Q613"))

    def test_no_derivatives_is_not(self):
        self.assertFalse(wmm.is_redistributable("Q614"))

    def test_all_rights_reserved_is_not(self):
        self.assertFalse(wmm.is_redistributable("Q2799"))

    def test_missing_licence_is_not(self):
        self.assertFalse(wmm.is_redistributable(None))


class ClaimValueTest(unittest.TestCase):

    def test_entity_value(self):
        entity = {"claims": {"P34": [{"mainsnak": {"datavalue": {"value": {"id": "Q320"}}}}]}}
        self.assertEqual("Q320", wmm.claim_value(entity, "P34"))

    def test_string_value(self):
        entity = {"claims": {"P61": [{"mainsnak": {"datavalue": {"value": "Jane Doe"}}}]}}
        self.assertEqual("Jane Doe", wmm.claim_value(entity, "P61"))

    def test_missing_property(self):
        self.assertIsNone(wmm.claim_value({}, "P34"))


class CollectLicencesTest(unittest.TestCase):

    def test_licence_comes_from_the_file_item(self):
        api = FakeApi(
            {"Q1": {"claims": {"P34": [{"mainsnak": {"datavalue": {"value": {"id": "Q320"}}}}]}}},
        )
        files = [{"title": "File:X.png", "name": "X.png", "item": "Q1"}]
        facts = wmm.collect_licences(api, files)
        self.assertEqual("Q320", facts["File:X.png"]["licence"])
        self.assertEqual("Q1", facts["File:X.png"]["item"])

    def test_file_without_an_item(self):
        api = FakeApi({})
        files = [{"title": "File:X.png", "name": "X.png", "item": ""}]
        facts = wmm.collect_licences(api, files)
        self.assertNotIn("File:X.png", facts)


class MediaIndexTest(unittest.TestCase):

    def test_entry_carries_the_licence_and_the_flag(self):
        files = [{"title": "File:X.png", "name": "X.png", "size": 10,
                  "mime": "image/png", "sha1": "abc", "url": "https://example.org/X.png",
                  "user": "Rongzhou", "timestamp": "2026-01-01T00:00:00Z", "item": "Q1"}]
        licences = {
            "File:X.png": {
                "item": "Q1", "licence": "Q320", "licence_label": "CC BY-SA 4.0",
                "author": "Jane Doe", "rights_basis": "Q9", "source": "",
                "source_url": "https://example.org", "attributed_to": "",
            }
        }
        index = wmm.build_media_index(files, licences)
        entry = index["File:X.png"]
        self.assertEqual("media/X.png", entry["path"])
        self.assertEqual("CC BY-SA 4.0", entry["licence_label"])
        self.assertTrue(entry["redistributable"])
        self.assertEqual("Jane Doe", entry["author"])
        self.assertEqual("Rongzhou", entry["uploader"])

    def test_non_redistributable_file_is_flagged(self):
        files = [{"title": "File:book.pdf", "name": "book.pdf", "size": 10,
                  "mime": "application/pdf", "sha1": "abc", "url": "", "item": "Q2"}]
        licences = {"File:book.pdf": {"item": "Q2", "licence": "Q2799", "licence_label": ""}}
        index = wmm.build_media_index(files, licences)
        self.assertFalse(index["File:book.pdf"]["redistributable"])
        self.assertEqual("Q2799", index["File:book.pdf"]["licence"])


class WriteIndexTest(unittest.TestCase):

    def test_media_index_is_written(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            wmm.write_media_index(root, {"X.png": {"path": "media/X.png"}})
            written = json.loads((root / "media" / "index.json").read_text())
            self.assertEqual("media/X.png", written["X.png"]["path"])

    def test_entity_index_is_written(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            we.write_index(root, {"Q42": {"label": "GraphQL"}})
            written = json.loads((root / "entities" / "index.json").read_text())
            self.assertEqual("GraphQL", written["Q42"]["label"])


class DefaultScopeTest(unittest.TestCase):

    def test_default_namespaces_are_not_gated(self):
        self.assertFalse(set(wm.DEFAULT_NAMESPACES) & wm.GATED_NAMESPACES)

    def test_gated_namespaces_are_still_refused(self):
        with self.assertRaises(wm.SyncError):
            wm.ensure_public_namespaces([2004], {2004: "RonzzInt"})

    def test_public_text_namespaces_are_mirrored(self):
        for namespace in (0, 6, 10, 12, 14, 2000, 2024):
            self.assertIn(namespace, wm.DEFAULT_NAMESPACES)


class SyncMediaTest(unittest.TestCase):
    """The media layer must survive a file the server refuses to serve."""

    class MediaApi:
        def __init__(self, failing: set[str]):
            self.failing = failing

        def all_files(self):
            return [
                {"title": "File:Ok.png", "name": "Ok.png", "item": "Q1",
                 "url": "https://example.org/Ok.png", "size": 3, "mime": "image/png",
                 "sha1": "aaa", "user": "u", "timestamp": "t"},
                {"title": "File:Secret.pdf", "name": "Secret.pdf", "item": "Q2",
                 "url": "https://example.org/Secret.pdf", "size": 9,
                 "mime": "application/pdf", "sha1": "bbb", "user": "u", "timestamp": "t"},
            ]

        def wb_entities(self, ids, props):
            return {
                eid: {"claims": {"P34": [{"mainsnak": {"datavalue": {"value": {"id": "Q320"}}}}]}}
                for eid in ids
            }

        def download(self, url):
            if "Secret" in url:
                raise wm.SyncError(f"HTTP 403 for {url}: Forbidden")
            return b"abc"

    def test_refused_file_is_skipped_not_fatal(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            state = {"media": {}}
            summary = wmm.sync_media(self.MediaApi({"Secret.pdf"}), root, state)
            self.assertEqual(["File:Ok.png"], summary["mirrored"])
            self.assertEqual(1, summary["restricted"])
            self.assertTrue((root / "media" / "Ok.png").is_file())
            self.assertFalse((root / "media" / "Secret.pdf").exists())

    def test_refused_file_is_recorded_in_the_index(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            wmm.sync_media(self.MediaApi({"Secret.pdf"}), root, {"media": {}})
            index = json.loads((root / "media" / "index.json").read_text())
            self.assertTrue(index["File:Ok.png"]["mirrored"])
            self.assertTrue(index["File:Secret.pdf"]["restricted"])
            self.assertFalse(index["File:Secret.pdf"]["mirrored"])

    def test_unchanged_file_stays_marked_mirrored(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            state = {"media": {}}
            api = self.MediaApi({"Secret.pdf"})
            wmm.sync_media(api, root, state)
            summary = wmm.sync_media(api, root, state)
            self.assertEqual([], summary["mirrored"])
            index = json.loads((root / "media" / "index.json").read_text())
            self.assertTrue(index["File:Ok.png"]["mirrored"])


if __name__ == "__main__":
    unittest.main()
