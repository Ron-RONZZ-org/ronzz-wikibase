# Decision: narrow upstreamable fork of the Wikibase extension (replayed on upgrades)

- **Status**: Accepted (Dec 15 2026)
- **Scope**: `wikibase.ronzz.org` — `extensions/Wikibase` (`client`), deployed on
  `ronzz-linux-server-2` at `/var/www/wikibase/extensions/Wikibase/`
- **Decider**: Rongzhou (`ron@ronzz.org`)

## Context

MediaWiki/Wikibase has an upstream bug: the Wikibase client adds the
`Redirects connected to a Wikibase item` tracking category using
`$title->isRedirect()` (the page-table flag) instead of the parsed content's
redirect state. During an edit that removes a redirect, the parser runs
before `page_is_redirect` is updated, so the category is added to the new
parser output and LinksUpdate writes it — the category stays on a content
page (production example: `Fundamental thermodynamic relation`, fixed only
by `refreshLinks`).

The repo's previous rule was "do not fork or patch Wikibase itself —
extensions only". A workaround in `EmbeddableContent` would mask the bug but
leave the underlying upstream code wrong; the instance already runs a
fork-plus-overlay model for Open WebUI. The fix is a two-file, test-covered
upstreamable change.

## Decision

- **Canonical fork**: `forgejo.ronzz.org/ronzz-org/mediawiki-extensions-Wikibase`
  (branch `ronzz/patches`, based on upstream `REL1_46` commit
  `427764f73b5aa9e5de211bebf31821d0a5213153`, matching the installed MediaWiki
  1.46 tree). A **read-only GitHub mirror**
  `github.com/Ron-RONZZ-org/mediawiki-extensions-Wikibase` exists for CI
  (the ronzz.ORG Forgejo has no heavy CI compute yet).
- **Patch set**: only upstreamable commits are kept on the branch. Current
  commit `e7275df` ("client: use parsed content's redirect state for tracking
  category") passes `Content $content` into
  `ClientParserOutputDataUpdater::updateTrackingCategories()` and checks
  `$content->isRedirect()` (mirroring `updateUnconnectedPageProperty()`),
  updating `ParserOutputUpdateHookHandler` and
  `ClientParserOutputDataUpdaterTest`.
- **Upstream**: filed as Wikimedia Phabricator [[phab:T449097|T449097]] with
  patch [[phab:F122929863|F122929863]]; once it lands and the deployed
  MediaWiki tree contains it, drop the commit from the fork.
- **Upgrade replay**: on every MediaWiki/Wikibase upgrade, rebase
  `ronzz/patches` onto the new upstream `REL1_xx` tag, review the diff, and
  deploy the patched files (at minimum
  `client/includes/ParserOutput/ClientParserOutputDataUpdater.php` and
  `client/includes/Hooks/ParserOutputUpdateHookHandler.php`) over
  `/var/www/wikibase/extensions/Wikibase/`; record the fork commit/base tag
  in `RonzzIT:Deployment/Wikibase`. Verify the deployed file carries the
  patch (sha256 / grep `$content->isRedirect()`) and re-run the redirect
  category E2E.
- **CI**: `.github/workflows/ci.yml` fetches the two patched files from the
  pinned GitHub-mirror commit and copies them into the dev-stack `wikibase`
  container before E2E so the redirect-category regression runs against the
  production behaviour (no vendored duplicate in `ronzz-wikibase`).
- **Policy**: the blanket "no Wikibase fork" rule is narrowed to "no
  MediaWiki-core fork; Wikibase patches only through this narrow,
  upstreamable fork".

## Consequences

- Production immediately gets the correct tracking-category behaviour without
  an extension-side workaround.
- Each MW/Wikibase upgrade costs one small rebase + two-file overlay +
  verification; the patch is upstreamable and can then be dropped.
- No database/vocabulary/config-map change; deploy = copy the patched files,
  restart php-fpm (or reload PHP), and `refreshLinks --category="Redirects
  connected to a Wikibase item"` to repair existing stale rows.
- GitHub mirror is CI-only; Forgejo remains the canonical source of truth.
