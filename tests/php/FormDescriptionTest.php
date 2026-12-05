<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Offprint\Form_Description;
use Offprint\Forms;

/**
 * A form's description, contract 1: what a forms plugin's integration says of one of its forms, held to its rules, and
 * the block a page carries it in. No WordPress function is used; the hooks that take a description are in tests/e2e.sh.
 */
final class FormDescriptionTest extends TestCase
{
    /** Stands for a member taken out. */
    private const GONE = "\0gone";

    /** The design's example (section 5.3), with every one of the plugin's words. */
    private static function example(): array
    {
        return [
            'handler' => 'my-forms',
            'form' => '3',
            'contract' => 1,
            'fields' => [
                ['name' => 'input_1.3', 'label' => 'First name', 'type' => 'line', 'required' => true, 'max' => 255],
                ['name' => 'input_2', 'label' => 'Email', 'type' => 'email', 'required' => true],
                ['name' => 'input_4', 'label' => 'Message', 'type' => 'text', 'required' => true, 'max' => 2000],
                ['name' => 'input_5', 'label' => 'Topic', 'type' => 'one-of', 'options' => ['a', 'b', 'c']],
            ],
            'says' => [
                'required' => 'This field is required.',
                'email' => 'The email address entered is invalid.',
                'url' => 'Enter a whole web address.',
                'number' => 'Enter a number.',
                'long' => 'This is longer than it may be.',
                'choice' => 'Choose one of the options.',
                'mismatch' => 'These two do not match.',
                'sending' => 'Sending…',
                'failed' => 'It could not be sent. Try again in a moment.',
            ],
            'marks' => ['field_error' => 'my-forms-error', 'message' => 'my-forms-message'],
            'confirmation' => ['type' => 'message'],
        ];
    }

    /** The example with the member at $path replaced by $value (or taken out, for GONE). */
    private static function with(array $path, mixed $value, ?array $d = null): array
    {
        $d ??= self::example();
        $at = &$d;
        $last = array_pop($path);
        foreach ($path as $key) {
            $at = &$at[$key];
        }
        if ($value === self::GONE) {
            unset($at[$last]);
        } else {
            $at[$last] = $value;
        }
        return $d;
    }

    /** The JSON a block holds, as it was written. */
    private static function json_of(string $block): string
    {
        return substr($block, strpos($block, '>') + 1, -strlen('</script>'));
    }

    public function testTheDesignsExamplePassesAsItIs(): void
    {
        $this->assertSame(self::example(), Form_Description::checked(self::example()));
    }

    public function testItsKeysComeBackInOneOrderWhateverOrderTheyCameIn(): void
    {
        $d = self::example();
        $shuffled = ['confirmation' => $d['confirmation'], 'marks' => array_reverse($d['marks']), 'says' => array_reverse($d['says']),
            'fields' => array_map(fn ($f) => array_reverse($f, true), $d['fields']), 'contract' => 1, 'form' => '3', 'handler' => 'my-forms'];
        $this->assertSame(self::example(), Form_Description::checked($shuffled));
    }

    public function testMarksMayBeLeftOut(): void
    {
        $d = self::with(['marks'], self::GONE);
        $this->assertSame($d, Form_Description::checked($d));
        $this->assertArrayNotHasKey('marks', Form_Description::checked($d));
    }

    /**
     * A mark is 1 to 4 class names, one space apart: a forms plugin's theme may style a message only when it has two
     * (Gravity Forms colours one that is both gfield_description and gfield_validation_message).
     */
    public function testAMarkMayBeUpToFourClassNamesOneSpaceApart(): void
    {
        $two = self::with(['marks'], ['field_error' => 'gfield_error has-error', 'message' => 'gfield_description gfield_validation_message']);
        $this->assertSame($two, Form_Description::checked($two));
        $four = self::with(['marks', 'message'], 'a b-c _d ' . str_repeat('e', 61));
        $this->assertSame($four, Form_Description::checked($four));
    }

