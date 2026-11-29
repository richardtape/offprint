<?php
// Called by bin/check-site, on an export:            php bin/check-site-pigeonhole.php DIR TOOL_SCRIPTS export
// and by bin/publish's look at the live site, on the one page and the two scripts it fetched (no "export"):
//                                                    php bin/check-site-pigeonhole.php DIR TOOL_SCRIPTS
// The checks of comment forms, and of forms made with a forms plugin (a site's pigeonhole), in an export. Prints one
// line per failure, sorted; nothing when all is right. Exits 2, having read nothing, when its settings are malformed.
//
// What a page with a comment form carries is printed by WordPress, which is untrusted, from two values it took when
// its container was made. So what is published is compared here, on the Mac, with site.json's own:
//   CHECK_SITE_PIGEONHOLE_PATH        site.json's pigeonhole.path, or empty for a site with no pigeonhole
//   CHECK_SITE_PIGEONHOLE_RECIPIENTS  its recipients, one or two age public keys with a space between, or empty
//   CHECK_SITE_HOST                   the site's public host (a form's address may be written with it)
// TOOL_SCRIPTS is the tool's own plugin/offprint folder, which holds the two scripts a page loads, and
// src/Form_Description.php, the rules a form's description is held to: the tool's, never a copy an export or a site has.
//
//   1. An element with the id offprint-pigeonhole (the block the scripts read: where a comment is posted, and to whose
//      keys it is encrypted) must be a JSON script holding exactly site.json's path and keys and the tool's own proof
//      of work, once a page. With other keys, a comment could be read by whoever holds them and not by the owner;
//      with another path, it goes nowhere. This is also what catches a container made before site.json changed.
//      On a site with no pigeonhole, no page may carry one.
//   2. The comment form itself (marked data-offprint-pigeonhole; or a form that holds the field offprint_hp and is
//      marked neither so nor as a form of rule 5, which is refused as not marked) never posts by itself: its method is
//      "dialog", which a browser does nothing with outside a dialog, so a visitor whose browser did not run the script
//      sends nothing, least of all their name, address and words in the clear. "dialog" exactly, in any letter case: a
//      browser trims no keyword, and reads " dialog " as no method it knows, so "get", with what was typed in the
//      address. It must be exactly so, once a page, on a page with the right block; and on a site with no pigeonhole,
//      no page may have one.
//   3. Nothing else may send to the pigeonhole's path: no other form whose address is the path (however it is
//      written), and no button that sends a form there. Such a form would post what a visitor typed, readable. Nor
//      may a button send a marked form (the comment form, or one of rule 5) another way: not one in it, not one
//      elsewhere on the page that names it by its id (form="ID"), whether libxml sees that button or only a browser
//      does, and not one a browser gives it (rule 9). And no control in a marked form may belong to another: one that
//      names a form by its id is that form's, and is posted by it, readable; it may name only this form, and this form
//      must be the first element with that id, which is the one a browser gives it to.
//   4. The two scripts, where the export has them (wp-content/mu-plugins/offprint/pigeonhole.js and
//      pigeonhole-loader.js), must be byte for byte the tool's own: they are served from the plugin copy WordPress
//      can write. A page with the block needs both.
//   5. A form made with a forms plugin (plugin/offprint/src/Forms.php hands its tag back marked data-offprint-form,
//      with the form's name, HANDLER:FORM) is held to what the comment form is: its method exactly "dialog" (rule 2),
//      its address exactly the path, the field offprint_hp in
//      it, no button in it that sends it with an address, a method, a window or an encoding of its own, on a page with
//      the right block. Its mark is a form's name, and it is not marked as the comment form too: the loader would read
//      it as both. A page may have several, the same one more than once, and the comment form beside them. A feed (an
//      .xml file whose root is rss, feed or rdf:RDF: WordPress prints a post's content there) may have none, nor a
//      description, nor the words a form shows once sent: no feed reader runs the script, so a form there would look
//      usable and send nothing, and Forms::form_tag prints none in a feed.
//   6. Each has one description on its page, however many copies of the form the page has: a JSON script of the
//      class offprint-form, marked with the form's name, which says what the script reads from the form and how it
//      checks each value. It is read as the block is (its length first; a key named twice, at any depth, refused: PHP
//      keeps the last of two, a browser's parser may differ), every list in it a list as written, then held to
//      contract 1 by the tool's own Form_Description::checked(), the rules the plugin held it to as it printed it. It
//      is never compared with what the plugin would print: JSON writes one number more ways than one. No page carries
//      a description of a form it does not have.
//   7. What the form shows once it is sent: for a message, its words are on the page (an element marked
//      data-offprint-form-confirmation with the form's name, which the script shows in the form's place), once at
//      least and no more often than the form; for a redirect, the export holds a page at the path (PATH/index.html,
//      or PATH itself, a page), or a visitor who has just sent the form is taken to a page that isn't there. Asked
//      only of an export ("export"): the live site's one page has no others beside it.
//   8. On a site with no pigeonhole, no page may carry any of 5 to 7, nor the mark of a form not shown
//      (data-offprint-form-unsupported): only the contract prints them, and the contract does nothing there.
//   9. A page with a marked form, or whose bytes name a mark at all, is read once more, as a browser's tokenizer reads
//      its tags, for what libxml's tree can't show. A browser keeps one form open from a form's start tag to the next
//      </form>, whatever elements end between (libxml ends it where an element around it ends, or another form
//      starts); it ignores the start tag of a form opened meanwhile, and gives every control it then meets to the open
//      one. So no form may be opened while another is: a marked form would vanish, and what is typed in it be posted,
//      readable, wherever the open one posts. And no button a browser gives a marked form may send it another way.
//      Where libxml reads a page otherwise than a browser, the page is refused: the two comments they end differently
//      (<!--> and <!--->, which a browser ends at once and libxml runs on to the next -->); an id or a form value with
//      a & that is not a whole reference ending in ; (libxml and a browser decode &#45 and &amp, PHP does not); an
//      attribute parted from the one before by a / or a form feed (a browser reads a space, libxml drops the
//      attribute); and whatever else the count catches: the page must have as many marked forms, descriptions and
//      blocks to one reading as to the other. Asked of a browser that runs scripts and of one that doesn't: the two
//      read a noscript's content differently. A script's text is ended as a browser's tokenizer ends it (past a
//      </script> where an <!-- and a <script came before it, to its -->). A tag a browser leaves svg and math at (a p,
//      a div, a b) is read from there as HTML's. Where the reading can't follow a browser, the page is refused rather
//      than guessed at: an element's text that runs on to the end of the page; a form tag in a template while a form
//      is open; and inside svg or math, where a browser reads markup by other rules, a form tag, a </template>, a
//      CDATA section outside an element's text, or a title, style, script, template, desc, foreignObject, mi, mtext or
//      the like that both readings would not end in one place on text (text and closed CDATA sections only, and no
//      <!-- in a script). HTML inside a foreignObject, a desc or title, or a MathML mi or mtext, is not followed: a
//      browser builds a tree there, and whether the element's end tag ends it turns on what is open in that tree, which
//      is the tree builder's work; so a drawn diagram's labels in a foreignObject, or an mi in an mtext, are refused.
//  10. On any site, a page with a NUL byte: no page needs one, a browser reads it as U+FFFD and reads on, and libxml
//      stops reading there, with no error it calls fatal, so every rule here would see only what comes before it. An
//      .xml file in UTF-16 or UTF-32 (a feed may be; an XHTML page a browser renders may be) is read in UTF-8 first,
//      as a browser decodes it.
//
// What this does not do: a plugin that can put a script of its own on a page can read what a visitor types there
// whatever the block says, and one that can write markup no filter has seen can hide an element from one HTML parser
// and show it to another. That is the trust already placed in the owner's WordPress, and no check of the block
// changes it; rules 9 and 10 refuse the ways of hiding one known here, not every way. What a post's author can write
// (WordPress filters it) is read here as a browser reads it. A page that isn't UTF-8 (which no parser here reads as a
// browser would) is refused by bin/check-site-addresses.php. Rule 9 does not build a tree: it counts svg and math by
// their start and end tags, leaves them where a browser does at a start tag (a p, a div) but not at an end tag that
// closes an HTML element around them (it reads on as theirs, where any form tag is refused); nor does it read a select
// as an older parser did (where a style or a title was no text). It runs on a site with a pigeonhole only, on a page
// that has a marked form or names a mark. Rule 3 on a page with neither is libxml's alone: a form there whose address
// is the path, written with its attributes parted by a / or a form feed, is not seen. None of this is a post's
// author's to write: WordPress lets them write no form tag at all.

