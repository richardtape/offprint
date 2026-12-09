<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/html.php';
require_once __DIR__ . '/../../lib/search.php';

/**
 * lib/search.php: the Mac's reading of the search page's versions (the region that differs, the marked results, a
 * probe folder's readability) and of the search index's shape, and what a part the script inserts may not hold. The
 * fixtures are tests/fixtures/search/, whose expected region paths are in expected.json (tests/search-browser.test.js
 * reads the same file). offprint_html_deadline() is called by offprint_search_readable; tearDown lifts its limit again.
 */
final class SearchTest extends TestCase
{
    private const DIR = __DIR__ . '/../fixtures/search';

    protected function tearDown(): void
    {
        // offprint_search_readable() sets a time limit for the process (it ends one that runs too long); PHPUnit's
        // own process must go on
        set_time_limit(0);
    }

    public function testReadableGivesEachFileTheReadersDeadline(): void
    {
        set_time_limit(0);
        $this->assertSame('0', (string) ini_get('max_execution_time'));
        offprint_search_readable(self::DIR . '/block');
        $this->assertGreaterThan(0, (int) ini_get('max_execution_time'));
    }

    private static function expected(): array
    {
        return json_decode((string) file_get_contents(self::DIR . '/expected.json'), true, 16, JSON_THROW_ON_ERROR);
    }

    private static function doc(string $dir, string $file, string $reading = 'plain'): Dom\HTMLDocument
    {
        // as a browser reads the file (a byte order mark is its encoding's, not text), by one that runs no script or by
        // one that does
        $r = offprint_html_readings((string) file_get_contents(self::DIR . "/$dir/$file"));
        return ($r[$reading] ?? $r['plain'])['doc'];
    }

    public static function regions(): iterable
    {
        foreach (self::expected()['regions'] as $dir => $shells) {
            foreach ($shells as $file => $path) {
                foreach (['plain', 'scripting'] as $reading) {
                    yield "$dir $file $reading" => [$dir, $file, $path, $reading];
                }
            }
        }
    }

    #[DataProvider('regions')]
    public function testTheRegionOfEachFixtureAndItsPath(string $dir, string $file, ?array $path, string $reading): void
    {
        $page = self::doc($dir, 'index.html', $reading); // kept: a node of a document that is gone is gone
        $shell = self::doc($dir, $file, $reading);
        $region = offprint_search_region($page, $shell, self::expected()['token']);
        if (null === $path) {
            $this->assertNull($region);
            return;
        }
        $this->assertNotNull($region);
        $this->assertSame($path, $region['path']);
        // the path leads to the same element names in both pages, and the elements returned are on those paths
        $this->assertSame($region['page']->localName, $region['shell']->localName);
        $this->assertSame(self::walk($page->body, $path), $region['page']);
        $this->assertSame(self::walk($shell->body, $path), $region['shell']);
        $this->assertSame($shell->body, self::top($region['shell'], $path));
    }

    public static function slotFixtures(): iterable
    {
        foreach (self::expected()['slots'] as $dir => $shells) {
            foreach ($shells as $file => $slots) {
                foreach (['plain', 'scripting'] as $reading) {
                    yield "$dir $file $reading" => [$dir, $file, $slots, $reading];
                }
            }
        }
    }

    /** The token slots outside the region (expected.json's, which tests/search-browser.test.js reads too), in both readings. */
    #[DataProvider('slotFixtures')]
    public function testTheSlotsOfEachFixtureOutsideTheRegion(string $dir, string $file, array $want, string $reading): void
    {
        $slots = null;
        offprint_search_region(self::doc($dir, 'index.html', $reading), self::doc($dir, $file, $reading), self::expected()['token'], $slots);
        $this->assertSame($want, array_map(static fn (array $s): array => [$s['path'], $s['name']], $slots));
    }

    private static function walk(Dom\Element $el, array $path): Dom\Element
    {
        foreach ($path as $i) {
            $k = -1;
            foreach ($el->childNodes as $c) {
                if ($c instanceof Dom\Element && ++$k === $i) {
                    $el = $c;
                    break;
                }
            }
        }
        return $el;
    }

    private static function top(Dom\Element $el, array $path): Dom\Element
    {
        foreach ($path as $_) {
            $el = $el->parentElement;
        }
        return $el;
    }

    public function testTheRegionIsTheCommonAncestorOfTwoFarApartDifferences(): void
    {
        // the heading and the list differ in two subtrees of one element: that element is the region, not a list
        $page = self::doc('two-diffs', 'index.html');
        $shell = self::doc('two-diffs', 'shell/form-1.html');
        $region = offprint_search_region($page, $shell);
        $this->assertSame('div', $region['shell']->localName);
        $this->assertSame('content', $region['shell']->getAttribute('class'));
    }

    public function testTheBodyAndHtmlAttributesAndTheHeadAreIgnored(): void
    {
        $a = offprint_html_parse('<!doctype html><html lang="en"><head><title>A</title></head><body class="x"><main><p>a</p></main></body></html>');
        $b = offprint_html_parse('<!doctype html><html lang="fr"><head><title>B</title></head><body class="y" id="z"><main><p>a</p></main></body></html>');
        $this->assertNull(offprint_search_region($a, $b));
    }

    public function testAnAttributeOrderDoesNotMakeADifference(): void
    {
        $a = offprint_html_parse('<body><main><a href="/x/" class="c">t</a></main></body>');
        $b = offprint_html_parse('<body><main><a class="c" href="/x/">t</a></main></body>');
        $this->assertNull(offprint_search_region($a, $b));
    }

    public function testADifferentAttributeOnTheDescendedElementMakesItTheRegion(): void
    {
        // a pair that differs in its own attributes can't be descended into: the element above it is the region
        $a = offprint_html_parse('<body><div id="p"><main class="a"><p>1</p></main></div></body>');
        $b = offprint_html_parse('<body><div id="p"><main class="b"><p>1</p></main></div></body>');
        $region = offprint_search_region($a, $b);
        $this->assertSame([0], $region['path']);
        $this->assertSame('div', $region['shell']->localName);
    }

