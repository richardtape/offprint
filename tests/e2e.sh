#!/usr/bin/env bash
# End-to-end checks against a throwaway WordPress (compose project "offprint-e2e", made by tests/e2e-setup.sh): its own
# database, a temporary wp-content holding only this repo's plugin/ as a site's mu-plugins, no ports, no Caddy.
# It never touches a real site, and always removes everything it made, pass or fail. tests/compat-seo.sh uses the same
# project, so never run the two at the same time (each refuses to start while the project exists).
#   bash tests/e2e.sh
set -uo pipefail
cd "$(dirname "$0")/.."

# The fixture's names, the throwaway project, its folders in $WORK, and dc, wp, check and the export helpers.
. tests/e2e-setup.sh
# Nothing here may write into this repo. The folders a site's mounts would make (var/, wp-content/, local/), as they
# are before the run, at the repo's root, beside the fixture's site.json, and beside templates/compose.yaml (where
# compose would resolve a relative mount without --project-directory). The throwaway's own are all in $WORK.
repo_writes() { local d; for d in . tests/fixtures templates; do ls -d "$d/var" "$d/wp-content" "$d/local" 2>/dev/null; done; }
REPO_WRITES_BEFORE=$(repo_writes)

# fetch_with SECRET PATH [CURL ARGS...]: what the exporter would see; no header when SECRET is empty.
fetch_with() {
  local secret=$1 path=$2
  shift 2
  if [ -n "$secret" ]; then
    dc exec -T wordpress curl -s -H "Host: $LOCAL" -H 'X-Forwarded-Proto: https' \
      -H "X-Offprint-Export: $secret" "$@" "http://127.0.0.1$path"
  else
    dc exec -T wordpress curl -s -H "Host: $LOCAL" -H 'X-Forwarded-Proto: https' "$@" "http://127.0.0.1$path"
  fi
}
fetch() { fetch_with "$SECRET" "$@"; }
status_of() { fetch_with "$1" "$2" --max-time 5 -o /dev/null -w '%{http_code}'; }

# The cron lock, read straight from the database: WP-CLI itself runs cron and would take the lock.
cron_lock_sql() { wp db query "$1 FROM wp_options WHERE option_name IN ('doing_cron','_transient_doing_cron','_transient_timeout_doing_cron')" ${2:-}; }
cron_lock() { cron_lock_sql "SELECT option_name" --skip-column-names; }
cron_lock_clear() { wp db query "DELETE FROM wp_options WHERE option_name IN ('doing_cron','_transient_doing_cron','_transient_timeout_doing_cron')"; }

autoload_off() { case $1 in off | no) return 0 ;; esac; return 1; }

# --- set up -------------------------------------------------------------------------------------
e2e_start

# Compose made both volumes with the label templates/compose.yaml gives each (lib/site.sh's dc refuses a project of a
# site's name whose volumes lack it).
E2E_VOLUMES=$(docker volume ls --filter "label=com.docker.compose.project=$PROJECT" --format '{{.Name}} {{.Label "offprint"}}' | sort | paste -sd' ' -)
check "both volumes of the throwaway project are labelled offprint=1" equals "$E2E_VOLUMES" "$PROJECT"'_db 1 '"$PROJECT"'_wordpress 1'

e2e_install

# What templates/wordpress/Dockerfile adds for images. The limits are asked of the web server, whose PHP takes the
# uploads: the command line's could differ. (A file of the container's own, and gone again before anything is exported.)
check "the image has pngquant, and www-data may run it" dc exec -T -u www-data wordpress pngquant --version
dc exec -T wordpress sh -c 'echo "<?php echo ini_get(\"upload_max_filesize\"), \" \", ini_get(\"post_max_size\");" > /var/www/html/e2e-limits.php'
check "an upload may be 64 MB, in a request of 72 MB" equals "$(fetch_with "" /e2e-limits.php)" "64M 72M"
dc exec -T wordpress rm -f /var/www/html/e2e-limits.php

# Two tiny PNGs, inside the container.
PNG='iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
for name in in-post draft-only; do
  dc exec -T wordpress sh -c "echo '$PNG' | base64 -d > /tmp/$name.png"
done

IN_POST_ID=$(wp media import /tmp/in-post.png --porcelain)
IN_POST_URL=$(wp post get "$IN_POST_ID" --field=guid)
HELLO_ID=$(wp post create --post_title='Hello static' --post_status=publish --post_author=1 --porcelain \
  --post_content="<!-- wp:image --><figure class=\"wp-block-image\"><img src=\"$IN_POST_URL\" alt=\"\"/></figure><!-- /wp:image -->")
DRAFT_ID=$(wp post create --post_title='Secret draft' --post_status=draft --porcelain)
wp media import /tmp/draft-only.png --post_id="$DRAFT_ID" >/dev/null

PRIVATE_ID=$(wp post create --post_title='Private post' --post_status=private --porcelain)

# A test-only mu-plugin, in the throwaway wp-content only. Its name sorts after
# offprint.php, so export mode is already on when it runs.
#   /e2e-link-header sends a raw Link header.
#   /e2e-flush flushes part of its body early, so the rest is written after the headers went.
#   /e2e-offsite redirects to another site.
#   /e2e-length sets a Content-Length for its unrewritten body, then sends part of it early.
#   /e2e-gzip sends a compressed body.
#   /e2e-touch-post?id=N changes post N, as any request might.
#   /loops/query-1-page/3/ is the page whose id the option e2e_clash_page holds, while it holds one (a rewrite
#   rule, once flushed): an address of WordPress's own that is also a page of a paginated Query Loop.
#   /search/ is the query the option e2e_search_route holds (page_id=N, or s= for WordPress's own search), while it
#   holds one (a rewrite rule, once flushed): a plugin's route at the search page's address.
#   While the option e2e_nothing_searchable is set, every post type is excluded from search.
#   While the option e2e_odd_translations is set, WordPress's own translations are replaced by an object it doesn't
#   make (as a plugin might), so the site language's plural rule can't be asked of WordPress.
#   While the option e2e_main_ids is set, a search's main query asks for ids only (as a plugin might).
#   While the option e2e_probe_exits is set, WP-CLI ends (exit 5) as soon as a search run is written.
#   While the option e2e_hidden_type is set, the post type e2e_note is registered: public (so searchable), with no
#   archive, and left out of the sitemaps, so nothing links to its posts.
#   An address at video.example.com is embedded as an oEmbed provider would (an iframe), with no network.
#   While the option e2e_run_refused is set, WP-CLI reads the search run as there already, so it can't be added.
#   While the option e2e_full_results is set, a search's results show each post's whole content where its excerpt
#   goes (as a classic theme that shows a result's full content does).
#   While the option e2e_all_refused is set, every post's title ends in a script element, so no post's search result
#   can be shown.
# It also notes each publish request WordPress writes in /tmp/e2e-requests (in the container), so a
# test can count them. @LOCAL@ is the local host.
sed "s/@LOCAL@/$LOCAL/g" >"$E2E_WP_CONTENT/mu-plugins/zz-e2e-routes.php" <<'PHP'
<?php
add_action( 'offprint_requested', function ( $reason ) {
	file_put_contents( '/tmp/e2e-requests', $reason . "\n", FILE_APPEND );
} );
add_action( 'init', function () {
	$id = (int) get_option( 'e2e_clash_page' );
	if ( $id > 0 ) {
		add_rewrite_rule( '^loops/query-1-page/3/?$', 'index.php?page_id=' . $id, 'top' );
	}
	$route = get_option( 'e2e_search_route' );
	if ( is_string( $route ) && '' !== $route ) {
		add_rewrite_rule( '^search/?$', 'index.php?' . $route, 'top' );
	}
} );
if ( get_option( 'e2e_odd_translations' ) ) {
	add_action( 'init', function () {
		$GLOBALS['l10n']['default'] = new class() {
			public function translate( $text, $context = null ) {
				return $text;
			}
			public function translate_plural( $singular, $plural, $count, $context = null ) {
				return 1 === (int) $count ? $singular : $plural;
			}
		};
	}, PHP_INT_MAX );
}
if ( get_option( 'e2e_main_ids' ) ) {
	add_action( 'pre_get_posts', function ( $query ) {
		if ( $query->is_main_query() && $query->is_search() ) {
			$query->set( 'fields', 'ids' );
		}
	} );
}
if ( get_option( 'e2e_probe_exits' ) && defined( 'WP_CLI' ) ) {
	add_action( 'added_option', function ( $name ) {
		if ( 'offprint_search_run' === $name ) {
			exit( 5 );
		}
	} );
}
if ( get_option( 'e2e_hidden_type' ) ) {
	add_action( 'init', function () {
		register_post_type( 'e2e_note', array( 'public' => true, 'label' => 'Notes', 'rewrite' => array( 'slug' => 'note' ) ) );
	} );
	add_filter( 'wp_sitemaps_post_types', function ( $types ) {
		unset( $types['e2e_note'] );
		return $types;
	} );
}
// Always: an oEmbed provider's answer for video.example.com, so an embed's iframe is made offline, as a provider's is.
add_filter( 'pre_oembed_result', function ( $result, $url ) {
	if ( is_string( $url ) && 0 === strpos( $url, 'https://video.example.com/' ) ) {
		return '<iframe title="A video" src="https://video.example.com/embed/1" width="500" height="281"></iframe>';
	}
	return $result;
}, 10, 2 );
if ( get_option( 'e2e_run_refused' ) && defined( 'WP_CLI' ) ) {
	add_filter( 'pre_option_offprint_search_run', function () {
		return 'kept elsewhere';
	} );
}
if ( get_option( 'e2e_full_results' ) ) {
	add_filter( 'the_excerpt', function ( $excerpt ) {
		return is_search() && in_the_loop() ? apply_filters( 'the_content', get_the_content() ) : $excerpt;
	} );
}
if ( get_option( 'e2e_all_refused' ) ) {
	add_filter( 'the_title', function ( $title ) {
		return $title . '<script>var e2e;</script>';
	} );
}
if ( get_option( 'e2e_nothing_searchable' ) ) {
	add_filter( 'register_post_type_args', function ( $args ) {
		$args['exclude_from_search'] = true;
		return $args;
	} );
}
if ( isset( $_SERVER['REQUEST_URI'] ) && 0 === strpos( $_SERVER['REQUEST_URI'], '/e2e-touch-post' ) ) {
	add_action( 'wp_loaded', function () {
		wp_update_post( array( 'ID' => (int) $_GET['id'], 'post_excerpt' => 'touched ' . microtime( true ) ) );
		echo 'touched';
		exit;
	} );
}
if ( isset( $_SERVER['REQUEST_URI'] ) && 0 === strpos( $_SERVER['REQUEST_URI'], '/e2e-offsite' ) ) {
	header( 'Location: https://example.com/', true, 302 );
	exit;
}
if ( isset( $_SERVER['REQUEST_URI'] ) && 0 === strpos( $_SERVER['REQUEST_URI'], '/e2e-length' ) ) {
	header( 'Content-Length: ' . strlen( 'first https://@LOCAL@/b' ) );
	echo 'first ';
	ob_flush();
	flush(); // Out to the network, so the web server can't recount the length at the end.
	echo 'https://@LOCAL@/b';
	exit;
}
if ( isset( $_SERVER['REQUEST_URI'] ) && 0 === strpos( $_SERVER['REQUEST_URI'], '/e2e-gzip' ) ) {
	header( 'Content-Type: text/html' );
	header( 'Content-Encoding: gzip' );
	echo gzencode( '<p>compressed</p>' );
	exit;
}
if ( isset( $_SERVER['REQUEST_URI'] ) && 0 === strpos( $_SERVER['REQUEST_URI'], '/e2e-link-header' ) ) {
	header( 'Link: <https://@LOCAL@/x>; rel="x"', false );
	echo 'ok';
	exit;
}
if ( isset( $_SERVER['REQUEST_URI'] ) && 0 === strpos( $_SERVER['REQUEST_URI'], '/e2e-flush' ) ) {
	echo 'first https://@LOCAL@/a ';
	ob_flush();
	echo 'second ' . ( headers_sent() ? 'headers-sent' : 'headers-not-sent' ) . ' https://@LOCAL@/b';
	exit;
}
PHP

# The secret is made on first use.
SECRET=$(wp eval 'echo Offprint\Export_Mode::secret();')

# A real logged-in cookie for user 1.
COOKIE_NAME=$(wp eval 'echo LOGGED_IN_COOKIE;')
COOKIE_VALUE=$(wp eval 'echo wp_generate_auth_cookie(1, time()+3600, "logged_in");')
COOKIE="Cookie: $COOKIE_NAME=$COOKIE_VALUE"

# A cron event that is due now, so a request that runs cron would take the lock.
# (No container healthcheck runs here, and no WP-CLI call may sit between clearing the lock
# and the fetches, so only the fetches can take the lock.)
ready() {
  local waited=0
  until [ "$(status_of "" /)" = 200 ]; do
    [ "$waited" -ge 120 ] && return 1
    sleep 1
    waited=$((waited + 1))
  done
}
ready || { echo "WordPress did not answer / with 200 within 120 seconds"; exit 1; }
wp cron event schedule e2e_due_event now >/dev/null
cron_lock_clear

# --- checks -------------------------------------------------------------------------------------
HOME_PAGE=$(fetch /)
POST_PAGE=$(fetch /hello-static/)
FEED=$(fetch /feed/)
ROBOTS=$(fetch /robots.txt)
POST_HEADERS=$(fetch /hello-static/ -D - -o /dev/null)

check "the secret is 40 characters"                  equals "${#SECRET}" 40
check "the secret is not autoloaded" \
  autoload_off "$(wp db query "SELECT autoload FROM wp_options WHERE option_name='offprint_secret'" --skip-column-names)"
check "the secret is not in the page"                lacks "$HOME_PAGE$POST_PAGE$FEED" "$SECRET"

check "/ is 200, not a redirect"                     equals "$(status_of "$SECRET" /)" 200
check "/ links to the public post address"           contains "$HOME_PAGE" "$PUBLIC/hello-static/"
check "/ never says $LOCAL"                        lacks "$HOME_PAGE" "$LOCAL"
check "post uses the public uploads address"         contains "$POST_PAGE" "$PUBLIC/wp-content/uploads/"
check "post never says $LOCAL"                     lacks "$POST_PAGE" "$LOCAL"
for needle in 'wp-json' 'xmlrpc' 'rel="shortlink"' 'wp-emoji' 'comment-reply' 'comments/feed' 'name="generator"' 'wlwmanifest' 'speculationrules'; do
  check "post page has no $needle"                   lacks "$POST_PAGE" "$needle"
done
check "post head keeps the main feed link"           contains "$POST_PAGE" "$PUBLIC/feed/"
check "no X-Pingback header"                         lacks "$POST_HEADERS" "X-Pingback"
check "no REST Link header"                          lacks "$POST_HEADERS" "api.w.org"
check "the draft's image is not on the front page"   lacks "$HOME_PAGE" "draft-only"
check "feed has the public link"                     contains "$FEED" "<link>$PUBLIC/</link>"
check "feed never says $LOCAL"                     lacks "$FEED" "$LOCAL"
check "robots.txt is exactly the export one" \
  equals "$ROBOTS" "$(printf 'User-agent: *\nAllow: /\n\nSitemap: %s/wp-sitemap.xml' "$PUBLIC")"
check "a redirect points at the public address" \
  contains "$(fetch /hello-static -D - -o /dev/null)" "Location: $PUBLIC/hello-static/"
check "the draft is a 404"                           equals "$(status_of "$SECRET" /secret-draft/)" 404

# Cron must not have run in export mode (it would call the public host and take the shared lock).
check "export fetches left no cron lock" test -z "$(cron_lock)"

# Forced logout: a real cookie must not show drafts, private posts or the admin bar.
check "control: cookie shows the draft in normal mode" \
  contains "$(fetch_with "" "/?p=$DRAFT_ID" -H "$COOKIE")" "Secret draft"
check "control: cookie shows the admin bar in normal mode" \
  contains "$(fetch_with "" / -H "$COOKIE")" "wpadminbar"
for path in "/?p=$DRAFT_ID" "/?p=$DRAFT_ID&preview=true" "/?p=$PRIVATE_ID"; do
  page=$(fetch "$path" -H "$COOKIE")
  check "export with a cookie: $path is 404" equals "$(fetch "$path" -H "$COOKIE" -o /dev/null -w '%{http_code}')" 404
  check "export with a cookie: $path hides the title" lacks "$page" "Secret draft"
  check "export with a cookie: $path hides the private title" lacks "$page" "Private post"
done
check "export with a cookie: no admin bar" lacks "$(fetch / -H "$COOKIE")" "wpadminbar"

# The Link header branch.
check "export rewrites a Link header" \
  contains "$(fetch /e2e-link-header -D - -o /dev/null)" "Link: <$PUBLIC/x>; rel=\"x\""
check "normal mode leaves a Link header" \
  contains "$(fetch_with "" /e2e-link-header -D - -o /dev/null)" "Link: <https://$LOCAL/x>"

# Something that flushes early sends the headers; the body after that must still be rewritten.
FLUSHED=$(fetch /e2e-flush)
check "export rewrites the part flushed early"       contains "$FLUSHED" "first $PUBLIC/a"
check "export rewrites the body after the headers went" contains "$FLUSHED" "second headers-sent $PUBLIC/b"
# A length set for the shorter local body must not cut off the longer public one.
check "an early flush drops a Content-Length the rewrite would outgrow" \
  contains "$(fetch /e2e-length)" "first $PUBLIC/b"

WRONG_PAGE=$(fetch_with "not-the-secret" /)
NONE_PAGE=$(fetch_with "" /)
check "a wrong secret is not export mode"            contains "$WRONG_PAGE" "$LOCAL"
check "no secret is not export mode"                 contains "$NONE_PAGE" "$LOCAL"
check "a wrong secret still serves the page"         equals "$(status_of not-the-secret /)" 200

check "control: a normal request does take the cron lock" \
  test -n "$(cron_lock)"
check "normal mode still has the wp-json link"        contains "$NONE_PAGE" "wp-json"
# Why bin/check-site and the exporter's Rules refuse wp-json anywhere after a leading index.php, and index.php spelled
# with any dot: WordPress answers each of these from the REST API.
for path in /index.php/wp-json/ /index.php/index.php/wp-json/ /index.php/indexXphp/wp-json/ /indexXphp/wp-json/; do
  check "control: WordPress answers $path from the REST API" contains "$(fetch_with "" "$path")" '"namespaces"'
done
check "home is still https://$LOCAL"               equals "$(wp option get home)" "https://$LOCAL"
check "siteurl is still https://$LOCAL"            equals "$(wp option get siteurl)" "https://$LOCAL"

# --- asking for a publish, and the admin bar ----------------------------------------------------
# $E2E_PUBLISH, mounted read-only at /var/www/publish, stands in for var/ on the Mac, and $E2E_INBOX,
# at /var/www/publish-inbox, for var/inbox. No agent runs here, so a request stays where WordPress wrote
# it, and the status file is whatever the test writes.
REQ="$E2E_INBOX/publish-request"
STATUS="$E2E_PUBLISH/status.json"
asked() { [ -f "$REQ" ]; }
not_asked() { [ ! -e "$REQ" ]; }
fresh() { rm -f "$REQ"; dc exec -T wordpress rm -f /tmp/e2e-requests; }
requests_written() { dc exec -T wordpress sh -c 'cat /tmp/e2e-requests 2>/dev/null' | grep -c .; }
# publish_php MODE [ARGS...]: tests/e2e-publish.php in the throwaway WordPress (see that file).
publish_php() { dc exec -T -u www-data wordpress wp eval-file - "$@" <tests/e2e-publish.php 2>&1; }
bar() { publish_php bar "$@" --user=e2e-admin; }
field() { printf '%s\n' "$2" | sed -n "s/^$1: //p"; }
# clean_bar OUTPUT: a node was made, with no PHP notice and no fatal error.
clean_bar() { lacks "$1" "php:" && lacks "$1" "critical error" && [ -n "$(field title "$1")" ]; }
# status_is STATE RUNNING AGE [MESSAGE [WARNING...]]: a status file as bin/publish writes it, AGE
# seconds old (its "at" and its mtime). Sets AT.
status_is() {
  AT=$(($(date +%s) - $3))
  php -r '
    $w = array_slice( $argv, 5 );
    echo json_encode( array( "state" => $argv[1], "running" => "true" === $argv[2], "at" => gmdate( "Y-m-d\TH:i:s\Z", (int) $argv[3] ),
      "commit" => "0123456789abcdef0123456789abcdef01234567", "message" => $argv[4] ?? "", "warnings" => $w ),
      JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), "\n";' "$1" "$2" "$AT" "${@:4}" >"$STATUS"
  aged "$STATUS" "$3"
}
aged() { php -r 'touch( $argv[1], time() - (int) $argv[2] );' "$1" "$2"; }
# site_time FORMAT UNIX_TIME: the time as the site's timezone shows it, worked out apart from WordPress.
site_time() { dc exec -T wordpress php -r 'date_default_timezone_set( "Pacific/Chatham" ); echo date( $argv[1], (int) $argv[2] );' "$1" "$2"; }
# cant_write USER: USER in the container can't make a file in the status folder.
cant_write() { ! dc exec -T -u "$1" wordpress sh -c ': > /var/www/publish/probe' 2>/dev/null; }
wp option update timezone_string Pacific/Chatham >/dev/null
wp user create e2e-contrib e2e-contrib@example.com --role=contributor >/dev/null

# Only the inbox is WordPress's to write.
check "WordPress can't write in the status folder"     cant_write www-data
check "not even as root"                               cant_write root
check "and nothing got there"                          test ! -e "$E2E_PUBLISH/probe"

# What asks, and what doesn't.
fresh; P1=$(wp post create --post_title='Will publish' --post_status=draft --post_author=1 --porcelain)
check "saving a new draft does not ask"                not_asked
wp post update "$P1" --post_title='Still a draft' >/dev/null
check "saving a draft again does not ask"              not_asked
wp post update "$P1" --post_status=publish >/dev/null
check "publishing a draft asks"                        asked
check "the request is one line: a UTC time and the post" \
  equals "$(grep -cE "^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z post $P1\$" "$REQ")/$(wc -l <"$REQ" | tr -d ' ')" "1/1"
check "no temporary file is left beside it"            equals "$(ls -A "$E2E_INBOX")" publish-request
check "and nothing is written in the status folder"   equals "$(ls -A "$E2E_PUBLISH")" ""
fresh; wp post update "$P1" --post_title='Changed while published' >/dev/null
check "updating a published post asks"                 asked
fresh; wp eval "_wp_put_post_revision( array_merge( get_post( $P1, ARRAY_A ), array( 'post_title' => 'autosaved' ) ), true );" >/dev/null
check "an autosave does not ask"                       not_asked
wp eval "_wp_put_post_revision( get_post( $P1 ) );" >/dev/null
check "a revision does not ask"                        not_asked
wp eval "define( 'DOING_AUTOSAVE', true ); wp_update_post( array( 'ID' => $P1, 'post_title' => 'In an autosave' ) );" >/dev/null
check "a change made while DOING_AUTOSAVE does not ask" not_asked
wp post delete "$P1" >/dev/null
check "trashing a published post asks"                 asked
fresh; wp post delete "$P1" --force >/dev/null
check "deleting it from the trash does not ask again"  not_asked
P2=$(wp post create --post_title='Gone for good' --post_status=publish --post_author=1 --porcelain)
fresh; wp post delete "$P2" --force >/dev/null
check "deleting a published post outright asks"        asked
fresh; wp post create --post_type=page --post_title='A page' --post_status=publish --post_author=1 >/dev/null
check "publishing a page asks"                         asked
fresh; wp post create --post_type=wp_block --post_title='A pattern' --post_status=publish >/dev/null
check "publishing a pattern (not a public type) does not ask" not_asked
fresh
for type in wp_template wp_template_part wp_navigation wp_global_styles wp_block; do
  id=$(wp post create --post_type="$type" --post_title="E2E $type" --post_name="e2e-$type" --post_status=publish --porcelain)
  check "control: a published $type was made" equals "$(wp post get "$id" --field=post_status 2>/dev/null)" publish
  wp post update "$id" --post_content='<!-- wp:paragraph --><p>Changed</p><!-- /wp:paragraph -->' >/dev/null
done
check "making and saving templates, template parts, navigation, global styles and patterns does not ask" not_asked
check "control: nothing was written for them"          equals "$(requests_written)" 0
MEDIA=$(wp media import /tmp/in-post.png --porcelain)
check "control: the upload is an attachment"           equals "$(wp post get "$MEDIA" --field=post_type)" attachment
check "uploading media does not ask"                   not_asked
MENU=$(wp menu create 'E2E menu' --porcelain)
wp menu item add-custom "$MENU" Example https://example.com/ >/dev/null
check "control: the menu item is published" \
  equals "$(wp post list --post_type=nav_menu_item --post_status=publish --format=count)" 1
wp menu item update "$(wp menu item list "$MENU" --field=db_id)" --title=Changed >/dev/null
wp menu delete "$MENU" >/dev/null
check "saving, changing and deleting a menu does not ask" not_asked
CAT=$(wp term create category Changes --porcelain)
check "creating a category does not ask"               not_asked
wp term update category "$CAT" --name=Changed >/dev/null
check "editing a category asks"                        asked
check "naming the term"                                contains "$(cat "$REQ")" " term $CAT"
fresh; wp term delete category "$CAT" >/dev/null
check "deleting a category asks"                       asked
B1=$(wp post create --post_title='Bulk one' --post_status=draft --post_author=1 --porcelain)
B2=$(wp post create --post_title='Bulk two' --post_status=draft --post_author=1 --porcelain)
fresh; wp post update "$B1" "$B2" --post_status=publish >/dev/null
check "publishing two posts at once asks"              asked
check "and writes the request once"                    equals "$(requests_written)" 1
check "naming the first and counting the rest"         contains "$(cat "$REQ")" "post $B1 and 1 more"
fresh; wp eval 'Offprint\Request::request( "button" );' >/dev/null
check "Request::request('button') asks"                contains "$(cat "$REQ" 2>/dev/null)" "Z button"
fresh; wp eval 'Offprint\Request::request( "Odd; \$(reason) <b>" );' >/dev/null
check "a reason is cleaned to [a-z0-9 _-]"             equals "$(cut -d' ' -f2- "$REQ" 2>/dev/null)" "odd reason b"

# Export mode asks nothing, whatever the request changes.
fresh
check "control: a normal request that changes a post" equals "$(fetch_with "" "/e2e-touch-post?id=$HELLO_ID")" touched
check "control: asks"                                  asked
fresh
check "export mode: a request that changes a post"    equals "$(fetch "/e2e-touch-post?id=$HELLO_ID")" touched
check "export mode: asks nothing"                      not_asked

# The admin bar, for each status.
rm -f "$REQ" "$STATUS"
BAR=$(bar)
check "no status file: Not published yet"              equals "$(field title "$BAR")" "Not published yet"
check "the node has the Publish Site button"           equals "$(field button "$BAR")" "Publish Site"
check "which posts to admin-post.php with a nonce" \
  contains "$BAR" "action=\"https://$LOCAL/wp-admin/admin-post.php\""
check "for the offprint_request action"          contains "$BAR" 'name="action" value="offprint_request"'
check "with a nonce field of its own"                  contains "$BAR" 'name="offprint_nonce"'
check "not a second _wpnonce on the screen"            lacks "$BAR" '_wpnonce'
check "a user who can't publish gets no node"          equals "$(publish_php bar --user=e2e-contrib)" "no node"
check "a site with no pigeonhole: nothing about comments in the node" lacks "$BAR" "omments"
for state in exporting checking pushing deploying; do
  status_is "$state" true 5 "Working on it"
  BAR=$(bar)
  check "$state, running: Publishing… ($state)"       equals "$(field title "$BAR")" "Publishing… ($state)"
  check "$state, running: amber"                       equals "$(field tone "$BAR")" busy
  check "$state, running: the message below"           equals "$(field line "$BAR")" "Working on it"
done
status_is live false 5 "The site is live at 0123456"
BAR=$(bar)
check "live: Live and the time, in the site's timezone" equals "$(field title "$BAR")" "Live · $(site_time 'g:i a' "$AT")"
check "live: green"                                    equals "$(field tone "$BAR")" live
check "live: the commit below"                         equals "$(field line "$BAR")" "Commit 0123456"
status_is live false $((3 * 86400))
check "live days ago: with the date too" \
  equals "$(field title "$(bar)")" "Live · $(site_time 'F j, Y g:i a' "$AT")"
status_is unchanged false 5 "Nothing has changed since the last publish."
check "unchanged: Live (no changes) and the time"     equals "$(field title "$(bar)")" "Live (no changes) · $(site_time 'g:i a' "$AT")"
status_is failed false 5 "The export failed the checks" "Warning: one" "Warning: two"
BAR=$(bar)
check "failed: Publish failed"                         equals "$(field title "$BAR")" "Publish failed"
check "failed: red"                                    equals "$(field tone "$BAR")" failed
check "failed: the message, then each warning, below" \
  equals "$(field line "$BAR" | paste -sd'|' -)" "The export failed the checks|Warning: one|Warning: two"
