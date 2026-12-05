// A page, as much of one as the pigeonhole's two scripts use, for the tests that run them in node
// (tests/pigeonhole-browser.test.js, and tests/pigeonhole-real.sh's form): elements and a document whose methods are on
// their prototypes, as a browser's are (the scripts call them from there); selectors of one compound part each (a tag,
// an id, classes, attributes), in lists; events through the capture, target and bubble phases; and whether an element
// is shown (an element is not when it, or anything around it, has shown = false).
//   const dom = require( './fixtures/fake-dom.js' );
//   const page = dom.page( dom.h( 'form', { 'data-offprint-form': 'my-forms:3' }, dom.h( 'input', { name: 'input_1' } ) ) );
//   const undo = dom.install( page );   // Document, Element, EventTarget and document, until undo()
'use strict';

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

function* descendants( node ) {
	for ( const child of node.childNodes ) {
		if ( typeof child !== 'string' ) {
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

class FakeElement extends FakeEventTarget {
	constructor( tag, attributes = {} ) {
		super();
		this.localName = tag;
		this.attributes = new Map( Object.entries( attributes ).map( ( [ k, v ] ) => [ k, String( v ) ] ) );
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
	get textContent() {
		return this.childNodes.map( ( c ) => ( typeof c === 'string' ? c : c.textContent ) ).join( '' );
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
Object.assign( FakeElement.prototype, {
	getAttribute( name ) {
		return this.attributes.has( name ) ? this.attributes.get( name ) : null;
	},
	setAttribute( name, value ) {
		this.attributes.set( name, String( value ) );
	},
	hasAttribute( name ) {
		return this.attributes.has( name );
	},
	removeAttribute( name ) {
		this.attributes.delete( name );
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
		for ( const node of nodes ) {
			if ( typeof node !== 'string' ) {
				node.remove();
				node.parentNode = this;
			}
			this.childNodes.push( node );
		}
	},
	after( node ) {
		node.remove();
		const siblings = this.parentNode.childNodes;
		siblings.splice( siblings.indexOf( this ) + 1, 0, node );
		node.parentNode = this.parentNode;
	},
	remove() {
		if ( this.parentNode ) {
			const siblings = this.parentNode.childNodes;
			siblings.splice( siblings.indexOf( this ), 1 );
			this.parentNode = null;
		}
	},
	checkVisibility() {
		return visible( this );
	},
	// (a browser without checkVisibility: a test takes it away)
	getClientRects() {
		return visible( this ) ? [ { width: 1, height: 1 } ] : [];
	},
} );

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
Object.assign( FakeDocument.prototype, {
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
	const names = [ 'Document', 'Element', 'EventTarget', 'document' ];
	const saved = names.map( ( n ) => Object.getOwnPropertyDescriptor( globalThis, n ) );
	Object.assign( globalThis, { Document: FakeDocument, Element: FakeElement, EventTarget: FakeEventTarget, document: doc } );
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

module.exports = { h, page, install, fire, FakeElement, FakeDocument };
