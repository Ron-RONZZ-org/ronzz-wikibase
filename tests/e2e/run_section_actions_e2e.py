#!/usr/bin/env python3
"""E2E for the classic-page section actions (LibreScienceTools).

Exercises the two custom page actions against a live instance, as a logged-in
editor, as a browser would: GET the rendered form, parse its hidden fields
(the CSRF token, form identifier and the target-section carrier), fill the
known inputs and POST it back.

1. `?action=appendsection` renders core's built-in edit surface (form id
   `editform`, `wpTextbox1`, Summary, Save / Show preview / Show changes) with
   NO "This is a minor edit" checkbox, and its save APPENDS the submitted
   wikitext to the END of the page (no heading added, existing content
   preserved);
2. Show preview and Show changes render the assembled page WITHOUT saving;
3. `?action=appendsection&wbsection=<n>` appends BELOW that section, and — with
   a blank Summary — the revision comment is auto-inferred from the topmost
   heading of the content (`/* Heading */`);
4. `?action=deletesection&section=<n>` shows a confirmation page bearing the
   section's wikitext, and its save removes the whole section;
5. the rendered section `[edit]` link carries the `section` number the
   controls and the actions rely on;
6. the controls + Add section action also load on a non-content classic page
   (the `Help:` namespace), which the pre-change scope excluded;
7. a page using `{{#statement-row:}}` stays parser-cacheable and follows a
   claim add/remove on its sitelinked item on the very next view (the
   post-commit purge deletes the parser-cache entry explicitly);
8. a Category: page carries both the `wbReferenceSnippet`
   (`[[:Category:Foo]]`) and the `wbCategoryTag` (`[[Category:Foo]]`, no
   leading colon) the "Copy category tag" title-toolbar button copies.

Self-cleaning: the scratch pages (and the item the page→item hook may have
auto-created) are deleted on the way out.

Usage::

    python3 tests/e2e/run_section_actions_e2e.py \\
        --base-url https://librescience.org \\
        --api-url https://librescience.org/api.php \\
        --user SeedBot --password-file seed/.seedbot.pass [--keep]

Exit code 0 = all checks passed. Requires an editor account (edit + delete).

License: GPL-2.0-or-later
"""

from __future__ import annotations

import argparse
import http.cookiejar
import json
import re
import time
import urllib.error
import urllib.parse
import urllib.request
from html.parser import HTMLParser

UA = "ronzz-wikibase-section-actions-e2e/1.0"


class FlowError(Exception):
    """Raised when a section-action check fails."""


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


def resolve_label(op, api: str, label: str, entity_type: str) -> str | None:
    """Exact-label resolution (wbsearchentities ranks fuzzy hits first)."""
    wanted = label.strip().lower()
    r = api_call(op, api, {
        "action": "wbsearchentities", "search": label, "language": "en",
        "type": entity_type, "limit": 5, "format": "json",
    })
    for hit in r.get("search", []):
        match = hit.get("match") or {}
        match_text = str(match.get("text", "")).strip().lower()
        if match_text == wanted or str(hit.get("label", "")).strip().lower() == wanted:
            return hit.get("id")
    return None


def page_get(op, base: str, path: str) -> str:
    with op.open(base + path, timeout=90) as resp:
        return resp.read().decode("utf-8", "replace")


def page_wikitext(op, api: str, title: str) -> tuple[str, str]:
    """The latest revision's (content, comment)."""
    r = api_call(op, api, {
        "action": "query", "prop": "revisions", "titles": title,
        "rvprop": "content|comment", "rvslots": "main", "rvlimit": 1, "format": "json",
    })
    pages = r["query"]["pages"]
    page = next(iter(pages.values()))
    if "revisions" not in page:
        raise FlowError(f"no revisions for {title} (page missing?): {r!r}")
    rev = page["revisions"][0]
    content = rev["slots"]["main"].get("*", "") if "slots" in rev else rev.get("*", "")
    return content, rev.get("comment", "")


def create_page(op, api: str, title: str, text: str) -> None:
    token = csrf_token(op, api)
    r = api_call(op, api, {
        "action": "edit", "title": title, "text": text, "token": token, "createonly": 1,
        "summary": "Section E2E scratch (run_section_actions_e2e.py)", "format": "json",
    }, post=True)
    if r.get("edit", {}).get("result") != "Success":
        raise FlowError(f"creation of {title} failed: {r!r}")


