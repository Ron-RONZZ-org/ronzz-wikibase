#!/usr/bin/env node
/**
 * UX E2E for the dual-track math renderer — Playwright browser suite.
 *
 * Default (KaTeX):
 *   - `$…$` / `$$…$$` / `gathered` / `\tag` / `\overline` / mhchem `\ce{}`
 *     render as `.katex` (no `mjx-container`, no `ext.SimpleMathJax`), while
 *     `<syntaxhighlight>` code stays untouched;
 *   - the KaTeX right-click menu offers Show TeX code / Copy TeX code and
 *     copies the TeX source;
 *   - the Appearance "Math renderer" radio switches to MathJax (persisted in
 *     the preference cookie after consent) and the page reloads into
 *     `mjx-container` output.
 *
 * MathJax fallback/compatibility:
 *   - a page carrying `\\label`/`\\eqref` loads MathJax even when the reader
 *     preference is KaTeX; MathJax 4, its v4 `\\overline` extender, assistive
 *     MathML, multiline rows, tags and label resolution are verified there.
 *
 * Usage:
 *     node run_math_ux_e2e.mjs --base-url https://librescience.org \
 *         --api-url https://librescience.org/api.php \
 *         --user SeedBot --password-file seed/.seedbot.pass [--headed] [--keep]
 *
 * License: GPL-2.0-or-later
 */

import { chromium } from 'playwright';
import { readFileSync } from 'node:fs';
import { dismissCookieNotice } from './cookie_consent_ux_helpers.mjs';

function arg(name, def) {
	const i = process.argv.indexOf(name);
	return i >= 0 ? process.argv[i + 1] : def;
}

const BASE_URL = arg('--base-url', 'https://librescience.org');
const API_URL = arg('--api-url', BASE_URL + '/api.php');
const USER = arg('--user');
const PASSWORD_FILE = arg('--password-file');
const HEADED = process.argv.includes('--headed');
const KEEP = process.argv.includes('--keep');
const CHROME_PATH = process.env.CHROME_PATH || undefined;
const HOST_RESOLVER_RULES = arg('--host-resolver-rules', process.env.HOST_RESOLVER_RULES || '');

if (!USER || !PASSWORD_FILE) {
	console.error('run_math_ux_e2e.mjs: --user and --password-file are required '
		+ '(page creation/deletion needs a real login)');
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
		|| text.includes('No version information available for component');
}

const PAGE_KATEX = `KaTeX default UX E2E scratch page.

Inline: $e^{i\\pi}+1=0$

Display: $$\\int_0^1 x^2 \\, dx$$

Multiline: $$a = b \\\\ c = d$$

Tagged multiline: $$p = q \\\\ r = s \\tag{2}$$

Overline: $\\overline{\\langle v, u \\rangle}$

Chemistry: $\\ce{H2O}$

== Entropy $S = k_B \\ln \\Omega$ ==

Section body for the table of contents.

Code stays literal:
<syntaxhighlight lang="bash">
price=\$5.00
echo "total \${price}0"
</syntaxhighlight>
`;

const PAGE_MATHJAX = `MathJax fallback UX E2E scratch page.

Inline: $e^{i\\pi}+1=0$

Display: $$\\int_0^1 x^2 \\, dx$$

Multiline: $$a = b \\\\ c = d$$

Tagged multiline: $$p = q \\\\ r = s \\tag{2}$$

Labelled: $$E = mc^2 \\label{eq:demo}$$
Reference: $\\eqref{eq:demo}$

Overline: $\\overline{\\langle v, u \\rangle}$

Code stays literal:
<syntaxhighlight lang="bash">
price=\$5.00
echo "total \${price}0"
</syntaxhighlight>
`;

const jar = new Map();

function storeCookies(headers) {
	const list = typeof headers.getSetCookie === 'function' ? headers.getSetCookie() : [];
	for (const raw of list) {
		const [pair] = raw.split(';');
		const eq = pair.indexOf('=');
		if (eq > 0) jar.set(pair.slice(0, eq).trim(), pair.slice(eq + 1).trim());
	}
}

