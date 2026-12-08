<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Offprint\Search_Text;

require_once __DIR__ . '/../../lib/html.php';
require_once __DIR__ . '/../../lib/search.php';

/**
 * Search_Text: the search's parts that need no WordPress. A page's shown text (from_html), the shells a site language's
 * plural rule needs and the table that picks one for each count (plural_table, R1 and R12: its answer is held to
 * lib/search.php's own check of a table), and which fixed search address export mode answers, and how (page_for).
 */
final class SearchTextTest extends TestCase
{
    private const TOKEN = '0123456789abcdef01234567';

    // --- from_html -------------------------------------------------------------------------------------------------

    public function test_from_html_removes_tags_and_keeps_the_words(): void
    {
        $this->assertSame('Hello world', Search_Text::from_html('<p>Hello <strong>world</strong></p>'));
    }

    public function test_from_html_drops_what_scripts_and_styles_hold_in_any_case_and_with_attributes(): void
    {
        $html = "<p>Before</p><script type=\"module\">var x = '<p>no</p>';\n</script><STYLE media=\"all\">p { color: red }</STYLE>"
            . '<Script>alert(1)</sCRIPT><p>After</p>';
        $this->assertSame('Before After', Search_Text::from_html($html));
    }

    public function test_from_html_decodes_entities_once(): void
    {
        $this->assertSame('Tom & Jerry’s “café” <b> &lt;', Search_Text::from_html('Tom &amp; Jerry&#8217;s &ldquo;caf&eacute;&rdquo; &lt;b&gt; &amp;lt;'));
    }

    public function test_from_html_text_that_reads_as_a_tag_once_decoded_stays_text(): void
    {
        $this->assertSame('<script>x</script> y', Search_Text::from_html('&lt;script&gt;x&lt;/script&gt; y'));
    }

    public function test_from_html_collapses_whitespace_and_trims(): void
    {
        $this->assertSame('one two three', Search_Text::from_html("  \n\tone \r\n  two\f\f three \n"));
    }

    public function test_from_html_a_no_break_space_is_a_space_between_words(): void
    {
        $this->assertSame('one two', Search_Text::from_html('one&nbsp;two'));
        $this->assertSame('one two', Search_Text::from_html("one\u{00A0}\u{00A0} two"));
    }

    public function test_from_html_blocks_and_breaks_part_words_and_inline_tags_do_not(): void
    {
        $this->assertSame('one two three four five six', Search_Text::from_html('<p>one</p><p>two</p>three<br>four<li>five</li><h2>six</h2>'));
        $this->assertSame('word', Search_Text::from_html('wo<em>r</em><a href="/x/">d</a>'));
    }

    public function test_from_html_drops_comments(): void
    {
        $this->assertSame('shown', Search_Text::from_html('<!-- wp:paragraph --><p>shown</p><!-- /wp:paragraph --><!-- hidden -->'));
    }

    public function test_from_html_keeps_a_less_than_sign_that_is_no_tag(): void
    {
        $this->assertSame('a < b and c > d', Search_Text::from_html('a < b and c > d'));
    }

    public function test_from_html_of_nothing_is_nothing(): void
    {
        $this->assertSame('', Search_Text::from_html(''));
        $this->assertSame('', Search_Text::from_html("<p> \n </p><script>x</script>"));
    }

    public function test_from_html_survives_bytes_that_are_not_utf8(): void
    {
        $this->assertSame("caf\xE9 au lait", Search_Text::from_html("<p>caf\xE9</p>\n au   lait"));
    }

    // --- plural_table ----------------------------------------------------------------------------------------------

    /**
     * Gettext's plural rules for a few languages, as PHP: the form each count takes.
     *
     * @return array<string, array{0: Closure}>
     */
    public static function languages(): array
    {
        return [
            'English' => [fn (int $n): int => $n !== 1 ? 1 : 0],
            'French' => [fn (int $n): int => $n > 1 ? 1 : 0],
            'Russian' => [fn (int $n): int => $n % 10 === 1 && $n % 100 !== 11 ? 0 : ($n % 10 >= 2 && $n % 10 <= 4 && ($n % 100 < 10 || $n % 100 >= 20) ? 1 : 2)],
            'Arabic' => [fn (int $n): int => $n === 0 ? 0 : ($n === 1 ? 1 : ($n === 2 ? 2 : ($n % 100 >= 3 && $n % 100 <= 10 ? 3 : ($n % 100 >= 11 ? 4 : 5))))],
            'Japanese' => [fn (int $n): int => 0],
            'Slovenian' => [fn (int $n): int => $n % 100 === 1 ? 0 : ($n % 100 === 2 ? 1 : ($n % 100 === 3 || $n % 100 === 4 ? 2 : 3))],
            'Irish' => [fn (int $n): int => $n === 1 ? 0 : ($n === 2 ? 1 : ($n < 7 ? 2 : ($n < 11 ? 3 : 4)))],
        ];
    }

