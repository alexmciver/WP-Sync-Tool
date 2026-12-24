# Changelog

## 1.6.2
- Conflicts show who last changed the item on live, and when. Both sites need 1.6.2 to show the time.
- Clearer note before the first pull: live only has changes from after LivePull was installed there.
- Copy everything from one site of a multisite network now copies just that site.
  - Only its own tables, uploads and people come across. Authors with no role on that site, and other network administrators, come across by name only, with no email or login.
  - Plugins switched on for the whole network need switching on again after the copy.
- Deleting LivePull from a network cleans up every site, not just the main one.
- Pulling into a site that's on a network isn't supported yet.

## 1.6.1.1
- Fix: pulled menus match live. Links already here are reused instead of doubled, and old ones live no longer has are removed. Links you added here stay. Update both sites.
- Fix: links to live written with or without `www`, or starting with `//`, now switch to the local address.

## 1.6.1
- Local and staging copies leave out analytics and marketing tags, and hold outgoing email (listed under *Settings*). Both can be switched off there, or with `LIVEPULL_BLOCK_TRACKING` and `LIVEPULL_HOLD_EMAIL`.
- *Put back* in the change log restores deleted pages, posts, products, terms and menus for 30 days. Media can't be put back.
- The change log also lists plugins, themes, logins, users, settings and menu locations. Turn this off with `LIVEPULL_RECORD_ACTIVITY`.
- The change log says what changed, such as "edited: title, featured image", and deleted items keep their name.
- Must-use plugins are listed on the Plugins tab, except the host's own.
- Fix: background changes by plugins (cookie scanners, link counters, image optimisers) no longer show up as edits.

## 1.6.0
- New *Plugins* tab, to install the plugin versions live has. Premium plugins come from live's own files once you've approved it there. Also `wp livepull plugins`.
- New change log showing who changed what, on each site.
- Pull one person's edits with *Changed by*, or `--by` in the terminal.
- *Push to live* points out pages with changes that were only autosaved.
- LivePull has its own item in the admin sidebar. Old links under Tools still work.
- Clearer steps for getting a grant code for Copy everything.
- Fix: Copy everything could stop with "Duplicate entry … for key PRIMARY" after a timeout.
- Fix: deleting a second copy of LivePull wiped the data of the one in use. If that happened to you, run *Copy everything* once on each local site.

## 1.5.0
- Optional anonymous usage stats, off by default. The README lists what's sent.
- Fix: the "installed more than once" warning counted other plugins with similar names.

## 1.4.2
- Push codes last 7 days at most, 1 hour by default. Older codes with no expiry stop working 7 days after they were made.
- Scripts are filtered out of pushes unless an administrator on live ticks *Allow scripts in the next push*.
- Live emails the administrator who allowed pushes when one arrives.
- *Copy everything* needs a one-use code from live, valid for an hour. The old *Always allow* setting no longer works, but `LIVEPULL_ALLOW_FULL_COPY` does.
- Only file types WordPress allows in the media library are copied into uploads.
- Custom fields and settings that contain PHP objects are skipped and listed in the report.
- Settings that look like credentials are never read or sent, even if a filter lists them.
- A backup that can't be written completely stops with an error and leaves no partial file.
- Kadence and GenerateBlocks images point at the local copy after a pull.
- Fix: Otter's stylesheet cache caused false conflicts.
- Fix: *Changes waiting on live* only counts what a pull would bring.
- Fix: an undo made in the same second as the last check wasn't offered to push again.

## 1.4.1
- Fix: *Changes waiting on live* also counted LivePull's own records.
- Fix: something deleted on live that's already in the Bin here is no longer a conflict.

## 1.4.0
- **Push to live.** Send pages, posts, media, menus and terms from staging to live.
  - Off until live allows it with a push code.
  - Anything the client has also changed is left out unless you choose to replace it.
  - Images, categories and parent pages go along if live doesn't have them.
  - Deletions are unticked by default, and media is never deleted.
  - Live backs up first, puts everything back if a push fails, and can undo it later.
  - WooCommerce stock, sales and review counts are left alone.
  - Terminal: `push-allow`, `push-off`, `pushes` and `push-undo` on live, `push-connect` and `push` on staging.
- The changelog can be read inside WordPress.
- Fix: deleting media on live wasn't recorded, so pulls never noticed.

## 1.3.7
- Items are shown by name, such as `Menu link "Services" in the "Header" menu`, instead of by type and ID.
- A menu and its links are one row under *Conflicts*.

## 1.3.6
- Copy everything keeps your local edits and puts them back afterwards. Untick *Keep my changes on this site*, or use `--discard-local`, for an exact copy.

## 1.3.5
- *Check for changes* shows items that are already on your copy under their own heading, and links them instead of duplicating.

## 1.3.4
- Settings that look like API keys or passwords are never pulled or compared.
- LivePull stops if live redirects from https to http.
- A full disk stops the backup, and the pull, with an error.
- Pruning never removes the backup that was just made.

## 1.3.3
- Administrators get scripts and embed codes as they are on live. For anyone else they're filtered out, and the report says so.

## 1.3.2
- Pulled HTML is filtered for everyone (changed again in 1.3.3).
- Backups are gzip data files. Ones from 1.3.0 and 1.3.1 can still be restored.

## 1.3.1
- The HTML filter also covers the last save after IDs are mapped.
- Scheduled pulls from before 1.3.0 wait until an administrator saves *Pull automatically* again.

## 1.3.0
- Pulled content follows WordPress's `unfiltered_html` permission. Use `--user=<admin>` in the terminal.
- New backup format. Older `.sql` backups aren't listed any more, but the files are still there.
- Backups and temporary files are kept in one folder, `uploads/livepull-<random>`.
- Copy everything rebuilds tables from their structure instead of running live's SQL.

## 1.2.4
- Conflicts can be decided straight after a check, before pulling.
- The Updates screen shows WordPress compatibility.
- Settings are listed by name, such as "Site title".
- New logo.

There's no 1.2.3. It was published by mistake and withdrawn.

## 1.2.2
- Fix: an abandoned pull could block Copy everything for good.
- Fix: full scans sent settings and categories again with every page of comments.
- Scheduled pulls that are too big for one run carry on next time.
- Updates are only accepted from this repository's releases.

## 1.2.1
- Comments can be compared, taken from live and held back.
- Commenters' IP addresses and anti-spam data are never sent.
- Only one pull can run at a time, including restores and scheduled pulls.
- Schedules are kept after Copy everything or a restore.
- Pull backups (10) and full copy backups (3) are kept separately.
- Failed scheduled pulls are emailed once, not on every run.
- ACF options pages are off by default. If you used them in 1.2.0, switch them back on.
- Fix: media was skipped if live's list of uploads expired part-way.
- Fix: a PHP 8.4 deprecation notice.

## 1.2.0
- Simpler screen with tabs, a status line and a short setup guide.
- Tick what to pull. The rest is held back for later.
- Compare a conflict side by side.
- History of pulls, copies and restores.
- Scheduled pulls, with an email summary.
- *Fix it* checks the connection step by step, and *Report a problem* gathers the details for an issue.
- Optional: page builder templates, forms, comments and ACF options pages.
- Updates are signed.

## 1.1.0
- The key is only ever sent to the live site, even if it redirects.
- Pulls refuse settings, post types and taxonomies they aren't meant to change.
- Copy everything moves files into place at the end, so cancelling leaves the site as it was.
- Restores are all or nothing.
- Pull backups no longer include users.
- The admin screen can be translated.

## 1.0.0
- First release.
