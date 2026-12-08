// A page, as much of one as the pigeonhole's two scripts and search's (plugin/offprint/search/) use, for the tests that
// run them in node (tests/pigeonhole-browser.test.js, tests/pigeonhole-real.sh's form, tests/search-browser.test.js):
// elements and a document whose methods are on their prototypes, as a browser's are (the scripts call them from there);
// selectors of one compound part each (a tag, an id, classes, attributes), in lists; events through the capture, target
// and bubble phases; and whether an element is shown (an element is not when it, or anything around it, has shown =
// false).
//   const dom = require( './fixtures/fake-dom.js' );
//   const page = dom.page( dom.h( 'form', { 'data-offprint-form': 'my-forms:3' }, dom.h( 'input', { name: 'input_1' } ) ) );
//   const undo = dom.install( page );   // Document, Element, EventTarget, DOMParser and document, until undo()
//
// For search: a DOMParser whose parseFromString( text, 'text/html' ) builds the tree a browser's does. It is not a parser
// of this file's: PHP 8.4's own HTML parser (the HTML standard's tree construction, as lib/html.php reads every page)
// parses the text, by tests/fixtures/html-tree.php, as a browser's DOMParser does (scripting disabled: noscript's content
// is elements), and this builds that tree of fake nodes: elements with namespaces and namespaced attributes, text and
// comment nodes (a document type is left out; a template's content too, which no search script reads). Text made by h()
// and textContent stays a string, as the pigeonhole's tests have it. And document.importNode, title, head and body, and
// the node methods the search script inserts and removes with.
'use strict';

const { execFileSync } = require( 'node:child_process' );
const path = require( 'node:path' );

const XHTML = 'http://www.w3.org/1999/xhtml';

class FakeEventTarget {}
FakeEventTarget.prototype.addEventListener = function ( type, fn, options ) {
	( this.listeners ||= [] ).push( { type, fn, capture: options === true || !! ( options && options.capture ) } );
};

// One compound selector part each: tag, #id, .class, [attr], [attr="value"]; a list split on commas.
function compile( selector ) {
	return selector.split( ',' ).map( ( part ) => {
		const tests = [];
		const s = part.trim();
		const token = /([a-z][a-z0-9]*)|#([A-Za-z0-9_:.-]+)|\.([A-Za-z0-9_-]+)|\[([a-z-]+)(?:="([^"]*)")?\]/y;
		let at = 0;
		while ( at < s.length ) {
			token.lastIndex = at;
			const m = token.exec( s );
			if ( ! m ) {
				throw new Error( `the fake page can't read the selector ${ selector }` );
			}
			if ( m[ 1 ] && at === 0 ) {
				tests.push( ( e ) => e.localName === m[ 1 ] );
			} else if ( m[ 2 ] ) {
				tests.push( ( e ) => e.getAttribute( 'id' ) === m[ 2 ] );
			} else if ( m[ 3 ] ) {
				tests.push( ( e ) => ( e.getAttribute( 'class' ) || '' ).split( /[\t\n\f\r ]+/ ).includes( m[ 3 ] ) );
			} else if ( m[ 4 ] ) {
				tests.push( ( e ) => e.hasAttribute( m[ 4 ] ) && ( m[ 5 ] === undefined || e.getAttribute( m[ 4 ] ) === m[ 5 ] ) );
			} else {
				throw new Error( `the fake page can't read the selector ${ selector }` );
			}
			at = token.lastIndex;
		}
		return ( e ) => tests.every( ( t ) => t( e ) );
	} );
}

// Elements only, in tree order (text and comments are never matched by a selector).
function* descendants( node ) {
	for ( const child of node.childNodes ) {
		if ( child instanceof FakeElement ) {
			yield child;
			yield* descendants( child );
		}
	}
}

function all( node, selector ) {
	const parts = compile( selector );
	return [ ...descendants( node ) ].filter( ( e ) => parts.some( ( p ) => p( e ) ) );
}

