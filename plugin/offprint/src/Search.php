<?php
declare(strict_types=1);

namespace Offprint;

// Loaded by WordPress, WP-CLI or PHPUnit; never requested on its own.
if (!defined('ABSPATH') && PHP_SAPI !== 'cli') {
    exit;
}

/**
 * Search on the static site, WordPress's side: the slug search kept free for the search page, and in export mode the
 * search page and its versions (Search_Text::page_for()), rendered by the theme as WordPress renders a search, for the
 * Mac to judge (wp offprint search-probe) and the export to save.
 *
 * Export mode does search's work only on a request with the export header (Export_Mode::is_active()) and only while
 * the option offprint_search_run exists (R4): the probe writes it before its requests and deletes it after, whatever
 * happens. It holds the run's stand-in words (token), numbers, table and thousands separator (as probe.json has them),
 * and the posts that stand in for results (results). A request without the header, or with it and no run, is left as
 * it was: WordPress answers /search/ and /search/shell/... as it always has.
 *
 * Needs WordPress, so it is covered by tests/e2e.sh; what needs none is in Search_Text (PHPUnit).
 */
final class Search
{
    /** The run (R4): never autoloaded, and there only while the pages it stands for are asked for. */
    public const OPTION = 'offprint_search_run';
    /** What the probe says, exiting with 3, when no post can stand in for a result (R19). */
    public const NO_POST = 'No published post to show as a search result.';
    /** The marks on a result: this, and this plus "-ID". lib/search.php reads them (OFFPRINT_SEARCH_MARK). */
    public const MARK = 'offprint-search-result';

    /** @var array{shell: string, s: string, found: int, results: bool} This request (Search_Text::page_for()). */
    private static array $page = ['shell' => '', 's' => '', 'found' => 0, 'results' => false];
    /** @var array<mixed> The run's posts for the results; once the main query asks, those shown (int[]). */
    private static array $results = [];
    /** Whether the main query's loop is running (between its loop_start and loop_end). */
    private static bool $in_loop = false;

    /**
     * Always, not only in export mode: the search page is at /search/, so no post may take the slug search at the top
     * of the site's addresses, as WordPress keeps feed and embed free. A page made "Search" becomes search-2. It is the
     * owner's own editing that must not make it, so this can't wait for an export. One made before Offprint (or written
     * into the database directly) is the export's to refuse (refuse_clash()).
     */
    public static function boot(): void
    {
        add_filter('wp_unique_post_slug_is_bad_flat_slug', array(self::class, 'bad_flat_slug'), 10, 2);
        add_filter('wp_unique_post_slug_is_bad_hierarchical_slug', array(self::class, 'bad_hierarchical_slug'), 10, 4);
        // An attachment's page is at the top of the addresses too when it is attached to nothing (search.png).
        add_filter('wp_unique_post_slug_is_bad_attachment_slug', array(self::class, 'bad_flat_slug'), 10, 2);
        // Not asked for a block theme's template or template part (wp_template, wp_template_part): WordPress's own rule
        // for them (pre_wp_unique_post_slug) answers first, so an edited search template keeps its slug search, which
        // is no address (tests/e2e.sh).
    }

    /** wp_unique_post_slug_is_bad_flat_slug, ..._attachment_slug: a post with no parent is at the top. */
    public static function bad_flat_slug($bad, $slug = ''): bool
    {
        return (bool) $bad || $slug === 'search';
    }

    /** wp_unique_post_slug_is_bad_hierarchical_slug: at the top only (a child page "search" is at /parent/search/). */
    public static function bad_hierarchical_slug($bad, $slug = '', $post_type = '', $post_parent = 0): bool
    {
        return (bool) $bad || ($slug === 'search' && (int) $post_parent === 0);
    }

