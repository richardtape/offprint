// What search's script does on a theme's exported search page: node tests/compat-search.mjs EXPORT_DIR < SEARCHES
// (tests/compat-search.sh runs it). EXPORT_DIR is an export made with --search=on; each line of standard input is a
// search's words, then a tab, then the ids WordPress itself found for them, space separated (none for no result), in
// WordPress's order. For each, main.js is run (as tests/search-browser.test.js runs it) on the exported search/index.html
// with the exported files served as the site, on tests/fixtures/fake-dom.js, whose parser is PHP 8.4's own. It prints
// one line each: "ok - NAME", "FAIL - NAME" or "note - TEXT" (what the run found out and the script does not hold to:
// the region's element, whether a theme shows the count). No dependency; it reads nothing outside EXPORT_DIR/search/
// and the tool's own files, and never the network.
//   node tests/compat-search.mjs EXPORT_DIR --core-skip-link < SEARCHES
// runs, before main.js on each visit, what WordPress before 7.0 runs in a block theme's footer (an inline script of
// wp-includes/theme-templates.php's, which runs before a module): the skip link put into the body before the element of
// class wp-site-blocks, and the first main given the id wp--skip-link--target when it has none. WordPress 7.0 and later
// print both in the page itself, so the exported file has them.
import { readFileSync, existsSync } from 'node:fs';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const HERE = path.dirname( fileURLToPath( import.meta.url ) );
const require = createRequire( import.meta.url );
const dom = require( './fixtures/fake-dom.js' );
const SEARCH = path.join( HERE, '../plugin/offprint/search' );
const [ , , exportDir, flag ] = process.argv;
if ( ! exportDir || ( flag !== undefined && flag !== '--core-skip-link' ) || process.argv.length > 4 ) {
	console.error( 'usage: node tests/compat-search.mjs EXPORT_DIR [--core-skip-link] < SEARCHES' );
	process.exit( 2 );
}
const CORE_SKIP_LINK = flag === '--core-skip-link';
const ORIGIN = 'https://www.example.com';
const ROOT = path.join( exportDir, 'search' );
const out = ( ok, name ) => console.log( `${ ok ? 'ok  ' : 'FAIL' } - ${ name }` );
const note = ( text ) => console.log( `note - ${ text }` );

const parse = ( html ) => new dom.FakeDOMParser().parseFromString( html, 'text/html' );
const decoded = ( file ) => new TextDecoder().decode( readFileSync( file ) );
const pageHtml = decoded( path.join( ROOT, 'index.html' ) );
const index = JSON.parse( decoded( path.join( ROOT, 'index.json' ) ) );

// The site's files: /search/ is index.html; the rest of /search/ as saved. Nothing outside search/.
function served( pathname ) {
	if ( ! pathname.startsWith( '/search/' ) || pathname.includes( '..' ) ) {
		return undefined;
	}
	const rel = pathname === '/search/' ? 'index.html' : pathname.slice( 8 );
	const file = path.join( ROOT, rel );
	return existsSync( file ) ? readFileSync( file ) : undefined;
}

const { findRegion } = await import( pathToFileURL( path.join( SEARCH, 'region.js' ) ).href );
let runs = 0;

// What WordPress's skip link script (before 7.0) does to the live page, step for step: its first main the target (an id
// given when it has none), the link put in before the first element of class wp-site-blocks. Nothing when either is
// missing, as there. Whether it did anything.
function coreSkipLink( doc ) {
	const target = doc.querySelector( 'main' );
	const sibling = doc.querySelector( '.wp-site-blocks' );
	if ( ! target || ! sibling ) {
		return false;
	}
	if ( ! target.getAttribute( 'id' ) ) {
		target.setAttribute( 'id', 'wp--skip-link--target' );
	}
	const link = new dom.FakeElement( 'a', { class: 'skip-link screen-reader-text', href: '#' + target.getAttribute( 'id' ) } );
	link.append( new dom.FakeText( 'Skip to content' ) );
	sibling.before( link );
	return true;
}
let skipLinked = null;
// Each search: whether the page's skip links (core's, or the theme's) all still had their target after it.
const targets = { searches: 0, linked: 0, kept: 0 };

