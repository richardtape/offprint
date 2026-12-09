// The search's matching (plugin/offprint/search/match.js): WordPress's own rules (WP_Query::parse_search,
// parse_search_terms, parse_search_order, as read at WordPress 7.1.5), run in the browser over an index. Each case
// is one rule, written from the WordPress source; the order in search() is written out by hand from parse_search_order.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { terms, fold, search } from '../plugin/offprint/search/match.js';

const STOP = ['about', 'an', 'are', 'as', 'at', 'be', 'by', 'com', 'for', 'from', 'how', 'in', 'is', 'it', 'of', 'on',
  'or', 'that', 'the', 'this', 'to', 'was', 'what', 'when', 'where', 'who', 'will', 'with', 'www'];

const post = (id, title, excerpt, content, date) => ({ id, url: `https://example.com/p${id}/`, title, excerpt, content, date, batch: 1 });
const ids = (index, words) => search(index, words);
const idx = (posts) => ({ v: 1, posts, stopwords: STOP });

// ---- terms()

test('a quoted phrase is kept whole, the rest split on spaces', () => {
  assert.deepStrictEqual(terms('"hello world" foo', []).include, ['hello world', 'foo']);
});

test('terms are split on commas and plus signs as well as spaces and tabs', () => {
  assert.deepStrictEqual(terms('foo, bar', []).include, ['foo', 'bar']);
  assert.deepStrictEqual(terms('foo+bar\tbaz', []).include, ['foo', 'bar', 'baz']);
});

test('in a search of several terms, a one-letter term and a stopword are dropped', () => {
  assert.deepStrictEqual(terms('a big dog', ['big']).include, ['dog']);
  assert.deepStrictEqual(terms('the dog', STOP).include, ['dog']);
});

test('a stopword is matched in lower case', () => {
  assert.deepStrictEqual(terms('The Dog', STOP).include, ['Dog']);
});

test('a single one-letter term is kept (every term dropped: the whole search is the term)', () => {
  assert.deepStrictEqual(terms('a', []).include, ['a']);
});

test('only a letter or a dash is dropped as a one-character term: a digit is kept', () => {
  assert.deepStrictEqual(terms('7 dog', []).include, ['7', 'dog']);
  assert.deepStrictEqual(terms('é dog', []).include, ['é', 'dog']);
  assert.deepStrictEqual(terms('Q dog', []).include, ['dog']);
});

test('a stopword on its own: nothing is left, the whole search is the term', () => {
  assert.deepStrictEqual(terms('the', STOP).include, ['the']);
  assert.deepStrictEqual(terms('the of', STOP).include, ['the of']);
});

test('more than 9 terms: the whole search is one term', () => {
  assert.deepStrictEqual(terms('one two three four five six seven eight nine ten', []).include,
    ['one two three four five six seven eight nine ten']);
});

test('exactly 9 terms stay separate; the count is of terms kept, not of words typed', () => {
  assert.deepStrictEqual(terms('one two three four five six seven eight nine', []).include,
    ['one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine']);
  // 11 words, 2 of them dropped: 9 kept, so no fallback.
  assert.deepStrictEqual(terms('a one two three four five six seven eight nine b', []).include,
    ['one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine']);
});

test('a leading dash makes an exclusion, and the phrase is the whole search', () => {
  assert.deepStrictEqual(terms('docker -compose', []), { include: ['docker'], exclude: ['compose'], phrase: 'docker -compose' });
});

test('a dash inside a word is not an exclusion', () => {
  assert.deepStrictEqual(terms('e-mail', []).include, ['e-mail']);
});

test('a search of only a dash: one exclusion of nothing', () => {
  // parse_search_terms drops the lone "-" (one character, a dash); nothing is left, so the whole search "-" is the
  // term, which starts with the prefix: an exclusion of the empty string.
  assert.deepStrictEqual(terms('-', []), { include: [], exclude: [''], phrase: '-' });
});

test('quotes and apostrophes are trimmed from each term; an exact phrase keeps its inner spaces', () => {
  assert.deepStrictEqual(terms("'foo' \" bar \"", []).include, ['foo', ' bar ']);
});

test('an odd number of quotes: the open phrase runs to the end', () => {
  assert.deepStrictEqual(terms('foo "bar baz', []).include, ['foo', 'bar baz']);
});

