<?php
/**
 * A page read as a browser's parser reads it: the tree PHP 8.4's Dom\HTMLDocument builds (the HTML standard's own
 * tokenizer and tree builder), once as a browser that doesn't run scripts builds it and once as one that does. Required
 * by the three readers of an export (bin/check-site-pigeonhole.php, bin/check-site-addresses.php and
 * bin/check-live-page.php). No WordPress function is used, so this is unit-tested (tests/php/HtmlTest.php).
 *
 * What a finished tree doesn't show, it recovers by parsing the page again with markers (probes) and reading where the
 * parser put them:
 *   - which start tag made an element: an attribute probe, data-offprint-probe-NONCE-K, right after a start tag's name.
 *     Where those bytes are a real start tag the element carries it, wherever the tree builder put it; where they were
 *     text, a value or a comment, the probe is there as text instead; where the parser dropped the tag, nowhere.
 *   - where an end tag met the tree: a comment probe, <?offprint-probe-NONCE-K>, right before the end tag, and one at
 *     the very end. Outside markup it is a comment at the point the end tag then meets, and changes no state.
 * NONCE is new and random for every probed parse, so a page can't carry a probe of its own; K counts from 1 by offset.
 * A probed parse is only read once it has been shown to be the same page: its serialization, with this nonce's probes
 * removed, must be the unprobed page's byte for byte. A probe that changed the page (an attribute probe that took the
 * page's value, a comment probe whose > ended a value or a comment) fails that, and the page is not read at all.
 *
 * With probes it gives: the reading by a browser that runs scripts (the noscripts of the main tree it opens renamed
 * noframes, found to a fixed point; a noscript in a template's content is not seen there, so is not read so, and
 * bin/check-site-pigeonhole.php refuses a template that holds a noscript tag); each form's window (a form whose
 * element ends before its </form>, or a form tag the parser dropped, is where a browser gives a control to a form the
 * tree doesn't show it in); and what each template's source holds.
 * Without them: the select rule (what both select parsers keep), a control's form, and the XML reading.
 *
 * What this does not do:
 *   - Decide what is a tag. The probes go before every match of a name followed by what may end a tag's name; that
 *     only says where to ask. The parser decides, and the probed parse says what it decided. Nothing here tokenizes.
 *   - Read what a template holds as a tree: PHP builds no declarative shadow root, and keeps a template's content out
 *     of the tree it walks. Its source span is given, for a check to refuse what it must not hold.
 *   - Model a browser that follows no standard of the day, beyond the select rule.
 *   - Keep a page from taking long: the parser's time grows with the square of nesting depth. offprint_html_deadline()
 *     is each reader's limit for one file.
 */

declare(strict_types=1);

/** The HTML namespace. An svg or math element of the same name (a form, a select, a template) is not that element. */
const OFFPRINT_HTML_NS = 'http://www.w3.org/1999/xhtml';
/**
 * The most rounds the scripting reading is given to settle. Each round that doesn't settle has opened or closed at
 * least one more noscript; an honest page settles in its first. One that doesn't settle in these is refused.
 */
const OFFPRINT_HTML_ROUNDS = 20;
/** What follows a tag's name, in a pattern: a tab, LF, FF, CR, space, / or >. Only such a match can be a tag. */
const OFFPRINT_HTML_DELIMITED = '(?=[\t\n\f\r \/>])';
/** What both select parsers keep in a select (beside text and comments): the standard of 2025 keeps anything. */
const OFFPRINT_HTML_SELECT_KEEPS = array( 'option' => true, 'optgroup' => true, 'hr' => true, 'script' => true, 'template' => true );

/**
 * '' when this PHP can read pages as browsers do; else one line to print. $has: whether Dom\HTMLDocument exists (null:
 * ask PHP). $page: what the self-test parses; it requires a div inside a select.
 */