def delete_linked_item(op, api: str, title: str, token: str) -> None:
    """Delete the item the page→item hook auto-created for a new Main-namespace
    page (unlink first — the item delete alone only enqueues an async job)."""
    r = api_call(op, api, {"action": "wbgetentities", "sites": "wikibase",
                           "titles": title, "props": "sitelinks", "format": "json"})
    for eid in r.get("entities", {}):
        if eid.startswith("Q"):
            api_call(op, api, {"action": "wbsetsitelink", "id": eid,
                               "linksite": "wikibase", "linktitle": "", "token": token,
                               "summary": "E2E cleanup (page→item unlink)",
                               "format": "json"}, post=True)
            api_call(op, api, {"action": "delete", "title": f"Item:{eid}", "token": token,
                               "reason": "E2E cleanup (page→item)", "format": "json"},
                     post=True)


def delete_page(op, api: str, title: str) -> None:
    token = csrf_token(op, api)
    delete_linked_item(op, api, title, token)
    api_call(op, api, {
        "action": "delete", "title": title, "token": token,
        "reason": "Section E2E cleanup (run_section_actions_e2e.py)", "format": "json",
    }, post=True)


class _FormParser(HTMLParser):
    """Collects every <form>'s action + submittable field defaults."""

    def __init__(self) -> None:
        super().__init__()
        self.forms: list[tuple[str, dict]] = []
        self._action = ""
        self._fields: dict | None = None
        self._textarea: str | None = None

    def handle_starttag(self, tag, attrs):
        a = dict(attrs)
        if tag == "form":
            self._action = a.get("action", "")
            self._fields = {}
            return
        if self._fields is None:
            return
        if tag == "input":
            name = a.get("name")
            if not name:
                return
            if a.get("type") == "checkbox" and "checked" not in a:
                return
            self._fields[name] = a.get("value", "")
        elif tag == "textarea":
            name = a.get("name")
            if name:
                self._fields[name] = ""
                self._textarea = name
        elif tag == "select":
            name = a.get("name")
            if name:
                self._fields.setdefault(name, "")

    def handle_data(self, data):
        if self._fields is not None and self._textarea:
            self._fields[self._textarea] += data

    def handle_endtag(self, tag):
        if tag == "textarea":
            self._textarea = None
        elif tag == "form" and self._fields is not None:
            self.forms.append((self._action, self._fields))
            self._fields = None
            self._action = ""


def find_form(html: str, required_field: str) -> tuple[str, dict]:
    parser = _FormParser()
    parser.feed(html)
    for action, fields in parser.forms:
        if required_field in fields:
            return action, fields
    raise FlowError(f"no form carrying {required_field!r} found on the page")


LAST_FORM_FIELDS: dict = {}


def submit_form(op, base: str, path: str, required_field: str, overrides: dict) -> tuple[str, str]:
    """GET the form, set the known inputs, POST it back (following redirects);
    returns (final_url, body)."""
    global LAST_FORM_FIELDS
    html = page_get(op, base, path)
    action, fields = find_form(html, required_field)
    fields.update(overrides)
    for key in [ k for k, v in fields.items() if v is None ]:
        del fields[key]
    LAST_FORM_FIELDS = fields
    url = urllib.parse.urljoin(base, action)
    req = urllib.request.Request(
        url, data=urllib.parse.urlencode(fields).encode(),
        headers={"User-Agent": UA, "Content-Type": "application/x-www-form-urlencoded"},
    )
    with op.open(req, timeout=90) as resp:
        return resp.geturl(), resp.read().decode("utf-8", "replace")


def response_diagnostic(body: str) -> str:
    """A compact hint about why an edit form did not save."""
    critical = [ "wpEditToken", "wpUltimateParam", "wpSave", "wpPreview", "wpDiff",
                 "wpUnicodeCheck", "wpSection", "wpEdittime", "editRevId", "mode",
                 "wpTextbox1", "wpSummary", "wpAntispam" ]
    posted = { k: (str(LAST_FORM_FIELDS.get(k, "<MISSING>"))[:48]) for k in critical }
    idx = body.find('id="mw-content-text"')
    window = body[idx:idx + 5000] if idx >= 0 else body[:5000]
    plain = re.sub(r"<[^>]+>", " ", window)
    plain = re.sub(r"\s+", " ", plain).strip()
    return f"posted={posted}; content={plain[:1600]!r}"


