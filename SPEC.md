# SPEC: Performant Unused Media

<!-- This file moves to a public repo. Facts about other plugins only: nothing about the companies behind them, and nothing about our plans. -->

| Field | Value |
| --- | --- |
| Slug | `performant-unused-media` (free on WordPress.org: yes, the plugin API returned "Plugin not found", checked 2026-12-25) |
| Status | draft |
| Category | site-health-performance |
| Last updated | 2026-12-25 |
| Minimum versions | WordPress 6.8, PHP 8.0 (factory `research/PRODUCTION_PROFILE.md`). No store plugin is needed: a store's image sources are read only when one is active (§9) |
| Research | factory `research/performant-unused-media.md` (figures of 2026-12-25) |
| Prefix | `perfum_` (options, hooks, meta, table); namespace `Performant\UnusedMedia`; REST `performant-unused-media/v1` |

## 1. One-liner

Finds media files nothing on your site uses, shows the proof for each, and holds them for 30 days before anything is deleted.

(121 characters.)

## 2. The problem and who has it

Uploads grow for years: old banners, duplicates, images from deleted pages. They cost disk space, backup time and transfer time. Owners want them gone, but fear deleting a file that a page, a widget, a product or a page builder still uses, because the visitor then sees a broken image and the owner may not notice for weeks.

| User | Job they hire it for | How they'll judge it |
| --- | --- | --- |
| Site owner | Free disk space and shrink backups without breaking a page | Every file it calls unused really is unused, and it shows where it looked |
| Agency or developer | Clean a client's library with a record of what was done | A held file can be put back with one click; a count, a confirmation and a CSV for anything deleted |
| WooCommerce store owner | Remove old product images safely | Product gallery, variation and category images count as used |

## 3. Evidence: the pains we fix

From the first page of 1–2★ reviews of the closest large plugin (read 2026-12-25; not a full count), and its plugin page.

