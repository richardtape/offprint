// The region of a search page's version: the part of the page that differs from the empty search page, which the
// search script swaps. One rule, lib/search.php's offprint_search_region, which the Mac judges every shell by before it
// is published; this is the same rule, tested on the same fixtures (tests/fixtures/search/, tests/search-browser.test.js)
// and against lib/search.php itself on pages changed at random. No markup is read here: the browser's parser built
// both trees, and this compares them. No dependency, no network.
//
// The rule: compare the page's and the shell's body, ignoring its own attributes (and html's, and the head: WordPress's
// body class differs between "no results" and "results" on every shell). Two nodes are equal when they are the same
// kind; text and comments by their data; elements by namespace and local name, the same attributes (by namespace and
// qualified name) with the same values (order ignored) and equal child node lists. Starting at body: when every child
// pair is equal there is no difference, so no region. Else, when both child lists are as long, exactly one pair
// differs, and that pair is two elements of the same name and attributes, descend into it and repeat; otherwise the
// element now at is the region. Its path is its element-child indexes (elements only) from body, the same in both
// pages by construction. A template's content is out of childNodes, here as in PHP, so it is never compared.
//
// And locate(): where the search script finds that region in the live page, which scripts have changed since the
// file was parsed (passing over what they put in, never guessing). That part is the script's alone: the Mac judges the
// files.

const HTML = 'http://www.w3.org/1999/xhtml';

/** Whether NODE is an HTML body element (a frameset is none: it has no region). */
function isBody(node) {
  return !!node && node.nodeType === 1 && node.namespaceURI === HTML && node.localName === 'body';
}

/** An element's attributes as 'namespace|qualified name' => value. */
function attrs(el) {
  const out = new Map();
  const list = el.attributes;
  for (let i = 0; i < list.length; i++) {
    const a = list[i];
    out.set((a.namespaceURI || '') + '|' + a.name, a.value);
  }
  return out;
}

/** Whether two elements are of one name (and namespace) with the same attributes, in any order. */
export function sameShell(a, b) {
  if (a.localName !== b.localName || a.namespaceURI !== b.namespaceURI) return false;
  const x = attrs(a);
  const y = attrs(b);
  if (x.size !== y.size) return false;
  for (const [k, v] of x) {
    if (!y.has(k) || y.get(k) !== v) return false;
  }
  return true;
}

/** Whether two nodes are equal by the rule. No recursion (a page can nest deeply): a stack of pairs. */
function equal(a, b) {
  const stack = [[a, b]];
  while (stack.length > 0) {
    const [x, y] = stack.pop();
    if (x.nodeType !== y.nodeType) return false;
    if (x.nodeType === 1) {
      if (!sameShell(x, y) || x.childNodes.length !== y.childNodes.length) return false;
      for (let i = 0; i < x.childNodes.length; i++) stack.push([x.childNodes[i], y.childNodes[i]]);
    } else if (typeof x.data === 'string') {
      // text, comments (and CDATA and processing instructions, which an HTML page's body never holds): their data
      if (x.data !== y.data) return false;
    } else if (x.nodeName !== y.nodeName || x.nodeValue !== y.nodeValue) {
      return false;
    }
  }
  return true;
}

/** The index among PARENT's element children of the child at node position AT. */
function elementIndex(parent, at) {
  let k = 0;
  for (let i = 0; i < at; i++) {
    if (parent.childNodes[i].nodeType === 1) k++;
  }
  return k;
}

/**
 * The region of SHELL against PAGE (two documents): {path, page, shell}, the path and the element at it in each, or
 * null when the bodies are equal (or either has none).
 */
