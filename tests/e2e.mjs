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
import { randomBytes } from 'node:crypto';
import { copyFileSync, existsSync, rmSync, writeFileSync } from 'node:fs';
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
	wpEval('foreach(array("crai_ingest_key","crai_brand","crai_endpoints","crai_bots","crai_claim_state") as $o){delete_option($o);} delete_transient("crai_status"); delete_transient("crai_claim_backoff")');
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
check('default ingest host is ingest.crawlertracking.com', endpoint() === 'https://ingest.crawlertracking.com', endpoint());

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

// 13. Dashboard zip: claim token exchanged on activation.
const PLUGIN = 'chat-radar-ai-crawler-tracking';
const CONFIG = join(SITE_DIR, 'wp-content', 'plugins', PLUGIN, 'crai-config.json');
const newToken = () => `crc_${randomBytes(32).toString('base64url')}`;
const writeConfig = (claim_token, extra = {}) => writeFileSync(CONFIG, JSON.stringify({ hostname: 'localhost', claim_token, api_base: TLS_BASE, ingest_base: TLS_BASE, brand_name: 'Dental Mentions', ...extra }));
const savedKey = () => wpEval('echo (string) get_option("crai_ingest_key")');
const backoffSet = () => wpEval('echo get_transient("crai_claim_backoff") ? "yes" : "no"') === 'yes';
const clearBackoff = () => wpEval('delete_transient("crai_claim_backoff")');
const claims = async () => (await mockLog()).filter((e) => e.route === 'claim');
async function pluginsPage() {
	return (await admin('/wp-admin/plugins.php')).text();
}
async function pluginAction(action) {
	const html = await pluginsPage();
	const href = (html.match(new RegExp(`href="(plugins\\.php\\?action=${action}&amp;plugin=${PLUGIN}[^"]*)"`)) || [])[1];
	if (!href) return null;
	const res = await admin(`/wp-admin/${href.replaceAll('&amp;', '&')}`);
	await res.text();
	return res.headers.get('location') || '';
}
async function freshCase({ mock = {} } = {}) {
	await pluginAction('deactivate');
	resetPluginState();
	rmSync(CONFIG, { force: true });
	await mockReset();
	await mockConfig({ brand_name: 'Dental Mentions', ...mock });
}
async function activateClean(label) {
	const location = await pluginAction('activate');
	check(`${label}: activation completes without output or error`, !!location && location.includes('activate=true'), location || 'no link');
}
function claimNonce(html) {
	const form = (html.match(/name="action" value="crai_claim_retry"[\s\S]*?<\/form>/) || [])[0] || '';
	return (form.match(/name="_wpnonce" value="([a-f0-9]+)"/) || [])[1] || '';
}
const postClaimRetry = (nonce, cookie = ADMIN_COOKIE) => fetch(`${SITE}/wp-admin/admin-post.php`, {
	method: 'POST',
	redirect: 'manual',
	headers: { Cookie: cookie, 'User-Agent': BROWSER, 'Content-Type': 'application/x-www-form-urlencoded' },
	body: new URLSearchParams({ action: 'crai_claim_retry', _wpnonce: nonce }).toString(),
});

// Success path.
await freshCase({ mock: { claim_ingest_base: TLS_BASE } });
let token = newToken();
writeConfig(token);
await activateClean('success');
let claimLog = await claims();
check('success: exactly one claim sent, to the constant base', claimLog.length === 1 && claimLog[0].listener === 'http', claimLog.map((c) => c.listener).join(','));
check('success: claim body is the token and the lowercase host', claimLog[0]?.body?.claim_token === token && claimLog[0]?.body?.host === 'localhost' && Object.keys(claimLog[0]?.body || {}).length === 2);
check('success: key from the response is saved', savedKey() === KEY);
const keyAutoload = wpEval('global $wpdb; echo $wpdb->get_var("SELECT autoload FROM {$wpdb->options} WHERE option_name=\'crai_ingest_key\'")');
check('success: key is not autoloaded', ['off', 'no'].includes(keyAutoload), keyAutoload);
check('success: config file deleted', !existsSync(CONFIG));
check('success: returned ingest_base saved', savedIngest() === TLS_BASE, savedIngest());
let notice = await pluginsPage();
check('success: Connected notice names the brand', notice.includes('Connected to Dental Mentions'));
check('success: Connected notice shows once', !(await pluginsPage()).includes('Connected to Dental Mentions'));
await mockReset();
await mockConfig({ brand_name: 'Dental Mentions' });
await hit('/', GPTBOT);
posts = await pluginPosts();
check('success: crawler hit is sent with the returned key', posts.length === 1 && posts[0].key_ok, `${posts.length} posts`);
page = await settingsHtml();
check('success: settings page shows the brand', page.html.includes('Dental Mentions — AI Crawler Tracking'));
check('success: no token or full key in the page', !page.html.includes(token) && !page.html.includes(KEY));

