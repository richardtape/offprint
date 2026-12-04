#!/usr/bin/env bash
# The script a page with a comment form loads, with the real tools, not stand-ins. Two things the hermetic suites
# can't show:
#   - the two committed scripts (plugin/offprint/pigeonhole.js and pigeonhole-loader.js) are what the sources build:
#     built again here from a clean install of exactly what the lock file pins, and compared byte for byte;
#   - what the committed script encrypts, the real age opens, with either private key and no other, and the Mac's own
#     check (lib/pigeonhole.php) takes what comes out: a comment, and a form the script sends itself, from a page
#     (tests/fixtures/fake-dom.js), at a form's size.
# It needs node, npm, age, age-keygen and php, and the network (npm ci fetches the pinned packages, each checked against
# the lock file's hash; no install script of any package is run). So it is never run in CI: run it on the Mac before
# any merge that touches pigeonhole/browser/ or the two built scripts. It touches no site, no Keychain and no host:
# everything is in a temporary folder it removes, and every private key it makes lives in a shell variable only.
#   bash tests/pigeonhole-real.sh
set -uo pipefail
cd "$(dirname "$0")/.."
SRC="$PWD"

for tool in node npm age age-keygen php; do
  command -v "$tool" > /dev/null 2>&1 || { echo "$tool isn't installed, so the real pigeonhole checks can't run."; exit 2; }
done

fail=0; passed=0
ok() { passed=$((passed + 1)); echo "ok    $1"; }
bad() { echo "FAIL  $1"; fail=1; }
check() { if [ "$2" = "$3" ]; then ok "$1"; else bad "$1 (wanted '$2', got '$3')"; fi; }

tmp="$(mktemp -d "${TMPDIR:-/tmp}/offprint-pigeonhole-real.XXXXXX")"; tmp="$(cd -P "$tmp" && pwd -P)"
trap 'rm -rf "$tmp"' EXIT

# ---- built again, from a clean install -----------------------------------------------------------------------------------
mkdir "$tmp/browser" "$tmp/out"
cp -R pigeonhole/browser/package.json pigeonhole/browser/package-lock.json pigeonhole/browser/build.sh pigeonhole/browser/src "$tmp/browser/"
if ( cd "$tmp/browser" && npm ci --ignore-scripts --no-audit --no-fund > "$tmp/npm.out" 2>&1 ); then ok "the pinned packages install, with no install script run"
else bad "npm ci failed: $(tail -n 3 "$tmp/npm.out" | tr '\n' ' ')"; fi
check "the lock file is as committed after the install" "" "$(cmp "$tmp/browser/package-lock.json" pigeonhole/browser/package-lock.json 2>&1)"
if ( cd "$tmp/browser" && ./build.sh "$tmp/out" > "$tmp/build.out" 2>&1 ); then ok "the two scripts build"
else bad "the build failed: $(tail -n 3 "$tmp/build.out" | tr '\n' ' ')"; fi
for f in pigeonhole.js pigeonhole-loader.js; do
  if cmp -s "$tmp/out/$f" "plugin/offprint/$f"; then ok "plugin/offprint/$f is, byte for byte, what the sources build"
  else bad "plugin/offprint/$f is not what the sources build: run pigeonhole/browser/build.sh, read what changed, and commit it with its new hash (tests/pigeonhole-browser.test.js)"; fi
done

# ---- what the committed script encrypts, the real age opens ----------------------------------------------------------------
new_identity() { age-keygen 2> /dev/null | grep '^AGE-SECRET-KEY-'; }
daily="$(new_identity)";    daily_pub="$(printf '%s\n' "$daily" | age-keygen -y)"
recovery="$(new_identity)"; recovery_pub="$(printf '%s\n' "$recovery" | age-keygen -y)"
stranger="$(new_identity)"

