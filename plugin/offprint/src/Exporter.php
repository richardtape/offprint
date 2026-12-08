<?php
declare(strict_types=1);

namespace Offprint;

// Loaded by WordPress, WP-CLI or PHPUnit; never requested on its own.
if (!defined('ABSPATH') && PHP_SAPI !== 'cli') {
    exit;
}

use Closure;
use InvalidArgumentException;
use RuntimeException;
use SplQueue;
use Throwable;

/**
 * The crawl behind `wp offprint export`: fetches every public page, and every file those pages
 * use, from WordPress's own logged-out front end, and writes them into an empty folder.
 *
 * It works in public addresses throughout, because that is what export-mode pages contain; the
 * Fetcher turns each into a request. No WordPress functions: PHPUnit runs it with a fake Fetcher,
 * and tests/e2e.sh runs it against WordPress.
 */
final class Exporter
{
    private const MAX_REDIRECTS = 5;
    private const REDIRECTS = [301, 302, 303, 307, 308];
    private const JS_TYPES = [
        'text/javascript', 'application/javascript', 'application/x-javascript',
        'text/ecmascript', 'application/ecmascript',
    ];
    /** Feeds. Only the main one, at /feed/, is exported: every post in another is on the site already. */
    private const FEED_TYPES = ['application/rss+xml', 'application/atom+xml', 'application/rdf+xml'];
    /** The referrer named for an address WordPress itself gave. */
    private const SEED = 'WordPress';
    /**
     * The most versions of one page (its paginated Query Loops' pages) the export keeps. Each version is a page to
     * fetch and save, and a page's number of loops times their pages is the stranger's (or a theme's) to choose.
     */
    private const MAX_PAGE_VERSIONS = 100;
    /** The referrer named for a sitemap the site's robots.txt names. */
    private const ROBOTS = 'robots.txt';
    /**
     * How much of robots.txt is read for its Sitemap: lines (it is saved whole). Search engines read about this much
     * and ignore the rest, so a line past it would do nothing on the live site either.
     */
    private const ROBOTS_BYTES = 512 * 1024;
    private const SITEMAPS_OFF = 'Sitemaps are off, so only pages reachable by links from the home page, '
        . 'the feed and the 404 page will be exported.';

    private string $public_origin;
    private string $public_host;
    /** @var array<string, string> What no written file may contain: label => text. */
    private array $forbidden;

    private Report $report;
    private Output $output;
    /** @var SplQueue<array{0: string, 1: string}> Addresses to fetch, each with the page that led to it. */
    private SplQueue $queue;
    /** @var array<string, true> The key() of every address queued so far. */
    private array $seen = [];
    /** @var array<string, true> The key() of every address with an outcome: saved, or named in an error or warning. */
    private array $accounted = [];
    /** @var array<int, array{0: string, 1: string, 2: string}> [address, the target it handed off to, referrer]. */
    private array $handoffs = [];
    /** @var array<string, array{0: string, 1: int}> Refused address => [first page using it, pages using it]. */
    private array $refused = [];
    /** @var array<string, array{0: string, 1: string, 2: int}> Form => [action, first page with it, pages with it]. */
    private array $forms = [];
    /** @var array<string, string> Search forms' extra fields, by their list: the first page that had them. */
    private array $search_extras = [];
    /** Whether this run makes the search files (it has a $then): then a GET form with an s to /search/ works. */
    private bool $search = false;
    /** @var array<string, array{0: string, 1: string}> A form its plugin did not show (HANDLER:FORM) => [why, first page that said so]. */
    private array $unsupported = [];
    /** @var array<string, array{0: string, 1: int}> key() of an address the export may fetch => [first page linking to it, pages linking to it]. */
    private array $linked = [];
    /** @var array<string, string> key() => address, of each feed that was fetched and not exported (any but the main one). */
    private array $skipped_feeds = [];
    /**
     * @var array<string, string> key() of each address queued for robots.txt => the sitemap robots.txt names: the
     *      address itself, or the one whose redirect led here.
     */
    private array $robots = [];
    /** @var array<string, array{0: string, 1: string}> key() of an address in $robots that failed => [what, why]. */
    private array $robots_failed = [];
    /** Whether any address in $robots was saved. */
    private bool $robots_saved = false;
    private int $requests = 0;
    /**
     * @var array<string, int> Page path => how many of its versions (the addresses a paginated Query Loop's pages are
     *      saved at, see Query_Pages) have been queued.
     */
    private array $versions = [];
    /** @var array<string, string> Page path => the page that first linked to a version past the limit. */
    private array $too_many = [];
    /** @var array<string, int> Page path => how many of its versions were saved. */
    private array $saved_versions = [];
    /** @var list<string> The file of each page saved with its own body (no redirect's copy), in the order saved. */
    private array $pages = [];