    /**
     * Token slots: value, placeholder, title, alt and aria-label (of no namespace), empty or absent on the page and exactly
     * the stand-in words on the shell, are no difference (the script puts the words there in the live page); any other
     * attribute that differs still is.
     */
    public static function slotCases(): iterable
    {
        $t = 'abcdef0123456789abcdef01';
        // a footer's search box beside the region: the region is the main, the box a slot outside it
        yield 'a box beside the region' => ['<div id="w"><main><p>a</p></main><footer><input name="s" value=""></footer></div>',
            "<div id=\"w\"><main><p>b</p></main><footer><input name=\"s\" value=\"$t\"></footer></div>", [0, 0, 0], [[[0, 1, 0], 'value']]];
        yield 'each of the five, empty or absent' => ['<div><main>a</main><input value="" placeholder=""><img alt="" src="/i.png"><a href="/">x</a><b aria-label="">y</b></div>',
            "<div><main>b</main><input value=\"$t\" placeholder=\"$t\"><img alt=\"$t\" src=\"/i.png\"><a href=\"/\" title=\"$t\">x</a><b aria-label=\"$t\">y</b></div>",
            [0, 0], [[[0, 1], 'placeholder'], [[0, 1], 'value'], [[0, 2], 'alt'], [[0, 3], 'title'], [[0, 4], 'aria-label']]];
        // a slot on an element the region is in (descended into): outside the region, which is swapped whole
        yield 'a slot on the region\'s parent' => ['<div title=""><main>a</main><p>b</p></div>', "<div title=\"$t\"><main>c</main><p>b</p></div>", [0, 0], [[[0], 'title']]];
        // inside the region (two of its children differ), a slot is the region's own: none is listed
        yield 'a slot inside the region' => ['<main><input value=""><p>a</p><p>b</p></main>', "<main><input value=\"$t\"><p>c</p><p>d</p></main>", [0], []];
        // nothing but slots differs: no region, the slots all listed
        yield 'only slots differ' => ['<form><input value=""></form><main>x</main>', "<form><input value=\"$t\"></form><main>x</main>", null, [[[0, 0], 'value']]];
        // not a slot: another attribute; a value the page doesn't leave empty; more than the words; another's namespace
        yield 'another attribute' => ['<div><main>a</main><input data-q=""></div>', "<div><main>b</main><input data-q=\"$t\"></div>", [0], []];
        yield 'a value the page has' => ['<div><main>a</main><input value="x"></div>', "<div><main>b</main><input value=\"$t\"></div>", [0], []];
        yield 'more than the words' => ['<div><main>a</main><input value=""></div>', "<div><main>b</main><input value=\"$t!\"></div>", [0], []];
        yield 'the words in other letters' => ['<div><main>a</main><input value=""></div>', '<div><main>b</main><input value="' . strtoupper($t) . '"></div>', [0], []];
        yield 'a title of the xlink namespace' => ['<div><main>a</main><svg><a xlink:title=""></a></svg></div>', "<div><main>b</main><svg><a xlink:title=\"$t\"></a></svg></div>", [0], []];
        yield 'the page has the words, the shell none' => ["<div><main>a</main><input value=\"$t\"></div>", '<div><main>b</main><input value=""></div>', [0], []];
        yield 'the shell has it, the page has another attribute' => ['<div><main>a</main><input data-x=""></div>', "<div><main>b</main><input value=\"$t\"></div>", [0], []];
    }

    #[DataProvider('slotCases')]
    public function testATokenSlotIsNoDifferenceAndIsListed(string $page, string $shell, ?array $path, array $slots): void
    {
        $got = null;
        $region = offprint_search_region(offprint_html_parse("<body>$page</body>"), offprint_html_parse("<body>$shell</body>"), 'abcdef0123456789abcdef01', $got);
        $this->assertSame($path, null === $region ? null : $region['path']);
        $this->assertSame($slots, array_map(static fn (array $s): array => [$s['path'], $s['name']], $got));
    }

    /**
     * Numbered ids: id, for, aria-labelledby, aria-describedby and aria-controls (of no namespace), non-empty on both,
     * that differ only in a trailing run of digits after the same prefix (a list's, token by token, as many tokens) are
     * no difference: WordPress numbers them with one counter for the request (wp_unique_id()), which a results page
     * reaches further on. Nothing is listed or filled for them: the live page keeps its own pair.
     */
    public static function numberedCases(): iterable
    {
        $box = static fn (string $for, string $id): string => "<div><main>%s</main><footer><label for=\"$for\">S</label><input id=\"$id\"></footer></div>";
        $pair = static fn (string $page, string $shell): array => [sprintf($page, 'a'), sprintf($shell, 'b')];
        yield 'a numbered id and for beside the region' => [...$pair($box('in-1', 'in-1'), $box('in-3', 'in-3')), [0, 0]];
        yield 'more digits' => [...$pair($box('in-9', 'in-9'), $box('in-10', 'in-10')), [0, 0]];
        yield 'all digits' => [...$pair($box('1', '1'), $box('23', '23')), [0, 0]];
        yield 'a list, token by token' => ['<div><main>a</main><p aria-labelledby="t-1 x u-2" aria-controls="m-4">x</p></div>',
            '<div><main>b</main><p aria-labelledby="t-3 x u-5" aria-controls="m-12">x</p></div>', [0, 0]];
        yield 'aria-describedby' => ['<div><main>a</main><input aria-describedby="h-1"></div>', '<div><main>b</main><input aria-describedby="h-2"></div>', [0, 0]];
        // and a difference, as ever
        yield 'another prefix' => [...$pair($box('in-1', 'in-1'), $box('field-3', 'field-3')), [0]];
        yield 'a tail that is not digits' => [...$pair($box('in-1', 'in-1'), $box('in-1b', 'in-1b')), [0]];
        yield 'no digits on the page' => [...$pair($box('in-', 'in-'), $box('in-3', 'in-3')), [0]];
        yield 'empty on the page' => [...$pair($box('', ''), $box('3', '3')), [0]];
        yield 'a list of another length' => ['<div><main>a</main><p aria-labelledby="t-1 u-2">x</p></div>', '<div><main>b</main><p aria-labelledby="t-3">x</p></div>', [0]];
        yield 'a list token with another prefix' => ['<div><main>a</main><p aria-labelledby="t-1 u-2">x</p></div>', '<div><main>b</main><p aria-labelledby="t-3 v-2">x</p></div>', [0]];
        yield 'another attribute' => ['<div><main>a</main><p data-id="t-1">x</p></div>', '<div><main>b</main><p data-id="t-2">x</p></div>', [0]];
        yield 'name, which is not an id' => ['<div><main>a</main><input name="t-1"></div>', '<div><main>b</main><input name="t-2"></div>', [0]];
        yield 'an id the page lacks' => ['<div><main>a</main><p>x</p></div>', '<div><main>b</main><p id="t-2">x</p></div>', [0]];
        yield 'an id of the xlink namespace' => ['<div><main>a</main><svg><a xlink:title="t-1"></a></svg></div>', '<div><main>b</main><svg><a xlink:title="t-2"></a></svg></div>', [0]];
    }

