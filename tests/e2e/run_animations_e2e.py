#!/usr/bin/env python3
"""E2E for the Animations extension (`{{#animation:Page}}` + Special:RawHtmlFrame).

The animation is content: a complete HTML document in the `Animation:`
namespace, served into a sandboxed iframe. This suite proves the contract on a
live instance — that an animation can be added by editing a page only:

1. the `Animations` extension is loaded, the `Animation:` namespace (2020) is
   registered, and it carries NO namespace protection (a custom right cannot be
   held by a bot password, which would lock LLM agents out) — siteinfo,
2. a scratch animation page (content model `text`) is created and embedded with
   `{{#animation:…}}` with NO size arguments — the declared
   `<meta name="animation-viewport">` supplies the size,
3. the embed is a sandboxed iframe: `sandbox="allow-scripts allow-popups"` and
   never `allow-same-origin`, with the revision pinned into the `src`,
4. `<title>` + `<meta name="description">` become the visible caption,
5. explicit `width=`/`height=` arguments override the declared viewport,
6. the frame document is served anonymously with the isolation headers
   (CSP with `connect-src 'none'` / `form-action 'none'`, nosniff, noindex),
   and the CDN script allowlist from the instance config is present,
7. a revision pin belonging to ANOTHER page is refused (404), so the endpoint
   cannot be used to read arbitrary revisions,
8. a `*.js` page is served as `text/javascript` (the animation-library route),
9. a missing animation renders an error box with a create link, not a silent
   empty iframe,
10. the embed container is capped at the declared native width and centred,
11. the `Animation:` page itself renders the sandboxed frame (not the raw
    source as a `<pre>`) and carries the copy-embed / download-source config,
12. `action=raw` still returns the source, and a `*.js` library page keeps the
    raw view (the HTML-detection gate),
13. cleanup: every scratch page is deleted (self-cleaning).

Usage::

    python3 tests/e2e/run_animations_e2e.py \\
        --base-url https://librescience.org \\
        --api-url https://librescience.org/api.php \\
        --user SeedBot --password-file seed/.seedbot.pass \\
        [--keep]

Exit code 0 = all checks passed. Requires a user with edit + delete rights
(SeedBot / CIAdmin).

License: GPL-2.0-or-later
"""

from __future__ import annotations

from html import unescape

import argparse
import http.cookiejar
import json
import re
import time
import urllib.error
import urllib.parse
import urllib.request

UA = "ronzz-wikibase-animations-e2e/1.0"

ANIMATION_NAMESPACE = 2020
ANIMATION_NAME = "Tests/E2E"
LIB_NAME = "Tests/e2e-lib.js"
ARTICLE_TITLE = "Animations E2E scratch article"

VIEWPORT_WIDTH = 400
VIEWPORT_HEIGHT = 300

PREVIEW_DOC = """<!DOCTYPE html>
<html><head>
<meta charset="utf-8">
<meta name="animation-viewport" content="400x300">
<title>Preview probe</title>
</head><body>
<script>document.body.setAttribute('data-preview', 'rendered');</script>
<p>preview body</p>
</body></html>
"""

ANIMATION_DOC = """<!DOCTYPE html>
<html><head>
<meta charset="utf-8">
<title>E2E torsion demo</title>
<meta name="description" content="An end-to-end animation probe.">
<meta name="animation-viewport" content="{w}x{h}">
<style>#probe {{ width: 100%; }}</style>
</head><body>
<div id="probe">animation probe marker</div>
<script>document.getElementById('probe').dataset.ran = 'yes';</script>
</body></html>
""".format(w=VIEWPORT_WIDTH, h=VIEWPORT_HEIGHT)

LIB_JS = "window.animationLibProbe = 'loaded';\n"

IFRAME_RE = re.compile(r"<iframe\b[^>]*>", re.I)

# Html::errorBox renders a Codex message in MediaWiki 1.46; older skins use
# `errorbox`. Accept either rather than pinning one class name.
ERROR_BOX_MARKERS = ("cdx-message--error", "errorbox", 'class="error"')


class FlowError(Exception):
    """Raised when an Animations check fails."""


def attr(tag: str, name: str) -> str | None:
    match = re.search(rf'\b{name}\s*=\s*"([^"]*)"', tag, re.I)
    return match.group(1) if match else None


def make_opener() -> urllib.request.OpenerDirector:
    return urllib.request.build_opener(
        urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar())
    )


def api_call(op, api: str, params: dict, post: bool = False) -> dict:
    if post:
        req = urllib.request.Request(
            api, data=urllib.parse.urlencode(params).encode(),
            headers={"User-Agent": UA},
        )
    else:
        req = urllib.request.Request(
            api + "?" + urllib.parse.urlencode(params), headers={"User-Agent": UA}
        )
    with op.open(req, timeout=90) as resp:
        return json.load(resp)


def login(op, api: str, user: str, password: str) -> None:
    token = api_call(op, api, {
        "action": "query", "meta": "tokens", "type": "login", "format": "json",
    })["query"]["tokens"]["logintoken"]
    result = api_call(op, api, {
        "action": "login", "lgname": user, "lgpassword": password,
        "lgtoken": token, "format": "json",
    }, post=True)
    if result.get("login", {}).get("result") != "Success":
        raise FlowError(f"login failed: {result}")


def csrf_token(op, api: str) -> str:
    return api_call(op, api, {
        "action": "query", "meta": "tokens", "format": "json",
    })["query"]["tokens"]["csrftoken"]


def edit(op, api: str, csrf: str, title: str, text: str, summary: str,
         contentmodel: str = "wikitext") -> int:
    result = api_call(op, api, {
        "action": "edit", "title": title, "text": text, "summary": summary,
        "contentmodel": contentmodel, "token": csrf, "format": "json",
        "watchlist": "nochange",
    }, post=True)
    if result.get("edit", {}).get("result") != "Success":
        raise FlowError(f"edit {title!r} failed: {result!r}")
    return int(result["edit"].get("newrevid") or result["edit"].get("oldrevid") or 0)


