# Offprint

For coding agents working in this repo. `README.md` says what Offprint is and what is built (briefly: the steps, the
reference and the security table are in `docs/`); this says how to work on it.

New to the project? Read `docs/orientation.md` before your first change: what the tool is for, how a publish and the
export work, where a new feature goes, what is decided but not built, and what has gone wrong before. This file is
the rules; that one is why they are the rules.

## Layout

```
bin/offprint                  the one entry point (see `bin/offprint help`); runs the script of the same job
bin/new                       makes a new site folder outside every site and repo: site.json (addresses and ports no other
                              site on the Mac uses), .gitignore, the first commit
bin/publish                   export, check, back up (the database dump, encrypted with age to site.json's backup
                              recipients, as backup/db.sql.age), commit, push, then the adapter's deploy, and wait for
                              the live site; before the export, wp offprint search-probe into var/export/.probe, moved
                              to var/search-probe and read there with lib/search.php, decides search on or off (off:
                              a warning, with the reason), which the export (--search=) and bin/check-site are told
bin/backup                    offprint backup verify (the committed backup opens with the owner's key, and is a whole
                              dump) and restore (the local database replaced from it or from a dump file, the one
                              before kept encrypted in var/before-restore/)
bin/collect                   offprint collect: fetches what a site's pigeonhole holds into the spool (lib/pigeonhole.sh),
                              and takes what waits there (comments and forms, each encrypted in a visitor's browser)
                              into WordPress: opened with the daily key, checked, sorted, handed over, held; each kind
                              held to its own answers (a form's: imported hold, spam or problem, already, refused,
                              unhandled, which leaves it in the spool; anything else is no answer); --fetch-only
                              (what the agent runs) fetches and opens nothing, and --notify tells the owner the counts
                              (lib/notify.sh); the spool is under OFFPRINT_HOME, never in the site folder
bin/pigeonhole                offprint pigeonhole keys (the daily key and the pull key, made in the login Keychain),
                              print-server (what the owner runs on the web server and on the store's machine: printed,
                              never run) and doctor (the whole path, with a test submission)
bin/publish-agent             what launchd runs when WordPress asks for a publish; takes var/inbox/publish-request;
                              on every start it also fetches comments (bin/collect --fetch-only), and it takes
                              var/inbox/collect-request (WordPress's "Check for comments and forms") and runs
                              bin/collect
bin/check-live-page.php       for the publish's look at the live site: a live page runs the scripts the published page
                              runs, and no others (each page read as a browser that runs scripts builds it, and the
                              scripts a template holds counted)
bin/check-site                the export checks; bin/check-site-addresses.php does the link, image, form and feed checks,
                              bin/check-site-pigeonhole.php the comment-form ones (a page's block is site.json's, the
                              two scripts are the tool's own) and a forms plugin's form's (held to the comment form's
                              rules, its description to the tool's own Form_Description.php); both read each page as
                              lib/html.php does, and on a site with a pigeonhole the second reads a file a browser
                              reads as XML with the XML parser too; bin/check-site-search.php the search ones, told on
                              or off (CHECK_SITE_SEARCH; untold, search/index.html decides): with on, every file the
                              index names is there and nothing else in search/, the index's shape, the search page's
                              versions read as the probe's are, each batch holding each of its posts' results once and
                              no other mark, and each part the script inserts (a version's region, a result, the
                              button) free of what may not be inserted, in both readings, and the button's head holding
                              only its styles (stylesheets of the site, styles); with off, no search/ and
                              nothing sent to /search/; either way the four scripts the tool's own, loaded only by
                              search's pages (main.js) and the home page (forward.js), no form still sending s to the
                              home page with search on, and a warning for an index over 2,000,000 bytes compressed
bin/setup-wp                  makes a site's local WordPress (certificate, containers, install, options); on a WordPress it
                              installs, deletes the untouched Sample Page; on any run, commits the tool's own plugin/
                              (never the copy WordPress can write) when HEAD doesn't have it
bin/wp                        WP-CLI inside the site's container
lib/config.php                validates site.json (its backup, pigeonhole and adapter blocks too), prints KEY<TAB>value
                              lines or errors (exit 2)
lib/html.php                  a page read as a browser builds it, by PHP 8.4's own HTML parser (Dom\HTMLDocument), as
                              one that runs scripts and as one that doesn't; what a finished tree can't show, found by
                              parsing again with markers (they locate, the parser decides); a file read as XML; what
                              the two check-site scripts and check-live-page.php read a page with
lib/search.php                the Mac's reading of search's files before they are trusted: the region of a search
                              page's version (what differs from the empty page, by one rule region.js shares), the
                              marked results, whether a probe folder can be read (and why not, in words for the owner),
                              the index's shape, and what a part the script inserts may not hold; no WordPress function
lib/notify.sh                 how the owner is told what a fetch brought: a fixed list of channels (macos, the one),
                              each handed the site's name and two counts (comments, forms) and nothing else
lib/pigeonhole.php            one opened submission checked (exact size, keys, types, lengths, its time), and sorted
                              (hold or spam): a comment (or canary) of 8192 bytes, or a form of 32768, each kind at its
                              own size; no WordPress function, and a reason never repeats what was sent
lib/pigeonhole.sh             a site's pigeonhole on the Mac: its folders and lock, and the fetch (ssh through the web
                              server to the store, both host keys pinned, the pull key from the Keychain to a run's
                              own ssh-agent on a pipe; each file checked against its name before it is kept)
lib/pigeonhole-keys.php       makes the pull key (Ed25519, in OpenSSH's format, on a pipe), splits what age-keygen
                              prints, and makes a test submission with its proof of work
lib/site.sh                   finds the site folder, loads config into SITE_* and ADAPTER_* variables, defines dc();
                              offprint_plugin_list, the tool's plugin/ as a commit holds it (setup-wp commits it, and a
                              publish refuses a commit whose plugin isn't exactly it)
lib/adapter.sh                the host adapter contract (its header): loads the site's adapter and runs each of its
                              functions in a shell of its own; the default confirm; offprint_secret_get/set/delete
adapters/none/                the adapter for a site with no host: a publish commits and pushes, and ends "saved"
adapters/cloudflare-workers/  adapter.sh (a publish uploads site/ with wrangler 4.166.0), setup.sh (offprint adapter
                              setup and doctor), package.json and package-lock.json (wrangler, pinned)
os/darwin/host-setup.sh       the privileged step: lo0, /etc/hosts, LaunchDaemons (host-lib.sh is its shared code)
os/darwin/host-undo.sh        reverses it for one site
os/darwin/hosts-block.sh      reads and writes the marked block of a hosts file
os/darwin/install-agent       the user's launchd agent that runs bin/publish-agent
os/darwin/secret              a named secret of a site's in the login Keychain (get, set, delete)
plugin/                       the WordPress plugin: offprint.php, offprint/{admin-bar.css,admin-bar.js,src/*.php};
                              src/Import.php is wp offprint import-submission, which makes a held comment of one
                              checked submission, or hands a form's to src/Form_Import.php: the filter
                              offprint_import_form, asked as no user, its answer read as data, the import's last line
                              its own; src/Pigeonhole.php is the comment form on an exported page;
                              src/Forms.php is the forms contract, the hooks a forms plugin's integration calls (its
                              form's tag made unable to post, its description, its confirmation, a form it can't
                              show), and src/Form_Description.php a form's description held to its contract (no
                              WordPress function); src/Query_Pages.php is WordPress core's Query Loop pagination
                              format and the path each page is saved at (no WordPress function); src/Seeds.php's
                              offprint_export_addresses takes a plugin's own files;
                              src/Search.php is search's WordPress side: the slug search kept free at the top of the
                              addresses, and in export mode, only while a run exists (the option offprint_search_run),
                              /search/ and its versions (shell/NAME.html) rendered as the theme's search page, which
                              wp offprint search-probe writes for the Mac (lib/search.php) to judge; and for wp offprint
                              export --search=on (which writes the run before its crawl), the rest of search's files,
                              asked for after the crawl, from the posts whose own page it exported only: the index
                              (index.json: each one's words as its page shows them), the batches of their results
                              (batch/N.html, twenty each) and the button (more.html, a core Button block the plugin
                              writes, in a small page whose head is the styles WordPress made for its render);
                              search's pages print no forms plugin's form; src/Search_Text.php its parts with
                              no WordPress function (a page's shown text, the plural table, which address is which
                              version, the index's JSON); src/Search_Forms.php (decisions with no WordPress function; point() uses WordPress's tag processor, tested in e2e) is which form
                              is a search form (GET to the home page, a control named s) and what it sends besides
                              the words: with search on, export mode points each at /search/ (the tag processor, after
                              the origins are public), the home page alone loads search/forward.js (an old /?s= address
                              sent to /search/?s=), and the exporter says what a form's extra fields lose;
                              plugin/offprint/search/ holds search's browser scripts, plain modules, hand-written
                              and committed, no dependency: main.js (every render of the search page loads it, alike;
                              it acts only at /search/: the visitor's words matched by match.js, WordPress's rules,
                              over index.json, the region region.js finds, lib/search.php's rule, swapped for a
                              shell's, its stand-ins for the batches' results, the words as text only, and the token
                              slots outside the region filled), match.js,
                              region.js and forward.js;
                              src/Comments_View.php is what the admin bar says of comments and forms (counts of each
                              kind, and times);
                              offprint/pigeonhole.js and pigeonhole-loader.js are the scripts that page loads, built
                              and committed (never edited by hand)
pigeonhole/browser/           the sources of those two scripts (src/; src/form.js reads a form's description and checks
                              what was typed), the two packages they are built with, pinned
                              (package.json, package-lock.json), and build.sh, which writes them into plugin/offprint/
pigeonhole/server/store.js    a site's pigeonhole, for a machine of the owner's that only the site's web server reaches:
                              takes a POST to one path, checks it (exact size, an age file's start, the proof of
                              work, the limits), and keeps the ciphertext under its hash; node, no dependencies
pigeonhole/server/pull.js     the one command the Mac's key may run on the store's machine: list, get NAME, delete NAME
pigeonhole/server/setup.sh    the body of the script that sets a site's store up on its machine (a user, the systemd
                              unit, the key's one line); offprint pigeonhole print-server store prints it, with the
                              site's values and store.js and pull.js in it, for the owner to run as root
templates/                    compose.yaml, Caddyfile, wordpress/Dockerfile, site.gitignore (for a site's repo)
docs/how-it-fits-together.md  the diagrams of what lives where and of a publish (README.md embeds the second), and a
                              publish step by step
docs/getting-started.md       for someone new to the tool: what they need, then one step per command to a first publish
docs/reference.md             site.json, the backup and restore, every command (its help block must match `offprint
                              help`), the hosts, the privileged step, sitemap plugins, the tests
docs/security.md              the table of what could go wrong and what stops it
docs/known-limitations.md     what a feature can't do, for the site's owner: what happens, when, what to do
docs/orientation.md           the picture for an agent new to the project: read it before a first change
tests/                        every suite (tests/php, tests/fixtures, *.test.sh, *.test.js, e2e.sh, compat-seo.sh,
                              compat-pagination.sh, compat-search.sh);
                              tests/php/HtmlTest.php tests lib/html.php;
                              tests/collect-real.sh runs offprint collect with the real age, a comment and a form
                              (not in CI);
                              tests/pigeonhole-server.test.js tests the store, tests/pigeonhole-pull.test.js its pull
                              command; tests/fetch.test.sh the fetch and tests/pigeonhole.test.sh offprint pigeonhole,
                              with the stand-ins of tests/fixtures/pigeonhole-standins.sh (ssh, ssh-agent, ssh-add,
                              the Keychain, age-keygen, osascript); tests/rehearsal.sh runs all of comments, and a
                              form to tests/fixtures/forms-standin, with the real programs, in Docker
                              (tests/rehearsal/: a web server and a store on a private network; and the throwaway
                              WordPress), not in CI;
                              tests/pigeonhole-browser.test.js tests the page's scripts, and holds the built ones'
                              hashes; tests/pigeonhole-real.sh builds them again from a clean install and opens what
                              they encrypt with the real age, a comment and a form the committed script sends from a
                              fake page (not in CI); tests/fixtures/fake-dom.js is that page, as much of one as the
                              two scripts use, for node, and search's: its DOMParser builds the tree PHP's own HTML
                              parser builds (tests/fixtures/html-tree.php);
                              tests/search-match.test.js tests match.js; tests/search-compare.mjs prints the ids match.js
                              finds over an exported index (tests/fixtures/search-words.txt, one search a line), which
                              tests/e2e.sh holds to WordPress's own WP_Query, in its order; tests/search-browser.test.js the other
                              three (region.js against lib/search.php on its fixtures and on pages changed at random),
                              and holds the four scripts' hashes; tests/fixtures/search-export/ is an export's search
                              files (search/ only: the suites copy the four scripts in), for tests/check-site.test.sh
                              and tests/publish.test.sh, whose stand-in docker answers the probe and --search=on;
                              tests/fixtures/adapters/workflow is an adapter outside the tool, for tests/publish.test.sh;
                              tests/fixtures/forms-standin is a forms plugin's integration (the handler my-forms), for
                              tests/e2e.sh and tests/rehearsal.sh;
                              tests/fixtures/age-standin is the stand-in age every suite that publishes puts first on
                              the PATH, and tests/backup-real.sh runs the real age the same ways (not in CI);
                              tests/e2e-setup.sh is the throwaway WordPress (compose project offprint-e2e) that e2e.sh,
                              compat-seo.sh (an SEO plugin's sitemaps, by its wordpress.org slug), compat-pagination.sh
                              (paginated Query Loops under a theme and a WordPress version) and compat-search.sh (static
                              search under a theme and a WordPress version: its node half is tests/compat-search.mjs,
                              main.js run on the exported files) all source
.github/workflows/ci.yml      CI
.github/ci-php.sh             CI's PHP: 8.5 from ppa:ondrej/php (Ubuntu's own reads HTML by an older standard), and the
                              checks' own test of its parser
```

