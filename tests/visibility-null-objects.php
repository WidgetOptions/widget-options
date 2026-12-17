<?php

// Run directly with PHP CLI; WordPress and page-builder APIs are stubbed below.

namespace Elementor {
	class Plugin
	{
		public static $instance;
	}
}

namespace {
	define('ABSPATH', __DIR__);

	set_error_handler(function ($severity, $message, $file, $line) {
		throw new \ErrorException($message, 0, $severity, $file, $line);
	});

	function add_action(...$args) {}
	function add_filter(...$args) {}
	function wp_use_widgets_block_editor() { return false; }
	function has_filter($name) { return !empty($GLOBALS['test_wpml']); }
	function apply_filters($name, $value, ...$args)
	{
		$GLOBALS['test_filters'][] = array($name, $value, $args);
		if (array_key_exists($name, $GLOBALS['test_overrides'])) {
			return $GLOBALS['test_overrides'][$name];
		}
		return $name === 'wpml_default_language' ? 'en' : $value;
	}
	function is_home() { return false; }
	function is_front_page() { return false; }
	function is_category() { return $GLOBALS['test_context'] === 'category'; }
	function is_tag() { return $GLOBALS['test_context'] === 'tag'; }
	function is_tax() { return $GLOBALS['test_context'] === 'tax'; }
	function is_archive() { return in_array($GLOBALS['test_context'], array('tax', 'category', 'tag'), true); }
	function is_post_type_archive() { return false; }
	function is_404() { return false; }
	function is_search() { return false; }
	function is_single() { return $GLOBALS['test_context'] === 'single'; }
	function is_page() { return false; }
	function get_queried_object() { return $GLOBALS['test_term']; }
	function get_query_var($name) { return in_array($name, array('cat', 'tag_id'), true) ? 42 : 0; }
	function get_post($post = null) { return $GLOBALS['test_get_post']; }
	function get_post_taxonomies($post = 0) { return $GLOBALS['test_get_post'] ? array('category') : array(); }
	function wp_get_post_terms($postid, $taxonomy, $args) { return array(42); }
	function get_the_ID() { return $GLOBALS['test_get_post'] ? $GLOBALS['test_get_post']->ID : false; }
	function wp_get_post_categories($postid) { $GLOBALS['category_lookups'][] = $postid; return $postid ? array(42) : array(); }
	function widgetopts_classes_generator(...$args) { return array(); }
	function widgetopts_apply_tag_attributes($content, ...$args) { return $content; }

	require __DIR__ . '/../includes/widgets/display.php';
	require __DIR__ . '/../includes/widgets/gutenberg/gutenberg-toolbar.php';
	require __DIR__ . '/../includes/pagebuilders/elementor/render.php';
	require __DIR__ . '/../includes/pagebuilders/beaver/beaver.php';

	\Elementor\Plugin::$instance = (object) array('editor' => new class {
		public function is_edit_mode() { return false; }
	});
	$beaver = new \WP_Widget_Options_Beaver();
	$widget_options = array(
		'devices' => '', 'visibility' => 'activate', 'logic' => '', 'hide_title' => '', 'classes' => '', 'links' => '',
		'settings' => array(
			'visibility' => array('taxonomies' => 1, 'post_type' => 1, 'misc' => 1),
			'taxonomies_keys' => array('category', 'post_tag', 'book_topic'),
		),
	);
	$pagenow = '';
	$test_wpml = false;
	$test_overrides = array();
	$test_filters = array();
	$category_lookups = array();
	$checks = 0;

	function expect($condition, $message)
	{
		$GLOBALS['checks']++;
		if (!$condition) {
			throw new \RuntimeException($message);
		}
	}

