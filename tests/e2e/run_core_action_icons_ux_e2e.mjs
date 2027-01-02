#!/usr/bin/env node
/**
 * Browser UX E2E for the core page-action / tools icons on Vector 2022
 * (LibreScienceTools resources/pageactions.{css,js}):
 *
 *   - the mapped core links (Edit, View history, Move, Delete, Protect,
 *     What links here, Related changes, Printable version, Page information
 *     — and the More-menu mirrors) become icon-only controls: the label span
 *     is visually hidden (kept for the accessible name) and the `::before`
 *     mask matches the mapped Codex icon variable from icons.css;
 *   - every mapped link carries a hover tooltip (`title`) — the More-menu
 *     mirrors get theirs from the label text in pageactions.js;
 *   - unmapped core tabs (Read, Copy URL) keep their text labels;
 *   - the core Watch star is left untouched (no `::before` mask from us);
 *   - the dormant `#t-cite` / `#ca-viewsource` / `#ca-unprotect` selectors
 *     ship in the scoped pageactions stylesheet while `#ca-watch` is absent.
 *
 * Self-cleaning: the scratch page is deleted on the way out.
 *
 * Usage (from a directory with `playwright` installed):
 *
 *     node run_core_action_icons_ux_e2e.mjs --base-url https://librescience.org \
 *         --api-url https://librescience.org/api.php \
 *         --user SeedBot --password-file seed/.seedbot.pass [--headed] [--keep]
 *
 * CI passes --host-resolver-rules "MAP wikibase 127.0.0.1:8082" because the
 * dev stack's $wgServer is the internal container hostname.
 *
 * Exit code 0 = all checks passed.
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
	console.error('run_core_action_icons_ux_e2e.mjs: --user and --password-file are required');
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
		|| text.includes('No version information available for component')
		|| text.includes('jquery.ui')
		|| text.includes('Unknown operation');
}

async function apiQuery(page, params) {
	return page.evaluate(async ({ apiUrl, params }) => {
		const response = await fetch(`${apiUrl}?${new URLSearchParams(params)}`, {
			credentials: 'same-origin',
		});
		return response.json();
	}, { apiUrl: API_URL, params });
}

async function csrfToken(page) {
	const data = await apiQuery(page, {
		action: 'query', meta: 'tokens', type: 'csrf', format: 'json', formatversion: '2',
	});
	return data.query.tokens.csrftoken;
}

async function createPage(page, token, title, text) {
	return page.evaluate(async ({ apiUrl, token, title, text }) => {
		const response = await fetch(apiUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: new URLSearchParams({
				action: 'edit', title, text, token, format: 'json', formatversion: '2',
				summary: 'Core action icons UX E2E scratch (run_core_action_icons_ux_e2e.mjs)',
			}),
		});
		return response.json();
	}, { apiUrl: API_URL, token, title, text });
}

async function deletePage(page, token, title) {
	return page.evaluate(async ({ apiUrl, token, title }) => {
		const response = await fetch(apiUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: new URLSearchParams({
				action: 'delete', title, token, format: 'json', formatversion: '2',
				reason: 'Core action icons UX E2E cleanup (run_core_action_icons_ux_e2e.mjs)',
			}),
		});
		return response.json();
	}, { apiUrl: API_URL, token, title });
}

/** The icon class each visible core link id must use (mirrors the ADR). */
const EXPECTED_ICONS = {
	'#ca-edit': 'edit',
	'#ca-more-edit': 'edit',
	'#ca-history': 'history',
	'#ca-more-history': 'history',
	'#ca-move': 'move',
	'#ca-delete': 'trash',
	'#ca-protect': 'lock',
	'#t-whatlinkshere': 'link',
	'#t-recentchangeslinked': 'recentchanges',
	'#t-print': 'printer',
	'#t-info': 'info'
};

