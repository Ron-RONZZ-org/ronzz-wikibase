#!/usr/bin/env python3
"""E2E for the vendored LabeledSectionTransclusion extension.

Checks the named-section transclusion contract on a live instance:

1. `LabeledSectionTransclusion` is loaded (siteinfo),
2. `<lstsection begin=… />` … `<lstsection end=… />` markers render nothing on
   the source page (the `<lstsection>` noop tag), while an HTML5
   `<section>…</section>` element passes through untouched (the upstream
   `<section>` tag hook would swallow it — Portal home regression),
3. `{{#lst:Page|label}}` transcludes ONLY the labelled span,
4. `{{#lsth:Page|Heading}}` transcludes the content of a heading section,
5. `{{#lstx:Page|label|replacement}}` transcludes the page minus the named
   section, with the replacement text in its place,
6. the LLM-context URL (`?action=raw&templates=expand`) expands `#lst` at
   parse time (parser functions expand in the raw endpoint),
7. cleanup: every scratch page is deleted (self-cleaning).

Usage::

    python3 tests/e2e/run_lst_e2e.py \\
        --base-url https://librescience.org \\
        --api-url https://librescience.org/api.php \\
        --user SeedBot --password-file seed/.seedbot.pass \\
        [--keep]

Exit code 0 = all checks passed. Requires a user with edit + delete rights
(SeedBot / CIAdmin).

License: GPL-2.0-or-later
"""

from __future__ import annotations

import argparse
import http.cookiejar
import json
import time
import urllib.parse
import urllib.request

UA = "ronzz-wikibase-lst-e2e/1.0"

# Scratch pages live under the editing user's userspace.
API_USER = ""


class FlowError(Exception):
    """Raised when a LabeledSectionTransclusion check fails."""


class HostRewritingRedirect(urllib.request.HTTPRedirectHandler):
    """Rewrites redirect targets to the base URL's host.

    MediaWiki redirects (login, post-PRG) use the wiki's canonical
    $wgServer — on a docker stack an internal container hostname the runner
    cannot resolve. Keep the path, swap the host back to the base URL.
    """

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


def check_extension(op, api: str) -> None:
    r = api_call(op, api, {
        "action": "query", "meta": "siteinfo", "siprop": "extensions", "format": "json",
    })
    names = {e.get("name") for e in r["query"]["extensions"]}
    if "LabeledSectionTransclusion" not in names:
        raise FlowError("siteinfo does not list LabeledSectionTransclusion "
                        "(extension not loaded?)")
    print("[ok] siteinfo lists LabeledSectionTransclusion")


def parse_html(op, api: str, page: str) -> str:
    r = api_call(op, api, {
        "action": "parse", "page": page, "prop": "text",
        "format": "json", "disablelimitreport": "1",
    })
    if "error" in r:
        raise FlowError(f"parse of {page} failed: {r['error']}")
    return r["parse"]["text"]["*"]


def edit_page(op, api: str, title: str, text: str, token: str, summary: str) -> None:
    r = api_call(op, api, {
        "action": "edit", "title": title, "text": text, "token": token,
        "summary": summary, "format": "json",
    }, post=True)
    if r.get("edit", {}).get("result") != "Success":
        raise FlowError(f"edit of {title} failed: {r!r}")