	function render_visibility($surface, $mode, $selected, $filter_override = null)
	{
		global $post, $wp_query, $beaver, $test_context, $test_get_post;
		$GLOBALS['test_filters'] = array();
		$GLOBALS['test_overrides'] = array();
		$archive = in_array($test_context, array('category', 'tag', 'tax'), true);
		$taxonomy = $test_context === 'category' ? 'category' : ($test_context === 'tag' ? 'post_tag' : 'book_topic');
		$visibility = array('options' => $mode);
		if ($selected) {
			$visibility[$archive ? 'taxonomies' : 'types'] = array(($archive ? $taxonomy : 'post') => 1);
		}
		$post = $test_context === 'single' ? $test_get_post : null;
		$wp_query = (object) array('post' => $post);
		$filters = array(
			'widget' => $archive ? ($test_context === 'category' ? 'widget_options_visibility_categories' : ($test_context === 'tag' ? 'widget_options_visibility_tags' : 'widget_options_visibility_taxonomies')) : 'widget_options_visibility_types',
			'block' => $archive ? ($test_context === 'category' ? 'widget_options_visibility_categories_block' : ($test_context === 'tag' ? 'widget_options_visibility_tags_block' : 'widget_options_visibility_taxonomies_block')) : 'widget_options_visibility_types_block',
			'elementor' => $archive ? ($test_context === 'category' ? 'widgetopts_elementor_visibility_categories' : ($test_context === 'tag' ? 'widgetopts_elementor_visibility_tags' : 'widgetopts_elementor_visibility_taxonomies')) : 'widgetopts_elementor_visibility_single',
			'beaver' => $archive ? ($test_context === 'category' ? 'widgetopts_beaver_visibility_archives' : ($test_context === 'tag' ? 'widgetopts_beaver_visibility_tags' : 'widgetopts_beaver_visibility_taxonomies')) : 'widgetopts_beaver_visibility_single',
		);
		if ($filter_override !== null) {
			$GLOBALS['test_overrides'][$filters[$surface]] = $filter_override;
		}

		if ($surface === 'widget') {
			$instance = array('extended_widget_opts-test' => array('visibility' => $visibility));
			$visible = widgetopts_display_callback($instance, (object) array('id' => 'test'), array()) !== false;
		} elseif ($surface === 'block') {
			$block = array('blockName' => 'core/paragraph', 'attrs' => array('extended_widget_opts_block' => array('visibility' => $visibility)));
			$visible = blockopts_filter_before_display('<p>content</p>', $block, (object) array()) !== false;
		} elseif ($surface === 'elementor') {
			$settings = array('widgetopts_visibility' => $mode, 'widgetopts_taxonomies' => $selected && $archive ? array($taxonomy) : array(), 'widgetopts_types' => $selected && !$archive ? array('post') : array());
			$widget = new class($settings) {
				private $settings;
				public function __construct($settings) { $this->settings = $settings; }
				public function get_settings() { return $this->settings; }
			};
			$visible = widgetopts_elementor_render('content', $widget) === 'content';
		} else {
			$settings = (object) array('widgetopts_visibility_show' => $mode, 'widgetopts_visibility_taxonomies' => $selected && $archive ? array($taxonomy) : array(), 'widgetopts_visibility_types' => $selected && !$archive ? array('post') : array());
			$visible = $beaver->widgetopts_beaver_is_node_visible(true, (object) array('settings' => $settings)) === true;
		}
		expect(in_array($filters[$surface], array_column($GLOBALS['test_filters'], 0), true), "$surface $test_context filter was not called");
		return $visible;
	}

	foreach (array('widget', 'block', 'elementor', 'beaver') as $surface) {
		foreach (array('hide', 'show') as $mode) {
			$test_context = 'tax';
			$test_term = null;
			$test_get_post = null;
			expect(render_visibility($surface, $mode, true) === ($mode === 'hide'), "$surface missing term, $mode");
			expect(render_visibility($surface, $mode, true, false), "$surface term filter shows");
			expect(!render_visibility($surface, $mode, true, true), "$surface term filter hides");
			$test_term = (object) array();
			expect(render_visibility($surface, $mode, true) === ($mode === 'hide'), "$surface term missing properties, $mode");
			$test_context = 'single';
			expect(render_visibility($surface, $mode, true) === ($mode === 'hide'), "$surface missing post, $mode");
			expect(render_visibility($surface, $mode, true, false), "$surface post filter shows");
			expect(!render_visibility($surface, $mode, true, true), "$surface post filter hides");

			$test_get_post = (object) array('ID' => 10, 'post_type' => 'post');
			foreach (array(false, true) as $selected) {
				expect(render_visibility($surface, $mode, $selected) === ($mode === 'show' ? $selected : !$selected), "$surface valid post, $mode");
			}
			foreach (array('category', 'tag', 'tax') as $context) {
				$test_context = $context;
				$test_term = (object) array('taxonomy' => $context === 'tax' ? 'book_topic' : ($context === 'tag' ? 'post_tag' : 'category'), 'term_id' => 42);
				foreach (array(false, true) as $selected) {
					$expected = $mode === 'show' ? $selected : !$selected;
					if ($surface === 'beaver' && $context === 'category') {
						$expected = $mode === 'hide';
					} elseif (in_array($surface, array('beaver', 'elementor'), true) && $context === 'tag' && $mode === 'show') {
						$expected = true;
					}
					expect(render_visibility($surface, $mode, $selected) === $expected, "$surface valid $context, $mode");
				}
			}
		}
	}

