=== Performant Unused Media ===
Contributors: performantweb
Tags: unused media, unused images, delete unused images, media library, disk space
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Finds media files nothing on your site uses, shows the proof for each, and holds them for 30 days before anything is deleted.

== Description ==

Performant Unused Media is in development and not yet released.

* Lists files in the uploads year and month folders that have no media entry, and where each is used. It only lists them: nothing there can be held or deleted.

== Frequently Asked Questions ==

= Is a held file moved to the trash? =

No. A held file stays where it is and keeps loading on your site. WordPress's own media trash is off unless the MEDIA_TRASH constant is set to true, and this plugin does not use it. A held file is deleted only when you choose to, and only after it has been held for 30 days.

= Can it delete files that have no media entry? =

No. It only lists the files in the uploads year and month folders that no media entry owns, and where each is used. Nothing in that list can be held or deleted.

= Does the automatic scan hold or delete anything? =

No. It only scans. Holding and deleting are always your choice.

== Changelog ==

= 0.1.0 =
* In development.
* Deleting the plugin also removes the "No media entry" list and its listing state, unless "Keep data" is ticked (the state always goes). It never removes a listed file. Deactivating stops a running listing; reactivating picks it up again.
* On a multisite network, Network Admin → Settings → Unused Media scans every site in turn and lists each site's last scan, counts and progress. It never holds or deletes anything.
* "Scan automatically" on Media → Unused Media: choose Off, Daily or Weekly, and see the last and next run and why a run did not start. It only scans; the schedule also shows in the diagnostics.
* Restoring a held file works while a scan runs, and a held file's "deletable from" date follows the perfum_hold_days filter.
* Delete keeps a held file whose uploads folder is not writable, and says why, instead of removing only its media entry.
* Copy diagnostics says when the copy fails, and falls back to select-and-copy when the clipboard refuses.
* Uninstalling removes the plugin's tables, settings and hold flags on every site, unless "Keep data" is ticked on that site; it never deletes a media file or entry.
* Uninstalling also removes the "Scan automatically" setting and its scheduled run on every site, and the network scan's progress, even when "Keep data" is ticked.
* A "Keep this plugin's data" checkbox at the foot of Media → Unused Media chooses whether the data stays when the plugin is deleted.
* The list's Apply button warns when no file is ticked; pressing Enter in the page-number box goes to that page.
* Diagnostics block in Site Health → Info and a "Copy diagnostics" button on Media → Unused Media. It holds versions, builders and scan counts, never file names.
* Tools → Export/Erase Personal Data include the deleted-files record; erasing removes the user from it and keeps the file names and dates.
