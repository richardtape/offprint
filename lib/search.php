<?php
/**
 * The Mac's reading of search's files before anything of them is trusted: whether the theme's search page can be read
 * as "an empty page, and a shell for each kind of search" (the part that differs, the region, which a script in the
 * visitor's browser swaps), the shape of search/index.json, and what a part the script inserts may not hold. Required by
 * bin/publish's probe and bin/check-site-search.php. No WordPress function is used, so this is unit-tested
 * (tests/php/SearchTest.php, on tests/fixtures/search/, whose expected.json plugin/offprint/search/region.js's tests
 * read as well).
 *
 * Each file is read as every page is (offprint_html_readings: a leading byte order mark as a browser takes it, and the
 * tree of a browser that runs no script and of one that does; no scripting reading refuses the file), and the region
 * and the marks are asked of both and must agree. Pages are read by lib/html.php (PHP 8.4's own HTML parser). Nothing here reads markup by hand: the
 * parser decides what a tree is, and these functions compare trees.
 *
 * The region rule (one definition; region.js implements the same, on the same fixtures):
 *   Compare the page's and the shell's body, ignoring its own attributes (and html's, and the head: WordPress's body
 *   class differs between "no results" and "results" on every shell). Two nodes are equal when they are the same kind;
 *   text and comments by their data; elements by namespace and local name, the same attributes (by namespace and
 *   qualified name) with the same values (order ignored) and equal child node lists. Starting at body: when every child
 *   pair is equal there is no difference, so no region. Else, when both child lists are as long, exactly one pair
 *   differs, and that pair is two elements of the same name and attributes, descend into it and repeat; otherwise the
 *   element now at is the region. The region's path is its element-child indexes (elements only) from body, the same in
 *   both pages by construction.
 *   Token slots: two elements also count as having the same attributes when the only ones that differ are among value,
 *   placeholder, title, alt and aria-label, of no namespace, each empty or absent on the page and exactly the stand-in
 *   words on the shell (a search box that holds the words, outside the results too). Such a slot outside the region is
 *   listed (its path and name): the script puts the visitor's words there in the live page, as it does in the region.
 *   Numbered ids: they also count as having the same attributes when the others that differ are among id, for,
 *   aria-labelledby, aria-describedby and aria-controls, of no namespace, non-empty on both, and differ only in a
 *   trailing run of ASCII digits after the same prefix (a list's token by token, as many tokens): WordPress's
 *   wp_unique_id() counter. Nothing is listed for them: the live page keeps its own.
 */

declare(strict_types=1);

/** The most bytes of any one file of a probe folder that is read (an honest theme's page is far smaller). */
const OFFPRINT_SEARCH_MAX_FILE = 8388608;
/** The most problems an index is reported to have (the rest are counted, never listed one by one). */
const OFFPRINT_SEARCH_MAX_PROBLEMS = 20;
/** The marker classes the plugin puts on a result: offprint-search-result, and offprint-search-result-ID. */
const OFFPRINT_SEARCH_MARK = 'offprint-search-result';
/** The most posts in a batch (WordPress's date order; the index's `batch` of the post at position i is i/20 + 1). */
const OFFPRINT_SEARCH_BATCH = 20;
/** A stand-in count's range: 987654300..987654399 (a form's number, which no site has that many posts to reach). */
const OFFPRINT_SEARCH_NUMBER_MIN = 987654300;
const OFFPRINT_SEARCH_NUMBER_MAX = 987654399;

/** The attributes of an element, 'namespace|name' => value (order never matters). */
function offprint_search_attrs( Dom\Element $el ): array {
	$out = array();
	foreach ( $el->attributes as $attr ) {
		$out[ ( $attr->namespaceURI ?? '' ) . '|' . $attr->nodeName ] = $attr->value;
	}
	ksort( $out );
	return $out;
}

/** Whether two elements are of one name (and namespace) with the same attributes, exactly. */
function offprint_search_same_shell( Dom\Element $a, Dom\Element $b ): bool {
	return $a->localName === $b->localName && $a->namespaceURI === $b->namespaceURI
		&& offprint_search_attrs( $a ) === offprint_search_attrs( $b );
}

/** The attributes the visitor's words may go into, where the shell holds exactly the stand-in words (main.js's WORD_ATTRIBUTES). */
const OFFPRINT_SEARCH_SLOTS = array( 'value', 'placeholder', 'title', 'alt', 'aria-label' );

/** The attributes that name an element by its id, which WordPress numbers with one counter for the request. */
const OFFPRINT_SEARCH_NUMBERED = array( 'id', 'for', 'aria-labelledby', 'aria-describedby', 'aria-controls' );

/**
 * Whether two values of such an attribute differ only as WordPress's numbering makes them differ: both non-empty, and
 * (a list's: token by token, as many tokens on both) each pair equal, or the same prefix and then a run of ASCII digits
 * on both. wp_unique_id() counts up through a page, and a results page renders more before the footer than the empty
 * page does: a footer Search block's label `for` and its box's `id` (and the description it points at) then differ, a
 * pair that is the page's own on each. Nothing is put into the live page for them: it keeps its own consistent pair.
 */
