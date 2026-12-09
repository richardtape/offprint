<?php
// Called by bin/check-site, on an export:   php bin/check-site-search.php DIR TOOL_PLUGIN_DIR on|off
// The checks of search's files in an export (a static site's search: plugin/offprint/src/Search.php makes the files,
// plugin/offprint/search/ holds the script a visitor's browser runs over them). Prints one line per problem, sorted, and
// then any warning, on a line that starts "warning: " (not a problem: bin/check-site sends it to the publish's
// warnings); nothing when all is right. Exits 0 when there is no problem (warnings or none), 1 when there is one, and 2,
// having read nothing, when its arguments or CHECK_SITE_HOST are malformed or this PHP can't read a page as a browser
// does (lib/html.php says why, in one line).
//
// TOOL_PLUGIN_DIR is the tool's own plugin/offprint folder, whose search/ holds the four scripts: the tool's, never a copy
// an export or a site has. "on" or "off" is whether this export was made with search (bin/publish asks the theme first,
// and says; bin/check-site decides by whether search/index.html is there when it isn't told). CHECK_SITE_HOST is the
// site's public host (an address may be written with it). Every file here is WordPress's, so a stranger's: what it may
// be is held to what search's script trusts it to be, since the script does not look again (plugin/offprint/search/
// main.js inserts what these files hold into a visitor's page).
//
// With "on":
//   1. Every file search needs is there, a plain file: search/index.html (the search page), search/index.json (the
//      index), search/more.html (the button), search/shell/NAME.html for each name the index's table gives, and
//      search/batch/N.html for each batch the index's posts are in; and search/ holds no other file. A file the index
//      names and the export lacks breaks a search; one it doesn't name was put there by something else.
//   2. The index is in its shape (lib/search.php's offprint_search_index_problems: its keys, the table that sends a
//      count to a shell, each post's place in its batch), at most 20 MiB (the script reads no more), and each post's
//      url is a page the export has (a folder's index.html, or a page saved as a file of its own: its address as the export saved it).
//   3. The search page and its versions can be read as search needs (offprint_search_shells_problem: the part of each
//      version that differs from the empty page, its results marked and in one place, the same in a browser that runs
//      scripts and one that doesn't), and that part, which the script inserts, holds nothing an inserted part may not
//      (a script element, an event handler, a frame, a form but a search form to /search/, ...: held to the inserted-part rules, in both readings).
//   4. Each batch holds, for each post the index puts in it, exactly one result marked with that post's id, and no
//      other mark, none inside another; and each such result holds nothing an inserted part may not. Asked of both
//      readings (the no-script reading is the tree the script's DOMParser builds, a noscript's content markup).
//      The script takes a result by its mark: a second one with the same id, or one the index doesn't name, is a piece
//      no check here held to what it may hold.
//   5. The button (more.html, the first element of its body, which the script inserts) holds nothing an inserted part
//      may not: its whole body is held so, in both readings. And its head holds only the button's styles (a stylesheet
//      of this site, a style) and its character set: the script adds those to the search page, as it adds a shell's.
//   6. No form on a page of the export sends the words to the home page (by GET, with a field named s, by its own
//      address or a button's): with search on, every search form is pointed at /search/, and one the rewrite
//      missed would show the home page. (A feed's forms are a post's content as WordPress wrote it, never rewritten:
//      a feed reader that sends one to the home page is forwarded to /search/ there, by forward.js.)
// With "off": no search/ folder at all (in any letter case), and no form or button on a page that sends to /search/: a
// WordPress asked for no search made none, and a form sent there would lead to a page the site doesn't have.
// Either way:
//   7. The scripts, where the export has them (wp-content/mu-plugins/offprint/search/), are the tool's own, byte for
//      byte (served from the plugin copy WordPress can write), and that folder holds nothing else; with "on" it has all
//      four. With another script, a search would run whatever it said.
//   8. Only search's own pages load main.js (search/index.html, and the versions and batches the index names: the script tag is identical in each),
//      only the home page (index.html) loads forward.js, and no page loads match.js or region.js (main.js imports
//      them); with "off", no page loads any of them. A script element of any namespace whose src (or an svg one's
//      href) is one of them, on this site, however the address is written (relative, percent-encoded, in other
//      letters, through a base), counts as loading it.
// And a warning when search/index.json, compressed by this PHP's zlib (as a host would send it), is over 2,000,000
// bytes: a visitor's first search downloads all of it.
//
// How a page is read: as lib/html.php reads it (PHP 8.4's own HTML parser), by a browser that runs scripts and by one
// that doesn't; each file is given the reader's deadline (offprint_html_deadline). A page this check can't read (a NUL
// or ESC byte, one the parser fails on) is refused by bin/check-site-pigeonhole.php and skipped by 6 to 8 here; search's
// own files are refused here too. A page with no reading by a browser that runs scripts (a noframes beside a noscript,
// noscripts that don't settle) is asked 6 to 8 of its other reading alone: that is safe because
// bin/check-site-addresses.php refuses such a page on every site ("could not be read completely"), so it is never
// published. Search's own files are refused here when they have none. And 6 to 8 look first at a page's bytes, as UTF-8:
// one with neither "script" nor "form" in them has neither tag, and is passed by; so an .xml file in UTF-16 or UTF-32
// (every character's bytes holding NUL bytes) is passed by here: a script or a form in one is not looked for.
// Each line names a file and says what is wrong in this check's own words: never a word a page holds (an attribute's
// name, cut and made plain, at most).
//
// Links: bin/check-site refuses every symbolic link in an export. Here too nothing is read through one: the export's
// files are listed without going into a folder that is a link; search/ as a link is refused (its files are then
// missing); a link on the way to the scripts' folder is refused and nothing there is read; and a file of search's is
// read only when it is one of those listed.
//
// What this does not do: it trusts the theme no further than the region and the pieces it inserts; the theme's own
// scripts on the search page run as on any page. A script that loads one of search's files by another way than a
// script element (a module import in another script, a fetch) is not looked for: main.js acts only at /search/ and
// forward.js only sends ?s= addresses there.

