<?php
// ronzz-wikibase instance extensions (issue #6, D6).
// WBS convention: this file lives in the /config volume and is loaded by the
// image-generated LocalSettings.php. The seed config map is loaded once the
// seed has emitted it (dev/config/ronzz-wikibase-config.php) — before that,
// the wiki boots with the extensions present but unconfigured.

// ---- Subpages in EVERY namespace (2026-09-29; Main included 2026-10-18) ----
// The breadcrumb is namespace-gated, and core's breadcrumb only renders
// ancestors that EXIST (Skin::subPageSubtitleInternal) — a
// `Cheatsheet:LinuxCLI/ssh` page shows no "< Cheatsheet:LinuxCLI" link
// until the parent page exists. NamespaceInfo SNAPSHOTS this config when its
// service is constructed (ServiceOptions copies the value at construction),
// so a late hook (e.g. CanonicalNamespaces) cannot change hasSubpages() —
// the values must be set here, before the service exists. The range covers
// the instance's namespaces: core 0-15, Forum 110, Item/Property 120-123,
// TimedText 710-711, Translations 1198-1199, Cheatsheet…Software
// 2000-2019; extend it when a namespace is registered. Mirrors the
// production LocalSettings block (RonzzIT:Deployment/Wikibase); the explicit
// per-namespace lines below are kept for readability.
// Main is included since 2026-10-18 so content trees such as
// `Matrix/Practice/Matrix_multiplication` are real subpages.
// ⚠️ The WBS dev/CI image loads its ExtensionLoaders before this file, and
// one of them may build NamespaceInfo first, so the image's runtime may not
// see this flag. Production's own LocalSettings sets it at the top, before
// any service; `tools/tests/test_instance_config.py` guards this mirror and
// the production `run_wiki_ux_e2e.mjs` probe verifies the live behaviour.
// The range now also covers the Animation namespace (2020/2021) — every
// namespace must be listed here, not added in a late hook.
$wgNamespacesWithSubpages += array_fill_keys( range( 0, 2027 ), true );
$wgNamespacesWithSubpages[NS_MAIN] = true;

// ---- Scribunto (Lua modules; vendored at extensions/Scribunto) ----
// The WBS image bundles the Scribunto tree and Lua 5.1 (`/usr/bin/lua`), so
// dev/CI use the standalone engine. Production installs the same vendored
// tree plus the `php-luasandbox` PHP extension and uses the `luasandbox`
// engine (see RonzzIT:Deployment/Wikibase). `mw.svg` (MediaWiki 1.45+) is the
// reusable icon library behind `Module:Icon`.
wfLoadExtension( 'Scribunto' );
$wgScribuntoDefaultEngine = 'luastandalone';
$wgScribuntoEngineConf['luastandalone']['luaPath'] = '/usr/bin/lua';

// ---- LabeledSectionTransclusion (vendored at extensions/LabeledSectionTransclusion) ----
// Named-section transclusion: {{#lst:Page|label}} / {{#lsth:Page|Heading}}
// with <section begin/end> markers. Used by the review rubric to transclude
// excerpts of the LLM guide pages (see docs/decisions/section-transclusion.md).
// No DB changes.
wfLoadExtension( 'LabeledSectionTransclusion' );

wfLoadExtension( 'LibreScienceTools' );
wfLoadExtension( 'WikibaseCitation' );

// ---- Vector 2022 (modern layout) + quick day/night toggle ----
// The installed Vector extension registers `vector` (legacy 2010) and
// `vector-2022` (modern) as separate skins. Production switches the default
// to `vector-2022`; this mirror keeps CI on the same layout so the skin's
// native night mode and the ThemeToggle button are exercised.
// ThemeToggle adds the sun/moon quick toggle next to the Appearance menu —
// it writes the skin's own `vector-theme` client preference (no second
// theme system).
wfLoadExtension( 'ThemeToggle' );
$wgDefaultSkin = 'vector-2022';

// ---- Public portal (home page, Special:Browse, page/category icons) ----
// extensions/Portal. Mirrors production LocalSettings.php. The anonymous
// Vector default is the unpinned Appearance menu (header icon, Contents
// stays pinned; Page tools remains accessible in the header dropdown).
wfLoadExtension( 'Portal' );
$wgDefaultUserOptions['vector-appearance-pinned'] = 0;

// ---- Cookie notice / consent (vendored at extensions/CookieConsent) ----
// CNIL/GDPR-compliant notice (délibération 2020-091 + recommandation
// 2020-092): strictly necessary cookies are always on, preference cookies
// (theme + math renderer) are opt-in; consent/refusal is stored for 180 days
// (local patch — see extensions/CookieConsent/VENDORED.md). Only the
// `preference` category is enabled; no analytics/marketing cookies are used.
// Geolocation stays OFF (enabling it sends visitor IPs to a third-party API).
wfLoadExtension( 'CookieConsent' );
$wgCookieConsentCategories = [
	'preference' => [
		'namemsg' => 'cookieconsent-category-name-preference',
		'descriptionmsg' => 'cookieconsent-category-desc-preference',
		'selected' => false,
		'disabled' => false,
	],
];

