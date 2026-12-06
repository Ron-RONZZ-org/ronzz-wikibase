#!/usr/bin/env node
/**
 * Regression for the red Sitelink tab on a redirect page: clicking it opens
 * the "Link this page to an item" dialog, and BOTH the safe Cancel action and
 * the primary Link action must respond. The 2026-12 report: the dialog opened
 * but neither button did anything because the safe action carried an
 * `action: 'cancel'` (OOUI closes an action-less safe action by default; a
 * named one without a custom close process is dead).
 *
 * Usage (needs a real login; the Sitelink dialog only opens for a session
 * user):
 *
 *   node run_sitelink_redirect_e2e.mjs --base-url https://wikibase.ronzz.org \
 *       --user SeedBot --password-file seed/.seedbot.pass [--page ANN] [--headed]
 *
 * Cancel is exercised without writing. Link is not submitted by default —
 * pass --link on a scratch redirect page whose item you intend to (re)link.
 *
 * Exit code 0 = the dialog opened and Cancel closed it.
 *
 * License: GPL-2.0-or-later
 */

import { chromium } from 'playwright';
import { readFileSync } from 'node:fs';

function arg(name, def) {
	const i = process.argv.indexOf(name);
	return i >= 0 ? process.argv[i + 1] : def;
}

const BASE_URL = arg('--base-url', 'https://wikibase.ronzz.org');
const USER = arg('--user');
const PASSWORD_FILE = arg('--password-file');
const PAGE = arg('--page', 'ANN');
const HEADED = process.argv.includes('--headed');
const CHROME_PATH = process.env.CHROME_PATH || undefined;

if (!USER || !PASSWORD_FILE) {
	console.error('run_sitelink_redirect_e2e.mjs: --user and --password-file are required');
	process.exit(2);
}
const PASSWORD = readFileSync(PASSWORD_FILE, 'utf8').trim();

const errors = [];
function fail(message) {
	console.error('[fail]', message);
	if (errors.length) {
		console.error('browser errors:', errors.slice(0, 10));
	}
	process.exitCode = 1;
}

const browser = await chromium.launch({ headless: !HEADED, executablePath: CHROME_PATH });
const page = await browser.newPage();
page.on('pageerror', (e) => errors.push('PAGEERROR: ' + e.message));
page.on('console', (m) => {
	if (m.type() === 'error') {
		errors.push('CONSOLE: ' + m.text());
	}
});

try {
	await page.goto(`${BASE_URL}/wiki/Special:UserLogin`, {
		waitUntil: 'domcontentloaded',
		timeout: 60000,
	});
	await page.fill('#wpName1', USER);
	await page.fill('#wpPassword1', PASSWORD);
	await Promise.all([
		page.waitForLoadState('domcontentloaded'),
		page.click('#wpLoginAttempt'),
	]);
	await page.waitForFunction(
		() => window.mw && window.mw.loader && typeof window.mw.loader.using === 'function',
	);
	if ((await page.evaluate(() => mw.config.get('wgUserName'))) !== USER) {
		fail('login did not establish a session');
		throw new Error('not logged in');
	}

	await page.goto(`${BASE_URL}/wiki/${encodeURIComponent(PAGE)}?redirect=no`, {
		waitUntil: 'domcontentloaded',
		timeout: 60000,
	});
	const tab = page.locator('li.ca-sitelink.needs-set > a');
	await tab.waitFor({ state: 'visible', timeout: 30000 });
	await tab.click();

	const dialog = page.locator('.oo-ui-processDialog').first();
	await dialog.waitFor({ state: 'visible', timeout: 15000 });
	const title = await dialog.locator('.oo-ui-processDialog-title').innerText();
	if (!/Link this page to an item/i.test(title)) {
		fail(`unexpected dialog title: ${title}`);
	}

	const cancel = page.locator(
		'.oo-ui-processDialog .oo-ui-buttonElement-button',
		{ hasText: /^Cancel$/ },
	).first();
	await cancel.click();
	await dialog.waitFor({ state: 'detached', timeout: 5000 });
	console.log(`[ok] ${PAGE}: Sitelink dialog opened and Cancel closed it`);

	if (process.argv.includes('--link')) {
		await tab.click();
		await dialog.waitFor({ state: 'visible', timeout: 15000 });
		// The caller supplies a Q-id to link the scratch page to.
		const qid = arg('--qid');
		if (!qid) {
			fail('--link requires --qid');
		} else {
			await page
				.locator('.oo-ui-processDialog .oo-ui-comboBoxInputWidget input')
				.fill(qid);
			await page
				.locator('.oo-ui-processDialog .oo-ui-buttonElement-button', {
					hasText: /^Link$/,
				})
				.first()
				.click();
			await page.waitForLoadState('load', { timeout: 30000 }).catch(() => {});
			const linked = await page
				.locator('li.ca-sitelink.is-set')
				.count();
			if (linked === 0) {
				fail(`${PAGE}: Link did not produce a blue (is-set) tab`);
			} else {
				console.log(`[ok] ${PAGE}: Link -> is-set tab`);
			}
		}
	}
} catch (e) {
	fail(e.message);
}

await browser.close();
if (process.exitCode === 1) {
	process.exit(1);
}
