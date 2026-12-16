# Decision: vendored CookieConsent extension (CNIL/GDPR notice)

- **Status**: Accepted (2026-12-16)
- **Scope**: `wikibase.ronzz.org` — cookie notice/consent, preference-cookie
  gating (theme + math renderer)
- **Decider**: Rongzhou (`ron@ronzz.org`)
- **Legal framework**: ePrivacy Directive 2002/58/EC Art. 5(3); French
  transposition Art. 82 Loi Informatique et Libertés; CNIL délibération
  n° 2020-091 + recommandation n° 2020-092; GDPR Arts. 4(11)/7.

## Context

The dual-track math renderer adds an anonymous preference cookie
(`wb-math-renderer`), alongside the existing ThemeToggle client-preference
cookie (`mwclientpreferences`). CNIL guidance exempts strictly necessary
cookies and interface-personalisation cookies when intrinsic/expected, but
recommends informing users; refusal/consent must be equally simple and the
choice remembered (~6 months). The request chose MediaWiki's
**Extension:CookieConsent**, patched for CNIL conformance.

## Decision

1. **Vendor `Extension:CookieConsent` v2.2.0** at
   `extensions/CookieConsent/` (GPL-2.0-or-later; provenance + local patches
   in `VENDORED.md`). Local patches:
   - first-level dialog gains **Reject all** with the same flags/format as
     Accept all (upstream had only Accept all + Manage preferences);
   - consent **and refusal** are explicit cookie values (`given` / `denied`)
     with a **180-day** lifespan; the dialog-dismissed cookie also lasts 180
     days (upstream: refusal session-only, consent 1 year);
   - accurate en/fr/eo texts linking `Help:Cookies`; no partners/ads wording;
     `load_composer_autoloader` removed (no runtime composer deps);
     `MediaWiki\Context\RequestContext` namespace fix.
2. **Only the `preference` category is enabled**
   (`$wgCookieConsentCategories` in LocalSettings/dev config; necessary is
   always on). No statistics/marketing cookies exist on this wiki; geolocation
   stays **off** (no visitor IP sent to a third-party API).
3. **Gating:** anonymous UI preference cookies (theme via ThemeToggle, math
   renderer) are only written when `cookieConsent.isConsentGiven('preference')`.
   Without consent the controls still apply for the current page (theme class;
   math via `?wbmath=`) but write no cookie. Logged-in preferences use
   MediaWiki user options (server-side).
4. **Policy page**: public `Help:Cookies` (en/fr/eo) lists cookie names,
   categories, purposes, lifetimes and how to change browser settings;
   linked from the dialogs. The extension adds the footer "Manage cookie
   preferences" link (opens the detailed dialog).
5. **Server API** `CookiePreferences` / JS `window.cookieConsent` remain
   available if optional categories are introduced later.

## Consequences

- CNIL equal-prominence Accept all / Reject all at first level; choice kept
  ~6 months; withdrawal via the footer link.
- `LocalSettings.php` gains `wfLoadExtension('CookieConsent')` + the single
  `preference` category config; deploy backs up LocalSettings, rsyncs the
  extension, restarts php-fpm and purges message/object caches.
- Tests: `run_cookie_consent_e2e.py`,
  `run_cookie_consent_ux_e2e.mjs`; existing Playwright suites dismiss the
  notice via `cookie_consent_ux_helpers.mjs`.
- No DB/schema change; no analytics/marketing categories enabled.

## References

- CNIL: <https://www.cnil.fr/fr/cookies-et-autres-traceurs/que-dit-la-loi>,
  <https://www.cnil.fr/fr/cookies-et-autres-traceurs/regles/cookies/comment-mettre-mon-site-web-en-conformite>
- `extensions/CookieConsent/VENDORED.md`
- `Help:Cookies`
