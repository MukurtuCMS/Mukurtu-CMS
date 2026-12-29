# Cutting a release

## Version numbers

From 4.1.0, the first feature release of 2027, Mukurtu numbers its releases like
this:

- A **minor release** (4.1.0, 4.2.0) is the monthly feature release. It's cut
  from `main`, using the [release checklist](#release-checklist).
- A **patch release** (4.1.1, 4.1.2) carries only security and emergency fixes.
  It's cut from the release branch of its minor release (`4.1.x`). See
  [Security and emergency releases](#security-and-emergency-releases).
- An **image revision** (4.1.1-r1) changes only the container image. See
  [Releasing an image revision](#releasing-an-image-revision).

Releases before 4.1.0 are cut from `main` as 4.0.N, including any security
release.

## Bumping the version

From the repository root:

```bash
scripts/set-version.sh 4.0.1
```

That is the whole version bump. It writes **31 files**:

| File(s) | Where the value shows up |
| --- | --- |
| `VERSION.md` | The "Mukurtu Version" element on the Mukurtu Dashboard |
| `mukurtu.info.yml` | The profile's version |
| 26 module `.info.yml` files | Per-module version at `/admin/modules` |
| `themes/mukurtu_v4/mukurtu_v4.info.yml` | `/admin/appearance` |
| `package.json`, `themes/mukurtu_v4/package.json` | Build tooling, kept in step |
| `themes/mukurtu_v4/package-lock.json` | The root package's version, which npm copies in |

`tests/src/Unit/VersionConsistencyTest.php` fails if any of these disagree with
`VERSION.md`, so a hand edit to one of them is caught in CI.

Then review and commit:

```bash
git diff --stat          # sanity check: 31 files
git commit -am "Update version from 4.0.0 to 4.0.1"
```

### Accepted formats

`4.0.1`, `4.0.1-beta1`, `4.x-dev`. Anything else is refused, nothing is written,
and the script exits `1` — so `4.0.1beta` fails loudly instead of writing a
malformed version into 31 files. Safe to call from another script.

### Between releases, `main` reads `4.x-dev`

Only a tagged commit carries a release number. Everything after it on `main` is
unreleased code, often with new update hooks, so it must not call itself the
release it came after. Otherwise every Tugboat preview, test image and dev site
built from `main` shows the last release on the Dashboard while running code
that release does not contain, and a bug report quoting that version points at
the wrong code. The *Set `main` back to `4.x-dev`* step of the checklist below does that once
the tag exists and the image has published.

### What it deliberately skips

The two test fixture modules under `tests/` (`drafts_entity_test` and
`mukurtu_multilingual_translation_test`). They are not part of the distribution
and carry their own unrelated `8.x-1.x-dev` versions.

### Why the script exists

The version used to be a hand edit of `VERSION.md`, and the `.info.yml` files
were never touched at all. That is why at `4.0.0-rc` the Dashboard correctly
reported `4.0.0-rc` while all 27 `.info.yml` files still read `4.x-dev`, so
`/admin/modules` showed something different from the Dashboard. The script keeps
them from drifting apart again.

## Release checklist

This checklist is for a minor release from `main`. For a patch release, see
[Security and emergency releases](#security-and-emergency-releases).

1. **Update from `main`** and confirm CI is green.
2. **Check update hooks.** See [update-hooks.md](update-hooks.md). Any new
   `hook_update_N()` must be numbered above the module's existing maximum, and
   above its `hook_update_last_removed()` if it has one.
3. **Compile SCSS** if the theme changed, without minifying `style.css`.
4. **Bump the version** with `scripts/set-version.sh`, as above, and add the
   release's entry to `CHANGELOG.md`. Update the release in the `git clone`
   commands in [docker.md](docker.md#quick-start), "Quick start" and "DigitalOcean
   droplet", and the image tag in "DigitalOcean droplet".
5. **Merge to `main`.** If the release work is a stack of pull requests, confirm
   each one's base actually moved before merging the next — see
   [stacked-prs.md](stacked-prs.md), which documents three occasions where a
   merged PR never reached `main`.
6. **Tag** the merge commit with the bare version, matching existing tags
   (`4.0.0-beta37`, `4.0.0-rc`, `4.0.0`).
7. **Publish release notes.** Call out anything that changes the upgrade
   procedure, and any release that must be passed through rather than skipped.
8. **Check whether `mukurtu-template` needs a release.** See [Releasing
   alongside mukurtu-template](#releasing-alongside-mukurtu-template). If it
   does, release it *after* the profile tag is published, never before.
9. **The container image publishes itself.** Publishing the release starts
   `.github/workflows/docker-publish.yml`, which builds the image on both
   architectures, runs the test suite against it, scans it, and pushes it to
   `ghcr.io/mukurtucms/mukurtu`. When both architectures pass, the run waits for
   approval: a member of the `mukurtu-cms-developers` team opens the run and
   selects **Review deployments**, then **Approve and deploy**. Nothing is
   published until then. Check that the run succeeded. If the release was
   created by a workflow using `GITHUB_TOKEN`, the event does not fire; run the
   workflow by hand with the tag in `ref` (leave `dev` unticked). If it stops at
   `composer audit`, see [If `composer audit` stops the
   image](#if-composer-audit-stops-the-image). If the scan warns that Alpine
   hasn't built a fix for one architecture yet, the image still publishes:
   release an [image revision](#releasing-an-image-revision) once Alpine
   publishes the fix. After a new
   `mukurtu-template` release, update the `ARG MUKURTU_TEMPLATE_VERSION` default
   in the `Dockerfile`, for the next release. See [docker-build.md](docker-build.md),
   "Publishing and supply chain".

   The image is built from the **tag**, not from `main`, so what `main` holds at
   that moment does not matter to it.
10. **Set `main` back to `4.x-dev`.** Once the tag is pushed and the image has
    published, run `scripts/set-version.sh 4.x-dev` on a branch from `main`, and
    merge it as the first change after the release. See [Between releases, `main`
    reads `4.x-dev`](#between-releases-main-reads-4x-dev).
11. **Create the release branch** from the new tag, for its patch releases:
    `git push origin 4.1.0:refs/heads/4.1.x`. The previous release branch stops
    getting fixes. Keep it, for its history. See [Security and emergency
    releases](#security-and-emergency-releases).

**Order.** These steps depend on each other by name, not by number, so other steps
can be added around them. The order is: *Tag*, then *Check whether
`mukurtu-template` needs a release*, then the image publishes (starting from the
published release), and only then any step that moves `main` on (for example setting
it back to `4.x-dev`). The image workflow checks out the tag it was given, so it
does not depend on that last step.

To ship a fix to the platform without a new Mukurtu release, see [Releasing an
image revision](#releasing-an-image-revision). To try the image before a release
(from `main` or a pull request's branch), run the workflow by hand with `dev` ticked;
see [Development images](docker-build.md#development-images).

## Security and emergency releases

A patch release ships a fix without the unreleased work on `main`. It's cut from
the release branch of the newest minor release, such as `4.1.x`. Only the newest
minor release gets patch releases: when 4.2.0 ships, `4.1.x` stops.

### What goes in a patch release

- A fix for a security advisory that affects Mukurtu: a Mukurtu advisory (GHSA),
  a Drupal core or contributed module advisory (SA), or an advisory for any other
  Composer dependency. The image owner decides whether a lower-severity advisory
  waits for the next minor release.
- A fix for a regression in the newest release that loses data or stops sites
  from working.

Nothing else: no features, no refactoring, and no dependency updates that aren't
security fixes.

### Getting a fix onto the release branch

1. Merge the fix to `main` first, as usual. For a vulnerability that isn't public
   yet, use the advisory's temporary private fork (see
   [SECURITY.md](../SECURITY.md)).
2. Cherry-pick it onto a branch from the release branch, and open a pull request
   with the release branch as its base:

   ```bash
   git switch -c 4.1.x-fix-1234 origin/4.1.x
   git cherry-pick -x <commit>
   ```

   A cherry-pick that applies without changes needs only the image owner's
   approval, since the fix was already reviewed on `main`. One that had to be
   changed to fit the release branch is reviewed like any other pull request.

   Start its title with the branch, for example
   "[4.1.x] Fix the comment form XSS (#1234)".

   If the code has changed too much, write the fix against the release branch and
   port it to `main` in a second pull request. Either way, both branches get the
   fix before the patch release ships.
3. Don't add `hook_update_N()` on a release branch. Use
   `hook_post_update_NAME()`, with the same name on both branches. CI enforces
   this; see [update-hooks.md](update-hooks.md#release-branches-use-post-update-hooks).

Fixes that keep CI working, such as a Composer audit ignore or a change to how
CI installs, go to the release branch too, even when they don't need a release.
Otherwise the release branch's CI stays broken, and the next patch release is
blocked when it's needed. The nightly Composer audit of the release branch shows
when one is missing.

### Cutting the patch release

1. On a branch from the release branch, run `scripts/set-version.sh 4.1.1`, add
   the CHANGELOG entry, and update the version in [docker.md](docker.md). Open
   the pull request against the release branch.
2. Merge it when CI passes.
3. Create the GitHub release with the release branch as its target:
   `gh release create 4.1.1 --target 4.1.x --draft`. Publishing it tags the
   commit and starts the image workflow, as in step 9 of the [release
   checklist](#release-checklist).
4. On `main`, add the same CHANGELOG entry in version order and update
   [docker.md](docker.md). `main` keeps its `4.x-dev` version.

CI runs on pull requests to a release branch and on pushes to one, and the
nightly Composer audit also checks the newest release branch. The Playwright
tests run only on pull requests to `main`.

A patch release changes Mukurtu's code, so it gets a new version number and a
Packagist release. An image revision (`-r1`) changes only the container image of
a release that already exists.

## Before a release: the manual checks for the container image

The automated tests (`scripts/docker/test-*.sh`) run in the pipeline for every image.
These checks need a real host or a human, so they are done by hand before a release
that changes the image, and before the first release of a new line.

1. **Upgrade drill.** Installs a site with the previous release's code, then starts the
   current image on the same data:
   `scripts/docker/drill-upgrade.sh 4.0.5` (the previous release tag; fetch the tags
   first). It takes about ten minutes and checks that the site still serves pages, that
   users and files survive, and that no update is left pending and the Status report
   has no errors. It is not in the default suite because it builds a second image.
2. **A real domain with HTTPS.** Run the `multi-tenant` example on a host with a real
   domain, using Let's Encrypt's *staging* environment first (add
   `acme_ca https://acme-staging-v02.api.letsencrypt.org/directory` next to `email`
   in the Caddyfile's global options, so a mistake does not use up the rate limit). Check that the certificate is issued, that `http://` redirects to
   `https://`, that the login link emailed to a user opens on `https://`, and that
   `docker compose logs caddy` shows no errors.
3. **Uploads and media, by hand.** On the running example, as an administrator: upload
   a 100 MB video and see that its thumbnail appears; upload a PDF and see its
   thumbnail and that its text is searchable; download a file from the private
   file system as a user who may, and see it refused for one who may not.
   (The Playwright suite in `tests/playwright` covers pages and accessibility, not
   uploads, and it needs seeded content, so it is not part of the image tests.)
4. **Read the log.** `docker compose logs mukurtu` from a fresh start through a
   restart: no PHP warnings, no `pending database updates` that the release notes did
   not mention.

## Releasing an image revision

The image has dependencies Mukurtu does not: the Alpine, PHP and nginx packages,
`ffmpeg` and `poppler-utils`, and the pinned base images. A fix to one of them (a
Dependabot update to the `Dockerfile`'s `FROM` lines, a vulnerability the Trivy scan
reports) is a new **image** of an existing Mukurtu release, not a new Mukurtu release.
Ship it as an **image revision**: the Mukurtu version with `-r1`, then `-r2`, and so on
(`4.0.5`, then `4.0.5-r1`; the next Mukurtu release `4.0.6` starts again with no suffix).
Published tags are never rebuilt. Why `-r1`: a bare `-1` reads as a SemVer pre-release,
`-r<number>` cannot be confused with `-rc1`, and Composer rejects it as a version, so
Packagist never offers a revision as a release (`-p1` would be read as a *newer patch
level*). How the tags behave is in [docker-build.md](docker-build.md#tags).

To release one:

1. **Branch from the release being revised**, so the Mukurtu code stays exactly as
   released: `git switch -c image-4.0.5-r1 4.0.5`.
2. **Apply the platform fix**, usually the commit Dependabot's pull request put on
   `main` (`git cherry-pick <sha>`), or edit the `FROM` lines or `docker/` by hand. Do
   **not** run `scripts/set-version.sh`: the Mukurtu version stays `4.0.5`.
3. **Run the image tests**: `for t in scripts/docker/test-*.sh; do $t || break; done`.
   These build fresh, without the published image's lock files, so a failure in a contrib
   package the fix didn't touch may not apply to the revision; the workflow's build is the
   one that counts. See [Image revisions keep their
   dependencies](docker-build.md#image-revisions-keep-their-dependencies).
4. **Tag and push**: `git tag 4.0.5-r1 && git push origin image-4.0.5-r1 4.0.5-r1`.
5. **Publish a GitHub release** for `4.0.5-r1` (not a pre-release), with **Set as latest**
   turned off (`gh release create 4.0.5-r1 --latest=false`, or untick it on the release
   page) and a title that starts with "Image-only". The Releases page then keeps pointing
   at the newest Mukurtu release. Say what changed, for example "No change to Mukurtu
   4.0.5. Updates the base image to Alpine 3.24.3." The workflow tests and scans it, then
   pushes it once a member of `mukurtu-cms-developers` approves the run (see step 9 of the
   release steps). `4.0`, `4` and `latest` move only if it is the newest in their scope, so a backport
   (`4.0.4-r1` after `4.0.5`) never pulls `latest` backwards. `4.0.5` itself never changes.
6. **Make sure the same fix is on `main`** (merging Dependabot's pull request does it),
   so the next Mukurtu release has it too.

## Who looks after the image

- **Owner:** Michael Wynne (`michael-wynne-wsu` on GitHub). The owner checks each
  publish run, merges Dependabot's `docker` pull requests, and publishes an [image
  revision](#releasing-an-image-revision) when the advisory watch
  (`.github/workflows/docker-watch.yml`) opens an issue. The watch assigns its issues
  to the owner. When the owner is away, the `mukurtu-cms-developers` team covers.
- **Response time:** a new image within 3 business days of a high or critical
  advisory. The time starts when the advisory watch opens its issue, or when Drupal
  announces a Critical or Highly critical advisory for code Mukurtu uses, whichever is
  first. Lower-severity fixes ship with the next monthly release.
- **Publishing token:** the publish job signs in as `mukurtu-release-bot` with a
  personal access token (classic) that has only the `write:packages` scope and expires
  after a year. It's the `GHCR_PUBLISH_TOKEN` secret in the `release` and `edge`
  environments. Before it expires, the owner signs in as the bot, creates a new token
  with the same scope, and replaces the secret in both environments (**Settings >
  Environments**). An expired token stops publishing at the login step. The owner keeps
  the bot's password and recovery codes.
- **Release schedule:** a feature release every month, and security releases as
  needed. Each release publishes a new image.

Sites running the image can't update Drupal themselves, because the code is
read-only. Until a revision is published, they stay exposed.

## If `composer audit` stops the image

The publish workflow runs a strict `composer audit` and doesn't push an image with
an open advisory. The Mukurtu release itself is already published by then; only the
image is missing. The job log names the package and the advisory.

The image is built from the tag, so a change on `main` doesn't help the failed
build. Either way, the image ships later as `-r1`:

- **A fixed version is out.** Publish an [image
  revision](#releasing-an-image-revision) of the release; its build installs the
  fixed version. If Mukurtu's `composer.json` keeps the package below that version,
  change the constraint on `main` first, then cherry-pick it onto the revision's
  branch.
- **No fixed version yet.** Wait for one, then do the above. Don't add the advisory
  to the ignore list just to get the image out.
- **The advisory doesn't affect Mukurtu.** Add it to `config.audit.ignore` in
  `composer.json`, with a note saying why, as the existing entry does. Merge that
  to `main`, then cherry-pick it onto the image revision's branch.

If the job says Drupal's advisory service couldn't be reached, that's not an
advisory. Run the workflow again by hand with the tag in `ref` and **Go on if
Drupal's security-advisory service is down** ticked; the Trivy scan still runs.

## Releasing alongside mukurtu-template

[mukurtu-template](https://github.com/MukurtuCMS/mukurtu-template) is the root
project sites install from. It requires `"mukurtu/mukurtu": "^4.0"`, so it does
**not** need a release for every profile release: template `4.0.0` installs the
newest 4.x profile on its own.

A template release is needed only when the root `composer.json` itself must
change. Composer honours these keys **only** in the root project, so the profile
cannot declare them for itself:

- stability flags (`@beta`, `@dev`, `@alpha`), and `minimum-stability` /
  `prefer-stable`
- `config.allow-plugins`
- `repositories`
- `extra.installer-paths` and `extra.installer-types`

**When a release needs both, tag the profile first and the template second.**
The template can only require a profile version that already exists. Releasing
it first leaves `^4.0` resolving to tags that predate the matching profile
change, and every fresh install fails.

That is what happened on 2026-09-14. Template `4.0.1` pinned `drupal/altcha` to
`2.0.0-beta1@beta` as the companion to #2075, which was never tagged, so every
released `mukurtu/mukurtu` still required `drupal/altcha ^1.2`:

```
- mukurtu/mukurtu[4.0.0, ..., 4.0.2] require drupal/altcha ^1.2 -> found
  drupal/altcha[1.2.0] but it conflicts with your root composer.json
  require (2.0.0-beta1@beta).
```

Both halves were reverted (#2210, mukurtu-template#7, released as template
`4.0.2`); the re-land is tracked in #2211. The template repo now resolves
against live Packagist on every pull request, which fails a root requirement no
released profile can satisfy.

Three further consequences worth knowing:

- **Merging a template fix is not enough; it must be tagged.** Packagist serves
  the newest matching tag, so `^4.0` keeps resolving to the broken release until
  a new one is cut.
- **The container image pins a template version.** After a template release,
  update the `ARG MUKURTU_TEMPLATE_VERSION` default in the `Dockerfile`. The next
  release picks it up. An image revision can't: it keeps the lock files of the image
  it revises.
- **A profile PR's CI resolves against the released template.**
  `.github/workflows/build-and-test.yml` and `.tugboat/config.yml` both scaffold
  with `composer create mukurtu/mukurtu-template:^4.0`, then overlay the branch
  as a path repo, so a profile change needing a template change stays red until
  the template is released. Tugboat runs its `composer create` in the `init:`
  phase, which is cached in the base preview, so it also needs a base preview
  rebuild.

## Releases that remove update hooks

When a release drops `hook_update_N()` implementations, each affected module
needs a `hook_update_last_removed()` returning the highest number that release's
predecessor shipped, and the numbering rule in step 2 then applies to everything
added afterwards.

Be aware that Drupal core does **not** enforce `hook_update_last_removed()`.
`update_get_update_list()` only lists updates above the site's installed
version, so a site too far behind sees "no pending updates" and silently runs on
stale configuration rather than being stopped. Blocking such a site needs an
explicit `hook_update_requirements()` returning `REQUIREMENT_ERROR`; that is
honoured by both `update.php` and `drush updb`.
