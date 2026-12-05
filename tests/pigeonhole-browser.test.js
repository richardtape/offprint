// Tests the script a page with a comment form, or a form a forms plugin made, loads: its sources (pigeonhole/browser/src:
// what a submission is, a form's description and the checks it asks for, the proof of work, how it is sent) and the two
// files built from them and committed (plugin/offprint/pigeonhole.js and pigeonhole-loader.js), which are what a site is
// published with. No browser and no network: a fake form or a fake page (tests/fixtures/fake-dom.js), a fake fetch.
// What the script builds is handed to lib/pigeonhole.php, the Mac's own check, so the two never drift apart.
// Run: node --test tests/pigeonhole-browser.test.js   (CI runs every *.test.js this way)
'use strict';

const { test } = require( 'node:test' );
const assert = require( 'node:assert' );
const fs = require( 'node:fs' );
const os = require( 'node:os' );
const path = require( 'node:path' );
const crypto = require( 'node:crypto' );
const { spawnSync } = require( 'node:child_process' );

const ROOT = path.join( __dirname, '..' );
const SRC = path.join( ROOT, 'pigeonhole/browser/src' );
const BUILT = path.join( ROOT, 'plugin/offprint/pigeonhole.js' );
const LOADER = path.join( ROOT, 'plugin/offprint/pigeonhole-loader.js' );
// Two public keys made for these tests (their private halves were never kept): a daily one and a recovery one.
const DAILY = 'age1ajjp3mu9nznj5y0gk0hye0v75kcqeda3rq9q0az204f2pp6vtpese0l39k';
const RECOVERY = 'age1lcn5lw0px559ch6rctd5wj8t27d7vqasc0xd4wl85f48zlth75nsru089h';

// The built files, as committed. A change to either that nobody looked at fails here: build again
// (pigeonhole/browser/build.sh), read what changed, run tests/pigeonhole-real.sh, then put the new hashes here.
const HASHES = {
	'pigeonhole.js': '39f6ce14971efe45639bcc0483b4395b4a667b51130d2edbbb40592f3061a092',
	'pigeonhole-loader.js': 'cb44c62ae8dc53412693e15d0e14ada272babe46a98a66e63f50cb8bdad6d2e1',
};

const transport = () => import( path.join( SRC, 'transport.js' ) );
const pow = () => import( path.join( SRC, 'pow.js' ) );
const forms = () => import( path.join( SRC, 'form.js' ) );
const dom = require( './fixtures/fake-dom.js' );
const { pathToFileURL } = require( 'node:url' );
// The built script is an ES module without a package.json beside it to say so: a copy named .mjs is imported.
let builtCopy = null;
function built() {
	if ( ! builtCopy ) {
		const dir = fs.mkdtempSync( path.join( os.tmpdir(), 'offprint-pigeonhole-' ) );
		builtCopy = path.join( dir, 'pigeonhole.mjs' );
		fs.copyFileSync( BUILT, builtCopy );
		process.on( 'exit', () => fs.rmSync( dir, { recursive: true, force: true } ) );
	}
	return import( builtCopy );
}

// lib/pigeonhole.php check, on BYTES: its exit status, and what it printed.
function macCheck( bytes ) {
	const r = spawnSync( 'php', [ path.join( ROOT, 'lib/pigeonhole.php' ), 'check' ], { input: Buffer.from( bytes ) } );
	return { status: r.status, out: String( r.stdout ), err: String( r.stderr ).trim() };
}

const sha256 = ( file ) => crypto.createHash( 'sha256' ).update( fs.readFileSync( file ) ).digest( 'hex' );

test( 'the committed scripts are the ones these hashes were taken of', () => {
	assert.strictEqual( sha256( BUILT ), HASHES[ 'pigeonhole.js' ] );
	assert.strictEqual( sha256( LOADER ), HASHES[ 'pigeonhole-loader.js' ] );
} );

