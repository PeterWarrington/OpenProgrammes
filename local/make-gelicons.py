#!/usr/bin/env python3
"""Generate assets/gelicons/<set>/<icon>.svg from the BBC GEL legacy iconography
embed pages, in the same <symbol> form that script/update-gelicons.php produces
from the (private) bbc/gel-iconography-assets composer package.

Icons are licensed for free use/modification per
https://www.bbc.co.uk/gel/features/iconography-legacy (Licensing section).
"""
import os, re, sys, urllib.request

PROJECT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
OUT = os.path.join(PROJECT, 'assets', 'gelicons')
BASE = 'https://static.files.bbci.co.uk/gel/embed/iconography-legacy/{}.html'
GEL_SETS = ['core', 'platforms', 'audio-visual', 'content-types',
            'controls-devices', 'social', 'food', 'sport', 'travel',
            'weather', 'children']
# Set names the application asks for that are not GEL legacy set names.
ALIAS_SETS = ['basics', 'media']

FIGURE = re.compile(r'data-icon-name="([^"]+)"(.*?)</figure', re.S)
SVG = re.compile(r'<svg([^>]*)>(.*?)</svg\s*>', re.S)
DIM = re.compile(r'\s(?:width|height)="[0-9.]+"', re.I)
SAFE = re.compile(r'[^A-Za-z0-9_-]')

def fetch(url):
    req = urllib.request.Request(url, headers={'User-Agent': 'Mozilla/5.0'})
    with urllib.request.urlopen(req, timeout=60) as r:
        return r.read().decode('utf-8', 'replace')

def parse(html):
    icons = {}
    for name, body in FIGURE.findall(html):
        m = SVG.search(body)
        if not m:
            continue
        attrs = DIM.sub('', m.group(1)).rstrip()
        icons[SAFE.sub('', re.sub(r'^gel-icon-', '', name, flags=re.I))] = (attrs, m.group(2).strip())
    return icons

def write(set_name, icons):
    d = os.path.join(OUT, set_name)
    os.makedirs(d, exist_ok=True)
    for name, (attrs, inner) in icons.items():
        symbol = '<symbol id="gelicon--%s--%s"%s>%s</symbol>' % (set_name, name, attrs, inner)
        with open(os.path.join(d, name + '.svg'), 'w', encoding='utf-8') as fh:
            fh.write(symbol)
    return len(icons)

def main():
    os.makedirs(OUT, exist_ok=True)
    per_set, pool = {}, {}
    for s in GEL_SETS:
        icons = parse(fetch(BASE.format(s)))
        if not icons:
            print('  !! %-18s no icons parsed' % s, file=sys.stderr)
            return 1
        per_set[s] = icons
        for k, v in icons.items():
            pool.setdefault(k, v)
        print('  fetched %-18s %3d icons' % (s, len(icons)))

    total = 0
    # Real GEL sets, plus the app's own set names. Every set directory gets the
    # full icon pool, because the app requests icons under set names that do not
    # match the GEL set the icon actually belongs to (e.g. basics/external-link).
    for s in GEL_SETS + ALIAS_SETS:
        total += write(s, dict(pool, **per_set.get(s, {})))
    print('\n%d unique icons -> %d files across %d sets' % (len(pool), total, len(GEL_SETS) + len(ALIAS_SETS)))
    return 0

if __name__ == '__main__':
    sys.exit(main())
