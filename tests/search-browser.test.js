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

// ---------------------------------------------------------------------------------------------------------------------
// The search page's own script (main.js) and the region rule it shares with lib/search.php (region.js). Run in node on
// tests/fixtures/fake-dom.js, whose DOMParser builds the tree a browser's does by PHP's own HTML parser
// (tests/fixtures/html-tree.php), so region.js is tested on the very trees lib/search.php judges; a fake fetch serves
// a site's /search/ files.

import crypto from 'node:crypto';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { pathToFileURL } from 'node:url';

const require = createRequire( import.meta.url );
const dom = require( './fixtures/fake-dom.js' );
const SEARCH = path.join( HERE, '../plugin/offprint/search' );
const FIXTURES = path.join( HERE, 'fixtures/search' );
const EXPECTED = JSON.parse( fs.readFileSync( path.join( FIXTURES, 'expected.json' ), 'utf8' ) );
const ORIGIN = 'https://www.example.com';
const MARK = 'offprint-search-result';
const MAIN_TAG = `<script type="module" src="${ ORIGIN }/wp-content/mu-plugins/offprint/search/main.js"></script>`;

const region = () => import( pathToFileURL( path.join( SEARCH, 'region.js' ) ).href );
// A file's bytes as a browser decodes a UTF-8 file (a leading byte order mark is the encoding's, not text).
const decoded = ( bytes ) => new TextDecoder().decode( bytes );
const fixture = ( dir, file ) => decoded( fs.readFileSync( path.join( FIXTURES, dir, file ) ) );
const parse = ( html ) => new dom.FakeDOMParser().parseFromString( html, 'text/html' );

// A node as one string: names with their namespaces, attributes sorted, text and comments quoted. Two equal strings are
// two equal trees.
function ser( node ) {
	if ( Array.isArray( node ) ) {
		return node.map( ser ).join( '' );
	}
	if ( typeof node === 'string' || node instanceof dom.FakeText ) {
		return JSON.stringify( typeof node === 'string' ? node : node.data );
	}
	if ( node instanceof dom.FakeComment ) {
		return `<!--${ JSON.stringify( node.data ) }-->`;
	}
	if ( node instanceof dom.FakeDocument ) {
		return ser( node.childNodes );
	}
	const attrs = node.attributes.map( ( a ) => ` ${ a.namespaceURI || '' }|${ a.name }=${ JSON.stringify( a.value ) }` ).sort().join( '' );
	return `<${ node.namespaceURI }|${ node.localName }${ attrs }>${ ser( node.childNodes ) }</>`;
}

// Every element under NODE, in tree order.
const everyElement = ( node ) => node.childNodes.filter( ( c ) => c instanceof dom.FakeElement ).flatMap( ( c ) => [ c, ...everyElement( c ) ] );

// The element at PATH (element children only) from EL.
function walk( el, pathTo ) {
	for ( const i of pathTo ) {
		el = el.childNodes.filter( ( c ) => c instanceof dom.FakeElement )[ i ];
	}
	return el;
}

const byClass = ( root, c ) => [ root, ...root.querySelectorAll( `.${ c }` ) ].filter( ( e ) => e.classList && e.classList.contains( c ) );
// The post ids of the results under ROOT, in order (each result's offprint-search-result-ID class).
const ids = ( root ) => byClass( root, MARK ).map( ( e ) => Number( e.getAttribute( 'class' ).split( /[\t\n\f\r ]+/ ).find( ( c ) => /^offprint-search-result-[0-9]+$/.test( c ) ).slice( MARK.length + 1 ) ) );

// --- region.js: lib/search.php's rule, on the same fixtures -----------------------------------------------------------

for ( const [ dir, shells ] of Object.entries( EXPECTED.regions ) ) {
	for ( const [ file, want ] of Object.entries( shells ) ) {
		test( `region.js: ${ dir } ${ file }: the region expected.json gives (as lib/search.php finds it)`, async () => {
			const { findRegion } = await region();
			const page = parse( fixture( dir, 'index.html' ) );
			const shell = parse( fixture( dir, file ) );
			const r = findRegion( page, shell, EXPECTED.token );
			if ( want === null ) {
				assert.equal( r, null );
				return;
			}
			assert.deepEqual( r.path, want );
			assert.equal( r.page, walk( page.body, want ) );
			assert.equal( r.shell, walk( shell.body, want ) );
		} );
	}
}

for ( const [ dir, shells ] of Object.entries( EXPECTED.slots ) ) {
	for ( const [ file, want ] of Object.entries( shells ) ) {
		test( `region.js: ${ dir } ${ file }: the token slots outside the region expected.json gives (as lib/search.php finds them)`, async () => {
			const { findRegion } = await region();
			const slots = [];
			findRegion( parse( fixture( dir, 'index.html' ) ), parse( fixture( dir, file ) ), EXPECTED.token, slots );
			assert.deepEqual( slots.map( ( s ) => [ s.path, s.name ] ), want );
		} );
	}
}

test( 'region.js: a frameset page has no body, so no region', async () => {
	const { findRegion } = await region();
	const page = parse( fixture( 'frameset', 'index.html' ) );
	assert.equal( page.body.localName, 'frameset' );
	assert.equal( findRegion( page, parse( fixture( 'frameset', 'shell/form-1.html' ) ) ), null );
	assert.equal( findRegion( parse( fixture( 'block', 'index.html' ) ), page ), null );
} );

// Every pair of a page and its shell in tests/fixtures/search/ (readable or not), and pages made at random from a small
// grammar and changed at random in one place or two: region.js and lib/search.php's offprint_search_region give the
// same path (or none) for every one, on the same parsed trees.
function regionsByPhp( pairs ) {
	const code = `require $argv[1] . '/lib/html.php'; require $argv[1] . '/lib/search.php';
		$out = array();
		foreach (json_decode(stream_get_contents(STDIN), true, 4, JSON_THROW_ON_ERROR) as [$a, $b]) {
			$slots = null;
			$r = offprint_search_region(offprint_html_parse($a), offprint_html_parse($b), $argv[2], $slots);
			$out[] = array(null === $r ? null : $r['path'], array_map(fn ($s) => array($s['path'], $s['name']), $slots));
		}
		echo json_encode($out);`;
	return JSON.parse( execFileSync( 'php', [ '-r', code, path.join( HERE, '..' ), EXPECTED.token ], { input: JSON.stringify( pairs ), maxBuffer: 64 * 1024 * 1024 } ).toString() );
}

function fixturePairs() {
	const pairs = [];
	for ( const dir of fs.readdirSync( FIXTURES ) ) {
		const shellDir = path.join( FIXTURES, dir, 'shell' );
		if ( ! fs.existsSync( path.join( FIXTURES, dir, 'index.html' ) ) || ! fs.existsSync( shellDir ) ) {
			continue;
		}
		for ( const f of fs.readdirSync( shellDir ) ) {
			pairs.push( [ fixture( dir, 'index.html' ), fixture( dir, `shell/${ f }` ) ] );
		}
	}
	return pairs;
}

// mulberry32: the same pages on every run.
function random( seed ) {
	return () => {
		seed = ( seed + 0x6D2B79F5 ) | 0;
		let t = Math.imul( seed ^ ( seed >>> 15 ), 1 | seed );
		t = ( t + Math.imul( t ^ ( t >>> 7 ), 61 | t ) ) ^ t;
		return ( ( t ^ ( t >>> 14 ) ) >>> 0 ) / 4294967296;
	};
}

function randomPairs( n ) {
	const rnd = random( 20261208 );
	const pick = ( list ) => list[ Math.floor( rnd() * list.length ) ];
	// (and token slots: the stand-in words, or none, in an attribute of the five and in one that is not)
	const T = EXPECTED.token;
	const ATTRS = [ '', ' class="a"', ' class="b"', ' id="x"', ' class="a" id="x"', ' id="x" class="a"', ' data-q="1"',
		' title=""', ` title="${ T }"`, ` value="${ T }" alt="${ T }"`, ' value=""', ` class="a" title="${ T }"`, ` data-q="${ T }"`, ` aria-label="${ T }"`,
		// (and numbered ids: WordPress's counter, a prefix of another, a tail that is not digits, lists)
		' id="x1"', ' id="x23"', ' id="y1"', ' id="x1b"', ' for="x1"', ' for="x7"', ' aria-describedby="a1 b2"', ' aria-describedby="a3 b2"',
		' aria-describedby="a3"', ' aria-controls="m9" id="x1"', ' aria-controls="m10" id="x2"' ];
	// a page as a list of nodes: [ name, attrs, kids ] or a string (text) or { c: text } (a comment)
	const node = ( depth ) => {
		const r = rnd();
		if ( r < 0.2 || depth > 3 ) {
			return pick( [ 'a', 'b', ' ', '\n', 'word' ] );
		}
		if ( r < 0.27 ) {
			return { c: pick( [ 'x', 'y' ] ) };
		}
		const name = pick( [ 'div', 'div', 'section', 'p', 'span', 'ul', 'svg', 'main' ] );
		const kids = Array.from( { length: Math.floor( rnd() * 4 ) }, () => node( depth + 1 ) );
		return [ name, pick( ATTRS ), name === 'ul' ? kids.map( ( k ) => [ 'li', '', [ k ] ] ) : kids ];
	};
	const html = ( n ) => typeof n === 'string' ? n : n.c !== undefined ? `<!--${ n.c }-->` : `<${ n[ 0 ] }${ n[ 1 ] }>${ n[ 2 ].map( html ).join( '' ) }</${ n[ 0 ] }>`;
	const copy = ( n ) => typeof n === 'string' || n.c !== undefined ? n : [ n[ 0 ], n[ 1 ], n[ 2 ].map( copy ) ];
	// one change somewhere: a text, an attribute, a name, a child added or taken away
	const change = ( kids ) => {
		const i = Math.floor( rnd() * ( kids.length + 1 ) );
		const at = kids[ i ];
		if ( at && typeof at !== 'string' && at.c === undefined && rnd() < 0.6 ) {
			return change( at[ 2 ] );
		}
		const r = rnd();
		if ( ! at || r < 0.25 ) {
			kids.splice( i, 0, node( 2 ) );
		} else if ( r < 0.45 ) {
			kids.splice( i, 1 );
		} else if ( typeof at === 'string' || at.c !== undefined ) {
			kids[ i ] = pick( [ 'changed', ' ', { c: 'z' } ] );
		} else if ( r < 0.55 ) {
			at[ 1 ] = pick( ATTRS );
		} else if ( r < 0.7 ) {
			// the stand-in words in an attribute the page leaves empty, or doesn't have: a token slot (or, on an element
			// with other attributes, a difference)
			at[ 1 ] = at[ 1 ] === ' value=""' ? ` value="${ T }"` : `${ at[ 1 ] === ' title=""' ? '' : at[ 1 ] } title="${ T }"`;
		} else {
			at[ 0 ] = pick( [ 'article', 'div', 'p' ] );
		}
	};
	const pairs = [];
	for ( let k = 0; k < n; k++ ) {
		const page = Array.from( { length: 1 + Math.floor( rnd() * 4 ) }, () => node( 0 ) );
		const shell = page.map( copy );
		change( shell );
		if ( rnd() < 0.4 ) {
			change( shell );
		}
		if ( rnd() < 0.3 ) {
			// and the stand-in words in an attribute of one element anywhere (a search box outside the results)
			const all = ( kids ) => kids.filter( ( k ) => typeof k !== 'string' && k.c === undefined ).flatMap( ( k ) => [ k, ...all( k[ 2 ] ) ] );
			const els = all( shell );
			if ( els.length > 0 ) {
				const el = pick( els );
				el[ 1 ] = el[ 1 ] === ' value=""' ? ` value="${ T }"` : `${ el[ 1 ] === ' title=""' ? '' : el[ 1 ] } title="${ T }"`;
			}
		}
		const body = ( kids ) => `<!DOCTYPE html><html><head><title>t</title></head><body class="${ pick( [ 'a', 'b' ] ) }">${ kids.map( html ).join( '' ) }</body></html>`;
		pairs.push( [ body( page ), body( shell ) ] );
	}
	return pairs;
}

