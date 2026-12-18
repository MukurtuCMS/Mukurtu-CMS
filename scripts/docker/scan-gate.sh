#!/usr/bin/env bash
# Decides whether the image scan's findings stop the image from being pushed.
#
#   scan-gate.sh <trivy.json> <image>
#
# <trivy.json> is Trivy's JSON report on <image>, already limited to fixable HIGH and
# CRITICAL findings. Exits 1 if any finding blocks, 0 otherwise.
#
# Trivy reads Alpine's security database, which marks a package fixed as soon as Alpine
# fixes it, whatever architecture the fixed package has been built for. Alpine builds each
# architecture separately, and arm64 can be hours or days behind. The image build runs
# `apk upgrade`, so a fix built for this architecture is already installed: a finding
# Trivy still reports has no package to install yet. Blocking on it holds a release back
# while the image already on `latest` has the same finding (4.0.13, 2026-12-17).
#
# So a finding in an Alpine package blocks only if this architecture's package index has
# the fixed version. Otherwise it's a warning, and the daily watch keeps reporting it.
# Findings anywhere else, such as Composer packages, always block. If the package index
# can't be read, every finding blocks.
#
# SCAN_GATE_LOOKUP, for the tests: a command to use instead of asking the image. It reads
# "<package> <fixed version>" lines and prints "<package> <fixed version> <newest
# available or none> <apk version -t result>" lines.
set -euo pipefail

if [[ $# -ne 2 ]]; then
  echo "usage: $0 <trivy.json> <image>" >&2
  exit 2
fi
report="$1"
image="$2"

# Asks the image's own package manager, so the answer is for the image's architecture
# and Alpine release. apk version -t prints <, = or > for the first version against the
# second.
lookup_in_image() {
  docker run --rm -i --user 0 --entrypoint sh "$image" -c '
    apk update -q >/dev/null 2>&1 || exit 3
    while read -r pkg fixed; do
      found="$(apk search -x "$pkg" 2>/dev/null | head -n 1)"
      newest="${found#"$pkg"-}"
      if [ -z "$found" ] || [ "$newest" = "$found" ]; then
        echo "$pkg $fixed none ?"
      else
        echo "$pkg $fixed $newest $(apk version -t "$newest" "$fixed")"
      fi
    done'
}

# One line per finding: class, package, installed, fixed, ID, severity.
findings="$(jq -r '
  .Results[]? | .Class as $class | .Vulnerabilities[]?
  | select((.FixedVersion // "") != "")
  | [$class, .PkgName, .InstalledVersion, .FixedVersion, .VulnerabilityID, .Severity]
  | @tsv' "$report")"

if [[ -z "$findings" ]]; then
  echo "No fixable HIGH or CRITICAL findings."
  exit 0
fi

# Newest available version of each Alpine package with a finding, from this
# architecture's package index.
os_packages="$(awk -F'\t' '$1 == "os-pkgs" { print $2, $4 }' <<<"$findings" | sort -u)"
answers=""
lookup_ok=true
if [[ -n "$os_packages" ]]; then
  if [[ -n "${SCAN_GATE_LOOKUP:-}" ]]; then
    answers="$($SCAN_GATE_LOOKUP <<<"$os_packages")" || lookup_ok=false
  else
    answers="$(lookup_in_image <<<"$os_packages")" || lookup_ok=false
  fi
  if [[ "$lookup_ok" != true ]]; then
    echo "::error::Couldn't read the image's package index, so every finding blocks."
  fi
fi

# answer <package> <fixed version> <field>: field 3 is the newest available version,
# field 4 how it compares with the fixed version.
answer() {
  awk -v pkg="$1" -v fixed="$2" -v field="$3" '$1 == pkg && $2 == fixed { print $field; exit }' <<<"$answers"
}

blocking=0
waiting=0
while IFS=$'\t' read -r class pkg installed fixed id severity; do
  finding="$pkg $installed ($id, $severity): fixed in $fixed"
  if [[ "$class" == "os-pkgs" && "$lookup_ok" == true && "$(answer "$pkg" "$fixed" 4)" == "<" ]]; then
    echo "::warning::$finding, which Alpine hasn't built for this architecture yet (newest: $(answer "$pkg" "$fixed" 3)). Not blocking: the daily watch keeps reporting it."
    waiting=$((waiting + 1))
  else
    echo "::error::$finding."
    blocking=$((blocking + 1))
  fi
done <<<"$findings"

echo "$blocking blocking, $waiting waiting for Alpine to build the fix for this architecture."
[[ "$blocking" -eq 0 ]]
