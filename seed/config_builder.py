"""Builds the emitted LocalSettings fragment and the generated seed report.

The config fragment is the D3/D4 contract: instance-specific entity ids keyed
by *label-derived* keys, never hardcoded in extension code. The seed resolves
labels to ids via the API and emits this file for inclusion from
LocalSettings.php.

License: GPL-2.0-or-later
"""

from __future__ import annotations

import os

from typing import Any

# Property label (en) -> short kind used in the config map.
PROPERTY_KINDS = {
    "content text": ("payloadProperties", "quotation"),
    "code source": ("payloadProperties", "code"),
    "LaTeX source": ("payloadProperties", "math"),
    "programming language": ("programmingLanguage", None),
    "attributed to": ("provenance", "attributedTo"),
    "source URL": ("provenance", "sourceUrl"),
    "source": ("provenance", "source"),
    "date": ("provenance", "date"),
    # Content-subject properties: the generalized 'topic' (formerly
    # 'describes' — same property id; math expressions and animations both
    # use it) and code 'implementation of'; both align to Wikidata main
    # subject (P921).
    "topic": ("describes", None),
    "implementation of": ("implementationOf", None),
    # Math accompanying note (rich wikitext rendered below the expression).
    "note": ("note", None),
    # Math pre-content note (rich wikitext rendered above the expression).
    "pre-content note": ("preNote", None),
    # The free-wikitext content marker (a string "yes", like the
    # `international` marker): the math content is parsed as wikitext (e.g. a
    # case-wise formula table) instead of LaTeX.
    "content is wikitext": ("contentIsWikitext", None),
    # Quotation translations (one monolingual claim per target language) —
    # the "Add translation" field on Special:AddQuotation.
    "translation": ("translation", None),
}

# Issue #7: authority ExternalId properties (Special pages write these).
EXTERNAL_ID_KINDS = {
    "Wikidata ID": "wikidata",
    "ORCID": "orcid",
    "VIAF ID": "viaf",
    "ISNI": "isni",
    "DOI": "doi",
    "ISBN-13": "isbn",
    "OpenAlex Work ID": "openalex",
    "PubMed ID": "pubmed",
    # Person OpenAlex author id (P5092-aligned) — Special:AddPerson field.
    "OpenAlex author ID": "openalexAuthor",
}

# Issue #7: citation-metadata properties (full harvest).
CITATION_METADATA_KINDS = {
    "given name": "givenName",
    "family name": "familyName",
    "published in": "publishedIn",
    # Publisher is entity-only on the instance (issue #35): the config key
    # resolves the item-typed "publisher (entity)" property, not the legacy
    # string "publisher" (P23), which the forms no longer write.
    "publisher (entity)": "publisher",
    # Journal is entity-only too (follow-up): the item-typed "journal
    # (entity)" property (P1433-aligned) replaces the string "published in"
    # for scholarly articles.
    "journal (entity)": "journal",
    "page(s)": "pages",
    "volume": "volume",
    "issue": "issue",
}

# Issue #7 (follow-up): person lifecycle properties (Special:AddPerson
# statements — birth/death dates and places, portrait image + license).
# The official-website key reuses the shared P856-aligned URL property
# (same property id as the FOSS/software vocabulary — one property, three
# entity kinds).
PERSON_PROPERTY_KINDS = {
    "date of birth": "dateOfBirth",
    "place of birth": "placeOfBirth",
    "date of death": "dateOfDeath",
    "place of death": "placeOfDeath",
    # OSM places (osm-places feature): the form writes the EXTERNAL-ID
    # properties (node/way/relation ids picked from the Nominatim search
    # combobox); the item-typed properties above stay in the vocabulary
    # (aligned to P19/P20) but are no longer written by the forms.
    "place of birth (OSM)": "placeOfBirthOsm",
    "place of death (OSM)": "placeOfDeathOsm",
    # Human-readable display labels of the OSM places (the Person: infobox
    # row label; captured at creation/update from the Nominatim suggestion
    # or the harvest auto-match, backfilled for older items).
    "place of birth (label)": "placeOfBirthLabel",
    "place of death (label)": "placeOfDeathLabel",
    "official website": "officialWebsite",
    # Affiliation (P1416-aligned): the collectives/organizations a person is
    # linked to. Multi-value (one statement per item).
    "affiliated with": "affiliatedWith",
    # Portrait facts: the P18-aligned image (url) + the shared P275 license.
    "image": "image",
    "license": "license",
    # Image attribution (upload enhancements): free-text author + license
    # notes on the portrait/logo, stored as item statements (P2093-aligned
    # author name string + unaligned license info).
    "author name": "imageAuthor",
    "additional license information": "imageLicenseInfo",
}

