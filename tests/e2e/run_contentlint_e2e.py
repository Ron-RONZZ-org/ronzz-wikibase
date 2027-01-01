#!/usr/bin/env python3
"""E2E for the wiki-side content lint (LibreScienceTools + SimpleMathJax).

Creates a scratch page with an unbalanced math delimiter and a non-theme-
adaptive inline style, then asserts each surface:

  - action=wbcontentlint (page= and text= modes, raw=);
  - Special:ContentLint/<page> problem list;
  - the logged-in editor's edit form banner and the read-view banner
    (+ the wbContentLint JS config), while an anonymous reader sees neither;
  - the hidden tracking category Category:Pages with lint problems;
  - the [[Category:noLint]] opt-out suppresses the surfaces (raw=1 still
    reports the problems).

Self-cleaning (the scratch page is deleted). Exit 0 = pass.

Usage::

    python3 tests/e2e/run_contentlint_e2e.py \\
        --base-url http://127.0.0.1:8082 --api-url http://127.0.0.1:8082/api.php \\
        --user CIAdmin --password-file /tmp/e2e-pass

License: GPL-2.0-or-later
"""

from __future__ import annotations

import argparse
import html
import http.cookiejar
import json
import re
import sys
import time
import urllib.parse
import urllib.request

UA = "ronzz-wikibase-contentlint-e2e/1.0"


class ContentLintError(Exception):
    """Raised when a content lint surface does not behave as expected."""


class HostRewritingRedirect(urllib.request.HTTPRedirectHandler):
    """Keep redirects on the runner's base host."""

    def __init__(self, base_url: str) -> None:
        self.base = urllib.parse.urlparse(base_url)

    def redirect_request(self, req, fp, code, msg, headers, newurl):
        u = urllib.parse.urlparse(newurl)
        if u.hostname and u.hostname != self.base.hostname:
            newurl = urllib.parse.urlunparse(
                (self.base.scheme, self.base.netloc, u.path, u.params, u.query, u.fragment))
        return urllib.request.Request(newurl, data=req.data, headers=req.headers,
                                      method=req.get_method())


def make_opener(base_url: str) -> urllib.request.OpenerDirector:
    return urllib.request.build_opener(
        urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()),
        HostRewritingRedirect(base_url),
    )


def api_call(op, api: str, params: dict, post: bool = False) -> dict:
    if post:
        req = urllib.request.Request(
            api, data=urllib.parse.urlencode(params).encode(),
            headers={"User-Agent": UA})
    else:
        req = urllib.request.Request(
            api + "?" + urllib.parse.urlencode(params),
            headers={"User-Agent": UA})
    with op.open(req, timeout=90) as resp:
        return json.load(resp)


def fetch(op, url: str) -> str:
    req = urllib.request.Request(url, headers={"User-Agent": UA})
    with op.open(req, timeout=90) as resp:
        return resp.read().decode("utf-8", "replace")


def login(op, api: str, user: str, password: str) -> None:
    token = api_call(op, api, {
        "action": "query", "meta": "tokens", "type": "login", "format": "json",
    })["query"]["tokens"]["logintoken"]
    res = api_call(op, api, {
        "action": "login", "lgname": user, "lgpassword": password,
        "lgtoken": token, "format": "json",
    }, post=True)
    if res.get("login", {}).get("result") != "Success":
        raise ContentLintError(f"login failed: {res}")


def csrf(op, api: str) -> str:
    return api_call(op, api, {
        "action": "query", "meta": "tokens", "format": "json",
    })["query"]["tokens"]["csrftoken"]


def edit_page(op, api: str, title: str, text: str, summary: str) -> None:
    res = api_call(op, api, {
        "action": "edit", "title": title, "text": text, "summary": summary,
        "token": csrf(op, api), "format": "json",
    }, post=True)
    if res.get("edit", {}).get("result") != "Success":
        raise ContentLintError(f"edit failed for {title}: {res}")


def delete_page(op, api: str, title: str, reason: str) -> None:
    api_call(op, api, {
        "action": "delete", "title": title, "reason": reason,
        "token": csrf(op, api), "format": "json",
    }, post=True)


