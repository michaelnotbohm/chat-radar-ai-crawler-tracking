#!/usr/bin/env node
// End-to-end check against a LOCAL WordPress test site and the LOCAL mock in
// tests/mock-server.mjs. Refuses to talk to anything but localhost.
//
//   SITE=http://localhost:8881 MOCK=http://localhost:8899 \
//   SITE_DIR=/path/to/testsite CRAI_TEST_KEY=crt_... node tests/e2e.mjs
//
// Test site requirements (wp-config.php):
// - CRAI_API_BASE points at the mock unless SITE_DIR/_e2e/no-api-constant exists.
// - CRAI_INGEST_BASE points at the mock unless SITE_DIR/_e2e/no-ingest-constant
//   exists.
// - WP_HTTP_BLOCK_EXTERNAL is true with WP_ACCESSIBLE_HOSTS = localhost, so a
//   bug can never reach a real host.
// The mock must also serve TLS on port 8900 with a self-signed certificate;
// tests/fixtures/crai-test-tls.php is copied into mu-plugins for the run to
// accept it. Admin requests use a session generated through WP-CLI.

import { execFileSync } from 'node:child_process';
import { copyFileSync, rmSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const SITE_DIR = process.env.SITE_DIR || '';
const SITE = process.env.SITE || 'http://localhost:8881';
const MOCK = process.env.MOCK || 'http://localhost:8899';
const KEY = process.env.CRAI_TEST_KEY || '';
const TLS_BASE = 'https://localhost:8900';

const GPTBOT = 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; GPTBot/1.2; +https://openai.com/gptbot';
const CLAUDEBOT = 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; ClaudeBot/1.0; +claudebot@anthropic.com)';
const VERIFY = 'CrawlerTracking-Verify/1.0';
const BROWSER = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/142.0.0.0 Safari/537.36';

for (const base of [SITE, MOCK]) {
	const host = new URL(base).hostname;
	if (!['localhost', '127.0.0.1', '::1', '[::1]'].includes(host)) {
		console.error(`Refusing non-local URL: ${base}`);
		process.exit(2);
	}
}
if (!/^crt_[A-Za-z0-9_-]{43}$/.test(KEY) || !SITE_DIR) {
	console.error('CRAI_TEST_KEY and SITE_DIR are required.');
	process.exit(2);
}

function wp(...args) {
	return execFileSync('wp', args, {
		cwd: SITE_DIR,
		encoding: 'utf8',
		env: { ...process.env, WP_CLI_PHP_ARGS: '-d error_reporting=24575 -d display_errors=0' },
		stdio: ['ignore', 'pipe', 'ignore'],
	}).trim();
}
// Prints between markers so WP-CLI's own PHP noise cannot be mistaken for output.
function wpEval(code) {
	const out = wp('eval', `echo "<<<"; ${code}; echo ">>>";`);
	return (out.match(/<<<([\s\S]*)>>>/) || [])[1] ?? '';
}
const flag = (name) => join(SITE_DIR, '_e2e', name);
function setFlag(name, on) {
	if (on) writeFileSync(flag(name), '');
	else rmSync(flag(name), { force: true });
}
const MU_FIXTURE = join(SITE_DIR, 'wp-content', 'mu-plugins', 'crai-test-tls.php');
copyFileSync(join(dirname(fileURLToPath(import.meta.url)), 'fixtures', 'crai-test-tls.php'), MU_FIXTURE);

const ADMIN_COOKIE = wpEval(
	'$u=get_user_by("login","crai_admin"); $e=time()+3600; echo AUTH_COOKIE."=".wp_generate_auth_cookie($u->ID,$e,"auth")."; ".LOGGED_IN_COOKIE."=".wp_generate_auth_cookie($u->ID,$e,"logged_in")',
);

// Clean slate: no key and nothing learned from the service.
function resetPluginState() {
	wpEval('foreach(array("crai_ingest_key","crai_brand","crai_endpoints","crai_bots") as $o){delete_option($o);} delete_transient("crai_status")');
}
setFlag('no-ingest-constant', false);
setFlag('no-api-constant', false);
resetPluginState();

const results = [];
function check(name, ok, detail = '') {
	results.push({ name, ok });
	console.log(`${ok ? 'PASS' : 'FAIL'}  ${name}${detail ? `  — ${detail}` : ''}`);
}

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

async function mockLog() {
	const res = await fetch(`${MOCK}/__log`);
	return res.json();
}
async function mockReset() {
	await fetch(`${MOCK}/__reset`, { method: 'POST' });
}
async function mockConfig(values) {
	await fetch(`${MOCK}/__config`, { method: 'POST', body: JSON.stringify(values) });
}
async function pluginPosts() {
	return (await mockLog()).filter((e) => e.route === 'plugin');
}
async function hit(path, ua, { method = 'GET', cookie = '' } = {}) {
	const headers = { 'User-Agent': ua };
	if (cookie) headers.Cookie = cookie;
	const res = await fetch(`${SITE}${path}`, { method, headers, redirect: 'manual' });
	await res.arrayBuffer();
	await sleep(700);
	return res.status;
}
async function admin(path, init = {}) {
	const headers = { ...(init.headers || {}), Cookie: ADMIN_COOKIE, 'User-Agent': BROWSER };
	return fetch(`${SITE}${path}`, { ...init, headers, redirect: 'manual' });
}
async function settingsHtml() {
	const res = await admin('/wp-admin/options-general.php?page=chat-radar-ai-crawler-tracking');
	return { status: res.status, html: await res.text() };
}