// A visit to /search/?s=WORDS: the page after main.js ran, and what it fetched; BODY may press the button.
async function visit( words, body ) {
	const fetched = [];
	const saved = { location: globalThis.location, fetch: globalThis.fetch };
	const query = '?s=' + encodeURIComponent( words );
	const doc = parse( pageHtml );
	doc.location = null;
	if ( CORE_SKIP_LINK ) {
		skipLinked = coreSkipLink( doc );
	}
	const undo = dom.install( doc );
	const skipTo = doc.querySelectorAll( 'a.skip-link' ).map( ( a ) => ( a.getAttribute( 'href' ) || '' ).slice( 1 ) ).filter( ( id ) => id !== '' );
	globalThis.location = { pathname: '/search/', search: query, origin: ORIGIN, href: ORIGIN + '/search/' + query };
	globalThis.fetch = async ( url ) => {
		fetched.push( String( url ) );
		const u = new URL( String( url ) );
		const got = u.origin === ORIGIN ? served( u.pathname ) : undefined;
		return got === undefined ? new Response( 'Not found', { status: 404 } ) : new Response( got, { status: 200 } );
	};
	try {
		await import( pathToFileURL( path.join( SEARCH, 'main.js' ) ).href + `?run=${ ++runs }` );
		targets.searches++;
		if ( skipTo.length > 0 ) {
			targets.linked++;
			targets.kept += skipTo.every( ( id ) => doc.getElementById( id ) !== null ) ? 1 : 0;
		}
		await body( { doc, fetched } );
	} finally {
		undo();
		globalThis.location = saved.location;
		globalThis.fetch = saved.fetch;
	}
}

async function until( what ) {
	for ( let i = 0; i < 1500; i++ ) {
		if ( what() ) {
			return true;
		}
		await new Promise( ( r ) => setTimeout( r, 2 ) );
	}
	return false;
}

const MARK = 'offprint-search-result';
const idsOf = ( doc ) => doc.body.querySelectorAll( `.${ MARK }` ).map( ( e ) => Number( e.getAttribute( 'class' ).split( /[\t\n\f\r ]+/ ).find( ( c ) => /^offprint-search-result-[0-9]+$/.test( c ) ).slice( MARK.length + 1 ) ) );
const buttons = ( doc ) => doc.body.querySelectorAll( 'button.wp-block-button__link' );
// The button's own styles (more.html's head: a stylesheet of this site, a style), as main.js adds them: whether DOC's head
// has each, once a search showed the button.
const moreStyles = () => {
	const more = parse( decoded( path.join( ROOT, 'more.html' ) ) );
	return more.head.childNodes.filter( ( e ) => e.nodeType === 1 && ( e.localName === 'style' || ( e.localName === 'link' && e.getAttribute( 'rel' ) === 'stylesheet' ) ) )
		.map( ( e ) => e.localName === 'style' ? 'style ' + e.textContent : 'link ' + new URL( e.getAttribute( 'href' ), ORIGIN + '/search/more.html' ).href );
};
const headHas = ( doc ) => {
	const have = new Set( doc.head.childNodes.filter( ( e ) => e.nodeType === 1 ).map( ( e ) => e.localName === 'style' ? 'style ' + e.textContent : 'link ' + ( e.getAttribute( 'href' ) || '' ) ) );
	return moreStyles().every( ( k ) => have.has( k ) );
};
const withButton = { searches: 0, styled: 0, styles: 0 };
const group = ( n, sep ) => String( n ).replace( /\B(?=(\d{3})+(?!\d))/g, sep );
// An element as a tag and its first two classes (and an id), enough to tell which element it is.
const label = ( el ) => {
	const classes = ( el.getAttribute( 'class' ) || '' ).trim().split( /\s+/ ).filter( ( c ) => c !== '' );
	return `${ el.localName }${ classes.slice( 0, 2 ).map( ( c ) => '.' + c ).join( '' ) }${ classes.length > 2 ? '(+' + ( classes.length - 2 ) + ')' : '' }${ el.getAttribute( 'id' ) ? '#' + el.getAttribute( 'id' ) : '' }`;
};

// The element at PATH (element-child indexes) from EL.
const walkTo = ( el, at ) => at.reduce( ( e, i ) => e.childNodes.filter( ( c ) => c.nodeType === 1 )[ i ], el );