ini_set( 'memory_limit', '512M' );
const BLOCK_ID = 'offprint-pigeonhole';
const BITS = 18;   // plugin/offprint/src/Pigeonhole.php holds the same number
const FORM_MARK = 'data-offprint-pigeonhole';   // and these two names
const HIDDEN_FIELD = 'offprint_hp';
const FORMS_MARK = 'data-offprint-form';   // plugin/offprint/src/Forms.php holds these three names
const CONFIRMATION_MARK = 'data-offprint-form-confirmation';
const UNSUPPORTED_MARK = 'data-offprint-form-unsupported';
const SENDS = array( 'formaction', 'formmethod', 'formtarget', 'formenctype' );   // what a button may say of how its form is sent
// the start tags a browser leaves svg and math at (and </p>, </br>, and a font with a color, face or size)
const BREAKOUT = array( 'b', 'big', 'blockquote', 'body', 'br', 'center', 'code', 'dd', 'div', 'dl', 'dt', 'em', 'embed', 'h1', 'h2',
	'h3', 'h4', 'h5', 'h6', 'head', 'hr', 'i', 'img', 'li', 'listing', 'menu', 'meta', 'nobr', 'ol', 'p', 'pre', 'ruby', 's', 'small',
	'span', 'strong', 'strike', 'sub', 'sup', 'table', 'tt', 'u', 'ul', 'var' );
const DESCRIPTION_DEPTH = 5;   // as deep as contract 1 goes: a description, its fields, a field, its inputs, a name
const SCRIPTS = array( 'pigeonhole.js', 'pigeonhole-loader.js' );
const SCRIPTS_AT = 'wp-content/mu-plugins/offprint';
const MAX_MARKUP_BYTES = 32 * 1024 * 1024;
const REMAKE = 'WordPress takes these when its container is made: run offprint compose up -d, then publish again.';
const IN_FEED = 'this Offprint prints none in a feed: no feed reader runs the script, so it would look usable and send nothing.';

if ( ( $argc !== 3 && ! ( $argc === 4 && 'export' === $argv[3] ) ) || ! is_dir( $argv[1] ) || ! is_dir( $argv[2] ) ) {
	fwrite( STDERR, "usage: check-site-pigeonhole.php DIR TOOL_SCRIPTS [export]\n" );
	exit( 2 );
}
$root   = rtrim( $argv[1], '/' );
$tool   = rtrim( $argv[2], '/' );
$export = 4 === $argc;

$path = (string) getenv( 'CHECK_SITE_PIGEONHOLE_PATH' );
$keys = (string) getenv( 'CHECK_SITE_PIGEONHOLE_RECIPIENTS' );
$host = strtolower( rtrim( (string) getenv( 'CHECK_SITE_HOST' ), '.' ) );
$on   = '' !== $path || '' !== $keys;
if ( $on && ( 1 !== preg_match( '/\A\/[a-z0-9_-]{1,40}\z/D', $path ) || 1 !== preg_match( '/\Aage1[ac-hj-np-z02-9]{58}( age1[ac-hj-np-z02-9]{58})?\z/D', $keys ) ) ) {
	fwrite( STDERR, "CHECK_SITE_PIGEONHOLE_PATH and CHECK_SITE_PIGEONHOLE_RECIPIENTS must be site.json's pigeonhole path and its one or two age public keys (or both empty)\n" );
	exit( 2 );
}
if ( 1 !== preg_match( '/\A[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+\z/D', $host ) ) {
	fwrite( STDERR, "CHECK_SITE_HOST must be set to the site's public host\n" );
	exit( 2 );
}
$want = $on ? array( 'path' => $path, 'recipients' => explode( ' ', $keys ), 'bits' => BITS ) : null;
// A form's description is held to the tool's own rules (rule 6), from its own file, never a copy WordPress could write;
// and its keys are counted by the tool's own reader of a submission's (lib/pigeonhole.php, beside this script).
$rules = "$tool/src/Form_Description.php";
if ( ! is_file( $rules ) || is_link( $rules ) ) {
	fwrite( STDERR, "this Offprint has no plugin/offprint/src/Form_Description.php, which a form's description is held to\n" );
	exit( 1 );
}
require_once $rules;
require_once __DIR__ . '/../lib/pigeonhole.php';

// What is wrong with a block element, or '' when it is exactly what site.json and the tool say.
function block_problem( DOMElement $el, array $want ) {
	if ( 'script' !== strtolower( $el->nodeName ) || 'application/json' !== strtolower( trim( $el->getAttribute( 'type' ) ) ) ) {
		return 'it is not a JSON script element';
	}
	$text = $el->textContent;
	if ( strlen( $text ) > 4096 ) { return 'it is too long to be one'; }
	try {
		$got = json_decode( $text, true, 4, JSON_THROW_ON_ERROR );
		$raw = json_decode( $text, false, 4, JSON_THROW_ON_ERROR );
	} catch ( JsonException $e ) {
		return 'it is not JSON';
	}
	if ( ! is_array( $got ) || ! is_object( $raw ) ) { return 'it is not a JSON object'; }
	// The keys as written, twice-named ones too: PHP keeps the last of two, a browser's parser may differ.
	if ( preg_match_all( '/"(path|recipients|bits)"\s*:/', $text ) !== 3 || array_keys( $got ) !== array( 'path', 'recipients', 'bits' ) ) {
		return 'it does not hold exactly a path, the recipients and the proof of work';
	}
	if ( $got['path'] !== $want['path'] ) { return 'its path is not site.json\'s'; }
	if ( ! is_array( $raw->recipients ) || $got['recipients'] !== $want['recipients'] ) { return 'its keys are not site.json\'s'; }
	if ( $got['bits'] !== $want['bits'] ) { return 'its proof of work is not this Offprint\'s'; }
	return '';
}

