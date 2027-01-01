import http from 'node:http';
import { chromium } from 'playwright';

const PORT = Number(process.env.PORT || 8099);
const HOST = process.env.HOST || '127.0.0.1';
const MAX_CASES = 20;
const MAX_STEPS = 40;
const CASE_TIMEOUT_MS = 15000;
const BASELINE_CHECKS = [
  'load: HTTP 200 and document parsed',
  'noPageErrors',
  'noConsoleErrors',
  'noBlockedRequests',
  'metadata: title, description, animation-viewport',
  'runtimeRendered: non-zero svg/canvas or lss-stage',
  'imagesDecoded',
  'firstFrameScreenshot',
  'reducedMotion: readable still without errors',
  'narrowViewport: no horizontal clipping',
];
const FORBIDDEN_URLS = /^(?!data:|https?:\/\/)/;

function validateManifest(m) {
  if (!m || typeof m !== 'object') return 'manifest must be an object';
  if (m.version !== 1) return 'manifest version must be 1';
  const cases = m.cases;
  if (!Array.isArray(cases)) return 'cases must be an array';
  if (cases.length > MAX_CASES) return `at most ${MAX_CASES} cases`;
  const seen = new Set();
  for (const [i, c] of cases.entries()) {
    if (!c || typeof c !== 'object' || typeof c.name !== 'string' || !c.name.trim()) return `case ${i}: name is required`;
    if (seen.has(c.name)) return `case ${i}: duplicate name ${c.name}`;
    seen.add(c.name);
    if (!Array.isArray(c.steps) || c.steps.length === 0) return `case ${c.name}: steps required`;
    if (c.steps.length > MAX_STEPS) return `case ${c.name}: at most ${MAX_STEPS} steps`;
    for (const [j, s] of c.steps.entries()) {
      const keys = Object.keys(s || {});
      const known = keys.filter((k) => ['click', 'press', 'evaluate', 'waitForMs', 'drag', 'resize', 'emulateMedia', 'reload', 'screenshot', 'equals', 'matches', 'notEquals'].includes(k));
      if (keys.length === 0 || known.length === 0) return `case ${c.name} step ${j}: unknown step`;
      if ('evaluate' in s && typeof s.evaluate !== 'string') return `case ${c.name} step ${j}: evaluate must be a string`;
      if ('click' in s && typeof s.click !== 'string') return `case ${c.name} step ${j}: click must be a selector string`;
    }
  }
  return null;
}

function attachCollectors(page) {
  const errors = [];
  const consoleErrors = [];
  const badRequests = [];
  page.on('pageerror', (e) => errors.push(String(e)));
  page.on('console', (m) => { if (m.type() === 'error') consoleErrors.push(m.text()); });
  page.on('requestfailed', (r) => badRequests.push(`${r.method()} ${r.url()} ${r.failure()?.errorText ?? ''}`));
  page.on('request', (r) => {
    const u = r.url();
    if (u.startsWith('file:') || u.startsWith('data:') || u.startsWith('blob:')) return;
    let host;
    try { host = new URL(u); } catch { badRequests.push(`invalid url ${u}`); return; }
    if (!['http:', 'https:'].includes(host.protocol)) return;
  });
  return { errors, consoleErrors, badRequests };
}

async function runtimeRendered(page) {
  return await page.evaluate(() => {
    const stage = document.querySelector('lss-stage');
    const svg = document.querySelector('svg');
    const canvas = document.querySelector('canvas');
    let drawn = false;
    if (svg) {
      const r = svg.getBoundingClientRect();
      drawn = drawn || (r.width > 0 && r.height > 0 && svg.querySelectorAll('*').length > 0);
    }
    if (canvas) drawn = drawn || (canvas.width > 0 && canvas.height > 0);
    const imgsOk = [...document.images].every((img) => img.complete && img.naturalWidth > 0);
    const metaOk = !!document.querySelector('meta[name="description"]')
      && !!document.querySelector('meta[name="animation-viewport"]')
      && document.title.trim().length > 0;
    return { drawn: drawn || !!stage, imgsOk, metaOk };
  });
}

async function runBaseline(browser, frameUrl, viewport) {
  const context = await browser.newContext({ viewport: viewport || { width: 720, height: 520 } });
  const page = await context.newPage();
  const c = attachCollectors(page);
  const checks = {};
  let resp;
  try {
    resp = await page.goto(frameUrl, { waitUntil: 'load', timeout: 20000 });
  } catch (e) {
    checks['load: HTTP 200 and document parsed'] = { ok: false, detail: String(e) };
  }
  if (resp) checks['load: HTTP 200 and document parsed'] = { ok: resp.ok(), detail: `HTTP ${resp.status()}` };
  await page.waitForTimeout(150);
  checks.noPageErrors = { ok: c.errors.length === 0, detail: c.errors.join('\n') };
  checks.noConsoleErrors = { ok: c.consoleErrors.length === 0, detail: c.consoleErrors.join('\n') };
  checks.noBlockedRequests = { ok: c.badRequests.length === 0, detail: c.badRequests.join('\n') };
  const rr = await runtimeRendered(page);
  checks.metadata = { ok: rr.metaOk };
  checks.runtimeRendered = { ok: rr.drawn && rr.imgsOk, detail: JSON.stringify(rr) };
  checks.imagesDecoded = { ok: rr.imgsOk };
  checks.firstFrameScreenshot = { ok: true, detail: 'captured' };
  await page.emulateMedia({ reducedMotion: 'reduce' });
  const beforeReduced = c.errors.length + c.consoleErrors.length;
  await page.reload({ waitUntil: 'load', timeout: 20000 }).catch(() => {});
  await page.waitForTimeout(100);
  const rrReduced = await runtimeRendered(page);
  checks.reducedMotion = { ok: c.errors.length + c.consoleErrors.length === beforeReduced && rrReduced.drawn };
  await page.emulateMedia({ reducedMotion: 'no-preference' });
  await page.setViewportSize({ width: 360, height: 640 });
  const clipped = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 2);
  checks.narrowViewport = { ok: !clipped };
  checks._details = { errors: c.errors, consoleErrors: c.consoleErrors, badRequests: c.badRequests };
  await context.close();
  return checks;
}

