#!/usr/bin/env bash
#
# Checks hook_update_N() numbering across the profile and its modules.
#
# Two rules, both of which have already caused real problems:
#
#   1. No number may repeat within a file. Drupal silently runs only one of a
#      duplicated pair, so the other never executes on any site.
#
#   2. Every number must be greater than that module's
#      hook_update_last_removed(). Numbers at or below it are never run:
#      update_get_update_list() only lists updates above a site's installed
#      schema version, and a fresh install is seeded at last_removed. A hook
#      numbered too low is dead code that looks live.
#
# A third checks the last_removed baselines themselves, and a fourth, on a
# release branch (4.0.x) only, refuses any hook_update_N() added since the
# branch's newest release tag. Each is explained where it runs below.
#
# See docs/update-hooks.md for the numbering scheme.
#
# Controlled by MUKURTU_LINT_STRICT: unset/0 = report only (exit 0),
# 1 = fail the build on any violation.
set -euo pipefail

cd "$(git rev-parse --show-toplevel)"

STRICT="${MUKURTU_LINT_STRICT:-0}"
EXIT_CODE=0

HOOK_PATTERN="^function [a-z_]+_update_[0-9]+\("
LAST_REMOVED_PATTERN="^function [a-z_]+_update_last_removed\("

# --- Self-test: prove the patterns match their own fixtures before trusting
# them against the real tree, mirroring multilingual-guardrails.sh. A pattern
# that silently matches nothing would make this lint report success forever.
self_test() {
  local pattern="$1" fixture="$2" label="$3"
  if ! printf '%s\n' "$fixture" | grep -Eq -e "$pattern"; then
    echo "FATAL: lint pattern for '$label' does not match its own fixture." >&2
    echo "  pattern: $pattern" >&2
    echo "  fixture: $fixture" >&2
    exit 1
  fi
}

self_test "$HOOK_PATTERN" "function mukurtu_core_update_40123(): void {" "hook_update_N declaration"
self_test "$LAST_REMOVED_PATTERN" "function mukurtu_core_update_last_removed(): int {" "hook_update_last_removed declaration"

# Every .install file in the profile, including the profile's own.
install_files() {
  find . -name '*.install' \
    -not -path './web/*' \
    -not -path './vendor/*' \
    -not -path './node_modules/*' \
    -not -path './*/tests/*' \
    | sort
}

report() {
  local message="$1"
  echo "$message"
  if [ "$STRICT" = "1" ]; then
    EXIT_CODE=1
  fi
}

echo "== Mukurtu update hook numbering =="
echo "(mode: $([ "$STRICT" = "1" ] && echo enforcing || echo warn-only))"
echo

DUPLICATE_VIOLATIONS=0
BASELINE_VIOLATIONS=0
CHECKED=0