// Single use: the same token again gets 410.
await pluginAction('deactivate');
resetPluginState();
await mockReset();
writeConfig(token);
await activateClean('single-use');
claimLog = await claims();
check('single-use: second activation is sent and refused', claimLog.length === 1);
check('single-use: file deleted, no key', !existsSync(CONFIG) && savedKey() === '');
notice = await pluginsPage();
check('single-use: notice says to download a new zip or paste a key', notice.includes('already been used or has expired') && notice.includes('paste an ingest key'));

// 400 invalid claim.
await freshCase();
writeConfig(`crc_invalid${'x'.repeat(36)}`);
await activateClean('invalid claim');
check('invalid claim: file deleted, no key', !existsSync(CONFIG) && savedKey() === '' && (await claims()).length === 1);
check('invalid claim: notice shown', (await pluginsPage()).includes('already been used or has expired'));

// Wrong host: file kept, no retry, a pasted key clears it.
await freshCase({ mock: { claim_host: 'other.example' } });
token = newToken();
writeConfig(token, { hostname: 'other.example' });
await activateClean('wrong host');
check('wrong host: file kept, no key', existsSync(CONFIG) && savedKey() === '');
notice = await pluginsPage();
check('wrong host: notice says the zip was made for another site', notice.includes('made for another site') && notice.includes('other.example'));
check('wrong host: no automatic retry', (await claims()).length === 1 && !backoffSet());
page = await settingsHtml();
check('wrong host: key field is not pre-filled', !page.html.includes(token) && /id="crai_ingest_key"[\s\S]*?value=""/.test(page.html));
const saveForm = new URLSearchParams({
	action: 'crai_save_settings',
	_wpnonce: (page.html.match(/name="action" value="crai_save_settings"[\s\S]*?name="_wpnonce" value="([a-f0-9]+)"/) || [])[1] || '',
	crai_ingest_key: KEY,
});
await (await admin('/wp-admin/admin-post.php', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: saveForm.toString() })).text();
check('wrong host: pasting a key saves it and removes the file', savedKey() === KEY && !existsSync(CONFIG));
check('wrong host: no more notice after the key is saved', !(await pluginsPage()).includes('made for another site'));

// Network failure, then 5xx: file kept, backoff holds, Retry works.
await freshCase({ mock: { claim_mode: 'drop' } });
token = newToken();
writeConfig(token);
await activateClean('network failure');
check('network failure: file kept, no key, backoff set', existsSync(CONFIG) && savedKey() === '' && backoffSet());
notice = await pluginsPage();
check('network failure: notice has a Retry button with a nonce', notice.includes('could not reach Dental Mentions') && claimNonce(notice) !== '');
await pluginsPage();
await settingsHtml();
check('network failure: backoff stops retries on page loads', (await claims()).length === 1, `${(await claims()).length} claims`);
await hit('/', BROWSER);
await hit('/', GPTBOT);
check('network failure: front-end requests never claim or send', (await claims()).length === 1 && (await pluginPosts()).length === 0);

await mockConfig({ claim_mode: '500' });
clearBackoff();
await pluginsPage();
check('5xx: admin_init retries once the backoff has passed', (await claims()).length === 2);
check('5xx: file kept, no key, backoff set again', existsSync(CONFIG) && savedKey() === '' && backoffSet());
await pluginsPage();
check('5xx: backoff holds again', (await claims()).length === 2);

