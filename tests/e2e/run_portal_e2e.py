#!/usr/bin/env python3
"""E2E for the Portal extension (public home, Special:Browse, page icons).

Checks on a live instance:
1. the `Portal` extension is loaded;
2. an anonymous `Special:Browse` root lists unparented categories and hides
   `__HIDDENCAT__` categories;
3. a scratch category hierarchy (root -> child -> article) renders subcategory
   tiles and page cards, with the global search form always at the top;
4. `{{#page-icon:File:...}}` stores `wb_page_icon` on a category page and
   the browse tile renders the image icon;
5. a content page with no explicit icon falls back to the literally first
   `File:` image in the article (`wb_page_icon` page prop + card icon);
6. `{{#portal-home:}}` renders the search bar, the lucky/browse actions and
   the "May we suggest" container;
7. anonymous Vector 2022 starts with Appearance unpinned
   (`vector-feature-appearance-pinned-clientpref-0`), Page tools remains
   accessible in the header dropdown, and the `<html>` carries `wb-anon`;
8. gated namespaces (`RonzzIT:`, `RonzzInt:`) never appear in browse output;
9. cleanup: scratch pages and the uploaded icon are deleted (self-cleaning).

Usage::

    python3 tests/e2e/run_portal_e2e.py \\
        --base-url https://librescience.org \\
        --api-url https://librescience.org/api.php \\
        --user SeedBot --password-file seed/.seedbot.pass [--keep]

Exit code 0 = all checks passed. Requires edit + upload + delete rights.

License: GPL-2.0-or-later
"""

from __future__ import annotations

import argparse
import base64
import http.cookiejar
import json
import re
import time
import urllib.parse
import urllib.request

UA = "ronzz-wikibase-portal-e2e/1.0"

# 1x1 transparent PNG — the dev/CI stack does not enable SVG uploads.
PNG_ICON = base64.b64decode(
    "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII="
)


class FlowError(Exception):
    """Raised when a Portal check fails."""


class HostRewritingRedirect(urllib.request.HTTPRedirectHandler):
    """Keep the path, swap the wiki's canonical host for the base URL host."""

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
            api,
            data=urllib.parse.urlencode(params).encode(),
            headers={"User-Agent": UA},
        )
    else:
        req = urllib.request.Request(
            api + "?" + urllib.parse.urlencode(params),
            headers={"User-Agent": UA},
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
        raise FlowError(f"login failed: {r!r}")


def csrf_token(op, api: str) -> str:
    r = api_call(op, api, {"action": "query", "meta": "tokens", "format": "json"})
    return r["query"]["tokens"]["csrftoken"]


def page_get(op, base: str, path: str) -> str:
    with op.open(base + path, timeout=90) as resp:
        return resp.read().decode("utf-8", "replace")


def rendered_path(title: str) -> str:
    return "/wiki/" + urllib.parse.quote(title.replace(" ", "_"), safe="/:")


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
                               "summary": "Portal E2E cleanup (page→item unlink)",
                               "format": "json"}, post=True)
            api_call(op, api, {"action": "delete", "title": f"Item:{eid}", "token": token,
                               "reason": "Portal E2E cleanup (page→item)", "format": "json"},
                     post=True)


def delete_page(op, api: str, title: str) -> None:
    token = csrf_token(op, api)
    delete_linked_item(op, api, title, token)
    api_call(op, api, {
        "action": "delete", "title": title, "token": token,
        "reason": "Portal E2E cleanup (run_portal_e2e.py)", "format": "json",
    }, post=True)


def api_upload(op, api: str, filename: str, content: bytes, mime: str) -> dict:
    token = csrf_token(op, api)
    boundary = "----ronzzportal" + "".join(str(i) for i in range(12))

    def field(name: str, value: str) -> bytes:
        return (f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"\r\n\r\n'
                f'{value}\r\n').encode()

    body = b""
    body += field("action", "upload")
    body += field("filename", filename)
    body += field("token", token)
    body += field("ignorewarnings", "1")
    body += field("format", "json")
    body += (f'--{boundary}\r\nContent-Disposition: form-data; name="file"; '
             f'filename="{filename}"\r\nContent-Type: {mime}\r\n\r\n').encode()
    body += content
    body += f"\r\n--{boundary}--\r\n".encode()
    req = urllib.request.Request(api, data=body, headers={
        "User-Agent": UA,
        "Content-Type": f"multipart/form-data; boundary={boundary}",
    })
    with op.open(req, timeout=180) as resp:
        return json.load(resp)


