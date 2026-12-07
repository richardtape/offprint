<?php
declare(strict_types=1);

namespace Offprint;

// Loaded by WordPress, WP-CLI or PHPUnit; never requested on its own.
if (!defined('ABSPATH') && PHP_SAPI !== 'cli') {
    exit;
}

/**
 * WordPress core's Query Loop pagination format, and the plain path a static site saves each page at.
 *
 * Core pages a Query Loop with a query string: ?query-page=N for a loop with no id, ?query-ID-page=N for one with
 * an id, and a filler "cst" that core adds to the first link (wp-includes/blocks/query-pagination-numbers.php,
 * trac #53868; it changes nothing). Core's page-1 number link carries only that filler (and the other loops' keys,
 * when they are in the address), so a query of the filler alone is page 1, the page itself. A static file can't answer a query string, so each such page is saved at a
 * folder of its own: /loops/ + query-1-page/2/ for ?query-1-page=2.
 *
 * This is the one place the tool knows core's format (the owner accepted that bend of "no block by name": the
 * format is core's, not a theme's or plugin's, and having one reader means no second, looser one). The query is
 * split here and each part matched whole: never parse_str, which decodes and folds repeated keys, so anything
 * else in a query (an odd spelling, a repeat, a second parameter) is "not pagination" and left as printed.
 * Nothing is decoded: a segment is compared as written. No WordPress function: this runs under plain PHPUnit.
 */
final class Query_Pages
{
    // A page number is at most 6 digits and never 0 or zero-padded, so one page has one spelling.
    private const KEY = '/^query(?:-(0|[1-9][0-9]{0,5}))?-page$/D';
    private const PAGE = '/^[1-9][0-9]{0,5}$/D';

    /**
     * The raw query (no "?", never decoded) as key => page in canonical order, page 1s dropped (page 1 is the
     * page itself). [] when every page is 1. Null when it is not a pagination query: empty, any other key, a
     * repeated key, "cst" with a value or twice, or a key or value that isn't exactly core's.
     *
     * @return array<string,int>|null
     */
    public static function from_query(string $query): ?array
    {
        $pages = [];
        $filler = false;
        foreach (explode('&', $query) as $part) {
            if ($part === 'cst') {
                if ($filler) {
                    return null;
                }
                $filler = true;
                continue;
            }
            $eq = strpos($part, '=');
            if ($eq === false) {
                return null;
            }
            $key = substr($part, 0, $eq);
            $value = substr($part, $eq + 1);
            if (!preg_match(self::KEY, $key) || !preg_match(self::PAGE, $value) || isset($pages[$key])) {
                return null;
            }
            $pages[$key] = (int) $value;
        }
        // Page 1 has no query in core's own first-page link, so it is no part of a page's address.
        $pages = array_filter($pages, static fn(int $n): bool => $n !== 1);
        return self::sorted($pages);
    }

    /** @param array<string,int> $pages */
    public static function to_query(array $pages): string
    {
        $parts = [];
        foreach (self::sorted($pages) as $key => $n) {
            $parts[] = "$key=$n";
        }
        return implode('&', $parts);
    }

    /**
     * The path a page is saved at: the folder, then a "key/number/" pair for each page. Null unless $path is a
     * folder (ends in "/"): a file's path has nowhere to put them.
     *
     * @param array<string,int> $pages
     */
    public static function to_path(string $path, array $pages): ?string
    {
        if (!str_ends_with($path, '/')) {
            return null;
        }
        foreach (self::sorted($pages) as $key => $n) {
            $path .= "$key/$n/";
        }
        return $path;
    }

    /**
     * The folder and pages of a canonical path form (raw segments, never decoded), or null: no pair, a page 1 or
     * a padded number, pairs out of canonical order or repeated, or anything after the last pair.
     *
     * @return array{path:string,pages:array<string,int>}|null
     */
    public static function from_path(string $path): ?array
    {
        if (strlen($path) < 2 || $path[0] !== '/' || !str_ends_with($path, '/')) {
            return null;
        }
        $segments = explode('/', substr($path, 1, -1));
        $pages = [];
        while (count($segments) >= 2) {
            $value = $segments[count($segments) - 1];
            $key = $segments[count($segments) - 2];
            if (!preg_match(self::KEY, $key) || !preg_match(self::PAGE, $value) || $value === '1') {
                break;
            }
            array_splice($segments, -2);
            array_unshift($pages, [$key, (int) $value]);
        }
        if ($pages === []) {
            return null;
        }
        $found = [];
        foreach ($pages as [$key, $n]) {
            if (isset($found[$key])) {
                return null;
            }
            $found[$key] = $n;
        }
        // Only the canonical order is a path the tool wrote: one page, one address.
        if (array_keys($found) !== array_keys(self::sorted($found))) {
            return null;
        }
        return [
            'path' => '/' . ($segments === [] ? '' : implode('/', $segments) . '/'),
            'pages' => $found,
        ];
    }

    /**
     * A link on the page at $page_url (its real address, query included), as the path form: $origin plus the
     * path. Only when the link resolves to $origin, has the page's own path and carries a pagination query;
     * else null, and the link is left as printed.
     */
    public static function rewrite_href(string $href, string $page_url, string $origin): ?string
    {
        $resolved = Links::resolve($href, $page_url);
        if ($resolved === null || !str_starts_with($resolved, $origin . '/')) {
            return null;
        }
        $rest = substr($resolved, strlen($origin));
        $q = strpos($rest, '?');
        if ($q === false) {
            return null;
        }
        $path = substr($rest, 0, $q);
        if ($path !== (parse_url($page_url, PHP_URL_PATH) ?? '/')) {
            return null;
        }
        $pages = self::from_query(substr($rest, $q + 1));
        if ($pages === null) {
            return null;
        }
        $saved = self::to_path($path, $pages);
        return $saved === null ? null : $origin . $saved;
    }

    /**
     * Canonical order: "query-page" first, then "query-N-page" by N as a number.
     *
     * @param array<string,int> $pages
     * @return array<string,int>
     */
    private static function sorted(array $pages): array
    {
        $rank = static function (string $key): int {
            return preg_match('/^query-(\d+)-page$/', $key, $m) ? (int) $m[1] : -1;
        };
        uksort($pages, static fn(string $a, string $b): int => $rank($a) <=> $rank($b));
        return $pages;
    }
}