ini_set( 'memory_limit', '512M' );
require_once __DIR__ . '/../lib/html.php';
require_once __DIR__ . '/../lib/search.php';

const SCRIPTS    = array( 'main.js', 'match.js', 'region.js', 'forward.js' );
const SCRIPTS_AT = 'wp-content/mu-plugins/offprint/search';
const MAX_INDEX  = 20971520;   // what main.js reads of index.json at most (its INDEX_CAP)
const MAX_MARKUP_BYTES = 33554432;   // (bin/check-site-addresses.php refuses a page over it)
const GZIP_WARN  = 2000000;
const INSERTED   = "holds what search can't put on a page";

if ( 4 !== $argc || ! is_dir( $argv[1] ) || ! is_dir( $argv[2] ) || ! in_array( $argv[3], array( 'on', 'off' ), true ) ) {
	fwrite( STDERR, "usage: check-site-search.php DIR TOOL_PLUGIN_DIR on|off\n" );
	exit( 2 );
}
$root = rtrim( $argv[1], '/' );
$tool = rtrim( $argv[2], '/' );
$on   = 'on' === $argv[3];
$host = strtolower( rtrim( (string) getenv( 'CHECK_SITE_HOST' ), '.' ) );
if ( 1 !== preg_match( '/\A[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+\z/D', $host ) ) {
	fwrite( STDERR, "CHECK_SITE_HOST must be set to the site's public host\n" );
	exit( 2 );
}
// A PHP whose parser doesn't read pages as today's browsers do would check another page than the one a visitor gets.
offprint_html_require_parser();

$found = array();
$warn  = array();

