<?php

namespace Corsivo\Multilingual;

defined( 'ABSPATH' ) || exit;

const SCHEMA_VERSION = '2';

function register_lifecycle_hooks(): void {
	add_action( 'init', __NAMESPACE__ . '\\load_plugin_translations', 0 );
	add_action( 'admin_init', __NAMESPACE__ . '\\upgrade_plugin_schema', 1 );
	add_action( 'corsivo_multilingual_settings_tools', __NAMESPACE__ . '\\render_language_index_status' );
	add_action( 'admin_post_corsivo_multilingual_index', __NAMESPACE__ . '\\handle_language_index_tool' );
	add_action( 'corsivo_multilingual_resume_jobs', __NAMESPACE__ . '\\resume_translation_jobs' );
}

function load_plugin_translations(): void {
	load_plugin_textdomain( 'corsivo-multilingual', false, dirname( plugin_basename( dirname( __DIR__ ) . '/corsivo-multilingual.php' ) ) . '/languages' );
}

function upgrade_plugin_schema() {
	if ( get_option( 'corsivo_multilingual_schema_version' ) === SCHEMA_VERSION ) {
		return true;
	}
	if ( ! current_user_can( 'manage_options' ) ) {
		return false;
	}
	foreach ( array( 'install_schema', 'install_string_schema' ) as $installer ) {
		$result = call_user_func( __NAMESPACE__ . '\\' . $installer );
		if ( is_wp_error( $result ) ) {
			add_action( 'admin_notices', static function () use ( $result ) {
				echo '<div class="notice notice-error"><p>' . esc_html( $result->get_error_message() ) . '</p></div>';
			} );
			return $result;
		}
	}
	update_option( 'corsivo_multilingual_schema_version', SCHEMA_VERSION, false );
	return true;
}

function render_language_index_status(): void {
	if ( ! language_index_enabled() ) {
		echo '<p>' . esc_html__( 'Language queries use the translation table and native WordPress cache.', 'corsivo-multilingual' ) . '</p>';
		return;
	}
	$ready = language_index_ready();
	echo '<p>' . esc_html( $ready ? __( 'The language index is ready.', 'corsivo-multilingual' ) : __( 'The language index is being built. Queries continue using the translation table until verification completes.', 'corsivo-multilingual' ) ) . '</p>';
	$url = wp_nonce_url( admin_url( 'admin-post.php?action=corsivo_multilingual_index&operation=' . ( $ready ? 'rebuild' : 'continue' ) ), 'corsivo_multilingual_index' );
	echo '<p><a class="button" href="' . esc_url( $url ) . '">' . esc_html( $ready ? __( 'Rebuild language index', 'corsivo-multilingual' ) : __( 'Process next index batch', 'corsivo-multilingual' ) ) . '</a></p>';
}

function handle_language_index_tool(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You cannot manage translation settings.', 'corsivo-multilingual' ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'corsivo_multilingual_index' );
	if ( ! language_index_enabled() ) {
		wp_die( esc_html__( 'The experimental language index is not enabled.', 'corsivo-multilingual' ) );
	}
	if ( ( $_GET['operation'] ?? '' ) === 'rebuild' ) {
		invalidate_language_index( 'manual' );
	}
	$result = rebuild_language_index( 200 );
	if ( is_wp_error( $result ) ) {
		wp_die( esc_html( $result->get_error_message() ) );
	}
	wp_safe_redirect( admin_url( 'admin.php?page=corsivo-languages' ) );
	exit;
}

function clear_plugin_events(): void {
	$hooks = array( LANGUAGE_INDEX_EVENT, 'corsivo_multilingual_translate', 'corsivo_multilingual_expire_job', 'corsivo_multilingual_resume_jobs' );
	foreach ( _get_cron_array() as $events ) {
		foreach ( $hooks as $hook ) {
			foreach ( $events[ $hook ] ?? array() as $event ) {
				wp_clear_scheduled_hook( $hook, $event['args'] );
			}
		}
	}
}

function resume_translation_jobs( int $cursor = 0 ): void {
	global $wpdb;
	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT option_id, option_value FROM {$wpdb->options} WHERE option_id > %d AND option_name LIKE %s ORDER BY option_id LIMIT 100",
		$cursor, $wpdb->esc_like( '_corsivo_translation_job_' ) . '%'
	) );
	foreach ( $rows as $row ) {
		$job = maybe_unserialize( $row->option_value );
		if ( ! is_array( $job ) || ! wp_is_uuid( $job['id'] ?? '', 4 ) ) {
			continue;
		}
		$pending = in_array( $job['status'] ?? '', array( 'queued', 'running' ), true );
		$hook = $pending ? 'corsivo_multilingual_translate' : 'corsivo_multilingual_expire_job';
		$when = $pending ? time() + 1 : max( time() + 1, (int) ( $job['updated_at'] ?? time() ) + 30 * DAY_IN_SECONDS );
		if ( ! wp_next_scheduled( $hook, array( $job['id'] ) ) ) {
			wp_schedule_single_event( $when, $hook, array( $job['id'] ) );
		}
	}
	if ( count( $rows ) === 100 ) {
		wp_schedule_single_event( time() + 2, 'corsivo_multilingual_resume_jobs', array( (int) end( $rows )->option_id ) );
	}
}
