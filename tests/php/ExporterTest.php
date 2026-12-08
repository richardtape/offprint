<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Offprint\Exporter;
use Offprint\Fetcher;
use Offprint\Report;
use Offprint\Seeds;

/** Stands in for WordPress: answers each public address from a table. Unknown ones are a 404. */
final class FakeFetcher implements Fetcher
{
    /** @var array<string, array<string, mixed>|Throwable> */
    public array $routes = [];
    /** @var string[] Every address asked for, in order. */
    public array $asked = [];
    /** @var array<string, mixed> What any address not in the table gets, the 404 probe included. */
    public array $missing = ['status' => 404, 'body' => '<html><body>Nothing here</body></html>'];

    public function get(string $url): array|string
    {
        $this->asked[] = $url;
        $route = $this->routes[$url] ?? $this->missing;
        if ($route instanceof Throwable) {
            throw $route;
        }
        if (isset($route['error'])) {
            return $route['error'];
        }
        $route += ['status' => 200, 'type' => 'text/html', 'location' => '', 'encoding' => '', 'body' => ''];
        $body = fopen('php://memory', 'w+b');
        fwrite($body, $route['body']);
        rewind($body);
        return [
            'status' => $route['status'],
            'type' => $route['type'],
            'location' => $route['location'],
            'encoding' => $route['encoding'],
            'body' => $body,
        ];
    }
}

final class ExporterTest extends TestCase
{
    private const O = 'https://blog.example.com';
    private const SECRET = 'sekrit0123456789abcdef0123456789abcdef01';

    private string $out;
    private FakeFetcher $fetcher;

