<?php

namespace Corsivo\Multilingual;

defined( 'ABSPATH' ) || exit;

function settings_language_presets(): array {
	return array(
		'it_IT' => array( 'it', 'Italiano' ),
		'en_US' => array( 'en', 'English' ),
		'en_GB' => array( 'en-gb', 'English (UK)' ),
		'fr_FR' => array( 'fr', 'Français' ),
		'de_DE' => array( 'de', 'Deutsch' ),
		'es_ES' => array( 'es', 'Español' ),
		'pt_PT' => array( 'pt', 'Português' ),
		'pt_BR' => array( 'pt-br', 'Português do Brasil' ),
		'nl_NL' => array( 'nl', 'Nederlands' ),
		'pl_PL' => array( 'pl', 'Polski' ),
		'ja' => array( 'ja', '日本語' ),
		'zh_CN' => array( 'zh', '简体中文' ),
		'ar' => array( 'ar', 'العربية' ),
	);
}

function settings_route_label( string $key ): string {
	if ( in_array( $key, array( 'author', 'search' ), true ) ) {
		return 'author' === $key ? __( 'Author archives', 'corsivo-multilingual' ) : __( 'Search', 'corsivo-multilingual' );
	}
	if ( str_contains( $key, ':' ) ) {
		$type = get_post_type_object( explode( ':', $key, 2 )[1] );
		$name = $type ? $type->labels->name : $key;
		return str_starts_with( $key, 'post_type_archive:' ) ? sprintf( __( '%s archive', 'corsivo-multilingual' ), $name ) : $name;
	}
	$taxonomy = get_taxonomy( $key );
	return $taxonomy ? $taxonomy->labels->name : $key;
}

