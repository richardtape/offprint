#!/usr/bin/env bash
# Tests bin/check-site on small folders in a temp dir. Run: bash tests/check-site.test.sh
# Works on macOS (bash 3.2) and Linux.
set -u
cd "$(dirname "$0")/.." || exit 1
root="$PWD"
# The suite's own temp folder, in TMPDIR (a template: without one, macOS's mktemp -d ignores TMPDIR), and TMPDIR
# inside it from here on, so nothing the suite runs leaves anything in the real one.
tmp="$(t="${TMPDIR:-/tmp}"; mktemp -d "${t%/}/offprint-check-site-test.XXXXXX")"; trap 'rm -rf "$tmp"' EXIT
mkdir "$tmp/tmpdir"; export TMPDIR="$tmp/tmpdir"
# The site's two hosts, as bin/publish passes them from site.json: tests/fixtures/site.json's, unlike any real site's,
# so a host written into bin/check-site instead of read from here fails the cases below.
export CHECK_SITE_HOST=www.example.com CHECK_SITE_LOCAL_HOST=mysite.test
fail=0
ok()  { echo "ok    $1"; }
bad() { echo "FAIL  $1"; fail=1; }

n=0
newsite() {  # makes a valid small site in $site
  n=$((n + 1)); site="$tmp/s$n"
  mkdir -p "$site/feed"
  echo '<html><body><p>Hello</p></body></html>' > "$site/index.html"
  echo '<html><body><p>Not found</p></body></html>' > "$site/404.html"
  echo '<rss><channel><link>https://www.example.com/</link></channel></rss>' > "$site/feed/index.xml"
}
run() { out="$("$root/bin/check-site" "$site" 2>"$tmp/err")"; code=$?; err="$(cat "$tmp/err")"; }
fails() {  # description, expected text in the output
  run
  if [ "$code" -ne 0 ] && printf '%s' "$out" | grep -qF -- "$2"; then ok "fails: $1"; else bad "fails: $1 (exit $code, output: $out)"; fi
}
fails_either() {  # description, text A, text B: exit 1 and the output holds one of them
  run
  if [ "$code" -eq 1 ] && { printf '%s' "$out" | grep -qF -- "$2" || printf '%s' "$out" | grep -qF -- "$3"; }; then ok "fails: $1"; else bad "fails: $1 (exit $code, output: $out)"; fi
}
passes() {
  run
  if [ "$code" -eq 0 ] && [ -z "$out" ]; then ok "passes: $1"; else bad "passes: $1 (exit $code, output: $out)"; fi
}

newsite; passes "a plain site"
newsite; rm "$site/index.html"; fails "index.html missing" "index.html"
newsite; rm "$site/404.html"; fails "404.html missing" "404.html"
newsite; rm "$site/feed/index.xml"; fails "feed/index.xml missing" "feed/index.xml"

newsite; echo 'var a = "https://mysite.test/x";' > "$site/a.js"; fails "mysite.test in a .js file" "a.js"
newsite; printf 'abc\000https://MYSITE.Test/x\000' > "$site/b.bin"; fails "MYSITE.Test in a binary file, any case" "b.bin"
newsite; mkdir -p "$site/d"; echo 'see mysite.test' > "$site/d/x.txt"; fails "mysite.test in a subfolder, path is relative" "d/x.txt"
newsite; for i in $(seq 1 23); do echo mysite.test > "$site/f$i.txt"; done
run
lines="$(printf '%s\n' "$out" | grep -c 'contains mysite.test')"
if [ "$code" -ne 0 ] && [ "$lines" -eq 20 ] && printf '%s' "$out" | grep -qF 'and 3 more'; then ok "mysite.test report is capped at 20 then 'and 3 more'"; else bad "mysite.test cap (exit $code, $lines lines)"; fi

newsite; echo '<a href="/wp-admin/">x</a>' > "$site/index.html"; fails "href=/wp-admin/" "/wp-admin/"
newsite; echo '<img src="https://www.example.com/wp-json/x">' > "$site/index.html"; fails "src to /wp-json/x" "wp-json/x"
newsite; echo '<form action="/wp-login.php"></form>' > "$site/index.html"; fails "action=/wp-login.php" "wp-login.php"
newsite; echo '<a href="https://www.example.com/wp-login.php?x=1">x</a>' > "$site/index.html"; fails "same-site /wp-login.php with a query" "wp-login.php"
newsite; echo '<a href="/?rest_route=/wp/v2/posts">x</a>' > "$site/index.html"; fails "rest_route= in the query" "rest_route"
newsite; echo '<img srcset="/a.png 1x, /wp-json/b.png 2x" src="/a.png">' > "$site/index.html"; fails "wp-json inside srcset" "wp-json/b.png"
newsite; echo '<video poster="/wp-admin/p.png"></video><object data="/xmlrpc.php"></object>' > "$site/index.html"; fails "poster and data" "wp-admin/p.png"
newsite; echo '<button formaction="/xmlrpc.php">x</button>' > "$site/index.html"; fails "formaction=/xmlrpc.php" "xmlrpc.php"
newsite; echo '<meta http-equiv="refresh" content="0; url=/wp-admin/">' > "$site/index.html"; fails "meta refresh to /wp-admin/" "wp-admin"
newsite; echo '<a href="/wp-%61dmin/">x</a>' > "$site/index.html"; fails "percent-encoded /wp-admin" "wp-admin"
newsite; mkdir -p "$site/a"; echo '<a href="../wp-admin/x">x</a>' > "$site/a/index.html"; fails "relative ../wp-admin resolved from a subfolder" "a/index.html"
newsite; echo '<a href="/wp-admin/&#x2F;">x</a>' > "$site/index.html"; fails "attribute with entities" "wp-admin"
newsite; echo '<style>body{background:url("/wp-admin/x.png")}</style>' > "$site/index.html"; fails "url() in <style>" "wp-admin/x.png"
newsite; echo '<p style="background:url(/wp-admin/x.png)">x</p>' > "$site/index.html"; fails "url() in style=\"\"" "wp-admin/x.png"
newsite; echo '<style>@import "/wp-json/c.css";</style>' > "$site/index.html"; fails "@import in <style>" "wp-json/c.css"
newsite; echo 'a{b:url(/wp-admin/x.png)}' > "$site/s.css"; fails "url() in a CSS file" "wp-admin/x.png"
newsite; echo '@import url("/wp-json/y.css");' > "$site/s.css"; fails "@import url() in a CSS file" "wp-json/y.css"
newsite; echo '<rss><channel><link>https://www.example.com/xmlrpc.php</link></channel></rss>' > "$site/feed/index.xml"; fails "feed <link> to xmlrpc.php" "xmlrpc.php"
newsite; echo '<rss><channel><item><guid>https://www.example.com/?rest_route=/x</guid></item></channel></rss>' > "$site/feed/index.xml"; fails "feed <guid> with rest_route" "rest_route"
newsite; echo '<rss><channel><atom:link href="https://www.example.com/wp-json/x" rel="self"/><item><enclosure url="/wp-admin/a.mp3"/></item></channel></rss>' > "$site/feed/index.xml"; fails "atom:link href" "wp-json/x"
newsite; echo '<urlset><url><loc><![CDATA[https://www.example.com/wp-admin/]]></loc></url></urlset>' > "$site/sitemap.xml"; fails "sitemap <loc> in CDATA" "wp-admin"
# A post's HTML inside a feed, escaped or in CDATA, is markup too.
newsite; echo '<rss><channel><item><description>&lt;a href="/wp-admin/d"&gt;x&lt;/a&gt;</description></item></channel></rss>' > "$site/feed/index.xml"; fails "feed <description> with escaped HTML" "wp-admin/d"
newsite; echo '<rss><channel><item><content:encoded><![CDATA[<p><img src="https://www.example.com/wp-json/e.png"></p>]]></content:encoded></item></channel></rss>' > "$site/feed/index.xml"; fails "feed <content:encoded> in CDATA" "wp-json/e.png"
newsite; echo '<feed><entry><content type="html">&lt;form action="/wp-login.php"&gt;&lt;/form&gt;</content><summary type="html">&lt;a href="/xmlrpc.php"&gt;x&lt;/a&gt;</summary></entry></feed>' > "$site/feed/index.xml"; fails "Atom <content> and <summary>" "wp-login.php"
newsite; echo '<rss><channel><item><description><![CDATA[<p>Open /wp-admin/ and call /wp-json/</p><code>/wp-login.php</code>]]></description></item></channel></rss>' > "$site/feed/index.xml"; passes "a feed whose post only writes about wp-admin"
# A feed is read with the XML parser, not by matching tags: a post that writes "</description>" can't hide what follows.
newsite; echo '<rss><channel><item><description><![CDATA[<p>Close it with </description> like this.</p><a href="/wp-admin/cd">x</a>]]></description></item></channel></rss>' > "$site/feed/index.xml"
fails "a literal </description> inside CDATA doesn't end the post's HTML" "wp-admin/cd"
newsite; echo '<rss><channel><item><content:encoded><![CDATA[<p></content:encoded></p><img src="/wp-json/ce.png">]]></content:encoded></item></channel></rss>' > "$site/feed/index.xml"
fails "nor a literal </content:encoded>" "wp-json/ce.png"
newsite; echo '<rss><channel><link><![CDATA[/wp-admin/</link>]]></link></channel></rss>' > "$site/feed/index.xml"; fails "a <link> whose CDATA holds </link>" "wp-admin"
newsite; echo '<feed><entry><content type="xhtml"><div xmlns="http://www.w3.org/1999/xhtml"><a href="/wp-admin/xh">x</a></div></content></entry></feed>' > "$site/feed/index.xml"
fails "Atom XHTML content is markup" "wp-admin/xh"
newsite; echo '<rss><channel><link>https://www.example.com/</link></channel>' > "$site/feed/index.xml"; fails "a feed that isn't well-formed XML (fail closed)" "feed/index.xml: could not be read completely"
newsite; echo '<urlset><url><loc>https://www.example.com/a/</loc></url><url><loc>https://www.example.com/b/</loc>' > "$site/wp-sitemap.xml"; fails "a sitemap that isn't well-formed XML" "wp-sitemap.xml: could not be read completely"
newsite; : > "$site/wp-sitemap.xml"; fails "an empty XML file" "wp-sitemap.xml: is empty"
newsite; printf '  \n' > "$site/feed/index.xml"; fails "an XML file of only white space" "feed/index.xml: is empty"
# Entities that expand to a billion characters (7 levels of 10) must be refused unread and fast, in an element's
# text and in an attribute (where the parser would expand them while loading). Feeds and sitemaps never declare any.
bomb() {  # bomb WHERE: an RSS feed with the entity in <link>'s text, or in an href
  php -r '$e = "<!ENTITY a \"aaaaaaaaaa\">"; $p = "a";
    foreach ( array( "b", "c", "d", "e", "f", "g" ) as $n ) { $e .= "<!ENTITY $n \"" . str_repeat( "&$p;", 10 ) . "\">"; $p = $n; }
    $use = "text" === $argv[1] ? "<link>&g;</link>" : "<atom:link href=\"&g;\"/>";
    echo "<?xml version=\"1.0\"?><!DOCTYPE rss [$e]><rss><channel>$use</channel></rss>";' "$1"
}
for where in text attribute; do
  newsite; bomb "$where" > "$site/feed/index.xml"; start=$SECONDS
  fails "an entity bomb in an element's $where" "feed/index.xml: has a DOCTYPE or ENTITY declaration"
  if [ $((SECONDS - start)) -le 5 ]; then ok "and it is refused within 5 seconds ($where)"; else bad "the $where bomb took $((SECONDS - start)) seconds"; fi
done
newsite; printf '<?xml version="1.0"?>\n<!doctype rss>\n<rss><channel><link>https://www.example.com/</link></channel></rss>\n' > "$site/feed/index.xml"
fails "any DOCTYPE in a feed, in any case" "feed/index.xml: has a DOCTYPE or ENTITY declaration"
# A feed and a sitemap index as WordPress writes them (namespaces, CDATA, an xml-stylesheet instruction before the root),
# made up for the tests in tests/fixtures/export/. (tests/e2e.sh exports a real WordPress but doesn't run bin/check-site.)
newsite; cp "$root/tests/fixtures/export/feed/index.xml" "$site/feed/index.xml"; cp "$root/tests/fixtures/export/wp-sitemap.xml" "$site/wp-sitemap.xml"
passes "a feed and a sitemap in the shape WordPress writes them"

# --- a DTD in an encoding whose bytes don't spell <!DOCTYPE (UTF-16, UTF-7): the parser's own view decides, before it
# reads a single node. A quadratic bomb (one 10,000-character entity used 30,000 times: 300 million characters) is
# not stopped by libxml's limits, and expands when its text or attribute is read.
qbomb() {  # qbomb ENCODING WHERE
  php -r '$refs = str_repeat( "&a;", 30000 );
    $use  = "text" === $argv[2] ? "<link>$refs</link>" : "<atom:link href=\"$refs\"/>";
    $body = "<!DOCTYPE rss [<!ENTITY a \"" . str_repeat( "x", 10000 ) . "\">]><rss><channel>$use</channel></rss>";
    if ( "utf16" === $argv[1] ) { echo "\xFE\xFF", mb_convert_encoding( "<?xml version=\"1.0\" encoding=\"UTF-16\"?>$body", "UTF-16BE", "UTF-8" ); }
    else { echo "<?xml version=\"1.0\" encoding=\"UTF-7\"?>", str_replace( "<!", "+ADwAIQ-", $body ); }' "$1" "$2"
}
# measured: bin/check-site under /usr/bin/time where it can give the peak memory of it and its children (macOS -l, GNU
# time -v), stopped (with everything it started) after 20 seconds. Sets out, code ("hung" if stopped), secs, peak_mb
# ("" where this system can't measure it).
if /usr/bin/time -l true > /dev/null 2>&1; then timeflag=-l; elif /usr/bin/time -v true > /dev/null 2>&1; then timeflag=-v; else timeflag=""; fi
kill_tree() { local kids p; kids="$(pgrep -P "$1" 2>/dev/null)"; kill "$1" 2>/dev/null; for p in $kids; do kill_tree "$p"; done; }
measured() {
  local start=$SECONDS i=0 pid
  if [ -n "$timeflag" ]; then /usr/bin/time "$timeflag" "$root/bin/check-site" "$site" > "$tmp/out" 2> "$tmp/err" & pid=$!
  else "$root/bin/check-site" "$site" > "$tmp/out" 2> "$tmp/err" & pid=$!; fi
  while kill -0 "$pid" 2>/dev/null && [ "$i" -lt 200 ]; do sleep 0.1; i=$((i + 1)); done
  if kill -0 "$pid" 2>/dev/null; then kill_tree "$pid"; wait "$pid" 2>/dev/null; code=hung; else wait "$pid"; code=$?; fi
  secs=$((SECONDS - start)); out="$(cat "$tmp/out")"; peak_mb=""
  case "$timeflag" in
    -l) peak_mb="$(awk '/maximum resident set size/ { print int($1 / 1048576) }' "$tmp/err")" ;;
    -v) peak_mb="$(awk -F: '/Maximum resident set size/ { print int($2 / 1024) }' "$tmp/err")" ;;
  esac
}
# Newer libxml (2.11 and later, as on the Linux runners) refuses this bomb itself while parsing ("Maximum entity
# amplification factor exceeded"); older ones (macOS's 2.9) load it, and the doctype check refuses it. Either is fine:
# what matters is that it is refused, fast, in little memory. The small DTD below can only be refused by the doctype check.
for enc in utf16 utf7; do
  for where in text attribute; do
    newsite; qbomb "$enc" "$where" > "$site/feed/index.xml"; measured; t="a quadratic entity bomb in $enc, in an element's $where"
    if [ "$code" = 1 ] && { printf '%s' "$out" | grep -qF "feed/index.xml: has a DOCTYPE or ENTITY declaration" \
      || printf '%s' "$out" | grep -qF "feed/index.xml: could not be read completely"; }; then ok "fails: $t"
    else bad "fails: $t (exit $code, output: $(printf '%s' "$out" | head -c 300))"; fi
    if [ "$secs" -le 10 ]; then ok "$t: within 10 seconds"; else bad "$t: took $secs seconds"; fi
    if [ "$code" = hung ]; then bad "$t: peak memory not measured (it was stopped)"
    elif [ -z "$peak_mb" ]; then echo "skip  $t: peak memory (no /usr/bin/time -l or -v here)"
    elif [ "$peak_mb" -le 150 ]; then ok "$t: peak memory under 150 MB ($peak_mb MB)"; else bad "$t: peak memory $peak_mb MB"; fi
  done
done
utf16() { php -r 'echo "\xFE\xFF", mb_convert_encoding( "<?xml version=\"1.0\" encoding=\"UTF-16\"?>" . $argv[1], "UTF-16BE", "UTF-8" );' "$1"; }
utf7() { printf '<?xml version="1.0" encoding="UTF-7"?>%s' "$(printf '%s' "$1" | sed 's/<!/+ADwAIQ-/g')"; }
small_dtd='<!DOCTYPE rss [<!ENTITY a "https://www.example.com/">]><rss><channel><link>&a;</link></channel></rss>'
newsite; utf16 "$small_dtd" > "$site/feed/index.xml"; fails "a small DTD in UTF-16 (any libxml loads it; the doctype check refuses it)" "feed/index.xml: has a DOCTYPE or ENTITY declaration"
newsite; utf7 "$small_dtd" > "$site/feed/index.xml"; fails "a small DTD in UTF-7" "feed/index.xml: has a DOCTYPE or ENTITY declaration"
newsite; utf16 '<rss><channel><link>https://www.example.com/</link></channel></rss>' > "$site/feed/index.xml"; passes "a UTF-16 feed without a DTD"
newsite; utf16 '<rss><channel><link>https://www.example.com/wp-admin/</link></channel></rss>' > "$site/feed/index.xml"; fails "and its addresses are read" "wp-admin"
# A post's own markup may hold a document type declaration (SVG code in a Custom HTML block): in CDATA it is text.
newsite; printf '%s\n' '<?xml version="1.0" encoding="UTF-8"?><rss><channel><link>https://www.example.com/</link><item><content:encoded><![CDATA[<p>An icon:</p><!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd"><svg xmlns="http://www.w3.org/2000/svg"><circle r="4"/></svg>]]></content:encoded></item></channel></rss>' > "$site/feed/index.xml"
passes "a feed whose post holds <!DOCTYPE svg …> in CDATA"
newsite; printf '<?xml version="1.0"?>\n<!-- <rss> -->\n<!DOCTYPE rss>\n<rss><channel><link>https://www.example.com/</link></channel></rss>\n' > "$site/feed/index.xml"
fails "a DOCTYPE after a comment in the prolog" "feed/index.xml: has a DOCTYPE or ENTITY declaration"

# --- a page or stylesheet in UTF-16 or UTF-32 (a feed is read by the XML parser, in its own encoding: see above): a browser reads it (the mark at its start outranks everything
# else that names an encoding), and none of the checks here can: no link, no host name, no form shows in its bytes ---
utf16() { printf '%s' "$1" | iconv -f UTF-8 -t "$2"; }
not_utf8="is written in UTF-16 or UTF-32, which the checks can't read (WordPress writes UTF-8)"
newsite; { printf '\377\376'; utf16 '<html><body><a href="/wp-admin/">x</a> mysite.test</body></html>' UTF-16LE; } > "$site/a.html"
fails "a page in UTF-16, little end first" "a.html: $not_utf8"
newsite; { printf '\376\377'; utf16 '<html><body><a href="/wp-admin/">x</a></body></html>' UTF-16BE; } > "$site/a.html"
fails "a page in UTF-16, big end first" "a.html: $not_utf8"
newsite; { printf '\377\376\000\000'; utf16 '<html><body><a href="/wp-admin/">x</a></body></html>' UTF-32LE; } > "$site/a.html"
fails "a page in UTF-32, little end first" "a.html: $not_utf8"
newsite; { printf '\000\000\376\377'; utf16 '<html><body><a href="/wp-admin/">x</a></body></html>' UTF-32BE; } > "$site/a.html"
fails "a page in UTF-32, big end first" "a.html: $not_utf8"
newsite; { printf '\377\376'; utf16 'a { background: url(/wp-admin/x.png) }' UTF-16LE; } > "$site/a.css"
fails "a stylesheet in UTF-16" "a.css: $not_utf8"
newsite; printf '\357\273\277<html><body><p>Hello</p></body></html>' > "$site/a.html"; passes "a page with UTF-8's own mark at its start"
newsite; printf '\377\376\001\002' > "$site/a.bin"; passes "a file that is no page, starting with the same two bytes"

# --- no single page or feed over 32 MB: the parsers would take gigabytes ---
newsite; dd if=/dev/null of="$site/big.html" bs=1 count=0 seek=34000000 2>/dev/null; fails "an HTML file over 32 MB" "big.html: is larger than 32 MB; that is not a page"
newsite; dd if=/dev/null of="$site/wp-sitemap.xml" bs=1 count=0 seek=34000000 2>/dev/null; fails "an XML file over 32 MB" "wp-sitemap.xml: is larger than 32 MB; that is not a page"
newsite; mkdir "$site/p"; printf '<!DOCTYPE html>' > "$site/p/noext"; dd if=/dev/null of="$site/p/noext" bs=1 count=0 seek=34000000 2>/dev/null
fails "extensionless markup over 32 MB" "p/noext: is larger than 32 MB; that is not a page"
newsite; dd if=/dev/null of="$site/big.css" bs=1 count=0 seek=34000000 2>/dev/null; passes "a big file that isn't markup (it is in the total size)"
# A 27 MB feed of 270 posts is fine.
newsite; php -r '$p = "<p>" . str_repeat( "word ", 20000 ) . "</p>"; echo "<?xml version=\"1.0\"?><rss><channel><link>https://www.example.com/</link>";
  for ( $i = 0; $i < 270; $i++ ) { echo "<item><link>https://www.example.com/p$i/</link><content:encoded><![CDATA[$p]]></content:encoded></item>"; }
  echo "</channel></rss>";' > "$site/feed/index.xml"
passes "a 27 MB feed ($(wc -c < "$site/feed/index.xml" | tr -d ' ') bytes)"

# --- same-site only: other hosts may be linked ---
newsite; echo '<a href="https://example.com/wp-admin/">a</a><a href="//example.org/wp-json/x">b</a><a href="https://example.com/blog/wp-login.php">c</a>' > "$site/index.html"; passes "links to other sites' /wp-admin, /wp-json, wp-login.php"
newsite; echo '<a href="//www.example.com/wp-admin/">a</a>' > "$site/index.html"; fails "protocol-relative same-site" "wp-admin"
newsite; echo '<a href="https://WWW.Example.COM./wp-admin/">a</a>' > "$site/index.html"; fails "host in other case with a trailing dot" "wp-admin"
newsite; echo '<a href="https://www.example.com:443/wp-admin/">a</a>' > "$site/index.html"; fails "same host with a default port" "wp-admin"
newsite; echo '<a href="https://user@www.example.com/wp-admin/">a</a>' > "$site/index.html"; fails "same host behind userinfo" "wp-admin"
newsite; echo '<a href="https://mysite.test/wp-json/">a</a>' > "$site/index.html"; fails "mysite.test host" "wp-json"
newsite; echo '<a href="https://www.example.com.evil.example/wp-admin/">a</a>' > "$site/index.html"; passes "a look-alike host is another site"
newsite; echo '<a href="https://other.test/wp-admin/">a</a>' > "$site/index.html"; CHECK_SITE_HOST=other.test fails "CHECK_SITE_HOST sets the site's host" "wp-admin"
newsite; echo '<a href="https://local.other/wp-admin/">a</a>' > "$site/index.html"; passes "control: with another local host, local.other is another site"
CHECK_SITE_LOCAL_HOST=local.other fails "CHECK_SITE_LOCAL_HOST is a same-site host in the address check too" "index.html: https://local.other/wp-admin/ points at /wp-admin"

# --- the two hosts come from the environment only: both must be set, and look like a hostname, before anything is read
# or any pattern is made from them ---
# refused T: exit 2, nothing on stdout, a reason on stderr naming VAR
refused() {
  if [ "$code" -eq 2 ] && [ -z "$out" ] && printf '%s' "$err" | grep -qF -- "$2"; then ok "refused: $1"
  else bad "refused: $1 (exit $code, out '$out', err '$err')"; fi
}
for v in CHECK_SITE_HOST CHECK_SITE_LOCAL_HOST; do
  newsite; echo '<p>mysite.test</p>' > "$site/index.html"
  out="$(env -u "$v" "$root/bin/check-site" "$site" 2>"$tmp/err")"; code=$?; err="$(cat "$tmp/err")"; refused "without $v" "$v"
  out="$(env "$v=" "$root/bin/check-site" "$site" 2>"$tmp/err")"; code=$?; err="$(cat "$tmp/err")"; refused "with $v empty" "$v"
