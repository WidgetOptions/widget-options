<?php
/**
 * Protect inline Display Logic at request and storage boundaries.
 * PHP expressions and their validator are intentionally unchanged.
 */

function widgetopts_inline_logic_hashes($value, $include_kses_form = false) {
    $hashes = array();
    $kses_forms = array();
    $changed = false;
    $collect = static function ($logic, $field) use (&$hashes, &$kses_forms, $include_kses_form) {
        $hashes[hash('sha256', $field . "\0" . $logic)] = $logic;
        if ($include_kses_form) {
            // WordPress sanitizes post content before the storage filter runs.
            // Recognize its escaped form and restore the original saved rule.
            $escaped = wp_kses_post($logic);
            if ($escaped !== '' && $escaped !== $logic) {
                $kses_forms[hash('sha256', $field . "\0" . $escaped)] = $logic;
            }
        }
        return $logic;
    };
    return widgetopts_rest_scrub_legacy_logic($value, $changed, $collect) ? $hashes + $kses_forms : null;
}

function widgetopts_preserve_inline_logic($hashes) {
    return static function ($logic, $field) use ($hashes) {
        return $hashes[hash('sha256', $field . "\0" . $logic)] ?? '';
    };
}

function widgetopts_blocks_collect_logic_hashes(array $blocks, array &$out) {
    $changed = false;
    widgetopts_strip_logic_from_blocks($blocks, $changed, static function ($logic) use (&$out) {
        $out[hash('sha256', $logic)] = true;
        return $logic;
    });
}

function widgetopts_get_post_logic_allowlist($post_id) {
    return $post_id > 0
        ? widgetopts_inline_logic_hashes(get_post_field('post_content', $post_id, 'raw'), !current_user_can('unfiltered_html'))
        : array();
}