test('line breaks are removed from the search first', () => {
  assert.deepStrictEqual(terms('foo\nbar\r', []).include, ['foobar']);
});

test('an empty search has no terms', () => {
  assert.deepStrictEqual(terms('', []), { include: [], exclude: [], phrase: '' });
});

test('a search longer than 1600 bytes is an empty one', () => {
  assert.deepStrictEqual(terms('a'.repeat(1601), []).include, []);
  assert.deepStrictEqual(terms('a'.repeat(1600), []).include, ['a'.repeat(1600)]);
  // bytes, not characters: 801 two-byte letters is 1602 bytes
  assert.deepStrictEqual(terms('é'.repeat(801), []).include, []);
});

test('words that look like markup or a pattern are only words', () => {
  assert.deepStrictEqual(terms('<b> 100% a_b \\d', []).include, ['<b>', '100%', 'a_b', '\\d']);
});

// ---- fold()

test('fold: lower case and accents removed', () => {
  assert.strictEqual(fold('Café ÉTÉ'), 'cafe ete');
  assert.strictEqual(fold('El Niño'), 'el nino');
});

test('fold: ß is its own letter, as in the database (not ss); ae and oe ligatures stay too', () => {
  assert.strictEqual(fold('Straße'), 'straße');
  assert.notStrictEqual(fold('Straße'), fold('strasse'));
  assert.notStrictEqual(fold('Æon'), fold('aeon'));
});

test('fold: letters the database treats as their plain letter', () => {
  assert.strictEqual(fold('Łódź Øre Đa Ħ'), 'lodz ore da h');
  assert.strictEqual(fold('İstanbul'), 'istanbul');
  assert.strictEqual(fold('ａｂｃ１'), 'abc1');
});

test('fold: the dotless i is not i, a ligature is not its letters', () => {
  assert.notStrictEqual(fold('ışık'), fold('isik'));
  assert.notStrictEqual(fold('ﬁsh'), fold('fish'));
});

test('fold: case and accents of Greek, with the final sigma equal to sigma', () => {
  assert.strictEqual(fold('ΑΘΉΝΑ'), fold('αθηνα'));
  assert.strictEqual(fold('ΜΟΣ'), fold('μοσ'));
  assert.strictEqual(fold('μος'), fold('μοσ'));
});

test('fold: case of Cyrillic, and the letters the database keeps apart (й is not и, ё is е)', () => {
  assert.strictEqual(fold('МОСКВА'), fold('москва'));
  assert.strictEqual(fold('Ёлка'), fold('елка'));
  assert.notStrictEqual(fold('й'), fold('и'));
});

test('fold: a decomposed accent folds as the composed letter does', () => {
  assert.strictEqual(fold('cafe\u0301'), 'cafe');
  assert.strictEqual(fold('Cafe\u0301'), fold('Café'));
  assert.strictEqual(fold('и\u0306'), fold('й'));
});

test('fold: "%", "_" and "\\" stay as they are', () => {
  assert.strictEqual(fold('100% a_b \\'), '100% a_b \\');
});

// ---- search()

// WordPress's order for "red apple" (parse_search_order, several terms), written out by hand:
//   1 the phrase in the title; 2 every word in the title; 3 any word in the title; 4 the phrase in the excerpt;
//   5 the phrase in the content; 6 the rest. Then post_date newest first; a tie by id, highest first.
const RED = idx([
  post(1, 'Red apple pie', '', '', '2020-01-01T00:00:00'),                         // 1
  post(2, 'Apple and red', '', '', '2021-01-01T00:00:00'),                         // 2
  post(3, 'Apple tart', '', 'a red thing', '2022-01-01T00:00:00'),                 // 3
  post(4, 'Pears', 'a red apple here', '', '2019-01-01T00:00:00'),                 // 4
  post(5, 'Plums', '', 'the red apple tree', '2023-01-01T00:00:00'),               // 5
  post(6, 'Figs', 'red', 'apple', '2018-01-01T00:00:00'),                          // 6
  post(7, 'Nope', '', 'red only', '2024-01-01T00:00:00'),                          // no apple: not a result
  post(8, 'Quince', '', 'a red apple', '2022-06-01T00:00:00'),                     // 5, older than 5
  post(9, 'Lemon', '', 'red apple again', '2023-01-01T00:00:00'),                  // 5, same date as 5, lower id
]);

