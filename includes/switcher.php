<?php

namespace Corsivo\Multilingual;

defined( 'ABSPATH' ) || exit;

function register_switcher_hooks(): void {
	add_action( 'init', __NAMESPACE__ . '\\register_switcher_block' );
	add_shortcode( 'corsivo_languages', __NAMESPACE__ . '\\language_switcher_shortcode' );
}

function language_alternates(): array {
	$links = array();
	if ( is_404() || is_search() || is_preview() || is_feed() ) {
		return $links;
	}
	$object = get_queried_object();
	if ( is_singular() && $object instanceof \WP_Post ) {
		foreach ( get_translations( 'post', $object->ID ) as $language => $post_id ) {
			$post = get_post( $post_id );
			if ( $post && is_post_publicly_viewable( $post ) && '' === $post->post_password ) {
				$links[ $language ] = get_permalink( $post );
			}
		}
	} elseif ( ( is_category() || is_tag() || is_tax() ) && $object instanceof \WP_Term ) {
		foreach ( get_translations( 'term', $object->term_id ) as $language => $term_id ) {
			$link = get_term_link( $term_id, $object->taxonomy );
			if ( ! is_wp_error( $link ) ) {
				$links[ $language ] = $link;
			}
		}
	} elseif ( is_home() || is_front_page() ) {
		foreach ( array_keys( get_languages() ) as $language ) {
			$link = with_language( $language, static function () use ( $language ) {
				if ( 'page' === get_option( 'show_on_front' ) ) {
					$id = (int) get_option( is_home() ? 'page_for_posts' : 'page_on_front' );
					return $id && is_post_publicly_viewable( $id ) ? get_permalink( $id ) : '';
				}
				return get_language_url( home_url( '/' ), $language );
			} );
			if ( $link ) {
				$links[ $language ] = $link;
			}
		}
	} elseif ( is_post_type_archive() || is_author() || is_date() ) {
		foreach ( array_keys( get_languages() ) as $language ) {
			$links[ $language ] = get_language_url( get_pagenum_link( 1, false ), $language );
		}
	}
	if ( ! is_singular() && (int) get_query_var( 'paged' ) > 1 ) {
		return array();
	}
	return apply_filters( 'corsivo_multilingual_alternates', $links );
}

function language_switcher( array $arguments = array() ): string {
	$arguments = wp_parse_args( $arguments, array( 'show_current' => true, 'home_fallback' => false, 'label' => __( 'Languages', 'corsivo-multilingual' ) ) );
	$alternates = language_alternates();
	$items = '';
	foreach ( get_languages() as $language => $details ) {
		$current = $language === current_language();
		if ( $current && ! $arguments['show_current'] ) {
			continue;
		}
		$url = $alternates[ $language ] ?? ( $arguments['home_fallback'] ? get_language_url( home_url( '/' ), $language ) : '' );
		if ( ! $url ) {
			continue;
		}
		$locale = str_replace( '_', '-', $details['locale'] );
		$items .= '<li><a href="' . esc_url( $url ) . '" hreflang="' . esc_attr( $locale ) . '" lang="' . esc_attr( $locale ) . '"' . ( $current ? ' aria-current="true"' : '' ) . '>' . esc_html( $details['name'] ) . '</a></li>';
	}
	return $items ? '<nav class="corsivo-languages" aria-label="' . esc_attr( $arguments['label'] ) . '"><ul>' . $items . '</ul></nav>' : '';
}

function language_switcher_shortcode( $attributes ): string {
	$attributes = shortcode_atts( array( 'show_current' => 'true', 'home_fallback' => 'false' ), $attributes );
	return language_switcher( array_map( static fn( $value ) => filter_var( $value, FILTER_VALIDATE_BOOLEAN ), $attributes ) );
}

function register_switcher_block(): void {
	wp_register_script( 'corsivo-language-switcher', plugins_url( 'assets/switcher.js', dirname( __DIR__ ) . '/corsivo-multilingual.php' ), array( 'wp-blocks', 'wp-element', 'wp-i18n', 'wp-block-editor', 'wp-components' ), VERSION, true );
	wp_set_script_translations( 'corsivo-language-switcher', 'corsivo-multilingual' );
	register_block_type( dirname( __DIR__ ) . '/blocks/language-switcher', array( 'render_callback' => static fn( array $attributes ) => language_switcher( array( 'show_current' => $attributes['showCurrent'] ?? true, 'home_fallback' => $attributes['homeFallback'] ?? false ) ) ) );
}
