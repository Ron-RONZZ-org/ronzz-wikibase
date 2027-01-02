#!/usr/bin/env python3
r"""E2E for action=imagefacts (semantic image facts for API uploads).

The Special:Upload form itemizes uploads through UploadComplete; API
uploads (the MediaWiki MCP server, scripts) bypass that hook. This suite
proves the API counterpart writes the same facts:

1. upload a tiny PNG through action=upload (no form marker),
2. read the vocabulary from action=imagefacts-fields (image class/property
   ids + the preseeded license label => Q-id map) and pick two licences,
3. POST action=imagefacts with the file title + facts; assert the returned
   item's sitelink and every statement,
4. POST mode=update with a new licence/author; assert the provided statements
   were replaced and the blank fields (license info, source URL) were kept;
   then clear licenseInfo explicitly and assert only that statement is gone,
5. cleanup: unlink + delete the item and the File: page.

Usage::

    python3 tests/e2e/run_imagefacts_e2e.py \
        --base-url https://librescience.org \
        --api-url https://librescience.org/api.php \
        --user SeedBot --password-file seed/.seedbot.pass \
        [--keep]

Exit code 0 = all checks passed. Requires upload + edit + delete rights.

License: GPL-2.0-or-later
"""

from __future__ import annotations

import argparse
import base64
from html import unescape as html_unescape
import http.cookiejar
import json
import re
import sys
import time
import urllib.parse
import urllib.request

UA = "ronzz-wikibase-imagefacts-e2e/1.0"

PNG_1X1 = base64.b64decode(
    "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=="
)

AUTHOR = "Ronzz E2E"
LICENSE_INFO = "Test fixture, no rights reserved"
SOURCE_URL = "https://example.org/ronzz-imagefacts-e2e.png"


class FlowError(Exception):
    """Raised when an imagefacts check fails."""


class HostRewritingRedirect(urllib.request.HTTPRedirectHandler):
    """Rewrites redirects to the base URL host (dev-stack $wgServer is the
    internal container hostname the runner cannot resolve)."""

    def __init__(self, base_url: str) -> None:
        self.base = urllib.parse.urlparse(base_url)

    def redirect_request(self, req, fp, code, msg, headers, newurl):
        u = urllib.parse.urlparse(newurl)
        if u.hostname and u.hostname != self.base.hostname:
            newurl = urllib.parse.urlunparse(
                (self.base.scheme, self.base.netloc, u.path, u.params, u.query, u.fragment))
        return urllib.request.Request(newurl, headers=req.headers, method=req.get_method())


def make_opener(base_url: str) -> urllib.request.OpenerDirector:
    return urllib.request.build_opener(
        urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()),
        HostRewritingRedirect(base_url),
    )


def api_call(op, api: str, params: dict, post: bool = False) -> dict:
    if post:
        req = urllib.request.Request(api, data=urllib.parse.urlencode(params).encode(),
                                     headers={"User-Agent": UA})
    else:
        req = urllib.request.Request(api + "?" + urllib.parse.urlencode(params),
                                     headers={"User-Agent": UA})
    with op.open(req, timeout=90) as resp:
        data = json.load(resp)
    if "error" in data:
        raise FlowError(f"API error: {data['error']}")
    return data


def login(op, api: str, user: str, password: str) -> None:
    token = api_call(op, api, {"action": "query", "meta": "tokens", "type": "login",
                               "format": "json"})["query"]["tokens"]["logintoken"]
    r = api_call(op, api, {"action": "login", "lgname": user, "lgpassword": password,
                           "lgtoken": token, "format": "json"}, post=True)
    if r.get("login", {}).get("result") != "Success":
        raise FlowError(f"login failed: {r}")


def csrf_token(op, api: str) -> str:
    return api_call(op, api, {"action": "query", "meta": "tokens",
                              "format": "json"})["query"]["tokens"]["csrftoken"]


def page_get(op, base: str, path: str) -> str:
    with op.open(base + path, timeout=90) as resp:
        return resp.read().decode("utf-8", "replace")


