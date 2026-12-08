<?php
declare(strict_types=1);

namespace Offprint;

// Loaded by WordPress, WP-CLI or PHPUnit; never requested on its own.
if (!defined('ABSPATH') && PHP_SAPI !== 'cli') {
    exit;
}

/**
 * The search's parts that need no WordPress, so they are unit-tested (tests/php/SearchTextTest.php): a page's shown
 * text, the search page's versions a site language's plural rule needs and the table that picks one for each count, and
 * which of the search's fixed addresses export mode answers, and how. Search.php is the WordPress side.
 *
 * The versions ("shells", R1): none (a search that finds nothing), form-K for each plural form K a count of 100 to 199
 * takes (rendered with a stand-in number of that form, which no site has that many posts to reach), and count-N for
 * each count N of 1 to 99 whose form no count of 100 to 199 takes (rendered with N itself, English's count-1). A count
 * of 200 or more takes the form of 100 plus its last two digits, which holds for gettext's plural rules, so the table
 * stops at 199. lib/search.php checks a table by the same rules (offprint_search_table_problems).
 */
final class Search_Text
{
    /** A run's stand-in search words: 24 lowercase hex characters, fresh for each run. */
    public const TOKEN = '/\A[0-9a-f]{24}\z/D';
    /** How many posts a batch holds (lib/search.php's OFFPRINT_SEARCH_BATCH). */
    public const BATCH = 20;
    /** Where a batch is: its number, from 1, never padded (six digits at most: no site has a million batches). */
    private const BATCH_PATH = '/\A\/search\/batch\/([1-9][0-9]{0,5})\.html\z/D';
    /** A post's address in the index: a site path that starts and ends with a slash, nothing a link can't be. */
    private const URL = '/\A\/(?:[^\/\x00-\x20\x7F?#]+\/)*\z/D';
    /** Where a search page's versions are, under /search/. */
    public const SHELL = '/\A\/search\/shell\/(none|form-(?:0|[1-9][0-9]{0,2})|count-[1-9][0-9]?)\.html\z/D';
    /** The stand-in numbers, in the order they are tried: 987654321 first, then 987654300 to 987654399. */
    private const FIRST = 987654321;
    private const LOW = 987654300;
    private const HIGH = 987654399;
    /**
     * Elements a browser lays out as a block or a break: their tags part the words on either side. Any other tag (a
     * link, emphasis) is inside a word as much as between two, so it parts nothing.
     */
    private const BLOCKS = 'address|article|aside|blockquote|br|caption|dd|details|dialog|div|dl|dt|fieldset'
        . '|figcaption|figure|footer|form|h[1-6]|header|hgroup|hr|legend|li|main|nav|ol|option|p|pre|section|summary'
        . '|table|tbody|td|tfoot|th|thead|tr|ul';

    /** A fresh run's stand-in words. */
    public static function token(): string
    {
        return bin2hex(random_bytes(12));
    }

    /**
     * The words a page shows of $html, as one line: what scripts and styles hold dropped, tags removed (a block's or a
     * break's parting the words either side), entities decoded (once: text that reads as a tag once decoded stays
     * text), runs of whitespace (a no-break space too) one space, trimmed. WordPress's own wp_strip_all_tags() takes
     * scripts and styles out the same way.
     */
    public static function from_html(string $html): string
    {
        $text = (string) preg_replace('@<(script|style)[^>]*?>.*?</\\1>@si', '', $html);
        $text = (string) preg_replace('@<(?=/?(?:' . self::BLOCKS . ')[\s/>])@i', ' <', $text);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // With /u a no-break space is a space too; bytes that are not UTF-8 fail /u, and get the ASCII spaces only.
        $collapsed = preg_replace('/[\t\n\f\r \x{00A0}]+/u', ' ', $text);
        if ($collapsed === null) {
            $collapsed = (string) preg_replace('/[\t\n\f\r ]+/', ' ', $text);
        }
        return trim($collapsed, ' ');
    }

