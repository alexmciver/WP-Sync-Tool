<p align="center"><img src="docs/logo.png" alt="LivePull" width="380"></p>

**Pull your client's content changes from a live WordPress site into your local or staging copy, without overwriting your own work.**

You're building or fixing something on a local or staging copy. Meanwhile the client keeps adding posts, pages, products and images on the live site. Normally you either work on stale content or copy the whole database down again and lose your changes. LivePull gives you a third option: bring across just what changed on live, and leave anything you've changed locally alone.

Changed in both places? It's flagged as a conflict, never overwritten. Pulls only ever read from live: your client's content and settings there are never changed by a pull.

New in 1.4: when your work on staging is ready, **push it to live**: just the pages, posts, media, menus and categories you changed, with a backup on live first and one-click undo. Pushing is off until you allow it on live.

> **Status: beta.** LivePull is used on real client sites and every release is tested end to end, but it's still young. Bug reports and feedback are very welcome via [Issues](https://github.com/alexmciver/WP-Sync-Tool/issues). It's distributed here on GitHub only, not in the WordPress.org plugin directory (see [Why not WordPress.org?](#why-not-wordpressorg)).

- **Pull changes**: new and edited posts, pages, custom post types, media, categories/tags, custom fields, menus and key site settings. Optionally templates, forms, comments and ACF options pages.
- **You choose what comes across**: *Check for changes* lists every change with a tick box; unticked items are held back for later.
- **Never overwrites your work**: if something changed on live *and* locally, it's left alone and flagged as a conflict. Compare both versions side by side, then decide.
- **History and scheduled pulls**: see what every pull brought across, and pull automatically with an email summary.
- **Fix it**: if the connection fails, a step-by-step check says what's wrong and how to fix it.
- **Copy everything from live**: a full database + uploads copy when you want to start fresh, with URLs rewritten safely.
- **Undo**: a backup is taken before every pull and copy; restore from the dashboard.
- **Push to live** (opt-in): send what you changed on staging up to live, with the client's own edits on live never overwritten, an exact backup on live first, and undo.
- **Works from WordPress or the terminal**: the *LivePull* screen in the admin sidebar, or `wp livepull` (WP-CLI).
- **Pulls never change your live content or settings**: on live, LivePull only keeps its own small change log and ID tags. Only a push you've allowed changes live.

> LivePull is tested end to end on every change (see [Tested with](#tested-with)), but every site is different. It backs up your local site before every pull, and it's worth trying it on a copy first. See [Limitations](#limitations).

![The LivePull screen on a local site](docs/screenshot-local.png)

---

## Requirements

- WordPress 6.2 or newer, PHP 7.4 or newer
- Installed on **both** sites: the live site (the one you pull *from*) and your local/staging copy (the one you pull *into*)
- The live site must be reachable from your local site over the internet (HTTPS recommended)
- Optional: [WP-CLI](https://wp-cli.org/) for the terminal commands

## Install

1. Download **`livepull.zip`** from the [latest release](https://github.com/alexmciver/WP-Sync-Tool/releases/latest). Use this file, not GitHub's "Source code" zip.
2. On **both** sites go to *Plugins → Add New → Upload Plugin*, choose the zip and click **Activate**.

LivePull then tells you about new versions itself, on the Plugins screen and under *LivePull → Check for updates*, and installs them like any other plugin. Every update is checked against a signature before it's installed (see [Security](#security)). Keep both sites on the same version.

## Set up (2 minutes)

1. **On the live site:** *LivePull* → **This is the live site**, then **Copy** the connection code.
2. **On your local site:** *LivePull* → **This is my copy** → paste the code → **Save and connect**.

The status line now shows how many changes are waiting on live.

**Starting point matters.** LivePull records changes on live from the moment it's installed there. The easiest setup is:
- Install on live first, then make your local copy (Local, WP Migrate, All-in-One, …), or use **Copy everything from live** (below). LivePull detects that the database is a fresh copy and pulls only what changes after that.
- Already had a local copy before installing? Do your first pull with **More options → Compare all content with live** (or catch up from the date you made the copy).

## Everyday use

On your local site, open *LivePull* in the admin sidebar:

The status line at the top says where things stand, e.g. *Connected to client.co.uk · last pulled 2 hours ago · 5 changes waiting · 1 conflict*. If live can't be reached, **Fix it** checks each step and says what to change.

| Tab | |
|---|---|
| **Pull** | **Check for changes** lists what changed on live, with a tick box for each and filters by kind. Untick anything you don't want yet, then **Pull selected**: this site is backed up, then the changes come across. Unticked items are held back and offered again next time. |
| **Conflicts** | Items changed on both sides since the last pull. **Compare** shows them side by side; then **Use live version** or **Keep mine**. Below: everything you've edited locally since the last pull. |
| **History** | The last 30 pulls, scheduled pulls, full copies and restores, and what each brought across. |
| **Copy everything** | Make this site an exact copy of live (see below). |
| **Backups** | Restore the backup taken before any pull or copy. |
| **Settings** | What to pull (optional groups), scheduled pulls, the connection, and **Report a problem**. |

## What gets pulled

| Every pull | Only with *Copy everything from live* | Never |
|---|---|---|
| Posts, pages, custom post types (incl. WooCommerce products) | Theme, Customizer and page-builder theme options | WooCommerce orders |
| Media library + files (all sizes) | Widgets and other plugin settings | Logged-in sessions |
| Categories, tags, custom taxonomies | Users | Theme and plugin files (keep those in Git) |
| Custom fields (ACF etc.) and page-builder content | | |
| Menus and menu locations | | |
| Site title, tagline, homepage, posts page, sticky posts, site icon, logo | | |

Optional, switched on under **Settings → What to pull** (or `wp livepull groups --on=…`):

- **Page-builder templates**: Divi Library and Theme Builder, Elementor, Beaver Builder and Bricks templates. Elementor's site kit is never pulled.
- **Forms**: Contact Form 7 and WPForms forms (not entries), including who they email, so test submissions from your copy reach those addresses. Form shortcodes and blocks point at the local form.
- **Comments and reviews**: approved and awaiting approval, with replies kept together. Commenters' names and emails come across; spam, IP addresses and anti-spam data never do, and live only sends comments to sites that pull them.
- **ACF options pages**: these sometimes hold tracking scripts or settings you don't want on a test site, so they're off until you switch them on. Anything that looks like a credential is never pulled (see below).

IDs that point at other content are re-pointed to the matching local items: featured images, galleries, ACF image/relationship/taxonomy fields, Gutenberg blocks, `[gallery]`, Divi galleries, WooCommerce galleries/upsells, Elementor data, menu items, homepage setting. Live URLs are rewritten to your local URL.

If a live item isn't linked to anything locally yet, LivePull looks for the same thing (same post type + slug, same media file, same category slug) and links them instead of creating a duplicate.

### Scripts and embed codes

Pulled content follows WordPress's own rule for the person running the pull (the `unfiltered_html` permission):

- **Administrators** get content exactly as it is on live, including scripts, embed codes and Custom HTML blocks, just as if they had pasted it in themselves.
- **Anyone else** gets everything (content, titles, custom fields, page-builder data and settings) through WordPress's HTML filter, so scripts and similar code are removed. The pull report lists which items were affected.

Scheduled pulls run as the administrator who set them up. In the terminal, add `--user=<admin>`.

### Never pulled

Settings that look like credentials (API keys, including WordPress's AI connector keys, secrets, tokens, passwords and licence keys) are never pulled or shown in *Compare*, whatever the configuration says. Nor are users, sessions or orders in a normal pull.

## Copy everything from live

*LivePull → Copy everything from live* replaces the local database with a copy of live and downloads missing or changed files from live's uploads folder.

**Your local work isn't overwritten.** Anything you've changed on this site since the last pull (pages, posts, media, menus, categories, comments, including things that only exist here) is saved before the copy and put back afterwards. If live changed the same item in the meantime, your version is kept and it's listed under *Conflicts*, where you can compare and choose, just like a pull. Settings (theme, plugin and site settings) always come from live. To get an exact copy of live instead, untick **Keep my changes on this site** (or use `wp livepull clone --discard-local`).

- Off by default on live, because it shares the whole database, so live has to allow each copy with a grant code. The *Copy everything* tab on the local site walks you through it:
  1. Click **Open LivePull on live** (log in to live if it asks).
  2. Under *Copy everything from this site*, click **Allow for 1 hour**.
  3. Click **Copy** next to the grant code (it's shown once).
  4. Back on the local site, paste it into *Grant code from live* and click **Copy everything from live…**.

  The grant works for one copy, within the hour. In the terminal: `wp livepull copy-allow` on live, then `wp livepull clone --grant=<code>` here. There is no “always allow” setting; a site that must leave copies on can still set `LIVEPULL_ALLOW_FULL_COPY` in wp-config.php.
- Your local database is fully backed up first; everything loads into temporary tables and is switched in at the very end, so **Cancel** leaves your site untouched.
- URLs and server paths are rewritten, including inside serialized and JSON data; a different table prefix is handled; a different WordPress version is reconciled automatically.
- Kept from your local site: its URL, its LivePull connection, and "Discourage search engines".
- Afterwards, log in with your **live** username and password.
- If live is one site of a multisite network, only that site is copied: its own tables and uploads, everyone with a role on it, and the authors of its content (by name only if they have no role there). Links to the network's other sites aren't changed into copies of them.

## Push to live

When the work on staging is ready, push it to live instead of redoing it by hand or copying the database up.

**Allow it on live first.** On live: *LivePull* → **Allow pushes**, and choose how long for (1 hour, 1 day or 7 days; 1 hour is the default, and a code never lasts more than 7 days). Incoming scripts are filtered unless you tick **Allow scripts in the next push** on live. Live shows a **push code** once; paste it into staging under *LivePull → Push to live*. The push code is a separate key from the one used for pulls, and **Switch pushes off** on live stops it working straight away. After each accepted push, live emails the administrator who allowed it and shows when it arrived and from which address.

**Choose what goes.** *Check what to push* lists everything changed on staging since your last pull (new, edited and deleted pages, posts, media, menus, categories and tags), with a tick box for each.

- **The client's edits on live are never overwritten.** If something you changed was also changed on live since your last pull, or your last pull left it as a conflict or held it back, it's flagged and left out. Settle it first, or tick *Replace live's version* for that item if you really mean to replace live's version.
- **What it needs comes too.** Images, categories, parent pages and menu targets the pushed items use are sent along if live doesn't have them, and every link and ID is pointed at live's copies.
- **New stays new.** A new item from staging is always created as new on live, even if live has one with the same title or address. Nothing on live is ever taken over. New media whose file name is already used on live is flagged so you can rename it.
- **Deletions are opt-in.** Things you deleted on staging (or moved to its Bin) are listed but unticked. Pages and posts go to live's Bin; media is never deleted by a push. If a page you're deleting has child pages on live, the list says so, because their addresses will change.
- **The client's deletions stick.** If something you're pushing uses an image or page the client has deleted on live, the push stops and names it, instead of quietly bringing it back.
- **Shops keep their numbers.** On products live already has, a push never touches stock, stock status, sales or review counts (or the out-of-stock and rating flags that go with them), and undo never winds them back. A variable product's own stock status follows its variations after a push or undo. A product that has sold on live since your last pull is flagged as changed there; *Replace live's version* updates it while keeping live's stock. Undo asks first before removing a pushed product that has been ordered.
- **Settings and comments stay separate** on each site and aren't pushed.
- **Two staging sites?** Each one's pushes count as live changes for the other: they're pulled across, and flagged as conflicts before anything could overwrite them.
- **Size.** One push carries up to 24 MB of content (media files don't count), so live never runs short of memory. Push bigger jobs in parts.

**Live is always put back if anything goes wrong.** Before changing anything, live saves an exact backup of every item the push will touch. It then applies the push in small steps; if any step fails, or the connection drops part-way, live is put back as it was. If the client edits one of the pushed items while the push is running, the push stops and their edit is kept. An unfinished push is put back automatically after 15 minutes. Changes made by the push run as the administrator who allowed pushes.

**Undo.** Live's *Recent pushes* list shows the last 20 pushes. **Undo this push** puts back everything a push changed and removes what it added, including what other plugins added alongside it (Polylang translation groups, for example). Comments made since are kept. If the client has since edited anything undo would put back, commented on a page the push added, or used pushed media somewhere else, undo lists those and asks before going ahead. Undone items show up on staging as changes to push again.

## Plugins in line with live

The *Plugins* tab on your local site lists plugins whose version differs from live, and plugins live has that your site doesn't. Tick the ones that should match live and click **Match ticked plugins to live**: LivePull installs live's exact version, and switches it on if it's on at live.

- The version on your site is zipped into LivePull's backups folder first (`wp-content/uploads/livepull-…/plugin-backups`, the last 5 per plugin). If installing fails, it's put back automatically. To go back later, download the zip by FTP or your host's file manager and upload it under *Plugins → Add New Plugin → Upload Plugin*.
- Free plugins are downloaded from WordPress.org at live's version. Anything else (premium or custom plugins, or a version WordPress.org no longer has) comes from live's own files: live's LivePull screen opens with **Approve sending plugin files**, and for the next hour your site can download plugin files (not the database), over https only. Live always sends the plugin's code, and leaves out what holds data or secrets: `.git` and `node_modules` folders, logs, database dumps, backups, `.env` and key files, and anything that isn't PHP in a `backups`, `cache`, `logs`, `tmp`, `exports`, `storage` or `uploads` folder at the top of the plugin. To send nothing from live, add `define( 'LIVEPULL_ALLOW_PLUGIN_FILES', false );` to live's wp-config.php.
- Plugins newer on your site than on live aren't ticked (that would be a downgrade), and plugins kept in Git on your site (the plugin folder, `wp-content` or the whole site) are left alone.
- Must-use plugins are included (with the folder many of them load), except your host's own on live (WP Engine, Kinsta, GoDaddy, SiteGround and others), which belong to live's server. Drop-ins such as `object-cache.php` are never copied.
- LivePull itself is never listed; it updates itself.
- Terminal: `wp livepull plugins` lists the differences; `wp livepull plugins --update=all --yes` makes them match live.

## Copies stay quiet

A local or staging copy has live's plugin settings (especially after *Copy everything*), so on its own it would report your visits and test orders to the client's analytics and email their customers. On a copy (a site connected to live, whether it's a local site, a staging subdomain or a /staging/ folder), LivePull:

- **takes tracking out of pages**: Google Analytics and Tag Manager (including Site Kit's), Google/Microsoft/LinkedIn/TikTok/Pinterest/Facebook ads and pixels, Hotjar, Clarity, HubSpot, Klaviyo, Plausible, Fathom, Matomo Cloud and similar. Each is replaced by an HTML comment, so you can see what was taken out. Add your own with the `livepull_tracking_hosts` filter.
- **holds outgoing email**: nothing is sent, and the last 50 held emails are listed under *Settings*. Works with FluentSMTP, WP Mail SMTP, Post SMTP and Easy WP SMTP. LivePull's own notices still reach you.

Both are on by default. Switch them under *Settings → Keep this copy quiet*, or with `define( 'LIVEPULL_BLOCK_TRACKING', false );` / `define( 'LIVEPULL_HOLD_EMAIL', false );`. Live is never affected, and a copy that later becomes the live site (moved to its own address with a migration tool or a host's "push to live") goes back to behaving normally by itself.

## Who changed what

Each site records which logged-in editor made every change (from 1.6.0 on; earlier changes show "not recorded"). A change no editor made, such as a scheduled task, the terminal, or a shop order changing stock, shows as "automatic". People are told apart by their display name, which they can change themselves, so treat it as a guide rather than proof. Pulls send the display names of live's editors to your local site.

- **Change log** (on live: its own section on the LivePull screen; on a local site: under *History*): when, who and what happened, newest first.
  - Content: "added", "edited: title, content, featured image, SEO title", "moved to the Bin", "deleted", with each item's name kept even after it's deleted. Menus too: `menu "Main menu" deleted (with its 12 links)`.
  - Site events, never pulled or pushed: plugins and themes installed, updated, switched on or off and deleted; logins and failed logins; users added, deleted or given a new role; settings changed (old → new; values of keys and secrets hidden); Customizer saves; which menu shows in which place.
  - **Put back**: deleted pages, posts, products, categories, tags, menu links and whole menus (with all their links, in order) can be put back from their row for 30 days, exactly as they were. So can a menu taken out of its place. LivePull keeps a copy of each deleted item in its protected folder in uploads for that long. Deleted media can't be put back (WordPress deletes the files).
  - Narrow it to content or site events, and to one person. Switch site events off with `define( 'LIVEPULL_RECORD_ACTIVITY', false );`. No IP addresses are recorded. For pages and posts, **See what changed** opens WordPress's own before-and-after view of that edit (needs revisions switched on).
- **Pull one person's edits**: the pull preview shows who changed each item on live ("by Steve"). Under *Changed by*, pick a person to tick only their changes; the rest are held back for a later pull. Terminal: `wp livepull pull --by="Steve Smith"`.

## Terminal (WP-CLI)

Run in your local site's folder.

```
wp livepull status                     # connection + what's waiting
wp livepull pull --dry-run             # preview
wp livepull pull                       # pull (backs up first)
wp livepull pull --since=2026-01-01    # catch up on everything changed since a date
wp livepull pull --exclude=<key,…>     # hold some items back (keys from --dry-run)
wp livepull pull --include-held=all    # also pull items held back earlier
wp livepull held [--forget=all]        # items held back
wp livepull history [--details]        # past pulls, copies and restores
wp livepull schedule --every=daily     # pull automatically (off, hourly, twicedaily, daily, weekly)
wp livepull groups --on=comments,forms # optional things to pull
wp livepull doctor                     # check the connection step by step
wp livepull report                     # details for a bug report (no keys)
wp livepull conflicts                  # list conflicts
wp livepull take <id> [--term]         # use live's version
wp livepull keep <id> [--term]         # keep yours
wp livepull local-changes              # what you've changed locally
wp livepull clone                      # copy everything from live (keeps your local changes)
wp livepull clone --discard-local      # exact copy of live
wp livepull backups                    # list backups
wp livepull restore [<file>]           # undo
wp livepull connect <connection-code>  # connect without the admin screen
wp livepull stats [on|off|status]      # anonymous usage stats (off by default)
wp livepull key                        # (on live) show the connection code
wp livepull push-allow --expires=1d    # (on live) allow pushes and show the push code (1h, 1d, 7d, 30d, never)
wp livepull push-off                   # (on live) stop pushes
wp livepull pushes                     # (on live) recent pushes
wp livepull push-undo <id> [--force]   # (on live) undo a push
wp livepull push-connect <push-code>   # (on staging) save the push code
wp livepull push --dry-run             # (on staging) what would be pushed
wp livepull push [<key>…] [--all] [--deletions] [--force=<key,…>]
```

## Security

- The key only allows **reading** from live. It's compared in constant time and must be 32+ characters. Treat the connection code like a password.
- **Pushes are off unless live allows them.** The push code holds a separate key that live stores only as a hash, can expire, and stops working when pushes are switched off. Pushes need https (except to a local address), only accept public content types plus media, menus, reusable blocks and the template and form types LivePull syncs (never settings, users, plugin records or code), can never turn an existing item on live into another kind, only upload files that belong to the media being pushed and that the administrator who allowed pushes could upload themselves, and run as that administrator. Live keeps an exact backup of what each push changed, so it can be undone.
- Use `https://` for the live site. LivePull warns if the key would travel over plain HTTP to a public host, and if an https live site redirects to plain http it stops rather than send the key unencrypted.
- *Copy everything* is opt-in and can be time-limited; logged-in sessions are never copied.
- Backups are compressed data files (never PHP) in a protected LivePull folder in uploads, with an unguessable folder name, unguessable file names and deny rules for Apache, LiteSpeed and IIS. On nginx, which ignores those rules, the random names are what protect them, so consider `LIVEPULL_BACKUP_DIR` to keep backups outside the web root. Every write is checked, so a full disk stops a pull rather than leaving an incomplete backup. Restores use prepared queries only.
- Files from live are only written inside uploads and never as executable or server-config files (`.php`, `.phar`, `.htaccess`, `.user.ini`…). Media is only downloaded from the live site or public addresses, never private, internal or cloud-metadata addresses.
- Updates are only installed from this repository's releases over HTTPS, and only if the download matches its published checksum **and** carries a valid signature from the release workflow (Ed25519; the private key is a repository secret, the public key is in the plugin). Set `LIVEPULL_DISABLE_UPDATER` to turn update checks off.
- Deleting the plugin removes its settings, log, ID tags and backups.

Found a vulnerability? Please report it privately: see [SECURITY.md](SECURITY.md).

## Configuration

Everything works without configuration. Optional `wp-config.php` constants:

```php
define( 'LIVEPULL_REMOTE', 'https://live.example' );          // instead of the connection screen
define( 'LIVEPULL_SECRET', '…' );                              // same key on both sites, instead of the screen
define( 'LIVEPULL_REMOTE_BASIC_AUTH', 'user:pass' );           // live/staging behind HTTP basic auth
define( 'LIVEPULL_SSL_VERIFY', false );                        // staging with a self-signed certificate
define( 'LIVEPULL_PAGE_SIZE', 20 );                            // smaller batches for huge page-builder pages
define( 'LIVEPULL_PULL_MENUS', false );                        // don't pull menus
define( 'LIVEPULL_PULL_OPTIONS', 'option_a,option_b' );        // pull extra options
define( 'LIVEPULL_EXCLUDE_POST_TYPES', 'my_cpt' );             // never pull these post types
define( 'LIVEPULL_EXCLUDE_TAXONOMIES', 'my_tax' );
define( 'LIVEPULL_DEFAULT_AUTHOR', 'alex' );                   // fallback author on local
define( 'LIVEPULL_BACKUP_DIR', '/absolute/path' );             // where backups go
define( 'LIVEPULL_ALLOW_FULL_COPY', true );                    // (live) allow Copy everything permanently
define( 'LIVEPULL_LOG_DAYS', 180 );                            // (live) days of change history to keep
define( 'LIVEPULL_AUTO_UPDATE', true );                        // install updates automatically
define( 'LIVEPULL_DISABLE_UPDATER', true );                    // never check GitHub for updates
define( 'LIVEPULL_DISABLE_STATS', true );                      // never send anonymous usage stats (they're off unless you switch them on)
```

## Extending

If a theme or plugin stores a post/image ID somewhere LivePull doesn't know about, register it so it's re-pointed:

```php
add_filter( 'livepull_meta_ref_keys', function ( $keys, $meta, $type ) {
	if ( 'post' === $type && isset( $meta['hero_image_id'] ) ) {
		$keys['hero_image_id'] = 'post';
	}
	return $keys;
}, 10, 3 );
```

Other filters: `livepull_ignored_meta_patterns` (plugin cache fields that shouldn't count as edits), `livepull_walk_content` (custom shortcodes), `livepull_content_meta_keys` (builder data), `livepull_block_id_attributes`, `livepull_excluded_post_types`, `livepull_excluded_taxonomies`, `livepull_ignored_meta_keys`, `livepull_pulled_options`, `livepull_option_refs`, `livepull_backup_tables`, `livepull_full_copy_skip_tables`, `livepull_full_copy_skip_dirs`. Actions: `livepull_after_pull`, `livepull_imported_post`, `livepull_imported_term`.

## Tested with

Every release is checked by an end-to-end test suite that builds a real live site and a local site (with different IDs and table prefixes), pulls content across, edits it on live, pulls again and runs *Copy everything*. It currently covers:

| Area | Tested with |
|---|---|
| Editors / page builders | Gutenberg core blocks, Elementor, Beaver Builder, SiteOrigin Page Builder, Spectra, Kadence Blocks, GenerateBlocks, Divi 4 (with Divi 4.27.9 installed) and Divi 5 content* |
| Shop | WooCommerce simple and variable products, galleries, upsells, attributes |
| Fields / SEO / languages | ACF (image, relationship, taxonomy fields, options pages), Yoast SEO, Polylang |
| Optional groups | Comments and replies, Contact Form 7 forms (block and shortcode), Divi Theme Builder header shown on local, media on an unreachable CDN |
| Site structure | Menus, menu locations, homepage and posts page, site title, logo, icon |
| Safety | Conflicts (edited on both sides), deletions, undo, *Copy everything* |

\* Divi is a paid theme, so it isn't in the repo. Without it the suite checks Divi's saved content arrives intact; add `LIVEPULL_TEST_THEME=/path/to/Divi.zip` to also check pages display, Theme Builder and Theme Options. Divi 5 pages are checked for content only. Bricks, Oxygen, WPBakery and Brizy data is handled the same way but not yet covered by tests.

The suite runs automatically on GitHub on every change, on PHP 7.4, 8.0, 8.1, 8.2, 8.3 and 8.4, together with WordPress's [Plugin Check](https://wordpress.org/plugins/plugin-check/) coding-standards tool.

**Big sites.** `tests/perf.sh` builds a live site with 10,000 posts, 1,500 images and 300 categories. Latest results:

| | Time | Peak memory |
|---|---|---|
| First pull (11,800 items, 1,500 image files) | 3 min | 151 MB |
| Next pull (100 edits, 20 new, 10 deleted), including the backup | 3 s | 96 MB |
| Copy everything (89,000 database rows) | 5 s | 96 MB |

To run the tests yourself (needs PHP, MySQL/MariaDB and WP-CLI; put plugin zips in a folder):

```bash
LIVEPULL_TEST_PLUGINS=~/plugin-zips DB_USER=root DB_PASS=secret tests/run.sh
tests/run.sh elementor woocommerce   # just some scenarios
tests/multisite.sh                   # just the multisite network tests (no plugin zips needed)
tests/perf.sh                        # big-site test
```

## Limitations

- **Pushes carry content, not code or settings.** Theme and plugin files, settings, users and comments are deployed your usual way. Media is never deleted by a push.
- **Polylang:** pages and posts keep their language and translations, but a category's or tag's language isn't carried across yet. If a category has a language on one site and not the other, Polylang may file a post under its own copy of that category for the post's language.
- **Multisite:** live can be one site of a network (pull, push and Copy everything all work with it). The site you pull into can't be on a network yet.
- Not supported yet: **WPML** (Polylang content works as normal posts/terms), **Gravity Forms** forms and other data kept in plugin-specific tables during normal pulls. Use *Copy everything* for those.
- Conflicts are per item (a whole post or term), not per field.
- Must-use-plugin installs work but can't update themselves.

## Why not WordPress.org?

LivePull went through the WordPress.org plugin review. Their rules don't allow a plugin to save scripts into a site, even when an administrator runs it, and keeping a client's content exactly as it is on live (tracking snippets, embeds, Custom HTML) is the point of LivePull. Rather than ship a version that quietly changes content, it's distributed here, with signed updates. The review did lead to several security improvements, all of which are in this version.

## FAQ / troubleshooting

**Something's not working.** *Settings → Report a problem* gathers your set-up and recent pulls (never keys) and opens a GitHub issue with them filled in. For connection trouble, press **Fix it** (or `wp livepull doctor`) first.

**"You're up to date" but I changed something on live.** On live, open *LivePull* and look at the *Change log*. If your edit isn't listed, it's a kind of change normal pulls don't track (see the table above), so use *Copy everything*. If it is listed, check both sites run the same LivePull version.

**"Invalid sync key".** Copy the connection code from live again.

**"The live site returned a web page instead of data".** A page cache or firewall on live is answering instead of WordPress. Exclude `/wp-json/` and URLs containing `rest_route=` from caching (host cache, cache plugin, Cloudflare rules). Quick check: open `https://your-live-site/wp-json/livepull/v1/status`: you should see `"Invalid sync key."`, which means LivePull is running and protected.

**"Another pull is already running".** If nothing is running (the tab was closed mid-pull), click **Unlock and pull again**. It also unlocks itself after 15 minutes.

**Duplicate pages after a pull.** Use the *Backups* tab to restore the backup from before that pull, update to the latest version (it matches existing content), and pull again.

## Usage stats

LivePull can send **anonymous usage stats**. It is **off by default** and sends nothing until an administrator switches it on, under *LivePull → Settings → Share anonymous usage stats*, in the one-time question on LivePull's own screen, or with `wp livepull stats on`.

While it is on, WordPress sends one small message a week (a background request, which never slows a page down) to `https://alexmwebdesign.co.uk/wp-json/livepull-stats/v1/ping`. It contains exactly these fields and nothing else:

| Field | Example | What it is |
|---|---|---|
| `site_id` | `3f2b…` (a random UUID) | Made once when you switch stats on, stored in this site's database, and never worked out from your site address or anything else. |
| `livepull` | `1.5.0` | The LivePull version. |
| `edition` | `github` | `github` or `wordpress-org`. |
| `wp` | `6.9` | The WordPress version. |
| `php` | `8.3.12` | The PHP version. |
| `role` | `live` | `live`, `local` (a local or staging copy) or `unknown`. |
| `pull`, `push`, `full_copy` | `true` / `false` | Whether pulls, pushes and Copy everything are set up on this site right now. |

It never includes your site address, any email address, any content, any user, or any setting values. The request carries no cookies and a User-Agent of just `LivePull/<version>` (not WordPress's usual one, which contains the site address). As with any web request, the receiving server sees the sending server's IP address; the receiver LivePull's author runs does not store IP addresses or User-Agents.

**To turn it off:** untick it under *Settings* (or press *No thanks*), or run `wp livepull stats off`. That removes the scheduled event, so nothing more is sent. To make sure it can never be switched on, add `define( 'LIVEPULL_DISABLE_STATS', true );` to `wp-config.php`. Deleting the plugin removes the setting and the site ID. A database copy of another site (Copy everything, or a migrated database) never inherits that site's choice or ID.

To send the stats to your own address instead, set `LIVEPULL_STATS_ENDPOINT` (or use the `livepull_stats_endpoint` filter) to an `https://` URL. The receiver the author uses is in [`tools/livepull-stats-receiver/`](tools/livepull-stats-receiver/).

## Contributing

Bug reports and pull requests are welcome: see [CONTRIBUTING.md](CONTRIBUTING.md). Please include your WordPress, PHP and LivePull versions, and what you expected vs what happened.

## Licence

GPL-2.0-or-later, see [LICENSE](LICENSE). Made by [Alex McIver / Alex M Web Design](https://alexmwebdesign.co.uk). LivePull is provided as is, without warranty. Always keep backups.