    /**
     * @param string $local_host   The host WordPress really answers to (the site's local host).
     * @param string $secret       Export mode's secret. Neither may appear in a written file.
     * @param int    $max_requests The most requests one export makes.
     * @param string $accepted_post The address of the one form that works on the static site though nothing there
     *                              takes a form (a site's pigeonhole: its comment form, and a forms plugin's form
     *                              made through Forms, which can't post by themselves, method "dialog", and whose
     *                              script sends what they hold), or none. Such a form gets no warning; one that
     *                              would post or get that address still does.
     */
    public function __construct(
        string $public_origin,
        private Fetcher $fetcher,
        string $local_host,
        string $secret,
        private int $max_requests = 20000,
        private string $accepted_post = ''
    ) {
        $this->public_origin = rtrim($public_origin, '/');
        $this->public_host = strtolower((string) parse_url($this->public_origin, PHP_URL_HOST));
        $this->forbidden = [$local_host => $local_host, 'the export secret' => $secret];
    }

    /**
     * What is wrong when WordPress answers its search page (/search/) with 409: a page or a route of WordPress's own is
     * at the address (made before Offprint reserved the slug search), which the search page needs (Search.php). Said by
     * the export and by the search probe (Command::search_probe()), with the public origin.
     */
    public static function search_clash(string $public_origin): string
    {
        return rtrim($public_origin, '/') . "/search/ is an address of WordPress's own (a page or a route), and Offprint's search page needs it; rename it";
    }