test('several terms: phrase in title, all in title, any in title, phrase in excerpt, in content, rest', () => {
  assert.deepStrictEqual(ids(RED, 'red apple'), [1, 2, 3, 4, 9, 5, 8, 6]);
});

test('the same rank: newest first, then the highest id first', () => {
  // ids 5 and 9 share a date: the id decides (WordPress leaves it to MySQL; the plan says id descending)
  const r = ids(RED, 'red apple');
  assert.ok(r.indexOf(9) < r.indexOf(5));
  assert.ok(r.indexOf(5) < r.indexOf(8));
});

test('one term: a title match first, then the date', () => {
  const i = idx([
    post(1, 'Other', '', 'a cat', '2024-01-01T00:00:00'),
    post(2, 'Cat', '', '', '2020-01-01T00:00:00'),
    post(3, 'Dog', 'cat', '', '2023-01-01T00:00:00'),
    post(4, 'No', '', 'dog', '2025-01-01T00:00:00'),
  ]);
  assert.deepStrictEqual(ids(i, 'cat'), [2, 1, 3]);
});

test('a word in the excerpt alone finds a post', () => {
  assert.deepStrictEqual(ids(idx([post(1, 'x', 'needle', '', '2020-01-01T00:00:00')]), 'needle'), [1]);
});

test('every term must be found, each in the title, excerpt or content', () => {
  const i = idx([
    post(1, 'Alpha', 'beta', '', '2020-01-01T00:00:00'),
    post(2, 'Alpha', '', '', '2021-01-01T00:00:00'),
  ]);
  assert.deepStrictEqual(ids(i, 'alpha beta'), [1]);
});

test('an exclusion removes a post with the word anywhere; the phrase then gives no order', () => {
  const i = idx([
    post(1, 'Docker compose', '', '', '2020-01-01T00:00:00'),
    post(2, 'Docker', '', '', '2021-01-01T00:00:00'),
    post(3, 'Notes', '', 'docker and more', '2022-01-01T00:00:00'),
    post(4, 'Notes', 'compose', 'docker', '2023-01-01T00:00:00'),
  ]);
  assert.deepStrictEqual(ids(i, 'docker -compose'), [2, 3]);
});

test('with an exclusion the order has no phrase step: one included word, in the title first', () => {
  const i = idx([
    post(1, 'Other', '', 'docker', '2024-01-01T00:00:00'),
    post(2, 'Docker', '', '', '2020-01-01T00:00:00'),
  ]);
  assert.deepStrictEqual(ids(i, 'docker -compose'), [2, 1]);
});

test('a search with an exclusion and no included word finds only what the order does not need', () => {
  // "a -b": "a" is dropped as one letter, leaving "-b" only: no included term, so no search order, only the date.
  const i = idx([
    post(1, 'x', '', '', '2020-01-01T00:00:00'),
    post(2, 'b', '', '', '2021-01-01T00:00:00'),
    post(3, 'y', '', '', '2022-01-01T00:00:00'),
  ]);
  assert.deepStrictEqual(ids(i, 'a -b'), [3, 1]);
});

test('a lone dash excludes everything', () => {
  assert.deepStrictEqual(ids(idx([post(1, 'x', '', '', '2020-01-01T00:00:00')]), '-'), []);
});

test('"%", "_" and a backslash are literal, as WordPress escapes them for LIKE', () => {
  const i = idx([
    post(1, '100% sure', '', '', '2020-01-01T00:00:00'),
    post(2, '100 sure', '', '', '2021-01-01T00:00:00'),
    post(3, 'a_b', '', '', '2022-01-01T00:00:00'),
    post(4, 'axb', '', '', '2023-01-01T00:00:00'),
    post(5, 'C:\\dir', '', '', '2024-01-01T00:00:00'),
    post(6, 'C:dir', '', '', '2025-01-01T00:00:00'),
  ]);
  assert.deepStrictEqual(ids(i, '100%'), [1]);
  assert.deepStrictEqual(ids(i, '%'), [1]);
  assert.deepStrictEqual(ids(i, 'a_b'), [3]);
  assert.deepStrictEqual(ids(i, '_'), [3]);
  assert.deepStrictEqual(ids(i, '\\'), [5]);
  assert.deepStrictEqual(ids(i, 'c:\\d'), [5]);
});

