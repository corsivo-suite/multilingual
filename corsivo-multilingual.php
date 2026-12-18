<?php
/**
 * Plugin Name: Corsivo Multilingual
 * Description: Native WordPress translations with language-aware queries and URLs.
 * Version: 0.3.1
 * Author: Salvatore Corsi
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Requires at least: 6.6
 * Requires PHP: 8.1
 * Text Domain: corsivo-multilingual
 * Update URI: https://www.corsivo.dev/plugins/corsivo-multilingual
 */

namespace Corsivo\Multilingual;

defined( 'ABSPATH' ) || exit;

const VERSION = '0.3.1';
const SETTINGS_OPTION = 'corsivo_multilingual_settings';

require_once __DIR__ . '/includes/languages.php';
require_once __DIR__ . '/includes/settings.php';
require_once __DIR__ . '/includes/settings-screen.php';
require_once __DIR__ . '/includes/urls.php';
require_once __DIR__ . '/includes/language-index.php';
require_once __DIR__ . '/includes/relationships.php';
require_once __DIR__ . '/includes/queries.php';
require_once __DIR__ . '/includes/counts.php';
require_once __DIR__ . '/includes/terms.php';
require_once __DIR__ . '/includes/slugs.php';
require_once __DIR__ . '/includes/routing.php';
require_once __DIR__ . '/includes/metadata.php';
require_once __DIR__ . '/includes/translations.php';
require_once __DIR__ . '/includes/editor.php';
require_once __DIR__ . '/includes/admin-context.php';
require_once __DIR__ . '/includes/admin-post-list.php';
require_once __DIR__ . '/includes/admin-terms.php';
require_once __DIR__ . '/includes/integrations/teca.php';
require_once __DIR__ . '/includes/translation-content.php';
require_once __DIR__ . '/includes/ai.php';
require_once __DIR__ . '/includes/translation-jobs.php';
require_once __DIR__ . '/includes/switcher.php';
require_once __DIR__ . '/includes/seo.php';
require_once __DIR__ . '/includes/term-editor.php';
require_once __DIR__ . '/includes/locale.php';
require_once __DIR__ . '/includes/navigation.php';
require_once __DIR__ . '/includes/media.php';
require_once __DIR__ . '/includes/strings.php';
require_once __DIR__ . '/includes/strings-screen.php';
require_once __DIR__ . '/includes/migration.php';
require_once __DIR__ . '/includes/integrations/woocommerce.php';
require_once __DIR__ . '/includes/integrations/seo-meta.php';
require_once __DIR__ . '/includes/lifecycle.php';

register_settings_hooks();
register_language_index_hooks();
register_relationship_hooks();
register_query_hooks();
register_count_hooks();
register_term_hooks();
register_routing_hooks();
register_editor_hooks();
register_admin_context_hooks();
register_admin_post_list_hooks();
register_admin_term_hooks();
register_teca_admin_hooks();
register_translation_job_hooks();
register_switcher_hooks();
register_seo_hooks();
register_term_editor_hooks();
register_locale_hooks();
register_navigation_hooks();
register_media_hooks();
register_string_hooks();
register_migration_hooks();
register_woocommerce_hooks();
register_seo_meta_hooks();
register_lifecycle_hooks();

function activate( $network_wide = false ) {
	if ( $network_wide ) {
		wp_die( esc_html__( 'Network activation is not supported by this development version. Activate the plugin on individual sites.', 'corsivo-multilingual' ) );
	}
	$installed = install_schema();
	if ( is_wp_error( $installed ) ) {
		wp_die( esc_html( $installed->get_error_message() ) );
	}
	$strings_installed = install_string_schema();
	if ( is_wp_error( $strings_installed ) ) {
		wp_die( esc_html( $strings_installed->get_error_message() ) );
	}
	update_option( 'corsivo_multilingual_schema_version', SCHEMA_VERSION, false );
	$routes_valid = validate_language_routes( get_settings() );
	if ( is_wp_error( $routes_valid ) ) {
		wp_die( esc_html( $routes_valid->get_error_message() ) );
	}
	add_option( SETTINGS_OPTION, default_settings(), '', false );
	resume_translation_jobs();
	if ( language_index_enabled() && ! language_index_ready() ) {
		schedule_language_index_rebuild();
	}
	flush_rewrite_rules( false );
}

function deactivate() {
	clear_plugin_events();
	delete_option( 'rewrite_rules' );
}

register_activation_hook( __FILE__, __NAMESPACE__ . '\\activate' );
register_deactivation_hook( __FILE__, __NAMESPACE__ . '\\deactivate' );
