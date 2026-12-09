// What the static search finds: node tests/search-compare.mjs INDEX [WORDS]
// Loads the committed match.js and an exported search/index.json, and prints the ids a search finds, in order, space
// separated (an empty line for none). With WORDS, that one search; without, one search for each line of standard
// input (tests/fixtures/search-words.txt: the words, then optionally a tab and a marker the e2e reads, which is not part of the
// search), one line of ids for each. No dependency. tests/e2e.sh holds this against
// what WordPress's own WP_Query finds, for the same words, in the same order.
import { readFileSync } from 'node:fs';
import { search } from '../plugin/offprint/search/match.js';

const [, , file, words] = process.argv;
if (!file) {
  console.error('usage: node tests/search-compare.mjs INDEX [WORDS]');
  process.exit(2);
}
const index = JSON.parse(readFileSync(file, 'utf8'));
const searches = words !== undefined ? [words] : readFileSync(0, 'utf8').split('\n').filter((l) => l !== '').map((l) => l.split('\t')[0]);
for (const s of searches) console.log(search(index, s).join(' '));
