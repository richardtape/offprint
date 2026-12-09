<?php
declare(strict_types=1);

namespace Offprint;

// Loaded by WordPress, WP-CLI or PHPUnit; never requested on its own.
if (!defined('ABSPATH') && PHP_SAPI !== 'cli') {
    exit;
}

/**
 * The page's side of a form made with a forms plugin, in export mode, on a site with a pigeonhole: a contract of
 * WordPress hooks, answered here, that a separate plugin (an integration, one for each forms plugin) calls, so that the
 * tool names no forms plugin. The integration asks whether this export takes forms (offprint_takes_forms), hands over
 * each form's opening tag (offprint_form_tag), describes the form (offprint_describe_form), wraps the words it shows
 * once sent (offprint_form_confirmation), and says which of its forms it can't show, and why
 * (offprint_form_unsupported). Its other half, a file a plugin's script loads as it runs, is Seeds'
 * offprint_export_addresses.
 *
 * What makes a form unable to post is written here, never by an integration: the tag handed back has the pigeonhole's
 * path as its address, the method "dialog" (which a browser does nothing with outside a dialog), the mark the loader
 * finds it by, and the field no person sees, as the comment form has (Pigeonhole.php). Only the script sends, and only
 * what it has encrypted; a visitor whose browser never ran it sends nothing. A description is held to its contract
 * (Form_Description) and printed in the footer, once a form, after the pigeonhole's block and the loader.
 *
 * In a feed, which carries a post's content, no form is printed (form_tag() gives ''): no feed reader runs the script.
 * Nor on search's pages (print_none()).
 *
 * Out of export mode, and on a site with no pigeonhole, none of this is hooked: each filter gives back what it was
 * given and each action does nothing, so an integration shows its forms as the forms plugin always has. WordPress can
 * ignore or alter anything printed here; what makes the published page right is bin/check-site, on the Mac. The hooks
 * need a real WordPress (tests/e2e.sh, with the stand-in integration tests/fixtures/forms-standin/).
 */
final class Forms
{
    /** The attribute that marks a form made unable to post, its value HANDLER:FORM: the loader finds it by this. */
    public const MARK = 'data-offprint-form';
    /** The attribute of the element that holds what a form shows once it is sent, hidden until then. */
    public const CONFIRMATION_MARK = 'data-offprint-form-confirmation';
    /** The attribute of the element that says a form is not shown, and why: the exporter warns of it. */
    public const UNSUPPORTED_MARK = 'data-offprint-form-unsupported';
    /** Why a form is not shown: the integration's words, in letters, digits and dashes (the export's warning says them). */
    public const WHY = '[a-z0-9-]{1,60}';
    /** For a reader without scripts, for whom the form does nothing. */
    private const NOSCRIPT = '<noscript><p>This form needs JavaScript: what you write is encrypted in your browser before it is sent. Without it, this form sends nothing.</p></noscript>';

    /** @var array<string, array> Each form this page described, checked, by HANDLER:FORM, in the order described. */
    private static array $described = array();
    /** @var array<string, string> Each form this page did not show, by HANDLER:FORM, and why. */
    private static array $unsupported = array();
    /** Whether this page prints no form at all (print_none()). */
    private static bool $none = false;

    /** Export mode's hooks, for a site with a pigeonhole. */
    public static function boot_export(): void
    {
        add_filter('offprint_takes_forms', '__return_true', PHP_INT_MAX);
        add_filter('offprint_form_tag', array(self::class, 'form_tag'), PHP_INT_MAX, 3);
        add_action('offprint_describe_form', array(self::class, 'describe'), PHP_INT_MAX);
        add_filter('offprint_form_confirmation', array(self::class, 'confirmation'), PHP_INT_MAX, 3);
        add_action('offprint_form_unsupported', array(self::class, 'unsupported'), PHP_INT_MAX, 3);
        add_action('wp_footer', array(self::class, 'print_unsupported'), PHP_INT_MAX);
    }

    /**
     * offprint_form_tag: the form's opening tag made unable to post by itself, then the field no person sees and a line
     * for a reader without scripts. A forms plugin writes its form as one that posts (to its own page, as a rule). Left
     * so, a visitor whose browser did not run the script (scripts off, the script not loaded, a press before it had)
     * would post everything they typed, readable, to the web server and whatever stands before it. So its address is
     * the pigeonhole's path, its method "dialog", its mark its own name (for the loader), and it is novalidate (the
     * script's checks, in the plugin's own words, are the ones a visitor sees). Each is taken out before it is set:
     * taking one out takes every copy of it, and a browser reads only the first. The comment form's mark is taken out
     * too: the loader would read the form as the comment form. bin/check-site refuses a page whose marked form is
     * anything else.
     *
     * '' for anything but one opening form tag, whole, or a handler or form that is not a name: such a form can't be
     * made safe, so it is not printed at all. '' too for a form this page has said it does not show (unsupported(), or
     * describe() given a description that is not one): the script could not send it, and a form that looks usable and
     * sends nothing is worse than none. An integration describes a form before it prints its tag; one that prints
     * first still has its page refused by bin/check-site, which is right. And '' in a feed: no feed reader runs the
     * script, so a form there can do nothing.
     */
    public static function form_tag($tag, $handler = '', $form = ''): string
    {
        $settings = Pigeonhole::settings();
        $name = Form_Description::name($handler, $form);
        if ($settings === null || $name === '' || isset(self::$unsupported[$name]) || self::in_feed() || self::$none
            || !is_string($tag) || !self::one_form_tag(trim($tag))) {
            return '';
        }
        $html = new \WP_HTML_Tag_Processor(trim($tag));
        $html->next_tag();
        $html->remove_attribute(Pigeonhole::FORM_MARK);
        foreach (array('action' => $settings['path'], 'method' => 'dialog', 'novalidate' => true, self::MARK => $name) as $attribute => $value) {
            $html->remove_attribute($attribute);
            $html->set_attribute($attribute, $value);
        }
        return $html->get_updated_html() . Pigeonhole::hidden_field() . self::NOSCRIPT;
    }

