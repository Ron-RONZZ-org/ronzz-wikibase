#!/usr/bin/env node
/**
 * Browser UX E2E for the "Copy LLM context" toolbar dropdown.
 *
 * Creates a scratch content page, opens it in Chromium, dismisses the cookie
 * consent dialog, and verifies the dropdown:
 *   - "Prompt snippet" copies `Reference: <page URL>?action=raw&templates=expand`;
 *   - "Link only" copies the URL itself;
 *   - "Full text" fetches that URL and copies the expanded wikitext body.
 * Then checks the button is generalised beyond classic content pages:
 *   - a scratch Item: page sits in the block toolbar and its URL is
 *     Special:EntityData/<id>.json (entity content models reject action=raw);
 *   - a freshly uploaded File: page joins the inline file toolbar and copies
 *     the file-page wikitext.
 *
 * Usage:
 *     node run_llm_context_ux_e2e.mjs --base-url https://librescience.org \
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
	console.error('run_llm_context_ux_e2e.mjs: --user and --password-file are required');
	process.exit(2);
}
const PASSWORD = readFileSync(PASSWORD_FILE, 'utf8').trim();

const UA = 'ronzz-wikibase-llm-context-ux-e2e/1.0';
// 8x8 solid PNG (the media UX E2E fixture).
const PNG_RED = 'iVBORw0KGgoAAAANSUhEUgAAAAgAAAAICAIAAABLbSncAAAAEUlEQVR42mO4IyeHFTEMLQkAid1GAQVcagkAAAAASUVORK5CYII=';

const failures = [];
const pageErrors = [];
const consoleErrors = [];

function ignoredConsole(msg) {
	const text = msg.text();
	const url = (msg.location && msg.location().url) || '';
	return text.toLowerCase().includes('favicon.ico')
		|| url.toLowerCase().includes('favicon.ico')
		|| text.includes('jquery.ui')
		// Pre-existing Item:-page gadget hint (`{{#statements:…}}` parsed by
		// mediawiki.jqueryMsg), also ignored by run_wiki_ux_e2e.mjs.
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

function cookieHeader() {
	return [...jar].map(([k, v]) => `${k}=${v}`).join('; ');
}

async function api(params, post = false) {
	const url = API_URL + (post ? '' : '?' + new URLSearchParams(params));
	const cookie = cookieHeader();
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

async function uploadPng(filename, b64, pageText) {
	const bytes = Buffer.from(b64, 'base64');
	const form = new FormData();
	form.append('action', 'upload');
	form.append('filename', filename);
	form.append('token', await csrf());
	form.append('ignorewarnings', '1');
	form.append('text', pageText);
	form.append('format', 'json');
	form.append('file', new Blob([bytes], { type: 'image/png' }), filename);
	const cookie = cookieHeader();
	const headers = { 'User-Agent': UA };
	if (cookie) headers.cookie = cookie;
	const res = await fetch(API_URL, { method: 'POST', body: form, headers });
	storeCookies(res.headers);
	return res.json();
}

async function uploadBytes(filename, bytes, ctype) {
	const form = new FormData();
	form.append('action', 'upload');
	form.append('filename', filename);
	form.append('token', await csrf());
	form.append('ignorewarnings', '1');
	form.append('format', 'json');
	form.append('file', new Blob([bytes], { type: ctype }), filename);
	const cookie = cookieHeader();
	const headers = { 'User-Agent': UA };
	if (cookie) headers.cookie = cookie;
	const res = await fetch(API_URL, { method: 'POST', body: form, headers });
	storeCookies(res.headers);
	return res.json();
}

const E2E_PDF = Buffer.from(
	'%PDF-1.4\n'
	+ '1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n'
	+ '2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n'
	+ '3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 300] '
	+ '/Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>\nendobj\n'
	+ '4 0 obj\n<< /Length 44 >>\nstream\nBT /F1 12 Tf 72 260 Td (E2E) Tj ET\nendstream\nendobj\n'
	+ '5 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>\nendobj\n'
	+ 'trailer\n<< /Root 1 0 R /Size 6 >>\n%%EOF\n',
	'latin1'
);

let csrfToken = null;

async function csrf() {
	if (!csrfToken) {
		const t = await api({ action: 'query', meta: 'tokens', format: 'json' });
		csrfToken = t.query.tokens.csrftoken;
	}
	return csrfToken;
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

async function copyOption(page, key) {
	await page.evaluate(() => { window.__wbClipboard = ''; });
	await page.click('#ca-wb-llmcontext');
	await page.waitForSelector('.wb-llmcontext-menu', { timeout: 10000 });
	await page.click(
		`.wb-llmcontext-menu [data-llmcontext-option="${key}"] .oo-ui-buttonElement-button`
	);
	await page.waitForFunction(
		() => (window.__wbClipboard || '').length > 0,
		null,
		{ timeout: 20000 }
	);
	return page.evaluate(() => window.__wbClipboard || '');
}

/** Validate the Item:/Property: entity-data JSON URL shape. */
function entityDataUrlMatches(url, itemId) {
	try {
		const parsed = new URL(url);
		const expected = `Special:EntityData/${itemId}.json`;
		const title = parsed.searchParams.get('title')
			|| decodeURIComponent(parsed.pathname).replace(/^\/+|\/+$/g, '');
		return parsed.origin === BASE_URL && (title === expected || title.endsWith('/' + expected));
	} catch (e) {
		return false;
	}
}

