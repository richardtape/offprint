<?php
// Called by bin/check-site, on an export:            php bin/check-site-pigeonhole.php DIR TOOL_SCRIPTS export
// and by bin/publish's look at the live site, on the one page and the two scripts it fetched (no "export"):
//                                                    php bin/check-site-pigeonhole.php DIR TOOL_SCRIPTS
// The checks of comment forms, and of forms made with a forms plugin (a site's pigeonhole), in an export. Prints one
// line per failure, sorted; nothing when all is right. Exits 2, having read nothing, when its settings are malformed, or
// when this PHP can't read a page as a browser does (lib/html.php says why, in one line).
//
// What a page with a comment form carries is printed by WordPress, which is untrusted, from two values it took when
// its container was made. So what is published is compared here, on the Mac, with site.json's own:
//   CHECK_SITE_PIGEONHOLE_PATH        site.json's pigeonhole.path, or empty for a site with no pigeonhole
//   CHECK_SITE_PIGEONHOLE_RECIPIENTS  its recipients, one or two age public keys with a space between, or empty
//   CHECK_SITE_HOST                   the site's public host (a form's address may be written with it)
// TOOL_SCRIPTS is the tool's own plugin/offprint folder, which holds the two scripts a page loads, and
// src/Form_Description.php, the rules a form's description is held to: the tool's, never a copy an export or a site has.
//
// How a page is read: as a browser builds it, by PHP's HTML parser (Dom\HTMLDocument, the HTML standard's own tokenizer
// and tree builder: lib/html.php), and twice, as a browser that runs no script builds it and as one that runs scripts
// does (the first reads a noscript's content as markup, the second as text). Rules 1 to 8 are asked of each tree, and a
// line either gives is printed once. What a finished tree can't show (which form a browser gave a control to, what a
// template's source holds) lib/html.php recovers by parsing the page again with markers and reading where the parser
// put them; each such parse is read only once it is shown to be the same page, and a page where it can't be is refused
// (rule 9). A feed is read by PHP's XML parser, and the HTML of each post in it by the HTML parser, both ways. On a site
// with a pigeonhole, a file a browser reads with its XML parser is read by PHP's XML parser too (rule 11).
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
//      may a button send a marked form (the comment form, or one of rule 5) another way: not one in it, and not one
//      elsewhere on the page that names it by its id (form="ID"). And no control in a marked form may belong to
//      another: one that names a form by its id is that form's, and is posted by it, readable; it may name only this
//      form, and this form must be the first element with that id, which is the one a browser gives it to. A control's
//      form is the one a browser gives it: the form its form attribute names (the first element with that id, if that
//      is a form; else none), or else the form it stands in. (A form a browser keeps open past its element, and gives
//      the controls that follow to, is rule 9's.)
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
//      usable and send nothing, and Forms::form_tag prints none in a feed. (So rule 9, and what it asks of templates,
//      is not asked of a feed, every mark there being refused already: but for its refusal of a post that has no
//      reading by a browser that runs scripts.) A mark written as XML in the feed itself, outside
//      any post's content (a form in an item, which a browser showing the feed renders as one), is refused too: by rule
//      11 on a site with a pigeonhole, and on one with none by rule 8, from every element of the feed's XML tree.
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
//   9. A page with a marked form (or a form that holds the field offprint_hp), or whose bytes name a mark at all, is
//      refused where a tree can't show what a browser does with its forms. A browser keeps one form open from a
//      form's start tag to the next </form>, whatever elements end between; it ignores the start tag of a form opened
//      meanwhile, and gives every field and button it then meets to the open one. So no form's tag may be dropped so
//      (a marked form would vanish, and what is typed in it be posted, readable, wherever the open one posts); and each
//      form's element must hold the </form> that closes it (or the page's end): not an element that ends first, not
//      one opened in a table (a browser empties it at once), not one never closed, or every control that follows is
//      that form's, where the tree shows it as no form's. That </form> may stand in no select (one browser ends the
//      form there, another reads on) and in no svg or math (where an svg element named form can take it, and leave
//      the form open). A select may hold only what both of the select parsers browsers have keep in one (option,
//      optgroup, hr, script, template, text and comments): the standard of 2025 keeps anything there, the older parser
//      moves it out, so a field or a button could be a form's to one browser and not to the other. And the page is
//      refused where a marked parse can't be shown to be the same page (a form or template tag after a tag's unquoted
//      value, or in a comment written <? or <!).
//      On every page of a site with a pigeonhole, mark or no mark, and every post in a feed there, it is refused where
//      the reading by a browser that runs scripts can't be had: where a noscript tag stands where a marked parse can't
//      be shown to be the same page (as above), where a noframes stands beside a noscript (that reading renames the one
//      to the other), and where the noscripts don't settle in 20 rounds (each changes how the next is read). The rules
//      would otherwise be asked of the other reading alone, and a form only a browser running scripts sees go unread.
//      On every page there too, no select may hold a form: today's parser keeps it there and drops the next form's
//      tag, the older one ignores it and builds the next form, so the two give the page different forms.
//      On every page there too, no frame's srcdoc may hold what a template may not (below), nor another srcdoc, in any
//      letter case, as the parser decoded its value. A browser shows a srcdoc as a page of this site's own (its base is
//      the page's, so a form there whose address is the path posts to it), and this check doesn't read into one.
//      And on a site with a pigeonhole, on a page whose bytes hold <template or that rule 9 is asked of: no template
//      may hold a form's tag, formaction, a mark (data-offprint, offprint-pigeonhole) or a srcdoc (whose value could
//      hold a form written with character references), in any letter case. A browser may show what a template holds (a
//      declarative shadow root renders), and this check doesn't read into one. Nor may one hold a noscript tag: a
//      browser that runs scripts reads a noscript's content there as text, and may end the template elsewhere than
//      either reading here does (lib/html.php renames only the main tree's noscripts). Its source is looked at, from
//      the first > after its <template (the contract's own mark of a form not shown sits on a template's start tag) to
//      the probe before its own </template>, or, on a page that may end with a template left open (inside a comment or
//      a tag's value), to the page's end; a page where a template's start or end can't be told is refused as above.
//  10. On any site, a page with a NUL byte: no page needs one, and a browser drops it in one place (between tags) and
//      reads it as U+FFFD in another (an attribute's value, a script's text), so no page that has one is read. An .xml
//      file in UTF-16 or UTF-32 (a feed may be; an XHTML page a browser renders may be), every character of which holds
//      NUL bytes as written, is read in UTF-8 first, as a browser decodes it. On any site too, a page with an ESC byte:
//      no page needs one, and in a page that names ISO-2022-JP as its encoding (in a meta, which a browser honours
//      where the host names no charset) ESC $ and ESC ( are escapes that change how the bytes after them are read, so
//      one between two letters of a word decodes to nothing and the word shows in no byte. This check reads every page
//      as UTF-8, so no page that has one is read. (A character reference to it changes no decoding.) And on any site, a
//      page the parser fails on is refused, with nothing in it checked.
//  11. On a site with a pigeonhole, a file a browser reads with its XML parser (an .xhtml, .svg or .xml file, or one
//      with no extension whose first bytes, after a UTF-8 mark and white space, are <?xml) is read twice: by PHP's XML
//      parser first (lib/html.php's offprint_html_xml: nothing loaded from the network, nothing substituted; from the
//      file's bytes as they are on disk), before anything looks at its bytes, and then as a page or a feed, above.
//      (A file that is empty or only white space has nothing to read as XML.) A browser renders such a file as XML,
//      where an element in the XHTML namespace is HTML: a form there works, and what the HTML parser reads as text (an
//      xmp's content, a name with a prefix) is markup. So on that tree no element may carry a mark or the block's id
//      (the contract and the comment form print none into such a file), no XHTML form's address, nor any XHTML
//      element's formaction, may lead to the path (rule 3), and no element's srcdoc may hold what a frame's srcdoc on a
//      page may not (rule 9: a browser shows an XHTML iframe's as a page, parsed as HTML). A file whose DOCTYPE
//      declares things of its own (an internal subset) is refused unread: a browser expands what it declares, and this
//      check does not, so an entity could hold a form only the browser sees. A drawing program writes such a DOCTYPE
//      into an honest svg; the line says how to save one without.
//      And a file whose parse stops before its end is refused (libxml stops at a depth, 256 here, and at an error it
//      can't mend, keeping only what came before, where a browser's XML parser may read on): lib/html.php tells it by a
//      marker after the file's last byte that the parser never reached, and no file is read short. A file the XML
//      parser can't read at all is refused (its encoding's name may be one libxml doesn't know, which a browser knows
//      or falls back to UTF-8 for, and renders). And it is read in UTF-8 only: a file whose encoding, as its XML
//      declaration names it (UTF-8 when it names none), is not UTF-8 is refused, its tree unread, since a browser and
//      libxml decode another encoding by tables that need not agree (and in ISO-2022-JP an escape between any two
//      letters decodes to nothing, so no word shows in the bytes). The order: a DOCTYPE's own declarations, a parse
//      that stopped, a file not read at all, an encoding but UTF-8; then the tree is read, always.
//      On a site with no pigeonhole there is nothing for such a file to send to, so it is not read as XML (a feed's
//      marks aside: rule 5).
//
// What this does not do: a plugin that can put a script of its own on a page can read what a visitor types there
// whatever the block says, and one that can write markup no filter has seen can hide an element from one browser and
// show it to another. That is the trust already placed in the owner's WordPress, and no check of the block changes it;
// rules 9 and 10 refuse the ways of hiding one known here, not every way. What a post's author can write (WordPress
// filters it) is read here as a browser reads it. A page is read as UTF-8: one that starts with a UTF-16 or UTF-32
// byte order mark is refused by bin/check-site-addresses.php, and one with an ESC byte here (rule 10), but one that
// names another encoding in a meta is not refused, and is read as UTF-8 all the same (a browser honours that meta where
// the host names no charset). In the other encodings a meta can name (the Encoding Standard's: a meta that names
// UTF-16 means UTF-8, and ISO-2022-KR and its kind decode to one U+FFFD), the bytes of markup (<, >, quotes, =, /, !,
// -, ?, &, #, ;, white space) are ASCII's, as in UTF-8; a byte above 0x7F may take the letter or digit after it into
// one character, where this check reads U+FFFD and the letter. What a srcdoc holds is not read into: one that holds a
// form, a mark or another srcdoc is refused instead (rule 9), on a site with a pigeonhole only. A document a page
// embeds by a data: address is not read: it is another origin's, as a frame from another site is, and its form posts
// to the path only by a whole address, as one on another site can. A file a browser shows through an XSLT
// stylesheet is read as it is written, not as the stylesheet rewrites it. Only the files is_page() and rule 11 name
// are read: one a host serves as HTML or XML under another name (.shtml, .xht, or a file with no extension that starts
// otherwise than is_page() knows) is not. The markers decide no tag themselves: where the parser's answer can't be read
// from them (above), the page is refused, never guessed at. A browser whose parser is not the standard's of today is
// modelled only for a select. What a template holds is not read into: one that holds a form, a mark, a srcdoc or a
// noscript tag is refused instead, on a site with a pigeonhole only; in a file read as XML (rule 11), nothing an XHTML
// template holds is read (a browser's XML parser makes no shadow root of one, so it shows none of it). PHP's XML parser
// goes no deeper than 256 elements here, where a browser's may: a file read as XML whose parse stops before its end is
// refused (rule 11), never read short. Each file is given a time to be read in (offprint_html_deadline: the parser's
// time grows with the square of how deep a page nests); one that takes longer stops the check, which bin/check-site
// then reports as unable to run. Rule 9 is asked on a site with a pigeonhole only: of every page there, whether it has a
// reading by a browser that runs scripts, a form in a select and what a srcdoc holds; what it asks of templates, of a
// page whose bytes hold
// <template too; the rest of it, of a page that has a marked form or names a mark. None of this is a post's author's
// to write: WordPress lets them write no form tag at all.

