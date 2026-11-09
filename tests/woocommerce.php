<?php

use function Corsivo\Multilingual\assign_language;
use function Corsivo\Multilingual\create_post_translation;
use function Corsivo\Multilingual\get_settings;
use function Corsivo\Multilingual\link_post_translation;
use function Corsivo\Multilingual\unlink_post_translation;
use function Corsivo\Multilingual\update_settings;
use function Corsivo\Multilingual\with_language;
use function Corsivo\Multilingual\woocommerce_commerce_source_id;

if (!defined('WP_CLI') || !WP_CLI || !defined('CORSIVO_MULTILINGUAL_TEST_RUNTIME') || !CORSIVO_MULTILINGUAL_TEST_RUNTIME
    || !str_starts_with(DB_NAME, 'corsivo_multilingual_phase1_') || $GLOBALS['wpdb']->prefix !== 'cmtest_') {
    throw new RuntimeException('An isolated Corsivo test runtime is required.');
}
if (!class_exists('WooCommerce') || !function_exists('Corsivo\\Multilingual\\register_woocommerce_hooks')) {
    throw new RuntimeException('WooCommerce and its Corsivo adapter must be active in the isolated runtime.');
}

$checks = [];
$products = [];
$orders = [];
$original_settings = get_settings();
$original_user = get_current_user_id();
$prefix = 'commerce-' . substr(wp_generate_uuid4(), 0, 8);
$check = static function ($actual, $expected, string $label) use (&$checks): void {
    if ($actual !== $expected) {
        throw new RuntimeException($label . ': expected ' . wp_json_encode($expected) . ', received ' . wp_json_encode($actual));
    }
    $checks[] = $label;
};
$valid = static function ($result) {
    if (is_wp_error($result)) {
        throw new RuntimeException($result->get_error_code() . ': ' . $result->get_error_message());
    }

    return $result;
};
$administrator = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID'])[0];
wp_set_current_user($administrator);

