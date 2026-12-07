#!/usr/bin/env python3
"""E2E for the GeoGebra: namespace, {{#geogebra:}} and Special:GeoGebraCommands.

Checks:

1. the GeoGebra: namespace (2022) and the Geogebra: alias exist,
2. a GeoGebra: page is created with content model ``text``,
3. ``{{#geogebra:Page}}`` renders a sandboxed iframe carrying a ``commandsUrl``
   (and no inline page commands),
4. Special:GeoGebraCommands serves the exact commands with text/plain,
   a player-origin CORS header and noindex,
5. per-embed ``command=`` / ``commands=`` extras ride the player URL,
6. the GeoGebra: page view renders the applet + the copy-embed toolbar,
   while action=raw returns the untouched commands,
7. the page→item hook created the ``(GeoGebra)`` item with the media class,
8. the cross-namespace move guard refuses a move out of GeoGebra:,
9. the parser-function error paths render the error span,
10. cleanup: the scratch page + item are deleted.

Usage::

    python3 tests/e2e/run_geogebra_namespace_e2e.py \\
        --base-url http://127.0.0.1:8082 --api-url http://127.0.0.1:8082/api.php \\
        --user CIAdmin --password-file /tmp/e2e-pass \\
        --player-url http://127.0.0.1:8083/player.html

License: GPL-2.0-or-later
"""

from __future__ import annotations

import argparse
import re
import time
import urllib.error
import urllib.parse
import urllib.request

from html import unescape

from run_geogebra_e2e import (
    FlowError,
    api_call,
    csrf_token,
    delete_page,
    fetch_status,
    login,
    make_opener,
)

UA = "ronzz-wikibase-geogebra-namespace-e2e/1.0"
NS_ID = "2022"
IFRAME_RE = re.compile(r"<iframe[^>]*\bclass=\"ggb-embed\"[^>]*>", re.S)
SRC_RE = re.compile(r"\bsrc=\"([^\"]+)\"")
ERROR_RE = re.compile(r"class=\"[^\"]*\bggb-embed-error\b")


def check_namespace(op, api: str) -> None:
    r = api_call(op, api, {
        "action": "query", "meta": "siteinfo",
        "siprop": "namespaces|namespacealiases", "format": "json",
    })
    namespaces = r["query"]["namespaces"]
    namespace = namespaces.get(NS_ID) or {}
    name = namespace.get("name") or namespace.get("*") or namespace.get("canonical")
    if name != "GeoGebra":
        raise FlowError(f"GeoGebra: namespace missing (got {namespace!r})")
    aliases = {
        (a.get("*") or a.get("alias") or "").lower(): a.get("id")
        for a in r["query"].get("namespacealiases", [])
    }
    if aliases.get("geogebra") != int(NS_ID):
        raise FlowError(f"Geogebra: alias missing (aliases: {aliases!r})")
    print("[ok] GeoGebra: namespace + Geogebra: alias")


def parse_render(op, api: str, wikitext: str) -> str:
    r = api_call(op, api, {
        "action": "parse", "text": wikitext, "contentmodel": "wikitext",
        "prop": "text", "format": "json", "disablelimitreport": "1",
    })
    if "parse" not in r:
        raise FlowError(f"action=parse failed for {wikitext!r}: {r!r}")
    return r["parse"]["text"]["*"]


def iframe_src(html: str) -> str:
    match = IFRAME_RE.search(html)
    if not match:
        raise FlowError("no iframe.ggb-embed in the rendered HTML")
    src = SRC_RE.search(match.group(0))
    if not src:
        raise FlowError(f"iframe has no src: {match.group(0)!r}")
    return src.group(1).replace("&amp;", "&")


def iframe_query(src: str) -> dict[str, list[str]]:
    return urllib.parse.parse_qs(urllib.parse.urlparse(src).query)


def local_url(base: str, url: str) -> str:
    """Rewrite an absolute URL's origin to the test base (the dev stack's
    $wgServer is an internal hostname the runner cannot resolve)."""
    parsed = urllib.parse.urlparse(url)
    query = "?" + parsed.query if parsed.query else ""
    return base.rstrip("/") + parsed.path + query


def create_page(op, api: str, title: str, text: str) -> None:
    token = csrf_token(op, api)
    r = api_call(op, api, {
        "action": "edit", "title": title, "text": text, "token": token,
        "summary": "GeoGebra namespace E2E scratch (run_geogebra_namespace_e2e.py)",
        "format": "json",
    }, post=True)
    if r.get("edit", {}).get("result") != "Success":
        raise FlowError(f"creation of {title} failed: {r!r}")


def page_model(op, api: str, title: str) -> tuple[str, int]:
    r = api_call(op, api, {
        "action": "query", "prop": "revisions", "rvprop": "contentmodel|ids",
        "titles": title, "format": "json",
    })
    pages = r["query"]["pages"]
    page = next(iter(pages.values()))
    if "missing" in page:
        raise FlowError(f"page {title} is missing")
    rev = page["revisions"][0]
    return rev["contentmodel"], rev["revid"]


