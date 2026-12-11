#!/usr/bin/env node
// Measures what each page downloads in a real browser, and how long it
// takes, on a throttled connection.
//
// Usage:
//   node measure-pages.mjs --base-url https://example.org --label before
//     [--pages pages.txt] [--runs 5] [--network slow4g|none] [--out file]
//     [--insecure]
//
// Set MEASURE_LOGIN_URL to a one-time login link (drush uli) to measure
// signed-in visits too. The session stays in memory and is never written.

import { chromium } from 'playwright';
import { readFileSync, writeFileSync } from 'node:fs';

const NETWORKS = {
  // Lighthouse's "slow 4G": 150 ms round trip, 1.6 Mbps down, 750 Kbps up.
  slow4g: { latency: 150, downloadThroughput: (1.6 * 1024 * 1024) / 8, uploadThroughput: (750 * 1024) / 8 },
  none: null,
};

// Chrome's resource types, grouped the way the results report them.
const TYPE_GROUPS = {
  Document: 'document',
  Script: 'script',
  Stylesheet: 'style',
  Image: 'image',
  Font: 'font',
  Media: 'media',
};

function parseArgs(argv) {
  const args = { pages: 'pages.txt', runs: 5, network: 'slow4g', insecure: false };
  for (let i = 0; i < argv.length; i++) {
    const key = argv[i].replace(/^--/, '');
    if (key === 'insecure') {
      args.insecure = true;
      continue;
    }
    args[key.replace(/-([a-z])/g, (_, c) => c.toUpperCase())] = argv[++i];
  }
  if (!args.baseUrl || !args.label) {
    console.error('Usage: node measure-pages.mjs --base-url <url> --label <before|after> [--pages pages.txt] [--runs 5] [--network slow4g|none] [--out file] [--insecure]');
    process.exit(2);
  }
  if (!(args.network in NETWORKS)) {
    console.error(`Unknown --network "${args.network}". Use: ${Object.keys(NETWORKS).join(', ')}`);
    process.exit(2);
  }
  args.runs = Number(args.runs);
  args.baseUrl = args.baseUrl.replace(/\/$/, '');
  args.out ??= `pages-${args.label}-${new Date().toISOString().slice(0, 16).replace(/[:T]/g, '')}.json`;
  return args;
}

export function readPages(file) {
  return readFileSync(file, 'utf8')
    .split('\n')
    .map((line) => line.trim())
    .filter((line) => line && !line.startsWith('#'))
    .map((line) => {
      const [name, path] = line.split(/\s+/);
      return { name, path };
    });
}

async function signIn(browser, args) {
  const context = await browser.newContext({ ignoreHTTPSErrors: args.insecure });
  const page = await context.newPage();
  await page.goto(process.env.MEASURE_LOGIN_URL, { timeout: 120000 });
  await page.goto(`${args.baseUrl}/user`, { timeout: 120000 });
  if (new URL(page.url()).pathname.endsWith('/user/login')) {
    throw new Error('Signing in with MEASURE_LOGIN_URL failed. One-time links work once and expire; generate a new one with drush uli.');
  }
  const state = await context.storageState();
  await context.close();
  return state;
}

async function measure(browser, args, url, storageState) {
  // A new context each run: an empty browser cache, like a first visit.
  const context = await browser.newContext({ ignoreHTTPSErrors: args.insecure, storageState });
  const page = await context.newPage();
  await page.addInitScript(() => {
    window.__lcp = 0;
    new PerformanceObserver((list) => {
      for (const entry of list.getEntries()) window.__lcp = entry.startTime;
    }).observe({ type: 'largest-contentful-paint', buffered: true });
  });

  const cdp = await context.newCDPSession(page);
  await cdp.send('Network.enable');
  const network = NETWORKS[args.network];
  if (network) {
    await cdp.send('Network.emulateNetworkConditions', { offline: false, ...network });
  }

  const requests = new Map();
  const entry = (id) => {
    if (!requests.has(id)) requests.set(id, { type: 'other', received: 0, finished: 0 });
    return requests.get(id);
  };
  cdp.on('Network.responseReceived', (e) => {
    entry(e.requestId).type = TYPE_GROUPS[e.type] ?? 'other';
  });
  // Media is often streamed and cancelled, so it may never finish: count
  // what arrived as well as what finished.
  cdp.on('Network.dataReceived', (e) => {
    entry(e.requestId).received += e.encodedDataLength;
  });
  cdp.on('Network.loadingFinished', (e) => {
    entry(e.requestId).finished = e.encodedDataLength;
  });

  const response = await page.goto(url, { waitUntil: 'load', timeout: 180000 });
  // Let lazy and deferred requests that start without scrolling finish.
  await page.waitForLoadState('networkidle', { timeout: 20000 }).catch(() => {});

  const timing = await page.evaluate(() => {
    const nav = performance.getEntriesByType('navigation')[0];
    return { ttfb: nav.responseStart, load: nav.loadEventEnd, lcp: window.__lcp };
  });

  const bytes = { total: 0, document: 0, script: 0, style: 0, image: 0, font: 0, media: 0, other: 0 };
  for (const r of requests.values()) {
    const size = Math.max(r.received, r.finished);
    bytes[r.type] += size;
    bytes.total += size;
  }

  const result = {
    status: response?.status() ?? 0,
    finalPath: new URL(page.url()).pathname,
    requests: requests.size,
    ttfbMs: Math.round(timing.ttfb),
    lcpMs: Math.round(timing.lcp),
    loadMs: Math.round(timing.load),
    bytes,
  };
  await context.close();
  return result;
}

async function main() {
  const args = parseArgs(process.argv.slice(2));
  const pages = readPages(args.pages);
  const browser = await chromium.launch();

  const identities = [{ name: 'anonymous', state: undefined }];
  if (process.env.MEASURE_LOGIN_URL) {
    identities.push({ name: 'signed-in', state: await signIn(browser, args) });
  }

  const results = [];
  for (const identity of identities) {
    for (const { name, path } of pages) {
      const url = args.baseUrl + path;
      for (let run = 1; run <= args.runs; run++) {
        try {
          const r = await measure(browser, args, url, identity.state);
          results.push({ identity: identity.name, page: name, path, run, ...r });
          console.log(`${identity.name} ${name} run ${run}: ${(r.bytes.total / 1024).toFixed(0)} KB, ${r.requests} requests, LCP ${r.lcpMs} ms`);
          if (r.status >= 400 || r.finalPath !== new URL(url).pathname) {
            console.warn(`  Warning: got HTTP ${r.status} at ${r.finalPath}. Check the path in the pages file.`);
          }
        }
        catch (e) {
          console.warn(`${identity.name} ${name} run ${run} failed: ${e.message}`);
          results.push({ identity: identity.name, page: name, path, run, error: e.message });
        }
      }
    }
  }
  await browser.close();

  writeFileSync(args.out, JSON.stringify({
    kind: 'pages',
    label: args.label,
    baseUrl: args.baseUrl,
    network: args.network,
    runs: args.runs,
    date: new Date().toISOString(),
    results,
  }, null, 2));
  console.log(`\nSaved ${args.out}`);
}

main().catch((e) => {
  console.error(e.message);
  process.exit(1);
});
