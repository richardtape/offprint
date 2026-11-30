<?php
// Called by bin/publish (check_live_comments):  php bin/check-live-page.php PUBLISHED LIVE
// Whether a page with a comment form, as the live site serves it (LIVE), runs the scripts the page that was published
// runs (PUBLISHED), and no others. A comment is typed into the page before it is encrypted: one script added on the
// way to a visitor, by the host or by anything in front of it, reads every comment as it is written, whatever keys
// the page names. So the script elements of the two are compared, in order: where each is loaded from (its src and
// type, as written) and, for one written into the page, its text (by its hash). Prints one line when they differ,
// and nothing when they are the same; that line holds counts and a position, never a byte of the live page.
// Exits 2 on a usage mistake or a page it can't read.
//
// The scripts a page runs are those of the tree a browser that runs scripts builds of it (lib/html.php: PHP's HTML
// parser, the HTML standard's own, with each noscript a scripting browser opens read as it reads one: its content is
// text there, so a script in it runs nowhere, and a script behind its </noscript> runs). A page with no such reading
// (lib/html.php says when) can't be read. A template's scripts are counted, in their place: a declarative shadow
// root's run, and PHP builds none, so what a template holds is read again from the parser's serialization of it, to a
// depth (past it, the page can't be read). Each page is given a time to be read in (offprint_html_deadline: the
// parser's time grows with the square of how deep a page nests); one that takes longer stops this script, which the
// publish treats as a changed page. Exits 2, having read nothing, when this PHP can't read a page as a browser does.
//
// What this does not see, and nothing here claims to: a script file changed on the host under the same address (but
// for the two of the comment form's own, which bin/publish compares byte for byte), script in an attribute (onclick,
// a javascript: address), or a change made for some visitors and not for this request.

ini_set( 'display_errors', 'stderr' );
// A finite limit: the HTML parser's memory counts against it.
ini_set( 'memory_limit', '512M' );
const MAX_BYTES = 32 * 1024 * 1024;
// How deep templates are read again, each inside the last: past it, the page can't be read.
const NESTED_DEPTH = 8;
require_once __DIR__ . '/../lib/html.php';
offprint_html_require_parser();

if ( $argc !== 3 ) { fwrite( STDERR, "usage: check-live-page.php PUBLISHED LIVE\n" ); exit( 2 ); }

// The page's script elements, in order, each as "src|type|sha256 of its text"; null when it can't be read.
function scripts( $file ) {
	if ( is_link( $file ) || ! is_file( $file ) || filesize( $file ) > MAX_BYTES ) { return null; }
	offprint_html_deadline( (int) filesize( $file ) );
	$html = file_get_contents( $file );
	if ( false === $html ) { return null; }
	// (the pages are UTF-8: bin/check-site-addresses.php refuses an export's page that isn't)
	return html_scripts( $html, 0 );
}

// The scripts of $html as a browser that runs scripts builds it, in document order: each script element in the HTML
// or svg namespace (both run), and in its place each of an HTML template's, read again from its content's
// serialization ($depth: how many templates this one is inside). null when there is no such reading, or past
// NESTED_DEPTH: then which scripts run can't be told, and the publish treats that as a changed page.
function html_scripts( $html, $depth ) {
	if ( $depth > NESTED_DEPTH ) { return null; }
	$r = offprint_html_readings( $html );
	$reading = $r['scripting'];
	if ( null === $reading ) { return null; }
	$found = array();
	foreach ( offprint_html_nodes( $reading['doc'] ) as $el ) {
		if ( ! $el instanceof Dom\Element ) { continue; }
		if ( 'script' === $el->localName && in_array( $el->namespaceURI, array( OFFPRINT_HTML_NS, 'http://www.w3.org/2000/svg' ), true ) ) {
			$found[] = offprint_html_attr( $el, 'src' ) . '|' . strtolower( trim( offprint_html_attr( $el, 'type' ) ) ) . '|' . hash( 'sha256', $el->textContent );
		} elseif ( offprint_html_is( $el, 'template' ) ) {
			// A string out of a reading whose noscripts were renamed has its </noscript given back before it is read
			// again (lib/html.php's offprint_html_unrenamed): else a template holding that text could not be read.
			$held = html_scripts( $reading['renamed'] ? offprint_html_unrenamed( $el->innerHTML ) : $el->innerHTML, $depth + 1 );
			if ( null === $held ) { return null; }
			$found = array_merge( $found, $held );
		}
	}
	return $found;
}

$published = scripts( $argv[1] );
$live      = scripts( $argv[2] );
if ( null === $published || null === $live ) { fwrite( STDERR, "a page could not be read\n" ); exit( 2 ); }
if ( $published === $live ) { exit( 0 ); }
$n = min( count( $published ), count( $live ) );
for ( $i = 0; $i < $n && $published[ $i ] === $live[ $i ]; $i++ ) { }
printf( "the page runs %d scripts as the live site serves it, and %d as it was published; the first that differs is number %d\n", count( $live ), count( $published ), $i + 1 );
exit( 1 );
