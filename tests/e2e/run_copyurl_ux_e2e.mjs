#!/usr/bin/env node
/**
 * Browser UX E2E for the page-level "Copy URL" view action.
 *
 * The action sits immediately to the LEFT of "View history" in the default
 * Views toolbar on every page whose toolbar has a history action; a plain
 * click copies the page's canonical URL (the link's own href) to the
 * clipboard. This suite checks a scratch content page and a scratch Item:
 * page (both self-cleaning).
 *
 * Usage:
 *     node run_copyurl_ux_e2e.mjs --base-url https://librescience.org \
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
	console.error('run_copyurl_ux_e2e.mjs: --user and --password-file are required');
	process.exit(2);
}
const PASSWORD = readFileSync(PASSWORD_FILE, 'utf8').trim();
const UA = 'ronzz-wikibase-copyurl-ux-e2e/1.0';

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
		|| text.includes('No version information available for component');
}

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
	const headers = { 'User-Agent': UA };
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
			linktitle: '', token, summary: 'E2E cleanup (page→item unlink)', format: 'json' }, true);
		await api({ action: 'delete', title: `Item:${eid}`, token,
			reason: 'Copy URL UX E2E cleanup (page→item)', format: 'json' }, true);
	}
	const del = await api({
		action: 'delete', title, token,
		reason: 'Copy URL UX E2E cleanup (run_copyurl_ux_e2e.mjs)', format: 'json',
	}, true);
	if (del.error) {
		console.error(`[warn] cleanup of ${title} failed: ${JSON.stringify(del.error)}`);
	} else {
		console.log(`[ok] cleanup: ${title} deleted`);
	}
}

/** Whether a URL targets the given page title (either article path shape). */
function urlTargetsTitle(url, title) {
	try {
		const parsed = new URL(url);
		const expected = title.replace(/ /g, '_');
		const pathTitle = decodeURIComponent(parsed.pathname).replace(/^\/wiki\//, '');
		return parsed.origin === BASE_URL
			&& (pathTitle === expected || parsed.searchParams.get('title') === expected)
			&& !parsed.searchParams.has('action');
	} catch (e) {
		return false;
	}
}

async function checkPage(page, url, title) {
	await page.goto(url, { waitUntil: 'domcontentloaded', timeout: 60000 });
	await dismissCookieNotice(page);
	await page.waitForSelector('#ca-copyurl', { timeout: 15000 });
	const layout = await page.evaluate(() => {
		const copy = document.querySelector('#ca-copyurl');
		const history = document.querySelector('#ca-history');
		const edit = document.querySelector('#ca-edit, #ca-viewsource');
		const link = copy ? copy.querySelector('a') : null;
		return {
			exists: !!copy,
			nextIsHistory: !!(copy && history && copy.nextElementSibling === history),
			editExists: !!edit,
			afterEdit: !!(edit && copy
				&& (edit.compareDocumentPosition(copy) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0),
			href: link ? link.getAttribute('href') : ''
		};
	});
	if (!layout.exists) {
		failures.push(`${title}: Copy URL view action is absent`);
	} else if (!layout.nextIsHistory) {
		failures.push(`${title}: Copy URL is not immediately to the left of View history`);
	} else if (layout.editExists && !layout.afterEdit) {
		failures.push(`${title}: Copy URL is not after Edit/View source`);
	} else {
		console.log(`[ok] ${title}: Copy URL sits immediately left of View history`);
	}
	if (!urlTargetsTitle(layout.href, title)) {
		failures.push(`${title}: Copy URL href is ${JSON.stringify(layout.href)}, expected the page URL`);
	}
	await page.evaluate(() => { window.__wbClipboard = ''; });
	await page.click('#ca-copyurl a');
	await page.waitForFunction(
		() => (window.__wbClipboard || '').length > 0,
		null,
		{ timeout: 15000 }
	);
	const copied = await page.evaluate(() => window.__wbClipboard || '');
	if (copied !== layout.href) {
		failures.push(`${title}: Copy URL copied ${JSON.stringify(copied)}, expected ${JSON.stringify(layout.href)}`);
	} else {
		console.log(`[ok] ${title}: Copy URL copies the canonical page URL`);
	}
}

async function main() {
	const stamp = Date.now();
	const title = `Copy URL UX ${stamp}`;
	const itemLabel = `Copy URL UX Item ${stamp}`;
	let itemId = null;
	let token = null;
	{
		const lt = await api({ action: 'query', meta: 'tokens', type: 'login', format: 'json' });
		const login = await api({
			action: 'login', lgname: USER, lgpassword: PASSWORD,
			lgtoken: lt.query.tokens.logintoken, format: 'json',
		}, true);
		if (login.login?.result !== 'Success') {
			console.error(`run_copyurl_ux_e2e.mjs: API login failed: ${JSON.stringify(login)}`);
			process.exit(2);
		}
		const t = await api({ action: 'query', meta: 'tokens', format: 'json' });
		token = t.query.tokens.csrftoken;
	}
	const edit = await api({
		action: 'edit', title, text: 'Copy URL UX scratch.', token,
		summary: 'Copy URL UX E2E scratch (run_copyurl_ux_e2e.mjs)', format: 'json',
	}, true);
	if (edit.edit?.result !== 'Success') {
		console.error(`run_copyurl_ux_e2e.mjs: page creation failed: ${JSON.stringify(edit)}`);
		process.exit(2);
	}
	const createdItem = await api({
		action: 'wbeditentity', new: 'item',
		data: JSON.stringify({ labels: { en: { language: 'en', value: itemLabel } } }),
		token, summary: 'Copy URL UX E2E scratch item', format: 'json',
	}, true);
	itemId = createdItem.entity?.id || null;
	if (!itemId) {
		console.error(`run_copyurl_ux_e2e.mjs: item creation failed: ${JSON.stringify(createdItem)}`);
		process.exit(2);
	}

	const browser = await chromium.launch({
		headless: !HEADED,
		executablePath: CHROME_PATH,
		args: HOST_RESOLVER_RULES ? [`--host-resolver-rules=${HOST_RESOLVER_RULES}`] : [],
	});
	try {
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
		page.on('pageerror', (err) => pageErrors.push(String(err)));
		page.on('console', (msg) => {
			if ((msg.type() === 'error' || msg.type() === 'warning') && !ignoredConsole(msg)) {
				consoleErrors.push(`[${msg.type()}] ${msg.text()}`);
			}
		});

		await checkPage(
			page,
			`${BASE_URL}/wiki/${encodeURIComponent(title.replace(/ /g, '_'))}`,
			title
		);
		await checkPage(
			page,
			`${BASE_URL}/wiki/Item:${itemId}`,
			`Item:${itemId}`
		);

		await context.close();
	} finally {
		await browser.close();
		if (!KEEP) {
			const del = await api({
				action: 'delete', title: `Item:${itemId}`, token,
				reason: 'Copy URL UX E2E cleanup (item)', format: 'json',
			}, true);
			if (del.error) {
				console.error(`[warn] cleanup of Item:${itemId} failed: ${JSON.stringify(del.error)}`);
			}
			await deleteScratch(title, token);
		} else {
			console.log(`[keep] leaving ${title} and Item:${itemId} on the instance`);
		}
	}

	if (pageErrors.length) failures.push(`page errors: ${pageErrors.join(' | ')}`);
	if (consoleErrors.length) failures.push(`console errors: ${consoleErrors.join(' | ')}`);
	if (failures.length) {
		console.error(`Copy URL UX E2E FAILED:\n - ${failures.join('\n - ')}`);
		process.exit(1);
	}
	console.log('Copy URL UX E2E: all checks passed');
}

main().catch((err) => {
	console.error('Copy URL UX E2E FAILED:', err);
	process.exit(1);
});