    protected function setUp(): void
    {
        $this->out = sys_get_temp_dir() . '/exporter-test-' . bin2hex(random_bytes(6));
        $this->fetcher = new FakeFetcher();
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->out)) {
            return;
        }
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->out, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->out);
    }

    private static function page(string $body, string $type = 'text/html'): array
    {
        return ['body' => $body, 'type' => $type];
    }

    private static function redirect(string $location, int $status = 301): array
    {
        return ['status' => $status, 'location' => $location];
    }

    /** @param array<string, array|Throwable> $routes Paths (with any query) => response. */
    private function export(array $routes, array $seeds = ['/'], int $max_requests = 20000, bool $sitemaps_off = false): Report
    {
        foreach ($routes as $path => $route) {
            $this->fetcher->routes[self::O . $path] = $route;
        }
        $exporter = new Exporter(self::O, $this->fetcher, 'wp.local', self::SECRET, $max_requests);
        return $exporter->run($this->out, new Seeds(array_map(fn ($p) => self::O . $p, $seeds), [], [], $sitemaps_off));
    }

    private const SITEMAPS_OFF = 'Sitemaps are off, so only pages reachable by links from the home page, the feed and the 404 page will be exported.';

    private static function robots(string $text, string $type = 'text/plain'): array
    {
        return ['body' => $text, 'type' => $type];
    }

    /** A sitemap index of these paths, as a plugin writes one: an xml-stylesheet first, written protocol-relative. */
    private static function sitemap_index(string ...$paths): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><?xml-stylesheet type="text/xsl" href="//blog.example.com/main-sitemap.xsl"?>'
            . '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
            . implode('', array_map(fn ($p) => '<sitemap><loc>' . self::O . "$p</loc></sitemap>", $paths)) . '</sitemapindex>';
    }

    private static function urlset(string ...$paths): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
            . implode('', array_map(fn ($p) => '<url><loc>' . self::O . "$p</loc></url>", $paths)) . '</urlset>';
    }

    private function asked_for(string $path): bool
    {
        return in_array(self::O . $path, $this->fetcher->asked, true);
    }

    public function test_a_sitemap_index_robots_txt_names_is_read_and_so_are_the_sitemaps_and_pages_it_lists(): void
    {
        $report = $this->export([
            '/' => self::page('Home, linking to nothing'),
            '/robots.txt' => self::robots("User-agent: *\nDisallow:\n\nSitemap: " . self::O . "/sitemap_index.xml\n"),
            '/sitemap_index.xml' => self::page(self::sitemap_index('/post-sitemap.xml', '/page-sitemap.xml'), 'text/xml'),
            '/main-sitemap.xsl' => self::page('<xsl:stylesheet version="1.0"/>', 'text/xsl'),
            '/post-sitemap.xml' => self::page(self::urlset('/a-post/', '/another-post/'), 'application/xml'),
            '/page-sitemap.xml' => self::page(self::urlset('/a-page/'), 'text/xml'),
            '/a-post/' => self::page('A post'),
            '/another-post/' => self::page('Another post'),
            '/a-page/' => self::page('A page'),
        ], ['/', '/robots.txt'], sitemaps_off: true);
        $this->assertSame([], $report->errors);
        $this->assertSame([], $report->warnings); // A sitemap robots.txt names was saved: no "Sitemaps are off".
        foreach (['robots.txt', 'sitemap_index.xml', 'main-sitemap.xsl', 'post-sitemap.xml', 'page-sitemap.xml',
            'a-post/index.html', 'another-post/index.html', 'a-page/index.html'] as $file) {
            $this->assertFileExists("$this->out/$file");
        }
        $this->assertSame(10, $report->files); // Those, the home page and 404.html: each once.
    }

    public function test_the_real_robots_txt_whose_wordpress_sitemap_redirects_to_the_plugins_ends_with_a_file_at_both(): void
    {
        $robots = "User-agent: *\nAllow: /\n\nSitemap: " . self::O . "/wp-sitemap.xml\n\n# START YOAST BLOCK\n"
            . "# ---------------------------\nUser-agent: *\nDisallow:\n\nSitemap: " . self::O . "/sitemap_index.xml\n"
            . "# ---------------------------\n# END YOAST BLOCK";
        $index = self::sitemap_index('/post-sitemap.xml');
        $report = $this->export([
            '/' => self::page('Home'),
            '/robots.txt' => self::robots($robots),
            '/wp-sitemap.xml' => self::redirect(self::O . '/sitemap_index.xml'),
            '/sitemap_index.xml' => self::page($index, 'text/xml'),
            '/main-sitemap.xsl' => self::page('<xsl:stylesheet version="1.0"/>', 'text/xml'),
            '/post-sitemap.xml' => self::page(self::urlset('/hello/'), 'text/xml'),
            '/hello/' => self::page('Hello'),
        ], ['/', '/robots.txt'], sitemaps_off: true);
        $this->assertSame([], $report->errors);
        $this->assertSame([], $report->warnings);
        $this->assertSame($index, file_get_contents("$this->out/wp-sitemap.xml"));
        $this->assertSame($index, file_get_contents("$this->out/sitemap_index.xml"));
        $this->assertSame('Hello', file_get_contents("$this->out/hello/index.html"));
        $this->assertSame(1, count(array_keys($this->fetcher->asked, self::O . '/post-sitemap.xml', true)));
    }

    public function test_a_sitemap_address_robots_txt_names_that_redirects_to_one_it_does_not_name_is_followed(): void
    {
        $index = self::sitemap_index('/post-sitemap.xml');
        $report = $this->export([
            '/' => self::page('Home'),
            '/robots.txt' => self::robots('Sitemap: ' . self::O . '/wp-sitemap.xml'),
            '/wp-sitemap.xml' => self::redirect(self::O . '/sitemap_index.xml'),
            '/sitemap_index.xml' => self::page($index, 'text/xml'),
            '/main-sitemap.xsl' => self::page('<xsl:stylesheet version="1.0"/>', 'text/xsl'),
            '/post-sitemap.xml' => self::page(self::urlset('/hello/'), 'text/xml'),
            '/hello/' => self::page('Hello'),
        ], ['/', '/robots.txt'], sitemaps_off: true);
        $this->assertSame([], $report->errors);
        $this->assertSame([], $report->warnings);
        $this->assertSame($index, file_get_contents("$this->out/wp-sitemap.xml"));
        $this->assertSame($index, file_get_contents("$this->out/sitemap_index.xml"));
        $this->assertSame('Hello', file_get_contents("$this->out/hello/index.html"));
    }

    public function test_a_stale_sitemap_line_in_robots_txt_is_a_warning_and_the_export_goes_on(): void
    {
        $robots = "Sitemap: /gone.xml\nSitemap: /away.xml\nSitemap: /loop.xml\nSitemap: /zipped.xml\nSitemap: /moved\n"
            . "Sitemap: /sitemap.xml\n";
        $report = $this->export([
            '/' => self::page('<a href="/a/">a</a>'),
            '/a/' => self::page('A'),
            '/robots.txt' => self::robots($robots),
            '/away.xml' => self::redirect('https://example.com/sitemap.xml'),
            '/loop.xml' => self::redirect(self::O . '/loop-2.xml'),
            '/loop-2.xml' => self::redirect(self::O . '/loop.xml'),
            '/zipped.xml' => ['body' => "\x1f\x8b", 'type' => 'application/xml', 'encoding' => 'gzip'],
            '/moved' => self::redirect(self::O . '/moved/'),
            '/sitemap.xml' => self::page(self::urlset('/b/'), 'text/xml'),
            '/b/' => self::page('B'),
        ], ['/', '/robots.txt']);
        $this->assertSame([], $report->errors);
        $named = 'robots.txt names the sitemap ' . self::O;
        $this->assertSame([
            "$named/away.xml, which could not be exported: it redirects to https://example.com/sitemap.xml, which is not exported",
            "$named/gone.xml, which could not be exported: it answered 404",
            "$named/loop.xml, which could not be exported: it redirects more than 5 times",
            "$named/moved, which could not be exported: " . self::O . '/moved/ answered 404',
            "$named/zipped.xml, which could not be exported: it could not be fetched: it came back compressed (Content-Encoding: gzip), which the export cannot read",
        ], self::sorted($report->warnings));
        foreach (['index.html', 'a/index.html', 'robots.txt', 'sitemap.xml', 'b/index.html', '404.html'] as $file) {
            $this->assertFileExists("$this->out/$file");
        }
        $this->assertNotContains('https://example.com/sitemap.xml', $this->fetcher->asked);
    }

    public function test_what_a_sitemap_robots_txt_names_lists_is_an_error_when_it_fails_as_for_wordpress_own(): void
    {
        $report = $this->export([
            '/' => self::page('Home'),
            '/robots.txt' => self::robots('Sitemap: /sitemap_index.xml'),
            '/sitemap_index.xml' => self::page(self::sitemap_index('/post-sitemap.xml', '/page-sitemap.xml'), 'text/xml'),
            '/main-sitemap.xsl' => self::page('<xsl:stylesheet version="1.0"/>', 'text/xsl'),
            '/page-sitemap.xml' => self::page(self::urlset('/gone/'), 'text/xml'),
        ], ['/', '/robots.txt']);
        $this->assertSame([
            self::O . '/gone/ answered 404 (linked from ' . self::O . '/page-sitemap.xml).',
            self::O . '/post-sitemap.xml answered 404 (linked from ' . self::O . '/sitemap_index.xml).',
        ], self::sorted($report->errors));
        $this->assertSame([], $report->warnings);
    }

    public function test_sitemaps_off_and_no_sitemap_named_by_robots_txt_saved_is_the_warning_as_before_once(): void
    {
        $report = $this->export([
            '/' => self::page('Home'),
            '/robots.txt' => self::robots("User-agent: *\nDisallow: /\n"),
        ], ['/', '/robots.txt'], sitemaps_off: true);
        $this->assertSame([], $report->errors);
        $this->assertSame([self::SITEMAPS_OFF], $report->warnings);
    }

    public function test_sitemaps_off_and_a_stale_sitemap_line_is_both_warnings_the_sitemaps_one_first(): void
    {
        // As with "Discourage search engines": WordPress's own sitemap is off, and robots.txt still names it.
        $forms = implode('', array_map(fn ($i) => "<form action=\"/f$i/\"></form>", range(1, 3)));
        $report = $this->export([
            '/' => self::page($forms),
            '/robots.txt' => self::robots("User-agent: *\nAllow: /\n\nSitemap: " . self::O . "/wp-sitemap.xml\n"),
        ], ['/', '/robots.txt'], sitemaps_off: true);
        $this->assertSame([], $report->errors);
        $this->assertSame(self::SITEMAPS_OFF, $report->warnings[0]);
        $this->assertSame(1, count(array_keys($report->warnings, self::SITEMAPS_OFF, true)));
        $this->assertContains(
            'robots.txt names the sitemap ' . self::O . '/wp-sitemap.xml, which could not be exported: it answered 404',
            $report->warnings
        );
        $this->assertCount(5, $report->warnings); // And the three forms.
    }

    public function test_sitemaps_on_is_never_the_sitemaps_off_warning(): void
    {
        $report = $this->export(['/' => self::page('Home'), '/robots.txt' => self::robots('')], ['/', '/robots.txt']);
        $this->assertSame([], $report->warnings);
    }

    public function test_a_sitemap_on_another_host_is_left_alone(): void
    {
        $report = $this->export([
            '/' => self::page('Home'),
            '/robots.txt' => self::robots("Sitemap: https://example.com/sitemap.xml\nSitemap: https://cdn.blog.example.com/s.xml\n"),
        ], ['/', '/robots.txt']);
        $this->assertSame([], $report->errors);
        $this->assertSame([], $report->warnings);
        foreach ($this->fetcher->asked as $url) {
            $this->assertStringStartsWith(self::O . '/', $url);
        }
        $this->assertCount(3, $this->fetcher->asked); // The 404 probe, the home page and robots.txt.
    }

    public function test_a_same_site_sitemap_the_rules_refuse_is_the_not_exported_warning_naming_robots_txt(): void
    {
        $report = $this->export([
            '/' => self::page('<a href="/?sitemap=1">a page links to it too</a>'),
            '/robots.txt' => self::robots("Sitemap: /?sitemap=1\nSitemap: /wp-json/sitemap.xml\nSitemap: http://blog.example.com/s.xml\n"),
        ], ['/', '/robots.txt']);
        $this->assertSame([], $report->errors);
        $this->assertSame([
            self::O . '/ links to ' . self::O . '/?sitemap=1, which is not exported (2 pages in all).',
            'robots.txt links to http://blog.example.com/s.xml, which is not exported.',
            'robots.txt links to ' . self::O . '/wp-json/sitemap.xml, which is not exported.',
        ], self::sorted($report->warnings));
        $this->assertFalse($this->asked_for('/?sitemap=1'));
        $this->assertFalse($this->asked_for('/wp-json/sitemap.xml'));
        $this->assertNotContains('http://blog.example.com/s.xml', $this->fetcher->asked);
    }

    public function test_a_feed_robots_txt_names_as_a_sitemap_is_the_not_exported_warning_if_it_is_not_the_main_one(): void
    {
        $rss = '<?xml version="1.0"?><rss><channel><link>' . self::O . '/</link></channel></rss>';
        $report = $this->export([
            '/' => self::page('Home'),
            '/robots.txt' => self::robots("Sitemap: /feed/\nSitemap: /tag/x/feed/\n"),
            '/feed/' => self::page($rss, 'application/rss+xml'),
            '/tag/x/feed/' => self::page($rss, 'application/rss+xml'),
        ], ['/', '/robots.txt'], sitemaps_off: true);
        $this->assertSame([], $report->errors);
        // The main feed was saved, so a sitemap robots.txt names was: no "Sitemaps are off".
        $this->assertSame(['robots.txt links to ' . self::O . '/tag/x/feed/, which is not exported.'], $report->warnings);
        $this->assertFileExists("$this->out/feed/index.xml");
        $this->assertDirectoryDoesNotExist("$this->out/tag");
    }

    public function test_a_failing_sitemap_a_page_also_links_to_is_an_error_naming_that_page(): void
    {
        // robots.txt queues it before /deep/ is read; the page's broken link still fails the export, as it did.
        $report = $this->export([
            '/' => self::page('<a href="/deep/">deep</a>'),
            '/deep/' => self::page('<a href="/gone.xml">the sitemap</a>'),
            '/robots.txt' => self::robots('Sitemap: /gone.xml'),
        ], ['/', '/robots.txt']);
        $this->assertSame([self::O . '/gone.xml answered 404 (linked from ' . self::O . '/deep/).'], $report->errors);
        $this->assertSame([], $report->warnings);
    }

    public function test_a_sitemap_wordpress_lists_is_still_an_error_when_robots_txt_names_it_too(): void
    {
        $report = $this->export([
            '/' => self::page('Home'),
            '/robots.txt' => self::robots('Sitemap: ' . self::O . '/wp-sitemap.xml'),
        ], ['/', '/robots.txt', '/wp-sitemap.xml']);
        $this->assertSame([self::O . '/wp-sitemap.xml answered 404 (linked from WordPress).'], $report->errors);
        $this->assertSame([], $report->warnings);
    }

    public function test_a_sitemap_robots_txt_names_that_holds_the_local_host_is_still_an_error(): void
    {
        $report = $this->export([
            '/' => self::page('Home'),
            '/robots.txt' => self::robots('Sitemap: /s.xml'),
            '/s.xml' => self::page('<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>https://wp.local/x/</loc></url></urlset>', 'text/xml'),
        ], ['/', '/robots.txt']);
        $this->assertSame([self::O . '/s.xml contains wp.local, which must never be published.'], $report->errors);
    }

    public function test_robots_txt_is_read_whatever_its_content_type(): void
    {
        $report = $this->export([
            '/' => self::page('Home'),
            '/robots.txt' => self::robots('Sitemap: /s.xml', 'application/octet-stream'),
            '/s.xml' => self::page(self::urlset('/p/'), 'text/xml'),
            '/p/' => self::page('P'),
        ], ['/', '/robots.txt']);
        $this->assertSame([], $report->errors);
        $this->assertFileExists("$this->out/p/index.html");
    }

    public function test_a_robots_txt_anywhere_but_the_root_is_not_read(): void
    {
        $report = $this->export([
            '/' => self::page('<a href="/sub/robots.txt">r</a><a href="/robots.txt/">r</a>'),
            '/sub/robots.txt' => self::robots('Sitemap: /from-sub.xml'),
            '/robots.txt/' => self::page('Sitemap: /from-folder.xml'),
        ]);
        $this->assertSame([], $report->errors);
        $this->assertFileExists("$this->out/sub/robots.txt");
        $this->assertFalse($this->asked_for('/from-sub.xml'));
        $this->assertFalse($this->asked_for('/from-folder.xml'));
    }

    public function test_a_600_kb_robots_txt_is_saved_whole_and_read_for_its_first_512_kb(): void
    {
        $limit = 512 * 1024;
        $head = "Sitemap: /early.xml\n";
        // One long comment, so the next line starts 13 bytes before the limit ("Sitemap: /str" is before it).
        $text = $head . '#' . str_repeat('x', $limit - 13 - strlen($head) - 2) . "\n"
            . "Sitemap: /straddle.xml\n" . str_repeat("#\n", 50000) . "Sitemap: /late.xml\n";
        $this->assertGreaterThan(600 * 1024, strlen($text));
        $report = $this->export([
            '/' => self::page('Home'),
            '/robots.txt' => self::robots($text),
            '/early.xml' => self::page(self::urlset('/p/'), 'text/xml'),
            '/p/' => self::page('P'),
        ], ['/', '/robots.txt']);
        $this->assertSame([], $report->errors);
        $this->assertSame(strlen($text), filesize("$this->out/robots.txt"));
        $this->assertTrue($this->asked_for('/early.xml'));
        $this->assertFileExists("$this->out/p/index.html");
        $this->assertSame([], array_values(array_filter($this->fetcher->asked, fn ($u) => str_contains($u, '/str') || str_contains($u, '/late'))));
    }

    private function assertErrorContains(Report $report, string $needle): void
    {
        foreach ($report->errors as $error) {
            if (str_contains($error, $needle)) {
                $this->addToAssertionCount(1);
                return;
            }
        }
        $this->fail("No error contains \"$needle\". Errors:\n" . implode("\n", $report->errors));
    }

    public function test_the_whole_site_is_followed_and_written(): void
    {
        $font = "wOF2\0\x01binary";
        $png = "\x89PNG\r\n\x1a\n\0";
        $this->fetcher->missing['body'] = '<html><img src="/i.png">Nothing here</html>';
        $report = $this->export([
            '/' => self::page('<link rel="stylesheet" href="/s.css?ver=1"><a href="/a/">a</a><img src="/i.png">'
                . '<a href="https://example.com/">away</a><a href="/wp-admin/">admin</a><a href="#top">top</a>'),
            '/s.css?ver=1' => self::page('body{background:url(f.woff2)}', 'text/css'),
            '/f.woff2' => self::page($font, 'font/woff2'),
            '/a/' => self::page('<a href="/?x=1">q</a><a href="/wp-admin/">admin</a><form action="/search/" method="post"></form>'),
            '/i.png' => self::page($png, 'image/png'),
        ]);

        $this->assertSame([], $report->errors);
        $this->assertSame(6, $report->files);
        $written = [
            'index.html', 'a/index.html', 's.css', 'f.woff2', 'i.png', '404.html',
        ];
        $bytes = 0;
        foreach ($written as $file) {
            $this->assertFileExists("$this->out/$file");
            $bytes += filesize("$this->out/$file");
        }
        $this->assertSame($bytes, $report->bytes);
        $this->assertSame($font, file_get_contents("$this->out/f.woff2"));
        $this->assertSame($png, file_get_contents("$this->out/i.png"));
        $this->assertStringContainsString('Nothing here', (string) file_get_contents("$this->out/404.html"));
        $this->assertSame([
            'a form posting to ' . self::O . '/search/ is on 1 page, first seen on ' . self::O . "/a/; it won't work on the static site",
            self::O . '/ links to ' . self::O . '/wp-admin/, which is not exported (2 pages in all).',
            self::O . '/a/ links to ' . self::O . '/?x=1, which is not exported.',
        ], self::sorted($report->warnings));
        $this->assertNotContains('https://example.com/', $this->fetcher->asked);
        $this->assertNotContains(self::O . '/wp-admin/', $this->fetcher->asked);
        $this->assertSame(1, count(array_filter($this->fetcher->asked, fn ($u) => str_contains($u, 's.css'))));
    }

    public function test_a_font_a_stylesheet_names_with_a_bare_cache_buster_is_exported_at_its_path_without_a_warning(): void
    {
        // As an icon-font generator writes the CSS it makes: each font's address ends in one bare token (?gxy8zs). The
        // file is saved at its path, which a static host serves whatever the query.
        $report = $this->export([
            '/' => self::page('<link rel="stylesheet" href="/p/s.css?ver=1">'),
            '/p/s.css?ver=1' => self::page("@font-face{src:url('fonts/i.woff2?gxy8zs') format('woff2'),"
                . "url('fonts/i.svg?gxy8zs#icons') format('svg')}", 'text/css'),
            '/p/fonts/i.woff2?gxy8zs' => self::page("wOF2\0font", 'font/woff2'),
            '/p/fonts/i.svg?gxy8zs' => self::page('<svg xmlns="http://www.w3.org/2000/svg"/>', 'image/svg+xml'),
        ]);
        $this->assertSame([], $report->errors);
        $this->assertSame([], $report->warnings);
        $this->assertSame("wOF2\0font", file_get_contents("$this->out/p/fonts/i.woff2"));
        $this->assertFileExists("$this->out/p/fonts/i.svg");
        $this->assertTrue($this->asked_for('/p/fonts/i.woff2?gxy8zs'));
    }

    public function test_a_bare_query_on_an_address_with_no_file_name_is_still_not_exported(): void
    {
        $report = $this->export([
            '/' => self::page('<a href="/about/?gxy8zs">a</a><a href="/about?gxy8zs">b</a><img src="/i.png?a&b">'),
        ]);
        $this->assertSame([
            self::O . '/ links to ' . self::O . '/about/?gxy8zs, which is not exported.',
            self::O . '/ links to ' . self::O . '/about?gxy8zs, which is not exported.',
            self::O . '/ links to ' . self::O . '/i.png?a&b, which is not exported.',
        ], self::sorted($report->warnings));
        $this->assertFalse($this->asked_for('/about/?gxy8zs'));
        $this->assertFalse($this->asked_for('/i.png?a&b'));
    }

    private static function sorted(array $lines): array
    {
        sort($lines);
        return $lines;
    }

    public function test_forms_are_one_warning_per_form_however_many_pages(): void
    {
        $search = '<form role="search" action="/"><input name="s"></form>';
        $report = $this->export([
            '/' => self::page("<a href=\"/a/\">a</a><a href=\"/b/\">b</a>$search"),
            '/a/' => self::page("$search$search"),
            '/b/' => self::page("$search<form method=\"POST\"></form>"),
        ]);
        $this->assertSame([
            'a form posting to ' . self::O . '/ is on 3 pages, first seen on ' . self::O . "/; it won't work on the static site",
            'a form posting to ' . self::O . '/b/ is on 1 page, first seen on ' . self::O . "/b/; it won't work on the static site",
        ], $report->warnings);
    }

    public function test_a_form_posting_to_the_one_address_something_takes_is_not_warned_about(): void
    {
        // A site with a pigeonhole: its comment form can't post by itself (a script sends what it holds).
        $comment = '<form method="dialog" action="/_pigeonhole"><textarea name="comment"></textarea></form>';
        foreach ($this->routes_with_forms($comment) as $path => $route) {
            $this->fetcher->routes[self::O . $path] = $route;
        }
        $exporter = new Exporter(self::O, $this->fetcher, 'wp.local', self::SECRET, 20000, self::O . '/_pigeonhole');
        $report = $exporter->run($this->out, new Seeds([self::O . '/']));
        $this->assertSame([
            // the same address, from forms that would get it or post it: nothing on a static site takes either
            'a form posting to ' . self::O . '/_pigeonhole is on 1 page, first seen on ' . self::O . "/a/; it won't work on the static site",
            'a form posting to ' . self::O . '/_pigeonhole is on 1 page, first seen on ' . self::O . "/b/; it won't work on the static site",
            // another address
            'a form posting to ' . self::O . '/_pigeonhole/x is on 1 page, first seen on ' . self::O . "/a/; it won't work on the static site",
            'a form posting to ' . self::O . '/search/ is on 1 page, first seen on ' . self::O . "/a/; it won't work on the static site",
        ], self::sorted($report->warnings));
    }

    public function test_without_such_an_address_that_form_is_warned_about_like_any_other(): void
    {
        $comment = '<form method="dialog" action="/_pigeonhole"><textarea name="comment"></textarea></form>';
        $report = $this->export($this->routes_with_forms($comment));
        $this->assertContains(
            'a form posting to ' . self::O . '/_pigeonhole is on 2 pages, first seen on ' . self::O . "/; it won't work on the static site",
            $report->warnings
        );
    }

    public function test_a_forms_plugins_form_made_unable_to_post_is_not_warned_about_as_the_comment_form_is_not(): void
    {
        // A form a forms plugin made through Offprint's contract (Forms::form_tag): the comment form's path and method.
        $form = '<form method="dialog" action="/_pigeonhole" id="my-forms-3" data-offprint-form="my-forms:3" novalidate>'
            . '<input name="input_1"><button type="submit">Send</button></form>';
        $this->fetcher->routes[self::O . '/'] = self::page("<a href=\"/contact/\">contact</a>$form");
        $this->fetcher->routes[self::O . '/contact/'] = self::page("$form$form");
        $exporter = new Exporter(self::O, $this->fetcher, 'wp.local', self::SECRET, 20000, self::O . '/_pigeonhole');
        $report = $exporter->run($this->out, new Seeds([self::O . '/']));
        $this->assertSame([], $report->errors);
        $this->assertSame([], $report->warnings);
    }

    public function test_a_form_its_plugin_could_not_show_is_one_warning_however_many_pages_hold_it(): void
    {
        $mark = '<template data-offprint-form-unsupported="my-forms:3" data-why="has-a-captcha"></template>';
        $report = $this->export([
            '/' => self::page("<a href=\"/a/\">a</a><a href=\"/b/\">b</a>$mark"),
            '/a/' => self::page("$mark$mark"),
            '/b/' => self::page('<template data-offprint-form-unsupported="my-forms:4" data-why="bad-description"></template>'
                . '<template data-offprint-form-unsupported="my-forms:3" data-why="another-why"></template>'),
        ]);
        $this->assertSame([], $report->errors);
        $this->assertSame([
            'a form (my-forms:3) is not shown on the static site: has-a-captcha; first seen on ' . self::O . '/',
            'a form (my-forms:4) is not shown on the static site: bad-description; first seen on ' . self::O . '/b/',
        ], $report->warnings);
    }

    public function test_a_form_not_shown_on_the_404_page_says_so(): void
    {
        $this->fetcher->missing['body'] = '<template data-offprint-form-unsupported="my-forms:3" data-why="has-a-captcha"></template>';
        $report = $this->export(['/' => self::page('<p>Home</p>')]);
        $this->assertSame(['a form (my-forms:3) is not shown on the static site: has-a-captcha; first seen on the 404 page'], $report->warnings);
    }

    /** @return array<string, array> */
    private function routes_with_forms(string $comment): array
    {
        return [
            '/' => self::page("<a href=\"/a/\">a</a><a href=\"/b/\">b</a>$comment"),
            '/a/' => self::page("$comment<form action=\"/_pigeonhole\"></form><form method=\"dialog\" action=\"/_pigeonhole/x\"></form><form method=\"post\" action=\"/search/\"></form>"),
            '/b/' => self::page('<form method="post" action="/_pigeonhole"></form>'),
        ];
    }

    public function test_a_redirect_to_the_same_file_is_another_link_to_it(): void
    {
        $report = $this->export([
            '/' => self::page('<a href="/about">about</a>'),
            '/about' => self::redirect(self::O . '/about/'),
            '/about/' => self::page('About'),
        ]);
        $this->assertSame([], $report->errors);
        $this->assertSame('About', file_get_contents("$this->out/about/index.html"));
    }

    public function test_a_redirect_to_itself_is_an_error(): void
    {
        $report = $this->export([
            '/' => self::page('<a href="/x/">x</a>'),
            '/x/' => self::redirect(self::O . '/x/'),
        ]);
        $this->assertErrorContains($report, self::O . '/x/ redirects to itself (linked from ' . self::O . '/)');
        $this->assertDirectoryDoesNotExist("$this->out/x");
    }

    public function test_a_slash_loop_is_an_error_not_a_lost_page(): void
    {
        $report = $this->export([
            '/' => self::page('<a href="/a">a</a>'),
            '/a' => self::redirect(self::O . '/a/'),
            '/a/' => self::redirect(self::O . '/a'),
        ]);
        $this->assertErrorContains($report, self::O . '/a redirects to ' . self::O . '/a/, which gave no page to save (linked from ' . self::O . '/)');
        $this->assertDirectoryDoesNotExist("$this->out/a");
    }

    public function test_a_redirect_that_only_drops_the_query_is_followed(): void
    {
        $report = $this->export([
            '/' => self::page('<script src="/x.js?ver=1"></script>'),
            '/x.js?ver=1' => self::redirect(self::O . '/x.js'),
            '/x.js' => self::page('console.log(1)', 'text/javascript'),
        ]);
        $this->assertSame([], $report->errors);
        $this->assertSame('console.log(1)', file_get_contents("$this->out/x.js"));
    }

    public function test_a_followed_redirect_saves_the_page_at_both_addresses_and_counts_its_forms_once(): void
    {
        $after = '<p>Moved</p><form action="/s/"></form>';
        $report = $this->export([
            '/' => self::page('<a href="/before/">old</a>'),
            '/before/' => self::redirect(self::O . '/after/'),
            '/after/' => self::page($after),
        ]);
        $this->assertSame([], $report->errors);
        $this->assertSame($after, file_get_contents("$this->out/before/index.html"));
        $this->assertSame($after, file_get_contents("$this->out/after/index.html"));
        $this->assertSame(
            ['a form posting to ' . self::O . '/s/ is on 1 page, first seen on ' . self::O . "/after/; it won't work on the static site"],
            $report->warnings
        );
    }

    public function test_a_relative_location_is_resolved_against_the_address_asked_for(): void
    {
        $report = $this->export([
            '/' => self::page('<a href="/dir/old/">old</a>'),
            '/dir/old/' => self::redirect('../new/', 302),
            '/dir/new/' => self::page('New'),
        ]);
        $this->assertSame([], $report->errors);
        $this->assertSame('New', file_get_contents("$this->out/dir/old/index.html"));
        $this->assertContains(self::O . '/dir/new/', $this->fetcher->asked);
    }

    public function test_redirect_loops_and_long_chains_stop_after_five_hops(): void
    {
        $routes = ['/' => self::page('<a href="/r0/">chain</a><a href="/l1/">loop</a>')];
        for ($i = 0; $i < 8; $i++) {
            $routes["/r$i/"] = self::redirect(self::O . '/r' . ($i + 1) . '/');
        }
        $routes['/l1/'] = self::redirect(self::O . '/l2/');
        $routes['/l2/'] = self::redirect(self::O . '/l1/');
        $report = $this->export($routes);
        $this->assertErrorContains($report, self::O . '/r0/ redirects more than 5 times (linked from ' . self::O . '/)');
        $this->assertErrorContains($report, self::O . '/l1/ redirects more than 5 times (linked from ' . self::O . '/)');
        $this->assertLessThan(20, count($this->fetcher->asked));
    }

    public function test_a_redirect_to_a_refused_address_or_another_site_is_an_error(): void
    {
        $report = $this->export([
            '/' => self::page('<a href="/go/">go</a><a href="/away/">away</a>'),
            '/go/' => self::redirect(self::O . '/wp-login.php?redirect_to=x'),
            '/away/' => self::redirect('https://example.com/'),
        ]);
        $this->assertErrorContains($report, self::O . '/go/ redirects to ' . self::O . '/wp-login.php?redirect_to=x, which is not exported (linked from ' . self::O . '/)');
        $this->assertErrorContains($report, self::O . '/away/ redirects to https://example.com/, which is not exported (linked from ' . self::O . '/)');
        $this->assertNotContains('https://example.com/', $this->fetcher->asked);
    }

    public function test_a_folder_that_redirects_to_a_file_is_a_warning_and_the_file_is_exported(): void
    {
        $report = $this->export([
            '/' => self::page('<a href="/photo/">attachment page</a>'),
            '/photo/' => self::redirect(self::O . '/wp-content/uploads/p.png'),
            '/wp-content/uploads/p.png' => self::page('PNG', 'image/png'),
        ]);
        $this->assertSame([], $report->errors);
        $this->assertSame([
            self::O . '/photo/ redirects to the file ' . self::O . '/wp-content/uploads/p.png; links to it will not work'
                . ' on the static site (first seen on ' . self::O . '/)',
        ], $report->warnings);
        $this->assertSame('PNG', file_get_contents("$this->out/wp-content/uploads/p.png"));
        $this->assertDirectoryDoesNotExist("$this->out/photo");
    }

    public function test_an_address_with_no_file_name_is_an_error(): void
    {
        $report = $this->export([
            '/' => self::page('<a href="/data/">data</a>'),
            '/data/' => self::page('{}', 'application/json'),
        ]);
        $this->assertErrorContains($report, self::O . '/data/ cannot be saved: No file name for a folder with content type "application/json" (linked from ' . self::O . '/)');
    }

    public function test_a_failed_fetch_is_an_error_and_the_crawl_goes_on(): void
    {
        $report = $this->export([
            '/' => self::page('<a href="/slow/">slow</a><a href="/boom/">boom</a><a href="/ok/">ok</a>'),
            '/slow/' => ['error' => 'Operation timed out after 30000 milliseconds'],
            '/boom/' => new RuntimeException('Something broke'),
            '/ok/' => self::page('OK'),
        ]);
        $this->assertErrorContains($report, self::O . '/slow/ could not be fetched: Operation timed out after 30000 milliseconds (linked from ' . self::O . '/)');
        $this->assertErrorContains($report, self::O . '/boom/ could not be exported: Something broke (linked from ' . self::O . '/)');
        $this->assertSame('OK', file_get_contents("$this->out/ok/index.html"));
    }

    public function test_a_compressed_response_is_an_error(): void
    {
        $report = $this->export([
            '/' => self::page('<link rel="stylesheet" href="/z.css">'),
            '/z.css' => ['body' => "\x1f\x8b", 'type' => 'text/css', 'encoding' => 'gzip'],
        ]);
        $this->assertErrorContains($report, self::O . '/z.css could not be fetched: it came back compressed (Content-Encoding: gzip)');
        $this->assertFileDoesNotExist("$this->out/z.css");
    }

    public function test_anything_but_200_is_an_error_naming_the_page_that_linked_to_it(): void
    {
        $report = $this->export([
            '/' => self::page('<a href="/gone/">gone</a>'),
            '/gone/' => ['status' => 500, 'body' => 'oops'],
        ]);
        $this->assertSame([self::O . '/gone/ answered 500 (linked from ' . self::O . '/).'], $report->errors);
    }

    /** @return array<string, array> A page at $path linking to /loops/query-1-page/K/ for each K in $ks, each answering 200. */
    private static function loop_versions(string $path, string $slug, array $ks): array
    {
        $routes = [$path => self::page(implode('', array_map(fn ($k) => "<a href=\"{$path}{$slug}/$k/\">$k</a>", $ks)))];
        foreach ($ks as $k) {
            $routes["{$path}{$slug}/$k/"] = self::page("<p>page $k</p>");
        }
        return $routes;
    }

    public function test_the_request_ceiling_counts_one_version_in_the_singular(): void
    {
        // The 404 probe, /, /a/ (which queues its one version), /b/: the cap of 4 stops with /c/ and the version left.
        $report = $this->export(
            self::loop_versions('/a/', 'query-1-page', [2])
            + ['/' => self::page('<a href="/a/">a</a><a href="/b/">b</a><a href="/c/">c</a>'),
               '/b/' => self::page('<p>b</p>'), '/c/' => self::page('<p>c</p>')],
            ['/'],
            4
        );
        $this->assertStringEndsWith(
            ' Of the addresses this export queued, 1 was a version of a paginated Query Loop, on 1 page: a loop in a template every post uses gives every post its own.',
            $report->errors[0]
        );
    }

    public function test_a_page_with_100_versions_exports_them_all(): void
    {
        $report = $this->export(self::loop_versions('/loops/', 'query-1-page', range(2, 101)) + ['/' => self::page('<a href="/loops/">l</a>')]);
        $this->assertSame([], $report->errors);
        $this->assertCount(100, array_filter($this->fetcher->asked, fn ($u) => str_contains($u, '/loops/query-1-page/')));
        $this->assertFileExists("$this->out/loops/query-1-page/101/index.html");
    }

    public function test_a_page_with_more_than_100_versions_is_one_error_and_no_more_are_fetched(): void
    {
        $report = $this->export(self::loop_versions('/loops/', 'query-1-page', range(2, 151)) + ['/' => self::page('<a href="/loops/">l</a>')]);
        $this->assertCount(1, $report->errors);
        $this->assertStringContainsString(self::O . '/loops/', $report->errors[0]);
        $this->assertStringContainsString('more than 100', $report->errors[0]);
        $this->assertStringContainsString('posts per page', $report->errors[0]);
        $this->assertStringContainsString('(first seen on ' . self::O . '/loops/)', $report->errors[0]);
        // Exactly the first 100, in the order linked: the limit stops the queue, not the fetching of what it let in.
        $asked = array_values(array_filter($this->fetcher->asked, fn ($u) => str_contains($u, '/loops/query-1-page/')));
        $this->assertSame(array_map(fn ($k) => self::O . "/loops/query-1-page/$k/", range(2, 101)), $asked);
        $this->assertFileExists("$this->out/loops/index.html");
        $this->assertFileDoesNotExist("$this->out/loops/query-1-page/102/index.html");
        $this->assertSame([], array_filter($report->warnings, fn ($w) => str_contains($w, 'not exported')));
    }

    public function test_the_limit_error_names_the_page_where_it_was_first_passed(): void
    {
        // /loops/ links to 99 versions; its page 100 links to the 100th (101) and the 101st (102), past the limit.
        $routes = self::loop_versions('/loops/', 'query-1-page', range(2, 100));
        $routes['/loops/query-1-page/100/'] = self::page('<a href="/loops/query-1-page/101/">101</a><a href="/loops/query-1-page/102/">102</a>');
        $routes['/loops/query-1-page/101/'] = self::page('<p>page 101</p>');
        $routes['/loops/query-1-page/102/'] = self::page('<p>page 102</p>');
        $report = $this->export($routes + ['/' => self::page('<a href="/loops/">l</a>')]);
        $this->assertCount(1, $report->errors);
        $this->assertStringStartsWith(self::O . '/loops/ has more than 100 versions', $report->errors[0]);
        $this->assertStringContainsString('(first seen on ' . self::O . '/loops/query-1-page/100/)', $report->errors[0]);
        $this->assertTrue($this->asked_for('/loops/query-1-page/101/'));
        $this->assertFalse($this->asked_for('/loops/query-1-page/102/'));
    }

    public function test_the_versions_saved_are_counted_in_one_warning(): void
    {
        $report = $this->export(
            self::loop_versions('/a/', 'query-1-page', range(2, 5)) + self::loop_versions('/b/', 'query-2-page', range(2, 3))
            + ['/' => self::page('<a href="/a/">a</a><a href="/b/">b</a>')]
        );
        $this->assertSame([], $report->errors);
        $this->assertSame(['6 pages saved as versions of paginated Query Loops, on 2 pages.'], $report->warnings);
    }

    public function test_one_version_on_one_page_is_counted_in_the_singular(): void
    {
        $report = $this->export(self::loop_versions('/a/', 'query-1-page', [2]) + ['/' => self::page('<a href="/a/">a</a>')]);
        $this->assertSame(['1 page saved as versions of paginated Query Loops, on 1 page.'], $report->warnings);
    }

    public function test_a_version_not_saved_is_not_counted(): void
    {
        $report = $this->export([
            '/' => self::page('<a href="/a/">a</a>'),
            '/a/' => self::page('<a href="/a/query-1-page/2/">2</a><a href="/a/query-1-page/3/">3</a>'),
            '/a/query-1-page/2/' => self::page('<p>2</p>'),
            '/a/query-1-page/3/' => ['status' => 404, 'body' => 'gone'],
        ]);
        $this->assertCount(1, $report->errors);
        $this->assertSame(['1 page saved as versions of paginated Query Loops, on 1 page.'], $report->warnings);
    }

    public function test_a_site_with_no_versions_has_no_count(): void
    {
        $report = $this->export(['/' => self::page('<a href="/a/">a</a>'), '/a/' => self::page('a')]);
        $this->assertSame([], $report->warnings);
    }

    public function test_the_request_ceiling_counts_the_versions_queued(): void
    {
        // A loop on every post's template: each post has its own versions, and the crawl reaches the cap.
        $routes = ['/' => self::page(implode('', array_map(fn ($i) => "<a href=\"/p$i/\">$i</a>", range(1, 5))))];
        foreach (range(1, 5) as $i) {
            $routes += self::loop_versions("/p$i/", 'query-1-page', range(2, 4));
        }
        $report = $this->export($routes, ['/'], 10);
        $this->assertCount(1, $report->errors);
        $this->assertStringStartsWith('Stopped at 10 requests, the most one export makes, with ', $report->errors[0]);
        $this->assertMatchesRegularExpression(
            '/ Of the addresses this export queued, \d+ were versions of paginated Query Loops, on \d+ pages: a loop in a template every post uses gives every post its own\.$/',
            $report->errors[0]
        );
    }

    public function test_the_request_ceiling_counts_them_exactly(): void
    {
        // /a/ and /b/ queue 3 versions each before the cap (404 probe, /, /a/, /b/, then the versions).
        $report = $this->export(
            self::loop_versions('/a/', 'query-1-page', range(2, 4)) + self::loop_versions('/b/', 'query-1-page', range(2, 4))
            + ['/' => self::page('<a href="/a/">a</a><a href="/b/">b</a>')],
            ['/'],
            5
        );
        $this->assertStringEndsWith(
            ' Of the addresses this export queued, 6 were versions of paginated Query Loops, on 2 pages: a loop in a template every post uses gives every post its own.',
            $report->errors[0]
        );
    }

    public function test_the_request_ceiling_without_versions_says_nothing_of_them(): void
    {
        $links = implode('', array_map(fn ($i) => "<a href=\"/$i/\">$i</a>", range(1, 9)));
        $report = $this->export(['/' => self::page($links)], ['/'], 4);
        $this->assertStringNotContainsString('Query Loop', implode("\n", $report->errors));
    }

    public function test_the_limit_is_per_page(): void
    {
        $report = $this->export(
            self::loop_versions('/a/', 'query-1-page', range(2, 81)) + self::loop_versions('/b/', 'query-1-page', range(2, 81))
            + ['/' => self::page('<a href="/a/">a</a><a href="/b/">b</a>')]
        );
        $this->assertSame([], $report->errors);
        $this->assertCount(160, array_filter($this->fetcher->asked, fn ($u) => str_contains($u, '/query-1-page/')));
    }

    public function test_versions_linked_from_other_versions_count_once(): void
    {
        $routes = self::loop_versions('/loops/', 'query-1-page', range(2, 60));
        $back = implode('', array_map(fn ($k) => "<a href=\"/loops/query-1-page/$k/\">$k</a>", range(2, 60)));
        foreach (range(2, 60) as $k) {
            $routes["/loops/query-1-page/$k/"] = self::page($back);
        }
        $report = $this->export($routes + ['/' => self::page('<a href="/loops/">l</a>')]);
        $this->assertSame([], $report->errors);
        $asked = array_filter($this->fetcher->asked, fn ($u) => str_contains($u, '/loops/query-1-page/'));
        $this->assertCount(59, $asked);
        $this->assertSame(array_values($asked), array_values(array_unique($asked)));
    }

    public function test_a_version_answering_409_is_an_error_naming_the_clash(): void
    {
        $report = $this->export([
            '/' => self::page('<a href="/loops/">l</a>'),
            '/loops/' => self::page('<a href="/loops/query-1-page/2/">2</a>'),
            '/loops/query-1-page/2/' => ['status' => 409, 'body' => 'clash'],
        ]);
        $this->assertCount(1, $report->errors);
        $this->assertStringContainsString(self::O . '/loops/query-1-page/2/', $report->errors[0]);
        $this->assertStringContainsString('paginated Query Loop', $report->errors[0]);
        $this->assertStringContainsString('rename', $report->errors[0]);
        $this->assertStringNotContainsString('answered 409', $report->errors[0]);
    }

    public function test_the_search_page_answering_409_is_an_error_naming_the_clash(): void
    {
        $report = $this->export([
            '/' => self::page('<a href="/search/">s</a>'),
            '/search/' => ['status' => 409, 'body' => 'clash'],
        ]);
        $this->assertSame([self::O . "/search/ is an address of WordPress's own (a page or a route), and Offprint's search page needs it; rename it (linked from " . self::O . '/).'], $report->errors);
    }

    public function test_the_search_clash_message_is_one_the_probe_can_say_too(): void
    {
        $this->assertSame(
            self::O . "/search/ is an address of WordPress's own (a page or a route), and Offprint's search page needs it; rename it",
            Exporter::search_clash(self::O)
        );
    }

    public function test_a_409_under_the_search_page_is_the_usual_error(): void
    {
        $report = $this->export([
            '/' => self::page('<a href="/search/shell/none.html">s</a>'),
            '/search/shell/none.html' => ['status' => 409, 'body' => 'x'],
        ]);
        $this->assertSame([self::O . '/search/shell/none.html answered 409 (linked from ' . self::O . '/).'], $report->errors);
    }

    public function test_a_409_on_an_ordinary_address_is_the_usual_error(): void
    {
        $report = $this->export([
            '/' => self::page('<a href="/about/">a</a>'),
            '/about/' => ['status' => 409, 'body' => 'x'],
        ]);
        $this->assertSame([self::O . '/about/ answered 409 (linked from ' . self::O . '/).'], $report->errors);
    }

    public function test_the_request_ceiling_stops_the_crawl_with_an_error(): void
    {
        $links = implode('', array_map(fn ($i) => "<a href=\"/$i/\">$i</a>", range(1, 9)));
        $report = $this->export(['/' => self::page($links)], ['/'], 4);
        $this->assertErrorContains($report, 'Stopped at 4 requests');
        $this->assertCount(4, $this->fetcher->asked);
    }

    public function test_two_addresses_for_one_file_is_an_error(): void
    {
        $report = $this->export([
            '/' => self::page('<a href="/x/">one</a><a href="/x">two</a>'),
            '/x/' => self::page('one'),
            '/x' => self::page('two'),
        ]);
        $this->assertErrorContains($report, 'x/index.html is already written for ' . self::O . '/x/');
        $this->assertSame('one', file_get_contents("$this->out/x/index.html"));
    }

    public function test_a_body_with_the_local_host_or_the_secret_is_an_error_that_never_prints_the_secret(): void
    {
        $report = $this->export([
            '/' => self::page('<a href="/a/">a</a><a href="/b/">b</a>'),
            '/a/' => self::page('Served from WP.LOCAL'),
            '/b/' => self::page('header was ' . self::SECRET),
        ]);
        $this->assertErrorContains($report, self::O . '/a/ contains wp.local, which must never be published.');
        $this->assertErrorContains($report, self::O . '/b/ contains the export secret, which must never be published.');
        $this->assertStringNotContainsString(self::SECRET, implode("\n", $report->errors));
    }

    public function test_the_404_page_must_be_a_404(): void
    {
        $this->fetcher->missing = ['status' => 200, 'body' => 'Everything exists'];
        $report = $this->export(['/' => self::page('Home')]);
        $this->assertErrorContains($report, 'answered 200, not 404, so there is no 404 page.');
        $this->assertFileDoesNotExist("$this->out/404.html");
    }

    public function test_a_site_that_redirects_everything_says_so(): void
    {
        // A "force HTTPS" plugin that sends every request to itself.
        $this->fetcher->missing = ['status' => 301, 'location' => self::O . '/elsewhere/'];
        $report = $this->export(['/' => self::redirect(self::O . '/')]);
        $this->assertErrorContains($report, 'answered 301 (to ' . self::O . '/elsewhere/), not 404, so there is no 404 page.');
        $this->assertErrorContains($report, self::O . '/ redirects to itself (linked from WordPress).');
        $this->assertSame(0, $report->files);
    }

    public function test_seeds_pass_on_their_notes_and_a_refused_seed_is_an_error(): void
    {
        $exporter = new Exporter(self::O, $this->fetcher, 'wp.local', self::SECRET);
        $report = $exporter->run($this->out, new Seeds(
            [self::O . '/?p=1', self::O . '/'],
            ['Sitemaps are off.'],
            ['WordPress broke.']
        ));
        $this->assertContains('Sitemaps are off.', $report->warnings);
        $this->assertContains('WordPress broke.', $report->errors);
        $this->assertErrorContains($report, 'WordPress gave ' . self::O . '/?p=1 as a starting address, but the export may not fetch it.');
    }

    public function test_slugs_with_wordpress_names_are_exported_and_its_own_addresses_are_not(): void
    {
        $report = $this->export([
            '/' => self::page('<a href="/wp-admin-tips/">a</a><a href="/wp-json-explained/">b</a><a href="/tag/wp-admin/">c</a>'
                . '<a href="/tag/wp-json/">d</a><a href="/blog/wp-login.php">e</a><a href="/wp-admin/">f</a><a href="/wp-json/wp/v2/posts">g</a>'),
            '/wp-admin-tips/' => self::page('Tips'),
            '/wp-json-explained/' => self::page('Explained'),
            '/tag/wp-admin/' => self::page('Tag wp-admin'),
            '/tag/wp-json/' => self::page('Tag wp-json'),
            '/blog/wp-login.php' => self::page('A file', 'text/plain'),
        ]);
        $this->assertSame([], $report->errors);
        foreach (['wp-admin-tips/index.html', 'wp-json-explained/index.html', 'tag/wp-admin/index.html', 'tag/wp-json/index.html', 'blog/wp-login.php'] as $file) {
            $this->assertFileExists("$this->out/$file");
        }
        $this->assertSame([
            self::O . '/ links to ' . self::O . '/wp-admin/, which is not exported.',
            self::O . '/ links to ' . self::O . '/wp-json/wp/v2/posts, which is not exported.',
        ], self::sorted($report->warnings));
        $this->assertNotContains(self::O . '/wp-admin/', $this->fetcher->asked);
        $this->assertNotContains(self::O . '/wp-json/wp/v2/posts', $this->fetcher->asked);
    }

    public function test_only_the_main_feed_is_exported_and_another_feed_is_not_an_error(): void
    {
        $rss = '<?xml version="1.0"?><rss><channel><link>' . self::O . '/</link></channel></rss>';
        $report = $this->export([
            '/' => self::page('<a href="/tag/feed/">tag "feed"</a><a href="/tag/x/feed/">x</a><a href="/feed/">feed</a>'
                . '<a href="/a/">a</a>'),
            '/a/' => self::page('<a href="/tag/x/feed/">x</a><a href="/about/feed">comments</a>'),
            '/tag/feed/' => self::page('Posts tagged feed'),
            '/tag/x/feed/' => self::page($rss, 'application/rss+xml'),
            '/about/feed' => self::redirect(self::O . '/about/feed/'),
            '/about/feed/' => self::page($rss, 'application/atom+xml'),
            '/feed/' => self::page($rss, 'application/rss+xml'),
        ]);
        $this->assertSame([], $report->errors);
        $this->assertSame('Posts tagged feed', file_get_contents("$this->out/tag/feed/index.html"));
        $this->assertSame($rss, file_get_contents("$this->out/feed/index.xml"));
        $this->assertDirectoryDoesNotExist("$this->out/tag/x");
        $this->assertDirectoryDoesNotExist("$this->out/about");
        $this->assertSame([
            self::O . '/ links to ' . self::O . '/tag/x/feed/, which is not exported (2 pages in all).',
            self::O . '/a/ links to ' . self::O . '/about/feed, which is not exported.',
        ], self::sorted($report->warnings));
    }

    public function test_a_feed_no_page_links_to_is_skipped_without_a_word(): void
    {
        $report = $this->export([
            '/' => self::page('Home'),
            '/tag/x/feed/' => self::page('<rss/>', 'application/rdf+xml'),
        ], ['/', '/tag/x/feed/']);
        $this->assertSame([], $report->errors);
        $this->assertSame([], $report->warnings);
        $this->assertDirectoryDoesNotExist("$this->out/tag");
    }

    public function test_it_refuses_a_folder_that_is_not_empty_and_fetches_nothing(): void
    {
        mkdir($this->out);
        touch("$this->out/left-over.html");
        $report = $this->export(['/' => self::page('Home')]);
        $this->assertErrorContains($report, 'is not empty');
        $this->assertSame([], $this->fetcher->asked);
    }
    // --- the second pass: the search files, after the crawl (Task 5) ----------------------------------------------

    /**
     * An export whose $then is asked, once the crawl is done, for more addresses (the search files); it records what it
     * was given, and gives $more.
     *
     * @param array<string, array> $routes
     */
    private function export_then(array $routes, array|string $more, array &$given, int $max_requests = 20000): Report
    {
        foreach ($routes as $path => $route) {
            $this->fetcher->routes[self::O . $path] = $route;
        }
        $exporter = new Exporter(self::O, $this->fetcher, 'wp.local', self::SECRET, $max_requests);
        $calls = 0;
        $report = $exporter->run($this->out, new Seeds([self::O . '/']), function (array $pages) use ($more, &$given, &$calls) {
            $calls++;
            $given = $pages;
            return is_string($more) ? $more : array_map(fn ($p) => str_starts_with($p, 'https://') ? $p : self::O . $p, $more);
        });
        $given['calls'] = $calls;
        return $report;
    }

    public function test_after_the_crawl_it_is_given_the_pages_saved_and_fetches_what_it_gives_back_following_their_links(): void
    {
        $given = [];
        $report = $this->export_then([
            '/' => self::page('<a href="/a/">a</a> <a href="/old/">old</a> <a href="/b">b</a> <link rel="stylesheet" href="/s.css">'),
            '/a/' => self::page('A'),
            '/old/' => self::redirect('/new/'),
            '/new/' => self::page('New'),
            '/b' => self::redirect('/b/'),
            '/b/' => self::page('B'),
            '/s.css' => self::page('p{}', 'text/css'),
            '/search/' => self::page('<a href="/a/">a</a> <a href="/c/">c</a>'),
            '/search/index.json' => self::page('{"v":1}', 'application/json'),
            '/c/' => self::page('C'),
        ], ['/search/', '/search/index.json'], $given);
        $this->assertSame([], $report->errors);
        // Each page saved with its own body: never a redirect's copy (old/), the 404 page, or a stylesheet.
        $this->assertSame([0 => 'index.html', 1 => 'a/index.html', 2 => 'new/index.html', 3 => 'b/index.html', 'calls' => 1], $given);
        $this->assertSame('{"v":1}', file_get_contents("$this->out/search/index.json"));
        $this->assertFileExists("$this->out/search/index.html");
        // Its links are followed as any page's; what the crawl saved already is not asked for again.
        $this->assertSame('C', file_get_contents("$this->out/c/index.html"));
        $this->assertSame(1, count(array_keys($this->fetcher->asked, self::O . '/a/', true)));
        $this->assertSame(10, $report->files);
    }

    public function test_after_the_crawl_a_page_it_gives_that_was_saved_already_is_not_asked_for_again(): void
    {
        $given = [];
        $report = $this->export_then([
            '/' => self::page('<a href="/search/">s</a>'),
            '/search/' => self::page('Search'),
        ], ['/search/'], $given);
        $this->assertSame([], $report->errors);
        $this->assertSame(1, count(array_keys($this->fetcher->asked, self::O . '/search/', true)));
    }

    public function test_after_the_crawl_an_address_it_gives_that_the_crawl_took_already_is_an_error_r26(): void
    {
        // The crawl saved what a page linked to at that address: never the search's file, so the export must not pass.
        $given = [];
        $report = $this->export_then([
            '/' => self::page('<a href="/search/batch/1.html">b</a>'),
            '/search/batch/1.html' => self::page('Not a batch'),
        ], ['/search/batch/1.html'], $given);
        $this->assertSame([self::O . '/search/batch/1.html is one of the search\'s files, but the crawl took it already (linked from ' . self::O . '/).'], $report->errors);
        $this->assertSame(1, count(array_keys($this->fetcher->asked, self::O . '/search/batch/1.html', true)));
    }

    public function test_after_the_crawl_it_is_handed_the_report_for_its_warnings(): void
    {
        $this->fetcher->routes[self::O . '/'] = self::page('Home');
        $exporter = new Exporter(self::O, $this->fetcher, 'wp.local', self::SECRET);
        $report = $exporter->run($this->out, new Seeds([self::O . '/']), function (array $pages, Report $report) {
            $report->warning('a post is left out of the search');
            return [];
        });
        $this->assertSame(['a post is left out of the search'], $report->warnings);
        $this->assertSame([], $report->errors);
    }

    public function test_after_the_crawl_what_it_gives_back_that_fails_is_an_error_as_for_any_address(): void
    {
        $given = [];
        $report = $this->export_then(['/' => self::page('Home')], ['/search/batch/1.html'], $given);
        $this->assertSame([self::O . '/search/batch/1.html answered 404 (linked from WordPress).'], $report->errors);
    }

    public function test_after_the_crawl_the_search_page_answering_409_is_the_clash(): void
    {
        $given = [];
        $report = $this->export_then(['/' => self::page('Home'), '/search/' => ['status' => 409, 'body' => 'clash']], ['/search/'], $given);
        $this->assertSame([Exporter::search_clash(self::O) . ' (linked from WordPress).'], $report->errors);
    }

    public function test_after_the_crawl_an_address_it_may_not_fetch_is_an_error_and_not_asked_for(): void
    {
        $given = [];
        $this->fetcher->routes['https://example.com/search/'] = self::page('elsewhere');
        $report = $this->export_then(['/' => self::page('Home')], ['https://example.com/search/'], $given);
        $this->assertSame(['WordPress gave https://example.com/search/ as a starting address, but the export may not fetch it.'], $report->errors);
        $this->assertNotContains('https://example.com/search/', $this->fetcher->asked);
    }

    public function test_after_the_crawl_words_instead_of_addresses_are_an_error_and_nothing_more_is_fetched(): void
    {
        $given = [];
        $report = $this->export_then(['/' => self::page('Home')], 'Search: no exported post can stand in for a result.', $given);
        $this->assertSame(['Search: no exported post can stand in for a result.'], $report->errors);
        $this->assertSame(1, $given['calls']);
        $this->assertCount(2, $this->fetcher->asked); // the 404 probe and the home page
    }

    public function test_after_the_crawl_nothing_is_asked_when_the_crawl_stopped_at_its_request_limit(): void
    {
        $given = [];
        $report = $this->export_then([
            '/' => self::page('<a href="/a/">a</a><a href="/b/">b</a>'),
            '/a/' => self::page('A'),
            '/b/' => self::page('B'),
        ], ['/search/'], $given, 2);
        $this->assertSame(0, $given['calls']);
        $this->assertNotContains(self::O . '/search/', $this->fetcher->asked);
        $this->assertStringStartsWith('Stopped at 2 requests', $report->errors[0]);
    }

    public function test_after_the_crawl_the_request_limit_holds_for_both_together(): void
    {
        $given = [];
        $report = $this->export_then([
            '/' => self::page('Home'),
            '/search/' => self::page('<a href="/c/">c</a><a href="/d/">d</a>'),
            '/c/' => self::page('C'),
            '/d/' => self::page('D'),
        ], ['/search/'], $given, 4);
        $this->assertSame(1, $given['calls']);
        $this->assertSame('Stopped at 4 requests, the most one export makes, with 1 addresses still to fetch.', $report->errors[0]);
    }

    public function test_with_nothing_to_ask_after_the_crawl_it_is_as_before(): void
    {
        $report = $this->export(['/' => self::page('<a href="/a/">a</a>'), '/a/' => self::page('A')]);
        $this->assertSame([], $report->errors);
        $this->assertSame(3, $report->files);
    }

    // --- search's forms (Task 6): with search on, a GET form to /search/ works; what it sends besides s is lost ---------

    private const FIND = '<form role="search" method="get" action="/search/"><input type="search" name="s"><button>Find</button></form>';

    /** @return list<string> The report's warnings, for an export with search on ($then asks for nothing) of these pages. */
    private function search_warnings(array $routes): array
    {
        $given = [];
        return $this->export_then($routes, [], $given)->warnings;
    }

    public function test_with_search_on_a_get_form_to_the_search_page_is_not_warned_about(): void
    {
        $warnings = $this->search_warnings(['/' => self::page('<a href="/a/">a</a>' . self::FIND), '/a/' => self::page(self::FIND)]);
        $this->assertSame([], $warnings);
    }

    public function test_with_search_off_that_form_is_warned_about_as_any_form_is(): void
    {
        $report = $this->export(['/' => self::page(self::FIND)]);
        $this->assertSame(['a form posting to ' . self::O . '/search/ is on 1 page, first seen on ' . self::O . "/; it won't work on the static site"], $report->warnings);
    }

    public function test_with_search_on_a_form_to_the_search_page_that_is_not_a_search_form_is_still_warned_about(): void
    {
        $warnings = $this->search_warnings(['/' => self::page(
            '<form method="post" action="/search/"><input name="s"></form><form action="/search/"><input name="q"></form>'
        )]);
        $this->assertSame([
            'a form posting to ' . self::O . '/search/ is on 1 page, first seen on ' . self::O . "/; it won't work on the static site",
            'a form posting to ' . self::O . '/search/ is on 1 page, first seen on ' . self::O . "/; it won't work on the static site",
        ], $warnings);   // the post form and the get form that sends no s: each as it was
    }

    public function test_with_search_on_a_form_to_the_home_page_is_still_warned_about(): void
    {
        // Export mode points search forms at /search/; one it left alone (here, as printed) is what it always was.
        $warnings = $this->search_warnings(['/' => self::page('<form action="/"><input name="s"></form>')]);
        $this->assertSame(['a form posting to ' . self::O . "/ is on 1 page, first seen on " . self::O . "/; it won't work on the static site"], $warnings);
    }

    public function test_a_search_form_with_extra_fields_says_what_the_static_search_ignores(): void
    {
        $form = '<form method="get" action="/search/"><input name="s"><input type="hidden" name="post_type" value="product">'
            . '<select name="lang"><option>en</option></select><input type="submit" value="Go"></form>';
        $warnings = $this->search_warnings(['/' => self::page('<a href="/a/">a</a>' . $form), '/a/' => self::page($form)]);
        // Once however many pages carry it, for the first page that had it.
        $this->assertSame([
            'a search form on ' . self::O . '/ sends post_type, lang as well as the words; the static site\'s search ignores them',
        ], $warnings);
    }

    public function test_two_search_forms_that_send_different_extras_are_two_warnings_and_the_same_extras_one(): void
    {
        $warnings = $this->search_warnings(['/' => self::page(
            '<a href="/a/">a</a><form action="/search/"><input name="s"><input name="cat"></form>'
            . '<form action="/search/"><input name="s"><input name="tag"></form>'
        ), '/a/' => self::page('<form action="/search/"><input name="s"><input name="cat"></form>')]);
        $this->assertSame([
            'a search form on ' . self::O . '/ sends cat as well as the words; the static site\'s search ignores them',
            'a search form on ' . self::O . '/ sends tag as well as the words; the static site\'s search ignores them',
        ], $warnings);
    }

    public function test_a_field_name_in_the_warning_is_plain_characters(): void
    {
        $warnings = $this->search_warnings(['/' => self::page('<form action="/search/"><input name="s"><input name="a b&lt;c"></form>')]);
        $this->assertSame(['a search form on ' . self::O . '/ sends a?b<c as well as the words; the static site\'s search ignores them'], $warnings);
    }

    public function test_with_search_off_a_form_with_extra_fields_gets_no_such_warning(): void
    {
        $report = $this->export(['/' => self::page('<form action="/search/"><input name="s"><input name="cat"></form>')]);
        $this->assertCount(1, $report->warnings);
        $this->assertStringStartsWith('a form posting to', $report->warnings[0]);
    }
}
