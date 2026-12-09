# Known limitations

What Offprint's features can't do, said plainly, for the person who owns the site. Each item says what happens, when,
and what to do about it. The steps and the full reference are in [docs/reference.md](reference.md).

## The whole site

- **A scheduled post goes live late if your Mac, or Docker, is off at its time.** A scheduled post becomes
  published in your local WordPress, and the live site changes only at your next publish. So a
  post set for 9:00 appears on the live site after the first publish that follows 9:00, and if the Mac or Docker was
  off at 9:00, after the first publish once they are running again. What to do: publish when you want it live, or
  start the Mac and Docker before the time. Nothing else is needed; this is how a static site made on your own
  machine works, and it applies to every feature below.

## Query Loop pagination

A core Query Loop block that doesn't take over the page's main list pages with a query string
(`/blog/?query-1-page=2`), which a static host ignores. So the export saves each page of such a loop at a plain path
(`/blog/query-1-page/2/`) and points the loop's links there. What it can't do:

- **Only Gutenberg's own Query Loop is covered.** A plugin's own pagination, and the lists a page builder makes, are
  not. Their links are published as they are and, if they use a query string, show the first page on the live site.
  What to do: use the core Query Loop for a list that pages, or show everything on one page.
- **Old `?query-...` addresses show page 1.** A bookmark or a search engine's copy of an address such as
  `/blog/?query-1-page=2` reaches the live site's page 1: a static host ignores the query string and doesn't
  redirect it. Nothing to do; it's how a static site works.
- **A link a script builds in the visitor's browser is not seen.** The export reads the HTML WordPress serves. If a
  script makes a pagination link afterwards, the export can't rewrite it, and on the live site it shows page 1.
- **An archive that lists a post holding a loop can carry the loop's page into its own links.** On a category page
  that shows a post whose content has a paginated loop, WordPress can print a link such as
  `/category/news/page/2/?query-4-page=2`. The publish warns of each one. On the live site such a link shows the
  archive's page 2 with the loop on its page 1. What to do: nothing, if that is acceptable.
- **At most 100 versions of one page.** A page with several paginated loops has a version for each combination of
  their pages. Past 100 besides the page itself the publish fails, naming the page. What to do: put fewer paginated
  loops on that page, or more posts to a page in them, then publish again.
