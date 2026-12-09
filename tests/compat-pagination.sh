#!/usr/bin/env bash
# Whether the export saves every page of a paginated core Query Loop at a plain path (/loops/query-1-page/2/) and links
# to it there, under a theme and a WordPress version, on the throwaway WordPress tests/e2e.sh uses (compose project
# "offprint-e2e", made by tests/e2e-setup.sh, which removes everything it made on exit, pass or fail). It shares that
# project, so never run it while tests/e2e.sh, tests/compat-seo.sh, tests/compat-search.sh or tests/rehearsal.sh runs: each refuses to start
# while the project exists. Unlike e2e.sh it needs the network: the theme comes from wordpress.org, and so does an older
# or newer WordPress.
#   bash tests/compat-pagination.sh THEME_SLUG [WP_VERSION]   (a wordpress.org theme slug: twentytwentyfive, say;
#                                                              a version: 6.4 or 6.4.3, installed before anything else)
# COMPAT_PERMALINKS, when set, is the permalink structure: exactly /%postname%/ (the default) or
# /%category%/%postname%/, nothing else (a usage error before WP-CLI sees it).
# It makes 13 posts and a page "loops" holding two Query Loops (core's own, as tests/e2e.sh's), a page with one, and a
# way in from the front (a block theme's navigation, or a classic theme's menu in its first location, and a link in the
# first post); activates the theme; exports; and checks one ok or FAIL line each. Its last line is the row of
# docs/reference.md's table:
#   THEME VERSION on WordPress WPVERSION, permalinks PERMALINKS: N ok, M FAIL
# It exits 0 only when M is 0.
set -uo pipefail
cd "$(dirname "$0")/.."

SLUG=${1:-}
WPV=${2:-}
# A wordpress.org slug: lowercase letters and digits, in groups joined by dashes. Checked before it reaches WP-CLI.
slug_re='^[a-z0-9]+(-[a-z0-9]+)*$'
ver_re='^[0-9]+\.[0-9]+(\.[0-9]+)?$'
if [ "$#" -lt 1 ] || [ "$#" -gt 2 ] || ! [[ $SLUG =~ $slug_re ]] || { [ -n "$WPV" ] && ! [[ $WPV =~ $ver_re ]]; }; then
  echo "usage: bash tests/compat-pagination.sh THEME_SLUG [WP_VERSION]   (a wordpress.org slug: lowercase letters, digits and dashes; a version: 6.4 or 6.4.3)" >&2
  exit 2
fi
PERMALINKS=${COMPAT_PERMALINKS-/%postname%/}
case $PERMALINKS in
  '/%postname%/' | '/%category%/%postname%/') ;;
  *) echo "usage: COMPAT_PERMALINKS must be exactly /%postname%/ or /%category%/%postname%/" >&2; exit 2 ;;
esac

# The fixture's names, the throwaway project, its folders in $WORK, and dc, wp, check and the export helpers.
. tests/e2e-setup.sh
e2e_start
e2e_install

# --- the WordPress version ----------------------------------------------------------------------------
if [ -n "$WPV" ]; then
  # The image's own theme is the newest default theme, which an older WordPress can't load (it would stop WP-CLI
  # itself): an older default one is active while the version changes, and the theme under test is installed after.
  wp theme activate twentytwentyfour >/dev/null 2>&1 || echo "# twentytwentyfour could not be activated before the version change"
  if ! updated=$(wp core update --version="$WPV" --force 2>&1) || ! updated2=$(wp core update-db 2>&1); then
    echo "FAIL - WordPress $WPV could not be installed"
    printf '%s\n%s\n' "$updated" "${updated2:-}" | sed 's/^/    /'
    echo "$SLUG (not installed) on WordPress $WPV, permalinks $PERMALINKS: 0 ok, 1 FAIL"
    exit 1
  fi
fi
WPVERSION=$(wp core version)
if [ -n "$WPV" ] && [ "${WPVERSION%.0}" != "${WPV%.0}" ]; then
  echo "FAIL - asked for WordPress $WPV, but it is $WPVERSION"
  echo "$SLUG (not installed) on WordPress $WPV, permalinks $PERMALINKS: 0 ok, 1 FAIL"
  exit 1