// The path an address leads to on this site, as a web server would read it (bin/check-site-pigeonhole.php's site_path,
// the same reading): resolved from the folder it is written in ($dir, ending in a slash) or from the page's <base>
// ($base: array( host or null, dir ), or null), dot segments worked out, percent-encodings decoded, anything after a ;
// ? or # dropped, lowercase, no slash at its end ('/' for the root). Null for another host, or no http(s) address.
function site_path( $address, $dir, $base, $host ) {
	$a = str_replace( '\\', '/', (string) preg_replace( '/[\x00-\x20\x7f]+/', '', (string) $address ) );
	if ( preg_match( '#\A([a-z][a-z0-9+.-]*):#i', $a, $m ) ) {
		if ( ! in_array( strtolower( $m[1] ), array( 'http', 'https' ), true ) ) { return null; }
		$a = substr( $a, strlen( $m[0] ) );
	}
	$on_host = null === $base || null === $base[0] || $base[0] === $host;
	if ( null !== $base ) { $dir = $base[1]; }
	if ( 0 === strpos( $a, '//' ) ) {
		$rest      = ltrim( $a, '/' );
		$end       = strcspn( $rest, '/?#' );
		$authority = strtolower( substr( $rest, 0, $end ) );
		$a         = substr( $rest, $end );
		$at        = strrpos( $authority, '@' );
		if ( false !== $at ) { $authority = substr( $authority, $at + 1 ); }
		$authority = rtrim( (string) preg_replace( '/:[0-9]*\z/', '', $authority ), '.' );
		$on_host   = $authority === $host;
		if ( '' === $a || '/' !== $a[0] ) { $a = '/' . $a; }
	}
	if ( ! $on_host ) { return null; }
	$a = (string) preg_replace( '/[?\#].*\z/s', '', $a );
	if ( '' === $a ) { return null; }
	if ( '/' !== $a[0] ) { $a = $dir . $a; }
	$out = array();
	foreach ( explode( '/', $a ) as $segment ) {
		$segment = (string) preg_replace( '/;.*\z/s', '', rawurldecode( $segment ) );
		if ( '..' === $segment ) { array_pop( $out ); }
		elseif ( '' !== $segment && '.' !== $segment ) { $out[] = $segment; }
	}
	return '/' . strtolower( implode( '/', $out ) );
}

// What a page's first <base href> makes of a relative address, for site_path: array( its host or null, its folder, its
// own path as site_path gives one: what an address of only a query or a fragment leads to ).
function base_of( Dom\Element $el, $dir, $host ) {
	$href  = str_replace( '\\', '/', (string) preg_replace( '/[\x00-\x20\x7f]+/', '', offprint_html_attr( $el, 'href' ) ) );
	$bhost = null;
	if ( preg_match( '#\A(?:[a-z][a-z0-9+.-]*:)?//+([^/?\#]*)#i', $href, $m ) ) {
		$bhost = rtrim( (string) preg_replace( '/:[0-9]*\z/', '', strtolower( (string) preg_replace( '/\A.*@/', '', $m[1] ) ) ), '.' );
	}
	$bpath = site_path( $href, $dir, null, null === $bhost ? $host : $bhost );
	$bpath = null === $bpath ? '/' : $bpath;
	return array( $bhost, '/' === substr( (string) preg_replace( '/[?\#].*\z/s', '', $href ), -1 ) ? rtrim( $bpath, '/' ) . '/' : rtrim( dirname( $bpath ), '/' ) . '/', $bpath );
}

// Where a form's address (or a button's formaction) sends it, as a browser resolves it: an empty attribute is the page
// itself; otherwise the URL parser drops leading and trailing C0 controls and spaces and resolves what is left against
// the document's base (the <base>, or else the page), so nothing left, or only a query or a fragment, is the base's own
// path. As site_path: null for another host.
function sends_to( $attr, $rel, $dir, $base, $host ) {
	if ( '' === $attr ) { return self_of( $rel ); }
	$a = trim( $attr, "\x00..\x20" );
	if ( '' === $a || '?' === $a[0] || '#' === $a[0] ) {
		if ( null === $base ) { return self_of( $rel ); }
		return null === $base[0] || $base[0] === $host ? $base[2] : null;
	}
	return site_path( $a, $dir, $base, $host );
}

// The folder a page's relative addresses are written in, '/' or '/a/b/'; and the page's own path, as site_path gives
// one (a form with no address sends to the page itself, never to its base).
function dir_of( $rel ) {
	$d = dirname( $rel );
	return '.' === $d ? '/' : '/' . $d . '/';
}
function self_of( $rel ) {
	return site_path( '/' . ( 'index.html' === basename( $rel ) ? dirname( $rel ) . '/' : $rel ), '/', null, '' ) ?? '/';
}

// Whether a file is a feed (bin/check-site-pigeonhole.php's is_feed): an .xml file whose root is rss, feed or rdf:RDF.
function is_feed( $html, $ext ) {
	return 'xml' === $ext && 1 === preg_match( '/\A(?:\xEF\xBB\xBF)?(?:\s+|<\?.*?\?>|<!--.*?-->)*<(?:rss|feed|rdf:rdf)[\s\/>]/is', $html );
}

