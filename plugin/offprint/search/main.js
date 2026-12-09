// Offprint's search page, in the visitor's browser. The static site's /search/ is the theme's own search page with
// nothing searched; this reads the visitor's words from the address, finds the posts WordPress's search would find
// (match.js, over /search/index.json), and shows them in the theme's own markup: the part of the page that differs
// between the empty page and the theme's page for such a search (the region, region.js: the rule the Mac checked every
// version by before it was published) is swapped for that version's (a shell, /search/shell/NAME.html), and the shell's
// stand-in results for the posts' own results, cut from the pages of results WordPress rendered (/search/batch/N.html).
// "Show more results" (/search/more.html, a button WordPress rendered, its own styles in that file's head) adds the
// next page of them.
//
// What it never does, and why:
//   - The visitor's words go only into text nodes, and into an attribute of a few that hold only the stand-in token
//     (the search box's value): in the region, where the shell has it; outside it (a token slot, region.js), where the
//     live page's attribute is still the file's, empty or not there. Never into markup, a selector, a script's or a
//     style's text, an address, or a request. No regular expression is built from them (match.js compares with
//     includes()).
//   - It fetches only its own fixed files, by path, under /search/ of the page's own origin, in same-origin mode (a
//     redirect to another origin is a network error before anything is sent there) and with no Referer (the page's
//     address holds the words), and refuses an answer that ends outside /search/, that is an error, or that is larger
//     than a cap (the index 20 MB, any other file 8 MB, the Mac's own limit for a page of search's: lib/search.php's
//     OFFPRINT_SEARCH_MAX_FILE).
//   - A noscript's content is live only for a browser that runs no script; a DOMParser document (scripting disabled)
//     holds it as elements. So nothing inside a noscript of a file it reads is copied as a style, found as a result or
//     imported: every noscript is taken out of what is imported.
//   - Every page it reads is parsed by the browser's DOMParser and imported (importNode), never written as markup. A
//     DOMParser's document has scripting disabled, so a script element in it is marked already started when it is
//     parsed, and a copy keeps that mark: no script from a shell or a batch runs (the HTML standard's "prepare the
//     script element" and the script element's cloning steps). What a shell's region and a batch's results may hold
//     at all is the Mac's to check before publishing (lib/search.php's offprint_search_inserted_problems).
//   - It acts only at /search/ (or /search/index.html): every version of the page loads it too, identically, so they
//     never differ there, and it does nothing on them.
//   - On any failure, before the page is touched, it stops and the page stays exactly as it was. Everything is read,
//     parsed and built first; only then is the page changed, in one go.
// No dependency. The two modules beside it are the tool's own, as this is.

import { search } from './match.js';
import { findRegion, locate } from './region.js';

const HTML = 'http://www.w3.org/1999/xhtml';
// The marks the plugin puts on a result (Search::MARK): this, and this plus "-ID".
const MARK = 'offprint-search-result';
const INDEX_CAP = 20 * 1024 * 1024;
const FILE_CAP = 8 * 1024 * 1024;
// A shell's name, as the Mac checked the table; it goes into a file's path, so it is matched first.
const SHELL = /^(?:none|form-(?:0|[1-9][0-9]{0,2})|count-[1-9][0-9]?)$/;
const TOKEN = /^[0-9a-f]{24}$/;
// A form's stand-in count: no site has that many posts, so it is never a real count.
const STAND_IN_MIN = 987654300;
const STAND_IN_MAX = 987654399;
// The attributes the words may go into, and only where one holds the token and nothing else: text a visitor reads or
// a field holds. Never an address, a style, an event handler or anything else that could make a request or run.
const WORD_ATTRIBUTES = ['value', 'placeholder', 'title', 'alt', 'aria-label'];
// Elements whose text is code, not words: the words never go into their text.
const CODE = ['script', 'style'];

function isHtml(node, name) {
  return !!node && node.nodeType === 1 && node.namespaceURI === HTML && node.localName === name;
}

