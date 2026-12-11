#!/usr/bin/env bash
# HTTP checks for abandoned-cart recovery links (WEBSITE-738): opens the link an email carries, as a
# new visitor, for a new purchase, a renewal and an upgrade.
#
#   GKCLONE_CLI=<wp-env cli container> tests/gkclone/recovery-link-http-checks.sh
#
# Needs the three EDD cart providers turned on in FluentCRM. Creates t738-* fixtures and deletes them.
# The host's edge is not in front of a local site, so the doubled requests themselves can't happen here.
set -u
C=${GKCLONE_CLI:?set GKCLONE_CLI to the gkclone wp-env cli container name}
S=$(mktemp -d)
SESSIONS=""
docker cp "$(dirname "$0")/recovery-link-fixtures.php" "$C:/tmp/recovery-link-fixtures.php" >/dev/null
fx() { docker exec "$C" wp --path=/var/www/html eval-file /tmp/recovery-link-fixtures.php "$@" < /dev/null; }
pass=0; fail=0
check() { if [ "$2" = "1" ]; then echo "PASS $1"; pass=$((pass+1)); else echo "FAIL $1 :: $3"; fail=$((fail+1)); fi; }
is() { [ "$1" = "$2" ] && echo 1; }

fx clean >/dev/null 2>&1
fx create 2>"$S/errors.txt" | grep '^edd' > "$S/links.txt"
check "fixtures: three carts with a link" "$(is "$(grep -c ' http' "$S/links.txt")" 3)" "$(head -c 400 "$S/errors.txt")"
CHECKOUT=$(docker exec "$C" wp --path=/var/www/html eval 'echo "\nURL ", edd_get_checkout_uri();' 2>/dev/null | sed -n 's/^URL //p')
UTM='utm_source=crm&utm_medium=email&utm_campaign=t738'

while read -r provider cart license link; do
  check "$provider: the link starts at checkout" "$(is "${link%%\?*}" "${CHECKOUT%%\?*}")" "$link"

  price=1; [ "$provider" = edd_upgrade ] && price=2
  want="[{\"product\":\"t738-product\",\"price\":$price,\"license\":$license,\"type\":\"$provider\"}]"
  jar="$S/$provider.jar"
  for visit in 1 2; do
    answer=$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' -b "$jar" -c "$jar" "$link&$UTM")
    check "$provider visit $visit: redirects to checkout with the email's tags" \
      "$(case "$answer" in "302 ${CHECKOUT%%\?*}?"*"$UTM"*) echo 1;; esac)" "$answer"

    key=$(awk '$6 ~ /^edd_session_/ { print $7 }' "$jar" | sed 's/%7C.*//; s/|.*//')
    SESSIONS="$SESSIONS $key"
    got=$(fx cart "$key" 2>/dev/null | grep '^\[')
    check "$provider visit $visit: the cart holds that one item" "$(is "$got" "$want")" "got $got want $want"

    row=$(fx row "$cart" 2>/dev/null | grep '^[a-z]* [0-9]')
    check "$provider visit $visit: counts one click, no problem noted" "$(is "$row" "processing $visit -")" "$row"
  done
  code=$(curl -s -o /dev/null -w '%{http_code}' -b "$jar" "${answer#* }")
  check "$provider: checkout opens" "$(is "$code" 200)" "$code"
done < "$S/links.txt"

# shellcheck disable=SC2086 # One argument per session.
left=$(fx clean $SESSIONS 2>/dev/null | grep '^left')
check "cleanup left nothing" "$(is "$left" "left 0")" "$left"
docker exec "$C" rm -f /tmp/recovery-link-fixtures.php
rm -rf "$S"
echo "$pass passed, $fail failed"
[ "$fail" -eq 0 ]
