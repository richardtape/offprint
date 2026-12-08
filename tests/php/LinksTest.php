<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Offprint\Links;

final class LinksTest extends TestCase
{
    private const B = 'https://blog.example.com/dir/page/';

    private function has(array $found, string ...$urls): void
    {
        foreach ($urls as $u) {
            $this->assertContains($u, $found);
        }
    }

    public function test_html_elements(): void
    {
        $html = '<html><head><link rel="stylesheet" href="/s.css?ver=1"><link rel="modulepreload" href="m.js">
<script src="/a.js"></script>
<script type="importmap">{"imports":{"x":"/imp/x.js","y":"https://blog.example.com/imp/y.js"}}</script>
<style>body{background:url(/bg.png)} @import "/st.css";</style></head>
<body><a href="../up/">u</a><img src="i.jpg" srcset="a.jpg 1x, b.jpg 2x">
<picture><source srcset="/p1.webp 100w, /p2.webp 200w"><source src="/s.mp4"></picture>
<video src="v.mp4" poster="/poster.jpg"></video><audio src="/au.mp3"></audio>
<div style="background:url(\'/inline.png\')"></div></body></html>';
        $f = Links::from_html($html, self::B);
        $this->has($f,
            'https://blog.example.com/s.css?ver=1',
            'https://blog.example.com/dir/page/m.js',
            'https://blog.example.com/a.js',
            'https://blog.example.com/imp/x.js',
            'https://blog.example.com/imp/y.js',
            'https://blog.example.com/bg.png',
            'https://blog.example.com/st.css',
            'https://blog.example.com/dir/up/',
            'https://blog.example.com/dir/page/i.jpg',
            'https://blog.example.com/dir/page/a.jpg',
            'https://blog.example.com/dir/page/b.jpg',
            'https://blog.example.com/p1.webp',
            'https://blog.example.com/p2.webp',
            'https://blog.example.com/s.mp4',
            'https://blog.example.com/dir/page/v.mp4',
            'https://blog.example.com/poster.jpg',
            'https://blog.example.com/au.mp3',
            'https://blog.example.com/inline.png',
        );
    }

    public function test_srcset_with_encoded_name_and_w_descriptors(): void
    {
        $f = Links::from_html('<img srcset="a.jpg 1x, b%20c.jpg 2x, d.jpg 300w">', self::B);
        $this->assertSame([
            'https://blog.example.com/dir/page/a.jpg',
            'https://blog.example.com/dir/page/b%20c.jpg',
            'https://blog.example.com/dir/page/d.jpg',
        ], $f);
    }

    public function test_skips_non_http_and_fragments_and_dedupes(): void
    {
        $html = '<a href="#top">1</a><a href="mailto:a@b.c">2</a><a href="tel:123">3</a>
<a href="javascript:void(0)">4</a><img src="data:image/png;base64,AAAA">
<a href="/x/#one">5</a><a href="/x/#two">6</a><a href="https://example.com/o">7</a>';
        $this->assertSame([
            'https://blog.example.com/x/',
            'https://example.com/o',
        ], Links::from_html($html, self::B));
    }

    public function test_base_href_is_respected(): void
    {
        $html = '<head><base href="https://blog.example.com/other/"></head><a href="z/">z</a>';
        $this->assertSame(['https://blog.example.com/other/z/'], Links::from_html($html, self::B));
    }

    public function test_malformed_html5_and_utf8(): void
    {
        $html = '<!DOCTYPE html><main><nav><a href="/café/ñ/">é</a><p>unclosed <a href=/x>y<section></div><a href="/日本/">語';
        $f = Links::from_html($html, self::B);
        $this->assertSame([
            'https://blog.example.com/café/ñ/',
            'https://blog.example.com/x',
            'https://blog.example.com/日本/',
        ], $f);
        $this->assertSame([], Links::from_html('', self::B));
    }

    public function test_css(): void
    {
        $css = '@font-face{src:url(a.woff2)} .x{background:url("b.png")} .y{background:url(\'c.svg\')}
@import "d.css"; @import url(e.css); .z{background:url(data:image/png;base64,AAAA)}';
        $this->assertSame([
            'https://blog.example.com/dir/page/a.woff2',
            'https://blog.example.com/dir/page/b.png',
            'https://blog.example.com/dir/page/c.svg',
            'https://blog.example.com/dir/page/d.css',
            'https://blog.example.com/dir/page/e.css',
        ], Links::from_css($css, self::B));
    }