def section_number(html: str, anchor: str) -> int:
    """The `section=<n>` carried by the [edit] link of the heading with `id`."""
    m = re.search(r'id="%s".*?section=(\d+)' % re.escape(anchor), html, re.S)
    if not m:
        raise FlowError(f"no section [edit] link found for heading id {anchor!r}")
    return int(m.group(1))


def check_initial_controls(op, base: str, title: str) -> None:
    html = page_get(op, base, rendered_path(title))
    n_first = section_number(html, "First")
    n_second = section_number(html, "Second")
    if n_second <= n_first:
        raise FlowError(f"section numbers not increasing: First={n_first}, Second={n_second}")
    if "ext.libreScienceTools.sectionactions" not in html:
        raise FlowError("the section-actions module was not queued")
    if not js_config_string(html, "wbSectionLLMContextUrl"):
        raise FlowError("the page lacks the section LLM-context URL config (wbSectionLLMContextUrl)")
    print(f"[ok] section [edit] links carry increasing section numbers ({n_first}, {n_second})")


def rendered_path(title: str) -> str:
    return "/wiki/" + urllib.parse.quote(title.replace(" ", "_"), safe="/:")


def append_save_fields(text: str, summary: str) -> dict:
    """The POST fields the EditPage-based append editor needs to SAVE.

    `WebRequest::getCheck()` treats PRESENCE as true, so `wpPreview`/`wpDiff`
    must be OMITTED (setting them to '' still forces preview); a None value
    drops the key (see submit_form)."""
    return {
        "wpTextbox1": text,
        "wpSummary": summary,
        "wpPreview": None,
        "wpDiff": None,
    }


def _has_attr(html: str, attr: str, value: str) -> bool:
    """Match attr='value' or attr="value" (core HTML uses double quotes,
    OOUI server-side rendering uses single quotes)."""
    return re.search(r"%s=['\"]%s['\"]" % (attr, re.escape(value)), html) is not None


def assert_edit_parity(html: str) -> None:
    """The append editor is the built-in edit surface, minus minor-edit."""
    present = {
        "form id=editform": _has_attr(html, "id", "editform"),
        "wpTextbox1": _has_attr(html, "name", "wpTextbox1") or _has_attr(html, "id", "wpTextbox1"),
        "wpSummary": _has_attr(html, "name", "wpSummary"),
        "Save button": _has_attr(html, "name", "wpSave"),
        "Show preview button": _has_attr(html, "name", "wpPreview"),
        "Show changes button": _has_attr(html, "name", "wpDiff"),
    }
    missing = [name for name, ok in present.items() if not ok]
    if missing:
        raise FlowError(f"the append editor is missing built-in edit elements: {missing}")
    if _has_attr(html, "name", "wpMinoredit") or _has_attr(html, "id", "wpMinoredit"):
        raise FlowError("the append editor must NOT render the 'minor edit' checkbox (wpMinoredit)")


