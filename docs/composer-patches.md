# Composer patches

Every patch this profile applies to a third-party package (drupal/core, pathauto,
media_entity_soundcloud, etc.) is declared in this repo's own `composer.json`, under
`extra.patches`.

## Always use a pinned remote URL, never a local path

A patch's `url` must be an absolute, pinned URL — for example a
`raw.githubusercontent.com` link at a specific commit SHA:

```
https://raw.githubusercontent.com/MukurtuCMS/Mukurtu-CMS/<commit-sha>/patches/<file>.patch
```

Never a path relative to this repo (e.g. `web/profiles/mukurtu/patches/<file>.patch`).

**Why:** this profile's own patch files are declared with paths relative to the site
root, not to itself. When a release adds a *new* patch, an in-place
`composer update mukurtu/* -W` on an already-installed site applies that patch to its
target package *before* this profile's own package update finishes extracting to disk
— so a local-path URL points at a file that doesn't exist yet, and the update fails
with "file could not be downloaded". A pinned remote URL sidesteps this entirely,
since Composer can download the patch over HTTP regardless of what's extracted
locally. See the README's "Troubleshooting" section for the failure this caused before
this convention existed.

## Adding a new patch

1. In your PR, add the `.patch` file under `patches/` and the `composer.json` entry
   pointing at that PR branch's own last commit SHA (already resolvable via
   `raw.githubusercontent.com` once pushed to GitHub, even before merge).
2. After merging to `main`, check whether the merge preserved that commit SHA. If not
   (e.g. a squash merge), push one small follow-up commit updating just that entry's
   `url` to the actual `main` merge-commit SHA — before any release tag containing this
   change is cut.

## Updating an existing patch

Only change a patch's `url` when the patch file's *content* changes — point it at the
new commit that changes the file. A patch that hasn't changed never needs its pin
touched again, even across many later releases.

## Pinned versions

Every contrib module we patch is pinned to an exact version in `composer.json`, for
example `"drupal/tagify": "2.0.6"`. A new release can change the code a patch touches,
so the patch stops applying and `composer install` fails for new sites and CI. Tagify
2.0.7 did this on 2026-12-16 (#2988). With a pin, a new release reaches sites only
through a Mukurtu release that has tested it.

The exceptions:

- `drupal/core` stays on a version range (`~11.4.x`), so sites get core security
  releases without a Mukurtu release. The nightly run (below) finds a core release that
  breaks one of our core patches.
- `drupal/og` stays on its dev branch.

When you add a patch to a contrib module, pin that module too, and add it to the
`allow` list in `.github/dependabot.yml`. When a module no longer needs a patch, return
it to a version range and remove it from the list.

### Upgrading a pinned module

Dependabot checks weekly and opens a pull request for each new release of a pinned
module. Before merging one:

1. Check that the module's patches still apply. CI fails at `composer install` if one
   doesn't.
2. If a patch no longer applies, reroll it in the same pull request. See "Updating an
   existing patch".
3. If the patch's fix is in the new release, remove the patch. Put the
   `composer patches-relock` step in the release notes, because sites keep applying a
   removed patch from their own `patches.lock.json` until they relock.

Treat a pull request for a pinned module's security release as urgent. Sites can't get
the fix until we update the pin and release.

### Nightly runs

`build-and-test.yml` runs on `main` every night. It installs Mukurtu without this
repo's `composer.lock`, as a new site does, so it finds a new release that breaks a
patch or a test. `static-analysis.yml` runs `composer audit` on `composer.lock` every
night, so it finds a new security advisory.

When a nightly run fails, it opens an issue titled "Nightly CI on main is failing", or
comments on that issue if it's already open. Fix the cause in a pull request, then close
the issue.
