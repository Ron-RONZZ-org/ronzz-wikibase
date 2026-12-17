#!/usr/bin/env node
/**
 * Browser UX E2E for the CookieConsent extension (CNIL/GDPR notice).
 *
 * Verifies:
 *   - a fresh visitor gets the first-level dialog with Accept all, Reject all
 *     and Manage preferences (Accept and Reject use the same button style);
 *   - Reject all stores explicit `denied` consent cookies + the dismissed
 *     cookie with ~180-day expiry and the dialog does not reappear on reload;
 *   - Accept all stores `given` preference consent (~180 days);
 *   - the footer "Manage cookie preferences" link reopens the detailed dialog;
 *   - without preference consent, the ThemeToggle and Math renderer controls
 *     apply for the current page (Math renderer via ?wbmath=) without writing
 *     client-preference cookies;
 *   - after preference consent, those controls persist their cookies.
 *
 * Usage:
 *     node run_cookie_consent_ux_e2e.mjs --base-url https://librescience.org \
 *         [--host-resolver-rules "MAP wikibase 127.0.0.1:8082"] [--headed]
 *
 * License: GPL-2.0-or-later
 */

import { chromium } from 'playwright';

function arg(name, def) {
	const i = process.argv.indexOf(name);
	return i >= 0 ? process.argv[i + 1] : def;
}

const BASE_URL = arg('--base-url', 'https://librescience.org');
const HEADED = process.argv.includes('--headed');
const CHROME_PATH = process.env.CHROME_PATH || undefined;
const HOST_RESOLVER_RULES = arg('--host-resolver-rules', process.env.HOST_RESOLVER_RULES || '');

const failures = [];
const pageErrors = [];
const consoleErrors = [];
const SIX_MONTHS = 60 * 60 * 24 * 180;

function ignoredConsole(msg) {
	const text = msg.text();
	const url = (msg.location && msg.location().url) || '';
	return text.toLowerCase().includes('favicon.ico')
		|| url.toLowerCase().includes('favicon.ico')
		|| text.includes('jquery.ui');
}

function watch(page) {
	page.on('pageerror', (err) => pageErrors.push(String(err)));
	page.on('console', (msg) => {
		if ((msg.type() === 'error' || msg.type() === 'warning') && !ignoredConsole(msg)) {
			consoleErrors.push(`[${msg.type()}] ${msg.text()}`);
		}
	});
}

function cookieBySuffix(cookies, suffix) {
	return cookies.find((c) => c.name.endsWith(suffix));
}

function assertSixMonth(cookie, label) {
	if (!cookie) {
		failures.push(`${label}: cookie missing`);
		return;
	}
	const target = Date.now() / 1000 + SIX_MONTHS;
	if (Math.abs(cookie.expires - target) > 2 * 86400) {
		failures.push(`${label}: expiry ${cookie.expires} is not ~180 days (${target})`);
	}
}

async function dialogLabels(page) {
	return page.evaluate(() => ({
		accept: mw.msg('cookieconsent-accept-all'),
		reject: mw.msg('cookieconsent-reject-all'),
		manage: mw.msg('cookieconsent-manage-preferences-short')
	}));
}

function actionButton(dialog, label) {
	return dialog.locator('button, a.oo-ui-buttonElement-button')
		.filter({ hasText: label }).first();
}

async function clickAndReload(page, locator) {
	const nav = page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 60000 });
	await locator.click();
	await nav;
}

