<?php

/**
 * Handle compatibility with Pagebuilder by SiteOrigin Plugin
 *
 * Process AJAX actions.
 *
 * @copyright   Copyright (c) 2016, Jeffrey Carandang
 * @since       3.0
 */
// Exit if accessed directly
if (! defined('ABSPATH')) exit;

if (!function_exists('widgetopts_siteorigin_panels_data')) {
    add_filter('siteorigin_panels_data', 'widgetopts_siteorigin_panels_data', 10, 4);
    function widgetopts_siteorigin_panels_data($panels_data, $post_id)
    {
        global $widget_options;
        if (!is_admin()) {
            if (isset($panels_data['widgets']) && !empty($panels_data['widgets']) && is_array($panels_data['widgets'])) {

                global $current_user;

                foreach ($panels_data['widgets'] as $key => $widgets) {
                    if (isset($widgets['extended_widget_opts']) && !empty($widgets['extended_widget_opts'])) {

                        if (isset($panels_data['widgets'][$key]) && 'activate' == $widget_options['logic']) {
                            // New snippet-based system
                            if (isset($widgets['extended_widget_opts']['class']['logic_snippet_id']) && !empty($widgets['extended_widget_opts']['class']['logic_snippet_id'])) {
                                $snippet_id = $widgets['extended_widget_opts']['class']['logic_snippet_id'];
                                if (class_exists('WidgetOpts_Snippets_API')) {
                                    $result = WidgetOpts_Snippets_API::execute_snippet($snippet_id);
                                    if ($result === false) {
                                        unset($panels_data['widgets'][$key]);
                                    }
                                }
                            }
                            // Legacy support for old inline logic
                            elseif (isset($widgets['extended_widget_opts']['class']['logic']) && !empty($widgets['extended_widget_opts']['class']['logic'])) {
                                // Flag that legacy migration is needed
                                if (!get_option('wopts_display_logic_migration_required', false)) {
                                    update_option('wopts_display_logic_migration_required', true);
                                }

                                $display_logic = stripslashes(trim($widgets['extended_widget_opts']['class']['logic']));
                                $display_logic = apply_filters('widget_options_logic_override', $display_logic);
                                if ($display_logic === false) {
                                    unset($panels_data['widgets'][$key]);
                                }
                                if ($display_logic === true) {
                                    // return true;
                                }
                                $display_logic = htmlspecialchars_decode($display_logic, ENT_QUOTES);
                                try {
                                    if (!widgetopts_safe_eval_trusted($display_logic)) {
                                        unset($panels_data['widgets'][$key]);
                                    }
                                } catch (ParseError $e) {
                                    unset($panels_data['widgets'][$key]);
                                }
                            }
                        }
                    }
                }
            }
        }
        return $panels_data;
    }
}

// SiteOrigin rebuilds edited widget instances from the form. Restore legacy
// logic from the saved layout after that step, before the metadata write.
add_filter('siteorigin_panels_data_pre_save', 'widgetopts_siteorigin_restore_saved_logic', 10, 3);
function widgetopts_siteorigin_restore_saved_logic($layout, $post, $post_id) {
    if (!$post_id || !current_user_can('edit_post', $post_id)) {
        return $layout;
    }
    $saved = widgetopts_get_saved_builder_layout($post_id, 'panels_data');
    widgetopts_siteorigin_restore_widget_logic($layout, $saved);
    return $layout;
}

// A duplicated or missing ID cannot identify the original widget.
function widgetopts_siteorigin_widget_indexes(array $widgets) {
    $indexes = array();
    foreach ($widgets as $index => $widget) {
        $id = $widget['panels_info']['widget_id'] ?? null;
        if ((is_string($id) || is_int($id)) && !empty($id)) {
            $indexes[$id] = array_key_exists($id, $indexes) ? null : $index;
        }
    }
    return $indexes;
}