# Event vocabulary (history pages): the OpenStreetMap location pair read by
# `{{#osm-place:location}}`. The other event properties (participant, point
# in time, start/end, deaths, casualties) are rendered with
# `{{#statements:<label>}}` and need no config key.
EVENT_PROPERTY_KINDS = {
    "location (OSM)": "locationOsm",
    "location (label)": "locationLabel",
}

# Issue follow-up: fictional-character class (Special:AddFictionalCharacter).
FICTIONAL_CHARACTER_CLASS_KINDS = {
    "fictional character": "fictionalCharacter",
}

# Issue follow-up: fictional-character properties (Special:AddFictionalCharacter
# statements): the multi-value `present in work` ("appears in") link.
FICTIONAL_CHARACTER_PROPERTY_KINDS = {
    "present in work": "appearsIn",
}

# Issue follow-up: collective properties (Special:AddCollective statements):
# the optional `parent organization` link (P749-aligned), the shared
# official-website URL property (P856-aligned — same property as the
# person/FOSS vocabularies) + the logo facts (the shared P18-aligned image +
# the shared P275 license).
COLLECTIVE_PROPERTY_KINDS = {
    "parent organization": "parentOrganization",
    # Group-of-humans membership (P527-aligned): one item per member.
    "has member": "hasMember",
    "official website": "officialWebsite",
    "image": "image",
    "license": "license",
    # Image attribution (upload enhancements): shared with the person/software
    # image facts (same property ids).
    "author name": "imageAuthor",
    "additional license information": "imageLicenseInfo",
}

CLASS_KINDS = {
    "quotation content": "quotation",
    "code snippet": "code",
    "mathematical expression": "math",
}

# Issue #7: agent classes (AddPerson / AddCollective).
AGENT_CLASS_KINDS = {
    "person": "person",
    # Non-human, non-fictional agentic personalities (AI models, bots) —
    # the Special:AddAgent / Agent: namespace class. Unaligned on purpose:
    # a Wikidata "agent" class would infer over-broadly during harvesting.
    "agent": "agent",
    "organization": "organization",
    "group of humans": "groupOfHumans",
    # Common collective classes (AddCollective class picker + harvest
    # inference; authors of works may also be classified under these).
    "private company": "privateCompany",
    "public company": "publicCompany",
    "non-profit organization": "nonProfitOrganization",
    "governmental agency": "governmentalAgency",
    "intergovernmental organization": "intergovernmentalOrganization",
    "music band": "musicBand",
    "educational institution": "educationalInstitution",
    "research institute": "researchInstitute",
    "political party": "politicalParty",
    "trade union": "tradeUnion",
    "religious organization": "religiousOrganization",
    "sports team": "sportsTeam",
}

# Issue #7: source/work classes (AddSource).
# Curated-dataset vocabulary (issue #7): the dataset/table class + the
# provenance/status properties, and the preseeded review-status/method items.
DATASET_CLASS_KINDS = {
    "data table": "dataTable",
}
DATASET_PROPERTY_KINDS = {
    "has data table": "hasDataTable",
    "extracted from": "extractedFrom",
    "table number": "tableNumber",
    "table id": "tableId",
    "dataset id": "datasetId",
    "review status": "reviewStatus",
    "extraction method": "extractionMethod",
    "page(s)": "page",
}
DATASET_REVIEW_LABELS = ["unreviewed", "checked", "verified"]
DATASET_METHOD_LABELS = ["text-layer", "ocr", "vision", "manual"]

SOURCE_CLASS_KINDS = {
    "book": "book",
    "scholarly article": "scholarlyArticle",
    "website": "website",
    "song": "song",
    "film": "film",
    "video": "video",
    "YouTube channel": "youtubeChannel",
    "YouTube video": "youtubeVideo",
    "web page": "webpage",
    "book excerpt": "bookExcerpt",
    # Zotero/CSL-aligned set: newspaper/magazine articles, conference papers,
    # reports and official documents, theses, legal texts (case / legislation
    # / bill / treaty), interviews, maps, presentations and datasets.
    "newspaper article": "newspaperArticle",
    "magazine article": "magazineArticle",
    "conference paper": "conferencePaper",
    "report": "report",
    "document": "document",
    "thesis": "thesis",
    "manuscript": "manuscript",
    "patent": "patent",
    "legal case": "legalCase",
    "legislation": "legislation",
    "bill": "bill",
    "treaty": "treaty",
    "interview": "interview",
    "map": "map",
    "presentation": "presentation",
    "dataset": "dataset",
    # A written record of spoken/audiovisual content (metadata-only source;
    # the transcript itself is linked via the access URL/file).
    "transcript": "transcript",
    # Catch-all (historical texts, inscriptions, …).
    "text": "text",
    # A particular clause/provision of a legislation (child of legislation).
    "legal provision": "law",
}