test( 'the loader is small, and names the other script as the exporter can read it', () => {
	const text = fs.readFileSync( LOADER, 'utf8' );
	// every page with a comment form or a form pays for it, whether or not anyone writes
	assert.ok( Buffer.byteLength( text ) <= 3072, `the loader is ${ Buffer.byteLength( text ) } bytes` );
	// plugin/offprint/src/Links.php follows import("...") in a script: that is how pigeonhole.js is exported at all.
	assert.ok( text.includes( 'import("./pigeonhole.js")' ) );
	// the block and the form are found with the document's own querySelector, not a property an element can stand in for
	assert.ok( text.includes( 'Document.prototype.querySelector.call(document' ) );
	assert.ok( text.includes( 'script#offprint-pigeonhole[type="application/json"]' ) );
	assert.ok( text.includes( 'form[data-offprint-pigeonhole]' ) );
	assert.ok( ! /document\.(forms|getElementById)/.test( text ) );
	assert.ok( ! /https?:\/\//.test( text ), 'the loader names no address' );
} );

test( 'the built script asks for nothing outside the page', () => {
	const text = fs.readFileSync( BUILT, 'utf8' );
	assert.ok( ! /\bimport\s*\(/.test( text ), 'it loads no other script' );
	assert.ok( ! /XMLHttpRequest|sendBeacon|WebSocket|EventSource|localStorage|sessionStorage|document\.cookie/.test( text ) );
	assert.strictEqual( ( text.match( /\bfetch\b/g ) || [] ).length, 1, 'fetch is named once: the one post' );
} );

test( 'proof of work: a nonce is found, checks, and is bound to its ciphertext', async () => {
	const { proveWork, workOk, zeroBits, NONCE_BYTES } = await pow();
	assert.strictEqual( zeroBits( Uint8Array.of( 0, 0, 0x10 ) ), 19 );
	assert.strictEqual( zeroBits( Uint8Array.of( 0x80 ) ), 0 );
	assert.strictEqual( zeroBits( Uint8Array.of( 0, 0 ) ), 16 );
	const ciphertext = new TextEncoder().encode( 'a ciphertext' );
	const nonce = await proveWork( ciphertext, 10 );
	assert.strictEqual( nonce.length, NONCE_BYTES );
	assert.strictEqual( await workOk( ciphertext, nonce, 10 ), true );
	assert.strictEqual( await workOk( new TextEncoder().encode( 'another one' ), nonce, 10 ), false );
	assert.strictEqual( await workOk( ciphertext, nonce.slice( 1 ), 10 ), false );
	assert.strictEqual( await workOk( ciphertext, new Uint8Array( NONCE_BYTES ).fill( 0xff ), 24 ), false );
} );

test( 'proof of work: with a hash that answers at once, the same nonce is found', async () => {
	const { proveWork, workOk } = await pow();
	const hash = ( bytes ) => new Uint8Array( crypto.createHash( 'sha256' ).update( bytes ).digest() );
	const ciphertext = new TextEncoder().encode( 'a ciphertext' );
	const slow = await proveWork( ciphertext, 12 );
	const fast = await proveWork( ciphertext, 12, hash );
	assert.deepStrictEqual( Array.from( fast ), Array.from( slow ) );
	assert.strictEqual( await workOk( ciphertext, fast, 12 ), true );
	// and past the point where it pauses to let the page breathe
	const far = await proveWork( ciphertext, 17, hash );
	assert.strictEqual( await workOk( ciphertext, far, 17 ), true );
} );

test( 'one line of text loses what the check refuses, and its ends', async () => {
	const { oneLine, manyLines, pagePath } = await transport();
	assert.strictEqual( oneLine( '  Ada\tLovelace\n' ), 'Ada Lovelace' );
	assert.strictEqual( oneLine( 'Ada\u{202E}nimda' ), 'Ada nimda' );
	assert.strictEqual( oneLine( 'a\u{2028}b\u{2029}c\u{2066}d' ), 'a b c d' );
	assert.strictEqual( oneLine( 'می\u{200C}خواهم' ), 'می\u{200C}خواهم' );
	assert.strictEqual( oneLine( undefined ), '' );
	// half of a pair of surrogates (a character cut in two) can't be written as JSON the Mac's check reads
	assert.strictEqual( oneLine( 'a' + String.fromCharCode( 0xd83d ) + 'b' ), 'a\u{FFFD}b' );
	assert.strictEqual( manyLines( String.fromCharCode( 0xde00 ) + 'x' ), '\u{FFFD}x' );
	assert.strictEqual( oneLine( 'ok \u{1F600}' ), 'ok \u{1F600}' );
	assert.strictEqual( manyLines( ' one\r\ntwo\n\tthree\u0000\u001b \n' ), 'one\r\ntwo\n\tthree' );
	assert.strictEqual( pagePath( '/hello/' ), '/hello/' );
	assert.strictEqual( pagePath( '//www.example.com/' ), '/' );
	assert.strictEqual( pagePath( 'hello' ), '/' );
	assert.strictEqual( pagePath( '/a\tb' ), '/' );
	assert.strictEqual( pagePath( '/' + 'a'.repeat( 500 ) ), '/' );
} );

test( 'a comment\'s fields come from the form, and what is wrong with them is said', async () => {
	const { commentFields } = await transport();
	const form = { comment_post_ID: '4', comment_parent: '7', author: ' Ada ', email: 'ada@example.com', url: '', comment: ' Hello.\n ', offprint_hp: '' };
	assert.deepStrictEqual( commentFields( form, 42.9 ), {
		fields: { post_id: 4, parent: 7, author: 'Ada', email: 'ada@example.com', url: '', content: 'Hello.', hp: '', elapsed: 42 },
		problem: '',
	} );
	assert.strictEqual( commentFields( { ...form, comment: ' \n ' }, 1 ).problem, 'empty' );
	assert.strictEqual( commentFields( { ...form, comment: 'x'.repeat( 6001 ) }, 1 ).problem, 'long:content' );
	assert.strictEqual( commentFields( { ...form, comment: 'é'.repeat( 3001 ) }, 1 ).problem, 'long:content' );   // bytes, not characters
	assert.strictEqual( commentFields( { ...form, author: 'a'.repeat( 246 ) }, 1 ).problem, 'long:author' );
	assert.strictEqual( commentFields( { ...form, email: 'a'.repeat( 101 ) }, 1 ).problem, 'long:email' );
	assert.strictEqual( commentFields( { ...form, url: 'a'.repeat( 201 ) }, 1 ).problem, 'long:url' );
	// what is not a whole number is 0, and the check or WordPress refuses it there
	assert.strictEqual( commentFields( { ...form, comment_post_ID: 'x', comment_parent: '-1' }, -5 ).fields.post_id, 0 );
	assert.strictEqual( commentFields( { ...form, comment_parent: '1.5' }, 1 ).fields.parent, 0 );
	assert.strictEqual( commentFields( form, -5 ).fields.elapsed, 0 );
	// a filled hidden field is kept (the sorter reads it), short
	assert.strictEqual( commentFields( { ...form, offprint_hp: 'x'.repeat( 500 ) }, 1 ).fields.hp.length, 50 );
} );

test( 'a submission is padded to one size, whatever it holds', async () => {
	const { commentFields, envelope, padded, PLAIN_BYTES } = await transport();
	const one = padded( envelope( 'comment', commentFields( { comment_post_ID: '4', comment: 'x' }, 5 ).fields, { now: 1795000000123, id: 'a'.repeat( 32 ), page: '/hello/' } ) );
	const two = padded( envelope( 'comment', commentFields( { comment_post_ID: '4', comment: 'x'.repeat( 6000 ), author: 'Zoë' }, 5 ).fields ) );
	assert.strictEqual( one.length, PLAIN_BYTES );
	assert.strictEqual( two.length, PLAIN_BYTES );
	assert.deepStrictEqual( JSON.parse( new TextDecoder().decode( one ) ), {
		v: 1, kind: 'comment', id: 'a'.repeat( 32 ), ts: 1795000000, page: '/hello/',
		fields: { post_id: 4, parent: 0, author: '', email: '', url: '', content: 'x', hp: '', elapsed: 5 },
	} );
	// 6000 quotation marks are 12000 bytes written down: too long, and said so, not cut
	assert.strictEqual( padded( envelope( 'comment', commentFields( { comment_post_ID: '4', comment: '"'.repeat( 6000 ) }, 5 ).fields ) ), null );
} );

test( 'an id is 32 hex digits, from the random bytes it is given', async () => {
	const { randomId } = await transport();
	assert.match( randomId(), /^[0-9a-f]{32}$/ );
	assert.notStrictEqual( randomId(), randomId() );
	assert.strictEqual( randomId( ( bytes ) => bytes.fill( 0xab ) ), 'ab'.repeat( 16 ) );
} );

test( 'what the script builds, the Mac\'s check takes', async () => {
	const { commentFields, envelope, padded } = await transport();
	const cases = [
		{ comment_post_ID: '4', comment_parent: '0', author: 'Ada', email: 'ada@example.com', url: 'https://www.example.com/', comment: 'A comment — with ünïcode, <b>markup</b> & "quotes".\nAnd a second line.', offprint_hp: '' },
		{ comment_post_ID: '4', comment: 'x' },
		{ comment_post_ID: '2147483647', comment_parent: '2147483647', author: 'a'.repeat( 245 ), email: 'a'.repeat( 100 ), url: 'a'.repeat( 200 ), comment: 'x'.repeat( 6000 ), offprint_hp: 'h'.repeat( 500 ) },
		// what a paste can bring: each is cleaned here, so the check has nothing to refuse
		{ comment_post_ID: '4', author: 'Ada\tLovelace\u{202E}', email: ' ada@example.com\n', url: 'https://www.example.com/\u{2028}', comment: 'a\u0000b\u001bc\r\nd\u{2028}e' },
		{ comment_post_ID: '4', author: 'Ada' + String.fromCharCode( 0xd83d ), comment: 'x' + String.fromCharCode( 0xdc00 ) + 'y', offprint_hp: '\u{1F600}'.repeat( 30 ) },
	];
	for ( const values of cases ) {
		const { fields, problem } = commentFields( values, 42 );
		assert.strictEqual( problem, '' );
		const r = macCheck( padded( envelope( 'comment', fields, { page: '/hello/' } ) ) );
		assert.strictEqual( r.status, 0, r.err );
		assert.deepStrictEqual( JSON.parse( r.out ).fields, fields );
	}
	// and a page path the check would refuse is never sent as it is
	const r = macCheck( padded( envelope( 'comment', commentFields( cases[ 1 ], 1 ).fields, { page: '//www.example.com/x' } ) ) );
	assert.strictEqual( r.status, 0, r.err );
	assert.strictEqual( JSON.parse( r.out ).page, '/' );
} );

test( 'what is posted is the nonce, then the ciphertext, and nothing travels with it', async () => {
	const { body, send } = await transport();
	const { workOk, NONCE_BYTES } = await pow();
	const ciphertext = new TextEncoder().encode( 'a ciphertext' );
	const bytes = await body( ciphertext, 8 );
	assert.strictEqual( bytes.length, NONCE_BYTES + ciphertext.length );
	assert.deepStrictEqual( Array.from( bytes.slice( NONCE_BYTES ) ), Array.from( ciphertext ) );
	assert.strictEqual( await workOk( ciphertext, bytes.slice( 0, NONCE_BYTES ), 8 ), true );
	const calls = [];
	const fetcher = ( status ) => async ( url, init ) => { calls.push( { url, init } ); return { status }; };
	assert.strictEqual( await send( '/_pigeonhole', bytes, fetcher( 204 ) ), true );
	assert.strictEqual( await send( '/_pigeonhole', bytes, fetcher( 200 ) ), false );
	assert.strictEqual( await send( '/_pigeonhole', bytes, fetcher( 500 ) ), false );
	assert.strictEqual( calls[ 0 ].url, '/_pigeonhole' );
	assert.deepStrictEqual( Object.keys( calls[ 0 ].init ).sort(), [ 'body', 'cache', 'credentials', 'method', 'redirect', 'referrerPolicy' ] );
	assert.strictEqual( calls[ 0 ].init.method, 'POST' );
	assert.strictEqual( calls[ 0 ].init.credentials, 'omit' );
	assert.strictEqual( calls[ 0 ].init.referrerPolicy, 'no-referrer' );
	assert.strictEqual( calls[ 0 ].init.redirect, 'error' );
	assert.strictEqual( calls[ 0 ].init.body, bytes );
} );

// ---- the built script, as a page runs it ------------------------------------------------------------------------------

// A form as the script uses it: its fields by name, the line under it, its button.
function fakeForm( values ) {
	const made = [];
	const elements = {};
	for ( const [ name, value ] of Object.entries( values ) ) {
		// a field as a page has it: its value, whether the site asks for it, and the browser's own word on it
		elements[ name ] = typeof value === 'object' ? value : { value };
	}
	const button = { disabled: false };
	const form = {
		elements, button, made,
		ownerDocument: {
			location: { pathname: '/hello-comments/', origin: 'https://www.example.com' },
			createElement: ( tag ) => ( { tag, className: '', textContent: '', attributes: {}, setAttribute( k, v ) { this.attributes[ k ] = v; } } ),
		},
		querySelector: ( selector ) => {
			if ( selector === '[type="submit"]' ) { return button; }
			if ( selector === '.offprint-pigeonhole-status' ) { return made[ 0 ] || null; }
			const named = /^\[name="([^"]+)"\]$/.exec( selector );
			if ( named ) { return elements[ named[ 1 ] ] || null; }
			return null;
		},
		append: ( el ) => made.push( el ),
	};
	return form;
}
const GOOD = { comment_post_ID: '4', comment_parent: '0', author: 'Ada', email: 'ada@example.com', url: '', comment: 'MARKER-ZX81 a comment', offprint_hp: '' };
const CONFIG = { path: '/_pigeonhole', recipients: [ DAILY, RECOVERY ], bits: 8 };

// Runs FN with the page's fetch replaced by one that notes each call and answers STATUS (or throws, for 0).
async function withFetch( status, fn ) {
	const calls = [];
	const real = globalThis.fetch;
	globalThis.fetch = async ( url, init ) => { calls.push( { url, init } ); if ( status === 0 ) { throw new TypeError( 'network' ); } return { status }; };
	try { await fn( calls ); } finally { globalThis.fetch = real; }
}

test( 'built: a submission is encrypted to every key, and is one size for each number of keys', async () => {
	const { seal } = await built();
	const plain = new Uint8Array( 8192 ).fill( 0x20 );
	const one = await seal( plain, [ DAILY ] );
	const two = await seal( plain, [ DAILY, RECOVERY ] );
	assert.strictEqual( new TextDecoder().decode( one.slice( 0, 32 ) ), 'age-encryption.org/v1\n-> X25519 ' );
	// The two sizes the pigeonhole takes, and no other: the real age makes the same (tests/pigeonhole-real.sh opens them).
	assert.strictEqual( one.length, 8392 );
	assert.strictEqual( two.length, 8490 );
	assert.notDeepStrictEqual( Array.from( await seal( plain, [ DAILY ] ) ), Array.from( one ), 'no two encryptions are the same' );
	await assert.rejects( seal( plain, [ 'age1' + 'q'.repeat( 58 ) ] ), 'a key that is no key is refused, not skipped' );
} );

test( 'built: a comment is encrypted, proved and posted, and the visitor is told', async () => {
	const { submit, SAYS } = await built();
	const { workOk, NONCE_BYTES } = await pow();
	const form = fakeForm( GOOD );
	await withFetch( 204, async ( calls ) => {
		await submit( form, CONFIG, Date.now() - 42000 );
		assert.strictEqual( calls.length, 1 );
		// the path on the page's own origin, written whole: a <base> element in the page can't send it elsewhere
		assert.strictEqual( calls[ 0 ].url, 'https://www.example.com/_pigeonhole' );
		const body = calls[ 0 ].init.body;
		assert.strictEqual( body.length, NONCE_BYTES + 8490 );
		assert.strictEqual( await workOk( body.slice( NONCE_BYTES ), body.slice( 0, NONCE_BYTES ), 8 ), true );
		assert.ok( ! Buffer.from( body ).includes( 'MARKER-ZX81' ), 'nothing readable is posted' );
		assert.ok( ! Buffer.from( body ).includes( 'ada@example.com' ) );
	} );
	assert.strictEqual( form.made.length, 1 );
	assert.strictEqual( form.made[ 0 ].textContent, SAYS.sent );
	assert.strictEqual( form.made[ 0 ].attributes.role, 'status' );
	assert.strictEqual( form.elements.comment.value, '', 'the text is cleared' );
	assert.strictEqual( form.elements.author.value, 'Ada', 'the name is kept' );
	assert.strictEqual( form.button.disabled, false );
} );

for ( const [ name, status ] of [ [ 'the pigeonhole refuses it', 429 ], [ 'the pigeonhole answers 200, which is not its answer', 200 ], [ 'the network fails', 0 ] ] ) {
	test( `built: when ${ name }, the visitor is told and what they wrote is kept`, async () => {
		const { submit, SAYS } = await built();
		const form = fakeForm( GOOD );
		await withFetch( status, async ( calls ) => {
			await submit( form, CONFIG, Date.now() - 42000 );
			assert.strictEqual( calls.length, 1 );
		} );
		assert.strictEqual( form.made[ 0 ].textContent, SAYS.failed );
		assert.strictEqual( form.elements.comment.value, 'MARKER-ZX81 a comment' );
		assert.strictEqual( form.button.disabled, false );
		// and the next try is not taken for a second press
		await withFetch( 204, async ( calls ) => {
			await submit( form, CONFIG, Date.now() - 42000 );
			assert.strictEqual( calls.length, 1 );
		} );
		assert.strictEqual( form.made[ 0 ].textContent, SAYS.sent );
	} );
}

test( 'built: nothing is posted for an empty comment, or one too long', async () => {
	const { submit, SAYS } = await built();
	await withFetch( 204, async ( calls ) => {
		const empty = fakeForm( { ...GOOD, comment: '  \n ' } );
		await submit( empty, CONFIG, Date.now() );
		assert.strictEqual( empty.made[ 0 ].textContent, SAYS.empty );
		const long = fakeForm( { ...GOOD, comment: 'x'.repeat( 6001 ) } );
		await submit( long, CONFIG, Date.now() );
		assert.strictEqual( long.made[ 0 ].textContent, SAYS.long );
		assert.strictEqual( long.elements.comment.value.length, 6001, 'what they wrote is kept' );
		const quotes = fakeForm( { ...GOOD, comment: '"'.repeat( 5000 ) } );
		await submit( quotes, CONFIG, Date.now() );
		assert.strictEqual( quotes.made[ 0 ].textContent, SAYS.long );
		assert.strictEqual( calls.length, 0 );
	} );
} );

test( 'built: a name or an address the site asks for, and WordPress would refuse, is asked for before anything is sent', async () => {
	const { submit, SAYS } = await built();
	const asked = ( value, valid = true ) => ( { value, required: true, checkValidity: () => valid } );
	await withFetch( 204, async ( calls ) => {
		const noName = fakeForm( { ...GOOD, author: asked( '  ' ), email: asked( 'ada@example.com' ) } );
		await submit( noName, CONFIG, Date.now() - 5000 );
		assert.strictEqual( noName.made[ 0 ].textContent, SAYS.missing );
		const badEmail = fakeForm( { ...GOOD, author: asked( 'Ada' ), email: asked( 'not an address', false ) } );
		await submit( badEmail, CONFIG, Date.now() - 5000 );
		assert.strictEqual( badEmail.made[ 0 ].textContent, SAYS.missing );
		assert.strictEqual( badEmail.elements.comment.value, 'MARKER-ZX81 a comment', 'what they wrote is kept' );
		// a theme that marks a field the older way
		const aria = fakeForm( { ...GOOD, author: { value: '', getAttribute: ( n ) => ( n === 'aria-required' ? 'true' : null ) } } );
		await submit( aria, CONFIG, Date.now() - 5000 );
		assert.strictEqual( aria.made[ 0 ].textContent, SAYS.missing );
		assert.strictEqual( calls.length, 0 );
		// a site that asks for neither takes a comment with neither
		const free = fakeForm( { ...GOOD, author: '', email: '' } );
		await submit( free, CONFIG, Date.now() - 5000 );
		assert.strictEqual( free.made[ 0 ].textContent, SAYS.sent );
		assert.strictEqual( calls.length, 1 );
	} );
} );

test( 'built: a second press while one is being sent does nothing', async () => {
	const { submit } = await built();
	const form = fakeForm( GOOD );
	await withFetch( 204, async ( calls ) => {
		const first = submit( form, CONFIG, Date.now() - 5000 );
		const second = submit( form, CONFIG, Date.now() - 5000 );
		await Promise.all( [ first, second ] );
		assert.strictEqual( calls.length, 1 );
	} );
} );

test( 'built: a key that is no key posts nothing, and the visitor is told it failed', async () => {
	const { submit, SAYS } = await built();
	const form = fakeForm( GOOD );
	await withFetch( 204, async ( calls ) => {
		await submit( form, { ...CONFIG, recipients: [ 'age1' + 'q'.repeat( 58 ) ] }, Date.now() - 5000 );
		assert.strictEqual( calls.length, 0 );
	} );
	assert.strictEqual( form.made[ 0 ].textContent, SAYS.failed );
	assert.strictEqual( form.elements.comment.value, 'MARKER-ZX81 a comment' );
} );

// ---- a form a forms plugin made (plugin/offprint/src/Forms.php), as its description says ------------------------------

// A description as Form_Description.php prints one: form 3 of the handler my-forms (tests/fixtures/forms-standin).
const SAYS = {
	required: 'This field is required.', email: 'Enter an email address.', url: 'Enter a web address.', number: 'Enter a number.',
	long: 'This is too long.', choice: 'Choose one of the options.', mismatch: 'These do not match.', sending: 'Sending…',
	failed: 'It could not be sent. Try again.',
};
const DESCRIPTION = {
	handler: 'my-forms', form: '3', contract: 1,
	fields: [
		{ name: 'input_1', label: 'Name', type: 'line', required: true, max: 100, container: 'field_3_1' },
		{ name: 'input_2', label: 'Email', type: 'email', required: true, container: 'field_3_2' },
		{ name: 'input_3', label: 'Message', type: 'text', required: true, max: 2000, container: 'field_3_3', message_at: 'after-label' },
		{ inputs: [ 'input_4.1', 'input_4.2' ], label: 'Topics', type: 'any-of', container: 'field_3_4' },
	],
	says: SAYS,
	marks: { field_error: 'my-forms-error', message: 'my-forms-message' },
	confirmation: { type: 'message' },
};
const FORM_CONFIG = { path: '/_pigeonhole', recipients: [ DAILY ], bits: 8 };

// An object as JSON writes it: values are made with no prototype (so a name such as __proto__ is a name like any
// other), and are compared as what is sent.
const asSent = ( o ) => JSON.parse( JSON.stringify( o ) );

// What read(name) answers for a table of name to value ('text', or { value, checked, shown }); it notes each name asked.
function reads( table ) {
	const asked = [];
	const read = ( name ) => {
		asked.push( name );
		const v = table[ name ];
		if ( v === undefined ) {
			return null;
		}
		return typeof v === 'string' ? { value: v, checked: null, shown: true } : { value: '', checked: null, shown: true, ...v };
	};
	read.asked = asked;
	return read;
}

test( 'form: each kind of field is checked, and each problem says its own word', async () => {
	const { checkFields } = await forms();
	const says = ( field, table ) => checkFields( { ...DESCRIPTION, fields: [ field ] }, reads( table ) ).problems.map( ( p ) => p.says );
	const line = { name: 'a', label: 'A', type: 'line' };
	assert.deepStrictEqual( says( { ...line, required: true }, { a: '' } ), [ 'required' ] );
	assert.deepStrictEqual( says( { ...line, required: true }, { a: ' \t ' } ), [ 'required' ], 'what is only space is empty' );
	assert.deepStrictEqual( says( line, { a: '' } ), [], 'a field not asked for may be empty' );
	assert.deepStrictEqual( says( { ...line, max: 3 }, { a: 'abcd' } ), [ 'long' ] );
	assert.deepStrictEqual( says( { ...line, max: 3 }, { a: 'ab\u{1F600}' } ), [], 'max counts characters, not what JavaScript counts' );
	assert.deepStrictEqual( says( { ...line, max: 3 }, { a: 'éé' } ), [], 'nor bytes' );
	const email = { name: 'a', label: 'A', type: 'email' };
	for ( const bad of [ 'nope', 'a@b', 'a b@example.com', '@example.com', 'a@example..com' ] ) {
		assert.deepStrictEqual( says( email, { a: bad } ), [ 'email' ], bad );
	}
	assert.deepStrictEqual( says( email, { a: 'ada@example.com' } ), [] );
	const url = { name: 'a', label: 'A', type: 'url' };
	for ( const bad of [ 'example.com', 'javascript:alert(1)', 'ftp://example.com/', 'https://' ] ) {
		assert.deepStrictEqual( says( url, { a: bad } ), [ 'url' ], bad );
	}
	assert.deepStrictEqual( says( url, { a: 'https://www.example.com/a?b' } ), [] );
	const number = { name: 'a', label: 'A', type: 'number', min: 1, max: 10 };
	for ( const bad of [ 'x', '1e', '0x5', '0', '11', '10.5', '-1' ] ) {
		assert.deepStrictEqual( says( number, { a: bad } ), [ 'number' ], bad );
	}
	for ( const good of [ '1', '10', '5.5', '+3' ] ) {
		assert.deepStrictEqual( says( number, { a: good } ), [], good );
	}
	assert.deepStrictEqual( says( { name: 'a', label: 'A', type: 'number' }, { a: '-2.5' } ), [], 'with no min or max, any number' );
	const oneOf = { name: 'a', label: 'A', type: 'one-of', options: [ 'red', 'blue' ] };
	assert.deepStrictEqual( says( oneOf, { a: 'green' } ), [ 'choice' ] );
	assert.deepStrictEqual( says( oneOf, { a: 'blue' } ), [] );
	const anyOf = { inputs: [ 'b.1', 'b.2' ], label: 'B', type: 'any-of', required: true };
	assert.deepStrictEqual( says( anyOf, { 'b.1': { value: 'x', checked: false }, 'b.2': { value: 'y', checked: false } } ), [ 'required' ] );
	assert.deepStrictEqual( says( anyOf, { 'b.1': { value: 'x', checked: false }, 'b.2': { value: 'y', checked: true } } ), [] );
	const sameAs = { inputs: [ 'c', 'c_again' ], label: 'C', type: 'same-as', required: true };
	assert.deepStrictEqual( says( sameAs, { c: 'ada@example.com', c_again: 'ada@example.org' } ), [ 'mismatch' ] );
	assert.deepStrictEqual( says( sameAs, { c: 'ada@example.com', c_again: '' } ), [ 'mismatch' ] );
	assert.deepStrictEqual( says( sameAs, { c: 'ada@example.com', c_again: ' ada@example.com' } ), [] );
	assert.deepStrictEqual( says( sameAs, { c: '', c_again: '' } ), [ 'required' ] );
	const check = { name: 'd', label: 'D', type: 'check', required: true };
	assert.deepStrictEqual( says( check, { d: { value: 'yes', checked: false } } ), [ 'required' ] );
	assert.deepStrictEqual( says( check, { d: { value: 'yes', checked: true } } ), [] );
	// in the description's order, each naming its field
	const { problems } = checkFields( DESCRIPTION, reads( { input_1: '', input_2: 'nope', input_3: 'hi' } ) );
	assert.deepStrictEqual( problems.map( ( p ) => p.says ), [ 'required', 'email' ] );
	assert.strictEqual( problems[ 0 ].field, DESCRIPTION.fields[ 0 ] );
	assert.strictEqual( problems[ 1 ].field, DESCRIPTION.fields[ 1 ] );
} );

test( 'form: a field that is not shown is neither checked nor sent; shown again, it is both', async () => {
	const { checkFields } = await forms();
	const hidden = checkFields( DESCRIPTION, reads( { input_1: { value: '', shown: false }, input_2: { value: 'x@example.com', shown: false }, input_3: 'hi' } ) );
	assert.deepStrictEqual( hidden.problems, [] );
	assert.deepStrictEqual( asSent( hidden.values ), { input_3: 'hi' } );
	const shown = checkFields( DESCRIPTION, reads( { input_1: '', input_2: 'x@example.com', input_3: 'hi' } ) );
	assert.deepStrictEqual( shown.problems.map( ( p ) => p.says ), [ 'required' ] );
	assert.deepStrictEqual( asSent( shown.values ), { input_2: 'x@example.com', input_3: 'hi' } );
	// a field of several inputs: only the inputs shown are read; with none shown, the field is not checked
	const topics = { ...DESCRIPTION, fields: [ { inputs: [ 'b.1', 'b.2' ], label: 'B', type: 'any-of', required: true } ] };
	const none = { 'b.1': { value: 'x', checked: true, shown: false }, 'b.2': { value: 'y', checked: false, shown: false } };
	assert.deepStrictEqual( asSent( checkFields( topics, reads( none ) ) ), { values: {}, problems: [] } );
	const half = { 'b.1': { value: 'x', checked: true, shown: false }, 'b.2': { value: 'y', checked: false } };
	assert.deepStrictEqual( checkFields( topics, reads( half ) ).problems.map( ( p ) => p.says ), [ 'required' ] );
	// and a field the page has no element for is as one not shown: the forms plugin checks it again when it is collected
	assert.deepStrictEqual( asSent( checkFields( topics, reads( {} ) ) ), { values: {}, problems: [] } );
} );

test( 'form: a field with a container is shown when its container is, whatever its inputs\' own boxes say', async () => {
	const { checkFields } = await forms();
	const agree = { ...DESCRIPTION, fields: [ { name: 'agree', label: 'I agree', type: 'check', required: true, container: 'field_3_5' } ] };
	const asked = [];
	const container = ( shown ) => ( id ) => { asked.push( id ); return shown; };
	// a checkbox styled away behind its label: its own box is not shown, its container is
	const styled = ( checked ) => reads( { agree: { value: 'yes', checked, shown: false } } );
	assert.deepStrictEqual( checkFields( agree, styled( false ), container( true ) ).problems.map( ( p ) => p.says ), [ 'required' ] );
	assert.deepStrictEqual( asSent( checkFields( agree, styled( true ), container( true ) ).values ), { agree: 'yes' } );
	assert.deepStrictEqual( asked, [ 'field_3_5', 'field_3_5' ] );
	// the container hidden (the forms plugin's conditional logic): not checked, not sent, though the input reads as shown
	assert.deepStrictEqual( asSent( checkFields( agree, reads( { agree: { value: 'yes', checked: false } } ), container( false ) ) ), { values: {}, problems: [] } );
	assert.deepStrictEqual( asSent( checkFields( agree, reads( { agree: { value: 'yes', checked: true } } ), container( false ) ) ), { values: {}, problems: [] } );
	// a container the form doesn't have (null), or no way to ask: judged by the inputs, as a field with no container is
	assert.deepStrictEqual( asSent( checkFields( agree, styled( true ), container( null ) ) ), { values: {}, problems: [] } );
	assert.deepStrictEqual( asSent( checkFields( agree, styled( true ) ) ), { values: {}, problems: [] } );
	assert.deepStrictEqual( asSent( checkFields( agree, reads( { agree: { value: 'yes', checked: true } } ), container( null ) ).values ), { agree: 'yes' } );
} );

test( 'form: a field named __proto__ is a name like any other, sent and taken', async () => {
	const { checkFields, formFields } = await forms();
	const { envelope, padded, FORM_BYTES } = await transport();
	const d = { ...DESCRIPTION, fields: [ { name: '__proto__', label: 'P', type: 'line', required: true }, { name: 'b', label: 'B', type: 'line' } ] };
	const table = new Map( [ [ '__proto__', 'typed' ], [ 'b', 'x' ] ] );
	const read = ( name ) => ( table.has( name ) ? { value: table.get( name ), checked: null, shown: true } : null );
	const { values, problems } = checkFields( d, read );
	assert.deepStrictEqual( problems, [] );
	assert.strictEqual( Object.hasOwn( values, '__proto__' ), true );
	assert.strictEqual( values.__proto__, 'typed' );
	const fields = formFields( d, values, '', 5 );
	assert.strictEqual( Object.hasOwn( fields.values, '__proto__' ), true );
	const plain = padded( envelope( 'form', fields, { page: '/contact/' } ), FORM_BYTES );
	assert.ok( new TextDecoder().decode( plain ).includes( '"values":{"__proto__":"typed","b":"x"}' ) );
	const r = macCheck( plain );
	assert.strictEqual( r.status, 0, r.err );
	assert.ok( r.out.includes( '"values":{"__proto__":"typed","b":"x"}' ), r.out );
	// and empty, it is asked for
	table.set( '__proto__', '' );
	assert.deepStrictEqual( checkFields( d, read ).problems.map( ( p ) => p.says ), [ 'required' ] );
} );

test( 'form: values are cleaned as the transport cleans them, and nothing undescribed is read', async () => {
	const { checkFields } = await forms();
	const read = reads( {
		input_1: ' Ada\tLovelace\u{202E}\n', input_2: ' ada@example.com ', input_3: ' one\r\ntwo\n\tthree\u0000\u001b \n',
		'input_4.1': { value: 'news', checked: true }, 'input_4.2': { value: 'events', checked: false },
		my_forms_token: 'SECRET-HIDDEN', offprint_hp: 'filled',
	} );
	const { values, problems } = checkFields( DESCRIPTION, read );
	assert.deepStrictEqual( problems, [] );
	assert.deepStrictEqual( asSent( values ), { input_1: 'Ada Lovelace', input_2: 'ada@example.com', input_3: 'one\r\ntwo\n\tthree', 'input_4.1': 'news' } );
	assert.deepStrictEqual( read.asked, [ 'input_1', 'input_2', 'input_3', 'input_4.1', 'input_4.2' ], 'only the described names are read' );
	// a text of many lines keeps its line ends; what lib/pigeonhole.php refuses in a form's value goes: a line or
	// paragraph separator becomes a line end, a character that turns the direction of the text a space
	const text = checkFields( DESCRIPTION, reads( { input_1: 'a', input_2: 'a@example.com', input_3: 'one\u{2028}two\u{2029}three \u{202E}four\u{2066}' } ) );
	assert.strictEqual( text.values.input_3, 'one\ntwo\nthree  four' );
} );

test( 'form: a submission\'s fields, padded to a form\'s size, are what the Mac\'s check takes', async () => {
	const { checkFields, formFields } = await forms();
	const { envelope, padded, PLAIN_BYTES, FORM_BYTES } = await transport();
	assert.strictEqual( FORM_BYTES, 32768 );
	const { values } = checkFields( DESCRIPTION, reads( {
		input_1: 'Zoë \u{1F600}' + String.fromCharCode( 0xd83d ), input_2: 'zoe@example.com',
		input_3: 'A message — with ünïcode, <b>markup</b> & "quotes".\nA second line\u{2028}and \u{202E}a turn\u0000.',
		'input_4.1': { value: 'news', checked: true }, 'input_4.2': { value: 'events', checked: true },
	} ) );
	const fields = formFields( DESCRIPTION, values, 'h'.repeat( 500 ), 41.9 );
	assert.deepStrictEqual( Object.keys( fields ), [ 'handler', 'form', 'hp', 'elapsed', 'values' ] );
	assert.strictEqual( fields.handler, 'my-forms' );
	assert.strictEqual( fields.form, '3' );
	assert.strictEqual( fields.hp, 'h'.repeat( 50 ), 'a filled hidden field is kept, short, as a comment\'s' );
	assert.strictEqual( fields.elapsed, 41 );
	assert.strictEqual( formFields( DESCRIPTION, values, '', -3 ).elapsed, 0 );
	const plain = padded( envelope( 'form', fields, { page: '/contact/' } ), FORM_BYTES );
	assert.strictEqual( plain.length, 32768 );
	const r = macCheck( plain );
	assert.strictEqual( r.status, 0, r.err );
	assert.deepStrictEqual( JSON.parse( r.out ).fields, asSent( fields ) );
	// a comment is padded to its own size still, and a form's fields too long for a form's are null
	assert.strictEqual( padded( envelope( 'comment', {} ) ).length, PLAIN_BYTES );
	assert.strictEqual( padded( envelope( 'form', { ...fields, values: { a: 'x'.repeat( 32768 ) } } ), FORM_BYTES ), null );
} );

test( 'form: a description the script can use, and a redirect it can follow', async () => {
	const { usable, redirectAddress } = await forms();
	assert.strictEqual( usable( DESCRIPTION ), true );
	assert.strictEqual( usable( JSON.parse( JSON.stringify( DESCRIPTION ) ) ), true );
	const field = ( change ) => ( { ...DESCRIPTION, fields: [ { ...DESCRIPTION.fields[ 0 ], ...change } ] } );
	const without = ( o, key ) => Object.fromEntries( Object.entries( o ).filter( ( [ k ] ) => k !== key ) );
	for ( const [ why, d ] of [
		[ 'not an object', null ], [ 'a list', [ DESCRIPTION ] ], [ 'text', 'DESCRIPTION' ],
		[ 'another contract', { ...DESCRIPTION, contract: 2 } ], [ 'no contract', without( DESCRIPTION, 'contract' ) ],
		[ 'a handler that is not a name', { ...DESCRIPTION, handler: 'My Forms' } ], [ 'a form that is not a name', { ...DESCRIPTION, form: '3"]' } ],
		[ 'no fields', { ...DESCRIPTION, fields: [] } ], [ 'fields not a list', { ...DESCRIPTION, fields: {} } ],
		[ 'a name that is not one', field( { name: 'input"] , *' } ) ], [ 'a name too long', field( { name: 'a'.repeat( 81 ) } ) ],
		[ 'a name and inputs', field( { inputs: [ 'a', 'b' ] } ) ], [ 'inputs that are not names', { ...DESCRIPTION, fields: [ { inputs: [ 'a', 'b c' ], type: 'any-of' } ] } ],
		[ 'a type it does not know', field( { type: 'file' } ) ], [ 'a container that is not an id', field( { container: '#x, body' } ) ],
		// a choice of several is made of its inputs, each sent under its own name: one name for several would send one
		[ 'a choice of several with one name', { ...DESCRIPTION, fields: [ { name: 'colours', type: 'any-of', options: [ 'red', 'blue' ] } ] } ],
		[ 'a choice of several with one name and no options', { ...DESCRIPTION, fields: [ { name: 'colours', type: 'any-of' } ] } ],
		[ 'options that are not text', field( { type: 'one-of', options: [ 1 ] } ) ],
		[ 'options on a line', field( { options: [ 'a' ] } ) ], [ 'a max that is not a number', field( { max: '5' } ) ],
		[ 'more than 200 names', { ...DESCRIPTION, fields: Array.from( { length: 101 }, ( _, i ) => ( { inputs: [ `a${ i }`, `b${ i }` ], type: 'any-of' } ) ) } ],
		[ 'no says', without( DESCRIPTION, 'says' ) ], [ 'a say missing', { ...DESCRIPTION, says: without( SAYS, 'failed' ) } ],
		[ 'a say that is not text', { ...DESCRIPTION, says: { ...SAYS, long: 5 } } ],
		[ 'a mark that is not a class name', { ...DESCRIPTION, marks: { field_error: 'a.b', message: 'm' } } ],
		// a mark is 1 to 4 class names, one space apart, as Form_Description.php holds it
		...[ 'a b c d e', 'a  b', ' a b', 'a b ', 'a\tb', 'a\nb', 'a\n', '', ' ', `a ${ 'b'.repeat( 62 ) }`, 'a 1b', [ 'a', 'b' ], null ].map(
			( mark ) => [ `a mark of ${ JSON.stringify( mark ) }`, { ...DESCRIPTION, marks: { field_error: 'e', message: mark } } ] ),
		[ 'a field_error of two split by a tab', { ...DESCRIPTION, marks: { field_error: 'a\tb', message: 'm' } } ],
		[ 'a confirmation of no kind', { ...DESCRIPTION, confirmation: { type: 'popup' } } ],
		[ 'a redirect with no path', { ...DESCRIPTION, confirmation: { type: 'redirect' } } ],
	] ) {
		assert.strictEqual( usable( d ), false, why );
	}
	assert.strictEqual( usable( without( DESCRIPTION, 'marks' ) ), true, 'marks may be left out' );
	// a forms plugin's theme may style a message only when it has two classes (Gravity Forms' does)
	const marks = { field_error: 'gfield_error has-error', message: 'gfield_description gfield_validation_message' };
	assert.strictEqual( usable( { ...DESCRIPTION, marks } ), true, 'a mark of two class names' );
	assert.strictEqual( usable( { ...DESCRIPTION, marks: { field_error: 'e', message: `a b-c _d ${ 'e'.repeat( 61 ) }` } } ), true, 'a mark of four' );
	const origin = 'https://www.example.com';
	assert.strictEqual( redirectAddress( '/thanks/', origin ), 'https://www.example.com/thanks/' );
	assert.strictEqual( redirectAddress( '/thanks/?a=1#b', origin ), 'https://www.example.com/thanks/?a=1#b' );
	// (a path with a backslash is refused even where the browser would keep it on the origin: Form_Description.php
	// refuses one, so no description the page may carry has one)
	for ( const elsewhere of [ '//example.com/', '/\\example.com/', '/\t/example.com/', 'https://example.com/', 'thanks/', '/a\\b', '', null, 5 ] ) {
		assert.strictEqual( redirectAddress( elsewhere, origin ), '', String( elsewhere ) );
	}
} );

// The page of form 3, as Forms.php and the stand-in integration print it: its fields in containers, a hidden input of
// the forms plugin's own, the field no person sees, the button; then the words it shows once sent, hidden.
function contactPage( { name = 'Ada', email = 'ada@example.com', message = 'MARKER-FORM hello', topics = [ 'news' ] } = {} ) {
	const { h } = dom;
	const box = ( value, on ) => h( 'input', { type: 'checkbox', name: `input_4.${ value === 'news' ? 1 : 2 }`, value, ...( on ? { checked: '' } : {} ) } );
	const form = h( 'form', { action: '/_pigeonhole', method: 'dialog', novalidate: '', 'data-offprint-form': 'my-forms:3', id: 'my-forms-3' },
		h( 'p', { id: 'field_3_1' }, h( 'label', { for: 'i1' }, 'Name' ), h( 'input', { id: 'i1', name: 'input_1', value: name } ) ),
		h( 'p', { id: 'field_3_2' }, h( 'label', { for: 'i2' }, 'Email' ), h( 'input', { id: 'i2', type: 'email', name: 'input_2', value: email, 'aria-describedby': 'hint_2' } ) ),
		h( 'p', { id: 'field_3_3' }, h( 'label', { for: 'i3' }, 'Message' ), h( 'span', {}, 'Say anything.' ), h( 'textarea', { id: 'i3', name: 'input_3' }, message ) ),
		h( 'fieldset', { id: 'field_3_4' }, h( 'legend', {}, 'Topics' ), box( 'news', topics.includes( 'news' ) ), box( 'events', topics.includes( 'events' ) ) ),
		h( 'input', { type: 'hidden', name: 'my_forms_token', value: 'SECRET-HIDDEN' } ),
		h( 'p', { 'aria-hidden': 'true' }, h( 'input', { type: 'text', name: 'offprint_hp', value: '' } ) ),
		h( 'button', { type: 'submit' }, 'Send' ) );
	const confirmation = h( 'div', { hidden: '', 'data-offprint-form-confirmation': 'my-forms:3' }, h( 'p', {}, 'Thanks: it has been sent.' ) );
	const doc = dom.page( form, confirmation );
	const named = ( n ) => form.querySelector( `[name="${ n }"]` );
	return { doc, form, confirmation, named, button: form.querySelector( 'button' ), byId: ( id ) => doc.getElementById( id ) };
}

// Runs FN with DOC as the page, and the page's fetch answering STATUS (0: it throws), noting each call.
async function onPage( doc, status, fn ) {
	const undo = dom.install( doc );
	try {
		await withFetch( status, fn );
	} finally {
		undo();
	}
}

// What the script put on the page: its messages, by the class the description names.
const messages = ( node ) => node.querySelectorAll( '.my-forms-message' );
const status = ( form ) => form.querySelector( '.offprint-pigeonhole-status' );

test( 'built: a form with problems sends nothing; each is said where the description puts it, and goes once fixed', async () => {
	const { submitForm } = await built();
	const p = contactPage( { name: '', email: 'not an address', message: '' } );
	await onPage( p.doc, 204, async ( calls ) => {
		await submitForm( p.form, DESCRIPTION, FORM_CONFIG, Date.now() - 42000 );
		assert.strictEqual( calls.length, 0, 'nothing is sent' );
		assert.strictEqual( messages( p.form ).length, 3 );
		// in the container, at its end
		const name = p.byId( 'field_3_1' );
		const said = name.childNodes[ name.childNodes.length - 1 ];
		assert.strictEqual( said.textContent, SAYS.required );
		assert.ok( said.classList.contains( 'my-forms-message' ) );
		assert.ok( name.classList.contains( 'my-forms-error' ) );
		assert.strictEqual( p.byId( 'field_3_2' ).childNodes[ 2 ].textContent, SAYS.email );
		// message_at after-label: right after the container's first label, before what follows it
		const text = p.byId( 'field_3_3' );
		assert.strictEqual( text.childNodes[ 0 ].localName, 'label' );
		assert.strictEqual( text.childNodes[ 1 ].textContent, SAYS.required );
		assert.strictEqual( text.childNodes[ 2 ].localName, 'span' );
		// each failing input is marked invalid, and described by its message (its own description kept)
		assert.strictEqual( p.named( 'input_1' ).getAttribute( 'aria-invalid' ), 'true' );
		assert.strictEqual( p.named( 'input_1' ).getAttribute( 'aria-describedby' ), said.id );
		assert.match( said.id, /^[A-Za-z][A-Za-z0-9_-]*$/ );
		assert.strictEqual( p.named( 'input_2' ).getAttribute( 'aria-describedby' ), `hint_2 ${ p.byId( 'field_3_2' ).childNodes[ 2 ].id }` );
		assert.strictEqual( p.named( 'input_4.1' ).getAttribute( 'aria-invalid' ), null, 'a field without a problem is left as it was' );
		assert.strictEqual( p.doc.activeElement, p.named( 'input_1' ), 'the first is focused' );
		assert.strictEqual( p.form.hasAttribute( 'hidden' ), false );
		// fixed, and pressed again: the messages and the marks go, and it is sent
		p.named( 'input_1' ).value = 'Ada';
		p.named( 'input_2' ).value = 'ada@example.com';
		p.named( 'input_3' ).value = 'hello';
		await submitForm( p.form, DESCRIPTION, FORM_CONFIG, Date.now() - 42000 );
		assert.strictEqual( calls.length, 1 );
	} );
	assert.strictEqual( messages( p.doc ).length, 0 );
	assert.strictEqual( p.byId( 'field_3_1' ).classList.contains( 'my-forms-error' ), false );
	assert.strictEqual( p.named( 'input_1' ).getAttribute( 'aria-invalid' ), null );
	assert.strictEqual( p.named( 'input_1' ).getAttribute( 'aria-describedby' ), null );
	assert.strictEqual( p.named( 'input_2' ).getAttribute( 'aria-describedby' ), 'hint_2' );
} );

// Gravity Forms' theme colours a message only when it is both gfield_description and gfield_validation_message: a mark
// may be several class names. The container gets each of field_error's it doesn't have, and the next press takes away
// only those.
test( 'built: a mark of several class names: a message gets them all, a container those it lacks, and loses only those', async () => {
	const { submitForm } = await built();
	const marks = { field_error: 'gfield_error has-error', message: 'gfield_description gfield_validation_message' };
	const d = { ...DESCRIPTION, marks };
	const p = contactPage( { name: '' } );
	p.byId( 'field_3_1' ).setAttribute( 'class', 'gfield gfield_error' );
	await onPage( p.doc, 204, async ( calls ) => {
		await submitForm( p.form, d, FORM_CONFIG, Date.now() - 42000 );
		assert.strictEqual( calls.length, 0 );
		const name = p.byId( 'field_3_1' );
		const said = name.childNodes[ name.childNodes.length - 1 ];
		assert.strictEqual( said.textContent, SAYS.required );
		assert.ok( said.classList.contains( 'gfield_description' ) );
		assert.ok( said.classList.contains( 'gfield_validation_message' ) );
		assert.deepStrictEqual( name.getAttribute( 'class' ).split( ' ' ), [ 'gfield', 'gfield_error', 'has-error' ] );
		// pressed again, still with the problem: the marks are taken away and put back, and none twice
		await submitForm( p.form, d, FORM_CONFIG, Date.now() - 42000 );
		assert.strictEqual( calls.length, 0 );
		assert.deepStrictEqual( name.getAttribute( 'class' ).split( ' ' ), [ 'gfield', 'gfield_error', 'has-error' ] );
		assert.strictEqual( p.form.querySelectorAll( '.gfield_validation_message' ).length, 1 );
		// fixed: only the class the script added goes; the one the forms plugin printed stays
		p.named( 'input_1' ).value = 'Ada';
		await submitForm( p.form, d, FORM_CONFIG, Date.now() - 42000 );
		assert.strictEqual( calls.length, 1 );
	} );
	assert.strictEqual( p.byId( 'field_3_1' ).getAttribute( 'class' ), 'gfield gfield_error' );
	assert.strictEqual( p.doc.querySelectorAll( '.gfield_validation_message' ).length, 0 );
} );

// A browser splits a class attribute on ASCII white space only: a no-break space is part of a class name, so a
// container whose class is "gfield\u00A0gfield_error" does not have gfield_error, and is given it.
test( 'built: a class joined to another by a no-break space is not one the container has', async () => {
	const { submitForm } = await built();
	const d = { ...DESCRIPTION, marks: { field_error: 'gfield_error has-error', message: 'gfield_description' } };
	const p = contactPage( { name: '' } );
	p.byId( 'field_3_1' ).setAttribute( 'class', 'gfield\u00A0gfield_error' );
	await onPage( p.doc, 204, async ( calls ) => {
		await submitForm( p.form, d, FORM_CONFIG, Date.now() - 42000 );
		assert.strictEqual( calls.length, 0 );
		assert.deepStrictEqual( p.byId( 'field_3_1' ).getAttribute( 'class' ).split( ' ' ), [ 'gfield\u00A0gfield_error', 'gfield_error', 'has-error' ] );
		p.named( 'input_1' ).value = 'Ada';
		await submitForm( p.form, d, FORM_CONFIG, Date.now() - 42000 );
		assert.strictEqual( calls.length, 1 );
	} );
	assert.strictEqual( p.byId( 'field_3_1' ).getAttribute( 'class' ), 'gfield\u00A0gfield_error' );
} );

test( 'built: without a container, a field\'s message follows its input, or the last of its inputs', async () => {
	const { submitForm } = await built();
	const plain = { ...DESCRIPTION, marks: undefined, fields: DESCRIPTION.fields.map( ( { container, message_at, ...f } ) => f ) };
	delete plain.marks;
	plain.fields[ 3 ] = { ...plain.fields[ 3 ], required: true };
	const p = contactPage( { name: '', topics: [] } );
	await onPage( p.doc, 204, async ( calls ) => {
		await submitForm( p.form, plain, FORM_CONFIG, Date.now() - 42000 );
		assert.strictEqual( calls.length, 0 );
	} );
	const after = ( element ) => element.parentNode.childNodes[ element.parentNode.childNodes.indexOf( element ) + 1 ];
	assert.strictEqual( after( p.named( 'input_1' ) ).textContent, SAYS.required );
	assert.strictEqual( after( p.named( 'input_4.2' ) ).textContent, SAYS.required );
	assert.strictEqual( p.named( 'input_4.1' ).getAttribute( 'aria-describedby' ), after( p.named( 'input_4.2' ) ).id );
	assert.strictEqual( p.named( 'input_4.2' ).getAttribute( 'aria-invalid' ), 'true' );
} );

test( 'built: a form is encrypted, proved and posted, and its confirmation shown in its place', async () => {
	const { submitForm } = await built();
	const { workOk, NONCE_BYTES } = await pow();
	const p = contactPage();
	await onPage( p.doc, 204, async ( calls ) => {
		await submitForm( p.form, DESCRIPTION, FORM_CONFIG, Date.now() - 42000 );
		assert.strictEqual( calls.length, 1 );
		assert.strictEqual( calls[ 0 ].url, 'https://www.example.com/_pigeonhole' );
		assert.strictEqual( calls[ 0 ].init.method, 'POST' );
		const body = calls[ 0 ].init.body;
		assert.strictEqual( body.length, NONCE_BYTES + 32968, 'a form\'s size, to one key' );
		assert.strictEqual( await workOk( body.slice( NONCE_BYTES ), body.slice( 0, NONCE_BYTES ), 8 ), true );
		assert.ok( ! Buffer.from( body ).includes( 'MARKER-FORM' ), 'nothing readable is posted' );
	} );
	assert.strictEqual( p.form.hasAttribute( 'hidden' ), true, 'the form is hidden' );
	assert.strictEqual( p.confirmation.hasAttribute( 'hidden' ), false, 'its confirmation shown' );
	assert.strictEqual( p.doc.activeElement, p.confirmation );
	assert.strictEqual( p.doc.assigned.length, 0 );
} );

test( 'built: a form whose confirmation is a redirect goes to the path, on the page\'s own origin', async () => {
	const { submitForm } = await built();
	const p = contactPage();
	await onPage( p.doc, 204, async ( calls ) => {
		await submitForm( p.form, { ...DESCRIPTION, confirmation: { type: 'redirect', to: '/thanks/' } }, FORM_CONFIG, Date.now() - 42000 );
		assert.strictEqual( calls.length, 1 );
	} );
	assert.deepStrictEqual( p.doc.assigned, [ 'https://www.example.com/thanks/' ] );
} );

test( 'built: what is shown once sent is settled first: a redirect elsewhere, or no confirmation, sends nothing', async () => {
	const { submitForm } = await built();
	for ( const to of [ '//example.com/', '/\\example.com/', '/\t/example.com/' ] ) {
		const p = contactPage();
		await onPage( p.doc, 204, async ( calls ) => {
			await submitForm( p.form, { ...DESCRIPTION, confirmation: { type: 'redirect', to } }, FORM_CONFIG, Date.now() - 42000 );
			assert.strictEqual( calls.length, 0, JSON.stringify( to ) );
		} );
		assert.strictEqual( status( p.form ).textContent, SAYS.failed );
		assert.deepStrictEqual( p.doc.assigned, [] );
	}
	// a message, and the page has no confirmation for this form (only another form's)
	const p = contactPage();
	p.confirmation.setAttribute( 'data-offprint-form-confirmation', 'my-forms:4' );
	await onPage( p.doc, 204, async ( calls ) => {
		await submitForm( p.form, DESCRIPTION, FORM_CONFIG, Date.now() - 42000 );
		assert.strictEqual( calls.length, 0 );
	} );
	assert.strictEqual( status( p.form ).textContent, SAYS.failed );
	assert.strictEqual( p.form.hasAttribute( 'hidden' ), false );
} );

for ( const [ name, answer ] of [ [ 'the pigeonhole refuses it (413)', 413 ], [ 'the network fails', 0 ] ] ) {
	test( `built: when ${ name }, the form says it failed in its own words, and keeps every value`, async () => {
		const { submitForm } = await built();
		const p = contactPage();
		await onPage( p.doc, answer, async ( calls ) => {
			await submitForm( p.form, DESCRIPTION, FORM_CONFIG, Date.now() - 42000 );
			assert.strictEqual( calls.length, 1 );
		} );
		assert.strictEqual( status( p.form ).textContent, SAYS.failed );
		assert.strictEqual( status( p.form ).getAttribute( 'role' ), 'status' );
		assert.strictEqual( p.named( 'input_1' ).value, 'Ada' );
		assert.strictEqual( p.named( 'input_2' ).value, 'ada@example.com' );
		assert.strictEqual( p.named( 'input_3' ).value, 'MARKER-FORM hello' );
		assert.strictEqual( p.named( 'input_4.1' ).checked, true );
		assert.strictEqual( p.form.hasAttribute( 'hidden' ), false );
		assert.strictEqual( p.confirmation.hasAttribute( 'hidden' ), true );
		assert.strictEqual( p.button.disabled, false );
		// and the next press is a new try, not a second press
		await onPage( p.doc, 204, async ( calls ) => {
			await submitForm( p.form, DESCRIPTION, FORM_CONFIG, Date.now() - 42000 );
			assert.strictEqual( calls.length, 1 );
		} );
		assert.strictEqual( p.form.hasAttribute( 'hidden' ), true );
	} );
}

test( 'built: a second press while a form is being sent does nothing', async () => {
	const { submitForm } = await built();
	const p = contactPage();
	const q = contactPage();
	await onPage( p.doc, 204, async ( calls ) => {
		const first = submitForm( p.form, DESCRIPTION, FORM_CONFIG, Date.now() - 5000 );
		const second = submitForm( p.form, DESCRIPTION, FORM_CONFIG, Date.now() - 5000 );
		// nor a press of another form: one at a time, so no form's values go under another's description
		const third = submitForm( q.form, { ...DESCRIPTION, form: '4' }, FORM_CONFIG, Date.now() - 5000 );
		await Promise.all( [ first, second, third ] );
		assert.strictEqual( calls.length, 1 );
	} );
} );

test( 'built: values within every limit that together are too many bytes are not sent, and the form says so', async () => {
	const { submitForm } = await built();
	const fields = Array.from( { length: 10 }, ( _, i ) => ( { name: `t${ i }`, label: 'T', type: 'text', max: 2000 } ) );
	const { h } = dom;
	const form = h( 'form', { 'data-offprint-form': 'my-forms:3' }, ...fields.map( ( f ) => h( 'textarea', { name: f.name }, 'é'.repeat( 2000 ) ) ) );
	const doc = dom.page( form, h( 'div', { hidden: '', 'data-offprint-form-confirmation': 'my-forms:3' } ) );
	await onPage( doc, 204, async ( calls ) => {
		await submitForm( form, { ...DESCRIPTION, fields }, FORM_CONFIG, Date.now() - 5000 );
		assert.strictEqual( calls.length, 0 );
	} );
	assert.strictEqual( status( form ).textContent, SAYS.long );
	assert.strictEqual( form.querySelector( 'textarea' ).value.length, 2000, 'what they wrote is kept' );
} );

test( 'built: a description the script can\'t use sends nothing, and says it failed when it has the words', async () => {
	const { submitForm } = await built();
	for ( const [ why, d, words ] of [
		[ 'another contract', { ...DESCRIPTION, contract: 2 }, SAYS.failed ],
		[ 'a name that is not one', { ...DESCRIPTION, fields: [ { ...DESCRIPTION.fields[ 0 ], name: 'input_1"], *' } ] }, SAYS.failed ],
		[ 'a choice of several with one name', { ...DESCRIPTION, fields: [ { name: 'input_1', type: 'any-of', options: [ 'Ada' ] } ] }, SAYS.failed ],
		[ 'no words at all', { contract: 1 }, null ],
		[ 'not an object', null, null ],
	] ) {
		const p = contactPage();
		await onPage( p.doc, 204, async ( calls ) => {
			await submitForm( p.form, d, FORM_CONFIG, Date.now() - 5000 );
			assert.strictEqual( calls.length, 0, why );
		} );
		assert.strictEqual( status( p.form ) ? status( p.form ).textContent : null, words, why );
	}
	// nor a page whose pigeonhole block names a path that is not one
	const p = contactPage();
	await onPage( p.doc, 204, async ( calls ) => {
		await submitForm( p.form, DESCRIPTION, { ...FORM_CONFIG, path: '//example.com/x' }, Date.now() - 5000 );
		assert.strictEqual( calls.length, 0 );
	} );
	assert.strictEqual( status( p.form ).textContent, SAYS.failed );
} );

test( 'built: a field the forms plugin hid is not checked, whether or not the browser has checkVisibility', async () => {
	const { submitForm } = await built();
	for ( const old of [ false, true ] ) {
		const p = contactPage( { name: '' } );
		p.byId( 'field_3_1' ).shown = false;   // its conditional logic hid the field
		const saved = dom.FakeElement.prototype.checkVisibility;
		if ( old ) {
			delete dom.FakeElement.prototype.checkVisibility;
		}
		try {
			await onPage( p.doc, 204, async ( calls ) => {
				await submitForm( p.form, DESCRIPTION, FORM_CONFIG, Date.now() - 5000 );
				assert.strictEqual( calls.length, 1, old ? 'by getClientRects' : 'by checkVisibility' );
			} );
		} finally {
			dom.FakeElement.prototype.checkVisibility = saved;
		}
		assert.strictEqual( messages( p.doc ).length, 0 );
	}
} );

test( 'built: a form printed twice on a page finds its own containers and its own confirmation', async () => {
	const { submitForm } = await built();
	const one = contactPage();
	const two = contactPage( { name: '' } );
	// both copies on one page: the same ids in each, a confirmation after each
	const doc = dom.page( one.form, one.confirmation, two.form, two.confirmation );
	await onPage( doc, 204, async ( calls ) => {
		await submitForm( two.form, DESCRIPTION, FORM_CONFIG, Date.now() - 5000 );
		assert.strictEqual( calls.length, 0 );
		assert.strictEqual( messages( one.form ).length, 0, 'not in the first copy\'s container' );
		assert.strictEqual( messages( two.form ).length, 1 );
		assert.ok( two.form.querySelector( '#field_3_1' ).classList.contains( 'my-forms-error' ) );
		two.named( 'input_1' ).value = 'Ada';
		await submitForm( two.form, DESCRIPTION, FORM_CONFIG, Date.now() - 5000 );
		assert.strictEqual( calls.length, 1 );
	} );
	assert.strictEqual( two.confirmation.hasAttribute( 'hidden' ), false, 'its own confirmation is shown' );
	assert.strictEqual( one.confirmation.hasAttribute( 'hidden' ), true, 'not the first copy\'s' );
	assert.strictEqual( one.form.hasAttribute( 'hidden' ), false );
} );

// The smallest form of a field styled away: a checkbox not shown itself, behind its label, in a container that is.
function agreePage( checked ) {
	const { h } = dom;
	const box = h( 'input', { type: 'checkbox', name: 'agree', value: 'yes', style: 'display:none', ...( checked ? { checked: '' } : {} ) } );
	box.shown = false;
	const container = h( 'p', { id: 'field_3_5' }, box, h( 'label', {}, 'I agree' ) );
	const form = h( 'form', { 'data-offprint-form': 'my-forms:3' }, container, h( 'button', { type: 'submit' }, 'Send' ) );
	const doc = dom.page( form, h( 'div', { hidden: '', 'data-offprint-form-confirmation': 'my-forms:3' } ) );
	return { doc, form, box, container };
}
const AGREE = { ...DESCRIPTION, fields: [ { name: 'agree', label: 'I agree', type: 'check', required: true, container: 'field_3_5' } ] };

test( 'built: a field whose input is styled away but whose container is shown is checked, and sent', async () => {
	const { submitForm } = await built();
	const unticked = agreePage( false );
	await onPage( unticked.doc, 204, async ( calls ) => {
		await submitForm( unticked.form, AGREE, FORM_CONFIG, Date.now() - 5000 );
		assert.strictEqual( calls.length, 0, 'required, and not given' );
	} );
	assert.strictEqual( messages( unticked.container ).length, 1 );
	assert.strictEqual( messages( unticked.container )[ 0 ].textContent, SAYS.required );
	assert.strictEqual( unticked.box.getAttribute( 'aria-invalid' ), 'true' );
	const ticked = agreePage( true );
	await onPage( ticked.doc, 204, async ( calls ) => {
		await submitForm( ticked.form, AGREE, FORM_CONFIG, Date.now() - 5000 );
		assert.strictEqual( calls.length, 1, 'sent' );
	} );
	assert.strictEqual( ticked.form.hasAttribute( 'hidden' ), true );
} );

test( 'built: a field whose container is not shown is not checked, though its input alone reads as shown', async () => {
	const { submitForm } = await built();
	const p = agreePage( false );
	p.container.shown = false;
	p.box.seen = true;   // its own box, as the page gives it
	await onPage( p.doc, 204, async ( calls ) => {
		await submitForm( p.form, AGREE, FORM_CONFIG, Date.now() - 5000 );
		assert.strictEqual( calls.length, 1 );
	} );
	assert.strictEqual( messages( p.doc ).length, 0 );
} );

test( 'built: a form taken, whose confirmation is a redirect, is not sent again while the browser goes', async () => {
	const { submitForm } = await built();
	const p = contactPage();
	const d = { ...DESCRIPTION, confirmation: { type: 'redirect', to: '/thanks/' } };
	await onPage( p.doc, 204, async ( calls ) => {
		await submitForm( p.form, d, FORM_CONFIG, Date.now() - 42000 );
		await submitForm( p.form, d, FORM_CONFIG, Date.now() - 42000 );
		assert.strictEqual( calls.length, 1 );
	} );
	assert.deepStrictEqual( p.doc.assigned, [ 'https://www.example.com/thanks/' ] );
} );

// ---- the loader, as a page runs it -------------------------------------------------------------------------------------

// A stand-in for pigeonhole.js: it notes that it was loaded, and each call made of it.
const STANDIN_MAIN = `globalThis.offprintLoads = ( globalThis.offprintLoads || 0 ) + 1;
export const submit = ( ...args ) => globalThis.offprintCalls.push( [ 'submit', ...args ] );
export const submitForm = ( ...args ) => globalThis.offprintCalls.push( [ 'submitForm', ...args ] );`;

// Runs the committed loader on DOC, with MAIN beside it as pigeonhole.js: a folder of its own each time, so each run
// loads its own. Gives back the calls made of pigeonhole.js, and what puts node's globals back.
async function runLoader( doc, main = STANDIN_MAIN ) {
	const dir = fs.mkdtempSync( path.join( os.tmpdir(), 'offprint-loader-' ) );
	process.on( 'exit', () => fs.rmSync( dir, { recursive: true, force: true } ) );
	fs.writeFileSync( path.join( dir, 'package.json' ), '{"type":"module"}' );
	fs.copyFileSync( LOADER, path.join( dir, 'pigeonhole-loader.js' ) );
	fs.writeFileSync( path.join( dir, 'pigeonhole.js' ), main );
	globalThis.offprintCalls = [];
	globalThis.offprintLoads = 0;
	const undo = dom.install( doc );
	await import( pathToFileURL( path.join( dir, 'pigeonhole-loader.js' ) ).href );
	return { calls: globalThis.offprintCalls, undo };
}

async function until( done ) {
	for ( let i = 0; i < 200 && ! done(); i++ ) {
		await new Promise( ( go ) => setTimeout( go, 10 ) );
	}
	return done();
}

// A page with the comment form and three marked forms: two described (3 and 7), one not (9).
function loaderPage() {
	const { h } = dom;
	const d7 = { ...DESCRIPTION, form: '7', says: { ...SAYS, failed: 'Form 7 failed.' } };
	const comment = h( 'form', { action: '/_pigeonhole', method: 'dialog', 'data-offprint-pigeonhole': '' }, h( 'textarea', { name: 'comment' } ) );
	const three = h( 'form', { method: 'dialog', 'data-offprint-form': 'my-forms:3' }, h( 'input', { name: 'input_1' } ) );
	const seven = h( 'form', { method: 'dialog', 'data-offprint-form': 'my-forms:7' }, h( 'input', { name: 'input_1' } ) );
	const nine = h( 'form', { method: 'dialog', 'data-offprint-form': 'my-forms:9' }, h( 'input', { name: 'input_1' } ) );
	const block = ( d ) => h( 'script', { type: 'application/json', class: 'offprint-form', 'data-offprint-form': `${ d.handler }:${ d.form }` }, JSON.stringify( d ) );
	const doc = dom.page( comment, three, seven, nine,
		h( 'script', { type: 'application/json', id: 'offprint-pigeonhole' }, JSON.stringify( CONFIG ) ),
		block( DESCRIPTION ), block( d7 ),
		// an element of another kind with the mark is no form: the loader tells a form from a description by its element
		h( 'div', { 'data-offprint-form': 'my-forms:9' } ) );
	return { doc, comment, three, seven, nine, d7 };
}

test( 'loader: one submit listener, on the document, in the capture phase, stops a marked form\'s submit before anything else', async () => {
	const p = loaderPage();
	const { calls, undo } = await runLoader( p.doc );
	try {
		const submits = ( p.doc.listeners || [] ).filter( ( l ) => l.type === 'submit' );
		assert.strictEqual( submits.length, 1 );
		assert.strictEqual( submits[ 0 ].capture, true );
		// the forms plugin's own listener on its form, which would otherwise cancel the event and submit the form itself
		let theirs = 0;
		EventTarget.prototype.addEventListener.call( p.three, 'submit', () => theirs++ );
		const event = dom.fire( p.three, 'submit' );
		assert.deepStrictEqual( event.log, [ 'preventDefault', 'stopPropagation' ], 'stopped first, and only then sent' );
		assert.strictEqual( calls.length, 0 );
		assert.ok( await until( () => calls.length === 1 ) );
		assert.strictEqual( theirs, 0, 'no other listener on the form sees it' );
		// the comment form's own listener is as it was: on the form, not stopped, and it sends the comment
		let after = 0;
		EventTarget.prototype.addEventListener.call( p.comment, 'submit', () => after++ );
		const comment = dom.fire( p.comment, 'submit' );
		assert.deepStrictEqual( comment.log, [ 'preventDefault' ] );
		assert.strictEqual( after, 1 );
		assert.ok( await until( () => calls.length === 2 ) );
		assert.strictEqual( calls[ 1 ][ 0 ], 'submit' );
		assert.strictEqual( calls[ 1 ][ 1 ], p.comment );
		assert.deepStrictEqual( calls[ 1 ][ 2 ], CONFIG );
	} finally {
		undo();
	}
} );

test( 'loader: the comment form and each described form are wired, each to its own description; an undescribed one is left alone', async () => {
	const p = loaderPage();
	const { calls, undo } = await runLoader( p.doc );
	try {
		// a marked form with no description: stopped, but nothing is loaded for it and nothing is sent
		dom.fire( p.nine.querySelector( 'input' ), 'focusin' );
		dom.fire( p.nine, 'pointerdown' );
		const nine = dom.fire( p.nine, 'submit' );
		assert.deepStrictEqual( nine.log, [ 'preventDefault', 'stopPropagation' ] );
		await new Promise( ( go ) => setTimeout( go, 100 ) );
		assert.strictEqual( globalThis.offprintLoads, 0, 'no script was loaded' );
		assert.strictEqual( calls.length, 0 );
		// a touch of a described form loads the script, once
		dom.fire( p.seven.querySelector( 'input' ), 'focusin' );
		assert.ok( await until( () => globalThis.offprintLoads === 1 ) );
		dom.fire( p.seven, 'submit' );
		dom.fire( p.three, 'submit' );
		dom.fire( p.comment, 'submit' );
		assert.ok( await until( () => calls.length === 3 ) );
		const call = ( form ) => calls.find( ( c ) => c[ 1 ] === form );
		assert.strictEqual( call( p.seven )[ 0 ], 'submitForm' );
		assert.deepStrictEqual( call( p.seven )[ 2 ], p.d7 );
		assert.deepStrictEqual( call( p.seven )[ 3 ], CONFIG );
		assert.ok( call( p.seven )[ 4 ] > 0 && call( p.seven )[ 4 ] <= Date.now(), 'when it was first touched' );
		assert.strictEqual( call( p.three )[ 0 ], 'submitForm' );
		assert.deepStrictEqual( call( p.three )[ 2 ], DESCRIPTION );
		assert.strictEqual( call( p.comment )[ 0 ], 'submit' );
		assert.strictEqual( globalThis.offprintLoads, 1 );
		assert.strictEqual( calls.filter( ( c ) => c[ 1 ] === p.nine ).length, 0 );
	} finally {
		undo();
	}
} );

test( 'loader: one form printed twice shares its description, and each copy sends itself', async () => {
	const { h } = dom;
	const first = h( 'form', { method: 'dialog', 'data-offprint-form': 'my-forms:3' }, h( 'input', { name: 'input_1' } ) );
	const second = h( 'form', { method: 'dialog', 'data-offprint-form': 'my-forms:3' }, h( 'input', { name: 'input_1' } ) );
	const doc = dom.page( first, second, h( 'script', { type: 'application/json', id: 'offprint-pigeonhole' }, JSON.stringify( CONFIG ) ),
		h( 'script', { type: 'application/json', class: 'offprint-form', 'data-offprint-form': 'my-forms:3' }, JSON.stringify( DESCRIPTION ) ) );
	const { calls, undo } = await runLoader( doc );
	try {
		dom.fire( second, 'submit' );
		dom.fire( first, 'submit' );
		assert.ok( await until( () => calls.length === 2 ) );
		assert.deepStrictEqual( calls.map( ( c ) => c[ 0 ] ), [ 'submitForm', 'submitForm' ] );
		assert.deepStrictEqual( new Set( calls.map( ( c ) => c[ 1 ] ) ), new Set( [ first, second ] ), 'each its own form' );
		assert.deepStrictEqual( calls[ 0 ][ 2 ], DESCRIPTION );
		assert.deepStrictEqual( calls[ 1 ][ 2 ], DESCRIPTION );
	} finally {
		undo();
	}
} );

test( 'loader: when sending a form fails in the script itself, the form says so in its own words', async () => {
	const p = loaderPage();
	const { undo } = await runLoader( p.doc, 'export const submit = () => {}; export const submitForm = async () => { throw new Error( "broken" ); };' );
	try {
		dom.fire( p.seven, 'submit' );
		assert.ok( await until( () => status( p.seven ) ) );
		assert.strictEqual( status( p.seven ).textContent, 'Form 7 failed.' );
	} finally {
		undo();
	}
} );

test( 'loader: two descriptions for one form, or one that is not JSON, and the form is left alone', async () => {
	const { h } = dom;
	const form = h( 'form', { 'data-offprint-form': 'my-forms:3' } );
	const other = h( 'form', { 'data-offprint-form': 'my-forms:5' } );
	const block = ( name, text ) => h( 'script', { type: 'application/json', class: 'offprint-form', 'data-offprint-form': name }, text );
	const doc = dom.page( form, other, h( 'script', { type: 'application/json', id: 'offprint-pigeonhole' }, JSON.stringify( CONFIG ) ),
		block( 'my-forms:3', JSON.stringify( DESCRIPTION ) ), block( 'my-forms:3', JSON.stringify( { ...DESCRIPTION, says: { ...SAYS, failed: 'other' } } ) ),
		block( 'my-forms:5', '{"handler":' ) );
	const { calls, undo } = await runLoader( doc );
	try {
		dom.fire( form, 'submit' );
		dom.fire( other, 'submit' );
		await new Promise( ( go ) => setTimeout( go, 100 ) );
		assert.strictEqual( calls.length, 0 );
		assert.strictEqual( globalThis.offprintLoads, 0 );
	} finally {
		undo();
	}
} );

test( 'loader: when the script can\'t be loaded, a form says so in its own words, and the comment form in its', async () => {
	const p = loaderPage();
	const { calls, undo } = await runLoader( p.doc, 'throw new Error( "not loaded" );' );
	try {
		dom.fire( p.seven, 'submit' );
		dom.fire( p.comment, 'submit' );
		assert.ok( await until( () => status( p.seven ) && status( p.comment ) ) );
		assert.strictEqual( status( p.seven ).textContent, 'Form 7 failed.' );
		assert.strictEqual( status( p.seven ).getAttribute( 'role' ), 'status' );
		assert.match( status( p.comment ).textContent, /^Sorry, your comment could not be sent/ );
		assert.strictEqual( calls.length, 0 );
	} finally {
		undo();
	}
} );