fi
wp rewrite structure "$PERMALINKS" --hard >/dev/null

# --- the theme ------------------------------------------------------------------------------------------
if ! installed=$(wp theme install "$SLUG" --activate 2>&1) || [ "$(wp theme get "$SLUG" --field=status 2>/dev/null)" != active ]; then
  echo "FAIL - $SLUG could not be installed and activated (can the container reach wordpress.org?)"
  printf '%s\n' "$installed" | sed 's/^/    /'
  echo "$SLUG (not installed) on WordPress $WPVERSION, permalinks $PERMALINKS: 0 ok, 1 FAIL"
  exit 1
fi
VERSION=$(wp theme get "$SLUG" --field=version)
BLOCK=$(wp eval 'echo wp_is_block_theme() ? "block" : "classic";')
echo "# $SLUG $VERSION ($BLOCK theme) on WordPress $WPVERSION, permalinks $PERMALINKS"

# --- the site ---------------------------------------------------------------------------------------
# WordPress's Sample Page links to the dashboard, which the checks refuse, and Hello world would be a fourteenth post.
wp post delete "$(wp post list --post_type=page --name=sample-page --field=ID)" --force >/dev/null
wp post delete "$(wp post list --post_type=post --field=ID | paste -sd' ' -)" --force >/dev/null
wp term create category Notes --slug=notes >/dev/null
for n in 01 02 03 04 05 06 07 08 09 10 11 12 13; do
  if [ "$n" = 01 ]; then body='<!-- wp:paragraph --><p>Post number 01. <a href="/loops/">The loops</a>.</p><!-- /wp:paragraph -->'
  else body="<!-- wp:paragraph --><p>Post number $n.</p><!-- /wp:paragraph -->"; fi
  id=$(wp post create --post_title="Post $n" --post_status=publish --post_author=1 --porcelain --post_content="$body")
  wp post term set "$id" category notes >/dev/null
done
# The loops, as tests/e2e.sh has them: loop 1 three posts a page by date, loop 2 four a page by title with in-place
# loading, and a page with one loop, numbered 0, five a page.
QL_LOOPS='<!-- wp:paragraph --><p>Two loops on one page.</p><!-- /wp:paragraph -->
<!-- wp:query {"queryId":1,"query":{"perPage":3,"pages":0,"offset":0,"postType":"post","order":"desc","orderBy":"date","inherit":false}} -->
<div class="wp-block-query"><!-- wp:post-template -->
<!-- wp:post-title {"isLink":true} /-->
<!-- wp:post-excerpt /-->
<!-- /wp:post-template -->
<!-- wp:query-pagination -->
<!-- wp:query-pagination-previous /-->
<!-- wp:query-pagination-numbers /-->
<!-- wp:query-pagination-next /-->
<!-- /wp:query-pagination --></div>
<!-- /wp:query -->
<!-- wp:query {"queryId":2,"query":{"perPage":4,"pages":0,"offset":0,"postType":"post","order":"asc","orderBy":"title","inherit":false},"enhancedPagination":true} -->
<div class="wp-block-query"><!-- wp:post-template -->
<!-- wp:post-title {"isLink":true} /-->
<!-- /wp:post-template -->
<!-- wp:query-pagination -->
<!-- wp:query-pagination-previous /-->
<!-- wp:query-pagination-numbers /-->
<!-- wp:query-pagination-next /-->
<!-- /wp:query-pagination --></div>
<!-- /wp:query -->'
QL_ONE='<!-- wp:query {"queryId":0,"query":{"perPage":5,"pages":0,"offset":0,"postType":"post","order":"asc","orderBy":"title","inherit":false}} -->
<div class="wp-block-query"><!-- wp:post-template -->
<!-- wp:post-title {"isLink":true} /-->
<!-- /wp:post-template -->
<!-- wp:query-pagination -->
<!-- wp:query-pagination-previous /-->
<!-- wp:query-pagination-numbers /-->
<!-- wp:query-pagination-next /-->
<!-- /wp:query-pagination --></div>
<!-- /wp:query -->'
wp post create --user=e2e-admin --post_type=page --post_title=Loops --post_name=loops --post_status=publish --post_content="$QL_LOOPS" >/dev/null
wp post create --user=e2e-admin --post_type=page --post_title='One loop' --post_name=one-loop --post_status=publish --post_content="$QL_ONE" >/dev/null