// 1. Before a key is saved nothing is sent.
await mockReset();
await hit('/', GPTBOT);
let log = await mockLog();
check('no key saved: GPTBot hit sends nothing', log.length === 0, `${log.length} mock requests`);

// 2. Save the key through the real settings form.
let page = await settingsHtml();
check('settings page loads for admin', page.status === 200, `HTTP ${page.status}`);
check('settings page states the account requirement', page.html.includes('Requires a Chat Radar or Dental Mentions account'));
check('settings page shows Not connected before save', page.html.includes('Not connected'));
const formNonce = (page.html.match(/name="_wpnonce" value="([a-f0-9]+)"/) || [])[1];
const body = new URLSearchParams({
	action: 'crai_save_settings',
	_wpnonce: formNonce || '',
	_wp_http_referer: '/wp-admin/options-general.php?page=chat-radar-ai-crawler-tracking',
	crai_ingest_key: KEY,
});
const save = await admin('/wp-admin/admin-post.php', {
	method: 'POST',
	headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
	body: body.toString(),
});
check('saving the key redirects back to settings', save.status === 302 && (save.headers.get('location') || '').includes('chat-radar-ai-crawler-tracking'), `HTTP ${save.status}`);
await sleep(300);
log = await mockLog();
check('save triggers a status GET with the key', log.some((e) => e.route === 'status' && e.key_ok && e.host === 'localhost'));

page = await settingsHtml();
check('key is masked after save (last 4 shown, full key absent)', page.html.includes(KEY.slice(-4)) && !page.html.includes(KEY));
check('status pill reads Waiting for first event', page.html.includes('Waiting for first event'));

// 3. A crawler hit is sent with the right header and body.
await mockReset();
let status = await hit('/', GPTBOT);
let posts = await pluginPosts();
const first = posts[0];
check('GPTBot hit on / sends exactly one POST', posts.length === 1, `${posts.length} posts, page HTTP ${status}`);
if (first) {
	const b = first.body || {};
	check('POST carries X-ChatRadar-Key and JSON content type', first.key_ok && first.content_type.startsWith('application/json'));
	check('body.host is localhost (port stripped)', b.host === 'localhost', b.host);
	check('body.path is /', b.path === '/', b.path);
	check('body.ua is the full user agent', b.ua === GPTBOT);
	check('body.ip is a loopback IP', ['127.0.0.1', '::1'].includes(b.ip), b.ip);
	check('body.ts is ISO 8601 UTC', /^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/.test(b.ts || ''), b.ts);
	check('body.status is 200', b.status === 200, String(b.status));
	check('real hit has no test flag', !('test' in b));
	console.log(`      body: ${JSON.stringify(b)}`);
}

// 4. Path with query string, another crawler.
await mockReset();
await hit('/?p=1&utm=x', CLAUDEBOT);
posts = await pluginPosts();
check('ClaudeBot hit keeps the query string', posts.length >= 1 && posts[posts.length - 1].body.path.startsWith('/?p=1'), posts.length ? posts[posts.length - 1].body.path : 'none');

// 5. 404 status is captured.
await mockReset();
status = await hit('/no-such-page-crai/', GPTBOT);
posts = await pluginPosts();
check('404 page reports status 404', posts.length === 1 && posts[0].body.status === 404, `page HTTP ${status}, sent ${posts.length ? posts[0].body.status : 'none'}`);

// 6. robots.txt and sitemap XML are tracked.
await mockReset();
await hit('/robots.txt', GPTBOT);
await hit('/wp-sitemap.xml', GPTBOT);
posts = await pluginPosts();
const paths = posts.map((p) => p.body.path);
check('robots.txt and wp-sitemap.xml are tracked', paths.includes('/robots.txt') && paths.includes('/wp-sitemap.xml'), paths.join(', '));

// 7. HEAD requests are tracked.
await mockReset();
await hit('/', GPTBOT, { method: 'HEAD' });
posts = await pluginPosts();
check('HEAD request is tracked', posts.length === 1);

// 8. Things that must never send.
const negatives = [
	['normal browser UA', '/', BROWSER, {}],
	['logged-in admin with GPTBot UA', '/', GPTBOT, { cookie: ADMIN_COOKIE }],
	['/wp-json/ (REST)', '/wp-json/', GPTBOT, {}],
	['?rest_route= (REST)', '/?rest_route=/', GPTBOT, {}],
	['.css asset', '/wp-content/missing-crai.css', GPTBOT, {}],
	['.js asset', '/missing-crai.js?ver=1', GPTBOT, {}],
	['wp-login.php', '/wp-login.php', GPTBOT, {}],
	['wp-cron.php', '/wp-cron.php', GPTBOT, {}],
	['xmlrpc.php', '/xmlrpc.php', GPTBOT, {}],
	['preview query', '/?p=1&preview=true', GPTBOT, {}],
	['POST request', '/', GPTBOT, { method: 'POST' }],
];
for (const [label, path, ua, opts] of negatives) {
	await mockReset();
	await hit(path, ua, opts);
	posts = await pluginPosts();
	check(`not sent: ${label}`, posts.length === 0, `${posts.length} posts`);
}