    #[DataProvider('numberedCases')]
    public function testANumberedIdIsNoDifferenceAndNothingIsListed(string $page, string $shell, array $path): void
    {
        $slots = null;
        $region = offprint_search_region(offprint_html_parse("<body>$page</body>"), offprint_html_parse("<body>$shell</body>"), 'abcdef0123456789abcdef01', $slots);
        $this->assertSame($path, $region['path']);
        $this->assertSame([], $slots);
    }

    public function testWithNoWordsThereIsNoSlot(): void
    {
        // the rule needs the stand-in words: with none, an attribute that differs is a difference, as ever
        $page = offprint_html_parse('<body><div><main>a</main><input value=""></div></body>');
        $shell = offprint_html_parse('<body><div><main>b</main><input value=""></div></body>');
        $slots = null;
        $this->assertSame([0, 0], offprint_search_region($page, $shell, '', $slots)['path']);
        $this->assertSame([], $slots);
        $this->assertSame([0], offprint_search_region($page, offprint_html_parse('<body><div><main>b</main><input value="x"></div></body>'), '', $slots)['path']);
    }

    public function testAThemeWhoseSearchBoxOutsideTheResultsHoldsTheWordsIsReadByItsNarrowRegion(): void
    {
        // the probe's reading of a folder whose header box holds the words: readable, the region the main
        $this->assertSame(['on' => true, 'why' => ''], offprint_search_readable(self::DIR . '/slot-outside'));
    }

    public function testADifferentElementNameMakesTheParentTheRegion(): void
    {
        $a = offprint_html_parse('<body><div><p>1</p></div></body>');
        $b = offprint_html_parse('<body><div><ul><li>1</li></ul></div></body>');
        $region = offprint_search_region($a, $b);
        $this->assertSame([0], $region['path']);
        $this->assertSame('div', $region['shell']->localName);
    }

    public function testATextDifferenceAloneMakesTheElementHoldingTheTextTheRegion(): void
    {
        $a = offprint_html_parse('<body><div><p>one</p></div></body>');
        $b = offprint_html_parse('<body><div><p>two</p></div></body>');
        $this->assertSame([0, 0], offprint_search_region($a, $b)['path']);
    }

    public function testACommentDifferenceCounts(): void
    {
        $a = offprint_html_parse('<body><div><!-- a --><p>x</p></div></body>');
        $b = offprint_html_parse('<body><div><!-- b --><p>x</p></div></body>');
        $this->assertSame([0], offprint_search_region($a, $b)['path']);
    }

    public function testElementIndexesCountElementsOnly(): void
    {
        $a = offprint_html_parse('<body>text<i>1</i> more <b>2</b></body>');
        $b = offprint_html_parse('<body>text<i>1</i> more <b>3</b></body>');
        $this->assertSame([1], offprint_search_region($a, $b)['path']);
    }

    public function testAnotherNodeCountAtTheTopMakesTheBodyTheRegion(): void
    {
        $a = offprint_html_parse('<body><p>1</p></body>');
        $b = offprint_html_parse('<body><p>1</p><p>2</p></body>');
        $this->assertSame([], offprint_search_region($a, $b)['path']);
    }

    public function testADeeplyNestedPageIsWalkedWithoutRecursion(): void
    {
        $deep = str_repeat('<div>', 3000) . 'a' . str_repeat('</div>', 3000);
        $a = offprint_html_parse("<body>$deep</body>");
        $b = offprint_html_parse('<body>' . str_replace('a', 'b', $deep) . '</body>');
        $this->assertCount(3000, offprint_search_region($a, $b)['path']);
    }

    public function testMarkedResults(): void
    {
        $doc = self::doc('block', 'shell/form-1.html');
        $marked = offprint_search_marked($doc->body, 'offprint-search-result');
        $this->assertSame([12, 7], array_keys($marked));
        $this->assertSame('li', $marked[12]->localName);
        $this->assertSame([], offprint_search_marked(self::doc('block', 'index.html')->body, 'offprint-search-result'));
    }

    public function testAMarkNeedsBothClassesAndAWholeIdWithNoLeadingZero(): void
    {
        $doc = offprint_html_parse('<body>'
            . '<p class="m m-1">a</p><p class="m">b</p><p class="m-2">c</p><p class="m m-03">d</p><p class="m m-0">e</p>'
            . '<p class="m m-4x">f</p><p class="m-5 m">g</p><p class="x M m-6">h</p><p class="m  m-7">i</p></body>');
        $this->assertSame([1, 5, 7], array_keys(offprint_search_marked($doc->body, 'm')));
    }

    public function testElementsMarkedWithoutAUsableIdAreCounted(): void
    {
        $doc = offprint_html_parse('<body><p class="m m-1">a</p><p class="m">b</p><p class="m m-1">c</p></body>');
        $found = offprint_search_mark_elements($doc->body, 'm');
        $this->assertSame([1, null, 1], array_column($found, 'id'));
    }