test('markup in the search matches only that text', () => {
  const i = idx([
    post(1, 'About <b>', '', '', '2020-01-01T00:00:00'),
    post(2, 'About b', '', 'bold', '2021-01-01T00:00:00'),
  ]);
  assert.deepStrictEqual(ids(i, '<b>'), [1]);
  assert.deepStrictEqual(ids(i, '<script>alert(1)</script>'), []);
});

test('a word with a regular expression in it is only text', () => {
  const i = idx([post(1, 'abc', '', '', '2020-01-01T00:00:00'), post(2, 'a.c', '', '', '2021-01-01T00:00:00')]);
  assert.deepStrictEqual(ids(i, 'a.c'), [2]);
  assert.deepStrictEqual(ids(i, '(['), []);
});

test('matching folds both sides: case, accents, Greek and Cyrillic', () => {
  const i = idx([
    post(1, 'Café', '', '', '2020-01-01T00:00:00'),
    post(2, 'Athens', '', 'ΑΘΉΝΑ', '2021-01-01T00:00:00'),
    post(3, 'Moscow', '', 'Москва', '2022-01-01T00:00:00'),
    post(4, 'El Niño', '', '', '2023-01-01T00:00:00'),
  ]);
  assert.deepStrictEqual(ids(i, 'CAFE'), [1]);
  assert.deepStrictEqual(ids(i, 'café'), [1]);
  assert.deepStrictEqual(ids(i, 'αθηνα'), [2]);
  assert.deepStrictEqual(ids(i, 'МОСКВА'), [3]);
  assert.deepStrictEqual(ids(i, 'nino'), [4]);
});

test('a stopword left as the whole search is searched for as it is', () => {
  const i = idx([post(1, 'The end', '', '', '2020-01-01T00:00:00'), post(2, 'Else', '', '', '2021-01-01T00:00:00')]);
  assert.deepStrictEqual(ids(i, 'the'), [1]);
});

test('the index\'s own stopwords are used', () => {
  const i = { v: 1, posts: [post(1, 'Big dog', '', '', '2020-01-01T00:00:00'), post(2, 'Dog', '', '', '2021-01-01T00:00:00')], stopwords: ['big'] };
  // "big" is dropped, so "Dog" is a result (it would not be, if "big" were searched for); the phrase title is first
  assert.deepStrictEqual(ids(i, 'big dog'), [1, 2]);
});

test('more than 9 terms: the whole search is one phrase', () => {
  const s = 'one two three four five six seven eight nine ten';
  const i = idx([post(1, s, '', '', '2020-01-01T00:00:00'), post(2, 'one two', '', 'three four five six seven eight nine ten', '2021-01-01T00:00:00')]);
  assert.deepStrictEqual(ids(i, s), [1]);
});

test('the phrase keeps the spaces typed (WordPress does not trim the search)', () => {
  const i = idx([post(1, 'a b', '', '', '2020-01-01T00:00:00'), post(2, 'a  b', '', '', '2021-01-01T00:00:00')]);
  assert.deepStrictEqual(ids(i, '"a  b"'), [2]);
});

test('"all words in the title" is not asked of 7 or more terms', () => {
  // WordPress: when 7 or more terms are searched, steps 2 and 3 are left out; the phrase steps stay.
  const w = ['one', 'two', 'three', 'four', 'five', 'six', 'seven'];
  const i = idx([
    post(1, 'Nothing', '', w.join(' '), '2020-01-01T00:00:00'),                                // phrase in content: 5
    post(2, [...w].reverse().join(' '), '', '', '2021-01-01T00:00:00'),                        // all in title, not the phrase
  ]);
  // Without step 2 the reversed title (rank 6) falls after the content phrase (rank 5), though it is newer.
  assert.deepStrictEqual(ids(i, w.join(' ')), [1, 2]);
  // With 6 terms step 2 holds: the reversed title (2) comes first, though it is not newer.
  const w6 = w.slice(0, 6);
  const j = idx([
    post(1, 'Nothing', '', w6.join(' '), '2022-01-01T00:00:00'),
    post(2, [...w6].reverse().join(' '), '', '', '2021-01-01T00:00:00'),
  ]);
  assert.deepStrictEqual(ids(j, w6.join(' ')), [2, 1]);
});

