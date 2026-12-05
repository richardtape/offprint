// A form a forms plugin made, as the page's script reads it: its description (the plugin's integration wrote it, and
// the page carries it as JSON: plugin/offprint/src/Form_Description.php), what a visitor typed checked against it, and
// the fields of the submission. No page and no encryption in here, so all of it runs in a test.
//
// Checking here is a courtesy to a visitor, said in the forms plugin's own words before anything is sent; it is never a
// defence: the forms plugin checks every value again when the owner collects. And the description is data from the
// page: nothing in it is used to find anything on the page until it has matched its pattern here.
import { oneLine, manyLines, count, hidden } from "./transport.js";

const HANDLER = /^[a-z0-9-]{1,40}$/;
const FORM = /^[A-Za-z0-9_-]{1,40}$/;
// An input's name, as a value's name in the envelope (lib/pigeonhole.php): the name it is sent under.
const NAME = /^[A-Za-z0-9_.-]{1,80}$/;
// The id of a field's container, and the class names of a mark: each is looked for, or added, as it is and no more.
const ID = /^[A-Za-z][A-Za-z0-9_:.-]{0,80}$/;
// A mark is 1 to 4 class names, one space apart and nothing else (a forms plugin's theme may style a message only when
// it has two): as Form_Description.php holds it, so main.js splits it on the one space and adds each name as it is.
const MARK = /^[A-Za-z_][A-Za-z0-9_-]{0,60}( [A-Za-z_][A-Za-z0-9_-]{0,60}){0,3}$/;
const TYPES = ["line", "text", "email", "url", "tel", "number", "one-of", "any-of", "check", "same-as"];
// The words a description has for each problem, for sending, and for a send that failed.
const SAYS = ["required", "email", "url", "number", "long", "choice", "mismatch", "sending", "failed"];
// As many values as a submission may hold (lib/pigeonhole.php).
const MOST_NAMES = 200;

const own = (object, key) => Object.hasOwn(object, key);
const isObject = (value) => value !== null && typeof value === "object" && !Array.isArray(value);
const matches = (pattern, value) => typeof value === "string" && pattern.test(value);

// The names a field is read and sent under: its one name, or its several inputs. Null for anything else.
export function inputsOf(field) {
  if (own(field, "inputs")) {
    return !own(field, "name") && Array.isArray(field.inputs) && field.inputs.length > 0 ? field.inputs : null;
  }
  return [field.name];
}

// Whether DESCRIPTION is one the script can use: an object of contract 1, its form named, each field of a type it
// knows with names that are names, its container an id and its marks 1 to 4 class names each, the words for every
// problem, and a confirmation it can show. A choice of several is made of its inputs: the script sends one string a name, so one name
// for several choices would send only one of them (options are a choice of one's). Form_Description.php holds it to all of this and more, and bin/check-site holds the page to
// that; a description that is anything else here is not used at all, and the form is not sent.
export function usable(description) {
  const d = description;
  if (!isObject(d) || d.contract !== 1 || !matches(HANDLER, d.handler) || !matches(FORM, d.form)) return false;
  if (!Array.isArray(d.fields) || d.fields.length < 1 || d.fields.length > MOST_NAMES) return false;
  let names = 0;
  for (const field of d.fields) {
    if (!isObject(field) || !TYPES.includes(field.type)) return false;
    const inputs = inputsOf(field);
    if (!inputs || !inputs.every((name) => matches(NAME, name))) return false;
    if (field.type === "any-of" && own(field, "name")) return false;
    names += inputs.length;
    if (own(field, "container") && !matches(ID, field.container)) return false;
    if (own(field, "options") && !(field.type === "one-of" && Array.isArray(field.options) && field.options.every((o) => typeof o === "string"))) return false;
    if (["min", "max"].some((key) => own(field, key) && !Number.isFinite(field[key]))) return false;
  }
  if (names > MOST_NAMES) return false;
  if (!isObject(d.says) || !SAYS.every((key) => typeof d.says[key] === "string")) return false;
  if (own(d, "marks") && !(isObject(d.marks) && matches(MARK, d.marks.field_error) && matches(MARK, d.marks.message))) return false;
  const c = d.confirmation;
  return isObject(c) && (c.type === "message" || (c.type === "redirect" && typeof c.to === "string"));
}

// Where a redirect confirmation takes the visitor: TO, a path, as a whole address on ORIGIN (the page's own); "" when
// it is not one. A path is one slash and then no second (//host is another site's) and no backslash anywhere, as
// Form_Description.php holds it (a browser reads /\host as //host); and what the browser's own parser makes of it must
// still be on ORIGIN (it drops a tab or a line end, so "/\t/host" is //host too), or the visitor is not sent anywhere,
// and nor is the form.
export function redirectAddress(to, origin) {
  if (typeof to !== "string" || !/^\/(?!\/)/.test(to) || to.includes("\\")) return "";
  try {
    const address = new URL(to, origin);
    return address.origin === origin ? address.href : "";
  } catch {
    return "";
  }
}

