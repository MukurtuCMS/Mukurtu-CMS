# Changelog

All notable changes to Mukurtu CMS are recorded here. Each entry corresponds to
a tagged release; see the
[releases page](https://github.com/MukurtuCMS/Mukurtu-CMS/releases) for the tags
themselves.

## 4.0.15

A security release. It updates OpenSpout for two advisories in spreadsheet import, and fixes two layout bugs on phones.

Security:

- OpenSpout 5.20.2 fixes GHSA-7g7f-p94m-g5hm and GHSA-pq3h-25qj-3r5g, two medium severity advisories: a crafted XLSX or ODS file uploaded for import could use up the server's memory. Mukurtu now requires it.

Behavior changes:

- A spreadsheet cell with more than 1 MiB of text now fails the import with a read error. Excel allows at most 32,767 characters in a cell.

This release also fixes two bugs on phones. Long URLs and other long words in text fields wrap instead of running past the edge of the screen. On sites with a header or front-page background image, the main menu's close button stays visible, so the menu can be closed.

The container image for this release is `ghcr.io/mukurtucms/mukurtu:4.0.15`.

To update, back up your site, run `composer update`, and then run database updates (`drush updb`). This release has no database updates. If `composer update` stops with "Your requirements could not be resolved to an installable set of packages", copy the `audit` setting from the `config` section of [mukurtu-template 4.0.3's composer.json](https://github.com/MukurtuCMS/mukurtu-template/blob/4.0.3/composer.json) into your site's composer.json, as the 4.0.14 notes describe.

## 4.0.14

A security and maintenance release. It fixes a denial of service advisory in
spreadsheet import, lets paragraph sheets add paragraphs to existing items, and
fixes Mukurtu 3 migration, import, and design settings bugs.

Security:

- OpenSpout 5.16.2 fixes GHSA-84qc-g7hh-cwgg, a high severity advisory: a
  small, crafted XLSX or ODS file uploaded for import could use up the server's
  memory. Mukurtu now requires it.
- Twig 3.32.1 fixes four security advisories.
- php-http/message 1.17.0 and egulias/email-validator 4.0.7 fix security
  advisories.
- masterminds/html5 2.12.0, which Drupal core requires, has security
  advisories, but no Drupal 11.4 release allows a fixed version yet. Mukurtu's
  Composer audit ignores them until one does.

Behavior changes:

- A paragraph sheet can add paragraphs to an existing item. Fill in Parent ID
  (an ID or UUID) and Parent type (`node` or `paragraph`), and the paragraph is
  added after the item's other paragraphs. In 4.0.13, imports ignored these
  columns.
- An original date that doesn't exist, such as `1700-02-30`, now fails with
  "Invalid date" when it's set by a CSV import or from code. Before, it saved
  and sorted as a later date.
- Import row errors can now be translated.
- Gin 5.0.18 now places the "Save as" state select in the header of content
  forms itself. It looks the same as before.

The Mukurtu 3 migration is faster, because it no longer indexes each item for
search or sends notifications as it goes. It now migrates people's birth and
death dates, digital heritage Original Dates, and dictionary word recordings,
and it migrates Person items on sites that have a related-person paragraph
attached to nothing. It no longer gives items with no location an empty map
point, or overwrites the install homepage with the Mukurtu 3 item that has the
same ID. On sites that are already migrated,
`drush mukurtu:repair-migrated-recordings` lists dictionary words whose
recordings point at the wrong media, and `--apply` fixes them.

This release also fixes several bugs. A saved custom palette reaches visitors
right away, instead of after browser and CDN caches expire. The user import
format page no longer crashes, and imports convert notification preference
labels such as "Daily". On sites that store files on S3, the visitor location
database is kept on local storage, and the status report no longer warns about
the s3fs table's character set.

It also updates Gin to 5.0.18, flat_taxonomy to 2.1.0, and Field Group to
4.1.0. The container image for this release is
`ghcr.io/mukurtucms/mukurtu:4.0.14`, and it uses PHP 8.4.29.

To update, back up your site, run `composer update`, then
`composer patches-relock` and `composer patches-repatch`, and then run database
updates (`drush updb`). This release changes the patches for Tagify, Gin, and
flat_taxonomy, which Composer doesn't apply until you relock and repatch.
This release includes 6 database updates. They:

- Update the Mukurtu 3 migration's mappings for dictionary word recordings,
  unattached related-person paragraphs, people's birth and death dates, and
  digital heritage Original Dates. Customized mappings are left alone. To get
  Original Dates for items you already migrated, run the digital heritage
  migration again with `--update`.
- Remove the empty map points that the Mukurtu 3 migration gave items with no
  location.
- On sites that store public or private files on remote storage such as S3,
  move the visitor location database to local storage.

Composer 2.9 and later won't install a package that has an open security
advisory, and Drupal core 11.4.15 requires masterminds/html5 2.12.0, which has
some. If `composer update` stops with "Your requirements could not be resolved
to an installable set of packages", copy the `audit` setting from the `config`
section of
[mukurtu-template 4.0.3's composer.json](https://github.com/MukurtuCMS/mukurtu-template/blob/4.0.3/composer.json)
into the `config` section of your site's composer.json, and run
`composer update` again. Remove it once a Drupal core release allows a fixed
version of masterminds/html5.

## 4.0.13

A security and maintenance release. It updates Drupal core for a
critical security advisory, and fixes import, Local Contexts, login, and
Turnstile bugs.

Security:

- Drupal core 11.4.15 fixes SA-CORE-2026-020, a critical information
  disclosure advisory. Mukurtu now requires it.
- Symfony 7.4.27, composer/installers 2.4.0, and Guzzle 7.19.1 fix security
  advisories.

Behavior changes:

- An import row now fails when a reference matches nothing, such as a
  misspelled title, an unknown cultural protocol name, or a paragraph ID that
  doesn't exist. Before, the value was dropped and the row reported success.
- A CSV row whose ID names an item that doesn't exist now fails, instead of
  creating an item with that ID.
- A content row can't list a paragraph that's already on another item. To
  reuse its content, import it as a new paragraph.
- Imports ignore a paragraph sheet's Parent ID, Parent type, and Parent field
  name columns. To add a paragraph to an item, list it in that item's own
  paragraph column.
- The contributed modules that Mukurtu patches are pinned to exact versions,
  so a new release of one reaches sites only in a Mukurtu release that has
  tested it.

This release also fixes several bugs. Changes to Local Contexts labels,
notices, and projects appear without a full cache clear, and a project that
fails to sync no longer stops cron. Users with two-factor authentication (the
TFA module) see the code entry page after they log in. Sites whose Turnstile
settings were lost in an earlier update no longer fail on every page.

The container image for this release is `ghcr.io/mukurtucms/mukurtu:4.0.13`.

To update, back up your site, run `composer update`, and then run database
updates (`drush updb`). This release includes 1 database update. It restores
Turnstile settings that an earlier update removed on some sites.

## 4.0.12

A feature and maintenance release. It adds 3D models as media, nested taxonomy
terms, and custom publishing workflows. It also fixes import, export, and login
bugs, and many accessibility issues.

New in this release:

- 3D models. The new 3D Model media type accepts GLB, PLY, and STL files and
  shows them in an interactive viewer, with buttons and arrow keys to turn and
  zoom, and augmented reality on supported phones. PLY and STL files are
  converted to GLB on the server. Editors can capture a model's thumbnail from
  the viewer. 3D models work in bulk upload, import and export, submissions,
  and editor embeds. Sketchfab embeds also work now, including fullscreen and
  augmented reality.
- Nested taxonomy terms. To let a vocabulary's terms nest, edit the vocabulary
  and clear Flat taxonomy. Term fields show the nesting as a tree, search
  filters show it too, term pages list content tagged with nested terms, and
  each vocabulary has its own page. Parents are kept when migrating from
  Mukurtu 3.
- Custom publishing workflows. A custom workflow chosen as Active on Publishing
  workflow now applies to content. Mukurtu Managers can create and edit custom
  workflows. Duplicate copies a workflow's transition permissions, and the
  workflow edit page has a grid that sets which roles can use each transition.
  The review queue, My content, and the status banner handle a custom
  workflow's extra review states.
- Site managers can hide a community from Browse by Community and the
  Communities pages with the new Show in listings column on Community
  organization. The community's own page stays available.
- Sub-themes of mukurtu_v4 work as the default theme. See the Sub-themes
  section of `themes/mukurtu_v4/README.md`.
- Mukurtu Managers and Administrators who can view an item are notified when a
  comment on it needs approval.

Behavior changes:

- An import row that adds a cultural protocol the importer can't apply now
  fails with an error, instead of saving the item without that protocol.
- The default taxonomy import templates use semicolons between values.
- Search treats underscores as word breaks, so long file names are no longer
  indexed as one word. Database search indexes are queued for reindexing.
- The login CAPTCHA is added on every attempt, so it no longer disappears after
  a failed login. Cloudflare Turnstile and Google reCAPTCHA now load when a site
  uses them.
- A sub-theme can no longer replace mukurtu_v4's icons with its own `images`
  folder, and it needs its own logo uploaded.

This release also fixes several bugs and accessibility issues. Exports use the
list picked in the Export list dropdown, and export bulk actions work with
Select all results. Import errors no longer show raw HTML tags. The Community,
Collections, and Word Lists filters show Osage and other non-Latin names
correctly. Community and protocol role blocks show each member their own
roles. Media thumbnails keep their alt text, and existing thumbnails get alt
text. Status messages are no longer marked as page footers. The member search
works with a keyboard and screen reader, and nested Tagify suggestions announce
their parent terms. The Basic HTML editor accepts the Alignment button, and
Mukurtu Dashboard is a working link in the admin sidebar.

We now recommend turning off browser form validation, so that Mukurtu shows all
form errors together in your site's language. See "Turn off browser form
validation" in the README.

To update, back up your site, run `composer update`, then
`composer patches-relock` and `composer patches-repatch`, and then run database
updates (`drush updb`). This release adds a patch to the Tagify module, which
Composer doesn't apply until you relock and repatch. `composer update` also
installs Tagify 2.0.6 and Guzzle 7.18.0, which fixes security advisories. This
release includes 24 database updates. They:

- Add the 3D Model media type, and allow 3D models in editor embeds, bulk
  import and export, and submissions.
- Allow fullscreen and augmented reality in Full HTML iframes, and add
  Sketchfab to the cookie consent manager.
- Show nesting in the Browse, Dictionary, and Manage content filters and on
  term pages.
- Let Mukurtu Managers create and edit custom publishing workflows, and reset
  the active workflow to the one that controls protocol-controlled content.
- Give existing media thumbnails alt text.
- Fix the login CAPTCHA and stop the cookie consent manager from blocking
  Turnstile and reCAPTCHA.
- Queue search indexes for reindexing with the new word breaks.

## 4.0.11

A security, feature, and maintenance release. Update as soon as you can. It
requires Drupal core 11.4.14 or later, which fixes the highly critical access
bypass issue SA-CORE-2026-019, and Twig 3.31.1 or later, which fixes 10 Twig
security advisories. It also adds bulk editing and fixes many accessibility
issues.

New in this release:

- Bulk editing. Mukurtu Managers and people with the new Bulk Editor role can
  change many items of one type at once from Dashboard > Bulk edit content and
  Dashboard > Bulk edit media. They can change field values, add or remove
  cultural protocols with a warning before anyone loses access, add items to or
  remove them from collections and word lists, and edit selected items one by
  one in a grid, including image alternative text.
- Import and export have Collections and Word Lists columns, so you can add an
  item to collections, or a word to word lists, from the item's own row.
- Browse cards show an icon when the item has more than one media asset.
- Paragraphs, such as Biography sections and Word Entries, have arrow buttons
  to move them without dragging.
- SoundCloud media saved without a name gets the track title.
- A warning explains why media can't be added when the person has no cultural
  protocol that allows it.

Access changes:

- Term names are hidden from people who can't see the term's content, in every
  field, view, and API that shows them, not only on term pages. Terms used on
  media, paragraphs, and drafts count as visible to people who can see that
  content.
- JSON:API caches protocol and community lists separately for each set of
  memberships. JSON:API isn't turned on by default.

Mukurtu 3 migration changes:

- Unpublished Mukurtu 3 content is migrated as drafts instead of published.
- Protocols are migrated before protocol memberships, and the migration stops
  when a community or protocol fails.

This release also fixes several bugs and accessibility issues. Filters on
Browse, Digital Heritage, and Dictionary wait for Apply instead of reloading
the page. Focus returns to the button that opened a media library or entity
browser, and stays inside the cookie consent window. Gin pages show focus and
icons in forced colors mode. Tagify suggestion lists stay with their field and
are easier to read. Several layouts work better at phone widths, and visitor
locations save again with Visitors 2.34.

To update, back up your site, run `composer update`, then
`composer patches-relock` and `composer patches-repatch`, and then run database
updates (`drush updb`). This release adds a patch to the SoundCloud media
module, which Composer doesn't apply until you relock and repatch.
`composer update` also installs Drupal core 11.4.14, Twig 3.31.1, league/csv
9.29.1, which fixes a denial of service advisory, and a new dependency: Views
Bulk Edit. This release includes 14 database updates.
They:

- Add the Bulk Editor role and let Mukurtu Managers use bulk editing.
- Add the Bulk edit content and Bulk edit media pages, with field editing,
  cultural protocol actions, collection and word list actions, and one-by-one
  editing.
- Turn on Mukurtu Export, which one-by-one editing needs.
- Make the Browse, Digital Heritage, and Dictionary filters wait for Apply.
- Add the Collections and Word Lists columns to the default import templates
  and export settings.
- Migrate unpublished Mukurtu 3 content as drafts, and migrate protocols before
  protocol memberships.

## 4.0.10

A security release. Update as soon as you can. It requires Drupal core 11.4.13
or later, which fixes the critical remote code execution issue SA-CORE-2026-017
and the moderately critical issue SA-CORE-2026-018.

To update, back up your site, run `composer update`, and then run database
updates (`drush updb`). This release has no database updates.

## 4.0.9

A feature and maintenance release. It adds search suggestions, XLSX and ODS import and export, a floating character palette for entering characters without the proper keyboard layout, manual ordering for the Collections page, and redesigned article tools. It also tightens several access checks and fixes accessibility issues.

New in this release:

- Search suggestions. Browse, Digital Heritage, and Dictionary suggest words
  as you type, and the header search suggests items grouped by content type.
  Suggestions only come from content the person can see.
- Import and export support XLSX and ODS files as well as CSV. Overlapping
  import runs no longer mix their results, failed rows show their row number,
  and large files import in chunks.
- An optional floating character palette for entering characters without the
  proper keyboard layout. It's turned off until an administrator turns it on.
- Mukurtu Managers can set the order of collections on the Collections page at
  Dashboard > Collection order, and reset it to alphabetical.
- Articles use the same full-page layout as other content, and have Article
  Tags, Media Assets, an Articles page, and a Latest Articles block for landing
  pages.
- An optional related content preview in item sidebars.
- Remote videos start and stop at the times in their URL, and media stops
  playing when the viewer leaves its slide.
- Stacked content warnings have one title and one instruction, screen readers
  announce them, and they fit on cards and small media.

Access changes:

- Content revision history is limited to administrators and Mukurtu Managers.
- Category and other term names are hidden from people who can't see any of
  the term's content.
- Adding an item to a collection or multipage item needs view access to it.
- Importing paragraphs needs the right to create content.
- A steward of any protocol on an "All" item can edit it if they can see it.
- Mukurtu Managers can open the Google Tag, cookie consent, Not Found page, and
  bot protection settings linked from the dashboard.

This release also fixes several bugs and accessibility issues. File fields
keep keyboard focus after an upload or removal, upload size limits apply to
each file, and too-large files get a plain error message. CSV import no longer
merges rows that share a title. The Communities and Cultural Protocols page
shows every community you can see, and the map drawing toolbar announces its
active mode.

Article images aren't migrated from Mukurtu 3. An image media item needs a
cultural protocol, and articles don't have one. On updated sites, the article
Image field is deleted if no article uses it. If articles use it, the field and
its images stay, but the field is removed from the article form.

To update, back up your site, run `composer update`, and then run database
updates (`drush updb`). `composer update` also installs Symfony 7.4.23, which
fixes 12 Symfony security advisories, and two new dependencies:
Search API Autocomplete and OpenSpout. This release includes 15 database
updates. They:

- Limit content revision history to administrators and Mukurtu Managers.
- Let Mukurtu Managers open the admin-only settings linked from the dashboard.
- Show categories only to people who can see their content.
- Rename the default media thumbnail settings so configuration imports work.
- Make sample sentences collapsible on the dictionary word edit form.
- Remove the click-through instruction from the default deceased-person
  content warning text.
- Replace article Category and Keywords with Article Tags, add Media Assets,
  hide the Body and Image labels on article pages, and map Mukurtu 3 article
  categories and tags into Article Tags.
- Add the Articles page and the Latest Articles block, and offer the block on
  landing pages.
- Add the character palette setting, turned off.
- Turn on search suggestions for Browse, Digital Heritage, and Dictionary.
- Add manual ordering for the Collections page. The page stays alphabetical
  until someone sets an order. On Solr sites, this queues the whole Solr index
  for reindexing. Cron works through it in batches; run
  `drush search-api:index` to finish sooner.

## 4.0.8

A security and maintenance release. It fixes two security issues, and fixes
new installs that failed after migrate_source_csv 3.10 was released.

Security fixes:

- Map popups now show location descriptions as plain text. Before this
  release, HTML in a location description ran in the browser of anyone who
  opened the popup.
- Cached lists of media, communities, and protocols no longer show one user's
  results to another user who has the same roles.

This release also updates symfony/mime to 7.4.22 for CVE-2026-45070.

New in this release: logged-in users can search for addresses on map fields,
browse facet headers show plus and minus collapse indicators, and record and
page titles appear as headings instead of in the digital heritage sidebar. The
consent popup is now a dialog that fits narrow screens, and screen readers
announce multipage page changes.

This release also fixes several bugs. Image media imports work again,
collection creators can open an empty Collections page, and related content
shows on dictionary words that have several media items. The Media type filter
lists SoundCloud and remote video under Audio and Video.

To update, back up your site, run `composer update`, and then run database
updates (`drush updb`). If `composer update` stops with "No available patcher
was able to apply patch" for migrate_source_csv, run `composer patches-relock`
and try again. This release includes 6 database updates. They:

- Turn off the CAPTCHA setting "Add CAPTCHA challenges on all forms." CAPTCHA
  still protects the login, registration, and password reset forms. If you use
  configuration sync, export your configuration after updating, or a later
  import turns the setting back on.
- Let logged-in users search for addresses on map fields.
- Remove the title from the digital heritage sidebar, since it repeats the page
  title.
- Remove the saved Mukurtu 3 database credentials.
- Reindex search so SoundCloud and remote video count as Audio and Video.
- Re-save all views so cached lists of media, communities, and protocols vary
  by membership.

## 4.0.7

A security and maintenance release. It requires CAPTCHA 2.0.11 or later, which
fixes the security issue SA-CONTRIB-2026-281, and fixes the database update
failure some multilingual sites hit when updating to 4.0.6. It also fixes
several bugs and accessibility issues, and raises the minimum versions of Drupal
core (11.4.10), Gin (5.0.16), and Leaflet (10.4.13) to the security-fixed
releases that 4.0.6 recommended.

If `drush updb` stopped at `mukurtu_core_update_40214` on 4.0.6, update to 4.0.7
and run database updates again. If you skipped that update instead, run it
with:

```
drush php:eval '\Drupal::moduleHandler()->loadInclude("mukurtu_core", "install"); mukurtu_core_update_40214();'
```

New in this release: arrow buttons to reorder Entity Browser items without
dragging, an explanation when a protocol or community can't be deleted, and an
option for admins to dismiss the dashboard migration panel. Community managers
can now delete communities, and comments show the author's display name.

To update, back up your site, run `composer update`, and then run database
updates (`drush updb`). This release includes 8 database updates. They:

- Point the add content links at Drupal's standard /node/add pages.
- Remove unused settings that fail configuration schema checks.
- Remove two unused notification fields that an earlier update left partly
  deleted. The status report lists them as needing to be uninstalled. Run cron
  (`drush cron`) afterward to remove their database tables.
- Set communities with an invalid page visibility to Community only, so they
  are no longer hidden.
- Map Mukurtu 3 community visibility to valid values, and give Mukurtu 3
  language stewards the Community Manager role in their language communities.
- Delete memberships left behind by deleted communities and protocols.
- Mark the Mukurtu 3 migration setup task done on sites that no longer need it.

## 4.0.6

A security and feature release. Update as soon as you can, and make sure the
update includes Drupal core 11.4.10 or later, which fixes the critical remote
code execution issue SA-CORE-2026-014. Run a full `composer update`: updating
only `mukurtu/mukurtu` does not update Drupal core. The release also updates
Gin to 5.0.16 (SA-CONTRIB-2026-219) and Leaflet to 10.4.13
(SA-CONTRIB-2026-204).

New in this release: caption and subtitle tracks for uploaded video, home page
and header background images, a carousel option for Featured Content blocks,
optional roles on Creator, Contributor and People fields, translation status
pages, right-to-left languages, and visitors by city on the visitor map. Search
now finds words in more writing systems. Notification emails are now opt-in for
new accounts, and the Masquerade module is included by default. The release
also includes many accessibility fixes.

To update, back up your site, run `composer update`, and then run database
updates (`drush updb`). This release includes 34 database updates. Most add
settings or fields. These ones affect how the update runs:

- Search tables are converted to utf8mb4 so they can store characters such as
  emoji and Osage letters. On a site with a large search index, this step can
  take a while.
- All search indexes are queued for reindexing. Search and browse results are
  incomplete until reindexing finishes, so run cron (`drush cron`) until it
  does.
- Browse and search pages that showed every translation of an item now show one
  item per language.
- The Masquerade module is installed.
- New accounts default to "Do not send emails" for notifications. Existing
  accounts keep their setting.
- Migrated group memberships whose edit forms failed to load are repaired.

After the update, cron starts filling in locations for past visits on the
Visitors pages. This runs in the background over several cron runs.

## 4.0.5

A maintenance release with bug fixes, accessibility improvements, and fixes to
CSV import and export. It also requires Drupal core 11.4.8 or later, which fixes
the security issue SA-CORE-2026-013.

To update, run `composer update` and then run database updates (`drush updb`).
This release includes 11 database updates. They:

- Let logged-in users open the entity browsers they need, including the
  collection browser.
- Add missing columns to the default CSV export settings, and ignore the Default
  translation column in the default import templates.
- Install the content_translation module, which CSV import needs.
- Point the Landing Pages URL alias pattern at landing pages. Existing landing
  pages get an alias the next time they're saved.
- Merge identical names in Other Names on Person records and in Other Place
  Names on Place records.
- Remove the duplicate, unlabeled Glossary Entry filter from the Dictionary
  page.
- Fix the chart report links on the Visitors page, and hide contextual admin
  links in the categories view.
- Download the DB-IP fallback geolocation database. This step needs outbound
  internet access during `drush updb`.

## 4.0.4

A maintenance release fixing two defects in the Mukurtu 3 migration. Sites that
have not yet migrated should update before running it.

If you already migrated on 4.0.3, check two things: your administrator account
(user 1) may have lost its roles, which you can restore under People; and any
Mukurtu 3 user whose username was already in use on this site was not migrated,
and is imported under a numbered name if you run the migration again.

No special upgrade steps are required; update as usual.

## 4.0.3

A maintenance release with bug fixes and accessibility improvements. Sites
migrating from Mukurtu 3 should update to this release before running the
migration: it fixes legacy users being skipped or merged onto existing
accounts, and the administrator account (user 1) not being migrated. No
special upgrade steps are required; update as usual.

## 4.0.2

A maintenance release with bug fixes and accessibility improvements. No
special upgrade steps are required; update as usual.

## 4.0.1

A maintenance release with no new features. It removes the database updates that
accumulated during the 4.0.x beta period, so new sites start from a clean
baseline.

**Sites must update to 4.0.0 before updating to 4.0.1.** The updates 4.0.0
shipped no longer exist in 4.0.1, so a site that skips it will report no pending
updates while continuing to run against out-of-date configuration. See the
instructions for passing through a version in [README.md](README.md).

For sites already on 4.0.0, updating to 4.0.1 changes nothing and runs no
database updates.

## 4.0.0

The first public release of Mukurtu CMS 4.

Mukurtu 4 is a Drupal 11 distribution and a rewrite rather than an upgrade of
Mukurtu 3. Sites running Mukurtu 3 migrate into it rather than updating in
place.

Development history prior to this release is in the commit log and in the
`4.0.0-beta*` and `4.0.0-rc` tags on the
[releases page](https://github.com/MukurtuCMS/Mukurtu-CMS/releases). Those
releases were for testing and feedback and are not consolidated here.

For how to install or update a site, see [README.md](README.md).
