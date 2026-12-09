#!/usr/bin/env bash
# Whether static search works under a theme and a WordPress version, on the throwaway WordPress tests/e2e.sh uses
# (compose project "offprint-e2e", made by tests/e2e-setup.sh, which removes everything it made on exit, pass or fail).
# It shares that project, so never run it while tests/e2e.sh, tests/compat-seo.sh, tests/compat-pagination.sh or
# tests/rehearsal.sh runs: each refuses to start while the project exists. It needs the network: the theme comes from
# wordpress.org, and so does an older or newer WordPress.
#   bash tests/compat-search.sh THEME_SLUG [WP_VERSION]   (a wordpress.org theme slug: twentytwentyfive, say;
#                                                          a version: 6.4 or 6.4.3, installed before anything else)
# It makes 24 posts of plain text and a page holding a search form; activates the theme; asks the probe whether the
# theme's search page can be read (the Mac's reading, lib/search.php). A probe that fails to run (an exit other than 0, or
# 3 on a WordPress before 6.5) is a FAIL. A theme that can't be read is a finding, not a
# failure: the publish warns and makes no search, so the run then checks that an export with search off passes
# bin/check-site (CHECK_SITE_SEARCH=off) and has no search/, and says what the probe said. A readable theme is exported
# with --search=on and checked: no errors, bin/check-site passes with CHECK_SITE_SEARCH=on, the search forms on exported
# pages point at /search/, no file holds the local host name; for each of a few searches, the ids match.js finds over the
# exported index are WordPress's own (WP_Query), in its order; and search's script (plugin/offprint/search/main.js, run in
# node on tests/fixtures/fake-dom.js by tests/compat-search.mjs) shows, on the exported search/index.html, the shell the
# index names for that many results, the first results WordPress found, no stand-in left, and the button that pages to
# the rest; on a WordPress before 7.0, with core's skip link put into the page first, as WordPress's own script puts it
# there before search's runs. It also says (as notes, not checks) which element is the region (a region as wide as the site's wrapper
# replaces the theme's menus too) and whether a shell's style text differs from the page's only in layout class names.
# Its last line is the row of docs/reference.md's table:
#   THEME VERSION on WordPress WPVERSION: search on|off (REASON), region REGION: N ok, M FAIL
# It exits 0 only when M is 0.
set -uo pipefail
cd "$(dirname "$0")/.."

SLUG=${1:-}
WPV=${2:-}
# A wordpress.org slug: lowercase letters and digits, in groups joined by dashes. Checked before it reaches WP-CLI.
slug_re='^[a-z0-9]+(-[a-z0-9]+)*$'
ver_re='^[0-9]+\.[0-9]+(\.[0-9]+)?$'
if [ "$#" -lt 1 ] || [ "$#" -gt 2 ] || ! [[ $SLUG =~ $slug_re ]] || { [ -n "$WPV" ] && ! [[ $WPV =~ $ver_re ]]; }; then
  echo "usage: bash tests/compat-search.sh THEME_SLUG [WP_VERSION]   (a wordpress.org slug: lowercase letters, digits and dashes; a version: 6.4 or 6.4.3)" >&2
  exit 2
fi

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
    echo "$SLUG (not installed) on WordPress $WPV: search not tried, region none: 0 ok, 1 FAIL"
    exit 1
  fi
fi
WPVERSION=$(wp core version)
if [ -n "$WPV" ] && [ "${WPVERSION%.0}" != "${WPV%.0}" ]; then
  echo "FAIL - asked for WordPress $WPV, but it is $WPVERSION"
  echo "$SLUG (not installed) on WordPress $WPV: search not tried, region none: 0 ok, 1 FAIL"
  exit 1
fi
wp rewrite structure '/%postname%/' --hard >/dev/null

# --- the theme ------------------------------------------------------------------------------------------
if ! installed=$(wp theme install "$SLUG" --activate 2>&1) || [ "$(wp theme get "$SLUG" --field=status 2>/dev/null)" != active ]; then
  echo "FAIL - $SLUG could not be installed and activated (can the container reach wordpress.org?)"
  printf '%s\n' "$installed" | sed 's/^/    /'
  echo "$SLUG (not installed) on WordPress $WPVERSION: search not tried, region none: 0 ok, 1 FAIL"
  exit 1
