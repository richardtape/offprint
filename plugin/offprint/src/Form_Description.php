<?php
declare(strict_types=1);

namespace Offprint;

// Loaded by WordPress, WP-CLI or PHPUnit; never requested on its own.
if (!defined('ABSPATH') && PHP_SAPI !== 'cli') {
    exit;
}

/**
 * A form's description, contract 1: what a forms plugin's integration tells the page's script about one of its forms.
 * The inputs the script reads, by name (it reads nothing else, so the forms plugin's own hidden inputs are never
 * sent), how each is checked, the plugin's own words for each problem and for sending, the class names it marks a
 * failing field with, and what the form shows once it is sent. The integration gives it (Forms: offprint_describe_form)
 * and it is printed in the page's footer as JSON (block()), beside the pigeonhole's block.
 *
 * It is the integration's, and the integration is a plugin WordPress can write, so nothing in it is trusted: checked()
 * holds it to exactly the keys of contract 1, each of its type and within its limits, every name and class name by
 * pattern, every word one line, and the whole to MAX_BYTES. What it says is checked in the browser as a courtesy to a
 * visitor, never as a defence: the forms plugin checks every value again when the owner collects.
 *
 * No WordPress function is used: this is unit-tested (tests/php/FormDescriptionTest.php), and the Mac's checks can
 * hold a published page's description to the same rules.
 */
final class Form_Description
{
    /** The contract a description is written for. One of any other is refused: its meaning is not this one's. */
    public const CONTRACT = 1;
    /** The most a description may be, written out as its block's JSON. */
    public const MAX_BYTES = 65536;
    /** The class of a description's block: the loader finds every form's by this. */
    public const BLOCK_CLASS = 'offprint-form';
    /** Which integration answers for a form: the envelope's handler (lib/pigeonhole.php), as a pattern. */
    public const HANDLER = '[a-z0-9-]{1,40}';
    /** That plugin's own id for the form: the envelope's form. */
    public const FORM = '[A-Za-z0-9_-]{1,40}';

    /** The attribute that names the form a block describes: the same as Forms::MARK, kept here so this file needs no other. */
    private const MARK = 'data-offprint-form';
    /** The most inputs a description may name in all: as many values as a submission may hold (lib/pigeonhole.php). */
    private const MAX_INPUTS = 200;
    /** An input's name: as a value's name in the envelope, which is what the script sends it under. */
    private const NAME = '[A-Za-z0-9_.-]{1,80}';
    private const TYPES = ['line', 'text', 'email', 'url', 'tel', 'number', 'one-of', 'any-of', 'check', 'same-as'];
    /** The types whose max is a number of characters. */
    private const TEXT_TYPES = ['line', 'text', 'email', 'url', 'tel'];
    /** A field's keys, in the order a checked one has them. */
    private const FIELD_KEYS = ['name', 'inputs', 'label', 'type', 'required', 'min', 'max', 'options', 'container', 'message_at'];
    private const SAYS = ['required', 'email', 'url', 'number', 'long', 'choice', 'mismatch', 'sending', 'failed'];
    private const MARKS = ['field_error', 'message'];
    /**
     * A mark: 1 to 4 class names, one space apart, and no other space (a forms plugin's theme may style a message only
     * when it has two classes). The script splits it on that one space and adds each name to an element's classes as it
     * is, so each must be a class name and nothing else.
     */
    private const CLASSES = '[A-Za-z_][A-Za-z0-9_-]{0,60}(?: [A-Za-z_][A-Za-z0-9_-]{0,60}){0,3}';
    /**
     * What a line may not hold, as lib/pigeonhole.php holds a name to one line: no control character, and none of the
     * characters that end a line or turn the direction of the text around it (words that read as others). Bytes that
     * are not UTF-8 are not a line either (the match fails).
     */
    private const NOT_ONE_LINE = '/[\p{Cc}\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';
    /**
     * As Pigeonhole::block() writes its block: "<", ">" and "&" written as escapes, so that nothing in a description
     * (a label of "</script>", say) can end the element it is printed in, or begin markup.
     */
    private const JSON = JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR;

    /** A form's name in a page, HANDLER:FORM; '' when its handler or its form is not a name. */
    public static function name(mixed $handler, mixed $form): string
    {
        return self::matches(self::HANDLER, $handler) && self::matches(self::FORM, $form) ? "$handler:$form" : '';
    }

