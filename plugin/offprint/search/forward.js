// An old search address, /?s=words, is sent to the search page, /search/?s=words. Only the home page loads this.
// The query goes on exactly as it came: it is never read, decoded or put in markup or a selector. No dependency.
if ( new URLSearchParams( location.search ).has( 's' ) ) {
	location.replace( '/search/' + location.search );
}
