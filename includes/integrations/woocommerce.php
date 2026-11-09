<?php

namespace Corsivo\Multilingual;

defined('ABSPATH') || exit;

function register_woocommerce_hooks(): void
{
    add_filter('corsivo_multilingual_validate_translation_source', static function ($valid, $source_id) {
        return is_wp_error($valid) ? $valid : validate_woocommerce_translation_source($source_id);
    }, 10, 2);
    add_filter('corsivo_multilingual_validate_translation_link', static function ($valid, $source_id, $target_id) {
        return is_wp_error($valid) ? $valid : woocommerce_translation_link_allowed($source_id, $target_id);
    }, 10, 3);
    add_filter('corsivo_multilingual_validate_translation_unlink', static function ($valid, $source_id, $target_id) {
        return is_wp_error($valid) ? $valid : woocommerce_translation_unlink_allowed($source_id, $target_id);
    }, 10, 3);
    add_filter('corsivo_multilingual_finalize_translation', __NAMESPACE__ . '\\finalize_woocommerce_translation', 10, 3);
    add_action('woocommerce_before_product_object_save', __NAMESPACE__ . '\\protect_woocommerce_translation_properties');
    add_action('woocommerce_after_product_object_save', __NAMESPACE__ . '\\synchronize_woocommerce_translations');
    add_action('woocommerce_after_product_object_save', __NAMESPACE__ . '\\finish_woocommerce_translation_save', 1);
    add_action('woocommerce_product_set_stock', __NAMESPACE__ . '\\synchronize_woocommerce_translations');
    add_action('woocommerce_variation_set_stock', __NAMESPACE__ . '\\synchronize_woocommerce_translations');
    add_action('woocommerce_product_before_set_stock', __NAMESPACE__ . '\\protect_woocommerce_translation_stock');
    add_action('woocommerce_variation_before_set_stock', __NAMESPACE__ . '\\protect_woocommerce_translation_stock');
    add_action('woocommerce_updated_product_sales', __NAMESPACE__ . '\\synchronize_woocommerce_sales');
    add_action('woocommerce_before_order_item_object_save', __NAMESPACE__ . '\\normalize_woocommerce_order_item');
    add_filter('woocommerce_add_to_cart_product_id', __NAMESPACE__ . '\\woocommerce_cart_product_id', 5);
    add_filter('woocommerce_store_api_add_to_cart_data', __NAMESPACE__ . '\\normalize_woocommerce_store_cart', 5);
    add_filter('woocommerce_add_cart_item_data', __NAMESPACE__ . '\\validate_woocommerce_cart_translation', 5, 4);
    add_filter('woocommerce_cart_id', __NAMESPACE__ . '\\woocommerce_canonical_cart_key', 5, 5);
    add_filter('woocommerce_add_cart_item', __NAMESPACE__ . '\\normalize_woocommerce_cart_item', 5);
    add_filter('woocommerce_get_cart_item_from_session', __NAMESPACE__ . '\\normalize_woocommerce_cart_item', 5);
    add_filter('woocommerce_cart_item_name', __NAMESPACE__ . '\\woocommerce_translated_cart_name', 10, 2);
    add_filter('woocommerce_cart_item_permalink', __NAMESPACE__ . '\\woocommerce_translated_cart_permalink', 10, 2);
    add_filter('woocommerce_is_purchasable', __NAMESPACE__ . '\\woocommerce_translation_is_purchasable', 10, 2);
    add_filter('woocommerce_get_children', __NAMESPACE__ . '\\woocommerce_translation_children', 10, 3);
    add_filter('woocommerce_variation_prices', __NAMESPACE__ . '\\woocommerce_translation_prices', 10, 3);
    add_action('wc_ajax_get_variation', __NAMESPACE__ . '\\woocommerce_translated_variation_ajax', 5);
    add_action('wp_ajax_woocommerce_get_variation', __NAMESPACE__ . '\\woocommerce_translated_variation_ajax', 5);
    add_action('wp_ajax_nopriv_woocommerce_get_variation', __NAMESPACE__ . '\\woocommerce_translated_variation_ajax', 5);
    add_action('add_meta_boxes_product', __NAMESPACE__ . '\\woocommerce_translation_meta_box', 100);
    add_filter('rest_request_before_callbacks', __NAMESPACE__ . '\\begin_woocommerce_store_language', 5, 3);
    add_filter('rest_request_after_callbacks', __NAMESPACE__ . '\\end_woocommerce_store_language', 100, 3);
    add_filter('woocommerce_product_title', __NAMESPACE__ . '\\woocommerce_store_product_title', 10, 2);
    add_action('wp_enqueue_scripts', __NAMESPACE__ . '\\enqueue_woocommerce_store_language', 100);
    foreach (woocommerce_shared_properties() as $property) {
        add_filter('woocommerce_product_get_' . $property, __NAMESPACE__ . '\\woocommerce_translation_property', PHP_INT_MIN, 2);
    }
}

