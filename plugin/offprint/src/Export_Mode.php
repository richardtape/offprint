<?php
declare(strict_types=1);

namespace Offprint;

// Loaded by WordPress, WP-CLI or PHPUnit; never requested on its own.
if (!defined('ABSPATH') && PHP_SAPI !== 'cli') {
    exit;
}

/**
 * Changes how WordPress answers a request that carries the exporter's secret header:
 * every address in the response is the public one, nothing links to what the static site
 * won't have, and the request is never logged in. A request without the header is untouched.
 *
 * Needs WordPress, so unlike the other classes here it is covered by tests/e2e.sh, not PHPUnit.
 */
final class Export_Mode
{
    public const HEADER = 'X-Offprint-Export';
    private const OPTION = 'offprint_secret';

    /** @var bool|null Decided once per request, so the request is all in or all out. */
    private static ?bool $active = null;
    /** @var string The public origin, e.g. https://www.example.com */
    private static string $public = '';
    /** @var string[] The origins WordPress is really served from (home and siteurl). */
    private static array $local = array();
    /** @var string The address WordPress is asked for (a version's query address), which links are read against. */
    private static string $page_uri = '/';
    /** @var string The plain path a version was asked for at, or '' (answer_version()). */
    private static string $version_path = '';
    /** @var bool|null Whether search's run exists (R4): then export mode points search forms at /search/ and forwards. */
    private static ?bool $search = null;

    /** The shared secret. Made on first call and kept out of the autoloaded options. */
    public static function secret(): string
    {
        $secret = get_option(self::OPTION);
        if (is_string($secret) && strlen($secret) >= 40) {
            return $secret;
        }
        $secret = bin2hex(random_bytes(20));
        update_option(self::OPTION, $secret, false);
        return $secret;
    }

    public static function is_active(): bool
    {
        if (self::$active === null) {
            $sent = $_SERVER['HTTP_X_OFFPRINT_EXPORT'] ?? '';
            // The header first: an ordinary request (no header) never reads the option. Without a
            // public origin there is nothing to export to, so stay off. A missing secret also means
            // off: only secret() makes one, never a request carrying the header.
            if (!defined('OFFPRINT_PUBLIC_ORIGIN') || !is_string($sent) || $sent === '') {
                self::$active = false;
            } else {
                $secret = get_option(self::OPTION);
                self::$active = is_string($secret) && strlen($secret) >= 40 && hash_equals($secret, $sent);
            }
        }
        return self::$active;
    }

    /** The public origin (no slash at the end) once export mode is on; '' before. */
    public static function public_origin(): string
    {
        return self::$public;
    }

    /**
     * Whether this export has search on (R4): the run option exists. Read once per request, and only here in export mode
     * (an ordinary request never gets this far), so with `--search=off` or no run nothing of search's is done.
     */
    private static function search_on(): bool
    {
        return self::$search ??= self::is_active() && get_option(Search::OPTION) !== false;
    }