// The path an address leads to on this site, as a web server would read it: resolved from the folder the address is
// written in ($dir, ending in a slash) or from the page's <base> ($base: array( host or null, dir ), or null), its dot
// segments worked out, percent-encodings decoded, anything after a ; ? or # dropped, lowercase, no slash at its end.
// Null when the address is on another host, or is no http(s) address at all. Read widely on purpose: anything that
// could be this site's path, however it is written, is.
function site_path( $address, $dir, $base, $host ) {
	$a = str_replace( '\\', '/', (string) preg_replace( '/[\x00-\x20\x7f]+/', '', (string) $address ) );
	if ( preg_match( '#\A([a-z][a-z0-9+.-]*):#i', $a, $m ) ) {
		if ( ! in_array( strtolower( $m[1] ), array( 'http', 'https' ), true ) ) { return null; }
		$a = substr( $a, strlen( $m[0] ) );
	}
	if ( null !== $base ) {
		if ( null !== $base[0] && $base[0] !== $host ) { $on_host = false; } else { $on_host = true; }
		$dir = $base[1];
	} else {
		$on_host = true;
	}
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
	if ( '' === $a ) { return null; }   // the page itself, never the path (which is no page)
	if ( '/' !== $a[0] ) { $a = $dir . $a; }
	$out = array();
	foreach ( explode( '/', $a ) as $segment ) {
		$segment = rawurldecode( $segment );
		$segment = (string) preg_replace( '/;.*\z/s', '', $segment );
		if ( '..' === $segment ) { array_pop( $out ); }
		elseif ( '' !== $segment && '.' !== $segment ) { $out[] = $segment; }
	}
	return '/' . strtolower( implode( '/', $out ) );
}

function is_page( $file, $ext ) {
	if ( in_array( $ext, array( 'html', 'htm', 'xhtml', 'svg', 'xml' ), true ) ) { return true; }
	if ( '' !== $ext ) { return false; }
	$head = ltrim( (string) file_get_contents( $file, false, null, 0, 512 ), "\xEF\xBB\xBF \t\r\n" );
	return 1 === preg_match( '/^<(\?xml|!doctype|html|head|body|svg)\b/i', $head );
}

// Whether a file is a feed (rule 5): an .xml file (which a host serves as XML, never as a page) whose root is rss, feed
// or rdf:RDF. A browser shows its tree; a feed reader shows what an item holds, and runs no script.
function is_feed( $html, $ext ) {
	return 'xml' === $ext && 1 === preg_match( '/\A(?:\xEF\xBB\xBF)?(?:\s+|<\?.*?\?>|<!--.*?-->)*<(?:rss|feed|rdf:rdf)[\s\/>]/is', $html );
}

// Whether $v is a form's name, HANDLER:FORM, by Form_Description's own patterns; and the name, to be said in a line,
// or nothing (a line says nothing else a page wrote).
function is_form_name( $v ) {
	return is_string( $v ) && 1 === preg_match( '/\A' . Offprint\Form_Description::HANDLER . ':' . Offprint\Form_Description::FORM . '\z/D', $v );
}
function named( $v ) {
	return is_form_name( $v ) ? " ($v)" : '';
}

// The class names an element has, as a browser splits them.
function classes( DOMElement $el ) {
	return preg_split( '/[\t\n\f\r ]+/', $el->getAttribute( 'class' ), -1, PREG_SPLIT_NO_EMPTY );
}

// Whether a control says anything of how its form is sent (rule 3): to where, how, into which window, in what encoding.
// A button's own word wins over its form's, so a form unable to post is sent all the same.
function sends_another_way( DOMElement $el ) {
	foreach ( SENDS as $a ) {
		if ( $el->hasAttribute( $a ) ) { return true; }
	}
	return false;
}

// Whether an element is a form marked either way (the comment form's mark, or rule 5's).
function is_marked_form( DOMElement $el ) {
	return 'form' === strtolower( $el->nodeName ) && ( $el->hasAttribute( FORMS_MARK ) || $el->hasAttribute( FORM_MARK ) );
}

// Whether a control in this marked form belongs to another (rule 3): one that names a form by its id (form="ID") is
// that form's, wherever it stands, and is sent by it, readable. It must name this form's own id, and this form (or
// another marked one) must be the first element with that id, which is the one a browser gives it to. ($first: the
// first element with each id.)
function belongs_elsewhere( DOMElement $form, array $first ) {
	$id = $form->getAttribute( 'id' );
	foreach ( $form->getElementsByTagName( '*' ) as $inner ) {
		if ( ! $inner->hasAttribute( 'form' ) ) { continue; }
		$v = $inner->getAttribute( 'form' );
		if ( $v !== $id || ! isset( $first[ $v ] ) || ! is_marked_form( $first[ $v ] ) ) { return true; }
	}
	return false;
}

// Whether a control elsewhere on the page names this form by its id (form="ID") and sends it another way: it is the
// form's button wherever it stands. ($naming: the ids such controls name.)
function named_elsewhere( DOMElement $form, array $naming ) {
	$id = $form->getAttribute( 'id' );
	return '' !== $id && isset( $naming[ $id ] );
}

// A description element (rule 6): the description, checked, or what is wrong with it. $name is the form its mark names.
function description( DOMElement $el, $name ) {
	if ( 'script' !== strtolower( $el->nodeName ) || 'application/json' !== strtolower( trim( $el->getAttribute( 'type' ) ) ) ) {
		return 'it is not a JSON script element';
	}
	if ( ! in_array( Offprint\Form_Description::BLOCK_CLASS, classes( $el ), true ) ) {
		return 'it does not have the class ' . Offprint\Form_Description::BLOCK_CLASS . ', which the script finds it by';
	}
	$text = $el->textContent;
	if ( strlen( $text ) > Offprint\Form_Description::MAX_BYTES ) { return 'it is too long to be one'; }
	try {
		$got = json_decode( $text, true, DESCRIPTION_DEPTH, JSON_THROW_ON_ERROR );
		$raw = json_decode( $text, false, DESCRIPTION_DEPTH, JSON_THROW_ON_ERROR );
	} catch ( JsonException $e ) {
		return 'it is not JSON';
	}
	if ( ! is_object( $raw ) ) { return 'it is not a JSON object'; }
	// The keys as written, twice-named ones too, at any depth: PHP keeps the last of two, a browser's parser may differ.
	if ( offprint_pigeonhole_has_duplicate_key( $text ) ) { return 'it names a key twice'; }
	$checked = Offprint\Form_Description::checked( $got );
	if ( is_string( $checked ) ) { return $checked; }
	// PHP reads a list, and an object whose names are 0, 1, 2, as one array, so checked() can't tell them apart; the
	// script in a browser can (it walks a list), so each list of contract 1 must be one as written.
	$lists = is_array( $raw->fields );
	foreach ( $lists ? $raw->fields : array() as $field ) {
		foreach ( array( 'inputs', 'options' ) as $key ) {
			$lists = $lists && ( ! property_exists( $field, $key ) || is_array( $field->$key ) );
		}
	}
	if ( ! $lists ) { return "a list in it (its fields, or a field's inputs or options) is written as an object"; }
	if ( $checked['handler'] . ':' . $checked['form'] !== $name ) { return 'it describes another form than its mark names'; }
	return $checked;
}

// Rule 7: whether the export holds a page at a path of the site's own (a redirect's: Form_Description took it for
// one), as a static host serves it: what follows a ? or # is not the page's; each name is percent-decoded and the dot
// segments worked out, as a browser does; a name that decodes to a slash, a backslash or a NUL leads to no page.
function has_page( $root, $to ) {
	$names  = explode( '/', (string) preg_replace( '/[?\#].*\z/s', '', $to ) );
	$folder = in_array( rawurldecode( (string) end( $names ) ), array( '', '.', '..' ), true );
	$out    = array();
	foreach ( $names as $n ) {
		$n = rawurldecode( $n );
		if ( '..' === $n ) { array_pop( $out ); }
		elseif ( '' === $n || '.' === $n ) { continue; }
		elseif ( false !== strpbrk( $n, "/\\\0" ) ) { return false; }
		else { $out[] = $n; }
	}
	$rel   = implode( '/', $out );
	$index = $root . ( '' === $rel ? '' : "/$rel" ) . '/index.html';
	if ( is_file( $index ) && ! is_link( $index ) ) { return true; }
	if ( $folder || '' === $rel ) { return false; }
	$file = "$root/$rel";
	return is_file( $file ) && ! is_link( $file ) && is_page( $file, strtolower( pathinfo( $rel, PATHINFO_EXTENSION ) ) );
}