    #[DataProvider('languages')]
    public function test_plural_table_passes_the_macs_own_check_of_a_table(Closure $form_of): void
    {
        $shells = Search_Text::plural_table($form_of);
        $this->assertNotNull($shells);
        $this->assertSame(['table', 'numbers'], array_keys($shells));
        $this->assertSame([], offprint_search_table_problems($shells['table'], $shells['numbers']));
    }

    #[DataProvider('languages')]
    public function test_plural_table_each_count_gets_a_shell_of_its_own_form(Closure $form_of): void
    {
        $shells = Search_Text::plural_table($form_of);
        $this->assertSame('none', $shells['table'][0]);
        for ($n = 1; $n < 200; $n++) {
            $name = $shells['table'][$n];
            if ($name === "count-$n") {
                $this->assertLessThan(100, $n, 'a count of 100 or more takes a form shell');
                continue;
            }
            $this->assertSame('form-' . $form_of($n), $name, "count $n");
            // The shell is rendered with its stand-in number, which takes that same form.
            $this->assertSame($form_of($n), $form_of($shells['numbers'][$name]), "count $n's stand-in");
        }
    }

    #[DataProvider('languages')]
    public function test_plural_table_a_count_has_a_shell_of_its_own_only_when_no_count_of_100_to_199_shares_its_form(Closure $form_of): void
    {
        $shells = Search_Text::plural_table($form_of);
        $reached = [];
        for ($n = 100; $n < 200; $n++) {
            $reached[$form_of($n)] = true;
        }
        for ($n = 1; $n < 100; $n++) {
            $this->assertSame(isset($reached[$form_of($n)]) ? 'form-' . $form_of($n) : "count-$n", $shells['table'][$n], "count $n");
        }
        $names = array_keys($shells['numbers']);
        sort($names);
        $want = array_map(fn (int $k): string => "form-$k", array_keys($reached));
        sort($want);
        $this->assertSame($want, $names);
    }

    public function test_plural_table_english(): void
    {
        $shells = Search_Text::plural_table(self::languages()['English'][0]);
        $this->assertSame(['none', 'count-1', ...array_fill(0, 198, 'form-1')], $shells['table']);
        $this->assertSame(['form-1' => 987654321], $shells['numbers']);
    }

    public function test_plural_table_russian_picks_the_right_form_for_1_2_5_21_and_111(): void
    {
        $shells = Search_Text::plural_table(self::languages()['Russian'][0]);
        $this->assertSame(['form-0', 'form-1', 'form-2', 'form-0', 'form-2'], [
            $shells['table'][1], $shells['table'][2], $shells['table'][5], $shells['table'][21], $shells['table'][111],
        ]);
        // The first stand-in that takes each form: 987654321 first, then 987654300 up.
        $this->assertSame(['form-0' => 987654321, 'form-1' => 987654302, 'form-2' => 987654300], $shells['numbers']);
    }

    public function test_plural_table_arabic_has_shells_for_one_and_two_by_their_counts(): void
    {
        $shells = Search_Text::plural_table(self::languages()['Arabic'][0]);
        $this->assertSame(['count-1', 'count-2', 'form-3', 'form-4', 'form-5', 'form-5', 'form-3'], [
            $shells['table'][1], $shells['table'][2], $shells['table'][3], $shells['table'][11], $shells['table'][100],
            $shells['table'][102], $shells['table'][103],
        ]);
        $this->assertSame(['form-3' => 987654303, 'form-4' => 987654321, 'form-5' => 987654300], $shells['numbers']);
    }

    public function test_plural_table_a_language_of_one_form_has_one_shell_besides_none(): void
    {
        $shells = Search_Text::plural_table(self::languages()['Japanese'][0]);
        $this->assertSame(['none', ...array_fill(0, 199, 'form-0')], $shells['table']);
        $this->assertSame(['form-0' => 987654321], $shells['numbers']);
    }

