<?php
declare(strict_types=1);

namespace Offprint;

// Loaded by WordPress, WP-CLI or PHPUnit; never requested on its own.
if (!defined('ABSPATH') && PHP_SAPI !== 'cli') {
    exit;
}

use WP_CLI;

/**
 * Builds the static site from this WordPress, and takes a visitor's comment, or a form they sent, into it.
 */
final class Command
{
    /** Where the exporter reaches WordPress: the web server in this same container. */
    private const FETCH_BASE = 'http://127.0.0.1';

    /**
     * Exports every public page, and every file those pages use, into an empty folder.
     *
     * With --search=on, once every page is exported, it also writes the site's search (under /search/: the search page, its versions, the index of the posts whose own page was exported, the batches of their results, and the button that shows more), from those posts only. With --search=off (the default) it writes no file of search's, and first removes any search run an earlier export or probe left.
     *
     * Prints a line for each warning (something that will not work on a static site), then for each error, then what it wrote, all on standard output. Exits with 1 if there was any error.
     *
     * ## OPTIONS
     *
     * [--out=<dir>]
     * : The folder to write into. It must be empty, or not exist yet.
     * ---
     * default: /var/www/export
     * ---
     *
     * [--search=<switch>]
     * : Whether to write the site's search: on, or off (the default, when it isn't given).
     *
     * ## EXAMPLES
     *
     *     wp offprint export --out=/var/www/export --search=on
     *
     * @param string[]              $args
     * @param array<string, string> $assoc_args
     */
    public function export(array $args, array $assoc_args): void
    {
        if (!defined('OFFPRINT_PUBLIC_ORIGIN')) {
            WP_CLI::error('OFFPRINT_PUBLIC_ORIGIN is not defined, so there is no public address to export for.');
        }
        $public = rtrim((string) OFFPRINT_PUBLIC_ORIGIN, '/');
        $local_host = self::local_host();
        $secret = Export_Mode::secret();

        // Not given a default and options in the synopsis: there YAML would read on and off as true and false.
        $search = $assoc_args['search'] ?? 'off';
        if ($search !== 'on' && $search !== 'off') {
            WP_CLI::error('--search is on or off.');
        }
        // A run left behind (by an export or a probe that was killed) would make export mode do search's work during
        // the crawl: off means none of it, and on starts from a run of its own.
        delete_option(Search::OPTION);
        $exporter = new Exporter($public, self::fetcher($secret), $local_host, $secret, 20000, Pigeonhole::accepted_post($public));
        if ($search === 'off') {
            $report = $exporter->run($assoc_args['out'], Seeds::from_wordpress($public));
        } else {
            $report = self::export_with_search($exporter, (string) $assoc_args['out'], $public, self::fetcher($secret));
        }

        // One stream, in this order, so a caller reading through `docker compose exec` sees it so.
        foreach ($report->warnings as $warning) {
            WP_CLI::line("Warning: $warning");
        }
        foreach ($report->errors as $error) {
            WP_CLI::line("Error: $error");
        }
        WP_CLI::line($report->summary());
        WP_CLI::halt($report->ok() ? 0 : 1);
    }

    /** The most bytes of one answer of twenty posts' texts that is read. */
    private const TEXTS_BYTES = 33554432;