## Rules

- The repo never contains a site's content, uploads or database dump. A site is its own folder and repo.
- Everything in the WordPress container is untrusted. It can write `wp-content/`, `var/export` and `var/inbox`.
  Offprint never executes, sources or follows anything it writes by a lookup of its own. Every entry point starts
  `#!/bin/bash`, sources `lib/site.sh` before anything is looked up on the PATH (found by builtins from its own path;
  before it, only `bin/offprint`, run through a link, runs `readlink` by its absolute path, and `host-setup.sh` and
  `host-undo.sh` source `hosts-block.sh`, which only defines functions, then `host-lib.sh`, which sources it first)
  and runs the tool's other scripts as `/bin/bash SCRIPT`; `lib/site.sh` then leaves out of the PATH every empty or
  relative entry, every entry in the site folder, every `~` entry when `HOME` isn't an absolute path or has a colon,
  and every entry that leads to a folder with a colon in its name (each saying so), and every entry that can't be
  entered (silently; its header), and keeps the rest, and `TMPDIR`, as the folders they are on disk then (`cd -P`), not
  as their text. The rest of the PATH (absolute entries outside the site folder) is the owner's to keep clean
  (`docs/security.md`).
  Every defence in `bin/publish` and `bin/check-site` has a test and a comment saying why. Do not weaken, skip or make
  one optional; if a change needs that, stop and ask.
