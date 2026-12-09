# Orientation

For a coding agent new to Offprint, before its first change. `README.md` and the rest of `docs/` are for people who use the tool, and
`CLAUDE.md` is the rules you work under. This is the picture that makes those rules make sense: what the tool is,
how its parts fit, where a new feature goes, what is decided but not built, and what has gone wrong before.

Written on 24 November 2026; the forms part on 4 December 2026. Where it and the code disagree, the code is right:
fix this file in the same change.

## What Offprint is

Offprint lets someone keep WordPress as their editor while the public only ever sees plain files. WordPress runs in
Docker on the owner's Mac, at a local address. A publish crawls that WordPress from the inside, checks every file
that came out, commits the result in the site's own git repository, and uploads it to a host. Visitors reach the
uploaded files. Nothing they can reach runs PHP, has a database, or has a login page.

It is for technical people who run WordPress and are comfortable in a terminal. The bar the owner set for every
command and message is that a stranger succeeds unaided: a refusal says what is wrong and what to do next.

## Three places

Most confusion comes from mixing these up.

- **The tool** is this repository. It holds no site's content, ever.
- **A site** is its own folder and its own private git repository: `site.json` (data that describes it), `site/`
  (the static copy), `wp-content/`, `backup/db.sql.age` (the database, encrypted), and `var/` (status, log, the export in progress, an inbox;
  not committed). `offprint new` makes one. The tool is run from inside it.
- **The Mac** holds what is neither: the Docker containers (WordPress, MariaDB, Caddy), a loopback address and a
  hostname for each site, a launchd agent for each site, and the host's API token in the login Keychain.

`docs/how-it-fits-together.md` draws this.

## The one idea everything else follows from

**Everything inside the WordPress container is untrusted.** WordPress runs themes and plugins the owner did not
write, and it can write three folders of the site: `wp-content/`, `var/export` and `var/inbox`. So:

- What WordPress produced is never executed, sourced or followed by the tool. It is data to be checked.
- The checks that decide what gets published run on the Mac, outside the container (`bin/check-site`).
- Programs are never looked up on a `PATH` that reaches into the site folder (`lib/site.sh` cleans it first).
- A publish commits only what passed, and the plugin in that commit must be byte for byte the tool's own
  `plugin/`, so WordPress cannot alter the code that exports it and have that kept.
- A token never touches a file, a log or a command line.

When you are unsure whether a change is safe, ask: could a hostile plugin use this? Most of the rules in
`CLAUDE.md`, and most of the odd-looking code, are answers to that question. Each defence has a comment saying
what it stops and a test that fails without it. Read the comment before changing the code beside it.

## A publish, from start to finish

`bin/publish` is the spine. In order:

0. **Search probe.** First, the plugin copy WordPress runs must be exactly this Offprint's (an older one is named as
   such, with the command that replaces it, before WordPress is asked anything of it). Then, before the export, the
   publish asks WordPress for the theme's search page (`wp offprint search-probe`)
   and reads what it wrote on the Mac, to decide whether search is on (see "Search on the static site" below). Off is a
   warning, not a failure.
1. **Export.** It runs `wp offprint export` inside the container. The exporter (in `plugin/offprint/src/`) asks
   WordPress for every public page as a logged-out visitor, with a secret header. The plugin answers such a request
   in *export mode*: every address in the response is the public one, and nothing links to what a static site will
   not have. Each response is written once, exactly as it came, into the empty folder `var/export`.
2. **Check.** `bin/check-site` refuses the export if any file links to `wp-admin`, the login page, XML-RPC or the
   REST API, holds the local hostname, has a name the host treats specially, or breaks the host's size limits.
3. **Replace and back up.** `site/` is replaced by the export. The database is dumped, and the dump is encrypted
   with `age` to the public keys in `site.json` (`backup/db.sql.age`): no readable dump is ever committed, and the
   private key is the owner's alone, never on this Mac's disk. A publish refuses when there is no key to encrypt to.
4. **Commit and push.** One commit, built in a private git index. The plugin in it is compared with the tool's.
5. **Deploy.** The site's host adapter uploads the commit's `site/` tree, copied out of git, not from disk.
6. **Confirm.** The publish asks the live site which publish it is serving (`offprint.json`), and reports "Live"
   only when it names this one.

A publish starts in one of two ways: the owner types `offprint publish`, or WordPress writes a request into
`var/inbox` when a post is saved and the launchd agent (`bin/publish-agent`) picks it up. The admin bar shows how
it went, from `var/status.json`.

## How the export finds everything

This is the part people ask about, and the part most likely to be extended.

- **It starts from WordPress's own list** (`Seeds.php`): the home page, the main feed, `robots.txt`, and every
  address WordPress's sitemap providers list; and any address a plugin adds through the filter
  `offprint_export_addresses` (files of its own that no page names, such as the parts a script loads as it runs),
  each held to the site's own origin (`Seeds::extra()`).