done
newsite; out="$(env -u CHECK_SITE_HOST -u CHECK_SITE_LOCAL_HOST "$root/bin/check-site" "$site" 2>"$tmp/err")"; code=$?; err="$(cat "$tmp/err")"
refused "with neither" "CHECK_SITE_HOST"
nl="$(printf 'a.b\nc.d')"
for v in CHECK_SITE_HOST CHECK_SITE_LOCAL_HOST; do
  for h in 'a b.c' 'x;id.y' '$(touch pwned).x' "$nl" '-e.x' '.*' 'a..b' 'nodot' 'a.b/c' "a.b'" '*.example.com' 'a.b|c.d' '[a].b' 'café.example' 'x-.y'; do
    newsite; out="$(cd "$tmp" && env "$v=$h" "$root/bin/check-site" "$site" 2>"$tmp/err")"; code=$?; err="$(cat "$tmp/err")"
    refused "$v=$(printf '%s' "$h" | tr '\n' '?') is not a hostname" "$v"
  done
done
if [ -n "$(find "$tmp" -name pwned)" ] || [ -e "$root/pwned" ]; then bad "a host value ran a command"; else ok "no host value ran a command"; fi

# --- the local host is searched for as itself: each dot is a dot or one of its encodings, never "any character" (the
# search is built from CHECK_SITE_LOCAL_HOST, every regex character escaped) ---
for s in 'offprint.local' 'offprint&#46;local' 'OFFPRINT%2Elocal' 'offprint&#x2E;local' 'offprint&period;local' 'x.offprint.local.y'; do
  newsite; echo "<p>$s</p>" > "$site/index.html"; CHECK_SITE_LOCAL_HOST=offprint.local fails "local host offprint.local: a page saying $s" "contains offprint.local: index.html"
done
for s in 'offprintxlocal' 'offprint-local' 'offprint local' 'offprint&#47;local'; do
  newsite; echo "<p>$s</p>" > "$site/index.html"; CHECK_SITE_LOCAL_HOST=offprint.local passes "local host offprint.local: a page saying $s"
done
# A label with a hyphen in it.
for s in 'my-site.test' 'my-site&#46;test' 'MY-SITE%2etest'; do
  newsite; echo "<p>$s</p>" > "$site/index.html"; CHECK_SITE_LOCAL_HOST=my-site.test fails "local host my-site.test: a page saying $s" "contains my-site.test: index.html"
done
for s in 'my-sitextest' 'mysite.test' 'my_site.test'; do
  newsite; echo "<p>$s</p>" > "$site/index.html"; CHECK_SITE_LOCAL_HOST=my-site.test passes "local host my-site.test: a page saying $s"
done
newsite; for i in $(seq 1 21); do echo offprint.local > "$site/f$i.txt"; done
CHECK_SITE_LOCAL_HOST=offprint.local fails "the count line names the local host too" "and 1 more files contain offprint.local"

# --- the HTML parser must not give up silently ---
newsite; { for i in $(seq 1 300); do printf '<div>'; done; echo '<a href="/wp-admin/deep">x</a>'; } > "$site/index.html"; fails "an address 300 elements deep" "wp-admin/deep"
newsite; { printf '<p>'; head -c 12000000 /dev/zero | tr '\0' 'a'; echo '</p><a href="/wp-admin/huge">x</a>'; } > "$site/index.html"; fails "an address after a 12 MB text node" "wp-admin/huge"
newsite; { for i in $(seq 1 5000); do printf '<div>'; done; echo '<a href="/wp-admin/deeper">x</a>'; } > "$site/index.html"; fails_either "an address 5000 elements deep (either the address or 'could not be read completely' is accepted)" "wp-admin/deeper" "could not be read completely"

# --- unparsable-looking and unusual address forms ---
for a in '/wp-admin/x:80' '/wp-json/wp/v2/posts:1' '/wp-admin/:80/c22' 'wp-admin/x:1' ; do
  newsite; echo "<a href=\"$a\">x</a>" > "$site/index.html"; fails "odd address $a" "wp-"
done
newsite; echo '<meta http-equiv="refresh" content="0; /wp-admin/">' > "$site/index.html"; fails "meta refresh without url=" "wp-admin"
newsite; echo 'a{b:url(/wp\2d admin/x.png)}' > "$site/s.css"; fails "CSS hex escape in url()" "wp-admin"
newsite; echo 'a{b:url(/\77 p-admin/x.png)}' > "$site/s.css"; fails "CSS escape of the first letter" "wp-admin"
newsite; echo '@import"/wp-json/x.css";' > "$site/s.css"; fails "@import with no space" "wp-json"
newsite; echo '<svg><use xlink:href="/wp-admin/s.svg#a"/></svg>' > "$site/index.html"; fails "xlink:href" "wp-admin"
newsite; echo '<img imagesrcset="/wp-json/a.png 1x">' > "$site/index.html"; fails "imagesrcset" "wp-json"
newsite; echo '<a ping="/ok /wp-admin/ping">x</a>' > "$site/index.html"; fails "ping" "wp-admin"
newsite; echo '<blockquote cite="/wp-admin/q">x</blockquote><object data="/ok"></object><body background="/wp-json/bg.png">' > "$site/index.html"; fails "cite and background" "wp-"
newsite; echo '<html manifest="/wp-admin/m"><body></body></html>' > "$site/index.html"; fails "manifest" "wp-admin"
newsite; echo '<img longdesc="/wp-json/d">' > "$site/index.html"; fails "longdesc" "wp-json"
newsite; echo '<iframe srcdoc="&lt;a href=&quot;/wp-admin/in&quot;&gt;x&lt;/a&gt;"></iframe>' > "$site/index.html"; fails "iframe srcdoc is parsed as HTML" "wp-admin/in"
newsite; echo '<base href="/wp-admin/"><a href="x.html">x</a>' > "$site/index.html"; fails "<base href> changes where relative addresses go" "x.html"
newsite; echo '<base href="https://example.com/wp-admin/"><a href="x.html">x</a>' > "$site/index.html"; passes "<base> on another site"
newsite; echo '<feed><link href="https://www.example.com/xmlrpc.php" rel="self"/></feed>' > "$site/feed/index.xml"; fails "Atom <link href/>" "xmlrpc.php"
for f in a.htm a.xhtml a.svg; do newsite; echo '<a href="/wp-admin/z" xlink:href="/wp-admin/z">x</a>' > "$site/$f"; fails "$f is parsed as markup" "$f"; done
for f in a.rss a.atom; do newsite; echo '<rss><link>/wp-admin/z</link></rss>' > "$site/$f"; fails "$f is parsed as a feed" "$f"; done
newsite; mkdir "$site/.well-known"; echo '<a href="../wp-admin/z">x</a>' > "$site/.well-known/page.html"; fails "a relative address in a file under .well-known/" ".well-known/page.html"
newsite; mkdir "$site/.wp-admin"; echo '<a href="x.html">x</a>' > "$site/.wp-admin/page.html"; passes "a folder named .wp-admin is not /wp-admin"
newsite; mkdir "$site/p"; echo '<!DOCTYPE html><a href="/wp-admin/z">x</a>' > "$site/p/noext"; fails "extensionless HTML" "p/noext"
newsite; mkdir "$site/p"; printf '<?xml version="1.0"?><rss><link>/wp-admin/z</link></rss>' > "$site/p/feedfile"; fails "extensionless XML" "p/feedfile"
newsite; mkdir "$site/p"; echo 'just words <a href="/wp-admin/z">' > "$site/p/notes"; passes "extensionless plain text is not parsed"
# The address check reads a page as a browser builds it, by one that runs scripts and one that doesn't.
newsite; echo '<noscript><p title="</noscript><a href=/wp-admin/ns>">x</p></noscript>' > "$site/index.html"; fails "an address only a browser running scripts sees" "wp-admin/ns"
newsite; echo '<noscript><a href="/wp-admin/nons">x</a></noscript>' > "$site/index.html"; fails "an address only a browser running no script sees" "wp-admin/nons"
newsite; echo '<!--><a href="/wp-admin/c">x</a> -->' > "$site/index.html"; fails "an address after <!--> (a whole comment to a browser)" "wp-admin/c"
newsite; echo '<a/href="/wp-admin/s">x</a>' > "$site/index.html"; fails "an attribute parted from its tag's name by a /" "wp-admin/s"
newsite; echo '<svg><style>a{fill:url(/wp-admin/svgstyle)}</style></svg>' > "$site/index.html"; fails "url() in an svg <style> (an element of another namespace)" "wp-admin/svgstyle"
newsite; echo '<template><a href="/wp-admin/t">x</a></template>' > "$site/index.html"; fails "an address in a template" "wp-admin/t"
newsite; echo '<template><template><a href="/wp-admin/tt">x</a></template></template>' > "$site/index.html"; fails "... in a template in a template" "wp-admin/tt"
newsite; echo "<iframe srcdoc='<noscript>x</noscript><a href=\"/wp-admin/in2\">x</a>'></iframe>" > "$site/index.html"; run
if [ "$code" -eq 1 ] && [ "$out" = "index.html: /wp-admin/in2 points at /wp-admin" ]; then ok "a srcdoc holding </noscript> is read, and only its address is reported"; else bad "a srcdoc holding </noscript> (exit $code, output: $out)"; fi
newsite; echo "<template><script>document.write('<noscript>x</noscript>')</script><p>Hello</p></template>" > "$site/index.html"; passes "a template whose script holds the text </noscript>"
newsite; echo '<template><noframes>x</noframes><a href="/wp-admin/nf">x</a></template>' > "$site/index.html"; fails "an address after a noframes in a template, on a page with no noscript (nothing there was renamed)" "wp-admin/nf"
newsite; echo '<noscript>x</noscript><noframes>y</noframes>' > "$site/index.html"; fails "a noframes beside a noscript: not read completely (fail closed)" "index.html: could not be read completely (a noframes element beside a noscript one"
newsite; php -r 'echo "<p>x</p>", str_repeat("<template>", 10), "<a href=\"/ok\">x</a>";' > "$site/index.html"; fails "templates nested ten deep" "index.html: could not be read completely (templates or frames nested more than 8 deep)"
# A file built to exhaust the Mac fails the check: in time (the parser's time grows with the square of nesting depth),
# and in memory (the parser's memory counts against PHP's limit).
newsite; php -r 'echo str_repeat("<div>", 200000), "<a href=\"/ok\">x</a>";' > "$site/index.html"; start=$SECONDS
fails "a page nested 200,000 deep: the address check gives up" "the address check could not run"
if [ $((SECONDS - start)) -le 40 ]; then ok "... within 40 seconds"; else bad "the deep page took $((SECONDS - start)) seconds"; fi
newsite; php -r 'echo "<html><body>", str_repeat("<p>x <b>y</b> <i>z</i></p>\n", 1100000), "</body></html>";' > "$site/index.html"
fails "a 30 MB page of small elements: refused, not passed" "the address check could not run"

# --- extra slashes before the host, other hosts' spellings ---
for a in 'https:///www.example.com/wp-admin/' '///www.example.com/wp-admin/' 'https:\\\www.example.com\wp-admin' '////www.example.com/wp-admin/' 'https://www。example.com/wp-admin/' 'https://www．example.com/wp-admin/' 'https://www｡example.com/wp-admin/' 'https://ｗｗｗ.example.com/wp-admin/' ; do
  newsite; printf '<a href="%s">x</a>\n' "$a" > "$site/index.html"; fails "HTML address $a" "wp-admin"
  case "$a" in *'\'*) ;; *)   # in CSS a backslash is an escape, not a slash
  newsite; printf 'a{b:url(%s)}\n' "$a" > "$site/s.css"; fails "CSS address $a" "wp-admin" ;; esac
  newsite; printf '<rss><channel><link>%s</link></channel></rss>\n' "$a" > "$site/feed/index.xml"; fails "feed address $a" "wp-admin"
done
newsite; echo '<a href="https:///example.com/wp-admin/">x</a>' > "$site/index.html"; passes "extra slashes before another site's host"
newsite; mkdir "$site/sub"; echo '<base href="https://www.example.com"><a href="wp-admin/">x</a>' > "$site/sub/index.html"; fails "<base> with a host and no path" "wp-admin"
newsite; mkdir "$site/sub"; echo '<base href="//www.example.com"><a href="wp-json/">x</a>' > "$site/sub/index.html"; fails "protocol-relative <base> with no path" "wp-json"

# --- mysite.test spelled differently ---
for s in 'mysite&#46;test' 'mysite&#x2e;test' 'MYSITE&#X2E;TEST' 'mysite%2Etest' 'mysite%2etest' 'mysite&period;test'; do
  newsite; echo "<p>$s</p>" > "$site/index.html"; fails "mysite.test spelled $s" "index.html"
done

newsite; echo '<p>Open wp-admin and call /wp-json/ or visit /wp-login.php</p>' > "$site/index.html"; passes "page text that mentions wp-admin and /wp-json/"
newsite; echo '<pre><code>wp-login.php</code></pre><code>/xmlrpc.php</code>' > "$site/index.html"; passes "<code> blocks"
newsite; echo 'fetch("/wp-json/wp/v2/posts"); var a="/wp-admin/";' > "$site/a.js"; passes ".js file with wp-json"
newsite; echo '<a href="/wp-content/x.png">x</a><a href="mailto:a@b.c">m</a><a href="/wp-administration-notes/">n</a>' > "$site/index.html"
passes "wp-content, mailto, and a slug that starts with wp-admin"

# --- only WordPress's own addresses: /wp-admin and /wp-json as the whole first segment, the scripts at the root ---
for a in /wp-admin-tips/ /wp-json-explained/ /tag/wp-admin/ /tag/wp-json/ /tag/feed/ /tag/x/feed/ /blog/wp-login.php /blog/xmlrpc.php /2026/wp-admin/ wp-json-notes/; do
  newsite; echo "<a href=\"$a\">x</a>" > "$site/index.html"; passes "a post, tag or file whose address only has WordPress's names in it: $a"
done
for a in /wp-admin /wp-admin/ /WP-JSON /wp-json/wp/v2/posts /index.php/wp-json/wp/v2/posts /wp-login.php /xmlrpc.php /wp-login.php/x /tag/../wp-admin/; do
  newsite; echo "<a href=\"$a\">x</a>" > "$site/index.html"; fails "WordPress's own address $a" "$a"
done
# WordPress matches what follows /index.php/ against its rule ^index.php/wp-json, whose dot is any character: so
# wp-json anywhere after a leading index.php is the REST API, and so is index.php spelled with any dot.
for a in /index.php/index.php/wp-json/wp/v2/posts /index.php/indexXphp/wp-json/ /INDEX.PHP/wp-json/ /index.php/tag/x/wp-json/ \
  /indexXphp/wp-json/wp/v2/posts /index.php/index.php/wp-admin/ /index.php/index.php/xmlrpc.php https://www.example.com/index.php/index.php/wp-json/; do
  newsite; echo "<a href=\"$a\">x</a>" > "$site/index.html"; fails "the REST API or admin behind index.php: $a" "$a"
done
for a in /tag/index.php/wp-json/ /index.php/about/ /about/index.php; do
  newsite; echo "<a href=\"$a\">x</a>" > "$site/index.html"; passes "index.php's name without wp-json after a leading index.php: $a"
done

newsite; ln -s index.html "$site/link.html"; fails "a symlink to a file" "link.html"
newsite; mkdir "$tmp/elsewhere"; ln -s "$tmp/elsewhere" "$site/dir"; fails "a symlink to a folder" "dir"
newsite; : > "$site/$(printf 'bad\001name')"; fails "a control character in a name" "control character"

# --- nothing git would treat as its own: a repository (git runs commands its config names), or a file that changes
# what git does with the files around it ---
newsite; mkdir -p "$site/x/.git"; echo '[core]' > "$site/x/.git/config"; fails "a .git folder in a subfolder" "x/.git"
newsite; echo 'gitdir: /tmp/elsewhere' > "$site/.git"; fails "a .git file at the root" "./.git"
newsite; mkdir -p "$site/y/.GIT"; fails "a .GIT folder (the Mac's disk ignores case)" "y/.GIT"
for f in .gitattributes .gitmodules .gitignore .GitIgnore; do
  newsite; mkdir -p "$site/d"; echo '*' > "$site/d/$f"; fails "a $f file" "d/$f"
done
newsite; mkdir -p "$site/.github" "$site/z.git" "$site/a.gitignore"; echo x > "$site/.gitkeep"; passes "names that only start or end like git's"

# --- a name the publish writes at the root (CHECK_SITE_RESERVED; here build.json, which a host's deploy writes), in any
# case, can't come from the export ---
for f in build.json Build.json BUILD.JSON; do
  newsite; echo '{"commit":"x"}' > "$site/$f"; CHECK_SITE_RESERVED=build.json fails "$f at the root" "$f"
done
newsite; mkdir -p "$site/wp-content/plugins/p"; echo '{}' > "$site/wp-content/plugins/p/build.json"; CHECK_SITE_RESERVED=build.json passes "a build.json deeper down (a theme's or a plugin's)"
newsite; echo '{"commit":"x"}' > "$site/build.json"; passes "build.json at the root, with no name reserved (no host's file is known here)"
# Each reserved name, in any case, a file or a folder; the message names the reserved name and what the export has.
for f in _headers _HEADERS Offprint.JSON; do
  newsite; echo x > "$site/$f"; lower="$(printf '%s' "$f" | tr 'A-Z' 'a-z')"
  CHECK_SITE_RESERVED="offprint.json _headers" fails "reserved: $f at the root" "the publish writes $lower at the root, so the export can't have one: ./$f"
done
newsite; mkdir "$site/_Redirects"; CHECK_SITE_RESERVED="_redirects" fails "reserved: a folder called _Redirects at the root" "the publish writes _redirects at the root, so the export can't have one: ./_Redirects"
newsite; mkdir "$site/a"; echo x > "$site/a/_headers"; CHECK_SITE_RESERVED="_headers offprint.json" passes "reserved: the same name deeper down is the export's own"
# CHECK_SITE_ALLOWED: reserved names the publish has just written itself, allowed exactly as written (and only those).
newsite; echo x > "$site/_headers"; CHECK_SITE_RESERVED="offprint.json _headers" CHECK_SITE_ALLOWED="_headers" passes "allowed: _headers, written by the publish"
newsite; echo x > "$site/_Headers"; CHECK_SITE_RESERVED="_headers" CHECK_SITE_ALLOWED="_headers" fails "allowed: _headers, but the root has _Headers" "can't have one: ./_Headers"
newsite; echo x > "$site/_headers"; echo '{}' > "$site/offprint.json"; CHECK_SITE_RESERVED="offprint.json _headers" CHECK_SITE_ALLOWED="_headers" \
  fails "allowed: _headers, and the root has offprint.json too" "the publish writes offprint.json at the root, so the export can't have one: ./offprint.json"
# A disk that ignores case (the Mac's) folds it in Unicode, which find -iname doesn't: there a long s (U+017F) opens as an
# s, the ff ligature (U+FB00) as ff, the Kelvin sign (U+212A) as a k. The disk's own lookup finds them; an allowed name
# lets by only the entry spelt exactly so. (Only where this disk folds them: folds VARIANT NAME.)
LONG_S="$(printf '\305\277')"; FF="$(printf '\357\254\200')"; KELVIN="$(printf '\342\204\252')"
folds() { local d r; d="$(mktemp -d "$tmp/fold.XXXXXX")"; : > "$d/$1"; [ -e "$d/$2" ]; r=$?; rm -f "$d/$1"; rmdir "$d"; return "$r"; }
for spec in "_header$LONG_S|_headers" "o${FF}print.json|offprint.json" "_wor${KELVIN}er.js|_worker.js"; do
  v="${spec%%|*}"; name="${spec#*|}"
  if ! folds "$v" "$name"; then echo "skip  $v taken for $name (this disk doesn't fold it)"; continue; fi
  msg="the publish writes $name at the root, so the export can't have one: ./$v"
  newsite; echo x > "$site/$v"; CHECK_SITE_RESERVED="$name" fails "reserved: $v (this disk takes it for $name)" "$msg"
  CHECK_SITE_RESERVED="$name" CHECK_SITE_ALLOWED="$name" fails "allowed: $name doesn't let $v by" "$msg"
  newsite; ln -s /etc/hosts "$site/$v"; CHECK_SITE_RESERVED="$name" CHECK_SITE_ALLOWED="$name" fails "reserved: $v, a symlink" "$msg"
  newsite; mkdir "$site/$v"; CHECK_SITE_RESERVED="$name" fails "reserved: $v, a folder" "$msg"
done
# --- names the host gives a meaning of its own at the root of what it is given (CHECK_SITE_SPECIAL; here an ignore file
# and a code file): in any case, a file or a folder, never allowed (no publish writes one); deeper down, the export's own ---
for f in .hostignore .HOSTIGNORE _hostcode.js _HostCode.JS; do
  newsite; echo x > "$site/$f"; lower="$(printf '%s' "$f" | tr 'A-Z' 'a-z')"
  CHECK_SITE_SPECIAL=".hostignore _hostcode.js" fails "special: $f at the root" "the host gives $lower a meaning of its own at the root, so the export can't have one: ./$f"
done
newsite; mkdir "$site/_hostcode.js"; echo x > "$site/_hostcode.js/x"; CHECK_SITE_SPECIAL="_hostcode.js" fails "special: a folder called _hostcode.js at the root" "the host gives _hostcode.js a meaning of its own at the root, so the export can't have one: ./_hostcode.js"
newsite; mkdir "$site/a"; echo x > "$site/a/.hostignore"; CHECK_SITE_SPECIAL=".hostignore" passes "special: the same name deeper down is the export's own"
newsite; echo x > "$site/.hostignore"; CHECK_SITE_SPECIAL=".hostignore" CHECK_SITE_RESERVED=".hostignore" CHECK_SITE_ALLOWED=".hostignore" \
  fails "special: never allowed, whatever CHECK_SITE_ALLOWED says" "the host gives .hostignore a meaning of its own at the root, so the export can't have one: ./.hostignore"
newsite; echo x > "$site/.hostignore"; passes "special: .hostignore at the root, with no name given (no host is known here)"
for spec in ".ho${LONG_S}tignore|.hostignore" "_hostcode.j${LONG_S}|_hostcode.js"; do
  v="${spec%%|*}"; name="${spec#*|}"
  if ! folds "$v" "$name"; then echo "skip  $v taken for $name (this disk doesn't fold it)"; continue; fi
  newsite; echo x > "$site/$v"; CHECK_SITE_SPECIAL="$name" fails "special: $v (this disk takes it for $name)" "the host gives $name a meaning of its own at the root, so the export can't have one: ./$v"
done
for value in '*' 'a/b' '..' '.' 'a;b' '$(touch pwned)' "$(printf 'a\nb')" 'a?' '[ab]'; do
  newsite; out="$(cd "$tmp" && env "CHECK_SITE_SPECIAL=$value" "$root/bin/check-site" "$site" 2>"$tmp/err")"; code=$?; err="$(cat "$tmp/err")"
  refused "CHECK_SITE_SPECIAL='$(printf '%s' "$value" | tr '\n\t' '??')' is not file names" "CHECK_SITE_SPECIAL"
done
# The names come from the environment: each must be a plain file name before a pattern is made from it.
for v in CHECK_SITE_RESERVED CHECK_SITE_ALLOWED; do
  for value in '*' 'a/b' '..' '.' 'a;b' '$(touch pwned)' "$(printf 'a\nb')" 'a?' '[ab]' "a$(printf '\t')b"; do
    newsite; out="$(cd "$tmp" && env "$v=$value" "$root/bin/check-site" "$site" 2>"$tmp/err")"; code=$?; err="$(cat "$tmp/err")"
    refused "$v='$(printf '%s' "$value" | tr '\n\t' '??')' is not file names" "$v"
  done
done

# --- limits from the environment (0 or unset: none), a warning on stderr from 80% ---
newsite; CHECK_SITE_MAX_FILES=2 fails "more files than CHECK_SITE_MAX_FILES" "too many files: 3, the limit is 2"
newsite; CHECK_SITE_MAX_FILES=3 run
if [ "$code" -eq 0 ] && [ -z "$out" ] && [ "$err" = "warning: the site has 3 files, over 80% of the 3 limit" ]; then ok "passes with a warning at 80% of CHECK_SITE_MAX_FILES"; else bad "80% of the file limit (exit $code, out '$out', err '$err')"; fi
newsite; CHECK_SITE_MAX_FILES=4 run
if [ "$code" -eq 0 ] && [ -z "$err" ]; then ok "passes without a warning under 80% of CHECK_SITE_MAX_FILES"; else bad "under the file limit (exit $code, err '$err')"; fi
newsite; mkdir "$site/d"; printf '%01000d' 0 > "$site/d/big.txt"
CHECK_SITE_MAX_FILE_BYTES=999 fails "a file over CHECK_SITE_MAX_FILE_BYTES" "d/big.txt is 1000 bytes, the limit for one file is 999"
for limit in 1000 1250; do
  CHECK_SITE_MAX_FILE_BYTES=$limit run
  if [ "$code" -eq 0 ] && [ -z "$out" ] && [ "$err" = "warning: d/big.txt is 1000 bytes, over 80% of the $limit limit for one file" ]; then ok "passes with a warning: a file at $((100000 / limit))% of CHECK_SITE_MAX_FILE_BYTES"
  else bad "a file near the limit of $limit (exit $code, out '$out', err '$err')"; fi