// Whether every & in an attribute's value begins a whole character reference ending in ;, and PHP decodes each one: a
// browser and libxml decode &#45 and &amp with no ; too, which PHP doesn't, and a browser reads a reference PHP leaves
// as it is (&#128;, a euro sign; &#0;, U+FFFD) otherwise again. An id or a form value outside that could name one form
// to this reading and another to a browser.
function whole_references( $v ) {
	$reference = '/&(?:#[0-9]+|#[xX][0-9A-Fa-f]+|[A-Za-z][A-Za-z0-9]*);/';
	return false === strpos( (string) preg_replace( $reference, '', $v ), '&' )
		&& 0 === preg_match( $reference, html_entity_decode( $v, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
}

// Where a script's text ends in HTML, as a browser's tokenizer ends it (the script data states): at the first </script
// (followed by a space, a / or a >), unless an <!-- comes before it; then a <script (followed by the same) holds the
// text open past a </script, which takes it back to the <!--'s, and a --> ends all of that. The offset of the </script
// that ends it, or false when nothing does.
function script_end( $html, $i ) {
	$state = 0;   // 0: plain; 1: after an <!-- (escaped); 2: past a <script there (double escaped)
	while ( 1 === preg_match( '/<!--|-->|<(\/?)script[\t\n\f\r \/>]/i', $html, $m, PREG_OFFSET_CAPTURE, $i ) ) {
		$at = $m[0][1];
		$t  = strtolower( $m[0][0] );
		if ( '<!--' === $t ) {
			if ( 0 === $state ) { $state = 1; }
			$i = $at + 2;   // (its dashes may end it at once: <!-->)
		} elseif ( '-->' === $t ) {
			$state = 0;
			$i     = $at + 3;
		} elseif ( '/' === $m[1][0] ) {
			if ( 2 !== $state ) { return $at; }
			$state = 1;
			$i     = $at + 2;
		} else {
			if ( 1 === $state ) { $state = 2; }
			$i = $at + 1;
		}
	}
	return false;
}

// Rule 9: what a browser makes of a page's forms and marks, read from its markup as a browser's tokenizer reads it: a
// comment to its end (<!--> and <!---> are whole ones, and --!> ends one too), a tag's attributes with their values
// (quoted or not, entities decoded, the first of two kept), and the text of the elements whose content is no markup in
// HTML (script, style, textarea, title and the like; a noscript's too for a browser that runs scripts, $scripting) to
// where a browser ends it (a script's by script_end()). A browser keeps one form open from a form's start tag to the
// next </form>, whatever ends between; inside a template a form opens and ends nothing; inside a select a browser may
// ignore a </form>, so none there is taken to end one. At a tag a browser leaves svg and math at, so does this.
// What it can't follow as a browser does, or what libxml reads otherwise, it says so of, and the page is refused
// rather than guessed at: a comment written <!--> or <!---> ('comment'); an id or a form value with a & that is not a
// whole reference PHP decodes ('ampersand'); an element's text that runs on to the end of the page ('unread'); a form
// tag in a template while a form is open ('template'); and in svg or math, where a browser reads markup by other rules,
// what is described where 'foreign' is set below. An attribute parted from the one before by a / or a form feed sets
// 'parted', and the page is read on. Else 'opened' when a form is opened while another is, 'button' when a button a
// browser gives a marked form sends it another way, or ''. With what it found, wherever it stands: how many forms
// marked either way, descriptions and blocks there are, the marked forms' ids, and the ids named (form="ID") by every
// tag that says how to send its form.
function as_a_browser_reads( $html, $scripting ) {
	$text = array( 'script', 'style', 'xmp', 'iframe', 'noembed', 'noframes', 'textarea', 'title' );
	if ( $scripting ) { $text[] = 'noscript'; }
	// in svg or math, the elements a browser reads otherwise than in HTML (as text there, as HTML, or as neither)
	$plain = array( 'script', 'style', 'xmp', 'iframe', 'noembed', 'noframes', 'textarea', 'title', 'noscript', 'plaintext', 'template',
		'select', 'desc', 'foreignobject', 'mi', 'mo', 'mn', 'ms', 'mtext', 'annotation-xml' );
	$r        = array( 'why' => '', 'parted' => false, 'forms' => 0, 'descriptions' => 0, 'blocks' => 0, 'ids' => array(), 'naming' => array() );
	$open     = null;    // the form a browser has open: null for none, else whether it is marked
	$template = 0;       // how deep in templates
	$select   = false;
	$foreign  = 0;       // how deep in svg and math
	$len      = strlen( $html );
	for ( $i = strpos( $html, '<' ); false !== $i; $i = $i < $len ? strpos( $html, '<', $i ) : false ) {
		if ( '<!--' === substr( $html, $i, 4 ) ) {
			// <!--> and <!---> end at once to a browser, and libxml reads on to the next -->: the two would see different
			// pages from there, so a page with a marked form may have neither ('comment'). No honest page writes one:
			// <!--[if !IE]><!--> begins with neither.
			if ( '>' === substr( $html, $i + 4, 1 ) || '->' === substr( $html, $i + 4, 2 ) ) { $r['why'] = 'comment'; return $r; }
			$a = strpos( $html, '-->', $i + 4 );
			$b = strpos( $html, '--!>', $i + 4 );
			if ( false === $a && false === $b ) { break; }   // the rest of the page is the comment, to a browser too
			$i = ( false === $b || ( false !== $a && $a < $b ) ) ? $a + 3 : $b + 4;
			continue;
		}
		// In svg or math a CDATA section is text to its ]]>; in HTML, a comment to the first >. Outside an element's text
		// (below), the two readings could be in different content, so it is not followed.
		if ( $foreign > 0 && '<![CDATA[' === substr( $html, $i, 9 ) ) { $r['why'] = 'foreign'; return $r; }
		if ( 1 !== preg_match( '/\G<(\/?)([A-Za-z][^\t\n\f\r \/>]*)/', $html, $m, 0, $i ) ) {
			$next = substr( $html, $i + 1, 1 );
			if ( '!' === $next || '?' === $next || ( '/' === $next && '>' !== substr( $html, $i + 2, 1 ) ) ) {
				// a doctype, or what a browser reads as a comment (<? or <! with no --, </ with no name): to the next >
				$e = strpos( $html, '>', $i + 1 );
				if ( false === $e ) { break; }
				$i = $e + 1;
			} else {
				$i++;   // a < that begins nothing is text
			}
			continue;
		}
		$end = '/' === $m[1];
		$tag = strtolower( $m[2] );
		$j   = $i + strlen( $m[0] );
		$has = array();   // its attributes, by name: the first of two, as a browser keeps it
		while ( 1 === preg_match( '/\G([\t\n\f\r \/]*)([^\t\n\f\r \/>][^\t\n\f\r \/>=]*)(?:[\t\n\f\r ]*=[\t\n\f\r ]*("[^"]*(?:"|\z)|\'[^\']*(?:\'|\z)|[^\t\n\f\r >]*))?/', $html, $at, 0, $j ) ) {
			// An attribute parted from what is before it by a / (with nothing between) or a form feed: a browser reads
			// either as a space, and libxml drops the attribute (a form's first method, a control's form, a mark).
			// Refused, and the page read on, for what else the two readings make of it ('parted').
			if ( '/' === substr( $at[1], -1 ) || false !== strpos( $at[1], "\f" ) ) { $r['parted'] = true; }
			$name = strtolower( $at[2] );
			if ( ! array_key_exists( $name, $has ) ) {
				$v = $at[3] ?? '';
				if ( '' !== $v && ( '"' === $v[0] || "'" === $v[0] ) ) {
					$v = substr( $v, -1 ) === $v[0] && strlen( $v ) > 1 ? substr( $v, 1, -1 ) : substr( $v, 1 );
				}
				// an id or a form value is a name the two readings must read alike ('ampersand')
				if ( ( 'id' === $name || 'form' === $name ) && ! whole_references( $v ) ) { $r['why'] = 'ampersand'; return $r; }
				$has[ $name ] = html_entity_decode( $v, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			}
			$j += strlen( $at[0] );
		}
		$n    = strspn( $html, "\t\n\f\r /", $j );
		$self = $n > 0 && '/' === $html[ $j + $n - 1 ];   // <path/>: in svg or math it holds nothing
		$j   += $n;
		if ( $j >= $len ) { break; }   // a tag the page ends inside: a browser makes nothing of it
		$i = $j + 1;                   // past the > that ends it
		if ( ! $end ) {
			// what it found, wherever it stands, to be held against what libxml found
			$classes = isset( $has['class'] ) ? array_map( 'strtolower', preg_split( '/[\t\n\f\r ]+/', $has['class'], -1, PREG_SPLIT_NO_EMPTY ) ) : array();
			if ( 'form' === $tag && ( isset( $has[ FORMS_MARK ] ) || isset( $has[ FORM_MARK ] ) ) ) {
				$r['forms']++;
				if ( isset( $has['id'] ) ) { $r['ids'][] = $has['id']; }
			}
			if ( ! ( 'form' === $tag && isset( $has[ FORMS_MARK ] ) ) && ( isset( $has[ FORMS_MARK ] ) || in_array( Offprint\Form_Description::BLOCK_CLASS, $classes, true ) ) ) { $r['descriptions']++; }
			if ( isset( $has['id'] ) && BLOCK_ID === $has['id'] ) { $r['blocks']++; }
			if ( isset( $has['form'] ) && array_intersect_key( $has, array_flip( SENDS ) ) ) { $r['naming'][] = $has['form']; }
		}
		// A tag a browser leaves svg and math at (an HTML one: a p, a div, a b, a font with a colour; </p> and </br>) is
		// read from here as HTML's, as a browser reads it.
		if ( $foreign > 0 && ( ( ! $end && ( in_array( $tag, BREAKOUT, true ) || ( 'font' === $tag && array_intersect_key( $has, array_flip( array( 'color', 'face', 'size' ) ) ) ) ) )
			|| ( $end && ( 'p' === $tag || 'br' === $tag ) ) ) ) {
			$foreign = 0;
		}
		if ( $foreign > 0 ) {
			if ( 'form' === $tag ) { $r['why'] = 'foreign'; return $r; }
			// a </template> there ends a template outside for a browser (it walks out of the svg to it), not for this
			if ( 'template' === $tag && $end ) { $r['why'] = 'foreign'; return $r; }
			// (a tag a browser reads as HTML's again, past a p that ends the svg for it, is a control of the open form)
			if ( true === $open && ! $end && array_intersect_key( $has, array_flip( SENDS ) ) ) { $r['why'] = 'button'; return $r; }
			if ( 'svg' === $tag || 'math' === $tag ) {
				if ( $end ) { $foreign--; } elseif ( ! $self ) { $foreign++; }
			} elseif ( ! $end && ! $self && in_array( $tag, $plain, true ) ) {
				// Followed only where svg's or math's reading and HTML's agree: both end it at the first </name (HTML's
				// text does), on text, and on CDATA sections closed before that (text to svg; text to HTML too). Not a
				// script that holds an <!-- (HTML's would end it elsewhere), and not HTML inside a foreignObject, desc,
				// title, mi, mtext or the like: a browser builds a tree there, and whether the element's end tag ends it
				// turns on what is open in that tree (an end tag it ignores leaves the two readings apart), which is
				// the tree builder's work, not this reading's.
				if ( 1 !== preg_match( '/<\/' . preg_quote( $tag, '/' ) . '[\t\n\f\r \/>]/i', $html, $e, PREG_OFFSET_CAPTURE, $i ) ) { $r['why'] = 'unread'; return $r; }
				$body = substr( $html, $i, $e[0][1] - $i );
				if ( false !== strpos( (string) preg_replace( '/<!\[CDATA\[.*?\]\]>/s', '', $body ), '<' ) || ( 'script' === $tag && false !== strpos( $body, '<!--' ) ) ) { $r['why'] = 'foreign'; return $r; }
				$i = $e[0][1];
			}
			continue;
		}
		if ( ( 'svg' === $tag || 'math' === $tag ) && ! $end ) {
			if ( ! $self ) { $foreign = 1; }
			continue;
		}
		if ( $template > 0 ) {
			if ( 'template' === $tag ) { $template += $end ? -1 : 1; }
			// a form tag in a template opens and ends nothing to a browser, as to this; but not while a form is open
			// ('template'): there it is refused rather than reasoned about
			elseif ( 'form' === $tag && null !== $open ) { $r['why'] = 'template'; return $r; }
		} elseif ( 'template' === $tag ) {
			if ( ! $end ) { $template = 1; }
		} elseif ( 'form' === $tag ) {
			if ( $end ) {
				if ( ! $select ) { $open = null; }
			} elseif ( null !== $open ) {
				$r['why'] = 'opened';
				return $r;
			} else {
				$open = isset( $has[ FORMS_MARK ] ) || isset( $has[ FORM_MARK ] );
			}
		} elseif ( 'select' === $tag ) {
			$select = ! $end;
		} elseif ( true === $open && ! $end && array_intersect_key( $has, array_flip( SENDS ) ) ) {
			$r['why'] = 'button';
			return $r;
		}
		if ( ! $end && 'plaintext' === $tag ) { $r['why'] = 'unread'; return $r; }   // the rest of the page is its text
		if ( ! $end && in_array( $tag, $text, true ) ) {
			// its text, to where a browser ends it: a script's by the script data states, the others' at their end tag
			$e = 'script' === $tag ? script_end( $html, $i )
				: ( 1 === preg_match( '/<\/' . $tag . '[\t\n\f\r \/>]/i', $html, $em, PREG_OFFSET_CAPTURE, $i ) ? $em[0][1] : false );
			if ( false === $e ) { $r['why'] = 'unread'; return $r; }
			$i = $e;
		}
	}
	return $r;
}

$found = array();
$with_block = array();
$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
foreach ( $it as $file ) {
	if ( $file->isLink() || ! $file->isFile() || ! is_page( $file->getPathname(), strtolower( $file->getExtension() ) ) ) { continue; }
	$rel = substr( $file->getPathname(), strlen( $root ) + 1 );
	if ( $file->getSize() > MAX_MARKUP_BYTES ) { continue; }   // (bin/check-site-addresses.php refuses it)
	$html = file_get_contents( $file->getPathname() );
	if ( false === $html ) { $found[ "$rel: could not be read" ] = true; continue; }
	// An .xml file in UTF-16 or UTF-32 (a feed may be: the address check reads it in its own encoding; or an XHTML page,
	// which a browser renders) is converted to UTF-8 and read so: its encoding told by its byte order mark or, with none,
	// by the zero bytes beside its first <, as the XML specification tells one (an encoding its XML declaration names
	// otherwise is not looked at). Every character of it holds NUL bytes as written, at the first of which libxml would
	// stop and read nothing.
	if ( 'xml' === strtolower( $file->getExtension() ) && 1 === preg_match( '/\A(\x00\x00\xFE\xFF|\xFF\xFE\x00\x00|\xFE\xFF|\xFF\xFE|\x00\x00\x00<|<\x00\x00\x00|\x00<|<\x00)/', $html, $bom ) ) {
		$encodings = array( "\x00\x00\xFE\xFF" => 'UTF-32BE', "\xFF\xFE\x00\x00" => 'UTF-32LE', "\xFE\xFF" => 'UTF-16BE', "\xFF\xFE" => 'UTF-16LE',
			"\x00\x00\x00<" => 'UTF-32BE', "<\x00\x00\x00" => 'UTF-32LE', "\x00<" => 'UTF-16BE', "<\x00" => 'UTF-16LE' );
		$mark = in_array( $bom[1], array( "\x00\x00\xFE\xFF", "\xFF\xFE\x00\x00", "\xFE\xFF", "\xFF\xFE" ), true );   // (else its first character)
		$html = (string) mb_convert_encoding( $mark ? substr( $html, strlen( $bom[1] ) ) : $html, 'UTF-8', $encodings[ $bom[1] ] );
	}
	// A NUL byte, on any site (rule 10): no page needs one, and a browser reads it as U+FFFD and reads on, where libxml
	// stops reading the page there, with no error it calls fatal: every rule here would read only what comes before it.
	if ( false !== strpos( $html, "\0" ) ) {
		$found[ "$rel: holds a NUL byte, which no page needs (a browser reads it as U+FFFD, and reads on), and at which this check's HTML parser stops reading: nothing after it would be checked." ] = true;
		continue;
	}
	// Nothing to look at in a page with no tag that could be a block, a form or a button, and no entity that could
	// spell one. (A page in another encoding than UTF-8, where these bytes would not show, is refused elsewhere.)
	if ( false === stripos( $html, 'pigeonhole' ) && false === stripos( $html, 'form' ) && false === strpos( $html, '&' ) ) { continue; }
	$doc = new DOMDocument();
	libxml_use_internal_errors( true );
	$doc->loadHTML( '<?xml encoding="utf-8"?>' . $html, LIBXML_NONET | LIBXML_PARSEHUGE );
	// (A page the parser could not read to its end is reported by bin/check-site-addresses.php when libxml calls the
	// error fatal. At a NUL byte it stops with no such error, which is why one is refused above; and what it reads other
	// than a browser does, rule 9 looks for.)
	libxml_clear_errors();

	$feed = is_feed( $html, strtolower( $file->getExtension() ) );
	$d    = dirname( $rel );
	$dir  = '.' === $d ? '/' : '/' . $d . '/';
	$base = null;
	foreach ( $doc->getElementsByTagName( 'base' ) as $b ) {   // the first <base href> decides how a relative address resolves
		if ( ! $b->hasAttribute( 'href' ) ) { continue; }
		$href = str_replace( '\\', '/', (string) preg_replace( '/[\x00-\x20\x7f]+/', '', $b->getAttribute( 'href' ) ) );
		$bhost = null;
		if ( preg_match( '#\A(?:[a-z][a-z0-9+.-]*:)?//+([^/?\#]*)#i', $href, $m ) ) {
			$bhost = rtrim( (string) preg_replace( '/:[0-9]*\z/', '', strtolower( (string) preg_replace( '/\A.*@/', '', $m[1] ) ) ), '.' );
		}
		$bpath = site_path( $href, $dir, null, null === $bhost ? $host : $bhost );
		$bpath = null === $bpath ? '/' : $bpath;
		$base  = array( $bhost, '/' === substr( (string) preg_replace( '/[?\#].*\z/s', '', $href ), -1 ) ? rtrim( $bpath, '/' ) . '/' : rtrim( dirname( $bpath ), '/' ) . '/' );
		break;
	}

	$blocks = array(); $forms = array(); $senders = array();
	$marked = array();          // the forms of rule 5, each as the page has it
	$is_marked = array();       // ... by object id
	$has_field = array();       // of those, the ones that hold the hidden field, by object id
	$comment_marked = array();  // ... and the ones that carry the comment form's mark, on them or in them
	$descriptions = array();    // whatever could be a form's description (rule 6)
	$words = array();           // how many elements hold the words each form shows once sent (rule 7), by name
	$not_shown = array();       // the marks of forms not shown, by name
	$naming = array();          // the ids that controls name (form="ID") and send another way (rule 3)
	$first = array();           // the first element with each id (a control naming an id belongs to it)
	$dom_forms = 0;             // how many forms are marked either way, as libxml reads the page (rule 9)
	foreach ( $doc->getElementsByTagName( '*' ) as $el ) {
		if ( $el->hasAttribute( 'id' ) && BLOCK_ID === $el->getAttribute( 'id' ) ) { $blocks[] = $el; }
		if ( $el->hasAttribute( 'id' ) && ! isset( $first[ $el->getAttribute( 'id' ) ] ) ) { $first[ $el->getAttribute( 'id' ) ] = $el; }
		if ( is_marked_form( $el ) ) { $dom_forms++; }
		$name  = strtolower( $el->nodeName );
		$field = $el->hasAttribute( 'name' ) && HIDDEN_FIELD === $el->getAttribute( 'name' );
		if ( $el->hasAttribute( FORM_MARK ) || $field ) {
			// the tool's own comment form: the element marked, or the form that holds its hidden field. A form of rule 5
			// holds the field too, and is never the comment form: what it holds is kept for its own rules, which refuse
			// it the comment form's mark (the loader would read it as both).
			$form = $el;
			while ( $form && 'form' !== strtolower( $form->nodeName ) ) { $form = $form->parentNode instanceof DOMElement ? $form->parentNode : null; }
			if ( $form && $form->hasAttribute( FORMS_MARK ) ) {
				if ( $field ) { $has_field[ spl_object_id( $form ) ] = true; }
				if ( $el->hasAttribute( FORM_MARK ) ) { $comment_marked[ spl_object_id( $form ) ] = true; }
			} else {
				$forms[ spl_object_id( $form ? $form : $el ) ] = $form ? $form : $el;
			}
		}
		// A form of rule 5 is a form element with its mark; a description, what else has the mark, or the class the
		// script finds a description by (in any letter case, as a browser matches it in a page with no doctype).
		if ( 'form' === $name && $el->hasAttribute( FORMS_MARK ) ) {
			$marked[] = $el;
			$is_marked[ spl_object_id( $el ) ] = true;
		} elseif ( $el->hasAttribute( FORMS_MARK ) || in_array( Offprint\Form_Description::BLOCK_CLASS, array_map( 'strtolower', classes( $el ) ), true ) ) {
			$descriptions[] = $el;
		}
		if ( $el->hasAttribute( CONFIRMATION_MARK ) ) { $w = (string) $el->getAttribute( CONFIRMATION_MARK ); $words[ $w ] = ( $words[ $w ] ?? 0 ) + 1; }
		if ( $el->hasAttribute( UNSUPPORTED_MARK ) ) { $not_shown[] = $el->getAttribute( UNSUPPORTED_MARK ); }
		if ( $el->hasAttribute( 'form' ) && sends_another_way( $el ) ) { $naming[ $el->getAttribute( 'form' ) ] = true; }
		if ( null !== $want ) {
			// anything that could send to the path: a form by its address, a button by the address it gives its form
			if ( 'form' === $name && $el->hasAttribute( 'action' ) && site_path( $el->getAttribute( 'action' ), $dir, $base, $host ) === $want['path'] ) { $senders[ spl_object_id( $el ) ] = $el; }
			if ( $el->hasAttribute( 'formaction' ) && site_path( $el->getAttribute( 'formaction' ), $dir, $base, $host ) === $want['path'] ) { $senders[ spl_object_id( $el ) ] = $el; }
		}
	}

	$good = false;
	if ( $blocks ) {
		if ( null === $want ) {
			$found[ "$rel: carries a comment form's settings (the " . BLOCK_ID . ' block), but site.json has no "pigeonhole" block. ' . REMAKE ] = true;
		} elseif ( count( $blocks ) > 1 ) {
			$found[ "$rel: carries a comment form's settings (the " . BLOCK_ID . ' block) more than once; a page has one.' ] = true;
		} else {
			$why = block_problem( $blocks[0], $want );
			if ( '' === $why ) { $good = true; $with_block[] = $rel; }
			else { $found[ "$rel: its comment form's settings (the " . BLOCK_ID . " block) are not right: $why. " . REMAKE ] = true; }
		}
	}

	// The tool's own form: only on a page with the right block, once, and unable to post by itself.
	$own = null;
	$button_said = false;   // a line names a button that sends a marked form another way (rule 9 then says no more)
	if ( $forms ) {
		if ( null === $want ) {
			$found[ "$rel: has a pigeonhole's comment form, but site.json has no \"pigeonhole\" block. " . REMAKE ] = true;
		} elseif ( ! $blocks ) {
			$found[ "$rel: has a pigeonhole's comment form, but not the block that says whose keys a comment is encrypted to; a comment sent from it would go nowhere." ] = true;
		} elseif ( count( $forms ) > 1 ) {
			$found[ "$rel: has a pigeonhole's comment form more than once; a page has one." ] = true;
		} else {
			$own = reset( $forms );
			$bad = '';
			if ( 'form' !== strtolower( $own->nodeName ) ) { $bad = 'its mark or its hidden field is not in a form'; }
			elseif ( ! $own->hasAttribute( FORM_MARK ) ) { $bad = 'it is not marked as one'; }
			// "dialog" exactly, in any letter case: a browser trims no keyword, and reads one it doesn't know (" dialog ")
			// as "get", which sends what was typed in the address
			elseif ( 'dialog' !== strtolower( $own->getAttribute( 'method' ) ) ) { $bad = 'it could post what a visitor typed, readable, should the script not run (its method is not "dialog")'; }
			elseif ( $own->getAttribute( 'action' ) !== $want['path'] ) { $bad = 'its address is not the pigeonhole\'s path'; }
			else {
				foreach ( $own->getElementsByTagName( '*' ) as $inner ) {
					if ( sends_another_way( $inner ) ) { $bad = 'a button in it sends it another way'; break; }
				}
				// (rule 3) a control in it that is another form's, and a button elsewhere that names it: WordPress gives
				// the comment form an id
				if ( '' === $bad && belongs_elsewhere( $own, $first ) ) { $bad = 'a control in it belongs to another form (its form attribute names another)'; }
				if ( '' === $bad && named_elsewhere( $own, $naming ) ) { $bad = 'a button elsewhere on the page names it by its id, and sends it another way'; }
			}
			if ( '' !== $bad ) { $found[ "$rel: its comment form is not as this Offprint prints it: $bad." ] = true; }
			$button_said = 0 === strpos( $bad, 'a button' );
		}
	}

	// Forms made with a forms plugin (rule 5): each as Forms::form_tag hands its tag back, on a page with the right block.
	$copies = array();   // how many times the page has each form, by name
	foreach ( $marked as $f ) {
		$fname = $f->getAttribute( FORMS_MARK );
		if ( null === $want ) {
			$found[ "$rel: has a form made to send to a pigeonhole" . named( $fname ) . ', but site.json has no "pigeonhole" block. ' . REMAKE ] = true;
			continue;
		}
		if ( $feed ) {
			$found[ "$rel: is a feed, and has a form made to send to a pigeonhole" . named( $fname ) . '; ' . IN_FEED ] = true;
			continue;
		}
		if ( is_form_name( $fname ) ) { $copies[ $fname ] = ( $copies[ $fname ] ?? 0 ) + 1; }
		if ( ! $blocks ) {
			$found[ "$rel: has a form made to send to a pigeonhole" . named( $fname ) . ', but not the block that says whose keys what is sent is encrypted to; what is sent from it would go nowhere.' ] = true;
			continue;
		}
		$id  = spl_object_id( $f );
		$bad = '';
		if ( isset( $comment_marked[ $id ] ) ) { $bad = 'it is marked as the comment form too (' . FORM_MARK . ')'; }
		elseif ( ! is_form_name( $fname ) ) { $bad = "its mark is not a form's name"; }
		// "dialog" exactly, in any letter case: a browser trims no keyword, and reads one it doesn't know as "get"
		elseif ( 'dialog' !== strtolower( $f->getAttribute( 'method' ) ) ) { $bad = 'it could post what a visitor typed, readable, should the script not run (its method is not "dialog")'; }
		elseif ( $f->getAttribute( 'action' ) !== $want['path'] ) { $bad = 'its address is not the pigeonhole\'s path'; }
		elseif ( ! isset( $has_field[ $id ] ) ) { $bad = 'it lacks the field no person sees (' . HIDDEN_FIELD . ')'; }
		else {
			foreach ( $f->getElementsByTagName( '*' ) as $inner ) {
				if ( sends_another_way( $inner ) ) { $bad = 'a button in it sends it another way'; break; }
			}
			if ( '' === $bad && belongs_elsewhere( $f, $first ) ) { $bad = 'a control in it belongs to another form (its form attribute names another)'; }
			if ( '' === $bad && named_elsewhere( $f, $naming ) ) { $bad = 'a button elsewhere on the page names it by its id, and sends it another way'; }
		}
		if ( '' !== $bad ) {
			$found[ "$rel: " . ( is_form_name( $fname ) ? "its form $fname" : 'a form marked ' . FORMS_MARK ) . " is not as this Offprint prints it: $bad." ] = true;
			$button_said = $button_said || 0 === strpos( $bad, 'a button' );
		}
	}
	// Each one's description (rule 6): once a page, whatever the form's copies, and one the tool's own rules pass.
	$described = array(); $twice = array();
	foreach ( $descriptions as $el ) {
		$dname = $el->getAttribute( FORMS_MARK );
		if ( null === $want ) {
			$found[ "$rel: carries a form's description" . named( $dname ) . ', but site.json has no "pigeonhole" block. ' . REMAKE ] = true;
			continue;
		}
		if ( $feed ) {
			$found[ "$rel: is a feed, and carries a form's description" . named( $dname ) . '; ' . IN_FEED ] = true;
			continue;
		}
		if ( ! is_form_name( $dname ) ) {
			$found[ "$rel: carries a form's description whose mark is not a form's name (" . FORMS_MARK . ').' ] = true;
			continue;
		}
		if ( array_key_exists( $dname, $described ) ) { $twice[ $dname ] = true; continue; }
		$described[ $dname ] = description( $el, $dname );
		if ( is_string( $described[ $dname ] ) ) { $found[ "$rel: the description of its form $dname is not right: {$described[ $dname ]}." ] = true; }
		if ( ! isset( $copies[ $dname ] ) ) { $found[ "$rel: carries a description of a form ($dname) that is not on the page; this Offprint prints one only beside its form." ] = true; }
	}
	// And what each shows once it is sent (rule 7).
	foreach ( $copies as $fname => $n ) {
		$fname = (string) $fname;
		$not   = "$rel: its form $fname is not as this Offprint prints it:";
		if ( isset( $twice[ $fname ] ) ) { $found[ "$not the page describes it more than once; a form has one." ] = true; }
		if ( ! array_key_exists( $fname, $described ) ) { $found[ "$not the page has no description of it." ] = true; continue; }
		$then = is_array( $described[ $fname ] ) ? $described[ $fname ]['confirmation'] : null;
		if ( null === $then ) { continue; }   // (its description's line says why)
		if ( 'message' === $then['type'] ) {
			$k = $words[ $fname ] ?? 0;
			if ( 0 === $k ) { $found[ "$not the page has no words for it to show once it is sent (an element marked " . CONFIRMATION_MARK . ' with its name).' ] = true; }
			elseif ( $k > $n ) { $found[ "$not the page has more words for it to show once it is sent than copies of it; there are words beside each." ] = true; }
		} elseif ( $export && ! has_page( $root, $then['to'] ) ) {
			$found[ "$not it takes a visitor, once it is sent, to a path the export has no page for." ] = true;
		}
	}
	// On a site with no pigeonhole, none of it can come from the contract, which does nothing there (rule 8).
	if ( null === $want ) {
		foreach ( array_keys( $words ) as $w ) {
			$found[ "$rel: carries the words a form shows once sent" . named( (string) $w ) . ', but site.json has no "pigeonhole" block. ' . REMAKE ] = true;
		}
		foreach ( $not_shown as $u ) {
			$found[ "$rel: carries the mark of a form not shown" . named( $u ) . ', but site.json has no "pigeonhole" block. ' . REMAKE ] = true;
		}
	} elseif ( $feed ) {   // (rule 5: nor does a feed)
		foreach ( array_keys( $words ) as $w ) {
			$found[ "$rel: is a feed, and carries the words a form shows once sent" . named( (string) $w ) . '; ' . IN_FEED ] = true;
		}
	}
	// How a browser reads the page (rule 9), by a browser that runs scripts and by one that doesn't: on a site with a
	// pigeonhole, where the page has a marked form, or its bytes name a mark at all (a browser may see a form libxml
	// doesn't). (A feed may have none: rule 5. On a site with none, rule 8 refuses every marked form libxml sees, and a
	// post that only names the mark in its words is no form.)
	if ( null !== $want && ! $feed && ( $marked || $forms || false !== stripos( $html, FORMS_MARK ) || false !== stripos( $html, FORM_MARK ) ) ) {
		$ids = array();   // the marked forms' ids, as libxml reads them
		foreach ( array_merge( $marked, null !== $own ? array( $own ) : array() ) as $f ) {
			if ( $f->hasAttribute( 'id' ) ) { $ids[] = $f->getAttribute( 'id' ); }
		}
		$says = array(
			'opened'   => 'has a form opened while another is still open (one inside another, or after one with no </form>): a browser ignores the second, and gives what is typed in it to the first, which could post it readable. Close each form before the next.',
			'button'   => "has a button that a browser gives to a form made to send to the pigeonhole (in the form, or after it where the form's element ends before its </form>) and that says how to send it (formaction, formmethod, formtarget or formenctype), which could post what a visitor typed, readable.",
			'named'    => "has a button that names a form made to send to the pigeonhole by its id and says how to send it, where this check's HTML parser doesn't see it; it could post what a visitor typed, readable.",
			'unseen'   => "has a form made to send to the pigeonhole, its description or the pigeonhole's block where a browser sees it and this check's HTML parser does not, or the other way round; a page may have none such.",
			'unread'   => "has an element whose text runs on to the end of the page (it is never closed), so the rest can't be read as a browser reads it; a page with a form made to send to the pigeonhole may have none.",
			'template' => "has a form tag inside a template while a form is open, which this check can't follow as a browser does; a page with a form made to send to the pigeonhole may have none.",
			'foreign'  => "has, inside svg or math, what this check can't follow as a browser does (a form tag, a </template>, a CDATA section outside an element's text, or a title, style, script, desc, foreignObject, mtext or the like holding more than text); a page with a form made to send to the pigeonhole may have none.",
			'parted'   => "has a tag whose attributes are parted by a / or a form feed, which a browser reads as a space and this check's HTML parser drops the next attribute at; a page with a form made to send to the pigeonhole may have none.",
			'comment'  => "has a comment written <!--> or <!--->, which a browser ends at once and this check's HTML parser reads on to the next -->; a page with a form made to send to the pigeonhole may have none.",
			'ampersand' => 'has an id or a form attribute holding a & that is not a whole character reference (one ending in ;) this check reads as a browser does, so the two could read different names in it; a page with a form made to send to the pigeonhole may have none.',
		);
		foreach ( array( true, false ) as $scripting ) {
			$read = as_a_browser_reads( $html, $scripting );
			$why  = $read['why'];
			// what a browser sees and libxml doesn't (after <!-->, say), or the other way round: the rules above read the
			// wrong page
			if ( '' === $why && ( $read['forms'] !== $dom_forms || $read['descriptions'] !== count( $descriptions ) || $read['blocks'] !== count( $blocks ) ) ) { $why = 'unseen'; }
			// a button that names a marked form and says how to send it, wherever it stands, seen or not by libxml (rule 3)
			if ( '' === $why && array_intersect( $read['naming'], array_merge( $read['ids'], $ids ) ) ) { $why = 'named'; }
			if ( '' !== $why && ! ( $button_said && ( 'button' === $why || 'named' === $why ) ) ) { $found[ "$rel: " . $says[ $why ] ] = true; }
			if ( $read['parted'] ) { $found[ "$rel: " . $says['parted'] ] = true; }
		}
	}

	// And nothing else sends to the path.
	foreach ( $senders as $id => $el ) {
		if ( null !== $own && spl_object_id( $own ) === $id ) { continue; }
		if ( isset( $is_marked[ $id ] ) ) { continue; }   // a form of rule 5: its own rules say what is wrong with it
		$found[ "$rel: has a form or a button that sends to {$want['path']}, the pigeonhole's path, and is not the comment form this Offprint prints; it would post what a visitor typed, readable." ] = true;
		break;
	}
}

// The two scripts: the tool's own, where the export has them; and there, for a page that carries the block.
foreach ( SCRIPTS as $name ) {
	$rel  = SCRIPTS_AT . '/' . $name;
	$mine = "$tool/$name";
	$its  = "$root/$rel";
	if ( ! is_file( $mine ) || is_link( $mine ) ) { $found[ "the comment-form check could not run: this Offprint has no plugin/offprint/$name" ] = true; continue; }
	if ( ! file_exists( $its ) && ! is_link( $its ) ) {
		if ( $with_block ) { $found[ "{$with_block[0]}: carries a comment form's settings, but the export has no $rel, the script that sends a comment." ] = true; }
		continue;
	}
	if ( is_link( $its ) || ! is_file( $its ) || filesize( $its ) !== filesize( $mine ) || ! hash_equals( (string) hash_file( 'sha256', $mine ), (string) hash_file( 'sha256', $its ) ) ) {
		$found[ "$rel: is not this Offprint's own script (plugin/offprint/$name), byte for byte: the copy WordPress serves was changed, or the site's plugin copy is another Offprint's (offprint setup-wp says how to replace it)." ] = true;
	}
}

$lines = array();
foreach ( array_keys( $found ) as $line ) { $lines[] = preg_replace( '/[\x00-\x1f\x7f]/', '?', $line ); }
sort( $lines );
foreach ( $lines as $line ) { echo $line, "\n"; }
