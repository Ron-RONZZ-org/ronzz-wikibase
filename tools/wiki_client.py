"""Reusable wiki API client for agent/human scripts.

Wraps `seed/wikibase_api.WikibaseApi` with the two things every ad-hoc script
otherwise re-derives: where the credentials live, and how to talk to the wiki
beyond `api.php`.

Credentials (never print the values):

- Workstation / opencode: `~/.config/mediawiki-mcp/ronzz-wikibase.json`
  (`SeedBot@MCP`; the same config the mediawiki MCP server uses).
- Server-side seed: `/var/www/wikibase/seed/.seedbot.pass` (user `SeedBot`).
- OWUI writer bot: `/opt/openwebui/config/mediawiki-mcp-writer.json`.

Two hard rules learned the hard way (2026-12):

1. **Bot passwords are API-only.** `action=login` with a bot password sets the
   `wikibase_BPsession` cookie; the web `wikibase_session` stays anonymous. A
   bot therefore cannot open a web Special page (`Special:FindReplace`,
   `Special:ReplaceText`, …) — that needs a human/normal login (Playwright).
   Use this client for API reads/writes and for `action=query` checks.
2. **A bot password can only use rights in its grants.** The session's
   effective rights are the intersection of the user's group rights and the
   password's grant list; a new extension right is unreachable from a bot until
   it belongs to a grant. On this MediaWiki build `extension.json` `Grants` is
   ignored — set `$wgGrantPermissions` in `LocalSettings.php` (and
   `dev/config/Extensions.php`). FindReplace's grants are defined there.

Server-side scripts should point `api_url` at the loopback
`http://127.0.0.1:8081/api.php` (bypasses Cloudflare/mTLS and the public 429);
keep `https://wikibase.ronzz.org` for links.

License: GPL-2.0-or-later
"""

from __future__ import annotations

import json
import sys
import urllib.parse
import urllib.request
from pathlib import Path
from typing import Any, Optional

ROOT = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(ROOT))

from seed.wikibase_api import WikibaseApi  # noqa: E402

DEFAULT_MCP_CONFIG = Path.home() / ".config" / "mediawiki-mcp" / "ronzz-wikibase.json"


class WikiClient(WikibaseApi):
    """A `WikibaseApi` that can load the MCP config and fetch/form web pages."""

    def __init__(
        self,
        api_url: str,
        user: Optional[str] = None,
        password: Optional[str] = None,
        articlepath: str = "/wiki",
        timeout: int = 60,
    ) -> None:
        super().__init__(api_url, user=user, password=password, timeout=timeout)
        self.articlepath = "/" + articlepath.lstrip("/") if articlepath else "/wiki"

    @classmethod
    def from_mcp_config(
        cls,
        wiki: Optional[str] = None,
        config_path: Optional[str] = None,
        api_url: Optional[str] = None,
    ) -> "WikiClient":
        """Build a client from the mediawiki MCP config (default wiki)."""
        path = Path(config_path) if config_path else DEFAULT_MCP_CONFIG
        config = json.loads(path.read_text(encoding="utf-8"))
        key = wiki or config.get("defaultWiki") or next(iter(config["wikis"]))
        entry = config["wikis"][key]
        return cls(
            api_url or entry["server"],
            user=entry.get("username"),
            password=entry.get("password"),
            articlepath=entry.get("articlepath", "/wiki"),
        )

    def _wiki_url(self, path: str) -> str:
        base = self.api_url.rsplit("/api.php", 1)[0]
        return base + self.articlepath.rstrip("/") + "/" + path.lstrip("/")

    def user_rights(self) -> dict[str, Any]:
        """`userinfo` (name, groups, rights) for the logged-in session."""
        data = self._get("action=query&meta=userinfo&uiprop=groups|rights")
        return data["query"]["userinfo"]

    def get_html(self, path: str) -> str:
        """GET a wiki page as HTML (e.g. `Special:FindReplace`). Log in first."""
        req = urllib.request.Request(self._wiki_url(path))
        with self._opener.open(req, timeout=self.timeout) as response:
            return response.read().decode("utf-8", "replace")

    def post_form(self, path: str, fields: dict[str, Any]) -> str:
        """POST an HTML form (doseq-encoded) and return the response HTML."""
        data = urllib.parse.urlencode(fields, doseq=True).encode()
        req = urllib.request.Request(
            self._wiki_url(path),
            data=data,
            headers={"Content-Type": "application/x-www-form-urlencoded"},
        )
        with self._opener.open(req, timeout=self.timeout) as response:
            return response.read().decode("utf-8", "replace")