def scope_expansion_flow(op, api: str, base: str, keep: bool) -> None:
    """The per-section controls + Add section action + page-level toolbar
    load on non-content classic pages (Help:, User:)."""
    stamp = int(time.time())
    help_title = f"Help:Section actions E2E {stamp}"
    user_title = f"User:Section actions E2E {stamp}"
    titles = [help_title, user_title]
    try:
        create_page(op, api, help_title, "Lead.\n\n== Alpha ==\n\nA.")
        html = page_get(op, base, rendered_path(help_title))
        if "wbReferenceSnippet" not in html:
            raise FlowError("section controls did not load on a Help: (non-content) page")
        if "ext.libreScienceTools.sectionactions" not in html:
            raise FlowError("the section-actions module was not queued on a Help: page")
        if "action=appendsection" not in html:
            raise FlowError("the 'Add section' page action is missing on a Help: page")
        if "ext.libreScienceTools.contentpagetoolbar" not in html or "wbCitePage" not in html:
            raise FlowError("the page-level mention/citation toolbar was not queued on a Help: page")

        create_page(op, api, user_title, "Lead.\n\n== Beta ==\n\nB.")
        user_html = page_get(op, base, rendered_path(user_title))
        if "ext.libreScienceTools.sectionactions" not in user_html:
            raise FlowError("the section-actions module was not queued on a User: page")
        if "ext.libreScienceTools.contentpagetoolbar" not in user_html or "wbCitePage" not in user_html:
            raise FlowError("the page-level mention/citation toolbar was not queued on a User: page")
        snippet = js_config_string(user_html, "wbReferenceSnippet")
        if snippet != f"[[{user_title}]]":
            raise FlowError(f"User: page copied {snippet!r}, expected [[{user_title}]]")
        print("[ok] section controls + page-level toolbar load on Help: and User: pages")
    finally:
        if keep:
            print(f"[keep] leaving scratch pages {titles}")
        else:
            for title in titles:
                try:
                    delete_page(op, api, title)
                    print(f"[ok] cleanup: {title} deleted")
                except Exception as exc:  # noqa: BLE001 — best-effort cleanup
                    print(f"[warn] cleanup of {title} failed: {exc}")


def js_config_string(html: str, key: str) -> str | None:
    """The decoded value of a string entry in the page's mw.config block."""
    m = re.search(r'"%s":"((?:[^"\\]|\\.)*)"' % re.escape(key), html)
    if not m:
        return None
    try:
        return json.loads('"' + m.group(1) + '"')
    except json.JSONDecodeError:
        return None


def proper_name_inheritance_flow(op, api: str, base: str, keep: bool) -> None:
    """Category:Proper name is inherited by subpages: a child keeps the
    capital initial when any ancestor is in the hidden category."""
    stamp = int(time.time())
    parent = f"ProperNameParent{stamp}"
    child = parent + "/Child"
    plain_parent = f"SentenceParent{stamp}"
    plain_child = plain_parent + "/Child"
    titles = [parent, child, plain_parent, plain_child]
    try:
        # Idempotently ensure the hidden category exists (the ephemeral CI
        # stack has no wiki_pages content; production already has it).
        token = csrf_token(op, api)
        api_call(op, api, {
            "action": "edit", "title": "Category:Proper name",
            "text": "__HIDDENCAT__", "token": token, "createonly": 1, "format": "json",
        }, post=True)
        create_page(op, api, parent, "[[Category:Proper name]]\n\nParent.")
        create_page(op, api, child, "Child page.")
        html = page_get(op, base, rendered_path(child))
        snippet = js_config_string(html, "wbReferenceSnippet")
        expected = f"[[{child}]]"
        if snippet != expected:
            raise FlowError(
                f"proper-name subpage copied {snippet!r}, expected {expected!r} "
                "(the category must be inherited from the ancestor)")
        print("[ok] Category:Proper name is inherited by a subpage")

        create_page(op, api, plain_parent, "Parent.")
        create_page(op, api, plain_child, "Child page.")
        html = page_get(op, base, rendered_path(plain_child))
        snippet = js_config_string(html, "wbReferenceSnippet")
        expected = f"[[{plain_child[0].lower()}{plain_child[1:]}]]"
        if snippet != expected:
            raise FlowError(
                f"non-proper subpage copied {snippet!r}, expected {expected!r} "
                "(a subpage without a categorised ancestor must stay sentence-cased)")
        print("[ok] a subpage without a Category:Proper name ancestor stays sentence-cased")
    finally:
        if keep:
            print("[keep] leaving the proper-name scratch pages")
        else:
            for title in reversed(titles):
                try:
                    delete_page(op, api, title)
                except Exception as exc:  # noqa: BLE001 — best-effort cleanup
                    print(f"[warn] cleanup of {title} failed: {exc}")