// Whether a file is a page a browser renders (bin/check-site-pigeonhole.php's is_page).
function is_page( $file, $ext ) {
	if ( in_array( $ext, array( 'html', 'htm', 'xhtml', 'svg', 'xml' ), true ) ) { return true; }
	if ( '' !== $ext ) { return false; }
	$head = ltrim( (string) file_get_contents( $file, false, null, 0, 512 ), "\xEF\xBB\xBF \t\r\n" );
	return 1 === preg_match( '/^<(\?xml|!doctype|html|head|body|svg)\b/i', $head );
}

// One of search's own files read as a browser reads it: array( 'docs' => its readings' trees ) or array( 'why' => ... ),
// its body (a frameset is none, and so no part to take from it: N1) asked first.
function search_page( $root, $rel ) {
	$bytes = offprint_search_file( "$root/$rel", 'it' );
	if ( is_array( $bytes ) ) { return array( 'why' => 'could not be read (' . $bytes['why'] . ')' ); }
	if ( str_contains( $bytes, "\0" ) || str_contains( $bytes, "\x1b" ) ) { return array( 'why' => 'holds a NUL or ESC byte, which no page needs' ); }
	offprint_html_deadline( strlen( $bytes ) );
	$r = offprint_html_readings( $bytes );
	if ( 'thrown' === $r['why'] ) { return array( 'why' => 'could not be read as a browser reads it (the parser failed on it)' ); }
	if ( '' !== $r['why'] ) { return array( 'why' => "can't be read as a browser that runs scripts reads it (noscript or noframes elements)" ); }
	$docs = array();
	foreach ( offprint_html_each( $r ) as $reading ) {
		if ( ! offprint_html_is( $reading['doc']->body, 'body' ) ) { return array( 'why' => 'has no body (a frameset?)' ); }
		$docs[] = $reading['doc'];
	}
	return array( 'docs' => $docs );
}

// A form's controls, as a browser gives them to it: those it holds that name no form, and those anywhere that name
// it by its id (when it is the first element with that id).
function controls_of( Dom\Element $form, Dom\HTMLDocument $doc ) {
	$out = array();
	foreach ( offprint_html_nodes( $form ) as $node ) {
		if ( $node instanceof Dom\Element && ! $node->hasAttribute( 'form' ) ) { $out[] = $node; }
	}
	$id = offprint_html_attr( $form, 'id' );
	if ( '' !== $id && $doc->getElementById( $id ) === $form ) {
		foreach ( offprint_html_nodes( $doc ) as $node ) {
			if ( $node instanceof Dom\Element && $node->hasAttribute( 'form' ) && $id === $node->getAttribute( 'form' ) ) { $out[] = $node; }
		}
	}
	return $out;
}

// Whether a method attribute's value sends by GET: a browser knows post and dialog (exactly, in any letter case, never
// trimmed); any other value, or none, is GET.
function by_get( $method ) {
	return ! in_array( strtolower( (string) $method ), array( 'post', 'dialog' ), true );
}

// Whether a button sends its form (a submit button: a button of no type or type submit, or of a type a browser doesn't
// know; or an input of type submit or image). A browser trims no keyword: " button" is no type it knows, so a submit.
function submits( Dom\Element $el ) {
	$type = strtolower( offprint_html_attr( $el, 'type' ) );
	if ( offprint_html_is( $el, 'button' ) ) { return ! in_array( $type, array( 'button', 'reset' ), true ); }
	return offprint_html_is( $el, 'input' ) && in_array( $type, array( 'submit', 'image' ), true );
}

$plain = static fn( string $line ): string => (string) preg_replace( '/[\x00-\x1f\x7f]/', '?', $line );

// --- the tool's four scripts: the copies are held to these ---
$mine = array();
foreach ( SCRIPTS as $name ) {
	$f = "$tool/search/$name";
	if ( is_link( $f ) || ! is_file( $f ) ) { $found[ "the search check could not run: this Offprint has no plugin/offprint/search/$name" ] = true; continue; }
	$mine[ $name ] = (string) hash_file( 'sha256', $f );
}
foreach ( is_dir( "$tool/search" ) ? scandir( "$tool/search" ) : array() as $entry ) {
	if ( '.' !== $entry && '..' !== $entry && ! in_array( $entry, SCRIPTS, true ) ) {
		$found[ "the search check could not run: this Offprint's plugin/offprint/search holds more than search's four scripts" ] = true;
	}
}

