<?php

// Run directly with PHP CLI; WordPress APIs are stubbed below.
namespace Widgetopts_Test {
	function allowed() { return true; }
	function unapproved() { $GLOBALS['unapproved_calls']++; return true; }
}

namespace {
	define('ABSPATH', __DIR__);

	class Walker_Page {}
	function add_action(...$args) {}
	function add_filter(...$args) {}
	function apply_filters($name, $value, ...$args)
	{
		if ($name === 'widgetopts_allowed_php_functions') {
			return array_merge($value, $GLOBALS['extra_allowed_functions']);
		}
		return $value;
	}
	function current_user_can($capability) { return true; }
	function is_preview() { return false; }
	function is_customize_preview() { return false; }
	function is_user_logged_in() { return true; }
	function widgetopts_test_unapproved() { $GLOBALS['unapproved_calls']++; return true; }

	require __DIR__ . '/../includes/extras.php';

	$GLOBALS['extra_allowed_functions'] = array('\\Widgetopts_Test\\allowed');
	$GLOBALS['unapproved_calls'] = 0;
	$checks = 0;
	function expect($condition, $message)
	{
		$GLOBALS['checks']++;
		if (!$condition) {
			throw new \RuntimeException($message);
		}
	}

	$valid = array(
		'strlen("abc") === 3',
		'\\strlen("abc") === 3',
		'namespace\\strlen("abc") === 3',
		'\\STRLEN /* comment */ ("abc") === 3',
		'is_array(array(1, 2)) && count(array(1, 2)) === 2',
		'return is_user_logged_in();',
		'return \\is_user_logged_in();',
		'Widgetopts_Test\\allowed()',
		'\\Widgetopts_Test\\allowed()',
		'namespace\\Widgetopts_Test\\allowed()',
	);
	foreach ($valid as $expression) {
		expect(widgetopts_validate_expression($expression)['valid'], "Valid expression rejected: $expression");
		expect(widgetopts_safe_eval($expression) === true, "Valid expression did not evaluate: $expression");
	}

	$invalid = array(
		'widgetopts_test_unapproved()',
		'\\widgetopts_test_unapproved()',
		'\\widgetopts_test_unapproved /* comment */ ()',
		'Widgetopts_Test\\unapproved()',
		'\\Widgetopts_Test\\unapproved()',
		'Widgetopts_Test\\strlen("abc")',
		'\\Widgetopts_Test\\strlen("abc")',
		'namespace\\Widgetopts_Test\\strlen("abc")',
		'namespace\\widgetopts_test_unapproved()',
		'\\register_shutdown_function("\\x73ystem", "ignored")',
		'$function()',
		'"strlen"("abc")',
		'("strlen")("abc")',
		'Widgetopts_Test\\allowed::strlen("abc")',
	);
	foreach ($invalid as $expression) {
		expect(!widgetopts_validate_expression($expression)['valid'], "Unsafe expression accepted: $expression");
		expect(widgetopts_safe_eval($expression) === false, "Unsafe expression evaluated: $expression");
	}
	expect($GLOBALS['unapproved_calls'] === 0, 'An unapproved function was executed');
	expect(widgetopts_safe_eval('strlen("abc") === 4') === false, 'A legitimate false condition remains false');

	$legacy_tokens = array(
		array(T_RETURN, 'return'), array(T_WHITESPACE, ' '), array(T_NS_SEPARATOR, '\\'),
		array(T_STRING, 'Widgetopts_Test'), array(T_NS_SEPARATOR, '\\'), array(T_STRING, 'allowed'), '(', ')',
	);
	expect(widgetopts_tokenized_function_name($legacy_tokens, 5) === array('\\Widgetopts_Test\\allowed', 2), 'PHP 7 fully qualified name reconstructed');
	$legacy_tokens = array(array(T_NAMESPACE, 'namespace'), array(T_NS_SEPARATOR, '\\'), array(T_STRING, 'strlen'), '(', ')');
	expect(widgetopts_tokenized_function_name($legacy_tokens, 2) === array('namespace\\strlen', 0), 'PHP 7 relative name reconstructed');

	echo "Passed $checks Display Logic function-name checks.\n";
}
