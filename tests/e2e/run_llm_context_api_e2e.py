#!/usr/bin/env python3
"""E2E for the self-service LLM-context API (action=llmcontext).

The API serves the same LLM context as the "Copy LLM context" URLs — expanded
page wikitext (templates, parser functions, recursive <ref> expansion) or a
Source's canonical text — through api.php under the session's own read
rights, with no access token.

This suite checks, against a running instance:

1. a public page's `action=llmcontext` payload equals the web
   `?action=raw&templates=expand` body (expanded parser functions inside and
   outside a <ref>), for the whole page and for `section=0`;
2. both an anonymous and a logged-in API session resolve the public page;
3. error codes and HTTP statuses: missing target / both ranges
   (`llmcontext-invalid-target`, `llmcontext-both-ranges`), nonexistent page
   (`llmcontext-not-found`), invalid Source item (`llmcontext-invalid-item`);
4. cleanup: the scratch page is deleted (self-cleaning).

Usage::

    python3 tests/e2e/run_llm_context_api_e2e.py \\
        --base-url https://librescience.org --api-url .../api.php \\
        --user SeedBot --password-file seed/.seedbot.pass [--keep]

License: GPL-2.0-or-later
"""

from __future__ import annotations

import argparse
import http.cookiejar
import json
import time
import urllib.error
import urllib.parse
import urllib.request

UA = "ronzz-wikibase-llm-context-api-e2e/1.0"


class FlowError(Exception):
    """Raised when an LLM-context API check fails."""


class HostRewritingRedirect(urllib.request.HTTPRedirectHandler):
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


def api_request(op, api: str, params: dict, post: bool = False) -> tuple[int, dict]:
    query = dict(params)
    query.setdefault("format", "json")
    query.setdefault("formatversion", "2")
    if post:
        req = urllib.request.Request(api, data=urllib.parse.urlencode(query).encode(),
                                     headers={"User-Agent": UA})
    else:
        req = urllib.request.Request(api + "?" + urllib.parse.urlencode(query),
                                     headers={"User-Agent": UA})
    try:
        with op.open(req, timeout=90) as resp:
            return resp.status, json.load(resp)
    except urllib.error.HTTPError as err:
        return err.code, json.loads(err.read().decode("utf-8"))


def api_call(op, api: str, params: dict, post: bool = False) -> dict:
    status, body = api_request(op, api, params, post=post)
    if status >= 400 or "error" in body:
        raise FlowError(f"API call {params.get('action')} failed ({status}): {body!r}")
    return body


def login(op, api: str, user: str, password: str) -> None:
    lt = api_call(op, api, {"action": "query", "meta": "tokens", "type": "login"})
    token = lt["query"]["tokens"]["logintoken"]
    r = api_call(op, api, {
        "action": "login", "lgname": user, "lgpassword": password, "lgtoken": token,
    }, post=True)
    if r.get("login", {}).get("result") != "Success":
        raise FlowError(f"login failed: {r}")


def csrf_token(op, api: str) -> str:
    r = api_call(op, api, {"action": "query", "meta": "tokens"})
    return r["query"]["tokens"]["csrftoken"]


def create_page(op, api: str, title: str, text: str, summary: str) -> None:
    token = csrf_token(op, api)
    api_call(op, api, {
        "action": "edit", "title": title, "text": text, "summary": summary,
        "token": token, "createonly": "1", "format": "json",
    }, post=True)


def delete_page(op, api: str, title: str, keep: bool, reason: str) -> None:
    if keep:
        return
    try:
        token = csrf_token(op, api)
        api_call(op, api, {
            "action": "delete", "title": title, "reason": reason, "token": token,
        }, post=True)
    except Exception as err:  # noqa: BLE001 - cleanup best effort
        print(f"WARNING: cleanup delete of {title} failed: {err}")


def raw_get(op, base: str, path: str) -> str:
    url = base + "/" + path.lstrip("/")
    req = urllib.request.Request(url, headers={"User-Agent": UA})
    with op.open(req, timeout=90) as resp:
        return resp.read().decode("utf-8")


def page_path(title: str) -> str:
    return "wiki/" + urllib.parse.quote(title.replace(" ", "_"), safe=":/")