    public static function boot(): void
    {
        if (!self::is_active()) {
            return;
        }
        self::$public = rtrim((string) OFFPRINT_PUBLIC_ORIGIN, '/');
        self::answer_version();
        // The search page and its versions (Search.php), likewise before WordPress parses the request.
        Search::answer();
        // Kept now, as WordPress is asked for it: a plugin that changes REQUEST_URI later changes nothing here.
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        self::$page_uri = is_string($uri) ? $uri : '/';
        // Read before the filters below exist, so these are the real addresses.
        foreach (array('home', 'siteurl') as $name) {
            $origin = self::origin_of((string) get_option($name));
            if ($origin !== '' && $origin !== self::$public && !in_array($origin, self::$local, true)) {
                self::$local[] = $origin;
            }
        }

        add_filter('option_home', array(self::class, 'public_origin_of_url'));
        add_filter('option_siteurl', array(self::class, 'public_origin_of_url'));
        add_filter('determine_current_user', '__return_zero', PHP_INT_MAX);
        add_filter('redirect_canonical', array(self::class, 'keep_redirect_local'), 10, 2);
        add_filter('wp_redirect', array(self::class, 'rewrite_location'));
        add_filter('wp_headers', array(self::class, 'drop_pingback_header'));
        add_filter('robots_txt', array(self::class, 'robots'));
        add_filter('the_generator', '__return_empty_string');
        add_filter('wp_speculation_rules_configuration', '__return_null');
        add_filter('pre_http_request', array(self::class, 'refuse_public_host'), 10, 3);
        add_filter('emoji_svg_url', '__return_false');
        // A static page cannot take a comment, so show no form and no comments feed link. But for a site with a
        // pigeonhole (Pigeonhole.php): there each post's own setting decides, and its form posts to the pigeonhole.
        $comments = Pigeonhole::takes_comments();
        if ($comments) {
            Pigeonhole::boot_export();
        } else {
            add_filter('comments_open', '__return_false', PHP_INT_MAX);
        }
        // A site with a pigeonhole can show a forms plugin's form too, through the hooks Forms.php answers (whether or
        // not it takes comments). A page with either carries the pigeonhole's block and the loader, once.
        if (Pigeonhole::settings() !== null) {
            Forms::boot_export();
            add_action('wp_footer', array(Pigeonhole::class, 'print_block'), PHP_INT_MAX);
        }
        add_filter('pings_open', '__return_false', PHP_INT_MAX);
        // WordPress makes a link of each bare address in a comment's words as it shows them (make_clickable, one of
        // its own filters on comment_text). For a comment that came through the pigeonhole that is a link nothing
        // has looked at: see link_addresses().
        if (remove_filter('comment_text', 'make_clickable', 9)) {
            add_filter('comment_text', array(self::class, 'link_addresses'), 9, 2);
        }
        add_filter('feed_links_show_comments_feed', '__return_false');
        add_filter('bloginfo_rss', array(self::class, 'feed_home_slash'), 10, 2);

        // Late, so these also catch what themes and blocks add. (Kept where comments are taken: WordPress's
        // comment-reply script is what moves the form under the comment a visitor replies to.)
        if (!$comments) {
            add_action('wp_enqueue_scripts', array(self::class, 'drop_comment_reply'), PHP_INT_MAX);
            add_action('wp_print_scripts', array(self::class, 'drop_comment_reply'), 0);
            add_action('wp_print_footer_scripts', array(self::class, 'drop_comment_reply'), 0);
        }
        add_action('init', array(self::class, 'remove_head_links'), PHP_INT_MAX);
        add_action('wp_head', array(self::class, 'print_forwarder'));

        // The local WordPress must not call the live site, or hold the cron lock the owner shares.
        if (!defined('DISABLE_WP_CRON')) {
            define('DISABLE_WP_CRON', true);
        }
        remove_action('init', 'wp_cron');

        ob_start(array(self::class, 'rewrite_output'));
    }

    /** option_home / option_siteurl: the same URL on the public origin. */
    public static function public_origin_of_url($value)
    {
        if (!is_string($value)) {
            return $value;
        }
        $path = (string) parse_url($value, PHP_URL_PATH);
        return self::$public . rtrim($path, '/');
    }

    /**
     * comment_text, in place of WordPress's make_clickable: a comment the import made (a stranger's words) is shown
     * with the links the import passed and no others. The import has already made a link of each bare address that
     * may be one (Import::whole_links_only()); what WordPress would link here besides is what the import refused, or
     * never saw: this site's own host written with a letter encoded, as a link to a page that is not there (the
     * exporter follows it, and the publish fails) or to wp-admin (the checks refuse it). One approved comment would
     * stop every publish. Any other comment (the owner's own, one that came with a database) is linked as WordPress
     * always has; and words that come with no comment to ask about are linked nowhere.
     */
    public static function link_addresses($text, $comment = null)
    {
        if (!is_string($text) || !is_object($comment) || Import::made($comment)) {
            return $text;
        }
        return make_clickable($text);
    }

    public static function remove_head_links(): void
    {
        remove_action('wp_head', 'rest_output_link_wp_head');
        remove_action('template_redirect', 'rest_output_link_header', 11);
        remove_action('wp_head', 'wp_oembed_add_discovery_links');
        remove_action('wp_head', 'rsd_link');
        remove_action('wp_head', 'wlwmanifest_link');
        remove_action('wp_head', 'wp_shortlink_wp_head', 10);
        remove_action('template_redirect', 'wp_shortlink_header', 11);
        remove_action('wp_head', 'print_emoji_detection_script', 7);
        remove_action('wp_head', 'print_emoji_styles');
        remove_action('wp_print_styles', 'print_emoji_styles');
        remove_action('wp_head', 'wp_generator');
        // Keeps the main feed link (feed_links), drops the comment and archive feeds.
        remove_action('wp_head', 'feed_links_extra', 3);
    }

