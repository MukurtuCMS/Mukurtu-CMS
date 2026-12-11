#!/usr/bin/env node
// Compares a before and an after results file from measure-pages.mjs or
// measure-server.sh, and prints Markdown tables of the medians.
//
// Usage: node compare.mjs <before.json> <after.json>

import { readFileSync } from 'node:fs';

const [beforeFile, afterFile] = process.argv.slice(2);
if (!beforeFile || !afterFile) {
  console.error('Usage: node compare.mjs <before.json> <after.json>');
  process.exit(2);
}
const before = JSON.parse(readFileSync(beforeFile, 'utf8'));
const after = JSON.parse(readFileSync(afterFile, 'utf8'));
if (before.kind !== after.kind) {
  console.error(`Can't compare a "${before.kind}" file with a "${after.kind}" file.`);
  process.exit(2);
}

const median = (values) => {
  const sorted = values.filter((v) => Number.isFinite(v)).sort((a, b) => a - b);
  if (!sorted.length) return NaN;
  const mid = Math.floor(sorted.length / 2);
  return sorted.length % 2 ? sorted[mid] : (sorted[mid - 1] + sorted[mid]) / 2;
};

// Groups successful results by identity and page, keeping the file's order.
const group = (data) => {
  const groups = new Map();
  for (const r of data.results) {
    if (r.error) continue;
    const key = `${r.identity}\t${r.page}`;
    if (!groups.has(key)) groups.set(key, []);
    groups.get(key).push(r);
  }
  return groups;
};

const kb = (bytes) => (Number.isFinite(bytes) ? `${Math.round(bytes / 1024)} KB` : 'n/a');
const ms = (value) => (Number.isFinite(value) ? `${Math.round(value)} ms` : 'n/a');
const change = (a, b) => {
  if (!Number.isFinite(a) || !Number.isFinite(b) || a === 0) return '';
  const pct = Math.round(((b - a) / a) * 100);
  return `${pct > 0 ? '+' : ''}${pct}%`;
};
// The cache results seen across the runs, such as "MISS, 4 HIT".
const cacheSummary = (values) => {
  const counts = {};
  for (const v of values) counts[v || '-'] = (counts[v || '-'] ?? 0) + 1;
  return Object.entries(counts).map(([v, n]) => (n > 1 ? `${n} ${v}` : v)).join(', ');
};

const beforeGroups = group(before);
const afterGroups = group(after);
const keys = [...new Set([...beforeGroups.keys(), ...afterGroups.keys()])];

console.log(`Before: ${before.label}, ${before.date}, ${before.baseUrl}`);
console.log(`After: ${after.label}, ${after.date}, ${after.baseUrl}`);
console.log(`Medians of ${before.runs} and ${after.runs} runs.${before.network ? ` Network: ${before.network}.` : ''}\n`);

if (before.kind === 'pages') {
  const metrics = [
    ['Total data', (r) => r.bytes.total, kb],
    ['Scripts', (r) => r.bytes.script, kb],
    ['Styles', (r) => r.bytes.style, kb],
    ['Images', (r) => r.bytes.image, kb],
    ['Fonts', (r) => r.bytes.font, kb],
    ['Media', (r) => r.bytes.media, kb],
    ['Requests', (r) => r.requests, (v) => (Number.isFinite(v) ? String(Math.round(v)) : 'n/a')],
    ['First byte', (r) => r.ttfbMs, ms],
    ['Main content shown (LCP)', (r) => r.lcpMs, ms],
  ];
  for (const key of keys) {
    const [identity, page] = key.split('\t');
    const b = beforeGroups.get(key) ?? [];
    const a = afterGroups.get(key) ?? [];
    console.log(`### ${page} (${identity})\n`);
    console.log('| Measure | Before | After | Change |');
    console.log('|---|---|---|---|');
    for (const [label, pick, format] of metrics) {
      const mb = median(b.map(pick));
      const ma = median(a.map(pick));
      console.log(`| ${label} | ${format(mb)} | ${format(ma)} | ${change(mb, ma)} |`);
    }
    console.log('');
  }
}
else {
  console.log('| Page | Visitor | First byte before | First byte after | Change | Page cache before | Page cache after | Dynamic cache before | Dynamic cache after |');
  console.log('|---|---|---|---|---|---|---|---|---|');
  for (const key of keys) {
    const [identity, page] = key.split('\t');
    const b = beforeGroups.get(key) ?? [];
    const a = afterGroups.get(key) ?? [];
    const mb = median(b.map((r) => r.ttfbMs));
    const ma = median(a.map((r) => r.ttfbMs));
    console.log(`| ${page} | ${identity} | ${ms(mb)} | ${ms(ma)} | ${change(mb, ma)} | ${cacheSummary(b.map((r) => r.pageCache))} | ${cacheSummary(a.map((r) => r.pageCache))} | ${cacheSummary(b.map((r) => r.dynamicCache))} | ${cacheSummary(a.map((r) => r.dynamicCache))} |`);
  }
}