// ---- Same-origin framing for the in-page creation dialogs ----
// "Create it now" / the author panel open the REAL Add* flow in a
// same-origin iframe. MediaWiki's default X-Frame-Options: DENY blocks
// every frame (live error: "… ne permesas al Floorp montri la paĝon …
// enmetita en alian retejon"). SAMEORIGIN keeps the clickjacking guard
// against other origins while allowing the wiki's own dialogs. Mirrors
// production LocalSettings.php (RonzzIT:Deployment/Wikibase).
$wgEditPageFrameOptions = 'SAMEORIGIN';

// Discussion forum (DPLforum, vendored at extensions/DPLforum). Registers
// the Forum: (110) / Forum_talk: (111) namespaces via its extension.json.
wfLoadExtension( 'DPLforum' );

// Forum thread creation (<inputbox type=create> on the boards, vendored at
// extensions/InputBox) — the free-text page-title field; DPLforum's standard
// companion. No DB changes.
wfLoadExtension( 'InputBox' );

// ---- Diagrams (vendored at extensions/Diagrams, see VENDORED.md) ----
// Integrated diagram rendering from wikitext: <uml> (PlantUML), <graphviz>,
// <mscgen> server-side (local binaries), <mermaid> client-side (bundled
// mermaid.js). Mirrors the production LocalSettings.php block (see
// RonzzIT:Deployment/Wikibase on the instance).
//
// Server-side rendering needs the binaries in the wiki container: the CI /
// local stack installs graphviz + mscgen via apt and the pinned PlantUML jar
// via tools/install-plantuml.sh (NOT the apt `plantuml` package — Ubuntu
// noble's 1.2020.2 predates PlantUML's security profiles). The wrapper
// exports PLANTUML_SECURITY_PROFILE=SANDBOX (no local-file access, no URL
// fetching) — the diagram text is arbitrary editor input; the env prefix
// here is belt-and-braces alongside the wrapper.
wfLoadExtension( 'Diagrams' );
$wgDiagramsDefaultFormat = 'svg';
$wgDiagramsLocalCommands['plantuml'] = 'env PLANTUML_SECURITY_PROFILE=SANDBOX /usr/local/bin/plantuml';

// ---- Inline LaTeX math ($...$ / $$...$$, SimpleMathJax, vendored at
// extensions/SimpleMathJax, see its VENDORED.md + docs/decisions/inline-latex-math.md) ----
// Mirrors the production LocalSettings.php block (see
// RonzzIT:Deployment/Wikibase on the instance). Client-side MathJax 4
// rendering: the server never builds HTML from the TeX.
// - $wgSmjUseCdn = false: MathJax is served locally from
//   extensions/SimpleMathJax/resources/MathJax/ — installed by
//   tools/install-mathjax.sh (the repo rule: never fetch from CDNs at
//   runtime). Run that script on the host of this checkout BEFORE booting
//   the stack (the extension dir is a read-only bind mount).
// - $wgSmjExtraInlineMath = $…$ : inline math in prose; $$…$$ display math.
//   <pre>/<code>/SyntaxHighlight blocks are skipped by MathJax, so code with
//   $ stays literal; escape a lone dollar as \$ (SmjDirectMathJax=full).
wfLoadExtension( 'SimpleMathJax' );
$wgSmjUseCdn = false;
$wgSmjExtraInlineMath = [ [ '$', '$' ] ];
$wgSmjDisplayMath = [ [ '$$', '$$' ] ];
// Enables mhchem (`\ce{}` / `\pu{}`) for math in prose, not only the
// <chem>/<math chem> tags: ext.SimpleMathJax.js loads [tex]/mhchem when this
// is true. MathJax's menu exposes the accessibility tools; the defaults keep
// speech/Braille output off (enrich is on, required for the menu items to be
// usable) so a reader opts in from the right-click menu.
$wgSmjUseChem = true;
$wgSmjDirectMathJax = 'full';
$wgSmjEnableMenu = true;
$wgSmjDisplayAlign = 'center';
// Honour the <math> tag's display="block|inline" attribute (upstream
// drops ALL tag attributes otherwise — a display=block tag would silently
// render as inline).
$wgSmjEnableHtmlAttributes = true;
// Instance local patch: no page-wide MathJax on Wikibase entity pages (120/
// 122) — their content preview is rendered by KaTeX; MathJax recurses on
// the injected $$…$$ span. Mirrors production (RonzzIT:Deployment/Wikibase).
$wgSmjDisableNamespaces = [ 120, 122 ];
// Special:Upload has no math; skipping the page-wide MathJax there avoids a
// double tex-chtml.js load on that Special page.
$wgSmjDisablePages = [ 'Special:Upload' ];

