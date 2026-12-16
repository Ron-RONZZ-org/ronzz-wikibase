# CookieConsent (vendored, locally patched)

Third-party MediaWiki extension vendored as a plain file copy (the instance
deploy model — extensions are file copies rsynced from the repo, not git
checkouts).

| | |
|---|---|
| Upstream | <https://www.mediawiki.org/wiki/Extension:CookieConsent> |
| Upstream repo | <https://gerrit.wikimedia.org/g/mediawiki/extensions/CookieConsent> (GitHub mirror <https://github.com/wikimedia/mediawiki-extensions-CookieConsent>) |
| Version | 2.2.0 tag, commit `111a08762f422ff8c2de13d4aa8a34eeef033f64` |
| License | GPL-2.0-or-later (`COPYING` retained) |
| MW requirement | >= 1.39.0; PHP >= 7.4.3 (instance: MediaWiki 1.46, PHP 8.3) |
| DB changes | none |
| Composer runtime deps | none (`composer.json` is dev-only; `load_composer_autoloader` removed in the local patch) |

## Why vendored

A mature, MediaWiki-native GDPR/CNIL cookie consent extension: OOUI consent
dialogs, per-category checkboxes, footer "Manage cookie preferences" link,
and JS/PHP consent APIs (`window.cookieConsent` / `CookiePreferences`) for
blocking scripts/iframes if optional categories are added later. The
instance enables only the `preference` category (theme + math renderer
cookies); no analytics/marketing cookies are used. Geolocation stays **off**
(no visitor IP sent to a third-party geolocation API).

## Local patches

**Modified files** (vs upstream tag `v2.2.0`):

- `resources/ext.CookieConsent/ext.CookieConsent.js`
  - **Reject all** action in the first-level dialog, with the same flags and
    format as Accept all (CNIL: refusing must be as simple as accepting; the
    upstream dialog only had Accept all + Manage preferences). The check
    icon on Accept all was removed so both buttons are visually equal.
  - Consent **and refusal** are stored as explicit cookie values
    (`given` / `denied`) for **180 days** (CNIL recommends remembering the
    choice ~6 months; upstream stored refusal as a session cookie and
    consent for 1 year). The dialog-dismissed cookie also lasts 180 days.
- `extension.json`
  - added `cookieconsent-reject-all` to the `ext.CookieConsent` messages
    list; removed `load_composer_autoloader` (no runtime composer deps).
- `src/CookieConsent.wiring.php`
  - uses `\MediaWiki\Context\RequestContext::getMain()` (MediaWiki 1.46
    namespace; avoids a missing global alias at runtime).
- `i18n/en.json` rewritten + `i18n/fr.json` and `i18n/eo.json` added:
  accurate texts for this wiki (no partners/ads/profiling wording; links to
  `Help:Cookies`; 6-month retention).

**Config (LocalSettings.php / dev config):** `$wgCookieConsentCategories`
is set to the single `preference` category (`selected: false`,
`disabled: false`); `$wgCookieConsentEnableGeolocation` stays `false`.

## Tests / verification

- CI server E2E (`tests/e2e/run_cookie_consent_e2e.py`): extension loaded,
  `ext.CookieConsent` module on pages, footer link present, categories
  config has only `preference`, preference cookie is not set before consent.
- Playwright UX (`tests/e2e/run_cookie_consent_ux_e2e.mjs`): first-level
  dialog shows Accept all + Reject all + Manage preferences; Reject all
  sets `denied` cookies with ~180-day max-age; Accept all sets `given`;
  ThemeToggle/math renderer do not persist cookies without preference
  consent; footer link reopens the detailed dialog.
