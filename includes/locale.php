<?php

namespace Corsivo\Multilingual;

defined('ABSPATH') || exit;

function register_locale_hooks(): void
{
    add_action('wp', __NAMESPACE__ . '\switch_content_locale', 0);
    add_action('corsivo_multilingual_language_changed', __NAMESPACE__ . '\switch_content_locale');
    add_filter('language_attributes', __NAMESPACE__ . '\content_language_attributes', 20, 2);
}

function is_frontend_language_request(): bool
{
    return !is_admin() && !wp_doing_cron() && !(defined('REST_REQUEST') && REST_REQUEST)
        && !(defined('WP_CLI') && WP_CLI);
}

function switch_content_locale(): void
{
    if (!is_frontend_language_request()) {
        return;
    }
    $locale = get_languages()[current_language()]['locale'];
    if (get_locale() === $locale) {
        return;
    }
    if (!empty($GLOBALS['corsivo_content_locale_switched'])) {
        restore_previous_locale();
        $GLOBALS['corsivo_content_locale_switched'] = false;
    }
    if (get_locale() !== $locale && switch_to_locale($locale)) {
        $GLOBALS['corsivo_content_locale_switched'] = true;
    }
}

function content_language_attributes(string $attributes, string $doctype): string
{
    if (!is_frontend_language_request()) {
        return $attributes;
    }
    $locale = get_languages()[current_language()]['locale'];
    $language_tag = str_replace('_', '-', $locale);
    $attributes = preg_replace('/\b(?:xml:)?lang=("|\')[^"\']*\1\s*/', '', $attributes);
    $attributes = preg_replace('/\bdir=("|\')[^"\']*\1\s*/', '', $attributes);
    $rtl = in_array(strtolower(explode('_', $locale)[0]), ['ar', 'arc', 'ckb', 'dv', 'fa', 'he', 'ku', 'ps', 'sd', 'ug', 'ur', 'yi'], true);
    $direction = apply_filters('corsivo_multilingual_language_direction', $rtl ? 'rtl' : 'ltr', current_language());
    $language = $doctype === 'xhtml' ? 'xml:lang' : 'lang';

    return trim($attributes . ' ' . $language . '="' . esc_attr($language_tag) . '" dir="' . ($direction === 'rtl' ? 'rtl' : 'ltr') . '"');
}
