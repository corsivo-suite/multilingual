<?php

namespace Corsivo\Multilingual;

defined( 'ABSPATH' ) || exit;

function default_settings(): array {
	$locale = get_option( 'WPLANG' ) ?: 'en_US';
	$language = strtolower( explode( '_', $locale )[0] );

	return array(
		'languages' => array( $language => array( 'locale' => $locale, 'name' => $language ) ),
		'default_language' => $language,
		'prefix_default' => false,
		'url_mode' => 'directory',
		'language_parameter' => 'lang',
		'domains' => array(),
		'translated_bases' => array(),
		'ai_provider' => '',
		'ai_model' => '',
		'post_types' => array( 'post', 'page' ),
		'taxonomies' => array( 'category', 'post_tag' ),
	);
}

function get_settings(): array {
	return array_replace( default_settings(), (array) get_option( SETTINGS_OPTION, array() ) );
}

function get_languages(): array {
	return get_settings()['languages'];
}

function default_language(): string {
	return get_settings()['default_language'];
}

function is_valid_language( $language ): bool {
	return is_string( $language ) && isset( get_languages()[ $language ] );
}

function has_language_context(): bool {
	return isset( $GLOBALS['corsivo_multilingual_language'] ) && is_valid_language( $GLOBALS['corsivo_multilingual_language'] );
}

function current_language(): string {
	return has_language_context() ? $GLOBALS['corsivo_multilingual_language'] : default_language();
}

function set_current_language( $language ) {
	if ( ! is_valid_language( $language ) ) {
		return new \WP_Error( 'invalid_language', __( 'Unknown content language.', 'corsivo-multilingual' ) );
	}
	$previous = $GLOBALS['corsivo_multilingual_language'] ?? null;
	$GLOBALS['corsivo_multilingual_language'] = $language;
	do_action( 'corsivo_multilingual_language_changed', $language, $previous );
	return true;
}

function with_language( $language, callable $callback ) {
	$previous = $GLOBALS['corsivo_multilingual_language'] ?? null;
	$result = set_current_language( $language );
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	try {
		return $callback();
	} finally {
		if ( null === $previous ) {
			unset( $GLOBALS['corsivo_multilingual_language'] );
		} else {
			$GLOBALS['corsivo_multilingual_language'] = $previous;
		}
		do_action( 'corsivo_multilingual_language_changed', $previous ?? default_language(), $language );
	}
}

function reserved_language_parameters(): array {
	global $wp;
	$core = new \WP();
	$parameter = get_settings()['language_parameter'];
	$before_language_filter = $GLOBALS['corsivo_multilingual_reserved_query_parameters'] ?? null;
	$public = $wp instanceof \WP ? $wp->public_query_vars : array();
	if ( is_array( $before_language_filter ) && ! in_array( $parameter, $before_language_filter, true ) ) {
		$public = array_diff( $public, array( $parameter ) );
	}
	$registered = array_merge( $public, $wp instanceof \WP ? $wp->private_query_vars : array(), $before_language_filter ?? array() );
	$callback = __NAMESPACE__ . '\\register_language_query_var';
	$priority = has_filter( 'query_vars', $callback );
	if ( false !== $priority ) {
		remove_filter( 'query_vars', $callback, $priority );
	}
	try {
		$filtered = apply_filters( 'query_vars', $core->public_query_vars );
	} finally {
		if ( false !== $priority ) {
			add_filter( 'query_vars', $callback, $priority );
		}
	}
	foreach ( array_merge( array_values( get_post_types( array(), 'objects' ) ), array_values( get_taxonomies( array(), 'objects' ) ) ) as $object_type ) {
		if ( is_string( $object_type->query_var ) && '' !== $object_type->query_var ) {
			$registered[] = $object_type->query_var;
		}
	}
	return array_values( array_unique( array_merge( $core->public_query_vars, $core->private_query_vars, $registered, $filtered, array( 'corsivo_language', 'rest_route' ) ) ) );
}