    public static function readable(): iterable
    {
        foreach (self::expected()['readable'] as $dir => $on) {
            yield $dir => [$dir, $on];
        }
    }

    #[DataProvider('readable')]
    public function testEachFixtureFolderIsReadableOrNot(string $dir, bool $on): void
    {
        $r = offprint_search_readable(self::DIR . "/$dir");
        $this->assertSame($on, $r['on'], $r['why']);
        $this->assertSame($on, '' === $r['why']);
    }

    public static function reasons(): iterable
    {
        yield 'no mark' => ['no-mark', 'shows no result marked as one'];
        yield 'marks apart' => ['marks-apart', 'in two places'];
        yield 'mark beside the region' => ['mark-beside-region', 'in two places'];
        yield 'none with a mark' => ['none-with-mark', 'nothing found'];
        yield 'empty with a mark' => ['empty-with-mark', 'empty search page'];
        yield 'token in body' => ['token-in-body', 'attribute of the page\'s body or html'];
        yield 'results identical' => ['results-identical', 'the same as the empty one'];
        yield 'mark on the body only' => ['marked-body', 'outside the part of the page that changes'];
        yield 'token in html' => ['token-in-html', 'attribute of the page\'s body or html'];
        yield 'ESC' => ['esc', 'NUL or ESC'];
        yield 'frameset' => ['frameset', 'no body'];
        yield 'noscript in the head' => ['head-noscript', 'read differently'];
        yield 'mark without id' => ['mark-no-id', 'mark'];
        yield 'duplicate id' => ['mark-duplicate-id', 'mark'];
        yield 'probe key' => ['probe-missing-key', 'probe'];
        yield 'probe table' => ['probe-short-table', 'probe'];
        yield 'probe json' => ['probe-not-json', 'probe'];
        yield 'shell missing' => ['shell-missing', 'count-1'];
        yield 'page with NUL' => ['page-nul', 'NUL'];
        yield 'no empty page' => ['index-missing', 'index.html'];
    }

    #[DataProvider('reasons')]
    public function testTheReasonNamesWhatCouldNotBeRead(string $dir, string $words): void
    {
        $r = offprint_search_readable(self::DIR . "/$dir");
        $this->assertFalse($r['on']);
        $this->assertStringContainsString($words, $r['why']);
        $this->assertStringNotContainsString('abcdef0123456789abcdef01', $r['why']);
    }

    public function testAFolderThatIsNotThereIsUnreadable(): void
    {
        $r = offprint_search_readable(self::DIR . '/nope');
        $this->assertFalse($r['on']);
        $this->assertStringContainsString('probe', $r['why']);
    }

    public function testASymlinkedFileIsNotFollowed(): void
    {
        // the folder is one WordPress can write: a link to a file elsewhere is not read
        $tmp = sys_get_temp_dir() . '/offprint-search-' . bin2hex(random_bytes(4));
        mkdir($tmp);
        try {
            foreach (['probe.json', 'index.html'] as $f) {
                copy(self::DIR . "/block/$f", "$tmp/$f");
            }
            mkdir("$tmp/shell");
            foreach (glob(self::DIR . '/block/shell/*.html') as $f) {
                copy($f, "$tmp/shell/" . basename($f));
            }
            $this->assertTrue(offprint_search_readable($tmp)['on']);
            unlink("$tmp/shell/none.html");
            symlink(self::DIR . '/block/shell/none.html', "$tmp/shell/none.html");
            $r = offprint_search_readable($tmp);
            $this->assertFalse($r['on']);
            $this->assertStringContainsString('none', $r['why']);
        } finally {
            exec('rm -rf ' . escapeshellarg($tmp));
        }
    }

    public function testALinkedShellFolderIsNotFollowed(): void
    {
        $tmp = sys_get_temp_dir() . '/offprint-search-' . bin2hex(random_bytes(4));
        mkdir($tmp);
        try {
            foreach (['probe.json', 'index.html'] as $f) {
                copy(self::DIR . "/block/$f", "$tmp/$f");
            }
            symlink(realpath(self::DIR . '/block/shell'), "$tmp/shell");
            $r = offprint_search_readable($tmp);
            $this->assertFalse($r['on']);
            $this->assertStringContainsString('shell folder', $r['why']);
        } finally {
            exec('rm -rf ' . escapeshellarg($tmp));
        }
    }

    public function testAFileOverTheSizeCapIsNotRead(): void
    {
        $tmp = sys_get_temp_dir() . '/offprint-search-' . bin2hex(random_bytes(4));
        mkdir($tmp);
        try {
            copy(self::DIR . '/block/probe.json', "$tmp/probe.json");
            file_put_contents("$tmp/probe.json", str_repeat(' ', OFFPRINT_SEARCH_MAX_FILE + 1), FILE_APPEND);
            $r = offprint_search_readable($tmp);
            $this->assertFalse($r['on']);
            $this->assertStringContainsString('too large', $r['why']);
        } finally {
            exec('rm -rf ' . escapeshellarg($tmp));
        }
    }

    // ---- the index ----

    private static function index(): array
    {
        $table = array_merge(['none', 'count-1'], array_fill(0, 198, 'form-1'));
        $posts = [];
        for ($i = 0; $i < 45; $i++) {
            $posts[] = array('id' => 100 + $i, 'url' => '/p' . $i . '/', 'title' => 'T', 'excerpt' => 'E', 'content' => 'C',
                'date' => '2026-11-0' . (1 + $i % 9) . 'T10:20:30', 'batch' => intdiv($i, 20) + 1);
        }
        return array('v' => 1, 'token' => 'abcdef0123456789abcdef01', 'numbers' => array('form-1' => 987654321),
            'thousands' => ',', 'table' => $table, 'pageSize' => 20, 'stopwords' => array('the', 'of'), 'posts' => $posts);
    }

    private static function exported(): array
    {
        $e = array('/', '/about/');
        for ($i = 0; $i < 45; $i++) {
            $e[] = "/p$i/";
        }
        return $e;
    }

    private static function problems(array $index, int $max = 1000000): array
    {
        return offprint_search_index_problems(json_encode($index), self::exported(), $max);
    }