    /**
     * A thousands separator as the character a page shows: WordPress keeps it as written in its translation, an entity
     * (&nbsp;) where the language spaces thousands (WP_Locale::init()), and number_format_i18n() prints it so. Decoded
     * once, as a browser reads it.
     */
    public static function separator(string $sep): string
    {
        return html_entity_decode($sep, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * The shells $form_of (the site language's plural rule: the form a count takes) needs, R1 and R12:
     * array('table' => 200 names, the shell for each count 0..199, 'numbers' => 'form-K' => its stand-in), or null when
     * the rule is not one search can show: a form that is no form (below 0, above 999), or a form a count of 100 to 199
     * takes that no stand-in number takes.
     *
     * @param callable(int): int $form_of
     * @return array{table: list<string>, numbers: array<string, int>}|null
     */
    public static function plural_table(callable $form_of): ?array
    {
        $forms = [];
        for ($n = 0; $n < 200; $n++) {
            $forms[$n] = (int) $form_of($n);
            if ($forms[$n] < 0 || $forms[$n] > 999) {
                return null;
            }
        }
        $reached = [];
        for ($n = 100; $n < 200; $n++) {
            $reached[$forms[$n]] = true;
        }
        ksort($reached);
        $candidates = array_values(array_unique([self::FIRST, ...range(self::LOW, self::HIGH)]));
        $numbers = [];
        foreach (array_keys($reached) as $k) {
            foreach ($candidates as $c) {
                if ((int) $form_of($c) === $k) {
                    $numbers["form-$k"] = $c;
                    break;
                }
            }
            if (!isset($numbers["form-$k"])) {
                return null;
            }
        }
        $table = ['none'];
        for ($n = 1; $n < 200; $n++) {
            // Only a count below 100 can take a form no count of 100 to 199 takes.
            $table[] = isset($reached[$forms[$n]]) ? 'form-' . $forms[$n] : "count-$n";
        }
        return ['table' => $table, 'numbers' => $numbers];
    }

    /**
     * Which of search's fixed addresses $uri (REQUEST_URI as asked, never decoded) is, for the run $run (the option
     * offprint_search_run), and what WordPress is to show there: array('kind' => 'page' (the search page), 'shell',
     * 'batch', 'index' (search/index.json) or 'more' (search/more.html, the button), 'shell' => the shell's name or '',
     * 's' => the search words, 'found' => the count the page says, 'results' => the posts it shows, in order). Null for
     * any other address, a spelling of one with a query string, a padded number, a shell the run's table doesn't name, a
     * batch past the last, or a run that isn't one: export mode then leaves the request to WordPress.
     *
     * /search/ is the theme's search page for an empty search that finds nothing (s empty). A shell is the search page
     * for the run's token: none finds nothing; form-K finds its stand-in number; count-N finds N; each shows the run's
     * stand-in results. The rest are an export's only, once its crawl has said which posts it exported (the run's ids,
     * newest first, and urls, their pages' addresses): batch N is the search page for an empty search showing the Nth
     * twenty of those posts and saying it found as many; the index and the button are answered by export mode itself.
     *
     * @return array{kind: string, shell: string, s: string, found: int, results: list<int>}|null
     */
    public static function page_for(string $uri, mixed $run): ?array
    {
        if (!self::run_ok($run)) {
            return null;
        }
        $nothing = ['shell' => '', 's' => '', 'found' => 0, 'results' => []];
        if ($uri === '/search/') {
            return ['kind' => 'page'] + $nothing;
        }
        $ids = $run['ids'] ?? null;
        if ($ids !== null) {
            if ($uri === '/search/index.json') {
                return ['kind' => 'index'] + $nothing;
            }
            if ($uri === '/search/more.html') {
                return ['kind' => 'more'] + $nothing;
            }
            if (preg_match(self::BATCH_PATH, $uri, $m) === 1 && (int) $m[1] <= self::batches(count($ids))) {
                $results = array_slice($ids, ((int) $m[1] - 1) * self::BATCH, self::BATCH);
                return ['kind' => 'batch', 'shell' => '', 's' => '', 'found' => count($results), 'results' => $results];
            }
        }
        if (preg_match(self::SHELL, $uri, $m) !== 1 || !in_array($m[1], $run['table'], true)) {
            return null;
        }
        $name = $m[1];
        $shell = ['kind' => 'shell', 'shell' => $name, 's' => $run['token']];
        $results = array_values(array_filter(is_array($run['results'] ?? null) ? $run['results'] : [], fn ($id) => is_int($id) && $id > 0));
        if ($name === 'none') {
            return $shell + ['found' => 0, 'results' => []];
        }
        if (str_starts_with($name, 'count-')) {
            return $shell + ['found' => (int) substr($name, 6), 'results' => $results];
        }
        return $shell + ['found' => $run['numbers'][$name], 'results' => $results];
    }

    /** How many batches $posts posts make (BATCH a batch). */
    public static function batches(int $posts): int
    {
        return intdiv($posts + self::BATCH - 1, self::BATCH);
    }

    /**
     * What an export asks WordPress for once its crawl is done, in this order: the search page, the index, each shell
     * the run's table names (once, in the table's order), each batch, and the button. Every one is an address
     * page_for() answers for $run.
     *
     * @return list<string>
     */
    public static function search_files(array $run): array
    {
        $files = array_values(self::probe_files($run));
        array_splice($files, 1, 0, ['/search/index.json']);
        for ($n = 1, $last = self::batches(count($run['ids'] ?? [])); $n <= $last; $n++) {
            $files[] = "/search/batch/$n.html";
        }
        $files[] = '/search/more.html';
        return $files;
    }

    /** A post's date as WordPress keeps it (Y-m-d H:i:s), as the index has it (R13: YYYY-MM-DDTHH:MM:SS). */
    public static function date(string $post_date): string
    {
        return str_replace(' ', 'T', $post_date);
    }

    /**
     * The address a page saved at $file (a path in the export, as Paths::to_file() gives it) has on the static site,
     * site-relative: its folder, for a folder's index.html. Null for a page saved under any other name: the index's urls
     * end with a slash (lib/search.php), so such a page's post can't be one of its posts.
     */
    public static function url_of(string $file): ?string
    {
        if ($file === 'index.html') {
            return '/';
        }
        return str_ends_with($file, '/index.html') && !str_starts_with($file, '/') ? '/' . substr($file, 0, -strlen('index.html')) : null;
    }

    /**
     * search/index.json (R12): exactly v, token, numbers (an object, by shell name), thousands, table, pageSize, stopwords
     * and posts, each post exactly id, url, title, excerpt, content, date and batch, in the order given (WordPress's
     * date order, the batches' order: the post at place i is in batch i / BATCH + 1, R3). $posts holds each exported
     * post's id, url, the three texts (Search_Text::from_html() of what its page shows) and its date as WordPress keeps
     * it. Valid UTF-8 JSON whatever the texts hold (a byte that is not UTF-8 is U+FFFD), written with its slashes and
     * characters plain, so export mode's rewrite of the local address to the public one reads it as any page.
     *
     * @param list<string> $stopwords
     * @param list<array{id: int, url: string, title: string, excerpt: string, content: string, date: string}> $posts
     */
    public static function index_json(array $run, int $page_size, array $stopwords, array $posts): string
    {
        $out = [];
        foreach (array_values($posts) as $i => $post) {
            $out[] = [
                'id' => $post['id'],
                'url' => $post['url'],
                'title' => $post['title'],
                'excerpt' => $post['excerpt'],
                'content' => $post['content'],
                'date' => self::date($post['date']),
                'batch' => intdiv($i, self::BATCH) + 1,
            ];
        }
        return json_encode(
            [
                'v' => 1,
                'token' => $run['token'],
                'numbers' => (object) $run['numbers'],
                'thousands' => $run['thousands'],
                'table' => array_values($run['table']),
                'pageSize' => $page_size,
                'stopwords' => array_values($stopwords),
                'posts' => $out,
            ],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
        ) . "\n";
    }

    /**
     * What the probe asks WordPress for, and where it writes each: the file in the probe's folder => the address. The
     * search page, then each shell the run's table names, once, in the table's order.
     *
     * @return array<string, string>
     */
    public static function probe_files(array $run): array
    {
        $files = ['index.html' => '/search/'];
        foreach (array_unique($run['table']) as $name) {
            $files["shell/$name.html"] = "/search/shell/$name.html";
        }
        return $files;
    }

    /**
     * probe.json (R12): exactly the token, the stand-in numbers (an object, by shell name), the table and the thousands
     * separator, for lib/search.php's offprint_search_readable(). Never the posts that stood in.
     */
    public static function probe_json(array $run): string
    {
        return json_encode(
            [
                'token' => $run['token'],
                'numbers' => (object) $run['numbers'],
                'table' => array_values($run['table']),
                'thousands' => $run['thousands'],
            ],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        ) . "\n";
    }

    /**
     * Whether $ids and $urls are an export's posts: a list of distinct ids, each above 0, and as many addresses, each a
     * site path (URL): they go into the index and the batches' queries.
     */
    private static function posts_ok(mixed $ids, mixed $urls): bool
    {
        if (!is_array($ids) || !array_is_list($ids) || !is_array($urls) || !array_is_list($urls) || count($ids) !== count($urls)) {
            return false;
        }
        foreach ($ids as $i => $id) {
            if (!is_int($id) || $id < 1 || !is_string($urls[$i]) || preg_match(self::URL, $urls[$i]) !== 1) {
                return false;
            }
        }
        return count(array_unique($ids)) === count($ids);
    }

    /**
     * Whether $run is a run's shape: a token, a table of 200 names each a shell's (none first, a count only at its own
     * place, a form only with a stand-in number in numbers), and in an export's run, once its crawl is done, its posts
     * (posts_ok()). A name goes into an address, so it is matched first.
     */
    private static function run_ok(mixed $run): bool
    {
        if (!is_array($run) || !is_string($run['token'] ?? null) || preg_match(self::TOKEN, $run['token']) !== 1
            || !is_array($run['table'] ?? null) || !array_is_list($run['table']) || count($run['table']) !== 200
            || !is_array($run['numbers'] ?? null)) {
            return false;
        }
        if (array_key_exists('ids', $run) || array_key_exists('urls', $run)) {
            if (!self::posts_ok($run['ids'] ?? null, $run['urls'] ?? null)) {
                return false;
            }
        }
        foreach ($run['table'] as $n => $name) {
            if (!is_string($name) || preg_match(self::SHELL, "/search/shell/$name.html", $m) !== 1) {
                return false;
            }
            $ok = $n === 0 ? $name === 'none' : match (true) {
                str_starts_with($name, 'count-') => $name === "count-$n",
                str_starts_with($name, 'form-') => is_int($run['numbers'][$name] ?? null)
                    && $run['numbers'][$name] >= self::LOW && $run['numbers'][$name] <= self::HIGH,
                default => false,
            };
            if (!$ok) {
                return false;
            }
        }
        return true;
    }
}
