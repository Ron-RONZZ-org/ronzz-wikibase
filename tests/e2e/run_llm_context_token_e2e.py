#!/usr/bin/env python3
"""E2E for the access-gated "Copy LLM context" token + File: media link.

An access-gated resource's "Copy LLM context" link carries a short-lived,
resource-scoped `wbllmtoken` query parameter; the token authenticates the
allow-listed raw read endpoints for that resource as its owner, and a valid
token-authenticated fetch carries the token + usage instructions at the top
of the served content. File: pages' raw LLM context carries a `Media:`
header: the canonical file URL for a public file and the token-gated
`Special:SourceText/raw/File:<name>/media` route for an internal-use file.

This suite checks, on an instance where the marker directory is configured
(the dev/CI stack and production):

1. a public File: page's `action=raw&templates=expand` body starts with the
   HTML-comment header carrying `Media: <canonical file URL>` and no token;
2. a logged-in viewer of an internal-use File: page gets a `wbLLMContextToken`
   (and `wbLLMContextTokenValidity`) config var, never issued for a public
   page;
3. the internal File: page's anonymous raw body carries the non-token
   `Media:` route (403 without a session) and no `Access token:` line;
4. the anonymous tokenized raw fetch succeeds, starts with the header
   carrying `Access token: wbllmtoken=...`, the validity line, the examples
   and the tokenized `Media:` link;
5. the anonymous tokenized `Special:SourceText/raw/File:<name>/media` fetch
   returns the original bytes (and the same route without a token is 403);
6. a tampered token or a token for a different resource is rejected (403);
7. cleanup: the scratch files are deleted (self-cleaning).

Usage::

    python3 tests/e2e/run_llm_context_token_e2e.py \\
        --base-url https://librescience.org --api-url .../api.php \\
        --user SeedBot --password-file seed/.seedbot.pass [--keep]

License: GPL-2.0-or-later
"""

from __future__ import annotations

import argparse
import base64
import http.cookiejar
import json
import re
import time
import urllib.error
import urllib.parse
import urllib.request

UA = "ronzz-wikibase-llm-context-token-e2e/1.0"

PNG_RED = base64.b64decode(
    "iVBORw0KGgoAAAANSUhEUgAAAAgAAAAICAIAAABLbSncAAAAEUlEQVR42mO4IyeHFTEMLQkAid1GAQVcagkAAAAASUVORK5CYII="
)


