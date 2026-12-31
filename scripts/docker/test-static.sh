#!/usr/bin/env bash
# Static checks, no build needed: the tag rules and the publish workflow's structure, and
# that the documentation agrees with the code (every setting documented with the default
# the scripts use, every part of the image explained in docs/docker-build.md).
set -u
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

WORKFLOW="$REPO_ROOT/.github/workflows/docker-publish.yml"
TAGS="$REPO_ROOT/scripts/docker/compute-tags.sh"

echo "workflow: tag rules"
# tags <tag> [existing git tags...]: the tags that would be published.
tags() {
  local tag="$1"
  shift
  if [[ $# -gt 0 ]]; then
    printf '%s\n' "$@" | "$TAGS" --existing - "$tag" 2>&1 | paste -sd' ' -
  else
    "$TAGS" "$tag" 2>&1 | paste -sd' ' -
  fi
}
kind() { "$TAGS" --kind "$1" 2>&1; }

# A release moves 4.0, 4 and latest.
assert_eq "4.0.5 4.0 4 latest" "$(tags 4.0.5)" "release: exact, minor, major, latest"
assert_eq "4.0.5 4.0 4 latest" "$(tags 4.0.5 4.0.3 4.0.4 4.0.5)" "release newer than every other tag"
# Pre-releases never move anything.
assert_eq "4.0.0-rc" "$(tags 4.0.0-rc)" "release candidate: exact tag only"
assert_eq "4.0.0-beta37" "$(tags 4.0.0-beta37)" "beta: exact tag only"
# An image revision (-rN) is a new image of the same Mukurtu release.
assert_eq "4.0.5-r1 4.0 4 latest" "$(tags 4.0.5-r1 4.0.5 4.0.5-r1)" "revision of the newest release moves the moving tags"
assert_eq "4.0.5-r2 4.0 4 latest" "$(tags 4.0.5-r2 4.0.5 4.0.5-r1 4.0.5-r2)" "a second revision is newer than the first"
assert_eq "4.0.5-r1" "$(tags 4.0.5-r1 4.0.5 4.0.5-r2 4.0.5-r1)" "an older revision published late moves nothing"
assert_eq "4.0.5-r1" "$(tags 4.0.5-r1 4.0.5 4.0.5-r1 4.0.6)" "a revision of an older release does not move tags back"
assert_eq "4.0.4-r1" "$(tags 4.0.4-r1 4.0.4 4.0.5 4.0.4-r1)" "backport: 4.0, 4 and latest stay on 4.0.5"
assert_eq "3.9.9-r1 3.9 3" "$(tags 3.9.9-r1 3.9.9 4.0.5 3.9.9-r1)" "older line: its own 3.9 and 3 move, latest does not"
assert_eq "4.1.0 4.1 4 latest" "$(tags 4.1.0 4.0.5 4.1.0)" "a new minor moves 4 and latest and starts 4.1"
# A patch release from a release branch (docs/releasing.md, "Security and emergency releases").
assert_eq "4.0.14 4.0 4 latest" "$(tags 4.0.14 4.0.13 4.0.13-r2 4.0.14)" "patch release of the newest line moves every moving tag"
assert_eq "4.0.15 4.0" "$(tags 4.0.15 4.0.14 4.1.0 4.0.15)" "patch release of an older line moves only its own 4.0"
assert_eq "4.1.1 4.1 4 latest" "$(tags 4.1.1 4.0.15 4.1.0 4.1.1)" "patch release after a minor moves 4.1, 4 and latest"
assert_eq "4.0.5 4.0 4 latest" "$(tags 4.0.5 4.0.5 4.2.0-rc 4.x-dev v9.9.9 junk)" "pre-releases and junk tags are ignored"
assert_eq "4.0.5" "$(tags 4.0.5 4.0.5 4.0.5-r1)" "the plain tag is not re-pushed once a revision exists"
# Kinds.
assert_eq "stable" "$(kind 4.0.5)" "kind: stable"
assert_eq "revision" "$(kind 4.0.5-r1)" "kind: revision"
assert_eq "revision" "$(kind 4.0.5-r12)" "kind: revision with two digits"
assert_eq "prerelease" "$(kind 4.0.0-rc)" "kind: release candidate"
assert_eq "prerelease" "$(kind 4.0.0-rc1)" "kind: rc1 is a pre-release, not revision 'c1'"
assert_eq "prerelease" "$(kind 4.0.0-beta37)" "kind: beta"
# A development build is named after the commit it was built from, and moves only `edge`.
dev() { "$TAGS" --dev "$1" 2>&1 | paste -sd' ' -; }
assert_eq "4.x-dev-0123abc edge" "$(dev 0123abcdef0123abcdef0123abcdef0123abcdef)" "dev build: commit tag and edge, never latest"
assert_eq "4.x-dev-abcdef1 edge" "$(dev ABCDEF1234)" "dev build: the commit is lower-cased and shortened to 7"
for bad in "" "main" "0123" "xyz1234" "0123abc; rm"; do
  if "$TAGS" --dev "$bad" >/dev/null 2>&1; then fail "dev build rejects: '$bad'"; else pass "dev build rejects: '$bad'"; fi
done
# A revision can seed its dependencies from the images before it, newest first.
previous() { "$TAGS" --previous "$1" 2>&1 | paste -sd' ' -; }
assert_eq "4.0.5" "$(previous 4.0.5-r1)" "first revision: the release it revises"
assert_eq "4.0.5-r2 4.0.5-r1 4.0.5" "$(previous 4.0.5-r3)" "later revision: earlier revisions first, then the release"
for bad in "" "4.0.5" "4.0.0-rc" "4.x-dev"; do
  if "$TAGS" --previous "$bad" >/dev/null 2>&1; then fail "--previous rejects: '$bad'"; else pass "--previous rejects: '$bad'"; fi
done
# There is one image: no variant argument, no suffixes.
for bad in "4.x-dev" "v4.0.5" "4.0" "4.0.5-r0" "4.0.5-r01" "4.0.5 full" "4.0.5 slim" ""; do
  # shellcheck disable=SC2086
  if "$TAGS" $bad >/dev/null 2>&1; then fail "rejects: '$bad'"; else pass "rejects: '$bad'"; fi
done

echo "workflow: the weekly build and the pull request test"
edge="$(cat "$REPO_ROOT/.github/workflows/docker-edge.yml")"
assert_contains "$edge" "-f dev=true" "weekly build: only ever a development build"
assert_contains "$edge" "-f ref=main" "weekly build: builds main"
pr_test="$(cat "$REPO_ROOT/.github/workflows/docker-test.yml")"
assert_contains "$pr_test" "push: false" "pull request test: pushes nothing"
assert_not_contains "$pr_test" "packages: write" "pull request test: can't write packages"

echo "advisory watch: the report"
REPORT="$REPO_ROOT/scripts/docker/watch-report.py"
fixtures="$(mktemp -d)"
echo '{"advisories":[]}' > "$fixtures/clean-audit.json"
echo '{"Results":[{"Target":"x"}]}' > "$fixtures/clean-trivy.json"
cat > "$fixtures/audit.json" <<'JSON'
{"advisories":{"drupal/core":[{"advisoryId":"SA-CORE-2026-014","title":"Remote code | execution","link":"https://example.org/sa"}],
"symfony/yaml":{"0":{"advisoryId":"PKSA-abc","title":"Parser","link":""}}}}
JSON
cat > "$fixtures/trivy.json" <<'JSON'
{"Results":[{"Vulnerabilities":[{"VulnerabilityID":"CVE-2026-1","PkgName":"musl","Severity":"HIGH","InstalledVersion":"1","FixedVersion":"2"}]}]}
JSON
assert_eq "" "$(python3 "$REPORT" "$fixtures/clean-audit.json" image:1 amd64="$fixtures/clean-trivy.json" arm64="$fixtures/clean-trivy.json")" "report: clean scans print nothing"
report="$(python3 "$REPORT" "$fixtures/audit.json" image:1 amd64="$fixtures/trivy.json" arm64="$fixtures/trivy.json")"
assert_contains "$report" "image:1" "report: names the image"
assert_contains "$report" "[SA-CORE-2026-014](https://example.org/sa)" "report: links a Composer advisory"
assert_contains "$report" "Remote code \\| execution" "report: a pipe can't break the table"
assert_contains "$report" "PKSA-abc" "report: reads an advisory list Composer returned as an object"
assert_contains "$report" "CVE-2026-1" "report: includes the image scan"
assert_eq "$report" "$(python3 "$REPORT" "$fixtures/audit.json" image:1 arm64="$fixtures/trivy.json" amd64="$fixtures/trivy.json")" "report: the same findings give the same text"
assert_contains "$report" "| amd64, arm64 |" "report: a finding on both architectures is one row"
arm_only="$(python3 "$REPORT" "$fixtures/clean-audit.json" image:1 amd64="$fixtures/clean-trivy.json" arm64="$fixtures/trivy.json")"
assert_contains "$arm_only" "| 2 | arm64 |" "report: names the architecture a finding is on"
composer_only="$(python3 "$REPORT" "$fixtures/audit.json" image:1 amd64="$fixtures/clean-trivy.json" arm64="$fixtures/clean-trivy.json")"
assert_not_contains "$composer_only" "Image scan" "report: leaves out an empty section"
assert_fails "report: a scan without its architecture is refused" python3 "$REPORT" "$fixtures/audit.json" image:1 "$fixtures/trivy.json"
rm -rf "$fixtures"

echo "image scan: which findings block"
GATE="$REPO_ROOT/scripts/docker/scan-gate.sh"
fixtures="$(mktemp -d)"
echo '{"Results":[{"Target":"x","Class":"os-pkgs"}]}' > "$fixtures/clean.json"
# finding <class> <package> <fixed version>: a report with one finding.
finding() {
  printf '{"Results":[{"Target":"x","Class":"%s","Vulnerabilities":[{"VulnerabilityID":"CVE-2026-1","PkgName":"%s","InstalledVersion":"1.0-r1","FixedVersion":"%s","Severity":"HIGH"}]}]}\n' "$1" "$2" "$3"
}
finding os-pkgs busybox 1.0-r2 > "$fixtures/os.json"
finding lang-pkgs guzzlehttp/guzzle 7.19.1 > "$fixtures/composer.json"
# A stand-in for the image's package index: answers every package with the given
# newest version and comparison, or fails like an index that can't be read.
cat > "$fixtures/index" <<'SH'
#!/usr/bin/env bash
[[ "$1" == fail ]] && exit 3
while read -r pkg fixed; do echo "$pkg $fixed $1 $2"; done
SH
chmod +x "$fixtures/index"
gate() { SCAN_GATE_LOOKUP="$fixtures/index $1 $2" "$GATE" "$fixtures/$3.json" image:1; }

gate 1.0-r1 '<' clean >/dev/null 2>&1 && pass "gate: no findings passes" || fail "gate: no findings passes"
out="$(gate 1.0-r1 '<' os 2>&1)" && pass "gate: a fix not built for this architecture doesn't block" || fail "gate: a fix not built for this architecture doesn't block"
assert_contains "$out" "::warning::busybox 1.0-r1 (CVE-2026-1, HIGH)" "gate: it's reported as a warning"
assert_fails "gate: a fix built for this architecture blocks" gate 1.0-r2 '=' os
assert_fails "gate: a newer build of the fixed package blocks" gate 1.0-r3 '>' os
assert_fails "gate: a package missing from the index blocks" gate none '?' os
assert_fails "gate: every finding blocks if the index can't be read" gate fail x os
assert_fails "gate: a Composer finding always blocks" gate 1.0-r1 '<' composer
out="$(gate 1.0-r2 '=' os 2>&1)" || true
assert_contains "$out" "::error::busybox 1.0-r1 (CVE-2026-1, HIGH): fixed in 1.0-r2." "gate: a blocking finding is reported as an error"
rm -rf "$fixtures"

echo "workflow: file"
if [[ ! -f "$WORKFLOW" ]]; then
  fail "docker-publish.yml exists"; finish; exit 1
fi
pass "docker-publish.yml exists"

# actionlint does not know the newest GitHub-hosted runner labels yet (ubuntu-26.04 and
# its arm64 twin are in GitHub's own list of hosted images). Ignore those messages, and
# nothing else; remove the -ignore when a newer actionlint lists the labels.
if docker run --rm -v "$REPO_ROOT:/repo:ro" -w /repo rhysd/actionlint:1.7.12 \
    -ignore 'label "ubuntu-26.04(-arm)?" is unknown' .github/workflows/docker-publish.yml >/tmp/actionlint.out 2>&1; then
  pass "actionlint finds nothing"
else
  fail "actionlint finds nothing"; cat /tmp/actionlint.out
fi

python3 - "$WORKFLOW" "$REPO_ROOT/.github/dependabot.yml" <<'PY' && pass "workflow structure" || fail "workflow structure"
import re, sys, yaml

wf = yaml.safe_load(open(sys.argv[1]))
dep = yaml.safe_load(open(sys.argv[2]))
text = open(sys.argv[1]).read()
errors = []

on = wf.get(True) or wf.get("on")  # YAML 1.1 reads a bare `on` as True
for trigger in ("release", "workflow_dispatch"):
    if trigger not in on:
        errors.append(f"missing trigger: {trigger}")
if set(on) != {"release", "workflow_dispatch"}:
    errors.append(f"only release and workflow_dispatch may trigger a publish (got {sorted(on)})")
# A published tag is a fixed artifact. Nothing rebuilds and re-pushes existing
# tags on a timer; fixes arrive as new releases.
if "schedule" in on:
    errors.append("no schedule trigger: published tags must not be rebuilt in place")
if on.get("release", {}).get("types") != ["published"]:
    errors.append("release trigger must be types: [published]")

# No literal owner anywhere: the image name comes from github.repository_owner.
for owner in ("mukurtucms", "cbenning"):
    if owner in text.lower():
        errors.append(f"literal owner '{owner}' in the workflow")
if "github.repository_owner" not in text:
    errors.append("image name must use github.repository_owner")

# Untrusted event data must reach scripts through env:, never be interpolated
# into a run: block (script injection).
jobs = wf["jobs"]
for jname, job in jobs.items():
    for step in job.get("steps", []):
        run = step.get("run", "")
        for expr in re.findall(r"\$\{\{(.*?)\}\}", run):
            if re.search(r"github\.event\.|inputs\.|github\.head_ref", expr):
                errors.append(f"{jname}: event data interpolated into run: {expr.strip()}")

# A release that GitHub marks as a pre-release must carry a pre-release suffix in
# its tag (4.0.0-rc), because the tags are derived from the version alone.
# Otherwise 4.0.5 would take `latest` although it was published as a pre-release.
if "marked as a pre-release" not in text:
    errors.append("resolve must refuse a GitHub pre-release whose tag has no pre-release suffix")

# Release tags are classified by the tested script, not by regexes of their own,
# and moving tags are judged against the tags that already exist.
if "compute-tags.sh --kind" not in text:
    errors.append("resolve must classify the tag with compute-tags.sh --kind")
if "compute-tags.sh --existing -" not in text:
    errors.append("publish must pass the existing tags to compute-tags.sh --existing -")

# One image, built natively on each architecture: the `build` job runs once per
# architecture, on a runner of that architecture, and `publish` joins the two.
build = jobs["build"]
publish = jobs["publish"]
for needle in ("WITH_FFMPEG", "WITH_POPPLER", "slim", "-slim"):
    if needle in text:
        errors.append(f"the workflow must not mention {needle}")
include = build.get("strategy", {}).get("matrix", {}).get("include", [])
if sorted(m.get("arch") for m in include) != ["amd64", "arm64"]:
    errors.append("build must have a matrix with exactly amd64 and arm64")
runners = {m.get("arch"): m.get("runner") for m in include}
if runners.get("amd64") != "ubuntu-26.04" or runners.get("arm64") != "ubuntu-26.04-arm":
    errors.append(f"build must run natively: ubuntu-26.04 for amd64 and ubuntu-26.04-arm for arm64 (got {runners})")
if build.get("runs-on") != "${{ matrix.runner }}":
    errors.append("build must take runs-on from the matrix")
if "qemu" in text.lower():
    errors.append("no QEMU: each architecture builds natively")

# What is published is the image that was tested. The steps that test and scan come
# before the step that pushes, in the same job, and the image is pushed with docker
# push, not rebuilt.
steps = build["steps"]
def index(pred):
    for i, st in enumerate(steps):
        if pred(st):
            return i
    return None
i_build = index(lambda st: "build-push-action" in st.get("uses", ""))
i_test = index(lambda st: "scripts/docker/test-" in st.get("run", ""))
i_trivy = index(lambda st: "trivy" in st.get("uses", "").lower() and st.get("with", {}).get("output") == "trivy.json")
i_scan = index(lambda st: "scripts/docker/scan-gate.sh trivy.json mukurtu-ci:image" in st.get("run", ""))
if None not in (i_trivy, i_scan) and not i_trivy < i_scan:
    errors.append("the scan gate must run after the Trivy scan it reads")
i_push = index(lambda st: "docker push" in st.get("run", ""))
if None in (i_build, i_test, i_scan, i_push):
    errors.append(f"build needs a build, test, scan and push step (got {i_build} {i_test} {i_scan} {i_push})")
else:
    if not (i_build < i_test < i_push and i_build < i_scan < i_push):
        errors.append("build must build, then test and scan, then push")
    b = steps[i_build]["with"]
    if b.get("push") not in (False, "false", None) or str(b.get("load")).lower() != "true":
        errors.append("the build step must load the image locally (load: true), not push it")
    if "cache-from" in b or "cache-to" in b:
        errors.append("no build cache: the image is built from scratch each time")
    if "MUKURTU_TEST_IMAGE" not in steps[i_test].get("env", {}):
        errors.append("the test step must run against the image just built (MUKURTU_TEST_IMAGE)")
if i_trivy is None:
    errors.append("build needs a Trivy scan that writes trivy.json for the scan gate")
else:
    for flag in ("HIGH,CRITICAL", "ignore-unfixed", "format: json"):
        if flag not in yaml.dump(steps[i_trivy]):
            errors.append(f"trivy step lacks {flag}")

# Permissions: read-only by default, write only where it is needed.
if wf.get("permissions") != {"contents": "read"}:
    errors.append("the workflow default must be permissions: contents: read")
# build writes only to the staging package, with GITHUB_TOKEN. publish writes to mukurtu as
# mukurtu-release-bot, with a token only the release and edge environments hold (#2976).
if build.get("permissions", {}).get("packages") != "write":
    errors.append("build needs packages: write for the staging package")
for jname in ("resolve", "publish"):
    if jobs[jname].get("permissions", {}).get("packages"):
        errors.append(f"{jname} must not have packages permission")
build_text = yaml.dump(build)
if "GHCR_PUBLISH_TOKEN" in build_text or "GHCR_PUBLISH_TOKEN" in yaml.dump(jobs["resolve"]):
    errors.append("only publish may use GHCR_PUBLISH_TOKEN")
if "secrets.GHCR_PUBLISH_TOKEN" not in yaml.dump(publish) or "GITHUB_TOKEN" in yaml.dump(publish.get("steps", [])).replace("github.token", ""):
    errors.append("publish must log in with GHCR_PUBLISH_TOKEN, not GITHUB_TOKEN")
push_step = steps[i_push]["run"] if i_push is not None else ""
if "$BUILD_IMAGE:" not in push_step or "$IMAGE:" in push_step:
    errors.append("build must push to the staging package (BUILD_IMAGE), never to mukurtu")
if not str(build.get("env", {}).get("BUILD_IMAGE", "")).endswith("/mukurtu-build"):
    errors.append("BUILD_IMAGE must be the mukurtu-build staging package")

# The multi-arch tag is made by joining the two pushed images, and attested.
pub_text = yaml.dump(publish)
for needle in ("imagetools create", "attest-build-provenance"):
    if needle not in pub_text:
        errors.append(f"publish lacks {needle}")
if pub_text.count("attest-sbom") != 2:
    errors.append("publish must attest an SBOM for each architecture's image")
# A release waits for a reviewer, but only after it is built, tested and scanned: the
# `release` environment is on the publish job, never on build. Development images use
# `edge`, which needs no reviewer; both hold the publish token and allow only main.
env_expr = str(publish.get("environment", ""))
if "'release'" not in env_expr or "'edge'" not in env_expr:
    errors.append("publish must use the release environment, or edge for development images")
if "environment" in build:
    errors.append("build must not use an environment: approval comes after the tests")
if "needs" not in publish or "build" not in (publish["needs"] if isinstance(publish["needs"], list) else [publish["needs"]]):
    errors.append("publish must need the build job")

inputs = on["workflow_dispatch"].get("inputs", {})
# The audit is strict unless someone asks, by hand, to go on when Drupal's advisory service
# is down. A release never asks.
if inputs.get("audit_unreachable", {}).get("default") not in (False, "false"):
    errors.append("the audit_unreachable input must exist and default to false")
if "COMPOSER_AUDIT_FLAGS" not in text:
    errors.append("the workflow must pass COMPOSER_AUDIT_FLAGS to the build and the tests")
if "--ignore-unreachable" not in text or "inputs.audit_unreachable" not in text:
    errors.append("COMPOSER_AUDIT_FLAGS must be --ignore-unreachable, and only when audit_unreachable is ticked")

# A development build is manual only, takes a commit, and never moves `latest`.
if "ref" not in inputs or "dev" not in inputs:
    errors.append("workflow_dispatch needs the inputs ref and dev")
if "compute-tags.sh --dev" not in text:
    errors.append("a development build must take its tags from compute-tags.sh --dev")

# Dependabot watches the Dockerfile and the actions.
ecosystems = {u["package-ecosystem"] for u in dep["updates"]}
for eco in ("docker", "docker-compose", "github-actions"):
    if eco not in ecosystems:
        errors.append(f"dependabot.yml lacks {eco}")

if errors:
    print("\n".join(errors), file=sys.stderr)
    sys.exit(1)
PY


DOC="$REPO_ROOT/docs/docker-build.md"

REQUIRED_SECTIONS=(
  "Pinned inputs"
  "Where the code comes from"
  "Runtime image, tools and extensions"
  "Configuration rendering"
  "Security hardening"
  "Performance tuning"
  "Drupal settings"
  "Startup, supervision and health"
  "Known hazards"
  "Hosting examples"
  "Publishing and supply chain"
  "Measured footprint"
)
if [[ ! -f "$DOC" ]]; then
  fail "docs/docker-build.md exists"; finish; exit 1
fi

echo "examples: the database image is pinned"
for f in "$REPO_ROOT"/examples/docker/*/docker-compose.yml; do
  image="$(sed -n 's/^ *image: *\(mariadb:[^ ]*\).*/\1/p' "$f" | head -1)"
  [[ "$image" =~ ^mariadb:[0-9]+\.[0-9]+(\.[0-9]+)?$ ]] && pass "$(basename "$(dirname "$f")"): MariaDB is pinned to a series ($image), not a moving major tag" || fail "$(basename "$(dirname "$f")"): MariaDB is pinned to a series (got '$image')"
done

echo "examples: the upload limit can be set in .env"
for site in single-site multi-tenant; do
  dir="$REPO_ROOT/examples/docker/$site"
  for name in MUKURTU_UPLOAD_MAX MUKURTU_TMP_SIZE MUKURTU_MEM_LIMIT; do
    if grep -q "^$name=" "$dir/.env.example" && grep -q "\${$name:-" "$dir/docker-compose.yml"; then
      pass "$site: $name in .env reaches docker-compose.yml"
    else
      fail "$site: $name in .env reaches docker-compose.yml"
    fi
  done
done

echo "docs: docs/docker-build.md has a section for every part of the image"
for heading in "${REQUIRED_SECTIONS[@]}"; do
  if grep -qxF "## $heading" "$DOC"; then
    pass "section: $heading"
  else
    fail "section missing: $heading"
  fi
done


echo "docs: docs/docker.md agrees with the code"
REFERENCE="$REPO_ROOT/docs/docker.md"
if [[ ! -f "$REFERENCE" ]]; then
  fail "docs/docker.md exists"
  finish
  exit
fi

# Every MUKURTU_ name the image reads, in the code and in the reference. A name
# ending in _ is a prefix mentioned in a comment, not a variable.
names() { grep -rhoE 'MUKURTU_[A-Z0-9_]*[A-Z0-9]\b' "$@" 2>/dev/null | sort -u; }
code_names="$(names "$REPO_ROOT/Dockerfile" "$REPO_ROOT"/docker/*.sh "$REPO_ROOT"/docker/*.php \
  "$REPO_ROOT"/docker/templates "$REPO_ROOT"/examples/docker/*/docker-compose.yml "$REPO_ROOT"/examples/docker/*/.env.example "$REPO_ROOT"/examples/docker/*/generate-secrets.sh)"
doc_names="$(names "$REFERENCE")"

# Variables that exist only inside the image (template placeholders, pool tags):
# they are not settings and are deliberately undocumented.
INTERNAL="MUKURTU_FPM_PM_SETTINGS MUKURTU_MSMTP_SETTINGS MUKURTU_NGINX_ACCESS_LOG_DIRECTIVE MUKURTU_PHP_MAIL_SETTINGS MUKURTU_POOL"
# The generic _FILE handling means this one never appears literally in the code.
GENERATED="MUKURTU_SMTP_PASSWORD_FILE"

missing=""
for name in $code_names; do
  [[ " $INTERNAL " == *" $name "* ]] && continue
  grep -qx "$name" <<<"$doc_names" || missing="$missing $name"
done
[[ -z "$missing" ]] && pass "every variable in the code is documented" || fail "undocumented variables:$missing"

stale=""
for name in $doc_names; do
  [[ " $GENERATED " == *" $name "* ]] && continue
  grep -qx "$name" <<<"$code_names" || stale="$stale $name"
done
[[ -z "$stale" ]] && pass "every documented variable exists in the code" || fail "documented but not in the code:$stale"

# Defaults: a `: "${NAME:=value}"` line in a script must match the default
# column of that variable's row in the reference.
wrong=""
while IFS=$'\t' read -r name value; do
  [[ -z "$value" ]] && continue
  row="$(grep -E "^\| \`$name\` \|" "$REFERENCE" | head -1)"
  if [[ -z "$row" ]]; then
    wrong="$wrong $name(no table row)"
  elif [[ "$row" != *"\`$value\`"* ]]; then
    wrong="$wrong $name(code: $value)"
  fi
done < <(grep -hE '^: "\$\{MUKURTU_[A-Z0-9_]+:=' "$REPO_ROOT"/docker/*.sh \
  | sed -E 's/^: "\$\{(MUKURTU_[A-Z0-9_]+):=(.*)\}"$/\1\t\2/' | sort -u)
[[ -z "$wrong" ]] && pass "documented defaults match the code" || fail "default differs or row missing:$wrong"

# Each secret can be given as a file.
for secret in MUKURTU_DB_PASSWORD MUKURTU_ADMIN_PASSWORD MUKURTU_HASH_SALT MUKURTU_SMTP_PASSWORD; do
  grep -qx "${secret}_FILE" <<<"$doc_names" && pass "documents ${secret}_FILE" || fail "documents ${secret}_FILE"
done

finish