// Issue #24 (cite-by-QID): `{{#cite:Q42}}` inside `<ref>` needs the stock
// Cite extension. The WBS image does not bundle Cite — the CI / local stack
// installs it into /var/www/html/extensions/Cite (see .github/workflows/ci.yml
// and dev/README.md). The guard keeps the wiki bootable without it.
if ( is_dir( '/var/www/html/extensions/Cite' ) ) {
	wfLoadExtension( 'Cite' );
}

// WikiEditor — the wikitext toolbar shown on the ordinary Edit page AND on
// the LibreScienceTools "Add section"/"Add section below" append editor
// (`AppendSectionEditPage` IS core's `EditPage`, whose `wpTextbox1` textarea
// WikiEditor's own `EditPage::showEditForm:initial` bootstrap attaches to when
// the user has the `usebetatoolbar` preference). Production loads WikiEditor
// (see siteinfo); the WBS image bundles it. The guard keeps the wiki bootable
// if the image ever drops it — the append editor then degrades to a plain
// textarea (the built-in Show preview / Show changes still work).
if ( is_dir( '/var/www/html/extensions/WikiEditor' ) ) {
	wfLoadExtension( 'WikiEditor' );
}

// ---- GeoGebra (interactive [[File:x.ggb]] embeds, extensions/GeoGebra) ----
// A .ggb is a renamed ZIP; the extension registers the application/geogebra
// MIME + a media handler that emits a SANDBOXED <iframe> pointing at the
// cookie-less player origin (ggb.librescience.org in production). The GeoGebra app
// assets are installed by tools/install-geogebra.sh (gitignored, like the
// MathJax tree). In the dev/CI stack the player is a second static server
// (the `ggb` service, 127.0.0.1:8083) so the cross-origin path is exercised;
// production sets $wgGeoGebraPlayerUrl to https://ggb.librescience.org/player.html.
wfLoadExtension( 'GeoGebra' );
$wgGeoGebraPlayerUrl = 'http://127.0.0.1:8083/player.html';
$wgFileExtensions[] = 'ggb';
$wgTrustedMediaFormats[] = 'application/geogebra';

// ---- CSVTable (uploaded CSV rendered as a wikitable via [[File:x.csv]],
// extensions/CSVTable) ----
// text/csv is a core MIME type; the extension registers the media handler,
// and this instance allows csv uploads. Mirrors the production LocalSettings
// block (RonzzIT:Deployment/Wikibase).
wfLoadExtension( 'CSVTable' );
$wgFileExtensions[] = 'csv';

// ---- InteractiveSvg ({{#interactive-svg:File.svg|300px|center|Caption}},
// extensions/InteractiveSvg) ----
// Inlines an uploaded SVG (the File: bytes are fetched client-side and
// sanitised by the module's bundled DOMPurify) so its inkscape:label
// hotspot/bubble groups are interactive. Width/alignment/caption mimic the
// [[File:…]] image options; the caption row follows {{#animation:}}.
// Mirrors the production LocalSettings block (RonzzIT:Deployment/Wikibase).
wfLoadExtension( 'InteractiveSvg' );
// Production allows SVG uploads ($wgFileExtensions, Aug 21 2026); mirror it
// here so the E2E can upload the fixture.
if ( !in_array( 'svg', $wgFileExtensions, true ) ) {
	$wgFileExtensions[] = 'svg';
}

// ---- Pyodide4MediaWiki (client-side Python execution, extensions/Pyodide4MediaWiki) ----
// Makes `class="pyodide"` SyntaxHighlight blocks executable in the reader's
// browser via Pyodide (CPython/WASM) — a Run control + output panel. The
// distribution is served from the wiki's own origin (resources/pyodide/),
// installed by tools/install-pyodide.sh; run it on the host of this checkout
// BEFORE `up -d` (the extension dir is a read-only bind mount). Mirrors the
// production LocalSettings block (see RonzzIT:Deployment/Wikibase).
wfLoadExtension( 'Pyodide4MediaWiki' );

// ---- Animations ({{#animation:Page}}, extensions/Animations) ----
// JS/SVG animations are CONTENT: a complete HTML document lives in the
// `Animation:` namespace (content model `text`, pasted verbatim) and is served
// verbatim by Special:AnimationFrame into a sandboxed iframe. Adding an
// animation is a page edit — never a code change or a deploy. The sandbox is
// `allow-scripts` WITHOUT `allow-same-origin` (opaque origin: no cookies, no
// parent DOM, no forms, no top navigation); the frame's CSP closes egress
// (connect-src/form-action 'none'). Animation libraries may be uploaded to the
// namespace too (Animation:Lib/<name>.js, served as text/javascript); external
// CDN origins are allowlisted per instance via $wgAnimationScriptSources
// (the documented no-CDN policy exception — see RonzzIT:Deployment/Wikibase).
wfLoadExtension( 'RawHtmlSandboxRenderer' );
wfLoadExtension( 'Animations' );
wfLoadExtension( 'Lego' );
$wgAnimationScriptSources = [ 'https://cdn.jsdelivr.net', 'https://cdnjs.cloudflare.com' ];
// The frame's img-src always allows data: and the wiki's own origin (so an
// animation can show a File: hosted on the wiki); extra image origins go here.
$wgAnimationImageSources = [];

