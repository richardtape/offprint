// The script a page loads the first time a visitor touches its comment form, or a form a forms plugin made (loader.js
// does the loading). It takes what the form holds, encrypts it in this browser to the site owner's public keys, and
// posts it to the site's own origin. Nothing is sent anywhere else, and nothing readable leaves the page.
import { Encrypter } from "age-encryption";
import { sha256 } from "@noble/hashes/sha2.js";
import { commentFields, envelope, padded, body, send, FORM_BYTES } from "./transport.js";
import { usable, inputsOf, redirectAddress, checkFields, formFields } from "./form.js";

export const SAYS = {
  sending: "Encrypting and sending your comment…",
  sent: "Thank you. Your comment was encrypted in your browser and sent. It will appear here once the site's owner has approved it.",
  failed: "Sorry, your comment could not be sent. What you wrote is still here: please try again in a moment.",
  empty: "Please write a comment first.",
  missing: "Please fill in your name and your email address, and check that the address is right.",
  long: "Sorry, that is too long to send. Please shorten it and try again.",
};

// Encrypts BYTES to every one of RECIPIENTS (age public keys): whoever holds any one of the private keys can open it.
export async function seal(bytes, recipients) {
  const encrypter = new Encrypter();
  for (const recipient of recipients) encrypter.addRecipient(recipient);
  return encrypter.encrypt(bytes);
}

// The form's own methods, called from their prototypes where there is one (a page): a field named "querySelector" or
// "append" stands in for the form's own property of that name, and must not stand in for these.
const inForm = (form, selector) =>
  typeof Element === "function" && form instanceof Element ? Element.prototype.querySelector.call(form, selector) : form.querySelector(selector);
const addTo = (form, element) =>
  typeof Element === "function" && form instanceof Element ? Element.prototype.append.call(form, element) : form.append(element);
const field = (form, name) => inForm(form, `[name="${name}"]`);

// The line under the form that says how it went: made once, and announced to a screen reader when it changes.
function note(form, page) {
  let p = inForm(form, ".offprint-pigeonhole-status");
  if (!p) {
    p = typeof Document === "function" && page instanceof Document ? Document.prototype.createElement.call(page, "p") : page.createElement("p");
    p.className = "offprint-pigeonhole-status";
    p.setAttribute("role", "status");
    addTo(form, p);
  }
  return p;
}

// Whether a field the site asks for is filled in, and filled in as its kind asks (an email address that is one).
// WordPress marks such a field "required"; a theme's form may turn the browser's own checking off, so it is done here.
// What the visitor is told is sent must be something WordPress will take.
function fieldOk(input) {
  if (!input) return true;
  const asked = input.required === true || (input.getAttribute && input.getAttribute("aria-required") === "true");
  if (asked && String(input.value ?? "").trim() === "") return false;
  return typeof input.checkValidity === "function" ? input.checkValidity() : true;
}

// Sends what FORM holds. CONFIG is the page's own ({path, recipients, bits}); STARTED is when the visitor first
// touched the form (milliseconds). One at a time: a second press while one is being sent does nothing.
let sending = false;
export async function submit(form, config, started) {
  if (sending) return;
  const page = typeof document === "object" ? document : form.ownerDocument;
  const says = note(form, page);
  const values = {};
  const inputs = {};
  for (const name of ["comment_post_ID", "comment_parent", "author", "email", "url", "comment", "offprint_hp"]) {
    inputs[name] = field(form, name);
    values[name] = inputs[name] ? inputs[name].value : "";
  }
  const { fields, problem } = commentFields(values, (Date.now() - started) / 1000);
  if (problem) { says.textContent = problem === "empty" ? SAYS.empty : SAYS.long; return; }
  if (!fieldOk(inputs.author) || !fieldOk(inputs.email)) { says.textContent = SAYS.missing; return; }
  const plain = padded(envelope("comment", fields, { page: page.location.pathname }));
  if (!plain) { says.textContent = SAYS.long; return; }

  sending = true;
  const button = inForm(form, '[type="submit"]');
  if (button) button.disabled = true;
  says.textContent = SAYS.sending;
  try {
    const sealed = await seal(plain, config.recipients);
    // The path on the page's own origin, whatever a <base> element in the page says.
    const address = new URL(config.path, page.location.origin).href;
    if (!(await send(address, await body(sealed, config.bits, sha256)))) throw new Error("not taken");
    // Only the text goes: a name and an address are kept for a second comment.
    if (inputs.comment) inputs.comment.value = "";
    says.textContent = SAYS.sent;
  } catch {
    says.textContent = SAYS.failed;
  }
  if (button) button.disabled = false;
  sending = false;
}

