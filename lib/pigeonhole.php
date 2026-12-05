<?php
/**
 * A submission to a site's pigeonhole (a comment a visitor's browser encrypted), once it has been opened on the Mac:
 * checked, and sorted. Both happen here, outside the WordPress container, before WordPress is handed anything.
 *
 * Usage: php lib/pigeonhole.php check [FETCHED]   the opened submission on stdin (a comment or canary, or a form).
 *                                        Exit 0: the submission as one line of JSON on stdout. Exit 1: nothing on
 *                                        stdout, and why on stderr, in one line.
 *        php lib/pigeonhole.php sort [FETCHED]    a checked submission (check's line) on stdin. Exit 0: "hold", or
 *                                        "spam", a tab and why, on stdout. Exit 2: it was not a checked submission.
 *        FETCHED: when the Mac fetched it (its spool file's time), in whole seconds, digits only; its 30 days are
 *        counted from then. Anything else is no time, and they are counted from now. bin/collect gives each command the
 *        same time, so that what the check passed the sorter passes too.
 *
 * What is opened is whatever a stranger sent, so nothing in it is trusted: it must be exactly the size a submission
 * has, one JSON object with exactly the keys of its kind, each of its type and within its length, with no control
 * character, not sent long before the Mac fetched it (and one from a clock that runs ahead is dated when it was fetched,
 * or now), and no longer
 * written out than it was sent (so that what reads the line next, with the same limit, never meets one it can't take).
 * A reason is one of the fixed texts below and never repeats anything that was sent: reasons go to a terminal and to a
 * file beside the kept submission. No WordPress function is used, so this is unit-tested (tests/php/PigeonholeTest.php).
 */

declare(strict_types=1);

/** The size of an opened comment or canary: the browser pads its JSON with spaces to exactly this many bytes. */
const OFFPRINT_PIGEONHOLE_PLAIN_BYTES = 8192;
/** The size of an opened form: a form's values are many, so it has a size of its own. The size is what a submission is told by. */
const OFFPRINT_PIGEONHOLE_FORM_BYTES = 32768;
/**
 * A submission sent longer than this before the Mac fetched it is refused: its sender has long stopped waiting, and
 * its date would mislead (offprint_pigeonhole_check says why the days are counted from the fetch).
 */
const OFFPRINT_PIGEONHOLE_MAX_AGE = 30 * 86400;
/**
 * How far ahead of this Mac's clock a sender's may be before its time is taken for wrong. A comment is dated from it,
 * so it must not be post-dated: one from further ahead is dated when the Mac fetched it (or now, with no fetch's time),
 * since nothing was sent after the Mac held it. It is not refused: the visitor was told it was sent, and a clock that
 * runs fast is no reason to lose what they wrote.
 */
const OFFPRINT_PIGEONHOLE_MAX_AHEAD = 300;
/** Under this many seconds between the form being touched and its sending, the sorter says spam. */
const OFFPRINT_PIGEONHOLE_MIN_SECONDS = 3;
const OFFPRINT_PIGEONHOLE_MAX_INT = 2147483647;

/**
 * The opened bytes of one submission, checked. $fetched is when the Mac fetched it (its spool file's time), or null.
 *
 * @return array{ok:true,kind:string,json:string}|array{ok:false,why:string}
 */
