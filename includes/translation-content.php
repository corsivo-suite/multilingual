<?php

namespace Corsivo\Multilingual;

defined('ABSPATH') || exit;

function translation_protected_text(string $text): array
{
    $tokens = [];
    $pattern = '~(?:https?://[^\s<>"\']+|[\w.+-]+@[\w.-]+\.[a-z]{2,}|\[\[?/?[a-zA-Z][^\]\r\n]*\]\]?|\{\{[^}]*\}\}|\{[a-zA-Z_][a-zA-Z0-9_.:-]*\}|%%[a-zA-Z][a-zA-Z0-9_]*%%|%(?:[0-9]+\$)?[-+0\x20]*(?:[0-9]+)?(?:\.[0-9]+)?[bcdeEfFgGosuxX]|%%|`[^`\r\n]+`)~u';
    $protected = preg_replace_callback($pattern, static function (array $match) use (&$tokens): string {
        $token = '⟪CM' . str_pad((string) count($tokens), 5, '0', STR_PAD_LEFT) . '⟫';
        $tokens[$token] = $match[0];
        return $token;
    }, $text);

    return ['text' => $protected ?? $text, 'tokens' => $tokens];
}

function translation_segment(string $text, string $path, callable $transform): string
{
    if (!preg_match('/\S/u', $text)) {
        return $text;
    }

    preg_match('/^(\s*)(.*?)(\s*)$/us', $text, $parts);
    $content = $parts[2] ?? $text;
    $protected = translation_protected_text($content);
    if (!preg_match('/\p{L}/u', str_replace(array_keys($protected['tokens']), '', $protected['text']))) {
        return $text;
    }

    $segment = ['id' => substr(hash('sha256', $path), 0, 24), 'text' => $protected['text'], 'tokens' => $protected['tokens']];
    $translated = $transform($segment);
    if ($translated === null) {
        return $text;
    }

    return ($parts[1] ?? '') . strtr($translated, $protected['tokens']) . ($parts[3] ?? '');
}

function translation_html(string $html, string $path, callable $transform): string
{
    $processor = new \WP_HTML_Tag_Processor($html);
    $blocked = [];
    $position = 0;
    $ignored = ['SCRIPT', 'STYLE', 'CODE', 'PRE', 'SVG', 'MATH', 'TEXTAREA', 'NOSCRIPT'];
    $void = ['AREA', 'BASE', 'BR', 'COL', 'EMBED', 'HR', 'IMG', 'INPUT', 'LINK', 'META', 'PARAM', 'SOURCE', 'TRACK', 'WBR'];
    while ($processor->next_token()) {
        ++$position;
        if ($processor->get_token_type() === '#tag') {
            $tag = $processor->get_tag();
            if ($processor->is_tag_closer()) {
                $index = array_search($tag, array_reverse($blocked, true), true);
                if ($index !== false) {
                    $blocked = array_slice($blocked, 0, $index);
                }
                continue;
            }
            $ignore = $blocked || in_array($tag, $ignored, true) || strtolower((string) $processor->get_attribute('translate')) === 'no' || $processor->has_class('notranslate');
            if ($ignore) {
                if (!in_array($tag, $void, true) && !in_array($tag, ['SCRIPT', 'STYLE', 'TEXTAREA'], true)) {
                    $blocked[] = $tag;
                }
                continue;
            }
            foreach (['alt', 'title', 'aria-label', 'placeholder'] as $attribute) {
                $value = $processor->get_attribute($attribute);
                if (!is_string($value)) {
                    continue;
                }
                $translated = translation_segment($value, "$path/$position/@$attribute", $transform);
                if ($translated !== $value) {
                    $processor->set_attribute($attribute, $translated);
                }
            }
        } elseif (!$blocked && $processor->get_token_type() === '#text') {
            $value = $processor->get_modifiable_text();
            $translated = translation_segment($value, "$path/$position/text", $transform);
            if ($translated !== $value) {
                $processor->set_modifiable_text($translated);
            }
        }
    }

    return $processor->get_updated_html();
}

function translation_blocks(array $blocks, string $path, callable $transform): array
{
    $attributes = [
        'core/navigation-link' => ['label', 'description'],
        'core/navigation-submenu' => ['label'],
        'core/search' => ['label', 'placeholder', 'buttonText'],
        'core/post-navigation-link' => ['label'],
        'core/read-more' => ['content'],
    ];
    foreach ($blocks as $index => &$block) {
        if (in_array($block['blockName'], ['core/code', 'core/preformatted', 'core/shortcode', 'core/embed'], true)) {
            continue;
        }
        $block_path = "$path/$index";
        foreach ($attributes[$block['blockName']] ?? [] as $attribute) {
            if (isset($block['attrs'][$attribute]) && is_string($block['attrs'][$attribute])) {
                $block['attrs'][$attribute] = translation_html($block['attrs'][$attribute], "$block_path/attrs/$attribute", $transform);
            }
        }
        $block['innerBlocks'] = translation_blocks($block['innerBlocks'], "$block_path/blocks", $transform);
        foreach ($block['innerContent'] as $part => &$html) {
            if (is_string($html)) {
                $html = translation_html($html, "$block_path/html/$part", $transform);
            }
        }
        unset($html);
        $block['innerHTML'] = implode('', array_filter($block['innerContent'], 'is_string'));
    }
    unset($block);

    return $blocks;
}