- **It follows every reference in what it saves** (`Links.php`): links and sources in pages, `url()` and `@import`
  in stylesheets, `import` in JavaScript modules, `<loc>` in sitemaps, and the `Sitemap:` lines of `robots.txt`.
  That last one is how a plugin that replaces WordPress's sitemaps is handled, without the tool knowing any
  plugin's name.
- **`Rules.php` decides what may be fetched.** Never WordPress's own machinery, and never a page address with a
  query string. A file's address may carry a cache-buster, `?ver=` or one bare token (`?gxy8zs`, as an icon-font
  generator writes it into its CSS), and nothing else: the file is saved at its path, which a static host serves
  whatever the query.
- **It saves each page of a core Query Loop's pagination at a plain path** (`Query_Pages.php`, `Export_Mode.php`).
  WordPress core pages a loop that doesn't inherit the main query with `?query-N-page=M`. Export mode answers
  `/loops/query-1-page/2/` as WordPress would answer that query, and prints a loop's links as these paths, so the
  exporter follows them as ordinary pages: "never a page address with a query string" stays true, since a version's
  path form has none. It knows that format by name because it is a core format, like `/page/2/`: the rule that the
  tool knows no theme, block or plugin by name is about the ones the owner chose, and WordPress core's own Query Loop
  pagination is its one stated exception (`CLAUDE.md`). At most 100 versions of one page, and a path that is also a
  real object of WordPress's is an error (the reference says what the owner does).
- **Every address ends as a saved file, an error or a warning** (`Report.php`). An error fails the publish.

Its limits are real and should not be hidden: every publish crawls the whole site again; a page that is in no
sitemap and linked from nowhere is missed silently; a reference that exists only in JavaScript is not followed;
only the main feed is exported; and of pagination, only core's Query Loop is known (a plugin's own pagination, a page
builder's lists, search and filters are not), and an old `?query-...` address on the live site shows page 1.

Two rules shape any change here. The exporter, the plugin and the checks **know no theme, block or plugin by
name**: solve the general case (a standard, a WordPress API) or do not solve it. And the exporter's classes are
split on purpose: `Exporter`, `Links`, `Rules`, `Paths`, `Output`, `Origin` and `Report` use no WordPress
functions and are unit-tested in milliseconds with a fake fetcher; `Export_Mode`, `Seeds::from_wordpress`,
`Fetch` and `Request` need a real WordPress and are covered only by `tests/e2e.sh`. Keep new logic on the first
side wherever you can.

## Where a new feature goes

| You are adding | It goes in | Remember |
|---|---|---|
| A command | `bin/NAME`, wired into `bin/offprint` and its help | Start `#!/bin/bash`, source `lib/site.sh` first; add it to the entry-point list in `tests/names.test.sh`; the help block in `docs/reference.md` must match `offprint help` |
| A host | `adapters/NAME/` | `lib/adapter.sh`'s header is the contract: which functions and variables an adapter may define, and what a publish does around them. `bin/` and `lib/` must never name a host |
| Something the export should find or skip | `plugin/offprint/src/` | Any change under `plugin/` means every existing site must replace its copy before it can publish again (the publish says how). Say so in `docs/reference.md` when it matters |
| A new refusal | `bin/check-site` or `bin/publish` | A comment saying what it stops, a test that fails without it, and a message that says what to do |
| Anything that changes the Mac | `os/darwin/` | The tool never runs `sudo`. It prints the line and the owner runs it |
| A field in `site.json` | `lib/config.php` | It is the only parser; nothing is ever sourced or `eval`ed from it |
| Something a server of the owner's needs | Printed, for the owner to run (`offprint pigeonhole print-server`) | The tool never touches a server and never runs `sudo`. What is printed is a file of the tool's own, tested by being run for real in `tests/rehearsal.sh` |
| A forms plugin's integration | A plugin of its own, outside the tool (in a site's `wp-content/plugins/`), one for each forms plugin | It answers the hooks of `docs/reference.md`'s forms contract. Never in `plugin/`: the tool names no forms plugin. The contract itself is in `Forms.php`, `Form_Description.php` and `Form_Import.php`, the scripts' `form.js` and `main.js`, `lib/pigeonhole.php` (the envelope) and `bin/check-site-pigeonhole.php`: a change to it is a change to each |

## How this codebase is tested, and why it looks the way it does

- **Stand-ins, not the real thing.** The shell suites put fake `docker`, `curl`, `node`, `npm`, `security`,
  `launchctl` and friends first on the `PATH`, and use seams (environment variables such as `OFFPRINT_HOSTS_FILE`)
  for files the tool would read. That is what lets them run anywhere, including CI, and never touch a real site.