try {
    $valid(update_settings(['post_types' => array_values(array_unique(array_merge($original_settings['post_types'], ['product'])))]));
    WC()->session = new WC_Session_Handler();
    WC()->customer = new WC_Customer($administrator);
    WC()->cart = new WC_Cart();

    $source = new WC_Product_Simple();
    $source->set_name($prefix . ' Italian shirt');
    $source->set_status('publish');
    $source->set_regular_price('24.50');
    $source->set_price('24.50');
    $source->set_sku($prefix . '-sku');
    $source->set_manage_stock(true);
    $source->set_stock_quantity(5);
    $source->set_virtual(true);
    $source_id = $source->save();
    $products[] = $source_id;
    $valid(assign_language('post', $source_id, 'it'));
    $target_id = $valid(create_post_translation($source_id, 'en'));
    $products[] = $target_id;
    $check(woocommerce_commerce_source_id($target_id), $source_id, 'translation has one canonical commercial identity');
    $check(get_post_status($target_id), 'draft', 'product translation starts as a draft');
    $check(apply_filters('woocommerce_add_to_cart_product_id', $target_id), 0, 'draft translation cannot be purchased through normalizer');
    wp_update_post(['ID' => $target_id, 'post_status' => 'publish', 'post_title' => $prefix . ' English shirt']);
    $target = wc_get_product($target_id);
    $check($target->get_price(), '24.50', 'translated product reads source price');
    $check($target->get_sku(), $source->get_sku(), 'translated product displays source SKU');
    $check(get_post_meta($target_id, '_sku', true), '', 'translation does not create duplicate SKU storage');
    $check($target->get_stock_quantity(), 5, 'translated product reads source stock');
    $check(apply_filters('woocommerce_add_to_cart_product_id', $target_id), $source_id, 'classic and AJAX cart normalizer returns canonical ID');
    $check(apply_filters('woocommerce_store_api_add_to_cart_data', ['id' => $target_id, 'quantity' => 1])['id'], $source_id, 'Store API cart normalizer returns canonical ID');

    $discount = static function ($price) {
        return $price === '' ? '' : number_format((float) $price * 0.9, 2, '.', '');
    };
    foreach ([1, 10] as $discount_priority) {
        add_filter('woocommerce_product_get_price', $discount, $discount_priority);
        add_filter('woocommerce_product_get_regular_price', $discount, $discount_priority);
        try {
            $check(wc_get_product($source_id)->get_price(), '22.05', 'source price filter applies once at priority ' . $discount_priority);
            $check(wc_get_product($target_id)->get_price(), '22.05', 'translated price filter applies once at priority ' . $discount_priority);
            $check(wc_get_product($target_id)->get_regular_price(), '22.05', 'translated regular-price filter applies once at priority ' . $discount_priority);
            $check(wc_get_product($target_id)->get_price('edit'), '24.50', 'filtered display leaves translated stored price unchanged');
            $discounted_key = WC()->cart->add_to_cart($target_id, 1);
            $check(WC()->cart->get_cart_item($discounted_key)['data']->get_price(), '22.05', 'cart price equals translated display price with a non-idempotent filter');
        } finally {
            WC()->cart->empty_cart();
            remove_filter('woocommerce_product_get_price', $discount, $discount_priority);
            remove_filter('woocommerce_product_get_regular_price', $discount, $discount_priority);
        }
    }

    $source->set_regular_price('31.00');
    $source->set_price('31.00');
    $source->save();
    $check($target->get_price(), '31.00', 'previously loaded translation sees changed source price');
    $check(get_post_meta($target_id, '_price', true), '31.00', 'catalog price snapshot synchronizes through CRUD');
    $target->set_regular_price('1');
    $target->set_price('1');
    $target->set_stock_quantity(1000);
    $target->save();
    $check(get_post_meta($target_id, '_price', true), '31.00', 'editing translation cannot create an independent price');
    $check((int) get_post_meta($target_id, '_stock', true), 5, 'editing translation cannot create independent inventory');
    $check(wc_get_product($source_id)->get_stock_quantity(), 5, 'editing translation leaves canonical inventory unchanged');

    $sales_store = WC_Data_Store::load('product');
    $sales_store->update_product_sales($source_id, 3, 'increase');
    $check(wc_get_product($target_id)->get_total_sales('edit'), 3, 'direct sales increments synchronize translated catalog data');
    $check((int) $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare("SELECT total_sales FROM {$GLOBALS['wpdb']->wc_product_meta_lookup} WHERE product_id = %d", $target_id)), 3, 'translated popularity lookup includes canonical sales');
    $sales_store->update_product_sales($source_id, 2, 'decrease');
    $check(wc_get_product($target_id)->get_total_sales('edit'), 1, 'sales reversals synchronize translated catalog data');

    $source_key = WC()->cart->add_to_cart($source_id, 2);
    $target_key = WC()->cart->add_to_cart($target_id, 2);
    $check(is_string($source_key), true, 'canonical product added to cart');
    $check($target_key, $source_key, 'direct translated product uses same cart key');
    $check(count(WC()->cart->get_cart()), 1, 'mixed languages produce one cart row');
    $cart_item = WC()->cart->get_cart_item($source_key);
    $check($cart_item['product_id'], $source_id, 'cart row stores canonical product ID');
    $check($cart_item['data']->get_id(), $source_id, 'cart row stores canonical product object');
    $check($cart_item['quantity'], 4, 'mixed-language quantities aggregate');
    $check(WC()->cart->add_to_cart($target_id, 2), false, 'direct translated addition cannot bypass aggregated stock');
    $check(WC()->cart->get_cart_item($source_key)['quantity'], 4, 'rejected addition leaves cart quantity unchanged');
    with_language('en', static function () use ($check, $cart_item, $target_id, $prefix) {
        $check(apply_filters('woocommerce_cart_item_name', 'original', $cart_item), $prefix . ' English shirt', 'classic cart displays current-language title');
        $check(apply_filters('woocommerce_cart_item_permalink', '', $cart_item), get_permalink($target_id), 'classic cart uses current-language permalink');
        $check(apply_filters('woocommerce_cart_item_name', '<a href="/en/product/">' . $prefix . ' Italian shirt</a>', $cart_item), '<a href="/en/product/">' . $prefix . ' English shirt</a>', 'classic cart preserves its product link markup');
    });

    $order = wc_create_order();
    $orders[] = $order;
    WC()->cart->calculate_totals();
    WC()->checkout()->create_order_line_items($order, WC()->cart);
    $order->calculate_totals();
    $order->save();
    $order_items = array_values($order->get_items());
    $check($order_items[0]->get_product_id(), $source_id, 'checkout order line stores canonical product');
    $check($order_items[0]->get_quantity(), 4, 'checkout order aggregates translated quantity');
    wc_reduce_stock_levels($order->get_id());
    $check(wc_get_product($source_id)->get_stock_quantity(), 1, 'order reduces canonical inventory once');
    $check(wc_get_product($target_id)->get_stock_quantity(), 1, 'translated inventory reflects order reduction');
    wc_reduce_stock_levels($order->get_id());
    $check(wc_get_product($source_id)->get_stock_quantity(), 1, 'repeated stock reduction remains idempotent');
    $direct_order = wc_create_order();
    $orders[] = $direct_order;
    $direct_order->add_product(wc_get_product($target_id), 1);
    $direct_order->save();
    $check(array_values($direct_order->get_items())[0]->get_product_id(), $source_id, 'direct order creation canonicalizes translated product');

    $blocked = false;
    try {
        wc_update_product_stock($target_id, 400);
    } catch (WC_Data_Exception $exception) {
        $blocked = $exception->getErrorCode() === 'corsivo_shared_stock';
    }
    $check($blocked, true, 'direct stock mutation of translated ID fails closed');
    $check(wc_get_product($source_id)->get_stock_quantity(), 1, 'blocked stock mutation does not alter source stock');

    WC()->cart->empty_cart();
    $source = wc_get_product($source_id);
    $source->set_stock_quantity(10);
    $source->set_sold_individually(true);
    $source->save();
    $check(is_string(WC()->cart->add_to_cart($source_id)), true, 'sold-individually source enters cart');
    $check(WC()->cart->add_to_cart($target_id), false, 'translation cannot bypass sold-individually rule');
    WC()->cart->empty_cart();

    $source->set_sold_individually(false);
    $source->save();
    $language_before_store = Corsivo\Multilingual\current_language();
    $store_request = new WP_REST_Request('POST', '/wc/store/v1/cart/add-item');
    $store_request->set_header('Nonce', wp_create_nonce('wc_store_api'));
    $store_request->set_param('id', $target_id);
    $store_request->set_param('quantity', 2);
    $store_request->set_param('corsivo_language', 'en');
    $store_response = rest_do_request($store_request);
    $check($store_response->get_status(), 201, 'authenticated Store API accepts translated product');
    $store_items = $store_response->get_data()['items'];
    $check($store_items[0]['id'], $source_id, 'Store API response retains canonical commerce ID');
    $check($store_items[0]['name'], $prefix . ' English shirt', 'Store API response displays translated product title');
    $check($store_items[0]['permalink'], get_permalink($target_id), 'Store API response displays translated permalink');
    $check(Corsivo\Multilingual\current_language(), $language_before_store, 'Store API restores calling language after response');
    $catalog_request = new WP_REST_Request('GET', '/wc/store/v1/products');
    $catalog_request->set_param('include', [$source_id, $target_id]);
    $catalog_request->set_param('corsivo_language', 'en');
    $catalog_response = rest_do_request($catalog_request);
    $check($catalog_response->get_status(), 200, 'Store API translated catalog responds successfully');
    $check(array_column($catalog_response->get_data(), 'id'), [$target_id], 'Store API catalog selects one language before pagination');
    $catalog_request->set_param('corsivo_language', 'unknown');
    $check(rest_do_request($catalog_request)->get_status(), 400, 'Store API rejects unknown language');
    $check(Corsivo\Multilingual\current_language(), $language_before_store, 'invalid Store API request does not leak language context');
    WC()->cart->empty_cart();

    $attribute = new WC_Product_Attribute();
    $attribute->set_name('Size');
    $attribute->set_options(['Small', 'Large']);
    $attribute->set_visible(true);
    $attribute->set_variation(true);
    $variable = new WC_Product_Variable();
    $variable->set_name($prefix . ' Variable');
    $variable->set_status('publish');
    $variable->set_attributes([$attribute]);
    $variable_id = $variable->save();
    $products[] = $variable_id;
    $valid(assign_language('post', $variable_id, 'it'));
    $variation = new WC_Product_Variation();
    $variation->set_parent_id($variable_id);
    $variation->set_status('publish');
    $variation->set_attributes(['size' => 'Small']);
    $variation->set_regular_price('12');
    $variation->set_price('12');
    $variation->set_manage_stock(true);
    $variation->set_stock_quantity(3);
    $variation_id = $variation->save();
    $products[] = $variation_id;
    WC_Product_Variable::sync($variable_id);
    $variable_target_id = $valid(create_post_translation($variable_id, 'en'));
    $products[] = $variable_target_id;
    wp_update_post(['ID' => $variable_target_id, 'post_status' => 'publish']);
    $variable_target = wc_get_product($variable_target_id);
    $check($variable_target->get_type(), 'variable', 'translated variable product retains native product type');
    $check(array_map('intval', $variable_target->get_children()), [$variation_id], 'variable translation uses original variation IDs');
    $check($variable_target->get_variation_prices()['price'][$variation_id], '12.00', 'translated variation range uses original prices');
    $check($variable_target->get_variation_attributes(), ['Size' => ['Small']], 'translated form exposes source variation attributes');

    $translated_variation = new WC_Product_Variation();
    $translated_variation->set_parent_id($variable_target_id);
    $translated_variation->set_regular_price('1');
    $blocked = false;
    try {
        $translated_variation->save();
    } catch (WC_Data_Exception $exception) {
        $blocked = $exception->getErrorCode() === 'corsivo_shared_variations';
    }
    $check($blocked, true, 'CRUD cannot create independent variations under a translated product');
    $check($translated_variation->get_id(), 0, 'rejected translated variation is not persisted');
    $variation->set_parent_id($variable_target_id);
    $blocked = false;
    try {
        $variation->save();
    } catch (WC_Data_Exception $exception) {
        $blocked = $exception->getErrorCode() === 'corsivo_shared_variations';
    }
    $check($blocked, true, 'CRUD cannot move canonical variations onto a translated product');
    $check(wp_get_post_parent_id($variation_id), $variable_id, 'rejected variation move preserves canonical ownership');
    $variation->set_parent_id($variable_id);

    $legacy_variation_id = wp_insert_post([
        'post_type' => 'product_variation',
        'post_status' => 'publish',
        'post_parent' => $variable_target_id,
        'post_title' => $prefix . ' Legacy independent variation',
        'meta_input' => ['_regular_price' => '1', '_price' => '1', '_manage_stock' => 'yes', '_stock' => 100, 'attribute_size' => 'Small'],
    ]);
    $products[] = $legacy_variation_id;
    $check(woocommerce_commerce_source_id($legacy_variation_id), 0, 'existing independent translated variation has no valid commercial identity');
    $check(wc_get_product($legacy_variation_id)->is_purchasable(), false, 'existing independent translated variation cannot be purchased');
    $check(apply_filters('woocommerce_add_to_cart_product_id', $legacy_variation_id), 0, 'cart normalizer rejects existing independent translated variations');
    $blocked = false;
    try {
        wc_update_product_stock($legacy_variation_id, 200);
    } catch (WC_Data_Exception $exception) {
        $blocked = $exception->getErrorCode() === 'corsivo_shared_variations';
    }
    $check($blocked, true, 'stock API rejects existing independent translated variations');
    $check((int) get_post_meta($legacy_variation_id, '_stock', true), 100, 'rejected variation stock update leaves inventory unchanged');
    $legacy_order_item = new WC_Order_Item_Product();
    $legacy_order_item->set_product(wc_get_product($legacy_variation_id));
    $blocked = false;
    try {
        $legacy_order_item->save();
    } catch (WC_Data_Exception $exception) {
        $blocked = $exception->getErrorCode() === 'corsivo_missing_commerce_source';
    }
    $check($blocked, true, 'order lines reject existing independent translated variations');
    $variation_discount = static function (array $prices) use ($discount): array {
        foreach ($prices as $property => $variation_prices) {
            $prices[$property] = array_map($discount, $variation_prices);
        }

        return $prices;
    };
    add_filter('woocommerce_variation_prices', $variation_discount, 20);
    try {
        $discounted_source = new WC_Product_Variable($variable_id);
        $discounted_target = new WC_Product_Variable($variable_target_id);
        $check($discounted_source->get_variation_prices()['price'][$variation_id], '10.80', 'source variation-array discount applies once');
        $check($discounted_target->get_variation_prices()['price'][$variation_id], '10.80', 'translated variation-array discount applies once');
        $check($discounted_target->get_variation_prices()['price'][$variation_id], '10.80', 'cached translated variation range does not accumulate discounts');
    } finally {
        remove_filter('woocommerce_variation_prices', $variation_discount, 20);
    }
    $variation_key = WC()->cart->add_to_cart(apply_filters('woocommerce_add_to_cart_product_id', $variable_target_id), 2, $variation_id, ['attribute_size' => 'Small']);
    $check(is_string($variation_key), true, 'translated variable form adds canonical variation');
    $check(WC()->cart->get_cart_item($variation_key)['product_id'], $variable_id, 'variable cart parent ID is canonical');
    $check(WC()->cart->get_cart_item($variation_key)['variation_id'], $variation_id, 'variable cart variation ID remains canonical');
    $check(WC()->cart->add_to_cart($variable_id, 2, $variation_id, ['attribute_size' => 'Small']), false, 'variable translations share aggregated variation stock');
    $check(WC()->cart->add_to_cart($variable_target_id, 1, $variation_id, ['attribute_size' => 'Small']), false, 'un-normalized direct variable call fails closed on parent mismatch');
    WC()->cart->empty_cart();
    $store_variable_request = new WP_REST_Request('POST', '/wc/store/v1/cart/add-item');
    $store_variable_request->set_header('Nonce', wp_create_nonce('wc_store_api'));
    $store_variable_request->set_param('id', $variable_target_id);
    $store_variable_request->set_param('quantity', 2);
    $store_variable_request->set_param('variation', [['attribute' => 'Size', 'value' => 'Small']]);
    $store_variable_request->set_param('corsivo_language', 'en');
    $store_variable_response = rest_do_request($store_variable_request);
    $check($store_variable_response->get_status(), 201, 'Store API resolves translated variable product to original variation');
    $check($store_variable_response->get_data()['items'][0]['id'], $variation_id, 'Store API uses canonical variation ID');
    $variation->set_regular_price('18');
    $variation->set_price('18');
    $variation->save();
    WC_Product_Variable::sync($variable_id);
    $check(wc_get_product($variable_target_id)->get_variation_prices()['price'][$variation_id], '18.00', 'variation price change invalidates translated range cache');

    $variable_order = wc_create_order();
    $orders[] = $variable_order;
    $variable_order->add_product(wc_get_product($variation_id), 2);
    $variable_order->save();
    wc_reduce_stock_levels($variable_order->get_id());
    $check(wc_get_product($variation_id)->get_stock_quantity(), 1, 'variable order reduces the single original variation stock');
    $check(wc_get_product($variable_target_id)->get_children(), wc_get_product($variable_id)->get_children(), 'translation never creates independent variation posts');

    $external = new WC_Product_External();
    $external->set_name($prefix . ' External');
    $external->set_status('publish');
    $external_id = $external->save();
    $products[] = $external_id;
    $valid(assign_language('post', $external_id, 'it'));
    $check(create_post_translation($external_id, 'en')->get_error_code(), 'corsivo_unsupported_product', 'unsupported product type rejected before creating translation');
    $independent = new WC_Product_Simple();
    $independent->set_name($prefix . ' Independent');
    $independent->set_status('publish');
    $independent_id = $independent->save();
    $products[] = $independent_id;
    $valid(assign_language('post', $independent_id, 'fr'));
    $check(link_post_translation($source_id, $independent_id, 'fr')->get_error_code(), 'corsivo_product_identity', 'independent commercial products cannot be linked destructively');
    $check(unlink_post_translation($source_id, $target_id)->get_error_code(), 'corsivo_product_identity', 'commercial translation cannot become a detached inventory clone');
    $target_french = $valid(create_post_translation($target_id, 'fr'));
    $products[] = $target_french;
    $check(woocommerce_commerce_source_id($target_french), $source_id, 'translation of a translation retains original commercial root');

    update_post_meta($target_id, '_corsivo_commerce_source', 999999999);
    $check(woocommerce_commerce_source_id($target_id), 0, 'missing original fails closed');
    $check(wc_get_product($target_id)->is_purchasable(), false, 'orphan translation cannot be purchased');
    $check(apply_filters('woocommerce_add_to_cart_product_id', $target_id), 0, 'orphan translation cannot normalize to an independent product');
    $check(WC()->cart->add_to_cart($target_id), false, 'orphan direct-cart addition fails closed');
    update_post_meta($target_id, '_corsivo_commerce_source', $source_id);

    $javascript = <<<'JS'
