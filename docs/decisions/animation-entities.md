# Decision: semantic items and authorship credits for animations

- **Status**: Accepted (Dec 2026)
- **Scope**: `extensions/Animations`, `extensions/EmbeddableContent`, the
  `Animation:` namespace (2020/2021)
- **Decider**: Rongzhou (`ron@ronzz.org`)

## Context

An animation was a page with a complete HTML document and nothing else: the
authorship/provenance lived in free-text HTML comments (the DoITPoMS ports) or
nowhere (the house-made teaching animations). There was no queryable author,
licence or topic, no credit line, and the "Download source" file carried no
attribution.

## Decision

1. **Every complete-HTML `Animation:` page gets one sitelinked item** on its
   first save (`Flow/AnimationItemCreator` → `AnimationItemWriter`):
   label `<leaf title> (Animation)`, `instance of animation`, the document's
   `<meta name="description">` as the description, and the page sitelink.
   `.js` library pages and non-HTML docs pages are not itemized.
2. **Facts on the item** use the existing shared properties, not a parallel
   vocabulary: `attributed to` (author entities), `author name` (free text —
   the generalized `image author` property), `source` (work entities),
   `source URL`, `date` at year precision, `license`, `additional license
   information` and `topic` (the generalized `describes` property).
3. **One machine/UI contract**:
   - `action=addanimation` (+ `addanimation-fields`) creates or updates the
     page and the item in one call, and the animation flow joins the canonical
     field contract. The MCP `animation-create`/`animation-update` tools call
     it; `content` accepts a complete HTML document or an SVG (wrapped into
     the minimal HTML shell the frame serves).
   - `Special:UpdateAnimationInfo` edits the facts, prefilled from the item,
     with the page-open `StatementSnapshot` diff and blank-clears (a
     concurrent edit is never clobbered). A "create item" checkbox covers a
     page that has none.
4. **Missing authorship is visible**: a banner on the `Animation:` page names
   the missing author or licence (source is optional for one's own work) and
   links to the form; an "Edit metadata" view action sits next to Edit.
5. **Credits and provenance**:
   - the embed caption and the page view show the image-credit-shaped line
     (`Animation: author · licence · source`);
   - `action=raw` ("Download source") is prefixed with a generated HTML
     comment carrying every fact; it is inserted AFTER the doctype (a comment
     before `<!DOCTYPE html>` triggers quirks mode) and its text is sanitised
     for `--`. The database text, the Edit form and `action=edit` stay
     verbatim.
6. **Backfill** `maintenance/backfillAnimationItems.php` creates the items for
   the existing pages (the six DoITPoMS ports carry the free-text author line
   and the TLP source URL; the two house-made animations are attributed to the
   author item; year 2026, CC BY-NC-SA 4.0). The missing `Brittle fracture`
   Main page is created empty so its item can be the plane-crack topic; the
   other topics are resolved by label, never by a hardcoded id.

## Consequences

- Authorship is queryable and rendered; the ported animations keep their
  attribution on the downloaded file too.
- `action=raw` is no longer byte-identical to the stored text (the generated
  comment is prepended). `action=edit`/the editor reads the stored text.
- A page whose item lacks an author or licence shows the banner until fixed;
  the API result carries `missingAuthorship`.
- The item label differs from the page title; the sitelink is the identity.

## References

- `extensions/EmbeddableContent/includes/Flow/AnimationItemWriter.php`
- `extensions/EmbeddableContent/includes/Spec/SpecialUpdateAnimationInfo.php`
- `extensions/EmbeddableContent/includes/Media/AnimationCredit.php`
- `extensions/EmbeddableContent/includes/Api/ApiAddAnimation.php`
- `extensions/Animations/AGENTS.md`
