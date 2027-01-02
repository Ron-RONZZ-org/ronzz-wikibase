"""One-time bootstrap orchestrator for the fresh ronzz-wikibase instance.

Implements issue #6, D2: runs the D1 vocabulary manifests (properties,
classes, Pygments-derived language items) against a fresh Wikibase instance
via direct API calls, creates the dogfood entities, emits the
LocalSettings config fragment, and self-verifies.

Idempotent (skip-existing-label), --dry-run, resume-safe. Stdlib only.

Usage::

    python3 -m seed.seed_instance --user 'Rongzhou@seed' --password '***' --dry-run
    python3 -m seed.seed_instance --user 'Rongzhou@seed' --password '***'

License: GPL-2.0-or-later
"""

from __future__ import annotations

import argparse
import json
import re
import sys
from pathlib import Path
from typing import Any, Optional

# Make sibling modules importable from both `python3 -m seed.seed_instance`
# and `python3 seed/seed_instance.py`.
sys.path.insert(0, str(Path(__file__).resolve().parent))

import config_builder
import dogfood
import manifest_loader
import verify
import wikibase_api
from wikibase_api import WikibaseApi, WikibaseApiError

REPO_ROOT = Path(__file__).resolve().parent.parent
DEFAULT_MANIFESTS = REPO_ROOT / "extensions" / "LibreScienceTools" / "manifests"
DEFAULT_CONFIG_OUT = REPO_ROOT / "seed" / "generated" / "ronzz-wikibase.config.php"
DEFAULT_REPORT_OUT = REPO_ROOT / "seed" / "generated" / "seed-report.wiki"
DEFAULT_IDS_OUT = REPO_ROOT / "seed" / "generated" / "ids.json"

ANCHOR_LANGUAGE = "en"  # alignment anchor labels are written in English (matches D1)
CLASS_PAYLOAD_LABELS = {
    "quotation content": "content text",
    "code snippet": "code source",
    "mathematical expression": "LaTeX source",
}

SUMMARY_PREFIX = "Seed (issue #6, D2): "


