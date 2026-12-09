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
 * the option offprint_search_run exists: the probe writes it before its requests and deletes it after, whatever
 * happens, and so does an export with search on (wp offprint export --search=on), for its whole crawl. It holds the
 * run's stand-in words (token), numbers, table and thousands separator (as probe.json has them), and the posts that
 * stand in for results (results); an export's, once its crawl is done, the posts it exported while their texts are
 * asked for (candidates: search/texts/K.json, asked for twenty posts at a time), then the posts that can be shown, newest first (ids), their pages'
 * addresses (urls) and the index's content (index), for the batches (search/batch/N.html) and the index
 * (search/index.json). While a run exists, an address under /search/ that is none of these is a 404. A
 * request without the header, or with it and no run, is left as it was: WordPress answers /search/ and /search/shell/...
 * as it always has.
 *
 * Needs WordPress, so it is covered by tests/e2e.sh; what needs none is in Search_Text (PHPUnit).
 */
final class Search
{
    /** The run: never autoloaded, and there only while the pages it stands for are asked for. */
    public const OPTION = 'offprint_search_run';
    /** What the probe says, exiting with 3, when no post can stand in for a result. */
    public const NO_POST = 'No published post to show as a search result.';
    /** What the probe says, exiting with 3, when there are published posts but no one's search result can be shown. */
    public const NO_SHOWN = 'No published post can be shown as a search result: each holds what search can\'t show.';
    /** The marks on a result: this, and this plus "-ID". lib/search.php reads them (OFFPRINT_SEARCH_MARK). */
    public const MARK = 'offprint-search-result';

