"""Offline guard for the E2E suites: no E2E test may introduce a live
internet dependency.

The integration job replays every external fetch from committed fixtures
(extensions/LibreScienceTools/fixtures/fetch/: fetch-fixtures.json for the
extension's ProviderClient/WikipediaContent/Nominatim clients, and
http-fixtures.json for MediaWiki core's HttpRequestFactory — the webpage
metadata fetch and the UploadFromUrl download). An E2E that reaches the live
internet is non-deterministic by construction: a timeout there is a TEST BUG
to fix (record a fixture), never a reason to re-run the job.

This test scans tests/e2e/** for literal http(s) URLs and requires every
host to be on the allowlist below (each entry documents why the literal is
not a live fetch). Adding a new host means editing this allowlist in a
reviewed PR — the review question is always "is this fetched live?".

Run with: python3 -m unittest discover -s tools/tests

License: GPL-2.0-or-later
"""

from __future__ import annotations

import re
import unittest
from pathlib import Path

REPO_ROOT = Path(__file__).resolve().parent.parent.parent
E2E_DIR = REPO_ROOT / "tests" / "e2e"

# host (lowercase, port stripped) -> why a literal reference is not a live fetch
ALLOWED_HOSTS = {
    "librescience.org":
        "production CLI default (never fetched in CI — CI passes explicit --base-url)",
    "query.librescience.org":
        "production SPARQL GUI CLI default (not fetched in CI)",
    "ggb.librescience.org":
        "production GeoGebra player CLI default/docstring (not fetched in CI)",
    "wikibase":
        "the in-stack wiki container host (published port via host-resolver map)",
    "127.0.0.1":
        "in-stack published ports / the dev-only WDQS data endpoint",
    "localhost":
        "in-stack host",
    "example.org":
        "AddSource URL-entry flow literal — the webpage metadata fetch replays "
        "from http-fixtures.json; the other uses are link-text literals",
    "www.example.org":
        "same as example.org (docstring host)",
    "www.w3.org":
        "xmlns namespace URI plus the w3.org PNG whose UploadFromUrl fetch "
        "replays from http-fixtures.json",
    "www.inkscape.org":
        "xmlns namespace URI in an SVG fixture",
    "www.wikidata.org":
        "Wikibase entity URI literal (calendarmodel), not fetched",
    "www.openstreetmap.org":
        "rendered link text (OSM id), not fetched",
    "upload.wikimedia.org":
        "Playwright test value with the API stubbed — no live Wikimedia call",
    "en.wikipedia.org":
        "Playwright test value with the API stubbed — no live Wikimedia call",
    "cdn.jsdelivr.net":
        "string asserted ABSENT from a CSP header, not fetched",
    "www.youtube.com":
        "AddSource YouTube URL-entry literal — the metadata fetch replays "
        "from http-fixtures.json",
    "host":
        "docstring placeholder ('https://host')",
    "scifa":
        "docstring placeholder ('https://scifa<runid>.example.org')",
}

URL_RE = re.compile(r"https?://([A-Za-z0-9._:-]+)")
SCAN_SUFFIXES = (".py", ".mjs", ".sh", ".json")


class E2eOfflineGuardTest(unittest.TestCase):
    def test_no_unallowlisted_external_url_in_e2e_suites(self) -> None:
        violations = []
        files = [
            path for path in sorted(E2E_DIR.rglob("*"))
            if path.is_file() and path.suffix in SCAN_SUFFIXES
        ]
        self.assertGreater(len(files), 20)
        for path in files:
            for lineno, line in enumerate(path.read_text(encoding="utf-8", errors="replace").splitlines(), 1):
                for match in URL_RE.finditer(line):
                    host = match.group(1).split(":")[0].lower().rstrip(".")
                    if host not in ALLOWED_HOSTS:
                        violations.append(
                            f"{path.relative_to(REPO_ROOT)}:{lineno}: "
                            f"external host {host!r} is not on the E2E offline "
                            f"allowlist — an E2E fetch must replay from fixtures "
                            f"(http-fixtures.json / fetch-fixtures.json), not the "
                            f"live internet"
                        )
        self.assertEqual(violations, [], "\n".join(violations))


if __name__ == "__main__":
    unittest.main()