fi
VERSION=$(wp theme get "$SLUG" --field=version)
BLOCK=$(wp eval 'echo wp_is_block_theme() ? "block" : "classic";')
echo "# $SLUG $VERSION ($BLOCK theme) on WordPress $WPVERSION"

# --- the site ---------------------------------------------------------------------------------------
# WordPress's Sample Page links to the dashboard, which the checks refuse, and Hello world would be one post more.
wp post delete "$(wp post list --post_type=page --name=sample-page --field=ID)" --force >/dev/null
wp post delete "$(wp post list --post_type=post --field=ID | paste -sd' ' -)" --force >/dev/null
# Plain text, each on a date of its own (so WordPress's order is not left to MySQL), as tests/e2e.sh's search section.
cs_post() { wp post create --post_title="$1" --post_excerpt="$2" --post_content="<!-- wp:paragraph --><p>$3</p><!-- /wp:paragraph -->" \
  --post_date="$4" --post_status=publish --post_author=1 --porcelain; }
cs_post 'Quokka wombat festival' '' 'Plain words.' '2019-01-01 10:00:00' >/dev/null
cs_post 'Wombat and the quokka' '' 'Plain words.' '2019-02-01 10:00:00' >/dev/null
cs_post 'Quokka diary' '' 'A wombat joined in.' '2019-03-01 10:00:00' >/dev/null
cs_post 'Marsupial notes A' 'The quokka wombat parade' 'Plain words.' '2019-04-01 10:00:00' >/dev/null
cs_post 'Marsupial notes B' '' 'A quokka wombat picnic.' '2019-05-01 10:00:00' >/dev/null
cs_post 'Sleeping' '' 'The numbat sleeps all day.' '2019-06-01 10:00:00' >/dev/null
cs_post 'Numbat' '' 'Plain words.' '2019-07-01 10:00:00' >/dev/null
cs_post 'Waking' 'A numbat wakes' 'Plain words.' '2019-08-01 10:00:00' >/dev/null
# Twelve more of one word, so that a search for it has more results than a page shows and the button has work to do.
for n in 01 02 03 04 05 06 07 08 09 10 11 12; do
  cs_post "Quokka report $n" '' 'Quokka, quokka.' "2020-$n-15 10:00:00" >/dev/null
done
for n in 1 2 3 4; do cs_post "Filler $n" '' 'Plain words.' "2021-0$n-15 10:00:00" >/dev/null; done
# A page with a search form of core's: its form must point at /search/.
wp post create --user=e2e-admin --post_type=page --post_title=Find --post_name=find --post_status=publish \
  --post_content='<!-- wp:search {"label":"Search","buttonText":"Search"} /-->' >/dev/null
wp rewrite flush >/dev/null
echo "# $(wp post list --post_type=post --post_status=publish --format=count) posts and a page with a search form"

# --- the probe: can the Mac read the theme's search page? ---------------------------------------------------
# What bin/publish does first: wp offprint search-probe, and the Mac's reading of its folder (lib/search.php).
PROBE_OUT=$(wp offprint search-probe --out=/var/www/export/probe 2>&1); PROBE_STATUS=$?
NEEDS_65="Search needs WordPress 6.5 or newer."
if [ "$PROBE_STATUS" = 3 ] && [ "$PROBE_OUT" = "$NEEDS_65" ]; then
  # on WordPress before 6.5 the right outcome is search off with this line, written plainly: no 500, no fatal error.
  case $WPVERSION in 6.[0-4]|6.[0-4].*|[0-5].*) OLD=yes ;; *) OLD=no ;; esac
  check "the probe says search needs WordPress 6.5 (exit 3), on a WordPress before 6.5 ($WPVERSION)" equals "$OLD" yes
  check "the probe wrote nothing" test -z "$(ls -A "$E2E_EXPORT/probe" 2>/dev/null)"
  HAND=$(wp offprint export --out=/var/www/export/by-hand --search=on 2>&1); HAND_STATUS=$?
  check "export --search=on by hand says the same line and stops (exit 1)" equals "$HAND_STATUS|$HAND" "1|Error: $NEEDS_65"
  READABLE="off: $NEEDS_65"