class SeedOrchestrator:
    def __init__(self, args: argparse.Namespace) -> None:
        self.args = args
        self.api = WikibaseApi(args.api_url, args.user, args.password, args.timeout)
        self.properties: list[dict[str, Any]] = []
        self.classes: list[dict[str, Any]] = []
        self.languages: list[dict[str, Any]] = []
        self.preseed: list[dict[str, Any]] = []
        self.lang = args.lang or ""
        self.languages_available: list[str] = []
        # resolved id maps, keyed by en label / lexer / dogfood kind
        self.property_ids: dict[str, str] = {}
        self.class_ids: dict[str, str] = {}
        self.lexer_ids: dict[str, str] = {}
        self.dogfood_ids: dict[str, str] = {}
        self.preseed_ids: dict[str, str] = {}
        # License-class preseed items only (class_label == "software
        # license") — the `licenses` config map feeding the license combobox
        # must NOT include the OS/UI preseed items (a pre-existing bug: the
        # combobox offered Linux/Windows as license choices).
        self.license_ids: dict[str, str] = {}
        # Rights-basis preseed items (class_label == "rights basis").
        self.rights_basis_ids: dict[str, str] = {}

    # ------------------------------------------------------------ manifests

    def load_manifests(self) -> None:
        manifests = Path(self.args.manifests_dir)
        props_path = manifests / "properties.csv"
        classes_path = manifests / "classes.csv"
        langs_path = manifests / "languages.csv"
        if not props_path.exists():
            raise SystemExit(f"manifests dir has no properties.csv at {manifests}")

        self.properties = manifest_loader.load_properties(props_path)
        self.classes = manifest_loader.load_classes(classes_path)
        self.languages = manifest_loader.load_languages(langs_path) if langs_path.exists() else []
        preseed_path = manifests / "preseed.csv"
        self.preseed = manifest_loader.load_preseed(preseed_path) if preseed_path.exists() else []
        self.languages_available = manifest_loader.manifest_languages(props_path)
        self.lang = self.args.lang or self.languages_available[0]
        print(f"manifests: {len(self.properties)} properties, {len(self.classes)} classes, "
              f"{len(self.languages)} languages, {len(self.preseed)} preseed items "
              f"(primary language: {self.lang})")

    # ------------------------------------------------------------- helpers

    def primary(self, row: dict[str, Any]) -> str:
        return row["labels"][self.lang]

    def find(self, label: str, entity_type: str, language: str) -> Optional[str]:
        if self.args.dry_run:
            return None  # dry-run is fully offline: plan only
        # Exact-label match only. wbsearchentities fuzzy-ranks hits (e.g.
        # "source" can rank "source URL" / "code source" higher) and returns
        # `label` in the wiki's DISPLAY language (usually en) — the searched
        # language's term is in `match.text`. Compare against both.
        wanted = label.strip().lower()
        for hit in self.api.search_entities(label, entity_type, language):
            match_text = str(hit.get("match", {}).get("text", "")).strip().lower()
            hit_label = str(hit.get("label", "")).strip().lower()
            if match_text == wanted or hit_label == wanted:
                return hit.get("id")
        return None

    def existing_youtube_key(self, config_path: Path) -> str:
        """The youtubeApiKey of the previously emitted config ('' when the
        file is absent or has no key). The key is deploy-injected and never
        committed; carrying it forward makes re-emissions idempotent w.r.t.
        the secret (hit 2026-08-23 — a deploy without YOUTUBE_API_KEY
        exported silently emptied it)."""
        try:
            text = config_path.read_text(encoding="utf-8")
        except OSError:
            return ""
        m = re.search(r"'youtubeApiKey'\s*=>\s*'([^']*)'", text)
        return m.group(1) if m else ""

    def ensure_login(self) -> None:
        if self.args.dry_run:
            return
        try:
            self.api.login()
        except WikibaseApiError as exc:
            raise SystemExit(f"authentication required: {exc}") from exc

    # ------------------------------------------------------------- phases

    def run_phase(self, phase: str) -> None:
        if phase in self.args.only:
            getattr(self, f"phase_{phase}")()
        elif not self.args.only:
            getattr(self, f"phase_{phase}")()

    def phase_properties(self) -> None:
        print("— properties")
        equiv_id = None  # 'equivalent property', resolved lazily
        for row in self.properties:
            label = self.primary(row)
            existing = self.find(label, "property", self.lang)
            if existing:
                self.property_ids[row["labels"][ANCHOR_LANGUAGE]] = existing
                print(f"  skip {label} ({existing})")
                continue
            if self.args.dry_run:
                print(f"  [dry-run] create property {label} ({row['datatype']})")
                continue
            entity_id = self.api.create_property(
                row["labels"], row["descriptions"], row["datatype"], SUMMARY_PREFIX + "create property"
            )
            self.property_ids[row["labels"][ANCHOR_LANGUAGE]] = entity_id
            print(f"  created {label} ({entity_id})")

            if row["align_uri"] or row["align_wikidata"]:
                if equiv_id is None:
                    equiv_id = self.find("equivalent property", "property", ANCHOR_LANGUAGE)
                if equiv_id:
                    urls = [u for u in (row["align_uri"], row["align_wikidata"]) if u]
                    self.api.add_claims(
                        entity_id,
                        {equiv_id: [dogfood.url_claim(equiv_id, url) for url in urls]},
                        SUMMARY_PREFIX + "align property",
                    )

            if row["datatype"] == "external-id" and row.get("formatter_url"):
                self.set_formatter_url(entity_id, row["formatter_url"])

    def set_formatter_url(self, property_id: str, formatter_url: str) -> None:
        """Sets the `formatter URL` statement on an external-id property so
        RDF export emits dereferenceable URIs for its values (issue #7)."""
        formatter_id = self.find("formatter URL", "property", ANCHOR_LANGUAGE)
        if formatter_id is None:
            raise SystemExit(
                'Cannot set formatter URL: the "formatter URL" property is not seeded'
            )
        self.api.add_claims(
            property_id,
            {formatter_id: [dogfood.url_claim(formatter_id, formatter_url)]},
            SUMMARY_PREFIX + "set formatter URL",
        )

    def phase_classes(self) -> None:
        print("— classes")
        equiv_class_id = None
        for row in self.classes:
            label = self.primary(row)
            existing = self.find(label, "item", self.lang)
            if existing:
                self.class_ids[row["labels"][ANCHOR_LANGUAGE]] = existing
                print(f"  skip {label} ({existing})")
                continue
            if self.args.dry_run:
                print(f"  [dry-run] create class {label}")
                continue
            entity_id = self.api.create_item(
                row["labels"], row["descriptions"], SUMMARY_PREFIX + "create class"
            )
            self.class_ids[row["labels"][ANCHOR_LANGUAGE]] = entity_id
            print(f"  created {label} ({entity_id})")

            if row["align_uri"] or row["align_wikidata"]:
                if equiv_class_id is None:
                    equiv_class_id = self.find("equivalent class", "property", ANCHOR_LANGUAGE)
                if equiv_class_id:
                    urls = [u for u in (row["align_uri"], row["align_wikidata"]) if u]
                    self.api.add_claims(
                        entity_id,
                        {equiv_class_id: [dogfood.url_claim(equiv_class_id, url) for url in urls]},
                        SUMMARY_PREFIX + "align class",
                    )

    def phase_languages(self) -> None:
        print(f"— languages ({len(self.languages)})")
        instance_of_id = self.find("instance of", "property", ANCHOR_LANGUAGE)
        prog_lang_class = self.class_ids.get("programming language")
        equiv_class_id = self.find("equivalent class", "property", ANCHOR_LANGUAGE)
        if self.args.dry_run:
            for row in self.languages:
                print(f"  [dry-run] create language {row['labels'][ANCHOR_LANGUAGE]} ({row['lexer']})")
            return

        for row in self.languages:
            label = row["labels"][ANCHOR_LANGUAGE]
            existing = self.find(label, "item", ANCHOR_LANGUAGE)
            if existing:
                self.lexer_ids[row["lexer"]] = existing
                print(f"  skip {label} ({existing})")
                continue
            entity_id = self.api.create_item(
                row["labels"], row["descriptions"], SUMMARY_PREFIX + "create language item"
            )
            self.lexer_ids[row["lexer"]] = entity_id
            print(f"  created {label} ({entity_id})")

            claims: dict[str, list[dict[str, Any]]] = {}
            if instance_of_id and prog_lang_class:
                claims[instance_of_id] = [dogfood.entity_claim(instance_of_id, prog_lang_class)]
            if equiv_class_id and row["wikidata_qid"]:
                claims.setdefault(equiv_class_id, []).append(
                    dogfood.url_claim(equiv_class_id, f"https://www.wikidata.org/wiki/{row['wikidata_qid']}")
                )
            if claims:
                self.api.add_claims(entity_id, claims, SUMMARY_PREFIX + "classify language item")

    def phase_preseed(self) -> None:
        """Creates the preseed items (common operating systems, FOSS
        licenses, user interfaces) that Special:AddSoftware's entity
        comboboxes reference — each classified `instance of` its manifest
        class (operating system / software license / user interface).
        Software-license rows flagged `foss` are ALSO classified `instance
        of` the free software license class: that class is what
        Special:AddSoftware reads to decide the FOSS: vs Software: classic
        page. Software-license rows flagged `open` are ALSO classified
        `instance of` the open licence class: that class is what the
        LLM-context gate reads to tell whether a licence item is an open
        licence (reuse of the work granted). Software-license rows flagged
        `attribution` get the `need attribution` string marker claim (value
        "yes") — the attribution requirement the viewer's attribution card
        reads. Idempotent: exact-en-label
        skip, same contract as every phase; the extra class claims are
        added to EXISTING items too (add_claims skips claims already
        present, so re-running converges).
        """
        print(f"— preseed items ({len(self.preseed)})")
        instance_of_id = self.find("instance of", "property", ANCHOR_LANGUAGE)
        foss_license_class_id = self.class_ids.get("free software license")
        open_license_class_id = self.class_ids.get("open licence")
        need_attribution_id = self.find("need attribution", "property", ANCHOR_LANGUAGE)
        if self.args.dry_run:
            for row in self.preseed:
                extras = []
                if row["foss"] and row["class_label"] == "software license":
                    extras.append("free software license")
                if row["open"] and row["class_label"] == "software license":
                    extras.append("open licence")
                if row.get("attribution") and row["class_label"] == "software license":
                    extras.append("need attribution")
                extra = "".join(f" + {name}" for name in extras)
                print(f"  [dry-run] create {row['labels'][ANCHOR_LANGUAGE]} "
                      f"(instance of {row['class_label']}{extra})")
            return

        for row in self.preseed:
            label = row["labels"][ANCHOR_LANGUAGE]
            existing = self.find(label, "item", ANCHOR_LANGUAGE)
            is_foss_license = bool(row["foss"]) and row["class_label"] == "software license"
            is_open_license = bool(row["open"]) and row["class_label"] == "software license"
            is_attribution_license = (
                bool(row.get("attribution")) and row["class_label"] == "software license"
            )
            if existing:
                self.preseed_ids[label] = existing
                if row["class_label"] == "software license":
                    self.license_ids[label] = existing
                if row["class_label"] == "rights basis":
                    self.rights_basis_ids[label] = existing
                # Re-classify a licence created before the class existed
                # (idempotent — add_claims skips existing claims).
                if is_foss_license and instance_of_id and foss_license_class_id:
                    self.api.add_claims(
                        existing,
                        {instance_of_id: [dogfood.entity_claim(instance_of_id, foss_license_class_id)]},
                        SUMMARY_PREFIX + "classify preseed item (free software license)",
                    )
                if is_open_license and instance_of_id and open_license_class_id:
                    self.api.add_claims(
                        existing,
                        {instance_of_id: [dogfood.entity_claim(instance_of_id, open_license_class_id)]},
                        SUMMARY_PREFIX + "classify preseed item (open licence)",
                    )
                if is_attribution_license and need_attribution_id:
                    self.api.add_claims(
                        existing,
                        {need_attribution_id: [dogfood.string_claim(need_attribution_id, "yes")]},
                        SUMMARY_PREFIX + "classify preseed item (need attribution)",
                    )
                print(f"  skip {label} ({existing})")
                continue
            if self.args.dry_run:
                print(f"  [dry-run] create {label}")
                continue
            entity_id = self.api.create_item(
                row["labels"], row["descriptions"], SUMMARY_PREFIX + "create preseed item"
            )
            self.preseed_ids[label] = entity_id
            if row["class_label"] == "software license":
                self.license_ids[label] = entity_id
            if row["class_label"] == "rights basis":
                self.rights_basis_ids[label] = entity_id
            print(f"  created {label} ({entity_id})")

            class_id = self.class_ids.get(row["class_label"])
            claims: dict[str, list[dict[str, Any]]] = {}
            if instance_of_id and class_id:
                claims[instance_of_id] = [dogfood.entity_claim(instance_of_id, class_id)]
            if is_foss_license and instance_of_id and foss_license_class_id:
                claims.setdefault(instance_of_id, []).append(
                    dogfood.entity_claim(instance_of_id, foss_license_class_id)
                )
            if is_open_license and instance_of_id and open_license_class_id:
                claims.setdefault(instance_of_id, []).append(
                    dogfood.entity_claim(instance_of_id, open_license_class_id)
                )
            if is_attribution_license and need_attribution_id:
                claims.setdefault(need_attribution_id, []).append(
                    dogfood.string_claim(need_attribution_id, "yes")
                )
            if claims:
                self.api.add_claims(
                    entity_id,
                    claims,
                    SUMMARY_PREFIX + "classify preseed item",
                )

    def phase_dogfood(self) -> None:
        print("— dogfood entities")
        if self.args.dry_run:
            for kind in ("person", "book", "website", "quotation", "code", "math"):
                print(f"  [dry-run] create {kind}")
            return

        person_id, _ = self.dogfood_item(dogfood.PERSON_LABELS, dogfood.PERSON_DESCRIPTIONS, "person")
        book_id, book_created = self.dogfood_item(dogfood.BOOK_LABELS, dogfood.BOOK_DESCRIPTIONS, "book")

        instance_of_id = self.find("instance of", "property", ANCHOR_LANGUAGE)
        attributed_to_id = self.find("attributed to", "property", ANCHOR_LANGUAGE)
        source_id = self.find("source", "property", ANCHOR_LANGUAGE)
        date_id = self.find("date", "property", ANCHOR_LANGUAGE)
        content_text_id = self.find("content text", "property", ANCHOR_LANGUAGE)
        translation_id = self.find("translation", "property", ANCHOR_LANGUAGE)
        code_source_id = self.find("code source", "property", ANCHOR_LANGUAGE)
        latex_id = self.find("LaTeX source", "property", ANCHOR_LANGUAGE)
        prog_lang_id = self.find("programming language", "property", ANCHOR_LANGUAGE)
        python_id = self.lexer_ids.get("python")
        quote_class = self.class_ids.get("quotation content")
        code_class = self.class_ids.get("code snippet")
        math_class = self.class_ids.get("mathematical expression")

        # Issue #24 (cite-by-QID): the dogfood book is a real source-class
        # item — instance-of book + harvested citation metadata — so the
        # self-cite path (a source item cited directly) has data to render
        # and the E2E can guard it (DOI/ISBN present). add_claims is
        # idempotent (skips existing), so this converges on re-runs even
        # when the book pre-exists (e.g. production, created Aug 17 2026).
        book_claims = {}
        book_class = self.class_ids.get("book")
        if instance_of_id and book_class:
            book_claims[instance_of_id] = [dogfood.entity_claim(instance_of_id, book_class)]
        # Publisher (issue #35): entity-only. The dogfood book's publisher is
        # an ITEM (find-or-create by label, classified organization), written
        # as an entity claim on the entity-typed publisher property — the
        # legacy string publisher property (P23) is no longer written, so a
        # re-seed must not resurrect a string claim.
        publisher_entity_id = self.find("publisher (entity)", "property", ANCHOR_LANGUAGE)
        if publisher_entity_id:
            publisher_label = "R. & J. E. Taylor"
            publisher_item, _ = self.dogfood_item(
                {ANCHOR_LANGUAGE: publisher_label, "fr": publisher_label},
                {ANCHOR_LANGUAGE: "the publisher of the dogfood book"},
                "book_publisher",
            )
            org_class = self.class_ids.get("organization")
            if org_class:
                self.api.add_claims(
                    publisher_item,
                    {instance_of_id: [dogfood.entity_claim(instance_of_id, org_class)]},
                    SUMMARY_PREFIX + "classify dogfood publisher",
                )
            book_claims.setdefault(publisher_entity_id, []).append(
                dogfood.entity_claim(publisher_entity_id, publisher_item)
            )
        doi_id = self.find("DOI", "property", ANCHOR_LANGUAGE)
        isbn_id = self.find("ISBN-13", "property", ANCHOR_LANGUAGE)
        if doi_id:
            book_claims.setdefault(doi_id, []).append(dogfood.string_claim(doi_id, "10.1000/notes"))
        if isbn_id:
            book_claims.setdefault(isbn_id, []).append(dogfood.string_claim(isbn_id, "978-1-2345-6789-0"))
        # Year + author (Ada Lovelace, 1843): the dogfood book doubles as the
        # parent for bookExcerpt inference tests (Special:AddSource copies the
        # parent's date/attributed-to onto the excerpt when left blank) — and
        # matches what AddSource-created books now carry (year + required
        # author entity, per the persistence fixes).
        if attributed_to_id:
            book_claims.setdefault(attributed_to_id, []).append(
                dogfood.entity_claim(attributed_to_id, person_id)
            )
        if date_id:
            book_claims.setdefault(date_id, []).append(dogfood.time_claim(date_id, "+1843-01-01T00:00:00Z", 9))
        if book_claims:
            self.api.add_claims(book_id, book_claims, SUMMARY_PREFIX + "populate book")

        # The dogfood person doubles as an author (book/quotation/code) —
        # classify it as instance-of person so the AddSource author
        # validation accepts it when bookExcerpt inference copies it from
        # the parent book.
        person_claims = {}
        person_class = self.class_ids.get("person")
        if instance_of_id and person_class:
            person_claims[instance_of_id] = [dogfood.entity_claim(instance_of_id, person_class)]
        if person_claims:
            self.api.add_claims(person_id, person_claims, SUMMARY_PREFIX + "populate person")

        claims = {}
        if instance_of_id and quote_class:
            claims[instance_of_id] = [dogfood.entity_claim(instance_of_id, quote_class)]
        if content_text_id:
            # The original (creation) text is a `content text` claim; the
            # other languages are `translation` claims (the AddQuotation
            # "Add translation" model).
            original_lang = dogfood.QUOTATION_ORIGINAL_LANGUAGE
            claims[content_text_id] = [
                dogfood.monolingual_claim(
                    content_text_id, dogfood.QUOTATION_TEXT[original_lang], original_lang
                )
            ]
            if translation_id:
                claims[translation_id] = [
                    dogfood.monolingual_claim(translation_id, text, lang)
                    for lang, text in dogfood.QUOTATION_TEXT.items()
                    if lang != original_lang
                ]
        if attributed_to_id:
            claims.setdefault(attributed_to_id, []).append(
                dogfood.entity_claim(attributed_to_id, person_id)
            )
        if source_id:
            claims.setdefault(source_id, []).append(dogfood.entity_claim(source_id, book_id))
        if date_id:
            claims.setdefault(date_id, []).append(dogfood.time_claim(date_id, "+1843-01-01T00:00:00Z", 9))
        quote_id, quote_created = self.dogfood_item(
            dogfood.QUOTATION_LABELS, dogfood.QUOTATION_DESCRIPTIONS, "quotation"
        )
        if quote_created and claims:
            self.api.add_claims(quote_id, claims, SUMMARY_PREFIX + "populate quotation")

        code_claims = {}
        if instance_of_id and code_class:
            code_claims[instance_of_id] = [dogfood.entity_claim(instance_of_id, code_class)]
        if code_source_id:
            code_claims.setdefault(code_source_id, []).append(
                dogfood.url_claim(code_source_id, dogfood.CODE_TEXT)
            )
        if prog_lang_id and python_id:
            code_claims.setdefault(prog_lang_id, []).append(dogfood.entity_claim(prog_lang_id, python_id))
        if attributed_to_id:
            code_claims.setdefault(attributed_to_id, []).append(dogfood.entity_claim(attributed_to_id, person_id))
        code_id, code_created = self.dogfood_item(
            dogfood.CODE_LABELS, dogfood.CODE_DESCRIPTIONS, "code"
        )
        if code_created and code_claims:
            self.api.add_claims(code_id, code_claims, SUMMARY_PREFIX + "populate code snippet")

        math_claims = {}
        if instance_of_id and math_class:
            math_claims[instance_of_id] = [dogfood.entity_claim(instance_of_id, math_class)]
        if latex_id:
            math_claims.setdefault(latex_id, []).append(
                dogfood.url_claim(latex_id, dogfood.MATH_LATEX)
            )
        if attributed_to_id:
            math_claims.setdefault(attributed_to_id, []).append(dogfood.entity_claim(attributed_to_id, person_id))
        math_id, math_created = self.dogfood_item(
            dogfood.MATH_LABELS, dogfood.MATH_DESCRIPTIONS, "math"
        )
        if math_created and math_claims:
            self.api.add_claims(math_id, math_claims, SUMMARY_PREFIX + "populate math item")

        # Website host-match fixture (webpage→website parent inference): the
        # E2E's host-match branches need a website-class item whose URL
        # statement host-matches the test root (example.org) ON THE CI STACK
        # — the fresh-stack WDQS updater is unreliable (root AGENTS.md quirk),
        # so CI populates WDQS via the TTL preload of the seeded entities.
        # On production the exact-label skip reuses Q562 (already
        # instance-of website + URL https://example.org), so no duplicate.
        website_claims = {}
        website_class = self.class_ids.get("website")
        url_property_id = self.find("URL", "property", ANCHOR_LANGUAGE)
        if instance_of_id and website_class:
            website_claims[instance_of_id] = [dogfood.entity_claim(instance_of_id, website_class)]
        if url_property_id:
            website_claims.setdefault(url_property_id, []).append(
                dogfood.url_claim(url_property_id, "https://example.org")
            )
        website_id, website_created = self.dogfood_item(
            dogfood.WEBSITE_LABELS, dogfood.WEBSITE_DESCRIPTIONS, "website"
        )
        if website_created and website_claims:
            self.api.add_claims(website_id, website_claims, SUMMARY_PREFIX + "populate website")

    def dogfood_item(self, labels: dict[str, str], descriptions: dict[str, str], kind: str) -> tuple[str, bool]:
        """Create-or-skip a dogfood entity by its English label (idempotent
        like every other seed phase). Returns (entity id, created)."""
        existing = self.find(labels[ANCHOR_LANGUAGE], "item", ANCHOR_LANGUAGE)
        if existing:
            self.dogfood_ids[kind] = existing
            print(f"  skip {kind} ({existing})")
            return existing, False
        entity_id = self.api.create_item(labels, descriptions, SUMMARY_PREFIX + f"create {kind}")
        self.dogfood_ids[kind] = entity_id
        print(f"  created {kind} ({entity_id})")
        return entity_id, True

    def phase_config(self) -> None:
        print("— config emission")
        if self.args.dry_run:
            print("  [dry-run] would write config fragment + report + ids.json")
            return
        wikidata_class_qids = {
            row["labels"][ANCHOR_LANGUAGE]: url.rstrip("/").rsplit("/", 1)[-1]
            for row in self.classes
            if (url := row.get("align_wikidata")) and url.rstrip("/").rsplit("/", 1)[-1].startswith("Q")
        }
        # The YouTube key must survive re-emissions (hit 2026-08-23: a deploy
        # without YOUTUBE_API_KEY exported silently emptied it). Carry the
        # previous config's key forward; build_config only overrides it when
        # the env var is explicitly exported.
        previous_key = self.existing_youtube_key(Path(self.args.config_out))
        snippet = config_builder.build_config(
            self.property_ids,
            self.class_ids,
            self.lexer_ids,
            self.languages_available,
            wikidata_class_qids,
            previous_youtube_api_key=previous_key,
            preseed_ids=self.preseed_ids,
            license_ids=self.license_ids,
            rights_basis_ids=self.rights_basis_ids,
            sparql_url=getattr(self.args, "config_sparql_url", None)
            or getattr(self.args, "sparql_url", None),
        )
        report = config_builder.build_report(
            self.property_ids, self.class_ids, self.lexer_ids, self.dogfood_ids, self.languages_available
        )

        config_out = Path(self.args.config_out)
        config_out.parent.mkdir(parents=True, exist_ok=True)
        config_out.write_text(snippet, encoding="utf-8")
        print(f"  wrote {config_out}")
        if "youtubeApiKey" in snippet and "'youtubeApiKey' => ''" in snippet:
            print(
                "  ⚠️ WARNING: the emitted config has an EMPTY youtubeApiKey — the "
                "YouTube provider is disabled. Export YOUTUBE_API_KEY to set/rotate "
                "the key, or check the previous config if it was lost."
            )

        report_out = Path(self.args.report_out)
        report_out.parent.mkdir(parents=True, exist_ok=True)
        report_out.write_text(report, encoding="utf-8")
        print(f"  wrote {report_out}")

        ids_out = Path(self.args.ids_out)
        ids_out.parent.mkdir(parents=True, exist_ok=True)
        ids_out.write_text(
            json.dumps(
                {
                    "properties": self.property_ids,
                    "classes": self.class_ids,
                    "languages": self.lexer_ids,
                    "dogfood": self.dogfood_ids,
                    "preseed": self.preseed_ids,
                },
                indent=2,
                sort_keys=True,
            )
            + "\n",
            encoding="utf-8",
        )
        print(f"  wrote {ids_out}")

        if self.args.publish_report:
            page = self.args.publish_report
            self.api.edit_page(page, report, SUMMARY_PREFIX + "publish seed report")
            print(f"  published {page}")

    def phase_verify(self) -> None:
        if self.args.dry_run:
            return
        quote_id = self.dogfood_ids.get("quotation")
        quotation_class = self.class_ids.get("quotation content")
        instance_of = self.property_ids.get("instance of")
        if not (quote_id and quotation_class and instance_of):
            print("self-verification skipped: dogfood/vocabulary missing (run earlier phases)")
            return
        ok = verify.self_verify(
            self.args.api_url,
            self.args.base_url,
            self.args.sparql_url,
            quote_id,
            quotation_class,
            instance_of,
            self.args.timeout,
            book_id=self.dogfood_ids.get("book"),
        )
        if not ok:
            raise SystemExit("self-verification failed")

    # ----------------------------------------------------------------- main

    def run(self) -> int:
        self.load_manifests()
        self.ensure_login()
        self.run_phase("properties")
        self.run_phase("classes")
        self.run_phase("languages")
        self.run_phase("preseed")
        self.run_phase("dogfood")
        self.run_phase("config")
        self.run_phase("verify")
        return 0


