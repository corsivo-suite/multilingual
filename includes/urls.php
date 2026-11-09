<?php

namespace Corsivo\Multilingual;

defined( 'ABSPATH' ) || exit;

function native_route_bases(): array {
	global $wp_rewrite;
	$bases = array( 'category' => get_option( 'category_base' ) ?: 'category', 'post_tag' => get_option( 'tag_base' ) ?: 'tag', 'author' => $wp_rewrite->author_base, 'search' => $wp_rewrite->search_base );
	foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $name => $taxonomy ) {
		if ( ! isset( $bases[ $name ] ) && ! empty( $taxonomy->rewrite['slug'] ) ) {
			$bases[ $name ] = trim( $taxonomy->rewrite['slug'], '/' );
		}
	}
	foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $name => $post_type ) {
		if ( ! empty( $post_type->rewrite['slug'] ) ) {
			$bases[ 'post_type:' . $name ] = trim( $post_type->rewrite['slug'], '/' );
			if ( is_string( $post_type->has_archive ?? null ) && '' !== trim( $post_type->has_archive, '/' ) && trim( $post_type->has_archive, '/' ) !== $bases[ 'post_type:' . $name ] ) {
				$bases[ 'post_type_archive:' . $name ] = trim( $post_type->has_archive, '/' );
			}
		}
	}
	return $bases;
}

function route_base_prefix( string $key ): string {
	global $wp_rewrite;
	if ( 'author' === $key ) {
		return ltrim( $wp_rewrite->front, '/' );
	}
	if ( 'search' === $key ) {
		return ltrim( $wp_rewrite->root, '/' );
	}
	$object = str_starts_with( $key, 'post_type:' ) || str_starts_with( $key, 'post_type_archive:' )
		? get_post_type_object( substr( $key, strpos( $key, ':' ) + 1 ) ) : get_taxonomy( $key );
	return ltrim( ! empty( $object->rewrite['with_front'] ) ? $wp_rewrite->front : $wp_rewrite->root, '/' );
}

function translate_route_path( string $path, string $language, bool $from_native = false ): string {
	$bases = native_route_bases();
	$translations = get_settings()['translated_bases'];
	$replacements = array();
	foreach ( $bases as $key => $native ) {
		$prefix = route_base_prefix( $key );
		$target = $prefix . ( $translations[ $language ][ $key ] ?? $native );
		$replacements[ $prefix . $native ] = $target;
		if ( ! $from_native ) {
			foreach ( $translations as $localized ) {
				if ( isset( $localized[ $key ] ) ) {
					$replacements[ $prefix . $localized[ $key ] ] = $target;
				}
			}
		}
	}
	uksort( $replacements, static fn( $left, $right ) => strlen( $right ) <=> strlen( $left ) );
	foreach ( $replacements as $source => $target ) {
		if ( $path === $source || str_starts_with( $path, $source . '/' ) ) {
			return $target . substr( $path, strlen( $source ) );
		}
	}
	return $path;
}

function language_url_origin( array $parts ): string {
	return strtolower( $parts['host'] ?? '' ) . ':' . ( $parts['port'] ?? ( 'https' === ( $parts['scheme'] ?? 'http' ) ? 443 : 80 ) );
}

function known_language_url( array $parts ): bool {
	if ( ! isset( $parts['host'] ) ) {
		return true;
	}
	$urls = array_merge( array( get_option( 'home' ) ), array_values( get_settings()['domains'] ) );
	foreach ( $urls as $url ) {
		if ( language_url_origin( $parts ) === language_url_origin( wp_parse_url( $url ) ) ) {
			return true;
		}
	}
	return false;
}

function request_language_url(): string {
	return ( is_ssl() ? 'https://' : 'http://' ) . ( $_SERVER['HTTP_HOST'] ?? '' ) . ( $_SERVER['REQUEST_URI'] ?? '/' );
}

function configured_url_language( string $url ): ?string {
	$settings = get_settings();
	if ( 'query' === $settings['url_mode'] ) {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $arguments );
		$language = $arguments[ $settings['language_parameter'] ] ?? null;
		return is_valid_language( $language ) ? $language : null;
	}
	if ( 'domain' === $settings['url_mode'] ) {
		$parts = wp_parse_url( $url );
		if ( empty( $parts['host'] ) ) {
			$parts = wp_parse_url( request_language_url() );
		}
		foreach ( $settings['domains'] as $language => $domain ) {
			if ( language_url_origin( $parts ?: array() ) === language_url_origin( wp_parse_url( $domain ) ) ) {
				return $language;
			}
		}
		return null;
	}
	$path = relative_site_path( $url );
	$segment = null !== $path ? rawurldecode( explode( '/', $path, 2 )[0] ) : '';
	return is_valid_language( $segment ) ? $segment : null;
}

function build_language_url( string $url, string $language ): string {
	$parts = wp_parse_url( $url );
	$home = wp_parse_url( get_option( 'home' ) );
	if ( ! is_valid_language( $language ) || ! $parts || ! $home || isset( $parts['user'] ) || isset( $parts['pass'] ) || ! known_language_url( $parts ) ) {
		return $url;
	}
	$path = relative_site_path( $url );
	if ( null === $path ) {
		return $url;
	}
	$settings = get_settings();
	if ( 'directory' === $settings['url_mode'] && is_valid_language( rawurldecode( explode( '/', $path, 2 )[0] ) ) ) {
		$path = explode( '/', $path, 2 )[1] ?? '';
	}
	$path = translate_route_path( $path, $language );
	$prefixed = $language !== default_language() || $settings['prefix_default'];
	$prefix = 'directory' === $settings['url_mode'] && $prefixed ? $language . '/' : '';
	$destination = 'domain' === $settings['url_mode'] ? wp_parse_url( $settings['domains'][ $language ] ) : $home;
	$authority = isset( $parts['host'] ) || 'domain' === $settings['url_mode'] ? $destination['scheme'] . '://' . $destination['host'] . ( isset( $destination['port'] ) ? ':' . $destination['port'] : '' ) : '';
	$result = $authority . rtrim( $destination['path'] ?? '', '/' ) . '/' . $prefix . $path;
	if ( isset( $parts['query'] ) ) {
		$result .= '?' . $parts['query'];
	}
	if ( 'query' === $settings['url_mode'] ) {
		$result = remove_query_arg( $settings['language_parameter'], $result );
		if ( $prefixed ) {
			$result = add_query_arg( $settings['language_parameter'], $language, $result );
		}
	}
	return $result . ( isset( $parts['fragment'] ) ? '#' . $parts['fragment'] : '' );
}

function language_redirect_hosts( array $hosts ): array {
	foreach ( get_settings()['domains'] as $url ) {
		$hosts[] = wp_parse_url( $url, PHP_URL_HOST );
	}
	return array_unique( $hosts );
}