# Extra Wikidata classes accepted when filtering the Wikidata work search on
# an AddSource class (the class's own align.wikidata QID is always included;
# these widen it to the semantically appropriate family). `book` also accepts
# literary works (novels/textbooks are `instance of novel`, not subclasses of
# book). Deliberately NOT Q47461344 "written work": its Wikidata hierarchy
# swallows video games (Q7889 is a subclass), which would leak game items
# into a book search.
SOURCE_CLASS_SEARCH_EXTRA = {
    "book": [ "Q7725634" ],
}

# Issue #7: source-class parent/child relations (child kind => parent kind).
# Child-class creation requires an existing parent-class item, picked on the
# form and linked via the `part of` statement.
SOURCE_PARENT_KINDS = {
    "book excerpt": ("bookExcerpt", "book"),
    "YouTube video": ("youtubeVideo", "youtubeChannel"),
    "web page": ("webpage", "website"),
    # A legal provision belongs to its legislation.
    "legal provision": ("law", "legislation"),
}

# Issue #7: source-class specific properties (Special:AddSource statements).
SOURCE_PROPERTY_KINDS = {
    "part of": "partOf",
    "duration": "duration",
    "URL": "url",
    "YouTube channel ID": "youtubeChannelId",
    "YouTube video ID": "youtubeVideoId",
    "chapters": "chapters",
    # A long source's multiline table of contents (Source: page + raw text).
    "table of contents": "tableOfContents",
    # Issue #35: access field — the license property is shared with the FOSS
    # vocabulary (same property id, new config key), access URL + file are new.
    "license": "license",
    "access URL": "accessUrl",
    "file": "file",
    # Per-access metadata (browser multi-access editor): the public/login
    # status and the archived-text subpage title, stored as qualifiers on
    # the access URL/file statement.
    "access status": "accessStatus",
    "archived text": "archivedText",
    # Access files as semantic entities: the source → access-file item link.
    # The item carries `file` (File: URL) + `license`; the statement carries
    # the public/login status and the language qualifiers.
    "has access file": "hasAccessFile",
    # The extracted-text File item linked as a qualifier on the access-file
    # statement (Apache Tika markdown extraction).
    "extracted text": "extractedText",
    # Zotero-aligned batch: legal/official-document facts. Territorial
    # jurisdiction mirrors the OSM place-of-birth pattern (external-id +
    # parallel human-readable label).
    "court": "court",
    "territorial jurisdiction (OSM)": "territorialJurisdictionOsm",
    "territorial jurisdiction (label)": "territorialJurisdictionLabel",
    "case number": "caseNumber",
    "patent number": "patentNumber",
    "report number": "reportNumber",
    "legislation number": "legislationNumber",
    # The official identifier of ANY legal text or decision (LEGITEXT, JURITEXT,
    # CONSTEXT, CELEX, ECLI) — what Special:Law/<law_key> resolves from.
    "legal identifier": "legalIdentifier",
    # International legal texts: a boolean marker replacing territorial
    # jurisdiction.
    "international": "international",
    # The language of the source (a BCP-47 code): written as a string
    # statement and also used as the item label/description term language.
    "language": "language",
    # A legal provision's identifier within its legislation (article/section).
    "reference code": "referenceCode",
    # The abstract of the work: one monolingualtext claim per language
    # (the statement is the storage; the Source: page section renders it).
    "abstract": "abstract",
    # The provider a fetched abstract was taken from (a qualifier on the
    # abstract statement).
    "content source": "contentSource",
    # The editors of a collective work / book chapter (one item statement per
    # editor, P98-aligned).
    "editor(s)": "editors",
}

# Issue #26: FOSS software properties (Special:AddSoftware statements).
# Agent: items (Special:AddAgent): the developer/organisation behind the
# agent, its official website and its image. All three reuse existing
# property rows (no new vocabulary).
AGENT_PROPERTY_KINDS = {
    "developer": "developer",
    "official website": "officialWebsite",
    "image": "image",
}

FOSS_PROPERTY_KINDS = {
    "developer": "developer",
    "license": "license",
    "operating system": "operatingSystem",
    "official website": "officialWebsite",
    "source code repository": "sourceRepository",
    "software version": "softwareVersion",
    "has use": "hasUse",
    "replaces": "replaces",
    "user interface": "userInterface",
    "documentation URL": "documentationUrl",
    "image": "image",
    # Image attribution (upload enhancements): shared with the person
    # portrait vocabulary (same property ids).
    "author name": "imageAuthor",
    "additional license information": "imageLicenseInfo",
}

