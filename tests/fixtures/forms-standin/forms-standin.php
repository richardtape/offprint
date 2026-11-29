<?php
/**
 * Plugin Name: Forms stand-in
 * Description: For tests/e2e.sh only, never a site: a forms plugin's integration with Offprint's forms contract, the
 * handler my-forms. [my-forms id="3"] prints form 3 (a line, an email, a text, a set of two checkboxes); [my-forms
 * id="4"] prints form 4, which it reports as one the static site can't show; [my-forms id="5"] is form 3 again, described
 * with a contract Offprint doesn't know (so its tag comes back '', and it is not printed). It describes a form before it
 * asks for the tag, and prints nothing when the tag comes back '' (as in a feed). Without the contract (no export, or a
 * site with no pigeonhole) it prints each as a forms plugin does, posting to its page. It names a file of its own to the
 * export, and takes a collected form.
 */

add_shortcode('my-forms', function ($atts) {
	$id = is_array($atts) && isset($atts['id']) ? (string) $atts['id'] : '3';
	$tag = '<form method="post" action="/contact/" id="my-forms-' . $id . '" class="my-forms">';
	$takes = apply_filters('offprint_takes_forms', false);
	if ($id === '4') {
		if ($takes) {
			do_action('offprint_form_unsupported', 'my-forms', '4', 'has-a-captcha');
			return '';
		}
		return $tag . '<input name="input_1"><button type="submit">Send</button></form>';
	}
	$fields = '<p id="field_3_1"><label for="i1">Name</label><input id="i1" name="input_1"></p>'
		. '<p id="field_3_2"><label for="i2">Email</label><input id="i2" type="email" name="input_2"></p>'
		. '<p id="field_3_3"><label for="i3">Message</label><textarea id="i3" name="input_3"></textarea></p>'
		. '<fieldset id="field_3_4"><legend>Topics</legend><input type="checkbox" name="input_4.1" value="news">'
		. '<input type="checkbox" name="input_4.2" value="events"></fieldset><button type="submit">Send</button></form>';
	if (!$takes) {
		return $tag . $fields;
	}
	do_action('offprint_describe_form', array(
		'handler' => 'my-forms', 'form' => $id, 'contract' => $id === '5' ? 2 : 1,
		'fields' => array(
			array('name' => 'input_1', 'label' => 'Name', 'type' => 'line', 'required' => true, 'max' => 100, 'container' => 'field_3_1'),
			array('name' => 'input_2', 'label' => 'Email', 'type' => 'email', 'required' => true, 'container' => 'field_3_2'),
			array('name' => 'input_3', 'label' => 'Message', 'type' => 'text', 'required' => true, 'max' => 2000, 'container' => 'field_3_3', 'message_at' => 'after-label'),
			array('inputs' => array('input_4.1', 'input_4.2'), 'label' => 'Topics', 'type' => 'any-of', 'container' => 'field_3_4'),
		),
		'says' => array('required' => 'This field is required.', 'email' => 'Enter an email address.', 'url' => 'Enter a web address.',
			'number' => 'Enter a number.', 'long' => 'This is too long.', 'choice' => 'Choose one of the options.',
			'mismatch' => 'These do not match.', 'sending' => 'Sending…', 'failed' => 'It could not be sent. Try again.'),
		'marks' => array('field_error' => 'my-forms-error', 'message' => 'my-forms-message'),
		'confirmation' => array('type' => 'message'),
	));
	$made = apply_filters('offprint_form_tag', $tag, 'my-forms', $id);
	if ($made === '') {
		return '';   // the contract's answer for a form that is not to be printed at all
	}
	return $made . $fields . apply_filters('offprint_form_confirmation', '<p>Thanks: it has been sent.</p>', 'my-forms', $id);
});

// A file no page names (as a forms plugin's script loads its parts as it runs), and one on another site, dropped.
add_filter('offprint_export_addresses', function ($addresses) {
	return array_merge((array) $addresses, array(plugins_url('chunk.js', __FILE__), 'https://other.example.org/elsewhere.js'));
});

// A collected form of this handler's (wp offprint import-submission): an entry once, the same one again "already".
add_filter('offprint_import_form', function ($answer, $submission = array(), $sorted = 'hold') {
	if (!is_array($submission) || ($submission['handler'] ?? '') !== 'my-forms' || !is_string($submission['id'] ?? null)) {
		return $answer;
	}
	$taken = (array) get_option('forms_standin_taken', array());
	if (isset($taken[$submission['id']])) {
		return array('result' => 'already', 'ref' => $taken[$submission['id']]);
	}
	$taken[$submission['id']] = count($taken) + 1;
	update_option('forms_standin_taken', $taken, false);
	return array('result' => 'imported', 'ref' => $taken[$submission['id']], 'state' => $sorted === 'spam' ? 'spam' : 'hold');
}, 10, 3);