// ---- ReplaceText (vendored at extensions/ReplaceText, REL1_46 v1.8) ----
// The mature Wikimedia global find/replace engine: Special:ReplaceText, the
// `replacetext` right (sysop), SQL LIKE/REGEXP search and the replaceText
// job queue. Vendored unmodified; FindReplace reuses its Search class.
wfLoadExtension( 'ReplaceText' );

// ---- FindReplace (Special:FindReplace, extensions/FindReplace) ----
// Per-occurrence find/replace with case-aware replacement and a fuzzy
// threshold. Single-page mode is for logged-in editors (findreplace-page);
// multi-page mode is administrator-only (findreplace-bulk). The toolbar
// action sits directly below Move.
wfLoadExtension( 'FindReplace' );

// ---- MoveCategory (Special:MoveCategory, extensions/MoveCategory) ----
// Sysop category rename wrapper around ReplaceText's Search: moves the
// Category page without a redirect, rewrites category links via a job queue
// (Template: included by default) and tracks batch progress/status.
wfLoadExtension( 'MoveCategory' );

// Bot-password grants for FindReplace (this MW build ignores extension.json
// "Grants"; $wgGrantPermissions is the instance config). Self-contained so a
// bot password created with just `findreplace-admin` can read/edit and use
// the page. See docs/decisions/findreplace.md.
$wgGrantPermissions['findreplace'] = [
	'read' => true, 'edit' => true, 'createpage' => true, 'minoredit' => true,
	'writeapi' => true, 'findreplace-page' => true,
];
$wgGrantPermissions['findreplace-admin'] = [
	'read' => true, 'edit' => true, 'createpage' => true, 'minoredit' => true,
	'writeapi' => true, 'findreplace-page' => true, 'findreplace-bulk' => true,
];

// Dev-only: surface exception details instead of a bare 500.
$wgShowExceptionDetails = true;

// ---- FOSS namespace (issue #26, FOSS software documentation on-wiki) ----
// Mirrors the production block in LocalSettings.php (see
// RonzzIT:Deployment/Wikibase on the instance).
define( 'NS_FOSS', 2008 ); // free constant id
define( 'NS_FOSS_TALK', 2009 );
$wgExtraNamespaces[NS_FOSS] = 'FOSS';
$wgExtraNamespaces[NS_FOSS_TALK] = 'FOSS_talk';
$wgNamespacesWithSubpages[NS_FOSS] = true; // FOSS:Name/fr static translations
$wgContentNamespaces[] = NS_FOSS;
$wgNamespacesToBeSearchedDefault[NS_FOSS] = true; // custom NS are NOT searched by default

// ---- Person / Source / Collective namespaces (classic pages for items
// created via Special:AddPerson / AddSource / AddCollective) — same pattern
// as FOSS. Mirror the production blocks in LocalSettings.php (see
// RonzzIT:Deployment/Wikibase on the instance).
define( 'NS_PERSON', 2010 ); // free constant id
define( 'NS_PERSON_TALK', 2011 );
$wgExtraNamespaces[NS_PERSON] = 'Person';
$wgExtraNamespaces[NS_PERSON_TALK] = 'Person_talk';
$wgNamespacesWithSubpages[NS_PERSON] = true; // Person:Name/fr static translations
$wgContentNamespaces[] = NS_PERSON;
$wgNamespacesToBeSearchedDefault[NS_PERSON] = true;

define( 'NS_SOURCE', 2012 ); // free constant id
define( 'NS_SOURCE_TALK', 2013 );
$wgExtraNamespaces[NS_SOURCE] = 'Source';
$wgExtraNamespaces[NS_SOURCE_TALK] = 'Source_talk';
$wgNamespacesWithSubpages[NS_SOURCE] = true; // Source:Name/fr static translations
$wgContentNamespaces[] = NS_SOURCE;
$wgNamespacesToBeSearchedDefault[NS_SOURCE] = true;

define( 'NS_COLLECTIVE', 2014 ); // free constant id
define( 'NS_COLLECTIVE_TALK', 2015 );
$wgExtraNamespaces[NS_COLLECTIVE] = 'Collective';
$wgExtraNamespaces[NS_COLLECTIVE_TALK] = 'Collective_talk';
$wgNamespacesWithSubpages[NS_COLLECTIVE] = true; // Collective:Name/fr static translations
$wgContentNamespaces[] = NS_COLLECTIVE;
$wgNamespacesToBeSearchedDefault[NS_COLLECTIVE] = true;

