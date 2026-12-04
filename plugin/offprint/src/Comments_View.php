<?php
declare(strict_types=1);

namespace Offprint;

// Loaded by WordPress, WP-CLI or PHPUnit; never requested on its own.
if (!defined('ABSPATH') && PHP_SAPI !== 'cli') {
    exit;
}

/**
 * What the admin bar says about comments and form submissions, for a site that takes them: how many the Mac has fetched
 * and not yet opened (and of those, how many are comments and how many form submissions, which the Mac tells apart by
 * size alone), when it last fetched and whether that worked, and how the last collection went: what it did with
 * comments and with forms, and what the owner must do about a form submission that didn't pass its form's own checks
 * or that no active plugin answers for.
 *
 * Made from two small files the Mac writes in var/ (bin/collect: var/pigeonhole-fetch.json after a fetch,
 * var/pigeonhole.json after a collection) and the time of a waiting "check for comments and forms" request. Those
 * files hold counts, times and one fixed word, never anything a visitor wrote, and every field is checked here all the
 * same: a number must be a number in range, the word one of those this class knows. The counts of forms, and of each
 * kind waiting, may be missing (a file an older Offprint wrote, which stays in var/ until the next fetch or
 * collection): missing, each is 0; present, it is held to the same rule as the rest, and the kinds waiting may not
 * add up to more than waits. The view is plain text: whoever prints it escapes it.
 *
 * Pure (no WordPress, no files, no clock), so PHPUnit covers it; Admin_Bar gathers the inputs.
 */
final class Comments_View
{
    /** A request nobody took for longer than this may be stuck. */
    public const STUCK_AFTER = 15 * 60;
    /** A bigger file is not one bin/collect wrote. */
    public const MAX_BYTES = 4096;
    private const MAX_COUNT = 1000000;
    private const CHECK_AGENT = 'Check var/publish.log, and that the Mac\'s agent is installed (offprint install-agent).';
    /** Why a fetch failed: bin/collect's one word for it, and this class's words. Any other word gets the last line. */
    private const REASONS = [
        'unreachable' => 'the pigeonhole\'s server couldn\'t be reached',
        'locked' => 'the Mac\'s login Keychain was locked',
        'no-key' => 'the Mac has no pull key for this site',
        'bad-key' => 'the Mac\'s pull key for this site couldn\'t be used',
        'keychain' => 'the Mac\'s login Keychain couldn\'t be read',
        'jump-host-key' => 'the web server showed an ssh host key that isn\'t the one in site.json',
        'store-host-key' => 'the pigeonhole\'s server showed an ssh host key that isn\'t the one in site.json',
        'jump-refused' => 'the web server refused the Mac\'s key',
        'store-refused' => 'the pigeonhole\'s server refused the Mac\'s key',
        'jump-forward' => 'the web server wouldn\'t pass the Mac on to the pigeonhole\'s server',
        'not-a-list' => 'the pigeonhole\'s server didn\'t answer as it should',
        'store-answer' => 'the pigeonhole\'s server didn\'t answer as it should',
        'slow' => 'the pigeonhole\'s server took too long to answer',
        '' => 'some submissions couldn\'t be fetched, or weren\'t what their names say',
    ];

    /** What the owner does about a form submission that didn't pass its form's own checks, and one nobody answers for. */
    private const FORMS_PROBLEM = 'Forms: what didn\'t pass a form\'s own checks was kept all the same, among the form\'s '
        . 'entries in the forms plugin: look at it there.';
    private const UNHANDLED = 'Forms: a submission for a form no active plugin answers for waits on the Mac: activate the '
        . 'plugin that makes the form, then check again.';
    /** The counts a file an older Offprint wrote lacks: each 0 when missing. */
    private const FETCH_KINDS = ['waiting_comments', 'waiting_forms'];
    private const COLLECTION_FORMS = ['waiting_comments', 'waiting_forms', 'forms', 'forms_spam', 'forms_problem', 'unhandled'];

    /**
     * @param int      $count   How many are fetched and not yet opened.
     * @param int      $forms   How many of those are form submissions (by size).
     * @param bool     $pending A "check for comments and forms" request is waiting.
     * @param bool     $stuck   It has waited too long.
     * @param string[] $lines   The lines under the node.
     */
    private function __construct(
        public readonly int $count,
        public readonly int $forms,
        public readonly bool $pending,
        public readonly bool $stuck,
        public readonly array $lines,
    ) {
    }

