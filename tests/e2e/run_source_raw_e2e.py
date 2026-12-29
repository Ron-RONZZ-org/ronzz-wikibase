#!/usr/bin/env python3
"""E2E for the raw source-text endpoint (Special:SourceText/raw/...).

The endpoint serves a PDF's page-delimited Markdown extraction as plain text
with the same access gate as the access file:

    /wiki/Special:SourceText/raw/File:Name.pdf
    /wiki/Special:SourceText/raw/File:Name.pdf/page/2
    /wiki/Special:SourceText/raw/File:Name.pdf/page/1-2

This suite uploads a scratch PDF + its `.extracted.txt` companion carrying
two canonical page markers, then verifies:

1. the full raw text is text/plain with the physical-page header and both
   pages;
2. `/page/2` returns only page 2, `/page/1-2` returns both pages;
3. an out-of-range page returns a 400 plain-text error;
4. an anonymous reader can fetch a public file's raw text;
5. cleanup: the scratch files are deleted (self-cleaning).

License: GPL-2.0-or-later
"""

from __future__ import annotations

import argparse
import http.cookiejar
import json
import re
import time
import urllib.error
import urllib.parse
import urllib.request

UA = "ronzz-wikibase-source-raw-e2e/1.0"

E2E_PDF = (
    b"%PDF-1.4\n"
    b"1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n"
    b"2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n"
    b"3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 300] "
    b"/Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>\nendobj\n"
    b"4 0 obj\n<< /Length 44 >>\nstream\nBT /F1 12 Tf 72 260 Td (E2E) Tj ET\nendstream\nendobj\n"
    b"5 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>\nendobj\n"
    b"trailer\n<< /Root 1 0 R /Size 6 >>\n"
    b"%%EOF\n"
)


class FlowError(Exception):
    """Raised when a source raw-text check fails."""


class HostRewritingRedirect(urllib.request.HTTPRedirectHandler):
    def __init__(self, base_url: str) -> None:
        self.base = urllib.parse.urlparse(base_url)

    def redirect_request(self, req, fp, code, msg, headers, newurl):
        u = urllib.parse.urlparse(newurl)
        if u.hostname and u.hostname != self.base.hostname:
            newurl = urllib.parse.urlunparse(
                (self.base.scheme, self.base.netloc, u.path, u.params, u.query, u.fragment)
            )
        return urllib.request.Request(newurl, headers=req.headers, method=req.get_method())


def make_opener(base_url: str) -> urllib.request.OpenerDirector:
    return urllib.request.build_opener(
        urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()),
        HostRewritingRedirect(base_url),
    )


def api_call(op, api: str, params: dict, post: bool = False) -> dict:
    if post:
        req = urllib.request.Request(
            api, data=urllib.parse.urlencode(params).encode(), headers={"User-Agent": UA}
        )
    else:
        req = urllib.request.Request(
            api + "?" + urllib.parse.urlencode(params), headers={"User-Agent": UA}
        )
    with op.open(req, timeout=90) as resp:
        return json.load(resp)


def login(op, api: str, user: str, password: str) -> None:
    lt = api_call(op, api, {"action": "query", "meta": "tokens", "type": "login", "format": "json"})
    token = lt["query"]["tokens"]["logintoken"]
    r = api_call(op, api, {
        "action": "login", "lgname": user, "lgpassword": password,
        "lgtoken": token, "format": "json",
    }, post=True)
    if r.get("login", {}).get("result") != "Success":
        raise FlowError(f"login failed: {r}")


def csrf_token(op, api: str) -> str:
    r = api_call(op, api, {"action": "query", "meta": "tokens", "format": "json"})
    return r["query"]["tokens"]["csrftoken"]


def api_upload(op, api: str, token: str, filename: str, content: bytes, ctype: str) -> None:
    boundary = "----ronzzsourceraw" + "".join(chr(ord("a") + i) for i in range(8))
    fields = {
        "action": "upload",
        "format": "json",
        "token": token,
        "filename": filename,
        "ignorewarnings": "1",
    }
    parts = []
    for name, value in fields.items():
        parts.append(
            f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"\r\n\r\n{value}\r\n'
        )
    parts.append(
        f'--{boundary}\r\nContent-Disposition: form-data; name="file"; '
        f'filename="{filename}"\r\nContent-Type: {ctype}\r\n\r\n'
    )
    parts.append(content.decode("latin-1"))
    parts.append(f"\r\n--{boundary}--\r\n")
    body = "".join(parts).encode("latin-1")
    req = urllib.request.Request(api, data=body, headers={
        "User-Agent": UA,
        "Content-Type": f"multipart/form-data; boundary={boundary}",
    })
    with op.open(req, timeout=120) as resp:
        payload = json.load(resp)
    if "error" in payload or (payload.get("upload") or {}).get("result") != "Success":
        raise FlowError(f"upload of {filename} failed: {payload!r}")