while IFS= read -r file; do
  numbers=$(grep -oE "$HOOK_PATTERN" "$file" 2>/dev/null | grep -oE '_update_[0-9]+' | grep -oE '[0-9]+' || true)
  [ -z "$numbers" ] && continue
  CHECKED=$((CHECKED + 1))

  # Rule 1: no repeats within the file.
  dupes=$(printf '%s\n' "$numbers" | sort | uniq -d)
  if [ -n "$dupes" ]; then
    report "DUPLICATE numbers in $file:"
    printf '%s\n' "$dupes" | sed 's/^/    /'
    DUPLICATE_VIOLATIONS=$((DUPLICATE_VIOLATIONS + 1))
  fi

  # Rule 2: every number must exceed hook_update_last_removed(), when present.
  # The return value is read from the function body rather than assumed.
  last_removed=$(awk '
    /^function [a-z_]+_update_last_removed\(/ { inside = 1; next }
    inside && match($0, /return[[:space:]]+[0-9]+/) {
      s = substr($0, RSTART, RLENGTH); gsub(/[^0-9]/, "", s); print s; exit
    }
    inside && /^}/ { exit }
  ' "$file")

  if [ -n "$last_removed" ]; then
    while IFS= read -r n; do
      [ -z "$n" ] && continue
      if [ "$n" -le "$last_removed" ]; then
        report "DEAD HOOK in $file: _update_$n is not greater than last_removed ($last_removed), so it will never run"
        BASELINE_VIOLATIONS=$((BASELINE_VIOLATIONS + 1))
      fi
    done <<< "$numbers"
  fi
done < <(install_files)

# Rule 3: every hook_update_last_removed() is well formed.
#
# After the 4.0.1 strip there are no update hooks left, so rules 1 and 2 have
# nothing to check and stay silent until someone adds a hook. That is the
# intent, but it would leave this script reporting success while inspecting
# nothing at all, which is how a lint quietly stops being a lint. The baselines
# themselves are checkable, so they are checked: they are what every future
# hook number is measured against, and a malformed one would take rule 2 down
# with it.
BASELINE_COUNT=0

while IFS= read -r file; do
  declarations=$(grep -cE "$LAST_REMOVED_PATTERN" "$file" 2>/dev/null || true)
  [ "$declarations" = "0" ] && continue

  if [ "$declarations" -gt 1 ]; then
    report "DUPLICATE last_removed in $file: declared $declarations times, only one takes effect"
  fi

  value=$(awk '
    /^function [a-z_]+_update_last_removed\(/ { inside = 1; next }
    inside && match($0, /return[[:space:]]+[0-9]+/) {
      s = substr($0, RSTART, RLENGTH); gsub(/[^0-9]/, "", s); print s; exit
    }
    inside && /^}/ { exit }
  ' "$file")

  if [ -z "$value" ]; then
    report "UNREADABLE last_removed in $file: no integer return value found"
    continue
  fi
  if [ "$value" -le 0 ]; then
    report "INVALID last_removed in $file: $value is not a positive update number"
    continue
  fi

  BASELINE_COUNT=$((BASELINE_COUNT + 1))
done < <(install_files)

# Rule 4: a release branch (4.0.x, 4.1.x, ...) adds no hook_update_N().
#
# Release branches carry security and emergency fixes for the newest release,
# while main goes on numbering its own hooks. A number chosen on the branch can
# collide with, or sit above, hooks main has not released yet, and Drupal only
# runs hooks numbered above a site's schema version, so main's would never run.
# Post-update hooks are tracked by name and have no such problem. See
# docs/update-hooks.md.
#
# MUKURTU_RELEASE_BRANCH names the branch being checked: in CI, the pull
# request's base or the pushed branch. Unset or not a release branch: skipped.
RELEASE_BRANCH_PATTERN='^[0-9]+\.[0-9]+\.x$'
RELEASE_TAG_GLOB='[0-9]*.[0-9]*.[0-9]*'
self_test "$RELEASE_BRANCH_PATTERN" "4.0.x" "release branch name"

RELEASE_BRANCH="${MUKURTU_RELEASE_BRANCH:-}"
RELEASE_VIOLATIONS=0
if printf '%s' "$RELEASE_BRANCH" | grep -Eq -e "$RELEASE_BRANCH_PATTERN"; then
  # The newest release tag this commit contains, ignoring image revisions and
  # pre-releases.
  release_tag=$(git describe --tags --abbrev=0 --match "$RELEASE_TAG_GLOB" --exclude '*-*' HEAD 2>/dev/null || true)
  if [ -z "$release_tag" ]; then
    report "NO RELEASE TAG: $RELEASE_BRANCH is a release branch, but no release tag is reachable from HEAD, so new update hooks can't be found. Fetch the history and tags (actions/checkout fetch-depth: 0)."
    RELEASE_VIOLATIONS=$((RELEASE_VIOLATIONS + 1))
  else
    hook_names() {
      grep -ohE "$HOOK_PATTERN" "$@" 2>/dev/null | grep -oE '[a-z_]+_update_[0-9]+' | sort -u || true
    }
    current=$(install_files | while IFS= read -r f; do hook_names "$f"; done | sort -u)
    released=$(git ls-tree -r --name-only "$release_tag" \
      | grep -E '\.install$' | grep -vE '^(web|vendor|node_modules)/|/tests/' \
      | while IFS= read -r f; do git show "$release_tag:$f" | grep -oE "$HOOK_PATTERN" | grep -oE '[a-z_]+_update_[0-9]+' || true; done \
      | sort -u)
    added=$(comm -23 <(printf '%s\n' "$current" | sed '/^$/d') <(printf '%s\n' "$released" | sed '/^$/d'))
    if [ -n "$added" ]; then
      report "RELEASE BRANCH $RELEASE_BRANCH adds hook_update_N() since $release_tag (use hook_post_update_NAME() instead):"
      printf '%s\n' "$added" | sed 's/^/    /'
      RELEASE_VIOLATIONS=$((RELEASE_VIOLATIONS + 1))
    fi
  fi
fi

echo "Checked $CHECKED file(s) containing update hooks."
echo "Checked $BASELINE_COUNT last_removed baseline(s)."
if [ "$CHECKED" = "0" ] && [ "$BASELINE_COUNT" = "0" ]; then
  report "NOTHING CHECKED: no update hooks and no last_removed baselines were found at all, which almost certainly means this script stopped matching the tree rather than that the tree is clean"
fi
if [ "$DUPLICATE_VIOLATIONS" = "0" ]; then
  echo "OK: no duplicate hook numbers within a file."
fi
if [ "$BASELINE_VIOLATIONS" = "0" ]; then
  echo "OK: no hook numbered at or below its module's last_removed."
fi
if [ -n "${release_tag:-}" ] && [ "$RELEASE_VIOLATIONS" = "0" ]; then
  echo "OK: release branch $RELEASE_BRANCH adds no hook_update_N() since $release_tag."
elif [ -z "$RELEASE_BRANCH" ] || ! printf '%s' "$RELEASE_BRANCH" | grep -Eq -e "$RELEASE_BRANCH_PATTERN"; then
  echo "Skipped the release-branch check: not on a release branch (MUKURTU_RELEASE_BRANCH=${RELEASE_BRANCH:-unset})."
fi

if [ "$EXIT_CODE" != "0" ]; then
  echo >&2
  echo "A new update hook must be numbered higher than every existing number in" >&2
  echo "its file and higher than that module's hook_update_last_removed()." >&2
  echo "Each .install file declares last_removed at most once, returning the" >&2
  echo "highest update number the previous release shipped." >&2
  echo "On a release branch (4.0.x), use hook_post_update_NAME() instead of" >&2
  echo "hook_update_N(), with the same name on main." >&2
  echo "See docs/update-hooks.md." >&2
fi

exit "$EXIT_CODE"