// ---- Software namespace (non-FOSS software classic pages, the FOSS: vs
// Software: split on Special:AddSoftware) — same pattern as FOSS/Person.
define( 'NS_SOFTWARE', 2016 ); // free constant id
define( 'NS_SOFTWARE_TALK', 2017 );
$wgExtraNamespaces[NS_SOFTWARE] = 'Software';
$wgExtraNamespaces[NS_SOFTWARE_TALK] = 'Software_talk';
$wgNamespacesWithSubpages[NS_SOFTWARE] = true; // Software:Name/fr static translations
$wgContentNamespaces[] = NS_SOFTWARE;
$wgNamespacesToBeSearchedDefault[NS_SOFTWARE] = true;

// ---- Agent namespace (classic pages for Special:AddAgent items) ----
// A non-human, non-fictional agentic personality (an AI model, chatbot, bot)
// is a semantic item sitelinked to an Agent:<label> page — the Person:
// pattern, with a label-driven item (no given/family name). Content
// namespace, searchable, subpages for static translations. Mirrors the
// production block in LocalSettings.php (see RonzzIT:Deployment/Wikibase).
define( 'NS_AGENT', 2024 ); // free constant id
define( 'NS_AGENT_TALK', 2025 );
$wgExtraNamespaces[NS_AGENT] = 'Agent';
$wgExtraNamespaces[NS_AGENT_TALK] = 'Agent_talk';
$wgNamespacesWithSubpages[NS_AGENT] = true; // Agent:Name/fr static translations
$wgContentNamespaces[] = NS_AGENT;
$wgNamespacesToBeSearchedDefault[NS_AGENT] = true;

// ---- Animation namespace ({{#animation:}}, extensions/Animations) ----
// A self-contained HTML document per animation, pasted verbatim: the content
// model is `text` so the wikitext parser never touches the page's <script> or
// <style>. The namespace is NOT a content namespace and is not searchable — it
// holds documents, not prose (the article that embeds it carries the text).
//
// NO $wgNamespaceProtection: the sandbox is the security boundary (opaque
// origin, no cookies, no egress, no forms), so editing an animation needs the
// same `edit`/`createpage` as any page. A custom right here is actively wrong —
// a bot password's rights are its user's groups INTERSECTED with its grant
// list, and a custom right is in no grant, so the gate silently locked LLM
// agents out of the one thing the framework exists to let them do. Mirrors the
// production block in LocalSettings.php (see RonzzIT:Deployment/Wikibase).
define( 'NS_ANIMATION', 2020 ); // free constant id
define( 'NS_ANIMATION_TALK', 2021 );
$wgExtraNamespaces[NS_ANIMATION] = 'Animation';
$wgExtraNamespaces[NS_ANIMATION_TALK] = 'Animation_talk';
$wgNamespacesWithSubpages[NS_ANIMATION] = true; // Animation:PolymerBasics/Newman
$wgNamespaceContentModels[NS_ANIMATION] = 'text';

// ---- GeoGebra namespace ({{#geogebra:}}, extensions/GeoGebra) ----
// A GeoGebra: page holds raw GeoGebra commands (content model `text`), one
// per line. {{#geogebra:Page}} embeds it; Special:GeoGebraCommands serves the
// commands to the cookie-less player origin. The namespace is not a content
// namespace and is not searchable — the article that embeds it carries the
// prose. The branded spelling is canonical; `Geogebra:` is an alias.
// No $wgNamespaceProtection (the sandbox is the security boundary; a custom
// right would lock bot passwords out, as with Animation:).
define( 'NS_GEOGEBRA', 2022 ); // free constant id
define( 'NS_GEOGEBRA_TALK', 2023 );
$wgExtraNamespaces[NS_GEOGEBRA] = 'GeoGebra';
$wgExtraNamespaces[NS_GEOGEBRA_TALK] = 'GeoGebra_talk';
$wgNamespacesWithSubpages[NS_GEOGEBRA] = true; // GeoGebra:ActivationFunctions/Sigmoid
$wgNamespaceContentModels[NS_GEOGEBRA] = 'text';
$wgNamespaceAliases['Geogebra'] = NS_GEOGEBRA;
$wgNamespaceAliases['Geogebra_talk'] = NS_GEOGEBRA_TALK;

// ---- Lego namespace (LEGO set pages, build manuals and items) ----
// A Lego: page is a classic wikitext page (infobox {{Lego}} + prose) whose
// item is a LEGO set (LibreScienceTools page-entity kind registered by
// extensions/Lego); the HTML build manual lives at Lego:<page>/manual
// (content model text, rendered by RawHtmlSandboxRenderer). Mirror of the
// production LocalSettings.php block.
define( 'NS_LEGO', 2026 ); // free constant id
define( 'NS_LEGO_TALK', 2027 );
$wgExtraNamespaces[NS_LEGO] = 'Lego';
$wgExtraNamespaces[NS_LEGO_TALK] = 'Lego_talk';
$wgNamespacesWithSubpages[NS_LEGO] = true; // Lego:Page/manual
$wgContentNamespaces[] = NS_LEGO;
$wgNamespacesToBeSearchedDefault[NS_LEGO] = true;