# The way in. A block theme: a navigation post (a block theme's navigation lists every page unless there is one).
# A classic theme: a menu in its first location.
if [ "$BLOCK" = block ]; then
  wp post create --user=e2e-admin --post_type=wp_navigation --post_title=Main --post_status=publish \
    --post_content='<!-- wp:navigation-link {"label":"Home","url":"/","kind":"custom"} /--><!-- wp:navigation-link {"label":"Loops","url":"/loops/","kind":"custom"} /--><!-- wp:navigation-link {"label":"One loop","url":"/one-loop/","kind":"custom"} /-->' >/dev/null
else
  LOCATION=$(wp eval 'echo (string) array_key_first( get_registered_nav_menus() );')
  wp menu create Main >/dev/null
  wp menu item add-custom main Loops /loops/ >/dev/null
  wp menu item add-custom main "One loop" /one-loop/ >/dev/null
  [ -z "$LOCATION" ] || wp menu location assign main "$LOCATION" >/dev/null
  echo "# menu in location: ${LOCATION:-none}"
fi
wp rewrite flush >/dev/null
QL_N=$(wp post list --post_type=post --post_status=publish --format=count)
QL_P1=$(( (QL_N + 2) / 3 )); QL_P2=$(( (QL_N + 3) / 4 )); QL_P0=$(( (QL_N + 4) / 5 ))
echo "# $QL_N posts, so loop 1 has $QL_P1 pages, loop 2 $QL_P2, the one loop $QL_P0"

# page_links FILE: each link on the page, as a browser reads it: its href, a tab, its class, a tab, its words
page_links() {
  php -r '$d = Dom\HTMLDocument::createFromString(file_get_contents($argv[1]), LIBXML_NOERROR);
    foreach ($d->querySelectorAll("a[href]") as $a)
      echo $a->getAttribute("href"), "\t", $a->getAttribute("class") ?? "", "\t", trim(preg_replace("/\s+/", " ", $a->textContent)), "\n";' "$1"
}
# links_to FILE HREF CLASS_RE: the page has a link to exactly HREF whose class matches CLASS_RE
links_to() { page_links "$1" | awk -F'\t' -v h="$2" -v c="$3" '$1 == h && $2 ~ c { f = 1 } END { exit !f }'; }
# no_query_links FILE: no link on the page holds a pagination query or core's filler, read or as written; and a page
# whose links can't be read, or that has none, fails. The links are read first and grep is given them on a here-string,
# never on a pipe: under pipefail, grep -q leaving at its first match kills the writer (SIGPIPE), the pipeline fails,
# and the ! would turn exactly the case it looks for into a pass.
no_query_links() {
  local links
  links=$(page_links "$1" | cut -f1) && [ -n "$links" ] || return 1
  ! grep -Eq '\?query-|[?&]cst' <<<"$links" && ! grep -q '&#038;cst' "$1"
}
# ql_none DIR: no HTML file in DIR holds ?query-, once core/router's url (the page's own query address, in the
# interactivity router's state, which no link reads) is set aside, as tests/e2e.sh does; it fails when DIR holds no HTML
# file, or when find or perl fails, so an export that wrote nothing, or a read that didn't happen, can't pass it
ql_none() {
  local hits
  [ -d "$1" ] && [ -n "$(find "$1" -name '*.html' -print)" ] || return 1
  hits=$(find "$1" -name '*.html' -print0 | xargs -0 perl -ne 's|"core/router":\{"url":"[^"]*"||g; if (/\?query-/) { print "$ARGV\n"; close ARGV }') || return 1
  [ -z "$hits" ]
}

