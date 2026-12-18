<?php

// Run with WP_CORE_PATH pointing to a WordPress installation (no database required).
$core_path = getenv('WP_CORE_PATH');
if (!$core_path || !is_file($core_path . '/wp-includes/class-wp-block-type.php')) {
	fwrite(STDERR, "Set WP_CORE_PATH to a WordPress installation.\n");
	exit(1);
}

define('ABSPATH', $core_path . '/');
set_error_handler(function ($severity, $message, $file, $line) {
	throw new ErrorException($message, 0, $severity, $file, $line);
});

$GLOBALS['test_hooks'] = array();
function add_filter($name, $callback, ...$args) { $GLOBALS['test_hooks'][$name][] = $callback; }
function add_action(...$args) {}
function apply_filters($name, $value, ...$args)
{
	foreach ($GLOBALS['test_hooks'][$name] ?? array() as $callback) {
		$value = $callback($value, ...$args);
	}
	return $value;
}
function wp_use_widgets_block_editor() { return false; }
function wp_parse_args($args, $defaults = array()) { return array_merge($defaults, $args); }
function is_wp_error($thing) { return $thing instanceof WP_Error; }
function __($message, $domain = null) { return $message; }

require $core_path . '/wp-includes/class-wp-error.php';
require $core_path . '/wp-includes/rest-api.php';
require $core_path . '/wp-includes/class-wp-block-type.php';
require __DIR__ . '/../includes/widgets/gutenberg/gutenberg-toolbar.php';

class Test_Block_Response
{
	private $data;
	public function __construct($data) { $this->data = $data; }
	public function get_data() { return $this->data; }
	public function set_data($data) { $this->data = $data; }
}

$checks = 0;
function expect($condition, $message)
{
	$GLOBALS['checks']++;
	if (!$condition) {
		throw new RuntimeException($message);
	}
}

foreach (array('core/paragraph', 'divi/text', 'custom/dynamic') as $name) {
	$callback = function ($attributes) {
		foreach (array('extended_widget_opts', 'extended_widget_opts_block') as $key) {
			$value = $attributes[$key];
			$value['desktop'] = array('value' => '');
			$value['desktop']['value'];
		}
		return 'rendered';
	};
	$args = apply_filters('register_block_type_args', array('attributes' => array(), 'render_callback' => $callback), $name);
	$schema = $args['attributes'];
	foreach (array('extended_widget_opts', 'extended_widget_opts_block') as $key) {
		expect($schema[$key]['type'] === 'object' && $schema[$key]['default'] === array(), "$name $key array render default");
	}
	$block = new WP_Block_Type($name, $args);
	$attributes = $block->prepare_attributes_for_render(array());
	foreach (array('extended_widget_opts', 'extended_widget_opts_block') as $key) {
		expect($attributes[$key] === array(), "$name $key prepared as array");
		expect(!isset($attributes[$key]['desktop']['value']), "$name $key array access");
	}
	expect($block->render() === 'rendered', "$name dynamic callback renders without object-as-array errors");
	$old_block = new WP_Block_Type($name, $args);
	$old_block->attributes['extended_widget_opts']['default'] = (object) array();
	$previous_failure = '';
	try {
		$old_block->render();
	} catch (Error $error) {
		$previous_failure = $error->getMessage();
	}
	expect(strpos($previous_failure, 'Cannot use object of type stdClass as array') !== false, "$name reproduces the previous stdClass failure: $previous_failure");

	$response = apply_filters('rest_prepare_block_type', new Test_Block_Response(array('name' => $name, 'attributes' => $schema)));
	$json = json_decode(json_encode($response->get_data()), true);
	$raw = json_decode(json_encode($response->get_data()));
	foreach (array('extended_widget_opts', 'extended_widget_opts_block') as $key) {
		expect($raw->attributes->$key->default instanceof stdClass, "$name $key JSON object default");
		expect($json['attributes'][$key]['type'] === 'object', "$name $key REST schema type");
		expect($block->attributes[$key]['default'] === array(), "$name $key REST leaves render schema intact");
	}

	$saved = array('extended_widget_opts' => array('visibility' => array('options' => 'hide')), 'extended_widget_opts_block' => array('class' => array('title' => '1')));
	$prepared = $block->prepare_attributes_for_render($saved);
	expect($prepared['extended_widget_opts'] === $saved['extended_widget_opts'], "$name preserves saved widget options");
	expect($prepared['extended_widget_opts_block'] === $saved['extended_widget_opts_block'], "$name preserves saved block options");
}

foreach (array('jetpack/test', 'feedzy/test', 'events-calendar-shortcode/block') as $name) {
	$args = apply_filters('register_block_type_args', array('attributes' => array()), $name);
	foreach (array('extended_widget_opts', 'extended_widget_opts_block') as $key) {
		expect($args['attributes'][$key]['type'] === 'object' && !array_key_exists('default', $args['attributes'][$key]), "$name retains no-default exception");
	}
	$response = apply_filters('rest_prepare_block_type', new Test_Block_Response(array('attributes' => $args['attributes'])));
	expect(!isset($response->get_data()['attributes']['extended_widget_opts']['default']), "$name REST retains no-default exception");
}
$args = apply_filters('register_block_type_args', array('attributes' => array()), 'luckywp/tableofcontents');
foreach (array('extended_widget_opts', 'extended_widget_opts_block') as $key) {
	expect($args['attributes'][$key]['type'] === 'string' && $args['attributes'][$key]['default'] === '{}', 'string exception unchanged');
}
$response = apply_filters('rest_prepare_block_type', new Test_Block_Response(array('attributes' => $args['attributes'])));
expect($response->get_data()['attributes']['extended_widget_opts']['default'] === '{}', 'REST preserves string exception');
$response = apply_filters('rest_prepare_block_type', new Test_Block_Response(array('name' => 'custom/no-attributes')));
expect($response->get_data() === array('name' => 'custom/no-attributes'), 'REST response without attributes unchanged');

$feedzy_received = null;
$feedzy = apply_filters('register_block_type_args', array('attributes' => array(), 'render_callback' => function ($attributes, $content) use (&$feedzy_received) {
	$feedzy_received = array($attributes, $content);
	return 'feedzy';
}), 'feedzy/test');
$result = call_user_func($feedzy['render_callback'], array('extended_widget_opts' => array('test' => 1), 'extended_widget_opts_block' => array('test' => 2), 'other' => 3), 'content');
expect($result === 'feedzy' && $feedzy_received === array(array('other' => 3), 'content'), 'Feedzy callback still removes options and preserves arguments');

echo "Passed $checks block attribute checks.\n";
