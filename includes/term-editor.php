<?php

namespace Corsivo\Multilingual;

defined('ABSPATH') || exit;

function register_term_editor_hooks(): void
{
    add_action('admin_init', __NAMESPACE__ . '\initialize_term_editor');
    add_action('created_term', __NAMESPACE__ . '\save_term_translation_editor', 30, 3);
    add_action('edited_term', __NAMESPACE__ . '\save_term_translation_editor', 30, 3);
    add_filter('redirect_term_location', __NAMESPACE__ . '\redirect_term_translation_editor');
}

function initialize_term_editor(): void
{
    foreach (get_settings()['taxonomies'] as $taxonomy) {
        add_action($taxonomy . '_add_form_fields', __NAMESPACE__ . '\render_add_term_language');
        add_action($taxonomy . '_edit_form_fields', __NAMESPACE__ . '\render_edit_term_translations', 10, 2);
    }
    $taxonomy = isset($_POST['taxonomy']) && is_string($_POST['taxonomy']) ? sanitize_key($_POST['taxonomy']) : '';
    if (valid_term_editor_submission($taxonomy) && !empty($_POST['corsivo_term_language']) && is_string($_POST['corsivo_term_language'])) {
        set_current_language(sanitize_text_field(wp_unslash($_POST['corsivo_term_language'])));
    }
}

function valid_term_editor_submission(string $taxonomy): bool
{
    $object = get_taxonomy($taxonomy);

    return $object && in_array($taxonomy, get_settings()['taxonomies'], true)
        && current_user_can($object->cap->edit_terms)
        && !empty($_POST['_corsivo_term_nonce']) && is_string($_POST['_corsivo_term_nonce'])
        && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_corsivo_term_nonce'])), 'corsivo_term_editor_' . $taxonomy);
}

function render_term_language_select(string $language): void
{
    echo '<select id="corsivo-term-language" name="corsivo_term_language">';
    foreach (get_languages() as $code => $configuration) {
        echo '<option value="' . esc_attr($code) . '"' . selected($language, $code, false) . '>' . esc_html($configuration['name']) . '</option>';
    }
    echo '</select>';
}

function render_add_term_language(string $taxonomy): void
{
    wp_nonce_field('corsivo_term_editor_' . $taxonomy, '_corsivo_term_nonce');
    echo '<div class="form-field"><label for="corsivo-term-language">' . esc_html__('Language', 'corsivo-multilingual') . '</label>';
    render_term_language_select(current_language());
    echo '</div>';
}

function render_edit_term_translations(\WP_Term $term, string $taxonomy): void
{
    $language = object_language('term', $term->term_id);
    $translations = get_translations('term', $term->term_id);
    echo '<tr class="form-field"><th scope="row"><label for="corsivo-term-language">' . esc_html__('Language', 'corsivo-multilingual') . '</label></th><td>';
    wp_nonce_field('corsivo_term_editor_' . $taxonomy, '_corsivo_term_nonce');
    render_term_language_select($language);
    echo '</td></tr><tr class="form-field"><th scope="row">' . esc_html__('Translations', 'corsivo-multilingual') . '</th><td>';
    foreach (get_languages() as $code => $configuration) {
        if ($code === $language) {
            continue;
        }
        echo '<p><strong>' . esc_html($configuration['name']) . '</strong> ';
        if (!empty($translations[$code])) {
            echo '<a href="' . esc_url(get_edit_term_link($translations[$code], $taxonomy)) . '">' . esc_html__('Edit', 'corsivo-multilingual') . '</a>';
        } else {
            echo '<button class="button" name="corsivo_term_create" value="' . esc_attr($code) . '">' . esc_html__('Create translation', 'corsivo-multilingual') . '</button>';
        }
        echo '</p>';
    }
    if (count($translations) > 1) {
        echo '<p><button class="button" name="corsivo_term_unlink" value="1">' . esc_html__('Unlink this term', 'corsivo-multilingual') . '</button></p>';
    } else {
        echo '<p><label for="corsivo-term-link">' . esc_html__('Translation group: existing term ID', 'corsivo-multilingual') . '</label> <input type="number" min="1" id="corsivo-term-link" name="corsivo_term_link" value=""></p>';
    }
    echo '</td></tr>';
}