status_is checking false 5 "Dry run: the export is in var/export and passed the checks."
check "a dry run: its message"                         equals "$(field title "$(bar)")" "Dry run: the export is in var/export and passed the checks."
status_is checking false 5 "Committed, not pushed (--no-push)."
check "--no-push: its message"                         equals "$(field title "$(bar)")" "Committed, not pushed (--no-push)."
status_is exporting true 1200 "Exporting the site from WordPress"
BAR=$(bar)
check "running, but nothing for 20 minutes: may be stuck" equals "$(field title "$BAR")" "Publish may be stuck"
check "stuck: says to look at the log"                 contains "$BAR" "var/publish.log"
check "stuck: and at the agent"                        contains "$BAR" "offprint install-agent"
status_is live false 60
echo "$(date -u '+%Y-%m-%dT%H:%M:%SZ') button" >"$REQ"
check "a request newer than the status: requested"     equals "$(field title "$(bar)")" "Publish requested…"
aged "$REQ" 120
check "a request older than the status: still waiting (the Mac removes what it takes)" \
  equals "$(field title "$(bar)")" "Publish requested…"
rm -f "$REQ"; echo "2026-11-20T10:00:00Z button" >"$E2E_PUBLISH/publish-waiting"
check "one the Mac has taken but not run (var/publish-waiting): requested" equals "$(field title "$(bar)")" "Publish requested…"
aged "$E2E_PUBLISH/publish-waiting" 1200
check "and if the Mac hasn't touched it for 20 minutes: may be stuck" equals "$(field title "$(bar)")" "Publish may be stuck"
rm -f "$E2E_PUBLISH/publish-waiting"; echo "$(date -u '+%Y-%m-%dT%H:%M:%SZ') button" >"$REQ"
rm -f "$STATUS"; aged "$REQ" 1200
check "a request nobody took for 20 minutes: may be stuck" equals "$(field title "$(bar)")" "Publish may be stuck"
check "no PHP notices from any of it"                  clean_bar "$(bar)"
rm -f "$REQ"   # nothing waiting from here on, so the status shows

# A status file is data from outside WordPress.
for bad in '{"state":"live","running":' '[1,2,3]' '{"state":["live"],"running":"yes","at":5,"commit":"<b>","message":{"a":1},"warnings":"no"}'; do
  printf '%s' "$bad" >"$STATUS"
  BAR=$(bar)
  check "a malformed status ($bad): a node, no PHP notice" clean_bar "$BAR"
done
printf '%s' '[1,2,3]' >"$STATUS"
check "a status that isn't one: Publish status unknown" equals "$(field title "$(bar)")" "Publish status unknown"
head -c 2000000 /dev/zero | tr '\0' 'x' | sed 's/^/{"state":"failed","message":"/; s/$/"}/' >"$STATUS"
BAR=$(bar)
check "a 2 MB status: a node, no PHP notice"           clean_bar "$BAR"
check "a 2 MB status: Publish status unknown"          equals "$(field title "$BAR")" "Publish status unknown"
status_is failed false 5 '<script>alert("m")</script>' '<img src=x onerror=alert(1)>'
BAR=$(bar)
check "HTML in the status is text in the node"         equals "$(field line "$BAR" | head -1)" '<script>alert("m")</script>'
check "and escaped in its HTML"                        contains "$BAR" 'raw: &lt;script&gt;alert(&quot;m&quot;)&lt;/script&gt;'
check "with no raw script"                             lacks "$(field raw "$BAR")" '<script>alert'
check "the warning too"                                contains "$BAR" 'raw: &lt;img src=x onerror=alert(1)&gt;'
check "with no raw img"                                lacks "$(field raw "$BAR")" '<img src=x'

# The same, through the web: the front end and wp-admin, the status action and the button.
ADMIN_AUTH=$(publish_php auth e2e-admin)
ADMIN_COOKIE=$(echo "$ADMIN_AUTH" | sed -n 1p); ADMIN_ASK=$(echo "$ADMIN_AUTH" | sed -n 2p); ADMIN_STATUS=$(echo "$ADMIN_AUTH" | sed -n 3p)
CONTRIB_AUTH=$(publish_php auth e2e-contrib)
CONTRIB_COOKIE=$(echo "$CONTRIB_AUTH" | sed -n 1p); CONTRIB_ASK=$(echo "$CONTRIB_AUTH" | sed -n 2p); CONTRIB_STATUS=$(echo "$CONTRIB_AUTH" | sed -n 3p)
# Through the REST API, as the block editor does it: once per change.
ADMIN_REST=$(echo "$ADMIN_AUTH" | sed -n 4p)
rest() { fetch_with "" "/?rest_route=$1" -X POST -H "$ADMIN_COOKIE" -H "X-WP-Nonce: $ADMIN_REST" -H 'Content-Type: application/json' --data "$2" -o /dev/null -w '%{http_code}'; }
VIA_REST=$(wp post create --post_title='Via REST' --post_status=draft --post_author=1 --porcelain)
fresh
check "REST: publishing a draft works"                 equals "$(rest "/wp/v2/posts/$VIA_REST" '{"status":"publish"}')" 200
check "REST: control: it is published"                 equals "$(wp post get "$VIA_REST" --field=post_status)" publish
check "REST: it asks"                                  asked
check "REST: once"                                     equals "$(requests_written)" 1
REST_CAT=$(wp term create category 'Via REST' --porcelain)
fresh
check "REST: renaming a category works"                equals "$(rest "/wp/v2/categories/$REST_CAT" '{"name":"Renamed via REST"}')" 200
check "REST: it asks, once"                            equals "$(requests_written)" 1
check "REST: naming the term"                          contains "$(cat "$REQ" 2>/dev/null)" " term $REST_CAT"
wp term delete category "$REST_CAT" >/dev/null
fresh   # nothing waiting from here on, so the status shows
FRONT=$(fetch_with "" / -H "$COOKIE")
check "front end, logged in: the node is there"        contains "$FRONT" "id='wp-admin-bar-offprint'"
check "front end: the status HTML is escaped"          contains "$FRONT" '&lt;script&gt;alert(&quot;m&quot;)&lt;/script&gt;'
check "front end: no raw script from the status"       lacks "$FRONT" '<script>alert("m")'
check "front end: no raw img from the status"          lacks "$FRONT" '<img src=x'
check "front end: the style is there"                  contains "$FRONT" 'offprint-admin-bar-inline-css'
check "front end: the script is there"                 contains "$FRONT" 'offprint-admin-bar-js-after'
check "front end: after its config"                    contains "$FRONT" 'window.offprintAdminBar = {'
check "front end: the script is the plugin's admin-bar.js" contains "$FRONT" "}( window.offprintAdminBar ) );"
check "front end, logged out: none of it"              lacks "$(fetch_with "" /)" "offprint"
check "wp-admin: the node is there too" \
  contains "$(fetch_with "" /wp-admin/ -H "$ADMIN_COOKIE")" "id='wp-admin-bar-offprint'"
check "export mode with a cookie: no node, no script"  lacks "$(fetch / -H "$COOKIE")" "offprint"
AJAX="/wp-admin/admin-ajax.php?action=offprint_status"
check "status action: refuses a logged-out request"    equals "$(fetch_with "" "$AJAX&nonce=$ADMIN_STATUS" -w ' %{http_code}')" "0 400"
check "status action: refuses a wrong nonce"           equals "$(fetch_with "" "$AJAX&nonce=wrong" -H "$ADMIN_COOKIE" -w ' %{http_code}')" "-1 403"
check "status action: refuses a user who can't publish" \
  equals "$(fetch_with "" "$AJAX&nonce=$CONTRIB_STATUS" -H "$CONTRIB_COOKIE" -o /dev/null -w '%{http_code}')" 403
JSON=$(fetch_with "" "$AJAX&nonce=$ADMIN_STATUS" -H "$ADMIN_COOKIE")
json() { php -r '$j = json_decode( stream_get_contents( STDIN ), true ); $v = $j["data"][ $argv[1] ] ?? null; echo is_array( $v ) ? implode( "|", $v ) : var_export( $v, true );' "$1" <<<"$JSON"; }
check "status action: the title"                       equals "$(json title)" "'Publish failed'"
check "status action: running"                         equals "$(json running)" false
check "status action: the lines, as text" \
  equals "$(json lines)" '<script>alert("m")</script>|<img src=x onerror=alert(1)>'
check "status action: no raw < in the JSON"            lacks "$JSON" "<"
fresh
POST=/wp-admin/admin-post.php
check "button: refuses a wrong nonce" \
  equals "$(fetch_with "" "$POST" -H "$ADMIN_COOKIE" --data "action=offprint_request&offprint_nonce=wrong" -o /dev/null -w '%{http_code}')" 403
check "button: a wrong nonce asks nothing"             not_asked
check "button: refuses a user who can't publish" \
  equals "$(fetch_with "" "$POST" -H "$CONTRIB_COOKIE" --data "action=offprint_request&offprint_nonce=$CONTRIB_ASK" -o /dev/null -w '%{http_code}')" 403
check "button: that asks nothing either"               not_asked
check "button: asks, then goes back to the page it was on" \
  equals "$(fetch_with "" "$POST" -H "$ADMIN_COOKIE" -H "Referer: https://$LOCAL/wp-admin/edit.php" \
    --data "action=offprint_request&offprint_nonce=$ADMIN_ASK" -o /dev/null -w '%{http_code} %{redirect_url}')" "302 https://$LOCAL/wp-admin/edit.php"
check "button: the request says button"                contains "$(cat "$REQ" 2>/dev/null)" "Z button"

# When the folder isn't there or can't be written, say so; never a PHP warning.
dc exec -T wordpress sh -c 'mkdir -p /var/www/publish-ro && chmod 755 /var/www/publish-ro'
BAR=$(bar /var/www/publish-ro)
check "a folder WordPress can't write: Can't ask"      equals "$(field title "$BAR")" "Can't ask for a publish"
check "a folder WordPress can't write: says which"     contains "$(field line "$BAR")" "/var/www/publish-ro"
BAR=$(bar /var/www/publish-missing)
check "no folder: Can't ask"                           equals "$(field title "$BAR")" "Can't ask for a publish"
check "no folder: says to recreate the container"      contains "$BAR" "offprint compose up -d"
fresh; OUT=$(publish_php request /var/www/publish-missing button)
check "asking with no folder: no PHP warning, no fatal" equals "$OUT" "done"
check "asking with no folder: writes nothing"          not_asked
BAR=$(bar)
check "with the folder back, the failed request is still shown" equals "$(field title "$BAR")" "Last request didn't reach the Mac"
check "and says to ask again"                          contains "$(field line "$BAR" | head -1)" "Use Publish Site to ask again"
status_is live false -5
check "a publish that started since then covers it"   equals "$(field title "$(bar)")" "Live · $(site_time 'g:i a' "$AT")"
status_is failed false 600 "An old failure"
OUT=$(publish_php request /var/www/publish-ro button)
check "asking where it can't write: no PHP warning"    equals "$OUT" "done"
wp eval 'Offprint\Request::request( "button" );' >/dev/null
check "a request that works clears it"                 equals "$(field title "$(bar)")" "Publish requested…"
check "nothing was made in this repo (var/, wp-content/, local/ at its root, in tests/fixtures/ or in templates/)" \
  equals "$(repo_writes)" "$REPO_WRITES_BEFORE"

# --- wp offprint export ---------------------------------------------------------------------------
# What the export must find by itself: a second page of posts, a category, a page with forms.
# Content gets an author, as real posts have (WP-CLI would leave it 0, and a classic theme then
# links to an author archive at /author/ that doesn't exist).
wp post generate --count=12 --post_status=publish --post_author=1 >/dev/null
wp term create category Notes --slug=notes >/dev/null
wp post term set "$HELLO_ID" category notes >/dev/null
# A post whose address changed: WordPress redirects the old one, so the export saves it there too.
MOVED_ID=$(wp post create --post_title=Moved --post_name=before --post_status=publish --post_author=1 --porcelain)
wp post update "$MOVED_ID" --post_name=after >/dev/null
# Find also links to a post without its trailing slash (a redirect to the same file) and to the
# old address, and has a form of its own besides the search. (Made by the admin, whose content
# may hold a <form>.)
wp post create --user=e2e-admin --post_type=page --post_title=Find --post_name=find --post_status=publish \
  --post_content='<!-- wp:search {"label":"Search","buttonText":"Search"} /-->
<p><a href="/hello-static">no slash</a> <a href="/before/">old address</a></p>
<form action="/find/results/" method="post"><button>Go</button></form>' >/dev/null
# The default Sample Page links to the dashboard, which no static page can. (The export warns about
# it, as the "Bad link" page below shows; this keeps the every-link-has-a-file check meaningful.)
wp post delete "$(wp post list --post_type=page --name=sample-page --field=ID)" --force >/dev/null
# An image's attachment page: WordPress redirects it to the image itself.
ATTACHMENT_PAGE=$(wp eval "echo get_attachment_link($IN_POST_ID);")
ATTACHMENT_PUBLIC="$PUBLIC${ATTACHMENT_PAGE#"https://$LOCAL"}"
IN_POST_PUBLIC="$PUBLIC${IN_POST_URL#"https://$LOCAL"}"

# in_order TEXT: warnings, then errors, then the summary as the last line, and nothing else.
in_order() {
  printf '%s\n' "$1" | awk '
    { t = /^Warning: / ? 1 : /^Error: / ? 2 : /^Exported [0-9]+ files, [0-9]+ bytes\.$/ ? 3 : 9
      if (t == 9 || t < last || last == 3) bad = 1
      last = t }
    END { exit (bad || last != 3) }'
}
# links_in DIR: tests/e2e-links.php on an export, run by the container's PHP.
links_in() { dc exec -T wordpress php -- "/var/www/export/$1" "$PUBLIC" <tests/e2e-links.php 2>&1; }

# export_block THEME TEXT_404: activates THEME, then exports and checks the result.
export_block() {
  local theme=$1 text_404=$2 out="$E2E_EXPORT/$1" installed links links_status ids
  if ! installed=$(wp theme install "$theme" --activate 2>&1) || ! equals "$(wp option get stylesheet)" "$theme"; then
    FAILED=$((FAILED + 1))
    echo "FAIL - $theme could not be installed and activated (can the container reach wordpress.org?)"
    echo "$installed" | sed 's/^/    /'
    return
  fi
  echo "# $theme"

  run_export "$theme"
  echo "$EXPORT_OUT" | sed 's/^/    /'
  check "$theme: export exits 0"                         equals "$EXPORT_STATUS" 0
  check "$theme: warnings, errors, then the summary, all on stdout" in_order "$EXPORT_OUT"
  check "$theme: nothing on stderr"                      equals "$EXPORT_ERR" ""
  for file in index.html hello-static/index.html page/2/index.html category/notes/index.html \
    feed/index.xml 404.html robots.txt wp-sitemap.xml; do
    check "$theme: $file exists and is not empty"        test -s "$out/$file"
  done
  check "$theme: 404.html has the theme's 404 text"      grep -q "$text_404" "$out/404.html"
  check "$theme: in-post.png is exported"                test -n "$(found_in "$out/wp-content/uploads" in-post.png)"
  check "$theme: control: draft-only.png is in uploads"  test -n "$(found_in "$E2E_WP_CONTENT/uploads" draft-only.png)"
  check "$theme: draft-only.png is nowhere in the export" not_found_in "$out" 'draft-only*'
  check "$theme: no file says $LOCAL"                  never_says "$out" "$LOCAL_RE"
  check "$theme: search is off unless asked for: no file of search's" test ! -e "$out/search"
  check "$theme: warns that /find/ has a form" \
    contains "$EXPORT_OUT" "Warning: a form posting to $PUBLIC/find/results/ is on 1 page, first seen on $PUBLIC/find/; it won't work on the static site"
  check "$theme: the search form, however many pages have it, is one warning" \
    equals "$(printf '%s\n' "$EXPORT_OUT" | grep -c "^Warning: a form posting to $PUBLIC/ is on ")" 1
  check "$theme: control: the moved post is at its new address" grep -q Moved "$out/after/index.html"
  check "$theme: its old address holds the same page"    cmp -s "$out/before/index.html" "$out/after/index.html"

  # In place of clicking through the site: every address a page or stylesheet uses is there.
  links=$(links_in "$theme")
  links_status=$?
  check "$theme: every same-site address in every page and stylesheet has a file" equals "$links_status" 0
  check "$theme: the link check looked at addresses"     test "$(echo "$links" | sed -n 's/^checked //p')" -gt 50
  { echo "$links" | grep -v '^checked ' | head -20; echo "$links" | tail -1; } | sed 's/^/    link check: /'
  rm -f "$(found_in "$out/wp-content/uploads" in-post.png)"
  check "$theme: control: the link check sees a missing file" contains "$(links_in "$theme")" "in-post.png"

  # A broken link, a redirect to another site, a compressed response, an image linked to its
  # attachment page, a refused link on two pages, and a page that says the local host.
  ids="$(wp post create --post_type=page --post_title='Bad link' --post_name=bad-link --post_status=publish \
    --post_author=1 --porcelain --post_content="<p><a href=\"/no-such-page/\">gone</a> <a href=\"/wp-login.php\">log in</a>
<a href=\"/e2e-offsite\">away</a> <a href=\"/e2e-gzip\">zipped</a></p>
<p><a href=\"$ATTACHMENT_PAGE\"><img src=\"$IN_POST_URL\" alt=\"\"></a></p>")"
  ids="$ids $(wp post create --post_type=page --post_title=Leak --post_name=leak --post_status=publish \
    --post_author=1 --porcelain --post_content="<p>Written on $LOCAL. <a href=\"/wp-login.php\">log in</a></p>")"
  run_export "$theme-bad"
  echo "$EXPORT_OUT" | grep -v '^Warning: a form posting' | sed 's/^/    /'
  check "$theme: a broken link fails the export"         equals "$EXPORT_STATUS" 1
  check "$theme: failing, it is still warnings, errors, then the summary" in_order "$EXPORT_OUT"
  check "$theme: failing, nothing on stderr"             equals "$EXPORT_ERR" ""
  check "$theme: the error names the address and the page linking to it" \
    contains "$EXPORT_OUT" "Error: $PUBLIC/no-such-page/ answered 404 (linked from $PUBLIC/bad-link/)"
  check "$theme: a redirect to another site is an error naming the page linking to it" \
    contains "$EXPORT_OUT" "Error: $PUBLIC/e2e-offsite redirects to https://example.com/, which is not exported (linked from $PUBLIC/bad-link/)"
  check "$theme: a page that says $LOCAL is an error"  contains "$EXPORT_OUT" "Error: $PUBLIC/leak/ contains $LOCAL"
  check "$theme: a compressed response is an error" \
    contains "$EXPORT_OUT" "Error: $PUBLIC/e2e-gzip could not be fetched: it came back compressed (Content-Encoding: gzip)"
  check "$theme: an attachment page that redirects to its image is a warning" \
    contains "$EXPORT_OUT" "Warning: $ATTACHMENT_PUBLIC redirects to the file $IN_POST_PUBLIC; links to it will not work on the static site (first seen on $PUBLIC/bad-link/)"
  check "$theme: the image is exported"                  test -n "$(found_in "$E2E_EXPORT/$theme-bad/wp-content/uploads" in-post.png)"
  check "$theme: the attachment page is not"             test ! -e "$E2E_EXPORT/$theme-bad${ATTACHMENT_PAGE#"https://$LOCAL"}"
  check "$theme: one warning for a refused address on two pages" \
    equals "$(echo "$EXPORT_OUT" | grep -c "^Warning: .*$PUBLIC/wp-login\.php")" 1
  check "$theme: which names the address and counts the pages" \
    contains "$EXPORT_OUT" "links to $PUBLIC/wp-login.php, which is not exported (2 pages in all)"
  # shellcheck disable=SC2086 # two IDs
  wp post delete $ids --force >/dev/null
}

export_block twentytwentyone 'Nothing here'
run_export twentytwentyone
check "the export refuses a folder that is not empty"    equals "$EXPORT_STATUS" 1
check "and says why"                                     contains "$EXPORT_OUT" "is not empty"
check "and leaves what was there"                        test -s "$E2E_EXPORT/twentytwentyone/index.html"
# With sitemaps off (as "Discourage search engines" turns them off) it says what that costs.
wp option update blog_public 0 >/dev/null
run_export no-sitemaps
check "sitemaps off: the export still works"             equals "$EXPORT_STATUS" 0
check "sitemaps off: it warns that only linked pages are exported" \
  contains "$EXPORT_OUT" "Warning: Sitemaps are off, so only pages reachable by links"
check "sitemaps off: once"                               equals "$(printf '%s\n' "$EXPORT_OUT" | grep -c '^Warning: Sitemaps are off')" 1
# robots.txt still names WordPress's sitemap, which is a 404 now: a warning, not an error.
check "sitemaps off: robots.txt naming the sitemap that isn't there is a warning" \
  contains "$EXPORT_OUT" "Warning: robots.txt names the sitemap $PUBLIC/wp-sitemap.xml, which could not be exported: it answered 404"
check "sitemaps off: no sitemap"                         test ! -e "$E2E_EXPORT/no-sitemaps/wp-sitemap.xml"
check "sitemaps off: control: the home page is there"    test -s "$E2E_EXPORT/no-sitemaps/index.html"
wp option update blog_public 1 >/dev/null
export_block twentytwentyfive 'Page not found'

# --- the cloudflare-workers adapter, on a real export ------------------------------------------
# A fresh export (the theme's own above had a file removed on purpose), copied, with adapter_prepare's files for
# cloudflare-workers written into the copy, then bin/check-site on it with that adapter's names and limits, as a
# publish runs it (check_site_as_published, in tests/e2e-setup.sh).
run_export cf-check
check "cloudflare-workers: a fresh export for it"        equals "$EXPORT_STATUS" 0
CF_COPY="$WORK/cf-check"
check_site_as_published "$E2E_EXPORT/cf-check" "$CF_COPY"
CF_STATUS=$?
CF_OUT=$CHECK_OUT
[ "$CF_STATUS" = 0 ] || printf '%s\n' "$CF_OUT" | head -20 | sed 's/^/    cloudflare-workers check: /'
check "cloudflare-workers: a real export, its _headers and _redirects in place, passes bin/check-site with its names and limits" \
  equals "$CF_STATUS" 0
check "cloudflare-workers: its _redirects is in the copy" grep -qx '/feed/ /feed/index.xml 200' "$CF_COPY/_redirects"
check "cloudflare-workers: its _headers is in the copy"  grep -q 'Cache-Control: no-store' "$CF_COPY/_headers"

# --- search: the slug kept free, and the search page's versions (wp offprint search-probe) ------------------------
# The slug search is kept free at the top of the site's addresses, as WordPress keeps feed: a page, a post or an
# attachment made "Search" becomes search-2; a child page keeps it. In export mode, and only while a run exists (the
# option offprint_search_run, which the probe writes and deletes), /search/ is the theme's search page for a search of
# no words, finding nothing, and /search/shell/NAME.html each version of it for the run's stand-in words. The probe
# writes them, and the Mac's reading (lib/search.php, PHP 8.4 here) must find them readable, for a block theme and a
# classic one. A page or route of WordPress's own at /search/ is a 409, which the probe reports.
SR_ID=$(wp post create --post_type=page --post_title=Search --post_status=publish --post_author=1 --porcelain)
check "search: a new page titled Search gets the slug search-2" equals "$(wp post get "$SR_ID" --field=post_name)" search-2
wp post delete "$SR_ID" --force >/dev/null
SR_ID=$(wp post create --post_title=Search --post_status=publish --post_author=1 --porcelain)
check "search: ... and a new post titled Search too" equals "$(wp post get "$SR_ID" --field=post_name)" search-2
wp post delete "$SR_ID" --force >/dev/null
SR_ID=$(wp media import /tmp/in-post.png --title=Search --porcelain)
check "search: ... and an image titled Search too" equals "$(wp post get "$SR_ID" --field=post_name)" search-2
wp post delete "$SR_ID" --force >/dev/null
SR_PARENT=$(wp post list --post_type=page --name=find --field=ID)
SR_ID=$(wp post create --post_type=page --post_title=Search --post_parent="$SR_PARENT" --post_status=publish --post_author=1 --porcelain)
check "search: a child page titled Search keeps the slug search (it is at /find/search/)" equals "$(wp post get "$SR_ID" --field=post_name)" search
wp post delete "$SR_ID" --force >/dev/null
# A block theme's own search template, edited, is a wp_template slugged search: WordPress's own slug rule for templates
# (pre_wp_unique_post_slug) answers before the bad-slug filters, so it keeps its slug, and the theme its edit.
SR_ID=$(wp post create --post_type=wp_template --post_title=Search --post_name=search --post_status=publish --porcelain)
check "search: a template slugged search keeps it"      equals "$(wp post get "$SR_ID" --field=post_name)" search
wp post delete "$SR_ID" --force >/dev/null

# sr_probe NAME: wp offprint search-probe into NAME in the export mount; sets SR_OUT (stdout and stderr), SR_STATUS
# and SR_DIR (the folder, as the Mac sees it).
sr_probe() {
  SR_OUT=$(wp offprint search-probe --out="/var/www/export/$1" 2>&1)
  SR_STATUS=$?
  SR_DIR="$E2E_EXPORT/$1"
}
# sr_readable DIR: the Mac's reading of a probe's folder (lib/search.php): "on", or "off: " and why.
sr_readable() {
  php -r 'require $argv[1] . "/lib/html.php"; require $argv[1] . "/lib/search.php";
    $r = offprint_search_readable($argv[2]); echo $r["on"] ? "on" : "off: " . $r["why"];' "$PWD" "$1"
}
# sr_json FILE EXPR: EXPR (PHP, of $j, the file's JSON) printed.
sr_json() { php -r '$j = json_decode(file_get_contents($argv[1]), true, 8, JSON_THROW_ON_ERROR); echo '"$2"';' "$1"; }
# sr_marks FILE: the ids the file's results are marked with, in order, space-separated.
sr_marks() { grep -o 'offprint-search-result-[0-9]*' "$1" | sed 's/^offprint-search-result-//' | paste -sd' ' -; }
# sr_run_on: a run as the probe writes it, with the token SR_TOKEN, for the requests below; sr_run_off removes it.
SR_TOKEN=0123456789abcdef01234567
sr_run_on() {
  wp eval '$s = Offprint\Search_Text::plural_table(Offprint\Search::plural_form_of());
    add_option(Offprint\Search::OPTION, array("token" => "'"$SR_TOKEN"'", "numbers" => $s["numbers"], "table" => $s["table"],
      "thousands" => ",", "results" => Offprint\Search::stand_ins(2)), "", false);' >/dev/null
}
sr_run_off() { wp option delete offprint_search_run >/dev/null 2>&1; }
sr_no_run() { [ -z "$(wp db query "SELECT option_name FROM wp_options WHERE option_name='offprint_search_run'" --skip-column-names)" ]; }
SR_NOSCRIPT='<noscript><p class="offprint-search-noscript">Search needs JavaScript, which is turned off in your browser.</p></noscript>'
# Search's script, a module, on the search page and every version of it alike.
SR_MAIN="<script type=\"module\" src=\"$PUBLIC/wp-content/mu-plugins/offprint/search/main.js\"></script>"
# sr_once FILE: how many times FILE loads search's script (as SR_MAIN, exactly), and how many times it names main.js
sr_once() { printf '%s %s' "$(grep -oF "$SR_MAIN" "$1" | wc -l | tr -d ' ')" "$(grep -o 'search/main\.js' "$1" | wc -l | tr -d ' ')"; }

# A page of WordPress's own at /search/, made before the slug was reserved (written into the database: the filter
# would make it search-2).
SR_CLASH=$(wp post create --post_type=page --post_title='Old search' --post_status=publish --post_author=1 --porcelain \
  --post_content='<!-- wp:paragraph --><p>OLD-SEARCH-PAGE</p><!-- /wp:paragraph -->')
wp db query "UPDATE wp_posts SET post_name='search' WHERE ID=$SR_CLASH" >/dev/null
wp cache flush >/dev/null
check "search: control: without the export header, /search/ is that page" contains "$(fetch_with "" /search/)" OLD-SEARCH-PAGE
sr_probe probe-clash
check "search: a page of WordPress's own at /search/ fails the probe" equals "$SR_STATUS" 1
check "search: ... saying which, and what to do" \
  contains "$SR_OUT" "Error: $PUBLIC/search/ is an address of WordPress's own (a page or a route), and Offprint's search page needs it; rename it."
