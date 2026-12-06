#!/bin/bash
#
# RUN THE JOURNEYS IN A REAL BROWSER.
#
# The checks beside this one stop at the served markup. These drive headless
# Chrome, so they can answer the questions that markup cannot: did React mount,
# did the click do anything, does the player have audio in it, and what does
# any of it look like. See docs/browser-testing.md and local/browser/.
#
#   local/bin/browser.sh            every journey, in order
#   local/bin/browser.sh podcast    just that one
#   local/bin/browser.sh tour admin
#
#   tour      the public site, with screenshots at desktop and phone width
#   article   author a page that starts with nothing on it
#   admin     crawl every Admin screen, then make, change and delete a brand
#   podcast   publish an episode and follow it to the feed
#   wysiwyg   a day's work in the editor: rows, blocks, order, columns,
#             publishing, a programme's title and description in place, a
#             featured item, a collection's contents
#   flows     how many STEPS each flow costs, against a written budget
#
# Each journey leaves the catalogue as it found it. Screenshots go to
# local/browser/screenshots, which is gitignored and emptied at the start of
# each journey - so run one at a time if you want to keep its pictures.
#
# Environment: BASE (http://localhost:8000), USER_NAME, PASS, and for the
# crawl, LIMIT and PER_SHAPE.
#
set -u

cd "$(dirname "$0")/.."/.. || exit 1

if [ ! -d node_modules/puppeteer ]; then
    echo "puppeteer is not installed. Run: yarn install" >&2
    exit 1
fi

JOURNEYS=("$@")
if [ ${#JOURNEYS[@]} -eq 0 ]; then
    JOURNEYS=(tour article admin podcast wysiwyg flows)
fi

failed=0
for journey in "${JOURNEYS[@]}"; do
    file="local/browser/$journey.mjs"
    if [ ! -f "$file" ]; then
        echo "No such journey: $journey" >&2
        exit 1
    fi

    echo "=============================================================="
    echo "  $journey"
    echo "=============================================================="
    node "$file" || failed=$((failed + 1))
    echo
done

if [ "$failed" -gt 0 ]; then
    echo "$failed journey/journeys did not pass."
    exit 1
fi

echo "Every journey passed."