def upload_png(op, api: str, filename: str, token: str) -> None:
    boundary = "----ronzzimagefacts" + str(int(time.time()))
    text = "Image-facts E2E fixture (run_imagefacts_e2e.py).\n\n{{#image-facts:}}"

    def field(name: str, value: str) -> bytes:
        return (f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"\r\n\r\n'
                f'{value}\r\n').encode()

    body = b""
    for name, value in (
        ("action", "upload"), ("filename", filename), ("token", token),
        ("ignorewarnings", "1"), ("text", text), ("format", "json"),
    ):
        body += field(name, value)
    body += (f'--{boundary}\r\nContent-Disposition: form-data; name="file"; '
             f'filename="{filename}"\r\nContent-Type: image/png\r\n\r\n').encode()
    body += PNG_1X1
    body += f"\r\n--{boundary}--\r\n".encode()

    req = urllib.request.Request(api, data=body, headers={
        "User-Agent": UA,
        "Content-Type": f"multipart/form-data; boundary={boundary}",
    })
    with op.open(req, timeout=180) as resp:
        r = json.load(resp)
    if r.get("upload", {}).get("result") != "Success":
        raise FlowError(f"upload failed: {r!r}")


def create_item(op, api: str, token: str, label: str, claims: list | None = None) -> str:
    """Create a plain item through wbeditentity and return its Q-id."""
    data = {"labels": {"en": {"language": "en", "value": label}}}
    if claims:
        data["claims"] = claims
    r = api_call(op, api, {
        "action": "wbeditentity", "new": "item",
        "data": json.dumps(data), "token": token, "format": "json",
    }, post=True)
    item_id = r.get("entity", {}).get("id")
    if not item_id:
        raise FlowError(f"wbeditentity returned no item id: {r!r}")
    return item_id


def entity_claim(property_id: str, item_id: str) -> dict:
    return {
        "mainsnak": {
            "snaktype": "value",
            "property": property_id,
            "datavalue": {
                "value": {
                    "entity-type": "item",
                    "numeric-id": int(item_id[1:]),
                    "id": item_id,
                },
                "type": "wikibase-entityid",
            },
        },
        "type": "statement",
        "rank": "normal",
    }


def parse_text(op, api: str, text: str) -> str:
    # A real content-page title: the credit hook only acts on content pages,
    # and action=parse without `title` uses a non-content placeholder.
    r = api_call(op, api, {
        "action": "parse", "text": text, "title": "Imagefacts credit E2E",
        "contentmodel": "wikitext", "prop": "text", "format": "json",
    })
    if "parse" not in r:
        raise FlowError(f"action=parse failed for {text!r}: {r!r}")
    return r["parse"]["text"]["*"]


def parse_config(op, api: str, text: str) -> dict:
    """The parser's JS config vars (wbEmbeddedFiles carries the per-file
    credit line for captionless embeds)."""
    r = api_call(op, api, {
        "action": "parse", "text": text, "title": "Imagefacts credit E2E",
        "contentmodel": "wikitext", "prop": "jsconfigvars", "format": "json",
    })
    if "parse" not in r:
        raise FlowError(f"action=parse jsconfigvars failed for {text!r}: {r!r}")
    return r["parse"].get("jsconfigvars", {})


def claim_values(item: dict, prop: str) -> list:
    values = []
    for statement in item.get("claims", {}).get(prop, []):
        value = statement.get("mainsnak", {}).get("datavalue", {}).get("value")
        if isinstance(value, dict) and "id" in value:
            values.append(value["id"])
        else:
            values.append(value)
    return values


def fetch_item(op, api: str, item_id: str) -> dict:
    r = api_call(op, api, {"action": "wbgetentities", "ids": item_id,
                           "props": "claims|sitelinks|labels",
                           "format": "json"})
    return r["entities"][item_id]


def check_item(item: dict, file_title: str, expected: dict) -> None:
    sitelink = (item.get("sitelinks", {}).get("wikibase") or {}).get("title")
    if sitelink != file_title:
        raise FlowError(f"sitelink {sitelink!r} != {file_title!r}")

    for prop, wanted in expected.items():
        got = claim_values(item, prop)
        if wanted not in got:
            raise FlowError(f"{prop}: {wanted!r} not in {got!r}")