    public function testAWholeIndexHasNoProblem(): void
    {
        $this->assertSame([], self::problems(self::index()));
    }

    public function testAnIndexWithNoPostsIsWhole(): void
    {
        $i = self::index();
        $i['posts'] = [];
        $this->assertSame([], self::problems($i));
    }

    /** @param callable(array): array $mutate */
    #[DataProvider('broken')]
    public function testEachBrokenIndexIsNamed(callable $mutate, string $words): void
    {
        $problems = self::problems($mutate(self::index()));
        $this->assertNotSame([], $problems);
        $this->assertStringContainsString($words, implode("\n", $problems));
    }

    public static function broken(): iterable
    {
        yield 'a missing key' => [function ($i) { unset($i['stopwords']); return $i; }, 'stopwords'];
        yield 'an extra key' => [function ($i) { $i['forms'] = 1; return $i; }, 'key'];
        yield 'the old number key' => [function ($i) { $i['number'] = 5; return $i; }, 'key'];
        yield 'version 2' => [function ($i) { $i['v'] = 2; return $i; }, 'v'];
        yield 'a token of the wrong shape' => [function ($i) { $i['token'] = 'ABC'; return $i; }, 'token'];
        yield 'a string for pageSize' => [function ($i) { $i['pageSize'] = '20'; return $i; }, 'pageSize'];
        yield 'pageSize 0' => [function ($i) { $i['pageSize'] = 0; return $i; }, 'pageSize'];
        yield 'thousands not a string' => [function ($i) { $i['thousands'] = 1; return $i; }, 'thousands'];
        yield 'thousands too long' => [function ($i) { $i['thousands'] = str_repeat('x', 9); return $i; }, 'thousands'];
        yield 'stopwords not strings' => [function ($i) { $i['stopwords'] = array('a', 1); return $i; }, 'stopwords'];
        yield 'a table of 199' => [function ($i) { array_pop($i['table']); return $i; }, '200'];
        yield 'a table of 201' => [function ($i) { $i['table'][] = 'form-1'; return $i; }, '200'];
        yield 'table[0] not none' => [function ($i) { $i['table'][0] = 'form-1'; return $i; }, 'table'];
        yield 'none after 0' => [function ($i) { $i['table'][5] = 'none'; return $i; }, 'table'];
        yield 'count-N at the wrong place' => [function ($i) { $i['table'][5] = 'count-1'; return $i; }, 'table'];
        yield 'count-100' => [function ($i) { $i['table'][100] = 'count-100'; return $i; }, 'table'];
        yield 'a name that is no shell' => [function ($i) { $i['table'][7] = '../x'; return $i; }, 'table'];
        yield 'a table entry not a string' => [function ($i) { $i['table'][7] = 5; return $i; }, 'table'];
        yield 'a form in the table without a number' => [function ($i) { $i['table'][7] = 'form-2'; return $i; }, 'numbers'];
        yield 'a number that no table entry uses' => [function ($i) { $i['numbers']['form-3'] = 987654300; return $i; }, 'numbers'];
        yield 'a number out of range' => [function ($i) { $i['numbers']['form-1'] = 5; return $i; }, 'numbers'];
        yield 'a number not an int' => [function ($i) { $i['numbers']['form-1'] = '987654321'; return $i; }, 'numbers'];
        yield 'a numbers key of the wrong shape' => [function ($i) { $i['numbers']['form-01'] = 987654300; return $i; }, 'numbers'];
        yield 'posts not a list' => [function ($i) { $i['posts'] = array('a' => $i['posts'][0]); return $i; }, 'posts'];
        yield 'a post with a missing key' => [function ($i) { unset($i['posts'][3]['excerpt']); return $i; }, 'post 4'];
        yield 'a post with an extra key' => [function ($i) { $i['posts'][3]['x'] = 1; return $i; }, 'post 4'];
        yield 'a string id' => [function ($i) { $i['posts'][3]['id'] = '5'; return $i; }, 'post 4'];
        yield 'id 0' => [function ($i) { $i['posts'][3]['id'] = 0; return $i; }, 'post 4'];
        yield 'a duplicate id' => [function ($i) { $i['posts'][9]['id'] = 100; return $i; }, 'twice'];
        yield 'a url not exported' => [function ($i) { $i['posts'][3]['url'] = '/nope/'; return $i; }, 'exported'];
        yield 'a url without a leading slash' => [function ($i) { $i['posts'][3]['url'] = 'p3/'; return $i; }, 'url'];
        yield 'a url with no closing slash that is no page exported' => [function ($i) { $i['posts'][3]['url'] = '/p3'; return $i; }, 'exported'];
        yield 'a url with a query' => [function ($i) { $i['posts'][3]['url'] = '/p3/?x=1'; return $i; }, 'url'];
        yield 'a url with a fragment' => [function ($i) { $i['posts'][3]['url'] = '/p3/#x'; return $i; }, 'url'];
        yield 'a url with a space' => [function ($i) { $i['posts'][3]['url'] = '/p 3/'; return $i; }, 'url'];
        yield 'a protocol-relative url' => [function ($i) { $i['posts'][3]['url'] = '//example.com/'; return $i; }, 'url'];
        yield 'a title that is not text' => [function ($i) { $i['posts'][3]['title'] = array(); return $i; }, 'post 4'];
        yield 'a date of another shape' => [function ($i) { $i['posts'][3]['date'] = '2026-11-01'; return $i; }, 'date'];
        yield 'a date that is not one' => [function ($i) { $i['posts'][3]['date'] = '2026-13-45T10:20:30'; return $i; }, 'date'];
        yield 'a batch that is not the position' => [function ($i) { $i['posts'][3]['batch'] = 2; return $i; }, 'batch'];
        yield 'a batch of 0' => [function ($i) { $i['posts'][0]['batch'] = 0; return $i; }, 'batch'];
        yield 'a batch as a string' => [function ($i) { $i['posts'][0]['batch'] = '1'; return $i; }, 'batch'];
    }