function render_settings_language_row( string $index, string $code, array $language, array $settings, bool $new = false ): void {
	$name = $language['name'] ?? '';
	$locale = $language['locale'] ?? '';
	$title = $name ?: __( 'New language', 'corsivo-multilingual' );
	$is_default = $code !== '' && $settings['default_language'] === $code;
	$base = SETTINGS_OPTION . '[language_rows][' . $index . ']';
	?>
	<details class="cm-language-row" data-cm-language="<?php echo esc_attr( $index ); ?>" <?php echo $new ? 'open' : ''; ?>>
		<summary class="cm-language-summary">
			<span class="cm-language-code" data-cm-code-label><?php echo esc_html( strtoupper( $code ) ?: '+' ); ?></span>
			<span class="cm-language-title"><strong data-cm-name-label><?php echo esc_html( $title ); ?></strong><small data-cm-locale-label><?php echo esc_html( $locale ); ?></small></span>
			<span class="cm-badge" data-cm-default-badge <?php echo $is_default ? '' : 'hidden'; ?>><?php esc_html_e( 'Default', 'corsivo-multilingual' ); ?></span>
			<span class="cm-row-actions"><span data-cm-edit-label><?php esc_html_e( 'Edit', 'corsivo-multilingual' ); ?></span><span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span></span>
		</summary>
		<div class="cm-language-editor">
			<?php if ( $new ) : ?>
				<div class="cm-field cm-preset-field"><label for="cm-preset-<?php echo esc_attr( $index ); ?>"><?php esc_html_e( 'Choose a language', 'corsivo-multilingual' ); ?></label>
					<select id="cm-preset-<?php echo esc_attr( $index ); ?>" data-cm-preset><option value=""><?php esc_html_e( 'Select a language…', 'corsivo-multilingual' ); ?></option>
					<?php foreach ( settings_language_presets() as $preset_locale => $preset ) : ?>
						<option value="<?php echo esc_attr( $preset_locale ); ?>" data-code="<?php echo esc_attr( $preset[0] ); ?>" data-name="<?php echo esc_attr( $preset[1] ); ?>"><?php echo esc_html( $preset[1] ); ?></option>
					<?php endforeach; ?>
					<option value="custom"><?php esc_html_e( 'Custom language', 'corsivo-multilingual' ); ?></option></select>
				</div>
			<?php endif; ?>
			<div class="cm-field-grid">
				<div class="cm-field"><label for="cm-name-<?php echo esc_attr( $index ); ?>"><?php esc_html_e( 'Display name', 'corsivo-multilingual' ); ?></label><input id="cm-name-<?php echo esc_attr( $index ); ?>" name="<?php echo esc_attr( $base . '[name]' ); ?>" value="<?php echo esc_attr( $name ); ?>" data-cm-field="name" required autocomplete="off"><p class="description"><?php esc_html_e( 'Shown in the language switcher.', 'corsivo-multilingual' ); ?></p></div>
				<div class="cm-field"><label for="cm-locale-<?php echo esc_attr( $index ); ?>"><?php esc_html_e( 'WordPress locale', 'corsivo-multilingual' ); ?></label><input id="cm-locale-<?php echo esc_attr( $index ); ?>" name="<?php echo esc_attr( $base . '[locale]' ); ?>" value="<?php echo esc_attr( $locale ); ?>" data-cm-field="locale" required pattern="[a-z]{2,3}(_[a-zA-Z0-9]{2,8})*" placeholder="it_IT" autocomplete="off"><p class="description"><?php esc_html_e( 'For example: it_IT or en_US.', 'corsivo-multilingual' ); ?></p></div>
				<div class="cm-field"><label for="cm-code-<?php echo esc_attr( $index ); ?>"><?php esc_html_e( 'URL code', 'corsivo-multilingual' ); ?></label><input id="cm-code-<?php echo esc_attr( $index ); ?>" name="<?php echo esc_attr( $base . '[code]' ); ?>" value="<?php echo esc_attr( $code ); ?>" data-cm-field="code" required pattern="[a-z][a-z0-9]*(-[a-z0-9]+)*" maxlength="20" placeholder="it" autocomplete="off" <?php echo $new ? '' : 'readonly'; ?>><p class="description"><?php echo esc_html( $new ? __( 'Used to identify this language in URLs.', 'corsivo-multilingual' ) : __( 'The code stays fixed to preserve existing links.', 'corsivo-multilingual' ) ); ?></p></div>
			</div>
			<label class="cm-default-field"><input type="radio" name="<?php echo esc_attr( SETTINGS_OPTION . '[default_language]' ); ?>" value="<?php echo esc_attr( $code ); ?>" data-cm-default <?php checked( $is_default ); ?>> <?php esc_html_e( 'Use as the default language', 'corsivo-multilingual' ); ?></label>
			<details class="cm-details"><summary><?php esc_html_e( 'Translate archive bases', 'corsivo-multilingual' ); ?></summary><p class="description"><?php esc_html_e( 'Leave empty to keep the original URL base.', 'corsivo-multilingual' ); ?></p><div class="cm-base-grid">
				<?php foreach ( native_route_bases() as $key => $native ) : ?>
					<div class="cm-field"><label for="cm-base-<?php echo esc_attr( $index . '-' . sanitize_key( str_replace( ':', '-', $key ) ) ); ?>"><?php echo esc_html( settings_route_label( $key ) ); ?></label><input id="cm-base-<?php echo esc_attr( $index . '-' . sanitize_key( str_replace( ':', '-', $key ) ) ); ?>" name="<?php echo esc_attr( $base . '[' . $key . ']' ); ?>" value="<?php echo esc_attr( $settings['translated_bases'][ $code ][ $key ] ?? '' ); ?>" placeholder="<?php echo esc_attr( $native ); ?>"><small class="description"><?php echo esc_html( '/' . $native . '/' ); ?></small></div>
				<?php endforeach; ?>
			</div></details>
			<div class="cm-editor-footer"><button type="button" class="button-link-delete" data-cm-remove><?php esc_html_e( 'Remove language', 'corsivo-multilingual' ); ?></button><span class="description"><?php esc_html_e( 'Languages assigned to content cannot be removed.', 'corsivo-multilingual' ); ?></span></div>
		</div>
	</details>
	<?php
}