    public function test_module(): void
    {
        $js = 'import x from "./a.js"; const m = import("./b.js"); export * from \'../c.js\';
import y from "@wordpress/interactivity"; import {q} from "./d.js";';
        $this->assertSame([
            'https://blog.example.com/dir/page/a.js',
            'https://blog.example.com/dir/page/b.js',
            'https://blog.example.com/dir/c.js',
            'https://blog.example.com/dir/page/d.js',
        ], Links::from_module($js, self::B));
    }

    /**
     * The exporter follows a module's imports: search's script names only the two modules beside it, never one of
     * search's own files (/search/...), which are fetched by the script, not saved by a second crawl's following.
     */
    public function test_search_script_imports_only_its_two_modules(): void
    {
        $js = (string) file_get_contents(__DIR__ . '/../../plugin/offprint/search/main.js');
        $base = 'https://www.example.com/wp-content/mu-plugins/offprint/search/main.js';
        $this->assertSame([
            'https://www.example.com/wp-content/mu-plugins/offprint/search/match.js',
            'https://www.example.com/wp-content/mu-plugins/offprint/search/region.js',
        ], Links::from_module($js, $base));
        foreach (['match.js', 'region.js', 'forward.js'] as $file) {
            $this->assertSame([], Links::from_module((string) file_get_contents(__DIR__ . "/../../plugin/offprint/search/$file"), $base), $file);
        }
    }

    public function test_forms(): void
    {
        $this->assertSame(
            [['action' => 'https://blog.example.com/', 'method' => 'get', 'names' => []]],
            Links::forms('<form action="/"><input></form><p>', self::B)
        );
        $this->assertSame([], Links::forms('<p>none</p>', self::B));
        $this->assertSame([], Links::forms('', self::B));
        $this->assertSame([
            ['action' => self::B, 'method' => 'get', 'names' => []],                                       // no action: the page itself
            ['action' => self::B, 'method' => 'post', 'names' => []],                                      // empty action
            ['action' => self::B, 'method' => 'get', 'names' => []],                                       // a fragment
            ['action' => 'https://blog.example.com/dir/page/go/', 'method' => 'post', 'names' => []],  // relative, method in capitals
            ['action' => 'https://blog.example.com/wp-login.php', 'method' => 'get', 'names' => []],   // an unknown method is GET
            ['action' => 'mailto:a@b.c', 'method' => 'post', 'names' => []],                               // not http: kept as written
        ], Links::forms(
            '<form></form><form action="" method="post"></form><form action="#x"></form>'
            . '<form action="go/" method="POST"></form><form action="/wp-login.php" method="put"></form>'
            . '<form action="mailto:a@b.c" method="post"></form>',
            self::B
        ));
    }

    public function test_forms_respect_the_base_href(): void
    {
        $this->assertSame(
            [['action' => 'https://blog.example.com/other/s/', 'method' => 'get', 'names' => []]],
            Links::forms('<head><base href="/other/"></head><form action="s/"></form>', self::B)
        );
    }

    public function test_forms_say_the_names_of_their_own_controls(): void
    {
        $this->assertSame([
            ['action' => 'https://blog.example.com/', 'method' => 'get', 'names' => ['s', 'post_type', 'lang', 'pick', 'note', 'go']],
            ['action' => self::B, 'method' => 'get', 'names' => ['q']],
        ], Links::forms(
            '<input name="outside"><form action="/" role="search"><label>Find <input type="search" name="s"></label>'
            . '<input type="hidden" name="post_type" value="post"><input name="lang"><select name="pick"><option>a</option></select>'
            . '<textarea name="note"></textarea><input type="submit" value="Go"><button name="go">Go</button>'
            . '<input name=""><div name="div"></div><input name="other" form="elsewhere"></form>'
            . '<form><input name="q"></form>',
            self::B
        ));
    }