    /**
     * The export with search on: the run is written before the crawl, so export mode does search's work while it
     * crawls (a fresh token; the stand-in numbers, table and separator as the probe makes them). Once every page is
     * exported (search_after_crawl()), the search files are asked for, from the posts whose own page was exported only.
     * The run is deleted however the export ends, by exit() or a fatal error too. When search can't be made for a reason
     * of the site's (the probe said it could, so something changed since), or the run can't be written, the export
     * stops before it starts, saying why.
     */
    private static function export_with_search(Exporter $exporter, string $out, string $public, Fetcher $fetch): Report
    {
        if (!Search::tag_processor_reads()) {
            WP_CLI::line('Error: ' . Search::NEEDS_65); // run by hand (the publish's probe would have said off)
            WP_CLI::halt(1);
        }
        $form_of = Search::plural_form_of();
        $shells = $form_of === null ? null : Search_Text::plural_table($form_of);
        if ($shells === null) {
            WP_CLI::line('Error: Search can\'t be made: ' . ($form_of === null ? Search::NO_RULE : Search::ODD_RULE));
            WP_CLI::halt(1);
        }
        $run = array(
            'token' => Search_Text::token(),
            'numbers' => $shells['numbers'],
            'table' => $shells['table'],
            'thousands' => Search::thousands(),
            'results' => array(),
        );
        // As the probe's: a run left by exit() or a fatal error is removed as the process ends, this run's only.
        register_shutdown_function(static function () use ($run): void {
            $left = get_option(Search::OPTION);
            if (is_array($left) && ($left['token'] ?? null) === $run['token']) {
                delete_option(Search::OPTION);
            }
        });
        if (!add_option(Search::OPTION, $run, '', false)) {
            // Without it the crawl would make none of search's work, and the files after it would not be search's.
            WP_CLI::line('Error: Search can\'t be made: WordPress did not keep its run (the option ' . Search::OPTION . ').');
            WP_CLI::halt(1);
        }
        try {
            return $exporter->run(
                $out,
                Seeds::from_wordpress($public),
                static fn (array $pages, Report $report) => self::search_after_crawl($run, $pages, $report, $public, $fetch)
            );
        } finally {
            delete_option(Search::OPTION);
        }
    }

    /**
     * After the crawl: the posts whose own page was exported (Search::exported()), their texts asked of export mode
     * twenty at a time (/search/texts/K.json, read as data by Search_Text::texts_answer(), never saved), each post whose
     * search result would hold what search can't show left out with a warning naming it, the rest numbered into
     * batches, the first two standing in for the shells' results, and the index's content kept in the run for
     * /search/index.json. Answers the search files to fetch, or why there are none (an error).
     *
     * @param list<string> $pages
     * @return list<string>|string
     */
    private static function search_after_crawl(array $run, array $pages, Report $report, string $public, Fetcher $fetch): array|string
    {
        $no = 'Search can\'t be made: ';
        $posts = Search::exported($pages);
        if ($posts['ids'] === array()) {
            return $no . 'no post whose own page was exported can be shown as a search result.';
        }
        $url_of = array_combine($posts['ids'], $posts['urls']);
        $run['candidates'] = $posts['ids'];
        if (!self::keep_run($run)) {
            return $no . 'WordPress did not keep its run (the option ' . Search::OPTION . ').';
        }
        $index = array();
        foreach (array_chunk($posts['ids'], Search_Text::BATCH) as $k => $chunk) {
            $got = self::texts_of($fetch, $public . '/search/texts/' . ($k + 1) . '.json', $chunk);
            if (is_string($got)) {
                return $no . $got;
            }
            foreach ($got as $post) {
                $url = $url_of[$post['id']];
                if ($post['refused'] !== '') {
                    $report->warning("$public$url is left out of the site's search: its search result would hold {$post['refused']}, which search can't show.");
                    continue;
                }
                $index[] = array('id' => $post['id'], 'url' => $url, 'title' => $post['title'], 'excerpt' => $post['excerpt'],
                    'content' => $post['content'], 'date' => $post['date']);
            }
        }
        if ($index === array()) {
            return $no . 'no post whose own page was exported can be shown as a search result.';
        }
        unset($run['candidates']);
        $run['ids'] = array_column($index, 'id');
        $run['urls'] = array_column($index, 'url');
        $run['results'] = array_slice($run['ids'], 0, 2);
        $run['index'] = $index;
        // Export mode answers the search's files only for a run of the right shape: one that isn't must not end in an
        // export without them.
        if (Search_Text::page_for('/search/index.json', $run) === null) {
            return $no . 'its run is not one export mode can answer for.';
        }
        if (!self::keep_run($run)) {
            return $no . 'WordPress did not keep its run (the option ' . Search::OPTION . ').';
        }
        return array_map(static fn (string $path) => $public . $path, Search_Text::search_files($run));
    }