/** Validate the parsed LLM URL points at the page's ?action=raw&templates=expand. */
function rawUrlMatches(url, title) {
	try {
		const parsed = new URL(url);
		const expectedTitle = title.replace(/ /g, '_');
		const titleMatches = decodeURIComponent(parsed.pathname) === `/wiki/${expectedTitle}`
			|| parsed.searchParams.get('title') === expectedTitle;
		return parsed.origin === BASE_URL && titleMatches
			&& parsed.searchParams.get('action') === 'raw'
			&& parsed.searchParams.get('templates') === 'expand';
	} catch (e) {
		return false;
	}
}

async function main() {
	const stamp = Date.now();
	const title = `LLM Context UX ${stamp}`;
	const marker = `LLMCTXUX${stamp}`;
	const itemLabel = `LLM Context UX Item ${stamp}`;
	const filename = `LLM-ux-e2e-${stamp}.png`;
	const fileTitle = `File:${filename}`;
	const fileMarker = `LLMFILE${stamp}`;
	let itemId = null;
	let token = null;
	let sourcePageTitle = null;
	let sourceItemId = null;
	let accessFileItemId = null;
	let sourcePdfTitle = null;
	let sourceCompanionTitle = null;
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
		csrfToken = token;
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

		// --- Main content page: dropdown labels + three options -----------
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
		await page.waitForSelector('.wb-llmcontext-menu', { timeout: 10000 });
		const options = await page.$$eval(
			'.wb-llmcontext-menu [data-llmcontext-option]',
			(els) => els.map((e) => ({
				key: e.getAttribute('data-llmcontext-option'),
				label: e.textContent.trim()
			}))
		);
		const wantOptions = [
			[ 'link', 'Link only' ],
			[ 'fulltext', 'Full text' ],
			[ 'snippet', 'Prompt snippet' ]
		];
		if (JSON.stringify(options) !== JSON.stringify(wantOptions.map(([ key, label ]) => ({ key, label })))) {
			failures.push(`LLM context menu options are ${JSON.stringify(options)}, expected ${JSON.stringify(wantOptions)}`);
		} else {
			console.log('[ok] Copy LLM context opens the Link only / Full text / Prompt snippet menu');
		}

		// Prompt snippet = the original `Reference: <url>` line.
		const copiedSnippet = await copyOption(page, 'snippet');
		if (!copiedSnippet.startsWith('Reference: ') || !rawUrlMatches(copiedSnippet.slice(11), title)) {
			failures.push(`Prompt snippet copied ${JSON.stringify(copiedSnippet)}, expected "Reference: <page URL>?action=raw&templates=expand"`);
		} else {
			console.log('[ok] "Prompt snippet" copies the Reference line');
		}
		const llmUrl = copiedSnippet.slice('Reference: '.length);

		// Link only = the bare URL.
		const copiedLink = await copyOption(page, 'link');
		if (copiedLink !== llmUrl) {
			failures.push(`"Link only" copied ${JSON.stringify(copiedLink)}, expected ${JSON.stringify(llmUrl)}`);
		} else {
			console.log('[ok] "Link only" copies the bare LLM URL');
		}

		// Full text = the fetched response body (expanded wikitext).
		const apiOrigin = new URL(API_URL).origin;
		const fetchUrl = `${apiOrigin}/wiki/${encodeURIComponent(title.replace(/ /g, '_'))}?action=raw&templates=expand`;
		const res = await fetch(fetchUrl, { headers: { 'User-Agent': UA } });
		const body = await res.text();
		if (!res.ok || !body.includes(marker)) {
			failures.push(`LLM context URL did not return the page wikitext (HTTP ${res.status})`);
		}
		const copiedFulltext = await copyOption(page, 'fulltext');
		if (copiedFulltext !== body) {
			failures.push(`"Full text" copied ${JSON.stringify(copiedFulltext.slice(0, 120))}…, expected the raw expanded body`);
		} else {
			console.log('[ok] "Full text" copies the page\'s expanded wikitext');
		}

		// --- Item: page: block toolbar + Special:EntityData JSON URL ------
		const createdItem = await api({
			action: 'wbeditentity', new: 'item',
			data: JSON.stringify({ labels: { en: { language: 'en', value: itemLabel } } }),
			token, summary: 'LLM context UX E2E scratch item', format: 'json',
		}, true);
		itemId = createdItem.entity?.id || null;
		if (!itemId) {
			failures.push(`could not create the scratch Item: page: ${JSON.stringify(createdItem)}`);
		} else {
			await page.goto(`${BASE_URL}/wiki/Item:${itemId}`, { waitUntil: 'domcontentloaded', timeout: 60000 });
			await dismissCookieNotice(page);
			await page.waitForSelector('#ca-wb-llmcontext', { timeout: 15000 });
			const itemInBlockRow = await page.locator('.wb-embed-toolbar #ca-wb-llmcontext').count();
			if (!itemInBlockRow) {
				failures.push('Copy LLM context button is not in the Item: block toolbar');
			}
			const itemCfgUrl = await page.evaluate(() => mw.config.get('wbLLMContextUrl'));
			if (!entityDataUrlMatches(itemCfgUrl, itemId)) {
				failures.push(`Item: LLM context URL is ${JSON.stringify(itemCfgUrl)}, expected Special:EntityData/${itemId}.json`);
			}
			const itemLink = await copyOption(page, 'link');
			if (itemLink !== itemCfgUrl) {
				failures.push(`Item: "Link only" copied ${JSON.stringify(itemLink)}, expected ${itemCfgUrl}`);
			} else {
				console.log('[ok] Item: page offers the EntityData JSON link');
			}
			const itemFulltext = await copyOption(page, 'fulltext');
			let itemFullJson = null;
			try {
				itemFullJson = JSON.parse(itemFulltext);
			} catch (e) {
				itemFullJson = null;
			}
			const gotLabel = itemFullJson?.entities?.[itemId]?.labels?.en?.value;
			if (gotLabel !== itemLabel) {
				failures.push(`Item: "Full text" did not copy the entity JSON label (got ${JSON.stringify(gotLabel)})`);
			} else {
				console.log('[ok] Item: page "Full text" copies the entity JSON');
			}
		}

		// --- File: page: inline file toolbar + raw file wikitext ----------
		const uploaded = await uploadPng(
			filename,
			PNG_RED,
			`LLM context UX file marker ${fileMarker}.`
		);
		if (uploaded.upload?.result !== 'Success') {
			failures.push(`could not upload the scratch File: page: ${JSON.stringify(uploaded)}`);
		} else {
			await page.goto(
				`${BASE_URL}/wiki/${encodeURIComponent(fileTitle.replace(/ /g, '_'))}`,
				{ waitUntil: 'domcontentloaded', timeout: 60000 }
			);
			await dismissCookieNotice(page);
			await page.waitForSelector('#ca-wb-llmcontext', { timeout: 15000 });
			const fileInTitle = await page.locator('#firstHeading .wb-file-toolbar #ca-wb-llmcontext').count();
			if (!fileInTitle) {
				failures.push('Copy LLM context button is not in the File: inline title toolbar');
			}
			const fileCfgUrl = await page.evaluate(() => mw.config.get('wbLLMContextUrl'));
			if (!rawUrlMatches(fileCfgUrl, fileTitle)) {
				failures.push(`File: LLM context URL is ${JSON.stringify(fileCfgUrl)}, expected the page action=raw URL`);
			}
			const fileLink = await copyOption(page, 'link');
			if (fileLink !== fileCfgUrl) {
				failures.push(`File: "Link only" copied ${JSON.stringify(fileLink)}, expected ${fileCfgUrl}`);
			}
			const fileFulltext = await copyOption(page, 'fulltext');
			if (!fileFulltext.includes(fileMarker)) {
				failures.push(`File: "Full text" did not copy the file-page wikitext (got ${JSON.stringify(fileFulltext.slice(0, 120))})`);
			} else {
				console.log('[ok] File: page offers the LLM context dropdown in its inline toolbar');
			}
		}

		// --- Source: page raw file text + page-range fields --------------
		const pdfName = `LLM-ctx-source-${stamp}.pdf`;
		const companionName = `LLM-ctx-source-${stamp}.extracted.txt`;
		const companionText = '<!-- wb-page:1 -->\nSOURCE-ALPHA-ONE\n\n'
			+ '<!-- wb-page:2 -->\nSOURCE-BETA-TWO\n';
		const upPdf = await uploadBytes(pdfName, E2E_PDF, 'application/pdf');
		const upTxt = await uploadBytes(
			companionName, Buffer.from(companionText, 'utf8'), 'text/plain'
		);
		if (upPdf.upload?.result !== 'Success' || upTxt.upload?.result !== 'Success') {
			failures.push(`could not upload the Source raw-text fixtures: ${JSON.stringify({ upPdf, upTxt })}`);
		} else {
			const fields = await api({ action: 'addsource-fields', format: 'json' });
			const props = fields.sourcefields?.propertyIds || {};
			const sourceProps = props.sourceProperties || {};
			const hasAccessFile = sourceProps.hasAccessFile;
			if (!hasAccessFile) {
				failures.push('addsource-fields did not publish sourceProperties.hasAccessFile');
			} else {
				const fileItem = await api({
					action: 'wbeditentity', new: 'item',
					data: JSON.stringify({ labels: { en: { language: 'en', value: `LLM ctx file ${stamp} (File)` } } }),
					token, summary: 'LLM context UX E2E scratch file item', format: 'json',
				}, true);
				accessFileItemId = fileItem.entity?.id || null;
				if (!accessFileItemId) {
					failures.push(`could not create the access-file item: ${JSON.stringify(fileItem)}`);
				} else {
					await api({
						action: 'wbsetsitelink', id: accessFileItemId, linksite: 'wikibase',
						linktitle: `File:${pdfName}`, token, format: 'json',
					}, true);
					const sourceItem = await api({
						action: 'wbeditentity', new: 'item', token,
						data: JSON.stringify({
							labels: { en: { language: 'en', value: `LLM ctx source ${stamp}` } },
							claims: {
								[hasAccessFile]: [{
									mainsnak: {
										snaktype: 'value',
										property: hasAccessFile,
										datavalue: {
											value: { 'entity-type': 'item', 'numeric-id': parseInt(accessFileItemId.slice(1), 10), id: accessFileItemId },
											type: 'wikibase-entityid'
										}
									},
									type: 'statement', rank: 'normal'
								}]
							}
						}),
						summary: 'LLM context UX E2E scratch source item', format: 'json',
					}, true);
					sourceItemId = sourceItem.entity?.id || null;
					sourcePageTitle = `Source:LLM context UX source ${stamp}`;
					await api({
						action: 'edit', title: sourcePageTitle, text: `LLM context source ${stamp}.`,
						token, summary: 'LLM context UX E2E scratch source page', format: 'json',
					}, true);
					if (sourceItemId) {
						await api({
							action: 'wbsetsitelink', id: sourceItemId, linksite: 'wikibase',
							linktitle: sourcePageTitle, token, format: 'json',
						}, true);
					}
					await page.goto(
						`${BASE_URL}/wiki/${encodeURIComponent(sourcePageTitle.replace(/ /g, '_'))}`,
						{ waitUntil: 'domcontentloaded', timeout: 60000 }
					);
					await dismissCookieNotice(page);
					await page.waitForSelector('#ca-wb-llmcontext', { timeout: 15000 });
					const pageRangeFlag = await page.evaluate(() => mw.config.get('wbLLMContextPageRange'));
					const sourceCfgUrl = await page.evaluate(() => mw.config.get('wbLLMContextUrl'));
					const sourceCitation = await page.evaluate(() => mw.config.get('wbLLMContextCitation') || '');
					if (!sourceCitation.includes(String(stamp))) {
						failures.push(`Source: page lacks wbLLMContextCitation with the item label (got ${JSON.stringify(sourceCitation)})`);
					}
					if (pageRangeFlag !== true) {
						failures.push(`Source: page does not set wbLLMContextPageRange (got ${JSON.stringify(pageRangeFlag)})`);
					}
					if (!sourceCfgUrl || !sourceCfgUrl.includes('/Special:SourceText/raw/File:')) {
						failures.push(`Source: LLM context URL is not the raw file endpoint: ${JSON.stringify(sourceCfgUrl)}`);
					} else {
						await page.click('#ca-wb-llmcontext');
						await page.waitForSelector('.wb-llmcontext-pagerange', { timeout: 10000 });
						const fromInput = page.locator('.wb-llmcontext-pagerange .wb-llmcontext-page-from input');
						const toInput = page.locator('.wb-llmcontext-pagerange .wb-llmcontext-page-to input');
						await fromInput.fill('2');
						await toInput.fill('');
						await page.evaluate(() => { window.__wbClipboard = ''; });
						await page.click('.wb-llmcontext-menu [data-llmcontext-option="link"] .oo-ui-buttonElement-button');
						await page.waitForFunction(() => (window.__wbClipboard || '').length > 0, null, { timeout: 10000 });
						const pageTwoUrl = await page.evaluate(() => window.__wbClipboard || '');
						if (pageTwoUrl !== `${sourceCfgUrl}/page/2`) {
							failures.push(`Source: page-range link copied ${JSON.stringify(pageTwoUrl)}, expected ${JSON.stringify(sourceCfgUrl + '/page/2')}`);
						} else {
							console.log('[ok] Source: page page-range fields copy the /page/N raw URL');
						}

						await page.click('#ca-wb-llmcontext');
						await page.waitForSelector('.wb-llmcontext-pagerange', { timeout: 10000 });
						await page.locator('.wb-llmcontext-pagerange .wb-llmcontext-page-from input').fill('1');
						await page.locator('.wb-llmcontext-pagerange .wb-llmcontext-page-to input').fill('2');
						await page.evaluate(() => { window.__wbClipboard = ''; });
						await page.click('.wb-llmcontext-menu [data-llmcontext-option="snippet"] .oo-ui-buttonElement-button');
						await page.waitForFunction(() => (window.__wbClipboard || '').length > 0, null, { timeout: 10000 });
						const rangedSnippet = await page.evaluate(() => window.__wbClipboard || '');
						const expectedSnippet = `${sourceCitation}\n\nReference: ${sourceCfgUrl}/page/1-2`;
						if (rangedSnippet !== expectedSnippet) {
							failures.push(`Source: ranged prompt snippet copied ${JSON.stringify(rangedSnippet)}, expected ${JSON.stringify(expectedSnippet)}`);
						} else {
							console.log('[ok] Source: ranged prompt snippet puts the APA citation above Reference /page/1-2');
						}
					}
				}
			}
		}

		await context.close();
	} finally {
		await browser.close();
		if (!KEEP) {
			if (itemId) {
				const del = await api({
					action: 'delete', title: `Item:${itemId}`, token,
					reason: 'LLM context UX E2E cleanup (item)', format: 'json',
				}, true);
				if (del.error) {
					console.error(`[warn] cleanup of Item:${itemId} failed: ${JSON.stringify(del.error)}`);
				}
			}
			await deleteScratch(fileTitle, token);
			await deleteScratch(title, token);
			if (sourcePageTitle) await deleteScratch(sourcePageTitle, token);
			for (const eid of [ sourceItemId, accessFileItemId ]) {
				if (!eid) continue;
				const del = await api({ action: 'delete', title: `Item:${eid}`, token,
					reason: 'LLM context UX E2E cleanup (source item)', format: 'json' }, true);
				if (del.error) console.error(`[warn] cleanup of Item:${eid} failed: ${JSON.stringify(del.error)}`);
			}
			if (sourceCompanionTitle) await deleteScratch(sourceCompanionTitle, token);
			if (sourcePdfTitle) await deleteScratch(sourcePdfTitle, token);
		} else {
			console.log(`[keep] leaving ${title}, ${fileTitle} and ${itemId || 'item'} on the instance`);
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
