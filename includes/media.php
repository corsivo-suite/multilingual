<?php

namespace Corsivo\Multilingual;

defined('ABSPATH') || exit;

function register_media_hooks(): void
{
    add_filter('attachment_fields_to_edit', __NAMESPACE__ . '\media_translation_fields', 20, 2);
    add_filter('attachment_fields_to_save', __NAMESPACE__ . '\save_media_translation_fields', 20, 2);
    add_filter('get_post_metadata', __NAMESPACE__ . '\translated_attachment_alt', 20, 4);
    add_filter('wp_get_attachment_caption', __NAMESPACE__ . '\translated_attachment_caption', 20, 2);
    add_filter('the_title', __NAMESPACE__ . '\translated_attachment_title', 20, 2);
    add_filter('the_content', __NAMESPACE__ . '\translated_attachment_description', 8);
    add_filter('render_block_core/image', __NAMESPACE__ . '\translated_image_block', 20, 2);
}

function get_media_translation(int $attachment_id, string $language): array
{
    $translations = get_post_meta($attachment_id, '_corsivo_media_translations', true);

    return is_array($translations) && isset($translations[$language]) && is_array($translations[$language]) ? $translations[$language] : [];
}

function set_media_translation(int $attachment_id, string $language, array $fields)
{
    if (get_post_type($attachment_id) !== 'attachment' || !is_valid_language($language)) {
        return new \WP_Error('corsivo_invalid_media_translation', __('Choose an attachment and a configured language.', 'corsivo-multilingual'));
    }
    $translations = get_post_meta($attachment_id, '_corsivo_media_translations', true);
    $translations = is_array($translations) ? $translations : [];
    foreach (['alt', 'title', 'caption', 'description'] as $field) {
        if (array_key_exists($field, $fields) && $fields[$field] === null) {
            unset($translations[$language][$field]);
        }
        if (isset($fields[$field]) && is_string($fields[$field])) {
            $translations[$language][$field] = in_array($field, ['caption', 'description'], true) ? wp_kses_post($fields[$field]) : sanitize_text_field($fields[$field]);
        }
    }
    update_post_meta($attachment_id, '_corsivo_media_translations', wp_slash($translations));

    return true;
}

function media_translation_fields(array $fields, \WP_Post $post): array
{
    if (!current_user_can('edit_post', $post->ID)) {
        return $fields;
    }
    $fields['corsivo_media_nonce'] = [
        'label' => '', 'input' => 'html',
        'html' => '<input type="hidden" name="attachments[' . $post->ID . '][corsivo_media_nonce]" value="' . esc_attr(wp_create_nonce('corsivo_media_' . $post->ID)) . '">',
    ];
    $labels = ['alt' => __('Alternative text', 'corsivo-multilingual'), 'title' => __('Title', 'corsivo-multilingual'), 'caption' => __('Caption', 'corsivo-multilingual'), 'description' => __('Description', 'corsivo-multilingual')];
    foreach (get_languages() as $language => $configuration) {
        if ($language === default_language()) {
            continue;
        }
        $translated = get_media_translation($post->ID, $language);
        foreach ($labels as $field => $label) {
            $fields['corsivo_' . $field . '_' . $language] = [
                'label' => $configuration['name'] . ': ' . $label,
                'input' => in_array($field, ['caption', 'description'], true) ? 'textarea' : 'text',
                'value' => $translated[$field] ?? '',
                'helps' => __('Leave empty to use the original media text.', 'corsivo-multilingual'),
            ];
        }
    }

    return $fields;
}

function save_media_translation_fields(array $post, array $attachment): array
{
    $id = (int) $post['ID'];
    if (!current_user_can('edit_post', $id) || empty($attachment['corsivo_media_nonce']) || !is_string($attachment['corsivo_media_nonce'])
        || !wp_verify_nonce($attachment['corsivo_media_nonce'], 'corsivo_media_' . $id)) {
        return $post;
    }
    foreach (get_languages() as $language => $configuration) {
        $fields = [];
        foreach (['alt', 'title', 'caption', 'description'] as $field) {
            $key = 'corsivo_' . $field . '_' . $language;
            if (isset($attachment[$key]) && is_string($attachment[$key])) {
                $fields[$field] = trim($attachment[$key]) === '' ? null : wp_unslash($attachment[$key]);
            }
        }
        if ($fields) {
            set_media_translation($id, $language, $fields);
        }
    }

    return $post;
}

function translated_attachment_alt($value, int $post_id, string $key, bool $single)
{
    if ($value !== null || $key !== '_wp_attachment_image_alt' || !is_frontend_language_request() || get_post_type($post_id) !== 'attachment') {
        return $value;
    }
    $translation = get_media_translation($post_id, current_language());

    return isset($translation['alt']) ? ($single ? $translation['alt'] : [$translation['alt']]) : $value;
}

function translated_attachment_caption($caption, int $post_id)
{
    return is_frontend_language_request() ? (get_media_translation($post_id, current_language())['caption'] ?? $caption) : $caption;
}

function translated_attachment_title(string $title, int $post_id = 0): string
{
    if (!is_frontend_language_request() || !$post_id || get_post_type($post_id) !== 'attachment') {
        return $title;
    }

    return get_media_translation($post_id, current_language())['title'] ?? $title;
}

function translated_attachment_description(string $content): string
{
    if (!is_frontend_language_request() || !is_attachment() || !in_the_loop() || get_post_type() !== 'attachment') {
        return $content;
    }

    return get_media_translation(get_the_ID(), current_language())['description'] ?? $content;
}

function translated_image_block(string $content, array $block): string
{
    $attachment_id = (int) ($block['attrs']['id'] ?? 0);
    if (!is_frontend_language_request() || !$attachment_id) {
        return $content;
    }
    $translation = get_media_translation($attachment_id, current_language());
    if (!isset($translation['alt'])) {
        return $content;
    }
    $processor = new \WP_HTML_Tag_Processor($content);
    if ($processor->next_tag('IMG')) {
        $processor->set_attribute('alt', $translation['alt']);
    }

    return $processor->get_updated_html();
}
