#!/usr/bin/env python3
"""MoveCategory E2E: preview -> confirm -> queued rewrites -> status page.

Runs against the dev/CI wiki with the MoveCategory schema installed. The
script creates a category page, a member page with a sort key, and a
template containing a category link; it exercises the real Special:MoveCategory
form (preview + confirm), waits for the job runner, checks the moved category,
rewritten wikitext, no redirect, and the batch status page, then cleans up.

Usage::

    python3 tests/e2e/run_movecategory_e2e.py \\
        --base-url http://127.0.0.1:8082 --api-url http://127.0.0.1:8082/api.php \\
        --user CIAdmin --password-file /tmp/e2e-pass
"""

from __future__ import annotations

import argparse
import http.cookiejar
import json
import re
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from html.parser import HTMLParser
from pathlib import Path

UA = "ronzz-wikibase-movecategory-e2e/1.0"


class E2EError(RuntimeError):
    pass


class InputCollector(HTMLParser):
    def __init__(self) -> None:
        super().__init__()
        self.inputs: list[dict[str, str | None]] = []

    def handle_starttag(self, tag: str, attrs: list[tuple[str, str | None]]) -> None:
        if tag == "input":
            self.inputs.append(dict(attrs))


class HostRewritingRedirect(urllib.request.HTTPRedirectHandler):
    """MediaWiki builds absolute redirects from $wgServer (http://wikibase in the
    CI stack); point them at --base-url so the test can follow them from outside
    the compose network."""

    def __init__(self, base_url: str) -> None:
        super().__init__()
        self.base = urllib.parse.urlparse(base_url)

    def redirect_request(self, req, fp, code, msg, headers, newurl):
        u = urllib.parse.urlparse(newurl)
        if u.hostname and u.hostname != self.base.hostname:
            u = u._replace(netloc=self.base.netloc, scheme=self.base.scheme)
            newurl = urllib.parse.urlunparse(u)
        return super().redirect_request(req, fp, code, msg, headers, newurl)


def opener(base_url: str) -> urllib.request.OpenerDirector:
    jar = http.cookiejar.CookieJar()
    return urllib.request.build_opener(
        urllib.request.HTTPCookieProcessor(jar),
        HostRewritingRedirect(base_url),
    )


def api_call(op, api: str, params: dict, post: bool = False) -> dict:
    data = urllib.parse.urlencode(params, doseq=True).encode()
    if post:
        req = urllib.request.Request(api, data=data, headers={"User-Agent": UA})
    else:
        url = api + "?" + data.decode()
        req = urllib.request.Request(url, headers={"User-Agent": UA})
    with op.open(req, timeout=120) as response:
        payload = json.load(response)
    if "error" in payload:
        raise E2EError(f"API error for {params.get('action')}: {payload['error']}")
    return payload


def login(op, api: str, user: str, password: str) -> str:
    token = api_call(op, api, {"action": "query", "meta": "tokens", "type": "login", "format": "json"})
    result = api_call(op, api, {
        "action": "login",
        "lgname": user,
        "lgpassword": password,
        "lgtoken": token["query"]["tokens"]["logintoken"],
        "format": "json",
    }, post=True)
    if result.get("login", {}).get("result") != "Success":
        raise E2EError(f"login failed: {result.get('login', {})}")
    return csrf(op, api)


def csrf(op, api: str) -> str:
    token = api_call(op, api, {"action": "query", "meta": "tokens", "format": "json"})
    return token["query"]["tokens"]["csrftoken"]


def edit_page(op, api: str, token: str, title: str, text: str, create: bool = False) -> None:
    params = {"action": "edit", "title": title, "text": text, "token": token, "format": "json"}
    if create:
        params["createonly"] = "1"
    api_call(op, api, params, post=True)


def page_text(op, api: str, title: str) -> str | None:
    result = api_call(op, api, {
        "action": "query", "titles": title, "prop": "revisions",
        "rvslots": "main", "rvprop": "content", "format": "json",
    })
    pages = result.get("query", {}).get("pages", {})
    for page in pages.values():
        if "missing" in page:
            return None
        revisions = page.get("revisions") or []
        if not revisions:
            return None
        return revisions[0]["slots"]["main"]["*"]
    return None


def delete_page(op, api: str, token: str, title: str) -> None:
    try:
        api_call(op, api, {
            "action": "delete", "title": title, "token": token, "format": "json",
        }, post=True)
    except E2EError as exc:
        print(f"  cleanup warning for {title}: {exc}")


def html_request(op, url: str, data: dict | None = None) -> tuple[str, str]:
    if data is not None:
        body = urllib.parse.urlencode(data, doseq=True).encode()
        req = urllib.request.Request(url, data=body, headers={"User-Agent": UA})
    else:
        req = urllib.request.Request(url, headers={"User-Agent": UA})
    try:
        with op.open(req, timeout=120) as response:
            return response.geturl(), response.read().decode("utf-8", "replace")
    except urllib.error.HTTPError as exc:
        body = exc.read().decode("utf-8", "replace")
        raise E2EError(f"HTTP {exc.code} for {url}: {body[:500]}") from exc


