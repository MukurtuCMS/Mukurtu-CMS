#!/usr/bin/env node
// Summarizes a web server access log that records response time and
// Drupal's cache headers (see README.md for the log format to add).
//
// Usage: node summarize-log.mjs <access.log> [more logs...]
//
// Reads plain or gzipped logs. Counts page requests only: static files
// such as images, scripts and styles are skipped.

import { createReadStream } from 'node:fs';
import { PassThrough } from 'node:stream';
import { createGunzip } from 'node:zlib';
import { createInterface } from 'node:readline';

const files = process.argv.slice(2);
if (!files.length) {
  console.error('Usage: node summarize-log.mjs <access.log> [more logs...]');
  process.exit(2);
}

const STATIC = /\.(css|js|map|png|jpe?g|gif|webp|avif|svg|ico|woff2?|ttf|otf|mp3|mp4|webm|ogg|pdf|glb|gltf|txt|xml)(\?|$)/i;
const REQUEST = /"(GET|HEAD) (\S+) HTTP\/[\d.]+"\s+(\d{3})/;

const times = { all: [], pageCacheHit: [], pageCacheMiss: [], dynamicHit: [], dynamicMiss: [], noCache: [] };
const counts = { lines: 0, pages: 0, skipped: 0, withoutTiming: 0 };
const firstSeen = { start: null, end: null };

for (const file of files) {
  const input = createReadStream(file).pipe(file.endsWith('.gz') ? createGunzip() : new PassThrough());
  for await (const line of createInterface({ input })) {
    counts.lines++;
    const request = REQUEST.exec(line);
    if (!request) continue;
    const [, , path, status] = request;
    if (STATIC.test(path) || !status.startsWith('2')) {
      counts.skipped++;
      continue;
    }
    const rt = /\brt=([\d.]+)/.exec(line);
    if (!rt) {
      counts.withoutTiming++;
      continue;
    }
    // Apache's %D is microseconds; nginx's $request_time is seconds.
    const ms = rt[1].includes('.') ? Number(rt[1]) * 1000 : Number(rt[1]) / 1000;
    const pageCache = /\bdc=(\S*)/.exec(line)?.[1] ?? '';
    const dynamicCache = /\bddc=(\S*)/.exec(line)?.[1] ?? '';
    const when = /\[([^\]]+)\]/.exec(line)?.[1];
    if (when) {
      firstSeen.start ??= when;
      firstSeen.end = when;
    }

    counts.pages++;
    times.all.push(ms);
    if (pageCache === 'HIT') times.pageCacheHit.push(ms);
    else if (pageCache === 'MISS') times.pageCacheMiss.push(ms);
    else if (dynamicCache === 'HIT') times.dynamicHit.push(ms);
    else if (dynamicCache === 'MISS') times.dynamicMiss.push(ms);
    else times.noCache.push(ms);
  }
}

const percentile = (values, p) => {
  if (!values.length) return NaN;
  const sorted = [...values].sort((a, b) => a - b);
  return sorted[Math.min(sorted.length - 1, Math.floor((p / 100) * sorted.length))];
};
const fmt = (v) => (Number.isFinite(v) ? `${Math.round(v)} ms` : 'n/a');
const share = (n) => (counts.pages ? `${Math.round((n / counts.pages) * 100)}%` : 'n/a');

console.log(`Logs: ${files.join(', ')}`);
console.log(`Period: ${firstSeen.start ?? '?'} to ${firstSeen.end ?? '?'}`);
console.log(`Page requests counted: ${counts.pages} (skipped ${counts.skipped} static files, errors and redirects; ${counts.withoutTiming} lines had no rt= field)\n`);
console.log('| Served from | Requests | Share | Median | 90th percentile |');
console.log('|---|---|---|---|---|');
const rows = [
  ['All pages', times.all],
  ['Page cache (anonymous, cached)', times.pageCacheHit],
  ['Page cache miss (anonymous, built)', times.pageCacheMiss],
  ['Dynamic cache hit (signed in, cached)', times.dynamicHit],
  ['Dynamic cache miss (signed in, built)', times.dynamicMiss],
  ['Not cacheable or no header', times.noCache],
];
for (const [label, values] of rows) {
  console.log(`| ${label} | ${values.length} | ${share(values.length)} | ${fmt(percentile(values, 50))} | ${fmt(percentile(values, 90))} |`);
}