    /**
     * @var array{kind: string, shell: string, s: string, found: int, results: list<int>} This request
     *      (Search_Text::page_for()); kind '' for any request that is none of search's.
     */
    private static array $page = ['kind' => '', 'shell' => '', 's' => '', 'found' => 0, 'results' => []];
    /** @var array<mixed> The run, as this request read it (the index needs its posts). */
    private static array $run = [];
    /** @var array<mixed> The posts this page shows as results; once the main query asks, those shown (int[]). */
    private static array $results = [];
    /** Whether the main query's loop is running (between its loop_start and loop_end). */
    private static bool $in_loop = false;
    /** Whether a post's search result is being made to be checked (result_problem()): drop_refused() acts then too. */
    private static bool $checking = false;
    /** The globals WordPress's post data lives in (setup_postdata(), generate_postdata()), kept and put back. */
    private const POSTDATA = array('post', 'id', 'authordata', 'currentday', 'currentmonth', 'page', 'pages', 'multipage', 'more', 'numpages');
    /** The label refused() gives what it can't read. */
    private const UNREADABLE = 'markup that can\'t be read';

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
     * for /?s=WORDS (or /?s= for the search page itself and the batches), so it renders its own search template with
     * the theme's own markup; the main query then shows the posts the page stands for (a shell's stand-ins, a batch's
     * twenty), or none, with the page's count and one page (stand_in_posts()). Asked at the path, WordPress would read
     * /search/shell/none.html by its own rule search/(.+)/?$ as a search for "shell/none.html", and /search/ as a page
     * named search. The index and the button are answered by export mode itself (print_index(), print_more()), once
     * WordPress has set up the request as for /search/.
     *
     * The words are the run's (24 hex characters, or none), and nothing of the request's own text reaches what
     * WordPress is asked: an address with a query string of its own is not one of search's.
     *
     * No form of a forms plugin is printed on any of these (Forms::print_none(), as in a feed): a batch's results and a
     * shell's region are what search's script inserts into /search/ as a visitor searches, past every check a page's
     * own forms get, and the search page and its versions must differ only where the results are.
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
            if ($run !== false) {
                // while a run exists, an address under /search/ is search's or nothing: never WordPress's own search
                // for words read from the address (search/(.+)/?$), which a page linking there would have the export save
                // where a file of search's goes.
                self::not_found();
            }
            return;
        }
        self::$page = $page;
        self::$run = $run;
        // Held as the run gives them, and checked when the main query asks (stand_in_posts()): post types exist then.
        // (The texts' posts are rendered one by one, never as the main query's results.)
        self::$results = $page['kind'] === 'texts' ? array() : $page['results'];
        Forms::print_none();
        // All three, as for a version (answer_version()): WordPress reads the query from each.
        $_SERVER['REQUEST_URI'] = '/?s=' . $page['s'];
        $_SERVER['QUERY_STRING'] = 's=' . $page['s'];
        $_GET = array('s' => $page['s']);

        add_action('pre_get_posts', array(self::class, 'uncached'), PHP_INT_MAX);
        // Last, so a plugin that answers searches itself (posts_pre_query) is overruled on these addresses only.
        add_filter('posts_pre_query', array(self::class, 'stand_in_posts'), PHP_INT_MAX, 2);
        $print = array('index' => 'print_index', 'more' => 'print_more', 'texts' => 'print_texts');
        if (isset($print[$page['kind']])) {
            // Last, as WordPress would go on to its template: whatever else a search does first has been done.
            add_action('template_redirect', array(self::class, $print[$page['kind']]), PHP_INT_MAX);
            return;
        }
        // what search's script would insert (a result) holds nothing the Mac's check refuses: in the main loop the
        // smallest block that holds such a thing renders nothing, and no address is embedded (no_embed()).
        // Alike on the search page and every version of it.
        self::embeds_as_addresses(true);
        add_filter('render_block', array(self::class, 'drop_refused'), PHP_INT_MAX, 2);
        add_action('loop_start', array(self::class, 'loop_start'));
        add_action('loop_end', array(self::class, 'loop_end'));
        add_filter('post_class', array(self::class, 'mark'), PHP_INT_MAX, 3);
        // Printed alike on the search page and every version of it, the batches too, so they are never a
        // difference between them: the line for a browser that runs no script, and the script (which acts only at
        // /search/).
        add_action('wp_footer', array(self::class, 'noscript'));
        add_action('wp_footer', array(self::class, 'print_script'));
        if ($page['kind'] === 'page') {
            // After WordPress's own main query (so its rewrite rules are all in), before anything is printed.
            add_action('wp', array(self::class, 'refuse_clash'), PHP_INT_MIN);
        }
    }

    /** the answer for an address under /search/ that is none of search's while a run exists. */
    private static function not_found(): void
    {
        status_header(404);
        nocache_headers();
        header('Content-Type: text/plain; charset=UTF-8');
        echo "This address is under Offprint's search page, and is none of its files.\n";
        exit;
    }

    /**
     * template_redirect, for /search/index.json: the index (Search_Text::index_json()) of the run's posts, with the texts
     * the export asked for and kept in the run (print_texts(), Command::export()); the page size is the Reading
     * setting's, the stopwords WordPress's own for a search (stopwords()). Then the request ends: nothing of the theme
     * is printed.
     */
    public static function print_index(): void
    {
        $json = Search_Text::index_json(self::$run, max(1, (int) get_option('posts_per_page')), self::stopwords(), self::$run['index']);
        status_header(200);
        header('Content-Type: application/json; charset=UTF-8');
        echo $json;
        exit;
    }

    /**
     * template_redirect, for /search/texts/K.json: for each of the twenty posts this answer is for that is still a
     * searchable post, in order, its date, its texts as its own page shows them (texts()), and what its search result
     * would hold that search's script may not insert ('' for nothing: result_problem()). Asked by the export itself,
     * never saved: twenty posts a request, so no request renders the whole site. Then the request ends.
     */
    public static function print_texts(): void
    {
        $posts = array();
        foreach (self::searchable(self::$page['results']) as $id) {
            $post = get_post($id);
            $posts[] = array('id' => $id, 'date' => (string) $post->post_date) + self::texts($post)
                + array('refused' => self::result_problem($post));
        }
        status_header(200);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(array('posts' => $posts), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), "\n";
        exit;
    }

    /**
     * The title, the excerpt and the content of $post as its own page shows them, each reduced to its words
     * (Search_Text::from_html()): rendered through WordPress's own filters (the_title, get_the_excerpt and the_excerpt,
     * the_content), with the post set up as on its own page (a query for it as the main one, its loop begun, as the
     * template's loop begins it), in export mode and logged out, as the export renders that page. Never the stored
     * fields as they are: what a shortcode, a block or a filter shows is what is searched, and what the page doesn't
     * show (a comment in the markup, a hidden block) is not. Every page of a post split into pages (<!--nextpage-->),
     * all of which WordPress's search covers. The excerpt only of a post that has one: WordPress's search matches the
     * stored excerpt, and the one WordPress makes from the content's start is the content's words already. Whatever the
     * rendering prints is dropped, and the request's own query and post data are put back.
     *
     * A post whose own page is something else (the posts page, when the front page is a static page: its address is the
     * list of the newest posts) is found by its title only: its page shows none of its own words but that.
     *
     * @return array{title: string, excerpt: string, content: string}
     */
    private static function texts(\WP_Post $post): array
    {
        global $wp_query, $wp_the_query;
        $saved = array($wp_query, $wp_the_query);
        $data = self::postdata();
        $vars = $post->post_type === 'page'
            ? array('page_id' => $post->ID)
            : array('p' => $post->ID, 'post_type' => $post->post_type);
        // Made before it is the main query, so stand_in_posts() leaves it to WordPress.
        $query = new \WP_Query($vars + array('ignore_sticky_posts' => true));
        $texts = array('title' => '', 'excerpt' => '', 'content' => '');
        ob_start();
        try {
            $wp_query = $wp_the_query = $query;
            if ($query->have_posts()) {
                $query->the_post();
            }
            if ((int) get_the_ID() !== $post->ID) {
                $texts['title'] = Search_Text::from_html(get_the_title($post));
                return $texts;
            }
            $texts['title'] = Search_Text::from_html(get_the_title());
            if ($post->post_excerpt !== '') {
                $texts['excerpt'] = Search_Text::from_html((string) apply_filters('the_excerpt', get_the_excerpt()));
            }
            $parts = array();
            $pages = max(1, (int) ($GLOBALS['numpages'] ?? 1));
            for ($n = 1; $n <= $pages; $n++) {
                $query->set('page', $n);
                setup_postdata($GLOBALS['post']);
                // As the_content() prints it.
                $parts[] = str_replace(']]>', ']]&gt;', (string) apply_filters('the_content', get_the_content()));
            }
            $texts['content'] = Search_Text::from_html(implode("\n", $parts));
            return $texts;
        } finally {
            ob_end_clean();
            list($wp_query, $wp_the_query) = $saved;
            self::restore_postdata($data);
        }
    }

    /**
     * What $post's search result would hold that search's script may not insert ('' for nothing, else refused()'s
     * words): its title, its excerpt (as WordPress makes one, of its content when it has none) and its content (as a
     * search's loop shows it: up to a more tag), rendered as a search page's loop renders them (a result never carries what the checks refuse: a block that holds
     * such a thing renders nothing, and an address WordPress would embed stays the address: no_embed()). What is left (a script, a frame or a form written
     * into a classic post's content, outside any block) keeps the post out of the search (Command::export()).
     */
    private static function result_problem(\WP_Post $post): string
    {
        $data = self::postdata();
        $filter = !has_filter('render_block', array(self::class, 'drop_refused'));
        if ($filter) {
            add_filter('render_block', array(self::class, 'drop_refused'), PHP_INT_MAX, 2);
            self::embeds_as_addresses(true);
        }
        self::$checking = true;
        ob_start();
        try {
            $GLOBALS['post'] = $post;
            setup_postdata($post);
            $html = get_the_title($post) . "\n" . (string) apply_filters('the_excerpt', get_the_excerpt($post)) . "\n"
                . str_replace(']]>', ']]&gt;', (string) apply_filters('the_content', get_the_content(null, false, $post)));
            return self::refused($html);
        } finally {
            ob_end_clean();
            self::$checking = false;
            if ($filter) {
                remove_filter('render_block', array(self::class, 'drop_refused'), PHP_INT_MAX);
                self::embeds_as_addresses(false);
            }
            self::restore_postdata($data);
        }
    }

    /** The post data globals as they are now (POSTDATA), for restore_postdata(). */
    private static function postdata(): array
    {
        $out = array();
        foreach (self::POSTDATA as $name) {
            $out[$name] = array_key_exists($name, $GLOBALS) ? array($GLOBALS[$name]) : null;
        }
        return $out;
    }

    private static function restore_postdata(array $data): void
    {
        foreach ($data as $name => $value) {
            if ($value === null) {
                unset($GLOBALS[$name]);
            } else {
                $GLOBALS[$name] = $value[0];
            }
        }
    }

    /**
     * embed_oembed_html and embed_handler_html, on search's pages and while a result is checked: an address
     * WordPress would embed (a bare address on its own line or in its own paragraph, an embed block's, an [embed]
     * shortcode's) stays the address, as WordPress prints it when it embeds nothing, never the provider's markup (an
     * iframe or a script, as a rule). Here, not by taking WP_Embed off the_content: a block theme's template is
     * embedded again as a whole (_wp_apply_block_content_filters() calls WP_Embed::autoembed() itself), and both ways
     * end in these filters.
     */
    public static function no_embed($html, $url = '')
    {
        return is_string($url) ? esc_html($url) : '';
    }

    /** The filters of no_embed(), on (true) or off. */
    private static function embeds_as_addresses(bool $on): void
    {
        foreach (array('embed_oembed_html', 'embed_handler_html') as $hook) {
            if ($on) {
                add_filter($hook, array(self::class, 'no_embed'), PHP_INT_MAX, 2);
            } else {
                remove_filter($hook, array(self::class, 'no_embed'), PHP_INT_MAX);
            }
        }
    }

    /**
     * render_block, in a search page's main loop (and while a result is checked): a block whose rendered output holds
     * something search's script may not insert (refused()) renders nothing. Blocks inside it were asked first, so
     * only the smallest block that holds it goes; the theme's blocks around the loop are never asked.
     */
    public static function drop_refused($content, $block = array())
    {
        // A classic post's content, outside any block, is a block of no name (do_blocks()): never dropped whole, so what
        // it holds keeps the post out of the search instead (result_problem()), and the owner is told.
        if (!(self::$in_loop || self::$checking) || !is_string($content) || $content === ''
            || !is_array($block) || !isset($block['blockName'])) {
            return $content;
        }
        return self::refused($content) === '' ? $content : '';
    }

    /**
     * What $html holds that a part search's script inserts may not ('' for nothing): lib/search.php's rules
     * (offprint_search_inserted_problems()), read with WordPress's own HTML tag processor, in the same
     * words: a template, a script, an iframe, frame, object or embed, a base, a meta but microdata's, a form that doesn't
     * send s by GET to /search/, an attribute starting on (an event handler), a referrerpolicy attribute, a formaction, a javascript: or vbscript:
     * address in href, src, action, formaction or xlink:href, and SVG animation that sets an address. Markup the
     * processor can't read to its end is refused too. The Mac's check reads the published files again, as a browser
     * does, and is the one that decides; this keeps what it would refuse out of what is made.
     */
    public static function refused(string $html): string
    {
        if (!self::tag_processor_reads()) {
            return $html === '' ? '' : self::UNREADABLE; // none, or one too old to say when it stopped short
        }
        $tags = new \WP_HTML_Tag_Processor($html);
        $form = null;
        $form_refused = 'a form that does not send s by GET to /search/';
        // A form is one search sends: GET to /search/ with an s, or a search form (Search_Forms: GET to the home page with
        // an s), which the output rewrite points at /search/. Read as the page it is printed on: the home page.
        $origin = Export_Mode::public_origin();
        $form_ok = static fn (array $f): bool => (in_array(strtolower(trim($f['method'], "\t\n\f\r ")), array('', 'get'), true)
                && trim($f['action'], "\t\n\f\r ") === Search_Forms::ACTION && $f['s'])
            || Search_Forms::is_search_form($f['method'], $f['action'], $origin . '/', $origin, $f['names']);
        while ($tags->next_tag(array('tag_closers' => 'visit'))) {
            $name = strtolower((string) $tags->get_tag());
            if ($tags->is_tag_closer()) {
                if ($name === 'form' && $form !== null) {
                    if (!$form_ok($form)) {
                        return $form_refused;
                    }
                    $form = null;
                }
                continue;
            }
            $value = static function (string $attr) use ($tags): string {
                $v = $tags->get_attribute($attr);
                return is_string($v) ? $v : '';
            };
            if (in_array($name, array('template', 'script', 'iframe', 'frame', 'object', 'embed', 'base'), true)) {
                return (in_array($name, array('iframe', 'object', 'embed'), true) ? 'an' : 'a') . " $name element";
            }
            if ($name === 'meta') {
                // a refresh, a charset, or a referrer policy for the page whose address holds the words; only microdata's
                // (an itemprop and its content, nothing else) is processed by no browser (lib/search.php's
                // offprint_search_microdata_meta())
                $attrs = array_map(static fn ($a): string => strtolower((string) $a), (array) $tags->get_attribute_names_with_prefix(''));
                if (!in_array('itemprop', $attrs, true) || array_diff($attrs, array('itemprop', 'content')) !== array()) {
                    return 'a meta element';
                }
            }
            if ($name === 'form') {
                if ($form !== null) {
                    return $form_refused; // a form in a form: a browser drops the inner one, so neither is read
                }
                $form = array('method' => $value('method'), 'action' => $value('action'), 's' => false, 'names' => array());
            } elseif ($form !== null) {
                if ($value('name') === 's') {
                    $form['s'] = true;
                }
                if (in_array($name, array('input', 'select', 'textarea', 'button'), true) && $value('name') !== ''
                    && $tags->get_attribute('form') === null) {
                    $form['names'][] = $value('name');
                }
            }
            if (in_array($name, array('animate', 'set', 'animatemotion', 'animatetransform'), true)) {
                $to_script = false;
                foreach (array('values', 'to', 'from', 'by') as $k) {
                    foreach (explode(';', $value($k)) as $v) {
                        $to_script = $to_script || self::script_url($v);
                    }
                }
                // (attributeName as a browser reads it: its ASCII white space trimmed, then any prefix dropped)
                if (strtolower((string) preg_replace('/\A.*:/s', '', trim($value('attributename'), "\t\n\f\r "))) === 'href' || $to_script) {
                    return ($name === 'set' ? 'a' : 'an') . " $name element that sets an address";
                }
            }
            foreach ((array) $tags->get_attribute_names_with_prefix('') as $attr) {
                $attr = strtolower((string) $attr);
                $local = (string) preg_replace('/\A[^:]*:/', '', $attr);
                if (str_starts_with($attr, 'on') || str_starts_with($local, 'on')) {
                    return 'an attribute named ' . substr((string) preg_replace('/[^a-z0-9:_.-]/', '?', $attr), 0, 40);
                }
                if (in_array($local, array('formaction', 'formmethod', 'formtarget', 'formenctype'), true)) {
                    return "a $local attribute"; // a button's own way of sending its form
                }
                if ($local === 'referrerpolicy') {
                    return 'a referrerpolicy attribute'; // a link's or an image's own: the page's address holds the words
                }
                if ($attr === 'form') {
                    return 'an element with a form attribute';
                }
                if (in_array($local, array('href', 'src', 'action'), true) && self::script_url($value($attr))) {
                    return "a javascript: or vbscript: address in $local";
                }
            }
        }
        if ($form !== null) {
            return $form_refused; // never closed: Search_Forms::point() leaves it as printed, so it is refused here too
        }
        return $tags->paused_at_incomplete_token() ? self::UNREADABLE : '';
    }

    /** Whether an address's scheme, read as a browser reads it, is javascript or vbscript (lib/search.php's rule). */
    private static function script_url(string $value): bool
    {
        $v = strtolower(str_replace(array("\t", "\n", "\r"), '', trim($value, "\x00..\x20")));
        return str_starts_with($v, 'javascript:') || str_starts_with($v, 'vbscript:');
    }

    /**
     * WordPress's own stopwords for a search (WP_Query::get_search_stopwords(): the site language's list, as the filter
     * wp_search_stopwords leaves it), asked of a query of WordPress's, as its search asks.
     *
     * @return list<string>
     */
    private static function stopwords(): array
    {
        $words = (fn () => $this->get_search_stopwords())->call(new \WP_Query());
        return array_values(array_filter(is_array($words) ? $words : array(), 'is_string'));
    }

    /**
     * template_redirect, for /search/more.html: the button search's script adds under the results while more remain,
     * rendered by WordPress from a Button block the plugin writes (a button element, not a link: it adds the next results
     * where it is), with the plugin's words, translatable. The one block the plugin writes (design decision 4): a block
     * theme styles it as its own buttons. The Buttons block carries WordPress's own centring (its layout attribute).
     *
     * A small document: its body is the button's markup (the script takes its first element), and its head what
     * WordPress itself made for this render and printed in the head of a page that rendered it, which the search page
     * never loaded (it holds no Buttons block): the layout support's rule for the block's container (the style engine's
     * block-supports context, as wp_enqueue_stored_styles() prints it) and the stylesheets the render enqueued (the
     * Button and Buttons blocks' own, where WordPress loads a block's styles with the block: a block theme, or a classic
     * one since 6.9; where it loads them all in one stylesheet, every page has that one already, and the render enqueues
     * none), each printed by WordPress, a link to this site. The script adds them to the page as it adds a shell's
     * (main.js's addStyles()), and the Mac's check holds the head to them (bin/check-site-search.php). Then the request
     * ends.
     */
    public static function print_more(): void
    {
        $label = esc_html__('Show more results', 'offprint');
        $styles = wp_styles();
        $before = $styles->queue;
        $html = do_blocks(
            '<!-- wp:buttons {"layout":{"type":"flex","justifyContent":"center"}} --><div class="wp-block-buttons"><!-- wp:button {"tagName":"button"} -->'
            . '<div class="wp-block-button"><button type="button" class="wp-block-button__link wp-element-button">' . $label . '</button></div>'
            . '<!-- /wp:button --></div><!-- /wp:buttons -->'
        );
        $handles = array_values(array_diff($styles->queue, $before));
        $supports = wp_style_engine_get_stylesheet_from_context('block-supports', array('prettify' => false));
        if ($supports !== '') {
            // as wp_enqueue_stored_styles() prints it: core-block-supports, an inline style of its own
            wp_register_style('core-block-supports', false);
            wp_add_inline_style('core-block-supports', $supports);
            $handles[] = 'core-block-supports';
        }
        ob_start();
        $styles->do_items($handles);
        $head = (string) ob_get_clean();
        status_header(200);
        header('Content-Type: text/html; charset=UTF-8');
        echo "<!DOCTYPE html>\n<html><head><meta charset=\"UTF-8\">\n", $head, "</head><body>\n", $html, "\n</body></html>\n";
        exit;
    }

    /**
     * Of the pages an export saved (each page's file in the export, as the exporter names it), the posts whose own page
     * is one of them: array('ids' => their ids, 'urls' => their pages' addresses as the export saved them), of the posts WordPress's search
     * covers for a visitor (published, of a type not excluded from search, no password), less attachments, newest first.
     * WordPress orders a search by relevance and then by date alone; for posts of one date the higher id comes first,
     * which is Offprint's choice (match.js orders them so), not WordPress's.
     *
     * A post's own page is its permalink, as the export saved it (the same file whatever spelling of its address a page
     * linked to), and only when WordPress itself reads that address as the post's (url_to_postid()): so a permalink
     * with a query or a fragment (plain permalinks, ?p=N, whose path is the home page's; a language's ?lang=) is no page
     * of the post's own, and two posts never share one page. A post whose own page wasn't saved is left out.
     *
     * @param list<string> $files
     * @return array{ids: list<int>, urls: list<string>}
     */
    public static function exported(array $files): array
    {
        $saved = array_fill_keys($files, true);
        $out = array('ids' => array(), 'urls' => array());
        $types = self::searchable_types();
        if ($types === array()) {
            return $out;
        }
        $query = new \WP_Query(array(
            'post_type' => $types,
            'post_status' => self::statuses(),
            'has_password' => false,
            'orderby' => array('date' => 'DESC', 'ID' => 'DESC'),
            'posts_per_page' => -1,
            'fields' => 'ids',
            'no_found_rows' => true,
            'ignore_sticky_posts' => true,
            'suppress_filters' => true,
            'cache_results' => false,
        ));
        $taken = array();
        foreach (array_map('intval', $query->posts) as $id) {
            $parts = wp_parse_url((string) get_permalink($id));
            $path = is_array($parts) ? ($parts['path'] ?? '') : '';
            if (!is_string($path) || $path === '' || isset($parts['query']) || isset($parts['fragment'])) {
                continue;
            }
            try {
                $file = Paths::to_file($path, 'text/html');
            } catch (\InvalidArgumentException) {
                continue;
            }
            $url = Search_Text::url_of($file);
            if ($url === null || !isset($saved[$file]) || isset($taken[$url]) || url_to_postid(home_url($url)) !== $id) {
                continue;
            }
            $taken[$url] = true;
            $out['ids'][] = $id;
            $out['urls'][] = $url;
        }
        return $out;
    }

    /**
     * The statuses WordPress's search shows a visitor: the public ones (publish, and any a plugin registers as public).
     *
     * @return list<string>
     */
    private static function statuses(): array
    {
        return array_values(get_post_stati(array('public' => true)));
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
        self::$results = self::searchable(self::$results);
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
     * wp_footer: search's script (search/main.js, a module, which imports match.js and region.js beside it: the
     * exporter follows both), on the search page and each version alike. It acts only when the page is at
     * /search/ (or /search/index.html), so on a shell or a batch it does nothing. Never on any other page.
     */
    public static function print_script(): void
    {
        echo '<script type="module" src="' . esc_url(WPMU_PLUGIN_URL . '/offprint/search/main.js') . '"></script>', "\n";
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
     * Up to $count posts that can stand in for results, newest first, past the newest $offset: published, of a
     * searchable type, with no password (WordPress's search for a visitor adds post_password = ''). The probe, which is
     * never published, takes the newest two of them whose search result can be shown (Command::probe_stand_ins()).
     *
     * @return int[]
     */
    public static function stand_ins(int $count, int $offset = 0): array
    {
        $types = self::searchable_types();
        if ($types === array()) {
            return array();
        }
        $query = new \WP_Query(array(
            'post_type' => $types,
            'post_status' => self::statuses(),
            'has_password' => false,
            'orderby' => 'date',
            'order' => 'DESC',
            'posts_per_page' => $count,
            'offset' => $offset,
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
            if ($post instanceof \WP_Post && in_array($post->post_status, self::statuses(), true) && $post->post_password === ''
                && in_array($post->post_type, $types, true) && !in_array($id, $out, true)) {
                $out[] = $id;
            }
        }
        return $out;
    }

    /** What the probe says, exiting with 3, when this WordPress's tag processor is older than search can read markup with. */
    public const NEEDS_65 = 'Search needs WordPress 6.5 or newer.';

    /**
     * Whether this WordPress's WP_HTML_Tag_Processor can tell a token it could not read to its end
     * (next_token() and paused_at_incomplete_token(), added in WordPress 6.5). Where it can't, every reading of markup
     * that needs it fails closed and search is off, said plainly (NEEDS_65), never a fatal error.
     * Not search's alone: Forms (the forms contract's one_form_tag()) asks it too; it lives here, with the line it goes
     * with, as the one place the tool says what it needs of the tag processor.
     */
    public static function tag_processor_reads(): bool
    {
        return class_exists('WP_HTML_Tag_Processor')
            && method_exists('WP_HTML_Tag_Processor', 'paused_at_incomplete_token')
            && method_exists('WP_HTML_Tag_Processor', 'next_token');
    }

    /** What the probe says, exiting with 3, when WordPress can't be asked for the site language's plural rule. */
    public const NO_RULE = "The site language's plural rule can't be read.";
    /** What the probe says, exiting with 3, when the rule has a form no stand-in count takes (Search_Text). */
    public const ODD_RULE = "The site language's plural rule has a form search can't show.";

    /**
     * The site language's plural rule: the form a count takes, as WordPress picks it for a translation of its own (its
     * default text domain), or null when WordPress can't be asked (never guessed). Only the objects
     * WordPress itself makes are asked, by their exact class (a plugin's own may pick its forms another way):
     * - NOOP_Translations (no translation loaded): its select_plural_form() is English's rule, as is its
     *   translate_plural().
     * - MO (before 6.5): its select_plural_form() reads the file's Plural-Forms header, English's rule without one, as
     *   its translate_plural() does.
     * - WP_Translations (from 6.5), which has no such method: WordPress picks a form by the Plural-Forms header of the
     *   file that holds the translation (WP_Translation_File::get_plural_form(), English's rule without one). The
     *   WordPress's translation controller's header for the domain is given to WordPress's own Gettext reader (MO), which reads it the same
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
     * The thousands separator, as the character a page shows: number_format_i18n() writes WordPress's
     * own string, an entity (&nbsp;) where the language spaces thousands, which a browser shows as U+00A0.
     */
    public static function thousands(): string
    {
        global $wp_locale;
        $sep = $wp_locale instanceof \WP_Locale ? ($wp_locale->number_format['thousands_sep'] ?? ',') : ',';
        return Search_Text::separator(is_string($sep) ? $sep : ',');
    }
}