    public function test_unsupported_forms_are_the_marks_an_integration_leaves(): void
    {
        $this->assertSame([
            ['form' => 'my-forms:4', 'why' => 'has-a-captcha'],
            ['form' => 'my-forms:5', 'why' => 'bad-description'],
            ['form' => 'my-forms:4', 'why' => 'has-a-captcha'],            // again: the exporter counts a form once
        ], Links::unsupported_forms(
            '<html><head><template data-offprint-form-unsupported="my-forms:4" data-why="has-a-captcha"></template></head><body>'
            . '<p>Contact</p><template data-offprint-form-unsupported="my-forms:5" data-why="bad-description"></template>'
            . '<div><template data-offprint-form-unsupported="my-forms:4" data-why="has-a-captcha"></template></div></body></html>'
        ));
        $this->assertSame([], Links::unsupported_forms('<p>none</p>'));
        $this->assertSame([], Links::unsupported_forms(''));
    }

    public function test_unsupported_forms_read_only_a_mark_that_names_a_form_and_why_in_words(): void
    {
        $this->assertSame([['form' => 'my-forms:3', 'why' => 'a-0']], Links::unsupported_forms(
            '<template data-offprint-form-unsupported="my-forms:6" data-why="Has a captcha"></template>'          // why: not a slug
            . '<template data-offprint-form-unsupported="my-forms:6" data-why="has-a-captcha<b>"></template>'
            . '<template data-offprint-form-unsupported="my-forms:6" data-why="' . str_repeat('a', 61) . '"></template>'
            . '<template data-offprint-form-unsupported="my-forms:6" data-why=""></template>'
            . '<template data-offprint-form-unsupported="my-forms:6"></template>'                                  // no why
            . '<template data-offprint-form-unsupported="my-forms" data-why="x"></template>'                      // no form
            . '<template data-offprint-form-unsupported="My-Forms:6" data-why="x"></template>'                    // not a handler
            . '<template data-offprint-form-unsupported="my-forms:6:7" data-why="x"></template>'
            . '<div data-offprint-form-unsupported="my-forms:6" data-why="x"></div>'                              // not a template
            . '<template data-offprint-form-unsupported="my-forms:3" data-why="a-0"></template>'
        ));
    }

    public function test_resolve(): void
    {
        $this->assertSame('https://blog.example.com/dir/new/', Links::resolve('../new/', self::B));
        $this->assertSame('https://blog.example.com/x/', Links::resolve('/x/#frag', self::B));
        $this->assertSame('https://example.com/', Links::resolve('https://example.com/', self::B));
        $this->assertNull(Links::resolve('mailto:a@b.c', self::B));
        $this->assertNull(Links::resolve('#top', self::B));
    }

    public function test_importmap_only_imports_and_scopes(): void
    {
        $html = '<script type="importmap">{"imports":{"a":"/i/a.js"},"scopes":{"/s/":{"b":"/s/b.js"}},'
            . '"integrity":{"/i/a.js":"sha384-abc"},"other":{"c":"/o/c.js"}}</script>';
        $this->assertSame([
            'https://blog.example.com/i/a.js',
            'https://blog.example.com/s/b.js',
        ], Links::from_html($html, self::B));
    }

    public function test_css_comments_are_ignored(): void
    {
        $css = '/* url(old.png) @import "old.css"; */ a{background:url(new.png)} /* multi
line url(x.png) */';
        $this->assertSame(['https://blog.example.com/dir/page/new.png'], Links::from_css($css, self::B));
    }