/** Right-click the first KaTeX formula and report whether the menu opened. */
async function checkMathMenu(page) {
	const state = await page.evaluate(() => {
		const katex = document.querySelector('#mw-content-text .katex');
		const rect = katex ? katex.getBoundingClientRect() : null;
		window.__ctxEvents = [];
		document.addEventListener('contextmenu', (e) => {
			const t = e.target;
			const q = katex ? katex.getBoundingClientRect() : null;
			window.__ctxEvents.push({
				clientX: e.clientX,
				clientY: e.clientY,
				katexRect: q ? { x: q.x, y: q.y, w: q.width, h: q.height } : null,
				at: document.elementsFromPoint(e.clientX, e.clientY)
					.slice(0, 3)
					.map((n) => `${n.tagName}.${typeof n.className === 'string' ? n.className : ''}`),
				tag: t && (t.tagName || t.nodeName),
				cls: t && typeof t.className === 'string' ? t.className : '',
				closest: !!(t && t.closest && t.closest('.katex')),
				inContent: !!(t && t.closest && t.closest('#mw-content-text'))
			});
		}, true);
		const katexStyle = katex ? getComputedStyle(katex) : null;
		const mathml = katex ? katex.querySelector('.katex-mathml') : null;
		const mathmlStyle = mathml ? getComputedStyle(mathml) : null;
		const allRules = [];
		for (const sheet of Array.from(document.styleSheets)) {
			try {
				allRules.push(Array.from(sheet.cssRules).map((r) => r.cssText).join('\n'));
			} catch (e) { /* cross-origin */ }
		}
		const cssText = allRules.join('\n');
		return {
			katex: !!katex,
			annotation: !!(katex && katex.querySelector('annotation')),
			rect: rect ? { x: rect.x, y: rect.y, w: rect.width, h: rect.height } : null,
			clientRects: katex ? Array.from(katex.getClientRects()).map((r) => ({ x: r.x, y: r.y, w: r.width, h: r.height })) : [],
			katexFont: katexStyle ? katexStyle.fontFamily : null,
			mathmlPosition: mathmlStyle ? mathmlStyle.position : null,
			hasKatexCss: cssText.includes('.katex-mathml'),
			hasMathmenuCss: cssText.includes('.wb-mathmenu'),
			menu: mw.loader.getState('ext.libreScienceTools.mathmenu'),
			synthetic: (() => {
				if (!katex) return false;
				document.querySelectorAll('.wb-mathmenu').forEach((n) => n.remove());
				katex.dispatchEvent(new MouseEvent('contextmenu', {
					bubbles: true, cancelable: true, clientX: 10, clientY: 10
				}));
				const opened = !!document.querySelector('.wb-mathmenu');
				document.querySelectorAll('.wb-mathmenu').forEach((n) => n.remove());
				return opened;
			})()
		};
	});
	if (!state.katex) {
		return { ok: false, reason: 'no .katex element', state };
	}
	await page.locator('#mw-content-text .katex').first().click({ button: 'right' });
	try {
		await page.waitForSelector('.wb-mathmenu', { timeout: 4000 });
		return { ok: true, state };
	} catch (e) {
		const after = await page.evaluate(() => {
			const k = document.querySelector('#mw-content-text .katex');
			const r = k ? k.getBoundingClientRect() : null;
			const hit = r ? document.elementFromPoint(r.x + r.width / 2, r.y + r.height / 2) : null;
			return {
				menuCount: document.querySelectorAll('.wb-mathmenu').length,
				hit: hit ? (hit.className || hit.tagName) : null,
				hitInKatex: !!(hit && hit.closest && hit.closest('.katex')),
				events: window.__ctxEvents,
				rootClass: document.documentElement.className
			};
		});
		return { ok: false, reason: String(e), state, after };
	}
}