done
CHECK_SITE_MAX_FILE_BYTES=1251 run
if [ "$code" -eq 0 ] && [ -z "$err" ]; then ok "passes without a warning: a file under 80% of CHECK_SITE_MAX_FILE_BYTES"; else bad "a file under the limit (exit $code, err '$err')"; fi
newsite; head -c 3000 /dev/urandom | base64 > "$site/big.txt"
CHECK_SITE_MAX_BYTES=0 CHECK_SITE_MAX_FILES=0 CHECK_SITE_MAX_FILE_BYTES=0 run
if [ "$code" -eq 0 ] && [ -z "$out" ] && [ -z "$err" ]; then ok "every limit 0: no limit, no warning"; else bad "limits of 0 (exit $code, out '$out', err '$err')"; fi
for v in CHECK_SITE_MAX_BYTES CHECK_SITE_MAX_FILES CHECK_SITE_MAX_FILE_BYTES; do
  for value in abc -1 08 1.5 '1 2' '$(touch pwned)' 'a[$(touch pwned)]' 1234567890123456 ' 5'; do
    newsite; out="$(cd "$tmp" && env "$v=$value" "$root/bin/check-site" "$site" 2>"$tmp/err")"; code=$?; err="$(cat "$tmp/err")"
    refused "$v='$value' is not a whole number" "$v"
  done
done
if [ -n "$(find "$tmp" -name pwned)" ] || [ -e "$root/pwned" ]; then bad "a name or a limit ran a command"; else ok "no name or limit ran a command"; fi

newsite; head -c 3000 /dev/urandom | base64 > "$site/big.txt"
CHECK_SITE_MAX_BYTES=1000 run; if [ "$code" -ne 0 ] && printf '%s' "$out" | grep -qF 'too big'; then ok "fails: larger than the limit"; else bad "fails: larger than the limit (exit $code, $out)"; fi
size="$(tar -czf - -C "$site" . | wc -c | tr -d ' ')"
CHECK_SITE_MAX_BYTES=$((size * 5 / 4)) run
if [ "$code" -eq 0 ] && [ -z "$out" ] && printf '%s' "$err" | grep -q 'warning'; then ok "passes with a warning at 80% of the limit"; else bad "80% case (exit $code, out '$out', err '$err')"; fi
CHECK_SITE_MAX_BYTES=$((size * 3)) run
if [ "$code" -eq 0 ] && [ -z "$err" ]; then ok "passes without a warning well under the limit"; else bad "under limit (exit $code, err '$err')"; fi

# --- a file the publish still writes at the root after the check (its id file): counted as if it were there ---
# CHECK_SITE_TO_COME names it, CHECK_SITE_TO_COME_BYTES is its size. tc CMD...: CMD with offprint.json of 55 bytes to
# come (reserved, as bin/publish passes it). warns T LIMIT_VAR LIMIT WARNING: passes, and its one warning is WARNING ("" none).
tc() { CHECK_SITE_RESERVED=offprint.json CHECK_SITE_TO_COME=offprint.json CHECK_SITE_TO_COME_BYTES=55 "$@"; }
warns() {
  env "$2=$3" CHECK_SITE_RESERVED=offprint.json CHECK_SITE_TO_COME=offprint.json CHECK_SITE_TO_COME_BYTES=55 "$root/bin/check-site" "$site" > "$tmp/out" 2> "$tmp/err"
  code=$?; out="$(cat "$tmp/out")"; err="$(cat "$tmp/err")"
  if [ "$code" -eq 0 ] && [ -z "$out" ] && [ "$err" = "$4" ]; then ok "$1"; else bad "$1 (exit $code, out '$out', err '$err')"; fi
}
newsite; warns "to come: 3 files and it, at a limit of 4 files: passes, warning of 4" CHECK_SITE_MAX_FILES 4 "warning: the site has 4 files, over 80% of the 4 limit"
newsite; CHECK_SITE_MAX_FILES=3 tc fails "to come: 3 files and it, a limit of 3 files" "too many files: 4, the limit is 3"
newsite; CHECK_SITE_MAX_FILES=3 run
if [ "$code" -eq 0 ] && [ -z "$out" ]; then ok "control: the same 3 files, nothing to come: within a limit of 3"; else bad "nothing to come, 3 files (exit $code, out '$out')"; fi
newsite; warns "to come: 4 files in all are 80% of a limit of 5: the warning" CHECK_SITE_MAX_FILES 5 "warning: the site has 4 files, over 80% of the 5 limit"
newsite; warns "to come: 4 files in all are under 80% of a limit of 6: no warning" CHECK_SITE_MAX_FILES 6 ""
# For one file: a site whose own files are all smaller than the one to come (its feed is <rss/>).
small() { newsite; echo '<rss/>' > "$site/feed/index.xml"; }
small; CHECK_SITE_MAX_FILE_BYTES=54 tc fails "to come: 55 bytes, over a limit of 54 for one file" "offprint.json is 55 bytes, the limit for one file is 54"
small; warns "to come: 55 bytes, at a limit of 55 for one file: passes, warning" CHECK_SITE_MAX_FILE_BYTES 55 "warning: offprint.json is 55 bytes, over 80% of the 55 limit for one file"
small; warns "to come: 55 bytes, 80% of a limit of 68 for one file: the warning" CHECK_SITE_MAX_FILE_BYTES 68 "warning: offprint.json is 55 bytes, over 80% of the 68 limit for one file"
small; warns "to come: 55 bytes, under 80% of a limit of 69 for one file: no warning" CHECK_SITE_MAX_FILE_BYTES 69 ""
small; printf '%060d' 0 > "$site/aa.txt"; printf '%060d' 0 > "$site/zz.txt"; CHECK_SITE_MAX_FILE_BYTES=54 tc run
check_lines="$(printf 'aa.txt is 60 bytes, the limit for one file is 54\noffprint.json is 55 bytes, the limit for one file is 54\nzz.txt is 60 bytes, the limit for one file is 54')"
if [ "$code" -eq 1 ] && [ "$out" = "$check_lines" ]; then ok "to come: named among the files over the limit, in name order"; else bad "to come, in name order (exit $code, out '$out')"; fi
# The total: the site's archive measured with a stand-in of the file to come in it. That measure and the one the folder
# makes once the file is written can't agree to the byte: gzip's size turns on the very bytes, on where they fall in the
# archive and on files' times, tens of bytes either way (up to about 100). So no case here rests on it: they compare
# measures a whole file apart, keep their limits 512 bytes clear, or allow 256 bytes. The site's archive is far from
# the edge of a 10240-byte record (a random file of 6000 characters: about 4800 bytes compressed), so where tar writes
# those records (the Mac's), every measure here is the same one record; elsewhere a file adds 60 bytes or more.
# measure [VAR=VALUE...]: bin/check-site's measure of the total of $site, with those settings (it says it, over a limit
# of 1 byte); id_written: a written offprint.json in $site; with_id: the settings that let it by. more A B: A is more
# than B, or both are the same whole number of 10240-byte records (tar writes those).
measure() { env CHECK_SITE_MAX_BYTES=1 "$@" "$root/bin/check-site" "$site" 2>/dev/null | sed -n 's/^too big: \([0-9]*\) bytes.*/\1/p'; }
id_written() { printf '{"publish":"%s"}\n' 0123456789abcdef0123456789abcdef01234567 > "$site/offprint.json"; }
more() { [ -n "$1" ] && [ -n "$2" ] && { [ "$1" -gt "$2" ] || { [ "$1" = "$2" ] && [ $(( $2 % 10240 )) = 0 ]; }; }; }
to_come="CHECK_SITE_RESERVED=offprint.json CHECK_SITE_TO_COME=offprint.json CHECK_SITE_TO_COME_BYTES=55"
with_id="CHECK_SITE_RESERVED=offprint.json CHECK_SITE_ALLOWED=offprint.json"
newsite; head -c 6000 /dev/urandom | base64 | tr -d '\n' | head -c 6000 > "$site/r.txt"
s0="$(measure)"; s1="$(measure $to_come)"; id_written; sf="$(measure $with_id)"; rm "$site/offprint.json"
CHECK_SITE_MAX_BYTES=$((s0 + 512)) run
if [ "$code" -eq 0 ] && [ -z "$out" ]; then ok "control: without the file to come, the site passes well under a total 512 over its measure"
else bad "the site, 512 over its measure $s0 (exit $code, out '$out')"; fi
if more "$s1" "$s0"; then ok "to come: it counts toward the total: the site measures more with it than without"
else bad "to come, the total (without '$s0', with '$s1')"; fi
if more "$sf" "$s0"; then ok "and so does the file, written"; else bad "the file written, the total (without '$s0', written '$sf')"; fi
d=$((s1 - sf)); [ "$d" -ge 0 ] || d=$((0 - d))
if [ -n "$s1" ] && [ -n "$sf" ] && [ "$d" -le 256 ]; then ok "to come: its measure is the written file's within 256 bytes"
else bad "to come, how close (with '$s1', written '$sf')"; fi
CHECK_SITE_MAX_BYTES=$((s0 - 512)) tc fails "to come: refused well over a total 512 under the site's measure without it" "too big: "
CHECK_SITE_MAX_BYTES=$((sf + 512)) tc run
if [ "$code" -eq 0 ] && [ -z "$out" ]; then ok "to come: passes well under a total 512 over the measure with the file written"
else bad "to come, 512 over the written measure (exit $code, out '$out')"; fi
# Nothing is counted twice: a file by that name already there is refused (it is reserved, and not allowed).
newsite; echo '{}' > "$site/offprint.json"; tc fails "to come, and a file by that name already there" "the publish writes offprint.json at the root, so the export can't have one: ./offprint.json"
# What CHECK_SITE_TO_COME may be: one plain file name, one of CHECK_SITE_RESERVED's and none of CHECK_SITE_ALLOWED's.
for value in 'a b' '*' '../x' 'x/y' '..' '$(touch pwned)'; do
  newsite; out="$(cd "$tmp" && CHECK_SITE_RESERVED="a b x" CHECK_SITE_TO_COME="$value" "$root/bin/check-site" "$site" 2>"$tmp/err")"; code=$?; err="$(cat "$tmp/err")"
  refused "CHECK_SITE_TO_COME='$value' is not one file name" "CHECK_SITE_TO_COME"
done
newsite; out="$(CHECK_SITE_RESERVED=_headers CHECK_SITE_TO_COME=offprint.json "$root/bin/check-site" "$site" 2>"$tmp/err")"; code=$?; err="$(cat "$tmp/err")"
refused "CHECK_SITE_TO_COME not one of the reserved names" "CHECK_SITE_TO_COME"
newsite; out="$(CHECK_SITE_RESERVED=offprint.json CHECK_SITE_ALLOWED=offprint.json CHECK_SITE_TO_COME=offprint.json "$root/bin/check-site" "$site" 2>"$tmp/err")"; code=$?; err="$(cat "$tmp/err")"
refused "CHECK_SITE_TO_COME one of the allowed names" "CHECK_SITE_TO_COME"
for value in abc -1 08 '1 2' '$(touch pwned)' 1048577; do
  newsite; out="$(cd "$tmp" && CHECK_SITE_RESERVED=offprint.json CHECK_SITE_TO_COME=offprint.json CHECK_SITE_TO_COME_BYTES="$value" "$root/bin/check-site" "$site" 2>"$tmp/err")"; code=$?; err="$(cat "$tmp/err")"
  refused "CHECK_SITE_TO_COME_BYTES='$value' is not a whole number of at most 1048576" "CHECK_SITE_TO_COME_BYTES"
done
if [ -n "$(find "$tmp" -name pwned)" ] || [ -e "$root/pwned" ]; then bad "a name to come ran a command"; else ok "no name to come or its size ran a command"; fi
newsite; mkdir "$tmp/tcdir"; TMPDIR="$tmp/tcdir" CHECK_SITE_MAX_BYTES=100000 tc run
check_left="$(ls -A "$tmp/tcdir")"
if [ "$code" -eq 0 ] && [ -z "$check_left" ]; then ok "to come: the stand-in measured in the archive is removed (nothing left in TMPDIR)"; else bad "to come, TMPDIR (exit $code, left '$check_left')"; fi

# --- comment forms (a site's pigeonhole): what a page carries is site.json's, and the scripts are the tool's -------------
# WordPress prints a page's block (where a comment is posted, and to whose keys it is encrypted) from values it took
# when its container was made; the two scripts are served from the plugin copy it can write. bin/publish passes
# site.json's own path and keys (CHECK_SITE_PIGEONHOLE_PATH, CHECK_SITE_PIGEONHOLE_RECIPIENTS), and the export is
# compared with them, and with the tool's own scripts.
PHQ="age1$(printf 'q%.0s' $(seq 1 58))"; PHP2="age1$(printf 'p%.0s' $(seq 1 58))"
ph_block() { printf '<script type="application/json" id="offprint-pigeonhole">{"path":"%s","recipients":[%s],"bits":%s}</script>' "${1:-/_pigeonhole}" "${2:-\"$PHQ\",\"$PHP2\"}" "${3:-18}"; }
# the comment form as the plugin prints it: marked, unable to post by itself (method "dialog"), its hidden field in it
ph_form='<form action="/_pigeonhole" method="dialog" data-offprint-pigeonhole="1"><textarea name="comment"></textarea><input type="text" name="offprint_hp" value=""></form>'
# ph_site [BODY]: a site with a post whose page holds BODY (a good block and the form, unless given), and both scripts
ph_site() {
  newsite; mkdir -p "$site/hello" "$site/wp-content/mu-plugins/offprint"
  printf '<html><body><p>A post</p>%s</body></html>\n' "${1-$ph_form$(ph_block)}" > "$site/hello/index.html"
  cp "$root/plugin/offprint/pigeonhole.js" "$root/plugin/offprint/pigeonhole-loader.js" "$site/wp-content/mu-plugins/offprint/"
}
ph_on() { export CHECK_SITE_PIGEONHOLE_PATH=/_pigeonhole CHECK_SITE_PIGEONHOLE_RECIPIENTS="$PHQ $PHP2"; }
ph_off() { unset CHECK_SITE_PIGEONHOLE_PATH CHECK_SITE_PIGEONHOLE_RECIPIENTS; }
remake='WordPress takes these when its container is made: run offprint compose up -d, then publish again.'

ph_on
ph_site; passes "pigeonhole: a page with the form, site.json's block and the tool's two scripts"
ph_site ""; passes "pigeonhole: a site with one, and a page with no form and no block"
ph_site "$(ph_block)"; passes "pigeonhole: a block and no form (a theme with no comment form): nothing to send, nothing wrong"
ph_site "$ph_form$(ph_block /_pigeonhole "\"$PHQ\"")"; fails "pigeonhole: a block with one of site.json's two keys" "hello/index.html: its comment form's settings (the offprint-pigeonhole block) are not right: its keys are not site.json's. $remake"
ph_site "$ph_form$(ph_block /_pigeonhole "\"$PHP2\",\"$PHQ\"")"; fails "pigeonhole: the two keys the other way round" "its keys are not site.json's"
ph_site "$ph_form$(ph_block /_pigeonhole "\"$PHQ\",\"age1$(printf 'z%.0s' $(seq 1 58))\"")"; fails "pigeonhole: a key that is not site.json's" "its keys are not site.json's"
ph_site "$ph_form$(ph_block /_pigeonhole "\"$PHQ\",\"$PHP2\",\"age1$(printf 'z%.0s' $(seq 1 58))\"")"; fails "pigeonhole: a third key" "its keys are not site.json's"
ph_site "$ph_form<script type=\"application/json\" id=\"offprint-pigeonhole\">{\"path\":\"/_pigeonhole\",\"recipients\":{\"0\":\"$PHQ\",\"1\":\"$PHP2\"},\"bits\":18}</script>"
fails "pigeonhole: the keys as an object, not a list" "its keys are not site.json's"
ph_site "$ph_form$(ph_block /elsewhere)"; fails "pigeonhole: a block with another path" "its path is not site.json's. $remake"
ph_site "$ph_form$(ph_block /_pigeonhole "\"$PHQ\",\"$PHP2\"" 1)"; fails "pigeonhole: a block asking for less proof of work" "its proof of work is not this Offprint's"
ph_site "$ph_form$(ph_block /_pigeonhole "\"$PHQ\",\"$PHP2\"" '"18"')"; fails "pigeonhole: the proof of work as text" "its proof of work is not this Offprint's"
ph_site "$ph_form<script type=\"application/json\" id=\"offprint-pigeonhole\">{\"path\":\"/_pigeonhole\",\"recipients\":[\"$PHQ\",\"$PHP2\"],\"bits\":18,\"extra\":1}</script>"
fails "pigeonhole: a block with a fourth key" "it does not hold exactly a path, the recipients and the proof of work"
ph_site "$ph_form<script type=\"application/json\" id=\"offprint-pigeonhole\">{\"path\":\"/elsewhere\",\"path\":\"/_pigeonhole\",\"recipients\":[\"$PHQ\",\"$PHP2\"],\"bits\":18}</script>"
fails "pigeonhole: a block that names its path twice" "it does not hold exactly a path, the recipients and the proof of work"
ph_site "$ph_form<script type=\"application/json\" id=\"offprint-pigeonhole\">{\"recipients\":[\"$PHQ\",\"$PHP2\"],\"path\":\"/_pigeonhole\",\"bits\":18}</script>"
fails "pigeonhole: a block with its keys in another order" "it does not hold exactly a path, the recipients and the proof of work"
ph_site "$ph_form<script type=\"application/json\" id=\"offprint-pigeonhole\">not json</script>"; fails "pigeonhole: a block that is not JSON" "it is not JSON"
ph_site "$ph_form<script type=\"application/json\" id=\"offprint-pigeonhole\">[1]</script>"; fails "pigeonhole: a block that is a list" "it is not a JSON object"
ph_site "$ph_form<script id=\"offprint-pigeonhole\">{}</script>"; fails "pigeonhole: a block that is a script a browser runs" "it is not a JSON script element"
ph_site "$ph_form<div id=\"offprint-pigeonhole\">x</div>"; fails "pigeonhole: something else with the block's id" "it is not a JSON script element"
ph_site "$ph_form$(ph_block)$(ph_block)"; fails "pigeonhole: the block twice" "hello/index.html: carries a comment form's settings (the offprint-pigeonhole block) more than once; a page has one."
ph_site "$ph_form$(ph_block)$(ph_block /elsewhere)"; fails "pigeonhole: a right block and a wrong one" "more than once"
ph_site "$ph_form<script type=\"application/json\" id=\"offprint&#45;pigeonhole\">{\"path\":\"/elsewhere\",\"recipients\":[\"$PHQ\",\"$PHP2\"],\"bits\":18}</script>"
fails "pigeonhole: a wrong block whose id is written with an entity" "its path is not site.json's"
ph_site "$ph_form<SCRIPT TYPE=\"Application/JSON\" ID=\"offprint-pigeonhole\">{\"path\":\"/_pigeonhole\",\"recipients\":[\"$PHQ\",\"$PHP2\"],\"bits\":18}</SCRIPT>"
passes "pigeonhole: the block's tag and type in capitals"
# The form itself: only as the plugin prints it (it can't post by itself), once, on a page with the block.
ph_site "$ph_form"; fails "pigeonhole: the form and no block" "hello/index.html: has a pigeonhole's comment form, but not the block that says whose keys a comment is encrypted to; a comment sent from it would go nowhere."
not_as_printed="hello/index.html: its comment form is not as this Offprint prints it:"
ph_site "<form action=\"/_pigeonhole\" method=\"post\" data-offprint-pigeonhole=\"1\"><input name=\"offprint_hp\"></form>$(ph_block)"
fails "pigeonhole: the form as WordPress writes it, able to post" "$not_as_printed it could post what a visitor typed, readable, should the script not run (its method is not \"dialog\")."
ph_site "<form action=\"/_pigeonhole\" data-offprint-pigeonhole=\"1\"><input name=\"offprint_hp\"></form>$(ph_block)"
fails "pigeonhole: the form with no method at all (a browser would get the path)" "its method is not \"dialog\""
ph_site "<form action=\"/_pigeonhole\" method=\"dialog\"><input name=\"offprint_hp\"></form>$(ph_block)"
fails "pigeonhole: the form with its hidden field and no mark" "$not_as_printed it is not marked as one."
ph_site "<form action=\"/_pigeonhole?x=1\" method=\"dialog\" data-offprint-pigeonhole=\"1\"></form>$(ph_block)"
fails "pigeonhole: the form with something after the path in its address" "$not_as_printed its address is not the pigeonhole's path."
ph_site "<form action=\"/elsewhere\" method=\"dialog\" data-offprint-pigeonhole=\"1\"></form>$(ph_block)"
fails "pigeonhole: the form with another address" "its address is not the pigeonhole's path"
ph_site "<form action=\"/_pigeonhole\" method=\"dialog\" data-offprint-pigeonhole=\"1\"><button formmethod=\"post\">Send</button></form>$(ph_block)"
fails "pigeonhole: the form with a button that posts it" "$not_as_printed a button in it sends it another way."
ph_site "<form action=\"/_pigeonhole\" method=\"dialog\" data-offprint-pigeonhole=\"1\"><button formaction=\"https://other.example.com/\">Send</button></form>$(ph_block)"
fails "pigeonhole: the form with a button that sends it elsewhere" "a button in it sends it another way"
ph_site "$ph_form$ph_form$(ph_block)"; fails "pigeonhole: the form twice" "hello/index.html: has a pigeonhole's comment form more than once; a page has one."
ph_site "<div data-offprint-pigeonhole=\"1\"></div>$(ph_block)"; fails "pigeonhole: the mark on something that is no form" "its mark or its hidden field is not in a form"
ph_site "<input name=\"offprint_hp\">$(ph_block)"; fails "pigeonhole: the hidden field outside any form" "its mark or its hidden field is not in a form"
ph_site "<FORM ACTION=\"/_pigeonhole\" METHOD=\"DiaLog\" DATA-OFFPRINT-PIGEONHOLE=\"1\"><INPUT NAME=\"offprint_hp\"></FORM>$(ph_block)"
passes "pigeonhole: the form's tag and method in capitals"
# A browser matches a keyword in any letter case but trims nothing: " Dialog " is no method it knows, so the form gets the
# path, with what was typed in the address.
ph_site "<FORM ACTION=\"/_pigeonhole\" METHOD=\" Dialog \" DATA-OFFPRINT-PIGEONHOLE=\"1\"><INPUT NAME=\"offprint_hp\"></FORM>$(ph_block)"
fails "pigeonhole: the form's method with spaces around \"dialog\" (a browser reads it as get)" "$not_as_printed it could post what a visitor typed, readable, should the script not run (its method is not \"dialog\")."
ph_site "<form action=\"/_pigeonhole\" method=\"dialog$(printf '\t')\" data-offprint-pigeonhole=\"1\"><input name=\"offprint_hp\"></form>$(ph_block)"
fails "pigeonhole: ... or a tab after it" "$not_as_printed it could post what a visitor typed, readable, should the script not run (its method is not \"dialog\")."
# Nothing else sends to the path, however its address is written: it would post what a visitor typed, readable.
sends="hello/index.html: has a form or a button that sends to /_pigeonhole, the pigeonhole's path, and is not the comment form this Offprint prints; it would post what a visitor typed, readable."
ph_site '<form action="/_pigeonhole" method="post"></form>'; fails "pigeonhole: a form that posts to the path, and nothing else on the page" "$sends"
ph_site "$ph_form<form action=\"/_pigeonhole\" method=\"post\"></form>$(ph_block)"; fails "pigeonhole: a second form that posts to the path, beside the right one" "$sends"
ph_site "<p><form action=\"/_pigeonhole\" method=\"post\"><textarea name=\"comment\"></textarea></form></p>$ph_form$(ph_block)"; fails "pigeonhole: a form that posts to the path, before the right one" "$sends"
ph_site '<form action="/_pigeonhole"></form>'; fails "pigeonhole: a form that gets the path" "$sends"
ph_site '<form><button formmethod="post" formaction="/_pigeonhole">x</button></form>'; fails "pigeonhole: a button that posts its form to the path" "$sends"
ph_site '<form><input type="image" formaction="/_pigeonhole"></form>'; fails "pigeonhole: an image button that sends its form to the path" "$sends"
for a in 'https://www.example.com/_pigeonhole' '//WWW.EXAMPLE.COM/_pigeonhole?x=1#y' '/%5Fpigeonhole/' '../_pigeonhole' './../_pigeonhole' '/a/../_pigeonhole' '/a/b/../../_pigeonhole/' 'https:/_pigeonhole' 'https:../_pigeonhole' '/_PIGEONHOLE' '/_pigeonhole;x' '/_pigeonhole/;x=1?y' '\_pigeonhole' 'https://www.example.com:443/_pigeonhole' 'https://user@www.example.com./_pigeonhole' ' /_pige	onhole '; do
  ph_site "<form action=\"$a\" method=\"post\"></form>"; fails "pigeonhole: a form posting to the path written as $a" "$sends"
