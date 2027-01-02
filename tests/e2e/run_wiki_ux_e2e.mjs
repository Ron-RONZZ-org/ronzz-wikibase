#!/usr/bin/env node
/**
 * Browser UX E2E for the Sep-2026 UX batch B — Playwright suite (manual /
 * production, like run_math_ux_e2e.mjs). The curl E2E asserts the wiring;
 * this suite exercises the client-side behaviour:
 *
 *   - /File:xxx — the two copy buttons (inline right of the title) copy
 *     `[[File:xxx]]` and the direct media URL to the clipboard;
 *   - a content item's Item: page renders the fetched embed fragment
 *     directly below the entity toolbar (the dogfood math item);
 *   - Special:AddSource — the source-type picker is alphabetical;
 *   - Special:AddCollective/manual — the class select shows human labels,
 *     alphabetical;
 *   - Special:Upload — the file picker is disabled unless the "Source
 *     filename" (File) radio is selected; an empty Author/License shows a
 *     cancellable warning; the form submits through a same-origin fetch
 *     handler; the "Submit and upload another" button carries
 *     name=wpUpload value=another and opens a destination tab, while the
 *     POST runs in the original tab; a stale CSRF token shows the error
 *     inline, refreshes the token, keeps the selected file and closes the
 *     destination tab; a `wbsourcetype` param restores the remembered source
 *     radio; a dropped or pasted image fills the picker + switches to File;
 *   - Vector 2022 + ThemeToggle — the sun/moon button next to the Appearance
 *     menu switches the native day/night theme and the choice survives a
 *     reload;
 *   - Page download — the "Download" button opens PDF / HTML / wikitext
 *     options; PDF opens the print popup (cover-page option), the printed
 *     title drops the namespace + subpage parent, the cover carries the
 *     centered title + authors, and the core sidebar "Printable version"
 *     link opens the same popup WITHOUT firing window.print() (the
 *     capture-phase interception beats core's handler); HTML download is a
 *     standalone document, wikitext download is expanded (no raw
 *     `{{#content:}}`); the button joins the page's toolbar row
 *     (content-page toolbar / .wb-embed-toolbar);
 *   - Archive print cover — a Source:<label>/archivedText page pre-selects the
 *     cover, prints `<h1>{source title} ({class})</h1>` + the archive
 *     provenance line, never the wiki contributors, and names the PDF after
 *     the source work; its H1 namespace name links to Special:EntityIndex;
 *   - Page action toolbar order — the shared order primitive keeps one
 *     left→right sequence (update → internal citation → mention → embed →
 *     citation → print) on the block .wb-embed-toolbar and the inline
 *     .wb-content-page-toolbar (mention → citation → print);
 *   - Section controls + section actions — each heading's [edit] link carries,
 *     each in its own [ ] bracket pair, "Copy internal mention"
 *     (`[[Page#section|`), "Copy URL" (the absolute section URL),
 *     "Add section below" (`action=appendsection&wbsection=<n>`) and
 *     "Delete section" (`action=deletesection&section=<n>`); the append editor
 *     is core's built-in edit surface (the wpTextbox1 textarea + WikiEditor,
 *     Summary, Save / Show preview / Show changes) with NO minor-edit
 *     checkbox, and a blank Summary auto-infers the section-edit comment from
 *     the topmost heading; the delete confirmation shows the section's
 *     wikitext before removal;
 *   - Special:AddSource/law — the "Add more" success popup shows the resolved
 *     "Update basic information" label (not the raw message key), offers
 *     "Copy internal citation", and its "Copy citation" popup stacks above
 *     the dialog (clickable); the law form's URL query-param GET prefill.
 *
 * Usage (from a directory with `playwright` installed):
 *
 *     node run_wiki_ux_e2e.mjs --base-url https://librescience.org \
 *         --user SeedBot --password-file seed/.seedbot.pass [--headed]
 *
 * A real login is needed for Special:Upload. CHROME_PATH can point at an
 * existing chromium binary (skips the managed-browser download).
 *
 * Exit code 0 = all checks passed.
 *
 * License: GPL-2.0-or-later
 */

import { chromium } from 'playwright';
import { readFileSync } from 'node:fs';

function arg(name, def) {
	const i = process.argv.indexOf(name);
	return i >= 0 ? process.argv[i + 1] : def;
}

const BASE_URL = arg('--base-url', 'https://librescience.org');
const API_URL = arg('--api-url', BASE_URL + '/api.php');
const USER = arg('--user');
const PASSWORD_FILE = arg('--password-file');
const HEADED = process.argv.includes('--headed');
const CHROME_PATH = process.env.CHROME_PATH || undefined;

if (!USER || !PASSWORD_FILE) {
	console.error('run_wiki_ux_e2e.mjs: --user and --password-file are required '
		+ '(Special:Upload needs a real login)');
	process.exit(2);
}
const PASSWORD = readFileSync(PASSWORD_FILE, 'utf8').trim();

const failures = [];
const pageErrors = [];
const consoleErrors = [];

function ignoredConsole(msg) {
	const text = msg.text();
	const url = (msg.location && msg.location().url) || '';
	return text.toLowerCase().includes('favicon.ico')
		|| url.toLowerCase().includes('favicon.ico')
		|| text.includes('jquery.ui')
		|| text.includes('Unknown operation')
		|| text.includes('Use of "document.write"')
		|| text.includes('Use of "document.writeln"')
		|| (text.includes('Refused to display') && text.includes('X-Frame-Options'))
		|| text.includes('No version information available for component');
}

async function api(params) {
	const res = await fetch(API_URL + '?' + new URLSearchParams(params), {
		headers: { 'User-Agent': 'ronzz-wikibase-wiki-ux-e2e/1.0' },
	});
	return res.json();
}

/** Click the Download button and pick the PDF entry (the print popup). */
async function openPrintFromDownloadMenu(page) {
	await page.click('#ca-wb-print');
	await page.waitForSelector('.wb-download-menu', { timeout: 10000 });
	await page.click('.wb-download-menu [data-download="pdf"] .oo-ui-buttonElement-button');
	await page.waitForSelector('.wb-print-popup', { timeout: 10000 });
}

/**
 * The wanted controls' ids in a toolbar row, in DOM order — the canonical
 * left→right order is asserted against this. The update button carries no id
 * (`wb-update-basic-btn`), so it is reported as `ca-wb-update-basic`.
 */
async function toolbarOrder(page, barSelector, wanted) {
	return page.$$eval(
		barSelector + ' > *',
		(els, ids) => els
			.map((e) => e.id
				|| (e.classList.contains('wb-update-basic-btn') ? 'ca-wb-update-basic' : null))
			.filter((id) => id && ids.includes(id)),
		wanted
	);
}

/** Open a section icon dropdown and click one of its menu items. */
async function sectionCopy(page, anchor, itemId) {
	await page.click(`[id="wb-section-copy-${anchor}"]`);
	await page.waitForSelector(`.wb-section-menu [id="${itemId}"]`, { timeout: 10000 });
	await page.click(`.wb-section-menu [id="${itemId}"]`);
}

/** Read the href of a section "Add section above/below" menu item. */
async function sectionAddHref(page, anchor, placement) {
	await page.click(`[id="wb-section-add-${anchor}"]`);
	const itemId = `wb-section-add${placement}-${anchor}`;
	await page.waitForSelector(`.wb-section-menu [id="${itemId}"]`, { timeout: 10000 });
	const href = await page.getAttribute(`.wb-section-menu [id="${itemId}"]`, 'href');
	await page.keyboard.press('Escape');
	return href;
}

/** Open the section copy menu and hover the LLM-context item to reveal its flyout. */
async function sectionLlmSubmenu(page, anchor) {
	await page.click(`[id="wb-section-copy-${anchor}"]`);
	await page.waitForSelector(`.wb-section-menu [id="wb-section-copyllm-${anchor}"]`, { timeout: 10000 });
	await page.hover(`.wb-section-menu [id="wb-section-copyllm-${anchor}"]`);
	await page.waitForSelector(`.wb-section-menu-sub [id="wb-section-llm-link-${anchor}"]`, { timeout: 10000 });
}