async function api(params, post = false) {
	const url = API_URL + (post ? '' : '?' + new URLSearchParams(params));
	const cookie = [...jar].map(([k, v]) => `${k}=${v}`).join('; ');
	const headers = { 'User-Agent': 'ronzz-wikibase-math-ux-e2e/1.0' };
	if (cookie) headers.cookie = cookie;
	const res = await fetch(url, {
		method: post ? 'POST' : 'GET',
		...(post ? { body: new URLSearchParams(params) } : {}),
		headers,
	});
	storeCookies(res.headers);
	return res.json();
}

async function deleteScratch(title, token) {
	const linked = await api({
		action: 'wbgetentities', sites: 'wikibase', titles: title,
		props: 'sitelinks', format: 'json',
	});
	for (const eid of Object.keys(linked.entities || {})) {
		if (!eid.startsWith('Q')) continue;
		await api({ action: 'wbsetsitelink', id: eid, linksite: 'wikibase',
			linktitle: '', token,
			summary: 'E2E cleanup (page→item unlink)', format: 'json' }, true);
		await api({ action: 'delete', title: `Item:${eid}`, token,
			reason: 'math UX E2E cleanup (page→item)', format: 'json' }, true);
	}
	const del = await api({
		action: 'delete', title, token,
		reason: 'math UX E2E cleanup (run_math_ux_e2e.mjs)', format: 'json',
	}, true);
	if (del.error) {
		console.error(`[warn] cleanup of ${title} failed: ${JSON.stringify(del.error)}`);
	} else {
		console.log(`[ok] cleanup: ${title} deleted`);
	}
}

function watchPage(page) {
	page.on('pageerror', (err) => pageErrors.push(String(err)));
	page.on('console', (msg) => {
		if ((msg.type() === 'error' || msg.type() === 'warning') && !ignoredConsole(msg)) {
			consoleErrors.push(`[${msg.type()}] ${msg.text()}`);
		}
	});
}

function pageUrl(title) {
	return `${BASE_URL}/wiki/${encodeURIComponent(title.replace(/ /g, '_'))}`;
}

/**
 * Right-click the visual center of the first KaTeX formula. `locator.click()`
 * without `position` derives its point from the element's first content quad,
 * which is KaTeX's clipped 1x1 `.katex-mathml` box — the click then lands
 * outside the formula and the context menu never opens.
 */
async function rightClickFirstKatex(page) {
	const locator = page.locator('#mw-content-text .katex').first();
	const box = await locator.boundingBox();
	if (!box) {
		throw new Error('first KaTeX formula has no bounding box');
	}
	await locator.click({
		button: 'right',
		position: { x: box.width / 2, y: box.height / 2 }
	});
}

