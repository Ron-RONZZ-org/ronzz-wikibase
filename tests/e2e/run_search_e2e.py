#!/usr/bin/env python3
"""E2E for the Special:Search "Items" section (LibreScienceTools).

Core SearchMySQL indexes page TEXT; Item: pages carry no text, so an item
label can never appear in the normal results. `Hooks::onSpecialSearchResultsAppend`
appends a CONTAINS-matched "Items" section (the same term-store search the
entity comboboxes use), which must find a label by a mid-label fragment.

The fixture item's label deliberately starts with text that is NOT the search
term, so wbsearchentities' prefix matching cannot be what finds it.

Usage::

    python3 tests/e2e/run_search_e2e.py \\
        --base-url https://librescience.org \\
        --user SeedBot --password-file seed/.seedbot.pass [--keep]

Self-cleaning (the scratch item is deleted). Exit 0 = pass.

License: GPL-2.0-or-later
"""

from __future__ import annotations

import argparse
import http.cookiejar
import json
import sys
import time
import urllib.error
import urllib.parse
import urllib.request

UA = "ronzz-wikibase-search-e2e/1.0"


class SearchError(Exception):
    """Raised when a search check fails."""


class HostRewritingRedirect(urllib.request.HTTPRedirectHandler):
    """Keep redirects on the runner's base host (the docker stack's
    canonical $wgServer is an internal container hostname)."""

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


def login(op, api: str, user: str, password: str) -> None:
    token = api_call(op, api, {
        "action": "query", "meta": "tokens", "type": "login", "format": "json",
    })["query"]["tokens"]["logintoken"]
    result = api_call(op, api, {
        "action": "login", "lgname": user, "lgpassword": password,
        "lgtoken": token, "format": "json",
    }, post=True).get("login", {})
    if result.get("result") != "Success":
        raise SearchError(f"login failed: {result}")


def csrf(op, api: str) -> str:
    return api_call(op, api, {
        "action": "query", "meta": "tokens", "type": "csrf", "format": "json",
    })["query"]["tokens"]["csrftoken"]


def create_item(op, api: str, token: str, label: str,
                description: str = "Search E2E fixture") -> str:
    data = {
        "labels": {"en": {"language": "en", "value": label}},
        "descriptions": {"en": {"language": "en", "value": description}},
    }
    result = api_call(op, api, {
        "action": "wbeditentity", "new": "item", "token": token,
        "data": json.dumps(data), "summary": "search E2E fixture",
        "format": "json",
    }, post=True)
    qid = result.get("entity", {}).get("id")
    if not qid:
        raise SearchError(f"wbeditentity did not create an item: {result}")
    return qid


def delete_item(op, api: str, token: str, qid: str) -> None:
    api_call(op, api, {
        "action": "delete", "title": f"Item:{qid}", "token": token,
        "reason": "search E2E cleanup", "format": "json",
    }, post=True)


def search_html(op, base: str, term: str) -> str:
    url = base + "/wiki/Special:Search?" + urllib.parse.urlencode({
        "search": term, "fulltext": "1",
    })
    req = urllib.request.Request(url, headers={"User-Agent": UA})
    try:
        with op.open(req, timeout=120) as resp:
            return resp.read().decode("utf-8", "replace")
    except urllib.error.HTTPError as e:
        body = e.read().decode("utf-8", "replace")
        import re as _re
        title = _re.search(r'<title>(.*?)</title>', body, _re.S)
        window = ''
        for marker in ('cdx-message--error', 'mw-message-box-error', 'errorbox', 'Exception', 'Stack trace'):
            idx = body.find(marker)
            if idx >= 0:
                window = body[max(0, idx - 100): idx + 4000]
                break
        if not window:
            window = body[1200:7000]
        raise SearchError(
            f"Special:Search HTTP {e.code} for {term!r}: "
            f"title={(title.group(1).strip() if title else '?')!r} "
            f"window={window!r}") from None


def edit_page(op, api: str, token: str, title: str, text: str, summary: str) -> None:
    result = api_call(op, api, {
        "action": "edit", "title": title, "text": text, "token": token,
        "summary": summary, "format": "json",
    }, post=True)
    if result.get("edit", {}).get("result") != "Success":
        raise SearchError(f"edit of {title} failed: {result!r}")