| # | Pain (their words) | Source links | Our answer |
| --- | --- | --- | --- |
| P1 | A used file is called unused: "Flagged images that were in use", "Too many false positives" | [reviews, 1★](https://wordpress.org/support/plugin/media-cleaner/reviews/?filter=1) | Each file gets one of three states with the proof; a source we cannot read makes the answer "Can't tell", never "Unused" (F2, F3; Must never 2) |
| P2 | Files are lost: "Trashed many active images", "This thing just deleted half the images on the website", "Deletes current images" | [reviews, 1★](https://wordpress.org/support/plugin/media-cleaner/reviews/?filter=1) | Nothing is deleted at first. A hold leaves the file in place, so a missed reference still shows its image; delete is a separate step after 30 days, with a re-scan, a count and a confirmation (F4, F6; Must never 1, 3) |
| P3 | Page builders are missed: "Not suitable for Elementor Danger", "Free version doesn't do anything if you use elementor" | [reviews, 1★](https://wordpress.org/support/plugin/media-cleaner/reviews/?filter=1), [filter=2](https://wordpress.org/support/plugin/media-cleaner/reviews/?filter=2) | Every post meta value is read, which reaches Elementor's data; a page builder we have not tested is detected and turns the answer for every file to "Can't tell" (F2; §11) |
| P4 | The basic job is behind a paid gate: "useless without pro licence", "Free version is useless" | [reviews, 1★](https://wordpress.org/support/plugin/media-cleaner/reviews/?filter=1) | Find, evidence, hold, restore and delete are all in the free plugin (§7) |
| P5 | Big libraries time out (the usual failure of a scan in one request) | Reasoning from the leaders' design, not a quoted review; to confirm on the large fixture (§12) | The scan is batched and resumable, and shows progress (F1; Must never 4) |

## 4. Competitors and our angle

Read on 2026-12-25 from the WordPress.org plugin API; no plugin was installed.

| Plugin | Active installs | Last updated | Rating | Does well | Falls short |
| --- | --- | --- | --- | --- | --- |
| [Media Cleaner](https://wordpress.org/plugins/media-cleaner/) | 90,000+ | 2026-12-15 | 4.6/5 (786) | The most used dedicated plugin | 60 of 786 ratings (7.6%) are 1–2★; reviews name wrongly flagged and deleted images and builder support |
| [Media Hygiene](https://wordpress.org/plugins/media-hygiene/) | 4,000+ | 2026-10-12 | 4.2/5 (41) | Finds unused media | Not read in detail (§15) |
| [Image Source Control](https://wordpress.org/plugins/image-source-control-isc/) | 3,000+ | 2026-12-09 | 4.6/5 (42) | Image credits; also lists unused images | Its main job is credits, not clean-up |
| [Safe Media Cleaner](https://wordpress.org/plugins/devdome-safe-media-cleaner/) | 500+ | 2026-12-15 | 5.0/5 (3) | New | Too few ratings to judge |
| [Unused Media Checker](https://wordpress.org/plugins/unused-media-checker/) | 300+ | 2026-12-08 | 5.0/5 (1) | New | Too few ratings to judge |

**Our angle in one sentence:** every file shows the proof, anything we cannot tell is kept, and a held file stays where it is until you choose to delete it, all in the free plugin.

**Parity with the closest competitor's free version** (Media Cleaner). Only its WordPress.org page and review text were read on 2026-12-25; its free and paid split was not (§15 item 1), so this table lists what the page and reviews show. Media Cleaner's free plugin is read before the WordPress.org submission, and any free feature missing from this table then becomes a row.

| Their free version | Ours (v0.1 / later / not doing) | Where |
| --- | --- | --- |
| Scan the media library for files not used in content | v0.1, with three states and the evidence | F1, F2 |
| Move unused files to a trash and restore them | v0.1: a hold that leaves the file in place | F4, F5 |
| Delete the unused files | v0.1: only after 30 days in the hold | F6 |
| Find files in the uploads folder with no media entry | later: v0.1 does not list them | §7 |
| Page builders (reviews say the free version does not cover Elementor) | v0.1: generic scan of all post meta, which includes Elementor's data; other builders give "Can't tell" | F2, §11 |
| Find files in the uploads folder with no media entry (the "later" row above) | **v0.2**: a read-only list with evidence; no action on those files | F9 |
| Scheduled scans (named "later" in §7) | **v0.2**: daily or weekly, scan only, off by default | F10 |
| Multisite network scan (named "later" in §7) | **v0.2**: a network page that scans each subsite in turn | F11 |

## 5. Search keywords

| Field | Value |
| --- | --- |
| Head keyword phrase (in the name) | Unused Media |
| Tags (up to 5) | unused media, unused images, delete unused images, media library, disk space |
| Other phrases for the readme | delete unused images wordpress; media cleaner alternative; unused media elementor; wordpress uploads folder too big |

How these were chosen: from the research's seed searches and the competitors' names. Search volumes were not measured (factory `research/METHOD.md`, known limits). `media cleaner` is a descriptive phrase people type, used as a tag and in the readme, not as the first word of the name (NAMING rule 4).

## 6. Must never

On top of STANDARDS §1. The closest competitor deletes what it flags; rules 1 and 3 are stricter on purpose, because wrongly deleted files are the pain in §3.

1. **Delete in bulk without a count and a confirmation.** Every delete shows the number of files and needs that number typed; no automatic delete exists (F6).
2. **Offer for hold or delete a file referenced anywhere it knows, or any "Can't tell" file.** Only "Unused" files can be held; only files held 30 days or more can be deleted, and a re-scan runs just before the delete (F2, F3, F6).
3. **Delete a file that was held less than 30 days,** or one the re-scan now finds used or "Can't tell" (F6).
4. **Scan, hold or delete in one long request.** Work runs in batches that are time-limited and resumable (F1; STANDARDS N8).
5. **Move, rename or edit a file or an entry on hold.** Holding sets a flag; the file stays at its address (F4).
6. **Touch files it does not own:** other plugins' folders in `uploads`, files with no media entry, or anything outside `uploads` (STANDARDS N9).
7. **Treat a missing local file (media offloaded to a remote service) as unused.** It is "Can't tell" (F3).
8. **Load on a normal page.** No query, script or style of ours on the front end (§10).
9. **Call outside the site or send data** (§13).

## 7. Scope

What v0.1 does, all of it free.

| Capability | In v0.1 |
| --- | --- |
| A scan in batches, with progress, cancel and resume | yes (F1) |
| Reference sources: post content (classic, block attributes, gallery shortcodes and blocks, `wp-image-N` classes, URLs including resized sizes), featured images, all post meta, options and widgets, theme mods, site icon and logo, WooCommerce product gallery, variation and category images | yes (F2) |
| Three states per file and the list of places that use it | yes (F2, F3) |
| Hold a file (a reversible flag) and restore it | yes (F4, F5) |
| Permanently delete files held 30 days or more, with a re-scan, a typed count and a CSV | yes (F6) |
| A list that can be filtered by state and sorted by size, with the total disk space | yes (F7) |
| Copy diagnostics | yes (F8) |
| A function and filter so other plugins can declare that they use a file | yes (§9) |

**Not doing (v1), and why:**
- **Files in `uploads` with no media entry:** deleting them is the riskiest action and nothing in WordPress says whose they are. Later, as a list only.
- **Scheduled scans, automatic hold or delete, multisite network scan:** later.
- **Builders other than what the generic scan reaches:** added only with a test fixture each (§15 item 2). Until then the answer is "Can't tell".
- **Removing unused image sizes or compressing:** other jobs.
- **A settings page:** the 30-day period is a constant with a filter, not a setting (design-guidance 13).
- **Anything that deletes without a person choosing it.**

### v0.2

What v0.2 adds, all of it free. The v0.1 lines above marked "later" (the uploads list, scheduled scans and the multisite network scan) become these rows; the v0.1 text is not changed. Must never 6 stays: F9 only reads directory listings, and acts on no file.

| Capability | In v0.2 |
| --- | --- |
| A read-only list of files in the standard `uploads` folders with no media entry, with the same three-state evidence | **v0.2** (F9) |
| A scan that starts by itself, daily or weekly, off by default, and only scans | **v0.2** (F10) |
| A network page for a multisite network: scan all subsites one at a time, counts per subsite | **v0.2** (F11) |

**Not in v0.2:** automatic hold or delete, an email or other notice off the site when a scan ends, and any action on a file with no media entry. They are listed for Mike in the pull request, not written into this spec. Pro candidates stay where they are.

## 8. User flows and acceptance criteria

1. **F1 Scan.** Media → Unused Media → "Scan". A job runs in batches (STANDARDS N8) and the screen shows progress.
   - [ ] Given 20,000 media entries and 5,000 posts, when the owner starts a scan, then the start request returns in under one second and no single batch runs longer than its time limit (§10).
   - [ ] Given a scan is running, when the owner closes the tab and returns, then progress is shown and the scan continues from its cursor.
   - [ ] Given a scan is running, when the owner chooses "Cancel", then it stops after the current batch and the previous result is kept.
   - [ ] Given a batch fails (a database error), then the scan stops, the screen shows the cause, and "Resume" continues from the last good cursor.
   - [ ] Given a user without `manage_options`, when calling a scan route, then the request is refused (nonce and capability).
2. **F2 The evidence.** Each file is "Used", "Unused" or "Can't tell", with its places.
   - [ ] Given a file inserted in a block's `id` attribute, in a classic `wp-image-N` class, in a gallery shortcode, as a featured image, in a widget, in a theme mod, as the site icon or logo, in a post meta value (an Elementor-style JSON value) or in a WooCommerce product gallery, variation or category image, when the scan ends, then the file is "Used" and the list names each place, with a link to edit it.
   - [ ] Given a page uses only a resized URL (`photo-300x200.jpg`), when the scan ends, then the original `photo.jpg` is "Used".
   - [ ] Given a file is the parent-attached file of an existing post (uploaded to it), then it is "Used" with the place "Attached to <title>".
   - [ ] Given a file is referenced only in a post revision, a draft or a trashed post, then it is "Used" and the place says so.
   - [ ] Given a file no source mentions, then it is "Unused" and the row says which sources were checked.
   - [ ] Given a plugin's code declares a file with the filter `perfum_used_attachment_ids`, then it is "Used" with that plugin named.
3. **F3 "Can't tell" keeps the file.**
   - [ ] Given a page builder that is active and not on the tested list, when the scan ends, then every file that is not found "Used" is "Can't tell" and the screen names the builder.
   - [ ] Given a source that cannot be read (a meta value that fails to decode, or larger than the read limit), then files not found "Used" are "Can't tell", and the screen says what could not be read.
   - [ ] Given an entry whose local file is missing (offloaded media), then it is "Can't tell" with the cause.
   - [ ] Given a file is "Can't tell", then it has no "Hold" or "Delete" action, and a direct request to hold it is refused.
4. **F4 Hold.** Select "Unused" files → "Hold".
   - [ ] Given 12 "Unused" files are selected, when the owner chooses "Hold", then a confirmation shows "Hold 12 files (3.4 MB)?", and after it a flag with the time is set on each entry; no file is moved, renamed or edited.
   - [ ] Given a held file is requested on the front end, then it still loads.
   - [ ] Given a file selected was found "Used" since the scan (the post changed), when holding, then it is skipped with a message and not held.
   - [ ] Given a held file is edited or used again in a new post, then the next scan shows it "Used" and it leaves the hold list with a note.
5. **F5 Restore.** A held file → "Restore".
   - [ ] Given a held file, when the owner chooses "Restore", then the flag is removed and nothing else changes.
   - [ ] Given the owner restores 50 files, then the count is confirmed and all flags are removed in batches.
6. **F6 Permanent delete.** Only on the "Held" tab, for files held 30 days or more.
   - [ ] Given files held 29 days, then "Delete" is not offered and a direct request is refused.
   - [ ] Given 8 files held 30 days or more, when the owner chooses "Delete", then a re-scan of just those files runs first; files now "Used" or "Can't tell" are left out and named.
   - [ ] Given the re-scan passes for 7 files, then the screen shows "Permanently delete 7 files (2.1 MB)? Type 7 to confirm." and nothing is deleted until 7 is typed.
   - [ ] Given the confirmation, then each file is deleted with `wp_delete_attachment` (sizes and meta included) in batches, and a CSV of the deleted files (ID, file name, size, held date, deleted date, user) is offered for download.
   - [ ] Given the user lacks `delete_posts` for an attachment (`delete_post` capability), then that file is skipped with a message.
   - [ ] Given the folder of a held file is not writable, then that file is skipped with "The uploads folder is not writable, so this file was kept."; its entry, file and hold stay, and it is not in the CSV (provisional, #76).
   - [ ] Given a delete batch fails midway, then the screen lists what was deleted and what remains, and the CSV holds what was deleted.
7. **F7 The list.** Tabs: All, Used, Unused, Can't tell, Held.
   - [ ] Given a scan, then each tab shows its count; "Unused" shows the total disk space, sizes included.
   - [ ] Given no scan yet, then the screen says so and shows "Scan"; given an empty library, then it says "No media files".
   - [ ] Given the large fixture, then a page of 50 rows loads within the budget (§10).
8. **F8 Diagnostics.**
   - [ ] Given "Copy diagnostics", then the text holds the plugin, WordPress, PHP and WooCommerce versions, the active builders and whether each is tested, the last scan's date and counts, and no file names.
   - [ ] Given the Site Health info section, then the same block is present.

**v0.2 flows** (continuing the numbering):

9. **F9 Files with no media entry (v0.2).** Media → Unused Media → "Find files with no media entry". A list only: it reads names, sizes and dates, and nothing in it can hold, move or delete a file (Must never 5 and 6 stay).
   - [ ] Given an `uploads` folder with 100,000 files, when the owner starts the listing, then the start request returns in under one second and no batch runs longer than its limit (§10); progress, cancel and resume work as in F1.
   - [ ] Given a file in a year/month folder that is not the file or a size of any media entry, when the listing ends, then it is in the "No media entry" view with its path, size and date.
   - [ ] Given a file that a post, option or other source uses by its path, then it is shown "Referenced" with the places; given a file no source mentions, then "Not referenced", with the sources checked; given an untested builder or an unreadable source (F3), then "Can't tell".
   - [ ] Given other plugins' folders, a file or size that belongs to a media entry, a folder in `perfum_orphan_ignored_folders` or a symlink, then they are not listed.
   - [ ] Given the "No media entry" view, then it shows the count and total size, and there is no Hold, Restore or Delete action; a direct request to act on a listed file is refused.
   - [ ] Given no listing yet, then the view says so and shows the button; given none found, then it says "No files without a media entry"; given a folder that cannot be read, then it names the folder and lists the rest.
   - [ ] Given a user without `manage_options`, when calling an orphan route, then the request is refused.
10. **F10 Scan automatically (v0.2).** A select on the Unused Media screen: Off (default), Daily, Weekly. It only starts a scan; it never holds or deletes (Must never 1, 2, 3).
   - [ ] Given "Weekly", when the time comes, then a scan starts through the planner, in batches as in F1, and the screen shows the date of the last run and the next.
   - [ ] Given a scan is already running or has failed and waits for "Resume", when the time comes, then no second scan starts and the screen says why.
   - [ ] Given a scheduled scan ends, then the new counts show, and no file is held or deleted and no email is sent.
   - [ ] Given "Off" is chosen or the plugin is deactivated, then the scheduled step is removed.
   - [ ] Given the host has disabled the scheduler, then the screen says the schedule cannot run and "Scan" still works.
   - [ ] Given a user without `manage_options`, when calling the schedule route, then the request is refused.
11. **F11 Network scan (v0.2).** Network Admin → Settings → Unused Media, for a multisite network. Each subsite keeps its own results and its own media; the network page reads counts and starts scans.
   - [ ] Given a network of 40 subsites, when the super admin chooses "Scan all sites", then one subsite is scanned at a time in its own context, and the page shows each subsite's progress, last scan and counts.
   - [ ] Given a subsite's scan fails or the subsite is deleted meanwhile, then that subsite shows the cause and the others continue.
   - [ ] Given the network page, then each subsite links to its own Unused Media screen; there is no Hold, Restore or Delete on the network page.
   - [ ] Given a subsite owner (not a super admin), then the network page and routes are refused; their own screen works as in v0.1.
   - [ ] Given a single site (no multisite), then the network page does not exist.

## 9. Design

**Components** (one job each; the shared core is outside this list):

| # | Component | Responsibility | Depends on |
| --- | --- | --- | --- |
| 1 | `Scan\Planner` | Defines the scan's phases and cursors and enqueues batches | Job runner (C5) |
| 2 | `Scan\Index` | Lists each media entry and the names of its file and sizes, for matching | WordPress |
| 3 | `Sources\Content` | Finds references in post content (blocks, classes, shortcodes, URLs) | 2 |
| 4 | `Sources\Meta` | Finds references in post meta, including featured images and JSON values | 2 |
| 5 | `Sources\Options` | Finds references in options, widgets, theme mods, site icon and logo | 2 |
| 6 | `Sources\WooCommerce` | Reads product gallery, variation and category images, only when WooCommerce is active | 2 |
| 7 | `Sources\Declared` | Applies `perfum_used_attachment_ids` | 2 |
| 8 | `Scan\Classifier` | Combines sources into Used, Unused or Can't tell, with the evidence | 3 to 7 |
| 9 | `Results\Store` | The results table, the evidence rows and retention | WordPress |
| 10 | `Hold\Holder` | Sets and removes the hold flag; checks state before holding | 8, 9 |
| 11 | `Hold\Deleter` | Re-scan, confirmation check, batched deletion, the CSV | 8, 10 |
| 12 | `Admin\Screen` | The Media submenu, tabs, list, progress and confirmations | 9, 10, 11 |
| 13 | `Api` | The REST routes and `perfum_` functions | 1, 9, 10, 11 |
| 14 | `Lifecycle` | Requirement check, table creation and verification, uninstall, diagnostics | WordPress |

**Reference matching:** a file is matched by media ID (in block attributes, classes, shortcodes, meta values and settings) and by its path under `uploads`, for the original and every size listed in its metadata. A size suffix such as `-300x200` in a URL counts as the original. A file is never matched by name alone when two entries share it; both are "Used" (unknown means keep).

**Data:**

| Setting / stored data | Where stored | Default | Removed on uninstall? |
| --- | --- | --- | --- |
| Hold flag and time | post meta `_perfum_held` (a time) on the media entry | absent | Yes, unless "Keep data" is ticked |
| Scan result: media ID, state, size, scan ID | custom table `{prefix}perfum_results`, indexed on state and ID | empty | Yes, unless "Keep data" is ticked |
| Evidence: media ID, source type, source ID, label | custom table `{prefix}perfum_evidence`, indexed on media ID; at most 20 rows per file, plus a count | empty | Yes, unless "Keep data" is ticked |
| Scan state and cursor | option `perfum_scan` (autoload off) | none | Yes |
| Deleted-files record for the CSV | table `{prefix}perfum_deleted`; kept 90 days, at most 10,000 rows (oldest first out) | empty | Yes, unless "Keep data" is ticked |
| Keep data on uninstall | option `perfum_keep_data` | off | Yes |

**Hooks and REST:** routes under `performant-unused-media/v1`, each requiring a nonce and `manage_options`: `POST /scan` (start), `POST /scan/cancel`, `POST /scan/resume`, `GET /status`, `GET /items` (page, state, order), `POST /hold`, `POST /restore`, `POST /delete` (needs `confirm` equal to the count), `GET /deleted.csv`. Developer API: function `perfum_is_used( $attachment_id )` (reads the last result); filters `perfum_used_attachment_ids` (add IDs that code knows are used), `perfum_hold_days` (default 30; never below 30 in v0.1, so Must never 3 holds), `perfum_untested_builders` (the detected builders list).

**Admin UI:** one submenu, Media → Unused Media. Empty, scanning, scan failed, partial ("Can't tell" shown first with the cause) and finished states. Native WordPress list table (C3). No notices outside the screen, no dashboard widget.

**v0.2 components** (continuing the table above; nothing in 1 to 14 is reworded):

| # | Component | Responsibility | Depends on |
| --- | --- | --- | --- |
| 15 | `Orphans\Finder` | Lists, in batches, the files in the standard `uploads` year and month folders that no media entry owns, reads only names, sizes and dates, and gives each a state by the same sources; has no action that changes a file | 2, 3 to 8, 9, Job runner (C5) |
| 15a | `Orphans\References` (**v0.2**) | Gives each listed file its state and places by searching post content, post meta and options for its path; reads only | 3, 4, 15 |
| 16 | `Scan\Schedule` | Starts a scan on the chosen interval (off, daily, weekly) through the planner; never holds or deletes | 1, 13 |
| 17 | `Admin\NetworkScreen` | The Network Admin page: per-subsite last scan and counts, and "Scan all sites", one subsite at a time; no hold or delete | 1, 9, 13 |
| 17a | `Admin\NetworkTable` (**v0.2**) | The Network Admin page's subsite table: per-subsite last scan, counts and links; reads only, no change controls | 1, 9, 13 |
| 18 | `Admin\OrphanTable` (**v0.2**) | The read-only "No media entry" list: the view's button, progress and states; no checkbox, bulk or row action | 9, 15 |

**v0.2 data:**

| Setting / stored data | Where stored | Default | Removed on uninstall? |
| --- | --- | --- | --- |
| Orphan list: path under `uploads`, size, modified date, state, scan ID, and what the list shows for each (cause, places, places count) | custom table `{prefix}perfum_orphans`, indexed on state and path; replaced by each listing | empty | Yes, unless "Keep data" is ticked |
| Schedule: interval and last run | option `perfum_schedule` (autoload off) | off | Yes |
| Network scan state | site option `perfum_network_scan` (the queue of sites and the current one) | none | Yes |

**v0.2 REST and hooks:** same namespace, same nonce and `manage_options`: `POST /orphans/scan`, `GET /orphans` (page, state), `POST /schedule` (interval), `POST /network/scan` and `GET /network/status` (`manage_network_options`). No route holds, restores or deletes an orphan. Filter `perfum_orphan_ignored_folders` (add folders under `uploads` the finder skips). The 30-day minimum of `perfum_hold_days` is unchanged.

**v0.2 admin UI:** on the existing screen, a fifth view "No media entry" beside the tabs, a "Find files with no media entry" button, and a "Scan automatically" select (Off, Daily, Weekly) with the time of the next run; there is still no settings page. The Network Admin page is one submenu under Settings. States for each: empty ("No files without a media entry"), scanning with progress, failed with the cause and "Resume", permission refused.

**Component → flows map** (QUALITY.md §8, item 6):

| Component (path) | Flows (§8) | Roles |
| --- | --- | --- |
| `src/Scan/Planner` | F1 | administrator |
| `src/Scan/Index` | F1, F2 | administrator |
| `src/Sources/Content`, `src/Sources/Meta` | F2, F3 | administrator |
| `src/Sources/Options`, `src/Sources/Declared` | F2 | administrator, developer |
| `src/Sources/WooCommerce` | F2 | administrator, shop_manager |
| `src/Scan/Classifier` | F2, F3 | administrator |
| `src/Results/Store` | F1, F2, F7 | administrator |
| `src/Hold/Holder` | F4, F5 | administrator |
| `src/Hold/Deleter` | F6 | administrator |
| `src/Admin/Screen` | F1, F4, F5, F6, F7 | administrator |
| `src/Api` | F1, F4 to F7 | administrator, developer |
| `src/Lifecycle` | F8, §14 | administrator |
| `src/Orphans/Finder` (**v0.2**) | F9 | administrator |
| `src/Orphans/References` (**v0.2**) | F9 | administrator |
| `src/Scan/Schedule` (**v0.2**) | F10 | administrator |
| `src/Admin/OrphanTable` (**v0.2**) | F9 | administrator |
| `src/Admin/NetworkScreen` (**v0.2**) | F11 | super admin |
| `src/Admin/NetworkTable` (**v0.2**) | F11 | super admin |

## 10. Performance budget

| Context | Budget | How measured |
| --- | --- | --- |
| Front-end page (active vs inactive) | +0 queries, 0 bytes of our code (PR gate); time recorded, judged nightly | QUALITY.md §5 |
| Start of a scan | one request, ≤ 5 queries, returns in under 1 second | a test on that request |
| One scan batch | ≤ 100 posts or 500 media entries or 5 seconds, whichever comes first, then it schedules the next | a test on the large fixture |
| Whole scan | no limit on total time; no batch above its limit; large fixture of 20,000 media and 5,000 posts finishes without a timeout | nightly large-fixture run |
| Our admin screen | ≤ 15 queries for a page of 50 rows on the large fixture | a test |
| Delete | batches of ≤ 20 files per request | a test |
| Results retention | one scan kept; the deleted record 90 days and 10,000 rows | a test |
| (**v0.2**) Orphan listing batch | ≤ 2,000 directory entries or 5 seconds per batch, then it schedules the next; 100,000 files finish without a timeout | a test on a large `uploads` fixture |
| (**v0.2**) Orphan list page | ≤ 10 queries for a page of 50 rows | a test |
| (**v0.2**) Scheduled start | the same as the start of a manual scan (≤ 5 queries, off the page request, run by the scheduler); front-end page +0 queries, as above | a test on that step |
| (**v0.2**) Network screen | ≤ 3 queries per subsite listed, 20 subsites a page; network scan starts one subsite at a time | a test on a 500-site fixture |

## 11. Compatibility

- Versions: `research/PRODUCTION_PROFILE.md` floors and matrix.
- Runs alongside: WooCommerce, Elementor (its data is reached by the generic post meta scan; a fixture proves it), a block theme and a classic theme, object cache plugins, offload plugins (their entries are "Can't tell").
- Builders and plugins not on the tested list: detected by name and treated as in F3. The tested list starts as WordPress core, WooCommerce and Elementor.
- Multisite: supported per site; a network scan is not in v0.1. Network activation behaves as activation on each site. A subsite only touches its own media.
- Block editor, classic editor, widgets and shortcodes: read as sources. None of our own.
- WooCommerce: HPOS and block checkout are declared compatible; orders are not read.

## 12. Tests that prove it

| Pain # / flow # | Test (type, file) | Passes when |
| --- | --- | --- |
| P1, F2 | PHPUnit `ClassifierTest` with one fixture per source | Each source in F2 makes its file "Used", with the place named |
| P1, F3 | PHPUnit `CantTellTest` | An untested builder, an unreadable value or a missing file gives "Can't tell"; no hold or delete route accepts it |
| P2, F4 | PHPUnit `HolderTest`; Playwright `hold.spec` | The flag is set, the file is unchanged and still served; used files are skipped |
| P2, F6 | PHPUnit `DeleterTest`; Playwright `delete.spec` | Nothing under 30 days; re-scan drops now-used files; no delete without the typed count; CSV matches |
| P3, F2 | Playwright `elementor-fixture.spec` | Files used in Elementor data are "Used" |
| P4 | PHPUnit `NoPaidGateTest` | Every flow works with no key or account |
| P5, F1 | PHPUnit `PlannerTest`; large-fixture test | No batch exceeds its limits; cancel and resume work; a failed batch resumes |
| F5 | PHPUnit `RestoreTest` | Restore removes only the flag |
| F7 | Playwright `list.spec` | Tabs, counts, sizes, empty and no-scan states |
| F8 | PHPUnit `DiagnosticsTest` | The block has versions and counts and no file names |
| F9 (**v0.2**) | PHPUnit `OrphanFinderTest`; Playwright `orphans.spec` | Files with no media entry are listed with their state; other plugins' folders, the media entries' files and every size are not listed; no route can act on a listed file; hash of `uploads` equal before and after |
| F9 (**v0.2**), Must never 6 | PHPUnit `OrphanFilesUntouchedTest` | The finder only reads directory listings and sizes; it never opens, moves, edits or deletes a file |
| F10 (**v0.2**) | PHPUnit `ScheduleTest` | Off by default; daily and weekly start a scan through the same planner; a running scan or a failed one is not started twice; nothing is held or deleted by a scheduled run |
| F10 (**v0.2**), Must never 1, 2, 3 | PHPUnit `NoAutoActionTest` | After a scheduled scan, no hold flag is set and no file is deleted, on any route or hook |
| F11 (**v0.2**) | PHPUnit multisite `NetworkScanTest`; Playwright `network.spec` | Super admin only; one subsite scanned at a time in its own context; each subsite keeps its own results; a failing subsite does not stop the others; hold and delete are absent on the network screen |
| §14 (**v0.2**) | PHPUnit `LifecycleTest` (extended) | Uninstall removes the orphan table, the schedule option and the scheduled step, or keeps the table when "Keep data" is ticked |
| Must never 1, 2, 3 | PHPUnit `NeverDeleteTest` | Across all routes, no file is deleted without a count, below 30 days, or when referenced |
| Must never 5, 6 | PHPUnit `FilesUntouchedTest` | A hash of every file in `uploads` before and after a scan, hold and restore is equal; other plugins' folders are never read for deletion |
| Must never 8 | PHPUnit `FrontendBudgetTest` | No asset and no query on a front-end page |
| §14 | PHPUnit `LifecycleTest` | Deactivate keeps data; uninstall removes tables, options and flags, or keeps them when ticked |

Edge cases to test: a library of 0 files; a file used only in a trashed post; two entries for the same file; a file name with spaces and non-Latin characters; a very large post (over 1 MB of content); a meta value that is serialized, JSON, or a corrupt string; a file used in a widget and a theme mod only; a WooCommerce variation image only; a file that is a PDF; a user with `upload_files` but not `manage_options`; a scan started twice (one lock); a post edited during a scan; multisite subsite; the `uploads` folder not writable; WooCommerce inactive.

Edge cases to test for v0.2: an `uploads` folder with 100,000 files; a file whose name has spaces or non-Latin characters; a symlink inside `uploads` (not followed); a folder that cannot be read; a file created during the listing; a file with no media entry that a post uses (an FTP upload); a scheduled scan that comes due while a manual scan runs; the scheduler disabled by the host; a site deleted during a network scan; a network of 500 sites.

## 13. Privacy, security and outside connections

- **External requests:** none. No telemetry. The CSV is created on the site and downloaded by the owner.
- **Personal data:** the deleted-files record stores the user ID of who deleted; kept 90 days, at most 10,000 rows. It is registered with the personal-data exporter and eraser (C13): the exporter lists that user's rows (file name, size, held and deleted dates); the eraser anonymises them (user ID set to 0) and keeps the file names and dates, so the CSV shows an empty User for them (provisional, #37).
- **Security:** every route requires a nonce and `manage_options`, and each delete also checks `delete_post` for that file; the typed count is compared on the server; file names are escaped on output and in the CSV (formula characters are neutralised); no path from a request is used to delete a file (only media IDs).

**v0.2 additions:** still no external requests and no new personal data. The orphan list stores file paths, sizes and dates of files on the site, no user ID. The schedule option stores an interval and the time of the last run, not who set it. No email is sent when a scheduled scan ends. Routes added in v0.2 require a nonce and `manage_options` (network routes: `manage_network_options`); the orphan routes have no action that changes a file.

## 14. Install, upgrade, deactivate, uninstall

- **Install:** creates the two result tables and the deleted record, and verifies them (STANDARDS §5 item 1); a failure shows on our screen, not as a fatal error.
- **Upgrade:** migrations versioned and idempotent; a later version never renames the hold meta key. None needed from 0.1.
- **Deactivate:** keeps every hold flag, table and file. Held files stay where they are and keep loading.
- **Uninstall:** removes the tables, options and hold flags unless "Keep data" is ticked; it never deletes a media file or entry. Per site, each with its own "Keep data". The options and any scheduled step (with our Action Scheduler group and its rows) always go; "Keep data" keeps the tables and the hold flags (provisional, #54).
- **Schema version option** (`perfum_db_version`) is autoloaded: `maybe_upgrade()` reads it on every admin load, and a read that is not autoloaded would add a query to every other admin screen (§10).

**v0.2 additions:** the orphan table is created and verified like the others and follows the same uninstall rule (removed unless "Keep data" is ticked); the option `perfum_schedule` and the scheduled step always go on uninstall. Deactivate cancels the scheduled step and keeps the setting, so reactivating restores it. No migration is needed: the new table is created by the version check (`perfum_db_version`).

## 15. Open questions

1. Media Cleaner's free plugin is read before the WordPress.org submission, and any free feature missing from the §4 parity table then becomes a row. Not read yet; no research run before the first build issues.
2. Which builders (Divi, Beaver Builder, Bricks) store media references in post meta that the generic scan reaches. Each needs a fixture site (ci repo). Until proven, the builder is untested and the answer is "Can't tell".
3. Whether core's media trash (`MEDIA_TRASH`) is on by default in the current release, and what the Media screen does without it. This spec does not rely on it. The developer verifies on a test site and records the result in the readme.
4. The read limit for one meta value or post content (a value over it is unreadable and gives "Can't tell"). The developer picks it from the large fixture and records it in the issue's Decisions block.
5. Where the "Keep data on uninstall" box lives with no settings page. The developer chooses; the planner records it.

## 16. Sources

- Factory `research/performant-unused-media.md`: the WordPress.org plugin API (`plugin_information`, `query_plugins` for "unused images"), 2026-12-25.
- [Media Cleaner reviews, 1★](https://wordpress.org/support/plugin/media-cleaner/reviews/?filter=1) and [2★](https://wordpress.org/support/plugin/media-cleaner/reviews/?filter=2), first page, read 2026-12-25.
- [Media Cleaner](https://wordpress.org/plugins/media-cleaner/), [Media Hygiene](https://wordpress.org/plugins/media-hygiene/), [Image Source Control](https://wordpress.org/plugins/image-source-control-isc/), [Safe Media Cleaner](https://wordpress.org/plugins/devdome-safe-media-cleaner/), [Unused Media Checker](https://wordpress.org/plugins/unused-media-checker/): plugin pages and API fields, 2026-12-25.
- WordPress developer documentation: [`wp_delete_attachment`](https://developer.wordpress.org/reference/functions/wp_delete_attachment/), read 2026-12-25.