# Issue #26: FOSS software class (Special:AddSoftware class picker).
FOSS_CLASS_KINDS = {
    "free and open-source software": "foss",
}

# FOSS:/Software: split: the class for NON-FOSS software items — the item's
# class follows its page kind (FOSS: page ↔ free and open-source software,
# Software: page ↔ software), never the reverse.
SOFTWARE_CLASS_KINDS = {
    "software": "software",
}

# FOSS/Software classic-page split: the class that marks a LICENSE as
# free/open-source. Special:AddSoftware reads the chosen license item's
# `instance of` statements against this class to default the page kind
# (FOSS: page vs Software: page).
FOSS_LICENSE_CLASS_KINDS = {
    "free software license": "fossLicense",
}

# Upload enhancements: the image class + image-fact properties for the
# item-per-upload created by Special:Upload (every uploaded file gets a
# sitelinked image item carrying these statements — same semantic model as
# the Add* portrait/logo facts).
IMAGE_CLASS_KINDS = {
    "image": "image",
}

# Animations: the class of an Animation: page's item (the entity carries the
# authorship/licence/topic facts and is sitelinked to the page).
ANIMATION_CLASS_KINDS = {
    "animation": "animation",
}

# GeoGebra: the class of a GeoGebra: page's item (raw command construction;
# the entity carries the shared authorship/licence/topic facts).
GEOGEBRA_CLASS_KINDS = {
    "GeoGebra worksheet": "geogebraWorksheet",
}

# Access files (PDF/EPUB/HTML/…) uploaded through the AddSource access
# editor are itemized like uploads: a sitelinked `access file` item carries
# the File: URL + license, and the source links via `has access file`.
ACCESS_FILE_CLASS_KINDS = {
    "access file": "accessFile",
}

# LEGO sets: the class of a Lego: page's item (the entity carries the
# designer/licence/facts and is sitelinked to the page; the model file and
# the design package link to their File: items).
LEGO_CLASS_KINDS = {
    "LEGO set": "legoSet",
}

# LEGO set properties (Special:AddLego / the lego-publish flow).
LEGO_PROPERTY_KINDS = {
    "designer": "designer",
    "number of pieces": "pieceCount",
    "brick system": "brickSystem",
    "intended age": "intendedAge",
    "set number": "setNumber",
    "model file": "modelFile",
    "design package": "designPackage",
    # Access/licence facts reuse the shared source properties (the source
    # access-file model): one property, many entity kinds.
    "license": "license",
    "additional license information": "licenseInfo",
    "image": "image",
    "has access file": "hasAccessFile",
    "access URL": "accessUrl",
    "file": "file",
    "access status": "accessStatus",
    "archived text": "archivedText",
    "language": "language",
}

IMAGE_PROPERTY_KINDS = {
    "image": "image",
    "license": "license",
    "author name": "imageAuthor",
    "image source": "imageSource",
    "additional license information": "imageLicenseInfo",
    "rights basis": "rightsBasis",
    "caption": "caption",
}

# The rights-basis preseed vocabulary: label -> semantic key. The keys are
# what the extension uses to decide the File: page notice and the default
# licenseInfo; the labels are the combobox options.
RIGHTS_BASIS_KINDS = {
    "citation exception (CPI L122-5 3°a)": "citationException",
    "licensed": "licensed",
    "public domain": "publicDomain",
    "own work": "ownWork",
    "author permission": "authorPermission",
}

# Domain classes used to SCOPE entity-combobox searches (the class filter
# passed to action=entitysearch): the license / operating-system /
# user-interface / programming-language classes plus the publisher and
# scholarly-journal classes. Emitted so the extension can restrict a
# combobox to the right class instead of searching the whole instance.
DOMAIN_CLASS_KINDS = {
    "software license": "softwareLicense",
    "operating system": "operatingSystem",
    "user interface": "userInterface",
    "programming language": "programmingLanguage",
    "publisher": "publisher",
    "scholarly journal": "scholarlyJournal",
}