function offprint_search_numbered( string $page, string $shell, bool $list ): bool {
	if ( '' === $page || '' === $shell ) {
		return false;
	}
	$split = static fn( string $v ): array => $list ? (array) preg_split( '/[\t\n\f\r ]+/', $v, -1, PREG_SPLIT_NO_EMPTY ) : array( $v );
	$a = $split( $page );
	$b = $split( $shell );
	if ( array() === $a || count( $a ) !== count( $b ) ) {
		return false;
	}
	foreach ( $a as $i => $t ) {
		if ( $t === $b[ $i ] ) {
			continue;
		}
		if ( 1 !== preg_match( '/\A(.*?)([0-9]+)\z/s', $t, $m ) || 1 !== preg_match( '/\A(.*?)([0-9]+)\z/s', $b[ $i ], $n ) || $m[1] !== $n[1] ) {
			return false;
		}
	}
	return true;
}

/**
 * Whether a page's element and a shell's are alike by the region rule, and its token slots: null when they are not of
 * one name (and namespace) with the same attributes, else the names of the attributes that differ only as a slot (sorted;
 * none when they are the same exactly). A slot is one of OFFPRINT_SEARCH_SLOTS, of no namespace, empty or absent on the
 * page, exactly the stand-in words ($token, never empty) on the shell: where the theme prints the words (a search box's
 * value, outside the results too), which the script puts there in the live page. A numbered id that differs only as
 * WordPress's counter makes it differ (offprint_search_numbered()) is no difference either, and no slot. Any other
 * difference is one, as ever: never an address, a style or an event handler.
 */
function offprint_search_slots_of( Dom\Element $page, Dom\Element $shell, string $token ): ?array {
	if ( $page->localName !== $shell->localName || $page->namespaceURI !== $shell->namespaceURI ) {
		return null;
	}
	$x = offprint_search_attrs( $page );
	$y = offprint_search_attrs( $shell );
	$slots = array();
	foreach ( $y as $k => $v ) {
		if ( array_key_exists( $k, $x ) && $x[ $k ] === $v ) {
			continue;
		}
		$name = substr( (string) $k, 1 );
		if ( '' !== $token && $v === $token && '|' === ( (string) $k )[0] && in_array( $name, OFFPRINT_SEARCH_SLOTS, true ) && '' === ( $x[ $k ] ?? '' ) ) {
			$slots[] = $name;
			continue;
		}
		if ( '|' === ( (string) $k )[0] && in_array( $name, OFFPRINT_SEARCH_NUMBERED, true ) && array_key_exists( $k, $x )
			&& offprint_search_numbered( $x[ $k ], $v, 'id' !== $name && 'for' !== $name ) ) {
			continue;
		}
		return null;
	}
	foreach ( array_keys( $x ) as $k ) {
		if ( ! array_key_exists( $k, $y ) ) {
			return null;
		}
	}
	sort( $slots );
	return $slots;
}

/**
 * Whether two nodes are equal by the region rule (token slots are no difference: offprint_search_slots_of()). No
 * recursion (a page can nest deeply): a stack of pairs. A template's content is out of childNodes in PHP, as in a
 * browser, so it is never compared, here or in region.js. When they are equal, $found gets each slot as array( page
 * element, attribute name ), in the order region.js finds them.
 */
function offprint_search_equal( Dom\Node $a, Dom\Node $b, string $token = '', array &$found = array() ): bool {
	$stack = array( array( $a, $b ) );
	$slots = array();
	while ( array() !== $stack ) {
		[ $x, $y ] = array_pop( $stack );
		if ( $x->nodeType !== $y->nodeType ) {
			return false;
		}
		if ( $x instanceof Dom\Element ) {
			$own = offprint_search_slots_of( $x, $y, $token );
			if ( null === $own || $x->childNodes->length !== $y->childNodes->length ) {
				return false;
			}
			foreach ( $own as $name ) {
				$slots[] = array( $x, $name );
			}
			for ( $i = 0, $n = $x->childNodes->length; $i < $n; $i++ ) {
				$stack[] = array( $x->childNodes->item( $i ), $y->childNodes->item( $i ) );
			}
		} elseif ( $x instanceof Dom\CharacterData ) {
			if ( $x->data !== $y->data ) {
				return false;
			}
		} elseif ( $x->nodeName !== $y->nodeName || $x->nodeValue !== $y->nodeValue ) {
			return false;
		}
	}
	array_push( $found, ...$slots );
	return true;
}

/** The index among $parent's element children (elements only) of the child at node position $at. */
function offprint_search_element_index( Dom\Element $parent, int $at ): int {
	$k = 0;
	for ( $i = 0; $i < $at; $i++ ) {
		if ( $parent->childNodes->item( $i ) instanceof Dom\Element ) {
			$k++;
		}
	}
	return $k;
}

/** The element-child indexes from $body down to $el (an element under it). */
function offprint_search_path_to( Dom\Element $body, Dom\Element $el ): array {
	$path = array();
	while ( $el !== $body ) {
		$k = 0;
		for ( $c = $el->previousElementSibling; null !== $c; $c = $c->previousElementSibling ) {
			$k++;
		}
		array_unshift( $path, $k );
		$el = $el->parentElement;
	}
	return $path;
}

