<?php

namespace Corsivo\Multilingual;

defined( 'ABSPATH' ) || exit;

function register_settings_hooks(): void {
	add_action( 'admin_menu', __NAMESPACE__ . '\\register_language_settings_page' );
	add_action( 'admin_menu', __NAMESPACE__ . '\\redirect_legacy_admin_page', 100 );
	add_action( 'admin_init', __NAMESPACE__ . '\\register_language_settings' );
	add_action( 'admin_enqueue_scripts', __NAMESPACE__ . '\\enqueue_language_settings_assets' );
	add_action( 'update_option_' . SETTINGS_OPTION, __NAMESPACE__ . '\\language_settings_changed', 10, 2 );
	add_filter( 'plugin_action_links_' . plugin_basename( dirname( __DIR__ ) . '/corsivo-multilingual.php' ), __NAMESPACE__ . '\\language_settings_link' );
}

function language_settings_changed( $previous, $settings ): void {
	$previous = array_replace( default_settings(), (array) $previous );
	$settings = array_replace( default_settings(), (array) $settings );
	wp_cache_set_posts_last_changed();
	wp_cache_set_terms_last_changed();
	do_action( 'corsivo_multilingual_settings_updated', $settings, $previous );
	flush_rewrite_rules( false );
}

function language_settings_link( array $links ): array {
	array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=corsivo-languages' ) ) . '">' . esc_html__( 'Settings', 'corsivo-multilingual' ) . '</a>' );
	return $links;
}

function register_language_settings(): void {
	register_setting( 'corsivo_multilingual', SETTINGS_OPTION, array( 'type' => 'array', 'sanitize_callback' => __NAMESPACE__ . '\\sanitize_language_settings', 'show_in_rest' => false ) );
	add_settings_section( 'corsivo-languages', __( 'Content languages', 'corsivo-multilingual' ), '__return_false', 'general' );
	add_settings_field( 'corsivo-languages', __( 'Languages and translations', 'corsivo-multilingual' ), __NAMESPACE__ . '\\render_language_settings_summary', 'general', 'corsivo-languages' );
}

function register_language_settings_page(): void {
	$GLOBALS['corsivo_multilingual_admin_page_hooks']['languages'] = add_submenu_page( 'corsivo-multilingual-strings', __( 'Languages', 'corsivo-multilingual' ), __( 'Languages and settings', 'corsivo-multilingual' ), 'manage_options', 'corsivo-languages', __NAMESPACE__ . '\\render_language_settings_page' );
}

function redirect_legacy_admin_page(): void {
	global $pagenow;
	$page = $_GET['page'] ?? '';
	if ( 'options-general.php' !== $pagenow || ! is_string( $page ) || ! in_array( $page, array( 'corsivo-languages', 'corsivo-multilingual-strings' ), true ) || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	wp_safe_redirect( add_query_arg( wp_unslash( $_GET ), admin_url( 'admin.php' ) ) );
	exit;
}

function enqueue_language_settings_assets( string $hook ): void {
	if ( $hook !== ( $GLOBALS['corsivo_multilingual_admin_page_hooks']['languages'] ?? '' ) ) {
		return;
	}
	$plugin = dirname( __DIR__ ) . '/corsivo-multilingual.php';
	enqueue_admin_workspace_style();
	foreach ( array( 'css', 'js' ) as $extension ) {
		$path = dirname( __DIR__ ) . '/assets/settings.' . $extension;
		$version = is_file( $path ) ? (string) filemtime( $path ) : VERSION;
		$url = plugins_url( 'assets/settings.' . $extension, $plugin );
		if ( 'css' === $extension ) {
			wp_enqueue_style( 'corsivo-multilingual-settings', $url, array( 'corsivo-multilingual-workspace' ), $version );
		} else {
			wp_enqueue_script( 'corsivo-multilingual-settings', $url, array( 'wp-i18n' ), $version, true );
			wp_set_script_translations( 'corsivo-multilingual-settings', 'corsivo-multilingual', dirname( __DIR__ ) . '/languages' );
		}
	}
}

function enqueue_admin_workspace_style(): void {
	$plugin = dirname( __DIR__ ) . '/corsivo-multilingual.php';
	wp_enqueue_style( 'corsivo-multilingual-workspace', plugins_url( 'assets/admin-workspace.css', $plugin ), array(), (string) filemtime( dirname( __DIR__ ) . '/assets/admin-workspace.css' ) );
}

function render_admin_workspace_navigation( string $active ): void {
	$groups = array(
		'strings' => array( 'corsivo-multilingual-strings', __( 'Texts', 'corsivo-multilingual' ) ),
		'languages' => array( 'corsivo-languages', __( 'Languages and settings', 'corsivo-multilingual' ) ),
	);
	echo '<nav class="corsivo-admin-workspace__groups" aria-label="' . esc_attr__( 'Translations', 'corsivo-multilingual' ) . '">';
	foreach ( $groups as $key => $group ) {
		echo '<a class="corsivo-admin-workspace__group" href="' . esc_url( admin_url( 'admin.php?page=' . $group[0] ) ) . '"' . ( $active === $key ? ' aria-current="page"' : '' ) . '>' . esc_html( $group[1] ) . '</a>';
	}
	echo '</nav>';
}

function render_language_settings_summary(): void {
	$count = count( get_languages() );
	echo '<div id="corsivo-languages"><p>' . esc_html( sprintf( _n( '%d language configured.', '%d languages configured.', $count, 'corsivo-multilingual' ), $count ) ) . '</p>';
	echo '<p><a class="button" href="' . esc_url( admin_url( 'admin.php?page=corsivo-languages' ) ) . '">' . esc_html__( 'Manage languages', 'corsivo-multilingual' ) . '</a></p></div>';
}

function sanitize_language_settings( $input ): array {
	if ( ! is_array( $input ) ) {
		return get_settings();
	}
	if ( isset( $input['language_rows'] ) ) {
		$languages = $domains = $bases = array();
		foreach ( (array) $input['language_rows'] as $row ) {
			if ( ! is_array( $row ) || '' === trim( (string) ( $row['code'] ?? '' ) ) ) {
				continue;
			}
			$code = trim( (string) $row['code'] );
			if ( isset( $languages[ $code ] ) ) {
				add_settings_error( SETTINGS_OPTION, 'duplicate_language', __( 'Each language code must be unique.', 'corsivo-multilingual' ) );
				return get_settings();
			}
			$languages[ $code ] = array( 'locale' => trim( (string) ( $row['locale'] ?? '' ) ), 'name' => sanitize_text_field( $row['name'] ?? '' ) );
			if ( ! empty( $row['domain'] ) ) {
				$domains[ $code ] = rtrim( trim( (string) $row['domain'] ), '/' );
			}
			foreach ( array_keys( native_route_bases() ) as $key ) {
				if ( ! empty( $row[ $key ] ) ) {
					$bases[ $code ][ $key ] = trim( (string) $row[ $key ], '/' );
				}
			}
		}
		$input['languages'] = $languages;
		$input['domains'] = $domains;
		$input['translated_bases'] = $bases;
		$input['prefix_default'] = ! empty( $input['prefix_default'] );
		$input['post_types'] = array_values( (array) ( $input['post_types'] ?? array() ) );
		$input['taxonomies'] = array_values( (array) ( $input['taxonomies'] ?? array() ) );
	}
	$result = validated_settings_change( $input );
	if ( is_wp_error( $result ) ) {
		add_settings_error( SETTINGS_OPTION, $result->get_error_code(), $result->get_error_message() );
		return get_settings();
	}
	return $result;
}