    /**
     * Exports from $seeds, then, if $then is given and the crawl ended within its request limit, gives $then the file of
     * every page it saved with that page's own body (as Paths::to_file() names it: never a redirect's copy, the 404 page
     * or anything but a page) and the report (for its warnings), and fetches what $then gives back as it fetched the
     * seeds, following its links in turn: a second pass, for files made from what the first exported (the search's,
     * Command::export()). $then answers a list of addresses, or words saying why there are none, which are an error.
     * An address it gives that the crawl took already (a page linked to it) is an error (R26): what was saved there is
     * not what the second pass would have made. The search page is the one exception: it doesn't depend on the crawl.
     *
     * @param null|Closure(list<string>, Report): (list<string>|string) $then
     */
    public function run(string $out_dir, Seeds $seeds, ?Closure $then = null): Report
    {
        $this->report = new Report();
        $this->queue = new SplQueue();
        $this->seen = $this->accounted = $this->handoffs = $this->refused = $this->forms = $this->unsupported = $this->linked = $this->skipped_feeds = [];
        $this->robots = $this->robots_failed = [];
        $this->robots_saved = false;
        $this->requests = 0;
        $this->versions = $this->too_many = $this->saved_versions = [];
        $this->pages = [];
        $this->search = $then !== null;
        $this->search_extras = [];
        foreach ($seeds->warnings as $warning) {
            $this->report->warning($warning);
        }
        foreach ($seeds->errors as $error) {
            $this->report->error($error);
        }
        try {
            $this->output = new Output($out_dir);
        } catch (RuntimeException $e) {
            $this->report->error($e->getMessage());
            return $this->report;
        }

        try {
            $this->export_404_page();
        } catch (Throwable $e) {
            $this->report->error("The 404 page could not be exported: {$e->getMessage()}");
        }
        foreach ($seeds->addresses as $url) {
            if (Rules::should_fetch($url, $this->public_origin)) {
                $this->enqueue($url, self::SEED);
            } else {
                $this->report->error("WordPress gave $url as a starting address, but the export may not fetch it.");
            }
        }
        $this->crawl();
        if ($then !== null && $this->queue->isEmpty()) {
            $more = $then($this->pages, $this->report);
            if (is_string($more)) {
                $this->report->error($more);
            } else {
                foreach ($more as $url) {
                    if (is_string($url) && isset($this->seen[self::key($url)]) && $url !== $this->public_origin . '/search/') {
                        $linked = $this->linked[self::key($url)][0] ?? self::SEED;
                        $this->report->error("$url is one of the search's files, but the crawl took it already (linked from $linked).");
                    } elseif (is_string($url) && Rules::should_fetch($url, $this->public_origin)) {
                        $this->enqueue($url, self::SEED);
                    } else {
                        $this->report->error('WordPress gave ' . (is_string($url) ? $url : 'something') . ' as a starting address, but the export may not fetch it.');
                    }
                }
                $this->crawl();
            }
        }

        if ($this->queue->isEmpty()) {
            // A hand-off whose target never gave a page (a slash loop, say) would otherwise lose it silently.
            foreach ($this->handoffs as [$url, $target, $from]) {
                if (isset($this->skipped_feeds[self::key($target)])) {
                    $this->skipped_feeds[self::key($url)] = $url; // "/about/feed" to "/about/feed/": the same feed.
                } elseif (!isset($this->accounted[self::key($target)])) {
                    $this->report_failure($url, $url, "redirects to $target, which gave no page to save", $from);
                }
            }
        }
        // A stale Sitemap: line must not stop a publish, so a sitemap only robots.txt names is a warning; but a page
        // linking to it too has a broken link, which is an error, whichever of the two was read first.
        foreach ($this->robots_failed as $key => [$what, $why]) {
            if (isset($this->linked[$key])) {
                $this->report->error("$what $why (linked from {$this->linked[$key][0]}).");
                continue;
            }
            $named = $this->robots[$key];
            $it = match (true) {
                $what === $named => 'it',
                str_starts_with($what, "$named (") => 'it' . substr($what, strlen($named)), // "(redirected to ...)"
                default => $what,
            };
            $this->report->warning("robots.txt names the sitemap $named, which could not be exported: $it $why");
        }
        if ($seeds->sitemaps_off && !$this->robots_saved) {
            // First, where it always was: it says what the rest of the report is missing.
            array_unshift($this->report->warnings, self::SITEMAPS_OFF);
        }
        foreach ($this->forms as [$action, $page, $pages]) {
            $this->report->warning(sprintf(
                "a form posting to %s is on %d %s, first seen on %s; it won't work on the static site",
                $action, $pages, $pages === 1 ? 'page' : 'pages', $page
            ));
        }
        // A search form sends what it holds besides the words (a hidden post type, say): the static site's search takes
        // the words alone, so that part of what the form says is lost.
        foreach ($this->search_extras as $fields => $page) {
            $this->report->warning("a search form on $page sends $fields as well as the words; the static site's search ignores them");
        }
        // A form a forms plugin left out of the page, because the static site can't do what it needs: without a word
        // here, a form that is simply missing from the published site would go unseen.
        foreach ($this->unsupported as $form => [$why, $page]) {
            $this->report->warning("a form ($form) is not shown on the static site: $why; first seen on $page");
        }
        // A feed not exported is like a refused address: a page linking to it gets the same warning, and so does
        // robots.txt naming it as a sitemap.
        foreach ($this->skipped_feeds as $key => $address) {
            if (isset($this->linked[$key])) {
                $this->refused[$address] ??= $this->linked[$key];
            } elseif (isset($this->robots[$key])) {
                $this->refused[$address] ??= [self::ROBOTS, 1];
            }
        }
        // One error for each page whose versions went past the limit, naming the page that first linked past it.
        foreach ($this->too_many as $path => $page) {
            $this->report->error(sprintf(
                '%s%s has more than %d versions of its paginated Query Loops (first seen on %s). A static site needs a file '
                . 'for each; show fewer paginated loops on that page, or more posts per page in them.',
                $this->public_origin, $path, self::MAX_PAGE_VERSIONS, $page
            ));
        }
        foreach ($this->refused as $address => [$page, $pages]) {
            $this->report->warning("$page links to $address, which is not exported" . ($pages > 1 ? " ($pages pages in all)." : '.'));
        }
        // How many files the paginated loops made, so the owner sees it: one loop in a template every post uses gives
        // every post its versions, which multiplies the site, and the 100-per-page limit never says so. A warning, as
        // the publish shows warnings (the summary line only goes to its log).
        if ($this->saved_versions !== []) {
            $this->report->warning(sprintf(
                '%s saved as versions of paginated Query Loops, on %s.',
                self::count_of(array_sum($this->saved_versions), 'page'),
                self::count_of(count($this->saved_versions), 'page')
            ));
        }
        return $this->report;
    }

