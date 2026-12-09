"""Unit tests for tools/wiki_client.py (no network)."""

from __future__ import annotations

import json
import sys
import tempfile
import unittest
from pathlib import Path

TOOLS = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(TOOLS))

import wiki_client  # noqa: E402


class WikiClientConfigTest(unittest.TestCase):
    def test_from_mcp_config_reads_the_default_wiki(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            path = Path(tmp) / "mcp.json"
            path.write_text(
                json.dumps(
                    {
                        "defaultWiki": "example.org",
                        "wikis": {
                            "example.org": {
                                "server": "https://example.org",
                                "articlepath": "/wiki",
                                "username": "Bot@Job",
                                "password": "secret",
                            }
                        },
                    }
                ),
                encoding="utf-8",
            )
            client = wiki_client.WikiClient.from_mcp_config(config_path=str(path))
            self.assertEqual(client.api_url, "https://example.org/api.php")
            self.assertEqual(client.user, "Bot@Job")
            self.assertEqual(client.articlepath, "/wiki")
            self.assertEqual(client._wiki_url("Special:FindReplace"),
                             "https://example.org/wiki/Special:FindReplace")

    def test_api_url_override_keeps_the_article_path(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            path = Path(tmp) / "mcp.json"
            path.write_text(
                json.dumps(
                    {
                        "defaultWiki": "example.org",
                        "wikis": {
                            "example.org": {
                                "server": "https://example.org",
                                "articlepath": "/wiki",
                                "username": "Bot",
                                "password": "x",
                            }
                        },
                    }
                ),
                encoding="utf-8",
            )
            client = wiki_client.WikiClient.from_mcp_config(
                config_path=str(path), api_url="http://127.0.0.1:8081"
            )
            self.assertEqual(client._wiki_url("Special:FindReplace"),
                             "http://127.0.0.1:8081/wiki/Special:FindReplace")


if __name__ == "__main__":
    unittest.main()