    public function test_plural_table_asks_only_the_counts_and_the_stand_ins(): void
    {
        $asked = [];
        Search_Text::plural_table(function (int $n) use (&$asked): int {
            $asked[$n] = true;
            return $n === 1 ? 0 : 1;
        });
        foreach (array_keys($asked) as $n) {
            $this->assertTrue($n < 200 || ($n >= 987654300 && $n <= 987654399), "asked $n");
        }
    }

    public function test_plural_table_is_null_when_no_stand_in_takes_a_form_that_100_to_199_reach(): void
    {
        $this->assertNull(Search_Text::plural_table(fn (int $n): int => $n >= 1000 ? 0 : ($n >= 100 ? 1 : 2)));
    }

    public function test_plural_table_is_null_for_a_form_that_is_no_form(): void
    {
        $this->assertNull(Search_Text::plural_table(fn (int $n): int => $n === 1 ? -1 : 0));
        $this->assertNull(Search_Text::plural_table(fn (int $n): int => $n === 150 ? 1000 : 0));
    }

    // --- page_for --------------------------------------------------------------------------------------------------

    /** A run as the probe writes it, for English. */
    private static function a_run(): array
    {
        return [
            'token' => self::TOKEN,
            'numbers' => ['form-1' => 987654321],
            'table' => ['none', 'count-1', ...array_fill(0, 198, 'form-1')],
            'thousands' => ',',
            'results' => [12, 7],
        ];
    }

    public function test_page_for_the_search_page_is_an_empty_search_that_finds_nothing(): void
    {
        $this->assertSame(['kind' => 'page', 'shell' => '', 's' => '', 'found' => 0, 'results' => []], Search_Text::page_for('/search/', self::a_run()));
    }

    public function test_page_for_the_none_shell_is_the_token_finding_nothing(): void
    {
        $this->assertSame(['kind' => 'shell', 'shell' => 'none', 's' => self::TOKEN, 'found' => 0, 'results' => []],
            Search_Text::page_for('/search/shell/none.html', self::a_run()));
    }

    public function test_page_for_a_form_shell_finds_its_stand_in_number(): void
    {
        $this->assertSame(['kind' => 'shell', 'shell' => 'form-1', 's' => self::TOKEN, 'found' => 987654321, 'results' => [12, 7]],
            Search_Text::page_for('/search/shell/form-1.html', self::a_run()));
    }

    public function test_page_for_a_count_shell_finds_its_count(): void
    {
        $this->assertSame(['kind' => 'shell', 'shell' => 'count-1', 's' => self::TOKEN, 'found' => 1, 'results' => [12, 7]],
            Search_Text::page_for('/search/shell/count-1.html', self::a_run()));
    }

    /** @return array<string, array{0: string}> */
    public static function not_ours(): array
    {
        return [
            'no slash' => ['/search'],
            'a query' => ['/search/?s=x'],
            'an empty query' => ['/search/?'],
            'a shell with a query' => ['/search/shell/none.html?x=1'],
            'index.html' => ['/search/index.html'],
            'a form the table does not use' => ['/search/shell/form-0.html'],
            'a count whose form has a shell' => ['/search/shell/count-2.html'],
            'a padded form' => ['/search/shell/form-01.html'],
            'a padded count' => ['/search/shell/count-01.html'],
            'a capital' => ['/search/shell/None.html'],
            'a dot segment' => ['/search/shell/../shell/none.html'],
            'encoded' => ['/search/shell/none%2Ehtml'],
            'the shell folder' => ['/search/shell/'],
            'a word search' => ['/search/hello/'],
            'elsewhere' => ['/about/'],
            'the root' => ['/'],
            // The export's own files are answered only once the crawl has said which posts it exported (the run's ids).
            'the index, in a run with no posts' => ['/search/index.json'],
            'a batch, in a run with no posts' => ['/search/batch/1.html'],
            'the button, in a run with no posts' => ['/search/more.html'],
        ];
    }

    #[DataProvider('not_ours')]
    public function test_page_for_any_other_address_is_none_of_search_s(string $uri): void
    {
        $this->assertNull(Search_Text::page_for($uri, self::a_run()));
    }

    /** @return array<string, array{0: mixed}> */
    public static function broken_runs(): array
    {
        $run = self::a_run();
        $no_token = $run;
        unset($no_token['token']);
        return [
            'no run' => [false],
            'not an array' => ['run'],
            'no token' => [$no_token],
            'a short token' => [['token' => 'abc'] + $run],
            'a token in capitals' => [['token' => strtoupper(self::TOKEN)] + $run],
            'a token with a line end' => [['token' => self::TOKEN . "\n"] + $run],
            'a table of 199' => [['table' => array_slice($run['table'], 1)] + $run],
            'a table with a path in it' => [['table' => ['none', '../x', ...array_fill(0, 198, 'form-1')]] + $run],
            'a number not a stand-in' => [['numbers' => ['form-1' => 5]] + $run],
            'numbers not an array' => [['numbers' => 'x'] + $run],
            'a form with no number' => [['numbers' => []] + $run],
        ];
    }