    /** Fetches what is queued, and what that leads to, until nothing is left or the request limit is reached. */
    private function crawl(): void
    {
        while (!$this->queue->isEmpty()) {
            if ($this->requests >= $this->max_requests) {
                $this->report->error(sprintf(
                    'Stopped at %d requests, the most one export makes, with %d addresses still to fetch.%s',
                    $this->max_requests,
                    count($this->queue),
                    $this->versions_queued()
                ));
                return;
            }
            [$url, $from] = $this->queue->dequeue();
            try {
                $this->export($url, $from);
            } catch (Throwable $e) {
                $this->fail($url, $url, "could not be exported: {$e->getMessage()}", $from);
            }
        }
    }

    /**
     * For the request cap's error: how many of the addresses queued were versions of paginated loops, and of how many
     * pages, when any were, as a loop in a template every post uses is the likeliest way to reach the cap.
     */
    private function versions_queued(): string
    {
        if ($this->versions === []) {
            return '';
        }
        $queued = array_sum(array_map(fn (int $n) => min($n, self::MAX_PAGE_VERSIONS), $this->versions));
        // "Of the addresses this export queued": the count covers the whole run, so it can be more than the "still to
        // fetch" beside it in the cap's error, and must not read as a part of that number.
        return sprintf(
            ' Of the addresses this export queued, %d %s, on %s: a loop in a template every post uses gives every post'
            . ' its own.',
            $queued,
            $queued === 1 ? 'was a version of a paginated Query Loop' : 'were versions of paginated Query Loops',
            self::count_of(count($this->versions), 'page')
        );
    }

    /** "1 page", "2 pages". */
    private static function count_of(int $n, string $one, string $many = ''): string
    {
        return $n . ' ' . ($n === 1 ? $one : ($many === '' ? $one . 's' : $many));
    }

    /** An address that doesn't exist: its body becomes 404.html, and its links are followed. */
    private function export_404_page(): void
    {
        $url = $this->public_origin . '/offprint-404-probe-' . bin2hex(random_bytes(8)) . '/';
        $this->seen[self::key($url)] = true;
        $response = $this->fetch($url);
        if (is_string($response)) {
            $this->report->error("The 404 page could not be fetched: $response.");
        } elseif ($response['status'] !== 404) {
            fclose($response['body']);
            $to = $response['location'] === '' ? '' : " (to {$response['location']})";
            $this->report->error("$url answered {$response['status']}$to, not 404, so there is no 404 page.");
        } else {
            $this->save('404.html', $response, $url, 'the 404 page', true);
        }
    }