    /**
     * @param string|null           $fetch        var/pigeonhole-fetch.json's contents, or null if there is none.
     * @param string|null           $collection   var/pigeonhole.json's contents, or null if there is none.
     * @param int|null              $request_time When a waiting request was last written or touched, or null.
     * @param int                   $now          The time now.
     * @param callable(int): string $format_time  A Unix time as the site shows times.
     */
    public static function build(?string $fetch, ?string $collection, ?int $request_time, int $now, callable $format_time): self
    {
        $f = $fetch === null ? null : self::numbers($fetch, ['fetched_at', 'fetched', 'damaged', 'left', 'waiting'], $now, self::FETCH_KINDS);
        $c = $collection === null ? null : self::numbers($collection, ['collected_at', 'imported', 'spam', 'already', 'canaries', 'rejected', 'damaged', 'failed', 'waiting'], $now, self::COLLECTION_FORMS);
        $ok = $f !== null && self::flag($fetch) === true;
        $reason = $f !== null ? self::reason((string) $fetch) : null;

        // How many wait, and of what kind: what the newer of the two files counted in the spool.
        $newer = null;
        if ($f !== null && ($c === null || $f['fetched_at'] >= $c['collected_at'])) {
            $newer = $f;
        } elseif ($c !== null) {
            $newer = $c;
        }
        $count = $newer['waiting'] ?? 0;
        $comments = $newer['waiting_comments'] ?? 0;
        $forms = $newer['waiting_forms'] ?? 0;

        $lines = [];
        $pending = $request_time !== null;
        $stuck = $pending && $now - $request_time > self::STUCK_AFTER;
        if ($stuck) {
            $lines[] = 'Comments: asked to check at ' . $format_time($request_time) . ', but the Mac hasn\'t started. ' . self::CHECK_AGENT;
        } elseif ($pending) {
            $lines[] = "Comments: checking\u{2026}";
        }
        $lines[] = self::waiting($count, $comments, $forms);
        if ($fetch !== null && $f === null) {
            $lines[] = 'The Mac\'s note of its last fetch (var/pigeonhole-fetch.json) couldn\'t be read; the next fetch writes it again.';
        } elseif ($f === null) {
            $lines[] = 'Nothing has been fetched yet. The Mac\'s agent fetches every five minutes (offprint install-agent).';
        } elseif ($ok) {
            $lines[] = 'Last fetched at ' . $format_time($f['fetched_at']) . '.';
        } else {
            $why = self::REASONS[$reason ?? ''] ?? 'something went wrong on the Mac';
            $lines[] = 'The last fetch, at ' . $format_time($f['fetched_at']) . ", failed: $why. On the Mac: offprint pigeonhole doctor.";
        }
        if ($c !== null) {
            // With forms in it, a comment's count says it is one: "2 went to spam" could be either.
            $with_forms = $c['forms'] + $c['forms_spam'] + $c['forms_problem'] + $c['unhandled'] > 0;
            $parts = [];
            foreach ([
                'imported' => $with_forms ? ['comment is in the moderation queue', 'comments are in the moderation queue'] : ['is in the moderation queue', 'are in the moderation queue'],
                'spam' => $with_forms ? ['comment went to spam', 'comments went to spam'] : ['went to spam', 'went to spam'],
                'forms' => ['form submission is among its form\'s entries', 'form submissions are among their forms\' entries'],
                'forms_spam' => ['form submission went to spam', 'form submissions went to spam'],
                'forms_problem' => ['form submission didn\'t pass its form\'s own checks', 'form submissions didn\'t pass their forms\' own checks'],
                'unhandled' => ['form submission is for a form no active plugin answers for', 'form submissions are for forms no active plugin answers for'],
                'already' => ['was here already', 'were here already'],
                'rejected' => ['was refused and is kept on the Mac', 'were refused and are kept on the Mac'],
            ] as $key => [$one, $many]) {
                if ($c[$key] > 0) {
                    $parts[] = self::plural($c[$key], $one, $many);
                }
            }
            $left = $c['damaged'] + $c['failed'];
            if ($left > 0) {
                $parts[] = self::plural($left, 'couldn\'t be taken (offprint collect, on the Mac, says why)', 'couldn\'t be taken (offprint collect, on the Mac, says why)');
            }
            $lines[] = 'Last checked at ' . $format_time($c['collected_at']) . ': ' . ($parts === [] ? 'nothing new' : implode('; ', $parts)) . '.';
            // What the owner must do, said after every collection that had them.
            if ($c['forms_problem'] > 0) {
                $lines[] = self::FORMS_PROBLEM;
            }
            if ($c['unhandled'] > 0) {
                $lines[] = self::UNHANDLED;
            }
        }
        return new self($count, $forms, $pending, $stuck, $lines);
    }