def delete_page(op, api: str, token: str, title: str) -> None:
    try:
        api_call(op, api, {
            "action": "delete", "title": title, "token": token,
            "reason": "search E2E cleanup", "format": "json",
        }, post=True)
    except Exception as exc:  # noqa: BLE001 — best-effort cleanup
        print(f"[warn] cleanup of {title} failed: {exc}")


def diagnose_search(html: str, qid: str) -> str:
    """Compact failure context: profile, section markers, result count."""
    import re
    profile = re.search(r'name="profile"[^>]*value="([^"]*)"', html)
    if not profile:
        profile = re.search(r'value="([^"]*)"[^>]*name="profile"', html)
    info = re.search(r'data-mw-num-results-total="([^"]*)"', html)
    profile_value = profile.group(1) if profile else "?"
    total = info.group(1) if info else "?"
    flags = {
        "wb-search-items": "wb-search-items" in html,
        "entity-link": f"Special:EntityPage/{qid}" in html,
        "item-title": f"Item:{qid}" in html,
        "nonefound": "mw-search-nonefound" in html,
    }
    return f"profile={profile_value!r} total={total} flags={flags}"


def run(args: argparse.Namespace) -> None:
    if not args.password_file:
        raise SearchError("--password-file is required")
    password = open(args.password_file, encoding="utf-8").read().strip()
    op = make_opener(args.base_url)
    login(op, args.api_url, args.user, password)

    stamp = int(time.time())
    token = f"Zq{stamp}"
    # A: label PREFIX match (the strongest rank); B: label CONTAINS match;
    # C: description-only match (the new global-search description matching).
    label_a = f"{token} prefix"
    label_b = f"Alpha {token} mid"
    description_c = f"mentions {token} in the description"
    qid_a = create_item(op, args.api_url, csrf(op, args.api_url), label_a)
    qid_b = create_item(op, args.api_url, csrf(op, args.api_url), label_b)
    qid_c = create_item(
        op, args.api_url, csrf(op, args.api_url),
        f"Unrelated label {stamp}", description=description_c)
    ids = [qid_a, qid_b, qid_c]
    print(f"[ok] scratch items created ({qid_a}, {qid_b}, {qid_c})")

    # A separate fixture for the fuzzy (typo-tolerant) fallback: the label is
    # close to the searched typo, and the typo is not a substring of any term.
    fuzzy_label = f"Phonetone{stamp}"
    fuzzy_typo = f"Phonetoen{stamp}"
    fuzzy_qid = create_item(op, args.api_url, csrf(op, args.api_url), fuzzy_label)
    ids.append(fuzzy_qid)

    # Title typeahead: two classic pages containing the stamp — one as a
    # PREFIX, one mid-title — must both be suggested by action=titlesuggest
    # (core opensearch would only return the prefix one).
    token_s = str(stamp)
    title_prefix = f"{token_s} prefix page"
    title_contains = f"Alpha {token_s} mid page"
    token_csrf = csrf(op, args.api_url)
    pages = [title_prefix, title_contains]
    edit_page(op, args.api_url, token_csrf, title_prefix, f"Search typeahead prefix {token_s}.",
              "search typeahead E2E fixture")
    edit_page(op, args.api_url, token_csrf, title_contains, f"Search typeahead contains {token_s}.",
              "search typeahead E2E fixture")
    print(f"[ok] scratch pages created ({title_prefix!r}, {title_contains!r})")

    try:
        sugg = api_call(op, args.api_url, {
            "action": "titlesuggest", "search": token_s, "namespaces": "0",
            "limit": "10", "format": "json", "formatversion": "2",
        })
        result_titles = [row.get("title") for row in sugg.get("results", [])]
        if title_prefix not in result_titles or title_contains not in result_titles:
            raise SearchError(
                f"action=titlesuggest mid-title miss for {token_s!r}: {result_titles!r}")
        if result_titles.index(title_prefix) >= result_titles.index(title_contains):
            raise SearchError(
                f"action=titlesuggest did not rank the prefix title before the "
                f"mid-title one: {result_titles!r}")
        if not all(row.get("url") for row in sugg.get("results", [])):
            raise SearchError(f"action=titlesuggest result lacks url: {sugg!r}")
        # Namespace filter: no Talk: results for the same query in namespace 0.
        talk = api_call(op, args.api_url, {
            "action": "titlesuggest", "search": token_s, "namespaces": "1",
            "limit": "10", "format": "json", "formatversion": "2",
        })
        if any(row.get("namespace") != 1 for row in talk.get("results", [])):
            raise SearchError(f"action=titlesuggest namespace filter leaked: {talk!r}")
        print(f"[ok] action=titlesuggest suggests mid-title pages and ranks prefix first")
        # First prove the term-store search the hook uses can see the new
        # item; a miss here isolates the failure to the search index/term
        # store rather than the Special:Search hook. Term-store writes are
        # eventually visible (the search reads DB_REPLICA), so poll briefly
        # instead of racing the save.
        deadline = time.time() + 30
        es_ids: list[str] = []
        while time.time() < deadline:
            es = api_call(op, args.api_url, {
                "action": "entitysearch", "search": token, "language": "en",
                "limit": "20", "format": "json",
            })
            es_ids = [entry.get("id") for entry in es.get("search", [])]
            if qid_a in es_ids and qid_b in es_ids:
                break
            time.sleep(1)
        if qid_a not in es_ids or qid_b not in es_ids:
            raise SearchError(
                f"action=entitysearch did not find the label fixtures after 30s "
                f"(got {es_ids})")
        print(f"[ok] action=entitysearch finds {qid_a} + {qid_b} for {token!r}")

        link = "Special:EntityPage/"
        html = ""
        deadline = time.time() + 30
        while time.time() < deadline:
            html = search_html(op, args.base_url, token)
            if all((link + qid) in html or f"Item:{qid}" in html for qid in ids[:3]):
                break
            time.sleep(1)
        if "wb-search-items" not in html:
            raise SearchError(
                f"the 'Items' section markup (wb-search-items) is missing; "
                f"{diagnose_search(html, qid_a)}")
        for qid in ids[:3]:
            if (link + qid) not in html and f"Item:{qid}" not in html:
                raise SearchError(
                    f"Special:Search?search={token} did not surface {qid} "
                    f"(label/description: {qid_a}/{qid_b}/{qid_c}); "
                    f"{diagnose_search(html, qid)}")
        # Ranking: the label prefix (A) before the label CONTAINS (B) before
        # the description-only match (C).
        pos_a = html.find(link + qid_a)
        pos_b = html.find(link + qid_b)
        pos_c = html.find(link + qid_c)
        if not (pos_a < pos_b < pos_c):
            raise SearchError(
                f"search ranking is not prefix < contains < description "
                f"(positions {pos_a}, {pos_b}, {pos_c})")
        print(f"[ok] Special:Search ranks prefix < contains < description for {token!r}")

        # Fuzzy fallback: the typo is not a substring of any label, so the
        # direct CONTAINS match misses and the bounded Levenshtein fallback
        # must still surface the fixture.
        fuzzy_html = ""
        deadline = time.time() + 30
        while time.time() < deadline:
            fuzzy_html = search_html(op, args.base_url, fuzzy_typo)
            if (link + fuzzy_qid) in fuzzy_html or f"Item:{fuzzy_qid}" in fuzzy_html:
                break
            time.sleep(1)
        if (link + fuzzy_qid) not in fuzzy_html and f"Item:{fuzzy_qid}" not in fuzzy_html:
            raise SearchError(
                f"Special:Search?search={fuzzy_typo} did not fuzzy-match "
                f"{fuzzy_qid} ({fuzzy_label!r})")
        print(f"[ok] Special:Search fuzzy-matches {fuzzy_qid} for the typo {fuzzy_typo!r}")
    finally:
        if args.keep:
            print(f"[keep] leaving {', '.join(ids)} and pages {', '.join(pages)}")
        else:
            for page_title in pages:
                delete_page(op, args.api_url, csrf(op, args.api_url), page_title)
            for qid in ids:
                try:
                    delete_item(op, args.api_url, csrf(op, args.api_url), qid)
                except Exception as exc:  # noqa: BLE001 — best-effort cleanup
                    print(f"[warn] cleanup of {qid} failed: {exc}")
            print(f"[ok] cleanup: {len(ids)} scratch item(s) and {len(pages)} page(s) deleted")


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="E2E: Special:Search Items section")
    parser.add_argument("--base-url", default="https://librescience.org")
    parser.add_argument("--api-url", default=None)
    parser.add_argument("--user", required=True)
    parser.add_argument("--password-file", required=True)
    parser.add_argument("--keep", action="store_true")
    args = parser.parse_args(argv)
    if args.api_url is None:
        args.api_url = args.base_url.rstrip("/") + "/api.php"
    try:
        run(args)
    except (SearchError, urllib.error.URLError) as exc:
        print(f"[fail] {exc}")
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
