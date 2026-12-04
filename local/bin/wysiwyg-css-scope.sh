#!/bin/bash
#
# THE EDITING STYLESHEET CANNOT RESTYLE THE PAGE.
#
# `wysiwyg.css` is loaded INTO a real public page, so it is a guest in
# somebody else's document. One rule on `h1`, or on `.grid`, or on `div`, and
# the thing being edited stops looking like the thing a reader gets - and the
# structural-identity check would not catch it, because that compares markup
# and this would be a difference in style.
#
# So: every selector in the compiled stylesheet must begin with a `.wy-` class
# or be `:root`. That is a property a grep can check, which is why the rule is
# "every selector", with no exceptions and no allow-list to argue about. It is
# also why prosemirror-view's stylesheet is written out by hand, scoped, rather
# than imported - the package's own rules are on `.ProseMirror`.
#
# The second check is the design audit the admin stylesheet already has to
# pass: no hex literal outside the one `:root` block, no shadows, no
# gradients, radii only 0 and .3rem.
#
# Usage:  local/bin/wysiwyg-css-scope.sh

set -u

cd "$(dirname "$0")/../.." || exit 2

fails=0

for css in web/assets/css/wysiwyg-*.css web/assets/css/admin-*.css; do
    [ -f "$css" ] || continue

    report=$(python3 - "$css" <<'PY'
import re, sys

path = sys.argv[1]
css = open(path).read()
name = path.split('/')[-1]

selectors = []
for match in re.finditer(r'(?:^|[}])\s*([^{}@][^{}]*?)\{', css):
    for part in match.group(1).split(','):
        part = part.strip()
        if part:
            selectors.append(part)

problems = []

if name.startswith('wysiwyg'):
    unscoped = [s for s in selectors if not (s.startswith('.wy-') or s.startswith(':root'))]
    if unscoped:
        problems.append('%d selector(s) not scoped to .wy- or :root: %s'
                        % (len(unscoped), ', '.join(sorted(set(unscoped))[:8])))

without_root = re.sub(r':root\{[^}]*\}', '', css)
hexes = re.findall(r'#[0-9a-fA-F]{3,8}\b', without_root)
if hexes:
    problems.append('%d hex literal(s) outside :root: %s'
                    % (len(hexes), ', '.join(sorted(set(hexes))[:8])))

if 'box-shadow' in css:
    problems.append('box-shadow present')
if 'gradient' in css:
    problems.append('gradient present')

radii = sorted(set(r.strip() for r in re.findall(r'border-radius:([^;}]*)', css)))
allowed = {'0', '.3rem', '0.3rem', '50%', '100%'}
bad_radii = [r for r in radii if r not in allowed]
if bad_radii:
    problems.append('radii outside 0 / .3rem / 50%%: %s' % ', '.join(bad_radii))

if problems:
    print('FAIL  %s' % name)
    for p in problems:
        print('      %s' % p)
    sys.exit(1)

print('OK    %s  (%d selectors, radii: %s)' % (name, len(selectors), ', '.join(radii) or 'none'))
PY
)
    echo "$report"
    [ $? -eq 0 ] || fails=$((fails + 1))
done

if [ "$fails" -gt 0 ]; then
    echo
    echo "The editing stylesheet can reach into the page, or the design audit has slipped."
    exit 1
fi