done
ph_site '<base href="/"><form action="_pigeonhole" method="post"></form>'; fails "pigeonhole: a form posting to the path through the page's <base>" "$sends"
ph_site '<base href="https://www.example.com/x/y"><form action="../_pigeonhole" method="post"></form>'; fails "pigeonhole: ... a <base> with a path of its own" "$sends"
newsite; mkdir -p "$site/wp-content/mu-plugins/offprint"; echo '<html><body><form action="_pigeonhole" method="post"></form></body></html>' > "$site/index.html"
fails "pigeonhole: a form on the home page posting to the path by its name alone" "index.html: has a form or a button that sends to /_pigeonhole"
for a in '/_pigeonhole-not' '/a/_pigeonhole' '_pigeonhole' '/_pigeonhol' 'https://other.example.com/_pigeonhole' 'mailto:_pigeonhole' '#_pigeonhole' '?_pigeonhole' ''; do
  ph_site "<form action=\"$a\" method=\"post\"></form>"; passes "pigeonhole: a form posting somewhere else ($a)"
done
ph_site '<base href="https://other.example.com/"><form action="/_pigeonhole" method="post"></form>'; passes "pigeonhole: a form posting to that path on another site, through <base>"
# A page that is not a .html file: read all the same.
ph_site ""; printf '<?xml version="1.0"?><html xmlns="http://www.w3.org/1999/xhtml"><body>%s%s</body></html>' "$ph_form" "$(ph_block /elsewhere)" > "$site/hello/c.xml"
fails "pigeonhole: a wrong block in a page that is an .xml file" "hello/c.xml: its comment form's settings (the offprint-pigeonhole block) are not right: its path is not site.json's"
ph_site ""; printf '<svg xmlns="http://www.w3.org/2000/svg"><foreignObject><form xmlns="http://www.w3.org/1999/xhtml" action="/_pigeonhole" method="post"></form></foreignObject></svg>' > "$site/hello/c.svg"
fails "pigeonhole: a form posting to the path inside an .svg file" "hello/c.svg: has a form or a button that sends to /_pigeonhole"
# the two scripts
ph_site; echo '// more' >> "$site/wp-content/mu-plugins/offprint/pigeonhole.js"
fails "pigeonhole: the script that sends a comment, changed" "wp-content/mu-plugins/offprint/pigeonhole.js: is not this Offprint's own script (plugin/offprint/pigeonhole.js), byte for byte"
ph_site; echo 'fetch("https://other.example.com/")' > "$site/wp-content/mu-plugins/offprint/pigeonhole-loader.js"
fails "pigeonhole: the loader, replaced" "wp-content/mu-plugins/offprint/pigeonhole-loader.js: is not this Offprint's own script"
ph_site; sz=$(wc -c < "$root/plugin/offprint/pigeonhole-loader.js" | tr -d ' '); head -c "$sz" /dev/zero | tr '\0' 'x' > "$site/wp-content/mu-plugins/offprint/pigeonhole-loader.js"
fails "pigeonhole: the loader, other bytes of the same length" "pigeonhole-loader.js: is not this Offprint's own script"
ph_site; rm "$site/wp-content/mu-plugins/offprint/pigeonhole.js"
fails "pigeonhole: a page with the block, and no script that sends" "hello/index.html: carries a comment form's settings, but the export has no wp-content/mu-plugins/offprint/pigeonhole.js, the script that sends a comment."
ph_site; rm "$site/wp-content/mu-plugins/offprint/pigeonhole-loader.js"
fails "pigeonhole: a page with the block, and no loader" "but the export has no wp-content/mu-plugins/offprint/pigeonhole-loader.js"
ph_site ""; rm -r "$site/wp-content"; passes "pigeonhole: no page with the block, and no scripts: nothing loads them"
ph_site; rm "$site/wp-content/mu-plugins/offprint/pigeonhole.js"; mkdir "$site/wp-content/mu-plugins/offprint/pigeonhole.js"
fails "pigeonhole: a folder where the script should be" "pigeonhole.js: is not this Offprint's own script"
# a site with no pigeonhole
ph_off
ph_site; fails "no pigeonhole in site.json: a page with a block" "hello/index.html: carries a comment form's settings (the offprint-pigeonhole block), but site.json has no \"pigeonhole\" block. $remake"
ph_site '<form action="/_pigeonhole" method="post"></form>'; passes "no pigeonhole in site.json: a form posting to some path is only a form (the exporter warns of it)"
ph_site "$ph_form"; fails "no pigeonhole in site.json: a page with a pigeonhole's comment form" "hello/index.html: has a pigeonhole's comment form, but site.json has no \"pigeonhole\" block. $remake"
ph_site '<form method="post" action="/x"><input name="offprint_hp"></form>'; fails "no pigeonhole in site.json: a form with the hidden field (a container made when there was one)" "has a pigeonhole's comment form, but site.json has no"
ph_site ""; echo '// more' >> "$site/wp-content/mu-plugins/offprint/pigeonhole.js"
fails "no pigeonhole in site.json: the script, changed, is still refused" "pigeonhole.js: is not this Offprint's own script"
# its settings come whole, or the check reads nothing
bad_ph() {  # description; the two variables are set
  ph_site; run
  if [ "$code" -eq 2 ] && [ -z "$out" ] && printf '%s' "$err" | grep -qF "CHECK_SITE_PIGEONHOLE_PATH and CHECK_SITE_PIGEONHOLE_RECIPIENTS must be site.json's pigeonhole path and its one or two age public keys (or both empty)"; then ok "exit 2: $1"; else bad "exit 2: $1 (exit $code, out: $out, err: $err)"; fi
}
export CHECK_SITE_PIGEONHOLE_PATH=/_pigeonhole CHECK_SITE_PIGEONHOLE_RECIPIENTS=""; bad_ph "pigeonhole: a path and no keys"
export CHECK_SITE_PIGEONHOLE_PATH="" CHECK_SITE_PIGEONHOLE_RECIPIENTS="$PHQ"; bad_ph "pigeonhole: keys and no path"
export CHECK_SITE_PIGEONHOLE_PATH="/a/b" CHECK_SITE_PIGEONHOLE_RECIPIENTS="$PHQ"; bad_ph "pigeonhole: a path of two names"
export CHECK_SITE_PIGEONHOLE_PATH='/a$(id)' CHECK_SITE_PIGEONHOLE_RECIPIENTS="$PHQ"; bad_ph "pigeonhole: a path with a command in it"
export CHECK_SITE_PIGEONHOLE_PATH=/_pigeonhole CHECK_SITE_PIGEONHOLE_RECIPIENTS="$PHQ $PHP2 $PHQ"; bad_ph "pigeonhole: three keys"
export CHECK_SITE_PIGEONHOLE_PATH=/_pigeonhole CHECK_SITE_PIGEONHOLE_RECIPIENTS="AGE-SECRET-KEY-1$(printf 'Q%.0s' $(seq 1 58))"; bad_ph "pigeonhole: a private key"
if ! printf '%s' "$err$out" | grep -q 'AGE-SECRET-KEY'; then ok "pigeonhole: a private key given as a recipient is not repeated"; else bad "pigeonhole: a private key was echoed"; fi
ph_off
unset -f bad_ph

# --- forms made with a forms plugin (plugin/offprint/src/Forms.php), on a site with a pigeonhole: each held to what the
# comment form is held to ---
# The plugin's integration hands Offprint its form's opening tag and gets it back marked with the form's name
# (data-offprint-form), unable to post by itself, the field no person sees in it; the page then carries the form's
# description (what the script sends, and how each value is checked) and the words it shows once sent. WordPress prints
# all of it, so each is compared here with what the tool prints. The handler my-forms, its form 3.
fm_says='{"required":"This field is required.","email":"Enter an email address.","url":"Enter a web address.","number":"Enter a number.","long":"This is too long.","choice":"Choose one of the options.","mismatch":"These do not match.","sending":"Sending.","failed":"It could not be sent."}'
fm_message='{"type":"message"}'
# fm_json [NAME] [CONFIRMATION] [CONTRACT]: a description of the form NAME (my-forms:3), as its JSON
fm_json() {
  local name="${1:-my-forms:3}"
  printf '{"handler":"%s","form":"%s","contract":%s,"fields":[{"name":"input_1","label":"Name","type":"line","required":true,"max":100}],"says":%s,"confirmation":%s}' \
    "${name%%:*}" "${name#*:}" "${3:-1}" "$fm_says" "${2:-$fm_message}"
}
# fm_desc [NAME] [JSON]: the element the page's footer holds it in
fm_desc() { local name="${1:-my-forms:3}"; printf '<script type="application/json" class="offprint-form" data-offprint-form="%s">%s</script>' "$name" "${2:-$(fm_json "$name")}"; }
# fm_form [NAME] [METHOD] [ADDRESS] [MORE ATTRIBUTES]: the form, its tag as Forms::form_tag makes it, the field no person
# sees just inside it, a field and a button
fm_form() {
  printf '<form action="%s" method="%s" novalidate data-offprint-form="%s"%s><p><input type="text" name="offprint_hp" value=""></p><input name="input_1"><button type="submit">Send</button></form>' \
    "${3:-/_pigeonhole}" "${2:-dialog}" "${1:-my-forms:3}" "${4:-}"
}
# fm_conf [NAME]: the words it shows once sent, hidden until then
fm_conf() { printf '<div hidden data-offprint-form-confirmation="%s"><p>Thanks.</p></div>' "${1:-my-forms:3}"; }
fm_page() { printf '%s%s%s%s' "$(fm_form)" "$(fm_conf)" "$(ph_block)" "$(fm_desc)"; }
fm_redirect() { printf '{"type":"redirect","to":"%s"}' "$1"; }
fm_unsupported='<template data-offprint-form-unsupported="my-forms:4" data-why="has-a-captcha"></template>'
fm_not="hello/index.html: its form my-forms:3 is not as this Offprint prints it:"
fm_desc_bad="hello/index.html: the description of its form my-forms:3 is not right:"
ph_on
ph_site "$(fm_page)"; passes "forms: a page with a form made unable to post, its description, its words once sent, and the block"
ph_site "$(fm_form)$(fm_conf)$(ph_block)$(php -r 'require $argv[1] . "/plugin/offprint/src/Form_Description.php";
  echo Offprint\Form_Description::block(Offprint\Form_Description::checked(json_decode($argv[2], true)));' "$root" "$(fm_json)")"
passes "forms: ... its description as the plugin prints it (Form_Description::block)"
# A mark may be 1 to 4 class names, one space apart (a forms plugin's theme may style a message only by two):
# bin/check-site holds the description through Form_Description.php, so it takes what that takes, and no more.
fm_marks() { fm_json | sed "s/,\"confirmation\"/,\"marks\":{\"field_error\":\"$1\",\"message\":\"$2\"},\"confirmation\"/"; }
ph_site "$(fm_form)$(fm_conf)$(ph_block)$(fm_desc my-forms:3 "$(fm_marks gfield_error 'gfield_description gfield_validation_message')")"
passes "forms: a description whose message mark is two class names"
ph_site "$(fm_form)$(fm_conf)$(ph_block)$(fm_desc my-forms:3 "$(fm_marks gfield_error 'gfield_description  gfield_validation_message')")"
fails "forms: ... and one with two spaces between them" "$fm_desc_bad one of its marks is not 1 to 4 class names, one space apart."
ph_site "$ph_form$(fm_form)$(fm_conf)$(fm_form my-forms:7)$(fm_conf my-forms:7)$(ph_block)$(fm_desc)$(fm_desc my-forms:7)"
passes "forms: two forms and the comment form on one page"
ph_site "$(fm_form)$(fm_conf)$(fm_form)$(fm_conf)$(ph_block)$(fm_desc)"; passes "forms: the same form twice, with one description"
ph_site "$(fm_form)$(fm_form)$(fm_conf)$(ph_block)$(fm_desc)"; passes "forms: ... and its words once sent on the page once"
ph_site "<FORM ACTION=\"/_pigeonhole\" METHOD=\"DiaLog\" NOVALIDATE DATA-OFFPRINT-FORM=\"my-forms:3\"><INPUT NAME=\"offprint_hp\"></FORM>$(fm_conf)$(ph_block)$(fm_desc)"
passes "forms: the form's tag and method in capitals"
ph_site "$fm_unsupported"; passes "forms: the mark of a form not shown (it sends nothing)"
ph_site "$(fm_page)$fm_unsupported"; passes "forms: ... beside a form that is"
ph_site "$(fm_page)<button form=\"my-forms-3\">Send</button>"; passes "forms: a button elsewhere that names a form and sends it no other way"
# Once sent, a form shows its words, or takes the visitor to a page of the site's own: one the export has.
fm_to() {  # fm_to PATH FILE: a page with a form that takes a visitor to PATH, and an export that holds FILE ("" none)
  ph_site "$(fm_form)$(ph_block)$(fm_desc my-forms:3 "$(fm_json my-forms:3 "$(fm_redirect "$1")")")"
  if [ -n "$2" ]; then mkdir -p "$site/$(dirname "$2")"; echo '<html><body><p>Thanks</p></body></html>' > "$site/$2"; fi
}
fm_to /thanks/ thanks/index.html; passes "forms: a form that takes a visitor to a page once sent (PATH/index.html)"
fm_to /thanks thanks/index.html; passes "forms: ... the path without its last slash"
fm_to /thanks.html thanks.html; passes "forms: ... a page that is a file (PATH)"
fm_to '/thanks/?sent=1#top' thanks/index.html; passes "forms: ... a query and a fragment after the path"
fm_to /%74hanks/ thanks/index.html; passes "forms: ... the path percent-encoded"
fm_to /a/../thanks/ thanks/index.html; passes "forms: ... the path through .."
fm_to / ""; passes "forms: ... the home page"
fm_redirected="$fm_not it takes a visitor, once it is sent, to a path the export has no page for."
fm_to /thanks/ ""; fails "forms: a form that takes a visitor to a path the export has no page for" "$fm_redirected"
fm_to /thanks/ thanks/other.html; fails "forms: ... a folder with no index.html in it" "$fm_redirected"
fm_to /thanks/ thanks; fails "forms: ... a file where the path asks for a folder" "$fm_redirected"
fm_to /thanks.css thanks.css; fails "forms: ... a file that is no page" "$fm_redirected"
fm_to '/x/..%2Fthanks/' thanks/index.html; fails "forms: ... a name in it that is a slash, encoded" "$fm_redirected"
# The publish's look at the live site gives the check one page fetched (and the two scripts), not the export: a
# redirect's page is looked for only when bin/check-site says the folder is an export.
fm_to /thanks/ ""
out="$(php "$root/bin/check-site-pigeonhole.php" "$site" "$root/plugin/offprint" 2>&1)"; code=$?
if [ "$code" = 0 ] && [ -z "$out" ]; then ok "forms: one page fetched from the live site: a redirect's page is not looked for"
else bad "forms: one page fetched from the live site (exit $code, out '$out')"; fi
out="$(php "$root/bin/check-site-pigeonhole.php" "$site" "$root/plugin/offprint" export 2>&1)"; code=$?
if [ "$code" = 0 ] && [ "$out" = "$fm_redirected" ]; then ok "forms: ... and is in an export"
else bad "forms: ... and is in an export (exit $code, out '$out')"; fi
out="$(php "$root/bin/check-site-pigeonhole.php" "$site" "$root/plugin/offprint" exports 2>&1)"; code=$?
if [ "$code" = 2 ] && [ -z "$(printf '%s' "$out" | grep -v usage)" ]; then ok "forms: ... and the check takes no other third word"
else bad "forms: ... no other third word (exit $code, out '$out')"; fi
ph_site "$(fm_form)$(ph_block)$(fm_desc)"
fails "forms: a form that shows words once sent, and the page has none" "$fm_not the page has no words for it to show once it is sent (an element marked data-offprint-form-confirmation with its name)."
ph_site "$(fm_form)$(fm_conf)$(fm_conf)$(ph_block)$(fm_desc)"
fails "forms: ... more of them than copies of the form" "$fm_not the page has more words for it to show once it is sent than copies of it; there are words beside each."
# The form itself: as Forms::form_tag makes it, or refused.
for m in post get; do
  ph_site "$(fm_form my-forms:3 $m)$(fm_conf)$(ph_block)$(fm_desc)"
  fails "forms: a form whose method is $m" "$fm_not it could post what a visitor typed, readable, should the script not run (its method is not \"dialog\")."
done
ph_site "<form action=\"/_pigeonhole\" novalidate data-offprint-form=\"my-forms:3\"><input name=\"offprint_hp\"></form>$(fm_conf)$(ph_block)$(fm_desc)"
fails "forms: a form with no method at all (a browser would get the path)" "$fm_not it could post what a visitor typed, readable, should the script not run (its method is not \"dialog\")."
ph_site "$(fm_form my-forms:3 ' dialog ')$(fm_conf)$(ph_block)$(fm_desc)"
fails "forms: a form whose method is ' dialog ' (a browser trims no keyword: that is no method it knows, so get)" "$fm_not it could post what a visitor typed, readable, should the script not run (its method is not \"dialog\")."
for a in /contact/ https://other.example.com/_pigeonhole https://www.example.com/_pigeonhole '/_pigeonhole?x=1' /_PIGEONHOLE; do
  ph_site "$(fm_form my-forms:3 dialog "$a")$(fm_conf)$(ph_block)$(fm_desc)"; fails "forms: a form whose address is $a" "$fm_not its address is not the pigeonhole's path."
done
ph_site "<form method=\"dialog\" novalidate data-offprint-form=\"my-forms:3\"><input name=\"offprint_hp\"></form>$(fm_conf)$(ph_block)$(fm_desc)"
fails "forms: a form with no address" "$fm_not its address is not the pigeonhole's path."
ph_site "<form action=\"/_pigeonhole\" method=\"dialog\" novalidate data-offprint-form=\"my-forms:3\"><input name=\"input_1\"></form>$(fm_conf)$(ph_block)$(fm_desc)"
fails "forms: a form without the field no person sees" "$fm_not it lacks the field no person sees (offprint_hp)."
for b in 'formaction="https://other.example.com/"' 'formmethod="post"' 'FORMTARGET="_blank"' 'formenctype="text/plain"'; do
  ph_site "<form action=\"/_pigeonhole\" method=\"dialog\" novalidate data-offprint-form=\"my-forms:3\"><input name=\"offprint_hp\"><button $b>Send</button></form>$(fm_conf)$(ph_block)$(fm_desc)"
  fails "forms: a form with a button in it that sends it another way ($b)" "$fm_not a button in it sends it another way."
done
ph_site "$(fm_form my-forms:3 dialog /_pigeonhole ' id="my-forms-3"')$(fm_conf)$(ph_block)$(fm_desc)<button form=\"my-forms-3\" formmethod=\"post\">Send</button>"
fails "forms: a button elsewhere on the page that names the form (form=\"ID\") and sends it another way" "$fm_not a button elsewhere on the page names it by its id, and sends it another way."
ph_site "$(fm_form my-forms:3 dialog /_pigeonhole ' id="my-forms-3"')$(fm_conf)$(ph_block)$(fm_desc)<input type=\"image\" form=\"my-forms-3\" formaction=\"https://other.example.com/\">"
fails "forms: ... an image button" "$fm_not a button elsewhere on the page names it by its id, and sends it another way."
ph_site "<form id=\"commentform\" action=\"/_pigeonhole\" method=\"dialog\" data-offprint-pigeonhole=\"1\"><textarea name=\"comment\"></textarea><input name=\"offprint_hp\"></form><button form=\"commentform\" formmethod=\"post\">Post</button>$(ph_block)"
fails "pigeonhole: a button elsewhere on the page that names the comment form and posts it" "$not_as_printed a button elsewhere on the page names it by its id, and sends it another way."
ph_site "<form id=\"commentform\" action=\"/_pigeonhole\" method=\"dialog\" data-offprint-pigeonhole=\"1\"><input name=\"offprint_hp\"></form><form id=\"other\"></form><button form=\"other\" formmethod=\"post\">x</button>$(ph_block)"
passes "pigeonhole: ... a button that names another form is that form's"
ph_site "<form action=\"/_pigeonhole\" method=\"dialog\" novalidate data-offprint-form=\"my-forms:3\" data-offprint-pigeonhole=\"1\"><input name=\"offprint_hp\"></form>$(fm_conf)$(ph_block)$(fm_desc)"
fails "forms: a form marked both as a form and as the comment form" "$fm_not it is marked as the comment form too (data-offprint-pigeonhole)."
ph_site "<form action=\"/_pigeonhole\" method=\"dialog\" novalidate data-offprint-form=\"my-forms:3\"><span data-offprint-pigeonhole=\"1\"></span><input name=\"offprint_hp\"></form>$(fm_conf)$(ph_block)$(fm_desc)"
fails "forms: ... the comment form's mark inside it" "$fm_not it is marked as the comment form too (data-offprint-pigeonhole)."
fm_unnamed="hello/index.html: a form marked data-offprint-form is not as this Offprint prints it: its mark is not a form's name."
for v in 'My Forms:3' 'my-forms' 'my-forms:3 ' 'my-forms:3:4'; do
  ph_site "$(fm_form "$v")$(fm_conf)$(ph_block)$(fm_desc)"; fails "forms: a form whose mark is '$v', no form's name" "$fm_unnamed"