ini_set( 'memory_limit', '512M' );
const BLOCK_ID = 'offprint-pigeonhole';
const BITS = 18;   // plugin/offprint/src/Pigeonhole.php holds the same number
const FORM_MARK = 'data-offprint-pigeonhole';   // and these two names
const HIDDEN_FIELD = 'offprint_hp';
const FORMS_MARK = 'data-offprint-form';   // plugin/offprint/src/Forms.php holds these three names
const CONFIRMATION_MARK = 'data-offprint-form-confirmation';
const UNSUPPORTED_MARK = 'data-offprint-form-unsupported';
const SENDS = array( 'formaction', 'formmethod', 'formtarget', 'formenctype' );   // what a button may say of how its form is sent
const DESCRIPTION_DEPTH = 5;   // as deep as contract 1 goes: a description, its fields, a field, its inputs, a name
const SCRIPTS = array( 'pigeonhole.js', 'pigeonhole-loader.js' );
const SCRIPTS_AT = 'wp-content/mu-plugins/offprint';
const MAX_MARKUP_BYTES = 32 * 1024 * 1024;
const REMAKE = 'WordPress takes these when its container is made: run offprint compose up -d, then publish again.';
const IN_FEED = 'this Offprint prints none in a feed: no feed reader runs the script, so it would look usable and send nothing.';
// Rule 11's five lines.
const IN_XML = "is a file a browser reads as XML, and carries a pigeonhole's mark or block there; this Offprint prints none in such a file.";
const XML_UNREAD = "is a file a browser reads as XML, and this check's XML parser could not read it at all (its encoding's name may be one the parser doesn't know): a browser may read it, so it was not checked. Save it as well-formed XML in UTF-8.";
const XML_ENCODING = 'is a file a browser reads as XML, in an encoding other than UTF-8: a browser and this check may not decode it alike, so it was not checked. Save it in UTF-8.';
const XML_SUBSET = 'is a file a browser reads as XML, with a DOCTYPE that declares things of its own (an internal subset): a browser expands what it declares, and this check does not, so the file was not read. Save it without those declarations (an SVG exported as plain SVG has none).';
const XML_STOPPED = "is a file a browser reads as XML, and this check's XML parser stopped before the file's end (it nests deeper than the parser goes, or is broken past mending): a browser may read on, so what follows was not read. Make it well-formed, and no more than 250 elements deep.";
// what a template's source may not hold (rule 9), in any letter case: a form's tag, a button's address, a mark, and a
// srcdoc (its value is markup, and a character reference there spells a form's tag no byte of the template shows);
// and so what a frame's srcdoc may not hold either, as the parser decoded it (one inside it would be read no more)
const TEMPLATE_HOLDS = array( '<form', '</form', 'formaction', 'data-offprint', 'offprint-pigeonhole', 'srcdoc' );
// Rule 9's lines (and rule 10's for a page the parser fails on), by what lib/html.php says of the page.
const SAYS = array(
	'dropped'   => 'has a form opened while another is still open (one inside another, or after one with no </form>): a browser ignores the second, and gives what is typed in it to the first, which could post it readable. Close each form before the next.',
	'ends'      => 'has a form whose element ends before its </form> (it is opened inside an element that ends first, or in a table, or is never closed): a browser gives every field and button that follows to that form, which could post what a visitor typed, readable. Close each form in the element it was opened in.',
	'select'    => 'has a </form> inside a select: one browser ends the form there and another reads on, so the two give what follows to different forms. Close the form outside the select.',
	'foreign'   => 'has a </form> inside svg or math, where a browser may leave the form open (the </form> can end an svg element of that name instead) and give what follows to it. Close the form outside the svg or math.',
	'unread'    => "has markup this check can't follow as a browser does: a form, template or noscript tag stands where the check could not confirm how a browser reads it (after a tag's unquoted value, say, or in a comment written <? or <!). Write it plainly.",
	'noframes'  => "has a noframes element beside a noscript one, and this check can't read such a page as a browser that runs scripts does. Remove the noframes: no browser has shown frames in years.",
	'unsettled' => 'has noscript elements this check could not settle the reading of (each changes how the next is read, more than 20 times over); a page with a form made to send to the pigeonhole may have none.',
	'holds'     => 'has a select holding more than options (option, optgroup and hr belong in one): browsers read anything else there two ways, one keeping it in the select and one not, so a field or a button could be a form\'s to one and not to the other.',
	'template'  => "has a template that holds a form, a frame's srcdoc or a pigeonhole mark: a browser may show what a template holds, and this check doesn't read into one.",
	'srcdoc'    => "has a frame whose srcdoc holds a form, a srcdoc or a pigeonhole mark: a browser shows a srcdoc as a page of this site's own (a form there posts to this site's paths), and this check doesn't read into one.",
	'tnoscript' => "has a template that holds a noscript tag: a browser that runs scripts reads a noscript's content as text, so it may end such a template at another place than this check does, and this check doesn't read into one. Take the noscript out of the template.",
	'thrown'    => 'could not be read as a browser reads it (the parser failed on it), so nothing in it was checked.',
);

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
// and its keys are counted by the tool's own reader of a submission's (lib/pigeonhole.php, beside this script). A page
// is read by lib/html.php, beside it too.
$rules = "$tool/src/Form_Description.php";
if ( ! is_file( $rules ) || is_link( $rules ) ) {
	fwrite( STDERR, "this Offprint has no plugin/offprint/src/Form_Description.php, which a form's description is held to\n" );
	exit( 1 );
}
require_once $rules;
require_once __DIR__ . '/../lib/pigeonhole.php';
require_once __DIR__ . '/../lib/html.php';
// A PHP whose parser doesn't read pages as today's browsers do would check another page than the one a visitor gets:
// it is told to update (exit 2), before any file is read.
offprint_html_require_parser();