    public function testEveryTypeOfFieldPasses(): void
    {
        $d = self::with(['fields'], [
            ['inputs' => ['input_1.3', 'input_1.6'], 'label' => 'Name', 'type' => 'line', 'required' => true, 'max' => 255, 'container' => 'field_3_1', 'message_at' => 'after-label'],
            ['name' => 'input_2', 'label' => 'Email', 'type' => 'email', 'container' => 'field_3_2', 'message_at' => 'end'],
            ['name' => 'input_3', 'label' => 'Message', 'type' => 'text', 'max' => 30000],
            ['name' => 'input_4', 'label' => 'Site', 'type' => 'url', 'max' => 1],
            ['name' => 'input_5', 'label' => 'Phone', 'type' => 'tel'],
            ['name' => 'input_6', 'label' => 'How many', 'type' => 'number', 'min' => -2.5, 'max' => 10],
            ['name' => 'input_7', 'label' => 'Topic', 'type' => 'one-of', 'required' => false],
            ['inputs' => ['input_8.1', 'input_8.2'], 'label' => 'Topics', 'type' => 'any-of', 'required' => true],
            ['name' => 'input_9', 'label' => 'Topic again', 'type' => 'one-of', 'options' => array_map('strval', range(1, 500))],
            ['name' => 'input_10', 'label' => '', 'type' => 'check', 'required' => true],
            ['inputs' => ['input_11', 'input_11_2'], 'label' => 'Email, again', 'type' => 'same-as', 'container' => 'a:b.c-d_e'],
        ]);
        $this->assertSame($d, Form_Description::checked($d));
    }

    public function testAConfirmationMayRedirectToAPathOfTheSite(): void
    {
        foreach (['/thanks/', '/thanks/?from=contact'] as $path) {
            $d = self::with(['confirmation'], ['type' => 'redirect', 'to' => $path]);
            $this->assertSame($d, Form_Description::checked($d));
        }
    }

    public function testTwoHundredFieldsPass(): void
    {
        $d = self::with(['fields'], array_map(fn ($i) => ['name' => "input_$i", 'label' => "Field $i", 'type' => 'line'], range(1, 200)));
        $this->assertSame($d, Form_Description::checked($d));
    }

    /** $names names in all: one field of 100 inputs, and a field of one name for each of the rest. */
    private static function with_inputs(int $names): array
    {
        $fields = [['inputs' => array_map(fn ($i) => "input_0_$i", range(1, 100)), 'label' => 'Many', 'type' => 'any-of']];
        foreach (range(1, $names - 100) as $i) {
            $fields[] = ['name' => "input_$i", 'label' => "Field $i", 'type' => 'line'];
        }
        return self::with(['fields'], $fields);
    }

    public function testTwoHundredInputsInAllPass(): void
    {
        $d = self::with_inputs(200);
        $this->assertSame($d, Form_Description::checked($d));
    }