check "search: ... and the run is deleted after it"      sr_no_run
check "search: ... and no probe.json is written"         test ! -e "$SR_DIR/probe.json"
sr_run_on
check "search: export mode answers /search/ with 409 while the page is there" equals "$(status_of "$SECRET" /search/)" 409
check "search: ... and is not the page"                  lacks "$(fetch /search/)" OLD-SEARCH-PAGE
check "search: ... the versions are no clash: 200"       equals "$(status_of "$SECRET" /search/shell/none.html)" 200
wp post delete "$SR_CLASH" --force >/dev/null
check "search: with the page gone, /search/ is 200"      equals "$(status_of "$SECRET" /search/)" 200
# A route of a plugin's at /search/: to a page, a clash; to WordPress's own search, none.
SR_ROUTED=$(wp post create --post_type=page --post_title='Routed' --post_name=routed --post_status=publish --post_author=1 --porcelain)
wp option update e2e_search_route "page_id=$SR_ROUTED" >/dev/null
wp rewrite flush >/dev/null
check "search: a route to a page at /search/ is a 409"   equals "$(status_of "$SECRET" /search/)" 409
wp option update e2e_search_route "s=" >/dev/null
wp rewrite flush >/dev/null
check "search: a route to WordPress's own search at /search/ is no clash: 200" equals "$(status_of "$SECRET" /search/)" 200
wp option delete e2e_search_route >/dev/null
wp rewrite flush >/dev/null
wp post delete "$SR_ROUTED" --force >/dev/null

# What export mode answers, while a run exists, and what it doesn't.
SR_EMPTY=$(fetch /search/)
SR_NONE=$(fetch /search/shell/none.html)
SR_FORM=$(fetch /search/shell/form-1.html)
check "search: /search/ has the line for a browser that runs no script" contains "$SR_EMPTY" "$SR_NOSCRIPT"
check "search: ... and no result"                        lacks "$SR_EMPTY" offprint-search-result
check "search: ... and no words"                         lacks "$SR_EMPTY" "$SR_TOKEN"
check "search: ... and is the search page"               sh -c 'printf "%s" "$1" | grep -Eq "<body[^>]* class=\"([^\"]* )?search( [^\"]*)?\""' _ "$SR_EMPTY"
check "search: a version has the same line"              contains "$SR_FORM" "$SR_NOSCRIPT"
check "search: /search/ loads search's script, once" equals "$(printf '%s' "$SR_EMPTY" | grep -oF "$SR_MAIN" | wc -l | tr -d ' ')" 1
check "search: ... and each version the same tag, once"    equals "$(printf '%s\n%s\n' "$SR_NONE" "$SR_FORM" | grep -oF "$SR_MAIN" | wc -l | tr -d ' ')" 2
check "search: ... after the line, as on the search page"  sh -c 'for p in "$1" "$2"; do printf "%s" "$p" | tr -d "\n" | grep -qF "$3$4" || exit 1; done' _ "$SR_EMPTY" "$SR_FORM" "$SR_NOSCRIPT" "$SR_MAIN"
check "search: ... once"                                 equals "$(printf '%s' "$SR_FORM" | grep -o 'offprint-search-noscript' | wc -l | tr -d ' ')" 1
check "search: the none version holds the words, and no result" sh -c 'printf "%s" "$1" | grep -q "$2" && ! printf "%s" "$1" | grep -q offprint-search-result' _ "$SR_NONE" "$SR_TOKEN"
check "search: the form-1 version holds the words, and results" sh -c 'printf "%s" "$1" | grep -q "$2" && printf "%s" "$1" | grep -q offprint-search-result-' _ "$SR_FORM" "$SR_TOKEN"
check "search: a version the run has no shell for is not the search page" lacks "$(fetch /search/shell/form-0.html)" "$SR_NOSCRIPT"
check "search: /search/ with a query of its own is not the search page" lacks "$(fetch '/search/?s=x')" "$SR_NOSCRIPT"
# while a run exists, an address under /search/ is search's or a 404, never WordPress's own search for words read
# from the address (search/(.+)/?$), which a link there would have the export save where a file of search's goes.
for sr_path in /search/shell/form-0.html '/search/?s=x' /search/hello/ /search/index.json /search/batch/1.html /search/more.html /search/texts/1.json; do
  check "search: while a run exists, $sr_path, none of its files yet, is a 404" equals "$(status_of "$SECRET" "$sr_path")" 404
done
check "search: control: without the export header, /search/hello/ is WordPress's own search" equals "$(status_of "" /search/hello/)" 200
check "search: without the export header, /search/ has none of it" lacks "$(fetch_with "" /search/)" "$SR_NOSCRIPT"
check "search: ... nor its script"                       lacks "$(fetch_with "" /search/)$(fetch_with "" /search/shell/form-1.html)" 'search/main.js'
check "search: no other page loads search's script, with the run" lacks "$(fetch /hello-static/)$(fetch /)" 'search/main.js'
check "search: ... nor a version"                        lacks "$(fetch_with "" /search/shell/form-1.html)" offprint-search-result
check "search: ... nor its line"                         lacks "$(fetch_with "" /search/shell/form-1.html)" "$SR_NOSCRIPT"
check "search: ... nor any other page with the header"   lacks "$(fetch /hello-static/)" "$SR_NOSCRIPT"
sr_run_off
check "search: with the header and no run, a version is none of it" lacks "$(fetch /search/shell/form-1.html)" offprint-search-result
check "search: ... nor its line"                         lacks "$(fetch /search/shell/form-1.html)" "$SR_NOSCRIPT"
check "search: ... nor /search/"                         lacks "$(fetch /search/)" "$SR_NOSCRIPT"
check "search: ... nor its script"                       lacks "$(fetch /search/)$(fetch /search/shell/form-1.html)" 'search/main.js'

# The probe, on the block theme. The newest post has a password, so it is no result (WordPress's search for a visitor
# leaves it out), nor is the draft or the private post.
SR_LOCKED=$(wp post create --post_title='Locked' --post_password=secret --post_status=publish --post_author=1 --porcelain)
sr_probe probe-twentytwentyfive
printf '%s\n' "$SR_OUT" | sed 's/^/    /'
check "search, twentytwentyfive: the probe exits 0"      equals "$SR_STATUS" 0
for f in index.html shell/none.html shell/count-1.html shell/form-1.html probe.json; do
  check "search, twentytwentyfive: $f is written"        test -s "$SR_DIR/$f"
done
check "search, twentytwentyfive: and nothing else"       equals "$(cd "$SR_DIR" && find . -type f | sort | paste -sd' ' -)" \
  "./index.html ./probe.json ./shell/count-1.html ./shell/form-1.html ./shell/none.html"
check "search, twentytwentyfive: probe.json has exactly the token, numbers, table and thousands" \
  equals "$(sr_json "$SR_DIR/probe.json" 'implode(",", array_keys($j))')" "token,numbers,table,thousands"
check "search, twentytwentyfive: ... English's: none, count-1, then form-1, whose stand-in is 987654321" \
  equals "$(sr_json "$SR_DIR/probe.json" 'json_encode([$j["numbers"], array_count_values($j["table"]), $j["thousands"]])')" \
  '[{"form-1":987654321},{"none":1,"count-1":1,"form-1":198},","]'
SR_T=$(sr_json "$SR_DIR/probe.json" '$j["token"]')
check "search, twentytwentyfive: the token is 24 hex characters, fresh" sh -c 'printf "%s" "$1" | grep -Eqx "[0-9a-f]{24}" && [ "$1" != "$2" ]' _ "$SR_T" "$SR_TOKEN"
for f in none count-1 form-1; do
  check "search, twentytwentyfive: shell/$f.html holds the token" grep -q "$SR_T" "$SR_DIR/shell/$f.html"
  check "search, twentytwentyfive: ... and the line, as /search/ has it" grep -qF "$SR_NOSCRIPT" "$SR_DIR/shell/$f.html"
done
check "search, twentytwentyfive: index.html has the line" grep -qF "$SR_NOSCRIPT" "$SR_DIR/index.html"
for f in index.html shell/none.html shell/count-1.html shell/form-1.html; do
  check "search, twentytwentyfive: $f loads search's script, once, the same tag" equals "$(sr_once "$SR_DIR/$f")" "1 1"
done
check "search, twentytwentyfive: ... and neither the token nor a result" \
  sh -c '! grep -q "$1" "$2" && ! grep -q offprint-search-result "$2"' _ "$SR_T" "$SR_DIR/index.html"
check "search, twentytwentyfive: shell/none.html shows no result" sh -c '! grep -q offprint-search-result "$1"' _ "$SR_DIR/shell/none.html"
SR_MARKS=$(sr_marks "$SR_DIR/shell/form-1.html")
echo "    marked: $SR_MARKS"
check "search, twentytwentyfive: shell/form-1.html shows two results, marked" equals "$(echo "$SR_MARKS" | wc -w | tr -d ' ')" 2
check "search, twentytwentyfive: ... the same two in shell/count-1.html" equals "$(sr_marks "$SR_DIR/shell/count-1.html")" "$SR_MARKS"
check "search, twentytwentyfive: ... neither the post with a password, the private post nor the draft" \
  sh -c 'for id in $1; do case " $2 " in *" $id "*) exit 1 ;; esac; done' _ "$SR_LOCKED $PRIVATE_ID $DRAFT_ID" "$SR_MARKS"
SR_STATUSES=""; for id in $SR_MARKS; do SR_STATUSES="$SR_STATUSES $(wp post get "$id" --field=post_status 2>/dev/null)"; done
check "search, twentytwentyfive: ... each a published post" equals "$SR_STATUSES" " publish publish"
check "search, twentytwentyfive: no file says $LOCAL"   never_says "$SR_DIR" "$LOCAL_RE"
check "search, twentytwentyfive: the run is deleted after it" sr_no_run
SR_READ=$(sr_readable "$SR_DIR")
check "search, twentytwentyfive: the Mac reads the probe as readable ($SR_READ)" equals "$SR_READ" on
sr_probe probe-twentytwentyfive
check "search: the probe refuses a folder that is not empty" equals "$SR_STATUS" 1
check "search: ... saying so"                            contains "$SR_OUT" "is not empty"
wp post delete "$SR_LOCKED" --force >/dev/null

# The probe, on a classic theme (installed by export_block above).
wp theme activate twentytwentyone >/dev/null
sr_probe probe-twentytwentyone
printf '%s\n' "$SR_OUT" | sed 's/^/    /'
check "search, twentytwentyone: the probe exits 0"       equals "$SR_STATUS" 0
check "search, twentytwentyone: shell/form-1.html shows two results, marked" \
  equals "$(sr_marks "$SR_DIR/shell/form-1.html" | wc -w | tr -d ' ')" 2
check "search, twentytwentyone: ... and the theme's count of them is the stand-in" grep -q 987654321 "$SR_DIR/shell/form-1.html"
check "search, twentytwentyone: shell/count-1.html counts 1" grep -q 'We found 1 result' "$SR_DIR/shell/count-1.html"
check "search, twentytwentyone: no page shows a link to a second page of results" \
  sh -c '! grep -lq "/page/2/" "$1"/index.html "$1"/shell/*.html' _ "$SR_DIR"
SR_READ=$(sr_readable "$SR_DIR")
check "search, twentytwentyone: the Mac reads the probe as readable ($SR_READ)" equals "$SR_READ" on
# A plugin that makes a search's main query ask for ids: WordPress would count the posts itself after the stand-ins
# (FOUND_ROWS of some other query), unless the probe's main query asks for no count.
wp option update e2e_main_ids 1 >/dev/null
sr_probe probe-twentytwentyone-ids
check "search, twentytwentyone, a main query of ids: the probe exits 0" equals "$SR_STATUS" 0
check "search, twentytwentyone, a main query of ids: the count is still the stand-in" grep -q 'We found 987654321 results' "$SR_DIR/shell/form-1.html"
check "search, twentytwentyone, a main query of ids: ... and two results, marked" \
  equals "$(sr_marks "$SR_DIR/shell/form-1.html" | wc -w | tr -d ' ')" 2
wp option delete e2e_main_ids >/dev/null
# The probe's stand-in results are the newest posts whose search result can be shown: the two newest here each hold
# what search can't show (a frame, a script, written into a classic post's content), under a theme that shows a result's
# whole content. Either one standing in would put that into the results' version, and search would be off for the
# whole site, blamed on the theme; the export leaves such a post out instead, with a warning.
wp option update e2e_full_results 1 >/dev/null
SR_FRAMED=$(wp post create --user=e2e-admin --post_title='Framed' --post_status=publish --porcelain \
  --post_content='<p>Words.</p><iframe src="https://example.com/frame/"></iframe>')
SR_SCRIPTED=$(wp post create --user=e2e-admin --post_title='Scripted' --post_status=publish --porcelain \
  --post_content='<p>Words.</p><script>var scripted;</script>')
check "search, stand-ins: control: the two newest posts keep their frame and script" \
  sh -c 'printf "%s" "$1" | grep -q "<iframe" && printf "%s" "$2" | grep -q "<script"' _ \
  "$(wp post get "$SR_FRAMED" --field=post_content)" "$(wp post get "$SR_SCRIPTED" --field=post_content)"
check "search, stand-ins: control: ... and are the two newest" \
  equals "$(wp post list --post_type=post --post_status=publish --orderby=date --order=DESC --posts_per_page=2 --field=ID | sort | paste -sd' ' -)" \
  "$(printf '%s\n%s\n' "$SR_FRAMED" "$SR_SCRIPTED" | sort | paste -sd' ' -)"
sr_probe probe-stand-ins
check "search, stand-ins: the probe exits 0"            equals "$SR_STATUS" 0
SR_MARKS=$(sr_marks "$SR_DIR/shell/form-1.html")
check "search, stand-ins: shell/form-1.html shows two results, marked" equals "$(echo "$SR_MARKS" | wc -w | tr -d ' ')" 2
check "search, stand-ins: ... neither of them the post with a frame or the one with a script" \
  sh -c 'for id in $1; do case " $2 " in *" $id "*) exit 1 ;; esac; done' _ "$SR_FRAMED $SR_SCRIPTED" "$SR_MARKS"
check "search, stand-ins: ... and no frame or script of a post's in it" \
  sh -c '! grep -q "example.com/frame/" "$1" && ! grep -q "var scripted" "$1"' _ "$SR_DIR/shell/form-1.html"
SR_READ=$(sr_readable "$SR_DIR")
check "search, stand-ins: the Mac reads the theme as readable ($SR_READ)" equals "$SR_READ" on
check "search, stand-ins: the run is deleted after it" sr_no_run
wp post delete "$SR_FRAMED" "$SR_SCRIPTED" --force >/dev/null
wp option delete e2e_full_results >/dev/null
# When no published post's result can be shown, the probe can't judge the theme with one: it says so, writes nothing
# and exits 3 (search off, with that reason).
wp option update e2e_all_refused 1 >/dev/null
sr_probe probe-all-refused
check "search: no post's result can be shown: the probe exits 3" equals "$SR_STATUS" 3
check "search: ... saying why"                           equals "$SR_OUT" "No published post can be shown as a search result: each holds what search can't show."
check "search: ... and writes nothing"                   test ! -e "$SR_DIR"
check "search: ... nor leaves a run"                     sr_no_run
wp option delete e2e_all_refused >/dev/null
wp theme activate twentytwentyfive >/dev/null

# With no post to show as a result, the probe writes nothing and says why.
wp option update e2e_nothing_searchable 1 >/dev/null
sr_probe probe-nothing
check "search: with nothing searchable the probe exits 3" equals "$SR_STATUS" 3
check "search: ... saying why"                           equals "$SR_OUT" "No published post to show as a search result."
check "search: ... and writes nothing"                   test ! -e "$SR_DIR"
check "search: ... nor leaves a run"                     sr_no_run
wp option delete e2e_nothing_searchable >/dev/null

# When WordPress can't be asked for the site language's plural rule, the probe guesses none: it says so, writes nothing
# and exits 3 (search off, with that reason).
wp option update e2e_odd_translations 1 >/dev/null
sr_probe probe-odd
check "search: a plural rule WordPress can't be asked for: the probe exits 3" equals "$SR_STATUS" 3
check "search: ... saying why"                           equals "$SR_OUT" "The site language's plural rule can't be read."
check "search: ... and writes nothing"                   test ! -e "$SR_DIR"
check "search: ... nor leaves a run"                     sr_no_run
wp option delete e2e_odd_translations >/dev/null

# A probe that ends by exit() (or a fatal error) runs no finally: the run it wrote is still removed as the process ends.
wp option update e2e_probe_exits 1 >/dev/null
sr_probe probe-exits
check "search: a probe that exits while its run is written ends so (5)" equals "$SR_STATUS" 5
check "search: ... and leaves no run"                    sr_no_run
wp option delete e2e_probe_exits >/dev/null

# A site in a language of three plural forms (Russian, from wordpress.org): a shell for each form, none for a count;
# the thousands separator as the character WordPress prints (a no-break space), and still readable.
if wp language core install ru_RU >/dev/null 2>&1 && wp site switch-language ru_RU >/dev/null 2>&1; then
  sr_probe probe-ru
  check "search, ru_RU: the probe exits 0"               equals "$SR_STATUS" 0
  check "search, ru_RU: one version for each of the three forms, and none for a count" \
    equals "$(cd "$SR_DIR" && find shell -type f | sort | paste -sd' ' -)" "shell/form-0.html shell/form-1.html shell/form-2.html shell/none.html"
  check "search, ru_RU: counts 1, 2, 5, 21 and 111 take the forms 0, 1, 2, 0 and 2" \
    equals "$(sr_json "$SR_DIR/probe.json" 'implode(" ", [$j["table"][1], $j["table"][2], $j["table"][5], $j["table"][21], $j["table"][111]])')" \
    "form-0 form-1 form-2 form-0 form-2"
  check "search, ru_RU: each form's stand-in takes that form" \
    equals "$(sr_json "$SR_DIR/probe.json" 'json_encode($j["numbers"])')" '{"form-0":987654321,"form-1":987654302,"form-2":987654300}'
  check "search, ru_RU: the thousands separator is a no-break space, not its entity" \
    equals "$(sr_json "$SR_DIR/probe.json" 'bin2hex($j["thousands"])')" c2a0
  SR_READ=$(sr_readable "$SR_DIR")
  check "search, ru_RU: the Mac reads the probe as readable ($SR_READ)" equals "$SR_READ" on
else
  FAILED=$((FAILED + 1))
  echo "FAIL - search, ru_RU: the language could not be installed and switched to (can the container reach wordpress.org?)"
fi
wp site switch-language en_US >/dev/null 2>&1

# --- search: the export's search files (wp offprint export --search=on) -------------------------------------------
# With --search=on the export writes the run before it crawls (so export mode does search's work while it does), and once
# every page is exported, the search files, from the posts whose own page was exported only: /search/ and its versions
# (their stand-in results two of those posts), the index of those posts (each one's title, excerpt and content as its
# page shows them, exactly the index's keys), each batch of twenty of their results (newest first, then the higher id), and the button. The index passes the Mac's own check (lib/search.php) with the export's
# pages. A post with a
# password, a draft, a private post, an attachment, and a published post of a searchable type nothing links to are in
# neither the index nor a batch. --search=off (the default) makes none of it and removes a run left behind.
# se_export NAME SWITCH: wp offprint export --search=SWITCH into NAME; sets EXPORT_OUT, EXPORT_STATUS, EXPORT_ERR and SE
# (the folder, as the Mac sees it).
se_export() {
  EXPORT_OUT=$(wp offprint export --out="/var/www/export/$1" --search="$2" 2>"$WORK/export.stderr")
  EXPORT_STATUS=$?
  EXPORT_ERR=$(cat "$WORK/export.stderr")
  SE="$E2E_EXPORT/$1"
}
# se_problems DIR: what the Mac's check of the index (offprint_search_index_problems) finds, given the export's pages
# (each folder of DIR holding an index.html, as a site path).
se_problems() {
  php -r 'require $argv[1] . "/lib/html.php"; require $argv[1] . "/lib/search.php";
    $dir = $argv[2]; $pages = array();
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) {
      $rel = substr($f->getPathname(), strlen($dir));
      if (basename($rel) === "index.html") { $pages[] = substr($rel, 0, -strlen("index.html")); }
    }
    $json = @file_get_contents("$dir/search/index.json");
    echo $json === false ? "no index" : implode("; ", offprint_search_index_problems($json, $pages, 50000000));' "$PWD" "$1"
}
# se_ids DIR: the index's ids, in order, space-separated; se_batch_ids DIR N: those of batch N.
se_ids() { sr_json "$1/search/index.json" 'implode(" ", array_column($j["posts"], "id"))'; }
se_batch_ids() { sr_json "$1/search/index.json" 'implode(" ", array_column(array_filter($j["posts"], fn ($p) => $p["batch"] === '"$2"'), "id"))'; }
# se_post DIR ID FIELD: the index's FIELD of post ID.
se_post() { sr_json "$1/search/index.json" 'array_column($j["posts"], null, "id")['"$2"']["'"$3"'"] ?? "(none)"'; }
# se_none_of IDS MARKS: no id of IDS is among MARKS.
se_none_of() { for id in $1; do case " $2 " in *" $id "*) return 1 ;; esac; done; }
# se_inserted DIR [count]: each result marked in each batch, read as a browser builds it (both readings), held to the
# Mac's rules for what search's script inserts (offprint_search_inserted_problems): one line for each problem; with
# count, how many results were read.
se_inserted() {
  php -r 'require $argv[1] . "/lib/html.php"; require $argv[1] . "/lib/search.php";
    $n = 0; $out = array();
    foreach (glob($argv[2] . "/search/batch/*.html") as $f) {
      $r = offprint_html_readings((string) file_get_contents($f));
      foreach (array("plain", "scripting") as $k) {
        $doc = $r[$k]["doc"] ?? null;
        if (!$doc) { $out[] = basename($f) . ": no $k reading"; continue; }
        foreach (offprint_search_marked($doc->body, OFFPRINT_SEARCH_MARK) as $id => $el) {
          $n += $k === "plain" ? 1 : 0;
          foreach (offprint_search_inserted_problems($el) as $p) { $out[] = basename($f) . " post $id: $p"; }
        }
      }
    }
    echo ($argv[3] ?? "") === "count" ? $n : implode("; ", $out);' "$PWD" "$1" "${2:-}"
}
# se_checked LABEL [on|off]: the search check (bin/check-site-search.php, as bin/check-site runs it) on the last export
# (SE), told search is on (or off), as bin/publish tells bin/check-site: every file of search's held to what search's
# script trusts it to be, or none there. (Not the whole bin/check-site: this site's password-protected post prints
# WordPress's password form, to wp-login.php, which the address check refuses whatever search is.) Its refusals, not
# its warnings.
se_checked() {
  SE_LINES=$(CHECK_SITE_HOST="$SITE_PUBLIC_HOST" php "$TOOL/bin/check-site-search.php" "$SE" "$TOOL/plugin/offprint" "${2:-on}" 2>&1)
  SE_CHECK=$?
  SE_LINES=$(printf '%s\n' "$SE_LINES" | grep -v '^warning: ' | head -8 | paste -sd'|' -)
  check "$1 passes the search check, told search is ${2:-on} ($SE_LINES)" equals "$SE_CHECK|$SE_LINES" "0|"
}
# se_count DIR: how many posts the index holds (0 when there is no index to read).
se_count() { local n; n=$(sr_json "$1/search/index.json" 'count($j["posts"])' 2>/dev/null); case $n in '' | *[!0-9]*) echo 0 ;; *) echo "$n" ;; esac; }