def item_for_title(op, api: str, title: str) -> tuple[str, dict] | tuple[None, None]:
    r = api_call(op, api, {
        "action": "wbgetentities", "sites": "wikibase", "titles": title,
        "props": "labels|claims|sitelinks", "format": "json",
    })
    for eid, entity in r.get("entities", {}).items():
        if eid.startswith("Q") and "missing" not in entity:
            return eid, entity
    return None, None


def media_class(op, api: str, media_type: str) -> str:
    r = api_call(op, api, {
        "action": "addmediainfo-fields", "type": media_type, "format": "json",
    })
    if "error" in r:
        raise FlowError(f"addmediainfo-fields failed: {r!r}")
    class_id = (r.get("properties") or {}).get("class")
    if not class_id:
        raise FlowError(f"no class id for media type {media_type}: {r!r}")
    return class_id


def has_instance_of(entity: dict, class_id: str) -> bool:
    for claims in (entity.get("claims") or {}).values():
        for claim in claims:
            value = claim.get("mainsnak", {}).get("datavalue", {}).get("value") or {}
            if isinstance(value, dict) and value.get("id") == class_id:
                return True
    return False


def edit_preview(op, base: str, api: str, title: str, text: str) -> str:
    """POST an edit-page preview (Show preview) and return the response HTML."""
    path = "/index.php?title=" + urllib.parse.quote(title.replace(" ", "_"), safe=":") + "&action=edit"
    with op.open(base + path, timeout=90) as resp:
        form = resp.read().decode("utf-8", "replace")

    def hidden(name: str) -> str:
        # Attribute order is not guaranteed (name, type, value…).
        tag = re.search(r'<input\b[^>]*\bname="%s"[^>]*>' % re.escape(name), form)
        if not tag:
            return ""
        value = re.search(r'\bvalue="([^"]*)"', tag.group(0))
        return unescape(value.group(1)) if value else ""

    fields = {
        "wpTextbox1": text,
        "wpSummary": "",
        "wpPreview": "1",
        "wpEditToken": csrf_token(op, api),
        "wpStarttime": hidden("wpStarttime"),
        "wpEdittime": hidden("wpEdittime"),
        "wpSection": hidden("wpSection"),
    }
    body = urllib.parse.urlencode({k: v for k, v in fields.items() if v != ""}).encode()
    req = urllib.request.Request(base + path, data=body, headers={"User-Agent": UA})
    try:
        with op.open(req, timeout=90) as resp:
            return resp.read().decode("utf-8", "replace")
    except urllib.error.HTTPError as e:
        detail = e.read().decode("utf-8", "replace")
        raise FlowError(f"preview HTTP {e.code}: {detail[:1200]}") from e