    /**
     * This page prints no form, as a feed prints none: search's pages (Search::answer()), whose parts search's script
     * inserts into /search/ as a visitor searches, past every check a page's own forms get. form_tag() and confirmation()
     * give '', and nothing is kept of a description or of a form not shown (no description is printed, and the export
     * says nothing of a form it would not have shown here anyway).
     */
    public static function print_none(): void
    {
        self::$none = true;
    }

    /** Whether WordPress is answering a feed (a request for /feed/, as the export makes one). Never, outside WordPress. */
    private static function in_feed(): bool
    {
        return function_exists('is_feed') && is_feed();
    }

    /** Whether $tag is one opening form tag, whole, and nothing else: no text, comment or other tag before or after. */
    private static function one_form_tag(string $tag): bool
    {
        // R35: WordPress before 6.5 has neither method, and can't say a tag stopped short: no form is whole, so none is printed.
        if (!Search::tag_processor_reads()) {
            return false;
        }
        $html = new \WP_HTML_Tag_Processor($tag);
        return $html->next_token() && $html->get_token_type() === '#tag' && $html->get_tag() === 'FORM' && !$html->is_tag_closer()
            && !$html->next_token() && !$html->paused_at_incomplete_token();
    }

    /**
     * offprint_describe_form: the form's description, checked (Form_Description), kept for the footer, once a form (the
     * same form printed twice on a page shares one). One that is not a description of contract 1 is dropped: the
     * script would read a form by it wrongly. The page then says the form is not shown, and why (unsupported()), for
     * the exporter's warning, when the description names a form at all. A form is never both described and said not
     * to be shown: the page has its description, and the script reads it by that, so a mark for it from another call
     * (an earlier description that failed, say) is taken away.
     */
    public static function describe($description = null): void
    {
        if (self::$none) {
            return;
        }
        $checked = Form_Description::checked($description);
        if (is_array($checked)) {
            $name = $checked['handler'] . ':' . $checked['form'];
            self::$described[$name] ??= $checked;
            unset(self::$unsupported[$name]);
        } elseif (is_array($description)) {
            self::unsupported($description['handler'] ?? '', $description['form'] ?? '', 'bad-description');
        }
    }

    /** @return array<int, array> Each form this page described, checked, in the order described. */
    public static function described(): array
    {
        return array_values(self::$described);
    }

    /**
     * Forgets every form kept, and prints forms again: a page starts with none (each is its own request; PHPUnit runs
     * many in one process).
     */
    public static function reset(): void
    {
        self::$described = self::$unsupported = array();
        self::$none = false;
    }

    /**
     * offprint_form_confirmation: what the form shows once it is sent, in the page from the start, so that the exporter
     * and every check read it as any markup; hidden, and marked with the form's name, for the script to show in the
     * form's place. '' for a handler or form that is not a name, and in a feed: that form's tag was refused too, and
     * the words must not show without it.
     */
    public static function confirmation($html, $handler = '', $form = ''): string
    {
        $name = Form_Description::name($handler, $form);
        if ($name === '' || self::in_feed() || self::$none || !is_string($html)) {
            return '';
        }
        return '<div hidden ' . self::CONFIRMATION_MARK . '="' . $name . '">' . $html . '</div>';
    }

    /**
     * offprint_form_unsupported: a form the integration does not print, because it has something no static page can
     * do, or this build can't yet (a field of another type, a captcha, a payment, more than one page). The page gets
     * an element no browser shows, naming the form and why, and the exporter warns of it (Links::unsupported_forms()):
     * a form that is simply missing from the published page would otherwise go unseen. Kept for the footer, once a
     * form, as a description is: a block theme makes a page's content before it prints the page's first line, so
     * anything printed here, as the content is made, would come before the doctype. Not for a form this page has a
     * description of (see describe()), nor for a handler or form that is not a name (there is nothing to name). A why
     * that is not words and dashes is the fixed word "unsupported", never the integration's own: the export's warning
     * says what the element says, in a line of its report.
     */
    public static function unsupported($handler = '', $form = '', $why = ''): void
    {
        $name = Form_Description::name($handler, $form);
        if ($name === '' || self::$none || isset(self::$described[$name])) {
            return;
        }
        self::$unsupported[$name] ??= is_string($why) && preg_match('/\A' . self::WHY . '\z/D', $why) === 1 ? $why : 'unsupported';
    }

    /** wp_footer: the element for each form this page did not show (see unsupported()). */
    public static function print_unsupported(): void
    {
        foreach (self::$unsupported as $name => $why) {
            echo '<template ' . self::UNSUPPORTED_MARK . '="' . $name . '" data-why="' . $why . '"></template>', "\n";
        }
    }
}
