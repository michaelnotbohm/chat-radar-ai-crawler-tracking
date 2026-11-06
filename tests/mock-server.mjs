#!/usr/bin/env node
// Local mock of the Chat Radar ingest Worker and app status endpoint, for
// end-to-end testing against a local WordPress site. Never talks to the
// network beyond localhost.
//
//   MOCK_KEY=crt_... MOCK_HOST=localhost MOCK_LOG=/path/log.jsonl \
//   MOCK_BRAND="Chat Radar" MOCK_TLS_CERT=cert.pem MOCK_TLS_KEY=key.pem \
//   node tests/mock-server.mjs [port]
//
// With the two TLS variables set, the same routes are also served over https
// on MOCK_TLS_PORT (default 8900), so tests can prove traffic moves to an
// https host returned by the service. Each log entry records its listener.
//
// Point the test site at it in wp-config.php:
//   define( 'CRAI_INGEST_BASE', 'http://localhost:8899' );
//   define( 'CRAI_API_BASE', 'http://localhost:8899' );
//
// Routes:
//   GET  /bots.json                               bot list
//   POST /plugin                                  event (401 bad key, 403 other host)
//   GET  /api/crawler-tracking/plugin/status      status (pending until a test event)
//   POST /api/crawler-tracking/plugin/claim       claim token -> key, single use
//   GET  /__log                                   everything received so far
//   POST /__reset                                 clear log, state and config
//   POST /__config                                set config, e.g. {"ingest_base":"https://localhost:8900"}

import { createServer } from 'node:http';
import { createServer as createTlsServer } from 'node:https';
import { appendFileSync, readFileSync } from 'node:fs';

const port = Number(process.argv[2] || process.env.MOCK_PORT || 8899);
const validKey = process.env.MOCK_KEY || '';
const coveredHost = (process.env.MOCK_HOST || 'localhost').toLowerCase();
const logFile = process.env.MOCK_LOG || '';
const brandName = process.env.MOCK_BRAND || 'Chat Radar';
const tlsPort = Number(process.env.MOCK_TLS_PORT || 8900);

const defaultConfig = () => ({
	ingest_base: null,
	brand_name: brandName,
	status: null,
	claim_mode: 'ok', // ok | 500 | drop (connection reset)
	claim_host: coveredHost,
	claim_ingest_base: null,
});

// Survives /__reset on purpose: a claim token stays used.
const usedTokens = new Set();

let received = [];
let lastTestAt = null;
let lastVisitAt = null;
let config = defaultConfig();

const bots = {
	version: '2026-11-04.1',
	test_user_agent: 'CrawlerTracking-Verify/1.0',
	test_needles: ['crawlertracking-verify', 'chatradar-verify'],
	bots: [
		['chatgpt-user', 'ChatGPT-User', 'user_fetch'],
		['claude-user', 'Claude-User', 'user_fetch'],
		['perplexity-user', 'Perplexity-User', 'user_fetch'],
		['oai-searchbot', 'OAI-SearchBot', 'search'],
		['perplexitybot', 'PerplexityBot', 'search'],
		['claudebot', 'ClaudeBot', 'training'],
		['gptbot', 'GPTBot', 'training'],
		['mocktestbot', 'MockTestBot', 'training'],
	].map(([needle, ua_token, category]) => ({ needle, ua_token, name: ua_token, category })),
	logpush_filter: { where: { or: [] } },
};

function record(entry) {
	const line = { at: new Date().toISOString(), ...entry };
	received.push(line);
	if (logFile) {
		appendFileSync(logFile, `${JSON.stringify(line)}\n`);
	}
	console.log(JSON.stringify(line));
}

function send(res, code, body) {
	res.writeHead(code, { 'Content-Type': 'application/json' });
	res.end(JSON.stringify(body));
}

