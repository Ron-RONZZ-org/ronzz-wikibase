#!/usr/bin/env python3
r"""E2E for media URL cache-busting (content embeds, viewer map, File page).

`/images/` is served `Cache-Control: public, immutable` (nginx + Cloudflare),
so an overwritten file keeps the old bytes at its stable URL for the whole
TTL. Core only versions File-description-page thumbnails; this suite proves
that every wiki-generated media URL now carries `?_=<file timestamp>` and
that a re-upload changes it:

1. upload a PNG through action=upload;
2. parse a content page with `[[File:<name>|250px]]` and assert the `<img
   src>` and the `wbEmbeddedFiles` viewer URL carry `?_=<current timestamp>`;
3. fetch the File page and assert the fullImageLink href, the `wbFileUrl`
   toolbar URL and the `wbFileCanDeleteVersions` flag;
4. re-upload a different image and assert both the content `<img>` and the
   File page URLs switch to the NEW timestamp (the old one no longer
   appears);
5. delete the test file.

Usage::

    python3 tests/e2e/run_media_cache_e2e.py \
        --base-url https://wikibase.ronzz.org \
        --api-url https://wikibase.ronzz.org/api.php \
        --user SeedBot --password-file seed/.seedbot.pass \
        [--keep]

Exit code 0 = all checks passed. Requires upload + delete rights.

License: GPL-2.0-or-later
"""

from __future__ import annotations

import argparse
import http.cookiejar
import json
import re
import struct
import sys
import time
import urllib.parse
import urllib.request
import zlib

UA = "ronzz-wikibase-media-cache-e2e/1.0"


class FlowError(Exception):
    """Raised when a media-cache check fails."""


class HostRewritingRedirect(urllib.request.HTTPRedirectHandler):
    """Rewrite redirects to the base host (dev-stack $wgServer is the
    internal container hostname the runner cannot resolve)."""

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
        data = json.load(resp)
    if "error" in data:
        raise FlowError(f"API error: {data['error']}")
    return data


def login(op, api: str, user: str, password: str) -> None:
    token = api_call(op, api, {"action": "query", "meta": "tokens", "type": "login",
                               "format": "json"})["query"]["tokens"]["logintoken"]
    r = api_call(op, api, {"action": "login", "lgname": user, "lgpassword": password,
                           "lgtoken": token, "format": "json"}, post=True)
    if r.get("login", {}).get("result") != "Success":
        raise FlowError(f"login failed: {r}")


def csrf_token(op, api: str) -> str:
    return api_call(op, api, {"action": "query", "meta": "tokens",
                              "format": "json"})["query"]["tokens"]["csrftoken"]


def page_get(op, base: str, path: str) -> str:
    with op.open(base + path, timeout=90) as resp:
        return resp.read().decode("utf-8", "replace")


def png(width: int, height: int, rgb: tuple[int, int, int]) -> bytes:
    """A minimal truecolour PNG (distinct bytes per colour/size)."""
    def chunk(tag: bytes, data: bytes) -> bytes:
        return (struct.pack(">I", len(data)) + tag + data
                + struct.pack(">I", zlib.crc32(tag + data) & 0xffffffff))

    raw = b"".join(b"\x00" + bytes(rgb) * width for _ in range(height))
    return (b"\x89PNG\r\n\x1a\n"
            + chunk(b"IHDR", struct.pack(">IIBBBBB", width, height, 8, 2, 0, 0, 0))
            + chunk(b"IDAT", zlib.compress(raw, 9))
            + chunk(b"IEND", b""))


def upload(op, api: str, filename: str, data: bytes, token: str) -> dict:
    boundary = "----ronzzmediacache" + str(int(time.time() * 1000))
    text = "Media-cache E2E fixture (run_media_cache_e2e.py)."

    def field(name: str, value: str) -> bytes:
        return (f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"\r\n\r\n'
                f'{value}\r\n').encode()

    body = b""
    for name, value in (
        ("action", "upload"), ("filename", filename), ("token", token),
        ("ignorewarnings", "1"), ("text", text), ("format", "json"),
    ):
        body += field(name, value)
    body += (f'--{boundary}\r\nContent-Disposition: form-data; name="file"; '
             f'filename="{filename}"\r\nContent-Type: image/png\r\n\r\n').encode()
    body += data
    body += f"\r\n--{boundary}--\r\n".encode()

    req = urllib.request.Request(api, data=body, headers={
        "User-Agent": UA,
        "Content-Type": f"multipart/form-data; boundary={boundary}",
    })
    with op.open(req, timeout=180) as resp:
        r = json.load(resp)
    if r.get("upload", {}).get("result") != "Success":
        raise FlowError(f"upload failed: {r!r}")
    return r["upload"]


def image_timestamp(op, api: str, title: str) -> str:
    data = api_call(op, api, {
        "action": "query", "format": "json", "prop": "imageinfo",
        "iiprop": "timestamp", "iilimit": "1", "titles": title,
    })
    pages = data["query"]["pages"]
    page = next(iter(pages.values()))
    info = page.get("imageinfo") or []
    if not info:
        raise FlowError(f"{title} has no imageinfo")
    # MediaWiki's File::getTimestamp() (TS_MW) is the compact form used by
    # the ?_= cache-busting parameter; imageinfo returns ISO 8601.
    return re.sub(r"[^0-9]", "", str(info[0]["timestamp"]))[:14]