    public function testAPostSavedAsAFileIsAPageItsUrlNamesR24(): void
    {
        $i = self::index();
        $i['posts'][3]['url'] = '/2024/note.html';
        $json = json_encode($i);
        $this->assertSame([], offprint_search_index_problems($json, [...self::exported(), '/2024/note.html'], 1000000));
        $this->assertNotSame([], offprint_search_index_problems($json, self::exported(), 1000000));
    }

    public function testTheBatchOfThe21stPostIs2(): void
    {
        $i = self::index();
        $this->assertSame(1, $i['posts'][19]['batch']);
        $this->assertSame(2, $i['posts'][20]['batch']);
        $this->assertSame([], self::problems($i));
    }

    public function testAnIndexOverTheSizeIsRefusedWithoutBeingRead(): void
    {
        $json = json_encode(self::index());
        $problems = offprint_search_index_problems($json, self::exported(), strlen($json) - 1);
        $this->assertCount(1, $problems);
        $this->assertStringContainsString('bytes', $problems[0]);
    }

    public function testAnIndexThatIsNotJsonOrNotAnObject(): void
    {
        foreach (array('', '{nope', '[]', '5', 'null', '"x"', '[1,2]') as $json) {
            $p = offprint_search_index_problems($json, self::exported(), 1000);
            $this->assertCount(1, $p, $json);
            $this->assertStringContainsString('JSON object', $p[0]);
        }
    }

    public function testAnIndexNestedTooDeepIsNotAnObjectEither(): void
    {
        $json = str_repeat('{"a":', 200) . '1' . str_repeat('}', 200);
        $this->assertStringContainsString('JSON object', offprint_search_index_problems($json, self::exported(), 100000)[0]);
    }

    public function testTheProblemsAreFewAndNeverQuoteTheIndexsText(): void
    {
        $i = self::index();
        foreach ($i['posts'] as $k => $_) {
            $i['posts'][$k]['url'] = '/secret-' . $k . '/';
            $i['posts'][$k]['title'] = array();
        }
        $i['mystery-key'] = 1;
        $p = self::problems($i);
        $this->assertLessThanOrEqual(OFFPRINT_SEARCH_MAX_PROBLEMS + 1, count($p));
        $all = implode("\n", $p);
        $this->assertStringNotContainsString('secret-', $all);
        $this->assertStringNotContainsString('mystery-key', $all);
    }

    // ---- what the script inserts ----

    private static function inserted(string $html): array
    {
        $doc = offprint_html_parse('<!doctype html><body><div id="r">' . $html . '</div></body>');
        return offprint_search_inserted_problems($doc->getElementById('r'));
    }

    public function testAPlainPartHasNoProblem(): void
    {
        $this->assertSame([], self::inserted('<ul><li class="a"><a href="/p/" title="x">T</a><img src="/i.png" alt=""></li></ul><p>on the on</p>'));
        $this->assertSame([], self::inserted('<form role="search" method="get" action="/search/"><input type="search" name="s"><button>Go</button></form>'));
        $this->assertSame([], self::inserted('<form action="/search/"><input name="s"></form>'));
        $this->assertSame([], self::inserted('<FORM METHOD="GET" ACTION=" /search/ "><input name="s"></FORM>'));
    }

    public static function insertedBad(): iterable
    {
        yield 'template' => ['<template><script>x()</script><img src=x onerror=y()></template>', 'template'];
        yield 'svg set href' => ['<svg><a><set attributeName="href" to="/x/"/></a></svg>', 'set'];
        yield 'svg animate xlink:href' => ['<svg><a><animate attributeName="xlink:href" values="/a/;/b/"/></a></svg>', 'animate'];
        yield 'svg animate javascript values' => ['<svg><a><animate attributeName="x" values="1;javascript:x()"/></a></svg>', 'animate'];
        yield 'svg animateMotion to javascript' => ['<svg><animateMotion to="vbscript:x"/></svg>', 'animatemotion'];
        yield 'svg animateTransform href' => ['<svg><animateTransform attributeName="HREF" to="/x/"/></svg>', 'animatetransform'];
        yield 'script' => ['<script>1</script>', 'script'];
        yield 'script in svg' => ['<svg><script>1</script></svg>', 'script'];
        yield 'script with src' => ['<script src="/a.js"></script>', 'script'];
        yield 'onclick' => ['<p onclick="x()">a</p>', 'onclick'];
        yield 'ONERROR' => ['<img src="/a.png" ONERROR="x()">', 'onerror'];
        yield 'onload on svg' => ['<svg onload="x()"></svg>', 'onload'];
        yield 'an on attribute of any name' => ['<p onfoo="x">a</p>', 'onfoo'];
        yield 'iframe' => ['<iframe src="/a/"></iframe>', 'iframe'];
        // a frame element can't be made by parsing a part into a body (the parser drops it); it is refused all the same
        // for a tree made another way, and tested below on one built by createElement
        yield 'object' => ['<object data="/a"></object>', 'object'];
        yield 'embed' => ['<embed src="/a">', 'embed'];
        yield 'base' => ['<base href="https://example.com/">', 'base'];
        yield 'meta refresh' => ['<meta http-equiv="refresh" content="0;url=/x/">', 'meta'];
        // a browser processes a meta naming a referrer policy wherever it is inserted: the page's address holds the words
        yield 'meta referrer' => ['<meta name="referrer" content="unsafe-url">', 'meta'];
        yield 'meta charset' => ['<meta charset="utf-8">', 'meta'];
        // microdata's meta holds itemprop and content and nothing else: one with a name too is a name's, and processed
        yield 'meta itemprop with a name' => ['<meta itemprop="name" name="referrer" content="unsafe-url">', 'meta'];
        yield 'meta itemprop with http-equiv' => ['<meta itemprop="x" http-equiv="refresh" content="0;url=/x/">', 'meta'];
        yield 'meta itemprop with charset' => ['<meta itemprop="x" charset="utf-8">', 'meta'];
        yield 'meta itemprop with another attribute' => ['<meta itemprop="x" content="y" media="all">', 'meta'];
        yield 'meta with content only' => ['<meta content="x">', 'meta'];
        yield 'meta with nothing' => ['<meta>', 'meta'];
        yield 'referrerpolicy on a link' => ['<a href="https://example.com/" referrerpolicy="unsafe-url">a</a>', 'referrerpolicy'];
        yield 'REFERRERPOLICY on an image' => ['<img src="https://example.com/i.png" REFERRERPOLICY="unsafe-url">', 'referrerpolicy'];
        yield 'form post' => ['<form method="post" action="/search/"><input name="s"></form>', 'form'];
        yield 'form dialog' => ['<form method="dialog" action="/search/"><input name="s"></form>', 'form'];
        yield 'form elsewhere' => ['<form action="/other/"><input name="s"></form>', 'form'];
        yield 'form to another site' => ['<form action="https://example.com/search/"><input name="s"></form>', 'form'];
        yield 'form with no action' => ['<form><input name="s"></form>', 'form'];
        yield 'form with no s' => ['<form action="/search/"><input name="q"></form>', 'form'];
        yield 'form in svg' => ['<svg><foreignObject><form action="/other/"></form></foreignObject></svg>', 'form'];
        yield 'formaction' => ['<form action="/search/"><input name="s"><button formaction="/x/">a</button></form>', 'formaction'];
        yield 'javascript href' => ['<a href="javascript:x()">a</a>', 'href'];
        yield 'JaVaScRiPt href' => ['<a href="JaVaScRiPt:x()">a</a>', 'href'];
        yield 'spaced javascript' => ['<a href="  java&#9;script:x()">a</a>', 'href'];
        yield 'newline javascript' => ['<a href="java&#10;script:x()">a</a>', 'href'];
        yield 'control char before' => ['<a href="&#1;javascript:x()">a</a>', 'href'];
        yield 'vbscript src' => ['<img src="vbscript:x">', 'src'];
        yield 'javascript action' => ['<form action="javascript:x()"></form>', 'action'];
        yield 'javascript xlink' => ['<svg><a xlink:href="javascript:x()"></a></svg>', 'href'];
        yield 'javascript formaction' => ['<button formaction="javascript:x()">a</button>', 'formaction'];
    }