// The first difference between two nodes, in words (an element's label, and what of it differs), or null when none.
function firstDiff( a, b ) {
	const stack = [ [ a, b ] ];
	while ( stack.length > 0 ) {
		const [ x, y ] = stack.pop();
		if ( x.nodeType !== y.nodeType ) {
			return `a node of another kind under ${ x.parentNode ? label( x.parentNode ) : '?' }`;
		}
		if ( x.nodeType !== 1 ) {
			if ( x.data !== y.data ) {
				return `text under ${ label( x.parentNode ) }`;
			}
			continue;
		}
		if ( x.localName !== y.localName || x.namespaceURI !== y.namespaceURI ) {
			return `${ label( x ) } is ${ label( y ) } in the shell`;
		}
		const ax = new Map( x.attributes.map( ( t ) => [ t.name, t.value ] ) );
		const ay = new Map( y.attributes.map( ( t ) => [ t.name, t.value ] ) );
		// (a token slot is no difference: region.js's rule)
		const slot = ( n ) => [ 'value', 'placeholder', 'title', 'alt', 'aria-label' ].includes( n ) && ay.get( n ) === index.token && ( ax.get( n ) ?? '' ) === '';
		const names = [ ...new Set( [ ...ax.keys(), ...ay.keys() ] ) ].filter( ( n ) => ax.get( n ) !== ay.get( n ) && ! slot( n ) );
		if ( names.length > 0 ) {
			return `${ label( x ) }: attribute ${ names.map( ( n ) => `${ n }${ ay.get( n ) === index.token ? ' (the words in the shell; page: ' + JSON.stringify( ax.get( n ) ?? null ) + ')' : '' }` ).join( ', ' ) }`;
		}
		if ( x.childNodes.length !== y.childNodes.length ) {
			return `${ label( x ) }: ${ x.childNodes.length } children, ${ y.childNodes.length } in the shell`;
		}
		for ( let i = x.childNodes.length - 1; i >= 0; i-- ) {
			stack.push( [ x.childNodes[ i ], y.childNodes[ i ] ] );
		}
	}
	return null;
}
// What differs under each child of a region (PAGE, SHELL its element in each), or that their numbers differ.
function whyWide( page, shell ) {
	if ( page.childNodes.length !== shell.childNodes.length ) {
		return [ `${ page.childNodes.length } children, ${ shell.childNodes.length } in the shell` ];
	}
	return page.childNodes.map( ( c, i ) => firstDiff( c, shell.childNodes[ i ] ) ).filter( ( d ) => d !== null );
}

// --- the region, and the style text of a shell against the page's --------------------------------------------------------
const shellFile = ( name ) => decoded( path.join( ROOT, 'shell', `${ name }.html` ) );
const names = [ ...new Set( index.table ) ];
const resultsShell = names.find( ( n ) => n !== 'none' );
let region = null;
if ( resultsShell ) {
	const page = parse( pageHtml );
	const slots = [];
	region = findRegion( page, parse( shellFile( resultsShell ) ), index.token, slots );
	out( region !== null, `the script finds a region between the page and shell/${ resultsShell }.html` );
	if ( region ) {
		const el = region.page;
		const wide = region.path.length === 0 || /\bsite\b|wp-site-blocks|\bpage\b|\bhfeed\b|site-container|ast-container|wrapper/.test( label( el ) );
		note( `region: ${ label( el ) } (path ${ JSON.stringify( region.path ) }, depth ${ region.path.length })${ wide ? ', wide: it may hold the theme\'s menus' : '' }` );
		// The page's menus: is a navigation or header/footer element inside the region?
		const holds = [ 'nav', 'header', 'footer' ].filter( ( t ) => el.querySelectorAll( t ).length > 0 );
		note( `region holds: ${ holds.length ? holds.join( ', ' ) : 'no nav, header or footer' }` );
		// why the region is as wide as it is: the first thing that differs under each child of it that differs (a
		// region is the element whose children differ in more than one place, or in their number)
		note( `region is this wide because of: ${ whyWide( region.page, region.shell ).join( '; ' ) }` );
		// where the theme prints the words outside the region (a search box's value): the script puts them there
		note( `token slots outside the region: ${ slots.length ? slots.map( ( s ) => `${ s.name } of ${ label( walkTo( page.body, s.path ) ) }` ).join( ', ' ) : 'none' }` );
	}
	// Style text only in a shell: whole, and with each render's layout class name taken out.
	const norm = ( s ) => s.replace( /wp-container-[a-z0-9-]*?-is-layout-[0-9a-f]+/g, 'wp-container-X' ).replace( /wp-container-[0-9]+/g, 'wp-container-X' );
	const styles = ( doc ) => doc.querySelectorAll( 'style' ).map( ( s ) => s.textContent );
	const pageStyles = styles( parse( pageHtml ) );
	for ( const name of names ) {
		const shellStyles = styles( parse( shellFile( name ) ) );
		const only = ( a, b ) => a.filter( ( t ) => ! b.includes( t ) );
		const raw = only( shellStyles, pageStyles );
		const n2 = only( shellStyles.map( norm ), pageStyles.map( norm ) );
		note( `shell/${ name }.html: ${ shellStyles.length } style elements, ${ raw.length } not in the page as written, ${ n2.length } after layout class names are made alike` );
		if ( n2.length ) {
			note( `shell/${ name }.html: a style differing beyond layout names starts: ${ n2[ 0 ].replace( /\s+/g, ' ' ).slice( 0, 120 ) }` );
		}
	}
}