    /**
     * The description, checked, with its keys (and each field's, and its words') in one order whatever order they
     * came in; or why it is not one, in fixed words that repeat nothing it holds.
     */
    public static function checked(mixed $d): array|string
    {
        if (!is_array($d)) {
            return 'it is not an object';
        }
        $keys = array_map('strval', array_keys($d));
        if (array_diff($keys, ['handler', 'form', 'contract', 'fields', 'says', 'marks', 'confirmation']) !== []) {
            return 'it has a key a description does not have';
        }
        if (array_diff(['handler', 'form', 'contract', 'fields', 'says', 'confirmation'], $keys) !== []) {
            return 'it lacks a key a description has';
        }
        if (!self::matches(self::HANDLER, $d['handler'])) {
            return 'its handler is not a name';
        }
        if (!self::matches(self::FORM, $d['form'])) {
            return 'its form is not a name';
        }
        if ($d['contract'] !== self::CONTRACT) {
            return 'it is for a contract other than 1';
        }
        if (!is_array($d['fields']) || !array_is_list($d['fields']) || count($d['fields']) < 1 || count($d['fields']) > 200) {
            return 'its fields are not a list of 1 to 200';
        }
        $fields = [];
        $names = [];
        foreach ($d['fields'] as $field) {
            $field = self::field($field);
            if (is_string($field)) {
                return $field;
            }
            // Each value is sent under its input's name: one name in two fields would be one value checked two ways.
            foreach ($field['inputs'] ?? [$field['name']] as $name) {
                if (isset($names["n$name"])) {
                    return 'a name is in two fields';
                }
                $names["n$name"] = true;
            }
            $fields[] = $field;
        }
        // The script sends a value under each name, and a submission holds no more values than this
        // (lib/pigeonhole.php): a form that names more could never be collected.
        if (count($names) > self::MAX_INPUTS) {
            return 'it names more than 200 inputs in all';
        }

        $says = self::exactly($d['says'], self::SAYS);
        if ($says === null) {
            return 'its says are not exactly required, email, url, number, long, choice, mismatch, sending and failed';
        }
        foreach ($says as $words) {
            if (!self::one_line($words, 1, 300)) {
                return 'one of its says is not one line of 1 to 300 bytes';
            }
        }

        $out = ['handler' => $d['handler'], 'form' => $d['form'], 'contract' => self::CONTRACT, 'fields' => $fields, 'says' => $says];
        if (array_key_exists('marks', $d)) {
            $marks = self::exactly($d['marks'], self::MARKS);
            if ($marks === null) {
                return 'its marks are not a field_error and a message';
            }
            foreach ($marks as $mark) {
                if (!self::matches(self::CLASSES, $mark)) {
                    return 'one of its marks is not 1 to 4 class names, one space apart';
                }
            }
            $out['marks'] = $marks;
        }

        $c = $d['confirmation'];
        if (is_array($c) && count($c) === 1 && ($c['type'] ?? null) === 'message') {
            $out['confirmation'] = ['type' => 'message'];
        } elseif (is_array($c) && count($c) === 2 && ($c['type'] ?? null) === 'redirect' && array_key_exists('to', $c)) {
            // Where the browser takes a visitor who has just sent the form: a path of the site's own, as lib/pigeonhole.php
            // takes a submission's page, and never one a browser reads as another origin. So not a whole address, not
            // two slashes (//host), and no backslash anywhere: a browser reads a backslash in an http(s) address's path
            // as a slash, so /\host is //host too.
            if (!is_string($c['to']) || strlen($c['to']) > 500 || str_contains($c['to'], '\\')
                || preg_match('/\A\/(?!\/)[^\p{Cc}]*\z/Du', $c['to']) !== 1) {
                return "its confirmation's path is not a path on the site";
            }
            $out['confirmation'] = ['type' => 'redirect', 'to' => $c['to']];
        } else {
            return 'its confirmation is not a message or a redirect';
        }

        if (strlen(json_encode($out, self::JSON)) > self::MAX_BYTES) {
            return 'it is longer than a description may be';
        }
        return $out;
    }

    /**
     * The block a page carries a checked description in: JSON, in a script element no browser runs, marked with the
     * form's name, for the script to find beside the form of that name.
     */
    public static function block(array $checked): string
    {
        $name = htmlspecialchars($checked['handler'] . ':' . $checked['form'], ENT_QUOTES, 'UTF-8');
        return '<script type="application/json" class="' . self::BLOCK_CLASS . '" ' . self::MARK . '="' . $name . '">'
            . json_encode($checked, self::JSON) . '</script>';
    }