function translation_fields(\WP_Post $post, callable $transform): array
{
    $fields = [
        'post_title' => translation_html($post->post_title, 'title', $transform),
        'post_excerpt' => translation_html($post->post_excerpt, 'excerpt', $transform),
        'post_content' => serialize_blocks(translation_blocks(parse_blocks($post->post_content), 'content', $transform)),
    ];
    foreach (translation_text_meta($post) as $key => $value) {
        $fields['meta_input'][$key] = translation_html($value, 'meta/' . $key, $transform);
    }

    return $fields;
}

function translation_text_meta(\WP_Post $post): array
{
    $policies = function_exists(__NAMESPACE__ . '\\post_meta_policies') ? post_meta_policies($post->post_type) : [];
    $values = [];
    foreach ($policies as $key => $policy) {
        if ($policy !== 'translate') {
            continue;
        }
        $stored = get_post_meta($post->ID, $key, false);
        if (count($stored) === 1 && is_string($stored[0])) {
            $values[$key] = $stored[0];
        }
    }
    ksort($values);

    return $values;
}

function extract_translation_segments(\WP_Post $post)
{
    if (!method_exists('\WP_HTML_Tag_Processor', 'set_modifiable_text')) {
        return new \WP_Error('corsivo_html_api_unavailable', __('Text translation requires the current WordPress HTML API.', 'corsivo-multilingual'));
    }
    if (strlen($post->post_content) > 2000000 || str_contains($post->post_content . $post->post_title . $post->post_excerpt, '⟪CM')) {
        return new \WP_Error('corsivo_content_unsupported', __('The content is too large or contains reserved translation markers.', 'corsivo-multilingual'));
    }
    $segments = [];
    translation_fields($post, static function (array $segment) use (&$segments) {
        $segments[$segment['id']] = $segment;
        return null;
    });

    return $segments;
}

function validate_translation_response($response, array $segments)
{
    if (!is_string($response) || strlen($response) > 4000000) {
        return new \WP_Error('corsivo_ai_invalid_response', __('The AI response is not valid translation JSON.', 'corsivo-multilingual'));
    }
    $decoded = json_decode($response, true, 32);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded) || array_keys($decoded) !== ['translations'] || !is_array($decoded['translations']) || !array_is_list($decoded['translations']) || count($decoded['translations']) !== count($segments)) {
        return new \WP_Error('corsivo_ai_invalid_response', __('The AI response does not match the requested segments.', 'corsivo-multilingual'));
    }
    $translations = [];
    foreach ($decoded['translations'] as $translation) {
        if (!is_array($translation) || count($translation) !== 2 || !isset($translation['id'], $translation['text']) || !is_string($translation['id']) || !is_string($translation['text']) || !isset($segments[$translation['id']]) || isset($translations[$translation['id']])) {
            return new \WP_Error('corsivo_ai_invalid_segments', __('The AI response contains missing, unknown, or duplicate segments.', 'corsivo-multilingual'));
        }
        $segment = $segments[$translation['id']];
        $text = $translation['text'];
        if (trim($text) === '' || strlen($text) > max(2048, strlen($segment['text']) * 16) || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]|<[!\/?a-zA-Z]|\[\[?\/?[a-zA-Z]/u', $text)) {
            return new \WP_Error('corsivo_ai_unsafe_text', __('The AI response contains unsupported markup or text.', 'corsivo-multilingual'));
        }
        $printf_position = -1;
        foreach ($segment['tokens'] as $token => $original) {
            if (substr_count($text, $token) !== 1) {
                return new \WP_Error('corsivo_ai_changed_placeholder', __('The AI response changed a protected placeholder.', 'corsivo-multilingual'));
            }
            if (preg_match('/^%(?![0-9]+\$)[-+0 ]*(?:[0-9]+)?(?:\.[0-9]+)?[bcdeEfFgGosuxX]$/', $original)) {
                $position = strpos($text, $token);
                if ($position < $printf_position) {
                    return new \WP_Error('corsivo_ai_changed_placeholder', __('The AI response changed a protected placeholder.', 'corsivo-multilingual'));
                }
                $printf_position = $position;
            }
        }
        $unprotected = str_replace(array_keys($segment['tokens']), '', $text);
        if (str_contains($unprotected, '⟪CM') || translation_protected_text($unprotected)['tokens']) {
            return new \WP_Error('corsivo_ai_changed_placeholder', __('The AI response introduced an unknown placeholder.', 'corsivo-multilingual'));
        }
        $translations[$translation['id']] = $text;
    }

    return $translations;
}

function apply_translation_segments(\WP_Post $post, array $translations): array
{
    return translation_fields($post, static fn(array $segment): ?string => $translations[$segment['id']] ?? null);
}