// --- every plain file of the export, by its path in it: a link (bin/check-site refuses each) is never one, and no folder
// that is a link is gone into, so a file listed here is the export's own ---
$files = array();
$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
foreach ( $it as $file ) {
	if ( ! $file->isLink() && $file->isFile() ) { $files[ substr( $file->getPathname(), strlen( $root ) + 1 ) ] = true; }
}

// --- 7: the script copies ---
// Served from the plugin copy WordPress can write: one that isn't the tool's would run whatever it says in a visitor's
// browser. Where the export has the folder, it holds only the four, each the tool's byte for byte; with search on, all
// four are there (main.js imports two of them; the home page loads the fourth).
// A folder on the way that is a link leads outside the export: nothing is read through it (bin/check-site refuses the
// link too), and with search on the scripts are then not in the export.
$copies = array();
$way = '';
$linked = false;
foreach ( explode( '/', SCRIPTS_AT ) as $part ) {
	$way .= ( '' === $way ? '' : '/' ) . $part;
	$linked = $linked || is_link( "$root/$way" );
}
if ( $linked ) {
	$found[ SCRIPTS_AT . ': a folder on the way to it is a link; the scripts are never read through one.' ] = true;
} elseif ( is_dir( "$root/" . SCRIPTS_AT ) ) {
	$copies = scandir( "$root/" . SCRIPTS_AT );
}
foreach ( $copies as $entry ) {
	if ( '.' === $entry || '..' === $entry ) { continue; }
	$rel = SCRIPTS_AT . "/$entry";
	if ( ! in_array( $entry, SCRIPTS, true ) ) { $found[ $plain( "$rel: is none of search's four scripts, in the folder that holds them." ) ] = true; continue; }
	$its = "$root/$rel";
	if ( is_link( $its ) || ! is_file( $its ) || ! isset( $mine[ $entry ] ) || ! hash_equals( $mine[ $entry ], (string) hash_file( 'sha256', $its ) ) ) {
		$found[ "$rel: is not this Offprint's own script (plugin/offprint/search/$entry), byte for byte: the copy WordPress serves was changed, or the site's plugin copy is another Offprint's (offprint setup-wp says how to replace it)." ] = true;
	}
}
if ( $on ) {
	foreach ( SCRIPTS as $name ) {
		if ( ! in_array( $name, $copies, true ) ) { $found[ SCRIPTS_AT . "/$name: is not in the export, and search needs it." ] = true; }
	}
}