/**
 * The region of a shell against the empty page (the rule in this file's header): array( 'path' => int[], 'page' =>
 * element, 'shell' => element ), or null when the two bodies are equal. $token is the stand-in words the shell was
 * made with: an attribute that is a token slot (offprint_search_slots_of()) is no difference. $slots gets each slot
 * outside the region (where the script puts the words in the live page, as it does in the region it swaps) as array(
 * 'path' => the element's element-child indexes from body, 'name' => the attribute ), every one when there is no region.
 * It stops a theme whose two pages can't be told apart from being swapped by a script that would then change nothing,
 * and a script from swapping what isn't the search's own part, because the region is only what differs and a shell it
 * can't be found in is refused by the caller. And a search box outside the results that holds the words (a footer's
 * widget) no longer makes the whole page the region, which would replace the theme's menus with copies a script never
 * set up.
 */
function offprint_search_region( Dom\HTMLDocument $page, Dom\HTMLDocument $shell, string $token = '', ?array &$slots = null ): ?array {
	$slots = array();
	$a = $page->body;
	$b = $shell->body;
	// A frameset is no body: there is no region of it (the caller refuses such a page before it asks).
	if ( ! offprint_html_is( $a, 'body' ) || ! offprint_html_is( $b, 'body' ) ) {
		return null;
	}
	$path = array();
	$first = true;
	$outside = array();
	while ( true ) {
		$n = $a->childNodes->length;
		if ( $n === $b->childNodes->length ) {
			$differ = array();
			// the slots of the children that are equal: outside the region only when it is further down
			$level = array();
			for ( $i = 0; $i < $n && count( $differ ) < 2; $i++ ) {
				if ( ! offprint_search_equal( $a->childNodes->item( $i ), $b->childNodes->item( $i ), $token, $level ) ) {
					$differ[] = $i;
				}
			}
			if ( array() === $differ ) {
				// Equal children: at the body there is no difference at all; below it can't happen (it was descended
				// into because it differed), and if it did, there is nothing to swap.
				if ( $first ) {
					$slots = offprint_search_slot_paths( $page->body, array_merge( $outside, $level ) );
					return null;
				}
				$slots = offprint_search_slot_paths( $page->body, $outside );
				return array( 'path' => $path, 'page' => $a, 'shell' => $b );
			}
			if ( 1 === count( $differ ) ) {
				$x = $a->childNodes->item( $differ[0] );
				$y = $b->childNodes->item( $differ[0] );
				$own = $x instanceof Dom\Element && $y instanceof Dom\Element ? offprint_search_slots_of( $x, $y, $token ) : null;
				if ( null !== $own ) {
					array_push( $outside, ...$level );
					foreach ( $own as $name ) {
						$outside[] = array( $x, $name );
					}
					$path[] = offprint_search_element_index( $a, $differ[0] );
					$a = $x;
					$b = $y;
					$first = false;
					continue;
				}
			}
		}
		$slots = offprint_search_slot_paths( $page->body, $outside );
		return array( 'path' => $path, 'page' => $a, 'shell' => $b );
	}
}

/** Each slot, array( page element, name ), as array( 'path' => from $body, 'name' => name ). */
function offprint_search_slot_paths( Dom\Element $body, array $found ): array {
	return array_map( static fn( array $s ): array => array( 'path' => offprint_search_path_to( $body, $s[0] ), 'name' => $s[1] ), $found );
}

/**
 * Each element under $root (itself too) whose class list holds $mark, as list of array( 'el' => element, 'id' => int|null
 * ): the id of its `{$mark}-ID` class (ID digits, no leading zero, so a whole positive number), null when it has none
 * (or more than one, or one that is not whole). Case counts: a class is a case-sensitive token. It lets a caller refuse
 * a result that is marked and can't be told apart.
 */
function offprint_search_mark_elements( Dom\Element $root, string $mark ): array {
	$out = array();
	$check = static function ( Dom\Element $el ) use ( $mark, &$out ): void {
		$tokens = preg_split( '/[\t\n\f\r ]+/', offprint_html_attr( $el, 'class' ), -1, PREG_SPLIT_NO_EMPTY );
		if ( false === $tokens || ! in_array( $mark, $tokens, true ) ) {
			return;
		}
		$ids = array();
		foreach ( $tokens as $t ) {
			if ( 1 === preg_match( '/\A' . preg_quote( $mark, '/' ) . '-([1-9][0-9]{0,17})\z/D', $t, $m ) ) {
				$ids[ $m[1] ] = true;
			}
		}
		$out[] = array( 'el' => $el, 'id' => 1 === count( $ids ) ? (int) array_key_first( $ids ) : null );
	};
	$check( $root );
	foreach ( offprint_html_nodes( $root ) as $node ) {
		if ( $node instanceof Dom\Element ) {
			$check( $node );
		}
	}
	return $out;
}

/** Post id => element of each result marked with $mark and a whole id (the first when an id is repeated). */
function offprint_search_marked( Dom\Element $root, string $mark ): array {
	$out = array();
	foreach ( offprint_search_mark_elements( $root, $mark ) as $found ) {
		if ( null !== $found['id'] && ! isset( $out[ $found['id'] ] ) ) {
			$out[ $found['id'] ] = $found['el'];
		}
	}
	return $out;
}

/**
 * Problems in a plural table and its stand-in numbers (a probe's and an index's share them): 200 entries, one for each
 * count 0..199, each naming a shell. It stops a table that sends a count to a file that isn't there, or to a name that
 * is a path (names go into addresses), and a number that could be a real post count.
 */
