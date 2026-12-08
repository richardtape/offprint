<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Offprint\Forms;

/**
 * The parts of the forms contract's hooks that use no WordPress function: what a page keeps of the descriptions it is
 * given, the marks of forms it does not show, and a form's confirmation. The form's tag needs WordPress's HTML API, and
 * every hook a real WordPress: tests/e2e.sh.
 */
final class FormsTest extends TestCase
{
    protected function setUp(): void
    {
        Forms::reset();
    }

    protected function tearDown(): void
    {
        Forms::reset();
    }

    /** A good description of one of my-forms' forms. */
    private static function description(string $form = '3', array $over = []): array
    {
        return $over + [
            'handler' => 'my-forms', 'form' => $form, 'contract' => 1,
            'fields' => [['name' => 'input_1', 'label' => 'Name', 'type' => 'line', 'required' => true]],
            'says' => array_fill_keys(['required', 'email', 'url', 'number', 'long', 'choice', 'mismatch', 'sending', 'failed'], 'Words.'),
            'confirmation' => ['type' => 'message'],
        ];
    }

    private static function marks(): string
    {
        ob_start();
        Forms::print_unsupported();
        return (string) ob_get_clean();
    }

    private static function mark(string $form, string $why): string
    {
        return '<template data-offprint-form-unsupported="' . $form . '" data-why="' . $why . '"></template>' . "\n";
    }

    public function testADescriptionIsKeptOnceAFormInTheOrderGiven(): void
    {
        Forms::describe(self::description('3'));
        Forms::describe(self::description('5'));
        Forms::describe(self::description('3', ['says' => array_fill_keys(['required', 'email', 'url', 'number', 'long', 'choice', 'mismatch', 'sending', 'failed'], 'Other words.')]));
        $this->assertSame([self::description('3'), self::description('5')], Forms::described());
        $this->assertSame('', self::marks());
    }

    public function testAFailingDescriptionIsDroppedAndThePageSaysSo(): void
    {
        Forms::describe(self::description('3', ['contract' => 2]));
        $this->assertSame([], Forms::described());
        $this->assertSame(self::mark('my-forms:3', 'bad-description'), self::marks());
    }

    public function testAFailingDescriptionThatNamesNoFormLeavesNoMark(): void
    {
        foreach ([self::description('3 4', ['contract' => 2]), self::description('3', ['handler' => 'My Forms', 'contract' => 2]), 'a description', null, 3] as $bad) {
            Forms::describe($bad);
        }
        $this->assertSame([], Forms::described());
        $this->assertSame('', self::marks());
    }

    public function testAFormDescribedIsNeverAlsoMarkedForAFailingDescriptionOfTheSameForm(): void
    {
        Forms::describe(self::description('3'));
        Forms::describe(self::description('3', ['contract' => 2]));
        $this->assertSame([self::description('3')], Forms::described());
        $this->assertSame('', self::marks());
    }

    public function testAGoodDescriptionAfterAFailingOneTakesItsMarkAway(): void
    {
        Forms::describe(self::description('3', ['contract' => 2]));
        Forms::describe(self::description('5', ['contract' => 2]));
        Forms::describe(self::description('3'));
        $this->assertSame([self::description('3')], Forms::described());
        $this->assertSame(self::mark('my-forms:5', 'bad-description'), self::marks());
    }

    public function testAFormDescribedIsNeverAlsoMarkedAsNotShownEitherWay(): void
    {
        Forms::describe(self::description('3'));
        Forms::unsupported('my-forms', '3', 'has-a-captcha');
        Forms::unsupported('my-forms', '5', 'has-a-captcha');
        Forms::describe(self::description('5'));
        $this->assertSame([self::description('3'), self::description('5')], Forms::described());
        $this->assertSame('', self::marks());
    }

    public function testAFormNotShownIsMarkedOnceWithTheFirstWhy(): void
    {
        Forms::unsupported('my-forms', '4', 'has-a-captcha');
        Forms::unsupported('my-forms', '4', 'takes-a-payment');
        Forms::unsupported('my-forms', '6', 'a-0');
        $this->assertSame(self::mark('my-forms:4', 'has-a-captcha') . self::mark('my-forms:6', 'a-0'), self::marks());
    }

    public function testAWhyThatIsNotWordsAndDashesIsTheFixedWordAndNeverTheIntegrations(): void
    {
        $forms = ['Has a captcha', 'x" onload="alert(1)', '', str_repeat('a', 61), null, 7];
        foreach ($forms as $i => $why) {
            Forms::unsupported('my-forms', "w$i", $why);
        }
        $expected = '';
        foreach (array_keys($forms) as $i) {
            $expected .= self::mark("my-forms:w$i", 'unsupported');
        }
        $this->assertSame($expected, self::marks());
    }

    public function testAFormThatIsNotNamedIsNotMarked(): void
    {
        foreach ([['My-forms', '4'], ['my-forms', '4:5'], ['', '4'], ['my-forms', ''], [null, '4'], ['my-forms', 4]] as [$handler, $form]) {
            Forms::unsupported($handler, $form, 'has-a-captcha');
        }
        $this->assertSame('', self::marks());
    }

    public function testAConfirmationIsHiddenAndMarkedWithItsForm(): void
    {
        $this->assertSame(
            '<div hidden data-offprint-form-confirmation="my-forms:3"><p>Thanks.</p></div>',
            Forms::confirmation('<p>Thanks.</p>', 'my-forms', '3')
        );
    }

    public function testAConfirmationOfAFormThatIsNotNamedIsNothing(): void
    {
        $this->assertSame('', Forms::confirmation('<p>Thanks.</p>', 'My Forms', '3'));
        $this->assertSame('', Forms::confirmation('<p>Thanks.</p>', 'my-forms', '3 4'));
        $this->assertSame('', Forms::confirmation(['<p>Thanks.</p>'], 'my-forms', '3'));
        $this->assertSame('', Forms::confirmation(null, 'my-forms', '3'));
    }

    public function testAPageStartsWithNone(): void
    {
        Forms::describe(self::description('3'));
        Forms::unsupported('my-forms', '4', 'has-a-captcha');
        Forms::reset();
        $this->assertSame([], Forms::described());
        $this->assertSame('', self::marks());
    }
    public function testOnAPageThatPrintsNoFormNothingIsKeptMarkedOrConfirmed(): void
    {
        // Search's pages (Search::answer()): a form there would be inserted by search's script, past every check a
        // page's forms get, so none is printed, as in a feed; and nothing is said of one either.
        Forms::print_none();
        Forms::describe(self::description('3'));
        Forms::describe(self::description('5', ['contract' => 2]));
        Forms::unsupported('my-forms', '4', 'has-a-captcha');
        $this->assertSame([], Forms::described());
        $this->assertSame('', self::marks());
        $this->assertSame('', Forms::confirmation('<p>Thanks.</p>', 'my-forms', '3'));
        $this->assertSame('', Forms::form_tag('<form method="post">', 'my-forms', '3'));
    }

    public function testAPageStartsPrintingForms(): void
    {
        Forms::print_none();
        Forms::reset();
        Forms::describe(self::description('3'));
        $this->assertSame([self::description('3')], Forms::described());
        $this->assertSame('<div hidden data-offprint-form-confirmation="my-forms:3"><p>Thanks.</p></div>', Forms::confirmation('<p>Thanks.</p>', 'my-forms', '3'));
    }
}