// --- search's own files (1 to 5), or none of them ---
$loads_main = array();   // the pages that may load main.js (search's own, by the index)
$index = null;
$roots = array();
foreach ( scandir( $root ) as $entry ) {
	if ( 'search' === strtolower( $entry ) ) { $roots[] = $entry; }
}
if ( ! $on ) {
	// A WordPress asked for no search makes none of its files: a folder there means it did, or that a search export lost
	// its search page (bin/check-site, untold, calls an export with no search/index.html one with no search).
	foreach ( $roots as $entry ) {
		$found[ $plain( "$entry/: the export has a search folder, but search is off for it (the publish turned it off, or search/index.html is missing): a WordPress asked for no search made a search, or lost its page." ) ] = true;
	}
} else {
	foreach ( $roots as $entry ) {
		if ( 'search' !== $entry ) { $found[ $plain( "$entry/: is search's folder in other letters; a host that tells letter cases apart serves it at another address." ) ] = true; }
	}
	$s = "$root/search";
	$need = array( 'search/index.html' => true, 'search/index.json' => true, 'search/more.html' => true );
	// A search/ that is a link leads outside the export: none of search's files is read through it (and each is then
	// missing, below: every file is looked for among the export's own).
	if ( is_link( $s ) ) {
		$found['search/: is a link, not a folder: search\'s files are read from the export itself, never through a link.'] = true;
	}
	// 2: the index, read whole (no more than the script reads), and held to its shape against the export's pages.
	$json = null;
	if ( ! isset( $files['search/index.json'] ) ) {
		$found['search/index.json: is not in the export as a file, and search needs it.'] = true;
	} else {
		$json = (string) file_get_contents( "$s/index.json", false, null, 0, MAX_INDEX + 1 );
		$pages = array();
		foreach ( array_keys( $files ) as $rel ) {
			if ( str_starts_with( $rel, 'search/' ) || ! str_ends_with( strtolower( $rel ), '.html' ) ) { continue; }
			// (a folder's index.html is the folder's address; any other page is its own file's)
			$pages[] = 'index.html' === $rel ? '/' : ( str_ends_with( $rel, '/index.html' ) ? '/' . substr( $rel, 0, -strlen( 'index.html' ) ) : "/$rel" );
		}
		$problems = offprint_search_index_problems( $json, $pages, MAX_INDEX );
		foreach ( $problems as $p ) { $found[ "search/index.json: $p." ] = true; }
		if ( array() === $problems ) { $index = offprint_search_object( $json ); }
		if ( strlen( $json ) <= MAX_INDEX ) {
			// Measured, as a host compresses it, never taken from a header or guessed from its length.
			$gz = strlen( (string) gzencode( $json ) );
			if ( $gz > GZIP_WARN ) { $warn[] = "warning: search/index.json is $gz bytes compressed, over " . GZIP_WARN . ": a visitor's first search downloads all of it, which is slow on a phone."; }
		}
	}
	if ( null !== $index ) {
		$names = array_values( array_unique( $index['table'] ) );
		foreach ( $names as $name ) { $need[ "search/shell/$name.html" ] = true; $loads_main[ "search/shell/$name.html" ] = true; }
		$batches = intdiv( count( $index['posts'] ) + OFFPRINT_SEARCH_BATCH - 1, OFFPRINT_SEARCH_BATCH );
		for ( $n = 1; $n <= $batches; $n++ ) { $need[ "search/batch/$n.html" ] = true; $loads_main[ "search/batch/$n.html" ] = true; }
	}
	$loads_main['search/index.html'] = true;
	// 1: every file search needs, and nothing else in search/.
	foreach ( array_keys( $need ) as $rel ) {
		if ( 'search/index.json' !== $rel && ! isset( $files[ $rel ] ) ) {
			$found[ "$rel: is not in the export as a file, and search needs it." ] = true;
		}
	}
	// (With an index that can't be read, which files search needs can't be told: that index is the problem said.)
	foreach ( null === $index ? array() : array_keys( $files ) as $rel ) {
		if ( str_starts_with( $rel, 'search/' ) && ! isset( $need[ $rel ] ) ) {
			$found[ $plain( "$rel: is in search/, but is none of search's files (the index names no such file)." ) ] = true;
		}
	}
	if ( null !== $index && ! is_link( $s ) ) {
		// 3: the search page and its versions, as the probe's are read (held to the inserted-part rules, in both readings).
		$why = offprint_search_shells_problem( $s, $index['token'], $index['table'] );
		if ( '' !== $why ) { $found[ "search/: the search page and its versions can't be read as search needs them: $why." ] = true; }
		// 4: each batch.
		$wanted = array();
		foreach ( $index['posts'] as $post ) { $wanted[ $post['batch'] ][] = $post['id']; }
		foreach ( $wanted as $n => $ids ) {
			$rel = "search/batch/$n.html";
			if ( ! isset( $files[ $rel ] ) ) { continue; }   // (said above)
			$page = search_page( $root, $rel );
			if ( isset( $page['why'] ) ) { $found[ "$rel: " . $page['why'] . '.' ] = true; continue; }
			foreach ( $page['docs'] as $doc ) {
				// The whole document, as the script looks (its head too): it takes the first element with a result's
				// two classes wherever it is.
				$marks = offprint_search_mark_elements( $doc->documentElement, OFFPRINT_SEARCH_MARK );
				$count = array();
				foreach ( $marks as $m ) {
					if ( null === $m['id'] || ! in_array( $m['id'], $ids, true ) ) {
						$found[ "$rel: holds a result mark the index doesn't put in this batch (or one with no whole id): the script could insert a piece no check held to what it may hold." ] = true;
						continue;
					}
					$count[ $m['id'] ] = ( $count[ $m['id'] ] ?? 0 ) + 1;
					foreach ( $marks as $other ) {
						if ( $other['el'] !== $m['el'] && $other['el']->contains( $m['el'] ) ) {
							$found[ "$rel: holds a result mark inside another, so one result would carry another's piece." ] = true;
						}
					}
				}
				foreach ( $ids as $id ) {
					if ( ! isset( $count[ $id ] ) ) { $found[ "$rel: holds no result marked for post $id, which the index puts in it: a search finding it would show nothing." ] = true; }
					elseif ( $count[ $id ] > 1 ) { $found[ "$rel: holds the result of post $id more than once: the script takes the first, which no check here can tell from the others." ] = true; }
				}
				foreach ( $marks as $m ) {
					if ( null === $m['id'] || ! in_array( $m['id'], $ids, true ) ) { continue; }
					$problems = offprint_search_inserted_problems( $m['el'] );
					if ( array() !== $problems ) { $found[ $plain( "$rel: the result of post {$m['id']} " . INSERTED . ': ' . implode( ', ', $problems ) . '.' ) ] = true; }
				}
			}
		}
	}
	// 5: the button, and its head.
	if ( isset( $files['search/more.html'] ) ) {
		$page = search_page( $root, 'search/more.html' );
		if ( isset( $page['why'] ) ) { $found[ 'search/more.html: ' . $page['why'] . '.' ] = true; }
		else {
			foreach ( $page['docs'] as $doc ) {
				$problems = offprint_search_inserted_problems( $doc->body );
				if ( array() !== $problems ) { $found[ $plain( 'search/more.html: ' . INSERTED . ': ' . implode( ', ', $problems ) . '.' ) ] = true; }
				// The script adds the stylesheets and styles of the button's head to the page (as a shell's: a link of this
				// site rebuilt from its address and media, a style's text): WordPress prints there what it made for the
				// button's render (Search::print_more()). Anything else in it is none of that: a stylesheet of another
				// site (the script would not add it, and a host would be asked for it by no page) or any other element.
				$bad = '';
				foreach ( $doc->head->childNodes as $node ) {
					if ( ! $node instanceof Dom\Element ) { continue; }
					if ( offprint_html_is( $node, 'style' ) ) { continue; }
					if ( offprint_html_is( $node, 'meta' ) && 1 === $node->attributes->length && $node->hasAttribute( 'charset' ) ) { continue; }
					if ( offprint_html_is( $node, 'link' ) ) {
						$rel = preg_split( '/[\t\n\f\r ]+/', strtolower( offprint_html_attr( $node, 'rel' ) ), -1, PREG_SPLIT_NO_EMPTY );
						if ( array( 'stylesheet' ) === $rel && $node->hasAttribute( 'href' ) && null !== site_path( $node->getAttribute( 'href' ), '/search/', null, $host ) ) { continue; }
						$bad = 'a link that is not a stylesheet of this site';
						break;
					}
					$bad = 'an element that is no stylesheet or style';
					break;
				}
				if ( '' !== $bad ) { $found[ "search/more.html: its head holds $bad: only the button's own styles, of this site, may be there (the script adds them to the search page)." ] = true; }
			}
		}
	}
}