// ---- a form a forms plugin made (plugin/offprint/src/Forms.php), sent as its description says ----------------------

const MARK = "data-offprint-form";
const CONFIRMATION = "data-offprint-form-confirmation";

// The page's own methods, called from their prototypes: a form's fields stand in for the form's own properties of
// their names ("elements", "hidden", "querySelectorAll"), and an image or a form named after one of the document's for
// the document's; none of them must stand in for these. So nothing here reads form.elements or form[name] either.
const call = (method, element, ...args) => Element.prototype[method].call(element, ...args);
const onPage = (method, page, ...args) => Document.prototype[method].call(page, ...args);

// The form's own controls, by name, each name to its elements in the page's order: the form's descendants only, and
// only what holds a value (a button's name and value are not one).
function controls(form) {
  const named = new Map();
  for (const element of call("querySelectorAll", form, "input[name], select[name], textarea[name]")) {
    const name = call("getAttribute", element, "name");
    if (!named.has(name)) named.set(name, []);
    named.get(name).push(element);
  }
  return named;
}

// Whether an element is shown: the forms plugin hides a field its conditional logic leaves out, and such a field is not
// checked or sent (checkFields: by its container when it has one). A browser older than checkVisibility gives a shown
// element at least one box.
const shown = (element) =>
  typeof Element.prototype.checkVisibility === "function" ? call("checkVisibility", element) : call("getClientRects", element).length > 0;

// What the form holds under one name (ELEMENTS, the controls of that name), as checkFields reads it: for a set of radio
// buttons, the value of the one checked ("" for none); for a checkbox, its value and whether it is checked; else the
// value of the first. Shown when any of them is.
function reading(elements) {
  if (!elements) return null;
  const visible = elements.some(shown);
  if (elements.some((e) => e.type === "radio")) {
    const on = elements.find((e) => e.type === "radio" && e.checked);
    return { value: on ? on.value : "", checked: null, shown: visible };
  }
  if (elements.every((e) => e.type === "checkbox")) {
    const on = elements.find((e) => e.checked);
    return { value: (on || elements[0]).value, checked: Boolean(on), shown: visible };
  }
  return { value: elements[0].value, checked: null, shown: visible };
}

// The element of the form's own whose id is ID (a container's, matched as an id already): compared here, not looked up
// by the page, so that a second copy of the form on the page finds its own.
function byId(form, id) {
  for (const element of call("querySelectorAll", form, "[id]")) if (call("getAttribute", element, "id") === id) return element;
  return null;
}

// What the form shows once it is sent, which the page carries hidden beside it: the first element marked with the
// form's name after the form (a second copy of the form has its own after it), else the first anywhere. Found by
// comparing the mark's value here, never by putting it in a selector.
function confirmationOf(form, page) {
  const name = call("getAttribute", form, MARK);
  let after = false;
  let first = null;
  for (const element of onPage("querySelectorAll", page, `form[${MARK}], [${CONFIRMATION}]`)) {
    if (element === form) after = true;
    else if (call("getAttribute", element, CONFIRMATION) === name) {
      if (after) return element;
      first ||= element;
    }
  }
  return first;
}

// Sets an attribute, and notes in UNDO how to put it back as it was.
function setNoted(element, name, value, undo) {
  const before = call("getAttribute", element, name);
  call("setAttribute", element, name, value);
  undo.push(() => (before === null ? call("removeAttribute", element, name) : call("setAttribute", element, name, before)));
}

