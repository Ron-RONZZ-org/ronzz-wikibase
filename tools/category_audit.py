#!/usr/bin/env python3
"""Audit the wiki category hierarchy (read-only).

Prints a per-category report and a summary used to plan the public
``Special:Browse`` category cleanup (RonzzWikiBase issue #11). The script is
stdlib-only and only issues read API calls; it never edits the wiki.

Usage (on the server host, over the loopback API)::

    python3 tools/category_audit.py --api-url http://127.0.0.1:8081/api.php

or against the public endpoint::

    python3 tools/category_audit.py --api-url https://wikibase.ronzz.org/api.php

Output formats: ``markdown`` (default), ``json`` or ``csv``.

Flags in the report:

- ``root``: the category has no parent category (it is not a member of any
  category page in the Category namespace).
- ``hidden``: the category is marked ``__HIDDENCAT__``.
- ``missing-page``: the category has members but no ``Category:`` page.
- ``empty``: no pages, subcategories or files.
- ``cycle``: the category participates in a parent/child cycle.
- ``multiple-parents``: the category has more than one parent.
- ``gated-member``: a direct member lives in a gated namespace
  (``--gated-ns``, default ``2004,2005,2006,2007``: RonzzInt/RonzzIT).
- ``missing-parent``: a parent category has no page in the category table
  (usually a typo or a link to an unused category).

License: GPL-2.0-or-later
"""

from __future__ import annotations

import argparse
import csv
import io
import json
import sys
import urllib.parse
import urllib.request

USER_AGENT = "ronzz-wikibase-category-audit/1.0"
DEFAULT_GATED_NS = "2004,2005,2006,2007"


class AuditError(Exception):
    """Raised when the API response cannot be audited."""


class ApiClient:
    def __init__(self, api_url: str, timeout: int = 60) -> None:
        self.api_url = api_url
        self.timeout = timeout

    def get(self, **params: object) -> dict:
        query = dict(params)
        query["format"] = "json"
        url = self.api_url + "?" + urllib.parse.urlencode(query)
        request = urllib.request.Request(url, headers={"User-Agent": USER_AGENT})
        try:
            with urllib.request.urlopen(request, timeout=self.timeout) as response:
                return json.load(response)
        except Exception as exc:  # noqa: BLE001 - concise error for CLI
            raise AuditError(f"API request failed ({url}): {exc}") from exc


def fetch_all_categories(client: ApiClient) -> list[dict]:
    categories: list[dict] = []
    cont: dict = {}
    while True:
        params = {
            "action": "query",
            "list": "allcategories",
            "aclimit": "500",
            "acprop": "size|subcats|files",
        }
        params.update(cont)
        data = client.get(**params)
        categories.extend(data.get("query", {}).get("allcategories", []))
        if "continue" in data:
            cont = data["continue"]
        else:
            return categories


def fetch_category_metadata(client: ApiClient, titles: list[str]) -> dict[str, dict]:
    """Page metadata for Category: titles: existence, hidden, parents, counts."""
    result: dict[str, dict] = {}
    for start in range(0, len(titles), 50):
        chunk = titles[start:start + 50]
        data = client.get(
            action="query",
            prop="categoryinfo|categories|pageprops",
            clshow="all",
            cllimit="max",
            titles="|".join(chunk),
        )
        for page in data.get("query", {}).get("pages", {}).values():
            title = page.get("title", "")
            cats = [c.get("title", "")[len("Category:"):]
                    for c in page.get("categories", [])
                    if c.get("title", "").startswith("Category:")]
            result[title[len("Category:"):]] = {
                "exists": "missing" not in page,
                "hidden": "hidden" in page.get("categoryinfo", {})
                or "hiddencat" in page.get("pageprops", {}),
                "parents": cats,
                "pages": page.get("categoryinfo", {}).get("pages", 0),
                "subcats": page.get("categoryinfo", {}).get("subcats", 0),
                "files": page.get("categoryinfo", {}).get("files", 0),
            }
    return result


