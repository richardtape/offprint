<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/html.php';

/**
 * lib/html.php: a page read as a browser's parser reads it, by a browser that doesn't run scripts and by one that does;
 * the probes that recover what a finished tree can't show (which tag made an element, where a form's element ends,
 * what a template holds), each probed parse verified to be the same page; the select rule, a control's form, the XML
 * reading and the self-test. Every expected value was measured on PHP 8.4.28; the "parser's facts" are the canaries
 * for a later PHP.
 */
final class HtmlTest extends TestCase
{
    private const B = '<!doctype html><body>';
    private const SVG = 'http://www.w3.org/2000/svg';

    /** The HTML-namespace forms of a tree, as offprint_html_nodes walks it. */
    private static function forms(Dom\HTMLDocument $doc): int
    {
        $n = 0;
        foreach (offprint_html_nodes($doc) as $node) {
            if (offprint_html_is($node, 'form')) {
                $n++;
            }
        }
        return $n;
    }

    /** The first element under $root of that localName, in any namespace. */
    private static function first(Dom\Node $root, string $name): ?Dom\Element
    {
        foreach (offprint_html_nodes($root) as $node) {
            if ($node instanceof Dom\Element && $node->localName === $name) {
                return $node;
            }
        }
        return null;
    }

    private static function doc(string $page): Dom\HTMLDocument
    {
        return offprint_html_parse($page);
    }

    /** A parser that always throws, handed in where a page makes the real one throw. */
    private static function throwing(): callable
    {
        return static function (string $html): Dom\HTMLDocument {
            throw new RuntimeException('no');
        };
    }

