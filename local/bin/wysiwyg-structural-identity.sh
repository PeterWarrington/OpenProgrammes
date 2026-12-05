#!/bin/bash
#
# THE PROOF THAT THE EDITING SURFACE AND THE PUBLISHED PAGE ARE ONE SURFACE.
#
# The reported bug was: "the wysiwyg preview doesn't work correctly but
# previewing does show it correctly". The cause was that there were TWO
# renderers - the real Twig templates, and an editor pane that drew its own
# idea of what a block looks like - and two renderers always diverge.
#
# There is now one. `/admin/edit/<path>` re-runs the real public route through
# a sub-request with an editing flag set (App\Admin\Wysiwyg\PageRenderer), so
# the editing page is produced by the same controller and the same templates
# as the published page. The only intended differences are:
#
#   1. `data-edit-*` attributes, written by the `edit_field()` and
#      `edit_region()` Twig functions, which return '' with the flag off;
#   2. one block of HTML between <!--ADMIN-EDIT-SHELL--> and its closing
#      mark, inserted immediately before </body>.
#
# This script removes both and diffs what is left against the published page.
#
# ---------------------------------------------------------------------------
# THE CONTROL, which is what makes the result mean anything
# ---------------------------------------------------------------------------
#
# Two normalisations are also applied, and neither can be taken on trust:
#
#   NONCES   four templates put a random value in an element id -
#            `clips-p1984144040-items` (the clip stream), `faq-1293959627-0`
#            (the FAQ block), `ds-amen-ProgrammePresenter-1240331262` (every
#            DsAmen presenter) and `synopsis-6b10997eeb56f` (the show
#            more/show less toggle) - so two renders of the SAME public page
#            already differ. Those four patterns, and only those four, are
#            replaced with a fixed marker. Naming them rather than blanking
#            every long number keeps the check able to see a real difference
#            in any other number on the page.
#
#            THE CONTROL HAS NOW CAUGHT TWO OF THE FOUR. It found the third
#            when the first version of this script named only two, and it
#            found `synopsis-` when the example catalogue changed: the
#            synopsis toggle only renders for a programme whose short and long
#            synopses differ enough to need it (`needsShorterSynopsis()`), and
#            the flagship brand in the new catalogue is the first one in this
#            repository's history that does. Until it was added, the brand
#            page - the single most important surface in this wave - could not
#            be checked AT ALL, and the script said so rather than reporting a
#            pass it had not earned. That is the control paying for itself a
#            second time.
#
#            The source is `uniqid('synopsis-', false)` in
#            App\DsShared\Utilities\Synopsis\SynopsisPresenter, which is
#            13 hex characters, not a decimal run - which is why it needed a
#            pattern of its own rather than matching one of the other three.
#   ADDRESS  the canonical link and the og:url echo the request URI, which for
#            the editing render begins /admin/edit. That is the ADDRESS of the
#            render, not its content. The prefix is removed.
#
# So before comparing anything, the script fetches the PUBLIC page TWICE and
# requires the two to be identical under the same normalisation. That control
# is what proves the normalisation removes only what varies between renders of
# one page and is not quietly hiding a real difference. If the control fails,
# the script stops and says so rather than reporting a pass it has not earned.
#
# ---------------------------------------------------------------------------
# THE SURFACE LIST
# ---------------------------------------------------------------------------
#
# With no arguments this runs over EVERY surface the fork claims, which is the
# list below. It used to live only in local/README.md, which meant "18/18"
# depended on somebody pasting the right eighteen paths - and a surface added
# without being pasted in was a surface nobody checked. The list is a property
# of the application, so it lives with the check.
#
# Adding a surface is: mark the regions in the template, add the route to
# App\Admin\Wysiwyg\SurfaceRegistry, add the path here.
#
# Usage:  local/bin/wysiwyg-structural-identity.sh                 all of them
#         local/bin/wysiwyg-structural-identity.sh <path> [<path>] just these
#         BASE=http://localhost:8000 AUTH=admin:admin-wave-secret-1
#
# A bash script and not a snippet to paste, because `VAR="-u x"; curl $VAR`
# does not word-split in zsh - which is how an earlier wave spent an afternoon
# looking at silent 401s.

set -u

BASE="${BASE:-http://localhost:8000}"
AUTH="${AUTH:-admin:admin-wave-secret-1}"

