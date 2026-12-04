#!/bin/bash
#
# THE ADMIN'S BANDS ALL SHARE ONE LEFT EDGE.
#
# Two alignment faults have been reported on /admin, both in the section nav,
# and neither was visible to any mechanical check:
#
#   1. `padding: 0` (the <ul> reset) cancelled the GUTTERS that .ad-container
#      applies to the same element, so the nav ran into the window edge.
#   2. `margin: 0` (the other half of the <ul> reset) cancelled
#      `margin: 0 auto`, so the nav stopped being CENTRED IN THE MEASURE. That
#      one is invisible on a window narrower than the measure and obvious on a
#      wide one, which is why it survived the first fix.
#
# Both have the same shape: a later rule on an element that also carries
# `.ad-container` undoes part of what .ad-container did. This checks for that
# shape, in the stylesheet, without a browser.
#
# It is deliberately crude. It cannot see a layout; it can see that the
# masthead, the nav, the content and the footer are all in the same container,
# and that nothing cancels that container's centring or its gutters. That is
# enough to have caught both reported faults.
#
# Usage:  local/bin/admin-band-align.sh

set -u

cd "$(dirname "$0")/../.." || exit 1

CSS="src/Admin/Css/_admin.scss"
TEMPLATES="templates/admin"

fails=0
note() { echo "  $*"; }

echo "== Every band is in the same container =================================="

# The elements that must be in the measure. Each is a band across the page: the
# masthead's contents, the section nav's list, the main region, the footer.
for want in 'ad-masthead__inner' 'ad-sections__list' 'ad-main' 'ad-footer'; do
    if grep -rq "class=\"ad-container $want\"" "$TEMPLATES"; then
        echo "OK    .$want is in .ad-container"
    else
        echo "FAIL  .$want is NOT in .ad-container, so it will not line up with the others"
        note "Expected class=\"ad-container $want\" somewhere in $TEMPLATES."
        fails=$((fails + 1))
    fi
done

echo
echo "== .ad-container still centres and still has gutters ==================="

# What .ad-container itself claims.
if awk '/^\.ad-container \{/{f=1} f&&/margin: 0 auto/{found=1} f&&/^\}/{f=0} END{exit !found}' "$CSS"; then
    echo "OK    .ad-container centres itself (margin: 0 auto)"
else
    echo "FAIL  .ad-container no longer centres itself"
    fails=$((fails + 1))
fi

if awk '/^\.ad-container \{/{f=1} f&&/theme-gutters/{found=1} f&&/^\}/{f=0} END{exit !found}' "$CSS"; then
    echo "OK    .ad-container has the stepped gutters"
else
    echo "FAIL  .ad-container no longer includes theme-gutters"
    fails=$((fails + 1))
fi

echo
echo "== Nothing cancels either ==============================================="

# For each co-class, look at its own rule block. If it sets `margin` or
# `padding` at all, it must put the centring or the gutters back - because its
# rule comes after .ad-container in the same stylesheet and therefore wins.
for cls in 'ad-masthead__inner' 'ad-sections__list' 'ad-main' 'ad-footer'; do
    block=$(awk -v sel="^\\\\.$cls \\\\{" '$0 ~ sel {f=1} f {print} f && /^\}/ {exit}' "$CSS")

    if [ -z "$block" ]; then
        echo "OK    .$cls has no rule of its own, so it inherits the container as-is"
        continue
    fi

    bad=0

    # A bare `margin: 0` or a left/right margin that is not `auto` stops it
    # being centred in the measure. This is fault 2.
    if echo "$block" | grep -Eq '^\s*margin(-left|-right)?:\s*[^;]*;' \
        && ! echo "$block" | grep -Eq '^\s*margin:[^;]*auto'; then
        echo "FAIL  .$cls sets a margin that is not auto, so it is no longer centred in the measure"
        echo "$block" | grep -E '^\s*margin' | sed 's/^/        /'
        note "Use 'margin: 0 auto' - a fixed padding reproduces the alignment at one"
        note "window width and breaks it at every other."
        bad=1
    fi

    # A `padding: 0` or a left/right padding override removes the gutters
    # unless the mixin is re-included. This is fault 1.
    if echo "$block" | grep -Eq '^\s*padding(-left|-right)?:\s*0' \
        && ! echo "$block" | grep -q 'theme-gutters'; then
        echo "FAIL  .$cls zeroes its padding without re-including theme-gutters, so it loses the gutter"
        bad=1
    fi

    if [ "$bad" -eq 0 ]; then
        echo "OK    .$cls does not cancel the container"
    else
        fails=$((fails + 1))
    fi
done

echo
if [ "$fails" -gt 0 ]; then
    echo "$fails problem(s). The admin's bands will not share a left edge."
    exit 1
fi

echo "The masthead, the section nav, the content and the footer are all in the same"
echo "container, and nothing cancels its centring or its gutters. The coloured bands"
echo "stay full-bleed; their contents line up at every window width."
