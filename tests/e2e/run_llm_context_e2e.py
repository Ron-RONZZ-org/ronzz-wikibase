#!/usr/bin/env python3
"""E2E for the LLM context URL + "Copy LLM context" toolbar wiring.

The LLM-friendly URL is the core `?action=raw&templates=expand` endpoint,
extended (EmbeddableContent RawPageViewBeforeOutput hook + NestedRefExpansion)
to recursively preprocess `<ref>` bodies so citations (`{{#cite:Q…}}`) expand
too. This suite verifies:

1. raw `?action=raw` is unchanged (templates/parser functions not expanded);
2. `?action=raw&templates=expand`:
   - expands a template outside and inside a `<ref>` body (recursive),
   - expands `{{#cite:…}}` inside a `<ref>` when `--cite-item` is given,
   - leaves `<pre>` / `<nowiki>` content byte-identical,
   - keeps the `text/x-wiki` content type;
3. a scratch content page's rendered HTML loads the
   `ext.embeddableContent.llmcontext` module and carries `wbLLMContextUrl`;
4. cleanup: scratch pages (and auto-created items) are deleted (self-cleaning).

Usage::

    python3 tests/e2e/run_llm_context_e2e.py \\
        --base-url https://librescience.org --api-url .../api.php \\
        --user SeedBot --password-file seed/.seedbot.pass \\
        [--cite-item Q123] [--keep]

License: GPL-2.0-or-later
"""

from __future__ import annotations

import argparse
import http.cookiejar
import json
import re
import time
import urllib.parse
import urllib.request

UA = "ronzz-wikibase-llm-context-e2e/1.0"


class FlowError(Exception):
    """Raised when an LLM-context check fails."""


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


def api_call(op, api: str, params: dict, post: bool = False) -> dict:
    if post:
        req = urllib.request.Request(api, data=urllib.parse.urlencode(params).encode(),
                                     headers={"User-Agent": UA})
    else:
        req = urllib.request.Request(api + "?" + urllib.parse.urlencode(params),
                                     headers={"User-Agent": UA})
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


def create_page(op, api: str, title: str, text: str, summary: str) -> None:
    token = csrf_token(op, api)
    r = api_call(op, api, {
        "action": "edit", "title": title, "text": text,
        "token": token, "summary": summary, "format": "json",
    }, post=True)
    if r.get("edit", {}).get("result") != "Success":
        raise FlowError(f"creation of {title} failed: {r!r}")


def delete_linked_item(op, api: str, title: str, token: str) -> None:
    r = api_call(op, api, {"action": "wbgetentities", "sites": "wikibase",
                           "titles": title, "props": "sitelinks", "format": "json"})
    for eid in r.get("entities", {}):
        if eid.startswith("Q"):
            api_call(op, api, {"action": "wbsetsitelink", "id": eid,
                               "linksite": "wikibase", "linktitle": "", "token": token,
                               "summary": "E2E cleanup (page→item unlink)",
                               "format": "json"}, post=True)
            api_call(op, api, {"action": "delete", "title": f"Item:{eid}", "token": token,
                               "reason": "E2E cleanup (page→item)", "format": "json"}, post=True)


def delete_page(op, api: str, title: str, keep: bool, reason: str) -> None:
    if keep:
        print(f"[keep] leaving {title} on the instance")
        return
    token = csrf_token(op, api)
    try:
        delete_linked_item(op, api, title, token)
        api_call(op, api, {"action": "delete", "title": title, "token": token,
                           "reason": reason, "format": "json"}, post=True)
    except Exception as exc:  # noqa: BLE001 — best-effort cleanup
        print(f"[warn] cleanup of {title} failed: {exc}")
    else:
        print(f"[ok] cleanup: {title} deleted")


def raw_get(op, base: str, path: str) -> tuple[str, str]:
    with op.open(base + path, timeout=90) as resp:
        return resp.headers.get("Content-Type", ""), resp.read().decode("utf-8", "replace")


def page_url(title: str) -> str:
    return "/wiki/" + urllib.parse.quote(title.replace(" ", "_"))