    /**
     * Export mode, before WordPress parses the request (Export_Mode::boot(), as answer_version() for a loop's page):
     * one of search's fixed addresses, while a run exists, is answered as the search it stands for. WordPress is asked
     * for /?s=WORDS (or /?s= for the search page itself), so it renders its own search template with the theme's own
     * markup; the main query then shows the run's stand-in posts, or none, with the run's count and one page
     * (stand_in_posts()). Asked at the path, WordPress would read /search/shell/none.html by its own rule
     * search/(.+)/?$ as a search for "shell/none.html", and /search/ as a page named search.
     *
     * The words are the run's (24 hex characters, or none), and nothing of the request's own text reaches what
     * WordPress is asked: an address with a query string of its own is not one of search's.
     */
    public static function answer(): void
    {
        $uri = $_SERVER['REQUEST_URI'] ?? null;
        // The option is read only for an address under /search/.
        if (!is_string($uri) || !str_starts_with($uri, '/search/')) {
            return;
        }
        $run = get_option(self::OPTION);
        $page = Search_Text::page_for($uri, $run);
        if ($page === null) {
            return;
        }
        self::$page = $page;
        // Held as the run gives them, and checked when the main query asks (stand_in_posts()): post types exist then.
        $given = is_array($run['results'] ?? null) ? array_values($run['results']) : array();
        self::$results = $page['results'] ? $given : array();
        // All three, as for a version (answer_version()): WordPress reads the query from each.
        $_SERVER['REQUEST_URI'] = '/?s=' . $page['s'];
        $_SERVER['QUERY_STRING'] = 's=' . $page['s'];
        $_GET = array('s' => $page['s']);

        add_action('pre_get_posts', array(self::class, 'uncached'), PHP_INT_MAX);
        // Last, so a plugin that answers searches itself (posts_pre_query) is overruled on these addresses only.
        add_filter('posts_pre_query', array(self::class, 'stand_in_posts'), PHP_INT_MAX, 2);
        add_action('loop_start', array(self::class, 'loop_start'));
        add_action('loop_end', array(self::class, 'loop_end'));
        add_filter('post_class', array(self::class, 'mark'), PHP_INT_MAX, 3);
        // Printed alike on the search page and every version of it (R14), so it is never a difference between them.
        add_action('wp_footer', array(self::class, 'noscript'));
        if ($page['shell'] === '') {
            // After WordPress's own main query (so its rewrite rules are all in), before anything is printed.
            add_action('wp', array(self::class, 'refuse_clash'), PHP_INT_MIN);
        }
    }

    /**
     * pre_get_posts, the main query: its stand-in answer is never kept in the object cache, under a visitor's search;
     * and WordPress counts nothing. Where a plugin makes the main query ask for ids (or ids and parents), WordPress
     * counts the posts itself after posts_pre_query answers (set_found_posts(), FOUND_ROWS() of whatever ran last),
     * which would replace the count stand_in_posts() sets; with no_found_rows it returns at once.
     */
    public static function uncached($query): void
    {
        if ($query instanceof \WP_Query && $query->is_main_query()) {
            $query->set('cache_results', false);
            $query->set('no_found_rows', true);
        }
    }

    /**
     * posts_pre_query, the main query only: the run's stand-in posts (or none), the count the page stands for, and one
     * page (none when nothing is found), so the theme prints no pagination. WordPress sets neither count when this
     * filter answers and the query asks for whole posts, nor for ids when it asks for no count (uncached()), so they
     * are set here.
     */
    public static function stand_in_posts($posts, $query = null)
    {
        if (!$query instanceof \WP_Query || !$query->is_main_query()) {
            return $posts;
        }
        // Now that post types are registered: only those still a searchable post are shown, and marked.
        self::$results = self::$page['results'] ? self::searchable(self::$results) : array();
        $ids = self::$results;
        $query->found_posts = self::$page['found'];
        $query->max_num_pages = $ids === array() ? 0 : 1;
        return $query->get('fields') === 'ids' ? $ids : array_map('get_post', $ids);
    }

