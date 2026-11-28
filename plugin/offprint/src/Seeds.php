<?php
declare(strict_types=1);

namespace Offprint;

// Loaded by WordPress, WP-CLI or PHPUnit; never requested on its own.
if (!defined('ABSPATH') && PHP_SAPI !== 'cli') {
    exit;
}

use Throwable;

/** Where an export starts: the public addresses WordPress itself lists, and anything to say about them. */
final class Seeds
{
    /** The most addresses the filter offprint_export_addresses may add: see extra(). */
    public const MAX_EXTRA = 2000;

    /**
     * @param string[] $addresses    Public addresses.
     * @param string[] $warnings
     * @param string[] $errors
     * @param bool     $sitemaps_off WordPress's own sitemaps are off, so it listed only the home page, the feed and
     *                               robots.txt. The Exporter says what that costs, unless robots.txt names a sitemap
     *                               it could save (a plugin that serves sitemaps of its own turns WordPress's off).
     */
    public function __construct(
        public array $addresses = [],
        public array $warnings = [],
        public array $errors = [],
        public bool $sitemaps_off = false
    ) {
    }

    /**
     * The addresses a plugin asks the export to start from too, from the filter offprint_export_addresses: files of
     * its own that no page names in its markup, such as the script files a plugin's script loads as it runs (without
     * them a forms plugin may never show its form). The filter is any plugin's, so what it gives is held to this: a
     * list, each member an address of this site's own, whole, on $origin (the public one: from_wordpress() writes
     * each there first, as it writes WordPress's own), with no space or control character (which no address has, and
     * which would end a line of the export's report). Anything else is dropped; each is taken once, in order, and no
     * more than MAX_EXTRA. Each is then a starting address like any other: fetched only if Rules allows it (one it
     * refuses is an error, as for WordPress's own), saved, and checked.
     *
     * @return string[]
     */
    public static function extra(mixed $given, string $origin): array
    {
        $taken = [];
        $start = rtrim($origin, '/') . '/';
        foreach (is_array($given) ? $given : [] as $address) {
            if (count($taken) === self::MAX_EXTRA) {
                break;
            }
            if (is_string($address) && str_starts_with($address, $start) && preg_match('/[\x00-\x20\x7F]/', $address) !== 1) {
                $taken[$address] = true;
            }
        }
        return array_keys($taken);
    }

    /**
     * Asks WordPress: the home page, the main feed, robots.txt, any address a plugin adds (extra()), and every
     * address the sitemap providers list along with the sitemaps themselves. Needs WordPress, so it is covered by
     * tests/e2e.sh and tests/compat-seo.sh, not PHPUnit.
     */
    public static function from_wordpress(string $public_origin): self
    {
        $seeds = new self();
        // This process is not in export mode, so WordPress gives its local addresses.
        $home = (array) wp_parse_url(home_url());
        $local = ($home['scheme'] ?? '') . '://' . ($home['host'] ?? '') . (isset($home['port']) ? ':' . $home['port'] : '');
        $add = function (string $url) use ($seeds, $local, $public_origin): void {
            $seeds->addresses[] = Origin::rewrite($url, $local, $public_origin);
        };

        try {
            $add(home_url('/'));
            $add(get_feed_link());
            $add(home_url('/robots.txt'));
            // Asked here, not in export mode: a plugin gives its addresses as WordPress gives them in this process, on
            // the local origin (and plugins_url() writes it with http, WP-CLI's requests being no HTTPS ones). Each is
            // written on the public origin as the addresses above are, before extra() looks at it.
            $given = apply_filters('offprint_export_addresses', array());
            foreach (is_array($given) ? $given : array() as $key => $address) {
                if (is_string($address)) {
                    $given[$key] = Origin::rewrite($address, $local, $public_origin);
                }
            }
            array_push($seeds->addresses, ...self::extra($given, $public_origin));
            $server = wp_sitemaps_get_server();
            if (!$server->sitemaps_enabled()) {
                // As "Discourage search engines" does, and a plugin with sitemaps of its own.
                $seeds->sitemaps_off = true;
                return $seeds;
            }
            $add((string) get_sitemap_url('index'));
            foreach (wp_get_sitemap_providers() as $provider) {
                foreach ($provider->get_sitemap_type_data() as $type) {
                    for ($page = 1; $page <= $type['pages']; $page++) {
                        foreach ($provider->get_url_list($page, $type['name']) as $entry) {
                            $add((string) $entry['loc']);
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            $seeds->errors[] = 'WordPress could not list every starting address: ' . $e->getMessage();
        }
        return $seeds;
    }
}