export function findRegion(page, shell) {
  let a = page.body;
  let b = shell.body;
  if (!isBody(a) || !isBody(b)) return null;
  const path = [];
  let first = true;
  for (;;) {
    const n = a.childNodes.length;
    if (n === b.childNodes.length) {
      const differ = [];
      for (let i = 0; i < n && differ.length < 2; i++) {
        if (!equal(a.childNodes[i], b.childNodes[i])) differ.push(i);
      }
      if (differ.length === 0) {
        // Equal children: at the body there is no difference; below it can't happen (it was descended into because
        // it differed), and if it did, there is nothing to swap but it.
        return first ? null : { path, page: a, shell: b };
      }
      if (differ.length === 1) {
        const x = a.childNodes[differ[0]];
        const y = b.childNodes[differ[0]];
        if (x.nodeType === 1 && y.nodeType === 1 && sameShell(x, y)) {
          path.push(elementIndex(a, differ[0]));
          a = x;
          b = y;
          first = false;
          continue;
        }
      }
    }
    return { path, page: a, shell: b };
  }
}

/** Whether two elements are of one name (and namespace), whatever their attributes. */
function sameName(a, b) {
  return a.localName === b.localName && a.namespaceURI === b.namespaceURI;
}

/** PARENT's element children. */
function elementChildren(parent) {
  const out = [];
  for (let i = 0; i < parent.childNodes.length; i++) {
    if (parent.childNodes[i].nodeType === 1) out.push(parent.childNodes[i]);
  }
  return out;
}

/**
 * The live page's element for the region at PATH in the page's own file (FILE, its body; LIVE, the live page's body),
 * or null when it can't be told which it is. What the search script swaps.
 *
 * The live page is the file as a browser built it, then changed by scripts before this one ran: WordPress's own before
 * 7.0 puts a skip link into the body right before a block theme's wrapper (wp-includes/theme-templates.php), a cookie
 * banner or a notice goes in anywhere, and a script adds a class to an element on the way (a menu that opens, a
 * scroll-reveal library). So the path is not followed by counting all elements. At each level, the file's child on the
 * path is found among the live children by its name (and namespace):
 *   - when the live children hold as many elements of that name as the file's, the two are paired by their order among
 *     elements of that name, whatever their attributes (nothing of that name was put in or taken away; a script may
 *     have changed the attributes of any of them);
 *   - when the live children hold more of that name (a script put one in), by their order among elements of that name
 *     and the file child's attributes exactly, and only when the live children hold exactly as many of those as the
 *     file's: one put in with the same attributes, or one of the file's changed as well, and which is the page's can't
 *     be told;
 *   - anything else (fewer of that name: one was taken away) is no answer.
 * And the region itself must have the file's name and namespace, and every attribute the file gives it, with the file's
 * value: a script may have added one (WordPress's skip link script, before 7.0, gives the page's first main an id when
 * it has none), but not changed or taken one away. Anything else, null: the page is left as it is. Never a guess.
 *
 * Only how the region is found in the live page: what the region is, the Mac checked (lib/search.php), and this script
 * found again between the file and the shell (findRegion()).
 */
export function locate(live, file, path) {
  if (!isBody(live) || !isBody(file)) return null;
  let a = live;
  let b = file;
  for (const at of path) {
    const fileKids = elementChildren(b);
    const liveKids = elementChildren(a);
    if (at >= fileKids.length) return null;
    const f = fileKids[at];
    const named = (list) => list.filter((el) => sameName(el, f));
    const exact = (list) => list.filter((el) => sameShell(el, f));
    const fileNamed = named(fileKids);
    const liveNamed = named(liveKids);
    let next = null;
    if (liveNamed.length === fileNamed.length) {
      next = liveNamed[fileNamed.indexOf(f)];
    } else if (liveNamed.length > fileNamed.length) {
      const fileExact = exact(fileKids);
      const liveExact = exact(liveKids);
      if (liveExact.length === fileExact.length) next = liveExact[fileExact.indexOf(f)];
    }
    if (!next) return null;
    a = next;
    b = f;
  }
  // The region itself, as the file has it (the body's own attributes are no part of the rule: the script sets its class).
  if (path.length > 0 && !(sameName(a, b) && keeps(a, b))) return null;
  return a;
}

/** Whether element A has every attribute B has, with B's value (and maybe more). */
function keeps(a, b) {
  const x = attrs(a);
  for (const [k, v] of attrs(b)) {
    if (!x.has(k) || x.get(k) !== v) return false;
  }
  return true;
}