await mockConfig({ claim_mode: 'ok' });
const badRetry = await postClaimRetry('bad');
check('Retry rejects a bad nonce', badRetry.status === 403, `HTTP ${badRetry.status}`);
wpEval('if(!get_user_by("login","crai_sub")){wp_insert_user(array("user_login"=>"crai_sub","user_pass"=>wp_generate_password(),"user_email"=>"sub@example.test","role"=>"subscriber"));}');
const subCookie = wpEval('$u=get_user_by("login","crai_sub"); $e=time()+3600; echo AUTH_COOKIE."=".wp_generate_auth_cookie($u->ID,$e,"auth")."; ".LOGGED_IN_COOKIE."=".wp_generate_auth_cookie($u->ID,$e,"logged_in")');
const subRetry = await postClaimRetry('bad', subCookie);
check('Retry requires manage_options', subRetry.status === 403 && (await subRetry.text()).includes('do not have permission'), `HTTP ${subRetry.status}`);
check('rejected Retry requests send nothing', (await claims()).length === 2);
notice = await pluginsPage();
const retryRes = await postClaimRetry(claimNonce(notice));
check('Retry button redirects to settings', retryRes.status === 302, `HTTP ${retryRes.status}`);
check('Retry succeeds despite the backoff: key saved, file deleted', savedKey() === KEY && !existsSync(CONFIG) && (await claims()).length === 3);

// Automatic retry succeeds.
await freshCase({ mock: { claim_mode: 'drop' } });
writeConfig(newToken());
await activateClean('auto retry');
await mockConfig({ claim_mode: 'ok' });
clearBackoff();
await pluginsPage();
check('auto retry: a later admin_init connects the site', savedKey() === KEY && !existsSync(CONFIG) && (await claims()).length === 2);

// A key already saved: the file goes, no call.
await freshCase();
wpEval(`update_option("crai_ingest_key", ${JSON.stringify(KEY)}, false)`);
writeConfig(newToken());
await activateClean('key saved');
check('key saved: activation deletes the file without a claim', !existsSync(CONFIG) && (await claims()).length === 0);
writeConfig(newToken());
await pluginsPage();
check('key saved: an admin page load also deletes the file without a claim', !existsSync(CONFIG) && (await claims()).length === 0);

// Plugin already active, zip files replaced: nothing happens until a click.
await freshCase();
await pluginAction('activate');
writeConfig(newToken());
notice = await pluginsPage();
check('no activation: a page load does not claim', (await claims()).length === 0 && savedKey() === '');
check('no activation: Connect button offered', notice.includes('not connected yet') && claimNonce(notice) !== '');
await postClaimRetry(claimNonce(notice));
check('no activation: Connect claims and saves the key', savedKey() === KEY && (await claims()).length === 1);

// Files that must be rejected before any request.
for (const [label, write] of [
	['legacy file with a key', () => writeFileSync(CONFIG, JSON.stringify({ hostname: 'localhost', ingest_key: KEY, api_base: TLS_BASE }))],
	['malformed token', () => writeConfig('crc_short')],
	['file of 4KB or more', () => writeConfig(newToken(), { padding: 'x'.repeat(4096) })],
	['http ingest_base', () => writeConfig(newToken(), { ingest_base: 'http://localhost:8899' })],
]) {
	await freshCase();
	write();
	await activateClean(label);
	check(`rejected: ${label} sends no claim and saves no key`, (await claims()).length === 0 && savedKey() === '');
}

// Without the constant: the file's https base is used, an http base is not.
setFlag('no-api-constant', true);
await freshCase();
writeConfig(newToken(), { api_base: 'http://localhost:8899' });
await activateClean('http api_base');
check('http api_base without the constant: no claim, no key', (await claims()).length === 0 && savedKey() === '');

await freshCase({ mock: { claim_ingest_base: TLS_BASE } });
setFlag('no-ingest-constant', true);
writeConfig(newToken(), { ingest_base: 'https://ingest.example.test' });
await activateClean('https api_base');
claimLog = await claims();
check('https api_base without the constant: claim goes to the file base', claimLog.length === 1 && claimLog[0].listener === 'tls', claimLog.map((c) => c.listener).join(',') || 'none');
check('claim response ingest_base beats the file', savedKey() === KEY && savedIngest() === TLS_BASE, savedIngest());
await mockReset();
await hit('/', GPTBOT);
posts = await pluginPosts();
check('event goes to the host the claim returned', posts.length === 1 && posts[0].listener === 'tls' && posts[0].key_ok);

// Leave the site clean.
await freshCase();
setFlag('no-api-constant', false);
setFlag('no-ingest-constant', false);
await pluginAction('activate');
resetPluginState();
await mockReset();
rmSync(MU_FIXTURE, { force: true });

const failed = results.filter((r) => !r.ok);
console.log(`\n${results.length - failed.length}/${results.length} checks passed`);
process.exit(failed.length ? 1 : 0);