- **Stand-ins drift.** Three real defects came from a stand-in that behaved more kindly than the real tool. When a
  real run surprises you, teach the stand-in the real behaviour first, watch the tests fail, then fix the code.
- **The suites are large and two are slow.** `publish` and `adapter` take ten minutes or more each. While building,
  run only what your change touches; run everything once at the end. Never edit a file while a suite that reads it
  is running.
- **Some cases only run on a Mac** and never in CI, and CI runs bash 5 where the Mac has bash 3.2. Both must pass.
- **Fixes regress.** Every fix made so far that was not looked at again had broken something nearby. After a fix,
  re-read the diff asking what it broke, and have it reviewed when it touches a defence or a token.
- **Counts never fall.** `CLAUDE.md` lists each suite's count; update it in the same change.

## What is decided but not built

The owner has read and answered three designs. The full texts are kept outside this public repository; ask the
owner for them before starting any of these. The decisions:

**`offprint doctor`, then `offprint setup`.** Doctor first: it only reads, and prints one `ok` or `problem` line
per check, each problem with the command that fixes it. Set-up is eight checked steps that can stop and be run
again; it does only what is not done. Decided: a missing program is named with its install command, never
installed; set-up *does* write the adapter block into `site.json`, after asking; the launchd agent is offered
last and doctor reports it when missing; set-up offers the first publish so a finished site shows every line ok.