// A class is a token, compared exactly (never by a selector: a quirks-mode page matches a class in any case).
function hasClass(el, name) {
  return !!el.classList && el.classList.contains(name);
}

const isNoscript = (el) => isHtml(el, 'noscript');

// The value of EL's attribute NAME of no namespace, or null when it has none.
function plainAttribute(el, name) {
  for (const a of Array.from(el.attributes)) {
    if (!a.namespaceURI && a.name === name) return a.value;
  }
  return null;
}

// Whether two elements are of one name and namespace.
const sameName = (a, b) => a.localName === b.localName && a.namespaceURI === b.namespaceURI;

// The element at PATH (element-child indexes) from ROOT, or null.
function elementAt(root, path) {
  let el = root;
  for (const at of path) {
    const kids = Array.from(el.childNodes).filter((c) => c.nodeType === 1);
    if (at >= kids.length) return null;
    el = kids[at];
  }
  return el;
}

// The nodes under ROOT in tree order (not ROOT), not going into an element SKIP says to leave whole. No recursion.
function* under(root, skip = () => false) {
  const stack = [];
  for (let i = root.childNodes.length - 1; i >= 0; i--) stack.push(root.childNodes[i]);
  while (stack.length > 0) {
    const node = stack.pop();
    yield node;
    if (node.nodeType === 1 && !skip(node)) {
      for (let i = node.childNodes.length - 1; i >= 0; i--) stack.push(node.childNodes[i]);
    }
  }
}

// The elements under ROOT, never inside a noscript (nor inside an element SKIP says to leave whole).
function* elementsUnder(root, skip = () => false) {
  for (const node of under(root, (el) => isNoscript(el) || skip(el))) {
    if (node.nodeType === 1 && !isNoscript(node)) yield node;
  }
}

// NODE imported into the page with every noscript in it taken out: what it holds would be live elements here. A
// noscript itself is nothing to import: the search stops.
function imported(node) {
  if (isNoscript(node)) throw new Error('a noscript');
  const copy = document.importNode(node, true);
  const gone = [...under(copy, isNoscript)].filter((n) => n.nodeType === 1 && isNoscript(n));
  for (const n of gone) n.remove();
  return copy;
}

// One of search's own files, by PATH (a fixed string, or one made of a checked name or a whole number), as text: from
// this origin only, never past CAP bytes.
async function read(path, cap) {
  const url = new URL(path, location.origin);
  // Same-origin mode: a redirect to another origin is a network error, never a request there (the Fetch standard).
  // No referrer: the page's address holds the words, and no request of the script's carries them.
  const response = await fetch(url.href, { mode: 'same-origin', credentials: 'same-origin', referrerPolicy: 'no-referrer' });
  // A host may redirect (a .html file to its address without one), but never out of /search/ of this origin.
  const at = new URL(response.url || url.href);
  if (at.origin !== location.origin || !at.pathname.startsWith('/search/')) throw new Error('moved');
  if (!response.ok) throw new Error('not there');
  const length = response.headers.get('content-length');
  if (length !== null && Number(length) > cap) throw new Error('too large');
  const chunks = [];
  let size = 0;
  if (response.body) {
    const reader = response.body.getReader();
    for (;;) {
      const { done, value } = await reader.read();
      if (done) break;
      size += value.byteLength;
      if (size > cap) {
        // read no more of it
        reader.cancel().catch(() => {});
        throw new Error('too large');
      }
      chunks.push(value);
    }
  }
  const bytes = new Uint8Array(size);
  let k = 0;
  for (const c of chunks) {
    bytes.set(c, k);
    k += c.byteLength;
  }
  // UTF-8, as WordPress writes; a leading byte order mark is the encoding's, as a browser takes it.
  return new TextDecoder().decode(bytes);
}