function widgetopts_siteorigin_restore_widget_logic(&$layout, $saved, $depth = 0) {
    if ($depth > 32 || !is_array($layout['widgets'] ?? null)) {
        return;
    }
    $saved = is_string($saved) ? json_decode($saved, true) : $saved;
    if (empty($saved['widgets']) || !is_array($saved['widgets'])) {
        return;
    }

    $saved_indexes = widgetopts_siteorigin_widget_indexes($saved['widgets']);
    foreach (widgetopts_siteorigin_widget_indexes($layout['widgets']) as $id => $index) {
        if ($index === null || !isset($saved_indexes[$id])) {
            continue;
        }

        $old = $saved['widgets'][$saved_indexes[$id]];
        $widget = &$layout['widgets'][$index];
        $class_name = $widget['panels_info']['class'] ?? '';
        if (!is_string($class_name) || $class_name === '' || $class_name !== ($old['panels_info']['class'] ?? '')
            || $widget['panels_info']['widget_id'] !== $old['panels_info']['widget_id']) {
            unset($widget);
            continue;
        }

        $logic = $old['extended_widget_opts']['class']['logic'] ?? '';
        $class = $widget['extended_widget_opts']['class'] ?? array();
        if (is_string($logic) && $logic !== '' && is_array($widget['extended_widget_opts'] ?? null) && is_array($class)
            && empty($old['extended_widget_opts']['class']['logic_snippet_id'])
            && ($class['logic'] ?? '') === '' && empty($class['logic_cleared']) && empty($class['logic_snippet_id'])) {
            $widget['extended_widget_opts']['class']['logic'] = $logic;
        }

        if (is_array($widget['panels_data'] ?? null)) {
            widgetopts_siteorigin_restore_widget_logic($widget['panels_data'], $old['panels_data'] ?? null, $depth + 1);
        }
        unset($widget);
    }
}

/**
 * Clear obsolete legacy fields during administrator saves and migration.
 * The common builder metadata filter protects writes from other users.
 *
 * @since 5.1
 */
if (!function_exists('widgetopts_siteorigin_protect_logic_on_save')) {
    add_filter('update_post_metadata', 'widgetopts_siteorigin_protect_logic_on_save', 10, 5);
    add_filter('add_post_metadata', 'widgetopts_siteorigin_protect_logic_on_save', 10, 5);
    function widgetopts_siteorigin_protect_logic_on_save($check, $object_id, $meta_key, $meta_value, $prev_value) {
        if ($meta_key !== 'panels_data') return $check;
        if (class_exists('WidgetOpts_Snippets_Migration', false)) {
            $migration = WidgetOpts_Snippets_Migration::check_panels_migration_update($object_id, $meta_value, $prev_value);
            if ($migration !== null) return $migration ? $check : false;
        }
        if ($check !== null) return $check;

        static $processing = false;
        if ($processing || $check !== null || !current_user_can('manage_options')) return $check;

        // Check new data
        // Never unserialize request data (PHP object injection); see
        // widgetopts_protect_panels_data_meta().
        if (!is_array($meta_value) || empty($meta_value['widgets'])) return $check;
        $new_data = $meta_value;

        $modified = false;
        foreach ($new_data['widgets'] as &$widget) {
            if (!isset($widget['extended_widget_opts']['class'])) continue;

            $cls = &$widget['extended_widget_opts']['class'];
            $wopt_ver = isset($cls['wopt_version']) ? $cls['wopt_version'] : '';
            $has_snippet = !empty($cls['logic_snippet_id']);
            $has_legacy = !empty($cls['logic']);

            // If wopt_version >= 4.2: legacy logic is obsolete — clear it
            if ($wopt_ver !== '' && version_compare($wopt_ver, '4.2', '>=')) {
                if ($has_legacy) {
                    $cls['logic'] = '';
                    $modified = true;
                }
                unset($cls);
                continue;
            }

            // Auto-clear legacy logic if snippet_id is already set (migration done)
            if ($has_snippet && $has_legacy) {
                $cls['logic'] = '';
                $cls['wopt_version'] = WIDGETOPTS_VERSION;
                $modified = true;
                unset($cls);
                continue;
            }

            // User intentionally cleared legacy logic via Clear button
            if (!empty($cls['logic_cleared'])) {
                $cls['logic'] = '';
                unset($cls['logic_cleared']);
                $cls['wopt_version'] = WIDGETOPTS_VERSION;
                $modified = true;
                unset($cls);
                continue;
            }

            unset($cls);
        }

        if ($modified) {
            $processing = true;
            update_post_meta($object_id, 'panels_data', $new_data);
            $processing = false;
            return true; // Short-circuit original update
        }

        return $check;
    }
}

if (!function_exists('widgetopts_siteorigin_panels_widget_classes')) {
    add_filter('siteorigin_panels_widget_classes', 'widgetopts_siteorigin_panels_widget_classes', 10, 4);
    function widgetopts_siteorigin_panels_widget_classes($classes, $widget, $instance, $widget_info)
    {
        if (isset($instance['extended_widget_opts'])) {
            global $widget_options;

            $get_classes    = widgetopts_classes_generator($instance['extended_widget_opts'], $widget_options, $widget_options['settings'], true);
            $get_classes[]  = 'widgetopts-SO';

            $classes = apply_filters('widgetopts_siteorigin_panels_widget_classes', array_merge($classes, $get_classes), $widget_info);
        }

        return $classes;
    }
}