# The reading of a result (Search::refused(), with WordPress's own HTML tag processor) refuses exactly what the Mac's
# check of what search's script inserts refuses (lib/search.php, read as a browser builds it), on the Mac's own cases.
cat >"$E2E_EXPORT/inserted.txt" <<'HTML'
<ul><li class="a"><a href="/p/" title="x">T</a><img src="/i.png" alt=""></li></ul><p>on the on</p>
<form role="search" method="get" action="/search/"><input type="search" name="s"><button>Go</button></form>
<form action="/search/"><input name="s"></form>
<FORM METHOD="GET" ACTION=" /search/ "><input name="s"></FORM>
<svg><circle><animate attributeName="r" values="1;2"/></circle></svg>
<a href="/javascript:x/">a</a><a href="https://example.com/?javascript:1">b</a><a href="#javascript:x">c</a>
<figure class="wp-block-embed"><div class="wp-block-embed__wrapper">https://video.example.com/watch/1</div></figure>
<template><script>x()</script><img src=x onerror=y()></template>
<svg><a><set attributeName="href" to="/x/"/></a></svg>
<svg><a><animate attributeName="xlink:href" values="/a/;/b/"/></a></svg>
<svg><a><animate attributeName="x" values="1;javascript:x()"/></a></svg>
<svg><animateMotion to="vbscript:x"/></svg>
<svg><animateTransform attributeName="HREF" to="/x/"/></svg>
<script>1</script>
<svg><script>1</script></svg>
<p onclick="x()">a</p>
<img src="/a.png" ONERROR="x()">
<svg onload="x()"></svg>
<p onfoo="x">a</p>
<iframe src="/a/"></iframe>
<object data="/a"></object>
<embed src="/a">
<base href="https://example.com/">
<meta http-equiv="refresh" content="0;url=/x/">
<meta name="referrer" content="unsafe-url">
<meta itemprop="name" content="x">
<div itemscope><meta itemprop="ratingValue" content="4"><meta content="2026-12-01" itemprop="datePublished"></div>
<META ITEMPROP="name" CONTENT="x">
<meta itemprop="name">
<meta charset="utf-8">
<meta itemprop="name" name="referrer" content="unsafe-url">
<meta itemprop="x" http-equiv="refresh" content="0;url=/x/">
<meta itemprop="x" charset="utf-8">
<meta itemprop="x" content="y" media="all">
<meta content="x">
<meta>
<a href="https://example.com/" referrerpolicy="unsafe-url">a</a>
<img src="https://example.com/i.png" REFERRERPOLICY="unsafe-url">
<form method="post" action="/search/"><input name="s"></form>
<form method="dialog" action="/search/"><input name="s"></form>
<form action="/other/"><input name="s"></form>
<form action="https://example.com/search/"><input name="s"></form>
<form><input name="s"></form>
<form action="/search/"><input name="q"></form>
<svg><foreignObject><form action="/other/"></form></foreignObject></svg>
<form action="/search/"><input name="s"><button formaction="/x/">a</button></form>
<a href="javascript:x()">a</a>
<a href="JaVaScRiPt:x()">a</a>
<a href="  java&#9;script:x()">a</a>
<a href="java&#10;script:x()">a</a>
<a href="&#1;javascript:x()">a</a>
<img src="vbscript:x">
<form action="javascript:x()"></form>
<svg><a xlink:href="javascript:x()"></a></svg>
<button formaction="javascript:x()">a</button>
<form action="/search/"><input name="s"><button formmethod="post">a</button></form>
<form action="/search/"><input name="s"><button formtarget="_blank">a</button></form>
<form action="/search/"><input name="s"><button formenctype="text/plain">a</button></form>
<input name="comment" form="commentform">
<form action="/search/"><input name="s" form="other"></form>
<svg><a><set attributeName=" href " to="/x/"/></a></svg>
<svg><a><animate attributeName="&#9;xlink:href&#10;" values="/a/;/b/"/></a></svg>
<form action="/search/"><input name="s"><button type="submit">Go</button></form>
HTML
SE_WP_VERDICTS=$(wp eval 'foreach (file("/var/www/export/inserted.txt", FILE_IGNORE_NEW_LINES) as $html) { echo Offprint\Search::refused($html) === "" ? "ok" : "refused", "\n"; }')
SE_MAC_VERDICTS=$(php -r 'require $argv[1] . "/lib/html.php"; require $argv[1] . "/lib/search.php";
  foreach (file($argv[2], FILE_IGNORE_NEW_LINES) as $html) {
    $doc = offprint_html_parse("<!doctype html><body><div id=\"offprint-part\">" . $html . "</div></body>");
    echo offprint_search_inserted_problems($doc->getElementById("offprint-part")) === array() ? "ok" : "refused", "\n";
  }' "$PWD" "$E2E_EXPORT/inserted.txt")
check "search export: the reading of a result refuses exactly what the Mac's check refuses, case by case" equals "$SE_WP_VERDICTS" "$SE_MAC_VERDICTS"
check "search export: control: it refuses some and passes some ($(printf '%s\n' "$SE_WP_VERDICTS" | sort | uniq -c | paste -sd' ' -))" \
  equals "$(printf '%s\n' "$SE_WP_VERDICTS" | sort -u | paste -sd' ' -)" "ok refused"
rm -f "$E2E_EXPORT/inserted.txt"

# Twenty-five posts of one date (so their order is their ids', newest first), for a second batch; a post shown other
# than it is stored (a block's entity, a comment in the markup, a shortcode, the rest after the more tag, a second page),
# with an excerpt of its own; and the ones never to be found.
SE_SAME_DATE=$(wp post generate --count=25 --post_status=publish --post_author=1 --post_date='2020-01-01 00:00:00' --format=ids)
SE_RENDERED=$(wp post create --post_title='Rendered post' --post_excerpt='An excerpt of its own' --post_status=publish --post_author=1 --porcelain \
  --post_content='<!-- wp:paragraph --><p>Shown words &amp; more</p><!-- /wp:paragraph --><!-- hiddencommentword -->
[caption id="se-1" width="100"]Caption words[/caption]
<!--more-->
<p>After the more tag</p>
<!--nextpage-->
<p>Second page words</p>')
SE_PLAIN=$(wp post create --post_title='Plain post' --post_status=publish --post_author=1 --porcelain \
  --post_content='<!-- wp:paragraph --><p>Words of a post with no excerpt of its own.</p><!-- /wp:paragraph -->')
# posts whose search result would carry what search's script may not insert. An embed (its iframe made by the
# provider), a hand-written iframe and a hand-written form, each in a block: found, the block not rendered in search's
# pages. A bare address on its own line of a classic post, which WordPress embeds: found, as the address. A script
# written into a classic post, outside any block: left out of the search, with a warning naming it. (Made by the
# admin, whose content may hold them.)
SE_EMBED=$(wp post create --user=e2e-admin --post_title='Embed post' --post_status=publish --porcelain \
  --post_content='<!-- wp:paragraph --><p>EMBEDWORDS</p><!-- /wp:paragraph -->
<!-- wp:embed {"url":"https://video.example.com/watch/1","type":"video","providerNameSlug":"example"} -->
<figure class="wp-block-embed is-type-video is-provider-example"><div class="wp-block-embed__wrapper">
https://video.example.com/watch/1
</div></figure>
<!-- /wp:embed -->')
SE_FRAME=$(wp post create --user=e2e-admin --post_title='Frame post' --post_status=publish --porcelain \
  --post_content='<!-- wp:paragraph --><p>FRAMEWORDS</p><!-- /wp:paragraph -->
<!-- wp:html --><iframe src="https://video.example.com/embed/2" title="x"></iframe><!-- /wp:html -->')
SE_FORM=$(wp post create --user=e2e-admin --post_title='Form post' --post_status=publish --porcelain \
  --post_content='<!-- wp:paragraph --><p>FORMWORDS</p><!-- /wp:paragraph -->
<!-- wp:html --><form method="post" action="/somewhere/"><input name="a"><button>Send</button></form><!-- /wp:html -->')
SE_BARE=$(wp post create --user=e2e-admin --post_title='Bare address post' --post_status=publish --porcelain \
  --post_content='<p>BAREWORDS</p>

https://video.example.com/watch/2
')
SE_SCRIPT=$(wp post create --user=e2e-admin --post_title='Script post' --post_status=publish --porcelain \
  --post_content='<p>SCRIPTWORDS</p>
<script>var e2eScriptPost = 1;</script>')
SE_FIND=$(wp post list --post_type=page --name=find --field=ID)
SE_LOCKED=$(wp post create --post_title='Locked' --post_password=secret --post_status=publish --post_author=1 --porcelain)
wp option update e2e_hidden_type 1 >/dev/null
wp rewrite flush >/dev/null
SE_NOTE=$(wp post create --post_type=e2e_note --post_title='Unlinked note' --post_name=unlinked-note --post_status=publish --post_author=1 --porcelain \
  --post_content='<!-- wp:paragraph --><p>UNLINKED-NOTE</p><!-- /wp:paragraph -->')
check "search export: control: the unlinked note is a page WordPress serves" contains "$(fetch_with "" /note/unlinked-note/)" UNLINKED-NOTE
check "search export: control: ... of a type WordPress's search covers" equals "$(wp eval 'echo in_array("e2e_note", get_post_types(array("exclude_from_search" => false)), true) ? "searchable" : "not";')" searchable
SE_NEVER="$SE_LOCKED $DRAFT_ID $PRIVATE_ID $IN_POST_ID $SE_NOTE $SE_SCRIPT $SE_FIND"

se_export search-on on
printf '%s\n' "$EXPORT_OUT" | grep -v '^Warning: a form posting' | sed 's/^/    /'
check "search export: exits 0"                          equals "$EXPORT_STATUS" 0
check "search export: warnings, errors, then the summary" in_order "$EXPORT_OUT"
check "search export: nothing on stderr"                 equals "$EXPORT_ERR" ""
check "search export: the run is deleted after it"       sr_no_run
SE_N=$(se_count "$SE")
SE_B=$(( (SE_N + 19) / 20 ))
echo "    index: $SE_N posts, $SE_B batches"
check "search export: two batches at least ($SE_B)"       test "$SE_B" -ge 2
# (seq counts down on macOS when the end is below the start: so counted here.)
SE_FILES=""; n=1; while [ "$n" -le "$SE_B" ]; do SE_FILES="$SE_FILES ./batch/$n.html"; n=$((n + 1)); done
SE_FILES="$SE_FILES ./index.html ./index.json ./more.html ./shell/count-1.html ./shell/form-1.html ./shell/none.html"
check "search export: the search page, the index, the button, each shell and each batch, and nothing else under search/" \
  equals "$(cd "$SE/search" 2>/dev/null && find . -type f | sort | paste -sd' ' -)" "$(printf '%s\n' $SE_FILES | sort | paste -sd' ' -)"
SE_PROBLEMS=$(se_problems "$SE")
check "search export: the Mac's check of the index finds nothing, with the export's pages ($SE_PROBLEMS)" equals "$SE_PROBLEMS" ""
check "search export: the index has exactly the index's keys"  equals "$(sr_json "$SE/search/index.json" 'implode(",", array_keys($j))')" "v,token,numbers,thousands,table,pageSize,stopwords,posts"
check "search export: ... each post exactly its seven"   equals "$(sr_json "$SE/search/index.json" 'implode(",", array_unique(array_map(fn ($p) => implode(",", array_keys($p)), $j["posts"])))')" "id,url,title,excerpt,content,date,batch"
check "search export: ... English's: none, count-1, then form-1, whose stand-in is 987654321; thousands a comma" \
  equals "$(sr_json "$SE/search/index.json" 'json_encode([$j["numbers"], array_count_values($j["table"]), $j["thousands"]])')" '[{"form-1":987654321},{"none":1,"count-1":1,"form-1":198},","]'
check "search export: ... a fresh token"                 sh -c 'printf "%s" "$1" | grep -Eqx "[0-9a-f]{24}" && [ "$1" != "$2" ]' _ "$(sr_json "$SE/search/index.json" '$j["token"]')" "$SR_TOKEN"
check "search export: ... the page size the Reading setting's" equals "$(sr_json "$SE/search/index.json" '$j["pageSize"]')" "$(wp option get posts_per_page)"
check "search export: ... WordPress's stopwords"         equals "$(sr_json "$SE/search/index.json" 'implode(",", $j["stopwords"])')" "$(wp eval 'echo _x("about,an,are,as,at,be,by,com,for,from,how,in,is,it,of,on,or,that,the,this,to,was,what,when,where,who,will,with,www", "Comma-separated list of search stopwords in your language");')"
SE_IDS=$(se_ids "$SE")
# Every published post of a type WordPress's search covers (post_type any: never an attachment), less the one with a
# password and the unlinked note.
SE_WANT=$(wp post list --post_type=any --post_status=publish --field=ID --posts_per_page=-1 | sort -n | paste -sd' ' -)
SE_WANT=$(for id in $SE_WANT; do case " $SE_LOCKED $SE_NOTE $SE_SCRIPT $SE_FIND " in (*" $id "*) ;; (*) echo "$id" ;; esac; done | sort -n | paste -sd' ' -)
check "search export: the index holds every published searchable post whose page was exported" \
  equals "$(printf '%s\n' $SE_IDS | sort -n | paste -sd' ' -)" "$SE_WANT"
check "search export: ... and none with a password, no draft, private post, attachment or unlinked post" se_none_of "$SE_NEVER" "$SE_IDS"
check "search export: ... newest first, then the higher id first" \
  equals "$(sr_json "$SE/search/index.json" '($f = array_keys(array_filter(array_slice($j["posts"], 1), fn ($p, $i) => $p["date"] > $j["posts"][$i]["date"] || ($p["date"] === $j["posts"][$i]["date"] && $p["id"] > $j["posts"][$i]["id"]), ARRAY_FILTER_USE_BOTH))) ? "not after post " . implode(", ", $f) : "in order"')" "in order"
check "search export: ... the twenty-five of one date by id, highest first" \
  equals "$(for id in $SE_IDS; do case " $SE_SAME_DATE " in (*" $id "*) echo "$id" ;; esac; done | paste -sd' ' -)" "$(printf '%s\n' $SE_SAME_DATE | sort -rn | paste -sd' ' -)"
check "search export: the unlinked note was not exported"  test ! -e "$SE/note/unlinked-note/index.html"
n=1; while [ "$n" -le "$SE_B" ]; do
  check "search export: batch $n shows its posts of the index, marked, in order" equals "$(sr_marks "$SE/search/batch/$n.html")" "$(se_batch_ids "$SE" "$n")"
  check "search export: ... and the line, once, as /search/ has it" equals "$(grep -oF "$SR_NOSCRIPT" "$SE/search/batch/$n.html" | wc -l | tr -d ' ')" 1
  n=$((n + 1))
done
check "search export: no batch past the last"             test ! -e "$SE/search/batch/$((SE_B + 1)).html"
SE_FIRST2=$(printf '%s\n' $SE_IDS | head -2 | paste -sd' ' -)
check "search export: the shells' stand-in results are the first two posts the export exported" equals "$(sr_marks "$SE/search/shell/form-1.html")" "$SE_FIRST2"
check "search export: ... in shell/count-1.html too"      equals "$(sr_marks "$SE/search/shell/count-1.html")" "$SE_FIRST2"
check "search export: shell/none.html and /search/ show none" sh -c 'test -s "$1/search/shell/none.html" && test -s "$1/search/index.html" && ! grep -q offprint-search-result "$1/search/shell/none.html" "$1/search/index.html"' _ "$SE"
check "search export: the search page has the line"       grep -qF "$SR_NOSCRIPT" "$SE/search/index.html"
# search's script, on the search page and every version of it (the shells and the batches) alike, once each; the
# button (a fragment) and every other page never.
SE_MAIN_N=0
for f in "$SE"/search/index.html "$SE"/search/shell/*.html "$SE"/search/batch/*.html; do
  SE_MAIN_N=$((SE_MAIN_N + 1))
  check "search export: ${f#"$SE"/} loads search's script, once, the same tag" equals "$(sr_once "$f")" "1 1"
done
check "search export: control: the search page, three shells and every batch were looked at ($SE_MAIN_N)" equals "$SE_MAIN_N" "$((SE_B + 4))"
check "search export: the button does not load it"       equals "$(sr_once "$SE/search/more.html")" "0 0"
check "search export: no page outside search/ loads it"  equals "$(grep -rlF 'search/main.js' --include='*.html' "$SE" | grep -vc "^$SE/search/")" 0
for f in main.js match.js region.js; do
  check "search export: $f is exported, the tool's own"   cmp -s "$SE/wp-content/mu-plugins/offprint/search/$f" "$TOOL/plugin/offprint/search/$f"
done
check "search export: a post's url is its page, site-relative" equals "$(se_post "$SE" "$HELLO_ID" url)" /hello-static/
check "search export: ... its title as its page shows it" equals "$(se_post "$SE" "$HELLO_ID" title)" "Hello static"
check "search export: a post with no excerpt of its own has none (not the one WordPress makes of its content)" \
  sh -c '[ -z "$1" ] && [ "$2" = "Words of a post with no excerpt of its own." ]' _ "$(se_post "$SE" "$SE_PLAIN" excerpt)" "$(se_post "$SE" "$SE_PLAIN" content)"
check "search export: ... its date, WordPress's, with a T" equals "$(se_post "$SE" "$HELLO_ID" date)" "$(wp post get "$HELLO_ID" --field=post_date | tr ' ' T)"
SE_TEXT=$(se_post "$SE" "$SE_RENDERED" content)
echo "    rendered post's content: $SE_TEXT"
check "search export: content is the page's words, a block's entity decoded" contains "$SE_TEXT" "Shown words & more"
check "search export: ... a shortcode's words, not the shortcode" sh -c 'case "$1" in *"Caption words"*) case "$1" in *"[caption"*) exit 1 ;; esac ;; *) exit 1 ;; esac' _ "$SE_TEXT"
check "search export: ... what the page doesn't show, not (a comment in the markup)" lacks "$SE_TEXT" hiddencommentword
check "search export: ... the rest after the more tag, as its own page shows it" contains "$SE_TEXT" "After the more tag"
check "search export: ... and its second page"           contains "$SE_TEXT" "Second page words"
check "search export: ... no tag"                        lacks "$SE_TEXT" "<"
check "search export: an excerpt of its own, as its page shows it" equals "$(se_post "$SE" "$SE_RENDERED" excerpt)" "An excerpt of its own"
check "search export: the button: a core Button block, rendered by WordPress, a button with the plugin's words" \
  grep -qF '<button type="button" class="wp-block-button__link wp-element-button">Show more results</button>' "$SE/search/more.html"
check "search export: ... in the Buttons block"           grep -q 'class="wp-block-buttons' "$SE/search/more.html"
check "search export: ... centred, by WordPress's own layout class" grep -q 'class="wp-block-buttons[^"]*is-content-justification-center' "$SE/search/more.html"
# The button is a small document whose head carries what WordPress made for its render and printed in the head of a
# page that rendered it: the layout's rule for the Buttons block's container (the search page holds no Buttons block, so
# never had it) and the block's own stylesheet, a link to the site. The script adds them to the page as a shell's.
SE_MORE=$(php -r 'require $argv[1] . "/lib/html.php";
  $doc = offprint_html_parse((string) file_get_contents($argv[2]));
  $top = $doc->body->firstElementChild;
  $class = "";
  foreach (preg_split("/\s+/", (string) $top?->getAttribute("class")) as $c) { if (str_starts_with($c, "wp-container-core-buttons-is-layout-")) { $class = $c; } }
  $css = ""; $links = array(); $other = array();
  foreach ($doc->head->childNodes as $el) {
    if (!$el instanceof Dom\Element) { continue; }
    if ($el->localName === "style") { $css .= $el->textContent; }
    elseif ($el->localName === "link" && $el->getAttribute("rel") === "stylesheet") { $links[] = (string) parse_url((string) $el->getAttribute("href"), PHP_URL_PATH); }
    elseif (!($el->localName === "meta" && $el->hasAttribute("charset"))) { $other[] = $el->localName; }
  }
  $centred = $class !== "" && preg_match("/\." . preg_quote($class, "/") . "\{[^}]*justify-content:\s*center/", $css) === 1;
  echo $top?->localName, "|", $centred ? "centred" : "not centred", "|", in_array("/wp-includes/blocks/buttons/style.min.css", $links, true) ? "buttons css" : "no buttons css", "|", implode(",", $other);' "$PWD" "$SE/search/more.html")
check "search export: the button's page: its body's first element the Buttons block, its head the rule centring its container, the Buttons block's stylesheet, and no other kind of element ($SE_MORE)" \
  equals "$SE_MORE" "div|centred|buttons css|"
check "search export: ... the stylesheet is in the export"   test -s "$SE/wp-includes/blocks/buttons/style.min.css"
check "search export: ... and it is the one that centres it" grep -q 'is-content-justification-center{justify-content:center}' "$SE/wp-includes/blocks/buttons/style.min.css"
check "search export: ... linked on the site's own address"  grep -qE "href=['\"]$PUBLIC/wp-includes/blocks/buttons/style\.min\.css" "$SE/search/more.html"
check "search export: no file says $LOCAL"              never_says "$SE" "$LOCAL_RE"
# A result never carries what the checks refuse.
SE_INSERTED=$(se_inserted "$SE")
check "search export: every result in every batch passes the Mac's check of what search's script inserts ($SE_INSERTED)" equals "$SE_INSERTED" ""
se_checked "search export: the export"
check "search export: control: the check reads the results" test "$(se_inserted "$SE" count)" -ge "$SE_N"
for se_id in "$SE_EMBED" "$SE_FRAME" "$SE_FORM" "$SE_BARE"; do
  check "search export: post $se_id, whose own page holds an embed, a frame or a form, is found" contains " $SE_IDS " " $se_id "
done
check "search export: ... by its words"                   contains "$(se_post "$SE" "$SE_EMBED" content)" EMBEDWORDS
check "search export: control: the embed's own page has its iframe, made by the provider" grep -q 'video.example.com/embed/1' "$SE/embed-post/index.html"
check "search export: control: the hand-written frame and form are on their own pages" \
  sh -c 'grep -q "video.example.com/embed/2" "$1/frame-post/index.html" && grep -q "action=\"/somewhere/\"" "$1/form-post/index.html"' _ "$SE"
check "search export: control: so is the bare address's embed"  grep -q 'video.example.com/embed/1' "$SE/bare-address-post/index.html"
check "search export: no batch holds an iframe, a form that posts, or a script of a post's" \
  sh -c '! grep -lE "<iframe|action=\"/somewhere/\"|e2eScriptPost" "$1"/search/batch/*.html "$1"/search/shell/*.html' _ "$SE"
check "search export: the embed's address shows in its result, as WordPress prints it with no embed" \
  grep -q 'https://video.example.com/watch/1' "$SE/search/batch/$(se_post "$SE" "$SE_EMBED" batch).html"
check "search export: ... and the bare address too"         grep -q 'https://video.example.com/watch/2' "$SE/search/batch/$(se_post "$SE" "$SE_BARE" batch).html"
check "search export: control: the post with a script has its page, script and all" grep -q e2eScriptPost "$SE/script-post/index.html"
check "search export: the post with a script is left out, and the export says so" \
  contains "$EXPORT_OUT" "Warning: $PUBLIC/script-post/ is left out of the site's search: its search result would hold a script element, which search can't show."
check "search export: ... and so is Find, whose own form is written into the page" \
  contains "$EXPORT_OUT" "Warning: $PUBLIC/find/ is left out of the site's search: its search result would hold a form that does not send s by GET to /search/, which search can't show."
check "search export: ... no other post is"                 equals "$(printf '%s\n' "$EXPORT_OUT" | grep -c "is left out of the site's search")" 2
# The probe, as a publish runs it before each export, still works after one.
sr_probe probe-after-export
check "search export: the probe still works after it"    equals "$SR_STATUS" 0
SR_READ=$(sr_readable "$SR_DIR")
check "search export: ... and the Mac reads it as readable ($SR_READ)" equals "$SR_READ" on

# --search=off, after an export with it on and with a run left behind (as a killed export would leave one): no run, no
# file of search's.
sr_run_on
se_export search-off off
check "search off: exits 0"                               equals "$EXPORT_STATUS" 0
check "search off: no file of search's"                   test ! -e "$SE/search"
check "search off: control: the export is there"          test -s "$SE/hello-static/index.html"
se_checked "search off: the export" off
check "search off: the run left behind is removed"        sr_no_run

# Not asked, search is off; asked anything but on or off, the export refuses before it starts.
sr_run_on
run_export search-default
check "search not asked for: the export exits 0"          equals "$EXPORT_STATUS" 0
check "search not asked for: no file of search's"         test ! -e "$E2E_EXPORT/search-default/search"
check "search not asked for: the run left behind is removed" sr_no_run
se_export search-yes yes
check "search asked as yes: the export refuses (1)"       equals "$EXPORT_STATUS" 1
check "search asked as yes: ... saying what it takes"     contains "$EXPORT_ERR" "--search is on or off."
check "search asked as yes: ... and makes nothing"        test ! -e "$SE"

# --- search: every search form goes to /search/, an old /?s= address is forwarded there, and the extra fields are said ---
# While a run exists (search on), export mode points each search form (GET to the home page, with a control named s: a
# theme's, a Search block's, one written by hand) at /search/, whatever block, theme or plugin made it, and the home page
# alone loads search/forward.js, which sends /?s=words to /search/?s=words. A form's other fields are lost, and the export
# says so, once for each list of them. With search off, with no run or without the header: none of it.
SF_BLOCK=$(wp post create --user=e2e-admin --post_title='Search block post' --post_status=publish --porcelain \
  --post_content='<!-- wp:paragraph --><p>SFBLOCKWORDS</p><!-- /wp:paragraph -->
<!-- wp:search {"label":"Find in the site","buttonText":"Go"} /-->')
SF_HAND=$(wp post create --user=e2e-admin --post_title='Hand search post' --post_status=publish --porcelain \
  --post_content='<!-- wp:paragraph --><p>SFHANDWORDS</p><!-- /wp:paragraph -->
<!-- wp:html --><form method="get" action="/"><input type="search" name="s"><input type="hidden" name="post_type" value="page"><button>Find</button></form><!-- /wp:html -->')
# sf_search_forms DIR: every opening form tag of every page of DIR that has a role of search or is a Search block's.
sf_search_forms() { grep -rhoE --include='*.html' '<form[^>]*(role="search"|wp-block-search)[^>]*>' "$1"; }

# Requests: the run is there (as the probe leaves it), or not, with the header or not.
sr_run_on
SF_HOME=$(fetch /)
SF_POSTPAGE=$(fetch /search-block-post/)
SF_FWD="<script type=\"module\" src=\"$PUBLIC/wp-content/mu-plugins/offprint/search/forward.js\"></script>"
check "search forms: control: the Search block's form is on the post's page" contains "$SF_POSTPAGE" 'wp-block-search'
check "search forms: with the run, a Search block's form goes to /search/"      contains "$SF_POSTPAGE" 'action="/search/"'
check "search forms: ... and to nothing else"            equals "$(printf '%s' "$SF_POSTPAGE" | grep -oE '<form[^>]*wp-block-search[^>]*>' | grep -vc 'action="/search/"')" 0
check "search forms: a hand-written form's field is kept, only its action changed" \
  contains "$(fetch /hand-search-post/)" '<input type="hidden" name="post_type" value="page">'
check "search forms: ... and its action is /search/"       sh -c 'printf "%s" "$1" | grep -oE "<form[^>]*>" | grep -q "action=\"/search/\""' _ "$(fetch /hand-search-post/)"
check "search forms: with the run, the home page loads the forwarder, once"  equals "$(printf '%s' "$SF_HOME" | grep -oF "$SF_FWD" | wc -l | tr -d ' ')" 1
check "search forms: ... in its head"                     sh -c 'printf "%s" "$1" | sed -n "/<\/head>/q;p" | grep -qF "$2"' _ "$SF_HOME" "$SF_FWD"
check "search forms: no other page loads it"             lacks "$SF_POSTPAGE$(fetch /hello-static/)$(fetch /search/)$(fetch /search/shell/form-1.html)$(fetch /search/shell/none.html)$(fetch '/?s=x')$(fetch '/?p=1')" 'search/forward.js'
check "search forms: ... nor a page of the home page's address with a query" lacks "$(fetch '/?x=1')" 'search/forward.js'
check "search forms: without the header, the form is as WordPress prints it" \
  equals "$(fetch_with "" /search-block-post/ | grep -oE '<form[^>]*wp-block-search[^>]*>' | grep -c 'action="/search/"')" 0
check "search forms: ... and the home page has no forwarder" lacks "$(fetch_with "" /)" 'search/forward.js'
sr_run_off
check "search forms: with the header and no run, the form is as WordPress prints it" \
  equals "$(fetch /search-block-post/ | grep -oE '<form[^>]*wp-block-search[^>]*>' | grep -c 'action="/search/"')" 0
check "search forms: ... and the home page has no forwarder" lacks "$(fetch /)" 'search/forward.js'

# An export with search on.
se_export search-forms on
check "search forms export: exits 0"                      equals "$EXPORT_STATUS" 0
[ "$EXPORT_STATUS" = 0 ] || printf '%s\n' "$EXPORT_OUT" | grep '^Error' | head -8 | sed 's/^/    /'
SF_N=$(sf_search_forms "$SE" | wc -l | tr -d ' ')
check "search forms export: control: search forms are on its pages ($SF_N)" test "$SF_N" -ge 4
check "search forms export: every one goes to /search/"   equals "$(sf_search_forms "$SE" | grep -vc 'action="/search/"')" 0
check "search forms export: none goes anywhere else, whatever form it is" \
  equals "$(grep -rhoE --include='*.html' '<form[^>]*>' "$SE" | grep -F 'method="get"' | grep -c "action=\"$PUBLIC/\"")" 0
check "search forms export: the Search block's post is a result, and its form in the result goes to /search/" \
  sh -c 'grep -q "wp-block-search" "$1/search/batch/$2.html" && ! grep -oE "<form[^>]*wp-block-search[^>]*>" "$1/search/batch/$2.html" | grep -qv "action=\"/search/\""' _ "$SE" "$(se_post "$SE" "$SF_BLOCK" batch)"
check "search forms export: ... and so is the hand-written form's post" \
  contains " $(se_ids "$SE") " " $SF_HAND "
check "search forms export: ... both in the index"        contains " $(se_ids "$SE") " " $SF_BLOCK "
check "search forms export: ... neither is left out"      lacks "$EXPORT_OUT" "/search-block-post/ is left out"
check "search forms export: ... nor the other"            lacks "$EXPORT_OUT" "/hand-search-post/ is left out"
SF_INSERTED=$(se_inserted "$SE")
check "search forms export: every result passes the Mac's check of what search's script inserts ($SF_INSERTED)" equals "$SF_INSERTED" ""
se_checked "search forms export: the export"
check "search forms export: the forwarder is on the home page, once" equals "$(grep -oF "$SF_FWD" "$SE/index.html" | wc -l | tr -d ' ')" 1
check "search forms export: ... and on no other page"     equals "$(grep -rlF 'search/forward.js' --include='*.html' "$SE" | paste -sd' ' -)" "$SE/index.html"
check "search forms export: ... and it is exported, the tool's own" cmp -s "$SE/wp-content/mu-plugins/offprint/search/forward.js" "$TOOL/plugin/offprint/search/forward.js"
check "search forms export: no form warning for a search form that works" \
  equals "$(printf '%s\n' "$EXPORT_OUT" | grep -c "a form posting to $PUBLIC/search/ is on")" 0
check "search forms export: the hand-written form's extra field is said, once" \
  equals "$(printf '%s\n' "$EXPORT_OUT" | grep -c "a search form on .* sends post_type as well as the words; the static site's search ignores them")" 1
check "search forms export: ... in a warning" contains "$EXPORT_OUT" "Warning: a search form on $PUBLIC/"
check "search forms export: no other search form is said to send more" \
  equals "$(printf '%s\n' "$EXPORT_OUT" | grep -c "a search form on ")" 1
check "search forms export: the Mac's check of the index finds nothing" equals "$(se_problems "$SE")" ""

# Search_Forms::point() and Search::refused(), one case each, asked of WordPress's own tag processor (PHPUnit has no
# WordPress here, so the table is run by wp eval): the result of each case is 1 when it is as expected.
SF_CASES=$(wp eval '
  $o = "https://www.example.com"; $page = $o . "/a/"; $to = "action=\"/search/\"";
  $f = static fn (string $attrs, string $inside = "<input name=\"s\">") => "<form $attrs>$inside</form>";
  $same = static fn (string $html) => Offprint\Search_Forms::point($html, $page, $o) === $html;
  $got = static fn (string $html) => Offprint\Search_Forms::point($html, $page, $o);
  $has = static fn (string $html, string $needle) => str_contains($html, $needle);
  $cases = array(
    "a search form is sent to /search/" => $has($got($f("role=\"search\" action=\"$o/\"")), $to) && !str_contains($got($f("action=\"$o/\"")), $o),
    "a relative action to the home is" => $has($got($f("action=\"../\"")), $to),
    "a form with a method of GET in capitals is" => $has($got($f("method=\"GET\" action=\"$o/\"")), $to),
    "its other fields are kept" => $has($got($f("action=\"$o/\"", "<input name=\"s\"><input type=\"hidden\" name=\"post_type\" value=\"page\">")), "<input type=\"hidden\" name=\"post_type\" value=\"page\">"),
    "a POST form is left alone" => $same($f("method=\"post\" action=\"$o/\"")),
    "a dialog form is left alone" => $same($f("method=\"dialog\" action=\"$o/\"")),
    "a form with no s control is left alone" => $same($f("action=\"$o/\"", "<input name=\"q\">")),
    "a form to another page is left alone" => $same($f("action=\"$o/find/\"")),
    "a form to another site is left alone" => $same($f("action=\"https://other.example.net/\"")),
    "a page with no form is left alone" => $same("<p>Hello <input name=\"s\"></p>"),
    "an s control outside the form does not make it one" => $same($f("action=\"$o/\"", "<input name=\"q\">") . "<input name=\"s\">"),
    "an s control that says it belongs to a form is not the form'"'"'s" => $same($f("action=\"$o/\"", "<input name=\"s\" form=\"other\">")),
    "... even one naming this form" => $same($f("id=\"mine\" action=\"$o/\"", "<input name=\"s\" form=\"mine\">")),
    "a form opened inside another: neither is pointed" => $same("<form action=\"$o/\"><input name=\"s\"><form action=\"$o/\"><input name=\"s\"></form></form>"),
    "a form never closed is left alone" => $same("<form action=\"$o/\"><input name=\"s\"><p>text"),
    "a page that ends inside a tag is left as printed, whole" => $same($f("action=\"$o/\"") . "<div cla"),
    "of two forms, only the search form" => $got($f("action=\"$o/\"") . $f("method=\"post\" action=\"/x/\"")) === $f($to) . $f("method=\"post\" action=\"/x/\""),
    "a form already at /search/ is left alone" => $same($f("action=\"/search/\"")),
    "an action that is a script address is left alone" => $same($f("action=\"javascript:alert(1)\"")),
    "a closed form to /search/ with an s is allowed" => Offprint\Search::refused($f("action=\"/search/\"")) === "",
    "... one never closed is refused" => Offprint\Search::refused("<form action=\"/search/\"><input name=\"s\"><p>x") !== "",
    "a POST form is refused" => Offprint\Search::refused($f("method=\"post\" action=\"/search/\"")) !== "",
    "a form in a form is refused" => Offprint\Search::refused("<form action=\"/search/\"><input name=\"s\"><form action=\"/search/\"><input name=\"s\"></form></form>") !== "",
  );
  foreach ($cases as $name => $ok) { echo $name, "\t", $ok ? 1 : 0, "\n"; }')
SF_N=0
while IFS="$(printf '\t')" read -r sf_name sf_ok; do
  [ -n "$sf_name" ] || continue
  SF_N=$((SF_N + 1))
  check "search forms, point(): $sf_name" equals "$sf_ok" 1
done <<EOF2
$SF_CASES
EOF2
check "search forms, point(): every case ran ($SF_N)" test "$SF_N" -ge 23

# Search off (the default): no form changed, no forwarder, no file of it.
se_export search-forms-off off
check "search forms off: exits 0"                         equals "$EXPORT_STATUS" 0
check "search forms off: control: the search forms are there ($(sf_search_forms "$SE" | wc -l | tr -d ' '))" test "$(sf_search_forms "$SE" | wc -l | tr -d ' ')" -ge 2
check "search forms off: none goes to /search/"           equals "$(sf_search_forms "$SE" | grep -c 'action="/search/"')" 0
check "search forms off: no page loads the forwarder"     equals "$(grep -rlF 'search/forward.js' --include='*.html' "$SE" | wc -l | tr -d ' ')" 0
check "search forms off: ... and it is not exported"      test ! -e "$SE/wp-content/mu-plugins/offprint/search"
check "search forms off: no page loads search's script"  equals "$(grep -rlF 'search/main.js' --include='*.html' "$SE" | wc -l | tr -d ' ')" 0
check "search forms off: no search form is warned of as one that sends more" lacks "$EXPORT_OUT" "a search form on"
check "search forms off: ... they are warned of as forms always were" contains "$EXPORT_OUT" "a form posting to $PUBLIC/ is on"
wp post delete "$SF_BLOCK" "$SF_HAND" --force >/dev/null

# An export that ends by exit() (or a fatal error) runs no finally: its run is still removed as the process ends.
wp option update e2e_probe_exits 1 >/dev/null
se_export search-exits on
check "search export: one that exits once its run is written ends so (5)" equals "$EXPORT_STATUS" 5
check "search export: ... and leaves no run"              sr_no_run
wp option delete e2e_probe_exits >/dev/null

# A page of WordPress's own at /search/ (written into the database: the reserved slug would make it search-2): the
# export with search on fails, saying which and what to do.
SE_CLASH=$(wp post create --post_type=page --post_title='Old search' --post_status=publish --post_author=1 --porcelain)
wp db query "UPDATE wp_posts SET post_name='search' WHERE ID=$SE_CLASH" >/dev/null
wp cache flush >/dev/null
se_export search-clash on
check "search export: a page at /search/ fails it"        equals "$EXPORT_STATUS" 1
[ "$EXPORT_STATUS" = 1 ] || printf '%s\n' "$EXPORT_OUT" | tail -3 | sed 's/^/    /'
# (Linked from the sitemap that lists the page, which the crawl reads before the search files are asked for.)
check "search export: ... saying which, and what to do" \
  contains "$EXPORT_OUT" "Error: $PUBLIC/search/ is an address of WordPress's own (a page or a route), and Offprint's search page needs it; rename it (linked from "
check "search export: ... and leaves no run"              sr_no_run
wp post delete "$SE_CLASH" --force >/dev/null

# WordPress refuses the run (it reads one as there already): the export stops before it starts, saying so.
wp option update e2e_run_refused 1 >/dev/null
se_export search-refused on
check "search export: a run WordPress doesn't keep stops the export (1)" equals "$EXPORT_STATUS" 1
check "search export: ... saying so"                     contains "$EXPORT_OUT" "Error: Search can't be made: WordPress did not keep its run (the option offprint_search_run)."
check "search export: ... before it starts"              test ! -e "$SE"
wp option delete e2e_run_refused >/dev/null

# Which posts' own pages were exported (Search::exported()), asked of WordPress with the pages an export saved: a post
# whose permalink has a query (plain permalinks, ?p=N, whose path is the home page's; a language's ?lang=) is no page of
# its own, nor is a post whose permalink is another post's page (WordPress reads that address as the other's).
se_exported() {
  wp eval '$id = '"$1"'; $kind = "'"$2"'";
    add_filter("post_link", function ($link, $post) use ($id, $kind) {
      if ((int) $post->ID !== $id) { return $link; }
      return $kind === "plain" ? home_url("/?p=" . $id) : ($kind === "lang" ? $link . "?lang=en" : ($kind === "other" ? home_url("/hello-static/") : $link));
    }, 10, 2);
    $e = Offprint\Search::exported(array("index.html", "hello-static/index.html", "plain-post/index.html"));
    echo implode(" ", array_map(fn ($i, $u) => "$i:$u", $e["ids"], $e["urls"]));'
}
SE_E=$(se_exported "$SE_PLAIN" none)
check "search exported: control: each post whose page was saved, at its page's address ($SE_E)" \
  equals "$SE_E" "$SE_PLAIN:/plain-post/ $HELLO_ID:/hello-static/"
check "search exported: a plain permalink (?p=N) is no page of its own" equals "$(se_exported "$SE_PLAIN" plain)" "$HELLO_ID:/hello-static/"
check "search exported: nor one with a query (?lang=)"   equals "$(se_exported "$SE_PLAIN" lang)" "$HELLO_ID:/hello-static/"
check "search exported: nor another post's page"         equals "$(se_exported "$SE_PLAIN" other)" "$HELLO_ID:/hello-static/"

# A static front page and a posts page: the front page is a post found at /, by its own words; the posts page's
# address is the list of the newest posts (WordPress reads it as no page of its own), so it is not one of search's.
SE_FRONT=$(wp post create --post_type=page --post_title='Front' --post_name=front --post_status=publish --post_author=1 --porcelain \
  --post_content='<!-- wp:paragraph --><p>FRONTWORDS</p><!-- /wp:paragraph -->')
SE_BLOG=$(wp post create --post_type=page --post_title='Blog' --post_name=blog --post_status=publish --post_author=1 --porcelain \
  --post_content='<!-- wp:paragraph --><p>BLOGPAGEWORDS</p><!-- /wp:paragraph -->')
wp option update show_on_front page >/dev/null; wp option update page_on_front "$SE_FRONT" >/dev/null; wp option update page_for_posts "$SE_BLOG" >/dev/null
se_export search-front on
check "search export, a static front page: exits 0"      equals "$EXPORT_STATUS" 0
[ "$EXPORT_STATUS" = 0 ] || printf '%s\n' "$EXPORT_OUT" | grep '^Error' | head -8 | sed 's/^/    /'
check "search export, a static front page: it is found, at /" equals "$(se_post "$SE" "$SE_FRONT" url)" /
check "search export, a static front page: ... by its own words" contains "$(se_post "$SE" "$SE_FRONT" content)" FRONTWORDS
check "search export, a static front page: control: the posts page is exported" test -s "$SE/blog/index.html"
check "search export, a static front page: the posts page is not one of search's posts" lacks " $(se_ids "$SE") " " $SE_BLOG "
check "search export, a static front page: no post's words are another's" \
  equals "$(sr_json "$SE/search/index.json" 'count(array_filter($j["posts"], fn ($p) => str_contains($p["content"], "BLOGPAGEWORDS") || ($p["id"] !== '"$SE_FRONT"' && str_contains($p["content"], "FRONTWORDS"))))')" 0
SE_PROBLEMS=$(se_problems "$SE")
check "search export, a static front page: the Mac's check of the index finds nothing ($SE_PROBLEMS)" equals "$SE_PROBLEMS" ""
wp option update show_on_front posts >/dev/null; wp option update page_on_front 0 >/dev/null; wp option update page_for_posts 0 >/dev/null
wp post delete "$SE_FRONT" "$SE_BLOG" --force >/dev/null

# A classic theme: the same files, each batch its posts, marked.
wp theme activate twentytwentyone >/dev/null
se_export search-on-classic on
check "search export, twentytwentyone: exits 0"           equals "$EXPORT_STATUS" 0
[ "$EXPORT_STATUS" = 0 ] || printf '%s\n' "$EXPORT_OUT" | grep '^Error' | head -8 | sed 's/^/    /'
SE_PROBLEMS=$(se_problems "$SE")
check "search export, twentytwentyone: the Mac's check of the index finds nothing ($SE_PROBLEMS)" equals "$SE_PROBLEMS" ""
SE_B=$(( ($(se_count "$SE") + 19) / 20 ))
check "search export, twentytwentyone: one batch at least ($SE_B)" test "$SE_B" -ge 1
n=1; while [ "$n" -le "$SE_B" ]; do
  check "search export, twentytwentyone: batch $n shows its posts of the index, marked, in order" equals "$(sr_marks "$SE/search/batch/$n.html")" "$(se_batch_ids "$SE" "$n")"
  n=$((n + 1))
done
SE_INSERTED=$(se_inserted "$SE")
check "search export, twentytwentyone: every result in every batch passes the Mac's check of what search's script inserts ($SE_INSERTED)" equals "$SE_INSERTED" ""
se_checked "search export, twentytwentyone: the export"
check "search export, twentytwentyone: the stand-ins are the first two posts exported" \
  equals "$(sr_marks "$SE/search/shell/form-1.html")" "$(se_ids "$SE" | tr ' ' '\n' | head -2 | paste -sd' ' -)"
wp theme activate twentytwentyfive >/dev/null

# shellcheck disable=SC2086 # lists of ids
wp post delete $SE_SAME_DATE "$SE_RENDERED" "$SE_PLAIN" "$SE_LOCKED" "$SE_NOTE" "$SE_EMBED" "$SE_FRAME" "$SE_FORM" "$SE_BARE" "$SE_SCRIPT" --force >/dev/null
wp option delete e2e_hidden_type >/dev/null
wp rewrite flush >/dev/null

# --- paginated Query Loops: every page at a plain path -----------------------------------------------------------
# A core Query Loop that doesn't inherit the main query pages with ?query-N-page=M, which a static file can't answer.
# In export mode WordPress answers a plain path (/loops/query-1-page/2/) as the query address it stands for, and prints
# each pagination link as such a path, so the exporter sees only ordinary links. The page "loops" holds two loops (the
# spike's: loop 1 three posts a page by date, loop 2 four a page by title, with in-place loading), "one-loop" one loop
# numbered 0. The posts are the suite's own (the twelve generated above among them), counted. About stands at one
# version's address (the test-only mu-plugin's rewrite rule), so that version must be an error, never the loop page.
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
QL_IDS="$(wp post create --user=e2e-admin --post_type=page --post_title=Loops --post_name=loops --post_status=publish --post_content="$QL_LOOPS" --porcelain)"
QL_IDS="$QL_IDS $(wp post create --user=e2e-admin --post_type=page --post_title='One loop' --post_name=one-loop --post_status=publish --post_content="$QL_ONE" --porcelain)"
QL_ABOUT=$(wp post create --post_type=page --post_title=About --post_name=about --post_status=publish --post_author=1 --post_content='<!-- wp:paragraph --><p>ABOUT-PAGE</p><!-- /wp:paragraph -->' --porcelain)
wp option update e2e_clash_page "$QL_ABOUT" >/dev/null
wp rewrite flush >/dev/null
QL_N=$(wp post list --post_type=post --post_status=publish --format=count)
QL_P1=$(( (QL_N + 2) / 3 )); QL_P2=$(( (QL_N + 3) / 4 )); QL_P0=$(( (QL_N + 4) / 5 ))
echo "# paginated Query Loops: $QL_N posts, so loop 1 has $QL_P1 pages, loop 2 $QL_P2, the one loop $QL_P0"
# loop_titles N: the post titles in the Nth Query Loop of the page on stdin, in order, joined by |
loop_titles() {
  php -r '$d = Dom\HTMLDocument::createFromString(stream_get_contents(STDIN), LIBXML_NOERROR);
    $l = $d->querySelectorAll(".wp-block-query")->item((int) $argv[1] - 1);
    if ($l === null) exit(1);
    $t = [];
    foreach ($l->querySelectorAll(".wp-block-post-title") as $h) $t[] = trim($h->textContent);
    echo implode("|", $t);' "$1"
}
# page_links: each link on the page on stdin, as a browser reads it: its href, a tab, its class, a tab, its words
page_links() {
  php -r '$d = Dom\HTMLDocument::createFromString(stream_get_contents(STDIN), LIBXML_NOERROR);
    foreach ($d->querySelectorAll("a[href]") as $a)
      echo $a->getAttribute("href"), "\t", $a->getAttribute("class") ?? "", "\t", trim(preg_replace("/\s+/", " ", $a->textContent)), "\n";'
}
# links_to PAGE HREF CLASS_RE: PAGE has a link to exactly HREF whose class matches CLASS_RE
links_to() { printf '%s' "$1" | page_links | awk -F'\t' -v h="$2" -v c="$3" '$1 == h && $2 ~ c { f = 1 } END { exit !f }'; }
# number_link PAGE HREF N: PAGE has the page-number link N to exactly HREF
number_link() { printf '%s' "$1" | page_links | awk -F'\t' -v h="$2" -v n="$3" '$1 == h && $2 ~ /page-numbers/ && $3 == n { f = 1 } END { exit !f }'; }
# no_query_links PAGE: no link on PAGE holds a pagination query or core's filler, read or as written; and a page whose
# links can't be read, or that has none, fails. The links are read first and grep is given them on a here-string, never
# on a pipe: under pipefail, grep -q leaving at its first match kills the writer (SIGPIPE), the pipeline fails, and the
# ! would turn exactly the case it looks for into a pass.
no_query_links() {
  local links
  links=$(printf '%s' "$1" | page_links | cut -f1) && [ -n "$links" ] || return 1
  ! grep -Eq '\?query-|[?&]cst' <<<"$links" && ! grep -q '&#038;cst' <<<"$1"
}
titles_of() { printf '%s' "$2" | loop_titles "$1"; }

check "paginated loops: control: enough posts for a third page of loop 1 ($QL_N)" test "$QL_N" -ge 7
check "paginated loops: control: without the export header, /loops/query-1-page/3/ is About (the rule is in place)" \
  contains "$(fetch_with "" /loops/query-1-page/3/)" ABOUT-PAGE
QL_Q0=$(fetch_with "" /loops/)
QL_Q1=$(fetch_with "" '/loops/?query-1-page=2')
QL_Q2=$(fetch_with "" '/loops/?query-2-page=2')
QL_O1=$(fetch_with "" /one-loop/)
QL_O2=$(fetch_with "" '/one-loop/?query-0-page=2')
check "paginated loops: control: WordPress shows loop 1's page 2 at its query address" \
  test -n "$(titles_of 1 "$QL_Q1")" -a "$(titles_of 1 "$QL_Q1")" != "$(titles_of 1 "$QL_Q0")"
check "paginated loops: control: and loop 2's page 2" \
  test -n "$(titles_of 2 "$QL_Q2")" -a "$(titles_of 2 "$QL_Q2")" != "$(titles_of 2 "$QL_Q0")"
check "paginated loops: control: and the one loop's page 2" \
  test -n "$(titles_of 1 "$QL_O2")" -a "$(titles_of 1 "$QL_O2")" != "$(titles_of 1 "$QL_O1")"

QL_A=$(fetch /loops/query-1-page/2/)
QL_B=$(fetch /loops/query-1-page/2/query-2-page/2/)
QL_C=$(fetch /one-loop/query-0-page/2/)
check "paginated loops: export mode answers /loops/query-1-page/2/ with 200" equals "$(status_of "$SECRET" /loops/query-1-page/2/)" 200
check "paginated loops: ... loop 1 on its page 2" equals "$(titles_of 1 "$QL_A")" "$(titles_of 1 "$QL_Q1")"
check "paginated loops: ... loop 2 on its page 1" equals "$(titles_of 2 "$QL_A")" "$(titles_of 2 "$QL_Q0")"
check "paginated loops: export mode answers /loops/query-1-page/2/query-2-page/2/ with 200" \
  equals "$(status_of "$SECRET" /loops/query-1-page/2/query-2-page/2/)" 200
check "paginated loops: ... loop 1 on its page 2" equals "$(titles_of 1 "$QL_B")" "$(titles_of 1 "$QL_Q1")"
check "paginated loops: ... loop 2 on its page 2" equals "$(titles_of 2 "$QL_B")" "$(titles_of 2 "$QL_Q2")"
check "paginated loops: export mode answers /one-loop/query-0-page/2/ with 200" equals "$(status_of "$SECRET" /one-loop/query-0-page/2/)" 200
check "paginated loops: ... its loop on page 2" equals "$(titles_of 1 "$QL_C")" "$(titles_of 1 "$QL_O2")"
check "paginated loops: no link on /loops/query-1-page/2/ holds ?query- or cst" no_query_links "$QL_A"
check "paginated loops: ... nor on /loops/query-1-page/2/query-2-page/2/" no_query_links "$QL_B"
check "paginated loops: ... nor on /one-loop/query-0-page/2/" no_query_links "$QL_C"
check "paginated loops: control: the page's links were read" test "$(printf '%s' "$QL_A" | page_links | grep -c "^$PUBLIC/loops/")" -ge 4
check "paginated loops: from /loops/query-1-page/2/, next is $PUBLIC/loops/query-1-page/3/ (core's relative ?query-1-page=3, read against the query address)" \
  links_to "$QL_A" "$PUBLIC/loops/query-1-page/3/" 'wp-block-query-pagination-next'
check "paginated loops: ... loop 2's page 2 keeps loop 1's: $PUBLIC/loops/query-1-page/2/query-2-page/2/" \
  number_link "$QL_A" "$PUBLIC/loops/query-1-page/2/query-2-page/2/" 2
check "paginated loops: ... previous, back to page 1, is $PUBLIC/loops/" \
  links_to "$QL_A" "$PUBLIC/loops/" 'wp-block-query-pagination-previous'
check "paginated loops: ... and the number 1, with core's filler, is the same address" number_link "$QL_A" "$PUBLIC/loops/" 1
check "paginated loops: from both page 2s, loop 2's previous keeps loop 1's page: $PUBLIC/loops/query-1-page/2/" \
  links_to "$QL_B" "$PUBLIC/loops/query-1-page/2/" 'wp-block-query-pagination-previous'
check "paginated loops: from /one-loop/query-0-page/2/, the number 1 (core's filler alone) is $PUBLIC/one-loop/" \
  number_link "$QL_C" "$PUBLIC/one-loop/" 1
check "paginated loops: the version that is also About's address answers 409" equals "$(status_of "$SECRET" /loops/query-1-page/3/)" 409
check "paginated loops: ... and is not About" lacks "$(fetch /loops/query-1-page/3/)" ABOUT-PAGE
for path in '/loops/query-1-page/2/?x=1' /loops/query-1-page/02/ /loops/query-2-page/2/query-1-page/2/ /loops/query-1-page/%32/ \
  /loops/query-1-page/1/; do
  check "paginated loops: $path is no version: 404" equals "$(status_of "$SECRET" "$path")" 404
done
check "paginated loops: without the export header, /loops/query-1-page/2/ is 404" equals "$(status_of "" /loops/query-1-page/2/)" 404
check "paginated loops: ... and /loops/ prints WordPress's own ?query-1-page=2" contains "$QL_Q0" '?query-1-page=2'

run_export loops-clash
check "paginated loops: the export fails while a version is also an address of WordPress's own" equals "$EXPORT_STATUS" 1
check "paginated loops: ... saying which, and what to do" \
  contains "$EXPORT_OUT" "Error: $PUBLIC/loops/query-1-page/3/ is both a page of a paginated Query Loop on $PUBLIC/loops/ and an address of WordPress's own; rename one"
check "paginated loops: ... and About's content is not saved there" \
  sh -c "! grep -q ABOUT-PAGE '$E2E_EXPORT/loops-clash/loops/query-1-page/3/index.html' 2>/dev/null"
wp option delete e2e_clash_page >/dev/null
wp rewrite flush >/dev/null
run_export loops
QL_OUT="$E2E_EXPORT/loops"
printf '%s\n' "$EXPORT_OUT" | grep -E '^Error: |query-' | head -20 | sed 's/^/    /'
check "paginated loops: with the rule gone, the export succeeds" equals "$EXPORT_STATUS" 0
check "paginated loops: ... with no error"                  lacks "$EXPORT_OUT" "Error: "
check "paginated loops: ... and no warning of a link with a pagination query" lacks "$EXPORT_OUT" "?query-"
check "paginated loops: ... and the count of versions saved, and of the pages they are of" \
  contains "$EXPORT_OUT" "Warning: $((QL_P1 * QL_P2 - 1 + QL_P0 - 1)) pages saved as versions of paginated Query Loops, on 2 pages."
QL_MISSING=""
i=1
while [ "$i" -le "$QL_P1" ]; do
  j=1
  while [ "$j" -le "$QL_P2" ]; do
    f=loops/
    [ "$i" -gt 1 ] && f="${f}query-1-page/$i/"
    [ "$j" -gt 1 ] && f="${f}query-2-page/$j/"
    [ -s "$QL_OUT/${f}index.html" ] || QL_MISSING="$QL_MISSING $f"
    j=$((j + 1))
  done
  i=$((i + 1))
done
k=2
while [ "$k" -le "$QL_P0" ]; do
  [ -s "$QL_OUT/one-loop/query-0-page/$k/index.html" ] || QL_MISSING="$QL_MISSING one-loop/query-0-page/$k/"
  k=$((k + 1))
done
[ -z "$QL_MISSING" ] || echo "    missing:$QL_MISSING"
check "paginated loops: every one of the $((QL_P1 * QL_P2)) pairs of /loops/ and the $QL_P0 pages of /one-loop/ is a file" \
  equals "$QL_MISSING" ""
check "paginated loops: ... and no more: $((QL_P1 * QL_P2 - 1)) versions of /loops/" \
  equals "$(find "$QL_OUT/loops" -name index.html | grep -c query-)" "$((QL_P1 * QL_P2 - 1))"
check "paginated loops: ... and $((QL_P0 - 1)) of /one-loop/" \
  equals "$(find "$QL_OUT/one-loop" -name index.html | grep -c query-)" "$((QL_P0 - 1))"
# Besides links, core writes a version's query address into one place of the page: the interactivity router's own
# state (core/router's url, from get_self_link(), which reads REQUEST_URI) on a page with in-place loading. No link and
# nothing the exporter follows; the router sets it to the address it navigates to, and no core code reads it besides.
# So that one is set aside here, and named by the check after, so a change in core shows.
# ql_none DIR: no HTML file in DIR holds ?query-, once core/router's url is set aside; it fails when DIR holds no HTML
# file, or when find or perl fails, so an export that wrote nothing, or a read that didn't happen, can't pass it
ql_none() {
  local hits
  [ -d "$1" ] && [ -n "$(find "$1" -name '*.html' -print)" ] || return 1
  hits=$(find "$1" -name '*.html' -print0 | xargs -0 perl -ne 's|"core/router":\{"url":"[^"]*"||g; if (/\?query-/) { print "$ARGV\n"; close ARGV }') || return 1
  [ -z "$hits" ]
}
check "paginated loops: no exported HTML file holds ?query- (but the router's state, below)" ql_none "$QL_OUT"
check "paginated loops: ... where a version's page holds its query address, as core's router state" \
  grep -q "\"core/router\":{\"url\":\"$PUBLIC/loops/?query-1-page=2&query-2-page=2\"" "$QL_OUT/loops/query-1-page/2/query-2-page/2/index.html"
check "paginated loops: control: the exported page 2 holds loop 1's page 2" \
  equals "$(loop_titles 1 <"$QL_OUT/loops/query-1-page/2/index.html")" "$(titles_of 1 "$QL_Q1")"
# shellcheck disable=SC2086 # three IDs
wp post delete $QL_IDS "$QL_ABOUT" --force >/dev/null

# --- paginated Query Loops at the front page and in a post --------------------------------------------------------
# The same, where a version's path has no page folder of its own: a static front page whose content holds a loop (its
# versions at the root, /query-3-page/2/), and a post holding one (/loop-post/query-4-page/2/, where WordPress's own
# rules read the path as a post's or a page's page 2, which the clash check must not mistake for an object). The front
# page is put back to the latest posts afterwards. The post's content, loop and all, is also on the archives that show
# it (the theme shows whole posts there), and there WordPress carries the loop's page into the main query's own
# pagination: from /category/uncategorized/query-4-page/2/, its next page is
# /category/uncategorized/page/2/?query-4-page=2. That is another page's path, which the rewrite leaves alone (only a
# link to the page itself is a version of it), so the export warns of each such link, as of any link not exported;
# checked below, so a change shows.
ql_loop() {   # ql_loop ID: one loop numbered ID, three posts a page by title, with its pagination
  printf '%s' '<!-- wp:query {"queryId":'"$1"',"query":{"perPage":3,"pages":0,"offset":0,"postType":"post","order":"asc","orderBy":"title","inherit":false}} -->
<div class="wp-block-query"><!-- wp:post-template -->
<!-- wp:post-title {"isLink":true} /-->
<!-- /wp:post-template -->
<!-- wp:query-pagination -->
<!-- wp:query-pagination-previous /-->
<!-- wp:query-pagination-numbers /-->
<!-- wp:query-pagination-next /-->
<!-- /wp:query-pagination --></div>
<!-- /wp:query -->'
}
QP_FRONT=$(wp post create --user=e2e-admin --post_type=page --post_title=Front --post_name=front --post_status=publish --post_content="$(ql_loop 3)" --porcelain)
QP_POST=$(wp post create --user=e2e-admin --post_title='Loop post' --post_name=loop-post --post_status=publish --post_content="$(ql_loop 4)" --porcelain)
QP_SHOW=$(wp option get show_on_front)
wp option update show_on_front page >/dev/null
wp option update page_on_front "$QP_FRONT" >/dev/null
wp rewrite flush >/dev/null
QP_N=$(wp post list --post_type=post --post_status=publish --format=count)
QP_P=$(( (QP_N + 2) / 3 ))
echo "# a loop at the front page and in a post: $QP_N posts, so $QP_P pages each"
QP_F1=$(fetch_with "" /)
QP_F2=$(fetch_with "" '/?query-3-page=2')
QP_S1=$(fetch_with "" /loop-post/)
QP_S2=$(fetch_with "" '/loop-post/?query-4-page=2')
check "paginated loops, placements: control: enough posts for a third page ($QP_N)" test "$QP_N" -ge 7
check "paginated loops, placements: control: the front page is Front, with its loop" contains "$QP_F1" 'query-3-page=2'
check "paginated loops, placements: control: WordPress shows the front page's loop on page 2 at its query address" \
  test -n "$(titles_of 1 "$QP_F2")" -a "$(titles_of 1 "$QP_F2")" != "$(titles_of 1 "$QP_F1")"
check "paginated loops, placements: control: and the post's loop on page 2" \
  test -n "$(titles_of 1 "$QP_S2")" -a "$(titles_of 1 "$QP_S2")" != "$(titles_of 1 "$QP_S1")"
QP_FA=$(fetch /query-3-page/2/)
QP_SA=$(fetch /loop-post/query-4-page/2/)
check "paginated loops, placements: export mode answers /query-3-page/2/ with 200" equals "$(status_of "$SECRET" /query-3-page/2/)" 200
check "paginated loops, placements: ... the front page's loop on its page 2" equals "$(titles_of 1 "$QP_FA")" "$(titles_of 1 "$QP_F2")"
check "paginated loops, placements: ... no link on it holds ?query- or cst" no_query_links "$QP_FA"
check "paginated loops, placements: ... next is $PUBLIC/query-3-page/3/" \
  links_to "$QP_FA" "$PUBLIC/query-3-page/3/" 'wp-block-query-pagination-next'
check "paginated loops, placements: ... previous, back to page 1, is $PUBLIC/" \
  links_to "$QP_FA" "$PUBLIC/" 'wp-block-query-pagination-previous'
check "paginated loops, placements: ... and the number 1 is the same address" number_link "$QP_FA" "$PUBLIC/" 1
check "paginated loops, placements: export mode answers /loop-post/query-4-page/2/ with 200" \
  equals "$(status_of "$SECRET" /loop-post/query-4-page/2/)" 200
check "paginated loops, placements: ... the post's loop on its page 2" equals "$(titles_of 1 "$QP_SA")" "$(titles_of 1 "$QP_S2")"
check "paginated loops, placements: ... no link on it holds ?query- or cst" no_query_links "$QP_SA"
check "paginated loops, placements: ... next is $PUBLIC/loop-post/query-4-page/3/" \
  links_to "$QP_SA" "$PUBLIC/loop-post/query-4-page/3/" 'wp-block-query-pagination-next'
check "paginated loops, placements: ... previous, back to page 1, is $PUBLIC/loop-post/" \
  links_to "$QP_SA" "$PUBLIC/loop-post/" 'wp-block-query-pagination-previous'
run_export placements
QP_OUT="$E2E_EXPORT/placements"
# Every warning of a pagination query but the archives' main-query links (above), and the first of those, shown.
QP_WARN=$(printf '%s\n' "$EXPORT_OUT" | grep '^Warning: ' | grep -F -- '?query-' | grep -Ev '/page/[0-9]+/\?query-4-page=[0-9]+, which is not exported\.$')
printf '%s\n' "$EXPORT_OUT" | grep -E '^Error: ' | head -20 | sed 's/^/    /'
[ -z "$QP_WARN" ] || printf '%s\n' "$QP_WARN" | head -20 | sed 's/^/    /'
printf '%s\n' "$EXPORT_OUT" | grep -F -- '?query-' | head -1 | sed 's/^/    the first: /'
check "paginated loops, placements: the export succeeds" equals "$EXPORT_STATUS" 0
check "paginated loops, placements: ... with no error (no version taken for an address of WordPress's own)" lacks "$EXPORT_OUT" "Error: "
check "paginated loops, placements: ... and no warning of a link with a pagination query but an archive's main pagination" \
  equals "$QP_WARN" ""
check "paginated loops, placements: an archive's main next page, from its version, carries the loop's page and is warned about" \
  contains "$EXPORT_OUT" "Warning: $PUBLIC/category/uncategorized/query-4-page/2/ links to $PUBLIC/category/uncategorized/page/2/?query-4-page=2, which is not exported."
check "paginated loops, placements: ... and the archive's own versions are files" \
  test -s "$QP_OUT/category/uncategorized/query-4-page/2/index.html"
QP_MISSING=""
k=2
while [ "$k" -le "$QP_P" ]; do
  [ -s "$QP_OUT/query-3-page/$k/index.html" ] || QP_MISSING="$QP_MISSING query-3-page/$k/"
  [ -s "$QP_OUT/loop-post/query-4-page/$k/index.html" ] || QP_MISSING="$QP_MISSING loop-post/query-4-page/$k/"
  k=$((k + 1))
done
[ -z "$QP_MISSING" ] || echo "    missing:$QP_MISSING"
check "paginated loops, placements: every one of the $QP_P pages of each loop is a file" equals "$QP_MISSING" ""
check "paginated loops, placements: ... and no more: $((QP_P - 1)) versions of the front page" \
  equals "$(find "$QP_OUT/query-3-page" -name index.html 2>/dev/null | grep -c .)" "$((QP_P - 1))"
check "paginated loops, placements: ... and $((QP_P - 1)) of the post" \
  equals "$(find "$QP_OUT/loop-post" -path '*query-*' -name index.html 2>/dev/null | grep -c .)" "$((QP_P - 1))"
check "paginated loops, placements: no exported HTML file of the front page's versions holds ?query-" ql_none "$QP_OUT/query-3-page"
check "paginated loops, placements: ... nor the front page" sh -c "test -s '$QP_OUT/index.html' && ! grep -q '?query-' '$QP_OUT/index.html'"
check "paginated loops, placements: ... nor any of the post's" ql_none "$QP_OUT/loop-post"
check "paginated loops, placements: the exported front page's page 2 holds its loop's page 2" \
  equals "$(loop_titles 1 <"$QP_OUT/query-3-page/2/index.html")" "$(titles_of 1 "$QP_F2")"
check "paginated loops, placements: ... and the post's" \
  equals "$(loop_titles 1 <"$QP_OUT/loop-post/query-4-page/2/index.html")" "$(titles_of 1 "$QP_S2")"
wp option update show_on_front "$QP_SHOW" >/dev/null
wp option update page_on_front 0 >/dev/null
wp post delete "$QP_FRONT" "$QP_POST" --force >/dev/null
wp rewrite flush >/dev/null
check "paginated loops, placements: the front page is the latest posts again" equals "$(wp option get show_on_front)" posts

# --- offprint_own_project, against a real compose project -----------------------------------------
# lib/site.sh's own question (the one a publish asks before any compose call), put to Docker about the throwaway project:
# its containers were made from $WORK, and its volumes carry Offprint's labels, so it is that folder's own. Asked for
# another folder, it is not.
OWN_RC=$( ( SITE_NAME="$PROJECT"; SITE="$WORK"; OFFPRINT_PROJECT_OK=""; offprint_own_project >/dev/null 2>&1; echo $? ) )
check "offprint_own_project: the real $PROJECT project is its folder's own (0)" equals "$OWN_RC" 0
OWN_RC=$( ( SITE_NAME="$PROJECT"; SITE="$TOOL"; OFFPRINT_PROJECT_OK=""; offprint_own_project >/dev/null 2>&1; echo $? ) )
check "offprint_own_project: control: the same project asked about another folder (1)" equals "$OWN_RC" 1

# --- a comment from the pigeonhole, imported (wp offprint import-submission) ----------------------------------------
# What offprint collect hands WordPress, one checked submission a time on a pipe, with the site's plugins and theme
# loaded: here the lines are made as lib/pigeonhole.php prints them. Importing never publishes; the HTML filter
# is on (under WP-CLI it is off by itself); a link keeps its address only when it is a whole one to another site; and
# the same submission twice is one comment.
PH_TS=$(( $(date +%s) - 100 ))
PH_N=0
# ph POST PARENT AUTHOR EMAIL URL CONTENT [KIND]: one checked submission, with an id of its own, as PH_LINE
ph() {
  PH_N=$((PH_N + 1))
  PH_LINE=$(PH_ID=$(printf '%032x' "$PH_N") PH_TS="$PH_TS" php -r 'require $argv[1];
    $f = ["post_id" => (int) $argv[2], "parent" => (int) $argv[3], "author" => $argv[4], "email" => $argv[5], "url" => $argv[6], "content" => $argv[7], "hp" => "", "elapsed" => 42];
    $kind = $argv[8] ?? "comment";
    echo offprint_pigeonhole_line(["v" => 1, "kind" => $kind, "id" => getenv("PH_ID"), "ts" => (int) getenv("PH_TS"), "page" => "/", "fields" => $kind === "comment" ? $f : []]), "\n";' \
    "$TOOL/lib/pigeonhole.php" "$@")
}
# ph_import SORTED [LINE]: WordPress's one-line answer to PH_LINE (or LINE), as PH_OUT, and the comment's number as PH_C
ph_import() {
  PH_OUT=$(printf '%s\n' "${2-$PH_LINE}" | dc exec -T -u www-data wordpress wp offprint import-submission --sorted="$1" 2>&1 | tail -1)
  PH_C=$(printf '%s' "$PH_OUT" | sed -n 's/^imported \([0-9][0-9]*\) [a-z]*$/\1/p')
}
ph_field() { wp comment get "$1" --field="$2" 2>/dev/null; }
ph_refused() { ph_import hold; check "pigeonhole: refused: $1" equals "$PH_OUT" "refused $2"; }
ph_no_mail() {
  check "pigeonhole: no mail was sent $1" test ! -e "$E2E_WP_CONTENT/e2e-mail.log"
  [ ! -e "$E2E_WP_CONTENT/e2e-mail.log" ] || sed 's/^/    mail: /' "$E2E_WP_CONTENT/e2e-mail.log"
  rm -f "$E2E_WP_CONTENT/e2e-mail.log"
}
# every mail WordPress tries to send is noted, and none is sent
cat > "$E2E_WP_CONTENT/mu-plugins/zz-e2e-mail.php" <<'PHP'
<?php
add_filter('pre_wp_mail', function ($r, $a) { file_put_contents(WP_CONTENT_DIR . '/e2e-mail.log', $a['subject'] . "\n", FILE_APPEND); return true; }, 10, 2);
PHP
chmod a+r "$E2E_WP_CONTENT/mu-plugins/zz-e2e-mail.php"
wp eval 'wp_mail("e2e@example.com", "control", "x");' >/dev/null 2>&1
check "pigeonhole: control: a mail WordPress sends is noted"   grep -qx control "$E2E_WP_CONTENT/e2e-mail.log"
rm -f "$E2E_WP_CONTENT/e2e-mail.log"
wp option update comment_moderation 0 >/dev/null; wp option update comment_previously_approved 0 >/dev/null   # WordPress would publish at once
wp option update moderation_notify 1 >/dev/null; wp option update comments_notify 1 >/dev/null               # and send mail about it
PH_POST=$(wp post create --post_title='Takes comments' --post_name=takes-comments --post_status=publish --post_author=1 --comment_status=open --post_content='<!-- wp:paragraph --><p>Open.</p><!-- /wp:paragraph -->' --porcelain)
PH_OTHER=$(wp post create --post_title='Also takes comments' --post_status=publish --post_author=1 --comment_status=open --post_content='x' --porcelain)
PH_CLOSED=$(wp post create --post_title='Closed' --post_status=publish --post_author=1 --comment_status=closed --post_content='x' --porcelain)
PH_DRAFT=$(wp post create --post_title='Draft' --post_status=draft --post_author=1 --comment_status=open --post_content='x' --porcelain)
PH_LOCKED=$(wp post create --post_title='Locked' --post_status=publish --post_author=1 --comment_status=open --post_password=secret --post_content='x' --porcelain)
PH_APPROVED_BEFORE=$(wp comment list --status=approve --format=count)

ph "$PH_POST" 0 Ada ada@example.com https://other.example.com/ada 'MARKER-GOOD a comment with <b>bold</b> in it'; PH_GOOD=$PH_LINE
ph_import hold; PH_C1=$PH_C
check "pigeonhole: a good comment is imported, held ($PH_OUT)" test -n "$PH_C1"
check "pigeonhole: ... not approved, though WordPress's settings would publish it at once" equals "$(ph_field "$PH_C1" comment_approved)" 0
check "pigeonhole: ... as no user"                             equals "$(ph_field "$PH_C1" user_id)" 0
check "pigeonhole: ... dated when the visitor sent it"         equals "$(ph_field "$PH_C1" comment_date_gmt)" "$(php -r 'echo gmdate("Y-m-d H:i:s", (int) $argv[1]);' "$PH_TS")"
check "pigeonhole: ... with no address of the visitor's"       equals "$(ph_field "$PH_C1" comment_author_IP)" ""
check "pigeonhole: ... its allowed markup kept"                contains "$(ph_field "$PH_C1" comment_content)" '<b>bold</b>'
check "pigeonhole: ... its web address, a whole one on another site, kept" equals "$(ph_field "$PH_C1" comment_author_url)" 'https://other.example.com/ada'
check "pigeonhole: ... and its submission's id noted"          equals "$(wp comment meta get "$PH_C1" offprint_pigeonhole_id)" "$(printf '%032x' 1)"
ph_import hold "$PH_GOOD"
check "pigeonhole: the same submission again is the same comment" equals "$PH_OUT" "already $PH_C1"
check "pigeonhole: ... once"                                   equals "$(wp comment list --post_id="$PH_POST" --status=all --format=count)" 1

# Hostile markup, and links to this site itself: the exporter follows those, and one to a page that isn't there (or to
# wp-admin) would fail every publish once the comment was approved.
ph "$PH_POST" 0 Mallory mallory@example.com "$PUBLIC/not-there-either" "MARKER-XSS <script>alert(1)</script><img src=x onerror=alert(2)> <a href=\"javascript:alert(3)\" onclick=\"alert(4)\">one</a> <a href=\"/wp-admin/\">two</a> <a href=\"https://other.example.com/ok\">three</a> <a href=\"$PUBLIC/not-there\">four</a> <a href=\"https://$LOCAL/not-there\">five</a> <blockquote cite=\"$PUBLIC/not-there-cite\">six</blockquote> <iframe src=\"https://other.example.com/\"></iframe> seven $PUBLIC/bare-not-there eight ${PUBLIC#https://}/wp-admin/ nine $LOCAL ten $(printf '%s' "$LOCAL" | sed 's/\./\&#46;/g') <a href=\"https://other.example.com/?$LOCAL\">eleven</a>"
ph_import hold; PH_C2=$PH_C
check "pigeonhole: a hostile comment is imported, held, seconds after the first ($PH_OUT)" equals "$(ph_field "$PH_C2" comment_approved)" 0
PH_STORED=$(ph_field "$PH_C2" comment_content)
for bad in '<script' 'onerror' 'onclick' 'javascript:' '<iframe' '<img' 'href="alert' 'wp-admin' 'not-there' "$LOCAL" "${PUBLIC#https://}" '&#46;' 'other.example.com/?'; do
  check "pigeonhole: ... with no $bad left in what WordPress stored" lacks "$PH_STORED" "$bad"
done
check "pigeonhole: ... each address of this site's own in its words replaced, the words around it kept" \
  sh -c "printf '%s' \"\$1\" | grep -q 'seven \\[a link to this site\\] eight \\[a link to this site\\] nine \\[a link to this site\\] ten \\[a link to this site\\]'" _ "$PH_STORED"
check "pigeonhole: ... its whole link to another site kept"    contains "$PH_STORED" 'href="https://other.example.com/ok"'
check "pigeonhole: ... the words of its other links kept"      sh -c "printf '%s' \"\$1\" | grep -q 'four' && printf '%s' \"\$1\" | grep -q 'six'" _ "$PH_STORED"
check "pigeonhole: ... and its web address, on this site, dropped" equals "$(ph_field "$PH_C2" comment_author_url)" ""

ph "$PH_POST" 0 Spammer spam@example.com '' 'MARKER-SPAM buy things'; ph_import spam; PH_C3=$PH_C
check "pigeonhole: one the Mac sorted as spam goes to the spam list ($PH_OUT)" equals "$(ph_field "$PH_C3" comment_approved)" spam

ph "$PH_CLOSED" 0 Ada ada@example.com '' 'x y z';  ph_refused "a post with comments closed" 'no such public post, or its comments are closed'
ph "$PH_DRAFT" 0 Ada ada@example.com '' 'x y z';   ph_refused "a draft" 'no such public post, or its comments are closed'
ph "$PH_LOCKED" 0 Ada ada@example.com '' 'x y z';  ph_refused "a post behind a password" 'no such public post, or its comments are closed'
ph 999999 0 Ada ada@example.com '' 'x y z';        ph_refused "a post that isn't there" 'no such public post, or its comments are closed'
ph "$PH_POST" "$PH_C1" Grace grace@example.com '' 'a reply too soon'; ph_refused "a reply to a held comment" 'its parent is not an approved comment on that post'
ph "$PH_POST" 999999 Grace grace@example.com '' 'a reply to nothing'; ph_refused "a reply to a comment that isn't there" 'its parent is not an approved comment on that post'
ph_no_mail "about any of those"
wp comment approve "$PH_C1" >/dev/null
rm -f "$E2E_WP_CONTENT/e2e-mail.log"   # (approving by hand tells the post's author: not the import's doing)
ph "$PH_OTHER" "$PH_C1" Grace grace@example.com '' 'a reply elsewhere'; ph_refused "a reply to a comment on another post" 'its parent is not an approved comment on that post'
ph "$PH_POST" "$PH_C1" Grace grace@example.com '' 'MARKER-REPLY a reply'; ph_import hold; PH_C4=$PH_C
check "pigeonhole: a reply to an approved comment is imported, held ($PH_OUT)" equals "$(ph_field "$PH_C4" comment_approved)" 0
check "pigeonhole: ... under its parent"                       equals "$(ph_field "$PH_C4" comment_parent)" "$PH_C1"
# Ada has an approved comment now, and WordPress's settings would let her next one straight through.
ph "$PH_POST" 0 Ada ada@example.com '' 'MARKER-AGAIN a second from an approved author'; ph_import hold; PH_C5=$PH_C
check "pigeonhole: a second comment from an approved author is still held ($PH_OUT)" equals "$(ph_field "$PH_C5" comment_approved)" 0
ph "$PH_POST" 0 '' ada@example.com '' 'x y z';              ph_refused "no name, where the site asks for one" 'this site asks for a name and an email address'
ph "$PH_POST" 0 '   ' ada@example.com '' 'x y z';           ph_refused "a name of spaces, where the site asks for one" 'this site asks for a name and an email address'
ph "$PH_POST" 0 Ada 'not an address' '' 'x y z';            ph_refused "an email address that isn't one" 'its email address is not one'
wp option update comment_registration 1 >/dev/null
ph "$PH_POST" 0 Ada ada@example.com '' 'x y z';            ph_refused "a site that takes comments from its users only" 'this site takes comments from its registered users only'
wp option update comment_registration 0 >/dev/null
ph "$PH_POST" 0 "$LOCAL" local@example.com '' 'MARKER-NAMED a comment from someone named for the local host'; ph_import hold; PH_C6=$PH_C
check "pigeonhole: a commenter named for the local host is imported ($PH_OUT), without that name" equals "$(ph_field "$PH_C6" comment_author)" '[a link to this site]'
ph "$PH_POST" 0 Ada ada@example.com '' '<img src=x> <script></script>'; ph_refused "text that is nothing once filtered" 'nothing is left of its text once filtered'
ph "$PH_POST" 0 Ada ada@example.com https://other.example.com/ada 'MARKER-GOOD a comment with <b>bold</b> in it'; ph_refused "the same text from the same author again" 'comment_duplicate'
ph 0 0 '' '' '' '' canary;                                  ph_refused "a canary is not a comment" 'it is not a checked comment'
ph_import hold 'junk'
check "pigeonhole: refused: junk"                              equals "$PH_OUT" 'refused it is not a checked comment'
ph "$PH_POST" 0 Ada ada@example.com '' 'x y z'; ph_import publish
check "pigeonhole: refused: sorted as something else"          equals "$PH_OUT" 'refused it was sorted as neither hold nor spam'
# This site's own host with one letter written another way, bare in a comment's words. WordPress makes a link of a
# bare address each time it shows a comment (make_clickable), and these three it made into links to this site: the
# first (a browser reads the reference back as the letter) to a page that is not there, which the exporter followed and
# failed on; all three to wp-admin, which bin/check-site refused. One approved comment stopped every publish. The
# import now makes those links itself, and keeps an address only when it is plainly another site's; and export mode
# links nothing more in a comment the import made.
# odd KIND HOST: HOST with its first letter as a character reference, percent-encoded, or fullwidth
odd() { php -r '$h = $argv[2]; $c = ord($h[0]); $r = substr($h, 1);
  echo $argv[1] === "entity" ? "&#$c;$r" : ($argv[1] === "percent" ? sprintf("%%%02x%s", $c, $r) : mb_chr(0xFF00 + $c - 0x20, "UTF-8") . $r);' "$1" "$2"; }
PH_HOST=${PUBLIC#https://}
PH_ODD_IDS=""
for kind in entity percent fullwidth; do
  PH_ODD=$(odd "$kind" "$PH_HOST")
  ph "$PH_POST" 0 "Odd $kind" "odd-$kind@example.org" "https://$PH_ODD/odd-url-$kind" "MARKER-ODD-$kind see https://$PH_ODD/odd-page-$kind and https://$PH_ODD/wp-admin/ now"
  ph_import hold; PH_ODD_IDS="$PH_ODD_IDS $PH_C"
  check "pigeonhole: this site's host with a letter written as $kind: imported, held ($PH_OUT)" equals "$(ph_field "$PH_C" comment_approved)" 0
  PH_STORED=$(ph_field "$PH_C" comment_content)
  check "pigeonhole: ... its words kept"                      contains "$PH_STORED" "https://$PH_ODD/odd-page-$kind"
  check "pigeonhole: ... and no address in any tag of what WordPress stored" lacks "$PH_STORED" 'href='
  check "pigeonhole: ... nor as the commenter's own web address" equals "$(ph_field "$PH_C" comment_author_url)" ""
done
# What else WordPress links in a comment's words: another site's address (kept, as a link made once, at import), one
# that starts www. (the same), an ftp address and an email address (linked by WordPress, so no link here: only a
# whole http(s) address is one), the local host with a letter encoded, and an address inside a link (left as words).
ph "$PH_POST" 0 Carol carol@example.org '' "MARKER-ADJ a https://other.example.org/bare-kept b www.other.example.org/www-kept c ftp://other.example.org/ftp-file d dave@example.org e <a href=\"https://other.example.org/outer\">inside https://$(odd entity "$PH_HOST")/odd-inside a link</a> f https://$(odd entity "$LOCAL")/odd-local g"
ph_import hold; PH_ADJ=$PH_C
PH_STORED=$(ph_field "$PH_ADJ" comment_content)
check "pigeonhole: a bare address of another site is made a link at import ($PH_OUT)" contains "$PH_STORED" '<a href="https://other.example.org/bare-kept"'
check "pigeonhole: ... and one that starts www."               contains "$PH_STORED" '<a href="http://www.other.example.org/www-kept"'
check "pigeonhole: ... the link the commenter wrote is kept"   contains "$PH_STORED" '<a href="https://other.example.org/outer"'
check "pigeonhole: ... and those three are every address in a tag (no ftp, no mailto, nothing of this site's)" \
  equals "$(printf '%s' "$PH_STORED" | grep -o 'href=' | wc -l | tr -d ' ')" 3
check "pigeonhole: ... no mailto"                              lacks "$PH_STORED" 'mailto:'
check "pigeonhole: ... the words all kept"                     sh -c "printf '%s' \"\$1\" | grep -q 'ftp://other.example.org/ftp-file.* d .*dave@example.org.* e .*inside .*odd-inside a link.* f .*odd-local.* g'" _ "$PH_STORED"
check "pigeonhole: ... and no link was made inside the link the commenter wrote" \
  sh -c "printf '%s' \"\$1\" | grep -q '<a href=\"https://other.example.org/outer\"[^>]*>inside [^<]*odd-inside a link</a>'" _ "$PH_STORED"
# The admin screen shows a comment through WordPress's own filters, make_clickable among them, a second time over
# what the import linked: no link inside a link comes of it.
PH_SHOWN=$(wp eval "\$c = get_comment($PH_ADJ); echo apply_filters('comment_text', \$c->comment_content, \$c, array());" 2>/dev/null)
check "pigeonhole: shown in WordPress itself, the link made at import is one link, not a link in a link" \
  equals "$(printf '%s' "$PH_SHOWN" | grep -o '<a href="https://other.example.org/bare-kept"' | wc -l | tr -d ' ') $(printf '%s' "$PH_SHOWN" | grep -c '<a [^>]*><a ')" "1 0"
check "pigeonhole: ... control: WordPress did show it"         contains "$PH_SHOWN" 'MARKER-ADJ'
# A comment the import made whose words changed afterwards, by a route the import never saw (here WP-CLI; an edit in
# wp-admin, another plugin): export mode still links nothing in it.
ph "$PH_POST" 0 Erin erin@example.org '' 'MARKER-RAW to be changed'; ph_import hold; PH_RAW=$PH_C
wp comment update "$PH_RAW" --comment_content="MARKER-RAW see https://$(odd entity "$PH_HOST")/odd-raw and https://$(odd percent "$PH_HOST")/wp-admin/ and https://other.example.org/raw-foreign now" >/dev/null
check "pigeonhole: control: an imported comment's words, changed in WordPress, hold a bare address and no link" \
  sh -c "printf '%s' \"\$1\" | grep -q 'odd-raw' && ! printf '%s' \"\$1\" | grep -q 'href='" _ "$(ph_field "$PH_RAW" comment_content)"
# A post of a type that a plugin registers takes comments like any other: the import loads the site's plugins.
mkdir -p "$E2E_WP_CONTENT/plugins/e2e-books"
cat > "$E2E_WP_CONTENT/plugins/e2e-books/e2e-books.php" <<'PHP'
<?php
/* Plugin Name: E2E Books */
add_action('init', function () { register_post_type('e2e_book', array('public' => true, 'label' => 'Books', 'supports' => array('title', 'editor', 'comments'))); });
PHP
chmod -R a+rX "$E2E_WP_CONTENT/plugins/e2e-books"
wp plugin activate e2e-books >/dev/null
PH_BOOK=$(wp post create --post_type=e2e_book --post_title='A book' --post_status=publish --post_author=1 --comment_status=open --post_content='x' --porcelain)
ph "$PH_BOOK" 0 Ada ada@example.com '' 'MARKER-BOOK a comment on a book'; ph_import hold; PH_C7=$PH_C
check "pigeonhole: a comment on a post of a type a plugin registers is imported, held ($PH_OUT)" equals "$(ph_field "$PH_C7" comment_approved)" 0
check "pigeonhole: ... on that post"                          equals "$(ph_field "$PH_C7" comment_post_ID)" "$PH_BOOK"
wp post delete "$PH_BOOK" --force >/dev/null; wp plugin deactivate e2e-books >/dev/null; rm -rf "$E2E_WP_CONTENT/plugins/e2e-books"
check "pigeonhole: nothing was published by importing: one more approved comment, the one approved here by hand" \
  equals "$(wp comment list --status=approve --format=count)" "$((PH_APPROVED_BEFORE + 1))"
ph_no_mail "about those either"
# Approved, the hostile comment must neither run anything on the public page nor stop the publish.
wp comment approve "$PH_C2" "$PH_C6" >/dev/null
# shellcheck disable=SC2086 # three IDs
wp comment approve $PH_ODD_IDS "$PH_ADJ" "$PH_RAW" >/dev/null
# A comment made in WordPress by another route (the owner's own reply): its bare addresses are linked as ever.
PH_OWNER=$(wp comment create --comment_post_ID="$PH_POST" --comment_author=Owner --comment_author_email=owner@example.org --comment_approved=1 \
  --comment_content="MARKER-OWNER see https://other.example.org/owner-bare and $PUBLIC/closed/ now" --porcelain)
rm -f "$E2E_WP_CONTENT/mu-plugins/zz-e2e-mail.php" "$E2E_WP_CONTENT/e2e-mail.log"
wp post delete "$PH_LOCKED" --force >/dev/null   # (its password form posts to the login page, which the checks refuse)
run_export pigeonhole
PH_PAGE=$(cat "$E2E_EXPORT/pigeonhole/takes-comments/index.html" 2>/dev/null)
check "pigeonhole: with the hostile comment approved, the export still succeeds" equals "$EXPORT_STATUS" 0
[ "$EXPORT_STATUS" = 0 ] || printf '%s\n%s\n' "$EXPORT_OUT" "$EXPORT_ERR" | grep -i error | head -8 | sed 's/^/    pigeonhole export: /'
check "pigeonhole: ... the approved comments are on the page"  sh -c "printf '%s' \"\$1\" | grep -q MARKER-GOOD && printf '%s' \"\$1\" | grep -q MARKER-XSS" _ "$PH_PAGE"
check "pigeonhole: ... the held and spam ones are not"         sh -c "! printf '%s' \"\$1\" | grep -q 'MARKER-REPLY\|MARKER-SPAM\|MARKER-AGAIN'" _ "$PH_PAGE"
check "pigeonhole: ... the one named for the local host is, under its replaced name" contains "$PH_PAGE" 'MARKER-NAMED'
for bad in '<script>alert' 'onerror' 'onclick' 'javascript:' '<iframe' 'href="alert' 'not-there'; do
  check "pigeonhole: ... and the page has no $bad"             lacks "$PH_PAGE" "$bad"
done
for kind in entity percent fullwidth; do
  check "pigeonhole: ... the comment with a letter as $kind is on the page" contains "$PH_PAGE" "MARKER-ODD-$kind"
  check "pigeonhole: ... with no link made of its words"       sh -c "! grep -q 'href=[^>]*odd-page-$kind' \"\$1\"" _ "$E2E_EXPORT/pigeonhole/takes-comments/index.html"
  check "pigeonhole: ... nor of its commenter's web address"   lacks "$PH_PAGE" "odd-url-$kind"
done
check "pigeonhole: ... and no link on the page leads to wp-admin" sh -c "grep -q MARKER-ODD \"\$1\" && ! grep -q 'href=[^>]*wp-admin' \"\$1\"" _ "$E2E_EXPORT/pigeonhole/takes-comments/index.html"
check "pigeonhole: ... the links made at import are on the page" sh -c "printf '%s' \"\$1\" | grep -q '<a href=\"https://other.example.org/bare-kept\"' && printf '%s' \"\$1\" | grep -q '<a href=\"http://www.other.example.org/www-kept\"'" _ "$PH_PAGE"
check "pigeonhole: ... nothing else in that comment is a link (no ftp, no mailto, no address inside a link, no local host)" \
  sh -c "! grep -q 'href=[^>]*\\(ftp-file\\|mailto:\\|odd-inside\\|odd-local\\)' \"\$1\"" _ "$E2E_EXPORT/pigeonhole/takes-comments/index.html"
check "pigeonhole: ... an imported comment changed afterwards is on the page, with no link made of its words" \
  sh -c "grep -q MARKER-RAW \"\$1\" && ! grep -q 'href=[^>]*\\(odd-raw\\|raw-foreign\\)' \"\$1\"" _ "$E2E_EXPORT/pigeonhole/takes-comments/index.html"
check "pigeonhole: ... a comment made in WordPress by another route has its bare addresses linked, as ever" \
  sh -c "printf '%s' \"\$1\" | grep -q '<a href=\"https://other.example.org/owner-bare\"' && printf '%s' \"\$1\" | grep -q \"<a href=\\\"$PUBLIC/closed/\\\"\"" _ "$PH_PAGE"
check "pigeonhole: ... nor any commenter's email address"      never_says "$E2E_EXPORT/pigeonhole" 'ada@example.com\|mallory@example.com'
check_site_as_published "$E2E_EXPORT/pigeonhole" "$WORK/pigeonhole-checked"
PH_CHECK=$?
[ "$PH_CHECK" = 0 ] || printf '%s\n' "$CHECK_OUT" | head -8 | sed 's/^/    pigeonhole check: /'
check "pigeonhole: ... and it passes bin/check-site"           equals "$PH_CHECK" 0

# --- a forms plugin's form, on a site with no pigeonhole --------------------------------------------------------------
# tests/fixtures/forms-standin is a forms plugin's integration with Offprint's forms contract (Forms.php): the handler
# my-forms, its form 3 by a shortcode, and its form 4, which it can't show on a static site. On a site with no
# pigeonhole none of the contract is hooked (each filter gives back what it was given), so it prints both forms as a
# forms plugin does, and nothing of Offprint's is added. Its one other hook, a file of its own to export
# (offprint_export_addresses), is any site's.
FM_PLUGIN="$E2E_WP_CONTENT/plugins/forms-standin"
mkdir -p "$FM_PLUGIN" && cp tests/fixtures/forms-standin/forms-standin.php tests/fixtures/forms-standin/chunk.js "$FM_PLUGIN/" && chmod -R a+rX "$FM_PLUGIN"
wp plugin activate forms-standin >/dev/null
# forms_contact: the page /contact/, with the three forms
forms_contact() { FM_CONTACT=$(wp post create --post_type=page --post_title=Contact --post_name=contact --post_status=publish --post_author=1 --post_content='[my-forms id="3"] [my-forms id="4"] [my-forms id="5"]' --porcelain); }
forms_contact
run_export forms-none
FM_PAGE="$E2E_EXPORT/forms-none/contact/index.html"; FM_HTML=$(cat "$FM_PAGE" 2>/dev/null)
check "forms, no pigeonhole: the export succeeds"             equals "$EXPORT_STATUS" 0
[ "$EXPORT_STATUS" = 0 ] || printf '%s\n%s\n' "$EXPORT_OUT" "$EXPORT_ERR" | grep -i error | head -8 | sed 's/^/    forms, no pigeonhole export: /'
check "forms, no pigeonhole: the plugin's own form is on the page, untouched" contains "$FM_HTML" '<form method="post" action="/contact/" id="my-forms-3" class="my-forms"><p id="field_3_1">'
check "forms, no pigeonhole: ... and its other form, as the plugin shows it" contains "$FM_HTML" '<form method="post" action="/contact/" id="my-forms-4" class="my-forms"><input name="input_1">'
check "forms, no pigeonhole: nothing of Offprint's is added to either" sh -c "! grep -q 'data-offprint-form\|offprint_hp\|This form needs JavaScript' '$FM_PAGE'"
check "forms, no pigeonhole: no description"                  lacks "$FM_HTML" 'class="offprint-form"'
check "forms, no pigeonhole: no block, no loader"             sh -c "! grep -q 'offprint-pigeonhole\|pigeonhole-loader' '$FM_PAGE'"
check "forms, no pigeonhole: the export warns of the form, as of any that posts" contains "$EXPORT_OUT" "Warning: a form posting to $PUBLIC/contact/ is on "
check "forms, no pigeonhole: ... and of no form not shown"    lacks "$EXPORT_OUT" 'is not shown on the static site'
check "forms, no pigeonhole: the file the plugin named, which no page does, is exported, as it is" \
  cmp -s "$E2E_EXPORT/forms-none/wp-content/plugins/forms-standin/chunk.js" tests/fixtures/forms-standin/chunk.js
check "forms, no pigeonhole: ... and the address on another site it named was dropped, not an error" lacks "$EXPORT_OUT" 'elsewhere.js'
wp post delete "$FM_CONTACT" --force >/dev/null; wp plugin deactivate forms-standin >/dev/null

# --- comment forms on the exported pages (a site with a pigeonhole) -------------------------------------------------
# WordPress takes the pigeonhole's path and keys when its container is made, so it is made again here with them (the
# compose file turns the two into constants). Then a post that takes comments shows WordPress's own form, pointed at
# the path, with the keys and the loader; reply links stay on the page; and bin/check-site compares all of it with
# what site.json says. Two public keys made for the tests (tests/pigeonhole-browser.test.js has the same).
PG_DAILY=age1ajjp3mu9nznj5y0gk0hye0v75kcqeda3rq9q0az204f2pp6vtpese0l39k
PG_RECOVERY=age1lcn5lw0px559ch6rctd5wj8t27d7vqasc0xd4wl85f48zlth75nsru089h
E2E_PIGEONHOLE_PATH=/_pigeonhole; E2E_PIGEONHOLE_RECIPIENTS="$PG_DAILY $PG_RECOVERY"
dc up -d --wait wordpress >/dev/null 2>&1
for _ in $(seq 1 60); do wp option get home >/dev/null 2>&1 && break; perl -e 'select(undef,undef,undef,1)'; done
check "comment forms: WordPress, made again, has the pigeonhole's path" equals "$(wp eval 'echo OFFPRINT_PIGEONHOLE_PATH;' 2>/dev/null)" /_pigeonhole
check "comment forms: ... and its keys"                        equals "$(wp eval 'echo OFFPRINT_PIGEONHOLE_RECIPIENTS;' 2>/dev/null)" "$PG_DAILY $PG_RECOVERY"
wp option update thread_comments 1 >/dev/null; wp option update show_avatars 1 >/dev/null; wp option update comment_registration 0 >/dev/null
wp comment approve "$PH_C4" >/dev/null   # the reply to Ada's comment: a thread of two on the page
run_export forms
PG="$E2E_EXPORT/forms"; PG_PAGE="$PG/takes-comments/index.html"; PG_HTML=$(cat "$PG_PAGE" 2>/dev/null)
check "comment forms: the export succeeds"                     equals "$EXPORT_STATUS" 0
[ "$EXPORT_STATUS" = 0 ] || printf '%s\n%s\n' "$EXPORT_OUT" "$EXPORT_ERR" | grep -i error | head -8 | sed 's/^/    comment forms export: /'
PG_BLOCK="<script type=\"application/json\" id=\"offprint-pigeonhole\">{\"path\":\"/_pigeonhole\",\"recipients\":[\"$PG_DAILY\",\"$PG_RECOVERY\"],\"bits\":18}</script>"
PG_FORM=$(grep -o '<form [^>]*data-offprint-pigeonhole[^>]*>' "$PG_PAGE" | head -1)
check "comment forms: a post that takes comments has WordPress's own form, marked ($PG_FORM)" test -n "$PG_FORM"
check "comment forms: ... its address the path"               contains "$PG_FORM" 'action="/_pigeonhole"'
check "comment forms: ... and unable to post by itself: its method is dialog" contains "$PG_FORM" 'method="dialog"'
check "comment forms: ... no form on the page posts"          sh -c "! grep -Eiq \"<form [^>]*method=['\\\"]post\" '$PG_PAGE'"
check "comment forms: ... and there is one such form"         equals "$(grep -o 'data-offprint-pigeonhole' "$PG_PAGE" | wc -l | tr -d ' ')" 1
check "comment forms: ... the block, exactly"                  contains "$PG_HTML" "$PG_BLOCK"
check "comment forms: ... once"                                equals "$(grep -o 'id="offprint-pigeonhole"' "$PG_PAGE" | wc -l | tr -d ' ')" 1
check "comment forms: ... the loader, as a module, from the site's own origin" contains "$PG_HTML" "<script type=\"module\" src=\"$PUBLIC/wp-content/mu-plugins/offprint/pigeonhole-loader.js\"></script>"
check "comment forms: ... the field no person sees"            contains "$PG_HTML" 'name="offprint_hp"'
check "comment forms: ... a line for a reader without scripts" contains "$PG_HTML" 'Without it, this form sends nothing.</p></noscript>'
check "comment forms: ... the post's id and the parent, for the script to read" sh -c "grep -Eq \"name=['\\\"]comment_post_ID['\\\"][^>]*value=['\\\"]$PH_POST['\\\"]\" '$PG_PAGE' && grep -Eq \"name=['\\\"]comment_parent['\\\"]\" '$PG_PAGE'"
check "comment forms: ... and no box to save a name in a cookie" sh -c "! grep -Eq \"name=['\\\"]wp-comment-cookies-consent\" '$PG_PAGE'"
check "comment forms: the loader is exported, the tool's own"  cmp -s "$PG/wp-content/mu-plugins/offprint/pigeonhole-loader.js" "$TOOL/plugin/offprint/pigeonhole-loader.js"
check "comment forms: the script it loads is exported too (the exporter read its name in the loader), the tool's own" cmp -s "$PG/wp-content/mu-plugins/offprint/pigeonhole.js" "$TOOL/plugin/offprint/pigeonhole.js"
PG_REPLIES=$(grep -o '<a [^>]*class="comment-reply-link"[^>]*>' "$PG_PAGE" | wc -l | tr -d ' ')   # (not the link that cancels a reply, whose id ends the same)
PG_APPROVED=$(wp comment list --post_id="$PH_POST" --status=approve --format=count)
check "comment forms: each approved comment has a reply link ($PG_REPLIES for $PG_APPROVED)" equals "$PG_REPLIES" "$PG_APPROVED"
check "comment forms: ... every one to the form on the page"   equals "$(grep -o '<a [^>]*class="comment-reply-link"[^>]*>' "$PG_PAGE" | grep -c 'href="#respond"')" "$PG_APPROVED"
check "comment forms: ... and the link that cancels a reply"    sh -c "grep -q 'id=\"cancel-comment-reply-link\" href=\"#respond\"' '$PG_PAGE'"
check "comment forms: ... naming its comment, for WordPress's reply script" contains "$PG_HTML" "data-commentid=\"$PH_C1\""
check "comment forms: ... which the page loads"                sh -c "grep -q 'comment-reply[^\"]*\\.js' '$PG_PAGE'"
check "comment forms: ... and the export has"                  test -n "$(found_in "$PG" 'comment-reply*.js')"
check "comment forms: with a pigeonhole too, no link is made of an imported comment's words" \
  sh -c "grep -q MARKER-ODD-entity '$PG_PAGE' && grep -q MARKER-RAW '$PG_PAGE' && ! grep -q 'href=[^>]*\\(odd-page\\|odd-raw\\|raw-foreign\\|odd-inside\\|wp-admin\\)' '$PG_PAGE'"
check "comment forms: ... the links made at import are there"  contains "$PG_HTML" '<a href="https://other.example.org/bare-kept"'
check "comment forms: ... and a comment made in WordPress by another route has its bare addresses linked" contains "$PG_HTML" '<a href="https://other.example.org/owner-bare"'
check "comment forms: no address anywhere asks WordPress to reply" never_says "$PG" 'replytocom'
check "comment forms: nothing names WordPress's own comment address" never_says "$PG" 'wp-comments-post'
# (WordPress's own first comment links to gravatar.com as its author's site: a link is not an avatar)
check "comment forms: control: exported with no pigeonhole, the same comments carried avatars" sh -c "grep -rq 'gravatar\\.com/avatar' '$E2E_EXPORT/pigeonhole'"
check "comment forms: no avatar is asked of another site, though the site shows avatars" never_says "$PG" 'gravatar\.com/avatar\|class="avatar'
check "comment forms: a post with comments closed is exported" test -s "$PG/closed/index.html"
check "comment forms: a post with comments closed has no form" lacks "$(cat "$PG/closed/index.html" 2>/dev/null)" '/_pigeonhole'
check "comment forms: ... no block"                            lacks "$(cat "$PG/closed/index.html" 2>/dev/null)" 'offprint-pigeonhole'
check "comment forms: ... and no loader"                       lacks "$(cat "$PG/closed/index.html" 2>/dev/null)" 'pigeonhole-loader'
check "comment forms: the home page has no block"              lacks "$(cat "$PG/index.html" 2>/dev/null)" 'offprint-pigeonhole'
check "comment forms: the exporter says nothing of the comment form" lacks "$EXPORT_OUT" "a form posting to $PUBLIC/_pigeonhole"
check "comment forms: no commenter's email address is in the export" never_says "$PG" 'ada@example.com\|mallory@example.com\|grace@example.com'
CHECK_SITE_PIGEONHOLE_PATH=/_pigeonhole CHECK_SITE_PIGEONHOLE_RECIPIENTS="$PG_DAILY $PG_RECOVERY" check_site_as_published "$PG" "$WORK/forms-checked"
PG_CHECK=$?
[ "$PG_CHECK" = 0 ] || printf '%s\n' "$CHECK_OUT" | head -8 | sed 's/^/    comment forms check: /'
check "comment forms: the export passes bin/check-site, told site.json's path and keys" equals "$PG_CHECK" 0
# site.json changed (the recovery key dropped) and the container not made again: the pages still carry the old keys.
CHECK_SITE_PIGEONHOLE_PATH=/_pigeonhole CHECK_SITE_PIGEONHOLE_RECIPIENTS="$PG_DAILY" check_site_as_published "$PG" "$WORK/forms-stale"
PG_CHECK=$?
check "comment forms: the same export is refused when site.json's keys are others" equals "$PG_CHECK" 1
check "comment forms: ... saying what to do"                   contains "$CHECK_OUT" "takes-comments/index.html: its comment form's settings (the offprint-pigeonhole block) are not right: its keys are not site.json's. WordPress takes these when its container is made: run offprint compose up -d, then publish again."
check_site_as_published "$PG" "$WORK/forms-none"
PG_CHECK=$?
check "comment forms: ... and when site.json has no pigeonhole at all" equals "$PG_CHECK" 1
check "comment forms: ... saying so"                           contains "$CHECK_OUT" 'but site.json has no "pigeonhole" block'
# A site that takes comments from its registered users only: WordPress would show a link to the login page in place
# of the form, which the checks refuse. Nobody is logged in to a static site, so such a site shows no form.
wp option update comment_registration 1 >/dev/null
run_export forms-users
check "comment forms: users only: the export succeeds"         equals "$EXPORT_STATUS" 0
check "comment forms: users only: no form, no block, no link to the login page" sh -c "! grep -rq '/_pigeonhole\|offprint-pigeonhole\|wp-login' '$E2E_EXPORT/forms-users/takes-comments/index.html'"
wp option update comment_registration 0 >/dev/null

# --- a forms plugin's form, on a site with a pigeonhole (the forms contract) -----------------------------------------
# The stand-in again (tests/fixtures/forms-standin), now that the site has a pigeonhole: in export mode it hands
# Offprint each form's tag and describes the form, and says which form it can't show. The tag comes back unable to post
# (the method dialog, the path, the mark, the field no person sees); the page carries the pigeonhole's block and the
# loader once, whether it has a comment form, forms, or both, then one description for each form; and the export warns
# of the form not shown. (What bin/check-site holds such a page to is tested in tests/check-site.test.sh; the export
# is checked at the end.)
wp plugin activate forms-standin >/dev/null
forms_contact
FM_BOTH=$(wp post create --post_title='Form and comments' --post_name=form-and-comments --post_status=publish --post_author=1 --comment_status=open --post_content='[my-forms id="3"] [my-forms id="3"]' --porcelain)
check "forms: control: outside export mode the contract is not there"     equals "$(wp eval 'var_export(apply_filters("offprint_takes_forms", false));' 2>/dev/null)" false
# Forms::form_tag as an integration may call it, with tags the stand-in never makes: WordPress's own HTML API, and the
# pigeonhole's constants, as in export mode. One line each: the case, a tab, then "refused" or the tag made.
FM_TAGS=$(wp eval-file - 2>&1 <<'PHP'
<?php
$refused = array(
	'text after it' => array('<form>x', 'my-forms', '3'),
	'text before it' => array('x<form>', 'my-forms', '3'),
	'a comment before it' => array('<!-- --><form>', 'my-forms', '3'),
	'two form tags' => array('<form><form>', 'my-forms', '3'),
	'a closing tag' => array('</form>', 'my-forms', '3'),
	'a tag not closed' => array('<form', 'my-forms', '3'),
	'another element' => array('<div>', 'my-forms', '3'),
	'nothing' => array('', 'my-forms', '3'),
	'a handler that is not a name' => array('<form>', 'My Forms', '3'),
	'a form that is not a name' => array('<form>', 'my-forms', '3 4'),
);
foreach ($refused as $name => $args) {
	echo $name, "\t", Offprint\Forms::form_tag(...$args) === '' ? 'refused' : 'made', "\n";
}
echo "copies\t", Offprint\Forms::form_tag('<form method="post" METHOD="get" action="/a/" action="/b/" data-offprint-form="other:9" id="f">', 'my-forms', '3'), "\n";
echo "comment mark\t", Offprint\Forms::form_tag('<form data-offprint-pigeonhole="1" id="f" DATA-OFFPRINT-PIGEONHOLE="2">', 'my-forms', '3'), "\n";
// a form the page has said it does not show (an integration describes a form before it asks for its tag)
$said = array(
	'a form said not to be shown' => function () { Offprint\Forms::unsupported('my-forms', '3', 'has-a-captcha'); },
	'a form whose description was not taken' => function () { Offprint\Forms::describe(array('handler' => 'my-forms', 'form' => '3', 'contract' => 2)); },
	'another form said not to be shown' => function () { Offprint\Forms::unsupported('my-forms', '4', 'has-a-captcha'); },
);
foreach ($said as $name => $before) {
	Offprint\Forms::reset();
	$before();
	echo $name, "\t", Offprint\Forms::form_tag('<form>', 'my-forms', '3') === '' ? 'refused' : 'made', "\n";
}
Offprint\Forms::reset();
// WordPress answering a feed (as when the export asks for /feed/): no form, and no words a form shows once sent
$GLOBALS['wp_query']->is_feed = true;
echo "in a feed\t", Offprint\Forms::form_tag('<form>', 'my-forms', '3') === '' ? 'refused' : 'made', "\n";
echo "its words in a feed\t", Offprint\Forms::confirmation('<p>Thanks.</p>', 'my-forms', '3') === '' ? 'refused' : 'made', "\n";
$GLOBALS['wp_query']->is_feed = false;
echo "its words on a page\t", Offprint\Forms::confirmation('<p>Thanks.</p>', 'my-forms', '3') === '' ? 'refused' : 'made', "\n";
PHP
)
for fm_case in 'text after it' 'text before it' 'a comment before it' 'two form tags' 'a closing tag' 'a tag not closed' 'another element' 'nothing' 'a handler that is not a name' 'a form that is not a name' \
  'a form said not to be shown' 'a form whose description was not taken' 'in a feed'; do
  check "forms: the tag is refused, so the form is not printed: $fm_case" sh -c 'printf "%s\n" "$1" | grep -qxF "$2"' _ "$FM_TAGS" "$fm_case"$'\t'refused
done
check "forms: ... but a form beside one not shown is printed" sh -c 'printf "%s\n" "$1" | grep -qxF "$2"' _ "$FM_TAGS" 'another form said not to be shown'$'\t'made
check "forms: no words a form shows once sent, in a feed"       sh -c 'printf "%s\n" "$1" | grep -qxF "$2"' _ "$FM_TAGS" 'its words in a feed'$'\t'refused
check "forms: ... and the same words, on a page"               sh -c 'printf "%s\n" "$1" | grep -qxF "$2"' _ "$FM_TAGS" 'its words on a page'$'\t'made
# fm_tag_of CASE: the opening tag form_tag made for CASE
fm_tag_of() { printf '%s\n' "$FM_TAGS" | awk -F'\t' -v c="$1" '$1 == c { print $2 }' | grep -o '^<form [^>]*>'; }
FM_COPIES=$(fm_tag_of copies)
# fm_count TEXT PATTERN: how many times PATTERN is in TEXT, in either letter case
fm_count() { printf '%s' "$1" | grep -oi "$2" | wc -l | tr -d ' '; }
check "forms: a tag with its method and address twice, and a mark of its own, keeps one of each, the tool's ($FM_COPIES)" \
  equals "$(fm_count "$FM_COPIES" ' method=') $(fm_count "$FM_COPIES" ' action=') $(fm_count "$FM_COPIES" ' data-offprint-form=')" "1 1 1"
check "forms: ... the method dialog, the path, and the form's own name" \
  sh -c 'printf "%s" "$1" | grep -q "method=\"dialog\"" && printf "%s" "$1" | grep -q "action=\"/_pigeonhole\"" && printf "%s" "$1" | grep -q "data-offprint-form=\"my-forms:3\""' _ "$FM_COPIES"
FM_MARKED=$(fm_tag_of 'comment mark')
check "forms: a tag that carries the comment form's mark loses it, every copy ($FM_MARKED)" \
  sh -c 'printf "%s" "$1" | grep -q "data-offprint-form=\"my-forms:3\"" && ! printf "%s" "$1" | grep -qi "data-offprint-pigeonhole"' _ "$FM_MARKED"
check "forms: ... and the owner's own WordPress shows the plugin's form as it is" \
  contains "$(fetch_with "" /contact/)" '<form method="post" action="/contact/" id="my-forms-3" class="my-forms"><p id="field_3_1">'
run_export forms-contract
FM="$E2E_EXPORT/forms-contract"; FM_PAGE="$FM/contact/index.html"; FM_HTML=$(cat "$FM_PAGE" 2>/dev/null)
check "forms: the export succeeds"                             equals "$EXPORT_STATUS" 0
[ "$EXPORT_STATUS" = 0 ] || printf '%s\n%s\n' "$EXPORT_OUT" "$EXPORT_ERR" | grep -i error | head -8 | sed 's/^/    forms export: /'
FM_FORM=$(grep -o '<form [^>]*data-offprint-form="my-forms:3"[^>]*>' "$FM_PAGE" | head -1)
check "forms: the plugin's form is on the page, marked with its name ($FM_FORM)" test -n "$FM_FORM"
check "forms: ... unable to post by itself: its method is dialog" contains "$FM_FORM" 'method="dialog"'
check "forms: ... its address the path"                       contains "$FM_FORM" 'action="/_pigeonhole"'
check "forms: ... novalidate"                                  contains "$FM_FORM" ' novalidate'
check "forms: ... its own id and class kept, for the plugin's scripts and styles" sh -c 'printf "%s" "$1" | grep -q "id=\"my-forms-3\"" && printf "%s" "$1" | grep -q "class=\"my-forms\""' _ "$FM_FORM"
check "forms: ... the field no person sees, just inside it"    contains "$FM_HTML" "$FM_FORM"'<p style="position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden" aria-hidden="true"><label>Leave this field empty <input type="text" name="offprint_hp" value="" tabindex="-1" autocomplete="off"></label></p>'
check "forms: ... then a line for a reader without scripts"    contains "$FM_HTML" 'autocomplete="off"></label></p><noscript><p>This form needs JavaScript: what you write is encrypted in your browser before it is sent. Without it, this form sends nothing.</p></noscript><p id="field_3_1">'
check "forms: ... and no form on the page posts"               sh -c "! grep -Eiq \"<form [^>]*method=['\\\"]?post\" '$FM_PAGE'"
check "forms: its confirmation is on the page, hidden, marked with the form's name" contains "$FM_HTML" '<div hidden data-offprint-form-confirmation="my-forms:3"><p>Thanks: it has been sent.</p></div>'
# DESC: how many descriptions the page has, the first one's form, and whether it is one Form_Description passes, unchanged
FM_DESC=$(php -r 'require $argv[2] . "/plugin/offprint/src/Form_Description.php";
  preg_match_all("~<script type=\"application/json\" class=\"offprint-form\" data-offprint-form=\"([^\"]*)\">(.*?)</script>~s", (string) file_get_contents($argv[1]), $m);
  $d = json_decode($m[2][0] ?? "", true);
  echo count($m[1]), " ", $m[1][0] ?? "-", " ", is_array($d) && Offprint\Form_Description::checked($d) === $d ? count($d["fields"]) . " fields, as checked" : "not as checked";' "$FM_PAGE" "$TOOL")
check "forms: the page has one description, the plugin's, as checked ($FM_DESC)" equals "$FM_DESC" '1 my-forms:3 4 fields, as checked'
check "forms: the page has no comment form (comments are closed on it), and still the block, exactly" contains "$FM_HTML" "$PG_BLOCK"
check "forms: ... once"                                        equals "$(grep -o 'id="offprint-pigeonhole"' "$FM_PAGE" | wc -l | tr -d ' ')" 1
check "forms: ... and the loader, once"                        equals "$(grep -oF "<script type=\"module\" src=\"$PUBLIC/wp-content/mu-plugins/offprint/pigeonhole-loader.js\"></script>" "$FM_PAGE" | wc -l | tr -d ' ')" 1
check "forms: ... the description after both" \
  equals "$(php -r '$h = (string) file_get_contents($argv[1]); $a = strpos($h, "id=\"offprint-pigeonhole\""); $b = strpos($h, "pigeonhole-loader.js"); $c = strpos($h, "class=\"offprint-form\""); echo $a !== false && $b !== false && $c !== false && $a < $b && $b < $c ? "in order" : "not";' "$FM_PAGE")" "in order"
check "forms: the form it can't show is not on the page"       lacks "$FM_HTML" 'my-forms-4'
check "forms: ... the page says so, and why"                   contains "$FM_HTML" '<template data-offprint-form-unsupported="my-forms:4" data-why="has-a-captcha"></template>'
check "forms: ... after its doctype, which nothing comes before" \
  equals "$(php -r '$h = (string) file_get_contents($argv[1]); $d = stripos($h, "<!DOCTYPE html>"); $t = strpos($h, "<template data-offprint-form-unsupported"); echo $d !== false && $t !== false && $d < $t && trim(substr($h, 0, $d)) === "" ? "after" : "not";' "$FM_PAGE")" after
check "forms: the export warns of it"                          contains "$EXPORT_OUT" "Warning: a form (my-forms:4) is not shown on the static site: has-a-captcha; first seen on $PUBLIC/contact/"
check "forms: ... once"                                        equals "$(printf '%s\n' "$EXPORT_OUT" | grep -c 'a form (my-forms:4) is not shown on the static site')" 1
check "forms: a description Offprint can't take is dropped, and the page says so" contains "$FM_HTML" '<template data-offprint-form-unsupported="my-forms:5" data-why="bad-description"></template>'
check "forms: ... and the export warns of it"                  contains "$EXPORT_OUT" "Warning: a form (my-forms:5) is not shown on the static site: bad-description; first seen on $PUBLIC/contact/"
check "forms: the exporter says nothing of the form made unable to post" lacks "$EXPORT_OUT" "a form posting to $PUBLIC/_pigeonhole"
check "forms: ... nor of the form as the plugin wrote it, which no page has" lacks "$EXPORT_OUT" "a form posting to $PUBLIC/contact/"
FM_BOTH_PAGE="$FM/form-and-comments/index.html"
check "forms and comments: a post with both has the comment form, marked" equals "$(grep -o '<form [^>]*data-offprint-pigeonhole' "$FM_BOTH_PAGE" | wc -l | tr -d ' ')" 1
check "forms and comments: ... the plugin's form twice"        equals "$(grep -o '<form [^>]*data-offprint-form="my-forms:3"' "$FM_BOTH_PAGE" | wc -l | tr -d ' ')" 2
check "forms and comments: ... one description for the two"    equals "$(grep -o 'class="offprint-form"' "$FM_BOTH_PAGE" | wc -l | tr -d ' ')" 1
check "forms and comments: ... the block, exactly, once"       equals "$(grep -oF "$PG_BLOCK" "$FM_BOTH_PAGE" | wc -l | tr -d ' ')" 1
check "forms and comments: ... and the loader once"            equals "$(grep -o 'pigeonhole-loader.js' "$FM_BOTH_PAGE" | wc -l | tr -d ' ')" 1
check "forms and comments: ... and no form there posts"        sh -c "! grep -Eiq \"<form [^>]*method=['\\\"]?post\" '$FM_BOTH_PAGE'"
# A form whose description Offprint could not take is not printed: the plugin describes it first, and its tag then
# comes back '' (a form that looks usable and sends nothing is worse than none). Nor is any form printed in the feed,
# which carries the post's content: no feed reader runs the script.
check "forms: the form whose description Offprint couldn't take is not on the page (its tag was refused)" \
  sh -c '! printf "%s" "$1" | grep -q "data-offprint-form=\"my-forms:5\"\|id=\"my-forms-5\""' _ "$FM_HTML"
FM_FEED=$(cat "$FM/feed/index.xml" 2>/dev/null)
check "forms: the feed has the post with the form"             contains "$FM_FEED" '/form-and-comments/'
check "forms: ... but not the form, its description or its words once sent: none is printed in a feed" lacks "$FM_FEED" 'data-offprint-form'
check "forms: ... nor the plugin's fields"                     lacks "$FM_FEED" 'name="input_1"'
# The export, checked as a publish checks it (bin/check-site-pigeonhole.php): every page of a real theme's, the
# contact page's form 3, the page with the form twice and the comment form beside it, and the feed.
CHECK_SITE_PIGEONHOLE_PATH=/_pigeonhole CHECK_SITE_PIGEONHOLE_RECIPIENTS="$PG_DAILY $PG_RECOVERY" check_site_as_published "$FM" "$WORK/forms-contract-checked"
FM_CHECK=$?; FM_LINES=$(printf '%s\n' "$CHECK_OUT" | grep -v '^warning: \|PATH entries left out')   # (its refusals, not a warning)
check "forms: the export passes bin/check-site, as a publish checks it" equals "$FM_CHECK" 0
check "forms: ... with no line refused ($FM_LINES)"           equals "$FM_LINES" ''
# The same site with search on: a post with the plugin's form (and comments open) is in the index and its batch, marked,
# but no file of search's holds a form of the plugin's, its description, its words once sent, or the pigeonhole's block:
# what the script inserts into /search/ never carries a form past the checks a page's forms get, and search's pages
# print none, as a feed prints none.
se_export forms-search on
check "forms, search on: the export succeeds"            equals "$EXPORT_STATUS" 0
[ "$EXPORT_STATUS" = 0 ] || printf '%s\n' "$EXPORT_OUT" | grep '^Error' | head -8 | sed 's/^/    forms, search on: /'
check "forms, search on: the post with the form is in the index" contains " $(se_ids "$SE") " " $FM_BOTH "
FM_BATCH=$(se_post "$SE" "$FM_BOTH" batch)
check "forms, search on: ... and its batch shows it, marked" contains " $(sr_marks "$SE/search/batch/$FM_BATCH.html") " " $FM_BOTH "
check "forms, search on: control: its own page has the form" grep -q 'data-offprint-form="my-forms:3"' "$SE/form-and-comments/index.html"
check "forms, search on: no file of search's has the plugin's form, its description or its words once sent" \
  sh -c '! grep -rlq "data-offprint-form\|my-forms-3\|class=\"offprint-form\"\|name=\"input_1\"" "$1/search"' _ "$SE"
check "forms, search on: ... nor the pigeonhole's block or the loader" sh -c '! grep -rlq "offprint-pigeonhole\|pigeonhole-loader" "$1/search"' _ "$SE"
check "forms, search on: ... nor the plugin's form as it writes it" sh -c '! grep -rq "action=\"/contact/\"" "$1/search"' _ "$SE"
check "forms, search on: the index has no word of the form" lacks "$(se_post "$SE" "$FM_BOTH" content)" "Leave this field empty"
SE_PROBLEMS=$(se_problems "$SE")
check "forms, search on: the Mac's check of the index finds nothing ($SE_PROBLEMS)" equals "$SE_PROBLEMS" ""
se_checked "forms, search on: the export"
CHECK_SITE_PIGEONHOLE_PATH=/_pigeonhole CHECK_SITE_PIGEONHOLE_RECIPIENTS="$PG_DAILY $PG_RECOVERY" CHECK_SITE_SEARCH=on \
  check_site_as_published "$SE" "$WORK/forms-search-checked"
SE_CHECK=$?; SE_LINES=$(printf '%s\n' "$CHECK_OUT" | grep -v '^warning: \|PATH entries left out' | head -8 | paste -sd'|' -)
check "forms, search on: the export passes the whole of bin/check-site, as a publish checks it, told search is on ($SE_LINES)" equals "$SE_CHECK|$SE_LINES" "0|"

# --- a collected form, handed to the plugin that answers for it (wp offprint import-submission) ----------------------
# What offprint collect hands WordPress for a form: the same import, which asks offprint_import_form (Form_Import), as no
# user, with the submission's six keys; the stand-in answers for my-forms. Its answer becomes the import's one line, the
# same id twice is "already", and with no plugin answering, "unhandled". An integration is a plugin WordPress can write:
# a mu-plugin here answers as a careless or hostile one would, for handlers of its own. What it prints into the
# import's buffer is never printed; one that throws, answers in a shape this Offprint doesn't know, ends that buffer, or
# leaves one that can't be ended, is no answer; and whatever it printed, the last line on standard output is then the
# import's own fixed one (no answer), even when it exits (a shutdown function, armed while it is asked, prints it).
FM_N=0
# fm_line HANDLER: one checked form's line, with an id of its own, as lib/pigeonhole.php prints it, as FM_LINE
fm_line() {
  FM_N=$((FM_N + 1))
  FM_LINE=$(FM_ID=$(printf 'f%031x' "$FM_N") PH_TS="$PH_TS" php -r 'require $argv[1];
    echo offprint_pigeonhole_line(["v" => 1, "kind" => "form", "id" => getenv("FM_ID"), "ts" => (int) getenv("PH_TS"), "page" => "/contact/",
      "fields" => ["handler" => $argv[2], "form" => "3", "hp" => "", "elapsed" => 42, "values" => ["input_1" => "Ada", "7" => "seven", "input_4" => ["news", "events"]]]]), "\n";' \
    "$TOOL/lib/pigeonhole.php" "$1")
}
# fm_stdout SORTED [WP-CLI ARGS...]: all the import prints on standard output for FM_LINE (as offprint collect reads it), as FM_OUT
fm_stdout() { FM_OUT=$(printf '%s\n' "$FM_LINE" | dc exec -T -u www-data wordpress wp offprint import-submission --sorted="$@" 2>/dev/null); }
FM_SEEN="$E2E_WP_CONTENT/e2e-form-import.log"
cat > "$E2E_WP_CONTENT/mu-plugins/zz-e2e-form-import.php" <<'PHP'
<?php
// Notes who asks, and what an integration is handed; and answers as a careless or hostile integration would, for
// handlers of its own. Before the stand-in (10): for my-forms it gives back what it was given.
add_filter('offprint_import_form', function ($answer, $submission = array(), $sorted = '') {
	$values = is_array($submission) ? ($submission['values'] ?? null) : null;
	file_put_contents(WP_CONTENT_DIR . '/e2e-form-import.log', get_current_user_id() . ' ' . implode(',', array_keys((array) $submission)) . ' ' . $sorted
		. ' ' . (is_array($values) ? implode(',', array_map(fn ($k) => gettype($k) . ':' . $k, array_keys($values))) : 'none') . "\n", FILE_APPEND);
	switch (is_array($submission) ? ($submission['handler'] ?? '') : '') {
		case 'e2e-prints': echo "imported 9 hold\n"; return $answer;
		case 'e2e-throws': echo "imported 9 hold\n"; throw new RuntimeException('imported 9 hold');
		case 'e2e-exits': echo "imported 9 hold\n"; exit(0);
		case 'e2e-text': return array('result' => 'already', 'ref' => '9');
		case 'e2e-ends-throws': ob_end_clean(); echo "imported 9 hold\n"; throw new RuntimeException('x');
		case 'e2e-ends-exits': ob_end_clean(); echo "imported 9 hold\n"; exit(0);
		case 'e2e-ends-answers': ob_end_clean(); echo "imported 9 hold\n"; return array('result' => 'already', 'ref' => 9);
		case 'e2e-stuck': ob_start(null, 0, PHP_OUTPUT_HANDLER_STDFLAGS & ~PHP_OUTPUT_HANDLER_REMOVABLE); echo "imported 9 hold\n"; return array('result' => 'already', 'ref' => 9);
	}
	return $answer;
}, 5, 3);
PHP
chmod a+r "$E2E_WP_CONTENT/mu-plugins/zz-e2e-form-import.php"; rm -f "$FM_SEEN"
fm_line my-forms; FM_FIRST=$FM_LINE
ph_import hold "$FM_FIRST"; FM_REF=$(printf '%s' "$PH_OUT" | sed -n 's/^imported \([0-9][0-9]*\) hold$/\1/p')
check "forms, collected: a form is handed to the plugin that answers for it, and imported, held ($PH_OUT)" test -n "$FM_REF"
check "forms, collected: ... asked as no user, with exactly the six keys, and the sorter's word" \
  equals "$(head -n 1 "$FM_SEEN" 2>/dev/null | cut -d' ' -f1-3)" "0 handler,form,id,ts,page,values hold"
check "forms, collected: ... its values by name (a name of digits an integer key, as PHP makes it)" \
  equals "$(head -n 1 "$FM_SEEN" 2>/dev/null | cut -d' ' -f4)" "string:input_1,integer:7,string:input_4"
ph_import hold "$FM_FIRST"
check "forms, collected: the same submission again is already that entry ($PH_OUT)" equals "$PH_OUT" "already $FM_REF"
fm_line my-forms; ph_import spam "$FM_LINE"
check "forms, collected: one the Mac sorted as spam, imported as spam ($PH_OUT)" sh -c 'printf "%s" "$1" | grep -Eqx "imported [0-9]+ spam"' _ "$PH_OUT"
fm_line my-forms; rm -f "$FM_SEEN"; fm_stdout hold --user=1
check "forms, collected: run as a user, it is still asked as no user ($FM_OUT)" equals "$(cut -d' ' -f1 "$FM_SEEN" 2>/dev/null)" 0
fm_line e2e-prints; fm_stdout hold
check "forms, collected: what an integration prints is not printed: one line, the import's" equals "$FM_OUT" "unhandled"
fm_line e2e-throws; fm_stdout hold
check "forms, collected: an integration that prints an answer, then throws: the import's no answer, alone" equals "$FM_OUT" "no answer"
FM_ERR=$(printf '%s\n' "$FM_LINE" | dc exec -T -u www-data wordpress wp offprint import-submission --sorted=hold 2>&1 >/dev/null)
check "forms, collected: ... and the import says why, on standard error ($FM_ERR)" contains "$FM_ERR" "gave no answer this Offprint knows"
fm_line e2e-exits; fm_stdout hold
check "forms, collected: an integration that prints an answer, then exits: the import's no answer, alone" equals "$FM_OUT" "no answer"
fm_line e2e-text; fm_stdout hold
check "forms, collected: an answer whose number is text is no answer" equals "$FM_OUT" "no answer"
fm_line e2e-ends-throws; fm_stdout hold
check "forms, collected: an integration that ends the import's buffer, prints an answer, then throws: no answer, last" \
  equals "$FM_OUT" "$(printf 'imported 9 hold\nno answer')"
fm_line e2e-ends-exits; fm_stdout hold
check "forms, collected: ... prints an answer, then exits: no answer, last" equals "$FM_OUT" "$(printf 'imported 9 hold\nno answer')"
fm_line e2e-ends-answers; fm_stdout hold
check "forms, collected: ... prints an answer, then answers: no answer, last" equals "$FM_OUT" "$(printf 'imported 9 hold\nno answer')"
fm_line e2e-stuck; fm_stdout hold
check "forms, collected: an integration that leaves a buffer that can't be ended: the import ends, with no line of a known shape ($FM_OUT)" \
  sh -c '! printf "%s\n" "$1" | tail -n 1 | grep -Eq "^(imported|already|refused|unhandled)"' _ "$FM_OUT"
wp plugin deactivate forms-standin >/dev/null
fm_line my-forms; ph_import hold "$FM_LINE"
check "forms, collected: with the plugin inactive, nobody answers: unhandled ($PH_OUT)" equals "$PH_OUT" "unhandled"
rm -f "$E2E_WP_CONTENT/mu-plugins/zz-e2e-form-import.php" "$FM_SEEN"

wp post delete "$FM_CONTACT" "$FM_BOTH" --force >/dev/null; rm -rf "$FM_PLUGIN"

# --- the admin bar, for a site that takes comments ---------------------------------------------------------------
# How many comments the Mac has fetched and not opened, when, and how the last check went (from two small files the
# Mac writes in var/: here the test writes them), and the "Check for comments and forms" button, which writes a collect request
# into the inbox and asks for no publish.
CREQ="$E2E_INBOX/collect-request"; FETCHED="$E2E_PUBLISH/pigeonhole-fetch.json"; COLLECTED="$E2E_PUBLISH/pigeonhole.json"
rm -f "$REQ" "$CREQ" "$FETCHED" "$COLLECTED"; fresh
wp user create e2e-author e2e-author@example.com --role=author --user_pass="$ADMIN_PASSWORD" >/dev/null 2>&1
BAR=$(bar)
check "comments in the admin bar: no PHP notices"             lacks "$BAR" "php:"
check "comments in the admin bar: nothing fetched yet: none wait" equals "$(field comments "$BAR" | head -1)" "Comments: none waiting to be checked."
check "comments in the admin bar: ... and it says the agent fetches" contains "$(field comments "$BAR")" "Nothing has been fetched yet. The Mac's agent fetches every five minutes (offprint install-agent)."
check "comments in the admin bar: ... nothing beside the title" equals "$(field count "$BAR")" ""
check "comments in the admin bar: the Check for comments and forms button" equals "$(field collect "$BAR")" "Check for comments and forms"
check "comments in the admin bar: ... posts to admin-post.php, for its own action" contains "$BAR" 'name="action" value="offprint_collect"'
check "comments in the admin bar: ... the Publish Site button is still there" equals "$(field button "$BAR")" "Publish Site"
check "comments in the admin bar: a user who can publish but not moderate sees the node, and nothing about comments" \
  sh -c 'printf "%s" "$1" | grep -q "^button: Publish Site" && ! printf "%s" "$1" | grep -q "omments"' _ "$(publish_php bar --user=e2e-author)"
check "comments in the admin bar: a user who can't publish gets no node" equals "$(publish_php bar --user=e2e-contrib)" "no node"
NOW=$(date +%s)
printf '{"fetched_at":%s,"ok":true,"fetched":3,"damaged":0,"left":0,"waiting":3,"reason":""}\n' "$((NOW - 60))" > "$FETCHED"; chmod a+r "$FETCHED"
BAR=$(bar)
check "comments in the admin bar: three fetched: said under the node" equals "$(field comments "$BAR" | head -1)" "Comments: 3 have arrived on the Mac and wait to be checked."
check "comments in the admin bar: ... and beside the title"    contains "$(field count "$BAR")" "3 comments to check"
check "comments in the admin bar: ... with when they were fetched" contains "$(field comments "$BAR" | sed -n 2p)" "Last fetched at "
printf '{"collected_at":%s,"imported":2,"spam":1,"already":0,"canaries":0,"rejected":0,"damaged":0,"failed":0,"waiting":0}\n' "$((NOW - 10))" > "$COLLECTED"; chmod a+r "$COLLECTED"
BAR=$(bar)
check "comments in the admin bar: after a collection: none wait" equals "$(field comments "$BAR" | head -1)" "Comments: none waiting to be checked."
check "comments in the admin bar: ... and how it went"         contains "$(field comments "$BAR" | sed -n 3p)" ": 2 are in the moderation queue; 1 went to spam."
# Forms: what waits told apart by size (the Mac writes the counts of each kind), and what a collection did with them.
printf '{"fetched_at":%s,"ok":true,"fetched":3,"damaged":0,"left":0,"waiting":3,"waiting_comments":2,"waiting_forms":1,"reason":""}\n' "$((NOW - 5))" > "$FETCHED"
BAR=$(bar)
check "forms in the admin bar: two comments and a form fetched: said under the node" equals "$(field comments "$BAR" | head -1)" "Comments and forms: 2 comments and 1 form submission have arrived on the Mac and wait to be checked."
check "forms in the admin bar: ... and beside the title, as one count" contains "$(field count "$BAR")" "3 to check"
printf '{"collected_at":%s,"imported":1,"spam":0,"already":0,"canaries":0,"rejected":0,"damaged":0,"failed":0,"waiting":1,"waiting_comments":0,"waiting_forms":1,"forms":1,"forms_spam":0,"forms_problem":1,"unhandled":1}\n' "$((NOW - 1))" > "$COLLECTED"
BAR=$(bar)
check "forms in the admin bar: after a collection, what it did with forms, and what to do" contains "$(field comments "$BAR")" "Forms: a submission for a form no active plugin answers for waits on the Mac: activate the plugin that makes the form, then check again."
printf '{"collected_at":%s,"imported":2,"spam":1,"already":0,"canaries":0,"rejected":0,"damaged":0,"failed":0,"waiting":0}\n' "$((NOW - 10))" > "$COLLECTED"
printf '{"fetched_at":%s,"ok":false,"fetched":0,"damaged":0,"left":0,"waiting":"<img src=x onerror=alert(1)>","reason":"<script>alert(1)</script>"}\n' "$NOW" > "$FETCHED"
BAR=$(bar)
check "comments in the admin bar: a fetch file with markup in it is not believed" contains "$(field comments "$BAR")" "couldn't be read; the next fetch writes it again."
check "comments in the admin bar: ... and none of it reaches the page" sh -c '! printf "%s" "$1" | grep -q "<img\|<script>alert\|onerror"' _ "$BAR"
printf '{"fetched_at":%s,"ok":false,"fetched":0,"damaged":0,"left":0,"waiting":1,"reason":"unreachable"}\n' "$NOW" > "$FETCHED"
BAR=$(bar)
check "comments in the admin bar: a fetch that failed says why, and what to run" contains "$(field comments "$BAR")" "failed: the pigeonhole's server couldn't be reached. On the Mac: offprint pigeonhole doctor."
# The button, through the web.
ADMIN_AUTH=$(publish_php auth e2e-admin); ADMIN_COOKIE=$(echo "$ADMIN_AUTH" | sed -n 1p); ADMIN_STATUS=$(echo "$ADMIN_AUTH" | sed -n 3p); ADMIN_COLLECT=$(echo "$ADMIN_AUTH" | sed -n 5p)
AUTHOR_AUTH=$(publish_php auth e2e-author); AUTHOR_COOKIE=$(echo "$AUTHOR_AUTH" | sed -n 1p); AUTHOR_COLLECT=$(echo "$AUTHOR_AUTH" | sed -n 5p)
check "Check for comments: refuses a wrong nonce" \
  equals "$(fetch_with "" "$POST" -H "$ADMIN_COOKIE" --data "action=offprint_collect&offprint_nonce=wrong" -o /dev/null -w '%{http_code}')" 403
check "Check for comments: ... which asks nothing"             test ! -e "$CREQ"
check "Check for comments: refuses the Publish Site button's nonce" \
  equals "$(fetch_with "" "$POST" -H "$ADMIN_COOKIE" --data "action=offprint_collect&offprint_nonce=$ADMIN_ASK" -o /dev/null -w '%{http_code}')" 403
check "Check for comments: refuses a user who may not moderate comments" \
  equals "$(fetch_with "" "$POST" -H "$AUTHOR_COOKIE" --data "action=offprint_collect&offprint_nonce=$AUTHOR_COLLECT" -o /dev/null -w '%{http_code}')" 403
check "Check for comments: ... which asks nothing either"      test ! -e "$CREQ"
check "Check for comments: refuses a logged-out request"       test "$(fetch_with "" "$POST" --data "action=offprint_collect&offprint_nonce=$ADMIN_COLLECT" -o /dev/null -w '%{http_code}')" != 302
check "Check for comments: ... which asks nothing either"      test ! -e "$CREQ"
check "Check for comments: asks, then goes back to the page it was on" \
  equals "$(fetch_with "" "$POST" -H "$ADMIN_COOKIE" -H "Referer: https://$LOCAL/wp-admin/edit-comments.php" \
    --data "action=offprint_collect&offprint_nonce=$ADMIN_COLLECT" -o /dev/null -w '%{http_code} %{redirect_url}')" "302 https://$LOCAL/wp-admin/edit-comments.php"
check "Check for comments: the request is one line: a time, and that the button asked" sh -c "grep -Eqx '[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9:]{8}Z button' '$CREQ'"
check "Check for comments: nothing else is left in the inbox"  equals "$(ls -A "$E2E_INBOX")" "collect-request"
check "Check for comments: it asks for no publish"             not_asked
BAR=$(bar)
check "comments in the admin bar: while the request waits: checking" equals "$(field comments "$BAR" | head -1)" "Comments: checking…"
JSON=$(fetch_with "" "$AJAX&nonce=$ADMIN_STATUS" -H "$ADMIN_COOKIE")
check "status action: has the comments part, as text"         equals "$(php -r '$j = json_decode( stream_get_contents( STDIN ), true ); echo $j["data"]["comments"]["lines"][0] ?? "", "|", var_export( $j["data"]["comments"]["pending"] ?? null, true ), "|", var_export( $j["data"]["poll"] ?? null, true );' <<<"$JSON")" "Comments: checking…|true|true"
check "status action: a user who may not moderate gets no comments part" \
  equals "$(fetch_with "" "$AJAX&nonce=$(echo "$AUTHOR_AUTH" | sed -n 3p)" -H "$AUTHOR_COOKIE" | php -r '$j = json_decode( stream_get_contents( STDIN ), true ); echo isset( $j["data"]["title"] ) && ! isset( $j["data"]["comments"] ) ? "none" : "some";')" none
check "export mode with a cookie: nothing about comments, and no button" lacks "$(fetch / -H "$ADMIN_COOKIE")" "offprint_collect"
rm -f "$CREQ" "$FETCHED" "$COLLECTED"

# --- search: the static search finds what WordPress finds, in WordPress's order -----------------------------------------
# Posts of plain text (so the text WordPress searches and the text a page shows agree), each on a date of its own, with
# titles, excerpts and content chosen so that every group of parse_search_order occurs (phrase in the title; every term
# in it; any term in it; phrase in the excerpt; in the content; the rest). For each line of tests/fixtures/search-words.txt,
# WordPress's own ids (WP_Query, as no user, as a request's slashed words) and match.js's over the exported index
# (tests/search-compare.mjs) must be the same, in order: where two results share a date WordPress leaves the order to
# MySQL, so such a search is compared as a set. Every id WordPress finds must be in the index (only a post whose page
# was exported is there, and these are all linked). The one difference by design is shown, not failed: a word only in
# a post's markup (a block's class) is stored text WordPress searches and no page shows.
sc_post() { wp post create --post_title="$1" --post_excerpt="$2" --post_content="$3" --post_date="$4" --post_status=publish --post_author=1 --porcelain; }
sc_post 'Quokka wombat festival' '' 'Plain words.' '2019-01-01 10:00:00' >/dev/null
sc_post 'Wombat and the quokka' '' 'Plain words.' '2019-02-01 10:00:00' >/dev/null
sc_post 'Quokka diary' '' 'A wombat joined in.' '2019-03-01 10:00:00' >/dev/null
sc_post 'Marsupial notes A' 'The quokka wombat parade' 'Plain words.' '2019-04-01 10:00:00' >/dev/null
sc_post 'Marsupial notes B' '' 'A quokka wombat picnic.' '2019-05-01 10:00:00' >/dev/null
sc_post 'Marsupial notes C' '' 'Wombat then later the quokka.' '2019-06-01 10:00:00' >/dev/null
sc_post 'Marsupial notes D' '' 'Only wombat here.' '2019-07-01 10:00:00' >/dev/null
sc_post 'Marsupial notes E' 'quokka' 'wombat' '2019-08-01 10:00:00' >/dev/null
sc_post 'Wombat quokka club' '' 'Plain words.' '2019-09-01 10:00:00' >/dev/null
sc_post 'Numbat' '' 'Plain words.' '2020-01-01 10:00:00' >/dev/null
sc_post 'Numbats rule' '' 'Plain words.' '2020-02-01 10:00:00' >/dev/null
sc_post 'Sleeping' '' 'The numbat sleeps all day.' '2020-03-01 10:00:00' >/dev/null
sc_post 'Waking' 'A numbat wakes' 'Plain words.' '2020-04-01 10:00:00' >/dev/null
sc_post 'Kookaburra' '' 'Plain words.' '2020-05-01 10:00:00' >/dev/null
sc_post 'Kookaburra laughs' '' 'Plain words.' '2020-06-01 10:00:00' >/dev/null
sc_post 'Hidden bilby' '' 'The bilby digs.' '2020-07-01 10:00:00' >/dev/null
sc_post 'Ten words' '' 'quokka wombat numbat dingo bilby kookaburra emu wallaby koala echidna' '2020-08-01 10:00:00' >/dev/null
sc_post 'Crème brûlée wombat' '' 'Plain words.' '2020-09-01 10:00:00' >/dev/null
sc_post 'Snake case' '' 'The snake_case name and 100% of it.' '2020-10-01 10:00:00' >/dev/null
sc_post 'Snake cased' '' 'The snakexcase name.' '2020-11-01 10:00:00' >/dev/null
SC_MARKUP=$(sc_post 'Markup only' '' '<!-- wp:paragraph --><p class="zorblax">Plain words.</p><!-- /wp:paragraph -->' '2020-12-01 10:00:00')
se_export compare on
check "search compare: the export succeeds"              equals "$EXPORT_STATUS" 0
SC_INDEX_IDS=" $(se_ids "$SE") "
SC_WORDS="$TOOL/tests/fixtures/search-words.txt"
SC_LINE=0
SC_TOTAL_FOUND=0
while IFS= read -r -u 3 SC_LINE_TEXT; do
  # A line is the words, and (after a tab) "finds" when the search must find something: a post that failed to be made, or
  # a search that returns nothing on both sides, would otherwise pass as "the same".
  SC_S=${SC_LINE_TEXT%%$'\t'*}
  SC_NEED=""; case $SC_LINE_TEXT in *$'\t'*) SC_NEED=${SC_LINE_TEXT#*$'\t'} ;; esac
  SC_LINE=$((SC_LINE + 1))
  SC_B64=$(printf '%s' "$SC_S" | base64 | tr -d '\n')
  # The words reach PHP in the environment (getenv), never in its source.
  SC_WP=$(dc exec -T -u www-data -e OFFPRINT_SC_WORDS="$SC_B64" wordpress wp eval 'echo implode(" ", (new WP_Query(array("s" => wp_slash(base64_decode(getenv("OFFPRINT_SC_WORDS"))), "post_type" => "any", "post_status" => "publish", "posts_per_page" => -1, "fields" => "ids", "no_found_rows" => true)))->posts);' 2>&1)
  SC_OURS=$(node "$TOOL/tests/search-compare.mjs" "$SE/search/index.json" "$SC_S")
  # Every id WordPress finds is in the index (these posts are all exported, none has a password, none is an attachment).
  SC_MISSING=""; SC_KEPT=""
  for id in $SC_WP; do
    case "$SC_INDEX_IDS" in *" $id "*) SC_KEPT="$SC_KEPT $id" ;; *) SC_MISSING="$SC_MISSING $id" ;; esac
  done
  SC_KEPT=${SC_KEPT# }
  check "search compare: [$SC_S] every id WordPress finds is in the index (missing:${SC_MISSING:- none})" equals "$SC_MISSING" ""
  # WordPress orders results by relevance group, then date, and leaves ties to MySQL: so each run of results that share
  # a date is compared as a set, and the runs themselves in order (a signature: date, then that run's ids sorted).
  sc_runs() { local id d prev="" run="" out=""; for id in $1; do d=$(se_post "$SE" "$id" date)
      if [ "$d" = "$prev" ]; then run="$run $id"; else out="$out|$prev:$(printf '%s\n' $run | sort -n | paste -sd' ' -)"; prev=$d; run=$id; fi
    done; printf '%s|%s:%s' "$out" "$prev" "$(printf '%s\n' $run | sort -n | paste -sd' ' -)"; }
  check "search compare: [$SC_S] the same ids, in WordPress's order, results of one date as a set (WordPress: ${SC_KEPT:-none}; static: ${SC_OURS:-none})" \
    equals "$(sc_runs "$SC_OURS")" "$(sc_runs "$SC_KEPT")"
  if [ -n "$SC_NEED" ]; then
    check "search compare: [$SC_S] finds something, in WordPress and in the static search" sh -c '[ -n "$1" ] && [ -n "$2" ]' _ "$SC_KEPT" "$SC_OURS"
  fi
  SC_TOTAL_FOUND=$((SC_TOTAL_FOUND + $(printf '%s\n' $SC_KEPT | grep -c .)))
done 3< "$SC_WORDS"
check "search compare: the searches found something (the comparison isn't empty by accident)" test "$SC_TOTAL_FOUND" -gt 30
# The stated difference by design.
SC_WP_MARKUP=$(wp eval 'echo implode(" ", (new WP_Query(array("s" => "zorblax", "post_type" => "any", "post_status" => "publish", "posts_per_page" => -1, "fields" => "ids")))->posts);' 2>&1)
SC_OURS_MARKUP=$(node "$TOOL/tests/search-compare.mjs" "$SE/search/index.json" zorblax)
echo "note - search compare: by design, a word only in a post's markup (zorblax): WordPress finds [$SC_WP_MARKUP], the static search finds [$SC_OURS_MARKUP]"
check "search compare: by design, WordPress finds a word only in a block's markup" equals "$SC_WP_MARKUP" "$SC_MARKUP"
check "search compare: ... and the static search, which holds shown text, does not" equals "$SC_OURS_MARKUP" ""
# The flow: the export as a whole passes bin/check-site with search on, as a publish checks it.
SC_PG="${PG_DAILY:-} ${PG_RECOVERY:-}"
CHECK_SITE_PIGEONHOLE_PATH=/_pigeonhole CHECK_SITE_PIGEONHOLE_RECIPIENTS="$SC_PG" CHECK_SITE_SEARCH=on \
  check_site_as_published "$SE" "$WORK/compare-search-checked"
SC_CHECK=$?; SC_LINES=$(printf '%s\n' "$CHECK_OUT" | grep -v '^warning: \|PATH entries left out' | head -8 | paste -sd'|' -)
check "search compare: a full --search=on export passes bin/check-site with CHECK_SITE_SEARCH=on ($SC_LINES)" equals "$SC_CHECK|$SC_LINES" "0|"

# --- summary ------------------------------------------------------------------------------------
echo "$PASSED passed, $FAILED failed"
[ "$FAILED" -eq 0 ]
