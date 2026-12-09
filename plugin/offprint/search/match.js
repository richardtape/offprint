// Offprint's search matching, in the browser: WordPress's own rules for which posts a search finds and in what
// order, over the index of each exported post's shown text. No DOM, no network, no dependency.
//
// The rules are read from WordPress 7.1.5 (wp-includes/class-wp-query.php, class-wpdb.php) and followed, not
// improved on: no typo tolerance, no stemming, no ranking of our own.
//   WP_Query::parse_query's limit (a search of over 1600 bytes is an empty one)         -> searchString()
//   WP_Query::parse_search       (the search split into terms, the exclusion prefix "-", the whole search used as
//                                 one term when no term is left or more than 9 are, LIKE '%term%' on the title,
//                                 excerpt and content, an exclusion NOT LIKE on all three)  -> parse(), search()
//   WP_Query::parse_search_terms (quotes and spaces trimmed, one-letter terms and stopwords dropped)  -> parse()
//   WP_Query::get_search_stopwords (the list; the index carries it, after the site's wp_search_stopwords filter)
//   WP_Query::parse_search_order (the order, below)                                       -> rank()
//   wpdb::esc_like               ("%", "_" and "\" are literal in a search)               -> by never building a pattern:
//                                 a term is looked for with includes() on folded text
//   WP_Query::get_posts          (the search order, then post_date DESC)                  -> search()
//
// No regular expression is built from the visitor's words: the two regular expressions here are fixed, and the
// visitor's words are only ever their input or compared with includes().
//
// What is not here, on purpose: password-protected posts are left out by the index (they are not results for a
// visitor); the exclusion prefix filter (wp_query_search_exclusion_prefix) and the columns filter
// (post_search_columns) are not read from a site: the prefix is "-", the columns are the three.

// A search is the same as WordPress's `s` after parse_search's own clean-up: no line breaks ("There are no line
// breaks in <input /> fields"). stripslashes needs no copy: WordPress adds slashes to a request's value
// (wp_magic_quotes) and parse_search takes them off again, so the net is the visitor's own text.
// WP_Query::parse_query: "Fairly large, potentially too large, upper bound for search string lengths": strlen (bytes)
// over 1600 and the search is the empty string.
const MAX_BYTES = 1600;
const encoder = new TextEncoder();

// The length is measured first, line breaks and all (parse_query runs before parse_search takes the breaks out).
function searchString(search) {
  const raw = String(search);
  if (encoder.encode(raw).length > MAX_BYTES) return '';
  return raw.replace(/[\r\n]/g, '');
}