def parse_args(argv: Optional[list[str]] = None) -> argparse.Namespace:
    parser = argparse.ArgumentParser(
        description="One-time bootstrap of the fresh ronzz-wikibase instance (issue #6, D2)."
    )
    parser.add_argument("--api-url", default="https://librescience.org/api.php")
    parser.add_argument("--base-url", default="https://librescience.org")
    parser.add_argument("--sparql-url", default="https://librescience.org/sparql")
    parser.add_argument(
        "--config-sparql-url",
        default=None,
        help="WDQS endpoint written into the emitted config map (what the wiki "
        "process queries at runtime). Defaults to --sparql-url; the dev/CI stack "
        "passes the container-internal http://wdqs:9999/... URL.",
    )
    parser.add_argument("--user", default=None, help="wiki user or 'User@botname'")
    parser.add_argument("--password", default=None)
    parser.add_argument("--manifests-dir", type=Path, default=DEFAULT_MANIFESTS)
    parser.add_argument("--lang", default=None, help="primary language (default: first manifest language)")
    parser.add_argument(
        "--only",
        default="",
        help="comma-separated phases: properties,classes,languages,preseed,dogfood,config,verify",
    )
    parser.add_argument("--dry-run", action="store_true", help="plan only, no writes")
    parser.add_argument("--config-out", type=Path, default=DEFAULT_CONFIG_OUT)
    parser.add_argument("--report-out", type=Path, default=DEFAULT_REPORT_OUT)
    parser.add_argument("--ids-out", type=Path, default=DEFAULT_IDS_OUT, help="machine-readable id map (JSON)")
    parser.add_argument("--publish-report", default="", help="MediaWiki page to publish the report to")
    parser.add_argument("--timeout", type=int, default=60)
    args = parser.parse_args(argv)
    args.only = [p.strip() for p in args.only.split(",") if p.strip()]
    return args


def main(argv: Optional[list[str]] = None) -> int:
    return SeedOrchestrator(parse_args(argv)).run()


if __name__ == "__main__":
    sys.exit(main())
