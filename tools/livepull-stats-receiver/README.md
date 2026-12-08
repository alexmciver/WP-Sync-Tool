# LivePull Stats Receiver

A small WordPress plugin for the site that **receives** LivePull's optional, anonymous usage stats (the LivePull author's own site, `alexmwebdesign.co.uk`). It is **not** part of the LivePull plugin and is never included in LivePull's downloads.

LivePull sites that have switched on *Share anonymous usage stats* send one small JSON message a week. See *Usage stats* in the [main README](../../README.md#usage-stats) for exactly what a site sends.

## What it does

- **Route:** `POST /wp-json/livepull-stats/v1/ping` (public: LivePull sites aren't logged in here).
- **Checks every field** against a fixed list, each with its own pattern: `site_id` (a version 4 UUID), `livepull`, `wp`, `php` (version numbers), `edition` (`github` or `wordpress-org`), `role` (`live`, `local`, `unknown`) and `pull`, `push`, `full_copy` (real booleans). Anything malformed rejects the message (400). Unknown extra fields are dropped and never stored.
- **Small:** bodies over 2 KB are rejected (413).
- **Rate limited:** one accepted message per site ID every 6 hours (429 after that), and at most 500 new IDs an hour in total.
- **Stores one row per site ID** in `{prefix}livepull_stats`: `uuid`, `livepull`, `edition`, `wp`, `php`, `role`, `pull`, `push`, `full_copy`, `first_seen`, `last_seen` (UTC). It never reads or stores IP addresses or user agents, and has no column for a site address or email.
- **Tools → LivePull Stats** (administrators only): active sites (seen in the last 14 days), total ever, new in the last 7 days, active sites by LivePull version, WordPress version (major.minor), PHP version (major.minor), role, edition and features, and new sites per week for the last 12 weeks. A small box on the Dashboard shows the headline numbers.
- **Uninstall** (deleting the plugin) drops the table and its settings.

Your web server's own access log still holds the IP addresses of requests, as for any page. This plugin doesn't copy them anywhere; keep your server's log retention short if that matters to you.

## Install

1. Download `livepull-stats-receiver.zip`, then *Plugins → Add New → Upload Plugin* on the receiving site, and activate it.
2. Check it answers: `curl -i -X POST https://your-site/wp-json/livepull-stats/v1/ping -d '{}'` should return `400` with `"Expected a JSON object."`. (A `401`/`403`/`404` means a security plugin, firewall or "disable REST API" setting is blocking the route; allow `/wp-json/livepull-stats/` for unauthenticated requests.)
3. Exclude `/wp-json/livepull-stats/` from page caching (host cache, cache plugin, Cloudflare rules) so POSTs reach WordPress.

Install it **before** the first LivePull release that includes the usage stats setting, so the first messages aren't lost.

## Build the zip

```
tools/livepull-stats-receiver/build.sh [output.zip]
```

## Tests

On a throwaway WordPress site with the plugin active (the test empties the stats table):

```
wp eval-file tools/livepull-stats-receiver/tests/receiver-test.php
```