function offprint_search_table_problems( mixed $table, mixed $numbers ): array {
	$p = array();
	if ( ! is_array( $table ) || ! array_is_list( $table ) || 200 !== count( $table ) ) {
		return array( 'the table is not a list of 200 names' );
	}
	if ( ! is_array( $numbers ) ) {
		return array( 'numbers is not an object' );
	}
	$used = array();
	foreach ( $numbers as $name => $n ) {
		$name = (string) $name;
		if ( 1 !== preg_match( '/\Aform-(0|[1-9][0-9]{0,2})\z/D', $name ) ) {
			$p[] = 'numbers holds a name that is not a form';
		} elseif ( ! is_int( $n ) || $n < OFFPRINT_SEARCH_NUMBER_MIN || $n > OFFPRINT_SEARCH_NUMBER_MAX ) {
			$p[] = 'numbers has a number that is not a stand-in (987654300 to 987654399)';
		}
	}
	foreach ( $table as $i => $name ) {
		if ( ! is_string( $name ) ) {
			$p[] = "the table's entry $i is not a name";
		} elseif ( 0 === $i ) {
			if ( 'none' !== $name ) {
				$p[] = 'the table\'s first entry is not none';
			}
		} elseif ( 1 === preg_match( '/\Acount-([1-9][0-9]?)\z/D', $name, $m ) ) {
			if ( (int) $m[1] !== $i ) {
				$p[] = "the table's entry $i is a count that is not its own";
			}
		} elseif ( 1 === preg_match( '/\Aform-(0|[1-9][0-9]{0,2})\z/D', $name ) ) {
			if ( ! array_key_exists( $name, $numbers ) ) {
				$p[] = "the table's entry $i is a form with no number in numbers";
			}
			$used[ $name ] = true;
		} else {
			$p[] = "the table's entry $i is not a shell's name";
		}
	}
	foreach ( array_keys( $numbers ) as $name ) {
		if ( ! isset( $used[ (string) $name ] ) ) {
			$p[] = 'numbers has a form that no entry of the table uses';
			break;
		}
	}
	return array_values( array_unique( array_slice( $p, 0, OFFPRINT_SEARCH_MAX_PROBLEMS ) ) );
}

/** json_decode of $json as an object (array), or null when it isn't one; depth is limited, so nesting can't be a weapon. */
function offprint_search_object( string $json ): ?array {
	try {
		$v = json_decode( $json, true, 8, JSON_THROW_ON_ERROR );
	} catch ( JsonException ) {
		return null;
	}
	// An object, not a list: JSON's {} and [] both decode to arrays; a list is told by its keys.
	return is_array( $v ) && ( array() === $v ? '{}' === trim( $json ) || 1 === preg_match( '/\A\s*\{\s*\}\s*\z/', $json ) : ! array_is_list( $v ) ) ? $v : null;
}

/**
 * The problems of the index's shape, within $max_bytes. $exported is the export's page addresses (site-relative
 * paths). Each problem is one short line that names a key or a post's place, never a value (the index holds the site's
 * text). It stops a script from reading an index whose table sends a count to a shell that doesn't exist, whose posts
 * link to a page the site doesn't have, or whose batch isn't where the batches put it; and a huge or deep file from being
 * parsed at all. It does not look for files (bin/check-site-search.php does).
 */
function offprint_search_index_problems( string $json, array $exported, int $max_bytes ): array {
	if ( strlen( $json ) > $max_bytes ) {
		return array( 'the index is ' . strlen( $json ) . " bytes, over the $max_bytes allowed" );
	}
	$ix = offprint_search_object( $json );
	if ( null === $ix ) {
		return array( 'the index is not a JSON object' );
	}
	$keys = array( 'v', 'token', 'numbers', 'thousands', 'table', 'pageSize', 'stopwords', 'posts' );
	$p = array();
	foreach ( $keys as $k ) {
		if ( ! array_key_exists( $k, $ix ) ) {
			$p[] = "the index has no key $k";
		}
	}
	$extra = count( array_diff( array_map( 'strval', array_keys( $ix ) ), $keys ) );
	if ( $extra > 0 ) {
		$p[] = "the index has $extra key" . ( 1 === $extra ? '' : 's' ) . ' that it should not have';
	}
	if ( array_key_exists( 'v', $ix ) && 1 !== $ix['v'] ) {
		$p[] = 'v is not 1';
	}
	if ( array_key_exists( 'token', $ix ) && ( ! is_string( $ix['token'] ) || 1 !== preg_match( '/\A[0-9a-f]{24}\z/D', $ix['token'] ) ) ) {
		$p[] = 'token is not 24 lowercase hex digits';
	}
	if ( array_key_exists( 'thousands', $ix ) && ( ! is_string( $ix['thousands'] ) || strlen( $ix['thousands'] ) > 8 ) ) {
		$p[] = 'thousands is not a string of at most 8 bytes';
	}
	if ( array_key_exists( 'pageSize', $ix ) && ( ! is_int( $ix['pageSize'] ) || $ix['pageSize'] < 1 ) ) {
		$p[] = 'pageSize is not a whole number of at least 1';
	}
	if ( array_key_exists( 'stopwords', $ix ) ) {
		$ok = is_array( $ix['stopwords'] ) && array_is_list( $ix['stopwords'] );
		if ( $ok ) {
			foreach ( $ix['stopwords'] as $w ) {
				$ok = $ok && is_string( $w );
			}
		}
		if ( ! $ok ) {
			$p[] = 'stopwords is not a list of strings';
		}
	}
	if ( array_key_exists( 'table', $ix ) && array_key_exists( 'numbers', $ix ) ) {
		$p = array_merge( $p, offprint_search_table_problems( $ix['table'], $ix['numbers'] ) );
	}
	if ( array_key_exists( 'posts', $ix ) ) {
		$p = array_merge( $p, offprint_search_posts_problems( $ix['posts'], $exported ) );
	}
	$n = count( $p );
	$p = array_slice( $p, 0, OFFPRINT_SEARCH_MAX_PROBLEMS );
	if ( $n > OFFPRINT_SEARCH_MAX_PROBLEMS ) {
		$p[] = 'and ' . ( $n - OFFPRINT_SEARCH_MAX_PROBLEMS ) . ' more';
	}
	return $p;
}