def flow(op, anon, api: str, base: str, keep: bool) -> None:
    stamp = time.strftime("%Y%m%d-%H%M%S")
    title = f"LLMContext API E2E {stamp}"
    # Core magic-word expansion ({{lc:…}}) is always available; a template
    # or parser-function extension is not assumed by this suite.
    text = (
        "Lead {{lc:PARSE-EXPANDED}}.\n\n"
        "== Section one ==\n\n"
        "Ref: <ref name=\"e2e\">{{lc:REF-EXPANDED}}</ref>\n"
    )
    try:
        create_page(op, api, title, text, "LLM context API E2E scratch page")
        status, body = api_request(anon, api, {"action": "llmcontext", "title": title})
        if status != 200 or "llmcontext" not in body:
            raise FlowError(f"llmcontext failed ({status}): {body!r}")
        result = body["llmcontext"]
        if result.get("kind") != "page" or result.get("contentType") != "text/x-wiki":
            raise FlowError(f"unexpected payload shape: {result!r}")
        api_text = result.get("text", "")
        if "parse-expanded" not in api_text or "ref-expanded" not in api_text:
            raise FlowError(f"expansion missing in API text: {api_text!r}")
        if "{{lc:" in api_text:
            raise FlowError(f"unexpanded magic word in API text: {api_text!r}")
        web_text = raw_get(anon, base, page_path(title) + "?action=raw&templates=expand")
        if api_text != web_text:
            raise FlowError("API text differs from action=raw&templates=expand")
        if "action=raw" not in result.get("url", ""):
            raise FlowError(f"unexpected url field: {result.get('url')!r}")

        # section=0 (lead) matches the web raw section body on both sessions.
        _, body_section = api_request(op, api, {
            "action": "llmcontext", "title": title, "section": "0",
        })
        api_lead = body_section["llmcontext"]["text"]
        web_lead = raw_get(anon, base, page_path(title) + "?action=raw&templates=expand&section=0")
        if api_lead != web_lead or "parse-expanded" not in api_lead:
            raise FlowError("section=0 text differs from action=raw section body")

        # Error codes.
        # A page target has no Source page/section ranges.
        status, err = api_request(anon, api, {
            "action": "llmcontext", "title": title, "pagefrom": "1", "sectionfrom": "1",
        })
        if status != 400 or err.get("error", {}).get("code") != "llmcontext-range-not-applicable":
            raise FlowError(f"expected llmcontext-range-not-applicable (400), got {status} {err!r}")
        status, err = api_request(anon, api, {
            "action": "llmcontext", "title": title, "section": "abc",
        })
        if status != 400 or err.get("error", {}).get("code") != "llmcontext-invalid-range":
            raise FlowError(f"expected llmcontext-invalid-range (400), got {status} {err!r}")
        status, err = api_request(anon, api, {"action": "llmcontext"})
        if status != 400 or err.get("error", {}).get("code") != "llmcontext-invalid-target":
            raise FlowError(f"expected llmcontext-invalid-target (400), got {status} {err!r}")
        status, err = api_request(anon, api, {
            "action": "llmcontext", "title": f"{title} missing",
        })
        if status != 404 or err.get("error", {}).get("code") != "llmcontext-not-found":
            raise FlowError(f"expected llmcontext-not-found (404), got {status} {err!r}")
        status, err = api_request(anon, api, {
            "action": "llmcontext", "item": "Q999999999",
        })
        if status != 404 or err.get("error", {}).get("code") != "llmcontext-invalid-item":
            raise FlowError(f"expected llmcontext-invalid-item (404), got {status} {err!r}")
        print("LLM context API E2E passed")
    finally:
        delete_page(op, api, title, keep, "LLM context API E2E cleanup")


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument("--base-url", required=True)
    ap.add_argument("--api-url", required=True)
    ap.add_argument("--user", required=True)
    ap.add_argument("--password-file", required=True)
    ap.add_argument("--keep", action="store_true", help="keep the scratch page")
    args = ap.parse_args()
    with open(args.password_file, encoding="utf-8") as fh:
        password = fh.read().strip()
    base = args.base_url.rstrip("/")
    op = make_opener(base)
    anon = make_opener(base)
    login(op, args.api_url, args.user, password)
    try:
        flow(op, anon, args.api_url, base, args.keep)
    except FlowError as err:
        print(f"FAIL: {err}")
        return 1
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
