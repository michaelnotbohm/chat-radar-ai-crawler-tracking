#!/usr/bin/env node
// Write dist/plugin-bundle.json for the Chat Radar app.
//
//   node bin/bundle-for-app.mjs        (run bin/build-zip.sh first)
//
// Output shape:
//   {
//     "version": "1.0.0",
//     "files": { "chat-radar-ai-crawler-tracking/<relpath>": "<base64>", ... }
//   }
//
// The file list is read from the built zip itself, and each file's bytes come
// from the staged build directory the zip was made from, so the bundle holds
// exactly the zip's files. The app rebuilds the zip from these entries and
// adds chat-radar-ai-crawler-tracking/crai-config.json for the account.
//
// No dependencies: Node built-ins only.

import { readFileSync, writeFileSync, statSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const SLUG = 'chat-radar-ai-crawler-tracking';
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const dist = join(root, 'dist');

const main = readFileSync(join(root, `${SLUG}.php`), 'utf8');
const match = main.match(/^ \* Version:\s*([0-9][0-9.]*)\s*$/m);
if (!match) {
	console.error('Could not read Version from the plugin header.');
	process.exit(1);
}
const version = match[1];

const zipPath = join(dist, `${SLUG}-${version}.zip`);
try {
	statSync(zipPath);
} catch {
	console.error(`Missing ${zipPath}. Run bin/build-zip.sh first.`);
	process.exit(1);
}

const entries = execFileSync('unzip', ['-Z1', zipPath], { encoding: 'utf8' })
	.split('\n')
	.map((line) => line.trim())
	.filter((line) => line !== '' && !line.endsWith('/'))
	.sort();

if (entries.length === 0) {
	console.error('The zip is empty.');
	process.exit(1);
}

const files = {};
const manifest = createHash('sha256');
for (const entry of entries) {
	if (!entry.startsWith(`${SLUG}/`) || entry.includes('..')) {
		console.error(`Unexpected zip entry: ${entry}`);
		process.exit(1);
	}
	if (entry === `${SLUG}/crai-config.json`) {
		console.error('crai-config.json must never be in the distributable zip.');
		process.exit(1);
	}
	const bytes = readFileSync(join(dist, 'build', entry));
	// Cross-check against the zip's own copy of the file.
	const fromZip = execFileSync('unzip', ['-p', zipPath, entry], { maxBuffer: 64 * 1024 * 1024 });
	if (!bytes.equals(fromZip)) {
		console.error(`Staged file differs from zip entry: ${entry}`);
		process.exit(1);
	}
	files[entry] = bytes.toString('base64');
	manifest.update(entry).update('\0').update(bytes).update('\0');
}

const outPath = join(dist, 'plugin-bundle.json');
writeFileSync(outPath, `${JSON.stringify({ version, files }, null, 2)}\n`);

console.log(`Wrote ${outPath}`);
console.log(`version ${version}, ${entries.length} files, content sha256 ${manifest.digest('hex')}`);