test('terms dropped as short or stopwords still count toward "several terms" for the order', () => {
  // "a big dog": 3 terms typed, "dog" the only one searched: the order is the several-terms one (phrase first).
  const i = idx([
    post(1, 'Dog', '', 'a big dog', '2020-01-01T00:00:00'),   // dog in title: 2 (the phrase "a big dog" is not in the title)
    post(2, 'A big dog', '', '', '2019-01-01T00:00:00'),      // the phrase in the title: 1
  ]);
  assert.deepStrictEqual(ids({ ...i, stopwords: ['big'] }, 'a big dog'), [2, 1]);
});

test('an empty search lists every post, newest first (WordPress adds no search condition)', () => {
  const i = idx([post(1, 'a', '', '', '2020-01-01T00:00:00'), post(2, 'b', '', '', '2021-01-01T00:00:00')]);
  assert.deepStrictEqual(ids(i, ''), [2, 1]);
});

test('a search of "0" is a search with no search order (PHP: empty("0"))', () => {
  const i = idx([
    post(1, 'Other', '', 'a 0', '2024-01-01T00:00:00'),
    post(2, 'Zero 0', '', '', '2020-01-01T00:00:00'),
  ]);
  assert.deepStrictEqual(ids(i, '0'), [1, 2]);
});

test('a search of 1601 bytes is empty: every post', () => {
  const i = idx([post(1, 'a', '', '', '2020-01-01T00:00:00')]);
  assert.deepStrictEqual(ids(i, 'x'.repeat(1601)), [1]);
});

test('search does not change the index it is given', () => {
  const copy = JSON.stringify(RED);
  ids(RED, 'red apple');
  assert.strictEqual(JSON.stringify(RED), copy);
});

// ---- carried from Task 2's review (Task 9)

test('the 1600 bytes are measured before the line breaks are taken out, as WordPress does (parse_query, then parse_search)', () => {
  // 1599 letters and a CR LF: 1601 bytes when measured, so an empty search; 1599 once the break is gone.
  assert.deepStrictEqual(terms('a'.repeat(1599) + '\r\n', []).include, []);
  assert.deepStrictEqual(terms('a'.repeat(1598) + '\r\n', []).include, ['a'.repeat(1598)]);
  const index = idx([post(1, 'x', '', '', '2020-01-01T00:00:00'), post(2, 'y', '', '', '2021-01-01T00:00:00')]);
  assert.deepStrictEqual(ids(index, 'a'.repeat(1599) + '\r\n'), [2, 1]);
});

test("the exclusion check's whitespace is PCRE's \\s without /u: ASCII only, so a no-break space is not one", () => {
  // 'baz foo<NBSP>-bar' is two terms and no exclusion: the phrase (the whole search) in a title ranks first.
  const phrase = 'baz foo -bar';
  const index = idx([
    post(1, phrase, '', '', '2020-01-01T00:00:00'),
    post(2, 'baz and foo -bar', '', '', '2021-01-01T00:00:00'),
  ]);
  assert.deepStrictEqual(ids(index, phrase), [1, 2]);
  // An ASCII space, tab or vertical tab before the dash is an exclusion: no phrase rank, so the newer post is first.
  const index2 = idx([
    post(1, 'baz foo', '', '', '2020-01-01T00:00:00'),
    post(2, 'baz and foo', '', '', '2021-01-01T00:00:00'),
    post(3, 'baz foo bar', '', '', '2022-01-01T00:00:00'),
  ]);
  assert.deepStrictEqual(ids(index2, 'baz foo -bar'), [2, 1]);
});

test('a tab or a vertical tab before the dash is whitespace to PCRE too', () => {
  // 'baz foo<TAB>-qux': a tab splits terms, so qux is excluded, and the search has an exclusion: no phrase rank.
  const index = idx([
    post(1, 'baz foo', '', '', '2020-01-01T00:00:00'),
    post(2, 'baz and foo', '', '', '2021-01-01T00:00:00'),
  ]);
  assert.deepStrictEqual(ids(index, 'baz foo\t-qux'), [2, 1]);
  // A vertical tab is PCRE whitespace but no splitter: the phrase is whole, found in no title, because \v-bar is an
  // exclusion mark (so the phrase rank, which would put post 1 first, is not asked for).
  const index2 = idx([
    post(1, 'baz foo\v-bar', '', '', '2020-01-01T00:00:00'),
    post(2, 'baz and foo\v-bar', '', '', '2021-01-01T00:00:00'),
  ]);
  assert.deepStrictEqual(ids(index2, 'baz foo\v-bar'), [2, 1]);
});
