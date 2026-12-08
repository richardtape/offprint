<?php
/**
 * For tests/fixtures/fake-dom.js's DOMParser: the tree a browser's DOMParser builds of the page on stdin
 * (parseFromString(text, 'text/html'), whose document has scripting disabled: a noscript's content is elements), as JSON
 * on stdout. The parser is PHP 8.4's own (the HTML standard's tokenizer and tree construction), as lib/html.php reads
 * every page, so search's script is tested on the very tree lib/search.php judges, never on one a test reads by hand.
 *
 * Each node: [ "e", namespace or null, local name, [ [ namespace or null, qualified name, value ], ... ], [ children ] ],
 * [ "t", data ] or [ "c", data ]. A document type is left out, and so is a template's content (PHP keeps it out of
 * childNodes, as a browser does; no search script reads it). With --many, stdin is a JSON list of pages and stdout the
 * list of their trees (one PHP for many pages).
 */

declare(strict_types=1);

require __DIR__ . '/../../lib/html.php';

function offprint_test_tree( Dom\Node $node ): ?array {
	if ( $node instanceof Dom\Element ) {
		$attrs = array();
		foreach ( $node->attributes as $a ) {
			$attrs[] = array( $a->namespaceURI, $a->nodeName, $a->value );
		}
		$kids = array();
		foreach ( $node->childNodes as $c ) {
			$t = offprint_test_tree( $c );
			if ( null !== $t ) {
				$kids[] = $t;
			}
		}
		return array( 'e', $node->namespaceURI, $node->localName, $attrs, $kids );
	}
	if ( $node instanceof Dom\Comment ) {
		return array( 'c', $node->data );
	}
	if ( $node instanceof Dom\CharacterData ) {
		return array( 't', $node->data );
	}
	return null;
}

function offprint_test_document( string $html ): array {
	$out = array();
	foreach ( offprint_html_parse( $html )->childNodes as $c ) {
		$t = offprint_test_tree( $c );
		if ( null !== $t ) {
			$out[] = $t;
		}
	}
	return $out;
}

$in = (string) stream_get_contents( STDIN );
$out = '--many' === ( $argv[1] ?? '' )
	? array_map( 'offprint_test_document', json_decode( $in, true, 4, JSON_THROW_ON_ERROR ) )
	: offprint_test_document( $in );
echo json_encode( $out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR );
