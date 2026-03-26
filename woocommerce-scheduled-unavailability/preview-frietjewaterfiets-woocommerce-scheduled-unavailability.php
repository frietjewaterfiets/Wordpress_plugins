<?php
/**
 * Plugin Name: WooCommerce Scheduled Unavailability
 * Plugin URI: https://github.com/frietjewaterfiets
 * Description: Adds a product inventory option to schedule when a product becomes unavailable and is automatically set to out of stock.
 * Version: 1.0.0
 * Author: Frietjewaterfiets
 * Author URI: https://github.com/frietjewaterfiets
 * Requires Plugins: woocommerce
 * Text Domain: wc-scheduled-unavailability
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('WC_Scheduled_Unavailability')) {
    class WC_Scheduled_Unavailability {
        const META_ENABLED        = '_wcsu_unavailable_enabled';
        const META_DATETIME_LOCAL = '_wcsu_unavailable_datetime_local';
        const META_TIMESTAMP_UTC  = '_wcsu_unavailable_timestamp_utc';
        const CRON_HOOK           = 'wcsu_make_product_unavailable';

        public function __construct() {
            add_action('woocommerce_product_options_inventory_product_data', [$this, 'add_inventory_fields']);
            add_action('woocommerce_admin_process_product_object', [$this, 'save_product_fields']);

            add_action(self::CRON_HOOK, [$this, 'make_product_unavailable']);

            add_action('init', [$this, 'process_overdue_products']);
            add_filter('woocommerce_product_is_in_stock', [$this, 'force_product_out_of_stock_state'], 10, 2);
            add_filter('woocommerce_variation_is_in_stock', [$this, 'force_variation_out_of_stock_state'], 10, 2);
            add_filter('woocommerce_is_purchasable', [$this, 'force_product_not_purchasable'], 10, 2);
            add_filter('woocommerce_variation_is_purchasable', [$this, 'force_variation_not_purchasable'], 10, 2);
        }

        public static function activate() {
            if (!wp_next_scheduled('wcsu_process_overdue_products_event')) {
                wp_schedule_event(time() + 300, 'hourly', 'wcsu_process_overdue_products_event');
            }
        }

        public static function deactivate() {
            wp_clear_scheduled_hook('wcsu_process_overdue_products_event');

            $scheduled = _get_cron_array();
            if (!is_array($scheduled)) {
                return;
            }

            foreach ($scheduled as $timestamp => $hooks) {
                if (empty($hooks[self::CRON_HOOK])) {
                    continue;
                }

                foreach ($hooks[self::CRON_HOOK] as $event) {
                    if (!empty($event['args'])) {
                        wp_unschedule_event($timestamp, self::CRON_HOOK, $event['args']);
                    }
                }
            }
        }

        public function add_inventory_fields() {
            echo '<div class="options_group">';

            woocommerce_wp_checkbox([
                'id'          => self::META_ENABLED,
                'label'       => __('Scheduled unavailability', 'wc-scheduled-unavailability'),
                'description' => __('Enable a date and time when this product should automatically become unavailable for sale.', 'wc-scheduled-unavailability'),
                'desc_tip'    => true,
            ]);

            woocommerce_wp_text_input([
                'id'                => self::META_DATETIME_LOCAL,
                'label'             => __('Unavailable from', 'wc-scheduled-unavailability'),
                'description'       => __('Set the date and time when the product must be set to out of stock. Uses your WordPress site timezone.', 'wc-scheduled-unavailability'),
                'desc_tip'          => true,
                'type'              => 'datetime-local',
                'custom_attributes' => [
                    'step' => 60,
                ],
            ]);

            echo '</div>';
        }

        public function save_product_fields($product) {
            if (!$product instanceof WC_Product) {
                return;
            }

            $product_id     = $product->get_id();
            $enabled        = isset($_POST[self::META_ENABLED]) ? 'yes' : 'no';
            $datetime_local = isset($_POST[self::META_DATETIME_LOCAL]) ? sanitize_text_field(wp_unslash($_POST[self::META_DATETIME_LOCAL])) : '';

            $product->update_meta_data(self::META_ENABLED, $enabled);
            $product->update_meta_data(self::META_DATETIME_LOCAL, $datetime_local);

            $old_timestamp = (int) get_post_meta($product_id, self::META_TIMESTAMP_UTC, true);
            if ($old_timestamp > 0) {
                wp_clear_scheduled_hook(self::CRON_HOOK, [$product_id]);
            }

            if ('yes' !== $enabled || empty($datetime_local)) {
                $product->delete_meta_data(self::META_TIMESTAMP_UTC);
                return;
            }

            $timestamp_utc = $this->local_datetime_to_utc_timestamp($datetime_local);
            if (!$timestamp_utc) {
                $product->delete_meta_data(self::META_TIMESTAMP_UTC);
                return;
            }

            $product->update_meta_data(self::META_TIMESTAMP_UTC, $timestamp_utc);

            if ($timestamp_utc <= time()) {
                add_action('woocommerce_after_product_object_save', function($saved_product) use ($product_id) {
                    if ((int) $saved_product->get_id() === (int) $product_id) {
                        $this->make_product_unavailable($product_id);
                    }
                }, 10, 1);
                return;
            }

            wp_schedule_single_event($timestamp_utc, self::CRON_HOOK, [$product_id]);
        }

        public function make_product_unavailable($product_id) {
            $product = wc_get_product($product_id);
            if (!$product) {
                return;
            }

            $enabled   = $product->get_meta(self::META_ENABLED, true);
            $timestamp = (int) $product->get_meta(self::META_TIMESTAMP_UTC, true);

            if ('yes' !== $enabled || $timestamp <= 0 || $timestamp > time()) {
                return;
            }

            $this->set_product_and_children_out_of_stock($product);
        }

        public function process_overdue_products() {
            static $ran = false;
            if ($ran) {
                return;
            }
            $ran = true;

            $args = [
                'status' => ['publish', 'private'],
                'limit'  => -1,
                'return' => 'ids',
                'meta_query' => [
                    'relation' => 'AND',
                    [
                        'key'   => self::META_ENABLED,
                        'value' => 'yes',
                    ],
                    [
                        'key'     => self::META_TIMESTAMP_UTC,
                        'value'   => time(),
                        'compare' => '<=',
                        'type'    => 'NUMERIC',
                    ],
                ],
            ];

            $product_ids = wc_get_products($args);
            if (empty($product_ids)) {
                return;
            }

            foreach ($product_ids as $product_id) {
                $this->make_product_unavailable($product_id);
            }
        }

        public function force_product_out_of_stock_state($in_stock, $product) {
            if ($this->is_scheduled_unavailable($product)) {
                return false;
            }

            return $in_stock;
        }

        public function force_variation_out_of_stock_state($in_stock, $variation) {
            if ($this->is_scheduled_unavailable($variation)) {
                return false;
            }

            return $in_stock;
        }

        public function force_product_not_purchasable($purchasable, $product) {
            if ($this->is_scheduled_unavailable($product)) {
                return false;
            }

            return $purchasable;
        }

        public function force_variation_not_purchasable($purchasable, $variation) {
            if ($this->is_scheduled_unavailable($variation)) {
                return false;
            }

            return $purchasable;
        }

        private function is_scheduled_unavailable($product) {
            if (!$product instanceof WC_Product) {
                return false;
            }

            $target_product = $product;

            if ($product->is_type('variation')) {
                $parent_id = $product->get_parent_id();
                if ($parent_id) {
                    $parent_product = wc_get_product($parent_id);
                    if ($parent_product) {
                        $target_product = $parent_product;
                    }
                }
            }

            $enabled   = $target_product->get_meta(self::META_ENABLED, true);
            $timestamp = (int) $target_product->get_meta(self::META_TIMESTAMP_UTC, true);

            return ('yes' === $enabled && $timestamp > 0 && $timestamp <= time());
        }

        private function set_product_and_children_out_of_stock(WC_Product $product) {
            $this->apply_out_of_stock($product);

            if ($product->is_type('variable')) {
                foreach ($product->get_children() as $variation_id) {
                    $variation = wc_get_product($variation_id);
                    if ($variation instanceof WC_Product_Variation) {
                        $this->apply_out_of_stock($variation);
                    }
                }

                WC_Product_Variable::sync($product->get_id());
            }
        }

        private function apply_out_of_stock(WC_Product $product) {
            $product->set_stock_status('outofstock');

            if ($product->managing_stock()) {
                $qty = $product->get_stock_quantity();
                if (null === $qty || $qty > 0) {
                    $product->set_stock_quantity(0);
                }
            }

            $product->save();
        }

        private function local_datetime_to_utc_timestamp($datetime_local) {
            $timezone = wp_timezone();

            try {
                $date = new DateTimeImmutable($datetime_local, $timezone);
            } catch (Exception $e) {
                return 0;
            }

            return $date->setTimezone(new DateTimeZone('UTC'))->getTimestamp();
        }
    }

    register_activation_hook(__FILE__, ['WC_Scheduled_Unavailability', 'activate']);
    register_deactivation_hook(__FILE__, ['WC_Scheduled_Unavailability', 'deactivate']);

    add_action('wcsu_process_overdue_products_event', function() {
        $instance = new WC_Scheduled_Unavailability();
        $instance->process_overdue_products();
    });

    add_action('plugins_loaded', function() {
        if (!class_exists('WooCommerce')) {
            return;
        }

        new WC_Scheduled_Unavailability();
    });
}