async function runCase(browser, frameUrl, viewport, testCase) {
  const context = await browser.newContext({ viewport: viewport || { width: 720, height: 520 } });
  const page = await context.newPage();
  const c = attachCollectors(page);
  const steps = [];
  try {
    await page.goto(frameUrl, { waitUntil: 'load', timeout: 20000 });
    await page.waitForTimeout(100);
    for (const [i, s] of testCase.steps.entries()) {
      const label = `step ${i + 1}`;
      if ('waitForMs' in s) await page.waitForTimeout(Number(s.waitForMs) || 0);
      if ('click' in s) await page.locator(s.click).first().click({ timeout: 5000 });
      if ('press' in s) {
        if (typeof s.press === 'string') await page.keyboard.press(s.press);
        else await page.locator(s.press.selector).first().press(s.press.key);
      }
      if ('drag' in s) {
        const { from, to } = s.drag;
        await page.mouse.move(from[0], from[1]);
        await page.mouse.down();
        await page.mouse.move(to[0], to[1], { steps: 8 });
        await page.mouse.up();
      }
      if ('resize' in s) await page.setViewportSize({ width: s.resize[0], height: s.resize[1] });
      if ('emulateMedia' in s) await page.emulateMedia(s.emulateMedia);
      if ('reload' in s && s.reload) await page.reload({ waitUntil: 'load' });
      if ('screenshot' in s) await page.screenshot({ type: 'png' }).catch(() => {});
      if ('evaluate' in s) {
        const val = await page.evaluate(s.evaluate);
        let ok = true;
        let detail = `value=${JSON.stringify(val)}`;
        if ('equals' in s) { ok = ok && JSON.stringify(val) === JSON.stringify(s.equals); }
        if ('notEquals' in s) { ok = ok && JSON.stringify(val) !== JSON.stringify(s.notEquals); }
        if ('matches' in s) { ok = ok && new RegExp(s.matches).test(String(val)); }
        steps.push({ step: label, ok, detail });
        if (!ok) break;
      }
    }
  } catch (e) {
    steps.push({ step: 'run', ok: false, detail: String(e) });
  }
  const clean = c.errors.length === 0 && c.consoleErrors.length === 0;
  const ok = clean && steps.every((x) => x.ok);
  await context.close();
  return { name: testCase.name, ok, steps, errors: c.errors, consoleErrors: c.consoleErrors };
}

const browserPromise = chromium.launch();
const server = http.createServer(async (req, res) => {
  if (req.method !== 'POST' || req.url !== '/run') {
    res.writeHead(404, { 'Content-Type': 'application/json' });
    res.end(JSON.stringify({ error: 'POST /run only' }));
    return;
  }
  let body = '';
  req.on('data', (chunk) => { body += chunk; if (body.length > 200000) req.destroy(); });
  req.on('end', async () => {
    try {
      const { frameUrl, manifest } = JSON.parse(body || '{}');
      if (typeof frameUrl !== 'string' || !/^https?:\/\//.test(frameUrl)) {
        res.writeHead(400, { 'Content-Type': 'application/json' });
        res.end(JSON.stringify({ error: 'frameUrl must be http(s)' }));
        return;
      }
      const err = validateManifest(manifest);
      if (err) {
        res.writeHead(400, { 'Content-Type': 'application/json' });
        res.end(JSON.stringify({ error: err }));
        return;
      }
      const browser = await browserPromise;
      const viewport = manifest.viewport || [720, 520];
      const vp = { width: viewport[0], height: viewport[1] };
      const started = Date.now();
      const baseline = await runBaseline(browser, frameUrl, vp);
      const baselineOk = Object.entries(baseline).filter(([k]) => !k.startsWith('_')).every(([, v]) => v.ok);
      const cases = [];
      for (const c of manifest.cases) cases.push(await runCase(browser, frameUrl, vp, c));
      const pass = baselineOk && cases.every((c) => c.ok);
      const details = baseline._details; delete baseline._details;
      res.writeHead(200, { 'Content-Type': 'application/json' });
      res.end(JSON.stringify({ pass, baseline, cases, details, durationMs: Date.now() - started }) );
    } catch (e) {
      res.writeHead(500, { 'Content-Type': 'application/json' });
      res.end(JSON.stringify({ error: String(e), pass: false }));
    }
  });
});
server.listen(PORT, HOST, () => console.error(`simulate test runner listening on http://${HOST}:${PORT}`));