else
  check "the probe ends without errors" equals "$PROBE_STATUS" 0
  [ "$PROBE_STATUS" = 0 ] || printf '%s\n' "$PROBE_OUT" | head -10 | sed 's/^/    probe: /'
  READABLE=$(php -r 'require $argv[1] . "/lib/html.php"; require $argv[1] . "/lib/search.php";
  $r = offprint_search_readable($argv[2]); echo $r["on"] ? "on" : "off: " . $r["why"];' "$PWD" "$E2E_EXPORT/probe" 2>&1)
fi
echo "# the probe's reading: $READABLE"
case $READABLE in on) SEARCH=on ;; *) SEARCH=off ;; esac
REGION="none"

# se_export NAME SWITCH: the export with search on or off; sets EXPORT_OUT, EXPORT_ERR, EXPORT_STATUS and SE (its folder).
se_export() {
  EXPORT_OUT=$(wp offprint export --out="/var/www/export/$1" --search="$2" 2>"$WORK/export.stderr")
  EXPORT_STATUS=$?
  EXPORT_ERR=$(cat "$WORK/export.stderr")
  SE="$E2E_EXPORT/$1"
}
# The look at an export's output: its errors and warnings, and PHP's own notices (an older WordPress on this PHP, say):
# shown, never a failure. Counted, so a run says "0" when none.
look_at_output() {
  printf '%s\n' "$EXPORT_OUT" | grep -E '^(Error|Warning)' | head -20 | sed 's/^/    /'
  local notices
  notices=$(printf '%s\n%s\n' "$EXPORT_OUT" "$EXPORT_ERR" | grep -E 'Deprecated|Notice' | sort | uniq -c | sort -rn)
  echo "# PHP deprecation or notice lines in the export's output: $(printf '%s' "$notices" | grep -c .) kinds"
  [ -z "$notices" ] || printf '%s\n' "$notices" | head -10 | sed 's/^/    notice: /'
  [ -z "$EXPORT_ERR" ] || printf '%s\n' "$EXPORT_ERR" | sort | uniq -c | sort -rn | head -10 | sed 's/^/    stderr: /'
}
# forms_to_search FILE: how many forms with a control named s the page has, and how many of those send to /search/
forms_to_search() {
  php -r '$d = Dom\HTMLDocument::createFromString(file_get_contents($argv[1]), LIBXML_NOERROR); $all = 0; $ok = 0;
    foreach ($d->querySelectorAll("form") as $f) {
      if (!count($f->querySelectorAll("[name=s]"))) continue;
      $all++; $p = parse_url($f->getAttribute("action") ?? "", PHP_URL_PATH);
      if ($p === "/search/" || $p === "/search") $ok++;
    }
    echo "$all $ok";' "$1"
}

if [ "$SEARCH" = off ]; then
  # An unreadable theme is a finding: the publish warns and makes no search, which is the right outcome. Held here:
  # the export with search off has no search/ and passes the checks told search is off.
  echo "search off: ${READABLE#off: }"
  se_export compat-off off
  look_at_output
  check "search off: no PHP fatal error, no 500, in the export's output" lacks "$EXPORT_OUT$EXPORT_ERR" "Fatal error"
  check "search off: the export ended without errors" equals "$EXPORT_STATUS" 0
  check "search off: ... and said no Error:" lacks "$EXPORT_OUT" "Error: "
  check "search off: no search/ in the export" test ! -e "$SE/search"
  check "search off: no file in the export holds $LOCAL" never_says "$SE" "$LOCAL_RE"
  CHECK_SITE_SEARCH=off check_site_as_published "$SE" "$WORK/compat-off-check"; CHECKED=$?
  [ "$CHECKED" = 0 ] || printf '%s\n' "$CHECK_OUT" | head -20 | sed 's/^/    check-site: /'
  check "search off: bin/check-site passes on the export (CHECK_SITE_SEARCH=off)" equals "$CHECKED" 0
  REASON=$(printf '%s' "${READABLE#off: }" | tr '\n' ' ' | cut -c1-300)
  echo "$SLUG $VERSION on WordPress $WPVERSION: search off ($REASON), region none: $PASSED ok, $FAILED FAIL"
  [ "$FAILED" -eq 0 ]
  exit
fi

