<?php
declare(strict_types=1);

namespace Offprint;

// Loaded by WordPress, WP-CLI or PHPUnit; never requested on its own.
if (!defined('ABSPATH') && PHP_SAPI !== 'cli') {
    exit;
}

/**
 * Hands one form's submission, sent to the site's pigeonhole, to whichever plugin answers for its form.
 *
 * The Mac opens, checks and sorts a submission (lib/pigeonhole.php) before this is handed it, on a pipe, by
 * wp offprint import-submission (Import::run() sends a form's line here). Offprint knows no forms plugin: it asks the
 * filter offprint_import_form, and the integration whose handler the submission names answers. What a value means is
 * that plugin's to decide, and it checks every value against its own form; parse() is this side's own second look at
 * the line's shape, as Import::parse() is for a comment.
 *
 * An integration is a plugin WordPress can write, and what it gives back is data: line() makes the import's one line
 * only of exactly the shapes it knows, and of anything else no line at all (no answer: bin/collect leaves the file in
 * the spool and counts a failure). What it prints while it is asked is never printed (ask()). parse(), line() and
 * ask() use no WordPress function and are unit-tested (tests/php/FormImportTest.php); run() needs a real WordPress
 * (tests/e2e.sh).
 */
final class Form_Import
{
    /** The line WordPress answers when no active plugin answers for the form. */
    public const UNHANDLED = 'unhandled';
    /**
     * The import's own last line when the plugin gave no answer this Offprint knows (last_line()): fixed, and of no shape
     * bin/collect takes for either kind (not "imported", "already", "refused" or "unhandled"), so it reads no answer.
     */
    public const NO_ANSWER = 'no answer';
    /** The most a time taken may be, as lib/pigeonhole.php holds it (OFFPRINT_PIGEONHOLE_MAX_INT). */
    private const MAX_INT = 2147483647;
    /** The longest line the Mac writes for a form, before its line end (OFFPRINT_PIGEONHOLE_FORM_BYTES). */
    private const LINE_BYTES = 32768;

