=== LivePull ===
Contributors: physion1
Tags: sync, local development, staging, migration, content
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.6.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Pull the posts, pages, products and media your client adds on the live site into your local copy, without overwriting your own work.

== Description ==

You're building new features on a local copy of a site. Meanwhile, your client keeps adding blog posts, products and pages on the live site. Normally that leaves you two choices: copy the whole live database down and lose your local work, or copy their changes over by hand.

**LivePull pulls just the content that changed on live into your local site, and leaves everything you changed locally alone.** Anything changed in both places is flagged as a conflict, never overwritten. Pulls only ever read from live: your client's content and settings there are never changed by a pull.

When your work is ready, you can also **push it to live**: just what you changed on staging, with an exact backup on live first and one-click undo. Pushing is off until you allow it on live.

* **Only what changed.** LivePull keeps a record of content changes on live, and each pull brings over only what's new since the last one.
* **You choose what comes across.** *Check for changes* lists everything that changed on live with a tick box for each. Anything you untick is held back for later, not lost.
* **Your work is safe.** If something was edited both on live and locally, nothing is overwritten. Compare the two versions side by side, then choose which to keep.
* **Images come too.** Media files are downloaded, and every image and link inside the content is pointed at your local copy.
* **Works with your page builder.** Gutenberg, Elementor, Divi, Beaver Builder, SiteOrigin, Spectra, Kadence Blocks and GenerateBlocks layouts are pulled with their images and links intact.
* **Shops, fields and SEO.** WooCommerce products (including variations and attributes), ACF fields, Yoast SEO and Polylang translations.
* **Menus and key settings.** Menus, menu locations, homepage, site title, logo and icon.
* **Undo and history.** LivePull backs up your local database before every pull, and you can restore it with one click. The History tab lists every pull and what it brought across.
* **Pull automatically.** Pull every hour, twice a day, daily or weekly, with an email when something came across or needs a decision.
* **Fix it.** If the connection fails, one click checks each step (address, firewall, caching, key) and says how to fix what's wrong.
* **Push to live.** Allow pushes on live, paste the push code into staging, tick what to send. The client's edits on live are never overwritten, anything that goes wrong is put back automatically, and every push can be undone.
* **Copy everything.** One button copies live's whole database and uploads, while keeping the pages, posts, media and menus you've changed locally (anything live also changed is flagged as a conflict). Live has to allow each copy with a one-hour grant code, and the local site walks you through getting it.
* **Point and click or terminal.** Use the LivePull screen in the admin sidebar, or `wp livepull pull` with WP-CLI.

= Connections =

LivePull talks only to the live site you connect it to, (in the GitHub download) to GitHub to check for plugin updates, and, when you use the Plugins tab, to WordPress.org to download plugins at live's versions. The only other thing it can send is the optional anonymous usage stats described above, which are off unless an administrator switches them on. Email is only WordPress's own wp_mail() notices to the site administrator.

= What gets pulled =

Every pull brings over posts, pages and custom post types, including WooCommerce products. It also brings media (with files), categories, tags and custom taxonomies, custom fields and page-builder content, menus, and the site's title, tagline, homepage, logo and icon.

You can also switch on, under Settings: page-builder templates (Divi Library and Theme Builder, Elementor, Beaver Builder and Bricks templates), Contact Form 7 and WPForms forms, comments and product reviews, and ACF options pages.

These are left to you, because they're usually part of your development work: theme and plugin settings, widgets, and users. *Copy everything* brings these over too when you want them.

Never copied: WooCommerce orders and logged-in sessions. Pulls and Copy everything don't copy theme or plugin files (keep those in version control); the Plugins tab can make plugin versions match live when you ask it to.

Each change is recorded with the logged-in editor who made it, and pulls show your local site the display names of live's editors, so you can see and pull one person's edits. The change log also records site activity: plugins and themes installed or switched on and off, logins and failed logins, user and role changes, and settings changed (private values hidden). It stores display names and usernames tried, never passwords or IP addresses, and never sends this activity to another site. Switch it off with `define( 'LIVEPULL_RECORD_ACTIVITY', false );`.

