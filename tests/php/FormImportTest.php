<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Offprint\Form_Import;
use Offprint\Import;

/**
 * The parts of a form's import that use no WordPress function: reading the one line the Mac sends for a form, the one
 * line answered for what an integration gave back, and how an integration is asked (what it prints is no answer, and
 * neither is a throw). What needs a real WordPress (the filter asked as no user, an integration that exits, the same
 * submission twice, nobody answering) is in tests/e2e.sh.
 */
final class FormImportTest extends TestCase
{
    private const ID = '0123456789abcdef0123456789abcdef';

    /** A form's line as lib/pigeonhole.php writes it: these keys, in this order. */
    private static function line(array $over = [], array $fields = [], ?array $values = null): string
    {
        return json_encode($over + [
            'v' => 1, 'kind' => 'form', 'id' => self::ID, 'ts' => 1795000000, 'page' => '/contact/',
            'fields' => $fields + ['handler' => 'my-forms', 'form' => '3', 'hp' => '', 'elapsed' => 42,
                'values' => (object) ($values ?? ['input_1' => 'Ada', 'input_2' => 'ada@example.com', 'input_4' => ['news', 'events']])],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }

    public function testACheckedFormIsRead(): void
    {
        $this->assertSame(
            ['handler' => 'my-forms', 'form' => '3', 'id' => self::ID, 'ts' => 1795000000, 'page' => '/contact/',
                'values' => ['input_1' => 'Ada', 'input_2' => 'ada@example.com', 'input_4' => ['news', 'events']], 'hp' => '', 'elapsed' => 42],
            Form_Import::parse(self::line())
        );
    }

    public function testAFormWithNoValuesIsRead(): void
    {
        $this->assertSame([], Form_Import::parse(self::line([], [], []))['values']);
    }

    public function testValuesWithLineEndsAndTabsAreRead(): void
    {
        $this->assertSame("one\r\ntwo\tthree", Form_Import::parse(self::line([], [], ['input_3' => "one\r\ntwo\tthree"]))['values']['input_3']);
    }

    public function testANameThatIsAllDigitsIsKeptAsPhpKeepsIt(): void
    {
        // PHP makes such a name an integer key of the array: an integration reads it so (the filter's doc says this).
        $this->assertSame([7 => 'x', 'a.1' => 'y'], Form_Import::parse(self::line([], [], ['7' => 'x', 'a.1' => 'y']))['values']);
    }

    public function testTheMostAFormMayHaveIsRead(): void
    {
        $values = [];
        for ($i = 0; $i < 200; $i++) {
            $values[sprintf('n%079d', $i)] = $i === 0 ? array_fill(0, 100, 'x') : 'x';
        }
        $this->assertIsArray(Form_Import::parse(self::line([], [], $values)));
    }

    public static function notForms(): array
    {
        $many = [];
        for ($i = 0; $i < 201; $i++) {
            $many["n$i"] = 'x';
        }
        return [
            'junk' => ['junk'],
            'empty' => [''],
            'a list' => ['[1]'],
            'a comment' => [self::line(['kind' => 'comment'])],
            'a canary' => [self::line(['kind' => 'canary'])],
            'another version' => [self::line(['v' => 2])],
            'a key more' => [self::line(['more' => 1])],
            'a key less' => [preg_replace('/,"page":"\/contact\/"/', '', self::line())],
            'a bad id' => [self::line(['id' => 'x'])],
            'a time that is text' => [self::line(['ts' => '1795000000'])],
            'a page that is no path' => [self::line(['page' => 'https://example.com/'])],
            'a page of another origin' => [self::line(['page' => '//example.com/'])],
            'a page with a line end' => [self::line(['page' => "/a\n"])],
            'fields that is text' => [self::line(['fields' => 'x'])],
            'fields that is a list' => [self::line(['fields' => ['my-forms']])],
            'a field more' => [self::line([], ['more' => ''])],
            'a handler with a capital' => [self::line([], ['handler' => 'My-forms'])],
            'a handler too long' => [self::line([], ['handler' => str_repeat('a', 41)])],
            'a handler that is a number' => [self::line([], ['handler' => 7])],
            'a form with a space' => [self::line([], ['form' => '3 4'])],
            'a form that is a number' => [self::line([], ['form' => 3])],
            'a hidden field that is a number' => [self::line([], ['hp' => 0])],
            'a hidden field too long' => [self::line([], ['hp' => str_repeat('a', 201)])],
            'a hidden field with a line end' => [self::line([], ['hp' => "a\n"])],
            'a time taken that is text' => [self::line([], ['elapsed' => '42'])],
            'a negative time taken' => [self::line([], ['elapsed' => -1])],
            'values that is a list' => [self::line([], ['values' => ['a', 'b']])],
            'values that is text' => [self::line([], ['values' => 'a'])],
            'a name with a space' => [self::line([], [], ['input 1' => 'x'])],
            'a name too long' => [self::line([], [], [str_repeat('a', 81) => 'x'])],
            'more than 200 names' => [self::line([], [], $many)],
            'a value that is a number' => [self::line([], [], ['input_1' => 7])],
            'a value that is an object' => [self::line([], [], ['input_1' => (object) ['a' => 'b']])],
            'a list of more than 100' => [self::line([], [], ['input_1' => array_fill(0, 101, 'x')])],
            'a list holding a number' => [self::line([], [], ['input_1' => ['x', 7]])],
            'a list in a list' => [self::line([], [], ['input_1' => [['x']]])],
            'a value with a control character' => [self::line([], [], ['input_1' => "a\x07b"])],
            'a value with a line separator' => [self::line([], [], ['input_1' => "a\u{2028}b"])],
            'a value with a direction override' => [self::line([], [], ['input_1' => "a\u{202E}b"])],
            'a list holding a control character' => [self::line([], [], ['input_1' => ['ok', "a\x1bb"]])],
        ];
    }

    #[DataProvider('notForms')]
    public function testWhatIsNotACheckedFormIsRefused(string $json): void
    {
        $this->assertSame('it is not a checked form', Form_Import::parse($json));
    }

    public function testNoMoreThanASubmissionIsRead(): void
    {
        $this->assertSame('it is longer than a submission', Form_Import::parse(str_repeat(' ', Import::MAX_BYTES)));
    }

    public function testTheLongestLineTheMacSendsIsRead(): void
    {
        $short = self::line([], [], ['input_3' => 'x']);
        $line = self::line([], [], ['input_3' => str_repeat('x', 32768 - (strlen($short) - 1) + 1)]);
        $this->assertSame(32769, strlen($line));   // 32768 bytes and the line end
        $this->assertIsArray(Form_Import::parse($line));
    }

    public static function answers(): array
    {
        return [
            'imported, held' => [['result' => 'imported', 'ref' => 7, 'state' => 'hold'], 'imported 7 hold'],
            'imported, spam' => [['result' => 'imported', 'ref' => 7, 'state' => 'spam'], 'imported 7 spam'],
            'imported, a problem' => [['result' => 'imported', 'ref' => 7, 'state' => 'problem'], 'imported 7 problem'],
            'imported as entry 0' => [['result' => 'imported', 'ref' => 0, 'state' => 'hold'], 'imported 0 hold'],
            'imported, its keys in another order' => [['state' => 'hold', 'ref' => 7, 'result' => 'imported'], 'imported 7 hold'],
            'already' => [['result' => 'already', 'ref' => 7], 'already 7'],
            'refused' => [['result' => 'refused', 'why' => 'the form is gone'], 'refused the form is gone'],
            'refused, in every kind of character it may have' => [['result' => 'refused', 'why' => 'form_3: gone, or off - 2'], 'refused form_3: gone, or off - 2'],
            'refused, at its longest' => [['result' => 'refused', 'why' => str_repeat('a', 120)], 'refused ' . str_repeat('a', 120)],
            'nobody answered' => [null, 'unhandled'],
        ];
    }

    #[DataProvider('answers')]
    public function testAnAnswerBecomesItsLine(mixed $answer, string $line): void
    {
        $this->assertSame($line, Form_Import::line($answer));
    }

    public static function notAnswers(): array
    {
        return [
            'a ref of -1' => [['result' => 'imported', 'ref' => -1, 'state' => 'hold']],
            'a ref that is text' => [['result' => 'imported', 'ref' => '7', 'state' => 'hold']],
            'a ref that is a fraction' => [['result' => 'imported', 'ref' => 7.0, 'state' => 'hold']],
            'a ref that is true' => [['result' => 'imported', 'ref' => true, 'state' => 'hold']],
            'a state of publish' => [['result' => 'imported', 'ref' => 7, 'state' => 'publish']],
            'a state of trash' => [['result' => 'imported', 'ref' => 7, 'state' => 'trash']],
            'a state in capitals' => [['result' => 'imported', 'ref' => 7, 'state' => 'HOLD']],
            'imported with no state' => [['result' => 'imported', 'ref' => 7]],
            'imported with no ref' => [['result' => 'imported', 'state' => 'hold']],
            'imported with a key more' => [['result' => 'imported', 'ref' => 7, 'state' => 'hold', 'why' => 'x']],
            'imported with a numbered key more' => [['result' => 'imported', 'ref' => 7, 'state' => 'hold', 0 => 'x']],
            'already with a ref of -1' => [['result' => 'already', 'ref' => -1]],
            'already with a ref that is text' => [['result' => 'already', 'ref' => '7']],
            'already with a key more' => [['result' => 'already', 'ref' => 7, 'state' => 'hold']],
            'a why with a capital' => [['result' => 'refused', 'why' => 'The form is gone']],
            'a why with a line end' => [['result' => 'refused', 'why' => "gone\nimported 7 hold"]],
            'a why with markup' => [['result' => 'refused', 'why' => '<b>gone</b>']],
            'a why that is empty' => [['result' => 'refused', 'why' => '']],
            'a why too long' => [['result' => 'refused', 'why' => str_repeat('a', 121)]],
            'a why that is not text' => [['result' => 'refused', 'why' => 7]],
            'refused with a key more' => [['result' => 'refused', 'why' => 'gone', 'ref' => 7]],
            'a result this Offprint does not know' => [['result' => 'unhandled']],
            'a result in capitals' => [['result' => 'Already', 'ref' => 7]],
            'an empty array' => [[]],
            'a list' => [['imported', 7, 'hold']],
            'the line itself' => ['imported 7 hold'],
            'unhandled as text' => ['unhandled'],
            'false' => [false],
            'true' => [true],
            'a number' => [7],
            'an object' => [(object) ['result' => 'already', 'ref' => 7]],
        ];
    }

    #[DataProvider('notAnswers')]
    public function testAnythingElseIsNoAnswer(mixed $answer): void
    {
        $this->assertSame('', Form_Import::line($answer));
    }

    public function testWhatAnIntegrationGivesBackIsAnswered(): void
    {
        $this->assertSame('already 4', Form_Import::ask(static fn () => ['result' => 'already', 'ref' => 4]));
        $this->assertSame('unhandled', Form_Import::ask(static fn () => null));
        $this->assertSame('', Form_Import::ask(static fn () => 'imported 4 hold'));
    }

    public function testWhatAnIntegrationPrintsIsNeverPrinted(): void
    {
        // Printed, it could be the last line bin/collect reads: a line of an answer's shape that no answer made.
        $this->expectOutputString('');
        $this->assertSame('unhandled', Form_Import::ask(static function () {
            echo "imported 9 hold\n";
            return null;
        }));
    }

    public function testBuffersAnIntegrationLeavesOpenArePrintedFromNever(): void
    {
        $this->expectOutputString('');
        $level = ob_get_level();
        $this->assertSame('unhandled', Form_Import::ask(static function () {
            ob_start();
            ob_start();
            echo "imported 9 hold\n";
            return null;
        }));
        $this->assertSame($level, ob_get_level());
    }

    public function testABufferAnIntegrationFlushesIsPrintedFromNever(): void
    {
        $this->expectOutputString('');
        $this->assertSame('unhandled', Form_Import::ask(static function () {
            echo "imported 9 hold\n";
            ob_end_flush();
            return null;
        }));
    }

    public function testAnIntegrationThatThrowsIsNoAnswer(): void
    {
        $this->expectOutputString('');
        $this->assertSame('', Form_Import::ask(static function () {
            echo "imported 9 hold\n";
            throw new RuntimeException('imported 9 hold');
        }));
        $this->assertSame('', Form_Import::ask(static function () {
            throw new TypeError('x');
        }));
    }
}
