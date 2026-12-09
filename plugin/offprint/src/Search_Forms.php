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

    /**
     * Each search form in $html (is_search_form()) sent to /search/: only its action changes. Read with WordPress's own
     * HTML tag processor (the one WordPress function this uses, so it runs where WordPress does: tests/e2e.sh asks it
     * of each case below), never by hand. Fail closed, a form is left as printed (and the checks, which want /search/,
     * then refuse it) when:
     *  - it is opened inside another form, or is never closed (a browser drops the one and ends the other at the end of
     *    its parent: the reading here would not be the browser's);
     *  - a control that would make it a search form (the s) is outside it, or says it belongs to a form (a form
     *    attribute), even its own: such a control is never counted as the form's;
     *  - the page ends inside a tag (a chunk of an early flush): the whole page is left as printed.
     * A base element is not honoured in reading the action (the page's own address is used): a base that moved a relative
     * action would be found by the Mac's check of the exported page, which reads it as a browser does.
     */
    public static function point(string $html, string $page_url, string $origin): string
    {
        if (!Search::tag_processor_reads()) {
            return $html; // R35: a tag processor that can't say it stopped short: forms stay as printed (search is off then, so the page is as it was before search)
        }
        $forms = [];   // each form, in the order its tag is met
        $stack = [];   // the forms open now (indexes into $forms)
        $tags = new \WP_HTML_Tag_Processor($html);
        while ($tags->next_tag(['tag_closers' => 'visit'])) {
            $name = strtolower((string) $tags->get_tag());
            if ($name === 'form') {
                if ($tags->is_tag_closer()) {
                    array_pop($stack);
                    continue;
                }
                $forms[] = ['method' => (string) $tags->get_attribute('method'), 'action' => (string) $tags->get_attribute('action'),
                    'names' => [], 'ok' => $stack === []];
                foreach ($stack as $open) {
                    $forms[$open]['ok'] = false;
                }
                $stack[] = count($forms) - 1;
            } elseif ($stack !== [] && !$tags->is_tag_closer() && in_array($name, ['input', 'select', 'textarea', 'button'], true)) {
                $control = $tags->get_attribute('name');
                if (is_string($control) && $control !== '' && $tags->get_attribute('form') === null) {
                    $forms[end($stack)]['names'][] = $control;
                }
            }
        }
        foreach ($stack as $open) {
            $forms[$open]['ok'] = false; // never closed
        }
        if ($tags->paused_at_incomplete_token()) {
            return $html;
        }
        $point = [];
        foreach ($forms as $i => $form) {
            $point[$i] = $form['ok'] && self::is_search_form($form['method'], $form['action'], $page_url, $origin, $form['names']);
        }
        if (!in_array(true, $point, true)) {
            return $html;
        }
        $tags = new \WP_HTML_Tag_Processor($html);
        $i = -1;
        while ($tags->next_tag(['tag_name' => 'form'])) {
            if ($point[++$i] ?? false) {
                $tags->set_attribute('action', self::ACTION);
            }
        }
        return $tags->get_updated_html();
    }
}
