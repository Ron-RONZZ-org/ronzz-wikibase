# Decision: access-gated "Copy LLM context" tokens + File: media link

- **Status**: Accepted (2026-12-29)
- **Scope**: `librescience.org` — `extensions/EmbeddableContent`
  (`Spec\LLMContextToken`, `Spec\LLMContextHeader`, `LLMContextGate`,
  `Hooks::wireLLMContext` / `onBeforeInitialize` /
  `onRawPageViewBeforeOutput`, `Spec\SourceTextRoute` `file-media`,
  `Spec\SpecialSourceText`, `Pdf\SourceRawTextView`,
  `resources/llmcontext.js|css`)
- **Decider**: Rongzhou (`ron@ronzz.org`)
- **Related**: `llm-context-toolbar.md`, `llm-context-source-raw.md`,
  `source-raw-text-endpoint.md`, `internal-use-files.md`

## Context

"Copy LLM context" links (the page's `?action=raw&templates=expand`, or
`Special:SourceText/raw/item/<Qid>` on Source pages) are handed to remote
LLM models with no wiki session. Access-gated resources refused those
fetches:

- `RonzzIT:` (group `it`) and `RonzzInt:` (logged-in) are Lockdown
  read-restricted: an anonymous `action=raw` gets the HTML login page;
- internal-use files, Source companions and their media routes require a
  logged-in session (403).

And a File: page's LLM context body was only the description wikitext — no
link to the actual file bytes.

## Decision

### 1. Resource-scoped short-lived token (`Spec\LLMContextToken`)

Stateless HMAC-SHA256 token, query parameter **`wbllmtoken`**:

```
base64url(json payload) . base64url(hmac_sha256(encoded, key))
payload = { v:1, r:<resource key>, u:<owner uid>, e:<expiry>, n:<128-bit nonce> }
```

- **Resource keys**: `page:<PrefixedTitle>` (wiki pages incl. Lockdown
  namespaces and File: pages) and `item:<Qid>` (a Source item's raw route).
  One token is valid for **any part of the same resource** (`action=raw`
  sections, `Special:SourceText` `/page/N-M` / `/section/N-M` / `/media/…`,
  `raw/File:<name>/media`).
- **Lifetime**: `EmbeddableContentLLMContextTokenTtl` (default 1800 s = 30
  minutes). Expiry is in the payload; verification checks it.
- **Secret**: optional `EmbeddableContentLLMContextSecret`; empty falls back
  to `EmbeddableContentMediaAuthSecret`, domain-separated by the label
  `embeddablecontent-llm-context-token-v1` (no LocalSettings change).
- **Unguessable**: 128-bit random nonce + HMAC signature (constant-time
  compare); a tampered payload/signature, another resource or an expired
  token fails verification.

### 2. Issuing (`Hooks::wireLLMContext`)

A token is minted only when the LLM context is access-gated (anonymous
cannot `read` the page, internal-use File: page, or a Source raw target
whose companion/access file is internal-use) **and** the viewer is a
registered user with access. Public resources get no token (copied links
stay clean/shareable). The page exposes `wbLLMContextToken` and
`wbLLMContextTokenValidity` (the configured lifetime label);
`resources/llmcontext.js` appends `wbllmtoken=…` to every copied URL
(Link only / Full text / Prompt snippet, after any `/page/` or `/section/`
suffix, keeping any `#fragment` last) and shows the dropdown hint
"Access link valid for {lifetime}".

### 3. Verification (`LLMContextGate`, `BeforeInitialize` hook)

A GET request carrying `wbllmtoken` is honoured only on allow-listed
read-only raw endpoints for the token's resource:
`action=raw` on the bound page, and `Special:SourceText/raw/{item/<Qid>,
File:<name>}[/page|/section|/media]`. The gate verifies signature, expiry
and resource, loads the owner user by uid, re-checks the owner can read the
title, then sets the request context user to the owner so Lockdown, core
read checks and the internal-use gate run with that user's rights. Any
other action/path ignores the token; invalid/expired tokens leave the
request anonymous (normal denial applies). Tokens are never logged.

### 4. Served-content header (`Spec\LLMContextHeader`)

`action=raw&templates=expand` (only; plain `action=raw` stays
byte-identical) is prefixed with an HTML comment:

- **Token-authenticated fetch** of an access-gated resource: resource URL,
  `Access token: wbllmtoken=…`, `Access link valid for 30 minutes (expires
  … UTC).`, a scope line, and `Examples:` with `curl` calls for the raw URL
  and a `&section=1` call.
- **File: page** (public or internal): `LLM context — File:<name>` +
  `Media: <link>` — the canonical original file URL (versioned) for a
  public file; for an internal-use file the token-gated
  `Special:SourceText/raw/File:<name>/media` route (carrying the token when
  one is in play, otherwise the 403 login-required route).
- Ordinary public content pages: no header (unchanged).

`Special:SourceText/raw/...` 200 responses carry the same token/validity/
examples block in plain text (after the APA citation, above the page-count
header) via the new optional `$accessBlock` of `Pdf\SourceRawTextView`.

### 5. Token-gated raw media route

`Spec\SourceTextRoute::parseFileMedia()` recognizes
`raw/File:<name>/media` (`KIND_FILE_MEDIA`).
`SpecialSourceText::executeRawFileMedia()` streams the File page's original
bytes with `Content-Type` from the file, `Content-Disposition: inline`,
`Content-Length`, `nosniff`, `private, no-store`, `noindex`. Public files
are served to anyone with `read`; internal-use files require a logged-in
session or a valid bound token (which swapped the context user to the
registered owner). No nginx/Cloudflare change.

## Consequences

- A user with access can hand a remote LLM a working link for a gated page
  or an internal-use file for 30 minutes; the link dies with the token.
- Tokens appear in URLs (like signed URLs) and are treated as bearer
  credentials for the bound resource's raw content; they are not logged by
  the extension.
- Revoking a user's access stops new *and* existing tokens (the owner's
  `read` right is re-checked on each request).
- Deploy: extension rsync + php-fpm restart + message/objectcache purge
  (new i18n keys). No LocalSettings, vocabulary or seed change.
- Tests: `tests/Unit/Spec/LLMContextTokenTest.php`,
  `tests/Unit/Spec/LLMContextHeaderTest.php`,
  `SourceTextRouteTest` (file media), `SourceRawTextViewTest` (access
  block); `tests/e2e/run_llm_context_token_e2e.py` (public File: header,
  internal File: token issuance, anonymous raw/media token flow, tamper and
  cross-resource rejection) wired into CI; `run_llm_context_e2e.py` asserts
  public pages stay header/token-free.

## References

- `extensions/EmbeddableContent/includes/Spec/LLMContextToken.php`
- `extensions/EmbeddableContent/includes/Spec/LLMContextHeader.php`
- `extensions/EmbeddableContent/includes/LLMContextGate.php`
- `extensions/EmbeddableContent/includes/Hooks.php`
- `extensions/EmbeddableContent/includes/Spec/SpecialSourceText.php`
- `extensions/EmbeddableContent/resources/llmcontext.js`