// Says each problem beside its field, in the forms plugin's own words and with its marks, so its own styles apply: in
// the field's container (after its first label or legend, or at its end) when the description names one, else after
// the field's last input. Each input of the field is marked invalid and described by its message; the first is focused.
let messages = 0;
function sayProblems(form, page, description, problems, named, undo) {
  let first = null;
  for (const { field, says } of problems) {
    const container = field.container ? byId(form, field.container) : null;
    // the field's inputs: every one in a container (which was shown, or there would be no problem), else those shown
    const inputs = inputsOf(field).flatMap((name) => named.get(name) || []);
    const elements = container ? inputs : inputs.filter(shown);
    const message = onPage("createElement", page, "div");
    call("setAttribute", message, "id", `offprint-form-message-${++messages}`);
    // a mark is 1 to 4 class names, one space apart (usable() has matched it): the message is given all of them
    if (description.marks) call("setAttribute", message, "class", description.marks.message);
    message.textContent = description.says[says];
    if (container) {
      const label = field.message_at === "after-label" ? call("querySelector", container, "label, legend") : null;
      if (label) call("after", label, message);
      else call("append", container, message);
      // the container is given each of field_error's class names it doesn't have, and the next press takes away only
      // those: one the forms plugin printed (its own error class, on a field it checked) stays
      for (const mark of description.marks ? description.marks.field_error.split(" ") : []) {
        if (!container.classList.contains(mark)) {
          container.classList.add(mark);
          undo.push(() => container.classList.remove(mark));
        }
      }
    } else {
      call("after", elements[elements.length - 1], message);
    }
    undo.push(() => call("remove", message));
    for (const element of elements) {
      const by = call("getAttribute", element, "aria-describedby");
      setNoted(element, "aria-invalid", "true", undo);
      setNoted(element, "aria-describedby", by ? `${by} ${message.id}` : message.id, undo);
    }
    first ||= elements[0];
  }
  if (first) first.focus();
}

// The page's pigeonhole block, as the script sends to it: one path of the site's own (as lib/config.php takes one), and
// so never another origin, keys, and a proof of work it can make.
const pigeonhole = (config) =>
  config !== null && typeof config === "object" && typeof config.path === "string" && /^\/[a-z0-9_-]{1,40}$/.test(config.path)
  && Array.isArray(config.recipients) && Number.isInteger(config.bits) && config.bits >= 0 && config.bits <= 32;

// Sends what FORM holds, as DESCRIPTION (the page's JSON for it, as it came) says. CONFIG is the page's pigeonhole
// block; STARTED is when the visitor first touched the form (milliseconds). One form at a time: a second press, of this
// form or another, while one is being sent does nothing, so no form's values can go under another's description. And a
// form once taken is never sent again: a redirect leaves it on the page until the browser has gone. What the last press
// put on the form (its messages and marks) is taken away first.
const pressed = new WeakMap();
const sentForms = new WeakSet();
let sendingForm = false;
export async function submitForm(form, description, config, started) {
  if (sendingForm || sentForms.has(form)) return;
  const page = typeof document === "object" ? document : form.ownerDocument;
  for (const undo of (pressed.get(form) || []).reverse()) undo();
  const undo = [];
  pressed.set(form, undo);
  const before = inForm(form, ".offprint-pigeonhole-status");
  if (before) before.textContent = "";
  const failed = () => {
    const words = description && description.says && description.says.failed;
    if (typeof words === "string") note(form, page).textContent = words;
  };
  if (!usable(description) || !pigeonhole(config)) return failed();
  const says = description.says;

  // What is shown once it is sent is settled before anything is sent: a visitor is never told "sent" by a page that
  // then takes them to another site, or shows nothing at all.
  const origin = page.location.origin;
  const to = description.confirmation.type === "redirect" ? redirectAddress(description.confirmation.to, origin) : "";
  const confirmation = to ? null : description.confirmation.type === "message" ? confirmationOf(form, page) : null;
  if (!to && !confirmation) return failed();

  const named = controls(form);
  const container = (id) => {
    const element = byId(form, id);
    return element ? shown(element) : null;
  };
  const { values, problems } = checkFields(description, (name) => reading(named.get(name)), container);
  if (problems.length > 0) return sayProblems(form, page, description, problems, named, undo);
  const hp = named.get("offprint_hp");
  const fields = formFields(description, values, hp ? hp[0].value : "", (Date.now() - started) / 1000);
  const plain = padded(envelope("form", fields, { page: page.location.pathname }), FORM_BYTES);
  if (!plain) { note(form, page).textContent = says.long; return; }

  sendingForm = true;
  const button = inForm(form, '[type="submit"]');
  if (button) button.disabled = true;
  const line = note(form, page);
  line.textContent = says.sending;
  let taken = false;
  try {
    const sealed = await seal(plain, config.recipients);
    taken = await send(new URL(config.path, origin).href, await body(sealed, config.bits, sha256));
  } catch {
    taken = false;
  }
  if (button) button.disabled = false;
  sendingForm = false;
  // Not taken: the form stays as it was typed, and says so.
  if (!taken) { line.textContent = says.failed; return; }
  sentForms.add(form);
  line.textContent = "";
  if (to) { page.location.assign(to); return; }
  call("setAttribute", form, "hidden", "");
  call("removeAttribute", confirmation, "hidden");
  call("setAttribute", confirmation, "tabindex", "-1");
  confirmation.focus();
}