    #[DataProvider('broken_runs')]
    public function test_page_for_a_broken_run_answers_nothing(mixed $run): void
    {
        $this->assertNull(Search_Text::page_for('/search/', $run));
        $this->assertNull(Search_Text::page_for('/search/shell/none.html', $run));
    }

    // --- probe_files, probe_json ------------------------------------------------------------------------------------

    public function test_probe_files_are_the_search_page_then_each_shell_the_table_names_once(): void
    {
        $this->assertSame([
            'index.html' => '/search/',
            'shell/none.html' => '/search/shell/none.html',
            'shell/count-1.html' => '/search/shell/count-1.html',
            'shell/form-1.html' => '/search/shell/form-1.html',
        ], Search_Text::probe_files(self::a_run()));
    }

    public function test_probe_files_for_three_forms(): void
    {
        $shells = Search_Text::plural_table(self::languages()['Russian'][0]);
        $run = ['token' => self::TOKEN, 'thousands' => '&nbsp;', 'results' => [3]] + $shells;
        $this->assertSame(['index.html', 'shell/none.html', 'shell/form-0.html', 'shell/form-1.html', 'shell/form-2.html'],
            array_keys(Search_Text::probe_files($run)));
        // Each is an address export mode answers for that run.
        foreach (Search_Text::probe_files($run) as $path) {
            $this->assertNotNull(Search_Text::page_for($path, $run), $path);
        }
    }

    public function test_probe_json_has_exactly_the_four_keys_the_mac_reads(): void
    {
        $json = Search_Text::probe_json(self::a_run());
        $this->assertSame([
            'token' => self::TOKEN,
            'numbers' => ['form-1' => 987654321],
            'table' => self::a_run()['table'],
            'thousands' => ',',
        ], json_decode($json, true, 8, JSON_THROW_ON_ERROR));
        $this->assertStringContainsString('"numbers":{"form-1":987654321}', $json);
    }

    public function test_probe_json_is_read_as_the_shape_the_mac_wants(): void
    {
        $dir = sys_get_temp_dir() . '/search-text-test-' . bin2hex(random_bytes(6));
        mkdir($dir);
        try {
            file_put_contents("$dir/probe.json", Search_Text::probe_json(['thousands' => '&nbsp;'] + self::a_run()));
            // The Mac goes on to look for the pages, which are not here: so the probe file itself was read as good.
            $this->assertSame(['on' => false, 'why' => 'the search page versions (the shell folder) are not there'], offprint_search_readable($dir));
        } finally {
            @unlink("$dir/probe.json");
            rmdir($dir);
            set_time_limit(0);
        }
    }

    // --- separator (R12 amended) ---------------------------------------------------------------------------------

    public function test_separator_is_the_character_number_format_i18n_writes(): void
    {
        // WordPress keeps a language's spacing separator as the entity &nbsp; (WP_Locale::init()).
        $this->assertSame("\u{00A0}", Search_Text::separator('&nbsp;'));
        $this->assertSame("\u{202F}", Search_Text::separator('&#8239;'));
        $this->assertSame(',', Search_Text::separator(','));
        $this->assertSame('.', Search_Text::separator('.'));
        $this->assertSame('', Search_Text::separator(''));
    }

    public function test_separator_is_decoded_once(): void
    {
        $this->assertSame('&nbsp;', Search_Text::separator('&amp;nbsp;'));
    }

    public function test_separator_of_nbsp_is_one_the_mac_takes(): void
    {
        $dir = sys_get_temp_dir() . '/search-text-test-' . bin2hex(random_bytes(6));
        mkdir($dir);
        try {
            file_put_contents("$dir/probe.json", Search_Text::probe_json(['thousands' => Search_Text::separator('&nbsp;')] + self::a_run()));
            $this->assertStringContainsString("\"thousands\":\"\u{00A0}\"", (string) file_get_contents("$dir/probe.json"));
            $this->assertSame('the search page versions (the shell folder) are not there', offprint_search_readable($dir)['why']);
        } finally {
            @unlink("$dir/probe.json");
            rmdir($dir);
            set_time_limit(0);
        }
    }