    /**
     * wp_head, on the home page alone and with search on: the script that sends an old /?s=words address to
     * /search/?s=words (search/forward.js). The static site has no search at /?s=, and a link or a bookmark to one
     * would show the home page. The home page is the address as it was asked for, before any search address was
     * answered as /?s= (Search::answer() sets it down first), so no search page or version carries it.
     */
    public static function print_forwarder(): void
    {
        if (self::$page_uri !== '/' || !self::search_on()) {
            return;
        }
        echo '<script type="module" src="' . esc_url(WPMU_PLUGIN_URL . '/offprint/search/forward.js') . '"></script>', "\n";
    }

    public static function drop_comment_reply(): void
    {
        wp_dequeue_script('comment-reply');
        wp_deregister_script('comment-reply');
    }

    /** pre_http_request: no outbound request from export mode may go to the public host. */
    public static function refuse_public_host($pre, $args = array(), $url = '')
    {
        $host = parse_url((string) $url, PHP_URL_HOST);
        if (is_string($host) && strcasecmp($host, (string) parse_url(self::$public, PHP_URL_HOST)) === 0) {
            return new \WP_Error('offprint_blocked', 'Export mode does not call the public site.');
        }
        return $pre;
    }

    public static function drop_pingback_header($headers)
    {
        if (is_array($headers)) {
            unset($headers['X-Pingback']);
        }
        return $headers;
    }

    /** The feed's channel link is the home page: give it the slash the static site's page has. */
    public static function feed_home_slash($value, $show = '')
    {
        return ($show === 'url' && is_string($value)) ? trailingslashit($value) : $value;
    }

    public static function robots(): string
    {
        return "User-agent: *\nAllow: /\n\nSitemap: " . self::$public . "/wp-sitemap.xml\n";
    }

    /**
     * WordPress's canonical redirect would send every request to the public origin, because
     * the request arrives at the local host. Treat the public origin as the local one when comparing;
     * a real redirect (a missing trailing slash, say) is kept and rewritten on the way out.
     */
    public static function keep_redirect_local($redirect, $requested)
    {
        if (!is_string($redirect) || !is_string($requested)) {
            return $redirect;
        }
        $same = self::to_public($redirect) === self::to_public($requested);
        return $same ? false : $redirect;
    }

    public static function rewrite_location($location)
    {
        return is_string($location) ? self::to_public($location) : $location;
    }

    /**
     * The output buffer callback: every response type, including empty ones and redirects.
     *
     * @param int $phase PHP_OUTPUT_HANDLER_* flags. Without FINAL, something is flushing early.
     */
    public static function rewrite_output(string $body, int $phase = PHP_OUTPUT_HANDLER_FINAL): string
    {
        foreach (headers_list() as $line) {
            if (stripos($line, 'Content-Encoding:') === 0) {
                return $body; // Already compressed: the bytes are not ours to read.
            }
        }
        // If something flushed early the headers have gone, but the rest of the body is still ours.
        $headers_open = !headers_sent();
        if ($headers_open) {
            self::rewrite_headers(array('Location', 'Link'));
        }
        $fixed = self::to_public($body);
        // After the origins are public, so a link to a loop's page reads as this site's. HTML only: a feed or a
        // script is never read as markup. On an early flush this is one chunk of the page, which the tag processor
        // reads from its start with no context (a chunk that begins inside a tag or a script reads wrongly); a link
        // it misses there keeps its ?query- address, and the exporter warns of it as of any link not exported.
        if (self::is_html()) {
            $fixed = self::version_links($fixed);
            if (self::search_on()) {
                $fixed = self::point_search_forms($fixed);
            }
        }
        // A length set earlier (a file served through PHP) is stale once the body changed. On an
        // early flush the headers go now, before the rest of the body is seen, so drop it anyway.
        $early = ($phase & PHP_OUTPUT_HANDLER_FINAL) === 0;
        if ($headers_open && ($fixed !== $body || $early)) {
            header_remove('Content-Length');
        }
        return $fixed;
    }