// ---- Forum namespace (DPLforum, discussion forum) ----
// Mirrors the production block in LocalSettings.php (see
// RonzzIT:Deployment/Wikibase on the instance). DPLforum's extension.json
// declares Forum (110) / Forum_talk (111), but namespace constants from
// extension.json are only defined during Setup.php — AFTER LocalSettings.php
// runs — so they must be defined here explicitly (same values; the guard
// matches DPLforum.namespaces.php's own pattern and keeps re-definition
// silent). Custom namespaces are NOT searched by default, so make Forum
// searchable here; subpages MUST be enabled (threads are Forum:<board>/<topic>
// subpages and the preload's [[Category:{{BASEPAGENAME}}]] depends on it —
// without it BASEPAGENAME returns the full title and threads land in a bogus
// category, invisible to the board listing). No $wgExtraNamespaces entries —
// the extension registers the namespaces itself.
if ( !defined( 'NS_FORUM' ) ) {
	define( 'NS_FORUM', 110 );
	define( 'NS_FORUM_TALK', 111 );
}
$wgNamespacesWithSubpages[NS_FORUM] = true;
$wgContentNamespaces[] = NS_FORUM;
$wgNamespacesToBeSearchedDefault[NS_FORUM] = true;

// ---- LanguageBar (automatic languages bar on content pages) ----
// The bar is injected server-side on article views in these namespaces
// (extensions/LanguageBar). Entity (Item:/Property:), Template:, Category:,
// MediaWiki:, Special:, talk, Forum (threads are not translated), and the
// gated RonzzIT:/RonzzInt: namespaces are deliberately excluded. The list
// uses raw namespace ids because the Cheatsheet (2000) / HowItWorks (2002)
// namespaces are a production LocalSettings-only change and are not defined
// in this dev/CI config; the ids are inert here. Mirrors the production
// LocalSettings.php block (see RonzzIT:Deployment/Wikibase on the instance).
wfLoadExtension( 'LanguageBar' );
$wgLanguageBarNamespaces = [ 0, 12, 2000, 2002, 2008, 2010, 2012, 2014, 2016, 2024, 2026 ];

// ---- CodeBlockSpaces (literal spaces in <pre>/<code>, extensions/CodeBlockSpaces) ----
// MediaWiki core's French-space armoring rewrites the space before
// ! ? : ; % into &#160; (NBSP) across the whole parse output — code included.
// The NBSP then leaks into copied code (the SyntaxHighlight copy button
// copies textContent) and silently breaks pasted commands. This extension
// un-arms only <pre>/<code> content via ParserAfterTidy; prose typography is
// untouched. Mirrors the production LocalSettings block (see
// RonzzIT:Deployment/Wikibase on the instance).
wfLoadExtension( 'CodeBlockSpaces' );

// ---- Wikibase client (same-wiki) — mirrors production LocalSettings ----
// Without this the client hooks never run: {{#statements:}} renders nothing
// and the wikibase_item page property is never set (issue #30 discovered
// this in CI: Special:AddSoftware's page↔item mapping silently no-op'd).
$wgEnableWikibaseClient = true;
$wgWBRepoSettings['siteLinkGroups'] = [ 'ronzz' ];
$wgWBClientSettings['siteGlobalID'] = 'wikibase';
$wgWBClientSettings['siteLinkGroups'] = [ 'ronzz' ];
$wgWBClientSettings['repoDatabase'] = false;
$wgWBClientSettings['changesDatabase'] = false;

// ---- Entity descriptions up to 2000 chars (issue follow-up) ----
// Mirrors the production LocalSettings.php addition. The shared `multilang`
// string limit covers labels/descriptions/aliases at the STORAGE level; the
// Add* forms keep the label field at 250 (page titles) and raise only the
// description field. Requires the wbt_text.wbx_text column to be widened to
// VARBINARY(2000) (see the CI ALTER step + the runbook deploy sequence).
$wgWBRepoSettings['string-limits']['multilang']['length'] = 2000;

// ---- Site search suggestions: classic pages, not entity labels ----
// Mirrors production LocalSettings.php. Wikibase's enableEntitySearchUI
// replaces Vector 2022's page-title typeahead with wbsearchentities (entity
// items only), so the on-type dropdown never suggested classic pages.
// Disabling it restores core opensearch (page titles); the Special:Search
// "Items" section (LibreScienceTools) still surfaces entity labels.
$wgWBRepoSettings['enableEntitySearchUI'] = false;

// ---- Issue #35: source files (books etc.) on the upload allow-list ----
// Mirrors the production LocalSettings.php addition (see
// RonzzIT:Deployment/Wikibase on the instance). Needed in dev/CI so the
// page-flow E2E's access-field upload (a PDF fixture) can land.
$wgFileExtensions[] = 'pdf';
$wgFileExtensions[] = 'epub';
$wgFileExtensions[] = 'djvu';
$wgFileExtensions[] = 'txt';

