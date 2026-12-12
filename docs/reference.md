# Reference

Everything about Offprint in detail: `site.json`, the database backup and restoring it, every command, the hosts, the
one privileged step, sitemap plugins and the tests. New here? Start with [getting-started.md](getting-started.md).

Run `offprint` from inside a site folder, or set `OFFPRINT_SITE` to it. A site folder holds `site.json`, `site/` (the
static copy), `wp-content/`, `backup/` (the database dump, encrypted), `var/` (status, log, export and inbox; not
committed) and `local/certs/` (the local TLS certificate; not committed).

## site.json

`site.json` is data. `lib/config.php` is the only code that parses it. It must be a JSON object of at most 64 KB, not a
symlink, with no repeated key and no key that is not in the table. Every problem is reported at once, one line each,
starting `site.json: "<field>"`.

| Field | Required | Rule | Default |
| --- | --- | --- | --- |
| `format` | yes | The integer 1. A higher number is refused as newer than this Offprint. | none |
| `name` | yes | Lowercase letters, digits and dashes, starting with a letter, at most 31 characters. Not `offprint-e2e`. It is the Docker compose project name. | none |
| `public_url` | yes | `https://` and a lowercase hostname: no port, path or trailing slash. | none |
| `local_host` | no | A lowercase hostname with at least one dot, different from the public host. | `wp.local` |
| `local_ip4` | yes | `127.a.b.c`, each part 0-255, no leading zeros, not `127.0.0.1`. | none |
| `local_ip6` | yes | A unique-local `fdXX:...` address with `::` before its last group, lowercase, in canonical form, like `fd00::9`. | none |
| `tls_port` | yes | A JSON integer, 1024 to 65535. | none |
| `http_port` | yes | A JSON integer, 1024 to 65535, different from `tls_port`. | none |
| `agent_label` | no | Letters, digits, dots and dashes, starting with a letter or digit, at most 100 characters. | `local.offprint.NAME.publish` |
| `daemon_prefix` | no | The same rule as `agent_label`. | `local.offprint.NAME` |
| `backup` | no, but a publish refuses without it | Who the database backup is encrypted to: an object, `{"recipients": ["age1…"]}`, with one or two age public keys (each `age1` and 58 more characters), not the same one twice. Its only other key is `"to"`, where the backup is sent: `"repo"` (the site's own repository) is the one place there is. | none |
| `pigeonhole` | no | Comments (see [Comments](#comments-pigeonhole-what-is-built)), and a forms plugin's forms ([Forms](#forms-the-contract-for-a-forms-plugins-integration)): an object, `{"path": "/_pigeonhole", "recipients": ["age1…"]}`. `path` is a slash and one name of 1 to 40 lowercase letters, digits, dashes and underscores; `recipients` is one or two age public keys, not the same one twice. Where its server is, for the fetch, is four more members, all or none: `server` (the store's address on the private network) and `server_host_key`, `jump` (the web server's own address, never the site's public name) and `jump_host_key`. An address is IPv4, or IPv6 in its shortest lowercase form, never a name; a host key is that machine's Ed25519 ssh host key, as `ssh-ed25519`, a space and its 68 characters. Optional with them: `server_port` and `jump_port` (ssh's, 22) and `store_port` (the store's own, 8788; 1024 or above). | none |
| `adapter` | no | The site's host adapter: an object, `{"name": "NAME", ...}`. NAME is lowercase letters, digits and dashes, starting with a letter, at most 41 characters: an adapter in the tool's `adapters/`, or else in the site folder's own `adapters/`, committed. Its other keys are the adapter's settings, at most 20, each named with lowercase letters, digits and underscores, starting with a letter, at most 41 characters, and each a string of 1 to 200 letters, digits and `. _ : / @ + = -`, or an integer from 0 to 2147483647; the adapter checks them itself. | `{"name": "none"}` |

A hostname is at most 253 characters, each label at most 63. An example:

```json
{
  "format": 1,
  "name": "example",
  "public_url": "https://www.example.com",
  "local_host": "mysite.local",
  "local_ip4": "127.0.0.9",
  "local_ip6": "fd00::9",
  "tls_port": 4999,
  "http_port": 4998,
  "backup": {"recipients": ["age1qqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqq"]}
}
```

## The database backup

Every publish dumps the site's database and commits it, so the site's repository is a backup of the whole WordPress:
posts, drafts, settings and comments are nowhere else but on your Mac. The dump holds drafts, password hashes and
email addresses, so it is committed only encrypted, as `backup/db.sql.age`, with [age](https://age-encryption.org) to
the public keys in `site.json`. A publish needs no secret for this, and Offprint never stores the private key: the
backup is for the day the Mac is lost, and a key kept only on that Mac would be lost with it.

To set it up:

1. `brew install age`.
2. Run `age-keygen`. It prints a private key (a line starting `AGE-SECRET-KEY-`) and its public key (`age1…`). Save
   the private key in your password manager. Do not keep it in a file in the site folder, and do not commit it.
3. Add the public key to `site.json`, and commit it:

   ```json
   "backup": {"recipients": ["age1…"]}
   ```

   A second public key in the list is a spare: the backup then opens with either private key. Whoever loses every
   private key has lost the backup; nothing can open it then.
4. After a publish, `offprint backup verify` asks for the private key (it is not shown as you paste it, and is not
   stored), and says whether the backup in the last commit opens with it and is a whole dump. Run it once now, and
   again whenever you change the keys: it is how you find out a backup is no use before the day you need it.

A publish refuses, before exporting anything, when `site.json` has no `backup` block or there is no `age` on the PATH.
When the database has not changed since the last publish, and nor have the recipients, the committed backup is kept
as it is (age's output differs every time, so encrypting again would make a commit of every publish).

**A site made before the backup was encrypted** must be given a `backup` block before its next publish. That publish
takes the readable `backup/db.sql` out of the commit and the folder, and warns once that earlier commits still hold
it: a publish never rewrites history, so whether to remove it from the repository's past is yours to decide.

**Restoring.** In the site folder, with its WordPress running, `offprint backup restore` replaces the local
WordPress's whole database with the backup in the last commit. Its users and passwords become the backup's.

1. It asks you to type the site's name (`--yes` skips the question), then for the private key, which is not shown.
2. It reads the backup through once, and goes no further unless it opens with your key and is a whole dump.
3. The database as it is now is dumped and kept, encrypted to the keys in `site.json`, as a new file in
   `var/before-restore/`. If that can't be done, nothing is replaced.
4. The database is replaced, and WordPress's own address is set to the site's local one.

It ends with one `ok:` line, or one `problem:` line saying what to do. If the import itself fails, the database is
left empty, and the line gives the exact command that puts the last one back:
`offprint backup restore --from var/before-restore/DATE-TIME.sql.age`. Each restore keeps a new copy, and never
writes over or removes an earlier one: delete old ones yourself when you no longer want them. (An empty database is
not kept.) A restore never runs beside a publish; one that is killed outright can leave `var/publish.lock` behind,
and a publish takes a lock over once it is 30 minutes old and its process is gone. If the
site's publish agent is installed, a publish that WordPress asks for runs straight after one, on the restored
database, and the command says so.

On a new Mac: clone the site's repository, run `offprint host-setup` and `offprint setup-wp` (which makes an empty
WordPress), then `offprint backup restore`. To restore an earlier commit's backup, write it to a file outside the site
folder first (`git show COMMIT:backup/db.sql.age > FILE`) and name it with `--from FILE`.

## Bringing an existing WordPress's database into a site

`offprint backup restore --from FILE` takes a dump file in place of the site's own backup: a readable `.sql` dump, or
an age file encrypted to your key. That is how the database of a WordPress that lived somewhere else comes into a new
Offprint site:

1. Make the site as in [Getting started](getting-started.md), up to `offprint setup-wp`, and give it its backup key.
2. Export the other WordPress's database to a file (`mariadb-dump`, `mysqldump`, `wp db export`, or its host's export),
   and keep that file outside the site folder's `wp-content/` and `var/`.
3. `offprint backup restore --from FILE`. A dump must end as `mariadb-dump`'s and `mysqldump`'s do
   (`-- Dump completed`); for a whole export from a tool that ends another way, add `--unchecked`.
4. It sets WordPress's own address to the site's local one, and when the dump came from another address it says so
   and prints the command that changes the addresses inside posts:
   `offprint wp search-replace 'OLD' 'https://LOCAL' --skip-columns=guid`. It does not run it: look first.
5. Copy the other WordPress's uploads, themes and plugins into `wp-content/` yourself; a restore replaces the
   database only. A dump whose tables have another prefix than `wp_` is imported but can't be read; the command
   says so, with the way back.

`wp-content/` (uploads, themes, plugins) is committed as it is, not encrypted.

## Commands

`offprint help` prints this list:

```
usage: offprint COMMAND [ARGS...]
  offprint new NAME [--public-url URL]       make a new site folder, NAME, here: its site.json (with addresses and
                                             ports no other site set up on this Mac uses) and .gitignore, committed
  offprint publish [--dry-run] [--no-push]   export the site, check it, commit it with a backup, push it, and have
                                             its host adapter make it live
  offprint agent                             what launchd runs when WordPress asks for a publish
  offprint wp ARGS...                        WP-CLI in the site's WordPress (offprint wp option get home)
  offprint compose ARGS...                   docker compose for the site (offprint compose up -d)
  offprint setup-wp                          make the site's local WordPress
  offprint install-agent [--force] [--remove | --print]
                                             the launchd agent that publishes when WordPress asks (yours, not root's)
  offprint host-setup [--print] [--adopt]    give the site its addresses, name and ports 443/80 on this Mac (as root:
                                             it prints the sudo line to run; --print shows every change, as you;
                                             --adopt: the same site, moved to a new folder, takes its set-up over)
  offprint host-undo [--print]               take this site's host set-up away again, and nothing else
  offprint check DIR                         run the export checks on DIR, as a publish runs them (the site's hosts,
                                             and its adapter's file names and limits)
  offprint backup verify                     check that the committed database backup opens with your key (asks
                                             for the key; it is never stored) and is a whole dump
  offprint backup restore [--from FILE] [--unchecked] [--yes]
                                             replace the local database with the committed backup's (or a dump
                                             file's), keeping an encrypted copy of the one it replaces
  offprint collect [--no-fetch | --fetch-only [--notify]]
                                             fetch what the site's pigeonhole holds, and take it into WordPress,
                                             held for moderation (--fetch-only: fetch, and open nothing; needs a
                                             pigeonhole block in site.json)
  offprint pigeonhole keys                   make the site's two comment keys in the login Keychain (the daily key
                                             and the pull key), and print their public halves
  offprint pigeonhole print-server web | store WEB_ADDRESS
                                             print what you do on the web server, or the script you run on the
                                             store's machine (Offprint runs neither)
  offprint pigeonhole doctor                 check the whole path a comment travels, with a test submission: one ok
                                             or problem line each (exit 0 only when all are ok)
  offprint adapter setup [--yes]             set up on this Mac what the site's host adapter needs (each step says
                                             what it will do, and asks first; --yes: yes to each)
  offprint adapter doctor                    check what the site's host adapter needs, and the live site: one ok or
                                             problem line each, changing nothing (exit 0 only when all are ok)
  offprint help                              this list
```

### `new`: what it picks

`offprint new NAME` asks for one thing, the public address (`--public-url URL` answers it without a prompt): the
address the site will be served at. Every link in the published copy points there, so settle it first: WordPress takes
it when its container is made (`setup-wp`). To publish to Cloudflare Workers, that is the Worker's address: its
`workers.dev` address, say, `https://my-site.SUBDOMAIN.workers.dev`, with your account's `workers.dev` subdomain,
which Cloudflare's dashboard shows.

The name is the site's Docker compose project name, so it is refused when Docker has a project of that name, or a
volume called `NAME_db` or `NAME_wordpress` (when Docker can't be asked, it says so and goes on: `setup-wp` asks again
before it starts anything).

It picks the rest so that no site whose host set-up is done has them: `local_host` is `NAME.local` (refused when
`/etc/hosts` names it already); `local_ip4` is `127.0.0.N`, the lowest N from 2 that is neither on `lo0` nor in
`/etc/hosts` and whose two ports nothing listens on; `local_ip6` is `fdXX:XXXX:XXXX::N`, a unique-local prefix of 40
random bits made for this site, and the same N; and the ports are `4000 + 100 × N + 43` (`tls_port`) and `+ 80`
(`http_port`). It reads no other site's folder: a site made with `new` whose `host-setup` hasn't run yet is not on
`lo0`, in `/etc/hosts` or listening, so the next `new` can pick the same values. Run `host-setup` for each site before
you make the next. When `lo0`, `/etc/hosts` or the ports can't be read, it says so and goes on. `host-setup` checks
every value again and refuses a clash; then change `local_ip4`, the last group of `local_ip6` and the two ports in
`site.json` by hand (to another N's, say), and run it again. Without a git identity (`git config user.name` and
`user.email`) the two files are left uncommitted, and it says the two commands that commit them. It ends by saying
what it wrote and what is left:

```
$ offprint new mysite --public-url https://www.example.com
Made mysite: a git repository on main, holding site.json and .gitignore, committed as "A new site".
In its site.json:
  name        mysite
  public_url  https://www.example.com
  local_host  mysite.local
  local_ip4   127.0.0.2
  local_ip6   fd12:3456:789a::2
  tls_port    4243
  http_port   4280
Next, in this order:
  cd mysite
  offprint host-setup          (prints the sudo line to run)
  offprint setup-wp
  offprint publish --dry-run
Before the first publish (a dry run too), give the site a backup key:
  age-keygen                 # prints a private key (AGE-SECRET-KEY-…) and its public key (age1…)
  # keep the private key in your password manager, not on this Mac alone
  # then add to site.json:  "backup": {"recipients": ["age1…"]}
Run offprint host-setup for this site before making another: until then its address and ports are not yet taken on this Mac.
To publish to a host, add an adapter block to site.json: see the README.
```

### `new`: what it refuses

`new` runs outside every site folder, and makes nothing outside the folder it runs in. It refuses, in one line and
before anything is made (exit 2): a name `site.json` would refuse, `offprint-e2e`, or one ending in a dash (`NAME.local`
couldn't be a host name); a `./NAME` that is there already, of any kind; a folder inside a site folder or a git
repository; no `git` or `php` on the PATH; a name Docker has a compose project or volume of, or that `/etc/hosts`
names as `NAME.local`; no public address (with stdin not a terminal, `--public-url` is needed: this one prints the
usage line, then its one line). It makes the folder under a private name beside `./NAME` (`.NAME.new.XXXXXX`), checks
`site.json` with `lib/config.php` (a public address it refuses: its line, exit 2), commits, and only then renames it;
on a failure (exit 1) or Ctrl-C it removes it, so it leaves a whole site folder or nothing. It commits only with an
identity git has been given (`user.name` and `user.email`), never one git would guess from this Mac's user and host
names.

### `setup-wp`

`setup-wp` needs `mkcert` (with `mkcert -install` done) and Docker. It asks for an admin user name, email address and
password, or reads `WP_ADMIN_USER`, `WP_ADMIN_EMAIL` and `WP_ADMIN_PASSWORD`. The password is never stored. On a
WordPress it has just installed (WP-CLI said "Success:"; never one it found installed), it deletes post 2 when that is
WordPress's untouched Sample Page (a page with the slug `sample-page`, its `post_modified` its `post_date`). On any
run, when HEAD doesn't have the plugin yet, it commits exactly `wp-content/mu-plugins/offprint.php` and
`wp-content/mu-plugins/offprint` as "Offprint's plugin" when the site folder is the top of its git repository, nothing
is staged and git has an identity; else it says what to do. What it commits is the tool's own `plugin/`, byte for
byte, never the copy in `wp-content/`, which WordPress can write: when the copy then differs from the commit (a file
WordPress changed or added there), it says so, naming the paths, and a publish refuses until the copy matches. A
plugin in HEAD that isn't this Offprint's (an older one) is left as it is, and it says the command that would replace
it (a publish refuses until it is replaced, and says the same command). Every command that runs Docker compose
(`setup-wp`, `compose`, `wp`, `publish`) first asks Docker about the compose project of the site's `name`, and refuses to go on (exit 2, naming what it found) if a container of that
project was made from another folder, or if a volume of that project, or a volume called `NAME_db` or `NAME_wordpress`
(the names compose would mount) however it was made, lacks either label Offprint gives its own: `offprint=1` and
`com.docker.compose.project=NAME`.
When Docker isn't running, `setup-wp`, `wp` and `compose` (but for `compose ps`) say so and stop; `publish` fails with
"WordPress isn't running".

It copies the plugin into `wp-content/mu-plugins/`. The Sample Page goes because it links to `/wp-admin/`, a link the
checks refuse; the plugin is committed because a publish refuses while the plugin copy has uncommitted changes. Those
are the two traps of a first publish, and it says each in a line.

WordPress ships with a plugin or two, which its container puts into `wp-content/plugins/`: set-up names any that
appeared, with the command that deletes them, since a publish commits whatever is there. And it removes the publish
request that installing WordPress itself made, so nothing is published until you say. It ends with
"Done: https://mysite.local/  (admin: https://mysite.local/wp-admin/)".

The WordPress image is the official one with three things added (`templates/wordpress/Dockerfile`): WP-CLI; `pngquant`,
which a plugin may run to make PNG images smaller without sending them anywhere; and an upload limit of 64 MB a file
(PHP's own is 2 MB). A site made before one of them was added takes it when its image is built again, while nothing is
being published: `offprint compose up -d --build --wait wordpress`. Its content and database are not in the image, and
stay.

### `publish`

Without `--no-push`, a publish needs the site repo on `main` and an `origin` it can reach: it asks `origin` about `main`
before it exports anything, and with none it stops ("Couldn't reach GitHub to check main; see var/publish.log"). With
one it commits and pushes, then has the site's host adapter make the commit live, and asks the live site until it
serves this publish (for `cloudflare-workers`, 60 seconds at most); with no host set up it ends once it has pushed.
`--no-push` stops after the commit, on any branch.

### `check`: how a page is read

`offprint check`, and every publish, reads each page as a browser builds it: with the HTML parser PHP 8.4 brought
(`Dom\HTMLDocument`, the HTML standard's own), and twice, as a browser that runs no script builds it and as one that
runs scripts does (a noscript's content is markup to the first and text to the second). What either reading holds is
checked. So the checks need PHP 8.4 or newer. A PHP without that parser is told so, and one whose parser follows an
older standard than browsers do (it moves a div out of a select) is told to update; neither reads a page. On any site a
page is refused, as not read completely, when it has no reading by a browser that runs scripts (a noframes beside a
noscript, or a noscript tag where the check can't confirm how a browser reads it: after a tag's unquoted value, say),
when templates or frames' `srcdoc` nest more than 8 deep, or when the parser fails on it. A page with a NUL byte or an
ESC byte is refused on any site, unread: a browser reads a NUL two ways, and in a page that names ISO-2022-JP as its
encoding ESC starts an escape that can hide a word from every byte (the checks read every page as UTF-8). Each file is
given a time to be read in (10 seconds, and 2 more for each megabyte), and each check a memory limit. A file that takes
longer or more stops the check, which then says it could not run: a page nested 200,000 elements deep is stopped after
about 14 seconds, and a page of many megabytes of dense markup runs out of memory (on the Mac, on a site with comments,
a page of small elements of about 10 MB was read and one of 11 MB was not). What a site with comments refuses besides is
[below](#pages-the-check-refuses-rather-than-guess-at).

### Changing `public_url` later

If you change `public_url` after `setup-wp`, commit `site.json` and run `offprint compose up -d`: WordPress takes the
address when its container is made, and this makes the container again with the new one. Until then a publish would
link every page to the old address; `offprint adapter doctor` says when the two differ.

### The launchd agent

`offprint install-agent`, run as you (not with `sudo`), installs the launchd agent. From then on, publishing a post
or page in wp-admin, changing, unpublishing or deleting a published one, or editing or deleting a category or tag,
asks the agent to run `offprint publish`; anything else (menus, widgets, themes, settings) waits for the Publish
Site button in the admin bar, which also shows how each publish went. The agent's PATH is Homebrew's folders and
the system's, and `docker`, `git` and `php` must be on it (`INSTALL_AGENT_PATH` gives it another); Docker must be
running when it publishes. `offprint install-agent --print` shows the agent's plist and changes nothing; `--remove`
takes the agent away.

### Upgrading Offprint

A site uses whichever Offprint you run, and keeps the copy of the plugin that `setup-wp` committed until you replace
it. A publish commits no plugin but the one of the Offprint you run, so after an upgrade that changes the plugin it
refuses until you do, and says the command: before it asks WordPress anything of the plugin (a dry run too), since an
older copy lacks the commands a newer publish asks for. Pinning a site to an exact Offprint version is not built.

## Comments (Pigeonhole): what is built

Pigeonhole is how a static Offprint site takes comments. A visitor's browser encrypts a comment to keys only you
hold and posts it to one path of the site's own address; your web server passes it to a store on a private network,
which nothing on the internet can reach; your Mac fetches it over ssh, and, when you ask, opens it and hands it to
WordPress, where it waits in the moderation queue. An approved comment shows at the next publish. A form made with
a forms plugin travels the same way, to the plugin that makes it: the tool's side of that is built, and no forms
plugin's integration is, so no forms plugin works yet ([Forms](#forms-the-contract-for-a-forms-plugins-integration)).

**Every part is built. The whole has run on one real site, once (27 November 2026; what ran, and what did not, is
[below](#not-built-and-what-has-run-for-real)), and with the real programs in Docker (`tests/rehearsal.sh`: Caddy,
sshd, the store, the fetch, a real WordPress). Take it as that and no more.**
It needs a web server of your own in front of the site (one that can pass a path on) and a second, small machine on
a private network with it; a host that only takes files can't take comments, and neither built-in adapter says it
can. Nothing here is "end-to-end encrypted": a comment is encrypted in the visitor's browser to a key only the
site's owner holds, by a script the site's own web server sends them.

### What you set up, in order

1. **The keys.** `offprint pigeonhole keys` makes two in the login Keychain, each only if it isn't there, and
   prints the public half of each. The *daily key* opens comments (an age key; `age-keygen` makes it, straight into
   the Keychain). The *pull key* fetches (an ssh key for this site alone). Neither is ever shown or written to a
   file. Make a second age key somewhere else, the *recovery key*, and keep it off this Mac: a comment encrypted
   to the daily key alone is lost with this Mac.
2. **`site.json`.** The `pigeonhole` block: `path`, `recipients` (the daily key's public half, then the recovery
   key's), and the four server members (`server`, `server_host_key`, `jump`, `jump_host_key`). Each host key is the
   first two words of that machine's `/etc/ssh/ssh_host_ed25519_key.pub`; they are pinned in `site.json`, and a
   machine that shows another key is never spoken to.
3. **The store's machine.** `offprint pigeonhole print-server store WEB_ADDRESS` prints a script (WEB_ADDRESS is
   the web server's address on the private network). Read it, then run it as root on the store's machine (Debian
   12 or Ubuntu 24.04: node 18 or newer, from the system's packages). It makes a user for this site
   (`ph-NAME`), the store as a systemd unit shut in to its own folder and to speaking with the web server alone, and
   the one thing the pull key may do there, and only from the web server's address (list, fetch and remove this
   site's submissions: no shell). It ends by
   printing the firewall lines, which are yours to run: only the web server may reach that machine.
4. **The web server.** `offprint pigeonhole print-server web` prints the lines for the site's Caddy block (`POST` to
   exactly the path is passed to the store, with the whole request taken first and the visitor's address set by
   Caddy itself) and the commands for the user the Mac's ssh passes through (`pigeonhole-jump`, whose key may only
   open a connection on to the store's ssh: its key's line says so, and a rule for that user in
   `/etc/ssh/sshd_config.d/` forbids what a key's line can't). The last of those commands reloads sshd only when
   `sshd -t` found its whole configuration right; when it says sshd was not reloaded, remove the file it names. If
   a proxy stands in front of Caddy, read the note printed above the Caddy lines: the limit on each visitor holds
   only when Caddy reads the visitor's address from what the proxy itself set (`trusted_proxies` with
   `client_ip_headers`, or `trusted_proxies_strict`).
5. **The adapter.** The site's own adapter says its host passes the path on: `ADAPTER_PIGEONHOLE=1`
   ([A site's own adapter](#a-sites-own-adapter)). A publish refuses a site with the block until it does.
6. **`offprint compose up -d`** (WordPress takes the path and keys when its container is made), then
   **`offprint pigeonhole doctor`**: one `ok:` or `problem:` line for each step of the path, ending with a test
   submission posted through the public site, fetched back, and opened. Then publish.

Offprint runs none of steps 3 and 4, never runs `sudo`, and never touches a server.

### Day to day

- **Fetching** happens by itself: the site's agent (`offprint install-agent`) fetches when it wakes, about every
  five minutes, and opens nothing. A server that doesn't answer is cut off after a minute. A fetch reads the pull key and never the daily key. When it brings anything,
  one macOS notification says how many comments and how many form submissions wait (told apart by their size), and
  nothing else ([below](#what-the-mac-tells-wordpress-and-you)).
- **Opening** happens when you ask: "Check for comments and forms" in WordPress's admin bar, or `offprint collect`
  (which fetches first; `--no-fetch` opens only what is here already). The admin bar says how many wait, when the
  last fetch was and whether it worked, and how the last check went.
- **Moderating** is WordPress's own comments screen. Approving a comment publishes nothing: it shows at the next
  publish, for whatever reason that runs.

`offprint collect`, for each file in the site's spool: checks the file is what was sent (its name is the hash of
its bytes), opens it with the daily key, checks that what it holds is a comment (or a form) and nothing else, sorts
it (held, or spam when a hidden field was filled in or it was sent within 3 seconds), and hands it to WordPress (a
form, to the plugin that answers for it: [Forms](#the-import-the-filter-and-its-answers)). It ends with
one `ok:` or `problem:` line. The import holds every comment, whatever WordPress's settings would allow; filters
its HTML; keeps a link's address only when it is a whole `http(s)` one to another site, and replaces an address of
this site's own in the comment's words with "[a link to this site]" (a link to a page of yours that isn't there
would fail every publish; put a real link back when you moderate, if you want it); makes a link of a bare address
in the comment's words, as WordPress would when showing it, under the same rule (the static page links nothing
more in such a comment, so an address you add to one when moderating is a link only if you write it as one; an
email address stays as words); takes the same comment arriving
twice as one; and sends no email about it. It runs with the site's plugins and theme loaded, so a post of a type one
of them registers takes comments like any other; a plugin of yours that acts on new comments (one that sends them
to a spam service, say) is handed these too.

The spool is `~/Library/Application Support/Offprint/pigeonhole/NAME/spool/` (`OFFPRINT_HOME` moves
`~/Library/Application Support/Offprint`), never in the site folder. Beside it, `done/` holds what WordPress took
(emptied of files fetched more than 30 days ago) and `rejected/` what was refused, each with a `.why` file saying why in one line.
Nothing is ever dropped. A submission WordPress doesn't answer for stays in the spool and the run goes on to the next;
after two such in a row the run stops, and the next run tries again. A submission sent more than 30 days (by its
sender's clock) before the Mac fetched it goes to `rejected/` ("it was sent more than 30 days ago"), kept, encrypted,
and no longer taken. The 30 days are counted from the fetch (the spool file's time, which the fetch sets and nothing
after changes), not from the collection: what waits in the spool, a comment never opened or a form waiting as
`unhandled` or for an answer, is not refused for the days it waits there, and waits until it is taken or you move it
out.

### What the Mac tells WordPress, and you

Since 4 December 2026 the Mac counts form submissions beside comments. On a site with comments only, what the admin
bar says reads as before, but for its button, now "Check for comments and forms". Everything here is counts, times
and one fixed word: never a word of a submission, a name or an address. Each count of what waits is by size alone
(nothing is opened to count it): a comment's file is 8392 or 8490 bytes, a form's 32968 or 33066 (to one key, or to
two), and a file of neither size is in neither count.

- `var/pigeonhole-fetch.json`, after each fetch: `fetched_at`, `ok`, `fetched`, `damaged`, `left`, `waiting`, and of
  what waits `waiting_comments` and `waiting_forms`; and `reason`, one word for why it failed.
- `var/pigeonhole.json`, after each collection: `collected_at`; for comments `imported` and `spam`; for forms `forms`
  (taken, held), `forms_spam`, `forms_problem` (kept, though they did not pass the form's own checks) and `unhandled`
  (left in the spool: no active plugin answers for the form); for either `already`,
  `canaries`, `rejected`, `damaged` and `failed`; and `waiting`, `waiting_comments` and `waiting_forms`. A file an older
  Offprint wrote, without the newer counts, is read with each of them 0.
- The admin bar: "Comments: 3 have arrived on the Mac and wait to be checked." when only comments wait, and
  "Comments and forms: 2 comments and 1 form submission have arrived on the Mac and wait to be checked." when forms
  are among them; beside its title, "3 comments to check", or "3 to check" with forms among them. After a collection
  that had them, it says what to do about a form submission that did not pass its form's checks, and about one no
  active plugin answers for.
- The notification (`lib/notify.sh`), after a fetch that brought anything: "2 comments are waiting to be checked",
  "1 form submission is waiting to be checked", or "2 comments and 1 form submission are waiting to be checked", with
  the title "Offprint: NAME". The ways of telling you are a list fixed in `lib/notify.sh`, not read from `site.json` or
  the environment, with one in it (`macos`). A channel is handed the site's name and the two counts, each matched by
  its pattern first, and nothing else.

### The parts

**The page.** For a site with the block, a post with comments open shows WordPress's own comment form, with a block
naming the path and the keys, and a loader of under 2 KB (under 1 KB compressed). The form cannot post by itself
(its method is `dialog`, which a browser does nothing with): only the script sends, and only what it has encrypted, so a visitor whose
browser never ran the script sends nothing. A post with comments closed, and every other page, is as before. A
site that takes comments from its registered users only shows no form. The first time a visitor touches the form,
the loader fetches the script that does the work (about 54 KB compressed). On Post Comment it pads the comment to
one fixed size, encrypts it in the browser to your keys, does a short proof of work, and posts it to `path` on the
site's own origin. Nothing readable leaves the page, and the visitor is told whether it was sent, or what to put
right first. Reply links stay on the page: WordPress's own reply script moves the form under the comment. Avatars
are off. `bin/check-site` refuses the export when a page's block is not exactly `site.json`'s path and keys; when
the comment form is not exactly as printed (once, with the block, unable to post); when anything else on a page
would send to the path, however its address is written; or when either script is not byte for byte the tool's own.
Each page is read as a browser builds it ([`check`](#check-how-a-page-is-read)), and one that can't be read so is
refused ([below](#pages-the-check-refuses-rather-than-guess-at)).

**The store** (`pigeonhole/server/store.js`: one small node program, no dependencies). It takes a `POST` to the one
path and nothing else. It refuses anything that is not exactly the size a submission has (a comment's or a form's,
encrypted to one key or to two: four sizes), does not start as an age file does, or carries no proof of work; it lets
one sender (an IPv4 address, or a /64 of IPv6) send 10 an hour and everyone 300; and it keeps each submission once,
whole or not at all, in a file named after its hash. It cannot list or give back what it holds, and it writes down no
address. `pigeonhole/server/pull.js` is the one command the
Mac's key may run beside it: the names held, one file's bytes, one file removed.

**The fetch.** The Mac's ssh goes to the web server, which lets the pull key open one connection, on to the store's
ssh, where the same key may run the pull command and nothing else. Nothing of your own ssh set-up is used (not
`~/.ssh/config`, your keys or your agent): the run has a config and a `known_hosts` of its own, holding the two
pinned host keys, and an `ssh-agent` of its own, into which the pull key goes from the Keychain on a pipe, and
which is killed when the run ends. Each file is kept only when its bytes hash to its name, and removed from the
store only once the Mac holds it: a run cut short leaves a comment in both places, never in neither.

**After "Live".** Whoever can change a page or a script between your host and a visitor (the host itself, or a
proxy in front of it) could swap the keys or the script, or add a script that reads a comment as it is typed, and
read every comment from then on. A publish can't stop that. Once the live site serves the publish, it fetches one
page that carries the pigeonhole's block (the first by name: one with a comment form, or with a forms plugin's
form; it does not look for either kind), and the two scripts, as any visitor would; gives them the check an export
gets; and compares the scripts the live page runs with those of the page it published (each page read as a browser that runs
scripts builds it, and the scripts a template holds counted in their place). Anything wrong (an error or a far
larger answer for one of the three included) is an "Action needed:" warning, and the admin bar turns red; the
publish stays live, since the files published are right. It is a tripwire, not a proof: it looks at one page, its
request can be told from a visitor's, and it does not read the bytes of the page's other script files. A proxy
that adds a script of its own to your pages (an analytics beacon, say) will set it off, rightly: that script can
read what is typed there.

### Pages the check refuses rather than guess at

On a site with the `pigeonhole` block, the comment-form check refuses what it can't read as a browser does, each with
one line that says what is wrong. On every page, comment form or not, it refuses:

- a page with no reading by a browser that runs scripts ([`check`](#check-how-a-page-is-read) says when);
- a form inside a select: today's parser keeps it there and the older one some browsers have does not, so the two
  give the page different forms;
- a template that holds a form tag, `formaction`, a pigeonhole mark (`data-offprint`, `offprint-pigeonhole`) or a
  noscript tag, on a page whose bytes hold `<template` and on every page with the comment form. A browser may show
  what a template holds (a declarative shadow root), and the check doesn't read into one. A template left open at the
  page's end is looked at to the page's end. The likeliest honest case is a lazy-loading plugin's `<noscript>` fallback
  inside a template: take the noscript out of the template. A template that holds a frame's `srcdoc` is refused too;
- a frame's `srcdoc` that holds a form tag, `formaction`, a pigeonhole mark or another `srcdoc`, as the parser decoded
  it. A browser shows a `srcdoc` as a page of the site's own (a form there posts to the site's paths), and the check
  doesn't read into one;
- a file a browser reads as XML (an `.svg`, `.xhtml` or `.xml` file, or one with no extension that starts `<?xml`),
  which is read by PHP's XML parser too, with nothing loaded or substituted. It is refused when its DOCTYPE declares
  things of its own (some drawing programs write such a DOCTYPE into an honest SVG: save it as plain SVG, which has
  none); when its encoding, as its XML declaration names it, is not UTF-8 (save it in UTF-8); when the parser can't
  read it at all (its encoding's name may be one the parser doesn't know: save it as well-formed XML in UTF-8); when
  the parser stops before its end (it is not well-formed, or nests deeper than the parser goes: make it well-formed,
  and no more than 250 elements deep); and when, read so, it carries a pigeonhole's mark, or a form or button that
  sends to the path.

On a page with the comment form or another form marked to send to the pigeonhole, or whose bytes name such a mark,
it also refuses what the finished page can't show of where a browser sends a field: a form opened while another is
still open; a form whose element ends before its `</form>` (opened inside an element that ends first, opened in a
table, or never closed); a `</form>` inside a select, or inside svg or math; a select holding more than options
(`option`, `optgroup`, `hr`, and a script or template); and a form or template tag that stands where the check can't
confirm how a browser reads it (after a tag's unquoted value, or in a comment written `<?` or `<!`), which is refused
on any page with a template too.

On a site with no block, no file is read as XML and none of this is asked; a pigeonhole's mark on a page, or anywhere
in a feed's XML, is refused, as before.

### Not built, and what has run for real

- Not built: a command that replaces the daily key (add the new one beside the old by hand: `age` tries each);
  a second site on one store's machine (the server is laid out for it: an instance a site); a trained spam filter;
  a daily test submission; avatars served from the site; any forms plugin's integration (the tool's side of forms is
  built: [below](#forms-the-contract-for-a-forms-plugins-integration)).
- Run for real, once, on one site (27 November 2026): the store on Ubuntu 24.04 (node 18.19, systemd 255) under its
  unit and behind the printed firewall lines; Caddy on a second machine, behind a proxy, passing the path on; the
  user the Mac's ssh passes through, and sshd's rule for it; `keys`; a `doctor` with every line `ok:`; a publish
  whose look at the live site found nothing changed; and one comment, from a phone: fetched by the agent, with its
  notification, opened from the admin bar, held, approved, published, then removed and published again.
- Not yet tried for real: the per-address limit behind a proxy (that the store counts the visitor's address, not
  the proxy's); a comment opened with the recovery key; a reply to a comment; a fetch while the login Keychain is
  locked; and any system but that one for the store. Its unit is strict about what node may ask of the kernel, and a
  node or a systemd it has not met may need a line added: the set-up script says when the store didn't stay up, and
  where to look.
- The notification is shown by macOS's `osascript`, so macOS says it is from Script Editor.

## Forms: the contract for a forms plugin's integration

A form made with a forms plugin can travel as a comment does: typed into a page of the static site, checked and
encrypted in the visitor's browser, posted to the pigeonhole's path, fetched by the Mac, and, when you ask, handed to
the plugin that makes the form, which keeps it as one of its entries. The tool names no forms plugin. Between the two
stands an *integration*: a small plugin of its own, one for each forms plugin, that answers the WordPress hooks below.

**The tool's side is built (28 November to 4 December 2026). No integration is, so no forms plugin works yet.** The
one integration there is, `tests/fixtures/forms-standin/`, is a test's, with no forms plugin behind it. Forms have run
nowhere real ([what has run](#forms-what-has-run-and-what-has-not)). This section is for someone writing an
integration.

It needs a site with the `pigeonhole` block, and all that comments need
([Comments](#comments-pigeonhole-what-is-built)). Decided: a form is opened only when you ask, as a comment is; it is
kept as held, spam or "problem", never dropped; one no active plugin answers for waits on the Mac; and no email is sent
about it.

### The hooks

On a page, in export mode, on a site with a pigeonhole (`plugin/offprint/src/Forms.php`). Outside export mode (the
WordPress you edit in), or on a site with no pigeonhole, none of these is answered: each filter gives back what it was
given and each action does nothing, so a form shows as its forms plugin always shows it (and the export warns of a
form that posts, as of any).

- `apply_filters('offprint_takes_forms', false)`: `true` there. An integration asks first; given anything else, it
  prints its forms as the forms plugin does.
- `do_action('offprint_form_unsupported', $handler, $form, $why)`: for a form the integration does not print, since
  it has something a static page can't do, or this contract can't yet (a field of another type, a captcha, a payment,
  more than one page). The page gets `<template data-offprint-form-unsupported="HANDLER:FORM" data-why="WHY">` in its
  footer, which no browser shows, and the export warns: "a form (HANDLER:FORM) is not shown on the static site: WHY;
  first seen on PAGE". `$why` is 1 to 60 lowercase letters, digits and dashes (`has-a-captcha`, say), or else it is
  the word `unsupported`. Ignored for a form this page has described.
- `do_action('offprint_describe_form', $description)`: the form's [description](#a-forms-description), given before
  its tag is asked for. It is checked, and printed in the page's footer (`wp_footer`) once a form, however often the
  form is on the page, after the pigeonhole's block and the loader. One that is not a description is dropped; when its
  `handler` and `form` are names, the form is taken as one not shown, with the why `bad-description`, so its tag comes
  back empty and the export warns (when they are not, nothing marks it, and a form printed anyway is refused by
  `bin/check-site` for having no description).
- `apply_filters('offprint_form_tag', $tag, $handler, $form)`: `$tag` is the form's opening tag as the forms plugin
  writes it (`<form method="post" action="/contact/" id="my-forms-3" class="my-forms">`). What comes back is that tag
  unable to post by itself: its `action` the pigeonhole's path, its `method` `dialog`, `novalidate`, and
  `data-offprint-form="HANDLER:FORM"` (each taken out first, every copy, then set once; the comment form's mark taken
  out), its other attributes kept; then the field no person sees, and a `<noscript>` line for a reader without
  scripts. The integration prints its fields and the `</form>` after it. It comes back `''` for anything but one whole
  opening form tag with nothing before or after it; for a handler or a form that is not a name; for a form this page
  has said it does not show (or whose description was dropped); and in a feed. Given `''`, an integration prints
  nothing of the form. A description it gave before stays on the page all the same (`Forms::form_tag()` forgets
  nothing, and the footer prints every form described), and `bin/check-site` then refuses the publish: the page
  "carries a description of a form (HANDLER:FORM) that is not on the page". So hand in one whole opening form tag,
  and put a form you can't show through `offprint_form_unsupported` instead, which the export only warns of.
- `apply_filters('offprint_form_confirmation', $html, $handler, $form)`: what a form whose confirmation is a message
  shows once it is sent. It comes back inside `<div hidden data-offprint-form-confirmation="HANDLER:FORM">`, to be
  printed on the page; the script shows the first such element after the form (else the first on the page) in the
  form's place. `''` for a name that is not one, and in a feed.

`HANDLER` is the integration's own name, 1 to 40 lowercase letters, digits and dashes (`my-forms`); `FORM` is the
forms plugin's id for the form, 1 to 40 letters, digits, `_` and `-` (`3`). No form, description or confirmation is
printed in a feed: no feed reader runs the script.

And two more:

- `apply_filters('offprint_export_addresses', array())`, on every export, with a pigeonhole or not (`Seeds.php`):
  addresses of files of the plugin's own that no page names, such as those its script loads as it runs. Each is kept
  only when it is a whole address on the site's own origin (given as WordPress gives it there, on the local address;
  it is written on the public one), with no byte from 0 to 32 (the ASCII controls and space) and no DEL; each once, at
  most 2000. Each is then fetched
  as any starting address is, and one the export may not fetch is an error.
- `apply_filters('offprint_import_form', null, $submission, $sorted)`, at a collection:
  [below](#the-import-the-filter-and-its-answers).

### A form's description

What the script reads from a form and how it checks each value: contract 1, given as a PHP array, held to exactly this
by `plugin/offprint/src/Form_Description.php`. Nothing in it is trusted, and one that is anything else is dropped whole.

- Its keys: `handler`, `form`, `contract` (the integer 1), `fields`, `says` and `confirmation`; and `marks`, which may
  be left out. No other.
- `fields`: a list of 1 to 200 fields. A field's keys are among `name`, `inputs`, `label`, `type`, `required`, `min`,
  `max`, `options`, `container` and `message_at`:
  - exactly one of `name` (one input's name: 1 to 80 letters, digits, `_`, `.` and `-`) and `inputs` (2 to 100
    distinct such names: a set of checkboxes, a name in parts, an address typed twice). No name is in two fields, and
    a description names at most 200 in all (a submission holds no more values);
  - `label`: one line of 0 to 200 bytes; it must be there (the script does not show it);
  - `type`: `line` (one line), `text` (many lines), `email`, `url`, `tel`, `number`, `one-of` (a choice of one),
    `any-of` (a choice of several), `check` (one checkbox) or `same-as` (two inputs that must match);
  - `required`: `true` or `false`;
  - `max`, for `line`, `text`, `email`, `url` and `tel`: a whole number of characters, 1 to 30000, and no `min`;
    `min` and `max`, for `number`: any finite numbers (a `min` above the `max` is taken, and then no number filled in
    passes the script's check). No other type has either;
  - `options`, only for a `one-of` with a `name` (a drop-down, radio buttons that share a name): 1 to 500 strings. A
    `one-of` may be given as `inputs` too, and is then taken: the script sends every input of it that holds something,
    and nothing checks that only one does;
  - an `any-of` is made of its `inputs`, each sent under its own name, and never of one `name`: one name for several
    choices (a list that takes more than one, checkboxes that share a name) would send one string for all of them, and
    such a description is dropped. A `same-as` has exactly two `inputs`;
  - `container`: the id of the element that wraps the field (a letter, then up to 80 letters, digits and `_ : . -`):
    where the script puts the field's message and the classes of `marks.field_error`, and by which it knows whether
    the field is shown;
  - `message_at`: `after-label` (after the container's first label or legend) or `end`; only with a `container`.
- `says`: the forms plugin's own words, exactly these nine: `required`, `email`, `url`, `number`, `long`, `choice`,
  `mismatch` (one for each problem), `sending` and `failed`. Each one line of 1 to 300 bytes.
- `marks`: exactly `field_error` (the classes added to a failing field's container) and `message` (a message's
  classes), each 1 to 4 class names one space apart (`'gfield_description gfield_validation_message'`: a forms
  plugin's theme may style a message only when it has two): each class name a letter or `_`, then up to 60 letters,
  digits, `_` and `-`, and no space before the first, after the last or two together, and no other white space.
- `confirmation`: `['type' => 'message']` (the words given to `offprint_form_confirmation`), or
  `['type' => 'redirect', 'to' => PATH]`: PATH a path of the site's own, one slash and not two, with no backslash and
  no control character, at most 500 bytes. The browser goes there once the form is sent, and the export must have a
  page there.
- One line is UTF-8 with no control character, no line or paragraph separator, and none of the characters that turn
  the direction of the text around them. The whole, written as JSON, is at most 65536 bytes.

It is printed as JSON in `<script type="application/json" class="offprint-form" data-offprint-form="HANDLER:FORM">`,
with `<`, `>` and `&` written as escapes. An integration, for form `3` of the handler `my-forms`, where `$fields` is
the forms plugin's own fields and the `</form>` (as `tests/fixtures/forms-standin/` does it):

```php
if (apply_filters('offprint_takes_forms', false)) {
    do_action('offprint_describe_form', [
        'handler' => 'my-forms',
        'form' => '3',
        'contract' => 1,
        'fields' => [
            ['name' => 'input_1', 'label' => 'Name', 'type' => 'line', 'required' => true, 'max' => 100, 'container' => 'field_3_1'],
            ['name' => 'input_2', 'label' => 'Email', 'type' => 'email', 'required' => true, 'container' => 'field_3_2'],
            ['name' => 'input_3', 'label' => 'Message', 'type' => 'text', 'required' => true, 'max' => 2000,
             'container' => 'field_3_3', 'message_at' => 'after-label'],
            ['inputs' => ['input_4.1', 'input_4.2'], 'label' => 'Topics', 'type' => 'any-of', 'container' => 'field_3_4'],
        ],
        'says' => [
            'required' => 'This field is required.', 'email' => 'Enter an email address.', 'url' => 'Enter a web address.',
            'number' => 'Enter a number.', 'long' => 'This is too long.', 'choice' => 'Choose one of the options.',
            'mismatch' => 'These do not match.', 'sending' => 'Sending…', 'failed' => 'It could not be sent. Try again.',
        ],
        'marks' => ['field_error' => 'my-forms-error', 'message' => 'my-forms-message'],
        'confirmation' => ['type' => 'message'],
    ]);
    $tag = apply_filters('offprint_form_tag', '<form method="post" action="/contact/" id="my-forms-3" class="my-forms">', 'my-forms', '3');
    if ($tag === '') {
        return '';   // not to be printed at all
    }
    return $tag . $fields . apply_filters('offprint_form_confirmation', '<p>Thanks: it has been sent.</p>', 'my-forms', '3');
}
```

### What the page's script does with it

The loader finds each form marked `data-offprint-form` and the description of the same name. A marked form with no
description, or with two, or whose description is not a JSON object, or on a page with no pigeonhole block, is left
alone: nothing is loaded for it, and pressing its button sends nothing and says nothing. Every marked form's submit is
stopped on the document, before any listener on the form sees it (a forms plugin's own script would otherwise submit
the form itself). Then:

- Nothing is sent, and the form shows its `failed` words, when the description is not one the script can use, or the
  page's block is not a path of the site's own, keys and a proof of work; or when what is shown once sent can't be
  settled first: a redirect whose path, as the browser reads it, is not on the page's own origin, or a message whose
  element is not on the page. So a visitor is never told "sent" by a page that then takes them elsewhere, or shows
  nothing.
- It reads only the names the description gives, from the form's own inputs, selects and textareas: an input the
  description does not name is never read, let alone sent. A described name that several elements share is read as
  `main.js`'s `reading()` reads it: the one chosen of a set of radio buttons, the one ticked of a set of checkboxes, and
  otherwise the first element's value. So a hidden input before a checkbox of the same name (one way a form says "not
  ticked") is what is sent, whatever the visitor did (read, not run). A field is shown when its container is (a
  forms plugin's conditional logic hides a field's container), whatever its inputs' own boxes say; one with no
  container, when any of its inputs is. A field not shown is neither checked nor sent, nor is a name the form has no
  input of.
- Each shown field is checked: `required` (nothing filled in), then by its type, `email` (no space, one `@`, a domain
  with a dot), `url` (a whole `http` or `https` address), `number` (digits, perhaps a sign and a decimal point, within
  `min` and `max`), `long` (more characters than `max`), `choice` (not one of `options`), `mismatch` (a `same-as`'s
  two differ). A `line`, a `tel` and a `check` are checked for nothing more. These checks are a courtesy to the
  visitor, never a defence, and they can refuse what the forms plugin would take: an email address `a@b`, a number
  written `1e5` or with a decimal comma, a web address without `https://`.
- Each problem is said beside its field in the plugin's own words (`says`), with every class of `marks.message`: in
  the container (after its first label or legend, or at its end), or else after the field's last input. The container
  is given each class of `marks.field_error` it does not have already. Each of its inputs is marked `aria-invalid` and
  described by the message, and the first is focused. The next press takes them away first: the messages, the
  attributes, and only the classes the script added (one the forms plugin printed on the container stays).
- What is sent: each described input of a shown field that holds something, under its name, as text (a `text`
  field's many lines kept, any other's one line; a checkbox only when it is ticked; a set of radio buttons as the one
  chosen); the field no person sees; and the seconds since the form was first touched. It is padded to 32768 bytes (a
  form whose values come to more says `long`, and sends nothing), encrypted to the keys, given its proof of work, and
  posted to the path on the page's own origin.
- One form made with the contract is sent at a time on a page: a press of any such form while one is being sent does
  nothing (the comment form has its own turn, and can be sent at the same time). Only the
  pigeonhole's 204 is "sent": on anything else the form stays as it was typed, with its `failed` words. Once sent, a
  redirect takes the browser to its path, or the message is shown in the form's place and the form hidden. A form
  sent is not sent again from that page.

### The envelope

What the script encrypts, and what the Mac's check (`lib/pigeonhole.php`) takes: one JSON object, whose line the
check writes with its keys in this order, whatever order they came in (so a line's start says its kind):

```
{"v":1,"kind":"form","id":ID,"ts":TIME,"page":PAGE,"fields":{"handler":HANDLER,"form":FORM,"hp":HP,"elapsed":SECONDS,"values":{NAME:VALUE,...}}}
```

- `id`: 32 hex digits, made at random in the browser. The same id twice is one submission.
- `ts`: when it was sent, in whole seconds. One sent more than 30 days before the Mac fetched it is refused (the days
  are counted from the fetch, so one waiting in the spool is not refused for its wait there); one more than 5 minutes
  after the Mac fetched it (or ahead of the Mac's clock, if that is earlier) is dated at that time: nothing is sent
  after the Mac holds it.
- `page`: the path of the page it was sent from: a slash and not two, no control character, at most 500 bytes (else
  the browser sends `/`).
- `handler` and `form`: the description's, by the same patterns.
- `hp`: the field no person sees (the browser sends its first 50 characters; the check takes one line of up to 200
  bytes). `elapsed`: a whole number from 0 to 2147483647. A filled `hp`, or an `elapsed` under 3, is sorted as spam.
- `values`: an object of at most 200 names, each as a description's names are; each value a string, or a list of at
  most 100 strings (which the tool's script never sends), with no control character but line ends and tabs, and none of
  the characters that turn the direction of the text. It may be empty: what a value means is the forms plugin's.

It is padded with spaces to exactly 32768 bytes (a comment, to 8192): the size says it is a form, and nothing more.
Encrypted with age it is 32968 bytes to one key and 33066 to two, and the body posted is 8 bytes more (the proof of
work's nonce): 32976 or 33074. A form at a comment's size, or a comment at a form's, is refused.

### The import: the filter and its answers

`offprint collect` opens, checks and sorts each form on the Mac, then hands its line on a pipe to
`wp offprint import-submission`, which (`plugin/offprint/src/Form_Import.php`) checks its shape again, refuses a line
that is not a checked form before any plugin is asked, and asks, as no user (what a visitor sent is never taken as a
logged-in user's):

```php
apply_filters('offprint_import_form', null, $submission, $sorted)
```

`$submission` has exactly six keys: `handler`, `form`, `id`, `ts`, `page` and `values`. The hidden field and the
seconds taken are in `$sorted`, the Mac's word: `hold` or `spam`. `values` maps each name to a string or a list of
strings; a name that is all digits arrives as an integer key, since PHP makes it one. An integration answers for its
own handler only, and gives back what it was given for any other. Its answer must be exactly one of these: those keys
and no others, each of its type (a `ref` is an integer of 0 or more, never a numeric string).

| The integration gives back | The import prints | `bin/collect` |
| --- | --- | --- |
| `['result' => 'imported', 'ref' => REF, 'state' => 'hold']` | `imported REF hold` | to `done/`, counted as a form taken |
| the same, `'state' => 'spam'` | `imported REF spam` | to `done/`, counted as spam |
| the same, `'state' => 'problem'` | `imported REF problem` | to `done/`: kept, though it did not pass the form's own checks. Said on that run, with what to do, and the run ends `problem:` |
| `['result' => 'already', 'ref' => REF]` | `already REF` | to `done/` (the plugin has this `id` already) |
| `['result' => 'refused', 'why' => WHY]` | `refused WHY` | to `rejected/`, with `wordpress refused it: WHY` beside it |
| `null`: nobody answered (the filter's own default) | `unhandled` | stays in the spool (until it is taken: its days there do not count against its 30), counted on its own; the run goes on, and ends `problem:`, saying to activate the plugin that makes the form and collect again. It never stops a run |
| anything else; or the integration throws, or ends the import's output buffer | `no answer`, last, and why on standard error (exit 1) | stays in the spool, as a failure, and the run goes on to the next file; after two such in a row, WordPress is taken to be the trouble and the run stops |
| the integration exits while it is asked | `no answer`, last (printed as the process ends); nothing on standard error, and the process ends with the integration's own status | the same |

`WHY` is 1 to 120 of `a` to `z`, `0` to `9`, space and `, : _ -`; anything else is no answer (it is not cleaned, as a
comment's refusal is). What an integration prints while it is asked is dropped, and one that ends the import's output
buffer is no answer, whatever it gives back. So the last line on standard output is the import's own, and
`bin/collect` reads that line only; `no answer` is no shape it takes. A comment's answers are not a form's (`trash` is
a comment's, `unhandled` and `problem` a form's): a shape of the other kind's is no answer.

### What `bin/check-site` holds a published form to

Rules 5 to 8 of `bin/check-site-pigeonhole.php`, asked of every page of the export, and of the live page after "Live"
but for the confirmation's:

- a marked form is held to the comment form's rules: its method exactly `dialog`, its address exactly the path, the
  field `offprint_hp` in it, no button in it that sends it with an address, a method, a window or an encoding of its
  own, no control of it that belongs to another form, on a page with the right block; its mark a form's name, and not
  the comment form's mark too;
- each marked form has one description on its page, however many copies of the form there are: read with no key
  named twice and every list written as a list, then held to contract 1 by the tool's own `Form_Description.php`,
  never a copy in the site or the export. No page has a description of a form it does not have;
- a message's words are on the page, at least once and no more often than the form; a redirect's path is a page in
  the export;
- a feed has no form, description or confirmation;
- on a site with no pigeonhole, no page has any of these, nor the mark of a form not shown.

Each page is read as a browser builds it, and what can't be read so is refused:
[Pages the check refuses](#pages-the-check-refuses-rather-than-guess-at). The check does not compare a description's
names or containers with the form's own controls.

### What an integration must do itself

- Ask `offprint_takes_forms` first. For a form a static page can't take, call `offprint_form_unsupported` and print
  nothing. For any other, describe it, then ask for its tag, and print nothing when the tag comes back `''`.
- Print the form's inputs under the names it described, and its containers with the ids it gave. The tool does not
  know a form's fields, and the check does not compare the two: a described name the form doesn't have is never sent,
  and an input not described is never read.
- Name to the export, through `offprint_export_addresses`, each file its script loads that no page names.
- Make sure the forms plugin's own script sends nothing by itself. The loader stops only a marked form's `submit`; a
  script that posts values on another event (a send bound to a button's click, "partial entries" or abandonment
  tracking on a change, save and continue) would post what a visitor types, readable, to the site or anywhere else,
  and the checks read what WordPress printed, not what a script does once loaded. The integration removes or switches
  off whatever in its plugin posts or calls a server, and it is the integration's to know which of its plugin's
  features do. Nothing in the tool guards against it.
- At a collection, answer `offprint_import_form` for its own handler only, and check every value against its own form
  as the forms plugin checks a submission: sanitise each, and validate it. The tool holds the envelope's shape and
  nothing of what a value means: a value may be any text, under any name its pattern allows, names the form doesn't
  have among them. A form is a stranger's text, as a comment is, and what the import does to make a comment safe (held,
  its HTML filtered, its links held to rules) it does not do for a form.
- Answer `already` for an `id` it has taken before: a fetch cut short can bring the same submission again.
- Send no email about it. The tool turns nothing off in the forms plugin, which may send its own notifications as it
  makes an entry.
- Take `page` for what it is: the path the visitor's browser said the form was on.

### What the owner must do on the servers, before a form can be sent

A form is larger than a comment, and what took a comment's size refuses a form's until it is replaced:

1. **The store's machine.** Print the store's script again (`offprint pigeonhole print-server store WEB_ADDRESS`),
   read it, and run it as root there, as the first time. Run again, it makes the same, with the new `store.js` (which
   takes a form's two sizes) and `pull.js` (which hands the Mac a file of up to 65536 bytes, where it handed 16384) in
   place of the old.
2. **The web server.** The site's Caddy block must let a body of 33074 bytes through: `offprint pigeonhole
   print-server web` now prints `max_size 33074` and `request_buffers 33074` where it printed `16KB`. Change those two
   lines, and any limit on a body's size in front of Caddy.
3. **Each site.** Replace its plugin copy before its next publish: a publish refuses until it is replaced, and says
   the command ([Upgrading Offprint](#upgrading-offprint)).

Until the first two are done, a form is refused for its size, and its visitor is told it could not be sent.
`offprint pigeonhole doctor` does not show that a form's size gets through: its test submission is a comment's size.

### Forms: what has run, and what has not

As of 4 December 2026. Run, on the Mac:

- the hermetic suites, with their stand-ins;
- `tests/e2e.sh`, in the throwaway WordPress, with the stand-in integration `tests/fixtures/forms-standin/` (the
  handler `my-forms`): its forms on a site with no pigeonhole, shown as the plugin shows them; on one with a
  pigeonhole, the form's page exported (with the warning for a form not shown) and passed by `bin/check-site`; a
  form's line imported, imported again (`already`), imported as spam, answered by integrations that print, throw or
  exit (no answer), and with the integration inactive (`unhandled`); and the admin bar's counts;
- `tests/pigeonhole-real.sh`: the committed script, in node on a fake page (`tests/fixtures/fake-dom.js`), fills in
  and sends form 3; the real `age` opens it with either key and no other; the Mac's check takes it, holding the
  described values only; it is 32968 bytes to one key and 33066 to two, and the body posted 33074;
- `tests/collect-real.sh`: one form (made by the test, not by the script), encrypted with the real `age`, through
  `offprint collect` to a stand-in WordPress;
- `tests/rehearsal.sh`, in Docker with the real programs: the stand-in integration in the throwaway WordPress, its
  form 3 exported, passed by the publish's own checks and served by the real Caddy; filled in on a fake page (in node,
  with the description and block the page carries as served) and sent by the committed script's own `submitForm`,
  whose fetch posts to Caddy (204, and the page shows its confirmation); kept by the store, 33066 bytes; fetched by
  the agent's wake over the real ssh, with the notification "1 form submission is waiting to be checked"; opened by
  `offprint collect` with the real `age` and handed to the stand-in, which notes its id; the same file again,
  `already`; with the stand-in deactivated, a second form left in the spool (`problem:`, and what to do), and taken
  once it is active again; and a body one byte over 33074 refused by Caddy (413), never reaching the store.

Not run: no browser has run the forms part of the two scripts (every test of them is node, with a fake page); no form
has travelled a real site's servers (only the rehearsal's, in Docker); no forms plugin's integration exists, so no
real forms plugin has taken one; and the store on the owner's server takes a comment's sizes only, until it is
installed again.

## Publishing to Cloudflare Workers

The `cloudflare-workers` adapter uploads `site/`, exactly as committed, to a Cloudflare Worker's static assets, from
your Mac, with wrangler 4.166.0. The publish writes `offprint.json` into `site/`, naming the publish, and then asks
`PUBLIC_URL/offprint.json` until it names it. Its two settings, both required: `worker`, the Worker's name (1 to 63
lowercase letters, digits and dashes, starting and ending with a letter or digit), and `account_id`, the Cloudflare
account's id (32 lowercase hex digits).

A publish downloads and installs nothing: `offprint adapter setup` puts what it needs on the Mac first. Each step says
what it will do and asks first (`--yes` answers yes to each), and nothing is made on Cloudflare:

1. node, 22.12.0 or newer: the `node` first on your PATH. Its full path is recorded, since the launchd agent that
   publishes doesn't have your shell's PATH.
2. wrangler 4.166.0, installed with `npm ci --ignore-scripts` from the lockfile in `adapters/cloudflare-workers/`, by
   the npm beside that node, with none of your own npm settings, in a new folder that takes its place only once it is
   whole.
3. a Cloudflare API token, made at https://dash.cloudflare.com/profile/api-tokens (Create Token, then Create Custom
   Token) with the permission Account → Workers Scripts → Edit for that account. Set-up asks Cloudflare for the
   account's list of Workers with it, and only then keeps it in your login Keychain, never in a file. Cloudflare's
   answer shows it knows the token and the token can see the account; not that it may upload (it answers so for a
   token without the Workers permission too), which only a publish shows, so set-up says just that. A token Cloudflare
   doesn't know (HTTP 401: mistyped, cut short when copied, deleted or rolled) is told apart from one it refuses for
   the account (403: most often a wrong `account_id`, else a token for another account) and an account it doesn't find
   (404: `account_id`). A value in the Keychain that can't be read (one stored some other way) is replaced by the one
   you paste.

node's path and wrangler go in `~/Library/Application Support/Offprint/cloudflare-workers/` (`OFFPRINT_HOME` moves
`~/Library/Application Support/Offprint` elsewhere). An `OFFPRINT_HOME` set in your shell when you run set-up is not
in the launchd agent's plist (`offprint install-agent` gives it only `PATH` and the site folder), so a publish from
wp-admin looks in the default folder, finds nothing there, and fails saying to run set-up: for a site the agent
publishes, leave `OFFPRINT_HOME` unset. Run set-up again at any time: what is already right is kept, and nothing is
asked about it. Ctrl-C stops it, leaving nothing half-installed and no token stored.

A publish reads the token from your login Keychain only to upload, after the push. When the Keychain is locked, the
deploy fails, saying so ("the login Keychain is locked, so the Cloudflare token couldn't be read; unlock it, then
publish again"), and nothing is uploaded. A publish started by the launchd agent while the login Keychain is locked
has been tested with stand-ins only, not on a real locked Keychain.

`offprint adapter doctor` changes nothing. It prints one line, `ok` or `problem`, for each of: wrangler 4.166.0
installed; the node recorded runs; Cloudflare knows the token in the Keychain and it can see the account (whether it
may upload, a publish shows); WordPress's container was made with site.json's `public_url` (as Docker records it); the
live site's `offprint.json` names the publish of the site repo's last commit; `/feed/` answers as RSS; and a page that
isn't there answers 404. A `problem` line ends with what to do. It exits 0 only when every line is `ok`.

When Cloudflare refuses an upload, the publish fails with the line after wrangler's `[ERROR]` marker and Cloudflare's
own reason under it (looked for only in that marker's own block, up to the next marker or wrangler's `Getting User
settings...` line), and, for the two a real run gave, what to do: "No access to the specified service." (the token
lacks Account → Workers Scripts → Edit for the account) and "Authentication error [code: 10000]" (`account_id` isn't
an account the token belongs to, or the token lacks the permission; `offprint adapter doctor` tells which). It fits in
the status's 300 bytes: when it doesn't, the API path in wrangler's line goes first, then what to do (all of it, never
a part), then the end of wrangler's line. What wrangler prints is in `var/publish.log`, with the token's value hidden,
and without the lines that name accounts (names and ids) or the owner that wrangler prints when Cloudflare refuses the
token: one line per stream says something was left out.

Every Offprint command has left out of its PATH, before anything is looked up on it, each `.`, empty or relative entry,
each entry in the site folder, each that leads to a folder with a colon in its name, and each that can't be entered, and
kept the rest as the folders they lead to then (the table in [security.md](security.md)). As a second layer, set-up, doctor and a
publish never run a node, npm or wrangler, nor hand the token (or Cloudflare's answer) to a curl or php, that is in the
site folder or leads there by a link; and set-up and doctor ignore the PATH's empty and relative entries when they look
those up. The Keychain helper (`os/darwin/secret`), which holds the token, is run with `/bin/bash` and runs
`/usr/bin/security`, never a bash or a security the PATH finds. Every other command Offprint runs is the one the rest of
the PATH finds first: a program in an absolute entry outside the site folder runs as you, so keep those folders yours.

## A site's own adapter

A site whose host is neither of the two built in can bring its own adapter: a folder `adapters/NAME/` in the site
folder, with `adapter.sh` in it, committed whole, and `"adapter": {"name": "NAME"}` in `site.json`. The header of
`lib/adapter.sh` is the contract: which variables and functions an adapter may define, and what a publish does around
them. An adapter that defines nothing but how to ask the live site which publish it serves is enough for a host that
deploys by itself when the site's repository is pushed: `tests/fixtures/adapters/workflow/adapter.sh` is one, for a
deploy workflow that writes `build.json`, naming the commit, at the root of the live site. The publish then pushes,
and waits until the live site names the commit it pushed. An adapter whose host is a web server of yours that forwards
the pigeonhole's path sets `ADAPTER_PIGEONHOLE=1`; without it a publish refuses a site with a `pigeonhole` block.
Once such a site is live, the publish also asks the live site for one page with a comment form and for the two
scripts, and warns loudly when they are not what it published ([Comments](#comments-pigeonhole-what-is-built)).

## The one privileged step

`offprint host-setup`, with `offprint host-undo`, which reverses it, is the only thing in Offprint that runs as root,
and you run it by hand: it does not call `sudo`, it prints the line to run. `offprint host-setup --print` runs as you,
changes nothing, and lists every change and any clash. The set-up has four parts, all this site's: `local_ip4` and
`local_ip6` on `lo0`; both again at every boot (the LaunchDaemon `PREFIX.loopback`, PREFIX being `daemon_prefix`,
which then reloads either of the site's two relays that isn't listening: at a restart macOS loads them before their
addresses are there, and doesn't try again. A site set up before 10 December 2026 gets that by running `host-setup`
again);
`local_host` as both addresses in a marked block of `/etc/hosts`, copied once to `/etc/hosts.before-offprint` first;
and ports 443 and 80 on both addresses relayed to the site's Caddy (`PREFIX.https`, `PREFIX.http`). It refuses,
naming the clash, before changing anything when an address, the host name, a port or a LaunchDaemon is already in use
by something else. Everything it writes carries a stamp, the sha256 of the site folder's physical path, and one
without this folder's stamp is never changed or removed. For a site moved to a new folder, `host-setup --adopt`
re-stamps that site's own set-up and nothing else; running it says that the old folder is gone and this is the same
site. `offprint host-undo` (also with `--print`) takes this site's set-up away again, and nothing else;
`/etc/hosts.before-offprint` is never removed.

## Plugins that replace WordPress's sitemaps

The export starts from the home page, the main feed, `robots.txt` and the sitemaps, and follows every link from there:
a page that nothing links to is exported only because a sitemap lists it. A plugin that serves sitemaps of its own (an
SEO plugin, say) turns WordPress's off, so the exporter also reads the `Sitemap:` lines of the site's own `robots.txt`
(its first 512 KB) and exports each sitemap on the site that they name, with the sitemaps and pages it lists. One that
can't be exported (a line left from an old set-up, a 404) is a warning, "robots.txt names the sitemap ..., which could
not be exported: ...", not an error, unless a page links to it too; a sitemap or page it lists that fails is an error,
as for WordPress's own. Only when WordPress's sitemaps are off and no sitemap `robots.txt` names was exported does the
export warn "Sitemaps are off, so only pages reachable by links from the home page, the feed and the 404 page will be
exported." That is what "Discourage search engines" gives: it turns WordPress's sitemaps off, and the exported
`robots.txt` still names `/wp-sitemap.xml`, so that line gets its warning too.

| Plugin | Version | Tested | Result |
| --- | --- | --- | --- |
| Yoast SEO (`wordpress-seo`) | 28.9 | 24 November 2026 | 6 ok, 0 FAIL |

`bash tests/compat-seo.sh SLUG` tests another, by its wordpress.org slug. On a throwaway WordPress, as `tests/e2e.sh`
makes, with a few posts, a category, a tag and a page that nothing links to, it installs and activates the plugin,
exports, and checks one line each: the export has no errors; it has every sitemap on the site that its `robots.txt`
names; it has every published post, page, category, tag and author archive WordPress has; the page nothing links to is
there, and no other page links to it (the control); no file holds the local hostname; and `bin/check-site` passes on
it. Its last line is the table's row. It needs Docker and the network (the plugin comes from wordpress.org).

## Query Loop pagination

What it can't do, in plain words: [known limitations](known-limitations.md#query-loop-pagination).

A core Query Loop block that doesn't inherit the main query pages with a query string (`/blog/?query-1-page=2`, the
number being the loop's `queryId`; `query-page` with none), which a static host ignores. So the export saves each
page of such a loop at a plain path, `/blog/query-1-page/2/`, and rewrites the loop's links to it (next, previous and
page numbers, and core's in-place loading, which fetches the link's address as a plain file). Two loops on one page
combine, as they do on WordPress (`/blog/query-1-page/2/query-2-page/3/`), so a page's versions are every combination
the export finds by following the links. Only WordPress core's own format is known: a plugin's own pagination, and
the lists a page builder makes, are not covered. The site builder Offprint is for is Gutenberg.

- **The exporter still never fetches an address with a query string.** A version's path form has none: export mode
  answers it as WordPress would answer the query address, and prints it (only in an `<a href>`, and only a link to the
  same page and a pagination query) as the path.
- **At most 100 versions of one page besides the page itself.** Past that the publish fails, with an error naming the
  page: "has more than 100 versions of its paginated Query Loops (first seen on PAGE) ... show fewer paginated loops
  on that page, or more posts per page in them." The exporter finds versions only by fetching them, so it can't say
  how many there are. Fix it in WordPress (fewer loops on that page, or more posts to a page), then publish again.
- **A paginated loop in a template** (a single post's, say) gives every page that uses the template versions of its
  own: 500 posts, each with a loop of three pages, are 1,000 more pages to export. The publish's warnings say how many
  pages were saved as versions of paginated Query Loops, and on how many pages; an export stops at 20,000 requests,
  and its error then says how many of the addresses the export queued were versions. Put such a loop on one page
  instead, take its Pagination block away, or show more posts to a page.
- **A path form that is also something of WordPress's own** (a category whose slug is a page number, a page slugged
  `query-1-page`, a custom post type's route) fails the publish: "ADDRESS is both a page of a paginated Query Loop on
  PAGE and an address of WordPress's own; rename one". Rename the object or the loop's page. The check asks
  WordPress's own rewrite rules, so a plugin that routes requests itself, with a route ending `query-N-page/M/`, is
  not caught: one page would be saved in the other's place.
- **A version is served one level deeper than its page.** A relative link written as `foo/` or `../x/` (WordPress
  almost never prints one) would point somewhere else on the static site than it did on the page. The export follows
  it where the static site would, so a page that isn't there is a broken link, an error or a warning as for any link.
- **Old `?query-...` addresses on the live site** (bookmarks, search engines) show page 1: a static host ignores the
  query. They are not redirected.
- **A pagination link the rewrite doesn't change** in the HTML WordPress serves (one that isn't an `<a href>`, or one
  to another page's path) is warned about, as any link to an address not exported. One a script builds in the
  visitor's browser is not seen at all (the export reads the served HTML only), and on the live site it shows page 1.
  One such case comes from WordPress itself: on a version of a page that also has the main query's pagination (an
  archive showing a post whose content holds a paginated loop, or a template with both), WordPress carries the loop's
  page into the main query's links, `/category/news/page/2/?query-4-page=2`. The export warns of each; on the live
  site such a link shows that archive page, with the loop on its page 1.
- **It changes the plugin**, so a site replaces its plugin copy before its next publish (the publish says how:
  [Upgrading Offprint](#upgrading-offprint)).

It has run in WordPress and in the suites below, with core's blocks; one real site's publish (the owner's own,
on WordPress 7.1.5) has been checked in a browser, with both "Reload full page" settings and Back.

## Paginated Query Loops under themes and WordPress versions

A core Query Loop that doesn't inherit the main query pages with `?query-N-page=M`, which a static site can't answer;
the export saves each page at a plain path (`/loops/query-1-page/2/`) and links to it there.
`bash tests/compat-pagination.sh THEME_SLUG [WP_VERSION]` tests that under a theme from wordpress.org and, when a
version is given, a WordPress of that version (installed first). It uses the throwaway WordPress as `tests/e2e.sh`
does, with 13 posts, a page with two loops (three posts a page by date, and four a page by title with in-place loading)
and a page with one, a way in from the front (a block theme's navigation, or a classic theme's menu in its first
location), and checks: the export has no errors; every combination of the loops' pages, counted from the posts, is a
file; no exported file holds `?query-` (but core's interactivity router's own record of the page's address, which no
link reads); no link on a loop's page holds it or core's `cst`; from a version's page, the next link is the next path
(loop 1's from its page 2, loop 2's from its page 2, and the single loop's); loop 2's links from loop 1's page 2 keep
loop 1's page; no file holds the local hostname; and `bin/check-site` passes. Its last line is the table's row. It
needs Docker, the network and the host's PHP 8.4 or newer (`bin/check-site` is run on the export, as everywhere).
`COMPAT_PERMALINKS` sets the permalink structure: `/%postname%/` (the default) or `/%category%/%postname%/`, and
nothing else.

| Theme | Version | WordPress | Permalinks | Tested | Result |
| --- | --- | --- | --- | --- | --- |
| Twenty Twenty-Five (`twentytwentyfive`) | 1.5 | 7.1.5 | `/%postname%/` | 6 December 2026 | 12 ok, 0 FAIL |
| Twenty Twenty-Five (`twentytwentyfive`) | 1.5 | 7.1.5 | `/%category%/%postname%/` | 6 December 2026 | 12 ok, 0 FAIL |
| Twenty Twenty-Four (`twentytwentyfour`) | 1.6 | 7.1.5 | `/%postname%/` | 6 December 2026 | 12 ok, 0 FAIL |
| Twenty Twenty-Three (`twentytwentythree`) | 1.7 | 7.1.5 | `/%postname%/` | 6 December 2026 | 12 ok, 0 FAIL |
| Twenty Twenty-One (`twentytwentyone`) | 2.9 | 7.1.5 | `/%postname%/` | 6 December 2026 | 12 ok, 0 FAIL |
| Twenty Twenty (`twentytwenty`) | 3.3 | 7.1.5 | `/%postname%/` | 6 December 2026 | 12 ok, 0 FAIL |
| Astra (`astra`) | 4.14.3 | 7.1.5 | `/%postname%/` | 6 December 2026 | 12 ok, 0 FAIL |
| GeneratePress (`generatepress`) | 3.6.1 | 7.1.5 | `/%postname%/` | 6 December 2026 | 12 ok, 0 FAIL |
| Kadence (`kadence`) | 1.6.0.2 | 7.1.5 | `/%postname%/` | 6 December 2026 | 12 ok, 0 FAIL |
| Twenty Twenty-Five (`twentytwentyfive`) | 1.5 | 6.9 | `/%postname%/` | 6 December 2026 | 12 ok, 0 FAIL |
| Twenty Twenty-Four (`twentytwentyfour`) | 1.6 | 6.7 | `/%postname%/` | 6 December 2026 | 12 ok, 0 FAIL |
| Twenty Twenty-Four (`twentytwentyfour`) | 1.6 | 6.6 | `/%postname%/` | 6 December 2026 | 12 ok, 0 FAIL |
| Twenty Twenty-Four (`twentytwentyfour`) | 1.6 | 6.4 | `/%postname%/` | 6 December 2026 | 12 ok, 0 FAIL |

Every row is from the script's 12 checks.

What was run: `twentytwentyfour` on WordPress 6.4, 6.6, 6.7 and 7.1.5; `twentytwentyfive` on 6.9, and on 7.1.5 under
both permalink structures; the other themes on 7.1.5 only. Nothing was run on 6.5, 6.8, 7.0 or 7.1 before 7.1.5.
Twenty Twenty-Four 1.6 requires WordPress 6.4, and Twenty Twenty-Five 1.5 requires 6.7 (each theme's `Requires at
least`), so neither was run on a WordPress older than that.

With ordinary links, Query Loop pagination is tested on the versions the table shows, and expected to work on 6.4 and
newer: 6.4 is the oldest WordPress that has all four things the export relies on, read from core's source at the release
tags (the `query-N-page` key, 5.8; the `cst` filler of the page-number links, 5.9; `WP_HTML_Tag_Processor`, 6.2; a Query
block's `enhancedPagination`, 6.4), and the export's part of pagination (the key, the filler, the block's links) needs
nothing core added after 6.4, which the versions run are evidence of, not a proof. In-place loading needs 6.4 or newer
too, but the script checks links and files only, not what a browser does with them: in-place loading on such files has
been seen in a browser on 7.1.5, in the spike before this was built (on a static copy made by hand as the export makes
it), and after a real publish on one real site (the owner's own, 7.1.5, both "Reload full page" settings and Back), and
on no other version. On the official image's PHP 8.3 every run printed no `Deprecated` or `Notice` line (the script
shows any it sees).

## Search

Search on the static site is done in the visitor's browser, from files the publish makes under `/search/`. It matches
as WordPress's own search does (`WP_Query`'s rules for words, phrases, a leading `-` and stop words, over title,
excerpt and content, in WordPress's order) and shows the results in the theme's own markup, on the theme's own search
page. What it can't do, and what to do about it, is in [docs/known-limitations.md](known-limitations.md#search): read it
before relying on search.

It needs WordPress 6.5 or newer, and JavaScript in the visitor's browser (without it `/search/` shows the theme's
empty search page and a line saying search needs JavaScript).

### How a publish decides: the probe, and "search is off"

Before the export, a publish asks WordPress for the theme's search page: `wp offprint search-probe` writes the search
page for no words and its versions (one for no results, one for each plural form of the site's language, with a stand-in
number and a stand-in word) into `var/export/.probe`, the one folder WordPress can write. The results a version shows
are the two newest published posts whose search result can be shown (asked of export mode as the export asks, twenty
posts at a time), so the probe judges the theme, never one post that holds an embed or a script. The publish moves that
folder out of WordPress's reach (`var/search-probe`) and reads it on the Mac, with the tool's own `lib/search.php`: it
is untrusted data like everything WordPress writes, never run, and each file is read as a browser reads it (by a browser
that runs scripts and by one that doesn't). The page is **readable** when there is one place on it, the region, that
differs between the empty page and each version, the version's results sit together inside it, and what the script would
insert holds no script, event handler, frame, `meta` (but microdata's: an `itemprop` and its `content`, nothing else),
`referrerpolicy` attribute, or form but a search form to `/search/`. A search box outside the results that holds the
words in a version (a header's or a footer's) is no difference: an attribute among `value`, `placeholder`, `title`,
`alt` and `aria-label` that the empty page leaves empty (or doesn't have) and the version fills with exactly the
stand-in word is a token slot, which the script fills in the page itself, so it doesn't widen the region. Nor does a
numbered id: an `id`, `for`, `aria-labelledby`, `aria-describedby` or `aria-controls` that differs only in the number at
its end (a list's token by token), as WordPress's one counter for a request numbers a Search block's label and box
further on in a results page; the page keeps its own. Any other difference does. Search is then on, and the export is
told (`--search=on`, and `CHECK_SITE_SEARCH=on` for the checks).

When it isn't readable, search is **off**: the publish carries on, says "Warning: search is off: REASON. Search boxes
show the home page, as before. See docs/known-limitations.md.", and the export makes none of search's files and rewrites
no form (`bin/check-site` refuses an export that has search files when search is off). REASON is a whole clause of the
tool's own, never WordPress's words. When the Mac can't read the theme's page it is "the theme's search page can't be
read: " and the reading's own words: the part of the page that changes holds something the script may not insert (a
script element, an event handler, ...), the results are in two places, there is no changing part, the page can't be
parsed as a browser does. When the probe exits 3, WordPress saying search can't be made for a reason of the site's (one
fixed line, matched), it is one of: "this WordPress is older than 6.5, which search needs", "there is no published post
to show as a search result", "no published post can be shown as a search result: each holds what search can't show",
"the site language's plural rule can't be read", "the site language's plural rule has a form search can't show", or, for
a line this Offprint doesn't know, "WordPress said search can't be made, for a reason this Offprint doesn't know". A
probe that ends well but leaves no folder (or a link) gives "the search probe left no folder to read". A probe that
fails to run at all stops the publish ("The search probe failed"); so does a reading on the Mac that can't finish (PHP
missing, a file's deadline or memory, or more than 120 seconds). An older Offprint's plugin copy, which has no
`search-probe`, never gets that far: the publish refuses it first, naming it as an older copy, with the command that
replaces it ([Upgrading Offprint](#upgrading-offprint)). With `wp offprint export --search=on` run by hand on a
WordPress before 6.5, the command says "Error: Search needs WordPress 6.5 or newer." and stops.

### What the export makes

With search on, under `/search/` (every file written once, as WordPress answered):

| File | What it is |
| --- | --- |
| `index.html` | The theme's search page for no words: the page the script runs on. |
| `index.json` | The index: for each exported, searchable post, its address, title, excerpt, content (as its page shows them, as text), date and batch; the plural table, stop words and page size. Public. |
| `shell/none.html`, `shell/form-K.html`, `shell/count-N.html` | The page as the theme prints it for no results and for results, one for each plural form of the site's language. |
| `batch/N.html` | The results of twenty posts each, newest first, as the theme prints one result, marked. |
| `more.html` | The "Show more results" button: a small page whose body is a core Button block in a Buttons block that WordPress's own layout centres under the results, and whose head is what WordPress made for that render (the layout's rule for the block's container, and the Button and Buttons blocks' own stylesheets where WordPress loads a block's styles with the block), which the script adds to the search page's head as it adds a version's styles. `bin/check-site` holds that head to stylesheets of the site and styles. |

and, in the plugin's copy, `search/main.js`, `match.js`, `region.js` (the shared rule for the changing part of the
page) and `forward.js` (on the home page only: an old `/?s=WORDS` address is sent to `/search/?s=WORDS`). The four are
the tool's own and hand-written; `bin/check-site` refuses an export whose copies differ, and a test holds their hashes.
Every search form in the site that sends `s` by GET to the home page is pointed at `/search/`; fields it sends besides
`s` are ignored, and the publish warns once for each such form.

Posts are indexed only if their own page was exported; each is asked for, twenty at a time, as its page shows it. In a
result, a block that holds what the script may not insert is dropped (an embed shows as its address), and the post stays
findable; only a post whose result still holds such a thing (a frame or a script written into classic content, outside
any block) is left out, with a warning naming it. The slug `search` is kept free at the top level for every post type; a
page or route of WordPress's own at `/search/` stops the export ("rename it").

### What the publish says, and what stops it

| Message | What it means |
| --- | --- |
| `Warning: search is off: REASON. Search boxes show the home page, as before. See docs/known-limitations.md.` | The probe's answer, above (REASON a whole clause: "the theme's search page can't be read: ...", "this WordPress is older than 6.5, which search needs", ...). The site publishes. |
| `ADDRESS is left out of the site's search: its search result would hold WHAT, which search can't show.` | One post is not in the index or the batches. |
| `a search form on PAGE sends FIELDS as well as the words; the static site's search ignores them` | Extra fields in a search form. |
| `warning: search/index.json is N bytes compressed, over 2000000: ...` | A slow first search on a phone. |
| `Search can't be made: ...` (an error) | The export could not make the files (no exported post can be shown, an answer the export could not read, or WordPress did not keep the index, which on a very large site can be the database's packet size). Nothing is published. |
| `ADDRESS/search/ is an address of WordPress's own (a page or a route), and Offprint's search page needs it; rename it` (an error) | A page, draft included, or route at `/search/`. |
| a `bin/check-site` problem naming a file under `search/` | An export the checks refuse: a file missing or extra, the wrong shape, a copy of a script that isn't the tool's, a part the script would insert holding what it may not, a search form still sending to the home page, a script loaded where it may not be. Nothing is published. |

### The script, and the visitor's words

`main.js` acts only on `/search/` and `/search/index.html`. It reads the words from the page's address (`?s=`, as PHP
reads a query), finds the changing part by comparing the page's own file (fetched afresh) with the version for that many
results, finds that part in the live page (level by level, pairing the file's elements with the page's of the same name
by their order, so a class a script added on the way changes nothing; where a script put in an element of that name,
such as WordPress's skip link before 7.0 or a cookie banner, by their name and attributes, when those still pair one to
one; when it can't tell which element is the file's, or a script changed the part's own attributes, it leaves the page
as it is), and replaces it with the version's markup (keeping an `id` a script gave the part or an element in it, such
as the target of WordPress's skip link before 7.0, on the version's element at the same place when that is of the same
name and has no id of its own, and nothing else of the page's), imported node by node (never `innerHTML`; a `noscript`'s
content is not imported), with each stand-in result replaced by the real results' markup, the words as text only (into
text nodes and into the attribute values `value`, `placeholder`, `title`, `alt` and `aria-label` that held the stand-in
word exactly; outside the part, into a token slot, only where the page's own attribute is still as its file has it;
never a URL attribute, a selector or markup), and the count where the theme printed it. Every request it makes is
same-origin, to a file under `/search/` or the script's own folder, with no referrer and no words. Matching is
`match.js`: WordPress's own terms, stop words and order, over the index.

### What has been tested

The script runs in the suites in node, on a fake page built by PHP's own HTML parser (`tests/fixtures/fake-dom.js`). The
suites hold it to WordPress: `tests/e2e.sh` runs 17 searches over a throwaway WordPress and compares the static search's
posts, in order, with `WP_Query`'s; `tests/compat-search.sh` does the same under themes (the next section).

It has run in a browser once, on 8 December 2026: the owner's own Chrome, on scratch copies of two throwaway exports
(Twenty Twenty-Five and Twenty Twenty-One, on WordPress 7.2), each copy's public address replaced by the local one so
that its absolute addresses loaded (the exports themselves passed `bin/check-site` unchanged). Seen: results in
WordPress's order, and the count in the singular and the plural; "Show more results" paging to the end; Back; the `/?s=`
forwarder; the Find page's Search block; a search for markup (`<b>` and an `<img onerror>`) shown as text only; a post's
embed without its frame in its result; only same-origin fetches. Not seen: a browser with JavaScript turned off (the
line for it is in the page's source); Twenty Twenty-One's menus after a search (the throwaway had no menu); Astra and
GeneratePress in a browser; a WordPress before 7.0 in a browser. It has not been used on a real site.

Checked again on 9 December 2026, after the fixes, the same way on fresh exports: Twenty Twenty-Five on WordPress 7.2
and on 6.9 (where core's script puts the skip link first in the page), and Twenty Twenty-One on 7.2 with a menu in its
header. Seen: results on 6.9 with the skip link in place, and the skip link still reaching its target after a search;
"Show more results" centred under the results in all three, paging to the end; Twenty Twenty-One's mobile menu button
still opening the menu after a search, and its footer search box holding the words; the count in the singular and the
plural; an old `/?s=` address forwarded; a search for markup shown as text only. Still not seen: a browser with
JavaScript turned off; Astra or GeneratePress in a browser; WordPress 6.5 to 6.8 in a browser.

## Search under themes and WordPress versions

Static search (the probe, `export --search=on`, the checks and the script) works from the theme's own search page, so
how well it works depends on the theme. `bash tests/compat-search.sh THEME_SLUG [WP_VERSION]` tests it under a theme
from wordpress.org and, when a version is given, a WordPress of that version (installed first), on the throwaway
WordPress as `tests/e2e.sh` does. It makes 24 posts of plain text (each on a date of its own; twelve of them hold one
word, so that a search for it has more results than a page shows) and a page with a search form, and asks the probe, as
a publish does, whether the Mac can read the theme's search page (`lib/search.php`). A probe that fails to run (an exit
other than 0, or 3 on a WordPress before 6.5) is a FAIL. A theme it can't read is a finding, not a failure: the publish
warns and makes no search, so the run says what the probe said, and checks that an export with search off passes
`bin/check-site` (told search is off) and has no `search/`. A readable theme is exported with `--search=on` and checked:
the export has no errors (any PHP `Deprecated` or `Notice` line is shown, never a failure: none was seen);
`bin/check-site` passes with `CHECK_SITE_SEARCH=on`; the search form on the exported page sends to `/search/`; no file
holds the local host name; the index holds every post and the page; for six searches over the posts (one word, two
words, a phrase, the words reversed, one with an excluded word, one that finds nothing) `match.js`'s ids over the
exported `index.json` are WordPress's own (`WP_Query`), in WordPress's order; and `main.js`, run in node on
`tests/fixtures/fake-dom.js` by `tests/compat-search.mjs` on the exported `search/index.html` with the exported files as
the site, fetches the shell the index names for that many results, shows WordPress's first ten results in WordPress's
order with no stand-in word or number left, and shows the button when more wait and only then, and pressing it shows the
rest, in order, and takes it away; `search/more.html` holds a button; the button's own styles (the stylesheets and
styles of `more.html`'s head) are on the page in each search that showed it; and the page's skip link, where it has one,
still has its target after each search. It also prints, as notes and not checks, which element is the region (the
smallest element that differs between the empty search page and a results page: a region as wide as the site's wrapper
replaces the theme's menus too, with the results; whether a region is too wide is judged by hand, or by what the region
holds, and the run does not decide it), what makes it as wide as it is (the first difference under each of its children
that differs), the token slots outside it, and whether each shell's style text differs from the page's, and whether only
in layout class names. On a WordPress before 6.5 the probe says "Search needs WordPress 6.5 or newer." (exit 3) and
nothing else is tried of search: the run checks that line, that the probe wrote nothing, that `export --search=on` by
hand says it (`Error: ` and the line, exit 1) and stops, and then the search-off checks above, plus that the export's
output holds no PHP fatal error. On a WordPress before 7.0 the node run first does to the page what core's skip link
script does there before search's script runs (a link put in before the `.wp-site-blocks` wrapper, and the first `main`
given an id when it has none), and says so in a note. The script runs in node, not in a browser (what a browser has run
is under [What has been tested](#what-has-been-tested)). Its last line is the table's row. It needs Docker, the network
and PHP 8.4 or newer (as the checks do), and exits 0 only when no check failed.

| Theme | Version | WordPress | Tested | Result | Region |
| --- | --- | --- | --- | --- | --- |
| Twenty Twenty-Five (`twentytwentyfive`) | 1.6 | 7.2 | 9 December 2026 | search on, 50 ok, 0 FAIL | `main.wp-block-group` (the page's main) |
| Twenty Twenty-Four (`twentytwentyfour`) | 1.7 | 7.2 | 8 December 2026 | search on, 48 ok, 0 FAIL | `main.wp-block-group.alignfull` |
| Twenty Twenty-Three (`twentytwentythree`) | 1.8 | 7.2 | 8 December 2026 | search on, 48 ok, 0 FAIL | `main.wp-block-group` |
| Twenty Twenty-One (`twentytwentyone`) | 2.9 | 7.2 | 9 December 2026 | search on, 50 ok, 0 FAIL | `main.site-main#main` (the page's main: the footer's Search block outside it, its box's words a token slot, its label's `for` and box's `id` numbered ids) |
| Twenty Twenty (`twentytwenty`) | 3.3 | 7.2 | 8 December 2026 | search off: the part of the page that changes holds a script element; 6 ok, 0 FAIL | none |
| Astra (`astra`) | 4.14.4 | 7.2 | 9 December 2026 | search on, 48 ok, 0 FAIL | `div.content-area.primary#primary`, holding a `nav` |
| GeneratePress (`generatepress`) | 3.6.1 | 7.2 | 9 December 2026 | search on, 48 ok, 0 FAIL | `div.site-content#content`, holding a `header` |
| Kadence (`kadence`) | 1.6.0.2 | 7.2 | 8 December 2026 | search off: the results are in two places on the page for a search with results; 6 ok, 0 FAIL | none |
| Twenty Twenty-Four (`twentytwentyfour`) | 1.7 | 6.7 | 9 December 2026 | search on, 50 ok, 0 FAIL, with core's skip link put in first (its target, a `main` inside the region, keeps its id) | `div.wp-site-blocks`: the whole wrapper, navigation, header and footer included (a group's layout class, numbered before 6.8, and the heading differ) |
| Twenty Twenty-Four (`twentytwentyfour`) | 1.7 | 6.4 | 8 December 2026 | search off: Search needs WordPress 6.5 or newer.; 9 ok, 0 FAIL | none |
| Twenty Twenty-Four (`twentytwentyfour`) | 1.7 | 6.5 | 9 December 2026 | search on, 50 ok, 0 FAIL, with core's skip link put in first (its target keeps its id, as on 6.7) | `div.wp-site-blocks`: the whole wrapper, navigation, header and footer included (as on 6.7) |
| Twenty Twenty-Five (`twentytwentyfive`) | 1.6 | 6.9 | 9 December 2026 | search on, 48 ok, 0 FAIL, with core's skip link put in first (and the id it gives the page's main) | `main.wp-block-group` (the page's main) |

What was run: each theme above on the WordPress the throwaway's image installed that day (7.2), `twentytwentyfour` on
6.7, 6.5 and 6.4, and `twentytwentyfive` on 6.9; nothing on 6.6, 6.8, 7.0 or 7.1.x. The runs of 9 December were after
the script learned to find its region in a page another script changed (before 7.0, core's skip link goes in before the
wrapper, and without that a search on these would have shown the empty page); the rest are of 8 December, before it.
Twenty Twenty-Five and Twenty Twenty-One on 7.2 and Twenty Twenty-Four on 6.7 and 6.5 were run again on 9 December, last
after numbered ids and the ids carried inside a wide region, after the token slots, the button's own styles and the skip
link's id (50 checks from then on: the button's styles and the skip link's target were added); the other rows of 9
December are from before those, with 48 checks. A theme shows its version as installed from wordpress.org that day. Only
a block theme's or a classic theme's default search page was tried, with core's blocks, and one site of plain posts: no
plugin changes the page, and a theme's own search-page template edited in the site editor was not tried.

What the runs found:

- **Search needs WordPress 6.5 or newer.** Its reading of markup uses `WP_HTML_Tag_Processor::next_token()` and
  `paused_at_incomplete_token()`, which core added in 6.5. On 6.4 (the oldest WordPress the rest of the tool supports)
  the probe prints "Search needs WordPress 6.5 or newer." and exits 3, the publish warns that search is off for that
  reason and goes ahead without search, and `wp offprint export --search=on` by hand says the same and stops. Nothing
  answers 500: the search page's own readings fail closed (and with search off no form is pointed at `/search/`, so a
  search form goes on sending to the home page, as before search), and a forms plugin's form tag is not printed (the
  forms contract's rule for a form it can't read: its description still prints, so `bin/check-site` refuses a page that
  has one, and the form has to be left off it). - **A wide region.** On Twenty Twenty-Four on WordPress 6.5 and 6.7 the
  region is the site's whole wrapper, so a swap replaces the theme's menus, header and footer with the shell's copies
  (the shell's are the page's own, with the words in them: they look the same, but a script a theme attached to them is
  lost). What makes it wide is outside the results: a group's layout class (before 6.8 WordPress numbers those through
  the page) and the heading. Core's skip link target, the `main` its script gives an id, is inside that region, and
  keeps its id after a search (the id goes to the version's `main`). Twenty Twenty-Four on 7.2 has the narrow region
  (`main`). Twenty Twenty-One's region was the whole wrapper too, until 9 December: its footer's Search block holds the
  words in its box and numbers its label's `for` and box's `id` with WordPress's one counter for the request, which a
  results page reaches further on; the box is a token slot and the pair numbered ids now, and its region is its `main`,
  so its menus stay the page's own.
- **Style text.** A shell's style elements differ from the page's, but not in layout class names (the names
  `wp-container-...-is-layout-N` didn't differ in any theme run): the shell has between one and eight style elements
  more than the page, the block styles of what the results use (post title, post content, featured image, and so on),
  which the empty page doesn't print. The script adds those styles to the head (once), so a result looks as the theme
  makes it. A shell for nothing found has the page's styles exactly.
- Whether a theme prints the count of results varies (on 17 results, only Twenty Twenty-One printed it; the note
  the script prints is rough, a number elsewhere on the page can pass for the count): the script replaces it where it
  is, and shows nothing where it isn't.

## Tests

| Suite | Command | Needs Docker | In CI |
| --- | --- | --- | --- |
| PHP (exporter, plugin, the checks' page reader `lib/html.php`) | `composer install && vendor/bin/phpunit` | no | yes |
| JavaScript (admin bar) | `node --test tests/*.test.js` | no | yes |
| `bin/check-site` | `bash tests/check-site.test.sh` | no | yes |
| `offprint new` | `bash tests/new.test.sh` | no (stand-in `docker`, `ifconfig` and `lsof`) | yes |
| `bin/publish`, `bin/offprint` | `bash tests/publish.test.sh` | no (stand-in `docker`) | yes |
| Host adapters, `offprint adapter setup` and `doctor` | `bash tests/adapter.test.sh` | no (stand-in `docker`, `node`, `npm`, `curl` and `security`) | yes |
| `os/darwin/secret` (the Keychain) | `bash tests/secret.test.sh` | no (a stand-in `security`) | yes |
| `bin/publish-agent`, `install-agent` | `bash tests/agent.test.sh` | no | yes |
| `hosts-block.sh` | `bash tests/hosts-block.test.sh` | no | yes |
| `host-setup`, `host-undo` | `bash tests/host.test.sh` | no (a pretend machine) | yes |
| `site.json` loader | `bash tests/config.test.sh` | no | yes |
| `offprint backup verify` and `restore` | `bash tests/backup.test.sh` | no (stand-in `age` and `docker`) | yes |
| `offprint collect` | `bash tests/collect.test.sh` | no (stand-in `age`, `docker` and `security`) | yes |
| The fetch (comments and forms) | `bash tests/fetch.test.sh` | no (stand-in `ssh`, `ssh-agent`, `ssh-add`, `security` and `docker`) | yes |
| `offprint pigeonhole` | `bash tests/pigeonhole.test.sh` | no (the same stand-ins, and `age-keygen` and `curl`) | yes |
| The page's scripts (comments and forms) | `node --test tests/pigeonhole-browser.test.js` | no | yes |
| The store (comments and forms) | `node --test tests/pigeonhole-server.test.js` | no | yes |
| The store's pull command | `node --test tests/pigeonhole-pull.test.js` | no | yes |
| Names that must not be in the tool | `bash tests/names.test.sh` | no | yes |
| End to end | `bash tests/e2e.sh` | yes | no |
| A plugin that replaces WordPress's sitemaps | `bash tests/compat-seo.sh SLUG` | yes, and the network | no |
| Paginated Query Loops, under a theme and a WordPress version | `bash tests/compat-pagination.sh THEME_SLUG [WP_VERSION]` | yes, and the network | no |
| Static search, under a theme and a WordPress version | `bash tests/compat-search.sh THEME_SLUG [WP_VERSION]` | yes, and the network | no |
| The backup, with the real `age` | `bash tests/backup-real.sh` | no (but `age`, installed) | no |
| A restore, with the real tools | `bash tests/restore-real.sh` | yes, and `age` and `mkcert` | no |
| `offprint collect`, with the real `age` | `bash tests/collect-real.sh` | no (but `age`, installed) | no |
| The page's scripts, built again and opened with the real `age` | `bash tests/pigeonhole-real.sh` | no (but `age`, `npm` and the network) | no |
| Comments and a form, whole, with the real programs | `bash tests/rehearsal.sh` | yes, and `age`, `node` and the network | no |
| A running site | `bash tests/site.test.sh SITE_DIR` | yes (a set-up site) | no |

The first nineteen need only bash, git, PHP (8.4 or newer), Perl and Node. The suites that publish use a stand-in `age`
(`tests/fixtures/age-standin`); `tests/backup-real.sh` runs the real one the same ways, and is run on the Mac before a
change to the backup is merged. `tests/restore-real.sh` makes a real, throwaway site folder (`offprint new`,
`offprint setup-wp`, a publish with `--no-push`) in the compose project `offprint-restore-real`, restores into it
three ways, and removes it; it never runs the host set-up or `sudo`. `tests/e2e.sh` builds a throwaway WordPress in the compose
project `offprint-e2e` and removes it afterwards; `tests/compat-seo.sh`, `tests/compat-pagination.sh` and `tests/compat-search.sh` build the same one (`tests/e2e-setup.sh` is
their shared set-up), so they never run at the same time: each refuses to start while that project exists.
`tests/site.test.sh` reads a real, running site and changes nothing.