async function main() {
	const stamp = Date.now();
	const title = `Core Action Icons UX ${stamp}`;
	let token = null;

	const browser = await chromium.launch({
		headless: !HEADED,
		executablePath: CHROME_PATH,
		args: HOST_RESOLVER_RULES ? [`--host-resolver-rules=${HOST_RESOLVER_RULES}`] : []
	});
	const context = await browser.newContext();
	const page = await context.newPage();
	page.setDefaultTimeout(60000);
	page.on('pageerror', (err) => pageErrors.push(String(err)));
	page.on('console', (msg) => {
		if ((msg.type() === 'error' || msg.type() === 'warning') && !ignoredConsole(msg)) {
			consoleErrors.push(`[${msg.type()}] ${msg.text()}`);
		}
	});

	try {
		// --- login (Move/Delete/Protect need an administrator session) ---
		await page.goto(`${BASE_URL}/wiki/Special:UserLogin`, { waitUntil: 'domcontentloaded' });
		await dismissCookieNotice(page);
		await page.fill('#wpName1', USER);
		await page.fill('#wpPassword1', PASSWORD);
		await Promise.all([
			page.waitForLoadState('domcontentloaded'),
			page.click('#wpLoginAttempt')
		]);
		token = await csrfToken(page);
		if (!token) {
			throw new Error('could not obtain a CSRF token after login');
		}

		const edit = await createPage(
			page, token, title, 'Core action icons UX scratch. Inline: $e^{i\\pi}+1=0$'
		);
		if (edit.edit?.result !== 'Success') {
			throw new Error(`could not create ${title}: ${JSON.stringify(edit)}`);
		}

		await page.goto(
			`${BASE_URL}/wiki/${encodeURIComponent(title.replace(/ /g, '_'))}`,
			{ waitUntil: 'domcontentloaded' }
		);
		await page.waitForSelector('#ca-history', { timeout: 15000 });
		await page.waitForFunction(
			() => document.documentElement.classList.contains('wb-core-action-icons'),
			null,
			{ timeout: 15000 }
		);

		const report = await page.evaluate((expected) => {
			const dataUri = (value) => {
				const match = String(value || '').match(/data:image\/svg\+xml,[^"')]+/);
				return match ? match[0] : '';
			};
			const results = { mapped: [], problems: [], unmapped: [], watch: null, css: null };
			for (const [id, icon] of Object.entries(expected)) {
				const item = document.querySelector(id);
				if (!item) {
					results.problems.push(`${id} is absent from the toolbar`);
					continue;
				}
				const link = item.querySelector('a');
				const span = link ? link.querySelector('span') : null;
				if (!link || !span) {
					results.problems.push(`${id} has no anchor/label span`);
					continue;
				}
				const before = getComputedStyle(link, '::before');
				const pseudoMask = before.maskImage || before.webkitMaskImage || 'none';
				const expectedMask = getComputedStyle(document.documentElement)
					.getPropertyValue(`--wb-icon-${icon}`);
				const spanStyle = getComputedStyle(span);
				const rect = span.getBoundingClientRect();
				results.mapped.push({
					id,
					icon,
					pseudo: before.content,
					pseudoMask: dataUri(pseudoMask),
					expectedMask: dataUri(expectedMask),
					spanHidden: spanStyle.position === 'absolute'
						&& spanStyle.width === '1px'
						&& spanStyle.height === '1px'
						&& rect.width <= 1.5 && rect.height <= 1.5,
					label: (span.textContent || '').trim(),
					title: link.getAttribute('title') || ''
				});
			}
			for (const id of ['#ca-view', '#ca-copyurl']) {
				const item = document.querySelector(id);
				if (!item) continue;
				const link = item.querySelector('a');
				const span = link ? link.querySelector('span') : null;
				const before = link ? getComputedStyle(link, '::before') : null;
				const spanStyle = span ? getComputedStyle(span) : null;
				const rect = span ? span.getBoundingClientRect() : { width: 0, height: 0 };
				results.unmapped.push({
					id,
					wideLabel: !!spanStyle && spanStyle.position !== 'absolute' && rect.width > 10,
					pseudoMask: before
						? dataUri(before.maskImage || before.webkitMaskImage || 'none')
						: ''
				});
			}
			const watch = document.querySelector('#ca-watch, #ca-unwatch');
			if (watch) {
				const link = watch.querySelector('a');
				const before = link ? getComputedStyle(link, '::before') : null;
				results.watch = {
					id: watch.id,
					content: before ? before.content : '',
					mask: before ? dataUri(before.maskImage || before.webkitMaskImage || 'none') : ''
				};
			}
			const pageActionsCss = [];
			for (const sheet of Array.from(document.styleSheets)) {
				let rules = '';
				try {
					rules = Array.from(sheet.cssRules).map((rule) => rule.cssText).join('\n');
				} catch (e) {
					rules = '';
				}
				if (rules.includes('wb-core-action-icons')) {
					pageActionsCss.push(rules);
				}
			}
			results.css = pageActionsCss.join('\n');
			return results;
		}, EXPECTED_ICONS);

		for (const problem of report.problems) {
			failures.push(problem);
		}
		for (const row of report.mapped) {
			if (row.pseudo !== '""' || !row.pseudoMask || !row.expectedMask) {
				failures.push(`${row.id}: the icon mask pseudo-element is missing (content=${row.pseudo})`);
			} else if (row.pseudoMask !== row.expectedMask) {
				failures.push(`${row.id}: mask does not match --wb-icon-${row.icon}`);
			} else {
				console.log(`[ok] ${row.id} uses the ${row.icon} icon mask`);
			}
			if (!row.spanHidden) {
				failures.push(`${row.id}: the text label is still visible`);
			} else {
				console.log(`[ok] ${row.id} is icon-only with a visually hidden label`);
			}
			if (!row.label) {
				failures.push(`${row.id}: label span is empty (accessible name lost)`);
			}
			if (!row.title) {
				failures.push(`${row.id}: missing hover tooltip (title)`);
			}
		}
		const moreHistory = report.mapped.find((row) => row.id === '#ca-more-history');
		if (moreHistory && moreHistory.title !== moreHistory.label) {
			failures.push(
				`#ca-more-history tooltip is ${JSON.stringify(moreHistory.title)}, expected the label ${JSON.stringify(moreHistory.label)}`
			);
		} else if (moreHistory) {
			console.log('[ok] the More-menu mirror gets its tooltip from the label text');
		}
		for (const row of report.unmapped) {
			if (!row.wideLabel || row.pseudoMask) {
				failures.push(`${row.id}: an unmapped tab was altered (wideLabel=${row.wideLabel}, mask=${!!row.pseudoMask})`);
			} else {
				console.log(`[ok] unmapped ${row.id} keeps its text label`);
			}
		}
		if (!report.watch) {
			failures.push('the core Watch link is absent on a logged-in page');
		} else if (report.watch.content !== 'none' || report.watch.mask) {
			failures.push(`core ${report.watch.id} was given a pseudo-element icon (content=${report.watch.content})`);
		} else {
			console.log(`[ok] core ${report.watch.id} keeps its Vector star (untouched)`);
		}
		if (!report.css) {
			failures.push('the pageactions stylesheet rules were not found in the document');
		} else {
			for (const selector of ['#ca-viewsource', '#ca-unprotect', '#t-cite']) {
				if (!report.css.includes(selector)) {
					failures.push(`the scoped pageactions stylesheet is missing ${selector}`);
				}
			}
			for (const selector of ['#ca-watch', '#ca-unwatch']) {
				if (report.css.includes(selector)) {
					failures.push(`the pageactions stylesheet must not target ${selector}`);
				}
			}
			console.log('[ok] the scoped stylesheet ships the dormant/alternate selectors and excludes Watch');
		}

		// Math right-click menu regression guard: the page-actions module must
		// not disturb the KaTeX context menu on the same page (or in an
		// anonymous context, where the tab set differs).
		await page.waitForSelector('#mw-content-text .katex', { timeout: 15000 });
		const mathMenuOk = await checkMathMenu(page);
		if (!mathMenuOk.ok) {
			failures.push(`logged-in KaTeX right-click menu failed: ${JSON.stringify(mathMenuOk)}`);
		} else {
			console.log('[ok] KaTeX right-click menu still opens (logged-in)');
		}
		const anonContext = await browser.newContext();
		const anonPage = await anonContext.newPage();
		anonPage.setDefaultTimeout(60000);
		anonPage.on('pageerror', (err) => pageErrors.push(`anon: ${String(err)}`));
		await anonPage.goto(
			`${BASE_URL}/wiki/${encodeURIComponent(title.replace(/ /g, '_'))}`,
			{ waitUntil: 'domcontentloaded' }
		);
		await dismissCookieNotice(anonPage);
		await anonPage.waitForSelector('#mw-content-text .katex', { timeout: 15000 });
		const anonMathMenuOk = await checkMathMenu(anonPage);
		if (!anonMathMenuOk.ok) {
			failures.push(`anonymous KaTeX right-click menu failed: ${JSON.stringify(anonMathMenuOk)}`);
		} else {
			console.log('[ok] KaTeX right-click menu still opens (anonymous)');
		}
		await anonContext.close();
	} finally {
		try {
			if (!KEEP && token) {
				const del = await deletePage(page, token, title);
				if (del.error) {
					console.error(`[warn] cleanup of ${title} failed: ${JSON.stringify(del.error)}`);
				} else {
					console.log(`[ok] cleanup: ${title} deleted`);
				}
			} else if (KEEP) {
				console.log(`[keep] leaving ${title} on the instance`);
			}
		} catch (e) {
			console.error(`[warn] cleanup of ${title} threw: ${e}`);
		}
		await context.close();
		await browser.close();
	}

	if (pageErrors.length) failures.push(`page errors: ${pageErrors.join(' | ')}`);
	if (consoleErrors.length) failures.push(`console errors: ${consoleErrors.join(' | ')}`);
	if (failures.length) {
		console.error(`Core action icons UX E2E FAILED:\n - ${failures.join('\n - ')}`);
		process.exit(1);
	}
	console.log('Core action icons UX E2E: all checks passed');
}

main().catch((err) => {
	console.error('Core action icons UX E2E FAILED:', err);
	process.exit(1);
});