function create_term_translation(int $source_id, string $language)
{
    $source = get_term($source_id);
    if (!$source instanceof \WP_Term || !in_array($source->taxonomy, get_settings()['taxonomies'], true) || !is_valid_language($language)) {
        return new \WP_Error('corsivo_invalid_term_source', __('Choose a valid term and translation language.', 'corsivo-multilingual'));
    }
    $lock = acquire_object_translation_lock('term', $source_id);
    if (is_wp_error($lock)) {
        return $lock;
    }
    try {
        $existing = get_translations('term', $source_id)[$language] ?? 0;
        if ($existing) {
            return $existing;
        }
        $relationship = get_relationship('term', $source_id) ?? assign_language('term', $source_id, default_language());
        if (is_wp_error($relationship)) {
            return $relationship;
        }
        $parent = $source->parent ? (get_translations('term', (int) $source->parent)[$language] ?? 0) : 0;
        $created = insert_term($source->name, $source->taxonomy, $language, $relationship['translation_group'], [
            'slug' => $source->slug,
            'description' => $source->description,
            'parent' => $parent,
        ]);
        if (is_wp_error($created)) {
            return $created;
        }
        do_action('corsivo_multilingual_term_translation_created', $created['term_id'], $source_id, $language);

        return (int) $created['term_id'];
    } finally {
        release_translation_lock($lock);
    }
}

function unlink_term_translation(int $term_id)
{
    global $wpdb;

    $previous = get_relationship('term', $term_id);
    if (!$previous || count(get_translations('term', $term_id)) < 2) {
        return true;
    }
    $updated = $previous;
    $updated['translation_group'] = wp_generate_uuid4();
    $written = $wpdb->update(relationship_table(), ['translation_group' => $updated['translation_group']], [
        'object_type' => 'term', 'object_id' => $term_id, 'translation_group' => $previous['translation_group'],
    ], ['%s'], ['%s', '%d', '%s']);
    if (!$written) {
        return new \WP_Error('corsivo_term_unlink_failed', __('The term relationship changed. Reload and try again.', 'corsivo-multilingual'));
    }
    invalidate_relationship_cache('term', $term_id, $previous['translation_group']);
    do_action('corsivo_multilingual_relationship_changed', $updated, $previous);

    return true;
}

function save_term_translation_editor(int $term_id, int $taxonomy_id, string $taxonomy): void
{
    static $saving = false;
    if ($saving) {
        return;
    }
    $saving = true;
    try {
        save_term_translation_editor_fields($term_id, $taxonomy);
    } finally {
        $saving = false;
    }
}

function save_term_translation_editor_fields(int $term_id, string $taxonomy): void
{
    if (!valid_term_editor_submission($taxonomy) || !current_user_can('edit_term', $term_id) || !isset($_POST['corsivo_term_language']) || !is_string($_POST['corsivo_term_language'])) {
        return;
    }
    $language = sanitize_text_field(wp_unslash($_POST['corsivo_term_language']));
    $group = null;
    if (!empty($_POST['corsivo_term_link'])) {
        $source_id = absint($_POST['corsivo_term_link']);
        $source = get_term($source_id);
        if (!$source instanceof \WP_Term || $source->taxonomy !== $taxonomy || !current_user_can('edit_term', $source_id) || count(get_translations('term', $term_id)) > 1) {
            save_translation_editor_notice(__('Choose a term in the same taxonomy and unlink the current term before changing groups.', 'corsivo-multilingual'));
            return;
        }
        $source_relationship = get_relationship('term', $source_id) ?? assign_language('term', $source_id, default_language());
        if (is_wp_error($source_relationship)) {
            save_translation_editor_notice($source_relationship->get_error_message());
            return;
        }
        $group = $source_relationship['translation_group'];
    }
    $assigned = assign_language('term', $term_id, $language, $group);
    if (is_wp_error($assigned)) {
        save_translation_editor_notice($assigned->get_error_message());
        return;
    }
    if (!empty($_POST['corsivo_term_unlink'])) {
        $result = unlink_term_translation($term_id);
    } elseif (!empty($_POST['corsivo_term_create']) && is_string($_POST['corsivo_term_create'])) {
        if (!current_user_can(get_taxonomy($taxonomy)->cap->manage_terms)) {
            save_translation_editor_notice(__('You cannot create terms in this taxonomy.', 'corsivo-multilingual'));
            return;
        }
        $result = create_term_translation($term_id, sanitize_text_field(wp_unslash($_POST['corsivo_term_create'])));
        if (!is_wp_error($result)) {
            $GLOBALS['corsivo_term_editor_redirect'] = get_edit_term_link($result, $taxonomy);
        }
    } else {
        return;
    }
    if (is_wp_error($result)) {
        save_translation_editor_notice($result->get_error_message());
    }
}

function redirect_term_translation_editor(string $location): string
{
    return $GLOBALS['corsivo_term_editor_redirect'] ?? $location;
}
