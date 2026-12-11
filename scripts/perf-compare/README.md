# Before and after performance measurements

These scripts measure a Mukurtu site before and after an update, so you can compare the two. They were written for the "Performance for remote and low-bandwidth users" milestone (#2911), but work for any update.

They measure three things:

| Script | What it measures | Run it |
|---|---|---|
| `measure-pages.mjs` | What each page downloads in a real browser on a slow mobile connection: data by type (scripts, styles, images, fonts, media), number of requests, and how long until the main content shows. | From any computer, before and after. |
| `measure-server.sh` | How long the server takes to answer, and whether Drupal served the page from its caches, for anonymous and signed-in visitors. | From any computer, before and after. |
| `summarize-log.mjs` | Response times and cache use for real visitors, from the web server's access log. | On a copy of the logs, for a week before and a week after. |

`compare.mjs` turns two result files into tables.

The scripts only read pages. They make a few hundred requests in total, spread over several minutes.

## What you need

- Node.js 20 or later, `curl` and `bash`, on the computer that runs the scripts.
- Drush on the site, to create one-time login links.
- Access to the web server's access logs, for the real-traffic comparison.

Install the browser the page script uses, once:

```bash
cd scripts/perf-compare
npm install
npx playwright install chromium
```

## A week before the update

### 1. Record response times and cache headers in the access log

Access logs don't record how long a request took, or whether Drupal served it from its cache, unless you add those fields. Add them now, so you have a full week of "before" traffic.

**Apache:** add a log format and use it for the site:

```apache
LogFormat "%h %l %u %t \"%r\" %>s %b \"%{Referer}i\" \"%{User-Agent}i\" rt=%D dc=%{X-Drupal-Cache}o ddc=%{X-Drupal-Dynamic-Cache}o" mukurtu_perf
CustomLog ${APACHE_LOG_DIR}/access.log mukurtu_perf
```

**nginx (with PHP-FPM):**

```nginx
log_format mukurtu_perf '$remote_addr - $remote_user [$time_local] "$request" $status $body_bytes_sent '
                        '"$http_referer" "$http_user_agent" rt=$request_time '
                        'dc=$upstream_http_x_drupal_cache ddc=$upstream_http_x_drupal_dynamic_cache';
access_log /var/log/nginx/access.log mukurtu_perf;
```

Reload the web server after the change. The fields go at the end of each line, so tools that read the standard format keep working.

If the site is behind an AWS load balancer or CloudFront, use the web server's own logs on the instance. The load balancer's logs don't include Drupal's cache headers.

### 2. Create two test accounts

Create two ordinary accounts, for example `perftest1` and `perftest2`, and give them **the same** community and protocol memberships, typical of a signed-in member. Don't use an administrator: administrators skip access checks, which hides some of what changed.

The second account shows whether a page built for the first is reused for others with the same memberships.

### 3. List the pages to measure

Copy `pages.example.txt` to `pages.txt` and replace the example paths with real pages from the site:

- Use each page's final address, such as `/digital-heritage/river-songs`, not `/node/123`. A redirect is reported as a warning.
- Choose pages anonymous visitors can see.
- Include an item with audio or video, an item with a 3D model if the site has any, a large collection, and a page with a map.

Use the same `pages.txt` for every run.

## Measuring

Do this once before the update and once after. Use the same computer and network both times, and try to measure at a similar time of day.

### 1. Warm the caches

After a deploy or cache clear, the first visit to each page is slow. Visit every page once, and discard the result:

```bash
./measure-server.sh --base-url https://example.org --label warmup --runs 1
```

### 2. Create one-time login links

Each link works once and expires after 24 hours, so create three new links for each round:

```bash
drush uli --name=perftest1 --no-browser --uri=https://example.org   # for the server script
drush uli --name=perftest2 --no-browser --uri=https://example.org   # for the server script
drush uli --name=perftest1 --no-browser --uri=https://example.org   # for the page script
```

Treat these links like passwords: anyone with one can sign in as that account until it's used. The scripts keep the signed-in session only while they run and don't save it.

### 3. Run both scripts

```bash
MEASURE_LOGIN_URL_1='<first link>' MEASURE_LOGIN_URL_2='<second link>' \
  ./measure-server.sh --base-url https://example.org --label before --runs 10

MEASURE_LOGIN_URL='<third link>' \
  node measure-pages.mjs --base-url https://example.org --label before --runs 5
```

Use `--label after` for the second round. Each script saves a dated results file, such as `server-before-202612151030.json`. Keep these files; they are the record.

Options for both scripts:

| Option | Default | Meaning |
|---|---|---|
| `--pages` | `pages.txt` | The list of pages. |
| `--runs` | `5` | How many times to load each page. Results use the median. |
| `--out` | dated file name | Where to save the results. |
| `--insecure` | off | Accept a self-signed certificate. For test sites only. |

`measure-pages.mjs` also takes `--network none` to measure without slowing the connection. The default, `slow4g`, is a 150 ms round trip at 1.6 Mbps, similar to mobile data in a remote area.

## After the update

1. Deploy and run the database updates (`drush updb`), then `drush cr`.
2. Warm the caches, create new login links, and run both scripts with `--label after`, as above.
3. Compare:

```bash
node compare.mjs server-before-<date>.json server-after-<date>.json > server-comparison.md
node compare.mjs pages-before-<date>.json pages-after-<date>.json > pages-comparison.md
```

4. A week after the update, summarize a week of logs from before and a week from after:

```bash
node summarize-log.mjs access.log-before-week*.gz > log-before.md
node summarize-log.mjs access.log-after-week*.gz > log-after.md
```

## Reading the results

- **Cache columns:** `HIT` means Drupal served a stored copy. For anonymous visitors, look at the page cache. For signed-in visitors, look at the dynamic cache: after the update, more signed-in pages should show `HIT`, including the second test account's first visit.
- **Small server times are noisy.** A change of a few milliseconds isn't meaningful. Use 10 runs for the server script, and look at differences of tens of milliseconds or more.
- **The page script starts each run with an empty browser cache**, like a first visit. It doesn't scroll or press play, so media, maps and 3D models below the fold count only if they download without being used.
- **Content changes between rounds affect results.** Measure soon before and soon after the update.