function route_bases_overlap( string $left, string $right ): bool {
	return $left === $right || str_starts_with( $left, $right . '/' ) || str_starts_with( $right, $left . '/' );
}

function reserved_route_bases( array $languages ): array {
	global $wp_rewrite;
	$bases = array_merge( array_keys( $languages ), array( 'wp-admin', 'wp-content', 'wp-includes', 'wp-json', rest_get_url_prefix(), 'embed', 'wp-sitemap', $wp_rewrite->comments_base, $wp_rewrite->pagination_base, $wp_rewrite->comments_pagination_base, $wp_rewrite->feed_base ), $wp_rewrite->feeds );
	foreach ( $wp_rewrite->endpoints as $endpoint ) {
		if ( $endpoint[0] & EP_ROOT ) {
			$bases[] = $endpoint[1];
		}
	}
	return array_values( array_unique( array_filter( array_map( static fn( $base ) => trim( $base, '/' ), $bases ) ) ) );
}

function validate_translated_bases( array $settings ) {
	$native = native_route_bases();
	$translations = array();
	foreach ( $settings['translated_bases'] as $language => $bases ) {
		if ( ! isset( $settings['languages'][ $language ] ) || ! is_array( $bases ) ) {
			return new \WP_Error( 'invalid_translated_base', __( 'Invalid translated URL base.', 'corsivo-multilingual' ) );
		}
		foreach ( $bases as $key => $translated ) {
			if ( ! is_string( $key ) || ! isset( $native[ $key ] ) || ! is_string( $translated ) || ! preg_match( '#^[a-z0-9_-]+(?:/[a-z0-9_-]+)*$#D', $translated ) || ctype_digit( explode( '/', $translated )[0] ) ) {
				return new \WP_Error( 'invalid_translated_base', __( 'Translate an existing URL base using URL-safe path segments.', 'corsivo-multilingual' ) );
			}
			$translations[] = array( 'key' => $key, 'path' => $translated );
		}
	}
	$reserved = reserved_route_bases( $settings['languages'] );
	foreach ( $translations as $translation ) {
		foreach ( $reserved as $base ) {
			if ( route_bases_overlap( $translation['path'], $base ) ) {
				return new \WP_Error( 'reserved_translated_base', __( 'Translated URL bases must not overlap language prefixes or reserved WordPress routes.', 'corsivo-multilingual' ) );
			}
		}
		foreach ( $native as $key => $base ) {
			if ( $key !== $translation['key'] && ( route_bases_overlap( $translation['path'], trim( $base, '/' ) ) || route_bases_overlap( trim( $native[ $translation['key'] ], '/' ), trim( $base, '/' ) ) ) ) {
				return new \WP_Error( 'duplicate_translated_base', __( 'Translated URL bases must not overlap another content type, including in other languages.', 'corsivo-multilingual' ) );
			}
		}
		foreach ( $translations as $other ) {
			if ( $other['key'] !== $translation['key'] && route_bases_overlap( $translation['path'], $other['path'] ) ) {
				return new \WP_Error( 'duplicate_translated_base', __( 'Translated URL bases must not overlap another content type, including in other languages.', 'corsivo-multilingual' ) );
			}
		}
	}
	return true;
}