    public function test_the_token_is_24_lowercase_hex(): void
    {
        $this->assertSame(1, preg_match(Search_Text::TOKEN, Search_Text::token()));
        $this->assertNotSame(Search_Text::token(), Search_Text::token());
    }
    // --- the export's files: batches, the index, the button (Task 5) ------------------------------------------------

    /**
     * A run as an export holds it once the crawl is done and the posts' texts are made: 45 posts that can be shown,
     * newest first, the first two standing in, and the index's content (R23).
     */
    private static function an_export_run(int $posts = 45): array
    {
        $ids = range(1000, 1000 - $posts + 1);
        $run = ['ids' => $ids, 'urls' => array_map(fn (int $id) => "/post-$id/", $ids), 'results' => array_slice($ids, 0, 2)] + self::a_run();
        return ['index' => self::posts_of($run)] + $run;
    }

    /** A run as an export holds it while it asks for the posts' texts: the posts its crawl exported, newest first. */
    private static function a_texts_run(int $posts = 45): array
    {
        return ['candidates' => range(1000, 1000 - $posts + 1)] + self::a_run();
    }

    public function test_page_for_the_texts_of_twenty_posts_at_a_time_while_they_are_asked_for(): void
    {
        $run = self::a_texts_run();
        $this->assertSame(['kind' => 'texts', 'shell' => '', 's' => '', 'found' => 0, 'results' => range(1000, 981)],
            Search_Text::page_for('/search/texts/1.json', $run));
        $this->assertSame(range(960, 956), Search_Text::page_for('/search/texts/3.json', $run)['results']);
        $this->assertNull(Search_Text::page_for('/search/texts/4.json', $run));
        $this->assertNull(Search_Text::page_for('/search/texts/01.json', $run));
        $this->assertNull(Search_Text::page_for('/search/texts/1.json?x=1', $run));
        // Not before the crawl is done, nor once the texts are in the run.
        $this->assertNull(Search_Text::page_for('/search/texts/1.json', self::a_run()));
        $this->assertNull(Search_Text::page_for('/search/texts/1.json', self::an_export_run()));
        // And the export's files only once the index is made.
        foreach (['/search/index.json', '/search/more.html', '/search/batch/1.html'] as $uri) {
            $this->assertNull(Search_Text::page_for($uri, $run), $uri);
        }
        $this->assertSame('shell', Search_Text::page_for('/search/shell/none.html', $run)['kind']);
    }

    /** @return array<string, array{0: array}> */
    public static function broken_texts_runs(): array
    {
        $run = self::a_texts_run(3);
        return [
            'candidates not a list' => [['candidates' => [1 => 5, 2 => 6]] + $run],
            'a candidate of 0' => [['candidates' => [5, 0]] + $run],
            'a candidate as text' => [['candidates' => [5, '6']] + $run],
            'a candidate twice' => [['candidates' => [5, 6, 5]] + $run],
            'candidates not an array' => [['candidates' => 'x'] + $run],
        ];
    }

    #[DataProvider('broken_texts_runs')]
    public function test_page_for_a_run_whose_candidates_are_not_posts_answers_nothing(array $run): void
    {
        $this->assertNull(Search_Text::page_for('/search/texts/1.json', $run));
        $this->assertNull(Search_Text::page_for('/search/', $run));
    }

    public function test_page_for_a_batch_is_an_empty_search_showing_its_twenty_posts_in_order(): void
    {
        $run = self::an_export_run();
        $this->assertSame(['kind' => 'batch', 'shell' => '', 's' => '', 'found' => 20, 'results' => range(1000, 981)],
            Search_Text::page_for('/search/batch/1.html', $run));
        $this->assertSame(range(980, 961), Search_Text::page_for('/search/batch/2.html', $run)['results']);
        // The last batch holds what is left.
        $this->assertSame(['kind' => 'batch', 'shell' => '', 's' => '', 'found' => 5, 'results' => range(960, 956)],
            Search_Text::page_for('/search/batch/3.html', $run));
    }

    /** @return array<string, array{0: string}> */
    public static function not_a_batch(): array
    {
        return [
            'past the last' => ['/search/batch/4.html'],
            'batch 0' => ['/search/batch/0.html'],
            'padded' => ['/search/batch/01.html'],
            'a sign' => ['/search/batch/+1.html'],
            'no number' => ['/search/batch/.html'],
            'a query' => ['/search/batch/1.html?x=1'],
            'the folder' => ['/search/batch/'],
            'a huge number' => ['/search/batch/99999999999999999999.html'],
            'the index with a query' => ['/search/index.json?x=1'],
            'the index elsewhere' => ['/search/shell/index.json'],
            'the button with a query' => ['/search/more.html?x=1'],
        ];
    }

