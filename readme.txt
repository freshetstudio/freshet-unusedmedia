=== Freshet Unused Media ===
Contributors: kristoffbertram
Tags: unused media, unattached media, unused attachments, unused images, delete unused images
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.3.4
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Finds unused media and unused images in the media library — checks ACF, page builders, options and raw URLs — and safely deletes what isn't used.

== Description ==

Freshet Unused Media finds the files in your media library that nothing on your site uses, shows the evidence for every file, and deletes the unused ones safely.

WordPress' own "Uploaded to" column only tracks where a file was first attached — it says nothing about where a file is actually *used*. Files referenced from ACF fields, featured images, galleries, widgets, the customizer logo, WooCommerce product galleries or plain URLs in content all look "unattached", and genuinely unused files look no different from files your site depends on.

It scans everywhere a reference can hide and tells you, per attachment, exactly where it is used — or that it provably isn't.

= What it does =

* A **Usage column** in the Media Library (list mode) with a per-file "Check usage" action
* A **Usage meta box** on the attachment screen showing the evidence: which post, which field, which option — with edit links
* A **full-library scan** on the plugin's own **Unused Media** screen, directly below Media in the admin menu, that batches through your library in the browser and can be stopped and picked up later
* **Safe deletion**: delete selected or all unused files, each one re-checked before it goes

= What it detects =

* ACF fields: image, gallery, file — including serialized values and repeater/flexible sub-fields, verified via ACF's own field-key meta
* ACF blocks: field values stored inside the block markup, where no URL is ever written
* Featured images and WooCommerce product galleries
* Block editor content: image, gallery, Cover, Media & Text and Video blocks — read from the block's own settings as well as from the markup it renders, so an image still counts when its web address has been rewritten to a CDN
* Classic content: `[gallery]` and `[playlist]` shortcodes, page-builder shortcodes holding an ID (`image="123"`), and raw file URLs, including resized variants like `photo-300x200.jpg`, `-scaled` files and percent-encoded filenames
* Elementor page data
* Options and theme mods: site icon, custom logo, widgets, customizer settings — serialized or JSON
* Term meta and user meta (ACF fields on categories and profiles)
* Term descriptions — an image or an ID in a category, tag or product-category description
* Comments and comment meta (a file linked in a reply, review photos)
* Excerpts, and unsaved edits held in autosaves

= Why the answer can be trusted =

Deleting media is destructive, so the scan is built to be wrong in one direction only — towards keeping the file.

* **Ambiguity counts as used.** A bare attachment ID in a meta key the plugin has never seen keeps the file. Matches are boundary-checked, so attachment 123 is never matched by `wp-image-1234`.
* **Every file is re-checked in the instant before it is deleted.** Anything that became used between the scan and your click is skipped rather than deleted, and the result tells you how many were skipped.
* **A reference in the trash still counts.** A trashed post or comment can be restored, so the files it uses are kept.
* **Files uploaded in the last 24 hours count as in use** — an editor may still be placing them — so a clean-up never removes work in progress.
* **The evidence is shown, not summarised.** Each reference is listed with the object it lives in, the field or option it was found in, and a link to go and look, so you can check the reasoning before you act on it. A scan stores the first twenty per file, confirmed ones first, and the badge above the list carries the number of confirmed places found — so a heavily-referenced file says how many there are rather than letting twenty stand in for the total.
* **The reading is dated, and the screen says so.** A scan reads the site's content once and then answers file by file out of that reading, which on a large library takes hours. So the unused list describes the site as the scan read it rather than as it is this second, and both tabs print the moment it was read. A reference written while the scan was still walking the library is picked up by the next scan — and in the meantime the re-check above is what refuses to delete the file.
* **The blind spot is written down.** References kept inside a plugin's own custom database tables cannot be found by any query-based scanner, and the FAQ below names that limit rather than leaving you to discover it.

= How it stays safe =

The list above is what a reader can check for themselves. Underneath it are the parts that cost a file if they are wrong.