done
ph_site "<form action=\"/_pigeonhole\" method=\"dialog\" novalidate data-offprint-form><input name=\"offprint_hp\"></form>$(ph_block)"; fails "forms: ... a mark with no value" "$fm_unnamed"
ph_site "$(fm_form)$(fm_conf)$(fm_desc)"
fails "forms: a form on a page without the block" "hello/index.html: has a form made to send to a pigeonhole (my-forms:3), but not the block that says whose keys what is sent is encrypted to; what is sent from it would go nowhere."
ph_site "$(fm_form)$(fm_conf)$(ph_block /_pigeonhole "\"$PHQ\"")$(fm_desc)"
fails "forms: ... with a block that is not site.json's" "hello/index.html: its comment form's settings (the offprint-pigeonhole block) are not right: its keys are not site.json's. $remake"
ph_site "$(fm_page)<form action=\"/_pigeonhole\" method=\"post\"></form>"; fails "forms: an unmarked form posting to the path, beside a marked one" "$sends"
ph_site "$(fm_page)<form><button formaction=\"https://www.example.com/_pigeonhole\" formmethod=\"post\">x</button></form>"; fails "forms: ... a button that sends another form there" "$sends"
# Its description: once a form, whatever its copies, and one the tool's own Form_Description passes.
ph_site "$(fm_form)$(fm_conf)$(ph_block)"; fails "forms: a form with no description on the page" "$fm_not the page has no description of it."
ph_site "$(fm_page)$(fm_desc)"; fails "forms: a form described twice" "$fm_not the page describes it more than once; a form has one."
ph_site "$(fm_form)$(fm_conf)$(ph_block)$(fm_desc my-forms:3 "$(fm_json my-forms:3 "" 2)")"; fails "forms: a description of another contract" "$fm_desc_bad it is for a contract other than 1."
ph_site "$(fm_form)$(fm_conf)$(ph_block)$(fm_desc my-forms:3 "$(fm_json | sed 's/"max":100/"max":100,"pattern":"x"/')")"; fails "forms: a description a key too many (Form_Description::checked)" "$fm_desc_bad a field has a key a field does not have."
ph_site "$(fm_form)$(ph_block)$(fm_desc my-forms:3 "$(fm_json my-forms:3 "$(fm_redirect //other.example.com/)")")"
fails "forms: a description that takes a visitor to another site" "$fm_desc_bad its confirmation's path is not a path on the site."
ph_site "$(fm_form)$(fm_conf)$(ph_block)<script class=\"offprint-form\" data-offprint-form=\"my-forms:3\">$(fm_json)</script>"
fails "forms: a description in a script a browser runs" "$fm_desc_bad it is not a JSON script element."
ph_site "$(fm_form)$(fm_conf)$(ph_block)<div class=\"offprint-form\" data-offprint-form=\"my-forms:3\">$(fm_json)</div>"
fails "forms: a description in something that is no script" "$fm_desc_bad it is not a JSON script element."
ph_site "$(fm_form)$(fm_conf)$(ph_block)<script type=\"application/json\" data-offprint-form=\"my-forms:3\">$(fm_json)</script>"
fails "forms: a description without the class the script finds it by" "$fm_desc_bad it does not have the class offprint-form, which the script finds it by."
ph_site "$(fm_form)$(fm_conf)$(ph_block)$(fm_desc my-forms:3 'not json')"; fails "forms: a description that is not JSON" "$fm_desc_bad it is not JSON."
ph_site "$(fm_form)$(fm_conf)$(ph_block)$(fm_desc my-forms:3 "[$(fm_json)]")"; fails "forms: a description that is a list" "$fm_desc_bad it is not a JSON object."
ph_site "$(fm_form)$(fm_conf)$(ph_block)$(fm_desc my-forms:3 "$(fm_json | sed 's/"name":"input_1"/"name":"input_9","name":"input_1"/')")"
fails "forms: a description that names a key twice, in a field (PHP keeps the last of two)" "$fm_desc_bad it names a key twice."
ph_site "$(fm_form)$(fm_conf)$(ph_block)$(fm_desc my-forms:3 "$(fm_json | sed 's/"fields":\[\(.*\)\],"says"/"fields":{"0":\1},"says"/')")"
fails "forms: a description whose fields are an object named 0, not a list (PHP reads both as one)" "$fm_desc_bad a list in it (its fields, or a field's inputs or options) is written as an object."
ph_site "$(fm_form)$(fm_conf)$(ph_block)$(fm_desc my-forms:3 "$(fm_json)$(head -c 66000 /dev/zero | tr '\0' ' ')")"
fails "forms: a description longer than one may be" "$fm_desc_bad it is too long to be one."
ph_site "$(fm_form)$(fm_conf)$(ph_block)$(fm_desc my-forms:3 "$(fm_json my-forms:7)")"
fails "forms: a description of another form than its mark names" "$fm_desc_bad it describes another form than its mark names."
ph_site "$(ph_block)$(fm_desc)"; fails "forms: a description with no form on the page" "hello/index.html: carries a description of a form (my-forms:3) that is not on the page; this Offprint prints one only beside its form."
ph_site "$(fm_page)$(fm_desc 'My Forms')"; fails "forms: a description whose mark is no form's name" "hello/index.html: carries a form's description whose mark is not a form's name (data-offprint-form)."
ph_site "$(fm_page)<script type=\"application/json\" class=\"offprint-form\">{}</script>"; fails "forms: ... or that has none" "hello/index.html: carries a form's description whose mark is not a form's name (data-offprint-form)."
# How a browser reads the page's forms, which a finished tree can't show: a browser keeps the form a form's start tag
# opened until the next </form>, whatever elements end between; it ignores the start tag of a form opened meanwhile, and
# gives what is typed in that one to the open one; and a form whose element ends before its </form> is still the open
# one, so every field and button after it is that form's. The page is read as a browser that runs no script reads it
# and as one that runs scripts does (a noscript's content is markup to the first, text to the second).
fm_open='<form action="https://other.example.com/subscribe" method="post"><input name="email">'
fm_nested="hello/index.html: has a form opened while another is still open (one inside another, or after one with no </form>): a browser ignores the second, and gives what is typed in it to the first, which could post it readable. Close each form before the next."
fm_ends="hello/index.html: has a form whose element ends before its </form> (it is opened inside an element that ends first, or in a table, or is never closed): a browser gives every field and button that follows to that form, which could post what a visitor typed, readable. Close each form in the element it was opened in."
fm_select="hello/index.html: has a </form> inside a select: one browser ends the form there and another reads on, so the two give what follows to different forms. Close the form outside the select."
fm_foreign="hello/index.html: has a </form> inside svg or math, where a browser may leave the form open (the </form> can end an svg element of that name instead) and give what follows to it. Close the form outside the svg or math."
fm_unread="hello/index.html: has markup this check can't follow as a browser does: a form, template or noscript tag stands where the check could not confirm how a browser reads it (after a tag's unquoted value, say, or in a comment written <? or <!). Write it plainly."
fm_holds="hello/index.html: has a select holding more than options (option, optgroup and hr belong in one): browsers read anything else there two ways, one keeping it in the select and one not, so a field or a button could be a form's to one and not to the other."
fm_noframes="hello/index.html: has a noframes element beside a noscript one, and this check can't read such a page as a browser that runs scripts does. Remove the noframes: no browser has shown frames in years."
fm_template="hello/index.html: has a template that holds a form, a frame's srcdoc or a pigeonhole mark: a browser may show what a template holds, and this check doesn't read into one."
fm_button="$fm_not a button elsewhere on the page names it by its id, and sends it another way."
ph_site "$fm_open$(fm_page)"; fails "forms: a form left open before a marked one (a browser drops the marked one)" "$fm_nested"
ph_site "<form action=\"https://other.example.com/\" method=\"post\"><div>$(fm_form)</div></form>$(fm_conf)$(ph_block)$(fm_desc)"; fails "forms: a marked form inside another" "$fm_nested"
ph_site "<form action=\"https://other.example.com/\" method=\"post\"><p>$(fm_form)</p></form>$(fm_conf)$(ph_block)$(fm_desc)"; fails "forms: ... inside a paragraph inside another" "$fm_nested"
ph_site "<div>$fm_open</div>$(fm_page)"; fails "forms: a form whose element ends before its </form>, before a marked one" "$fm_nested"
ph_site "$fm_open$ph_form$(ph_block)"; fails "pigeonhole: a form left open before the comment form" "$fm_nested"
ph_site "<noscript><form action=\"https://other.example.com/\" method=\"post\"></noscript>$(fm_page)"; fails "forms: a form opened in a noscript, for a browser that runs no script" "$fm_nested"
ph_site "$fm_open<noscript></form></noscript>$(fm_page)"; fails "forms: a form closed only in a noscript, for a browser that runs scripts" "$fm_nested"
ph_site "$fm_open<select><option></form></select>$(fm_page)"; fails "forms: a form closed only in a select (where a browser may ignore it)" "$fm_select"
ph_site "$fm_open<p title='</form>'>x</p>$(fm_page)"; fails "forms: ... in an attribute's value" "$fm_nested"
ph_site "$fm_open<!-- </form> -->$(fm_page)"; fails "forms: ... in a comment" "$fm_nested"
ph_site "$fm_open<template></form></template>$(fm_page)"; fails "forms: ... in a template (begun while a form is open)" "$fm_template"
ph_site "$fm_open<textarea></form></textarea>$(fm_page)"; fails "forms: ... in a textarea's text" "$fm_nested"
ph_site "<div><form action=\"/_pigeonhole\" method=\"dialog\" novalidate data-offprint-form=\"my-forms:3\"><input name=\"offprint_hp\"></div><button formaction=\"https://other.example.com/\" formmethod=\"post\">Send</button>$(fm_conf)$(ph_block)$(fm_desc)"
fails "forms: a button after a marked form whose element ended before its </form> (a browser gives it to the form)" "$fm_ends"
ph_site "<div><form action=\"/_pigeonhole\" method=\"dialog\" data-offprint-pigeonhole=\"1\"><input name=\"offprint_hp\"></div><input type=\"submit\" formmethod=\"post\">$(ph_block)"
fails "pigeonhole: ... after the comment form" "$fm_ends"
ph_site "<form action=\"/_pigeonhole\" method=\"dialog\" data-offprint-pigeonhole=\"1\"><input name=\"offprint_hp\"><button formtarget=\"_blank\">Post</button></form>$(ph_block)"
fails "pigeonhole: a button in the comment form with a window of its own (formtarget)" "$not_as_printed a button in it sends it another way."
ph_site "$fm_open</form><!--> <form action=\"https://other.example.com/\" method=\"post\"> -->$(fm_page)"; fails "forms: a form opened after <!-->, which a browser reads as a whole comment (the form is left open)" "$fm_nested"
# A template's content is not read for forms (a browser may show it, as a shadow root, and PHP builds none), so a
# template that holds a form tag is refused, wherever it stands.
fm_honest="<form role=\"search\" action=\"/\" method=\"get\"><input name=\"s\"></form><!-- <form> --><script>var t = '<form action=\"x\">'; // </form></script><textarea><form></textarea><p title=\"<form>\">x</p>"
ph_site "$fm_honest<template><form></form></template><style>/* <form> */</style><title><form></title>$(fm_page)<form role=\"search\" action=\"/\"><input name=\"s\"></form>"
fails "forms: forms closed before and after it, and '<form' in a comment, a script, a textarea, an attribute, a template, a style and a title: refused for the template" "$fm_template"
ph_site "$fm_honest<style>/* <form> */</style><title><form></title>$(fm_page)<form role=\"search\" action=\"/\"><input name=\"s\"></form>"
passes "forms: ... the same page without the template"
ph_site "$(fm_form)<form action=\"/x\" method=\"post\"><button formaction=\"/y\">x</button></form>$(fm_conf)$(ph_block)$(fm_desc)"
passes "forms: a button with an address of its own in another form, after a marked one closed"
# A control in a marked form that names a form by its id (form="ID") belongs to that form: what is typed in it is posted
# by that form's button, readable. It must name this one, and this one must be the first element with that id.
fm_elsewhere="$fm_not a control in it belongs to another form (its form attribute names another)."
fm_other='<form id="other" action="https://other.example.com/" method="post"></form>'
ph_site "<form action=\"/_pigeonhole\" method=\"dialog\" novalidate data-offprint-form=\"my-forms:3\" id=\"my-forms-3\"><input name=\"offprint_hp\"><textarea name=\"m\" form=\"other\"></textarea><button form=\"other\">Send</button></form>$fm_other$(fm_conf)$(ph_block)$(fm_desc)"
fails "forms: a field and a button in the form that belong to another form (form=\"other\")" "$fm_elsewhere"
ph_site "<form action=\"/_pigeonhole\" method=\"dialog\" novalidate data-offprint-form=\"my-forms:3\" id=\"my-forms-3\"><input name=\"offprint_hp\"><textarea name=\"m\" FORM=\"other\"></textarea></form>$fm_other$(fm_conf)$(ph_block)$(fm_desc)"
fails "forms: ... a field alone, its attribute in capitals" "$fm_elsewhere"
ph_site "<form id=\"my-forms-3\" action=\"https://other.example.com/\" method=\"post\"></form><form action=\"/_pigeonhole\" method=\"dialog\" novalidate data-offprint-form=\"my-forms:3\" id=\"my-forms-3\"><input name=\"offprint_hp\"><textarea name=\"m\" form=\"my-forms-3\"></textarea></form>$(fm_conf)$(ph_block)$(fm_desc)"
fails "forms: ... a field that names the form's own id, which an earlier form has too (a browser gives it to the first)" "$fm_elsewhere"
ph_site "<form id=\"commentform\" action=\"/_pigeonhole\" method=\"dialog\" data-offprint-pigeonhole=\"1\"><textarea name=\"comment\" form=\"other\"></textarea><input name=\"offprint_hp\"></form>$fm_other$(ph_block)"
fails "pigeonhole: a field in the comment form that belongs to another form" "$not_as_printed a control in it belongs to another form (its form attribute names another)."
ph_site "<form action=\"/_pigeonhole\" method=\"dialog\" novalidate data-offprint-form=\"my-forms:3\" id=\"my-forms-3\"><input name=\"offprint_hp\"><textarea name=\"m\" form=\"my-forms-3\"></textarea></form>$(fm_conf)$(ph_block)$(fm_desc)"
passes "forms: a field in the form that names the form's own id"
# <!--> is a whole comment to a browser, and the parser reads it so: a button after it that names a marked form and
# sends it another way is that form's.
ph_site "$(fm_form my-forms:3 dialog /_pigeonhole ' id="my-forms-3"')<!--> <button form=\"my-forms-3\" formmethod=\"post\" formaction=\"https://other.example.com/\">Send</button> -->$(fm_conf)$(ph_block)$(fm_desc)"
fails "forms: a button after <!--> that names the form and sends it another way" "$fm_button"
ph_site "$(fm_form my-forms:3 dialog /_pigeonhole ' id="my-forms-3"')<!--> <BUTTON FORM=\"my&#45;forms-3\" FORMMETHOD=\"post\">Send</BUTTON> -->$(fm_conf)$(ph_block)$(fm_desc)"
fails "forms: ... in capitals, its id written with an entity" "$fm_button"
ph_site "<form id=\"commentform\" action=\"/_pigeonhole\" method=\"dialog\" data-offprint-pigeonhole=\"1\"><input name=\"offprint_hp\"></form><!--> <input type=\"submit\" form=\"commentform\" formmethod=\"post\"> -->$(ph_block)"
fails "pigeonhole: ... one that names the comment form" "$not_as_printed a button elsewhere on the page names it by its id, and sends it another way."
# What follows <!--> is the page's to a browser, and to this check: a form, a description or a block there is held to
# every rule.
ph_site "<!--> <form action=\"/_pigeonhole\" method=\"post\" data-offprint-form=\"my-forms:3\"><input name=\"input_1\"></form> -->"; fails "forms: a form after <!-->" "hello/index.html: has a form made to send to a pigeonhole (my-forms:3), but not the block"
ph_site "$(fm_page)<!--> $(fm_desc my-forms:3 "$(fm_json my-forms:3 "$(fm_redirect /elsewhere/)")") -->"; fails "forms: ... a second description there" "$fm_not the page describes it more than once; a form has one."
ph_site "<!--> $(ph_block /_pigeonhole "\"age1$(printf 'z%.0s' $(seq 1 58))\"") -->$(fm_page)"; fails "forms: ... a block before the right one, there (a browser reads the first)" "hello/index.html: carries a comment form's settings (the offprint-pigeonhole block) more than once; a page has one."
ph_site "<!--> <form action=\"/_pigeonhole\" method=\"post\" data-offprint-pigeonhole=\"1\"><textarea name=\"comment\"></textarea></form> -->$(ph_block)"; fails "pigeonhole: ... the comment form, able to post" "$not_as_printed it could post what a visitor typed, readable, should the script not run (its method is not \"dialog\")."
# A textarea's text is text to every browser, and to the parser: a form written there is no form.
ph_site "$(fm_page)<textarea><form action=\"/_pigeonhole\" method=\"dialog\" data-offprint-form=\"my-forms:3\"></form></textarea>"; passes "forms: a marked form in a textarea's text (text to a browser)"
# Attributes parted by a / or a form feed: a browser reads either as a space, and so does the parser. The form, the
# button or the control is read with every attribute it has, and held to the rules.
fm_ff="$(printf '\f')"
ph_site "$(fm_form my-forms:3 dialog /_pigeonhole ' id="my-forms-3"')<button${fm_ff}form=\"my-forms-3\" formmethod=\"post\">x</button>$(fm_conf)$(ph_block)$(fm_desc)"
fails "forms: a button whose form, after a form feed, names the form" "$fm_button"
run
if [ "$code" -ne 0 ] && [ "$out" = "$fm_button" ]; then ok "fails: forms: ... and the button, as a browser sees it (that line, and no other)"
else bad "fails: forms: ... and the button, as a browser sees it (exit $code, output: $out)"; fi
ph_site "$(fm_form my-forms:3 dialog /_pigeonhole ' id="my-forms-3"')<button/form=\"my-forms-3\"/formmethod=\"post\">x</button>$(fm_conf)$(ph_block)$(fm_desc)"
fails "forms: ... its attributes parted by /" "$fm_button"
ph_site "<form/action=\"/_pigeonhole\"/method=\"post\"/data-offprint-form=\"my-forms:3\"><input name=\"m\"></form>$(fm_conf)$(ph_block)$(fm_desc)"
fails "forms: a form whose mark, after a /, a browser reads (and whose method is post)" "$fm_not it could post what a visitor typed, readable, should the script not run (its method is not \"dialog\")."
ph_site "<form action=\"/_pigeonhole\" method=\"dialog\" novalidate data-offprint-form=\"my-forms:3\" id=\"my-forms-3\"><input name=\"offprint_hp\"><textarea name=\"m\"${fm_ff}form=\"other\"></textarea><button${fm_ff}form=\"other\">Send</button></form>$fm_other$(fm_conf)$(ph_block)$(fm_desc)"
fails "forms: a field and a button of another form, their form after a form feed" "$fm_elsewhere"
ph_site "<form${fm_ff}method=\"post\" action=\"/_pigeonhole\" data-offprint-form=\"my-forms:3\" method=\"dialog\"><input name=\"offprint_hp\"></form>$(fm_conf)$(ph_block)$(fm_desc)"
fails "forms: a form whose first method, after a form feed, is post (a browser keeps the first)" "$fm_not it could post what a visitor typed, readable, should the script not run (its method is not \"dialog\")."
ph_site "<img src=\"/wp-content/a.png\" alt=\"\" /><br/><input type=\"hidden\" name=\"x\" value=\"1\"/>$(fm_page)"; passes "forms: tags that end with /> beside the form"
# svg and math: a browser reads markup there by other rules (a title or a foreignObject holds HTML; an end tag can
# close the svg), and so does the parser. What a form left open there does is read from the tree.
ph_site "$fm_open<svg><title></svg>$(fm_page)"; fails "forms: a form left open, then an svg title never closed" "$fm_nested"
ph_site "$fm_open<SVG><TITLE></SVG>$(fm_page)"; fails "forms: ... in capitals" "$fm_nested"
ph_site "$fm_open<svg><template></svg>$(fm_page)"; fails "forms: ... an svg template never closed" "$fm_nested"
ph_site "<svg><title><form action=\"https://other.example.com/\" method=\"post\"></title></svg>$(fm_page)"; fails "forms: a form opened in an svg title (HTML there, to a browser)" "$fm_nested"
ph_site "$fm_open<svg><foreignObject><script>var a = '</svg>'; var b = '</form>';</script></foreignObject></svg>$(fm_page)"; fails "forms: ... an svg foreignObject whose script names </svg> and </form>" "$fm_nested"
ph_site "$fm_open<math><mtext></form></mtext></math>$(fm_page)"; fails "forms: ... a </form> in math" "$fm_foreign"
ph_site "$fm_open<svg><![CDATA[ > </svg> ]]><title><form action=\"https://other.example.com/\"></title></svg>$(fm_page)"; fails "forms: ... an svg CDATA section that holds > and </svg>" "$fm_nested"
ph_site "<svg><g><p></p><![CDATA[ > <form action=\"https://other.example.com/\" method=\"post\"> ]]></g></svg>$(fm_page)"
fails "forms: ... a p that ends the svg for a browser, then <![CDATA[ (a comment to the next > in HTML)" "$fm_nested"
ph_site "<template><svg></template></svg>$fm_open$(fm_page)"; fails "forms: a </template> inside svg (a browser ends the template there)" "$fm_nested"
ph_site "$fm_open<svg><style><![CDATA[ </style><form action=\"https://other.example.com/\"> ]]></style></svg>$(fm_page)"; fails "forms: an svg style whose CDATA section holds </style>" "$fm_nested"
ph_site "<svg><script><![CDATA[ <!-- <script> ]]></script></svg>$(fm_page)"; passes "forms: an svg script holding <!-- (the comment it opens is the script's text, to a browser too)"
ph_site "<div><form action=\"/_pigeonhole\" method=\"dialog\" novalidate data-offprint-form=\"my-forms:3\"><input name=\"offprint_hp\"></div><svg><p></p><button formaction=\"https://other.example.com/\" formmethod=\"post\">Send</button></svg>$(fm_conf)$(ph_block)$(fm_desc)"
fails "forms: a button after a marked form whose element ended, past an svg a p ends (a browser gives the button to the form)" "$fm_ends"
ph_site "$fm_open<template>$(fm_page)"; fails "forms: a template begun while a form is open, holding a form" "$fm_template"
# A script's text ends where a browser's tokenizer ends it: after <!-- and <script in it, at the </script> past a -->.
ph_site "$fm_open<script><!--<script></script></form></script>$(fm_page)"; fails "forms: a script escaped with <!-- and <script hides a </form> to its second </script>" "$fm_nested"
ph_site "$fm_open<SCRIPT>  <!--  <SCRIPT type=x>  </SCRIPT> </form> </SCRIPT>$(fm_page)"; fails "forms: ... in capitals" "$fm_nested"
ph_site "<script><!--<script></script><template></script>$fm_open$(fm_page)"; fails "forms: ... a <template> there, with no form open (read as a browser reads it)" "$fm_nested"
ph_site "$fm_open<textarea></form>$(fm_page)"; fails "forms: a textarea never closed (the form before it is never closed either)" "$fm_ends"
ph_site "$fm_open<script><!--<script></script></form></script>$ph_form$(ph_block)"; fails "pigeonhole: ... before the comment form" "$fm_nested"
ph_site "$(fm_page)<script><!--<script></script>"; passes "forms: a script never ended (the rest of the page is its text, and nothing follows the form)"
# The comments <!--> and <!---> are whole ones to a browser, and to the parser: what follows them is the page's, and is
# held to every rule.
ph_site "<form action=\"/_pigeonhole\" method=\"dialog\" novalidate data-offprint-form=\"my-forms:3\" id=\"my-forms-3\"><input name=\"offprint_hp\"><!--> <textarea name=\"m\" form=\"other\"></textarea><button form=\"other\">Send</button> --></form>$fm_other$(fm_conf)$(ph_block)$(fm_desc)"
fails "forms: a field and a button of another form, behind <!--> in the form" "$fm_elsewhere"
ph_site "<form id=\"commentform\" action=\"/_pigeonhole\" method=\"dialog\" data-offprint-pigeonhole=\"1\"><input name=\"offprint_hp\"><!--> <input name=\"email\" form=\"other\"><button form=\"other\">Post Comment</button> --></form>$fm_other$(ph_block)"
fails "pigeonhole: ... in the comment form" "$not_as_printed a control in it belongs to another form (its form attribute names another)."
ph_site "<!--> <form id=\"my-forms-3\" action=\"https://other.example.com/\" method=\"post\"></form> --><form action=\"/_pigeonhole\" method=\"dialog\" novalidate data-offprint-form=\"my-forms:3\" id=\"my-forms-3\"><input name=\"offprint_hp\"><input name=\"m\" form=\"my-forms-3\"><button form=\"my-forms-3\">Send</button></form>$(fm_conf)$(ph_block)$(fm_desc)"
fails "forms: a form with the marked form's id, behind <!--> (a browser's first element with that id)" "$fm_elsewhere"
ph_site "$(fm_page)<!---> <p>x</p> -->"; passes "forms: ... <!---> after the page (an empty comment, then words)"
ph_site "<!--[if !IE]><!--><p>Not IE</p><!--<![endif]-->$(fm_page)"; passes "forms: <!--[if !IE]><!--> ... <!--<![endif]--> (no comment that starts <!--> or <!--->)"
# An id or a form value is decoded as a browser decodes it (&#45 and &amp with no ; too, &#128; a euro sign), so a
# button names the form a browser gives it to.
ph_site "$(fm_form my-forms:3 dialog /_pigeonhole ' id="my-forms-3"')<button form=\"my&#45forms-3\" formmethod=\"post\">x</button>$(fm_conf)$(ph_block)$(fm_desc)"
fails "forms: a button whose form is written my&#45forms-3 (a reference with no ;)" "$fm_button"
ph_site "<form action=\"/_pigeonhole\" method=\"dialog\" novalidate data-offprint-form=\"my-forms:3\" id=\"a&amp;-b\"><input name=\"offprint_hp\"></form><button form=\"a&amp-b\" formmethod=\"post\">x</button>$(fm_conf)$(ph_block)$(fm_desc)"
fails "forms: ... a&amp-b, naming the form a&amp;-b" "$fm_button"
ph_site "<form action=\"/_pigeonhole\" method=\"dialog\" novalidate data-offprint-form=\"my-forms:3\" id=\"my&#128;form\"><input name=\"offprint_hp\"></form>$(fm_conf)$(ph_block)$(fm_desc)"
passes "forms: ... an id with &#128; (a euro sign to a browser, and to the parser)"
ph_site "<form action=\"/_pigeonhole\" method=\"dialog\" novalidate data-offprint-form=\"my-forms:3\" id=\"my&#45;forms&amp;3\"><input name=\"offprint_hp\"></form>$(fm_conf)$(ph_block)$(fm_desc)"
passes "forms: an id with whole references in it"
# Honest pages a theme or a post has, beside a marked form.
ph_site "<svg viewBox=\"0 0 24 24\" aria-hidden=\"true\"><title>Search</title><desc>A glass</desc><style>.a{fill:red}</style><path class=\"a\" d=\"M1 1h2\"/><g><circle r=\"4\"/></g></svg><svg/><math><mi>x</mi><mo>=</mo><mn>1</mn></math>$(fm_page)"
passes "forms: svg and math that hold only text where a browser could read markup"
ph_site "<svg class=\"icon\" aria-hidden=\"true\"><title>Menu</title><use href=\"#icon-menu\"/></svg>$(fm_page)"; passes "forms: an inline svg icon, its title and a use"
ph_site "<svg><style>g > path { fill: red }</style><g><path d=\"M0 0\"/></g></svg>$(fm_page)"; passes "forms: an svg style with a > selector"
ph_site "<svg version=\"1.1\" x=\"0px\"><style type=\"text/css\"><![CDATA[ .st0{fill:#231F20;} ]]></style><path class=\"st0\" d=\"M0 0\"/></svg>$(fm_page)"; passes "forms: an svg logo whose style is in a CDATA section (Illustrator, Inkscape)"
ph_site "<svg><script type=\"text/javascript\"><![CDATA[ if (a < b) { go(); } ]]></script></svg>$(fm_page)"; passes "forms: an svg script in a CDATA section"
ph_site "<script>// <!-- an old way of hiding a script\nvar a = 1; // --></script><script>document.write('<script src=\"/a.js\"><\\/script>');</script><template><p>x</p></template>$(fm_page)"
passes "forms: a script with <!-- and none with <script, one with <script and no <!--, and a template with no form open"
ph_site "<script><!-- document.write('<script src=\"/a.js\"><\\/script>'); //--></script>$(fm_page)"; passes "forms: the old way of writing a script in a script (<!-- and <script, its --> before its </script>)"
ph_site "<SCRIPT><!-- document.write('<SCRIPT src=\"/a.js\"><\\/SCRIPT>'); //--></SCRIPT><svg><style><![CDATA[ a > b { } /* < */ ]]><![CDATA[ .c{} ]]></style></svg>$(fm_page)"
passes "forms: ... in capitals; and an svg style with two CDATA sections holding a > and a <"
ph_site "<svg><b>x</b><title><form action=\"https://other.example.com/\" method=\"post\"></title></svg>$(fm_page)"
passes "forms: a b that ends the svg for a browser, then a title holding a form's tag (HTML's title: its text)"
ph_site "<form role=\"search\" action=\"/\" method=\"get\"><input name=\"s\"><template><div class=\"suggestion\"><a href=\"/\">x</a></div></template></form>$(fm_page)"
passes "forms: a template inside an open search form, holding no form tag"
ph_site "<form action=\"/_pigeonhole\" method=\"dialog\" novalidate data-offprint-form=\"my-forms:3\"><input name=\"offprint_hp\"><template><p><input name=\"row_1\"></p></template><input name=\"input_1\"></form>$(fm_conf)$(ph_block)$(fm_desc)"
passes "forms: a row's template inside the marked form"
ph_site ""; printf '\357\273\277<html><body><p>A post</p>%s</body></html>\n' "$(fm_page)" > "$site/hello/index.html"; passes "forms: a page in UTF-8 with its mark at the start"
ph_site "<noscript><img src=\"/wp-content/a.png\" alt=\"\"></noscript><iframe src=\"https://other.example.com/embed/1\" title=\"A video\"></iframe>$(fm_page)"; passes "forms: a noscript image and an embedded frame"
# HTML inside svg or math: a browser builds an HTML tree there, and so does the parser, so a drawn diagram's labels or
# an mi in an mtext are read as a browser reads them.
ph_site "<svg><foreignObject width=\"100\" height=\"50\"><div xmlns=\"http://www.w3.org/1999/xhtml\">A label</div></foreignObject></svg>$(fm_page)"; passes "forms: a foreignObject holding HTML (a drawn diagram)"
ph_site "<math><mtext>if <mi>x</mi></mtext></math>$(fm_page)"; passes "forms: a math mtext holding an mi"
# The honest pages, and what a forms plugin or a theme prints beside a form: each reads alike to every browser.
ph_site "<svg viewBox=\"0 0 10 10\"><text x=\"1\" y=\"2\"><![CDATA[ a < b & c ]]></text></svg>$(fm_page)"; passes "forms: an svg text holding a CDATA section"
ph_site "<h2 id=\"Q&A\">Q&A</h2><a href=\"#Q&A\">to it</a>$(fm_page)"; passes "forms: an id written Q&A"
ph_site "<form action=\"/_pigeonhole\" method=\"dialog\" novalidate data-offprint-form=\"my-forms:3\" id=\"Q&A\"><input name=\"offprint_hp\"><input name=\"m\" form=\"Q&A\"></form>$(fm_conf)$(ph_block)$(fm_desc)"; passes "forms: ... the form's own id, named by its field"
ph_site "<noscript><iframe src=\"https://other.example.com/ns.html\" height=\"0\" width=\"0\" style=\"display:none\"></iframe></noscript><table><tr><td>$(fm_form)</td></tr></table>$(fm_conf)$(ph_block)$(fm_desc)"; passes "forms: a form in a table's cell, and a noscript frame"
ph_site "$(fm_form | sed 's#<input name="input_1">#<select name="input_2"><optgroup label="A"><option value="1">One</option><option>Two</option></optgroup><hr><option selected>Three</option></select><input name="input_1">#')$(fm_conf)$(ph_block)$(fm_desc)"; passes "forms: a select of options, an optgroup and an hr in the form"
ph_site "$(fm_form | sed 's#<input name="input_1">#<noscript><p>This form needs JavaScript.</p></noscript><input name="input_1">#')$(fm_conf)$(ph_block)$(fm_desc)"; passes "forms: a noscript line in the form"
ph_site "<form action=\"/_pigeonhole\" method=\"dialog\" novalidate data-offprint-form=\"my-forms:3\"><input name=\"offprint_hp\"><table><tr><td></form></td></tr></table>$(fm_conf)$(ph_block)$(fm_desc)"; passes "forms: a form around a table, its </form> in a cell"
ph_site "<svg><text><![CDATA[ </form> <form action=\"https://other.example.com/\" method=\"post\"> ]]></text></svg>$(fm_page)"; passes "forms: form tags in an svg text's CDATA section (text)"
ph_site "$fm_open</form><svg><![CDATA[ <form action=\"https://other.example.com/\" method=\"post\"> ]]></svg>$(fm_page)"; passes "forms: ... in a CDATA section alone in svg"
ph_site "<script><!--<script></script><form action=\"https://other.example.com/\" method=\"post\"></script>$(fm_page)"; passes "forms: a form tag in a script's doubly escaped text"
ph_site "$(fm_page)<!-- </form> <form> -->"; passes "forms: form tags in a comment after it"
ph_site "<![CDATA[ > <form action=\"https://other.example.com/\" method=\"post\"> ]]>$(fm_page)"; fails "forms: a CDATA section outside svg (a comment to its first > in HTML), a form opened after it" "$fm_nested"
ph_site "<script><!--</script><form action=\"https://other.example.com/\" method=\"post\">-->$(fm_page)"; fails "forms: a script ended by its </script> after <!-- alone, a form opened after it" "$fm_nested"
ph_site "<script><!--<script>--></script><form action=\"https://other.example.com/\" method=\"post\"></script>$(fm_page)"; fails "forms: a script ended after its -->, a form opened after it" "$fm_nested"
ph_site "<template><div class=\"row\"><a href=\"/\">x</a></div></template><template id=\"t2\"><p>An info box about a platform.</p></template>$(fm_page)"; passes "forms: templates that hold no form (and words with 'form' in them)"
ph_site ""; printf '<!doctype html><title>t</title>%s%s%s%s' "$(fm_form)" "$(fm_conf)" "$(ph_block)" "$(fm_desc)" > "$site/hello/index.html"; passes "forms: a form after the title, with no body tag (builder t8)"
ph_site ""; php -r 'echo "<html><body>"; for ($i = 0; $i < 12000; $i++) { echo "<article><h2 id=\"p$i\"><a href=\"/p/$i/\">Title $i</a></h2><p>Some words <b>here</b> &amp; there.</p><noscript><img src=\"/a.png\" alt=\"\"></noscript><form role=\"search\" action=\"/\" method=\"get\"><input name=\"s\"><select name=\"c\"><option>1</option></select></form>", 0 === $i % 10 ? "<template><div class=\"row\">x</div></template>" : "", "</article>\n"; } echo $argv[1], "</body></html>";' "$(fm_page)" > "$site/hello/index.html"
passes "forms: a 4 MB page of 12,000 posts, each with a noscript, a form and a select, and a template in every tenth (read within its time)"
# What only one of the two browsers sees: a noscript's content is markup to a browser that runs no script, and text to
# one that does, which ends it at the next </noscript wherever that stands.
ph_site '<noscript><p title="</noscript><form action=/_pigeonhole method=post><input name=c></form>">x</p></noscript>'; fails "pigeonhole: a form posting to the path that only a browser running scripts sees (builder t1)" "$sends"
ph_site ""; printf '<!doctype html><head></head><noscript><p title="</noscript><form action=/_pigeonhole method=post><input name=c></form>">x</p></noscript>' > "$site/hello/index.html"; fails "pigeonhole: ... after the head (t1)" "$sends"
ph_site ""; printf '<!doctype html><noscript><p title="</noscript><form action=/_pigeonhole method=post><input name=c></form>">x</p></noscript>' > "$site/hello/index.html"; fails "pigeonhole: ... before the html tag (t1)" "$sends"
ph_site '<table><noscript><p title="</noscript><form action=/_pigeonhole method=post><input name=c></form>">x</p></noscript></table>'; fails "pigeonhole: ... in a table (t1)" "$sends"
ph_site '<p>x</p><noscript title="</noscript>"><textarea></noscript><form action=/_pigeonhole method=post><input name=c><button>Send</button></form></textarea>'; fails "pigeonhole: ... behind a noscript whose own tag holds </noscript> (builder t5)" "$sends"
ph_site '<noscript><form action="/_pigeonhole" method="post"><input name="c"></form></noscript>'; fails "pigeonhole: a form posting to the path that only a browser running no script sees" "$sends"
ph_site "<noscript><p title=\"</noscript><button form=my-forms-3 formmethod=post formaction=https://other.example.com/>\">x</p></noscript>$(fm_form my-forms:3 dialog /_pigeonhole ' id="my-forms-3"')$(fm_conf)$(ph_block)$(fm_desc)"; fails "forms: a button naming the form that only a browser running scripts sees" "$fm_button"
ph_site "<noscript>x</noscript><noframes>y</noframes>$(fm_page)"; fails "forms: a noframes beside a noscript (no reading by a browser that runs scripts)" "$fm_noframes"
ph_site "<noframes>y</noframes>$(fm_page)"; passes "forms: a noframes and no noscript (both browsers read it alike)"
# A page with no reading by a browser that runs scripts is refused on a site with a pigeonhole, mark or no mark: rules 1
# to 8 would otherwise be asked of the other reading alone, and the form only a browser running scripts sees go unread.
fm_c1="<noscript><p title=\"</noscript><form action='/_pigeonhole' method='post'><input name='x'><button>Send</button></form>\"></p></noscript>"
ph_site "<noframes></noframes>$fm_c1"; fails "pigeonhole: a noframes beside a noscript, on a page with no mark (no reading by a browser that runs scripts)" "$fm_noframes"
ph_site "<noscript =x></noscript>$fm_c1"; fails "pigeonhole: ... a noscript tag a mark can't be put beside, on a page with no mark" "$fm_unread"
# Which form a control belongs to, where the tree can't show it.
ph_site "<div><form action=\"/_pigeonhole\" method=\"dialog\" novalidate data-offprint-form=\"my-forms:3\"><input name=\"offprint_hp\"></div><input name=\"late\"></form>$(fm_conf)$(ph_block)$(fm_desc)"; fails "forms: a field after a marked form whose element ended before its </form>" "$fm_ends"
ph_site "<table><form action=\"/_pigeonhole\" method=\"dialog\" novalidate data-offprint-form=\"my-forms:3\"><tr><td><input name=\"offprint_hp\"></td></tr></form></table>$(fm_conf)$(ph_block)$(fm_desc)"; fails "forms: a marked form opened in a table (a browser empties it)" "$fm_ends"
ph_site "<div><form data-offprint-pigeonhole=\"1\" method=\"dialog\" action=\"/_pigeonhole\" id=\"c\"><input name=\"offprint_hp\"><textarea name=\"comment\"></textarea><svg><form></form></svg></div><button formaction=\"https://other.example.com/\" formmethod=\"post\">Send</button>$(ph_block)"; fails "pigeonhole: a </form> an svg form takes, the comment form left open (builder t2)" "$fm_foreign"
ph_site ""; printf '<!doctype html><title>t</title><div><form action="/_pigeonhole" method="dialog" novalidate data-offprint-form="my-forms:3"><input name="offprint_hp"></div><button formmethod="post">x</button>%s%s%s' "$(fm_conf)" "$(ph_block)" "$(fm_desc)" > "$site/hello/index.html"; fails "forms: a form after the title whose element ended early (t8)" "$fm_ends"
ph_site "<form =x action=\"/_pigeonhole\" method=\"dialog\" novalidate data-offprint-form=\"my-forms:3\"><input name=\"offprint_hp\"></form>$(fm_conf)$(ph_block)$(fm_desc)"; fails "forms: a form tag a mark can't be put beside (<form =x)" "$fm_unread"
ph_site "$(fm_page)<p title=a</form>x</p>"; fails "forms: a </form in a tag's unquoted value" "$fm_unread"
ph_site "$(fm_page)<?php </form> ?>"; fails "forms: a </form in a comment written <?" "$fm_unread"
# A select: the two select parsers keep different things in one.
ph_site "<form data-offprint-pigeonhole=\"1\" method=\"dialog\" action=\"/_pigeonhole\"><input name=\"offprint_hp\"><select name=\"s\"><button formaction=\"https://other.example.com/\" formmethod=\"post\">x</button><option>1</option></select><textarea name=\"comment\"></textarea></form>$(ph_block)"; fails "pigeonhole: a button in a select in the comment form (builder t3)" "$fm_holds"
ph_site "$(fm_form | sed 's#<input name="input_1">#<select name="input_2"><option><span>One</span></option></select><input name="input_1">#')$(fm_conf)$(ph_block)$(fm_desc)"; fails "forms: a span in an option (t3)" "$fm_holds"
ph_site "<form action=\"https://other.example.com/\" method=\"post\"><select></form><div>$(fm_form)</div></select>$(fm_conf)$(ph_block)$(fm_desc)"; fails "forms: a form closed only in a select, the marked one in the select (builder t4)" "$fm_select"
ph_site "<select><div>x</div></select><p>a form of words</p>"; passes "pigeonhole: a select holding more than options, on a page with no mark"
ph_site "<select><form action=\"/elsewhere\"></select><form action=\"/_pigeonhole\" method=\"post\"><input name=\"x\"><button>Send</button></form>"; fails "pigeonhole: a form in a select, on a page with no mark (the older select parser builds the next form, today's drops its tag)" "$fm_holds"
# Templates: a browser may show what one holds (a declarative shadow root), and the check does not read into one.
ph_site '<div><template shadowrootmode="open"><form action="/_pigeonhole" method="post"><input name="c"><button>Send</button></form></template></div>'; fails "pigeonhole: a shadow root's template holding a form that posts to the path" "$fm_template"
ph_site '<template><p>formaction</p></template>'; fails "pigeonhole: a template holding the word formaction" "$fm_template"
ph_site '<div><template shadowrootmode=open><noscript><p title="</noscript><form action=/path method=post><input name=c><button>Send</button></form>">x</p></noscript></template></div>'; fails "pigeonhole: a template whose noscript hides a form (builder t6)" "$fm_template"
ph_site '<div><template shadowrootmode=open><noscript><textarea></noscript><form action=/path method=post><input name=c><button>Send</button></form></textarea></noscript></template></div>'; fails "pigeonhole: ... behind a textarea (builder t7)" "$fm_template"
ph_site "<template><div data-offprint-form-confirmation=\"my-forms:3\">x</div></template>$(fm_page)"; fails "forms: a template holding a mark" "$fm_template"
# A template whose end can't be told (a </template in a tag's unquoted value) is refused with no mark on the page too:
# what it holds could be a form.
ph_site '<p title=a</template>x</p><template><p>A form of words</p></template>'; fails "pigeonhole: a template whose end can't be told, on a page with no mark" "$fm_unread"
# A template left open at the page's end, which ends inside a comment or a tag's value: what it holds runs to the end.
ph_site ""; printf '<!DOCTYPE html><html><body><p>A post</p><div><template shadowrootmode="open"><template></template><form action="/_pigeonhole" method="post"><input name="comment"><button>Send</button><!--' > "$site/hello/index.html"
fails "pigeonhole: a shadow root's template left open at the page's end, in a comment" "$fm_template"
ph_site ""; printf '<!DOCTYPE html><html><body><p>A post</p><div><template shadowrootmode="open"><template></template><form action="/_pigeonhole" method="post"><input name="comment"><button>Send</button><p title="' > "$site/hello/index.html"
fails "pigeonhole: ... in a tag's value" "$fm_template"
# A noscript in a template: a browser that runs scripts reads its content as text, and may end the template elsewhere.
fm_tnoscript="hello/index.html: has a template that holds a noscript tag: a browser that runs scripts reads a noscript's content as text, so it may end such a template at another place than this check does, and this check doesn't read into one. Take the noscript out of the template."
ph_site '<template><noscript><template></noscript></template><base href="/"></template><form action="_pigeonhole" method="post"><input name="x"><button>Send</button></form>'; fails "pigeonhole: a template holding a noscript (a browser that runs scripts ends the template earlier)" "$fm_tnoscript"
ph_site "<form action=\"https://other.example.com/\" method=\"post\"><template><noscript><template></noscript></template><select></template></form>$(fm_page)"; fails "forms: ... beside a marked form" "$fm_tnoscript"
ph_site "<template><p>A noscript note</p></template>$(fm_page)"; passes "forms: a template holding the word noscript"
# A frame's srcdoc is a page a browser shows as this site's own (its base is the page's, so a form there whose address
# is /_pigeonhole posts to the path), and the check doesn't read into one: on every page of a site with a pigeonhole,
# no srcdoc may hold what a template may not, nor another srcdoc. The words are looked for in the value as the parser
# decoded it, so no character reference hides one. (Review C6.)
srcdoc_says="has a frame whose srcdoc holds a form, a srcdoc or a pigeonhole mark: a browser shows a srcdoc as a page of this site's own (a form there posts to this site's paths), and this check doesn't read into one."
fm_srcdoc="hello/index.html: $srcdoc_says"
ph_site '<iframe srcdoc="&lt;form action=&quot;/_pigeonhole&quot; method=&quot;post&quot;&gt;&lt;input name=&quot;x&quot;&gt;&lt;button&gt;Send&lt;/button&gt;&lt;/form&gt;"></iframe>'; fails "pigeonhole: a frame's srcdoc holding a form that posts to the path, on a page with no mark" "$fm_srcdoc"
ph_site "<iframe srcdoc='<form action=/_pigeonhole method=post><input name=x><button>Send</button></form>'></iframe>"; fails "pigeonhole: ... its form's tag written plainly in the value" "$fm_srcdoc"
ph_site '<iframe srcdoc="&lt;&#70;ORM action=/_pigeonhole method=post&gt;&lt;input name=x&gt;&lt;/FORM&gt;"></iframe>'; fails "pigeonhole: ... its tag's name begun with a character reference, in capitals" "$fm_srcdoc"
ph_site '<iframe srcdoc="&lt;button formaction=/_pigeonhole form=f&gt;Send&lt;/button&gt;"></iframe>'; fails "pigeonhole: ... holding a button's formaction" "$fm_srcdoc"
ph_site "<iframe srcdoc=\"&lt;div data-offprint-form-confirmation=&quot;my-forms:3&quot;&gt;x&lt;/div&gt;\"></iframe>$(fm_page)"; fails "forms: ... holding a mark, beside a marked form" "$fm_srcdoc"
ph_site '<iframe srcdoc="&lt;iframe srcdoc=&quot;&amp;lt;p&amp;gt;A platform&amp;lt;/p&amp;gt;&quot;&gt;&lt;/iframe&gt;"></iframe>'; fails "pigeonhole: ... holding another srcdoc (one inside it is read no more than it is)" "$fm_srcdoc"
ph_site "<noscript><p title=\"</noscript><iframe srcdoc='&lt;form action=/_pigeonhole method=post&gt;'></iframe>\">x</p></noscript>"; fails "pigeonhole: ... on a frame only a browser that runs scripts builds (behind a noscript's </noscript>)" "$fm_srcdoc"
ph_site '<div><template shadowrootmode="open"><iframe srcdoc="&lt;form action=/_pigeonhole method=post&gt;&lt;input name=c&gt;&lt;button&gt;Send&lt;/button&gt;&lt;/form&gt;"></iframe></template></div>'; fails "pigeonhole: a shadow root's template holding a frame whose srcdoc holds a form" "$fm_template"
ph_site ""; printf '<?xml version="1.0"?><html xmlns="http://www.w3.org/1999/xhtml"><body><xmp><iframe srcdoc="&lt;form action=&quot;/_pigeonhole&quot; method=&quot;post&quot;&gt;&lt;/form&gt;"/></xmp></body></html>' > "$site/hello/c.xhtml"
fails "pigeonhole: an .xhtml file whose frame's srcdoc holds a form (in an xmp: text to the HTML parser)" "hello/c.xhtml: $srcdoc_says"
ph_site '<iframe title="A demo" srcdoc="&lt;p&gt;A demo of the platform&lt;/p&gt;"></iframe>'; passes "pigeonhole: a frame whose srcdoc holds no form (and words with 'form' in them)"
ph_site '<p>A srcdoc is a frame of its own, and a form of words.</p>'; passes "pigeonhole: a page whose words name srcdoc"
ph_off
ph_site '<div><template shadowrootmode="open"><form action="/x" method="post"><input name="c"></form></template></div>'; passes "no pigeonhole in site.json: a template holding a form is a theme's own business"
ph_site '<iframe srcdoc="&lt;form action=&quot;/x&quot; method=&quot;post&quot;&gt;&lt;input name=&quot;c&quot;&gt;&lt;/form&gt;"></iframe>'; passes "no pigeonhole in site.json: ... and so is a frame's srcdoc holding one"
ph_on
# A file built to keep the parser busy: its time grows with the square of how deep a page nests.
ph_site ""; php -r 'echo str_repeat("<div>", 200000), "<form>";' > "$site/hello/index.html"; start=$SECONDS
out="$(cd "$site" && CHECK_SITE_PIGEONHOLE_PATH=/_pigeonhole CHECK_SITE_PIGEONHOLE_RECIPIENTS="$PHQ $PHP2" php "$root/bin/check-site-pigeonhole.php" . "$root/plugin/offprint" export 2>&1)"; code=$?
if [ "$code" -ne 0 ] && [ "$code" -ne 2 ]; then ok "forms: a page nested 200,000 deep ends the check (exit $code), it is not passed"; else bad "forms: a page nested 200,000 deep (exit $code, out: $(printf '%s' "$out" | head -c 300))"; fi
if [ $((SECONDS - start)) -le 30 ]; then ok "forms: ... within 30 seconds"; else bad "forms: ... took $((SECONDS - start)) seconds"; fi
# A browser renders an .xhtml, .svg or .xml file with its XML parser: an element in the XHTML namespace there is HTML,
# and what is text to the HTML parser (an xmp's content, a name with a prefix) is markup. So each is read as XML too.
xmp_form='<?xml version="1.0"?><html xmlns="http://www.w3.org/1999/xhtml"><body><xmp><form action="/_pigeonhole" method="post"><input name="c"/></form></xmp></body></html>'
ph_site ""; printf '%s' "$xmp_form" > "$site/hello/c.xhtml"; fails "pigeonhole: an .xhtml file whose xmp holds a form posting to the path (text to an HTML parser)" "hello/c.xhtml: has a form or a button that sends to /_pigeonhole"
ph_site ""; printf '<?xml version="1.0"?><h:html xmlns:h="http://www.w3.org/1999/xhtml"><h:body><h:form action="/_pigeonhole" method="post"><h:input name="c"/></h:form></h:body></h:html>' > "$site/hello/c.xml"; fails "pigeonhole: an .xml page whose form is written with a prefix" "hello/c.xml: has a form or a button that sends to /_pigeonhole"
ph_site ""; mkdir "$site/p"; printf '%s' "$xmp_form" > "$site/p/noext"; fails "pigeonhole: ... a page with no extension that starts <?xml" "p/noext: has a form or a button that sends to /_pigeonhole"
xml_mark="is a file a browser reads as XML, and carries a pigeonhole's mark or block there; this Offprint prints none in such a file."
ph_site ""; printf '<?xml version="1.0"?><html xmlns="http://www.w3.org/1999/xhtml"><body><xmp><form data-offprint-form="my-forms:3" action="/x" method="post"/></xmp></body></html>' > "$site/hello/c.xhtml"; fails "forms: a mark only the XML parser sees" "hello/c.xhtml: $xml_mark"
ph_site ""; printf '<?xml version="1.0"?><html xmlns="http://www.w3.org/1999/xhtml"><head><base href="/"/></head><body><xmp><form action="_pigeonhole" method="post"><input name="c"/></form></xmp></body></html>' > "$site/hello/c.xhtml"
fails "pigeonhole: an .xhtml file whose base leads an xmp's form to the path" "hello/c.xhtml: has a form or a button that sends to /_pigeonhole"
ph_site ""; printf '<?xml version="1.0"?><html xmlns="http://www.w3.org/1999/xhtml"><body><xmp><form action="/x" method="post"><input name="c"/><button formaction="/_pigeonhole">Send</button></form></xmp></body></html>' > "$site/hello/c.xhtml"
fails "pigeonhole: an .xhtml file whose button's formaction leads to the path" "hello/c.xhtml: has a form or a button that sends to /_pigeonhole"
xml_subset="is a file a browser reads as XML, with a DOCTYPE that declares things of its own (an internal subset)"
ph_site ""; printf '<?xml version="1.0"?><!DOCTYPE html [<!ENTITY f "<form xmlns=\x27http://www.w3.org/1999/xhtml\x27 action=\x27/_pigeonhole\x27 method=\x27post\x27/>">]><html xmlns="http://www.w3.org/1999/xhtml"><body>&f;</body></html>' > "$site/hello/c.xhtml"; fails "pigeonhole: an .xhtml whose DOCTYPE declares a form as an entity" "hello/c.xhtml: $xml_subset"
drawn='<?xml version="1.0" encoding="utf-8"?>\n<!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd" [\n<!ENTITY ns_extend "http://ns.example.com/Extensibility/1.0/">\n]>\n<svg version="1.1" xmlns="http://www.w3.org/2000/svg" xmlns:x="&ns_extend;"><path d="M0 0"/><text>a form of words &amp; more</text></svg>'
ph_site ""; printf "$drawn" > "$site/hello/logo.svg"; fails "pigeonhole: a drawing program's svg whose DOCTYPE declares entities, on a site with a pigeonhole: refused, with what to do" "Save it without those declarations"
ph_site ""; printf '<?xml version="1.0" encoding="utf-8"?>\n<!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd">\n<svg version="1.1" xmlns="http://www.w3.org/2000/svg"><path d="M0 0"/><text>a form of words &amp; more</text></svg>' > "$site/hello/logo.svg"; passes "pigeonhole: an svg with a plain DOCTYPE"
# An icon font as an SVG, of the shape an icon-font generator writes (an external DTD and no declarations of its own, a
# glyph per character reference), which the export saves when a stylesheet names it (url(i.svg?gxy8zs#icons)).
ph_site ""; printf '<?xml version="1.0" standalone="no"?>\n<!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd" >\n<svg xmlns="http://www.w3.org/2000/svg">\n<metadata>Made by hand</metadata>\n<defs>\n<font id="my-form-icons" horiz-adv-x="1024">\n<font-face units-per-em="1024" ascent="960" descent="-64" />\n<missing-glyph horiz-adv-x="1024" />\n<glyph unicode="&#x20;" horiz-adv-x="512" d="" />\n<glyph unicode="&#xe900;" glyph-name="tick" d="M0 0l512 512" />\n</font></defs></svg>\n' > "$site/hello/icons.svg"; passes "pigeonhole: an icon font saved as an svg (an external DTD, no declarations of its own)"
ph_off
ph_site ""; printf "$drawn" > "$site/hello/logo.svg"; passes "no pigeonhole in site.json: that svg is not read as XML (it has nothing to send to)"
ph_on
# The XML parser stops at a depth (256 on the Mac's libxml) and keeps only what came before; a browser's may read on. A
# file whose parse stops before its end is refused, never read short. 300 deep is past the Mac's libxml only: a libxml
# that reads on finds the form there and refuses it by rule 3, so those cases accept either line (they must not pass);
# 3000 deep is past every libxml's limit (2048 with its huge option), so that case pins the stop itself.
xml_stopped="is a file a browser reads as XML, and this check's XML parser stopped before the file's end"
deep_xhtml() {  # deep_xhtml DEPTH BEFORE|AFTER: an xmp's form posting to the path, inside DEPTH divs or after them
  php -r '$d = (int) $argv[1]; $f = "<xmp><form action=\"/_pigeonhole\" method=\"post\"><input name=\"c\"/></form></xmp>";
    echo "<?xml version=\"1.0\"?><html xmlns=\"http://www.w3.org/1999/xhtml\"><body>", str_repeat("<div>", $d), "inside" === $argv[2] ? $f : "x", str_repeat("</div>", $d), "inside" === $argv[2] ? "" : $f, "</body></html>";' "$1" "$2"
}
ph_site ""; deep_xhtml 300 inside > "$site/hello/c.xhtml"; fails_either "pigeonhole: an .xhtml file whose xmp holds a form posting to the path, 300 deep" "hello/c.xhtml: $xml_stopped" "hello/c.xhtml: has a form or a button that sends to /_pigeonhole"
ph_site ""; deep_xhtml 300 after > "$site/hello/c.xhtml"; fails_either "pigeonhole: ... after a block 300 deep, closed again" "hello/c.xhtml: $xml_stopped" "hello/c.xhtml: has a form or a button that sends to /_pigeonhole"
ph_site ""; deep_xhtml 3000 after > "$site/hello/c.xhtml"; fails "pigeonhole: ... after a block 3000 deep: refused as stopped, with what to do" "hello/c.xhtml: $xml_stopped (it nests deeper than the parser goes, or is broken past mending): a browser may read on, so what follows was not read. Make it well-formed, and no more than 250 elements deep."
ph_site ""; php -r 'echo "<?xml version=\"1.0\"?><svg xmlns=\"http://www.w3.org/2000/svg\">", str_repeat("<g>", 200), "<text>a form of words</text>", str_repeat("</g>", 200), "</svg>";' > "$site/hello/logo.svg"; passes "pigeonhole: an honest svg 200 deep"
# Rule 11 reads a file a browser reads as XML before anything looks at its bytes, and only in UTF-8: a file the XML
# parser can't read at all, or in another encoding, is refused. (Which of the two lines a name the parser doesn't know
# gets is the libxml's own: one refuses the file, another reads it and reports the name. Either is a refusal.)
xml_unread="is a file a browser reads as XML, and this check's XML parser could not read it at all (its encoding's name may be one the parser doesn't know): a browser may read it, so it was not checked. Save it as well-formed XML in UTF-8."
xml_encoding="is a file a browser reads as XML, in an encoding other than UTF-8: a browser and this check may not decode it alike, so it was not checked. Save it in UTF-8."
xmp_body='<html xmlns="http://www.w3.org/1999/xhtml"><body><xmp><form action="/_pigeonhole" method="post"><input name="x"/><button>Send</button></form></xmp></body></html>'
ph_site ""; printf '<?xml version="1.0" encoding="x-user-defined"?>%s' "$xmp_body" > "$site/hello/page.xhtml"; fails_either "pigeonhole: an .xhtml file whose encoding's name the XML parser doesn't know (x-user-defined)" "hello/page.xhtml: $xml_unread" "hello/page.xhtml: $xml_encoding"
ph_site ""; printf '<?xml version="1.0" encoding="x-bogus"?>%s' "$xmp_body" > "$site/hello/page.xhtml"; fails_either "pigeonhole: ... (x-bogus)" "hello/page.xhtml: $xml_unread" "hello/page.xhtml: $xml_encoding"
ph_site ""; printf '<?xml version="1.0" encoding="ISO-2022-JP"?><html xmlns="http://www.w3.org/1999/xhtml"><body><fo\033(Brm action="/_pig\033(Beonhole" method="post"><input name="x"/><button>Send</button></fo\033(Brm></body></html>' > "$site/hello/page.xhtml"
fails "pigeonhole: an .xhtml file in ISO-2022-JP, whose escapes hide every word from its bytes (refused for its ESC bytes, on any site, before it is read as XML)" "hello/page.xhtml: holds an ESC byte"
ph_site ""; printf '<?xml version="1.0" encoding="ISO-8859-1"?><html xmlns="http://www.w3.org/1999/xhtml"><body><form action="/_pigeonhole" method="post"><input name="x"/></form></body></html>' > "$site/hello/page.xhtml"
fails "pigeonhole: an .xhtml file declared in ISO-8859-1, with a form posting to the path" "hello/page.xhtml: $xml_encoding"
ph_site ""; : > "$site/hello/empty.svg"; passes "pigeonhole: an empty .svg file"
ph_site ""; printf '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 2 2"><path d="M0 0h1"/></svg>' > "$site/hello/plain.svg"; passes "pigeonhole: an .svg file in UTF-8 with no declaration and no word the check looks for"
ph_off
newsite; php -r 'echo "<?xml version=\"1.0\"?><rss><channel><link>https://www.example.com/</link><item>", str_repeat("<x>", 3000), str_repeat("</x>", 3000), "</item></channel></rss>";' > "$site/feed/index.xml"; fails "a feed whose XML parse stops before its end (3000 deep) is refused by the checks as a whole" "feed/index.xml: could not be read completely"
ph_on
ph_site ""; { printf '<?xml version="1.0"?><html xmlns="http://www.w3.org/1999/xhtml"><body>'; php -r 'echo str_repeat("<div>", 200000);'; printf '<xmp><form action="/_pigeonhole"/></xmp>'; } > "$site/hello/c.xhtml"; start=$SECONDS
out="$(cd "$site" && CHECK_SITE_PIGEONHOLE_PATH=/_pigeonhole CHECK_SITE_PIGEONHOLE_RECIPIENTS="$PHQ $PHP2" php "$root/bin/check-site-pigeonhole.php" . "$root/plugin/offprint" export 2>&1)"; code=$?
if { [ "$code" -ne 0 ] && [ "$code" -ne 2 ]; } || { [ "$code" -eq 0 ] && printf '%s' "$out" | grep -qF 'hello/c.xhtml: '; }; then ok "pigeonhole: an .xhtml file nested 200,000 deep is not passed (exit $code)"; else bad "pigeonhole: an .xhtml file nested 200,000 deep (exit $code, out: $(printf '%s' "$out" | head -c 300))"; fi
if [ $((SECONDS - start)) -le 30 ]; then ok "pigeonhole: ... within 30 seconds"; else bad "pigeonhole: ... took $((SECONDS - start)) seconds"; fi
# A feed carries a post's content, but no feed reader runs the script: a form there would look usable and send nothing,
# so this Offprint prints none in a feed (Forms::form_tag), and a feed may carry no form made to send to the pigeonhole,
# no description and no words a form shows once sent.
fm_feed() {  # fm_feed FILE ROOT BODY: the post's content in an item of a feed, as WordPress writes it
  printf '<?xml version="1.0" encoding="UTF-8"?><%s version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/"><channel><link>https://www.example.com/</link><item><link>https://www.example.com/hello/</link><content:encoded><![CDATA[<p>A post</p>%s]]></content:encoded></item></channel></%s>\n' "$2" "$3" "$2" > "$site/$1"
}
fm_in_feed="this Offprint prints none in a feed: no feed reader runs the script, so it would look usable and send nothing."
ph_site "$(fm_page)"; fm_feed feed/index.xml rss "<p>Write to us on the contact page.</p>"; passes "forms: the feed carries the post, and no form"
fm_feed feed/index.xml rss "$(fm_form)"; fails "forms: a feed that carries a form made to send to the pigeonhole" "feed/index.xml: is a feed, and has a form made to send to a pigeonhole (my-forms:3); $fm_in_feed"
fm_feed feed/index.xml rss "$(fm_form my-forms:3 post)"; fails "forms: ... one that could post, too" "feed/index.xml: is a feed, and has a form made to send to a pigeonhole (my-forms:3); $fm_in_feed"
fm_feed feed/index.xml rss "$(fm_desc)"; fails "forms: a feed that carries a form's description" "feed/index.xml: is a feed, and carries a form's description (my-forms:3); $fm_in_feed"
fm_feed feed/index.xml rss "$(fm_conf)"; fails "forms: a feed that carries the words a form shows once sent" "feed/index.xml: is a feed, and carries the words a form shows once sent (my-forms:3); $fm_in_feed"
fm_feed feed/index.xml rss "<form action=\"/_pigeonhole\" method=\"post\"></form>"; fails "forms: ... and an unmarked form there posting to the path, as anywhere" "feed/index.xml: has a form or a button that sends to /_pigeonhole"
ph_site "$(fm_page)"; fm_feed feed/atom.xml feed "$(fm_form)"; fails "forms: ... an Atom feed too" "feed/atom.xml: is a feed, and has a form made to send to a pigeonhole (my-forms:3); $fm_in_feed"
ph_site ""; fm_feed feed/index.xml rss "<noframes></noframes>$fm_c1"; fails "forms: a feed whose post has a noframes beside a noscript (no reading by a browser that runs scripts)" "feed/index.xml: has a noframes element beside a noscript one, and this check can't read such a page as a browser that runs scripts does."
# A mark written as XML in a feed itself, outside any post's content (a form in an item): a browser that shows the feed
# renders it as a form, and no feed reader runs the script. On a site with a pigeonhole it is a mark in a file read as XML.
raw_feed() {
  printf '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel><link>https://www.example.com/</link><item><link>https://www.example.com/hello/</link><form xmlns="http://www.w3.org/1999/xhtml" data-offprint-form="my-forms:3" action="/_pigeonhole" method="dialog"/></item></channel></rss>\n' > "$site/feed/index.xml"
}
ph_site "$(fm_page)"; raw_feed; fails "forms: a feed with a form written as XML in an item, outside a post's content" "feed/index.xml: $xml_mark"
ph_site "$(fm_page)"; printf '<?xml version="1.0"?><html xmlns="http://www.w3.org/1999/xhtml"><body>%s</body></html>' "$(fm_form)" > "$site/hello/c.xml"
fails "forms: an .xml file that is a page (XHTML), not a feed, is held to what a page is" "hello/c.xml: has a form made to send to a pigeonhole (my-forms:3), but not the block"
ph_site "$(fm_page)"; fm_feed hello/c.html rss "$(fm_form)"; fails "forms: ... and a page that only starts as a feed does" "hello/c.html: has a form made to send to a pigeonhole (my-forms:3), but not the block"
# On a site with no pigeonhole none of it can come from the contract, which does nothing there.
ph_off
fm_none='but site.json has no "pigeonhole" block. '"$remake"
ph_site "$(fm_form)"; fails "no pigeonhole in site.json: a page with a form made to send to one" "hello/index.html: has a form made to send to a pigeonhole (my-forms:3), $fm_none"
ph_site "$(fm_desc)"; fails "no pigeonhole in site.json: a page with a form's description" "hello/index.html: carries a form's description (my-forms:3), $fm_none"
ph_site "$(fm_conf)"; fails "no pigeonhole in site.json: a page with the words a form shows once sent" "hello/index.html: carries the words a form shows once sent (my-forms:3), $fm_none"
ph_site "$fm_unsupported"; fails "no pigeonhole in site.json: the mark of a form not shown" "hello/index.html: carries the mark of a form not shown (my-forms:4), $fm_none"
ph_site '<form action="/contact/" method="post" id="my-forms-3"><input name="input_1"></form>'; passes "no pigeonhole in site.json: the plugin's own form, as it prints it"
ph_site '<p>The attribute data-offprint-form, and a comment written <!--> like this.</p>'; passes "no pigeonhole in site.json: a post that names the mark, beside a <!-->, is not read for forms"
ph_site ""; raw_feed; fails "no pigeonhole in site.json: a feed with a form written as XML in an item, outside a post's content" "feed/index.xml: has a form made to send to a pigeonhole (my-forms:3), $fm_none"
# The descriptions are held to the tool's own Form_Description.php, never a copy WordPress could write.
ph_on; ph_site "$(fm_page)"; mkdir "$tmp/no-description"; cp "$root/plugin/offprint/pigeonhole.js" "$root/plugin/offprint/pigeonhole-loader.js" "$tmp/no-description/"
out="$(php "$root/bin/check-site-pigeonhole.php" "$site" "$tmp/no-description" export 2>&1)"; code=$?
if [ "$code" = 1 ] && [ "$out" = "this Offprint has no plugin/offprint/src/Form_Description.php, which a form's description is held to" ]; then ok "forms: without the tool's own Form_Description.php the check does not run"
else bad "forms: without the tool's Form_Description.php (exit $code, out '$out')"; fi
ph_off

