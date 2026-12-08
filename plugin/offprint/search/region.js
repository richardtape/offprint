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

/**
 * The elements from BODY down PATH (element children only), body first; null when the path leads nowhere. What the
 * search script follows in the live page, and checks name by name against the page's own file.
 */
export function follow(body, path) {
  const out = [body];
  let el = body;
  for (const i of path) {
    let k = -1;
    let next = null;
    for (let j = 0; j < el.childNodes.length; j++) {
      const c = el.childNodes[j];
      if (c.nodeType === 1 && ++k === i) {
        next = c;
        break;
      }
    }
    if (next === null) return null;
    out.push(next);
    el = next;
  }
  return out;
}
