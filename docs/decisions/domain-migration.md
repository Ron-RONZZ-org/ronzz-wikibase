# Decision: Canonical domain and brand — Libre Science at librescience.org

Status: accepted (Dec 17 2026). Production cutover tracked in the gated wiki's
`RonzzIT:Runbook/Wikibase` and `RonzzIT:Log/Wikibase/2026-12`.

## Context

The wiki was publicly launched as **RonzzWikiBase** at `wikibase.ronzz.org`.
For the public début the project moves to its own identity:

- the name **RonzzWikiBase** is replaced by **Libre Science** everywhere;
- a dedicated principal domain, **`librescience.org`**, was acquired and is
  managed through Cloudflare beside the existing `ronzz.org` zone;
- the former host `wikibase.ronzz.org` stays alive as a legacy redirect so old
  links, citations and external references keep resolving.

The domain/reputation review is recorded outside the repo: `wikiscience`,
`scientifika` (registered EU trademark), `scientific.page` (collides with a
predatory publisher) and the hyphenated/abbreviation variants (`wscience.org`,
`open-science.wiki`, `science-and.me`, `scientific.me`) were rejected in favour
of the `.org` + open-knowledge identity.

## Decision

### Identity

- Display name / `$wgSitename`: **Libre Science**.
- Principal URL: **`https://librescience.org`** (apex); `www.librescience.org`
  redirects to the apex.
- Legacy host: `https://wikibase.ronzz.org` redirects to the same path and query
  on `https://librescience.org`. Browser page views (GET/HEAD) use 301;
  non-GET requests (API POSTs) use 308 so the method and body are preserved.
  The internal loopback is unchanged.
- Query service: the WDQS frontend moves from `query.ronzz.org` to
  **`https://query.librescience.org`** (brand: `Libre Science Query Service`);
  the old query host redirects to the new one. The wiki's `/sparql` proxy and
  the query API keep working under the canonical domain.
- The project repository keeps its technical name `ronzz-wikibase`; the
  wiki-side account names and the `RonzzIT:`/`RonzzInt:` namespaces are not
  renamed by this migration.
- Branding artwork (logo/favicon) is deferred to a follow-up; the default
  placeholder logo stays for now.

### Entity / RDF URI namespace

The entity URI namespace moves with the domain: `https://librescience.org/entity/`
(and `/prop/…`, `/value/`, `/reference/`, `/entity/statement/`). The WDQS store
is reloaded with the new `--conceptUri` and the query service GUI's prefixes
are updated in the same window. EmbeddableContent derives its SPARQL entity
prefixes from `$wgServer`, so `$wgServer` and the WDQS concept URI must switch
together.

### Content and code rewrite

- Text replacements: `RonzzWikiBase` → `Libre Science`;
  `wikibase.ronzz.org` → `librescience.org`.
- Wiki content is edited through the MediaWiki/Wikibase API (never direct SQL):
  - classic pages in the public namespaces and the gated `RonzzIT:` namespace;
  - Wikibase item terms and statements, including the stored `P32`/`P56`
    absolute file URLs that embed the old host.
- Historical revisions stay immutable; only current revisions are rewritten.
  Old URLs keep working through the legacy redirect.
- This repo's docs, tool defaults, dev/CI configuration and unit fixtures point
  at the new domain; the wiki-pages sync defaults follow.

## Consequences

- Web sessions/cookies are domain-scoped: logged-in editors re-authenticate on
  the new host; bot passwords (API-only) are unaffected.
- The old host's redirect keeps inbound links, citations and entity-page URLs
  working; clients that POST to the old API host must follow the 308 or be
  updated to the canonical host.
- The Cloudflare cache-purge configuration targets the `librescience.org` zone
  after the switch.
- No `/entity/` HTTP resolver is introduced; RDF consumers use the SPARQL
  endpoint and must read their prefixes from the query service configuration.