def category_tag_flow(op, api: str, base: str, keep: bool) -> None:
    """Category: pages carry BOTH the internal mention (`[[:Category:Foo]]`)
    and the "Copy category tag" snippet (`[[Category:Foo]]`, no leading
    colon) on the page-level title toolbar."""
    stamp = int(time.time())
    title = f"Category:Category tag E2E {stamp}"
    try:
        create_page(op, api, title, "Scratch category.")
        html = page_get(op, base, rendered_path(title))
        if "ext.libreScienceTools.contentpagetoolbar" not in html:
            raise FlowError("the page-level toolbar was not queued on a Category: page")
        mention = js_config_string(html, "wbReferenceSnippet")
        expected_mention = f"[[:{title}]]"
        if mention != expected_mention:
            raise FlowError(
                f"Category: page mention snippet is {mention!r}, expected {expected_mention!r}")
        tag = js_config_string(html, "wbCategoryTag")
        expected_tag = f"[[{title}]]"
        if tag != expected_tag:
            raise FlowError(
                f"Category: page category tag is {tag!r}, expected {expected_tag!r} "
                "(the category tag must not carry the leading colon)")
        print("[ok] Category: page carries the mention and the no-colon category tag")
    finally:
        if keep:
            print(f"[keep] leaving scratch page {title}")
        else:
            try:
                delete_page(op, api, title)
                print(f"[ok] cleanup: {title} deleted")
            except Exception as exc:  # noqa: BLE001 — best-effort cleanup
                print(f"[warn] cleanup of {title} failed: {exc}")