test( 'region.js: the same region as lib/search.php for every fixture pair and 400 pages changed at random', async () => {
	const { findRegion } = await region();
	const pairs = [ ...fixturePairs(), ...randomPairs( 400 ) ];
	dom.prime( pairs.flat() );
	const php = regionsByPhp( pairs );
	let regions = 0;
	let slotted = 0;
	pairs.forEach( ( [ a, b ], i ) => {
		const slots = [];
		const r = findRegion( parse( a ), parse( b ), EXPECTED.token, slots );
		assert.deepEqual( [ r === null ? null : r.path, slots.map( ( s ) => [ s.path, s.name ] ) ], php[ i ], `pair ${ i }:\n${ a }\n${ b }` );
		regions += r === null ? 0 : 1;
		slotted += slots.length > 0 ? 1 : 0;
	} );
	// control: most differ somewhere, some don't (a change can be undone by the parser), and the paths are of every depth;
	// and some have slots outside their region
	assert.ok( regions > 300 && regions < pairs.length, `${ regions } of ${ pairs.length }` );
	assert.ok( php.some( ( [ p ] ) => p && p.length >= 3 ) && php.some( ( [ p ] ) => p && p.length === 0 ) );
	assert.ok( slotted >= 25, `${ slotted } pairs with slots` );
} );

// lib/search.php's numbered-id cases (tests/php/SearchTest.php), each the same here and there: a footer label's for and
// its box's id numbered by WordPress's one counter for the request are no difference; anything else is one.
const NUMBERED = [
	[ '<div><main>a</main><footer><label for="in-1">S</label><input id="in-1"></footer></div>', '<div><main>b</main><footer><label for="in-3">S</label><input id="in-3"></footer></div>', [ 0, 0 ] ],
	[ '<div><main>a</main><footer><label for="in-9">S</label><input id="in-9"></footer></div>', '<div><main>b</main><footer><label for="in-10">S</label><input id="in-10"></footer></div>', [ 0, 0 ] ],
	[ '<div><main>a</main><p aria-labelledby="t-1 x u-2" aria-controls="m-4">x</p></div>', '<div><main>b</main><p aria-labelledby="t-3 x u-5" aria-controls="m-12">x</p></div>', [ 0, 0 ] ],
	[ '<div><main>a</main><input aria-describedby="h-1"></div>', '<div><main>b</main><input aria-describedby="h-2"></div>', [ 0, 0 ] ],
	[ '<div><main>a</main><footer><label for="in-1">S</label></footer></div>', '<div><main>b</main><footer><label for="field-3">S</label></footer></div>', [ 0 ] ],
	[ '<div><main>a</main><footer><input id="in-1"></footer></div>', '<div><main>b</main><footer><input id="in-1b"></footer></div>', [ 0 ] ],
	[ '<div><main>a</main><footer><input id="in-"></footer></div>', '<div><main>b</main><footer><input id="in-3"></footer></div>', [ 0 ] ],
	[ '<div><main>a</main><footer><input id=""></footer></div>', '<div><main>b</main><footer><input id="3"></footer></div>', [ 0 ] ],
	[ '<div><main>a</main><p aria-labelledby="t-1 u-2">x</p></div>', '<div><main>b</main><p aria-labelledby="t-3">x</p></div>', [ 0 ] ],
	[ '<div><main>a</main><p aria-labelledby="t-1 u-2">x</p></div>', '<div><main>b</main><p aria-labelledby="t-3 v-2">x</p></div>', [ 0 ] ],
	[ '<div><main>a</main><p data-id="t-1">x</p></div>', '<div><main>b</main><p data-id="t-2">x</p></div>', [ 0 ] ],
	[ '<div><main>a</main><input name="t-1"></div>', '<div><main>b</main><input name="t-2"></div>', [ 0 ] ],
	[ '<div><main>a</main><p>x</p></div>', '<div><main>b</main><p id="t-2">x</p></div>', [ 0 ] ],
];

test( 'region.js: a numbered id (WordPress\'s counter) is no difference and no slot; another prefix, a tail that is not digits, or another attribute is one', async () => {
	const { findRegion } = await region();
	const pairs = NUMBERED.map( ( [ a, b ] ) => [ `<body>${ a }</body>`, `<body>${ b }</body>` ] );
	const php = regionsByPhp( pairs );
	NUMBERED.forEach( ( [ , , want ], i ) => {
		const slots = [];
		const r = findRegion( parse( pairs[ i ][ 0 ] ), parse( pairs[ i ][ 1 ] ), EXPECTED.token, slots );
		assert.deepEqual( [ r.path, slots ], [ want, [] ], pairs[ i ].join( '\n' ) );
		assert.deepEqual( php[ i ], [ want, [] ], `lib/search.php: ${ pairs[ i ].join( '\n' ) }` );
	} );
} );

test( 'region.js: elements are equal by namespace and local name, attributes by namespace and qualified name, in any order', async () => {
	const { findRegion } = await region();
	const two = ( a, b ) => findRegion( parse( `<body><div>${ a }</div></body>` ), parse( `<body><div>${ b }</div></body>` ) );
	assert.equal( two( '<p class="a" id="b">x</p>', '<p id="b" class="a">x</p>' ), null );
	assert.deepEqual( two( '<svg><a></a></svg>', '<svg><a/></svg><a></a>' ).path, [ 0 ] );
	// an svg a and an html a are two names
	assert.deepEqual( two( '<svg><a xlink:href="#q"></a></svg>', '<svg><a href="#q"></a></svg>' ).path, [ 0, 0 ] );
	assert.equal( two( '<svg><a xlink:href="#q"></a></svg>', '<svg><a xlink:href="#q"></a></svg>' ), null );
} );

test( 'region.js: locate() finds the region a fixture pair has in a fresh parse of the page (no script changed it), the body for no path, and nothing past the page', async () => {
	const { findRegion, locate } = await region();
	let found = 0;
	for ( const [ a, b ] of fixturePairs() ) {
		const file = parse( a );
		const r = findRegion( file, parse( b ) );
		if ( r === null || ! file.body || file.body.localName !== 'body' ) {
			continue;
		}
		const live = parse( a );
		assert.equal( locate( live.body, file.body, r.path ), walk( live.body, r.path ) );
		found++;
	}
	assert.ok( found > 5, `${ found } pairs` );
	const page = parse( '<body><div class="w"><main>x</main></div></body>' );
	assert.equal( locate( page.body, parse( '<body><p>y</p></body>' ).body, [] ), page.body );
	assert.equal( locate( page.body, page.body, [ 0, 5 ] ), null );
	assert.equal( locate( page.body, page.body, [ 1 ] ), null );
	// a frameset is no body
	const frames = parse( fixture( 'frameset', 'index.html' ) );
	assert.equal( locate( frames.body, page.body, [] ), null );
} );

