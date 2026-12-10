#!/usr/bin/env python3
"""List the post fields (post meta) that WordPress.org plugins write, to spot background
bookkeeping (scanners, caches, counters, image optimisers) that LivePull should ignore.

Usage: bin/scan-plugin-meta.py [extra-slug ...]
  Downloads the 200 most popular plugins plus any slugs given into /tmp/pscan, then writes
  /tmp/pscan/meta.json (plugin -> field -> where it's written) and prints the fields whose name
  or file suggests background work. Review that list by hand: most fields are real content (SEO
  titles, builder data) and must keep syncing. Add confirmed background fields to
  LivePull_Config::is_ignored_meta() and to the AC test in tests/push.php.
"""
import collections, json, os, re, subprocess, sys, urllib.request

WORK = '/tmp/pscan'
API = 'https://api.wordpress.org/plugins/info/1.2/?action=query_plugins&request%5Bbrowse%5D=popular&request%5Bper_page%5D=100&request%5Bpage%5D={}'

def slugs():
    out = []
    for page in (1, 2):
        with urllib.request.urlopen(API.format(page)) as r:
            out += [p['slug'] for p in json.load(r)['plugins']]
    return sorted(set(out + sys.argv[1:]))

def fetch(slug):
    zip_path = f'{WORK}/zips/{slug}.zip'
    if not os.path.exists(zip_path):
        subprocess.run(['curl', '-sSfL', '-o', zip_path, f'https://downloads.wordpress.org/plugin/{slug}.latest-stable.zip'], check=False)
    if os.path.exists(zip_path):
        subprocess.run(['unzip', '-qo', zip_path, '*.php', '-d', f'{WORK}/src/{slug}'], check=False)

LITERAL = re.compile(r"""(?:update_post_meta|add_post_meta)\s*\(\s*[^,]+,\s*['"]([^'"]+)['"]""")
CALL = re.compile(r"""(?:update_post_meta|add_post_meta)\s*\(\s*[^,]+,\s*([^,)]+)""")
CONST = re.compile(r"""(?:const\s+([A-Z_][A-Z0-9_]*)\s*=|define\(\s*['"]([A-Z_][A-Z0-9_]*)['"]\s*,)\s*['"]([^'"]+)['"]""")
HINT = re.compile(r'(cache|css|scann|process|count|views|score|index|optimi|stat|last_|hash|lock|queue|cron|crawl|check|webp|avif|smush|compress|purge|compiled|generated|synced)', re.I)
BACKGROUND_FILE = re.compile(r'(cron|background|queue|async|schedul|scan|cache|optimi|stats|index|crawler|batch|worker)', re.I)

def scan(slug):
    found, consts, calls = collections.defaultdict(list), {}, []
    for root, _, files in os.walk(f'{WORK}/src/{slug}'):
        for name in files:
            if not name.endswith('.php'):
                continue
            path = os.path.join(root, name)
            text = open(path, errors='ignore').read()
            rel = path.split('/src/', 1)[1]
            for m in LITERAL.finditer(text):
                found[m.group(1)].append(f'{rel}:{text.count(chr(10), 0, m.start()) + 1}')
            for m in CONST.finditer(text):
                consts[m.group(1) or m.group(2)] = m.group(3)
            calls += [(m.group(1).strip(), rel) for m in CALL.finditer(text)]
    for expr, rel in calls:
        m = re.match(r"""(?:[\\\w]+::)?([A-Z_][A-Z0-9_]*)\s*(?:\.\s*['"]([^'"]*)['"])?""", expr)
        if m and m.group(1) in consts:
            found[consts[m.group(1)] + (m.group(2) or '')].append(rel)
    return found

def main():
    os.makedirs(f'{WORK}/zips', exist_ok=True)
    result = {}
    for slug in slugs():
        fetch(slug)
        found = scan(slug)
        if found:
            result[slug] = found
    json.dump(result, open(f'{WORK}/meta.json', 'w'), indent=1)
    for slug in sorted(result):
        likely = [k for k, where in result[slug].items() if '$' not in k and (HINT.search(k) or any(BACKGROUND_FILE.search(w) for w in where))]
        if likely:
            print(f'{slug}: ' + ', '.join(sorted(likely)))

if __name__ == '__main__':
    main()
