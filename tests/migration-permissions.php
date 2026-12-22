<?php

// Run directly with PHP CLI; WordPress and database APIs are stubbed below.
define('ABSPATH', __DIR__);
define('WIDGETOPTS_VERSION', 'test');
define('WIDGETOPTS_MIGRATION_PERMISSIONS', 'edit_others_posts');
define('DAY_IN_SECONDS', 86400);
define('MINUTE_IN_SECONDS', 60);

function __($message, $domain = null) { return $message; }
function current_user_can($capability, ...$args) {
	if ($capability === 'edit_post') {
		if (!empty($GLOBALS['post_checks_before_revoke']) && --$GLOBALS['post_checks_before_revoke'] === 0) {
			$GLOBALS['editable_posts'] = array();
		}
		return in_array((int) $args[0], $GLOBALS['editable_posts'], true);
	}
	if ($capability === 'edit_theme_options') {
		if (!empty($GLOBALS['widget_checks_before_revoke']) && --$GLOBALS['widget_checks_before_revoke'] === 0) {
			$GLOBALS['can_edit_widgets'] = false;
		}
		return $GLOBALS['can_edit_widgets'];
	}
	return $capability === WIDGETOPTS_MIGRATION_PERMISSIONS;
}
function did_action($name) { return 0; }
function doing_action($name) { return false; }
function wp_get_sidebars_widgets() { return array('sidebar' => array('text-1')); }
function get_option($name, $default = false) { return $GLOBALS['options'][$name] ?? $default; }
function update_option($name, $value) { $GLOBALS['options'][$name] = $value; return true; }
function set_transient($name, $value, $expiration) { $GLOBALS['transients'][$name] = $value; }
function get_transient($name) { return $GLOBALS['transients'][$name] ?? false; }
function current_time($type) { return '2026-01-01 00:00:00'; }
function is_serialized($value) { return is_string($value) && preg_match('/^(a|O|s|i|b|d):/', $value); }
function maybe_serialize($value) { return is_array($value) || is_object($value) ? serialize($value) : $value; }
function parse_blocks($value) { return json_decode($value, true); }
function serialize_blocks($value) { return json_encode($value); }
function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }
function is_wp_error($value) { return false; }
function sanitize_meta($key, $value, $type, $subtype) { return $value; }
function get_object_subtype($type, $id) { return 'post'; }
function apply_filters($name, $value, ...$args) { return $value; }
function do_action($name, ...$args) {
	if ($name === 'update_postmeta' && !empty($GLOBALS['revoke_on_meta_action'])) {
		$GLOBALS['editable_posts'] = array();
	}
}
function clean_post_cache($id) {}
function wp_cache_delete($id, $group) {}

class WidgetOpts_Snippets_CPT {
	public static function find_snippet_by_code($code) { return 123; }
}

class Migration_Test_DB {
	public $posts = 'posts';
	public $postmeta = 'postmeta';
	public $options = 'options';
	public $posts_data = array();
	public $meta_data = array();
	public $writes = array();
	public function esc_like($value) { return $value; }
	public function prepare($sql, ...$args) {
		foreach ($args as $arg) {
			$value = is_int($arg) ? (string) $arg : "'" . str_replace("'", "''", $arg) . "'";
			$sql = preg_replace('/%[ds]/', $value, $sql, 1);
		}
		return $sql;
	}
	public function get_results($sql) {
		if (strpos($sql, 'FROM options') !== false) {
			return array((object) array('option_name' => 'widget_text', 'option_value' => serialize($GLOBALS['options']['widget_text'])));
		}
		$cursor = 0;
		preg_match('/(?:p\.ID|pm\.meta_id) > (\d+)/', $sql, $match);
		if ($match) $cursor = (int) $match[1];
		$post_id = 0;
		preg_match('/p\.ID = (\d+)/', $sql, $match);
		if ($match) $post_id = (int) $match[1];
		if (strpos($sql, 'FROM postmeta') === false) {
			return array_values(array_filter($this->posts_data, function ($post) use ($cursor, $post_id) {
				return $post->row_id > $cursor && (!$post_id || $post->ID === $post_id);
			}));
		}
		preg_match("/pm\\.meta_key = '([^']+)'/", $sql, $match);
		$key = $match[1] ?? '';
		return array_values(array_filter($this->meta_data, function ($row) use ($cursor, $post_id, $key) {
			return $row->row_id > $cursor && $row->key === $key && (!$post_id || $row->post_id === $post_id);
		}));
	}
	public function query($sql) {
		$this->writes[] = $sql;
		return 1;
	}
}

