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
     * ## EXAMPLES
     *
     *     wp offprint export --out=/var/www/export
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
        // This process is not in export mode, so home is the local address WordPress answers to.
        $home = (array) wp_parse_url(home_url());
        $local_host = (string) ($home['host'] ?? '');
        $host_header = $local_host . (isset($home['port']) ? ':' . $home['port'] : '');
        $secret = Export_Mode::secret();

        $exporter = new Exporter($public, new Fetch(self::FETCH_BASE, $host_header, $secret), $local_host, $secret, 20000, Pigeonhole::accepted_post($public));
        $report = $exporter->run($assoc_args['out'], Seeds::from_wordpress($public));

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
