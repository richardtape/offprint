<?php
declare(strict_types=1);

namespace Offprint;

// Loaded by WordPress, WP-CLI or PHPUnit; never requested on its own.
if (!defined('ABSPATH') && PHP_SAPI !== 'cli') {
    exit;
}

/**
 * Which form on an exported page is a search form, and what it sends besides the words. The decisions only: no
 * WordPress function, so PHPUnit runs it. Export mode (Export_Mode::point_search_forms()) points each form this accepts
 * at /search/, where the static site's search is; the exporter says what its extra fields lose.
 *
 * A search form is WordPress's own kind: GET (or no method, which is GET), sent to the site's home page, with a control
 * named s. It is read as a browser would read it: the action resolved against the page's address, a query or fragment
 * in it left out (a GET form's own query is dropped by the browser on submit), the host compared in any case. Nothing
 * of a theme or a block is known here.
 */
final class Search_Forms
{
    /** What a search form's action is made: a path, as lib/search.php's offprint_search_form_ok() requires. */
    public const ACTION = '/search/';

    /**
     * @param string        $method     The form's method as written ('' when it has none).
     * @param string        $action_url The form's action as written ('' when it has none: the page itself).
     * @param string        $page_url   The page's own address, which a relative action is read against.
     * @param string        $origin     The site's public origin, no slash at the end.
     * @param array<int, string> $names The names of the form's own controls.
     */
    public static function is_search_form(string $method, string $action_url, string $page_url, string $origin, array $names): bool
    {
        if (!in_array(strtolower(trim($method, "\t\n\f\r ")), ['', 'get'], true) || !in_array('s', $names, true)) {
            return false;
        }
        $action = trim($action_url, "\t\n\f\r ");
        // No action is the page itself; its query and fragment are not part of where a form sends.
        $resolved = $action === '' ? preg_replace('~#.*$~s', '', $page_url) : Links::resolve($action, $page_url);
        if (!is_string($resolved) || preg_match('~^(https?)://([^/?#]+)([^?#]*)~i', $resolved, $r) !== 1) {
            return false;
        }
        return strtolower($r[1] . '://' . $r[2]) === strtolower($origin) && ($r[3] === '' || $r[3] === '/');
    }

    /**
     * The names a search form sends besides s, each once, in order: what the static site's search ignores.
     *
     * @param array<int, string> $names
     * @return list<string>
     */
    public static function extra_fields(array $names): array
    {
        return array_values(array_unique(array_filter($names, static fn (string $n): bool => $n !== 's')));
    }

    /** A control's name as the report shows it: plain characters, and cut short (a name is the site's own markup). */
    public static function show_name(string $name): string
    {
        $shown = (string) preg_replace('/[^\x21-\x7e]/', '?', $name);
        return strlen($shown) > 40 ? substr($shown, 0, 40) . '...' : $shown;
    }
}
