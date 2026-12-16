#!/usr/bin/env node
/**
 * Browser UX E2E for the "Copy LLM context" toolbar button.
 *
 * Creates a scratch content page, opens it in Chromium, dismisses the cookie
 * consent dialog, clicks `#ca-wb-llmcontext` and asserts the clipboard is
 * exactly `Reference: <page URL>?action=raw&templates=expand`; then fetches
 * that URL and verifies it returns the page's raw expanded wikitext.
 *
 * Usage:
 *     node run_llm_context_ux_e2e.mjs --base-url https://wikibase.ronzz.org \
 *         --api-url https://wikibase.ronzz.org/api.php \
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

const BASE_URL = arg('--base-url', 'https://wikibase.ronzz.org');
const API_URL = arg('--api-url', BASE_URL + '/api.php');
const USER = arg('--user');
const PASSWORD_FILE = arg('--password-file');
const HEADED = process.argv.includes('--headed');
const KEEP = process.argv.includes('--keep');
const CHROME_PATH = process.env.CHROME_PATH || undefined;
const HOST_RESOLVER_RULES = arg('--host-resolver-rules', process.env.HOST_RESOLVER_RULES || '');

if (!USER || !PASSWORD_FILE) {
	console.error('run_llm_context_ux_e2e.mjs: --user and --password-file are required');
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
		|| text.includes('jquery.ui');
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
	const headers = { 'User-Agent': 'ronzz-wikibase-llm-context-ux-e2e/1.0' };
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
			reason: 'LLM context UX E2E cleanup (page→item)', format: 'json' }, true);
	}
	const del = await api({
		action: 'delete', title, token,
		reason: 'LLM context UX E2E cleanup (run_llm_context_ux_e2e.mjs)', format: 'json',
	}, true);
	if (del.error) {
		console.error(`[warn] cleanup of ${title} failed: ${JSON.stringify(del.error)}`);
	} else {
		console.log(`[ok] cleanup: ${title} deleted`);
	}
}

async function main() {
	const stamp = Date.now();
	const title = `LLM Context UX ${stamp}`;
	const marker = `LLMCTXUX${stamp}`;
	let token = null;
	{
		const lt = await api({ action: 'query', meta: 'tokens', type: 'login', format: 'json' });
		const login = await api({
			action: 'login', lgname: USER, lgpassword: PASSWORD,
			lgtoken: lt.query.tokens.logintoken, format: 'json',
		}, true);
		if (login.login?.result !== 'Success') {
			console.error(`run_llm_context_ux_e2e.mjs: API login failed: ${JSON.stringify(login)}`);
			process.exit(2);
		}
		const t = await api({ action: 'query', meta: 'tokens', format: 'json' });
		token = t.query.tokens.csrftoken;
	}
	const edit = await api({
		action: 'edit', title, text: `LLM context UX marker ${marker}.`, token,
		summary: 'LLM context UX E2E scratch (run_llm_context_ux_e2e.mjs)', format: 'json',
	}, true);
	if (edit.edit?.result !== 'Success') {
		console.error(`run_llm_context_ux_e2e.mjs: page creation failed: ${JSON.stringify(edit)}`);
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
		await page.goto(
			`${BASE_URL}/wiki/${encodeURIComponent(title.replace(/ /g, '_'))}`,
			{ waitUntil: 'domcontentloaded', timeout: 60000 }
		);
		await dismissCookieNotice(page);
		await page.waitForSelector('#ca-wb-llmcontext', { timeout: 15000 });
		const inToolbar = await page.locator('.wb-content-page-toolbar #ca-wb-llmcontext').count();
		if (!inToolbar) {
			failures.push('Copy LLM context button is not in the inline content-page toolbar');
		}
		await page.click('#ca-wb-llmcontext');
		const copied = await page.evaluate(() => window.__wbClipboard || '');
		// The canonical URL shape depends on the instance's $wgArticlePath
		// (/wiki/Title in production, /w/index.php?title=Title in the CI
		// stack); both must point at the page's ?action=raw&templates=expand.
		const prefix = 'Reference: ';
		let urlOk = false;
		if (copied.startsWith(prefix)) {
			try {
				const parsed = new URL(copied.slice(prefix.length));
				const expectedTitle = title.replace(/ /g, '_');
				const titleMatches = decodeURIComponent(parsed.pathname) === `/wiki/${expectedTitle}`
					|| parsed.searchParams.get('title') === expectedTitle;
				urlOk = parsed.origin === BASE_URL && titleMatches
					&& parsed.searchParams.get('action') === 'raw'
					&& parsed.searchParams.get('templates') === 'expand';
			} catch (e) {
				urlOk = false;
			}
		}
		if (!urlOk) {
			failures.push(`clipboard mismatch: got ${JSON.stringify(copied)}, expected "Reference: <page URL>?action=raw&templates=expand"`);
		} else {
			console.log('[ok] Copy LLM context copies the exact Reference line');
		}
		// Fetch the URL through the API origin (CI maps the browser host only).
		const apiOrigin = new URL(API_URL).origin;
		const fetchUrl = `${apiOrigin}/wiki/${encodeURIComponent(title.replace(/ /g, '_'))}?action=raw&templates=expand`;
		const res = await fetch(fetchUrl, { headers: { 'User-Agent': 'ronzz-wikibase-llm-context-ux-e2e/1.0' } });
		const body = await res.text();
		if (!res.ok || !body.includes(marker)) {
			failures.push(`LLM context URL did not return the page wikitext (HTTP ${res.status})`);
		} else {
			console.log('[ok] LLM context URL returns the page\'s expanded wikitext');
		}
		await context.close();
	} finally {
		await browser.close();
		if (!KEEP) {
			await deleteScratch(title, token);
		} else {
			console.log(`[keep] leaving ${title} on the instance`);
		}
	}

	if (pageErrors.length) failures.push(`page errors: ${pageErrors.join(' | ')}`);
	if (consoleErrors.length) failures.push(`console errors: ${consoleErrors.join(' | ')}`);
	if (failures.length) {
		console.error(`LLM context UX E2E FAILED:\n - ${failures.join('\n - ')}`);
		process.exit(1);
	}
	console.log('LLM context UX E2E: all checks passed');
}

main().catch((err) => {
	console.error('LLM context UX E2E FAILED:', err);
	process.exit(1);
});