def delete(op, api: str, csrf: str, title: str) -> None:
    result = api_call(op, api, {
        "action": "delete", "title": title, "token": csrf, "format": "json",
    }, post=True)
    if "error" in result and result["error"].get("code") != "missingtitle":
        raise FlowError(f"delete {title!r} failed: {result['error']}")


def delete_linked_item(op, api: str, title: str, token: str) -> None:
    """A Main-namespace page auto-creates a Wikibase item (the page->item
    hook); unlink it synchronously before deleting the page, or the item is
    left behind until the cron."""
    result = api_call(op, api, {
        "action": "wbgetentities", "sites": "wikibase", "titles": title,
        "props": "sitelinks", "format": "json",
    })
    for entity_id in result.get("entities", {}):
        if not entity_id.startswith("Q"):
            continue
        api_call(op, api, {
            "action": "wbsetsitelink", "id": entity_id, "linksite": "wikibase",
            "linktitle": "", "token": token,
            "summary": "Animations E2E cleanup (page-item unlink)", "format": "json",
        }, post=True)
        api_call(op, api, {
            "action": "delete", "title": f"Item:{entity_id}", "token": token,
            "reason": "Animations E2E cleanup (page-item)", "format": "json",
        }, post=True)


def move(op, api: str, token: str, from_title: str, to_title: str) -> dict:
    """Move a page without leaving a redirect (the case the item hook covers)."""
    return api_call(op, api, {
        "action": "move", "from": from_title, "to": to_title,
        "reason": "E2E: animation page move", "noredirect": "1",
        "movetalk": "1", "token": token, "format": "json",
    }, post=True)


def set_label(op, api: str, token: str, qid: str, label: str) -> None:
    data = json.dumps({"labels": {"en": {"language": "en", "value": label}}})
    result = api_call(op, api, {
        "action": "wbeditentity", "id": qid, "data": data,
        "summary": "E2E: custom animation label", "token": token, "format": "json",
    }, post=True)
    if "error" in result:
        raise FlowError(f"set_label {qid} failed: {result['error']}")


def item_for_title(op, api: str, title: str) -> tuple[str | None, dict]:
    result = api_call(op, api, {
        "action": "wbgetentities", "sites": "wikibase", "titles": title,
        "props": "labels|sitelinks", "format": "json",
    })
    # A missing sitelink comes back as a pseudo-entity id "-1", not an empty map.
    for qid, entity in result.get("entities", {}).items():
        if qid.startswith("Q"):
            return qid, entity
    return None, {}


def wait_for_item(op, api: str, title: str, timeout: int = 30) -> tuple[str | None, dict]:
    """The item update runs in a deferred update after the move request."""
    deadline = time.time() + timeout
    while time.time() < deadline:
        qid, entity = item_for_title(op, api, title)
        if qid is not None:
            return qid, entity
        time.sleep(1)
    return None, {}


def wait_for_no_item(op, api: str, title: str, timeout: int = 15) -> bool:
    deadline = time.time() + timeout
    while time.time() < deadline:
        if item_for_title(op, api, title)[0] is None:
            return True
        time.sleep(1)
    return False


def sitelink_title(entity: dict) -> str | None:
    return (entity.get("sitelinks", {}).get("wikibase", {}) or {}).get("title")


def parse_page(api: str, title: str) -> str:
    with urllib.request.urlopen(
        urllib.request.Request(
            api + "?" + urllib.parse.urlencode({
                "action": "parse", "page": title, "prop": "text",
                "format": "json", "formatversion": "2",
            }),
            headers={"User-Agent": UA},
        ),
        timeout=90,
    ) as resp:
        data = json.load(resp)
    if "error" in data:
        raise FlowError(f"parse {title!r} failed: {data['error']}")
    return data["parse"]["text"]


def parse_text(api: str, text: str) -> str:
    with urllib.request.urlopen(
        urllib.request.Request(
            api + "?" + urllib.parse.urlencode({
                "action": "parse", "contentmodel": "wikitext", "text": text,
                "prop": "text", "format": "json", "formatversion": "2",
            }),
            headers={"User-Agent": UA},
        ),
        timeout=90,
    ) as resp:
        data = json.load(resp)
    if "error" in data:
        raise FlowError(f"parse failed: {data['error']}")
    return data["parse"]["text"]


def fetch_frame(url: str) -> tuple[int, dict, str]:
    """Anonymous GET of the frame document (no cookies, no login)."""
    try:
        with urllib.request.urlopen(
            urllib.request.Request(url, headers={"User-Agent": UA}), timeout=90
        ) as resp:
            return resp.status, dict(resp.headers), resp.read().decode("utf-8", "replace")
    except urllib.error.HTTPError as exc:
        return exc.code, dict(exc.headers), exc.read().decode("utf-8", "replace")


def only_iframe(html: str) -> str:
    matches = IFRAME_RE.findall(html)
    if len(matches) != 1:
        raise FlowError(f"expected exactly one iframe, got {len(matches)}: {html[:400]!r}")
    return matches[0]


class Context:
    def __init__(self, args) -> None:
        self.api = args.api_url
        self.base = args.base_url.rstrip("/")
        self.op = make_opener()
        self.keep = args.keep
        self.csrf = ""
        self.article_rev = 0
        self.animation_rev = 0
        self.frame_url = ""
        self.animation_title = f"Animation:{ANIMATION_NAME}"
        self.cleanup_titles: list[str] = []
        self.noitem_title = ""


def check_extension_loaded(ctx: Context) -> None:
    data = api_call(ctx.op, ctx.api, {
        "action": "query", "meta": "siteinfo",
        "siprop": "extensions|namespaces", "format": "json", "formatversion": "2",
    })
    names = {ext.get("name") for ext in data["query"]["extensions"]}
    if "Animations" not in names:
        raise FlowError("the Animations extension is not loaded (siteinfo)")

    namespaces = data["query"]["namespaces"]
    namespace = namespaces.get(str(ANIMATION_NAMESPACE))
    if not namespace:
        raise FlowError(f"namespace {ANIMATION_NAMESPACE} is not registered")
    if namespace.get("name") != "Animation":
        raise FlowError(f"namespace {ANIMATION_NAMESPACE} is {namespace.get('name')!r}, expected 'Animation'")
    if namespace.get("namespaceprotection"):
        raise FlowError(
            f"namespace {ANIMATION_NAMESPACE} is protected by "
            f"{namespace['namespaceprotection']!r}: a custom right is in no bot-password "
            "grant (rights = groups INTERSECTED with grants), so every LLM agent would "
            "get 'protectednamespace' here. Editing an animation must need only "
            "edit/createpage."
        )