function validate_settings( array $settings ) {
	if ( empty( $settings['languages'] ) || ! is_array( $settings['languages'] ) ) {
		return new \WP_Error( 'invalid_languages', __( 'Configure at least one language.', 'corsivo-multilingual' ) );
	}
	foreach ( $settings['languages'] as $language => $details ) {
		if ( ! is_string( $language ) || strlen( $language ) > 20 || ! preg_match( '/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/D', $language ) || in_array( $language, array( 'all', 'feed', 'page', 'embed', 'wp-admin', 'wp-json' ), true ) ) {
			return new \WP_Error( 'invalid_language_code', __( 'Language codes must be unique URL-safe identifiers.', 'corsivo-multilingual' ) );
		}
		if ( ! is_array( $details ) || empty( $details['locale'] ) || ! is_string( $details['locale'] ) || ! preg_match( '/^[a-z]{2,3}(?:_[a-zA-Z0-9]{2,8})*$/D', $details['locale'] ) || empty( $details['name'] ) || ! is_string( $details['name'] ) ) {
			return new \WP_Error( 'invalid_language_details', __( 'Each language needs a WordPress locale and a name.', 'corsivo-multilingual' ) );
		}
	}
	if ( ! is_string( $settings['default_language'] ) || ! isset( $settings['languages'][ $settings['default_language'] ] ) ) {
		return new \WP_Error( 'invalid_default_language', __( 'The default language must be configured.', 'corsivo-multilingual' ) );
	}
	if ( ! is_bool( $settings['prefix_default'] ) ) {
		return new \WP_Error( 'invalid_prefix_setting', __( 'The default language prefix must be enabled or disabled.', 'corsivo-multilingual' ) );
	}
	if ( ! in_array( $settings['url_mode'], array( 'directory', 'domain', 'query' ), true ) || ! is_string( $settings['language_parameter'] ) || ! preg_match( '/^[a-z][a-z0-9_]{0,30}$/D', $settings['language_parameter'] ) || in_array( $settings['language_parameter'], reserved_language_parameters(), true ) ) {
		return new \WP_Error( 'invalid_url_mode', __( 'Choose a URL format and an unused language parameter.', 'corsivo-multilingual' ) );
	}
	if ( ! is_array( $settings['domains'] ) || ! is_array( $settings['translated_bases'] ) ) {
		return new \WP_Error( 'invalid_url_configuration', __( 'Invalid language URL configuration.', 'corsivo-multilingual' ) );
	}
	$origins = array();
	foreach ( $settings['domains'] as $language => $url ) {
		$parts = is_string( $url ) ? wp_parse_url( $url ) : false;
		if ( ! isset( $settings['languages'][ $language ] ) || ! $parts || ! in_array( $parts['scheme'] ?? '', array( 'http', 'https' ), true ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) || rtrim( $parts['path'] ?? '', '/' ) !== rtrim( (string) wp_parse_url( get_option( 'home' ), PHP_URL_PATH ), '/' ) ) {
			return new \WP_Error( 'invalid_language_domain', __( 'Language domains must be absolute HTTP URLs with the same installation path and no credentials or query.', 'corsivo-multilingual' ) );
		}
		$origin = strtolower( $parts['host'] ) . ':' . ( $parts['port'] ?? ( 'https' === $parts['scheme'] ? 443 : 80 ) );
		if ( isset( $origins[ $origin ] ) ) {
			return new \WP_Error( 'duplicate_language_domain', __( 'Each language needs a distinct domain.', 'corsivo-multilingual' ) );
		}
		$origins[ $origin ] = true;
	}
	if ( 'domain' === $settings['url_mode'] && array_diff( array_keys( $settings['languages'] ), array_keys( $settings['domains'] ) ) ) {
		return new \WP_Error( 'missing_language_domain', __( 'Configure a domain for every language.', 'corsivo-multilingual' ) );
	}
	$bases_valid = validate_translated_bases( $settings );
	if ( is_wp_error( $bases_valid ) ) {
		return $bases_valid;
	}
	foreach ( array( 'ai_provider', 'ai_model' ) as $key ) {
		if ( ! is_string( $settings[ $key ] ) || strlen( $settings[ $key ] ) > 200 || preg_match( '/[\x00-\x1f]/', $settings[ $key ] ) ) {
			return new \WP_Error( 'invalid_ai_setting', __( 'Invalid AI provider or model identifier.', 'corsivo-multilingual' ) );
		}
	}
	foreach ( array( 'post_types', 'taxonomies' ) as $setting ) {
		if ( ! is_array( $settings[ $setting ] ) ) {
			return new \WP_Error( 'invalid_object_types', __( 'Translatable object types must be a list.', 'corsivo-multilingual' ) );
		}
		foreach ( $settings[ $setting ] as $object_type ) {
			if ( ! is_string( $object_type ) || '' === $object_type || $object_type !== sanitize_key( $object_type ) ) {
				return new \WP_Error( 'invalid_object_type', __( 'Invalid translatable object type.', 'corsivo-multilingual' ) );
			}
			if ( 'post_types' === $setting && in_array( $object_type, array( 'attachment', 'revision', 'nav_menu_item', 'product_variation', 'shop_order', 'shop_order_refund', 'shop_coupon' ), true ) ) {
				return new \WP_Error( 'unsupported_post_type', __( 'This object type cannot have independent translated posts.', 'corsivo-multilingual' ) );
			}
		}
	}
	return true;
}

