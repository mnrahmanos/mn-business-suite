<?php
if (!defined('ABSPATH')) exit;

/**
 * Elementor / PRO Elements WooCommerce Checkout compatibility.
 *
 * The Elementor Checkout widget renders WooCommerce's checkout form. This
 * adapter detects the widget page and marks the frontend so the shared capture
 * script can target the widget's form without depending on Elementor Pro APIs.
 */
class MNBS_Elementor_Adapter {
    private static $instance = null;

    public static function instance() {
        if (null === self::$instance) self::$instance = new self();
        return self::$instance;
    }

    private function __construct() {
        add_filter('body_class', array($this, 'body_class'));
    }

    private function contains_checkout_widget($nodes) {
        if (!is_array($nodes)) return false;

        if (isset($nodes['widgetType']) && is_string($nodes['widgetType'])) {
            $type = strtolower($nodes['widgetType']);
            $supported = array(
                'woocommerce-checkout-page',
                'woocommerce-checkout',
                'wc-checkout',
                'woocommerce_checkout'
            );
            if (in_array($type, $supported, true)) return true;
        }

        foreach ($nodes as $value) {
            if (is_array($value) && $this->contains_checkout_widget($value)) {
                return true;
            }
        }
        return false;
    }

    public function has_checkout_widget($post_id = 0) {
        if (!$post_id) $post_id = get_queried_object_id();
        if (!$post_id) return false;

        $data = get_post_meta($post_id, '_elementor_data', true);
        if (!is_string($data) || '' === $data) return false;

        // Parse Elementor's saved document first; use string checks as a safe fallback.
        $decoded = json_decode($data, true);
        if (is_array($decoded) && $this->contains_checkout_widget($decoded)) return true;

        $needles = array(
            '"widgetType":"woocommerce-checkout-page"',
            '"widgetType":"woocommerce-checkout"',
            '"widgetType":"wc-checkout"',
            '"widgetType":"woocommerce_checkout"'
        );
        foreach ($needles as $needle) {
            if (false !== strpos($data, $needle)) return true;
        }
        return false;
    }

    public function body_class($classes) {
        if ($this->has_checkout_widget()) {
            $classes[] = 'mnbs-elementor-checkout';
        }
        return $classes;
    }
}