def create_scratch(ctx: Context) -> None:
    ctx.csrf = csrf_token(ctx.op, ctx.api)
    ctx.animation_rev = edit(
        ctx.op, ctx.api, ctx.csrf,
        f"Animation:{ANIMATION_NAME}", ANIMATION_DOC,
        "E2E: animations scratch animation", contentmodel="text",
    )
    edit(
        ctx.op, ctx.api, ctx.csrf,
        f"Animation:{LIB_NAME}", LIB_JS,
        "E2E: animations scratch library", contentmodel="text",
    )
    ctx.article_rev = edit(
        ctx.op, ctx.api, ctx.csrf, ARTICLE_TITLE,
        f"Documentation for the animation probe.\n\n{{{{#animation:{ANIMATION_NAME}}}}}\n",
        "E2E: animations scratch article",
    )


def frame_url_from_article(ctx: Context) -> str:
    """Resolve the frame URL from the article itself, so a check never depends
    on a previous one having run."""
    iframe = only_iframe(parse_page(ctx.api, ARTICLE_TITLE))
    src = unescape(attr(iframe, "src") or "")
    if not src:
        raise FlowError("the embed has no iframe src")
    return urllib.parse.urljoin(ctx.base + "/", src.lstrip("/"))


def check_embed_defaults(ctx: Context) -> None:
    iframe = only_iframe(parse_page(ctx.api, ARTICLE_TITLE))

    sandbox = attr(iframe, "sandbox")
    if sandbox != "allow-scripts allow-popups":
        raise FlowError(
            f"sandbox is {sandbox!r}, expected 'allow-scripts allow-popups'"
        )
    if "allow-same-origin" in (sandbox or ""):
        raise FlowError("the frame grants allow-same-origin — the sandbox is broken")

    if attr(iframe, "width") != str(VIEWPORT_WIDTH):
        raise FlowError(
            f"width {attr(iframe, 'width')!r} did not come from the declared viewport"
        )
    if attr(iframe, "height") != str(VIEWPORT_HEIGHT):
        raise FlowError(
            f"height {attr(iframe, 'height')!r} did not come from the declared viewport"
        )
    # An iframe has no intrinsic ratio from its width/height attributes; the
    # inline aspect-ratio is what makes the responsive height match the frame.
    style = attr(iframe, "style") or ""
    expected_ratio = f"aspect-ratio: {VIEWPORT_WIDTH} / {VIEWPORT_HEIGHT}"
    if expected_ratio not in style:
        raise FlowError(f"the iframe style lacks {expected_ratio!r}: {style!r}")

    src = unescape(attr(iframe, "src") or "")
    if "Special:RawHtmlFrame" not in src:
        raise FlowError(f"the iframe src does not point at the frame endpoint: {src!r}")
    if not re.search(r"[?&]rev=\d+", src):
        raise FlowError(f"the iframe src does not pin a revision: {src!r}")

    ctx.frame_url = urllib.parse.urljoin(ctx.base + "/", src.lstrip("/"))
    if not ctx.frame_url:
        raise FlowError("could not resolve the frame URL")


def check_embed_caps_at_native_width(ctx: Context) -> None:
    """The embed never upscales past the declared native size."""
    html = parse_page(ctx.api, ARTICLE_TITLE)
    wrapper = re.search(r'<div\b[^>]*class="animation-embed"[^>]*>', html)
    if wrapper is None:
        raise FlowError(f"the embed has no .animation-embed wrapper: {html[:400]!r}")
    style = attr(wrapper.group(0), "style") or ""
    expected = f"max-width: {VIEWPORT_WIDTH}px"
    if expected not in style:
        raise FlowError(f"the embed wrapper lacks {expected!r}: {style!r}")


def fetch_page(url: str) -> tuple[int, str]:
    """Anonymous GET of a wiki page (the article view HTML)."""
    status, _headers, body = fetch_frame(url)
    return status, body