    #[DataProvider('insertedBad')]
    public function testEachInsertedProblemIsNamed(string $html, string $word): void
    {
        $p = self::inserted($html);
        $this->assertNotSame([], $p, $html);
        $this->assertStringContainsString($word, strtolower(implode("\n", $p)));
    }

    public function testAFrameMadeByHandIsRefused(): void
    {
        $doc = offprint_html_parse('<!doctype html><body><div id="r"></div></body>');
        $root = $doc->getElementById('r');
        $root->appendChild($doc->createElement('frame'));
        $this->assertSame(array('a frame element'), offprint_search_inserted_problems($root));
    }

    public function testAMicrodataMetaOfItempropAndContentAloneIsNotAProblem(): void
    {
        // what a recipe or review plugin, or a classic theme's schema, prints: the browser processes no such meta
        $this->assertSame([], self::inserted('<div itemscope><meta itemprop="ratingValue" content="4"><meta content="2026-12-01" itemprop="datePublished"></div>'));
        $this->assertSame([], self::inserted('<META ITEMPROP="name" CONTENT="x">'));
        $this->assertSame([], self::inserted('<meta itemprop="name">'));
    }

    public function testAMetaWhoseItempropIsOfANamespaceIsAProblem(): void
    {
        $doc = offprint_html_parse('<!doctype html><body><div id="r"></div></body>');
        $root = $doc->getElementById('r');
        $meta = $doc->createElement('meta');
        $meta->setAttributeNS('urn:example', 'x:itemprop', 'name');
        $root->appendChild($meta);
        $this->assertSame(array('a meta element'), offprint_search_inserted_problems($root));
    }

    public function testAnAnimationOfSomethingElseIsNotAProblem(): void
    {
        $this->assertSame([], self::inserted('<svg><circle><animate attributeName="r" values="1;2"/></circle></svg>'));
    }

    public function testASafeLookingUrlIsNotAProblem(): void
    {
        $this->assertSame([], self::inserted('<a href="/javascript:x/">a</a><a href="https://example.com/?javascript:1">b</a><a href="#javascript:x">c</a>'));
    }

    public function testTheRootItselfIsChecked(): void
    {
        $doc = offprint_html_parse('<!doctype html><body><script>1</script></body>');
        $this->assertNotSame([], offprint_search_inserted_problems($doc->getElementsByTagName('script')[0]));
    }

    public function testAProblemNeverQuotesTheText(): void
    {
        $p = self::inserted('<p onclick="SECRET-WORDS()">SECRET TEXT</p><script>SECRET CODE</script><a href="javascript:SECRET">x</a>');
        $this->assertNotSame([], $p);
        $this->assertStringNotContainsString('secret', strtolower(implode("\n", $p)));
    }

    public function testALongAttributeNameIsCut(): void
    {
        $p = self::inserted('<p on' . str_repeat('x', 200) . '="1">a</p>');
        $this->assertLessThan(120, strlen($p[0]));
    }

    // ---- what lib/search.php adds for the checks and the publish ----

    /** A copy of the block fixture in a folder of its own, $edit given each shell's path and bytes to change. */
    private static function blockCopy(?callable $edit = null): string
    {
        $tmp = sys_get_temp_dir() . '/offprint-search-' . bin2hex(random_bytes(4));
        mkdir("$tmp/shell", 0777, true);
        foreach (['probe.json', 'index.html'] as $f) {
            copy(self::DIR . "/block/$f", "$tmp/$f");
        }
        foreach (glob(self::DIR . '/block/shell/*.html') as $f) {
            $bytes = (string) file_get_contents($f);
            file_put_contents("$tmp/shell/" . basename($f), null === $edit ? $bytes : $edit(basename($f), $bytes));
        }
        return $tmp;
    }