cp plugin/offprint/pigeonhole.js "$tmp/pigeonhole.mjs"
# seal OUT RECIPIENT...: a comment, built and padded by the sources and encrypted by the committed script; the posted
# body (the proof of work's nonce, then the ciphertext) in OUT.body, the ciphertext alone in OUT.age
seal() {
  local out="$1"; shift
  OUT="$out" BUILT="$tmp/pigeonhole.mjs" SRC="$SRC" node --input-type=module -e '
    import fs from "node:fs";
    const { seal } = await import(process.env.BUILT);
    const t = await import(process.env.SRC + "/pigeonhole/browser/src/transport.js");
    const { fields } = t.commentFields({ comment_post_ID: "4", comment_parent: "0", author: "Zoë", email: "zoe@example.com", url: "",
      comment: "MARKER-REAL a comment — with ünïcode & <b>markup</b>\nand a second line", offprint_hp: "" }, 42);
    const sealed = await seal(t.padded(t.envelope("comment", fields, { page: "/hello/" })), process.argv.slice(1));
    fs.writeFileSync(process.env.OUT + ".age", sealed);
    fs.writeFileSync(process.env.OUT + ".body", await t.body(sealed, 12));' "$@"
}
# opened KEY FILE: what the real age makes of FILE with KEY (on a pipe), through the Mac's own check
opened() { printf '%s\n' "$1" | age -d -i - "$2" 2> /dev/null | php "$SRC/lib/pigeonhole.php" check 2> "$tmp/why"; }

seal "$tmp/one" "$daily_pub" || bad "the committed script could not encrypt to one key"
seal "$tmp/two" "$daily_pub" "$recovery_pub" || bad "the committed script could not encrypt to two keys"
check "to one key, the ciphertext is the size the pigeonhole takes for one" 8392 "$(wc -c < "$tmp/one.age" | tr -d ' ')"
check "to two keys, the size it takes for two" 8490 "$(wc -c < "$tmp/two.age" | tr -d ' ')"
check "what is posted is 8 bytes more: the proof of work" 8498 "$(wc -c < "$tmp/two.body" | tr -d ' ')"
out="$(opened "$daily" "$tmp/one.age")"; rc=$?
check "to one key: the real age opens it, and the Mac's check takes it" 0 "$rc"
check "... the comment, whole" 1 "$(printf '%s' "$out" | grep -c 'MARKER-REAL a comment — with ünïcode & <b>markup</b>\\nand a second line')"
check "to two keys: the daily key opens it" 1 "$(opened "$daily" "$tmp/two.age" | grep -c MARKER-REAL)"
check "to two keys: the recovery key opens it" 1 "$(opened "$recovery" "$tmp/two.age" | grep -c MARKER-REAL)"
check "a key that is neither opens nothing" 0 "$(opened "$stranger" "$tmp/two.age" | grep -c MARKER-REAL)"
check "... and the recovery key doesn't open what was encrypted to the daily one alone" 0 "$(opened "$recovery" "$tmp/one.age" | grep -c MARKER-REAL)"
check "nothing readable is in what is posted" 0 "$(grep -c 'MARKER-REAL\|zoe@example.com' "$tmp/two.body")"
# ---- a form, sent by the committed script from a page ---------------------------------------------------------------------
# seal_form OUT RECIPIENT...: form 3 of the handler my-forms (as tests/fixtures/forms-standin prints it), filled in and
# sent by the committed script's submitForm, on a page of tests/fixtures/fake-dom.js; what it posted in OUT.body, the
# ciphertext alone in OUT.age
seal_form() {
  local out="$1"; shift
  OUT="$out" BUILT="$tmp/pigeonhole.mjs" SRC="$SRC" node --input-type=module -e '
    import fs from "node:fs";
    const dom = (await import(process.env.SRC + "/tests/fixtures/fake-dom.js")).default;
    const { submitForm } = await import(process.env.BUILT);
    const { h } = dom;
    const form = h("form", { method: "dialog", "data-offprint-form": "my-forms:3" },
      h("p", { id: "field_3_1" }, h("label", {}, "Name"), h("input", { name: "input_1", value: "Zoë" })),
      h("input", { type: "email", name: "input_2", value: "zoe@example.com" }),
      h("textarea", { name: "input_3" }, "MARKER-FORM a message — with ünïcode & <b>markup</b>\nand a second line"),
      h("input", { type: "checkbox", name: "input_4.1", value: "news", checked: "" }),
      h("input", { type: "checkbox", name: "input_4.2", value: "events" }),
      h("input", { type: "hidden", name: "my_forms_token", value: "SECRET-HIDDEN" }),
      h("input", { name: "offprint_hp", value: "" }),
      h("button", { type: "submit" }, "Send"));
    dom.install(dom.page(form, h("div", { hidden: "", "data-offprint-form-confirmation": "my-forms:3" })));
    const says = { required: "r", email: "e", url: "u", number: "n", long: "l", choice: "c", mismatch: "m", sending: "s", failed: "f" };
    const description = { handler: "my-forms", form: "3", contract: 1, says, confirmation: { type: "message" }, fields: [
      { name: "input_1", label: "Name", type: "line", required: true, max: 100, container: "field_3_1" },
      { name: "input_2", label: "Email", type: "email", required: true },
      { name: "input_3", label: "Message", type: "text", required: true, max: 2000 },
      { inputs: ["input_4.1", "input_4.2"], label: "Topics", type: "any-of" } ] };
    let posted = null;
    globalThis.fetch = async (url, init) => { posted = init.body; return { status: 204 }; };
    await submitForm(form, description, { path: "/_pigeonhole", recipients: process.argv.slice(1), bits: 12 }, Date.now() - 42000);
    if (!posted) throw new Error("the form posted nothing");
    fs.writeFileSync(process.env.OUT + ".body", posted);
    fs.writeFileSync(process.env.OUT + ".age", posted.slice(8));' "$@"
}
# what an opened form holds: its kind, its form, and its values' names and values, one line
holds() { php -r '$d = json_decode(stream_get_contents(STDIN), true); $f = $d["fields"] ?? []; echo ($d["kind"] ?? ""), " ", ($f["handler"] ?? ""), ":", ($f["form"] ?? ""), " ", json_encode($f["values"] ?? null, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);'; }