function render_settings_domain_row( string $index, string $code, array $language, array $settings ): void {
	echo '<div class="cm-domain-row" data-cm-domain="' . esc_attr( $index ) . '"><label for="cm-domain-' . esc_attr( $index ) . '">' . esc_html( $language['name'] ?? __( 'New language', 'corsivo-multilingual' ) ) . '</label><input id="cm-domain-' . esc_attr( $index ) . '" name="' . esc_attr( SETTINGS_OPTION . '[language_rows][' . $index . '][domain]' ) . '" type="url" value="' . esc_attr( $settings['domains'][ $code ] ?? '' ) . '" placeholder="https://example.com" autocomplete="off"></div>';
}

function render_settings_content_choices( string $setting, array $objects, array $settings ): void {
	$visible = array();
	echo '<div class="cm-choice-list">';
	foreach ( $objects as $name => $object ) {
		if ( in_array( $name, array( 'attachment', 'revision', 'nav_menu_item', 'product_variation', 'shop_order', 'shop_order_refund', 'shop_coupon', 'wp_font_family', 'wp_font_face', 'wp_global_styles' ), true ) ) {
			continue;
		}
		$visible[] = $name;
		echo '<label><input type="checkbox" name="' . esc_attr( SETTINGS_OPTION . '[' . $setting . '][]' ) . '" value="' . esc_attr( $name ) . '" ' . checked( in_array( $name, $settings[ $setting ], true ), true, false ) . '><span>' . esc_html( $object->labels->name ) . '</span></label>';
	}
	echo '</div>';
	foreach ( array_diff( $settings[ $setting ], $visible ) as $name ) {
		echo '<input type="hidden" name="' . esc_attr( SETTINGS_OPTION . '[' . $setting . '][]' ) . '" value="' . esc_attr( $name ) . '">';
	}
}

