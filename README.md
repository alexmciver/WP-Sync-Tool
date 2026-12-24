<p align="center"><img src="docs/logo.png" alt="LivePull" width="380"></p>

**Pull your client's content changes from a live WordPress site into your local or staging copy, without losing your own work.**

You're working on a local copy while the client keeps adding posts, pages and products on live. Normally you either carry on with stale content or copy the whole database down again and lose your changes. LivePull brings across just what changed on live. If you've both edited the same thing, it's flagged as a conflict and left for you to decide.

> **Status: beta.** I use it on real client sites, but it's still young. Bug reports are welcome in [Issues](https://github.com/alexmciver/WP-Sync-Tool/issues).

- Pulls posts, pages, custom post types, media, terms, custom fields, menus and key site settings
- Lets you pick what comes across, and holds the rest back for later
- Compares conflicts side by side
- Pushes your work from staging to live, with undo (off until live allows it)
- Copies the whole site when you want to start fresh
- Matches plugin versions to live
- Backs up before every pull and copy
- Works from the admin screen or WP-CLI

Pulls never change live's content or settings. LivePull only keeps its own change log and ID tags there. Try it on a copy first, and see [Limitations](#limitations).

![The LivePull screen on a local site](docs/screenshot-local.png)

---

## Requirements

- WordPress 6.2 or newer, PHP 7.4 or newer
- Installed on **both** sites: the live site (the one you pull *from*) and your local/staging copy (the one you pull *into*)
- The live site must be reachable from your local site over the internet (HTTPS recommended)
- Optional: [WP-CLI](https://wp-cli.org/) for the terminal commands

## Install

1. Download **`livepull.zip`** from the [latest release](https://github.com/alexmciver/WP-Sync-Tool/releases/latest), not GitHub's "Source code" zip.
2. On **both** sites go to *Plugins → Add New → Upload Plugin*, choose the zip and click **Activate**.

Updates show up on the Plugins screen like any other plugin. Keep both sites on the same version.

## Set up (2 minutes)

1. **On live:** *LivePull* → **This is the live site**, then **Copy** the connection code.
2. **On your copy:** *LivePull* → **This is my copy** → paste the code → **Save and connect**.

LivePull records changes on live from when it's installed there, so install it on live first and then make your local copy. If you already have a copy, do your first pull with **More options → Compare all content with live**, or catch up from the date you made it.

## Everyday use

| Tab | |
|---|---|
| **Pull** | **Check for changes** lists what changed on live. Untick anything you don't want yet, then **Pull selected**. |
| **Push to live** | Send your changes up to live. |
| **Conflicts** | Things changed on both sides. **Compare** them, then **Use live version** or **Keep mine**. |
| **History** | Recent pulls, copies and restores, and this site's change log. |
| **Plugins** | Plugins that differ from live. |
| **Copy everything** | Make this site a full copy of live. |
| **Backups** | Restore the backup from before any pull or copy. |
| **Settings** | What to pull, scheduled pulls and the connection. |

If live can't be reached, **Fix it** checks each step and says what to change.

## What gets pulled

| Every pull | Only with *Copy everything from live* | Never |
|---|---|---|
| Posts, pages, custom post types (incl. WooCommerce products) | Theme, Customizer and page-builder theme options | WooCommerce orders |
| Media library + files (all sizes) | Widgets and other plugin settings | Logged-in sessions |
| Categories, tags, custom taxonomies | Users | Theme and plugin files (keep those in Git) |
| Custom fields (ACF etc.) and page-builder content | | |
| Menus and menu locations | | |
| Site title, tagline, homepage, posts page, sticky posts, site icon, logo | | |

These are off by default. Switch them on under **Settings → What to pull**, or with `wp livepull groups --on=…`:

- **Page builder templates**: Divi Library and Theme Builder, Elementor, Beaver Builder and Bricks. Not Elementor's site kit.
- **Forms**: Contact Form 7 and WPForms, but not entries. This includes who they email, so test submissions will reach those addresses.
- **Comments and reviews**: approved and pending ones, with names and emails. Spam and IP addresses are left out.
- **ACF options pages**: check these for tracking scripts first.

IDs and URLs inside content are switched to your copy's: featured images, galleries, ACF fields, blocks, shortcodes, page builder data and menu items. If something on live is already on your copy (same type and slug, or same file), the two are linked instead of duplicated. Menu links are matched by their text and where they go, and links that aren't in live's menu are removed unless you added or edited them on your copy.

### Scripts and embed codes

Administrators get content exactly as it is on live, scripts included. For anyone else it goes through WordPress's HTML filter, and the report lists what was removed. Scheduled pulls run as whoever set them up. In the terminal, add `--user=<admin>`.

### Never pulled

Users, sessions and orders, and any setting that looks like a credential (API keys, tokens, passwords, licence keys), whatever the configuration says.

## Copy everything from live

Replaces your local database with live's and downloads missing or changed uploads. Afterwards, log in with your **live** username and password.

Live has to allow each copy:

1. On your copy, open the *Copy everything* tab and click **Open LivePull on live**.
2. On live, click **Allow for 1 hour** and copy the grant code. It works once.
3. Paste it on your copy and click **Copy everything from live…**

In the terminal, run `wp livepull copy-allow` on live, then `wp livepull clone --grant=<code>` on your copy.

- Your local edits since the last pull are put back afterwards. If live changed the same item, yours is kept and listed under *Conflicts*. For an exact copy, untick **Keep my changes on this site** or use `--discard-local`.
- Settings always come from live, except your site's URL, its LivePull connection and "Discourage search engines".
- Your database is backed up first, and nothing changes until the very end, so you can cancel while it runs.
- Copying one site of a multisite network brings only that site's content, uploads and people.

## Push to live

On live, go to *LivePull* → **Allow pushes** and choose 1 hour, 1 day or 7 days. Paste the push code into *Push to live* on staging, then **Check what to push**.

- **Conflicts:** anything also changed on live since your last pull is left out, unless you tick *Replace live's version*.
- **Dependencies:** images, categories, parent pages and menu targets go too if live doesn't have them. If the client has deleted one on live, the push stops and tells you.
- **New items** are always created as new, even if live has one with the same title.
- **Deletions** are listed but unticked. Pages and posts go to live's Bin. Media is never deleted.
- **WooCommerce:** stock, sales and review counts on live's products are left alone. A product that's sold since your last pull counts as changed on live.
- **Scripts** are filtered out unless live ticks *Allow scripts in the next push*.
- Settings and comments aren't pushed, and one push can hold up to 24 MB of content, not counting media files.

Live backs up everything a push will touch. If the push fails, or the client edits one of the items while it's running, live is put back as it was. An unfinished push is put back after 15 minutes.

To undo a push, use *Recent pushes* on live. If the client has edited or used anything since that undo would change, it lists those and asks first.

## Plugins in line with live

The *Plugins* tab lists plugins that are missing or on a different version. Tick the ones you want and click **Match ticked plugins to live**.

- Free plugins come from WordPress.org. Premium and custom ones come from live's own files, once you've clicked **Approve sending plugin files** there. Logs, database dumps, backups and key files are left out. To turn this off, add `define( 'LIVEPULL_ALLOW_PLUGIN_FILES', false );` on live.
- Your current version is zipped first, and put back if the install fails. The last 5 per plugin are kept in `wp-content/uploads/livepull-…/plugin-backups`.
- Downgrades aren't ticked by default, and plugins kept in Git are left alone.
- Must-use plugins are included, apart from your host's own. Drop-ins aren't.

## Copies stay quiet

A copy has all of live's settings, so test orders could email real customers and show up in the client's analytics. On a copy, LivePull:

- **removes tracking** from pages: Google Analytics, Tag Manager, ad pixels, Hotjar, Clarity and similar. Add your own with the `livepull_tracking_hosts` filter.
- **holds outgoing email** and lists the last 50 under *Settings*. This only covers email sent through WordPress, not services like Mailchimp that send by themselves.

Turn either off under *Settings → Keep this copy quiet*, or with `LIVEPULL_BLOCK_TRACKING` and `LIVEPULL_HOLD_EMAIL`. If the copy later moves to its own address and becomes the live site, both stop by themselves.

## Who changed what

The change log (on live's LivePull screen, and under *History* on a copy) shows who changed what and when:

- **Content**, such as "edited: title, featured image" or "moved to the Bin". **See what changed** opens the WordPress revision.
- **Site events**: plugins, themes, logins, users and settings. These are never pulled or pushed. Turn them off with `define( 'LIVEPULL_RECORD_ACTIVITY', false );`.

"Automatic" means no editor did it, for example a scheduled task or an order changing stock. IP addresses aren't recorded.

**Put back** restores deleted pages, posts, products, terms and whole menus for 30 days. Media can't be put back.

To pull one person's changes, use *Changed by* in the pull preview or `wp livepull pull --by="Steve Smith"`.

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
wp livepull copy-allow                 # (on live) get a grant code for one copy
wp livepull clone --grant=<code>       # copy everything from live (keeps your local changes)
wp livepull clone --discard-local      # exact copy of live
wp livepull plugins [--update=all]     # plugins that differ from live
wp livepull backups                    # list backups
wp livepull restore [<file>]           # undo
wp livepull connect <connection-code>  # connect without the admin screen
wp livepull stats [on|off|status]      # anonymous usage stats (off by default)
wp livepull key                        # (on live) show the connection code
wp livepull push-allow --expires=1d    # (on live) allow pushes and show the push code (1h, 1d, 7d)
wp livepull push-off                   # (on live) stop pushes
wp livepull pushes                     # (on live) recent pushes
wp livepull push-undo <id> [--force]   # (on live) undo a push
wp livepull push-connect <push-code>   # (on staging) save the push code
wp livepull push --dry-run             # (on staging) what would be pushed
wp livepull push [<key>…] [--all] [--deletions] [--force=<key,…>]
```

## Security

- The connection key can only **read** from live. Treat it like a password.
- Pushes use a separate key, which live stores as a hash and can switch off at any time. They need https (except to a local address), can't touch settings, users or code, and run as the administrator who allowed them.
- *Copy everything* needs a one-use code from live. Logged-in sessions are never copied.
- If an https live site redirects to http, LivePull stops rather than send the key unencrypted.
- Backups are kept in a randomly named folder in uploads with deny rules. nginx ignores those rules, so there it's worth setting `LIVEPULL_BACKUP_DIR` to a folder outside the web root.
- Files from live only go into uploads, and never as PHP or server config. Media is only downloaded from live or public addresses.
- Updates have to match the release's checksum and signature.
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
define( 'LIVEPULL_DISABLE_STATS', true );                      // keep usage stats off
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

The test suite builds a live and a local site, then pulls, edits, pulls again, pushes and runs *Copy everything*. It covers:

| Area | Tested with |
|---|---|
| Editors / page builders | Gutenberg core blocks, Elementor, Beaver Builder, SiteOrigin Page Builder, Spectra, Kadence Blocks, GenerateBlocks, Divi 4 (with Divi 4.27.9 installed) and Divi 5 content* |
| Shop | WooCommerce simple and variable products, galleries, upsells, attributes |
| Fields / SEO / languages | ACF (image, relationship, taxonomy fields, options pages), Yoast SEO, Polylang |
| Optional groups | Comments and replies, Contact Form 7 forms (block and shortcode), Divi Theme Builder header shown on local, media on an unreachable CDN |
| Site structure | Menus, menu locations, homepage and posts page, site title, logo, icon |
| Safety | Conflicts (edited on both sides), deletions, undo, *Copy everything* |

\* Divi is a paid theme, so it isn't in the repo. Set `LIVEPULL_TEST_THEME=/path/to/Divi.zip` to include the display tests. Divi 5 is only tested for content. Bricks, Oxygen, WPBakery and Brizy should work the same way but aren't tested yet.

It runs on GitHub for every change, on PHP 7.4 to 8.4, along with [Plugin Check](https://wordpress.org/plugins/plugin-check/).

**Big sites.** `tests/perf.sh` builds a live site with 10,000 posts, 1,500 images and 300 categories. Results:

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

Their rules don't allow a plugin to save scripts into a site, even when an administrator runs it. Tracking snippets, embeds and Custom HTML are part of a client's content, so I'd rather bring them across as they are and publish it here.

## FAQ / troubleshooting

**Something's not working.** Press **Fix it** (or run `wp livepull doctor`). If that doesn't help, *Settings → Report a problem* opens a GitHub issue with the details filled in, without any keys.

**"You're up to date" but I changed something on live.** Look at the *Change log* on live. If your edit isn't there, normal pulls don't track it, so use *Copy everything*. If it is, check both sites run the same version.

**"Invalid sync key".** Copy the connection code from live again.

**"The live site returned a web page instead of data".** A cache or firewall is answering instead of WordPress. Exclude `/wp-json/` and URLs containing `rest_route=` from caching. To test it, open `https://your-live-site/wp-json/livepull/v1/status`. You should see `"Invalid sync key."`.

**"Another pull is already running".** If you closed the tab mid-pull, click **Unlock and pull again**, or wait 15 minutes.

**Duplicate pages after a pull.** Restore the backup from before that pull, update LivePull on both sites, and pull again.

## Usage stats

**Off by default.** If you switch it on (*Settings → Share anonymous usage stats*, or `wp livepull stats on`), the site sends one message a week to `https://alexmwebdesign.co.uk/wp-json/livepull-stats/v1/ping` with these fields:

| Field | Example | What it is |
|---|---|---|
| `site_id` | `3f2b…` (a random UUID) | Random, made when you switch stats on. |
| `livepull` | `1.5.0` | The LivePull version. |
| `edition` | `github` | `github` or `wordpress-org`. |
| `wp` | `6.9` | The WordPress version. |
| `php` | `8.3.12` | The PHP version. |
| `role` | `live` | `live`, `local` (a local or staging copy) or `unknown`. |
| `pull`, `push`, `full_copy` | `true` / `false` | Whether each is set up on this site. |

It doesn't include your site address, emails, content, users or settings. The receiving server sees your server's IP address, as with any request, but doesn't store it.

To stop, untick it or run `wp livepull stats off`. `define( 'LIVEPULL_DISABLE_STATS', true );` keeps it off for good. `LIVEPULL_STATS_ENDPOINT` sends the message to your own https address instead; the receiver is in [`tools/livepull-stats-receiver/`](tools/livepull-stats-receiver/).

## Contributing

Bug reports and pull requests are welcome: see [CONTRIBUTING.md](CONTRIBUTING.md). Please include your WordPress, PHP and LivePull versions, and what you expected vs what happened.

## Licence

GPL-2.0-or-later, see [LICENSE](LICENSE). Made by [Alex McIver / Alex M Web Design](https://alexmwebdesign.co.uk). LivePull is provided as is, without warranty. Always keep backups.