def fetch_members(client: ApiClient, category: str) -> list[dict]:
    """Direct members (pages, subcats, files) with namespace counts."""
    members: list[dict] = []
    cont: dict = {}
    while True:
        params = {
            "action": "query",
            "list": "categorymembers",
            "cmtitle": "Category:" + category,
            "cmtype": "page|subcat|file",
            "cmlimit": "500",
        }
        params.update(cont)
        data = client.get(**params)
        members.extend(data.get("query", {}).get("categorymembers", []))
        if "continue" in data:
            cont = data["continue"]
        else:
            return members


def find_cycles(parents_by_child: dict[str, list[str]]) -> set[str]:
    """Return the set of categories that participate in a cycle."""
    WHITE, GRAY, BLACK = 0, 1, 2
    color = {node: WHITE for node in parents_by_child}
    in_cycle: set[str] = set()

    def visit(node: str, stack: list[str]) -> None:
        color[node] = GRAY
        stack.append(node)
        for parent in parents_by_child.get(node, []):
            if parent not in color:
                # Parent not in the category table; still follow to detect
                # paths back into the known graph.
                color[parent] = WHITE
                parents_by_child.setdefault(parent, [])
            if color[parent] == GRAY:
                start = stack.index(parent)
                in_cycle.update(stack[start:])
            elif color[parent] == WHITE:
                visit(parent, stack)
        stack.pop()
        color[node] = BLACK

    for node in list(color):
        if color[node] == WHITE:
            visit(node, [])
    return in_cycle


def build_report(
    categories: list[dict],
    metadata: dict[str, dict],
    members_by_category: dict[str, list[dict]],
    gated_ns: set[int],
) -> dict:
    names = [c["*"] for c in categories]
    known = set(names)
    parents_by_child = {name: metadata.get(name, {}).get("parents", []) for name in names}
    cycles = find_cycles({k: list(v) for k, v in parents_by_child.items()})

    rows = []
    for name in names:
        cat = next(c for c in categories if c["*"] == name)
        meta = metadata.get(name, {})
        members = members_by_category.get(name, [])
        ns_counts: dict[str, int] = {}
        gated: list[str] = []
        for member in members:
            ns = str(member.get("ns", 0))
            ns_counts[ns] = ns_counts.get(ns, 0) + 1
            if member.get("ns", 0) in gated_ns:
                gated.append(member.get("title", ""))
        parents = list(meta.get("parents", []))
        flags = []
        if not parents:
            flags.append("root")
        if meta.get("hidden"):
            flags.append("hidden")
        if not meta.get("exists", False):
            flags.append("missing-page")
        total = meta.get("pages", 0) + meta.get("subcats", 0) + meta.get("files", 0)
        if total == 0 and not members:
            flags.append("empty")
        if name in cycles:
            flags.append("cycle")
        if len(parents) > 1:
            flags.append("multiple-parents")
        if gated:
            flags.append("gated-member")
        missing_parents = [p for p in parents if p not in known]
        if missing_parents:
            flags.append("missing-parent")

        rows.append({
            "category": name,
            "flags": flags,
            "parents": parents,
            "missing_parents": missing_parents,
            "pages": meta.get("pages", cat.get("size", 0)),
            "subcats": meta.get("subcats", cat.get("subcats", 0)),
            "files": meta.get("files", cat.get("files", 0)),
            "ns_counts": ns_counts,
            "gated_members": gated,
        })

    rows.sort(key=lambda r: r["category"].lower())
    roots = [r["category"] for r in rows if "root" in r["flags"]]
    visible_roots = [r["category"] for r in rows
                     if "root" in r["flags"] and "hidden" not in r["flags"]]
    return {
        "total": len(rows),
        "roots": roots,
        "visible_roots": visible_roots,
        "hidden": [r["category"] for r in rows if "hidden" in r["flags"]],
        "missing_pages": [r["category"] for r in rows if "missing-page" in r["flags"]],
        "empty": [r["category"] for r in rows if "empty" in r["flags"]],
        "cycles": sorted(cycles),
        "gated": [r["category"] for r in rows if "gated-member" in r["flags"]],
        "rows": rows,
    }