const assert = require('node:assert/strict');
let middleware;
global.window = { location: new URL('https://shop.example/en/cart/'), wp: { apiFetch: { use: (callback) => { middleware = callback; } } } };
JS;
    $javascript .= Corsivo\Multilingual\woocommerce_store_language_middleware('en', 'https://shop.example/wp-json/');
    $javascript .= <<<'JS'
const passed = [];
const verify = (label, callback) => { callback(); passed.push(label); };
const request = (options) => middleware(options, (rewritten) => rewritten);
verify('Store middleware gives catalog requests a language-specific cache URL', () => assert.equal(request({ path: '/wc/store/v1/products?page=2' }).path, '/wc/store/v1/products?page=2&corsivo_language=en'));
verify('Store middleware preserves nonce and cart tokens', () => {
    const headers = { Nonce: 'nonce-value', 'Cart-Token': 'cart-token' };
    assert.equal(request({ path: '/wc/store/v1/cart', headers }).headers, headers);
});
verify('Store middleware preserves an explicitly selected language', () => assert.equal(request({ path: '/wc/store/v1/cart?corsivo_language=fr' }).path, '/wc/store/v1/cart?corsivo_language=fr'));
verify('Store middleware handles absolute Store API URLs', () => assert.equal(request({ url: 'https://shop.example/wp-json/wc/store/v1/cart' }).url, 'https://shop.example/wp-json/wc/store/v1/cart?corsivo_language=en'));
verify('Store middleware supports plain REST permalinks', () => assert.equal(request({ url: 'https://shop.example/?rest_route=%2Fwc%2Fstore%2Fv1%2Fcart' }).url, 'https://shop.example/?rest_route=%2Fwc%2Fstore%2Fv1%2Fcart&corsivo_language=en'));
verify('Store middleware leaves third-party URLs unchanged', () => {
    const options = { url: 'https://external.example/wc/store/v1/cart' };
    assert.equal(request(options), options);
});
verify('Store middleware leaves WordPress editor and management APIs unchanged', () => {
    const options = { path: '/wp/v2/posts' };
    assert.equal(request(options), options);
});
verify('Store middleware propagates language into batched cart requests without mutating their bodies', () => {
    const body = { id: 12, quantity: 2 };
    const original = { path: '/wc/store/v1/batch', data: { requests: [{ path: '/wc/store/v1/cart/add-item', body }] } };
    const rewritten = request(original);
    assert.equal(rewritten.data.requests[0].path, '/wc/store/v1/cart/add-item?corsivo_language=en');
    assert.equal(rewritten.data.requests[0].body, body);
    assert.equal(original.data.requests[0].path, '/wc/store/v1/cart/add-item');
});
process.stdout.write(JSON.stringify(passed));
JS;
    $node = proc_open(['node', '-'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
    if (!is_resource($node)) {
        throw new RuntimeException('Node.js is required for the Store API middleware checks.');
    }
    fwrite($pipes[0], $javascript);
    fclose($pipes[0]);
    $javascript_output = stream_get_contents($pipes[1]);
    $javascript_errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($node) !== 0) {
        throw new RuntimeException($javascript_errors);
    }
    foreach (json_decode($javascript_output, true, 512, JSON_THROW_ON_ERROR) as $javascript_check) {
        $check(true, true, $javascript_check);
    }

    WP_CLI::log(wp_json_encode(['checks' => count($checks), 'passed' => $checks], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
} finally {
    if (WC()->cart) {
        WC()->cart->empty_cart();
    }
    foreach (array_reverse($orders) as $order) {
        $order->delete(true);
    }
    foreach (array_reverse($products) as $product_id) {
        wp_delete_post($product_id, true);
    }
    update_settings($original_settings);
    wp_set_current_user($original_user);
}
