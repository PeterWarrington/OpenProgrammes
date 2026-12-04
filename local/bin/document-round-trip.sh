#!/bin/bash
#
# THE LOSSLESS ROUND TRIP, over the real HTTP API, through the real document
# model.
#
# The contract Correction 1 was asked to prove:
#
#     editor document -> admin_document_row_group + admin_document_block rows,
#     and back, lossless
#
# so this does the whole loop with nothing stubbed:
#
#   1. GET  /admin/api/pages/{id}
#   2. put that answer through documentFromApi() -> ProseMirror document ->
#      documentToApi(), in node, using THE SAME MODULES the browser bundle is
#      built from (assets/js-admin/editor/*)
#   3. POST the result to /admin/api/pages/{id}/save
#   4. GET  /admin/api/pages/{id} again
#   5. require that (4) equals (1)
#
# Step 2 is the part that matters. It is not a copy of the JSON: the payload is
# turned into a ProseMirror document whose node types are the block types -
# rows with two columns, prose as editable text, the rest as atoms - and then
# serialised back out. Anything the model cannot represent is lost there and
# shows up as a difference at step 5.
#
# `html` is excluded from the comparison and the script says so: it is the
# block's rendered markup, which the server builds fresh each time and which
# contains per-render random element ids (see
# local/bin/wysiwyg-structural-identity.sh). Every stored field - id, key,
# row, slot, position, type and every member of the payload - IS compared.
#
# WHICH DOCUMENTS IT CHECKS: with no arguments, EVERY ONE IT CAN FIND, by
# asking the API for ids 1..N and keeping the ones that answer 200. It used to
# be the literal list `1 2 3 4` while `--demo` seeded FIVE - one article and
# four profiles - so the fifth was never round-tripped, and the one document
# whose shape nothing else covers is always the one left off a hand-written
# list. Discovering them means the check follows the seed instead of having to
# be remembered when the seed changes.
#
# Usage:  local/bin/document-round-trip.sh [<document id> ...]
#         BASE=http://localhost:8000 USER=admin PASS=admin-wave-secret-1
#         SCAN=40 to look further than the first 20 ids

set -u

BASE="${BASE:-http://localhost:8000}"
USERNAME="${USER_NAME:-admin}"
PASSWORD="${PASS:-admin-wave-secret-1}"
SCAN="${SCAN:-20}"

IDS=("$@")

WORK="$(mktemp -d)"
JAR="$WORK/cookies"
trap 'rm -rf "$WORK"' EXIT

# A FORM sign-in, not Basic auth: the CSRF token belongs to a session, and
# Basic auth makes a new session per request, so a token read in one request
# is not valid in the next.
LOGIN_TOKEN=$(curl -s -c "$JAR" "$BASE/admin/login" \
    | grep -o 'name="_token" value="[a-f0-9]*"' | head -1 | cut -d'"' -f4)
curl -s -b "$JAR" -c "$JAR" -o /dev/null -X POST \
    --data-urlencode "_form=admin_login" \
    --data-urlencode "_token=$LOGIN_TOKEN" \
    --data-urlencode "username=$USERNAME" \
    --data-urlencode "password=$PASSWORD" \
    "$BASE/admin/login"

CSRF=$(curl -s -b "$JAR" -c "$JAR" "$BASE/admin/api/palette" -o /dev/null -w '%{http_code}')
if [ "$CSRF" != "200" ]; then
    echo "Could not sign in (the API answered $CSRF). Check the credentials." >&2
    exit 1
fi

# Nothing named on the command line: find the documents rather than assume
# them. A gap in the ids is stepped over rather than ending the scan, because
# a document that has been deleted leaves one.
if [ ${#IDS[@]} -eq 0 ]; then
    for id in $(seq 1 "$SCAN"); do
        code=$(curl -s -b "$JAR" -c "$JAR" -o /dev/null -w '%{http_code}' \
            "$BASE/admin/api/pages/$id")
        if [ "$code" = "200" ]; then
            IDS+=("$id")
        fi
    done

    if [ ${#IDS[@]} -eq 0 ]; then
        echo "There are no pages in this installation, so there is nothing to round-trip."
        echo "Seed them with: bin/console app:seed:catalogue --demo --force"
        exit 0
    fi

    echo "Found ${#IDS[@]} document(s): ${IDS[*]}"
fi

fails=0

for id in "${IDS[@]}"; do
    before="$WORK/before-$id.json"
    payload="$WORK/payload-$id.json"
    after="$WORK/after-$id.json"

    curl -s -b "$JAR" -c "$JAR" "$BASE/admin/api/pages/$id" -o "$before"

    if ! node "$(dirname "$0")/round-trip.mjs" "$before" "$payload"; then
        echo "FAIL  document $id: the document model could not be built from the API answer"
        fails=$((fails + 1))
        continue
    fi

    # The CSRF token is read from the editing shell of a page in the same
    # session.
    token=$(curl -s -b "$JAR" -c "$JAR" "$BASE/admin/pages/$id/editor" -L \
        | grep -o '"csrfToken":"[a-f0-9]*"' | head -1 | cut -d'"' -f4)

    code=$(curl -s -b "$JAR" -c "$JAR" -o "$WORK/save-$id.json" -w '%{http_code}' \
        -X POST -H 'Content-Type: application/json' -H "X-CSRF-Token: $token" \
        --data-binary "@$payload" "$BASE/admin/api/pages/$id/save")

    if [ "$code" != "200" ]; then
        echo "FAIL  document $id: the save answered $code"
        head -c 300 "$WORK/save-$id.json"
        echo
        fails=$((fails + 1))
        continue
    fi

    curl -s -b "$JAR" -c "$JAR" "$BASE/admin/api/pages/$id" -o "$after"

    if node "$(dirname "$0")/round-trip.mjs" --compare "$before" "$after"; then
        echo "OK    document $id"
    else
        fails=$((fails + 1))
    fi
done

if [ "$fails" -gt 0 ]; then
    echo
    echo "$fails document(s) did not survive the round trip. Something the document model"
    echo "cannot represent has been lost through it, which on a real save is somebody's work"
    echo "disappearing silently."
    exit 1
fi

echo
echo "Every document survived: API answer -> ProseMirror document (block types as node"
echo "types, two-column rows and all) -> save -> API answer, with every stored field equal."