    /** loop_start / loop_end: whether the main query's loop runs, so only its results are marked. */
    public static function loop_start($query): void
    {
        if ($query instanceof \WP_Query && $query->is_main_query()) {
            self::$in_loop = true;
        }
    }

    public static function loop_end($query): void
    {
        if ($query instanceof \WP_Query && $query->is_main_query()) {
            self::$in_loop = false;
        }
    }

    /**
     * post_class: a result of the main query's loop, marked offprint-search-result and offprint-search-result-ID, so
     * the Mac and the script know where results go. Only the loop's own post (a query nested in it shows others), only
     * a stand-in, only while that loop runs: anything else the page shows with post_class is no result.
     */
    public static function mark($classes, $css_class = '', $post_id = 0)
    {
        global $wp_the_query;
        if (!is_array($classes) || !self::$in_loop) {
            return $classes;
        }
        $id = (int) $post_id;
        // The loop's own post: a whole post, or its id where the main query asks for ids.
        $main = $wp_the_query instanceof \WP_Query ? $wp_the_query->post : null;
        $current = $main instanceof \WP_Post ? (int) $main->ID : (is_numeric($main) ? (int) $main : 0);
        if ($id <= 0 || $id !== $current || !in_array($id, self::$results, true)) {
            return $classes;
        }
        $classes[] = self::MARK;
        $classes[] = self::MARK . '-' . $id;
        return $classes;
    }

    /** wp_footer: what a visitor whose browser runs no script sees, on the search page and each version alike. */
    public static function noscript(): void
    {
        echo '<noscript><p class="offprint-search-noscript">'
            . esc_html__('Search needs JavaScript, which is turned off in your browser.', 'offprint')
            . "</p></noscript>\n";
    }

    /**
     * wp, for /search/: when the address is also one of WordPress's own (a page slugged search made before the slug was
     * reserved, one written into the database, a route a plugin added), the export would save one in the other's place.
     * So WordPress is asked, its own way, as Export_Mode::refuse_clash() asks for a loop's page: a second request parse
     * of /search/, then the query it makes. If it finds anything, the answer is 409, which the exporter and the probe
     * report as this clash (Exporter::search_clash()), and the owner renames it. A route to WordPress's own search is
     * no clash: that is what the search page is. A plugin that routes requests itself instead of through WordPress's
     * rewrite rules is not seen, as for a loop's page.
     */
    public static function refuse_clash(): void
    {
        $saved = array($_SERVER['REQUEST_URI'] ?? null, $_SERVER['QUERY_STRING'] ?? null, $_GET);
        $_SERVER['REQUEST_URI'] = '/search/';
        $_SERVER['QUERY_STRING'] = '';
        $_GET = array();
        try {
            $wp = new \WP();
            $parsed = $wp->parse_request();
            $vars = $wp->query_vars;
        } finally {
            // Put back for the rest of the request: WordPress and the theme read these as the search's address.
            list($_SERVER['REQUEST_URI'], $_SERVER['QUERY_STRING'], $_GET) = $saved;
        }
        if ($parsed !== false) {
            if (isset($vars['error'])) {
                return;
            }
            $query = new \WP_Query($vars);
            if ($query->is_search() || ($query->post_count === 0 && $query->get_queried_object() === null)) {
                return;
            }
        }
        // Found something, or a plugin took over parsing the request (do_parse_request), so WordPress can't be asked:
        // refused rather than guessed.
        status_header(409);
        nocache_headers();
        header('Content-Type: text/plain; charset=UTF-8');
        echo "This address is both Offprint's search page and an address of WordPress's own.\n";
        exit;
    }

    /**
     * The post types WordPress's search covers for a visitor (WP_Query, post_type "any": every type not excluded from
     * search), less attachments (media is never a result, design decision 15).
     *
     * @return string[]
     */
    public static function searchable_types(): array
    {
        return array_values(array_diff(get_post_types(array('exclude_from_search' => false)), array('attachment')));
    }

