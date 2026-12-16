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
    if (count(get_languages()) < 2) {
        return;
    }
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

function render_add_term_language(string $taxonomy): void
{
    $language = admin_new_language();
    wp_nonce_field('corsivo_term_editor_' . $taxonomy, '_corsivo_term_nonce', false);
    echo '<input type="hidden" name="corsivo_language" value="' . esc_attr(admin_content_language()) . '">';
    echo '<input type="hidden" name="corsivo_term_language" value="' . esc_attr($language) . '">';
    echo '<div class="form-field">' . esc_html__('Content language', 'corsivo-multilingual') . ' <strong>' . esc_html(admin_language_name($language)) . '</strong>';
    echo '<p>' . esc_html__('Select a language above the list to create a term in that language.', 'corsivo-multilingual') . '</p></div>';
}

function render_edit_term_translations(\WP_Term $term, string $taxonomy): void
{
    $language = object_language('term', $term->term_id);
    $translations = get_translations('term', $term->term_id);
    $available = array_diff_key(get_languages(), $translations);
    echo '<tr class="form-field"><th scope="row">' . esc_html__('Content language', 'corsivo-multilingual') . '</th><td>';
    echo '<button type="submit" hidden>' . esc_html__('Update') . '</button>';
    wp_nonce_field('corsivo_term_editor_' . $taxonomy, '_corsivo_term_nonce', false);
    echo '<input type="hidden" name="corsivo_term_language" value="' . esc_attr($language) . '">';
    echo '<strong>' . esc_html(strtoupper($language) . ' · ' . admin_language_name($language)) . '</strong>';
    if ($available) {
        echo '<details><summary>' . esc_html__('Correct the language of this term', 'corsivo-multilingual') . '</summary>';
        echo '<p>' . esc_html__('This changes the language and URL of this term without creating a translation.', 'corsivo-multilingual') . '</p>';
        echo '<label>' . esc_html__('New language', 'corsivo-multilingual') . ' <select name="corsivo_correct_term_language">';
        foreach ($available as $code => $configuration) {
            echo '<option value="' . esc_attr($code) . '">' . esc_html($configuration['name']) . '</option>';
        }
        echo '</select></label> <button type="submit" class="button" name="corsivo_confirm_term_language" value="1">' . esc_html__('Save and change language', 'corsivo-multilingual') . '</button></details>';
    }
    echo '</td></tr><tr class="form-field"><th scope="row">' . esc_html__('Translations', 'corsivo-multilingual') . '</th><td>';
    foreach (get_languages() as $code => $configuration) {
        if ($code === $language) {
            continue;
        }
        echo '<p id="cm-term-' . esc_attr($code) . '"><strong>' . esc_html($configuration['name']) . '</strong> ';
        if (!empty($translations[$code])) {
            $url = get_edit_term_link($translations[$code], $taxonomy, get_current_screen()->post_type);
            if ($url) {
                echo '<a href="' . esc_url($url) . '">' . esc_html__('Edit', 'corsivo-multilingual') . ' · ' . esc_html(get_term_field('name', $translations[$code], $taxonomy)) . '</a>';
            } else {
                echo esc_html__('Translation unavailable for your account.', 'corsivo-multilingual');
            }
        } elseif (current_user_can(get_taxonomy($taxonomy)->cap->manage_terms)) {
            echo '<button type="submit" class="button" name="corsivo_term_create" value="' . esc_attr($code) . '">' . esc_html__('Save and create translation', 'corsivo-multilingual') . '</button>';
        } else {
            echo esc_html__('Translation unavailable for your account.', 'corsivo-multilingual');
        }
        echo '</p>';
    }
    if (count($translations) > 1) {
        echo '<details><summary>' . esc_html__('Unlink this term', 'corsivo-multilingual') . '</summary><p><button type="submit" class="button" name="corsivo_term_unlink" value="1">' . esc_html__('Save and unlink', 'corsivo-multilingual') . '</button></p></details>';
    } else {
        echo '<details><summary>' . esc_html__('Link an existing term', 'corsivo-multilingual') . '</summary>';
        echo '<noscript><label>' . esc_html__('Translation group: existing term ID', 'corsivo-multilingual') . ' <input type="number" min="1" name="corsivo_term_link"></label></noscript>';
        echo '<div class="hide-if-no-js"><p><label for="cm-term-search">' . esc_html__('Search by name or slug', 'corsivo-multilingual') . '</label>';
        echo '<input type="search" autocomplete="off" id="cm-term-search" data-nonce="' . esc_attr(wp_create_nonce('corsivo_find_terms_' . $term->term_id)) . '"></p>';
        echo '<p role="status" id="cm-term-status" data-empty="' . esc_attr__('No matching terms.', 'corsivo-multilingual') . '" data-error="' . esc_attr__('Search failed. Try again.', 'corsivo-multilingual') . '"></p>';
        echo '<select id="cm-term-results" name="corsivo_selected_term" aria-label="' . esc_attr__('Matching terms', 'corsivo-multilingual') . '" hidden disabled></select> ';
        echo '<button type="submit" class="button" name="corsivo_confirm_term_link" value="1" disabled>' . esc_html__('Save and link', 'corsivo-multilingual') . '</button></div></details>';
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
    if (($_POST['action'] ?? '') === 'editedtag') {
        $language = object_language('term', $term_id);
        if (!empty($_POST['corsivo_confirm_term_language']) && is_string($_POST['corsivo_correct_term_language'] ?? null)) {
            $language = sanitize_text_field(wp_unslash($_POST['corsivo_correct_term_language']));
        }
    }
    $group = null;
    $source_id = absint(!empty($_POST['corsivo_confirm_term_link']) ? ($_POST['corsivo_selected_term'] ?? 0) : ($_POST['corsivo_term_link'] ?? 0));
    if ($source_id) {
        $source = get_term($source_id);
        if ($source_id === $term_id || !$source instanceof \WP_Term || $source->taxonomy !== $taxonomy || !current_user_can('edit_term', $source_id) || count(get_translations('term', $term_id)) > 1) {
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
            $url = get_edit_term_link($result, $taxonomy);
            if ($url) {
                $GLOBALS['corsivo_term_editor_redirect'] = $url;
            }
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
    if (isset($GLOBALS['corsivo_term_editor_redirect'])) {
        return $GLOBALS['corsivo_term_editor_redirect'];
    }
    if (count(get_languages()) > 1 && valid_term_editor_submission(sanitize_key($_POST['taxonomy'] ?? ''))
        && ($_POST['action'] ?? '') === 'editedtag' && !empty($_POST['tag_ID'])) {
        return admin_content_url($location, object_language('term', absint($_POST['tag_ID'])));
    }
    return $location;
}