def build_config(
    property_ids: dict[str, str],
    class_ids: dict[str, str],
    lexer_ids: dict[str, str],
    fallback_languages: list[str],
    wikidata_class_qids: dict[str, str] | None = None,
    previous_youtube_api_key: str = "",
    preseed_ids: dict[str, str] | None = None,
    license_ids: dict[str, str] | None = None,
    rights_basis_ids: dict[str, str] | None = None,
    sparql_url: str | None = None,
) -> str:
    """Returns a PHP snippet assigning $wgLibreScienceToolsConfig and the
    Wikibase settings the seed is responsible for.

    wikidata_class_qids maps an English class label to its Wikidata QID
    (from the classes manifest align.wikidata column); used to derive the
    Wikidata-QID -> local class key maps for harvest class inference.

    previous_youtube_api_key carries the key of the PREVIOUSLY emitted config
    (read by the seed from the existing --config-out file). The YouTube key
    is deploy-injected via the environment and must never be silently lost on
    re-emission: an explicitly exported YOUTUBE_API_KEY (even empty — an
    explicit disable) wins; otherwise the previous key is preserved.

    sparql_url is the WDQS endpoint the EXTENSION queries at runtime (the
    webpage→website parent host match). It must be reachable from the wiki
    process — on the dev/CI stack that is the container-internal
    http://wdqs:9999/… URL, on production the public /sparql URL. Defaults
    to None (the config key is omitted; the host-match inference degrades to
    the site-name flow).

    preseed_ids maps preseed-item English labels to their item ids (the
    common licenses/OSes/UI preseed phase).

    license_ids maps only the LICENSE-class preseed labels to their item ids
    — emitted as the `licenses` map feeding the license combobox options
    (Special:Upload, Add* license fields). Falls back to preseed_ids when not
    provided (backward compat); the seed always passes the filtered map so
    the OS/UI preseed items never appear as license choices.
    """
    wikidata_class_qids = wikidata_class_qids or {}
    preseed_ids = preseed_ids or {}
    license_ids = license_ids or {}
    rights_basis_ids = rights_basis_ids or {}

    classes: dict[str, str] = {}
    payload: dict[str, str] = {}
    for label, kind in CLASS_KINDS.items():
        if label in class_ids:
            classes[kind] = class_ids[label]

    agent_classes: dict[str, str] = {}
    for label, kind in AGENT_CLASS_KINDS.items():
        if label in class_ids:
            agent_classes[kind] = class_ids[label]

    source_classes: dict[str, str] = {}
    source_class_search_classes: dict[str, list[str]] = {}
    for label, kind in SOURCE_CLASS_KINDS.items():
        if label not in class_ids:
            continue
        source_classes[kind] = class_ids[label]
        # Wikidata search scope: the aligned class + the explicit family
        # extras (book -> literary work). No alignment = no filter.
        aligned_qid = wikidata_class_qids.get(label)
        if aligned_qid:
            scope = [ aligned_qid ]
            for extra in SOURCE_CLASS_SEARCH_EXTRA.get(label, []):
                if extra not in scope:
                    scope.append(extra)
            source_class_search_classes[kind] = scope

    foss_classes: dict[str, str] = {}
    for label, kind in FOSS_CLASS_KINDS.items():
        if label in class_ids:
            foss_classes[kind] = class_ids[label]

    software_classes: dict[str, str] = {}
    for label, kind in SOFTWARE_CLASS_KINDS.items():
        if label in class_ids:
            software_classes[kind] = class_ids[label]

    foss_license_classes: dict[str, str] = {}
    for label, kind in FOSS_LICENSE_CLASS_KINDS.items():
        if label in class_ids:
            foss_license_classes[kind] = class_ids[label]

    domain_classes: dict[str, str] = {}
    for label, kind in DOMAIN_CLASS_KINDS.items():
        if label in class_ids:
            domain_classes[kind] = class_ids[label]

    image_classes: dict[str, str] = {}
    for label, kind in IMAGE_CLASS_KINDS.items():
        if label in class_ids:
            image_classes[kind] = class_ids[label]

    access_file_classes: dict[str, str] = {}
    for label, kind in ACCESS_FILE_CLASS_KINDS.items():
        if label in class_ids:
            access_file_classes[kind] = class_ids[label]

    animation_classes: dict[str, str] = {}
    for label, kind in ANIMATION_CLASS_KINDS.items():
        if label in class_ids:
            animation_classes[kind] = class_ids[label]

    geogebra_classes: dict[str, str] = {}
    for label, kind in GEOGEBRA_CLASS_KINDS.items():
        if label in class_ids:
            geogebra_classes[kind] = class_ids[label]

    lego_classes: dict[str, str] = {}
    for label, kind in LEGO_CLASS_KINDS.items():
        if label in class_ids:
            lego_classes[kind] = class_ids[label]

    lego_props: dict[str, str] = {}
    for label, kind in LEGO_PROPERTY_KINDS.items():
        if label in property_ids:
            lego_props[kind] = property_ids[label]

    media_classes: dict[str, str] = dict(animation_classes)
    if "geogebraWorksheet" in geogebra_classes:
        media_classes["geogebra"] = geogebra_classes["geogebraWorksheet"]

    image_props: dict[str, str] = {}
    for label, kind in IMAGE_PROPERTY_KINDS.items():
        if label in property_ids:
            image_props[kind] = property_ids[label]

    fictional_character_classes: dict[str, str] = {}
    for label, kind in FICTIONAL_CHARACTER_CLASS_KINDS.items():
        if label in class_ids:
            fictional_character_classes[kind] = class_ids[label]

    fictional_character_props: dict[str, str] = {}
    for label, kind in FICTIONAL_CHARACTER_PROPERTY_KINDS.items():
        if label in property_ids:
            fictional_character_props[kind] = property_ids[label]

    foss_props: dict[str, str] = {}
    for label, kind in FOSS_PROPERTY_KINDS.items():
        if label in property_ids:
            foss_props[kind] = property_ids[label]

    payload_props: dict[str, str] = {}
    provenance: dict[str, str] = {}
    programming_language = None
    describes = None
    implementation_of = None
    note = None
    pre_note = None
    content_is_wikitext = None
    translation = None
    for label, (section, key) in PROPERTY_KINDS.items():
        if label not in property_ids:
            continue
        prop_id = property_ids[label]
        if section == "payloadProperties":
            payload_props[key] = prop_id
        elif section == "provenance":
            provenance[key] = prop_id
        elif section == "programmingLanguage":
            programming_language = prop_id
        elif section == "describes":
            describes = prop_id
        elif section == "implementationOf":
            implementation_of = prop_id
        elif section == "note":
            note = prop_id
        elif section == "preNote":
            pre_note = prop_id
        elif section == "contentIsWikitext":
            content_is_wikitext = prop_id
        elif section == "translation":
            translation = prop_id

    external_ids: dict[str, str] = {}
    for label, key in EXTERNAL_ID_KINDS.items():
        if label in property_ids:
            external_ids[key] = property_ids[label]

    citation_metadata: dict[str, str] = {}
    for label, key in CITATION_METADATA_KINDS.items():
        if label in property_ids:
            citation_metadata[key] = property_ids[label]

    person_props: dict[str, str] = {}
    for label, key in PERSON_PROPERTY_KINDS.items():
        if label in property_ids:
            person_props[key] = property_ids[label]

    agent_props: dict[str, str] = {}
    for label, key in AGENT_PROPERTY_KINDS.items():
        if label in property_ids:
            agent_props[key] = property_ids[label]

    event_props: dict[str, str] = {}
    for label, key in EVENT_PROPERTY_KINDS.items():
        if label in property_ids:
            event_props[key] = property_ids[label]

    collective_props: dict[str, str] = {}
    for label, key in COLLECTIVE_PROPERTY_KINDS.items():
        if label in property_ids:
            collective_props[key] = property_ids[label]

    source_props: dict[str, str] = {}
    for label, key in SOURCE_PROPERTY_KINDS.items():
        if label in property_ids:
            source_props[key] = property_ids[label]

    # Child class key => parent class key (class keys, not ids — the parent
    # item is looked up at form time, so only the KEY mapping is stable).
    source_parents: dict[str, str] = {}
    for child_label, (child_kind, parent_kind) in SOURCE_PARENT_KINDS.items():
        if child_label in class_ids:
            source_parents[child_kind] = parent_kind

    source_class_by_qid = _class_by_qid(
        wikidata_class_qids, class_ids, SOURCE_CLASS_KINDS
    )
    agent_class_by_qid = _class_by_qid(
        wikidata_class_qids, class_ids, AGENT_CLASS_KINDS
    )

    dataset_classes: dict[str, str] = {}
    for label, kind in DATASET_CLASS_KINDS.items():
        if label in class_ids:
            dataset_classes[kind] = class_ids[label]
    if "dataset" in class_ids:
        dataset_classes["dataset"] = class_ids["dataset"]
    dataset_props: dict[str, str] = {}
    for label, kind in DATASET_PROPERTY_KINDS.items():
        if label in property_ids:
            dataset_props[kind] = property_ids[label]
    dataset_review: dict[str, str] = {
        label: preseed_ids[label]
        for label in DATASET_REVIEW_LABELS
        if label in preseed_ids
    }
    dataset_method: dict[str, str] = {
        label: preseed_ids[label]
        for label in DATASET_METHOD_LABELS
        if label in preseed_ids
    }

    config: dict[str, Any] = {
        "instanceOf": property_ids.get("instance of"),
        "classes": classes,
        "agentClasses": agent_classes,
        "sourceClasses": source_classes,
        "sourceClassSearchClasses": source_class_search_classes,
        "sourceParents": source_parents,
        "sourceProperties": source_props,
        "fossClasses": foss_classes,
        "fossProperties": foss_props,
        "fossLicenseClasses": foss_license_classes,
        "domainClasses": domain_classes,
        "softwareClasses": software_classes,
        "imageClasses": image_classes,
        "imageProperties": image_props,
        "animationClasses": animation_classes,
        "geogebraClasses": geogebra_classes,
        "mediaClasses": media_classes,
        "legoClasses": lego_classes,
        "legoProperties": lego_props,
        "accessFileClasses": access_file_classes,
        "fictionalCharacterClasses": fictional_character_classes,
        "fictionalCharacterProperties": fictional_character_props,
        "payloadProperties": payload_props,
        "programmingLanguage": programming_language,
        "describes": describes,
        "implementationOf": implementation_of,
        "note": note,
        "preNote": pre_note,
        "contentIsWikitext": content_is_wikitext,
        "translation": translation,
        "provenance": provenance,
        "externalIds": external_ids,
        "citationMetadata": citation_metadata,
        "personProperties": person_props,
        "agentProperties": agent_props,
        "eventProperties": event_props,
        "collectiveProperties": collective_props,
        "formatterUrl": property_ids.get("formatter URL"),
        "sourceClassByWikidata": source_class_by_qid,
        "agentClassByWikidata": agent_class_by_qid,
        # Known license items (license-class preseed vocabulary) — the
        # review-form license combobox options (Special:Upload-style list +
        # entity search). Only the license-class items, never the OS/UI
        # preseed items; preseed_ids is the fallback for legacy callers.
        "licenses": dict(license_ids if license_ids else preseed_ids),
        # The `need attribution` string marker property (value "yes") on
        # licence items that require attributing the author (preseed
        # `attribution` flag). Optional: absent on instances seeded before
        # the property existed.
        "needAttributionProperty": property_ids.get("need attribution"),
        # Rights-basis vocabulary: the combobox options (label => Q-id) and
        # the semantic key => Q-id map the extension uses for the notice and
        # the default licenseInfo.
        "rightsBasisItems": dict(rights_basis_ids),
        "rightsBasisKeys": {
            kind: rights_basis_ids[label]
            for label, kind in RIGHTS_BASIS_KINDS.items()
            if label in rights_basis_ids
        },
        "fallbackLanguages": fallback_languages,
        "lexers": dict(sorted(lexer_ids.items())),
        "dataset": {
            "classes": dataset_classes,
            "properties": dataset_props,
            "reviewStatus": dataset_review,
            "extractionMethod": dataset_method,
        },
    }

    # YouTube provider (deploy-injected; never committed). Empty key
    # disables the provider; the TTL is 0 (cache off) by default — a
    # config flip for when repeat-query quota ever matters. The key is
    # resolved as: explicit YOUTUBE_API_KEY env (incl. an explicit empty
    # string = disable) > the previous config's key (preservation — a
    # re-emission without the env var must not silently wipe it, hit
    # 2026-08-23) > "".
    env_key = os.environ.get("YOUTUBE_API_KEY")
    youtube_api_key = env_key if env_key is not None else previous_youtube_api_key
    config["youtubeApiKey"] = youtube_api_key
    config["youtubeSearchCacheTtl"] = int(os.environ.get("YOUTUBE_SEARCH_CACHE_TTL", "0") or 0)
    if sparql_url:
        config["sparqlUrl"] = sparql_url
    config = {k: v for k, v in config.items() if v not in (None, {}, [])}

    lines = [
        "<?php",
        "// Generated by seed/seed_instance.py (issue #6, D2) — do not edit by hand.",
        "// Re-run the seed after changing the vocabulary manifests.",
        "",
        "$wgLibreScienceToolsConfig = " + php_array(config, indent="\t") + ";",
        "",
        "// Wikibase settings emitted by the seed (issue #6, §2):",
        "$wgWBRepoSettings['string-limits']['VT:monolingualtext']['length'] = 50000;",
        "$wgWBRepoSettings['string-limits']['VT:string']['length'] = 50000;",
        "$wgWBClientSettings['wellKnownReferencePropertyIds'] = "
        + php_array(
            {
                "referenceUrl": property_ids.get("source URL"),
                "statedIn": property_ids.get("source"),
                "author": property_ids.get("attributed to"),
                "publicationDate": property_ids.get("date"),
            },
            indent="\t",
        )
        + ";",
        "$wgWikibaseCitationInstanceOf = " + php_scalar(property_ids.get("instance of")) + ";",
        # Issue #24 (cite-by-QID): source classes enable the self-cite
        # behaviour of the citation converter (a source item cited directly
        # is its own source). Values of the LibreScienceTools sourceClasses
        # map, as a plain list.
        "$wgWikibaseCitationSourceClasses = " + php_array(list(source_classes.values())) + ";",
        "$wgWBRepoSettings['sandboxEntityIds'] = [ 'mainItem' => 'Q999999998', 'auxItem' => 'Q999999999' ];",
        # Instance data rights: CC BY-NC-SA 4.0 (matches the site licence in
        # LocalSettings.php; contributor content and the structured data are
        # released under the same terms).
        "$wgWBRepoSettings['dataRightsUrl'] = 'https://creativecommons.org/licenses/by-nc-sa/4.0/';",
        "$wgWBRepoSettings['rdfDataRightsUrl'] = 'https://creativecommons.org/licenses/by-nc-sa/4.0/';",
        "",
    ]
    return "\n".join(line for line in lines if "=> None" not in line and "=>null" not in line)