def section_action_flow(op, api: str, base: str, keep: bool) -> None:
    stamp = int(time.time())
    title = f"Section actions E2E {stamp}"
    lead = "Lead paragraph.\n\n== First ==\n\nOne.\n\n== Second ==\n\nTwo."
    try:
        create_page(op, api, title, lead)
        check_initial_controls(op, base, title)

        # 0. The append editor IS the built-in edit surface (form id editform,
        #    wpTextbox1, Summary, Save/Show preview/Show changes), minus the
        #    "This is a minor edit" checkbox.
        form_html = page_get(op, base, rendered_path(title) + "?action=appendsection")
        assert_edit_parity(form_html)
        print("[ok] the append editor renders the built-in edit surface (no minor-edit checkbox)")

        # 1. Page-end append (?action=appendsection, no target section).
        save_url, save_resp = submit_form(
            op, base, rendered_path(title) + "?action=appendsection", "wpTextbox1",
            append_save_fields("Appended tail.", "E2E tail append"))
        text, _ = page_wikitext(op, api, title)
        if not text.rstrip().endswith("Appended tail."):
            raise FlowError(
                f"page-end append did not land at the end (final url {save_url}):\n"
                f"{text!r}\n{response_diagnostic(save_resp)}")
        if "== First ==" not in text or "== Second ==" not in text:
            raise FlowError(f"page-end append lost existing content:\n{text!r}")
        print("[ok] action=appendsection appends to the page end, preserving content")

        # 1b. The post-save redirect focuses the NEW section: a page-end
        #     append whose block starts with a heading redirects to that
        #     heading's fragment (the append editor keeps core's empty
        #     `section`, so before this fix the redirect had no anchor).
        anchor_url, anchor_resp = submit_form(
            op, base, rendered_path(title) + "?action=appendsection", "wpTextbox1",
            append_save_fields("== Tail section ==\n\nTail body.", "E2E tail section"))
        if not anchor_url.endswith("#Tail_section"):
            raise FlowError(
                "page-end append did not redirect to the new section "
                f"(final url {anchor_url}):\n{response_diagnostic(anchor_resp)}")
        rendered = page_get(op, base, rendered_path(title))
        if 'id="Tail_section"' not in rendered and "id='Tail_section'" not in rendered:
            raise FlowError("the appended heading has no Tail_section id in the rendered page")
        print("[ok] page-end append redirects to the new section (#Tail_section)")

        # 2. Show preview renders ONLY the typed section — never the whole
        #    article — without saving. (The page-level "Add section" action
        #    and the per-heading controls share AppendSectionEditPage.)
        before, _ = page_wikitext(op, api, title)
        _, preview_html = submit_form(
            op, base, rendered_path(title) + "?action=appendsection", "wpTextbox1",
            {"wpTextbox1": "Preview only text.", "wpSummary": "",
             "wpPreview": "1", "wpDiff": None, "wpSave": None})
        if "only a preview" not in preview_html or "Preview only text." not in preview_html:
            raise FlowError("Show preview did not render the typed section")
        for leaked in ("Lead paragraph.", "== First ==", "One.", "== Second ==", "Two."):
            if leaked in preview_html:
                raise FlowError(
                    f"Show preview rendered the whole article (found {leaked!r}); "
                    "it must show only the typed section")
        after, _ = page_wikitext(op, api, title)
        if after != before:
            raise FlowError("Show preview saved the page (it must not)")
        print("[ok] Show preview renders only the typed section, without saving")

        # 3. Show changes renders a diff against the current page.
        _, diff_html = submit_form(
            op, base, rendered_path(title) + "?action=appendsection", "wpTextbox1",
            {"wpTextbox1": "Diff only text.", "wpSummary": "",
             "wpDiff": "1", "wpPreview": None, "wpSave": None})
        if "wikiDiff" not in diff_html or "Diff only text." not in diff_html:
            raise FlowError("Show changes did not render the diff against the current page")
        print("[ok] Show changes renders a diff against the current page")

        # 4. Add section below (?action=appendsection&wbsection=<First>), blank
        #    Summary → auto-inferred `/* Sub */` comment.
        first = section_number(page_get(op, base, rendered_path(title)), "First")
        # The wbsection entry point shares the same preview contract: only
        # the typed block, not the assembled article.
        _, below_preview = submit_form(
            op, base, f"{rendered_path(title)}?action=appendsection&wbsection={first}",
            "wpTextbox1",
            {"wpTextbox1": "Below preview text.", "wpSummary": "",
             "wpPreview": "1", "wpDiff": None, "wpSave": None})
        if "Below preview text." not in below_preview:
            raise FlowError("'Add section below' preview did not render the typed block")
        for leaked in ("Lead paragraph.", "== First ==", "One.", "== Second ==", "Two."):
            if leaked in below_preview:
                raise FlowError(
                    f"'Add section below' preview rendered the whole article (found {leaked!r})")
        print("[ok] 'Add section below' preview renders only the typed block")
        below_url, below_resp = submit_form(
            op, base, f"{rendered_path(title)}?action=appendsection&wbsection={first}",
            "wpTextbox1", append_save_fields("=== Sub ===\n\nSub body.", ""))
        text, comment = page_wikitext(op, api, title)
        sub_at = text.find("=== Sub ===")
        second_at = text.find("== Second ==")
        if sub_at == -1 or second_at == -1 or not sub_at < second_at:
            raise FlowError(
                f"'Add section below' did not insert below First (final url {below_url}):\n"
                f"{text!r}\n{response_diagnostic(below_resp)}")
        if "One." not in text[:sub_at] or "Two." not in text[second_at:]:
            raise FlowError(f"'Add section below' disturbed the surrounding sections:\n{text!r}")
        if comment != "/* Sub */":
            raise FlowError(f"auto-summary comment {comment!r} != '/* Sub */'")
        if not below_url.endswith("#Sub"):
            raise FlowError(
                "'Add section below' did not redirect to the added heading "
                f"(final url {below_url})")
        print("[ok] Add section below inserts below the section + auto-infers the summary")

        # 4b. Add section above (?action=appendsection&wbsection=<First>&wbplacement=above):
        #     inserts the typed block BEFORE the target section heading; the
        #     preview contract stays section-scoped.
        first = section_number(page_get(op, base, rendered_path(title)), "First")
        _, above_preview = submit_form(
            op, base,
            f"{rendered_path(title)}?action=appendsection&wbsection={first}&wbplacement=above",
            "wpTextbox1",
            {"wpTextbox1": "Above preview text.", "wpSummary": "",
             "wpPreview": "1", "wpDiff": None, "wpSave": None})
        if "Above preview text." not in above_preview:
            raise FlowError("'Add section above' preview did not render the typed block")
        for leaked in ("Lead paragraph.", "== First ==", "One.", "=== Sub ==="):
            if leaked in above_preview:
                raise FlowError(
                    f"'Add section above' preview rendered the whole article (found {leaked!r})")
        above_url, above_resp = submit_form(
            op, base,
            f"{rendered_path(title)}?action=appendsection&wbsection={first}&wbplacement=above",
            "wpTextbox1", append_save_fields("=== Above ===\n\nAbove body.", ""))
        text, comment = page_wikitext(op, api, title)
        above_at = text.find("=== Above ===")
        first_at = text.find("== First ==")
        if above_at == -1 or first_at == -1 or not above_at < first_at:
            raise FlowError(
                "'Add section above' did not insert above First "
                f"(final url {above_url}):\n{text!r}\n{response_diagnostic(above_resp)}")
        if "Above body." not in text[above_at:first_at]:
            raise FlowError(f"'Add section above' lost the typed body:\n{text!r}")
        if comment != "/* Above */":
            raise FlowError(f"auto-summary comment {comment!r} != '/* Above */'")
        if not above_url.endswith("#Above"):
            raise FlowError(
                "'Add section above' did not redirect to the added heading "
                f"(final url {above_url})")
        print("[ok] Add section above inserts above the section + auto-infers the summary")

        # 5. Delete section (confirmation page shows the text, save removes it).
        second = section_number(page_get(op, base, rendered_path(title)), "Second")
        confirm = page_get(op, base, f"{rendered_path(title)}?action=deletesection&section={second}")
        if "Two." not in confirm:
            raise FlowError("the delete confirmation page does not show the section's wikitext")
        submit_form(op, base, f"{rendered_path(title)}?action=deletesection&section={second}",
                    "wpsection", {"wpsection": str(second)})
        text, _ = page_wikitext(op, api, title)
        if "== Second ==" in text or "Two." in text:
            raise FlowError(f"'Delete section' left the section behind:\n{text!r}")
        if "== First ==" not in text or "One." not in text:
            raise FlowError(f"'Delete section' removed the wrong section:\n{text!r}")
        print("[ok] action=deletesection removes the whole section, keeps the others")
    finally:
        if keep:
            print(f"[keep] leaving scratch page {title}")
        else:
            try:
                delete_page(op, api, title)
                print(f"[ok] cleanup: {title} deleted")
            except Exception as exc:  # noqa: BLE001 — best-effort cleanup
                print(f"[warn] cleanup of {title} failed: {exc}")