test( 'region.js: is a plain module: no markup, no selector, no network', () => {
	const js = fs.readFileSync( path.join( SEARCH, 'region.js' ), 'utf8' );
	assert.doesNotMatch( js, /\bimport\b|innerHTML|outerHTML|insertAdjacent|querySelector|getElementsBy|eval\(|Function\(|write\(|fetch\(|new RegExp/ );
} );

// --- main.js on a site ------------------------------------------------------------------------------------------------

let mainRuns = 0;

// A redirect a file answers with: a browser follows it, but in same-origin mode one to another origin is a network
// error before anything is sent there (the Fetch standard's main fetch: "request's mode is same-origin" and the URL's
// origin is not the request's: a network error).
class Redirect {
	constructor( to ) {
		this.to = to;
	}
}

// A site whose files are FILES (path => text, bytes, a Response, a Redirect, a function of the request, or an Error),
// and a visit to PATHNAME + QUERY with LIVE as the page (by default a parse of FILES['/search/']). main.js is run as a
// browser runs it, its module anew; what it fetched, and the page, are given to BODY, with the site still there (a
// press of the button fetches more).
async function visit( { files, pathname = '/search/', query = '', live = null }, body ) {
	const fetched = [];
	const wrong = [];
	const saved = { location: globalThis.location, fetch: globalThis.fetch };
	const doc = live || parse( typeof files[ '/search/' ] === 'string' ? files[ '/search/' ] : '<!DOCTYPE html><title>x</title><body><p>page</p></body>' );
	doc.location = null;
	const undo = dom.install( doc );
	globalThis.location = { pathname, search: query, origin: ORIGIN, href: ORIGIN + pathname + query };
	globalThis.fetch = async ( url, init ) => {
		fetched.push( String( url ) );
		// every request of the script's: same-origin mode, and no Referer (the page's address holds the words)
		if ( ! init || init.mode !== 'same-origin' || init.referrerPolicy !== 'no-referrer' ) {
			wrong.push( String( url ) );
		}
		let u = new URL( String( url ) );
		let answer = u.origin === ORIGIN ? files[ u.pathname ] : undefined;
		for ( let hops = 0; answer instanceof Redirect && hops < 5; hops++ ) {
			u = new URL( answer.to, u );
			if ( u.origin !== ORIGIN && init && init.mode === 'same-origin' ) {
				throw new TypeError( 'Failed to fetch' );
			}
			fetched.push( u.href );
			answer = u.origin === ORIGIN ? files[ u.pathname ] : undefined;
		}
		const got = typeof answer === 'function' ? answer( u, init ) : answer;
		if ( got instanceof Error ) {
			throw got;
		}
		if ( got instanceof Response ) {
			return got;
		}
		return got === undefined ? new Response( 'Not found', { status: 404 } ) : new Response( got, { status: 200 } );
	};
	try {
		await import( pathToFileURL( path.join( SEARCH, 'main.js' ) ).href + `?run=${ ++mainRuns }` );
		await body( { doc, fetched } );
		assert.deepEqual( wrong, [], 'every fetch in same-origin mode with no referrer' );
	} finally {
		undo();
		globalThis.location = saved.location;
		globalThis.fetch = saved.fetch;
	}
}

// Waits for WHAT to be true (a press of the button fetches and parses before it adds anything).
async function until( what ) {
	for ( let i = 0; i < 1000; i++ ) {
		if ( what() ) {
			return;
		}
		await new Promise( ( r ) => setTimeout( r, 2 ) );
	}
	throw new Error( 'never happened' );
}

// English's table (the fixtures' probe.json): 0 none, 1 count-1, every other count form-1.
const ENGLISH = { table: [ 'none', 'count-1', ...Array( 198 ).fill( 'form-1' ) ], numbers: { 'form-1': 987654321 }, thousands: ',' };
// A language of three forms (Russian's rule): 1, 21, 101 one form; 2-4, 22-24 another; 0, 5-20, 11-14, 25-30 the third.
// Every form is reached by a count in 100..199, so every count but 0 has a form's shell.
const russian = ( n ) => n % 10 === 1 && n % 100 !== 11 ? 0 : n % 10 >= 2 && n % 10 <= 4 && ( n % 100 < 10 || n % 100 >= 20 ) ? 1 : 2;
const THREE = {
	table: [ 'none', ...Array.from( { length: 199 }, ( _, i ) => `form-${ russian( i + 1 ) }` ) ],
	numbers: { 'form-0': 987654321, 'form-1': 987654322, 'form-2': 987654325 },
	thousands: ' ',
};

// The index of N posts that "apple" finds, newest first, then OTHER that it doesn't; twenty a batch, as WordPress's
// date order puts them.
function makeIndex( n, { token = 'feedfacefeedfacefeedface', plural = ENGLISH, pageSize = 10, other = 3, content = () => '' } = {} ) {
	const posts = [];
	const total = n + other;
	for ( let i = 0; i < total; i++ ) {
		const id = 1000 + i;
		const at = new Date( Date.UTC( 2026, 0, 1 ) + ( total - i ) * 60000 ).toISOString().slice( 0, 19 );
		posts.push( { id, url: `/p${ id }/`, title: i < n ? `Apple ${ i }` : `Pear ${ i }`, excerpt: '', content: content( i ), date: at, batch: Math.floor( i / 20 ) + 1 } );
	}
	return { v: 1, token, numbers: plural.numbers, thousands: plural.thousands, table: plural.table, pageSize, stopwords: [], posts };
}

const group = ( n, sep ) => String( n ).replace( /\B(?=(\d{3})+(?!\d))/g, sep );
const piece = ( id, tag = 'li', inside = '' ) => `<${ tag } class="post ${ MARK } ${ MARK }-${ id }"><a href="/p${ id }/">Post ${ id }</a>${ inside }</${ tag }>`;

// The test theme's search page: the form in the region with the words in its box, the count printed plain and grouped,
// a stand-in number in a longer number (never the count's), and the token in an address (no word goes there).
function themePage( { title = 'Search &#8211; Example', bodyClass = 'search', main, head = '' } ) {
	return `<!DOCTYPE html>
<html lang="en"><head><meta charset="UTF-8"><title>${ title }</title>
<link rel="stylesheet" href="/wp-content/themes/t/style.css">${ head }
</head>
<body class="${ bodyClass }">
<div class="site"><header><nav><a href="/">Home</a></nav></header><main class="site-main">${ main }</main><footer><p>Example site</p></footer></div>
${ MAIN_TAG }
</body></html>`;
}
// LIST: the results' parent, a ul of li (as core's post template) or a div of article; INSIDE: what each batch's result
// holds besides its link; REGION: more of the results shells' region.
function themeSite( index, { batches = true, more = true, shellHead = '', batchHead = () => '', list = 'ul', inside = '', region = '' } = {} ) {
	const t = index.token;
	const tag = list === 'ul' ? 'li' : 'article';
	const form = ( v ) => `<form role="search" method="get" action="/search/"><input type="search" name="s" value="${ v }" placeholder="Search"></form>`;
	const files = {
		'/search/': themePage( { main: `${ form( '' ) }<h1>Search</h1>` } ),
		'/search/index.json': JSON.stringify( index ),
		'/search/shell/none.html': themePage( { title: `Nothing for &#8220;${ t }&#8221;`, bodyClass: 'search search-no-results', head: shellHead,
			main: `${ form( t ) }<h1>Nothing found for &#8220;${ t }&#8221;</h1><a class="feed" href="/search/${ t }/feed/">feed</a>` } ),
	};
	for ( const name of new Set( index.table ) ) {
		if ( name === 'none' ) {
			continue;
		}
		const n = name.startsWith( 'count-' ) ? Number( name.slice( 6 ) ) : index.numbers[ name ];
		files[ `/search/shell/${ name }.html` ] = themePage( {
			title: `${ n } results for &#8220;${ t }&#8221;`, bodyClass: 'search search-results', head: shellHead,
			main: `${ form( t ) }<h1>Results for &#8220;${ t }&#8221;</h1><p class="count">${ group( n, index.thousands ) } results</p>`
				+ `<p class="plain">${ n } found</p><p class="decoy">${ n }0, 1${ n }, ${ n }${ index.thousands }5 stay</p>`
				+ `<a class="feed" href="${ t }">feed</a><${ list } class="results">${ piece( 1, tag ) }\n${ piece( 2, tag ) }</${ list }><p class="after">after</p>${ region }`,
		} );
	}
	if ( batches ) {
		const count = Math.max( 0, ...index.posts.map( ( p ) => p.batch ) );
		for ( let b = 1; b <= count; b++ ) {
			const these = index.posts.filter( ( p ) => p.batch === b );
			files[ `/search/batch/${ b }.html` ] = themePage( { bodyClass: 'search search-results', head: batchHead( b ),
				main: `<${ list } class="results">${ these.map( ( p ) => piece( p.id, tag, inside ) ).join( '\n' ) }</${ list }>` } );
		}
	}
	if ( more ) {
		files[ '/search/more.html' ] = '<div class="wp-block-buttons"><div class="wp-block-button"><button type="button" class="wp-block-button__link wp-element-button">Show more results</button></div></div>\n';
	}
	return files;
}

const shown = ( doc ) => {
	const list = doc.body.querySelector( 'ul.results' ) || doc.body.querySelector( '.results' );
	return list ? ids( list ) : [];
};
const text = ( doc, selector ) => ( doc.body.querySelector( selector ) || { textContent: null } ).textContent;
const unchanged = ( doc ) => ( { tree: ser( doc ), title: doc.title } );
const shellOf = ( fetched ) => fetched.filter( ( u ) => u.includes( '/search/shell/' ) ).map( ( u ) => new URL( u ).pathname.slice( 14, -5 ) );

// Each readable theme fixture: the page swapped to each kind of shell, exactly as the shell is with the words and the
// count in, the results in place of the stand-ins, and nothing else of the page changed.
const READABLE = Object.entries( EXPECTED.readable ).filter( ( [ , on ] ) => on ).map( ( [ dir ] ) => dir );
for ( const dir of READABLE ) {
	const probe = JSON.parse( fs.readFileSync( path.join( FIXTURES, dir, 'probe.json' ), 'utf8' ) );
	const index = {
		v: 1, token: probe.token, numbers: probe.numbers, thousands: probe.thousands, table: probe.table, pageSize: 10, stopwords: [],
		posts: [
			{ id: 12, url: '/post-12/', title: 'apple one', excerpt: '', content: '', date: '2026-12-02T10:00:00', batch: 1 },
			{ id: 7, url: '/post-7/', title: 'apple two', excerpt: '', content: '', date: '2026-12-01T10:00:00', batch: 1 },
			{ id: 3, url: '/post-3/', title: 'pear', excerpt: '', content: '', date: '2026-11-30T10:00:00', batch: 1 },
		],
	};
	const raw = ( f ) => fs.readFileSync( path.join( FIXTURES, dir, f ) );
	const files = {
		'/search/': raw( 'index.html' ),
		'/search/index.json': JSON.stringify( index ),
		'/search/batch/1.html': raw( 'shell/form-1.html' ),
	};
	for ( const f of fs.readdirSync( path.join( FIXTURES, dir, 'shell' ) ) ) {
		files[ `/search/shell/${ f }` ] = raw( `shell/${ f }` );
	}
	for ( const [ words, shell, keep ] of [ [ 'apple', 'form-1', [ 12, 7 ] ], [ 'one', 'count-1', [ 12 ] ], [ 'zzz', 'none', [] ] ] ) {
		test( `main.js: ${ dir }: "${ words }" shows shell/${ shell }.html with its results in, the page as the shell is`, async () => {
			// (numbered ids outside the region are the live page's own: the page keeps its pair, WordPress's counter's)
			let want = fixture( dir, `shell/${ shell }.html` ).replaceAll( probe.token, words )
				.replace( /(wp-block-search__input-(?:hint-)?)3"/g, '$11"' );
			if ( shell.startsWith( 'form-' ) ) {
				want = want.replaceAll( String( probe.numbers[ shell ] ), String( keep.length ) );
			}
			const expected = parse( want );
			for ( const e of byClass( expected.body, MARK ) ) {
				if ( ! keep.some( ( id ) => e.classList.contains( `${ MARK }-${ id }` ) ) ) {
					e.remove();
				}
			}
			const live = parse( fixture( dir, 'index.html' ) );
			const outside = ser( live.head );
			await visit( { files, query: `?s=${ words }`, live }, async ( { doc, fetched } ) => {
				assert.deepEqual( shellOf( fetched ), [ shell ] );
				assert.equal( ser( doc.body.childNodes ), ser( expected.body.childNodes ), 'the body as the shell is' );
				assert.equal( doc.body.getAttribute( 'class' ), expected.body.getAttribute( 'class' ), "the body's class, the shell's" );
				assert.equal( doc.title, expected.title );
				assert.ok( ! doc.title.includes( probe.token ) );
				assert.deepEqual( ids( doc.body ), keep );
				// the head is the page's but for the title (and styles: the fixtures' are the page's own)
				assert.equal( ser( doc.head ).replace( /<[^>]*\|title>.*?<\/>/, '' ), outside.replace( /<[^>]*\|title>.*?<\/>/, '' ) );
			} );
		} );
	}
}

test( 'main.js: the region is swapped where the live page has it, and what is outside it is the very same nodes', async () => {
	const index = makeIndex( 2 );
	const files = themeSite( index );
	const live = parse( files[ '/search/' ] );
	const nav = live.body.querySelector( 'nav' );
	const footer = live.body.querySelector( 'footer' );
	const oldMain = live.body.querySelector( 'main' );
	await visit( { files, query: '?s=apple', live }, async ( { doc } ) => {
		assert.equal( doc.body.querySelector( 'nav' ), nav, "a menu outside the region is the page's own, untouched" );
		assert.equal( doc.body.querySelector( 'footer' ), footer );
		assert.notEqual( doc.body.querySelector( 'main' ), oldMain );
		assert.equal( oldMain.parentNode, null );
		assert.ok( doc.body.querySelector( 'main' ).imported, 'imported, never parsed from markup into the page' );
		assert.deepEqual( shown( doc ), [ 1000, 1001 ] );
	} );
} );

test( 'main.js: the words <img src=x onerror=alert(1)> are text, in the heading, the box and the title, and no element', async () => {
	const words = '<img src=x onerror=alert(1)>';
	const index = makeIndex( 2 );
	await visit( { files: themeSite( index ), query: `?s=${ encodeURIComponent( words ) }` }, async ( { doc } ) => {
		assert.equal( text( doc, 'h1' ), `Nothing found for “${ words }”` );
		assert.equal( doc.body.querySelector( 'input' ).getAttribute( 'value' ), words );
		assert.equal( doc.title, `Nothing for “${ words }”` );
		assert.equal( doc.body.querySelectorAll( 'img' ).length, 0 );
		assert.ok( everyElement( doc ).every( ( e ) => e.attributes.every( ( a ) => ! a.name.startsWith( 'on' ) ) ) );
	} );
} );

test( 'main.js: the token in the search box becomes the words, in results too, and an address keeps the token', async () => {
	// every term of the words is in the three posts' content (a term of one letter is dropped, as WordPress drops it)
	const index = makeIndex( 3, { content: ( i ) => i < 3 ? 'quoted & 50% \\ é' : '' } );
	const words = 'apple "quoted" & 50% \\ é';
	await visit( { files: themeSite( index ), query: `?s=${ encodeURIComponent( words ) }` }, async ( { doc } ) => {
		const box = doc.body.querySelector( 'input' );
		assert.equal( box.getAttribute( 'value' ), words );
		assert.equal( box.getAttribute( 'placeholder' ), 'Search' );
		assert.equal( text( doc, 'h1' ), `Results for “${ words }”` );
		// an attribute that only holds the token, or is an address, never gets the words: it could be a request
		assert.equal( doc.body.querySelector( 'a.feed' ).getAttribute( 'href' ), index.token );
	} );
	await visit( { files: themeSite( index ), query: '?s=zzz' }, async ( { doc } ) => {
		assert.equal( doc.body.querySelector( 'a.feed' ).getAttribute( 'href' ), `/search/${ index.token }/feed/` );
	} );
} );

test( 'main.js: the words never go into a style\'s or a script\'s text in the region (code, not words)', async () => {
	const index = makeIndex( 2 );
	const files = themeSite( index );
	const t = index.token;
	files[ '/search/shell/form-1.html' ] = files[ '/search/shell/form-1.html' ].replace( '<p class="after">after</p>',
		`<style>.q::after{content:"${ t }"}</style><script type="application/json">{"q":"${ t }"}</script><svg><style>.r{}/*${ t }*/</style></svg><p class="after">${ t }</p>` );
	await visit( { files, query: '?s=apple' }, async ( { doc } ) => {
		const styles = doc.body.querySelectorAll( 'style' ).filter( ( e ) => e.namespaceURI === dom.XHTML );
		assert.equal( styles.length, 1 );
		assert.equal( styles[ 0 ].textContent, `.q::after{content:"${ t }"}` );
		assert.equal( doc.body.querySelector( 'script[type="application/json"]' ).textContent, `{"q":"${ t }"}` );
		const svgStyle = everyElement( doc.body ).find( ( e ) => e.localName === 'style' && e.namespaceURI === 'http://www.w3.org/2000/svg' );
		assert.equal( svgStyle.textContent, `.r{}/*${ t }*/` );
		assert.equal( text( doc, '.after' ), 'apple', 'control: the text beside them has the words' );
	} );
} );

test( 'main.js: the last s in the address is the words, as PHP reads a query; + is a space', async () => {
	const index = makeIndex( 2 );
	await visit( { files: themeSite( index ), query: '?s=zzz&s=apple+0' }, async ( { doc } ) => {
		assert.equal( doc.body.querySelector( 'input' ).getAttribute( 'value' ), 'apple 0' );
		assert.deepEqual( shown( doc ), [ 1000 ] );
	} );
} );

test( 'main.js: the search is matched as typed, line breaks and all (match.js measures its 1600 bytes first, as WordPress does); the words shown have none', async () => {
	const index = makeIndex( 2 );
	// 5 + 1596 bytes: over 1600 as typed, so WordPress's search is the empty one, which finds every post
	await visit( { files: themeSite( index ), query: `?s=${ encodeURIComponent( 'apple' + '\r\n'.repeat( 798 ) ) }` }, async ( { doc } ) => {
		assert.deepEqual( shown( doc ), [ 1000, 1001, 1002, 1003, 1004 ] );
		assert.equal( doc.body.querySelector( 'input' ).getAttribute( 'value' ), 'apple' );
	} );
	// control: 1599 bytes as typed is a search for apple
	await visit( { files: themeSite( index ), query: `?s=${ encodeURIComponent( 'apple' + '\r\n'.repeat( 797 ) ) }` }, async ( { doc } ) => {
		assert.deepEqual( shown( doc ), [ 1000, 1001 ] );
		assert.equal( doc.body.querySelector( 'input' ).getAttribute( 'value' ), 'apple' );
	} );
} );

test( 'main.js: the words are put in once: words that hold the token or the stand-in number are left as typed', async () => {
	const index = makeIndex( 2, { content: ( i ) => i < 2 ? 'apple 987654321 feedfacefeedfacefeedface' : '' } );
	const words = 'apple 987654321 feedfacefeedfacefeedface';
	await visit( { files: themeSite( index ), query: `?s=${ encodeURIComponent( words ) }` }, async ( { doc } ) => {
		assert.equal( text( doc, 'h1' ), `Results for “${ words }”` );
		assert.equal( doc.body.querySelector( 'input' ).getAttribute( 'value' ), words );
		assert.equal( text( doc, '.plain' ), '2 found' );
		assert.equal( doc.title, `2 results for “${ words }”` );
	} );
} );

// The count and the shell: English's table and one of three forms.
const COUNTS = [ 0, 1, 2, 5, 21, 111, 250 ];
for ( const [ name, plural, want ] of [
	[ 'English', ENGLISH, [ 'none', 'count-1', 'form-1', 'form-1', 'form-1', 'form-1', 'form-1' ] ],
	[ 'three forms', THREE, [ 'none', 'form-0', 'form-1', 'form-2', 'form-0', 'form-2', 'form-2' ] ],
] ) {
	COUNTS.forEach( ( n, k ) => {
		test( `main.js: ${ name }: ${ n } found shows shell/${ want[ k ] }.html, the count, and the first page of results`, async () => {
			const index = makeIndex( n, { plural } );
			await visit( { files: themeSite( index ), query: '?s=apple' }, async ( { doc, fetched } ) => {
				assert.deepEqual( shellOf( fetched ), [ want[ k ] ] );
				if ( n === 0 ) {
					assert.equal( text( doc, 'h1' ), 'Nothing found for “apple”' );
					assert.equal( doc.body.querySelector( 'ul.results' ), null );
					return;
				}
				assert.equal( text( doc, '.count' ), `${ group( n, plural.thousands ) } results` );
				assert.equal( text( doc, '.plain' ), `${ n } found` );
				assert.equal( doc.title, `${ n } results for “apple”` );
				assert.deepEqual( shown( doc ), Array.from( { length: Math.min( n, 10 ) }, ( _, i ) => 1000 + i ) );
				assert.equal( doc.body.querySelectorAll( 'button' ).length, n > 10 ? 1 : 0 );
				assert.equal( doc.body.getAttribute( 'class' ), 'search search-results' );
			} );
		} );
	} );
}

test( 'main.js: 250 is read as 100 + 250 % 100 in the table, and a count past it as its last two digits say', async () => {
	// a table whose entries 150 and 101 are a form of their own, so the index taken shows
	const numbers = { 'form-1': 987654321, 'form-7': 987654307 };
	const table = [ 'none', 'count-1', ...Array( 198 ).fill( 'form-1' ) ];
	table[ 150 ] = 'form-7';
	await visit( { files: themeSite( makeIndex( 250, { plural: { table, numbers, thousands: ',' } } ) ), query: '?s=apple' }, async ( { fetched, doc } ) => {
		assert.deepEqual( shellOf( fetched ), [ 'form-7' ] );
		assert.equal( text( doc, '.count' ), '250 results' );
	} );
	await visit( { files: themeSite( makeIndex( 150, { plural: { table, numbers, thousands: ',' } } ) ), query: '?s=apple' }, async ( { fetched } ) => {
		assert.deepEqual( shellOf( fetched ), [ 'form-7' ] );
	} );
} );

test( 'main.js: thousands are grouped where the shell grouped them, with the site\'s separator, and plain where plain', async () => {
	for ( const [ sep, n ] of [ [ ',', 1234 ], [ ' ', 1234 ], [ '.', 12345 ], [ '', 4321 ] ] ) {
		const plural = { ...ENGLISH, thousands: sep };
		const index = makeIndex( n, { plural, other: 0 } );
		await visit( { files: themeSite( index ), query: '?s=apple' }, async ( { doc } ) => {
			assert.equal( text( doc, '.count' ), `${ group( n, sep ) } results` );
			assert.equal( text( doc, '.plain' ), `${ n } found` );
			// the stand-in inside a longer number is no count
			assert.equal( text( doc, '.decoy' ), `9876543210, 1987654321, 987654321${ sep }5 stay` );
		} );
	}
} );

// after the list when the results are a ul's or an ol's items (a div is no list item), else right after the last
// result; each press puts the next results right after the last one shown, in the list.
for ( const list of [ 'ul', 'ol', 'div' ] ) {
	test( `main.js: results in a ${ list }: the button goes ${ list === 'div' ? 'right after the last result' : 'after the list' }, and each press adds the next page until all are shown`, async () => {
		const index = makeIndex( 45, { pageSize: 10 } );
		const files = themeSite( index, { list } );
		await visit( { files, query: '?s=apple' }, async ( { doc, fetched } ) => {
			const results = doc.body.querySelector( '.results' );
			assert.equal( results.localName, list );
			const buttons = () => doc.body.querySelectorAll( 'button' );
			assert.deepEqual( shown( doc ), Array.from( { length: 10 }, ( _, i ) => 1000 + i ) );
			assert.equal( buttons().length, 1 );
			assert.equal( buttons()[ 0 ].textContent, 'Show more results' );
			const after = ( el ) => {
				const kids = el.parentNode.childNodes.filter( ( c ) => c instanceof dom.FakeElement );
				return kids[ kids.indexOf( el ) + 1 ];
			};
			const last = () => byClass( results, MARK ).pop();
			const where = () => ( list === 'div' ? after( last() ) : after( results ) );
			assert.ok( where().classList.contains( 'wp-block-buttons' ) );
			// every child of the list is a result: the button is never one of its items
			assert.ok( list === 'div' || results.childNodes.filter( ( c ) => c instanceof dom.FakeElement ).every( ( c ) => c.classList.contains( MARK ) ) );
			assert.deepEqual( fetched.filter( ( u ) => u.includes( '/batch/' ) ), [ `${ ORIGIN }/search/batch/1.html` ] );
			for ( const total of [ 20, 30, 40, 45 ] ) {
				dom.fire( buttons()[ 0 ], 'click' );
				await until( () => shown( doc ).length === total );
				assert.deepEqual( shown( doc ), Array.from( { length: total }, ( _, i ) => 1000 + i ) );
				assert.ok( byClass( results, MARK ).every( ( r ) => r.parentNode === results ), 'all in the list' );
				if ( total < 45 ) {
					assert.ok( where().classList.contains( 'wp-block-buttons' ) );
				}
			}
			assert.equal( buttons().length, 0, 'gone once all are shown' );
			// each batch fetched once, and only those needed
			assert.deepEqual( fetched.filter( ( u ) => u.includes( '/batch/' ) ), [ 1, 2, 3 ].map( ( b ) => `${ ORIGIN }/search/batch/${ b }.html` ) );
		} );
	} );
}

// Where the Show more button goes, where the region is the list itself: the empty page prints the same empty list, the shells fill it. The list
// has no parent until it is swapped in, so the button goes in beside it then.
for ( const list of [ 'ul', 'ol' ] ) {
	test( `main.js: a region that is the results' ${ list } itself: one button, right after the list, and pressing it pages to the end`, async () => {
		const index = makeIndex( 45, { pageSize: 10 } );
		const files = themeSite( index, { list } );
		const page = ( items ) => themePage( { main: `<h1>Results</h1><${ list } class="results">${ items }</${ list }>` } );
		files[ '/search/' ] = page( '' );
		files[ '/search/shell/none.html' ] = page( '' );
		files[ '/search/shell/form-1.html' ] = page( `${ piece( 1 ) }${ piece( 2 ) }` );
		files[ '/search/shell/count-1.html' ] = files[ '/search/shell/form-1.html' ];
		const { findRegion } = await region();
		const r = findRegion( parse( files[ '/search/' ] ), parse( files[ '/search/shell/form-1.html' ] ) );
		assert.equal( r.shell.localName, list, 'control: the region is the list' );
		await visit( { files, query: '?s=apple' }, async ( { doc } ) => {
			const results = doc.body.querySelector( '.results' );
			const buttons = () => doc.body.querySelectorAll( 'button' );
			assert.equal( buttons().length, 1 );
			const kids = results.parentNode.childNodes.filter( ( c ) => c instanceof dom.FakeElement );
			assert.ok( kids[ kids.indexOf( results ) + 1 ].classList.contains( 'wp-block-buttons' ), 'right after the list' );
			for ( const total of [ 20, 30, 40, 45 ] ) {
				dom.fire( buttons()[ 0 ], 'click' );
				await until( () => shown( doc ).length === total );
				assert.deepEqual( shown( doc ), Array.from( { length: total }, ( _, i ) => 1000 + i ) );
			}
			assert.equal( buttons().length, 0 );
		} );
	} );
}

test( 'main.js: a press once a theme\'s script took the button or the last result away adds nothing', async () => {
	for ( const take of [ ( doc ) => doc.body.querySelector( '.wp-block-buttons' ).remove(), ( doc ) => byClass( doc.body, MARK ).pop().remove() ] ) {
		const index = makeIndex( 45, { pageSize: 10 } );
		await visit( { files: themeSite( index ), query: '?s=apple' }, async ( { doc, fetched } ) => {
			const button = doc.body.querySelector( 'button' );
			take( doc );
			const before = ser( doc );
			dom.fire( button, 'click' );
			await new Promise( ( r ) => setTimeout( r, 100 ) );
			assert.equal( ser( doc ), before );
			void fetched;
		} );
	}
} );

test( 'main.js: a press while one is being added adds one page, not two', async () => {
	const index = makeIndex( 45, { pageSize: 10 } );
	await visit( { files: themeSite( index ), query: '?s=apple' }, async ( { doc } ) => {
		const button = doc.body.querySelector( 'button' );
		dom.fire( button, 'click' );
		dom.fire( button, 'click' );
		await until( () => shown( doc ).length === 20 );
		await new Promise( ( r ) => setTimeout( r, 50 ) );
		assert.equal( shown( doc ).length, 20 );
	} );
} );

test( 'main.js: the shell\'s and the batches\' stylesheets and styles not on the page are added to its head, of this origin only, before the page\'s own', async () => {
	const index = makeIndex( 25, { pageSize: 30 } );
	const files = themeSite( index, {
		shellHead: '<style>.shell{}</style><link rel="stylesheet" href="/wp-content/themes/t/style.css">',
		batchHead: ( b ) => `<link rel="stylesheet" media="print" href="/wp-includes/blocks/b${ b }.css"><link rel="stylesheet" href="https://cdn.example.net/x.css">`
			+ '<link rel="alternate stylesheet" href="/alt.css"><link rel="preload" href="/p.css"><style>.shell{}</style><style>.batch{}</style>',
	} );
	const live = parse( files[ '/search/' ] );
	await visit( { files, query: '?s=apple', live }, async ( { doc } ) => {
		// in their own order, before the page's own stylesheet, so the theme's rules keep winning as WordPress prints them
		const styles = doc.head.childNodes.filter( ( e ) => e instanceof dom.FakeElement && ( e.localName === 'link' || e.localName === 'style' ) )
			.map( ( e ) => e.localName === 'style' ? [ 'style', e.textContent ] : [ e.getAttribute( 'href' ), e.getAttribute( 'rel' ), e.getAttribute( 'media' ) ] );
		assert.deepEqual( styles, [
			[ 'style', '.shell{}' ],
			[ `${ ORIGIN }/wp-includes/blocks/b1.css`, 'stylesheet', 'print' ],
			[ 'style', '.batch{}' ],
			[ `${ ORIGIN }/wp-includes/blocks/b2.css`, 'stylesheet', 'print' ],
			[ '/wp-content/themes/t/style.css', 'stylesheet', null ],
		] );
		// made by the script, with no attribute of the file's but the address and the media
		assert.ok( doc.head.querySelectorAll( 'link, style' ).slice( 0, -1 ).every( ( e ) => e.attributes.every( ( a ) => [ 'rel', 'href', 'media' ].includes( a.name ) ) ) );
	} );
} );

test( 'main.js: a page whose head has no stylesheet or style gets the added ones at its end', async () => {
	const index = makeIndex( 2 );
	const files = themeSite( index, { shellHead: '<style>.shell{}</style>' } );
	files[ '/search/' ] = files[ '/search/' ].replace( '<link rel="stylesheet" href="/wp-content/themes/t/style.css">', '' );
	await visit( { files, query: '?s=apple' }, async ( { doc } ) => {
		const kids = doc.head.childNodes.filter( ( e ) => e instanceof dom.FakeElement );
		assert.equal( kids[ kids.length - 1 ].textContent, '.shell{}' );
	} );
} );

// a noscript's content is live only for a browser that runs no script. DOMParser (scripting disabled) holds it as
// elements; in the live page (scripting on) the same noscript holds text. Nothing in one is copied or imported live.
test( 'main.js: nothing inside a noscript of a shell, a batch or the button is added to the page as an element or a style', async () => {
	const index = makeIndex( 25, { pageSize: 10 } );
	const ns = ( k ) => `<noscript><img src="/${ k }.png"><link rel="stylesheet" href="/${ k }.css"><style>.${ k }{}</style></noscript>`;
	const files = themeSite( index, {
		shellHead: '<noscript><style>.lazyload{display:none}</style><link rel="stylesheet" href="/lazy.css"></noscript>',
		batchHead: () => '<noscript><style>.batchlazy{display:none}</style></noscript>',
		inside: ns( 'piece' ),
		region: ns( 'region' ),
	} );
	files[ '/search/more.html' ] = files[ '/search/more.html' ].replace( '</button>', `</button>${ ns( 'more' ) }` );
	await visit( { files, query: '?s=apple' }, async ( { doc } ) => {
		assert.equal( shown( doc ).length, 10, 'control: swapped' );
		assert.equal( doc.body.querySelectorAll( 'button' ).length, 1, 'control: the button is there' );
		assert.equal( everyElement( doc.body ).filter( ( e ) => e.localName === 'noscript' && e.imported ).length, 0, 'no noscript imported' );
		for ( const k of [ 'piece', 'region', 'more' ] ) {
			assert.equal( doc.body.querySelectorAll( 'img' ).filter( ( i ) => i.getAttribute( 'src' ) === `/${ k }.png` ).length, 0, k );
		}
		assert.equal( everyElement( doc.body ).filter( ( e ) => e.imported && ( e.localName === 'link' || e.localName === 'style' ) ).length, 0 );
		const css = doc.head.querySelectorAll( 'style, link' ).map( ( e ) => e.textContent + ( e.getAttribute( 'href' ) || '' ) ).join( ' ' );
		assert.ok( ! css.includes( 'lazy' ), css );
	} );
} );

test( 'main.js: a style in a noscript of the live page is no style the page has', async () => {
	const index = makeIndex( 2 );
	const files = themeSite( index, { shellHead: '<style>.q{}</style>' } );
	files[ '/search/' ] = files[ '/search/' ].replace( '</head>', '<noscript><style>.q{}</style></noscript></head>' );
	await visit( { files, query: '?s=apple' }, async ( { doc } ) => {
		const live = doc.head.childNodes.filter( ( e ) => e instanceof dom.FakeElement && e.localName === 'style' );
		assert.deepEqual( live.map( ( e ) => e.textContent ), [ '.q{}' ] );
	} );
} );

test( 'main.js: a redirect to another origin is a network error: nothing is asked of it, and the page stays', async () => {
	const files = themeSite( makeIndex( 2 ) );
	files[ '/search/shell/form-1.html' ] = new Redirect( 'https://other.example.net/search/shell/form-1.html' );
	files[ '/search/batch/1.html' ] = new Redirect( '/search/batch/1/' );
	const live = parse( files[ '/search/' ] );
	const before = unchanged( live );
	await visit( { files, query: '?s=apple', live }, async ( { doc, fetched } ) => {
		assert.ok( fetched.every( ( u ) => new URL( u ).origin === ORIGIN ), fetched.join( ' ' ) );
		assert.deepEqual( unchanged( doc ), before );
	} );
} );

test( 'main.js: control: a redirect within /search/ of this origin is followed (a host that drops .html)', async () => {
	const files = themeSite( makeIndex( 2 ) );
	const body = files[ '/search/batch/1.html' ];
	files[ '/search/batch/1.html' ] = new Redirect( '/search/batch/1' );
	files[ '/search/batch/1' ] = () => {
		const r = new Response( body );
		Object.defineProperty( r, 'url', { value: `${ ORIGIN }/search/batch/1` } );
		return r;
	};
	await visit( { files, query: '?s=apple' }, async ( { doc } ) => {
		assert.deepEqual( shown( doc ), [ 1000, 1001 ] );
	} );
} );

test( 'main.js: the words go only into an attribute of no namespace: one of a namespace keeps the token', async () => {
	const index = makeIndex( 2 );
	const files = themeSite( index, { region: '<span class="ns-title" title="TOKEN">x</span>'.replace( 'TOKEN', index.token ) } );
	const parseFromString = dom.FakeDOMParser.prototype.parseFromString;
	// no HTML parse gives an attribute named title a namespace, but a document can hold one: the script never reads a
	// name alone
	dom.FakeDOMParser.prototype.parseFromString = function ( ...args ) {
		const doc = parseFromString.apply( this, args );
		for ( const e of everyElement( doc ) ) {
			if ( e.getAttribute( 'class' ) === 'ns-title' ) {
				e.attrs.set( 'title', { namespaceURI: 'urn:example', value: e.getAttribute( 'title' ) } );
			}
		}
		return doc;
	};
	try {
		await visit( { files, query: '?s=apple' }, async ( { doc } ) => {
			assert.equal( doc.body.querySelector( '.ns-title' ).getAttribute( 'title' ), index.token );
			assert.equal( doc.body.querySelector( 'input' ).getAttribute( 'value' ), 'apple', 'control' );
		} );
	} finally {
		dom.FakeDOMParser.prototype.parseFromString = parseFromString;
	}
} );

test( 'main.js: a none shell the same as the page, on a live page whose body is a frameset: the page stays, title too', async () => {
	const index = makeIndex( 2 );
	const files = themeSite( index );
	files[ '/search/shell/none.html' ] = files[ '/search/' ].replace( '<title>Search &#8211; Example</title>', `<title>Nothing for ${ index.token }</title>` );
	const live = parse( '<!DOCTYPE html><html><head><title>Search</title></head><frameset><frame src="/a/"></frameset></html>' );
	const before = unchanged( live );
	await visit( { files, query: '?s=zzz', live }, async ( { doc } ) => {
		assert.deepEqual( unchanged( doc ), before );
	} );
} );

test( 'main.js: fetches only its own files under /search/ of this origin, never with the words', async () => {
	const index = makeIndex( 45 );
	const words = 'apple secretword';
	const index2 = makeIndex( 45, { content: () => 'secretword' } );
	await visit( { files: themeSite( index2 ), query: `?s=${ encodeURIComponent( words ) }` }, async ( { doc, fetched } ) => {
		dom.fire( doc.body.querySelector( 'button' ), 'click' );
		await until( () => shown( doc ).length === 20 );
		assert.ok( fetched.length >= 5 );
		for ( const u of fetched ) {
			const url = new URL( u );
			assert.equal( url.origin, ORIGIN );
			assert.match( url.pathname, /^\/search\/(?:|index\.json|shell\/[a-z0-9-]+\.html|batch\/[1-9][0-9]*\.html|more\.html)$/ );
			assert.equal( url.search + url.hash, '' );
			assert.ok( ! u.includes( 'secretword' ) && ! u.includes( 'apple' ) );
		}
	} );
	void index;
} );

test( 'main.js: does nothing off /search/, and nothing with no words', async () => {
	const files = themeSite( makeIndex( 2 ) );
	for ( const [ pathname, query ] of [ [ '/', '?s=apple' ], [ '/search/shell/none.html', '?s=apple' ], [ '/search/batch/1.html', '?s=apple' ],
		[ '/search', '?s=apple' ], [ '/searchx/', '?s=apple' ], [ '/search/', '' ], [ '/search/', '?s=' ], [ '/search/', '?x=apple' ], [ '/search/', '?S=apple' ] ] ) {
		const live = parse( files[ '/search/' ] );
		const before = unchanged( live );
		await visit( { files, pathname, query, live }, async ( { doc, fetched } ) => {
			assert.deepEqual( fetched, [], `${ pathname }${ query }` );
			assert.deepEqual( unchanged( doc ), before );
		} );
	}
	await visit( { files, pathname: '/search/index.html', query: '?s=apple' }, async ( { doc } ) => {
		assert.deepEqual( shown( doc ), [ 1000, 1001 ] );
	} );
} );

// What goes wrong leaves the page exactly as it was.
const big = ( n ) => new Uint8Array( n ).fill( 0x20 );
const padded = ( text, size ) => {
	const bytes = new TextEncoder().encode( text );
	const out = new Uint8Array( size ).fill( 0x20 );
	out.set( bytes );
	return out;
};
const paddedShell = ( text, size ) => {
	// the padding in a comment in the head, which no region reads
	const [ a, b ] = text.split( '</head>' );
	const head = new TextEncoder().encode( `${ a }<!--` );
	const tail = new TextEncoder().encode( `--></head>${ b }` );
	const out = new Uint8Array( size ).fill( 0x78 );
	out.set( head );
	out.set( tail, size - tail.length );
	return out;
};
const FAILURES = [
	[ 'the index is not there', ( f ) => delete f[ '/search/index.json' ] ],
	[ 'the index is not JSON', ( f ) => { f[ '/search/index.json' ] = '{"v":1,' ; } ],
	[ 'the index has a short table', ( f ) => { const i = JSON.parse( f[ '/search/index.json' ] ); i.table.pop(); f[ '/search/index.json' ] = JSON.stringify( i ); } ],
	[ 'the index names a shell that is a path', ( f ) => { const i = JSON.parse( f[ '/search/index.json' ] ); i.table[ 2 ] = '../x'; f[ '/search/index.json' ] = JSON.stringify( i ); } ],
	[ 'the index names none for a count but 0', ( f ) => { const i = JSON.parse( f[ '/search/index.json' ] ); i.table[ 25 ] = 'none'; f[ '/search/index.json' ] = JSON.stringify( i ); } ],
	[ 'the index names a count shell for another count', ( f ) => { const i = JSON.parse( f[ '/search/index.json' ] ); i.table[ 25 ] = 'count-1'; f[ '/search/index.json' ] = JSON.stringify( i ); } ],
	[ 'the index has no stand-in number for a form', ( f ) => { const i = JSON.parse( f[ '/search/index.json' ] ); i.numbers = { 'form-1': 12 }; f[ '/search/index.json' ] = JSON.stringify( i ); } ],
	[ 'the index has a batch that is no number', ( f ) => { const i = JSON.parse( f[ '/search/index.json' ] ); i.posts[ 0 ].batch = '1/../../x'; f[ '/search/index.json' ] = JSON.stringify( i ); } ],
	[ 'the index is over 20 MB, by its length', ( f ) => { f[ '/search/index.json' ] = new Response( f[ '/search/index.json' ], { headers: { 'content-length': '20971521' } } ); } ],
	[ 'the index is over 20 MB, as it is read', ( f ) => { f[ '/search/index.json' ] = padded( f[ '/search/index.json' ], 20971521 ); } ],
	[ 'the shell is over 8 MB', ( f ) => { f[ '/search/shell/form-1.html' ] = paddedShell( f[ '/search/shell/form-1.html' ], 8388609 ); } ],
	[ 'the network fails on the shell', ( f ) => { f[ '/search/shell/form-1.html' ] = new TypeError( 'Failed to fetch' ); } ],
	[ 'the shell is a 404', ( f ) => delete f[ '/search/shell/form-1.html' ] ],
	[ 'the page\'s own file is a 500', ( f ) => { f[ '/search/' ] = () => new Response( 'x', { status: 500 } ); } ],
	[ 'the index has a thousands separator of more than 8 characters', ( f ) => { const i = JSON.parse( f[ '/search/index.json' ] ); i.thousands = '123456789'; f[ '/search/index.json' ] = JSON.stringify( i ); } ],
	[ 'a file answers from another origin, under /search/', ( f ) => {
		const body = f[ '/search/shell/form-1.html' ];
		f[ '/search/shell/form-1.html' ] = () => {
			const r = new Response( body );
			Object.defineProperty( r, 'url', { value: 'https://other.example.net/search/shell/form-1.html' } );
			return r;
		};
	} ],
	[ 'a file is redirected out of /search/', ( f ) => {
		const body = f[ '/search/shell/form-1.html' ];
		f[ '/search/shell/form-1.html' ] = () => {
			const r = new Response( body );
			Object.defineProperty( r, 'url', { value: `${ ORIGIN }/elsewhere/form-1.html` } );
			return r;
		};
	} ],
	[ 'a batch is not there', ( f ) => delete f[ '/search/batch/1.html' ] ],
	[ 'a batch lacks a result', ( f ) => { f[ '/search/batch/1.html' ] = f[ '/search/batch/1.html' ].replace( `${ MARK }-1001`, `${ MARK }-9999` ); } ],
	[ 'the button is not there', ( f ) => delete f[ '/search/more.html' ] ],
	[ 'the button has no button', ( f ) => { f[ '/search/more.html' ] = '<div class="wp-block-buttons"></div>'; } ],
	// (text first, so the body is open: a noscript first would be the head's)
	[ 'the button is a noscript\'s (its first element a noscript)', ( f ) => { f[ '/search/more.html' ] = `&#8203;<noscript>${ f[ '/search/more.html' ] }</noscript>`; } ],
	[ 'the shell has no stand-in result', ( f ) => { f[ '/search/shell/form-1.html' ] = f[ '/search/shell/form-1.html' ].replaceAll( `${ MARK } `, 'x ' ); } ],
	[ 'the shell\'s stand-ins are in two places', ( f ) => { f[ '/search/shell/form-1.html' ] = f[ '/search/shell/form-1.html' ].replace( '<p class="after">after</p>', `<p class="after">${ piece( 3 ) }</p>` ); } ],
	[ 'the shell is the same as the page', ( f ) => { f[ '/search/shell/form-1.html' ] = f[ '/search/' ]; } ],
];
for ( const [ what, breaks ] of FAILURES ) {
	test( `main.js: ${ what }: the page is left exactly as it was`, async () => {
		const files = themeSite( makeIndex( 25 ) );
		breaks( files );
		const live = parse( typeof files[ '/search/' ] === 'string' ? files[ '/search/' ] : themeSite( makeIndex( 25 ) )[ '/search/' ] );
		const before = unchanged( live );
		await visit( { files, query: '?s=apple', live }, async ( { doc, fetched } ) => {
			assert.ok( fetched.length >= 1 );
			assert.deepEqual( unchanged( doc ), before );
		} );
	} );
}

test( 'main.js: control: just under the caps, the index (20 MB) and a shell (8 MB) are read', async () => {
	const files = themeSite( makeIndex( 25 ) );
	files[ '/search/index.json' ] = padded( files[ '/search/index.json' ], 20971520 );
	files[ '/search/shell/form-1.html' ] = paddedShell( files[ '/search/shell/form-1.html' ], 8388608 );
	await visit( { files, query: '?s=apple' }, async ( { doc } ) => {
		assert.equal( shown( doc ).length, 10 );
	} );
} );

test( 'main.js: an over-cap file is not read to its end', async () => {
	const files = themeSite( makeIndex( 2 ) );
	let pulled = 0;
	files[ '/search/index.json' ] = () => new Response( new ReadableStream( {
		pull( c ) {
			pulled++;
			c.enqueue( big( 1024 * 1024 ) );
			if ( pulled > 100 ) {
				c.close();
			}
		},
	} ) );
	await visit( { files, query: '?s=apple' }, async () => {
		assert.ok( pulled <= 23, `pulled ${ pulled } MB` );
	} );
} );

test( 'main.js: a live page a theme\'s script changed so the region\'s path leads elsewhere is left as it is', async () => {
	const files = themeSite( makeIndex( 2 ) );
	for ( const change of [
		( live ) => live.body.querySelector( 'main' ).remove(),
		( live ) => live.body.querySelector( 'div.site' ).replaceWith( new dom.FakeElement( 'svg', {}, 'http://www.w3.org/2000/svg' ) ),
	] ) {
		const live = parse( files[ '/search/' ] );
		change( live );
		const before = unchanged( live );
		await visit( { files, query: '?s=apple', live }, async ( { doc, fetched } ) => {
			assert.ok( fetched.some( ( u ) => u.endsWith( '/search/' ) ), 'the page\'s own file is read, fresh' );
			assert.deepEqual( unchanged( doc ), before );
		} );
	}
	// control: a change that leaves the path's names as they were (a class a script adds) is swapped
	const live = parse( files[ '/search/' ] );
	live.body.querySelector( 'div.site' ).setAttribute( 'class', 'site menu-open' );
	await visit( { files, query: '?s=apple', live }, async ( { doc } ) => {
		assert.deepEqual( shown( doc ), [ 1000, 1001 ] );
	} );
} );

// An element of the page's own markup, made as a script makes one (parsed here, then moved into the live page).
const made = ( html ) => parse( `<!DOCTYPE html><body>${ html }` ).body.childNodes.find( ( c ) => c instanceof dom.FakeElement );
// What core's footer script does before WordPress 7.0 (wp-includes/theme-templates.php, the block template skip link):
// a link put into the body right before the site's wrapper, before the deferred module runs.
const skipLink = () => made( '<a class="skip-link screen-reader-text" href="#wp--skip-link--target">Skip to content</a>' );

test( 'main.js: elements a script put into the page before the wrapper or beside the region are passed over: the region is found and swapped', async () => {
	const files = themeSite( makeIndex( 2 ) );
	for ( const [ what, change ] of [
		[ 'a skip link before the wrapper (core\'s, before WordPress 7.0)', ( live ) => live.body.querySelector( 'div.site' ).before( skipLink() ) ],
		[ 'a banner at the body\'s start', ( live ) => live.body.childNodes[ 0 ].before( made( '<div class="cookie-banner"><p>Cookies</p></div>' ) ) ],
		[ 'a banner of the wrapper\'s name before it', ( live ) => live.body.querySelector( 'div.site' ).before( made( '<div class="notice"><main class="site-main">not it</main></div>' ) ) ],
		[ 'a banner beside the region', ( live ) => live.body.querySelector( 'main' ).before( made( '<div class="notice">Note</div>' ) ) ],
		[ 'an element before the header', ( live ) => live.body.querySelector( 'header' ).before( made( '<div></div>' ) ) ],
		[ 'a paragraph before the wrapper and one after the region', ( live ) => {
			live.body.querySelector( 'div.site' ).before( made( '<p>x</p>' ) );
			live.body.querySelector( 'main' ).after( made( '<main class="other">y</main>' ) );
		} ],
		[ 'a skip link, and a class a script adds to the wrapper', ( live ) => {
			live.body.querySelector( 'div.site' ).before( skipLink() );
			live.body.querySelector( 'div.site' ).setAttribute( 'class', 'site menu-open' );
		} ],
	] ) {
		const live = parse( files[ '/search/' ] );
		change( live );
		const nav = live.body.querySelector( 'nav' );
		const region = live.body.querySelector( 'div.site' ).childNodes.find( ( c ) => c instanceof dom.FakeElement && c.localName === 'main' );
		const inserted = everyElement( live.body ).filter( ( e ) => ! parse( files[ '/search/' ] ).body.querySelector( e.localName ) || e.getAttribute( 'class' ) === 'skip-link screen-reader-text' );
		await visit( { files, query: '?s=apple', live }, async ( { doc } ) => {
			assert.deepEqual( shown( doc ), [ 1000, 1001 ], what );
			assert.equal( region.parentNode, null, `${ what }: the page's region is the one swapped` );
			assert.equal( doc.body.querySelector( 'nav' ), nav, `${ what }: the menu is the page's own` );
			assert.ok( inserted.every( ( e ) => e.isConnected ), `${ what }: what the script put in stays` );
		} );
	}
} );

test( 'main.js: an element a script put in that is like the one followed (its name and attributes) is never taken for it: the page is left', async () => {
	const files = themeSite( makeIndex( 2 ) );
	for ( const [ what, change ] of [
		[ 'an empty copy of the wrapper before it', ( live ) => live.body.querySelector( 'div.site' ).before( made( '<div class="site"></div>' ) ) ],
		[ 'a whole copy of the wrapper before it', ( live ) => live.body.querySelector( 'div.site' ).before( made( '<div class="site"><header></header><main class="site-main"><p>copy</p></main></div>' ) ) ],
		[ 'a copy of the region before it', ( live ) => live.body.querySelector( 'main' ).before( made( '<main class="site-main"><p>copy</p></main>' ) ) ],
		[ 'a div before the wrapper, whose class a script changed', ( live ) => {
			live.body.querySelector( 'div.site' ).setAttribute( 'class', 'site menu-open' );
			live.body.querySelector( 'div.site' ).before( made( '<div><header></header><main class="site-main"><p>copy</p></main></div>' ) );
		} ],
	] ) {
		const live = parse( files[ '/search/' ] );
		change( live );
		const before = unchanged( live );
		await visit( { files, query: '?s=apple', live }, async ( { doc } ) => {
			assert.deepEqual( unchanged( doc ), before, what );
		} );
	}
} );

// Siblings of one name and the same attributes, the region in the second, and a script that adds a class to the first
// (a scroll-reveal library): the live page holds as many of that name as the file, so they are paired by their order.
test( 'region.js: locate() pairs siblings of one name by their order when the live page holds as many of that name, whatever a script did to their attributes', async () => {
	const { locate } = await region();
	const html = '<body><section class="g"><p>A</p></section><section class="g"><p>B</p></section><section class="g"><p>C</p></section><script src="/x.js"></script></body>';
	const file = parse( html ).body;
	const sections = ( live ) => live.childNodes.filter( ( c ) => c instanceof dom.FakeElement && c.localName === 'section' );
	const live = parse( html ).body;
	sections( live )[ 0 ].setAttribute( 'class', 'g is-visible' );
	assert.equal( locate( live, file, [ 1 ] ), sections( live )[ 1 ], 'the second section, never the third' );
	assert.equal( locate( live, file, [ 1, 0 ] ), sections( live )[ 1 ].childNodes[ 0 ], "the second's child" );
	assert.equal( locate( live, file, [ 0, 0 ] ), sections( live )[ 0 ].childNodes[ 0 ] );
	// a section a script put in, of other attributes: more of the name, so paired by name and attributes, whose counts
	// are the file's
	const banner = parse( html ).body;
	sections( banner )[ 0 ].before( made( '<section class="banner"><p>x</p></section>' ) );
	assert.equal( locate( banner, file, [ 1, 0 ] ), sections( banner )[ 2 ].childNodes[ 0 ] );
	// more of the name, and more of the same attributes than the file has: which is the page's can't be told
	const copy = parse( html ).body;
	sections( copy )[ 0 ].before( made( '<section class="g"><p>x</p></section>' ) );
	assert.equal( locate( copy, file, [ 1 ] ), null );
	// more of the name, and one of the file's own changed: the exact counts differ, so nothing
	const both = parse( html ).body;
	sections( both )[ 0 ].setAttribute( 'class', 'g is-visible' );
	sections( both )[ 0 ].before( made( '<section class="banner"><p>x</p></section>' ) );
	assert.equal( locate( both, file, [ 1 ] ), null );
	// fewer of the name than the file: one was taken away, and which can't be told
	const fewer = parse( html ).body;
	sections( fewer )[ 0 ].remove();
	assert.equal( locate( fewer, file, [ 1 ] ), null );
} );

test( 'main.js: the region in the second of three wrappers of one name and attributes, a class a script added to the first: the second is swapped, never the third', async () => {
	const files = themeSite( makeIndex( 2 ) );
	for ( const k of Object.keys( files ) ) {
		if ( typeof files[ k ] === 'string' && k.startsWith( '/search/' ) && k !== '/search/more.html' && k !== '/search/index.json' ) {
			files[ k ] = files[ k ].replace( '<div class="site">', '<div class="site"><p>A</p></div><div class="site">' )
				.replace( '</footer></div>', '</footer></div><div class="site"><header></header><main class="site-main"><p>C</p></main><footer></footer></div>' );
		}
	}
	const { findRegion } = await region();
	assert.deepEqual( findRegion( parse( files[ '/search/' ] ), parse( files[ '/search/shell/form-1.html' ] ) ).path, [ 1, 1 ], 'control: the region is in the second' );
	const live = parse( files[ '/search/' ] );
	const wrappers = live.body.childNodes.filter( ( c ) => c instanceof dom.FakeElement && c.localName === 'div' );
	wrappers[ 0 ].setAttribute( 'class', 'site is-visible' );
	const third = ser( wrappers[ 2 ] );
	const own = wrappers[ 1 ].childNodes.find( ( c ) => c instanceof dom.FakeElement && c.localName === 'main' );
	await visit( { files, query: '?s=apple', live }, async ( { doc } ) => {
		assert.equal( own.parentNode, null, "the second wrapper's main is the one swapped" );
		assert.equal( ser( wrappers[ 2 ] ), third, 'the third is as it was' );
		assert.deepEqual( ids( wrappers[ 1 ] ), [ 1000, 1001 ] );
		void doc;
	} );
} );

test( 'main.js: the region itself must be as the file has it, its name and each of its attributes: one a script changed or took away is left', async () => {
	const files = themeSite( makeIndex( 2 ) );
	for ( const change of [
		( live ) => live.body.querySelector( 'main' ).setAttribute( 'class', 'site-main open' ),
		( live ) => live.body.querySelector( 'main' ).removeAttribute( 'class' ),
		( live ) => live.body.querySelector( 'main' ).replaceWith( made( '<section class="site-main"></section>' ) ),
	] ) {
		const live = parse( files[ '/search/' ] );
		change( live );
		const before = unchanged( live );
		await visit( { files, query: '?s=apple', live }, async ( { doc } ) => {
			assert.deepEqual( unchanged( doc ), before );
		} );
	}
	// control: the same page, unchanged, is swapped
	await visit( { files, query: '?s=apple', live: parse( files[ '/search/' ] ) }, async ( { doc } ) => {
		assert.deepEqual( shown( doc ), [ 1000, 1001 ] );
	} );
	// and one a script gave an attribute more: what core's skip link script does to the first main before WordPress 7.0
	// (an id, when it has none), with its link put in before the wrapper
	const live = parse( files[ '/search/' ] );
	live.body.querySelector( 'main' ).setAttribute( 'id', 'wp--skip-link--target' );
	live.body.querySelector( 'div.site' ).before( skipLink() );
	await visit( { files, query: '?s=apple', live }, async ( { doc } ) => {
		assert.deepEqual( shown( doc ), [ 1000, 1001 ] );
	} );
} );

// Before WordPress 7.0, core's skip link script gives the page's first main an id (wp--skip-link--target) and links to
// it. When that main is the region, the shell's main, swapped in, has none: the link would point at nothing.
test( 'main.js: an id a script gave the region (core\'s skip link target, before 7.0) is carried to the region swapped in; nothing else of the live element is', async () => {
	const files = themeSite( makeIndex( 2 ) );
	const live = parse( files[ '/search/' ] );
	const main = live.body.querySelector( 'main' );
	main.setAttribute( 'id', 'wp--skip-link--target' );
	main.setAttribute( 'data-revealed', '1' );
	live.body.querySelector( 'div.site' ).before( skipLink() );
	await visit( { files, query: '?s=apple', live }, async ( { doc } ) => {
		const now = doc.body.querySelector( 'main' );
		assert.deepEqual( shown( doc ), [ 1000, 1001 ] );
		assert.notEqual( now, main, 'control: swapped' );
		assert.equal( now.getAttribute( 'id' ), 'wp--skip-link--target', 'the skip link has its target' );
		assert.equal( doc.getElementById( 'wp--skip-link--target' ), now );
		assert.ok( ! now.hasAttribute( 'data-revealed' ), 'only the id' );
		assert.equal( now.getAttribute( 'class' ), 'site-main' );
	} );
	// control: a live region with no id of a script's: the swapped-in one has none
	await visit( { files, query: '?s=apple' }, async ( { doc } ) => {
		assert.ok( ! doc.body.querySelector( 'main' ).hasAttribute( 'id' ) );
	} );
	// the words are never an id: an id the live element has from the file is the file's, and stays as the shell has it
	const withId = themeSite( makeIndex( 2 ) );
	for ( const k of Object.keys( withId ) ) {
		if ( typeof withId[ k ] === 'string' ) {
			withId[ k ] = withId[ k ].replace( '<main class="site-main">', '<main class="site-main" id="main">' );
		}
	}
	await visit( { files: withId, query: '?s=apple' }, async ( { doc } ) => {
		assert.equal( doc.body.querySelector( 'main' ).getAttribute( 'id' ), 'main' );
		assert.deepEqual( shown( doc ), [ 1000, 1001 ] );
	} );
} );

// A wide region (the whole wrapper) holds core's skip link target before 7.0: the main the script gave an id is inside
// it, and swapped with it. An id a script gave an element inside the live region goes to the shell's element at the
// same path from the region, when that is of the same name and has no id of its own.
test( 'main.js: ids a script gave elements inside a wide region go to the shell\'s elements at the same path: the skip link keeps its target', async () => {
	const files = themeSite( makeIndex( 2 ) );
	for ( const k of Object.keys( files ) ) {
		if ( k.startsWith( '/search/shell/' ) ) {
			// the header differs too (another class): the region is the whole wrapper; the footer's paragraph is a span
			files[ k ] = files[ k ].replace( '<header>', '<header class="searching">' ).replace( '<footer><p>Example site</p></footer>', '<footer><span>Example site</span></footer>' );
		}
	}
	const { findRegion } = await region();
	assert.deepEqual( findRegion( parse( files[ '/search/' ] ), parse( files[ '/search/shell/form-1.html' ] ), EXPECTED.token ).path, [ 0 ], 'control: the wrapper' );
	const live = parse( files[ '/search/' ] );
	const wrapper = live.body.querySelector( 'div.site' );
	live.body.querySelector( 'main' ).setAttribute( 'id', 'wp--skip-link--target' );
	live.body.querySelector( 'nav' ).setAttribute( 'id', 'menu' );
	live.body.querySelector( 'footer' ).querySelector( 'p' ).setAttribute( 'id', 'note' );
	wrapper.before( skipLink() );
	await visit( { files, query: '?s=apple', live }, async ( { doc } ) => {
		assert.deepEqual( shown( doc ), [ 1000, 1001 ] );
		assert.equal( wrapper.parentNode, null, 'control: the wrapper is swapped' );
		const main = doc.body.querySelector( 'main' );
		assert.equal( doc.getElementById( 'wp--skip-link--target' ), main, 'the skip link has its target' );
		assert.ok( main.imported );
		assert.equal( doc.getElementById( 'menu' ), doc.body.querySelector( 'nav' ) );
		assert.equal( doc.getElementById( 'note' ), null, 'a path whose element in the shell is of another name carries nothing' );
		assert.equal( doc.body.querySelector( 'header' ).getAttribute( 'class' ), 'searching', 'only the id: the shell\'s attributes are the shell\'s' );
		assert.ok( ! doc.body.querySelector( 'div.site' ).hasAttribute( 'id' ), 'nothing on the wrapper, which had no id' );
	} );
	// the shell's own id is never replaced, and an id the file's element has is no script's
	const own = themeSite( makeIndex( 2 ) );
	for ( const k of Object.keys( own ) ) {
		if ( typeof own[ k ] === 'string' && k !== '/search/more.html' && k !== '/search/index.json' ) {
			own[ k ] = own[ k ].replace( '<footer>', '<footer id="colophon">' );
		}
		if ( k.startsWith( '/search/shell/' ) ) {
			own[ k ] = own[ k ].replace( '<header>', '<header class="searching">' ).replace( '<main class="site-main">', '<main class="site-main" id="results">' );
		}
	}
	const live2 = parse( own[ '/search/' ] );
	live2.body.querySelector( 'main' ).setAttribute( 'id', 'wp--skip-link--target' );
	await visit( { files: own, query: '?s=apple', live: live2 }, async ( { doc } ) => {
		assert.deepEqual( shown( doc ), [ 1000, 1001 ] );
		assert.equal( doc.body.querySelector( 'main' ).getAttribute( 'id' ), 'results' );
		assert.equal( doc.body.querySelector( 'footer' ).getAttribute( 'id' ), 'colophon' );
	} );
} );

// "Show more results" is rendered by WordPress as a small document: its head carries what WordPress generated for that
// render (the layout's rule for the Buttons block's container, the block's own stylesheet), which the search page
// itself never loaded. The script adds them as it adds a shell's.
const MORE_DOC = ( head ) => `<!DOCTYPE html>\n<html><head><meta charset="UTF-8">${ head }</head><body>`
	+ '<div class="wp-block-buttons is-content-justification-center is-layout-flex wp-container-core-buttons-is-layout-0a1b2c3d"><div class="wp-block-button">'
	+ '<button type="button" class="wp-block-button__link wp-element-button">Show more results</button></div></div>\n</body></html>\n';
test( 'main.js: the button\'s own styles (more.html\'s head) are added to the page\'s, as a shell\'s are: of this origin only, rebuilt from the address and media', async () => {
	const files = themeSite( makeIndex( 25 ) );
	files[ '/search/more.html' ] = MORE_DOC( '<link rel="stylesheet" id="wp-block-buttons-css" href="/wp-includes/blocks/buttons/style.min.css?ver=7.1" media="all" onload="x()">'
		+ '<link rel="stylesheet" href="https://cdn.example.net/b.css"><style id="core-block-supports-inline-css">.wp-container-core-buttons-is-layout-0a1b2c3d{justify-content:center;}</style>' );
	await visit( { files, query: '?s=apple' }, async ( { doc } ) => {
		assert.equal( doc.body.querySelectorAll( 'button' ).length, 1, 'control: the button' );
		const head = doc.head.childNodes.filter( ( e ) => e instanceof dom.FakeElement && ( e.localName === 'link' || e.localName === 'style' ) );
		const link = head.find( ( e ) => e.getAttribute( 'href' ) === `${ ORIGIN }/wp-includes/blocks/buttons/style.min.css?ver=7.1` );
		assert.ok( link, 'the Buttons block\'s stylesheet' );
		assert.deepEqual( link.attributes.map( ( a ) => a.name ).sort(), [ 'href', 'media', 'rel' ] );
		assert.ok( head.some( ( e ) => e.localName === 'style' && e.textContent === '.wp-container-core-buttons-is-layout-0a1b2c3d{justify-content:center;}' ), 'the container\'s rule' );
		assert.ok( ! head.some( ( e ) => ( e.getAttribute( 'href' ) || '' ).includes( 'cdn.example.net' ) ), 'never another origin\'s' );
		// before the page's own stylesheet, as the shell's are
		assert.equal( head[ head.length - 1 ].getAttribute( 'href' ), '/wp-content/themes/t/style.css' );
		// the button is the first element of its body, as before
		assert.equal( doc.body.querySelector( 'button' ).textContent, 'Show more results' );
	} );
	// with no more to show, the button is not fetched, and nothing of it is added
	await visit( { files: themeSite( makeIndex( 2 ) ), query: '?s=apple' }, async ( { doc, fetched } ) => {
		assert.ok( ! fetched.some( ( u ) => u.endsWith( '/more.html' ) ) );
		assert.ok( ! doc.head.querySelectorAll( 'style' ).some( ( e ) => e.textContent.includes( 'wp-container-core-buttons' ) ) );
	} );
} );

// A search box in the footer, outside the results' part, whose ATTR holds the stand-in words in the versions (a theme's
// footer widget): '' (or PAGE) on the search page and its batches, the token on each shell.
function withFooterBox( files, token, attr = 'value', page = '' ) {
	const box = ( v ) => `<footer><form role="search" method="get" action="/search/"><input type="search" name="s" class="foot" ${ attr }="${ v }"></form></footer>`;
	for ( const k of Object.keys( files ) ) {
		if ( typeof files[ k ] === 'string' && k !== '/search/more.html' && k !== '/search/index.json' ) {
			files[ k ] = files[ k ].replace( '<footer><p>Example site</p></footer>', box( k.startsWith( '/search/shell/' ) ? token : page ) );
		}
	}
	return files;
}
const footBox = ( doc ) => doc.body.querySelector( 'footer' ).querySelector( 'input' );

test( 'main.js: a search box outside the region that holds the words (a token slot) is given them in the live page: the region stays the results\' part, the menu the page\'s own', async () => {
	const index = makeIndex( 2 );
	const files = withFooterBox( themeSite( index ), index.token );
	const { findRegion } = await region();
	assert.deepEqual( findRegion( parse( files[ '/search/' ] ), parse( files[ '/search/shell/form-1.html' ] ), index.token ).path, [ 0, 1 ], 'control: the main' );
	assert.deepEqual( findRegion( parse( files[ '/search/' ] ), parse( files[ '/search/shell/form-1.html' ] ) ).path, [ 0 ], 'control: with no words, the whole wrapper' );
	const live = parse( files[ '/search/' ] );
	const nav = live.body.querySelector( 'nav' );
	const footer = live.body.querySelector( 'footer' );
	const box = footBox( live );
	const main = live.body.querySelector( 'main' );
	await visit( { files, query: '?s=Apple', live }, async ( { doc } ) => {
		assert.deepEqual( shown( doc ), [ 1000, 1001 ] );
		assert.equal( main.parentNode, null, 'the main is swapped' );
		assert.equal( doc.body.querySelector( 'nav' ), nav, "the menu is the page's own, untouched" );
		assert.equal( doc.body.querySelector( 'footer' ), footer );
		assert.equal( footBox( doc ), box, "the box is the page's own" );
		assert.equal( box.getAttribute( 'value' ), 'Apple', 'the words in it, as typed' );
	} );
	// markup in the words is an attribute's value, no element (the none shell has the slot too)
	await visit( { files, query: `?s=${ encodeURIComponent( '"><b>zzz' ) }` }, async ( { doc } ) => {
		assert.equal( footBox( doc ).getAttribute( 'value' ), '"><b>zzz' );
		assert.equal( doc.body.querySelectorAll( 'b' ).length, 0 );
		assert.equal( text( doc, 'h1' ), 'Nothing found for “"><b>zzz”', 'control: the none shell' );
	} );
} );

test( 'main.js: a token slot the live page no longer has as its file has it is left as it is, and the page is searched all the same', async () => {
	const index = makeIndex( 2 );
	const files = withFooterBox( themeSite( index ), index.token, 'placeholder' );
	for ( const [ what, change, after ] of [
		[ 'a script set the box\'s placeholder', ( live ) => footBox( live ).setAttribute( 'placeholder', 'Search the site' ), ( doc ) => footBox( doc ).getAttribute( 'placeholder' ) === 'Search the site' ],
		[ 'a script took the box\'s placeholder away', ( live ) => footBox( live ).removeAttribute( 'placeholder' ), ( doc ) => ! footBox( doc ).hasAttribute( 'placeholder' ) ],
		[ 'a script took the footer away', ( live ) => live.body.querySelector( 'footer' ).remove(), ( doc ) => ! doc.body.querySelector( 'footer' ) ],
		[ 'a script put in a copy of the box\'s form before it (which is the page\'s can\'t be told)', ( live ) => live.body.querySelector( 'footer' ).childNodes[ 0 ].before( made( '<form role="search" method="get" action="/search/"><input type="search" name="s" class="foot" placeholder=""></form>' ) ),
			( doc ) => footBox( doc ).getAttribute( 'placeholder' ) === '' && doc.body.querySelector( 'footer' ).querySelectorAll( 'input' ).every( ( i ) => i.getAttribute( 'placeholder' ) === '' ) ],
	] ) {
		const live = parse( files[ '/search/' ] );
		change( live );
		await visit( { files, query: '?s=apple', live }, async ( { doc } ) => {
			assert.deepEqual( shown( doc ), [ 1000, 1001 ], what );
			assert.ok( after( doc ), `${ what }: left as it was` );
		} );
	}
	// control: unchanged, the slot is filled
	await visit( { files, query: '?s=apple' }, async ( { doc } ) => {
		assert.equal( footBox( doc ).getAttribute( 'placeholder' ), 'apple' );
	} );
} );

test( 'main.js: an attribute that holds the words and is no token slot still widens the region (the whole wrapper is swapped)', async () => {
	const index = makeIndex( 2 );
	for ( const [ attr, page ] of [ [ 'data-q', '' ], [ 'value', 'x' ] ] ) {
		const files = withFooterBox( themeSite( index ), index.token, attr, page );
		const { findRegion } = await region();
		assert.deepEqual( findRegion( parse( files[ '/search/' ] ), parse( files[ '/search/shell/form-1.html' ] ), index.token ).path, [ 0 ], attr );
		const live = parse( files[ '/search/' ] );
		const nav = live.body.querySelector( 'nav' );
		await visit( { files, query: '?s=apple', live }, async ( { doc } ) => {
			assert.deepEqual( shown( doc ), [ 1000, 1001 ] );
			assert.notEqual( doc.body.querySelector( 'nav' ), nav, `${ attr }: the menu is the shell's copy` );
			assert.equal( footBox( doc ).getAttribute( attr ), attr === 'value' ? 'apple' : index.token, `${ attr }: as in any region` );
		} );
	}
} );

test( 'main.js: a none shell the same as the page but for a token slot: the body is left, the slot given the words', async () => {
	const index = makeIndex( 2 );
	const files = withFooterBox( themeSite( index ), index.token );
	files[ '/search/shell/none.html' ] = files[ '/search/' ].replace( '<title>Search &#8211; Example</title>', `<title>Nothing for ${ index.token }</title>` )
		.replace( 'class="foot" value=""', `class="foot" value="${ index.token }"` );
	const live = parse( files[ '/search/' ] );
	const main = live.body.querySelector( 'main' );
	await visit( { files, query: '?s=zzz', live }, async ( { doc } ) => {
		assert.equal( doc.body.querySelector( 'main' ), main );
		assert.equal( footBox( doc ).getAttribute( 'value' ), 'zzz' );
		assert.equal( doc.title, 'Nothing for zzz' );
	} );
} );

test( 'main.js: a none shell the same as the page: the body is left, its class and the title set', async () => {
	const index = makeIndex( 2 );
	const files = themeSite( index );
	files[ '/search/shell/none.html' ] = files[ '/search/' ].replace( '<title>Search &#8211; Example</title>', `<title>Nothing for ${ index.token }</title>` )
		.replace( '<body class="search">', '<body class="search search-no-results">' );
	const live = parse( files[ '/search/' ] );
	const before = ser( live.body.childNodes );
	const main = live.body.querySelector( 'main' );
	await visit( { files, query: '?s=zzz', live }, async ( { doc } ) => {
		assert.equal( ser( doc.body.childNodes ), before );
		assert.equal( doc.body.querySelector( 'main' ), main );
		assert.equal( doc.body.getAttribute( 'class' ), 'search search-no-results' );
		assert.equal( doc.title, 'Nothing for zzz' );
	} );
} );

test( 'main.js: a body that is the region: its children are the shell\'s, the body element the page\'s', async () => {
	const index = makeIndex( 2 );
	const files = themeSite( index );
	for ( const k of Object.keys( files ) ) {
		if ( typeof files[ k ] === 'string' && k !== '/search/more.html' && k !== '/search/index.json' ) {
			// no wrapper, and a shell has one more child of the body's than the page: the body is the region
			files[ k ] = files[ k ].replace( /<div class="site">(.*)<\/div>\n/s, '$1\n' );
			if ( k.startsWith( '/search/shell/' ) ) {
				files[ k ] = files[ k ].replace( '<main class="site-main">', '<p class="note">results</p><main class="site-main">' );
			}
		}
	}
	const live = parse( files[ '/search/' ] );
	const body = live.body;
	await visit( { files, query: '?s=apple', live }, async ( { doc } ) => {
		const { findRegion } = await region();
		assert.deepEqual( findRegion( parse( files[ '/search/' ] ), parse( files[ '/search/shell/form-1.html' ] ) ).path, [] );
		assert.equal( doc.body, body );
		assert.deepEqual( shown( doc ), [ 1000, 1001 ] );
		assert.equal( doc.body.getAttribute( 'class' ), 'search search-results' );
	} );
} );

test( 'main.js: classes are read as tokens, exactly (a quirks-mode page\'s selectors would match another case)', async () => {
	const index = makeIndex( 2 );
	const files = themeSite( index );
	files[ '/search/shell/form-1.html' ] = files[ '/search/shell/form-1.html' ].replace( '<!DOCTYPE html>\n', '' )
		.replace( `<p class="after">after</p>`, `<p class="after OFFPRINT-SEARCH-RESULT ${ MARK.toUpperCase() }-5">after</p>` );
	await visit( { files, query: '?s=apple', live: parse( files[ '/search/' ] ) }, async ( { doc } ) => {
		assert.deepEqual( shown( doc ), [ 1000, 1001 ] );
		assert.equal( text( doc, '.after' ), 'after', 'a class in other letters is no stand-in, so it stays' );
	} );
} );

test( 'main.js: is a module with no markup written, no selector built and no regular expression of the words', () => {
	const js = fs.readFileSync( path.join( SEARCH, 'main.js' ), 'utf8' );
	assert.doesNotMatch( js, /innerHTML|outerHTML|insertAdjacent|setHTML|createContextualFragment|querySelector|getElementsBy|matches\(|closest\(|eval\(|Function\(|\.write(?:ln)?\(|new RegExp|createRange/ );
	// the exporter follows a module's static and dynamic imports (Links::from_module): only the two scripts beside it
	const followed = [ ...js.matchAll( /(?:\bfrom|\bimport\s*\(?)\s*(["'])([^"'\r\n]+)\1/g ) ].map( ( m ) => m[ 2 ] );
	assert.deepEqual( followed, [ './match.js', './region.js' ] );
} );

// The committed scripts are the ones these hashes were taken of: a change to any is a change to this test too, and
// bin/check-site holds an export's copies to the tool's.
const HASHES = {
	'match.js': '3cc786c0d3fc8ec1468978cad51febcd59e3b125f9d40925b9c1163255c4b8d8',
	'main.js': '05feceb1d977e87004b6435310b4bf575b00b9017bfbc027a7606f5d39391e4d',
	'region.js': '197242af10f50829be9b831739790a247f60baa9b6fccdccddf75249bac64571',
	'forward.js': '758c98d917ad9c761597d92e378ae2472e4a0ba7eddd1883a7b4bb01fdc8e6cc',
};
test( 'the committed scripts are the ones these hashes were taken of', () => {
	for ( const [ file, hash ] of Object.entries( HASHES ) ) {
		assert.equal( crypto.createHash( 'sha256' ).update( fs.readFileSync( path.join( SEARCH, file ) ) ).digest( 'hex' ), hash, file );
	}
	assert.deepEqual( fs.readdirSync( SEARCH ).sort(), Object.keys( HASHES ).sort() );
} );