// Whether an element is shown: neither it nor anything around it has shown = false. An element whose own seen is set
// reads as that, whatever is around it: a test of what is judged by the element alone.
function visible( element ) {
	if ( element.seen !== undefined ) {
		return element.seen;
	}
	for ( let n = element; n && n instanceof FakeElement; n = n.parentNode ) {
		if ( n.shown === false ) {
			return false;
		}
	}
	return true;
}

// A text or comment node (a parsed page's; h() and textContent make text as plain strings).
class FakeCharacterData extends FakeEventTarget {
	constructor( data ) {
		super();
		this.data = String( data );
		this.parentNode = null;
	}
	get nodeValue() {
		return this.data;
	}
	get textContent() {
		return this.data;
	}
	set textContent( v ) {
		this.data = String( v );
	}
}
class FakeText extends FakeCharacterData {
	get nodeType() {
		return 3;
	}
	get nodeName() {
		return '#text';
	}
}
class FakeComment extends FakeCharacterData {
	get nodeType() {
		return 8;
	}
	get nodeName() {
		return '#comment';
	}
}

// Where NODES go into PARENT's children at AT: each taken from where it was first (a string is text, and stays one).
function insert( parent, at, nodes ) {
	for ( const node of nodes ) {
		if ( typeof node !== 'string' ) {
			node.remove();
			node.parentNode = parent;
		}
	}
	parent.childNodes.splice( at, 0, ...nodes );
}