function offprint_html_parser_problem( ?bool $has = null, string $page = '<select><div></div></select>' ): string {
	if ( ! ( $has ?? class_exists( 'Dom\\HTMLDocument' ) ) ) {
		return 'this PHP has no Dom\\HTMLDocument: Offprint\'s checks need PHP 8.4 or newer, to read pages as browsers do';
	}
	// Since 2025 the standard, and the browsers that follow it, keep a div in a select; an older parser (an early 8.4
	// release's) moves it out, as old browsers do. Pages read by that parser would be read as no current browser
	// reads them, so such a PHP is told to update rather than used.
	try {
		foreach ( offprint_html_nodes( offprint_html_parse( $page ) ) as $node ) {
			if ( offprint_html_is( $node, 'div' ) ) {
				if ( offprint_html_is( $node->parentNode, 'select' ) ) {
					return '';
				}
				break;
			}
		}
	} catch ( Throwable ) {
		// A parser that can't read its own self-test is no better than an older one.
	}
	return 'this PHP reads HTML by an older standard than browsers follow (it moves a div out of a select): update PHP';
}

/** Prints that line to STDERR and exits 2 when there is one ($problem null: ask offprint_html_parser_problem()). */
function offprint_html_require_parser( ?string $problem = null ): void {
	$problem ??= offprint_html_parser_problem();
	if ( '' !== $problem ) {
		fwrite( STDERR, $problem . "\n" );
		exit( 2 );
	}
}

/**
 * Each reader's limit for one file: 10 seconds, and 2 more for each megabyte. The parser's time grows with the square
 * of nesting depth, so a page nested deep enough would take hours; PHP stops even the parser's own code at the limit
 * (the process ends, and the check is reported as unable to run). An honest page of a few megabytes takes a few
 * seconds. Never call it in PHPUnit's own process: it would stop PHPUnit.
 */
function offprint_html_deadline( int $bytes ): void {
	set_time_limit( 10 + 2 * (int) ceil( $bytes / 1048576 ) );
}

/**
 * The tree a browser builds of $html, read as UTF-8. The address check refuses a page that starts with a UTF-16 or
 * UTF-32 byte order mark; a page that names another encoding in a meta is not refused, and is read as UTF-8 all the
 * same.
 */
function offprint_html_parse( string $html ): Dom\HTMLDocument {
	return Dom\HTMLDocument::createFromString( $html, LIBXML_NOERROR, 'UTF-8' );
}

/** Whether $node is an HTML-namespace element of that localName (never nodeName: it is upper case for HTML). */
function offprint_html_is( ?Dom\Node $node, string $name ): bool {
	return $node instanceof Dom\Element && OFFPRINT_HTML_NS === $node->namespaceURI && $name === $node->localName;
}

/**
 * An attribute's value, '' when it is not there. Dom\ gives null for a missing one, and a null handed to a string
 * function is a deprecation that would print a line into a check's output (and fail the publish).
 */
function offprint_html_attr( Dom\Element $el, string $name ): string {
	return $el->getAttribute( $name ) ?? '';
}

/**
 * Every node under $root in document order, with no recursion (a page can nest deeply), and never a node inside an
 * HTML template. PHP 8.4 keeps a template's content out of childNodes; a later PHP might not, and what a template
 * holds is never read as the page's own, so its descendants are skipped here by name. An svg template is no template.
 */
function offprint_html_nodes( Dom\Node $root ): Generator {
	$node = $root->firstChild;
	while ( null !== $node ) {
		yield $node;
		if ( null !== $node->firstChild && ! offprint_html_is( $node, 'template' ) ) {
			$node = $node->firstChild;
			continue;
		}
		while ( null !== $node && $node !== $root && null === $node->nextSibling ) {
			$node = $node->parentNode;
		}
		$node = ( null === $node || $node === $root ) ? null : $node->nextSibling;
	}
}

/**
 * $source with probes: an attribute probe right after each start tag's name in $starts (in the source's own letter
 * case), a comment probe right before each end tag in $ends, and one at the very end when $eof. One pass, over every
 * delimited match of the names in any letter case. array( $probed, $kinds ): $kinds[K] = array( 'start'|'end'|'eof',
 * name, offset in $source ), K from 1 by offset.
 */