    /** the shells' results with $add put in the first result, of each results shell. */
    private static function resultHolds(string $add): callable
    {
        return static fn (string $name, string $bytes): string => 'none.html' === $name ? $bytes
            : str_replace('<h2><a href="/post-12/">Result 1</a></h2>', '<h2><a href="/post-12/">Result 1</a></h2>' . $add, $bytes);
    }

    public static function themesOwnResultMarkup(): iterable
    {
        yield 'a script element' => ['<script>1</script>', 'a script element'];
        yield 'an event handler' => ['<img src="/i.png" onerror="x()">', 'onerror'];
        yield 'a frame' => ['<iframe src="/v/"></iframe>', 'iframe'];
        yield 'a form that posts' => ['<form method="post" action="/c/"><input name="s"></form>', 'form'];
        // the script imports the no-script reading (DOMParser's), where a noscript's content is markup
        yield 'an event handler in a noscript' => ['<noscript><img src="/i.png" onload="x()"></noscript>', 'onload'];
    }

    #[DataProvider('themesOwnResultMarkup')]
    public function testAThemeWhoseResultsHoldWhatTheScriptMayNotInsertIsUnreadableR25(string $add, string $word): void
    {
        $tmp = self::blockCopy(self::resultHolds($add));
        try {
            $r = offprint_search_readable($tmp);
            $this->assertFalse($r['on']);
            $this->assertStringContainsString('the part of the page that changes holds what search can\'t put on a page', $r['why']);
            $this->assertStringContainsString($word, $r['why']);
            $this->assertStringNotContainsString('abcdef0123456789abcdef01', $r['why']);
        } finally {
            exec('rm -rf ' . escapeshellarg($tmp));
        }
    }

    public function testTheSameShellsWithoutItAreReadable(): void
    {
        $tmp = self::blockCopy(self::resultHolds('<p>more words</p>'));
        try {
            $this->assertSame(['on' => true, 'why' => ''], offprint_search_readable($tmp));
        } finally {
            exec('rm -rf ' . escapeshellarg($tmp));
        }
    }

    public function testWhatIsOutsideThePartThatChangesIsNotAsked(): void
    {
        // the theme's own script, in every version alike, is never inserted
        $tmp = self::blockCopy();
        try {
            $this->assertStringContainsString('<script src="/wp-includes/js/theme.js"></script>', (string) file_get_contents("$tmp/shell/form-1.html"));
            $this->assertTrue(offprint_search_readable($tmp)['on']);
        } finally {
            exec('rm -rf ' . escapeshellarg($tmp));
        }
    }

    public function testTheShellsAreAskedOfAnyFolderGivenItsTokenAndTable(): void
    {
        // what bin/check-site-search.php asks of an export's search/ folder (its token and table from index.json)
        $probe = json_decode((string) file_get_contents(self::DIR . '/block/probe.json'), true);
        $this->assertSame('', offprint_search_shells_problem(self::DIR . '/block', $probe['token'], $probe['table']));
        $this->assertStringContainsString('shows no result marked as one', offprint_search_shells_problem(self::DIR . '/no-mark', $probe['token'], $probe['table']));
        $tmp = self::blockCopy(self::resultHolds('<script>1</script>'));
        try {
            $this->assertStringContainsString('a script element', offprint_search_shells_problem($tmp, $probe['token'], $probe['table']));
        } finally {
            exec('rm -rf ' . escapeshellarg($tmp));
        }
    }

    public function testAFramesetIsNoBodyToTheRegionNorToTheShells(): void
    {
        // N1: null is "no region", which is also "the bodies are equal": a frameset is refused before it is asked
        $doc = offprint_html_parse('<!doctype html><frameset><frame src="/a/"></frameset>');
        $this->assertNull(offprint_search_region($doc, $doc));
        $probe = json_decode((string) file_get_contents(self::DIR . '/block/probe.json'), true);
        $this->assertStringContainsString('no body', offprint_search_shells_problem(self::DIR . '/frameset', $probe['token'], $probe['table']));
    }

    public static function insertedBadToo(): iterable
    {
        // N3: a browser reads attributeName with its ASCII white space trimmed
        yield 'set href, spaced' => ['<svg><a><set attributeName=" href " to="/x/"/></a></svg>', 'set'];
        yield 'animate xlink:href, tab and newline' => ['<svg><a><animate attributeName="&#9;xlink:href&#10;" values="/a/;/b/"/></a></svg>', 'animate'];
        // what a form's own button says of how it is sent
        yield 'formmethod' => ['<form action="/search/"><input name="s"><button formmethod="post">a</button></form>', 'formmethod'];
        yield 'formtarget' => ['<form action="/search/"><input name="s"><button formtarget="_blank">a</button></form>', 'formtarget'];
        yield 'formenctype' => ['<form action="/search/"><input name="s"><button formenctype="text/plain">a</button></form>', 'formenctype'];
        // a control another form's: it would join that form, wherever on the page it is
        yield 'a control of another form' => ['<input name="comment" form="commentform">', 'a form attribute'];
        yield 'the s of another form' => ['<form action="/search/"><input name="s" form="other"></form>', 'form'];
    }

    #[DataProvider('insertedBadToo')]
    public function testEachInsertedProblemIsNamedToo(string $html, string $word): void
    {
        $p = self::inserted($html);
        $this->assertNotSame([], $p, $html);
        $this->assertStringContainsString($word, strtolower(implode("\n", $p)));
    }

    public function testASearchFormWhoseOwnSIsAnotherFormsIsNoSearchForm(): void
    {
        $doc = offprint_html_parse('<!doctype html><body><form id="f" action="/search/"><input name="s" form="other"></form></body>');
        $this->assertFalse(offprint_search_form_ok($doc->getElementById('f')));
        $doc = offprint_html_parse('<!doctype html><body><form id="f" action="/search/"><input name="s"><button formmethod="post">a</button></form></body>');
        $this->assertFalse(offprint_search_form_ok($doc->getElementById('f')));
        $doc = offprint_html_parse('<!doctype html><body><form id="f" action="/search/"><input name="s"><button type="submit">a</button></form></body>');
        $this->assertTrue(offprint_search_form_ok($doc->getElementById('f')));
    }
}