    /** PHP run in a child process, with lib/html.php required: array( exit code, stdout, stderr ). */
    private static function child(string $code): array
    {
        $lib = var_export(realpath(__DIR__ . '/../../lib/html.php'), true);
        $p = proc_open([PHP_BINARY, '-r', "require $lib; $code"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($p), $out, $err];
    }

    private static function sorted(array $list): array
    {
        sort($list);
        return $list;
    }

    // The self-test.

    public function testThisPhpReadsPagesAsBrowsersDo(): void
    {
        $this->assertSame('', offprint_html_parser_problem());
    }

    public function testAPhpWithoutTheParserIsToldItNeedsPhp84(): void
    {
        $this->assertStringContainsString('PHP 8.4', offprint_html_parser_problem(false));
    }

    public function testAParserThatBuildsWhatAnOlderStandardBuildsIsToldToUpdatePhp(): void
    {
        $this->assertStringContainsString('update PHP', offprint_html_parser_problem(true, '<select></select><div></div>'));
    }

    public function testAProblemIsPrintedToStderrAndExitsTwo(): void
    {
        [$code, $out, $err] = self::child("offprint_html_require_parser('x');");
        $this->assertSame(2, $code);
        $this->assertSame('', $out);
        $this->assertStringContainsString('x', $err);
    }

    public function testNoProblemPrintsNothingAndGoesOn(): void
    {
        [$code, $out, $err] = self::child('offprint_html_require_parser();');
        $this->assertSame(0, $code);
        $this->assertSame('', $out);
        $this->assertSame('', $err);
    }

    public function testTheDeadlineIsTenSecondsAndTwoMoreForEachMegabyte(): void
    {
        $this->assertSame([0, '10', ''], self::child("offprint_html_deadline(0); echo ini_get('max_execution_time');"));
        $this->assertSame([0, '16', ''], self::child("offprint_html_deadline(2500000); echo ini_get('max_execution_time');"));
    }

    // The parser's facts: what a browser builds, where libxml built something else. Each asserts on the tree.

    public function testAnEmptyCommentEndsAtItsOwnClose(): void
    {
        $this->assertSame(1, self::forms(self::doc('<!--> <form> -->')));
    }

    public function testAnAmpersandThatStartsNoReferenceIsKept(): void
    {
        $this->assertSame('Q&A', offprint_html_attr(self::first(self::doc('<p id="Q&A">'), 'p'), 'id'));
    }

    public function testAReferenceWithNoSemicolonIsRead(): void
    {
        $this->assertSame('my-forms-3', offprint_html_attr(self::first(self::doc('<button form="my&#45forms-3">'), 'button'), 'form'));
    }

    public static function slashed(): array
    {
        return [
            'slashes' => ['<form/action="/a"/method="post">'],
            'form feeds' => ["<form\faction=\"/a\"\fmethod=\"post\">"],
        ];
    }

    #[DataProvider('slashed')]
    public function testAnAttributeAfterASlashOrAFormFeedIsRead(string $page): void
    {
        $form = self::first(self::doc($page), 'form');
        $this->assertSame('/a', offprint_html_attr($form, 'action'));
        $this->assertSame('post', offprint_html_attr($form, 'method'));
    }

    public function testCdataInSvgIsText(): void
    {
        $doc = self::doc('<svg><text><![CDATA[ </form> <form> ]]></text></svg>');
        $this->assertSame(0, self::forms($doc));
        $text = self::first($doc, 'text');
        $this->assertSame(self::SVG, $text->namespaceURI);
        $this->assertStringContainsString('<form>', $text->textContent);
    }

    public function testWhatAForeignObjectHoldsIsHtml(): void
    {
        $div = self::first(self::doc('<svg><foreignObject><div>x</div></foreignObject></svg>'), 'div');
        $this->assertSame(OFFPRINT_HTML_NS, $div->namespaceURI);
    }

    public function testAFormInSvgIsNoHtmlForm(): void
    {
        $doc = self::doc('<svg><form></form></svg>');
        $this->assertSame(0, self::forms($doc));
        $all = [];
        foreach (offprint_html_nodes($doc) as $node) {
            if ($node instanceof Dom\Element && $node->localName === 'form') {
                $all[] = $node->namespaceURI;
            }
        }
        $this->assertSame([self::SVG], $all);
    }

    public function testTheWalkSkipsWhatAnHtmlTemplateHoldsAndNothingElse(): void
    {
        $doc = self::doc('<p>a</p><template><p>in</p><form></form></template><svg><template><g></g></template></svg>');
        $names = [];
        foreach (offprint_html_nodes($doc) as $node) {
            $names[] = $node instanceof Dom\Element ? $node->localName : $node->nodeName;
        }
        $this->assertSame(['html', 'head', 'body', 'p', '#text', 'template', 'svg', 'template', 'g'], $names);
        $this->assertSame('<p>in</p><form></form>', self::first($doc, 'template')->innerHTML);
    }

    public function testTheWalkSkipsATemplatesChildrenEvenWhereAPhpKeepsThemInTheTree(): void
    {
        // PHP 8.4 keeps a template's content out of childNodes; a later PHP might not. A child appended through the DOM
        // is in childNodes on any PHP, so this is what such a PHP would hand the walk.
        $doc = self::doc('<template></template><p>after</p>');
        self::first($doc, 'template')->appendChild($doc->createElementNS(OFFPRINT_HTML_NS, 'form'));
        $names = [];
        foreach (offprint_html_nodes($doc) as $node) {
            $names[] = $node->nodeName === '#text' ? '#text' : $node->localName;
        }
        $this->assertSame(['html', 'head', 'template', 'body', 'p', '#text'], $names);
    }

    public function testTheWalkNeverRecurses(): void
    {
        $n = 0;
        foreach (offprint_html_nodes(self::doc(str_repeat('<div>', 20000))) as $node) {
            $n++;
        }
        $this->assertSame(20003, $n);
    }

    public function testAnAttributeThatIsNotThereIsEmpty(): void
    {
        $this->assertSame('', offprint_html_attr(self::first(self::doc('<p id=a>x</p>'), 'p'), 'title'));
    }

    // Probes.

    public function testProbesGoAfterAStartTagsNameBeforeAnEndTagAndAtTheEnd(): void
    {
        $n = '0123456789abcdef';
        $this->assertSame(
            [
                "<FORM data-offprint-probe-$n-1 a><p><?offprint-probe-$n-2></form><?offprint-probe-$n-3>",
                [1 => ['start', 'form', 0], 2 => ['end', 'form', 11], 3 => ['eof', '', 18]],
            ],
            offprint_html_probe('<FORM a><p></form>', $n, ['form'], ['form'], true)
        );
    }

    public function testANameNotFollowedByADelimiterIsNotProbed(): void
    {
        $source = '<formx><form</forms><form';
        $this->assertSame([$source, []], offprint_html_probe($source, 'n', ['form'], ['form'], false));
    }

    public function testANameAskedOnlyAsAStartLeavesItsEndTagsAlone(): void
    {
        $this->assertSame(
            ['<noscript data-offprint-probe-n-1>x</noscript>', [1 => ['start', 'noscript', 0]]],
            offprint_html_probe('<noscript>x</noscript>', 'n', ['noscript'], [], false)
        );
    }

    public static function stripped(): array
    {
        return [
            'an attribute with its empty value' => [' data-offprint-probe-N-12=""'],
            'an attribute' => [' data-offprint-probe-N-3'],
            'a comment' => ['<!--?offprint-probe-N-4-->'],
            'escaped text' => ['&lt;?offprint-probe-N-5&gt;'],
            'raw text' => ['<?offprint-probe-N-6>'],
        ];
    }

    #[DataProvider('stripped')]
    public function testStripRemovesEachShapeAProbeTakesForItsNonce(string $probe): void
    {
        $this->assertSame('<p>ab</p>', offprint_html_strip("<p>a{$probe}b</p>", 'N'));
    }

    public function testStripLeavesAnotherNonceAndAProbeThatEndedSomethingElse(): void
    {
        $s = '<p data-offprint-probe-M-1>a<!--?offprint-probe-M-2--><?offprint-probe-N-3--></p>';
        $this->assertSame($s, offprint_html_strip($s, 'N'));
    }

    // Verification and start-tag outcomes.

    private static function probed(string $page, bool $b = true): ?array
    {
        $source = ($b ? self::B : '') . $page;
        return offprint_html_probed($source, self::doc($source)->saveHtml(), ['form'], ['form'], true);
    }

    public static function changed(): array
    {
        return [
            'the attribute probe took a value' => ['<form =x></form>'],
            'the comment probe ended an unquoted value' => ['<form id=a><p title=a</form>x</p></form>'],
            'the comment probe ended a bogus comment' => ['<form id=a><?php </form> ?>x</form>'],
        ];
    }

    #[DataProvider('changed')]
    public function testAProbedParseThatIsNotTheSamePageIsNull(string $page): void
    {
        $this->assertNull(self::probed($page));
    }

    public function testAnHtmlElementOfAnAskedNameThatNoProbeMadeIsNull(): void
    {
        // A parse that is the same page by its serialization, and yet holds a form no probe marks: whatever made it,
        // the check can't say, so nothing is read from it.
        $source = self::B . '<form></form>';
        $parse = static fn (string $html): Dom\HTMLDocument => offprint_html_parse($source);
        $this->assertNull(offprint_html_probed($source, self::doc($source)->saveHtml(), ['form'], ['form'], true, $parse));
    }

    public function testATagInsideAnotherTagsAttributesMakesNothing(): void
    {
        $p = self::probed('<form <form >x</form>');
        $this->assertTrue(offprint_html_is($p['made'][1], 'form'));
        $this->assertArrayNotHasKey(2, $p['made']);
        $this->assertArrayHasKey(1, $p['seen']);
        $this->assertArrayHasKey(2, $p['seen']);

        $p = self::probed('<p <form>x</p>');
        $this->assertArrayNotHasKey(1, $p['made']);
        $this->assertArrayHasKey(1, $p['seen']);
    }

    public function testATagInAValueOrACommentMakesNothingAndIsSeen(): void
    {
        $p = self::probed('<form></form><form title="<form >"></form><!-- <form > -->');
        $this->assertSame([1, 3], self::sorted(array_keys($p['made'])));
        $this->assertArrayHasKey(4, $p['seen']);
        $this->assertArrayHasKey(6, $p['seen']);
        $this->assertSame([2, 5, 7], self::sorted(array_keys($p['comment'])));
        $this->assertInstanceOf(Dom\Comment::class, $p['comment'][2]);
    }

    public function testAFormTagTheParserDroppedIsNotSeen(): void
    {
        $p = self::probed('<div><form id=a></div><form id=m></form>');
        $this->assertArrayHasKey(1, $p['made']);
        $this->assertArrayNotHasKey(2, $p['made']);
        $this->assertArrayNotHasKey(2, $p['seen']);
    }

    public function testAFormInATemplateIsSeenAndNotMade(): void
    {
        $p = self::probed('<template><form></form></template>');
        $this->assertArrayNotHasKey(1, $p['made']);
        $this->assertArrayHasKey(1, $p['seen']);
    }

    public static function bodiless(): array
    {
        return [
            'after a title (builder t8)' => ['<!doctype html><title>t</title><form></form>'],
            'after </head> (builder t8)' => ['<!doctype html><html><head></head><form></form>'],
        ];
    }

    #[DataProvider('bodiless')]
    public function testAFormWithNoBodyTagIsFoundByItsProbe(string $page): void
    {
        $this->assertTrue(offprint_html_is(self::probed($page, false)['made'][1] ?? null, 'form'));
    }

    // Form windows.

    public static function windows(): array
    {
        $send = '<button formaction=https://other.example.com/ formmethod=post>Send</button>';
        return [
            'two honest forms' => ['<form id=m method=dialog action=/p><p><input name=a></p></form><form action=/s><input name=s></form>', []],
            'its element ends in a div' => ['<div><form id=a action=/a></div><input name=x></form>', ['ends']],
            'and the next form is dropped' => ['<div><form id=a action=/a></div><form id=m method=dialog><input name=x></form>', ['dropped', 'ends']],
            'in a table' => ['<table><form id=a action=/a><tr><td><input name=x></td></tr></table></form>', ['ends']],
            'its </form> in a cell' => ['<form id=a><table><tr><td></form><input name=x></td></tr></table>', []],
            'its </form> in a select' => ['<form id=a><select></form><option>1</select><input name=x></form>', ['select']],
            'the page ends inside it' => ['<form id=a><input name=x>', []],
            'the page ends after </html>' => ['<form id=a><input name=x></body></html>', ['ends']],
            'no later probe in the tree' => ['<form id=a><textarea></form>', ['ends']],
            'tags in a comment' => ['<!-- <form> </form> --><form id=a></form>', []],
            'tags in a script' => ['<script>var s="</form><form>";</script><form id=a></form>', []],
            'tags in an escaped script' => ['<script><!--<script>"</form>"</script>--></script><form id=a></form>', []],
            'a tag in a value' => ['<p title="<form>"></p><form id=a></form>', []],
            'a form in svg' => ['<svg><form></form></svg><form id=a></form>', []],
            'its </form> in svg (builder t2)' => ['<div><form id=c method=dialog action=/p><textarea name=comment></textarea><svg><form></form></svg></div>' . $send, ['foreign']],
            'its </form> in math (builder t2)' => ['<div><form id=c method=dialog action=/p><textarea name=comment></textarea><math><form></form></math></div>' . $send, ['foreign']],
            'left open in a select (builder t4)' => ['<form action=https://other.example.com/ method=post><select></form><div><form id=c method=dialog action=/p><textarea name=comment></textarea><button>Send</button></form></div>', ['select']],
            'a probe that changed the page' => ['<form =x></form>', ['unread']],
            // An end tag's attributes are thrown away, so the probe in this one is found nowhere and the tag is taken
            // for one the parser dropped. Harmless, but refused: the check can't tell it from a form that vanished.
            'a tag in an end tag\'s value' => ['<div></div title="<form >"><form></form>', ['dropped']],
        ];
    }

    #[DataProvider('windows')]
    public function testAFormWindowIsRefusedWhereABrowserGivesWhatFollowsToIt(string $page, array $why): void
    {
        $r = offprint_html_readings(self::B . $page);
        $this->assertSame($why, self::sorted(offprint_html_structure($r['plain'])['why']));
    }

    public function testAStructureWhoseParseThrowsIsUnread(): void
    {
        $r = offprint_html_readings(self::B . '<form></form>');
        $this->assertSame(['unread'], offprint_html_structure($r['plain'], self::throwing())['why']);
    }

    // The two readings.

    public function testAPageWithNoNoscriptHasOneReading(): void
    {
        $r = offprint_html_readings('<p>x</p>');
        $this->assertSame('', $r['why']);
        $this->assertTrue($r['same']);
        $this->assertSame($r['plain'], $r['scripting']);
    }

    public function testAByteOrderMarkIsNotReadAsTextSoThePageIsInStandardsMode(): void
    {
        $r = offprint_html_readings("\xEF\xBB\xBF<!doctype html><p>x<table></table>");
        $this->assertStringStartsNotWith("\xEF\xBB\xBF", $r['plain']['source']);
        $this->assertFalse(offprint_html_is(self::first($r['plain']['doc'], 'table')->parentNode, 'p'));
    }

    public static function counted(): array
    {
        $t1 = '<noscript><p title="</noscript><form action=/path method=post><input name=c></form>">x</p></noscript>';
        return [
            'a form hidden in a value (builder t1)' => ['<!doctype html>' . $t1, 0, 1],
            'no doctype (t1)' => [$t1, 0, 1],
            'after </head> (t1)' => ['<!doctype html><head></head>' . $t1, 0, 1],
            'in the body (t1)' => [self::B . $t1, 0, 1],
            'in a table (t1)' => [self::B . '<table>' . $t1 . '</table>', 0, 1],
            'hidden in a textarea (builder t5)' => [self::B . '<p>x</p><noscript title="</noscript>"><textarea></noscript><form action=/path method=post><input name=c><button>Send</button></form></textarea>', 0, 1],
            'tags in upper case' => [self::B . '<NOSCRIPT><IMG SRC=a></NOSCRIPT><form id=a></form>', 1, 1],
            'shown to a browser that runs no scripts' => [self::B . '<noscript><textarea></noscript><noscript></textarea><form action=/y></form></noscript>', 1, 0],
            'a noscript in svg' => [self::B . '<svg><noscript><g></g></noscript><circle/></svg><form id=a></form>', 1, 1],
        ];
    }

    #[DataProvider('counted')]
    public function testEachReadingHasTheFormsItsBrowserBuilds(string $page, int $plain, int $scripting): void
    {
        $r = offprint_html_readings($page);
        $this->assertSame('', $r['why']);
        $this->assertSame($plain, self::forms($r['plain']['doc']));
        $this->assertSame($scripting, self::forms($r['scripting']['doc']));
    }

    public function testAFormAScriptingBrowserFindsInATableIsNeverClosed(): void
    {
        $r = offprint_html_readings(self::B . '<table><noscript><p title="</noscript><form action=/path method=post><input name=c></form>">x</p></noscript></table>');
        $this->assertSame(['ends'], offprint_html_structure($r['scripting'])['why']);
    }

    public function testTheScriptingSourceRenamesTheNoscriptsItOpens(): void
    {
        $r = offprint_html_readings('<!doctype html><head><noscript><style>x</style></noscript></head><body><noscript><img src=a></noscript><form id=a></form>');
        $this->assertSame('', $r['why']);
        $this->assertFalse($r['same']);
        $this->assertSame(1, self::forms($r['plain']['doc']));
        $this->assertSame(1, self::forms($r['scripting']['doc']));
        $this->assertSame('<!doctype html><head><noframes><style>x</style></noframes></head><body><noframes><img src=a></noframes><form id=a></form>', $r['scripting']['source']);
        $this->assertTrue($r['scripting']['renamed']);
        $this->assertFalse($r['plain']['renamed']);
    }

    public function testAFormDroppedOnlyByABrowserThatRunsNoScripts(): void
    {
        $r = offprint_html_readings(self::B . '<noscript><form action=https://other.example.com/ method=post></noscript><form id=m method=dialog></form>');
        $this->assertSame(['dropped'], offprint_html_structure($r['plain'])['why']);
        $this->assertSame([], offprint_html_structure($r['scripting'])['why']);
    }

    public function testAFormDroppedOnlyByABrowserThatRunsScripts(): void
    {
        $r = offprint_html_readings(self::B . '<form action=/o><noscript></form></noscript><form id=m method=dialog></form>');
        $this->assertSame([], offprint_html_structure($r['plain'])['why']);
        $this->assertSame(['dropped'], offprint_html_structure($r['scripting'])['why']);
    }

    public function testAPageWithNoframesHasNoScriptingReading(): void
    {
        $r = offprint_html_readings(self::B . '<noscript>x</noscript><noframes>y</noframes>');
        $this->assertSame('noframes', $r['why']);
        $this->assertNotNull($r['plain']);
        $this->assertNull($r['scripting']);
    }

    public function testNoframesWithNoNoscriptHasNothingToRename(): void
    {
        $r = offprint_html_readings(self::B . '<noframes><form></noframes>');
        $this->assertSame('', $r['why']);
        $this->assertTrue($r['same']);
    }

    /** Each round of the scripting reading settles one more noscript of this chain. */
    private static function chain(int $k): string
    {
        return self::B . '<noscript><textarea></noscript>' . str_repeat('<noscript></textarea><textarea></noscript>', $k)
            . '<noscript></textarea><form action="/y" method="post"></form></noscript>';
    }

    public function testTheScriptingReadingSettlesInAFewRounds(): void
    {
        $r = offprint_html_readings(self::chain(3));
        $this->assertSame('', $r['why']);
        $this->assertSame(1, self::forms($r['plain']['doc']));
        $this->assertSame(0, self::forms($r['scripting']['doc']));
    }

    public function testAScriptingReadingThatDoesNotSettleIsRefused(): void
    {
        $r = offprint_html_readings(self::chain(25));
        $this->assertSame('unsettled', $r['why']);
        $this->assertNotNull($r['plain']);
        $this->assertNull($r['scripting']);
    }

    public function testANoscriptProbeThatChangedThePageIsUnread(): void
    {
        $r = offprint_html_readings(self::B . '<noscript =x>y</noscript>');
        $this->assertSame('unread', $r['why']);
        $this->assertNull($r['scripting']);
    }

    public function testAPageThatMakesTheParserThrowHasNoReading(): void
    {
        $r = offprint_html_readings(self::B . '<p>x</p>', self::throwing());
        $this->assertSame('thrown', $r['why']);
        $this->assertNull($r['plain']);
        $this->assertNull($r['scripting']);
    }

    public function testTheReadingsToRunRulesOn(): void
    {
        $this->assertCount(1, offprint_html_each(offprint_html_readings('<p>x</p>')));
        $two = offprint_html_readings(self::B . '<noscript><img src=a></noscript>');
        $this->assertSame([$two['plain'], $two['scripting']], offprint_html_each($two));
        $plain = offprint_html_readings(self::chain(25));
        $this->assertSame([$plain['plain']], offprint_html_each($plain));
        $this->assertSame([], offprint_html_each(offprint_html_readings('<p>x</p>', self::throwing())));
    }

    // Template spans.

    public static function spans(): array
    {
        return [
            'a form in a template' => ['<form id=a><template><form></form></template></form>', ['<form></form>']],
            'unclosed: to the end' => ['<p>x</p><template><div><form action=/x>', ['<div><form action=/x>']],
            'no probe inside: to the end' => ['<template><p>a</p><textarea>', ['<p>a</p><textarea>']],
            'nested, and a shadow root' => [
                '<template><b>x</b><template><i>y</i></template>z</template><p>after</p><template shadowrootmode=open><form></form></template>',
                ['<b>x</b><template><i>y</i></template>z', '<form></form>'],
            ],
            'the mark of a form not shown' => ['<template data-offprint-form-unsupported="my-forms:4" data-why="has-a-captcha"></template>', ['']],
            'a > in a value' => ['<template title="a>b"><p>x</p></template>', ['b"><p>x</p>']],
            'a template in svg' => ['<svg><template><g></g></template></svg>', []],
        ];
    }

    #[DataProvider('spans')]
    public function testATemplatesSpanIsWhatItsSourceHolds(string $page, array $spans): void
    {
        $r = offprint_html_readings(self::B . $page);
        $this->assertSame($spans, offprint_html_structure($r['plain'])['templates']);
    }

    public static function leftOpen(): array
    {
        $open = '<div><template shadowrootmode="open"><template></template><form action="/_pigeonhole" method="post"><input name="comment"><button>Send</button>';
        return [
            'the page ends in a comment (review C2)' => [$open . '<!--'],
            'the page ends in a tag\'s value' => [$open . '<p title="'],
        ];
    }

    // A template left open at the page's end holds no probe of its own </template>: its span runs to the end of the
    // source, not to the greatest probe it holds (an inner template's).
    #[DataProvider('leftOpen')]
    public function testATemplateLeftOpenAtThePagesEndRunsToTheEnd(string $page): void
    {
        $each = offprint_html_each(offprint_html_readings(self::B . $page));
        $this->assertCount(1, $each);
        $spans = offprint_html_structure($each[0])['templates'];
        $this->assertCount(1, $spans);
        $this->assertStringContainsString('<form', $spans[0]);
    }

    public static function shadowed(): array
    {
        return [
            'a form in a value (builder t6)' => ['<div><template shadowrootmode=open><noscript><p title="</noscript><form action=/path method=post><input name=c><button>Send</button></form>">x</p></noscript></template></div>'],
            'a form in a textarea (builder t7)' => ['<div><template shadowrootmode=open><noscript><textarea></noscript><form action=/path method=post><input name=c><button>Send</button></form></textarea></noscript></template></div>'],
        ];
    }

    #[DataProvider('shadowed')]
    public function testATemplatesSpanHoldsItsFormInEachReading(string $page): void
    {
        $each = offprint_html_each(offprint_html_readings(self::B . $page));
        $this->assertCount(2, $each);
        foreach ($each as $reading) {
            $spans = offprint_html_structure($reading)['templates'];
            $this->assertCount(1, $spans);
            $this->assertStringContainsString('<form', $spans[0]);
        }
    }

    // The select rule.

    public static function selects(): array
    {
        return [
            'what both parsers keep' => ['<select><optgroup label=A><option>1<option>2</optgroup><hr><option>3</option><script>x</script><template><p>t</p></template><!-- c --></select>', false],
            'no select' => ['<p>x</p>', false],
            'a button (builder t3)' => ['<select><button formaction=x>x</button><option>1</option></select>', true],
            'a span in an option (builder t3)' => ['<select><option><span>One</span></option></select>', true],
            'a div' => ['<select><div></div></select>', true],
        ];
    }

    #[DataProvider('selects')]
    public function testASelectMayHoldOnlyWhatBothSelectParsersKeep(string $page, bool $more): void
    {
        $this->assertSame($more, offprint_html_select_holds_more(self::doc(self::B . $page)));
    }

    // A control's form.

    public static function owners(): array
    {
        return [
            'its ancestor' => ['<form id=a><input name=x></form>', 'a'],
            'the form it names' => ['<form id=a></form><form id=b></form><input form=b>', 'b'],
            'the first with that id is no form' => ['<div id=b></div><form id=b></form><input form=b>', null],
            'an empty name' => ['<form id=""></form><input form="">', null],
            'outside any form' => ['<input>', null],
            'the nearest' => ['<form id=a><table><tr><td></form><form id=b><input name=x>', 'b'],
        ];
    }

    #[DataProvider('owners')]
    public function testAControlsFormIsTheOneItNamesOrItsNearestAncestor(string $page, ?string $id): void
    {
        $doc = self::doc(self::B . $page);
        $first = [];
        foreach (offprint_html_nodes($doc) as $node) {
            if ($node instanceof Dom\Element) {
                $v = offprint_html_attr($node, 'id');
                if ($v !== '' && !isset($first[$v])) {
                    $first[$v] = $node;
                }
            }
        }
        $owner = offprint_html_owner(self::first($doc, 'input'), $first);
        $this->assertSame($id, $owner === null ? null : offprint_html_attr($owner, 'id'));
        if ($owner !== null) {
            $this->assertTrue(offprint_html_is($owner, 'form'));
        }
    }

    // Un-renaming.

    public function testEveryDelimitedNoframesEndTagIsANoscriptOneAgain(): void
    {
        $this->assertSame('a</noscript>b</noscript x></noframesx>', offprint_html_unrenamed('a</noframes>b</NOFRAMES x></noframesx>'));
    }

    // XML.

    public static function xml(): array
    {
        $page = '<?xml version="1.0"?><html xmlns="http://www.w3.org/1999/xhtml"><body><form action="/a"/></body></html>';
        $utf16 = "\xFE\xFF" . mb_convert_encoding(str_replace('?>', ' encoding="UTF-16"?>', $page), 'UTF-16BE', 'UTF-8');
        $public = '<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Strict//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-strict.dtd">';
        $subset = '<!DOCTYPE html [<!ENTITY f "<form xmlns=\'http://www.w3.org/1999/xhtml\' action=\'/a\'/>">]>';
        return [
            'xhtml' => [$page, 'form'],
            'with a prefix' => ['<h:html xmlns:h="http://www.w3.org/1999/xhtml"><h:body><h:form action="/a"/></h:body></h:html>', 'form'],
            'recovered after an error' => ['<html xmlns="http://www.w3.org/1999/xhtml"><body><form action="/a"><input name="m"/></form><p>unclosed</body></html>', 'form'],
            'utf-16' => [$utf16, 'form'],
            'a public doctype' => [str_replace('?>', '?>' . $public, $page), 'form'],
            'a doctype with an internal subset' => ['<?xml version="1.0"?>' . $subset . '<html xmlns="http://www.w3.org/1999/xhtml"><body>&f;</body></html>', 'subset'],
            'nothing' => ['', 'unread'],
        ];
    }

    #[DataProvider('xml')]
    public function testAFileIsReadAsABrowsersXmlParserReadsIt(string $bytes, string $expected): void
    {
        $r = offprint_html_xml($bytes);
        if ($expected !== 'form') {
            $this->assertSame($expected, $r);
            return;
        }
        $this->assertInstanceOf(Dom\XMLDocument::class, $r);
        $forms = $r->getElementsByTagNameNS(OFFPRINT_HTML_NS, 'form');
        $this->assertSame(1, $forms->length);
        $this->assertSame('form', $forms->item(0)->localName);
        $this->assertNoComment($r);
    }

    // libxml stops at a depth (256 on the Mac's 2.9.13) and keeps only what came before; a browser's XML parser may read
    // on. A file whose parse stops before its end is 'stopped', never a document read short. 3000 deep is past every
    // libxml's limit, with or without its huge option (2048), so these pin the stop itself on any libxml.
    public static function stopping(): array
    {
        $open = '<?xml version="1.0"?><html xmlns="http://www.w3.org/1999/xhtml"><body>';
        return [
            'a form 3000 deep' => [$open . str_repeat('<div>', 3000) . '<form action="/a"/>' . str_repeat('</div>', 3000) . '</body></html>'],
            'a form after a block 3000 deep' => [$open . str_repeat('<div>', 3000) . 'x' . str_repeat('</div>', 3000) . '<form action="/a"/></body></html>'],
            'utf-16, 3000 deep' => ["\xFE\xFF" . mb_convert_encoding(str_replace('?>', ' encoding="UTF-16"?>', $open) . str_repeat('<div>', 3000) . '</body></html>', 'UTF-16BE', 'UTF-8')],
        ];
    }

    #[DataProvider('stopping')]
    public function testAFileWhoseParseStopsBeforeItsEndIsStopped(string $bytes): void
    {
        $this->assertSame('stopped', offprint_html_xml($bytes));
    }

    // 300 deep is past the Mac's libxml only: there it stops; a libxml that reads on to its end finds the form. Either
    // way the form is never lost.
    public static function deep(): array
    {
        $open = '<?xml version="1.0"?><html xmlns="http://www.w3.org/1999/xhtml"><body>';
        return [
            'a form 300 deep' => [$open . str_repeat('<div>', 300) . '<form action="/a"/>' . str_repeat('</div>', 300) . '</body></html>'],
            'a form after a block 300 deep, closed again' => [$open . str_repeat('<div>', 300) . 'x' . str_repeat('</div>', 300) . '<form action="/a"/></body></html>'],
        ];
    }

    #[DataProvider('deep')]
    public function testAFormPastTheMacsDepthIsNeverReadShort(string $bytes): void
    {
        $r = offprint_html_xml($bytes);
        $this->assertTrue('stopped' === $r || ($r instanceof Dom\XMLDocument && 1 === $r->getElementsByTagNameNS(OFFPRINT_HTML_NS, 'form')->length), 'a document read short');
    }

    public function testAnHonestFile200DeepIsReadWhole(): void
    {
        $r = offprint_html_xml('<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg">' . str_repeat('<g>', 200) . '<path d="M0 0"/>' . str_repeat('</g>', 200) . '</svg>');
        $this->assertInstanceOf(Dom\XMLDocument::class, $r);
        $this->assertSame(1, $r->getElementsByTagName('path')->length);
        $this->assertNoComment($r);
        $this->assertStringNotContainsString('<!--', $r->saveXml());
    }

    // What the reader adds to find the file's end is gone from what it returns, wherever recovery put it.
    public function testTheMarkerIsNotLeftInTheDocument(): void
    {
        $r = offprint_html_xml('<html xmlns="http://www.w3.org/1999/xhtml"><body><form action="/a"><input name="m"/></form><p>unclosed</body></html>');
        $this->assertInstanceOf(Dom\XMLDocument::class, $r);
        $this->assertSame(1, $r->getElementsByTagNameNS(OFFPRINT_HTML_NS, 'form')->length);
        $this->assertNoComment($r);
        $this->assertStringNotContainsString('<!--', $r->saveXml());
        // and a file's own comment is kept
        $own = offprint_html_xml('<svg xmlns="http://www.w3.org/2000/svg"><!-- drawn by hand --></svg>');
        $this->assertInstanceOf(Dom\XMLDocument::class, $own);
        $this->assertSame('<svg xmlns="http://www.w3.org/2000/svg"><!-- drawn by hand --></svg>', $own->saveXml($own->documentElement));
    }

    private function assertNoComment(Dom\Node $doc): void
    {
        $comments = 0;
        for ($n = $doc->firstChild; null !== $n;) {
            if ($n instanceof Dom\Comment) { $comments++; }
            if (null !== $n->firstChild) { $n = $n->firstChild; continue; }
            while (null !== $n && null === $n->nextSibling) { $n = $n->parentNode; }
            $n = $n?->nextSibling;
        }
        $this->assertSame(0, $comments);
    }

    public static function collecting(): array
    {
        return ['the caller keeps no errors' => [false], 'the caller keeps its own' => [true]];
    }

    #[DataProvider('collecting')]
    public function testLibxmlsComplaintsNeverReachTheOutputAndAreNotLeftBehind(bool $collecting): void
    {
        // An entity whose form has no namespace: libxml complains of it as a PHP notice, whatever the flags say.
        $was = libxml_use_internal_errors($collecting);
        try {
            $r = offprint_html_xml('<!DOCTYPE html [<!ENTITY f "<form/>">]><html xmlns="http://www.w3.org/1999/xhtml"><body>&f;</body></html>');
            $this->assertSame('subset', $r);
            $this->assertSame([], libxml_get_errors());
            $this->assertSame($collecting, libxml_use_internal_errors(null));
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($was);
        }
    }

    // Work in step with size: measured against one parse of the same page, so the machine's speed doesn't matter. Each
    // runs in a process of its own, which can be given the memory such a page takes (about 600 MB at its peak), and whose
    // allocator holds nothing from earlier tests.

    /** One parse with its serialization, and one probed parse, of $page: the yardstick, in seconds. */
    private static function base(string $page, array $starts, array $ends, bool $eof): float
    {
        $t = microtime(true);
        $saved = offprint_html_parse($page)->saveHtml();
        $p = offprint_html_probed($page, $saved, $starts, $ends, $eof);
        $took = microtime(true) - $t;
        self::assertNotNull($p);
        return $took;
    }

    #[RunInSeparateProcess]
    public function testTheReadingsOfAPageOfManyNoscriptsTakeTimeInStepWithItsSize(): void
    {
        ini_set('memory_limit', '1024M');
        $page = self::B . str_repeat('<noscript><img src="/a.png" alt=""></noscript>', 60000);
        $base = self::base($page, ['noscript'], [], false);
        $t = microtime(true);
        $r = offprint_html_readings($page);
        $took = microtime(true) - $t;
        $this->assertSame('', $r['why']);
        $this->assertNotNull($r['scripting']);
        unset($r);
        $this->assertLessThan(8 * $base, $took, sprintf('%.1f times one parse and one probed parse', $took / $base));
    }

    #[RunInSeparateProcess]
    public function testTheStructureOfAPageOfManyFormsAndTemplatesTakesTimeInStepWithItsSize(): void
    {
        ini_set('memory_limit', '1024M');
        $page = self::B . str_repeat('<form action="/s"><input name="s"></form><template><p>x</p></template>', 100000);
        $base = self::base($page, ['form', 'template'], ['form', 'template'], true);
        $plain = offprint_html_readings($page)['plain'];
        $t = microtime(true);
        $s = offprint_html_structure($plain);
        $took = microtime(true) - $t;
        $this->assertSame([], $s['why']);
        $this->assertCount(100000, $s['templates']);
        unset($s, $plain);
        $this->assertLessThan(8 * $base, $took, sprintf('%.1f times one parse and one probed parse', $took / $base));
    }
}
