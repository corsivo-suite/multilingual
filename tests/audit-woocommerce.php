<?php

namespace {
    if (PHP_SAPI !== 'cli' || defined('ABSPATH')) {
        exit(1);
    }
    define('ABSPATH', __DIR__);
    $GLOBALS['audit_hooks'] = [];
    function add_filter($hook, $callback, $priority = 10, $accepted_args = 1) { $GLOBALS['audit_hooks'][$hook][] = $callback; }
    function add_action($hook, $callback, $priority = 10, $accepted_args = 1) { add_filter($hook, $callback, $priority, $accepted_args); }
    function __($message, $domain) { return $message; }
    function metadata_exists($type, $id, $key) { return $key === '_corsivo_commerce_source' && $id === 20; }
    function get_post_type($id) { return in_array($id, [30, 31], true) ? 'product_variation' : 'product'; }
    function wp_get_post_parent_id($id) { return $id === 30 ? 20 : 10; }
    function get_post_meta($id, $key, $single) { return $id === 20 ? 10 : ''; }
    function wc_get_product($id) { return new WC_Product($id); }
    class WC_Data_Exception extends \Exception {
        private string $error_code;
        function __construct($code, $message) { parent::__construct($message); $this->error_code = $code; }
        function getErrorCode() { return $this->error_code; }
    }
    class WC_Product {
        function __construct(private int $id = 0, private string $type = 'simple', private int $parent = 0) {}
        function get_id() { return $this->id; }
        function get_parent_id($context = 'view') { return $this->parent; }
        function is_type($type) { return $this->type === $type; }
        function get_type() { return $this->type; }
    }
    class WC_Order_Item_Product {
        function get_product_id() { return 10; }
        function get_variation_id() { return 30; }
    }
}

namespace Corsivo\Multilingual {
    function get_translations($type, $id) { return []; }
    function get_relationship($type, $id) { return ['translation_group' => 1]; }
}

namespace {
    require dirname(__DIR__) . '/includes/integrations/woocommerce.php';
    $checks = [];
    function check($actual, $expected, $label) {
        global $checks;
        if ($actual !== $expected) {
            throw new \RuntimeException($label);
        }
        $checks[] = $label;
    }
    function rejects($callback, $code) {
        try {
            $callback();
        } catch (WC_Data_Exception $error) {
            return $error->getErrorCode() === $code;
        }
        return false;
    }
    \Corsivo\Multilingual\register_woocommerce_hooks();
    check(isset($GLOBALS['audit_hooks']['woocommerce_variation_before_set_stock']), true, 'Variation stock hook registered');
    check(isset($GLOBALS['audit_hooks']['woocommerce_updated_product_sales']), true, 'Sales synchronization hook registered');
    check(rejects(fn() => \Corsivo\Multilingual\protect_woocommerce_translation_properties(new WC_Product(0, 'variation', 20)), 'corsivo_shared_variations'), true, 'New translated variation blocked before persistence');
    check(rejects(fn() => \Corsivo\Multilingual\protect_woocommerce_translation_properties(new WC_Product(31, 'variation', 20)), 'corsivo_shared_variations'), true, 'Reparented translated variation blocked');
    check(rejects(fn() => \Corsivo\Multilingual\protect_woocommerce_translation_properties(new WC_Product(31, 'variation', 10)), 'corsivo_shared_variations'), false, 'Canonical variation remains editable');
    check(rejects(fn() => \Corsivo\Multilingual\protect_woocommerce_translation_stock(new WC_Product(30, 'variation', 20)), 'corsivo_shared_variations'), true, 'Legacy variation stock blocked');
    check(\Corsivo\Multilingual\woocommerce_translation_is_purchasable(true, new WC_Product(30, 'variation', 20)), false, 'Legacy variation purchase blocked');
    check(\Corsivo\Multilingual\woocommerce_translation_is_purchasable(true, new WC_Product(31, 'variation', 10)), true, 'Canonical variation purchase preserved');
    check(\Corsivo\Multilingual\woocommerce_commerce_source_id(30), 0, 'Legacy variation commerce identity rejected');
    check(\Corsivo\Multilingual\woocommerce_commerce_source_id(31), 31, 'Canonical variation commerce identity preserved');
    check(rejects(fn() => \Corsivo\Multilingual\normalize_woocommerce_order_item(new WC_Order_Item_Product()), 'corsivo_missing_commerce_source'), true, 'Legacy variation order blocked');
    echo json_encode(['passed' => count($checks), 'checks' => $checks], JSON_PRETTY_PRINT), "\n";
}