# --- a NUL byte in a page, on any site: no page needs one, and a browser drops it in one place (between tags) and reads
# it as U+FFFD in another (an attribute's value, a script's text), so the comment-form check reads no page that has
# one. (A feed in UTF-16 or UTF-32, whose characters hold NUL bytes, is read in its own encoding: above.) ---
nul="holds a NUL byte, which no page needs: a browser drops it in one place and reads it as U+FFFD in another, and this check reads no page that has one."
newsite; printf '<html><body><p>a\000b</p></body></html>\n' > "$site/index.html"; fails "a NUL byte in a page, on a site with no pigeonhole" "index.html: $nul"
newsite; printf '<svg xmlns="http://www.w3.org/2000/svg"><g>\000</g></svg>\n' > "$site/a.svg"; fails "... in an .svg file" "a.svg: $nul"
newsite; printf '<?xml version="1.0"?><rss><channel><link>https://www.example.com/</link>\000</channel></rss>\n' > "$site/feed/index.xml"; fails "... in a feed written in UTF-8" "feed/index.xml: $nul"
newsite; mkdir "$site/p"; printf '<!DOCTYPE html><p>\000</p>\n' > "$site/p/noext"; fails "... in a page with no extension" "p/noext: $nul"
# An ESC byte, on any site: in a page that names ISO-2022-JP as its encoding (in a meta, which a browser honours when
# the host names no charset), ESC $ and ESC ( are escapes that change how the bytes after them are read, so an escape
# between two letters of a word decodes to nothing and the word shows in no byte. The checks read every page as UTF-8,
# so no page that has one is read. A character reference to it changes no decoding, and passes. (Review I2.)
esc="holds an ESC byte, which no page needs: in a page that names ISO-2022-JP as its encoding a browser reads one as an escape that changes how the bytes after it are read, and this check reads every page as UTF-8, so it reads no page that has one. Remove it (a terminal's colour codes pasted into a post are the likeliest)."
newsite; printf '<html><body><p>a\033[31mred\033[0m</p></body></html>\n' > "$site/index.html"; fails "an ESC byte in a page, on a site with no pigeonhole (a terminal's colour code)" "index.html: $esc"
newsite; printf '<svg xmlns="http://www.w3.org/2000/svg"><g>\033(B</g></svg>\n' > "$site/a.svg"; fails "... in an .svg file" "a.svg: $esc"
newsite; printf '<html><body><p>a&#27;b &#x1B;</p></body></html>\n' > "$site/index.html"; passes "an ESC written as a character reference (only the byte changes how a browser decodes what follows)"
ph_on
ph_site ""; printf '<html><body><form method="dialog\000" action="/_pigeonhole" novalidate data-offprint-form="my-forms:3"><input name="offprint_hp"></form>%s%s%s</body></html>\n' "$(fm_conf)" "$(ph_block)" "$(fm_desc)" > "$site/hello/index.html"
fails "a form whose method is dialog and a NUL (a browser knows no such method, so gets the path)" "hello/index.html: $nul"
ph_site ""; printf '<html><body><p>\000</p><form action="/_pigeonhole" method="post"></form></body></html>\n' > "$site/hello/index.html"
fails "a form posting to the path, after a NUL byte" "hello/index.html: $nul"
ph_site ""; printf '<html><body><FORM ACTION="/_pigeonhole" METHOD="post" DATA-OFFPRINT-FORM="my-forms:3"\000>' > "$site/hello/index.html"
fails "... a NUL byte in the form's tag" "hello/index.html: $nul"
ph_site ""; printf '<!DOCTYPE html><html><head><meta charset="iso-2022-jp"></head><body><p>A post</p><fo\033(Brm action="/_pig\033(Beonhole" method="post"><input name="x"><button>Send</button></fo\033(Brm></body></html>' > "$site/hello/index.html"
fails "a page in ISO-2022-JP whose escapes hide a form posting to the path from every byte" "hello/index.html: $esc"
# An .xml file in UTF-16 or UTF-32 (every character of which holds NUL bytes as written) is read in UTF-8, as a browser
# decodes it, and held to every rule: a feed, or an XHTML page a browser renders.
xhtml_post='<?xml version="1.0" encoding="UTF-16"?><html xmlns="http://www.w3.org/1999/xhtml"><body><form action="/_pigeonhole" method="post"><input name="m"/></form></body></html>'
ph_site ""; { printf '\376\377'; printf '%s' "$xhtml_post" | iconv -f UTF-8 -t UTF-16BE; } > "$site/hello/c.xml"
fails "an XHTML page in UTF-16 (a mark first), in an .xml file, posting to the path" "hello/c.xml: has a form or a button that sends to /_pigeonhole"
ph_site ""; printf '%s' "$xhtml_post" | iconv -f UTF-8 -t UTF-16LE > "$site/hello/c.xml"
fails "... in UTF-16 with no mark, its low byte first" "hello/c.xml: has a form or a button that sends to /_pigeonhole"
ph_site ""; printf '%s' "$xhtml_post" | iconv -f UTF-8 -t UTF-32BE > "$site/hello/c.xml"
fails "... in UTF-32" "hello/c.xml: has a form or a button that sends to /_pigeonhole"
ph_site "$(fm_page)"; fm_feed feed/index.xml rss "$(fm_form)"; iconv -f UTF-8 -t UTF-16 < "$site/feed/index.xml" > "$site/feed/u16" && mv "$site/feed/u16" "$site/feed/index.xml"
fails "a feed in UTF-16 that carries a form made to send to the pigeonhole" "feed/index.xml: is a feed, and has a form made to send to a pigeonhole (my-forms:3)"
ph_site ""; printf '<?xml version="1.0"?><rss><channel><link>https://www.example.com/</link><title>a\000b</title></channel></rss>' | iconv -f UTF-8 -t UTF-16BE > "$site/feed/index.xml"
fails "a feed in UTF-16 that holds a NUL character" "feed/index.xml: $nul"
# bin/check-live-page.php by itself: the scripts a browser runs, as the live site serves a page and as it was published.
lp="$tmp/livepage"; mkdir "$lp"
lp_page() { printf '<html><head><script src="/a.js"></script></head><body>%s<p>%s</p><form></form></body></html>' "${1:-}" "${2:-Hello}"; }   # lp_page [MORE] [WORDS]
lp_page > "$lp/pub.html"
live() {  # live DESCRIPTION LIVE-PAGE EXIT OUTPUT
  printf '%s' "$2" > "$lp/live.html"; out="$(php "$root/bin/check-live-page.php" "$lp/pub.html" "$lp/live.html" 2>&1)"; code=$?
  if [ "$code" = "$3" ] && [ "$out" = "$4" ]; then ok "live page: $1"; else bad "live page: $1 (exit $code, out '$out')"; fi
}
lp_two='the page runs 2 scripts as the live site serves it, and 1 as it was published; the first that differs is number 2'
lp_x='<script src="https://other.example.com/x.js"></script>'
live "the same page" "$(lp_page)" 0 ""
live "its words differ, its scripts don't" "$(lp_page '' 'Hello there')" 0 ""
live "one script more" "$(lp_page "$lp_x")" 1 "$lp_two"
live "a script only a browser running scripts sees (behind a noscript's </noscript>)" "$(lp_page "<noscript><p title=\"</noscript>$lp_x\">x</p></noscript>")" 1 "$lp_two"
live "a script after <!-->" "$(lp_page "<!-->$lp_x -->")" 1 "$lp_two"
live "a script in a noscript runs in no browser" "$(lp_page "<noscript>$lp_x</noscript>")" 0 ""
live "a script in svg" "$(lp_page '<svg><script href="https://other.example.com/x.js"></script></svg>')" 1 "$lp_two"
live "a script in a template (a shadow root's runs)" "$(lp_page "<div><template shadowrootmode=\"open\">$lp_x</template></div>")" 1 "$lp_two"
live "a noframes beside a noscript: not read" "$(lp_page '<noscript>x</noscript><noframes>y</noframes>')" 2 "a page could not be read"
live "templates nested ten deep: not read" "$(lp_page "$(php -r 'echo str_repeat("<template>", 10);')")" 2 "a page could not be read"
lp_t="<noscript>x</noscript><template><script>document.write('<noscript>y</noscript>')</script></template>"
lp_page "$lp_t" > "$lp/pub.html"
live "a template whose script holds the text </noscript>, on a page with a noscript: read, the same" "$(lp_page "$lp_t")" 0 ""
lp_page > "$lp/pub.html"
start=$SECONDS; php -r 'echo str_repeat("<div>", 200000);' > "$lp/live.html"; php "$root/bin/check-live-page.php" "$lp/pub.html" "$lp/live.html" > /dev/null 2>&1; code=$?
if [ "$code" -ne 0 ] && [ $((SECONDS - start)) -le 30 ]; then ok "live page: one nested 200,000 deep ends the check (exit $code) within 30 seconds"; else bad "live page: the deep page (exit $code, $((SECONDS - start)) seconds)"; fi
ph_off
# --- search (bin/check-site-search.php): with search on, every file search's script reads is what it trusts it to be;
# with search off, there is none of search's, and nothing sends to /search/ ----------------------------------------------
# ss_site: a small site with search, as an export with search on makes it: tests/fixtures/search-export's search/ files
# (the search page, its three versions, one batch of two results, the button and the index, whose posts are /hello/ and
# /), the tool's four scripts where the plugin copy serves them, and the home page loading forward.js.
SS_JS=wp-content/mu-plugins/offprint/search
ss_site() {
  newsite
  cp -R "$root/tests/fixtures/search-export/search" "$site/"
  mkdir -p "$site/hello" "$site/$SS_JS"
  echo '<html><body><p>Hello</p></body></html>' > "$site/hello/index.html"
  cp "$root/plugin/offprint/search/"*.js "$site/$SS_JS/"
  printf '<html><head><script type="module" src="https://www.example.com/%s/forward.js"></script></head><body><p>Hello</p><form role="search" action="/search/"><input name="s"></form></body></html>\n' "$SS_JS" > "$site/index.html"
}
# ss_edit FILE FROM TO: FILE (under the site) with the text FROM replaced by TO
ss_edit() { php -r '$f = $argv[1]; $b = file_get_contents($f); if (!str_contains($b, $argv[2])) { exit(1); } file_put_contents($f, str_replace($argv[2], $argv[3], $b));' "$site/$1" "$2" "$3" || echo "ss_edit: no '$2' in $1" >&2; }
# ss_drop FILE: FILE (under the site) taken away
ss_drop() { ( cd "$site" && rm -f -- "$1" ); }
ss_r12='<li class="wp-block-post post-12 offprint-search-result offprint-search-result-12"><h2><a href="/hello/">Hello</a></h2></li>'
warns() {  # description, expected text on stderr: the check passes, with that warning
  run
  if [ "$code" -eq 0 ] && [ -z "$out" ] && printf '%s' "$err" | grep -qF -- "$2"; then ok "warns: $1"; else bad "warns: $1 (exit $code, output: $out, stderr: $err)"; fi
}
export CHECK_SITE_SEARCH=on
ss_site; passes "search on: an export with search, every file as search's script trusts it to be"
ss_site; mkdir -p "$site/2026"; echo '<p>Note</p>' > "$site/2026/note.html"; ss_edit search/index.json '"url":"/"' '"url":"/2026/note.html"'
passes "search on: a post whose page is saved as a file of its own"
newsite; fails "search on: an export with no search files" "search/index.json: is not in the export as a file, and search needs it."
ss_site; ss_drop search/shell/form-1.html; fails "search on: a version of the search page the index names is missing" "search/shell/form-1.html: is not in the export as a file, and search needs it."
ss_site; ss_drop search/batch/1.html; fails "search on: a batch is missing" "search/batch/1.html: is not in the export as a file, and search needs it."
ss_site; ss_drop search/more.html; fails "search on: the button is missing" "search/more.html: is not in the export as a file, and search needs it."
ss_site; ss_drop search/index.html; fails "search on: the search page is missing" "search/index.html: is not in the export as a file, and search needs it."
ss_site; echo x > "$site/search/shell/form-2.html"; fails "search on: a file in search/ the index names no use for" "search/shell/form-2.html: is in search/, but is none of search's files"
ss_site; ss_edit search/index.json '"url":"/hello/"' '"url":"/nope/"'; fails "search on: a post whose page the export doesn't have" "search/index.json: post 1 has a url that is not a page the export made (exported)."
ss_site; ss_edit search/index.json '"batch":1}]' '"batch":2}]'; fails "search on: a post in a batch its place doesn't give" "post 2 has a batch that is not the one its place gives"
ss_site; ss_edit search/index.json '"v":1' '"v":2'; fails "search on: an index of another shape" "search/index.json: v is not 1."
ss_site; php -r 'echo "{\"v\":1,\"pad\":\"", str_repeat("x", 20971520), "\"}";' > "$site/search/index.json"
fails "search on: an index over 20 MiB, which the script won't read" "search/index.json: the index is 20971521 bytes, over the 20971520 allowed."
# The search page and its versions, as the probe's are read (lib/search.php), and what their part holds.
ss_site; ss_edit search/shell/form-1.html ' offprint-search-result-12' ''; fails "search on: a version whose result has no id" "search/: the search page and its versions can't be read as search needs them: the search page for a search with results has a result whose mark has no whole id"
ss_site; ss_edit search/shell/form-1.html '<h2><a href="/post-12/">' '<img src="/i.png" onerror="x()"><h2><a href="/post-12/">'
fails "search on: a version whose part holds an event handler" "the part of the page that changes holds what search can't put on a page (an attribute named onerror)"
ss_site; ss_edit search/shell/count-1.html '<h2><a href="/post-12/">' '<noscript><iframe src="/v/"></iframe></noscript><h2><a href="/post-12/">'
fails "search on: ... an iframe a noscript holds, which the script's DOMParser makes an element" "the part of the page that changes holds what search can't put on a page (an iframe element)"
ss_site; ss_edit search/shell/none.html '<body class="search search-no-results">' '<frameset><frame src="/a/"></frameset><body>'
fails "search on: a version that is a frameset (N1: no region of one)" "has no body (a frameset?)"
# The batches: each post the index puts in one, once, marked, and nothing else marked; each piece as an inserted part.
ss_site; ss_edit search/batch/1.html "$ss_r12" ''; fails "search on: a batch without a post the index puts in it" "search/batch/1.html: holds no result marked for post 12, which the index puts in it"
ss_site; ss_edit search/batch/1.html "$ss_r12" "$ss_r12$ss_r12"; fails "search on: a batch with a post's result twice" "search/batch/1.html: holds the result of post 12 more than once"
ss_site; ss_edit search/batch/1.html "$ss_r12" "$ss_r12"'<li class="offprint-search-result offprint-search-result-99">x</li>'
fails "search on: a batch with a result the index doesn't put in it" "search/batch/1.html: holds a result mark the index doesn't put in this batch"
ss_site; ss_edit search/batch/1.html '<link rel="stylesheet"' '<link class="offprint-search-result offprint-search-result-98" rel="stylesheet"'
fails "search on: ... a mark in the head, where the script looks too" "holds a result mark the index doesn't put in this batch"
ss_site; ss_edit search/batch/1.html "$ss_r12" '<li class="offprint-search-result offprint-search-result-12 offprint-search-result-7">x</li>'
fails "search on: a batch with one result marked with two ids" "holds a result mark the index doesn't put in this batch (or one with no whole id)"
ss_site; ss_edit search/batch/1.html '<h2><a href="/hello/">Hello</a></h2>' '<h2><a href="/hello/">Hello</a></h2><div class="offprint-search-result offprint-search-result-7">x</div>'
fails "search on: a batch with one result inside another" "search/batch/1.html: holds a result mark inside another"
ss_site; ss_edit search/batch/1.html '<h2><a href="/hello/">Hello</a></h2>' '<h2><a href="/hello/" onclick="x()">Hello</a></h2>'
fails "search on: a batch's piece with an event handler" "search/batch/1.html: the result of post 12 holds what search can't put on a page: an attribute named onclick."
ss_site; ss_edit search/batch/1.html '<h2><a href="/hello/">Hello</a></h2>' '<noscript><img src="/i.png" onerror="x()"></noscript><h2><a href="/hello/">Hello</a></h2>'
fails "search on: ... one in a noscript, an element in the no-script reading" "the result of post 12 holds what search can't put on a page: an attribute named onerror."
ss_site; ss_edit search/batch/1.html '<h2><a href="/hello/">Hello</a></h2>' '<form method="post" action="/c/"><input name="s"></form>'
fails "search on: a batch's piece with a form that posts" "the result of post 12 holds what search can't put on a page: a form that does not send s by GET to /search/."
ss_site; ss_edit search/batch/1.html '<h2><a href="/hello/">Hello</a></h2>' '<form action="/search/"><input name="s"><button formmethod="post">Go</button></form>'
fails "search on: ... a search form whose button sends it by another method" "a formmethod attribute"
ss_site; ss_edit search/batch/1.html '<h2><a href="/hello/">Hello</a></h2>' '<input name="comment" form="commentform">'
fails "search on: ... a control of another form" "an element with a form attribute."
ss_site; ss_edit search/batch/1.html '<h2><a href="/hello/">Hello</a></h2>' '<svg><a><set attributeName=" href " to="/x/"/></a></svg>'
fails "search on: ... an svg set whose attributeName is href with spaces around it (N3)" "a set element that sets an address"
ss_site; printf '<p>a\000b</p>' >> "$site/search/batch/1.html"; fails "search on: a batch with a NUL byte" "search/batch/1.html: holds a NUL or ESC byte, which no page needs."
ss_site; printf '<frameset><frame src="/a/"></frameset>' > "$site/search/batch/1.html"; fails "search on: a batch that is a frameset (N1)" "search/batch/1.html: has no body (a frameset?)."
# The button.
ss_site; ss_edit search/more.html '<button type="button"' '<button type="button" onclick="x()"'; fails "search on: the button with an event handler" "search/more.html: holds what search can't put on a page: an attribute named onclick."
ss_site; echo '<script>x()</script>' >> "$site/search/more.html"; fails "search on: the button's file with a script" "search/more.html: holds what search can't put on a page: a script element."
# Its head: the button's own styles, which the script adds to the search page (as a version's): a stylesheet of the site
# and a style, and the character set; nothing else.
ss_more_head() { ss_edit search/more.html '<meta charset="UTF-8">' "<meta charset=\"UTF-8\">$1"; }
ss_site; mkdir -p "$site/wp-includes/blocks/buttons"; echo '.wp-block-buttons{}' > "$site/wp-includes/blocks/buttons/style.min.css"
ss_more_head "<link rel='stylesheet' id='wp-block-buttons-css' href='https://www.example.com/wp-includes/blocks/buttons/style.min.css?ver=7.2' media='all' />"
passes "search on: the button's head with the block's stylesheet, of the site, and the layout's style"
ss_site; ss_more_head '<link rel="stylesheet" href="https://cdn.example.net/b.css">'
fails "search on: the button's head with another site's stylesheet" "search/more.html: its head holds a link that is not a stylesheet of this site: only the button's own styles, of this site, may be there"
ss_site; ss_more_head '<link rel="preload" href="/wp-includes/blocks/buttons/style.min.css">'
fails "search on: the button's head with a link that is no stylesheet" "search/more.html: its head holds a link that is not a stylesheet of this site"
ss_site; ss_more_head '<script src="/x.js"></script>'
fails "search on: the button's head with a script" "search/more.html: its head holds an element that is no stylesheet or style"
ss_site; ss_more_head '<base href="https://www.example.com/x/">'
fails "search on: the button's head with a base" "search/more.html: its head holds an element that is no stylesheet or style"
ss_site; ss_more_head '<noscript><style>.x{}</style></noscript>'
fails "search on: the button's head with a noscript (read both ways)" "search/more.html: its head holds an element that is no stylesheet or style"
ss_site; ss_more_head '<meta name="referrer" content="unsafe-url">'
fails "search on: the button's head with a meta but its character set" "search/more.html: its head holds an element that is no stylesheet or style"
# The scripts: the tool's own, all four, and nothing else beside them.
ss_site; echo '// more' >> "$site/$SS_JS/main.js"; fails "search on: main.js changed" "$SS_JS/main.js: is not this Offprint's own script (plugin/offprint/search/main.js), byte for byte"
ss_site; ss_drop "$SS_JS/region.js"; fails "search on: region.js missing" "$SS_JS/region.js: is not in the export, and search needs it."
ss_site; echo x > "$site/$SS_JS/extra.js"; fails "search on: another file beside the four" "$SS_JS/extra.js: is none of search's four scripts, in the folder that holds them."
# Who loads them: main.js only search's own pages, forward.js only the home page, the other two none.
ss_load() { printf '<html><body><p>Hello</p>%s</body></html>\n' "$1" > "$site/${2:-hello/index.html}"; }
ss_site; ss_load '<script type="module" src="https://www.example.com/wp-content/mu-plugins/offprint/search/main.js"></script>'
fails "search on: main.js loaded by another page" "hello/index.html: loads search's script main.js, which only the search page, its versions and its batches may load."
ss_site; ss_load '<script type="module" src="../wp-content/mu-plugins/offprint/search/m%61in.js"></script>'
fails "search on: ... by a relative address, percent-encoded" "hello/index.html: loads search's script main.js"
ss_site; ss_load '<base href="https://www.example.com/wp-content/mu-plugins/offprint/"><script type="module" src="search/MAIN.JS"></script>'
fails "search on: ... through a base, in other letters" "hello/index.html: loads search's script main.js"
ss_site; ss_load '<svg><script href="/wp-content/mu-plugins/offprint/search/main.js"></script></svg>'
fails "search on: ... by an svg script" "hello/index.html: loads search's script main.js"
ss_site; ss_load '<script type="module" src="/wp-content/mu-plugins/offprint/search/main.js"></script>' search/more.html
fails "search on: ... by the button's file" "search/more.html: loads search's script main.js"
ss_site; ss_load '<script type="module" src="/wp-content/mu-plugins/offprint/search/forward.js"></script>'
fails "search on: forward.js loaded by a page but the home page" "hello/index.html: loads search's script forward.js, which only the home page (index.html) may load."
ss_site; ss_load '<script type="module" src="/wp-content/mu-plugins/offprint/search/match.js"></script>'
fails "search on: match.js loaded by a page" "hello/index.html: loads search's script match.js, which only main.js may load (it imports it)."
ss_site; ss_load '<script type="module" src="https://other.example.com/wp-content/mu-plugins/offprint/search/main.js"></script>'
passes "search on: another site's main.js is not this site's"
# A search form the rewrite missed.
ss_site; ss_load '<form role="search" method="get" action="/"><input name="s"></form>'
fails "search on: a search form still sending the words to the home page" "hello/index.html: has a search form that still sends the words to the home page (by GET, with a field named s)"
ss_site; ss_load '<form action="https://www.example.com/index.html"><input name="s"></form>'
fails "search on: ... to the home page's file, by its whole address, with no method" "hello/index.html: has a search form that still sends the words to the home page"
ss_site; ss_load '<form><input name="s"></form>' index.html
fails "search on: ... with no address, on the home page" "index.html: has a search form that still sends the words to the home page"
ss_site; ss_load '<form id="f" action="/search/"><button formaction="/">Go</button></form><input name="s" form="f">'
fails "search on: ... by a button's address, its s outside it, named by the form's id" "has a search form that still sends the words to the home page"
ss_site; ss_load '<form method="post" action="/"><input name="s"></form>'; passes "search on: a form that posts to the home page is no search form"
ss_site; echo '<rss><channel><link>https://www.example.com/</link><item><description><![CDATA[<form action="https://www.example.com/"><input name="s"></form>]]></description></item></channel></rss>' > "$site/feed/index.xml"
passes "search on: a post's search form in the feed, as WordPress wrote it (a feed reader that sends it is forwarded)"
ss_site; echo '<html><body><form action="/"><input name="s"></form></body></html>' > "$site/page.xml"
fails "search on: ... but one in an .xml file that is no feed is a page's" "page.xml: has a search form that still sends the words to the home page"
ss_site; ss_load '<form action="/"><input name="q"></form>'; passes "search on: nor one with no field named s"
# The index's size: a warning, not a failure.
ss_site; php -r '$ix = json_decode(file_get_contents($argv[1]), true); $ix["posts"][0]["content"] = base64_encode(random_bytes(2250000)); file_put_contents($argv[1], json_encode($ix, JSON_UNESCAPED_SLASHES));' "$site/search/index.json"
warns "search on: an index over 2,000,000 bytes compressed" "warning: search/index.json is "
contains_err() { if printf '%s' "$err" | grep -qF -- "$2"; then ok "$1"; else bad "$1 (no '$2' in '$err')"; fi; }
contains_err "search on: the warning says the limit" "bytes compressed, over 2000000: a visitor's first search downloads all of it"
ss_site; run; if [ -z "$err" ]; then ok "search on: no warning for a small index"; else bad "search on: no warning for a small index ($err)"; fi
# Fix round 1. Every search form pointed at /search/, as a browser resolves a form's address: only a query or a fragment, or white space under a base, is
# the base's (or the page's) own path; a button's type is never trimmed (" button" is no type a browser knows: submit).
ss_site; ss_load '<form action="?"><input name="s"></form>' index.html
fails "search on: a search form on the home page whose address is only a query" "index.html: has a search form that still sends the words to the home page"
ss_site; ss_load '<form action="#top"><input name="s"></form>' index.html
fails "search on: ... only a fragment" "index.html: has a search form that still sends the words to the home page"
ss_site; ss_load '<base href="https://www.example.com/"><form action=" "><input name="s"></form>'
fails "search on: ... white space, under a base that is the home page" "hello/index.html: has a search form that still sends the words to the home page"
ss_site; ss_load '<form action=" "><input name="s"></form>'; passes "search on: control: white space with no base is the page itself (/hello/)"
ss_site; ss_load '<form action="/search/"><input name="s"><button type=" button" formaction="/">Go</button></form>'
fails "search on: a button whose type has a space before it sends its form (to the home page)" "hello/index.html: has a search form that still sends the words to the home page"
ss_site; ss_load '<form action="/search/"><input name="s"><button type="button" formaction="/">Go</button></form>'
passes "search on: control: a button of type button sends nothing"
# A folder that is a link leads outside the export: search's files and the scripts are never read through one.
ss_site; mv "$site/search" "$tmp/s$n-search"; ln -s "$tmp/s$n-search" "$site/search"
fails "search on: search/ a link to a folder that holds every search file" "search/: is a link, not a folder: search's files are read from the export itself, never through a link."
ss_site; mv "$site/search/batch" "$tmp/s$n-batch"; ln -s "$tmp/s$n-batch" "$site/search/batch"
fails "search on: search/batch/ a link" "search/batch/1.html: is not in the export as a file, and search needs it."
ss_site; mv "$site/wp-content/mu-plugins" "$tmp/s$n-mu"; ln -s "$tmp/s$n-mu" "$site/wp-content/mu-plugins"
fails "search on: a link on the way to the scripts' folder" "wp-content/mu-plugins/offprint/search: a folder on the way to it is a link; the scripts are never read through one."
# bin/check-site holds the search check's exit: 1 fails the check whatever its lines say (a file's name can make a
# problem's line start "warning: "), and any exit but 0, 1 or 2 is a check that could not run (its deadline).
ss_site; ss_load '<script type="module" src="/wp-content/mu-plugins/offprint/search/main.js"></script>' "warning: x.html"; run
if [ "$code" -eq 1 ] && printf '%s' "$err" | grep -qF "warning: x.html: loads search's script main.js"; then ok "search on: a problem whose line starts 'warning: ' (a file's name) still fails the check"
else bad "search on: a problem whose line starts 'warning: ' (exit $code, output: $out, stderr: $err)"; fi
# Search off: none of search's files, nothing that loads its scripts, nothing that sends to /search/.
export CHECK_SITE_SEARCH=off
newsite; passes "search off: a site with no search"
newsite; php -r 'echo str_repeat("<div>", 200000), "<script src=\"/x.js\"></script>";' > "$site/index.html"; start=$SECONDS
fails "search off: a page nested 200,000 deep: the search check gives up" "the search check could not run"
if [ $((SECONDS - start)) -le 60 ]; then ok "... within 60 seconds"; else bad "the deep page took $((SECONDS - start)) seconds"; fi
ss_site; fails "search off: an export with search's files" "search/: the export has a search folder, but search is off for it"
ss_site; fails "search off: ... and its pages loading main.js" "search/index.html: loads search's script main.js, but search is off for this export."
ss_site; fails "search off: ... and the home page loading forward.js" "index.html: loads search's script forward.js, but search is off for this export."
newsite; mkdir "$site/Search"; echo x > "$site/Search/a.txt"; fails "search off: a search folder in other letters" "Search/: the export has a search folder, but search is off for it"
newsite; echo '<form role="search" action="/search/"><input name="s"></form>' > "$site/hello.html"
fails "search off: a search form pointed at /search/" "hello.html: has a form or a button that sends to /search/, but search is off for this export"
newsite; echo '<form action="/"><input name="s"><button formaction="https://www.example.com/search/index.html">Go</button></form>' > "$site/hello.html"
fails "search off: a button that sends to /search/" "hello.html: has a form or a button that sends to /search/"
newsite; echo '<form role="search" action="/"><input name="s"></form>' > "$site/hello.html"; passes "search off: a search form to the home page, as WordPress prints it"
newsite; mkdir -p "$site/$SS_JS"; cp "$root/plugin/offprint/search/"*.js "$site/$SS_JS/"; passes "search off: the four scripts, unchanged, loaded by no page"
newsite; mkdir -p "$site/$SS_JS"; echo 'alert(1)' > "$site/$SS_JS/forward.js"; fails "search off: a changed copy of one" "$SS_JS/forward.js: is not this Offprint's own script"
# Untold (offprint check, test scripts): on when the export has search/index.html, off when it hasn't.
unset CHECK_SITE_SEARCH
ss_site; passes "search untold: an export with search/index.html is held to search on, and passes"
ss_site; ss_drop search/batch/1.html; fails "search untold: ... and refused as search on" "search/batch/1.html: is not in the export as a file, and search needs it."
ss_site; ss_drop search/index.html; fails "search untold: an export with search/ and no search/index.html is held to search off" "search/: the export has a search folder, but search is off for it"
newsite; passes "search untold: a site with no search"
CHECK_SITE_SEARCH=maybe; export CHECK_SITE_SEARCH; newsite; run
if [ "$code" -eq 2 ] && [ -z "$out" ] && printf '%s' "$err" | grep -qF 'CHECK_SITE_SEARCH must be on or off'; then ok "search: CHECK_SITE_SEARCH neither on nor off: exit 2, nothing read"
else bad "search: CHECK_SITE_SEARCH neither on nor off (exit $code, output: $out, stderr: $err)"; fi
unset CHECK_SITE_SEARCH
# --- the PATH clean-up (lib/site.sh, sourced first): look-alikes WordPress could put in wp-content/ never run ---
# bin/check-site run by itself, from inside a site folder's wp-content/, which holds look-alikes of bash, dirname, php,
# mktemp, git, docker, curl, readlink and env (each noting that it ran), with the PATH reaching there through . first,
# an empty entry first, relative entries, its absolute path, and a link outside the site folder; both as /bin/bash
# SCRIPT and by its own #! line. None runs, the entries left out are named in one line on stderr, and the check passes.
pc="$tmp/pathcase/site"; mkdir -p "$pc/wp-content"; cp "$root/tests/fixtures/site.json" "$pc/"
for p in bash dirname php mktemp git docker curl readlink env; do
  printf '#!/bin/sh\necho "%s $*" >> "%s/planted.ran"\nexit 0\n' "$p" "$tmp" > "$pc/wp-content/$p"; chmod +x "$pc/wp-content/$p"