def cited_heading_anchor_flow(op, api: str, base: str, keep: bool) -> None:
    """A heading that carries a <ref> renders `[1]` in its generated id
    (`History[1]`); the automatic anchor must ignore that marker and be
    `History`, so the copy controls link #History."""
    stamp = int(time.time())
    title = f"Cited heading E2E {stamp}"
    try:
        create_page(op, api, title,
                    "Lead.\n\n== History<ref>Note.</ref> ==\n\nBody.\n")
        html = page_get(op, base, rendered_path(title))
        if not _has_attr(html, "id", "History[1]"):
            raise FlowError("the cited heading did not get MediaWiki's History[1] id")
        if not re.search(r'class="wb-section-auto-anchor" id="History"', html):
            raise FlowError(
                "the cited heading has no marker-free automatic anchor History "
                "(the copied fragment would be #History_1)")
        print("[ok] cited heading ids ignore the ref marker (History[1] -> #History)")
    finally:
        if keep:
            print(f"[keep] leaving scratch page {title}")
        else:
            try:
                delete_page(op, api, title)
                print(f"[ok] cleanup: {title} deleted")
            except Exception as exc:  # noqa: BLE001 — best-effort cleanup
                print(f"[warn] cleanup of {title} failed: {exc}")


def statement_row_cache_flow(op, api: str, base: str, keep: bool) -> None:
    """A page using {{#statement-row:}} must stay parser-cacheable while an
    entity save still invalidates it immediately (post-commit purge +
    explicit ParserCache::deleteOptionsKey).

    Creates a scratch Main page whose wikitext uses {{#statement-row:}} on
    its auto-created sitelinked item (PageItemCreator), warms the page, then
    adds and removes a DOI claim through the Wikibase API and asserts on the
    VERY NEXT view that the row appears (add) and disappears (remove) with no
    manual purge. Two cycles run back-to-back so the invalidation is
    exercised within the page_touched 1-second granularity window.
    """
    stamp = int(time.time())
    title = f"Statement row cache E2E {stamp}"
    marker = f"StatementRowCache{stamp}"
    claim_id = None
    try:
        create_page(
            op, api, title,
            '{| class="wikitable"\n{{#statement-row:' + marker + '|DOI}}\n|}',
        )
        # PageItemCreator creates the sitelinked item synchronously on the
        # new Main-namespace save; resolve it through the sitelink store API.
        qid = None
        for _ in range(20):
            r = api_call(op, api, {
                "action": "wbgetentities", "sites": "wikibase", "titles": title,
                "props": "sitelinks", "format": "json",
            })
            for eid in r.get("entities", {}):
                if eid.startswith("Q"):
                    qid = eid
                    break
            if qid:
                break
            time.sleep(0.5)
        if not qid:
            raise FlowError(f"the Main page {title!r} did not get a sitelinked item")
        prop = resolve_label(op, api, "DOI", "property")
        if not prop:
            raise FlowError("vocabulary label not found: DOI")

        html = page_get(op, base, rendered_path(title))
        if marker in html:
            raise FlowError(f"{title}: the statement-row is visible before the claim exists")

        token = csrf_token(op, api)
        for cycle in (1, 2):
            r = api_call(op, api, {
                "action": "wbcreateclaim", "entity": qid, "property": prop,
                "snaktype": "value",
                "value": json.dumps(f"10.0000/e2e-{stamp}-{cycle}"),
                "token": token, "summary": "statement-row cache E2E",
                "format": "json",
            }, post=True)
            claim_id = (r.get("claim") or {}).get("id")
            if not claim_id:
                raise FlowError(f"wbcreateclaim failed for {qid}/{prop}: {r!r}")
            after_add = page_get(op, base, rendered_path(title))
            if marker not in after_add:
                raise FlowError(
                    f"{title}: the statement-row did not appear on the next view after "
                    "the claim was added (post-commit purge did not clear the parser cache)")
            r = api_call(op, api, {
                "action": "wbremoveclaims", "claim": claim_id, "token": token,
                "summary": "statement-row cache E2E cleanup", "format": "json",
            }, post=True)
            if "error" in r:
                raise FlowError(f"wbremoveclaims failed for {claim_id}: {r!r}")
            claim_id = None
            after_remove = page_get(op, base, rendered_path(title))
            if marker in after_remove:
                raise FlowError(
                    f"{title}: the statement-row stayed visible on the next view after "
                    "the claim was removed (parser cache not deleted on the post-commit purge)")
        print("[ok] {{#statement-row:}} row follows claim add/remove on the next view "
              "(parser cache stays enabled + explicit delete)")
    finally:
        if claim_id:
            try:
                api_call(op, api, {
                    "action": "wbremoveclaims", "claim": claim_id,
                    "token": csrf_token(op, api),
                    "summary": "statement-row cache E2E cleanup", "format": "json",
                }, post=True)
            except Exception as exc:  # noqa: BLE001 — best-effort cleanup
                print(f"[warn] cleanup of claim {claim_id} failed: {exc}")
        if keep:
            print(f"[keep] leaving scratch page {title}")
        else:
            try:
                delete_page(op, api, title)
                print(f"[ok] cleanup: {title} deleted")
            except Exception as exc:  # noqa: BLE001 — best-effort cleanup
                print(f"[warn] cleanup of {title} failed: {exc}")


def main() -> int:
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument("--base-url", required=True)
    ap.add_argument("--api-url", required=True)
    ap.add_argument("--user", required=True)
    ap.add_argument("--password-file", required=True)
    ap.add_argument("--keep", action="store_true", help="keep the scratch page")
    args = ap.parse_args()

    with open(args.password_file, encoding="utf-8") as fh:
        password = fh.read().strip()

    op = make_opener(args.base_url)
    login(op, args.api_url, args.user, password)
    section_action_flow(op, args.api_url, args.base_url, args.keep)
    scope_expansion_flow(op, args.api_url, args.base_url, args.keep)
    proper_name_inheritance_flow(op, args.api_url, args.base_url, args.keep)
    category_tag_flow(op, args.api_url, args.base_url, args.keep)
    cited_heading_anchor_flow(op, args.api_url, args.base_url, args.keep)
    statement_row_cache_flow(op, args.api_url, args.base_url, args.keep)
    print("section-actions E2E: all checks passed")
    return 0


if __name__ == "__main__":
    try:
        raise SystemExit(main())
    except FlowError as exc:
        print(f"section-actions E2E FAILED: {exc}")
        raise SystemExit(1)