def parse_inputs(html: str) -> list[dict[str, str | None]]:
    parser = InputCollector()
    parser.feed(html)
    return parser.inputs


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--base-url", required=True)
    parser.add_argument("--api-url", required=True)
    parser.add_argument("--user", required=True)
    parser.add_argument("--password-file", required=True)
    args = parser.parse_args()
    password = Path(args.password_file).read_text(encoding="utf-8").strip()
    op = opener(args.base_url)
    token = login(op, args.api_url, args.user, password)
    base = args.base_url.rstrip("/")
    suffix = str(int(time.time() * 1000))
    old = f"MoveCat E2E old {suffix}"
    new = f"MoveCat E2E new {suffix}"
    old_title = f"Category:{old}"
    new_title = f"Category:{new}"
    member_title = f"MoveCat E2E member {suffix}"
    template_title = f"Template:MoveCat E2E tpl {suffix}"
    created: list[str] = []
    try:
        edit_page(op, args.api_url, token, old_title, "Old category page.", create=True)
        created.append(old_title)
        edit_page(op, args.api_url, token, member_title,
                  f"Member page with a sort key.\n\n[[Category:{old}|Sort key]]", create=True)
        created.append(member_title)
        edit_page(op, args.api_url, token, template_title,
                  f"[[Category:{old}]]", create=True)
        created.append(template_title)

        form_url = f"{base}/wiki/Special:MoveCategory"
        _, form_html = html_request(op, form_url)
        inputs = parse_inputs(form_html)
        has_template_default = any(
            inp.get("name") == "wpNamespaces[]" and inp.get("value") == "10" and
            "checked" in inp
            for inp in inputs
        )
        if not has_template_default:
            raise E2EError("Special:MoveCategory does not check Template: by default")

        common = [
            ("title", "Special:MoveCategory"),
            ("wpEditToken", token),
            ("wpFrom", old_title),
            ("wpTo", new_title),
            ("wpReason", f"Move E2E category to {new}"),
            ("wpNamespaces[]", "0"),
            ("wpNamespaces[]", "10"),
            ("wpNamespaces[]", "14"),
        ]
        _, preview_html = html_request(op, form_url, common + [("wpAction", "preview")])
        if member_title not in preview_html or template_title not in preview_html:
            raise E2EError("preview did not list the member and template pages")
        preview_inputs = parse_inputs(preview_html)
        hashes = [
            inp.get("value") for inp in preview_inputs
            if inp.get("name") == "wpPreviewHash" and inp.get("value")
        ]
        if not hashes:
            raise E2EError("preview did not render the confirmation form/hash")
        preview_hash = str(hashes[0])

        final_url, confirm_html = html_request(op, form_url, common + [
            ("wpAction", "confirm"),
            ("wpPreviewHash", preview_hash),
            ("wpConfirm", "1"),
        ])
        batch_match = re.search(r"Special:MoveCategory/(\d+)", final_url)
        if not batch_match:
            raise E2EError(f"confirm did not redirect to a batch status page: {final_url}")
        batch_id = int(batch_match.group(1))
        if "data-movecategory-active" not in confirm_html:
            raise E2EError("confirm response is not the MoveCategory status page")

        deadline = time.time() + 120
        member_text = template_text = None
        while time.time() < deadline:
            member_text = page_text(op, args.api_url, member_title)
            template_text = page_text(op, args.api_url, template_title)
            if member_text and template_text and f"Category:{new}" in member_text \
                    and f"Category:{new}" in template_text:
                break
            time.sleep(2)
        else:
            raise E2EError(f"jobs did not rewrite pages in time: member={member_text!r} tpl={template_text!r}")
        if f"[[Category:{new}|Sort key]]" not in member_text:
            raise E2EError(f"member sort key was not preserved: {member_text!r}")
        if f"[[Category:{new}]]" not in template_text:
            raise E2EError(f"template category link not rewritten: {template_text!r}")

        if page_text(op, args.api_url, old_title) is not None:
            raise E2EError("old category page still exists (redirect was left)")
        target_text = page_text(op, args.api_url, new_title)
        if (target_text or "").strip() != "Old category page.":
            raise E2EError(f"target category page content wrong: {target_text!r}")

        deadline = time.time() + 60
        status_html = ""
        while time.time() < deadline:
            _, status_html = html_request(op, f"{base}/wiki/Special:MoveCategory/{batch_id}")
            if 'data-movecategory-active="0"' in status_html:
                break
            time.sleep(2)
        else:
            raise E2EError("batch status page never became inactive")
        if member_title not in status_html or template_title not in status_html:
            raise E2EError("batch status page does not list its items")
        print("[ok] Special:MoveCategory preview, no-redirect move, template + sort-key rewrite, status page")
        return 0
    finally:
        # New category page and template/member pages; old title is deleted only if
        # a failed run left it behind.
        for title in [new_title, member_title, template_title, old_title]:
            delete_page(op, args.api_url, token, title)


if __name__ == "__main__":
    try:
        sys.exit(main())
    except E2EError as exc:
        print(f"[FAIL] {exc}", file=sys.stderr)
        sys.exit(1)