    #[DataProvider('not_a_batch')]
    public function test_page_for_no_other_spelling_of_a_batch_the_index_or_the_button(string $uri): void
    {
        $this->assertNull(Search_Text::page_for($uri, self::an_export_run()));
    }

    public function test_page_for_the_index_and_the_button_once_the_run_has_its_posts(): void
    {
        $nothing = ['shell' => '', 's' => '', 'found' => 0, 'results' => []];
        $this->assertSame(['kind' => 'index'] + $nothing, Search_Text::page_for('/search/index.json', self::an_export_run()));
        $this->assertSame(['kind' => 'more'] + $nothing, Search_Text::page_for('/search/more.html', self::an_export_run()));
    }

    public function test_page_for_the_shells_in_an_export_show_its_stand_ins(): void
    {
        $this->assertSame([1000, 999], Search_Text::page_for('/search/shell/form-1.html', self::an_export_run())['results']);
        $this->assertSame([], Search_Text::page_for('/search/shell/none.html', self::an_export_run())['results']);
    }

    /** @return array<string, array{0: array}> */
    public static function broken_export_runs(): array
    {
        $run = self::an_export_run(3);
        return [
            'ids not a list' => [['ids' => [1 => 5, 2 => 6, 3 => 7]] + $run],
            'an id of 0' => [['ids' => [5, 0, 7]] + $run],
            'an id as text' => [['ids' => [5, '6', 7]] + $run],
            'an id twice' => [['ids' => [5, 6, 5]] + $run],
            'fewer urls than ids' => [['urls' => ['/a/', '/b/']] + $run],
            'a url that is not a site path' => [['urls' => ['/a/', 'https://example.com/b/', '/c/']] + $run],
            'a url used twice' => [['urls' => ['/a/', '/a/', '/c/']] + $run],
            'a url with a fragment' => [['urls' => ['/a/', '/b/#x', '/c/']] + $run],
            'no index' => [array_diff_key($run, ['index' => 1])],
            'an index of fewer posts' => [['index' => array_slice($run['index'], 1)] + $run],
            'an index whose post is another' => [['index' => [['id' => 5] + $run['index'][0], ...array_slice($run['index'], 1)]] + $run],
            'an index whose url is another' => [['index' => [['url' => '/x/'] + $run['index'][0], ...array_slice($run['index'], 1)]] + $run],
            'an index whose title is not text' => [['index' => [['title' => 5] + $run['index'][0], ...array_slice($run['index'], 1)]] + $run],
            'an index whose date is of another shape' => [['index' => [['date' => '2026-11-30T10:00:00'] + $run['index'][0], ...array_slice($run['index'], 1)]] + $run],
            'an index with a key too many' => [['index' => [['x' => 1] + $run['index'][0], ...array_slice($run['index'], 1)]] + $run],
            'a url with a query' => [['urls' => ['/a/', '/b/?x=1', '/c/']] + $run],
            'a url of two slashes' => [['urls' => ['/a/', '//b/', '/c/']] + $run],
            'a url with a space' => [['urls' => ['/a/', "/b c/", '/c/']] + $run],
            'urls but no ids' => [array_diff_key($run, ['ids' => 1])],
        ];
    }

    #[DataProvider('broken_export_runs')]
    public function test_page_for_a_run_whose_posts_are_not_a_list_of_posts_answers_no_file_of_the_export(array $run): void
    {
        foreach (['/search/batch/1.html', '/search/index.json', '/search/more.html', '/search/', '/search/shell/none.html'] as $uri) {
            $this->assertNull(Search_Text::page_for($uri, $run), $uri);
        }
    }

    public function test_search_files_are_the_page_the_index_each_shell_once_each_batch_and_the_button(): void
    {
        $this->assertSame([
            '/search/', '/search/index.json', '/search/shell/none.html', '/search/shell/count-1.html',
            '/search/shell/form-1.html', '/search/batch/1.html', '/search/batch/2.html', '/search/batch/3.html',
            '/search/more.html',
        ], Search_Text::search_files(self::an_export_run()));
        $this->assertSame(['/search/batch/1.html'], array_values(array_filter(
            Search_Text::search_files(self::an_export_run(20)), fn (string $p) => str_contains($p, 'batch'))));
        $this->assertSame(['/search/batch/1.html', '/search/batch/2.html'], array_values(array_filter(
            Search_Text::search_files(self::an_export_run(21)), fn (string $p) => str_contains($p, 'batch'))));
    }