// 9. The service's test agent is always matched (brand-neutral needle).
await mockReset();
await hit('/', VERIFY);
posts = await pluginPosts();
check('CrawlerTracking-Verify UA is tracked', posts.length === 1);

// 10. Send test event button (AJAX, nonce).
page = await settingsHtml();
const ajaxNonce = (page.html.match(/var craiAdmin = \{[^;]*?"nonce":"([a-f0-9]+)"/) || [])[1];
check('settings page localizes the AJAX nonce', !!ajaxNonce);
await mockReset();
const ajax = await admin('/wp-admin/admin-ajax.php', {
	method: 'POST',
	headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
	body: new URLSearchParams({ action: 'crai_send_test', nonce: ajaxNonce || '' }).toString(),
});
const ajaxJson = await ajax.json().catch(() => null);
check('test event AJAX succeeds', ajax.status === 200 && ajaxJson && ajaxJson.success === true, ajaxJson && ajaxJson.data ? ajaxJson.data.message : `HTTP ${ajax.status} ${JSON.stringify(ajaxJson)}`);
check('AJAX response returns the Connected pill', !!(ajaxJson && ajaxJson.data && ajaxJson.data.pillLabel === 'Connected'));
posts = await pluginPosts();
const testPost = posts.find((p) => p.body && p.body.test === true);
check('mock received test:true with the brand-neutral test UA', !!testPost && testPost.body.ua === 'CrawlerTracking-Verify/1.0 (+plugin test)', testPost ? JSON.stringify(testPost.body) : 'none');

const badNonce = await admin('/wp-admin/admin-ajax.php', {
	method: 'POST',
	headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
	body: new URLSearchParams({ action: 'crai_send_test', nonce: 'bad' }).toString(),
});
check('test event AJAX rejects a bad nonce', badNonce.status === 403, `HTTP ${badNonce.status}`);

// 11. Settings page shows Connected and the local hits table.
page = await settingsHtml();
check('settings page pill reads Connected', page.html.includes('crai-pill--ok') && page.html.includes('Connected'));
check('local hits table lists GPTBot', /<td>GPTBot<\/td>/.test(page.html));
check('View in dashboard link (https) is shown', page.html.includes('https://business.chatradar.ai/dashboard/settings?tab=crawler-tracking'));

// 12. Ingest host by brand: a status response moves events to the returned host.
const endpoint = () => wpEval('echo CRAI_Settings::ingest_base()');
const savedIngest = () => wpEval('$e=get_option("crai_endpoints"); echo is_array($e) && isset($e["ingest_base"]) ? $e["ingest_base"] : ""');
const refreshStatus = () => wpEval('CRAI_API::get_status(true)');

resetPluginState();
setFlag('no-ingest-constant', true);
check('default ingest host is ingest.chatradar.ai', endpoint() === 'https://ingest.chatradar.ai', endpoint());

await mockReset();
wpEval(`CRAI_Settings::save_key(${JSON.stringify(KEY)})`);
await mockConfig({ ingest_base: TLS_BASE });
refreshStatus();
check('status ingest_base is saved in crai_endpoints', savedIngest() === TLS_BASE, savedIngest());
check('saved host wins over the default', endpoint() === TLS_BASE, endpoint());
await hit('/', GPTBOT);
posts = await pluginPosts();
check('event goes to the host the status returned', posts.length === 1 && posts[0].listener === 'tls', posts.map((p) => p.listener).join(',') || 'none');
check('event on the moved host carries the key', posts.length === 1 && posts[0].key_ok);

await mockReset();
wp('cron', 'event', 'run', 'crai_refresh_bots');
const botsFetch = (await mockLog()).filter((e) => e.route === 'bots.json');
check('bots.json refresh uses the returned host', botsFetch.length === 1 && botsFetch[0].listener === 'tls', botsFetch.map((b) => b.listener).join(',') || 'none');

await mockReset();
await mockConfig({ ingest_base: 'http://localhost:8899' });
refreshStatus();
check('http ingest_base from status is ignored', savedIngest() === TLS_BASE, savedIngest());

setFlag('no-ingest-constant', false);
await mockReset();
await hit('/', GPTBOT);
posts = await pluginPosts();
check('CRAI_INGEST_BASE constant still beats the saved host', endpoint() === MOCK && posts.length === 1 && posts[0].listener === 'http', `${endpoint()} ${posts.map((p) => p.listener).join(',')}`);

resetPluginState();
await mockReset();
rmSync(MU_FIXTURE, { force: true });

const failed = results.filter((r) => !r.ok);
console.log(`\n${results.length - failed.length}/${results.length} checks passed`);
process.exit(failed.length ? 1 : 0);