    /**
     * A page of a paginated Query Loop, asked for at its plain path (/loops/query-1-page/2/, Query_Pages), is answered
     * as the query address it stands for (/loops/?query-1-page=2), so the exporter can save it as a file a static host
     * serves. Called from boot(), before WordPress parses the request. Only the canonical path form is a version: any
     * other spelling (a padded number, pairs out of order, a percent-encoded segment) is left alone, and WordPress
     * answers it 404, as it does for any broken link. So is a path form with a query string of its own: a version's
     * address is the path alone, and nothing from the request's query reaches the one WordPress is asked for.
     */
    private static function answer_version(): void
    {
        $uri = $_SERVER['REQUEST_URI'] ?? null;
        if (!is_string($uri) || str_contains($uri, '?')) {
            return;
        }
        $version = Query_Pages::from_path($uri);
        if ($version === null) {
            return;
        }
        // All three, as WordPress would have them for the query address. Core's next and previous links are built
        // from REQUEST_URI (add_query_arg with no address), and its page numbers carry the other loops' pages
        // through get_pagenum_link(), which reads it too; the blocks read each loop's page from $_GET. With $_GET
        // alone the next link would be /loops/query-1-page/2/?query-1-page=3, and the other loops' pages lost. Each
        // holds only core's keys and the page numbers Query_Pages parsed, never the request's own text.
        $query = Query_Pages::to_query($version['pages']);
        $_SERVER['REQUEST_URI'] = $version['path'] . '?' . $query;
        $_SERVER['QUERY_STRING'] = $query;
        // Replaced, not added to: the request had no query string of its own, so $_GET should be empty already, but
        // this way it holds core's keys and the page numbers and nothing else by construction, whatever ran first.
        $_GET = array();
        foreach ($version['pages'] as $key => $n) {
            $_GET[$key] = (string) $n;
        }
        self::$version_path = $uri;
        // After WordPress's own main query (so its rewrite rules are all in), before anything is printed.
        add_action('wp', array(self::class, 'refuse_clash'), PHP_INT_MIN);
    }

    /**
     * wp, for a version: when the plain path is also an address of WordPress's own (a nested category whose slug is a
     * number, a route a plugin added), the exporter would queue the one address once and save the loop page there,
     * silently in place of the object. So WordPress is asked, its own way, whether the path as it stands resolves to
     * anything: a second request parse, then the query it makes. If it does, the answer is 409, which the exporter
     * reports as this clash, naming the address, and the owner renames one.
     *
     * The second parse is WordPress's own, so it runs the parse_request and request hooks a second time, as any parse
     * does. What it can't catch is a plugin that routes requests itself instead of through WordPress's rewrite rules,
     * if it has a route at a path form's address. One that reads the address on init or later sees the query address
     * (answer_version() rewrote it as this plugin loaded), so its route doesn't match and the loop page is saved in
     * its place. One that reads it before this plugin loads (another must-use plugin, say) sees the path form, so its
     * page is saved in the loop page's place. Either way nothing says so. Both need a route ending query-N-page/M/.
     */
    public static function refuse_clash(): void
    {
        $saved = array($_SERVER['REQUEST_URI'] ?? null, $_SERVER['QUERY_STRING'] ?? null, $_GET);
        $_SERVER['REQUEST_URI'] = self::$version_path;
        $_SERVER['QUERY_STRING'] = '';
        $_GET = array();
        try {
            $wp = new \WP();
            $parsed = $wp->parse_request();
            $vars = $wp->query_vars;
        } finally {
            // Put back for the rest of the request: the blocks and links read these as the query address.
            list($_SERVER['REQUEST_URI'], $_SERVER['QUERY_STRING'], $_GET) = $saved;
        }
        if ($parsed !== false) {
            // No rule matched: WordPress answers the path 404 itself, so it is no address of its own.
            if (isset($vars['error'])) {
                return;
            }
            $query = new \WP_Query($vars);
            if ($query->post_count === 0 && $query->get_queried_object() === null) {
                return;
            }
        }
        // Found something, or a plugin took over parsing the request (do_parse_request), so WordPress can't be asked:
        // refused rather than guessed.
        status_header(409);
        nocache_headers();
        header('Content-Type: text/plain; charset=UTF-8');
        echo "This address is both a page of a paginated Query Loop and an address of WordPress's own.\n";
        exit;
    }

    /**
     * Each link to a page of a paginated Query Loop on this page, as its plain path on the public origin
     * (Query_Pages::rewrite_href), so the exporter finds an ordinary link and the static site a file. A link is read
     * against the page's real address, with the query (a version's query address, never its path form): core's
     * relative ?query-1-page=3, printed on /loops/query-1-page/2/, is /loops/query-1-page/3/, never
     * /loops/query-1-page/2/?query-1-page=3. Read with WordPress's own HTML tag processor, not by hand, and only the
     * href of an a element changes. Without the processor (WordPress before 6.2) the page is left as printed, and the
     * exporter warns of each query link, as it does of any link it can't export.
     */
    private static function version_links(string $html): string
    {
        if (!class_exists('WP_HTML_Tag_Processor')) {
            return $html;
        }
        $page_url = self::$public . self::$page_uri;
        $tags = new \WP_HTML_Tag_Processor($html);
        while ($tags->next_tag(array('tag_name' => 'a'))) {
            $href = $tags->get_attribute('href');
            if (!is_string($href)) {
                continue;
            }
            $path = Query_Pages::rewrite_href($href, $page_url, self::$public);
            if ($path !== null) {
                $tags->set_attribute('href', $path);
            }
        }
        return $tags->get_updated_html();
    }