def _class_by_qid(
    wikidata_class_qids: dict[str, str],
    class_ids: dict[str, str],
    kinds: dict[str, str],
) -> dict[str, str]:
    """Derives {wikidata QID: local class key} for the classes in `kinds`
    that exist locally and carry a Wikidata alignment in the manifest."""
    result: dict[str, str] = {}
    for label, kind in kinds.items():
        qid = wikidata_class_qids.get(label)
        if qid and label in class_ids:
            result[qid] = kind
    return result


def build_report(
    property_ids: dict[str, str],
    class_ids: dict[str, str],
    lexer_ids: dict[str, str],
    dogfood_ids: dict[str, str],
    languages: list[str],
) -> str:
    """Returns the seed report as MediaWiki wikitext (self-documenting docs)."""
    lines = [
        "The '''ronzz-wikibase seed report''' documents the vocabulary created by the",
        "one-time bootstrap (issue #6, D2). Re-generated on every seed run.",
        "",
        "Instance languages: " + ", ".join(f"''{lang}''" for lang in languages) + "",
        "",
        "== Properties ==",
        '{| class="wikitable"',
        "! Label (en) !! Entity",
    ]
    for label in sorted(property_ids):
        lines.append(f"| {label} || {property_ids[label]}")
    lines += ["|}", "", "== Classes ==", '{| class="wikitable"', "! Label (en) !! Entity"]
    for label in sorted(class_ids):
        lines.append(f"| {label} || {class_ids[label]}")
    lines += ["|}", "", "== Programming languages ==", '{| class="wikitable"', "! Lexer !! Entity"]
    for lexer in sorted(lexer_ids):
        lines.append(f"| {lexer} || {lexer_ids[lexer]}")
    lines += ["|}", "", "== Dogfood entities ==", '{| class="wikitable"', "! Kind !! Entity"]
    for kind in sorted(dogfood_ids):
        lines.append(f"| {kind} || {dogfood_ids[kind]}")
    lines += [
        "|}",
        "",
        "== Config map ==",
        "The emitted <code>$wgLibreScienceToolsConfig</code> is generated from the",
        "IDs above; see <code>seed/generated/</code> for the LocalSettings fragment.",
        "",
    ]
    return "\n".join(lines)


def php_array(data: Any, indent: str = "\t", level: int = 0) -> str:
    """Serializes a dict/list into a PHP array literal (single-quoted strings)."""
    pad = indent * level
    inner_pad = indent * (level + 1)
    if isinstance(data, dict):
        if not data:
            return "[]"
        items = []
        for key, value in data.items():
            k = php_scalar(key)
            v = php_array(value, indent, level + 1) if isinstance(value, (dict, list)) else php_scalar(value)
            items.append(f"{inner_pad}{k} => {v},")
        return "[\n" + "\n".join(items) + f"\n{pad}]"
    if isinstance(data, list):
        if not data:
            return "[]"
        items = [f"{inner_pad}{php_scalar(value)}," for value in data]
        return "[\n" + "\n".join(items) + f"\n{pad}]"
    return php_scalar(data)


def php_scalar(value: Any) -> str:
    if value is None:
        return "null"
    if value is True:
        return "true"
    if value is False:
        return "false"
    if isinstance(value, int):
        return str(value)
    escaped = str(value).replace("\\", "\\\\").replace("'", "\\'")
    return f"'{escaped}'"
