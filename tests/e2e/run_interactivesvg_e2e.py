#!/usr/bin/env python3
"""E2E for the InteractiveSvg extension ({{#interactive-svg:}}).

Checks the server-side contract of an interactive SVG embed on a live
instance:

1. the `InteractiveSvg` extension is loaded (siteinfo),
2. an SVG uploads and is typed `image/svg+xml`,
3. a page embedding `{{#interactive-svg:Name.svg|123px|left|Caption}}`
   renders the container with the alignment class, width style/attribute,
   the File: data attribute, the warning note and the caption row
   (parsed caption + "Open full size" in a new tab + "File page"),
4. the default embed `{{#interactive-svg:Name.svg}}` is centred with no
   width attribute,
5. the parsed page loads the `ext.interactiveSvg` module and the
   `ext.interactiveSvg.styles` style module,
6. the parser errors (no file, bad title, missing file, size over the cap)
   render an error notice instead of an embed,
7. the raw SVG is served at the versioned data-isvg-src URL (the file URL
   with `?_=<timestamp>`, what the module fetches) and through
   Special:Redirect/file,
8. the File: page exports `wbFileIsInteractiveSvg` (true for the hotspot
   figure, false for a plain SVG) so "Copy internal embed code" emits
   `{{#interactive-svg:…}}` only for interactive figures, and the filepage
   module carries the interactive snippet construction,
9. cleanup: the scratch page and the uploaded files are deleted
   (self-cleaning).

Usage::

    python3 tests/e2e/run_interactivesvg_e2e.py \\
        --base-url https://librescience.org \\
        --api-url https://librescience.org/api.php \\
        --user SeedBot --password-file seed/.seedbot.pass \\
        [--keep]

Exit code 0 = all checks passed. Requires a user with upload + edit + delete
rights (SeedBot / CIAdmin).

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

UA = "ronzz-wikibase-interactivesvg-e2e/1.0"

# A minimal figure carrying the documented inkscape:label contract.
SVG_CONTENT = (
    '<svg xmlns="http://www.w3.org/2000/svg"'
    ' xmlns:inkscape="http://www.inkscape.org/namespaces/inkscape"'
    ' width="120" height="80" viewBox="0 0 120 80">'
    '<g inkscape:label="hotspot-a"><circle cx="60" cy="40" r="12" fill="#36c"/></g>'
    '<g inkscape:label="bubble-a" style="opacity:0">'
    '<rect x="10" y="10" width="60" height="20" fill="#fff"/>'
    '<text x="14" y="24">A</text></g>'
    '</svg>'
)

# A plain SVG with no hotspot labels: not an interactive figure.
PLAIN_SVG_CONTENT = (
    '<svg xmlns="http://www.w3.org/2000/svg" width="40" height="40">'
    '<rect width="40" height="40" fill="#ccc"/></svg>'
)


class FlowError(Exception):
    """Raised when an InteractiveSvg check fails."""


class HostRewritingRedirect(urllib.request.HTTPRedirectHandler):
    """Rewrites redirect targets to the base URL's host (dev-stack $wgServer
    is the internal container hostname the runner cannot resolve)."""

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


def page_get(op, base: str, path: str) -> str:
    with op.open(base + path, timeout=90) as resp:
        return resp.read().decode("utf-8", "replace")


def create_page(op, api: str, title: str, text: str) -> None:
    token = csrf_token(op, api)
    r = api_call(op, api, {
        "action": "edit", "title": title, "text": text, "token": token,
        "summary": "InteractiveSvg E2E scratch (run_interactivesvg_e2e.py)", "format": "json",
    }, post=True)
    if r.get("edit", {}).get("result") != "Success":
        raise FlowError(f"creation of {title} failed: {r!r}")


def delete_linked_item(op, api: str, title: str, token: str) -> None:
    """Deletes the item the page→item hook auto-created for a page."""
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


def delete_page(op, api: str, title: str) -> None:
    token = csrf_token(op, api)
    delete_linked_item(op, api, title, token)
    api_call(op, api, {
        "action": "delete", "title": title, "token": token,
        "reason": "InteractiveSvg E2E cleanup (run_interactivesvg_e2e.py)", "format": "json",
    }, post=True)


def api_upload(op, api: str, filename: str, content: bytes) -> dict:
    """POST action=upload with the file as multipart/form-data."""
    token = csrf_token(op, api)
    boundary = "----ronzzisvg" + "".join(str(i) for i in range(12))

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
             f'filename="{filename}"\r\nContent-Type: image/svg+xml\r\n\r\n').encode()
    body += content
    body += f"\r\n--{boundary}--\r\n".encode()

    req = urllib.request.Request(api, data=body, headers={
        "User-Agent": UA,
        "Content-Type": f"multipart/form-data; boundary={boundary}",
    })
    with op.open(req, timeout=180) as resp:
        return json.load(resp)


def check_siteinfo(op, api: str) -> None:
    r = api_call(op, api, {
        "action": "query", "meta": "siteinfo", "siprop": "extensions", "format": "json",
    })
    extensions = [ext.get("name") for ext in r["query"]["extensions"]]
    if "InteractiveSvg" not in extensions:
        raise FlowError(f"InteractiveSvg extension not loaded (siteinfo extensions: {extensions})")
    print("[ok] InteractiveSvg loaded")


def file_info(op, api: str, title: str) -> dict:
    r = api_call(op, api, {
        "action": "query", "titles": title, "prop": "imageinfo",
        "iiprop": "url|mime|size", "format": "json",
    })
    pages = r["query"]["pages"]
    page = next(iter(pages.values()))
    info = page.get("imageinfo")
    if not info:
        raise FlowError(f"no imageinfo for {title}: {r!r}")
    return info[0]


def rendered_path(title: str) -> str:
    return "/wiki/" + urllib.parse.quote(title.replace(" ", "_"), safe="/:")


def parse_text(op, api: str, text: str) -> str:
    r = api_call(op, api, {
        "action": "parse", "text": text, "contentmodel": "wikitext",
        "prop": "text", "format": "json",
    }, post=True)
    if "error" in r:
        raise FlowError(f"parse failed: {r['error']!r}")
    return r["parse"]["text"]["*"]


def parse_config(op, api: str, text: str) -> dict:
    r = api_call(op, api, {
        "action": "parse", "text": text, "contentmodel": "wikitext",
        "prop": "jsconfigvars", "format": "json",
    }, post=True)
    if "error" in r:
        raise FlowError(f"parse jsconfigvars failed: {r['error']!r}")
    return r["parse"].get("jsconfigvars", {})


def assert_embed(body: str, file_name: str) -> None:
    if 'class="interactive-svg isvg-align-left"' not in body:
        raise FlowError(f"left-aligned embed missing: {body[:600]!r}")
    if f'data-interactive-svg="File:{file_name}"' not in body:
        raise FlowError(f"data-interactive-svg attribute missing: {body[:600]!r}")
    if not re.search(r'data-isvg-src="[^"]*\.svg\?_=\d{14}"', body):
        raise FlowError(f"versioned data-isvg-src attribute missing: {body[:800]!r}")
    if 'data-isvg-width="123"' not in body or 'style="width: 123px;"' not in body:
        raise FlowError(f"width attribute/style missing: {body[:600]!r}")
    if not re.search(r'<span class="isvg-warning" role="note">[^<]+</span>', body):
        raise FlowError(f"warning note missing: {body[:600]!r}")
    if 'class="isvg-caption-text"' not in body:
        raise FlowError(f"caption text wrapper missing: {body[:600]!r}")
    if 'href="/wiki/Main_Page"' not in body or ">caption link<" not in body:
        raise FlowError(f"caption wikitext was not parsed as a link: {body[:800]!r}")
    if 'class="isvg-caption-fullsize"' not in body:
        raise FlowError(f"Open full size link missing: {body[:800]!r}")
    if 'target="_blank" rel="nofollow noopener noreferrer"' not in body:
        raise FlowError(f"Open full size link is not a safe new-tab link: {body[:800]!r}")
    if 'class="isvg-caption-filepage"' not in body:
        raise FlowError(f"File page link missing: {body[:800]!r}")
    if not re.search(r'class="isvg-caption-filepage"\s+href="[^"]*/wiki/File:', body):
        raise FlowError(f"File page link does not target the File: page: {body[:800]!r}")
    if not re.search(r'class="isvg-caption-fullsize"\s+href="[^"]*\.svg[^"]*"', body):
        raise FlowError(f"Open full size link does not target the raw SVG: {body[:800]!r}")
    print("[ok] captioned left/width embed markup")


def assert_default_embed(body: str) -> None:
    if 'class="interactive-svg isvg-align-center"' not in body:
        raise FlowError(f"default centred embed missing: {body[:600]!r}")
    # Only one embed in the page carries the width attribute.
    if body.count('data-isvg-width="') != 1:
        raise FlowError(f"unexpected data-isvg-width occurrences: {body[:600]!r}")
    if body.count('class="isvg-caption-text"') != 1:
        raise FlowError("the default embed should have no caption text wrapper")
    print("[ok] default centred embed (no width, no caption)")


def assert_errors(op, api: str, file_name: str, stamp: int) -> None:
    # Message text is localized (the CI stack and production use fr as site
    # language), so assert the error markup and the argument echoed in it —
    # not the English wording.
    error_cases = [
        ("{{#interactive-svg:}}", None),
        (f"{{{{#interactive-svg:Missing-SVG-{stamp}.svg}}}}", f"Missing-SVG-{stamp}.svg"),
        ("{{#interactive-svg:Template:Nope}}", "Template:Nope"),
        (f"{{{{#interactive-svg:{file_name}|5000px}}}}", "5000px"),
    ]
    for text, echo in error_cases:
        body = parse_text(op, api, text)
        if "isvg-embed-error" not in body:
            raise FlowError(f"expected an isvg-embed-error for {text!r}: {body[:600]!r}")
        if 'class="interactive-svg' in body:
            raise FlowError(f"error input {text!r} still rendered an embed: {body[:600]!r}")
        if echo is not None and echo not in body:
            raise FlowError(f"error for {text!r} does not name {echo!r}: {body[:600]!r}")
    success = parse_text(op, api, f"{{{{#interactive-svg:{file_name}|left|4000px|A caption}}}}")
    if "isvg-align-left" not in success or "data-isvg-width=\"4000\"" not in success:
        raise FlowError(f"the max-width boundary did not render: {success[:600]!r}")
    print("[ok] parser error paths + max-width boundary")


def flow(op, api: str, base: str, keep: bool) -> None:
    stamp = int(time.time())
    file_name = f"InteractiveSvg E2E {stamp}.svg"
    file_title = f"File:{file_name}"
    plain_name = f"InteractiveSvg Plain E2E {stamp}.svg"
    plain_title = f"File:{plain_name}"
    page_title = f"InteractiveSvg E2E {stamp}"
    created: list[str] = []
    uploaded: list[str] = []

    try:
        up = api_upload(op, api, file_name, SVG_CONTENT.encode("utf-8"))
        if up.get("upload", {}).get("result") != "Success":
            raise FlowError(f"upload failed: {up!r}")
        uploaded.append(file_title)
        print(f"[ok] uploaded {file_title}")
        up_plain = api_upload(op, api, plain_name, PLAIN_SVG_CONTENT.encode("utf-8"))
        if up_plain.get("upload", {}).get("result") != "Success":
            raise FlowError(f"plain SVG upload failed: {up_plain!r}")
        uploaded.append(plain_title)

        # File: page embed-code detection: interactive for the hotspot figure,
        # non-interactive for the plain one.
        interactive_file = page_get(op, base, rendered_path(file_title))
        if '"wbFileIsInteractiveSvg":true' not in interactive_file:
            raise FlowError("interactive SVG File page missing wbFileIsInteractiveSvg=true")
        if "ext.embeddableContent.filepage" not in interactive_file:
            raise FlowError("interactive SVG File page does not load ext.embeddableContent.filepage")
        plain_file = page_get(op, base, rendered_path(plain_title))
        if '"wbFileIsInteractiveSvg":false' not in plain_file:
            raise FlowError("plain SVG File page missing wbFileIsInteractiveSvg=false")
        filepage_module = page_get(
            op, base,
            "/load.php?modules=ext.embeddableContent.filepage&lang=en&skin=vector&debug=true"
        )
        if "#interactive-svg:" not in filepage_module:
            raise FlowError("filepage module lacks the interactive embed snippet construction")
        print("[ok] File: page marks interactive vs plain SVG and switches the embed snippet")

        info = file_info(op, api, file_title)
        if info.get("mime") != "image/svg+xml":
            raise FlowError(f"wrong MIME for {file_title}: {info.get('mime')!r} "
                            "(expected image/svg+xml)")

        # The legacy unversioned path still serves the raw SVG via Special:Redirect/file.
        raw = page_get(
            op, base,
            "/wiki/Special:Redirect/file/" + urllib.parse.quote(file_name.replace(" ", "_"))
        )
        if "hotspot-a" not in raw or "bubble-a" not in raw:
            raise FlowError(f"raw SVG via Special:Redirect/file lost its labels: {raw[:200]!r}")
        print("[ok] raw SVG served via Special:Redirect/file")

        wikitext = (
            "InteractiveSvg E2E scratch.\n\n"
            f"{{{{#interactive-svg:{file_name}|123px|left|A [[Main Page|caption link]]}}}}\n\n"
            f"{{{{#interactive-svg:{file_name}}}}}\n"
        )
        create_page(op, api, page_title, wikitext)
        created.append(page_title)
        body = page_get(op, base, rendered_path(page_title))
        assert_embed(body, file_name)
        assert_default_embed(body)
        m = re.search(r'data-isvg-src="([^"]+)"', body)
        src = m.group(1).replace("&amp;", "&")
        parsed_src = urllib.parse.urlparse(src)
        versioned = page_get(op, base, parsed_src.path + "?" + parsed_src.query)
        if "hotspot-a" not in versioned or "bubble-a" not in versioned:
            raise FlowError(f"versioned data-isvg-src lost its labels: {versioned[:200]!r}")
        print("[ok] versioned data-isvg-src serves the current SVG")
        if "ext.interactiveSvg" not in body:
            raise FlowError("the page does not load the ext.interactiveSvg module")
        if "ext.interactiveSvg.styles" not in body:
            raise FlowError("the page does not load the ext.interactiveSvg.styles module")
        config = parse_config(op, api, f"{{{{#interactive-svg:{file_name}}}}}")
        if "wgInteractiveSvgAllowlist" not in config or "wgInteractiveSvgPathRestrictions" not in config:
            raise FlowError(f"InteractiveSvg URL policy config is not exported: {sorted(config)}")
        if not isinstance(config["wgInteractiveSvgAllowlist"], list) or not isinstance(
            config["wgInteractiveSvgPathRestrictions"], list
        ):
            raise FlowError(f"InteractiveSvg URL policy config should be lists: {config!r}")
        print("[ok] ResourceLoader modules + URL policy config queued")

        assert_errors(op, api, file_name, stamp)
    finally:
        if keep:
            print(f"[keep] leaving {len(created)} scratch page(s) + {', '.join(uploaded)}")
        else:
            for page in reversed(created):
                try:
                    delete_page(op, api, page)
                except Exception as exc:  # noqa: BLE001 — best-effort cleanup
                    print(f"[warn] cleanup of {page} failed: {exc}")
            for title in uploaded:
                try:
                    delete_page(op, api, title)
                except Exception as exc:  # noqa: BLE001
                    print(f"[warn] cleanup of {title} failed: {exc}")
            print(f"[ok] cleanup: {len(created)} page(s) + {len(uploaded)} file(s) deleted")


def main() -> int:
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument("--base-url", required=True)
    ap.add_argument("--api-url", required=True)
    ap.add_argument("--user", required=True)
    ap.add_argument("--password-file", required=True)
    ap.add_argument("--keep", action="store_true", help="keep the scratch page + file")
    args = ap.parse_args()

    with open(args.password_file, encoding="utf-8") as fh:
        password = fh.read().strip()

    op = make_opener(args.base_url)
    login(op, args.api_url, args.user, password)
    check_siteinfo(op, args.api_url)
    flow(op, args.api_url, args.base_url, args.keep)
    print("interactivesvg E2E: all checks passed")
    return 0


if __name__ == "__main__":
    try:
        raise SystemExit(main())
    except FlowError as exc:
        print(f"interactivesvg E2E FAILED: {exc}")
        raise SystemExit(1)
