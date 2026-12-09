<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Offprint\Search;
use Offprint\Search_Forms;

/**
 * R35: search needs WordPress 6.5's tag processor (next_token() and paused_at_incomplete_token()). Where the class or
 * either method is missing, the guard says so, and every reading that needs them fails closed instead of fataling.
 * Each case runs in a process of its own: it declares a global class.
 */
final class SearchTagProcessorTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_no_tag_processor_at_all_is_not_enough(): void
    {
        $this->assertFalse(Search::tag_processor_reads());
        $this->assertSame('', Search::refused(''));
        $this->assertNotSame('', Search::refused('<p>x</p>'));
        $this->assertSame('<form></form>', Search_Forms::point('<form></form>', 'https://www.example.com/', 'https://www.example.com'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a_tag_processor_of_6_4_is_not_enough(): void
    {
        eval('class WP_HTML_Tag_Processor { public function __construct($h) {} public function next_tag($q = null) { return false; } }');
        $this->assertFalse(Search::tag_processor_reads());
        $this->assertNotSame('', Search::refused('<p>x</p>'));
        $this->assertSame('<form></form>', Search_Forms::point('<form></form>', 'https://www.example.com/', 'https://www.example.com'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_one_with_both_methods_is_enough(): void
    {
        eval('class WP_HTML_Tag_Processor { public function next_token() { return false; } public function paused_at_incomplete_token() { return false; } }');
        $this->assertTrue(Search::tag_processor_reads());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_one_with_only_one_method_is_not(): void
    {
        eval('class WP_HTML_Tag_Processor { public function next_token() { return false; } }');
        $this->assertFalse(Search::tag_processor_reads());
    }

    /** R35: Forms::form_tag() prints no form (as for any form it can't read) where the tag processor can't say it stopped short. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a_forms_plugins_form_is_not_printed_on_6_4(): void
    {
        define('OFFPRINT_PIGEONHOLE_PATH', '/ph-example');
        define('OFFPRINT_PIGEONHOLE_RECIPIENTS', 'age1' . str_repeat('q', 58));
        eval('class WP_HTML_Tag_Processor { public function __construct($h) {} public function next_tag($q = null) { return false; } }');
        $this->assertSame('', Offprint\Forms::form_tag('<form method="post">', 'my-forms', '3'));
    }
}