// A value of many lines: as a comment's text, and, as lib/pigeonhole.php holds a form's value, none of the characters
// that end a line or turn the direction of the text around it (the Mac's check would refuse the whole submission after
// the visitor was told it was sent): a line or paragraph separator becomes a line end, the others a space each.
const lines = (value) => manyLines(String(value ?? "").replace(/[\u{2028}\u{2029}]/gu, "\n").replace(/[\u{202A}-\u{202E}\u{2066}-\u{2069}]/gu, " "));

// An email address as a person types one: no space, one @, and a domain of names with dots between.
const EMAIL = /^[^\s@]+@[^\s@.]+(\.[^\s@.]+)+$/u;
// A number as a person types one: digits, perhaps a sign and a decimal point; nothing a form would read otherwise.
const NUMBER = /^[-+]?(\d+(\.\d*)?|\.\d+)$/;

// A whole address, of the web: http or https, and a host.
function webAddress(text) {
  try {
    const address = new URL(text);
    return (address.protocol === "http:" || address.protocol === "https:") && address.hostname !== "";
  } catch {
    return false;
  }
}

// What is wrong with VALUE (not empty) as FIELD asks, as one of the says keys; "" when nothing is.
function wrong(field, value) {
  switch (field.type) {
    case "email": if (!EMAIL.test(value)) return "email"; break;
    case "url": if (!webAddress(value)) return "url"; break;
    case "number": {
      const n = Number(value);
      return !NUMBER.test(value) || (own(field, "min") && n < field.min) || (own(field, "max") && n > field.max) ? "number" : "";
    }
  }
  // a text's max counts characters, as Form_Description.php says, not JavaScript's halves of one
  if (own(field, "max") && [...value].length > field.max) return "long";
  if (own(field, "options") && !field.options.includes(value)) return "choice";
  return "";
}

// What the visitor typed, checked against DESCRIPTION (usable). READ(name) gives what the form holds under a name:
// { value, checked (true or false for a checkbox, else null), shown }, or null when the form has no element of that
// name; it is asked of the described names only, so nothing else the form holds (a forms plugin's own hidden inputs)
// is ever read, let alone sent. CONTAINER(id) says whether the form's element of that id is shown (true or false), or
// null when the form has none. VALUES is name to text, cleaned as the transport cleans (a text field's many lines,
// every other one line), for each described input of a shown field that has something (a checkbox only when checked).
// PROBLEMS is each field that fails, with the key of its words, in the description's order.
//
// A field that is not shown (the forms plugin's conditional logic hid it) is neither checked nor sent. What that logic
// hides is a field's container, so a field with one is shown when its container is, whatever its inputs' own boxes
// say: a checkbox styled away behind its label is ticked by the visitor all the same. A field with no container (or
// one the form doesn't have) is shown when any of its inputs is.
//
// VALUES has no prototype: a name is a name, and one such as __proto__ is kept and sent like any other.
export function checkFields(description, read, container = () => null) {
  const values = Object.create(null);
  const problems = [];
  for (const field of description.fields) {
    const shown = own(field, "container") ? container(field.container) : null;
    if (shown === false) continue;
    const got = [];
    for (const name of inputsOf(field)) {
      const r = read(name);
      if (!r || (shown === null && !r.shown)) continue;
      const value = r.checked === false ? "" : field.type === "text" ? lines(r.value) : oneLine(r.value);
      got.push(value);
      if (value !== "") values[name] = value;
    }
    if (got.length === 0) continue;
    const filled = got.filter((v) => v !== "");
    let says = "";
    if (filled.length === 0) says = field.required === true ? "required" : "";
    else if (field.type === "same-as") says = got.length === 2 && got[0] !== got[1] ? "mismatch" : "";
    else for (const value of filled) says ||= wrong(field, value);
    if (says) problems.push({ field, says });
  }
  return { values, problems };
}

// The fields of a form's submission (the envelope's, lib/pigeonhole.php's order): which form, the field no person
// sees, the seconds since the form was first touched, and the values (copied to an object with no prototype, as
// checkFields makes them, so no name is lost on the way).
export function formFields(description, values, hp, elapsedSeconds) {
  const sent = Object.assign(Object.create(null), values);
  return { handler: description.handler, form: description.form, hp: hidden(hp), elapsed: count(Math.floor(elapsedSeconds)), values: sent };
}