    public function test_search_files_are_each_an_address_export_mode_answers_for_that_run(): void
    {
        $run = self::an_export_run();
        foreach (Search_Text::search_files($run) as $path) {
            $this->assertNotNull(Search_Text::page_for($path, $run), $path);
        }
    }

    public function test_the_date_is_wordpress_s_with_a_t(): void
    {
        $this->assertSame('2026-12-08T09:05:00', Search_Text::date('2026-12-08 09:05:00'));
    }

    public function test_url_of_a_saved_page_is_its_folder_or_its_file_r24(): void
    {
        $this->assertSame('/', Search_Text::url_of('index.html'));
        $this->assertSame('/hello/', Search_Text::url_of('hello/index.html'));
        $this->assertSame('/2026/12/hello/', Search_Text::url_of('2026/12/hello/index.html'));
        // A page saved under its own name (a .html permalink) is at that name.
        $this->assertSame('/2024/note.html', Search_Text::url_of('2024/note.html'));
        $this->assertSame('/hello.html', Search_Text::url_of('hello.html'));
        $this->assertNull(Search_Text::url_of(''));
        $this->assertNull(Search_Text::url_of('/x/index.html'));
        $this->assertNull(Search_Text::url_of('a b/index.html'));
    }

    /** The posts' texts as Search::texts() gives them, for an_export_run()'s ids. */
    private static function posts_of(array $run): array
    {
        $posts = [];
        foreach ($run['ids'] as $i => $id) {
            $posts[] = ['id' => $id, 'url' => $run['urls'][$i], 'title' => "Post $id", 'excerpt' => '',
                'content' => "Words of post $id.", 'date' => sprintf('2026-11-%02d 10:00:00', 30 - intdiv($i, 2))];
        }
        return $posts;
    }

    public function test_index_json_has_exactly_the_keys_r12_names_and_its_posts_in_order_with_their_batch(): void
    {
        $run = self::an_export_run();
        $ix = json_decode(Search_Text::index_json($run, 10, ['about', 'an'], self::posts_of($run)), true, 8, JSON_THROW_ON_ERROR);
        $this->assertSame(['v', 'token', 'numbers', 'thousands', 'table', 'pageSize', 'stopwords', 'posts'], array_keys($ix));
        $this->assertSame(1, $ix['v']);
        $this->assertSame(self::TOKEN, $ix['token']);
        $this->assertSame(['form-1' => 987654321], $ix['numbers']);
        $this->assertSame(',', $ix['thousands']);
        $this->assertSame($run['table'], $ix['table']);
        $this->assertSame(10, $ix['pageSize']);
        $this->assertSame(['about', 'an'], $ix['stopwords']);
        $this->assertSame(range(1000, 956), array_column($ix['posts'], 'id'));
        $this->assertSame(['id', 'url', 'title', 'excerpt', 'content', 'date', 'batch'], array_keys($ix['posts'][0]));
        $this->assertSame(['id' => 1000, 'url' => '/post-1000/', 'title' => 'Post 1000', 'excerpt' => '',
            'content' => 'Words of post 1000.', 'date' => '2026-11-30T10:00:00', 'batch' => 1], $ix['posts'][0]);
        $this->assertSame([1, 1, 2, 2, 2], array_column(array_slice($ix['posts'], 18, 5), 'batch'));
        $this->assertSame([2, 3, 3], array_column(array_slice($ix['posts'], 39, 3), 'batch'));
        $this->assertSame(3, $ix['posts'][44]['batch']);
    }

    public function test_index_json_passes_the_macs_own_check_with_the_exports_pages(): void
    {
        $run = self::an_export_run();
        $json = Search_Text::index_json(['thousands' => "\u{00A0}"] + $run, 10, ['about'], self::posts_of($run));
        $this->assertSame([], offprint_search_index_problems($json, ['/', ...$run['urls']], 50_000_000));
        // And the check does look: a page the export didn't make is found.
        $this->assertNotSame([], offprint_search_index_problems($json, ['/'], 50_000_000));
    }