require __DIR__ . '/../includes/snippets/class-snippets-migration.php';

$GLOBALS['editable_posts'] = array(1);
$GLOBALS['can_edit_widgets'] = false;
$GLOBALS['transients'] = array();
$GLOBALS['wp_current_filter'] = array();
$GLOBALS['wpdb'] = new Migration_Test_DB();
$GLOBALS['options'] = array('widget_text' => array(1 => array('extended_widget_opts-text-1' => array('class' => array('logic' => 'is_home()')))));
$block = array('blockName' => 'core/paragraph', 'attrs' => array('extended_widget_opts_block' => array('class' => array('logic' => 'is_home()'))), 'innerBlocks' => array());
foreach (array(1, 2) as $id) {
	$GLOBALS['wpdb']->posts_data[] = (object) array('ID' => $id, 'row_id' => $id, 'post_title' => 'Post ' . $id, 'post_content' => json_encode(array($block)));
	$elementor = array(array('settings' => array('widgetopts_logic' => 'is_home()')));
	$beaver = array((object) array('settings' => (object) array('widgetopts_settings_logic' => 'is_home()')));
	$siteorigin = array('widgets' => array(array('extended_widget_opts' => array('class' => array('logic' => 'is_home()')))));
	foreach (array('_elementor_data' => json_encode($elementor), '_fl_builder_data' => serialize($beaver), '_fl_builder_draft' => serialize($beaver), 'panels_data' => serialize($siteorigin)) as $key => $value) {
		$GLOBALS['wpdb']->meta_data[] = (object) array('row_id' => count($GLOBALS['wpdb']->meta_data) + 1, 'post_id' => $id, 'post_title' => 'Post ' . $id, 'key' => $key, 'meta_value' => $value);
	}
}
$checks = 0;
function expect($condition, $message) {
	$GLOBALS['checks']++;
	if (!$condition) throw new RuntimeException($message);
}

$items = WidgetOpts_Snippets_Migration::collect_all_logic_codes_with_locations();
expect(count($items) === 1, 'Authorized post rules are scanned');
expect(count($items[0]['locations']) === 4, 'All four authorized post surfaces are scanned');
foreach ($items[0]['locations'] as $location) expect($location['id'] === 1, 'Unauthorized posts are not exposed');
$original_widget = $GLOBALS['options']['widget_text'];
$result = WidgetOpts_Snippets_Migration::migrate_selected(array(array('hash' => md5('is_home()'), 'title' => 'Test')));
expect(empty($result['errors']), 'Authorized migration completes');
expect($result['widgets_updated'] === 4, 'Only authorized published locations are counted');
expect(count($GLOBALS['wpdb']->writes) === 5, 'Authorized post and builder draft are updated');
foreach ($GLOBALS['wpdb']->writes as $sql) expect(strpos($sql, 'post_id = 2') === false && strpos($sql, 'ID = 2') === false, 'Unauthorized post is not updated');
expect($GLOBALS['options']['widget_text'] === $original_widget, 'Widget settings remain unchanged without access');

$GLOBALS['wpdb']->writes = array();
$result = WidgetOpts_Snippets_Migration::delete_legacy_code(md5('is_home()'));
expect(empty($result['errors']) && $result['widgets_updated'] === 4, 'Deletion affects authorized locations only');
expect(count($GLOBALS['wpdb']->writes) === 5, 'Deletion updates only authorized post and builder draft');
foreach ($GLOBALS['wpdb']->writes as $sql) expect(strpos($sql, 'post_id = 2') === false && strpos($sql, 'ID = 2') === false, 'Deletion does not update unauthorized post');
expect($GLOBALS['options']['widget_text'] === $original_widget, 'Deletion does not change unauthorized widget');

$update_blocks = new ReflectionMethod('WidgetOpts_Snippets_Migration', 'update_gutenberg_blocks');
$update_blocks->setAccessible(true);
$GLOBALS['wpdb']->writes = array();
$GLOBALS['editable_posts'] = array(1);
$GLOBALS['post_checks_before_revoke'] = 2;
$results = array('widgets_updated' => 0, 'errors' => array());
$args = array(array('is_home()' => 123), &$results);
$update_blocks->invokeArgs(null, $args);
expect(count($GLOBALS['wpdb']->writes) === 0 && $results['widgets_updated'] === 0 && count($results['errors']) === 1, 'Post access is rechecked before a block write');