# --- search on ------------------------------------------------------------------------------------------
se_export compat on
look_at_output
check "the export ended without errors" equals "$EXPORT_STATUS" 0
check "... and said no Error:" lacks "$EXPORT_OUT" "Error: "
check "the export holds search/index.html, index.json and more.html" sh -c 'for f in index.html index.json more.html; do [ -s "$1/search/$f" ] || exit 1; done' _ "$SE"
CHECK_SITE_SEARCH=on check_site_as_published "$SE" "$WORK/compat-check"; CHECKED=$?
[ "$CHECKED" = 0 ] || printf '%s\n' "$CHECK_OUT" | head -20 | sed 's/^/    check-site: /'
check "bin/check-site passes on the export (CHECK_SITE_SEARCH=on)" equals "$CHECKED" 0
check "no file in the export holds $LOCAL" never_says "$SE" "$LOCAL_RE"
FORMS=$(forms_to_search "$SE/find/index.html" 2>&1)
check "control: the page with the search block has a search form ($FORMS)" test "${FORMS%% *}" -ge 1
check "every search form on that page sends to /search/ ($FORMS: forms, then those that do)" equals "${FORMS%% *}" "${FORMS##* }"
INDEXED=$(php -r '$j = json_decode(file_get_contents($argv[1]), true); echo count($j["posts"]), " ", $j["pageSize"];' "$SE/search/index.json")
echo "# the index holds ${INDEXED%% *} posts, a page of results is ${INDEXED##* }"
check "every one of the 24 posts and the page is in the index" equals "${INDEXED%% *}" 25

# Each search: WordPress's own ids (WP_Query, as no user, the words slashed as a request's are, passed in the
# environment and never in PHP's source) against match.js's over the exported index, in order (each post has a date of
# its own). The pairs are kept for the script's run below.
: >"$WORK/searches.txt"
cs_search() {
  local words=$1 b64 wpids ours
  b64=$(printf '%s' "$words" | base64 | tr -d '\n')
  wpids=$(dc exec -T -u www-data -e OFFPRINT_CS_WORDS="$b64" wordpress wp eval 'echo implode(" ", (new WP_Query(array("s" => wp_slash(base64_decode(getenv("OFFPRINT_CS_WORDS"))), "post_type" => "any", "post_status" => "publish", "posts_per_page" => -1, "fields" => "ids", "no_found_rows" => true)))->posts);' 2>&1)
  ours=$(node "$TOOL/tests/search-compare.mjs" "$SE/search/index.json" "$words")
  check "[$words] match.js finds WordPress's ids, in its order (WordPress: ${wpids:-none}; static: ${ours:-none})" equals "$ours" "$wpids"
  [ "$2" != finds ] || check "[$words] finds something, in WordPress and in the static search" sh -c '[ -n "$1" ] && [ -n "$2" ]' _ "$wpids" "$ours"
  printf '%s\t%s\n' "$words" "$wpids" >>"$WORK/searches.txt"
}
cs_search 'quokka' finds
cs_search 'quokka wombat' finds
cs_search '"quokka wombat"' finds
cs_search 'wombat quokka' finds
cs_search 'numbat -sleeping' finds
cs_search 'nosuchwordanywhere' none

# The script, in node, on the exported files. Before WordPress 7.0, core's footer script puts a skip link into a block
# theme's live page before search's script runs (7.0 and later print it in the page): the node run does the same.
case $WPVERSION in [0-6].*) SKIP_LINK=--core-skip-link ;; *) SKIP_LINK="" ;; esac
JS_OUT=$(node "$TOOL/tests/compat-search.mjs" "$SE" $SKIP_LINK <"$WORK/searches.txt" 2>&1); JS_STATUS=$?
check "search's script ran to the end in node" equals "$JS_STATUS" 0
[ "$JS_STATUS" = 0 ] || printf '%s\n' "$JS_OUT" | tail -10 | sed 's/^/    node: /'
while IFS= read -r line; do
  case $line in
    'ok   - '*) PASSED=$((PASSED + 1)); echo "ok   - ${line#ok   - }" ;;
    'FAIL - '*) FAILED=$((FAILED + 1)); echo "$line" ;;
    'note - '*) echo "    $line" ;;
    *) echo "    node: $line" ;;
  esac
done <<<"$JS_OUT"
REGION=$(printf '%s\n' "$JS_OUT" | sed -n 's/^note - region: \([^ ]*\) .*/\1/p' | head -1)
[ -n "$REGION" ] || REGION=none

echo "$SLUG $VERSION on WordPress $WPVERSION: search on, region $REGION: $PASSED ok, $FAILED FAIL"
[ "$FAILED" -eq 0 ]