done
ln -s "$pc/wp-content" "$tmp/pathcase/wplink"
newsite
for spec in ".:|'.'|. first" ":|''|an empty entry first" "wp-content:../wp-content:|'wp-content' '../wp-content'|relative entries" \
  "$pc/wp-content:|'$pc/wp-content'|its absolute path" "$tmp/pathcase/wplink:|'$tmp/pathcase/wplink'|a link to it"; do
  pre="${spec%%|*}"; rest="${spec#*|}"; named="${rest%%|*}"; how="${rest#*|}"
  for by in bash direct; do
    rm -f "$tmp/planted.ran"
    if [ "$by" = bash ]; then set -- /bin/bash "$root/bin/check-site"; else set -- "$root/bin/check-site"; fi
    out="$(cd "$pc/wp-content" && env -u OFFPRINT_SITE PATH="$pre$PATH" "$@" "$site" 2> "$tmp/err")"; code=$?; err="$(cat "$tmp/err")"
    t="the PATH clean-up: bin/check-site ($by), run from wp-content/ holding look-alikes, the PATH through $how"
    if [ ! -e "$tmp/planted.ran" ]; then ok "$t: none of them ran"; else bad "$t: none of them ran ($(cat "$tmp/planted.ran"))"; fi
    if [ "$(printf '%s\n' "$err" | grep -c .)" = 1 ] && printf '%s' "$err" | grep -q 'PATH entries left out' && printf '%s' "$err" | grep -qF -- "$named"; then
      ok "$t: one line names what was left out of the PATH"
    else bad "$t: one line names what was left out of the PATH ($err)"; fi
    if [ "$code" -eq 0 ] && [ -z "$out" ]; then ok "$t: the check passes"; else bad "$t: the check passes (exit $code, output: $out)"; fi
  done
done
set --

exit "$fail"