    /** The run written whole, never autoloaded, in place of the one there: whether WordPress kept it. */
    private static function keep_run(array $run): bool
    {
        delete_option(Search::OPTION);
        return add_option(Search::OPTION, $run, '', false);
    }

    /**
     * Asks export mode for the texts of the posts $chunk, at $url, as the probe asks for its pages (never saved), and
     * reads what it answers as data (Search_Text::texts_answer()). Words saying what is wrong, naming the address,
     * when it can't be read.
     *
     * @param list<int> $chunk
     * @return list<array{id: int, date: string, title: string, excerpt: string, content: string, refused: string}>|string
     */
    private static function texts_of(Fetcher $fetch, string $url, array $chunk): array|string
    {
        $response = $fetch->get($url);
        if (is_string($response)) {
            return "$url could not be fetched: $response.";
        }
        try {
            if ($response['status'] !== 200 || $response['type'] !== 'application/json' || $response['encoding'] !== '') {
                return "$url answered {$response['status']} ({$response['type']}), not the posts' texts.";
            }
            $json = (string) stream_get_contents($response['body'], self::TEXTS_BYTES + 1);
        } finally {
            fclose($response['body']);
        }
        if (strlen($json) > self::TEXTS_BYTES) {
            return "$url answered more than " . self::TEXTS_BYTES . ' bytes.';
        }
        $posts = Search_Text::texts_answer($json, $chunk);
        return is_string($posts) ? "$url answered what can't be read: $posts." : $posts;
    }