function offprint_pigeonhole_check(string $plain, int $now, ?int $fetched = null): array
{
    $no = fn (string $why): array => ['ok' => false, 'why' => $why];
    // The size says which kinds are possible, before anything is decoded: a form is the one kind of the larger size.
    $big = strlen($plain) === OFFPRINT_PIGEONHOLE_FORM_BYTES;
    if (!$big && strlen($plain) !== OFFPRINT_PIGEONHOLE_PLAIN_BYTES) {
        return $no('it is not the size a submission has');
    }
    $text = rtrim($plain, ' ');
    try {
        // A comment's depth is 4: the object, its fields, and one level more, so that a field that is a list is refused as
        // that field. A form's is 5: its values hold lists, so one more again; a list in a list is then too deep.
        // Everything is read at 5, so that a form sent at a comment's size is refused for its size below, and not for its
        // depth; what is not a form is held to 4 just after.
        $d = json_decode($text, true, 5, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        $raw = json_decode($text, false, 5, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    } catch (JsonException) {
        return $no('it is not JSON');
    }
    if (!is_array($d) || !is_object($raw)) {
        return $no('it is not a JSON object');
    }
    // PHP keeps the last of a key given twice. What is checked here must be what any other reader would read.
    if (offprint_pigeonhole_has_duplicate_key($text)) {
        return $no('it names a key twice');
    }
    $keys = ['v', 'kind', 'id', 'ts', 'page', 'fields'];
    if (array_diff(array_map('strval', array_keys($d)), $keys) !== []) {
        return $no('it has a key a submission does not have');
    }
    if (array_diff($keys, array_map('strval', array_keys($d))) !== []) {
        return $no('it lacks a key a submission has');
    }
    if ($d['v'] !== 1) {
        return $no('its version is not 1');
    }
    if ($d['kind'] !== 'comment' && $d['kind'] !== 'canary' && $d['kind'] !== 'form') {
        return $no('its kind is not one this Offprint knows');
    }
    // A kind has one size: a form padded to a comment's size, or a comment to a form's, is not what its sender's browser
    // makes, and is refused rather than read as the other.
    if (($d['kind'] === 'form') !== $big) {
        return $no('it is not the size its kind has');
    }
    if (!$big) {
        try {
            json_decode($text, true, 4, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            return $no('it is not JSON');
        }
    }
    if (!is_string($d['id']) || preg_match('/\A[0-9a-f]{32}\z/D', $d['id']) !== 1) {
        return $no('its id is not 32 hex digits');
    }
    if (!is_int($d['ts'])) {
        return $no('its time is not a whole number');
    }
    // The 30 days stop a submission sent long ago and held back before it reached the Mac (kept somewhere, or posted
    // again long after): its sender has long stopped waiting, and its date would mislead. They are counted from when
    // the Mac fetched it, not from now. Every collection checks again what waits in the spool, and what waits there
    // waits on the owner (a form whose plugin is inactive waits as unhandled), not on its sender: counted from now, it
    // would be refused on its sender's thirtieth day while it waited (the owner's decision, 4 December 2026). The
    // fetch's time is the honest one: the fetch writes the spool file by this Mac's own clock and nothing after changes
    // it (bin/collect reads it), where a sender's clock and the store's keeping are not the Mac's to vouch for. A time
    // ahead of now is no time a fetch set, so the days are then counted from now.
    $from = $fetched !== null && $fetched <= $now ? $fetched : $now;
    if ($d['ts'] < $from - OFFPRINT_PIGEONHOLE_MAX_AGE) {
        return $no('it was sent more than 30 days ago');
    }
    // A clock ahead is judged against the same time: nothing was sent after the Mac held it, and a submission may now
    // wait in the spool for as long as its plugin is inactive, so one dated after its fetch is dated at its fetch. The
    // check and the sorter are given the same time, so what this writes the sorter takes as it is.
    if ($d['ts'] > $from + OFFPRINT_PIGEONHOLE_MAX_AHEAD) {
        $d['ts'] = $from;
    }
    // one slash, then anything printable: a path of the site's own, never another origin (//host) or a whole address
    if (!is_string($d['page']) || strlen($d['page']) > 500 || preg_match('/\A\/(?!\/)[^\p{Cc}]*\z/Du', $d['page']) !== 1) {
        return $no('its page is not a path on the site');
    }
    if (!is_object($raw->fields ?? null) || !is_array($d['fields'])) {
        return $no('its fields are not an object');
    }
    $f = $d['fields'];
    if ($d['kind'] === 'canary') {
        if ($f !== []) {
            return $no('it has a field a canary does not have');
        }
        return offprint_pigeonhole_passed($d);
    }
    if ($d['kind'] === 'form') {
        return offprint_pigeonhole_check_form($d, $raw->fields, $no);
    }
    $names = ['post_id', 'parent', 'author', 'email', 'url', 'content', 'hp', 'elapsed'];
    if (array_diff(array_map('strval', array_keys($f)), $names) !== []) {
        return $no('it has a field a comment does not have');
    }
    if (array_diff($names, array_map('strval', array_keys($f))) !== []) {
        return $no('it lacks a field a comment has');
    }
    if (!is_int($f['post_id']) || $f['post_id'] < 1 || $f['post_id'] > OFFPRINT_PIGEONHOLE_MAX_INT) {
        return $no('its post is not a whole number above 0');
    }
    if (!is_int($f['parent']) || $f['parent'] < 0 || $f['parent'] > OFFPRINT_PIGEONHOLE_MAX_INT) {
        return $no('its parent is not a whole number');
    }
    // one line each: name, bytes at most (WordPress's own columns and limits are no larger). No control character,
    // and none of the characters that end a line or turn the direction of the text around it (a name that reads as
    // another in an admin screen).
    foreach ([['author', 'name', 245], ['email', 'email address', 100], ['url', 'web address', 200], ['hp', 'hidden field', 200]] as [$key, $what, $max]) {
        if (!is_string($f[$key])) {
            return $no("its $what is not text");
        }
        if (strlen($f[$key]) > $max) {
            return $no("its $what is too long");
        }
        if (preg_match('/[\p{Cc}\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $f[$key]) !== 0) {
            return $no("its $what has a control character");
        }
    }
    if (!is_string($f['content'])) {
        return $no('its text is not text');
    }
    if (strlen($f['content']) > 6000) {
        return $no('its text is too long');
    }
    if (preg_match('/[^\P{Cc}\n\r\t]/u', $f['content']) !== 0) {
        return $no('its text has a control character');
    }
    if (trim($f['content']) === '') {
        return $no('its text is empty');
    }
    if (!is_int($f['elapsed']) || $f['elapsed'] < 0 || $f['elapsed'] > OFFPRINT_PIGEONHOLE_MAX_INT) {
        return $no('its time taken is not a whole number');
    }
    return offprint_pigeonhole_passed($d);
}

/**
 * The fields of a form: its handler (the forms plugin that will take it) and form (which of that plugin's forms), the
 * two a comment has as well (hidden field, seconds taken), and the values, by name. What a value means is the forms
 * plugin's to decide, so an empty set of values passes; here a value is only text, or a list of text, of the right shape.
 *
 * @return array{ok:true,kind:string,json:string}|array{ok:false,why:string}
 */
function offprint_pigeonhole_check_form(array $d, object $rawFields, callable $no): array
{
    $f = $d['fields'];
    $names = ['handler', 'form', 'hp', 'elapsed', 'values'];
    if (array_diff(array_map('strval', array_keys($f)), $names) !== []) {
        return $no('it has a field a form does not have');
    }
    if (array_diff($names, array_map('strval', array_keys($f))) !== []) {
        return $no('it lacks a field a form has');
    }
    if (!is_string($f['handler']) || preg_match('/\A[a-z0-9-]{1,40}\z/D', $f['handler']) !== 1) {
        return $no('its handler is not a name');
    }
    if (!is_string($f['form']) || preg_match('/\A[A-Za-z0-9_-]{1,40}\z/D', $f['form']) !== 1) {
        return $no('its form is not a name');
    }
    // The hidden field and the seconds taken are a comment's, checked as they are there.
    if (!is_string($f['hp'])) {
        return $no('its hidden field is not text');
    }
    if (strlen($f['hp']) > 200) {
        return $no('its hidden field is too long');
    }
    if (preg_match('/[\p{Cc}\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $f['hp']) !== 0) {
        return $no('its hidden field has a control character');
    }
    if (!is_int($f['elapsed']) || $f['elapsed'] < 0 || $f['elapsed'] > OFFPRINT_PIGEONHOLE_MAX_INT) {
        return $no('its time taken is not a whole number');
    }
    // Read from the undecoded object: as an array an empty object is a list, and a name such as "0" a list's index.
    $values = $rawFields->values;
    if (!is_object($values)) {
        return $no('its values are not an object');
    }
    $values = get_object_vars($values);
    if (count($values) > 200) {
        return $no('it has more values than a form may');
    }
    foreach ($values as $name => $value) {
        if (preg_match('/\A[A-Za-z0-9_.-]{1,80}\z/D', (string) $name) !== 1) {
            return $no("a value's name is not one");
        }
        $texts = is_array($value) && count($value) <= 100 ? $value : [$value];
        foreach ($texts as $text) {
            if (!is_string($text)) {
                return $no('a value is neither text nor a list of text');
            }
            // A value may have line ends and tabs (it may be many lines); no other control character, and none of the
            // characters that turn the direction of the text around it.
            if (preg_match('/(?![\n\r\t])[\p{Cc}\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $text) !== 0) {
                return $no('a value has a control character');
            }
        }
    }
    return offprint_pigeonhole_passed($d);
}

/**
 * A submission that passed every check, as check's answer; unless its one line would be longer than what was sent.
 * The sorter and the import read a line with the same limit as this reads a submission, so a line that outgrew it
 * would pass here and fail there, every time: one such file would then stop every collection after it.
 *
 * @return array{ok:true,kind:string,json:string}|array{ok:false,why:string}
 */
function offprint_pigeonhole_passed(array $d): array
{
    $json = offprint_pigeonhole_line($d);
    if (strlen($json) > offprint_pigeonhole_bytes($d['kind'])) {
        return ['ok' => false, 'why' => 'it is longer written out than a submission may be'];
    }
    return ['ok' => true, 'kind' => $d['kind'], 'json' => $json];
}

/** The size of what is sent, and so the most a line may be, of a kind. */
function offprint_pigeonhole_bytes(string $kind): int
{
    return $kind === 'form' ? OFFPRINT_PIGEONHOLE_FORM_BYTES : OFFPRINT_PIGEONHOLE_PLAIN_BYTES;
}

/** A checked submission as one line of JSON: no line end inside it (JSON escapes them), nothing after it. */
function offprint_pigeonhole_line(array $d): string
{
    // The keys in one order, whatever order they were sent in: what reads the line can tell its kind from its start.
    $fields = [];
    $keys = $d['kind'] === 'form' ? ['handler', 'form', 'hp', 'elapsed', 'values'] : ['post_id', 'parent', 'author', 'email', 'url', 'content', 'hp', 'elapsed'];
    foreach ($keys as $key) {
        if (array_key_exists($key, $d['fields'])) {
            $fields[$key] = $d['fields'][$key];
        }
    }
    if (array_key_exists('values', $fields)) {
        // an object always: as an array it would be written as a list when empty, or when its names are 0, 1, 2...
        $fields['values'] = (object) $fields['values'];
    }
    $out = ['v' => $d['v'], 'kind' => $d['kind'], 'id' => $d['id'], 'ts' => $d['ts'], 'page' => $d['page'], 'fields' => $fields === [] ? new stdClass() : $fields];
    // (LINE_TERMINATORS: without it U+2028 and U+2029 are written as six bytes each for the three they were sent as.)
    return json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR);
}

/**
 * Whether any object in this JSON text (which has already decoded cleanly) names a key twice. Strings are skipped
 * over, honouring backslashes; a string where a key may start is decoded, so "a" and "a" are the same key.
 */
function offprint_pigeonhole_has_duplicate_key(string $json): bool
{
    $stack = [];            // one entry per open container: the keys seen, or null for a list
    $expectKey = false;
    $len = strlen($json);
    for ($i = 0; $i < $len; $i++) {
        $c = $json[$i];
        if ($c === '"') {
            $j = $i + 1;
            while ($j < $len && $json[$j] !== '"') {
                $j += $json[$j] === '\\' ? 2 : 1;
            }
            $top = count($stack) - 1;
            if ($expectKey && $top >= 0 && $stack[$top] !== null) {
                $key = json_decode(substr($json, $i, $j - $i + 1));
                if (is_string($key)) {
                    if (isset($stack[$top]['k' . $key])) {
                        return true;
                    }
                    $stack[$top]['k' . $key] = true;
                }
                $expectKey = false;
            }
            $i = $j;
        } elseif ($c === '{') {
            $stack[] = [];
            $expectKey = true;
        } elseif ($c === '[') {
            $stack[] = null;
            $expectKey = false;
        } elseif ($c === '}' || $c === ']') {
            array_pop($stack);
            $expectKey = false;
        } elseif ($c === ',') {
            $top = count($stack) - 1;
            $expectKey = $top >= 0 && $stack[$top] !== null;
        }
    }
    return false;
}

/**
 * Sorts a checked submission: held for the owner, or straight to WordPress's spam list. Either way the owner sees it;
 * nothing is dropped here, and nothing is sent anywhere to decide. One contract (a checked submission in; "hold" or
 * "spam", and why, out), so another sorter can take this one's place.
 *
 * @return array{0:'hold'|'spam',1:string}
 */
function offprint_pigeonhole_sort(array $d): array
{
    if (($d['kind'] ?? '') !== 'comment' && ($d['kind'] ?? '') !== 'form') {
        return ['hold', ''];
    }
    $f = $d['fields'];
    // A field no person sees or fills in: only a program that fills in every field does.
    if ($f['hp'] !== '') {
        return ['spam', 'the hidden field was filled in'];
    }
    // The seconds between the form first being touched and its sending: a person takes longer to write anything.
    if ($f['elapsed'] < OFFPRINT_PIGEONHOLE_MIN_SECONDS) {
        return ['spam', 'it was sent within ' . OFFPRINT_PIGEONHOLE_MIN_SECONDS . ' seconds of the form being touched'];
    }
    return ['hold', ''];
}

// ---- as a command (not when a test has loaded this file for its functions) ------------------------------------------
if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    ini_set('display_errors', 'stderr');
    $verb = $argc === 2 || $argc === 3 ? $argv[1] : '';
    // FETCHED, digits only (up to ten: a time in seconds); anything else is no time, and the days are counted from now
    $fetched = $argc === 3 && preg_match('/\A[0-9]{1,10}\z/D', $argv[2]) === 1 ? (int) $argv[2] : null;
    if ($verb === 'check') {
        // one byte more than the largest submission, and no more: its size is decided before any of it is looked at
        $plain = stream_get_contents(STDIN, OFFPRINT_PIGEONHOLE_FORM_BYTES + 1);
        $r = offprint_pigeonhole_check($plain === false ? '' : $plain, time(), $fetched);
        if (!$r['ok']) {
            fwrite(STDERR, $r['why'] . "\n");
            exit(1);
        }
        echo $r['json'], "\n";
        exit(0);
    }
    if ($verb === 'sort') {
        $line = stream_get_contents(STDIN, OFFPRINT_PIGEONHOLE_FORM_BYTES + 1);
        $line = $line === false ? '' : rtrim($line, "\n");
        // what check printed, checked again as it was: nothing else is sorted. Padded to the size of the kind the line
        // says it is (check's lines start the same way every time); a line of another kind than its start says fails there.
        $size = str_starts_with($line, '{"v":1,"kind":"form",') ? OFFPRINT_PIGEONHOLE_FORM_BYTES : OFFPRINT_PIGEONHOLE_PLAIN_BYTES;
        $r = offprint_pigeonhole_check(str_pad($line, $size, ' '), time(), $fetched);
        if (!$r['ok'] || $r['json'] !== $line) {
            fwrite(STDERR, "not a checked submission\n");
            exit(2);
        }
        [$verdict, $why] = offprint_pigeonhole_sort(json_decode($line, true));
        echo $verdict, $why === '' ? '' : "\t$why", "\n";
        exit(0);
    }
    fwrite(STDERR, "usage: php pigeonhole.php check [FETCHED] | sort [FETCHED]\n");
    exit(2);
}