    /**
     * One case for each rule of contract 1, and the reason it is refused with: no two rules share a reason.
     *
     * @return array<string, array{0: array|string|null, 1: string}>
     */
    public static function eachRule(): array
    {
        $number = ['name' => 'input_9', 'label' => 'How many', 'type' => 'number'];
        return [
            'not an object' => ['a description', 'it is not an object'],
            'a key a description does not have' => [self::with(['colour'], 'red'), 'it has a key a description does not have'],
            'a key it must have, missing' => [self::with(['says'], self::GONE), 'it lacks a key a description has'],
            'a handler that is not a name' => [self::with(['handler'], 'My Forms'), 'its handler is not a name'],
            'a form that is not a name' => [self::with(['form'], '3 4'), 'its form is not a name'],
            'another contract' => [self::with(['contract'], 2), 'it is for a contract other than 1'],
            'no fields' => [self::with(['fields'], []), 'its fields are not a list of 1 to 200'],
            'a field that is not an object' => [self::with(['fields', 0], 'input_1'), 'a field is not an object'],
            'a field with a key a field does not have' => [self::with(['fields', 0, 'colour'], 'red'), 'a field has a key a field does not have'],
            'a field with a name and inputs' => [self::with(['fields', 0, 'inputs'], ['input_1.3', 'input_1.6']), 'a field has both a name and inputs'],
            'a field with neither' => [self::with(['fields', 0, 'name'], self::GONE), 'a field has neither a name nor inputs'],
            'a name that is not one' => [self::with(['fields', 0, 'name'], 'input 1'), "a field's name is not one"],
            'one input' => [self::with(['fields', 1], ['inputs' => ['input_2'], 'label' => 'Email', 'type' => 'email']), "a field's inputs are not 2 to 100 distinct names"],
            'a label of two lines' => [self::with(['fields', 0, 'label'], "First\nname"), "a field's label is not one line of at most 200 bytes"],
            'a type this build does not have' => [self::with(['fields', 0, 'type'], 'date'), "a field's type is not one this Offprint knows"],
            'required that is not true or false' => [self::with(['fields', 0, 'required'], 'yes'), "a field's required is not true or false"],
            'a text max over 30000' => [self::with(['fields', 2, 'max'], 30001), "a field's max is not a whole number of characters from 1 to 30000"],
            "a number's min that is text" => [self::with(['fields', 1], $number + ['min' => '1']), "a field's min or max is not a number"],
            'a max on a choice' => [self::with(['fields', 3, 'max'], 3), 'a field has a min or max its type does not take'],
            'no options' => [self::with(['fields', 3, 'options'], []), "a field's options are not 1 to 500 strings"],
            'options on a line' => [self::with(['fields', 0, 'options'], ['a']), 'a field has options it does not take'],
            'a container that is not an id' => [self::with(['fields', 0, 'container'], '1field'), "a field's container is not an id"],
            'a message placed elsewhere' => [self::with(['fields', 0], ['name' => 'input_1.3', 'label' => 'First name', 'type' => 'line', 'container' => 'f', 'message_at' => 'before']), "a field's message_at is not after-label or end"],
            'a message placed with no container' => [self::with(['fields', 0, 'message_at'], 'end'), 'a field has a message_at and no container'],
            'a same-as of one name' => [self::with(['fields', 1, 'type'], 'same-as'), 'a same-as field does not have exactly two inputs'],
            'a name in two fields' => [self::with(['fields', 1, 'name'], 'input_1.3'), 'a name is in two fields'],
            'says that lack one' => [self::with(['says', 'failed'], self::GONE), 'its says are not exactly required, email, url, number, long, choice, mismatch, sending and failed'],
            'a says that is empty' => [self::with(['says', 'failed'], ''), 'one of its says is not one line of 1 to 300 bytes'],
            'marks that lack one' => [self::with(['marks', 'message'], self::GONE), 'its marks are not a field_error and a message'],
            'a mark that is not a class name' => [self::with(['marks', 'message'], 'my.forms'), 'one of its marks is not 1 to 4 class names, one space apart'],
            'a confirmation of another type' => [self::with(['confirmation'], ['type' => 'page']), 'its confirmation is not a message or a redirect'],
            'a redirect to another site' => [self::with(['confirmation'], ['type' => 'redirect', 'to' => 'https://example.com/']), "its confirmation's path is not a path on the site"],
            'more inputs in all than a submission takes' => [self::with_inputs(201), 'it names more than 200 inputs in all'],
            'longer than a description may be' => [
                self::with(['fields', 3, 'options'], array_map(fn ($i) => str_pad((string) $i, 200, 'x'), range(1, 500))),
                'it is longer than a description may be',
            ],
        ];
    }

    #[DataProvider('eachRule')]
    public function testEachRuleRefuses(mixed $d, string $why): void
    {
        $this->assertSame($why, Form_Description::checked($d));
    }

    public function testNoTwoRulesShareAReason(): void
    {
        $reasons = array_column(self::eachRule(), 1);
        $this->assertSame(count($reasons), count(array_unique($reasons)));
    }

