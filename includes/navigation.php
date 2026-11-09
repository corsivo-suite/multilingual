<?php

namespace Corsivo\Multilingual;

defined('ABSPATH') || exit;

function register_navigation_hooks(): void
{
    add_filter('theme_mod_nav_menu_locations', __NAMESPACE__ . '\translated_menu_locations');
    add_filter('wp_get_nav_menu_items', __NAMESPACE__ . '\translated_menu_items', 20);
    add_filter('privacy_policy_url', __NAMESPACE__ . '\translated_privacy_policy_url', 20, 2);
    add_filter('render_block_data', __NAMESPACE__ . '\translated_runtime_block', 20);
    add_filter('pre_get_block_template', __NAMESPACE__ . '\translated_block_template', 20, 3);
    add_filter('pre_get_block_templates', __NAMESPACE__ . '\translated_block_templates', 20, 3);
    add_action('pre_get_posts', __NAMESPACE__ . '\prepare_public_template_query', 10);
    add_action('admin_notices', __NAMESPACE__ . '\render_menu_language_assignments');
    add_action('admin_post_corsivo_multilingual_menus', __NAMESPACE__ . '\save_menu_language_assignments');
}

function translated_privacy_policy_url(string $url, int $policy_page_id): string
{
    if ($url === '' || !$policy_page_id || !is_frontend_language_request()
        || !in_array('page', get_settings()['post_types'], true) || get_post_type($policy_page_id) !== 'page') {
        return $url;
    }
    $translated_id = get_translations('post', $policy_page_id)[current_language()] ?? 0;
    if (!$translated_id || !is_post_publicly_viewable($translated_id) || get_post_field('post_password', $translated_id) !== '') {
        return $url;
    }
    $translated_url = get_permalink($translated_id);

    return is_string($translated_url) && $translated_url !== '' ? $translated_url : $url;
}

function translated_menu_locations($locations)
{
    if (!is_frontend_language_request()) {
        return $locations;
    }
    $locations = (array) $locations;
    $assignments = (array) get_option('corsivo_multilingual_menus', []);
    foreach (get_registered_nav_menus() as $location => $label) {
        if (isset($assignments[$location][current_language()])) {
            $locations[$location] = (int) $assignments[$location][current_language()];
        }
    }

    return $locations;
}

function translated_menu_items(array $items): array
{
    if (!is_frontend_language_request()) {
        return $items;
    }
    $objects = ['post' => [], 'term' => []];
    foreach ($items as $item) {
        if (in_array($item->type, ['post_type', 'taxonomy'], true)) {
            $objects[$item->type === 'taxonomy' ? 'term' : 'post'][] = (int) $item->object_id;
        }
    }
    foreach ($objects as $type => $ids) {
        prime_translation_groups($type, $ids);
        $translated_ids = [];
        foreach ($ids as $id) {
            $translated = get_translations($type, $id)[current_language()] ?? 0;
            if ($translated) {
                $translated_ids[] = $translated;
            }
        }
        if ($type === 'post') {
            _prime_post_caches($translated_ids, false, false);
        } else {
            _prime_term_caches($translated_ids, false);
        }
    }
    $translated_items = [];
    $removed = [];
    foreach ($items as $item) {
        if (!in_array($item->type, ['post_type', 'taxonomy'], true)) {
            $translated_items[] = $item;
            continue;
        }
        $type = $item->type === 'taxonomy' ? 'term' : 'post';
        $configured = get_settings()[$type === 'term' ? 'taxonomies' : 'post_types'];
        if (!in_array($item->object, $configured, true)) {
            $translated_items[] = $item;
            continue;
        }
        $translated_id = get_translations($type, (int) $item->object_id)[current_language()] ?? 0;
        if ($type === 'post' && $translated_id && !is_post_publicly_viewable($translated_id)) {
            $translated_id = 0;
        }
        if (!$translated_id) {
            if (apply_filters('corsivo_multilingual_menu_missing_translation', 'hide', $item, current_language()) === 'hide') {
                $removed[] = (int) $item->ID;
                continue;
            }
            $translated_items[] = $item;
            continue;
        }
        $translated = clone $item;
        $url = $type === 'term' ? get_term_link($translated_id) : get_permalink($translated_id);
        if (!is_wp_error($url) && $url) {
            $original_title = $type === 'term' ? get_term_field('name', (int) $item->object_id) : get_post_field('post_title', (int) $item->object_id);
            if ($item->title === $original_title) {
                $translated->title = $type === 'term' ? get_term_field('name', $translated_id) : get_post_field('post_title', $translated_id);
            }
            $translated->object_id = (string) $translated_id;
            $translated->url = $url;
        }
        $translated_items[] = $translated;
    }
    do {
        $count = count($removed);
        $translated_items = array_filter($translated_items, static function ($item) use (&$removed) {
            if (in_array((int) $item->menu_item_parent, $removed, true)) {
                $removed[] = (int) $item->ID;
                return false;
            }
            return true;
        });
    } while (count($removed) > $count);

    return array_values($translated_items);
}

