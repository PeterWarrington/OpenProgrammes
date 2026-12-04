#!/bin/bash
#
# TALK TO THE ADMIN JSON API THE WAY THE EDITING SURFACE DOES.
#
# Every mutation under /admin/api is CSRF-checked by hand against the session
# (App\Admin\Controller\Api\AdminJsonController::refuseWithoutCsrf), because
# `Form::handle()` cannot check a token for a JSON body and there is no
# SecurityBundle here to do it either. The token lives in the session and is
# handed to the page inside the editing shell's <script id="wy-config">.
#
# So a `curl -u admin:password` POST is ALWAYS refused 403, correctly, and
# that is not a way to test the endpoint - it is a way to test the refusal.
# This script does what the browser does:
#
#   1. GET /admin/login            to start a session and get its cookie
#   2. POST the login form          with that form's own token
#   3. GET an editing surface       and read `csrfToken` out of wy-config
#   4. POST the API                 with the cookie AND X-CSRF-Token
#
# Usage:
#   local/bin/admin-api.sh get  /admin/api/catalogue/search?for=parent
#   local/bin/admin-api.sh post /admin/api/catalogue/promotion '{"context":45}'
#   local/bin/admin-api.sh token
#   local/bin/admin-api.sh nocsrf post /admin/api/catalogue/promotion '{}'
#        ... the same POST with a deliberately wrong token, which must 403
#
# A bash script and not a snippet to paste, for the reason the other scripts
# here are: `VAR="-u x"; curl $VAR` does not word-split in zsh, which is how
# an earlier wave spent an afternoon looking at silent 401s.

set -u

BASE="${BASE:-http://localhost:8000}"
USERNAME="${USERNAME:-admin}"
PASSWORD="${PASSWORD:-admin-wave-secret-1}"
# Any editing surface will do; its shell carries the token. The FRONT PAGE is
# the default because it is the one surface that exists whatever is in the
# catalogue - the default seed has no programmes at all, so a brand pid here
# would make this script fail on a fresh installation. Override it with
# TOKEN_PATH= if you want the token from a particular page.
TOKEN_PATH="${TOKEN_PATH:-/admin/edit/programmes}"

JAR="${ADMIN_API_JAR:-}"
OWN_JAR=0
if [ -z "$JAR" ]; then
    JAR="$(mktemp)"
    OWN_JAR=1
    trap 'rm -f "$JAR"' EXIT
fi

# --- sign in, if this jar has not already ---------------------------------
sign_in() {
    # The login form's own CSRF token, which is a different token from the
    # API one only in that it is read from the form rather than the shell.
    local form token
    form=$(curl -s -c "$JAR" -b "$JAR" "$BASE/admin/login")
    token=$(printf '%s' "$form" \
        | perl -ne 'print $1 and last if /name="_token"\s+value="([^"]+)"/')

    if [ -z "$token" ]; then
        echo "could not find a login token at $BASE/admin/login" >&2
        return 1
    fi

    curl -s -o /dev/null -c "$JAR" -b "$JAR" \
        -d "_token=$token" \
        --data-urlencode "username=$USERNAME" \
        --data-urlencode "password=$PASSWORD" \
        "$BASE/admin/login"
}

# --- the API token, out of the editing shell ------------------------------
api_token() {
    curl -s -c "$JAR" -b "$JAR" "$BASE$TOKEN_PATH" \
        | perl -ne 'print $1 and last if /"csrfToken":"([0-9a-f]+)"/'
}

ensure_session() {
    local token
    token=$(api_token)
    if [ -z "$token" ]; then
        sign_in || return 1
        token=$(api_token)
    fi
    if [ -z "$token" ]; then
        echo "signed in but found no csrfToken in $TOKEN_PATH" >&2
        return 1
    fi
    printf '%s' "$token"
}

command="${1:-}"
shift || true

case "$command" in
    token)
        ensure_session
        echo
        ;;
    get)
        path="${1:?a path}"
        ensure_session > /dev/null || exit 1
        curl -s -b "$JAR" -H 'X-Requested-With: XMLHttpRequest' "$BASE$path"
        echo
        ;;
    post)
        path="${1:?a path}"
        payload="${2:-{\}}"
        token=$(ensure_session) || exit 1
        curl -s -b "$JAR" \
            -H 'Content-Type: application/json' \
            -H "X-CSRF-Token: $token" \
            -H 'X-Requested-With: XMLHttpRequest' \
            -d "$payload" \
            "$BASE$path"
        echo
        ;;
    status)
        # The HTTP code only, for the refusal proofs.
        verb="${1:?get or post}"
        path="${2:?a path}"
        payload="${3:-{\}}"
        token=$(ensure_session) || exit 1
        if [ "$verb" = "post" ]; then
            curl -s -o /dev/null -w '%{http_code}\n' -b "$JAR" \
                -H 'Content-Type: application/json' -H "X-CSRF-Token: $token" \
                -d "$payload" "$BASE$path"
        else
            curl -s -o /dev/null -w '%{http_code}\n' -b "$JAR" "$BASE$path"
        fi
        ;;
    nocsrf)
        # Signed in, with a token that is valid-looking and wrong. This must
        # be refused 403, and it is the half of the CSRF proof that an
        # unauthenticated request cannot demonstrate.
        verb="${1:?get or post}"
        path="${2:?a path}"
        payload="${3:-{\}}"
        ensure_session > /dev/null || exit 1
        curl -s -b "$JAR" \
            -H 'Content-Type: application/json' \
            -H 'X-CSRF-Token: 00000000000000000000000000000000' \
            -d "$payload" "$BASE$path"
        echo
        ;;
    anon)
        # No session, no token: the firewall's own refusal, before the router.
        verb="${1:?get or post}"
        path="${2:?a path}"
        if [ "$verb" = "post" ]; then
            curl -s -o /dev/null -w '%{http_code}\n' \
                -H 'Content-Type: application/json' -d '{}' "$BASE$path"
        else
            curl -s -o /dev/null -w '%{http_code}\n' "$BASE$path"
        fi
        ;;
    *)
        echo "usage: $0 {token|get|post|status|nocsrf|anon} ..." >&2
        exit 2
        ;;
esac
