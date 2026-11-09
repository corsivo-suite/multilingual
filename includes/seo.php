<?php

namespace Corsivo\Multilingual;

defined( 'ABSPATH' ) || exit;

function register_seo_hooks(): void {
	add_action( 'wp_head', __NAMESPACE__ . '\\render_language_alternates', 2 );
	foreach ( array( 'wp_sitemaps_posts_query_args', 'wp_sitemaps_taxonomies_query_args' ) as $filter ) {
		add_filter( $filter, __NAMESPACE__ . '\\sitemap_all_languages' );
	}
	foreach ( array( 'wpseo_canonical', 'rank_math/frontend/canonical', 'aioseo_canonical_url' ) as $filter ) {
		add_filter( $filter, __NAMESPACE__ . '\\language_seo_canonical' );
	}
	add_filter( 'wpseo_sitemap_entry', __NAMESPACE__ . '\\language_external_sitemap_entry', 10, 3 );
	add_filter( 'rank_math/sitemap/entry', __NAMESPACE__ . '\\language_external_sitemap_entry', 10, 3 );
}

function render_language_alternates(): void {
	$links = language_alternates();
	if ( count( $links ) < 2 ) {
		return;
	}
	$languages = get_languages();
	foreach ( $links as $language => $url ) {
		if ( isset( $languages[ $language ] ) ) {
			echo '<link rel="alternate" hreflang="' . esc_attr( str_replace( '_', '-', $languages[ $language ]['locale'] ) ) . '" href="' . esc_url( $url ) . '">' . "\n";
		}
	}
	if ( isset( $links[ default_language() ] ) ) {
		echo '<link rel="alternate" hreflang="x-default" href="' . esc_url( $links[ default_language() ] ) . '">' . "\n";
	}
}

function sitemap_all_languages( array $arguments ): array {
	$arguments['corsivo_language'] = 'all';
	return $arguments;
}

function language_seo_canonical( $url ) {
	return is_string( $url ) && $url && has_language_context() ? get_language_url( $url, current_language() ) : $url;
}

function language_external_sitemap_entry( $entry, $type, $object ) {
	if ( ! is_array( $entry ) || empty( $entry['loc'] ) ) {
		return $entry;
	}
	if ( $object instanceof \WP_Post && in_array( $object->post_type, get_settings()['post_types'], true ) ) {
		$entry['loc'] = get_permalink( $object );
	} elseif ( $object instanceof \WP_Term && in_array( $object->taxonomy, get_settings()['taxonomies'], true ) ) {
		$url = get_term_link( $object );
		if ( ! is_wp_error( $url ) ) {
			$entry['loc'] = $url;
		}
	}
	return $entry;
}