async function main() {
	const stamp = Date.now();
	const katexTitle = `Math UX KaTeX ${stamp}`;
	const mathjaxTitle = `Math UX MathJax ${stamp}`;
	let token = null;
	{
		const lt = await api({ action: 'query', meta: 'tokens', type: 'login', format: 'json' });
		const login = await api({
			action: 'login', lgname: USER, lgpassword: PASSWORD,
			lgtoken: lt.query.tokens.logintoken, format: 'json',
		}, true);
		if (login.login?.result !== 'Success') {
			console.error(`run_math_ux_e2e.mjs: API login failed: ${JSON.stringify(login)}`);
			process.exit(2);
		}
		const t = await api({ action: 'query', meta: 'tokens', format: 'json' });
		token = t.query.tokens.csrftoken;
	}
	for (const [title, text] of [[katexTitle, PAGE_KATEX], [mathjaxTitle, PAGE_MATHJAX]]) {
		const edit = await api({
			action: 'edit', title, text, token,
			summary: 'math UX E2E scratch (run_math_ux_e2e.mjs)', format: 'json',
		}, true);
		if (edit.edit?.result !== 'Success') {
			console.error(`run_math_ux_e2e.mjs: page creation failed: ${JSON.stringify(edit)}`);
			process.exit(2);
		}
	}

	const browser = await chromium.launch({
		headless: !HEADED,
		executablePath: CHROME_PATH,
		args: HOST_RESOLVER_RULES ? [`--host-resolver-rules=${HOST_RESOLVER_RULES}`] : [],
	});

	try {
		// --- Default KaTeX rendering + right-click menu + Appearance toggle ---
		const context = await browser.newContext();
		await context.grantPermissions([ 'clipboard-read', 'clipboard-write' ], { origin: BASE_URL });
		await context.addInitScript(() => {
			window.__wbClipboard = '';
			const nativeClipboard = navigator.clipboard;
			try {
				Object.defineProperty(navigator, 'clipboard', {
					configurable: true,
					value: {
						writeText: (text) => {
							window.__wbClipboard = String(text);
							if (nativeClipboard && typeof nativeClipboard.writeText === 'function') {
								try { return nativeClipboard.writeText(text); } catch (e) { /* ignore */ }
							}
							return Promise.resolve();
						}
					}
				});
			} catch (e) { /* keep native */ }
		});
		const page = await context.newPage();
		watchPage(page);
		await page.goto(pageUrl(katexTitle), { waitUntil: 'domcontentloaded', timeout: 60000 });
		await dismissCookieNotice(page);
		await page.waitForSelector('.katex', { timeout: 30000 });

		const katexCount = await page.locator('.katex').count();
		const mjxCount = await page.locator('mjx-container').count();
		if (katexCount < 6) {
			failures.push(`default KaTeX rendered ${katexCount} .katex elements, expected >= 6`);
		} else if (mjxCount !== 0) {
			failures.push(`default KaTeX page also has ${mjxCount} MathJax containers`);
		} else {
			console.log(`[ok] default renderer: KaTeX (${katexCount} formulas, no mjx-container)`);
		}
		const codeKatex = await page.locator('.mw-highlight .katex, pre .katex').count();
		if (codeKatex !== 0) {
			failures.push(`KaTeX typeset inside a code block (${codeKatex})`);
		} else {
			console.log('[ok] syntaxhighlight code block untouched (no KaTeX inside)');
		}
		const chem = await page.evaluate(() => {
			const els = [...document.querySelectorAll('.katex')];
			const el = els.find((e) => e.querySelector('annotation')?.textContent.includes('\\ce{H2O}'));
			return el ? { ok: true, text: el.textContent } : null;
		});
		if (!chem) {
			failures.push('mhchem \\ce{H2O} did not render with KaTeX');
		} else {
			console.log('[ok] mhchem \\ce{H2O} rendered with KaTeX');
		}
		const toc = await page.evaluate(() => {
			const root = document.querySelector('#vector-toc, .vector-toc, #toc, .toc');
			if (!root) return null;
			return {
				katex: root.querySelectorAll('.katex').length,
				rawDollar: (root.textContent || '').includes('$')
			};
		});
		if (!toc) {
			failures.push('table of contents root not found on the scratch page');
		} else if (toc.katex < 1 || toc.rawDollar) {
			failures.push(`table of contents did not render KaTeX (katex=${toc.katex}, rawDollar=${toc.rawDollar})`);
		} else {
			console.log(`[ok] table of contents renders KaTeX (${toc.katex} formulas, no raw $)`);
		}

		// Right-click menu: Copy TeX code + Show TeX code.
		await rightClickFirstKatex(page);
		await page.waitForSelector('.wb-mathmenu', { timeout: 10000 });
		const menuLabels = await page.evaluate(() => ({
			copy: mw.msg('libresciencetools-mathmenu-copy-tex'),
			show: mw.msg('libresciencetools-mathmenu-show-tex')
		}));
		await page.getByRole('menuitem', { name: menuLabels.copy }).click();
		const copiedTex = await page.evaluate(() => window.__wbClipboard || '');
		if (!copiedTex.includes('e^{i')) {
			failures.push(`right-click Copy TeX code copied unexpected text: ${JSON.stringify(copiedTex)}`);
		} else {
			console.log('[ok] KaTeX right-click Copy TeX code copies the TeX source');
		}
		await rightClickFirstKatex(page);
		await page.waitForSelector('.wb-mathmenu', { timeout: 10000 });
		await page.getByRole('menuitem', { name: menuLabels.show }).click();
		await page.waitForSelector('.wb-mathmodal .wb-mathmenu-tex', { timeout: 10000 });
		const shownTex = await page.locator('.wb-mathmodal .wb-mathmenu-tex').textContent();
		if (!shownTex.includes('e^{i')) {
			failures.push(`right-click Show TeX code showed unexpected text: ${JSON.stringify(shownTex)}`);
		} else {
			console.log('[ok] KaTeX right-click Show TeX code shows the TeX source');
		}
		await page.evaluate(() => {
			const close = document.querySelector('.wb-mathmenu-close');
			if (close) close.click();
		});

		// Appearance toggle: two radios, default katex, switch to MathJax.
		// Anonymous Vector 2022 starts with Appearance unpinned: open the
		// header dropdown so the Math renderer radio is visible.
		if (!(await page.locator('label[for="wb-math-renderer-mathjax"]').isVisible())) {
			await page.locator('#vector-appearance-dropdown-checkbox').click();
		}
		await page.waitForSelector('label[for="wb-math-renderer-mathjax"]', { timeout: 15000 });
		const toggleState = await page.evaluate(() => {
			const inputs = [...document.querySelectorAll('input[name="wb-math-renderer-group"]')];
			return {
				count: inputs.length,
				values: inputs.map((i) => i.value),
				checked: inputs.filter((i) => i.checked).map((i) => i.value)
			};
		});
		if (toggleState.count !== 2 || toggleState.values.join(',') !== 'katex,mathjax') {
			failures.push(`Appearance math renderer radios missing/wrong: ${JSON.stringify(toggleState)}`);
		} else if (toggleState.checked.join(',') !== 'katex') {
			failures.push(`Appearance math renderer default is not katex: ${JSON.stringify(toggleState)}`);
		} else {
			console.log('[ok] Appearance Math renderer has KaTeX (default) / MathJax radios');
		}
		const nav = page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 60000 });
		await page.locator('label[for="wb-math-renderer-mathjax"]').click();
		await nav;
		await page.waitForSelector('mjx-container', { timeout: 30000 });
		const switched = await page.evaluate(() => ({
			mjx: document.querySelectorAll('mjx-container').length,
			katex: document.querySelectorAll('.katex').length,
			cookie: mw.cookie.get('wb-math-renderer')
		}));
		if (switched.mjx < 4 || switched.katex !== 0) {
			failures.push(`switching to MathJax in Appearance did not re-render with MathJax: ${JSON.stringify(switched)}`);
		} else if (switched.cookie !== 'mathjax') {
			failures.push(`MathJax preference cookie was not stored after consent: ${JSON.stringify(switched)}`);
		} else {
			console.log('[ok] Appearance Math renderer switch reloads into MathJax and persists');
		}
		await context.close();

		// --- Labelled page falls back to MathJax even with KaTeX preference ---
		const context2 = await browser.newContext();
		const page2 = await context2.newPage();
		watchPage(page2);
		await page2.goto(pageUrl(mathjaxTitle), { waitUntil: 'domcontentloaded', timeout: 60000 });
		await dismissCookieNotice(page2);
		await page2.goto(`${pageUrl(mathjaxTitle)}?wbmath=katex`,
			{ waitUntil: 'domcontentloaded', timeout: 60000 });
		await page2.waitForSelector('mjx-container', { timeout: 30000 });
		const fallback = await page2.evaluate(() => ({
			mjx: document.querySelectorAll('mjx-container').length,
			katex: document.querySelectorAll('.katex').length
		}));
		if (fallback.mjx < 4 || fallback.katex !== 0) {
			failures.push(`\\label page did not fall back to MathJax under KaTeX preference: ${JSON.stringify(fallback)}`);
		} else {
			console.log(`[ok] \\label page falls back to MathJax (${fallback.mjx} containers, no KaTeX)`);
		}

		const mathjaxVersion = await page2.evaluate(() => window.MathJax && window.MathJax.version);
		if (!/^4\./.test(String(mathjaxVersion))) {
			failures.push(`expected MathJax 4.x, got ${mathjaxVersion}`);
		} else {
			console.log(`[ok] MathJax ${mathjaxVersion} loaded`);
		}
		const overline = await page2.evaluate(() => {
			for (const c of document.querySelectorAll('mjx-container')) {
				if (!c.textContent.replace(/\s+/g, '').includes('v,u')) continue;
				const spacer = c.querySelector('mjx-spacer');
				if (spacer) {
					return { text: spacer.textContent, width: spacer.getBoundingClientRect().width };
				}
			}
			return null;
		});
		if (!overline || !overline.text.includes('\u2015') || !(overline.width > 0)) {
			failures.push(`overline did not render through the v4 extender mechanism: ${JSON.stringify(overline)}`);
		} else {
			console.log('[ok] \\overline rendered with the v4 extender mechanism');
		}
		const a11y = await page2.evaluate(() => ({
			amml: document.querySelectorAll('mjx-assistive-mml').length,
			semantic: document.querySelectorAll('[data-semantic-speech]').length,
		}));
		if (a11y.amml < 2) {
			failures.push(`expected >= 2 mjx-assistive-mml elements, found ${a11y.amml}`);
		} else if (a11y.semantic !== 0) {
			failures.push(`semantic/speech attributes are enabled (${a11y.semantic})`);
		} else {
			console.log(`[ok] assistive MathML present (${a11y.amml}), no semantic/speech attributes`);
		}
		const multilineRows = await page2.evaluate(() => {
			for (const c of document.querySelectorAll('mjx-container')) {
				const t = c.textContent.replace(/\s+/g, '');
				if (t.includes('a=b') && t.includes('c=d')) {
					return c.querySelectorAll('mjx-mtr').length;
				}
			}
			return -1;
		});
		if (multilineRows < 2) {
			failures.push(`multiline display math rendered ${multilineRows} row(s), expected >= 2`);
		} else {
			console.log(`[ok] multiline display math rendered ${multilineRows} rows`);
		}
		const tagged = await page2.evaluate(() => {
			for (const c of document.querySelectorAll('mjx-container')) {
				const t = c.textContent.replace(/\s+/g, '');
				if (t.includes('p=q') && t.includes('r=s')) {
					return {
						rows: c.querySelectorAll('mjx-mtr').length,
						tag: t.includes('(2)'),
						error: /not allowed in .* environment|Erroneous nesting/i.test(c.textContent),
					};
				}
			}
			return null;
		});
		if (!tagged || tagged.error || tagged.rows < 2 || !tagged.tag) {
			failures.push(`tagged multiline display math failed: ${JSON.stringify(tagged)}`);
		} else {
			console.log('[ok] tagged multiline display math rendered with tag (2)');
		}
		const labelled = await page2.evaluate(() => {
			const containers = [...document.querySelectorAll('mjx-container')];
			const normalise = (text) => text.replace(/[^A-Za-z0-9=]/g, '');
			const eq = containers.find((c) => normalise(c.textContent).includes('E=mc2'));
			const tagMatch = eq ? eq.textContent.match(/\((\d+)\)/) : null;
			const eqTag = tagMatch ? tagMatch[0] : null;
			// The \eqref result is an inline container holding only the tag
			// number (its number depends on how many AMS environments were
			// numbered before it).
			const tagNumber = eqTag ? eqTag.replace(/\D/g, '') : '';
			const ref = tagNumber
				? containers.find((c) => c !== eq
					&& /^\d+$/.test(normalise(c.textContent))
					&& normalise(c.textContent).includes(tagNumber))
				: null;
			return {
				equation: !!eq,
				tag: eqTag,
				tagId: !!document.querySelector('mjx-mtd[id^="mjx-eqn"]'),
				refResolved: !!ref,
				question: document.body.innerText.includes('??'),
				texts: containers.map((c) => c.textContent.replace(/\s+/g, '')),
			};
		});
		if (!labelled.equation || !labelled.tag || !labelled.tagId
			|| !labelled.refResolved || labelled.question) {
			failures.push(`\\label + \\eqref failed on the MathJax page: ${JSON.stringify(labelled)}`);
		} else {
			console.log(`[ok] \\label + \\eqref resolved to the ${labelled.tag} equation tag`);
		}
		const codeMath = await page2.locator('.mw-highlight mjx-container, pre mjx-container').count();
		if (codeMath !== 0) {
			failures.push(`MathJax typeset inside a code block (${codeMath})`);
		} else {
			console.log('[ok] syntaxhighlight code block untouched (no MathJax inside)');
		}
		await context2.close();
	} finally {
		await browser.close();
		if (!KEEP) {
			await deleteScratch(katexTitle, token);
			await deleteScratch(mathjaxTitle, token);
		} else {
			console.log(`[keep] leaving ${katexTitle} and ${mathjaxTitle} on the instance`);
		}
	}

	if (pageErrors.length) failures.push(`page errors: ${pageErrors.join(' | ')}`);
	if (consoleErrors.length) failures.push(`console errors: ${consoleErrors.join(' | ')}`);

	if (failures.length) {
		console.error(`math UX E2E FAILED:\n - ${failures.join('\n - ')}`);
		process.exit(1);
	}
	console.log('math UX E2E: all checks passed');
}

main().catch((err) => {
	console.error('math UX E2E FAILED:', err);
	process.exit(1);
});
