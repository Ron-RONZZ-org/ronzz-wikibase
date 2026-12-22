#!/usr/bin/env node
/**
 * Browser UX E2E for Special:FindReplace (Playwright, CI + manual):
 *
 *   - the results page loads the `ext.findreplace` module (previously a
 *     ResourceFileModulePaths error made load.php return "package file not
 *     found", so the checkboxes never reacted);
 *   - "Deselect all" unchecks every occurrence checkbox and "Select all"
 *     re-checks them;
 *   - replacing only the selected occurrences applies the edit immediately
 *     (single-page scope) and shows the "Done." banner as a SUCCESS box
 *     (`cdx-message--success`), not an error box;
 *   - a small multi-page (scope=all) replacement applies synchronously too
 *     and touches only the selected pages.
 *
 * Usage (from a directory with `playwright` installed):
 *
 *     node run_findreplace_ux_e2e.mjs --base-url https://librescience.org \
 *         --api-url https://librescience.org/api.php \
 *         --user SeedBot --password-file seed/.seedbot.pass [--headed] [--keep]
 *
 * CI passes --host-resolver-rules "MAP wikibase 127.0.0.1:8082" because the
 * dev stack's $wgServer is the internal container hostname; the API helpers
 * run their fetches inside the page so they share its origin + cookies.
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
	console.error('run_findreplace_ux_e2e.mjs: --user and --password-file are required');
	process.exit(2);
}
const PASSWORD = readFileSync(PASSWORD_FILE, 'utf8').trim();

const LOAD_TIMEOUT = 60000;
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
				summary: 'FindReplace UX E2E scratch (run_findreplace_ux_e2e.mjs)',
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
				reason: 'FindReplace UX E2E cleanup (run_findreplace_ux_e2e.mjs)',
			}),
		});
		return response.json();
	}, { apiUrl: API_URL, token, title });
}

async function pageText(page, title) {
	const data = await apiQuery(page, {
		action: 'query', prop: 'revisions', rvprop: 'content', rvslots: 'main',
		titles: title, format: 'json', formatversion: '2',
	});
	const p = data.query?.pages?.[0];
	return p?.revisions?.[0]?.slots?.main?.content || '';
}

async function checkboxStates(page) {
	return page.$$eval(
		'input[name="wpMatch[]"]',
		(els) => els.map((e) => e.checked)
	);
}

async function submitSearch(page, term, replacement, scope) {
	await page.fill('form.wb-findreplace input[name="wpTerm"]', term);
	if (replacement !== null) {
		await page.fill('form.wb-findreplace input[name="wpReplace"]', replacement);
	}
	if (scope) {
		await page.selectOption('form.wb-findreplace select[name="wpScope"]', scope);
	}
	await page.click('form.wb-findreplace button[type="submit"]');
}

async function main() {
	const stamp = Date.now();
	const title1 = `FindReplace UX E2E ${stamp}`;
	const title2 = `FindReplace UX E2E B ${stamp}`;
	const term = `FRUX${stamp}`;
	const replacement = `FRRX${stamp}`;
	const created = [];
	let token = null;

	const browser = await chromium.launch({
		headless: !HEADED,
		executablePath: CHROME_PATH,
		args: HOST_RESOLVER_RULES ? [`--host-resolver-rules=${HOST_RESOLVER_RULES}`] : []
	});
	const context = await browser.newContext();
	const page = await context.newPage();
	page.setDefaultTimeout(LOAD_TIMEOUT);
	page.on('pageerror', (err) => pageErrors.push(String(err)));
	page.on('console', (msg) => {
		if ((msg.type() === 'error' || msg.type() === 'warning') && !ignoredConsole(msg)) {
			consoleErrors.push(`[${msg.type()}] ${msg.text()}`);
		}
	});

	try {
		// --- login ------------------------------------------------------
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
			failures.push('could not obtain a CSRF token after login');
			return;
		}

		// Scratch pages: three occurrences on page 1, one on page 2.
		const text1 = `FindReplace UX E2E ${stamp}\n\nfirst ${term}\nsecond ${term}\nthird ${term}\n`;
		const text2 = `FindReplace UX E2E B ${stamp}\n\nonly ${term}\n`;
		const edit1 = await createPage(page, token, title1, text1);
		if (edit1.edit?.result !== 'Success') {
			failures.push(`could not create ${title1}: ${JSON.stringify(edit1)}`);
			return;
		}
		created.push(title1);
		const edit2 = await createPage(page, token, title2, text2);
		if (edit2.edit?.result !== 'Success') {
			failures.push(`could not create ${title2}: ${JSON.stringify(edit2)}`);
			return;
		}
		created.push(title2);

		// --- single-page: results, select/deselect all, selective replace
		const specialUrl = `${BASE_URL}/wiki/Special:FindReplace?wpPage=${encodeURIComponent(title1)}`;
		await page.goto(specialUrl, { waitUntil: 'domcontentloaded' });
		await submitSearch(page, term, replacement, 'page');
		await page.waitForSelector('.wb-findreplace-results', { timeout: 20000 });

		const boxes = await page.locator('input[name="wpMatch[]"]').count();
		if (boxes !== 3) {
			failures.push(`expected 3 occurrence checkboxes, got ${boxes}`);
		}
		const initial = await checkboxStates(page);
		if (!initial.every(Boolean)) {
			failures.push(`occurrence checkboxes should start checked, got ${JSON.stringify(initial)}`);
		}

		// Deselect all must uncheck every box; select all must re-check them.
		await page.click('[data-wb-select="none"]');
		const afterNone = await checkboxStates(page);
		if (afterNone.some(Boolean)) {
			failures.push(`Deselect all left boxes checked: ${JSON.stringify(afterNone)}`);
		} else {
			console.log('[ok] Deselect all unchecks every occurrence');
		}
		await page.click('[data-wb-select="all"]');
		const afterAll = await checkboxStates(page);
		if (!afterAll.every(Boolean)) {
			failures.push(`Select all did not re-check every box: ${JSON.stringify(afterAll)}`);
		} else {
			console.log('[ok] Select all re-checks every occurrence');
		}

		// Uncheck the first occurrence and replace the remaining two.
		await page.locator('input[name="wpMatch[]"]').first().uncheck();
		await page.click('.wb-findreplace-toolbar button[type="submit"]');
		await page.waitForSelector('.cdx-message--success, .cdx-message--error', { timeout: 20000 });

		const successText = await page.locator('.cdx-message--success').allTextContents();
		const successJoined = successText.join('\n');
		const errorCount = await page.locator('.cdx-message--error').count();
		if (!successJoined.includes('Done.') || !successJoined.includes('Updated 1 page(s).')) {
			failures.push(`expected success boxes "Updated 1 page(s)." and "Done.", got ${JSON.stringify(successText)}`);
		} else if (errorCount !== 0) {
			failures.push(`unexpected error banner after replace (${errorCount})`);
		} else {
			console.log('[ok] "Done." is rendered as a success banner');
		}

		const updated1 = await pageText(page, title1);
		if (!updated1.includes(`first ${term}`)) {
			failures.push('single-page replace changed the UNCHECKED occurrence');
		}
		const replacedCount = updated1.split(replacement).length - 1;
		if (replacedCount !== 2 || updated1.includes(`second ${term}`) || updated1.includes(`third ${term}`)) {
			failures.push(`single-page replace did not apply to the 2 selected occurrences (got ${replacedCount})`);
		} else {
			console.log('[ok] replace applied immediately to only the selected occurrences');
		}

		// --- small multi-page (scope=all): applied synchronously (<= 20 pages)
		await page.goto(specialUrl, { waitUntil: 'domcontentloaded' });
		await submitSearch(page, term, replacement, 'all');
		await page.waitForSelector('.wb-findreplace-results', { timeout: 20000 });
		await page.click('.wb-findreplace-toolbar button[type="submit"]');
		await page.waitForSelector('.cdx-message--success, .cdx-message--error', { timeout: 20000 });
		const bulkSuccess = await page.locator('.cdx-message--success').allTextContents();
		if (!bulkSuccess.some((t) => t.includes('Updated 2 page(s).')) || bulkSuccess.some((t) => t.includes('Queued'))) {
			failures.push(`small bulk replace should apply synchronously, got ${JSON.stringify(bulkSuccess)}`);
		}
		const final1 = await pageText(page, title1);
		const final2 = await pageText(page, title2);
		if (final1.includes(term) || final2.includes(term)) {
			failures.push('small bulk replace did not update both pages immediately');
		} else {
			console.log('[ok] small multi-page replace applies synchronously');
		}
	} catch (err) {
		failures.push(`unexpected error: ${err && err.stack ? err.stack : String(err)}`);
	} finally {
		if (token) {
			for (const title of created.reverse()) {
				if (KEEP) {
					console.log(`[keep] leaving ${title}`);
					continue;
				}
				try {
					const res = await deletePage(page, token, title);
					if (res.error) {
						console.error(`[warn] cleanup of ${title} failed: ${JSON.stringify(res.error)}`);
					}
				} catch (err) {
					console.error(`[warn] cleanup of ${title} failed: ${err}`);
				}
			}
			if (!KEEP && created.length) {
				console.log(`[ok] cleanup: ${created.length} scratch page(s) deleted`);
			}
		}
		await browser.close();
	}

	for (const e of pageErrors) failures.push(`pageerror: ${e}`);
	for (const e of consoleErrors) failures.push(`console: ${e}`);
	if (failures.length) {
		console.error('\nFAILURES:');
		for (const f of failures) console.error(`  - ${f}`);
		process.exit(1);
	}
	console.log('\nAll FindReplace UX checks passed.');
}

main().catch((err) => {
	console.error(err);
	process.exit(1);
});