function translated_runtime_block(array $block): array
{
    if (!is_frontend_language_request()) {
        return $block;
    }
    if (in_array($block['blockName'] ?? '', ['core/block', 'core/navigation', 'core/navigation-link', 'core/navigation-submenu'], true)) {
        return translated_block_references([$block], current_language(), true)[0];
    }
    if (($block['blockName'] ?? '') === 'core/template-part' && !empty($block['attrs']['slug'])
        && in_array('wp_template_part', get_settings()['post_types'], true)) {
        $theme = $block['attrs']['theme'] ?? get_stylesheet();
        $template = translated_block_template(null, $theme . '//' . $block['attrs']['slug'], 'wp_template_part');
        if ($template && !empty($template->wp_id)) {
            $block['attrs']['slug'] = get_post_field('post_name', $template->wp_id);
        }
    }

    return $block;
}

function translated_block_template($template, string $id, string $template_type)
{
    if ($template !== null || !is_frontend_language_request() || !translated_template_type($template_type)) {
        return $template;
    }
    $parts = explode('//', $id, 2);
    if (count($parts) !== 2 || !$parts[0] || !$parts[1]) {
        return null;
    }
    [$theme, $slug] = $parts;
    $posts = get_posts([
        'post_type' => $template_type,
        'post_status' => 'publish',
        'post_name__in' => [$slug],
        'posts_per_page' => -1,
        'corsivo_language' => 'all',
        'tax_query' => [['taxonomy' => 'wp_theme', 'field' => 'name', 'terms' => $theme]],
    ]);
    usort($posts, static fn($left, $right) => (object_language('post', $right->ID) === current_language()) <=> (object_language('post', $left->ID) === current_language()));
    foreach ($posts as $post) {
        $source = _build_block_template_result_from_post($post);
        if (!is_wp_error($source)) {
            $translated = translated_template_result($source, $template_type);
            if ($translated) {
                return $translated;
            }
        }
    }

    return null;
}

function translated_template_type(string $post_type): bool
{
    return in_array($post_type, ['wp_template', 'wp_template_part'], true) && in_array($post_type, get_settings()['post_types'], true);
}

function prepare_public_template_query(\WP_Query $query): void
{
    $post_type = $query->get('post_type');
    if (is_frontend_language_request() && is_string($post_type) && translated_template_type($post_type)) {
        $query->set('post_status', 'publish');
    }
}

function translated_template_result($template, string $template_type)
{
    if (empty($template->wp_id)) {
        return $template;
    }
    $translated_id = get_translations('post', (int) $template->wp_id)[current_language()] ?? 0;
    if (!$translated_id && object_language('post', (int) $template->wp_id) === current_language()) {
        $translated_id = (int) $template->wp_id;
    }
    $post = $translated_id ? get_post($translated_id) : null;
    if (!$post || $post->post_status !== 'publish' || $post->post_type !== $template_type || !has_term($template->theme, 'wp_theme', $post)) {
        return null;
    }
    $translated = _build_block_template_result_from_post($post);
    if (is_wp_error($translated)) {
        return null;
    }
    $translated->id = $template->id;
    $translated->slug = $template->slug;
    $translated->is_custom = $template->is_custom;

    return $translated;
}