function offprint_html_probe( string $source, string $nonce, array $starts, array $ends, bool $eof ): array {
	$start = array_fill_keys( $starts, true );
	$end   = array_fill_keys( $ends, true );
	$names = array_map( static fn ( $name ): string => preg_quote( (string) $name, '/' ), array_keys( $start + $end ) );
	$kinds = array();
	$parts = array();
	$last  = 0;
	$k     = 0;
	if ( $names ) {
		$found = preg_match_all( '/<(\/?)(' . implode( '|', $names ) . ')' . OFFPRINT_HTML_DELIMITED . '/i', $source, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		// A pattern that failed would leave a tag unprobed; a probed parse is then refused rather than read as if it had none.
		if ( false === $found ) {
			throw new RuntimeException( 'the probes could not be placed: ' . preg_last_error_msg() );
		}
		foreach ( $m as $one ) {
			$at   = $one[0][1];
			$name = strtolower( $one[2][0] );
			if ( '/' === $one[1][0] ) {
				if ( ! isset( $end[ $name ] ) ) {
					continue;
				}
				$kinds[ ++$k ] = array( 'end', $name, $at );
				$parts[]       = substr( $source, $last, $at - $last ) . "<?offprint-probe-$nonce-$k>";
				$last          = $at;
			} else {
				if ( ! isset( $start[ $name ] ) ) {
					continue;
				}
				$kinds[ ++$k ] = array( 'start', $name, $at );
				$after         = $at + strlen( $one[0][0] );
				$parts[]       = substr( $source, $last, $after - $last ) . " data-offprint-probe-$nonce-$k";
				$last          = $after;
			}
		}
	}
	$parts[] = substr( $source, $last );
	if ( $eof ) {
		$kinds[ ++$k ] = array( 'eof', '', strlen( $source ) );
		$parts[]       = "<?offprint-probe-$nonce-$k>";
	}
	return array( implode( '', $parts ), $kinds );
}

/**
 * A probed parse's serialization with this nonce's probes removed, in every shape a probe takes there: an attribute
 * (with its empty value or none), a comment, escaped text, raw text (a value, a script, a comment's data). Nothing
 * else is touched: a probe that ended something else (<?offprint-probe-N-K--> is one that closed a comment) stays, and
 * the comparison fails.
 */
function offprint_html_strip( string $saved, string $nonce ): string {
	$n   = preg_quote( $nonce, '/' );
	$out = preg_replace( "/ data-offprint-probe-$n-\\d+(?:=\"\")?|<!--\\?offprint-probe-$n-\\d+-->|&lt;\\?offprint-probe-$n-\\d+&gt;|<\\?offprint-probe-$n-\\d+>/", '', $saved );
	if ( null === $out ) {
		throw new RuntimeException( 'the probes could not be removed: ' . preg_last_error_msg() );
	}
	return $out;
}

/**
 * A probed parse of $source, or null when it is not the same page as the unprobed one ($saved: its saveHtml()).
 * array( 'kinds' => as offprint_html_probe's, 'nonce' => string, 'doc' => Dom\HTMLDocument, 'made' => K => the
 * main-tree element that start tag made, 'comment' => K => the main-tree comment node, 'seen' => K => true for every
 * probe found anywhere in the serialization ). $parse: a parser to use in place of offprint_html_parse.
 */
function offprint_html_probed( string $source, string $saved, array $starts, array $ends, bool $eof, ?callable $parse = null ): ?array {
	$parse ??= 'offprint_html_parse';
	$nonce   = bin2hex( random_bytes( 8 ) );
	list( $probed, $kinds ) = offprint_html_probe( $source, $nonce, $starts, $ends, $eof );
	$doc          = $parse( $probed );
	$probed_saved = $doc->saveHtml();
	// Only the same page is read: a probe that changed what the parser built would answer for another page.
	if ( offprint_html_strip( $probed_saved, $nonce ) !== $saved ) {
		return null;
	}
	$seen = array();
	if ( preg_match_all( '/offprint-probe-' . $nonce . '-(\d+)/', $probed_saved, $m ) ) {
		foreach ( $m[1] as $k ) {
			$seen[ (int) $k ] = true;
		}
	}
	$asked    = array_fill_keys( $starts, true );
	$attr     = "data-offprint-probe-$nonce-";
	$comment  = "?offprint-probe-$nonce-";
	$made     = array();
	$comments = array();
	foreach ( offprint_html_nodes( $doc ) as $node ) {
		if ( $node instanceof Dom\Comment ) {
			$rest = substr( $node->data, strlen( $comment ) );
			if ( str_starts_with( $node->data, $comment ) && ctype_digit( $rest ) ) {
				$comments[ (int) $rest ] = $node;
			}
			continue;
		}
		if ( ! $node instanceof Dom\Element ) {
			continue;
		}
		// The tag that made an element put its probe first among its attributes; any other probe it carries was text in
		// its attributes (<form <form >), and made nothing.
		$maker = null;
		foreach ( $node->attributes as $a ) {
			$rest = substr( $a->name, strlen( $attr ) );
			if ( str_starts_with( $a->name, $attr ) && ctype_digit( $rest ) && ( null === $maker || (int) $rest < $maker ) ) {
				$maker = (int) $rest;
			}
		}
		if ( null !== $maker && isset( $kinds[ $maker ] ) && 'start' === $kinds[ $maker ][0] && $kinds[ $maker ][1] === $node->localName ) {
			$made[ $maker ] = $node;
		} elseif ( OFFPRINT_HTML_NS === $node->namespaceURI && isset( $asked[ $node->localName ] ) ) {
			// An HTML element of an asked name that no probed tag of its name made: what made it, the check can't say,
			// so nothing is read from this parse.
			return null;
		}
	}
	return array( 'kinds' => $kinds, 'nonce' => $nonce, 'doc' => $doc, 'made' => $made, 'comment' => $comments, 'seen' => $seen );
}

/**
 * The page read by a browser that doesn't run scripts and by one that does.
 * array( 'why' => '' | 'thrown' | 'noframes' | 'unread' | 'unsettled', 'same' => bool, 'plain' => R|null,
 * 'scripting' => R|null ); R = array( 'source' => string, 'doc' => Dom\HTMLDocument, 'saved' => string,
 * 'renamed' => bool ). 'renamed': a scripting reading whose source had its noscript tags renamed (so a string out of
 * its tree may hold </noframes for </noscript). 'thrown': no reading at all. The other three: a plain reading and no
 * scripting one. 'same': one reading serves both (R is then the same array).
 */
function offprint_html_readings( string $html, ?callable $parse = null ): array {
	$parse ??= 'offprint_html_parse';
	$none    = static fn ( string $why, ?array $plain ): array => array( 'why' => $why, 'same' => false, 'plain' => $plain, 'scripting' => null );
	// With its encoding given, the parser keeps a leading byte order mark as text, which puts the page in quirks mode.
	// A browser takes the mark for the encoding's, and reads the page in the mode its doctype asks for.
	if ( str_starts_with( $html, "\xEF\xBB\xBF" ) ) {
		$html = substr( $html, 3 );
	}
	try {
		$doc   = $parse( $html );
		$plain = array( 'source' => $html, 'doc' => $doc, 'saved' => $doc->saveHtml(), 'renamed' => false );
	} catch ( Throwable ) {
		return $none( 'thrown', null );
	}
	if ( false === stripos( $html, 'noscript' ) ) {
		return array( 'why' => '', 'same' => true, 'plain' => $plain, 'scripting' => $plain );
	}
	// The scripting reading renames noscript to noframes. A page that has noframes of its own could not be told from
	// the renamed ones, so it has no scripting reading (a frameset-era element; no honest page today needs it).
	if ( 1 === preg_match( '/<\/?noframes' . OFFPRINT_HTML_DELIMITED . '/i', $html ) ) {
		return $none( 'noframes', $plain );
	}
	try {
		$scripting = offprint_html_scripting( $html, $plain['saved'], $parse );
	} catch ( Throwable ) {
		return $none( 'unread', $plain );
	}
	if ( is_string( $scripting ) ) {
		return $none( $scripting, $plain );
	}
	if ( $scripting['source'] === $html ) {
		// Nothing was renamed (no noscript tag, only the word): the two browsers build one tree.
		return array( 'why' => '', 'same' => true, 'plain' => $plain, 'scripting' => $plain );
	}
	return array( 'why' => '', 'same' => false, 'plain' => $plain, 'scripting' => $scripting );
}

/**
 * The reading by a browser that runs scripts, or why there is none ('unread', 'unsettled'). Such a browser reads a
 * noscript's content as raw text to its next </noscript, as every browser reads a noframes's. So every delimited
 * </noscript becomes </noframes, and each <noscript a scripting browser opens becomes <noframes; the tokenizer then
 * ends each one's text where that browser does. Which ones it opens depends on which others it opened (one may be
 * text inside another), so it is found to a fixed point: first those the plain parse made; then, each round, the
 * renamed ones that made a noframes and the others that made a noscript, until a round's answer is its question.
 * The noscripts found are those of the main tree (offprint_html_probed walks no template's content, which PHP keeps out
 * of reach): one in a template is not renamed, so a browser that runs scripts may end that template elsewhere than this
 * reading does. It is not read here; bin/check-site-pigeonhole.php refuses a template whose source holds a noscript tag.
 */
function offprint_html_scripting( string $html, string $saved, callable $parse ): array|string {
	$p = offprint_html_probed( $html, $saved, array( 'noscript' ), array(), false, $parse );
	if ( null === $p ) {
		return 'unread';
	}
	$opened = array();   // offset of each <noscript a scripting browser opens => true
	foreach ( $p['made'] as $k => $el ) {
		if ( offprint_html_is( $el, 'noscript' ) ) {
			$opened[ $p['kinds'][ $k ][2] ] = true;
		}
	}
	unset( $p );
	for ( $round = 1; $round <= OFFPRINT_HTML_ROUNDS; $round++ ) {
		$source = offprint_html_renamed( $html, $opened );
		$doc    = $parse( $source );
		$saved  = $doc->saveHtml();
		$p      = offprint_html_probed( $source, $saved, array( 'noscript', 'noframes' ), array(), false, $parse );
		if ( null === $p ) {
			return 'unread';
		}
		$now = array();
		foreach ( $p['made'] as $k => $el ) {
			$at = $p['kinds'][ $k ][2];
			if ( offprint_html_is( $el, isset( $opened[ $at ] ) ? 'noframes' : 'noscript' ) ) {
				$now[ $at ] = true;
			}
		}
		unset( $p );
		if ( count( $now ) === count( $opened ) && array() === array_diff_key( $now, $opened ) ) {
			return array( 'source' => $source, 'doc' => $doc, 'saved' => $saved, 'renamed' => true );
		}
		$opened = $now;
	}
	// Each round answered otherwise than it asked: refused rather than read as one browser or the other.
	return 'unsettled';
}

/**
 * $html with every delimited </noscript made </noframes, and the <noscript at each offset in $opened made <noframes.
 * The same length, so every offset holds. One pass.
 */
function offprint_html_renamed( string $html, array $opened ): string {
	$out = preg_replace_callback(
		'/<(\/?)noscript' . OFFPRINT_HTML_DELIMITED . '/i',
		static function ( array $m ) use ( $opened ): string {
			if ( '/' === $m[1][0] ) {
				return '</noframes';
			}
			return isset( $opened[ $m[0][1] ] ) ? '<noframes' : $m[0][0];
		},
		$html,
		-1,
		$count,
		PREG_OFFSET_CAPTURE
	);
	if ( null === $out ) {
		throw new RuntimeException( 'the noscripts could not be renamed: ' . preg_last_error_msg() );
	}
	return $out;
}

/** The readings to run rules on: one when 'same', none that is null. */
function offprint_html_each( array $readings ): array {
	if ( null === $readings['plain'] ) {
		return array();
	}
	if ( $readings['same'] || null === $readings['scripting'] ) {
		return array( $readings['plain'] );
	}
	return array( $readings['plain'], $readings['scripting'] );
}

/**
 * What one reading's finished tree can't show. array( 'why' => list of 'unread' | 'dropped' | 'ends' | 'select' |
 * 'foreign' (each once), 'templates' => list of source spans, in source order ).
 *
 * A browser gives a control to the form its parser's form pointer names, set by a form's start tag and cleared by a
 * </form>, even after the form's element has ended (<div><form></div><input>), and drops a form start tag while the
 * pointer is set. The tree shows neither. So each form made by its tag must hold the next </form> (or the end) that is
 * in the tree, with no select between (the two select parsers treat a </form> there differently) and no svg or math
 * element (there a foreign form may take the </form> and leave the pointer set).
 */
function offprint_html_structure( array $reading, ?callable $parse = null ): array {
	$unread = array( 'why' => array( 'unread' ), 'templates' => array() );
	try {
		$p = offprint_html_probed( $reading['source'], $reading['saved'], array( 'form', 'template' ), array( 'form', 'template' ), true, $parse );
	} catch ( Throwable ) {
		return $unread;
	}
	if ( null === $p ) {
		return $unread;
	}
	$source = $reading['source'];
	$why    = array();
	$spans  = array();
	$forms  = array();   // K of each <form, in K order
	$ends   = array();   // K of each probe a window may end at (before a </form, and the end) that is in the tree, in K order
	$held   = '/<!--\?offprint-probe-' . $p['nonce'] . '-(\d+)-->/';
	// Whether the end-of-page probe is a comment in the main tree: then the page ends in the data state with no template
	// open (one open would have taken the comment into its content), so each template was closed by a </template whose
	// probe it holds. Otherwise a template may be left open at the end, holding no probe of its own end.
	$closed = isset( $p['comment'][ array_key_last( $p['kinds'] ) ] );
	foreach ( $p['kinds'] as $k => $kind ) {
		if ( 'start' === $kind[0] && 'form' === $kind[1] ) {
			$forms[] = $k;
		} elseif ( 'start' === $kind[0] ) {
			if ( offprint_html_is( $p['made'][ $k ] ?? null, 'template' ) ) {
				$spans[] = offprint_html_span( $source, $p, $k, $held, $closed );
			}
		} elseif ( isset( $p['comment'][ $k ] ) && ( 'eof' === $kind[0] || 'form' === $kind[1] ) ) {
			$ends[] = $k;
		}
	}
	$e    = 0;
	$last = count( $ends );
	foreach ( $forms as $k ) {
		if ( ! isset( $p['made'][ $k ] ) ) {
			// Found nowhere: the parser dropped this form's tag (the pointer was set), and what follows goes to another
			// form. A tag in an end tag's attributes is found nowhere too (they are thrown away): harmless, but it
			// can't be told from a dropped one, so it is refused as well.
			if ( ! isset( $p['seen'][ $k ] ) ) {
				$why['dropped'] = true;
			}
			continue;
		}
		$form = $p['made'][ $k ];
		if ( OFFPRINT_HTML_NS !== $form->namespaceURI ) {
			continue;   // a form in svg or math is no form, and sets no pointer
		}
		while ( $e < $last && $ends[ $e ] < $k ) {
			$e++;
		}
		if ( $e === $last ) {
			$why['ends'] = true;   // no </form> or end in the tree after it: never closed
			continue;
		}
		$end = $p['comment'][ $ends[ $e ] ];
		if ( ! $form->contains( $end ) ) {
			$why['ends'] = true;   // its element ended first: a browser gives what follows, up to the </form>, to it
			continue;
		}
		$select  = false;
		$foreign = false;
		for ( $n = $end->parentNode; $n !== $form; $n = $n->parentNode ) {
			if ( offprint_html_is( $n, 'select' ) ) {
				$select = true;
			} elseif ( $n instanceof Dom\Element && OFFPRINT_HTML_NS !== $n->namespaceURI ) {
				$foreign = true;
			}
		}
		if ( $select ) {
			$why['select'] = true;
		} elseif ( $foreign ) {
			$why['foreign'] = true;
		}
	}
	return array( 'why' => array_keys( $why ), 'templates' => $spans );
}

/**
 * What the source of the template made by probe $k holds: from just after the first > that follows its <template (at
 * or before its start tag's true end, so nothing it holds is left out; the contract's mark of a form not shown sits
 * on the start tag itself) to the probe of the greatest K its innerHTML holds as a comment (before a </template or
 * </form it holds, or the end), or to the end of the source when it holds none (so whatever is left open in it counts).
 * That greatest probe is the one before its own </template only when $closed (the end-of-page probe is a comment in the
 * main tree, so no template was open at the end). Otherwise every span runs to the end of the source: a template left
 * open at the end of a page that ends inside a comment or a tag's value holds no probe of its own end, and the
 * greatest it holds may be a nested template's, long before what it goes on to hold (a declarative shadow root shows
 * all of it).
 */
function offprint_html_span( string $source, array $p, int $k, string $held, bool $closed ): string {
	$to = strlen( $source );
	if ( $closed && preg_match_all( $held, $p['made'][ $k ]->innerHTML, $m ) ) {
		$to = $p['kinds'][ max( array_map( 'intval', $m[1] ) ) ][2] ?? $to;
	}
	$gt   = strpos( $source, '>', $p['kinds'][ $k ][2] );
	$from = false === $gt ? strlen( $source ) : $gt + 1;
	return $to > $from ? substr( $source, $from, $to - $from ) : '';
}

/**
 * Whether a select of the tree holds more than option, optgroup, hr, script, template, text and comments. Since 2025
 * the standard keeps any element in a select; browsers with the older parser move or drop the rest. A page with more
 * would be two pages, one to each.
 */
function offprint_html_select_holds_more( Dom\HTMLDocument $doc ): bool {
	foreach ( offprint_html_nodes( $doc ) as $node ) {
		if ( ! offprint_html_is( $node, 'select' ) ) {
			continue;
		}
		// A select that passes holds no select, so no node is looked at here for more than one select.
		foreach ( offprint_html_nodes( $node ) as $in ) {
			if ( $in instanceof Dom\Element && ! ( OFFPRINT_HTML_NS === $in->namespaceURI && isset( OFFPRINT_HTML_SELECT_KEEPS[ $in->localName ] ) ) ) {
				return true;
			}
		}
	}
	return false;
}

/**
 * The form a control belongs to: the one its form attribute names (the first element with that id, if it is an HTML
 * form; else none, as a browser has it), or else its nearest ancestor HTML form. $first: the first element with each
 * non-empty id. A form pointer a browser kept past a form's element is not seen here: offprint_html_structure() is
 * what refuses a page where it would matter.
 */
function offprint_html_owner( Dom\Element $control, array $first ): ?Dom\Element {
	if ( $control->hasAttribute( 'form' ) ) {
		$id    = offprint_html_attr( $control, 'form' );
		$named = '' === $id ? null : ( $first[ $id ] ?? null );   // no element has an empty id
		return offprint_html_is( $named, 'form' ) ? $named : null;
	}
	for ( $n = $control->parentNode; null !== $n; $n = $n->parentNode ) {
		if ( offprint_html_is( $n, 'form' ) ) {
			return $n;
		}
	}
	return null;
}

/**
 * Every delimited </noframes back to </noscript: for a string out of a 'renamed' tree that is parsed again (a srcdoc,
 * a template's innerHTML), which would otherwise hold the renaming. Never for one out of any other tree: a page with
 * no noscript may hold a real </noframes.
 */
function offprint_html_unrenamed( string $s ): string {
	$out = preg_replace( '/<\/noframes' . OFFPRINT_HTML_DELIMITED . '/i', '</noscript', $s );
	if ( null === $out ) {
		throw new RuntimeException( 'the noscripts could not be named again: ' . preg_last_error_msg() );
	}
	return $out;
}

/**
 * A file read as a browser's XML parser reads it (an .xhtml, .svg or .xml file: an XHTML-namespace element there is
 * HTML), or 'subset' (a DOCTYPE with an internal subset: not read), 'stopped' (the parser stopped before the file's end)
 * or 'unread'. No network and nothing substituted or loaded (no LIBXML_NOENT, LIBXML_DTDLOAD or LIBXML_DTDATTR, nor
 * LIBXML_PARSEHUGE, which lifts libxml's guards against entities that multiply); with recovery, so what a browser
 * renders before an error is read. A browser expands what an internal subset declares and this does not, so such a file
 * is refused before any node is read: what it declares could be a form only a browser sees.
 *
 * libxml stops at a depth (256 here, more on a newer one) and at some errors, and keeps only what came before; a
 * browser's XML parser may read on, past any such limit. So whether the parse reached the file's end is asked of the
 * tree, not of libxml's errors (their codes and words differ between versions): a comment holding a nonce, new for each
 * parse, is put after the file's last byte, and the file is read only when that comment is in the tree (anywhere: after
 * a recovered error it may stand in an element left open), which it then leaves. The marker locates; the parser decides.
 * It is written in the file's own encoding, since the parser is handed the bytes as they are: UTF-16 or UTF-32 by a
 * byte order mark, or with none by the zero bytes beside the first <; anything else gets ASCII. A file in an encoding in
 * which those bytes are not read as that comment gives 'stopped': it is refused, not read short.
 */
function offprint_html_xml( string $bytes ): Dom\XMLDocument|string {
	if ( '' === $bytes ) { return 'unread'; }
	$nonce  = bin2hex( random_bytes( 8 ) );
	$marker = "<!--$nonce-->";
	$wide   = array( "\x00\x00\xFE\xFF" => 'UTF-32BE', "\xFF\xFE\x00\x00" => 'UTF-32LE', "\xFE\xFF" => 'UTF-16BE', "\xFF\xFE" => 'UTF-16LE',
		"\x00\x00\x00<" => 'UTF-32BE', "<\x00\x00\x00" => 'UTF-32LE', "\x00<" => 'UTF-16BE', "<\x00" => 'UTF-16LE' );
	foreach ( $wide as $start => $encoding ) {   // (the longer starts first: a UTF-32 mark begins as a UTF-16 one)
		if ( str_starts_with( $bytes, $start ) ) { $marker = (string) mb_convert_encoding( $marker, $encoding, 'UTF-8' ); break; }
	}
	$was = libxml_use_internal_errors( true );   // libxml's complaints about a page are never the check's output
	try {
		$doc    = Dom\XMLDocument::createFromString( $bytes . $marker, LIBXML_NONET | LIBXML_RECOVER | LIBXML_NOERROR );
		$subset = $doc->doctype?->internalSubset;
		if ( null !== $subset && '' !== $subset ) { return 'subset'; }
		// Every node, templates' too, with no recursion (a file can nest deeply): the marker is the parse's last node.
		for ( $node = $doc->firstChild; null !== $node; ) {
			if ( $node instanceof Dom\Comment && $nonce === $node->data ) {
				$node->remove();
				return $doc;
			}
			if ( null !== $node->firstChild ) { $node = $node->firstChild; continue; }
			while ( null !== $node && null === $node->nextSibling ) { $node = $node->parentNode; }
			$node = $node?->nextSibling;
		}
		return 'stopped';
	} catch ( Throwable ) {
		return 'unread';
	} finally {
		libxml_clear_errors();
		libxml_use_internal_errors( $was );
	}
}