* **A database that stops answering is never read as "no references".** A failed query raises instead of returning an empty result, so the file keeps whatever status it had and the screen says the check could not be made. The quiet short answer is the one that deletes a file somebody needs.
* **The unit of work is the file on disk, not the library entry.** Several entries can point at one file — a duplicate import, a translation copy — and the file goes only once every entry standing on it is unused.
* **Files that collide by name are held apart.** An upload whose own name is already size-shaped, or a scaled upload whose original is some other entry's file: both are cases WordPress unlinks by name without checking, including names that differ only in case. Those relations are read before anything is removed.
* **The disk is read, not only the database.** A generated size that has dropped out of an attachment's stored metadata — after a theme change, an import, a thumbnail rebuild — is still one of that file's names, and a page can still be showing it. Backup sizes, the sources behind WebP and AVIF copies and encoded filenames are read the same way.
* **Size files whose original is gone are listed and never deleted.** There is no library entry to corroborate them against, so they are reported for a person to judge rather than swept.
* **The plugin's own bookkeeping is outside what it reads.** Its cursor, tallies and notes live in the same tables the scan searches, and a file was once reported used on the strength of the scan's own numbers.
* **A delete run is bounded by the clock, and the re-check is not what gives way.** A deletion is one request with no second half, so it stops and hands the rest on while there is still time to tell you what it did — rather than being killed part-way having reported nothing. Nothing about the re-verification is skipped to fit a budget.

The "Uploaded to" relation itself is shown as informational evidence but never counts as usage — that unreliable signal is exactly what this plugin replaces.

Thoroughness is the point rather than speed: a first full scan of a large library can take hours rather than minutes. It runs in batches that stop before the PHP time limit and resume where they left off, so a scan always makes progress and can be stopped and picked up later. Two limits on that are worth saying out loud. **Every scan is a full scan** — there is no incremental mode, so the second scan of a library costs what the first one did. And a scan left idle for more than a day reads the site's content again when you resume it, rather than finishing a listing onto a reading that old; that window is configurable, below.

= Who it's for =

Site owners and developers with a long-lived media library — years of uploads, several editors, ACF or a page builder — who want the disk space back without deleting a file a page still shows.

= Works with =

* ACF: image, gallery and file fields, repeaters and flexible content, ACF blocks, and ACF fields on terms and users.
* The block editor and the classic editor, widgets and the customizer.
* WooCommerce product galleries and featured images, Elementor page data, and page-builder shortcodes that store an attachment ID.
* Media served from a CDN: blocks are read by their own settings, so a rewritten image address still counts as a use.
* `MEDIA_TRASH`, so a deletion can go to the trash instead of being permanent.
* WordPress 6.5 or later, PHP 8.1 or later. Multisite is untested; see the FAQ.

= Extending it =

Site-specific detectors can be added via the `freshet_unusedmedia_detectors` filter, with a complete worked example — a detector reading a plugin's own custom table — in `README.md` in the plugin's source repository; `freshet_unusedmedia_is_used` gets the final say on any status; `freshet_unusedmedia_batch_size` and `freshet_unusedmedia_batch_seconds` tune scan batches; `freshet_unusedmedia_upload_grace` sets the recent-upload window in seconds (0 disables it); `freshet_unusedmedia_index_max_age` sets how long a scan's reading of the site may sit idle before resuming it reads the site again instead (default 24 hours, 0 disables the check).