    /** Fetches one address, following redirects within the site, and saves what it gets. */
    private function export(string $url, string $from): void
    {
        $current = $url;
        for ($hops = 0; ; $hops++) {
            $response = $this->fetch($current);
            if (is_string($response)) {
                $this->fail($url, $current, "could not be fetched: $response", $from);
                return;
            }
            if (!in_array($response['status'], self::REDIRECTS, true)) {
                break;
            }
            fclose($response['body']);
            $target = Links::resolve($response['location'], $current);
            if ($target === null || !Rules::should_fetch($target, $this->public_origin)) {
                $this->fail($url, $current, "redirects to {$response['location']}, which is not exported", $from);
                return;
            }
            if (self::key($target) === self::key($current) && parse_url($target, PHP_URL_QUERY) === parse_url($current, PHP_URL_QUERY)) {
                $this->fail($url, $current, 'redirects to itself', $from);
                return;
            }
            if (Paths::is_folder((string) parse_url($url, PHP_URL_PATH)) && !Paths::is_folder((string) parse_url($target, PHP_URL_PATH))) {
                // An attachment page that sends you to the image, say. The image is exported; the page can't be.
                $this->report->warning("$url redirects to the file $target; links to it will not work on the static site (first seen on $from)");
                $this->accounted[self::key($url)] = true;
                $this->enqueue_after($url, $target, $from);
                return;
            }
            if ($hops === 0 && self::key($target) !== self::key($url) && self::same_file($url, $target)) {
                // "/about" to "/about/": just another link to that page. Checked at the end.
                $this->handoffs[] = [$url, $target, $from];
                $this->enqueue_after($url, $target, $from);
                return;
            }
            if ($hops === self::MAX_REDIRECTS) {
                $this->fail($url, $url, 'redirects more than ' . self::MAX_REDIRECTS . ' times', $from);
                return;
            }
            $current = $target;
        }

        $what = $current === $url ? $url : "$url (redirected to $current)";
        if ($response['status'] !== 200) {
            fclose($response['body']);
            // A version of a paginated loop and an address of WordPress's own are the same path, and WordPress says
            // so with a 409. Without this it would read as any failure, and the owner couldn't tell what to change.
            $versions = $response['status'] === 409 ? Query_Pages::from_path((string) parse_url($url, PHP_URL_PATH)) : null;
            if ($versions !== null) {
                $this->accounted[self::key($url)] = true;
                $this->report->error(sprintf(
                    "%s is both a page of a paginated Query Loop on %s%s and an address of WordPress's own; rename one (linked from %s).",
                    $url, $this->public_origin, $versions['path'], $from
                ));
                return;
            }
            // The search page and a page or route of WordPress's own are the same address, and WordPress says so with
            // a 409 (Search::refuse_clash()): the owner must rename the other, so the error says which and what to do.
            if ($response['status'] === 409 && $url === $this->public_origin . '/search/') {
                $this->accounted[self::key($url)] = true;
                $this->report->error(self::search_clash($this->public_origin) . " (linked from $from).");
                return;
            }
            $this->fail($url, $what, "answered {$response['status']}", $from);
            return;
        }
        if (in_array($response['type'], self::FEED_TYPES, true) && (string) parse_url($url, PHP_URL_PATH) !== '/feed/') {
            // A tag's, a category's or a post's comments feed. Not an error; a page linking here is warned about at the end.
            fclose($response['body']);
            $this->skipped_feeds[self::key($url)] = $url;
            $this->accounted[self::key($url)] = true;
            return;
        }
        try {
            // Written where it was asked for, so the address that linked here works.
            $file = Paths::to_file((string) parse_url($url, PHP_URL_PATH), $response['type']);
        } catch (InvalidArgumentException $e) {
            fclose($response['body']);
            $this->fail($url, $what, "cannot be saved: {$e->getMessage()}", $from);
            return;
        }
        // A body from another address is that page's, and is read when that page itself is fetched. The site's own
        // robots.txt (that path exactly, whatever its type) is read for its Sitemap: lines, as what is saved there.
        $read = self::key($current) === self::key($url);
        $robots = (string) parse_url($url, PHP_URL_PATH) === '/robots.txt';
        $saved = $this->save($file, $response, $current, $url, $read, $robots);
        if ($saved && $read && ($response['type'] === 'text/html' || $response['type'] === 'application/xhtml+xml')) {
            $this->pages[] = $file;
        }
        if ($saved && isset($this->robots[self::key($url)])) {
            $this->robots_saved = true;
        }
        $version = $saved ? Query_Pages::from_path((string) parse_url($url, PHP_URL_PATH)) : null;
        if ($version !== null) {
            $this->saved_versions[$version['path']] = ($this->saved_versions[$version['path']] ?? 0) + 1;
        }
        $this->accounted[self::key($url)] = true;
        if (!$read) {
            $this->enqueue_after($url, $current, $from);
        }
    }

