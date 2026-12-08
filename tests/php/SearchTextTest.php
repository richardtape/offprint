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
        $this->assertSame(['shell' => '', 's' => '', 'found' => 0, 'results' => false], Search_Text::page_for('/search/', self::a_run()));
    }

    public function test_page_for_the_none_shell_is_the_token_finding_nothing(): void
    {
        $this->assertSame(['shell' => 'none', 's' => self::TOKEN, 'found' => 0, 'results' => false],
            Search_Text::page_for('/search/shell/none.html', self::a_run()));
    }

    public function test_page_for_a_form_shell_finds_its_stand_in_number(): void
    {
        $this->assertSame(['shell' => 'form-1', 's' => self::TOKEN, 'found' => 987654321, 'results' => true],
            Search_Text::page_for('/search/shell/form-1.html', self::a_run()));
    }

    public function test_page_for_a_count_shell_finds_its_count(): void
    {
        $this->assertSame(['shell' => 'count-1', 's' => self::TOKEN, 'found' => 1, 'results' => true],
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
}