function render_language_settings_page(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You cannot manage translation settings.', 'corsivo-multilingual' ) );
	}
	$settings = get_settings();
	$tabs = array(
		'languages' => array( __( 'Languages', 'corsivo-multilingual' ), 'translation' ),
		'urls' => array( __( 'URLs', 'corsivo-multilingual' ), 'admin-links' ),
		'content' => array( __( 'Content', 'corsivo-multilingual' ), 'admin-page' ),
		'advanced' => array( __( 'Advanced', 'corsivo-multilingual' ), 'admin-settings' ),
	);
	$post_types = get_post_types( array( 'show_ui' => true ), 'objects' );
	foreach ( array( 'wp_block', 'wp_navigation', 'wp_template', 'wp_template_part' ) as $type ) {
		$object = get_post_type_object( $type );
		if ( $object ) {
			$post_types[ $type ] = $object;
		}
	}
	?>
	<div class="wrap cm-settings corsivo-admin-workspace" id="corsivo-languages">
		<form class="cm-settings-form" id="cm-settings-form" method="post" action="options.php" data-home="<?php echo esc_url( get_option( 'home' ) ); ?>">
			<?php settings_fields( 'corsivo_multilingual' ); ?>
			<header class="cm-heading"><div><h1><?php esc_html_e( 'Languages', 'corsivo-multilingual' ); ?></h1><p class="description"><?php esc_html_e( 'Manage the languages and translations of your site.', 'corsivo-multilingual' ); ?></p></div><div class="cm-save-actions"><span id="cm-save-state" role="status" aria-live="polite"></span><button type="submit" class="button button-primary"><?php esc_html_e( 'Save changes', 'corsivo-multilingual' ); ?></button></div></header>
			<hr class="wp-header-end">
			<?php settings_errors(); ?>
			<?php render_admin_workspace_navigation( 'languages' ); ?>
			<div class="corsivo-admin-workspace__layout">
				<nav class="cm-nav corsivo-admin-workspace__sidebar" aria-label="<?php esc_attr_e( 'Language settings', 'corsivo-multilingual' ); ?>">
					<?php foreach ( $tabs as $key => $tab ) : ?>
						<a class="corsivo-admin-workspace__section" href="#<?php echo esc_attr( $key ); ?>" data-cm-tab="<?php echo esc_attr( $key ); ?>" id="cm-tab-<?php echo esc_attr( $key ); ?>" aria-controls="cm-panel-<?php echo esc_attr( $key ); ?>"<?php echo 'languages' === $key ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $tab[0] ); ?><?php if ( 'languages' === $key ) : ?><span class="corsivo-admin-workspace__badge" id="cm-language-count"><?php echo count( $settings['languages'] ); ?></span><?php endif; ?></a>
					<?php endforeach; ?>
				</nav>
				<div class="cm-panels corsivo-admin-workspace__content">
					<section class="cm-panel" id="cm-panel-languages" aria-labelledby="cm-tab-languages">
						<div class="cm-section-head"><h2><?php esc_html_e( 'Site languages', 'corsivo-multilingual' ); ?></h2><p class="description"><?php esc_html_e( 'Add the languages your visitors can choose. Open a language to edit its details.', 'corsivo-multilingual' ); ?></p></div>
						<div class="cm-language-list" id="cm-language-list">
						<?php $index = 0; foreach ( $settings['languages'] as $code => $language ) { render_settings_language_row( (string) $index++, $code, $language, $settings ); } ?>
						</div>
						<button type="button" class="button cm-add-language" id="cm-add-language"><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span><?php esc_html_e( 'Add language', 'corsivo-multilingual' ); ?></button>
						<p class="cm-notice"><?php esc_html_e( 'Existing content without a language assignment uses the default language.', 'corsivo-multilingual' ); ?></p>
					</section>
					<section class="cm-panel" id="cm-panel-urls" aria-labelledby="cm-tab-urls">
						<div class="cm-section-head"><h2><?php esc_html_e( 'Language URLs', 'corsivo-multilingual' ); ?></h2><p class="description"><?php esc_html_e( 'Choose how each language appears in your site addresses.', 'corsivo-multilingual' ); ?></p></div>
						<div class="cm-radio-options">
						<?php foreach ( array(
							'directory' => array( __( 'Directories', 'corsivo-multilingual' ), 'example.com/en/', __( 'One site, with a path for each language.', 'corsivo-multilingual' ) ),
							'domain' => array( __( 'Domains or subdomains', 'corsivo-multilingual' ), 'en.example.com', __( 'A different address for each language.', 'corsivo-multilingual' ) ),
							'query' => array( __( 'Query parameter', 'corsivo-multilingual' ), 'example.com/?lang=en', __( 'The language is added as a URL parameter.', 'corsivo-multilingual' ) ),
						) as $mode => $details ) : ?>
							<label class="cm-radio-option"><input type="radio" name="<?php echo esc_attr( SETTINGS_OPTION . '[url_mode]' ); ?>" value="<?php echo esc_attr( $mode ); ?>" <?php checked( $settings['url_mode'], $mode ); ?>><span><strong><?php echo esc_html( $details[0] ); ?></strong><small><?php echo esc_html( $details[2] ); ?></small></span><code><?php echo esc_html( $details[1] ); ?></code></label>
						<?php endforeach; ?>
						</div>
						<div class="cm-mode-fields" data-cm-modes="directory query"><label><input type="checkbox" name="<?php echo esc_attr( SETTINGS_OPTION . '[prefix_default]' ); ?>" value="1" id="cm-prefix-default" <?php checked( $settings['prefix_default'] ); ?>> <?php esc_html_e( 'Include the default language in the URL', 'corsivo-multilingual' ); ?></label></div>
						<div class="cm-mode-fields cm-field" data-cm-modes="query"><label for="cm-language-parameter"><?php esc_html_e( 'Language query parameter', 'corsivo-multilingual' ); ?></label><input id="cm-language-parameter" name="<?php echo esc_attr( SETTINGS_OPTION . '[language_parameter]' ); ?>" value="<?php echo esc_attr( $settings['language_parameter'] ); ?>" pattern="[a-z][a-z0-9_]{0,30}" required><p class="description"><?php esc_html_e( 'For example: lang.', 'corsivo-multilingual' ); ?></p></div>
						<div class="cm-mode-fields" data-cm-modes="domain"><h3><?php esc_html_e( 'Language domains', 'corsivo-multilingual' ); ?></h3><p class="description"><?php esc_html_e( 'Enter a full URL for every language, including the installation path. Each domain must point to this WordPress site.', 'corsivo-multilingual' ); ?></p><div class="cm-domains" id="cm-domains"><?php $index = 0; foreach ( $settings['languages'] as $code => $language ) { render_settings_domain_row( (string) $index++, $code, $language, $settings ); } ?></div></div>
						<div class="cm-url-preview"><h3><?php esc_html_e( 'URL preview', 'corsivo-multilingual' ); ?></h3><div id="cm-url-examples" aria-live="polite"></div></div>
					</section>
					<section class="cm-panel" id="cm-panel-content" aria-labelledby="cm-tab-content">
						<div class="cm-section-head"><h2><?php esc_html_e( 'What to translate', 'corsivo-multilingual' ); ?></h2><p class="description"><?php esc_html_e( 'Enable translations for the selected types. Existing items without a language use the default language. Create each translation from the list or editor. Unselected types remain shared.', 'corsivo-multilingual' ); ?></p></div>
						<div class="cm-fields-grid"><div><h3><?php esc_html_e( 'Content types', 'corsivo-multilingual' ); ?></h3><?php render_settings_content_choices( 'post_types', $post_types, $settings ); ?></div><div><h3><?php esc_html_e( 'Taxonomies', 'corsivo-multilingual' ); ?></h3><?php render_settings_content_choices( 'taxonomies', get_taxonomies( array( 'show_ui' => true ), 'objects' ), $settings ); ?></div></div>
					</section>
					<section class="cm-panel" id="cm-panel-advanced" aria-labelledby="cm-tab-advanced">
						<div class="cm-section-head"><h2><?php esc_html_e( 'AI translation', 'corsivo-multilingual' ); ?></h2><p class="description"><?php esc_html_e( 'Automatic translation is optional. You can always translate content manually.', 'corsivo-multilingual' ); ?></p></div>
						<?php if ( is_file( ABSPATH . 'wp-admin/options-connectors.php' ) ) : ?><p><a class="button" href="<?php echo esc_url( admin_url( 'options-connectors.php' ) ); ?>"><?php esc_html_e( 'Configure WordPress Connectors', 'corsivo-multilingual' ); ?></a></p><?php endif; ?>
						<div class="cm-field-grid"><div class="cm-field"><label for="cm-ai-provider"><?php esc_html_e( 'Provider', 'corsivo-multilingual' ); ?></label><input id="cm-ai-provider" name="<?php echo esc_attr( SETTINGS_OPTION . '[ai_provider]' ); ?>" value="<?php echo esc_attr( $settings['ai_provider'] ); ?>" placeholder="<?php esc_attr_e( 'Default provider', 'corsivo-multilingual' ); ?>"></div><div class="cm-field"><label for="cm-ai-model"><?php esc_html_e( 'Model', 'corsivo-multilingual' ); ?></label><input id="cm-ai-model" name="<?php echo esc_attr( SETTINGS_OPTION . '[ai_model]' ); ?>" value="<?php echo esc_attr( $settings['ai_model'] ); ?>" placeholder="<?php esc_attr_e( 'Default model', 'corsivo-multilingual' ); ?>"></div></div><p class="description"><?php esc_html_e( 'Leave these fields empty to use the configured defaults.', 'corsivo-multilingual' ); ?></p>
						<div class="cm-tools"><h3><?php esc_html_e( 'Translation tools', 'corsivo-multilingual' ); ?></h3><?php do_action( 'corsivo_multilingual_settings_tools' ); ?></div>
					</section>
				</div>
			</div>
			<footer class="cm-footer"><?php esc_html_e( 'Translate pages and posts directly in the WordPress editor, in the Translations panel.', 'corsivo-multilingual' ); ?></footer>
		</form>
		<template id="cm-language-template"><?php render_settings_language_row( '__INDEX__', '', array(), $settings, true ); ?></template>
		<template id="cm-domain-template"><?php render_settings_domain_row( '__INDEX__', '', array(), $settings ); ?></template>
	</div>
	<?php
}