/** The problems of the index's posts: keys, types, ids, addresses, dates, and batches (position i is in batch i/20 + 1). */
function offprint_search_posts_problems( mixed $posts, array $exported ): array {
	if ( ! is_array( $posts ) || ! array_is_list( $posts ) ) {
		return array( 'posts is not a list' );
	}
	$keys = array( 'id', 'url', 'title', 'excerpt', 'content', 'date', 'batch' );
	$known = array_fill_keys( array_map( 'strval', $exported ), true );
	$seen = array();
	$p = array();
	foreach ( $posts as $i => $post ) {
		$at = 'post ' . ( $i + 1 );
		if ( ! is_array( $post ) || array_is_list( $post ) && array() !== $post ) {
			$p[] = "$at is not an object";
			continue;
		}
		$have = array_map( 'strval', array_keys( $post ) );
		sort( $have );
		$want = $keys;
		sort( $want );
		if ( $have !== $want ) {
			$p[] = "$at has not exactly the keys it should";
			continue;
		}
		if ( ! is_int( $post['id'] ) || $post['id'] < 1 ) {
			$p[] = "$at has an id that is not a positive whole number";
		} elseif ( isset( $seen[ $post['id'] ] ) ) {
			$p[] = "$at has an id that is used twice";
		} else {
			$seen[ $post['id'] ] = true;
		}
		foreach ( array( 'title', 'excerpt', 'content' ) as $k ) {
			if ( ! is_string( $post[ $k ] ) ) {
				$p[] = "$at has a $k that is not text";
			}
		}
		$url = $post['url'];
		// the page as the export saved it, a folder's (ending /) or a file's (/2024/note.html); never another site's
		// (//host/), and never with a query, a fragment, a space or a control character, which no saved page's path has.
		if ( ! is_string( $url ) || '/' !== substr( $url, 0, 1 ) || str_starts_with( $url, '//' ) || 1 === preg_match( '/[?#\x00-\x20\x7F]/', $url ) ) {
			$p[] = "$at has a url that is not a site path starting with /";
		} elseif ( ! isset( $known[ $url ] ) ) {
			$p[] = "$at has a url that is not a page the export made (exported)";
		}
		$date = $post['date'];
		if ( ! is_string( $date ) || 1 !== preg_match( '/\A([0-9]{4})-([0-9]{2})-([0-9]{2})T([01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]\z/D', $date, $m )
			|| ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			$p[] = "$at has a date that is not YYYY-MM-DDTHH:MM:SS";
		}
		if ( ! is_int( $post['batch'] ) || $post['batch'] !== intdiv( $i, OFFPRINT_SEARCH_BATCH ) + 1 ) {
			$p[] = "$at has a batch that is not the one its place gives";
		}
	}
	return $p;
}

/**
 * What a part the script inserts into a page may not hold, one short line each (names of elements and attributes only,
 * never the page's words): a script element of any namespace, an attribute starting `on` (an event handler runs when
 * inserted; an imported script element doesn't, but is refused anyway), a frame, a base (it moves every address), a
 * meta (a refresh, a referrer policy) but microdata's, a form that doesn't send `s` by GET to /search/, a formaction, formmethod, formtarget
 * or formenctype (a button's own way of sending its form), a form attribute (a control of another form), and a
 * javascript: or vbscript: address in href, src, action, formaction or xlink:href (read as a browser reads a scheme),
 * a meta but microdata's (an itemprop and its content, nothing else), and a referrerpolicy attribute (either could send
 * the page's address, which holds the words, to another site).
 */