# Every surface, in the order a person would meet them: the front page, the
# catalogue, the schedule, the editorial pages.
# EVERY SURFACE NEEDS `app:seed:catalogue --demo`. The default seed is three
# channels and no programmes, by design - a user installing this application
# has no use for somebody else's example catalogue - so the pages below do not
# exist without the flag.
ALL_SURFACES=(
    /programmes
    /programmes/b006q2x0                 # the demo programme, a brand
    /programmes/b0000sr1                 # its series - its own page, not the
                                         # upstream "It Lives!" placeholder
    /programmes/p3000010                 # an episode
    /programmes/p0170bpd                 # a clip
    /programmes/b006q2x0/episodes/guide
    /programmes/b006q2x0/clips
    /programmes/b006q2x0/galleries
    /programmes/p019kj0y                 # the gallery
    /programmes/p03f6313                 # the collection - its own page, and
                                         # the thing every "Featured in..."
                                         # box on the site links to
    /programmes/p02wzb51                 # the season, which is the same
                                         # template as the collection
    /programmes/b006qpgr/episodes/downloads   # the podcastable radio brand
    /programmes/b006q2x0/articles
    /programmes/b006q2x0/profiles
    /schedules/p0000001                  # the TV channel
    /schedules/p0000001/2026/w01
    /programmes/articles/2ZtF9CM50RKWNR2YfzMwcYM/an-example-feature
    /programmes/profiles/CypfNhPFNXPDYcP7vtT14J/example-profiles
    /programmes/profiles/XSm678B2PT5g2mt2p3Y22j/profile-one
    /programmes/profiles/1nMdnchcZ0X5Zgck4rkHVD6/profile-two
)

if [ "$#" -eq 0 ]; then
    echo "No paths given, so checking all ${#ALL_SURFACES[@]} surfaces."
    echo
    set -- "${ALL_SURFACES[@]}"
fi

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

# $1 = file in, $2 = file out
normalise() {
    sed -e '/<!--ADMIN-EDIT-SHELL-->/,/<!--\/ADMIN-EDIT-SHELL-->/d' "$1" \
        | perl -pe 's/\s+data-edit-[a-z-]+="[^"]*"//g' \
        | perl -pe 's{/admin/edit/}{/}g' \
        | perl -pe 's/(clips-p)\d+/${1}NONCE/g' \
        | perl -pe 's/(faq-)\d+/${1}NONCE/g' \
        | perl -pe 's/(ds-amen-[A-Za-z]+-)\d+/${1}NONCE/g' \
        | perl -pe 's/(synopsis-)[0-9a-f]{9,16}/${1}NONCE/g' \
        | sed -e '/^[[:space:]]*$/d' > "$2"
}

fails=0

for p in "$@"; do
    # ---- the control: the public page against itself -------------------
    c1="$WORK/c1.html"; c2="$WORK/c2.html"
    code1=$(curl -s -o "$c1" -w '%{http_code}' "$BASE$p")
    code2=$(curl -s -o "$c2" -w '%{http_code}' "$BASE$p")

    if [ "$code1" != "200" ] || [ "$code2" != "200" ]; then
        echo "FAIL  $p  the public page answered $code1/$code2, so there is nothing to compare"
        fails=$((fails + 1))
        continue
    fi

    normalise "$c1" "$WORK/c1.n"
    normalise "$c2" "$WORK/c2.n"

    if ! diff -q "$WORK/c1.n" "$WORK/c2.n" > /dev/null; then
        echo "FAIL  $p  CONTROL FAILED: two renders of the public page differ even after"
        echo "         normalising. The normalisation is wrong, so no result from this path"
        echo "         can be believed. Difference:"
        diff -u "$WORK/c1.n" "$WORK/c2.n" | head -30
        fails=$((fails + 1))
        continue
    fi

    # ---- the comparison -----------------------------------------------
    edit="$WORK/edit.html"
    editcode=$(curl -s -u "$AUTH" -o "$edit" -w '%{http_code}' "$BASE/admin/edit$p")

    if [ "$editcode" != "200" ]; then
        echo "FAIL  $p  the editing page answered $editcode"
        fails=$((fails + 1))
        continue
    fi

    attrs=$(grep -o 'data-edit-' "$edit" | wc -l | tr -d ' ')
    shell=$(grep -c 'ADMIN-EDIT-SHELL' "$edit" | tr -d ' ')
    normalise "$edit" "$WORK/edit.n"

    if diff -q "$WORK/c1.n" "$WORK/edit.n" > /dev/null; then
        echo "OK    $p"
        echo "      control passed; removed $attrs editing attributes and $shell shell marks;"
        echo "      the remaining structure is identical to the published page."
    else
        echo "FAIL  $p  the structures differ:"
        diff -u "$WORK/c1.n" "$WORK/edit.n" | head -40
        fails=$((fails + 1))
    fi
done

if [ "$fails" -gt 0 ]; then
    echo
    echo "$fails surface(s) differ. Either the control failed, or something editing-only has"
    echo "been rendered from a public template outside a data-edit-* attribute. The second is"
    echo "the thing this check exists to catch: it is how an editing surface starts to drift"
    echo "from the page it claims to be."
    exit 1
fi

echo
echo "Every surface checked is identical to its published page once the editing attributes"
echo "and the editing shell are removed, and the control shows the normalisation removes"
echo "only what already varies between two renders of the same page. There is no second"
echo "renderer."