class FakeElement extends FakeEventTarget {
	constructor( tag, attributes = {}, namespaceURI = XHTML ) {
		super();
		this.localName = tag;
		this.namespaceURI = namespaceURI;
		// qualified name => { namespaceURI, value }
		this.attrs = new Map( Object.entries( attributes ).map( ( [ k, v ] ) => [ k, { namespaceURI: null, value: String( v ) } ] ) );
		this.childNodes = [];
		this.parentNode = null;
		this.shown = true;
		this.disabled = false;
	}
	get type() {
		if ( this.localName === 'input' ) {
			return ( this.getAttribute( 'type' ) || 'text' ).toLowerCase();
		}
		return { textarea: 'textarea', select: 'select-one', button: this.getAttribute( 'type' ) || 'submit' }[ this.localName ] || '';
	}
	get value() {
		if ( this.ownValue !== undefined ) {
			return this.ownValue;
		}
		if ( this.localName === 'textarea' ) {
			return this.textContent;
		}
		return this.getAttribute( 'value' ) ?? ( this.type === 'checkbox' || this.type === 'radio' ? 'on' : '' );
	}
	set value( v ) {
		this.ownValue = String( v );
	}
	get checked() {
		return this.ownChecked ?? this.hasAttribute( 'checked' );
	}
	set checked( v ) {
		this.ownChecked = !! v;
	}
	get id() {
		return this.getAttribute( 'id' ) || '';
	}
	set id( v ) {
		this.setAttribute( 'id', v );
	}
	get className() {
		return this.getAttribute( 'class' ) || '';
	}
	set className( v ) {
		this.setAttribute( 'class', v );
	}
	get classList() {
		const element = this;
		// split as a browser splits a class attribute: on ASCII white space only (a no-break space is part of a class)
		const list = () => element.className.split( /[\t\n\f\r ]+/ ).filter( Boolean );
		// as a browser's: add and remove throw for a token that is empty or holds a space (one token is one class)
		const token = ( c ) => {
			if ( String( c ) === '' || /[\t\n\f\r ]/.test( String( c ) ) ) {
				throw new Error( `not one class: ${ JSON.stringify( c ) }` );
			}
			return String( c );
		};
		return {
			contains: ( c ) => list().includes( String( c ) ),
			add: ( c ) => list().includes( token( c ) ) || element.setAttribute( 'class', [ ...list(), token( c ) ].join( ' ' ) ),
			remove: ( c ) => element.setAttribute( 'class', list().filter( ( x ) => x !== token( c ) ).join( ' ' ) ),
		};
	}
	get nodeType() {
		return 1;
	}
	// As a NamedNodeMap is read: by index, with a length, each an attribute's qualified name, namespace and value.
	get attributes() {
		return [ ...this.attrs ].map( ( [ name, a ] ) => ( { name, localName: name.replace( /^[^:]*:/, '' ), namespaceURI: a.namespaceURI, value: a.value } ) );
	}
	get textContent() {
		// a comment's data is no part of it, as in a browser
		return this.childNodes.map( ( c ) => ( typeof c === 'string' ? c : c instanceof FakeComment ? '' : c.textContent ) ).join( '' );
	}
	set textContent( v ) {
		this.childNodes = [ String( v ) ];
	}
	get ownerDocument() {
		let n = this;
		while ( n.parentNode ) {
			n = n.parentNode;
		}
		return n instanceof FakeDocument ? n : null;
	}
	focus() {
		const page = this.ownerDocument;
		if ( page ) {
			page.activeElement = this;
		}
	}
}
// What every node can do: be taken out, or have nodes put beside it or in its place.
const nodeMethods = {
	remove() {
		if ( this.parentNode ) {
			const siblings = this.parentNode.childNodes;
			siblings.splice( siblings.indexOf( this ), 1 );
			this.parentNode = null;
		}
	},
	after( ...nodes ) {
		const parent = this.parentNode;
		nodes.forEach( ( n ) => typeof n !== 'string' && n.remove() );
		insert( parent, parent.childNodes.indexOf( this ) + 1, nodes );
	},
	before( ...nodes ) {
		const parent = this.parentNode;
		nodes.forEach( ( n ) => typeof n !== 'string' && n.remove() );
		insert( parent, parent.childNodes.indexOf( this ), nodes );
	},
	replaceWith( ...nodes ) {
		const parent = this.parentNode;
		nodes.forEach( ( n ) => typeof n !== 'string' && n !== this && n.remove() );
		const at = parent.childNodes.indexOf( this );
		this.remove();
		insert( parent, at, nodes );
	},
};
// As a browser's: whether the node is in a document.
const isConnected = { get() {
	let n = this;
	while ( n.parentNode ) {
		n = n.parentNode;
	}
	return n instanceof FakeDocument;
} };
Object.defineProperty( FakeCharacterData.prototype, 'isConnected', isConnected );
Object.defineProperty( FakeElement.prototype, 'isConnected', isConnected );
Object.assign( FakeCharacterData.prototype, nodeMethods );
Object.assign( FakeElement.prototype, nodeMethods, {
	getAttribute( name ) {
		return this.attrs.has( name ) ? this.attrs.get( name ).value : null;
	},
	setAttribute( name, value ) {
		const had = this.attrs.get( name );
		this.attrs.set( name, { namespaceURI: had ? had.namespaceURI : null, value: String( value ) } );
	},
	hasAttribute( name ) {
		return this.attrs.has( name );
	},
	removeAttribute( name ) {
		this.attrs.delete( name );
	},
	querySelectorAll( selector ) {
		return all( this, selector );
	},
	querySelector( selector ) {
		return all( this, selector )[ 0 ] || null;
	},
	matches( selector ) {
		return compile( selector ).some( ( p ) => p( this ) );
	},
	append( ...nodes ) {
		nodes.forEach( ( n ) => typeof n !== 'string' && n.remove() );
		insert( this, this.childNodes.length, nodes );
	},
	replaceChildren( ...nodes ) {
		nodes.forEach( ( n ) => typeof n !== 'string' && n.remove() );
		for ( const old of [ ...this.childNodes ] ) {
			if ( typeof old !== 'string' ) {
				old.parentNode = null;
			}
		}
		this.childNodes = [];
		insert( this, 0, nodes );
	},
	checkVisibility() {
		return visible( this );
	},
	// (a browser without checkVisibility: a test takes it away)
	getClientRects() {
		return visible( this ) ? [ { width: 1, height: 1 } ] : [];
	},
} );

// The first element under NODE (in tree order) of the HTML namespace and NAME, or null.
function first( node, name ) {
	for ( const e of descendants( node ) ) {
		if ( e.localName === name && e.namespaceURI === XHTML ) {
			return e;
		}
	}
	return null;
}