    public function test_sitemap_index_locs_and_stylesheet(): void
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>
<?xml-stylesheet type="text/xsl" href="https://blog.example.com/wp-sitemap-index.xsl" ?>
<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
<sitemap><loc>https://blog.example.com/wp-sitemap-posts-post-1.xml</loc></sitemap>
<sitemap><loc>
  /wp-sitemap-users-1.xml
</loc></sitemap></sitemapindex>';
        $this->assertSame([
            'https://blog.example.com/wp-sitemap-index.xsl',
            'https://blog.example.com/wp-sitemap-posts-post-1.xml',
            'https://blog.example.com/wp-sitemap-users-1.xml',
        ], Links::from_sitemap($xml, 'https://blog.example.com/wp-sitemap.xml'));
    }

    public function test_sitemap_urlset_entities_and_single_quoted_stylesheet(): void
    {
        $xml = "<?xml version=\"1.0\"?><?xml-stylesheet href='/s.xsl?a=1&amp;b=2' type='text/xsl'?>"
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
            . '<url><loc>https://blog.example.com/a/?x=1&amp;y=2</loc><lastmod>2026-11-20</lastmod></url>'
            . '<url><loc>https://blog.example.com/caf%C3%A9/</loc></url></urlset>';
        $this->assertSame([
            'https://blog.example.com/s.xsl?a=1&b=2',
            'https://blog.example.com/a/?x=1&y=2',
            'https://blog.example.com/caf%C3%A9/',
        ], Links::from_sitemap($xml, 'https://blog.example.com/wp-sitemap-posts-post-1.xml'));
    }

    public function test_robots_sitemap_lines_as_a_plugin_wrote_them_for_real(): void
    {
        // A real robots.txt from a WordPress whose SEO plugin serves sitemaps of its own, with no line end at the end.
        $text = "User-agent: *\nAllow: /\n\nSitemap: https://www.example.com/wp-sitemap.xml\n\n"
            . "# START YOAST BLOCK\n# ---------------------------\nUser-agent: *\nDisallow:\n\n"
            . "Sitemap: https://www.example.com/sitemap_index.xml\n# ---------------------------\n# END YOAST BLOCK";
        $this->assertSame([
            'https://www.example.com/wp-sitemap.xml',
            'https://www.example.com/sitemap_index.xml',
        ], Links::from_robots($text, 'https://www.example.com/robots.txt'));
    }

    public function test_robots_sitemap_lines_in_every_shape_robots_txt_allows(): void
    {
        $base = 'https://blog.example.com/robots.txt';
        $text = "\xEF\xBB\xBFSitemap: https://blog.example.com/bom.xml\r\n"   // a byte-order mark, then CRLF
            . "SITEMAP:https://blog.example.com/upper.xml\r"                     // any letter case, no space; CR
            . "sitemap \t:  https://blog.example.com/spaces.xml  \n"             // spaces round the colon, trailing
            . "Sitemap: https://blog.example.com/commented.xml # the old one\n"  // a comment after it
            . "  \tSitemap: /relative.xml\n"                                     // indented; relative, made absolute
            . "Sitemap: https://example.com/other-host.xml\n"                    // another host is the Exporter's to judge
            . "Sitemap: https://blog.example.com/upper.xml\n"                    // again: once
            . "Sitemap:\nSitemap: # nothing\n"                                   // no address
            . "Nositemap: /no-1.xml\n# Sitemap: /no-2.xml\nSitemaps: /no-3.xml\nUser-agent: * # Sitemap: /no-4.xml\n"
            . "Disallow: /sitemap: /no-5.xml\nSite-map: /no-6.xml";
        $this->assertSame([
            'https://blog.example.com/bom.xml',
            'https://blog.example.com/upper.xml',
            'https://blog.example.com/spaces.xml',
            'https://blog.example.com/commented.xml',
            'https://blog.example.com/relative.xml',
            'https://example.com/other-host.xml',
        ], Links::from_robots($text, $base));
        $this->assertSame([], Links::from_robots('', $base));
        $this->assertSame([], Links::from_robots("User-agent: *\nDisallow: /\n", $base));
    }

    public function test_sitemap_reads_nothing_from_what_is_not_a_sitemap(): void
    {
        $base = 'https://blog.example.com/wp-sitemap.xsl';
        // The sitemap stylesheet names sitemap:loc in XPath only, not as an element.
        $xsl = '<?xml version="1.0"?><xsl:stylesheet version="1.0" xmlns:xsl="http://www.w3.org/1999/XSL/Transform"'
            . ' xmlns:sitemap="http://www.sitemaps.org/schemas/sitemap/0.9"><xsl:template match="/">'
            . '<a href="{sitemap:loc}"><xsl:value-of select="sitemap:loc"/></a></xsl:template></xsl:stylesheet>';
        $this->assertSame([], Links::from_sitemap($xsl, $base));
        $this->assertSame([], Links::from_sitemap('<loc>https://blog.example.com/no-namespace/</loc>', $base));
        $this->assertSame([], Links::from_sitemap('<urlset><unclosed>', $base));
        $this->assertSame([], Links::from_sitemap('', $base));
    }
}