def delete_item(op, api: str, item_id: str, token: str) -> None:
    api_call(op, api, {"action": "delete", "title": f"Item:{item_id}",
                       "token": token, "reason": "imagefacts E2E cleanup",
                       "format": "json"}, post=True)


def cleanup(op, api: str, item_id: str, file_title: str, token: str) -> None:
    try:
        api_call(op, api, {"action": "wbsetsitelink", "id": item_id,
                           "linksite": "wikibase", "linktitle": "",
                           "token": token, "summary": "imagefacts E2E cleanup",
                           "format": "json"}, post=True)
        api_call(op, api, {"action": "delete", "title": f"Item:{item_id}",
                           "token": token, "reason": "imagefacts E2E cleanup",
                           "format": "json"}, post=True)
        api_call(op, api, {"action": "delete", "title": file_title,
                           "token": token, "reason": "imagefacts E2E cleanup",
                           "format": "json"}, post=True)
    except Exception as error:  # noqa: BLE001 - best-effort cleanup, reported below
        print(f"cleanup warning: {error}", file=sys.stderr)


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--base-url", required=True)
    parser.add_argument("--api-url", required=True)
    parser.add_argument("--user", required=True)
    parser.add_argument("--password-file", required=True)
    parser.add_argument("--keep", action="store_true", help="keep the test item/file")
    args = parser.parse_args()

    password = open(args.password_file, encoding="utf-8").read().strip()
    op = make_opener(args.base_url)
    try:
        login(op, args.api_url, args.user, password)
        token = csrf_token(op, args.api_url)

        filename = f"Ronzz-imagefacts-e2e-{int(time.time())}.png"
        file_title = f"File:{filename}"
        upload_png(op, args.api_url, filename, token)

        # Special:Upload form: the new describes combobox and the rights-basis
        # marker (the visibility logic reads the Q-ids from it).
        upload_form = page_get(op, args.base_url, "/wiki/Special:Upload")
        if 'wpUploadDescribes' not in upload_form:
            raise FlowError("Special:Upload has no describes combobox")
        if 'wb-rights-basis-config' not in upload_form or 'data-proprietary' not in upload_form:
            raise FlowError("Special:Upload has no rights-basis config marker")
        print("[ok] Special:Upload renders the describes field + rights-basis marker")

        fields = api_call(op, args.api_url, {
            "action": "imagefacts-fields", "format": "json",
        }).get("imagefactsfields")
        if not fields:
            raise FlowError("imagefacts-fields returned no vocabulary")
        instance_of = fields["instanceOf"]
        image = fields["imageProperties"]["image"]
        license_prop = fields["imageProperties"]["license"]
        author_prop = fields["imageProperties"]["imageAuthor"]
        info_prop = fields["imageProperties"]["imageLicenseInfo"]
        source_prop = fields["provenance"]["sourceUrl"]
        licenses = fields.get("licenses") or {}
        license_ids = list(dict.fromkeys(licenses.values()))
        if len(license_ids) < 2:
            raise FlowError(f"expected >=2 preseed licenses, got {licenses!r}")
        license_a, license_b = license_ids[0], license_ids[1]
        rights_basis_prop = fields["imageProperties"].get("rightsBasis")
        rights_basis_items = fields.get("rightsBasis") or {}
        citation_exception = next(
            (qid for label, qid in rights_basis_items.items()
             if label.lower().startswith("citation exception")),
            None,
        )
        if not rights_basis_prop or not citation_exception:
            raise FlowError(
                f"rights-basis vocabulary missing: prop={rights_basis_prop!r} "
                f"items={rights_basis_items!r}"
            )

        r = api_call(op, args.api_url, {
            "action": "imagefacts", "filename": file_title,
            "description": "Image-facts E2E fixture",
            "license": license_a, "author": AUTHOR,
            "licenseInfo": LICENSE_INFO, "sourceUrl": SOURCE_URL,
            "rightsBasis": citation_exception,
            "token": token, "format": "json",
        }, post=True)
        item_id = r.get("imagefacts", {}).get("itemId")
        if not item_id:
            raise FlowError(f"imagefacts returned no itemId: {r!r}")

        item = fetch_item(op, args.api_url, item_id)
        check_item(item, file_title, {
            license_prop: license_a,
            author_prop: AUTHOR,
            info_prop: LICENSE_INFO,
            source_prop: SOURCE_URL,
        })
        if not claim_values(item, instance_of):
            raise FlowError(f"{item_id} has no instance-of statement")
        if citation_exception not in claim_values(item, rights_basis_prop):
            raise FlowError(
                f"{rights_basis_prop} did not get {citation_exception}: "
                f"{claim_values(item, rights_basis_prop)!r}"
            )
        # The citation-exception basis auto-renders the notice on the File page.
        page = api_call(op, args.api_url, {
            "action": "query", "prop": "revisions", "rvslots": "main",
            "rvprop": "content", "titles": file_title, "format": "json",
        })
        page_text = next(iter(page["query"]["pages"].values())).get(
            "revisions", [{}])[0].get("slots", {}).get("main", {}).get("*", "")
        if "{{Citation exception}}" not in page_text:
            raise FlowError(f"File page lacks the citation-exception notice: {page_text[:300]!r}")
        # The upload parser-caches the page before the item/sitelink exists.
        # action=imagefacts must purge it so {{#image-facts:}} renders.
        parsed = api_call(op, args.api_url, {
            "action": "parse", "page": file_title, "prop": "text", "format": "json",
        })
        rendered = parsed["parse"]["text"]["*"]
        if "Attribution" not in rendered or AUTHOR not in rendered:
            raise FlowError(
                "File page attribution did not render after imagefacts: "
                f"{rendered[:500]!r}"
            )
        image_values = claim_values(item, image)
        if not any(str(value).endswith(file_title) for value in image_values):
            raise FlowError(f"{image}: no value ends with {file_title!r}: {image_values!r}")

        # File: pages reach their metadata through the "Edit metadata" view
        # action next to Edit (Special:UpdateFile); the old title-toolbar
        # "Update metadata" button is retired.
        file_page = page_get(op, args.base_url,
                             "/wiki/" + urllib.parse.quote(file_title.replace(" ", "_")))
        meta = re.search(
            r'<li id="ca-editmetadata"[^>]*>.*?<a[^>]*href="([^"]+)"',
            file_page, re.S)
        if not meta:
            raise FlowError("File: page lacks the Edit metadata view action")
        meta_href = html_unescape(meta.group(1))
        if "Special:UpdateFile/" not in meta_href \
                or file_title not in urllib.parse.unquote(meta_href):
            raise FlowError(
                f"File: Edit metadata href {meta_href!r} does not target Special:UpdateFile")
        if "wbUpdateBasicInfoUrl" in file_page \
                or "ext.libreScienceTools.updatebutton" in file_page:
            raise FlowError(
                "File: page still wires the retired Update metadata toolbar button")

        # mode=update: provided fields replace their statements; blank fields
        # keep the existing ones (no-clobber).
        updated_author = AUTHOR + " (updated)"
        r = api_call(op, args.api_url, {
            "action": "imagefacts", "filename": file_title, "mode": "update",
            "license": license_b, "author": updated_author,
            "token": token, "format": "json",
        }, post=True)
        if r.get("imagefacts", {}).get("itemId") != item_id:
            raise FlowError(f"update reused a different item: {r!r}")
        item = fetch_item(op, args.api_url, item_id)
        check_item(item, file_title, {
            license_prop: license_b,
            author_prop: updated_author,
            info_prop: LICENSE_INFO,
            source_prop: SOURCE_URL,
        })
        if AUTHOR in claim_values(item, author_prop):
            raise FlowError("the superseded author statement survived mode=update")

        # Explicit clear: remove the license-info statement, keep the rest.
        r = api_call(op, args.api_url, {
            "action": "imagefacts", "filename": file_title, "mode": "update",
            "clear": "licenseInfo", "token": token, "format": "json",
        }, post=True)
        if r.get("imagefacts", {}).get("cleared") != ["licenseInfo"]:
            raise FlowError(f"clear was not acknowledged: {r!r}")
        item = fetch_item(op, args.api_url, item_id)
        if claim_values(item, info_prop):
            raise FlowError("licenseInfo survived an explicit clear")
        check_item(item, file_title, {
            license_prop: license_b,
            author_prop: updated_author,
            source_prop: SOURCE_URL,
        })

        # Entity author/source + inheritance: an entity source with its own
        # `attributed to` supplies the image author when the author is
        # blank (clear the free-text author first).
        provenance = fields.get("provenance") or {}
        attributed_to_prop = provenance.get("attributedTo")
        source_entity_prop = provenance.get("source")
        if not attributed_to_prop or not source_entity_prop:
            raise FlowError(f"imagefacts-fields lacks the entity provenance ids: {provenance!r}")
        stamp = int(time.time())
        author_label = f"Imagefacts E2E author {stamp}"
        source_label = f"Imagefacts E2E source {stamp}"
        author_item = create_item(op, args.api_url, token, author_label)
        source_item = create_item(
            op, args.api_url, token, source_label,
            [entity_claim(attributed_to_prop, author_item)],
        )
        try:
            r = api_call(op, args.api_url, {
                "action": "imagefacts", "filename": file_title, "mode": "update",
                "clear": "author", "sourceEntity": source_item,
                "token": token, "format": "json",
            }, post=True)
            if r.get("imagefacts", {}).get("itemId") != item_id:
                raise FlowError(f"entity-author update reused a different item: {r!r}")
            item = fetch_item(op, args.api_url, item_id)
            if claim_values(item, author_prop):
                raise FlowError("the free-text author survived clear=author")
            check_item(item, file_title, {
                attributed_to_prop: author_item,
                source_entity_prop: source_item,
            })

            # Automatic thumbnail credit on a content page (the image item's
            # facts are appended to the caption)…
            html = parse_text(op, args.api_url,
                              f"[[File:{filename}|thumb|Caption]]")
            if "wb-image-credit" not in html:
                raise FlowError("a thumbnail of a fully-factored file shows no image credit")
            for wanted in (author_label, source_label,
                           {v: k for k, v in licenses.items()}[license_b]):
                if wanted not in html:
                    raise FlowError(f"the image credit is missing {wanted!r}")
            # …and class=noCredit (canonical) / a bare noCredit caption
            # suppress it without leaking the token into the class list.
            for suppressed in (
                f"[[File:{filename}|thumb|Caption|class=noCredit]]",
                f"[[File:{filename}|thumb|noCredit]]",
            ):
                html = parse_text(op, args.api_url, suppressed)
                if "wb-image-credit" in html:
                    raise FlowError(f"noCredit did not suppress the credit: {suppressed!r}")
            # A captionless image gets no server-side caption slot: the
            # credit travels in wbEmbeddedFiles for resources/mediaopen.js.
            config = parse_config(op, args.api_url, f"[[File:{filename}|Caption]]")
            entries = config.get("wbEmbeddedFiles", [])

            def norm(value: str) -> str:
                return str(value).replace("_", " ").lower()

            entry = next(
                (row for row in entries if norm(row.get("name", "")) == norm(filename)),
                None,
            )
            if entry is None:
                raise FlowError(
                    "captionless embed is missing from wbEmbeddedFiles "
                    f"(files={[row.get('name') for row in entries]!r}, wanted={filename!r})")
            if not entry.get("credit") or author_label not in entry["credit"]:
                raise FlowError("captionless embed carries no credit line")
            if entry.get("attribution") not in ("required", "optional"):
                raise FlowError(
                    f"wbEmbeddedFiles entry lacks a valid attribution state: {entry!r}")
            if entry.get("licenseWarning") not in ("", "0", "1", None):
                raise FlowError(
                    f"wbEmbeddedFiles entry licenseWarning is not a flag: {entry!r}")
            print(f"OK image credit + noCredit + captionless map: {file_title}")
        finally:
            if not args.keep:
                delete_item(op, args.api_url, source_item, token)
                delete_item(op, args.api_url, author_item, token)

        print(f"OK imagefacts: {file_title} -> {item_id}")
        if not args.keep:
            cleanup(op, args.api_url, item_id, file_title, token)
        return 0
    except FlowError as error:
        print(f"FAIL imagefacts: {error}", file=sys.stderr)
        return 1


if __name__ == "__main__":
    sys.exit(main())