    /** @return array{count: int, pending: bool, stuck: bool, lines: string[]} */
    public function to_array(): array
    {
        return ['count' => $this->count, 'pending' => $this->pending, 'stuck' => $this->stuck, 'lines' => $this->lines];
    }

    /**
     * What stands beside the node's title: " · 3 comments to check"; " · 3 to check" when form submissions are among
     * them (the lines under the node say how many of each); nothing when none wait.
     */
    public function label(): string
    {
        if ($this->count === 0) {
            return '';
        }
        return " \u{00b7} $this->count " . ($this->forms > 0 ? '' : ($this->count === 1 ? 'comment ' : 'comments ')) . 'to check';
    }

    /** The first line: how many wait. With no form among them, as it was before forms. */
    private static function waiting(int $count, int $comments, int $forms): string
    {
        if ($count === 0) {
            return 'Comments: none waiting to be checked.';
        }
        $verb = $count === 1 ? 'has arrived on the Mac and waits' : 'have arrived on the Mac and wait';
        if ($forms === 0) {
            return "Comments: $count $verb to be checked.";
        }
        $kinds = [];
        if ($comments > 0) {
            $kinds[] = self::plural($comments, 'comment', 'comments');
        }
        $kinds[] = self::plural($forms, 'form submission', 'form submissions');
        $neither = $count - $comments - $forms;
        if ($neither > 0) {
            $kinds[] = "$neither of neither kind";
        }
        $last = array_pop($kinds);
        return 'Comments and forms: ' . ($kinds === [] ? $last : implode(', ', $kinds) . " and $last") . " $verb to be checked.";
    }

    /**
     * The named whole numbers of a small JSON object, each from 0 to a million (a time: from 1, and not after
     * tomorrow); null when the text is not such an object or lacks one of them. Each of $optional may be missing (it is
     * then 0), but present it is held to the same rule; and the kinds waiting may not add up to more than waits.
     *
     * @param string[] $names
     * @param string[] $optional
     * @return array<string, int>|null
     */
    private static function numbers(string $raw, array $names, int $now, array $optional = []): ?array
    {
        $json = self::decode($raw);
        if ($json === null) {
            return null;
        }
        $out = [];
        foreach ([...$names, ...$optional] as $name) {
            if (in_array($name, $optional, true) && !array_key_exists($name, $json)) {
                $out[$name] = 0;
                continue;
            }
            $v = $json[$name] ?? null;
            $time = str_ends_with($name, '_at');
            if (!is_int($v) || $v < ($time ? 1 : 0) || $v > ($time ? $now + 86400 : self::MAX_COUNT)) {
                return null;
            }
            $out[$name] = $v;
        }
        if (($out['waiting_comments'] ?? 0) + ($out['waiting_forms'] ?? 0) > ($out['waiting'] ?? 0)) {
            return null;
        }
        return $out;
    }

    private static function flag(?string $raw): ?bool
    {
        $json = $raw === null ? null : self::decode($raw);
        return is_bool($json['ok'] ?? null) ? $json['ok'] : null;
    }

    /** The fetch's one word, when it is one this class knows; else a word that is in no list. */
    private static function reason(string $raw): string
    {
        $json = self::decode($raw);
        $word = $json['reason'] ?? null;
        return is_string($word) && array_key_exists($word, self::REASONS) ? $word : 'unknown';
    }

    /** @return array<string, mixed>|null */
    private static function decode(string $raw): ?array
    {
        if (strlen($raw) > self::MAX_BYTES) {
            return null;
        }
        try {
            $json = json_decode($raw, true, 3, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        return is_array($json) && $json !== [] && !array_is_list($json) ? $json : null;
    }

    private static function plural(int $n, string $one, string $many): string
    {
        return $n === 1 ? "1 $one" : "$n $many";
    }
}