function offprint_search_inserted_problems( Dom\Element $root ): array {
	$p = array();
	$nodes = array( $root );
	foreach ( offprint_html_nodes( $root ) as $node ) {
		if ( $node instanceof Dom\Element ) {
			$nodes[] = $node;
		}
	}
	foreach ( $nodes as $el ) {
		$name = strtolower( $el->localName );
		if ( offprint_html_is( $el, 'template' ) ) {
			// A template's content is out of the tree this walks, is imported with the part and can be stamped into
			// the page: a template is never allowed, so what it holds is never in question.
			$p[] = 'a template element';
		} elseif ( 'script' === $name ) {
			$p[] = 'a script element';
		} elseif ( in_array( $name, array( 'iframe', 'frame', 'object', 'embed' ), true ) ) {
			$p[] = ( 'frame' === $name ? 'a' : 'an' ) . " $name element";
		} elseif ( 'base' === $name ) {
			$p[] = 'a base element';
		} elseif ( 'meta' === $name && ! offprint_search_microdata_meta( $el ) ) {
			// A meta is processed wherever it is inserted: http-equiv (a refresh), a charset, or a name of referrer, which
			// would have the page send its address (it holds the visitor's words) to other sites. Only microdata's (an
			// itemprop and its content, nothing else) is let through: a browser processes none of it.
			$p[] = 'a meta element';
		} elseif ( 'form' === $name && ! offprint_search_form_ok( $el ) ) {
			$p[] = 'a form that does not send s by GET to /search/';
		}
		if ( in_array( $name, array( 'animate', 'set', 'animatemotion', 'animatetransform' ), true ) ) {
			// SVG animation can set an address (href) on its parent after the part is inserted, past the checks of
			// every attribute below, and a script address can be one of the values it sets.
			// (attributeName read as a browser reads it: its ASCII white space trimmed, then any prefix dropped)
			$target = strtolower( preg_replace( '/\A.*:/s', '', trim( offprint_html_attr( $el, 'attributeName' ), "\t\n\f\r " ) ) );
			$to_script = false;
			foreach ( array( 'values', 'to', 'from', 'by' ) as $k ) {
				foreach ( explode( ';', offprint_html_attr( $el, $k ) ) as $v ) {
					$to_script = $to_script || offprint_search_script_url( $v );
				}
			}
			if ( 'href' === $target || $to_script ) {
				$p[] = ( 'set' === $name ? 'a' : 'an' ) . " $name element that sets an address";
			}
		}
		foreach ( $el->attributes as $attr ) {
			$an = strtolower( $attr->localName );
			$label = strtolower( preg_replace( '/[^A-Za-z0-9:_.-]/', '?', substr( $attr->nodeName, 0, 40 ) ) );
			if ( str_starts_with( strtolower( $attr->nodeName ), 'on' ) || str_starts_with( $an, 'on' ) ) {
				$p[] = "an attribute named $label";
			} elseif ( in_array( $an, array( 'formaction', 'formmethod', 'formtarget', 'formenctype' ), true ) ) {
				// What a button says of how its form is sent: elsewhere, by another method, into another window. A search
				// form's own action and method are all that may send it (offprint_search_form_ok() asks them).
				$p[] = "a $an attribute";
			} elseif ( 'referrerpolicy' === $an ) {
				// An element's own referrer policy: a link or an image could send the page's address, with the words in
				// it, to another site.
				$p[] = 'a referrerpolicy attribute';
			} elseif ( 'form' === $an && null === $attr->namespaceURI ) {
				// A control that names a form by its id is that form's, wherever it stands: inserted, it would join a
				// form of the page's own (a comment form's, say) and be sent with it.
				$p[] = 'an element with a form attribute';
			}
			if ( in_array( $an, array( 'href', 'src', 'action', 'formaction' ), true ) && offprint_search_script_url( $attr->value ) ) {
				$p[] = "a javascript: or vbscript: address in $an";
			}
		}
	}
	return array_values( array_unique( $p ) );
}

/**
 * Whether a meta element is microdata's alone: an itemprop, and maybe its content, of no namespace, and no other
 * attribute (no name, http-equiv or charset, which a browser processes wherever the meta is inserted). What a recipe or a
 * review plugin, or a classic theme's schema, prints in a post's result. Search::refused() holds the same.
 */
function offprint_search_microdata_meta( Dom\Element $meta ): bool {
	$itemprop = false;
	foreach ( $meta->attributes as $attr ) {
		if ( null !== $attr->namespaceURI || ! in_array( $attr->localName, array( 'itemprop', 'content' ), true ) ) {
			return false;
		}
		$itemprop = $itemprop || 'itemprop' === $attr->localName;
	}
	return $itemprop;
}

/** Whether an address's scheme, read as a browser reads it, is javascript or vbscript. */
function offprint_search_script_url( string $value ): bool {
	// A browser trims leading and trailing C0 controls and space, and removes tabs and newlines anywhere, before it
	// reads a scheme; the scheme is case-insensitive.
	$v = strtolower( str_replace( array( "\t", "\n", "\r" ), '', trim( $value, "\x00..\x20" ) ) );
	return str_starts_with( $v, 'javascript:' ) || str_starts_with( $v, 'vbscript:' );
}

/**
 * A form the script may insert: GET (or none: GET), to /search/, with a control named s that is its own (no form
 * attribute: one that names a form is that form's), and no button in it that would send it another way (a formaction,
 * formmethod, formtarget or formenctype of its own).
 */
function offprint_search_form_ok( Dom\Element $form ): bool {
	if ( ! in_array( strtolower( trim( offprint_html_attr( $form, 'method' ), "\t\n\f\r " ) ), array( '', 'get' ), true )
		|| '/search/' !== trim( offprint_html_attr( $form, 'action' ), "\t\n\f\r " ) ) {
		return false;
	}
	$s = false;
	foreach ( offprint_html_nodes( $form ) as $node ) {
		if ( ! $node instanceof Dom\Element ) {
			continue;
		}
		foreach ( array( 'formaction', 'formmethod', 'formtarget', 'formenctype' ) as $how ) {
			if ( $node->hasAttribute( $how ) ) {
				return false;
			}
		}
		$s = $s || ( 's' === offprint_html_attr( $node, 'name' ) && ! $node->hasAttribute( 'form' ) );
	}
	return $s;
}