    /** One request, counted. A compressed body can't be read or rewritten, so it is refused. */
    private function fetch(string $url): array|string
    {
        $this->requests++;
        $response = $this->fetcher->get($url);
        if (is_array($response) && $response['encoding'] !== '' && strtolower($response['encoding']) !== 'identity') {
            fclose($response['body']);
            return "it came back compressed (Content-Encoding: {$response['encoding']}), which the export cannot read";
        }
        return $response;
    }

    /**
     * Writes a response's body at $file and, if $read, follows what it refers to; if $robots, the sitemaps it names.
     *
     * @param array{status: int, type: string, location: string, encoding: string, body: resource} $response
     * @param string $base The address the body came from, for its relative links.
     * @param string $page The page as the report names it, and the referrer of its links.
     * @return bool Whether it was written.
     */
    private function save(string $file, array $response, string $base, string $page, bool $read, bool $robots = false): bool
    {
        $body = $response['body'];
        try {
            [$bytes, $found] = $this->output->write($file, $body, $page, $this->forbidden);
        } catch (RuntimeException $e) {
            fclose($body);
            $this->report->error("$page cannot be saved: {$e->getMessage()}");
            return false;
        }
        $this->report->files++;
        $this->report->bytes += $bytes;
        foreach ($found as $what) {
            // The backstop: export mode should have rewritten it, or the content names it as text.
            $this->report->error("$page contains $what, which must never be published.");
        }

        $type = $response['type'];
        $html = $type === 'text/html' || $type === 'application/xhtml+xml';
        $extract = match (true) {
            !$read => null,
            $html => Links::from_html(...),
            $type === 'text/css' => Links::from_css(...),
            in_array($type, self::JS_TYPES, true) => Links::from_module(...),
            // Sitemaps. Feeds (rss+xml, atom+xml) are not read: every post in them is listed already.
            $type === 'application/xml', $type === 'text/xml' => Links::from_sitemap(...),
            default => null,
        };
        if ($extract instanceof Closure) {
            rewind($body);
            $text = (string) stream_get_contents($body);
            if ($html) {
                $this->note_forms(Links::forms($text, $base), $page);
                foreach (Links::unsupported_forms($text) as ['form' => $form, 'why' => $why]) {
                    $this->unsupported[$form] ??= [$why, $page];
                }
            }
            foreach ($extract($text, $base) as $link) {
                $this->consider($link, $page);
            }
        }
        if ($robots) {
            rewind($body);
            $text = (string) stream_get_contents($body, self::ROBOTS_BYTES + 1);
            if (strlen($text) > self::ROBOTS_BYTES) {
                // Nor is a line the limit cuts through read: its address would be cut short.
                $text = substr($text, 0, max((int) strrpos($text, "\n"), (int) strrpos($text, "\r")));
            }
            foreach (Links::from_robots($text, $base) as $address) {
                $this->consider_sitemap($address);
            }
        }
        fclose($body);
        return true;
    }

    /** @param array<int, array{action: string, method: string, names: list<string>}> $forms */
    private function note_forms(array $forms, string $page): void
    {
        $here = [];
        foreach ($forms as ['action' => $action, 'method' => $method, 'names' => $names]) {
            if ($method === 'dialog' && $this->accepted_post !== '' && $action === $this->accepted_post) {
                continue;   // it works on the static site: its script sends what it holds
            }
            if ($this->search && $method === 'get' && $action === $this->public_origin . '/search/' && in_array('s', $names, true)) {
                // Export mode pointed it at the search page, which takes the words. What else it sends is lost.
                $extra = Search_Forms::extra_fields($names);
                if ($extra !== []) {
                    $this->search_extras[implode(', ', array_map(Search_Forms::show_name(...), $extra))] ??= $page;
                }
                continue;
            }
            $here["$method $action"] = $action;
        }
        foreach ($here as $form => $action) {
            $this->forms[$form] ??= [$action, $page, 0];
            $this->forms[$form][2]++;
        }
    }

