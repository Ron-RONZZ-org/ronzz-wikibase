# Decision: easy-sitelinking redirects (`#ITEMREDIRECT` / `#ALIASREDIRECT`)

- **Status**: Accepted (2026-12-06)
- **Scope**: `wikibase.ronzz.org` — page saves in the main namespace, the
  Sitelink tab dialog, and item sitelinks/aliases
- **Decider**: Rong Zhou (`ron@ronzz.org`)

## Context

A redirect page can carry a Sitelink tab, but the only way to give it an item
(or reuse one) was the red-tab dialog — and the dialog's buttons were dead:
the safe action carried `action: 'cancel'`, and OOUI only closes an
**action-less** safe action by default, so Cancel did nothing (Link was
equally stuck). Separately, an editor wanted a wikitext-level shortcut for
the two common redirect-page sitelinking cases.

## Decision

Two content directives, handled on save by
`Flow/RedirectDirectiveHandler` before the ordinary new-page item hook:

- **`#ITEMREDIRECT [[Target]]`** — the redirect page gets its own item, whose
  label is the page title, sitelinked to the redirect page; the page then
  redirects to `Target`.
- **`#ALIASREDIRECT [[Target]]`** — the page title is added as an alias of the
  item sitelinked to `Target` (creating that item first when it has none);
  the page then redirects, with no item of its own.

Implementation:

1. `Spec/RedirectDirective` is the pure grammar (leading whitespace, optional
   colon, case-insensitive; piped caption ignored; `_` → space; a section is
   kept) and the `#REDIRECT` rewrite.
2. `Flow/RedirectDirectiveHandler` runs the side effect synchronously
   (`PageItemCreator::ensureItemForTitle` — the new-page create/reuse logic
   without its redirect/new-page guards — or the alias edit) and queues the
   **normalization** to `#REDIRECT [[Target]]` as a PRESEND deferred save, so
   the page is a real redirect by the time the response is sent and the nested
   save never runs inside the current atomic section.
3. The side effect is main-namespace only (a `Person:`/`Agent:` page must not
   create a second item with the same label); the syntax still redirects
   elsewhere.
4. Idempotent: an already-linked page/item is a no-op; an existing alias is
   not duplicated. The item/alias edits are attributed to the saving user.
5. `onPageSaveComplete` returns early for a handled directive, so the
   ordinary `PageItemCreator` (which would create a second item for the
   `#ALIASREDIRECT` page) does not run.
6. **Sitelink dialog fix**: the safe Cancel action now has **no `action`
   property** (OOUI's default close), with a comment explaining why; Link is
   unchanged. A Playwright regression opens the dialog on a redirect page and
   asserts Cancel closes it.

## Consequences

- The directive page gets one extra revision (the normalization). The
  directive grammar is intentionally simple: one target, first line, main
  namespace for the side effect.
- Adding an alias to an existing item is a data edit by the page editor; the
  handler only adds the page title (never removes or reorders aliases), and
  the page save is the user action that authorises it. Documented on
  `Help:Contributing/links`.
- No vocabulary/seed/config-map change; deploy = extension rsync + php-fpm +
  purges (the Sitelink fix is a Resource Loader script).

## Tests

- `tests/Unit/Spec/RedirectDirectiveTest.php` — grammar + rewrite.
- Page-flow E2E: a scratch target page + item, `#ITEMREDIRECT` (page
  normalized, redirect flag, own item labelled with the page title),
  `#ALIASREDIRECT` (alias on the target item, no own item).
- `tests/e2e/run_sitelink_redirect_e2e.mjs` — production/manual Playwright:
  the red tab opens the dialog and Cancel closes it (optional `--link` on a
  scratch page).