async function main() {
	const browser = await chromium.launch({
		headless: !HEADED,
		executablePath: CHROME_PATH,
		args: HOST_RESOLVER_RULES ? [`--host-resolver-rules=${HOST_RESOLVER_RULES}`] : [],
	});

	try {
		// --- Reject all path + footer link ---
		const c1 = await browser.newContext();
		const p1 = await c1.newPage();
		watch(p1);
		await p1.goto(`${BASE_URL}/wiki/Main_Page`, { waitUntil: 'domcontentloaded', timeout: 60000 });
		await p1.waitForSelector('.cookie-consent-simple-dialog', { timeout: 15000 });
		const labels = await dialogLabels(p1);
		const simple = p1.locator('.cookie-consent-simple-dialog');
		const acceptBtn = actionButton(simple, labels.accept);
		const rejectBtn = actionButton(simple, labels.reject);
		const manageBtn = actionButton(simple, labels.manage);
		if (!(await acceptBtn.count()) || !(await rejectBtn.count()) || !(await manageBtn.count())) {
			failures.push('first-level dialog lacks Accept all / Reject all / Manage preferences');
		} else {
			const styles = await p1.evaluate(() => {
				const btns = [...document.querySelectorAll('.cookie-consent-simple-dialog .oo-ui-buttonElement-button')];
				const find = (text) => btns.find((b) => b.textContent.trim() === text);
				const a = find(mw.msg('cookieconsent-accept-all'));
				const r = find(mw.msg('cookieconsent-reject-all'));
				return a && r ? {
					acceptClass: a.className,
					rejectClass: r.className,
					acceptParent: a.parentElement?.className || '',
					rejectParent: r.parentElement?.className || ''
				} : null;
			});
			if (!styles || styles.acceptClass !== styles.rejectClass) {
				failures.push(`Accept/Reject buttons are not the same format: ${JSON.stringify(styles)}`);
			} else {
				console.log('[ok] dialog shows Accept all + Reject all (same style) + Manage preferences');
			}
		}
		await clickAndReload(p1, rejectBtn);
		let cookies = await c1.cookies();
		const prefDenied = cookieBySuffix(cookies, 'cookieconsent_consent_preference');
		const dismissed = cookieBySuffix(cookies, 'cookieconsent_dialog_dismissed');
		if (!prefDenied || prefDenied.value !== 'denied') {
			failures.push(`Reject all did not store preference=denied: ${JSON.stringify(prefDenied)}`);
		} else {
			console.log('[ok] Reject all stores preference consent = denied');
		}
		assertSixMonth(prefDenied, 'preference consent');
		assertSixMonth(dismissed, 'dismissed cookie');
		if (cookieBySuffix(cookies, 'wb-math-renderer')) {
			failures.push('Reject all still set the math renderer preference cookie');
		}
		await p1.waitForTimeout(800);
		if (await p1.locator('.cookie-consent-simple-dialog').count() !== 0) {
			failures.push('dialog reopened after Reject all + reload');
		} else {
			console.log('[ok] Reject all + ~180-day consent cookies; dialog stays dismissed');
		}
		if (!(await p1.locator('#manage-cookie-preferences').count())) {
			failures.push('footer Manage cookie preferences link missing');
		} else {
			await p1.locator('#manage-cookie-preferences').click();
			await p1.waitForSelector('.cookie-consent-detailed-dialog', { timeout: 10000 });
			const checkboxes = await p1.locator('.cookie-consent-detailed-dialog input[type="checkbox"]').count();
			if (checkboxes < 2) {
				failures.push(`detailed dialog has ${checkboxes} checkboxes, expected necessary + preference`);
			} else {
				console.log('[ok] footer link reopens the detailed preferences dialog');
			}
		}

		// --- Without preference consent: no persistence ---
		await p1.evaluate(() => {
			const cancel = [...document.querySelectorAll('.cookie-consent-detailed-dialog .oo-ui-buttonElement-button')]
				.find((b) => /cancel|annuler|nuligi/i.test(b.textContent));
			if (cancel) cancel.click();
		});
		await p1.waitForSelector('.cookie-consent-detailed-dialog', { state: 'detached', timeout: 10000 }).catch(() => {});
		await p1.waitForSelector('#wb-theme-toggle', { timeout: 15000 });
		await p1.locator('#wb-theme-toggle').click();
		const themed = await p1.evaluate(() => document.documentElement.classList.contains('skin-theme-clientpref-night'));
		cookies = await c1.cookies();
		if (!themed) {
			failures.push('ThemeToggle did not change the theme without preference consent');
		}
		if (cookies.some((c) => c.name.includes('mwclientpreferences'))) {
			failures.push('ThemeToggle wrote mwclientpreferences without preference consent');
		} else {
			console.log('[ok] ThemeToggle applies without consent and writes no preference cookie');
		}
		// Anonymous Vector 2022 starts with Appearance unpinned: open the header
		// dropdown before the Math renderer radio becomes visible.
		if (!(await p1.locator('label[for="wb-math-renderer-mathjax"]').isVisible())) {
			await p1.locator('#vector-appearance-dropdown-checkbox').click();
		}
		await p1.waitForSelector('label[for="wb-math-renderer-mathjax"]', { timeout: 15000 });
		const nav = p1.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 60000 });
		await p1.locator('label[for="wb-math-renderer-mathjax"]').click();
		await nav;
		cookies = await c1.cookies();
		if (!p1.url().includes('wbmath=mathjax')) {
			failures.push(`math renderer without consent did not use ?wbmath=: ${p1.url()}`);
		}
		if (cookies.some((c) => c.name.endsWith('wb-math-renderer'))) {
			failures.push('math renderer wrote its cookie without preference consent');
		} else {
			console.log('[ok] math renderer applies via ?wbmath= without consent and writes no cookie');
		}
		await c1.close();

		// --- Accept all path: preference cookies persist ---
		const c2 = await browser.newContext();
		const p2 = await c2.newPage();
		watch(p2);
		await p2.goto(`${BASE_URL}/wiki/Main_Page`, { waitUntil: 'domcontentloaded', timeout: 60000 });
		await p2.waitForSelector('.cookie-consent-simple-dialog', { timeout: 15000 });
		const labels2 = await dialogLabels(p2);
		await clickAndReload(p2, actionButton(p2.locator('.cookie-consent-simple-dialog'), labels2.accept));
		await p2.waitForSelector('#wb-theme-toggle', { timeout: 15000 });
		cookies = await c2.cookies();
		const prefGiven = cookieBySuffix(cookies, 'cookieconsent_consent_preference');
		if (!prefGiven || prefGiven.value !== 'given') {
			failures.push(`Accept all did not store preference=given: ${JSON.stringify(prefGiven)}`);
		} else {
			console.log('[ok] Accept all stores preference consent = given');
		}
		assertSixMonth(prefGiven, 'preference consent (accept)');
		await p2.locator('#wb-theme-toggle').click();
		await p2.waitForTimeout(500);
		cookies = await c2.cookies();
		const clientPrefs = cookieBySuffix(cookies, 'mwclientpreferences');
		if (!clientPrefs || !clientPrefs.value.includes('skin-theme-clientpref-night')) {
			failures.push(`ThemeToggle did not persist mwclientpreferences after consent: ${JSON.stringify(clientPrefs)}`);
		} else {
			console.log('[ok] after consent ThemeToggle persists the theme preference');
		}
		if (!(await p2.locator('label[for="wb-math-renderer-mathjax"]').isVisible())) {
			await p2.locator('#vector-appearance-dropdown-checkbox').click();
		}
		await p2.waitForSelector('label[for="wb-math-renderer-mathjax"]', { timeout: 15000 });
		const nav2 = p2.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 60000 });
		await p2.locator('label[for="wb-math-renderer-mathjax"]').click();
		await nav2;
		cookies = await c2.cookies();
		const mathPref = cookieBySuffix(cookies, 'wb-math-renderer');
		if (!mathPref || mathPref.value !== 'mathjax') {
			failures.push(`math renderer did not persist after consent: ${JSON.stringify(mathPref)}`);
		} else {
			console.log('[ok] after consent the math renderer persists its preference cookie');
		}
		await c2.close();
	} finally {
		await browser.close();
	}

	if (pageErrors.length) failures.push(`page errors: ${pageErrors.join(' | ')}`);
	if (consoleErrors.length) failures.push(`console errors: ${consoleErrors.join(' | ')}`);
	if (failures.length) {
		console.error(`cookie consent UX E2E FAILED:\n - ${failures.join('\n - ')}`);
		process.exit(1);
	}
	console.log('cookie consent UX E2E: all checks passed');
}

main().catch((err) => {
	console.error('cookie consent UX E2E FAILED:', err);
	process.exit(1);
});
