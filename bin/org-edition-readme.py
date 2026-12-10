#!/usr/bin/env python3
"""Rewrite edition-specific readme.txt passages for the WordPress.org zip."""
import pathlib, sys
p = pathlib.Path(sys.argv[1])
s = p.read_text()
old = (
    "= Are scripts and embed codes pulled? =\n\n"
    "Only when the person running the pull is allowed to add them anyway. LivePull follows WordPress's own rule (the unfiltered_html permission): an administrator's pull brings content across exactly as live has it, just as if they had pasted it in themselves. For anyone else, everything that comes across (content, titles, custom fields, page-builder data and settings) goes through WordPress's HTML filter, so scripts and similar code are removed, and the pull report lists which items were affected. LivePull never asks you to enter code: it only copies content between two copies of your own site."
)
new = (
    "= Are scripts and embed codes pulled? =\n\n"
    "No. Everything that comes across (content, titles, custom fields, page-builder data and settings), including pushes, goes through WordPress's HTML filter, so scripts and similar code are removed, and the pull report lists which items were affected. LivePull never asks you to enter code: it only copies content between two copies of your own site."
)
if old not in s:
    raise SystemExit('readme FAQ block not found in ' + str(p))
p.write_text(s.replace(old, new, 1))

old2 = "* New: Plugins tab. See which plugins differ from live and install live's exact versions (free plugins from WordPress.org, others from live after one click to approve there). The version here is backed up first."
new2 = "* New: Plugins tab. See which plugins differ from live and install live's exact versions of WordPress.org plugins (others are listed to update by hand). The version here is backed up first."
s = p.read_text()
if old2 not in s:
    raise SystemExit('readme Plugins changelog line not found in ' + str(p))
p.write_text(s.replace(old2, new2, 1))