// ---- LEGO / LDraw packages: .zip, .mpd, .ldr uploads (2026-12-21) ----
// brickcad exports a build package as a ZIP plus the LDraw model (.mpd/.ldr).
// MW 1.46 MimeAnalyzer magic-maps every PK zip to application/epub+zip (so a
// .zip upload fails the extension/MIME match), and .mpd/.ldr are text/plain
// with no MimeMap entry. Allow the extensions and normalize both by extension.
// Mirrors production LocalSettings.php.
$wgFileExtensions[] = 'zip';
$wgFileExtensions[] = 'mpd';
$wgFileExtensions[] = 'ldr';
$wgHooks['MimeMagicInit'][] = static function ( $mimeMagic ) {
	$mimeMagic->addExtraTypes( "text/plain mpd ldr\n" );
};
$wgHooks['MimeMagicImproveFromExtension'][] = static function ( $mimeMagic, $ext, &$mime ) {
	if ( strtolower( (string)$ext ) === 'zip' && $mime === 'application/epub+zip' ) {
		$mime = 'application/zip';
	}
};

// ---- Audio/video parity with production (TimedMediaHandler) ----
// Production's TimedMediaHandler auto-registers ogg/ogv/oga/flac/opus/wav/
// webm/mp3/midi/mid/mpg/mpeg and adds mp4/m4a. The dev/CI stack does not load
// TMH, so declare the types the transcoded-audio/video upload path accepts
// explicitly — the URL handling and MIME maps are exercised without a player.
foreach ( [ 'ogg', 'ogv', 'oga', 'webm', 'mp4', 'm4a' ] as $wbMediaExtension ) {
	if ( !in_array( $wbMediaExtension, $wgFileExtensions, true ) ) {
		$wgFileExtensions[] = $wbMediaExtension;
	}
}
unset( $wbMediaExtension );

// ---- Issue #35 download-mode access uploads (CI parity with production) ----
// The access field's `download` mode uploads via UploadFromUrl, which needs
// copy-uploads enabled + the upload_by_url right for logged-in users (the
// page-flow E2E's download-mode regression test exercises it). The
// production IsUploadAllowedFromUrl SSRF closure stays production-only — the
// dev sandbox has no external abuse surface.
$wgAllowCopyUploads = true;
$wgCopyUploadsFromSpecialUpload = true;
$wgGroupPermissions['user']['upload_by_url'] = true;
$wgCopyUploadTimeout = 60;

// ---- URL upload size cap (mirrors production; dev PHP caps at 100M anyway) ----
// URL uploads (UploadFromUrl + the browser-blob fallback) are capped at
// 100 MB; file uploads keep the general cap. MW 1.46's array form needs a
// '*' wildcard for the general/default limit (getMaxUploadSize() without a
// type reads $wgMaxUploadSize['*'] — without it siteinfo maxuploadsize is
// null). Production sets '*'-file=1 GiB, url=100 MB (see
// RonzzIT:Deployment/Wikibase §Uploads/media). The dev php-fpm pool already
// caps everything at 100M (wikibase-php.ini), so this makes the URL cap
// explicit and exercises the same code path as production.
$wgMaxUploadSize = [
	'*' => 100 * 1024 * 1024,
	'file' => 100 * 1024 * 1024,
	'url' => 100 * 1024 * 1024,
];

// ---- Internal-use access files (media gate, CI parity) ----
// Production nginx verifies the signed cookie and the marker directory with
// secure_link/stat. The dev/CI stack runs Apache (no secure_link), so the
// cookie is still issued and the MediaWiki-side behaviour is exercised, but
// the bytes are not gated there. The marker root must be outside the web
// root (the extension validates it).
$wgLibreScienceToolsMediaAuthSecret = 'ci-dev-media-auth-secret-not-a-real-secret';
$wgLibreScienceToolsMediaMarkerDirectory = '/tmp/wikibase-media-markers';

// ---- Animated GIF thumbnails ----
// MediaWiki freezes a GIF thumbnail to its first frame when the total frame
// area exceeds $wgMaxAnimatedGifArea (default 12.5 MP). The instance's
// animations (Bohr atom, Cepheid, heat equation) are 21–31 MP and rendered
// static. Match the instance's 60 MP $wgMaxImageArea (production mirrors
// this pair in LocalSettings.php; see RonzzIT:Deployment/Wikibase).
$wgMaxImageArea = 60000000;
$wgMaxAnimatedGifArea = $wgMaxImageArea;

// ---- Instance licence: CC BY-NC-SA 4.0 ----
// Mirrors production LocalSettings.php (RonzzIT:Deployment/Wikibase). The
// badge is core's bundled 88x31 asset, so no CDN / upload is involved.
$wgRightsUrl = 'https://creativecommons.org/licenses/by-nc-sa/4.0/';
$wgRightsText = 'CC BY-NC-SA 4.0';
$wgRightsIcon = "{$wgResourceBasePath}/resources/assets/licenses/cc-by-nc-sa.png";