def page_icon_prop(op, api: str, title: str) -> str:
    r = api_call(op, api, {
        "action": "query", "titles": title, "prop": "pageprops",
        "ppprop": "wb_page_icon", "format": "json",
    })
    page = next(iter(r["query"]["pages"].values()))
    return str(page.get("pageprops", {}).get("wb_page_icon", ""))


def wait_for_icon_prop(op, api: str, title: str, expected: str, timeout: int = 20) -> str:
    deadline = time.time() + timeout
    last = ""
    while time.time() < deadline:
        last = page_icon_prop(op, api, title)
        if last.lower().replace("_", " ") == expected.lower().replace("_", " "):
            return last
        time.sleep(1)
    raise FlowError(f"{title}: wb_page_icon is {last!r}, expected {expected!r}")


def wait_for_pageprop(op, api: str, title: str, prop: str, timeout: int = 20) -> None:
    deadline = time.time() + timeout
    while time.time() < deadline:
        r = api_call(op, api, {
            "action": "query", "titles": title, "prop": "pageprops",
            "ppprop": prop, "format": "json",
        })
        page = next(iter(r["query"]["pages"].values()))
        if prop in page.get("pageprops", {}):
            return
        time.sleep(1)
    raise FlowError(f"{title}: page property {prop!r} never appeared")



def check_extension(op, api: str) -> None:
    r = api_call(op, api, {
        "action": "query", "meta": "siteinfo", "siprop": "extensions", "format": "json",
    })
    names = [ext.get("name") for ext in r["query"]["extensions"]]
    if "Portal" not in names:
        raise FlowError(f"Portal extension not loaded (siteinfo extensions: {names})")
    print("[ok] Portal extension loaded")