def check_animation_page_renders_frame(ctx: Context) -> None:
    """The Animation: page shows the animation in the sandboxed frame, not its
    raw source as a <pre>."""
    page_url = f"{ctx.base}/wiki/Animation:{ANIMATION_NAME}"
    status, html = fetch_page(page_url)
    if status != 200:
        raise FlowError(f"the animation page responded {status}: {html[:400]!r}")

    if "rawhtml-document-page-frame" not in html:
        raise FlowError("the animation page did not render the page-view frame")
    iframe = only_iframe(html)
    src = unescape(attr(iframe, "src") or "")
    if "Special:RawHtmlFrame" not in src:
        raise FlowError(f"the page-view iframe does not point at the frame endpoint: {src!r}")
    if not re.search(r"[?&]rev=\d+", src):
        raise FlowError(f"the page-view iframe does not pin a revision: {src!r}")
    if attr(iframe, "sandbox") != "allow-scripts allow-popups":
        raise FlowError(f"the page-view iframe sandbox is {attr(iframe, 'sandbox')!r}")
    style = attr(iframe, "style") or ""
    if f"aspect-ratio: {VIEWPORT_WIDTH} / {VIEWPORT_HEIGHT}" not in style:
        raise FlowError(f"the page-view iframe lost its aspect ratio: {style!r}")

    wrapper = re.search(r'<div\b[^>]*class="[^"]*rawhtml-document-page-frame[^"]*"[^>]*>', html)
    if wrapper is None:
        raise FlowError("the page-view wrapper is missing")
    wrapper_style = attr(wrapper.group(0), "style") or ""
    if f"max-width: {VIEWPORT_WIDTH}px" not in wrapper_style:
        raise FlowError(f"the page-view wrapper lacks the native-width cap: {wrapper_style!r}")

    # "Open in new tab" below the rendered document (generic sandbox renderer).
    open_link = re.search(r'<a\b[^>]*class="[^"]*rawhtml-document-open-link[^"]*"[^>]*>', html)
    if open_link is None:
        raise FlowError("the page view has no Open in new tab link below the frame")
    open_href = unescape(attr(open_link.group(0), "href") or "")
    if "Special:RawHtmlFrame" not in open_href or "full=1" not in open_href:
        raise FlowError(f"the Open in new tab link does not open the full frame: {open_href!r}")
    if attr(open_link.group(0), "target") != "_blank":
        raise FlowError("the Open in new tab link does not target a new tab")

    # The raw document (2 MB of source) must NOT be rendered as preformatted
    # text any more.
    if "<pre>" in html or "&lt;!DOCTYPE html&gt;" in html:
        raise FlowError("the Animation: page still renders the raw source as <pre>")
    if "animation probe marker" in html:
        raise FlowError("the raw animation body leaked into the page HTML")
    if "wb-media-metadata" not in html:
        raise FlowError("the Animation: page has no metadata infobox below the frame")
    if "An end-to-end animation probe." not in html:
        raise FlowError("the metadata infobox does not show the item description")

    for key in ("wbAnimationEmbedSnippet", "wbAnimationSourceUrl", "wbAnimationDownloadName"):
        if key not in html:
            raise FlowError(f"the page-view toolbar config {key!r} is missing")
    open_match = re.search(r'"wbAnimationOpenUrl":"([^"]*)"', html)
    if open_match is None or "full=1" not in open_match.group(1):
        raise FlowError("the page-view toolbar has no full-size open URL")
    if "Tests_E2E.html" not in html:
        raise FlowError("the download filename is not the normalised page name")


def edit_preview(ctx: Context, title: str, text: str) -> str:
    """POST an edit-page preview (Show preview) and return the response HTML."""
    path = "/index.php?title=" + urllib.parse.quote(title.replace(" ", "_"), safe=":") + "&action=edit"
    with ctx.op.open(ctx.base + path, timeout=90) as resp:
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
        "wpEditToken": ctx.csrf or hidden("wpEditToken"),
        "wpStarttime": hidden("wpStarttime"),
        "wpEdittime": hidden("wpEdittime"),
        "wpSection": hidden("wpSection"),
    }
    body = urllib.parse.urlencode({k: v for k, v in fields.items() if v != ""}).encode()
    req = urllib.request.Request(ctx.base + path, data=body, headers={"User-Agent": UA})
    try:
        with ctx.op.open(req, timeout=90) as resp:
            return resp.read().decode("utf-8", "replace")
    except urllib.error.HTTPError as e:
        detail = e.read().decode("utf-8", "replace")
        raise FlowError(f"preview HTTP {e.code}: {detail[:1200]}") from e


def check_edit_preview_renders_frame(ctx: Context) -> None:
    """Show preview renders the unsaved document in a sandboxed frame, not
    the raw HTML source."""
    preview = edit_preview(ctx, ctx.animation_title, PREVIEW_DOC)
    if "rawhtml-document-preview-frame" not in preview:
        raise FlowError(
            "the edit preview did not render the animation frame "
            f"(marker={'animation-preview' in preview}, "
            f"iframe={'<iframe' in preview}, "
            f"textbox={'wpTextbox1' in preview}, "
            f"previewnote={'previewnote' in preview}, "
            f"srcdoc={'srcdoc' in preview}, len={len(preview)}); "
            + repr(preview[:600]))
    if "Content-Security-Policy" not in preview:
        raise FlowError("the edit preview frame is missing the CSP meta")
    print("[ok] edit preview renders the animation in a sandboxed frame")


def check_animation_page_source_raw(ctx: Context) -> None:
    """The source stays available through action=raw (and thus Edit)."""
    url = f"{ctx.base}/wiki/Animation:{ANIMATION_NAME}?action=raw"
    status, _headers, body = fetch_frame(url)
    if status != 200:
        raise FlowError(f"action=raw responded {status}: {body[:300]!r}")
    if "animation probe marker" not in body:
        raise FlowError(f"action=raw did not return the animation source: {body[:200]!r}")
    # The generated provenance comment is prepended to the DOWNLOAD source
    # (action=raw), after the doctype so it cannot trigger quirks mode.
    if body.find("<!--") < body.find("<!DOCTYPE"):
        raise FlowError("the provenance comment was not inserted after the doctype")
    for expected in ("Animation: E2E", "Author: not recorded.", "Page: "):
        if expected not in body:
            raise FlowError(f"action=raw lacks the provenance line {expected!r}: {body[:400]!r}")


def check_animation_item_and_banner(ctx: Context) -> None:
    """A new Animation: page auto-creates its item; the missing-author/licence
    banner + Edit metadata link point at Special:UpdateAnimationInfo."""
    result = api_call(ctx.op, ctx.api, {
        "action": "wbgetentities", "sites": "wikibase",
        "titles": f"Animation:{ANIMATION_NAME}",
        "props": "labels|sitelinks", "format": "json",
    })
    entities = result.get("entities", {})
    if not entities:
        raise FlowError("a new Animation: page did not create a sitelinked item")
    entity_id, entity = next(iter(entities.items()))
    label = (entity.get("labels", {}).get("en", {}) or {}).get("value", "")
    if label != "E2E (Animation)":
        raise FlowError(f"the animation item label is {label!r}, expected 'E2E (Animation)'")
    status, html = fetch_page(f"{ctx.base}/wiki/Animation:{ANIMATION_NAME}")
    if status != 200:
        raise FlowError(f"the Animation: page responded {status}: {html[:300]!r}")
    if "wb-animation-facts-banner" not in html:
        raise FlowError("the missing-authorship banner is absent on the Animation: page")
    if "Special:UpdateAnimationInfo" not in html:
        raise FlowError("the banner/actions do not link to Special:UpdateAnimationInfo")
    meta = re.search(
        r'<li id="ca-editmetadata"[^>]*>.*?<a[^>]*href="([^"]+)"', html, re.S)
    if not meta or "ca-wb-editmetadata" not in html:
        raise FlowError("the generic 'Edit metadata' view action (ca-wb-editmetadata) is absent")
    meta_href = unescape(meta.group(1))
    if "Special:UpdateAnimationInfo/" not in meta_href:
        raise FlowError(
            f"Edit metadata href is {meta_href!r}, expected Special:UpdateAnimationInfo")