seal_form "$tmp/form-one" "$daily_pub" || bad "the committed script could not send a form to one key"
seal_form "$tmp/form-two" "$daily_pub" "$recovery_pub" || bad "the committed script could not send a form to two keys"
check "a form, to one key: the ciphertext is the size the pigeonhole takes for a form to one" 32968 "$(wc -c < "$tmp/form-one.age" | tr -d ' ')"
check "a form, to two keys: the size it takes for a form to two" 33066 "$(wc -c < "$tmp/form-two.age" | tr -d ' ')"
check "... and what is posted is 8 bytes more" 33074 "$(wc -c < "$tmp/form-two.body" | tr -d ' ')"
out="$(opened "$daily" "$tmp/form-one.age")"; rc=$?
check "a form, to one key: the real age opens it, and the Mac's check takes it" 0 "$rc"
check "... its described values, and only those (no hidden input of the plugin's, no unchecked box)" \
  'form my-forms:3 {"input_1":"Zoë","input_2":"zoe@example.com","input_3":"MARKER-FORM a message — with ünïcode & <b>markup</b>\nand a second line","input_4.1":"news"}' \
  "$(printf '%s' "$out" | holds)"
check "a form, to two keys: the daily key opens it, and the check takes it" "form my-forms:3" "$(opened "$daily" "$tmp/form-two.age" | holds | cut -d' ' -f1-2)"
check "a form, to two keys: the recovery key opens it, and the check takes it" "form my-forms:3" "$(opened "$recovery" "$tmp/form-two.age" | holds | cut -d' ' -f1-2)"
check "a form: a key that is neither opens nothing" 0 "$(opened "$stranger" "$tmp/form-two.age" | grep -c MARKER-FORM)"
check "a form: nothing readable is in what is posted" 0 "$(grep -c 'MARKER-FORM\|zoe@example.com\|SECRET-HIDDEN' "$tmp/form-two.body")"
check "no private key is in any file" "" "$(grep -rl 'AGE-SECRET-KEY-' "$tmp" --exclude-dir=node_modules 2> /dev/null)"

echo "$passed ok"
[ "$fail" -eq 0 ]
