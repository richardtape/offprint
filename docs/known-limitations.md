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
record). Nothing was run on 6.5, 6.8, 7.0 or 7.1 before 7.1.5, though it is expected to work from 6.4.
The suites check links and files, not what a browser does with them. In a browser, a loop's pages have been seen in the spike before this was
built (in-place loading, on a static copy made by hand as the export makes it, on 7.1.5), and after a real publish on
one real site, the owner's own, on 7.1.5, with both of the Query Loop's "Reload full page" settings (on and off) and
the Back button. No other WordPress version or theme has been checked in a browser.

## Search

Search on the static site finds posts as WordPress's own search would, in the visitor's browser, from one file the
publish makes (`/search/index.json`). Each item below says what happens, when, and what to do. The note on scheduled
posts above applies to it too. How it works and what it makes is in [docs/reference.md](reference.md#search).

### What it needs

- **Search is off when the theme's search page can't be read.** A publish asks WordPress for the theme's search page
  and reads it on your Mac. When the part of the page that changes can't be found or can't be trusted, the publish says
  "search is off" with the reason, goes ahead, and your search boxes show the home page, as they did before. Found so
  far: Twenty Twenty (the part of its search page that changes holds a script element) and Kadence (its results are in
  two places on the page). What to do: use a theme whose search page can be read, or, on a block theme, edit the
  Search template in the Site Editor. The other themes tried are in the table in
  [docs/reference.md](reference.md#search-under-themes-and-wordpress-versions).
- **It needs WordPress 6.5 or newer.** It reads markup with a part of WordPress's HTML tag processor that 6.4 lacks. On
  6.4 the publish warns that search is off for that reason and goes ahead without it. What to do: update WordPress.
- **It needs JavaScript in the visitor's browser.** Without it, `/search/` shows the theme's empty search page and one
  line saying search needs JavaScript. Nothing to do.
- **A site with no published post to show as a result has no search yet.** The probe needs one; the publish says so,
  and search comes on at the first publish after the first post.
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
  hand-written form or an event handler inside a result isn't shown there (an embed shows as its address). A post whose
  result still can't be shown safely is left out of search, and the publish names it. What to do: nothing, or change the
  post.
- **The count of results is printed in the theme's own words.** On a site in a language the theme has no translation
  for, a plural form the theme doesn't have may show. A theme that prints the count or the visitor's words inside a
  longer attribute value (an `aria-label` such as "N results") shows a stand-in there.
- **Results come as many at a time as Settings, Reading says**, then a "Show more results" button (a core Button
  block, centred under the results by WordPress's own layout; a classic theme may not style it, or may show it
  differently if it doesn't load the block styles).
- **On some themes the part of the page that changes is wider than the results.** Twenty Twenty-One (and Twenty
  Twenty-Four on WordPress 6.7) swap the whole page wrapper, header and footer included, so their menus are replaced by
  the search page's own copy of them, and a menu that relies on a script may not open after a search. What to do: see the
  region note in reference.md's table; a theme with a narrower region doesn't have this. This was not looked at in a
  browser.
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
(eight themes on WordPress 7.2, and one on 6.4, 6.5 and 6.7). **No browser has run the script yet, and no real site has
used it**; a check in a browser will follow, and this section will say what it found.