    /**
     * One checked form, as the Mac sent it; or why it is not one. Held to what lib/pigeonhole.php writes for a form:
     * exactly its keys; a handler and a form by their patterns; at most 200 values, each named by its pattern, and
     * each text or a list of at most 100 texts, with no control character but line ends and tabs.
     *
     * @return array{handler:string,form:string,id:string,ts:int,page:string,values:array<string|int,string|string[]>,hp:string,elapsed:int}|string
     */
    public static function parse(string $json): array|string
    {
        $no = 'it is not a checked form';
        // What the Mac writes: at most 32768 bytes, and one line end.
        $text = str_ends_with($json, "\n") ? substr($json, 0, -1) : $json;
        if (strlen($text) > self::LINE_BYTES) {
            return 'it is longer than a submission';
        }
        // As objects: an object and a list are told apart (as arrays an empty object is a list), and no deeper than
        // the Mac reads a form (a list in a list is too deep).
        $d = json_decode($text, false, 5);
        if (!is_object($d) || !self::keys($d, array('v', 'kind', 'id', 'ts', 'page', 'fields'))) {
            return $no;
        }
        if ($d->v !== 1 || $d->kind !== 'form' || !is_int($d->ts)) {
            return $no;
        }
        if (!is_string($d->id) || preg_match('/\A[0-9a-f]{32}\z/D', $d->id) !== 1) {
            return $no;
        }
        if (!is_string($d->page) || strlen($d->page) > 500 || preg_match('/\A\/(?!\/)[^\p{Cc}]*\z/Du', $d->page) !== 1) {
            return $no;
        }
        $f = $d->fields;
        if (!is_object($f) || !self::keys($f, array('handler', 'form', 'hp', 'elapsed', 'values'))) {
            return $no;
        }
        if (!is_string($f->handler) || preg_match('/\A[a-z0-9-]{1,40}\z/D', $f->handler) !== 1) {
            return $no;
        }
        if (!is_string($f->form) || preg_match('/\A[A-Za-z0-9_-]{1,40}\z/D', $f->form) !== 1) {
            return $no;
        }
        if (!is_string($f->hp) || strlen($f->hp) > 200 || preg_match('/[\p{Cc}\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $f->hp) !== 0) {
            return $no;
        }
        if (!is_int($f->elapsed) || $f->elapsed < 0 || $f->elapsed > self::MAX_INT) {
            return $no;
        }
        if (!is_object($f->values)) {
            return $no;
        }
        $values = get_object_vars($f->values);
        if (count($values) > 200) {
            return $no;
        }
        foreach ($values as $name => $value) {
            if (preg_match('/\A[A-Za-z0-9_.-]{1,80}\z/D', (string) $name) !== 1) {
                return $no;
            }
            $texts = is_array($value) && array_is_list($value) && count($value) <= 100 ? $value : array($value);
            foreach ($texts as $text) {
                if (!is_string($text) || preg_match('/(?![\n\r\t])[\p{Cc}\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $text) !== 0) {
                    return $no;
                }
            }
        }
        return array(
            'handler' => $f->handler,
            'form' => $f->form,
            'id' => $d->id,
            'ts' => $d->ts,
            'page' => $d->page,
            'values' => $values,
            'hp' => $f->hp,
            'elapsed' => $f->elapsed,
        );
    }

    /** Whether $object has exactly these keys, no more and no fewer. */
    private static function keys(object $object, array $keys): bool
    {
        $has = array_map('strval', array_keys(get_object_vars($object)));
        sort($has);
        sort($keys);
        return $has === $keys;
    }

    /**
     * The import's one line for what an integration gave back, or '' (no answer). Only these, exactly (their keys and
     * no others, each of its type: a ref is an int, never a numeric string):
     *   ['result' => 'imported', 'ref' => int >= 0, 'state' => 'hold'|'spam'|'problem']  "imported REF STATE"
     *   ['result' => 'already', 'ref' => int >= 0]                                     "already REF"
     *   ['result' => 'refused', 'why' => plain words, a to z, 0 to 9, space , : _ -, 1 to 120]  "refused WHY"
     *   null (nobody answered: the filter's own default)                                 "unhandled"
     * "problem": kept, though it did not pass the form's own checks (the owner's decision, 28 November 2026). A why is
     * not cleaned here, as a comment's refusal is: an integration's that is not plain words is no answer at all.
     */
    public static function line(mixed $answer): string
    {
        if ($answer === null) {
            return self::UNHANDLED;
        }
        if (!is_array($answer)) {
            return '';
        }
        $exactly = static fn (array $keys): bool => count($answer) === count($keys) && array_diff_key(array_flip($keys), $answer) === array();
        $ref = $answer['ref'] ?? null;
        $result = $answer['result'] ?? null;
        if ($result === 'imported' && $exactly(array('result', 'ref', 'state')) && is_int($ref) && $ref >= 0
            && in_array($answer['state'], array('hold', 'spam', 'problem'), true)) {
            return "imported $ref {$answer['state']}";
        }
        if ($result === 'already' && $exactly(array('result', 'ref')) && is_int($ref) && $ref >= 0) {
            return Import::already($ref);
        }
        if ($result === 'refused' && $exactly(array('result', 'why')) && is_string($answer['why'])
            && preg_match('/\A[a-z0-9 ,:_-]{1,120}\z/D', $answer['why']) === 1) {
            return 'refused ' . $answer['why'];
        }
        return '';
    }

    /**
     * Asks: $ask() gives an integration's answer, and this its line (line()), or '' (no answer). bin/collect reads the
     * last line the import prints, and an integration is a plugin WordPress can write, so:
     * - What it prints is printed into a buffer of this one's, whose handler drops it (also when the integration
     *   flushes that buffer, or exits: PHP hands every buffer to its handler at the end).
     * - A throw is no answer.
     * - An integration that ends this buffer is no answer, whatever it gives back: what it prints after that is not
     *   dropped, so the import prints its own fixed line last (last_line(), Command). So is one whose buffer this can't
     *   end (one made so it can't be removed): ending it is not tried again, and what is in it is cleaned when it can be.
     * - An integration that exits while it is asked: a shutdown function, armed before it is asked and disarmed after,
     *   ends what buffers it can and prints the fixed line last.
     * So whatever an integration prints, the last line on stdout is the import's own. What no process can ensure of code
     * running inside it: one that writes to STDOUT itself, then kills its own process (or adds to what PHP does at the
     * end after this has: a shutdown function or a buffer's handler of its own). Any plugin the import loads could do
     * that for a comment too.
     */
    public static function ask(callable $ask): string
    {
        $level = ob_get_level();
        $armed = true;
        register_shutdown_function(static function () use (&$armed, $level): void {
            if ($armed) {
                self::close($level);
                echo self::NO_ANSWER, "\n";
            }
        });
        ob_start(array(self::class, 'discard'));
        try {
            $line = self::line($ask());
        } catch (\Throwable) {
            $line = '';
        }
        // This buffer must still be where it was put (more of the integration's own above it go into it, and are dropped).
        $status = ob_get_status(true);
        if (ob_get_level() <= $level || ($status[$level]['name'] ?? '') !== self::class . '::discard') {
            $line = '';
        }
        if (!self::close($level)) {
            $line = '';
        }
        $armed = false;
        return $line;
    }

    /** The output handler of ask()'s buffer: what an integration prints while it is asked is dropped. */
    public static function discard(string $buffer): string
    {
        return '';
    }

    /**
     * Ends every buffer above $level, dropping what is in each; false when one can't be ended (it was made so that it
     * can't be removed: what is in it is cleaned, when it can be, and no more is tried, since trying again never ends).
     */
    private static function close(int $level): bool
    {
        while (ob_get_level() > $level) {
            if (!@ob_end_clean()) {
                @ob_clean();
                return false;
            }
        }
        return true;
    }

    /**
     * The line the import prints last for a form: its answer's, or for no answer the fixed NO_ANSWER, which bin/collect
     * reads as no answer, whatever an integration printed before it.
     */
    public static function last_line(string $line): string
    {
        return $line === '' ? self::NO_ANSWER : $line;
    }

    /**
     * Hands the form to the plugin that answers for it. $sorted is the Mac's sorter's word: "hold" or "spam".
     *
     * The filter: apply_filters('offprint_import_form', null, array $submission, string $sorted), asked as no user.
     * $submission is exactly ['handler', 'form', 'id', 'ts', 'page', 'values'] (the Mac has sorted already: the hidden
     * field and the seconds taken are in $sorted). 'values' maps each name to a string or a list of strings; PHP makes
     * a name that is all digits an integer key of it. The integration whose handler it is answers as line() says; one
     * whose handler it is not gives back what it was given. 'id' is the submission's own: the same id twice is one
     * entry ("already").
     *
     * @return string one line (line()), or '' when no answer this Offprint knows was given
     */
    public static function run(string $json, string $sorted): string
    {
        if ($sorted !== 'hold' && $sorted !== 'spam') {
            return Import::refused('it was sorted as neither hold nor spam');
        }
        $s = self::parse($json);
        if (is_string($s)) {
            return Import::refused($s);
        }
        // As no user: what a visitor sent is never taken as a logged-in user's.
        wp_set_current_user(0);
        $submission = array(
            'handler' => $s['handler'],
            'form' => $s['form'],
            'id' => $s['id'],
            'ts' => $s['ts'],
            'page' => $s['page'],
            'values' => $s['values'],
        );
        return self::ask(static fn () => apply_filters('offprint_import_form', null, $submission, $sorted));
    }
}