/**
 * A readable file's bytes, or array( 'why' => ... ): not there or not a plain file (a link is never followed; the
 * folder it is in is checked by the caller), too large.
 */
function offprint_search_file( string $path, string $what ): string|array {
	if ( is_link( $path ) || ! is_file( $path ) ) {
		return array( 'why' => "$what is not there" );
	}
	$size = filesize( $path );
	if ( false === $size || $size > OFFPRINT_SEARCH_MAX_FILE ) {
		return array( 'why' => "$what is too large" );
	}
	$bytes = file_get_contents( $path );
	return false === $bytes ? array( 'why' => "$what could not be read" ) : $bytes;
}

/** Element names (namespace and local name) from $body down $path: what a path names, to compare two readings'. */
function offprint_search_names( Dom\Element $body, array $path ): array {
	$names = array( $body->localName );
	$el = $body;
	foreach ( $path as $i ) {
		$k = -1;
		foreach ( $el->childNodes as $c ) {
			if ( $c instanceof Dom\Element && ++$k === $i ) {
				$el = $c;
				break;
			}
		}
		$names[] = ( $el->namespaceURI ?? '' ) . '|' . $el->localName;
	}
	return $names;
}

/**
 * One reading's answer for a shell: array( 'why' => '' | words, 'sig' => the region's path and the names along it, or
 * null when there is none ). $for names the kind of search the shell stands for; $none whether it is the none shell.
 */
function offprint_search_shell_reading( Dom\HTMLDocument $page, Dom\HTMLDocument $shell, string $token, bool $none, string $for ): array {
	$no = static fn( string $why ): array => array( 'why' => $why, 'sig' => null );
	// The stand-in words stand in the page's own markup of html and body: a script that sets the body's class from the
	// shell must never carry the visitor's words into an attribute it would copy.
	foreach ( array( $shell->documentElement, $shell->body ) as $el ) {
		foreach ( $el->attributes as $attr ) {
			if ( str_contains( $attr->value, $token ) ) {
				return $no( "the search page for $for has the search words in an attribute of the page's body or html" );
			}
		}
	}
	$marks = offprint_search_mark_elements( $shell->body, OFFPRINT_SEARCH_MARK );
	$region = offprint_search_region( $page, $shell, $token );
	if ( $none ) {
		if ( array() !== $marks ) {
			return $no( 'the search page for a search with nothing found shows a result marked as one' );
		}
		// identical to the empty page is fine: the script leaves the body as it is
		if ( null === $region ) {
			return array( 'why' => '', 'sig' => null );
		}
		$inserted = offprint_search_region_problem( $region, $for );
		return '' !== $inserted ? $no( $inserted ) : array( 'why' => '', 'sig' => array( $region['path'], offprint_search_names( $page->body, $region['path'] ) ) );
	}
	if ( null === $region ) {
		return $no( "the search page for $for is the same as the empty one" );
	}
	if ( array() === $marks ) {
		return $no( "the search page for $for shows no result marked as one" );
	}
	$parent = null;
	$ids = array();
	foreach ( $marks as $m ) {
		if ( null === $m['id'] || isset( $ids[ $m['id'] ] ) ) {
			return $no( "the search page for $for has a result whose mark has no whole id, or an id used twice" );
		}
		$ids[ $m['id'] ] = true;
		// Each mark must be inside the region, strictly: the body's own attributes are ignored by the region rule, so a
		// mark on the body (or on the region itself, which is swapped whole) is not a result the script can place.
		if ( $m['el'] === $region['shell'] || ! $region['shell']->contains( $m['el'] ) ) {
			return $no( "the search page for $for has a result outside the part of the page that changes" );
		}
	}
	foreach ( $marks as $m ) {
		$parent ??= $m['el']->parentNode;
		if ( $m['el']->parentNode !== $parent ) {
			return $no( "the results are in two places on the page for $for" );
		}
	}
	$inserted = offprint_search_region_problem( $region, $for );
	if ( '' !== $inserted ) {
		return $no( $inserted );
	}
	return array( 'why' => '', 'sig' => array( $region['path'], offprint_search_names( $page->body, $region['path'] ) ) );
}

/**
 * what the script would insert of a shell (its region, the theme's own markup of a search page, the stand-in
 * results in it too) held to what an inserted part may not hold (offprint_search_inserted_problems): '' or one sentence
 * naming the first thing found. A theme whose own search page holds one makes search off, not a failed publish: the
 * theme is what can't be read, as a page with no region is. Asked of each reading the caller has (the no-script
 * reading is the tree DOMParser builds, the one the script imports).
 */
function offprint_search_region_problem( array $region, string $for ): string {
	$problems = offprint_search_inserted_problems( $region['shell'] );
	return array() === $problems ? ''
		: "the search page for $for: the part of the page that changes holds what search can't put on a page ({$problems[0]})";
}

