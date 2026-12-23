# Changelog

All notable changes to LivePull. Versions follow [semantic versioning](https://semver.org/).

## 1.6.2
- **Conflicts say who changed it on live, and when.** The *Conflicts* list and *Compare* show "Last changed on live by Steve Smith on 21 Dec 2026, 14:05", so you can check with that person before choosing a side. `wp livepull conflicts` shows it too. The time needs 1.6.2 on both sites.
- **Clearer note before the first pull.** It now says plainly that live has only noted changes since LivePull was installed there (with the date), and that anything edited before that won't show up as a change.
- **Copy everything from one site of a multisite network copies just that site.**
  - Only that site's own tables and uploads come across, not the network's tables or other sites' uploads.
  - Its people come with it: everyone with a role on that site, and the authors of its content. Authors with no role there, and other network administrators, come across by name only, without an email address or login.
  - Images in the content point at this site's uploads folder.
  - Plugins switched on for the whole network aren't in the site's own list, so switch on the ones you need after the copy.
  - A network administrator with no role on that site can still log in to the copy if they made the grant code, or if the site has no administrator of its own.
- **Deleting LivePull from a network cleans up every site**, not just the main one.
- Pulling from, pushing to and copying one site of a live network works. Pulling into a site that is itself on a network isn't supported yet.

## 1.6.1
- **Quiet copies.** Local and staging copies (on their own domain, a staging subdomain or a /staging/ folder) now keep to themselves, so testing on them stays separate from the live site's analytics and customers. Analytics and marketing tags are left out of the copy's pages, and outgoing email is held and listed under *Settings* rather than sent. LivePull's own notices still reach you. Both are on by default and can be switched off under *Settings*, or with `LIVEPULL_BLOCK_TRACKING` / `LIVEPULL_HOLD_EMAIL` in wp-config.php. The live site works exactly as before.
- **Must-use plugins in the Plugins tab.** They're listed and can be made to match live, with the folder many of them load. Your host's own must-use plugins on live (WP Engine, Kinsta, GoDaddy, SiteGround and others) are listed but never copied, and drop-ins such as object-cache.php never are.
- **Put back from the change log.** Deleted something by mistake? Pages, posts, products, categories, tags, menu links and **whole menus with all their links** have a *Put back* button on their change log row for 30 days, which brings them back exactly as they were (same address, content, custom fields and categories; a menu with every link in order). A menu taken out of its place (menu location) can be put back there too. Putting back is listed in the log with who did it. Edits to pages and posts link to WordPress's own revisions, which can restore them. Media files aren't kept, so deleted media can't be put back.
- **The change log is now an activity log.** As well as content, it lists what people do to the site: plugins and themes installed, updated, switched on or off and deleted; logins; users added, deleted, given a new role, or with updated account details; WordPress and plugin settings changed, old → new (private values such as keys are never shown); Customizer saves; and which menu shows where. Filter it by kind (content, or site events) and by person. These events are never pulled or pushed. Switch them off with `define( 'LIVEPULL_RECORD_ACTIVITY', false );`.
- **Menus read plainly in the log.** `menu "Main menu" deleted (with its 12 links)`, each link by name with its menu, and `menu location "Main navigation" now shows "no menu" (was "Main menu")`, all with who did it and when.
- **The change log says what changed.** Instead of "added/edited": "added", "edited: title, content, featured image, SEO title", "moved to the Bin", "made a draft", custom fields by name, categories and tags. Deleted items keep their name ("page "About" deleted", never "item #0"), and changes kept through Copy everything say so. Changes recorded before this update still read "added/edited".
- **Fix: plugins' background bookkeeping no longer shows up as edits.** Plugins like Complianz (cookie scanner), Rank Math (link counter), Smush, Imagify and other image optimisers, view counters, related-posts caches and Elementor add-ons mark posts in the background. LivePull counted those marks as changes, so posts were offered for pushing and could turn into conflicts. The fields, found by checking the code of the ~200 most-installed WordPress.org plugins, are now ignored like page-builder caches. Real content (SEO titles, builder data, prices, stock) still syncs.
- **Plugin History rows** say "Installed" or "Updated (the version that was here is backed up)" instead of "nothing changed".

## 1.6.0
- **Plugins that match live.** A new *Plugins* tab lists plugins whose version here differs from live, and plugins live has that this site doesn't. Tick the ones that should match live and LivePull installs live's exact version (switched on if it's on at live), backing up the version here first and putting it back if installing fails. Free plugins come from WordPress.org; others come from live's own files (code only, never logs, dumps, backups or keys) after one click to approve on live, over https. Plugins kept in Git here are left alone. Also `wp livepull plugins [--update=all]`.
- **Change log: who changed what.** Each site records which logged-in editor made each change ("automatic" when no editor did, e.g. a scheduled task). Its change log shows when, who, what, with *See what changed* (WordPress's before-and-after view) for pages and posts, and can be narrowed to one person.
- **Pull one person's edits.** The pull preview shows who changed each item ("by Steve"), and *Changed by* ticks only that person's changes; the rest are held back for a later pull. In the terminal: `wp livepull pull --by="Steve Smith"`.
- **Push to live says when a change was only autosaved.** Pages with an Elementor (or block editor) autosave that hasn't been saved with *Update* are listed, since those changes aren't on the page yet.
- **Fix: Copy everything could stop with "Duplicate entry … for key PRIMARY".** When a server ended a request partway through (a short PHP time limit, for example), the next request could write some rows again. Repeated rows now replace the earlier copy, and a table that has to restart starts from an empty copy.
- **Copy everything: clearer steps for the grant code.** The *Copy everything* tab lists the four steps to get a grant code from live, with an **Open LivePull on live** button that goes straight to the right place. After *Allow for 1 hour*, live jumps to the code and says what to do with it. Clicking *Copy everything* without a code explains how to get one, and so does `wp livepull clone`.
- **LivePull has its own item in the admin sidebar** (with the sync icon, just below Tools) instead of being under Tools. Old links to Tools → LivePull still open it.
- **Fix: deleting a second copy of LivePull wiped the copy in use.** With LivePull in two plugin folders, deleting the spare one from the Plugins screen ran its clean-up, which removes LivePull's IDs, history and settings from the shared database. Afterwards, posts edited on live could arrive as duplicates on local sites. Now the active copy stops another copy's clean-up (including older versions' clean-up), and the clean-up itself leaves everything alone while another copy is installed. If this happened to you, use *Copy everything* once on each local site to line the IDs up again.

## 1.5.0
- **Optional anonymous usage stats (off by default).** *Tools → LivePull* (and `wp livepull stats on|off|status`) can share a small anonymous message once a week, so the author can see how many sites use which versions. It is sent only after an administrator switches it on, and never contains the site address, emails, content or settings. See *Usage stats* in the README for the exact list. `LIVEPULL_DISABLE_STATS` in wp-config.php forces it off. LivePull asks once, on its own screen, and "No thanks" is remembered.
- Fix: the "LivePull is installed more than once" warning no longer counts other plugins whose names start with LivePull, such as the stats receiver.

## 1.4.2
Security hardening, plus fixes for page builders and the waiting-changes count.

- **Stored PHP objects are refused.** Values that hold a PHP object (in custom fields, comment meta and pulled settings) are skipped and named in the report, instead of being copied across.
- **Uploads only take real media files.** Pulls, Copy everything and pushes only put the file types WordPress allows in its media library into the uploads folder. HTML, SVG, XML, JavaScript and similar files are refused.
- **Push codes are safer.**
  - A push code now lasts at most 7 days (the default is 1 hour). Codes made earlier with no expiry stop working 7 days after they were made.
  - The code is stored encrypted on the staging site.
  - Live records the time, address and source of the last push and emails the administrator who allowed pushes.
  - Pushed content is filtered the way WordPress filters a post written by an editor, so scripts and similar code are removed. An administrator on live can tick *Allow scripts in the next push* for one push.
- **Copy everything needs its own one-use code.** Switching it on gives a code that works for one hour and one copy, and the connection key alone is no longer enough. Each copy is recorded in History. An old *Always allow* setting stops working until a new code is made; `LIVEPULL_ALLOW_FULL_COPY` in `wp-config.php` still works as before.
- **WordPress.org edition:** the separate build prepared for WordPress.org has no self-updater and always filters scripts out of pulled and pushed content.
- Page builders: image IDs in Kadence blocks and GenerateBlocks are now pointed at the local copy of each image after a pull.
- Fix: Otter's generated stylesheet cache is no longer treated as a change, so it no longer causes false conflicts.
- Fix: *Changes waiting on live* now counts only what a pull would bring, so it no longer says "1 change waiting" and "You're up to date" at the same time.
- Fix: an undo made in the same second as the last check with live is now offered to push again.
- Code tidy-up for WordPress.org's Plugin Check; no change to how LivePull works.
- **Credentials stay put.** Settings that look like credentials (API keys, secrets, tokens, passwords, salts, WordPress's AI connector keys) are never read, compared, listed or sent, on either site, even if a filter lists them. Redirects that drop from https to http are refused, and a backup, upload listing or push record that can't be written completely stops with an error and leaves no partial file.

## 1.4.1
- Fix: *Changes waiting on live* counts only what a pull would bring. Before, LivePull's own records of pushes and undos (and comments, on sites that don't pull them) made it run high: 8 waiting when a pull found 1.
- Fix: something deleted on live that is already in the Bin here is no longer a conflict. It's left in the Bin (so anything edited before binning can still be restored), emptying the Bin later isn't counted as a change here, and restoring it offers it as a new item to push.

## 1.4.0
- **Push to live.** When the work on staging is ready, send it to live: *Tools → LivePull → Push to live* lists everything changed on staging since the last pull (new, edited and deleted pages, posts, media, menus, categories and tags), with a tick box for each.
  - Off until live allows it: *Allow pushes* on live gives a push code (a separate key, stored only as a hash) that expires after 1 hour, 1 day, 7 days, 30 days or when switched off.
  - The client's edits on live are never overwritten: anything also changed on live since the last pull, or left as a conflict or held back by it, is flagged and left out unless you tick *Replace live's version*.
  - Images, categories, parent pages and menu targets the pushed items use are sent along when live doesn't have them, and every link and ID is pointed at live's copies.
  - New items are always new on live; nothing there is taken over because it looks the same. New media whose file name is already used on live is flagged.
  - Deletions are opt-in (including pages moved to staging's Bin); pages and posts go to live's Bin, and media is never deleted by a push. Deleting a page with child pages on live is flagged. Settings and comments aren't pushed.
  - Something the client deleted on live is never brought back by a push: the push stops and names it.
  - WooCommerce: a push never overwrites stock, stock status, sales or review counts (or the out-of-stock and rating flags) on products live already has, and undo never winds them back. A variable product's stock status follows its variations, WooCommerce's cached product data is cleared and its lookup table rebuilt. Undo asks before removing a pushed product that has been ordered.
  - A category whose address live already uses is used as it is on live, never changed. Structural terms (product types and visibility, languages) are never created, changed or deleted by a push.
  - Two staging sites pushing to the same live site see each other's pushes as live changes: pulled across, and conflicts before anything is overwritten.
  - One push carries up to 24 MB of content (media files don't count), so live never runs short of memory.
  - If a push is left unfinished (the page was closed), staging offers *Stop and put live back*.
  - Live saves an exact backup first and applies the push in small steps. If anything fails, or the connection drops part-way, live is put back as it was; an unfinished push is put back automatically after 15 minutes. If the client edits a pushed item while the push runs, the push stops and the client's edit is kept.
  - Pushes only carry public content types plus media, menus, reusable blocks and the template and form types LivePull syncs, never turn an existing item on live into another kind, and only upload files belonging to the media being pushed.
  - **Undo** on live puts back everything a push changed, including what other plugins did alongside it (Polylang translation groups, for example), and keeps comments made since. It asks first if the client has edited anything it would put back, commented on a page the push added, or used pushed media elsewhere. Undone items show on staging as changes to push again.
  - Terminal: `wp livepull push-allow`, `push-off`, `pushes`, `push-undo` on live; `push-connect` and `push` on staging.
- **What's new inside WordPress.** The version number at the top of *Tools → LivePull* links to this changelog, the Plugins screen has a *What's new* link, and after an update LivePull says once what version it was updated to.
- Fix: deleting media on live is now recorded, so local sites learn about it (before, a deleted image was never noticed by pulls).

## 1.3.7
- **Plain names.** Items are named the way people know them, in conflicts, the pick list, reports and history: `Page "About"`, `Category "News"`, `Media "logo"`, `Menu "Header"`, and menu links by their text and menu (`Menu link "Services" in the "Header" menu`) instead of `nav_menu_item "(no title)" (local #1361)`. Conflicts saved by earlier versions show the new names too.
- **One row per menu in Conflicts.** A menu and its conflicting links are shown together, with the links listed underneath, and decided together: *Use live menu* replaces the menu and those links with one backup; *Keep mine* keeps them all.
- Conflict reasons read "Changed on live and on this site".

## 1.3.6
- **Copy everything keeps your local work.** Before copying, LivePull saves everything changed on this site since the last pull (pages, posts, media, menus, categories, comments, and things that only exist here, plus local deletions) and puts it back on the fresh copy. Items live also changed since the last pull keep your version and are listed under *Conflicts* (*Use live version* still works). Kept items still count as local changes, so later pulls protect them too. Settings always come from live: themes and plugins rewrite their own settings, so they aren't a reliable sign of an edit, and any setting a theme changes while content is put back (Divi does) is reset to live's. Untick *Keep my changes on this site*, or use `wp livepull clone --discard-local`, for an exact copy.

## 1.3.5
- **"Already on this site" in the pick list.** When staging already has something live lists as changed (the same image file, or a page, post or term with the same slug, typically because staging was copied before LivePull was installed), *Check for changes* now shows it under its own heading instead of as new. Pulling it links the two: no duplicate, and files aren't downloaded again; pages and posts take live's latest version. In the terminal the action reads `already here: link`.

## 1.3.4
Fixes from the WordPress.org review that apply whatever the listing.
- **Credentials are never pulled or compared.** Settings whose names look like API keys (including WordPress's AI connector keys), secrets, tokens, passwords or licence keys are refused, even if `LIVEPULL_PULL_OPTIONS` or the `livepull_pulled_options` filter adds them. Compare now only reads settings LivePull actually pulls, matching the item asked for.
- **No https-to-http downgrade.** If live's address is https and a request is redirected to plain http, LivePull stops with an explanation instead of sending the key (or basic-auth details) unencrypted.
- **Backups can't be silently incomplete.** Every write is checked; on a full disk or write error the backup fails, the partial file is deleted, and nothing is changed.
- Pruning never removes the backup that was just written, even when several backups share the same second.

## 1.3.3
- **Scripts and embed codes come across again for administrators.** Pulled content follows WordPress's own `unfiltered_html` rule for the person pulling, exactly as if they had saved it themselves: administrators get content as live has it; anyone else gets everything (content, titles, terms, page-builder data, custom fields, settings) through `wp_kses_post()`, and the report names items that had code removed. Scheduled pulls run as the administrator who saved them; terminal pulls should use `--user=<admin>`.
- Everything else from 1.3.2 stays: LivePull writes no PHP files.

## 1.3.2
More changes from the WordPress.org review.
- **Pulls never bring code across.** Every piece of pulled HTML (content, excerpts, titles, category and tag names and descriptions, page-builder data such as Elementor, Beaver Builder and Bricks, custom fields and settings) goes through `wp_kses_post()`, for administrators too. JSON builder data is filtered string by string, so layouts stay valid. Ordinary markup (blocks, shortcodes, links, images) is untouched; the pull report names any item that had scripts or other code removed.
- **No PHP files are written.** Backups are gzip-compressed data files (`.lpb.gz`, or `.lpb` without zlib) and live's temporary file lists are plain text, all in the protected `uploads/livepull-<random>` folder (deny rules, an index file, unguessable names). The old `index.php` there is removed. Backups made by 1.3.0 and 1.3.1 are still listed and can still be restored.
- The terminal warning for pulls without `--user` now just asks for an administrator.

## 1.3.1
More changes from the WordPress.org review.
- **The HTML filter also covers the final save.** After a pull maps IDs in content, excerpts and category/tag descriptions, that last write now goes through `wp_kses_post()` too, unless the person pulling may post unfiltered HTML. Before, only the first save was filtered.
- **Scheduled pulls from before 1.3.0 wait for an administrator.** They skip (with a message on the Health tab) until an administrator opens Settings and presses Save under "Pull automatically", so nothing is ever pulled without a logged-in user.
- The admin page's script and styles load through `admin_enqueue_scripts`, on the LivePull screen only.

## 1.3.0
Changes from the WordPress.org review.
- **WordPress's HTML filter stays on.** Pulls no longer switch it off: content is saved unfiltered only for users WordPress allows to post unfiltered HTML (administrators on a single site), exactly as if they'd pasted it in. Scheduled pulls run as the administrator who set them up. **If you had scheduled pulls on, open Settings and press Save under "Pull automatically" once**: until then they skip (with a message) rather than pull filtered content. Terminal pulls should use `--user=<admin>` (LivePull warns if they don't).
- **No SQL from anywhere else is ever run.** Table structures travel as data (columns, types, defaults, indexes) and are rebuilt with prepared queries; rows are written with prepared queries; table switches use prepared renames. Column types are checked against a fixed list.
- **New backup format.** Backups store each table's structure and rows as data (`.lpb` files) and restore through the same prepared path, all or nothing as before. Backups from earlier versions (`.sql` files) aren't listed any more; they stay where they were (next to the site's folder in `livepull-backups`, or in `wp-content/livepull-backups-…`) for you to keep or delete.
- **One protected folder.** Backups, Copy everything's staging and live's temporary file lists all live in `uploads/livepull-<random>`, with deny rules, and private files stop if requested over the web. Nothing is written next to or outside the site's folder (unless you choose a place with `LIVEPULL_BACKUP_DIR`). Copy everything keeps that folder's name, and never copies it from live.
- Server paths in a full copy are matched by uploads and content folder (no hard-coded paths).
- The script-load check is attached with `wp_add_inline_script()`; no inline `<script>` and no open output buffers.
- Readme: Contributors is now the WordPress.org username.
- Tests for malicious table definitions and for the HTML filter rule; tested on a clean install with `WP_DEBUG` on.

## 1.2.4
- **Conflicts can be decided straight after a check.** "Check for changes" now records the conflicts it finds, so the Conflicts tab (with Compare) shows them before you pull, and the list has a "Compare and decide now" button. "Keep mine" chosen before pulling sticks: the pull leaves your version alone without flagging it again.
- **WordPress compatibility** shows on the Updates screen instead of "Not tested": the updater passes on "Tested up to", "Requires at least" and "Requires PHP" from the release's readme, as WordPress.org does (tested with 7.1 counts for every 7.1.x). Takes effect for updates after this one.
- Settings show by the name you know ("Site title", not "blogname") in every list.
- New brand: WordPress.org icon, banners and screenshots, and the logo in the README.

(There is no 1.2.3: that number was published by mistake for a few minutes and withdrawn.)

## 1.2.2
Fixes from the 1.2.1 review.
- **Copy everything** is no longer blocked for good by a pull that was abandoned (for example a tab closed mid-pull). It takes over an abandoned lock the way Pull does.
- **The pull lock** only ever changes the exact lock it checked, so a takeover landing at the same moment is never overwritten or removed.
- **Full scans** send settings and categories once, not with every page of comments.
- **History, emails and bug reports** only hide real key endings ("…a1b2"), not ordinary words like "ending".
- **Updates** are only trusted from this repository's releases (and its planned new name), not any GitHub address.
- **Scheduled pulls** too big for one run are recorded as progress, not emailed as a failure; the next run carries on.
- **ACF options pages** are off by default since 1.2.1. If you pulled them on 1.2.0, switch them back on under Settings → What to pull.
- The README and readme.txt now say up front that conflicts are never overwritten and that live's content and settings are never changed.
- Tidier code comments, and tests for the update signature and version checks, scheduled runs, the expired uploads list and abandoned locks.

## 1.2.1
Fixes from the 1.2.0 review.
- **Comments:** Compare, "Use live version" and held-back comments now work (live's single-item route accepted posts, terms and settings only). Replies whose parent isn't local yet keep their threading.
- **Privacy:** anti-spam data (Akismet, Antispam Bee) and any comment field holding the commenter's IP address or browser never leave live. Live only sends comments to sites that pull them. Commenters' names and emails do come across, and the setting now says so.
- **Spam:** new spam comments add nothing to live's change log and get no ID.
- **One pull at a time, for real.** The lock is claimed in a single database step, each run holds its own token, and a run that loses the lock stops at its next step. *Unlock* only works once a run has gone quiet, so it can't start a second pull alongside a scheduled one. Restoring a backup and "Use live version" take the lock too. *Unlock and pull again* keeps what you ticked.
- **Updates:** the version inside a downloaded update must match the release it was offered as, and be newer than the installed copy, so an old signed release can't be passed off as new.
- **Schedules** come back by themselves after Copy everything or a restore, and Settings and the connection check say if one is on but not scheduled. A run that can't finish in one go says so and carries on next time. A failure is emailed once, not every hour. A skipped run (another pull running) no longer overwrites the last result.
- **Copy everything** retries listing live's uploads if the list expires part-way (media was skipped before).
- **Backups:** the newest 10 pull backups and 3 full-copy backups are kept separately, so frequent scheduled pulls can't push out the backup from before a full copy. A backup is refused, and nothing changed, if the disk is nearly full.
- **ACF options pages** start switched off (they can hold API keys or tracking scripts). The forms setting says recipients come across too.
- **Turning a group on** explains how to bring across what already exists. Full scans page through all comments instead of stopping at 5,000. Settings in a switched-off group are refused even if live sends them.
- **Comment imports** accept only ordinary comment kinds (never order notes or logs), clean the commenter's name, email, website and the comment text, and link to a local user only when login and email both match.
- **Connection check** sends the staging password (LIVEPULL_REMOTE_BASIC_AUTH) to live, and only to live.
- **Privacy in history, emails and bug reports:** signed CDN/S3 links lose their query strings and key endings are hidden. The report note names the live address it includes. WordPress.org copies point to the support forum instead of GitHub.
- Comments show properly in the change lists and conflict links. "View details" shows the release notes as formatted text. PHP 8.4 deprecation fixed. The release workflow pins PHP with sodium, and SECURITY.md covers signed updates and key rotation.
- "Nothing is ever written to the live site" was wrong: LivePull never changes live's content or settings, but keeps its own change log, ID tags and a daily clean-up there. The wording now says that.

## 1.2.0
- **A simpler screen.** One main *Check for changes* button, a plain status line ("Connected to … · last pulled … · 3 changes waiting"), and tabs: Pull, Conflicts, History, Copy everything, Backups, Settings. New sites ask "Which site is this?" once, the live site gets a short screen with just its connection code, and a local copy gets a three-step connect guide and a first-run explainer.
- **Choose what to pull.** *Check for changes* lists every change with a tick box, grouped by what would happen and filterable by kind (Pages, Products, Settings…). Unticked items are held back and offered again in later checks; *Forget* drops them. Terminal: `wp livepull pull --exclude=… --include-held=…`, `wp livepull held`.
- **Compare** a conflict with the live version side by side before choosing.
- **History** of the last 30 pulls, scheduled pulls, full copies and restores, with what each brought across (`wp livepull history`).
- **Scheduled pulls** hourly, twice daily, daily or weekly, with an email when something came across or needs a decision (`wp livepull schedule`).
- **Fix it.** When live can't be reached, a connection check goes through each step (address, firewall or CDN, REST API, caching, key, versions) and says how to fix what failed (`wp livepull doctor`). *Report a problem* gathers your set-up and recent pulls (no keys) and opens a pre-filled GitHub issue (`wp livepull report`).
- **Optional groups** under Settings (`wp livepull groups`): page-builder templates (Divi Library and Theme Builder, Elementor, Beaver Builder, Bricks), Contact Form 7 and WPForms forms, comments and product reviews (never spam, never commenters' IP addresses), and ACF options pages. Shortcodes and blocks that show a form or template point at the local copy. Elementor's site kit is never pulled.
- Media kept on a CDN or S3 (WP Offload Media and similar) falls back to the normal uploads address.
- **Signed updates.** Updates from GitHub must carry a signature from the release workflow as well as a matching checksum, so a swapped download can't install.

## 1.1.0
- **Security:** requests to live no longer follow redirects blindly. The key is only ever sent to the live site itself, and every hop of a media download is checked, so a redirect can't reach an internal address.
- **Security:** a pull only changes what pulls are meant to change. Settings outside the pulled list (site address, active plugins, user registration and similar) are refused, as are excluded post types and taxonomies, even if a compromised live site sends them.
- *Copy everything* downloads files into a temporary folder and moves them into place only after the database has switched over, so cancelling or a failure really does leave this site unchanged.
- Restoring a backup is now all or nothing: if anything goes wrong, the site is left exactly as it was. Restoring your oldest backup can no longer delete it first.
- Pull backups no longer include users or password hashes (pulls never change users). Backups that can't be kept outside the website folder go in a folder with an unguessable name, and the screen explains how to move them.
- The GitHub download checks each update against a published checksum before installing it.
- The admin screen is ready for translation, with whole sentences for translators.
- *Copy everything* can always finish moving its files, even if the request ends right after the switch-over (time limit, closed tab, logged out). Staged files are never deleted once the database has switched, and any file that can't be moved is kept and reported.
- Backups that have to stay inside the website folder are saved as files that can't be downloaded over the web on any server, nginx included.
- A terminal restore stops if the safety backup before it fails.
- Downloads connect to the exact address that passed the safety check (no DNS tricks), and staging folders get the same access rules as backups.
- Live URLs are only rewritten where the address ends, so `site.co` never touches `site.co.uk`. The key only opens LivePull's own routes. Live's table definitions are checked before *Copy everything* runs them. Very large media libraries are listed without loading everything into memory.

## 1.0.0
- First release.
- Pull new and edited posts, pages, custom post types, media, categories, tags, custom fields, menus and key site settings from a live site into a local copy, without overwriting local work. Items changed in both places are flagged as conflicts.
- Images and links inside content are pointed at the local copies, including in Gutenberg, Elementor, Divi, Beaver Builder, SiteOrigin, Spectra, Kadence Blocks and GenerateBlocks layouts, WooCommerce products, ACF fields, Yoast SEO and Polylang.
- Backup before every pull, with one-click undo.
- *Copy everything*: an exact copy of the live database and uploads, which live must allow first.
- Tools → LivePull in WordPress, or `wp livepull` in the terminal.
- Tested end to end on PHP 7.4 to 8.4, including a 10,000-post site.