// Builders and string-typed block attributes can contain nested JSON. Preserve
// objects, arrays and original bytes unless an executable field changes.
function widgetopts_rest_scrub_legacy_logic(&$value, &$modified, $filter = null, $depth = 0, $options = false) {
    if ($depth > 64) {
        return false;
    }
    if (is_string($value)) {
        $trimmed = ltrim($value);
        if ($trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[')) {
            $decoded = json_decode($value);
            if (is_array($decoded) || is_object($decoded)) {
                $changed = false;
                if (!widgetopts_rest_scrub_legacy_logic($decoded, $changed, $filter, $depth + 1, $options)) {
                    return false;
                }
                if ($changed) {
                    $encoded = wp_json_encode($decoded, JSON_HEX_TAG);
                    if ($encoded === false) {
                        return false;
                    }
                    $value = $encoded;
                    $modified = true;
                }
                return true;
            }
        }
        if (strpos($value, '<!--') !== false || strpos($value, '[siteorigin_widget') !== false) {
            $changed = false;
            try {
                $content = widgetopts_strip_logic_from_content($value, $changed, $filter, $depth + 1);
            } catch (\Throwable $error) {
                return false;
            }
            if ($changed) {
                $value = $content;
                $modified = true;
            }
        }
        return true;
    }
    if (!is_array($value) && !is_object($value)) {
        return true;
    }

    $items = is_object($value) ? get_object_vars($value) : $value;
    foreach ($items as $key => $item) {
        $changed = false;
        $name = (string) $key;
        $inline_field = $name === 'widgetopts_logic' || $name === 'widgetopts_settings_logic'
            || ($options && $name === 'logic');
        if ($inline_field && (is_array($item) || is_object($item))) {
            return false;
        }
        if ($inline_field && is_string($item) && $item !== '') {
            $replacement = $filter ? $filter($item, $name) : '';
            $changed = $replacement !== $item;
            $item = $replacement;
        } else {
            $owned = preg_match('/^extended_widget_opts(?:_block|-[a-zA-Z0-9_-]+)?$/D', $name);
            // Never treat another plugin's class.logic as executable PHP.
            $nested_options = $owned || ($options && $name === 'class');
            if (!widgetopts_rest_scrub_legacy_logic($item, $changed, $filter, $depth + 1, $nested_options)) {
                return false;
            }
        }
        if ($changed) {
            $modified = true;
            if ($item !== $items[$key] && !widgetopts_rest_set_scrubbed_value($value, $key, $item)) {
                return false;
            }
        }
    }
    return true;
}

// SiteOrigin can render a layout widget from its shortcode's HTML-encoded settings.
function widgetopts_scrub_siteorigin_shortcodes($content, &$modified, $filter, $depth) {
    if (strpos($content, '[siteorigin_widget') === false) {
        return $content;
    }

    $result = preg_replace_callback('/' . get_shortcode_regex(array('siteorigin_widget')) . '/s',
        static function ($match) use (&$modified, $filter, $depth) {
            if (($match[1] === '[' && $match[6] === ']') || empty($match[5])
                || !preg_match('/value="([^"]*)"/', $match[5], $value, PREG_OFFSET_CAPTURE)) {
                return $match[0];
            }

            // Follow SiteOrigin_Panels_Widget_Shortcode::decode_data().
            list($encoded, $offset) = $value[1];
            $settings = json_decode(html_entity_decode($encoded, ENT_QUOTES), true);
            if (!is_array($settings)) {
                return $match[0];
            }

            $changed = false;
            if (!widgetopts_rest_scrub_legacy_logic($settings, $changed, $filter, $depth + 1)) {
                throw new \RuntimeException('Cannot sanitize SiteOrigin shortcode settings.');
            }
            if (!$changed) {
                return $match[0];
            }

            $json = wp_json_encode($settings, JSON_HEX_TAG);
            if ($json === false) {
                throw new \RuntimeException('Cannot encode SiteOrigin shortcode settings.');
            }
            $modified = true;
            $body = substr_replace($match[5], esc_textarea($json), $offset, strlen($encoded));
            return $match[1] . '[' . $match[2] . $match[3] . ']' . $body . '[/' . $match[2] . ']' . $match[6];
        }, $content);

    if ($result === null) {
        throw new \RuntimeException('Cannot parse SiteOrigin shortcode settings.');
    }
    return $result;
}

function widgetopts_rest_scrub_extended_widget_opts(&$container, &$modified, $filter = null, $depth = 0) {
    return widgetopts_rest_scrub_legacy_logic($container, $modified, $filter, $depth, true);
}

// REST sanitizers may return enum/readonly objects; leave unchanged data alone.
function widgetopts_rest_set_scrubbed_value(&$container, $key, $value) {
    if (is_array($container)) {
        $container[$key] = $value;
        return true;
    }
    try {
        $container->$key = $value;
        return $container->$key === $value;
    } catch (\Throwable $error) {
        return false;
    }
}

function widgetopts_is_rest_block_renderer_handler($handler) {
    $callback = $handler['callback'] ?? null;
    return is_array($callback)
        && ($callback[0] ?? null) instanceof WP_REST_Block_Renderer_Controller
        && ($callback[1] ?? null) === 'get_item';
}

// Clean request data before a builder can render it, including during saves.
add_filter('rest_request_before_callbacks', function ($response, $handler, $request) {
    if ($response !== null || !($request instanceof WP_REST_Request) || current_user_can('manage_options')) {
        return $response;
    }
    if (in_array($request->get_method(), array('GET', 'HEAD', 'OPTIONS'), true)
        && !widgetopts_is_rest_block_renderer_handler($handler)
        && !$request->is_json_content_type()) {
        return $response;
    }

    $callback = $handler['callback'] ?? null;
    $post_write = is_array($callback) && ($callback[0] ?? null) instanceof WP_REST_Posts_Controller
        && in_array($callback[1] ?? null, array('create_item', 'update_item'), true);
    $post_id = $post_write && $callback[1] === 'update_item' ? (int) $request['id'] : 0;
    $saved = $post_id && current_user_can('edit_post', $post_id) ? widgetopts_get_post_logic_allowlist($post_id) : array();
    $preserve = widgetopts_preserve_inline_logic($saved);

    foreach ($request->get_params() as $key => $value) {
        $changed = false;
        $builder_meta = array();
        if ($post_write && $key === 'meta' && is_array($value)) {
            // The metadata guard compares rules by node and rejects changes.
            $builder_meta = array_filter($value, 'widgetopts_is_builder_layout_meta', ARRAY_FILTER_USE_KEY);
            $value = array_diff_key($value, $builder_meta);
        }
        $filter = $post_write && in_array($key, array('content', 'description'), true) ? $preserve : null;
        $wrapped = array($key => $value);
        if (!widgetopts_rest_scrub_legacy_logic($wrapped, $changed, $filter)) {
            return new WP_Error('widgetopts_immutable_logic',
                __('Cannot remove inline Display Logic from the request.', 'widget-options'), array('status' => 400));
        }
        $value = $wrapped[$key];
        if ($builder_meta) {
            $value += $builder_meta;
        }
        if ($changed) {
            $request->set_param($key, $value);
        }
    }
    return $response;
}, 10, 3);

// Read the persisted metadata rather than overlays used by builder previews.
function widgetopts_get_saved_builder_layout($post_id, $key) {
    $cache = update_meta_cache('post', array($post_id));
    return isset($cache[$post_id][$key][0]) ? maybe_unserialize($cache[$post_id][$key][0]) : '';
}

// SiteOrigin's front-end Live Editor and builder AJAX actions can render JSON
// before a post or its builder metadata has been saved.
function widgetopts_guard_siteorigin_preview($data_field, $id_field) {
    if (!isset($_POST[$data_field]) || !is_string($_POST[$data_field]) || current_user_can('manage_options')) {
        return;
    }

    $saved = array();
    $post_id = $id_field && isset($_POST[$id_field]) && is_scalar($_POST[$id_field]) ? absint($_POST[$id_field]) : 0;
    if ($post_id && current_user_can('edit_post', $post_id)) {
        $saved[] = widgetopts_get_saved_builder_layout($post_id, 'panels_data');
        $saved[] = get_post_field('post_content', $post_id, 'raw');
    }

    $value = wp_unslash($_POST[$data_field]);
    $changed = false;
    $preserve = widgetopts_preserve_inline_logic(widgetopts_inline_logic_hashes($saved));
    if (!widgetopts_rest_scrub_legacy_logic($value, $changed, $preserve)) {
        $value = '{}';
        $changed = true;
    }
    if ($changed) {
        $_POST[$data_field] = wp_slash($value);
    }
}

add_action('init', function () {
    if (isset($_POST['live_editor_panels_data']) && class_exists('SiteOrigin_Panels') && SiteOrigin_Panels::is_live_editor()) {
        widgetopts_guard_siteorigin_preview('live_editor_panels_data', 'live_editor_post_ID');
    }
}, 0);

foreach (array('so_panels_builder_content', 'so_panels_builder_content_json') as $action) {
    add_action('wp_ajax_' . $action, function () {
        widgetopts_guard_siteorigin_preview('panels_data', 'post_id');
    }, 0);
}
add_action('wp_ajax_so_panels_layout_block_preview', function () {
    widgetopts_guard_siteorigin_preview('panelsData', null);
}, 0);
add_action('wp_ajax_so_panels_live_editor_preview', function () {
    widgetopts_guard_siteorigin_preview('live_editor_panels_data', 'live_editor_post_ID');
}, 0);

// Classic widgets, block widgets and Customizer saves share this boundary.
add_filter('widget_update_callback', function ($instance, $new_instance, $old_instance) {
    if ($instance === false || current_user_can('manage_options')) {
        return $instance;
    }
    $changed = false;
    $preserve = widgetopts_preserve_inline_logic(widgetopts_inline_logic_hashes($old_instance));
    if (!widgetopts_rest_scrub_legacy_logic($instance, $changed, $preserve)) {
        return false;
    }
    return $instance;
}, 1000, 3);