    /** One field, checked and in order; or why not. */
    private static function field(mixed $f): array|string
    {
        if (!is_array($f)) {
            return 'a field is not an object';
        }
        if (array_diff(array_map('strval', array_keys($f)), self::FIELD_KEYS) !== []) {
            return 'a field has a key a field does not have';
        }
        // A field is one input (a name), or several (a set of checkboxes, a name in parts, an address typed twice).
        $one = array_key_exists('name', $f);
        $several = array_key_exists('inputs', $f);
        if ($one && $several) {
            return 'a field has both a name and inputs';
        }
        if (!$one && !$several) {
            return 'a field has neither a name nor inputs';
        }
        if ($one && !self::matches(self::NAME, $f['name'])) {
            return "a field's name is not one";
        }
        if ($several) {
            $inputs = $f['inputs'];
            $ok = is_array($inputs) && array_is_list($inputs) && count($inputs) >= 2 && count($inputs) <= 100;
            foreach ($ok ? $inputs : [] as $name) {
                $ok = $ok && self::matches(self::NAME, $name);
            }
            if (!$ok || count(array_unique($inputs)) !== count($inputs)) {
                return "a field's inputs are not 2 to 100 distinct names";
            }
        }
        if (!self::one_line($f['label'] ?? null, 0, 200)) {
            return "a field's label is not one line of at most 200 bytes";
        }
        $type = $f['type'] ?? null;
        if (!in_array($type, self::TYPES, true)) {
            return "a field's type is not one this Offprint knows";
        }
        // A choice of several is sent as its inputs, each under its own name, as a string (a set of checkboxes, each
        // printed under a name of its own). One name for several choices (a list that takes more than one, or checkboxes
        // that share a name) would send one string for all of them, and the visitor would be told it was sent: such a
        // form waits for a contract that sends a list.
        if ($type === 'any-of' && $one) {
            return 'a choice of several has one name, not its inputs';
        }
        if (array_key_exists('required', $f) && !is_bool($f['required'])) {
            return "a field's required is not true or false";
        }
        // A text's max is a number of characters; a number's min and max are numbers; no other type has either.
        if (in_array($type, self::TEXT_TYPES, true)) {
            if (array_key_exists('min', $f)) {
                return 'a field has a min or max its type does not take';
            }
            if (array_key_exists('max', $f) && (!is_int($f['max']) || $f['max'] < 1 || $f['max'] > 30000)) {
                return "a field's max is not a whole number of characters from 1 to 30000";
            }
        } elseif ($type === 'number') {
            foreach (['min', 'max'] as $key) {
                if (array_key_exists($key, $f) && !((is_int($f[$key]) || is_float($f[$key])) && is_finite((float) $f[$key]))) {
                    return "a field's min or max is not a number";
                }
            }
        } elseif (array_key_exists('min', $f) || array_key_exists('max', $f)) {
            return 'a field has a min or max its type does not take';
        }
        if (array_key_exists('options', $f)) {
            // A choice of one, of one input (a drop-down, radio buttons that share a name), names its options; a choice
            // of several is its inputs, and has none.
            if (!$one || $type !== 'one-of') {
                return 'a field has options it does not take';
            }
            $options = $f['options'];
            $ok = is_array($options) && array_is_list($options) && count($options) >= 1 && count($options) <= 500;
            foreach ($ok ? $options : [] as $option) {
                $ok = $ok && is_string($option) && preg_match('//u', $option) === 1;
            }
            if (!$ok) {
                return "a field's options are not 1 to 500 strings";
            }
        }
        // The id of the element that wraps the field, where the script puts the field's message and marks: found by
        // getElementById, never read as a selector.
        if (array_key_exists('container', $f) && !self::matches('[A-Za-z][A-Za-z0-9_:.-]{0,80}', $f['container'])) {
            return "a field's container is not an id";
        }
        if (array_key_exists('message_at', $f)) {
            if ($f['message_at'] !== 'after-label' && $f['message_at'] !== 'end') {
                return "a field's message_at is not after-label or end";
            }
            if (!array_key_exists('container', $f)) {
                return 'a field has a message_at and no container';
            }
        }
        if ($type === 'same-as' && (!$several || count($f['inputs']) !== 2)) {
            return 'a same-as field does not have exactly two inputs';
        }
        $out = [];
        foreach (self::FIELD_KEYS as $key) {
            if (array_key_exists($key, $f)) {
                $out[$key] = $f[$key];
            }
        }
        return $out;
    }

    /**
     * An object with exactly these keys, its members in their order; null for anything else.
     *
     * @param string[] $keys
     */
    private static function exactly(mixed $object, array $keys): ?array
    {
        if (!is_array($object) || count($object) !== count($keys)) {
            return null;
        }
        $out = [];
        foreach ($keys as $key) {
            if (!array_key_exists($key, $object)) {
                return null;
            }
            $out[$key] = $object[$key];
        }
        return $out;
    }

    /** Whether $value is text that is wholly $pattern. */
    private static function matches(string $pattern, mixed $value): bool
    {
        return is_string($value) && preg_match('/\A' . $pattern . '\z/D', $value) === 1;
    }

    /** Whether $text is one line of UTF-8, from $min to $max bytes. */
    private static function one_line(mixed $text, int $min, int $max): bool
    {
        return is_string($text) && strlen($text) >= $min && strlen($text) <= $max && preg_match(self::NOT_ONE_LINE, $text) === 0;
    }
}