def render_markdown(report: dict) -> str:
    lines = [
        "# Category audit",
        "",
        f"- categories: {report['total']}",
        f"- roots (no parent): {len(report['roots'])}",
        f"- visible roots (non-hidden): {len(report['visible_roots'])}",
        f"- hidden: {len(report['hidden'])}",
        f"- missing category pages: {len(report['missing_pages'])}",
        f"- empty: {len(report['empty'])}",
        f"- cycles: {len(report['cycles'])}",
        f"- categories with gated members: {len(report['gated'])}",
        "",
        "## Visible roots",
        "",
        "| Category | Pages | Subcats | Files | Parents | Flags |",
        "|---|---:|---:|---:|---|---|",
    ]
    for row in report["rows"]:
        if "root" not in row["flags"] or "hidden" in row["flags"]:
            continue
        lines.append(
            f"| {row['category']} | {row['pages']} | {row['subcats']} | "
            f"{row['files']} | {', '.join(row['parents']) or '—'} | "
            f"{', '.join(row['flags'])} |"
        )
    lines += [
        "",
        "## All categories",
        "",
        "| Category | Pages | Subcats | Files | Parents | Flags |",
        "|---|---:|---:|---:|---|---|",
    ]
    for row in report["rows"]:
        lines.append(
            f"| {row['category']} | {row['pages']} | {row['subcats']} | "
            f"{row['files']} | {', '.join(row['parents']) or '—'} | "
            f"{', '.join(row['flags'])} |"
        )
    if report["gated"]:
        lines += ["", "## Categories with gated-namespace members", ""]
        for row in report["rows"]:
            if "gated-member" in row["flags"]:
                lines.append(f"- **{row['category']}**: {', '.join(row['gated_members'])}")
    return "\n".join(lines) + "\n"


def render_csv(report: dict) -> str:
    out = io.StringIO()
    writer = csv.writer(out)
    writer.writerow(["category", "parents", "pages", "subcats", "files", "flags",
                     "ns_counts", "gated_members"])
    for row in report["rows"]:
        writer.writerow([
            row["category"],
            ";".join(row["parents"]),
            row["pages"],
            row["subcats"],
            row["files"],
            ",".join(row["flags"]),
            json.dumps(row["ns_counts"], sort_keys=True),
            ";".join(row["gated_members"]),
        ])
    return out.getvalue()


def parse_args(argv: list[str]) -> argparse.Namespace:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument(
        "--api-url",
        default="https://wikibase.ronzz.org/api.php",
        help="MediaWiki api.php URL (default: %(default)s)",
    )
    parser.add_argument(
        "--format",
        choices=("markdown", "json", "csv"),
        default="markdown",
    )
    parser.add_argument(
        "--gated-ns",
        default=DEFAULT_GATED_NS,
        help="comma-separated gated namespace ids (default: %(default)s)",
    )
    parser.add_argument("--output", help="write the report to this file")
    parser.add_argument(
        "--summary-only",
        action="store_true",
        help="omit the per-category tables (markdown format)",
    )
    return parser.parse_args(argv)


def main(argv: list[str] | None = None) -> int:
    args = parse_args(argv if argv is not None else sys.argv[1:])
    gated_ns = {int(x) for x in args.gated_ns.split(",") if x.strip()}
    try:
        client = ApiClient(args.api_url)
        categories = fetch_all_categories(client)
        titles = ["Category:" + c["*"] for c in categories]
        metadata = fetch_category_metadata(client, titles)
        members_by_category = {
            c["*"]: fetch_members(client, c["*"]) for c in categories
        }
    except AuditError as exc:
        print(f"category_audit: {exc}", file=sys.stderr)
        return 2

    report = build_report(categories, metadata, members_by_category, gated_ns)
    if args.format == "json":
        output = json.dumps(report, indent=2, ensure_ascii=False) + "\n"
    elif args.format == "csv":
        output = render_csv(report)
    else:
        output = render_markdown(report)
        if args.summary_only:
            output = "\n".join(output.splitlines()[:10]) + "\n"
    if args.output:
        with open(args.output, "w", encoding="utf-8") as handle:
            handle.write(output)
    else:
        print(output, end="")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