// --- the button's fragment ---------------------------------------------------------------------------------------------
const more = path.join( ROOT, 'more.html' );
out( existsSync( more ) && parse( decoded( more ) ).body.querySelectorAll( 'button' ).length === 1, 'search/more.html holds one button' );

// --- each search ---------------------------------------------------------------------------------------------------------
const lines = readFileSync( 0, 'utf8' ).split( '\n' ).filter( ( l ) => l !== '' );
for ( const line of lines ) {
	const [ words, idText = '' ] = line.split( '\t' );
	const want = idText.split( ' ' ).filter( ( s ) => s !== '' ).map( Number );
	const count = want.length;
	const name = index.table[ count < 200 ? count : 100 + ( count % 100 ) ];
	const first = want.slice( 0, index.pageSize );
	const tag = `[${ words }]`;
	await visit( words, async ( { doc, fetched } ) => {
		const shells = fetched.filter( ( u ) => u.includes( '/search/shell/' ) ).map( ( u ) => new URL( u ).pathname.slice( 14, -5 ) );
		out( shells.length === 1 && shells[ 0 ] === name, `${ tag } the shell fetched is shell/${ name }.html for ${ count } results (got ${ shells.join( ' ' ) || 'none' })` );
		out( JSON.stringify( idsOf( doc ) ) === JSON.stringify( first ), `${ tag } the first ${ first.length } results shown are WordPress's, in its order (shown ${ idsOf( doc ).join( ' ' ) || 'none' })` );
		const text = doc.body.textContent + ' ' + doc.title;
		const stand = name !== 'none' && index.numbers[ name ] ? [ String( index.numbers[ name ] ), group( index.numbers[ name ], index.thousands ) ] : [];
		out( ! text.includes( index.token ) && ! stand.some( ( s ) => text.includes( s ) ), `${ tag } no stand-in word or number is left on the page` );
		const inBox = doc.body.querySelectorAll( 'input' ).some( ( i ) => i.getAttribute( 'value' ) === words );
		note( `${ tag } the words are shown ${ text.includes( words ) ? 'as text' : inBox ? 'in the search box only' : 'nowhere' }; the count ${ count } is ${ new RegExp( `(^|[^0-9])${ count }([^0-9]|$)` ).test( text ) ? 'printed' : 'not printed' } by the theme` );
		const hasButton = buttons( doc ).length;
		if ( hasButton ) {
			withButton.searches++;
			withButton.styled += headHas( doc ) ? 1 : 0;
		}
		out( hasButton === ( count > index.pageSize ? 1 : 0 ), `${ tag } the button is there when more than ${ index.pageSize } results wait, and only then (${ hasButton })` );
		if ( count > index.pageSize ) {
			let presses = 0;
			while ( buttons( doc ).length && presses < Math.ceil( count / index.pageSize ) + 1 ) {
				const before = idsOf( doc ).length;
				dom.fire( buttons( doc )[ 0 ], 'click' );
				presses++;
				await until( () => idsOf( doc ).length > before || ! buttons( doc ).length );
			}
			out( JSON.stringify( idsOf( doc ) ) === JSON.stringify( want ) && ! buttons( doc ).length, `${ tag } pressing the button ${ presses } times shows all ${ count }, in order, and the button goes` );
		}
	} );
}
withButton.styles = moreStyles().length;
out( withButton.searches > 0 && withButton.styled === withButton.searches,
	`the button's own styles (${ withButton.styles } in more.html's head) are on the page with it, in each of the ${ withButton.searches } searches that showed it` );
out( targets.kept === targets.linked, `the page's skip link still has its target after each search (${ targets.linked } of ${ targets.searches } pages had one)` );
if ( CORE_SKIP_LINK ) {
	note( skipLinked ? 'core\'s skip link (WordPress before 7.0) was put into the live page before main.js ran, as there'
		: 'core\'s skip link (WordPress before 7.0) had nothing to do: the page has no main or no .wp-site-blocks' );
}