    /** @return array<string, array{0: mixed, 1: string}> More shapes each rule refuses, each with its rule's reason. */
    public static function moreRefusals(): array
    {
        $line = fn (string $name) => ['name' => $name, 'label' => 'A', 'type' => 'line'];
        return [
            'null' => [null, 'it is not an object'],
            'a list' => [[1, 2], 'it has a key a description does not have'],
            'no handler' => [self::with(['handler'], self::GONE), 'it lacks a key a description has'],
            'a handler too long' => [self::with(['handler'], str_repeat('a', 41)), 'its handler is not a name'],
            'a handler that is a number' => [self::with(['handler'], 3), 'its handler is not a name'],
            'a form with a colon' => [self::with(['form'], 'a:b'), 'its form is not a name'],
            'a form that is a number' => [self::with(['form'], 3), 'its form is not a name'],
            'the contract as text' => [self::with(['contract'], '1'), 'it is for a contract other than 1'],
            'the contract as true' => [self::with(['contract'], true), 'it is for a contract other than 1'],
            '201 fields' => [self::with(['fields'], array_map(fn ($i) => $line("input_$i"), range(1, 201))), 'its fields are not a list of 1 to 200'],
            'fields as an object' => [self::with(['fields'], ['a' => $line('input_1')]), 'its fields are not a list of 1 to 200'],
            'fields as text' => [self::with(['fields'], 'input_1'), 'its fields are not a list of 1 to 200'],
            'a name too long' => [self::with(['fields', 0, 'name'], str_repeat('a', 81)), "a field's name is not one"],
            'a name that is a number' => [self::with(['fields', 0, 'name'], 1), "a field's name is not one"],
            'inputs with one twice' => [self::with(['fields', 1], ['inputs' => ['a', 'b', 'a'], 'label' => 'E', 'type' => 'email']), "a field's inputs are not 2 to 100 distinct names"],
            '101 inputs' => [self::with(['fields', 1], ['inputs' => array_map(fn ($i) => "i$i", range(1, 101)), 'label' => 'E', 'type' => 'email']), "a field's inputs are not 2 to 100 distinct names"],
            'an input that is not a name' => [self::with(['fields', 1], ['inputs' => ['a', 'b c'], 'label' => 'E', 'type' => 'email']), "a field's inputs are not 2 to 100 distinct names"],
            'inputs as an object' => [self::with(['fields', 1], ['inputs' => ['x' => 'a', 'y' => 'b'], 'label' => 'E', 'type' => 'email']), "a field's inputs are not 2 to 100 distinct names"],
            'no label' => [self::with(['fields', 0, 'label'], self::GONE), "a field's label is not one line of at most 200 bytes"],
            'a label of 201 bytes' => [self::with(['fields', 0, 'label'], str_repeat('é', 100) . 'a'), "a field's label is not one line of at most 200 bytes"],
            'a label with a line separator' => [self::with(['fields', 0, 'label'], "First\u{2028}name"), "a field's label is not one line of at most 200 bytes"],
            'a label that turns the text around it' => [self::with(['fields', 0, 'label'], "First\u{202E}name"), "a field's label is not one line of at most 200 bytes"],
            'a label with a tab' => [self::with(['fields', 0, 'label'], "First\tname"), "a field's label is not one line of at most 200 bytes"],
            'a label that is not UTF-8' => [self::with(['fields', 0, 'label'], "First \xC3"), "a field's label is not one line of at most 200 bytes"],
            'no type' => [self::with(['fields', 0, 'type'], self::GONE), "a field's type is not one this Offprint knows"],
            'a type in capitals' => [self::with(['fields', 0, 'type'], 'Line'), "a field's type is not one this Offprint knows"],
            'required as 1' => [self::with(['fields', 0, 'required'], 1), "a field's required is not true or false"],
            'a text max of 0' => [self::with(['fields', 2, 'max'], 0), "a field's max is not a whole number of characters from 1 to 30000"],
            'a text max that is not whole' => [self::with(['fields', 2, 'max'], 1.5), "a field's max is not a whole number of characters from 1 to 30000"],
            'a min on a line' => [self::with(['fields', 0, 'min'], 1), 'a field has a min or max its type does not take'],
            'a max on a check' => [self::with(['fields', 3], ['name' => 'input_5', 'label' => 'Agree', 'type' => 'check', 'max' => 1]), 'a field has a min or max its type does not take'],
            "a number's max that is true" => [self::with(['fields', 3], ['name' => 'input_5', 'label' => 'N', 'type' => 'number', 'max' => true]), "a field's min or max is not a number"],
            "a number's min that is infinite" => [self::with(['fields', 3], ['name' => 'input_5', 'label' => 'N', 'type' => 'number', 'min' => -INF]), "a field's min or max is not a number"],
            '501 options' => [self::with(['fields', 3, 'options'], array_map('strval', range(1, 501))), "a field's options are not 1 to 500 strings"],
            'an option that is a number' => [self::with(['fields', 3, 'options'], ['a', 2]), "a field's options are not 1 to 500 strings"],
            'an option that is not UTF-8' => [self::with(['fields', 3, 'options'], ["\xFF"]), "a field's options are not 1 to 500 strings"],
            'options as an object' => [self::with(['fields', 3, 'options'], ['x' => 'a']), "a field's options are not 1 to 500 strings"],
            // a choice of several is sent one string a name: one name for several choices would send only one of them
            'a choice of several with one name' => [self::with(['fields', 3], ['name' => 'colours', 'label' => 'Colours', 'type' => 'any-of', 'options' => ['red', 'blue']]), 'a choice of several has one name, not its inputs'],
            'a choice of several with one name and no options' => [self::with(['fields', 3], ['name' => 'colours', 'label' => 'Colours', 'type' => 'any-of']), 'a choice of several has one name, not its inputs'],
            'options on a choice of several inputs' => [self::with(['fields', 3], ['inputs' => ['input_5.1', 'input_5.2'], 'label' => 'T', 'type' => 'any-of', 'options' => ['a']]), 'a field has options it does not take'],
            'a container too long' => [self::with(['fields', 0, 'container'], 'f' . str_repeat('a', 81)), "a field's container is not an id"],
            'a container with a space' => [self::with(['fields', 0, 'container'], 'field 1'), "a field's container is not an id"],
            'a same-as of three' => [self::with(['fields', 1], ['inputs' => ['a', 'b', 'c'], 'label' => 'E', 'type' => 'same-as']), 'a same-as field does not have exactly two inputs'],
            'a name in another field\'s inputs' => [self::with(['fields', 1], ['inputs' => ['input_2', 'input_1.3'], 'label' => 'E', 'type' => 'same-as']), 'a name is in two fields'],
            'says with one more' => [self::with(['says', 'thanks'], 'Thanks.'), 'its says are not exactly required, email, url, number, long, choice, mismatch, sending and failed'],
            'says as text' => [self::with(['says'], 'This field is required.'), 'its says are not exactly required, email, url, number, long, choice, mismatch, sending and failed'],
            'a says of 301 bytes' => [self::with(['says', 'failed'], str_repeat('a', 301)), 'one of its says is not one line of 1 to 300 bytes'],
            'a says of two lines' => [self::with(['says', 'failed'], "It failed.\nTry again."), 'one of its says is not one line of 1 to 300 bytes'],
            'a says that is a number' => [self::with(['says', 'failed'], 404), 'one of its says is not one line of 1 to 300 bytes'],
            'marks with one more' => [self::with(['marks', 'form_error'], 'x'), 'its marks are not a field_error and a message'],
            'a mark that starts with a digit' => [self::with(['marks', 'field_error'], '1-error'), 'one of its marks is not 1 to 4 class names, one space apart'],
            'a mark too long' => [self::with(['marks', 'field_error'], str_repeat('a', 62)), 'one of its marks is not 1 to 4 class names, one space apart'],
            // 1 to 4 class names, each as one is, with one space between each and nothing before or after
            'a mark of five class names' => [self::with(['marks', 'message'], 'a b c d e'), 'one of its marks is not 1 to 4 class names, one space apart'],
            'a mark with two spaces between' => [self::with(['marks', 'message'], 'a  b'), 'one of its marks is not 1 to 4 class names, one space apart'],
            'a mark that starts with a space' => [self::with(['marks', 'message'], ' a b'), 'one of its marks is not 1 to 4 class names, one space apart'],
            'a mark that ends with a space' => [self::with(['marks', 'message'], 'a b '), 'one of its marks is not 1 to 4 class names, one space apart'],
            'a mark of two split by a tab' => [self::with(['marks', 'field_error'], "a\tb"), 'one of its marks is not 1 to 4 class names, one space apart'],
            'a mark of two split by a line end' => [self::with(['marks', 'field_error'], "a\nb"), 'one of its marks is not 1 to 4 class names, one space apart'],
            'a mark that ends with a line end' => [self::with(['marks', 'field_error'], "a\n"), 'one of its marks is not 1 to 4 class names, one space apart'],
            'a mark that is empty' => [self::with(['marks', 'field_error'], ''), 'one of its marks is not 1 to 4 class names, one space apart'],
            'a mark that is a space' => [self::with(['marks', 'field_error'], ' '), 'one of its marks is not 1 to 4 class names, one space apart'],
            'a mark whose second class is too long' => [self::with(['marks', 'message'], 'a ' . str_repeat('b', 62)), 'one of its marks is not 1 to 4 class names, one space apart'],
            'a mark whose second class starts with a digit' => [self::with(['marks', 'message'], 'a 1b'), 'one of its marks is not 1 to 4 class names, one space apart'],
            'a mark that is a list of class names' => [self::with(['marks', 'message'], ['a', 'b']), 'one of its marks is not 1 to 4 class names, one space apart'],
            'a message confirmation with an address' => [self::with(['confirmation'], ['type' => 'message', 'to' => '/thanks/']), 'its confirmation is not a message or a redirect'],
            'a redirect with no path' => [self::with(['confirmation'], ['type' => 'redirect']), 'its confirmation is not a message or a redirect'],
            'a redirect with one more key' => [self::with(['confirmation'], ['type' => 'redirect', 'to' => '/thanks/', 'after' => 3]), 'its confirmation is not a message or a redirect'],
            'a confirmation that is text' => [self::with(['confirmation'], 'message'), 'its confirmation is not a message or a redirect'],
            'a redirect to another host, schemeless' => [self::with(['confirmation'], ['type' => 'redirect', 'to' => '//example.com/']), "its confirmation's path is not a path on the site"],
            'a redirect to a relative path' => [self::with(['confirmation'], ['type' => 'redirect', 'to' => 'thanks/']), "its confirmation's path is not a path on the site"],
            'a redirect with a line end' => [self::with(['confirmation'], ['type' => 'redirect', 'to' => "/thanks/\n"]), "its confirmation's path is not a path on the site"],
            'a redirect of 501 bytes' => [self::with(['confirmation'], ['type' => 'redirect', 'to' => '/' . str_repeat('a', 500)]), "its confirmation's path is not a path on the site"],
            // a browser reads a backslash in an address's path as a slash, so each of these is another origin
            'a redirect with a backslash after the slash' => [self::with(['confirmation'], ['type' => 'redirect', 'to' => '/\example.org/']), "its confirmation's path is not a path on the site"],
            'a redirect with two backslashes after it' => [self::with(['confirmation'], ['type' => 'redirect', 'to' => '/\\\\example.org/']), "its confirmation's path is not a path on the site"],
            'a redirect with a backslash further on' => [self::with(['confirmation'], ['type' => 'redirect', 'to' => '/thanks/\\x']), "its confirmation's path is not a path on the site"],
            'a redirect to another host, as two slashes' => [self::with(['confirmation'], ['type' => 'redirect', 'to' => '//example.org/']), "its confirmation's path is not a path on the site"],
        ];
    }