def search_item_id(ctx: Context, term: str) -> str:
    """Resolve a term to an item id via the CONTAINS entity search (the CI
    seed's ids and labels differ from production; wbsearchentities is
    prefix-only and case-sensitive)."""
    result = api_call(ctx.op, ctx.api, {
        "action": "entitysearch", "search": term, "language": "en",
        "limit": "10", "format": "json",
    })
    for hit in result.get("search", []):
        if hit.get("id"):
            return hit["id"]
    raise FlowError(f"no item found for {term!r}")


def purge_page(op, api: str, title: str) -> None:
    """Invalidate the parser cache after an item-fact change (the embed is a
    parser dependency; the job queue may lag in CI).

    Wait over a second before purging: page_touched has 1-second granularity
    and CacheTime::expired() compares integer seconds, so a cached render
    written in the same second as the purge would otherwise stay fresh."""
    time.sleep(1.5)
    result = api_call(op, api, {
        "action": "purge", "titles": title, "format": "json",
    }, post=True)
    if "error" in result:
        raise FlowError(f"purge {title!r} failed: {result['error']}")


def check_animation_frame_credit(ctx: Context) -> None:
    """The item's author/licence facts become an in-frame authorship line; the
    credit version rides the frame URL so the immutable cache cannot go stale."""
    before = api_call(ctx.op, ctx.api, {
        "action": "wbgetentities", "sites": "wikibase",
        "titles": f"Animation:{ANIMATION_NAME}",
        "props": "claims", "format": "json",
    })
    before_entity = next(iter(before.get("entities", {}).values()), {})
    before_claims = set(before_entity.get("claims", {}))

    author_name = "Rong Martin-Siebler ZHOU"
    license_id = search_item_id(ctx, "CC BY-NC-SA")
    result = api_call(ctx.op, ctx.api, {
        "action": "addanimation", "update": "1", "page": ANIMATION_NAME,
        "author": author_name, "license": license_id, "year": "2026",
        "summary": "E2E: animation credit facts", "token": ctx.csrf,
        "format": "json",
    }, post=True)
    if "error" in result:
        raise FlowError(f"addanimation facts failed: {result['error']}")
    item = api_call(ctx.op, ctx.api, {
        "action": "wbgetentities", "sites": "wikibase",
        "titles": f"Animation:{ANIMATION_NAME}",
        "props": "claims", "format": "json",
    })
    entity = next(iter(item.get("entities", {}).values()), {})
    claims = set(entity.get("claims", {}))
    print(f"[debug] credit claims: {sorted(claims)} (before {sorted(before_claims)})")
    if len(claims) <= len(before_claims):
        raise FlowError(
            "addanimation did not add the author/licence claims: "
            f"{sorted(claims)} (before {sorted(before_claims)})"
        )

    purge_page(ctx.op, ctx.api, ARTICLE_TITLE)
    iframe = only_iframe(parse_page(ctx.api, ARTICLE_TITLE))
    src = unescape(attr(iframe, "src") or "")
    print(f"[debug] credit src: {src}")
    match = re.search(r"[?&]credit=([^&]+)", src)
    if not match:
        raise FlowError(f"the embed frame src has no credit version: {src!r}")
    version = urllib.parse.unquote(match.group(1))
    if version == "none":
        raise FlowError("the embed frame src still carries credit=none after setting the facts")

    frame = urllib.parse.urljoin(ctx.base + "/", src.lstrip("/"))
    status, headers, body = fetch_frame(frame)
    if status != 200:
        raise FlowError(f"the credit frame responded {status}: {body[:300]!r}")
    if 'id="wb-animation-credit"' not in body:
        raise FlowError("the frame has no in-frame authorship line")
    if 'target="_blank"' not in body:
        raise FlowError("the authorship line is not a new-tab link")
    # The property ids are instance-specific (the CI seed's ids differ from
    # production). Read them from the discovery module, then assert the line
    # names the item's actual author and licence labels.
    fields = api_call(ctx.op, ctx.api, {
        "action": "addanimation-fields", "format": "json",
    })
    props = fields.get("properties", {})

    def ids_for(prop: str) -> list[str]:
        values = []
        for claim in entity.get("claims", {}).get(prop, []):
            value = claim.get("mainsnak", {}).get("datavalue", {}).get("value", {})
            if isinstance(value, dict) and value.get("id"):
                values.append(value["id"])
        return values

    license_ids = ids_for(props.get("license", ""))
    if not license_ids:
        raise FlowError(f"the item has no licence id (licence={license_ids})")
    label_result = api_call(ctx.op, ctx.api, {
        "action": "wbgetentities", "ids": "|".join(license_ids),
        "props": "labels", "format": "json",
    })

    def label_names(qids: list[str]) -> list[str]:
        names = []
        for qid in qids:
            entity = label_result.get("entities", {}).get(qid, {})
            names.extend(term.get("value", "") for term in entity.get("labels", {}).values())
        return [name for name in names if name]

    if author_name not in body:
        raise FlowError(f"the authorship line does not name the author ({author_name})")
    license_labels = label_names(license_ids)
    if not any(name in body for name in license_labels):
        raise FlowError(f"the authorship line does not name the licence ({license_labels})")
    lowered = {k.lower(): v for k, v in headers.items()}
    if "public" not in lowered.get("cache-control", "").lower():
        raise FlowError("a credit-versioned frame is not publicly cacheable")

    # A direct/unversioned fetch must revalidate and still show the line.
    plain = re.sub(r"([?&])credit=[^&]+&?", r"\1", frame).rstrip("?&")
    status2, headers2, body2 = fetch_frame(plain)
    if status2 != 200:
        raise FlowError(f"the unversioned frame responded {status2}: {body2[:300]!r}")
    if 'id="wb-animation-credit"' not in body2:
        raise FlowError("the unversioned frame lost the authorship line")
    lowered2 = {k.lower(): v for k, v in headers2.items()}
    if "no-store" not in lowered2.get("cache-control", "").lower():
        raise FlowError("the unversioned frame is not no-store")

    # A *.js library is never decorated.
    status3, _, body3 = fetch_frame(
        f"{ctx.base}/wiki/Special:RawHtmlFrame/{LIB_NAME}"
    )
    if status3 != 200:
        raise FlowError(f"the library frame responded {status3}: {body3[:300]!r}")
    if "wb-animation-credit" in body3:
        raise FlowError("the *.js library frame was decorated with the authorship line")