    public function test_index_json_with_numbers_for_three_forms_and_stopwords_none(): void
    {
        $shells = Search_Text::plural_table(self::languages()['Russian'][0]);
        $run = $shells + self::an_export_run(1);
        $json = Search_Text::index_json($run, 1, [], self::posts_of($run));
        $this->assertStringContainsString('"numbers":{"form-0":987654321,"form-1":987654302,"form-2":987654300}', $json);
        $this->assertStringContainsString('"stopwords":[]', $json);
        $this->assertSame([], offprint_search_index_problems($json, $run['urls'], 50_000_000));
    }

    public function test_index_json_is_valid_utf8_json_whatever_the_posts_hold(): void
    {
        $run = self::an_export_run(1);
        $posts = self::posts_of($run);
        $posts[0]['title'] = "Caf\xE9 \u{2028} </script> \"quoted\" \\ back";
        $posts[0]['content'] = "\xFF\xFEbroken";
        $json = Search_Text::index_json($run, 10, ["\xFF"], $posts);
        $this->assertSame(1, preg_match('//u', $json), 'valid UTF-8');
        $ix = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        $this->assertSame("Caf\u{FFFD} \u{2028} </script> \"quoted\" \\ back", $ix['posts'][0]['title']);
        $this->assertSame("\u{FFFD}\u{FFFD}broken", $ix['posts'][0]['content']);
        // Written plain: no escaped slash, so the addresses read as they are.
        $this->assertStringContainsString('"url":"/post-1000/"', $json);
        $this->assertSame([], offprint_search_index_problems($json, $run['urls'], 50_000_000));
    }

    public function test_index_json_of_no_posts_is_an_empty_list(): void
    {
        $ix = json_decode(Search_Text::index_json(self::an_export_run(0), 10, [], []), true, 8, JSON_THROW_ON_ERROR);
        $this->assertSame([], $ix['posts']);
    }
    // --- texts_answer: what export mode answers for twenty posts' texts (R23) ----------------------------------------

    private static function a_texts_entry(int $id, string $refused = ''): array
    {
        return ['id' => $id, 'date' => '2026-12-01 10:00:00', 'title' => "Post $id", 'excerpt' => '', 'content' => 'Words.', 'refused' => $refused];
    }

    public function test_texts_answer_gives_each_post_in_order(): void
    {
        $json = json_encode(['posts' => [self::a_texts_entry(9), self::a_texts_entry(7, 'a script element')]]);
        $this->assertSame([self::a_texts_entry(9), self::a_texts_entry(7, 'a script element')], Search_Text::texts_answer($json, [9, 8, 7]));
    }

    /** @return array<string, array{0: string}> */
    public static function bad_texts_answers(): array
    {
        $e = self::a_texts_entry(9);
        $one = fn (array $entry) => json_encode(['posts' => [$entry]]);
        return [
            'not JSON' => ['{'],
            'a list' => ['[]'],
            'no posts' => ['{"x":[]}'],
            'a key too many' => [json_encode(['posts' => [], 'x' => 1])],
            'posts not a list' => [json_encode(['posts' => ['a' => $e]])],
            'a post not asked for' => [$one(['id' => 5] + $e)],
            'out of order' => [json_encode(['posts' => [self::a_texts_entry(7), self::a_texts_entry(9)]])],
            'twice' => [json_encode(['posts' => [$e, $e]])],
            'a key missing' => [$one(array_diff_key($e, ['refused' => 1]))],
            'a key too many in a post' => [$one($e + ['x' => 1])],
            'a title not text' => [$one(['title' => 5] + $e)],
            'an id as text' => [$one(['id' => '9'] + $e)],
            'a date of another shape' => [$one(['date' => '2026-12-01T10:00:00'] + $e)],
            'refused words of its own' => [$one(['refused' => "a <b>script</b>\n"] + $e)],
            'refused words too long' => [$one(['refused' => str_repeat('a', 101)] + $e)],
        ];
    }

    #[DataProvider('bad_texts_answers')]
    public function test_texts_answer_that_is_not_one_is_words_saying_so(string $json): void
    {
        $this->assertIsString(Search_Text::texts_answer($json, [9, 8, 7]));
    }

    public function test_texts_answer_refused_words_are_refused_s_own(): void
    {
        foreach (['a script element', 'an attribute named onclick', 'an attribute named xlink:on?x', "markup that can't be read",
            'a javascript: or vbscript: address in href', 'a form that does not send s by GET to /search/'] as $words) {
            $this->assertIsArray(Search_Text::texts_answer(json_encode(['posts' => [self::a_texts_entry(9, $words)]]), [9]), $words);
        }
    }
}