Part of the Freshet plugin suite. Full documentation: [freshet.studio/docs](https://freshet.studio/docs). Questions and problems: [freshet.studio/support](https://freshet.studio/support?utm_source=plugin&utm_medium=freshet-unused-media).

== Installation ==

1. Upload the plugin and activate it.
2. Go to **Unused Media**, directly below Media in the admin menu, and run a full scan.
3. Review the unused list, then delete selected files or all unused ones.

Tip: add `define( 'MEDIA_TRASH', true );` to `wp-config.php` so deletions go to trash instead of being permanent.

== Frequently Asked Questions ==

= Can it be wrong? =

Detection is deliberately conservative: filename and structural matches are boundary-checked (attachment 123 never matches `wp-image-1234`), ambiguous ID matches count as used, and every file is re-verified right before deletion.

What it cannot see is anything outside the tables it reads — posts, postmeta, options, term descriptions, term meta, user meta, comments and comment meta. The blind spot most worth knowing about is inside your database, not outside it: **references stored in a plugin's own custom database tables** — form entries, slider or page-builder records, any plugin that keeps attachment IDs or file URLs in a table of its own. No query-based scanner can find a reference in a table whose shape it has never seen. The same applies to references hard-coded in theme or plugin files, references held by an external service, references on other sites of a multisite network (network-wide options included), and the legacy Links manager.

Two deliberate choices are worth knowing too. Old post revisions are not counted as usage — a file removed from a post is meant to be found — but autosaves are, because they hold edits nobody has saved yet. And the re-check before deletion is not atomic: a reference written in the instant between the re-check and the deletion is not seen. That window is a fraction of a second; the recent-upload grace period covers the realistic case (a file placed in the editor before its post is saved), and `MEDIA_TRASH` covers the rest.

So: if a plugin on your site stores media in its own tables, check what it holds before deleting — and add `define( 'MEDIA_TRASH', true );` (see Installation) so a deletion can be undone.

= Does it delete unused images? =

Yes, once the scan has shown that nothing on the site uses them. Images, documents, audio and video are all judged the same way: every place a reference can live is read, the evidence is listed per file, and a file with no reference anywhere is offered for deletion. Deleting removes the file and every resized copy WordPress made of it, or moves the entry to the media trash when `MEDIA_TRASH` is on. Nothing is deleted until you click a delete action, and each file is re-checked in the instant before it goes.

= Is it safe to bulk delete unattached media? =

No. Deleting on the strength of the Unattached filter deletes files that are in use. Media deletion in WordPress is permanent unless `MEDIA_TRASH` is enabled, so the references have to be searched for before anything is removed. Run the full scan first and bulk delete from the unused list instead: every file on it has been checked everywhere a reference can hide, and is checked once more before it goes.

= How is this different from the "Unattached" filter? =

Unattached only means the file was not uploaded from inside a post editor. WordPress records the post you were editing at upload time and nothing else, so a file used in a custom field, a page builder, a widget or a theme setting is shown as unattached while being displayed on the site every day. This plugin reads the places a file is actually referenced from: post content, custom fields (ACF included), featured images, galleries, options and theme mods, widgets, term and user meta, comments and raw URLs. "Uploaded to" is shown as information but never counts as usage.

= Does it find unused attachments that are not images? =

Yes. PDFs, documents, audio and video are checked in the same places and judged the same way as images: a file with no reference anywhere is listed as unused, with the evidence, and nothing goes until you delete it.

= How long does a full scan take? =

Longer than a scanner that only looks at the "Uploaded to" column, because it looks everywhere else as well. On a large library the first full scan is measured in hours, not minutes. It runs in batches from the **Unused Media** screen, each batch stops before the PHP time limit and the next one resumes from the last completed file, so the scan always makes progress and can be stopped and picked up later. Every scan is a full scan: the stored results are what the lists are drawn from, but a new scan reads the whole library again rather than only what has changed since, so a second scan costs what the first one did. Nothing runs on a schedule — a scan happens when you start one.

= Does a file referenced from the trash get deleted? =

No. A trashed post or comment can be restored, so a reference from one keeps the file — it is reported as a possible reference rather than a confirmed one, and possible still counts as used.

= What about files that are themselves in the media trash? =

A file whose every library entry is in the trash is listed in its own "In trash" section under the unused list, and can be erased from there once the scan has found every entry unused — it never joins the unused list or its count, and a copy still in use is held back there too.

= Does it work with multisite? =

Untested, so treat a network install as unsupported for now. There is no multisite-specific code here: each site's library would be scanned from that site's own admin, which is how it is expected to behave, but nothing in this plugin proves that and the uninstall routine clears the current site only. Cross-site references — another site of the network embedding this site's file URL, network-wide options included — are not detected in any case.

= Does it delete anything by itself? =

Never. Scanning only reads and caches results. Deletion happens exclusively when you click a delete action, after re-verification. Opening the page deletes nothing.

= Where do I get help? =

Write to the address on [freshet.studio/support](https://freshet.studio/support?utm_source=plugin&utm_medium=freshet-unused-media). Support is email, read by the person who wrote the plugin — say which plugin, which version, and what you saw, and a screenshot covers most of that in one go. Questions here in the WordPress.org support forum are read too.

== Screenshots ==

1. The Unused tab: twelve files nothing on the site refers to, and their names say why nobody ever deleted them - a hero banner v1 beside a v2, a shop front before the repaint, a team photo from 2019. Delete selected is greyed out until something is ticked; Delete all unused states its count.
2. The Scan tab after a full scan of a village bakery's library: eight files used, twelve used nowhere, none left unscanned, with when the scan finished, how long it took and where the time went.
3. The Usage box on an unused file's Edit Media screen: nothing refers to it, the upload record is shown as the record it is rather than as a use, and Rescan checks it again.
4. The Usage box on a used file's Edit Media screen lists the evidence, one line per reference: the block that puts this loaf on Our breads, with the upload record beside it and marked as a record, not a use.
5. The In trash section, under the unused list: the files whose every library entry is in the trash, each one judged again rather than assumed gone. Three can be deleted for good; the shop front cannot, because a page still refers to it - trashing a file never stopped it being shown.
6. The Media Library list view with the Usage column and the usage status filter, including files attached to a page and still referenced nowhere.

== Changelog ==

= 1.3.4 =
* **A link to a converted upload's source file, video or poster now counts as use.** WordPress can keep the file an image was converted from, and make a video and a still from an animated image. A page linking only to one of those files did not count, so the image could be reported unused. Scan again to update results you already have.

= 1.3.3 =
* **An image shown by a gallery that displays a post's attached images is no longer reported unused.** A `[gallery]` shortcode with no list of images, `[gallery id="…"]` pointing at another post, and a Gallery block set to use the attached images all show files without naming one, so the scan found no reference and offered them for deletion. Those images now count as used. Scan again to update results you already have.

= 1.3.2 =
* **The Usage panel no longer shows anyone where a file is used in places they can't open.** Everyone who can upload files sees the panel and its **Check usage** button, and it listed every reference the scan found — including the titles of other people's private posts and drafts, the names of commenters awaiting moderation, and the internal names of settings. An administrator still sees all of it. Anyone else now sees a reference only where they could open the post, comment, category or profile it points to, plus one line saying how many more there are. Fresh checks by anyone who is not an administrator are limited to 30 every ten minutes, so the button can't be used to load the server.
* **A spreadsheet opening an exported CSV no longer runs a cell as a formula.** A title or filename starting with `=`, `+`, `-` or `@` went into the export as it was, and a spreadsheet could read it as a formula. Such cells now start with an apostrophe, which shows the text and runs nothing.

= 1.3.1 =
* **"Content has changed since" now notices more than a post being saved.** The note under the last scan only heard edits made in the post editor, so an import, a category description, a custom field, a widget or a setting changed after the scan left it saying the results were current. It now hears a change to anything the scan reads — posts and their fields, categories and tags, settings, user profiles and comments — including deletions. WordPress's own housekeeping, the kind it does while a page is merely open, is left out so the note still means something. A change made by a direct database query, outside WordPress, is still not seen.

= 1.3.0 =
* **A file is no longer offered for deletion on the strength of an old reading.** A scan reads the site's content once and then answers file by file out of that reading, and nothing checked how old it was. A scan resumed days later finished onto it, a Reset left the previous scan's unused files ticked and ready, and **Check usage** and the check made in the instant before a delete answered out of it too — so a file put on a page since could read unused and go. Now a scan left idle for more than a day reads the site again when you resume it (`freshet_unusedmedia_index_max_age` sets the window), a file whose reading was reset shows what it is waiting for instead of a checkbox, a file uploaded after the reading was taken is asked of the site, **Check usage** and the re-check before a delete always ask the site itself, and both tabs say when the reading was taken.
* **Sizes with no original are now figures you can act on, and a list you can keep.** The Scan tab used to print their filenames — a hundred from any one folder at most and five hundred in all, with no sizes and no way to tell whether a page still showed one. It now says how many there are, how much space they take, and how many are used in post content against how many are referenced nowhere, with an **Export CSV** button that downloads every one of them: its path, its size, whether post content uses it and which posts do. The content check runs once, at the end of a scan, and reads post content the same way the rest of the scan does.
* **A thumbnail made from the scaled copy of a large image is no longer reported as having no original.** WordPress keeps a reduced `-scaled` copy beside a very large upload, and regenerating thumbnails can cut a second set of sizes from that copy. Those sizes were being listed as sizes with no original while their original sat in the same folder. On one long-lived library that was every file in the section.
* **A zero no longer reads as "none exist" on a site whose uploads live elsewhere.** These files are found by reading the upload folders on this server, so a folder it cannot open contributes nothing. Where that happens the section now says *None found on this server's disk*, and that folders it could not read were not counted.
* **A file WordPress could not delete from disk is now said, not passed over.** When the uploads folder is read-only, or an offload plugin refuses, WordPress removes the library entry and leaves the file where it was — and reports success either way. The delete notice now checks, and names those files as *left on disk*, so you know the space was not freed and where to look.

Earlier versions, 1.2.1 back to 1.0.0, are listed in `changelog.txt` inside the plugin.
