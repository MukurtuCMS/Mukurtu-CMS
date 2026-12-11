#!/usr/bin/env bash
# Measures server response time and Drupal's cache results for each page.
#
# Usage:
#   ./measure-server.sh --base-url https://example.org --label before
#     [--pages pages.txt] [--runs 5] [--out file] [--insecure]
#
# Set MEASURE_LOGIN_URL_1 and MEASURE_LOGIN_URL_2 to one-time login links
# (drush uli) for two test accounts with the same memberships, to measure
# signed-in visits too. The second account shows whether a page built for
# the first is reused. Session cookies are kept in temporary files that are
# deleted when the script ends.

set -euo pipefail

pages_file=pages.txt
runs=5
insecure=()
base_url=''
label=''
out=''

while [[ $# -gt 0 ]]; do
  case "$1" in
    --base-url) base_url="${2%/}"; shift 2 ;;
    --label) label="$2"; shift 2 ;;
    --pages) pages_file="$2"; shift 2 ;;
    --runs) runs="$2"; shift 2 ;;
    --out) out="$2"; shift 2 ;;
    --insecure) insecure=(--insecure); shift ;;
    *) echo "Unknown option: $1" >&2; exit 2 ;;
  esac
done

if [[ -z "$base_url" || -z "$label" ]]; then
  echo "Usage: $0 --base-url <url> --label <before|after> [--pages pages.txt] [--runs 5] [--out file] [--insecure]" >&2
  exit 2
fi
out="${out:-server-$label-$(date +%Y%m%d%H%M).json}"

jars=()
cleanup() { [[ ${#jars[@]} -gt 0 ]] && rm -f "${jars[@]}"; return 0; }
trap cleanup EXIT

# Signs in with a one-time login link and prints the cookie jar's path.
sign_in() {
  local login_url="$1" jar
  jar="$(mktemp)"
  jars+=("$jar")
  curl -s -L ${insecure[@]+"${insecure[@]}"} -c "$jar" -b "$jar" -o /dev/null "$login_url"
  local landed
  landed="$(curl -s -L ${insecure[@]+"${insecure[@]}"} -b "$jar" -o /dev/null -w '%{url_effective}' "$base_url/user")"
  if [[ "$landed" == */user/login* ]]; then
    echo "Signing in with $2 failed. One-time links work once and expire; generate a new one with drush uli." >&2
    exit 1
  fi
  echo "$jar"
}

identities=(anonymous)
if [[ -n "${MEASURE_LOGIN_URL_1:-}" ]]; then
  jar1="$(sign_in "$MEASURE_LOGIN_URL_1" MEASURE_LOGIN_URL_1)"
  jars+=("$jar1")
  identities+=(user-1)
fi
if [[ -n "${MEASURE_LOGIN_URL_2:-}" ]]; then
  jar2="$(sign_in "$MEASURE_LOGIN_URL_2" MEASURE_LOGIN_URL_2)"
  jars+=("$jar2")
  identities+=(user-2)
fi

# Reads the response headers curl saved and prints one header's value.
# Prints nothing when the header is missing.
header() { { grep -i "^$1:" "$2" || true; } | tail -1 | cut -d: -f2- | tr -d ' \r'; }

headers_file="$(mktemp)"
jars+=("$headers_file")
results=()

for identity in "${identities[@]}"; do
  cookie=()
  case "$identity" in
    user-1) cookie=(-b "$jar1") ;;
    user-2) cookie=(-b "$jar2") ;;
  esac
  while read -r name path _; do
    [[ -z "$name" || "$name" == \#* ]] && continue
    for ((run = 1; run <= runs; run++)); do
      metrics="$(curl -s --compressed ${insecure[@]+"${insecure[@]}"} ${cookie[@]+"${cookie[@]}"} -D "$headers_file" -o /dev/null \
        -w '%{http_code} %{time_starttransfer} %{time_total} %{size_download}' "$base_url$path")"
      read -r status ttfb total size <<< "$metrics"
      page_cache="$(header x-drupal-cache "$headers_file")"
      dynamic_cache="$(header x-drupal-dynamic-cache "$headers_file")"
      cdn_cache="$(header x-cache "$headers_file")"
      ttfb_ms="$(awk -v t="$ttfb" 'BEGIN { printf "%d", t * 1000 }')"
      total_ms="$(awk -v t="$total" 'BEGIN { printf "%d", t * 1000 }')"
      echo "$identity $name run $run: HTTP $status, ${ttfb_ms} ms to first byte, page cache ${page_cache:--}, dynamic cache ${dynamic_cache:--}"
      if [[ "$status" -ge 300 ]]; then
        echo "  Warning: HTTP $status. Use the page's final address (its alias, not /node/ID) and a page this visitor can see." >&2
      fi
      results+=("{\"identity\":\"$identity\",\"page\":\"$name\",\"path\":\"$path\",\"run\":$run,\"status\":$status,\"ttfbMs\":$ttfb_ms,\"totalMs\":$total_ms,\"bytes\":$size,\"pageCache\":\"$page_cache\",\"dynamicCache\":\"$dynamic_cache\",\"cdnCache\":\"$cdn_cache\"}")
    done
  done < "$pages_file"
done

{
  printf '{"kind":"server","label":"%s","baseUrl":"%s","runs":%d,"date":"%s","results":[\n' \
    "$label" "$base_url" "$runs" "$(date -u +%Y-%m-%dT%H:%M:%SZ)"
  ( IFS=$',\n'; printf '%s' "${results[*]}" ) | sed 's/},{/},\n{/g'
  printf '\n]}\n'
} > "$out"
echo
echo "Saved $out"