// --- 6 and 8, on every page: what loads search's scripts, and the forms ---
$script_paths = array();
foreach ( SCRIPTS as $name ) { $script_paths[ '/' . SCRIPTS_AT . "/$name" ] = $name; }
foreach ( array_keys( $files ) as $rel ) {
	$path = "$root/$rel";
	$ext  = strtolower( pathinfo( $rel, PATHINFO_EXTENSION ) );
	if ( ! is_page( $path, $ext ) || filesize( $path ) > MAX_MARKUP_BYTES ) { continue; }
	$html = (string) file_get_contents( $path );
	// (a script element and a form are tags, whose names no character reference can spell: a page without either word
	// has neither)
	if ( false === stripos( $html, 'script' ) && false === stripos( $html, 'form' ) ) { continue; }
	// (a page with one of these is refused by bin/check-site-pigeonhole.php, on any site, and read no further there)
	if ( str_contains( $html, "\0" ) || str_contains( $html, "\x1b" ) ) { continue; }
	offprint_html_deadline( strlen( $html ) );
	$r = offprint_html_readings( $html );
	$feed = is_feed( $html, $ext );
	$dir  = dir_of( $rel );
	foreach ( offprint_html_each( $r ) as $reading ) {
		$doc  = $reading['doc'];
		$base = null;
		foreach ( offprint_html_nodes( $doc ) as $node ) {
			if ( offprint_html_is( $node, 'base' ) && $node->hasAttribute( 'href' ) ) { $base = base_of( $node, $dir, $host ); break; }
		}
		foreach ( offprint_html_nodes( $doc ) as $el ) {
			if ( ! $el instanceof Dom\Element ) { continue; }
			// 8: a script element of any namespace (an svg one's address is its href, plain or xlink's).
			if ( 'script' === strtolower( $el->localName ) ) {
				foreach ( $el->attributes as $attr ) {
					if ( ! in_array( strtolower( $attr->localName ), array( 'src', 'href' ), true ) ) { continue; }
					$to = site_path( $attr->value, $dir, $base, $host );
					if ( null === $to || ! isset( $script_paths[ $to ] ) ) { continue; }
					$name = $script_paths[ $to ];
					if ( ! $on ) { $found[ $plain( "$rel: loads search's script $name, but search is off for this export." ) ] = true; }
					elseif ( 'main.js' === $name && ! isset( $loads_main[ $rel ] ) && ( null !== $index || ! str_starts_with( $rel, 'search/' ) ) ) { $found[ $plain( "$rel: loads search's script main.js, which only the search page, its versions and its batches may load." ) ] = true; }
					elseif ( 'forward.js' === $name && 'index.html' !== $rel ) { $found[ $plain( "$rel: loads search's script forward.js, which only the home page (index.html) may load." ) ] = true; }
					elseif ( 'match.js' === $name || 'region.js' === $name ) { $found[ $plain( "$rel: loads search's script $name, which only main.js may load (it imports it)." ) ] = true; }
				}
			}
			// The form rules are a page's: a feed carries posts' content as WordPress wrote it (export mode points the
			// forms of pages, never a feed's), and a feed reader that sends a post's search form to the home page is
			// forwarded to /search/ there (forward.js), as an old /?s= address is.
			if ( $feed ) { continue; }
			if ( ! $on ) {
				// With search off, nothing may send to /search/: the export has no page there.
				foreach ( array( 'action', 'formaction' ) as $a ) {
					if ( ( 'action' === $a ) !== offprint_html_is( $el, 'form' ) || ! $el->hasAttribute( $a ) ) { continue; }
					$to = sends_to( $el->getAttribute( $a ), $rel, $dir, $base, $host );
					if ( '/search' === $to || '/search/index.html' === $to ) { $found[ $plain( "$rel: has a form or a button that sends to /search/, but search is off for this export: it would lead to a page the site doesn't have." ) ] = true; }
				}
				continue;
			}
			// 6: with search on, no form sends the words to the home page, by its own address or a button's.
			if ( ! offprint_html_is( $el, 'form' ) ) { continue; }
			$controls = controls_of( $el, $doc );
			$s = false;
			foreach ( $controls as $c ) { $s = $s || 's' === $c->getAttribute( 'name' ); }
			if ( ! $s ) { continue; }
			$home   = static fn( $to ): bool => '/' === $to || '/index.html' === $to;
			$sends  = by_get( $el->getAttribute( 'method' ) ) && $home( sends_to( offprint_html_attr( $el, 'action' ), $rel, $dir, $base, $host ) );
			foreach ( $controls as $c ) {
				if ( ! submits( $c ) || ! $c->hasAttribute( 'formaction' ) ) { continue; }
				$sends = $sends || ( by_get( $c->hasAttribute( 'formmethod' ) ? $c->getAttribute( 'formmethod' ) : $el->getAttribute( 'method' ) )
					&& $home( sends_to( $c->getAttribute( 'formaction' ), $rel, $dir, $base, $host ) ) );
			}
			if ( $sends ) {
				$found[ $plain( "$rel: has a search form that still sends the words to the home page (by GET, with a field named s): search is on, and Offprint points every search form at /search/; this one was missed, and would show the home page." ) ] = true;
			}
		}
	}
}

$lines = array_keys( $found );
sort( $lines );
foreach ( $lines as $line ) { echo $line, "\n"; }
foreach ( $warn as $line ) { echo $line, "\n"; }
exit( array() === $found ? 0 : 1 );