    /**
     * Writes the search page's versions, as an export renders them, for the Mac to judge before an export.
     *
     * Asks WordPress, as the export does, for its search page (/search/: the theme's search page for a search of no words, finding nothing) and for each version of it a search on the static site needs (/search/shell/NAME.html: the search page for stand-in words, finding nothing, or showing one or two real posts (the newest whose search result search can show), marked, with a stand-in count, once for each plural form of the site's language), and writes them into an empty folder as index.html and shell/NAME.html, with probe.json (the stand-in words and numbers, the thousands separator, and which version each count from 0 to 199 takes). Nothing it writes is published. When search can't be made for a reason of the site's, it prints one line saying why, writes nothing and exits with 3: "Search needs WordPress 6.5 or newer.", "No published post to show as a search result.", "No published post can be shown as a search result: each holds what search can't show.", "The site language's plural rule can't be read." or "The site language's plural rule has a form search can't show." When WordPress can't render them, or has a page or route of its own at /search/, it prints an error and exits with 1.
     *
     * ## OPTIONS
     *
     * --out=<dir>
     * : The folder to write into. It must be empty, or not exist yet.
     *
     * ## EXAMPLES
     *
     *     wp offprint search-probe --out=/var/www/export/search-probe
     *
     * @subcommand search-probe
     *
     * @param string[]              $args
     * @param array<string, string> $assoc_args
     */
    public function search_probe(array $args, array $assoc_args): void
    {
        if (!defined('OFFPRINT_PUBLIC_ORIGIN')) {
            WP_CLI::error('OFFPRINT_PUBLIC_ORIGIN is not defined, so there is no public address to render the search page for.');
        }
        $public = rtrim((string) OFFPRINT_PUBLIC_ORIGIN, '/');
        // before anything is made, so nothing is written.
        if (!Search::tag_processor_reads()) {
            WP_CLI::line(Search::NEEDS_65);
            WP_CLI::halt(3);
        }
        // before anything is made, so nothing is written.
        if (Search::stand_ins(1) === array()) {
            WP_CLI::line(Search::NO_POST);
            WP_CLI::halt(3);
        }
        // a rule WordPress can't be asked for is never guessed; search is off, for that reason.
        $form_of = Search::plural_form_of();
        if ($form_of === null) {
            WP_CLI::line(Search::NO_RULE);
            WP_CLI::halt(3);
        }
        $shells = Search_Text::plural_table($form_of);
        if ($shells === null) {
            WP_CLI::line(Search::ODD_RULE);
            WP_CLI::halt(3);
        }
        $run = array(
            'token' => Search_Text::token(),
            'numbers' => $shells['numbers'],
            'table' => $shells['table'],
            'thousands' => Search::thousands(),
            'results' => array(),
        );
        $fetch = self::fetcher(Export_Mode::secret());
        // The run exists only while its pages are asked for, and is deleted however the asking ends. Written whole,
        // never autoloaded: a run left by a probe that was killed is replaced.
        // The finally below runs however the asking ends but by exit() or a fatal error, which end the process: this
        // runs then. Registered before the run is written, and removes this run only, never another process's.
        register_shutdown_function(static function () use ($run): void {
            $left = get_option(Search::OPTION);
            if (is_array($left) && ($left['token'] ?? null) === $run['token']) {
                delete_option(Search::OPTION);
            }
        });
        delete_option(Search::OPTION);
        add_option(Search::OPTION, $run, '', false);
        $problem = '';
        $none = false;
        try {
            $results = self::probe_stand_ins($fetch, $public, $run);
            if (is_string($results)) {
                $problem = $results;
            } elseif ($results === array()) {
                $none = true;
            } else {
                $run['results'] = $results;
                try {
                    $output = new Output((string) $assoc_args['out']);
                } catch (\RuntimeException $e) {
                    $output = null;
                    $problem = $e->getMessage();
                }
                if ($output !== null && !self::keep_run($run)) {
                    $problem = 'WordPress did not keep the search probe\'s run (the option ' . Search::OPTION . ').';
                }
                if ($output !== null && $problem === '') {
                    foreach (Search_Text::probe_files($run) as $file => $path) {
                        $problem = self::probe_one($fetch, $output, $public, $file, $path);
                        if ($problem !== '') {
                            break;
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            $problem = 'the search page could not be written: ' . $e->getMessage();
        } finally {
            delete_option(Search::OPTION);
        }
        // nothing written: no published post's result can be shown, so the theme can't be judged with one.
        if ($none) {
            WP_CLI::line(Search::NO_SHOWN);
            WP_CLI::halt(3);
        }
        if ($problem === '') {
            $json = fopen('php://memory', 'w+b');
            fwrite($json, Search_Text::probe_json($run));
            rewind($json);
            try {
                $output->write('probe.json', $json, 'the search probe', array());
            } catch (\RuntimeException $e) {
                $problem = $e->getMessage();
            }
            fclose($json);
        }
        if ($problem !== '') {
            WP_CLI::line("Error: $problem");
            WP_CLI::halt(1);
        }
        WP_CLI::line('Wrote the search page and ' . (count(Search_Text::probe_files($run)) - 1) . ' versions of it.');
    }

    /**
     * Asks for one of the probe's pages and writes it, exactly as it came. '' when it was written, else what is wrong
     * (one line, naming the address; never what the page held).
     */
    private static function probe_one(Fetcher $fetch, Output $output, string $public, string $file, string $path): string
    {
        $url = $public . $path;
        $response = $fetch->get($url);
        if (is_string($response)) {
            return "$url could not be fetched: $response";
        }
        $status = $response['status'];
        if ($status !== 200 || $response['type'] !== 'text/html' || $response['encoding'] !== '') {
            fclose($response['body']);
            if ($status === 409 && $path === '/search/') {
                return Exporter::search_clash($public) . '.';
            }
            if ($status !== 200) {
                return "$url answered $status.";
            }
            return $response['encoding'] !== ''
                ? "$url came back compressed (Content-Encoding: {$response['encoding']})."
                : "$url came back as {$response['type']}, not a page.";
        }
        try {
            $output->write($file, $response['body'], $url, array());
        } finally {
            fclose($response['body']);
        }
        return '';
    }

    /**
     * The probe's stand-in results: the newest two published searchable posts whose search result can be shown
     * (Search::result_problem() is ''), asked of export mode as the export asks for its posts' texts (/search/texts/1.json,
     * twenty posts at a time, newest first, until two are found). So the probe judges the theme's search page, never a
     * post: one recent post holding an embed or a script search can't show would otherwise stand in a results version,
     * and the whole site's search would be off for it, blamed on the theme (the export leaves such a post out, with a
     * warning). The run is rewritten for each twenty (its candidates). An empty list when no post's result can be
     * shown; words saying what is wrong when export mode can't be asked.
     *
     * @return list<int>|string
     */
    private static function probe_stand_ins(Fetcher $fetch, string $public, array $run): array|string
    {
        $found = array();
        for ($offset = 0; count($found) < 2; $offset += Search_Text::BATCH) {
            $chunk = Search::stand_ins(Search_Text::BATCH, $offset);
            if ($chunk === array()) {
                break;
            }
            if (!self::keep_run(array('candidates' => $chunk) + $run)) {
                return 'WordPress did not keep the search probe\'s run (the option ' . Search::OPTION . ').';
            }
            $got = self::texts_of($fetch, $public . '/search/texts/1.json', $chunk);
            if (is_string($got)) {
                return $got;
            }
            foreach ($got as $post) {
                if ($post['refused'] === '' && count($found) < 2) {
                    $found[] = $post['id'];
                }
            }
        }
        return $found;
    }

    /** The local host WordPress answers to. This process is not in export mode, so home is the local address. */
    private static function local_host(): string
    {
        $home = (array) wp_parse_url(home_url());
        return (string) ($home['host'] ?? '');
    }

    /** Asks the web server in this container for a public address, in export mode. */
    private static function fetcher(string $secret): Fetch
    {
        $home = (array) wp_parse_url(home_url());
        $host_header = (string) ($home['host'] ?? '') . (isset($home['port']) ? ':' . $home['port'] : '');
        return new Fetch(self::FETCH_BASE, $host_header, $secret);
    }

    /**
     * Takes one comment sent to the site's pigeonhole into WordPress, held for moderation; or hands one form sent to it to the plugin that makes the form.
     *
     * Reads one checked submission, a line of JSON, on standard input (offprint collect sends it). For a comment it prints one line: "imported ID hold", "imported ID spam", "already ID" (this submission is a comment already) or "refused" and why. For a form, the plugin that answers for it (the filter offprint_import_form) makes an entry, and it prints one line: "imported REF hold", "imported REF spam", "imported REF problem" (kept, though it did not pass the form's own checks), "already REF" (the plugin has this submission already), "refused" and why, or "unhandled" (no active plugin answers for that form). When the plugin gives no answer this Offprint knows for a form (or throws, or exits while it is asked), its last line on standard output is "no answer", a fixed line of no shape offprint collect takes, and it says why on standard error and exits with 1: whatever a plugin printed before it, the last line is the import's own. Nothing is ever published by this.
     *
     * ## OPTIONS
     *
     * [--sorted=<word>]
     * : Which list it goes to: hold (the moderation queue) or spam. For a form, what the plugin is told the Mac's sorter said.
     * ---
     * default: hold
     * ---
     *
     * ## EXAMPLES
     *
     *     wp offprint import-submission --sorted=hold < submission.json
     *
     * @subcommand import-submission
     *
     * @param string[]              $args
     * @param array<string, string> $assoc_args
     */
    public function import_submission(array $args, array $assoc_args): void
    {
        $json = stream_get_contents(STDIN, Import::MAX_BYTES);
        $line = Import::run($json === false ? '' : $json, (string) ($assoc_args['sorted'] ?? 'hold'));
        if ($line === '') {
            // No answer (Form_Import::ask()). offprint collect reads the last line on standard output, so the last is the
            // import's own: "no answer", fixed, of no shape it takes for either kind (Form_Import::NO_ANSWER). Echoed, not
            // written to STDOUT past the buffers: a buffer an integration left that can't be ended prints what it holds
            // at the end, and this goes in after it. (A comment's import always gives one of its three lines.)
            echo Form_Import::last_line($line), "\n";
            WP_CLI::error('the plugin that answers for this form gave no answer this Offprint knows, so nothing is said to have been taken.');
        }
        WP_CLI::line($line);
    }
}