def check_update_animation_info_page(ctx: Context) -> None:
    # The metadata form is login-gated like Special:UpdateFile: fetch it with
    # the suite's authenticated opener (fetch_page is anonymous).
    with ctx.op.open(
        urllib.request.Request(
            f"{ctx.base}/wiki/Special:UpdateAnimationInfo/Animation:{ANIMATION_NAME}",
            headers={"User-Agent": UA},
        ),
        timeout=90,
    ) as resp:
        status, html = resp.status, resp.read().decode("utf-8", "replace")
    if status != 200:
        raise FlowError(f"Special:UpdateAnimationInfo responded {status}: {html[:300]!r}")
    if "wb-update-animation-info" not in html:
        raise FlowError("Special:UpdateAnimationInfo did not render its form")
    if "E2E (Animation)" in html or "Animation metadata" not in html:
        raise FlowError("Special:UpdateAnimationInfo did not render its legend")


def check_library_page_stays_raw(ctx: Context) -> None:
    """A *.js library page is not an animation: it keeps the raw view."""
    status, html = fetch_page(f"{ctx.base}/wiki/Animation:{LIB_NAME}")
    if status != 200:
        raise FlowError(f"the library page responded {status}: {html[:300]!r}")
    if "rawhtml-document-page-frame" in html:
        raise FlowError("a *.js library page was rendered as an animation frame")


def check_caption(ctx: Context) -> None:
    html = parse_page(ctx.api, ARTICLE_TITLE)
    for expected in ("animation-embed", "animation-caption", "E2E torsion demo",
                     "An end-to-end animation probe."):
        if expected not in html:
            raise FlowError(f"the caption does not carry {expected!r}: {html[:400]!r}")
    link = re.search(r'<a\b[^>]*class="animation-caption-fullsize"[^>]*>', html)
    if link is None:
        raise FlowError(f"the caption has no full-size link: {html[:400]!r}")
    if 'target="_blank"' not in link.group(0):
        raise FlowError("the full-size link does not open in a new tab")
    if "noopener" not in link.group(0):
        raise FlowError("the full-size new-tab link lacks rel=noopener")
    if "full=1" not in (attr(link.group(0), "href") or ""):
        raise FlowError("the full-size link does not request the centred stage (full=1)")

    info = re.search(r'<a\b[^>]*class="animation-caption-info"[^>]*>', html)
    if info is None:
        raise FlowError(f"the caption has no Animation-info link: {html[:400]!r}")
    info_href = unescape(attr(info.group(0), "href") or "")
    if "Animation:" + ANIMATION_NAME not in info_href:
        raise FlowError(f"the Animation-info link does not target the Animation: page: {info_href!r}")
    actions = re.search(r'<span class="animation-caption-actions">(.*?)</span>', html, re.S)
    if actions is None:
        raise FlowError("the caption actions are not grouped on one line")
    if "animation-caption-fullsize" not in actions.group(1) or "animation-caption-info" not in actions.group(1):
        raise FlowError("the full-size and Animation-info links are not in one action group")


def check_explicit_size(ctx: Context) -> None:
    html = parse_text(ctx.api, f"{{{{#animation:{ANIMATION_NAME}|width=640|height=480}}}}")
    iframe = only_iframe(html)
    if attr(iframe, "width") != "640" or attr(iframe, "height") != "480":
        raise FlowError(
            f"explicit width/height ignored: {attr(iframe, 'width')!r}x{attr(iframe, 'height')!r}"
        )


def check_frame_headers(ctx: Context) -> None:
    status, headers, body = fetch_frame(frame_url_from_article(ctx))
    if status != 200:
        raise FlowError(f"the frame responded {status}: {body[:800]!r}")

    lowered = {k.lower(): v for k, v in headers.items()}

    content_type = lowered.get("content-type", "")
    if not content_type.startswith("text/html"):
        raise FlowError(f"the frame Content-Type is {content_type!r}, expected text/html")

    csp = lowered.get("content-security-policy", "")
    for directive in ("connect-src 'none'", "form-action 'none'",
                      "base-uri 'none'", "frame-ancestors", "script-src"):
        if directive not in csp:
            raise FlowError(f"the CSP is missing {directive!r}: {csp!r}")
    if "allow-same-origin" in csp:
        raise FlowError(f"the CSP grants allow-same-origin: {csp!r}")
    if "https://cdn.jsdelivr.net" not in csp:
        raise FlowError(
            "the instance's AnimationScriptSources (jsDelivr) is not applied to script-src: "
            f"{csp!r}"
        )

    if lowered.get("x-content-type-options", "").lower() != "nosniff":
        raise FlowError("the frame does not send X-Content-Type-Options: nosniff")
    if "noindex" not in lowered.get("x-robots-tag", "").lower():
        raise FlowError("the frame does not send X-Robots-Tag: noindex")
    if "public" not in lowered.get("cache-control", "").lower():
        raise FlowError(
            f"a revision-pinned frame is not publicly cacheable: {lowered.get('cache-control')!r}"
        )

    if "animation probe marker" not in body:
        raise FlowError(f"the frame body is not the animation document: {body[:300]!r}")


def check_revision_pin_is_page_scoped(ctx: Context) -> None:
    # The article's revision id does not belong to the animation page.
    path = frame_url_from_article(ctx).partition("?")[0]
    status, _, _ = fetch_frame(f"{path}?rev={ctx.article_rev}")
    if status != 404:
        raise FlowError(f"a foreign revision pin answered {status}, expected 404")