def require(cond: bool, message: str) -> None:
    if not cond:
        raise ContentLintError(message)


def extract_repair_href(markup: str) -> str:
    """The href of the single Repair link (wb-contentlint-repair)."""
    match = re.search(
        r'<a\b[^>]*class="[^"]*\bwb-contentlint-repair\b[^"]*"[^>]*>',
        markup,
    ) or re.search(
        r'<a\b[^>]*href="([^"]*)"[^>]*class="[^"]*wb-contentlint-repair',
        markup,
    )
    require(match is not None, "Repair link missing from the lint banner")
    href_match = re.search(r'href="([^"]+)"', match.group(0))
    require(href_match is not None, f"Repair link has no href: {match.group(0)}")
    return html.unescape(href_match.group(1))


def check(op, anon, base: str, api: str, title: str, noisy_text: str) -> None:
    # 1. API page mode: two problems with lines and excerpts.
    res = api_call(op, api, {
        "action": "wbcontentlint", "page": title, "format": "json",
        "formatversion": "2",
    })
    payload = res.get("wbcontentlint")
    require(isinstance(payload, dict), f"wbcontentlint payload missing: {res}")
    require(payload.get("clean") is False, f"expected clean=false: {payload}")
    rules = [(p["rule"], p["line"]) for p in payload.get("problems", [])]
    require(("theme-literal", 1) in rules, f"theme-literal not reported on line 1: {rules}")
    require(("math-unbalanced", 3) in rules, f"math-unbalanced not reported on line 3: {rules}")
    first = payload["problems"][0]
    require("#f8f9fa" in first["excerpt"], f"excerpt missing literal: {first}")
    require(first.get("message"), "problem message must be rendered")
    require(first.get("hint"), "problem hint must be rendered")
    # Exact-position span inside the excerpt (character offsets).
    hs, hl = first.get("highlightStart", -1), first.get("highlightLength", 0)
    require(isinstance(hs, int) and hs >= 0 and hl > 0, f"highlight span missing: {first}")
    require(first["excerpt"][hs:hs + hl] == "#f8f9fa",
            f"highlight span does not mark the colour literal: {first}")

    # 2. API text mode.
    res = api_call(op, api, {
        "action": "wbcontentlint",
        "text": '<div style="color:red">x</div>',
        "format": "json",
        "formatversion": "2",
    })
    payload = res.get("wbcontentlint", {})
    require(len(payload.get("problems", [])) == 1, f"text mode expected one problem: {payload}")
    require(payload["problems"][0]["rule"] == "theme-literal", payload)
    require("red" in payload["problems"][0]["message"], payload)

    # 3. Special:ContentLint/<page>.
    special_url = (f"{base}/wiki/Special:ContentLint/"
                   + urllib.parse.quote(title))
    special = fetch(op, special_url)
    require("wb-contentlint-list" in special, "Special:ContentLint list missing")
    require("theme-literal" in special and "math-unbalanced" in special,
            "Special:ContentLint does not show the problem rules")
    require("wb-contentlint-mark" in special,
            "Special:ContentLint does not mark the offending position")
    require("wb-contentlint-repair" in special, "Special:ContentLint Repair link missing")

    # 4. Edit form banner (logged in) with the problems.
    edit = fetch(op, f"{base}/wiki/{urllib.parse.quote(title)}?action=edit")
    require("wb-contentlint-banner" in edit, "edit form banner missing for the editor")
    require("wb-contentlint-mark" in edit, "edit form banner does not mark the offending position")

    # 5. Read view: logged-in editor gets the banner and JS config; anonymous
    #    sees neither.
    page_url = f"{base}/wiki/{urllib.parse.quote(title)}"
    view = fetch(op, page_url)
    require("wb-contentlint-banner" in view, "read-view banner missing for the editor")
    require("wbContentLint" in view, "wbContentLint JS config missing for the editor")
    require("wb-contentlint-mark" in view, "read-view banner does not mark the offending position")
    require("wbContentLint" in view and "repairUrl" in view,
            "wbContentLint config lacks the repair URL")

    # 5b. Repair link → core section edit with the offending lines and the
    #     report shown. The scratch page has no headings, so everything lies
    #     in the lead section=0.
    repair_href = extract_repair_href(view)
    require("action=edit" in repair_href and "wblint=1" in repair_href,
            f"repair URL is not an edit link: {repair_href}")
    require("section=0" in repair_href, f"repair URL lost the section scope: {repair_href}")
    repair_url = urllib.parse.urljoin(page_url, repair_href)
    repair = fetch(op, repair_url)
    require("wb-contentlint-banner" in repair,
            "edit form opened via Repair does not show the lint report")
    require("wb-contentlint-mark" in repair,
            "edit form opened via Repair does not mark the offending position")
    require("wbContentLintEdit" in repair, "wbContentLintEdit JS config missing")
    require('"firstLine":1' in repair and '"lastLine":3' in repair,
            "wbContentLintEdit line span does not match the offending lines")
    require("Repair content lint: theme-literal, math-unbalanced" in repair,
            "Repair edit summary was not prefilled")

    anon_view = fetch(anon, page_url)
    require("wb-contentlint-banner" not in anon_view, "anonymous reader must not see the banner")
    require("wbContentLint" not in anon_view, "anonymous reader must not get wbContentLint")

    # 6. Hidden tracking category on the parsed page.
    parsed = api_call(op, api, {
        "action": "parse", "page": title, "prop": "categories", "format": "json",
    })
    cats = [
        c.get("*", "") or c.get("category", "")
        for c in parsed.get("parse", {}).get("categories", [])
    ]
    require("Pages with lint problems" in cats,
            f"tracking category missing from parsed categories: {cats}")

    # 7. Opt-out via [[Category:noLint]].
    edit_page(op, api, title, noisy_text + "\n[[Category:noLint]]",
              "contentlint e2e: opt out")
    res = api_call(op, api, {
        "action": "wbcontentlint", "page": title, "format": "json",
        "formatversion": "2",
    })
    payload = res.get("wbcontentlint", {})
    require(payload.get("optedOut") is True, f"optedOut not reported: {payload}")
    require(payload.get("problems") == [], f"opted-out page must not report problems: {payload}")
    res = api_call(op, api, {
        "action": "wbcontentlint", "page": title, "raw": "1", "format": "json",
        "formatversion": "2",
    })
    raw_payload = res.get("wbcontentlint", {})
    require(len(raw_payload.get("problems", [])) >= 2,
            f"raw=1 must still report the problems: {raw_payload}")
    view = fetch(op, page_url)
    require("wb-contentlint-banner" not in view, "opted-out page must not show the banner")
    edit = fetch(op, f"{base}/wiki/{urllib.parse.quote(title)}?action=edit")
    require("wb-contentlint-banner" not in edit,
            "opted-out page must not show the edit-form banner")


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--base-url", required=True)
    parser.add_argument("--api-url", required=True)
    parser.add_argument("--user", required=True)
    parser.add_argument("--password-file")
    parser.add_argument("--password")
    parser.add_argument("--keep", action="store_true")
    args = parser.parse_args()

    password = args.password
    if password is None and args.password_file:
        password = open(args.password_file, encoding="utf-8").read().strip()
    if password is None:
        print("missing password", file=sys.stderr)
        return 2

    op = make_opener(args.base_url)
    login(op, args.api_url, args.user, password)
    anon = make_opener(args.base_url)

    stamp = str(int(time.time()))
    title = f"ContentLintE2E-{stamp}"
    noisy = (
        '<div style="background:#f8f9fa">x</div>\n'
        "\n"
        "$$a = b\n"
    )
    try:
        edit_page(op, args.api_url, title, noisy, "contentlint e2e: scratch page")
        check(op, anon, args.base_url, args.api_url, title, noisy)
        print(f"PASS: content lint e2e ({title})")
    finally:
        if not args.keep:
            try:
                delete_page(op, args.api_url, title, "contentlint e2e cleanup")
            except Exception as exc:  # noqa: BLE001 - cleanup is best effort
                print(f"cleanup failed for {title}: {exc}", file=sys.stderr)
    return 0


if __name__ == "__main__":
    try:
        sys.exit(main())
    except ContentLintError as exc:
        print(f"FAIL: {exc}", file=sys.stderr)
        sys.exit(1)
