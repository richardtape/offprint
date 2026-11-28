<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Offprint\Seeds;

/**
 * The addresses a plugin adds to where an export starts (the filter offprint_export_addresses), as Seeds::extra() takes
 * them, each already written on the public origin. Asking WordPress (Seeds::from_wordpress, which writes them there
 * first) needs a real WordPress: tests/e2e.sh.
 */
final class SeedsTest extends TestCase
{
    private const O = 'https://www.example.com';

    public function testAddressesOnTheOriginAreKeptInOrderAndOnceEach(): void
    {
        $this->assertSame([
            self::O . '/wp-content/plugins/my-forms/chunk-2.js',
            self::O . '/wp-content/plugins/my-forms/chunk-1.js?ver=1.2',
            self::O . '/',
        ], Seeds::extra([
            self::O . '/wp-content/plugins/my-forms/chunk-2.js',
            self::O . '/wp-content/plugins/my-forms/chunk-1.js?ver=1.2',
            self::O . '/wp-content/plugins/my-forms/chunk-2.js',
            'x' => self::O . '/',
        ], self::O . '/'));
    }

    public function testAnythingElseIsDropped(): void
    {
        $this->assertSame([self::O . '/kept.js'], Seeds::extra([
            'https://other.example.org/wp-content/plugins/my-forms/chunk.js', // another host
            'https://www.example.com.example.org/chunk.js',                   // a host that only starts with this one's
            'https://www.example.com@other.example.org/chunk.js',             // this one's as a user name
            'https://www.example.com:8443/chunk.js',                          // another port
            'http://www.example.com/chunk.js',                                // another scheme
            self::O,                                                          // no path
            '/wp-content/plugins/my-forms/chunk.js',                          // relative
            '//www.example.com/chunk.js',                                     // schemeless
            'chunk.js',
            self::O . "/chunk.js\nWarning: forged",                           // a line end: it is no address
            self::O . '/a chunk.js',                                          // nor with a space
            self::O . "/chunk.js\0",
            42,
            null,
            [self::O . '/nested.js'],
            self::O . '/kept.js',
        ], self::O));
    }

    public function testWhatIsNotAListGivesNone(): void
    {
        $this->assertSame([], Seeds::extra(self::O . '/chunk.js', self::O));
        $this->assertSame([], Seeds::extra(null, self::O));
        $this->assertSame([], Seeds::extra([], self::O));
    }

    public function testAtMost2000AreTaken(): void
    {
        $given = array_map(fn ($i) => self::O . "/chunk-$i.js", range(1, 2001));
        $taken = Seeds::extra(array_merge([self::O . '/chunk-1.js'], $given), self::O);
        $this->assertCount(2000, $taken);
        $this->assertSame(self::O . '/chunk-2000.js', end($taken));
    }
}