class FakeDocument extends FakeEventTarget {
	constructor( location ) {
		super();
		this.childNodes = [];
		this.parentNode = null;
		this.activeElement = null;
		this.assigned = [];
		const assigned = this.assigned;
		this.location = { pathname: '/contact/', origin: 'https://www.example.com', ...location, assign: ( url ) => assigned.push( url ) };
	}
}
Object.defineProperties( FakeDocument.prototype, {
	nodeType: { get() {
		return 9;
	} },
	documentElement: { get() {
		return this.childNodes.find( ( c ) => c instanceof FakeElement ) || null;
	} },
	// As a browser's: the html element's first body or frameset child (a page made by page() is a body alone).
	body: { get() {
		const top = this.documentElement;
		if ( top && top.localName === 'body' ) {
			return top;
		}
		if ( ! top || top.localName !== 'html' ) {
			return null;
		}
		return top.childNodes.find( ( c ) => c instanceof FakeElement && c.namespaceURI === XHTML && ( c.localName === 'body' || c.localName === 'frameset' ) ) || null;
	} },
	head: { get() {
		const top = this.documentElement;
		return top ? top.childNodes.find( ( c ) => c instanceof FakeElement && c.namespaceURI === XHTML && c.localName === 'head' ) || null : null;
	} },
	// As a browser's: the first title element's own text, its ASCII white space stripped and collapsed; set, as text.
	title: {
		get() {
			const t = first( this, 'title' );
			const text = t ? t.childNodes.map( ( c ) => ( typeof c === 'string' ? c : c instanceof FakeText ? c.data : '' ) ).join( '' ) : '';
			return text.split( /[\t\n\f\r ]+/ ).filter( Boolean ).join( ' ' );
		},
		set( v ) {
			let t = first( this, 'title' );
			if ( ! t ) {
				if ( ! this.head ) {
					return;
				}
				t = new FakeElement( 'title' );
				this.head.append( t );
			}
			t.replaceChildren( new FakeText( v ) );
		},
	},
} );
Object.assign( FakeDocument.prototype, {
	// A copy of NODE (of any document) for this one, with all it holds when DEEP.
	importNode( node, deep = false ) {
		if ( typeof node === 'string' ) {
			return node;
		}
		if ( node instanceof FakeText ) {
			return new FakeText( node.data );
		}
		if ( node instanceof FakeComment ) {
			return new FakeComment( node.data );
		}
		const copy = new FakeElement( node.localName, {}, node.namespaceURI );
		for ( const [ name, a ] of node.attrs ) {
			copy.attrs.set( name, { ...a } );
		}
		if ( deep ) {
			copy.append( ...node.childNodes.map( ( c ) => this.importNode( c, true ) ) );
		}
		copy.imported = true;
		return copy;
	},
	querySelectorAll( selector ) {
		return all( this, selector );
	},
	querySelector( selector ) {
		return all( this, selector )[ 0 ] || null;
	},
	getElementById( id ) {
		return [ ...descendants( this ) ].find( ( e ) => e.getAttribute( 'id' ) === id ) || null;
	},
	createElement( tag ) {
		return new FakeElement( tag );
	},
} );

// What tests/fixtures/html-tree.php prints of a page: the tree PHP's HTML parser builds (each text parsed once).
const trees = new Map();
const TREE = path.join( __dirname, 'html-tree.php' );
function tree( text ) {
	if ( ! trees.has( text ) ) {
		trees.set( text, JSON.parse( execFileSync( 'php', [ TREE ], { input: text, maxBuffer: 256 * 1024 * 1024 } ).toString( 'utf8' ) ) );
	}
	return trees.get( text );
}
// Parses TEXTS ahead, in one PHP: a test of many pages is not a PHP each.
function prime( texts ) {
	const todo = [ ...new Set( texts.map( String ) ) ].filter( ( t ) => ! trees.has( t ) );
	if ( todo.length > 0 ) {
		const out = JSON.parse( execFileSync( 'php', [ TREE, '--many' ], { input: JSON.stringify( todo ), maxBuffer: 256 * 1024 * 1024 } ).toString( 'utf8' ) );
		todo.forEach( ( t, i ) => trees.set( t, out[ i ] ) );
	}
}