function enqueue_woocommerce_store_language(): void
{
    if (function_exists('WC') && !is_admin()) {
        wp_add_inline_script('wp-api-fetch', woocommerce_store_language_middleware(current_language(), get_rest_url()), 'after');
    }
}

function woocommerce_store_language_middleware(string $language, string $rest_url): string
{
    $configuration = wp_json_encode(['language' => $language, 'restUrl' => $rest_url], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

    return str_replace('__CONFIGURATION__', $configuration, <<<'JS'
(() => {
    const configuration = __CONFIGURATION__;
    const restOrigin = new URL(configuration.restUrl).origin;
    const normalize = (options) => {
        const key = typeof options.path === 'string' ? 'path' : 'url';
        const address = options[key];
        if (typeof address !== 'string') return options;
        let endpoint;
        try { endpoint = new URL(address, window.location.href); } catch { return options; }
        const route = endpoint.searchParams.get('rest_route') || endpoint.pathname;
        if (!/(^|\/)wc\/store\/v[0-9]+(?:\/|$)/.test(route)
            || (key === 'url' && endpoint.origin !== restOrigin && endpoint.origin !== window.location.origin)) return options;
        const rewritten = { ...options };
        if (!endpoint.searchParams.has('corsivo_language')) {
            const fragment = address.indexOf('#');
            const prefix = fragment < 0 ? address : address.slice(0, fragment);
            rewritten[key] = prefix + (prefix.includes('?') ? '&' : '?')
                + 'corsivo_language=' + encodeURIComponent(configuration.language)
                + (fragment < 0 ? '' : address.slice(fragment));
        }
        if (Array.isArray(options.data?.requests)) {
            rewritten.data = { ...options.data, requests: options.data.requests.map(normalize) };
        }
        return rewritten;
    };
    window.wp.apiFetch.use((options, next) => next(normalize(options)));
})();
JS);
}

function begin_woocommerce_store_language($response, array $handler, \WP_REST_Request $request)
{
    if (!preg_match('#^/wc/store/v[0-9]+/#', $request->get_route())) {
        return $response;
    }
    $language = $request->get_param('corsivo_language') ?? $request->get_param(get_settings()['language_parameter']) ?? current_language();
    if (!is_valid_language($language)) {
        return new \WP_Error('corsivo_invalid_language', __('Choose a configured storefront language.', 'corsivo-multilingual'), ['status' => 400]);
    }
    $GLOBALS['corsivo_woocommerce_store_requests'] ??= new \WeakMap();
    $GLOBALS['corsivo_woocommerce_store_requests'][$request] = [
        'language' => $GLOBALS['corsivo_multilingual_language'] ?? null,
        'locale' => switch_to_locale(get_languages()[$language]['locale']),
    ];
    set_current_language($language);

    return $response;
}

function end_woocommerce_store_language($response, array $handler, \WP_REST_Request $request)
{
    if (!isset($GLOBALS['corsivo_woocommerce_store_requests'][$request])) {
        return $response;
    }
    $previous = $GLOBALS['corsivo_woocommerce_store_requests'][$request];
    unset($GLOBALS['corsivo_woocommerce_store_requests'][$request]);
    if ($previous['language'] === null) {
        unset($GLOBALS['corsivo_multilingual_language']);
    } else {
        $GLOBALS['corsivo_multilingual_language'] = $previous['language'];
    }
    if ($previous['locale']) {
        restore_previous_locale();
    }

    return $response;
}

function woocommerce_store_product_title(string $title, $product): string
{
    if (empty($GLOBALS['corsivo_woocommerce_store_requests']) || !count($GLOBALS['corsivo_woocommerce_store_requests'])) {
        return $title;
    }
    $translation = woocommerce_display_translation($product->is_type('variation') ? $product->get_parent_id() : $product->get_id());
    if (!$translation) {
        return $title;
    }
    $suffix = $product->is_type('variation') ? wc_get_formatted_variation($product, true, false, false) : '';

    return $translation->get_name() . ($suffix ? ' - ' . wp_strip_all_tags($suffix) : '');
}

function woocommerce_shared_properties(): array
{
    return [
        'sku', 'global_unique_id', 'price', 'regular_price', 'sale_price', 'date_on_sale_from', 'date_on_sale_to',
        'total_sales', 'tax_status', 'tax_class', 'manage_stock', 'stock_quantity', 'stock_status', 'backorders',
        'low_stock_amount', 'sold_individually', 'weight', 'length', 'width', 'height', 'upsell_ids', 'cross_sell_ids',
        'virtual', 'downloadable', 'downloads', 'download_limit', 'download_expiry', 'shipping_class_id',
        'attributes', 'default_attributes', 'catalog_visibility',
    ];
}

function woocommerce_commerce_source_id(int $product_id): int
{
    if (get_post_type($product_id) === 'product_variation'
        && metadata_exists('post', wp_get_post_parent_id($product_id), '_corsivo_commerce_source')) {
        return 0;
    }
    $source_id = (int) get_post_meta($product_id, '_corsivo_commerce_source', true);
    if (!$source_id) {
        return metadata_exists('post', $product_id, '_corsivo_commerce_source') ? 0 : $product_id;
    }
    $source = get_relationship('post', $source_id);
    $translation = get_relationship('post', $product_id);
    if ($source_id === $product_id || get_post_type($source_id) !== 'product'
        || metadata_exists('post', $source_id, '_corsivo_commerce_source')
        || !$source || !$translation || $source['translation_group'] !== $translation['translation_group']) {
        return 0;
    }

    return $source_id;
}

function validate_woocommerce_translation_source(int $source_id)
{
    if (get_post_type($source_id) !== 'product') {
        return true;
    }
    $canonical_id = woocommerce_commerce_source_id($source_id);
    $product = $canonical_id && function_exists('wc_get_product') ? wc_get_product($canonical_id) : false;
    if (!$product || !in_array($product->get_type(), ['simple', 'variable'], true)) {
        return new \WP_Error('corsivo_unsupported_product', __('Only simple and variable WooCommerce products can be translated.', 'corsivo-multilingual'));
    }

    return true;
}

function woocommerce_translation_link_allowed(int $source_id, int $target_id)
{
    if (get_post_type($source_id) === 'product'
        && woocommerce_commerce_source_id($source_id) !== woocommerce_commerce_source_id($target_id)) {
        return new \WP_Error('corsivo_product_identity', __('Independent products cannot share a translation group. Create a translation from the original product.', 'corsivo-multilingual'));
    }

    return true;
}

function woocommerce_translation_unlink_allowed(int $source_id, int $target_id)
{
    if (get_post_type($source_id) === 'product' && count(get_translations('post', $target_id)) > 1) {
        return new \WP_Error('corsivo_product_identity', __('Product translations share inventory and cannot be detached into independent products.', 'corsivo-multilingual'));
    }

    return true;
}

function finalize_woocommerce_translation($valid, int $target_id, int $source_id)
{
    if (is_wp_error($valid) || get_post_type($source_id) !== 'product') {
        return $valid;
    }
    $canonical_id = woocommerce_commerce_source_id($source_id);
    update_post_meta($target_id, '_corsivo_commerce_source', $canonical_id);
    if (!$canonical_id || !function_exists('wc_get_product')) {
        return new \WP_Error('corsivo_missing_commerce_source', __('The original product is unavailable.', 'corsivo-multilingual'));
    }
    $source = wc_get_product($canonical_id);
    if ($source && in_array($source->get_type(), ['simple', 'variable'], true)) {
        try {
            synchronize_woocommerce_translation($source, $target_id);
        } catch (\Throwable $exception) {
            return new \WP_Error('corsivo_product_copy_failed', $exception->getMessage());
        }

        return true;
    }

    return new \WP_Error('corsivo_unsupported_product', __('Only simple and variable WooCommerce products can be translated.', 'corsivo-multilingual'));
}

function woocommerce_shared_property_values($source, bool $persist = false): array
{
    $properties = [];
    foreach (woocommerce_shared_properties() as $property) {
        $getter = 'get_' . $property;
        if (is_callable([$source, $getter])) {
            $properties[$property] = $persist && in_array($property, ['sku', 'global_unique_id'], true) ? '' : $source->$getter('edit');
        }
    }

    return $properties;
}

function synchronize_woocommerce_translation($source, int $target_id): void
{
    wp_set_object_terms($target_id, $source->get_type(), 'product_type');
    clean_post_cache($target_id);
    \WC_Cache_Helper::invalidate_cache_group('product_' . $target_id);
    wc_delete_product_transients($target_id);
    $translation = $source->is_type('variable') ? new \WC_Product_Variable($target_id) : new \WC_Product_Simple($target_id);
    $translation->set_props(woocommerce_shared_property_values($source, true));
    $translation->save();
}

function synchronize_woocommerce_translations($product): void
{
    if (!$product instanceof \WC_Product || !empty($GLOBALS['corsivo_woocommerce_synchronizing'])) {
        return;
    }
    $source_id = $product->is_type('variation') ? $product->get_parent_id() : $product->get_id();
    if (!$source_id || woocommerce_commerce_source_id($source_id) !== $source_id) {
        return;
    }
    $source = $product->is_type('variation') ? wc_get_product($source_id) : $product;
    if (!$source) {
        return;
    }
    $GLOBALS['corsivo_woocommerce_synchronizing'] = true;
    try {
        foreach (get_translations('post', $source_id) as $target_id) {
            if ($target_id !== $source_id && (int) get_post_meta($target_id, '_corsivo_commerce_source', true) === $source_id) {
                synchronize_woocommerce_translation($source, $target_id);
            }
        }
    } finally {
        unset($GLOBALS['corsivo_woocommerce_synchronizing']);
    }
}

function protect_woocommerce_translation_properties($product): void
{
    if (!$product instanceof \WC_Product) {
        return;
    }
    if ($product->is_type('variation') && metadata_exists('post', $product->get_parent_id('edit'), '_corsivo_commerce_source')) {
        throw new \WC_Data_Exception('corsivo_shared_variations', __('Manage variations on the original product.', 'corsivo-multilingual'));
    }
    if (!$product->get_id()) {
        return;
    }
    if (!metadata_exists('post', $product->get_id(), '_corsivo_commerce_source')) {
        if (!$product->is_type('variation') && !in_array($product->get_type(), ['simple', 'variable'], true)
            && count(get_translations('post', $product->get_id())) > 1) {
            throw new \WC_Data_Exception('corsivo_unsupported_product', __('Products with translations must remain simple or variable products.', 'corsivo-multilingual'));
        }

        return;
    }
    $source_id = woocommerce_commerce_source_id($product->get_id());
    $source = $source_id ? wc_get_product($source_id) : false;
    if (!$source) {
        throw new \WC_Data_Exception('corsivo_missing_commerce_source', __('The original product is unavailable.', 'corsivo-multilingual'));
    }
    if ($source->get_type() !== $product->get_type()) {
        throw new \WC_Data_Exception('corsivo_product_type', __('Change the product type on the original product.', 'corsivo-multilingual'));
    }
    $product->set_props(woocommerce_shared_property_values($source, true));
    $GLOBALS['corsivo_woocommerce_saving'] ??= new \WeakMap();
    $GLOBALS['corsivo_woocommerce_saving'][$product] = true;
}

function protect_woocommerce_translation_stock($product): void
{
    if ($product instanceof \WC_Product && $product->is_type('variation')
        && metadata_exists('post', $product->get_parent_id('edit'), '_corsivo_commerce_source')) {
        throw new \WC_Data_Exception('corsivo_shared_variations', __('Manage variations on the original product.', 'corsivo-multilingual'));
    }
    if ($product instanceof \WC_Product && metadata_exists('post', $product->get_id(), '_corsivo_commerce_source')
        && !isset($GLOBALS['corsivo_woocommerce_saving'][$product])) {
        throw new \WC_Data_Exception('corsivo_shared_stock', __('Update inventory on the original product.', 'corsivo-multilingual'));
    }
}

function synchronize_woocommerce_sales(int $product_id): void
{
    synchronize_woocommerce_translations(wc_get_product($product_id));
}

function finish_woocommerce_translation_save($product): void
{
    if (isset($GLOBALS['corsivo_woocommerce_saving'][$product])) {
        unset($GLOBALS['corsivo_woocommerce_saving'][$product]);
    }
}

function woocommerce_translation_property($value, $product)
{
    if (!$product instanceof \WC_Product || !metadata_exists('post', $product->get_id(), '_corsivo_commerce_source')) {
        return $value;
    }
    $source_id = woocommerce_commerce_source_id($product->get_id());
    $source = $source_id ? wc_get_product($source_id) : false;
    $getter = 'get_' . substr(current_filter(), strlen('woocommerce_product_get_'));

    return $source && is_callable([$source, $getter]) ? $source->$getter('edit') : $value;
}

function woocommerce_translation_is_purchasable(bool $purchasable, $product): bool
{
    if ($product->is_type('variation') && metadata_exists('post', $product->get_parent_id(), '_corsivo_commerce_source')) {
        return false;
    }
    if (!metadata_exists('post', $product->get_id(), '_corsivo_commerce_source')) {
        return $purchasable;
    }
    $source_id = woocommerce_commerce_source_id($product->get_id());
    $source = $source_id ? wc_get_product($source_id) : false;

    return $purchasable && $source && $source->is_purchasable();
}

function woocommerce_translation_children(array $children, $product, bool $visible): array
{
    $source_id = woocommerce_commerce_source_id($product->get_id());
    if ($source_id === $product->get_id()) {
        return $children;
    }
    $source = $source_id ? wc_get_product($source_id) : false;

    return $source && $source->is_type('variable') ? ($visible ? $source->get_visible_children() : $source->get_children()) : [];
}

function woocommerce_translation_prices(array $prices, $product, bool $for_display): array
{
    $source_id = woocommerce_commerce_source_id($product->get_id());
    if ($source_id === $product->get_id()) {
        return $prices;
    }
    $source = $source_id ? wc_get_product($source_id) : false;

    return $source && $source->is_type('variable') ? $prices : ['price' => [], 'regular_price' => [], 'sale_price' => []];
}

function woocommerce_cart_product_id($product_id): int
{
    $product_id = absint($product_id);
    if (metadata_exists('post', $product_id, '_corsivo_commerce_source') && get_post_status($product_id) !== 'publish') {
        return 0;
    }

    return woocommerce_commerce_source_id($product_id);
}

function normalize_woocommerce_store_cart(array $request): array
{
    $request['id'] = woocommerce_cart_product_id($request['id'] ?? 0);

    return $request;
}

function validate_woocommerce_cart_translation(array $cart_item_data, int $product_id, int $variation_id, $quantity): array
{
    $source_id = woocommerce_commerce_source_id($product_id);
    if ($source_id === $product_id) {
        return $cart_item_data;
    }
    $source = $source_id ? wc_get_product($variation_id ?: $source_id) : false;
    if (!$source || get_post_status($product_id) !== 'publish' || !$source->is_purchasable() || !$source->is_in_stock()) {
        throw new \Exception(__('The original product is unavailable.', 'corsivo-multilingual'));
    }
    $quantities = WC()->cart->get_cart_item_quantities();
    $existing = $quantities[$source->get_stock_managed_by_id()] ?? 0;
    if (($source->is_sold_individually() && $existing > 0)
        || ($source->managing_stock() && !$source->has_enough_stock($existing + $quantity))) {
        throw new \Exception(__('The requested quantity exceeds the shared inventory available for this product.', 'corsivo-multilingual'));
    }

    return $cart_item_data;
}

function woocommerce_canonical_cart_key(string $key, int $product_id, int $variation_id, array $variation, array $cart_item_data): string
{
    $source_id = woocommerce_commerce_source_id($product_id);

    return $source_id && $source_id !== $product_id
        ? WC()->cart->generate_cart_id($source_id, $variation_id, $variation, $cart_item_data) : $key;
}

function normalize_woocommerce_cart_item(array $item): array
{
    $source_id = woocommerce_commerce_source_id((int) $item['product_id']);
    if (!$source_id) {
        throw new \Exception(__('The original product is unavailable.', 'corsivo-multilingual'));
    }
    if ($source_id !== (int) $item['product_id']) {
        $item['product_id'] = $source_id;
        $item['data'] = wc_get_product($item['variation_id'] ?: $source_id);
        $item['data_hash'] = wc_get_cart_item_data_hash($item['data']);
    }

    return $item;
}

function normalize_woocommerce_order_item($item): void
{
    if (!$item instanceof \WC_Order_Item_Product || !$item->get_product_id()) {
        return;
    }
    $source_id = woocommerce_commerce_source_id($item->get_product_id());
    if (!$source_id || ($item->get_variation_id() && !woocommerce_commerce_source_id($item->get_variation_id()))) {
        throw new \WC_Data_Exception('corsivo_missing_commerce_source', __('The original product is unavailable.', 'corsivo-multilingual'));
    }
    if ($source_id !== $item->get_product_id()) {
        $item->set_product_id($source_id);
    }
}

function woocommerce_display_translation(int $product_id)
{
    $source_id = woocommerce_commerce_source_id($product_id);
    $translated_id = $source_id ? (get_translations('post', $source_id)[current_language()] ?? 0) : 0;

    return $translated_id && get_post_status($translated_id) === 'publish' ? wc_get_product($translated_id) : false;
}

function woocommerce_translated_cart_name(string $name, array $item): string
{
    $translation = woocommerce_display_translation((int) $item['product_id']);
    if (!$translation) {
        return $name;
    }
    $source = wc_get_product((int) $item['product_id']);
    $source_name = $source ? esc_html($source->get_name()) : '';
    $translated_name = esc_html($translation->get_name());

    return $source_name !== '' && str_contains($name, $source_name)
        ? str_replace($source_name, $translated_name, $name) : $translated_name;
}

function woocommerce_translated_cart_permalink(string $permalink, array $item): string
{
    $translation = woocommerce_display_translation((int) $item['product_id']);

    return $translation ? $translation->get_permalink() : $permalink;
}

function woocommerce_translated_variation_ajax(): void
{
    $product_id = isset($_POST['product_id']) ? absint($_POST['product_id']) : 0;
    if (!$product_id || !metadata_exists('post', $product_id, '_corsivo_commerce_source')) {
        return;
    }
    $source_id = woocommerce_cart_product_id($product_id);
    $source = $source_id ? wc_get_product($source_id) : false;
    if (!$source || !$source->is_type('variable') || $source->get_status() !== 'publish') {
        wp_send_json(false);
    }
    $variation_id = \WC_Data_Store::load('product')->find_matching_product_variation($source, wc_clean(wp_unslash($_POST)));
    wp_send_json($variation_id ? $source->get_available_variation($variation_id) : false);
}

function woocommerce_translation_meta_box($post): void
{
    if (!metadata_exists('post', $post->ID, '_corsivo_commerce_source')) {
        return;
    }
    remove_meta_box('woocommerce-product-data', 'product', 'normal');
    add_meta_box('corsivo-commerce-source', __('Shared product data', 'corsivo-multilingual'), __NAMESPACE__ . '\\render_woocommerce_commerce_source', 'product', 'normal', 'high');
}

function render_woocommerce_commerce_source($post): void
{
    $source_id = woocommerce_commerce_source_id($post->ID);
    echo '<p>' . esc_html__('Price, inventory, SKU, shipping and variations are managed on the original product.', 'corsivo-multilingual') . '</p>';
    if ($source_id && current_user_can('edit_post', $source_id)) {
        echo '<p><a href="' . esc_url(get_edit_post_link($source_id, 'raw')) . '">' . esc_html__('Edit original product', 'corsivo-multilingual') . '</a></p>';
    }
}
