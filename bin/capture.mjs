#!/usr/bin/env node
// Render listing assets and capture settings-page screenshots with headless
// Chrome (throwaway profile), driven over the DevTools protocol. Node
// built-ins only (global WebSocket and fetch, Node 22+).
//
//   node bin/capture.mjs assets
//       Renders bin/assets-src/*.html into .wordpress-org/ icons and banners.
//
//   SITE=http://localhost:8881 ADMIN_COOKIE='a=b; c=d' node bin/capture.mjs screenshots
//       Captures screenshot-1..3.png from a LOCAL test site (localhost only),
//       pointed at tests/mock-server.mjs so the status reads Connected.
//
// CHROME may point at a Chrome/Chromium binary; defaults to the macOS path.

import { spawn } from 'node:child_process';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const out = join(root, '.wordpress-org');
const CHROME = process.env.CHROME || '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
const PORT = Number(process.env.CDP_PORT || 9333);
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

async function launch() {
	const profile = mkdtempSync(join(tmpdir(), 'crai-chrome-'));
	const proc = spawn(CHROME, [
		'--headless=new',
		`--remote-debugging-port=${PORT}`,
		`--user-data-dir=${profile}`,
		'--no-first-run',
		'--no-default-browser-check',
		'--disable-extensions',
		'--disable-background-networking',
		'--disable-sync',
		'--hide-scrollbars',
		'--force-color-profile=srgb',
		'about:blank',
	], { stdio: 'ignore' });
	let version = null;
	for (let i = 0; i < 50 && !version; i++) {
		await sleep(200);
		version = await fetch(`http://127.0.0.1:${PORT}/json/version`).then((r) => r.json()).catch(() => null);
	}
	if (!version) throw new Error('Chrome did not start');
	const targets = await fetch(`http://127.0.0.1:${PORT}/json/list`).then((r) => r.json());
	const page = targets.find((t) => t.type === 'page');
	const ws = new WebSocket(page.webSocketDebuggerUrl);
	await new Promise((r, j) => { ws.onopen = r; ws.onerror = j; });
	let id = 0;
	const pending = new Map();
	const listeners = [];
	ws.onmessage = (ev) => {
		const msg = JSON.parse(ev.data);
		if (msg.id && pending.has(msg.id)) {
			const { resolve: ok, reject: bad } = pending.get(msg.id);
			pending.delete(msg.id);
			msg.error ? bad(new Error(msg.error.message)) : ok(msg.result);
		} else if (msg.method) {
			listeners.forEach((fn) => fn(msg));
		}
	};
	const send = (method, params = {}) => new Promise((ok, bad) => {
		const n = ++id;
		pending.set(n, { resolve: ok, reject: bad });
		ws.send(JSON.stringify({ id: n, method, params }));
	});
	const waitFor = (method) => new Promise((ok) => {
		const fn = (msg) => {
			if (msg.method === method) {
				listeners.splice(listeners.indexOf(fn), 1);
				ok(msg);
			}
		};
		listeners.push(fn);
	});
	await send('Page.enable');
	await send('Network.enable');
	const close = () => {
		try { ws.close(); } catch { /* ignore */ }
		proc.kill('SIGTERM');
		setTimeout(() => rmSync(profile, { recursive: true, force: true }), 500);
	};
	return { send, waitFor, close };
}

async function goto(cdp, url) {
	const loaded = cdp.waitFor('Page.loadEventFired');
	await cdp.send('Page.navigate', { url });
	await loaded;
	await sleep(400);
}

async function shot(cdp, file, clip) {
	const params = { format: 'png', captureBeyondViewport: !!clip };
	if (clip) params.clip = { ...clip, scale: 1 };
	const { data } = await cdp.send('Page.captureScreenshot', params);
	writeFileSync(file, Buffer.from(data, 'base64'));
	console.log(`wrote ${file}`);
}

async function viewport(cdp, width, height) {
	await cdp.send('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile: false });
}

async function rect(cdp, selector, pad = 0) {
	const { result } = await cdp.send('Runtime.evaluate', {
		expression: `(() => { const r = document.querySelector(${JSON.stringify(selector)}).getBoundingClientRect(); return JSON.stringify({ x: r.left + window.scrollX, y: r.top + window.scrollY, width: r.width, height: r.height }); })()`,
		returnByValue: true,
	});
	const r = JSON.parse(result.value);
	return { x: Math.max(0, Math.floor(r.x - pad)), y: Math.max(0, Math.floor(r.y - pad)), width: Math.ceil(r.width + pad * 2), height: Math.ceil(r.height + pad * 2) };
}

async function assets() {
	const cdp = await launch();
	try {
		const jobs = [
			['icon.html', 128, 128, 'icon-128x128.png'],
			['icon.html', 256, 256, 'icon-256x256.png'],
			['banner.html', 772, 250, 'banner-772x250.png'],
			['banner.html', 1544, 500, 'banner-1544x500.png'],
		];
		for (const [src, w, h, name] of jobs) {
			await viewport(cdp, w, h);
			await goto(cdp, pathToFileURL(join(root, 'bin', 'assets-src', src)).href);
			await shot(cdp, join(out, name), { x: 0, y: 0, width: w, height: h });
		}
	} finally {
		cdp.close();
	}
}

async function screenshots() {
	const site = process.env.SITE || 'http://localhost:8881';
	const host = new URL(site).hostname;
	if (!['localhost', '127.0.0.1'].includes(host)) throw new Error(`Refusing non-local site ${site}`);
	const cookie = process.env.ADMIN_COOKIE || '';
	if (!cookie) throw new Error('ADMIN_COOKIE is required');

	const cdp = await launch();
	try {
		for (const pair of cookie.split(/;\s*/)) {
			const at = pair.indexOf('=');
			await cdp.send('Network.setCookie', { name: pair.slice(0, at), value: pair.slice(at + 1), url: site, path: '/' });
		}
		const url = `${site}/wp-admin/options-general.php?page=chat-radar-ai-crawler-tracking`;

		// 1. Settings page overview.
		await viewport(cdp, 1280, 900);
		await goto(cdp, url);
		await shot(cdp, join(out, 'screenshot-1.png'));

		// 2. Recent crawler visits card.
		const cards = await rect(cdp, '.crai-grid', 0);
		const second = await rect(cdp, '.crai-grid > .crai-card:nth-child(2)', 12);
		await shot(cdp, join(out, 'screenshot-2.png'), { ...second, height: Math.min(second.height, cards.height + 24) });

		// 3. Test event result.
		await cdp.send('Runtime.evaluate', { expression: "document.getElementById('crai-send-test').click()" });
		for (let i = 0; i < 40; i++) {
			await sleep(250);
			const { result } = await cdp.send('Runtime.evaluate', { expression: "document.getElementById('crai-test-result').className", returnByValue: true });
			if (/is-ok|is-error/.test(result.value)) break;
		}
		await sleep(300);
		const first = await rect(cdp, '.crai-grid > .crai-card:nth-child(1)', 12);
		await shot(cdp, join(out, 'screenshot-3.png'), first);
	} finally {
		cdp.close();
	}
}

const mode = process.argv[2];
if (mode === 'assets') await assets();
else if (mode === 'screenshots') await screenshots();
else {
	console.error('usage: node bin/capture.mjs assets|screenshots');
	process.exit(2);
}
process.exit(0);