// What is wrong with a block element, or '' when it is exactly what site.json and the tool say.
function block_problem( Dom\Element $el, array $want ) {
	if ( ! offprint_html_is( $el, 'script' ) || 'application/json' !== strtolower( trim( offprint_html_attr( $el, 'type' ) ) ) ) {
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

// What a page's first <base href> ($el) makes of a relative address, for site_path: array( its host or null, its
// folder ).
function base_of( Dom\Element $el, $dir, $host ) {
	$href  = str_replace( '\\', '/', (string) preg_replace( '/[\x00-\x20\x7f]+/', '', offprint_html_attr( $el, 'href' ) ) );
	$bhost = null;
	if ( preg_match( '#\A(?:[a-z][a-z0-9+.-]*:)?//+([^/?\#]*)#i', $href, $m ) ) {
		$bhost = rtrim( (string) preg_replace( '/:[0-9]*\z/', '', strtolower( (string) preg_replace( '/\A.*@/', '', $m[1] ) ) ), '.' );
	}
	$bpath = site_path( $href, $dir, null, null === $bhost ? $host : $bhost );
	$bpath = null === $bpath ? '/' : $bpath;
	return array( $bhost, '/' === substr( (string) preg_replace( '/[?\#].*\z/s', '', $href ), -1 ) ? rtrim( $bpath, '/' ) . '/' : rtrim( dirname( $bpath ), '/' ) . '/' );
}

// The folder a page's relative addresses are written in, from its path in the export: '/' or '/a/b/'.
function dir_of( $rel ) {
	$d = dirname( $rel );
	return '.' === $d ? '/' : '/' . $d . '/';
}

// Rule 3's line, for whatever sends to the path and is not the comment form.
function sends_line( $rel, $path ) {
	return "$rel: has a form or a button that sends to $path, the pigeonhole's path, and is not the comment form this Offprint prints; it would post what a visitor typed, readable.";
}

// Rule 8's line: WHAT (a form's name, if it has one, said after it) on a site with no pigeonhole.
function no_pigeonhole( $rel, $what, $name = null ) {
	return "$rel: $what" . ( null === $name ? '' : named( $name ) ) . ', but site.json has no "pigeonhole" block. ' . REMAKE;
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
function classes( Dom\Element $el ) {
	return preg_split( '/[\t\n\f\r ]+/', offprint_html_attr( $el, 'class' ), -1, PREG_SPLIT_NO_EMPTY );
}

// Whether a control says anything of how its form is sent (rule 3): to where, how, into which window, in what encoding.
// A button's own word wins over its form's, so a form unable to post is sent all the same.
function sends_another_way( Dom\Element $el ) {
	foreach ( SENDS as $a ) {
		if ( $el->hasAttribute( $a ) ) { return true; }
	}
	return false;
}

// Whether an element is an HTML form marked either way (the comment form's mark, or rule 5's).
function is_marked_form( Dom\Element $el ) {
	return offprint_html_is( $el, 'form' ) && ( $el->hasAttribute( FORMS_MARK ) || $el->hasAttribute( FORM_MARK ) );
}

// Rule 3, of the controls a browser gives to a form: which forms a button in them sends another way, which hold a
// control that belongs to another form, and which a button elsewhere names (form="ID") and sends another way. A
// control's form is the one a browser gives it (offprint_html_owner: the form its form attribute names, else the one
// it stands in), asked only of the controls these rules are about: those with a form attribute, or that say how to send
// a form. A control in a form that names a form by its id is that form's, wherever it stands, and is sent by it,
// readable: it must name this form's own id, and be given to a marked form (this one, the first element with that id).
// ($els: the tree's elements, which keep every form's object, so its id, for as long as these are read; $first: the
// first element with each id.) array( 'in' | 'elsewhere' | 'named' => the forms so, by object id => true ).
function controls( array $els, array $first ) {
	$c = array( 'in' => array(), 'elsewhere' => array(), 'named' => array() );
	foreach ( $els as $el ) {
		$names = $el->hasAttribute( 'form' );
		$sends = sends_another_way( $el );
		if ( ! $names && ! $sends ) { continue; }
		$owner = offprint_html_owner( $el, $first );
		if ( ! $names ) {
			if ( null !== $owner ) { $c['in'][ spl_object_id( $owner ) ] = true; }   // a button in the form it stands in
			continue;
		}
		$v      = offprint_html_attr( $el, 'form' );
		$inside = false;
		for ( $a = $el->parentNode; null !== $a; $a = $a->parentNode ) {
			if ( ! offprint_html_is( $a, 'form' ) ) { continue; }
			if ( $a === $owner ) { $inside = true; }
			if ( $v !== offprint_html_attr( $a, 'id' ) || null === $owner || ! is_marked_form( $owner ) ) { $c['elsewhere'][ spl_object_id( $a ) ] = true; }
		}
		if ( $sends && null !== $owner ) { $c[ $inside ? 'in' : 'named' ][ spl_object_id( $owner ) ] = true; }
	}
	return $c;
}

// What is wrong with how a marked form is sent (rule 3), or '': a button in it, a control of another form in it, or a
// button elsewhere that names it. ($c: controls()'s.)
function sent_another_way( Dom\Element $form, array $c ) {
	$id = spl_object_id( $form );
	if ( isset( $c['in'][ $id ] ) ) { return 'a button in it sends it another way'; }
	if ( isset( $c['elsewhere'][ $id ] ) ) { return 'a control in it belongs to another form (its form attribute names another)'; }
	if ( isset( $c['named'][ $id ] ) ) { return 'a button elsewhere on the page names it by its id, and sends it another way'; }
	return '';
}

// A description element (rule 6): the description, checked, or what is wrong with it. $name is the form its mark names.
function description( Dom\Element $el, $name ) {
	if ( ! offprint_html_is( $el, 'script' ) || 'application/json' !== strtolower( trim( offprint_html_attr( $el, 'type' ) ) ) ) {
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

// Rules 1 to 3 and 5 to 8 of one tree (one reading of a page, or of a post in a feed: $feed), its lines added to $found.
// What is in a template is in no tree here (offprint_html_nodes skips it): rule 9 refuses a template that holds a form
// or a mark. array( 'marked' => whether it has a marked form, or a form that holds the hidden field; 'good' => whether
// it has the right block ).
function read_tree( Dom\HTMLDocument $doc, $rel, $feed, $want, $host, $root, $export, array &$found ) {
	$dir   = dir_of( $rel );
	$base  = null;
	$els   = array();   // every element, in document order
	$first = array();   // the first element with each id (a control naming an id belongs to it)
	foreach ( offprint_html_nodes( $doc ) as $n ) {
		if ( ! $n instanceof Dom\Element ) { continue; }
		$els[] = $n;
		$i     = offprint_html_attr( $n, 'id' );
		if ( '' !== $i && ! isset( $first[ $i ] ) ) { $first[ $i ] = $n; }
		// the first <base href> decides how a relative address resolves
		if ( null === $base && offprint_html_is( $n, 'base' ) && $n->hasAttribute( 'href' ) ) { $base = base_of( $n, $dir, $host ); }
	}

	$blocks = array(); $forms = array(); $senders = array();
	$marked = array();          // the forms of rule 5, each as the page has it
	$is_marked = array();       // ... by object id
	$has_field = array();       // of those, the ones that hold the hidden field, by object id
	$comment_marked = array();  // ... and the ones that carry the comment form's mark, on them or in them
	$descriptions = array();    // whatever could be a form's description (rule 6)
	$words = array();           // how many elements hold the words each form shows once sent (rule 7), by name
	$not_shown = array();       // the marks of forms not shown, by name
	foreach ( $els as $el ) {
		if ( BLOCK_ID === offprint_html_attr( $el, 'id' ) ) { $blocks[] = $el; }
		$field = HIDDEN_FIELD === offprint_html_attr( $el, 'name' );
		if ( $el->hasAttribute( FORM_MARK ) || $field ) {
			// the tool's own comment form: the element marked, or the HTML form nearest around it that holds its hidden
			// field. A form of rule 5 holds the field too, and is never the comment form: what it holds is kept for its
			// own rules, which refuse it the comment form's mark (the loader would read it as both).
			$form = $el;
			while ( null !== $form && ! offprint_html_is( $form, 'form' ) ) { $form = $form->parentNode instanceof Dom\Element ? $form->parentNode : null; }
			if ( null !== $form && $form->hasAttribute( FORMS_MARK ) ) {
				if ( $field ) { $has_field[ spl_object_id( $form ) ] = true; }
				if ( $el->hasAttribute( FORM_MARK ) ) { $comment_marked[ spl_object_id( $form ) ] = true; }
			} else {
				$forms[ spl_object_id( $form ?? $el ) ] = $form ?? $el;
			}
		}
		// A form of rule 5 is an HTML form element with its mark; a description, what else has the mark, or the class
		// the script finds a description by (in any letter case, as a browser matches it in a page with no doctype).
		if ( offprint_html_is( $el, 'form' ) && $el->hasAttribute( FORMS_MARK ) ) {
			$marked[] = $el;
			$is_marked[ spl_object_id( $el ) ] = true;
		} elseif ( $el->hasAttribute( FORMS_MARK ) || in_array( Offprint\Form_Description::BLOCK_CLASS, array_map( 'strtolower', classes( $el ) ), true ) ) {
			$descriptions[] = $el;
		}
		if ( $el->hasAttribute( CONFIRMATION_MARK ) ) { $w = offprint_html_attr( $el, CONFIRMATION_MARK ); $words[ $w ] = ( $words[ $w ] ?? 0 ) + 1; }
		if ( $el->hasAttribute( UNSUPPORTED_MARK ) ) { $not_shown[] = offprint_html_attr( $el, UNSUPPORTED_MARK ); }
		if ( null !== $want ) {
			// anything that could send to the path: an HTML form by its address, a button by the address it gives its form
			if ( offprint_html_is( $el, 'form' ) && $el->hasAttribute( 'action' ) && site_path( offprint_html_attr( $el, 'action' ), $dir, $base, $host ) === $want['path'] ) { $senders[ spl_object_id( $el ) ] = $el; }
			if ( $el->hasAttribute( 'formaction' ) && site_path( offprint_html_attr( $el, 'formaction' ), $dir, $base, $host ) === $want['path'] ) { $senders[ spl_object_id( $el ) ] = $el; }
		}
	}
	// (rule 3) the controls a browser gives each form; asked only where a marked form could be sent by one
	$c = ( $forms || $marked ) && null !== $want ? controls( $els, $first ) : array( 'in' => array(), 'elsewhere' => array(), 'named' => array() );

	$good = false;
	if ( $blocks ) {
		if ( null === $want ) {
			$found[ no_pigeonhole( $rel, "carries a comment form's settings (the " . BLOCK_ID . ' block)' ) ] = true;
		} elseif ( count( $blocks ) > 1 ) {
			$found[ "$rel: carries a comment form's settings (the " . BLOCK_ID . ' block) more than once; a page has one.' ] = true;
		} else {
			$why = block_problem( $blocks[0], $want );
			if ( '' === $why ) { $good = true; }
			else { $found[ "$rel: its comment form's settings (the " . BLOCK_ID . " block) are not right: $why. " . REMAKE ] = true; }
		}
	}

	// The tool's own form: only on a page with the right block, once, and unable to post by itself.
	$own = null;
	if ( $forms ) {
		if ( null === $want ) {
			$found[ no_pigeonhole( $rel, "has a pigeonhole's comment form" ) ] = true;
		} elseif ( ! $blocks ) {
			$found[ "$rel: has a pigeonhole's comment form, but not the block that says whose keys a comment is encrypted to; a comment sent from it would go nowhere." ] = true;
		} elseif ( count( $forms ) > 1 ) {
			$found[ "$rel: has a pigeonhole's comment form more than once; a page has one." ] = true;
		} else {
			$own = reset( $forms );
			$bad = '';
			if ( ! offprint_html_is( $own, 'form' ) ) { $bad = 'its mark or its hidden field is not in a form'; }
			elseif ( ! $own->hasAttribute( FORM_MARK ) ) { $bad = 'it is not marked as one'; }
			// "dialog" exactly, in any letter case: a browser trims no keyword, and reads one it doesn't know (" dialog ")
			// as "get", which sends what was typed in the address
			elseif ( 'dialog' !== strtolower( offprint_html_attr( $own, 'method' ) ) ) { $bad = 'it could post what a visitor typed, readable, should the script not run (its method is not "dialog")'; }
			elseif ( offprint_html_attr( $own, 'action' ) !== $want['path'] ) { $bad = 'its address is not the pigeonhole\'s path'; }
			// (rule 3) a button in it, a control in it that is another form's, a button elsewhere that names it: WordPress
			// gives the comment form an id
			else { $bad = sent_another_way( $own, $c ); }
			if ( '' !== $bad ) { $found[ "$rel: its comment form is not as this Offprint prints it: $bad." ] = true; }
		}
	}

	// Forms made with a forms plugin (rule 5): each as Forms::form_tag hands its tag back, on a page with the right block.
	$copies = array();   // how many times the page has each form, by name
	foreach ( $marked as $f ) {
		$fname = offprint_html_attr( $f, FORMS_MARK );
		if ( null === $want ) {
			$found[ no_pigeonhole( $rel, 'has a form made to send to a pigeonhole', $fname ) ] = true;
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
		elseif ( 'dialog' !== strtolower( offprint_html_attr( $f, 'method' ) ) ) { $bad = 'it could post what a visitor typed, readable, should the script not run (its method is not "dialog")'; }
		elseif ( offprint_html_attr( $f, 'action' ) !== $want['path'] ) { $bad = 'its address is not the pigeonhole\'s path'; }
		elseif ( ! isset( $has_field[ $id ] ) ) { $bad = 'it lacks the field no person sees (' . HIDDEN_FIELD . ')'; }
		else { $bad = sent_another_way( $f, $c ); }
		if ( '' !== $bad ) {
			$found[ "$rel: " . ( is_form_name( $fname ) ? "its form $fname" : 'a form marked ' . FORMS_MARK ) . " is not as this Offprint prints it: $bad." ] = true;
		}
	}
	// Each one's description (rule 6): once a page, whatever the form's copies, and one the tool's own rules pass.
	$described = array(); $twice = array();
	foreach ( $descriptions as $el ) {
		$dname = offprint_html_attr( $el, FORMS_MARK );
		if ( null === $want ) {
			$found[ no_pigeonhole( $rel, "carries a form's description", $dname ) ] = true;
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
			$found[ no_pigeonhole( $rel, 'carries the words a form shows once sent', (string) $w ) ] = true;
		}
		foreach ( $not_shown as $u ) {
			$found[ no_pigeonhole( $rel, 'carries the mark of a form not shown', $u ) ] = true;
		}
	} elseif ( $feed ) {   // (rule 5: nor does a feed)
		foreach ( array_keys( $words ) as $w ) {
			$found[ "$rel: is a feed, and carries the words a form shows once sent" . named( (string) $w ) . '; ' . IN_FEED ] = true;
		}
	}

	// And nothing else sends to the path.
	foreach ( $senders as $id => $el ) {
		if ( null !== $own && spl_object_id( $own ) === $id ) { continue; }
		if ( isset( $is_marked[ $id ] ) ) { continue; }   // a form of rule 5: its own rules say what is wrong with it
		$found[ sends_line( $rel, $want['path'] ) ] = true;
		break;
	}
	return array( 'marked' => $marked || $forms, 'good' => $good );
}

// Whether a tree has an HTML form inside a select (rule 9, on every page). Today's parser keeps a form there and sets
// the form pointer, so the next form's tag is dropped; the older select parser ignores a form tag in a select and
// builds the next form. So a page with one is two pages to two browsers, and the second form, posting what a visitor types where
// it says, is in only one of them: refused. (A node in a select is looked at once more for each select around it; a
// page built with selects nested deep is stopped by offprint_html_deadline().)
function form_in_select( Dom\HTMLDocument $doc ) {
	foreach ( offprint_html_nodes( $doc ) as $node ) {
		if ( ! offprint_html_is( $node, 'select' ) ) { continue; }
		foreach ( offprint_html_nodes( $node ) as $in ) {
			if ( offprint_html_is( $in, 'form' ) ) { return true; }
		}
	}
	return false;
}

// Whether an element carries a srcdoc that holds what a template's source may not (rule 9: a form's tag, formaction, a
// mark, another srcdoc), in any letter case, in its value as the parser decoded it: a browser parses that value as the
// frame's page, so a form's tag there is written in it as these words, whatever references spelled it in the bytes.
// Any element's, read widely (a browser honours it on an HTML iframe only), and any attribute of that local name in
// any letter case (a file read as XML keeps an attribute's case). A reading whose noscripts were renamed (lib/html.php)
// changed no word looked for here.
function srcdoc_holds( Dom\Element $el ) {
	foreach ( $el->attributes as $a ) {
		if ( 'srcdoc' !== strtolower( $a->localName ) ) { continue; }
		foreach ( TEMPLATE_HOLDS as $needle ) {
			if ( false !== stripos( $a->value, $needle ) ) { return true; }
		}
	}
	return false;
}

// Whether a browser reads a file with its XML parser (rule 11): an .xhtml, .svg or .xml file, or one with no extension
// whose first bytes, after a UTF-8 mark and white space, are <?xml (a browser sniffs such a file as XML).
function reads_as_xml( $bytes, $ext ) {
	if ( in_array( $ext, array( 'xhtml', 'svg', 'xml' ), true ) ) { return true; }
	return '' === $ext && 1 === preg_match( '/\A(?:\xEF\xBB\xBF)?[ \t\n\f\r]*<\?xml/i', $bytes );
}

// The marks an XML element carries (rule 11, and a feed's on a site with no pigeonhole): array( attribute name => its
// value ), for each of the four marks it has, and 'id' when its id is the block's. An attribute's name is its local
// name in lower case, so no prefix and no letter case hides a mark (of two that read alike so, the first's value).
function xml_marks( Dom\Element $el ) {
	$out = array();
	foreach ( $el->attributes as $a ) {
		$n = strtolower( $a->localName );
		if ( in_array( $n, array( FORM_MARK, FORMS_MARK, CONFIRMATION_MARK, UNSUPPORTED_MARK ), true ) ) { $out[ $n ] ??= $a->value; }
		if ( 'id' === $n && BLOCK_ID === $a->value ) { $out['id'] = BLOCK_ID; }
	}
	return $out;
}

// Rule 11, of the tree a browser's XML parser builds of a file ($doc, offprint_html_xml's): no element carries a mark or
// the block's id, and no XHTML form or button sends to the path (rule 3). Its lines added to $found.
function read_xml( Dom\XMLDocument $doc, $rel, $want, $host, array &$found ) {
	$dir  = dir_of( $rel );
	$base = null;
	$els  = array();
	foreach ( offprint_html_nodes( $doc ) as $n ) {
		if ( ! $n instanceof Dom\Element ) { continue; }
		$els[] = $n;
		// the first XHTML <base href> decides how a relative address resolves, as on a page (its name is matched exactly:
		// one a browser's XML parser doesn't take for a base must not move an address away from the path)
		if ( null === $base && offprint_html_is( $n, 'base' ) && $n->hasAttribute( 'href' ) ) { $base = base_of( $n, $dir, $host ); }
	}
	foreach ( $els as $el ) {
		// A mark or the block: the contract and the comment form print none into such a file, and what a browser shows
		// there the rules for a page don't read (an xmp's content, a prefixed name: text to the HTML parser).
		if ( xml_marks( $el ) ) { $found[ "$rel: " . IN_XML ] = true; }
		// A srcdoc (rule 9): a browser shows an XHTML iframe's as a page, parsed as HTML, which this check doesn't read.
		if ( srcdoc_holds( $el ) ) { $found[ "$rel: " . SAYS['srcdoc'] ] = true; }
		// Rule 3: an XHTML form whose address, or an XHTML element whose formaction, leads to the path would post what a
		// visitor typed, readable (a browser's XML parser builds a working form of it). Read widely: any attribute of
		// that local name, in any letter case.
		if ( OFFPRINT_HTML_NS !== $el->namespaceURI ) { continue; }
		foreach ( $el->attributes as $a ) {
			$n = strtolower( $a->localName );
			if ( ( 'formaction' === $n || ( 'action' === $n && offprint_html_is( $el, 'form' ) ) ) && site_path( $a->value, $dir, $base, $host ) === $want['path'] ) {
				$found[ sends_line( $rel, $want['path'] ) ] = true;
			}
		}
	}
}

// A feed's marks, on a site with no pigeonhole (rule 8): every element of its XML tree, wherever it stands (in an item
// itself, say, outside any post's content), with rule 8's line for each mark it carries, as for a page.
function feed_marks( Dom\XMLDocument $doc, $rel, array &$found ) {
	foreach ( offprint_html_nodes( $doc ) as $el ) {
		if ( ! $el instanceof Dom\Element ) { continue; }
		foreach ( xml_marks( $el ) as $n => $v ) {
			if ( 'id' === $n ) { $what = "carries a comment form's settings (the " . BLOCK_ID . ' block)'; $v = null; }
			elseif ( FORM_MARK === $n ) { $what = "has a pigeonhole's comment form"; $v = null; }
			elseif ( FORMS_MARK === $n ) { $what = 'form' === strtolower( $el->localName ) ? 'has a form made to send to a pigeonhole' : "carries a form's description"; }
			elseif ( CONFIRMATION_MARK === $n ) { $what = 'carries the words a form shows once sent'; }
			else { $what = 'carries the mark of a form not shown'; }
			$found[ no_pigeonhole( $rel, $what, $v ) ] = true;
		}
	}
}

$found = array();
$with_block = array();
$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
foreach ( $it as $file ) {
	$ext = strtolower( $file->getExtension() );
	if ( $file->isLink() || ! $file->isFile() || ! is_page( $file->getPathname(), $ext ) ) { continue; }
	$rel = substr( $file->getPathname(), strlen( $root ) + 1 );
	if ( $file->getSize() > MAX_MARKUP_BYTES ) { continue; }   // (bin/check-site-addresses.php refuses it)
	$bytes = file_get_contents( $file->getPathname() );
	if ( false === $bytes ) { $found[ "$rel: could not be read" ] = true; continue; }
	$html = $bytes;
	// An .xml file in UTF-16 or UTF-32 (a feed may be: the address check reads it in its own encoding; or an XHTML page,
	// which a browser renders) is converted to UTF-8 and read so: its encoding told by its byte order mark or, with none,
	// by the zero bytes beside its first <, as the XML specification tells one (an encoding its XML declaration names
	// otherwise is not looked at). Every character of it holds NUL bytes as written, which rule 10 would refuse.
	if ( 'xml' === $ext && 1 === preg_match( '/\A(\x00\x00\xFE\xFF|\xFF\xFE\x00\x00|\xFE\xFF|\xFF\xFE|\x00\x00\x00<|<\x00\x00\x00|\x00<|<\x00)/', $html, $bom ) ) {
		$encodings = array( "\x00\x00\xFE\xFF" => 'UTF-32BE', "\xFF\xFE\x00\x00" => 'UTF-32LE', "\xFE\xFF" => 'UTF-16BE', "\xFF\xFE" => 'UTF-16LE',
			"\x00\x00\x00<" => 'UTF-32BE', "<\x00\x00\x00" => 'UTF-32LE', "\x00<" => 'UTF-16BE', "<\x00" => 'UTF-16LE' );
		$mark = in_array( $bom[1], array( "\x00\x00\xFE\xFF", "\xFF\xFE\x00\x00", "\xFE\xFF", "\xFF\xFE" ), true );   // (else its first character)
		$html = (string) mb_convert_encoding( $mark ? substr( $html, strlen( $bom[1] ) ) : $html, 'UTF-8', $encodings[ $bom[1] ] );
	}
	// A NUL byte, on any site (rule 10): no page needs one, and a browser drops it between tags and reads it as U+FFFD in
	// an attribute's value or a script's text, so one page would be two to the rules here. No page that has one is read.
	if ( false !== strpos( $html, "\0" ) ) {
		$found[ "$rel: holds a NUL byte, which no page needs: a browser drops it in one place and reads it as U+FFFD in another, and this check reads no page that has one." ] = true;
		continue;
	}
	// An ESC byte, on any site (rule 10): no page needs one, and in a page that names ISO-2022-JP as its encoding (a meta
	// a browser honours where the host names no charset) ESC $ and ESC ( are escapes that change how the bytes after
	// them are read: one between two letters of a word decodes to nothing, so the word shows in no byte. This check reads
	// every page as UTF-8, so no page that has one is read.
	if ( false !== strpos( $html, "\x1b" ) ) {
		$found[ "$rel: holds an ESC byte, which no page needs: in a page that names ISO-2022-JP as its encoding a browser reads one as an escape that changes how the bytes after it are read, and this check reads every page as UTF-8, so it reads no page that has one. Remove it (a terminal's colour codes pasted into a post are the likeliest)." ] = true;
		continue;
	}
	// Each file is given a time to be read in: the parser's time grows with the square of how deep a page nests, and a
	// page built to keep it busy would hold the check for hours. One that takes longer stops the check (bin/check-site
	// says it could not run).
	offprint_html_deadline( strlen( $html ) );
	$feed = is_feed( $html, $ext );

	// Rule 11, on a site with a pigeonhole: a file a browser reads as XML is read so too, from its bytes as they are on
	// disk (the XML parser reads their encoding itself; it is never handed the UTF-8 above), and then as a page or a feed
	// as well, below. It is read before anything looks at the file's bytes: in another encoding than UTF-8 the words the
	// cheap look below asks for need not show in them (ISO-2022-JP's escapes, between any two letters, decode to nothing).
	$xml = null;
	// (Bytes that are empty or only white space hold nothing to read as XML: a browser shows an error for such a file.)
	if ( null !== $want && reads_as_xml( $bytes, $ext ) && '' !== trim( $bytes, " \t\n\r" ) ) {
		$xml = offprint_html_xml( $bytes );
		// A DOCTYPE with declarations of its own is refused unread. An honest drawing program writes one (an entity for
		// each namespace it uses), but a browser expands what it declares and this check does not: an entity could hold
		// a form only the browser sees. So it is refused all the same, with what to do; on a site with no pigeonhole it
		// is not read as XML at all (there is nothing for it to send to).
		if ( 'subset' === $xml ) { $found[ "$rel: " . XML_SUBSET ] = true; }
		// A file whose parse stopped before its end (it nests deeper than libxml goes, 256 here, or an error libxml
		// can't mend) is refused: the tree holds only what came before, and a browser's XML parser may read on, to a
		// form that sends to the path or a mark this reading would never see.
		elseif ( 'stopped' === $xml ) { $found[ "$rel: " . XML_STOPPED ] = true; }
		// A file the XML parser can't read at all (an encoding's name it doesn't know, which a browser may know, or
		// fall back to UTF-8 for) is refused: a browser may render it, to a form this check never saw.
		elseif ( 'unread' === $xml ) { $found[ "$rel: " . XML_UNREAD ] = true; }
		// A file whose encoding, as its XML declaration names it (UTF-8 when it names none), is not UTF-8 is refused, its
		// tree unread: a browser decodes it by the Encoding Standard, and libxml by its own tables, which need not agree.
		// The name is all three of the document's (xmlEncoding, inputEncoding and charset give the same one), and a file
		// whose byte order mark is UTF-16's and whose declaration names no encoding is called UTF-8 there: libxml and a
		// browser both decode that one by its mark.
		elseif ( 'utf-8' !== strtolower( $xml->xmlEncoding ?? 'UTF-8' ) ) { $found[ "$rel: " . XML_ENCODING ] = true; }
		else { read_xml( $xml, $rel, $want, $host, $found ); }
		if ( ! $feed ) { $xml = null; }   // (a feed reads the same tree below; a page frees it for its own)
	}

	// Nothing more to look at in a page with no tag that could be a block, a form or a button, and no entity that could
	// spell one. These bytes are read as UTF-8's: a page is read as UTF-8 (lib/html.php), an .xml file in UTF-16 or UTF-32
	// has been made UTF-8 above, and on a site with a pigeonhole a file a browser reads as XML in another encoding has
	// been refused above. (One that starts with a UTF-16 or UTF-32 byte order mark is refused by
	// bin/check-site-addresses.php; a page that names another encoding in a meta is not refused, and is read as UTF-8.)
	if ( false === stripos( $html, 'pigeonhole' ) && false === stripos( $html, 'form' ) && false === strpos( $html, '&' ) ) { continue; }

	if ( $feed ) {
		// A feed (rule 5): read as a feed reader reads it, by the XML parser (from its bytes as they are: it reads their
		// encoding itself); the HTML of each post in it (an RSS content:encoded or description, an Atom content or
		// summary: its elements, as XML writes them, and its text) is read as a page is, both ways, and held to rules 1
		// to 8 with a feed's lines. A feed the XML parser won't read (a DOCTYPE that declares its own, say), or whose
		// parse stops before its end (one nested too deep), is refused by bin/check-site-addresses.php.
		$xml ??= offprint_html_xml( $bytes );
		if ( is_string( $xml ) ) { continue; }
		// On a site with no pigeonhole, a mark anywhere in the feed's tree, not only in a post's content (a form written
		// as XML in an item, which a browser showing the feed renders as one): the contract does nothing there (rule 8).
		// (On a site with one, rule 11 has refused it above.)
		if ( null === $want ) { feed_marks( $xml, $rel, $found ); }
		foreach ( offprint_html_nodes( $xml ) as $el ) {
			if ( ! $el instanceof Dom\Element ) { continue; }
			$name = strtolower( $el->localName );
			$at   = strrpos( $name, ':' );   // (a prefix no namespace was declared for is left in the name)
			if ( false !== $at ) { $name = substr( $name, $at + 1 ); }
			if ( ! in_array( $name, array( 'encoded', 'description', 'content', 'summary' ), true ) ) { continue; }
			$post = '';
			foreach ( $el->childNodes as $child ) {
				if ( $child instanceof Dom\Element ) { $post .= $xml->saveXml( $child ); }
				elseif ( $child instanceof Dom\Text ) { $post .= $child->data; }   // its text, and its CDATA sections
			}
			if ( false === stripos( $post, 'pigeonhole' ) && false === stripos( $post, 'form' ) && false === strpos( $post, '&' ) ) { continue; }
			$r = offprint_html_readings( $post );
			if ( 'thrown' === $r['why'] ) { $found[ "$rel: " . SAYS['thrown'] ] = true; continue; }
			// A post with no reading by a browser that runs scripts is refused on a site with a pigeonhole (rule 9), as a
			// page is: rules 1 to 8 would be asked of the other reading alone.
			if ( null !== $want && '' !== $r['why'] ) { $found[ "$rel: " . SAYS[ $r['why'] ] ] = true; }
			foreach ( offprint_html_each( $r ) as $reading ) {
				$t = read_tree( $reading['doc'], $rel, true, $want, $host, $root, $export, $found );
				if ( $t['good'] ) { $with_block[ $rel ] = $rel; }
			}
		}
		continue;
	}

	// A page: each of rules 1 to 8 asked of the tree a browser that runs no script builds, and of the one a browser that
	// runs scripts builds; a line either gives is printed once. A page the parser fails on is refused, on any site.
	$r = offprint_html_readings( $html );
	if ( 'thrown' === $r['why'] ) { $found[ "$rel: " . SAYS['thrown'] ] = true; continue; }
	$readings = offprint_html_each( $r );
	$marked   = false;
	foreach ( $readings as $reading ) {
		$t      = read_tree( $reading['doc'], $rel, false, $want, $host, $root, $export, $found );
		$marked = $marked || $t['marked'];
		if ( $t['good'] ) { $with_block[ $rel ] = $rel; }
	}
	if ( null === $want ) { continue; }   // (rule 8 refuses every mark on a site with no pigeonhole)
	// On every page of a site with a pigeonhole, mark or no mark (rule 9): a page with no reading by a browser that runs
	// scripts is refused. Rules 1 to 8 were asked of the other reading alone, and a form that only a browser running
	// scripts sees (behind a noscript's </noscript>) would go unread.
	if ( '' !== $r['why'] ) { $found[ "$rel: " . SAYS[ $r['why'] ] ] = true; }
	// And a form in a select (rule 9), on every page too: the two select parsers give such a page different forms.
	foreach ( $readings as $reading ) {
		if ( form_in_select( $reading['doc'] ) ) { $found[ "$rel: " . SAYS['holds'] ] = true; break; }
	}
	// And a frame's srcdoc (rule 9), on every page too: a browser shows it as a page of this site's own, whose base is
	// this page's, so a form there whose address is the path posts to it; and this check doesn't read into one. Asked
	// of both readings: a frame only a browser that runs scripts builds (behind a noscript's </noscript>) is there in
	// the one alone. (A page whose bytes don't hold the name can carry none: an attribute's name is written as it is.)
	if ( false !== stripos( $html, 'srcdoc' ) ) {
		foreach ( $readings as $reading ) {
			foreach ( offprint_html_nodes( $reading['doc'] ) as $node ) {
				if ( $node instanceof Dom\Element && srcdoc_holds( $node ) ) { $found[ "$rel: " . SAYS['srcdoc'] ] = true; break 2; }
			}
		}
	}
	// Rule 9, where a page has a marked form in either reading, or names a mark at all (a browser may see a form a
	// reading here doesn't): what a tree can't show of a browser's forms, and what can't be read as a browser reads it.
	$rule9 = $marked || false !== stripos( $html, FORMS_MARK ) || false !== stripos( $html, FORM_MARK );
	// The template rule, on every page of a site with a pigeonhole whose bytes hold a template (or that rule 9 reads).
	if ( ! $rule9 && false === stripos( $html, '<template' ) ) { continue; }
	foreach ( $readings as $reading ) {
		$s = offprint_html_structure( $reading );
		// (a page whose templates can't be told is refused with or without a mark: what they hold could be a form)
		foreach ( $s['why'] as $why ) {
			if ( $rule9 || 'unread' === $why ) { $found[ "$rel: " . SAYS[ $why ] ] = true; }
		}
		foreach ( $s['templates'] as $span ) {
			// A template that holds a noscript tag: inside a template's content a browser that runs scripts reads a
			// noscript's content as text to its next </noscript, and the scripting reading here does not (lib/html.php
			// renames only the main tree's noscripts). So such a browser may end the template, and put what follows in
			// the page, where this check reads it as the template's. Refusing it is enough: the scripting reading is that
			// browser's up to the first noscript start tag it meets inside a template's content, and that tag's bytes
			// are inside a main-tree template's span (a nested template lies inside its parent's).
			if ( 1 === preg_match( '/<noscript' . OFFPRINT_HTML_DELIMITED . '/i', $span ) ) { $found[ "$rel: " . SAYS['tnoscript'] ] = true; }
			foreach ( TEMPLATE_HOLDS as $needle ) {
				if ( false !== stripos( $span, $needle ) ) { $found[ "$rel: " . SAYS['template'] ] = true; break; }
			}
		}
		unset( $s );
		if ( $rule9 && offprint_html_select_holds_more( $reading['doc'] ) ) { $found[ "$rel: " . SAYS['holds'] ] = true; }
	}
}

// The two scripts: the tool's own, where the export has them; and there, for a page that carries the block.
$with_block = array_values( $with_block );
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