	$test_context = 'tax';
	$test_term = null;
	$test_get_post = null;
	foreach (array('hide', 'show') as $mode) {
		$instance = array('extended_widget_opts-test' => array('visibility' => array('options' => $mode, 'misc' => array('archives' => 1))));
		$result = widgetopts_display_callback($instance, (object) array('id' => 'test'), array());
		expect(($result !== false) === ($mode === 'show'), "widget missing term honors archive option, $mode");
	}

	$test_context = 'single';
	$post = null;
	$test_get_post = (object) array('ID' => 10, 'post_type' => 'post');
	$instance = array('extended_widget_opts-test' => array('visibility' => array('options' => 'hide', 'types' => array('post' => 1))));
	expect(widgetopts_display_callback($instance, (object) array('id' => 'test'), array()) === false, 'widget uses fallback post');
	$post = $test_get_post;
	foreach (array('hide', 'show') as $mode) {
		$instance = array('extended_widget_opts-test' => array('visibility' => array('options' => $mode, 'tax_terms' => array('category' => array(42 => 1)))));
		$result = widgetopts_display_callback($instance, (object) array('id' => 'test'), array());
		expect(($result !== false) === ($mode === 'show'), "widget selected post category, $mode");
	}

	foreach (array(null, (object) array('ID' => 10, 'post_type' => 'post')) as $current_post) {
		$wp_query = (object) array('post' => $current_post);
		$test_get_post = $current_post;
		$category_lookups = array();
		$settings = array('widgetopts_visibility' => 'hide', 'widgetopts_types' => array(), 'widgetopts_tax_category' => array(42));
		$widget = new class($settings) {
			private $settings;
			public function __construct($settings) { $this->settings = $settings; }
			public function get_settings() { return $this->settings; }
		};
		$node = (object) array('settings' => (object) array('widgetopts_visibility_show' => 'hide', 'widgetopts_visibility_types' => array(), 'widgetopts_visibility_tax_category' => array(42)));
		expect((widgetopts_elementor_render('content', $widget) === 'content') === ($current_post === null), 'Elementor post category visibility');
		expect(($beaver->widgetopts_beaver_is_node_visible(true, $node) === true) === ($current_post === null), 'Beaver post category visibility');
		expect($category_lookups === ($current_post === null ? array() : array(10, 10)), 'builder category lookup arguments');
	}

	$test_wpml = true;
	$test_context = 'tax';
	$test_term = null;
	$test_get_post = null;
	expect(render_visibility('block', 'hide', true), 'missing block term with WPML');
	$test_context = 'single';
	expect(render_visibility('block', 'hide', true), 'missing block post with WPML');
	$translations = array_values(array_filter($test_filters, function ($filter) { return $filter[0] === 'wpml_object_id'; }));
	expect(count($translations) === 1 && $translations[0][1] === 0 && $translations[0][2][0] === '', 'block missing-post translation arguments');
	$test_context = 'tax';
	$test_term = (object) array('taxonomy' => 'book_topic', 'term_id' => 42);
	expect(!render_visibility('block', 'hide', true), 'valid block term with WPML');
	$translations = array_values(array_filter($test_filters, function ($filter) { return $filter[0] === 'wpml_object_id'; }));
	expect(count($translations) === 1 && $translations[0][1] === 42 && $translations[0][2][0] === 'book_topic', 'block valid-term translation arguments');
	$test_context = 'single';
	$test_get_post = (object) array('ID' => 10, 'post_type' => 'post');
	expect(!render_visibility('block', 'hide', true), 'valid block post with WPML');
	$translations = array_values(array_filter($test_filters, function ($filter) { return $filter[0] === 'wpml_object_id'; }));
	expect(count($translations) === 1 && $translations[0][1] === 10 && $translations[0][2][0] === 'post', 'block valid-post translation arguments');

	echo "Passed $checks visibility checks.\n";
}
