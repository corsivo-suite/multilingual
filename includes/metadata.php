<?php

namespace Corsivo\Multilingual;

defined('ABSPATH') || exit;

function post_meta_policies(string $post_type, bool $for_copy = false): array
{
    $policies = ['_thumbnail_id' => 'copy', '_wp_page_template' => 'copy'];

    if (!in_array($post_type, ['product', 'product_variation', 'shop_order', 'shop_coupon'], true)) {
        foreach (array_merge(get_registered_meta_keys('post'), get_registered_meta_keys('post', $post_type)) as $key => $registration) {
            if (!is_protected_meta($key, 'post') && !empty($registration['show_in_rest'])) {
                $policies[$key] = 'copy';
            }
        }
    }

    $policies = apply_filters('corsivo_multilingual_post_meta_policies', $policies, $post_type);
    if ($for_copy && is_array($policies)) {
        $policies = apply_filters('corsivo_multilingual_copy_meta_policies', $policies, $post_type);
    }

    return array_filter(is_array($policies) ? $policies : [], static function ($policy, $key) {
        return is_string($key) && (!str_starts_with($key, '_corsivo_') || in_array($key, ['_corsivo_seo_title', '_corsivo_seo_description', '_corsivo_seo_social_image', '_corsivo_seo_noindex'], true))
            && in_array($policy, ['copy', 'translate', 'ignore'], true);
    }, ARRAY_FILTER_USE_BOTH);
}

function copy_translation_metadata(int $source_id, int $target_id)
{
    $language = object_language('post', $target_id);
    foreach (post_meta_policies(get_post_type($source_id), true) as $key => $policy) {
        if ($policy === 'ignore') {
            continue;
        }

        foreach (get_post_meta($source_id, $key, false) as $value) {
            if ($key === '_thumbnail_id' && $value) {
                $value = get_translations('post', (int) $value)[$language] ?? $value;
            }
            if (!add_post_meta($target_id, $key, wp_slash($value))) {
                return new \WP_Error('corsivo_meta_copy_failed', __('A custom field could not be copied.', 'corsivo-multilingual'));
            }
        }
    }

    return true;
}

function translated_block_references(array $blocks, string $language, bool $public_only = false): array
{
    foreach ($blocks as &$block) {
        $attributes = $block['attrs'] ?? [];
        if (!empty($block['innerBlocks'])) {
            $block['innerBlocks'] = translated_block_references($block['innerBlocks'], $language, $public_only);
        }
        if (in_array($block['blockName'], ['core/block', 'core/navigation'], true) && !empty($attributes['ref'])) {
            $translated = get_translations('post', (int) $attributes['ref'])[$language] ?? 0;
            if ($public_only && get_post_status($translated ?: (int) $attributes['ref']) !== 'publish') {
                $block = block_without_navigation_link($block);
                continue;
            }
            if ($translated && (!$public_only || get_post_status($translated) === 'publish')) {
                $block['attrs']['ref'] = $translated;
            }
        }

        if (in_array($block['blockName'], ['core/navigation-link', 'core/navigation-submenu'], true) && !empty($attributes['id'])
            && (in_array($attributes['kind'] ?? '', ['taxonomy', 'post-type', 'post_type'], true) || post_type_exists($attributes['type'] ?? ''))) {
            $object_type = ($attributes['kind'] ?? '') === 'taxonomy' ? 'term' : 'post';
            $translated = get_translations($object_type, (int) $attributes['id'])[$language] ?? 0;
            if ($public_only && $object_type === 'post' && !is_post_publicly_viewable($translated ?: (int) $attributes['id'])) {
                $block = block_without_navigation_link($block);
                continue;
            }
            if ($translated && (!$public_only || $object_type === 'term' || is_post_publicly_viewable($translated))) {
                $url = $object_type === 'term' ? get_term_link($translated) : get_permalink($translated);
                if (!is_wp_error($url) && $url) {
                    $block['attrs']['id'] = $translated;
                    $block['attrs']['url'] = $url;
                }
            }
        }

        $block = apply_filters('corsivo_multilingual_translated_block', $block, $language);
    }
    unset($block);

    return $blocks;
}

function block_without_navigation_link(array $block): array
{
    $children = $block['innerBlocks'] ?? [];

    return ['blockName' => null, 'attrs' => [], 'innerBlocks' => $children, 'innerHTML' => '', 'innerContent' => array_fill(0, count($children), null)];
}

function translated_post_content(string $content, string $language): string
{
    return has_blocks($content) ? serialize_blocks(translated_block_references(parse_blocks($content), $language)) : $content;
}

function copy_translation_terms(int $source_id, int $target_id)
{
    $language = object_language('post', $target_id);
    $missing = [];
    foreach (get_object_taxonomies(get_post_type($source_id)) as $taxonomy) {
        if ($taxonomy === 'corsivo_language') {
            continue;
        }
        $terms = wp_get_object_terms($source_id, $taxonomy, ['fields' => 'ids', 'corsivo_language' => 'all']);
        if (is_wp_error($terms)) {
            return $terms;
        }
        $translated = [];
        foreach ($terms as $term_id) {
            if (!in_array($taxonomy, get_settings()['taxonomies'], true)) {
                $translated[] = (int) $term_id;
                continue;
            }
            $target_term = get_translations('term', (int) $term_id)[$language] ?? 0;
            if ($target_term) {
                $translated[] = $target_term;
            } else {
                $missing[] = (int) $term_id;
            }
        }
        $assigned = wp_set_object_terms($target_id, $translated, $taxonomy);
        if (is_wp_error($assigned)) {
            return $assigned;
        }
    }

    return $missing;
}