def main() -> int:
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument("--base-url", required=True)
    ap.add_argument("--api-url", required=True)
    ap.add_argument("--user", required=True)
    ap.add_argument("--password-file", required=True)
    ap.add_argument("--player-url", required=True)
    ap.add_argument("--keep", action="store_true")
    args = ap.parse_args()

    with open(args.password_file, encoding="utf-8") as fh:
        password = fh.read().strip()

    player_origin = "{0.scheme}://{0.netloc}".format(urllib.parse.urlparse(args.player_url))
    op = make_opener(args.base_url)
    login(op, args.api_url, args.user, password)
    check_namespace(op, args.api_url)

    stamp = int(time.time())
    title = f"GeoGebra:E2E Namespace {stamp}"
    slug = f"E2E Namespace {stamp}"
    commands = "A = (1, 2)\nB = (3, 4)\nf(x) = x^2"

    create_page(op, args.api_url, title, commands)
    model, revid = page_model(op, args.api_url, title)
    if model != "text":
        raise FlowError(f"GeoGebra: page content model is {model!r}, expected 'text'")
    print("[ok] GeoGebra: page created with content model text")

    try:
        html = parse_render(op, args.api_url, "{{#geogebra:" + slug + "}}")
        if ERROR_RE.search(html):
            raise FlowError(f"{{#geogebra:}} rendered an error: {html[:400]}")
        src = iframe_src(html)
        query = iframe_query(src)
        if "commandsUrl" not in query:
            raise FlowError(f"embed has no commandsUrl: {src}")
        if "commands" in query:
            raise FlowError(f"embed inlines the page commands instead of using commandsUrl: {src}")
        print("[ok] {{#geogebra:}} emits a commandsUrl iframe")

        endpoint = query["commandsUrl"][0]
        status, body, headers = fetch_status(
            op, local_url(args.base_url, endpoint), {"Origin": player_origin}
        )
        if status != 200:
            raise FlowError(f"Special:GeoGebraCommands returned HTTP {status}: {body[:200]}")
        if body.strip() != commands:
            raise FlowError(f"endpoint body mismatch: {body!r}")
        content_type = headers.get("Content-Type") or headers.get("content-type") or ""
        if "text/plain" not in content_type:
            raise FlowError(f"endpoint Content-Type is {content_type!r}")
        acao = headers.get("Access-Control-Allow-Origin") or headers.get("access-control-allow-origin")
        if acao != player_origin:
            raise FlowError(f"endpoint CORS is {acao!r}, expected {player_origin!r}")
        robots = headers.get("X-Robots-Tag") or headers.get("x-robots-tag") or ""
        if "noindex" not in robots:
            raise FlowError(f"endpoint X-Robots-Tag is {robots!r}")
        print("[ok] Special:GeoGebraCommands: text/plain, CORS, noindex")

        extras_html = parse_render(
            op, args.api_url,
            "{{#geogebra:" + slug + "|command=ShowLabel(A,false)|commands=SetColor(A,\"red\")}}",
        )
        extras_query = iframe_query(iframe_src(extras_html))
        extras = (extras_query.get("commands") or [""])[0]
        if extras != "ShowLabel(A,false)\nSetColor(A,\"red\")":
            raise FlowError(f"per-embed extras mismatch: {extras!r}")
        print("[ok] per-embed command= / commands= extras ride the player URL")

        path = urllib.parse.quote(title.replace(" ", "_"), safe=":")
        status, page_html, _ = fetch_status(op, args.base_url + "/wiki/" + path)
        if status != 200:
            raise FlowError(f"page view returned HTTP {status}")
        if not IFRAME_RE.search(page_html):
            raise FlowError("GeoGebra: page view does not render the applet iframe")
        if "wb-geogebra-page-toolbar" not in page_html:
            raise FlowError("GeoGebra: page view has no page toolbar")
        if "wb-geogebra-copy-embed" not in page_html:
            raise FlowError("GeoGebra: page view has no copy-embed toolbar")
        if "wb-geogebra-open-newtab" not in page_html or "full=1" not in page_html:
            raise FlowError("GeoGebra: page toolbar has no full-tab open link")
        preview = edit_preview(
            op, args.base_url, args.api_url, title, commands + "\nCircle((0,0),1)"
        )
        if "ggb-embed" not in preview:
            raise FlowError("GeoGebra: edit preview did not render the sandboxed player")
        print("[ok] edit preview renders the GeoGebra worksheet")
        status, raw, _ = fetch_status(op, args.base_url + "/wiki/" + path + "?action=raw")
        if status != 200 or raw.strip() != commands:
            raise FlowError(f"action=raw mismatch ({status}): {raw!r}")
        print("[ok] page view renders the applet + toolbar; action=raw keeps the commands")

        class_id = media_class(op, args.api_url, "geogebra")
        item_id, entity = item_for_title(op, args.api_url, title)
        if item_id is None or entity is None:
            raise FlowError("the page→item hook did not create a sitelinked item")
        label = ((entity.get("labels") or {}).get("en") or {}).get("value", "")
        if label != f"{slug} (GeoGebra)":
            raise FlowError(f"item label is {label!r}, expected {slug + ' (GeoGebra)'!r}")
        if not has_instance_of(entity, class_id):
            raise FlowError(f"item {item_id} is not instance of {class_id}")
        print(f"[ok] item {item_id}: label {label!r}, instance of {class_id}")

        token = csrf_token(op, args.api_url)
        move = api_call(op, args.api_url, {
            "action": "move", "from": title, "to": f"E2E Namespace {stamp} moved",
            "token": token, "format": "json",
        }, post=True)
        error = move.get("error") or {}
        if "geogebra" not in str(error.get("code", "")):
            raise FlowError(f"cross-namespace move was not refused: {move!r}")
        print("[ok] cross-namespace move refused")

        for wikitext, label_ in [
            ("{{#geogebra:}}", "no-page"),
            ("{{#geogebra:Missing " + str(stamp) + "}}", "missing-page"),
            ("{{#geogebra:" + slug + "|bogus=1}}", "bad-arg"),
            ("{{#geogebra:" + slug + "|width=abc}}", "bad-size"),
        ]:
            rendered = parse_render(op, args.api_url, wikitext)
            if not ERROR_RE.search(rendered):
                raise FlowError(
                    f"{{#geogebra:}} did not render an error for {label_}: {rendered[:800]}"
                )
        print("[ok] parser-function error paths render the error span")
    finally:
        if args.keep:
            print(f"[keep] leaving {title} on the instance")
        else:
            delete_page(op, args.api_url, title)
            print("[ok] cleanup: page + item deleted")

    print("geogebra namespace E2E: all checks passed")
    return 0


if __name__ == "__main__":
    try:
        raise SystemExit(main())
    except FlowError as exc:
        print(f"geogebra namespace E2E FAILED: {exc}")
        raise SystemExit(1)