def check_library_mime(ctx: Context) -> None:
    url = f"{ctx.base}/wiki/Special:RawHtmlFrame/{LIB_NAME}"
    status, headers, body = fetch_frame(url)
    if status != 200:
        raise FlowError(f"the library page responded {status}: {body[:800]!r}")
    content_type = {k.lower(): v for k, v in headers.items()}.get("content-type", "")
    if not content_type.startswith("text/javascript"):
        raise FlowError(f"the library Content-Type is {content_type!r}, expected text/javascript")
    if "animationLibProbe" not in body:
        raise FlowError(f"the library body is wrong: {body[:200]!r}")


def check_missing_animation(ctx: Context) -> None:
    html = parse_text(ctx.api, "{{#animation:Tests/DoesNotExist}}")
    if not any(marker in html for marker in ERROR_BOX_MARKERS):
        raise FlowError(f"a missing animation did not render an error box: {html[:600]!r}")
    if "Tests/DoesNotExist" not in html:
        raise FlowError("the error box does not name the missing page")


def check_fullsize_centering(ctx: Context) -> None:
    """The full-size tab centres the document; the embed is untouched."""
    html = parse_page(ctx.api, ARTICLE_TITLE)
    link = re.search(r'<a\b[^>]*class="animation-caption-fullsize"[^>]*>', html)
    if link is None:
        raise FlowError("the caption has no full-size link")
    href = unescape(attr(link.group(0), "href") or "")
    if "full=1" not in href:
        raise FlowError(f"the full-size link lacks full=1: {href!r}")
    full_url = urllib.parse.urljoin(ctx.base + "/", href.lstrip("/"))
    status, _headers, body = fetch_frame(full_url)
    if status != 200:
        raise FlowError(f"the full-size frame responded {status}: {body[:300]!r}")
    if 'id="wb-animation-center"' not in body:
        raise FlowError("the full-size document is not centred (no wb-animation-center style)")
    if 'id="wb-animation-page-link"' not in body:
        raise FlowError("the full-size document has no Animation-info link below the frame")
    if f"Animation:{ANIMATION_NAME}" not in unescape(body):
        raise FlowError("the full-size Animation-info link does not point at the Animation: page")

    iframe = only_iframe(html)
    embed_url = urllib.parse.urljoin(ctx.base + "/", unescape(attr(iframe, "src") or "").lstrip("/"))
    status, _headers, embed_body = fetch_frame(embed_url)
    if status != 200:
        raise FlowError(f"the embed frame responded {status}: {embed_body[:300]!r}")
    if 'id="wb-animation-center"' in embed_body:
        raise FlowError("the inline embed gained the centring style (it must stay native-size)")
    if "wb-animation-page-link" in embed_body:
        raise FlowError("the inline embed gained the Animation-info page link (it belongs to the full view)")


def check_download_centering(ctx: Context) -> None:
    """The downloaded source is centred; the plain action=raw source is not."""
    page = f"{ctx.base}/wiki/Animation:{ANIMATION_NAME}"
    status, _headers, body = fetch_frame(page + "?action=raw&download=1")
    if status != 200:
        raise FlowError(f"action=raw&download=1 responded {status}: {body[:300]!r}")
    if 'id="wb-animation-center"' not in body:
        raise FlowError("the downloaded source is not centred (no wb-animation-center style)")
    if "<!--" not in body:
        raise FlowError("the downloaded source lost its provenance comment")

    status, _headers, plain = fetch_frame(page + "?action=raw")
    if status != 200:
        raise FlowError(f"action=raw responded {status}: {plain[:300]!r}")
    if 'id="wb-animation-center"' in plain:
        raise FlowError("the plain action=raw source gained the centring style")


def check_page_move_syncs_item(ctx: Context) -> None:
    """An in-namespace rename keeps the sitelinked item on the page."""
    qid, entity = item_for_title(ctx.op, ctx.api, ctx.animation_title)
    if qid is None:
        raise FlowError("the scratch animation has no sitelinked item")
    leaf = ctx.animation_title.split("/")[-1]
    label = (entity.get("labels", {}).get("en", {}) or {}).get("value")
    if label != f"{leaf} (Animation)":
        raise FlowError(f"unexpected default label before the move: {label!r}")

    moved = f"Animation:{ANIMATION_NAME}-moved"
    result = move(ctx.op, ctx.api, ctx.csrf, ctx.animation_title, moved)
    if "error" in result:
        raise FlowError(f"the in-namespace move failed: {result['error']}")
    ctx.animation_title = moved

    qid2, entity2 = wait_for_item(ctx.op, ctx.api, moved)
    if qid2 != qid:
        raise FlowError(f"the move changed the item identity ({qid} -> {qid2})")
    if sitelink_title(entity2) != moved:
        raise FlowError(
            f"the sitelink was not retargeted: {sitelink_title(entity2)!r} != {moved!r}"
        )
    moved_leaf = moved.split("/")[-1]
    label2 = (entity2.get("labels", {}).get("en", {}) or {}).get("value")
    if label2 != f"{moved_leaf} (Animation)":
        raise FlowError(f"the default label was not refreshed: {label2!r}")

    # A custom label is conserved across a rename.
    set_label(ctx.op, ctx.api, ctx.csrf, qid, "Custom E2E label")
    moved2 = f"Animation:{ANIMATION_NAME}-moved-2"
    result = move(ctx.op, ctx.api, ctx.csrf, ctx.animation_title, moved2)
    if "error" in result:
        raise FlowError(f"the second in-namespace move failed: {result['error']}")
    ctx.animation_title = moved2
    qid3, entity3 = wait_for_item(ctx.op, ctx.api, moved2)
    if qid3 != qid or sitelink_title(entity3) != moved2:
        raise FlowError("the second move did not keep the sitelink on the same item")
    label3 = (entity3.get("labels", {}).get("en", {}) or {}).get("value")
    if label3 != "Custom E2E label":
        raise FlowError(f"a custom label was overwritten: {label3!r}")

    # Cross-namespace moves are blocked in both directions.
    outbound = move(ctx.op, ctx.api, ctx.csrf, ctx.animation_title, "Animations E2E moved out")
    if "error" not in outbound:
        raise FlowError("moving an Animation: page OUT of the namespace was not blocked")
    inbound = move(ctx.op, ctx.api, ctx.csrf, ARTICLE_TITLE, f"Animation:{ANIMATION_NAME}-inbound")
    if "error" not in inbound:
        raise FlowError("moving a page INTO the Animation: namespace was not blocked")
    status, _html = fetch_page(f"{ctx.base}/wiki/{ctx.animation_title}")
    if status != 200:
        raise FlowError("the Animation: page disappeared after the blocked moves")