= How it connects =

LivePull only talks to the live site you connect it to. Install it on both sites and copy the connection code from the live site into the local one. The connection code contains a secret key. Live only answers requests that carry that key, requests to live can only read (they can't change anything there), and it never sends anything to any other service, apart from the optional anonymous usage stats described below, which are off unless you switch them on.

= Usage stats (optional, off by default) =

LivePull can send anonymous usage stats. Nothing is sent unless an administrator switches it on (LivePull → Settings → Share anonymous usage stats, or `wp livepull stats on`). While it is on, once a week, in the background, it sends these fields to https://alexmwebdesign.co.uk/wp-json/livepull-stats/v1/ping, operated by the plugin's author: a random site ID (made once, never worked out from your site address), the LivePull, WordPress and PHP versions, which edition of the plugin it is, whether this is the live site or a copy, and whether pull, push and Copy everything are set up. It never sends your site address, email addresses, content or settings, and the receiving site does not store IP addresses. To turn it off, untick the setting or run `wp livepull stats off`; to make sure it can never be switched on, add `define( 'LIVEPULL_DISABLE_STATS', true );` to wp-config.php.

= Testing =

Every release is tested end to end with real live and local sites (with different table prefixes and IDs). The tests cover Gutenberg, Elementor, Divi, Beaver Builder, SiteOrigin, Spectra, Kadence Blocks, GenerateBlocks, WooCommerce, ACF, Yoast SEO, Polylang, menus, conflicts, undo and Copy everything. The tests are in the [GitHub repository](https://github.com/alexmciver/WP-Sync-Tool).

== Installation ==

1. Install and activate LivePull on **both** the live site and your local site.
2. On the **live** site, go to LivePull, choose **This is the live site** and click **Copy** next to the connection code.
3. On the **local** site, go to LivePull, choose **This is my copy**, paste the code and click **Save and connect**.
4. Click **Check for changes**, untick anything you don't want yet, and click **Pull selected**. That's it.

If your local site started as a copy of live, LivePull recognises the content that's already there and doesn't duplicate it.

== Frequently Asked Questions ==

= Does it push my local changes up to live? =

Yes, from 1.4.0, if you allow it on live (LivePull → Allow pushes). Staging lists what you changed; you tick what to send. Items the client also changed on live are flagged and left out unless you choose otherwise. Live backs up everything first, puts itself back if anything fails, and each push can be undone. Settings, comments, theme and plugin files aren't pushed.

= What happens if the same page was changed in both places? =

It's listed as a conflict and nothing is overwritten. Click **Compare** to see the two versions side by side, then take the live version or keep yours.

= Does it change anything on the live site? =

Pulls never change your live content or settings. Only a push you've allowed does. On live, LivePull keeps its own change log table, a hidden ID on each post, term and comment so the two sites can match them up, and a daily task that trims the log. Requests from your local site can only read.

= Something was edited on live but "Nothing to pull" =

On the live site, open LivePull and look at the *Change log*. If the change isn't listed, it's something normal pulls don't include (see "What gets pulled"). Use *Copy everything* instead.

= "The live site returned a web page instead of data" =

A page cache or firewall on live is answering instead of WordPress. Exclude `/wp-json/` and URLs containing `rest_route=` from caching.

= Are scripts and embed codes pulled? =

Only when the person running the pull is allowed to add them anyway. LivePull follows WordPress's own rule (the unfiltered_html permission): an administrator's pull brings content across exactly as live has it, just as if they had pasted it in themselves. For anyone else, everything that comes across (content, titles, custom fields, page-builder data and settings) goes through WordPress's HTML filter, so scripts and similar code are removed, and the pull report lists which items were affected. LivePull never asks you to enter code: it only copies content between two copies of your own site.

= Is multisite supported? =

On live, yes: a local or staging site can pull from, push to and copy one site of a multisite network. Copy everything brings only that site's content, uploads and people. The site you pull into has to be an ordinary single site for now. WPML and Gravity Forms aren't supported yet.

= Something went wrong. How do I report it? =

Go to LivePull → Settings and click **Report a problem**. It gathers the details that help (your set-up and recent pulls, never passwords or keys) and opens a GitHub issue with them filled in.

== Changelog ==

= 1.6.2 =
* New: conflicts show who last changed the item on live and when, in the Conflicts list, Compare and the terminal. The time needs 1.6.2 on both sites.
* New: a clearer note before the first pull that live has only noted changes since LivePull was installed there.
* Fix: Copy everything from one site of a multisite network copies only that site's content, uploads and people.
* Fix: deleting LivePull from a multisite network cleans up every site, not just the main one.

= 1.6.1.1 =
* Fix: pulled menus match live, with no doubled or leftover links (update both sites). Links added on your copy stay.
* Fix: links to live written with or without www, or starting with //, now switch to the local address.

= 1.6.1 =
* New: quiet copies: local and staging copies keep testing separate from the live site's analytics and customers, with analytics tags left out and outgoing email held for you to see. On by default; switch under Settings.
* New: must-use plugins in the Plugins tab (never your host's own).
* New: Put back from the change log: deleted pages, posts, products, categories, menus (with all their links) and menu locations, for 30 days.
* New: the change log is an activity log: plugins and themes, logins, users and settings (old → new), as well as content. Never pulled or pushed.
* New: the change log says what changed ("edited: title, content, featured image"), and deleted items keep their names.
* Fix: background bookkeeping by plugins (cookie scanners, SEO link counters, image optimisers, view counters) no longer shows up as edits.

= 1.6.0 =
* New: Plugins tab. See which plugins differ from live and install live's exact versions (free plugins from WordPress.org, others from live after one click to approve there). The version here is backed up first.
* New: change log on each site: when, who and what changed, with a link to WordPress's before-and-after view for pages and posts.
* New: the pull preview shows who changed each item, and can pull just one person's changes (also `wp livepull pull --by`).
* New: Push to live lists pages whose latest change was only autosaved (open the page and press Update first).
* New: Copy everything explains, step by step, how to get the grant code from live, with a button that opens LivePull on live at the right place.
* New: LivePull has its own item in the admin sidebar instead of being under Tools. Old Tools links still work.
* Fix: Copy everything no longer stops with "Duplicate entry … for key PRIMARY" when the server cut a request short.
* Fix: deleting a second copy of LivePull from the Plugins screen no longer wipes the IDs, history and settings of the copy in use. If posts were duplicated after you deleted a copy, use Copy everything once on each local site.

= 1.5.0 =
* New: optional anonymous usage stats, off by default. Nothing is sent unless an administrator switches it on; see "Usage stats" in the description for exactly what is sent. LIVEPULL_DISABLE_STATS in wp-config.php forces it off.
* Fix: the "installed more than once" warning no longer counts other plugins whose names start with LivePull.

= 1.4.2 =
* Security: stored PHP objects are no longer copied across by pulls or pushes; they are skipped and named in the report.
* Security: uploads only accept the file types WordPress allows in its media library. HTML, SVG, XML and JavaScript files are refused.
* Security: a push code lasts at most 7 days (default 1 hour) and is stored encrypted. Live records each push and emails the administrator who allowed pushes. Pushed content is filtered like an editor's post unless an administrator ticks "Allow scripts in the next push".
* Security: Copy everything needs its own code, valid for one hour and one copy. The connection key alone is no longer enough, and each copy is recorded in History.
* Page builders: Kadence and GenerateBlocks image IDs now point at the local copy of each image after a pull.
* Fix: Otter's stylesheet cache no longer causes false conflicts.
* Fix: "Changes waiting on live" counts only what a pull would bring, so it no longer disagrees with "You're up to date".
* Fix: an undo made in the same second as the last check with live is offered to push again.
* Security: settings that look like credentials (API keys, secrets, tokens, passwords, salts, AI connector keys) are never read, compared, listed or sent, on either site. A redirect that drops from https to http is refused. A backup, upload listing or push record that can't be written completely stops with an error and leaves no partial file.

= 1.4.1 =
* Fix: "Changes waiting on live" counts only what a pull would bring, not LivePull's own records of pushes and undos.
* Fix: something deleted on live that's already in this site's Bin is no longer a conflict; it's left in the Bin.

= 1.4.0 =
* Push to live: send pages, posts, media, menus and categories changed on staging up to live. Opt-in on live with an expiring push code; the client's edits on live are never overwritten; exact backup first, automatic rollback on any failure, and undo.
* What's new: the changelog is now shown inside WordPress (LivePull → What's new, and on the Plugins screen).
* Fix: deleting media on live is now recorded, so local copies learn about it.

= 1.3.7 =
* Clearer names everywhere: "Page "About"", "Menu link "Services" in the "Header" menu", "Category "News"", with no internal ID numbers.
* Conflicts group a menu and its links into one row, with "Use live menu" or "Keep mine" for the whole menu (one backup).

= 1.3.6 =
* Copy everything keeps your local work: pages, posts, media, menus, categories and comments changed on this site since the last pull are put back after the copy. Items live also changed keep your version and are listed under Conflicts. Untick "Keep my changes on this site" (or use --discard-local) for an exact copy.

= 1.3.5 =
* Check for changes lists items that are already on your site (same image file, or same page or term slug) under their own heading, "Already on this site", instead of as new. Pulling them links the two; nothing is copied twice and files aren't downloaded again.

= 1.3.4 =
* Settings that look like credentials (API keys, secrets, tokens, passwords) are never pulled or compared, whatever the configuration says.
* If an https live site redirects to plain http, LivePull stops instead of sending its key unencrypted.
* Every backup write is checked: a full disk stops the pull with an error and leaves no partial backup.
* The backup just made is never pruned, even when several are made in the same second.

= 1.3.3 =
* Pulled content follows WordPress's unfiltered_html rule for the person pulling: administrators get content as live has it, everyone else gets it through wp_kses_post() (now including page-builder data, custom fields and settings).

= 1.3.2 =
* Pulls never bring code across: all pulled HTML, including page-builder data, custom fields and settings, goes through wp_kses_post() whoever runs the pull. The report lists anything that had code removed.
* LivePull writes no PHP files: backups are compressed data files and live's file lists are plain text, in the protected LivePull folder in uploads.

= 1.3.1 =
* The HTML filter also covers content written after IDs are mapped (content, excerpts, term descriptions).
* Scheduled pulls set up before 1.3.0 skip until an administrator saves the schedule.
* Admin script and styles load via admin_enqueue_scripts.

= 1.3.0 =
* WordPress's HTML filter is never switched off: pulled content is filtered unless the person pulling may post unfiltered HTML.
* Tables are copied and restored as data with prepared queries only.
* Backups use a new format and live in a protected folder in uploads.

= 1.2.4 =
* Conflicts found by "Check for changes" can be compared and decided straight away, before pulling.
* "Keep mine" chosen before a pull sticks.
* GitHub updates show which WordPress versions they're tested with, instead of "Not tested".

= 1.2.2 =
* Copy everything is no longer blocked by a pull that was abandoned part-way.
* Safer handling of the pull lock, full scans and update addresses.
* Scheduled pulls too big for one run carry on next time without a failure email.

= 1.2.1 =
* Comment conflicts: Compare, "Use live version" and held-back comments now work.
* Commenters' IP addresses and anti-spam data never leave live, and live only sends comments to sites that pull them.
* Only one pull or copy runs at a time, and Unlock can't start a second pull alongside a scheduled one.
* Updates must contain the version they were offered as.
* Scheduled pulls come back after Copy everything or a restore; failures are emailed once.
* Backups before full copies are kept separately; no backup when the disk is nearly full.
* ACF options pages start switched off. Clearer labels for forms and comments.
* Clearer wording: LivePull never changes your live content or settings.

= 1.2.0 =
* A simpler screen: one *Check for changes* button, a plain status line, and tabs for Pull, Conflicts, History, Copy everything, Backups and Settings. A short guide on first use, and a much simpler screen on the live site.
* Choose what to pull: every change has a tick box. Unticked items are held back and offered again next time.
* Compare a conflict side by side before choosing.
* History of every pull, scheduled pull, full copy and restore.
* Scheduled pulls with an optional email summary.
* *Fix it*: a connection check that says what's wrong and how to fix it. *Report a problem* gathers the details for a bug report.
* Optional: page-builder templates (including the Divi Theme Builder), Contact Form 7 and WPForms forms, comments and reviews, ACF options pages.
* Media kept on a CDN or S3 is downloaded from the normal uploads address if the CDN can't be reached.

= 1.1.0 =
* Security: requests to live never send the key anywhere else after a redirect, and redirected media downloads are checked at every step.
* Security: pulls refuse settings, post types and taxonomies that aren't meant to be pulled.
* Copy everything stages downloaded files until the database has switched over, so cancelling leaves the site unchanged.
* Backups restore all or nothing, and pull backups no longer contain users.
* Copy everything always finishes moving files after the switch-over, even if the request ends early.
* Backups inside the website folder can't be downloaded over the web, on any server.
* Ready for translation.

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.6.2 =
Conflicts show who changed the item on live and when. Copy everything from a multisite network copies only the chosen site. Update both sites.

= 1.6.1 =
Quiet local and staging copies. Put back deleted pages and whole menus from the change log, which now also lists plugins, logins, users and settings. Must-use plugins in the Plugins tab.

= 1.6.0 =
Plugins in line with live, a change log of who changed what, pulling one person's edits, clearer Copy everything steps, LivePull in its own menu, and a fix for deleting a second copy of LivePull wiping the copy in use. Update both sites before deleting any extra copy.

= 1.5.0 =
Adds optional anonymous usage stats, off unless you switch them on. Nothing else changes.

= 1.4.2 =
Security hardening, page builder image fixes and a more accurate changes-waiting count. Update both sites. Push codes made with no expiry now stop after 7 days, and an old "Always allow" Copy everything setting needs a new code.

= 1.4.1 =
Fixes the changes-waiting count and a false conflict after undoing a push. Update both sites.

= 1.4.0 =
Push to live: send what you changed on staging up to live, with backups and undo. Update both sites.

= 1.3.7 =
Easier-to-read conflicts and lists. Update both sites.

= 1.3.6 =
Copy everything no longer overwrites your local changes. Update both sites.

= 1.3.5 =
Clearer list when items are already on your site. Update both sites.

= 1.3.4 =
Security and reliability fixes. Update both sites.

= 1.3.3 =
Administrators' pulls bring scripts and embed codes across again; other users' pulls are filtered. Update both sites.

= 1.3.2 =
Scripts and other code are never pulled, for any user. New backups are compressed data files (older ones still restore). Update both sites.

= 1.3.1 =
Pulled content is filtered at every save for users without unfiltered HTML. If you use scheduled pulls, press Save under "Pull automatically" once. Update both sites.

= 1.3.0 =
New backup format and location. Backups made before 1.3.0 are no longer listed; they stay where they were for you to keep or delete. Update both sites.

= 1.2.4 =
Compare and decide conflicts as soon as "Check for changes" finds them. Update both your live and local sites.

= 1.2.2 =
Fixes Copy everything being blocked after an abandoned pull. Note: since 1.2.1, ACF options pages are off by default; if you pulled them on 1.2.0, switch them back on under Settings → What to pull.

= 1.2.1 =
ACF options pages are now off by default: if you pulled them on 1.2.0, switch them back on under Settings → What to pull. Also fixes comment conflicts, keeps commenter IP addresses on live and makes sure only one pull runs at a time. Update both sites.

= 1.2.0 =
A simpler screen, choose what to pull, history, scheduled pulls and a connection check. Update both your live and local sites.

= 1.1.0 =
Security and reliability improvements. Update both your live and local sites.

= 1.0.0 =
First release. Install it on both your live and local sites.