**A version pin, `offprint upgrade`, and the plugin mounted read-only.** `site.json` will name an exact commit of
a clean Offprint checkout. A read-only copy of that commit is installed for each Mac (as wrangler is today), and
every command, the agent and the containers use that copy or refuse. The plugin is mounted into WordPress from it,
so no copy lives in the site. Decided: any commit may be pinned, not only tags; the mount is part of the same
work; restoring the database is a separate design. **This retires two defences that exist today** (set-up's plugin
commit, and the publish's plugin refusals): get the owner's explicit OK again when the work starts.

**An `ssh` adapter.** rsync the commit's `site/` into a new release folder on the server, then switch a `current`
link in one step. Decided: a key for that site only, tied on the server to a small Offprint script so a leaked key
gets no shell; set-up makes the key; set-up does the server's side itself over the owner's admin login, showing
each command and asking first, with an undo; the server's host key is pinned in `site.json` and never learnt
during a publish; Caddy is documented first.

**Pigeonhole: comments on a static site.** Approved by the owner on 26 November 2026, and built in six stages; it is
still here because it has run on one real site only (the owner's own, on 27 November 2026). A visitor's browser encrypts a
comment to keys only the owner holds and posts it to one path of the site's own origin; the web server forwards it
to a store on a private network; the Mac fetches it over ssh, opens it when the owner asks, and hands it to
WordPress, where it waits in the moderation queue; an approved comment shows at the next publish. The parts:
`site.json`'s `pigeonhole` block (`lib/config.php`); the page (`plugin/offprint/src/Pigeonhole.php`, the two scripts
built from `pigeonhole/browser/`, `bin/check-site-pigeonhole.php` with `lib/html.php`); the store and its pull command
(`pigeonhole/server/store.js`, `pull.js`) and the script that sets them up on a server (`setup.sh`, printed by
`offprint pigeonhole print-server`, never run by the tool); the fetch (`lib/pigeonhole.sh`); `offprint collect`
(`bin/collect`, `lib/pigeonhole.php`) and `wp offprint import-submission`; the keys and the doctor (`bin/pigeonhole`,
`lib/pigeonhole-keys.php`); the agent's part (`bin/publish-agent`: a fetch on every wake, a collection when WordPress
asks); the admin bar's (`Comments_View.php`); and the publish's look at the live site after "Live"
(`check_live_comments` in `bin/publish`, with `bin/check-live-page.php`). `ADAPTER_PIGEONHOLE` is how an adapter says its host forwards the path,
and no adapter of the tool's sets it. Decided: fetched on a schedule but opened only when the owner asks; held
always; no email about a comment; avatars off; moderating asks for no publish; the visitor's address goes to the
store for a limit held in memory only. One security review of the whole was made before the real run (one important
finding, in the import: a bare address in a comment's words; fixed), and the real run was done with the owner, a
step at a time.

`tests/rehearsal.sh` is the nearest thing to a real run, and the place to try any change to this: real Caddy,
sshd, node, ssh, `age` and WordPress, in Docker. It found what the stand-ins could not (ssh runs the hop's command
through the owner's own shell, and zsh reads an unquoted `[%h]:%p` as a file pattern), which is the usual lesson
here: a stand-in is only as true as the last real run it was checked against. It also showed that a key's own
line in `authorized_keys` can't forbid a listening socket (`ssh -R /path`), which the reviewer suspected and no
reading could settle: hence the sshd rule the web server's commands now make.

The real run then found what the rehearsal could not, in the one part Docker never starts: the store under systemd.
The unit's `SystemCallFilter` left out a call node makes as it starts (`pkey_alloc`), so the store was killed at
every start; and the set-up script called it "running", having looked once, two seconds after a start, at a unit
systemd was starting again every five. Both are fixed, and `tests/pigeonhole.test.sh` holds the second with a
stand-in `systemctl`; but no test starts the unit under a real systemd, so a new node or a new systemd can do the
same again. After any change to the unit, or on a system it has not met, look at `systemctl status` a minute later.

The checks' reading of pages was replaced on 29 November 2026. The comment-form check had read pages with libxml's
HTML parser, which does not read HTML as a browser does, and a hand-written second reading chased the differences one
trick at a time. Two review rounds did not converge: each fix closed the crafted pages found, the next review found
more of the same kind, and the last round refused honest pages. So all three readers of a page
(`bin/check-site-pigeonhole.php`, `bin/check-site-addresses.php`, `bin/check-live-page.php`) now use `lib/html.php`, on
PHP 8.4's own HTML parser, and the hand-written reading is gone. Where the finished tree can't say what a browser did,
markers are put in the page and it is parsed again: the markers locate, the parser decides, and a page where that
can't be shown is refused. Don't grow a tokenizer back.

The WordPress filter that lets a plugin add starting addresses of its own, deferred until something needed it, is
built (`offprint_export_addresses`, 28 November 2026): a forms plugin's script loads files no page names.

**Forms, the tool's side (28 November to 4 December 2026).** A form made with a forms plugin travels as a comment
does, and is handed at a collection to the plugin that makes it. The tool's side is built and **no integration is**:
no forms plugin works yet, and forms have run nowhere real (`docs/reference.md` says what has run). The tool names no
forms plugin. An *integration*, a plugin of its own for each forms plugin, answers WordPress hooks that the tool's
plugin defines, and is the only code that knows a form's fields. The parts: on the page, `Forms.php` (in export mode,
on a site with a pigeonhole: a form's tag made unable to post, its description, its confirmation, a form it can't
show) and `Form_Description.php` (a description held to contract 1, with no WordPress function, so the check holds a
published one to the same rules); `Seeds.php`'s `offprint_export_addresses`; in the scripts, `form.js` (a
description read, what was typed checked) and `main.js`'s `submitForm`; `bin/check-site-pigeonhole.php`'s rules 5 to 8;
on the Mac, `lib/pigeonhole.php`'s second kind, `form`, at a size of its own (32768 bytes; a comment is 8192), which
the store, its pull command and the fetch take; the hand-off (`Form_Import.php`: the filter `offprint_import_form`,
asked as no user, its answer read as data, the import's last line its own) and `bin/collect`'s answers for a form; the
counts of each kind in the admin bar (`Comments_View.php`) and the notification (`lib/notify.sh`, a fixed list of
channels with one in it). Decided: a form is opened only when the owner asks, as a comment is; no email about one in
this build; a form is kept as held, spam, or "problem" (kept, though it did not pass the form's own checks: the
visitor was told it was sent; the owner's decision of 28 November 2026); one no active plugin answers for
(`unhandled`) waits in the spool, and never stops a run. Not built besides any integration: checking a submission on
the Mac against the form as it was published, and a look at the live site that seeks out a form's page.

## Search on the static site

Search is built (8 December 2026): run in the suites and under the themes in `docs/reference.md`'s table, not yet in a
browser or on a real site. `docs/reference.md#search` says what it does; `docs/known-limitations.md#search` what it can't.

- **Where it lives.** WordPress's side is `plugin/offprint/src/Search.php` (the slug `search` kept free; `/search/` and
  its versions; the probe's output), `Search_Text.php` (what needs no WordPress function: the index, the plural table,
  which address is which file) and `Search_Forms.php` (which forms are search forms, and what they send besides the
  words); `Command.php` has `search-probe` and the export's second pass, which asks for the files after the crawl. The
  Mac's side is `lib/search.php` (the reading of the probe's folder and the files' shapes) and `bin/check-site-search.php`.
  The browser's is `plugin/offprint/search/` (four hand-written modules; hashes held by `tests/search-browser.test.js`).
- **How a publish now runs it.** Before the export, `bin/publish` runs `wp offprint search-probe`; WordPress writes the
  search page's versions into the one folder it can write, the publish moves that folder out of its reach and reads it
  with `lib/search.php`, and decides search on or off. It tells the export (`--search=`) and `bin/check-site`
  (`CHECK_SITE_SEARCH`). The decision is made on the Mac, before the export, because the tool never edits a saved file:
  forms must be pointed at `/search/` as each page is made.
- **The region idea.** The script doesn't know a theme. It compares the page for no words with a version of it for the
  right number of results, finds the smallest element that holds every difference (one rule, written twice: `region.js`
  and `lib/search.php`, tested on the same fixtures), and swaps that element for the version's. A theme whose search
  page has no such place, or two, or one that holds a script, is unreadable: search is off, said plainly. A search box
  outside the results that holds the words (an attribute among `value`, `placeholder`, `title`, `alt`, `aria-label`,
  empty on the empty page, exactly the stand-in word on the version) is a token slot, no difference: the script fills it
  in the live page, where its value is still the file's. A wide region (the whole wrapper) still works but replaces the
  theme's menus with copies. In the live page the script finds the region level by level, pairing the file's elements
  with the page's of the same name by their order (by name and attributes where another script put one of that name in),
  never guessing: the Mac's rule is about the files, this is the script's alone. It keeps an `id` a script gave the
  region or an element in it (WordPress's skip link target before 7.0), on the version's element at the same place. A
  numbered id (WordPress's one counter for a request: a Search block's `for` and `id`) is no difference either. "Show
  more results" is a small page whose head carries the button's own styles, added to the page as a version's are. The
  probe stands two posts in for results, the newest whose result can be shown, so it judges the theme, not a post.
- **What can go wrong.** A theme that can't be read (a warning, no search). A page or route of WordPress's own at
  `/search/` (an error: rename it). A post whose result holds what can't be shown safely: the block holding it is
  dropped (an embed shows as its address) and the post is still found; it is left out, with a warning naming it, only
  when that can't be done (a script or a frame in classic content). A very large site (the
  index is one file; the export stops if WordPress won't keep it). A change to `main.js`, `match.js`, `region.js` or
  `forward.js` without its hash in `tests/search-browser.test.js`. A change to the region rule in only one of its two
  places. WordPress before 6.5 (search off). The static search stands on WordPress's own matching rules, which `e2e.sh`
  compares search by search: a WordPress update that changes `WP_Query`'s search is found there, not by users.
- **What is not built, or not yet seen.** A browser has run the script once only (Chrome, on two throwaway exports, on
  WordPress 7.2: `docs/reference.md`'s "What has been tested" says what was seen and what was not); no real site has
  used it. A search address with a path (`/search/WORDS/`). Typo tolerance or ranking (by decision). Media, comments or taxonomies in the results.

## Known gaps, as of 4 December 2026

Check each is still true before relying on it or fixing it.

- With shell tracing inherited through `SHELLOPTS`, `bin/check-site`'s trace ends up among a publish's warnings in
  `var/status.json`. Cosmetic. (An inherited `allexport` used to make this fatal on Linux, where no program can be
  started while one environment string is over 128 KiB; `lib/site.sh` now turns `allexport` off first thing.)
- One timing case in `tests/secret.test.sh` fails when the suite runs beside the two slow suites. Run it alone.
- With "discourage search engines" on, the exported `robots.txt` still names `wp-sitemap.xml`, which gives an
  extra warning.
- A sitemap in plain-text form is saved but not read for addresses.
- `bin/publish` says "GitHub" whatever host `origin` is on, and "Couldn't reach GitHub" when there is no `origin`.
- Two `offprint new` runs before the first site's host set-up pick the same address and ports. Host set-up
  refuses the clash; `new` says so.
- Never run for real: `offprint new`'s address prompt, `docs/getting-started.md`'s `gh repo create` line, and a publish started
  by the agent while the login Keychain is locked.
- Tried with Docker Desktop only. One SEO plugin measured (`tests/compat-seo.sh`; `docs/reference.md` has the table).
- `wp-content/` (uploads, themes, plugins) is committed unencrypted; only the database backup is encrypted.
- `offprint backup restore` replaces the database and nothing else: it does not rewrite addresses inside content (it
  prints the command to consider), and `wp-content/` comes back from git, not from it. Its `--from` a readable dump
  has been run on a real site (26 November 2026, bringing an existing WordPress's database in); restoring from the
  committed, encrypted backup has been run only on a throwaway site (`tests/restore-real.sh`).
- Run for real on 26 November 2026, on two sites of the owner's: a publish with the encrypted backup, `offprint backup
  verify` at a terminal, and a whole move of an existing site onto the tool (a site's own adapter for a
  push-then-workflow deploy, `host-setup`, `setup-wp`, the restore, a publish to "Live", and a publish started by the
  agent). It showed four rough edges, since fixed (a publish's warnings were not printed at the terminal; set-up
  left its own publish request waiting; set-up said nothing of the plugins WordPress's image adds; set-up printed
  WordPress's `HTTP_HOST` complaint), and one that is not:
  - A publish in which only the database changed still commits a whole new encrypted backup, which git cannot store
    as a difference: a site's repository grows by the backup's size each time. The fix is a second place to send the
    backup, which is not built.
- `offprint setup-wp` names the plugins WordPress's image added but deletes none: a first publish commits them unless
  the owner runs the line it prints.
- The backup can only be sent to the site's own repository (`backup.to` is `repo`). `bin/publish` makes it in one
  step and sends it in another, so that a second place is an addition.
- Pigeonhole: an address of the site's own in a comment's words is replaced at import with "[a link to this site]"
  (a link to a page that isn't there, or the local host name, would fail every publish once the comment was
  approved). So a commenter can't link to another post of the site: the owner can put the link back when moderating.
  What is replaced is what the import can see: a host name written some other way than with dots or their four
  encodings is not replaced. It is no link either: the import makes a link of each bare address itself (WordPress's
  `make_clickable`) and keeps only an address that is plainly another site's, and export mode links nothing more in
  a comment the import made. (Before 27 November 2026 WordPress linked such a spelling when it showed the comment,
  and one approved comment failed every publish: seen in the throwaway WordPress.) So a bare address the owner adds
  to an imported comment when moderating is not linked on the static site: write it as a link. An email address or
  an `ftp` one in a comment's words stays as words. Comments made any other way are linked as WordPress always has.
- Pigeonhole: a submission that WordPress, the check or the sorter fails on (not refuses), or a form waiting as
  `unhandled`, stays in the spool and is tried again on every run, with a `problem:` line each time, until it is taken
  or the owner moves it out by hand: nothing ends its wait.
- Pigeonhole: `lib/pigeonhole.php` refuses a submission sent more than 30 days before it was fetched ("it was sent
  more than 30 days ago"): what the 30 days stop is one sent long ago and held back before it reached the Mac. They
  are counted from the fetch (the owner's decision, 4 December 2026), not from the collection: every collection opens
  and checks again what waits, and before then a form waiting as `unhandled` was refused on its sender's thirtieth day
  while it waited. The fetch's time is the spool file's modification time: the fetch writes the file and renames it
  into the spool, by the Mac's own clock, and nothing after changes it (a move to `done/` or `rejected/` keeps it).
  `bin/collect` hands it to the check and the sorter (`check FETCHED`, `sort FETCHED`: digits only, else counted from
  now; a time ahead of now is counted from now). A `ts` more than 5 minutes after that time is dated at it (nothing is
  sent after the Mac holds it). `tests/fetch.test.sh` holds that the spool file's time is the fetch's, not the store's:
  a copy that kept the server's time would let a store backdate a submission past the 30 days. So a file whose time
  is changed by hand is counted from that time, and one copied into the spool by hand, from the copy. A file taken
  after a long wait is removed from `done/` at the next collection (that is emptied of files fetched more than 30
  days ago).
- Pigeonhole: the import loads the site's plugins and theme (the owner's decision: a post type a plugin registers
  must take comments). So a plugin that sends new comments to a service of its own is handed imported ones too, and
  nothing warns the owner of it yet. `offprint setup-wp` names the plugins WordPress's image adds (one such service's
  among them) but deletes none.
- The search for the local host name in `bin/check-site` reads bytes, so it does not see one in a feed or sitemap
  written in UTF-16 (the address check reads those with the XML parser; a page or stylesheet in UTF-16 is refused).
  The exporter's own refusal of the local host name reads bytes too.
- Pigeonhole: the store gives a request four seconds and reads four at once from one sender, but many senders each
  trickling a body can still fill its 200 places for a while. The web server must hand it a request only once it has
  the whole body: the printed Caddy lines do (`request_buffers`, 33074 bytes since forms), and another web server
  must too.
- Pigeonhole: the script that encrypts a comment or a form is 145,361 bytes (54,391 compressed with gzip; before forms,
  138,900 and 52,025), and the loader 1,890 bytes (908 compressed; before, 860), measured on 4 December 2026: the age
  library brings parts a submission never uses. It loads only when a visitor first touches a form. What it says about
  a comment is in English only, and written into the script; what it says about a form is the forms plugin's own
  words, from the form's description.
- Pigeonhole: the two scripts' addresses carry no version, so a host or a browser that keeps an old copy keeps it
  until its own cache lets go.
- Pigeonhole: `bin/check-site-pigeonhole.php` reads every page again after the address check. Each check parses a
  page with a noscript several times over (for the reading by a browser that runs scripts), and on a site with
  comments the comment-form check parses a page with a template or a mark once more for each reading. A site of many
  thousands of pages will feel it.
- Pigeonhole has run whole on one real site, once (27 November 2026; `docs/reference.md` lists what ran), and in
  Docker (`tests/rehearsal.sh`). The store's unit has started under one systemd only (255, Ubuntu 24.04, node 18.19):
  no test starts it under a real one. Never run for real: the per-address limit with a proxy in front of the web
  server (posts arrive through one; that the store counts the visitor's address and not the proxy's was not shown),
  a fetch started by the agent while the login Keychain is locked, a comment opened with the recovery key, a reply
  to a comment, and the things the pull key must not get, asked of real servers (the rehearsal asks its own).
- Pigeonhole: a site with the block that publishes no page with the pigeonhole's block (every post's comments closed,
  or a theme that prints no form, and no form of a forms plugin's) is told nothing by the publish: there is nothing for
  the look at the live site to look at, and no line says so.
- Pigeonhole: a fetch makes one ssh connection for each file it takes and another to remove it, through the jump.
  Fine for a blog; a site that gets hundreds between fetches will want one connection for all.
- Pigeonhole: a file on the store that is not what its name says is left there and counted at every fetch until the
  store's 30 days are up; nothing removes it sooner but the owner.
- Pigeonhole: there is no command to replace the daily key (a new one can be added beside the old by hand), and no
  second site has been set up on one store's machine, though the server is laid out for it.
- Pigeonhole: the publish's look at the live site after "Live" asks for one page; a host that serves different
  bytes to different visitors, or changes another page, is not seen.
- Forms: no integration is built, so no forms plugin works. The one there is, `tests/fixtures/forms-standin/`, is a
  test's, with no forms plugin behind it.
- Forms: no browser has run the forms part of the two scripts. Every test of them is node with a fake page
  (`tests/fixtures/fake-dom.js`), `tests/pigeonhole-real.sh`'s and `tests/rehearsal.sh`'s forms included. A form has
  travelled the store, the fetch and a real WordPress in one run only in Docker (`tests/rehearsal.sh`, since 4
  December 2026): sent by the committed script in node on a fake page, through the real Caddy, store and ssh, and
  handed to the stand-in integration, not to a real forms plugin. None has on a real site. The store on the owner's
  server takes a comment's sizes only until it is installed again (`docs/reference.md` says what the owner must do).
- Forms: the look at the live site after "Live" takes the first page, by name, that carries the pigeonhole's block:
  a comment form's page or a form's, whichever comes first. It never seeks out a form's page, its warnings speak of
  "the comment form" whichever it found, and it does not ask for the page a form's redirect leads to.
- Forms: the store, and whatever sees a submission's size on its way (the web server, the host, a proxy), can tell a
  form from a comment: each kind is padded to a size of its own. Nothing more of it shows.
- Forms: the script's checks are a courtesy and can refuse what the forms plugin would take: an email address
  `a@b`, a number written `1e5` or with a decimal comma, a web address without `https://`. Such a value can't be sent
  at all. They also pass what the forms plugin may refuse, which only the integration's own checks meet, at a
  collection.
- Forms: the loader stops only a marked form's `submit`. A forms plugin's own script that sends values by itself on
  another event (a send bound to a button's click, "partial entries" or abandonment tracking on a change, save and
  continue) would post what a visitor types, readable, to the site's origin or anywhere else; the checks read what
  WordPress printed, not what a script does once loaded. Meanwhile the contract helps that script load
  (`offprint_export_addresses`). Switching such features off is the integration's, and nothing guards against it.
- Forms: where a hidden input shares a name with a described control (`<input type="hidden" name="consent" value="0">`
  before `<input type="checkbox" name="consent" value="1">`), `reading()` in `main.js` takes the first element's
  value, so the visitor's tick is not what is sent (read, not run). To be settled before the first integration.
- Forms: `Form_Description::checked()` takes a `one-of` given as `inputs` (the script then sends every input of it that
  holds something) and a `number` whose `min` is above its `max` (no number filled in then passes).
- Forms: a tag handed to `offprint_form_tag` that is not one whole opening form tag comes back `''`, but a description
  given before it stays on the page, and `bin/check-site` refuses the publish with a line that blames the page ("carries
  a description of a form ... that is not on the page"), where `offprint_form_unsupported` would have given a warning.
- Forms: the import writes its answer's line straight to standard output (`WP_CLI::line`), while what a plugin printed
  into an output buffer it opened before the import asked is flushed after it, as the process ends. The last line can
  then be that output, and the answer is read as no answer: the file stays, and the next run is answered `already`
  (by an integration that keeps the ids it took, as it must; read, not run; true of a comment's import before forms
  too).
- Forms: a site rolled back to a plugin copy older than forms answers a form `refused` (its import reads no more than a
  comment's length, "it is longer than a submission"), so the form goes to `rejected/` rather than waiting.
- Forms: a press that does nothing says nothing. A marked form with no description, or two, or on a page with no
  pigeonhole block, is not wired, and its submit is stopped without a word; so is a press while another form on the
  page is being sent, and a press of a form already sent.
- Forms: `bin/check-site` does not hold a description's names or containers to the form's controls. A described name
  the form has no input of is never sent, not even asked for when it is required; an input not described is never
  read.
- Forms: a choice of several under one name (a list that takes more than one, checkboxes that share a name) can't be
  described: a description that gives an `any-of` one `name` is dropped, and the form is not shown
  (`bad-description`). An integration that described such a list as a `one-of` would have the script send only the
  first value a browser gives for that name (read in the code, not run).
- Forms: an integration's answer must be exactly one of the contract's shapes (a `ref` an integer, a `why` of its
  pattern). Anything else is no answer: its forms wait in the spool, and two in a row stop a collection.
- Forms: `bin/collect` reads the import's last line on standard output. The import makes that line its own whatever
  an integration prints, throws or exits with; but code in the import's process can still write to standard output
  itself and then end the process (or add a shutdown function or buffer handler of its own after the import's), and
  that line is read. Any plugin the import loads could do the same for a comment.
- Forms: the import loads the site's plugins and theme for a form too (the integration is one of them). Any plugin it
  loads can hook `offprint_import_form` and read every form's values; and whatever the forms plugin does as it makes
  an entry (a notification, a feed) is the integration's to turn off, since the tool turns nothing off for a form.
  What the import does to make a comment safe (held, its HTML filtered, its links held to rules) is not done for a
  form: sanitising each value is the forms plugin's, through its integration.
- The checks' reading of pages (29 November 2026): what a template holds is not read as a tree (PHP builds no shadow
  root). On a site with comments a template that holds a form tag, `formaction`, a mark, a `srcdoc` or a noscript tag is
  refused instead; the address check reads a template's content again from the parser's serialization of it, which a
  crafted page can make differ from its source, and applies a `<base>` inside a template to what it reads there, which a
  browser ignores (so an address there can be read as another site's, and not reported).
- The checks' reading (29 November 2026): the parser follows the standard of the day, and a browser that doesn't is
  modelled only for a select. Some browsers stop nesting elements at about 512 deep, which the standard doesn't ask,
  and the check doesn't model.
- The checks' reading (29 November 2026): a page of dense markup takes about 115 bytes of the comment-form check's
  memory (the process's) for each byte of page. Measured on the Mac, on a site with comments: a page of small
  elements of about 10 MB was read in about 4 seconds, and one of 11 MB stopped the check for memory; the address
  check read one of 13 MB, and not one of 20 MB. Either way `bin/check-site` says the check could not run, and the
  publish fails.
- The checks' reading (29 November 2026): each file is given a time to be read in (10 seconds, and 2 more for each
  megabyte), since the parser's time grows with the square of how deep a page nests. A page nested 200,000 deep is
  stopped after about 14 seconds, and the check could not run.
- Older than the new reading (29 November 2026), two closed since (4 December): a frame's `srcdoc` holding a form, a
  mark or another `srcdoc` is refused on a site with comments, and a page with an ESC byte (ISO-2022-JP's escapes) on
  any site. Still open: a document a page embeds by a `data:` address is not read by the comment-form check (it is
  another origin's, as a frame from another site is); a page that names another encoding than UTF-8 in a meta is read
  as UTF-8, where a browser honours the meta when the host names no charset; a file a browser shows through an XSLT
  stylesheet is read as it is written; only the files the checks name are read (`.shtml`, `.xht` and some files with
  no extension are not).
- The new reading of pages has run in the hermetic suites and `tests/e2e.sh` on the Mac, under PHP 8.4.28, and on no
  real site. CI runs it from 4 December on PHP 8.5 from `ppa:ondrej/php` (Ubuntu's own reads HTML by an older
  standard, and the checks refuse it). No browser has been put beside the check on any page.
- There is no release tag yet.

## Working with the owner

- **Decisions that are the owner's:** anything on a real account (the host, GitHub settings, the Keychain), any
  merge that changes what the tool promises, and removing or weakening a defence. Ask, with a recommendation.
- **Real runs are done together.** The agent prepares; the owner runs the step that touches something real, and
  pastes back what was printed. Give exact commands to copy, one step at a time, and say what each should print.
  If a file needs editing for a test, edit it yourself and say how it will be put back.
- **Keep builds short.** One implementer, tests first, only the suites the change touches while working, the full
  run once, one focused review. A small fix after that review is read by whoever is coordinating, not sent round
  again. Minor findings go on a list.
- **Say what is not verified.** A report that separates "ran and passed" from "read and looks right" from "not
  tried" is worth more than a confident one.
- **`main` is public and never rewritten.** Work on a branch, wait for CI, then fast-forward.