def check_move_creates_missing_item(ctx: Context) -> None:
    """Moving a page that has no item creates one for the moved page."""
    title = f"Animation:{ANIMATION_NAME}-noitem"
    edit(
        ctx.op, ctx.api, ctx.csrf, title, ANIMATION_DOC,
        "E2E: scratch animation without an item", contentmodel="text",
    )
    qid, _entity = item_for_title(ctx.op, ctx.api, title)
    if qid is None:
        raise FlowError("the scratch no-item page did not auto-create its item")
    delete_linked_item(ctx.op, ctx.api, title, ctx.csrf)
    if not wait_for_no_item(ctx.op, ctx.api, title):
        raise FlowError("could not remove the item before the move")

    moved = f"Animation:{ANIMATION_NAME}-noitem-moved"
    result = move(ctx.op, ctx.api, ctx.csrf, title, moved)
    if "error" in result:
        raise FlowError(f"the no-item move failed: {result['error']}")
    ctx.noitem_title = moved
    qid2, entity2 = wait_for_item(ctx.op, ctx.api, moved)
    if qid2 is None:
        raise FlowError("moving a page with no item did not create one")
    if sitelink_title(entity2) != moved:
        raise FlowError(f"the created item has no sitelink to {moved!r}")
    leaf = moved.split("/")[-1]
    label = (entity2.get("labels", {}).get("en", {}) or {}).get("value")
    if label != f"{leaf} (Animation)":
        raise FlowError(f"the created item label is {label!r}, expected {leaf!r} (Animation)")


def cleanup(ctx: Context) -> None:
    if ctx.keep:
        print("kept scratch pages (--keep)")
        return
    delete_linked_item(ctx.op, ctx.api, ARTICLE_TITLE, ctx.csrf)
    delete_linked_item(ctx.op, ctx.api, ctx.animation_title, ctx.csrf)
    titles = [
        ARTICLE_TITLE,
        ctx.animation_title,
        f"Animation:{ANIMATION_NAME}",
        f"Animation:{ANIMATION_NAME}-moved",
        f"Animation:{ANIMATION_NAME}-moved-2",
        f"Animation:{LIB_NAME}",
    ]
    if ctx.noitem_title:
        delete_linked_item(ctx.op, ctx.api, ctx.noitem_title, ctx.csrf)
        titles.append(ctx.noitem_title)
        titles.append(f"Animation:{ANIMATION_NAME}-noitem")
    for title in titles:
        delete(ctx.op, ctx.api, ctx.csrf, title)


CHECKS = [
    ("extension + namespace registered", check_extension_loaded),
    ("embed uses the declared viewport (no size arguments)", check_embed_defaults),
    ("embed never upscales past the native width", check_embed_caps_at_native_width),
    ("Animation: page renders the sandboxed frame", check_animation_page_renders_frame),
    ("edit preview renders the sandboxed frame", check_edit_preview_renders_frame),
    ("action=raw still serves the source + provenance comment", check_animation_page_source_raw),
    ("a new Animation: page auto-creates its item + missing banner", check_animation_item_and_banner),
    ("in-frame authorship line + versioned cache", check_animation_frame_credit),
    ("Special:UpdateAnimationInfo renders the facts form", check_update_animation_info_page),
    ("*.js library pages keep the raw view", check_library_page_stays_raw),
    ("caption carries title + description", check_caption),
    ("explicit width/height override the viewport", check_explicit_size),
    ("frame document headers + isolation CSP", check_frame_headers),
    ("a foreign revision pin is refused", check_revision_pin_is_page_scoped),
    ("*.js pages are served as text/javascript", check_library_mime),
    ("a missing animation renders an error box", check_missing_animation),
    ("the full-size tab centres the document, the embed does not", check_fullsize_centering),
    ("the downloaded source centres, plain action=raw does not", check_download_centering),
    ("an in-namespace move keeps the sitelinked item", check_page_move_syncs_item),
    ("a move with no item creates one", check_move_creates_missing_item),
]


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--base-url", required=True)
    parser.add_argument("--api-url", required=True)
    parser.add_argument("--user", required=True)
    parser.add_argument("--password", default=None)
    parser.add_argument("--password-file", default=None)
    parser.add_argument("--keep", action="store_true", help="keep the scratch pages")
    args = parser.parse_args()

    if args.password is None and args.password_file is None:
        parser.error("one of --password / --password-file is required")
    password = args.password
    if password is None:
        with open(args.password_file, encoding="utf-8") as handle:
            password = handle.read().strip()

    ctx = Context(args)
    failures = 0
    try:
        login(ctx.op, ctx.api, args.user, password)
        create_scratch(ctx)
    except (FlowError, urllib.error.URLError, KeyError, ValueError) as exc:
        print(f"FAIL  setup: {exc}")
        return 1

    for label, check in CHECKS:
        try:
            check(ctx)
        except (FlowError, urllib.error.URLError, KeyError, ValueError) as exc:
            failures += 1
            print(f"FAIL  {label}: {exc}")
        else:
            print(f"ok    {label}")

    try:
        cleanup(ctx)
    except (FlowError, urllib.error.URLError, KeyError) as exc:
        failures += 1
        print(f"FAIL  cleanup: {exc}")

    if failures:
        print(f"\n{failures} check(s) failed")
        return 1
    print("\nall Animations checks passed")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