def fetch(op, url: str) -> tuple[int, str, str]:
    req = urllib.request.Request(url, headers={"User-Agent": UA})
    try:
        with op.open(req, timeout=90) as resp:
            return resp.status, resp.headers.get("Content-Type", ""), resp.read().decode("utf-8", "replace")
    except urllib.error.HTTPError as exc:
        return exc.code, exc.headers.get("Content-Type", ""), exc.read().decode("utf-8", "replace")


def delete_file(op, api: str, token: str, title: str) -> None:
    try:
        api_call(op, api, {
            "action": "delete", "title": title, "token": token,
            "reason": "Source raw-text E2E cleanup", "format": "json",
        }, post=True)
    except Exception as exc:  # noqa: BLE001 — best-effort cleanup
        print(f"[warn] cleanup of {title} failed: {exc}")
    else:
        print(f"[ok] cleanup: {title} deleted")


def edit_page(op, api: str, token: str, title: str, text: str, summary: str) -> None:
    r = api_call(op, api, {
        "action": "edit", "title": title, "text": text, "token": token,
        "summary": summary, "format": "json",
    }, post=True)
    if r.get("edit", {}).get("result") != "Success":
        raise FlowError(f"creation of {title} failed: {r!r}")


def wb_create_item(op, api: str, token: str, label: str) -> str:
    created = api_call(op, api, {
        "action": "wbeditentity", "new": "item", "token": token,
        "data": json.dumps({"labels": {"en": {"language": "en", "value": label}}}),
        "summary": "Source raw-text E2E scratch item", "format": "json",
    }, post=True)
    item_id = (created.get("entity") or {}).get("id")
    if not item_id:
        raise FlowError(f"wbeditentity did not create {label!r}: {created!r}")
    return item_id


def wb_setsitelink(op, api: str, token: str, item_id: str, title: str) -> None:
    r = api_call(op, api, {
        "action": "wbsetsitelink", "id": item_id, "linksite": "wikibase",
        "linktitle": title, "token": token, "format": "json",
    }, post=True)
    if "error" in r:
        raise FlowError(f"wbsetsitelink {item_id} -> {title} failed: {r!r}")


def wb_add_claims(op, api: str, token: str, item_id: str, claims: dict) -> None:
    r = api_call(op, api, {
        "action": "wbeditentity", "id": item_id, "token": token,
        "data": json.dumps({"claims": claims}),
        "summary": "Source raw-text E2E scratch claims", "format": "json",
    }, post=True)
    if "error" in r:
        raise FlowError(f"wbeditentity claims on {item_id} failed: {r!r}")


def item_claim(property_id: str, datavalue: dict) -> list:
    return [{
        "mainsnak": {
            "snaktype": "value",
            "property": property_id,
            "datavalue": datavalue,
        },
        "type": "statement",
        "rank": "normal",
    }]


def delete_item(op, api: str, token: str, item_id: str) -> None:
    try:
        api_call(op, api, {
            "action": "delete", "title": f"Item:{item_id}", "token": token,
            "reason": "Source raw-text E2E cleanup", "format": "json",
        }, post=True)
    except Exception as exc:  # noqa: BLE001 — best-effort cleanup
        print(f"[warn] cleanup of Item:{item_id} failed: {exc}")