// A page of search's, read as a browser reads a page, into a document of its own (DOMParser: no script runs in it).
async function page(path) {
  return { doc: new DOMParser().parseFromString(await read(path, FILE_CAP), 'text/html'), base: new URL(path, location.origin).href };
}

// The index, in the shape the Mac checked it is in, or an error: what the script reads of it is what it needs.
function checked(ix) {
  const text = (v) => typeof v === 'string';
  const ok = !!ix && typeof ix === 'object' && !Array.isArray(ix) && ix.v === 1
    && text(ix.token) && TOKEN.test(ix.token)
    && text(ix.thousands) && ix.thousands.length <= 8
    && Number.isInteger(ix.pageSize) && ix.pageSize >= 1
    // none for 0 only, count-N at N only, as the Mac's check of the table has it
    && Array.isArray(ix.table) && ix.table.length === 200 && ix.table.every((n, i) => text(n) && SHELL.test(n)
      && (n === 'none') === (i === 0) && (!n.startsWith('count-') || n === 'count-' + i))
    && !!ix.numbers && typeof ix.numbers === 'object' && !Array.isArray(ix.numbers)
    && Array.isArray(ix.stopwords) && ix.stopwords.every(text)
    && Array.isArray(ix.posts) && ix.posts.every((p) => !!p && typeof p === 'object'
      && Number.isInteger(p.id) && p.id > 0 && Number.isInteger(p.batch) && p.batch >= 1
      && text(p.title) && text(p.excerpt) && text(p.content) && text(p.date));
  if (!ok) throw new Error('not an index');
  return ix;
}

// N written with SEP between each three digits from the right (WordPress's number_format_i18n, no decimals).
function group(n, sep) {
  const s = String(n);
  let out = '';
  for (let i = 0; i < s.length; i++) {
    if (i > 0 && (s.length - i) % 3 === 0) out += sep;
    out += s[i];
  }
  return out;
}

const isDigit = (c) => c !== undefined && c >= '0' && c <= '9';

// Whether the LEN characters of TEXT at AT are a whole number: no digit (nor a separator and a digit) on either side.
function whole(text, at, len, sep) {
  const end = at + len;
  if (isDigit(text[at - 1]) || isDigit(text[end])) return false;
  if (sep !== '') {
    if (at >= sep.length && text.startsWith(sep, at - sep.length) && isDigit(text[at - sep.length - 1])) return false;
    if (text.startsWith(sep, end) && isDigit(text[end + sep.length])) return false;
  }
  return true;
}

// TEXT with the token made the words, and (a form's shell) its stand-in number, as a whole number written grouped or
// plain, made the count written the same way. One pass: what was put in is never read again, so words that hold the
// token or the number are shown as they were typed.
function rewrite(text, swap) {
  let out = '';
  let last = 0;
  let i = 0;
  while (i < text.length) {
    let from = null;
    let to = '';
    if (text.startsWith(swap.token, i)) {
      from = swap.token;
      to = swap.words;
    } else {
      for (const [n, count] of swap.numbers) {
        if (text.startsWith(n, i) && whole(text, i, n.length, swap.sep)) {
          from = n;
          to = count;
          break;
        }
      }
    }
    if (from === null) {
      i++;
      continue;
    }
    out += text.slice(last, i) + to;
    i += from.length;
    last = i;
  }
  return out + text.slice(last);
}

// The stylesheets (of this origin) and the styles of DOC, a page of search's at BASE, in its order.
function stylesOf({ doc, base }) {
  const out = [];
  for (const el of elementsUnder(doc)) {
    if (isHtml(el, 'link')) {
      const rel = (el.getAttribute('rel') || '').toLowerCase().split(/[\t\n\f\r ]+/);
      const href = el.getAttribute('href');
      if (!rel.includes('stylesheet') || rel.includes('alternate') || href === null) continue;
      let url;
      try {
        url = new URL(href, base);
      } catch {
        continue;
      }
      if (url.origin === location.origin) out.push({ href: url.href, media: el.getAttribute('media') });
    } else if (isHtml(el, 'style')) {
      out.push({ css: el.textContent, media: el.getAttribute('media') });
    }
  }
  return out;
}

