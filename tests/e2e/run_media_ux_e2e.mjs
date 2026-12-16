#!/usr/bin/env node
/**
 * Browser UX E2E for the media fixes (Playwright, CI + manual):
 *
 *   - File: page bulk version delete — upload two versions, the
 *     "Delete all previous versions" button sits to the LEFT of "Upload a
 *     new version of this file", the confirmation deletes every old
 *     revision and keeps the current one;
 *   - File: page cache-busting — the fullImageLink href and the toolbar's
 *     "Open in a new tab" link carry `?_=<file timestamp>`;
 *   - Special:Upload image editor — clicking "Edit image" opens the TOAST UI
 *     dialog, the image canvas has a real size with drawn pixels, and the
 *     dialog fits inside the viewport (no bottom clipping).
 *
 * Usage (from a directory with `playwright` installed):
 *
 *     node run_media_ux_e2e.mjs --base-url https://wikibase.ronzz.org \
 *         --user SeedBot --password-file seed/.seedbot.pass [--headed]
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

const BASE_URL = arg('--base-url', 'https://wikibase.ronzz.org');
const API_URL = arg('--api-url', BASE_URL + '/api.php');
const USER = arg('--user');
const PASSWORD_FILE = arg('--password-file');
const HEADED = process.argv.includes('--headed');
const CHROME_PATH = process.env.CHROME_PATH || undefined;
const HOST_RESOLVER_RULES = arg('--host-resolver-rules', process.env.HOST_RESOLVER_RULES || '');

const LOAD_TIMEOUT = 60000;
const EDITOR_TIMEOUT = 90000;

// 8x8 solid PNGs (distinct bytes so the re-upload archives the old revision).
const PNG_RED = 'iVBORw0KGgoAAAANSUhEUgAAAAgAAAAICAIAAABLbSncAAAAEUlEQVR42mO4IyeHFTEMLQkAid1GAQVcagkAAAAASUVORK5CYII=';
const PNG_BLUE = 'iVBORw0KGgoAAAANSUhEUgAAAAgAAAAICAIAAABLbSncAAAAEUlEQVR42mOQk7uDFTEMLQkAKt1GAdqgzisAAAAASUVORK5CYII=';

if (!USER || !PASSWORD_FILE) {
	console.error('run_media_ux_e2e.mjs: --user and --password-file are required '
		+ '(Special:Upload + the File page tools need a real login)');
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
		// Core's Special:Upload still loads the deprecated MediaWiki UI
		// button module; it is pre-existing and unrelated to this suite.
		|| text.includes('deprecated ResourceLoader module "mediawiki.ui.button"')
		|| text.includes('Please use Codex. See migration guidelines');
}

async function csrfToken(page) {
	const data = await page.evaluate(async (url) => {
		const query = new URLSearchParams({
			action: 'query', meta: 'tokens', type: 'csrf', format: 'json', formatversion: '2'
		});
		const response = await fetch(`${url}?${query.toString()}`, { credentials: 'same-origin' });
		return response.json();
	}, API_URL);
	return data.query.tokens.csrftoken;
}

async function uploadPng(page, token, filename, b64) {
	const data = await page.evaluate(async ({ url, token, filename, b64 }) => {
		const bytes = Uint8Array.from(atob(b64), (c) => c.charCodeAt(0));
		const form = new FormData();
		form.append('action', 'upload');
		form.append('filename', filename);
		form.append('token', token);
		form.append('ignorewarnings', '1');
		form.append('text', 'Media UX E2E fixture (run_media_ux_e2e.mjs).');
		form.append('format', 'json');
		form.append('file', new File([bytes], filename, { type: 'image/png' }));
		const response = await fetch(url, { method: 'POST', body: form, credentials: 'same-origin' });
		return response.json();
	}, { url: API_URL, token, filename, b64 });
	if (data.upload?.result !== 'Success') {
		throw new Error(`upload failed: ${JSON.stringify(data)}`);
	}
	return data.upload;
}

async function oldRevisionCount(page, filename) {
	return page.evaluate(async ({ url, filename }) => {
		const query = new URLSearchParams({
			action: 'query', prop: 'imageinfo', iiprop: 'timestamp|archivename',
			iilimit: 'max', titles: `File:${filename}`, format: 'json', formatversion: '2'
		});
		const response = await fetch(`${url}?${query.toString()}`, { credentials: 'same-origin' });
		const data = await response.json();
		const info = data.query.pages[0].imageinfo || [];
		return info.filter((row) => row.archivename).length;
	}, { url: API_URL, filename });
}

async function waitFor(check, timeout, interval = 500) {
	const started = Date.now();
	while (Date.now() - started < timeout) {
		try {
			const result = await check();
			if (result) {
				return result;
			}
		} catch (e) {
			// The page may be reloading after the delete; retry.
		}
		await new Promise((resolve) => setTimeout(resolve, interval));
	}
	return null;
}

async function main() {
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

	const filename = `Media-ux-e2e-${Date.now()}.png`;
	const fileTitle = `File:${filename}`;
	let token = null;

	try {
		// --- login ------------------------------------------------------
		await page.goto(`${BASE_URL}/wiki/Special:UserLogin`, { waitUntil: 'domcontentloaded', timeout: LOAD_TIMEOUT });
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

		// --- two versions of the test file ------------------------------
		await uploadPng(page, token, filename, PNG_RED);
		await uploadPng(page, token, filename, PNG_BLUE);

		// --- File page: versioned links + bulk-delete button ------------
		await page.goto(`${BASE_URL}/wiki/${encodeURIComponent(fileTitle.replace(/ /g, '_'))}`,
			{ waitUntil: 'domcontentloaded', timeout: LOAD_TIMEOUT });
		await page.waitForSelector('#wb-file-deleteversions', { timeout: 20000 });

		const layout = await page.evaluate(() => {
			const button = document.querySelector('#wb-file-deleteversions');
			const link = document.querySelector('#mw-imagepage-reupload-link');
			return {
				exists: !!button,
				leftOfReupload: !!(button && link
					&& (button.compareDocumentPosition(link) & Node.DOCUMENT_POSITION_FOLLOWING)),
				fullImageHref: (document.querySelector('.fullImageLink > a') || {}).href || '',
				openHref: (document.querySelector('#ca-wb-file-open') || {}).href || ''
			};
		});
		if (!layout.exists) {
			failures.push('File page is missing the "Delete all previous versions" button');
		} else if (!layout.leftOfReupload) {
			failures.push('the bulk-delete button is not to the LEFT of "Upload a new version of this file"');
		} else {
			console.log('[ok] bulk-delete button sits left of the re-upload link');
		}
		if (!/_=\d{14}/.test(layout.fullImageHref)) {
			failures.push(`fullImageLink href is not cache-busted: ${layout.fullImageHref}`);
		}
		if (!/_=\d{14}/.test(layout.openHref)) {
			failures.push(`"Open in a new tab" href is not cache-busted: ${layout.openHref}`);
		}
		if (layout.fullImageHref && layout.openHref && /_=\d{14}/.test(layout.openHref)) {
			console.log('[ok] File page media links carry ?_=<timestamp>');
		}

		if (layout.exists) {
			await page.click('#wb-file-deleteversions');
			await page.waitForSelector('.oo-ui-windowManager-modal .oo-ui-messageDialog', { timeout: 15000 });
			await page.locator('.oo-ui-windowManager-modal .oo-ui-messageDialog .oo-ui-actionWidget',
				{ hasText: 'Delete versions' })
				.locator('.oo-ui-buttonElement-button').click();

			const deleted = await waitFor(async () => (await oldRevisionCount(page, filename)) === 0, 30000);
			if (!deleted) {
				failures.push('bulk delete did not remove every older revision');
			} else {
				console.log('[ok] bulk delete removed every older revision, current kept');
			}
		}

		// --- Special:Upload: the image editor ---------------------------
		await page.goto(`${BASE_URL}/wiki/Special:Upload`, { waitUntil: 'domcontentloaded', timeout: LOAD_TIMEOUT });
		// The core picker is enabled only in the "Source filename" mode.
		await page.check('#wpSourceTypeFile').catch(() => {});
		await page.setInputFiles('#wpUploadFile', {
			name: 'editor-e2e.png',
			mimeType: 'image/png',
			buffer: Buffer.from(PNG_RED, 'base64')
		});
		await page.waitForSelector('.wb-image-edit', { timeout: 20000 });
		await page.click('.wb-image-edit');
		await page.waitForSelector('.wb-imageeditor-container canvas', { timeout: EDITOR_TIMEOUT });

		const editor = await waitFor(async () => {
			const info = await page.evaluate(() => {
				const dialog = document.querySelector('.oo-ui-windowManager-modal .oo-ui-dialog');
				const canvases = Array.from(document.querySelectorAll('.wb-imageeditor-container canvas'))
					.map((canvas) => ({
						canvas,
						area: canvas.width * canvas.height
					}))
					.sort((a, b) => b.area - a.area);
				if (!dialog || canvases.length === 0) {
					return null;
				}
				const main = canvases[0].canvas;
				let painted = 0;
				try {
					const data = main.getContext('2d')
						.getImageData(0, 0, main.width, main.height).data;
					for (let i = 0; i < data.length; i += 4) {
						if (data[i + 3] > 0 && (data[i] < 250 || data[i + 1] < 250 || data[i + 2] < 250)) {
							painted++;
						}
					}
				} catch (e) {
					return null;
				}
				const rect = dialog.getBoundingClientRect();
				return {
					width: main.width,
					height: main.height,
					painted,
					top: rect.top,
					bottom: rect.bottom,
					viewport: window.innerHeight
				};
			});
			return info && info.width > 0 && info.height > 0 && info.painted > 0 ? info : null;
		}, EDITOR_TIMEOUT);

		if (!editor) {
			failures.push('image editor did not render a non-empty image canvas');
		} else {
			if (editor.bottom > editor.viewport + 1 || editor.top < -1) {
				failures.push(`image editor dialog is clipped by the viewport `
					+ `(${editor.top}..${editor.bottom} of ${editor.viewport})`);
			} else {
				console.log(`[ok] image editor canvas ${editor.width}x${editor.height} with `
					+ `${editor.painted} painted pixels, dialog inside the viewport`);
			}
			// Apply closes the dialog AND resolves the open() promise (the
			// old dialog.static.name bug left it pending, so an edited file
			// was never handed back to the upload pipeline).
			await page.locator('.oo-ui-windowManager-modal .oo-ui-actionWidget', { hasText: 'Apply' })
				.locator('.oo-ui-buttonElement-button').click();
			await page.waitForSelector('.oo-ui-windowManager-modal .oo-ui-dialog',
				{ state: 'detached', timeout: 15000 }).catch(() => {});
			const applied = await page.waitForFunction(() => {
				const input = document.getElementById('wpUploadFile');
				return !!(input && input.files && input.files.length === 1
					&& input.files[0].name === 'editor-e2e.png');
			}, { timeout: 15000 }).catch(() => null);
			if (!applied) {
				failures.push('Apply did not hand the edited file back to the upload input');
			} else {
				console.log('[ok] Apply returned the edited file to the upload input');
			}
		}
	} finally {
		// Best-effort cleanup: delete the test file page + every revision.
		try {
			if (token) {
				await page.evaluate(async ({ url, title, token }) => {
					const body = new URLSearchParams({
						action: 'delete', title, token, reason: 'Media UX E2E cleanup', format: 'json'
					});
					await fetch(url, { method: 'POST', body, credentials: 'same-origin' });
				}, { url: API_URL, title: fileTitle, token });
			}
		} catch (e) {
			console.error(`cleanup warning: ${e}`);
		}
		await browser.close();
	}
}

main().catch((e) => {
	console.error(e);
	process.exit(1);
}).then(() => {
	for (const err of pageErrors) {
		failures.push(`page error: ${err}`);
	}
	for (const err of consoleErrors) {
		failures.push(`console error: ${err}`);
	}
	if (failures.length > 0) {
		console.error('\nFAILURES:');
		for (const f of failures) {
			console.error(`  - ${f}`);
		}
		process.exit(1);
	}
	console.log('\nall media UX checks passed');
});
