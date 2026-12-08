// The search's browser scripts that are not the matching (tests/search-match.test.js): the forwarder
// (plugin/offprint/search/forward.js). Plain modules, run in node on a fake location.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = path.dirname( fileURLToPath( import.meta.url ) );
const FORWARD = path.join( HERE, '../plugin/offprint/search/forward.js' );

let runs = 0;

// forward.js run once on a page whose address has SEARCH (like location.search); what it asked the page to go to.
async function run( search ) {
	const calls = [];
	globalThis.location = { search, replace: ( to ) => calls.push( to ) };
	try {
		// The file's own text as a module of its own each time (a module runs once per address; a comment makes each
		// address new), run by node as a browser runs it.
		const source = fs.readFileSync( FORWARD, 'utf8' ) + `\n// ${ ++runs }\n`;
		await import( 'data:text/javascript;base64,' + Buffer.from( source ).toString( 'base64' ) );
	} finally {
		delete globalThis.location;
	}
	return calls;
}

test( 'forward.js: an old ?s= address is sent to /search/ with the query as it came', async () => {
	assert.deepEqual( await run( '?s=a+b' ), [ '/search/?s=a+b' ] );
} );

test( 'forward.js: the words are never read, decoded or made over', async () => {
	assert.deepEqual( await run( '?s=%3Cb%3E%22+%27%5C%25&x=1#' ), [ '/search/?s=%3Cb%3E%22+%27%5C%25&x=1#' ] );
	assert.deepEqual( await run( '?x=1&s=' ), [ '/search/?x=1&s=' ] );
} );

test( 'forward.js: a query with no s is left alone', async () => {
	assert.deepEqual( await run( '?x=1' ), [] );
	assert.deepEqual( await run( '' ), [] );
	assert.deepEqual( await run( '?S=a' ), [] );
	assert.deepEqual( await run( '?ss=a&xs=b' ), [] );
} );

test( 'forward.js: is a plain module with no import, no markup and no selector', () => {
	const js = fs.readFileSync( FORWARD, 'utf8' );
	assert.doesNotMatch( js, /\bimport\b|innerHTML|insertAdjacent|document\.|querySelector|eval|Function\(|write\(/ );
	assert.ok( js.length < 700, 'tiny' );
} );