function validate_language_routes( array $settings, array $previous_languages = array() ) {
	global $wpdb, $wp_rewrite;
	if ( 'directory' !== ( $settings['url_mode'] ?? 'directory' ) ) {
		return true;
	}
	if ( ( count( $settings['languages'] ) > 1 || $settings['prefix_default'] ) && ! $wp_rewrite->using_permalinks() ) {
		return new \WP_Error( 'pretty_permalinks_required', __( 'Enable pretty permalinks before configuring language directories.', 'corsivo-multilingual' ) );
	}
	$root_post_slugs = str_starts_with( ltrim( (string) $wp_rewrite->permalink_structure, '/' ), '%postname%' );
	$reserved = array_merge( reserved_route_bases( array() ), array_filter( array( $wp_rewrite->front, $wp_rewrite->root ) ) );
	foreach ( native_route_bases() as $key => $base ) {
		$reserved[] = route_base_prefix( $key ) . $base;
	}
	foreach ( array_keys( $settings['languages'] ) as $language ) {
		foreach ( $reserved as $base ) {
			if ( explode( '/', trim( $base, '/' ) )[0] === $language ) {
				return new \WP_Error( 'language_route_conflict', __( 'This language prefix conflicts with an existing WordPress route.', 'corsivo-multilingual' ) );
			}
		}
		$post_scope = $root_post_slugs ? "(post_type = 'page' AND post_parent = 0 OR post_type = 'post')" : "(post_type = 'page' AND post_parent = 0)";
		$conflict = $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND {$post_scope} AND post_status NOT IN ('trash', 'auto-draft', 'inherit') LIMIT 1", $language ) );
		if ( $conflict ) {
			return new \WP_Error( 'language_content_conflict', __( 'Rename the existing content using this language prefix before enabling the language.', 'corsivo-multilingual' ), array( 'post_id' => (int) $conflict, 'language' => $language ) );
		}
	}
	return true;
}

function validated_settings_change( array $changes ) {
	global $wpdb;
	$previous = get_settings();
	$settings = array_replace( $previous, array_intersect_key( $changes, default_settings() ) );
	$valid = validate_settings( $settings );
	if ( is_wp_error( $valid ) ) {
		return $valid;
	}
	$routes_valid = validate_language_routes( $settings, array_keys( $previous['languages'] ) );
	if ( is_wp_error( $routes_valid ) ) {
		return $routes_valid;
	}
	$removed = array_diff( array_keys( $previous['languages'] ), array_keys( $settings['languages'] ) );
	foreach ( $removed as $language ) {
		if ( $wpdb->get_var( $wpdb->prepare( 'SELECT object_id FROM ' . relationship_table() . ' WHERE language = %s LIMIT 1', $language ) ) ) {
			return new \WP_Error( 'language_in_use', __( 'Reassign existing content before removing its language.', 'corsivo-multilingual' ) );
		}
	}
	return $settings;
}

function update_settings( array $changes ) {
	$previous = get_settings();
	$settings = validated_settings_change( $changes );
	if ( is_wp_error( $settings ) || $settings === $previous ) {
		return $settings;
	}
	if ( ! update_option( SETTINGS_OPTION, $settings, false ) ) {
		return new \WP_Error( 'settings_write_failed', __( 'Language settings could not be saved.', 'corsivo-multilingual' ) );
	}
	return $settings;
}
