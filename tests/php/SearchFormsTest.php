<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Offprint\Search_Forms;

/**
 * Search_Forms: which form on an exported page is a search form (and so is pointed at /search/), and what it sends
 * besides the words. Pure: no WordPress function.
 */
final class SearchFormsTest extends TestCase
{
    private const O = 'https://www.example.com';

    /** @return array<string, array{string, string, string, array<int, string>, bool}> */
    public static function forms(): array
    {
        $s = ['s'];
        return [
            'core: GET to the home, an s control' => ['get', self::O . '/', self::O . '/a/', $s, true],
            'no method is GET' => ['', self::O . '/', self::O . '/a/', $s, true],
            'a method in capitals, with spaces' => [" GET\n", self::O . '/', self::O . '/a/', $s, true],
            'the home without its slash' => ['get', self::O, self::O . '/a/', $s, true],
            'the home with a query' => ['get', self::O . '/?x=1', self::O . '/a/', $s, true],
            'the home with a fragment' => ['get', self::O . '/#top', self::O . '/a/', $s, true],
            'the home in another case of its host' => ['get', 'https://WWW.example.com/', self::O . '/a/', $s, true],
            'a relative action, one level up' => ['get', '../', self::O . '/a/', $s, true],
            'a path action' => ['get', '/', self::O . '/a/b/', $s, true],
            'no action, on the home page' => ['get', '', self::O . '/', $s, true],
            'no action, on the home page with a query' => ['get', '', self::O . '/?s=x', $s, true],
            'extra fields do not stop it being one' => ['get', self::O . '/', self::O . '/a/', ['post_type', 's', 'lang'], true],
            'no action, on another page' => ['get', '', self::O . '/a/', $s, false],
            'POST' => ['post', self::O . '/', self::O . '/a/', $s, false],
            'dialog' => ['dialog', self::O . '/', self::O . '/a/', $s, false],
            'an unknown method is GET, but is not the tool\'s to say so' => ['put', self::O . '/', self::O . '/a/', $s, false],
            'another page of the site' => ['get', self::O . '/find/', self::O . '/a/', $s, false],
            'the search page itself, already' => ['get', self::O . '/search/', self::O . '/a/', $s, false],
            'another site' => ['get', 'https://other.example.net/', self::O . '/a/', $s, false],
            'the same host over http' => ['get', 'http://www.example.com/', self::O . '/a/', $s, false],
            'a port' => ['get', 'https://www.example.com:8443/', self::O . '/a/', $s, false],
            'no control named s' => ['get', self::O . '/', self::O . '/a/', ['q'], false],
            'no control at all' => ['get', self::O . '/', self::O . '/a/', [], false],
            'a control named S' => ['get', self::O . '/', self::O . '/a/', ['S'], false],
            'a script address' => ['get', 'javascript:alert(1)', self::O . '/a/', $s, false],
            'a mailto address' => ['get', 'mailto:a@example.com', self::O . '/a/', $s, false],
        ];
    }

    /** @param array<int, string> $names */
    #[DataProvider('forms')]
    public function test_which_form_is_a_search_form(string $method, string $action, string $page, array $names, bool $expected): void
    {
        $this->assertSame($expected, Search_Forms::is_search_form($method, $action, $page, self::O, $names));
    }

    public function test_the_page_the_action_is_read_against_may_be_a_version_address(): void
    {
        $this->assertTrue(Search_Forms::is_search_form('get', 'page/2/', self::O . '/?query-page=2', self::O, ['s']) === false);
        $this->assertTrue(Search_Forms::is_search_form('get', '?x=1', self::O . '/', self::O, ['s']));
    }

    public function test_the_extra_fields_are_the_names_other_than_s_once_each_in_order(): void
    {
        $this->assertSame([], Search_Forms::extra_fields(['s']));
        $this->assertSame([], Search_Forms::extra_fields([]));
        $this->assertSame(['post_type', 'lang'], Search_Forms::extra_fields(['post_type', 's', 'lang', 'post_type', 's']));
        $this->assertSame(['S'], Search_Forms::extra_fields(['S', 's']));
    }

    public function test_a_field_name_is_shown_in_plain_characters_and_cut_short(): void
    {
        $this->assertSame('post_type', Search_Forms::show_name('post_type'));
        $this->assertSame('a?b', Search_Forms::show_name("a\nb"));
        $this->assertSame('a?b', Search_Forms::show_name('a b'));
        $this->assertSame(str_repeat('x', 40) . '...', Search_Forms::show_name(str_repeat('x', 41)));
    }

    public function test_the_action_a_search_form_is_given_is_the_one_the_mac_accepts(): void
    {
        $this->assertSame('/search/', Search_Forms::ACTION);
    }
}
