#!/usr/bin/env python3
"""Rewrite support and connections passages in the WordPress.org zip's readme.txt."""
import pathlib, sys
p = pathlib.Path(sys.argv[1])
s = p.read_text()
replacements = [
    (
        "= Something went wrong. How do I report it? =\n\n"
        "Go to LivePull → Settings and click **Report a problem**. It gathers the details that help (your set-up and recent pulls, never passwords or keys) and opens a GitHub issue with them filled in.",
        "= Something went wrong. How do I report it? =\n\n"
        "Please use the Support tab on LivePull's page at WordPress.org. Do not include passwords, keys or grant codes. The in-plugin **Report a problem** button is for the GitHub download; in this WordPress.org edition, the support forum is the right place.",
    ),
    (
        "= Connections =\n\n"
        "LivePull talks only to the live site you connect it to, (in the GitHub download) to GitHub to check for plugin updates, and, when you use the Plugins tab, to WordPress.org to download plugins at live's versions. The only other thing it can send is the optional anonymous usage stats described above, which are off unless an administrator switches them on. Email is only WordPress's own wp_mail() notices to the site administrator.",
        "= Connections =\n\n"
        "LivePull talks only to the live site you connect it to, and, when you use the Plugins tab, to WordPress.org to download plugins at live's versions. The only other thing it can send is the optional anonymous usage stats described above, which are off unless an administrator switches them on. Email is only WordPress's own wp_mail() notices to the site administrator.",
    ),
]
for old, new in replacements:
    if old not in s:
        raise SystemExit('block not found:\n' + old[:80])
    s = s.replace(old, new, 1)
p.write_text(s)
