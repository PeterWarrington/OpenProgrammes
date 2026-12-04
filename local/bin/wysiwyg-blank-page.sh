#!/bin/bash
#
# A PAGE WITH NOTHING ON IT CAN STILL BE EDITED.
#
# The editor mounts on the `data-edit-region="body"` element of the real page
# (App\Admin\Wysiwyg\PageRenderer, assets/js-admin/editor/Surface.jsx). If a
# template only writes that element when there is content inside it, then a
# page somebody has just created has no element, no editor, and both "Add a
# row" and "Add a block" are disabled - so the first thing anybody does on a
# fresh installation cannot be done. templates/articles/show.html.twig did
# exactly that, and because the seed now ships NO pages at all, every article
# anybody makes starts in that state. It was not an edge case; it was the only
# way in.
#
# So this is the check that would have caught it, and it is deliberately an
# END-TO-END one rather than a grep for an `{% if %}`: it makes a blank page
# of each kind through the real admin, opens its real editing surface, and
# requires the mount point to be there. Then it deletes them, so the catalogue
# is as it was.
#
#   article    rows and columns; its blocks live inside a column
#   profile    no rows at all; its blocks sit in the document with a slot
#
# Both shapes, because they are different templates and the empty case has to
# work in both.
#
# The model's half of the same fault - "where does an insert go when there is
# nothing to insert after" - is asserted in tests/js/document-model.test.js,
# under THE EMPTY DOCUMENT. This half cannot be asserted there: it is a
# template rendering an element or not.
#
# Usage:  local/bin/wysiwyg-blank-page.sh
#         BASE=http://localhost:8000 USER_NAME=admin PASS=admin-wave-secret-1

set -u

BASE="${BASE:-http://localhost:8000}"
USERNAME="${USER_NAME:-admin}"
PASSWORD="${PASS:-admin-wave-secret-1}"

WORK="$(mktemp -d)"
JAR="$WORK/cookies"
trap 'rm -rf "$WORK"' EXIT

# A FORM sign-in: the CSRF token belongs to a session, and Basic auth makes a
# new session per request.
LOGIN_TOKEN=$(curl -s -c "$JAR" "$BASE/admin/login" \
    | grep -o 'name="_token" value="[a-f0-9]*"' | head -1 | cut -d'"' -f4)
curl -s -b "$JAR" -c "$JAR" -o /dev/null -X POST \
    --data-urlencode "_form=admin_login" \
    --data-urlencode "_token=$LOGIN_TOKEN" \
    --data-urlencode "username=$USERNAME" \
    --data-urlencode "password=$PASSWORD" \
    "$BASE/admin/login"

if [ "$(curl -s -b "$JAR" -c "$JAR" "$BASE/admin/api/palette" -o /dev/null -w '%{http_code}')" != "200" ]; then
    echo "Could not sign in. Check the credentials." >&2
    exit 1
fi

fails=0
made=()

# $1 kind (article|profile), $2 title, $3... extra form fields
make_blank() {
    local kind="$1" title="$2"
    shift 2
    local page token form location id

    page=$(curl -s -b "$JAR" -c "$JAR" "$BASE/admin/pages/new?type=$kind")
    token=$(printf '%s' "$page" | grep -o 'name="_token" value="[a-f0-9]*"' | head -1 | cut -d'"' -f4)
    form=$(printf '%s' "$page" | grep -o 'name="_form" value="[a-z_]*"' | head -1 | cut -d'"' -f4)

    location=$(curl -s -b "$JAR" -c "$JAR" -o /dev/null -w '%{redirect_url}' \
        -X POST \
        --data-urlencode "_form=$form" \
        --data-urlencode "_token=$token" \
        --data-urlencode "title=$title" \
        "$@" \
        "$BASE/admin/pages/new?type=$kind")

    id=$(printf '%s' "$location" | grep -o '/admin/pages/[0-9]*$' | grep -o '[0-9]*$')
    printf '%s' "$id"
}

check_region() {
    local kind="$1" id="$2" surface count

    surface=$(curl -s -L -b "$JAR" -c "$JAR" "$BASE/admin/pages/$id/editor")
    count=$(printf '%s' "$surface" | grep -c 'data-edit-region="body"')

    if [ "$count" -lt 1 ]; then
        echo "FAIL  a blank $kind (page $id) renders no data-edit-region=\"body\":"
        echo "      the editor has nothing to mount on, so nothing can be added to it."
        return 1
    fi

    echo "OK    a blank $kind (page $id) has the editor's mount point"

    return 0
}

remove_page() {
    local id="$1" token
    token=$(curl -s -b "$JAR" -c "$JAR" "$BASE/admin/pages/$id" \
        | grep -o 'name="_token" value="[a-f0-9]*"' | head -1 | cut -d'"' -f4)
    curl -s -b "$JAR" -c "$JAR" -o /dev/null -X POST \
        --data-urlencode "_token=$token" "$BASE/admin/pages/$id/delete"
}

article_id=$(make_blank article 'Blank page check (article)')
if [ -z "$article_id" ]; then
    echo "FAIL  could not create a blank article through /admin/pages/new"
    fails=$((fails + 1))
else
    made+=("$article_id")
    check_region article "$article_id" || fails=$((fails + 1))
fi

profile_id=$(make_blank profile 'Blank page check (profile)' --data-urlencode 'profile_type=individual')
if [ -z "$profile_id" ]; then
    echo "FAIL  could not create a blank profile through /admin/pages/new"
    fails=$((fails + 1))
else
    made+=("$profile_id")
    check_region profile "$profile_id" || fails=$((fails + 1))
fi

for id in "${made[@]:-}"; do
    [ -n "$id" ] && remove_page "$id"
done
echo "      (both test pages deleted again)"

if [ "$fails" -gt 0 ]; then
    echo
    echo "A page with nothing on it cannot be edited. On an installation whose seed ships no"
    echo "pages, that is every page anybody makes."
    exit 1
fi

echo
echo "A blank article and a blank profile both mount the editor."