- **A loop in a template multiplies the site.** A loop in a template (a single post's, say) gives every page that
  uses the template versions of its own: 500 posts each with a loop of three pages are 1,000 more pages. The publish
  warns how many pages were saved as versions and on how many pages. An export stops at 20,000 requests, and its
  error says how many of the addresses queued were versions. What to do: put that loop on one page instead, take its
  Pagination block away, or show more posts to a page.
- **A path that WordPress also uses stops the publish.** If a category's slug is a page number, a page is slugged
  `query-1-page`, or a custom post type routes there, the publish fails and names both. What to do: rename one. The
  check asks WordPress's own rules, so a plugin that routes requests itself with a route ending `query-N-page/M/` is
  not caught, and one page would be saved in the other's place. What to do: rename the route or the page.
- **A relative link on a version page points one level deeper.** A version is served one folder below its page, so a
  link written as `foo/` or `../x/` would go somewhere else than it did in WordPress. WordPress almost never prints
  one. The export follows it where the static site would, so a missing page shows as a broken link, an error or a
  warning, like any other link. What to do: use full or root-relative links.

### What was tested

The export's part of pagination ran in WordPress and in the suites, with core's blocks, under eight themes on
WordPress 7.1.5 and, for the older versions, Twenty Twenty-Four on 6.4, 6.6 and 6.7 and Twenty Twenty-Five on 6.9
(the table in [docs/reference.md](reference.md#paginated-query-loops-under-themes-and-wordpress-versions) is the
record). Nothing was run on 6.5, 6.8, 7.0 or 7.1 before 7.1.5, though it is expected to work from 6.4. The suites
check links and files, not what a browser does with them. In a browser, a loop's pages have been seen in the spike
before this was built (in-place loading, on a static copy made by hand as the export makes it, on 7.1.5), and after a
real publish on one real site, the owner's own, on 7.1.5, with both of the Query Loop's "Reload full page" settings (on
and off) and the Back button. No other WordPress version or theme has been checked in a browser.

## Search

Search on the static site finds posts as WordPress's own search would, in the visitor's browser, from one file the
publish makes (`/search/index.json`). Each item below says what happens, when, and what to do. The note on scheduled
posts above applies to it too. How it works and what it makes is in [docs/reference.md](reference.md#search).

### What it needs

- **Search is off when the theme's search page can't be read.** A publish asks WordPress for the theme's search page
  (with two of your newest posts whose results can be shown standing in for results, so one post can't turn search off)
  and reads it on your Mac. When the part of the page that changes can't be found or can't be trusted, the publish says
  "Warning: search is off: the theme's search page can't be read: REASON", goes ahead, and your search boxes show the
  home page, as they did before. Found so far: Twenty Twenty (the part of its search page that changes holds a script
  element) and Kadence (its results are in two places on the page). What to do: use a theme whose search page can be
  read, or, on a block theme, edit the Search template in the Site Editor. The other themes tried are in the table in
  [docs/reference.md](reference.md#search-under-themes-and-wordpress-versions).
- **It needs WordPress 6.5 or newer.** It reads markup with a part of WordPress's HTML tag processor that 6.4 lacks. On
  6.4 the publish warns that search is off ("this WordPress is older than 6.5, which search needs") and goes ahead
  without it. What to do: update WordPress.
- **It needs JavaScript in the visitor's browser.** Without it, `/search/` shows the theme's empty search page and one
  line saying search needs JavaScript. Nothing to do.
- **A site with no published post to show as a result has no search yet.** The probe needs one; the publish says so,
  and search comes on at the first publish after the first post. The same when every published post holds something
  search can't show in a result (a frame or a script written into its content): the publish says "no published post
  can be shown as a search result".
- **A translation plugin that replaces WordPress's translations object for the site's language turns search off**
  ("the site language's plural rule can't be read"), because the tool will not guess how that language counts. What to
  do: leave that plugin's replacement off for the site's language, or go without search.
- **A page or route of WordPress's own at `/search/` stops the publish**, including a draft page slugged `search`
  (made before Offprint reserved the slug). What to do: rename it. A new page titled "Search" is given `search-2`; the
  slug is kept free at the top level for every post type, attachments included.

### What a visitor gets

- **It matches as WordPress does, over the text the pages show.** Title, excerpt and content, with WordPress's own
  rules for words, quotes, a leading `-` and stop words, in WordPress's order, over the text of each exported page,
  not the markup. A word that is only in markup (an attribute, a block comment) is not found, where WordPress would find
  it. There is no typo tolerance, no stemming and no ranking of its own.
- **Letters and case are compared as the site's database does.** Checked against MariaDB 11 for Latin, Greek,
  Cyrillic, extended and fullwidth letters; about 30 rare pairs differ (digraphs such as dž, the Greek iota subscript);
  other scripts were not checked.
- **What is not searched.** As in WordPress: comments, tags, categories and authors. Also not: media (attachments),
  posts whose own page wasn't exported, password-protected posts, drafts and private posts, and the posts page (the page
  that lists your posts, which WordPress would find by its title).
- **A plugin's changes to WordPress's search are not followed.** A plugin that hides posts from the main search query or
  changes which columns search reads, and a changed exclusion prefix (`-`), have no effect on the static search.
- **A result is drawn in the theme's own markup, minus what can't be inserted safely.** An embed (a video, a tweet), a
  hand-written form, an event handler or a `meta` (but microdata's: an `itemprop` and its `content`) inside a result
  isn't shown there (an embed shows as its address). A post whose result still can't be shown safely is left out of
  search, and the publish names it. What to do: nothing, or change the post.
- **The count of results is printed in the theme's own words.** On a site in a language the theme has no translation
  for, a plural form the theme doesn't have may show. A theme that prints the count or the visitor's words inside a
  longer attribute value (an `aria-label` such as "N results") shows a stand-in there.
- **Results come as many at a time as Settings, Reading says**, then a "Show more results" button (a core Button
  block, in a Buttons block that carries WordPress's own centring; the button's file carries the styles WordPress made
  for it, the rule that centres its container and the block's own stylesheet, and the script adds them to the search
  page: the end-to-end suite checks the exported file has them; whether it sits centred since has not been checked in a
  browser yet; a classic theme may still show it otherwise than its own buttons).
- **On some themes the part of the page that changes is wider than the results.** A search box outside the results that
  shows the words (a header's or a footer's widget) no longer widens it: search fills it in the page itself. What still
  widens it is anything else the theme prints differently around the results for a search: the words or the count in
  another attribute or in text outside the results, another class on a wrapper, a box that already holds something on
  the empty page, or a class WordPress numbers through the page (a block's layout class before WordPress 6.8, as on
  Twenty Twenty-Four on 6.5 and 6.7). An `id`, `for` or `aria-` reference WordPress numbers through the page (a Search
  block's label and box, on Twenty Twenty-One) no longer widens it. Then the whole wrapper may be swapped, header and
  footer included, so the theme's menus are replaced by the search page's own copy of them, and a menu that relies on a
  script may not open after a search. What to do: see the region column of reference.md's table; a theme with a narrower
  region doesn't have this.
- **A script that changes the page before search's runs.** Search finds the part to swap in the page as the browser has
  it then: an element a script put in (WordPress's own skip link, before 7.0; a cookie banner) is passed over, and so is
  a class a script added on the way. But when a script put in an element just like one on the way, or put one in and
  changed one of the page's own of that name too, or changed the part itself (its class, say), search can't tell which
  is which, and shows the empty search page rather than guess. An `id` a script gave the part itself (WordPress's skip
  link target, before 7.0) is kept after a search, and so is one it gave an element inside the part, on the version's
  element at the same place when that is of the same name and has no id of its own. A search box outside the part whose
  words a script already changed is left as the script made it. What to do: nothing, or have that script leave the
  search page alone.
- **Old addresses.** `/?s=WORDS` (a bookmark, a search engine's structured data) is forwarded from the home page to
  `/search/?s=WORDS`. WordPress's pretty address `/search/WORDS/` is not served: it is a 404 on the static site.
- **A search form with more fields is pointed at `/search/` like the rest, and the extra fields are ignored** (a post
  type, a category drop-down). The publish says so. What to do: nothing, or take the field out of the form.
- **A forms plugin's form on WordPress before 6.5 isn't printed while its description is**, so the checks refuse the
  page. No forms integration exists yet, so this affects no one today.

### Privacy, size and building

- **The visitor's words reach your host in the search page's address** (`/search/?s=WORDS`), as with any server-side
  search: the host's logs, and a CDN's, can hold them. The script's own requests carry no words and no Referer, and
  fetch only files under `/search/` and the script's own folder; your host also sees which of those files were fetched.
  What to do: if that matters, say so in your site's privacy notice, or don't offer search.
- **The index is public.** `/search/index.json` holds the shown text (title, excerpt and content as the page shows
  them) of every exported, searchable post: nothing a visitor couldn't already read on the site, in one file.
- **One index file is fetched on the first search, and a large one is slow.** The publish warns when it is over about
  2 MB compressed (slow on a phone). A very large site may also make the database refuse the index while the export
  builds it (the export stops and says WordPress didn't keep its run). Results are fetched in files of 20 posts.
- **WordPress reads crafted markup more leniently than the Mac's checks do.** Such a page fails the publish (the checks
  are the backstop). Nothing is published.

### What was tested

The suites: PHPUnit; node, with the script run on a fake page built by PHP's own HTML parser; the checks; the publish
suite; and the end-to-end suite, where 17 searches over a throwaway WordPress gave the same posts, in the same order,
as WordPress's own search. Under themes: the table in [docs/reference.md](reference.md#search-under-themes-and-wordpress-versions)
(eight themes on WordPress 7.2, Twenty Twenty-Four on 6.4, 6.5 and 6.7, and Twenty Twenty-Five on 6.9; on a
WordPress before 7.0, with core's skip link put into the page first, as WordPress does).

In a browser, once, on 8 December 2026: the owner's own Chrome, on scratch copies of two throwaway exports (Twenty
Twenty-Five and Twenty Twenty-One, on WordPress 7.2), each copy's public address replaced by the local one so that its
absolute addresses loaded (the exports themselves passed `bin/check-site` unchanged). Seen: results in WordPress's
order, and the count in the singular and the plural; "Show more results" paging to the end; Back; an old `/?s=` address
forwarded; the Find page's Search block; a search for markup (`<b>` and an `<img onerror>`) shown as text only; a post's
embed without its frame in its result; and only same-origin fetches. Not seen: a browser with JavaScript turned off (the
line for it is in the page's source); Twenty Twenty-One's menus after a search (the throwaway had no menu); Astra or
GeneratePress in a browser; a WordPress before 7.0 in a browser. **No real site has used it.**

Checked again on 9 December 2026, after the fixes, the same way on fresh exports: Twenty Twenty-Five on WordPress 7.2
and on 6.9 (where core's script puts the skip link first in the page), and Twenty Twenty-One on 7.2 with a menu in its
header. Seen: results on 6.9 with the skip link in place, and the skip link still reaching its target after a search;
"Show more results" centred under the results in all three, paging to the end; Twenty Twenty-One's mobile menu button
still opening the menu after a search, and its footer search box holding the words; the count in the singular and the
plural; an old `/?s=` address forwarded; a search for markup shown as text only. Still not seen: a browser with
JavaScript turned off; Astra or GeneratePress in a browser; WordPress 6.5 to 6.8 in a browser.
