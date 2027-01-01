#!/usr/bin/env python3
"""E2E for the issue-#7 Special pages + the v1 content form (page flows).

Drives the REAL Special-page flows against a live (login-gated) instance —
`Special:AddPerson` / `Special:AddSource` / `Special:AddCollective`
(search -> select -> review -> create, incl. harvest-on-pick and the issue-#12
hand-edition step), the manual-entry fallback (`Special:AddPerson/manual`)
and the v1 `Special:AddQuotation` form — then verifies the created items
carry the expected class, authority IDs, citation metadata and
import-provenance references. Issue #24 adds the cite-by-QID flow: a
self-cleaning scratch page with `<ref>{{#cite:…}}</ref>` + `<references/>` +
`{{#citations:}}`, asserting the footnotes and the deduped bibliography
(requires the stock Cite extension on the instance).

Usage::

    python3 tests/e2e/run_pages_e2e.py \\
        --base-url https://librescience.org \\
        --user SeedBot --password-file seed/.seedbot.pass \\
        [--keep] [--person "Grace Hopper"] [--doi 10.1371/journal.pbio.2001414] \\
        [--collective "The Beatles"]

    # heal debris from an interrupted previous run, then exit
    python3 tests/e2e/run_pages_e2e.py --user SeedBot \\
        --password-file seed/.seedbot.pass --sweep-only [--sweep-dry-run]

Exit code 0 = all flows passed. Items created by this run are DELETED at the
end (create-or-skip makes re-runs safe; --keep retains them). An automatic
pre-run sweep deletes E2E scratch pages/items older than 6 h (see
--sweep-age-hours / --no-sweep), so a cancelled run does not leak debris;
cleanup failures now fail the suite instead of only printing a warning.
Requires a user with sysop rights (delete) and edit rights (SeedBot / CIAdmin).

License: GPL-2.0-or-later
"""

from __future__ import annotations

import argparse
import base64
import html
import http.cookiejar
import json
import re
import signal
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from concurrent.futures import ThreadPoolExecutor

UA = "ronzz-wikibase-pages-e2e/1.0"

# Scratch names this suite has used over time. The pre-run sweep deletes
# pages/items matching these prefixes when their embedded unix timestamp is
# older than --sweep-age-hours, so an interrupted run does not leak debris.
SCRATCH_PREFIXES = (
    "Page-flow E2E ",
    "Manual E2E ",
    "Example Domain (E2E ",
    "PR42 verify ",
    "API-created page ",
)
SCRATCH_TS_RE = re.compile(r"(\d{10})")
CONTENT_NAMESPACES = (0, 2000, 2002, 2008, 2010, 2012, 2014, 2016, 2024)

# Auxiliary items created by create_api_item() (publisher, court, license,
# …). They have no classic page, so the page-title cleanup would miss them.
CREATED_ITEMS: list[str] = []


class FlowError(Exception):
    """Raised when a page-flow check fails."""


# ---------------------------------------------------------------- plumbing


class HostRewritingRedirect(urllib.request.HTTPRedirectHandler):
    """Rewrites redirect targets to the base URL's host.

    MediaWiki redirects (login, form success, post-PRG) use the wiki's
    canonical $wgServer — which on a docker stack is an internal container
    hostname (e.g. http://wikibase) that the runner cannot resolve. Keep the
    path, swap the host back to the base URL.
    """

    def __init__(self, base_url: str) -> None:
        self.base = urllib.parse.urlparse(base_url)

    def redirect_request(self, req, fp, code, msg, headers, newurl):
        u = urllib.parse.urlparse(newurl)
        if u.hostname and u.hostname != self.base.hostname:
            newurl = urllib.parse.urlunparse(
                (self.base.scheme, self.base.netloc, u.path, u.params, u.query, u.fragment))
        # Standard redirect semantics (RFC 7231 §6.4): 301/302/303 convert a
        # POST to a GET and drop the body — a real browser does this, and
        # nginx answers 405 Method Not Allowed for a POST to a file URL
        # (Special:SourceFile's checked-download redirect to /images/…; the
        # CI stack's Apache tolerates the bodyless re-POST, masking the bug).
        # 307/308 preserve method AND body.
        if code in (301, 302, 303) and req.get_method() == "POST":
            stripped = {k: v for k, v in req.headers.items()
                        if k.lower() not in ("content-length", "content-type")}
            return urllib.request.Request(newurl, headers=stripped, method="GET")
        return urllib.request.Request(newurl, data=req.data, headers=req.headers,
                                      method=req.get_method())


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
    # MUST go through the opener: urlopen() uses the default opener, which
    # has no cookie processor and the login token would never match.
    with op.open(req, timeout=90) as resp:
        return json.load(resp)


def wait_until(probe, timeout: float, what: str,
               initial_delay: float = 0.25, max_delay: float = 5.0):
    """Poll ``probe()`` until it returns a truthy value or ``timeout`` passes.

    The shared bounded wait for eventually-consistent server state (deferred
    updates, jobqueue work, sitelink rows). Early polls are rapid (a sub-second
    dev lag is not padded with sleeps) and the delay doubles up to
    ``max_delay`` so a genuinely slow wait does not hammer the API. Returns
    the truthy value on success; raises FlowError naming ``what`` was expected
    when the deadline passes (the timeout is a test bug or a real lag — never
    a reason to rerun the job blindly: the caller narrows the wait or the
    producer is fixed).
    """
    deadline = time.time() + timeout
    delay = initial_delay
    while True:
        value = probe()
        if value:
            return value
        if time.time() >= deadline:
            raise FlowError(f"timed out after {timeout:.0f}s waiting for {what}")
        time.sleep(delay)
        delay = min(delay * 2, max_delay)


def login(op, api: str, user: str, password: str) -> None:
    lt = api_call(op, api, {"action": "query", "meta": "tokens", "type": "login", "format": "json"})
    token = lt["query"]["tokens"]["logintoken"]
    r = api_call(op, api, {
        "action": "login", "lgname": user, "lgpassword": password,
        "lgtoken": token, "format": "json",
    }, post=True)
    if r.get("login", {}).get("result") != "Success":
        raise FlowError(f"login failed: {r.get('login', {})}")


def page_get(op, base: str, path: str) -> tuple[str, str]:
    """GET a page; returns (final url, body). An HTTP error surfaces the
    response body (MediaWiki's dev config shows exception details) so a 500
    is diagnosable from the suite output instead of a bare status."""
    req = urllib.request.Request(base + path, headers={"User-Agent": UA})
    try:
        with op.open(req, timeout=120) as resp:
            return resp.geturl(), resp.read().decode("utf-8", "replace")
    except urllib.error.HTTPError as e:
        body = e.read().decode("utf-8", "replace")
        raise FlowError(f"GET {base + path} -> HTTP {e.code}: {find_error(body)} | {body[-1800:]}") from None


def fetch_response(op, url: str) -> tuple[int, str]:
    """Status + body of a raw media fetch (no exception on 4xx — the internal
    media gate redirects anonymous readers to the copyright message page,
    whose final status is 403)."""
    req = urllib.request.Request(url, headers={"User-Agent": UA})
    try:
        with op.open(req, timeout=120) as resp:
            return resp.status, resp.read().decode("utf-8", "replace")
    except urllib.error.HTTPError as e:
        return e.code, e.read().decode("utf-8", "replace")


def wdqs_load_entity(op, base: str, data_url: str | None, qid: str) -> bool:
    """Dev/CI only: push an entity's current RDF directly into Blazegraph so
    WDQS-dependent assertions do not wait on the 0.3.156 updater retry loop
    (the CI stack's known fresh-instance quirk). No-op without --wdqs-data-url
    (production keeps its read-only proxy and relies on the updater)."""
    if not data_url:
        return False
    try:
        status, ttl = fetch_response(op, f"{base}/wiki/Special:EntityData/{qid}.ttl")
        if status != 200 or "<" not in ttl:
            print(f"  [warn] explicit WDQS load for {qid}: TTL fetch returned HTTP {status}")
            return False
        req = urllib.request.Request(
            data_url, data=ttl.encode("utf-8"), method="POST",
            headers={"User-Agent": UA, "Content-Type": "application/x-turtle"},
        )
        with op.open(req, timeout=60) as resp:
            ok = 200 <= resp.status < 300
        if not ok:
            print(f"  [warn] explicit WDQS load for {qid}: HTTP {resp.status}")
        return ok
    except Exception as exc:  # noqa: BLE001 — optional accelerator, poll fallback
        print(f"  [warn] explicit WDQS load for {qid} failed: {exc}")
        return False


def wdqs_wait_for_wikidata_id(op, sparql_url: str | None, prop_direct: str | None,
                              prop_id: str, value: str, timeout: float = 30.0) -> bool:
    """Read-only readiness poll: True once WDQS answers that some item carries
    `prop_id = value` (the duplicate guard's id signal). Returns False when no
    SPARQL endpoint was given or the deadline passes."""
    if not sparql_url or not prop_direct:
        return False
    query = (
        f"PREFIX wdt: <{prop_direct}>\n"
        f'ASK {{ ?item wdt:{prop_id} "{value.replace(chr(34), "")}" }}'
    )
    url = sparql_url + "?" + urllib.parse.urlencode({"query": query, "format": "json"})
    deadline = time.time() + timeout
    delay = 0.25
    last_error = ""
    while True:
        try:
            req = urllib.request.Request(url, headers={"User-Agent": UA})
            with op.open(req, timeout=30) as resp:
                data = json.load(resp)
            if data.get("boolean") is True:
                return True
        except Exception as exc:  # noqa: BLE001 — poll until the deadline
            last_error = str(exc)
        if time.time() >= deadline:
            if last_error:
                print(f"  [warn] WDQS readiness poll failed: {last_error}")
            return False
        time.sleep(delay)
        delay = min(delay * 2, 2.0)


def nav_action_href(body: str, key: str) -> str | None:
    """href of the skin views action `ca-<key>` (Vector renders each view as
    `<li id="ca-key"><a href="…">`)."""
    m = re.search(
        r'<li id="ca-' + re.escape(key) + r'"[^>]*>.*?<a[^>]*href="([^"]+)"',
        body, re.S)
    return html.unescape(m.group(1)) if m else None


def page_post(op, url: str, fields: dict) -> tuple[str, str]:
    req = urllib.request.Request(url, data=urllib.parse.urlencode(fields).encode(),
                                 headers={"User-Agent": UA})
    try:
        with op.open(req, timeout=180) as resp:
            return resp.geturl(), resp.read().decode("utf-8", "replace")
    except urllib.error.HTTPError as e:
        body = e.read().decode("utf-8", "replace")
        raise FlowError(f"POST {url} -> HTTP {e.code}: {body[:1500]}") from None


def page_post_multipart(op, url: str, fields: dict, files: dict) -> tuple[str, str]:
    """POST a form with file uploads (multipart/form-data). `files` maps the
    input name to (filename, bytes, content-type)."""
    boundary = "----ronzzwb" + "".join(str(i) for i in range(10))
    parts = []
    for name, value in fields.items():
        parts.append(
            f"--{boundary}\r\nContent-Disposition: form-data; name=\"{name}\"\r\n\r\n{value}\r\n"
        )
    for name, (filename, content, ctype) in files.items():
        parts.append(
            f"--{boundary}\r\nContent-Disposition: form-data; name=\"{name}\"; "
            f"filename=\"{filename}\"\r\nContent-Type: {ctype}\r\n\r\n"
        )
        parts.append(content.decode("latin-1") if isinstance(content, bytes) else content)
        parts.append("\r\n")
    parts.append(f"--{boundary}--\r\n")
    body = "".join(parts).encode("latin-1")
    req = urllib.request.Request(url, data=body, headers={
        "User-Agent": UA,
        "Content-Type": f"multipart/form-data; boundary={boundary}",
    })
    with op.open(req, timeout=180) as resp:
        return resp.geturl(), resp.read().decode("utf-8", "replace")


def edit_token(body: str) -> str:
    m = re.search(r'value="([^"]+)"[^>]*name="wpEditToken"', body)
    if not m:
        m = re.search(r'name="wpEditToken"[^>]*value="([^"]+)"', body)
    if not m:
        raise FlowError("no wpEditToken in the form")
    return m.group(1)


def ooui_widget(body: str, widget_id: str) -> dict:
    """Full data-ooui JSON of an auto-infused OOUI widget."""
    m = re.search(r"id='" + widget_id + r"'[^>]*data-ooui='([^']*)'", body)
    if not m:
        m = re.search(r"data-ooui='([^']*)'[^>]*id='" + widget_id + r"'", body)
    if not m:
        raise FlowError(f"no data-ooui for {widget_id}")
    return json.loads(m.group(1).replace("&quot;", '"').replace("&#039;", "'"))


def ooui_options(body: str, widget_id: str) -> list[dict]:
    """Options of an auto-infused OOUI widget, parsed from data-ooui JSON."""
    return ooui_widget(body, widget_id).get("options", [])


def ooui_label(opt: dict) -> str:
    lbl = opt.get("label", "")
    return lbl.get("html", "") if isinstance(lbl, dict) else str(lbl)


def find_error(body: str) -> str:
    i = body.find("failed")
    if i >= 0:
        return " ".join(re.sub(r"<[^>]+>", " ", body[max(0, i - 120):i + 220]).split())[:260]
    return ""


# ------------------------------------------------------- vocabulary lookup


def resolve_label(op, api: str, label: str, entity_type: str) -> str | None:
    """Exact-label resolution.

    Items resolve through the house `action=entitysearch` (EntityTermSearch:
    case-INSENSITIVE CONTAINS over the term store — the same engine the Add*
    comboboxes use). Upstream `wbsearchentities` is prefix-only over a
    case-sensitive VARBINARY term store, so a label differing in case or
    mid-word match never resolved there. Properties keep `wbsearchentities`
    (EntityTermSearch indexes item terms only; the vocabulary properties are
    seeded once and static, so the prefix search is not a flake source).
    """
    wanted = label.strip().lower()
    if entity_type == "item":
        r = api_call(op, api, {
            "action": "entitysearch", "search": label, "language": "en",
            "limit": 5, "format": "json",
        })
        for hit in r.get("search", []):
            if str(hit.get("label", "")).strip().lower() == wanted:
                return hit.get("id")
        return None
    r = api_call(op, api, {
        "action": "wbsearchentities", "search": label, "language": "en",
        "type": entity_type, "limit": 5, "format": "json",
    })
    for hit in r.get("search", []):
        match_text = str(hit.get("match", {}).get("text", "")).strip().lower()
        if match_text == wanted or str(hit.get("label", "")).strip().lower() == wanted:
            return hit.get("id")
    return None


def author_name_prop_id(op, api: str) -> str:
    """The free-text author property: 'author name' after the 2026-12
    generalisation; a migrated instance still answers through the legacy
    'image author' alias."""
    qid = resolve_label(op, api, "author name", "property") \
        or resolve_label(op, api, "image author", "property")
    if not qid:
        raise FlowError("vocabulary label not found: author name/image author")
    return qid


def entity_claims(op, api: str, qid: str) -> dict:
    r = api_call(op, api, {"action": "wbgetentities", "ids": qid,
                           "props": "labels|claims", "format": "json"})
    entity = r.get("entities", {}).get(qid, {})
    return entity.get("claims", {}), entity.get("labels", {}).get("en", {}).get("value", "")


def entity_descriptions(op, api: str, qid: str) -> str:
    """en description TERM of an item ('' when absent). wbgetentities
    returns terms as {lang: {language, value}} — dig out the value, same
    shape as the entity_claims label helper."""
    r = api_call(op, api, {"action": "wbgetentities", "ids": qid,
                           "props": "descriptions", "format": "json"})
    return r.get("entities", {}).get(qid, {}).get("descriptions", {}) \
        .get("en", {}).get("value", "")


def entity_aliases(op, api: str, qid: str) -> list:
    """en alias strings of an item ([] when none). The fictional-character
    alias field round-trip assertion reads this."""
    r = api_call(op, api, {"action": "wbgetentities", "ids": qid,
                           "props": "aliases", "format": "json"})
    aliases = r.get("entities", {}).get(qid, {}).get("aliases", {}).get("en", [])
    return [a.get("value", "") for a in aliases]


def page_wikitext(op, api: str, page_title: str) -> str:
    """Current wikitext of a page ('' when missing). Reads via
    action=parse prop=wikitext — on a freshly created page the parse can
    lag the afterCreate redirect by a beat, so retry like flow_final_item
    (quick early polls, backing off to 2 s; ~30 s total)."""
    deadline = time.time() + 30
    delay = 0.25
    while True:
        r = api_call(op, api, {"action": "parse", "page": page_title,
                               "prop": "wikitext", "format": "json"})
        text = r.get("parse", {}).get("wikitext", {}).get("*", "")
        if text:
            return text
        if time.time() >= deadline:
            return ""
        time.sleep(delay)
        delay = min(delay * 2, 2.0)


def first_value(claims: dict, prop_id: str):
    for stmt in claims.get(prop_id, []):
        dv = stmt.get("mainsnak", {}).get("datavalue", {}).get("value")
        if isinstance(dv, dict):
            dv = dv.get("id", dv)
        return dv
    return None


def claim_values(claims: dict, prop_id: str) -> list:
    """Every statement value of a property (the multi-value assertion —
    first_value() only returns the first)."""
    out = []
    for stmt in claims.get(prop_id, []):
        dv = stmt.get("mainsnak", {}).get("datavalue", {}).get("value")
        if isinstance(dv, dict):
            dv = dv.get("id", dv)
        out.append(dv)
    return out


def abstract_statement_texts(op, api: str, qid: str) -> list:
    """The texts of an item's monolingual-text `abstract` statements (one
    claim per language)."""
    prop = resolve_label(op, api, "abstract", "property")
    if not prop:
        raise FlowError("vocabulary property 'abstract' not found")
    claims, _ = entity_claims(op, api, qid)
    return [
        dv.get("text") for dv in claim_values(claims, prop)
        if isinstance(dv, dict)
    ]


def assert_abstract_migrated(op, api: str, qid: str, page: str, title: str, text: str) -> None:
    """The abstract is a statement now: the Source: page renders it through
    the parser function and the item carries the monolingual-text claim."""
    if "== Abstract ==" not in page or "{{#source-abstract:}}" not in page:
        raise FlowError(f"{title} missing the == Abstract == parser-function section")
    texts = abstract_statement_texts(op, api, qid)
    if text not in texts:
        raise FlowError(f"{qid} abstract statement missing {text!r} (got {texts!r})")


def has_cancel_link(body: str, qid: str) -> bool:
    """Whether the form renders a cancel button pointing at the item.

    MW 1.46's OOUIHTMLForm wraps the cancel in an OOUI ButtonWidget — an
    ``<a href>`` whose label is the nested "Cancel" span. OOUI renders its
    attributes single-quoted, so accept either quote style."""
    pattern = re.compile(
        r"""<a\b[^>]*href=['"]([^'"]+)['"][^>]*>(?:(?!</a>).)*?Cancel(?:(?!</a>).)*?</a>""",
        re.DOTALL,
    )
    return any(qid in m.group(1) for m in pattern.finditer(body))


def cancel_href(body: str) -> str:
    """The href of the form's OOUI cancel button ('' when none)."""
    pattern = re.compile(
        r"""<a\b[^>]*href=['"]([^'"]+)['"][^>]*>(?:(?!</a>).)*?Cancel(?:(?!</a>).)*?</a>""",
        re.DOTALL,
    )
    m = pattern.search(body)
    return m.group(1) if m else ""


def first_reference_url(claims: dict, prop_id: str) -> str | None:
    for stmt in claims.get(prop_id, []):
        for ref in stmt.get("references", []):
            for rp, snaks in ref.get("snaks", {}).items():
                for s in snaks:
                    if s.get("datavalue", {}).get("value", "").startswith("http"):
                        return s["datavalue"]["value"]
    return None


def assert_claim_ids(op, api: str, qid: str, where: str) -> None:
    """Every claim of the item must carry a statement id (GUID). The
    entity-page client matches server-rendered statement DOM to the entity
    JSON BY GUID (ViewFactory.getStatementGroupListView); a GUID-less
    statement never matches and renders as an EMPTY edit-mode row for
    logged-in users — the flow-services GUID bug of 2026-08-31 (every item
    created through the flows before the fix). This is the regression net:
    any flow that creates an item without claim ids fails here."""
    claims, _ = entity_claims(op, api, qid)
    missing = [pid for pid, stmts in claims.items()
               for s in stmts if not s.get("id")]
    assert not missing, \
        f"{where}: item {qid} has GUID-less claims: {missing} — {json.dumps(claims)}"


# Classic pages (Source:/Person:/Collective:) created by the Add* flows.
# The cleanup deletes the ITEM pages (entities) but never the classic pages
# (pre-existing leak: a re-run's create-or-skip + afterCreate re-points the
# sitelink, but the stale wikibase_item page property still maps the page to
# the DELETED item, so flow_final_item resolves the wrong id and the
# instance-of assertion fails). flow_final_item records the page title here
# so the cleanup removes it too — the next run re-creates a fresh page with
# a fresh mapping.
CREATED_CLASSIC_PAGES: list[str] = []


def flow_final_item(op, base: str, api: str, url: str, body: str, special: str) -> str:
    """Resolves the created item id after a flow's final submit. Item-only
    kinds redirect to Item:<id>; page-creating kinds (Person:/Source:/
    Collective:, issue follow-up) redirect through the complete/<id> finalize
    round-trip to the classic page, whose wikibase_item page property maps it
    back to the item."""
    m = re.search(r"/wiki/Item:(Q\d+)$", url)
    if m:
        qid = m.group(1)
        assert_claim_ids(op, api, qid, special)
        return qid
    m = re.search(r"/wiki/((?:Person|Source|Collective|Agent):[^?#]+)$", url)
    if m:
        page_title = urllib.parse.unquote(m.group(1)).replace("_", " ")
        # Record the classic page for the cleanup (the item deletion alone
        # leaves the page mapped to a deleted item — the re-run hazard).
        if page_title not in CREATED_CLASSIC_PAGES:
            CREATED_CLASSIC_PAGES.append(page_title)
        # The wikibase_item page property is written at parse time but its
        # page_props table row lands via the deferred LinkUpdate. On the dev
        # stack the jobrunner processes it within seconds; PRODUCTION has
        # $wgJobRunRate = 0 + a 5-min cron draining runJobs.php — the
        # property fills up to one cron cycle after creation ("expected, not
        # a regression", repo AGENTS.md). Retry for up to ~6 min with a
        # quick early poll that backs off to 15 s, so the suite is green on
        # both and does not idle 15 s on a sub-second dev lag.
        def page_item():
            r = api_call(op, api, {"action": "query", "titles": page_title,
                                   "prop": "pageprops", "format": "json"})
            for page in r.get("query", {}).get("pages", {}).values():
                qid = page.get("pageprops", {}).get("wikibase_item")
                if qid:
                    return qid
            return None

        qid = wait_until(
            page_item, 360.0,
            f"{special} page {page_title} to have a wikibase_item "
            f"(finalize step did not map the sitelink)",
            max_delay=15.0)
        assert_claim_ids(op, api, qid, special)
        return qid
    snippet = " ".join(re.sub(r"<[^>]+>", " ", re.sub(r"<(script|style).*?</\1>", " ", body, flags=re.S)).split())
    raise FlowError(f"{special} did not redirect to an item or classic page: {url} "
                    f"{find_error(body)} | {snippet[:600]}")


# ------------------------------------------------------------- page flows


def flow_search_select_create(op, base: str, api: str, special: str, search_fields: dict,
                              pick_index: int = 0, review_prefill: bool = False) -> str:
    """Runs the three-step Special page flow (search -> select -> review ->
    create, issue #12); returns the created (or reused) item id.

    With review_prefill=True (AddPerson): the REVIEW form must show the
    harvested record's Given name / Family name (authority autofill, the
    issue follow-up) — the regression that the harvest-on-pick values reach
    the form at all."""
    url, body = page_get(op, base, f"/wiki/Special:{special}")
    if "does not have permission" in body or "wpEditToken" not in body:
        raise FlowError(f"Special:{special} not usable (logged-in? got {len(body)} bytes)")
    token = edit_token(body)

    fields = dict(search_fields)
    fields["wpEditToken"] = token
    fields["wpSubmit"] = "1"
    url, body = page_post(op, url, fields)

    m = re.search(rf"/wiki/Special:{special}/([0-9a-f]+)$", url)
    if not m:
        raise FlowError(f"Special:{special} search did not redirect to a selection page: {url} {find_error(body)}")
    token = m.group(1)

    # Selection step: detailed candidate table + radio (no class field —
    # the class is chosen on the REVIEW step, where the harvested record
    # pre-selects the inferred class).
    candidates = ooui_options(body, "mw-input-wpcandidates")
    if not candidates:
        raise FlowError(f"Special:{special} selection page rendered no candidates")
    index = str(min(pick_index, len(candidates) - 1))
    token2 = edit_token(body)

    url, body = page_post(op, url, {
        "wpcandidates": index,
        "wpEditToken": token2,
        "wpSubmit": "1",
    })
    m = re.search(rf"/wiki/Special:{special}/{token}/review/{index}$", url)
    if not m:
        raise FlowError(
            f"Special:{special} select did not redirect to the review step: {url} {find_error(body)}")

    # Review step: pre-filled editable form; submit without changes (issue #12).
    if review_prefill:
        given = input_value(body, "wpgivenName")
        family = input_value(body, "wpfamilyName")
        if not given and not family:
            raise FlowError(
                f"Special:{special} review form NOT prefilled from the harvested "
                f"authority record (given={given!r}, family={family!r})")
        # Place of birth (OSM flow, osm-places feature): the harvested
        # WIKIDATA QID must never reach the field. The harvested label is
        # auto-matched on Nominatim (harvest-on-pick): a top match prefills
        # the field with the node|way|relation/<id> AND renders the
        # fetch-match-confirm banner ([Yes]/[No] — the portrait-license
        # pattern); no match leaves the field empty with the "search
        # OpenStreetMap to confirm" hint. A raw name never prefills (it
        # would fail server validation on submit).
        pob = input_value(body, "wpplaceOfBirthOsm")
        if re.match(r"^Q\d+$", pob or ""):
            raise FlowError(
                f"Special:{special} place-of-birth default is a raw Wikidata QID: "
                f"{pob!r} — the harvested QID must become a label + OSM match/hint, "
                f"never a prefilled id")
        if pob:
            if not re.match(r"^(node|way|relation)/\d+$", pob):
                raise FlowError(
                    f"Special:{special} place-of-birth default is neither an OSM id nor "
                    f"empty: {pob!r} (a harvested label must be matched or hinted, "
                    f"never prefilled as text)")
            # An auto-matched OSM id must come with the confirmation banner.
            if "wb-entity-confirm" not in body:
                raise FlowError(
                    f"Special:{special} OSM place auto-match prefilled {pob!r} "
                    f"without the fetch-match-confirm banner")
    token3 = edit_token(body)
    url, body = page_post(op, url, {
        "wpEditToken": token3,
        "wpSubmit": "1",
    })
    return flow_final_item(op, base, api, url, body, f"Special:{special}")


def item_for_page(op, api: str, title: str) -> dict | None:
    """The item sitelinked to a wiki page, or None (wbgetentities by title)."""
    r = api_call(op, api, {
        "action": "wbgetentities", "sites": "wikibase", "titles": title,
        "props": "info|labels|aliases", "format": "json", "formatversion": "2",
    })
    for entity in (r.get("entities") or {}).values():
        if entity.get("id") not in (None, "-1") and "missing" not in entity:
            return entity
    return None


def flow_redirect_directives(op, base: str, api: str) -> tuple[str, str]:
    """#ITEMREDIRECT / #ALIASREDIRECT: create a scratch Main page target + its
    item (the PageItemCreator hook), then a #ITEMREDIRECT page (own item +
    normalized #REDIRECT) and a #ALIASREDIRECT page (alias on the target item,
    no own item). Returns (target qid, item-redirect qid)."""
    stamp = int(time.time())
    csrf = api_call(op, api, {"action": "query", "meta": "tokens", "format": "json"})
    token = csrf["query"]["tokens"]["csrftoken"]

    def edit(title: str, text: str) -> None:
        r = api_call(op, api, {
            "action": "edit", "title": title, "text": text,
            "token": token, "format": "json",
        }, post=True)
        if "edit" not in r or r["edit"].get("result") != "Success":
            raise FlowError(f"action=edit {title} failed: {r}")

    target_title = f"Page-flow E2E redirect target {stamp}"
    edit(target_title, "Target page for the redirect-directive E2E.")
    target = item_for_page(op, api, target_title)
    if target is None:
        raise FlowError(f"{target_title} has no item (PageItemCreator did not run)")
    target_qid = target["id"]

    item_redirect_title = f"Page-flow E2E item redirect {stamp}"
    edit(item_redirect_title, f"#ITEMREDIRECT [[{target_title}]]")
    if page_wikitext(op, api, item_redirect_title).strip() != f"#REDIRECT [[{target_title}]]":
        raise FlowError(f"{item_redirect_title} was not normalized to #REDIRECT")
    info = api_call(op, api, {"action": "query", "titles": item_redirect_title,
                              "prop": "info", "format": "json"})
    if not any("redirect" in page for page in info["query"]["pages"].values()):
        raise FlowError(f"{item_redirect_title} is not marked as a redirect")
    redirect = item_for_page(op, api, item_redirect_title)
    if redirect is None:
        raise FlowError(f"{item_redirect_title} has no item (#ITEMREDIRECT did not create one)")
    redirect_qid = redirect["id"]
    if redirect.get("labels", {}).get("en", {}).get("value") != item_redirect_title:
        raise FlowError(f"{redirect_qid} label is not the redirect page title: {redirect.get('labels')}")

    # Wikibase's connected-redirect tracking category follows the parsed
    # content's redirect state: the fresh redirect page carries it (no other
    # categories are authored on this scratch page), and it must disappear
    # once the page is rewritten as content (the title's stale page-table
    # flag used to keep it after the redirect was removed). Match generically
    # on "has a category" / "has no category" so the localized category name
    # (French CI stack vs English production) does not matter.
    # The redirect was normalized in a deferred save whose parse can race the
    # sitelink store; force a fresh parse + LinksUpdate so the tracking
    # category is present deterministically while the page is still a redirect.
    purge = api_call(op, api, {
        "action": "purge", "titles": item_redirect_title,
        "forcelinkupdate": "1", "token": token, "format": "json",
    }, post=True)
    if "purge" not in purge:
        raise FlowError(f"action=purge {item_redirect_title} failed: {purge}")
    before_cats: list[str] = []
    for _ in range(10):
        before_cats = page_categories(op, api, item_redirect_title)
        if before_cats:
            break
        time.sleep(1)
    if not before_cats:
        raise FlowError(
            f"{item_redirect_title} has no connected-redirect tracking category while still a redirect")
    edit(item_redirect_title, "Rewritten as a content page.")
    after_cats: list[str] = []
    for _ in range(10):
        after_cats = page_categories(op, api, item_redirect_title)
        if not after_cats:
            break
        time.sleep(1)
    if after_cats:
        raise FlowError(
            f"{item_redirect_title} kept tracking category {after_cats} after ceasing to be a redirect")
    print(f"[ok] connected-redirect tracking category removed after redirect -> content ({before_cats})")

    alias_title = f"Page-flow E2E alias redirect {stamp}"
    edit(alias_title, f"#ALIASREDIRECT [[{target_title}]]")
    r = api_call(op, api, {"action": "wbgetentities", "ids": target_qid,
                           "props": "aliases", "format": "json", "formatversion": "2"})
    aliases = r.get("entities", {}).get(target_qid, {}).get("aliases", {}).get("en", [])
    if alias_title not in [a.get("value") for a in aliases]:
        raise FlowError(f"{target_qid} is missing the alias {alias_title!r}: {aliases}")
    if item_for_page(op, api, alias_title) is not None:
        raise FlowError(f"{alias_title} got its own item; #ALIASREDIRECT must not create one")

    for title in (target_title, item_redirect_title, alias_title):
        if title not in CREATED_CLASSIC_PAGES:
            CREATED_CLASSIC_PAGES.append(title)
    return target_qid, redirect_qid


def flow_manual(op, base: str, api: str, special: str, label: str, class_item: str,
                extra_fields: dict | None = None) -> str:
    """Manual-entry fallback (issue #12): Special:<name>/manual creates from
    blank (no external record). extra_fields carries additional review-form
    fields (e.g. the person birth/death facts), keyed as wp<FieldName>.

    AddPerson (issue #35) has NO label field — the label is the full name
    derived from given/family. The flow splits the label mechanically
    (last word = family, the NameSplitter convention) so the derived label
    equals the input."""
    url, body = page_get(op, base, f"/wiki/Special:{special}/manual")
    token = edit_token(body)
    fields = {"wpclass": class_item, "wpEditToken": token, "wpSubmit": "1"}
    if special == "AddPerson":
        given, _, family = label.rpartition(" ")
        # HTMLForm keeps the field-name case: 'givenName' -> 'wpgivenName'.
        fields["wpgivenName"] = given
        fields["wpfamilyName"] = family
    else:
        fields["wplabel"] = label
    if extra_fields:
        fields.update(extra_fields)
    url, body = page_post(op, url, fields)
    return flow_final_item(op, base, api, url, body, f"Special:{special}/manual")


def flow_agent_api(op, base: str, api: str, agent_class: str,
                   developer_qid: str) -> str:
    """action=addsemanticentity kind=agent — the machine-client path the MCP
    tool uses: label-driven item, fixed agent class, developer/website/
    Wikidata statements, Agent: page + sitelink."""
    label = f"Page-flow E2E agent API {int(time.time())}"
    csrf = api_call(op, api, {"action": "query", "meta": "tokens", "format": "json"})
    token = csrf["query"]["tokens"]["csrftoken"]
    r = api_call(op, api, {
        "action": "addsemanticentity", "kind": "agent",
        "label": label,
        "description": "agent API E2E description",
        "developer": developer_qid,
        "officialWebsite": "https://example.org/agent-api",
        "wikidataId": "Q42",
        "token": token, "format": "json",
    }, post=True)
    semantic = r.get("semantic") or {}
    if not semantic.get("created"):
        raise FlowError(f"action=addsemanticentity agent failed: {r}")
    qid = semantic.get("entityId")
    page = semantic.get("pageTitle")
    if not qid or not page:
        raise FlowError(f"addsemanticentity agent returned no entity/page: {semantic}")
    if not page.startswith("Agent:"):
        raise FlowError(f"agent classic page is {page!r}, not an Agent: page")
    assert_claim_ids(op, api, qid, "action=addsemanticentity agent")
    return qid


def flow_agent_manual(op, base: str, api: str, agent_class: str,
                      developer_qid: str) -> str:
    """Special:AddAgent/manual — the browser form: label, description, alias,
    developer, website and Wikidata ID; then the Agent: page + overview."""
    label = f"Page-flow E2E agent manual {int(time.time())}"
    qid = flow_manual(op, base, api, "AddAgent", label, agent_class, {
        "wpdescription": "agent manual E2E description",
        "wpalias": "agent E2E alias",
        "wpdeveloper": developer_qid,
        "wpwebsite": "https://example.org/agent-manual",
    })
    return qid


def flow_entitysearch_namespaces(op, base: str, api: str, person_qid: str,
                                  agent_qid: str) -> None:
    """The content forms' Source combobox is scoped to Source:/Person:/Agent:
    pages: the entitysearch module's namespace filter includes the Person:
    and Agent: items with namespaces=2010|2024 and excludes them with
    namespaces=2012 (Source only). The AddQuotation source widget carries
    the scope in data-ooui."""
    params = {"action": "entitysearch", "search": "Page-flow E2E",
              "language": "en", "limit": 50, "format": "json"}
    r = api_call(op, api, {**params, "namespaces": "2010|2024"})
    ids = {row.get("id") for row in r.get("search", [])}
    if person_qid not in ids or agent_qid not in ids:
        raise FlowError(
            f"entitysearch namespaces=2010|2024 missing {person_qid}/{agent_qid}: {sorted(ids)}")
    r2 = api_call(op, api, {**params, "namespaces": "2012"})
    excluded = {row.get("id") for row in r2.get("search", [])}
    if person_qid in excluded or agent_qid in excluded:
        raise FlowError(
            f"entitysearch namespaces=2012 leaked {person_qid}/{agent_qid}: {sorted(excluded)}")
    url, body = page_get(op, base, "/wiki/Special:AddQuotation")
    if "wbNamespaces" not in body:
        raise FlowError("Special:AddQuotation source widget is missing wbNamespaces")
    if "2010" not in body or "2024" not in body:
        raise FlowError("Special:AddQuotation wbNamespaces does not include Person/Agent")


def flow_update_agent(op, base: str, api: str, qid: str, new_description: str) -> None:
    """Special:UpdateAgent/<qid>: the AddAgent fields prefilled from the item;
    a changed description updates it and the other statements survive."""
    url, body = page_get(op, base, f"/wiki/Special:UpdateAgent/{qid}")
    if "Update an agent" not in body:
        raise FlowError(f"Special:UpdateAgent/{qid} did not render: {find_error(body)}")
    label = input_value(body, "wplabel")
    if not label:
        raise FlowError(f"UpdateAgent/{qid} did not prefill the label: {find_error(body)}")
    token = edit_token(body)
    url, body = page_post(op, url, {
        "wplabel": label,
        "wpdescription": new_description,
        "wpalias": input_value(body, "wpalias"),
        "wpdeveloper": input_value(body, "wpdeveloper"),
        "wpwebsite": input_value(body, "wpwebsite"),
        "wpclass": input_value(body, "wpclass"),
        "wpEditToken": token, "wpSubmit": "1",
    })
    if qid not in url:
        raise FlowError(f"UpdateAgent/{qid} did not redirect to the item: {url} {find_error(body)}")


def flow_software_manual(op, base: str, api: str, label: str, class_item: str,
                         license_qid: str,
                         extra_fields: dict | None = None) -> tuple[str, str]:
    """Special:AddSoftware/manual — create from blank (no authority record),
    following the /complete/<qid> finalize redirect to the FOSS page.

    Unlike the search flow, the manual path ALWAYS creates a fresh item
    (create-or-skip cannot reuse a timestamped label), so it deterministically
    exercises the multi-value entity fields: extra_fields carries comma-
    separated item ids, e.g. {"wphasUse": "Q1, Q2"}.

    Returns (item qid, FOSS page title).
    """
    url, body = page_get(op, base, "/wiki/Special:AddSoftware/manual")
    token = edit_token(body)
    fields = {
        "wplabel": label,
        "wpclass": class_item,
        "wplicense": license_qid,
        "wpEditToken": token,
        "wpSubmit": "1",
    }
    if extra_fields:
        fields.update(extra_fields)
    url, body = page_post(op, url, fields)
    m = re.search(r"/wiki/(FOSS:[^?#]+)$", url)
    if not m:
        raise FlowError(
            f"AddSoftware/manual did not redirect to a FOSS page: {url} {find_error(body)}")
    page_title = urllib.parse.unquote(m.group(1)).replace("_", " ")

    r = api_call(op, api, {"action": "query", "titles": page_title,
                           "prop": "pageprops", "format": "json"})
    qid = None
    for page in r.get("query", {}).get("pages", {}).values():
        qid = page.get("pageprops", {}).get("wikibase_item")
    if not qid:
        raise FlowError(f"AddSoftware/manual page {page_title} has no wikibase_item "
                        f"(finalize step did not map the sitelink)")
    return qid, page_title


def flow_software_manual_unknown_license(op, base: str, api: str, label: str,
                                         class_item: str, software_class: str,
                                         instance_of_prop: str) -> tuple[str, str]:
    """Special:AddSoftware/manual with the "Unknown license" opt-out (the
    Q2721 regression): no license statement, and the license-less default is
    the NON-FOSS Software: page + software class — never FOSS."""
    url, body = page_get(op, base, "/wiki/Special:AddSoftware/manual")
    token = edit_token(body)
    fields = {
        "wplabel": label,
        "wpclass": class_item,
        "wplicenseUnknown": "1",
        "wpEditToken": token,
        "wpSubmit": "1",
    }
    url, body = page_post(op, url, fields)
    m = re.search(r"/wiki/(Software:[^?#]+)$", url)
    if not m:
        raise FlowError(
            f"AddSoftware/manual (unknown license) did not redirect to a Software: page: "
            f"{url} {find_error(body)}")
    page_title = urllib.parse.unquote(m.group(1)).replace("_", " ")

    r = api_call(op, api, {"action": "query", "titles": page_title,
                           "prop": "pageprops", "format": "json"})
    qid = None
    for page in r.get("query", {}).get("pages", {}).values():
        qid = page.get("pageprops", {}).get("wikibase_item")
    if not qid:
        raise FlowError(f"AddSoftware/manual (unknown license) page {page_title} has no wikibase_item")
    claims, _ = entity_claims(op, api, qid)
    assert first_value(claims, instance_of_prop) == software_class, \
        f"{qid} instance-of != software (an unknown license must never be classified FOSS); " \
        f"claims: {json.dumps(claims)}"
    return qid, page_title


def flow_software_manual_pagekind(op, base: str, api: str, label: str, class_item: str,
                                  license_qid: str, expected_ns: str,
                                  expected_class: str, instance_of_prop: str,
                                  page_kind: str | None = None) -> tuple[str, str]:
    """Special:AddSoftware/manual — the FOSS:/Software: classic-page split.

    Creates from blank WITH a license (wplicense), optionally overriding the
    license-derived default via wppageKind (the per-create radio), and asserts
    the finalize redirect lands in the expected namespace AND the created item
    carries the expected class (the item class follows the page kind: FOSS:
    page ↔ free and open-source software, Software: page ↔ software — a
    non-FOSS item must never carry the FOSS class). Returns (item qid, page
    title).
    """
    url, body = page_get(op, base, "/wiki/Special:AddSoftware/manual")
    token = edit_token(body)
    fields = {
        "wplabel": label,
        "wpclass": class_item,
        "wplicense": license_qid,
        "wpEditToken": token,
        "wpSubmit": "1",
    }
    if page_kind is not None:
        fields["wppageKind"] = page_kind
    url, body = page_post(op, url, fields)
    m = re.search(rf"/wiki/({expected_ns}:[^?#]+)$", url)
    if not m:
        raise FlowError(
            f"AddSoftware/manual did not redirect to a {expected_ns} page: {url} {find_error(body)}")
    page_title = urllib.parse.unquote(m.group(1)).replace("_", " ")

    r = api_call(op, api, {"action": "query", "titles": page_title,
                           "prop": "pageprops", "format": "json"})
    qid = None
    for page in r.get("query", {}).get("pages", {}).values():
        qid = page.get("pageprops", {}).get("wikibase_item")
    if not qid:
        raise FlowError(f"AddSoftware/manual {expected_ns} page {page_title} has no "
                        f"wikibase_item (finalize step did not map the sitelink)")
    claims, _ = entity_claims(op, api, qid)
    assert first_value(claims, instance_of_prop) == expected_class, \
        f"{qid} instance-of != {expected_class} (the class must follow the page kind); " \
        f"claims: {json.dumps(claims)}"
    return qid, page_title


def flow_cite_collective_author(op, base: str, api: str, collective_class: str) -> tuple[str, str, str]:
    """The collective-author citation regression ("Foundation, W."): an author
    item classified as a collective (NOT a person) must render as a CSL
    literal name in the citation output, never a split given/family. Creates
    the collective via action=addsemanticentity and a quotation attributed to
    it via action=addspecialcontent, then asserts the APA citation carries the
    collective label verbatim. Returns (collective qid, quotation qid,
    collective page title or None)."""
    csrf = api_call(op, api, {"action": "query", "meta": "tokens", "format": "json"})
    token = csrf["query"]["tokens"]["csrftoken"]
    stamp = int(time.time())
    collective_label = f"Wikimedia Foundation E2E {stamp}"
    r = api_call(op, api, {
        "action": "addsemanticentity", "kind": "collective",
        "label": collective_label, "collectiveClass": collective_class,
        "token": token, "format": "json",
    }, post=True)
    if "semantic" not in r or not r["semantic"].get("created"):
        raise FlowError(f"action=addsemanticentity collective creation failed: {r}")
    collective_qid = r["semantic"]["entityId"]
    collective_page = r["semantic"].get("pageTitle")
    assert_claim_ids(op, api, collective_qid, "action=addsemanticentity collective")

    r2 = api_call(op, api, {
        "action": "addspecialcontent", "kind": "quotation",
        "label": f"E2E quotation by the Foundation {stamp}",
        "content": f"Words of the Foundation {stamp}",
        "attributedTo": collective_qid, "language": "en",
        "token": token, "format": "json",
    }, post=True)
    if "content" not in r2 or not r2["content"].get("created"):
        raise FlowError(f"action=addspecialcontent quotation creation failed: {r2}")
    quote_qid = r2["content"]["entityId"]
    assert_claim_ids(op, api, quote_qid, "action=addspecialcontent quotation")

    out = api_call(op, api, {
        "action": "citation", "entity": quote_qid,
        "style": "apa", "output": "text", "format": "json",
    })
    citation = out.get("citation")
    if not isinstance(citation, str) or citation.strip() == "":
        raise FlowError(f"citation for {quote_qid} returned nothing: {out!r}")
    # Regression: the collective label must appear VERBATIM — the bug split
    # "Wikimedia Foundation" into given/family ("Foundation, W.") and mangled
    # the name into initials.
    if collective_label not in citation:
        raise FlowError(
            f"collective author not rendered as a literal name in the citation; "
            f"got: {citation[:300]!r} (expected to contain {collective_label!r})")
    if re.search(r"Foundation, [A-Z]", citation):
        raise FlowError(f"collective author still split like a personal name: {citation[:200]!r}")
    print(f"[ok] cite collective author -> {quote_qid} cites {collective_qid}: "
          f"literal name in APA output")
    return collective_qid, quote_qid, collective_page


def flow_software(op, base: str, api: str, name: str, license_qid: str) -> tuple[str, str]:
    """Special:AddSoftware search -> select -> review -> create (issue #26).

    Unlike the other flows, success redirects to the created FOSS: page (the
    item + page + sitelink are created together). Returns (item qid, FOSS
    page title) — the qid is resolved from the page's wikibase_item property.
    """
    url, body = page_get(op, base, "/wiki/Special:AddSoftware")
    if "does not have permission" in body or "wpEditToken" not in body:
        raise FlowError(f"Special:AddSoftware not usable (logged-in? got {len(body)} bytes)")
    token = edit_token(body)
    url, body = page_post(op, url, {"wpname": name, "wpEditToken": token, "wpSubmit": "1"})
    m = re.search(r"/wiki/Special:AddSoftware/([0-9a-f]+)$", url)
    if not m:
        raise FlowError(
            f"AddSoftware search did not redirect to a selection page: {url} {find_error(body)}")
    token = m.group(1)

    # Selection step: detailed candidate table + radio (no class field —
    # the class is chosen on the REVIEW step, where the harvested record
    # pre-selects the inferred class).
    candidates = ooui_options(body, "mw-input-wpcandidates")
    if not candidates:
        raise FlowError("AddSoftware selection page rendered no candidates")
    token2 = edit_token(body)
    url, body = page_post(op, url, {
        "wpcandidates": "0",
        "wpEditToken": token2,
        "wpSubmit": "1",
    })
    m = re.search(rf"/wiki/Special:AddSoftware/{token}/review/0$", url)
    if not m:
        raise FlowError(
            f"AddSoftware select did not redirect to the review step: {url} {find_error(body)}")

    # Review step: submit the pre-filled form unchanged, but pick a known
    # FOSS license — the license field is required on create (the
    # "Unknown license" checkbox is the explicit opt-out).
    token3 = edit_token(body)
    url, body = page_post(op, url, {
        "wplicense": license_qid,
        "wpEditToken": token3,
        "wpSubmit": "1",
    })
    m = re.search(r"/wiki/(FOSS:[^?#]+)$", url)
    if not m:
        raise FlowError(f"AddSoftware review did not redirect to a FOSS page: {url} {find_error(body)}")
    page_title = urllib.parse.unquote(m.group(1)).replace("_", " ")

    # The created item is the page's wikibase_item (pageproperty, set from
    # the sitelink at parse time).
    r = api_call(op, api, {"action": "query", "titles": page_title,
                           "prop": "pageprops", "format": "json"})
    qid = None
    for page in r.get("query", {}).get("pages", {}).values():
        qid = page.get("pageprops", {}).get("wikibase_item")
    if not qid:
        # Diagnostics: raw page state (existence, revisions, props) so a
        # failure pinpoints whether the finalize edit ran and the parse
        # mapped the page.
        diag = api_call(op, api, {"action": "query", "titles": page_title,
                                  "prop": "revisions|pageprops",
                                  "rvprop": "ids|timestamp|comment", "format": "json"})
        raise FlowError(f"FOSS page {page_title} has no wikibase_item page property "
                        f"(sitelink missing?); raw: {json.dumps(diag)}")
    return qid, page_title


def flow_software_logo(op, base: str, api: str, label: str, class_item: str,
                       license_qid: str) -> tuple[str, str]:
    """Special:AddSoftware/manual with a LOCAL LOGO upload (issue follow-up):
    posts a 1x1 PNG via multipart (behind the logoInclude toggle, with the
    now-mandatory license), then verifies the created item carries the
    image statement, the File:<label>-logo.png page exists and the FOSS page
    skeleton passes the logo to the infobox. Returns (qid, FOSS page title)."""
    # 1x1 transparent PNG.
    png = base64.b64decode(
        "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=="
    )
    url, body = page_get(op, base, "/wiki/Special:AddSoftware/manual")
    token = edit_token(body)
    url, body = page_post_multipart(op, url, {
        "wplabel": label,
        "wpclass": class_item,
        # The software license is required on create; the logo license is
        # separately mandatory when a logo is provided.
        "wplicense": license_qid,
        "wplogoInclude": "1",
        "wplogoMode": "file",
        "wplogoLicense": license_qid,
        "wplogoAuthor": "E2E Logo Author",
        "wplogoLicenseInfo": "E2E license note",
        "wpEditToken": token,
        "wpSubmit": "1",
    }, {
        # The OOUI form renders wp + field key as-is: "logoFile" -> "wplogoFile".
        "wplogoFile": ("logo.png", png, "image/png"),
    })
    m = re.search(r"/wiki/(FOSS:[^?#]+)$", url)
    if not m:
        # Diagnostics: surface the server-side logo-upload warning box, which
        # carries the verifyUpload/performUpload reason (e.g. uploads
        # disabled, MIME mismatch).
        diag = re.sub(r"<[^>]+>", " ", body)
        i = diag.find("Logo upload failed")
        hint = " ".join(diag[max(0, i - 60):i + 220].split())[:260] if i >= 0 else find_error(body)
        raise FlowError(
            f"AddSoftware/manual (logo) did not redirect to a FOSS page: {url} {hint}")
    page_title = urllib.parse.unquote(m.group(1)).replace("_", " ")

    r = api_call(op, api, {"action": "query", "titles": page_title,
                           "prop": "pageprops", "format": "json"})
    qid = None
    for page in r.get("query", {}).get("pages", {}).values():
        qid = page.get("pageprops", {}).get("wikibase_item")
    if not qid:
        raise FlowError(f"AddSoftware/manual (logo) page {page_title} has no wikibase_item")
    return qid, page_title
def flow_person(op, base: str, api: str, name: str) -> str:
    # review_prefill=True (issue follow-up): the review form must show the
    # harvested authority record's given/family names — the end-to-end proof
    # of the "Given name / Family name auto-fill from external authority
    # records" behaviour on Special:AddPerson.
    return flow_search_select_create(op, base, api, "AddPerson", {"wpname": name},
                                     review_prefill=True)


def flow_source_class_first(op, base: str, api: str, class_key: str, search_fields: dict,
                            review_extra: dict | None = None, pick_index: int = 0) -> str:
    """Class-first AddSource flow (issue follow-up): class picker ->
    class-scoped search -> selection (hidden class) -> review (authors +
    class extras) -> create. Returns the created (or reused) item id."""
    url, body = page_get(op, base, "/wiki/Special:AddSource")
    if "does not have permission" in body or "wpEditToken" not in body:
        raise FlowError(f"Special:AddSource not usable (logged-in? got {len(body)} bytes)")
    token = edit_token(body)
    url, body = page_post(op, url, {"wpclass": class_key, "wpEditToken": token, "wpSubmit": "1"})
    m = re.search(rf"/wiki/Special:AddSource/{class_key}$", url)
    if not m:
        raise FlowError(f"AddSource class picker did not route to {class_key}: {url} {find_error(body)}")
    token = edit_token(body)
    fields = dict(search_fields)
    fields["wpEditToken"] = token
    fields["wpSubmit"] = "1"
    # The external authority lookup (e.g. the Wikidata SPARQL provider) can
    # time out on a slow CI runner; retry the search once before failing.
    for attempt in range(3):
        url, body = page_post(op, url, fields)
        m = re.search(rf"/wiki/Special:AddSource/{class_key}/([0-9a-f]+)$", url)
        if m:
            break
        if attempt < 2 and re.search(
                r"WikidataWorkProvider: HTTP request .* failed|Operation timed out", body):
            time.sleep(2)
            continue
        break
    if not m:
        snippet = re.sub(r"\s+", " ", re.sub(r"<[^>]+>", " ", body))[:700]
        raise FlowError(
            f"AddSource/{class_key} search did not redirect to a selection page: "
            f"{url} {find_error(body)} | {snippet}")
    token = m.group(1)

    # Regression (Add*-expiry fix): the candidate records live in a long-TTL
    # object-stash entry keyed by the token, not only the MediaWiki session.
    # A cookieless request — the session entry having expired, or a different
    # browser — must still render the candidate list (the reported
    # "The search results have expired." after a long review edit).
    _, anon_body = page_get(
        make_opener(base), base, f"/wiki/Special:AddSource/{class_key}/{token}")
    if not ooui_options(anon_body, "mw-input-wpcandidates"):
        raise FlowError(
            f"AddSource/{class_key} candidates lost without the session cookie "
            f"(token {token}): {find_error(anon_body)}")

    candidates = ooui_options(body, "mw-input-wpcandidates")
    if not candidates:
        raise FlowError(f"AddSource/{class_key} selection page rendered no candidates")
    index = str(min(pick_index, len(candidates) - 1))
    token2 = edit_token(body)
    url, body = page_post(op, url, {
        "wpcandidates": index,
        "wpEditToken": token2,
        "wpSubmit": "1",
    })
    m = re.search(rf"/wiki/Special:AddSource/{class_key}/{token}/review/{index}$", url)
    if not m:
        raise FlowError(
            f"AddSource/{class_key} select did not redirect to the review step: {url} {find_error(body)}")

    token3 = edit_token(body)
    review = {"wpEditToken": token3, "wpSubmit": "1"}
    if review_extra:
        review.update(review_extra)
    url, body = page_post(op, url, review)
    if "/content" in url:
        raise FlowError(f"AddSource/{class_key} review still routed to a content step: {url}")
    return flow_final_item(op, base, api, url, body, f"AddSource/{class_key}")


def flow_source_class_manual(op, base: str, api: str, class_key: str, fields: dict) -> str:
    """Class-first manual flow: Special:AddSource/<classKey>/manual creates
    from blank with the class-scoped fields (the class is a hidden field)."""
    url, body = page_get(op, base, f"/wiki/Special:AddSource/{class_key}/manual")
    token = edit_token(body)
    post = {"wpEditToken": token, "wpSubmit": "1"}
    post.update(fields)
    url, body = page_post(op, url, post)
    if "/manual/content" in url:
        raise FlowError(f"AddSource/{class_key}/manual still routed to a content step: {url}")
    return flow_final_item(op, base, api, url, body, f"AddSource/{class_key}/manual")


def input_value(body: str, field: str) -> str:
    """value attribute of an <input name="wp<FieldName>">. OOUI php-mode
    inputs render with SINGLE-quoted attributes ('name=... value=...') while
    plain hidden inputs use double quotes — match either quote style and
    either attribute order."""
    field_re = re.escape(field)
    for quote in ('"', "'"):
        for pattern in (
            r"name=" + quote + field_re + quote + r"[^>]*\bvalue=" + quote + r"([^" + quote + r"]*)" + quote,
            r"\bvalue=" + quote + r"([^" + quote + r"]*)" + quote + r"[^>]*name=" + quote + field_re + quote,
        ):
            m = re.search(pattern, body)
            if m:
                return m.group(1)
    return ""


def textarea_value(body: str, field: str) -> str:
    """Content of a <textarea name="wp<FieldName>"> — OOUI php-mode renders
    textarea content BETWEEN the tags (a value attribute does not exist), so
    input_value() cannot read it. Match either attribute quote style."""
    field_re = re.escape(field)
    for quote in ('"', "'"):
        m = re.search(
            r"<textarea[^>]*name=" + quote + field_re + quote + r"[^>]*>(.*?)</textarea>",
            body, re.S)
        if m:
            return m.group(1)
    return ""


def oo_select_option_labels(body: str, widget_id: str) -> list:
    """Ordered option labels of an OOUI DropdownInputWidget/RadioSelect widget
    (identified by its 'mw-input-<field>' id) from the widget's data-ooui
    JSON. Used to assert picker ORDER (alphabetical) — the rendered <select>
    options are not reliable to parse."""
    m = re.search(
        r"id='" + re.escape(widget_id) + r"'[^>]*data-ooui='([^']*)'", body, re.S)
    if not m:
        m = re.search(
            r'id="' + re.escape(widget_id) + r'"[^>]*data-ooui="([^"]*)"', body, re.S)
    if not m:
        raise FlowError(f"{widget_id}: OOUI widget data-ooui not found")
    raw = m.group(1).replace("&quot;", '"').replace("&#39;", "'")
    return re.findall(r'"data":"[^"]*","label":(?:\{"html":)?"([^"]*)"', raw)


def flow_manual_link_from(op, base: str, body: str, special: str) -> str:
    """The tokenised 'create manually' href in a search-result page (zero-hit
    AND selection pages both carry it since issue #35).

    Title::getFullURL() canonicalises SPECIAL pages to
    /w/index.php?title=Special:.../manual&token=<hex> (not the /wiki/ article
    path) — parse the href generically and return the path+query for page_get.
    """
    m = re.search(r'href="([^"]*Special:' + re.escape(special) + r'/manual[^"]*token=[0-9a-f]+[^"]*)"', body)
    if not m:
        raise FlowError(f"{special} search page offers no tokenised manual link: {find_error(body)}")
    href = m.group(1).replace("&amp;", "&")
    u = urllib.parse.urlparse(href)
    return (u.path or "/") + ("?" + u.query if u.query else "")


def flow_person_manual_autofill(op, base: str, api: str, name: str) -> tuple[str, str]:
    """Search autofill (issue #35): Special:AddPerson name search -> the page
    offers 'create manually' with a token; the manual form is prefilled
    (given = every word except the last, family = last word, per
    NameSplitter). Submits the prefilled form; returns (qid, derived label)."""
    url, body = page_get(op, base, "/wiki/Special:AddPerson")
    token = edit_token(body)
    url, body = page_post(op, url, {"wpname": name, "wpEditToken": token, "wpSubmit": "1"})
    manual_path = flow_manual_link_from(op, base, body, "AddPerson")
    url2, body2 = page_get(op, base, manual_path)
    expected_given, _, expected_family = name.rpartition(" ")
    given = input_value(body2, "wpgivenName")
    family = input_value(body2, "wpfamilyName")
    if given != expected_given or family != expected_family:
        raise FlowError(
            f"AddPerson manual form not autofilled from the name search: "
            f"given {given!r}/{family!r} != {expected_given!r}/{expected_family!r}")
    token2 = edit_token(body2)
    url3, body3 = page_post(op, url2, {
        "wpgivenName": given, "wpfamilyName": family,
        # A description with no fetched biography: the Person: page must
        # render it as the == Overview == placeholder (the description-
        # as-placeholder contract, see SpecialAddPerson::pageSkeleton).
        "wpdescription": "Person-flow E2E placeholder description",
        "wpEditToken": token2, "wpSubmit": "1",
    })
    qid = flow_final_item(op, base, api, url3, body3, "AddPerson/manual (autofill)")
    return qid, name


def flow_source_book_manual_autofill(op, base: str, api: str, title: str,
                                     author_qid: str) -> str:
    """Search autofill (issue #35): AddSource/book title+entity-author search
    -> tokenised manual link -> the manual form is prefilled (title and
    authors carried). Submits the prefilled form; returns the created qid."""
    url, body = page_get(op, base, "/wiki/Special:AddSource/book")
    token = edit_token(body)
    url, body = page_post(op, url, {
        "wptitle": title, "wpauthor": author_qid, "wpauthorMode": "entity",
        "wpEditToken": token, "wpSubmit": "1",
    })
    manual_path = flow_manual_link_from(op, base, body, "AddSource/book")
    url2, body2 = page_get(op, base, manual_path)
    # The manual title default carries the AddSource class-disambiguation
    # suffix (" (Book)" — the label convention): the autofilled search title
    # plus the class label.
    if input_value(body2, "wptitle") != title + " (Book)":
        raise FlowError(f"AddSource/book manual title not autofilled (with the (Book) "
                        f"suffix) from the search: {find_error(body2)}")
    if input_value(body2, "wpauthors") != author_qid:
        raise FlowError(f"AddSource/book manual authors not autofilled (entity mode): {find_error(body2)}")
    token2 = edit_token(body2)
    url3, body3 = page_post(op, url2, {
        "wptitle": title, "wpauthors": author_qid,
        "wpEditToken": token2, "wpSubmit": "1",
    })
    return flow_final_item(op, base, api, url3, body3, "AddSource/book/manual (autofill)")


def flow_source_manual_author_confirm(op, base: str, api: str, title: str,
                                      author_name: str) -> tuple[str, str]:
    """Autofill-confirm flow: AddSource/book FREE-TEXT author search — the
    typed name (wpauthorMode=text) fuzzy-matches an existing person item; the
    manual form prefills wpauthors with the matched Q-id AND renders the
    .wb-entity-confirm banner ("we think this corresponds to …"). Returns
    (created qid, matched author id)."""
    matched = resolve_label(op, api, author_name, "item")
    if not matched:
        raise FlowError(f"author {author_name!r} is not an existing item — the banner flow needs one")
    url, body = page_get(op, base, "/wiki/Special:AddSource/book")
    token = edit_token(body)
    url, body = page_post(op, url, {
        "wptitle": title, "wpauthor": author_name, "wpauthorMode": "text",
        "wpEditToken": token, "wpSubmit": "1",
    })
    manual_path = flow_manual_link_from(op, base, body, "AddSource/book")
    url2, body2 = page_get(op, base, manual_path)
    if input_value(body2, "wpauthors") != matched:
        raise FlowError(
            f"free-text author {author_name!r} not fuzzy-matched to {matched}: "
            f"got {input_value(body2, 'wpauthors')!r} {find_error(body2)}")
    if "wb-entity-confirm" not in body2:
        raise FlowError(f"manual form missing the entity-confirm banner for the author: {find_error(body2)}")
    token2 = edit_token(body2)
    url3, body3 = page_post(op, url2, {
        "wptitle": title, "wpauthors": matched,
        "wpEditToken": token2, "wpSubmit": "1",
    })
    qid = flow_final_item(op, base, api, url3, body3, "AddSource/book/manual (author confirm)")
    return qid, matched


def flow_update_button(op, base: str, qid: str, update_special: str) -> None:
    """Update-flow button (autofill-confirm-update): the Item page carries
    the wbUpdateBasicInfoUrl config pointing at the Special:Update* page
    (server-side class detection; updatebutton.js renders the button under
    the title)."""
    url, body = page_get(op, base, f"/wiki/Item:{qid}")
    m = re.search(r'"wbUpdateBasicInfoUrl"\s*:\s*"([^"]*Special:' + re.escape(update_special)
                  + r"/" + re.escape(qid) + r'(?:\?[^"]*)?)"', body)
    if not m:
        raise FlowError(
            f"Item:{qid} page carries no update-button URL for {update_special}: "
            f"{find_error(body)}")
    print(f"[ok] Item:{qid} -> update button -> {m.group(1)}")


def flow_update_person(op, base: str, api: str, qid: str, new_description: str) -> str:
    """Update flow: Special:UpdatePerson/<qid> renders the AddPerson review
    fields prefilled from the item's statements; a changed description
    UPDATES the item (the other statements are preserved). Returns the final
    URL. The POST mirrors a browser: every visible form field is submitted
    (hide-if-hidden fields are not), so untouched statements survive."""
    url, body = page_get(op, base, f"/wiki/Special:UpdatePerson/{qid}")
    if "Update a person" not in body:
        raise FlowError(f"Special:UpdatePerson/{qid} did not render: {find_error(body)}")
    if not has_cancel_link(body, qid):
        raise FlowError(f"Special:UpdatePerson/{qid} is missing a Cancel link to the item")
    given = input_value(body, "wpgivenName")
    family = input_value(body, "wpfamilyName")
    if not given or not family:
        raise FlowError(f"UpdatePerson/{qid} did not prefill given/family: {find_error(body)}")
    class_item = input_value(body, "wpclass")
    token = edit_token(body)
    url, body = page_post(op, url, {
        "wpgivenName": given, "wpfamilyName": family,
        "wpdescription": new_description,
        "wpdateOfBirth": input_value(body, "wpdateOfBirth"),
        "wpplaceOfBirthOsm": input_value(body, "wpplaceOfBirthOsm"),
        # The parallel place-label hidden fields (osm-places follow-up): a
        # real browser submits them alongside their OSM ids.
        "wpplaceOfBirthOsmLabel": input_value(body, "wpplaceOfBirthOsmLabel"),
        "wpdeceased": "1",  # the item under test has death facts — toggle open
        "wpdateOfDeath": input_value(body, "wpdateOfDeath"),
        "wpplaceOfDeathOsm": input_value(body, "wpplaceOfDeathOsm"),
        "wpplaceOfDeathOsmLabel": input_value(body, "wpplaceOfDeathOsmLabel"),
        "wpclass": class_item,
        "wpEditToken": token, "wpSubmit": "1",
    })
    if qid not in url:
        raise FlowError(f"UpdatePerson/{qid} did not redirect to the item: {url} {find_error(body)}")
    return url


def flow_update_person_clear(op, base: str, api: str, qid: str) -> str:
    """Update clear semantics (PR2): on Special:UpdatePerson/<qid> a BLANKED
    statement field (place of death) removes its statement, while a blanked
    TERM (description) keeps its no-clobber behaviour. The hidden
    updateSnapshot is sent exactly as the form rendered it (the server only
    removes when the item is unchanged since form-open). Also asserts the
    update page renders the '(replacing existing)' portrait toggle wording.
    Returns the final URL."""
    url, body = page_get(op, base, f"/wiki/Special:UpdatePerson/{qid}")
    if "Update a person" not in body:
        raise FlowError(f"Special:UpdatePerson/{qid} did not render: {find_error(body)}")
    if "wpimageEntries" not in body or "wb-media-editor" not in body:
        raise FlowError(f"UpdatePerson/{qid} missing the multi-image editor")
    given = input_value(body, "wpgivenName")
    family = input_value(body, "wpfamilyName")
    class_item = input_value(body, "wpclass")
    token = edit_token(body)
    snapshot = html.unescape(input_value(body, "wpupdateSnapshot"))
    if not snapshot:
        raise FlowError(f"UpdatePerson/{qid} missing the updateSnapshot hidden field")
    url, body = page_post(op, url, {
        "wpgivenName": given, "wpfamilyName": family,
        # Blanked statement field (place of death) → removed; blanked term
        # (description) → kept (no-clobber). Both labelled fields are sent
        # blank, matching the clear button's behaviour.
        "wpdescription": "",
        "wpdateOfBirth": input_value(body, "wpdateOfBirth"),
        "wpplaceOfBirthOsm": input_value(body, "wpplaceOfBirthOsm"),
        "wpdeceased": "1",
        "wpdateOfDeath": input_value(body, "wpdateOfDeath"),
        "wpplaceOfDeathOsm": "",
        "wpplaceOfDeathOsmLabel": "",
        "wpupdateSnapshot": snapshot,
        "wpclass": class_item,
        "wpEditToken": token, "wpSubmit": "1",
    })
    if qid not in url:
        raise FlowError(f"UpdatePerson/{qid} clear update did not redirect: {url} {find_error(body)}")
    return url


def flow_update_source(op, base: str, api: str, qid: str, new_description: str) -> str:
    """Update flow: Special:UpdateSource/<qid> renders the AddSource review
    fields prefilled from the item's statements; a changed description
    UPDATES the item. Returns the final URL."""
    url, body = page_get(op, base, f"/wiki/Special:UpdateSource/{qid}")
    if "Update a source" not in body:
        raise FlowError(f"Special:UpdateSource/{qid} did not render: {find_error(body)}")
    title = input_value(body, "wptitle")
    authors = input_value(body, "wpauthors")
    class_item = input_value(body, "wpclass")
    if not title or not authors:
        raise FlowError(f"UpdateSource/{qid} did not prefill title/authors: {find_error(body)}")
    token = edit_token(body)
    access_prefill = html.unescape( input_value(body, "wpaccessEntries") )
    url, body = page_post(op, url, {
        "wptitle": title, "wpauthors": authors,
        "wpdescription": new_description,
        "wppublisher": input_value(body, "wppublisher"),
        "wppages": input_value(body, "wppages"),
        "wpissuedYear": input_value(body, "wpissuedYear"),
        # The browser submits the prefilled hidden JSON; the update must
        # replace the access statements with the same entries.
        "wpaccessEntries": access_prefill,
        "wpclass": class_item,
        "wpEditToken": token, "wpSubmit": "1",
    })
    if qid not in url:
        raise FlowError(f"UpdateSource/{qid} did not redirect to the item: {url} {find_error(body)}")
    return url


def flow_update_source_classic_return(op, base: str, api: str, qid: str,
                                      expected_translation: str = "",
                                      instance_of_prop: str = "") -> None:
    """Task 2 (classic-page return): Special:UpdateSource/<qid>?frompage=1
    carries the hidden frompage marker across the POST, and a successful
    submit redirects back to the item's classic Source: page (not Item:).

    The Update form must NOT render the item's `instance of` as an
    additional-statements row: Source statementSpecs omit it, and the
    update cloner's managed set now adds it. The prefilled P1 row used to
    reach AdditionalStatements::datatype() and fatal with "Call to a member
    function getDataTypeId() on array"."""
    url, body = page_get(op, base, f"/wiki/Special:UpdateSource/{qid}?frompage=1")
    if "Update a source" not in body:
        raise FlowError(f"Special:UpdateSource/{qid} did not render: {find_error(body)}")
    if 'name="wpfrompage"' not in body and "name='wpfrompage'" not in body:
        raise FlowError(
            f"UpdateSource/{qid}?frompage=1 did not render the classic-return marker")
    if expected_translation and expected_translation not in body:
        raise FlowError(
            f"UpdateSource/{qid} did not prefill the law translation cloner rows")
    if instance_of_prop:
        m = re.search(
            r'<input[^>]*name="wpadditionalStatements\[0\]\[property\]"[^>]*>',
            body)
        if m and f'value="{instance_of_prop}"' in m.group(0):
            raise FlowError(
                f"UpdateSource/{qid} rendered instance-of {instance_of_prop} "
                f"as an additional statement row")
    parent = input_value(body, "wpparent")
    reference_code = input_value(body, "wpreferenceCode")
    content = textarea_value(body, "wpcontent")
    description = input_value(body, "wpdescription")
    class_item = input_value(body, "wpclass")

    # A FAILED submit re-renders the form from the POST (which carries no
    # query string). The hidden wpfrompage marker must survive so the next
    # corrected submit still returns to the classic page, not to Item:.
    token = edit_token(body)
    url, body = page_post(op, url, {
        "wpparent": "Q999999999",
        "wpreferenceCode": reference_code,
        "wpcontent": content,
        "wpdescription": description,
        "wpfrompage": "1",
        "wpclass": class_item,
        "wpEditToken": token, "wpSubmit": "1",
    })
    if "/wiki/Source:" in urllib.parse.unquote(url):
        raise FlowError(f"UpdateSource/{qid} accepted an invalid parent")
    if 'name="wpfrompage"' not in body and "name='wpfrompage'" not in body:
        raise FlowError(
            f"UpdateSource/{qid} lost the classic-return marker after a failed submit")

    # Correct the field and resubmit from the re-rendered form.
    token = edit_token(body)
    url, body = page_post(op, url, {
        "wpparent": parent,
        "wpreferenceCode": reference_code,
        "wpcontent": content,
        "wpdescription": description,
        "wpfrompage": "1",
        "wpclass": class_item,
        "wpEditToken": token, "wpSubmit": "1",
    })
    if "/wiki/Source:" not in urllib.parse.unquote(url):
        raise FlowError(
            f"UpdateSource/{qid} (frompage) did not return to the classic page "
            f"after a corrected submit: {url} {find_error(body)}")


def flow_update_source_addmore_return(op, base: str, api: str, qid: str,
                                      parent_qid: str) -> None:
    """The Add* "Add more" popup's Update button marks Special:UpdateSource/<qid>
    with ?fromaddmore=1&parent=…: the form carries the marker, its CANCEL and a
    successful submit both target the reopened law form (parent carried), so
    the contributor keeps adding after correcting the provision."""
    url, body = page_get(
        op, base, f"/wiki/Special:UpdateSource/{qid}?fromaddmore=1&parent={parent_qid}")
    if "Update a source" not in body:
        raise FlowError(
            f"Special:UpdateSource/{qid} (fromaddmore) did not render: {find_error(body)}")
    if 'name="wpfromaddmore"' not in body and "name='wpfromaddmore'" not in body:
        raise FlowError(
            f"UpdateSource/{qid}?fromaddmore=1 did not render the addmore-return marker")
    href = urllib.parse.unquote(cancel_href(body))
    if "Special:AddSource/law/manual" not in href or "addmore=1" not in href \
            or f"parent={parent_qid}" not in href:
        raise FlowError(
            f"UpdateSource/{qid} (fromaddmore) cancel did not target the law form: {href!r}")

    token = edit_token(body)
    url, body = page_post(op, url, {
        "wpparent": input_value(body, "wpparent"),
        "wpreferenceCode": input_value(body, "wpreferenceCode"),
        "wpcontent": textarea_value(body, "wpcontent"),
        "wpdescription": input_value(body, "wpdescription"),
        "wpfromaddmore": "1",
        "wpclass": input_value(body, "wpclass"),
        "wpEditToken": token, "wpSubmit": "1",
    })
    decoded = urllib.parse.unquote(url)
    if "Special:AddSource/law/manual" not in decoded or "addmore=1" not in decoded \
            or f"parent={parent_qid}" not in decoded:
        raise FlowError(
            f"UpdateSource/{qid} (fromaddmore) submit did not return to the law form: "
            f"{url} {find_error(body)}")


def flow_source_law(op, base: str, api: str, resolve) -> tuple[str, str]:
    """AddSource/law (legal provision, child of a legislation): a reference
    code + a monolingual clause text whose language is INHERITED from the
    parent legislation + added translations (the AddQuotation cloner shape).

    Also asserts the Source: page renders the clause + every translation via
    the no-arg {{#content:}} and that the "Update basic information" classic
    return (frompage) round-trips. Returns (law_qid, legislation_qid) —
    the caller tracks both."""
    law_class = resolve("legal provision", "item")
    if not law_class:
        raise FlowError("the 'legal provision' class is missing (re-seed required)")
    instance_of = resolve("instance of", "property")
    part_of_prop = resolve("part of", "property")
    reference_prop = resolve("reference code", "property")
    content_prop = resolve("content text", "property")
    translation_prop = resolve("translation", "property")
    language_prop = resolve("language", "property")
    if not (part_of_prop and reference_prop and content_prop and translation_prop):
        raise FlowError("law vocabulary missing (part of / reference code / content text / translation)")

    ts = int(time.time())
    # Parent legislation (language fr -> inherited by the provision). The
    # stored label carries the AddSource class suffix (" (Legislation)").
    legislation_label = f"Page-flow E2E legislation {ts}"
    legislation = flow_source_class_manual(op, base, api, "legislation", {
        "wptitle": legislation_label,
        "wplanguage": "fr",
    })
    parent_label = f"{legislation_label} (Legislation)"

    content = "La loi est la même pour tous.\nNul n'est censé ignorer la loi."
    translation = f"The law is the same for all. E2E {ts}"
    law = flow_source_class_manual(op, base, api, "law", {
        "wpparent": legislation,
        "wpreferenceCode": "Article 5",
        "wpcontent": content,
        "wptranslations[0][language]": "en",
        "wptranslations[0][content]": translation,
    })
    assert_claim_ids(op, api, law, "AddSource/law create")
    claims, _ = entity_claims(op, api, law)
    assert first_value(claims, instance_of) == law_class, \
        f"{law} instance-of != legal provision ({first_value(claims, instance_of)})"
    assert first_value(claims, part_of_prop) == legislation, \
        f"{law} missing the part-of link to the parent legislation"
    assert first_value(claims, reference_prop) == "Article 5", \
        f"{law} reference code missing ({first_value(claims, reference_prop)!r})"
    # The clause text is monolingual, in the INHERITED language (fr), escaped.
    content_dv = first_value(claims, content_prop)
    expected = content.replace("\\", "\\\\").replace("\n", "\\n")
    assert isinstance(content_dv, dict) and content_dv.get("language") == "fr" \
        and content_dv.get("text") == expected, \
        f"{law} clause payload wrong ({content_dv!r})"
    translations = claim_values(claims, translation_prop)
    assert any(isinstance(v, dict) and v.get("language") == "en"
               and v.get("text") == translation for v in translations), \
        f"{law} translation claim missing ({translations!r})"
    # A legal provision writes NO `language` statement (inherited only).
    assert claims.get(language_prop) is None, \
        f"{law} unexpectedly carries a language statement"
    # The label is derived: "{reference code} of {parent label}" — stored in
    # the inherited fr term (no en label).
    r = api_call(op, api, {"action": "wbgetentities", "ids": law,
                           "props": "labels", "format": "json"})
    labels = r.get("entities", {}).get(law, {}).get("labels", {})
    assert labels.get("fr", {}).get("value") == f"Article 5 of {parent_label}", \
        f"{law} derived label wrong ({labels})"
    assert "en" not in labels, f"{law} unexpectedly stores an en label ({labels})"

    # The Source: page renders the clause + every translation via the no-arg
    # {{#content:}}.
    page_title = f"Source:Article 5 of {parent_label}"
    wikitext = page_wikitext(op, api, page_title)
    if "{{#content:}}" not in wikitext:
        raise FlowError(f"{page_title} does not render the clause via {{{{#content:}}}}")
    parsed = api_call(op, api, {"action": "parse", "page": page_title,
                                "prop": "text", "format": "json"})
    html = parsed.get("parse", {}).get("text", {}).get("*", "")
    if "La loi est la même pour tous." not in html or "en translation:" not in html \
            or translation not in html:
        raise FlowError(f"{page_title} does not render the clause + translation")
    # The provenance attribution line follows the clause + translations.
    if "-Article 5" not in html:
        raise FlowError(f"{page_title} does not render the law attribution line")
    embed = api_call(op, api, {"action": "embed", "entity": law, "format": "json"})
    embed_html = embed.get("embed", {}).get("html", "")
    if "wb-embed-law-source" not in embed_html or "Article 5" not in embed_html \
            or parent_label not in embed_html:
        raise FlowError(
            f"action=embed did not include the law source attribution: {embed_html[:400]}")
    preview = api_call(op, api, {
        "action": "embed", "entity": law, "preview": 1, "format": "json",
    })
    preview_html = preview.get("embed", {}).get("html", "")
    if "Article 5" not in preview_html or parent_label not in preview_html:
        raise FlowError(
            f"action=embed&preview=1 did not include the law attribution: {preview_html[:400]}")
    _, item_body = page_get(op, base, f"/wiki/Item:{law}")
    if "wbContentPreviewItem" not in item_body \
            or "ext.libreScienceTools.contentpreview" not in item_body:
        raise FlowError(f"Item:{law} does not wire the content preview")

    # Task 2: the classic page's Update URL carries the frompage marker and
    # the update submit returns to the Source: page.
    page_body = page_get(op, base, "/wiki/" + page_title.replace(" ", "_"))[1]
    if "frompage=1" not in page_body:
        raise FlowError(f"{page_title}: Update basic information URL lacks the frompage marker")
    meta_href = nav_action_href(page_body, "editmetadata")
    if not meta_href or f"Special:UpdateSource/{law}" not in meta_href \
            or "frompage=1" not in meta_href:
        raise FlowError(
            f"{page_title}: Edit metadata href {meta_href!r} does not target "
            f"Special:UpdateSource/{law} with frompage=1")
    flow_update_source_classic_return(op, base, api, law, translation, instance_of)
    print(f"[ok] AddSource/law -> {law}: clause in inherited fr + translation, "
          f"part-of legislation, {{#content:}} Source page, update returns to it")
    return law, legislation


def flow_source_law_addmore(op, base: str, api: str, resolve) -> tuple[str, str, str]:
    """"Add more" on Special:AddSource/law: the second submit button creates
    the provision + its Source: page, then reopens /law/manual with the parent
    legislation preserved (?addmore=1&created=<Qid>&parent=<Qid>) and the
    success popup wired (wbJustAddedItem + the addmore module). A second,
    ordinary submit creates a second provision from the same parent.

    Also asserts the framed embed surface (the "Copy embed code" feature):
    action=embed renders a legal provision through the quotation path, in
    every stored language. Returns (law1, law2, legislation)."""
    law_class = resolve("legal provision", "item")
    instance_of_prop = resolve("instance of", "property")
    part_of_prop = resolve("part of", "property")
    reference_prop = resolve("reference code", "property")
    content_prop = resolve("content text", "property")
    if not (law_class and instance_of_prop and part_of_prop and reference_prop and content_prop):
        raise FlowError("law vocabulary missing (instance of / part of / reference code / content text)")

    ts = int(time.time())
    legislation_label = f"Page-flow E2E addmore legislation {ts}"
    legislation = flow_source_class_manual(op, base, api, "legislation", {
        "wptitle": legislation_label,
        "wplanguage": "fr",
    })

    url, body = page_get(op, base, "/wiki/Special:AddSource/law/manual")
    if 'name="wpaddMore"' not in body and "name='wpaddMore'" not in body:
        raise FlowError(
            f"AddSource/law/manual does not render the 'Add more' button: {find_error(body)}")

    content1 = "Le premier alinéa. E2E addmore"
    translation1 = f"The first clause. E2E addmore {ts}"
    url, body = page_post(op, url, {
        "wpparent": legislation,
        "wpreferenceCode": "Article 1",
        "wpcontent": content1,
        "wptranslations[0][language]": "en",
        "wptranslations[0][content]": translation1,
        "wpEditToken": edit_token(body),
        # HTMLForm keeps the field key's casing: 'addMore' -> 'wpaddMore'.
        "wpaddMore": "Add more",
    })
    # Special pages canonicalise to /w/index.php?title=Special:… — match the
    # title, not the /wiki/ article path.
    if "Special:AddSource/law/manual" not in urllib.parse.unquote(url):
        raise FlowError(f"Add-more did not reopen the law form: {url} {find_error(body)}")
    q = urllib.parse.parse_qs(urllib.parse.urlparse(url).query)
    if q.get("addmore") != ["1"]:
        raise FlowError(f"Add-more did not carry addmore=1: {url}")
    if q.get("parent") != [legislation]:
        raise FlowError(f"Add-more did not preserve the parent legislation: {url}")
    created1 = (q.get("created") or [""])[0]
    if not re.match(r"^Q[1-9]\d*$", created1):
        raise FlowError(f"Add-more did not carry the created item id (?created=): {url}")
    if "wbJustAddedItem" not in body or "ext.libreScienceTools.addmore" not in body:
        raise FlowError("Add-more return trip did not wire the success popup: " + find_error(body))
    # The popup's primary-button label rides wbJustAddedEditLabel as a message
    # KEY resolved client-side (addmore.js -> mw.msg), so that key MUST be in
    # the addmore module's message bundle — otherwise the button renders the
    # raw key (the reported "libresciencetools-update-button" bug).
    _, messages = page_get(
        op, base,
        "/load.php?lang=en&modules=ext.libreScienceTools.addmore&only=messages&skin=vector")
    if '"libresciencetools-update-button":"Update basic information"' not in messages:
        raise FlowError(
            "the addmore module does not declare libresciencetools-update-button "
            "(the popup would render the raw key)")
    if '"wbJustAddedEditLabel":"libresciencetools-update-button"' not in body:
        raise FlowError("Add-more did not wire the wbJustAddedEditLabel key")
    # A legal provision is a source class: the popup offers "Copy internal
    # citation" too (wbJustAddedInternalCitation, resolved server-side).
    if "wbJustAddedInternalCitation" not in body:
        raise FlowError("Add-more popup did not wire the internal-citation action")
    if input_value(body, "wpparent") != legislation:
        raise FlowError(f"Add-more form did not prefill the parent: {find_error(body)}")
    if input_value(body, "wpreferenceCode"):
        raise FlowError("Add-more form did not reset the reference code")
    if content1 in body:
        raise FlowError("Add-more form still carries the previous clause text")

    # URL query-param prefill (the "web API": a deep link fills the GUI form).
    _, prefill = page_get(
        op, base,
        f"/wiki/Special:AddSource/law/manual?parent={legislation}&referenceCode=Article%209")
    if input_value(prefill, "wpparent") != legislation:
        raise FlowError("GET prefill did not fill the parent: " + find_error(prefill))
    if input_value(prefill, "wpreferenceCode") != "Article 9":
        raise FlowError("GET prefill did not fill the reference code: " + find_error(prefill))


    # Second provision from the same parent (an ordinary submit — no wpaddMore).
    url2, body2 = page_post(op, url, {
        "wpparent": input_value(body, "wpparent"),
        "wpreferenceCode": "Article 2",
        "wpcontent": "Le deuxième alinéa. E2E addmore",
        "wpEditToken": edit_token(body),
        "wpSubmit": "1",
    })
    law2 = flow_final_item(op, base, api, url2, body2, "AddSource/law/manual")

    # The first provision exists (resolved from the ?created= id).
    assert_claim_ids(op, api, created1, "AddSource/law addmore")
    assert_claim_ids(op, api, law2, "AddSource/law addmore second")
    claims, _ = entity_claims(op, api, created1)
    assert first_value(claims, instance_of_prop) == law_class, \
        f"{created1} instance-of != legal provision ({first_value(claims, instance_of_prop)})"
    assert first_value(claims, part_of_prop) == legislation, \
        f"{created1} missing the part-of link to its parent legislation"
    assert first_value(claims, reference_prop) == "Article 1", \
        f"{created1} reference code missing ({first_value(claims, reference_prop)!r})"

    # The framed embed surface renders the legal provision through the
    # quotation path, in BOTH stored languages (lang=all).
    embed = api_call(op, api, {
        "action": "embed", "entity": created1, "output": "json",
        "lang": "all", "format": "json",
    })
    html = embed.get("embed", {}).get("html", "")
    if "wb-embed-quotation" not in html or content1 not in html or translation1 not in html:
        raise FlowError(
            f"action=embed did not render the legal provision + translation: {html[:400]}")
    if "wb-embed-law-source" not in html or "Article 1" not in html:
        raise FlowError(
            f"action=embed did not include the law source attribution: {html[:400]}")

    # The provision's Source: page loads the embed gadget (wbEmbedItem), so
    # entityactions.js probes action=embed successfully and renders the
    # "Copy embed code" button.
    page_title = f"Source:Article 1 of {legislation_label} (Legislation)"
    _, page_body = page_get(op, base, "/wiki/" + page_title.replace(" ", "_"))
    if "wbEmbedItem" not in page_body or "ext.libreScienceTools.gadget" not in page_body:
        raise FlowError(
            f"{page_title} does not load the embed gadget (Copy embed code): "
            + find_error(page_body))
    # A classic per-kind page is a content namespace but carries the block
    # .wb-embed-toolbar row — the print button must join THAT, not the inline
    # content-page toolbar.
    if '"wbPrintToolbar":"embed"' not in page_body:
        raise FlowError(f"{page_title} print button not wired to the .wb-embed-toolbar row")

    # The popup's Update tab returns to the reopened law form on submit/cancel
    # (fromaddmore), so the contributor keeps adding after correcting.
    flow_update_source_addmore_return(op, base, api, created1, legislation)

    print(f"[ok] AddSource/law Add-more -> {created1} + {law2}: parent preserved, "
          f"success popup wired (label key declared, internal citation), "
          f"GET prefill + fromaddmore return, action=embed renders the provision "
          f"+ translation, Copy embed code wired")
    return created1, law2, legislation


def item_sitelink_page(op, api: str, qid: str) -> str:
    """The item's `wikibase` sitelink page title ('' when unlinked)."""
    r = api_call(op, api, {"action": "wbgetentities", "ids": qid,
                           "props": "sitelinks", "format": "json"})
    return r.get("entities", {}).get(qid, {}).get("sitelinks", {}) \
        .get("wikibase", {}).get("title", "")


def page_exists(op, api: str, title: str) -> bool:
    r = api_call(op, api, {"action": "query", "titles": title, "format": "json"})
    pages = list(r.get("query", {}).get("pages", {}).values())
    return bool(pages) and "missing" not in pages[0]


def page_categories(op, api: str, title: str) -> list[str]:
    """Category titles (without prefix) currently in categorylinks for a page."""
    r = api_call(op, api, {
        "action": "query", "titles": title, "prop": "categories",
        "cllimit": "50", "format": "json", "formatversion": "2",
    })
    pages = r.get("query", {}).get("pages", [])
    if not pages:
        return []
    return [c.get("title", "") for c in pages[0].get("categories", [])]


def page_is_redirect(op, api: str, title: str) -> bool:
    """Whether the page is a redirect (prop=info's `redirect` marker — the
    parse path follows redirects, so wikitext is not a reliable signal)."""
    r = api_call(op, api, {"action": "query", "titles": title, "prop": "info",
                           "format": "json"})
    pages = list(r.get("query", {}).get("pages", {}).values())
    return bool(pages) and "redirect" in pages[0]


def set_item_en_label(op, api: str, qid: str, label: str) -> None:
    """Direct en-label edit via wbeditentity — the Item-page label-field
    equivalent (which must rename the sitelinked classic page)."""
    csrf = api_call(op, api, {"action": "query", "meta": "tokens", "format": "json"})
    token = csrf["query"]["tokens"]["csrftoken"]
    r = api_call(op, api, {
        "action": "wbeditentity", "id": qid,
        "data": json.dumps({"labels": {"en": {"language": "en", "value": label}}}),
        "token": token, "format": "json",
    }, post=True)
    if "entity" not in r:
        raise FlowError(f"wbeditentity(label) failed for {qid}: {r}")


def flow_label_rename(op, base: str, api: str) -> str:
    """A DIRECT en-label edit (wbeditentity — the Item-page label field) must
    rename the sitelinked classic page to the new label's title, LEAVING A
    REDIRECT behind, and re-point the sitelink; editing the label BACK must
    move the page over that redirect (label backtracking). Returns the item."""
    ts = int(time.time())
    label = f"Page-flow E2E rename {ts}"
    qid = flow_source_class_manual(op, base, api, "text", {
        "wptitle": label,
        "wplanguage": "en",
    })
    old_page = item_sitelink_page(op, api, qid)
    if not old_page.startswith("Source:"):
        raise FlowError(f"label-rename: item {qid} has no Source: sitelink ({old_page!r})")

    new_label = f"Page-flow E2E renamed {ts} (Text)"
    new_page = f"Source:{new_label}"
    set_item_en_label(op, api, qid, new_label)
    if not page_exists(op, api, new_page):
        raise FlowError(f"label-rename: {new_page} was not created by the direct label edit")
    if item_sitelink_page(op, api, qid) != new_page:
        raise FlowError(
            f"label-rename: sitelink not updated ({item_sitelink_page(op, api, qid)!r} != {new_page!r})")
    if not page_is_redirect(op, api, old_page):
        raise FlowError(f"label-rename: {old_page} is not a redirect after the rename")

    # Backtrack: edit the label back — the page must move over the redirect.
    set_item_en_label(op, api, qid, label + " (Text)")
    if not page_exists(op, api, old_page) or page_is_redirect(op, api, old_page):
        raise FlowError(f"label-rename: move-back did not restore {old_page} as a page")
    if not page_is_redirect(op, api, new_page):
        raise FlowError(f"label-rename: move-back did not leave {new_page} as a redirect")

    for page in (old_page, new_page):
        if page not in CREATED_CLASSIC_PAGES:
            CREATED_CLASSIC_PAGES.append(page)
    print(f"[ok] label rename -> {qid}: {old_page!r} <-> {new_page!r} "
          f"(direct edit renames + leaves a redirect; backtrack moves back)")
    return qid


def flow_entitysearch_case_insensitive(op, api: str, label: str, qid: str) -> None:
    """action=entitysearch matches labels case-insensitively anywhere in the
    term. The old raw/title/upper variant probing missed uppercase and
    mixed-case queries ("APACHE" never found "Apache License 2.0")."""
    queries = [label.upper(), label.lower(), label.title()]
    for query in queries:
        r = api_call(op, api, {"action": "entitysearch", "search": query,
                               "language": "en", "limit": 50, "format": "json"})
        ids = [row.get("id") for row in r.get("search", [])]
        if qid not in ids:
            raise FlowError(
                f"entitysearch {query!r} did not find {qid} ({label!r}); got {ids}")
    print(f"[ok] entitysearch case-insensitive: {qid} found via "
          f"{', '.join(repr(q) for q in queries)}")


def flow_combobox_scope_data(op, base: str, field: str, class_id: str) -> None:
    """The entity-combobox class scope must ride the OOUI widget DATA
    (serialized into data-ooui), not only a server-rendered attribute: the
    HTMLForm auto-infusion re-creates the widget from data-ooui and drops
    DOM attributes, so an attribute-only scope never reached entitysuggest.js
    (the OS field suggested "The Linux Foundation")."""
    _, body = page_get(op, base, "/wiki/Special:AddSoftware/manual")
    m = re.search(r"id='mw-input-wp" + re.escape(field)
                  + r"'[^>]*data-ooui='([^']*)'", body)
    if not m:
        raise FlowError(f"AddSoftware/manual: no infusable widget for {field}")
    if f'"wbClasses":"{class_id}"' not in m.group(1):
        raise FlowError(
            f"{field} widget data-ooui lacks wbClasses={class_id}: {m.group(1)[:200]!r}")
    print(f"[ok] combobox scope rides widget data: {field} -> {class_id}")


def flow_entity_scope_contains(op, base: str, page: str, field: str,
                                required: list[str]) -> None:
    """A combobox whose vocabulary class exists but has no items must also
    accept the class the existing items actually carry: publishers are
    organizations (the `publisher` class Q1730 is empty) and journals are
    currently source-class items (the `scholarly journal` class Q1731 is
    empty). Assert the rendered widget scope is the required union."""
    _, body = page_get(op, base, page)
    m = re.search(r"id='mw-input-wp" + re.escape(field)
                  + r"'[^>]*data-ooui='([^']*)'", body)
    if not m:
        raise FlowError(f"{page}: no infusable widget for {field}")
    raw = m.group(1)
    scope = re.search(r'"wbClasses":"([^"]*)"', raw)
    if not scope:
        raise FlowError(f"{page}: {field} widget has no wbClasses scope: {raw[:200]!r}")
    ids = scope.group(1).split("|")
    missing = [class_id for class_id in required if class_id not in ids]
    if missing:
        raise FlowError(
            f"{page}: {field} scope lacks {missing} (got {ids}); the empty "
            "vocabulary class must be unioned with the classes in use")
    print(f"[ok] combobox scope union: {field} -> {len(ids)} classes "
          f"(includes {', '.join(required)})")


def flow_update_software_prefill(op, base: str, qid: str, developer_qid: str,
                                 lexer: str) -> None:
    """Special:UpdateSoftware/<qid> prefills the entity comboboxes + the
    programming-language lexer from the item's statements (they rendered
    empty before: the entity fields had no default and the lexer read the
    wrong config map)."""
    url, body = page_get(op, base, f"/wiki/Special:UpdateSoftware/{qid}")
    if "Update software" not in body:
        raise FlowError(f"Special:UpdateSoftware/{qid} did not render: {find_error(body)}")
    developer = input_value(body, "wpdeveloper")
    if developer_qid not in developer:
        raise FlowError(
            f"UpdateSoftware/{qid} did not prefill the developer field "
            f"(want {developer_qid}, got {developer!r})")
    language = input_value(body, "wpprogrammingLanguage")
    if language != lexer:
        raise FlowError(
            f"UpdateSoftware/{qid} did not prefill the programming language "
            f"(want {lexer!r}, got {language!r})")
    print(f"[ok] UpdateSoftware/{qid} prefills developer={developer_qid} "
          f"+ programming language={lexer}")


def flow_newitem_main_page(op, base: str, api: str, label: str) -> tuple[str, str]:
    """Special:NewItem auto-creates a Main-namespace page titled with the
    item's label (normalized: title-forbidden chars become dashes) and
    sitelinks it. Returns (qid, page title)."""
    url, body = page_get(op, base, "/wiki/Special:NewItem")
    if "wb-newentity-submit" not in body:
        # The form only renders for users with the createpage right.
        raise FlowError(f"Special:NewItem did not render the form: {find_error(body)}")
    token = edit_token(body)
    url, body = page_post(op, url, {
        "lang": "en", "label": label,
        "description": "Page-flow E2E NewItem",
        "aliases": "",
        "wpEditToken": token, "submit": "1", "wpSubmit": "1",
    })
    m = re.search(r"/wiki/Item:(Q\d+)", url)
    if not m:
        raise FlowError(f"Special:NewItem did not redirect to the item: {url} {find_error(body)}")
    qid = m.group(1)
    # The same normalization the extension applies: LabelSanitizer (markup +
    # title-forbidden chars) then Title::capitalize — the first letter is
    # capitalized per namespace, so a lowercase-initial label still yields a
    # page (the Q1862 fix).
    expected = re.sub(r"[#<>\[\]{}|]", "-", label)
    expected = re.sub(r"\s+", " ", expected)
    expected = re.sub(r"-{2,}", "-", expected).strip(" -")
    expected = expected[:1].upper() + expected[1:]
    r = api_call(op, api, {"action": "query", "titles": expected, "format": "json"})
    if not any("missing" not in p for p in r["query"]["pages"].values()):
        raise FlowError(f"NewItem {qid} did not create the Main page {expected!r}")
    r = api_call(op, api, {"action": "wbgetentities", "ids": qid,
                           "props": "sitelinks", "format": "json"})
    sitelinks = r["entities"][qid].get("sitelinks", {})
    if not any(sl.get("site") == "wikibase" and sl.get("title") == expected
               for sl in sitelinks.values()):
        raise FlowError(
            f"{qid} not sitelinked to the Main page {expected!r}: {json.dumps(sitelinks)}")
    # The page→item hook must NOT create a SECOND item for the page the
    # NewItem hook just made (its sitelink is written first, so the reverse
    # hook skips it): the page links to exactly the created item.
    r = api_call(op, api, {"action": "wbgetentities", "sites": "wikibase",
                           "titles": expected, "props": "sitelinks", "format": "json"})
    linked = [eid for eid in r.get("entities", {}) if eid.startswith("Q")]
    if linked != [qid]:
        raise FlowError(
            f"page {expected!r} should link exactly {qid}, got {linked}: {json.dumps(r)}")
    print(f"[ok] Special:NewItem -> {qid}: Main page {expected!r} created + sitelinked")
    return qid, expected


def flow_newitem_existing_page(op, base: str, api: str, label: str) -> str:
    """Special:NewItem when the Main-namespace page already exists: the item
    is SITELINKED to the existing page (never overwritten) instead of being
    left page-less. Returns the item qid."""
    csrf = api_call(op, api, {"action": "query", "meta": "tokens", "format": "json"})
    token = csrf["query"]["tokens"]["csrftoken"]
    r = api_call(op, api, {"action": "edit", "title": label, "text": "pre-existing page (E2E)",
                           "token": token, "format": "json"}, post=True)
    if r.get("edit", {}).get("result") != "Success":
        raise FlowError(f"could not pre-create the Main page {label!r}: {r!r}")
    # The page→item hook auto-links the new Main page; delete that item so
    # the page is UNLINKED and the NewItem hook links the NEW item to it (the
    # existing-page case).
    delete_linked_item(op, api, label)

    url, body = page_get(op, base, "/wiki/Special:NewItem")
    token = edit_token(body)
    url, body = page_post(op, url, {
        "lang": "en", "label": label, "description": "Page-flow E2E NewItem existing",
        "aliases": "", "wpEditToken": token, "submit": "1", "wpSubmit": "1",
    })
    m = re.search(r"/wiki/Item:(Q\d+)", url)
    if not m:
        raise FlowError(f"Special:NewItem did not redirect to the item: {url} {find_error(body)}")
    qid = m.group(1)
    r = api_call(op, api, {"action": "wbgetentities", "ids": qid,
                           "props": "sitelinks", "format": "json"})
    sitelinks = r["entities"][qid].get("sitelinks", {})
    if not any(sl.get("site") == "wikibase" and sl.get("title") == label
               for sl in sitelinks.values()):
        raise FlowError(
            f"NewItem {qid} did not sitelink to the EXISTING Main page {label!r}: "
            f"{json.dumps(sitelinks)}")
    print(f"[ok] Special:NewItem -> {qid}: linked to the existing Main page {label!r}")
    return qid


def flow_main_page_item(op, base: str, api: str) -> tuple[str, str]:
    """A NEW Main-namespace page auto-creates its sitelinked item — the
    reverse of flow_newitem_main_page (the Q1862 follow-up). Returns
    (qid, page title)."""
    csrf = api_call(op, api, {"action": "query", "meta": "tokens", "format": "json"})
    token = csrf["query"]["tokens"]["csrftoken"]
    title = f"Page-flow E2E pageitem {int(time.time())}"
    r = api_call(op, api, {"action": "edit", "title": title,
                           "text": "Page→item E2E scratch (run_pages_e2e.py)",
                           "token": token, "format": "json"}, post=True)
    if r.get("edit", {}).get("result") != "Success":
        raise FlowError(f"could not create the Main page {title!r}: {r!r}")

    # The hook creates the item + sitelink at save time (a PRESEND deferred
    # update) — retry briefly for the write to land.
    qid = None
    for _ in range(20):
        r = api_call(op, api, {"action": "wbgetentities", "sites": "wikibase",
                               "titles": title, "props": "labels|sitelinks",
                               "format": "json"})
        qid = next((eid for eid in r.get("entities", {}) if eid.startswith("Q")), None)
        if qid is not None:
            break
        time.sleep(0.5)
    if qid is None:
        raise FlowError(
            f"the Main page {title!r} did not get a sitelinked item: {json.dumps(r)}")
    label = r["entities"][qid].get("labels", {}).get("en", {}).get("value")
    if label != title:
        raise FlowError(f"item {qid} label {label!r} != page title {title!r}")
    # The page's generic item has no Special:Update* mechanism: Edit metadata
    # links to the Item:Q… entity page and sits next to Edit (before history).
    _, page_body = page_get(op, base, "/wiki/" + urllib.parse.quote(title.replace(" ", "_")))
    meta_href = nav_action_href(page_body, "editmetadata")
    if not meta_href or f"Item:{qid}" not in meta_href:
        raise FlowError(
            f"{title}: Edit metadata href {meta_href!r} does not target Item:{qid}")
    meta_pos = page_body.find('id="ca-editmetadata"')
    edit_pos = page_body.find('id="ca-edit"')
    history_pos = page_body.find('id="ca-history"')
    if meta_pos < 0 or (history_pos >= 0 and meta_pos > history_pos) \
            or (edit_pos >= 0 and meta_pos < edit_pos):
        raise FlowError(
            f"{title}: Edit metadata is not placed next to Edit "
            f"(edit={edit_pos}, editmetadata={meta_pos}, history={history_pos})")
    print(f"[ok] Main page {title!r} -> item {qid} "
          f"(auto-created + sitelinked, label = title; Edit metadata → Item:{qid})")
    return qid, title


def flow_existing_page_link_confirm(op, base: str, api: str, person_class: str) -> tuple[str, str]:
    """AddPerson when the Person: page already exists: the flow routes to the
    confirmation panel (never sitelinks silently); [Yes] links the item.
    Returns the item qid."""
    csrf = api_call(op, api, {"action": "query", "meta": "tokens", "format": "json"})
    token = csrf["query"]["tokens"]["csrftoken"]
    name = f"PageFlowConfirm{int(time.time())}"
    page = f"Person:{name}"
    r = api_call(op, api, {"action": "edit", "title": page, "text": "pre-existing person page (E2E)",
                           "token": token, "format": "json"}, post=True)
    if r.get("edit", {}).get("result") != "Success":
        raise FlowError(f"could not pre-create {page!r}: {r!r}")

    url, body = page_get(op, base, "/wiki/Special:AddPerson/manual")
    token = edit_token(body)
    url, body = page_post(op, url, {
        "wpgivenName": name, "wpfamilyName": "", "wpclass": person_class,
        "wpEditToken": token, "wpSubmit": "1",
    })
    m = re.search(r"/complete/(Q\d+)", url)
    if not m:
        raise FlowError(f"AddPerson did not route to the link confirm for {page!r}: "
                        f"{url} {find_error(body)}")
    qid = m.group(1)
    if "already exists" not in body:
        raise FlowError(f"AddPerson confirm panel missing the 'already exists' wording: {body[:400]!r}")
    # [Yes, link the item to this page].
    token = edit_token(body)
    url2, body2 = page_post(op, url, {"wpEditToken": token, "yes": "1"})
    if page.replace(" ", "_") not in urllib.parse.unquote(url2):
        raise FlowError(f"link confirm [Yes] did not redirect to {page!r}: {url2}")
    r = api_call(op, api, {"action": "wbgetentities", "ids": qid,
                           "props": "sitelinks", "format": "json"})
    sitelinks = r["entities"][qid].get("sitelinks", {})
    if not any(sl.get("site") == "wikibase" and sl.get("title") == page
               for sl in sitelinks.values()):
        raise FlowError(f"{qid} not sitelinked to {page!r} after the confirm: "
                        f"{json.dumps(sitelinks)}")
    print(f"[ok] AddPerson existing Person: page -> confirm panel -> linked {qid} to {page!r}")
    return qid, page


def flow_update_content_button(op, base: str, qid: str) -> None:
    """'Edit content' toolbar target (issue #80): an Item page whose item
    is of a CONTENT class (quotation/math/code-snippet) carries the
    wbUpdateBasicInfoUrl config pointing at the Special:Update* content
    page AND wbUpdateBasicInfoLabel set to the 'Edit content' message key
    (the server picks the label per item kind; updatebutton.js resolves it)."""
    url, body = page_get(op, base, f"/wiki/Item:{qid}")
    m = re.search(r'"wbUpdateBasicInfoUrl"\s*:\s*"([^"]*Special:UpdateQuotation/'
                  + re.escape(qid) + r')"', body)
    if not m:
        raise FlowError(
            f"Item:{qid} carries no 'Edit content' URL for UpdateQuotation: "
            f"{find_error(body)}")
    l = re.search(r'"wbUpdateBasicInfoLabel"\s*:\s*"([^"]+)"', body)
    if not l or l.group(1) != "libresciencetools-update-content-button":
        raise FlowError(
            f"Item:{qid} does not carry the 'Edit content' label key "
            f"({l.group(1) if l else None!r})")
    print(f"[ok] Item:{qid} -> Edit content -> {m.group(1)}")


def flow_update_content(op, base: str, api: str, qid: str, new_label: str,
                        new_payload: str, content_prop: str,
                        attributed_to_prop: str) -> str:
    """'Edit content' flow (issue #80): Special:UpdateQuotation/<qid>
    renders the AddQuotation form prefilled from the item — the payload
    textarea shows the DECODED multi-line content (a real newline, never
    the escaped-at-rest two-character sequence \n). A changed label +
    payload UPDATES the item (stored escaped again) and the untouched
    attribution survives (no-clobber). Returns the final URL."""
    url, body = page_get(op, base, f"/wiki/Special:UpdateQuotation/{qid}")
    if "Edit a quotation" not in body:
        raise FlowError(f"Special:UpdateQuotation/{qid} did not render: {find_error(body)}")
    if not has_cancel_link(body, qid):
        raise FlowError(f"Special:UpdateQuotation/{qid} is missing a Cancel link to the item")
    if not input_value(body, "wplabel"):
        raise FlowError(f"UpdateQuotation/{qid} did not prefill the label: {find_error(body)}")
    payload = textarea_value(body, "wppayload")
    if "\n" not in payload or "\\n" in payload:
        raise FlowError(
            f"UpdateQuotation/{qid} payload not decoded to real newlines ({payload!r})")
    attribution = input_value(body, "wpattributedTo")
    if not attribution:
        raise FlowError(f"UpdateQuotation/{qid} did not prefill attributedTo: {find_error(body)}")
    token = edit_token(body)
    url, body = page_post(op, url, {
        "wplabel": new_label,
        "wppayload": new_payload,
        "wplanguage": "en",
        "wpattributedTo": attribution,
        "wpEditToken": token, "wpSubmit": "1",
    })
    if qid not in url:
        raise FlowError(
            f"UpdateQuotation/{qid} did not redirect to the item: {url} {find_error(body)}")
    claims, label_now = entity_claims(op, api, qid)
    if label_now != new_label:
        raise FlowError(f"UpdateQuotation/{qid} label not updated ({label_now!r})")
    if first_value(claims, attributed_to_prop) != attribution:
        raise FlowError(
            f"UpdateQuotation/{qid} clobbered the attribution (no-clobber violated)")
    payload_dv = first_value(claims, content_prop)
    stored = payload_dv.get("text") if isinstance(payload_dv, dict) else str(payload_dv or "")
    expected = new_payload.replace("\\", "\\\\").replace("\n", "\\n")
    if stored != expected:
        raise FlowError(
            f"UpdateQuotation/{qid} payload not updated at rest ({stored!r} != {expected!r})")
    print(f"[ok] Special:UpdateQuotation/{qid}: prefilled decoded multiline; "
          f"label + payload updated, attribution kept")
    return url


def flow_update_content_addmore_return(op, base: str, qid: str) -> None:
    """The Add* "Add more" popup's "Edit content" button marks
    Special:UpdateQuotation/<qid> with ?fromaddmore=1: the form carries the
    marker, its CANCEL and a successful submit both return to the reopened
    AddQuotation page — the submit with ?created=<qid>, so the success popup
    shows the just-edited item (the AddSource law-flow contract)."""
    url, body = page_get(op, base, f"/wiki/Special:UpdateQuotation/{qid}?fromaddmore=1&created={qid}"
                                    "&sourceUrl=https%3A%2F%2Fexample.org%2Fcancel")
    if "Edit a quotation" not in body:
        raise FlowError(
            f"Special:UpdateQuotation/{qid} (fromaddmore) did not render: {find_error(body)}")
    if 'name="wpfromaddmore"' not in body and "name='wpfromaddmore'" not in body:
        raise FlowError(
            f"UpdateQuotation/{qid}?fromaddmore=1 did not render the addmore-return marker")
    href = urllib.parse.unquote(cancel_href(body))
    # The reported bug: Cancel returned to the generic ?addmore=1 page,
    # dropping the just-added item id and the carried provenance.
    if "Special:AddQuotation" not in href or "addmore=1" not in href \
            or f"created={qid}" not in href or "sourceUrl=" not in href:
        raise FlowError(
            f"UpdateQuotation/{qid} (fromaddmore) cancel did not return to the "
            f"reopened AddQuotation state: {href!r}")

    token = edit_token(body)
    url, body = page_post(op, url, {
        "wplabel": input_value(body, "wplabel"),
        "wppayload": textarea_value(body, "wppayload"),
        "wplanguage": "en",
        "wpattributedTo": input_value(body, "wpattributedTo"),
        "wpfromaddmore": "1",
        "wpEditToken": token, "wpSubmit": "1",
    })
    decoded = urllib.parse.unquote(url)
    if "Special:AddQuotation" not in decoded or "addmore=1" not in decoded \
            or f"created={qid}" not in decoded:
        raise FlowError(
            f"UpdateQuotation/{qid} (fromaddmore) submit did not return to the "
            f"AddQuotation popup: {url} {find_error(body)}")


def flow_source_picker_route(op, base: str) -> str:
    """Class picker (issue follow-up): the manual-entry checkbox is GONE (the
    user decides on the next page); picking a class routes to its class-scoped
    first step (book → the /book search page). The options are alphabetical
    (2026-09 UX batch)."""
    url, body = page_get(op, base, "/wiki/Special:AddSource")
    if "wpmanual" in body:
        raise FlowError("class picker still renders the removed manual checkbox")
    # The Zotero-aligned class set must appear in the picker.
    for label in ("Newspaper article", "Magazine article", "Conference paper",
                  "Report", "Document", "Thesis", "Patent", "Legal case",
                  "Legislation", "Treaty", "Interview", "Map", "Presentation",
                  "Dataset", "Transcript"):
        if label not in body:
            raise FlowError(f"class picker missing the {label!r} class")
    # Alphabetical order (the requested sort): the OOUI radio options are
    # serialized in order in data-ooui.
    picker_labels = oo_select_option_labels(body, "mw-input-wpclass")
    if not picker_labels:
        raise FlowError("class picker: no OOUI radio options found")
    if picker_labels != sorted(picker_labels, key=str.casefold):
        raise FlowError(f"class picker not alphabetical: {picker_labels}")
    token = edit_token(body)
    url, body = page_post(op, url, {"wpclass": "book", "wpEditToken": token, "wpSubmit": "1"})
    if "/wiki/Special:AddSource/book" not in url:
        raise FlowError(f"picker did not route to /book: {url} {find_error(body)}")
    return url


def flow_source_url_entry(op, base: str, api: str, class_key: str, url: str,
                          author_qid: str, post_extra: dict | None = None) -> str:
    """URL-first flow for the manual-only website/webpage classes (issue
    follow-up): the first page is a URL entry (Special:AddSource/<classKey>);
    the metadata of the entered URL is fetched (SSRF-guarded) and prefills the
    manual form (/manual?token=). example.org serves a <title>Example
    Domain</title>, so the autofill must be visible before creation.

    post_extra carries additional manual-form fields (e.g. the inferred
    parent on the webpage flow), keyed as wp<FieldName>.
    """
    url_page, body = page_get(op, base, f"/wiki/Special:AddSource/{class_key}")
    if "mw-input-wpurl" not in body:
        raise FlowError(f"AddSource/{class_key} first page is not the URL entry: {find_error(body)}")
    token = edit_token(body)
    url_page, body = page_post(op, url_page, {
        "wpurl": url, "wpEditToken": token, "wpSubmit": "1",
    })
    # The duplication guard (URL entry): a URL an existing item already
    # carries re-renders the URL page with the inline warning + the
    # acknowledge checkbox — the test's URL collapses onto the dogfood
    # website's root (https://example.org), so acknowledge and proceed.
    if "We think this item may be a duplicate of" in body:
        url_page, body = page_post(op, url_page, {
            "wpurl": url, "wpduplicateAcknowledge": "1",
            "wpEditToken": edit_token(body), "wpSubmit": "1",
        })
    m = re.search(r"(Special:AddSource/" + class_key + r"/manual)[^'\"]*token=([0-9a-f]+)", url_page)
    if not m:
        raise FlowError(
            f"AddSource/{class_key} URL entry did not redirect to /manual?token=: {url_page} {find_error(body)}")
    token = m.group(2)
    # Title::getFullURL() canonicalises SPECIAL pages to
    # /w/index.php?title=Special:.../manual&token=<hex> — reuse the redirect
    # target's path+query for the manual page GET.
    u = urllib.parse.urlparse(url_page)
    manual_path = (u.path or "/") + ("?" + u.query if u.query else "")
    manual_url, body = page_get(op, base, manual_path)
    # The fetched <title> prefills the manual title field (best-effort fetch:
    # example.org always answers). OOUI php renders single-quoted attributes.
    if "value='Example Domain'" not in body and "value='Example" not in body:
        raise FlowError(f"AddSource/{class_key} manual form not prefilled from the fetched "
                        f"metadata: {find_error(body)}")
    m = re.search(r"name='wptitle'[^>]*value='([^']*)'", body)
    prefilled_title = m.group(1) if m else ""
    token2 = edit_token(body)
    # wptitle is prefilled (a browser submits it); the author is still
    # required (agent-class). Append a run-unique marker to the fetched
    # title: example.org's <title> is FIXED ("Example Domain"), so without
    # it every run creates the same label and the next run's create-or-skip
    # REUSES the self-cleaned (deleted) item — a stale term-store hit that
    # fails the instance-of assertion on re-runs (seen on production). The
    # marker goes BEFORE the class disambiguation suffix (" (Website)" /
    # " (Webpage)" — the AddSource label convention), so the creation-time
    # suffix append stays idempotent: "<title> (E2E <ts>) (Website)".
    fields = {"wptitle": _unique_title(prefilled_title, int(time.time())),
              "wpauthors": author_qid, "wpEditToken": token2, "wpSubmit": "1"}
    if post_extra:
        fields.update(post_extra)
    url_page, body = page_post(op, manual_url, fields)
    # Duplication guard (create gate): the record matches an existing item
    # (here: the website's URL is the dogfood root) → the confirm page;
    # acknowledge ("No — create the item anyway") and continue.
    if re.search(r"/duplicate/Q\d+$", url_page):
        url_page, body = page_post(op, url_page, {"wpEditToken": edit_token(body)})
    if "/manual/content" in url_page:
        raise FlowError(f"AddSource/{class_key} manual still routed to a content step: {url_page}")
    return flow_final_item(op, base, api, url_page, body, f"AddSource/{class_key} (URL entry)")


def _unique_title(prefilled_title: str, ts: int) -> str:
    """Run-unique manual title for the URL-first flows: inserts " (E2E <ts>)"
    BEFORE a trailing parenthetical — the AddSource class disambiguation
    suffix (" (Website)", " (Webpage)") must stay at the very end so the
    creation-time suffix append is idempotent."""
    m = re.search(r" \(([^)]*)\)$", prefilled_title)
    if m:
        return prefilled_title[:m.start()] + f" (E2E {ts})" + m.group(0)
    return prefilled_title + f" (E2E {ts})"


def website_item_matching(op, api: str, site_name: str) -> str | None:
    """A website-class item whose label matches the site name, or None.
    Mirrors the server-side parent inference's search (wbsearchentities +
    an instance-of website filter) — used to decide which outcome the
    webpage parent inference must have produced (production may already
    have a real record for a well-known site, e.g. 'Example Domain')."""
    website_class = resolve_label(op, api, "website", "item")
    instance_of = resolve_label(op, api, "instance of", "property")
    if website_class is None or instance_of is None:
        raise FlowError("website class / instance-of property not resolvable")
    r = api_call(op, api, {"action": "wbsearchentities", "search": site_name,
                           "language": "en", "type": "item", "limit": 20, "format": "json"})
    for hit in r.get("search", []):
        qid = hit["id"]
        claims, _ = entity_claims(op, api, qid)
        if first_value(claims, instance_of) == website_class:
            return qid
    return None


def normalize_host(url: str) -> str:
    """Mirror of the server's SiteRootMatcher::normalizeHost: lowercase,
    trailing dot stripped, `www.` collapsed. '' for an unparseable URL. A
    scheme-less input (a bare host) is treated as https://host — urlparse
    would otherwise parse it as a path with no hostname."""
    if "://" not in url:
        url = "https://" + url
    try:
        host = (urllib.parse.urlparse(url).hostname or "").lower().rstrip(".")
    except ValueError:
        return ""
    return host[4:] if host.startswith("www.") else host


def website_item_by_root_host(op, api: str, host: str) -> str | None:
    """API-based host scan: a website-class item whose URL statement's
    normalized host equals the given host, or None. Mirrors the SERVER's
    host-match intent (root URL host against the URL statements of
    website-class items) but reads the TERM STORE + claims directly (no
    WDQS — deterministic; the server reads WDQS, which is eventually
    consistent, so the two agree for pre-existing records)."""
    website_class = resolve_label(op, api, "website", "item")
    instance_of = resolve_label(op, api, "instance of", "property")
    url_prop = resolve_label(op, api, "URL", "property")
    target = normalize_host(host)
    if website_class is None or instance_of is None or url_prop is None or not target:
        return None
    r = api_call(op, api, {"action": "wbsearchentities", "search": "Example Domain",
                           "language": "en", "type": "item", "limit": 20, "format": "json"})
    for hit in r.get("search", []):
        qid = hit["id"]
        claims, _ = entity_claims(op, api, qid)
        if first_value(claims, instance_of) != website_class:
            continue
        url_value = first_value(claims, url_prop)
        if url_value and normalize_host(str(url_value)) == target:
            return qid
    return None


def flow_source_webpage_parent_hint(op, base: str, api: str) -> None:
    """Webpage parent inference — asserted against the LIVE state, three
    branches (in server priority order):
      1. a website item whose URL host matches the root (WDQS host match) →
         the parent is AUTO-ASSIGNED silently — prefilled, NO confirmation
         banner (the host-match auto-assign, add-flow round-3 follow-up);
      2. else a website record matching the site NAME → the site-name
         fallback prefills with the confirmation banner;
      3. else → the "No record found for <root>" hint (the website is real,
         our record isn't). Never silently nothing."""
    url, body = page_get(op, base, "/wiki/Special:AddSource/webpage")
    token = edit_token(body)
    url, body = page_post(op, url, {
        "wpurl": "https://example.org/no-parent",
        "wpEditToken": token, "wpSubmit": "1",
    })
    m = re.search(r"(Special:AddSource/webpage/manual)[^'\"]*token=([0-9a-f]+)", url)
    if not m:
        raise FlowError(
            f"AddSource/webpage URL entry did not redirect to /manual?token=: {url} {find_error(body)}")
    u = urllib.parse.urlparse(url)
    manual_path = (u.path or "/") + ("?" + u.query if u.query else "")
    _, body = page_get(op, base, manual_path)
    parent = input_value(body, "wpparent")
    if website_item_by_root_host(op, api, "example.org") is not None:
        # Host match (e.g. production's Example Domain record) — the parent
        # must be prefilled SILENTLY (no confirmation banner).
        if not parent or "wb-entity-confirm" in body:
            raise FlowError(
                f"AddSource/webpage parent NOT auto-assigned from the root-URL host "
                f"match (parent={parent!r}, banner={'wb-entity-confirm' in body}): "
                f"{find_error(body)}")
        return
    if website_item_matching(op, api, "Example Domain") is not None:
        # A website record exists by NAME but no URL host matches — the
        # site-name fallback prefills with the confirmation banner.
        if not parent or "wb-entity-confirm" not in body:
            raise FlowError(
                f"AddSource/webpage parent NOT inferred via the site-name fallback "
                f"although a website record exists (parent={parent!r}): {find_error(body)}")
        return
    # No website record — the "No record found for" hint must render. The
    # parsed message autolinks the root URL (bare-URL autolink in the
    # message text) — assert the distinctive fragment, not a URL-contiguous
    # string.
    if "No record found for" not in body or "Add the website first" not in body:
        raise FlowError(
            f"AddSource/webpage manual form missing the no-record parent hint "
            f"(title={input_value(body, 'wptitle')!r}, parent={parent!r}): "
            f"{find_error(body)}")


def flow_source_webpage_parent_match(op, base: str, api: str,
                                     author_qid: str) -> tuple[str, str]:
    """Webpage parent inference — the HOST-MATCH branch: a website-class
    record with a URL statement host-matching the entered page's root
    exists on BOTH stacks (production's Q562 'Example Domain'; the dev/CI
    dogfood website, which reaches WDQS via the CI TTL preload — the
    fresh-stack WDQS updater is unreliable), so a webpage under that root
    must AUTO-ASSIGN the website as the parent: the manual form prefills
    wpparent with a website-class Q-id and NO confirmation banner, and the
    created webpage carries the `part of` statement.

    The server's host match reads WDQS (eventually consistent), so the
    flow RETRIES the URL entry until the server's own inference renders
    the silent prefill (bounded black-box wait).

    Returns (webpage qid, matched website qid). No fixture is created —
    the record pre-exists on both stacks."""
    if website_item_by_root_host(op, api, "example.org") is None:
        raise FlowError(
            "no website record with a URL host of example.org — the dogfood/"
            "production fixture is missing (host-match branch cannot run)")

    manual_url = None
    deadline = time.time() + 60
    delay = 0.5
    while True:
        url, body = page_get(op, base, "/wiki/Special:AddSource/webpage")
        token = edit_token(body)
        url, body = page_post(op, url, {
            "wpurl": "https://example.org/e2e-page",
            "wpEditToken": token, "wpSubmit": "1",
        })
        m = re.search(r"(Special:AddSource/webpage/manual)[^'\"]*token=([0-9a-f]+)", url)
        if not m:
            raise FlowError(
                f"AddSource/webpage URL entry did not redirect to /manual?token=: {url} {find_error(body)}")
        u = urllib.parse.urlparse(url)
        manual_path = (u.path or "/") + ("?" + u.query if u.query else "")
        manual_url, body = page_get(op, base, manual_path)
        parent = input_value(body, "wpparent")
        if parent and "wb-entity-confirm" not in body:
            break  # the host-match auto-assign fired
        if "wb-entity-confirm" in body:
            # The site-name fallback fired (WDQS lagging) — retry until the
            # host match wins.
            parent = None
        if time.time() >= deadline:
            raise FlowError(
                f"AddSource/webpage host-match auto-assign did not fire within 60s "
                f"(last parent={parent!r}, banner={'wb-entity-confirm' in body}): "
                f"{find_error(body)}")
        time.sleep(delay)
        delay = min(delay * 2, 10.0)
    # The prefilled parent must be a WEBSITE-class item (the server's
    # class-filtered matching contract), not any fuzzy false positive.
    website_class = resolve_label(op, api, "website", "item")
    instance_of = resolve_label(op, api, "instance of", "property")
    if website_class is None or instance_of is None:
        raise FlowError("website class / instance-of property not resolvable")
    claims, _ = entity_claims(op, api, parent)
    if first_value(claims, instance_of) != website_class:
        raise FlowError(f"AddSource/webpage inferred parent {parent} is not a website-class item")
    token2 = edit_token(body)
    # A browser submits every visible field. example.org 404s every non-root
    # path (only the site root answers 200), so the page fetch fails and the
    # title is NOT prefilled — the parent inference runs off the SITE ROOT
    # fetch, which succeeds. Post the title ourselves (with the run-unique
    # marker; the class suffix is appended at creation).
    fields = {
        "wptitle": f"Page-flow E2E webpage {int(time.time())}",
        "wpauthors": author_qid,
        "wpparent": parent,
        "wpEditToken": token2,
        "wpSubmit": "1",
    }
    url, body = page_post(op, manual_url, fields)
    if "/manual/content" in url:
        raise FlowError(f"AddSource/webpage manual still routed to a content step: {url}")
    webpage_qid = flow_final_item(op, base, api, url, body,
                                  "AddSource/webpage (parent inference)")
    return webpage_qid, parent


def flow_source_webpage_parent_subdomain(op, base: str, api: str,
                                         author_qid: str) -> tuple[str, str]:
    """Webpage parent inference — the ANCESTOR-DOMAIN branch (the
    subdomain follow-up): the recorded website's host may be a PARENT of
    the entered page's host — "univ-lorraine.fr" is the site of
    "scifa.univ-lorraine.fr" — so a webpage on a subdomain of a recorded
    website must auto-assign that website too.

    The page URL is https://scifa<runid>.example.org/... — a NON-resolving
    subdomain of the recorded dogfood website (example.org on both stacks;
    the run-unique host label keeps the URL-entry duplication guard from
    colliding with leftovers of an aborted earlier run). The host match is
    pure WDQS (no fetch involved — the ancestor match runs on the
    normalized hosts), so the flow is deterministic: the manual form must
    prefill wpparent with the website-class Q-id and NO confirmation
    banner, exactly like the exact-host branch. Before the ancestor-domain
    change this URL matched nothing (exact host only) and the fetch
    failing left NO parent — the regression this flow guards.

    Returns (webpage qid, matched website qid)."""
    if website_item_by_root_host(op, api, "example.org") is None:
        raise FlowError(
            "no website record with a URL host of example.org — the dogfood/"
            "production fixture is missing (subdomain branch cannot run)")

    page_host = f"scifa{int(time.time())}.example.org"
    manual_url = None
    deadline = time.time() + 60
    delay = 0.5
    while True:
        url, body = page_get(op, base, "/wiki/Special:AddSource/webpage")
        token = edit_token(body)
        url, body = page_post(op, url, {
            "wpurl": f"https://{page_host}/e2e-subdomain-page",
            "wpEditToken": token, "wpSubmit": "1",
        })
        m = re.search(r"(Special:AddSource/webpage/manual)[^'\"]*token=([0-9a-f]+)", url)
        if not m:
            raise FlowError(
                f"AddSource/webpage URL entry did not redirect to /manual?token=: {url} {find_error(body)}")
        u = urllib.parse.urlparse(url)
        manual_path = (u.path or "/") + ("?" + u.query if u.query else "")
        manual_url, body = page_get(op, base, manual_path)
        parent = input_value(body, "wpparent")
        if parent and "wb-entity-confirm" not in body:
            break  # the ancestor-domain host match auto-assigned the parent
        if "wb-entity-confirm" in body:
            # The site-name fallback fired (WDQS lagging) — retry until the
            # host match wins (scifa.example.org does not resolve, so the
            # site-name fallback would never fire on its own).
            parent = None
        if time.time() >= deadline:
            raise FlowError(
                f"AddSource/webpage subdomain host-match auto-assign did not fire within 60s "
                f"(last parent={parent!r}, banner={'wb-entity-confirm' in body}): "
                f"{find_error(body)}")
        time.sleep(delay)
        delay = min(delay * 2, 10.0)
    # The prefilled parent must be a WEBSITE-class item (the server's
    # class-filtered matching contract) — the example.org website, matched
    # through the scifa.example.org subdomain.
    website_class = resolve_label(op, api, "website", "item")
    instance_of = resolve_label(op, api, "instance of", "property")
    if website_class is None or instance_of is None:
        raise FlowError("website class / instance-of property not resolvable")
    claims, _ = entity_claims(op, api, parent)
    if first_value(claims, instance_of) != website_class:
        raise FlowError(f"AddSource/webpage inferred parent {parent} is not a website-class item")
    token2 = edit_token(body)
    fields = {
        "wptitle": f"Page-flow E2E subdomain webpage {int(time.time())}",
        "wpauthors": author_qid,
        "wpparent": parent,
        "wpEditToken": token2,
        "wpSubmit": "1",
    }
    url, body = page_post(op, manual_url, fields)
    webpage_qid = flow_final_item(op, base, api, url, body,
                                  "AddSource/webpage (subdomain parent inference)")
    return webpage_qid, parent


def page_wikitext(op, api: str, title: str) -> str:
    """The current wikitext of a page (the HTML page has rendered headings,
    not `== Heading ==`)."""
    r = api_call(op, api, {
        "action": "query", "titles": title, "prop": "revisions",
        "rvprop": "content", "rvslots": "main", "format": "json",
        "formatversion": "2",
    })
    pages = r.get("query", {}).get("pages", [])
    if not pages or "missing" in pages[0]:
        raise FlowError(f"page {title!r} is missing")
    return pages[0].get("revisions", [{}])[0].get("slots", {}).get("main", {}).get("content", "")


def flow_source_manual_prose_step(op, base: str, api: str, class_key: str,
                                  field: str, heading: str, text: str) -> str:
    """The page-prose fields live on the MAIN manual form (one form step, no
    content step): a manual book create carries its Summary textarea there,
    and the submitted prose lands on the Source: page."""
    label = f"Page-flow E2E manual {heading.lower()} {int(time.time())}"
    url, body = page_get(op, base, f"/wiki/Special:AddSource/{class_key}/manual")
    if f"wp{field.removeprefix('wp')}" not in body:
        raise FlowError(f"{class_key} manual form missing the {field} textarea")
    token = edit_token(body)
    url, body = page_post(op, url, {
        "wptitle": label, field: text, "wpEditToken": token, "wpSubmit": "1",
    })
    if "/manual/content" in url:
        raise FlowError(f"{class_key}/manual still routed to a content step: {url}")
    qid = flow_final_item(op, base, api, url, body, f"AddSource/{class_key}/manual ({heading})")
    r = api_call(op, api, {"action": "wbgetentities", "ids": qid, "props": "sitelinks", "format": "json"})
    title = (r.get("entities", {}).get(qid, {}).get("sitelinks", {}).get("wikibase", {}).get("title", ""))
    if not title:
        raise FlowError(f"{qid} has no classic page sitelink")
    page = page_wikitext(op, api, title)
    if f"== {heading} ==" not in page or text not in page:
        print("DEBUG wikitext:", page[:1500])
        raise FlowError(f"{title} missing the == {heading} == section")
    return qid


def flow_source_manual_abstract_cloner(op, base: str, api: str) -> str:
    """Scholarly-article manual form: the abstract cloner (language + text +
    provenance) and keywords + provenance live on the main form; submitting
    creates directly (no content step) and writes the abstract statement +
    page sections."""
    label = f"Page-flow E2E manual abstract {int(time.time())}"
    abstract_text = "E2E manual cloner abstract."
    url, body = page_get(op, base, "/wiki/Special:AddSource/scholarlyArticle/manual")
    for expected in ("wpabstract[0][text]", "wpabstract[0][provenanceKind]",
                     "wpkeywords", "wpkeywordsProvenanceKind",
                     "wb-abstract-fetch-button"):
        if expected not in body:
            raise FlowError(f"scholarlyArticle manual form missing {expected}")
    token = edit_token(body)
    url, body = page_post(op, url, {
        "wptitle": label,
        "wpabstract[0][language]": "en",
        "wpabstract[0][text]": abstract_text,
        "wpabstract[0][provenanceKind]": "url",
        "wpabstract[0][provenanceDetail]": "https://example.org/e2e-abstract",
        "wpkeywords": "alpha, beta",
        "wpkeywordsProvenanceKind": "openalex",
        "wpEditToken": token,
        "wpSubmit": "1",
    })
    if "/manual/content" in url:
        raise FlowError(f"scholarlyArticle manual still routed to a content step: {url}")
    qid = flow_final_item(op, base, api, url, body, "AddSource/scholarlyArticle/manual (abstract cloner)")
    r = api_call(op, api, {"action": "wbgetentities", "ids": qid, "props": "sitelinks", "format": "json"})
    title = (r.get("entities", {}).get(qid, {}).get("sitelinks", {}).get("wikibase", {}).get("title", ""))
    if not title:
        raise FlowError(f"{qid} has no classic page sitelink")
    page = page_wikitext(op, api, title)
    assert_abstract_migrated(op, api, qid, page, title, abstract_text)
    if "== Key words ==" not in page or "alpha, beta" not in page:
        raise FlowError(f"{title} missing the Key words page section")
    if "OpenAlex" not in page:
        raise FlowError(f"{title} missing the keywords provenance attribution")
    # The abstract statement carries the content source qualifier (the URL).
    abstract_prop = resolve_label(op, api, "abstract", "property")
    prov_prop = resolve_label(op, api, "content source", "property")
    claims, _ = entity_claims(op, api, qid)
    qualifier_values = []
    for stmt in claims.get(abstract_prop, []):
        for qual in stmt.get("qualifiers", {}).get(prov_prop, []):
            qualifier_values.append(qual.get("datavalue", {}).get("value"))
    if "https://example.org/e2e-abstract" not in qualifier_values:
        raise FlowError(f"{qid} abstract content source qualifier missing the URL ({qualifier_values!r})")
    return qid


def flow_addsource_api_prose(op, base: str, api: str, class_key: str,
                             extra: dict, heading: str, text: str) -> str:
    """API/MCP parity: action=addsource accepts the page-prose field and the
    API-created Source: page carries the same section as the browser form."""
    token = api_call(op, api, {"action": "query", "meta": "tokens", "format": "json"})["query"]["tokens"]["csrftoken"]
    title = f"Page-flow E2E api {heading.lower()} {int(time.time())}"
    params = {
        "action": "addsource", "class": class_key, "title": title,
        "token": token, "format": "json", **extra,
    }
    r = api_call(op, api, params, post=True)
    if r.get("error"):
        raise FlowError(f"addsource {class_key} prose rejected: {r['error']}")
    qid = r.get("source", {}).get("entityId")
    page_title = r.get("source", {}).get("pageTitle")
    if not qid or not page_title:
        raise FlowError(f"addsource {class_key} prose did not create an item/page: {r}")
    page = page_wikitext(op, api, page_title)
    if heading == "Abstract":
        assert_abstract_migrated(op, api, qid, page, page_title, text)
    elif f"== {heading} ==" not in page or text not in page:
        raise FlowError(f"{page_title} missing the API-written == {heading} == section")
    return qid


def flow_source_content_step(op, base: str, api: str, doi: str, author_qid: str,
                             license_qid: str = "") -> str:
    """Scholarly-article single-form review step: the review form carries the
    abstract cloner (language + text + provenance), keywords + provenance and
    the Fetch abstract button; submitting creates the item directly (no
    content step). Requires the OpenAlex harvest to have found content
    (fixture replay).

    When license_qid is given, the review step also uploads a local access
    file (mode=file) — one submit, no second step to carry it over."""
    url, body = page_get(op, base, "/wiki/Special:AddSource")
    token = edit_token(body)
    url, body = page_post(op, url, {"wpclass": "scholarlyArticle", "wpEditToken": token, "wpSubmit": "1"})
    token = edit_token(body)
    url, body = page_post(op, url, {"wpdoi": doi, "wpEditToken": token, "wpSubmit": "1"})
    m = re.search(r"/wiki/Special:AddSource/scholarlyArticle/([0-9a-f]+)$", url)
    if not m:
        raise FlowError(f"scholarlyArticle DOI search did not redirect: {url} {find_error(body)}")
    token = m.group(1)

    url, body = page_get(op, base, f"/wiki/Special:AddSource/scholarlyArticle/{token}")
    candidates = ooui_options(body, "mw-input-wpcandidates")
    index = "0"
    token2 = edit_token(body)
    url, body = page_post(op, url, {
        "wpcandidates": index, "wpEditToken": token2, "wpSubmit": "1",
    })
    m = re.search(rf"/wiki/Special:AddSource/scholarlyArticle/{token}/review/{index}$", url)
    if not m:
        raise FlowError(f"scholarlyArticle select did not redirect to review: {url} {find_error(body)}")

    # SpecialAddSource overrides the base execute() with its own class-scoped
    # routing, so it must register the shared Add* modules itself.
    for module in ("entityconfirm", "uploadmeta", "languagemulti", "provenance", "abstractfetch"):
        if f"ext.libreScienceTools.{module}" not in body:
            raise FlowError(
                f"AddSource review page does not load ext.libreScienceTools.{module} "
                f"(the shared Add* modules are missing after the execute() override)")
    for expected in ("wpabstract[0][text]", "wpabstract[0][provenanceKind]",
                     "wpkeywords", "wpkeywordsProvenanceKind",
                     "wb-abstract-fetch-button"):
        if expected not in body:
            raise FlowError(f"scholarlyArticle review form missing {expected}")
    # The OpenAlex harvest (fixture replay) prefilled the abstract cloner.
    prefilled_abstract = textarea_value(body, "wpabstract[0][text]").strip()
    if prefilled_abstract == "":
        raise FlowError("scholarlyArticle review form did not prefill the harvested abstract")

    # Review (with the required author) + — when a license is given — the
    # access field in file mode with a local image upload.
    token3 = edit_token(body)
    review = {"wpauthors": author_qid, "wpEditToken": token3, "wpSubmit": "1"}
    review["wpabstract[0][language]"] = "en"
    review["wpabstract[0][text]"] = "E2E review-step abstract."
    review["wpabstract[0][provenanceKind]"] = "crossref"
    review["wpkeywords"] = "e2e, keywords"
    review["wpkeywordsProvenanceKind"] = "openalex"
    files = {}
    if license_qid:
        png = base64.b64decode(
            "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=="
        )
        review["wpaccessMode"] = "file"
        review["wplicense"] = license_qid
        files["wpaccessFile"] = ("access.png", png, "image/png")
    if files:
        url, body = page_post_multipart(op, url, review, files)
    else:
        url, body = page_post(op, url, review)
    if "/content" in url:
        raise FlowError(f"scholarlyArticle review still routed to a content step: {url}")
    qid = flow_final_item(op, base, api, url, body, "AddSource/scholarlyArticle (review step)")
    # The Source: page must carry the Abstract + Key words sections.
    m = re.search(r"/wiki/(Source:[^?#]+)", url)
    if m:
        page_title = urllib.parse.unquote(m.group(1)).replace("_", " ")
        content = ""
        for attempt in range(15):
            r = api_call(op, api, {"action": "query", "titles": page_title, "prop": "revisions",
                                   "rvprop": "content", "format": "json"})
            for p in r.get("query", {}).get("pages", {}).values():
                content = p.get("revisions", [{}])[0].get("*", "")
            if "== Abstract ==" in content and "== Key words ==" in content:
                break
            if content == "":
                r2 = api_call(op, api, {"action": "parse", "page": page_title,
                                        "prop": "wikitext", "format": "json"})
                content = r2.get("parse", {}).get("wikitext", {}).get("*", "")
                if "== Abstract ==" in content and "== Key words ==" in content:
                    break
            time.sleep(2)
        if "== Abstract ==" not in content or "== Key words ==" not in content:
            raise FlowError(f"{page_title} missing the Abstract/Key words sections "
                            f"(url={url!r}, content={content[:160]!r})")
    texts = abstract_statement_texts(op, api, qid)
    if "E2E review-step abstract." not in texts:
        raise FlowError(f"{qid} abstract statement missing the review-step text (got {texts!r})")
    return qid


def flow_sourceabstract_api(op, api: str, doi: str) -> None:
    """The Fetch abstract button's API: action=sourceabstract returns the
    best-effort abstract + keywords + provider for a DOI (fixture replay)."""
    r = api_call(op, api, {
        "action": "sourceabstract", "doi": doi, "format": "json",
    })
    if r.get("error"):
        raise FlowError(f"sourceabstract API rejected: {r['error']}")
    data = r.get("sourceabstract") or {}
    if not data.get("abstract") or not data.get("source"):
        raise FlowError(f"sourceabstract returned no abstract/provider: {data!r}")


def flow_fictional_character(op, base: str, api: str) -> str:
    """Special:AddFictionalCharacter (issue follow-up): Wikidata name search →
    select → review → create. The label auto-generates as "{given} {family}
    (fictional character)"; the class is fixed to the fictional-character
    class (hidden field)."""
    url, body = page_get(op, base, "/wiki/Special:AddFictionalCharacter")
    if "wpEditToken" not in body:
        raise FlowError("Special:AddFictionalCharacter not usable")
    token = edit_token(body)
    url, body = page_post(op, url, {"wpname": "Sherlock Holmes", "wpEditToken": token, "wpSubmit": "1"})
    m = re.search(r"/wiki/Special:AddFictionalCharacter/([0-9a-f]+)$", url)
    if not m:
        raise FlowError(f"fictional-character search did not redirect: {url} {find_error(body)}")
    token = m.group(1)

    url, body = page_get(op, base, f"/wiki/Special:AddFictionalCharacter/{token}")
    candidates = ooui_options(body, "mw-input-wpcandidates")
    index = "0"
    token2 = edit_token(body)
    url, body = page_post(op, url, {
        "wpcandidates": index, "wpEditToken": token2, "wpSubmit": "1",
    })
    m = re.search(rf"/wiki/Special:AddFictionalCharacter/{token}/review/{index}$", url)
    if not m:
        raise FlowError(f"fictional-character select did not redirect to review: {url} {find_error(body)}")

    token3 = edit_token(body)
    # The alias field (fictional-character follow-up): posted on the review
    # step and stored as an item alias (English).
    url, body = page_post(op, url, {
        "wpalias": "The Detective", "wpEditToken": token3, "wpSubmit": "1",
    })
    m = re.search(r"/wiki/Item:(Q\d+)$", url)
    if not m:
        raise FlowError(f"fictional-character did not create an item: {url} {find_error(body)}")
    qid = m.group(1)
    aliases = entity_aliases(op, api, qid)
    if "The Detective" not in aliases:
        raise FlowError(
            f"fictional-character alias round-trip failed on {qid}: got {aliases}")
    print(f"[ok] AddFictionalCharacter alias round-trip on {qid} -> {aliases}")
    return qid


def flow_source_book_access_file(op, base: str, api: str, label: str,
                                 author_qid: str, license_qid: str,
                                 content: bytes | None = None,
                                 filename: str = "original.png",
                                 ctype: str = "image/png",
                                 internal: bool = False) -> str:
    """Access field, local-file mode (issue #35): AddSource/book/manual with
    accessMode=file uploads a file (multipart), license required; the file
    lands as File:<label>.<ext> (auto-named, original name ignored) and the
    item carries the file + license statements. The default content is a
    1x1 PNG; pass content/filename/ctype for other types (e.g. a PDF).

    internal=True sends the "no public licence (internal use only)"
    checkbox instead of a licence; the server records "All rights
    reserved" and gates the bytes to logged-in readers."""
    if content is None:
        content = base64.b64decode(
            "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=="
        )
    url, body = page_get(op, base, "/wiki/Special:AddSource/book/manual")
    token = edit_token(body)
    fields = {
        "wptitle": label,
        "wpauthors": author_qid,
        "wpaccessMode": "file",
        "wpEditToken": token,
        "wpSubmit": "1",
    }
    if internal:
        fields["wpinternalUse"] = "1"
    else:
        fields["wplicense"] = license_qid
    url, body = page_post_multipart(op, url, fields, {
        # The OOUI form renders wp + field key as-is: "accessFile" -> "wpaccessFile".
        "wpaccessFile": (filename, content, ctype),
    })
    if "/manual/content" in url:
        raise FlowError(f"AddSource/book manual still routed to a content step: {url}")
    qid = flow_final_item(op, base, api, url, body, "AddSource/book/manual (access file)")
    return qid


# Minimal but well-formed PDF (one page with a text run) — enough for the
# upload allow-list, the MIME sniffing and the special page's iframe preview.
E2E_PDF = (b"%PDF-1.4\n"
           b"1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n"
           b"2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n"
           b"3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 300] "
           b"/Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>\nendobj\n"
           b"4 0 obj\n<< /Length 44 >>\nstream\nBT /F1 12 Tf 72 260 Td (E2E) Tj ET\nendstream\nendobj\n"
           b"5 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>\nendobj\n"
           b"trailer\n<< /Root 1 0 R /Size 6 >>\n"
           b"%%EOF\n")


def flow_multi_access_editor(op, base: str, api: str, label: str,
                            author_qid: str, license_qid: str) -> str:
    """The multi-access editor end-to-end: upload one access file through
    action=accessupload, then submit a URL + file entry in the hidden
    `accessEntries` JSON. The classic Source: page must render both links
    (url1 + the file extension) with target=_blank."""
    _, body = page_get(op, base, "/wiki/Special:AddSource/book/manual")
    token = edit_token(body)
    _, api_body = page_post_multipart(op, base + "/api.php", {
        "action": "accessupload",
        "format": "json",
        "mode": "file",
        "label": label,
        "internal": "0",
        "token": token,
    }, {
        "file": ("multi.pdf", E2E_PDF, "application/pdf"),
    })
    try:
        upload = json.loads(api_body)["accessupload"]
    except (ValueError, KeyError) as exc:
        raise FlowError(f"action=accessupload failed: {api_body[:500]!r}") from exc
    entries = [
        { "type": "url", "url": "https://example.org/multi", "public": "1", "archive": "" },
        { "type": "file", "fileTitle": upload["fileTitle"], "public": "1",
          "license": license_qid, "language": "en" },
    ]
    page, body = page_get(op, base, "/wiki/Special:AddSource/book/manual")
    token = edit_token(body)
    page, body = page_post(op, page, {
        "wptitle": label,
        "wpauthors": author_qid,
        "wpaccessEntries": json.dumps(entries),
        "wpEditToken": token,
        "wpSubmit": "1",
    })
    qid = flow_final_item(op, base, api, page, body, "AddSource/book/manual (multi access)")
    claims, _ = entity_claims(op, api, qid)
    url_prop = resolve_label(op, api, "access URL", "property")
    if not first_value(claims, url_prop):
        raise FlowError(f"{qid} item has no access URL statement: {claims.get(url_prop)!r}")
    has_file_prop = resolve_label(op, api, "has access file", "property")
    has_file_claims = claims.get(has_file_prop, [])
    if not has_file_claims:
        raise FlowError(
            f"{qid} item has no `has access file` statement (legacy file shape still written?)")
    file_item = has_file_claims[0].get("mainsnak", {}).get("datavalue", {}).get("value", {}).get("id")
    license_prop = resolve_label(op, api, "license", "property")
    file_claims, _ = entity_claims(op, api, file_item)
    if first_value(file_claims, license_prop) != license_qid:
        raise FlowError(
            f"access-file item {file_item} missing the license ({license_qid}): "
            f"{first_value(file_claims, license_prop)!r}")
    page_title = item_sitelink_page(op, api, qid)
    if not page_title:
        raise FlowError(f"{qid} has no Source: sitelink page")
    cell = source_access_cell(op, api, page_title)
    if "https://example.org/multi" not in cell or "url1" not in cell:
        raise FlowError(f"{qid} access cell did not render the URL link: {cell!r}")
    if "Special:SourceFile" not in cell or "PDF:" not in cell or ">en</a>" not in cell:
        raise FlowError(f"{qid} access cell did not render the language-grouped file link: {cell!r}")
    print(f"[ok] multi-access editor -> {qid}: url1 + PDF: en link, "
          f"access-file item {file_item} carries the license")
    return qid


def flow_api_access_file(op, base: str, api: str, label: str) -> tuple[str, str, str]:
    """The append-only `accessFile` field of action=addsource — the machine
    path the MCP tool uses, in the tool's own order: create the source first
    (the item label names the file), upload the bytes through
    action=accessupload with internal=1, then attach the file with a qid
    update. Asserts the semantic access-file item, the login-only status
    qualifier, the internal-use category, and that a second attach is a
    no-op (alreadyLinked). Returns (source qid, access-file item, File title).
    """
    # 1. Create the source (metadata only) — the label names the file.
    _, body = page_get(op, base, "/wiki/Special:AddSource/book/manual")
    token = edit_token(body)
    r = api_call(op, api, {
        "action": "addsource", "format": "json", "class": "book",
        "title": label, "token": token,
    }, post=True)
    source = r.get("source", {})
    qid = source.get("entityId")
    item_label = source.get("label")
    if not qid or not item_label:
        raise FlowError(f"action=addsource (create) returned no item/label: {json.dumps(r)[:800]}")

    # 2. Upload the bytes (internal use only).
    _, api_body = page_post_multipart(op, base + "/api.php", {
        "action": "accessupload", "format": "json", "mode": "file",
        "label": item_label, "internal": "1", "token": token,
    }, {"file": ("mcp-access.pdf", E2E_PDF, "application/pdf")})
    try:
        upload = json.loads(api_body)["accessupload"]
    except (ValueError, KeyError) as exc:
        raise FlowError(f"action=accessupload (accessFile) failed: {api_body[:500]!r}") from exc

    # 3. Attach it — append-only, one File: page.
    access_file = {"fileTitle": upload["fileTitle"], "internal": True, "language": "en"}
    r2 = api_call(op, api, {
        "action": "addsource", "format": "json", "class": "book", "qid": qid,
        "accessFile": json.dumps(access_file), "token": token,
    }, post=True)
    attached = (r2.get("source") or {}).get("accessFile") or {}
    if not attached.get("fileId"):
        raise FlowError(f"accessFile was not attached: {json.dumps(r2)[:800]}")
    if attached.get("alreadyLinked"):
        raise FlowError("the first accessFile attach must not report alreadyLinked")
    if attached.get("public"):
        raise FlowError("an internal accessFile must not be public")

    claims, _ = entity_claims(op, api, qid)
    has_file_prop = resolve_label(op, api, "has access file", "property")
    status_prop = resolve_label(op, api, "access status", "property")
    has_file_claims = claims.get(has_file_prop, [])
    if not has_file_claims:
        raise FlowError(f"{qid} has no `has access file` statement")
    file_item = has_file_claims[0]["mainsnak"]["datavalue"]["value"]["id"]
    if file_item != attached["fileId"]:
        raise FlowError(f"`has access file` points at {file_item}, not {attached['fileId']}")
    status = (has_file_claims[0].get("qualifiers", {}).get(status_prop) or [{}])[0]
    status_value = (status.get("datavalue") or {}).get("value")
    if status_value != "login":
        raise FlowError(f"access status qualifier is {status_value!r}, expected 'login'")

    access_file_class = resolve_label(op, api, "access file", "item")
    instance_of_prop = resolve_label(op, api, "instance of", "property")
    file_prop = resolve_label(op, api, "file", "property")
    license_prop = resolve_label(op, api, "license", "property")
    file_claims, _ = entity_claims(op, api, file_item)
    if first_value(file_claims, instance_of_prop) != access_file_class:
        raise FlowError(f"{file_item} is not instance of access file")
    if not first_value(file_claims, file_prop):
        raise FlowError(f"{file_item} has no `file` statement")
    if not first_value(file_claims, license_prop):
        raise FlowError(f"{file_item} has no `license` statement (internal-use copy)")

    # The File: page carries the internal-use category (the human-readable
    # marker; the nginx gate reads the filesystem marker written alongside).
    file_page = "/wiki/File:" + urllib.parse.quote(upload["fileTitle"].replace(" ", "_"))
    _, file_body = page_get(op, base, file_page)
    if "Internal use only files" not in file_body:
        raise FlowError(f"{upload['fileTitle']} is missing Category:Internal use only files")

    # 4. Idempotency: the same attach is a no-op, not a second statement.
    r3 = api_call(op, api, {
        "action": "addsource", "format": "json", "class": "book", "qid": qid,
        "accessFile": json.dumps(access_file), "token": token,
    }, post=True)
    again = (r3.get("source") or {}).get("accessFile") or {}
    # MediaWiki flag convention: presence with '1' means true (a bare PHP
    # boolean serialises to '').
    if again.get("alreadyLinked") != "1":
        raise FlowError(f"the second accessFile attach was not a no-op: {json.dumps(r3)[:800]}")
    claims_after, _ = entity_claims(op, api, qid)
    if len(claims_after.get(has_file_prop, [])) != len(has_file_claims):
        raise FlowError("the second attach duplicated the `has access file` statement")

    print(f"[ok] API accessFile -> {qid}: File:{upload['fileTitle']} "
          f"(access-file item {file_item}, login-only, internal category, idempotent)")
    return qid, file_item, upload["fileTitle"]


def flow_source_book_access_url(op, base: str, api: str, label: str,
                                author_qid: str, url: str) -> str:
    """Access field, URL mode (issue #35): a non-direct access URL statement
    is written (no license, no upload)."""
    page, body = page_get(op, base, "/wiki/Special:AddSource/book/manual")
    token = edit_token(body)
    page, body = page_post(op, page, {
        "wptitle": label,
        "wpauthors": author_qid,
        "wpaccessMode": "url",
        "wpaccessUrl": url,
        "wpEditToken": token,
        "wpSubmit": "1",
    })
    return flow_final_item(op, base, api, page, body, "AddSource/book/manual (access url)")


def flow_source_book_access_na(op, base: str, api: str, label: str,
                               author_qid: str, description: str = "") -> str:
    """Access field, N/A mode (issue #35): no access statement is written —
    the infobox access row must fall back to "N/A". When a description is
    given, the Source: page must carry it as the == Overview == placeholder
    (no fetched content -> the item description is the page lead)."""
    page, body = page_get(op, base, "/wiki/Special:AddSource/book/manual")
    token = edit_token(body)
    fields = {
        "wptitle": label,
        "wpauthors": author_qid,
        "wpaccessMode": "na",
        "wpEditToken": token,
        "wpSubmit": "1",
    }
    if description:
        fields["wpdescription"] = description
    page, body = page_post(op, page, fields)
    return flow_final_item(op, base, api, page, body, "AddSource/book/manual (access na)")


def append_page_text(op, api: str, page_title: str, text: str) -> None:
    """Append wikitext to a page (used to warm a page's parser cache with a
    parser function the CI template set may not provide)."""
    r = api_call(op, api, {"action": "query", "meta": "tokens", "format": "json"})
    token = r["query"]["tokens"]["csrftoken"]
    r = api_call(op, api, {
        "action": "edit", "title": page_title, "appendtext": text,
        "token": token, "summary": "E2E: warm the access row", "format": "json",
    }, post=True)
    if r.get("edit", {}).get("result") != "Success":
        raise FlowError(f"append to {page_title} failed: {r!r}")


def page_parse_text(op, api: str, page_title: str) -> str:
    """Rendered HTML of a PAGE (action=parse&page=), i.e. through the parser
    cache — unlike source_access_cell(), which parses a text fragment and
    bypasses the page cache."""
    r = api_call(op, api, {"action": "parse", "page": page_title,
                           "prop": "text", "format": "json"})
    return r.get("parse", {}).get("text", {}).get("*", "")


def flow_update_source_add_access_url(op, base: str, api: str, qid: str,
                                      access_url: str) -> None:
    """UpdateSource: append a public access URL to the prefilled access
    editor and submit. Used to prove the post-save sync purge: the Source:
    page's parser cache must be invalidated by the update request itself, not
    only by the async refreshLinks job (up to 5 min)."""
    url, body = page_get(op, base, f"/wiki/Special:UpdateSource/{qid}")
    if "Update a source" not in body:
        raise FlowError(f"Special:UpdateSource/{qid} did not render: {find_error(body)}")
    title = input_value(body, "wptitle")
    authors = input_value(body, "wpauthors")
    class_item = input_value(body, "wpclass")
    if not title or not authors:
        raise FlowError(f"UpdateSource/{qid} did not prefill title/authors: {find_error(body)}")
    prefill = html.unescape( input_value(body, "wpaccessEntries") )
    try:
        entries = json.loads(prefill) if prefill else []
    except ValueError:
        entries = []
    if not isinstance(entries, list):
        entries = []
    entries.append({"type": "url", "url": access_url, "public": "1"})
    token = edit_token(body)
    url, body = page_post(op, url, {
        "wptitle": title, "wpauthors": authors,
        "wpdescription": input_value(body, "wpdescription"),
        "wppublisher": input_value(body, "wppublisher"),
        "wppages": input_value(body, "wppages"),
        "wpissuedYear": input_value(body, "wpissuedYear"),
        "wpclass": class_item,
        "wpaccessEntries": json.dumps(entries),
        "wpEditToken": token, "wpSubmit": "1",
    })
    if qid not in url:
        raise FlowError(f"UpdateSource/{qid} access update did not redirect: {url} {find_error(body)}")


def source_access_cell(op, api: str, page_title: str) -> str:
    """Renders the {{#source-access:}} cell in the context of the given
    Source: page (the parser function resolves the page's sitelinked item
    and renders its access statements)."""
    r = api_call(op, api, {"action": "parse", "title": page_title,
                           "text": "{{#source-access:}}", "format": "json"})
    return r.get("parse", {}).get("text", {}).get("*", "")


def flow_source_book_access_download(op, base: str, api: str, label: str,
                                     author_qid: str, license_qid: str, url: str) -> str:
    """Access field, direct-download mode (regression): AddSource/book/manual
    with accessMode=download fetches the file SERVER-SIDE (UploadFromUrl).
    Before the fetchFile() fix the URL-mode uploads never downloaded the
    body — verifyUpload saw a zero-size temp file and rejected the upload
    as EMPTY_FILE ("verifyUpload rejected (3)"). The file lands as
    File:<label>.png (auto-named, original name ignored) and the item
    carries the file + license statements."""
    url_page, body = page_get(op, base, "/wiki/Special:AddSource/book/manual")
    token = edit_token(body)
    url_page, body = page_post(op, url_page, {
        "wptitle": label,
        "wpauthors": author_qid,
        "wpaccessMode": "download",
        "wpdownloadUrl": url,
        "wplicense": license_qid,
        "wpEditToken": token,
        "wpSubmit": "1",
    })
    qid = flow_final_item(op, base, api, url_page, body,
                          "AddSource/book/manual (access download)")
    return qid


def flow_person_manual_form(op, base: str) -> None:
    """AddPerson manual form rendering (regressions):
    - the OpenAlex author-ID field resolves its label (the
      libresciencetools-field-openalexAuthor message was missing, so the
      field rendered the raw ⧼message-key⧽);
    - the Description field sits BELOW Given name / Family name.
    GET-only (page loads are not login-gated); no entity is created."""
    _, body = page_get(op, base, "/wiki/Special:AddPerson/manual")
    if "⧼" in body:
        i = body.find("⧼")
        raise FlowError(f"AddPerson/manual renders an unresolved message key: "
                        f"{body[max(0, i - 60):i + 80]!r}")
    if "OpenAlex ID</label>" not in body:
        raise FlowError("AddPerson/manual missing the resolved 'OpenAlex ID' field label")
    given = label_pos(body, "Given name")
    family = label_pos(body, "Family name")
    desc = label_pos(body, "Description")
    if -1 in (given, family, desc):
        raise FlowError(f"AddPerson/manual missing a name/description field label "
                        f"(given={given}, family={family}, description={desc})")
    if not (given < family < desc):
        raise FlowError(f"AddPerson/manual field order wrong: "
                        f"Given name={given}, Family name={family}, Description={desc} — "
                        f"the description must come below given/family")


def label_pos(body: str, text: str) -> int:
    """Position of an OOUI field label (<label …>Text</label>) in the form
    HTML, or -1. OOUI php-mode renders the label text directly inside the
    <label class="oo-ui-labelElement-label"> element."""
    m = re.search(r"<label[^>]*>\s*" + re.escape(text) + r"\s*</label>", body)
    return m.start() if m else -1


def flow_multi_image_editor(op, base: str, api: str, label: str, license_qid: str) -> str:
    """The multi-image editor end-to-end: upload one image through
    action=imageupload, submit it in the hidden `imageEntries` JSON, and
    check the Person: page renders the gallery (wb-image-gallery)."""
    png = base64.b64decode(
        "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=="
    )
    given, _, family = label.rpartition(" ")
    _, body = page_get(op, base, "/wiki/Special:AddPerson/manual")
    token = edit_token(body)
    _, api_body = page_post_multipart(op, base + "/api.php", {
        "action": "imageupload",
        "format": "json",
        "mode": "file",
        "license": license_qid,
        "label": label,
        "token": token,
    }, {
        "wpmediaFile": ("multi.png", png, "image/png"),
    })
    try:
        upload = json.loads(api_body)["imageupload"]
    except (ValueError, KeyError) as exc:
        raise FlowError(f"action=imageupload failed: {api_body[:500]!r}") from exc
    page, body = page_get(op, base, "/wiki/Special:AddPerson/manual")
    token = edit_token(body)
    page, body = page_post(op, page, {
        "wpgivenName": given,
        "wpfamilyName": family,
        "wpimageEntries": json.dumps([ { "fileTitle": upload["fileTitle"] } ]),
        "wpEditToken": token,
        "wpSubmit": "1",
    })
    qid = flow_final_item(op, base, api, page, body, "AddPerson/manual (multi image)")
    claims, _ = entity_claims(op, api, qid)
    image_prop = resolve_label(op, api, "image", "property")
    if not first_value(claims, image_prop):
        raise FlowError(f"{qid} item has no image statement: {claims.get(image_prop)!r}")
    flow_item_image_renders(op, base, api, qid, "-media.png")
    print(f"[ok] multi-image editor -> {qid}: item image statement + rendered gallery")
    return qid


def flow_person_portrait(op, base: str, api: str, label: str, license_qid: str) -> tuple[str, str]:
    """Special:AddPerson/manual + a LOCAL PORTRAIT upload (upload
    enhancements): the portrait section is collapsed behind the
    portraitInclude toggle — this flow checks the box, uploads a 1x1 PNG
    via multipart with the mandatory license + free-text author / license
    info. Returns (qid, File: page title)."""
    png = base64.b64decode(
        "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=="
    )
    given, _, family = label.rpartition(" ")
    url, body = page_get(op, base, "/wiki/Special:AddPerson/manual")
    token = edit_token(body)
    url, body = page_post_multipart(op, url, {
        "wpgivenName": given,
        "wpfamilyName": family,
        "wpportraitInclude": "1",
        "wpportraitMode": "file",
        "wpportraitLicense": license_qid,
        "wpportraitAuthor": "E2E Portrait Author",
        "wpportraitLicenseInfo": "E2E portrait license note",
        "wpEditToken": token,
        "wpSubmit": "1",
    }, {
        "wpportraitFile": ("portrait.png", png, "image/png"),
    })
    qid = flow_final_item(op, base, api, url, body, "AddPerson/manual (portrait)")
    return qid, f"File:{label}-portrait.png"


def radio_checked(body: str, name: str, value: str) -> bool:
    """True when the input named `name` with value `value` carries the
    `checked` attribute. Robust to attribute order and to single/double
    quotes (core's php-mode radios and OOUI's rendered radios differ)."""
    for m in re.finditer(r"<input\b[^>]*>", body):
        tag = m.group(0)
        if re.search(r"name=[\"']" + re.escape(name) + r"[\"']", tag) and \
                re.search(r"value=[\"']" + re.escape(value) + r"[\"']", tag):
            return "checked" in tag
    return False


def flow_media_editor_present(op, base: str) -> None:
    """The multi-image editor is the AddPerson/AddCollective/AddSoftware
    image surface (the old portrait/logo include toggle is gone)."""
    for path in ( "/wiki/Special:AddPerson/manual",
                  "/wiki/Special:AddCollective/manual",
                  "/wiki/Special:AddSoftware/manual" ):
        _, body = page_get(op, base, path)
        if "wb-media-editor" not in body or "wpimageEntries" not in body:
            raise FlowError(f"{path} missing the multi-image editor")
    # The dialog is JS-side: assert the served module declares the URL and
    # existing-file inputs (undeclared `urlInput`/`existingInput` used to
    # throw `ReferenceError` and render OOUI's "Something went wrong") and
    # the document-level clipboard listener.
    _, js = page_get(op, base,
        "/load.php?modules=ext.libreScienceTools.mediaeditor&lang=en&skin=vector&debug=true")
    for needle in [
        "var urlInput = new OO.ui.TextInputWidget",
        "var existingInput = new OO.ui.ComboBoxInputWidget",
        "mw.libreScienceTools.fileselect",
        "onPaste",
    ]:
        if needle not in js:
            raise FlowError(f"mediaeditor module: missing {needle}")
    print("[ok] AddPerson/AddCollective/AddSoftware render the multi-image editor")


def flow_person_portrait_source_restore(op, base: str, license_qid: str) -> None:
    """Source-radio preservation on an Add* error re-render (upload fix).

    The browser blob fallback converts a Wikimedia URL upload into a file
    upload and records the user's ORIGINAL mode in wbUploadmetaSourceType.
    When the converted upload is rejected (a ".svg" name carrying PNG
    bytes — the reported filetype-mime-mismatch), the re-rendered form must
    show the ORIGINAL source ("Paste a URL"), not the internal "file"
    conversion. No item is created (the flow asserts that)."""
    png = base64.b64decode(
        "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=="
    )
    label = f"Page-flow E2E source restore {int(time.time())}"
    given, _, family = label.rpartition(" ")
    url, body = page_get(op, base, "/wiki/Special:AddPerson/manual")
    token = edit_token(body)
    url, body = page_post_multipart(op, url, {
        "wpgivenName": given,
        "wpfamilyName": family,
        "wpportraitInclude": "1",
        "wpportraitMode": "file",
        # The blob fallback's marker: the user's original source was URL.
        "wbUploadmetaSourceType": "url",
        "wpportraitLicense": license_qid,
        "wpportraitAuthor": "E2E Portrait Author",
        "wpportraitLicenseInfo": "E2E portrait license note",
        "wpEditToken": token,
        "wpSubmit": "1",
    }, {
        # A ".svg" name with PNG bytes — the converted-upload MIME mismatch.
        "wpportraitFile": ("portrait.svg", png, "image/png"),
    })
    if "/wiki/Item:" in url or "/wiki/Person:" in url:
        raise FlowError("AddPerson portrait upload unexpectedly succeeded for a .svg-named PNG")
    if not radio_checked(body, "wpportraitMode", "url"):
        raise FlowError("AddPerson portrait error re-render lost the original 'url' source radio "
                        f"({find_error(body)})")
    if radio_checked(body, "wpportraitMode", "file"):
        raise FlowError("AddPerson portrait error re-render shows the internal 'file' conversion")
    print("[ok] AddPerson portrait: source radio preserved (url) after a converted-upload error")


def dest_file_name(label: str) -> str:
    """The server-side destination-file-name normalization for the Add*
    logo/portrait uploads (ImageUploadHelper::destName — issue report):
    whitespace runs in the label become dashes, so "European Space Agency"
    uploads as "File:European-Space-Agency-logo.png" (not the old space
    form). Mirrors the PHP `preg_replace('/\\s+/', '-', ...)`."""
    return re.sub(r"\s+", "-", label)


def assert_semantic_image_item(op, base: str, api: str, consumer_qid: str, label: str,
                               suffix: str, license_qid: str, author: str, license_info: str,
                               consumer_license: str | None = None) -> str:
    """The semantic-first image model (issue report): a NEW Add* logo/portrait
    upload creates the sitelinked image-class item carrying the image facts
    (license / image author / additional license information) + the File page
    carries the attribution — the CONSUMER entity (collective/person/software)
    only references the file via its `image` statement. Verifies:
      - the consumer has `image` but NO license / image author / license info;
      - the image item exists (label = the dashed file name sans extension),
        is instance-of the image class, holds the facts, and is sitelinked to
        the File page;
      - the File page text carries the Attribution block + the semantic
        license reference ([[Q42|label]], never a {{Q42}} call).
    Returns the image-item qid."""
    def resolve(label: str, etype: str) -> str:
        rid = resolve_label(op, api, label, etype)
        if not rid:
            raise FlowError(f"image-item flow: vocabulary label not found: {label!r}")
        return rid

    dashed = dest_file_name(label)
    file_title = f"File:{dashed}-{suffix}.png"
    image_item_label = f"{dashed}-{suffix}"

    # The consumer entity: `image` only — the image facts are NOT written
    # on the entity using the image (they belong to the file).
    claims, _ = entity_claims(op, api, consumer_qid)
    image_prop = resolve("image", "property")
    license_prop = resolve("license", "property")
    author_prop = author_name_prop_id(op, api)
    info_prop = resolve("additional license information", "property")
    image_url = str(first_value(claims, image_prop) or "")
    assert file_title.replace(" ", "_") in image_url.replace(" ", "_"), \
        f"{consumer_qid} image statement does not reference {file_title} ({image_url!r})"
    if consumer_license is None:
        assert first_value(claims, license_prop) is None, \
            f"{consumer_qid} must NOT carry a license statement (the file owns it)"
    else:
        # A software item legitimately carries its OWN software license; the
        # image license still belongs to the file (checked below). The same
        # property is used for both, so the expected value disambiguates.
        assert first_value(claims, license_prop) == consumer_license, \
            f"{consumer_qid} software license mismatch ({first_value(claims, license_prop)!r})"
    assert first_value(claims, author_prop) is None, \
        f"{consumer_qid} must NOT carry an image-author statement (the file owns it)"
    assert first_value(claims, info_prop) is None, \
        f"{consumer_qid} must NOT carry an additional-license-info statement (the file owns it)"

    # The image item: label = the dashed file name sans extension, sitelinked
    # to the File page. Resolve through the sitelink (authoritative), waited
    # for — not a one-shot label search (the item/term writes can lag the
    # upload response by a beat).
    image_qid = wait_until(
        lambda: (item_for_page(op, api, file_title) or {}).get("id"),
        60.0, f"the image item sitelinked to {file_title!r} ({image_item_label!r})")
    claims, _ = entity_claims(op, api, image_qid)
    assert first_value(claims, resolve("instance of", "property")) == resolve("image", "item"), \
        f"{image_qid} instance-of != image class"
    assert first_value(claims, license_prop) == license_qid, \
        f"{image_qid} license statement mismatch ({first_value(claims, license_prop)!r})"
    assert first_value(claims, author_prop) == author, \
        f"{image_qid} image-author statement mismatch ({first_value(claims, author_prop)!r})"
    assert first_value(claims, info_prop) == license_info, \
        f"{image_qid} additional-license-info statement mismatch ({first_value(claims, info_prop)!r})"
    r = api_call(op, api, {"action": "wbgetentities", "ids": image_qid,
                           "props": "sitelinks", "format": "json"})
    links = r.get("entities", {}).get(image_qid, {}).get("sitelinks", {})
    assert links.get("wikibase", {}).get("title") == file_title, \
        f"{image_qid} not sitelinked to {file_title} ({links})"

    # Semantic-first File page: the raw text carries {{#image-facts:}}; the
    # rendered page derives the Licensing/Attribution block from the item.
    _, raw = page_get(op, base, "/wiki/" + urllib.parse.quote(file_title.replace(" ", "_")) + "?action=raw")
    assert "{{#image-facts:}}" in raw, \
        f"{file_title} missing the semantic facts block; raw: {raw[:400]!r}"
    assert "{{" + license_qid + "}}" not in raw, \
        f"{file_title} renders the license item id as a template call"
    _, rendered = page_get(op, base, "/wiki/" + urllib.parse.quote(file_title.replace(" ", "_")))
    assert "Attribution" in rendered and author in rendered, \
        f"{file_title} rendered page missing the attribution block"
    assert license_qid in rendered, \
        f"{file_title} rendered page missing the semantic license reference"
    return image_qid


def flow_upload_special_form(op, base: str) -> None:
    """Special:Upload form rendering (upload enhancements, logged-in):
    the semantic license combobox replaces the core dropdown, the author +
    license-info fields exist, the "Maximum file size" note appears ONCE,
    and the validate-button wiring span is present on the URL field.
    GET-only; nothing is uploaded."""
    _, body = page_get(op, base, "/wiki/Special:Upload")
    if "wpEditToken" not in body:
        raise FlowError(f"Special:Upload not usable (logged-in? got {len(body)} bytes)")
    # The semantic license combobox: the OOUIComboboxField forces the OOUI
    # widget inside the php-mode UploadForm — an infusable
    # ComboBoxInputWidget carrying the wb-entity-combobox class + data-ooui
    # (entity-suggest infuses it client-side) with the preseed license
    # options. A plain `combobox` type would render an <input>+<datalist>
    # with no entity autocomplete ("native formatting" regression).
    if "oo-ui-comboBoxInputWidget" not in body:
        raise FlowError("Special:Upload license field is not an OOUI combobox widget")
    if "wb-entity-combobox" not in body:
        raise FlowError("Special:Upload license field is not the semantic combobox")
    if "data-ooui" not in body:
        raise FlowError("Special:Upload license combobox missing data-ooui (not infusable)")
    if "CC BY-SA 4.0" not in body:
        raise FlowError("Special:Upload license combobox missing the preseed license options")
    # Author + additional-license-info fields.
    if 'id="wpUploadAuthor"' not in body:
        raise FlowError("Special:Upload missing the image-author field")
    if 'id="wpUploadLicenseInfo"' not in body:
        raise FlowError("Special:Upload missing the additional-license-info field")
    # Semantic author/source modes: the checkbox + text/combobox pairs and
    # their row classes (the JS swaps the visible row; the server reads the
    # mode the checkbox selects).
    for field in ('wpUploadAuthorIsEntity', 'wpUploadSourceIsText', 'wpUploadSourceText'):
        if f'id="{field}"' not in body:
            raise FlowError(f"Special:Upload missing the {field} field")
    for cssclass in ('wb-upload-author-text', 'wb-upload-author-entity',
                     'wb-upload-source-entity', 'wb-upload-source-text'):
        if cssclass not in body:
            raise FlowError(f"Special:Upload missing the {cssclass} row")
    # The license help must render as the translated TEXT, never the raw
    # message key — MW 1.46 treats 'help' as raw HTML; the field uses
    # 'help-message' (a bare key string rendered verbatim before the fix).
    if "libresciencetools-upload-license-help" in body:
        raise FlowError("Special:Upload renders the raw license-help message key")
    if "Pick the license of the file" not in body:
        raise FlowError("Special:Upload license help text not rendered "
                        "(raw key instead of translated help)")
    # The single "Maximum file size" note (the duplicated parentheticals
    # are gone — the URL field's note slot carries the wiring span + the
    # URL-cap note).
    if body.count("Maximum file size") != 1:
        raise FlowError(
            f"Special:Upload 'Maximum file size' note appears {body.count('Maximum file size')} times, "
            f"expected exactly once")
    if "Maximum URL upload" not in body:
        raise FlowError("Special:Upload URL field missing the 100 MB URL-cap note")
    if body.count("wb-uploadmeta") < 1:
        raise FlowError("Special:Upload URL field missing the validate-button wiring span")
    # The source radio defaults to Url on a FRESH load (upload-ux batch):
    # URL uploads are the common case — the File radio is only checked once
    # the user picks it (or posts wpSourceType). The core UploadSourceField
    # radios are named wpSourceType with values 'File'/'Url'.
    def _radio_checked(radio_id: str) -> bool:
        m = re.search(r"<input[^>]*id=\"" + radio_id + r"\"[^>]*>", body)
        return bool(m) and "checked" in m.group(0)
    if not _radio_checked("wpSourceTypeurl"):
        raise FlowError("Special:Upload does not default to the Url source radio")
    if _radio_checked("wpSourceTypeFile"):
        raise FlowError("Special:Upload defaults to the File radio instead of Url")
    # 2026-09 UX batch: the "Copy internal embed code" checkbox (options
    # section, checked by default), the "Submit and upload another image from
    # same author" second submit button (name=wpUpload so core processes the
    # upload; value 'another' is the marker), and the uploadform module.
    m = re.search(r"<input[^>]*id=\"wpUploadCopyEmbed\"[^>]*>", body)
    if not m or "checked" not in m.group(0):
        raise FlowError("Special:Upload 'Copy internal embed code' checkbox missing or not checked by default")
    if "libresciencetools-upload-copyembed" in body:
        raise FlowError("Special:Upload renders the raw copy-embed message key")
    m = re.search(r"<button[^>]*id=\"wpUploadAnother\"[^>]*>", body)
    if not m:
        raise FlowError("Special:Upload missing the 'upload another' submit button")
    if 'name="wpUpload"' not in m.group(0) or 'value="another"' not in m.group(0):
        raise FlowError(f"Special:Upload 'upload another' button must carry name=wpUpload value=another: {m.group(0)}")
    if "ext.libreScienceTools.uploadform" not in body:
        raise FlowError("Special:Upload does not load ext.libreScienceTools.uploadform")
    if "ext.libreScienceTools.uploadpaste" not in body:
        raise FlowError("Special:Upload does not load ext.libreScienceTools.uploadpaste "
                        "(the early clipboard/drag intake)")


def flow_upload_special_source_restore(op, base: str) -> None:
    """Special:Upload source-radio preservation on a converted-upload error
    (upload fix). The browser blob fallback switches wpSourceType to File for
    the internal resubmit and records the user's ORIGINAL mode in
    wbUploadmetaSourceType. When the converted upload is rejected (a ".svg"
    name carrying PNG bytes — the reported filetype-mime-mismatch), the
    re-rendered form must show "Source URL", not "Source filename". No file
    is created."""
    png = base64.b64decode(
        "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=="
    )
    dest = f"E2E source restore {int(time.time())}"
    url, body = page_get(op, base, "/wiki/Special:Upload")
    token = edit_token(body)
    url, body = page_post_multipart(op, url, {
        "wpDestFile": dest + ".svg",
        "wpUploadDescription": "Uploaded by the page-flow E2E (source restore).",
        "wpUploadAuthor": "E2E Upload Author",
        "wpUploadmetaItemize": "1",
        # The blob fallback's converted state + the original-source marker.
        "wpSourceType": "File",
        "wbUploadmetaSourceType": "url",
        "wpIgnoreWarning": "1",
        "wpEditToken": token,
        "wpUpload": "1",
    }, {
        "wpUploadFile": (dest + ".svg", png, "image/png"),
    })
    if "does not match the detected MIME type" not in body:
        raise FlowError("Special:Upload did not surface the MIME mismatch for a "
                        f".svg-named PNG ({find_error(body)})")
    if not radio_checked(body, "wpSourceType", "url"):
        raise FlowError("Special:Upload error re-render lost the original 'url' source radio")
    if radio_checked(body, "wpSourceType", "File"):
        raise FlowError("Special:Upload error re-render shows the internal 'File' conversion")
    print("[ok] Special:Upload: source radio preserved (url) after a converted-upload error")


def flow_uploadmeta_module_source(op, base: str) -> None:
    """Regression guards on the SERVED uploadmeta module source. The three
    upload follow-up fixes are JS-side (browser blob fallback, dest-name
    normalization, description cap) — a curl E2E cannot execute them, so
    assert the shipped source (load.php?debug=true = unminified): the
    submit-time HOSTNAME parse (the Wikimedia 429 fceb99d fix — passing the
    full URL to isWikimediaHost made the blob fallback never fire), the
    2000-char description cap, and the normalizeDestName helper."""
    _, body = page_get(op, base,
        "/load.php?modules=ext.libreScienceTools.uploadmeta&lang=en&skin=vector&debug=true")
    if "new URL( url ).hostname" not in body:
        raise FlowError("uploadmeta module: submit handler missing the hostname parse "
                        "(Wikimedia 429 blob-fallback fix)")
    if "isWikimediaHost( url )" in body:
        raise FlowError("uploadmeta module: submit handler still passes the FULL URL to "
                        "isWikimediaHost (Wikimedia 429 blob-fallback regression)")
    if "DESCRIPTION_CAP = 2000" not in body:
        raise FlowError("uploadmeta module: description cap not raised to 2000")
    if "normalizeDestName" not in body:
        raise FlowError("uploadmeta module: dest-name normalization helper missing")
    # The blob-fallback resubmit must replicate the submit BUTTON's
    # name/value: native submit() drops it, and Special:Upload's core gates
    # processing on getCheck('wpUpload') — without the hidden replication the
    # converted file upload re-renders the form ("page refreshes, nothing
    # uploaded").
    if 'input[type="submit"]' not in body or "wbUploadmetaSourceUrl" not in body:
        raise FlowError("uploadmeta module: blob-fallback submit-button replication missing "
                        "(Special:Upload wpUpload gate regression)")
    # SVG-thumbnail source fix + source-radio preservation (upload fix): the
    # blob fallback fetches the ORIGINAL SVG for a Wikimedia SVG thumbnail
    # (never the PNG rendition, which mismatches the ".svg" destination name)
    # and records the user's original source selection so the server can
    # restore the radio on the converted-upload error re-render.
    if "function originalSvgUrl" not in body:
        raise FlowError("uploadmeta module: SVG-thumbnail original-URL helper missing "
                        "(PNG rendition uploaded under a .svg destination name)")
    # Nov 2026: the submit-time path resolves a Wikimedia FILE DESCRIPTION
    # page (an HTML page) to the file's own bytes URL first, and THEN applies
    # the SVG-thumbnail rule — the resolved URL is what is fetched.
    if "originalSvgUrl( direct ) || direct" not in body:
        raise FlowError("uploadmeta module: blob fallback does not resolve SVG thumbnails")
    if "resolveBytesUrl" not in body or "function isFilePage" not in body:
        raise FlowError("uploadmeta module: Wikimedia file-page resolution missing "
                        "(a /wiki/File:X description page is HTML, not the image)")
    if "iiurlwidth=640" not in body:
        raise FlowError("uploadmeta module: imageinfo does not request a preview width "
                        "(no thumburl -> the preview falls back to the HTML page URL)")
    if "wbUploadmetaSourceType" not in body:
        raise FlowError("uploadmeta module: original-source marker missing "
                        "(source radio reset on the converted-upload error)")
    # The Commons imageinfo request must carry iiprop=mime — without it the
    # payload has no MIME type and the validate preview cannot distinguish
    # images (shown as <img>) from other file types (shown as a file-icon
    # badge).
    if "iiprop=extmetadata%7Csize%7Curl%7Cmime" not in body:
        raise FlowError("uploadmeta module: Commons imageinfo request missing iiprop=mime "
                        "(preview/file-icon regression)")
    if "extensionForMime" not in body or "wb-uploadmeta-fileicon" not in body:
        raise FlowError("uploadmeta module: dest-name extension / file-icon helpers missing")
    # The validate-clicked-multiple-times fixes (upload-ux batch): the
    # latest-wins generation guard (a stale async license match must never
    # overwrite a newer fetch) and the confirmation-banner dedupe (only the
    # LATEST "logo license" dialog may stay).
    if "validateSeq" not in body:
        raise FlowError("uploadmeta module: latest-wins validate sequencing missing "
                        "(double-validate stale-overwrite regression)")
    if ".wb-entity-confirm[data-field=" not in body:
        raise FlowError("uploadmeta module: license-confirm banner dedupe missing "
                        "(multiple logo-license dialogs regression)")


def flow_imageeditor_module_source(op, base: str) -> None:
    """The image editor is an on-demand ResourceLoader module: assert the
    served bundle carries the editor, the container and the telemetry-off
    guard, and that the vendored asset itself is reachable."""
    _, body = page_get(op, base,
        "/load.php?modules=ext.libreScienceTools.imageeditor&lang=en&skin=vector&debug=true")
    for needle in [ "tui.ImageEditor", "wb-imageeditor-container", "toDataURL",
                    "usageStatistics = false" ]:
        if needle not in body:
            raise FlowError(f"imageeditor module: missing {needle}")
    page_get(op, base,
        "/extensions/LibreScienceTools/resources/tui-image-editor/tui-image-editor.min.js")


def flow_filepage_module_source(op, base: str) -> None:
    """File: page copy toolbar (2026-09 UX batch). The two copy buttons and
    the upload hand-off are JS-side (clipboard + window.opener), so a curl
    E2E cannot execute them — assert the served module source: the inline
    toolbar, the `[[File:…]]` snippet, and the wbuploadcopy / wbanother
    hand-off (the copy-on-upload + the upload-another opener reload)."""
    _, body = page_get(op, base,
        "/load.php?modules=ext.libreScienceTools.filepage&lang=en&skin=vector&debug=true")
    if "ca-wb-file-copyembed" not in body or "ca-wb-file-copylink" not in body:
        raise FlowError("filepage module: copy buttons missing")
    if "ca-wb-file-open" not in body or "libresciencetools-file-open-newtab" not in body:
        raise FlowError("filepage module: open-in-new-tab button missing")
    if "wb-file-toolbar" not in body:
        raise FlowError("filepage module: inline toolbar container missing")
    if "[[File:' + name + ']]" not in body:
        raise FlowError("filepage module: internal embed snippet construction missing")
    if "{{#interactive-svg:' + name + '}}" not in body:
        raise FlowError("filepage module: interactive SVG embed snippet construction missing")
    if "wbuploadcopy" not in body or "wbanother" not in body:
        raise FlowError("filepage module: upload hand-off params missing")
    if "window.opener.location.href" not in body:
        raise FlowError("filepage module: upload-another opener reload missing")
    if "libresciencetools-upload-another-next" not in body:
        raise FlowError("filepage module: explicit upload-another link missing")
    # The clipboard write on page load is blocked without a user gesture
    # (Firefox rejects it outright; Chromium needs the tab focused) — the
    # hand-off must fall back to a visible one-click copy notice.
    if "wb-uploadcopy-notice" not in body or "showCopyNotice" not in body:
        raise FlowError("filepage module: clipboard-blocked copy fallback notice missing")


def flow_clearfields_module_source(op, base: str) -> None:
    """The Update* clear/undo control is JS-side: assert the served module
    carries the ×/↶ classes and the discard warning key."""
    _, body = page_get(op, base,
        "/load.php?modules=ext.libreScienceTools.clearfields&lang=en&skin=vector&debug=true")
    for needle in [ "wb-clear-field", "wb-clear-field-undo",
                    "libresciencetools-undo-field-warning",
                    "libresciencetools-clear-field" ]:
        if needle not in body:
            raise FlowError(f"clearfields module: missing {needle}")


def flow_mediaopen_module_source(op, base: str) -> None:
    """The content-page media affordances are JS-side: assert the served
    module reads the server map, records the raw media URL for the viewer,
    moves wikitable credits, and keeps the open links for audio/video/PDF
    only (content images use the viewer's right-click card)."""
    _, body = page_get(op, base,
        "/load.php?modules=ext.libreScienceTools.mediaopen&lang=en&skin=vector&debug=true")
    for needle in ["wbEmbeddedFiles", "wb-media-open", "wb-media-details",
                   "wb-gallery-credits", "wb-table-credit-item", "tableCredit",
                   "wb-image-credits-toggle", "libresciencetools-imagecredits-show",
                   "data-wb-media-url", "isImage"]:
        if needle not in body:
            raise FlowError(f"mediaopen module: missing {needle}")
    if "wb-media-open-gallery" in body:
        raise FlowError("mediaopen module: the gallery paragraph still carries the old open-link class")


def flow_contentlayout_module_source(op, base: str) -> None:
    """The table/figure layout is JS-side: assert the served module contains
    the wrapper, the icon fullscreen control, the figure width constraint and
    the tall-figure rule."""
    _, body = page_get(op, base,
        "/load.php?modules=ext.libreScienceTools.contentlayout&lang=en&skin=vector&debug=true")
    for needle in ["wb-table-block", "wb-table-scroll", "wb-fullscreen-btn",
                   "wb-icon-fullscreen", "wb-icon-close", "requestFullscreen",
                   "constrainFigure", "wb-figure-row", "TALL_FIGURE_GAP_PX"]:
        if needle not in body:
            raise FlowError(f"contentlayout module: missing {needle}")
    _, styles = page_get(op, base,
        "/load.php?modules=ext.libreScienceTools.contentlayout&only=styles&lang=en&skin=vector&debug=true")
    for needle in ["wb-table-scroll", "clear: both", "wb-fullscreen-active",
                   "wb-figure-row", "wb-icon-fullscreen"]:
        if needle not in styles:
            raise FlowError(f"contentlayout styles: missing {needle}")


def flow_mediaviewer_module_source(op, base: str) -> None:
    """The image viewer is JS-side: assert the served module builds the
    fullscreen viewer, the right-click attribution card (which must not
    suppress the native context menu) and gallery navigation."""
    _, body = page_get(op, base,
        "/load.php?modules=ext.libreScienceTools.mediaviewer&lang=en&skin=vector&debug=true")
    for needle in ["wb-media-viewer", "wb-mv-info", "contextmenu", "galleryItems",
                   "requestFullscreen", "#Licensing",
                   "libresciencetools-mediaviewer-licensing"]:
        if needle not in body:
            raise FlowError(f"mediaviewer module: missing {needle}")
    if "on( 'contextmenu', showInfo )" not in body:
        raise FlowError("mediaviewer module: right-click must reveal the card without preventing the native menu")


def flow_videoshare_module_source(op, base: str) -> None:
    """TMH's end card is suppressed and replaced by the control-bar share
    button: assert the served module + style wires the player hook and hides
    the overlay."""
    _, body = page_get(op, base,
        "/load.php?modules=ext.libreScienceTools.videoshare&lang=en&skin=vector&debug=true")
    for needle in ["tmh.player.loaded", "wb-video-share-btn", "embedplayer",
                   "wb-icon-share", "openDialog", "wb-videoshare-section"]:
        if needle not in body:
            raise FlowError(f"videoshare module: missing {needle}")
    _, styles = page_get(op, base,
        "/load.php?modules=ext.libreScienceTools.videoshare&only=styles&lang=en&skin=vector&debug=true")
    for needle in ["vjs-mw-endcard", "display: none"]:
        if needle not in styles:
            raise FlowError(f"videoshare styles: missing {needle}")


def flow_selectionlinks_module_source(op, base: str) -> None:
    """The selected-text interlinking toolbar + arrival highlighter: assert
    the served module encodes/decodes the #wb-sel= payload, builds the
    toolbar and highlights the arrival text."""
    _, body = page_get(op, base,
        "/load.php?modules=ext.libreScienceTools.selectionlinks&lang=en&skin=vector&debug=true")
    for needle in ["wb-selection-toolbar", "wb-sel=", "toBase64Url",
                   "fromBase64Url", "wb-sel-highlight", "selectionchange"]:
        if needle not in body:
            raise FlowError(f"selectionlinks module: missing {needle}")
    _, styles = page_get(op, base,
        "/load.php?modules=ext.libreScienceTools.selectionlinks&only=styles&lang=en&skin=vector&debug=true")
    for needle in ["wb-selection-toolbar", "wb-sel-highlight"]:
        if needle not in styles:
            raise FlowError(f"selectionlinks styles: missing {needle}")


def flow_uploadform_module_source(op, base: str) -> None:
    """Special:Upload form behaviour is JS-side (source gating, the
    cancellable empty author/license warning, the same-origin fetch POST,
    the upload-another destination tab, inline error recovery and the CSRF
    token refresh) — assert the served module source."""
    _, body = page_get(op, base,
        "/load.php?modules=ext.libreScienceTools.uploadform&lang=en&skin=vector&debug=true")
    if "wpUploadFile" not in body or "wpSourceTypeFile" not in body:
        raise FlowError("uploadform module: file-source disable sync missing")
    if "window.confirm" not in body:
        raise FlowError("uploadform module: empty author/license warning missing")
    if "new FormData" not in body or "fetch(" not in body or "submitConverted" not in body:
        raise FlowError("uploadform module: same-origin fetch submission missing")
    if "wb-upload-token-failed" not in body or "refreshToken" not in body:
        raise FlowError("uploadform module: stale-CSRF-token detection/refresh missing")
    if "tokenRetryUsed" not in body or "startFetchSubmit( true )" not in body:
        raise FlowError("uploadform module: automatic CSRF-token retry missing")
    if "wb-upload-error" not in body:
        raise FlowError("uploadform module: inline error display missing")
    # A duplicate/exists warning shows the stock warning page immediately: the
    # response's stash form (wpSessionKey) is re-submitted. The old "Review"
    # interstitial re-submitted the original form without wpUpload and
    # cancelled the upload, so it must be gone.
    if "showWarningPage" not in body or "wpSessionKey" not in body:
        raise FlowError("uploadform module: stock warning page submission missing")
    if "warningContent" in body or "upload-review-warning" in body:
        raise FlowError("uploadform module: stale Review interstitial still present")
    if "wpUploadAnother" not in body or "window.open" not in body:
        raise FlowError("uploadform module: upload-another destination-tab wiring missing")
    if "wb-upload-loading" not in body or "armLoadingTimer" not in body or "LOADING_DELAY_MS" not in body:
        raise FlowError("uploadform module: delayed URL-loading overlay missing")
    if "wpSourceType" not in body or "wb-uploadmeta-preview" not in body or "clearPreview" not in body:
        raise FlowError("uploadform module: source-toggle preview clearing missing")
    # The module can execute before the body is parsed on a warm cache; the
    # init must retry at DOM ready instead of leaving the form unenhanced.
    if "DOMContentLoaded" not in body or "function init()" not in body:
        raise FlowError("uploadform module: DOM-ready init retry missing")
    # The paste/drop intake moved to the dependency-free uploadpaste module
    # (it binds before uploadmeta/uploadimage finish loading).
    if "$( document ).on( 'paste'" in body:
        raise FlowError("uploadform module: stale clipboard intake (moved to uploadpaste)")


def flow_preview_and_sectionreturn_module_source(op, base: str) -> None:
    """The shared content-form live preview and the section-return wiring are
    JS-side; assert the served modules carry the contract."""
    _, body = page_get(op, base,
        "/load.php?modules=ext.libreScienceTools.contentformpreview&lang=en&skin=vector&debug=true")
    for needle in ("wbContentPreviewKind", "wbgetentities", "attributedTo", "wb-form-preview"):
        if needle not in body:
            raise FlowError(f"contentformpreview module: {needle} missing")
    _, body = page_get(op, base,
        "/load.php?modules=ext.libreScienceTools.sectionreturn&lang=en&skin=vector&debug=true")
    if "wbSectionReturnAnchor" not in body or "mw-editform-cancel" not in body:
        raise FlowError("sectionreturn module: anchor wiring missing")


def flow_uploadpaste_module_source(op, base: str) -> None:
    """The Special:Upload paste/drop intake is a DEPENDENCY-FREE module so it
    binds while the heavier upload modules are still loading — the
    cold-cache paste race (a paste in that window used to be dropped). Assert
    the served module source carries the document-level listener, the
    `items` fallback, the explicit enable and the pre-parse queue."""
    _, body = page_get(op, base,
        "/load.php?modules=ext.libreScienceTools.uploadpaste&lang=en&skin=vector&debug=true")
    for needle in [
        "document.addEventListener( 'paste'",
        "clipboard.items",
        "input.disabled = false",
        "DOMContentLoaded",
        "wb-upload-drop-active",
    ]:
        if needle not in body:
            raise FlowError(f"uploadpaste module: missing {needle}")
    # Dependency-free is the point: a `dependencies` entry would re-create
    # the delay this module exists to remove.
    import pathlib
    cfg_path = (pathlib.Path(__file__).resolve().parents[2]
                / "extensions" / "LibreScienceTools" / "extension.json")
    if cfg_path.exists():
        modules = json.loads(cfg_path.read_text(encoding="utf-8"))["ResourceModules"]
        if "dependencies" in modules.get("ext.libreScienceTools.uploadpaste", {}):
            raise FlowError("uploadpaste module must stay dependency-free")


def flow_editsessionretry_module_source(op, base: str) -> None:
    """Edit-page stale-token recovery is JS-side: assert the served module
    source carries the body-class marker, the no-loop hidden field and the
    Save activation."""
    _, body = page_get(op, base,
        "/load.php?modules=ext.libreScienceTools.editsessionretry&lang=en&skin=vector&debug=true")
    if "wb-edit-token-refreshed" not in body or "wbTokenRetry" not in body:
        raise FlowError("editsessionretry module: token-refresh retry wiring missing")
    if "wpSave" not in body:
        raise FlowError("editsessionretry module: save button activation missing")


def flow_mentioncontext_module_source(op, base: str) -> None:
    """The "Copy internal mention" right-click menu is JS-side: assert the
    served module source carries the contextmenu handler and the
    "Capitalise first letter" menu item."""
    _, body = page_get(op, base,
        "/load.php?modules=ext.libreScienceTools.mentioncontext&lang=en&skin=vector&debug=true")
    if "contextmenu" not in body:
        raise FlowError("mentioncontext module: contextmenu handler missing")
    if "libresciencetools-mention-menu-capitalise" not in body:
        raise FlowError("mentioncontext module: capitalise-first-letter item missing")


def flow_themetoggle_module_source(op, base: str) -> None:
    """Vector 2022 quick theme toggle. The button and the client-preference
    writes are JS-side; assert the served module source and that a Vector
    2022 page loads the module."""
    _, body = page_get(op, base,
        "/load.php?modules=ext.themeToggle&lang=en&skin=vector-2022&debug=true")
    if "wb-theme-toggle" not in body or "skin-theme-clientpref-" not in body:
        raise FlowError("themetoggle module: button / theme-class wiring missing")
    if "vector-theme" not in body or "saveOption" not in body:
        raise FlowError("themetoggle module: vector-theme persistence missing")
    _, page = page_get(op, base, "/wiki/Main_Page")
    if "ext.themeToggle" not in page:
        raise FlowError("Vector 2022 page does not load ext.themeToggle")


def flow_osmsuggest_module_source(op, base: str) -> None:
    """The AddPerson/UpdatePerson place fields are OSM search comboboxes
    (osm-places): the served osmsuggest module must wire them to Nominatim
    (browser-first) and produce the canonical node|way|relation/<id> values
    the server-side OsmPlace validation expects. A curl E2E cannot execute
    the search, so assert the shipped source."""
    _, body = page_get(op, base,
        "/load.php?modules=ext.libreScienceTools.osmsuggest&lang=en&skin=vector&debug=true")
    if "nominatim.openstreetmap.org/search" not in body:
        raise FlowError("osmsuggest module: Nominatim search URL missing")
    if "row.osm_type + '/' + row.osm_id" not in body:
        raise FlowError("osmsuggest module: node|way|relation/<id> value construction missing")
    # The parallel human-readable place label (osm-places follow-up): a
    # picked suggestion also fills the hidden wpplaceOfBirthOsmLabel-style
    # field, and a non-picked change clears it (never a stale label with a
    # different id).
    if "labelName = name ? name + 'Label' : ''" not in body:
        raise FlowError("osmsuggest module: hidden place-label field resolution missing "
                        "(display-label capture regression)")
    if "setLabel( label )" not in body:
        raise FlowError("osmsuggest module: picked suggestion does not write the display "
                        "label (display-label capture regression)")


def flow_entityconfirm_module_source(op, base: str) -> None:
    """The autofill-confirm banner buttons ([Yes, that's right] / [No, let
    me correct]) are DELEGATED at document level (entityconfirm.js): the
    OOUI HTMLForm re-creates autoinfuse field layouts client-side from
    their data-ooui config, replacing the server-rendered banner node — a
    handler bound per-node at module load is orphaned and the buttons go
    dead (the AddPerson place-of-birth confirm report). A curl E2E cannot
    click, so assert the shipped source carries the delegated binding and
    not the old per-node wiring."""
    _, body = page_get(op, base,
        "/load.php?modules=ext.libreScienceTools.entityconfirm&lang=en&skin=vector&debug=true")
    if "$( document ).on( 'click', '.wb-entity-confirm-yes'" not in body:
        raise FlowError("entityconfirm module: missing the delegated [Yes] binding "
                        "(autoinfuse banner-node orphaning regression)")
    if "$( document ).on( 'click', '.wb-entity-confirm-no'" not in body:
        raise FlowError("entityconfirm module: missing the delegated [No] binding "
                        "(autoinfuse banner-node orphaning regression)")
    if "$( '.wb-entity-confirm' ).each" in body:
        raise FlowError("entityconfirm module: still binding per-node at module load "
                        "(banner buttons dead after OOUI autoinfuse regression)")
    if "wb-entity-confirm-yes" not in body or "data-field" not in body:
        raise FlowError("entityconfirm module: banner button/field-resolution logic missing")
    if "dispatchEvent( new Event( 'change'" not in body:
        raise FlowError("entityconfirm module: [No] does not re-sync the OOUI widget value "
                        "(cleared DOM value would not clear the combobox regression)")


def flow_gadget_module_source(op, base: str) -> None:
    """The entity toolbar's "Copy embed code" must offer TWO snippet flavours
    on click — internal (the {{#content:Q42}} wikitext for on-wiki embedding)
    and external (the <iframe> of Special:Embed for third-party pages). The
    controls live in the shared ext.libreScienceTools.entityactions module
    (gadget.js delegates to it; the Add* success popup reuses it). A curl E2E
    cannot click; assert the shipped source carries both snippet builders and
    the chooser wiring."""
    _, body = page_get(op, base,
        "/load.php?modules=ext.libreScienceTools.entityactions&lang=en&skin=vector&debug=true")
    if "contentSnippet" not in body or "{{#content:' + entityId + '}}" not in body:
        raise FlowError("entityactions module: internal {{#content:Q42}} snippet builder missing "
                        "(embed flavour chooser regression)")
    if "embedSnippet" not in body or "Special:Embed/" not in body:
        raise FlowError("entityactions module: external iframe snippet builder missing "
                        "(embed flavour chooser regression)")
    if "ca-wb-embed-copy-internal" not in body or "ca-wb-embed-copy-external" not in body:
        raise FlowError("entityactions module: embed flavour chooser buttons missing "
                        "(embed flavour chooser regression)")


def flow_addsource_label_preview(op, base: str) -> None:
    """The AddSource label-preview (addsource-labelpreview.js): class-scoped
    manual/review steps of Special:AddSource carry a Title field whose value
    becomes the item label with the class suffix appended at creation. The
    review/manual page must (1) expose the wbLabelSuffix JS config (the
    English " (Class)" suffix) and load ext.libreScienceTools
    .addsourcelabelpreview, and (2) the served module must contain the
    idempotent suffix-append logic (mirroring disambiguatedTitle). A curl
    E2E cannot type, so assert the server wiring + shipped source."""
    # The /book manual page (class-scoped, manual from blank): suffix set.
    _, body = page_get(op, base, "/wiki/Special:AddSource/book/manual")
    if "wbLabelSuffix" not in body or '" (Book)"' not in body:
        raise FlowError("AddSource/book manual missing the wbLabelSuffix config "
                        "(label-preview wiring): " + find_error(body))
    if "ext.libreScienceTools.addsourcelabelpreview" not in body:
        raise FlowError("AddSource/book manual does not load "
                        "ext.libreScienceTools.addsourcelabelpreview: " + find_error(body))
    # The class-picker ROOT has no class → no suffix, no module.
    _, root = page_get(op, base, "/wiki/Special:AddSource")
    if "ext.libreScienceTools.addsourcelabelpreview" in root:
        raise FlowError("AddSource class-picker root must NOT load the label-preview "
                        "module (no class selected yet)")
    # Module source: the idempotent suffix logic must be shipped.
    _, src = page_get(op, base,
        "/load.php?modules=ext.libreScienceTools.addsourcelabelpreview&lang=en&skin=vector&debug=true")
    if "wbLabelSuffix" not in src:
        raise FlowError("addsource-labelpreview module: wbLabelSuffix config read missing")
    if "endsWith( needle )" not in src:
        raise FlowError("addsource-labelpreview module: idempotent suffix-append missing "
                        "(double-suffix regression)")
    if "input[name=\"wptitle\"]" not in src:
        raise FlowError("addsource-labelpreview module: Title-field target missing")
    print("[ok] AddSource label preview: wbLabelSuffix + module on /book/manual, "
          "absent on the picker root, idempotent suffix logic shipped")


def flow_addperson_osm_rejects_name(op, base: str, api: str, person_class: str) -> None:
    """Server-side OSM id gate (osm-places): a place field carrying a raw
    NAME — an unpicked harvested label, or a typo — must be rejected on
    submit with the OSM validation error, and no item must be created."""
    label = f"Page-flow E2E bad place {int(time.time())}"
    url, body = page_get(op, base, "/wiki/Special:AddPerson/manual")
    token = edit_token(body)
    url, body = page_post(op, url, {
        "wpgivenName": "Bad",
        "wpfamilyName": f"Place {int(time.time())}",
        "wpplaceOfBirthOsm": "Cambridge",  # a name — never a valid OSM id
        "wpclass": person_class,
        "wpEditToken": token, "wpSubmit": "1",
    })
    if "Choose a place from the OpenStreetMap suggestions" not in body:
        raise FlowError(
            f"AddPerson/manual accepted a raw place name (no OSM validation error): "
            f"{find_error(body)}")
    # No item may have been created (the manual flow re-renders the form).
    hits = api_call(op, api, {"action": "wbsearchentities", "search": label,
                              "language": "en", "type": "item", "limit": 5, "format": "json"})
    if any(h.get("label", "") == label for h in hits.get("search", [])):
        raise FlowError("AddPerson/manual created an item despite the invalid OSM place")
    print("[ok] AddPerson OSM place gate: a raw place name is rejected, no item created")


def flow_upload_special_item(op, base: str, api: str, license_qid: str) -> str:
    """Special:Upload form submission (upload enhancements): uploads a 1x1
    PNG with the license combobox value (item id), author + license info,
    then verifies the item-per-upload — a sitelinked image item carrying the
    semantic statements — and the attribution block on the File page.
    Returns the image item qid."""
    png = base64.b64decode(
        "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=="
    )
    dest = f"E2E upload {int(time.time())}"
    url, body = page_get(op, base, "/wiki/Special:Upload")
    token = edit_token(body)
    url, body = page_post_multipart(op, url, {
        "wpDestFile": dest + ".png",
        "wpUploadDescription": "Uploaded by the page-flow E2E.",
        "wpLicense": license_qid,
        "wpUploadAuthor": "E2E Upload Author",
        "wpUploadLicenseInfo": "E2E upload license note",
        "wpUploadmetaItemize": "1",
        # The fixture is the same 1x1 PNG as the access-flow fixtures — the
        # duplicate-file WARNING would re-render the form; the E2E is not
        # testing duplicate handling.
        "wpIgnoreWarning": "1",
        "wpEditToken": token,
        "wpUpload": "1",
    }, {
        "wpUploadFile": (dest + ".png", png, "image/png"),
    })
    if "/wiki/File:" not in url and "File:" not in body:
        raise FlowError(f"Special:Upload did not land on the File page: {url} {find_error(body)}")

    # The image item: label = the file name without extension, sitelinked to
    # the File page. Resolve through the sitelink (authoritative), waited
    # for — not a one-shot label search.
    item_label = dest
    qid = wait_until(
        lambda: (item_for_page(op, api, f"File:{dest}.png") or {}).get("id"),
        60.0, f"the image item sitelinked to File:{dest}.png ({item_label!r})")
    claims, _ = entity_claims(op, api, qid)
    # instance of -> the image class, image -> the File: URL, license +
    # author + license info statements, sitelinked to the File page.
    # Self-contained label resolution (main()'s resolve is out of scope here).
    def resolve(label: str, etype: str) -> str:
        rid = resolve_label(op, api, label, etype)
        if not rid:
            raise FlowError(f"upload flow: vocabulary label not found: {label!r}")
        return rid
    image_class = resolve("image", "item")
    instance_of_prop = resolve("instance of", "property")
    image_prop = resolve("image", "property")
    license_prop = resolve("license", "property")
    author_prop = author_name_prop_id(op, api)
    info_prop = resolve("additional license information", "property")
    assert first_value(claims, instance_of_prop) == image_class, \
        f"{qid} instance-of != image class ({first_value(claims, instance_of_prop)})"
    image_url = first_value(claims, image_prop)
    # The File: URL is title-normalized — match the underscore form.
    assert image_url and "File:" in str(image_url) and dest.replace(" ", "_") in str(image_url), \
        f"{qid} missing image statement pointing at the uploaded file ({image_url!r})"
    license_value = first_value(claims, license_prop)
    assert license_value == license_qid, f"{qid} license statement mismatch ({license_value!r})"
    author_value = first_value(claims, author_prop)
    assert author_value == "E2E Upload Author", f"{qid} image-author statement missing ({author_value!r})"
    info_value = first_value(claims, info_prop)
    assert info_value == "E2E upload license note", \
        f"{qid} additional-license-info statement missing ({info_value!r})"
    # Sitelinked to the File: page.
    r = api_call(op, api, {"action": "wbgetentities", "ids": qid, "props": "sitelinks", "format": "json"})
    links = r.get("entities", {}).get(qid, {}).get("sitelinks", {})
    assert links.get("wikibase", {}).get("title") == f"File:{dest}.png", \
        f"{qid} not sitelinked to File:{dest}.png ({links})"

    # Semantic-first File page: the raw text carries {{#image-facts:}}; the
    # rendered page derives the Licensing/Attribution block from the item.
    # File DB keys normalize spaces to underscores — match the stored form.
    file_path = "/wiki/" + urllib.parse.quote(("File:" + dest + ".png").replace(" ", "_"))
    _, raw = page_get(op, base, file_path + "?action=raw")
    assert "{{#image-facts:}}" in raw, \
        f"File:{dest}.png missing the semantic facts block; raw: {raw[:400]!r}"
    assert "{{" + license_qid + "}}" not in raw, \
        f"File:{dest}.png renders the license item id as a template call"
    _, rendered = page_get(op, base, file_path)
    assert "Attribution" in rendered and "E2E Upload Author" in rendered, \
        "File:" + dest + ".png rendered page missing the attribution block"
    assert license_qid in rendered, \
        "File:" + dest + ".png rendered page missing the semantic license reference"

    # File: page copy toolbar (2026-09 UX batch): the served File page loads
    # the filepage module and carries the file name + direct media URL as JS
    # config vars (the buttons + the upload hand-off need them server-side).
    _, file_html = page_get(op, base,
        "/wiki/" + urllib.parse.quote(("File:" + dest + ".png").replace(" ", "_")))
    if "ext.libreScienceTools.filepage" not in file_html:
        raise FlowError(f"File:{dest}.png does not load ext.libreScienceTools.filepage")
    if '"wbFileName":"' + dest + '.png"' not in file_html:
        raise FlowError(f"File:{dest}.png missing the wbFileName config var")
    m = re.search(r'"wbFileUrl":"([^"]+)"', file_html)
    if not m or "/images/" not in m.group(1):
        raise FlowError(f"File:{dest}.png missing/incorrect the wbFileUrl config var")

    # --- re-upload (new version) -------------------------------------
    # Regression: UploadComplete passed replaceExistingFacts=false, so the
    # new version's author/license info never reached the existing image
    # item (the "authorship fields become blank" report). The re-upload page
    # must prefill the current facts and the submit must REPLACE them.
    reupload_path = (
        "/wiki/Special:Upload?wpDestFile=" + urllib.parse.quote(dest + ".png")
        + "&wpForReUpload=1"
    )
    prefill_url, prefill = page_get(op, base, reupload_path)
    if "prefilled from its current image record" not in prefill:
        raise FlowError("re-upload form does not show the prefill notice")
    if 'value="E2E Upload Author"' not in prefill:
        raise FlowError("re-upload form does not prefill the current author")
    # A different 2x2 PNG so this is a real new version (not the identical
    # byte stream, which core may warn about).
    png2 = base64.b64decode(
        "iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAYAAABytg0kAAAAFElEQVR42mNk+M9Qz0AEYBxVSF+FABJADveWkH6oAAAAAElFTkSuQmCC"
    )
    reupload_token = edit_token(prefill)
    url, body = page_post_multipart(op, prefill_url, {
        "wpDestFile": dest + ".png",
        "wpForReUpload": "1",
        "wpUploadDescription": "E2E re-upload summary.",
        "wpLicense": license_qid,
        "wpUploadAuthor": "E2E Reupload Author",
        "wpUploadLicenseInfo": "E2E reupload license note",
        "wpUploadmetaItemize": "1",
        "wpIgnoreWarning": "1",
        "wpEditToken": reupload_token,
        "wpUpload": "1",
    }, {
        "wpUploadFile": (dest + ".png", png2, "image/png"),
    })
    if "/wiki/File:" not in url and "File:" not in body:
        raise FlowError(f"Special:Upload re-upload did not land on the File page: {url} {find_error(body)}")
    claims, _ = entity_claims(op, api, qid)
    authors = claim_values(claims, author_prop)
    if authors != ["E2E Reupload Author"]:
        raise FlowError(
            f"re-upload did not replace the image author (got {authors!r}, "
            f"old 'E2E Upload Author' must be gone)")
    infos = claim_values(claims, info_prop)
    if infos != ["E2E reupload license note"]:
        raise FlowError(f"re-upload did not replace the license info (got {infos!r})")
    if first_value(claims, license_prop) != license_qid:
        raise FlowError("re-upload lost the license statement")
    _, raw_after = page_get(op, base, file_path + "?action=raw")
    assert "{{#image-facts:}}" in raw_after, \
        f"re-upload rewrote the File page text; raw: {raw_after[:400]!r}"
    print(f"[ok] Special:Upload re-upload -> {qid}: facts replaced, File page preserved")
    return qid

def create_api_item(op, api: str, label: str) -> str:
    """Creates a bare item via the API (labels only) — e.g. the publisher
    entity for the AddSource publisher-field test. This instance's Wikibase
    requires the FULL term form ({"en": {"language": "en", "value": …}});
    the short form {"en": "…"} is rejected (not-recognized-array)."""
    csrf = api_call(op, api, {"action": "query", "meta": "tokens", "format": "json"})
    token = csrf["query"]["tokens"]["csrftoken"]
    r = api_call(op, api, {
        "action": "wbeditentity", "new": "item",
        "data": json.dumps({"labels": {"en": {"language": "en", "value": label}}}),
        "token": token, "format": "json",
    }, post=True)
    if "entity" not in r:
        raise FlowError(f"wbeditentity(new=item) failed: {r}")
    qid = r["entity"]["id"]
    CREATED_ITEMS.append(qid)
    return qid


def flow_addsource_api(op, base: str, api: str, website_parent: str, author: str,
                       instance_of: str, url_prop: str, part_of_prop: str,
                       webpage_class: str) -> tuple[str, str]:
    """action=addsource (the entity-mode API module): create a webpage with
    authors + a website parent via the API, assert the response and the
    written statements, then update via qid with no-clobber semantics
    (the part-of link must survive a url-only update). Returns
    (webpage_qid, page_title)."""
    csrf = api_call(op, api, {"action": "query", "meta": "tokens", "format": "json"})
    token = csrf["query"]["tokens"]["csrftoken"]
    stamp = int(time.time())
    title = f"API-created page {stamp}"
    url1 = f"https://example.org/api/{stamp}"
    url2 = f"https://example.org/api/{stamp}-v2"

    r = api_call(op, api, {
        "action": "addsource", "class": "webpage", "title": title,
        "authors": author, "url": url1, "parent": website_parent,
        "token": token, "format": "json",
    }, post=True)
    if "source" not in r or not r["source"].get("created"):
        raise FlowError(f"action=addsource create failed: {r}")
    qid = r["source"]["entityId"]
    page_title = r["source"].get("pageTitle")
    if page_title is None:
        raise FlowError(f"action=addsource create returned no pageTitle for {qid}: {r}")
    claims, label = entity_claims(op, api, qid)
    assert_claim_ids(op, api, qid, "action=addsource create")
    assert first_value(claims, instance_of) == webpage_class, \
        f"API-created {qid} instance-of != web page ({first_value(claims, instance_of)})"
    assert first_value(claims, part_of_prop) == website_parent, \
        f"API-created {qid} missing part-of link to the website"
    assert first_value(claims, url_prop) == url1, f"API-created {qid} URL mismatch"
    print(f"[ok] action=addsource -> {qid} ({label}): webpage class, part-of -> "
          f"{website_parent}, URL; classic page {page_title}")

    r2 = api_call(op, api, {
        "action": "addsource", "class": "webpage", "qid": qid, "url": url2,
        "token": token, "format": "json",
    }, post=True)
    if "source" not in r2 or not r2["source"].get("updated"):
        raise FlowError(f"action=addsource update failed: {r2}")
    claims2, _ = entity_claims(op, api, qid)
    assert_claim_ids(op, api, qid, "action=addsource update")
    assert first_value(claims2, url_prop) == url2, f"update did not replace the URL ({claims2})"
    assert first_value(claims2, part_of_prop) == website_parent, \
        f"update clobbered the part-of link (no-clobber violated)"
    print(f"[ok] action=addsource (qid update) -> {qid}: URL replaced, part-of kept (no-clobber)")
    return qid, page_title


def flow_addspecialcontent_api(op, api: str, person: str, instance_of: str,
                               quotation_class: str, content_prop: str,
                               attributed_to_prop: str) -> str:
    """action=addspecialcontent: create a quotation, assert the response and
    the written statements, then update via qid (no-clobber). Returns the qid."""
    csrf = api_call(op, api, {"action": "query", "meta": "tokens", "format": "json"})
    token = csrf["query"]["tokens"]["csrftoken"]
    stamp = int(time.time())
    text1 = f"First words {stamp}"
    text2 = f"Revised words {stamp}"

    r = api_call(op, api, {
        "action": "addspecialcontent", "kind": "quotation",
        "label": f"Quotation {stamp}", "content": text1,
        "attributedTo": person, "language": "en",
        "token": token, "format": "json",
    }, post=True)
    if "content" not in r or not r["content"].get("created"):
        raise FlowError(f"action=addspecialcontent create failed: {r}")
    qid = r["content"]["entityId"]
    claims, _ = entity_claims(op, api, qid)
    assert_claim_ids(op, api, qid, "action=addspecialcontent create")
    assert first_value(claims, instance_of) == quotation_class, \
        f"API quotation {qid} instance-of != quotation class ({first_value(claims, instance_of)})"
    assert first_value(claims, content_prop), f"API quotation {qid} missing the payload"
    print(f"[ok] action=addspecialcontent -> {qid}: quotation classified + payload")

    r2 = api_call(op, api, {
        "action": "addspecialcontent", "kind": "quotation", "qid": qid,
        "content": text2, "token": token, "format": "json",
    }, post=True)
    if "content" not in r2 or not r2["content"].get("updated"):
        raise FlowError(f"action=addspecialcontent update failed: {r2}")
    claims2, _ = entity_claims(op, api, qid)
    payload = first_value(claims2, content_prop)
    assert payload is not None and text2 in str(payload), \
        f"update did not replace the payload ({payload})"
    assert first_value(claims2, attributed_to_prop) == person, \
        "update clobbered the attribution (no-clobber violated)"
    print(f"[ok] action=addspecialcontent (qid update) -> {qid}: payload replaced, attribution kept")

    # Multi-author `attributedTo` (the author-name panel writes a list): one
    # `attributed to` statement per id. The second id is the quotation class
    # item — any existing item id is a valid statement value here; the
    # assertion is the statement COUNT + the two values.
    r3 = api_call(op, api, {
        "action": "addspecialcontent", "kind": "quotation", "qid": qid,
        "attributedTo": f"{person}, {quotation_class}", "token": token, "format": "json",
    }, post=True)
    if "content" not in r3 or not r3["content"].get("updated"):
        raise FlowError(f"action=addspecialcontent multi-author update failed: {r3}")
    claims3, _ = entity_claims(op, api, qid)
    values = claim_values(claims3, attributed_to_prop)
    expected = {person, quotation_class}
    assert len(values) == 2 and set(values) == expected, \
        f"multi-author attributedTo wrote {values}, expected {sorted(expected)}"
    print(f"[ok] action=addspecialcontent multi-author -> {qid}: 2 attributed-to statements")
    return qid


def flow_addsemanticentity_api(op, api: str, instance_of: str, person_class: str) -> tuple[str, str]:
    """action=addsemanticentity: create a person (derived label), assert the
    response, the instance-of and the classic Person: page title, then update
    via qid. Returns (qid, page_title)."""
    csrf = api_call(op, api, {"action": "query", "meta": "tokens", "format": "json"})
    token = csrf["query"]["tokens"]["csrftoken"]
    stamp = int(time.time())

    r = api_call(op, api, {
        "action": "addsemanticentity", "kind": "person",
        "givenName": f"E2E{stamp}", "familyName": "Tester",
        "dateOfBirth": "2000-01-01",
        "token": token, "format": "json",
    }, post=True)
    if "semantic" not in r or not r["semantic"].get("created"):
        raise FlowError(f"action=addsemanticentity create failed: {r}")
    qid = r["semantic"]["entityId"]
    page_title = r["semantic"].get("pageTitle")
    if page_title is None:
        raise FlowError(f"action=addsemanticentity returned no Person: page for {qid}: {r}")
    claims, _ = entity_claims(op, api, qid)
    assert first_value(claims, instance_of) == person_class, \
        f"API person {qid} instance-of != person ({first_value(claims, instance_of)})"
    print(f"[ok] action=addsemanticentity -> {qid} ({page_title}): person + classic page")
    return qid, page_title


def flow_duplicate_api_id(op, base: str, api: str, collective_class: str,
                          wikidata_id_prop: str, sparql_url: str | None = None,
                          prop_direct: str | None = None,
                          wdqs_data_url: str | None = None) -> tuple[str, list[str], str]:
    """The duplication guard on action=addsemanticentity: an identical
    external id (Wikidata) aborts with a duplicate result (no create);
    confirmDuplicate=1 forces the create. The re-submit retries until WDQS
    has indexed the id (the guard reads WDQS — eventually consistent); a
    laggy first re-submit may CREATE a second item carrying the same id —
    the guard then matches whichever item WDQS has (asserted via the id
    statement itself). The re-submit labels share NO significant words with
    the first (the label signal would otherwise fire first). Returns
    (first qid, extra created qids, force-created qid)."""
    csrf = api_call(op, api, {"action": "query", "meta": "tokens", "format": "json"})
    token = csrf["query"]["tokens"]["csrftoken"]
    stamp = int(time.time())
    wid = f"Q{900000 + stamp % 100000}"  # syntactically valid, unique Wikidata-style id

    r = api_call(op, api, {
        "action": "addsemanticentity", "kind": "collective",
        "label": f"Alpha collective {stamp}", "collectiveClass": collective_class,
        "wikidataId": wid, "token": token, "format": "json",
    }, post=True)
    if "semantic" not in r or not r["semantic"].get("created"):
        raise FlowError(f"addsemanticentity (seed collective) failed: {r}")
    first_qid = r["semantic"]["entityId"]

    # The guard reads WDQS, so the first item's Wikidata-ID statement must be
    # indexed before the duplicate submit. CI can load the entity's RDF
    # directly (--wdqs-data-url) and otherwise polls read-only SPARQL; a
    # readiness wait here avoids the old submit-retry loop creating extra
    # duplicate items on every 2 s attempt.
    if wdqs_data_url:
        wdqs_load_entity(op, base, wdqs_data_url, first_qid)
    if sparql_url and prop_direct:
        if not wdqs_wait_for_wikidata_id(op, sparql_url, prop_direct, wikidata_id_prop, wid):
            print("  [warn] WDQS did not index the first item's Wikidata ID within 30 s; "
                  "falling back to submit retries")

    dup = None
    extra: list[str] = []
    last = None
    for attempt in range(1, 21):
        # Per-attempt labels: a laggy attempt creates its own item, and a
        # repeated label would fuzzy-match it on the next attempt — each
        # label is unique so ONLY the id signal can fire.
        last = api_call(op, api, {
            "action": "addsemanticentity", "kind": "collective",
            "label": f"Bravo collective {stamp} #{attempt}", "collectiveClass": collective_class,
            "wikidataId": wid, "token": token, "format": "json",
        }, post=True)
        if last.get("semantic", {}).get("duplicate"):
            dup = last["semantic"]
            break
        if last.get("semantic", {}).get("created"):
            extra.append(last["semantic"]["entityId"])  # the laggy create
        time.sleep(2)
    assert dup is not None, f"duplicate guard did not fire for identical Wikidata ID: {last}"
    matched = dup.get("duplicateOf")
    assert matched in [first_qid] + extra, f"duplicateOf names an unexpected item: {dup}"
    matched_claims, _ = entity_claims(op, api, matched)
    assert first_value(matched_claims, wikidata_id_prop) == wid, \
        f"the matched item {matched} does not carry the Wikidata ID {wid}"
    assert dup.get("match") == "id", f"match != id: {dup}"
    assert not dup.get("entityId"), f"duplicate result must not create: {dup}"
    print(f"[ok] action=addsemanticentity duplicate guard: identical Wikidata ID "
          f"-> {matched} (match=id, no create)")

    r2 = api_call(op, api, {
        "action": "addsemanticentity", "kind": "collective",
        "label": f"Charlie collective {stamp}", "collectiveClass": collective_class,
        "wikidataId": wid, "confirmDuplicate": "1", "token": token, "format": "json",
    }, post=True)
    if "semantic" not in r2 or not r2["semantic"].get("created"):
        raise FlowError(f"confirmDuplicate=1 did not force the create: {r2}")
    forced_qid = r2["semantic"]["entityId"]
    print(f"[ok] action=addsemanticentity confirmDuplicate=1 -> created {forced_qid}")
    return first_qid, extra, forced_qid


def flow_duplicate_manual(op, base: str, api: str, special: str, label: str,
                          class_item: str) -> tuple[str, str]:
    """The create-gate duplication guard on a manual flow: submitting a
    label that already exists (the fuzzy-label signal, term-store immediate)
    routes to the duplicate confirm page; [No — create the item anyway]
    POSTs back (CSRF-token form) and FORCE-creates a second item with the
    same label (the silent exact-label reuse is bypassed). Returns
    (first qid, second qid)."""
    url, body = page_get(op, base, f"/wiki/Special:{special}/manual")
    token = edit_token(body)
    fields = {"wpclass": class_item, "wpEditToken": token, "wpSubmit": "1"}
    if special == "AddPerson":
        given, _, family = label.rpartition(" ")
        fields["wpgivenName"] = given
        fields["wpfamilyName"] = family
    else:
        fields["wplabel"] = label
    url, body = page_post(op, url, fields)
    first_qid = flow_final_item(op, base, api, url, body, f"Special:{special}/manual")

    url, body = page_get(op, base, f"/wiki/Special:{special}/manual")
    fields2 = dict(fields)
    fields2["wpEditToken"] = edit_token(body)
    url, body = page_post(op, url, fields2)
    m = re.search(r"/wiki/Special:" + re.escape(special) + r"/([0-9a-f]{16})/duplicate/(Q\d+)$", url)
    if not m:
        raise FlowError(f"duplicate guard did not route to the confirm page: "
                        f"{url} {find_error(body)}")
    dup_qid = m.group(2)
    assert dup_qid == first_qid, f"duplicate confirm names {dup_qid}, expected {first_qid}"
    assert "Possible duplicate" in body, f"confirm page missing the warning title: {body[:400]}"
    assert f"/wiki/Item:{first_qid}" in body, \
        f"confirm page missing the existing-item link: {body[:600]}"
    # [No — create the item anyway]: a POST to the confirm URL (its own
    # wpEditToken).
    url2, body2 = page_post(op, url, {"wpEditToken": edit_token(body)})
    second_qid = flow_final_item(op, base, api, url2, body2, f"Special:{special}/manual")
    assert second_qid != first_qid, "force-create reused the first item"
    _, second_label = entity_claims(op, api, second_qid)
    assert second_label == label, \
        f"the force-created item carries {second_label!r}, expected the same label {label!r}"
    print(f"[ok] {special} duplicate guard (create gate): same label -> confirm -> "
          f"create-anyway made {second_qid} (≠ {first_qid})")
    return first_qid, second_qid


def _api_csrf(op, api: str) -> str:
    r = api_call(op, api, {"action": "query", "meta": "tokens", "type": "csrf", "format": "json"})
    return r["query"]["tokens"]["csrftoken"]


def _create_main_page(op, api: str, title: str, text: str, token: str) -> None:
    r = api_call(op, api, {
        "action": "edit", "title": title, "text": text, "token": token,
        "format": "json", "createonly": "1", "summary": "Page-flow E2E fixture",
    }, post=True)
    if r.get("edit", {}).get("result") != "Success":
        raise FlowError(f"could not create {title}: {r}")


def _delete_api_page(op, api: str, title: str, token: str, reason: str) -> None:
    r = api_call(op, api, {
        "action": "delete", "title": title, "token": token,
        "format": "json", "reason": reason,
    }, post=True)
    if "error" in r:
        raise FlowError(f"could not delete {title}: {r}")


def _resolve_item(op, api: str, page_title: str, timeout: float = 60.0) -> str:
    """The item sitelinked to a Main-namespace page, waited for via the
    sitelink table (wbgetentities by title), NOT the search/term store.

    PageSaveComplete creates the item synchronously, but the sitelink row /
    secondary data can lag the page save by a beat on a loaded runner, and
    the term store's label row can lag longer still — the old fixed 20 x 1 s
    `wbsearchentities` poll flaked on exactly that (2027-01-01). The sitelink
    is the authoritative link the flow asserts on, so wait on it directly.
    """
    def probe():
        entity = item_for_page(op, api, page_title)
        return entity.get("id") if entity else None
    return wait_until(probe, timeout,
                      f"the item sitelinked to {page_title!r}")


def _wait_label_searchable(op, api: str, label: str, qid: str, timeout: float = 60.0) -> None:
    """Wait until a freshly created item's label term is visible to the
    label search the duplicate guards use.

    The item sitelink is written synchronously with the page save
    (PageItemCreator), but the term-store row (wbt_*) lands via a deferred
    update and can lag the save response — the collision/duplicate-guard
    flows then miss the freshly created item and create a duplicate instead
    of warning (2027-01-01 CI flake in flow_collision_api, passed on retry).
    Wait on the term becoming searchable before asserting collision."""
    wait_until(
        lambda: resolve_label(op, api, label, "item") == qid,
        timeout, f"the label term {label!r} of {qid} to be searchable")


def flow_move_over_item_merge(op, base: str, api: str, instance_of: str,
                              class_item: str) -> str:
    """Moving a Main-namespace page OVER an existing page that has its own
    item (Special:MovePage delete-and-move): the destination page keeps the
    destination item (OrphanItemDeleter must NOT delete the vacated target's
    shell item), the source item's statements are migrated into it, and the
    source item is deleted. The 2026-12-29 "Fluid mechanics" -> "Fluid" bug.
    Returns the surviving destination item id (the caller tracks it)."""
    token = _api_csrf(op, api)
    ts = int(time.time())
    target = f"Page-flow E2E move target {ts}"
    source = f"Page-flow E2E move source {ts}"
    _create_main_page(op, api, target, f"Move-target fixture {ts}", token)
    target_qid = _resolve_item(op, api, target)
    _create_main_page(op, api, source, f"Move-source fixture {ts}", token)
    source_qid = _resolve_item(op, api, source)
    if target_qid == source_qid:
        raise FlowError(f"move-over: source and target share item {source_qid}")

    # The target item is the label + sitelink shell the orphan deleter kills.
    claims, _ = entity_claims(op, api, target_qid)
    if claims:
        raise FlowError(f"move-over: target item {target_qid} is not a bare shell ({claims})")

    claim = {
        "claims": {
            instance_of: [{
                "mainsnak": {
                    "snaktype": "value",
                    "property": instance_of,
                    "datavalue": {
                        "value": {"entity-type": "item", "numeric-id": int(class_item[1:]), "id": class_item},
                        "type": "wikibase-entityid",
                    },
                },
                "type": "statement",
                "rank": "normal",
            }]
        }
    }
    r = api_call(op, api, {
        "action": "wbeditentity", "id": source_qid, "data": json.dumps(claim),
        "token": token, "format": "json", "summary": "Move-over E2E fixture",
    }, post=True)
    if "entity" not in r:
        raise FlowError(f"move-over: could not add a statement to {source_qid}: {r}")

    # Special:MovePage "delete and move": the exact production flow (a plain
    # delete first would not exercise the move-over target handling).
    _, move_body = page_get(
        op, base, "/wiki/Special:MovePage?target=" + urllib.parse.quote(source))
    move_token = edit_token(move_body)
    move_url = f"{base.rstrip('/')}/wiki/Special:MovePage?action=submit"
    url, body = page_post(op, move_url, {
        "wpOldTitle": source,
        "wpNewTitleNs": "0",
        "wpNewTitleMain": target,
        "wpReason": "Page-flow E2E move-over fixture",
        "wpDeleteAndMove": "1",
        "wpMove": "1",
        "wpEditToken": move_token,
    })
    if not page_exists(op, api, target) or page_exists(op, api, source):
        raise FlowError(
            f"move-over: move failed (target exists={page_exists(op, api, target)}, "
            f"source exists={page_exists(op, api, source)}): {url} {find_error(body)}")

    dest = None
    merged_claims: dict = {}
    merged_label = ""
    source_missing = False
    # PageMoveComplete runs as a deferred update (POSTSEND) — poll briefly for
    # the merge to land before asserting the final state.
    for _ in range(20):
        dest = item_for_page(op, api, target)
        r = api_call(op, api, {"action": "wbgetentities", "ids": source_qid, "format": "json"})
        source_missing = "missing" in r.get("entities", {}).get(source_qid, {})
        merged_claims, merged_label = entity_claims(op, api, target_qid)
        if dest is not None and dest.get("id") == target_qid and source_missing \
                and first_value(merged_claims, instance_of) == class_item:
            break
        time.sleep(0.5)
    if dest is None or dest.get("id") != target_qid:
        raise FlowError(
            f"move-over: {target} links to {dest and dest.get('id')!r}, expected {target_qid}")
    if item_for_page(op, api, source) is not None:
        raise FlowError(f"move-over: source title {source} still has a sitelinked item")
    if not source_missing:
        raise FlowError(f"move-over: source item {source_qid} was not deleted after the merge")
    if first_value(merged_claims, instance_of) != class_item:
        raise FlowError(
            f"move-over: statement not migrated to {target_qid} "
            f"(got {first_value(merged_claims, instance_of)!r}, expected {class_item!r})")
    if merged_label != target:
        raise FlowError(
            f"move-over: target item label changed to {merged_label!r}, expected {target!r}")

    for title in (target, source):
        if title not in CREATED_CLASSIC_PAGES:
            CREATED_CLASSIC_PAGES.append(title)
    print(f"[ok] move-over merge: {target!r} keeps {target_qid}; "
          f"{source_qid} merged (statement migrated) and deleted")
    return target_qid


def flow_orphan_item_deletion(op, api: str, instance_of: str, class_item: str) -> str:
    """Page-deletion orphan cleanup: a Main page whose auto-created item has
    only the label + sitelink deletes that item; an item with a statement
    survives. Returns the surviving item id (the caller tracks it)."""
    token = _api_csrf(op, api)
    ts = int(time.time())

    deleted_page = f"Page-flow E2E orphan deleted {ts}"
    _create_main_page(op, api, deleted_page, f"Orphan fixture {ts}", token)
    deleted_qid = _resolve_item(op, api, deleted_page)
    _delete_api_page(op, api, deleted_page, token, "Orphan E2E fixture")
    for _ in range(15):
        r = api_call(op, api, {"action": "wbgetentities", "ids": deleted_qid, "format": "json"})
        entity = r.get("entities", {}).get(deleted_qid, {})
        if "missing" in entity:
            break
        time.sleep(1)
    else:
        raise FlowError(
            f"orphan cleanup did not delete {deleted_qid} after its page was deleted"
        )

    kept_page = f"Page-flow E2E orphan kept {ts}"
    _create_main_page(op, api, kept_page, f"Orphan kept fixture {ts}", token)
    kept_qid = _resolve_item(op, api, kept_page)
    claim = {
        "claims": {
            instance_of: [{
                "mainsnak": {
                    "snaktype": "value",
                    "property": instance_of,
                    "datavalue": {
                        "value": {"entity-type": "item", "numeric-id": int(class_item[1:]), "id": class_item},
                        "type": "wikibase-entityid",
                    },
                },
                "type": "statement",
                "rank": "normal",
            }]
        }
    }
    r = api_call(op, api, {
        "action": "wbeditentity", "id": kept_qid, "data": json.dumps(claim),
        "token": token, "format": "json", "summary": "Orphan E2E fixture",
    }, post=True)
    if "entity" not in r:
        raise FlowError(f"could not add a statement to {kept_qid}: {r}")
    _delete_api_page(op, api, kept_page, token, "Orphan E2E fixture")
    time.sleep(1)
    r = api_call(op, api, {"action": "wbgetentities", "ids": kept_qid, "format": "json"})
    if "missing" in r.get("entities", {}).get(kept_qid, {}):
        raise FlowError(f"orphan cleanup deleted {kept_qid} although it had a statement")
    print(f"[ok] orphan cleanup: {deleted_qid} deleted with its page; {kept_qid} kept (statement)")
    return kept_qid


def flow_collision_browser(op, base: str, api: str, class_item: str,
                           instance_of: str) -> str:
    """The exact-label collision warning + reuse (the AddCollective Q2655
    report): a Main-page item with the same label (and a stale sitelink) is
    detected, the warning page renders the three options, and reuse applies
    the class + moves the sitelink to the new Collective: page. Returns the
    reused item id (the caller tracks it)."""
    token = _api_csrf(op, api)
    ts = int(time.time())
    label = f"Page-flow E2E collision reuse {ts}"
    main_page = label
    _create_main_page(op, api, main_page, f"Collision fixture {ts}", token)
    old_qid = _resolve_item(op, api, label)
    _wait_label_searchable(op, api, label, old_qid)
    if main_page not in CREATED_CLASSIC_PAGES:
        CREATED_CLASSIC_PAGES.append(main_page)

    url, body = page_get(op, base, "/wiki/Special:AddCollective/manual")
    url, body = page_post(op, url, {
        "wplabel": label,
        "wpclass": class_item,
        "wpEditToken": edit_token(body),
        "wpSubmit": "1",
    })
    if "Possible duplicate item" not in body:
        raise FlowError(
            f"collision warning did not render for {label!r}: {url} {find_error(body)}"
        )
    for option in ("Reuse the existing item", "Delete the existing item", "Create a duplicate item"):
        if option not in body:
            raise FlowError(f"collision warning is missing the {option!r} option: {find_error(body)}")

    # Reuse: apply the class, move the sitelink, create the Collective: page.
    url2, body2 = page_post(op, url, {
        "wpEditToken": edit_token(body),
        "collisionAction": "reuse",
    })
    claims, _ = entity_claims(op, api, old_qid)
    if first_value(claims, instance_of) != class_item:
        raise FlowError(
            f"collision reuse did not apply the class to {old_qid} "
            f"(got {first_value(claims, instance_of)!r})"
        )
    sitelinks = api_call(op, api, {
        "action": "wbgetentities", "ids": old_qid, "props": "sitelinks", "format": "json",
    }).get("entities", {}).get(old_qid, {}).get("sitelinks", {})
    expected_page = f"Collective:{label}"
    if sitelinks.get("wikibase", {}).get("title") != expected_page:
        raise FlowError(
            f"collision reuse did not move the sitelink to {expected_page!r}: {sitelinks}"
        )
    if expected_page not in CREATED_CLASSIC_PAGES:
        CREATED_CLASSIC_PAGES.append(expected_page)
    print(f"[ok] collision warning + reuse -> {old_qid} now links {expected_page}")
    return old_qid


def flow_collision_api(op, api: str, class_item: str) -> tuple[str, str]:
    """The API collision result + collisionAction=duplicate: the create is
    refused with { collision: 1, collisionOf }, and the second call creates
    the suffixed duplicate item. Returns (old qid, new qid)."""
    token = _api_csrf(op, api)
    ts = int(time.time())
    label = f"Page-flow E2E collision api {ts}"
    main_page = label
    _create_main_page(op, api, main_page, f"Collision API fixture {ts}", token)
    old_qid = _resolve_item(op, api, label)
    _wait_label_searchable(op, api, label, old_qid)
    if main_page not in CREATED_CLASSIC_PAGES:
        CREATED_CLASSIC_PAGES.append(main_page)

    r = api_call(op, api, {
        "action": "addsemanticentity", "kind": "collective", "label": label,
        "collectiveClass": class_item, "token": token, "format": "json",
    }, post=True)
    semantic = r.get("semantic", {})
    if semantic.get("collision") != "1" or semantic.get("collisionOf") != old_qid:
        raise FlowError(f"API collision result missing/wrong: {r}")

    r2 = api_call(op, api, {
        "action": "addsemanticentity", "kind": "collective", "label": label,
        "collectiveClass": class_item, "collisionAction": "duplicate",
        "token": token, "format": "json",
    }, post=True)
    new_qid = r2.get("semantic", {}).get("entityId")
    if not new_qid or new_qid == old_qid:
        raise FlowError(f"API collisionAction=duplicate did not create a new item: {r2}")
    _, new_label = entity_claims(op, api, new_qid)
    if new_label != f"{label} (2)":
        raise FlowError(f"API duplicate label is {new_label!r}, expected {label + ' (2)'!r}")
    page = r2.get("semantic", {}).get("pageTitle")
    if page and page not in CREATED_CLASSIC_PAGES:
        CREATED_CLASSIC_PAGES.append(page)
    print(f"[ok] API collision: {old_qid} collides; duplicate action -> {new_qid} ({new_label})")
    return old_qid, new_qid


def flow_quotation_source_author(op, api: str, source_qid: str,
                                 author_qid: str, quotation_class: str,
                                 content_prop: str, attributed_to_prop: str,
                                 source_prop: str) -> str:
    """AddQuotation source-only attribution: a single-author source supplies
    the blank author; both author and source blank is an error. Returns the
    created quotation qid."""
    token = _api_csrf(op, api)
    ts = int(time.time())
    label = f"Page-flow E2E quotation source only {ts}"
    r = api_call(op, api, {
        "action": "addspecialcontent", "kind": "quotation", "label": label,
        "content": f"Inherited attribution {ts}", "source": source_qid,
        "language": "en", "token": token, "format": "json",
    }, post=True)
    if not r.get("content", {}).get("created"):
        raise FlowError(f"source-only quotation create failed: {r}")
    qid = r["content"]["entityId"]
    claims, _ = entity_claims(op, api, qid)
    if first_value(claims, attributed_to_prop) != author_qid:
        raise FlowError(
            f"source-only quotation {qid} did not inherit {author_qid} "
            f"(got {first_value(claims, attributed_to_prop)!r})"
        )
    if first_value(claims, source_prop) != source_qid:
        raise FlowError(f"source-only quotation {qid} lost its source")

    blank = api_call(op, api, {
        "action": "addspecialcontent", "kind": "quotation",
        "label": f"{label} blank {ts}", "content": "No attribution",
        "language": "en", "token": token, "format": "json",
    }, post=True)
    if "error" not in blank:
        raise FlowError(f"quotation without author or source was accepted: {blank}")
    print(f"[ok] quotation source-only -> {qid}: inherited {author_qid}; both blank rejected")
    return qid


def flow_duplicate_url_entry(op, base: str, api: str, website_class: str,
                             instance_of: str, url_prop: str) -> str:
    """The URL-entry duplication guard (website/webpage/YouTube URL flows):
    entering a URL an existing item already carries warns on the URL-entry
    page — [Yes] → the existing item; the acknowledge checkbox fetches
    anyway (the flow proceeds to the manual form).

    Uses the SEED dogfood website ("Example Domain") as the duplicate: it is
    an E2E fixture AND its URL statement is in WDQS from the updater's
    initial catch-up (the guard reads WDQS, which is eventually consistent —
    a fresh item created mid-E2E would lag). Returns the website qid."""
    site_qid = resolve_label(op, api, "Example Domain", "item")
    if site_qid is None:
        raise FlowError("seed dogfood website 'Example Domain' not resolvable")
    claims, _ = entity_claims(op, api, site_qid)
    assert first_value(claims, instance_of) == website_class, \
        f"dogfood website {site_qid} instance-of mismatch ({first_value(claims, instance_of)})"
    url = str(first_value(claims, url_prop) or "")
    assert url.startswith("http"), f"dogfood website {site_qid} has no URL statement"
    print(f"[ok] URL-entry duplicate fixture: {site_qid} ({url})")

    warned = None
    last_body = ""
    for _ in range(20):
        u, body = page_get(op, base, "/wiki/Special:AddSource/website")
        u2, b2 = page_post(op, u, {
            "wpurl": url, "wpEditToken": edit_token(body), "wpSubmit": "1",
        })
        # The URL-entry warning is an inline panel on the URL page (no
        # dedicated confirm title): assert the warning line + the Yes link.
        if "We think this item may be a duplicate of" in b2 and f"/wiki/Item:{site_qid}" in b2:
            warned = (u2, b2)
            break
        last_body = b2
        time.sleep(2)
    assert warned is not None, \
        f"URL-entry duplicate guard did not warn: {last_body[:500]}"
    print(f"[ok] AddSource/website URL-entry guard: entering an existing URL warns "
          f"(→ {site_qid}), [Yes] link present")

    u3, b3 = page_post(op, warned[0], {
        "wpurl": url, "wpduplicateAcknowledge": "1",
        "wpEditToken": edit_token(warned[1]), "wpSubmit": "1",
    })
    if "/manual" not in u3:
        raise FlowError(f"acknowledged URL entry did not proceed to the manual form: "
                        f"{u3} {find_error(b3)}")
    print("[ok] acknowledged URL entry proceeds to the manual form")
    return site_qid


def flow_sitelink_tab(op, base: str, api: str, linked_page: str, linked_qid: str) -> None:
    """Sitelink tab rendering (issue follow-up): red (needs-set) on an
    unlinked content page, blue (is-set) on a sitelinked page."""
    csrf = api_call(op, api, {"action": "query", "meta": "tokens", "format": "json"})
    token = csrf["query"]["tokens"]["csrftoken"]
    test_title = f"Page-flow E2E sitelink {int(time.time())}"
    api_call(op, api, {"action": "edit", "title": test_title, "text": "temporary page",
                       "token": token, "format": "json"}, post=True)
    # The page→item hook auto-links a new Main-namespace page; delete that
    # item so the page is UNLINKED (the red-tab case — the hook leaves no
    # unlinked Main page otherwise).
    delete_linked_item(op, api, test_title)
    try:
        _, body = page_get(op, base, "/wiki/" + urllib.parse.quote(test_title.replace(" ", "_")))
        if "ca-sitelink needs-set" not in body:
            raise FlowError(f"{test_title} missing the red Sitelink tab (needs-set)")
        print(f"[ok] Sitelink tab: red (needs-set) on unlinked page {test_title}")
    finally:
        delete_page_and_item(op, api, test_title)

    _, body = page_get(op, base, "/wiki/" + urllib.parse.quote(linked_page.replace(" ", "_")))
    if "ca-sitelink is-set" not in body:
        raise FlowError(f"{linked_page} missing the blue Sitelink tab (is-set)")
    print(f"[ok] Sitelink tab: blue (is-set) on {linked_page} -> item {linked_qid}")


def flow_collective(op, base: str, api: str, name: str) -> str:
    return flow_search_select_create(op, base, api, "AddCollective", {"wpname": name})


def flow_collective_logo(op, base: str, api: str, label: str, class_item: str,
                         license_qid: str) -> str:
    """Special:AddCollective/manual with a LOCAL LOGO upload (issue
    follow-up + upload enhancements): posts a 1x1 PNG via multipart behind
    the logoInclude toggle (license required, author + license info free
    text), verifies the image + license + attribution statements. Returns
    the item id."""
    png = base64.b64decode(
        "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=="
    )
    url, body = page_get(op, base, "/wiki/Special:AddCollective/manual")
    token = edit_token(body)
    url, body = page_post_multipart(op, url, {
        "wplabel": label,
        "wpclass": class_item,
        "wplogoInclude": "1",
        "wplogoMode": "file",
        "wplogoLicense": license_qid,
        "wplogoAuthor": "E2E Collective Logo Author",
        "wplogoLicenseInfo": "E2E collective license note",
        "wpEditToken": token,
        "wpSubmit": "1",
    }, {
        # The OOUI form renders wp + field key as-is: "logoFile" -> "wplogoFile".
        "wplogoFile": ("logo.png", png, "image/png"),
    })
    return flow_final_item(op, base, api, url, body, "AddCollective/manual (logo)")


def flow_collective_logo_reuse(op, base: str, api: str, label: str, class_item: str,
                               license_qid: str, existing_file: str) -> str:
    """Special:AddCollective/manual with mode=existing — the new "reuse an
    existing file on this wiki" image option (upload-ux batch): the logo
    field points at a File: title uploaded EARLIER in the run instead of
    uploading new bytes; no new File page is created. Verifies the image
    statement references the SAME File: page (and the infobox logo param
    carries it — asserted by the caller)."""
    url, body = page_get(op, base, "/wiki/Special:AddCollective/manual")
    token = edit_token(body)
    url, body = page_post(op, url, {
        "wplabel": label,
        "wpclass": class_item,
        "wplogoInclude": "1",
        "wplogoMode": "existing",
        "wplogoExisting": existing_file,  # "File:<name>-logo.png"
        "wplogoLicense": license_qid,
        "wplogoAuthor": "E2E Collective Reuse Author",
        "wplogoLicenseInfo": "E2E reuse license note",
        "wpEditToken": token,
        "wpSubmit": "1",
    })
    return flow_final_item(op, base, api, url, body, "AddCollective/manual (logo reuse)")


def flow_item_image_renders(op, base: str, api: str, qid: str, expect: str) -> None:
    """The {{#item-image:}} parser function renders the item's image
    statement (the statement-driven infobox cell, upload-ux follow-up): a
    scratch page transcluding {{#item-image:<qid>}} must show the uploaded
    file. This is the regression the production report hit — an image
    statement present on the item but the logo not displayed on classic
    pages whose skeleton predates the logo param (the cell now reads the
    item, not a creation-time page param). Self-cleaning: the scratch page
    is deleted afterwards."""
    scratch = f"ItemImage scratch {int(time.time())}"
    csrf = api_call(op, api, {"action": "query", "meta": "tokens", "format": "json"})
    token = csrf["query"]["tokens"]["csrftoken"]
    r = api_call(op, api, {
        "action": "edit", "title": scratch, "text": f"{{{{#item-image:{qid}}}}}",
        "token": token, "summary": "page-flow E2E scratch ({{#item-image:}})",
        "format": "json",
    }, post=True)
    if r.get("edit", {}).get("result") != "Success":
        raise FlowError(f"{{{{#item-image:}}}} scratch page creation failed: {r!r}")
    try:
        _, rendered = page_get(op, base, "/wiki/" + urllib.parse.quote(scratch.replace(" ", "_")))
        if "<span class=\"error\"" in rendered or "errorbox" in rendered:
            raise FlowError(f"{{{{#item-image:{qid}}}}} scratch page rendered parser errors")
        if expect not in rendered or "mw-broken-media" in rendered:
            # Diagnose: show the parser-output region + any markers that hint
            # at what happened (a Template:Item-image redlink = the magic word
            # did not resolve; the file title = the cell rendered but the
            # assertion string mismatched; an error box = a thrown exception;
            # mw-broken-media = the cell rendered a broken file link, e.g.
            # the doubled 'File:File:' prefix).
            region = rendered
            m = rendered.find("mw-parser-output")
            if m != -1:
                region = rendered[m:m + 1200]
            markers = []
            for marker in re.finditer(r"(Item-image|item-image|error|logo|portrait|File:|Q\d+|mw-broken-media)", region):
                s = max(0, marker.start() - 60)
                markers.append(region[s:marker.end() + 100].replace("\n", " "))
            raise FlowError(
                f"{{{{#item-image:{qid}}}}} did not render a working file link "
                f"(expect {expect!r}, broken-media {'YES' if 'mw-broken-media' in rendered else 'no'}); "
                f"parser-output region: {region[:1200]!r}"
                f"{' | markers: ' + ' || '.join(markers[:5]) if markers else ''}")
    finally:
        delete_page_and_item(op, api, scratch)


def flow_osm_place_renders(op, base: str, api: str, qid: str, osm_id: str, label: str) -> None:
    """The {{#osm-place:birth}} parser function renders a Person page's OSM
    place row as a human-readable LABEL linked to openstreetmap.org (the
    osm-places follow-up — not the raw relation/… id): a scratch page
    transcluding {{#osm-place:birth|<qid>}} must show the stored display
    label as the link text pointing at https://www.openstreetmap.org/<osm id>.
    Self-cleaning: the scratch page is deleted afterwards."""
    scratch = f"OsmPlace scratch {int(time.time())}"
    csrf = api_call(op, api, {"action": "query", "meta": "tokens", "format": "json"})
    token = csrf["query"]["tokens"]["csrftoken"]
    r = api_call(op, api, {
        "action": "edit", "title": scratch, "text": f"{{{{#osm-place:birth|{qid}}}}}",
        "token": token, "summary": "page-flow E2E scratch ({{#osm-place:}})",
        "format": "json",
    }, post=True)
    if r.get("edit", {}).get("result") != "Success":
        raise FlowError(f"{{{{#osm-place:}}}} scratch page creation failed: {r!r}")
    try:
        _, rendered = page_get(op, base, "/wiki/" + urllib.parse.quote(scratch.replace(" ", "_")))
        if "<span class=\"error\"" in rendered or "errorbox" in rendered:
            raise FlowError(f"{{{{#osm-place:birth|{qid}}}}} scratch page rendered parser errors")
        if "openstreetmap.org/" + osm_id not in rendered:
            raise FlowError(
                f"{{{{#osm-place:birth|{qid}}}}} did not link to the OSM id "
                f"(expect https://www.openstreetmap.org/{osm_id}): {find_error(rendered)}")
        # The stored label must be the LINK TEXT — the human-readable name,
        # not the raw relation/… id.
        if label not in rendered:
            raise FlowError(
                f"{{{{#osm-place:birth|{qid}}}}} link text is not the stored label "
                f"{label!r}: {find_error(rendered)}")
    finally:
        delete_page_and_item(op, api, scratch)
    print(f"[ok] {{{{#osm-place:birth|{qid}}}}}: renders {label!r} linked to OSM {osm_id}")


def flow_math(op, base: str, api: str, label: str, latex: str, describes_qid: str,
              note: str = "", wikitext: bool = False) -> str:
    """Special:AddMath with the 'describes' subject field (issue follow-up)."""
    url, body = page_get(op, base, "/wiki/Special:AddMath")
    token = edit_token(body)
    payload = {
        "wplabel": label,
        "wppayload": latex,
        "wpdescribes": describes_qid,
        "wpEditToken": token,
        "wpSubmit": "1",
    }
    if note:
        payload["wpnote"] = note
    if wikitext:
        payload["wpcontentIsWikitext"] = "wikitext"
    url, body = page_post(op, url, payload)
    m = re.search(r"/wiki/Item:(Q\d+)$", url)
    if not m:
        raise FlowError(f"Special:AddMath did not redirect to an item: {url} {find_error(body)}")
    return m.group(1)


def flow_update_math_clear_note(op, base: str, api: str, qid: str, note_prop: str) -> str:
    """Special:UpdateMath/<qid>: blanking the Note removes its statement
    (the page-open snapshot is posted exactly as rendered)."""
    url, body = page_get(op, base, f"/wiki/Special:UpdateMath/{qid}")
    if not textarea_value(body, "wpnote"):
        raise FlowError(f"UpdateMath/{qid} did not prefill the note")
    snapshot = html.unescape(input_value(body, "wpupdateSnapshot"))
    if not snapshot:
        raise FlowError(f"UpdateMath/{qid} missing the updateSnapshot hidden field")
    url, body = page_post(op, url, {
        "wplabel": input_value(body, "wplabel"),
        "wppayload": textarea_value(body, "wppayload"),
        "wpnote": "",
        "wpupdateSnapshot": snapshot,
        "wpEditToken": edit_token(body), "wpSubmit": "1",
    })
    if qid not in url:
        raise FlowError(f"UpdateMath/{qid} clear did not redirect: {url} {find_error(body)}")
    claims, _ = entity_claims(op, api, qid)
    if first_value(claims, note_prop) is not None:
        raise FlowError(f"UpdateMath/{qid} blanked note kept the statement (clear failed)")
    return url


def flow_quotation(op, base: str, api: str, label: str, payload: str, person_qid: str) -> str:
    url, body = page_get(op, base, "/wiki/Special:AddQuotation")
    token = edit_token(body)
    url, body = page_post(op, url, {
        "wplabel": label,
        "wppayload": payload,
        "wplanguage": "en",
        # NOTE: HTMLForm request names keep the field key's casing — the
        # provenance field is "attributedTo" -> "wpattributedTo".
        "wpattributedTo": person_qid,
        "wpEditToken": token,
        "wpSubmit": "1",
    })
    # Success must redirect to the created item (issue follow-up). With a
    # unique label per run the redirect is deterministic; fall back to
    # label resolution only if create-or-skip reused a stale item.
    m = re.search(r"/wiki/Item:(Q\d+)$", url)
    if m:
        return m.group(1)
    return wait_until(
        lambda: resolve_label(op, api, label, "item"),
        60.0, f"the Special:AddQuotation item {label!r} "
              f"(no Item: redirect; last response: {find_error(body)})")


def flow_quotation_translation(op, base: str, api: str, person_qid: str) -> str:
    """Special:AddQuotation "Add translation" (the cloner field): the form
    renders the create control, a submitted {language, text} row lands as a
    monolingual `translation` claim, and Special:UpdateQuotation prefills it.
    Returns the created qid (the caller tracks + deletes it)."""
    translation_prop = resolve_label(op, api, "translation", "property")
    if not translation_prop:
        raise FlowError("the 'translation' property is missing (re-seed required)")
    ts = int(time.time())
    label = f"Page-flow E2E translation quotation {ts}"
    fr_text = f"Traduction E2E {ts}"
    url, body = page_get(op, base, "/wiki/Special:AddQuotation")
    if "mw-htmlform-cloner" not in body:
        raise FlowError(
            "Special:AddQuotation does not render the Add translation control: " + find_error(body))
    token = edit_token(body)
    # The cloner submits array-named fields: wptranslations[i][language|content].
    url, body = page_post(op, url, {
        "wplabel": label,
        "wppayload": "Original E2E text.",
        "wplanguage": "en",
        "wpattributedTo": person_qid,
        "wptranslations[0][language]": "fr",
        "wptranslations[0][content]": fr_text,
        "wpEditToken": token,
        "wpSubmit": "1",
    })
    m = re.search(r"/wiki/Item:(Q\d+)$", url)
    if not m:
        raise FlowError(
            f"Special:AddQuotation (translation) did not create an item: {url} {find_error(body)}")
    qid = m.group(1)

    claims, _ = entity_claims(op, api, qid)
    values = claim_values(claims, translation_prop)
    if not any(
        isinstance(v, dict) and v.get("language") == "fr" and v.get("text") == fr_text
        for v in values
    ):
        raise FlowError(f"{qid}: the fr translation claim is missing/mismatched: {values!r}")

    _, edit_body = page_get(op, base, f"/wiki/Special:UpdateQuotation/{qid}")
    if fr_text not in edit_body:
        raise FlowError(f"Special:UpdateQuotation/{qid} did not prefill the translation text")
    print(f"[ok] AddQuotation translation -> {qid}: fr translation claim + edit prefill")
    return qid


def flow_print_module(op, base: str, api: str) -> None:
    """Printable-version server-side wiring: an existing User: subpage loads
    the print module and carries wbPrintTitle = the leaf (the namespace AND
    the subpage parent are stripped by Title::getSubpageText). Self-cleaning
    (the client-side flow — popup, cover page, authors — is exercised by
    tests/e2e/run_wiki_ux_e2e.mjs)."""
    csrf = api_call(op, api, {"action": "query", "meta": "tokens", "format": "json"})
    token = csrf["query"]["tokens"]["csrftoken"]
    leaf = f"Print E2E {int(time.time())}"
    title = f"User:PrintE2E/{leaf}"
    api_call(op, api, {"action": "edit", "title": title, "text": "print wiring fixture",
                       "token": token, "format": "json"}, post=True)
    try:
        _, body = page_get(op, base, "/wiki/" + urllib.parse.quote(title.replace(" ", "_")))
        if "ext.libreScienceTools.print" not in body:
            raise FlowError(f"{title} does not load ext.libreScienceTools.print")
        if f'"wbPrintTitle":"{leaf}"' not in body:
            raise FlowError(f"{title} does not carry wbPrintTitle={leaf!r} "
                            f"(namespace/subpage strip regression)")
        if "ext.libreScienceTools.userpagetitle" not in body:
            raise FlowError(f"{title} does not load ext.libreScienceTools.userpagetitle")
        if f'"title":"{leaf}"' not in body or '"user":"PrintE2E"' not in body:
            raise FlowError(f"{title} does not carry the wbUserPageTitle config")
        if "by @PrintE2E" not in body:
            raise FlowError(f"{title} H1 does not render '<title> by @PrintE2E'")
        print(f"[ok] print module wired: {title} -> wbPrintTitle={leaf!r}")
        print(f"[ok] user subpage title wired: {title} -> '<title> by @PrintE2E'")
    finally:
        api_call(op, api, {"action": "delete", "title": title, "token": token,
                           "reason": "page-flow E2E cleanup (run_pages_e2e.py)",
                           "format": "json"}, post=True)


def flow_namespace_title(op, base: str, api: str) -> None:
    """Content-page display title: `Source:<page>` renders "<page> in Source"
    instead of the default "<namespace>:<page>". Self-cleaning."""
    csrf = api_call(op, api, {"action": "query", "meta": "tokens", "format": "json"})
    token = csrf["query"]["tokens"]["csrftoken"]
    leaf = f"Namespace title E2E {int(time.time())}"
    title = f"Source:{leaf}"
    api_call(op, api, {"action": "edit", "title": title, "text": "namespace title fixture",
                       "token": token, "format": "json"}, post=True)
    try:
        _, body = page_get(op, base, "/wiki/" + urllib.parse.quote(title.replace(" ", "_")))
        if f"{leaf} in Source" not in body:
            raise FlowError(
                f"{title} H1 does not render '{leaf} in Source' "
                f"(namespace display-title regression)")
        if 'class="wb-namespace-in"' not in body or 'class="wb-namespace-name"' not in body:
            raise FlowError(
                f"{title} H1 does not split the connector and the namespace "
                f"name into their index-link spans")
        if '"wbNamespacePageTitle"' not in body or '"url"' not in body:
            raise FlowError(
                f"{title} does not carry the wbNamespacePageTitle index URL")
        print(f"[ok] namespace display title: {title} -> '{leaf} in Source' "
              f"(muted 'in' + index link wiring)")
        _, index_body = page_get(
            op, base,
            "/wiki/Special:EntityIndex/Source?from=" + urllib.parse.quote(leaf))
        if "mw-allpages-chunk" not in index_body or leaf not in index_body:
            raise FlowError(
                f"Special:EntityIndex/Source does not list {title}")
        print(f"[ok] namespace index lists {title}")
    finally:
        api_call(op, api, {"action": "delete", "title": title, "token": token,
                           "reason": "page-flow E2E cleanup (run_pages_e2e.py)",
                           "format": "json"}, post=True)


def flow_archive_print(op, base: str, api: str) -> None:
    """Source:<work>/archivedText: the disclaimer banner markup and the
    archive print cover config (source title + class, no contributor line).
    Self-cleaning; the client-side cover itself is covered by the browser
    UX suite."""
    csrf = api_call(op, api, {"action": "query", "meta": "tokens", "format": "json"})
    token = csrf["query"]["tokens"]["csrftoken"]
    leaf = f"Print E2E archive {int(time.time())} (Webpage)"
    title = f"Source:{leaf}/archivedText"
    api_call(op, api, {"action": "edit", "title": title, "text": "archive fixture body",
                       "token": token, "format": "json"}, post=True)
    try:
        _, body = page_get(op, base, "/wiki/" + urllib.parse.quote(title.replace(" ", "_")))
        if "wb-sourcearchive-banner" not in body:
            raise FlowError(f"{title} does not render the archive banner")
        if not re.search(r'<br\s*/?>\s*<a[^>]*class="wb-sourcearchive-dismiss"', body):
            raise FlowError(f"{title} dismiss control is not <br><a>")
        if '"wbPrintArchive"' not in body:
            raise FlowError(f"{title} does not carry the wbPrintArchive config")
        if f'"title":"{leaf[:-len(" (Webpage)")]}"' not in body:
            raise FlowError(f"{title} archive cover title is not the bare source title")
        if '"class":"Webpage"' not in body:
            raise FlowError(f"{title} archive cover class is not Webpage")
        if f'"filename":"{leaf}"' not in body:
            raise FlowError(f"{title} archive print filename is not the source title")
        if f'"wbPrintTitle":"{leaf}"' not in body:
            raise FlowError(f"{title} wbPrintTitle is not the source title "
                            f"(must not be 'archivedText')")
        print(f"[ok] archive banner + print cover config: {title} -> {leaf}")
    finally:
        api_call(op, api, {"action": "delete", "title": title, "token": token,
                           "reason": "page-flow E2E cleanup (run_pages_e2e.py)",
                           "format": "json"}, post=True)


def csrf_token(op, api: str) -> str:
    csrf = api_call(op, api, {"action": "query", "meta": "tokens", "format": "json"})
    return csrf["query"]["tokens"]["csrftoken"]


def delete_titles(op, api: str, entries: list[tuple[str, str]], token: str,
                  reason: str, label: str, workers: int = 4) -> list[str]:
    """Delete wiki titles in parallel with one shared CSRF token.

    `entries` is a list of (key_for_message, title). Returns one failure
    message per object; independent titles are deleted concurrently (the
    cleanup tail had been one token + one delete per object serially)."""
    def delete_one(entry: tuple[str, str]) -> str | None:
        key, title = entry
        try:
            api_call(op, api, {"action": "delete", "title": title, "token": token,
                               "reason": reason, "format": "json"}, post=True)
            return None
        except Exception as exc:  # noqa: BLE001 — reported by the caller
            return f"{label} {key}: {exc}"

    with ThreadPoolExecutor(max_workers=workers) as pool:
        return [failure for failure in pool.map(delete_one, entries) if failure]


def delete_item(op, api: str, qid: str, token: str | None = None) -> None:
    token = token or csrf_token(op, api)
    api_call(op, api, {"action": "delete", "title": f"Item:{qid}", "token": token,
                       "reason": "page-flow E2E cleanup (run_pages_e2e.py)", "format": "json"}, post=True)


def delete_linked_item(op, api: str, title: str, token: str | None = None) -> None:
    """Unlinks a Main-namespace scratch page from the item the page→item hook
    auto-created for it, then deletes that item (best-effort).

    The unlink uses wbsetsitelink with an EMPTY linktitle (synchronous
    removal); the item delete alone only enqueues an async PurgeEntityData
    job, so the page would stay "linked" until the cron runs."""
    token = token or csrf_token(op, api)
    r = api_call(op, api, {"action": "wbgetentities", "sites": "wikibase",
                           "titles": title, "props": "sitelinks", "format": "json"})
    for eid in r.get("entities", {}):
        if eid.startswith("Q"):
            api_call(op, api, {"action": "wbsetsitelink", "id": eid,
                               "linksite": "wikibase", "linktitle": "",
                               "token": token,
                               "summary": "page-flow E2E cleanup (page→item unlink)",
                               "format": "json"}, post=True)
            api_call(op, api, {"action": "delete", "title": f"Item:{eid}", "token": token,
                               "reason": "page-flow E2E cleanup (page→item unlink)",
                               "format": "json"}, post=True)


def delete_page_and_item(op, api: str, title: str, token: str | None = None) -> None:
    """Self-cleaning scratch-page removal: deletes the item the page→item hook
    auto-created for `title` (if any) AND the page — best-effort."""
    token = token or csrf_token(op, api)
    try:
        delete_linked_item(op, api, title, token)
    except Exception as exc:  # noqa: BLE001
        print(f"  ! cleanup failed for the page item of {title}: {exc}")
    try:
        api_call(op, api, {"action": "delete", "title": title, "token": token,
                           "reason": "page-flow E2E cleanup (run_pages_e2e.py)",
                           "format": "json"}, post=True)
    except Exception as exc:  # noqa: BLE001
        print(f"  ! cleanup failed for {title}: {exc}")


def flow_animation_api(op, api: str) -> None:
    """action=addanimation: create an Animation: page + its sitelinked item,
    then update the facts, check the item label and the raw provenance
    comment, and clean both up."""
    csrf = api_call(op, api, {"action": "query", "meta": "tokens", "format": "json"})
    token = csrf["query"]["tokens"]["csrftoken"]
    page = f"Animation:Tests/Api E2E {int(time.time())}"
    document = (
        "<!DOCTYPE html><html><head><meta charset=\"utf-8\">"
        "<title>API E2E animation</title>"
        "<meta name=\"description\" content=\"An API-only animation probe.\">"
        "</head><body><p>api probe</p></body></html>"
    )
    created = api_call(op, api, {
        "action": "addanimation", "page": page, "content": document,
        "author": "E2E Author", "token": token, "format": "json",
    }, post=True)
    if "error" in created:
        raise FlowError(f"addanimation create failed: {created['error']}")
    content = created["content"]
    entity_id = content.get("entityId")
    if not entity_id:
        raise FlowError(f"addanimation did not create an item: {content}")
    if content.get("missingAuthorship") not in ("1", True):
        raise FlowError("addanimation should report missingAuthorship (no licence yet)")
    try:
        entity = api_call(op, api, {
            "action": "wbgetentities", "ids": entity_id,
            "props": "labels|sitelinks", "format": "json", "formatversion": "2",
        })["entities"][entity_id]
        label = entity.get("labels", {}).get("en", {}).get("value", "")
        if not label.endswith("(Animation)"):
            raise FlowError(f"animation item label {label!r} lacks the (Animation) suffix")
        link = entity.get("sitelinks", {}).get("wikibase", {}).get("title", "")
        if link != page:
            raise FlowError(f"animation item sitelink {link!r} != {page!r}")

        license_qid = resolve_label(op, api, "CC BY-NC-SA 4.0", "item")
        if not license_qid:
            raise FlowError("vocabulary label not found: CC BY-NC-SA 4.0")
        updated = api_call(op, api, {
            "action": "addanimation", "update": "1", "page": page,
            "license": license_qid, "author": "E2E Author",
            "token": token, "format": "json",
        }, post=True)
        if "error" in updated:
            raise FlowError(f"addanimation update failed: {updated['error']}")
        if updated["content"].get("missingAuthorship") in ("1", True):
            raise FlowError("addanimation still reports missingAuthorship after author+licence")

        raw_url = f"{api.rsplit('/api.php', 1)[0]}/wiki/{urllib.parse.quote(page.replace(' ', '_'))}?action=raw"
        status, body = fetch_response(op, raw_url)
        if status != 200:
            raise FlowError(f"animation action=raw responded {status}")
        if body.find("<!--") < body.find("<!DOCTYPE"):
            raise FlowError("the animation provenance comment was not inserted after the doctype")
        for expected in ("Animation: Api E2E", "Page: "):
            if expected not in body:
                raise FlowError(f"animation action=raw lacks {expected!r}")
        print(f"[ok] action=addanimation -> {entity_id}: item + facts + raw provenance comment")
    finally:
        delete_page_and_item(op, api, page)


def scratch_local_title(title: str) -> str:
    """The title without a namespace prefix (E2E names are namespace-local)."""
    return title.split(":", 1)[-1] if ":" in title else title


def is_scratch_title(title: str) -> bool:
    local = scratch_local_title(title)
    return any(local.startswith(prefix) for prefix in SCRATCH_PREFIXES)


def scratch_epoch(title: str) -> int | None:
    """The trailing unix timestamp embedded in a scratch title, if any."""
    matches = SCRATCH_TS_RE.findall(title)
    return int(matches[-1]) if matches else None


def is_stale_scratch(title: str, cutoff: float) -> bool:
    epoch = scratch_epoch(title)
    return epoch is not None and epoch < cutoff


def list_content_titles(op, api: str) -> list[str]:
    titles: list[str] = []
    for namespace in CONTENT_NAMESPACES:
        cont = None
        while True:
            params = {"action": "query", "list": "allpages",
                      "apnamespace": namespace, "aplimit": 500, "format": "json"}
            if cont:
                params["apcontinue"] = cont
            data = api_call(op, api, params)
            titles += [page["title"] for page in data.get("query", {}).get("allpages", [])]
            cont = data.get("continue", {}).get("apcontinue")
            if not cont:
                break
        time.sleep(0.2)
    return titles


def list_items(op, api: str) -> dict[str, tuple[str, bool]]:
    """qid -> (english label, has a sitelink)."""
    ids: list[str] = []
    cont = None
    while True:
        params = {"action": "query", "list": "allpages",
                  "apnamespace": 120, "aplimit": 500, "format": "json"}
        if cont:
            params["apcontinue"] = cont
        data = api_call(op, api, params)
        ids += [page["title"].split(":", 1)[-1]
                for page in data.get("query", {}).get("allpages", [])]
        cont = data.get("continue", {}).get("apcontinue")
        if not cont:
            break
    items: dict[str, tuple[str, bool]] = {}
    for start in range(0, len(ids), 50):
        data = api_call(op, api, {
            "action": "wbgetentities", "ids": "|".join(ids[start:start + 50]),
            "props": "labels|sitelinks", "languages": "en", "format": "json",
        })
        for qid, entity in data.get("entities", {}).items():
            label = (entity.get("labels", {}).get("en", {}) or {}).get("value", "")
            items[qid] = (label, bool(entity.get("sitelinks")))
        time.sleep(0.2)
    return items


def sweep_scratch(op, api: str, age_hours: float, dry_run: bool) -> tuple[int, int]:
    """Delete E2E scratch pages/items older than `age_hours`.

    Runs before the suite so an interrupted previous run (or a pre-cleanup
    historical leak) is healed. Only names with a parsable unix timestamp are
    touched; auxiliary items (no sitelink) are matched by label.
    """
    cutoff = time.time() - age_hours * 3600
    titles = list_content_titles(op, api)
    stale_pages = [title for title in titles
                   if is_scratch_title(title) and is_stale_scratch(title, cutoff)]
    items = list_items(op, api)
    stale_items = [qid for qid, (label, linked) in items.items()
                   if not linked and is_scratch_title(label)
                   and is_stale_scratch(label, cutoff)]

    print(f"[sweep] {len(stale_pages)} stale page(s), {len(stale_items)} stale "
          f"auxiliary item(s) older than {age_hours:g}h")
    for title in stale_pages[:20]:
        print(f"  - page {title}")
    if len(stale_pages) > 20:
        print(f"  … {len(stale_pages) - 20} more page(s)")
    for qid in stale_items[:20]:
        print(f"  - item {qid} ({items[qid][0]})")
    if len(stale_items) > 20:
        print(f"  … {len(stale_items) - 20} more item(s)")

    if dry_run:
        print("[sweep] dry-run: nothing deleted")
        return len(stale_pages), len(stale_items)

    try:
        token = csrf_token(op, api)
    except Exception as exc:  # noqa: BLE001 — reported, nothing can be deleted
        print(f"  ! sweep could not fetch a CSRF token: {exc}")
        return len(stale_pages), len(stale_items)
    for title in stale_pages:
        try:
            delete_linked_item(op, api, title, token)
        except Exception as exc:  # noqa: BLE001 — reported, page delete still runs
            print(f"  ! sweep item cleanup failed for {title}: {exc}")
        try:
            api_call(op, api, {"action": "delete", "title": title, "token": token,
                               "reason": "page-flow E2E sweep (run_pages_e2e.py)",
                               "format": "json"}, post=True)
        except Exception as exc:  # noqa: BLE001 — reported
            print(f"  ! sweep page cleanup failed for {title}: {exc}")
    for qid in stale_items:
        try:
            delete_item(op, api, qid, token)
        except Exception as exc:  # noqa: BLE001 — best-effort, reported
            print(f"  ! sweep failed for {qid}: {exc}")
    print(f"[sweep] deleted {len(stale_pages)} page(s) + {len(stale_items)} item(s)")
    return len(stale_pages), len(stale_items)


def flow_content_label_defaults(op, base: str) -> None:
    """The v1 content pages prefill the label field with the parenthetical
    class disambiguation (the AddSource label convention): "(quotation)",
    "(code snippet)", "(math snippet)" — the user types the content text in
    front of it."""
    for page, expected in (
        ("AddQuotation", "(quotation)"),
        ("AddCodeSnippet", "(code snippet)"),
        ("AddMath", "(math snippet)"),
    ):
        url, body = page_get(op, base, f"/wiki/Special:{page}")
        label = input_value(body, "wplabel")
        if label != expected:
            raise FlowError(f"Special:{page} label default != {expected!r} (got {label!r})")
        print(f"[ok] Special:{page} label default {expected!r}")


def flow_attributed_to_scope(op, base: str, api: str) -> None:
    """The AddQuotation "Attributed to" combobox is scoped to the instance's
    agent classes (person + organization/group/collective kinds), so source
    items are never suggested (the Q2413 "document" report). Typed Q-ids still
    work — only the typeahead is filtered."""
    _, body = page_get(op, base, "/wiki/Special:AddQuotation")
    m = re.search(r"id='mw-input-wpattributedTo'[^>]*data-ooui='([^']*)'", body, re.S)
    if not m:
        m = re.search(r'id="mw-input-wpattributedTo"[^>]*data-ooui="([^"]*)"', body, re.S)
    if not m:
        raise FlowError("AddQuotation: the attributedTo OOUI widget was not found")
    raw = m.group(1).replace("&quot;", '"').replace("&#39;", "'")
    scopes = re.findall(r'"wbClasses":"([^"]*)"', raw)
    if not scopes:
        raise FlowError("AddQuotation: attributedTo has no wbClasses scope")
    ids = [item for item in scopes[0].split("|") if item]
    person_class = resolve_label(op, api, "person", "item")
    organization_class = resolve_label(op, api, "organization", "item")
    book_class = resolve_label(op, api, "book", "item")
    if person_class not in ids:
        raise FlowError(f"AddQuotation: attributedTo scope {ids} lacks the person class {person_class}")
    if organization_class not in ids:
        raise FlowError(
            f"AddQuotation: attributedTo scope {ids} lacks the organization class {organization_class}")
    if book_class in ids:
        raise FlowError(f"AddQuotation: attributedTo scope {ids} includes the book class {book_class}")
    print(f"[ok] AddQuotation attributed-to scope: agent classes only ({len(ids)} ids)")


def flow_addmath_preview_wiring(op, base: str) -> None:
    """Special:AddMath renders the shared content-form live-preview box and
    loads the contentformpreview module (delimiter auto-strip + the
    renderer's error message). The client-side rendering itself is covered by
    tests/e2e/run_addmath_ux_e2e.mjs (Playwright, manual/production)."""
    url, body = page_get(op, base, "/wiki/Special:AddMath")
    for needle in ("wb-form-preview-box", "wb-form-preview-content"):
        if needle not in body:
            raise FlowError(f"Special:AddMath does not render {needle}: " + find_error(body))
    if "ext.libreScienceTools.contentformpreview" not in body:
        raise FlowError("Special:AddMath does not load the contentformpreview module: " + find_error(body))
    print("[ok] Special:AddMath renders the preview box + contentformpreview module")


def flow_add_more(op, base: str, api: str, person_qid: str, source_url: str) -> tuple[str, str]:
    """"Add more" on the content pages (the second submit button): the
    submit CREATES the item and reopens the page with every provenance input
    carried over EXCEPT the label (reset to the default prefill) and the
    payload (empty). Submits twice — the first with wpaddmore, the second
    normally — and returns (first_qid, second_qid); both must carry the same
    provenance."""
    ts = int(time.time())
    label_a = f"Page-flow E2E addmore A {ts}"
    label_b = f"Page-flow E2E addmore B {ts}"
    payload_a = "First add-more quotation."
    url, body = page_get(op, base, "/wiki/Special:AddQuotation")
    token = edit_token(body)
    url, body = page_post(op, url, {
        "wplabel": label_a,
        "wppayload": payload_a,
        "wplanguage": "en",
        "wpattributedTo": person_qid,
        "wpsourceUrl": source_url,
        "wpEditToken": token,
        # HTMLForm keeps the field key's casing: 'addMore' -> 'wpaddMore'.
        "wpaddMore": "Add more",
    })
    # Must REOPEN the form (carry-over), NOT redirect to the created item.
    if "/wiki/Item:" in url:
        raise FlowError(f"Add-more unexpectedly redirected to an item: {url}")
    u = urllib.parse.urlparse(url)
    q = urllib.parse.parse_qs(u.query)
    if q.get("addmore") != ["1"]:
        raise FlowError(f"Add-more did not reopen with addmore=1: {url} {find_error(body)}")
    if q.get("attributedTo") != [person_qid]:
        raise FlowError(f"Add-more did not carry attributedTo: {url}")
    if q.get("sourceUrl") != [source_url]:
        raise FlowError(f"Add-more did not carry sourceUrl: {url}")
    if "label" in q or "payload" in q:
        raise FlowError(f"Add-more carried label/payload over (they must reset): {url}")
    # The created item rides the return trip so the reopened form pops up its
    # preview (the Add* success popup).
    created = (q.get("created") or [""])[0]
    if not re.match(r"^Q[1-9]\d*$", created):
        raise FlowError(f"Add-more did not carry the created item id (?created=): {url}")
    if "wbJustAddedItem" not in body:
        raise FlowError("Add-more return trip did not wire the success popup (wbJustAddedItem)")
    if "ext.libreScienceTools.addmore" not in body:
        raise FlowError("Add-more return trip did not load the addmore module")
    # The popup's "Edit content" URL must carry the addmore state, and the
    # Update form's Cancel must return to the SAME reopened page — the
    # reported Cancel-to-?addmore=1 bug (it dropped created + provenance).
    edit_match = re.search(r'"wbJustAddedEditUrl":"((?:\\.|[^"\\])*)"', body)
    if not edit_match:
        raise FlowError("Add-more return trip did not wire wbJustAddedEditUrl")
    edit_url = json.loads('"' + edit_match.group(1) + '"')
    edit_parts = urllib.parse.urlparse(edit_url)
    edit_q = urllib.parse.parse_qs(edit_parts.query)
    if edit_q.get("fromaddmore") != ["1"]:
        raise FlowError(f"Add-more Edit URL lacks fromaddmore=1: {edit_url}")
    if edit_q.get("created") != [created]:
        raise FlowError(f"Add-more Edit URL did not carry created={created}: {edit_url}")
    if edit_q.get("attributedTo") != [person_qid]:
        raise FlowError(f"Add-more Edit URL did not carry attributedTo: {edit_url}")
    # Open the Update form from the popup and inspect the Cancel target.
    # Use the explicit /wiki/ path (the canonical-URL redirect for the
    # getFullURL index.php form can drop the query on some stacks).
    update_q = urllib.parse.urlencode( {
        'fromaddmore': '1',
        'created': created,
        'attributedTo': person_qid,
        'sourceUrl': source_url,
    } )
    final_url, update_body = page_get(
        op, base, f"/wiki/Special:UpdateQuotation/{created}?{update_q}")
    decoded_update = html.unescape(update_body)
    cancel_target = cancel_href(decoded_update)
    if not cancel_target:
        raise FlowError(
            "Update form Cancel does not link to the reopened Add-more page "
            f"(wanted Special:AddQuotation?addmore=1&created={created}; "
            f"edit={edit_url!r}; final={final_url!r}; "
            f"tail={decoded_update[-800:]!r})")
    cancel_url = html.unescape(cancel_target)
    cancel_q = urllib.parse.parse_qs(urllib.parse.urlparse(cancel_url).query)
    if cancel_q.get("addmore") != ["1"] or cancel_q.get("created") != [created]:
        raise FlowError(f"Update form Cancel lost the addmore state: {cancel_url}")
    if cancel_q.get("attributedTo") != [person_qid]:
        raise FlowError(f"Update form Cancel lost the provenance carry: {cancel_url}")
    print("[ok] Add-more Edit URL + Update Cancel keep the recreated state")
    # The reopened form: label back to the default prefill, provenance
    # prefilled, the previous payload GONE.
    if input_value(body, "wplabel") != "(quotation)":
        raise FlowError(f"Add-more label not reset to the default prefill: {find_error(body)}")
    if input_value(body, "wpattributedTo") != person_qid:
        raise FlowError(f"Add-more form did not prefill attributedTo: {find_error(body)}")
    if input_value(body, "wpsourceUrl") != source_url:
        raise FlowError(f"Add-more form did not prefill sourceUrl: {find_error(body)}")
    if payload_a in body:
        raise FlowError(f"Add-more form still carries the previous payload: {find_error(body)}")

    # Second item: the carried values are submitted again (as a browser
    # would) with a fresh label + payload.
    token2 = edit_token(body)
    url2, body2 = page_post(op, url, {
        "wplabel": label_b,
        "wppayload": "Second add-more quotation.",
        "wplanguage": "en",
        "wpattributedTo": person_qid,
        "wpsourceUrl": source_url,
        "wpEditToken": token2,
        "wpSubmit": "1",
    })
    m = re.search(r"/wiki/Item:(Q\d+)$", url2)
    if not m:
        raise FlowError(f"Add-more second submit did not create an item: {url2} {find_error(body2)}")
    second_qid = m.group(1)
    # The first item was created by the wpaddmore submit — resolve by label
    # (the term store can lag the creation by a beat; retry like
    # flow_quotation).
    first_qid = None
    for _ in range(10):
        first_qid = resolve_label(op, api, label_a, "item")
        if first_qid:
            break
        time.sleep(2)
    if not first_qid:
        raise FlowError(f"Add-more first submit did not create an item for {label_a!r}")
    return first_qid, second_qid


def flow_source_marked_title_page(op, base: str, api: str, author_qid: str) -> tuple[str, str]:
    """Q1232 regression: a harvested title with HTML markup (<i>…</i> —
    OpenAlex wraps taxonomic terms in italics) must be STRIPPED before it
    becomes the item label AND the classic-page title. The pre-fix code
    stored the raw markup in the label and SILENTLY skipped the Source:
    page (Title::isValid() rejects < > — afterCreate fell back to the item
    redirect). Returns (qid, sanitized label)."""
    ts = int(time.time())
    title = f"<i>E2E</i> marked title {ts}"
    qid = flow_source_class_manual(op, base, api, "scholarlyArticle", {
        "wptitle": title,
        "wpauthors": author_qid,
        "wpdescription": "A regression-test scholarly article for the Q1232 markup-label fix.",
        "wpaccessMode": "na",
    })
    expected = f"E2E marked title {ts} (Scholarly article)"
    claims, label = entity_claims(op, api, qid)
    if label != expected:
        raise FlowError(f"{qid} label not sanitized (got {label!r}, want {expected!r})")
    if "<" in label or ">" in label:
        raise FlowError(f"{qid} label still carries markup: {label!r}")
    # The classic page MUST exist with the sanitized title and be sitelinked
    # (the Q1232 regression: the item redirect was silent).
    page_title = f"Source:{expected}"
    r = api_call(op, api, {"action": "query", "titles": page_title,
                           "prop": "pageprops", "format": "json"})
    pages = r.get("query", {}).get("pages", {})
    if not pages or any(int(pid) < 0 for pid in pages):
        raise FlowError(f"{page_title} not created (the Q1232 regression: markup "
                        f"label skipped the classic page)")
    props = next(iter(pages.values())).get("pageprops", {})
    if props.get("wikibase_item") != qid:
        raise FlowError(f"{page_title} not sitelinked to {qid}: {props}")
    if page_title not in CREATED_CLASSIC_PAGES:
        CREATED_CLASSIC_PAGES.append(page_title)
    return qid, label


def flow_update_source_access_collapsed(op, base: str, api: str, qid: str,
                                        new_description: str, file_prop: str,
                                        license_prop: str = "",
                                        license_qid: str = "") -> None:
    """UpdateSource access collapse: the access section (mode + URL +
    download/file + license) is hidden behind the "I will update the
    resource access instructions" checkbox; an unchecked submit (the
    default) leaves the item's access statements UNTOUCHED — no clobber,
    no re-upload, the file statement survives. A changed description still
    lands."""
    url, body = page_get(op, base, f"/wiki/Special:UpdateSource/{qid}")
    if "wpaccessEntries" not in body or "wb-access-editor" not in body:
        raise FlowError(f"UpdateSource/{qid} missing the multi-access editor: {find_error(body)}")
    prefill_json = html.unescape( input_value(body, "wpaccessEntries") )
    try:
        prefill = json.loads(prefill_json)
    except ValueError:
        prefill = []
    if not prefill:
        raise FlowError(f"UpdateSource/{qid} accessEntries prefill is empty: {prefill_json!r}")
    title = input_value(body, "wptitle")
    authors = input_value(body, "wpauthors")
    class_item = input_value(body, "wpclass")
    if not title or not authors:
        raise FlowError(f"UpdateSource/{qid} did not prefill title/authors: {find_error(body)}")
    token = edit_token(body)
    url, body = page_post(op, url, {
        "wptitle": title, "wpauthors": authors,
        "wpdescription": new_description,
        "wppublisher": input_value(body, "wppublisher"),
        "wppages": input_value(body, "wppages"),
        "wpissuedYear": input_value(body, "wpissuedYear"),
        "wpclass": class_item,
        # The browser submits the prefilled hidden JSON unchanged.
        "wpaccessEntries": prefill_json,
        "wpEditToken": token, "wpSubmit": "1",
    })
    if qid not in url:
        raise FlowError(f"UpdateSource/{qid} collapsed submit did not redirect: {url} {find_error(body)}")
    if entity_descriptions(op, api, qid) != new_description:
        raise FlowError(f"{qid} description not updated by the collapsed submit")
    claims, _ = entity_claims(op, api, qid)
    file_claims = claims.get(file_prop, [])
    has_prop = resolve_label(op, api, "has access file", "property")
    access_claims = file_claims or claims.get(has_prop, [])
    if not access_claims:
        raise FlowError(
            f"{qid} access statements lost by the collapsed update "
            f"(file={bool(file_claims)}, has access file={bool(claims.get(has_prop))})")
    if file_claims and license_prop and license_qid:
        # Legacy shape: the license is a qualifier on the file statement.
        qualifier_values = []
        for stmt in file_claims:
            for qual in stmt.get("qualifiers", {}).get(license_prop, []):
                value = qual.get("datavalue", {}).get("value")
                if isinstance(value, dict):
                    value = value.get("id", value)
                qualifier_values.append(value)
        if license_qid not in qualifier_values:
            raise FlowError(
                f"{qid} access FILE licence qualifier lost by the collapsed update "
                f"({qualifier_values!r})")


def flow_cite_by_qid(op, base: str, api: str, book_qid: str, quote_qid: str, extra_source_qid: str) -> None:
    """Issue #24/#25: on-wiki cite-by-QID on a self-cleaning scratch page.

    Creates a scratch page with `<ref>{{#cite:…}}</ref>` + `<references/>` +
    `{{#citations:}}`, asserts the rendered footnotes and the deduped
    bibliography (source DOI present — guards the self-cite fix), plus the
    v2 features: a multi-entity ref (book + quotation in one footnote),
    the explicit-args bibliography (`{{#citations:Qbook|Qquote}}`) and the
    embed auto-collect (an embedded source item joins the accumulated
    bibliography). Requires the stock Cite extension (installed on the CI
    stack / production).
    """
    page_title = f"Cite-by-QID E2E {int(time.time())}"
    wikitext = f"""E2E scratch page for cite-by-QID (issue #24/#25).

A quotation, citing its source item through the content item.<ref>{{{{#cite:{quote_qid}}}}}</ref>

The same source, cited directly (self-cite).<ref name="book">{{{{#cite:{book_qid}|style=vancouver}}}}</ref>
Another ref to the same book.<ref name="book2">{{{{#cite:{book_qid}}}}}</ref>

A multi-entity ref, book + quotation in one footnote.<ref>{{{{#cite:{book_qid}|{quote_qid}}}}}</ref>

Duplicate unnamed refs to the same source (regression: must render ONE
footnote with N backlinks, not one footnote per use).<ref>{{{{#cite:{book_qid}}}}}</ref><ref>{{{{#cite:{book_qid}}}}}</ref><ref>{{{{#cite:{book_qid}}}}}</ref>

A directly-cited source item that has a classic Source: page (2026-09 UX
batch: the footnote links to it).<ref>{{{{#cite:{extra_source_qid}}}}}</ref>

An embedded source item (v2 auto-collect): {base}/wiki/Special:Embed/{extra_source_qid}

== References ==
<references/>

== Sources ==
{{{{#citations:}}}}

Explicit bibliography (v2): {{{{#citations:{book_qid}|{quote_qid}}}}}
"""
    csrf = api_call(op, api, {"action": "query", "meta": "tokens", "format": "json"})
    token = csrf["query"]["tokens"]["csrftoken"]
    r = api_call(op, api, {
        "action": "edit", "title": page_title, "text": wikitext,
        "token": token, "summary": "page-flow E2E scratch (issue #24/#25, cite-by-QID)",
        "format": "json",
    }, post=True)
    if r.get("edit", {}).get("result") != "Success":
        raise FlowError(f"scratch page creation failed: {r!r}")

    try:
        _, body = page_get(op, base, "/wiki/" + urllib.parse.quote(page_title.replace(" ", "_")))
        if '<span class="error"' in body or "errorbox" in body:
            raise FlowError("scratch page rendered parser errors (cite-by-QID)")

        # 1. Footnotes: the ref content holds the citation (self-cite guard:
        #    the book's harvested DOI must appear even though no content item
        #    stands between the page and the source item).
        refs = re.findall(r'<span class="reference-text">(.*?)</span>', body, re.S)
        if not refs:
            raise FlowError("no footnote rendered — is the stock Cite extension loaded?")
        if not any("10.1000/notes" in ref for ref in refs):
            raise FlowError("footnote missing the source DOI (self-cite fix broken)")

        # 1b. Footnote → Source: page hyperlink (2026-09 UX batch): the
        #     directly-cited source item (extra_source_qid) has a classic
        #     Source: page (created by the class-first flow); its citation
        #     footnote is wrapped in a link to that page.
        r = api_call(op, api, {"action": "wbgetentities", "ids": extra_source_qid,
                               "props": "sitelinks", "format": "json"})
        source_page = (r.get("entities", {}).get(extra_source_qid, {})
                       .get("sitelinks", {}).get("wikibase", {}).get("title"))
        if not source_page:
            raise FlowError(f"cite-by-QID: {extra_source_qid} has no classic page to link")
        m = re.search(r'<a class="wikibasecitation-source-link" href="([^"]+)"', body)
        if not m:
            raise FlowError("cite-by-QID: footnote is not wrapped in a Source: page link")
        href = m.group(1)
        db_key = source_page.replace(" ", "_")
        if db_key not in href and db_key.replace(":", "%3A") not in href:
            raise FlowError(f"cite-by-QID: footnote link {href!r} does not point at {source_page!r}")

        # 2. v2 multi-entity ref: ONE footnote holds BOTH citations
        #    (book DOI + quotation author).
        if not any("10.1000/notes" in ref and "Lovelace" in ref for ref in refs):
            raise FlowError("multi-entity ref did not render both citations in one footnote")

        # 3. Duplicate-source merge (ReferencesMerger): the 3 duplicate
        #    unnamed book refs must collapse into ONE footnote (stock Cite
        #    never merges unnamed refs — one footnote per use). The
        #    quotation ref merges into that group too when it renders the
        #    same text (same source item); the multi-entity ref keeps its
        #    own footnote (different text).
        numeric_notes = re.findall(r'<li id="cite(?:_|&#95;)note-(\d+)"', body)
        if len(numeric_notes) >= 5:
            raise FlowError(
                f"duplicate-source merge did not run: still {len(numeric_notes)} numeric "
                f"footnotes for 5 unnamed refs: {numeric_notes}")
        # Every in-text sup must still resolve to an existing footnote.
        numeric_sups = re.findall(
            r'<sup id="cite(?:_|&#95;)ref-(\d+)"[^>]*><a href="#cite(?:_|&#95;)note-(\d+)"', body)
        for ref_id, note_id in numeric_sups:
            if note_id not in numeric_notes:
                raise FlowError(f"dangling sup cite_ref-{ref_id} -> cite_note-{note_id}")
        if len(numeric_sups) != 6:
            raise FlowError(
                f"all in-text superscripts must survive the merge (backlink targets), "
                f"got {len(numeric_sups)}")
        # The surviving plain-book footnote (DOI present, multi-entity text
        # absent) carries >= 3 backlinks (the 3 duplicate refs; +1 when the
        # quotation ref rendered identical text).
        for note_id in numeric_notes:
            li_start = body.find(f'id="cite&#95;note-{note_id}"')
            if li_start == -1:
                li_start = body.find(f'id="cite_note-{note_id}"')
            li_end = body.find("</li>", li_start)
            li = body[li_start:li_end]
            if "10.1000/notes" in li and "Analytical Engine" not in li:
                if li.count('href="#cite_ref-') < 3:
                    raise FlowError(
                        f"merged plain-book footnote should carry >= 3 backlinks, got "
                        f"{li.count('href=\"#cite_ref-')}: {li[:300]}")
                break

        # 4. Bibliographies: the accumulated {{#citations:}} (book + the
        #    embed-auto-collected article = 2 entries) and the explicit
        #    {{#citations:Qbook|Qquote}} (both resolve to the book = 1 entry).
        ols = re.findall(r'<ol class="wikibasecitation-sources">(.*?)</ol>', body, re.S)
        if len(ols) != 2:
            raise FlowError(f"expected 2 bibliography lists (accumulated + explicit), got {len(ols)}")
        accumulated, explicit = ols
        if accumulated.count("<li>") != 2:
            raise FlowError(f"accumulated bibliography has {accumulated.count('<li>')} entries, expected 2 (book + embed-collected article)")
        if "10.1371/journal.pbio.2001414" not in accumulated:
            raise FlowError("embed auto-collect did not add the embedded article to the bibliography")
        if explicit.count("<li>") != 1:
            raise FlowError(f"explicit bibliography has {explicit.count('<li>')} entries, expected 1 (dedupe by source item)")
        if "10.1000/notes" not in explicit:
            raise FlowError("explicit bibliography entry missing the source DOI")
        print(f"[ok] cite-by-QID scratch page: footnotes + multi-entity ref + explicit + embed auto-collect")
    finally:
        delete_page_and_item(op, api, page_title)


def flow_filesearch_contains(op, api: str, expected_file: str, fragment: str) -> None:
    """action=filesearch (the reuse-file combobox's CONTAINS file-title
    search — the filesearch feature): the file must be findable by a
    MID-NAME FRAGMENT — a substring inside a title token. The wiki's search
    index matches whole word tokens only ("astro" finds nothing although
    "Astronomy and Astrophysics-logo.svg" exists), so this is the assertion
    that the combobox autocomplete actually reaches files the old search
    could not."""
    r = api_call(op, api, {"action": "filesearch", "search": fragment,
                           "limit": 20, "format": "json"})
    titles = [e.get("title") for e in r.get("search", [])]
    if expected_file not in titles:
        raise FlowError(
            f"action=filesearch {fragment!r} did not find {expected_file} "
            f"(CONTAINS match failed; hits: {titles[:5]}; raw: "
            f"{json.dumps(r)[:300]})")
    print(f"[ok] filesearch {fragment!r} -> {expected_file} (CONTAINS fragment match)")


def flow_source_cite_button(op, base: str, source_page: str, expected_qid: str) -> None:
    """The Source: page "Copy internal citation" button wiring (sourcecite):
    the server resolves the page's sitelinked item and, on Source-namespace
    content pages, sets wbInternalCiteItem + loads
    ext.libreScienceTools.sourcecite (the module renders the toolbar button
    that copies `<ref>{{#cite:Q42}}</ref>`). The button itself is
    JS-rendered; this flow asserts the SERVER-side wiring — the config var
    and the module in the page HTML — on a real created Source: page."""
    _, body = page_get(op, base, "/wiki/" + urllib.parse.quote(source_page.replace(" ", "_")))
    if "wbInternalCiteItem" not in body or expected_qid not in body:
        raise FlowError(
            f"{source_page} missing the wbInternalCiteItem={expected_qid} config "
            f"(sourcecite wiring): {find_error(body)}")
    if "ext.libreScienceTools.sourcecite" not in body:
        raise FlowError(f"{source_page} does not load ext.libreScienceTools.sourcecite")
    print(f"[ok] Source: page copy-citation wiring on {source_page} -> {expected_qid}")


def flow_item_source_cite_button(op, base: str, source_qid: str) -> None:
    """The Item: page "Copy internal citation" button wiring (sourcecite on
    source-class ITEMS, not only their Source: classic pages): the Item page
    of a source-class item must carry wbInternalCiteItem + load
    ext.libreScienceTools.sourcecite. A source item WITHOUT a classic page
    (bookExcerpt) must still get the wiring — the item is the only place to
    copy the cite snippet from."""
    _, body = page_get(op, base, "/wiki/Item:" + source_qid)
    if "wbInternalCiteItem" not in body or source_qid not in body:
        raise FlowError(
            f"Item:{source_qid} missing the wbInternalCiteItem={source_qid} config "
            f"(item-page sourcecite wiring): {find_error(body)}")
    if "ext.libreScienceTools.sourcecite" not in body:
        raise FlowError(f"Item:{source_qid} does not load ext.libreScienceTools.sourcecite")
    print(f"[ok] Item: page copy-citation wiring on Item:{source_qid}")


def flow_classic_page_toolbar(op, base: str, page_title: str, qid: str,
                              update_special: str, expect_source_cite: bool) -> None:
    """The classic per-kind pages (Source:/FOSS:/Person:/Collective:/
    Software:) carry the SAME action toolbar as the item's Item: page
    (feature parity): the embed/citation gadget (wbEmbedItem), the "Update
    basic information" button (wbUpdateBasicInfoUrl -> the class's
    Special:Update* page) and — for source classes — the "Copy internal
    citation" button (wbInternalCiteItem). The buttons are JS-rendered; this
    flow asserts the SERVER-side wiring on a real created page."""
    _, body = page_get(op, base, "/wiki/" + urllib.parse.quote(page_title.replace(" ", "_")))
    if "wbEmbedItem" not in body or qid not in body:
        raise FlowError(
            f"{page_title}: missing wbEmbedItem={qid} (classic toolbar): {find_error(body)}")
    if "ext.libreScienceTools.gadget" not in body:
        raise FlowError(f"{page_title}: does not load ext.libreScienceTools.gadget")
    m = re.search(r'"wbUpdateBasicInfoUrl"\s*:\s*"([^"]*)"', body)
    update_url = m.group(1) if m else None
    expected = f"Special:{update_special}/{qid}"
    if update_url is None or expected not in update_url:
        raise FlowError(
            f"{page_title}: update-button URL {update_url!r} does not point at "
            f"{expected}: {find_error(body)}")
    if "ext.libreScienceTools.updatebutton" not in body:
        raise FlowError(f"{page_title}: does not load ext.libreScienceTools.updatebutton")
    if expect_source_cite:
        if "wbInternalCiteItem" not in body or "ext.libreScienceTools.sourcecite" not in body:
            raise FlowError(f"{page_title}: missing the sourcecite wiring (source class)")
    # "Copy internal mention" (all five classic namespaces): wbMentionLink
    # carries the page's prefixed title; the button copies the bare
    # `[[<page>]]` (the smart mention renderer supplies the caption). The
    # old piped-label/italic config vars are gone. The button itself is
    # JS-rendered (resources/mention.js).
    m_link = re.search(r'"wbMentionLink"\s*:\s*"([^"]*)"', body)
    if not m_link or m_link.group(1) != page_title:
        raise FlowError(
            f"{page_title}: wbMentionLink mismatch ("
            f"{m_link.group(1) if m_link else 'missing'}): {find_error(body)}")
    if "ext.libreScienceTools.mention" not in body:
        raise FlowError(f"{page_title}: missing the copy-internal-mention wiring")
    for stale in ( "wbMentionLabel", "wbMentionItalic" ):
        if stale in body:
            raise FlowError(f"{page_title}: stale {stale} config var still rendered")
    print(f"[ok] classic page toolbar on {page_title} -> {m.group(1)}"
          + (" + copy internal citation" if expect_source_cite else "")
          + " + copy internal mention")


def flow_item_page_mention(op, base: str, page_title: str, qid: str) -> None:
    """Entity-page toolbar parity (Nov 2026): the Item: page of an item
    sitelinked to a classic per-kind page carries the SAME "Copy internal
    mention" wiring as that classic page — wbMentionLink is the CLASSIC page
    title (the readable page the mention links to, never Item:Q…). The
    button itself is JS-rendered (resources/mention.js)."""
    _, body = page_get(op, base, "/wiki/Item:" + qid)
    if "ext.libreScienceTools.mention" not in body:
        raise FlowError(
            f"Item:{qid}: missing the copy-internal-mention wiring: {find_error(body)}")
    m_link = re.search(r'"wbMentionLink"\s*:\s*"([^"]*)"', body)
    if not m_link or m_link.group(1) != page_title:
        raise FlowError(
            f"Item:{qid}: wbMentionLink mismatch "
            f"({m_link.group(1) if m_link else 'missing'}), expected the classic "
            f"page {page_title!r}: {find_error(body)}")
    m_cap = re.search(r'"wbMentionLinkCapitalized"\s*:\s*"([^"]*)"', body)
    if not m_cap:
        raise FlowError(f"Item:{qid}: missing wbMentionLinkCapitalized "
                        f"(the right-click capitalise option)")
    for stale in ( "wbMentionLabel", "wbMentionItalic" ):
        if stale in body:
            raise FlowError(f"Item:{qid}: stale {stale} config var still rendered")
    print(f"[ok] Item:{qid} toolbar mentions the classic page {page_title}")


def flow_item_page_no_mention(op, base: str, qid: str) -> None:
    """An item with NO classic per-kind page (a quotation, an API-created
    item) must not render a mention button: there is no readable page to
    link to, and the old behaviour (a link to Item:Q…) is deliberately out
    of scope."""
    _, body = page_get(op, base, "/wiki/Item:" + qid)
    if "wbMentionLink" in body or "ext.libreScienceTools.mention" in body:
        raise FlowError(
            f"Item:{qid}: rendered the mention wiring although the item has no "
            f"classic page: {find_error(body)}")
    print(f"[ok] Item:{qid} (no classic page) renders no mention button")


def flow_smart_internal_mention(op, api: str) -> None:
    """The smart internal mention renderer (Nov 2026): an unpiped link to a
    classic per-kind page shows the bare entity name; a Source: link is
    italicised; a piped link keeps its explicit caption. Read-only
    action=parse, safe against production."""
    def parse(text: str) -> str:
        r = api_call(op, api, {
            "action": "parse", "text": text, "contentmodel": "wikitext",
            "format": "json", "formatversion": "2",
        })
        return str(r.get("parse", {}).get("text", ""))

    person = parse("[[Person:Edwin Hubble]]")
    if ">Edwin Hubble</a>" not in person:
        raise FlowError(f"smart mention: [[Person:Edwin Hubble]] caption is not the bare name: {person[:400]}")
    if "Person:Edwin Hubble</a>" in person:
        raise FlowError("smart mention: the Person: prefix stayed in the caption")

    collective = parse("[[Collective:Club of Rome]]")
    if ">Club of Rome</a>" not in collective or "Collective:Club of Rome</a>" in collective:
        raise FlowError(f"smart mention: Collective: caption not stripped: {collective[:400]}")

    source = parse("[[Source:Beloved]]")
    if "<i>Beloved</i>" not in source:
        raise FlowError(f"smart mention: Source: caption is not italic: {source[:400]}")

    piped = parse("[[Person:Edwin Hubble|Custom]]")
    if ">Custom</a>" not in piped or "<i>Custom</i>" in piped:
        raise FlowError(f"smart mention: a piped link must keep its caption: {piped[:400]}")

    print("[ok] smart internal mention: namespace stripped, Source italic, piped caption kept")

def flow_child_items_listing(op, base: str, api: str, book_qid: str,
                             excerpt_qid: str, excerpt_label: str,
                             wdqs_data_url: str | None = None) -> None:
    """The child-items listing (Special:ChildItemsOf), the source-children
    batch: after a bookExcerpt child of the dogfood book is created, the
    listing must show the child as a label link to its own page (book
    excerpts create no classic Source: page → the Item: link fallback).
    WDQS is eventually consistent, so the assertion retries up to 60 s (the
    parent host-match pattern) — the created excerpt joins WDQS after the
    updater polls it. No scratch pages."""
    if wdqs_data_url:
        wdqs_load_entity(op, base, wdqs_data_url, excerpt_qid)
    deadline = time.time() + 60
    seen = None
    delay = 0.5
    while time.time() < deadline:
        _, seen = page_get(op, base, "/wiki/Special:ChildItemsOf/" + book_qid)
        # The child row must carry the excerpt's Q-id as an Item: link
        # (bookExcerpt has no Source: page — the Item fallback).
        if f"Item:{excerpt_qid}" in seen:
            break
        time.sleep(delay)
        delay = min(delay * 2, 10.0)
    else:
        raise FlowError(
            f"Special:ChildItemsOf/{book_qid} did not list the new excerpt "
            f"{excerpt_qid} ({excerpt_label!r}) within 60 s — WDQS lag or listing "
            f"regression: {find_error(seen or '')}")
    print(f"[ok] Special:ChildItemsOf/{book_qid}: lists {excerpt_qid} "
          f"({excerpt_label!r}) linked to Item:{excerpt_qid}")


# ------------------------------------------------------------------- main


def main() -> int:
    parser = argparse.ArgumentParser(description="E2E page flows for the issue-#7 Special pages")
    parser.add_argument("--base-url", default="https://librescience.org")
    parser.add_argument("--api-url", default=None, help="defaults to <base-url>/api.php")
    parser.add_argument("--user", default="SeedBot")
    parser.add_argument("--password-file", required=True)
    parser.add_argument("--keep", action="store_true", help="retain the created test items")
    parser.add_argument("--media-gate", action="store_true",
                        help="verify the nginx internal-media gate (anonymous 403 / "
                             "logged-in 200); production only — the CI Apache stack "
                             "serves /images/ directly")
    parser.add_argument("--sweep-only", action="store_true",
                        help="delete stale E2E scratch pages/items and exit")
    parser.add_argument("--sweep-dry-run", action="store_true",
                        help="with --sweep-only, list what would be deleted")
    parser.add_argument("--sweep-age-hours", type=float, default=6.0,
                        help="only sweep scratch names older than this (default: 6)")
    parser.add_argument("--no-sweep", action="store_true",
                        help="skip the automatic pre-run scratch sweep")
    parser.add_argument("--person", default="Grace Hopper")
    parser.add_argument("--author", default="Grace Hopper",
                        help="free-text author for the AddSource author search flow")
    parser.add_argument("--sparql-url", default=None,
                        help="WDQS SPARQL endpoint for read-only readiness polling "
                             "(optional; omit on production/manual runs)")
    parser.add_argument("--prop-direct", default=None,
                        help="property-direct URI base for the SPARQL readiness query "
                             "(with --sparql-url)")
    parser.add_argument("--wdqs-data-url", default=None,
                        help="dev/CI only: WDQS /data endpoint for explicit RDF loads "
                             "(optional; omit on production)")
    parser.add_argument("--author-entity", default="Q42",
                        help="Wikidata author Q-id for the AddSource entity search flow (Q42 = Douglas Adams)")
    parser.add_argument("--doi", default="10.1371/journal.pbio.2001414")
    parser.add_argument("--collective", default="The Beatles")
    parser.add_argument("--software", default="Flameshot")
    args = parser.parse_args()

    # Module-level trackers are cleared so an imported main() (tests) is clean.
    CREATED_ITEMS.clear()
    CREATED_CLASSIC_PAGES.clear()

    base = args.base_url.rstrip("/")
    api = args.api_url or base + "/api.php"
    password = open(args.password_file).read().strip()

    op = make_opener(base)
    login(op, api, args.user, password)
    print(f"[ok] logged in as {args.user}")

    # A cancelled/interrupted run must still execute the cleanup `finally`.
    signal.signal(signal.SIGTERM, lambda signum, _frame: sys.exit(128 + signum))

    if args.sweep_only and args.no_sweep:
        parser.error("--sweep-only conflicts with --no-sweep")
    if not args.no_sweep:
        try:
            sweep_scratch(op, api, args.sweep_age_hours, dry_run=args.sweep_dry_run)
        except Exception as exc:  # noqa: BLE001 — the suite itself must still run
            if args.sweep_only:
                raise
            print(f"[warn] pre-run scratch sweep failed: {exc}", file=sys.stderr)
        if args.sweep_only:
            return 0

    # resolve the vocabulary (instance-specific ids) by exact label
    def resolve(label: str, etype: str) -> str:
        qid = resolve_label(op, api, label, etype)
        if not qid:
            raise FlowError(f"vocabulary label not found: {label!r} (seed the instance first)")
        return qid

    instance_of = resolve("instance of", "property")
    person_class = resolve("person", "item")
    agent_class = resolve("agent", "item")
    scholarly_class = resolve("scholarly article", "item")
    quotation_class = resolve("quotation content", "item")
    math_class = resolve("mathematical expression", "item")
    # The property is labelled "topic" after the generalisation; an instance
    # migrated from the old name still answers through the "describes" alias.
    describes_prop = resolve_label(op, api, "topic", "property")         or resolve_label(op, api, "describes", "property")
    if not describes_prop:
        raise FlowError("vocabulary label not found: topic/describes")
    wikidata_id_prop = resolve("Wikidata ID", "property")
    doi_prop = resolve("DOI", "property")
    # Class-first AddSource vocabulary (issue follow-up).
    part_of_prop = resolve("part of", "property")
    duration_prop = resolve("duration", "property")
    url_prop = resolve("URL", "property")
    youtube_channel_id_prop = resolve("YouTube channel ID", "property")
    website_class = resolve("website", "item")
    book_excerpt_class = resolve("book excerpt", "item")
    youtube_channel_class = resolve("YouTube channel", "item")
    youtube_video_class = resolve("YouTube video", "item")
    agent_classes = {
        resolve("person", "item"),
        resolve("organization", "item"),
        resolve("group of humans", "item"),
        resolve("private company", "item"),
        resolve("public company", "item"),
        resolve("non-profit organization", "item"),
        resolve("governmental agency", "item"),
        resolve("music band", "item"),
        resolve("educational institution", "item"),
        resolve("research institute", "item"),
        resolve("political party", "item"),
        resolve("trade union", "item"),
        resolve("religious organization", "item"),
        resolve("sports team", "item"),
    }
    print(f"[ok] vocabulary resolved (instance-of={instance_of}, person={person_class}, "
          f"scholarly article={scholarly_class})")

    # 0a. Entity-combobox search is case-insensitive and partial ANYWHERE in
    #     the label (the old raw/title/upper probing missed "APACHE" for
    #     "Apache License 2.0").
    apache_license = resolve("Apache License 2.0", "item")
    flow_entitysearch_case_insensitive(op, api, "Apache License 2.0", apache_license)

    # 0b. The entity-combobox class scope must survive the OOUI HTMLForm
    #     auto-infusion: it rides the widget DATA (data-ooui), not only a
    #     server-rendered DOM attribute (which infusion drops — the OS field
    #     then suggested "The Linux Foundation").
    os_class = resolve("operating system", "item")
    flow_combobox_scope_data(op, base, "operatingSystem", os_class)

    # 0c. Publisher / journal comboboxes: their vocabulary classes exist but
    #     have zero items, so the scope must also include the classes the
    #     existing items carry (publishers are organizations; journals are
    #     currently source classes). Without the union the dropdown was a
    #     no-op (typing showed no suggestions).
    publisher_class = resolve("publisher", "item")
    journal_class = resolve("scholarly journal", "item")
    organization_class = resolve("organization", "item")
    flow_entity_scope_contains(op, base, "/wiki/Special:AddSource/document/manual",
                               "publisher", [publisher_class, organization_class])
    flow_entity_scope_contains(op, base, "/wiki/Special:AddSource/scholarlyArticle/manual",
                               "journal", [journal_class, website_class])

    # action=addanimation: the animation page + item + facts API.
    flow_animation_api(op, api)

    created: list[str] = []
    created_pages: list[str] = []
    cleanup_failures: list[str] = []
    # Monotonic id counter: only items created ABOVE this id were made by
    # this run (create-or-skip reuses older items — those must not be
    # deleted). allpages sorts titles LEXICALLY ("Q99" > "Q180"), so the
    # max must be computed numerically across the full namespace.
    def max_item_id() -> int:
        highest = 0
        apcontinue = None
        while True:
            params = {"action": "query", "list": "allpages", "apnamespace": 120,
                      "aplimit": 500, "format": "json"}
            if apcontinue:
                params["apcontinue"] = apcontinue
            r = api_call(op, api, params)
            pages = r.get("query", {}).get("allpages", [])
            for page in pages:
                m = re.search(r"Q(\d+)$", page.get("title", ""))
                if m:
                    highest = max(highest, int(m.group(1)))
            apcontinue = r.get("continue", {}).get("apcontinue")
            if not apcontinue:
                return highest

    max_before = max_item_id()

    def track(qid: str) -> str:
        m = re.search(r"Q(\d+)$", qid)
        if m and int(m.group(1)) > max_before:
            created.append(qid)
        return qid

    try:
        # 0d. Smart internal mention renderer (read-only action=parse).
        flow_smart_internal_mention(op, api)

        # 0e. Page-deletion orphan cleanup: the auto-created item of a
        #     Main page with no content is deleted with the page; an item
        #     carrying a statement survives.
        track(flow_orphan_item_deletion(op, api, instance_of, organization_class))

        # 0f. Move over an existing page: the destination item is kept, the
        #     source item is merged into it (statements migrated) and
        #     deleted.
        track(flow_move_over_item_merge(op, base, api, instance_of, organization_class))

        # 1. AddPerson — harvest-on-pick (ORCID/VIAF/ISNI where present)
        person = track(flow_person(op, base, api, args.person))
        claims, label = entity_claims(op, api, person)
        assert first_value(claims, instance_of) == person_class, \
            f"{person} instance-of != person ({first_value(claims, instance_of)})"
        assert first_value(claims, wikidata_id_prop), f"{person} missing Wikidata ID"
        assert first_reference_url(claims, wikidata_id_prop), f"{person} missing import reference"
        print(f"[ok] AddPerson -> {person} ({label}): instance-of person, Wikidata ID + import reference")

        # 1b. AddPerson manual with the birth/death facts: day-precision date
        #     fields + OSM place comboboxes (Nominatim-picked node/way/relation
        #     ids, osm-places feature), with the deceased toggle open.
        date_of_birth_prop = resolve("date of birth", "property")
        place_of_birth_osm_prop = resolve("place of birth (OSM)", "property")
        place_of_birth_label_prop = resolve("place of birth (label)", "property")
        place_of_birth_legacy_prop = resolve("place of birth", "property")
        date_of_death_prop = resolve("date of death", "property")
        place_of_death_osm_prop = resolve("place of death (OSM)", "property")
        place_of_death_label_prop = resolve("place of death (label)", "property")
        place_of_death_legacy_prop = resolve("place of death", "property")
        official_website_prop = resolve("official website", "property")
        developer_prop = resolve("developer", "property")
        person_manual_label = f"Page-flow E2E person {int(time.time())}"
        person_manual = track(flow_manual(op, base, api, "AddPerson", person_manual_label,
                                          person_class, {
                                              "wpdateOfBirth": "1960-01-02",
                                              "wpplaceOfBirthOsm": "node/261512419",
                                              # The parallel human-readable place
                                              # labels (osm-places follow-up): stored
                                              # next to their OSM ids.
                                              "wpplaceOfBirthOsmLabel": "Greenwich, London, England",
                                              "wpdeceased": "1",
                                              "wpdateOfDeath": "2015-03-04",
                                              "wpplaceOfDeathOsm": "relation/295355",
                                              "wpplaceOfDeathOsmLabel": "Paris, France",
                                              "wpwebsite": "https://example.org/person",
                                          }))
        claims, _ = entity_claims(op, api, person_manual)
        assert first_value(claims, date_of_birth_prop) is not None and \
            first_value(claims, date_of_birth_prop).get("time", "").startswith("+1960-01-02"), \
            f"{person_manual} date of birth statement not written"
        assert first_value(claims, place_of_birth_osm_prop) == "node/261512419", \
            f"{person_manual} OSM place-of-birth statement not written ({first_value(claims, place_of_birth_osm_prop)!r})"
        assert first_value(claims, place_of_birth_label_prop) == "Greenwich, London, England", \
            f"{person_manual} place-of-birth label statement not written " \
            f"({first_value(claims, place_of_birth_label_prop)!r})"
        assert first_value(claims, date_of_death_prop).get("time", "").startswith("+2015-03-04"), \
            f"{person_manual} date of death statement not written (deceased toggle)"
        assert first_value(claims, place_of_death_osm_prop) == "relation/295355", \
            f"{person_manual} OSM place-of-death statement not written ({first_value(claims, place_of_death_osm_prop)!r})"
        assert first_value(claims, place_of_death_label_prop) == "Paris, France", \
            f"{person_manual} place-of-death label statement not written " \
            f"({first_value(claims, place_of_death_label_prop)!r})"
        # The legacy item-typed place properties are no longer written by
        # the forms (osm-places: places live in OpenStreetMap).
        assert first_value(claims, place_of_birth_legacy_prop) is None, \
            f"{person_manual} legacy place-of-birth (item) statement written — OSM flow should not write it"
        assert first_value(claims, place_of_death_legacy_prop) is None, \
            f"{person_manual} legacy place-of-death (item) statement written — OSM flow should not write it"
        assert first_value(claims, official_website_prop) == "https://example.org/person", \
            f"{person_manual} official-website statement not written " \
            f"({first_value(claims, official_website_prop)})"
        print(f"[ok] AddPerson/manual -> {person_manual}: birth/death dates + places "
              f"(with display labels), deceased toggle, official website")

        # 1b-bce. A BCE date (signed form value) must be stored as a negative
        #        TimeValue with the Julian calendar model — the Q868 report
        #        (384 BCE was silently written as 384 CE).
        bce_label = f"Page-flow E2E BCE person {int(time.time())}"
        bce_person = track(flow_manual(op, base, api, "AddPerson", bce_label, person_class, {
            "wpdateOfBirth": "-0384-01-01",
        }))
        bce_claims, _ = entity_claims(op, api, bce_person)
        bce_birth = first_value(bce_claims, date_of_birth_prop)
        if not isinstance(bce_birth, dict) or bce_birth.get("time") != "-0384-01-01T00:00:00Z":
            raise FlowError(f"{bce_person} BCE date-of-birth statement wrong: {bce_birth!r}")
        if bce_birth.get("calendarmodel") != "http://www.wikidata.org/entity/Q1985786":
            raise FlowError(f"{bce_person} BCE date does not use the Julian calendar model: {bce_birth!r}")
        print(f"[ok] AddPerson/manual BCE -> {bce_person}: -0384-01-01 (Julian)")

        # 1b0b. The {{#osm-place:birth}} parser function renders the stored
        #     label (not the raw OSM id) linked to the OSM map — the
        #     Template:Person cell the follow-up ships.
        flow_osm_place_renders(op, base, api, person_manual,
                               "node/261512419", "Greenwich, London, England")

        # 1b1. Update flows (autofill-confirm-update): the Item page offers
        #     "Update basic information"; Special:UpdatePerson/<qid> renders
        #     the AddPerson fields prefilled from the item and UPDATES it —
        #     the new description lands, the birth/death statements survive.
        flow_update_button(op, base, person_manual, "UpdatePerson")
        new_description = f"Updated by the update-flow E2E {int(time.time())}"
        flow_update_person(op, base, api, person_manual, new_description)
        claims, _ = entity_claims(op, api, person_manual)
        assert entity_descriptions(op, api, person_manual) == new_description, \
            f"{person_manual} description not updated"
        assert first_value(claims, date_of_birth_prop) is not None and \
            first_value(claims, date_of_birth_prop).get("time", "").startswith("+1960-01-02"), \
            f"{person_manual} date of birth lost by the update"
        assert first_value(claims, place_of_birth_osm_prop) == "node/261512419", \
            f"{person_manual} OSM place of birth lost by the update"
        assert first_value(claims, place_of_birth_label_prop) == "Greenwich, London, England", \
            f"{person_manual} place-of-birth label lost by the update"
        assert first_value(claims, place_of_death_label_prop) == "Paris, France", \
            f"{person_manual} place-of-death label lost by the update"
        print(f"[ok] Special:UpdatePerson/{person_manual}: description updated, "
              f"birth/death statements + place labels preserved")

        # 1b2. OSM place gate (osm-places): a raw place NAME must be
        #     rejected on submit — no item created.
        flow_addperson_osm_rejects_name(op, base, api, person_class)

        # 1b1b. Update clear semantics (PR2): a blanked statement field
        #     removes its statement; a blanked term keeps no-clobber.
        old_description = entity_descriptions(op, api, person_manual)
        flow_update_person_clear(op, base, api, person_manual)
        assert entity_descriptions(op, api, person_manual) == old_description, \
            f"{person_manual} blanked description overwrote the existing one (term no-clobber)"
        claims, _ = entity_claims(op, api, person_manual)
        assert first_value(claims, place_of_death_osm_prop) is None, \
            f"{person_manual} blanked OSM place-of-death field kept the statement (clear failed)"
        assert first_value(claims, place_of_death_label_prop) is None, \
            f"{person_manual} blanked place-of-death label kept the statement (clear failed)"
        print(f"[ok] Special:UpdatePerson/{person_manual}: blanked statement field removed; "
              f"blanked term kept (description no-clobber)")

        # 1b2. AddPerson manual form rendering (regressions): the OpenAlex
        #     author-ID field must resolve its label (no ⧼message-key⧽) and
        #     the Description field must sit below Given name / Family name.
        flow_person_manual_form(op, base)
        print("[ok] AddPerson/manual form: 'OpenAlex ID' label resolved, "
              "description below given/family")

        # 1c. AddPerson search autofill (issue #35): a name search offers the
        #     tokenised manual link (selection AND zero-hit pages); the manual
        #     form is prefilled — given = every word except the last, family =
        #     last word — and the label is the derived full name (no label
        #     field on the form).
        autofill_name = f"Page-flow E2E autofill {int(time.time())}"
        autofill_person, derived = flow_person_manual_autofill(op, base, api, autofill_name)
        autofill_person = track(autofill_person)
        claims, label = entity_claims(op, api, autofill_person)
        assert label == derived, \
            f"{autofill_person} label not derived from given/family ({label!r} != {derived!r})"
        expected_given, _, expected_family = autofill_name.rpartition(" ")
        assert first_value(claims, resolve("given name", "property")) == expected_given and \
            first_value(claims, resolve("family name", "property")) == expected_family, \
            f"{autofill_person} given/family statements not written from the autofill"
        # Description-as-placeholder: no fetched biography -> the Person:
        # page carries the item description as == Overview == (was a
        # biography-only/empty scaffold before).
        person_page = page_wikitext(op, api, f"Person:{derived}")
        assert "== Overview ==" in person_page and \
            "Person-flow E2E placeholder description" in person_page, \
            f"Person:{derived} missing the description placeholder: {person_page[:200]!r}"
        print(f"[ok] AddPerson manual autofill -> {autofill_person}: name search prefilled "
              f"given/family, label derived, description placeholder on the page")

        # 1d. Agent: (non-human, non-fictional agentic personalities) — the
        #     API path the MCP tools use, then the AddAgent/manual form and
        #     the UpdateAgent form. The item class is the fixed `agent` class,
        #     and the classic page is Agent:<label>.
        agent_api = track(flow_agent_api(op, base, api, agent_class, organization_class))
        claims, label = entity_claims(op, api, agent_api)
        assert first_value(claims, instance_of) == agent_class, \
            f"{agent_api} instance-of != agent ({first_value(claims, instance_of)})"
        assert first_value(claims, developer_prop) == organization_class, \
            f"{agent_api} developer statement not written"
        assert first_value(claims, official_website_prop) == "https://example.org/agent-api", \
            f"{agent_api} official-website statement not written"
        assert first_value(claims, wikidata_id_prop) == "Q42", \
            f"{agent_api} Wikidata ID statement not written"
        assert item_sitelink_page(op, api, agent_api).startswith("Agent:"), \
            f"{agent_api} has no Agent: sitelink"
        agent_manual = track(flow_agent_manual(op, base, api, agent_class, organization_class))
        claims, manual_label = entity_claims(op, api, agent_manual)
        assert first_value(claims, instance_of) == agent_class, \
            f"{agent_manual} instance-of != agent"
        assert first_value(claims, developer_prop) == organization_class, \
            f"{agent_manual} developer statement not written"
        page = page_wikitext(op, api, f"Agent:{manual_label}")
        assert "{{Agent}}" in page and "== Overview ==" in page, \
            f"Agent:{manual_label} skeleton missing: {page[:200]!r}"
        new_agent_description = f"Updated by the agent update-flow E2E {int(time.time())}"
        flow_update_agent(op, base, api, agent_manual, new_agent_description)
        assert entity_descriptions(op, api, agent_manual) == new_agent_description, \
            f"{agent_manual} description not updated"
        claims, _ = entity_claims(op, api, agent_manual)
        assert first_value(claims, developer_prop) == organization_class, \
            f"{agent_manual} developer statement lost by the update"
        assert first_value(claims, official_website_prop) == "https://example.org/agent-manual", \
            f"{agent_manual} official-website statement lost by the update"
        print(f"[ok] Agent -> {agent_api} (API) + {agent_manual} (manual/update): "
              f"agent class, Agent: page + sitelink, developer/website/Wikidata")

        # 1e. The content forms' Source combobox is scoped to Source:/Person:/
        #     Agent: sitelink namespaces (the Q2413 report: a `document`
        #     source item was suggested for a quotation's source).
        flow_entitysearch_namespaces(op, base, api, autofill_person, agent_api)
        print("[ok] entitysearch namespace scope: Person:/Agent: included, Source-only excluded; "
              "AddQuotation source widget carries wbNamespaces")

        # 1f. Easy sitelinking redirects: #ITEMREDIRECT (own item +
        #     normalized #REDIRECT) and #ALIASREDIRECT (alias on the target
        #     item, no own item).
        redirect_target, redirect_item = flow_redirect_directives(op, base, api)
        track(redirect_target)
        track(redirect_item)
        print(f"[ok] redirect directives: #ITEMREDIRECT -> {redirect_item} + #REDIRECT; "
              f"#ALIASREDIRECT -> alias on {redirect_target} (no own item)")

        # 2. AddSource (class-first) — DOI -> Crossref, scholarly article
        #    class fixed by the picker, harvested citation metadata, and the
        #    required author entity written as attributed-to.
        source = track(flow_source_class_first(
            op, base, api, "scholarlyArticle",
            {"wpdoi": args.doi}, review_extra={"wpauthors": person}))
        claims, label = entity_claims(op, api, source)
        assert first_value(claims, instance_of) == scholarly_class, \
            f"{source} instance-of != scholarly article ({first_value(claims, instance_of)})"
        assert first_value(claims, doi_prop) == args.doi, f"{source} DOI mismatch"
        assert first_value(claims, resolve("attributed to", "property")) == person, \
            f"{source} missing the required author entity"
        assert first_reference_url(claims, doi_prop), f"{source} missing import reference"
        print(f"[ok] AddSource (class-first, DOI) -> {source} ({label[:60]}…): "
              f"scholarly article, author entity, DOI + import reference")

        # 2a. AddSource author search, free-text mode (class-first): the
        #     author filter narrows the candidates; the class stays fixed.
        source_author = track(flow_source_class_first(
            op, base, api, "scholarlyArticle",
            {"wpauthor": args.author, "wpauthorMode": "text"},
            review_extra={"wpauthors": person}))
        claims, label = entity_claims(op, api, source_author)
        assert first_value(claims, instance_of) == scholarly_class, \
            f"{source_author} instance-of != scholarly article ({first_value(claims, instance_of)})"
        assert first_value(claims, resolve("attributed to", "property")) == person, \
            f"{source_author} missing the required author entity"
        print(f"[ok] AddSource (class-first, author text search) -> {source_author} "
              f"({label[:60]}…): scholarly article + author entity")

        # 2b. AddSource author search, semantic-entity mode (class-first).
        source_entity = track(flow_source_class_first(
            op, base, api, "scholarlyArticle",
            {"wpauthor": args.author_entity, "wpauthorMode": "entity"},
            review_extra={"wpauthors": person}))
        claims, label = entity_claims(op, api, source_entity)
        assert first_value(claims, instance_of) == scholarly_class, \
            f"{source_entity} instance-of != scholarly article ({first_value(claims, instance_of)})"
        print(f"[ok] AddSource (class-first, author entity search) -> {source_entity} "
              f"({label[:60]}…): scholarly article")

        # 2c. Manual-only class: website goes straight to the adapted manual
        #     form (Special:AddSource/website -> /website/manual) and writes
        #     the URL + author statements.
        website_label = f"Page-flow E2E website {int(time.time())}"
        website = track(flow_source_class_manual(op, base, api, "website", {
            "wptitle": website_label, "wpauthors": person,
            "wpurl": "https://example.org/e2e"}))
        claims, _ = entity_claims(op, api, website)
        assert first_value(claims, instance_of) == website_class, \
            f"{website} instance-of != website ({first_value(claims, instance_of)})"
        assert first_value(claims, url_prop) == "https://example.org/e2e", \
            f"{website} missing the URL statement"
        print(f"[ok] AddSource (website, manual-only) -> {website}: website class + URL")

        # 2c2. action=addsource API module (the entity-mode contract): the
        #      same validation/statements/page machinery exposed to API
        #      clients. Create a webpage with authors + the website parent
        #      above, then update via qid (no-clobber).
        api_page, api_page_title = flow_addsource_api(
            op, base, api, website, person, instance_of, url_prop, part_of_prop,
            resolve("web page", "item"))
        track(api_page)
        if api_page_title not in created_pages:
            created_pages.append(api_page_title)

        # 2c3. action=addspecialcontent API module: quotation create + update.
        api_quote = track(flow_addspecialcontent_api(
            op, api, person, instance_of, quotation_class,
            resolve("content text", "property"),
            resolve("attributed to", "property")))

        # 2c4. action=addsemanticentity API module: person create (derived
        #      label, classic Person: page) + update.
        api_person, api_person_page = flow_addsemanticentity_api(
            op, api, instance_of, person_class)
        track(api_person)
        if api_person_page not in created_pages:
            created_pages.append(api_person_page)

        # 2c5. Duplication guard (API): an identical Wikidata ID aborts with
        #      a duplicate result; confirmDuplicate=1 force-creates.
        collective_class = resolve("organization", "item")
        dup_first, dup_extra, dup_forced = flow_duplicate_api_id(
            op, base, api, collective_class, wikidata_id_prop,
            sparql_url=args.sparql_url, prop_direct=args.prop_direct,
            wdqs_data_url=args.wdqs_data_url)
        track(dup_first)
        for qid in dup_extra:
            track(qid)
        track(dup_forced)

        # 2c6. Duplication guard (create gate): the manual flow's same-label
        #      submit routes to the confirm page; "create it anyway"
        #      force-creates a second item.
        dup_label = f"Duplicate guard E2E person {int(time.time())}"
        dup_gate_first, dup_gate_second = flow_duplicate_manual(
            op, base, api, "AddPerson", dup_label, person_class)
        track(dup_gate_first)
        track(dup_gate_second)

        # 2c7. Duplication guard (URL entry): re-entering an existing
        #      website URL warns on the URL-entry page; acknowledging
        #      proceeds to the manual form.
        dup_site = flow_duplicate_url_entry(
            op, base, api, website_class, instance_of, url_prop)
        track(dup_site)

        # 2c8. Exact-label collision (the AddCollective Q2655 report): the
        #      browser warning + reuse, and the API collision result +
        #      collisionAction=duplicate.
        track(flow_collision_browser(op, base, api, organization_class, instance_of))
        col_old, col_new = flow_collision_api(op, api, organization_class)
        track(col_old)
        track(col_new)

        # 2d. Child class: bookExcerpt requires an existing book parent,
        #     auto-links it with a `part of` statement. Blank description /
        #     year / authors are auto-generated / inferred from the parent
        #     book: description -> "Pages a-b (Volume c) of {book}", year
        #     and authors copied from the parent's date / attributed-to
        #     statements. Also a regression: the description TERM and the
        #     year STATEMENT are persisted (both were previously discarded).
        book = resolve("Notes by the Translator", "item")  # seed dogfood book
        book_author = resolve("Ada Lovelace", "item")  # dogfood book's author
        excerpt_label = f"Page-flow E2E book excerpt {int(time.time())}"
        excerpt = track(flow_source_class_manual(op, base, api, "bookExcerpt", {
            "wptitle": excerpt_label, "wpparent": book,
            "wppages": "12-30", "wpvolume": "2",
            "wpeditors": book_author}))
        claims, _ = entity_claims(op, api, excerpt)
        assert first_value(claims, resolve("editor(s)", "property")) == book_author, \
            f"{excerpt} editor statement missing (the editors field on book-excerpt)" 
        assert first_value(claims, instance_of) == book_excerpt_class, \
            f"{excerpt} instance-of != book excerpt ({first_value(claims, instance_of)})"
        assert first_value(claims, part_of_prop) == book, \
            f"{excerpt} missing the part-of link to the parent book"
        assert entity_descriptions(op, api, excerpt) == \
            "Pages 12-30 (Volume 2) of Notes by the Translator", \
            f"{excerpt} description not auto-generated from pages/volume + parent"
        date_claim = first_value(claims, resolve("date", "property"))
        assert date_claim is not None and str(date_claim.get("time", "")).startswith("+1843"), \
            f"{excerpt} year not inferred from the parent book ({date_claim})"
        assert first_value(claims, resolve("attributed to", "property")) == book_author, \
            f"{excerpt} authors not inferred from the parent book"
        # Caveat: bookExcerpt is part of a book — it must NOT create a
        # Source: page (unlike the other source classes).
        page_q = api_call(op, api, {"action": "query", "titles": f"Source:{excerpt_label}",
                                    "format": "json"})
        pages = list(page_q.get("query", {}).get("pages", {}).values())
        assert not pages or "missing" in pages[0], \
            f"bookExcerpt {excerpt} unexpectedly created a Source: page"
        print(f"[ok] AddSource (bookExcerpt) -> {excerpt}: child class + part-of -> {book}; "
              f"description autogen + year/authors inferred from parent, no Source: page")

        # 2d1. Child-items listing (source-children batch): the created
        #     excerpt is a child of the dogfood book — Special:ChildItemsOf
        #     must list it (label → Item link, since bookExcerpt has no
        #     classic page). WDQS eventual consistency → bounded retry.
        flow_child_items_listing(op, base, api, book, excerpt, excerpt_label,
                                 wdqs_data_url=args.wdqs_data_url)

        # 2e. YouTube chain: a channel (URL -> ID derived server-side), then a
        #     youtubeVideo child of that channel with a duration in seconds.
        channel_label = f"Page-flow E2E channel {int(time.time())}"
        channel = track(flow_source_class_manual(op, base, api, "youtubeChannel", {
            "wptitle": channel_label, "wpauthors": person,
            "wpurl": "https://www.youtube.com/channel/UCE2E2e2e2e2e2e2e2e2e2e2"}))
        claims, _ = entity_claims(op, api, channel)
        assert first_value(claims, instance_of) == youtube_channel_class, \
            f"{channel} instance-of != YouTube channel ({first_value(claims, instance_of)})"
        assert first_value(claims, youtube_channel_id_prop) == "UCE2E2e2e2e2e2e2e2e2e2e2", \
            f"{channel} YouTube channel ID not derived from the URL"
        video_label = f"Page-flow E2E youtube video {int(time.time())}"
        video = track(flow_source_class_manual(op, base, api, "youtubeVideo", {
            "wptitle": video_label, "wpauthors": person,
            "wpparent": channel, "wpduration": "1:02:30"}))
        claims, _ = entity_claims(op, api, video)
        assert first_value(claims, instance_of) == youtube_video_class, \
            f"{video} instance-of != YouTube video ({first_value(claims, instance_of)})"
        assert first_value(claims, part_of_prop) == channel, \
            f"{video} missing the part-of link to the parent channel"
        amount = first_value(claims, duration_prop)
        assert isinstance(amount, dict) and amount.get("amount") == "+3750", \
            f"{video} duration not stored as 3750 seconds ({amount!r})"
        print(f"[ok] AddSource (youtubeVideo) -> {video}: child class + part-of -> {channel}, "
              f"duration 1:02:30 = 3750s")

        # 2f. Authors are OPTIONAL (title is the only required field): a book
        #     created with only a title succeeds and carries NO author
        #     statement (a text of unknown authorship is legitimate).
        noauthor_label = f"Page-flow E2E noauthor {int(time.time())}"
        noauthor_book = track(flow_source_class_manual(op, base, api, "book", {
            "wptitle": noauthor_label,
        }))
        claims, _ = entity_claims(op, api, noauthor_book)
        attributed_to_prop = resolve("attributed to", "property")
        assert claims.get(attributed_to_prop) is None, \
            f"{noauthor_book} unexpectedly carries an author statement"
        print("[ok] AddSource author optional: title-only creation, no author statement")

        # 2f2. AddQuotation source-only attribution: the dogfood book has one
        #      author (Ada Lovelace), so a quotation with only `source`
        #      inherits it; author + source both blank is rejected.
        quote_source_qid = track(flow_quotation_source_author(
            op, api, book, book_author, quotation_class,
            resolve("content text", "property"), attributed_to_prop,
            resolve("source", "property")))
        print(f"[ok] AddQuotation source-only -> {quote_source_qid}")

        # 2g. AddSource/book publisher — entity-only (issue #35): the manual
        #     form takes a publisher ITEM; the created item carries the entity
        #     publisher statement and NO string statement.
        publisher_qid = create_api_item(op, api, f"Page-flow E2E publisher {int(time.time())}")
        book_pub_label = f"Page-flow E2E book publisher {int(time.time())}"
        book_pub = track(flow_source_class_manual(op, base, api, "book", {
            "wptitle": book_pub_label, "wpauthors": person,
            "wppublisher": publisher_qid}))
        claims, _ = entity_claims(op, api, book_pub)
        publisher_prop = resolve("publisher (entity)", "property")
        string_publisher_prop = resolve("publisher", "property")
        assert first_value(claims, publisher_prop) == publisher_qid, \
            f"{book_pub} entity publisher statement missing ({first_value(claims, publisher_prop)})"
        assert claims.get(string_publisher_prop) is None, \
            f"{book_pub} unexpectedly carries a string publisher statement"
        print(f"[ok] AddSource/book publisher -> {book_pub}: entity publisher {publisher_qid}, "
              f"no string statement")

        # 2g2. AddSource legal-case manual — the Zotero-aligned class set: a
        #      legal case carries the court (entity), the MULTI-value
        #      territorial jurisdiction (one OSM external-id statement per id
        #      + a JSON label map) and the case number, and NO author
        #      statement (the legal classes expose no authors — the court /
        #      jurisdiction carry the attribution).
        court_qid = create_api_item(op, api, f"Page-flow E2E court {int(time.time())}")
        legal_label = f"Page-flow E2E legal case {int(time.time())}"
        legal_case = track(flow_source_class_manual(op, base, api, "legalCase", {
            "wptitle": legal_label,
            "wpcourt": court_qid,
            "wpterritorialJurisdiction": "relation/12345, relation/67890",
            "wpterritorialJurisdictionLabel":
                '{"relation/12345": "United States", "relation/67890": "Canada"}',
            "wpcaseNumber": "410 U.S. 113",
        }))
        claims, _ = entity_claims(op, api, legal_case)
        court_prop = resolve("court", "property")
        jurisdiction_prop = resolve("territorial jurisdiction (OSM)", "property")
        jurisdiction_label_prop = resolve("territorial jurisdiction (label)", "property")
        case_number_prop = resolve("case number", "property")
        attributed_to_prop = resolve("attributed to", "property")
        assert first_value(claims, court_prop) == court_qid, \
            f"{legal_case} court statement missing ({first_value(claims, court_prop)})"
        jurisdiction_ids = sorted(claim_values(claims, jurisdiction_prop))
        assert jurisdiction_ids == ["relation/12345", "relation/67890"], \
            f"{legal_case} multi-jurisdiction statements wrong ({jurisdiction_ids})"
        assert json.loads(first_value(claims, jurisdiction_label_prop)) == {
            "relation/12345": "United States", "relation/67890": "Canada",
        }, f"{legal_case} jurisdiction label map wrong ({first_value(claims, jurisdiction_label_prop)})"
        assert first_value(claims, case_number_prop) == "410 U.S. 113", \
            f"{legal_case} case number missing ({first_value(claims, case_number_prop)})"
        assert claims.get(attributed_to_prop) is None, \
            f"{legal_case} unexpectedly carries an author statement"
        print(f"[ok] AddSource/legalCase manual -> {legal_case}: court + multi OSM jurisdiction "
              f"+ case number, no authors")

        # 2g3. AddSource international treaty: the international checkbox
        #      REPLACES the territorial jurisdiction — the boolean marker is
        #      written and no jurisdiction statement exists.
        intl_label = f"Page-flow E2E international treaty {int(time.time())}"
        intl_treaty = track(flow_source_class_manual(op, base, api, "treaty", {
            "wptitle": intl_label,
            "wpinternational": "1",
        }))
        claims, _ = entity_claims(op, api, intl_treaty)
        international_prop = resolve("international", "property")
        assert first_value(claims, international_prop) == "yes", \
            f"{intl_treaty} international marker missing ({first_value(claims, international_prop)!r})"
        assert claims.get(jurisdiction_prop) is None, \
            f"{intl_treaty} unexpectedly carries a jurisdiction statement"
        print(f"[ok] AddSource/treaty manual -> {intl_treaty}: international marker, no jurisdiction")

        # 2g4. Regression (the Special:AddSource/treaty/manual TypeError): a
        #      creation error raised inside createItemAndRedirect must render
        #      the form-error page, never a raw TypeError 500. A 5-digit year
        #      passes beforeCreate (the maxlength is client-side only) and is
        #      rejected by the flow service — the old `: bool` return type
        #      turned that string into an uncaught TypeError.
        bad_year_title = f"Page-flow E2E bad year {int(time.time())}"
        reg_url, reg_body = page_get(op, base, "/wiki/Special:AddSource/book/manual")
        reg_token = edit_token(reg_body)
        try:
            reg_url, reg_body = page_post(op, reg_url, {
                "wptitle": bad_year_title,
                "wpissuedYear": "99999",
                "wpEditToken": reg_token,
                "wpSubmit": "1",
            })
        except urllib.error.HTTPError as e:
            raise FlowError(
                f"AddSource/book/manual creation error returned HTTP {e.code} "
                f"(expected the form-error page, not a 500)")
        assert "Creating the item failed" in reg_body, \
            f"AddSource/book/manual bad year did not render the flow error ({find_error(reg_body)})"
        print("[ok] AddSource/book/manual creation error renders as a form error (no 500)")

        # 2g5. AddSource text catch-all class: title is the only required
        #      field — a historical text of unknown authorship creates.
        text_label = f"Page-flow E2E text {int(time.time())}"
        text_item = track(flow_source_class_manual(op, base, api, "text", {
            "wptitle": text_label,
        }))
        claims, _ = entity_claims(op, api, text_item)
        assert claims.get(attributed_to_prop) is None, \
            f"{text_item} unexpectedly carries an author statement"
        print(f"[ok] AddSource/text manual -> {text_item}: title-only creation, no authors")

        # 2g5b. AddSource transcript class: metadata-only (title, description,
        #       language, author, year, access) — the transcript itself is an
        #       external access resource. A Source: page transcludes
        #       Template:Transcript.
        transcript_class = resolve("transcript", "item")
        transcript_label = f"Page-flow E2E transcript {int(time.time())}"
        transcript_item = track(flow_source_class_manual(op, base, api, "transcript", {
            "wptitle": transcript_label,
            "wpauthors": person,
            "wpissuedYear": "2024",
            "wpaccessMode": "url",
            "wpaccessUrl": "https://example.org/transcript",
        }))
        claims, _ = entity_claims(op, api, transcript_item)
        assert first_value(claims, instance_of) == transcript_class, \
            f"{transcript_item} instance-of != transcript"
        assert first_value(claims, attributed_to_prop) == person, \
            f"{transcript_item} author statement missing/wrong"
        assert first_value(claims, resolve("date", "property")).get("time", "").startswith("+2024"), \
            f"{transcript_item} year statement missing/wrong"
        assert first_value(claims, resolve("access URL", "property")) == "https://example.org/transcript", \
            f"{transcript_item} access URL statement missing/wrong"
        print(f"[ok] AddSource/transcript manual -> {transcript_item}: "
              f"class + author + year + access")

        # 2g6. AddSource language fields: `language` is the source's CITABLE
        #      language metadata; the item label/description term language is
        #      the SEPARATE `labelLanguage` field. A French-language source
        #      with the default label language keeps the en label and writes a
        #      `language=fr` statement.
        language_prop = resolve("language", "property")
        lang_label = f"Page-flow E2E langue {int(time.time())}"
        lang_item = track(flow_source_class_manual(op, base, api, "text", {
            "wptitle": lang_label,
            "wplanguage": "fr",
        }))
        claims, en_label = entity_claims(op, api, lang_item)
        assert first_value(claims, language_prop) == "fr", \
            f"{lang_item} language statement missing/wrong " \
            f"({first_value(claims, language_prop)})"
        assert en_label.startswith(lang_label), \
            f"{lang_item} did not keep the en label with the default label language ({en_label!r})"
        print(f"[ok] AddSource/text manual (language=fr) -> {lang_item}: "
              f"language statement, en label kept")

        # 2g6b. `labelLanguage` MOVES the term language — chosen-language-only,
        #       so an fr labelLanguage stores an fr label and NO en label.
        label_lang_label = f"Page-flow E2E etiquette {int(time.time())}"
        label_lang_item = track(flow_source_class_manual(op, base, api, "text", {
            "wptitle": label_lang_label,
            "wplanguage": "fr",
            "wplabelLanguage": "fr",
        }))
        claims, en_label = entity_claims(op, api, label_lang_item)
        assert first_value(claims, language_prop) == "fr", \
            f"{label_lang_item} language statement missing/wrong " \
            f"({first_value(claims, language_prop)})"
        assert en_label == "", \
            f"{label_lang_item} unexpectedly stores an en label ({en_label!r})"
        r = api_call(op, api, {"action": "wbgetentities", "ids": label_lang_item,
                               "props": "labels", "format": "json"})
        labels = r.get("entities", {}).get(label_lang_item, {}).get("labels", {})
        assert "fr" in labels and labels["fr"].get("value", "").startswith(label_lang_label), \
            f"{label_lang_item} fr label missing or wrong ({labels})"
        assert "en" not in labels, f"{label_lang_item} still carries an en label ({labels})"
        print(f"[ok] AddSource/text manual (labelLanguage=fr) -> {label_lang_item}: "
              f"chosen-language-only fr label")

        # 2g6c. A source available in several languages: `additionalLanguages`
        #       writes one `language` statement per code.
        multi_label = f"Page-flow E2E multilingual {int(time.time())}"
        multi_item = track(flow_source_class_manual(op, base, api, "text", {
            "wptitle": multi_label,
            "wplanguage": "en",
            "wpadditionalLanguages": "fr, eo",
        }))
        claims, _ = entity_claims(op, api, multi_item)
        assert claim_values(claims, language_prop) == ["en", "fr", "eo"], \
            f"{multi_item} multi-language statements wrong " \
            f"({claim_values(claims, language_prop)})"
        print(f"[ok] AddSource/text manual (multi-language) -> {multi_item}: "
              f"en/fr/eo statements")

        # 2g7. Special:Law (replaces AddSource/law): the corpus page responds
        #      with the search form (and the empty state on the CI stack); the
        #      old AddSource/law route redirects there; action=lawsearch is a
        #      read-only envelope before the importer runs.
        _, law_body = page_get(op, base, "/wiki/Special:Law")
        if "wb-law-search" not in law_body:
            raise FlowError("Special:Law does not render the search form")
        _, law_redirect_body = page_get(op, base, "/wiki/Special:AddSource/law/manual")
        if "wb-law-search" not in law_redirect_body:
            raise FlowError("Special:AddSource/law did not redirect to Special:Law")
        law_search = api_call(op, api, {"action": "lawsearch", "format": "json"})
        if "lawsearch" not in law_search:
            raise FlowError("action=lawsearch did not return a lawsearch envelope")
        print("[ok] Special:Law renders; AddSource/law redirects; lawsearch responds")

        # 2g8. Direct en-label edit (the Item-page label field / wbeditentity)
        #      renames the sitelinked classic page, leaving a redirect behind;
        #      editing the label back moves the page over that redirect.
        track(flow_label_rename(op, base, api))

        # 2h. AddSource/book access field, local-file mode (issue #35): the
        #     upload lands as File:<label>.png (auto-named from the item
        #     label, original filename ignored) with the license + file
        #     statements. The license item is created by the test itself —
        #     the CI stack does not run the preseed phase, so no preseeded
        #     license item is guaranteed to exist.
        license_qid = create_api_item(op, api, f"Page-flow E2E license {int(time.time())}")
        access_label = f"Page-flow E2E access {int(time.time())}"
        access_book = track(flow_source_book_access_file(
            op, base, api, access_label, person, license_qid))
        claims, _ = entity_claims(op, api, access_book)
        file_prop = resolve("file", "property")
        license_prop = resolve("license", "property")
        file_val = first_value(claims, file_prop)
        # The access file is auto-named from the label, DASH-normalized
        # (issue report): "Page-flow E2E access 123 (Book)" →
        # "File:Page-flow-E2E-access-123-(Book).png".
        access_file_title = f"File:{dest_file_name(access_label + ' (Book)')}.png"
        assert file_val and dest_file_name(access_label + " (Book)") in file_val, \
            f"{access_book} file statement missing or not auto-named from the label ({file_val})"
        assert first_value(claims, license_prop) == license_qid, \
            f"{access_book} license statement missing ({first_value(claims, license_prop)})"
        file_page = api_call(op, api, {"action": "query", "titles": access_file_title,
                                       "format": "json"})
        pages = list(file_page.get("query", {}).get("pages", {}).values())
        assert pages and "missing" not in pages[0], \
            f"{access_file_title} not created"
        print(f"[ok] AddSource/book access (local file) -> {access_book}: "
              f"{access_file_title} + license + file statements")

        # 2h1b. UpdateSource access collapse: the access section is hidden
        #     behind the "I will update the resource access instructions"
        #     checkbox; an unchecked submit (the default) leaves the item's
        #     access statements UNTOUCHED — the file statement survives, a
        #     changed description still lands.
        collapsed_desc = f"Updated by the collapsed access update {int(time.time())}"
        flow_update_source_access_collapsed(
            op, base, api, access_book, collapsed_desc, file_prop,
            license_prop, license_qid)
        claims, _ = entity_claims(op, api, access_book)
        assert claims.get(file_prop) or claims.get(resolve("has access file", "property")), \
            f"{access_book} access statements clobbered by the collapsed update"
        print(f"[ok] Special:UpdateSource/{access_book}: collapsed access section — "
              f"access statements survived (migrated to the semantic access-file link), "
              f"description updated")

        # 2h1c. Q1232 regression: a harvested title with HTML markup
        #     (<i>…</i> — OpenAlex italics) must be stripped before it
        #     becomes the item label AND the Source: page title (the pre-fix
        #     code stored the raw markup in the label and silently skipped
        #     the classic page).
        marked_qid, marked_label = flow_source_marked_title_page(op, base, api, person)
        marked_qid = track(marked_qid)
        print(f"[ok] AddSource/scholarlyArticle markup title -> {marked_qid}: "
              f"label sanitized ({marked_label!r}) + Source: page created (Q1232 regression)")

        # 2h2. Access field, DIRECT-DOWNLOAD mode (regression): the file is
        #     fetched server-side (UploadFromUrl + fetchFile). Before the fix
        #     every URL-mode upload died on verifyUpload rejected (3)
        #     (EMPTY_FILE — the body was never downloaded). A stable public
        #     PNG (w3.org, 200) is fetched by the wiki server; the license
        #     item is created by the test itself like the local-file mode.
        download_license_qid = create_api_item(op, api, f"Page-flow E2E download license {int(time.time())}")
        download_label = f"Page-flow E2E download {int(time.time())}"
        download_book = track(flow_source_book_access_download(
            op, base, api, download_label, person, download_license_qid,
            "https://www.w3.org/assets/logos/w3c-2025-transitional/w3c-72x48.png"))
        claims, _ = entity_claims(op, api, download_book)
        download_file_val = first_value(claims, file_prop)
        download_file_title = f"File:{dest_file_name(download_label + ' (Book)')}.png"
        assert download_file_val and dest_file_name(download_label + " (Book)") in download_file_val, \
            f"{download_book} file statement missing or not auto-named from the label " \
            f"({download_file_val}) — URL-mode upload did not land"
        assert first_value(claims, license_prop) == download_license_qid, \
            f"{download_book} license statement missing ({first_value(claims, license_prop)})"
        download_page = api_call(op, api, {"action": "query", "titles": download_file_title,
                                           "format": "json"})
        pages = list(download_page.get("query", {}).get("pages", {}).values())
        assert pages and "missing" not in pages[0], \
            f"{download_file_title} not created"
        print(f"[ok] AddSource/book access (download) -> {download_book}: "
              f"server-side fetch landed {download_file_title} + license + file statements")

        # 2h3. Source: access row (issue follow-up): the {{#source-access:}}
        #     parser function renders the infobox "Access" cell from the
        #     item's statements — file (linked to Special:SourceFile with the
        #     owning item id) > access URL (clickable) > N/A. The Source:
        #     page titles carry the class disambiguation suffix (" (Book)").
        access_cell = source_access_cell(op, api, f"Source:{access_label} (Book)")
        assert "Special:SourceFile" in access_cell and f"item={access_book}" in access_cell, \
            f"file-mode access row not rendered as a Special:SourceFile link: {access_cell} " \
            f"(sitelink={item_sitelink_page(op, api, access_book)!r}, " \
            f"file={first_value(entity_claims(op, api, access_book)[0], file_prop)!r})"
        url_label = f"Page-flow E2E access-url {int(time.time())}"
        url_book = track(flow_source_book_access_url(
            op, base, api, url_label, person, "https://example.org/e2e-access"))
        url_cell = source_access_cell(op, api, f"Source:{url_label} (Book)")
        assert "https://example.org/e2e-access" in url_cell and 'target="_blank"' in url_cell, \
            f"url-mode access row not rendered as a new-tab link: {url_cell}"
        multi_label = f"Page-flow E2E multi access {int(time.time())}"
        track(flow_multi_access_editor(
            op, base, api, multi_label, person, license_qid))
        # 2h3b. action=addsource `accessFile` (the MCP tool's machine path):
        #      create -> accessupload(internal) -> attach, idempotent.
        api_access_label = f"Page-flow E2E API access {int(time.time())}"
        api_access_qid, api_access_item, api_access_file_title = flow_api_access_file(
            op, base, api, api_access_label)
        track(api_access_qid)
        track(api_access_item)
        created_pages.append("File:" + api_access_file_title)
        na_label = f"Page-flow E2E access-na {int(time.time())}"
        na_desc = "A regression-test book with no fetched content."
        na_book = track(flow_source_book_access_na(op, base, api, na_label, person, na_desc))
        na_cell = source_access_cell(op, api, f"Source:{na_label} (Book)")
        assert "N/A" in na_cell, f"na-mode access row not 'N/A': {na_cell}"
        # Description-as-placeholder: no fetched content -> the item
        # description is the Source: page's == Overview == lead (was a
        # template-only page before).
        na_page = page_wikitext(op, api, f"Source:{na_label} (Book)")
        assert "== Overview ==" in na_page and na_desc in na_page, \
            f"Source:{na_label} (Book) missing the description placeholder: {na_page[:200]!r}"
        print("[ok] Source: access row: file -> Special:SourceFile link, "
              "URL -> clickable link, none -> N/A")

        # 2h3c. UpdateSource purges the classic page synchronously: the
        #      infobox must show a just-added access entry immediately, not
        #      the cached "N/A" until the async refreshLinks job runs (the
        #      reported bug: item saved via UpdateSource, page still N/A).
        purge_label = f"Page-flow E2E access purge {int(time.time())}"
        purge_book = track(flow_source_book_access_na(op, base, api, purge_label, person))
        purge_title = f"Source:{purge_label} (Book)"
        # The CI stack has no push of the wiki_pages templates, so the Source
        # page's {{Book}} is red; append the access parser function directly
        # to give the page a renderable access row (still the page cache the
        # update must purge).
        append_page_text(op, api, purge_title, "\n\n{{#source-access:}}")
        warmed = page_parse_text(op, api, purge_title)
        assert "N/A" in warmed, f"pre-update Source page did not render N/A: {warmed[:300]!r}"
        flow_update_source_add_access_url(
            op, base, api, purge_book, "https://example.org/e2e-purge")
        # The async job queue runs every 5 min — a short wait cannot mask a
        # missing synchronous purge.
        time.sleep(2)
        after = page_parse_text(op, api, purge_title)
        assert "https://example.org/e2e-purge" in after and "N/A" not in after, \
            f"UpdateSource did not purge the Source page (stale parser cache): {after[:400]!r}"
        print("[ok] UpdateSource purges the Source page synchronously "
              "(access edit visible immediately)")

        # 2h4. Special:SourceFile (issue follow-up): the PNG copy from 2h
        #     renders the licence + the gated download (no iframe for a
        #     non-PDF). Unchecked download is rejected server-side; the
        #     checked download redirects to the file.
        special_path = ("/wiki/Special:SourceFile?item=%s&file=File%%3A%s.png"
                        % (access_book, urllib.parse.quote(dest_file_name(access_label + " (Book)"))))
        special_url, body = page_get(op, base, special_path)
        assert "wb-sourcefile-licence" in body, "Special:SourceFile missing the licence block"
        assert license_qid in body, "Special:SourceFile missing the licence label"
        # OOUI php-mode checkboxes render with SINGLE-quoted attributes.
        assert "name='wpaccept'" in body or 'name="wpaccept"' in body, \
            "Special:SourceFile missing the licence-accept checkbox"
        assert "wb-sourcefile-download" in body, "Special:SourceFile missing the download submit"
        assert "<iframe" not in body, "non-PDF must not render an iframe preview"
        token = edit_token(body)
        url, body = page_post(op, special_url, {"wpEditToken": token, "wpSubmit": "1"})
        assert "required" in body.lower(), \
            f"unchecked download not rejected: {find_error(body) or url}"
        token = edit_token(body)
        url, body = page_post(op, special_url, {"wpaccept": "1", "wpEditToken": token,
                                                "wpSubmit": "1"})
        assert "/images/" in url, f"checked download did not redirect to the file: {url}"
        print("[ok] Special:SourceFile: licence + gated download (unchecked rejected, "
              "checked -> file)")

        # 2h5. Special:SourceFile PDF preview (issue follow-up): a PDF copy
        #     renders an embedded iframe preview on the special page.
        pdf_license_qid = create_api_item(op, api, f"Page-flow E2E pdf license {int(time.time())}")
        pdf_label = f"Page-flow E2E pdf {int(time.time())}"
        pdf_book = track(flow_source_book_access_file(
            op, base, api, pdf_label, person, pdf_license_qid,
            content=E2E_PDF, filename="original.pdf", ctype="application/pdf"))
        pdf_special = ("/wiki/Special:SourceFile?item=%s&file=File%%3A%s.pdf"
                       % (pdf_book, urllib.parse.quote(dest_file_name(pdf_label + " (Book)"))))
        _, body = page_get(op, base, pdf_special)
        assert "<iframe" in body and "wb-sourcefile-preview" in body, \
            "PDF special page missing the embedded iframe preview"
        print("[ok] Special:SourceFile: PDF copy renders an embedded preview")

        # 2h5b. Internal-use access file (copyright-restricted copy):
        #   - the AddSource/UpdateSource forms carry the checkbox;
        #   - the licence is auto-recorded as "All rights reserved";
        #   - the File: page carries the internal-use category;
        #   - anonymous readers get the copyright/login message on the File:
        #     page, Special:SourceFile and [[File:]] (no download form);
        #   - logged-in readers still get the preview + the download form;
        #   - with --media-gate (production nginx), anonymous media is 403
        #     and logged-in media is 200.
        internal_label = f"Page-flow E2E internal {int(time.time())}"
        _, internal_form = page_get(op, base, "/wiki/Special:AddSource/book/manual")
        if "wpaccessEntries" not in internal_form or "wb-access-editor" not in internal_form:
            raise FlowError("AddSource/book/manual missing the multi-access editor")
        internal_book = track(flow_source_book_access_file(
            op, base, api, internal_label, person, "",
            content=E2E_PDF, filename="internal.pdf", ctype="application/pdf",
            internal=True))
        claims, _ = entity_claims(op, api, internal_book)
        all_rights_qid = resolve("All rights reserved", "item")
        assert first_value(claims, license_prop) == all_rights_qid, \
            f"{internal_book} internal file licence must be All rights reserved " \
            f"({first_value(claims, license_prop)!r}, expected {all_rights_qid})"
        internal_file_title = f"File:{dest_file_name(internal_label + ' (Book)')}.pdf"
        internal_wikitext = page_wikitext(op, api, internal_file_title)
        assert "[[Category:Internal use only files]]" in internal_wikitext, \
            f"{internal_file_title} missing the internal-use category: " \
            f"{internal_wikitext[:300]!r}"
        _, internal_update_form = page_get(
            op, base, f"/wiki/Special:UpdateSource/{internal_book}")
        if "wpaccessEntries" not in internal_update_form or "wb-access-editor" not in internal_update_form:
            raise FlowError("Special:UpdateSource missing the multi-access editor (UI parity)")

        anon_op = make_opener(base)
        _, anon_file_page = page_get(
            anon_op, base, "/wiki/" + internal_file_title.replace(" ", "_"))
        assert "Unfortunately, due to copyright restrictions" in anon_file_page, \
            "anonymous File: page missing the copyright/login message"
        assert "wb-internal-file-anon" in anon_file_page, \
            "anonymous File: page missing the internal-file body class"
        internal_special = ("/wiki/Special:SourceFile?item=%s&file=File%%3A%s.pdf"
                            % (internal_book,
                               urllib.parse.quote(dest_file_name(internal_label + " (Book)"))))
        _, anon_special = page_get(anon_op, base, internal_special)
        assert "Unfortunately, due to copyright restrictions" in anon_special, \
            "anonymous Special:SourceFile missing the copyright/login message"
        assert "wb-sourcefile-download" not in anon_special, \
            "anonymous Special:SourceFile must not render the download form"
        _, auth_special = page_get(op, base, internal_special)
        assert "<iframe" in auth_special and "wb-sourcefile-preview" in auth_special, \
            "logged-in internal PDF preview missing"
        assert "wb-sourcefile-open" in auth_special and 'target="_blank"' in auth_special, \
            "logged-in Special:SourceFile missing the open-in-new-tab link"
        assert "wb-sourcefile-open" not in anon_special, \
            "anonymous Special:SourceFile must not render the open-in-new-tab link"
        assert "name='wpaccept'" not in auth_special and 'name="wpaccept"' not in auth_special, \
            "internal download must not require licence acceptance"
        # [[File:]] parse is user-dependent: anon → placeholder, logged-in → image.
        anon_parse = api_call(anon_op, api, {
            "action": "parse", "title": "Main Page",
            "text": f"[[File:{internal_file_title[5:]}]]", "format": "json"})
        anon_parse_html = anon_parse.get("parse", {}).get("text", {}).get("*", "")
        if "wb-internal-file-placeholder" not in anon_parse_html:
            print("DEBUG internal_file_title:", internal_file_title)
            print("DEBUG anon_parse:", json.dumps(anon_parse)[:2500])
        assert "wb-internal-file-placeholder" in anon_parse_html and \
            "Unfortunately, due to copyright restrictions" in anon_parse_html, \
            "anonymous [[File:]] did not render the internal-file placeholder"
        auth_parse = api_call(op, api, {
            "action": "parse", "title": "Main Page",
            "text": f"[[File:{internal_file_title[5:]}]]", "format": "json"})
        auth_parse_html = auth_parse.get("parse", {}).get("text", {}).get("*", "")
        assert "wb-internal-file-placeholder" not in auth_parse_html, \
            "logged-in [[File:]] must render the image, not the placeholder"
        print(f"[ok] internal-use file -> {internal_book}: internal category + "
              f"All rights reserved; anon message on File:/Special:SourceFile/[[File:]]; "
              f"logged-in preview; UpdateSource checkbox present")

        # The real byte gate is nginx (production). The CI stack runs Apache,
        # which serves /images/ directly, so this check is opt-in.
        if args.media_gate:
            ii = api_call(op, api, {"action": "query", "titles": internal_file_title,
                                    "prop": "imageinfo", "iiprop": "url", "format": "json"})
            ii_pages = list(ii.get("query", {}).get("pages", {}).values())
            media_url = (ii_pages[0].get("imageinfo", [{}])[0] or {}).get("url") if ii_pages else ""
            assert media_url, f"{internal_file_title} has no media URL"
            anon_status, anon_body = fetch_response(anon_op, media_url)
            assert anon_status == 403 and "Unfortunately, due to copyright restrictions" in anon_body, \
                f"anonymous internal-media request was not refused with the copyright message " \
                f"(status={anon_status})"
            auth_status, _ = fetch_response(op, media_url)
            assert auth_status == 200, \
                f"logged-in internal-media request was not allowed by the nginx gate " \
                f"(status={auth_status})"
            print(f"[ok] internal-media gate: anonymous 403 + message / logged-in 200 ({media_url})")

        # 2h6. Entity descriptions up to 2000 chars (issue follow-up): the
        #     term-store column was widened (VARBINARY(2000)) and the
        #     validator raised ($wgWBRepoSettings['string-limits']['multilang']
        #     ['length']) — a description longer than Wikibase's default 250
        #     must save via the API and read back intact.
        long_desc = "Page-flow E2E long description " + "x" * 300
        csrf = api_call(op, api, {"action": "query", "meta": "tokens", "format": "json"})
        desc_token = csrf["query"]["tokens"]["csrftoken"]
        desc_item = api_call(op, api, {
            "action": "wbeditentity", "new": "item",
            "data": json.dumps({
                "labels": {"en": {"language": "en", "value": f"Page-flow E2E desc {int(time.time())}"}},
                "descriptions": {"en": {"language": "en", "value": long_desc}},
            }),
            "token": desc_token, "format": "json",
        }, post=True)
        assert "entity" in desc_item, f"long-description item creation failed: {desc_item}"
        desc_qid = desc_item["entity"]["id"]
        desc_read = api_call(op, api, {"action": "wbgetentities", "ids": desc_qid,
                                       "props": "descriptions", "format": "json"})
        assert desc_read["entities"][desc_qid]["descriptions"]["en"]["value"] == long_desc, \
            "long description not persisted intact"
        print(f"[ok] entity descriptions up to 2000 chars: {desc_qid} saved "
              f"a {len(long_desc)}-char description")

        # 2i. AddSource/book manual autofill (issue #35): title + entity-mode
        #     author search -> the tokenised manual link prefills title and
        #     authors.
        book_autofill_title = f"Page-flow E2E book autofill {int(time.time())}"
        book_autofill = track(flow_source_book_manual_autofill(
            op, base, api, book_autofill_title, person))
        claims, label = entity_claims(op, api, book_autofill)
        # The AddSource label convention: the class disambiguation suffix
        # (" (Book)") is appended at creation.
        assert label == book_autofill_title + " (Book)", \
            f"{book_autofill} label mismatch ({label!r})"
        print(f"[ok] AddSource/book manual autofill -> {book_autofill}: "
              f"title + author carried from the search, label suffixed (Book)")

        # 2i1. Free-text author autofill-confirm (autofill-confirm-update):
        #     a NAME author search fuzzy-matches an existing person item —
        #     the manual form prefills wpauthors with the Q-id AND renders
        #     the .wb-entity-confirm banner.
        author_confirm_title = f"Page-flow E2E book author-confirm {int(time.time())}"
        author_confirm_qid, matched_author = flow_source_manual_author_confirm(
            op, base, api, author_confirm_title, "Ada Lovelace")
        track(author_confirm_qid)
        print(f"[ok] AddSource/book free-text author -> {author_confirm_qid}: "
              f"fuzzy-matched {matched_author} + confirmation banner")

        # 2i2. Source update flow (autofill-confirm-update):
        #     Special:UpdateSource/<qid> prefills the book's review fields
        #     and updates the description; the title/authors survive.
        flow_update_button(op, base, book_autofill, "UpdateSource")
        new_book_description = f"Updated source by the update-flow E2E {int(time.time())}"
        flow_update_source(op, base, api, book_autofill, new_book_description)
        claims, label = entity_claims(op, api, book_autofill)
        # The update keeps the stored label as-is (the suffix is a
        # creation-time convention — it stays because it is already part of
        # the label).
        assert label == book_autofill_title + " (Book)", \
            f"{book_autofill} label changed by the update"
        assert entity_descriptions(op, api, book_autofill) == new_book_description, \
            f"{book_autofill} description not updated"
        assert first_value(claims, resolve("attributed to", "property")) is not None, \
            f"{book_autofill} authors lost by the update"
        print(f"[ok] Special:UpdateSource/{book_autofill}: description updated, "
              f"title + authors preserved")

        # 2j. Class picker (issue follow-up): the manual checkbox is gone;
        #     picking a class routes to its class-scoped first step.
        manual_pick_url = flow_source_picker_route(op, base)
        print(f"[ok] AddSource picker -> {manual_pick_url.rsplit('/wiki/', 1)[-1]}")

        # 2j1. Webpage → website parent inference (add-flow round + host-match
        #     follow-up): the site root of the entered webpage URL is
        #     auto-matched against website-class items — asserted against the
        #     LIVE state: a URL-host record → the parent is AUTO-ASSIGNED
        #     silently (no banner); only a name match → prefilled +
        #     confirmation banner; no record → the "No record found for
        #     <root>" hint. The created webpage carries the `part of`
        #     statement.
        flow_source_webpage_parent_hint(op, base, api)
        print("[ok] AddSource/webpage parent inference: hint / banner / silent "
              "host auto-assign rendered on the manual form")
        webpage_child, webpage_parent = \
            flow_source_webpage_parent_match(op, base, api, person)
        track(webpage_child)
        claims, label = entity_claims(op, api, webpage_child)
        assert first_value(claims, part_of_prop) == webpage_parent, \
            f"{webpage_child} part-of != inferred website {webpage_parent} " \
            f"({first_value(claims, part_of_prop)})"
        # The webpage label carries its own class suffix (the label
        # convention) — " (Webpage)", distinct from the parent's " (Website)".
        assert label.endswith(" (Webpage)"), \
            f"{webpage_child} label without the (Webpage) suffix ({label!r})"
        print(f"[ok] AddSource/webpage parent inference -> {webpage_child}: "
              f"parent prefilled + confirmed, part-of -> {webpage_parent}, "
              f"label suffixed (Webpage)")

        # 2j1a. Webpage parent inference on a SUBDOMAIN (the ancestor-domain
        #     follow-up): the recorded website's host is the PARENT of the
        #     page's host ("univ-lorraine.fr" of "scifa.univ-lorraine.fr"),
        #     so a webpage under a subdomain of a recorded website
        #     auto-assigns it too — no exact-host record needed. The page
        #     URL is a NON-resolving subdomain of the dogfood website host
        #     (scifa.example.org): the host match is pure WDQS, independent
        #     of any fetch, so the flow is deterministic on both stacks.
        subdomain_child, subdomain_parent = \
            flow_source_webpage_parent_subdomain(op, base, api, person)
        track(subdomain_child)
        claims, _ = entity_claims(op, api, subdomain_child)
        assert first_value(claims, part_of_prop) == subdomain_parent, \
            f"{subdomain_child} part-of != ancestor-inferred website " \
            f"{subdomain_parent} ({first_value(claims, part_of_prop)})"
        print(f"[ok] AddSource/webpage subdomain parent inference -> "
              f"{subdomain_child}: scifa-style subdomain auto-assigned "
              f"part-of -> {subdomain_parent} (ancestor host match)")

        # 2j1b. The Source: page "Copy internal citation" button wiring
        #     (sourcecite): the created webpage's Source: page must carry
        #     the wbInternalCiteItem config + load the sourcecite module.
        r = api_call(op, api, {"action": "wbgetentities", "ids": subdomain_child,
                               "props": "sitelinks", "format": "json"})
        sitelinks = r.get("entities", {}).get(subdomain_child, {}).get("sitelinks", {})
        webpage_page = next((sl.get("title") for sl in sitelinks.values()
                             if sl.get("site") == "wikibase"), None)
        if not webpage_page:
            raise FlowError(f"{subdomain_child} has no wikibase sitelink — "
                            f"cannot check the Source: page cite wiring")
        flow_source_cite_button(op, base, webpage_page, subdomain_child)
        flow_classic_page_toolbar(op, base, webpage_page, subdomain_child,
                                  "UpdateSource", expect_source_cite=True)
        flow_item_page_mention(op, base, webpage_page, subdomain_child)

        # 2j1c. The Item: page of a source-class item ALSO carries the
        #     "Copy internal citation" wiring (not only its Source: classic
        #     page — source items without a classic page, e.g. bookExcerpt,
        #     need it on the item page).
        flow_item_source_cite_button(op, base, subdomain_child)

        # 2k. Website URL-first flow (issue follow-up): the first page is a
        #     URL entry; the fetched metadata prefills the manual form.
        website_url_item = track(flow_source_url_entry(
            op, base, api, "website", "https://example.org/e2e", person))
        claims, _ = entity_claims(op, api, website_url_item)
        assert first_value(claims, instance_of) == website_class, \
            f"{website_url_item} instance-of != website ({first_value(claims, instance_of)})"
        print(f"[ok] AddSource/website URL entry -> {website_url_item}: "
              f"metadata autofill + website class")

        # 2l. Scholarly-article single-form review step: the review form
        #     carries the abstract cloner (language + text + provenance),
        #     keywords + provenance and the Fetch abstract button; submitting
        #     creates directly (no content step). The Source: page carries the
        #     Abstract (parser function) + Key words sections. A DIFFERENT
        #     DOI than flow 2a so create-or-skip creates a fresh item+page.
        content_access_license = create_api_item(
            op, api, f"Page-flow E2E content license {int(time.time())}")
        article_item = track(flow_source_content_step(
            op, base, api, "10.1038/35057062", person, content_access_license))
        claims, _ = entity_claims(op, api, article_item)
        assert first_value(claims, resolve("license", "property")) == content_access_license, \
            f"{article_item} access license statement missing after the review step"
        file_val = first_value(claims, resolve("file", "property"))
        assert file_val and "File:" in str(file_val), \
            f"{article_item} access file statement missing after the review step ({file_val!r})"
        flow_sourceabstract_api(op, api, "10.1038/35057062")
        print(f"[ok] AddSource/scholarlyArticle review step -> {article_item}: "
              f"abstract cloner + keywords on the main form + fetch-abstract API")

        # 2l-bis. Page-prose fields on the main form (no content step) +
        #        API/MCP page-prose parity.
        track(flow_source_manual_abstract_cloner(op, base, api))
        track(flow_source_manual_prose_step(
            op, base, api, "book", "wpsummary", "Summary",
            "E2E manual summary text."))
        track(flow_addsource_api_prose(
            op, base, api, "scholarly-article", {"abstract": "E2E API abstract."},
            "Abstract", "E2E API abstract."))
        track(flow_addsource_api_prose(
            op, base, api, "book", {"bookSummary": "E2E API summary."},
            "Summary", "E2E API summary."))
        track(flow_addsource_api_prose(
            op, base, api, "scholarly-article",
            {"keywords": "api, keywords", "keywordsProvenance": "openalex"},
            "Key words", "api, keywords"))
        print("[ok] AddSource abstract/keywords: single manual form + API page-prose parity")

        # 2m. Special:AddFictionalCharacter (issue follow-up): Wikidata
        #     search; label auto-generates with the "(fictional character)"
        #     suffix; class fixed to the fictional-character class.
        character_class = resolve("fictional character", "item")
        character = track(flow_fictional_character(op, base, api))
        claims, label = entity_claims(op, api, character)
        assert first_value(claims, instance_of) == character_class, \
            f"{character} instance-of != fictional character ({first_value(claims, instance_of)})"
        assert "(fictional character)" in label, \
            f"{character} label not auto-generated with the suffix ({label!r})"
        print(f"[ok] AddFictionalCharacter -> {character} ({label[:60]}…): "
              f"fictional-character class + autogen label")

        # 3. AddCollective — harvest class hints; instance-of must be an agent class
        collective = track(flow_collective(op, base, api, args.collective))
        claims, label = entity_claims(op, api, collective)
        assert first_value(claims, instance_of) in agent_classes, \
            f"{collective} instance-of not an agent class ({first_value(claims, instance_of)})"
        assert first_value(claims, wikidata_id_prop), f"{collective} missing Wikidata ID"
        # Description-as-placeholder: a collective carries no fetched page
        # content, so its page shows the item description as == Overview ==
        # (when the item has one) instead of a template-only page.
        collective_desc = entity_descriptions(op, api, collective)
        collective_page = page_wikitext(op, api, f"Collective:{label}")
        if collective_desc:
            assert "== Overview ==" in collective_page and collective_desc in collective_page, \
                f"Collective:{label} missing the description placeholder: {collective_page[:200]!r}"
        else:
            assert "== Overview ==" not in collective_page, \
                f"Collective:{label} has an Overview without a description: {collective_page[:200]!r}"
        print(f"[ok] AddCollective -> {collective} ({label}): agent class + Wikidata ID, "
              f"description placeholder on the page")

        # 3a0. The AddCollective class select (2026-09 UX batch): human
        #     labels (not raw camelCase keys) sorted alphabetically, with the
        #     intergovernmental organization class available (issue report).
        intergov_class = resolve("intergovernmental organization", "item")
        _, body = page_get(op, base, "/wiki/Special:AddCollective/manual")
        if intergov_class not in body:
            raise FlowError(f"AddCollective class select lacks the intergovernmental "
                            f"organization class ({intergov_class!r})")
        if "intergovernmentalOrganization" in body:
            raise FlowError("AddCollective class select still shows the raw option key "
                            "(human-label regression)")
        class_labels = oo_select_option_labels(body, "mw-input-wpclass")
        if "Intergovernmental organization" not in class_labels:
            raise FlowError(f"AddCollective class select lacks the human label "
                            f"'Intergovernmental organization': {class_labels}")
        if class_labels != sorted(class_labels, key=str.casefold):
            raise FlowError(f"AddCollective class select not alphabetical: {class_labels}")
        print(f"[ok] AddCollective class select: {len(class_labels)} human labels, "
              f"alphabetical (intergovernmental organization available)")

        # 3a. AddCollective manual — the optional "Parent organization"
        #     entity field (issue follow-up): a referenced item lands as a
        #     `parent organization` statement; an empty field writes none.
        #     The class chosen on the form (a NON-default agent class) must
        #     be the item's instance-of — the service fell back to
        #     `organization` because the form's `class` value never reached
        #     the semantic flow (the Q2019 report).
        parent_org_qid = create_api_item(op, api, f"Page-flow E2E parent org {int(time.time())}")
        governmental_agency_class = resolve("governmental agency", "item")
        collective_manual_label = f"Page-flow E2E collective {int(time.time())}"
        collective_manual = track(flow_manual(op, base, api, "AddCollective",
                                              collective_manual_label,
                                              governmental_agency_class,
                                              {"wpparentOrganization": parent_org_qid,
                                               "wpwebsite": "https://example.org/collective"}))
        claims, _ = entity_claims(op, api, collective_manual)
        assert first_value(claims, instance_of) == governmental_agency_class, \
            f"{collective_manual} instance-of is not the chosen class " \
            f"({first_value(claims, instance_of)} != {governmental_agency_class}) — " \
            f"the chosen AddCollective class was discarded"
        assert first_value(claims, resolve("parent organization", "property")) == parent_org_qid, \
            f"{collective_manual} parent-organization statement missing or wrong " \
            f"({first_value(claims, resolve('parent organization', 'property'))})"
        assert first_value(claims, official_website_prop) == "https://example.org/collective", \
            f"{collective_manual} official-website statement not written " \
            f"({first_value(claims, official_website_prop)})"
        print(f"[ok] AddCollective/manual -> {collective_manual}: chosen government-agency "
              f"class honored + parent organization + official website statements "
              f"({parent_org_qid})")

        # 3a1. AddCollective label language: an entity whose name has no
        #      English form is stored under the chosen term language — the
        #      form's `labelLanguage` must reach the shared semantic flow
        #      (before this feature it was hardcoded to en).
        fr_label = f"Collectif E2E {int(time.time())}"
        collective_fr = track(flow_manual(op, base, api, "AddCollective",
                                          fr_label, governmental_agency_class,
                                          {"wplabelLanguage": "fr"}))
        r = api_call(op, api, {"action": "wbgetentities", "ids": collective_fr,
                               "props": "labels", "format": "json"})
        fr_labels = r.get("entities", {}).get(collective_fr, {}).get("labels", {})
        if set(fr_labels) != {"fr"}:
            raise FlowError(f"AddCollective labelLanguage=fr stored label languages "
                            f"{sorted(fr_labels)} (expected only fr) — the field did "
                            f"not reach the semantic flow")
        if fr_labels.get("fr", {}).get("value") != fr_label:
            raise FlowError(f"AddCollective fr label mismatch: "
                            f"{fr_labels.get('fr', {}).get('value')!r} != {fr_label!r}")
        print(f"[ok] AddCollective labelLanguage=fr -> {collective_fr}: "
              f"label stored only in fr")

        # 3a1b. Printable-version wiring (server side): the namespace +
        #       subpage-parent strip and the module load. The client-side
        #       popup/cover/authors flow is covered by run_wiki_ux_e2e.mjs.
        flow_print_module(op, base, api)
        # 3a1c. Namespace display title: `Source:<page>` → "<page> in Source".
        flow_namespace_title(op, base, api)
        # 3a1d. Archive page: banner markup + archive print cover config.
        flow_archive_print(op, base, api)

        # 3a2. AddCollective logo (issue follow-up): the optional logo
        #     uploads as File:<label>-logo.png (AddSoftware pattern) with a
        #     mandatory license; the image + license statements are written.
        collective_logo_license_qid = create_api_item(
            op, api, f"Page-flow E2E collective logo license {int(time.time())}")
        collective_logo_label = f"Page-flow E2E collective logo {int(time.time())}"
        collective_logo = track(flow_collective_logo(
            op, base, api, collective_logo_label, resolve("organization", "item"),
            collective_logo_license_qid))
        # Semantic-first image model (issue report): the image facts live on
        # the FILE (its image item + File page); the collective carries only
        # the `image` statement, the file name is dash-normalized.
        collective_logo_file = f"File:{dest_file_name(collective_logo_label)}-logo.png"
        r = api_call(op, api, {"action": "query", "titles": collective_logo_file, "format": "json"})
        assert any("missing" not in p for p in r["query"]["pages"].values()), \
            f"{collective_logo_file} was not uploaded (dash-normalized name)"
        image_item_qid = assert_semantic_image_item(
            op, base, api, collective_logo, collective_logo_label, "logo",
            collective_logo_license_qid, "E2E Collective Logo Author", "E2E collective license note")
        image_item_qid = track(image_item_qid)
        # The Collective: page skeleton passes the logo to the infobox (the
        # AddSoftware/FOSS pattern — upload-ux batch).
        _, raw = page_get(op, base, "/wiki/" + urllib.parse.quote(
            f"Collective:{collective_logo_label}") + "?action=raw")
        assert f"logo=[[File:{dest_file_name(collective_logo_label)}-logo.png" in raw, \
            f"Collective:{collective_logo_label} skeleton does not pass the logo to the infobox; raw: {raw[:200]!r}"
        # The infobox image cell renders from the ITEM's image statement
        # ({{#item-image:}} — upload-ux follow-up): the statement-driven
        # cell, so pages whose skeleton predates the logo param still show
        # the image. This is the production report's exact regression.
        flow_item_image_renders(op, base, api, collective_logo, "-logo.png")
        created_pages.append(collective_logo_file)
        print(f"[ok] AddCollective/manual (logo) -> {collective_logo}: "
              f"{collective_logo_file} (dash-normalized) + image item {image_item_qid} "
              f"(license/attribution on the file, not the collective), "
              f"infobox logo on Collective:{collective_logo_label}")

        # 3a3. AddCollective/manual + mode=existing (upload-ux batch): the
        #     logo is REUSED from the file uploaded in 3a2 — no new upload,
        #     the image statement points at the same File: page and the
        #     infobox param carries it. Also asserts Special:UpdateCollective
        #     renders the "(replacing existing)" include wording.
        collective_reuse_label = f"Page-flow E2E collective reuse {int(time.time())}"
        collective_reuse = track(flow_collective_logo_reuse(
            op, base, api, collective_reuse_label, resolve("organization", "item"),
            collective_logo_license_qid, f"File:{dest_file_name(collective_logo_label)}-logo.png"))
        claims, _ = entity_claims(op, api, collective_reuse)
        reuse_image_url = str(first_value(claims, resolve("image", "property")))
        assert dest_file_name(collective_logo_label) + "-logo.png" in reuse_image_url, \
            f"{collective_reuse} image statement does not reference the REUSED file " \
            f"({reuse_image_url!r})"
        # Reuse-existing (issue report): the reused file already carries its
        # license/author/license-info — the entity must NOT gain them (the
        # posted license/author values are ignored in existing mode).
        assert first_value(claims, resolve("license", "property")) is None, \
            f"{collective_reuse} must NOT gain a license statement in reuse mode"
        assert first_value(claims, author_name_prop_id(op, api)) is None, \
            f"{collective_reuse} must NOT gain an image-author statement in reuse mode"
        assert first_value(claims, resolve("additional license information", "property")) is None, \
            f"{collective_reuse} must NOT gain an additional-license-info statement in reuse mode"
        # No second File page was created for the reuse label.
        r = api_call(op, api, {"action": "query",
                               "titles": f"File:{dest_file_name(collective_reuse_label)}-logo.png", "format": "json"})
        assert all("missing" in p for p in r["query"]["pages"].values()), \
            f"mode=existing created a NEW File page for the reuse label"
        _, raw = page_get(op, base, "/wiki/" + urllib.parse.quote(
            f"Collective:{collective_reuse_label}") + "?action=raw")
        assert f"logo=[[File:{dest_file_name(collective_logo_label)}-logo.png" in raw, \
            f"Collective:{collective_reuse_label} infobox does not carry the reused logo"
        print(f"[ok] AddCollective/manual (mode=existing) -> {collective_reuse}: "
              f"reused File:{dest_file_name(collective_logo_label)}-logo.png, no new upload, "
              f"no license required")

        # 3a4. Special:UpdateCollective (upload-ux batch): the update page
        #     renders the "(replacing existing)" logo toggle wording.
        url, body = page_get(op, base, f"/wiki/Special:UpdateCollective/{collective_reuse}")
        if "wpimageEntries" not in body or "wb-media-editor" not in body:
            raise FlowError(f"UpdateCollective/{collective_reuse} missing the multi-image editor")

        # 3b. Manual-entry fallback (issue #12): Special:AddPerson/manual
        #     creates from blank, no external record, no import reference.
        manual_label = f"Manual E2E person {int(time.time())}"
        manual = track(flow_manual(op, base, api, "AddPerson", manual_label, person_class))
        claims, label = entity_claims(op, api, manual)
        assert first_value(claims, instance_of) == person_class, \
            f"{manual} instance-of != person ({first_value(claims, instance_of)})"
        assert label == manual_label, f"{manual} label mismatch ({label!r})"
        assert first_value(claims, wikidata_id_prop) is None, \
            f"{manual} must not carry authority IDs (manual entry)"
        print(f"[ok] AddPerson/manual -> {manual}: created from blank, no import reference")

        # 3c. Special:AddSoftware — search -> select -> review -> create:
        #     item + FOSS:<Name> page + sitelink in one flow (issue #26).
        license_item = resolve("CC BY-SA 4.0", "item")  # preseed FOSS license
        foss_class = resolve("free and open-source software", "item")
        official_website = resolve("official website", "property")
        software_qid, foss_page = flow_software(op, base, api, args.software, license_item)
        software = track(software_qid)
        claims, label = entity_claims(op, api, software)
        assert first_value(claims, instance_of) == foss_class, \
            f"{software} instance-of != free and open-source software ({first_value(claims, instance_of)})"
        assert first_value(claims, wikidata_id_prop), f"{software} missing Wikidata ID"
        # The page carries the {{FOSS}} skeleton (raw content check). The
        # template may be invoked WITH a logo parameter on hand-edited pages
        # ({{FOSS|logo=…}} — create-or-skip reuses such pages) — the check is
        # a transclusion check, not an exact-skeleton match.
        _, raw = page_get(op, base, "/wiki/" + urllib.parse.quote(foss_page.replace(" ", "_")) + "?action=raw")
        assert re.search(r"\{\{FOSS(?:\|[^}]*)?\}\}", raw), \
            f"{foss_page} does not transclude {{FOSS}}"
        # The item is sitelinked to the FOSS page (site id 'wikibase';
        # sitelink page names are stored with spaces, per the repo store).
        r = api_call(op, api, {"action": "wbgetentities", "ids": software,
                               "props": "sitelinks", "format": "json"})
        sitelinks = r.get("entities", {}).get(software, {}).get("sitelinks", {})
        if not any(sl.get("site") == "wikibase" and sl.get("title") == foss_page
                   for sl in sitelinks.values()):
            raise FlowError(f"{software} missing wikibase sitelink to {foss_page}; "
                            f"actual sitelinks: {json.dumps(sitelinks)}")
        # Volatile facts come from the harvest — present for Flameshot, but
        # only a warning (not a failure) when the authority lacks them.
        website = first_value(claims, official_website)
        print(f"[ok] AddSoftware -> {software} ({label}): FOSS class + Wikidata ID, "
              f"page {foss_page}, sitelinked" + (f", website={website}" if website else ", no harvested website"))
        if software in created:  # only delete pages this run actually created
            created_pages.append(foss_page)

        # 3d. AddSoftware/manual + multi-value entity fields (follow-up):
        #     the manual path always creates a FRESH item (create-or-skip
        #     cannot reuse a timestamped label), so it deterministically
        #     exercises multi-value: two item ids in the 'has use' field
        #     must produce one statement PER id on the created item.
        has_use = resolve("has use", "property")
        software_manual_label = f"Page-flow E2E software {int(time.time())}"
        software_manual, foss_manual_page = flow_software_manual(
            op, base, api, software_manual_label, foss_class, license_item,
            extra_fields={"wphasUse": f"{foss_class}, {person}"})
        software_manual = track(software_manual)
        claims, _ = entity_claims(op, api, software_manual)
        has_use_statements = claims.get(has_use, [])
        assert len(has_use_statements) == 2, \
            f"{software_manual} expected 2 has-use statements for two item ids, " \
            f"got {len(has_use_statements)}"
        print(f"[ok] AddSoftware/manual -> {software_manual}: multi-value has-use "
              f"({len(has_use_statements)} statements)")
        if software_manual in created:
            created_pages.append(foss_manual_page)

        # 3d2. UpdateSoftware prefill (issue report): the entity comboboxes
        #      (developer/…) and the programming-language lexer must be
        #      prefilled from the item's statements. They rendered EMPTY
        #      before — the entity fields had no default and the lexer read
        #      the wrong config map.
        prefill_label = f"Page-flow E2E prefill software {int(time.time())}"
        software_prefill, software_prefill_page = flow_software_manual(
            op, base, api, prefill_label, foss_class, license_item,
            extra_fields={"wpdeveloper": person, "wpprogrammingLanguage": "python"})
        software_prefill = track(software_prefill)
        if software_prefill in created:
            created_pages.append(software_prefill_page)
        flow_update_software_prefill(op, base, software_prefill, person, "python")

        # 3d3. Special:NewItem auto-creates a Main-namespace sitelinked page
        #      (label as title, normalized: "|" becomes "-" and a
        #      LOWERCASE-initial label is capitalized — the Q1862 fix).
        #      Exercises the NewItem hook, the title normalization AND the
        #      reverse hook (which must not create a second item).
        newitem_label = f"page-flow E2E NewItem | {int(time.time())}"
        newitem_qid, newitem_page = flow_newitem_main_page(op, base, api, newitem_label)
        track(newitem_qid)
        if newitem_qid in created:
            created_pages.append(newitem_page)

        # 3d4. Existing-page behaviour (issue report): when the classic page
        #      already exists, Special:NewItem SITELINKS the item to it, and
        #      the Add* browser flows route through a confirmation panel
        #      (never link silently).
        existing_label = f"Page-flow E2E existing {int(time.time())}"
        existing_qid = track(flow_newitem_existing_page(op, base, api, existing_label))
        if existing_qid in created:
            created_pages.append(existing_label)
        confirm_qid, confirm_page = flow_existing_page_link_confirm(op, base, api, person_class)
        track(confirm_qid)
        if confirm_qid in created:
            created_pages.append(confirm_page)

        # 3d5. A NEW Main-namespace page auto-creates its sitelinked item
        #      (the reverse direction — the Q1862 follow-up).
        pageitem_qid, pageitem_page = flow_main_page_item(op, base, api)
        track(pageitem_qid)
        if pageitem_qid in created:
            created_pages.append(pageitem_page)

        # 3e. AddSoftware/manual + logo upload (issue follow-up + upload
        #     enhancements): a local PNG is uploaded as File:<label>-logo.png
        #     behind the logoInclude toggle, linked from the item via the
        #     image statement, and passed to the FOSS page infobox. The
        #     license is mandatory; the image facts land on the FILE's own
        #     image item + page, never on the FOSS item (semantic-first).
        logo_label = f"Page-flow E2E logo software {int(time.time())}"
        logo_qid, logo_page = flow_software_logo(op, base, api, logo_label, foss_class, license_item)
        logo_qid = track(logo_qid)
        # Upload first (the File: page) — an upload failure aborts the flow
        # with the server-side reason; only then check the statement wiring.
        # The destination name is dash-normalized (issue report).
        logo_file = f"File:{dest_file_name(logo_label)}-logo.png"
        r = api_call(op, api, {"action": "query", "titles": logo_file, "format": "json"})
        assert any("missing" not in p for p in r["query"]["pages"].values()), \
            f"{logo_file} was not uploaded (dash-normalized name)"
        # Semantic-first image model (issue report): the FOSS item carries
        # only the `image` statement; the image facts live on the file's own
        # image item + File page.
        logo_image_item = assert_semantic_image_item(
            op, base, api, logo_qid, logo_label, "logo", license_item,
            "E2E Logo Author", "E2E license note", consumer_license=license_item)
        logo_image_item = track(logo_image_item)
        _, raw = page_get(op, base, "/wiki/" + urllib.parse.quote(logo_page.replace(" ", "_")) + "?action=raw")
        # File DB keys normalize spaces to underscores — match the stored form.
        assert f"logo=[[File:{dest_file_name(logo_label)}-logo.png" in raw, \
            f"{logo_page} skeleton does not pass the logo to the infobox; raw: {raw[:200]!r}"
        # Statement-driven infobox cell ({{#item-image:}}) renders the file
        # even without the skeleton param (upload-ux follow-up).
        flow_item_image_renders(op, base, api, logo_qid, "-logo.png")
        created_pages.append(logo_file)
        # 3e0. The reuse-file combobox's CONTAINS search (action=filesearch,
        #     the filesearch feature): the file just uploaded must be
        #     findable by a MID-NAME FRAGMENT of its title (a substring
        #     inside a token — the wiki's token search cannot match inside
        #     a word, e.g. "astro" in "Astronomy and Astrophysics-logo.svg").
        ts_digits = re.search(r"\d{6,}", logo_label)
        if ts_digits:
            ts_str = ts_digits.group(0)
            fragment = ts_str[len(ts_str) // 2 - 2:len(ts_str) // 2 + 2]
            flow_filesearch_contains(op, api, logo_file, fragment)
            # A LOWERCASE word fragment must also find the file — the page
            # table's collation is case-sensitive on production (a
            # lowercase "space" misses "European_Space_Agency"), the
            # CONTAINS match lowercases both sides.
            flow_filesearch_contains(op, api, logo_file, "page-flow")
        print(f"[ok] AddSoftware/manual (logo) -> {logo_qid}: {logo_file} (dash-normalized) + "
              f"image item {logo_image_item} (license/attribution on the file), "
              f"infobox logo on {logo_page}")
        if logo_qid in created:
            created_pages.append(logo_page)

        # 3e1b. AddSoftware page-kind split (FOSS: vs Software:): the license
        #     decides the default (free/open-source → FOSS:, anything else →
        #     Software:), and the wppageKind radio overrides per create. The
        #     ITEM CLASS follows the page kind — a Software: page never
        #     carries the free and open-source software class.
        nonfree_license = resolve("CC BY-NC 4.0", "item")  # preseed, non-FOSS
        software_class = resolve("software", "item")
        sw_ns_label = f"Page-flow E2E nonfree software {int(time.time())}"
        sw_nonfree, sw_nonfree_page = flow_software_manual_pagekind(
            op, base, api, sw_ns_label, foss_class, nonfree_license,
            "Software", software_class, instance_of)
        sw_nonfree = track(sw_nonfree)
        _, raw = page_get(op, base, "/wiki/" + urllib.parse.quote(
            sw_nonfree_page.replace(" ", "_")) + "?action=raw")
        assert re.search(r"\{\{Software(?:\|[^}]*)?\}\}", raw), \
            f"{sw_nonfree_page} does not transclude {{Software}}"
        if sw_nonfree in created:
            created_pages.append(sw_nonfree_page)
        print(f"[ok] AddSoftware/manual (non-FOSS license) -> {sw_nonfree}: "
              f"Software: page + {software_class} class by license default")

        # 3d4. Unknown license (the Q2721 regression): the checkbox bypasses
        #      the required license and the license-less default must be the
        #      NON-FOSS Software: page + software class, never FOSS.
        sw_unknown_label = f"Page-flow E2E unknown-license software {int(time.time())}"
        sw_unknown, sw_unknown_page = flow_software_manual_unknown_license(
            op, base, api, sw_unknown_label, foss_class, software_class, instance_of)
        sw_unknown = track(sw_unknown)
        if sw_unknown in created:
            created_pages.append(sw_unknown_page)
        print(f"[ok] AddSoftware/manual (unknown license) -> {sw_unknown}: "
              f"Software: page + {software_class} class without a license")

        # Explicit override: a FOSS license, but the user picks the Software
        # page (the radio wins over the license default) — the class follows
        # the page, so the item is NOT free-and-open-source classified.
        sw_override_label = f"Page-flow E2E override software {int(time.time())}"
        sw_override, sw_override_page = flow_software_manual_pagekind(
            op, base, api, sw_override_label, foss_class, license_item,
            "Software", software_class, instance_of,
            page_kind="software")
        sw_override = track(sw_override)
        if sw_override in created:
            created_pages.append(sw_override_page)
        print(f"[ok] AddSoftware/manual (pageKind override) -> {sw_override}: "
              f"Software: page + {software_class} class despite a FOSS license")

        # And the inverse: a non-FOSS license, but the user picks the FOSS page
        # — the class follows the page (FOSS), consistent with the override.
        sw_foss_label = f"Page-flow E2E foss override {int(time.time())}"
        sw_foss_override, sw_foss_override_page = flow_software_manual_pagekind(
            op, base, api, sw_foss_label, foss_class, nonfree_license,
            "FOSS", foss_class, instance_of,
            page_kind="foss")
        sw_foss_override = track(sw_foss_override)
        if sw_foss_override in created:
            created_pages.append(sw_foss_override_page)
        print(f"[ok] AddSoftware/manual (pageKind override) -> {sw_foss_override}: "
              f"FOSS: page + {foss_class} class despite a non-FOSS license")

        # 3e2. AddPerson/manual + portrait (upload enhancements): the
        #     portrait section collapsed behind the toggle, local PNG upload
        #     with the mandatory license + author / license info. Semantic
        #     first: the person carries only the `image` statement.
        person_portrait_label = f"Page-flow E2E portrait {int(time.time())}"
        portrait_qid, portrait_file = flow_person_portrait(op, base, api, person_portrait_label, license_item)
        track(flow_multi_image_editor(
            op, base, api, f"Page-flow E2E multi image {int(time.time())}", license_item))
        portrait_qid = track(portrait_qid)
        portrait_file = f"File:{dest_file_name(person_portrait_label)}-portrait.png"
        r = api_call(op, api, {"action": "query", "titles": portrait_file, "format": "json"})
        assert any("missing" not in p for p in r["query"]["pages"].values()), \
            f"{portrait_file} was not uploaded (dash-normalized name)"
        portrait_image_item = assert_semantic_image_item(
            op, base, api, portrait_qid, person_portrait_label, "portrait", license_item,
            "E2E Portrait Author", "E2E portrait license note")
        portrait_image_item = track(portrait_image_item)
        # The Person: page skeleton passes the portrait to the infobox (the
        # AddSoftware/FOSS pattern — upload-ux batch).
        _, raw = page_get(op, base, "/wiki/" + urllib.parse.quote(
            f"Person:{person_portrait_label}") + "?action=raw")
        assert f"portrait=[[File:{dest_file_name(person_portrait_label)}-portrait.png" in raw, \
            f"Person:{person_portrait_label} skeleton does not pass the portrait to the infobox; raw: {raw[:200]!r}"
        # Statement-driven infobox cell ({{#item-image:}}) renders the file
        # even without the skeleton param (upload-ux follow-up).
        flow_item_image_renders(op, base, api, portrait_qid, "-portrait.png")
        print(f"[ok] AddPerson/manual (portrait) -> {portrait_qid}: {portrait_file} "
              f"(dash-normalized) + image item {portrait_image_item} "
              f"(license/attribution on the file), infobox portrait on Person:{person_portrait_label}")
        if portrait_qid in created:
            created_pages.append(portrait_file)

        # 3e2b. Source-radio preservation on an Add* converted-upload error
        #      (upload fix): the blob fallback's internal file conversion must
        #      not switch the user's source selection on the error re-render.
        flow_media_editor_present(op, base)

        # 3e3. Special:Upload (upload enhancements): the semantic license
        #     combobox + attribution fields + single size note render, and a
        #     real submission creates the sitelinked image item.
        flow_upload_special_form(op, base)
        print("[ok] Special:Upload form: semantic license combobox, author/license-info "
              "fields, single 'Maximum file size' note, validate wiring")
        flow_uploadmeta_module_source(op, base)
        print("[ok] uploadmeta module source: hostname parse (429 fix), 2000-char cap, "
              "dest-name normalization, validate latest-wins + banner dedupe")
        flow_filepage_module_source(op, base)
        flow_clearfields_module_source(op, base)
        flow_mediaopen_module_source(op, base)
        print("[ok] filepage/mediaopen module source: inline copy + open-in-new-tab + upload hand-off "
              "(copy-on-upload, upload-another opener reload)")
        flow_contentlayout_module_source(op, base)
        print("[ok] contentlayout module source: table wrapper/scroll, icon fullscreen, "
              "figure width + tall-figure row")
        flow_mediaviewer_module_source(op, base)
        print("[ok] mediaviewer module source: native fullscreen viewer, right-click attribution "
              "card (native menu preserved), gallery navigation")
        flow_videoshare_module_source(op, base)
        print("[ok] videoshare module source: TMH end card hidden, control-bar share button + dialog")
        flow_selectionlinks_module_source(op, base)
        print("[ok] selectionlinks module source: #wb-sel= payload, toolbar + arrival highlight")
        flow_imageeditor_module_source(op, base)
        print("[ok] imageeditor module source: vendored editor + telemetry-off reachable")
        flow_uploadform_module_source(op, base)
        print("[ok] uploadform module source: file-source gating, empty-field warning, "
              "same-origin fetch submission, inline error + automatic token retry, "
              "stock warning page on a duplicate")
        flow_preview_and_sectionreturn_module_source(op, base)
        print("[ok] contentformpreview + sectionreturn module source: preview by kind with "
              "attributed-to/source, cancel returns to the edited section")
        flow_uploadpaste_module_source(op, base)
        print("[ok] uploadpaste module source: dependency-free document paste/drop intake, "
              "items fallback, explicit file-input enable, pre-parse queue")
        flow_editsessionretry_module_source(op, base)
        print("[ok] editsessionretry module source: same-origin stale-token retry + no-loop marker")
        flow_mentioncontext_module_source(op, base)
        print("[ok] mentioncontext module source: right-click Capitalise first letter")
        flow_themetoggle_module_source(op, base)
        print("[ok] ThemeToggle module source: Vector 2022 sun/moon button + "
              "vector-theme persistence")
        flow_osmsuggest_module_source(op, base)
        print("[ok] osmsuggest module source: Nominatim search + node|way|relation value form")
        flow_entityconfirm_module_source(op, base)
        print("[ok] entityconfirm module source: delegated [Yes]/[No] binding "
              "(autoinfuse banner-node orphaning fix)")
        flow_gadget_module_source(op, base)
        print("[ok] entityactions module source: embed flavour chooser (internal {{#content:}} vs "
              "external iframe)")
        flow_addsource_label_preview(op, base)
        print("[ok] AddSource label preview: manual/review wiring + idempotent suffix module")
        upload_qid = flow_upload_special_item(op, base, api, license_item)
        upload_qid = track(upload_qid)
        print(f"[ok] Special:Upload -> {upload_qid}: image item + statements + "
              f"File-page attribution (item-per-upload)")
        flow_upload_special_source_restore(op, base)

        # 3f. Sitelink tab (issue follow-up): red (needs-set) on a page
        #     without a sitelink, blue (is-set) on the sitelinked FOSS page.
        flow_sitelink_tab(op, base, api, foss_page, software)
        flow_classic_page_toolbar(op, base, foss_page, software,
                                  "UpdateSoftware", expect_source_cite=False)
        flow_item_page_mention(op, base, foss_page, software)

        # 4. v1 content form — Special:AddQuotation with provenance.
        # Unique label per run: create-or-skip would otherwise reuse a stale
        # quotation from an earlier (failed) run and fail the assertions.
        flow_content_label_defaults(op, base)
        flow_attributed_to_scope(op, base, api)
        flow_addmath_preview_wiring(op, base)
        quote_label = f"Page-flow E2E quotation {args.person} {int(time.time())}"
        quotation = track(flow_quotation(op, base, api, quote_label, "An E2E test quotation.", person))
        flow_item_page_no_mention(op, base, quotation)
        claims, label = entity_claims(op, api, quotation)
        assert first_value(claims, instance_of) == quotation_class, \
            f"{quotation} instance-of != quotation content"
        assert first_value(claims, resolve("attributed to", "property")) == person, \
            f"{quotation} attributed-to mismatch"
        assert first_value(claims, resolve("content text", "property")) is not None, \
            f"{quotation} missing content payload"
        print(f"[ok] Special:AddQuotation -> {quotation}: quotation class + payload + attribution")

        # 4a. "Add translation": the cloner field on Special:AddQuotation
        #     stores a monolingual `translation` claim (the Add model) and the
        #     edit form prefills it.
        track(flow_quotation_translation(op, base, api, person))

        # 4b. "Add more" (second submit button): the first submit reopens
        #     the page with the provenance carried over (label reset to the
        #     default prefill, payload empty); the second submit creates the
        #     next item. Both items must carry the same source/author.
        addmore_url = "https://example.org/addmore"
        addmore_a, addmore_b = flow_add_more(op, base, api, person, addmore_url)
        addmore_a = track(addmore_a)
        addmore_b = track(addmore_b)
        for qid in (addmore_a, addmore_b):
            claims, label = entity_claims(op, api, qid)
            assert first_value(claims, resolve("attributed to", "property")) == person, \
                f"{qid} add-more item missing the carried author"
            assert first_value(claims, resolve("source URL", "property")) == addmore_url, \
                f"{qid} add-more item missing the carried source URL"
        print(f"[ok] Special:AddQuotation Add more -> {addmore_a} + {addmore_b}: "
              f"provenance carried over, label/payload reset")

        # 4c. "Edit content" (issue #80): the Item page of a content item
        #     carries the 'Edit content' button (wbUpdateBasicInfoLabel);
        #     Special:UpdateQuotation/<qid> renders the AddQuotation form
        #     prefilled from the item with the payload DECODED (real
        #     multiline — the stored form is backslash-escaped at rest); a
        #     changed label + payload UPDATES the item and the untouched
        #     attribution survives.
        edit_label = f"Page-flow E2E edit-content {int(time.time())}"
        edit_payload = "First line of the quote.\nSecond line, after the break."
        edit_qid = track(flow_quotation(op, base, api, edit_label, edit_payload, person))
        payload_dv = first_value(entity_claims(op, api, edit_qid)[0],
                                 resolve("content text", "property"))
        stored = payload_dv.get("text") if isinstance(payload_dv, dict) else str(payload_dv or "")
        if stored != edit_payload.replace("\\", "\\\\").replace("\n", "\\n"):
            raise FlowError(f"{edit_qid} multiline quotation payload not escaped at rest "
                            f"({stored!r})")
        flow_update_content_button(op, base, edit_qid)
        flow_update_content(op, base, api, edit_qid,
                            edit_label + " (revised)",
                            "A revised first line.\nA revised second line.",
                            resolve("content text", "property"),
                            resolve("attributed to", "property"))
        print(f"[ok] Edit content (Special:UpdateQuotation) -> {edit_qid}: "
              f"decoded multiline prefill, label+payload updated, author kept")
        # 4c-bis. "Edit content" launched from the Add* "Add more" popup
        #     (fromaddmore): submit/cancel return to the reopened Add
        #     form, the submit re-opening the popup with the edited item.
        flow_update_content_addmore_return(op, base, edit_qid)
        print(f"[ok] Edit content (from Add-more popup) -> "
              f"AddQuotation?addmore=1&created={edit_qid}")

        # 5. Special:AddMath with the 'describes' subject field (issue
        #    follow-up) + delimiter stripping: a $$…$$-wrapped payload must be
        #    stored as bare TeX (the stored content is what KaTeX renders).
        #    Surrounding whitespace is trimmed first — a pasted payload
        #    commonly carries a leading/trailing blank line (the live-preview
        #    regression: the preview kept the delimiters, the server stripped
        #    them).
        math_label = f"Page-flow E2E math {int(time.time())}"
        math_item = track(flow_math(op, base, api, math_label, "\n$$E = mc^2$$\n", person,
                                    note="E2E math note"))
        claims, label = entity_claims(op, api, math_item)
        note_prop = resolve("note", "property")
        assert first_value(claims, note_prop) == "E2E math note", \
            f"{math_item} note not written on create"
        assert first_value(claims, instance_of) == math_class, \
            f"{math_item} instance-of != mathematical expression"
        assert first_value(claims, describes_prop) == person, \
            f"{math_item} describes mismatch (wanted {person})"
        latex_prop = resolve("LaTeX source", "property")
        assert first_value(claims, latex_prop) == "E = mc^2", \
            f"{math_item} math payload not delimiter-stripped ({first_value(claims, latex_prop)!r})"
        print(f"[ok] Special:AddMath -> {math_item}: math class + describes statement, "
              f"payload delimiter-stripped, note written")
        flow_update_math_clear_note(op, base, api, math_item, note_prop)
        print(f"[ok] Special:UpdateMath/{math_item}: blanked note removed the statement")

        # 5a-bis. "Content as free wikitext" (Special:AddMath checkbox): the
        #     payload is a wikitable stored verbatim (escape-at-rest) plus the
        #     `content is wikitext` marker; the embed parses the table instead
        #     of wrapping the payload in $$…$$.
        wikitext_prop = resolve("content is wikitext", "property")
        wikitext_label = f"Page-flow E2E wikitext math {int(time.time())}"
        wikitext_table = "{| class=\"wikitable\"\n|-\n! x !! y\n|-\n| a || b\n|}"
        wikitext_item = track(flow_math(op, base, api, wikitext_label,
                                        wikitext_table, person, wikitext=True))
        claims, _ = entity_claims(op, api, wikitext_item)
        if first_value(claims, wikitext_prop) != "yes":
            raise FlowError(
                f"{wikitext_item} did not write the content-is-wikitext marker")
        embed = api_call(op, api, {
            "action": "embed", "entity": wikitext_item, "output": "html", "format": "json",
        })
        rendered = (embed.get("embed") or {}).get("html") or ""
        if "wb-embed-math-wikitext" not in rendered or "<table" not in rendered:
            raise FlowError(
                f"{wikitext_item} free-wikitext payload did not render a table: "
                f"{rendered[:300]!r}")
        print(f"[ok] Special:AddMath free wikitext -> {wikitext_item}: "
              f"marker written, table rendered")

        # 5b. Multi-line payloads (issue #6 §8 option A: escape-at-rest,
        #     decode-at-render): a payload with real newlines stores
        #     backslash-escaped (the wiki's string values reject vertical
        #     whitespace) and renders decoded through the embed API.
        math_ml_label = f"Page-flow E2E multiline math {int(time.time())}"
        math_ml = track(flow_math(op, base, api, math_ml_label,
                                  "a^2 + b^2 = c^2\n(by Pythagoras)", person))
        claims, _ = entity_claims(op, api, math_ml)
        stored = first_value(claims, latex_prop)
        assert "\n" not in stored and "\\n" in stored, \
            f"{math_ml} multi-line payload not escaped at rest ({stored!r})"
        embed = api_call(op, api, {
            "action": "embed", "entity": math_ml, "output": "html", "format": "json",
        })
        rendered = (embed.get("embed") or {}).get("html") or ""
        assert "a^2 + b^2 = c^2\n(by Pythagoras)" in rendered and "\\n" not in rendered, \
            f"{math_ml} embed did not decode the stored payload ({rendered!r})"
        print(f"[ok] Special:AddMath multiline -> {math_ml}: stored escaped, rendered decoded")

        # 5c. {{#content:}} expands the decoded payload into REGULAR WIKITEXT
        #     (issue #6 §8): math becomes a plain display-math span ($$…$$)
        #     with NO .wb-embed chrome — the consumer page decides formatting
        #     (the reported broken left border on an inline math span). The
        #     payload is still decoded (real newline, no escape sequences).
        content_page = f"Content decoder E2E {int(time.time())}"
        csrf = api_call(op, api, {"action": "query", "meta": "tokens", "format": "json"})
        token = csrf["query"]["tokens"]["csrftoken"]
        r = api_call(op, api, {
            "action": "edit", "title": content_page,
            "text": f"{{{{#content:{math_ml}}}}}",
            "token": token, "summary": "page-flow E2E scratch (content decoder)",
            "format": "json",
        }, post=True)
        if r.get("edit", {}).get("result") != "Success":
            raise FlowError(f"content-decoder scratch page creation failed: {r!r}")
        try:
            parsed = api_call(op, api, {
                "action": "parse", "page": content_page, "format": "json",
                "formatversion": "2",
            })
            if "error" in parsed:
                raise FlowError(
                    f"content-decoder page render failed: {parsed['error']!r}"
                )
            body = parsed["parse"]["text"]
            if "a^2 + b^2 = c^2" not in body or "(by Pythagoras)" not in body:
                raise FlowError("{{#content:}} did not render the decoded multi-line payload")
            if "a^2 + b^2 = c^2\\n(by Pythagoras)" in body:
                raise FlowError("{{#content:}} rendered the ESCAPED payload")
            if 'wb-embed' in body:
                raise FlowError("{{#content:}} still carries the .wb-embed embed chrome")
            print(f"[ok] {{#content:}} on-wiki decoder -> plain wikitext fragment on {content_page}")
        finally:
            delete_page_and_item(op, api, content_page)

        # 6. Cite-by-QID (issue #24 v1 + #25 v2): {{#cite}} inside <ref>,
        #    {{#citations:}} accumulated + explicit, embed auto-collect.
        #    The dogfood book must be a source-class item with harvested
        #    metadata (seed enrichment) for the self-cite assertions; the
        #    AddSource-created article feeds the embed auto-collect.
        book_class = resolve("book", "item")
        book = resolve("Notes by the Translator", "item")
        claims, label = entity_claims(op, api, book)
        assert first_value(claims, instance_of) == book_class, \
            f"{book} instance-of != book ({first_value(claims, instance_of)}) — dogfood book not source-class"
        quote_dogfood = resolve("The Analytical Engine has no pretensions whatever to originate anything", "item")
        flow_cite_by_qid(op, base, api, book, quote_dogfood, source)

        # 7. Collective-author citation ("Foundation, W." regression): an
        #     author item classified as a collective must render as a CSL
        #     literal name, never a split given/family.
        collective_class = resolve("organization", "item")
        collective_qid, collective_quote_qid, collective_page = \
            flow_cite_collective_author(op, base, api, collective_class)
        collective_qid = track(collective_qid)
        collective_quote_qid = track(collective_quote_qid)
        if collective_page:
            created_pages.append(collective_page)
    finally:
        if not args.keep:
            reason = "page-flow E2E cleanup (run_pages_e2e.py)"
            try:
                token = csrf_token(op, api)
            except Exception as exc:  # noqa: BLE001 — reported after the finally
                token = None
                cleanup_failures.append(f"cleanup token: {exc}")
                print(f"  ! cleanup could not fetch a CSRF token: {exc}")
            if token:
                page_entries = [(page, page) for page in
                                dict.fromkeys(created_pages + CREATED_CLASSIC_PAGES)]
                for failure in delete_titles(op, api, page_entries, token, reason, "page"):
                    cleanup_failures.append(failure)
                    print(f"  ! cleanup failed for {failure}")
                item_entries = [(qid, f"Item:{qid}") for qid in
                                dict.fromkeys(created + CREATED_ITEMS)]
                for failure in delete_titles(op, api, item_entries, token, reason, "item"):
                    cleanup_failures.append(failure)
                    print(f"  ! cleanup failed for {failure}")

    if cleanup_failures:
        raise FlowError(
            f"cleanup incomplete for {len(cleanup_failures)} object(s) — "
            "the next run's pre-flight sweep will retry them"
        )

    print("\nPage-flow E2E: all checks passed.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