    #[DataProvider('moreRefusals')]
    public function testMoreShapesAreRefused(mixed $d, string $why): void
    {
        $this->assertSame($why, Form_Description::checked($d));
    }

    public function testTheBlockIsJsonInAScriptNoBrowserRunsMarkedWithTheForm(): void
    {
        $block = Form_Description::block(Form_Description::checked(self::example()));
        $this->assertStringStartsWith('<script type="application/json" class="offprint-form" ' . Forms::MARK . '="my-forms:3">', $block);
        $this->assertStringEndsWith('</script>', $block);
        $this->assertSame(self::example(), json_decode(self::json_of($block), true));
    }

    public function testMarkupInADescriptionCanNotEndTheBlockOrBeginAnything(): void
    {
        $d = self::with(['fields', 0, 'label'], 'First <b>name</b> & </script><script>alert(1)</script>');
        $block = Form_Description::block(Form_Description::checked($d));
        $json = self::json_of($block);
        foreach (['<', '>', '&'] as $c) {
            $this->assertStringNotContainsString($c, $json);
        }
        $this->assertSame(1, substr_count($block, '</script>'));
        $this->assertStringContainsString('First \u003Cb\u003Ename\u003C/b\u003E \u0026 \u003C/script\u003E', $json);
        $this->assertSame($d, json_decode($json, true));
    }

    public function testAFormsNameIsItsHandlerAndItsForm(): void
    {
        $this->assertSame('my-forms:3', Form_Description::name('my-forms', '3'));
        $this->assertSame('a-0:Form_3-b', Form_Description::name('a-0', 'Form_3-b'));
        foreach ([['My-forms', '3'], ['my-forms', '3:4'], ['my forms', '3'], ['', '3'], ['my-forms', ''], [3, '3'], ['my-forms', 3], [null, null]] as [$handler, $form]) {
            $this->assertSame('', Form_Description::name($handler, $form));
        }
    }
}
