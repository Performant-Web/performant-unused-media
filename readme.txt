=== Performant Unused Media ===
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

== Changelog ==

= 0.1.0 =
* In development.
* Copy diagnostics says when the copy fails, and falls back to select-and-copy when the clipboard refuses.
* Uninstalling removes the plugin's tables, settings and hold flags on every site, unless "Keep data" is ticked on that site; it never deletes a media file or entry.
* The list's Apply button warns when no file is ticked; pressing Enter in the page-number box goes to that page.
* Diagnostics block in Site Health → Info and a "Copy diagnostics" button on Media → Unused Media. It holds versions, builders and scan counts, never file names.
* Tools → Export/Erase Personal Data include the deleted-files record; erasing removes the user from it and keeps the file names and dates.