def lst_flow(op, api: str, base: str, keep: bool) -> None:
    stamp = int(time.time())
    source = f"User:{API_USER}/LST E2E Source {stamp}"
    target = f"User:{API_USER}/LST E2E Target {stamp}"

    source_text = """LST E2E source page.

<section class="wb-lst-e2e-html5" data-wb-lst-e2e="1">HTML5-SECTION-BODY</section>

BEFORE-ALPHA
<lstsection begin=alpha />ALPHA-BODY<lstsection end=alpha />
AFTER-ALPHA

== Beta ==
BETA-BODY

== Gamma ==
GAMMA-BODY
"""
    target_text = (
        "LST E2E target page.\n\n"
        f"LST-ALPHA: {{{{#lst:{source}|alpha}}}}\n\n"
        f"LSTH-BETA:\n{{{{#lsth:{source}|Beta}}}}\n\n"
        f"LSTX-ALPHA: {{{{#lstx:{source}|alpha|REPLACED-NOTE}}}}\n"
    )

    token = csrf_token(op, api)
    edit_page(op, api, source, source_text, token, "LST E2E scratch source (run_lst_e2e.py)")
    edit_page(op, api, target, target_text, token, "LST E2E scratch target (run_lst_e2e.py)")

    try:
        # 1. The <lstsection> markers render nothing on the source page, and a
        #    plain HTML5 <section> element is NOT swallowed by the marker tag.
        source_html = parse_html(op, api, source)
        for word in ("HTML5-SECTION-BODY", "BEFORE-ALPHA", "ALPHA-BODY", "AFTER-ALPHA", "BETA-BODY"):
            if word not in source_html:
                raise FlowError(f"source page lost its text {word!r}")
        if "wb-lst-e2e-html5" not in source_html or 'data-wb-lst-e2e="1"' not in source_html:
            raise FlowError("HTML5 <section> element was swallowed (tag hook collision)")
        if "begin=" in source_html or "end=" in source_html or "<lstsection" in source_html:
            raise FlowError("source page rendered the raw <lstsection> markers "
                            "(the <lstsection> noop tag did not swallow them)")
        print("[ok] <lstsection> markers render nothing; HTML5 <section> passes through")

        # 2. Target: #lst = alpha span only; #lsth = heading + section;
        #    #lstx = the page minus the named section, replacement substituted.
        target_html = parse_html(op, api, target)
        lst_part = target_html.split("LST-ALPHA:")[1].split("LSTH-BETA:")[0]
        if "ALPHA-BODY" not in lst_part:
            raise FlowError("{{#lst:…|alpha}} output lacks the labelled span text")
        if "BEFORE-ALPHA" in lst_part or "AFTER-ALPHA" in lst_part:
            raise FlowError("{{#lst:…|alpha}} pulled text outside the labelled span")
        lsth_part = target_html.split("LSTH-BETA:")[1].split("LSTX-ALPHA:")[0]
        if "BETA-BODY" not in lsth_part:
            raise FlowError("{{#lsth:…|Beta}} did not transclude the heading section")
        if "GAMMA-BODY" in lsth_part:
            raise FlowError("{{#lsth:…|Beta}} leaked the next section")
        lstx_part = target_html.split("LSTX-ALPHA:")[1]
        if "ALPHA-BODY" in lstx_part:
            raise FlowError("{{#lstx:…|alpha|REPLACED-NOTE}} did not exclude the alpha section")
        if "REPLACED-NOTE" not in lstx_part:
            raise FlowError("{{#lstx:…|alpha|REPLACED-NOTE}} lacks the replacement text")
        if "BEFORE-ALPHA" not in lstx_part or "AFTER-ALPHA" not in lstx_part:
            raise FlowError("{{#lstx:…|alpha|REPLACED-NOTE}} dropped text outside the section")
        print("[ok] #lst (labelled span), #lsth (heading section), #lstx (exclusion + replacement)")

        # 3. The LLM-context URL expands the parser function.
        url = base + "/wiki/" + urllib.parse.quote(target.replace(" ", "_")) + "?action=raw&templates=expand"
        req = urllib.request.Request(url, headers={"User-Agent": UA})
        with op.open(req, timeout=90) as resp:
            raw = resp.read().decode("utf-8", "replace")
        if "ALPHA-BODY" not in raw:
            raise FlowError("?action=raw&templates=expand did not expand {{#lst:}}")
        print("[ok] LLM-context URL expands {{#lst:}}")
    finally:
        if keep:
            print(f"[keep] leaving {source} and {target} on the instance")
        else:
            token = csrf_token(op, api)
            for title in (target, source):
                try:
                    api_call(op, api, {"action": "delete", "title": title, "token": token,
                                       "reason": "LST E2E cleanup (run_lst_e2e.py)",
                                       "format": "json"}, post=True)
                except Exception as exc:  # noqa: BLE001 — best-effort cleanup
                    print(f"[warn] cleanup of {title} failed: {exc}")
            print("[ok] cleanup: scratch pages deleted")


def main() -> int:
    global API_USER
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument("--base-url", required=True)
    ap.add_argument("--api-url", required=True)
    ap.add_argument("--user", required=True)
    ap.add_argument("--password-file", required=True)
    ap.add_argument("--keep", action="store_true", help="keep scratch pages")
    args = ap.parse_args()
    API_USER = args.user

    with open(args.password_file, encoding="utf-8") as fh:
        password = fh.read().strip()

    op = make_opener(args.base_url)
    login(op, args.api_url, args.user, password)
    check_extension(op, args.api_url)
    lst_flow(op, args.api_url, args.base_url, args.keep)
    print("LabeledSectionTransclusion E2E: all checks passed")
    return 0


if __name__ == "__main__":
    try:
        raise SystemExit(main())
    except FlowError as exc:
        print(f"LabeledSectionTransclusion E2E FAILED: {exc}")
        raise SystemExit(1)