    /**
     * Each search form on the page (Search_Forms::is_search_form(): GET to the home page, with a control named s) is
     * sent to /search/, where the static site's search is; only the action changes. Read with WordPress's own HTML tag
     * processor, never by hand: a form is read from its tag to its end tag, its controls are those inside it (a control
     * outside a form, or one that names another form, is no form's), and a form opened inside another, or never closed,
     * is left as printed (and then refused by the checks: its action is not /search/). Run after the origins are made
     * public, so an action is read as the visitor's browser reads it. Without the processor the page is left as printed.
     */
    private static function point_search_forms(string $html): string
    {
        if (!class_exists('WP_HTML_Tag_Processor')) {
            return $html;
        }
        $page_url = self::$public . self::$page_uri;
        $forms = array();   // each form, in the order its tag is met: the decision, once its end is met
        $stack = array();   // the forms open now (indexes into $forms)
        $tags = new \WP_HTML_Tag_Processor($html);
        while ($tags->next_tag(array('tag_closers' => 'visit'))) {
            $name = strtolower((string) $tags->get_tag());
            if ($name === 'form') {
                if ($tags->is_tag_closer()) {
                    array_pop($stack);
                    continue;
                }
                $forms[] = array('method' => (string) $tags->get_attribute('method'), 'action' => (string) $tags->get_attribute('action'),
                    'names' => array(), 'ok' => true);
                foreach ($stack as $open) {
                    $forms[$open]['ok'] = false;
                }
                if ($stack !== array()) {
                    $forms[count($forms) - 1]['ok'] = false;
                }
                $stack[] = count($forms) - 1;
            } elseif ($stack !== array() && !$tags->is_tag_closer() && in_array($name, array('input', 'select', 'textarea', 'button'), true)) {
                $control = $tags->get_attribute('name');
                if (is_string($control) && $control !== '' && $tags->get_attribute('form') === null) {
                    $forms[end($stack)]['names'][] = $control;
                }
            }
        }
        foreach ($stack as $open) {
            $forms[$open]['ok'] = false; // never closed
        }
        if ($tags->paused_at_incomplete_token()) {
            return $html;
        }
        $point = array();
        foreach ($forms as $i => $form) {
            $point[$i] = $form['ok'] && Search_Forms::is_search_form($form['method'], $form['action'], $page_url, self::$public, $form['names']);
        }
        if (!in_array(true, $point, true)) {
            return $html;
        }
        $tags = new \WP_HTML_Tag_Processor($html);
        $i = -1;
        while ($tags->next_tag(array('tag_name' => 'form'))) {
            if ($point[++$i] ?? false) {
                $tags->set_attribute('action', Search_Forms::ACTION);
            }
        }
        return $tags->get_updated_html();
    }

    /** Whether the response is HTML, by the Content-Type WordPress set (the last one, as PHP sends it). */
    private static function is_html(): bool
    {
        $type = '';
        foreach (headers_list() as $line) {
            if (stripos($line, 'Content-Type:') === 0) {
                $type = trim(substr($line, strlen('Content-Type:')));
            }
        }
        return preg_match('#^text/html\s*(;|$)#i', $type) === 1;
    }

    /** Rewrites the named response headers, keeping repeated ones (Link often is). */
    private static function rewrite_headers(array $names): void
    {
        foreach ($names as $name) {
            $values = array();
            foreach (headers_list() as $line) {
                if (stripos($line, $name . ':') === 0) {
                    $values[] = $line;
                }
            }
            $fixed = array_map(array(self::class, 'to_public'), $values);
            if ($fixed === $values) {
                continue;
            }
            header_remove($name);
            foreach ($fixed as $line) {
                header($line, false);
            }
        }
    }

    private static function to_public(string $text): string
    {
        foreach (self::$local as $origin) {
            $text = Origin::rewrite($text, $origin, self::$public);
        }
        return $text;
    }

    private static function origin_of(string $url): string
    {
        $p = parse_url($url);
        if (!is_array($p) || !isset($p['scheme'], $p['host'])) {
            return '';
        }
        return $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
    }
}