async function main() {
	// Pick an existing file for the /File: page checks.
	const images = await api({ action: 'query', list: 'allimages', ailimit: '1', format: 'json' });
	const file = images.query?.allimages?.[0];
	if (!file) {
		console.error('run_wiki_ux_e2e.mjs: no File: page on the instance to test');
		process.exit(2);
	}
	const fileName = file.name;
	console.log(`[info] testing with File:${fileName}`);

	const browser = await chromium.launch({ headless: !HEADED, executablePath: CHROME_PATH });
	const context = await browser.newContext();
	await context.grantPermissions([ 'clipboard-read', 'clipboard-write' ], { origin: BASE_URL });
	const page = await context.newPage();
	page.on('pageerror', (err) => pageErrors.push(`[${page.url()}] ${err.stack || String(err)}`));
	page.on('console', (msg) => {
		if ((msg.type() === 'error' || msg.type() === 'warning') && !ignoredConsole(msg)) {
			consoleErrors.push(`[${msg.type()}] ${msg.text()} @ ${(msg.location() || {}).url || ''}`);
		}
	});

	try {
		// --- /File:xxx copy buttons -------------------------------------
		await page.goto(`${BASE_URL}/wiki/File:${encodeURIComponent(fileName.replace(/ /g, '_'))}`,
			{ waitUntil: 'domcontentloaded', timeout: 60000 });
		await page.waitForSelector('#ca-wb-file-copyembed', { timeout: 15000 });
		if (await page.locator('#ca-wb-file-copylink').count() !== 1) {
			failures.push('File: page missing the "Copy direct link" button');
		}
		// The buttons are inline inside the title (not a toolbar row below).
		const inTitle = await page.locator('#firstHeading #ca-wb-file-copyembed').count();
		if (inTitle !== 1) {
			failures.push('File: page copy buttons are not inline inside the title');
		}
		await page.locator('#ca-wb-file-copyembed').click();
		const copiedSnippet = await page.evaluate(() => navigator.clipboard.readText());
		if (copiedSnippet !== `[[File:${fileName}]]`) {
			failures.push(`copy-embed copied ${JSON.stringify(copiedSnippet)}, expected [[File:${fileName}]]`);
		} else {
			console.log('[ok] File: copy-embed button copies the [[File:…]] snippet');
		}
		await page.locator('#ca-wb-file-copylink').click();
		const copiedUrl = await page.evaluate(() => navigator.clipboard.readText());
		if (!copiedUrl.includes('/images/')) {
			failures.push(`copy-link copied ${JSON.stringify(copiedUrl)}, expected a /images/ media URL`);
		} else {
			console.log('[ok] File: copy-link button copies the direct media URL');
		}
		// File: metadata is edited via the "Edit metadata" view action next
		// to Edit (Special:UpdateFile); the inline-toolbar "Update metadata"
		// button is retired.
		const fileMeta = page.locator('#ca-editmetadata a');
		if (await fileMeta.count() !== 1) {
			failures.push('File: page missing the Edit metadata view action');
		} else {
			const metaHref = await fileMeta.getAttribute('href');
			if (!metaHref || !metaHref.includes('Special:UpdateFile/')) {
				failures.push(`File: Edit metadata href is ${JSON.stringify(metaHref)}, expected Special:UpdateFile`);
			} else {
				console.log('[ok] File: Edit metadata links to Special:UpdateFile');
			}
		}
		if (await page.locator('.wb-update-basic-btn').count() !== 0) {
			failures.push('File: page still renders the retired Update metadata toolbar button');
		}

		// --- File: "Open in a new tab" + no fullscreen --------------------
		const openLink = page.locator('#ca-wb-file-open');
		if (await openLink.count() !== 1) {
			failures.push('File: page missing the "Open in a new tab" button');
		} else {
			const href = await openLink.getAttribute('href');
			const target = await openLink.getAttribute('target');
			if (!href || !href.includes('/images/')) {
				failures.push(`open-in-new-tab href is ${JSON.stringify(href)}, expected a /images/ media URL`);
			} else if (target !== '_blank') {
				failures.push(`open-in-new-tab target is ${JSON.stringify(target)}, expected _blank`);
			} else {
				console.log('[ok] File: open-in-new-tab button points at the raw media URL');
			}
		}
		const pdfs = await api({
			action: 'query', list: 'allimages', aimime: 'application/pdf',
			ailimit: '1', format: 'json',
		});
		const pdf = pdfs.query?.allimages?.[0];
		if (!pdf) {
			console.log('[info] no PDF file on the instance — skipping PDF viewer check');
		} else {
			await page.goto(`${BASE_URL}/wiki/File:${encodeURIComponent(pdf.name.replace(/ /g, '_'))}`,
				{ waitUntil: 'domcontentloaded', timeout: 60000 });
			await page.waitForSelector('.wb-pdf-viewer iframe', { timeout: 15000 });
			if (await page.locator('.wb-pdf-fullscreen-btn').count() !== 0) {
				failures.push('PDF fullscreen button is still rendered (the feature must be gone)');
			} else if (await page.locator('.wb-pdf-toolbar').count() !== 0) {
				failures.push('PDF viewer toolbar is still rendered');
			} else {
				console.log('[ok] PDF File page renders the native iframe with no fullscreen control');
			}
		}

		// --- classic content page: "Copy internal mention" ---------------
		// The toolbar is inline inside the title (the File: page pattern) and
		// copies a [[Page name]] internal link. In the Main namespace the
		// first letter is lowercased (sentence case) UNLESS the page is in
		// Category:Proper name — "Classical mechanics" becomes
		// [[classical mechanics]], while a categorised page keeps its
		// capital initial.
		const mentionCases = [
			[ 'Classical_mechanics', '[[classical mechanics]]' ],
		];
		for ( const [ pageName, expected ] of mentionCases ) {
			await page.goto(`${BASE_URL}/wiki/${pageName}`, { waitUntil: 'domcontentloaded', timeout: 60000 });
			await page.waitForSelector('#ca-wb-content-copymention', { timeout: 15000 });
			if (await page.locator('#firstHeading #ca-wb-content-copymention').count() !== 1) {
				failures.push(`content-page copy-mention button is not inline inside the title (${pageName})`);
			}
			await page.locator('#ca-wb-content-copymention').click();
			const copiedRef = await page.evaluate(() => navigator.clipboard.readText());
			if (copiedRef !== expected) {
				failures.push(`copy-mention on ${pageName} copied ${JSON.stringify(copiedRef)}, expected ${expected}`);
			} else {
				console.log(`[ok] content-page copy-mention button copies ${expected} (${pageName})`);
			}
			// Right-click → "Capitalise first letter" copies the page name's
			// initial uppercased (namespace untouched; the target resolves to
			// the same page under MediaWiki's first-letter case rule).
			const capitalized = expected.replace(/^(\[\[)(\p{Ll})/u, (m, open, first) => open + first.toUpperCase());
			await page.locator('#ca-wb-content-copymention').click({ button: 'right' });
			await page.waitForSelector('.wb-mention-menu', { timeout: 5000 });
			await page.locator('.wb-mention-menu-item', { hasText: 'Capitalise first letter' }).click();
			const copiedCapitalized = await page.evaluate(() => navigator.clipboard.readText());
			if (copiedCapitalized !== capitalized) {
				failures.push(`capitalise-first-letter on ${pageName} copied ${JSON.stringify(copiedCapitalized)}, expected ${capitalized}`);
			} else {
				console.log(`[ok] right-click Capitalise first letter copies ${capitalized} (${pageName})`);
			}
		}

		// --- Template page: "Copy embed code" + the Hidden-proof mask icon ---
		await page.goto(`${BASE_URL}/wiki/Template:Hidden_proof`, { waitUntil: 'domcontentloaded', timeout: 60000 });
		await page.waitForSelector('#ca-wb-template-copyembed', { timeout: 15000 });
		if (await page.locator('#firstHeading #ca-wb-template-copyembed').count() !== 1) {
			failures.push('Template: page copy-embed button is not inline inside the title');
		}
		if (await page.locator('.wb-content-page-toolbar #ca-wb-print').count() !== 1) {
			failures.push('download button is not inside the Template page toolbar row');
		}
		await page.locator('#ca-wb-template-copyembed').click();
		const copiedTemplate = await page.evaluate(() => navigator.clipboard.readText());
		if (copiedTemplate !== '{{Hidden proof}}') {
			failures.push(`Template: copy-embed copied ${JSON.stringify(copiedTemplate)}, expected {{Hidden proof}}`);
		} else {
			console.log('[ok] Template: copy-embed copies the transclusion snippet');
		}

		// The Hidden-proof toggle carries a CSS mask icon (theme-adaptive via
		// currentColor); "Vector space" is a stable page that transcludes it.
		await page.goto(`${BASE_URL}/wiki/Vector_space`, { waitUntil: 'domcontentloaded', timeout: 60000 });
		const toggle = page.locator('.wb-hidden-proof .mw-collapsible-toggle').first();
		await toggle.waitFor({ timeout: 15000 });
		const mask = await toggle.evaluate((el) => {
			const style = getComputedStyle(el, '::before');
			return {
				content: style.content,
				mask: style.maskImage || style.webkitMaskImage || '',
			};
		});
		if (!mask.content || mask.content === 'none' || mask.content === 'normal') {
			failures.push('Hidden-proof toggle has no ::before icon');
		} else if (!mask.mask || mask.mask === 'none') {
			failures.push('Hidden-proof toggle ::before has no mask image');
		} else {
			console.log('[ok] Hidden-proof toggle renders the CSS mask icon');
		}

		// The "Download" button joins the CONTENT-page toolbar row
		// (wbPrintToolbar='content') together with mention/citation — one row.
		await page.goto(`${BASE_URL}/wiki/Main_Page`, { waitUntil: 'domcontentloaded', timeout: 60000 });
		await page.waitForSelector('#ca-wb-print', { timeout: 15000 });
		if (await page.locator('.wb-content-page-toolbar #ca-wb-print').count() !== 1) {
			failures.push('download button is not inside the content-page toolbar on a content page');
		} else {
			console.log('[ok] download button joins the content-page toolbar row');
		}

		// --- Vector 2022 + ThemeToggle ---------------------------------
		// The quick sun/moon toggle lives next to the Appearance menu. The
		// choice must survive a reload (anonymous users persist it in the
		// core client-preference cookie).
		const isVector2022 = await page.evaluate(() =>
			document.body.classList.contains('skin-vector-2022'));
		if (isVector2022) {
			await page.waitForSelector('#wb-theme-toggle', { timeout: 15000 });
			if (await page.locator('.vector-user-links-main #wb-theme-toggle').count() !== 1) {
				failures.push('ThemeToggle button is not in the Vector 2022 user links');
			}
			const before = await page.evaluate(() =>
				document.documentElement.classList.contains('skin-theme-clientpref-night'));
			await page.click('#wb-theme-toggle');
			const after = await page.evaluate(() =>
				document.documentElement.classList.contains('skin-theme-clientpref-night'));
			if (after === before) {
				failures.push('ThemeToggle did not change the effective theme');
			}
			await page.reload({ waitUntil: 'domcontentloaded' });
			await page.waitForSelector('#wb-theme-toggle', { timeout: 15000 });
			const persisted = await page.evaluate(() =>
				document.documentElement.classList.contains('skin-theme-clientpref-night'));
			if (persisted !== after) {
				failures.push('ThemeToggle choice did not persist across a reload');
			} else {
				console.log('[ok] ThemeToggle switches the Vector 2022 day/night theme and persists');
			}
			// Restore day mode for the rest of the suite.
			if (persisted) {
				await page.click('#wb-theme-toggle');
			}
		} else {
			console.log('[skip] Vector 2022 is not the active skin (ThemeToggle checks skipped)');
		}

		// --- AddSource "Final label" preview readability in dark mode -----
		// The preview must use theme tokens: hard-coded #202122 text on the
		// themed (dark) surface made the final label invisible (the "Final
		// label rendered blank" report).
		if (isVector2022) {
			await page.goto(`${BASE_URL}/wiki/Special:AddSource/document/manual`,
				{ waitUntil: 'domcontentloaded', timeout: 60000 });
			const titleInput = page.locator('input[name="wptitle"]');
			try {
				await titleInput.waitFor({ timeout: 20000 });
				// Force night, fill the title, then compare the preview text
				// and surface colours.
				const nightNow = () => page.evaluate(() =>
					document.documentElement.classList.contains('skin-theme-clientpref-night'));
				if (!await nightNow()) {
					await page.click('#wb-theme-toggle');
				}
				await titleInput.fill('Dark label preview E2E');
				await page.waitForTimeout(400);
				const contrast = await page.evaluate(() => {
					const textEl = document.querySelector('.wb-label-preview-text');
					const boxEl = document.querySelector('.wb-label-preview');
					if (!textEl || !boxEl) return null;
					const rgb = (css) => (css.match(/\d+/g) || []).slice(0, 3).map(Number);
					const lum = ([r, g, b]) => {
						const f = (v) => {
							v /= 255;
							return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4;
						};
						return 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b);
					};
					const text = getComputedStyle(textEl).color;
					const bg = getComputedStyle(boxEl).backgroundColor;
					const [l1, l2] = [lum(rgb(text)), lum(rgb(bg))].sort((a, b) => b - a);
					return {
						text, bg,
						value: textEl.textContent,
						ratio: (l1 + 0.05) / (l2 + 0.05)
					};
				});
				if (!contrast || !contrast.value.includes('Dark label preview E2E') || contrast.ratio < 3) {
					failures.push(`label preview unreadable in dark mode: ${JSON.stringify(contrast)}`);
				} else {
					console.log(`[ok] label preview readable in dark mode (contrast ${contrast.ratio.toFixed(1)}:1)`);
				}
				// Restore day mode for the remaining checks.
				if (await nightNow()) {
					await page.click('#wb-theme-toggle');
				}
			} catch (e) {
				failures.push(`label preview dark-mode check failed: ${e.message}`);
			}
		}

		// --- audited house surfaces readable in dark mode ------------------
		// House CSS must use Codex tokens (tests/Unit/ThemeTokensTest guards
		// the source); this checks the rendered contrast of the surfaces the
		// night theme remaps — the AddPerson place-of-birth banner was the
		// reported invisible-text case.
		if (isVector2022) {
			await page.goto(`${BASE_URL}/wiki/Special:AddPerson/manual`,
				{ waitUntil: 'domcontentloaded', timeout: 60000 });
			try {
				const nightNow = () => page.evaluate(() =>
					document.documentElement.classList.contains('skin-theme-clientpref-night'));
				if (!await nightNow()) {
					await page.click('#wb-theme-toggle');
				}
				await page.evaluate(async () => {
					await new Promise((r) => mw.loader.using([
						'ext.libreScienceTools.embed',
						'ext.libreScienceTools.uploadmeta',
						'ext.libreScienceTools.gadget',
						'ext.libreScienceTools.sitelinktab',
					], r));
					const host = document.createElement('div');
					host.id = 'wb-theme-audit-fixture';
					host.innerHTML = `
						<div class="wb-entity-confirm"><span class="wb-entity-confirm-line">confirm</span></div>
						<div class="wb-uploadmeta-preview"><span class="wb-uploadmeta-size">size</span></div>
						<div class="wb-embed"><span class="wb-embed-footer">footer</span></div>
						<div class="wb-form-preview-box"><div class="wb-form-preview-title">title</div></div>
						<div class="wb-embed-toolbar"><button type="button" class="wb-embed-toolbar-btn">button</button></div>
						<div class="wb-citation-popup-preview">citation</div>`;
					document.body.appendChild(host);
				});
				const checks = await page.evaluate(() => {
					const rgb = (css) => (String(css).match(/\d+/g) || []).slice(0, 3).map(Number);
					const lum = ([r, g, b]) => {
						const f = (v) => {
							v /= 255;
							return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4;
						};
						return 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b);
					};
					const effectiveBg = (el) => {
						let node = el;
						while (node) {
							const bg = getComputedStyle(node).backgroundColor;
							if (bg && bg !== 'rgba(0, 0, 0, 0)' && bg !== 'transparent') {
								return bg;
							}
							node = node.parentElement;
						}
						return getComputedStyle(document.body).backgroundColor || '#fff';
					};
					const pairs = [
						['.wb-entity-confirm-line', '.wb-entity-confirm'],
						['.wb-uploadmeta-size', '.wb-uploadmeta-preview'],
						['.wb-embed-footer', '.wb-embed'],
						['.wb-form-preview-title', '.wb-form-preview-box'],
						['.wb-embed-toolbar-btn', '.wb-embed-toolbar-btn'],
						['.wb-citation-popup-preview', '.wb-citation-popup-preview'],
					];
					return pairs.map(([sel, bgSel]) => {
						const el = document.querySelector('#wb-theme-audit-fixture ' + sel);
						if (!el) return { sel, missing: true };
						const bgEl = bgSel === sel ? el : document.querySelector('#wb-theme-audit-fixture ' + bgSel);
						const text = getComputedStyle(el).color;
						const bg = effectiveBg(bgEl || el);
						const [l1, l2] = [lum(rgb(text)), lum(rgb(bg))].sort((a, b) => b - a);
						return { sel, text, bg, ratio: (l1 + 0.05) / (l2 + 0.05) };
					});
				});
				let auditOk = true;
				for (const c of checks) {
					if (c.missing) {
						auditOk = false;
						failures.push(`dark-mode audit fixture missing ${c.sel}`);
					} else if (c.ratio < 3) {
						auditOk = false;
						failures.push(`dark-mode contrast too low for ${c.sel}: ${JSON.stringify(c)}`);
					}
				}
				if (auditOk) {
					console.log('[ok] audited house surfaces readable in dark mode');
				}
				await page.evaluate(() => document.getElementById('wb-theme-audit-fixture')?.remove());
				if (await nightNow()) {
					await page.click('#wb-theme-toggle');
				}
			} catch (e) {
				failures.push(`dark-mode audit failed: ${e.message}`);
			}
		}

		// --- sitewide typeahead: classic pages, not entities ---------------
		// Wikibase's enableEntitySearchUI replaces Vector's page-title
		// typeahead with wbsearchentities (entities only). The instance
		// disables it, so typing a page-title fragment must suggest the
		// classic page and must NOT call wbsearchentities.
		{
			const wbEntityRequests = [];
			const openSearchRequests = [];
			const recordWb = (req) => {
				if (req.url().includes('wbsearchentities')) wbEntityRequests.push(req.url());
				if (/[?&]action=opensearch(&|$)/.test(req.url())) openSearchRequests.push(req.url());
			};
			page.on('request', recordWb);
			try {
				await page.goto(`${BASE_URL}/wiki/Main_Page`, { waitUntil: 'domcontentloaded', timeout: 60000 });
				const searchInput = page.locator('#searchInput');
				await searchInput.waitFor({ timeout: 20000 });
				await searchInput.click();
				await searchInput.fill('Main Pa');
				await page.waitForFunction(() => {
					const menu = document.querySelector('.cdx-typeahead-search__menu, .cdx-menu');
					return menu && /Main Page/.test(menu.textContent);
				}, { timeout: 20000 });
				console.log('[ok] typeahead suggests the classic page "Main Page"');
			} catch (e) {
				failures.push(`typeahead did not suggest the classic page: ${e.message}`);
			} finally {
				page.off('request', recordWb);
			}
			if (wbEntityRequests.length > 0) {
				failures.push(`${wbEntityRequests.length} wbsearchentities request(s) fired — the entity search UI is still enabled (expected classic-page opensearch only)`);
			} else if (openSearchRequests.length === 0) {
				failures.push('typeahead did not call action=opensearch (the classic-page search client is not wired)');
			} else {
				console.log('[ok] typeahead uses action=opensearch classic-page suggestions (no wbsearchentities)');
			}
		}

		// The "Add section" page action is editor-only: check it on the
		// scratch content page AFTER the login below (an anonymous visitor on
		// the protected Main_Page legitimately has no edit action).

		// --- classic content page: "Copy citation" popup -----------------
		// A classic content page offers "Copy citation" (citing the PAGE —
		// title + URL + last-revision date); clicking it opens the shared
		// citation popup with the APA (default) preview.
		await page.goto(`${BASE_URL}/wiki/Main_Page`, { waitUntil: 'domcontentloaded', timeout: 60000 });
		await page.waitForSelector('#ca-wb-content-copycite', { timeout: 15000 });
		await page.locator('#ca-wb-content-copycite').click();
		try {
			await page.waitForSelector('.wb-citation-popup', { state: 'attached', timeout: 15000 });
			await page.waitForFunction(() => {
				const el = document.querySelector('.wb-citation-popup-preview');
				return el && /http/.test(el.textContent);
			}, { timeout: 15000 });
			const citeText = await page.locator('.wb-citation-popup-preview').innerText();
			if (!citeText.includes('Main Page')) {
				failures.push(`citation popup preview missing the page title: ${JSON.stringify(citeText)}`);
			} else {
				console.log('[ok] content-page Copy citation popup shows the APA citation');
			}
		} catch (e) {
			failures.push('content-page Copy citation popup did not show a citation preview');
		}

		// --- Item page: "Copy claim" popup -------------------------------
		// The toolbar lists the item's statement properties and copies the
		// page-quoting snippet for the chosen one.
		await page.goto(`${BASE_URL}/wiki/Item:Q99`, { waitUntil: 'domcontentloaded', timeout: 60000 });
		try {
			await page.waitForSelector('#ca-wb-claim', { timeout: 15000 });
			await page.locator('#ca-wb-claim').click();
			await page.waitForSelector('.wb-claim-popup-item', { timeout: 15000 });
			const claimButtons = await page.locator('.wb-claim-popup-item').count();
			if (claimButtons < 1) {
				failures.push('Copy claim popup listed no properties');
			} else {
				await page.locator('.wb-claim-popup-item').first().click();
				const snippet = await page.evaluate(() => navigator.clipboard.readText());
				if (!/^\{\{#statements:.+\}\}$/.test(snippet)) {
					failures.push(`Copy claim copied ${JSON.stringify(snippet)}, expected a {{#statements:…}} snippet`);
				} else {
					console.log(`[ok] Copy claim copies ${snippet}`);
				}
			}
		} catch (e) {
			failures.push('Copy claim popup failed: ' + e.message);
		}

		// --- Item: content-item rendered preview -------------------------
		// A content item (quotation/math/code) has no classic page; its
		// Item page must render the fetched embed fragment directly BELOW
		// the entity toolbar. The dogfood math item ("Euler's identity") is
		// the fixture.
		const found = await api({
			action: 'wbsearchentities', search: "Euler's identity", language: 'en',
			type: 'item', format: 'json',
		});
		const mathItem = (found.search || []).find((r) => r.label === "Euler's identity");
		if (!mathItem) {
			failures.push('content preview: dogfood math item "Euler\'s identity" not found');
		} else {
			await page.goto(`${BASE_URL}/wiki/Item:${mathItem.id}`, { waitUntil: 'domcontentloaded', timeout: 60000 });
			try {
				await page.waitForSelector('.wb-content-preview', { timeout: 20000 });
				// The preview content is fetched asynchronously — wait for the
				// embed fragment before measuring the layout.
				await page.waitForSelector('.wb-content-preview .wb-embed', { timeout: 20000 });
				const preview = await page.evaluate(() => {
					const el = document.querySelector('.wb-content-preview');
					const toolbar = document.querySelector('.wb-embed-toolbar');
					const contentText = document.querySelector('#mw-content-text');
					const h1 = document.querySelector('#firstHeading');
					const rect = h1.getBoundingClientRect();
					const lineHeight = parseFloat(getComputedStyle(h1).lineHeight) || 0;
					const beforeContentText = contentText && el
						? (el.compareDocumentPosition(contentText) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0
						: false;
					return {
						embed: el ? el.querySelectorAll('.wb-embed').length : 0,
						below: toolbar && el
							? (toolbar.compareDocumentPosition(el) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0
							: false,
						// The regressions (Item:Q2274, Vector 2022): (a) the
						// preview/toolbar inserted after #firstHeading were flex
						// items INSIDE .vector-page-titlebar; (b) a sibling of
						// #bodyContent landed in the wrong CSS-grid column and
						// squeezed the content column. They must live inside
						// #bodyContent, before #mw-content-text.
						previewInTitlebar: !!(el && el.closest('.vector-page-titlebar')),
						toolbarInTitlebar: !!(toolbar && toolbar.closest('.vector-page-titlebar')),
						previewInBodyContent: !!(el && el.closest('#bodyContent')),
						beforeContentText,
						h1Width: Math.round(rect.width),
						h1Height: Math.round(rect.height),
						h1LineHeight: Math.round(lineHeight),
					};
				});
				const titleSqueezed = preview.h1LineHeight > 0
					&& preview.h1Height > preview.h1LineHeight * 3;
				if (preview.embed === 0) {
					failures.push('Item: content preview did not render the embed fragment');
				} else if (!preview.below) {
					failures.push('Item: content preview is not below the entity toolbar');
				} else if (preview.previewInTitlebar || preview.toolbarInTitlebar) {
					failures.push('Item: content preview/toolbar is inside the Vector 2022 titlebar (it must sit below the page-title chrome)');
				} else if (!preview.previewInBodyContent || !preview.beforeContentText) {
					failures.push('Item: content preview/toolbar is not inside #bodyContent before #mw-content-text (wrong Vector 2022 grid column)');
				} else if (titleSqueezed || preview.h1Width < 250) {
					failures.push(`Item: page title is squeezed (${preview.h1Width}px wide, ${preview.h1Height}px tall, line-height ${preview.h1LineHeight}px)`);
				} else {
					console.log(`[ok] ${mathItem.id} renders the embed preview below the entity toolbar; title ${preview.h1Width}x${preview.h1Height}`);
				}
			} catch (e) {
				failures.push('Item: content preview block never appeared');
			}
		}

		// --- File: page upload hand-off fallback -------------------------
		// Without clipboard-write permission the page-load auto-copy is
		// blocked, so the hand-off must render a persistent one-click copy
		// notice instead of silently doing nothing. This context grants NO
		// clipboard permission (the granted context above would mask it).
		const plainContext = await browser.newContext();
		await plainContext.addInitScript(() => {
			try {
				Object.defineProperty(navigator, 'clipboard', {
					value: { writeText: () => Promise.reject(new Error('clipboard blocked for the E2E')) },
				});
			} catch (e) { /* ignore */ }
			document.execCommand = () => false;
		});
		const plainPage = await plainContext.newPage();
		plainPage.on('pageerror', (err) => pageErrors.push(`[${plainPage.url()}] ${err.stack || String(err)}`));
		try {
			await plainPage.goto(
				`${BASE_URL}/wiki/File:${encodeURIComponent(fileName.replace(/ /g, '_'))}?wbuploadcopy=1`,
				{ waitUntil: 'domcontentloaded', timeout: 60000 });
			await plainPage.waitForSelector('#wb-uploadcopy-notice', { timeout: 15000 });
			if (await plainPage.locator('#wb-uploadcopy-copy').count() !== 1) {
				failures.push('upload hand-off fallback notice missing its copy button');
			} else {
				console.log('[ok] upload hand-off renders the one-click copy fallback when the clipboard is blocked');
			}
		} catch (e) {
			failures.push('upload hand-off did not render the clipboard-blocked copy fallback notice');
		} finally {
			await plainContext.close();
		}

		// --- Special:AddSource picker order -----------------------------
		await page.goto(`${BASE_URL}/wiki/Special:AddSource`, { waitUntil: 'domcontentloaded', timeout: 60000 });
		// The radio options are rendered CLIENT-SIDE by the OOUI auto-infusion
		// (the server HTML only carries data-ooui) — wait for an infused
		// option, not the pre-infusion wrapper.
		await page.waitForSelector('#mw-input-wpclass .oo-ui-radioOptionWidget', { timeout: 15000 });
		const sourceLabels = await page.locator('#mw-input-wpclass .oo-ui-radioOptionWidget .oo-ui-labelElement-label')
			.allInnerTexts();
		const sourceLabelsTrimmed = sourceLabels.map((s) => s.trim()).filter(Boolean);
		if (sourceLabelsTrimmed.length < 10) {
			failures.push(`AddSource picker rendered only ${sourceLabelsTrimmed.length} options`);
		} else if (JSON.stringify(sourceLabelsTrimmed) !== JSON.stringify([...sourceLabelsTrimmed].sort((a, b) => a.toLowerCase().localeCompare(b.toLowerCase())))) {
			failures.push(`AddSource picker not alphabetical: ${JSON.stringify(sourceLabelsTrimmed)}`);
		} else {
			console.log('[ok] Special:AddSource picker is alphabetical');
		}

		// --- Special:AddSource multi-access editor ----------------------
		// Regression: the editor used to mount a hand-styled raw <button>
		// and build its type radios with `items` (a RadioSelectInputWidget
		// option key OOUI ignores), so no radios rendered, the value was
		// empty, and "Add access" posted mode=url without a url
		// (apierror-missingparam-url).
		try {
			await page.goto(`${BASE_URL}/wiki/Special:AddSource/book/manual`,
				{ waitUntil: 'domcontentloaded', timeout: 60000 });
			const mount = page.locator('.wb-access-editor .wb-access-add-mount');
			await mount.locator('.oo-ui-buttonElement').waitFor({ timeout: 15000 });
			const addButton = mount.locator('.oo-ui-buttonElement-button');
			if (await addButton.count() !== 1) {
				failures.push('Add access is not rendered as an OOUI button');
			} else {
				console.log('[ok] Add access is an OOUI button');
			}
			let uploadRequests = 0;
			page.on('request', (req) => {
				if (/[?&]action=accessupload\b/.test(req.url())) {
					uploadRequests += 1;
				}
			});
			await addButton.click();
			const dialog = page.locator('.wb-access-dialog');
			await dialog.waitFor({ timeout: 15000 });
			const typeGroup = dialog.locator('.oo-ui-radioSelectInputWidget').first();
			const typeRadioCount = await typeGroup.locator('input[type="radio"]').count();
			if (typeRadioCount !== 2) {
				failures.push(`access dialog rendered ${typeRadioCount} type radios, expected 2`);
			} else {
				console.log('[ok] access dialog renders real type radio inputs');
			}
			// Default type = URL: adding one produces a card and no upload.
			await dialog.locator('.wb-access-url-section input[type="text"].oo-ui-inputWidget-input')
				.fill('https://example.org/access-editor-ux');
			await dialog.locator('.wb-access-dialog-actions .oo-ui-buttonElement').first().click();
			await page.locator('.wb-access-card-label', { hasText: 'url1:' }).waitFor({ timeout: 10000 });
			console.log('[ok] access dialog adds a URL entry card');

			// Reopen, choose File without a file: the client must show the
			// inline error, never call action=accessupload.
			await addButton.click();
			const dialog2 = page.locator('.wb-access-dialog');
			await dialog2.waitFor({ timeout: 15000 });
			await dialog2.locator('.oo-ui-radioSelectInputWidget').first()
				.locator('.oo-ui-radioOptionWidget').nth(1).click();
			const accessLayout = await dialog2.evaluate(() => {
				const helps = Array.from(
					document.querySelectorAll('.wb-access-dialog .oo-ui-fieldLayout-help')
				).map((help) => {
					const rect = help.getBoundingClientRect();
					const label = help.parentElement.querySelector(':scope > .oo-ui-labelElement-label');
					return {
						visible: rect.width > 0 && rect.height > 0,
						afterLabel: label
							? rect.left - label.getBoundingClientRect().right
							: 0,
					};
				}).filter((help) => help.visible);
				const body = document.querySelector('.wb-access-dialog')
					.closest('.oo-ui-window-body');
				return { helps, overflow: body ? body.scrollWidth - body.clientWidth : 0 };
			});
			if (accessLayout.helps.length === 0) {
				failures.push('access dialog rendered no visible field help');
			} else if (accessLayout.helps.some((help) => help.afterLabel < 0)) {
				failures.push('access dialog field help is not after its label text');
			} else if (accessLayout.overflow > 0) {
				failures.push(`access dialog overflows horizontally by ${accessLayout.overflow}px`);
			} else {
				console.log('[ok] access dialog help icons sit after the label text');
			}
			const internalStatus = await page.evaluate(
				() => mw.msg('libresciencetools-access-login-only'));
			if (internalStatus !== 'internal') {
				failures.push(`access status label is ${JSON.stringify(internalStatus)}, expected "internal"`);
			} else {
				console.log('[ok] access status label is "internal"');
			}
			await dialog2.locator('.wb-access-dialog-actions .oo-ui-buttonElement').first().click();
			const statusText = (await dialog2.locator('.wb-access-status').innerText()).trim();
			if (!/Select a file to upload/i.test(statusText)) {
				failures.push(`access dialog missing the no-file error: ${JSON.stringify(statusText)}`);
			} else {
				console.log('[ok] access dialog blocks a file entry without a file');
			}
			if (uploadRequests !== 0) {
				failures.push(`access dialog called accessupload ${uploadRequests} time(s) before a file was chosen`);
			}
			await dialog2.locator('.wb-access-dialog-actions .oo-ui-buttonElement').last().click();
		} catch (e) {
			failures.push('AddSource multi-access editor check failed: ' + e.message);
		}

		// --- Special:AddCollective class select -------------------------
		await page.goto(`${BASE_URL}/wiki/Special:AddCollective/manual`, { waitUntil: 'domcontentloaded', timeout: 60000 });
		// OOUI DropdownInputWidget = a VISUALLY HIDDEN native <select> (the
		// visible handle is a <span>), so its <option>s are never "visible"
		// to Playwright — wait for them ATTACHED (allInnerTexts reads them
		// regardless of visibility).
		await page.waitForSelector('#mw-input-wpclass option', { state: 'attached', timeout: 15000 });
		const classLabels = (await page.locator('#mw-input-wpclass option').allInnerTexts())
			.map((s) => s.trim()).filter(Boolean);
		if (classLabels.includes('groupOfHumans')) {
			failures.push('AddCollective class select still shows raw camelCase keys');
		} else if (!classLabels.includes('Intergovernmental organization')) {
			failures.push(`AddCollective class select missing human labels: ${JSON.stringify(classLabels)}`);
		} else if (JSON.stringify(classLabels) !== JSON.stringify([...classLabels].sort((a, b) => a.toLowerCase().localeCompare(b.toLowerCase())))) {
			failures.push(`AddCollective class select not alphabetical: ${JSON.stringify(classLabels)}`);
		} else {
			console.log('[ok] Special:AddCollective class select: human labels, alphabetical');
		}

		// --- Special:Upload (login) -------------------------------------
		await page.goto(`${BASE_URL}/wiki/Special:UserLogin`, { waitUntil: 'domcontentloaded', timeout: 60000 });
		await page.fill('#wpName1', USER);
		await page.fill('#wpPassword1', PASSWORD);
		await Promise.all([
			page.waitForLoadState('domcontentloaded'),
			page.click('#wpLoginAttempt'),
		]);
		// The startup module may still be loading after DOMContentLoaded on a
		// cold ResourceLoader cache; wait for the mw.loader API the next
		// evaluate uses.
		await page.waitForFunction(() =>
			window.mw && window.mw.loader && typeof window.mw.loader.using === 'function');

		// The explicit opt-out (requires the login above): a Main-namespace
		// page in the hidden Category:Proper name keeps its capital initial.
		// The category is created idempotently (the ephemeral CI stack has no
		// wiki_pages content; production already has it) and the scratch page
		// is deleted.
		const properNameTitle = `ProperNameUX${Date.now()}`;
		await page.evaluate(async (title) => {
			await new Promise((r) => mw.loader.using('mediawiki.api', r));
			const api = new mw.Api();
			try {
				await api.postWithToken('csrf', {
					action: 'edit', title: 'Category:Proper name', text: '__HIDDENCAT__', createonly: true,
				});
			} catch (e) { /* already exists — fine */ }
			await api.postWithToken('csrf', {
				action: 'edit', title, text: '[[Category:Proper name]]', createonly: true,
			});
		}, properNameTitle);
		try {
			await page.goto(`${BASE_URL}/wiki/${encodeURIComponent(properNameTitle)}`,
				{ waitUntil: 'domcontentloaded', timeout: 60000 });
			await page.waitForSelector('#ca-wb-content-copymention', { timeout: 15000 });
			await page.locator('#ca-wb-content-copymention').click();
			const copiedRef = await page.evaluate(() => navigator.clipboard.readText());
			const expected = `[[${properNameTitle}]]`;
			if (copiedRef !== expected) {
				failures.push(`copy-mention on a Category:Proper name page copied ${JSON.stringify(copiedRef)}, expected ${expected}`);
			} else {
				console.log(`[ok] Category:Proper name keeps the capital initial (${properNameTitle})`);
			}
		} finally {
			await page.waitForFunction(() => window.mw && window.mw.loader && typeof window.mw.loader.using === 'function');
			await page.evaluate(async (title) => {
				await new Promise((r) => mw.loader.using('mediawiki.api', r));
				try {
					await new mw.Api().postWithToken('csrf', { action: 'delete', title, format: 'json' });
				} catch (e) { /* best-effort cleanup */ }
			}, properNameTitle).catch(() => {});
		}

		// --- Category: page title toolbar: mention + category tag ---------
		// A Category: page keeps the "Copy internal mention" link form
		// (`[[:Category:Foo]]`) and adds "Copy category tag" (`[[Category:Foo]]`,
		// no leading colon) so an editor can add a page to the category.
		await page.goto(`${BASE_URL}/wiki/Category:Proper_name`,
			{ waitUntil: 'domcontentloaded', timeout: 60000 });
		await page.waitForSelector('#ca-wb-content-copycategory', { timeout: 15000 });
		if (await page.locator('#firstHeading #ca-wb-content-copycategory').count() !== 1) {
			failures.push('Category: page copy-category-tag button is not inline inside the title');
		}
		if (await page.locator('#firstHeading #ca-wb-content-copymention').count() !== 1) {
			failures.push('Category: page copy-mention button is not inline inside the title');
		}
		await page.locator('#ca-wb-content-copycategory').click();
		const copiedCategoryTag = await page.evaluate(() => navigator.clipboard.readText());
		if (copiedCategoryTag !== '[[Category:Proper name]]') {
			failures.push(`Category: page copy-category-tag copied ${JSON.stringify(copiedCategoryTag)}, expected [[Category:Proper name]]`);
		} else {
			console.log('[ok] Category: page copy-category-tag copies [[Category:Proper name]]');
		}
		await page.locator('#ca-wb-content-copymention').click();
		const copiedCategoryMention = await page.evaluate(() => navigator.clipboard.readText());
		if (copiedCategoryMention !== '[[:Category:Proper name]]') {
			failures.push(`Category: page copy-mention copied ${JSON.stringify(copiedCategoryMention)}, expected [[:Category:Proper name]]`);
		} else {
			console.log('[ok] Category: page copy-mention keeps the leading colon');
		}

		// --- content-page images: no visible open links ------------------
		// Content images open the fullscreen viewer; the File: page and raw
		// media live in its right-click attribution card. Audio/video/PDF
		// keep the noprint links. Regression: the caption rendered the link
		// twice ("Open in a new tab · Open in a new tab").
		const imageList = await api({
			action: 'query', list: 'allimages', ailimit: '20', aiprop: 'url|mime', format: 'json',
		});
		const embedFile = (imageList.query?.allimages || []).find((f) => /^image\//.test(f.mime || ''));
		if (!embedFile) {
			console.log('[info] no image on the instance — skipping the embedded open-link check');
		} else {
			const embedTitle = `MediaOpen UX ${Date.now()}`;
			const embedText = `[[File:${embedFile.name}|thumb|Caption text]]\n[[File:${embedFile.name}|120px]]`;
			await page.evaluate(async ([title, text]) => {
				await new Promise((r) => mw.loader.using('mediawiki.api', r));
				await new mw.Api().postWithToken('csrf', {
					action: 'edit', title, text, createonly: true,
				});
			}, [embedTitle, embedText]);
			try {
				await page.goto(`${BASE_URL}/wiki/${encodeURIComponent(embedTitle.replace(/ /g, '_'))}`,
					{ waitUntil: 'domcontentloaded', timeout: 60000 });
				await page.waitForSelector('#mw-content-text figure figcaption', { timeout: 15000 });
				// The viewer is wired by mediaviewer.js (wb-media-zoom) and the
				// image embeds carry no visible "Open in a new tab"/"File page"
				// links any more.
				await page.waitForFunction(() =>
					document.querySelectorAll('#mw-content-text a.wb-media-zoom').length >= 2,
				{ timeout: 15000 }).catch(() => {});
				const embedLinks = await page.evaluate(() => {
					const caption = document.querySelector('#mw-content-text figure figcaption');
					return {
						all: document.querySelectorAll('#mw-content-text .wb-media-open').length,
						inCaption: caption ? caption.querySelectorAll('.wb-media-open').length : -1,
						viewerWired: document.querySelectorAll('#mw-content-text a.wb-media-zoom').length,
					};
				});
				if (embedLinks.all !== 0 || embedLinks.inCaption !== 0) {
					failures.push(`content images still show visible open links (all=${embedLinks.all}, caption=${embedLinks.inCaption})`);
				} else if (embedLinks.viewerWired < 2) {
					failures.push(`content images are not wired to the fullscreen viewer (${embedLinks.viewerWired})`);
				} else {
					console.log('[ok] content images carry no visible open links (fullscreen viewer wired)');
				}
			} finally {
				await page.evaluate(async (title) => {
					await new Promise((r) => mw.loader.using('mediawiki.api', r));
					try {
						await new mw.Api().postWithToken('csrf', { action: 'delete', title, format: 'json' });
					} catch (e) { /* best-effort cleanup */ }
				}, embedTitle).catch(() => {});
			}
		}

		// --- Table layout: wrapper, credits paragraph, figure width, click
		// to fullscreen, float clearing ------------------------------------
		// Crystal / Solid oxide fuel cell regressions: per-cell credits made
		// a wikitable 1432 px wide in a 752 px column; the credit line also
		// widened a 250 px video figure to 542 px; a tall float overlapped the
		// next heading.
		const layoutTitle = `Table UX ${Date.now()}`;
		const longCaption = 'A deliberately long caption that used to widen the figure. '.repeat(8);
		// Prefer a file known to carry image facts (the table-credit
		// relocation needs a credit); fall back to any image on the instance.
		const knownFactFile = 'Triclinic.svg';
		const knownCheck = await api({
			action: 'query', titles: `File:${knownFactFile}`, prop: 'imageinfo',
			iiprop: 'url', format: 'json',
		});
		const knownPage = knownCheck.query?.pages || {};
		const creditFile = Object.keys(knownPage).some((k) => k !== '-1' && !knownPage[k].missing)
			? knownFactFile
			: embedFile.name;
		const layoutText = [
			`[[File:${creditFile}|thumb|right|${longCaption}]]`,
			'== Heading after a tall float ==',
			'Body text after the float.',
			'',
			'{| class="wikitable" style="width:1600px;"',
			'! A !! B !! C !! D !! E !! F !! G !! H',
			'|-',
			`| [[File:${creditFile}|80px]] || x || x || x || x || x || x || x`,
			'|}',
			'',
			// A narrow table for the fullscreen centring check (the wide one
			// above must still scroll from the start edge).
			'{| class="wikitable" style="width:240px;"',
			'! N1 !! N2',
			'|-',
			'| a || b',
			'|}',
		].join('\n');
		await page.waitForFunction(() => window.mw && window.mw.loader && typeof window.mw.loader.using === 'function');
		await page.evaluate(async ([title, text]) => {
			await new Promise((r) => mw.loader.using('mediawiki.api', r));
			await new mw.Api().postWithToken('csrf', {
				action: 'edit', title, text, createonly: true,
			});
		}, [layoutTitle, layoutText]);
		try {
			await page.goto(`${BASE_URL}/wiki/${encodeURIComponent(layoutTitle.replace(/ /g, '_'))}`,
				{ waitUntil: 'domcontentloaded', timeout: 60000 });
			await page.waitForFunction(
				() => document.querySelector('#mw-content-text .wb-table-block'),
				{ timeout: 15000 }
			).catch(() => {});
			const layout = await page.evaluate(() => {
				const block = document.querySelector('#mw-content-text .wb-table-block');
				const scroll = block?.querySelector('.wb-table-scroll');
				const table = block?.querySelector('table');
				const figure = document.querySelector('#mw-content-text figure');
				const image = figure?.querySelector('img');
				const heading = [ ...document.querySelectorAll('#mw-content-text .mw-heading') ]
					.find((h) => h.textContent.includes('Heading after a tall float'));
				const credits = document.querySelector('#mw-content-text .wb-table-credits');
				const creditsToggle = credits?.querySelector('.wb-image-credits-toggle');
				const creditsBody = credits?.querySelector('.wb-image-credits-body');
				const creditsHidden = !!creditsBody && creditsBody.hasAttribute('hidden');
				if (creditsToggle) {
					creditsToggle.click();
				}
				const creditsHiddenAfterClick = !!creditsBody && creditsBody.hasAttribute('hidden');
				// A narrow table centres when the block is fullscreen; the wide
				// table above must still start at the edge and scroll.
				const narrowBlock = [ ...document.querySelectorAll('#mw-content-text .wb-table-block') ]
					.find((candidate) => {
						const candidateTable = candidate.querySelector('table');
						return candidateTable && candidateTable.getBoundingClientRect().width < 400;
					});
				let narrowGap = null;
				if (narrowBlock) {
					narrowBlock.classList.add('wb-fullscreen-active');
					const narrowScroll = narrowBlock.querySelector('.wb-table-scroll');
					const narrowTable = narrowBlock.querySelector('table');
					const scrollRect = narrowScroll.getBoundingClientRect();
					const tableRect = narrowTable.getBoundingClientRect();
					narrowGap = {
						left: tableRect.left - scrollRect.left,
						right: scrollRect.right - tableRect.right,
					};
					narrowBlock.classList.remove('wb-fullscreen-active');
				}
				return {
					hasBlock: !!block,
					scrolls: !!scroll && scroll.scrollWidth > scroll.clientWidth,
					creditsInTable: table ? table.querySelectorAll('.wb-image-credit').length : -1,
					creditsAfterBlock: !!block && block.nextElementSibling?.classList.contains('wb-table-credits'),
					creditItems: credits ? credits.querySelectorAll('.wb-table-credit-item').length : 0,
					creditText: credits ? credits.textContent : '',
					creditsToggle: !!creditsToggle,
					creditsHidden,
					creditsHiddenAfterClick,
					figureWidth: figure ? figure.getBoundingClientRect().width : -1,
					imageWidth: image ? parseInt(image.getAttribute('width'), 10) : -1,
					headingTop: heading ? heading.getBoundingClientRect().top : -1,
					figureBottom: figure ? figure.getBoundingClientRect().bottom : -1,
					zoomAnchor: !!document.querySelector('#mw-content-text a.wb-media-zoom'),
					inCentredRow: !!(figure && figure.closest('.wb-figure-row')),
					tableIcon: !!document.querySelector('.wb-fullscreen-btn .wb-icon-fullscreen'),
					narrowGap,
				};
			});
			if (!layout.hasBlock || !layout.scrolls) {
				failures.push('wide wikitable is not wrapped in a horizontally scrolling .wb-table-block');
			} else if (layout.creditsAfterBlock && layout.creditsInTable === 0 && layout.creditItems > 0) {
				console.log(`[ok] wikitable credits moved to one paragraph after the table (${layout.creditItems} item(s))`);
				if (!layout.creditsToggle || !layout.creditsHidden) {
					failures.push('table credits are not collapsed behind a "Show image credits" toggle');
				} else if (layout.creditsHiddenAfterClick) {
					failures.push('the table-credits toggle did not reveal the credits');
				} else {
					console.log('[ok] table credits collapse behind a toggle and expand on click');
				}
			} else if (layout.creditItems === 0) {
				console.log('[info] table-credit relocation skipped (no image facts on the test file)');
			} else {
				failures.push(`wikitable credits not relocated (inTable=${layout.creditsInTable}, afterBlock=${layout.creditsAfterBlock}, items=${layout.creditItems})`);
			}
			if (layout.figureWidth > layout.imageWidth + 2) {
				failures.push(`figure is ${Math.round(layout.figureWidth)}px wide for a ${layout.imageWidth}px image (caption widens the box)`);
			} else if (layout.figureWidth > 0) {
				console.log(`[ok] figure constrained to the media width (${layout.imageWidth}px)`);
			}
			if (!layout.inCentredRow) {
				failures.push('a tall figure with no text beside it was not moved to the centred .wb-figure-row');
			} else {
				console.log('[ok] tall figure moved to the centred row below the text');
			}
			if (!layout.tableIcon) {
				failures.push('the table fullscreen control is not the four-corners icon');
			} else {
				console.log('[ok] table fullscreen control uses the four-corners icon');
			}
			if (!layout.narrowGap) {
				failures.push('the narrow wikitable is missing from the fullscreen centring fixture');
			} else if (Math.abs(layout.narrowGap.left - layout.narrowGap.right) > 2) {
				failures.push(`a narrow table is not centred in fullscreen (left=${Math.round(layout.narrowGap.left)}, right=${Math.round(layout.narrowGap.right)})`);
			} else {
				console.log('[ok] a narrow table is centred in fullscreen');
			}
			if (layout.headingTop < layout.figureBottom - 1) {
				failures.push(`heading overlaps a tall float (heading ${Math.round(layout.headingTop)} < figure bottom ${Math.round(layout.figureBottom)})`);
			} else if (layout.headingTop > 0) {
				console.log('[ok] heading clears a tall float');
			}
			if (!layout.zoomAnchor) {
				failures.push('content image is not wired as a fullscreen trigger (no .wb-media-zoom)');
			} else {
				const fullscreenSupported = await page.evaluate(() => !!document.fullscreenEnabled);
				if (!fullscreenSupported) {
					console.log('[info] fullscreen API unavailable — click-to-fullscreen skipped');
				} else {
					await page.evaluate(() => {
						const original = Element.prototype.requestFullscreen;
						Element.prototype.requestFullscreen = function () {
							window.__wbFullscreenTarget = this;
							return Promise.resolve();
						};
					});
					await page.locator('#mw-content-text a.wb-media-zoom').first().click();
					const viewer = await page.evaluate(() => {
						const target = window.__wbFullscreenTarget;
						return {
							called: !!target,
							isViewer: !!target && target.classList.contains('wb-media-viewer'),
							hasCard: !!document.querySelector('.wb-media-viewer .wb-mv-info'),
						};
					});
					if (!viewer.called || !viewer.isViewer || !viewer.hasCard) {
						failures.push(`clicking a content image did not open the fullscreen viewer (called=${viewer.called}, viewer=${viewer.isViewer}, card=${viewer.hasCard})`);
					} else {
						console.log('[ok] clicking a content image opens the fullscreen viewer with its attribution card');
						// Right click reveals the attribution card: requirement
						// statement, warning banner when the licence is
						// proprietary/unknown, and a working Copy attribution
						// button.
						await page.evaluate(() => {
							const root = document.querySelector('.wb-media-viewer');
							const card = root.querySelector('.wb-mv-info');
							card.dispatchEvent(new MouseEvent('contextmenu', { bubbles: true }));
						});
						const card = await page.evaluate((wanted) => {
							const info = document.querySelector('.wb-media-viewer .wb-mv-info');
							const req = info.querySelector('.wb-mv-info-requirement');
							const warning = info.querySelector('.wb-mv-info-warning');
							const copy = info.querySelector('.wb-mv-info-copy');
							const credit = info.querySelector('.wb-mv-info-credit');
							const files = mw.config.get('wbEmbeddedFiles') || [];
							const norm = (v) => String(v || '').replace(/_/g, ' ').toLowerCase();
							const entry = files.find((f) => norm(f.name) === norm(wanted));
							return {
								visible: !info.hidden,
								requirement: req ? req.textContent.trim() : '',
								requiredClass: !!(req && req.classList.contains('wb-mv-info-requirement-required')),
								warningVisible: !!warning && getComputedStyle(warning).display !== 'none',
								copyDisabled: !!(copy && copy.disabled),
								copyHasIcon: !!(copy && copy.querySelector('.wb-icon-copy')),
								creditText: credit ? credit.innerText.replace(/\s+/g, ' ').trim() : '',
								entry: entry ? { attribution: entry.attribution, warning: entry.licenseWarning } : null,
							};
						}, creditFile);
						if (!card.visible || !card.requirement || !card.copyHasIcon) {
							failures.push(`attribution card incomplete (${JSON.stringify(card)})`);
						} else if (card.creditText && card.copyDisabled) {
							failures.push('attribution card disables Copy attribution although the credit line is present');
						} else {
							const wantRequired = card.entry ? card.entry.attribution === 'required' : true;
							const wantWarning = card.entry ? card.entry.warning === '1' : true;
							if (card.requiredClass !== wantRequired || card.warningVisible !== wantWarning) {
								failures.push(`attribution card state mismatch (card=${JSON.stringify(card)}, required=${wantRequired}, warning=${wantWarning})`);
							} else {
								console.log('[ok] attribution card shows the requirement statement, warning banner and copy icon');
							}
							if (card.creditText) {
								await page.evaluate(() => navigator.clipboard.writeText(''));
								await page.click('.wb-media-viewer .wb-mv-info-copy');
								const copiedAttribution = await page.evaluate(() => navigator.clipboard.readText());
								if (copiedAttribution !== card.creditText) {
									failures.push(`Copy attribution copied ${JSON.stringify(copiedAttribution)}, expected ${JSON.stringify(card.creditText)}`);
								} else {
									console.log('[ok] Copy attribution copies the plain-text credit line');
								}
							}
						}
					}
					await page.keyboard.press('Escape').catch(() => {});
				}
			}
		} finally {
			await page.evaluate(async (title) => {
				await new Promise((r) => mw.loader.using('mediawiki.api', r));
				try {
					await new mw.Api().postWithToken('csrf', { action: 'delete', title, format: 'json' });
				} catch (e) { /* best-effort cleanup */ }
			}, layoutTitle).catch(() => {});
		}

		// --- Subpages section + tall-figure grouping across hidden blocks ---
		// The parent lists its children in an auto-appended == Subpages ==
		// section before References, with the Practice tree in its own
		// subsection. Two tall figures in two separate collapsible blocks
		// must each stay in their OWN block (they used to be merged into the
		// first block's figure row, anchor=null in both).
		const subpageParent = `Subpage UX ${Date.now()}`;
		const subpageChild = `${subpageParent}/Child`;
		const practiceChild = `${subpageParent}/Practice/Exercise A`;
		const subpageFigure = `[[File:${creditFile}|thumb|right|${longCaption}]]`;
		const subpageText = [
			'Intro.',
			'== First block ==',
			'{{Hidden solution}}',
			subpageFigure,
			'{{End hidden}}',
			'== Second block ==',
			'{{Hidden solution}}',
			subpageFigure,
			'{{End hidden}}',
			'== References ==',
			'<references />',
		].join('\n');
		await page.evaluate(async ([parent, child, practice, text]) => {
			await new Promise((r) => mw.loader.using('mediawiki.api', r));
			const api = new mw.Api();
			for (const [title, body] of [
				[child, 'Child page.'],
				[practice, 'Practice page.'],
				[parent, text],
			]) {
				await api.postWithToken('csrf', { action: 'edit', title, text: body, createonly: true });
			}
		}, [subpageParent, subpageChild, practiceChild, subpageText]);
		try {
			await page.goto(`${BASE_URL}/wiki/${encodeURIComponent(subpageParent.replace(/ /g, '_'))}`,
				{ waitUntil: 'domcontentloaded', timeout: 60000 });
			await page.waitForSelector('#mw-content-text figure', { timeout: 15000 });
			const subpageState = await page.evaluate(() => {
				const subpagesHeading = document.getElementById('Subpages');
				const practiceHeading = document.getElementById('Practice');
				const references = document.getElementById('References');
				const links = [ ...document.querySelectorAll('.wb-subpages a') ]
					.map((a) => a.textContent.trim());
				return {
					hasSubpages: !!subpagesHeading,
					hasPractice: !!practiceHeading,
					beforeReferences: !!subpagesHeading && !!references
						&& (subpagesHeading.compareDocumentPosition(references)
							& Node.DOCUMENT_POSITION_FOLLOWING) !== 0,
					links,
				};
			});
			if (!subpageState.hasSubpages || !subpageState.hasPractice) {
				failures.push(`Subpages section missing (subpages=${subpageState.hasSubpages}, practice=${subpageState.hasPractice})`);
			} else if (!subpageState.beforeReferences) {
				failures.push('the Subpages section is not before the References heading');
			} else if (!subpageState.links.includes('Child') || !subpageState.links.includes('Exercise A')) {
				failures.push(`Subpages links wrong: ${JSON.stringify(subpageState.links)}`);
			} else {
				console.log('[ok] Subpages section lists the child + Practice leaf before References');
			}

			// Expand both collapsibles, then re-run the layout pass: each
			// figure must land in its own block's row.
			await page.evaluate(() => {
				document.querySelectorAll('.mw-collapsible .mw-collapsible-toggle').forEach((t) => t.click());
			});
			await page.waitForTimeout(300);
			const figureState = await page.evaluate(() => {
				if (mw.libreScienceTools?.contentLayout?.layoutTallFigures) {
					mw.libreScienceTools.contentLayout.layoutTallFigures();
				}
				const blocks = [ ...document.querySelectorAll('#mw-content-text .mw-collapsible') ];
				const figures = blocks.map((b) => b.querySelector('figure')).filter(Boolean);
				return {
					blocks: blocks.length,
					figures: figures.length,
					ownBlocks: figures.map((f) => blocks.indexOf(f.closest('.mw-collapsible'))),
					rowSizes: figures.map((f) => {
						const row = f.closest('.wb-figure-row');
						return row ? row.querySelectorAll('figure').length : 0;
					}),
					rowParents: figures.map((f) => {
						const row = f.closest('.wb-figure-row');
						return row ? blocks.indexOf(row.closest('.mw-collapsible')) : -1;
					}),
				};
			});
			if (figureState.figures !== 2) {
				failures.push(`expected 2 tall figures in the hidden blocks, found ${figureState.figures}`);
			} else if (figureState.ownBlocks.join(',') !== '0,1') {
				failures.push(`a figure left its own collapsible: ${JSON.stringify(figureState.ownBlocks)}`);
			} else if (figureState.rowSizes.some((n) => n !== 1)) {
				failures.push(`figures from different blocks share a row: ${JSON.stringify(figureState.rowSizes)}`);
			} else if (figureState.rowParents.join(',') !== '0,1') {
				failures.push(`a figure row was moved into the other block: ${JSON.stringify(figureState.rowParents)}`);
			} else {
				console.log('[ok] tall figures in separate hidden blocks stay in their own rows');
			}
		} finally {
			await page.evaluate(async ([parent, child, practice]) => {
				await new Promise((r) => mw.loader.using('mediawiki.api', r));
				const api = new mw.Api();
				for (const title of [child, practice, parent]) {
					try {
						await api.postWithToken('csrf', { action: 'delete', title, format: 'json' });
					} catch (e) { /* best-effort cleanup */ }
				}
			}, [subpageParent, subpageChild, practiceChild]).catch(() => {});
		}

		// Read-only check on a real parent page: Ordinary derivative has a
		// /Practice/ tree but no page of its own, so the group heading is the
		// only link to it.
		await page.goto(`${BASE_URL}/wiki/Ordinary_derivative`, { waitUntil: 'domcontentloaded', timeout: 60000 });
		const ordinarySubpages = await page.evaluate(() => ({
			subpages: !!document.getElementById('Subpages'),
			practice: !!document.getElementById('Practice'),
			link: [ ...document.querySelectorAll('.wb-subpages a') ]
				.some((a) => (a.getAttribute('href') || '').includes('Calculation_and_plotting')),
		}));
		if (!ordinarySubpages.subpages || !ordinarySubpages.practice || !ordinarySubpages.link) {
			failures.push(`Ordinary derivative Subpages section wrong: ${JSON.stringify(ordinarySubpages)}`);
		} else {
			console.log('[ok] Ordinary derivative lists its /Practice/ tree under === Practice ===');
		}

		// --- Selection interlinking: toolbar + #wb-sel= arrival highlight --
		// Select text in a classic page paragraph: two icon buttons appear
		// (link / share). The link copies a bare [[Page#wb-sel=…]] and that
		// fragment scrolls+highlights the text on arrival. The second
		// paragraph contains inline `$…$` math: the selection payload and the
		// arrival index must both ignore the hidden KaTeX MathML clone (and
		// MathJax's assistive MathML) so visible glyph text matches.
		const selectionTitle = `Selection UX ${Date.now()}`;
		const selectionSentence = 'The quick brown fox jumps over the lazy dog and keeps on running far away.';
		const selectionMathSentence = 'Inline math $x^2 + y^2 = z^2$ stays inside the linked selection.';
		await page.evaluate(async ([title, text]) => {
			await new Promise((r) => mw.loader.using('mediawiki.api', r));
			await new mw.Api().postWithToken('csrf', {
				action: 'edit', title, text, createonly: true,
			});
		}, [selectionTitle, selectionSentence + '\n\n' + selectionMathSentence]);
		try {
			await page.goto(`${BASE_URL}/wiki/${encodeURIComponent(selectionTitle.replace(/ /g, '_'))}`,
				{ waitUntil: 'domcontentloaded', timeout: 60000 });
			await page.waitForSelector('#mw-content-text p', { timeout: 15000 });
			await page.evaluate(() => {
				const paragraph = document.querySelector('#mw-content-text p');
				const node = paragraph.firstChild;
				const range = document.createRange();
				range.setStart(node, 0);
				range.setEnd(node, Math.min(24, node.data.length));
				const selection = window.getSelection();
				selection.removeAllRanges();
				selection.addRange(range);
			});
			await page.waitForSelector('.wb-selection-toolbar', { timeout: 8000 });
			const buttons = await page.$$eval('.wb-selection-toolbar .wb-selection-btn', (els) =>
				els.map((e) => e.getAttribute('title')));
			if (buttons.length !== 2) {
				failures.push(`selection toolbar has ${buttons.length} buttons, expected 2`);
			}
			await page.locator('.wb-selection-toolbar .wb-selection-btn').first().click();
			const copiedLink = await page.evaluate(() => navigator.clipboard.readText());
			if (!copiedLink.startsWith('[[') || !copiedLink.includes('#wb-sel=')) {
				failures.push(`selection link copied ${JSON.stringify(copiedLink)}, expected [[Page#wb-sel=…]]`);
			} else {
				console.log('[ok] selection toolbar copies a bare [[Page#wb-sel=…]] link');
				const match = copiedLink.match(/^\[\[(.+?)#(wb-sel=.+)\]\]$/);
				if (match) {
					await page.goto(`${BASE_URL}/wiki/${encodeURIComponent(match[1])}#${match[2]}`,
						{ waitUntil: 'domcontentloaded', timeout: 60000 });
					const highlighted = await page.waitForFunction(
						() => document.querySelectorAll('.wb-sel-highlight').length > 0,
						{ timeout: 8000 }
					).then(() => true).catch(() => false);
					if (!highlighted) {
						failures.push('arriving on a #wb-sel= link did not highlight the selected text');
					} else {
						console.log('[ok] a #wb-sel= link scrolls to and highlights the selected text');
					}
				}
			}

			// Selection spanning inline `$…$` math: encoded text must match the
			// arrival index and highlight the math paragraph, not the plain one.
			await page.waitForSelector('#mw-content-text p:nth-of-type(2) .katex-html', { timeout: 15000 });
			await page.evaluate(() => {
				const paragraph = document.querySelector('#mw-content-text p:nth-of-type(2)');
				const range = document.createRange();
				range.selectNodeContents(paragraph);
				const selection = window.getSelection();
				selection.removeAllRanges();
				selection.addRange(range);
			});
			await page.waitForSelector('.wb-selection-toolbar', { timeout: 8000 });
			await page.locator('.wb-selection-toolbar .wb-selection-btn').first().click();
			await page.waitForFunction(
				(previous) => navigator.clipboard.readText().then((text) => text && text !== previous),
				copiedLink,
				{ timeout: 8000 }
			).catch(() => {});
			const copiedMathLink = await page.evaluate(() => navigator.clipboard.readText());
			const mathMatch = copiedMathLink.match(/^\[\[(.+?)#(wb-sel=.+)\]\]$/);
			if (!mathMatch || copiedMathLink === copiedLink) {
				failures.push(`math selection link copied ${JSON.stringify(copiedMathLink)}, expected a new [[Page#wb-sel=…]]`);
			} else {
				await page.goto(`${BASE_URL}/wiki/${encodeURIComponent(mathMatch[1])}#${mathMatch[2]}`,
					{ waitUntil: 'domcontentloaded', timeout: 60000 });
				const mathHighlighted = await page.waitForFunction(
					() => [ ...document.querySelectorAll('.wb-sel-highlight') ].some((mark) => {
						const paragraph = mark.closest('p');
						return paragraph && paragraph.querySelector('.katex');
					}),
					{ timeout: 8000 }
				).then(() => true).catch(() => false);
				if (!mathHighlighted) {
					failures.push('arriving on a #wb-sel= link with inline math did not highlight the math paragraph');
				} else {
					console.log('[ok] a #wb-sel= link with inline math highlights the visible math text');
				}
			}
		} finally {
			await page.evaluate(async (title) => {
				await new Promise((r) => mw.loader.using('mediawiki.api', r));
				try {
					await new mw.Api().postWithToken('csrf', { action: 'delete', title, format: 'json' });
				} catch (e) { /* best-effort cleanup */ }
			}, selectionTitle).catch(() => {});
		}

		// --- Section copy controls + "Add section" append flow -----------
		// A scratch content page with two headings: the per-section "Copy
		// internal mention" / "Copy URL" controls render inside each heading's
		// [edit] link; the "Add section" action opens an Edit-like form whose
		// save APPENDS to the page (no new heading, no subject, no minor edit).
		const sectionTitle = `Section UX ${Date.now()}`;
		// The third heading carries an explicit anchor before a math heading:
		// MediaWiki adds a legacy escaped span for the `$…$` id AND our anchor
		// span, exactly the Permutation#sign_composition shape. The later
		// headings cover the automatic anchors: mixed math (stripped), math
		// only (normalised math kept), and plain text (the generated id is
		// already linkable).
		const sectionText = '== First section ==\n\nBody one.\n\n== Second section ==\n\n'
			+ 'Body two.\n\n=== <span id="my_anchor"></span>Anchored $x$ ===\n\nBody three.\n\n'
			+ '=== Math heading $x$ ===\n\nBody four.\n\n'
			+ '=== $\\mathcal{S}_{n}$ ===\n\nBody five.\n\n'
			+ '=== History<ref>{{#cite:Q4666}}</ref> ===\n\nBody six.\n\n'
			+ '=== Plain heading ===\n\nBody seven.';
		await page.waitForFunction(() => window.mw && window.mw.loader && typeof window.mw.loader.using === 'function');
		await page.evaluate(async ([title, text]) => {
			await new Promise((r) => mw.loader.using('mediawiki.api', r));
			await new mw.Api().postWithToken('csrf', {
				action: 'edit', title, text, createonly: true,
			});
		}, [sectionTitle, sectionText]);
		try {
			await page.goto(`${BASE_URL}/wiki/${encodeURIComponent(sectionTitle.replace(/ /g, '_'))}`,
				{ waitUntil: 'domcontentloaded', timeout: 60000 });
			await page.waitForSelector('.mw-editsection #wb-section-copy-First_section', { timeout: 15000 });
			// The append action must survive Vector 2022's add-topic hijack:
			// it must be the VISIBLE Views-row item (`#ca-appendsection`), not
			// only the low-resolution More clone (`#ca-more-appendsection`),
			// and Vector must not have re-rendered its `section=new` button.
			const addSection = await page.evaluate(() => {
				const main = document.querySelector('#ca-appendsection a');
				const more = document.querySelector('#ca-more-appendsection a');
				const link = main || more;
				return {
					href: link ? link.getAttribute('href') : null,
					visible: !!main && main.getClientRects().length > 0,
					vectorButton: !!document.querySelector('#ca-addsection'),
				};
			});
			if (!addSection.href || !addSection.href.includes('action=appendsection')) {
				failures.push('editable content page is missing a working "Add section" action (action=appendsection)');
			} else if (!addSection.visible) {
				failures.push('the "Add section" action is only in the More overflow, not the visible Views row');
			} else if (addSection.vectorButton) {
				failures.push('Vector 2022 still renders its own action=edit&section=new "Add section" button');
			} else {
				console.log('[ok] editable content page offers the visible "Add section" action (action=appendsection)');
			}
			// The per-section icon controls: the core [edit] link becomes the
			// pencil icon, then the copy dropdown, the add-section dropdown
			// and the delete link; no bracketed text remains.
			const controls = await page.evaluate(() => {
				const ids = ['wb-section-copy-First_section', 'wb-section-add-First_section',
					'wb-section-delete-First_section'];
				const edit = document.querySelector('.mw-editsection');
				const hasIcon = (name) => !!edit && !!edit.querySelector('.wb-icon-' + name);
				return {
					present: !!edit && ids.every((id) => edit.querySelector('#' + id)),
					brackets: edit ? edit.querySelectorAll('.mw-editsection-bracket').length : 0,
					icons: ['edit', 'copy', 'add', 'trash'].every(hasIcon),
					editLinkIcon: !!edit && !!edit.querySelector('a.wb-section-edit .wb-icon-edit'),
					editHref: !!edit && !!edit.querySelector('a.wb-section-edit[href*="action=edit"]'),
				};
			});
			if (!controls.present || !controls.icons || !controls.editLinkIcon || !controls.editHref) {
				failures.push('section icon controls missing: expected pencil edit + copy/add dropdowns + trash delete');
			} else if (controls.brackets !== 0) {
				failures.push(`section controls still render bracket spans (${controls.brackets})`);
			} else {
				console.log('[ok] section controls render as Codex icon buttons (edit/copy/add/delete)');
			}
			await sectionCopy(page, 'First_section', 'wb-section-copymention-First_section');
			const sectionMention = await page.evaluate(() => navigator.clipboard.readText());
			// Mirror the implementation: the page part is the server-resolved
			// wbReferenceSnippet (Main-namespace case-normalized).
			const expectedMention = await page.evaluate(() => {
				const snippet = mw.config.get('wbReferenceSnippet');
				return String(snippet).replace(/\]\]\s*$/, '') + '#First_section|';
			});
			if (sectionMention !== expectedMention) {
				failures.push(`section copy-mention copied ${JSON.stringify(sectionMention)}, expected ${JSON.stringify(expectedMention)}`);
			} else {
				console.log('[ok] section copy-mention copies the [[Page#section| snippet');
			}
			await sectionCopy(page, 'First_section', 'wb-section-copyurl-First_section');
			const sectionUrl = await page.evaluate(() => navigator.clipboard.readText());
			if (!/^https?:\/\/.+#First_section$/.test(sectionUrl)) {
				failures.push(`section copy-url copied ${JSON.stringify(sectionUrl)}, expected an absolute URL ending in #First_section`);
			} else {
				console.log('[ok] section copy-url copies the absolute section URL');
			}

			// Section "Copy LLM context" flyout: a second-level menu to the
			// right of the copy dropdown with the page-level options.
			await sectionLlmSubmenu(page, 'First_section');
			const submenuGeometry = await page.evaluate(() => {
				const menu = document.querySelector('.wb-section-menu');
				const sub = document.querySelector('.wb-section-menu-sub');
				if (!menu || !sub) return null;
				const m = menu.getBoundingClientRect();
				const s = sub.getBoundingClientRect();
				return { rightOfMenu: s.left >= m.right - 2, items: sub.querySelectorAll('.wb-section-menu-item').length };
			});
			if (!submenuGeometry || !submenuGeometry.rightOfMenu || submenuGeometry.items !== 3) {
				failures.push(`section LLM context flyout wrong (${JSON.stringify(submenuGeometry)})`);
			} else {
				console.log('[ok] section Copy LLM context opens a right-hand flyout with 3 options');
			}
			await page.evaluate(() => navigator.clipboard.writeText(''));
			await page.click('.wb-section-menu-sub [id="wb-section-llm-link-First_section"]');
			const sectionLlmLink = await page.evaluate(() => navigator.clipboard.readText());
			if (!/[?&]action=raw&templates=expand&section=1$/.test(sectionLlmLink)) {
				failures.push(`section LLM link-only copied ${JSON.stringify(sectionLlmLink)}, expected the section's action=raw URL`);
			} else {
				console.log('[ok] section LLM link-only copies the section raw URL (&section=1)');
			}
			await page.evaluate(() => navigator.clipboard.writeText(''));
			await sectionLlmSubmenu(page, 'First_section');
			await page.click('.wb-section-menu-sub [id="wb-section-llm-fulltext-First_section"]');
			await page.waitForFunction(
				() => navigator.clipboard.readText().then((t) => t.includes('Body one.')),
				null,
				{ timeout: 20000 }
			).catch(() => {});
			const sectionLlmText = await page.evaluate(() => navigator.clipboard.readText());
			if (!sectionLlmText.includes('Body one.') || sectionLlmText.includes('Body two.')) {
				failures.push(`section LLM full-text copied ${JSON.stringify(sectionLlmText).slice(0, 200)}`);
			} else {
				console.log('[ok] section LLM full text fetches that section\'s expanded wikitext only');
			}

			// Explicit `{{anchor|…}}` (the Permutation#sign_composition case):
			// the section controls must use the anchor span, not the
			// unlinkable id MediaWiki generates from the `$x$` heading.
			await page.waitForSelector('.mw-editsection #wb-section-copy-my_anchor', { timeout: 15000 });
			await sectionCopy(page, 'my_anchor', 'wb-section-copymention-my_anchor');
			const anchorMention = await page.evaluate(() => navigator.clipboard.readText());
			const expectedAnchorMention = await page.evaluate(() => {
				const snippet = mw.config.get('wbReferenceSnippet');
				return String(snippet).replace(/\]\]\s*$/, '') + '#my_anchor|';
			});
			if (anchorMention !== expectedAnchorMention) {
				failures.push(`explicit-anchor copy-mention copied ${JSON.stringify(anchorMention)}, expected ${JSON.stringify(expectedAnchorMention)}`);
			} else {
				console.log('[ok] section copy-mention uses the explicit anchor span');
			}
			await sectionCopy(page, 'my_anchor', 'wb-section-copyurl-my_anchor');
			const anchorUrl = await page.evaluate(() => navigator.clipboard.readText());
			if (!/^https?:\/\/.+#my_anchor$/.test(anchorUrl)) {
				failures.push(`explicit-anchor copy-url copied ${JSON.stringify(anchorUrl)}, expected an absolute URL ending in #my_anchor`);
			} else {
				console.log('[ok] section copy-url uses the explicit anchor span');
			}

			// Automatic anchors: a mixed-math heading WITHOUT an explicit
			// {{anchor}} gets the server-injected normalised span, and both
			// copy controls use it.
			await page.waitForSelector('.mw-editsection #wb-section-copy-Math_heading', { timeout: 15000 });
			const autoMixed = await page.evaluate(() => {
				const span = document.querySelector('span.wb-section-auto-anchor#Math_heading');
				const heading = span ? span.closest('h1,h2,h3,h4,h5,h6') : null;
				return { exists: !!span, headingId: heading ? heading.id : null };
			});
			if (!autoMixed.exists) {
				failures.push('a mixed-math heading has no automatic anchor (expected span.wb-section-auto-anchor#Math_heading)');
			} else if (autoMixed.headingId !== 'Math_heading_$x$') {
				failures.push(`the automatic anchor is not inside the math heading (heading id ${JSON.stringify(autoMixed.headingId)})`);
			} else {
				console.log('[ok] mixed-math heading gets the automatic anchor Math_heading');
			}
			await sectionCopy(page, 'Math_heading', 'wb-section-copymention-Math_heading');
			const autoMention = await page.evaluate(() => navigator.clipboard.readText());
			const expectedAutoMention = await page.evaluate(() => {
				const snippet = mw.config.get('wbReferenceSnippet');
				return String(snippet).replace(/\]\]\s*$/, '') + '#Math_heading|';
			});
			if (autoMention !== expectedAutoMention) {
				failures.push(`automatic-anchor copy-mention copied ${JSON.stringify(autoMention)}, expected ${JSON.stringify(expectedAutoMention)}`);
			} else {
				console.log('[ok] section copy-mention uses the automatic anchor');
			}
			await sectionCopy(page, 'Math_heading', 'wb-section-copyurl-Math_heading');
			const autoUrl = await page.evaluate(() => navigator.clipboard.readText());
			if (!/^https?:\/\/.+#Math_heading$/.test(autoUrl)) {
				failures.push(`automatic-anchor copy-url copied ${JSON.stringify(autoUrl)}, expected an absolute URL ending in #Math_heading`);
			} else {
				console.log('[ok] section copy-url uses the automatic anchor');
			}

			// Math-only heading: the math is kept (normalised) because
			// stripping it would leave no anchor, and the control uses it.
			const mathOnly = await page.evaluate(() => {
				const heading = [ ...document.querySelectorAll( 'h1,h2,h3,h4,h5,h6' ) ]
					.find((h) => h.id.includes('\\mathcal{S}'));
				const span = heading ? heading.querySelector('span.wb-section-auto-anchor') : null;
				return { headingId: heading ? heading.id : null, auto: span ? span.id : null };
			});
			if (!mathOnly.auto) {
				failures.push('the math-only heading has no automatic anchor');
			} else if (/[{}[\]|<>#]/.test(mathOnly.auto)) {
				failures.push(`the math-only automatic anchor still has an illegal fragment character: ${JSON.stringify(mathOnly.auto)}`);
			} else {
				console.log(`[ok] math-only heading keeps the normalised math anchor (${mathOnly.auto})`);
				const copyButton = await page.$(`[id="wb-section-copy-${mathOnly.auto}"]`);
				if (!copyButton) {
					failures.push(`the math-only heading has no copy control (anchor ${JSON.stringify(mathOnly.auto)})`);
				} else {
					await page.click(`[id="wb-section-copy-${mathOnly.auto}"]`);
					await page.waitForSelector(`.wb-section-menu [id="wb-section-copymention-${mathOnly.auto}"]`, { timeout: 10000 });
					await page.click(`.wb-section-menu [id="wb-section-copymention-${mathOnly.auto}"]`);
					const mathMention = await page.evaluate(() => navigator.clipboard.readText());
					const expectedMathMention = await page.evaluate((anchor) => {
						const snippet = mw.config.get('wbReferenceSnippet');
						return String(snippet).replace(/\]\]\s*$/, '') + '#' + anchor + '|';
					}, mathOnly.auto);
					if (mathMention !== expectedMathMention) {
						failures.push(`math-only copy-mention copied ${JSON.stringify(mathMention)}, expected ${JSON.stringify(expectedMathMention)}`);
					} else {
						console.log('[ok] math-only section copy-mention uses the normalised math anchor');
					}
				}
			}

			// A heading that cites a source renders `[1]` in its id
			// (`History[1]`); the automatic anchor must ignore the marker
			// and stay `History`, so both copy controls link #History.
			await page.waitForSelector('.mw-editsection #wb-section-copy-History', { timeout: 15000 });
			const cited = await page.evaluate(() => {
				const button = document.getElementById('wb-section-copy-History');
				const heading = [ ...document.querySelectorAll( 'h1,h2,h3,h4,h5,h6' ) ]
					.find((h) => h.id === 'History[1]');
				return {
					button: !!button,
					heading: !!heading,
					auto: !!(heading && heading.querySelector('span.wb-section-auto-anchor#History')),
				};
			});
			if (!cited.button || !cited.heading || !cited.auto) {
				failures.push('a cited heading did not get the marker-free automatic anchor History');
			} else {
				await sectionCopy(page, 'History', 'wb-section-copymention-History');
				const citedMention = await page.evaluate(() => navigator.clipboard.readText());
				if (!citedMention.endsWith('#History|')) {
					failures.push(`cited-heading copy-mention copied ${JSON.stringify(citedMention)}, expected #History|`);
				} else {
					console.log('[ok] cited heading (History<ref>…) copies #History, not #History_1');
				}
			}

			// A plain heading needs no alias: the generated id is used and no
			// automatic span is injected.
			await page.waitForSelector('.mw-editsection #wb-section-copy-Plain_heading', { timeout: 15000 });
			const plain = await page.evaluate(() => {
				const heading = [ ...document.querySelectorAll( 'h1,h2,h3,h4,h5,h6' ) ]
					.find((h) => h.id === 'Plain_heading');
				return {
					exists: !!heading,
					auto: !!(heading && heading.querySelector('span.wb-section-auto-anchor')),
				};
			});
			if (!plain.exists || plain.auto) {
				failures.push('a plain heading must use its generated id (no automatic anchor span)');
			} else {
				console.log('[ok] plain heading keeps its generated id (no automatic anchor)');
			}

			// An explicit {{anchor}} heading must not also receive an automatic
			// span (the explicit anchor wins).
			const explicitHasAuto = await page.evaluate(() => {
				const heading = [ ...document.querySelectorAll( 'h1,h2,h3,h4,h5,h6' ) ]
					.find((h) => h.querySelector('span#my_anchor'));
				return !!(heading && heading.querySelector('span.wb-section-auto-anchor'));
			});
			if (explicitHasAuto) {
				failures.push('an explicit {{anchor}} heading also received an automatic anchor');
			} else {
				console.log('[ok] explicit {{anchor}} wins; no automatic anchor is injected');
			}

			// The append flow IS the built-in edit surface: the wpTextbox1
			// textarea (WikiEditor), Summary, and Save / Show preview / Show
			// changes — with NO minor-edit checkbox; the save appends without
			// adding a heading.
			const pageUrl = `${BASE_URL}/wiki/${encodeURIComponent(sectionTitle.replace(/ /g, '_'))}`;
			await page.goto(`${pageUrl}?action=appendsection`, { waitUntil: 'domcontentloaded', timeout: 60000 });
			await page.waitForSelector('#wpSave', { timeout: 15000 });
			if (await page.locator('[name="wpMinoredit"], #wpMinoredit').count() !== 0) {
				failures.push('the Add section form carries a minor-edit checkbox');
			}
			if (await page.locator('textarea#wpTextbox1').count() !== 1) {
				failures.push('the Add section Content textarea lacks the wpTextbox1 id');
			}
			for (const [sel, label] of [['#wpPreview', 'Show preview'], ['#wpDiff', 'Show changes']]) {
				if (await page.locator(sel).count() !== 1) {
					failures.push(`the Add section form lacks the ${label} button`);
				}
			}

			// Show preview renders the assembled page without saving.
			await page.fill('#wpTextbox1', '== Previewed ==\n\nPreview body.');
			await page.click('#wpPreview');
			await page.waitForSelector('#wikiPreview', { timeout: 15000 });
			const previewOk = await page.evaluate(() => {
				const box = document.querySelector('#wikiPreview');
				return !!box && box.textContent.includes('Preview body');
			});
			if (!previewOk) {
				failures.push('Show preview did not render the content');
			} else {
				console.log('[ok] Show preview renders the content');
			}

			await page.fill('#wpTextbox1', 'Appended by the E2E.');
			await page.fill('[name="wpSummary"]', 'E2E append');
			await Promise.all([
				page.waitForNavigation({ waitUntil: 'load', timeout: 60000 }),
				page.click('#wpSave'),
			]);
			await page.waitForSelector('#firstHeading', { timeout: 15000 });
			let bodyText = await page.locator('#mw-content-text').innerText();
			if (!bodyText.includes('Appended by the E2E.')) {
				failures.push('the Add section save did not append the content');
			} else if (!bodyText.includes('Body one.') || !bodyText.includes('Body two.')) {
				failures.push('the Add section save did not preserve the existing content');
			} else {
				console.log('[ok] Add section appends the content, preserves the page');
			}
			const headingCount = await page.locator('#mw-content-text h2').count();
			if (headingCount !== 2) {
				failures.push(`Add section added a heading (h2 count ${headingCount}, expected 2)`);
			} else {
				console.log('[ok] Add section added no heading');
			}

			// "Add section below": insert a block below First section; a blank
			// Summary auto-infers the comment from the topmost heading.
			await page.goto(pageUrl, { waitUntil: 'domcontentloaded', timeout: 60000 });
			const addBelowHref = await sectionAddHref(page, 'First_section', 'below');
			await page.goto(new URL(addBelowHref, BASE_URL).href, { waitUntil: 'domcontentloaded', timeout: 60000 });
			await page.waitForSelector('#wpSave', { timeout: 15000 });
			await page.fill('#wpTextbox1', '=== Added sub ===\n\nSub body.');
			await page.fill('[name="wpSummary"]', '');
			await Promise.all([
				page.waitForNavigation({ waitUntil: 'load', timeout: 60000 }),
				page.click('#wpSave'),
			]);
			await page.waitForSelector('#firstHeading', { timeout: 15000 });
			bodyText = await page.locator('#mw-content-text').innerText();
			const oneAt = bodyText.indexOf('Body one.');
			const subAt = bodyText.indexOf('Added sub');
			const twoAt = bodyText.indexOf('Body two.');
			if (subAt === -1 || twoAt === -1 || !(oneAt < subAt && subAt < twoAt)) {
				failures.push('"Add section below" did not insert below the First section');
			} else {
				console.log('[ok] Add section below inserts below the target section');
			}
			// The post-save redirect must focus the section just added.
			const addBelowHash = await page.evaluate(() => location.hash);
			if (addBelowHash !== '#Added_sub') {
				failures.push(`Add section below redirect hash ${JSON.stringify(addBelowHash)} != "#Added_sub"`);
			}
			const addedInView = await page.evaluate(() => {
				const el = document.getElementById('Added_sub');
				if (!el) return false;
				const rect = el.getBoundingClientRect();
				return rect.top >= -5 && rect.top < window.innerHeight;
			});
			if (!addedInView) {
				failures.push('the page did not scroll to the newly added section');
			} else {
				console.log('[ok] Add section below scrolls to the new section (#Added_sub)');
			}
			const subComment = await page.evaluate(async (title) => {
				await new Promise((r) => mw.loader.using('mediawiki.api', r));
				const r = await new mw.Api().get({
					action: 'query', prop: 'revisions', titles: title, rvprop: 'comment', rvlimit: 1,
				});
				const pages = r.query.pages;
				const pageObj = pages[Object.keys(pages)[0]];
				return pageObj.revisions && pageObj.revisions[0] && pageObj.revisions[0].comment;
			}, sectionTitle);
			if (subComment !== '/* Added sub */') {
				failures.push(`auto-summary comment ${JSON.stringify(subComment)} != "/* Added sub */"`);
			} else {
				console.log('[ok] blank Summary auto-infers /* Added sub */');
			}

			// "Add section above": insert a block before First section; the
			// menu link carries wbplacement=above and the save inserts the
			// typed block above the target heading.
			await page.goto(pageUrl, { waitUntil: 'domcontentloaded', timeout: 60000 });
			const addAboveHref = await sectionAddHref(page, 'First_section', 'above');
			if (!addAboveHref.includes('action=appendsection')
				|| !addAboveHref.includes('wbsection=') || !addAboveHref.includes('wbplacement=above')) {
				failures.push(`Add section above href wrong: ${JSON.stringify(addAboveHref)}`);
			}
			await page.goto(new URL(addAboveHref, BASE_URL).href, { waitUntil: 'domcontentloaded', timeout: 60000 });
			await page.waitForSelector('#wpSave', { timeout: 15000 });
			await page.fill('#wpTextbox1', '== Added above ==\n\nAbove body.');
			await page.fill('[name="wpSummary"]', '');
			await Promise.all([
				page.waitForNavigation({ waitUntil: 'load', timeout: 60000 }),
				page.click('#wpSave'),
			]);
			await page.waitForSelector('#firstHeading', { timeout: 15000 });
			bodyText = await page.locator('#mw-content-text').innerText();
			const aboveAt = bodyText.indexOf('Above body.');
			const firstAt = bodyText.indexOf('Body one.');
			if (aboveAt === -1 || firstAt === -1 || !(aboveAt < firstAt)) {
				failures.push('"Add section above" did not insert above the target section');
			} else {
				console.log('[ok] Add section above inserts above the target section');
			}
			const addAboveHash = await page.evaluate(() => location.hash);
			if (addAboveHash !== '#Added_above') {
				failures.push(`Add section above redirect hash ${JSON.stringify(addAboveHash)} != "#Added_above"`);
			} else {
				console.log('[ok] Add section above scrolls to the new section (#Added_above)');
			}

			// Cancel an "Add section below" edit: the Cancel link returns to
			// the TARGET section, not the page top.
			await page.goto(pageUrl, { waitUntil: 'domcontentloaded', timeout: 60000 });
			const addBelowCancelHref = await sectionAddHref(page, 'First_section', 'below');
			await page.goto(new URL(addBelowCancelHref, BASE_URL).href, { waitUntil: 'domcontentloaded', timeout: 60000 });
			await page.waitForSelector('#wpSave', { timeout: 15000 });
			await page.waitForFunction(() => {
				const root = document.getElementById('mw-editform-cancel');
				const a = root && (root.tagName === 'A' ? root : root.querySelector('a'));
				return a && a.href.includes('#First_section');
			}, { timeout: 15000 }).catch(() => {});
			await Promise.all([
				page.waitForNavigation({ waitUntil: 'load', timeout: 60000 }),
				page.click('#mw-editform-cancel a'),
			]);
			const addBelowCancelHash = await page.evaluate(() => location.hash);
			if (addBelowCancelHash !== '#First_section') {
				failures.push(`Add section below cancel hash ${JSON.stringify(addBelowCancelHash)} != "#First_section"`);
			} else {
				console.log('[ok] Add section below cancel returns to the target section');
			}

			// Cancel a normal section [edit]: the same return anchor.
			await page.goto(pageUrl, { waitUntil: 'domcontentloaded', timeout: 60000 });
			const firstEditHref = await page.getAttribute('.mw-editsection a', 'href');
			await page.goto(new URL(firstEditHref, BASE_URL).href, { waitUntil: 'domcontentloaded', timeout: 60000 });
			await page.waitForSelector('#wpTextbox1', { timeout: 15000 });
			await page.waitForFunction(() => {
				const root = document.getElementById('mw-editform-cancel');
				const a = root && (root.tagName === 'A' ? root : root.querySelector('a'));
				return a && a.href.includes('#First_section');
			}, { timeout: 15000 }).catch(() => {});
			await Promise.all([
				page.waitForNavigation({ waitUntil: 'load', timeout: 60000 }),
				page.click('#mw-editform-cancel a'),
			]);
			const editCancelHash = await page.evaluate(() => location.hash);
			if (editCancelHash !== '#First_section') {
				failures.push(`section [edit] cancel hash ${JSON.stringify(editCancelHash)} != "#First_section"`);
			} else {
				console.log('[ok] section [edit] cancel returns to the edited section');
			}

			// Page-level "Add section" cancel: return to the last existing
			// section (where the block would have been appended).
			await page.goto(`${pageUrl}?action=appendsection`, { waitUntil: 'domcontentloaded', timeout: 60000 });
			await page.waitForSelector('#wpSave', { timeout: 15000 });
			await page.waitForFunction(() => {
				const root = document.getElementById('mw-editform-cancel');
				const a = root && (root.tagName === 'A' ? root : root.querySelector('a'));
				return a && a.href.includes('#Plain_heading');
			}, { timeout: 15000 }).catch(() => {});
			await Promise.all([
				page.waitForNavigation({ waitUntil: 'load', timeout: 60000 }),
				page.click('#mw-editform-cancel a'),
			]);
			const pageEndCancelHash = await page.evaluate(() => location.hash);
			if (pageEndCancelHash !== '#Plain_heading') {
				failures.push(`page-level Add section cancel hash ${JSON.stringify(pageEndCancelHash)} != "#Plain_heading"`);
			} else {
				console.log('[ok] page-level Add section cancel returns to the page end section');
			}

			// "Delete section": the confirmation shows the text; the save
			// removes the whole section.
			await page.goto(pageUrl, { waitUntil: 'domcontentloaded', timeout: 60000 });
			const deleteHref = await page.getAttribute('.mw-editsection #wb-section-delete-Second_section', 'href');
			await page.goto(new URL(deleteHref, BASE_URL).href, { waitUntil: 'domcontentloaded', timeout: 60000 });
			await page.waitForSelector('#wb-delete-section-submit', { timeout: 15000 });
			// The Cancel target returns to the section being deleted.
			if (await page.locator('a[href*="#Second_section"]').count() === 0) {
				failures.push('Delete section cancel does not return to the deleted section');
			} else {
				console.log('[ok] Delete section cancel returns to the section being deleted');
			}
			const confirmText = await page.locator('.wb-deletesection-preview').innerText();
			if (!confirmText.includes('Body two.')) {
				failures.push('the delete confirmation does not show the section content');
			}
			await Promise.all([
				page.waitForNavigation({ waitUntil: 'load', timeout: 60000 }),
				page.click('#wb-delete-section-submit'),
			]);
			await page.waitForSelector('#firstHeading', { timeout: 15000 });
			// The delete redirect scrolls to the section that took the deleted
			// one's place (the next remaining heading).
			const deleteSuccessState = await page.evaluate(() => {
				let id = location.hash.replace(/^#/, '');
				try {
					id = decodeURIComponent(id);
				} catch (e) { /* keep the raw id */ }
				const el = id ? document.getElementById(id) : null;
				const rect = el ? el.getBoundingClientRect() : null;
				return {
					hash: location.hash,
					found: !!el,
					inView: !!rect && rect.top >= -5 && rect.top < window.innerHeight,
				};
			});
			if (!deleteSuccessState.hash || !deleteSuccessState.found || !deleteSuccessState.inView) {
				failures.push(`Delete section success did not scroll to a remaining section (${JSON.stringify(deleteSuccessState)})`);
			} else {
				console.log(`[ok] Delete section success scrolls to a remaining section (${deleteSuccessState.hash})`);
			}
			bodyText = await page.locator('#mw-content-text').innerText();
			if (bodyText.includes('Body two.')) {
				failures.push('"Delete section" did not remove the section');
			} else {
				console.log('[ok] Delete section removes the section');
			}
		} finally {
			await page.waitForFunction(() => window.mw && window.mw.loader && typeof window.mw.loader.using === 'function');
			await page.evaluate(async (title) => {
				await new Promise((r) => mw.loader.using('mediawiki.api', r));
				try {
					await new mw.Api().postWithToken('csrf', { action: 'delete', title, format: 'json' });
				} catch (e) { /* best-effort cleanup */ }
			}, sectionTitle).catch(() => {});
		}

		await page.goto(`${BASE_URL}/wiki/Special:Upload`, { waitUntil: 'domcontentloaded', timeout: 60000 });
		await page.waitForSelector('#mw-upload-form', { timeout: 15000 });

		// Describes combobox + the conditional rights-basis field.
		if ((await page.locator('#wpUploadDescribes').count()) === 0) {
			failures.push('Special:Upload has no describes combobox');
		} else {
			console.log('[ok] Special:Upload renders the describes combobox');
		}
		const proprietary = await page.evaluate(() => {
			const el = document.querySelector('.wb-rights-basis-config');
			return el ? (el.getAttribute('data-proprietary') || '') : '';
		});
		if (!proprietary) {
			failures.push('Special:Upload has no proprietary licence marker');
		} else {
			if (await page.locator('#wpUploadRightsBasis').isVisible()) {
				failures.push('rights-basis field is visible with no licence selected');
			}
			await page.evaluate((qid) => {
				const input = document.getElementById('wpLicense');
				if (!input) {
					return;
				}
				input.value = qid;
				input.dispatchEvent(new Event('input', { bubbles: true }));
				input.dispatchEvent(new Event('change', { bubbles: true }));
			}, proprietary);
			if (!(await page.locator('#wpUploadRightsBasis').isVisible())) {
				failures.push('rights-basis field is hidden for the proprietary licence');
			} else {
				console.log('[ok] rights-basis field appears for the proprietary licence');
			}
		}

		// Source memory ("upload another image from same author" hand-off):
		// a wbsourcetype query param restores the user's previous source
		// radio choice instead of resetting to the fresh-load default.
		await page.goto(`${BASE_URL}/wiki/Special:Upload?wbsourcetype=url`, { waitUntil: 'domcontentloaded', timeout: 60000 });
		if (!(await page.locator('#wpSourceTypeurl').isChecked())) {
			failures.push('Special:Upload?wbsourcetype=url did not restore the Url source');
		} else {
			console.log('[ok] Special:Upload restores the remembered Url source');
		}
		await page.goto(`${BASE_URL}/wiki/Special:Upload?wbsourcetype=file`, { waitUntil: 'domcontentloaded', timeout: 60000 });
		if (!(await page.locator('#wpSourceTypeFile').isChecked())) {
			failures.push('Special:Upload?wbsourcetype=file did not restore the File source');
		} else {
			console.log('[ok] Special:Upload restores the remembered File source');
		}

		// Clipboard paste (reported regression): the visible File radio was
		// selected but OOUI submits through a hidden wpSourceType input; if
		// that stays "Url", the pasted file is posted as a URL upload and
		// never lands. Also the destination-name sync must not fire a core
		// uploadwarning check on every submit-button click (the accumulating
		// spinners).
		await page.waitForSelector('#mw-upload-form', { timeout: 15000 });
		await page.evaluate(async () => {
			// A 1x1 PNG.
			const b64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl2nXQAAAAASUVORK5CYII=';
			const bytes = Uint8Array.from(atob(b64), (c) => c.charCodeAt(0));
			const file = new File([bytes], 'clip.png', { type: 'image/png' });
			const dt = new DataTransfer();
			dt.items.add(file);
			const evt = new Event('paste', { bubbles: true, cancelable: true });
			Object.defineProperty(evt, 'clipboardData', { value: dt });
			document.getElementById('mw-upload-form').dispatchEvent(evt);
		});
		await page.waitForFunction(() => {
			const input = document.getElementById('wpUploadFile');
			return input && input.files && input.files.length === 1;
		}, { timeout: 15000 }).catch(() => {});
		await page.waitForFunction(() => {
			const dest = document.getElementById('wpDestFile');
			return dest && /\.png$/i.test(dest.value);
		}, { timeout: 15000 }).catch(() => {});
		const clipboardState = await page.evaluate(() => {
			const fileInput = document.getElementById('wpUploadFile');
			const hidden = document.querySelector(
				'input[name="wpSourceType"]:not([type="radio"]):not([type="checkbox"])'
			);
			const dest = document.getElementById('wpDestFile');
			return {
				files: fileInput && fileInput.files ? fileInput.files.length : 0,
				fileRadio: !!(document.getElementById('wpSourceTypeFile') || {}).checked,
				hiddenValue: hidden ? hidden.value : null,
				dest: dest ? dest.value : '',
			};
		});
		if (clipboardState.files !== 1 || !clipboardState.fileRadio) {
			failures.push(`clipboard paste did not fill the file input/File radio: ${JSON.stringify(clipboardState)}`);
		} else if (clipboardState.hiddenValue !== null && clipboardState.hiddenValue !== 'File') {
			failures.push(`clipboard paste left the submitted wpSourceType=${JSON.stringify(clipboardState.hiddenValue)}, expected File`);
		} else if (!/\.png$/i.test(clipboardState.dest)) {
			failures.push(`clipboard paste did not sync the destination name: ${JSON.stringify(clipboardState.dest)}`);
		} else {
			console.log('[ok] clipboard paste selects the File source and submits wpSourceType=File');
		}

		// Page-level paste (reported regression): a fresh Special:Upload load
		// leaves the focus on <body>, so a form-scoped listener never saw the
		// Ctrl+V the hint invites. Dispatch on <body> and expose the image
		// only through `items` (some browsers leave `files` empty for an image
		// paste) — the document-level listener + items fallback must fill the
		// picker and switch to File.
		await page.evaluate(() => {
			const input = document.getElementById('wpUploadFile');
			input.value = '';
			input.dispatchEvent(new Event('change', { bubbles: true }));
			document.getElementById('wpSourceTypeurl').click();
		});
		await page.evaluate(async () => {
			const canvas = document.createElement('canvas');
			canvas.width = 40; canvas.height = 40;
			canvas.getContext('2d').fillRect(0, 0, 40, 40);
			const blob = await new Promise((r) => canvas.toBlob(r, 'image/png'));
			const file = new File([blob], 'page-paste.png', { type: blob.type });
			const evt = new Event('paste', { bubbles: true, cancelable: true });
			Object.defineProperty(evt, 'clipboardData', {
				value: {
					files: [],
					items: [{ kind: 'file', type: file.type, getAsFile: () => file }],
				},
			});
			document.body.dispatchEvent(evt);
		});
		await page.waitForFunction(() => {
			const input = document.getElementById('wpUploadFile');
			return input && input.files && input.files.length === 1 &&
				document.getElementById('wpSourceTypeFile').checked;
		}, { timeout: 15000 }).catch(() => {});
		const bodyPaste = await page.evaluate(() => ({
			files: document.getElementById('wpUploadFile').files.length,
			fileChecked: document.getElementById('wpSourceTypeFile').checked,
		}));
		if (bodyPaste.files !== 1 || !bodyPaste.fileChecked) {
			failures.push(`page-level paste (focus on body, items-only clipboard) did not fill the picker: ${JSON.stringify(bodyPaste)}`);
		} else {
			console.log('[ok] page-level paste (focus on body, items-only clipboard) fills the picker + switches to File');
		}

		// Author / source mode toggles: the plain-text field is shown by
		// default, the entity combobox appears only when its checkbox is
		// ticked (and the server reads the mode the checkbox selects).
		const authorTextRow = page.locator('tr.wb-upload-author-text');
		const authorEntityRow = page.locator('tr.wb-upload-author-entity');
		const sourceEntityRow = page.locator('tr.wb-upload-source-entity');
		const sourceTextRow = page.locator('tr.wb-upload-source-text');
		await page.waitForFunction(() => {
			const row = document.querySelector('tr.wb-upload-author-entity');
			return row !== null && getComputedStyle(row).display === 'none';
		}, { timeout: 15000 }).catch(() => {});
		const authorNamesRow = page.locator('textarea[name="wpUploadAuthorNames"]')
			.locator('xpath=ancestor::tr');
		const authorNamesHelp = page.locator('textarea[name="wpUploadAuthorNames"]')
			.locator('xpath=ancestor::tr/following-sibling::tr[1]');
		if (!(await authorTextRow.isVisible()) || (await authorEntityRow.isVisible()) ||
			!(await sourceEntityRow.isVisible()) || (await sourceTextRow.isVisible())) {
			failures.push('Special:Upload author/source modes are not in their default state');
		}
		if (await authorNamesHelp.isVisible()) {
			failures.push('Special:Upload shows the author-list help while the semantic-entity checkbox is off');
		} else {
			console.log('[ok] Special:Upload hides the author-list help until semantic-entity mode');
		}
		await page.check('#wpUploadAuthorIsEntity');
		await page.check('#wpUploadSourceIsText');
		await page.waitForFunction(() => {
			const author = document.querySelector('tr.wb-upload-author-text');
			const entity = document.querySelector('tr.wb-upload-author-entity');
			const source = document.querySelector('tr.wb-upload-source-entity');
			const text = document.querySelector('tr.wb-upload-source-text');
			return author && entity && source && text &&
				getComputedStyle(author).display === 'none' &&
				getComputedStyle(entity).display !== 'none' &&
				getComputedStyle(source).display === 'none' &&
				getComputedStyle(text).display !== 'none';
		}, { timeout: 15000 }).catch(() => {});
		if ((await authorTextRow.isVisible()) || !(await authorEntityRow.isVisible()) ||
			(await sourceEntityRow.isVisible()) || !(await sourceTextRow.isVisible())) {
			failures.push('Special:Upload author/source toggle did not swap the visible field');
		} else if (!(await authorNamesRow.isVisible()) || !(await authorNamesHelp.isVisible())) {
			failures.push('Special:Upload did not reveal the author names + help in semantic-entity mode');
		} else {
			console.log('[ok] Special:Upload author/source mode toggles');
		}

		// --- Add* multi-image dialog: the "Paste from clipboard" option ----
		// It used to throw `ReferenceError: urlInput is not defined` while the
		// dialog initialized (OOUI rendered "Something went wrong"), so the
		// paste mode and the image editor were unreachable on the Add*/
		// Update* image section.
		await page.goto(`${BASE_URL}/wiki/Special:AddPerson/manual`, { waitUntil: 'domcontentloaded', timeout: 60000 });
		await page.waitForSelector('.wb-media-editor .wb-access-add-mount .oo-ui-buttonElement-button', { timeout: 20000 });
		await page.click('.wb-media-editor .wb-access-add-mount .oo-ui-buttonElement-button');
		await page.waitForSelector('.oo-ui-windowManager-modal-active .oo-ui-dialog', { timeout: 15000 });
		const addDialog = await page.evaluate(() => {
			const dlg = document.querySelector('.oo-ui-windowManager-modal-active .oo-ui-dialog');
			const radios = Array.from(dlg.querySelectorAll('input[type="radio"]'));
			return {
				text: dlg.innerText.slice(0, 160),
				clipboard: radios.some((r) => r.value === 'clipboard'),
				hasFileInput: !!dlg.querySelector('input[type="file"]'),
			};
		});
		if (/Something went wrong/i.test(addDialog.text)) {
			failures.push(`AddPerson "Add image" dialog renders OOUI "Something went wrong": ${JSON.stringify(addDialog.text)}`);
		} else if (!addDialog.clipboard || !addDialog.hasFileInput) {
			failures.push(`AddPerson "Add image" dialog lacks the clipboard option/file input: ${JSON.stringify(addDialog)}`);
		} else {
			console.log('[ok] AddPerson "Add image" dialog opens with the Paste-from-clipboard option');
		}
		// Select the clipboard mode and paste an image onto <body> (focus is
		// NOT inside the dialog — the document-level listener must catch it).
		// Click the OOUI radio option like a user: setting the native input's
		// `checked` does NOT update the RadioSelectInputWidget's value, so the
		// dialog would still treat the mode as "file" and ignore the paste.
		const clipboardModeLabel = await page.evaluate(
			() => mw.msg('libresciencetools-upload-mode-clipboard'));
		await page.locator('.oo-ui-dialog .oo-ui-radioOptionWidget',
			{ hasText: clipboardModeLabel }).first().click();
		await page.evaluate(() => new Promise((resolve) => {
			const c = document.createElement('canvas');
			c.width = 40; c.height = 30;
			c.getContext('2d').fillRect(0, 0, 40, 30);
			c.toBlob((blob) => {
				const file = new File([blob], 'dialog-paste.png', { type: blob.type });
				const evt = new Event('paste', { bubbles: true, cancelable: true });
				// items-only clipboard (the browser variant with empty files)
				Object.defineProperty(evt, 'clipboardData', {
					value: {
						files: [],
						items: [ { kind: 'file', type: file.type, getAsFile: () => file } ],
					},
				});
				document.body.dispatchEvent(evt);
				resolve();
			}, 'image/png');
		}));
		await page.waitForFunction(() => {
			const dlg = document.querySelector('.oo-ui-windowManager-modal-active .oo-ui-dialog');
			const f = dlg && dlg.querySelector('input[type="file"]');
			return f && f.files && f.files.length === 1;
		}, { timeout: 15000 }).catch(() => {});
		const dialogPaste = await page.evaluate(() => {
			const dlg = document.querySelector('.oo-ui-windowManager-modal-active .oo-ui-dialog');
			const f = dlg && dlg.querySelector('input[type="file"]');
			return {
				files: f && f.files ? f.files.length : 0,
				editButton: !!(dlg && dlg.querySelector('.oo-ui-buttonElement-button')
					&& Array.from(dlg.querySelectorAll('.oo-ui-buttonElement-button'))
						.some((b) => b.textContent.trim() === mw.msg('libresciencetools-imageeditor-open'))),
			};
		});
		if (dialogPaste.files !== 1) {
			failures.push(`AddPerson "Add image" clipboard paste did not fill its file input: ${JSON.stringify(dialogPaste)}`);
		} else if (!dialogPaste.editButton) {
			failures.push('AddPerson "Add image" dialog lacks the Edit image trigger after a paste');
		} else {
			console.log('[ok] AddPerson "Add image" clipboard paste fills the picker (items-only clipboard) + Edit image is present');
		}
		// Close the dialog (its own Cancel control).
		await page.evaluate(() => {
			const cancel = mw.msg('libresciencetools-access-cancel');
			const buttons = Array.from(document.querySelectorAll(
				'.oo-ui-windowManager-modal-active .oo-ui-dialog .wb-access-dialog-actions .oo-ui-buttonElement-button'
			));
			const btn = buttons.find((b) => b.textContent.trim() === cancel);
			if (btn) {
				btn.click();
			}
		});
		await page.waitForFunction(() =>
			!document.querySelector('.oo-ui-windowManager-modal-active .oo-ui-dialog'),
		{ timeout: 10000 }).catch(() => {});

		// --- Cold-window paste: the listener must be live before the heavy
		// upload modules finish resolving their dependency graph. Paste straight
		// after DOMContentLoaded; the dependency-free uploadpaste module must
		// fill the picker even while uploadform is still loading (the reported
		// "paste works only some of the time").
		await page.goto(`${BASE_URL}/wiki/Special:Upload`, { waitUntil: 'domcontentloaded', timeout: 60000 });
		const formStateAtPaste = await page.evaluate(() => (
			window.mw && mw.loader && typeof mw.loader.getState === 'function'
				? mw.loader.getState('ext.libreScienceTools.uploadform')
				: 'no-mw'
		));
		await page.evaluate(() => new Promise((resolve) => {
			const c = document.createElement('canvas');
			c.width = 30; c.height = 20;
			c.getContext('2d').fillRect(0, 0, 30, 20);
			c.toBlob((blob) => {
				const file = new File([blob], 'cold-paste.png', { type: blob.type });
				const evt = new Event('paste', { bubbles: true, cancelable: true });
				Object.defineProperty(evt, 'clipboardData', { value: { files: [ file ], items: [] } });
				document.body.dispatchEvent(evt);
				resolve();
			}, 'image/png');
		}));
		await page.waitForFunction(() => {
			const f = document.getElementById('wpUploadFile');
			return f && f.files && f.files.length === 1;
		}, { timeout: 8000 }).catch(() => {});
		const coldState = await page.evaluate(() => ({
			files: document.getElementById('wpUploadFile').files.length,
			radio: document.getElementById('wpSourceTypeFile').checked,
			disabled: document.getElementById('wpUploadFile').disabled,
		}));
		if (coldState.files !== 1 || !coldState.radio || coldState.disabled) {
			failures.push(`cold-window paste (uploadform=${formStateAtPaste}) did not fill the picker: ${JSON.stringify(coldState)}`);
		} else {
			console.log(`[ok] cold-window paste fills the picker before uploadform is ready (state was ${formStateAtPaste})`);
		}

		await page.goto(`${BASE_URL}/wiki/Special:Upload`, { waitUntil: 'domcontentloaded', timeout: 60000 });
		await page.waitForSelector('#mw-upload-form', { timeout: 15000 });

		// --- Wikimedia FILE PAGE URL resolution (uploadmeta) --------------
		// A `…/wiki/File:X` URL is an HTML DESCRIPTION page, not the file:
		// the shared module must resolve the file's own bytes URL through
		// the wiki API before fetching (the reported "fetches metadata but
		// not image"), and a CDN URL or a Validate-cached URL must not be
		// resolved again. The API is stubbed (no live Wikimedia call).
		{
			await page.waitForFunction(() =>
				window.mw && window.mw.loader && typeof window.mw.loader.using === 'function');
			const directUrl = 'https://upload.wikimedia.org/wikipedia/commons/0/00/Standard_Model_of_Elementary_Particles.svg';
			const cachedUrl = 'https://upload.wikimedia.org/wikipedia/commons/9/96/Cached.svg';
			const imageInfoRequests = [];
			await page.route('**/w/api.php**', async (route) => {
				const u = new URL(route.request().url());
				if (u.searchParams.get('action') === 'query'
					&& (u.searchParams.get('prop') || '') === 'imageinfo') {
					imageInfoRequests.push(u.host + u.pathname + '?' + u.searchParams.toString());
					await route.fulfill({
						status: 200,
						contentType: 'application/json',
						headers: { 'access-control-allow-origin': '*' },
						body: JSON.stringify({
							query: {
								pages: [ {
									imageinfo: [ {
										url: directUrl,
										mime: 'image/svg+xml',
										width: 1390,
										height: 1330,
										size: 92303,
										thumburl: 'https://upload.wikimedia.org/thumb.png',
									} ],
								} ],
							},
						}),
					});
					return;
				}
				await route.continue();
			});
			try {
				const resolved = await page.evaluate(async ([filePageUrl, cdnUrl, cached]) => {
					await new Promise((r) => mw.loader.using('ext.libreScienceTools.uploadmeta', r));
					const api = mw.libreScienceTools.uploadmeta;
					return {
						filePage: api.isFilePage(filePageUrl),
						cdnPage: api.isFilePage(cdnUrl),
						targetApi: (api.imageInfoTarget(filePageUrl) || {}).api || '',
						direct: await api.resolveBytesUrl(filePageUrl),
						cdn: await api.resolveBytesUrl(cdnUrl),
						cached: await api.resolveBytesUrl(filePageUrl, cached),
					};
				}, [
					'https://en.wikipedia.org/wiki/File:Standard_Model_of_Elementary_Particles.svg',
					'https://upload.wikimedia.org/wikipedia/commons/0/00/X.svg',
					cachedUrl,
				]);
				if (!resolved.filePage || resolved.cdnPage) {
					failures.push(`uploadmeta isFilePage wrong (file page=${resolved.filePage}, cdn=${resolved.cdnPage})`);
				} else if (resolved.targetApi !== 'https://en.wikipedia.org/w/api.php') {
					failures.push(`uploadmeta queried ${JSON.stringify(resolved.targetApi)}, expected the file page's own wiki API`);
				} else if (resolved.direct !== directUrl) {
					failures.push(`uploadmeta resolved a File: page to ${JSON.stringify(resolved.direct)}, expected the direct file URL`);
				} else if (resolved.cdn !== 'https://upload.wikimedia.org/wikipedia/commons/0/00/X.svg') {
					failures.push('uploadmeta rewrote a direct CDN URL');
				} else if (resolved.cached !== cachedUrl) {
					failures.push('uploadmeta ignored the Validate-cached direct URL');
				} else if (imageInfoRequests.length !== 1) {
					failures.push(`uploadmeta made ${imageInfoRequests.length} imageinfo requests, expected exactly 1 (cached/CDN resolve without a lookup)`);
				} else {
					console.log('[ok] uploadmeta resolves a Wikipedia File: page to the direct file URL (one API call; cache/CDN no-ops)');
				}
			} finally {
				await page.unroute('**/w/api.php**');
			}
		}

		// Source gating: Url is the fresh-load default → the file picker is
		// disabled; selecting the File radio enables it.
		if (await page.locator('#wpUploadFile').isEnabled()) {
			failures.push('Special:Upload file picker is enabled while Url is selected');
		} else {
			console.log('[ok] Special:Upload file picker disabled under the Url source');
		}
		await page.check('#wpSourceTypeFile');
		if (!(await page.locator('#wpUploadFile').isEnabled())) {
			failures.push('Special:Upload file picker did not enable after selecting the File radio');
		} else {
			console.log('[ok] Special:Upload file picker enables with the File source');
		}

		// --- Image tools: local preview + resize + extension auto-correct ---
		// Purely client-side (nothing is submitted): the two new option
		// checkboxes default ON; selecting a large local file renders a
		// preview, downscales it to <= 2000 px, and rewrites wpDestFile's
		// extension from the file's real MIME type.
		const resizeChecked = await page.locator('#wpUploadResize').isChecked();
		const autoExtChecked = await page.locator('#wpUploadAutoExt').isChecked();
		if (!resizeChecked || !autoExtChecked) {
			failures.push(`new upload options not default-checked (resize=${resizeChecked}, autoExt=${autoExtChecked})`);
		} else {
			console.log('[ok] resize + auto-correct extension options present, default ON');
		}

		await page.evaluate(async () => {
			const canvas = document.createElement('canvas');
			canvas.width = 3000;
			canvas.height = 2000;
			const ctx = canvas.getContext('2d');
			ctx.fillStyle = '#36c';
			ctx.fillRect(0, 0, 3000, 2000);
			const blob = await new Promise((r) => canvas.toBlob(r, 'image/png'));
			const file = new File([blob], 'Wrong Name.JPG', { type: 'image/png' });
			const dt = new DataTransfer();
			dt.items.add(file);
			const input = document.querySelector('#wpUploadFile');
			input.files = dt.files;
			input.dispatchEvent(new Event('change', { bubbles: true }));
		});
		await page.waitForTimeout(1200);
		const imageState = await page.evaluate(() => {
			const preview = document.querySelector('.wb-image-preview');
			const input = document.querySelector('#wpUploadFile');
			const dest = document.querySelector('#wpDestFile');
			return {
				hasImg: !!(preview && preview.querySelector('img')),
				text: preview ? preview.textContent : '',
				dest: dest ? dest.value : '',
			};
		});
		if (!imageState.hasImg) {
			failures.push('local-file preview did not render an image');
		} else if (!imageState.text.includes('2000')) {
			failures.push(`resize did not downscale to 2000 px (preview: ${JSON.stringify(imageState.text)})`);
		} else {
			console.log('[ok] local-file preview + resize to 2000 px');
		}
		if (!/\.png$/i.test(imageState.dest)) {
			failures.push(`auto-correct extension did not set the .png destination (${imageState.dest})`);
		} else {
			console.log('[ok] auto-correct extension set the destination name');
		}

		// Clear the fixture so the later submit-path checks never upload it.
		await page.evaluate(() => {
			const input = document.querySelector('#wpUploadFile');
			if (input) {
				input.value = '';
				input.dispatchEvent(new Event('change', { bubbles: true }));
			}
		});

		// Drag-and-drop / clipboard paste onto the source area: dropping an
		// image (or pasting one) must switch to the File source and fill the
		// picker (then the shared change handler previews it). Start in Url
		// mode so the mode switch is exercised.
		await page.check('#wpSourceTypeurl');
		await page.evaluate(async () => {
			const canvas = document.createElement('canvas');
			canvas.width = 40; canvas.height = 40;
			canvas.getContext('2d').fillRect(0, 0, 40, 40);
			const blob = await new Promise((r) => canvas.toBlob(r, 'image/png'));
			const dt = new DataTransfer();
			dt.items.add(new File([blob], 'dropped.png', { type: 'image/png' }));
			const input = document.querySelector('#wpUploadFile');
			const wrap = input.closest('.mw-htmlform-field, .oo-ui-fieldLayout, tr') || input;
			wrap.dispatchEvent(new DragEvent('dragover', { bubbles: true, cancelable: true, dataTransfer: dt }));
			wrap.dispatchEvent(new DragEvent('drop', { bubbles: true, cancelable: true, dataTransfer: dt }));
		});
		let uploadState = await page.evaluate(() => ({
			files: document.querySelector('#wpUploadFile').files.length,
			fileChecked: document.querySelector('#wpSourceTypeFile').checked,
		}));
		if (uploadState.files < 1 || !uploadState.fileChecked) {
			failures.push(`drop did not fill the picker + switch to File (files=${uploadState.files}, fileChecked=${uploadState.fileChecked})`);
		} else {
			console.log('[ok] drag-and-drop onto the source area fills the picker + switches to File');
		}

		// Source toggle: switching to URL closes the local-file preview; a
		// stale URL preview/status is cleared when File is selected again.
		await page.check('#wpSourceTypeurl');
		const filePreviewAfterUrl = await page.evaluate(() => {
			const el = document.querySelector('.wb-image-preview');
			return el ? { text: el.textContent.trim(), display: getComputedStyle(el).display } : null;
		});
		if (filePreviewAfterUrl && filePreviewAfterUrl.display !== 'none' && filePreviewAfterUrl.text !== '') {
			failures.push('switching to the URL source left the local-file preview visible');
		}
		await page.evaluate(() => {
			const preview = document.querySelector('.wb-uploadmeta-preview');
			if (preview) {
				preview.innerHTML = '<span>stale URL preview</span>';
				preview.style.display = '';
			}
			const status = document.querySelector('.wb-uploadmeta-status');
			if (status) {
				status.textContent = 'stale URL status';
				status.style.display = '';
			}
		});
		await page.check('#wpSourceTypeFile');
		const urlPreviewAfterFile = await page.evaluate(() => {
			const preview = document.querySelector('.wb-uploadmeta-preview');
			const status = document.querySelector('.wb-uploadmeta-status');
			return {
				preview: preview ? preview.innerHTML : '',
				status: status ? status.textContent : '',
			};
		});
		if (urlPreviewAfterFile.preview !== '' || urlPreviewAfterFile.status !== '') {
			failures.push(`switching to the file source left the URL preview/status (${JSON.stringify(urlPreviewAfterFile)})`);
		} else {
			console.log('[ok] source toggle clears the deselected source preview');
		}

		// Reset, then the clipboard-paste path (the same setFile contract).
		await page.evaluate(() => {
			const input = document.querySelector('#wpUploadFile');
			input.value = '';
			input.dispatchEvent(new Event('change', { bubbles: true }));
		});
		await page.check('#wpSourceTypeurl');
		await page.evaluate(async () => {
			const canvas = document.createElement('canvas');
			canvas.width = 40; canvas.height = 40;
			canvas.getContext('2d').fillRect(0, 0, 40, 40);
			const blob = await new Promise((r) => canvas.toBlob(r, 'image/png'));
			const dt = new DataTransfer();
			dt.items.add(new File([blob], 'pasted.png', { type: 'image/png' }));
			const ev = new ClipboardEvent('paste', { bubbles: true, cancelable: true, clipboardData: dt });
			document.querySelector('#mw-upload-form').dispatchEvent(ev);
		});
		uploadState = await page.evaluate(() => ({
			files: document.querySelector('#wpUploadFile').files.length,
			fileChecked: document.querySelector('#wpSourceTypeFile').checked,
		}));
		if (uploadState.files < 1 || !uploadState.fileChecked) {
			failures.push(`paste did not fill the picker + switch to File (files=${uploadState.files}, fileChecked=${uploadState.fileChecked})`);
		} else {
			console.log('[ok] clipboard paste onto the upload form fills the picker + switches to File');
		}

		// Clear both fixtures so the later submit-path checks never upload.
		await page.evaluate(() => {
			const input = document.querySelector('#wpUploadFile');
			if (input) {
				input.value = '';
				input.dispatchEvent(new Event('change', { bubbles: true }));
			}
		});

		// Empty Author/License warning: cancelling the confirm must keep the
		// page (no navigation). A persistent dialog handler accepts later
		// dialogs (the "upload another" click may warn again).
		await page.check('#wpSourceTypeurl');
		await page.fill('#wpUploadAuthor', '');
		let dialogCount = 0;
		let dialogAction = 'dismiss';
		page.on('dialog', (d) => {
			dialogCount++;
			if (dialogAction === 'accept') {
				d.accept();
			} else {
				d.dismiss();
			}
		});
		dialogCount = 0;
		await page.click('input[name="wpUpload"]');
		await page.waitForTimeout(600);
		if (dialogCount === 0) {
			failures.push('Special:Upload did not warn on an empty Author/License submit');
		} else if (!page.url().includes('Special:Upload')) {
			failures.push('Special:Upload navigated despite cancelling the empty-field warning');
		} else {
			console.log('[ok] Special:Upload warns (cancellable) on empty Author/License');
		}

		// The form submits through a same-origin fetch handler, not a new
		// top-level window and not an iframe (Special:Upload sets
		// X-Frame-Options: DENY): a failed upload must not navigate away.
		const uploadFetchState = await page.evaluate(() => ({
			submitConverted: typeof mw.libreScienceTools?.upload?.submitConverted === 'function',
			target: (document.querySelector('#mw-upload-form') || {}).target || '',
		}));
		if (!uploadFetchState.submitConverted) {
			failures.push('Special:Upload fetch submission hook missing');
		} else {
			console.log('[ok] Special:Upload submits through the fetch handler');
		}

		// "Submit and upload another": the button carries name=wpUpload
		// value=another, opens the destination tab synchronously and submits
		// the form through the same-origin fetch handler. Force a stale CSRF
		// token: the form refreshes it and retries the SAME upload
		// automatically (the file and destination tab survive the retry).
		const anotherName = await page.locator('#wpUploadAnother').getAttribute('name');
		const anotherValue = await page.locator('#wpUploadAnother').getAttribute('value');
		if (anotherName !== 'wpUpload' || anotherValue !== 'another') {
			failures.push(`"upload another" button carries name=${anotherName} value=${anotherValue}, expected wpUpload/another`);
		}
		const retryFileName = `token-retry-${Date.now()}.png`;
		// The form refreshes its CSRF token on load; wait for that request to
		// settle, then force the stale token the auto-retry should recover.
		await page.waitForTimeout(1500);
		await page.evaluate(async (name) => {
			const canvas = document.createElement('canvas');
			canvas.width = 2;
			canvas.height = 2;
			canvas.getContext('2d').fillRect(0, 0, 2, 2);
			const blob = await new Promise((r) => canvas.toBlob(r, 'image/png'));
			const dt = new DataTransfer();
			dt.items.add(new File([blob], name, { type: 'image/png' }));
			const fileRadio = document.querySelector('#wpSourceTypeFile');
			fileRadio.checked = true;
			fileRadio.dispatchEvent(new Event('change', { bubbles: true }));
			const input = document.querySelector('#wpUploadFile');
			input.disabled = false;
			input.files = dt.files;
			input.dispatchEvent(new Event('change', { bubbles: true }));
			document.querySelector('#wpEditToken').value = 'invalid-token';
		}, retryFileName);
		dialogAction = 'accept';
		const popupPromise = page.waitForEvent('popup', { timeout: 10000 }).catch(() => null);
		await page.click('#wpUploadAnother');
		const popup = await popupPromise;
		if (!popup) {
			failures.push('"upload another" did not open the destination tab');
		}
		let uploadRetried = false;
		if (popup) {
			try {
				await popup.waitForURL(/\/wiki\/File:/, { timeout: 30000 });
				uploadRetried = true;
			} catch (e) {
				failures.push('a stale CSRF token was not retried automatically (the destination tab never reached a File: page)');
			}
		}
		await page.waitForTimeout(1000);
		const retriedUpload = await page.evaluate(() => ({
			url: location.href,
			token: (document.querySelector('#wpEditToken') || {}).value || '',
		}));
		if (!retriedUpload.url.includes('Special:Upload')) {
			failures.push('the automatic token retry navigated the original tab away');
		}
		if (!retriedUpload.token || retriedUpload.token === 'invalid-token') {
			failures.push('a stale CSRF token was not refreshed before the automatic retry');
		}
		if (uploadRetried) {
			console.log('[ok] a stale CSRF token is refreshed and the upload is retried automatically');
		}
		if (popup && !popup.isClosed()) {
			await popup.close().catch(() => {});
		}
		// --- Duplicate-name warning: the stock warning page appears
		// immediately. The old "Review" interstitial re-submitted the original
		// form without wpUpload, so the server treated it as a fresh GET and
		// the upload was silently cancelled.
		if (await page.locator('#mw-upload-form').count() === 0) {
			await page.goto(`${BASE_URL}/wiki/Special:Upload`, { waitUntil: 'domcontentloaded', timeout: 60000 });
			await page.waitForSelector('#mw-upload-form', { timeout: 15000 });
		}
		await page.evaluate(async (name) => {
			const canvas = document.createElement('canvas');
			canvas.width = 2;
			canvas.height = 2;
			canvas.getContext('2d').fillRect(0, 0, 2, 2);
			const blob = await new Promise((r) => canvas.toBlob(r, 'image/png'));
			const dt = new DataTransfer();
			dt.items.add(new File([blob], name, { type: 'image/png' }));
			const fileRadio = document.querySelector('#wpSourceTypeFile');
			fileRadio.checked = true;
			fileRadio.dispatchEvent(new Event('change', { bubbles: true }));
			const input = document.querySelector('#wpUploadFile');
			input.disabled = false;
			input.files = dt.files;
			input.dispatchEvent(new Event('change', { bubbles: true }));
			const author = document.querySelector('#wpUploadAuthor');
			if (author) author.value = 'E2E';
			const license = document.querySelector('#mw-input-wpLicense input');
			if (license) {
				license.value = 'All rights reserved';
				license.dispatchEvent(new Event('input', { bubbles: true }));
				license.dispatchEvent(new Event('change', { bubbles: true }));
			}
		}, retryFileName);
		await page.waitForFunction(() => {
			const btn = document.querySelector('input[name="wpUpload"]');
			return btn && !btn.disabled;
		}, { timeout: 15000 }).catch(() => {});
		// Let core's async destination check settle, then clear its ack so the
		// SERVER returns the stock warning page (the client-side ack would make
		// core skip the redundant "exists" warning).
		await page.waitForTimeout(1000);
		await page.evaluate(() => {
			const ack = document.getElementById('wpDestFileWarningAck');
			if (ack) ack.value = '';
		});
		await page.click('input[name="wpUpload"]');
		let warningShown = false;
		try {
			await page.waitForSelector('.mw-destfile-warning, input[name="wpUploadIgnoreWarning"]', { timeout: 30000 });
			warningShown = true;
		} catch (e) { /* reported below */ }
		const warningState = await page.evaluate(() => ({
			url: location.href,
			reviewButton: document.querySelectorAll('#wb-upload-error .wb-upload-review-btn').length,
			sessionKey: (document.querySelector('input[name="wpSessionKey"]') || {}).value || '',
			warningBox: !!document.querySelector('.mw-destfile-warning'),
			form: !!document.querySelector('#mw-upload-form'),
		}));
		if (!warningShown || !warningState.warningBox || !warningState.form) {
			failures.push(`a duplicate-name upload did not show the stock warning page immediately (${JSON.stringify(warningState)})`);
		} else if (warningState.reviewButton !== 0) {
			failures.push('the old "Review" interstitial is still rendered on a warning');
		} else if (!warningState.sessionKey) {
			failures.push('the stock warning page carries no stash key (wpSessionKey)');
		} else {
			console.log('[ok] a duplicate-name upload shows the stock warning page immediately (no Review click)');
		}
		await page.goto(`${BASE_URL}/wiki/Special:Upload`, { waitUntil: 'domcontentloaded', timeout: 60000 });

		// Best-effort cleanup: the retried upload created File:<retryFileName>.
		await page.evaluate(async (title) => {
			await new Promise((r) => mw.loader.using('mediawiki.api', r));
			try {
				await new mw.Api().postWithToken('csrf', { action: 'delete', title, format: 'json' });
			} catch (e) { /* best-effort cleanup */ }
		}, `File:${retryFileName}`).catch(() => {});
		await page.evaluate(() => {
			const input = document.querySelector('#wpUploadFile');
			if (input) {
				input.value = '';
				input.dispatchEvent(new Event('change', { bubbles: true }));
			}
		});

		// --- Edit-page stale-token auto-retry ---------------------------
		// Core forces a preview when the edit token is stale. The same-origin
		// marker + editsessionretry.js must resubmit the re-rendered form once
		// with the fresh token, saving the edit.
		const editTitle = `EditRetryUX${Date.now()}`;
		await page.evaluate(async (title) => {
			await new Promise((r) => mw.loader.using('mediawiki.api', r));
			await new mw.Api().postWithToken('csrf', {
				action: 'edit', title, text: 'Original text.', createonly: true,
			});
		}, editTitle);
		try {
			await page.goto(`${BASE_URL}/wiki/${encodeURIComponent(editTitle)}?action=edit`,
				{ waitUntil: 'domcontentloaded', timeout: 60000 });
			await page.waitForSelector('#wpTextbox1', { timeout: 15000 });
			const expectedText = `Auto-retried edit ${Date.now()}`;
			await page.fill('#wpTextbox1', expectedText);
			await page.evaluate(() => {
				// The core edit form's token input has a NAME but no id.
				const token = document.querySelector('input[name="wpEditToken"]')
					|| document.getElementById('wpEditToken');
				if (token) token.value = 'invalid-token';
			});
			await page.click('#wpSave');
			await page.waitForFunction(
				(text) => !location.search.includes('action=edit')
					&& (document.querySelector('#mw-content-text') || {}).innerText?.includes(text),
				expectedText,
				{ timeout: 30000 }
			).catch(() => {});
			const savedEdit = await page.evaluate(() => ({
				url: location.href,
				text: (document.querySelector('#mw-content-text') || {}).innerText || '',
			}));
			if (savedEdit.url.includes('action=edit') || !savedEdit.text.includes(expectedText)) {
				failures.push('the edit-page stale-token auto-retry did not save the edit');
			} else {
				console.log('[ok] a stale edit token is refreshed and the edit is saved automatically');
			}
		} finally {
			await page.evaluate(async (title) => {
				await new Promise((r) => mw.loader.using('mediawiki.api', r));
				try {
					await new mw.Api().postWithToken('csrf', { action: 'delete', title, format: 'json' });
				} catch (e) { /* best-effort cleanup */ }
			}, editTitle).catch(() => {});
		}

		// --- Printable version: clean title + authors + cover popup ------
		// A scratch User: subpage exercises the namespace + subpage-parent
		// strip (Title::getSubpageText); the fixture is deleted afterwards.
		const printTitle = `User:${USER}/Print UX ${Date.now()}`;
		await page.waitForFunction(() => window.mw && window.mw.loader && typeof window.mw.loader.using === 'function');
		await page.evaluate(async (title) => {
			await new Promise((r) => mw.loader.using('mediawiki.api', r));
			await new mw.Api().postWithToken('csrf', {
				action: 'edit', title, text: 'Printable-version UX fixture. {{#content:Q96}}', createonly: true,
			});
		}, printTitle);
		try {
			await page.goto(`${BASE_URL}/wiki/${encodeURIComponent(printTitle.replace(/ /g, '_'))}`,
				{ waitUntil: 'domcontentloaded', timeout: 60000 });
			await page.waitForSelector('#ca-wb-print', { timeout: 15000 });

			// Userspace subpage title: `<leaf> by @<user>` with the author
			// linked to the user page (the server sets the text; JS adds <a>).
			const h1Leaf = printTitle.split('/').pop();
			await page.waitForSelector('#firstHeading .wb-userpage-by a', { timeout: 15000 });
			const userHeading = await page.evaluate(() => {
				const h1 = document.getElementById('firstHeading');
				const link = h1.querySelector('.wb-userpage-by a');
				return {
					text: h1.textContent.replace(/\s+/g, ' ').trim(),
					// Absolute, resolved URL (works for /wiki/… and index.php).
					href: link ? link.href : '',
					label: link ? link.textContent : '',
				};
			});
			const expectedHeading = `${h1Leaf} by @${USER}`;
			const authorOk = userHeading.href.includes(`/wiki/User:${USER}`)
				|| userHeading.href.includes(`title=User:${USER}`);
			if (userHeading.text !== expectedHeading) {
				failures.push(`user page H1 is ${JSON.stringify(userHeading.text)}, expected ${JSON.stringify(expectedHeading)}`);
			} else if (!authorOk) {
				failures.push(`user page author link is ${JSON.stringify(userHeading.href)}, expected User:${USER}`);
			} else if (userHeading.label !== `@${USER}`) {
				failures.push(`user page author label is ${JSON.stringify(userHeading.label)}, expected @${USER}`);
			} else {
				console.log('[ok] user subpage H1 is "<title> by @<user>" with a linked author');
			}

			// The Download button joins the shared .wb-embed-toolbar row (this page is
			// not a content page → the 'embed' surface).
			if (await page.locator('.wb-embed-toolbar #ca-wb-print').count() !== 1) {
				failures.push('download button is not inside the .wb-embed-toolbar row (non-content page)');
			} else {
				console.log('[ok] download button joins the .wb-embed-toolbar row');
			}

			const leaf = printTitle.split('/').pop();
			const cfgTitle = await page.evaluate(() => mw.config.get('wbPrintTitle'));
			if (cfgTitle !== leaf) {
				failures.push(`wbPrintTitle is ${JSON.stringify(cfgTitle)}, expected ${JSON.stringify(leaf)}`);
			} else {
				console.log(`[ok] print title drops the namespace + subpage parent (${leaf})`);
			}

			// The Save-as-PDF suggested filename uses the namespace-stripped
			// FULL title (subpage slashes kept, spaces/slashes -> "_").
			const expectedFile = printTitle
				.replace(/^[^:]+:/, '')
				.replace(/[\/\s]+/g, '_') + '.pdf';
			const originalTitle = await page.title();

			// Stub window.print so the dialog never blocks the test; capture
			// the document.title the browser would use as the filename.
			await page.evaluate(() => {
				window.__printed = 0;
				window.__printedTitle = null;
				window.print = () => {
					window.__printed++;
					window.__printedTitle = document.title;
				};
			});

			// The Download menu wording (exact): Download / PDF / HTML /
			// Wikitext (.wiki).
			await page.click('#ca-wb-print');
			await page.waitForSelector('.wb-download-menu', { timeout: 10000 });
			const downloadLabels = await page.$$eval(
				'.wb-download-menu [data-download] .oo-ui-labelElement-label',
				( els ) => els.map( ( e ) => e.textContent.trim() )
			);
			const menuTitle = ( await page.locator( '.oo-ui-popupWidget-head .oo-ui-labelElement-label' ).textContent() || '' ).trim();
			const expectedLabels = [ 'PDF', 'HTML', 'Wikitext (.wiki)' ];
			if ( JSON.stringify( downloadLabels ) !== JSON.stringify( expectedLabels ) ) {
				failures.push( `Download menu options are ${JSON.stringify( downloadLabels )}, expected ${JSON.stringify( expectedLabels )}` );
			} else if ( menuTitle !== 'Download' ) {
				failures.push( `Download menu title is ${JSON.stringify( menuTitle )}, expected "Download"` );
			} else {
				console.log( '[ok] Download menu wording: Download / PDF / HTML / Wikitext (.wiki)' );
			}

			// The Download button opens the menu; PDF opens the print popup
			// with the cover-page option.
			await openPrintFromDownloadMenu(page);
			if (await page.locator('.wb-print-popup input[type="checkbox"]').count() !== 1) {
				failures.push('print popup lacks the "Add a cover page" option');
			} else {
				console.log('[ok] print popup offers the cover-page option');
			}

			// Cover-path print: a centered cover page carrying title + authors.
			await page.check('.wb-print-popup input[type="checkbox"]');
			await page.click('.wb-print-popup .wb-print-popup-actions .oo-ui-buttonElement-button');
			await page.waitForFunction(() => window.__printed === 1, null, { timeout: 10000 });
			await page.waitForSelector('.wb-print-cover .wb-print-title', { state: 'attached', timeout: 10000 });
			const coverText = ((await page.locator('.wb-print-cover .wb-print-title').textContent()) || '').trim();
			const coverAuthors = await page.locator('.wb-print-cover .wb-print-authors').count();
			if (coverText !== leaf) {
				failures.push(`print cover title is ${JSON.stringify(coverText)}, expected ${JSON.stringify(leaf)}`);
			} else if (coverAuthors > 1) {
				failures.push(`print cover has ${coverAuthors} authors lines`);
			} else {
				console.log('[ok] print cover page prints the title'
					+ (coverAuthors === 1 ? ' + authors' : ' (bot-only fixture: authors omitted)'));
			}
			if (!(await page.evaluate(() => document.body.classList.contains('wb-printing')))) {
				failures.push('print flow did not add the wb-printing body class');
			}

			// The own-page licence block follows the cover: four 30x30 deed
			// glyphs + the deed summary.
			const licenseCount = await page.locator('.wb-print-license').count();
			const glyphCount = await page.locator('.wb-print-license .wb-license-glyph').count();
			const licenseAfterCover = await page.evaluate(() => {
				const cover = document.querySelector('.wb-print-cover');
				const licence = document.querySelector('.wb-print-license');
				return !!(cover && licence &&
					(cover.compareDocumentPosition(licence) & Node.DOCUMENT_POSITION_FOLLOWING));
			});
			if (licenseCount !== 1) {
				failures.push(`print flow rendered ${licenseCount} licence pages, expected 1`);
			} else if (glyphCount !== 4) {
				failures.push(`print licence page has ${glyphCount} deed glyphs, expected 4`);
			} else if (!licenseAfterCover) {
				failures.push('print licence page is not after the cover');
			} else {
				console.log('[ok] print licence page (4 deed glyphs) follows the cover');
			}

			// The Save-as-PDF dialog suggests document.title as the filename.
			const printedFile = await page.evaluate(() => window.__printedTitle);
			if (printedFile !== expectedFile) {
				failures.push(`print filename is ${JSON.stringify(printedFile)}, expected ${JSON.stringify(expectedFile)}`);
			} else {
				console.log(`[ok] print filename is ${expectedFile}`);
			}

			// afterprint cleans up the print DOM and restores the tab title.
			await page.evaluate(() => window.dispatchEvent(new Event('afterprint')));
			const restoredTitle = await page.title();
			if (restoredTitle !== originalTitle) {
				failures.push(`document.title not restored after print (${JSON.stringify(restoredTitle)} != ${JSON.stringify(originalTitle)})`);
			} else {
				console.log('[ok] document.title restored after print');
			}

			// HTML download: a standalone document of the rendered article.
			await page.click('#ca-wb-print');
			await page.waitForSelector('.wb-download-menu', { timeout: 10000 });
			const [htmlDownload] = await Promise.all([
				page.waitForEvent('download', { timeout: 15000 }),
				page.click('.wb-download-menu [data-download="html"] .oo-ui-buttonElement-button'),
			]);
			const htmlText = readFileSync(await htmlDownload.path(), 'utf8');
			if (!htmlDownload.suggestedFilename().endsWith('.html')) {
				failures.push(`HTML download filename is ${JSON.stringify(htmlDownload.suggestedFilename())}`);
			} else if (!htmlText.includes('Printable-version UX fixture.')) {
				failures.push('HTML download does not contain the article text');
			} else if (!htmlText.includes('<html lang=') || !htmlText.includes('<h1>')) {
				failures.push('HTML download is not a standalone document');
			} else if (!htmlText.includes('wb-license') ||
				!htmlText.includes('creativecommons.org/licenses/by-nc-sa/4.0/') ||
				!htmlText.includes('cc-by-nc-sa.png')) {
				failures.push('HTML download lacks the CC BY-NC-SA licence footer');
			} else {
				console.log('[ok] Download → HTML produces a standalone rendered HTML file');
			}

			// Wikitext download: dynamic content expanded (no raw parser
			// function survives; action=expandtemplates owns the expansion).
			await page.click('#ca-wb-print');
			await page.waitForSelector('.wb-download-menu', { timeout: 10000 });
			const [wikiDownload] = await Promise.all([
				page.waitForEvent('download', { timeout: 20000 }),
				page.click('.wb-download-menu [data-download="wikitext"] .oo-ui-buttonElement-button'),
			]);
			const wikiText = readFileSync(await wikiDownload.path(), 'utf8');
			if (!wikiDownload.suggestedFilename().endsWith('.wiki')) {
				failures.push(`wikitext download filename is ${JSON.stringify(wikiDownload.suggestedFilename())}`);
			} else if (!wikiText.includes('Printable-version UX fixture.')) {
				failures.push('wikitext download does not contain the article text');
			} else if (wikiText.includes('{{#content:')) {
				failures.push('wikitext download still contains the raw {{#content:}} parser function');
			} else if (!wikiText.startsWith('Content owned by Ronzz.org below is shared with you under a')) {
				failures.push('wikitext download does not start with the licence notice');
			} else {
				console.log('[ok] Download → wikitext expands {{#content:}} to actual wikitext');
			}

			// The core sidebar "Printable version" link opens the same popup —
			// and must NOT fire window.print(): core's mediawiki.page.ready
			// binds its OWN `#t-print a` handler that calls it, so the
			// capture-phase interception must beat it (otherwise the PDF
			// dialog opens before the contributor can tick the cover-page
			// checkbox).
			const printedBefore = await page.evaluate(() => window.__printed);
			await page.click('#t-print a');
			await page.waitForSelector('.wb-print-popup', { timeout: 10000 });
			const printedAfter = await page.evaluate(() => window.__printed);
			if (printedAfter !== printedBefore) {
				failures.push(`sidebar "Printable version" fired window.print() (${printedBefore} -> ${printedAfter}) instead of only opening the popup`);
			} else {
				console.log('[ok] the sidebar "Printable version" link opens the popup without firing window.print()');
			}
		} finally {
			await page.waitForFunction(() => window.mw && window.mw.loader && typeof window.mw.loader.using === 'function');
			await page.evaluate(async (title) => {
				await new Promise((r) => mw.loader.using('mediawiki.api', r));
				try {
					await new mw.Api().postWithToken('csrf', { action: 'delete', title });
				} catch (e) { /* best-effort cleanup */ }
			}, printTitle).catch(() => {});
		}

		// --- Archive page: H1 index link + archive print cover ----------
		// The external-text archive page prints the SOURCE work and its
		// provenance, never the wiki contributors; the cover option is
		// pre-selected because the page's own heading is the external text.
		const archiveLeaf = `Print UX archive ${Date.now()} (Webpage)`;
		const archiveTitle = `Source:${archiveLeaf}/archivedText`;
		await page.waitForFunction(() => window.mw && window.mw.loader && typeof window.mw.loader.using === 'function');
		await page.evaluate(async (title) => {
			await new Promise((r) => mw.loader.using('mediawiki.api', r));
			await new mw.Api().postWithToken('csrf', {
				action: 'edit', title, text: 'Archive UX fixture.', createonly: true,
			});
		}, archiveTitle);
		try {
			await page.goto(`${BASE_URL}/wiki/${encodeURIComponent(archiveTitle.replace(/ /g, '_'))}`,
				{ waitUntil: 'domcontentloaded', timeout: 60000 });
			await page.waitForSelector('#ca-wb-print', { timeout: 15000 });

			// The namespace name is an index link; "in" stays plain text.
			await page.waitForSelector('#firstHeading .wb-namespace-name a', { timeout: 15000 });
			const nsLink = await page.evaluate(() => {
				const link = document.querySelector('#firstHeading .wb-namespace-name a');
				return link ? { href: link.href, label: link.textContent } : null;
			});
			if (!nsLink || !nsLink.href.includes('Special:EntityIndex') || nsLink.label !== 'Source') {
				failures.push(`archive H1 namespace index link is ${JSON.stringify(nsLink)}`);
			} else {
				console.log('[ok] H1 namespace name links to Special:EntityIndex');
			}

			await page.evaluate(() => {
				window.__printed = 0;
				window.__printedTitle = null;
				window.print = () => {
					window.__printed++;
					window.__printedTitle = document.title;
				};
			});
			await openPrintFromDownloadMenu(page);
			if (!(await page.locator('.wb-print-popup input[type="checkbox"]').isChecked())) {
				failures.push('archive print cover option is not pre-selected');
			}
			await page.click('.wb-print-popup .wb-print-popup-actions .oo-ui-buttonElement-button');
			await page.waitForFunction(() => window.__printed === 1, null, { timeout: 10000 });
			await page.waitForSelector('.wb-print-archive-cover .wb-print-title', { state: 'attached', timeout: 10000 });
			const archiveCover = ((await page.locator('.wb-print-archive-cover h1.wb-print-title').textContent()) || '').trim();
			const archiveMeta = ((await page.locator('.wb-print-archive-cover .wb-print-archive-meta').textContent()) || '').trim();
			const archiveAuthors = await page.locator('.wb-print-archive-cover .wb-print-authors').count();
			if (archiveCover !== archiveLeaf) {
				failures.push(`archive cover title is ${JSON.stringify(archiveCover)}, expected ${JSON.stringify(archiveLeaf)}`);
			} else if (!archiveMeta.startsWith('Text archived on')) {
				failures.push(`archive cover provenance line is ${JSON.stringify(archiveMeta)}`);
			} else if (archiveAuthors !== 0) {
				failures.push(`archive cover has ${archiveAuthors} contributor lines (must be none)`);
			} else {
				console.log('[ok] archive cover prints the source title (class) and provenance, no authors');
			}
			const archiveFile = await page.evaluate(() => window.__printedTitle);
			if (!String(archiveFile).startsWith('Print_UX_archive_') || !String(archiveFile).endsWith('(Webpage).pdf')) {
				failures.push(`archive print filename is ${JSON.stringify(archiveFile)}`);
			} else {
				console.log(`[ok] archive print filename is ${archiveFile}`);
			}
			await page.evaluate(() => window.dispatchEvent(new Event('afterprint')));
		} finally {
			await page.waitForFunction(() => window.mw && window.mw.loader && typeof window.mw.loader.using === 'function');
			await page.evaluate(async (title) => {
				await new Promise((r) => mw.loader.using('mediawiki.api', r));
				try {
					await new mw.Api().postWithToken('csrf', { action: 'delete', title });
				} catch (e) { /* best-effort cleanup */ }
			}, archiveTitle).catch(() => {});
		}

		// --- Content-page toolbar order (mention → citation → print) ---
		// The shared order primitive ranks each control regardless of module
		// load order (print.js loads first and used to append its button
		// before the others). A Main-namespace fixture gives the inline
		// .wb-content-page-toolbar.
		const contentTitle = `Toolbar UX ${Date.now()}`;
		await page.waitForFunction(() => window.mw && window.mw.loader && typeof window.mw.loader.using === 'function');
		await page.evaluate(async (title) => {
			await new Promise((r) => mw.loader.using('mediawiki.api', r));
			await new mw.Api().postWithToken('csrf', {
				action: 'edit', title, text: 'Toolbar order fixture.', createonly: true,
			});
		}, contentTitle);
		try {
			await page.goto(`${BASE_URL}/wiki/${encodeURIComponent(contentTitle.replace(/ /g, '_'))}`,
				{ waitUntil: 'domcontentloaded', timeout: 60000 });
			await page.waitForSelector('.wb-content-page-toolbar #ca-wb-print', { timeout: 15000 });
			await page.waitForSelector('.wb-content-page-toolbar #ca-wb-llmcontext', { timeout: 15000 });
			const contentWant = [ 'ca-wb-content-copymention', 'ca-wb-content-copycite', 'ca-wb-llmcontext', 'ca-wb-print' ];
			const contentGot = await toolbarOrder(page, '.wb-content-page-toolbar', contentWant);
			if (JSON.stringify(contentGot) !== JSON.stringify(contentWant)) {
				failures.push(`content-page toolbar order is ${JSON.stringify(contentGot)}, expected ${JSON.stringify(contentWant)}`);
			} else {
				console.log('[ok] content-page toolbar order: mention → citation → LLM context → print');
			}
		} finally {
			await page.waitForFunction(() => window.mw && window.mw.loader && typeof window.mw.loader.using === 'function');
			await page.evaluate(async (title) => {
				await new Promise((r) => mw.loader.using('mediawiki.api', r));
				try {
					await new mw.Api().postWithToken('csrf', { action: 'delete', title });
				} catch (e) { /* best-effort cleanup */ }
			}, contentTitle).catch(() => {});
		}

		// --- AddSource/law "Add more" popup (label, citation, z-index) ---
		// Create the parent legislation via the API, then drive the law web
		// form: the URL query-param prefill fills the parent, the "Add more"
		// submit opens the success popup. The popup's primary button must show
		// the RESOLVED label (not the raw message key), offer "Copy internal
		// citation", and its "Copy citation" popup must stack ABOVE the dialog
		// and be clickable.
		const legislationLabel = 'Law UX E2E legislation ' + Date.now();
		const legislationQid = await page.evaluate(async (title) => {
			await new Promise((r) => mw.loader.using('mediawiki.api', r));
			const res = await new mw.Api().postWithToken('csrf', {
				action: 'addsource', class: 'legislation', title,
				language: 'fr', confirmDuplicate: '1', format: 'json',
			});
			return res.source ? res.source.entityId : null;
		}, legislationLabel);
		let lawQid = null;
		if (!legislationQid) {
			failures.push('could not create the legislation fixture for the law Add-more check');
		} else {
			try {
				await page.goto(
					`${BASE_URL}/wiki/Special:AddSource/law/manual?parent=${legislationQid}&referenceCode=Article%201`,
					{ waitUntil: 'domcontentloaded', timeout: 60000 });
				await page.waitForSelector('input[name="wpparent"]', { timeout: 15000 });
				const prefilled = await page.inputValue('input[name="wpparent"]');
				if (prefilled !== legislationQid) {
					failures.push(`law form GET prefill: wpparent=${JSON.stringify(prefilled)}, expected ${legislationQid}`);
				} else {
					console.log('[ok] law form fills the parent from the URL query (GET prefill)');
				}

				await page.fill('textarea[name="wpcontent"]', 'Le premier alinéa. UX addmore.');
				await page.click('button[name="wpaddMore"]');
				await page.waitForSelector('.wb-addmore-actions', { timeout: 15000 });
				lawQid = new URL(page.url()).searchParams.get('created');

				const label = (await page.locator('.wb-addmore-actions .wb-update-basic-btn').innerText()).trim();
				if (label !== 'Update basic information') {
					failures.push(`Add-more popup primary button reads ${JSON.stringify(label)}, expected "Update basic information"`);
				} else {
					console.log('[ok] Add-more popup shows the resolved "Update basic information" label');
				}

				if (await page.locator('.wb-addmore-actions #ca-wb-source-cite-internal').count() !== 1) {
					failures.push('Add-more popup lacks the "Copy internal citation" button');
				} else {
					console.log('[ok] Add-more popup offers "Copy internal citation"');
				}

				await page.click('.wb-addmore-actions #ca-wb-embed-cite');
				await page.waitForSelector('.wb-citation-popup', { timeout: 10000 });
				const stacked = await page.evaluate(() => {
					const popup = document.querySelector('.wb-citation-popup-widget');
					const dialog = document.querySelector('.oo-ui-windowManager > .oo-ui-dialog');
					return !!(popup && dialog
						&& parseInt(getComputedStyle(popup).zIndex, 10) > parseInt(getComputedStyle(dialog).zIndex, 10));
				});
				if (!stacked) {
					failures.push('citation popup does not stack above the modal dialog (z-index)');
				}
				// A click on the popup's copy button only lands when the popup
				// is actually on top (Playwright fails on pointer interception).
				await page.click('.wb-citation-popup .oo-ui-buttonElement-button', { timeout: 10000 });
				console.log('[ok] citation popup renders above the Add-more dialog and is clickable');

				// The provision's Source: page carries the full row; assert the
				// shared left→right order (update → internal citation → mention
				// → embed → citation → LLM context → print → claim).
				const sourceTitle = `Source:Article 1 of ${legislationLabel} (Legislation)`;
				await page.goto(
					`${BASE_URL}/wiki/${encodeURIComponent(sourceTitle.replace(/ /g, '_'))}`,
					{ waitUntil: 'domcontentloaded', timeout: 60000 });
				await page.waitForSelector('.wb-embed-toolbar #ca-wb-embed-copy', { timeout: 15000 });
				await page.waitForSelector('.wb-embed-toolbar #ca-wb-embed-cite', { timeout: 15000 });
				await page.waitForSelector('.wb-embed-toolbar #ca-wb-llmcontext', { timeout: 15000 });
				const embedWant = [
					'ca-wb-update-basic',
					'ca-wb-source-cite-internal',
					'ca-wb-mention',
					'ca-wb-embed-copy',
					'ca-wb-embed-cite',
					'ca-wb-llmcontext',
					'ca-wb-print',
					'ca-wb-claim',
				];
				const embedGot = await toolbarOrder(page, '.wb-embed-toolbar', embedWant);
				if (JSON.stringify(embedGot) !== JSON.stringify(embedWant)) {
					failures.push(`Source: toolbar order is ${JSON.stringify(embedGot)}, expected ${JSON.stringify(embedWant)}`);
				} else {
					console.log('[ok] Source: toolbar order: update → internal citation → mention → embed → citation → LLM context → print → claim');
				}
			} catch (e) {
				failures.push('AddSource/law Add-more popup check failed: ' + e.message);
			} finally {
				// Best-effort cleanup: the provision + its Source: page, then
				// the legislation + its Source: page.
				const lawLabel = `Article 1 of ${legislationLabel} (Legislation)`;
				await page.waitForFunction(() => window.mw && window.mw.loader && typeof window.mw.loader.using === 'function');
				await page.evaluate(async (titles) => {
					await new Promise((r) => mw.loader.using('mediawiki.api', r));
					const api = new mw.Api();
					for (const title of titles) {
						if (!title) {
							continue;
						}
						try {
							await api.postWithToken('csrf', { action: 'delete', title, format: 'json' });
						} catch (e) { /* best-effort cleanup */ }
					}
				}, [
					lawQid ? `Item:${lawQid}` : null,
					`Item:${legislationQid}`,
					`Source:${lawLabel}`,
					`Source:${legislationLabel} (Legislation)`,
				]).catch(() => {});
			}
		}

		// --- Main-namespace subpages -------------------------------------
		// Read-only parse probe: no page needs to exist. With Main subpages
		// enabled, the magic word resolves to the leaf; while `NS_MAIN` was
		// excluded it returned the full title.
		const subpageProbe = await api({
			action: 'parse',
			title: 'Matrix/Practice/Matrix_multiplication',
			text: '{{SUBPAGENAME}}',
			contentmodel: 'wikitext',
			format: 'json',
		});
		const subpageHtml = subpageProbe
			&& subpageProbe.parse && subpageProbe.parse.text && subpageProbe.parse.text['*'];
		// {{SUBPAGENAME}} returns the title text form (spaces, not the URL
		// underscores used in the title parameter).
		if (!subpageHtml || !subpageHtml.includes('Matrix multiplication')) {
			failures.push('Main namespace subpages are not enabled ({{SUBPAGENAME}} did not resolve)');
		} else {
			console.log('[ok] Main namespace subpages are enabled ({{SUBPAGENAME}})');
		}
	} finally {
		await browser.close();
	}

	if (pageErrors.length) failures.push(`page errors: ${pageErrors.join(' | ')}`);
	if (consoleErrors.length) failures.push(`console errors: ${consoleErrors.join(' | ')}`);

	if (failures.length) {
		console.error(`wiki UX E2E FAILED:\n - ${failures.join('\n - ')}`);
		process.exit(1);
	}
	console.log('wiki UX E2E: all checks passed');
}

main().catch((err) => {
	console.error('wiki UX E2E FAILED:', err);
	process.exit(1);
});