// ---- PDF text extraction job queue ----
// Long-running OCR jobs get their own type, drained by a dedicated worker
// (production: a 10-minute root cron). The generic runJobs cycle and the CI
// jobrunner must not pick them up. Production mirrors the two settings in
// LocalSettings.php (RonzzIT:Runbook/Wikibase § PDF text extraction).
$wgJobTypesExcludedFromDefaultQueue[] = 'extractPdfText';
$wgJobTypeConf['extractPdfText'] = [
	'class' => \MediaWiki\JobQueue\JobQueueDB::class,
	'order' => 'timestamp',
	'claimTTL' => 3600,
];

// ---- External-authority fetch fixtures (dev/CI determinism) ----
// The integration stack replays recorded provider responses (see
// extensions/LibreScienceTools/includes/Fetch/FixtureHttpClient.php) so the
// page-flow E2E does not depend on live authority latency/flakiness; unit
// tests cover provider parsing with mocks and tools/fetch-smoke.php covers
// the live endpoints. Production leaves the extension defaults empty (live).
// Record mode: LST_FETCH_FIXTURE_MODE=record LST_FETCH_FIXTURE_DIR=/tmp/fetch-fixtures
// (Apache runs as www-data, which cannot write the runner-owned /config bind
// mount; the CI workflow copies the container /tmp file onto the runner and
// uploads it as the fetch-fixtures artifact; see ci.yml).
$fixtureDir = getenv( 'LST_FETCH_FIXTURE_DIR' );
$wgLibreScienceToolsFetchFixtureDirectory = ( $fixtureDir !== false && $fixtureDir !== '' )
	? $fixtureDir
	: '/var/www/html/extensions/LibreScienceTools/fixtures/fetch';
$fixtureMode = getenv( 'LST_FETCH_FIXTURE_MODE' );
$wgLibreScienceToolsFetchFixtureMode = ( $fixtureMode !== false && $fixtureMode !== '' )
	? $fixtureMode
	: 'replay';

// ---- Outbound HTTP replay seam (dev/CI determinism) ----
// The page-flow E2E must never depend on live internet endpoints. The
// extension's own ProviderClient/WikipediaContent/Nominatim clients are
// fixtured above (FixtureHttpClient, the extension's HTTP interface); the
// TWO remaining live fetches go through MediaWiki core's HttpRequestFactory
// instead — the AddSource website/webpage metadata fetch
// (PageMetadataFetcher::fetch -> UploadFromUrl also uses it) and the
// download-mode access upload (MediaWiki\Upload\UploadFromUrl::fetchFile).
// The MediaWikiServices hook wraps the core factory in
// FixtureHttpRequestFactory, which replays recorded responses from
// http-fixtures.json in the same fixture directory (replay) or records them
// (record). Missing fixtures throw FixtureMissingException loudly — never a
// silent live fallback. Production never sets these vars and its
// LocalSettings leaves the extension defaults empty (live HTTP).
// Record mode: LST_HTTP_FIXTURE_MODE=record LST_HTTP_FIXTURE_DIR=/tmp/http-fixtures
// (Apache runs as www-data and cannot write the runner-owned bind mount; the
// CI workflow copies the container file onto the runner and uploads the
// http-fixtures artifact; see ci.yml).
$httpFixtureDir = getenv( 'LST_HTTP_FIXTURE_DIR' );
$wgLibreScienceToolsHttpFixtureDirectory = ( $httpFixtureDir !== false && $httpFixtureDir !== '' )
	? $httpFixtureDir
	: '/var/www/html/extensions/LibreScienceTools/fixtures/fetch';
$httpFixtureMode = getenv( 'LST_HTTP_FIXTURE_MODE' );
$wgLibreScienceToolsHttpFixtureMode = ( $httpFixtureMode !== false && $httpFixtureMode !== '' )
	? $httpFixtureMode
	: 'replay';
if ( $wgLibreScienceToolsHttpFixtureDirectory !== '' ) {
	$wgHooks['MediaWikiServices'][] = static function ( $services )
		use ( $wgLibreScienceToolsHttpFixtureDirectory, $wgLibreScienceToolsHttpFixtureMode ): void {
		$services->addServiceManipulator(
			'HttpRequestFactory',
			static function ( $factory )
				use ( $wgLibreScienceToolsHttpFixtureDirectory, $wgLibreScienceToolsHttpFixtureMode ) {
				return \LibreScienceTools\Fetch\FixtureHttpRequestFactory::wrap(
					$factory,
					$wgLibreScienceToolsHttpFixtureDirectory,
					$wgLibreScienceToolsHttpFixtureMode
				);
			}
		);
	};
}

if ( file_exists( __DIR__ . '/ronzz-wikibase-config.php' ) ) {
	require_once __DIR__ . '/ronzz-wikibase-config.php';
}