function translated_block_templates($templates, array $query, string $template_type)
{
    if ($templates !== null || !is_frontend_language_request() || !translated_template_type($template_type)) {
        return $templates;
    }
    $include_languages = static function (\WP_Query $posts) use ($template_type) {
        if ($posts->get('post_type') === $template_type) {
            $posts->set('corsivo_language', 'all');
            $posts->set('posts_per_page', -1);
        }
    };
    remove_filter('pre_get_block_templates', __NAMESPACE__ . '\translated_block_templates', 20);
    add_action('pre_get_posts', $include_languages, 19);
    try {
        $templates = get_block_templates($query, $template_type);
    } finally {
        remove_action('pre_get_posts', $include_languages, 19);
        add_filter('pre_get_block_templates', __NAMESPACE__ . '\translated_block_templates', 20, 3);
    }
    usort($templates, static function ($left, $right) {
        $priority = static fn($template) => !empty($template->wp_id) && object_language('post', (int) $template->wp_id) === default_language() ? 0 : 1;
        return $priority($left) <=> $priority($right);
    });
    $translated = [];
    $included = [];
    foreach ($templates as $template) {
        $result = translated_template_result($template, $template_type);
        if ($result && (empty($result->wp_id) || !isset($included[$result->wp_id]))) {
            $translated[$result->id] = $result;
            if (!empty($result->wp_id)) {
                $included[$result->wp_id] = true;
            }
        } elseif (!$result && $template->source === 'custom') {
            $fallback = get_block_file_template($template->id, $template_type);
            if ($fallback && !isset($translated[$fallback->id])) {
                $translated[$fallback->id] = $fallback;
            }
        }
    }

    return array_values($translated);
}

function render_menu_language_assignments(): void
{
    $screen = get_current_screen();
    $locations = get_registered_nav_menus();
    if (!$screen || $screen->id !== 'nav-menus' || !$locations || !current_user_can('edit_theme_options')) {
        return;
    }
    $assignments = (array) get_option('corsivo_multilingual_menus', []);
    $menus = wp_get_nav_menus();
    echo '<details class="notice notice-info"><summary>' . esc_html__('Menu locations by language', 'corsivo-multilingual') . '</summary><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
    wp_nonce_field('corsivo_multilingual_menus');
    echo '<input type="hidden" name="action" value="corsivo_multilingual_menus">';
    foreach ($locations as $location => $label) {
        echo '<fieldset><legend><strong>' . esc_html($label) . '</strong></legend>';
        foreach (get_languages() as $language => $configuration) {
            echo '<p><label>' . esc_html($configuration['name']) . ' <select name="corsivo_menus[' . esc_attr($location) . '][' . esc_attr($language) . ']"><option value="">' . esc_html__('Use native assignment', 'corsivo-multilingual') . '</option><option value="0"' . selected($assignments[$location][$language] ?? '', '0', false) . '>' . esc_html__('No menu', 'corsivo-multilingual') . '</option>';
            foreach ($menus as $menu) {
                echo '<option value="' . esc_attr((string) $menu->term_id) . '"' . selected($assignments[$location][$language] ?? '', (string) $menu->term_id, false) . '>' . esc_html($menu->name) . '</option>';
            }
            echo '</select></label></p>';
        }
        echo '</fieldset>';
    }
    submit_button(__('Save language assignments', 'corsivo-multilingual'), 'secondary');
    echo '</form></details>';
}

function save_menu_language_assignments(): void
{
    if (!current_user_can('edit_theme_options')) {
        wp_die(esc_html__('You cannot change menu locations.', 'corsivo-multilingual'), '', ['response' => 403]);
    }
    check_admin_referer('corsivo_multilingual_menus');
    $submitted = isset($_POST['corsivo_menus']) && is_array($_POST['corsivo_menus']) ? wp_unslash($_POST['corsivo_menus']) : [];
    $assignments = [];
    foreach (get_registered_nav_menus() as $location => $label) {
        foreach (get_languages() as $language => $configuration) {
            $value = $submitted[$location][$language] ?? '';
            if (!is_scalar($value) || $value === '') {
                continue;
            }
            $menu_id = absint($value);
            if (!$menu_id || wp_get_nav_menu_object($menu_id)) {
                $assignments[$location][$language] = $menu_id;
            }
        }
    }
    update_option('corsivo_multilingual_menus', $assignments, false);
    wp_safe_redirect(admin_url('nav-menus.php?locations=1'));
    exit;
}