- The exporter, the plugin and the checks know no theme, block or plugin by name, but for WordPress core's own Query
  Loop pagination format (`Query_Pages.php`; approach B, accepted by the owner on 6 December 2026), and the one block
  the plugin writes, core's Button block, rendered by WordPress for search's "Show more results" (`Search::print_more`;
  the owner's choice, 8 December 2026): the exporter and the checks still name none. `bin/publish`,
  `bin/check-site`, `bin/check-site-addresses.php` and `lib/` name no host, comments included: what a host needs is in
  its adapter (`tests/names.test.sh` checks).
- Adapter code is the tool's own (`adapters/NAME`) or the owner's committed code (`SITE/adapters/NAME`, every file
  tracked and unchanged); nothing from a folder WordPress can write is ever sourced. `lib/adapter.sh`'s header is the
  contract.
- A token is never written to a file, a log, `var/status.json`, a process's argument or test output, nor traced by
  `set -x`. It travels on a pipe or in the environment of the one process that needs it; output that could hold it goes
  through a filter that hides its value. The database backup's private key is such a token, and is not Offprint's to
  keep at all: a publish encrypts to public keys only, and `offprint backup verify` and `restore` hold the key the owner
  types in one shell variable, for the pipes to `age` (two in a restore: the whole-first read, then the import).
  A site's pigeonhole daily key is such a token too, kept in the login Keychain: `offprint collect` holds it in one
  shell variable for the pipe to `age`. So is its pull key (an ssh key, kept there as one line), and more strictly:
  it goes from the Keychain's helper (`os/darwin/secret`, which holds it as it holds any secret) down a pipe to
  `ssh-add`, into an `ssh-agent` started for that run and killed when it ends; in `lib/pigeonhole.sh`, `bin/collect`
  and `bin/pigeonhole` it is never in a variable at all. `offprint pigeonhole keys` makes both on pipes into the
  Keychain and shows only
  their public halves. And an opened comment or form is treated the same way: it exists on pipes and in one shell
  variable, never in a file, an argument, a log or `var/`.
- A comment is a stranger's text. It reaches WordPress only through `wp offprint import-submission`, which holds
  every comment, turns WordPress's HTML filter on (and refuses without it), keeps a link's address only when it is a
  whole one to another site, and replaces an address of the site's own in a comment's words (the exporter follows
  every link to the site, and the checks refuse the local host name anywhere: either would fail every publish once
  the comment was approved). A bare address in a comment's words is made a link at import, by WordPress's own
  `make_clickable`, and held to that same rule; export mode then links nothing more in a comment the import made
  (`Export_Mode::link_addresses`). So no list of the ways a host name can be written is kept, and none is to be
  added: what WordPress would link is linked once, and looked at.
  A form's values are a stranger's text too. They reach WordPress only through `wp offprint import-submission`, which
  hands exactly six keys, as no user, to the filter `offprint_import_form` (`Form_Import.php`): the tool holds the
  envelope's shape and the answer, the forms plugin's integration its own fields (the tool knows none, and makes no
  value safe: that is the integration's). What WordPress answers to an import is data: one line, of a comment's three
  shapes or a form's four (`imported REF hold|spam|problem`, `already REF`, `refused WHY`, `unhandled`), each exact,
  or no answer. What an integration prints while it is asked is dropped, and the import's last line is its own (`no
  answer`, of no shape, when the integration gave none it knows); `bin/collect` reads that line only. `unhandled` leaves
  the file in the spool and never stops a run. One submission that can't be taken never holds up those behind it.
- The store (`pigeonhole/server/store.js`) knows nothing of a submission but its size (four: a comment's or a form's,
  to one key or two; the size tells the kind, and nothing more), when it came and the address the web server named:
  it has one route, cannot list or give back what it holds, never starts a connection, and
  writes down no address, name or body. It has no dependency but node. Keep it so. A submission is kept whole or
  not at all, and never called kept when it wasn't; a request the web server didn't name an address for is refused.
- The fetch trusts neither server. Both ssh host keys are pinned in `site.json` and never learnt; a run uses a config,
  a `known_hosts` and an agent of its own, and nothing of the owner's ssh set-up. What the store answers is data: a
  name is matched before it is used, no more of a file is read than a submission can be, a file is kept only when its
  bytes hash to its name, and it is removed from the store only once the Mac holds it. Neither server can keep the
  Mac waiting or fill its disk: each ssh has a deadline, a fetch has one, and what ssh says of a failure is capped.
  The scheduled fetch never reads the daily key and opens nothing: opening is asked for (the owner's decision). What
  a server said is never shown or logged as it is: the tool says why in its own fixed words, which name no address
  (the agent's log is in `var/`, which WordPress reads), and the far command's own failure is never read as ssh's.
- The tool never touches a server and never runs `sudo`. What a server needs is printed (`offprint pigeonhole
  print-server`) for the owner to read and run. On each server the pull key's line is root's, and gives no shell: on
  the web server, one onward connection to the store's ssh and no listening port or socket (the key's line, and an
  sshd rule for that user); on the store, `pull.js` and nothing else, and only from the web server's address. Keep
  it so: `tests/rehearsal.sh` asks the real sshd for each thing the key must not get. The printed commands are
  pasted with no `set -e`: sshd is reloaded only on the line that asked `sshd -t` first, and never by a signal (an
  sshd told to re-read a configuration it can't read exits, and the owner is locked out).
- What the Mac tells WordPress about comments and forms (`var/pigeonhole.json`, `var/pigeonhole-fetch.json`), the
  agent's log and the notification hold counts, times and one fixed word: never a word of a submission, a name or an
  address. A kind is counted by size alone, unopened. The notification's channels are a list fixed in `lib/notify.sh`,
  never read from `site.json` or the environment, and a channel is handed the site's name and the two counts, each
  matched first, and nothing else.
- A publish looks at the live site after "Live" (`check_live_comments`): one page with the pigeonhole's block (the
  first by name: a comment form's or a form's) and the two scripts, fetched as a visitor would; given the export's
  own check; and the page's script elements compared with the published page's (`bin/check-live-page.php`). A live site that answers any of the three with an error, or far
  too much, is treated as changed, not as unreachable. It warns ("Action needed:") and undoes nothing. It is a
  defence like the rest: a test and a comment saying why. It is a tripwire, not a proof (one page, a request that
  can be told from a visitor's, no other script file's bytes): never describe it as more.
- The two scripts a page with a comment form loads are built from `pigeonhole/browser/` and committed in
  `plugin/offprint/`; a site is published with the committed ones, and `bin/check-site` refuses an export whose copies
  differ. Never edit them by hand. After any change to `pigeonhole/browser/`: run `build.sh` there, read what changed,
  put the new hashes in `tests/pigeonhole-browser.test.js`, and run `tests/pigeonhole-real.sh` on the Mac. What a page
  carries (where a comment is posted, to whose keys) is WordPress's to print and `bin/check-site`'s to compare with
  `site.json`; those comparisons are defences like the rest. So is this: the comment form never posts by itself
  (its method is `dialog`), nor does a forms plugin's form made with the contract (`Forms.php`, which prints none in a
  feed: `bin/check-site` holds each to the comment form's rules, and its description to the tool's own
  `Form_Description.php`, and refuses one in a feed), no button
  sends either another way, no control in either belongs to another form, no form is left open around one (a browser
  would drop it), and nothing else on a page may send to the pigeonhole's path. What the check can't read as a browser
  does is refused rather than guessed at. A page is read as a browser builds it (`lib/html.php`, on PHP 8.4's own HTML
  parser: so PHP 8.4 or newer, and a PHP whose parser is older than browsers' is told to update), by a browser that runs
  scripts and by one that doesn't. Refused on any site: a page with a NUL byte or an ESC byte (ISO-2022-JP's escapes,
  which can hide a word from every byte), one the parser fails on, and one with no reading by a browser that runs
  scripts. On a site with a pigeonhole, on any page, also: a form in a select; a template holding a form's tag,
  `formaction`, a mark, a `srcdoc` or a noscript tag; a frame's `srcdoc` holding a form's tag, `formaction`, a mark or
  another `srcdoc` (a browser shows it as a page of the site's own); and a file a browser reads as XML whose DOCTYPE
  declares things of its own, that isn't UTF-8, or that the XML parser can't read to its end (and on that tree, a mark
  or anything that sends to the path). On a page with a marked form, also: a form opened while another is open, a form
  whose element ends before its `</form>` (opened in an element that ends first or in a table, or never closed), a
  `</form>` in a select or in svg or math, a select holding more than options, and a form or template tag where the
  check can't confirm how the parser read it. No hand-written reading of markup is to be added: the markers locate, the
  parser decides. The deadline each file is given (`offprint_html_deadline`) and the two readings are defences like the
  rest. A visitor whose browser didn't run the script must send nothing. A form's description is the page's data:
  nothing from it reaches a selector or markup (a name or an id is compared, a class added only once it has matched
  its pattern, words set as text), and the script reads and sends only the names it gives. What a form shows once
  sent (its message on the page, or a path on the page's own origin) is settled before anything is sent, and a form
  is never shown as sent without the pigeonhole's 204.
  Each of these has a test and a comment saying why, as the publish's defences have.
- Search's four scripts (`plugin/offprint/search/`: `main.js`, `match.js`, `region.js`, `forward.js`) are hand-written
  modules, committed as they are, with no dependency and no build: `tests/search-browser.test.js` holds each one's
  sha256, so a change to one is a change to that test in the same commit, and `bin/check-site` refuses an export whose
  copies differ (and one that loads a script where it may not be: `main.js` only on search's pages, `forward.js` only on
  the home page). The visitor's words go only into text nodes and into the attribute values `value`, `placeholder`,
  `title`, `alt` and `aria-label` that held the stand-in word exactly in a checked version of the page (outside the
  region, a token slot, only where the live page's attribute is still the file's): never into markup, a selector, a URL
  attribute or a script's or style's text. The script's own requests are same-origin, to files
  under `/search/` and its own folder, with `mode: 'same-origin'` and `referrerPolicy: 'no-referrer'`, and carry no
  words. What it inserts is imported node by node, never as a string of markup, and `bin/check-site` (through
  `lib/search.php`, in both readings of a page) refuses a theme or a post whose part holds a script, an event handler, a
  frame, a form but a search form to `/search/`, or the other things `offprint_search_inserted_problems` lists; the
  probe's folder is untrusted data, moved out of WordPress's reach before it is read. The region rule is written twice
  (`region.js` and `lib/search.php`) and tested on the same fixtures: change both or neither. The words reach the host
  in the search page's address, as with any server-side search (said in `docs/known-limitations.md` and
  `docs/security.md`): never describe it as the words never leaving the browser. Each of these has a test and a comment
  saying why, as the publish's defences have.
- The database dump is never committed, or left in `backup/`, readable: a publish refuses a site with no `backup` block
  or no `age`, and the readable dump in `var/` is removed on every exit.
- A `TMPDIR` that is the site folder or inside it, or can't be entered, is refused before any temporary file is made
  (`lib/site.sh`), and a private folder is never made there (`offprint_private_dir`).
- `site.json` is parsed by `lib/config.php`, never sourced or `eval`ed. A name read from it must have matched a strict
  pattern first. No site's name, address or port goes in the tool's code (`tests/names.test.sh` checks).
- Scripts run under macOS `/bin/bash` 3.2 and on Linux: no associative arrays, no `mapfile`, no empty-array expansion
  under `set -u`.
- Tests first. Test counts must never fall. Plain examples only: `example.com`, `mysite.local`, `127.0.0.9`, the Worker
  `my-site`, the account id `0123456789abcdef0123456789abcdef`.
- Built: the adapters `none` and `cloudflare-workers` (`offprint adapter setup` and `doctor` set it up and check it);
  `offprint new` (a site folder only: it runs no set-up); the encrypted database backup, `offprint backup verify` and
  `offprint backup restore`; and Pigeonhole, comments on a static site: the Mac's side (`site.json`'s `pigeonhole`
  block, the fetch, `offprint collect`, the import, `offprint pigeonhole keys`, `print-server` and `doctor`, the
  agent's and the admin bar's parts), the page's side (the form on an exported page, the two scripts, the checks of
  both, the look at the live site after "Live") and the server's (`pigeonhole/server/`: the store, its pull command
  and its set-up script). It has run whole on one real site, the owner's own, once (27 November 2026: `docs/reference.md`
  says exactly what ran and what did not), and in Docker (`tests/rehearsal.sh`): describe it as no more than that. A publish refuses a site with a `pigeonhole` block unless its adapter sets
  `ADAPTER_PIGEONHOLE=1`, and no adapter of the tool's does. And the tool's side of forms on Pigeonhole (28 November to
  4 December 2026: the contract's hooks, a form's description, the page's scripts, the checks, the envelope, the
  store's, pull's and fetch's sizes, the import's hand-off, the counts): **no integration is built, so no forms plugin
  works**, and forms have run nowhere real, only in the suites (`tests/e2e.sh` with a stand-in integration,
  `tests/pigeonhole-real.sh` and `tests/collect-real.sh` with the real age, and `tests/rehearsal.sh`, where a form
  has travelled the page's script, Caddy, the store, the fetch and `offprint collect` to the stand-in integration, in
  Docker: the script in node on a fake page, not a browser); no browser has run the scripts' forms part. Describe it
  as no more than that. Search on the static site (8 December 2026): built, run in the suites (PHPUnit, node on a fake page,
  `tests/e2e.sh`, which compares 17 searches with WordPress's own) and under the themes and WordPress versions in
  `docs/reference.md`'s table (`tests/compat-search.sh`), and in a browser once (the owner's Chrome, on scratch copies of
  two throwaway exports, Twenty Twenty-Five and Twenty Twenty-One on WordPress 7.2: `docs/reference.md` says what was
  seen and what was not), **not yet on a real site**: describe it as no more than that. Not built: any place to send
  the backup but the site's repository; the `ssh` adapter; a top-level `setup`, `doctor` or `upgrade`; any forms
  plugin's integration. Do not describe those as if they were.

## Tests

```sh
composer install && vendor/bin/phpunit      # 1701 tests
node --test tests/*.test.js                 # 354 tests
bash tests/check-site.test.sh               # 903
bash tests/new.test.sh                      # 381
bash tests/publish.test.sh                  # 1561 (slow: several minutes)
bash tests/adapter.test.sh                  # 2282 (slow: several minutes)
bash tests/secret.test.sh                   # 335
bash tests/agent.test.sh                    # 361
bash tests/hosts-block.test.sh              # 4
bash tests/host.test.sh                     # 780
bash tests/config.test.sh                   # 431
bash tests/names.test.sh                    # 9
bash tests/backup.test.sh                   # 273
bash tests/collect.test.sh                  # 554
bash tests/fetch.test.sh                    # 425
bash tests/pigeonhole.test.sh               # 421
bash tests/e2e.sh                           # 987; needs Docker; not in CI
bash tests/compat-seo.sh wordpress-seo      # 6; needs Docker and the network; not in CI; never beside e2e.sh
                                            # or the other suites that use its project
bash tests/compat-pagination.sh twentytwentyfive  # 12; needs Docker and the network; not in CI; never beside e2e.sh,
                                            # compat-seo.sh, compat-search.sh or rehearsal.sh
bash tests/compat-search.sh twentytwentyfive  # 50 (a theme found unreadable: 7; before WordPress 6.5: 9); needs Docker and the network; not in CI;
                                            # never beside e2e.sh, compat-seo.sh, compat-pagination.sh or rehearsal.sh
bash tests/backup-real.sh                   # 15; needs the real age (brew install age); not in CI
bash tests/restore-real.sh                  # 31; needs Docker, mkcert and the real age; not in CI
bash tests/collect-real.sh                  # 31; needs the real age; not in CI
bash tests/pigeonhole-real.sh               # 25; needs node, npm, the real age and the network; not in CI
bash tests/rehearsal.sh                     # 152; needs Docker, node, the real age and ssh, and the network; not in CI;
                                            # never beside e2e.sh, compat-seo.sh, compat-pagination.sh or
                                            # compat-search.sh
bash tests/site.test.sh SITE_DIR            # needs a real, running site; not in CI
```

The shell suites print one `ok` or `FAIL` line per case; the counts above are the `ok` lines on macOS. On Linux (CI)
they differ: `check-site`, `publish`, `adapter`, `agent` and `host` print fewer, since the cases that need the Mac
(`plutil`, or a disk that takes two letter cases for one name) are skipped there, with a `skip` line; `config` prints
more, since some of its cases run again under a second bash. All but the last ten are hermetic and run in CI.
`tests/adapter.test.sh` (the adapter contract, both adapters, `offprint adapter setup` and `doctor`) and
`tests/secret.test.sh` (`os/darwin/secret`) are the adapters' suites; `tests/new.test.sh` is `offprint new`'s (its
setup-wp half, the Sample Page and the plugin commit, is in `tests/publish.test.sh`, with setup-wp's other cases). CI
runs three jobs side by side: the publish suite, the adapter suite, and everything else.

The cases that run only on the Mac (the Unicode case-fold refusals, the case-variant `TMPDIR` and site-folder cases,
the `plutil` and `install-agent` cases) are never run in CI. So run `check-site`, `adapter`, `publish`, `agent` and
`host` on the Mac before any merge.

## Safety on a Mac that has real sites

- Never run `os/darwin/host-setup.sh` or `host-undo.sh` for real or with sudo. Only `--print`, or under all five test
  seams (`OFFPRINT_HOSTS_FILE`, `OFFPRINT_DAEMON_DIR`, `OFFPRINT_IFCONFIG`, `OFFPRINT_LAUNCHCTL`, `OFFPRINT_LSOF`).
- Never run `install-agent` except with `--print`, or with a stand-in `launchctl` and a throwaway `HOME`.
- Never run `bin/new` (`offprint new`) outside a throwaway folder you remove. It only reads `/etc/hosts`, `lo0` and
  `lsof`, but asks the real Docker: in a test, `OFFPRINT_HOSTS_FILE`, `OFFPRINT_IFCONFIG` and `OFFPRINT_LSOF` are set and
  a stand-in `docker` is first on the PATH.
- Never let a test reach the real Keychain, the real Cloudflare account or a real site. Anything that runs
  `os/darwin/secret` (`offprint_secret_*`, a publish or set-up of `cloudflare-workers`, `offprint adapter doctor`) runs
  with `OFFPRINT_SECURITY` naming a stand-in `security`; `OFFPRINT_HOME` (where set-up installs wrangler) points inside
  the suite's temp folder, never `~/Library/Application Support/Offprint`; `node`, `npm` and `curl` are stand-ins first
  on the `PATH`. Never run the real `npm ci`, wrangler or `security` from a test.
- Never run the real `security` command in any form that can write (add, delete, set, `-i`, a keychain's settings),
  outside a step the owner attends; experiments use a stand-in only (one such experiment once left stray items in a login Keychain).
- `tests/e2e.sh`, `tests/compat-seo.sh`, `tests/compat-pagination.sh` and `tests/compat-search.sh` use the compose project `offprint-e2e`
  (`tests/e2e-setup.sh`) and remove it; they share it, so never run two at once (each refuses to start while it
  exists). Never point a test at a real site's compose project, folder, address or port.
- `tests/site.test.sh` needs a real site and is not in CI.
- No test runs the real `age` but `tests/backup-real.sh`, which makes its keys in shell variables only and touches no
  site. Every other suite that reaches a publish or `offprint backup verify` has `tests/fixtures/age-standin` first on
  the `PATH`. Run `tests/backup-real.sh` on the Mac before merging any change to the backup.
- `tests/pigeonhole-real.sh` is the one test that runs the real `npm ci` (with `--ignore-scripts`, from the lock file
  in `pigeonhole/browser/`, into a temporary folder): it needs the network and is never run in CI. Run it on the Mac
  before merging any change to `pigeonhole/browser/` or to the two built scripts.
- `tests/collect.test.sh` runs `offprint collect` with a stand-in `age`, `docker` and `security` (`OFFPRINT_SECURITY`),
  and `OFFPRINT_HOME` inside its temp folder. `tests/collect-real.sh` runs the real `age` with keys of its own, in
  shell variables only, and the same stand-ins for the rest: run it on the Mac before merging any change to
  `bin/collect`. Never run `offprint collect` for a real site outside a step the owner attends: it reads the login
  Keychain and writes to that site's WordPress.
- `tests/fetch.test.sh` and `tests/pigeonhole.test.sh` run the fetch and `offprint pigeonhole` with stand-in `ssh`,
  `ssh-agent`, `ssh-add`, `age-keygen`, `curl` and `osascript`, and a stand-in Keychain (`OFFPRINT_SECURITY`):
  `tests/fixtures/pigeonhole-standins.sh`. No hermetic suite runs the real `ssh` or reaches a network. Never run
  `offprint pigeonhole keys` for a real site outside a step the owner attends (it writes to the login Keychain), nor
  `offprint pigeonhole doctor` or a fetch (`offprint collect`, the agent) against real servers: they read the
  Keychain, speak to the owner's servers and post to the live site. `print-server` only reads and prints; what it
  prints is the owner's to run on a server, never an agent's.
- `tests/rehearsal.sh` is the one test that runs the real `ssh`, `ssh-agent` and `ssh-add`: against two containers of
  its own (compose project `offprint-rehearsal`, on a private network, the web server's two ports on 127.0.0.1
  only), with keys it makes for the run, a stand-in Keychain, a `HOME` of its own (nothing of the owner's ssh is
  read) and a stand-in `osascript`. It also uses the throwaway WordPress (`offprint-e2e`), so never beside
  `tests/e2e.sh`, `tests/compat-seo.sh`, `tests/compat-pagination.sh` or `tests/compat-search.sh`; it refuses to start
  while either project has anything, and removes both.
  Run it on the Mac before merging any change to the fetch, the keys, `pigeonhole/server/`, what `print-server`
  prints, the agent's part in comments, or the import.
- `offprint backup restore` replaces a WordPress's whole database. Run it only against a stand-in `docker`
  (`tests/backup.test.sh`), or against the throwaway site `tests/restore-real.sh` makes (compose project
  `offprint-restore-real`, in a temporary folder, removed on exit; it refuses to start while that project exists).
  Never run it for a real site outside a step the owner attends.
- A push runs CI, on any branch. Wait for it to go green (`gh run watch`).
- The repo is public. `main` is never rewritten or force-pushed: its commits must stay reachable.
