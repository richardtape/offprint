// The small script every page with a comment form, or a form a forms plugin made, loads. It does nothing until a
// visitor touches a form; then it loads the script that encrypts and sends (pigeonhole.js, beside this file), once. A
// reader who never writes pays for this file and no more. The page says where it all goes and to whose keys, in a JSON
// block of its own, and describes each form a forms plugin made in a block of that form's (Form_Description.php).
//
// No form can post by itself (its method is "dialog", which a browser does nothing with outside a dialog), so a
// visitor for whom this script never ran sends nothing. The page is found with the document's own methods, called from
// its prototype: an element a post's author named "forms" or "querySelector" stands in for the document's own property
// of that name, and must not stand in for these; and a form's own, for the same reason (a field named "append").
const find = (selector) => Document.prototype.querySelector.call(document, selector);
const findAll = (selector) => Document.prototype.querySelectorAll.call(document, selector);
const on = (target, type, handler, capture) => EventTarget.prototype.addEventListener.call(target, type, handler, capture === true);
const block = find('script#offprint-pigeonhole[type="application/json"]');
let config = null;
try { config = block ? JSON.parse(block.textContent) : null; } catch { config = null; }
const ready = config && typeof config.path === "string";

let script = null;
const load = () => script || (script = import("./pigeonhole.js"));

// The line a form says how it went in, made once; for a screen reader, announced when it changes.
const say = (form, words) => {
  let says = Element.prototype.querySelector.call(form, ".offprint-pigeonhole-status");
  if (!says) {
    says = Document.prototype.createElement.call(document, "p");
    says.className = "offprint-pigeonhole-status";
    says.setAttribute("role", "status");
    Element.prototype.append.call(form, says);
  }
  says.textContent = words;
};

const form = ready ? find("form[data-offprint-pigeonhole]") : null;
if (form) {
  let started = 0;
  const touch = () => {
    if (!started) started = Date.now();
    return load();
  };
  on(form, "focusin", touch);
  on(form, "pointerdown", touch);
  on(form, "submit", (event) => {
    event.preventDefault();
    touch().then(
      (module) => module.submit(form, config, started),
      () => {
        script = null;
        say(form, "Sorry, your comment could not be sent. What you wrote is still here: please try again in a moment.");
      },
    );
  });
}

// A form a forms plugin made carries the mark with its name, HANDLER:FORM, and so does the block that describes it: a
// form is told from a block by its element. A name is compared here, never put in a selector. A name with two blocks
// has neither: which one is the form's can't be told (bin/check-site refuses such a page).
const MARK = "data-offprint-form";
const attribute = (element, name) => Element.prototype.getAttribute.call(element, name);
const described = new Map();
for (const each of findAll(`script.offprint-form[type="application/json"][${MARK}]`)) {
  let description = null;
  try { description = JSON.parse(each.textContent); } catch { description = null; }
  const name = attribute(each, MARK);
  described.set(name, described.has(name) || description === null || typeof description !== "object" ? null : description);
}

// Each marked form that has a description is wired: a touch loads the script, and notes when it was first touched.
// One without is left alone: nothing is loaded for it, and it sends nothing.
const wired = new Map();
for (const each of ready ? findAll(`form[${MARK}]`) : []) {
  const description = described.get(attribute(each, MARK));
  if (!description) continue;
  const state = { description, started: 0 };
  const touch = () => {
    if (!state.started) state.started = Date.now();
    return load();
  };
  wired.set(each, { state, touch });
  on(each, "focusin", touch);
  on(each, "pointerdown", touch);
}

// Every marked form's submit is stopped here, on the document, in the capture phase: before any listener on the form
// sees it. A forms plugin's own script listens on its form, and would cancel the event and submit the form itself;
// nothing would leave the browser (its method is "dialog"), but nothing would be sent either. Stopped first, whether the
// form is wired or not; only then is a wired one sent, as its own description says. If the script can't be loaded, or
// sending fails in it, the form says so in its own words.
on(document, "submit", (event) => {
  const target = event.target;
  if (!(target instanceof Element) || !Element.prototype.matches.call(target, `form[${MARK}]`)) return;
  event.preventDefault();
  event.stopPropagation();
  const each = wired.get(target);
  if (!each) return;
  each.touch()
    .then((module) => module.submitForm(target, each.state.description, config, each.state.started))
    .catch(() => {
      script = null;
      const words = each.state.description.says && each.state.description.says.failed;
      if (typeof words === "string") say(target, words);
    });
}, true);
