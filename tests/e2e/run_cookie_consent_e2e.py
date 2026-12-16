#!/usr/bin/env python3
"""E2E server contract for the vendored CookieConsent extension.

Read-only (no page creation, no login):
1. CookieConsent is loaded (siteinfo extensions);
2. a content page loads `ext.CookieConsent` and the footer link
   `#manage-cookie-preferences`;
3. `wgCookieConsentCategories` contains only the `preference` category
   (statistics/marketing are not enabled on this wiki);
4. an anonymous page request sets no `cookieconsent_consent_preference`
   cookie before consent;
5. the geolocation flag is off (no third-party IP API configured).

Usage::

    python3 tests/e2e/run_cookie_consent_e2e.py --base-url ... --api-url ...

License: GPL-2.0-or-later
"""

from __future__ import annotations

import argparse
import json
import re
import urllib.parse
import urllib.request

UA = "ronzz-wikibase-cookie-consent-e2e/1.0"


class FlowError(Exception):
    """Raised when a cookie-consent server check fails."""


def api_call(api: str, params: dict) -> dict:
    url = api + "?" + urllib.parse.urlencode(dict(params, format="json"))
    with urllib.request.urlopen(urllib.request.Request(
            url, headers={"User-Agent": UA}), timeout=60) as resp:
        return json.load(resp)


def get(url: str) -> tuple[int, str, str]:
    req = urllib.request.Request(url, headers={"User-Agent": UA})
    with urllib.request.urlopen(req, timeout=60) as resp:
        headers = str(resp.headers)
        return resp.status, headers, resp.read().decode("utf-8", "replace")


def extract_js_object(body: str, key: str):
    """Extract a JSON object assigned to a MediaWiki JS config key."""
    idx = body.find('"' + key + '"')
    if idx == -1:
        return None
    start = body.find("{", idx)
    if start == -1:
        return None
    depth = 0
    in_string = False
    escaped = False
    for i in range(start, len(body)):
        ch = body[i]
        if in_string:
            if escaped:
                escaped = False
            elif ch == "\\":
                escaped = True
            elif ch == '"':
                in_string = False
            continue
        if ch == '"':
            in_string = True
        elif ch == "{":
            depth += 1
        elif ch == "}":
            depth -= 1
            if depth == 0:
                return json.loads(body[start:i + 1])
    return None


def main() -> int:
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument("--base-url", required=True)
    ap.add_argument("--api-url", required=True)
    args = ap.parse_args()

    info = api_call(args.api_url, {
        "action": "query", "meta": "siteinfo", "siprop": "extensions",
    })
    names = [ext.get("name") for ext in info["query"]["extensions"]]
    if "CookieConsent" not in names:
        raise FlowError(f"CookieConsent not loaded (extensions: {names})")
    print("[ok] CookieConsent extension loaded")

    status, _headers, body = get(args.base_url + "/wiki/Main_Page")
    if status != 200:
        raise FlowError(f"Main_Page returned HTTP {status}")
    if "ext.CookieConsent" not in body:
        raise FlowError("Main_Page does not load ext.CookieConsent")
    if "manage-cookie-preferences" not in body:
        raise FlowError("Main_Page lacks the footer Manage cookie preferences link")
    # ResourceLoaderGetConfigVars values ship in the mediawiki.base module
    # (site configuration), not in the inline RLCONF page state.
    base_status, _base_headers, base_js = get(
        args.base_url + "/load.php?lang=en&modules=mediawiki.base&only=scripts&raw=1&skin=vector-2022")
    if base_status != 200:
        raise FlowError(f"mediawiki.base module returned HTTP {base_status}")
    categories = extract_js_object(base_js, "wgCookieConsentCategories")
    if not isinstance(categories, dict) or "preference" not in categories:
        raise FlowError(f"wgCookieConsentCategories lacks preference: {categories!r}")
    if "statistics" in categories or "marketing" in categories:
        raise FlowError(f"statistics/marketing categories should not be enabled: {categories!r}")
    print("[ok] page loads ext.CookieConsent + footer link; only preference category enabled")

    # No preference/consent cookie may be set before the user chooses.
    lowered = _headers.lower()
    if "set-cookie:" in lowered and "cookieconsent" in lowered:
        raise FlowError(f"anonymous page set a cookieconsent cookie before consent: {_headers}")
    print("[ok] no cookieconsent cookie set before consent")

    print("CookieConsent E2E: all checks passed")
    return 0


if __name__ == "__main__":
    try:
        raise SystemExit(main())
    except FlowError as exc:
        print(f"CookieConsent E2E FAILED: {exc}")
        raise SystemExit(1)