class FlowError(Exception):
    """Raised when an access-gated LLM-context check fails."""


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
        req = urllib.request.Request(
            api, data=urllib.parse.urlencode(params).encode(), headers={"User-Agent": UA}
        )
    else:
        req = urllib.request.Request(
            api + "?" + urllib.parse.urlencode(params), headers={"User-Agent": UA}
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
        raise FlowError(f"login failed: {r}")


def csrf_token(op, api: str) -> str:
    r = api_call(op, api, {"action": "query", "meta": "tokens", "format": "json"})
    return r["query"]["tokens"]["csrftoken"]


def api_upload_multipart(op, api: str, fields: dict, filename: str,
                         content: bytes, ctype: str) -> dict:
    boundary = "----ronzzllmtoken" + "".join(chr(ord("a") + i) for i in range(8))
    parts = []
    for name, value in fields.items():
        parts.append(
            f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"\r\n\r\n{value}\r\n'
        )
    parts.append(
        f'--{boundary}\r\nContent-Disposition: form-data; name="file"; '
        f'filename="{filename}"\r\nContent-Type: {ctype}\r\n\r\n'
    )
    parts.append(content.decode("latin-1"))
    parts.append(f"\r\n--{boundary}--\r\n")
    body = "".join(parts).encode("latin-1")
    req = urllib.request.Request(api, data=body, headers={
        "User-Agent": UA,
        "Content-Type": f"multipart/form-data; boundary={boundary}",
    })
    with op.open(req, timeout=120) as resp:
        return json.load(resp)


def fetch(op, url: str) -> tuple[int, str, bytes]:
    req = urllib.request.Request(url, headers={"User-Agent": UA})
    try:
        with op.open(req, timeout=90) as resp:
            return resp.status, resp.headers.get("Content-Type", ""), resp.read()
    except urllib.error.HTTPError as exc:
        return exc.code, exc.headers.get("Content-Type", ""), exc.read()


def fetch_text(op, url: str) -> tuple[int, str, str]:
    status, ctype, body = fetch(op, url)
    return status, ctype, body.decode("utf-8", "replace")


def access_upload(op, api: str, token: str, label: str, internal: bool,
                  filename: str, content: bytes, ctype: str) -> str:
    # MediaWiki API boolean params are presence-typed: any value counts as
    # true, so the public case must OMIT the parameter entirely.
    fields = {
        "action": "accessupload",
        "format": "json",
        "mode": "file",
        "label": label,
        "token": token,
    }
    if internal:
        fields["internal"] = "1"
    payload = api_upload_multipart(op, api, fields, filename, content, ctype)
    if "error" in payload:
        raise FlowError(f"action=accessupload failed: {payload!r}")
    file_title = (payload.get("accessupload") or {}).get("fileTitle")
    if not file_title:
        raise FlowError(f"action=accessupload returned no fileTitle: {payload!r}")
    return file_title


def delete_file(op, api: str, token: str, file_title: str) -> None:
    try:
        api_call(op, api, {
            "action": "delete", "title": f"File:{file_title}", "token": token,
            "reason": "LLM context token E2E cleanup", "format": "json",
        }, post=True)
        print(f"[ok] cleanup: File:{file_title} deleted")
    except Exception as exc:  # noqa: BLE001 — best-effort cleanup
        print(f"[warn] cleanup of File:{file_title} failed: {exc}")


def config_var(html: str, name: str) -> str | None:
    """Read one JS config string value, decoding the JSON string escapes
    (MediaWiki encodes `&` as `\\u0026` in the inline config JSON)."""
    m = re.search(rf'"{re.escape(name)}"\s*:\s*"((?:[^"\\]|\\.)*)"', html)
    if not m:
        return None
    try:
        return json.loads('"' + m.group(1) + '"')
    except ValueError:
        return m.group(1)


def path_and_query(url: str) -> str:
    """Reduce an absolute URL to path?query so a base-url rewrite keeps it local."""
    split = urllib.parse.urlsplit(url)
    return split.path + ("?" + split.query if split.query else "")


def with_query_param(url: str, name: str, value: str) -> str:
    split = urllib.parse.urlsplit(url)
    query = urllib.parse.parse_qsl(split.query, keep_blank_values=True)
    query = [(k, v) for k, v in query if k != name]
    query.append((name, value))
    return urllib.parse.urlunsplit((
        split.scheme, split.netloc, split.path, urllib.parse.urlencode(query), split.fragment
    ))


def flow(op, api: str, base: str, keep: bool) -> None:
    stamp = int(time.time())
    token = csrf_token(op, api)
    anon = make_opener(base)
    files: list[str] = []
    try:
        public_title = access_upload(
            op, api, token, f"LLM Context Token E2E Public {stamp}", False,
            f"LLM-Context-Token-E2E-Public-{stamp}.png", PNG_RED, "image/png"
        )
        files.append(public_title)
        internal_title = access_upload(
            op, api, token, f"LLM Context Token E2E Internal {stamp}", True,
            f"LLM-Context-Token-E2E-Internal-{stamp}.png", PNG_RED, "image/png"
        )
        files.append(internal_title)
        other_title = access_upload(
            op, api, token, f"LLM Context Token E2E Other {stamp}", True,
            f"LLM-Context-Token-E2E-Other-{stamp}.png", PNG_RED, "image/png"
        )
        files.append(other_title)

        def file_page(title: str) -> str:
            return "/wiki/File:" + urllib.parse.quote(title.replace(" ", "_"))

        # 1. Public File: page — the raw body carries the Media header only.
        public_raw_url = file_page(public_title) + "?action=raw&templates=expand"
        status, ctype, public_raw = fetch_text(anon, base + public_raw_url)
        if status != 200 or "text/x-wiki" not in ctype.lower():
            raise FlowError(f"public File: raw returned {status} {ctype!r}: {public_raw[:300]!r}")
        if not public_raw.startswith("<!--\nLLM context — File:"):
            raise FlowError(
                f"public File: raw does not start with the LLM-context header: {public_raw[:300]!r}"
            )
        if "Media: " not in public_raw:
            raise FlowError(f"public File: raw lacks the Media: link: {public_raw[:400]!r}")
        if "wbllmtoken" in public_raw or "Access token:" in public_raw:
            raise FlowError("public File: raw unexpectedly carries a token")
        print("[ok] public File: raw body carries the Media: header and no token")

        # 2. Public File: page gives no wbLLMContextToken to a logged-in viewer.
        status, _, public_html = fetch_text(op, base + file_page(public_title))
        if status != 200:
            raise FlowError(f"public File: page returned {status}")
        if config_var(public_html, "wbLLMContextToken"):
            raise FlowError("public File: page unexpectedly exposes wbLLMContextToken")
        print("[ok] public File: page issues no token")

        # 3. Logged-in viewer of an internal-use File: page gets a token.
        status, _, html = fetch_text(op, base + file_page(internal_title))
        if status != 200:
            raise FlowError(f"internal File: page returned {status}")
        llm_token = config_var(html, "wbLLMContextToken")
        validity = config_var(html, "wbLLMContextTokenValidity")
        raw_url_cfg = config_var(html, "wbLLMContextUrl")
        if not llm_token:
            raise FlowError("internal File: page did not expose wbLLMContextToken")
        if llm_token not in html:
            raise FlowError("wbLLMContextToken not readable from the page HTML")
        if not validity:
            raise FlowError("internal File: page lacks wbLLMContextTokenValidity")
        if not raw_url_cfg or "action=raw" not in urllib.parse.unquote(raw_url_cfg):
            raise FlowError(f"internal File: wbLLMContextUrl is not action=raw: {raw_url_cfg!r}")
        if not re.match(r"^[A-Za-z0-9_.-]+\.[A-Za-z0-9_-]+$", llm_token):
            raise FlowError(f"token is not base64url.payload.signature shaped: {llm_token!r}")
        print(f"[ok] internal File: page exposes a token (validity: {validity})")

        raw_base = base + path_and_query(raw_url_cfg)

        # 4. Anonymous raw without a token: header with the non-token Media route.
        status, _, anon_raw = fetch_text(anon, raw_base)
        if status != 200:
            raise FlowError(f"anonymous File: raw returned {status}: {anon_raw[:300]!r}")
        if "Media: " not in anon_raw or "wbllmtoken" in anon_raw:
            raise FlowError(
                f"anonymous File: raw should carry the non-token Media link: {anon_raw[:500]!r}"
            )
        if "Access token:" in anon_raw:
            raise FlowError("anonymous non-token fetch unexpectedly shows an Access token line")
        media_url = None
        for line in anon_raw.splitlines():
            if line.startswith("Media: "):
                media_url = line[len("Media: "):].strip()
                break
        if not media_url or "/Special:SourceText/raw/File:" not in media_url \
                or not media_url.endswith("/media"):
            raise FlowError(f"anonymous Media link is not the raw media route: {media_url!r}")
        media_path = path_and_query(media_url)
        status, _, denied = fetch_text(anon, base + media_path)
        if status != 403:
            raise FlowError(f"anonymous internal media fetch returned {status}, expected 403: {denied[:200]!r}")
        print("[ok] anonymous non-token internal File: raw shows the gated Media link; media is 403")

        # 5. Anonymous tokenized raw fetch: header carries the token + instructions.
        tokenized_raw = with_query_param(raw_base, "wbllmtoken", llm_token)
        status, _, tok_raw = fetch_text(anon, tokenized_raw)
        if status != 200:
            raise FlowError(f"anonymous tokenized raw returned {status}: {tok_raw[:300]!r}")
        if not tok_raw.startswith("<!--\nLLM context — File:"):
            raise FlowError(f"tokenized raw lacks the header comment: {tok_raw[:300]!r}")
        if f"Access token: wbllmtoken={llm_token}" not in tok_raw:
            raise FlowError(f"tokenized raw lacks the Access token line: {tok_raw[:600]!r}")
        if f"Access link valid for {validity}" not in tok_raw:
            raise FlowError(
                f"tokenized raw lacks the configured validity ({validity!r}): {tok_raw[:600]!r}"
            )
        if "Examples:" not in tok_raw or "curl '" not in tok_raw:
            raise FlowError("tokenized raw lacks the usage examples")
        if "section=1" not in tok_raw:
            raise FlowError("tokenized raw lacks the section-range example")
        if f"wbllmtoken={llm_token}" not in tok_raw.split("Media: ", 1)[-1].splitlines()[0]:
            raise FlowError("tokenized raw Media link does not carry the token")
        print("[ok] tokenized raw fetch carries the token + usage instructions at the top")

        # 6. Anonymous tokenized media fetch returns the original bytes.
        tok_media = with_query_param(base + media_path, "wbllmtoken", llm_token)
        status, ctype, body = fetch(anon, tok_media)
        if status != 200:
            raise FlowError(f"tokenized media fetch returned {status}: {body[:200]!r}")
        if body != PNG_RED:
            raise FlowError(f"tokenized media bytes differ ({len(body)} vs {len(PNG_RED)} bytes)")
        print("[ok] tokenized raw media fetch returns the original bytes")

        # 7. Tampered token and a token for another resource are rejected.
        # Flip the FIRST payload character: the last base64url character of the
        # signature carries padding bits, so changing it can decode to the
        # same signature bytes and stay valid.
        tampered = ("A" if llm_token[0] != "A" else "B") + llm_token[1:]
        status, _, tampered_body = fetch_text(
            anon, with_query_param(base + media_path, "wbllmtoken", tampered)
        )
        if status != 403:
            raise FlowError(f"tampered token returned {status}, expected 403: {tampered_body[:200]!r}")
        other_media = (
            "/wiki/Special:SourceText/raw/File:"
            + urllib.parse.quote(other_title.replace(" ", "_"))
            + "/media"
        )
        status, _, other_body = fetch_text(
            anon, with_query_param(base + other_media, "wbllmtoken", llm_token)
        )
        if status != 403:
            raise FlowError(
                f"another resource's token returned {status}, expected 403: {other_body[:200]!r}"
            )
        print("[ok] tampered and other-resource tokens are rejected")
    finally:
        if keep:
            print(f"[keep] leaving {files}")
        else:
            cleanup_token = csrf_token(op, api)
            for title in files:
                delete_file(op, api, cleanup_token, title)


def main() -> int:
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument("--base-url", required=True)
    ap.add_argument("--api-url", required=True)
    ap.add_argument("--user", required=True)
    ap.add_argument("--password-file", required=True)
    ap.add_argument("--keep", action="store_true", help="keep the scratch files")
    args = ap.parse_args()
    with open(args.password_file, encoding="utf-8") as fh:
        password = fh.read().strip()
    op = make_opener(args.base_url)
    login(op, args.api_url, args.user, password)
    flow(op, args.api_url, args.base_url, args.keep)
    print("LLM context token E2E: all checks passed")
    return 0


if __name__ == "__main__":
    try:
        raise SystemExit(main())
    except FlowError as exc:
        print(f"LLM context token E2E FAILED: {exc}")
        raise SystemExit(1)