def portal_flow(op, api: str, base: str, keep: bool) -> None:
    anon_op = make_opener(base)
    stamp = int(time.time())
    icon_name = f"Portal E2E Icon {stamp}.png"
    icon_title = f"File:{icon_name}"
    root_cat = f"Portal E2E Root {stamp}"
    child_cat = f"Portal E2E Child {stamp}"
    hidden_cat = f"Portal E2E Hidden {stamp}"
    article = f"Portal E2E Article {stamp}"
    home_page = f"Portal E2E Home {stamp}"
    created_pages: list[str] = []
    uploaded = False

    try:
        uploaded_result = api_upload(op, api, icon_name, PNG_ICON, "image/png")
        if uploaded_result.get("upload", {}).get("result") != "Success":
            raise FlowError(f"icon upload failed: {uploaded_result!r}")
        uploaded = True

        create_page(op, api, f"Category:{root_cat}", "Root category.\n",
                    "Portal E2E scratch (run_portal_e2e.py)")
        created_pages.append(f"Category:{root_cat}")
        create_page(
            op, api, f"Category:{child_cat}",
            f"{{{{#page-icon:{icon_title}}}}}\n[[Category:{root_cat}]]\n",
            "Portal E2E scratch (run_portal_e2e.py)",
        )
        created_pages.append(f"Category:{child_cat}")
        create_page(op, api, f"Category:{hidden_cat}", "__HIDDENCAT__\nHidden root.\n",
                    "Portal E2E scratch (run_portal_e2e.py)")
        created_pages.append(f"Category:{hidden_cat}")
        wait_for_pageprop(op, api, f"Category:{hidden_cat}", "hiddencat")
        create_page(
            op, api, article,
            f"[[{icon_title}|thumb]]\n\nPortal E2E article body.\n"
            f"[[Category:{child_cat}]]\n",
            "Portal E2E scratch (run_portal_e2e.py)",
        )
        created_pages.append(article)
        create_page(op, api, home_page, "{{#portal-home:}}\n",
                    "Portal E2E scratch (run_portal_e2e.py)")
        created_pages.append(home_page)

        # Page icons: explicit File icon on a category, default first image on a page.
        cat_icon = wait_for_icon_prop(op, api, f"Category:{child_cat}", icon_title)
        print(f"[ok] category explicit icon: {cat_icon}")
        page_icon = wait_for_icon_prop(op, api, article, icon_title)
        print(f"[ok] page default first image: {page_icon}")

        # Anonymous root browse.
        root_html = page_get(anon_op, base, "/wiki/Special:Browse")
        if "wb-portal-search" not in root_html or "data-wb-portal-browse=\"root\"" not in root_html:
            raise FlowError("Special:Browse root is missing the search form or root marker")
        if root_cat not in root_html:
            raise FlowError(f"root category {root_cat!r} missing from browse roots")
        if child_cat in root_html:
            raise FlowError(f"child category {child_cat!r} must not be a browse root")
        if hidden_cat in root_html:
            raise FlowError(f"hidden category {hidden_cat!r} leaked into browse roots")
        if "RonzzIT:" in root_html or "RonzzInt:" in root_html:
            raise FlowError("gated namespace title leaked into browse root")
        print("[ok] browse root: search form, roots, hidden + gated excluded")

        # Anonymous category drill-down.
        cat_html = page_get(anon_op, base, rendered_path(f"Special:Browse/{child_cat}"))
        if "data-wb-portal-browse=\"category\"" not in cat_html:
            raise FlowError("category browse view missing category marker")
        if article not in cat_html:
            raise FlowError(f"article {article!r} missing from category browse view")
        if "wb-portal-icon--file" not in cat_html:
            raise FlowError("category/page file icon was not rendered in browse view")
        if root_cat not in cat_html:
            raise FlowError("parent category link missing from category browse view")
        if "wb-portal-search" not in cat_html:
            raise FlowError("search form missing from category browse view")
        print("[ok] browse category: article card, file icon, parent link, search form")

        # Home widget.
        home_html = page_get(anon_op, base, rendered_path(home_page))
        for needle in (
            "wb-portal-home", "wb-portal-home-logo", "wb-portal-home-title",
            "wb-portal-search--home", "wb-portal-button",
            "May we suggest", "data-wb-portal-suggestions",
            "Special:Random", "Special:Browse",
        ):
            if needle not in home_html:
                raise FlowError(f"home page missing {needle!r}")
        print("[ok] portal home: search, lucky/browse actions, suggestions container")

        # Anonymous Vector 2022 defaults + page tools accessible.
        article_html = page_get(anon_op, base, rendered_path(article))
        html_match = re.search(r"<html\b[^>]*>", article_html)
        if html_match is None:
            raise FlowError("anonymous view has no <html> tag")
        html_tag = html_match.group(0)
        if "wb-anon" not in html_tag:
            raise FlowError("anonymous view lacks the wb-anon html class")
        if "vector-feature-appearance-pinned-clientpref-0" not in html_tag:
            raise FlowError("anonymous Appearance is not unpinned by default")
        if 'id="vector-page-tools-dropdown"' not in article_html:
            raise FlowError("Page tools dropdown is not accessible for anonymous readers")
        print("[ok] anonymous Vector: wb-anon, Appearance unpinned, Page tools accessible")

    finally:
        if not keep:
            for title in reversed(created_pages):
                try:
                    delete_page(op, api, title)
                except Exception as exc:  # noqa: BLE001 - best-effort cleanup
                    print(f"[warn] cleanup failed for {title}: {exc}")
            if uploaded:
                try:
                    delete_page(op, api, icon_title)
                except Exception as exc:  # noqa: BLE001
                    print(f"[warn] cleanup failed for {icon_title}: {exc}")


def parse_args() -> argparse.Namespace:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--base-url", default="https://librescience.org")
    parser.add_argument("--api-url", default="https://librescience.org/api.php")
    parser.add_argument("--user")
    parser.add_argument("--password-file")
    parser.add_argument("--keep", action="store_true")
    return parser.parse_args()


def main() -> int:
    args = parse_args()
    if not args.user or not args.password_file:
        print("run_portal_e2e.py: --user and --password-file are required", flush=True)
        return 2
    with open(args.password_file, encoding="utf-8") as handle:
        password = handle.read().strip()
    op = make_opener(args.base_url)
    login(op, args.api_url, args.user, password)
    try:
        check_extension(op, args.api_url)
        portal_flow(op, args.api_url, args.base_url, args.keep)
    except FlowError as exc:
        print(f"FAIL: {exc}", flush=True)
        return 1
    print("[ok] Portal E2E passed")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