// One node of that JSON: [ 'e', namespace, local name, [ [ namespace, qualified name, value ], ... ], [ children ] ],
// [ 't', data ] or [ 'c', data ].
function build( n ) {
	if ( n[ 0 ] === 't' ) {
		return new FakeText( n[ 1 ] );
	}
	if ( n[ 0 ] === 'c' ) {
		return new FakeComment( n[ 1 ] );
	}
	const element = new FakeElement( n[ 2 ], {}, n[ 1 ] );
	for ( const [ ns, name, value ] of n[ 3 ] ) {
		element.attrs.set( name, { namespaceURI: ns, value } );
	}
	element.append( ...n[ 4 ].map( build ) );
	return element;
}

// As a browser's DOMParser: a new document (no location, no script run) of the tree a browser builds of TEXT.
class FakeDOMParser {
	parseFromString( text, type ) {
		if ( type !== 'text/html' ) {
			throw new Error( `the fake DOMParser reads text/html only, not ${ type }` );
		}
		const doc = new FakeDocument();
		doc.location = null;
		doc.parsed = true;
		for ( const n of tree( String( text ) ) ) {
			const node = build( n );
			node.parentNode = doc;
			doc.childNodes.push( node );
		}
		return doc;
	}
}

// An element: its tag, its attributes, and what it holds (elements, and text as strings).
function h( tag, attributes = {}, ...children ) {
	const element = new FakeElement( tag, attributes );
	element.append( ...children );
	return element;
}

// A document whose body holds CHILDREN, at /contact/ on https://www.example.com.
function page( ...children ) {
	const doc = new FakeDocument();
	const body = h( 'body', {}, ...children );
	body.parentNode = doc;
	doc.childNodes.push( body );
	return doc;
}

// Puts PAGE in a browser's place: the globals the scripts use. Gives back what puts node's own back.
function install( doc ) {
	const names = [ 'Document', 'Element', 'EventTarget', 'DOMParser', 'document' ];
	const saved = names.map( ( n ) => Object.getOwnPropertyDescriptor( globalThis, n ) );
	Object.assign( globalThis, { Document: FakeDocument, Element: FakeElement, EventTarget: FakeEventTarget, DOMParser: FakeDOMParser, document: doc } );
	return () => names.forEach( ( n, i ) => {
		if ( saved[ i ] ) {
			Object.defineProperty( globalThis, n, saved[ i ] );
		} else {
			delete globalThis[ n ];
		}
	} );
}

// Sends an event of TYPE to TARGET as a browser does: down through every node above it (their capture listeners), at
// it, then back up (the rest), stopping where a listener stops it. The event notes what was called on it, in order.
function fire( target, type ) {
	const log = [];
	const event = {
		type, target, log, defaultPrevented: false, stopped: false,
		preventDefault() { this.defaultPrevented = true; log.push( 'preventDefault' ); },
		stopPropagation() { this.stopped = true; log.push( 'stopPropagation' ); },
	};
	const path = [];
	for ( let n = target; n; n = n.parentNode ) {
		path.unshift( n );
	}
	const above = path.slice( 0, -1 );
	const run = ( node, capture ) => {
		for ( const l of node.listeners || [] ) {
			if ( l.type === type && ( capture === null || l.capture === capture ) ) {
				l.fn.call( node, event );
			}
		}
	};
	for ( const node of above ) {
		run( node, true );
		if ( event.stopped ) {
			return event;
		}
	}
	run( target, null );
	for ( const node of above.reverse() ) {
		if ( event.stopped ) {
			return event;
		}
		run( node, false );
	}
	return event;
}

module.exports = { h, page, install, fire, FakeElement, FakeDocument, FakeText, FakeComment, FakeDOMParser, XHTML, prime };