$update_meta = new ReflectionMethod('WidgetOpts_Snippets_Migration', 'update_builder_meta');
$update_meta->setAccessible(true);
$GLOBALS['editable_posts'] = array(1);
$GLOBALS['revoke_on_meta_action'] = true;
$meta_saved = $update_meta->invoke(null, $GLOBALS['wpdb']->meta_data[0], '_elementor_data', 'changed');
expect(!$meta_saved && count($GLOBALS['wpdb']->writes) === 0, 'Builder access is rechecked after metadata hooks and before database writes');
$GLOBALS['revoke_on_meta_action'] = false;

$update_widgets = new ReflectionMethod('WidgetOpts_Snippets_Migration', 'update_classic_widgets');
$update_widgets->setAccessible(true);
$GLOBALS['can_edit_widgets'] = true;
$GLOBALS['widget_checks_before_revoke'] = 3;
$results = array('widgets_updated' => 0, 'errors' => array());
$args = array(array('is_home()' => 123), &$results);
$update_widgets->invokeArgs(null, $args);
expect($GLOBALS['options']['widget_text'] === $original_widget && $results['widgets_updated'] === 0 && count($results['errors']) === 1, 'Widget access is rechecked before a write and failed writes are not counted');

$GLOBALS['editable_posts'] = array();
expect(WidgetOpts_Snippets_Migration::collect_all_logic_codes_with_locations() === array(), 'No inaccessible locations or code are exposed');
$result = WidgetOpts_Snippets_Migration::delete_legacy_code(md5('is_home()'));
expect($result['widgets_updated'] === 0 && !empty($result['errors']), 'Deleting an inaccessible rule reports an error');
$result = WidgetOpts_Snippets_Migration::migrate_selected(array(array('hash' => md5('is_home()'), 'title' => 'Test')));
expect($result['widgets_updated'] === 0 && !empty($result['errors']), 'Migrating an inaccessible rule reports an error');
expect(WidgetOpts_Snippets_Migration::rescan_and_update_flag(), 'Shared migration flag still sees inaccessible rules');
expect($GLOBALS['options']['wopts_display_logic_migration_required'] === true, 'Global flag is not cleared by a restricted user');
expect(!WidgetOpts_Snippets_Migration::migrate(), 'Full migration does not report success when rules are inaccessible');
expect($GLOBALS['options']['widgetopts_snippets_migration']['status'] === 'failed', 'Restricted full migration reports failure');
$GLOBALS['can_edit_widgets'] = true;
$items = WidgetOpts_Snippets_Migration::collect_all_logic_codes_with_locations();
expect(count($items) === 1 && count($items[0]['locations']) === 1 && $items[0]['locations'][0]['type'] === 'classic_widget', 'Widget manager can scan widgets without post access');
$result = WidgetOpts_Snippets_Migration::migrate_selected(array(array('hash' => md5('is_home()'), 'title' => 'Test')));
expect($result['widgets_updated'] === 1 && empty($result['errors']), 'Widget manager can migrate widget rules');
$settings = $GLOBALS['options']['widget_text'][1]['extended_widget_opts-text-1']['class'];
expect($settings['logic_snippet_id'] === 123 && $settings['logic_backup'] === 'is_home()' && !isset($settings['logic']), 'Widget migration preserves the rule as a snippet and backup');
$GLOBALS['options']['widget_text'] = $original_widget;
$result = WidgetOpts_Snippets_Migration::delete_legacy_code(md5('is_home()'));
expect($result['widgets_updated'] === 1 && empty($result['errors']), 'Widget manager can delete widget rules');
expect(!isset($GLOBALS['options']['widget_text'][1]['extended_widget_opts-text-1']['class']['logic']), 'Authorized widget update is saved');
expect($GLOBALS['options']['wopts_display_logic_migration_required'] === true, 'Global flag retains inaccessible post rules');
$GLOBALS['options']['widget_text'] = $original_widget;
$GLOBALS['editable_posts'] = array(1, 2);
$items = WidgetOpts_Snippets_Migration::collect_all_logic_codes_with_locations();
expect(count($items) === 1 && count($items[0]['locations']) === 9, 'Fully authorized users retain all migration locations');

echo "Passed $checks migration permission checks.\n";