def delete_item(op, api: str, item_id: str | None) -> None:
    if not item_id:
        return
    try:
        api_call(op, api, {
            "action": "delete", "title": f"Item:{item_id}",
            "token": csrf_token(op, api),
            "reason": "LLM context E2E cleanup (item)", "format": "json",
        }, post=True)
        print(f"[ok] cleanup: Item:{item_id} deleted")
    except Exception as exc:  # noqa: BLE001 — best-effort cleanup
        print(f"[warn] cleanup of Item:{item_id} failed: {exc}")


def llm_flow(op, api: str, base: str, cite_item: str | None, keep: bool) -> None:
    stamp = int(time.time())
    item_id = None
    template = f"Template:LLM Context E2E {stamp}"
    template_token = f"LLMCTXTPL{stamp}"
    page = f"LLM Context E2E {stamp}"
    cite_ref = f"<ref>{{{{#cite:{cite_item}}}}}</ref>" if cite_item else ""
    page_text = f"""LLM context E2E scratch.

Intro {{{{Template:LLM Context E2E {stamp}}}}}

<ref>{{{{Template:LLM Context E2E {stamp}}}}} REF-TEMPLATE</ref>

{cite_ref}

<pre>{{{{Template:LLM Context E2E {stamp}}}}} <ref>{{{{Template:LLM Context E2E {stamp}}}}}</ref></pre>
<nowiki><ref>{{{{Template:LLM Context E2E {stamp}}}}}</ref></nowiki>
"""
    create_page(op, api, template, template_token,
                "LLM context E2E template scratch")
    create_page(op, api, page, page_text,
                "LLM context E2E scratch (run_llm_context_e2e.py)")

    try:
        ctype, raw = raw_get(op, base, page_url(page) + "?action=raw")
        if "text/x-wiki" not in ctype.lower():
            raise FlowError(f"action=raw content-type is not text/x-wiki: {ctype!r}")
        if template_token in raw:
            raise FlowError("plain action=raw unexpectedly expanded the template")
        if f"{{{{Template:LLM Context E2E {stamp}}}}}" not in raw:
            raise FlowError("plain action=raw did not return the raw template call")

        ctype, expanded = raw_get(
            op, base, page_url(page) + "?action=raw&templates=expand")
        if "text/x-wiki" not in ctype.lower():
            raise FlowError(f"templates=expand content-type is not text/x-wiki: {ctype!r}")
        if expanded.lstrip().startswith("<!--\nLLM context"):
            raise FlowError(
                "a public content page's templates=expand output unexpectedly carries "
                "the LLM-context header"
            )
        if f"Intro {template_token}" not in expanded:
            raise FlowError(
                "templates=expand did not expand the template in prose: "
                f"{expanded[:400]!r}")
        if f"<ref>{template_token} REF-TEMPLATE</ref>" not in expanded:
            raise FlowError(
                "recursive <ref> expansion did not expand the template inside <ref>: "
                f"{expanded[:900]!r}")
        if cite_item:
            if "{{#cite:" in expanded:
                raise FlowError(
                    "recursive <ref> expansion did not expand {{#cite:}} inside <ref>: "
                    f"{expanded[:1200]!r}")
            ref_bodies = re.findall(r"<ref\b[^>]*>([\s\S]*?)</ref>", expanded)
            citation_ref = next(
                (b for b in ref_bodies
                 if template_token not in b and "{{" not in b and b.strip()),
                None,
            )
            if citation_ref is None:
                raise FlowError(
                    "recursive <ref> expansion left no expanded citation ref body: "
                    f"{expanded[:1200]!r}")
        if f"<pre>{{{{Template:LLM Context E2E {stamp}}}}}" not in expanded:
            raise FlowError("template call inside <pre> was modified")
        if f"<nowiki><ref>{{{{Template:LLM Context E2E {stamp}}}}}</ref></nowiki>" not in expanded:
            raise FlowError("template call inside <nowiki> was modified")
        print("[ok] action=raw&templates=expand: templates + nested <ref> citations expanded, "
              "code/nowiki untouched")

        _, html = raw_get(op, base, page_url(page))
        if "ext.embeddableContent.llmcontext" not in html:
            raise FlowError("content page does not load ext.embeddableContent.llmcontext")
        if "wbLLMContextUrl" not in html or "templates=expand" not in html:
            raise FlowError("content page lacks the wbLLMContextUrl config var")
        if not re.search(r'"wbLLMContextUrl"\s*:', html):
            raise FlowError("wbLLMContextUrl config var missing from rendered page")
        if not re.search(r'"wbLLMContextToolbar"\s*:\s*"content"', html):
            raise FlowError("content page does not select the inline LLM-context toolbar surface")
        if '"wbLLMContextToken"' in html:
            raise FlowError("a public content page unexpectedly exposes wbLLMContextToken")
        print("[ok] content page carries the LLM-context module + wbLLMContextUrl config")

        # Template: pages are generalised too (inline title toolbar).
        _, template_html = raw_get(op, base, page_url(template))
        if "ext.embeddableContent.llmcontext" not in template_html:
            raise FlowError("Template: page does not load ext.embeddableContent.llmcontext")
        tm = re.search(r'"wbLLMContextUrl"\s*:\s*"([^"]*)"', template_html)
        if not tm or "templates=expand" not in tm.group(1):
            raise FlowError("Template: page lacks the action=raw LLM-context URL")
        print("[ok] Template: page carries the LLM-context config too")

        # Item: pages use Special:EntityData/<id>.json (entity content
        # models reject action=raw with HTTP 415).
        item_label = f"LLM Context E2E Item {stamp}"
        created = api_call(op, api, {
            "action": "wbeditentity", "new": "item",
            "data": json.dumps({"labels": {"en": {"language": "en", "value": item_label}}}),
            "token": csrf_token(op, api), "summary": "LLM context E2E scratch item",
            "format": "json",
        }, post=True)
        item_id = (created.get("entity") or {}).get("id")
        if not item_id:
            raise FlowError(f"wbeditentity did not create the scratch item: {created!r}")
        _, item_html = raw_get(op, base, page_url(f"Item:{item_id}"))
        if "ext.embeddableContent.llmcontext" not in item_html:
            raise FlowError("Item: page does not load ext.embeddableContent.llmcontext")
        im = re.search(r'"wbLLMContextUrl"\s*:\s*"([^"]*)"', item_html)
        if not im or f"Special:EntityData/{item_id}.json" not in im.group(1):
            raise FlowError(
                f"Item: LLM-context URL does not point at Special:EntityData/{item_id}.json: {im and im.group(1)!r}")
        if not re.search(r'"wbLLMContextToolbar"\s*:\s*"embed"', item_html):
            raise FlowError("Item: page does not select the block LLM-context toolbar surface")
        print("[ok] Item: page carries the EntityData JSON LLM-context URL")
    except Exception:
        delete_item(op, api, item_id)
        delete_page(op, api, page, keep, "LLM context E2E cleanup (run_llm_context_e2e.py)")
        delete_page(op, api, template, keep, "LLM context E2E cleanup (run_llm_context_e2e.py)")
        raise
    delete_item(op, api, item_id)
    delete_page(op, api, page, keep, "LLM context E2E cleanup (run_llm_context_e2e.py)")
    delete_page(op, api, template, keep, "LLM context E2E cleanup (run_llm_context_e2e.py)")


def main() -> int:
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument("--base-url", required=True)
    ap.add_argument("--api-url", required=True)
    ap.add_argument("--user", required=True)
    ap.add_argument("--password-file", required=True)
    ap.add_argument("--cite-item", default=None,
                    help="source item id used to test {{#cite:}} expansion inside <ref>")
    ap.add_argument("--keep", action="store_true", help="keep the scratch pages")
    args = ap.parse_args()
    with open(args.password_file, encoding="utf-8") as fh:
        password = fh.read().strip()
    op = make_opener(args.base_url)
    login(op, args.api_url, args.user, password)
    llm_flow(op, args.api_url, args.base_url, args.cite_item, args.keep)
    print("LLM context E2E: all checks passed")
    return 0


if __name__ == "__main__":
    try:
        raise SystemExit(main())
    except FlowError as exc:
        print(f"LLM context E2E FAILED: {exc}")
        raise SystemExit(1)