    /** Queues a link the export may fetch, and notes a same-site one it may not. */
    private function consider(string $link, string $page): void
    {
        if (Rules::should_fetch($link, $this->public_origin)) {
            $key = self::key($link);
            $this->linked[$key] ??= [$page, 0];
            $this->linked[$key][1]++;
            $this->enqueue($link, $page);
        } else {
            $this->refuse($link, $page);
        }
    }

    /**
     * A sitemap robots.txt names, judged as a page's link is: queued if the export may fetch it, which is remembered
     * when this is what queued it (one WordPress gave, or a page linked to first, is theirs); else noted if it is on
     * this site. Not counted as a page's link: robots.txt is not a page.
     */
    private function consider_sitemap(string $address): void
    {
        if (!Rules::should_fetch($address, $this->public_origin)) {
            $this->refuse($address, self::ROBOTS);
        } elseif ($this->enqueue($address, self::ROBOTS)) {
            $this->robots[self::key($address)] = $address;
        }
    }

    /** Notes a same-site address the export may not fetch. Another site's is left to the visitor's browser. */
    private function refuse(string $link, string $page): void
    {
        if (strtolower((string) parse_url($link, PHP_URL_HOST)) === $this->public_host) {
            $this->refused[$link] ??= [$page, 0];
            $this->refused[$link][1]++;
        }
    }

    /** Whether it was queued now: false when it had been already. */
    private function enqueue(string $url, string $from): bool
    {
        $key = self::key($url);
        if (isset($this->seen[$key])) {
            return false;
        }
        $this->seen[$key] = true;
        // Stops a page with endless versions (many loops, each with many pages) from filling the crawl: past the
        // limit nothing more of that page's versions is queued, and the address has its outcome here, so the end of
        // the run doesn't also warn that a page links to something not exported.
        $versions = Query_Pages::from_path((string) parse_url($url, PHP_URL_PATH));
        if ($versions !== null) {
            $page = $versions['path'];
            $this->versions[$page] = ($this->versions[$page] ?? 0) + 1;
            if ($this->versions[$page] > self::MAX_PAGE_VERSIONS) {
                $this->too_many[$page] ??= $from;
                $this->accounted[$key] = true;
                return false;
            }
        }
        $this->queue->enqueue([$url, $from]);
        return true;
    }

    /** Queues where $url led ($target), which, if it queues it, stands for the sitemap robots.txt named as $url did. */
    private function enqueue_after(string $url, string $target, string $from): void
    {
        if ($this->enqueue($target, $from) && isset($this->robots[self::key($url)])) {
            $this->robots[self::key($target)] = $this->robots[self::key($url)];
        }
    }

    /** $url has an outcome, a failure: see report_failure(). */
    private function fail(string $url, string $what, string $why, string $from): void
    {
        $this->accounted[self::key($url)] = true;
        $this->report_failure($url, $what, $why, $from);
    }

    /**
     * "$what $why (linked from $from)." as an error; for a sitemap robots.txt named, kept for the end of run(), which
     * decides. $what is the address the report names: $url, or where its redirects led.
     */
    private function report_failure(string $url, string $what, string $why, string $from): void
    {
        $key = self::key($url);
        if (isset($this->robots[$key])) {
            $this->robots_failed[$key] = [$what, $why];
        } else {
            $this->report->error("$what $why (linked from $from).");
        }
    }

    /** Addresses with the same key are fetched once: the query string (?ver=) doesn't count. */
    private static function key(string $url): string
    {
        $p = parse_url($url);
        return strtolower($p['host'] ?? '') . rawurldecode($p['path'] ?? '/');
    }

    /** Whether two addresses are saved as the same file, as with and without a trailing slash. */
    private static function same_file(string $a, string $b): bool
    {
        try {
            return Paths::to_file((string) parse_url($a, PHP_URL_PATH), 'text/html')
                === Paths::to_file((string) parse_url($b, PHP_URL_PATH), 'text/html');
        } catch (InvalidArgumentException) {
            return false;
        }
    }
}