def raw_flow(op, api: str, base: str, keep: bool) -> None:
    stamp = int(time.time())
    stem = f"Source raw E2E {stamp}"
    pdf_title = f"File:{stem}.pdf"
    companion_title = f"File:{stem}.extracted.txt"
    encoded_stem = urllib.parse.quote(stem.replace(" ", "_"))
    raw_base = f"{base}/wiki/Special:SourceText/raw/File:{encoded_stem}.pdf"

    token = csrf_token(op, api)
    companion = (
        "<!-- wb-page:1 -->\n"
        "ALPHA-PAGE-ONE marker text.\n\n"
        "<!-- wb-page:2 -->\n"
        "BETA-PAGE-TWO marker text.\n"
    )
    try:
        api_upload(op, api, token, f"{stem}.pdf", E2E_PDF, "application/pdf")
        api_upload(op, api, token, f"{stem}.extracted.txt", companion.encode(), "text/plain")

        status, ctype, body = fetch(op, raw_base)
        if status != 200:
            raise FlowError(f"raw endpoint returned {status}: {body[:400]!r}")
        if "text/plain" not in ctype.lower():
            raise FlowError(f"raw endpoint content-type is not text/plain: {ctype!r}")
        if "This document has 2 pages." not in body:
            raise FlowError(f"raw endpoint lacks the page-count header: {body[:400]!r}")
        if "physical page number" not in body:
            raise FlowError("raw endpoint lacks the physical-page warning")
        if "ALPHA-PAGE-ONE" not in body or "BETA-PAGE-TWO" not in body:
            raise FlowError(f"raw endpoint did not return both pages: {body[:600]!r}")
        print("[ok] raw endpoint returns the page-delimited full text with header")

        status, _, page_two = fetch(op, raw_base + "/page/2")
        if status != 200:
            raise FlowError(f"page suffix returned {status}: {page_two[:300]!r}")
        if "BETA-PAGE-TWO" not in page_two or "ALPHA-PAGE-ONE" in page_two:
            raise FlowError(f"/page/2 did not isolate page 2: {page_two[:500]!r}")
        if "Showing pages 2" not in page_two:
            raise FlowError(f"/page/2 lacks the showing-pages header: {page_two[:300]!r}")
        print("[ok] /page/2 returns only page 2")

        status, _, both = fetch(op, raw_base + "/page/1-2")
        if status != 200 or "ALPHA-PAGE-ONE" not in both or "BETA-PAGE-TWO" not in both:
            raise FlowError(f"/page/1-2 did not return both pages: {status} {both[:500]!r}")
        print("[ok] /page/1-2 returns the requested range")

        status, _, bad = fetch(op, raw_base + "/page/9")
        if status != 400:
            raise FlowError(f"out-of-range page returned {status} instead of 400: {bad[:300]!r}")
        if "Enter valid page numbers between 1 and" not in bad:
            raise FlowError(f"out-of-range error is unclear: {bad[:300]!r}")
        print("[ok] out-of-range page returns a plain-text 400")

        anon = make_opener(base)
        status, ctype, anon_body = fetch(anon, raw_base)
        if status != 200 or "text/plain" not in ctype.lower() or "ALPHA-PAGE-ONE" not in anon_body:
            raise FlowError(f"an anonymous reader could not fetch a public file: {status} {anon_body[:300]!r}")
        print("[ok] anonymous access to a public file's raw text works")

        # Source: page wiring: the LLM context URL points at the raw file
        # endpoint with the page-range flag; the collapsible TOC renders.
        fields = api_call(op, api, {
            "action": "addsource-fields", "format": "json",
        })
        props = (fields.get("sourcefields") or {}).get("propertyIds") or {}
        source_props = props.get("sourceProperties") or {}
        instance_of = props.get("instanceOf")
        has_access_file = source_props.get("hasAccessFile")
        table_of_contents = source_props.get("tableOfContents")
        if not instance_of or not has_access_file:
            raise FlowError(f"addsource-fields lacks source property ids: {props!r}")

        page_title = f"Source:Source raw E2E {stamp}"
        page_text = f"Source raw E2E {stamp}\n\n{{{{#source-toc:}}}}"
        # Create the page with a placeholder first: the TOC parser function
        # only renders once the item is sitelinked and carries the statement,
        # and an edit after the sitelink reliably purges the page's parser
        # cache (an earlier parse would have cached the empty block).
        edit_page(op, api, token, page_title, f"Source raw E2E {stamp}.",
                  "Source raw-text E2E scratch page")
        file_item = wb_create_item(op, api, token, f"Source raw E2E file {stamp} (File)")
        wb_setsitelink(op, api, token, file_item, f"File:{stem}.pdf")
        source_item = wb_create_item(op, api, token, f"Source raw E2E {stamp}")
        claims = {
            instance_of: item_claim(instance_of, {
                "value": {"entity-type": "item", "numeric-id": 1, "id": "Q1"},
                "type": "wikibase-entityid",
            }),
            has_access_file: item_claim(has_access_file, {
                "value": {"entity-type": "item", "numeric-id": int(file_item[1:]), "id": file_item},
                "type": "wikibase-entityid",
            }),
        }
        if table_of_contents:
            claims[table_of_contents] = item_claim(table_of_contents, {
                "value": "Chapter 1 .... 1\\nChapter 2 .... 2",
                "type": "string",
            })
        # Drop the bogus instance-of claim (the class item id would not exist);
        # the Source: page wiring only needs the item + the access file link.
        claims.pop(instance_of, None)
        wb_add_claims(op, api, token, source_item, claims)
        wb_setsitelink(op, api, token, source_item, page_title)
        edit_page(op, api, token, page_title, page_text,
                  "Source raw-text E2E scratch page (TOC)")

        status, _, html = fetch(op, f"{base}/wiki/{urllib.parse.quote(page_title.replace(' ', '_'))}")
        if status != 200:
            raise FlowError(f"Source page returned {status}: {html[:300]!r}")
        if "ext.embeddableContent.llmcontext" not in html:
            raise FlowError("Source page does not load the LLM-context module")
        url_match = re.search(r'"wbLLMContextUrl"\s*:\s*"([^"]*)"', html)
        if not url_match or "/Special:SourceText/raw/File:" not in url_match.group(1):
            raise FlowError(f"Source page LLM-context URL is not the raw file endpoint: {url_match and url_match.group(1)!r}")
        if '"wbLLMContextPageRange"' not in html:
            raise FlowError("Source page lacks the wbLLMContextPageRange flag")
        if table_of_contents:
            if "wb-source-toc" not in html:
                raise FlowError("Source page did not render the collapsible table of contents")
            if "Chapter 1 .... 1" not in html:
                raise FlowError("Source page table of contents text is missing")
            print("[ok] Source page renders the collapsible table of contents")
        print("[ok] Source page LLM context points at the raw file endpoint + page-range flag")

        # APA citation of the Source item sits above the page-count header
        # (WDQS reverse lookup may lag briefly after the claim write).
        def citation_prefix(body: str) -> str:
            head, sep, _ = body.partition("This document has 2 pages.")
            if not sep:
                raise FlowError(f"raw body lacks the page-count header: {body[:400]!r}")
            return head.strip()

        prefix = ""
        for _ in range(20):
            status, _, cited_body = fetch(op, raw_base)
            if status == 200:
                prefix = citation_prefix(cited_body)
                if prefix and str(stamp) in prefix:
                    break
            time.sleep(3)
        if not prefix or str(stamp) not in prefix:
            raise FlowError(f"raw endpoint lacks the Source APA citation above the header: {prefix!r}")
        status, _, cited_page = fetch(op, raw_base + "/page/2")
        if status != 200 or citation_prefix(cited_page) != prefix:
            raise FlowError(
                f"/page/2 lacks the same APA citation above the header: {cited_page[:400]!r}"
            )
        print("[ok] raw endpoint puts the Source APA citation above the page-count header")
    finally:
        if keep:
            print(f"[keep] leaving {pdf_title} and {companion_title}")
        else:
            cleanup_token = csrf_token(op, api)
            if "page_title" in locals():
                try:
                    api_call(op, api, {
                        "action": "delete", "title": page_title, "token": cleanup_token,
                        "reason": "Source raw-text E2E cleanup", "format": "json",
                    }, post=True)
                except Exception as exc:  # noqa: BLE001
                    print(f"[warn] cleanup of {page_title} failed: {exc}")
            for item_id in [locals().get("source_item"), locals().get("file_item")]:
                if item_id:
                    delete_item(op, api, cleanup_token, item_id)
            delete_file(op, api, cleanup_token, pdf_title)
            delete_file(op, api, cleanup_token, companion_title)


def main() -> int:
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument("--base-url", required=True)
    ap.add_argument("--api-url", required=True)
    ap.add_argument("--user", required=True)
    ap.add_argument("--password-file", required=True)
    ap.add_argument("--keep", action="store_true", help="keep the scratch files")
    args = ap.parse_args()
    with open(args.password_file, encoding="utf-8") as fh:
        password = fh.read().strip()
    op = make_opener(args.base_url)
    login(op, args.api_url, args.user, password)
    raw_flow(op, args.api_url, args.base_url, args.keep)
    print("Source raw-text E2E: all checks passed")
    return 0


if __name__ == "__main__":
    try:
        raise SystemExit(main())
    except FlowError as exc:
        print(f"Source raw-text E2E FAILED: {exc}")
        raise SystemExit(1)