/**
 * Whether the theme's search page can be read as search needs: array( 'on' => bool, 'why' => string ), `why`
 * a plain sentence for the site's owner (no page content in it) when off. $dir holds probe.json, index.html and
 * shell/NAME.html, which WordPress wrote and so everything in them is a stranger's: a link is never followed (the shell
 * folder's either), a file is capped, a page with a NUL or ESC byte is refused as every page is, each is given the
 * reader's deadline (offprint_html_deadline() is always called: it ends the process on a slow one, so a unit test resets
 * it), and each is read as a browser that runs no script and as one that does (lib/html.php): a page with no scripting
 * reading is refused, and the two readings must give one region. What a shell's region holds (the theme's own markup of
 * its results, which the script would insert) is held to offprint_search_inserted_problems in both readings.
 */
function offprint_search_readable( string $dir ): array {
	$off = static fn( string $why ): array => array( 'on' => false, 'why' => $why );
	$bytes = offprint_search_file( "$dir/probe.json", 'the search probe (probe.json)' );
	if ( is_array( $bytes ) ) {
		return $off( $bytes['why'] );
	}
	$probe = offprint_search_object( $bytes );
	$keys = array( 'token', 'numbers', 'thousands', 'table' );
	if ( null === $probe || array_keys( $probe ) !== array_values( array_intersect( array_keys( $probe ), $keys ) ) || count( $probe ) !== 4
		|| ! is_string( $probe['token'] ?? null ) || 1 !== preg_match( '/\A[0-9a-f]{24}\z/D', $probe['token'] )
		|| ! is_string( $probe['thousands'] ?? null ) || strlen( $probe['thousands'] ) > 8
		|| array() !== offprint_search_table_problems( $probe['table'] ?? null, $probe['numbers'] ?? null ) ) {
		return $off( 'the search probe (probe.json) is not in the shape it should be' );
	}
	$why = offprint_search_shells_problem( $dir, $probe['token'], $probe['table'] );
	return '' === $why ? array( 'on' => true, 'why' => '' ) : $off( $why );
}

/**
 * Whether the search page ($dir/index.html) and its versions ($dir/shell/NAME.html, each name $table gives) can be read
 * as search needs, given the stand-in words $token: '' or why not, a plain sentence for the site's owner (no page
 * content in it). The probe's folder is asked so (offprint_search_readable), and an export's search/ folder, with the
 * token and table its index.json gives (bin/check-site-search.php): one reading of both. $table has been checked
 * (offprint_search_table_problems) by the caller, so each name is a shell's (none, count-N, form-K), never a path.
 */
function offprint_search_shells_problem( string $dir, string $token, array $table ): string {
	$names = array_values( array_unique( $table ) );
	// WordPress can write the folder: a linked shell folder would lead outside it.
	if ( is_link( "$dir/shell" ) || ! is_dir( "$dir/shell" ) ) {
		return 'the search page versions (the shell folder) are not there';
	}
	$read = static function ( string $file, string $what ) use ( $dir ): array {
		$bytes = offprint_search_file( "$dir/$file", $what );
		if ( is_array( $bytes ) ) {
			return $bytes;
		}
		if ( str_contains( $bytes, "\0" ) || str_contains( $bytes, "\x1b" ) ) {
			return array( 'why' => "$what holds a NUL or ESC byte, which a page may not" );
		}
		offprint_html_deadline( strlen( $bytes ) );
		$r = offprint_html_readings( $bytes );
		if ( 'thrown' === $r['why'] ) {
			return array( 'why' => "$what could not be parsed as a page" );
		}
		if ( '' !== $r['why'] ) {
			return array( 'why' => "$what can't be read as a browser that runs scripts reads it (noscript or noframes elements)" );
		}
		// The two readings, as a pair of trees (the same one twice when one serves both).
		$docs = array( $r['plain']['doc'], $r['scripting']['doc'] );
		foreach ( $docs as $doc ) {
			if ( ! offprint_html_is( $doc->body, 'body' ) ) {
				return array( 'why' => "$what has no body (a frameset?)" );
			}
		}
		return array( 'docs' => $docs );
	};
	$page = $read( 'index.html', 'the empty search page (index.html)' );
	if ( isset( $page['why'] ) ) {
		return $page['why'];
	}
	foreach ( $page['docs'] as $doc ) {
		if ( array() !== offprint_search_mark_elements( $doc->body, OFFPRINT_SEARCH_MARK ) ) {
			return 'the empty search page holds a result mark';
		}
	}
	foreach ( $names as $name ) {
		$none = 'none' === $name;
		$shell = $read( "shell/$name.html", "the search page for $name" );
		if ( isset( $shell['why'] ) ) {
			return $shell['why'];
		}
		$for = $none ? 'a search with nothing found' : 'a search with results';
		$sigs = array();
		foreach ( array( 0, 1 ) as $k ) {
			$one = offprint_search_shell_reading( $page['docs'][ $k ], $shell['docs'][ $k ], $token, $none, $for );
			if ( '' !== $one['why'] ) {
				return $one['why'];
			}
			$sigs[] = $one['sig'];
		}
		// A theme whose two readings (a noscript in the head, say) put the region in different places can't be swapped
		// by a script that finds it in the live page, which a browser that runs scripts built.
		if ( $sigs[0] !== $sigs[1] ) {
			return "the search page for $for is read differently by a browser that runs scripts and one that doesn't";
		}
	}
	return '';
}