# --- the export -------------------------------------------------------------------------------------
run_export compat
OUT="$E2E_EXPORT/compat"
printf '%s\n' "$EXPORT_OUT" | grep -E '^(Error|Warning)|query-' | head -20 | sed 's/^/    /'
# PHP's own notices (an older WordPress on this PHP, say): shown, never a failure. Counted, so a run says "0" when none.
NOTICES=$(printf '%s\n%s\n' "$EXPORT_OUT" "$EXPORT_ERR" | grep -E 'Deprecated|Notice' | sort | uniq -c | sort -rn)
echo "# PHP deprecation or notice lines in the export's output: $(printf '%s' "$NOTICES" | grep -c .) kinds"
[ -z "$NOTICES" ] || printf '%s\n' "$NOTICES" | head -10 | sed 's/^/    notice: /'
[ -z "$EXPORT_ERR" ] || printf '%s\n' "$EXPORT_ERR" | sort | uniq -c | sort -rn | head -10 | sed 's/^/    stderr: /'

check "the export ended without errors" equals "$EXPORT_STATUS" 0
check "... and said no Error:" lacks "$EXPORT_OUT" "Error: "
MISSING=""
i=1
while [ "$i" -le "$QL_P1" ]; do
  j=1
  while [ "$j" -le "$QL_P2" ]; do
    f=loops/
    [ "$i" -gt 1 ] && f="${f}query-1-page/$i/"
    [ "$j" -gt 1 ] && f="${f}query-2-page/$j/"
    [ -s "$OUT/${f}index.html" ] || MISSING="$MISSING $f"
    j=$((j + 1))
  done
  i=$((i + 1))
done
k=2
while [ "$k" -le "$QL_P0" ]; do
  [ -s "$OUT/one-loop/query-0-page/$k/index.html" ] || MISSING="$MISSING one-loop/query-0-page/$k/"
  k=$((k + 1))
done
[ -z "$MISSING" ] || echo "    missing:$MISSING"
check "every one of the $((QL_P1 * QL_P2)) pairs of /loops/ and the $QL_P0 pages of /one-loop/ is a file" equals "$MISSING" ""
check "no exported HTML file holds ?query- (but the router's state)" ql_none "$OUT"
BAD=""
if [ -d "$OUT" ]; then
  for f in $(find "$OUT/loops" "$OUT/one-loop" -name index.html 2>/dev/null | LC_ALL=C sort); do
    no_query_links "$f" || BAD="$BAD ${f#"$OUT"}"
  done
fi
[ -z "$BAD" ] || echo "    links with a query:$BAD"
check "no link on any page of either loop holds ?query- or cst" equals "$BAD" ""
check "control: the first page's links were read" \
  test "$( [ -f "$OUT/loops/index.html" ] && page_links "$OUT/loops/index.html" | grep -c "^$PUBLIC/loops/query-1-page/")" -ge 1
check "from /loops/query-1-page/2/, next is $PUBLIC/loops/query-1-page/3/" \
  links_to "$OUT/loops/query-1-page/2/index.html" "$PUBLIC/loops/query-1-page/3/" 'wp-block-query-pagination-next'
check "from /loops/query-2-page/2/, loop 2's next is $PUBLIC/loops/query-2-page/3/" \
  links_to "$OUT/loops/query-2-page/2/index.html" "$PUBLIC/loops/query-2-page/3/" 'wp-block-query-pagination-next'
check "from /loops/query-1-page/2/, loop 2's page 2 keeps loop 1's: $PUBLIC/loops/query-1-page/2/query-2-page/2/" \
  links_to "$OUT/loops/query-1-page/2/index.html" "$PUBLIC/loops/query-1-page/2/query-2-page/2/" 'page-numbers'
check "from /one-loop/query-0-page/2/, next is $PUBLIC/one-loop/query-0-page/3/" \
  links_to "$OUT/one-loop/query-0-page/2/index.html" "$PUBLIC/one-loop/query-0-page/3/" 'wp-block-query-pagination-next'
check "no file in the export holds $LOCAL" never_says "$OUT" "$LOCAL_RE"

if [ -d "$OUT" ]; then check_site_as_published "$OUT" "$WORK/compat-check"; CHECKED=$?; else CHECKED=1; CHECK_OUT="no export"; fi
[ "$CHECKED" = 0 ] || printf '%s\n' "$CHECK_OUT" | head -20 | sed 's/^/    check-site: /'
check "bin/check-site passes on the export" equals "$CHECKED" 0

echo "$SLUG $VERSION on WordPress $WPVERSION, permalinks $PERMALINKS: $PASSED ok, $FAILED FAIL"
[ "$FAILED" -eq 0 ]
