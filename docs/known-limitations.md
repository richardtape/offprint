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

Search for a static site is being built. Its limits will be listed here when it ships. The note on scheduled posts
above applies to it too.

Search needs WordPress 6.5 or newer (it reads markup with a part of WordPress's HTML tag processor that 6.4 lacks). On
6.4 the publish warns that search is off for that reason and goes ahead without it; see the table in
[docs/reference.md](reference.md#search-under-themes-and-wordpress-versions).