    /**
     * Up to $count posts that can stand in for results, newest first: published, of a searchable type, with no password
     * (WordPress's search for a visitor adds post_password = '', R6). Any such post will do for the probe, which is
     * never published (R2).
     *
     * @return int[]
     */
    public static function stand_ins(int $count): array
    {
        $types = self::searchable_types();
        if ($types === array()) {
            return array();
        }
        $query = new \WP_Query(array(
            'post_type' => $types,
            'post_status' => 'publish',
            'has_password' => false,
            'orderby' => 'date',
            'order' => 'DESC',
            'posts_per_page' => $count,
            'fields' => 'ids',
            'no_found_rows' => true,
            'ignore_sticky_posts' => true,
            'suppress_filters' => true,
            'cache_results' => false,
        ));
        return array_map('intval', $query->posts);
    }

    /**
     * Of $ids, those that are still a searchable post (stand_ins()), in order. The run is an option, which anything in
     * WordPress can change: a draft or a private post must never be shown as a result.
     *
     * @return int[]
     */
    private static function searchable(array $ids): array
    {
        $types = self::searchable_types();
        $out = array();
        foreach ($ids as $id) {
            $post = is_int($id) && $id > 0 ? get_post($id) : null;
            if ($post instanceof \WP_Post && $post->post_status === 'publish' && $post->post_password === ''
                && in_array($post->post_type, $types, true) && !in_array($id, $out, true)) {
                $out[] = $id;
            }
        }
        return $out;
    }

    /** What the probe says, exiting with 3, when WordPress can't be asked for the site language's plural rule. */
    public const NO_RULE = "The site language's plural rule can't be read.";
    /** What the probe says, exiting with 3, when the rule has a form no stand-in count takes (Search_Text). */
    public const ODD_RULE = "The site language's plural rule has a form search can't show.";

    /**
     * The site language's plural rule: the form a count takes, as WordPress picks it for a translation of its own (its
     * default text domain), or null when WordPress can't be asked (R19 amended: never guessed). Only the objects
     * WordPress itself makes are asked, by their exact class (a plugin's own may pick its forms another way):
     * - NOOP_Translations (no translation loaded): its select_plural_form() is English's rule, as is its
     *   translate_plural().
     * - MO (before 6.5): its select_plural_form() reads the file's Plural-Forms header, English's rule without one, as
     *   its translate_plural() does.
     * - WP_Translations (from 6.5), which has no such method: WordPress picks a form by the Plural-Forms header of the
     *   file that holds the translation (WP_Translation_File::get_plural_form(), English's rule without one). The
     *   controller's header for the domain is given to WordPress's own Gettext reader (MO), which reads it the same
     *   way.
     * Anything else: null, and the probe says so and makes no search.
     *
     * @return null|callable(int): int
     */
    public static function plural_form_of(): ?callable
    {
        $translations = get_translations_for_domain('default');
        $class = is_object($translations) ? get_class($translations) : '';
        if ($class === 'WP_Translations') {
            // The headers are a magic property: read whole, never asked with isset (which it doesn't answer).
            $headers = $translations->headers;
            $rule = new \MO();
            $header = is_array($headers) ? ($headers['Plural-Forms'] ?? '') : '';
            if (is_string($header) && $header !== '') {
                $rule->set_header('Plural-Forms', $header);
            }
            return static fn (int $n): int => (int) $rule->select_plural_form($n);
        }
        if ($class === 'NOOP_Translations' || $class === 'MO') {
            return static fn (int $n): int => (int) $translations->select_plural_form($n);
        }
        return null;
    }

    /**
     * The thousands separator, as the character a page shows (R12 amended): number_format_i18n() writes WordPress's
     * own string, an entity (&nbsp;) where the language spaces thousands, which a browser shows as U+00A0.
     */
    public static function thousands(): string
    {
        global $wp_locale;
        $sep = $wp_locale instanceof \WP_Locale ? ($wp_locale->number_format['thousands_sep'] ?? ',') : ',';
        return Search_Text::separator(is_string($sep) ? $sep : ',');
    }
}