// Adds to the page's head each stylesheet and style of PAGES that it doesn't have yet. Made here, with only an address
// (or the style's text) and its media: nothing else of a file's element (an event handler on a link would run). They
// go before the head's first stylesheet or style, in their own order: a block's styles come before the theme's own
// and its global styles where WordPress prints a block theme's head, so the theme's rules keep winning as they do there.
function addStyles(pages) {
  const head = document.head;
  const anchor = [...head.childNodes].find((n) => isHtml(n, 'style') || (isHtml(n, 'link')
    && (n.getAttribute('rel') || '').toLowerCase().split(/[\t\n\f\r ]+/).includes('stylesheet'))) || null;
  const have = new Set();
  for (const el of elementsUnder(document)) {
    if (isHtml(el, 'link') && (el.getAttribute('rel') || '').toLowerCase().split(/[\t\n\f\r ]+/).includes('stylesheet')) {
      try {
        have.add('link ' + new URL(el.getAttribute('href') || '', location.href).href);
      } catch {
        // an address that can't be read is none to compare with
      }
    } else if (isHtml(el, 'style')) {
      have.add('style ' + el.textContent);
    }
  }
  for (const p of pages) {
    for (const s of stylesOf(p)) {
      const key = s.href !== undefined ? 'link ' + s.href : 'style ' + s.css;
      if (have.has(key)) continue;
      have.add(key);
      const el = document.createElement(s.href !== undefined ? 'link' : 'style');
      if (s.href !== undefined) {
        el.setAttribute('rel', 'stylesheet');
        el.setAttribute('href', s.href);
      }
      if (s.media !== null) el.setAttribute('media', s.media);
      if (s.href === undefined) el.textContent = s.css;
      if (anchor !== null) anchor.before(el);
      else head.append(el);
    }
  }
}