const handler = (listener) => (req, res) => {
	const url = new URL(req.url, `http://localhost:${port}`);
	let raw = '';
	req.on('data', (chunk) => {
		raw += chunk;
	});
	req.on('end', () => {
		const key = req.headers['x-chatradar-key'] || '';

		if (req.method === 'GET' && url.pathname === '/bots.json') {
			record({ route: 'bots.json', listener, method: 'GET', ua: req.headers['user-agent'] || '' });
			return send(res, 200, bots);
		}

		if (req.method === 'POST' && url.pathname === '/plugin') {
			let body = null;
			try {
				body = JSON.parse(raw);
			} catch {
				body = { unparsed: raw };
			}
			record({
				route: 'plugin',
				listener,
				method: 'POST',
				key_ok: key === validKey,
				content_type: req.headers['content-type'] || '',
				request_ua: req.headers['user-agent'] || '',
				body,
			});
			if (key !== validKey) {
				return send(res, 401, { ok: false, error: 'invalid_key' });
			}
			if (!body || String(body.host || '').toLowerCase() !== coveredHost) {
				return send(res, 403, { ok: false, error: 'host_not_covered' });
			}
			if (body.test === true) {
				lastTestAt = new Date().toISOString();
			} else {
				lastVisitAt = new Date().toISOString();
			}
			return send(res, 200, { ok: true, recorded: true });
		}

		if (req.method === 'GET' && url.pathname === '/api/crawler-tracking/plugin/status') {
			const host = (url.searchParams.get('host') || '').toLowerCase();
			record({ route: 'status', listener, method: 'GET', key_ok: key === validKey, host });
			if (key !== validKey) {
				return send(res, 401, { ok: false, error: 'invalid_key' });
			}
			if (host !== coveredHost) {
				return send(res, 403, { ok: false, error: 'host_not_covered' });
			}
			return send(res, 200, {
				ok: true,
				hostname: host,
				method: 'wordpress_plugin',
				status: lastTestAt ? 'verified' : 'pending',
				last_test_at: lastTestAt,
				last_visit_at: lastVisitAt,
				brand_name: config.brand_name,
				brand_url: 'https://chatradar.ai',
				support_email: 'hello@chatradar.ai',
				dashboard_url: 'https://business.chatradar.ai/dashboard/settings?tab=crawler-tracking',
				...(config.ingest_base ? { ingest_base: config.ingest_base } : {}),
			});
		}

		if (req.method === 'POST' && url.pathname === '/api/crawler-tracking/plugin/claim') {
			let body = {};
			try {
				body = JSON.parse(raw);
			} catch {
				body = {};
			}
			record({ route: 'claim', listener, method: 'POST', content_type: req.headers['content-type'] || '', body });
			if (config.claim_mode === 'drop') {
				return req.socket.destroy();
			}
			if (config.claim_mode === '500') {
				return send(res, 500, { ok: false, error: 'server_error' });
			}
			const token = String(body.claim_token || '');
			if (!/^crc_[A-Za-z0-9_-]{43}$/.test(token) || token.startsWith('crc_invalid')) {
				return send(res, 400, { ok: false, error: 'invalid_claim' });
			}
			if (usedTokens.has(token)) {
				return send(res, 410, { ok: false, error: 'claim_used_or_expired' });
			}
			if (String(body.host || '') !== config.claim_host) {
				return send(res, 403, { ok: false, error: 'host_not_covered' });
			}
			usedTokens.add(token);
			return send(res, 200, {
				ok: true,
				ingest_key: validKey,
				hostname: config.claim_host,
				brand_name: config.brand_name,
				brand_url: 'https://chatradar.ai',
				support_email: 'hello@chatradar.ai',
				dashboard_url: 'https://business.chatradar.ai/dashboard/settings?tab=crawler-tracking',
				...(config.claim_ingest_base ? { ingest_base: config.claim_ingest_base } : {}),
			});
		}

		if (req.method === 'GET' && url.pathname === '/__log') {
			return send(res, 200, received);
		}
		if (req.method === 'POST' && url.pathname === '/__reset') {
			received = [];
			lastTestAt = null;
			lastVisitAt = null;
			config = defaultConfig();
			return send(res, 200, { ok: true });
		}
		if (req.method === 'POST' && url.pathname === '/__config') {
			config = { ...config, ...JSON.parse(raw || '{}') };
			return send(res, 200, config);
		}

		return send(res, 404, { ok: false, error: 'not_found' });
	});
};

createServer(handler('http')).listen(port, 'localhost', () => {
	console.log(`mock listening on http://localhost:${port} (covered host ${coveredHost})`);
});

if (process.env.MOCK_TLS_CERT && process.env.MOCK_TLS_KEY) {
	const tls = { cert: readFileSync(process.env.MOCK_TLS_CERT), key: readFileSync(process.env.MOCK_TLS_KEY) };
	createTlsServer(tls, handler('tls')).listen(tlsPort, 'localhost', () => {
		console.log(`mock listening on https://localhost:${tlsPort}`);
	});
}
