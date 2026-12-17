#!/usr/bin/env bash
# Opens or updates the issue that says a nightly run on main failed.
#
# The report jobs in build-and-test.yml and static-analysis.yml call this when a
# scheduled run fails. Both workflows share one issue: the first failure opens it,
# and later failures comment on it until someone closes it. See
# docs/composer-patches.md, "Pinned versions".
#
# Environment:
#   GH_TOKEN  A token that can write issues.
#   REPO      owner/name of the repository.
#   WORKFLOW  The failed workflow's name.
#   RUN_URL   The failed run's URL.
#   ASSIGNEE  Optional. A GitHub login to assign the issue to.

set -euo pipefail

: "${REPO:?}" "${WORKFLOW:?}" "${RUN_URL:?}"
assignee="${ASSIGNEE:-}"
title="Nightly CI on main is failing"

number="$(gh issue list --repo "$REPO" --state open --search "\"$title\" in:title" \
  --json number,title --jq "map(select(.title == \"$title\")) | .[0].number // empty")"

if [[ -z "$number" ]]; then
  # read, not $(cat <<EOF): bash 3.2 misparses an apostrophe in a heredoc inside $().
  # read returns 1 at the end of input, so || true keeps set -e from stopping here.
  IFS= read -r -d '' body <<EOF || true
The nightly run of **${WORKFLOW}** on \`main\` failed: ${RUN_URL}

The nightly runs install Mukurtu the way a new site does, without our \`composer.lock\`, and audit \`composer.lock\` for security advisories. A failure usually means one of these:

- A package we patch, often Drupal core, has a new release, and our patch no longer applies to it.
- A new security advisory affects a package in \`composer.lock\`.
- A dependency's new release changed something a test relies on.

Find the failed step in the run, fix it in a pull request, and close this issue when the nightly runs pass again. While this issue is open, later failures add a comment to it.
EOF
  url="$(gh issue create --repo "$REPO" --title "$title" \
    --label "packaging and deployment" --body "$body")"
  number="${url##*/}"
  echo "Opened issue #$number."
else
  gh issue comment "$number" --repo "$REPO" \
    --body "The nightly run of **${WORKFLOW}** on \`main\` failed again: ${RUN_URL}"
  echo "Commented on issue #$number."
fi

# Assigning is separate, so the issue still opens if the assignee can't be assigned.
if [[ -n "$assignee" ]]; then
  gh issue edit "$number" --repo "$REPO" --add-assignee "$assignee" \
    || echo "::warning::Could not assign issue #$number to $assignee."
fi