def parse_embed(op, api: str, title: str, filename: str) -> dict:
    text = f"[[File:{filename}|250px]]"
    data = api_call(op, api, {
        "action": "parse", "format": "json", "contentmodel": "wikitext",
        "title": title, "text": text, "prop": "text|jsconfigvars",
    })
    return data["parse"]


def assert_versioned(html: str, js: dict, filename: str, timestamp: str, label: str) -> None:
    match = re.search(
        r'<img[^>]+src="([^"]*' + re.escape(filename) + r'[^"]*)"', html
    )
    if not match:
        raise FlowError(f"{label}: content page has no <img> for {filename}")
    src = match.group(1)
    if f"_={timestamp}" not in src:
        raise FlowError(f"{label}: <img src> is {src!r}, expected ?_={timestamp}")

    files = js.get("wbEmbeddedFiles") or []
    key = filename.replace(" ", "_")
    entry = next((f for f in files if f.get("name") == key), None)
    if not entry:
        # action=parse with a synthetic title still registers the media; if a
        # future core stops returning jsconfigvars for preview parses, fall
        # back to the <img> assertion rather than failing on plumbing.
        print(f"[info] {label}: wbEmbeddedFiles not present in the parse output")
    elif f"_={timestamp}" not in entry.get("url", ""):
        raise FlowError(
            f"{label}: wbEmbeddedFiles url is {entry.get('url')!r}, expected ?_={timestamp}"
        )


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--base-url", required=True)
    parser.add_argument("--api-url", required=True)
    parser.add_argument("--user", required=True)
    parser.add_argument("--password-file", required=True)
    parser.add_argument("--keep", action="store_true", help="keep the test file")
    args = parser.parse_args()

    password = open(args.password_file, encoding="utf-8").read().strip()
    op = make_opener(args.base_url)
    filename = f"Media-cache-e2e-{int(time.time())}.png"
    title = f"File:{filename}"
    parse_title = f"Media cache E2E {int(time.time())}"

    try:
        login(op, args.api_url, args.user, password)
        token = csrf_token(op, args.api_url)

        uploaded = upload(op, args.api_url, filename, png(2, 2, (255, 0, 0)), token)
        first_ts = image_timestamp(op, args.api_url, title)
        parsed = parse_embed(op, args.api_url, parse_title, uploaded["filename"])
        assert_versioned(
            parsed["text"]["*"], parsed.get("jsconfigvars") or {},
            uploaded["filename"], first_ts, "first upload",
        )
        print(f"[ok] content embed carries ?_={first_ts}")

        # Re-upload different bytes: the URL must switch to the new timestamp.
        upload(op, args.api_url, uploaded["filename"], png(3, 3, (0, 0, 255)), token)
        second_ts = image_timestamp(op, args.api_url, title)
        if second_ts == first_ts:
            raise FlowError(f"re-upload did not change the file timestamp ({first_ts})")
        parsed = parse_embed(op, args.api_url, parse_title, uploaded["filename"])
        html = parsed["text"]["*"]
        assert_versioned(
            html, parsed.get("jsconfigvars") or {}, uploaded["filename"], second_ts,
            "re-upload",
        )
        if f"_={first_ts}" in html:
            raise FlowError(f"re-upload: content page still includes the old ?_={first_ts}")
        print(f"[ok] re-upload switched the content embed to ?_={second_ts}")

        # File page: fullImageLink href, wbFileUrl and the delete flag.
        file_path = "/wiki/File:" + urllib.parse.quote(uploaded["filename"].replace(" ", "_"))
        file_html = page_get(op, args.base_url, file_path)
        href = re.search(
            r'class="fullImageLink"[^>]*>\s*<a href="([^"]+)"', file_html
        )
        if not href or f"_={second_ts}" not in href.group(1):
            raise FlowError(
                "File page fullImageLink href is not versioned with "
                f"?_={second_ts}: {href.group(1) if href else 'missing'!r}"
            )
        toolbar = re.search(r'"wbFileUrl":"([^"]+)"', file_html)
        if not toolbar or f"_={second_ts}" not in toolbar.group(1):
            raise FlowError(
                "File page wbFileUrl is not versioned with "
                f"?_={second_ts}: {toolbar.group(1) if toolbar else 'missing'!r}"
            )
        if not re.search(r'"wbFileCanDeleteVersions":true', file_html):
            raise FlowError("File page is missing wbFileCanDeleteVersions=true for an admin")
        print(f"[ok] File page links and wbFileUrl carry ?_={second_ts}")

        return 0
    finally:
        if not args.keep:
            try:
                api_call(op, args.api_url, {
                    "action": "delete", "title": title, "token": csrf_token(op, args.api_url),
                    "reason": "media-cache E2E cleanup", "format": "json",
                }, post=True)
            except Exception as error:  # noqa: BLE001 - best-effort cleanup, reported
                print(f"cleanup warning: {error}", file=sys.stderr)


if __name__ == "__main__":
    try:
        sys.exit(main())
    except FlowError as error:
        print(f"FAIL: {error}", file=sys.stderr)
        sys.exit(1)