// The pattern parse_search splits with: /".*?("|$)|((?<=[\t ",+])|^)[^\t ",+]+/ . A quoted run (to the closing quote
// or the end), or a run of anything but tab, space, quote, comma and plus, that starts the search or follows one of
// them. PCRE's "." takes every character but a line feed, and the line feeds are gone: [^\n] says the same where
// JavaScript's "." would also stop at U+2028 and U+2029.
const SPLIT = /"[^\n]*?("|$)|((?<=[\t ",+])|^)[^\t ",+]+/g;

// PHP's trim($term, $chars): the characters of the set off both ends.
function trim(term, chars) {
  let a = 0;
  let b = term.length;
  while (a < b && chars.includes(term[a])) a++;
  while (b > a && chars.includes(term[b - 1])) b--;
  return term.slice(a, b);
}

// parse_search_terms: the checked terms of the pieces parse_search cut out.
function checkTerms(pieces, stopwords) {
  const checked = [];
  for (const piece of pieces) {
    let term;
    // "Keep before/after spaces when term is for exact match."
    if (/^"[^\n]+"$/.test(piece)) term = trim(piece, '"\'');
    else term = trim(piece, '"\' ');
    // "Avoid single A-Z and single dashes": only a letter or a dash; a digit (or any other one character) stays.
    // (strlen is 1 only for a one-byte character, and /^[a-z\-]$/i only matches one: length 1 here is the same.)
    if (!term || (term.length === 1 && /^[a-z-]$/i.test(term))) continue;
    if (stopwords.includes(term.toLowerCase())) continue;
    checked.push(term);
  }
  return checked;
}

// parse_search's terms, as WordPress holds them before the SQL: `list` (each term, an exclusion still with its
// dash), `count` (search_terms_count: the pieces cut out, before any was dropped; it decides which order is used)
// and `s` (the search as WordPress holds it).
function parse(search, stopwords) {
  const s = searchString(search);
  if (s === '') return { s, list: [], count: 1 };
  const pieces = s.match(SPLIT);
  if (!pieces) return { s, list: [s], count: 1 };
  let list = checkTerms(pieces, stopwords);
  // "If the search string has only short terms or stopwords, or is 10+ terms long, match it as sentence."
  if (list.length === 0 || list.length > 9) list = [s];
  return { s, list, count: pieces.length };
}

const EXCLUSION_PREFIX = '-';

function split(list) {
  const include = [];
  const exclude = [];
  for (const term of list) {
    if (term.startsWith(EXCLUSION_PREFIX)) exclude.push(term.slice(EXCLUSION_PREFIX.length));
    else include.push(term);
  }
  return { include, exclude };
}

/**
 * WordPress's parse_search / parse_search_terms: what a search asks for.
 * @param {string} search  what the visitor typed
 * @param {string[]} stopwords  the site's search stopwords (the index carries them)
 * @returns {{include: string[], exclude: string[], phrase: string}}  `phrase` is the whole search, the text
 *   WordPress looks for as a sentence when it orders the results (it does not when the search has an exclusion)
 */
export function terms(search, stopwords) {
  const { s, list } = parse(search, stopwords || []);
  const { include, exclude } = split(list);
  return { include, exclude, phrase: s };
}

// fold: what the database does to text before it compares it, for a search's LIKE. WordPress's tables are
// utf8mb4_unicode_520_ci (class-wpdb.php, when the database has it), and MariaDB compares the characters of
// a LIKE under that collation: case does not count, nor do accents.
//
// Checked against the real thing, MariaDB 11.8 (the site's `mariadb:11`) with `LIKE` under utf8mb4_unicode_520_ci:
// every character of Basic Latin, Latin-1 to Latin Extended-B, Greek, Cyrillic, Latin Extended Additional,
// Greek Extended, Latin Extended-C and the fullwidth forms (about 635) against a to z and 0 to 9, and each pair of
// them against each other. After the rules below the only differences left are the digraph letters (the dz/dž
// family, which the database holds equal to each other), the Greek iota subscript (which it holds equal to iota
// and to every iota with an accent), U+037F against U+03F3, and Cyrillic Ґ, which it holds equal to Г.
// Whatever the database does to a character outside those blocks was not checked.
//
//  - case: toLowerCase, a character at a time (so no final sigma); the final sigma is then the same as sigma;
//  - the accents of a Latin or Greek letter, and a mark on its own, are dropped (the database ignores them);
//  - a Cyrillic letter keeps its mark unless the database holds it equal to the plain one (ё, ѐ, ѝ and a few
//    more): "й" is not "и" there, "ё" is "е";
//  - a letter with no decomposition that the database holds as a plain letter (ł, ø, đ, ð, ħ, ŀ and ẛ);
//  - a compatibility letter that is one character (the fullwidth forms, ª, º, ², ſ, µ, ...) is its plain letter;
//    one that is several (ﬁ, ½, ǆ) is not: the database keeps "ﬁ" from "fi" and "½" from "1";
//  - not folded, because the database keeps them: ß (not ss), æ and œ (not ae, oe), dotless ı (not i).
const PLAIN = { 'ð': 'd', 'ø': 'o', 'đ': 'd', 'ħ': 'h', 'ŀ': 'l', 'ł': 'l', 'ẛ': 's', 'ς': 'σ', 'ͺ': 'ι', 'ґ': 'г' };
const MARKS = /\p{M}/gu;
const CYRILLIC_PLAIN = 'ЀЁЍѐёѝӁӂӢӣӮӯ';

export function fold(text) {
  // Plain ASCII: lower case is all there is (the common case, and quick).
  if (!/[^\x00-\x7f]/.test(text)) return text.toLowerCase();
  let out = '';
  for (const ch of text.normalize('NFC')) {
    const c = ch.codePointAt(0);
    if (c >= 0x400 && c <= 0x52f && !CYRILLIC_PLAIN.includes(ch)) {
      const l = ch.toLowerCase();
      out += PLAIN[l] || l;
      continue;
    }
    const l0 = ch.toLowerCase();
    if (PLAIN[l0]) {
      out += PLAIN[l0];
      continue;
    }
    const compat = ch.normalize('NFKD').replace(MARKS, '');
    const plain = [...compat].length === 1 ? compat : ch.normalize('NFD').replace(MARKS, '');
    const l = plain.toLowerCase();
    out += PLAIN[l] || l;
  }
  return out;
}

// The folded title, excerpt and content of a post, made once per post (the index is searched many times).
const folded = new WeakMap();
function foldedPost(post) {
  let f = folded.get(post);
  if (!f) {
    f = { title: fold(post.title || ''), excerpt: fold(post.excerpt || ''), content: fold(post.content || '') };
    folded.set(post, f);
  }
  return f;
}

// parse_search_order: the rank of one post (lower is first), or null when WordPress gives no search order.
//  - several terms typed (search_terms_count > 1): the CASE: 1 the phrase in the title (left out when the search has
//    an exclusion: /(?:\s|^)\-/), 2 every included term in the title and 3 any of them (both only under 7 included
//    terms; 3 only when there are two or more), 4 the phrase in the excerpt, 5 in the content, 6 the rest;
//  - one term: `post_title LIKE term DESC`, a title match first.
// get_posts does not ask for the order when there is no included term (nothing to order by), nor when `s` is "0"
// (`! empty( $query_vars['s'] )`: PHP's empty() is true of "0").
function rank(f, order) {
  if (!order) return 0;
  const { count, include, phrase } = order;
  if (count <= 1) return f.title.includes(include[0]) ? 0 : 1;
  if (phrase !== null && f.title.includes(phrase)) return 1;
  if (include.length < 7) {
    if (include.every((t) => f.title.includes(t))) return 2;
    if (include.length > 1 && include.some((t) => f.title.includes(t))) return 3;
  }
  if (phrase !== null) {
    if (f.excerpt.includes(phrase)) return 4;
    if (f.content.includes(phrase)) return 5;
  }
  return 6;
}

/**
 * The ids of the posts a search finds, in WordPress's order.
 * @param {{posts: object[], stopwords?: string[]}} index  the index (Task 5's JSON)
 * @param {string} words  what the visitor typed
 * @returns {number[]}
 */
export function search(index, words) {
  const { s, list, count } = parse(words, index.stopwords || []);
  const { include, exclude } = split(list);
  const includeF = include.map(fold);
  const excludeF = exclude.map(fold);

  // The search order is asked for only with an included term and a search that is not "0" (see rank()).
  let order = null;
  if (s !== '' && s !== '0' && includeF.length > 0) {
    // "If the search terms contain negative queries, don't bother ordering by sentence matches."
    // PCRE's \s without /u is ASCII only (space, tab, LF, VT, FF, CR): JavaScript's \s also takes the no-break space
    // and more, which would drop the phrase rank here where WordPress keeps it.
    const phrase = /(?:[ \t\n\v\f\r]|^)-/.test(s) ? null : fold(s);
    order = { count, include: includeF, phrase };
  }

  const found = [];
  for (const post of index.posts) {
    const f = foldedPost(post);
    // An empty search adds no condition (WordPress lists everything); otherwise every included term is in the
    // title, excerpt or content, and no excluded term is in any of them (NOT LIKE on all three, AND).
    const matches = (t) => f.title.includes(t) || f.excerpt.includes(t) || f.content.includes(t);
    if (!includeF.every(matches)) continue;
    if (excludeF.some(matches)) continue;
    found.push({ post, key: rank(f, order) });
  }

  // post_date DESC after the search order. The index's dates are WordPress's own "YYYY-MM-DDTHH:MM:SS" (R13), which sort
  // as text. A tie after that is left to MySQL by WordPress; the plan's choice is the highest id first, so the order
  // is the same on every run and in every browser.
  found.sort((a, b) => {
    if (a.key !== b.key) return a.key - b.key;
    if (a.post.date !== b.post.date) return a.post.date < b.post.date ? 1 : -1;
    return b.post.id - a.post.id;
  });
  return found.map((x) => x.post.id);
}