async function start() {
  if (location.pathname !== '/search/' && location.pathname !== '/search/index.html') return;
  // The last s, as PHP reads a query (WordPress's $_GET['s']). Matched as typed: match.js measures it first (over 1600
  // bytes, line breaks and all, it is the empty search, as WordPress's parse_query has it) and takes the line breaks out
  // after. Shown with no line breaks, as WordPress's search holds it.
  const all = new URLSearchParams(location.search).getAll('s');
  const typed = all.length > 0 ? all[all.length - 1] : '';
  const words = typed.replace(/[\r\n]/g, '');
  if (words === '') return;

  const index = checked(JSON.parse(await read('/search/index.json', INDEX_CAP)));
  const found = search(index, typed);
  const count = found.length;
  // The table names the shell for each count to 199; a count past it takes the form of 100 + its last two digits, as
  // every plural rule does.
  const name = index.table[count < 200 ? count : 100 + (count % 100)];
  const swap = { token: index.token, words, numbers: [], sep: index.thousands };
  if (name.startsWith('form-')) {
    const n = Object.prototype.hasOwnProperty.call(index.numbers, name) ? index.numbers[name] : null;
    if (!Number.isInteger(n) || n < STAND_IN_MIN || n > STAND_IN_MAX) throw new Error('no stand-in');
    swap.numbers = [[group(n, swap.sep), group(count, swap.sep)], [String(n), String(count)]];
  }

  // the region is found by comparing the page's own file, parsed afresh, and the shell; then in the live page (which the
  // theme's scripts, and WordPress's, may have changed), by region.js's locate().
  const [own, shell] = await Promise.all([page('/search/'), page('/search/shell/' + name + '.html')]);
  const slots = [];
  const region = findRegion(own.doc, shell.doc, index.token, slots);
  // The token slots outside the region (a search box in a footer or a header that holds the words in the shell): found
  // in the live page as the region is, and given the words only where the live element's attribute is still the file's
  // (empty, or not there). One that can't be found, or that a script changed, is left as it is: the theme's own part,
  // which this script never guesses at. Only the five attributes the words may go into (region.js's rule).
  const fills = [];
  for (const slot of slots) {
    if (!WORD_ATTRIBUTES.includes(slot.name)) throw new Error('not a slot');
    const el = locate(document.body, own.doc.body, slot.path);
    const was = elementAt(own.doc.body, slot.path);
    if (el !== null && was !== null && plainAttribute(el, slot.name) === plainAttribute(was, slot.name)) fills.push([el, slot.name]);
  }

  const posts = new Map(index.posts.map((p) => [p.id, p]));
  const batches = new Map();
  const batch = (n) => {
    if (!batches.has(n)) {
      const got = page('/search/batch/' + n + '.html');
      // a batch that failed is asked for again on the next press
      got.catch(() => batches.delete(n));
      batches.set(n, got);
    }
    return batches.get(n);
  };
  // The results of IDS, each its batch's marked element, imported in order; and the batches they came from.
  const resultsOf = async (ids) => {
    const wanted = [...new Set(ids.map((id) => posts.get(id).batch))];
    const pages = await Promise.all(wanted.map(batch));
    const nodes = ids.map((id) => {
      const { doc } = pages[wanted.indexOf(posts.get(id).batch)];
      for (const el of elementsUnder(doc)) {
        if (hasClass(el, MARK) && hasClass(el, MARK + '-' + id)) return imported(el);
      }
      throw new Error('a result is not in its batch');
    });
    return { nodes, pages };
  };

  const first = await resultsOf(found.slice(0, index.pageSize));
  let shown = first.nodes.length;
  // The button WordPress rendered, as more.html has it (the first element of its body), and the button in it.
  let more = null;
  let button = null;
  // more.html as read: its head holds the button's own styles (what WordPress made for its render), added as a shell's
  let morePage = null;
  if (shown < count) {
    morePage = await page('/search/more.html');
    const { doc } = morePage;
    const top = doc.body && [...doc.body.childNodes].find((c) => c.nodeType === 1);
    if (!top) throw new Error('no button');
    more = imported(top);
    button = [more, ...elementsUnder(more)].find((el) => isHtml(el, 'button'));
    if (!button) throw new Error('no button');
  }

  let fresh = null;
  let target = null;
  // The button, when it goes beside the region itself (the region is the results' list): put in with it, at the swap.
  let besideRegion = false;
  // The last result shown: each press puts the next ones right after it.
  let last = first.nodes.length > 0 ? first.nodes[first.nodes.length - 1] : null;
  if (region === null) {
    // a none shell the same as the page in its body: the body stays; any other shell always differs.
    if (name !== 'none' || count !== 0) throw new Error('no region');
    if (!isHtml(document.body, 'body')) throw new Error('no body');
  } else {
    // The region in the live page, which scripts ran on before this one (WordPress's skip link, a banner): found by
    // matching the file's elements with the page's, passing over what a script put in, and never guessed (region.js).
    target = locate(document.body, own.doc.body, region.path);
    if (target === null) throw new Error('the page is not as its file is');
    // Ids a script gave the live region or an element in it (before WordPress 7.0, core's skip link script gives the
    // page's first main the id its link points at, and that main may be the region or inside a wide one): each goes to
    // the shell's element at the same path from the region, so the link still has its target after the swap. Only where
    // the file's element at that path has none (the script's, then, not the theme's), and the shell's element there is
    // of the same name and has no id of its own. Only the id, only from the live page's own elements: never the words.
    // Set on the shell's region, which the script parsed for itself, before it is imported: the page is not touched
    // until everything is built.
    const carried = [];
    const stack = [[target, []]];
    while (stack.length > 0) {
      const [el, at] = stack.pop();
      const id = plainAttribute(el, 'id');
      // (a body that is the region keeps its own element and attributes: only its children are the shell's)
      if (id !== null && (at.length > 0 || region.path.length > 0)) {
        const was = elementAt(region.page, at);
        const to = elementAt(region.shell, at);
        if (was !== null && to !== null && sameName(was, el) && sameName(to, el)
          && plainAttribute(was, 'id') === null && plainAttribute(to, 'id') === null) {
          carried.push([to, id]);
        }
      }
      const kids = Array.from(el.childNodes).filter((c) => c.nodeType === 1);
      kids.forEach((c, i) => stack.push([c, [...at, i]]));
    }
    for (const [to, id] of carried) to.setAttribute('id', id);
    fresh = imported(region.shell);
    const marks = [];
    const texts = [];
    const elements = [fresh];
    for (const node of under(fresh, (el) => hasClass(el, MARK))) {
      if (node.nodeType === 1) {
        if (hasClass(node, MARK)) marks.push(node);
        else elements.push(node);
      } else if (node.nodeType === 3 && !CODE.includes(node.parentNode.localName)) {
        texts.push(node);
      }
    }
    // The stand-in results: none in the none shell, and in any other at least one, all of one parent (the Mac's check).
    if ((count === 0) !== (marks.length === 0) || marks.some((m) => m.parentNode !== marks[0].parentNode)) {
      throw new Error('the stand-ins are not where they should be');
    }
    for (const t of texts) {
      const data = rewrite(t.data, swap);
      if (data !== t.data) t.data = data;
    }
    for (const el of elements) {
      for (const a of Array.from(el.attributes)) {
        if (a.namespaceURI === null && WORD_ATTRIBUTES.includes(a.name) && a.value === swap.token) el.setAttribute(a.name, words);
      }
    }
    if (marks.length > 0) {
      const list = marks[0].parentNode;
      marks[0].before(...first.nodes);
      for (const m of marks) m.remove();
      // after the list when the results are its items (a div is no list item), else right after the last result.
      // A list that is the region itself has no parent yet: the button goes in beside it when it is swapped in.
      if (more && (isHtml(list, 'ul') || isHtml(list, 'ol'))) {
        if (list === fresh) besideRegion = true;
        else list.after(more);
      } else if (more) {
        last.after(more);
      }
    }
  }

  // Everything is read and made: now the page changes, in one go.
  addStyles([shell, ...first.pages, ...(morePage ? [morePage] : [])]);
  for (const [el, attribute] of fills) el.setAttribute(attribute, words);
  if (fresh !== null) {
    if (region.path.length === 0) {
      // the body is the region: its children are the shell's, the element (and its listeners) the page's
      document.body.replaceChildren(...Array.from(fresh.childNodes));
    } else {
      if (besideRegion) target.replaceWith(fresh, more);
      else target.replaceWith(fresh);
    }
  }
  // the body's class (a checked file's value, which holds no word) and the title, the words in as text.
  const bodyClass = shell.doc.body.getAttribute('class');
  if (bodyClass === null) document.body.removeAttribute('class');
  else document.body.setAttribute('class', bodyClass);
  if (shell.doc.title !== '') document.title = rewrite(shell.doc.title, swap);

  if (more) {
    let busy = false;
    button.addEventListener('click', async () => {
      if (busy) return;
      busy = true;
      try {
        const next = found.slice(shown, shown + index.pageSize);
        const got = await resultsOf(next);
        // A theme's script that took the button or the results away: nothing more is added.
        if (!more.isConnected || !last.isConnected) return;
        addStyles(got.pages);
        last.after(...got.nodes);
        last = got.nodes[got.nodes.length - 1];
        shown += next.length;
        if (shown >= count) more.remove();
      } catch {
        // the page stays as it is, the button with it: a press can try again
      } finally {
        busy = false;
      }
    });
  }
}

try {
  await start();
} catch {
  // the page is left exactly as it was
}
