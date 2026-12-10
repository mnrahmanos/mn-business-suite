<?php
if (!defined('ABSPATH')) exit;

class MNBS_Core {
    private static $instance = null;
    public static function instance() {
        if (null === self::$instance) self::$instance = new self();
        return self::$instance;
    }

    private function __construct() {
        add_action('admin_menu', array($this, 'admin_menu'));
        add_action('admin_init', array($this, 'register_settings'));
        add_action('admin_init', array($this, 'load_admin_language'), 1);
        add_action('rest_api_init', array($this, 'register_rest_routes'));
        add_action('admin_post_mnbs_generate_api_secret', array($this, 'generate_api_secret'));
        add_action('admin_post_mnbs_row_action', array($this, 'handle_row_action'));
        add_action('admin_post_mnbs_order_update', array($this, 'handle_order_update'));
        add_action('admin_post_mnbs_bulk_order_status', array($this, 'handle_bulk_order_status'));
        add_action('admin_post_mnbs_order_trash', array($this, 'handle_order_trash'));
        add_action('admin_post_mnbs_export_incomplete', array($this, 'export_incomplete')); 
        add_filter('cron_schedules', array($this, 'add_cron_schedule'));
        add_action('mnbs_mark_abandoned_checkouts', array($this, 'mark_stale_checkouts'));
        add_action('admin_enqueue_scripts', array($this, 'admin_assets'));
        add_action('wp_enqueue_scripts', array($this, 'frontend_assets'));
        add_action('wp_ajax_mnbs_capture_checkout', array($this, 'capture_checkout'));
        add_action('wp_ajax_nopriv_mnbs_capture_checkout', array($this, 'capture_checkout'));

        // Checkout privacy notice and auto-capture are handled by the frontend adapter.
        add_action('woocommerce_checkout_create_order', array($this, 'attach_attempt_to_order'), 10, 2);
        add_action('woocommerce_checkout_order_processed', array($this, 'mark_converted'), 10, 3);
    }

    public function register_settings() {
        register_setting('mnbs_settings_group', 'mnbs_business_name', array(
            'type' => 'string',
            'sanitize_callback' => 'sanitize_text_field',
            'default' => get_bloginfo('name')
        ));
        register_setting('mnbs_settings_group', 'mnbs_abandoned_minutes', array(
            'type' => 'integer',
            'sanitize_callback' => array($this, 'sanitize_abandoned_minutes'),
            'default' => 15
        ));

        // Incomplete Orders has its own isolated template settings.
        register_setting('mnbs_incomplete_settings_group', 'mnbs_io_site_name', array(
            'type' => 'string', 'sanitize_callback' => 'sanitize_text_field', 'default' => get_bloginfo('name')
        ));
        register_setting('mnbs_incomplete_settings_group', 'mnbs_io_site_url', array(
            'type' => 'string', 'sanitize_callback' => 'esc_url_raw', 'default' => home_url('/')
        ));
        register_setting('mnbs_incomplete_settings_group', 'mnbs_io_whatsapp_template', array(
            'type' => 'string', 'sanitize_callback' => 'sanitize_textarea_field',
            'default' => "হ্যালো {{customer_name}}, আপনার {{product_name}} অর্ডারটি সম্পূর্ণ হয়নি। কোনো সহযোগিতা প্রয়োজন হলে আমাদের জানাবেন।\nধন্যবাদ,\n{{site_name}}"
        ));
        register_setting('mnbs_incomplete_settings_group', 'mnbs_io_email_subject', array(
            'type' => 'string', 'sanitize_callback' => 'sanitize_text_field', 'default' => 'Incomplete Order – {{product_name}}'
        ));
        register_setting('mnbs_incomplete_settings_group', 'mnbs_io_email_body', array(
            'type' => 'string', 'sanitize_callback' => 'sanitize_textarea_field',
            'default' => "হ্যালো {{customer_name}},\n\nআপনি আমাদের ওয়েবসাইটে {{product_name}} অর্ডার শুরু করেছিলেন কিন্তু সম্পূর্ণ করেননি।\nতারিখ: {{order_date}}\n\nশুভেচ্ছা,\n{{site_name}}\n{{site_url}}"
        ));
    }

    public function register_rest_routes() {
        register_rest_route('mnbs/v1', '/checkout-event', array(
            'methods' => 'POST',
            'callback' => array($this, 'receive_external_event'),
            'permission_callback' => array($this, 'verify_external_signature')
        ));
    }

    public function generate_api_secret() {
        if (!current_user_can('manage_options')) wp_die('Unauthorized', 403);
        check_admin_referer('mnbs_generate_api_secret');
        update_option('mnbs_api_secret', wp_generate_password(64, false, false), false);
        wp_safe_redirect(add_query_arg(array('page' => 'mnbs-settings', 'mnbs_secret_generated' => '1'), admin_url('admin.php')));
        exit;
    }

    public function verify_external_signature($request) {
        $secret = (string) get_option('mnbs_api_secret', '');
        if (!$secret) return new WP_Error('mnbs_api_not_configured', 'Integration API is not configured.', array('status' => 503));

        $timestamp = (string) $request->get_header('x-mnbs-timestamp');
        $signature = (string) $request->get_header('x-mnbs-signature');
        if (!$timestamp || !$signature || !ctype_digit($timestamp)) {
            return new WP_Error('mnbs_signature_missing', 'Missing integration signature.', array('status' => 401));
        }
        if (abs(time() - (int) $timestamp) > 300) {
            return new WP_Error('mnbs_signature_expired', 'Request timestamp expired.', array('status' => 401));
        }

        $raw_body = $request->get_body();
        $expected = hash_hmac('sha256', $timestamp . '.' . $raw_body, $secret);
        if (!hash_equals($expected, strtolower($signature))) {
            return new WP_Error('mnbs_signature_invalid', 'Invalid integration signature.', array('status' => 401));
        }
        return true;
    }

    public function receive_external_event($request) {
        $data = $request->get_json_params();
        if (!is_array($data)) {
            return new WP_Error('mnbs_invalid_json', 'A JSON request body is required.', array('status' => 400));
        }

        $platform = isset($data['platform']) ? sanitize_key($data['platform']) : '';
        $session_id = isset($data['session_id']) ? sanitize_text_field($data['session_id']) : '';
        $event_type = isset($data['event_type']) ? sanitize_key($data['event_type']) : 'checkout_updated';
        $allowed_events = array('checkout_started', 'checkout_updated', 'checkout_abandoned', 'order_completed');
        if (!$platform || !$session_id || !in_array($event_type, $allowed_events, true)) {
            return new WP_Error('mnbs_invalid_event', 'platform, session_id and a supported event_type are required.', array('status' => 400));
        }

        $session_key = hash('sha256', $platform . ':' . $session_id);
        global $wpdb;
        $table = $wpdb->prefix . 'mnbs_abandoned';
        $now = current_time('mysql');

        // A trusted completion event only updates the existing record; it need not resend personal data.
        if ('order_completed' === $event_type) {
            $updated = $wpdb->update($table, array(
                'status' => 'converted',
                'converted_order_id' => isset($data['order_id']) ? absint($data['order_id']) : null,
                'updated_at' => $now
            ), array('session_key' => $session_key), array('%s', '%d', '%s'), array('%s'));
            return rest_ensure_response(array('success' => true, 'updated' => (bool) $updated, 'status' => 'completed'));
        }

        $consent = !empty($data['consent']) && true === filter_var($data['consent'], FILTER_VALIDATE_BOOLEAN);
        if (!$consent) {
            // Explicit withdrawal removes this platform/session's identifiable record.
            if (isset($data['consent']) && false === filter_var($data['consent'], FILTER_VALIDATE_BOOLEAN)) {
                $wpdb->delete($table, array('session_key' => $session_key), array('%s'));
                return rest_ensure_response(array('success' => true, 'deleted' => true, 'reason' => 'consent_withdrawn'));
            }
            return new WP_Error('mnbs_consent_required', 'Explicit customer consent is required before personal checkout data is sent.', array('status' => 403));
        }

        $customer = isset($data['customer']) && is_array($data['customer']) ? $data['customer'] : array();
        $name = isset($customer['name']) ? sanitize_text_field($customer['name']) : '';
        $phone = isset($customer['phone']) ? sanitize_text_field($customer['phone']) : '';
        $email = isset($customer['email']) ? sanitize_email($customer['email']) : '';
        $address = isset($customer['address']) ? sanitize_textarea_field($customer['address']) : '';
        if (!$name && !$phone && !$email) {
            return new WP_Error('mnbs_contact_required', 'At least one customer contact field is required for a recoverable record.', array('status' => 400));
        }

        $items = array();
        if (isset($data['items']) && is_array($data['items'])) {
            foreach (array_slice($data['items'], 0, 100) as $item) {
                if (!is_array($item)) continue;
                $items[] = array(
                    'product_id' => isset($item['product_id']) ? absint($item['product_id']) : 0,
                    'name' => isset($item['name']) ? sanitize_text_field($item['name']) : 'Product',
                    'quantity' => isset($item['quantity']) ? max(1, absint($item['quantity'])) : 1,
                    'line_total' => isset($item['line_total']) ? (float) $item['line_total'] : 0
                );
            }
        }

        $total = isset($data['cart_total']) ? (float) $data['cart_total'] : 0;
        $currency = isset($data['currency']) ? strtoupper(sanitize_text_field($data['currency'])) : '';
        $consent_at = isset($data['consent_at']) ? sanitize_text_field($data['consent_at']) : $now;
        $source_event_id = isset($data['event_id']) ? sanitize_text_field($data['event_id']) : '';
        $status = ('checkout_abandoned' === $event_type) ? 'abandoned' : 'active';
        $created = $wpdb->get_var($wpdb->prepare("SELECT created_at FROM {$table} WHERE session_key = %s", $session_key));
        $created = $created ? $created : $now;

        $wpdb->replace($table, array(
            'session_key' => $session_key,
            'customer_name' => $name,
            'phone' => $phone,
            'email' => $email,
            'address' => $address,
            'consent' => 1,
            'consent_at' => $consent_at,
            'source_platform' => $platform,
            'source_event_id' => $source_event_id,
            'cart_data' => wp_json_encode($items),
            'cart_total' => $total,
            'currency' => $currency,
            'status' => $status,
            'created_at' => $created,
            'updated_at' => $now
        ), array('%s','%s','%s','%s','%s','%d','%s','%s','%s','%s','%f','%s','%s','%s','%s'));

        if ($wpdb->last_error) {
            return new WP_Error('mnbs_storage_error', 'Could not save the checkout event.', array('status' => 500));
        }
        return rest_ensure_response(array('success' => true, 'status' => $status, 'platform' => $platform));
    }

    public function sanitize_abandoned_minutes($value) {
        $value = absint($value);
        if ($value < 5) $value = 5;
        if ($value > 1440) $value = 1440;
        return $value;
    }

    public function add_cron_schedule($schedules) {
        if (!isset($schedules['mnbs_every_five_minutes'])) {
            $schedules['mnbs_every_five_minutes'] = array(
                'interval' => 5 * MINUTE_IN_SECONDS,
                'display' => 'Every Five Minutes (MN Business)'
            );
        }
        return $schedules;
    }

    public function mark_stale_checkouts() {
        global $wpdb;
        $minutes = absint(get_option('mnbs_abandoned_minutes', 15));
        if ($minutes < 5) $minutes = 5;
        $cutoff = wp_date('Y-m-d H:i:s', current_time('timestamp', true) - ($minutes * MINUTE_IN_SECONDS));
        $table = $wpdb->prefix . 'mnbs_abandoned';
        $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET status = 'abandoned' WHERE status = 'active' AND updated_at <= %s",
            $cutoff
        ));
        $sessions = $wpdb->prefix . 'mnbs_sessions';
        $wpdb->query($wpdb->prepare(
            "UPDATE {$sessions} SET status = 'abandoned' WHERE status = 'active' AND updated_at <= %s",
            $cutoff
        ));
    }

    public function admin_menu() {
        $bn = ('bn' === $this->get_admin_language());
        $root = $bn ? 'এমএন বিজনেস ম্যানেজমেন্ট' : 'MN Business Suite';
        $dashboard = $bn ? 'ড্যাশবোর্ড' : 'Dashboard';
        $orders = $bn ? 'অর্ডার' : 'Orders';
        $customers = $bn ? 'কাস্টমার' : 'Customers';
        $incomplete = $bn ? 'অসম্পূর্ণ অর্ডার' : 'Incomplete Orders';
        $settings = $bn ? 'সেটিংস' : 'Settings';
        add_menu_page(
            $root,
            $root,
            'manage_woocommerce',
            'mnbs-dashboard',
            array($this, 'render_dashboard'),
            'dashicons-chart-area',
            class_exists('WooCommerce') ? 56 : 81
        );
        add_submenu_page('mnbs-dashboard', $dashboard, $dashboard, 'manage_woocommerce', 'mnbs-dashboard', array($this, 'render_dashboard'));
        add_submenu_page('mnbs-dashboard', $orders, $orders, 'manage_woocommerce', 'mnbs-orders', array($this, 'render_orders'));
        add_submenu_page('mnbs-dashboard', $customers, $customers, 'manage_woocommerce', 'mnbs-customers', array($this, 'render_customers'));
        add_submenu_page('mnbs-dashboard', $incomplete, $incomplete, 'manage_woocommerce', 'mnbs-abandoned', array($this, 'render_abandoned'));
        add_submenu_page('mnbs-dashboard', $settings, $settings, 'manage_options', 'mnbs-settings', array($this, 'render_settings'));
        // Incomplete Orders settings remain inside the Incomplete Orders page.
    }

    public function load_admin_language() {
        if (!is_user_logged_in() || !current_user_can('manage_woocommerce')) return;
        $requested = '';
        if (isset($_GET['mnbs_language'])) {
            $requested = sanitize_key(wp_unslash($_GET['mnbs_language']));
        } elseif (isset($_GET['mnbs_orders_lang'])) {
            $requested = sanitize_key(wp_unslash($_GET['mnbs_orders_lang']));
        }
        if (in_array($requested, array('bn', 'en'), true)) {
            update_user_meta(get_current_user_id(), 'mnbs_admin_language', $requested);
            update_user_meta(get_current_user_id(), 'mnbs_orders_language', $requested);
        }
    }

    private function get_admin_language() {
        // The URL selection is authoritative for the current request. This ensures
        // admin_menu (which builds the WP sidebar) and page rendering use the same
        // language even if user-meta persistence is delayed or an older preference exists.
        if (isset($_GET['mnbs_language'])) {
            $requested = sanitize_key(wp_unslash($_GET['mnbs_language']));
            if (in_array($requested, array('bn', 'en'), true)) {
                if (is_user_logged_in()) {
                    update_user_meta(get_current_user_id(), 'mnbs_admin_language', $requested);
                    update_user_meta(get_current_user_id(), 'mnbs_orders_language', $requested);
                }
                return $requested;
            }
        }
        $lang = get_user_meta(get_current_user_id(), 'mnbs_admin_language', true);
        if (!in_array($lang, array('bn', 'en'), true)) {
            $lang = get_user_meta(get_current_user_id(), 'mnbs_orders_language', true);
        }
        return in_array($lang, array('bn', 'en'), true) ? $lang : 'en';
    }

    private function translate_admin_output($html) {
        $bn_to_en = array(
            'এমএন বিজনেস ম্যানেজমেন্ট' => 'MN Business Suite',
            'সেটিংস' => 'Settings',
            'ড্যাশবোর্ড' => 'Dashboard',
            'অর্ডার' => 'Orders',
            'কাস্টমার' => 'Customers',
            'অসম্পূর্ণ অর্ডার' => 'Incomplete Orders',
            'ব্যবসায়িক প্রোফাইল ও চেকআউট রিকভারি' => 'Business Profile & Checkout Recovery',
            'ব্যবসার নাম' => 'Business Name',
            'অসম্পূর্ণ অর্ডার সময়সীমা (মিনিট)' => 'Incomplete Order Timeout (Minutes)',
            'সেভ সেটিংস' => 'Save Settings',
            'আপনার ওয়েবসাইটের ব্যবসায়িক পরিচিতি ও প্লাগইন কনফিগারেশন' => 'Your website business profile and plugin configuration',
            'ড্যাশবোর্ড ও Checkout Privacy Notice-এ এই নাম দেখানো হবে।' => 'This name will appear on the Dashboard and Checkout Privacy Notice.',
            'শেষ Checkout activity-এর কত মিনিট পর Incomplete হিসেবে চিহ্নিত হবে (সর্বনিম্ন ৫ মিনিট)।' => 'How many minutes after the last checkout activity an order is marked incomplete (minimum 5 minutes).',
            'সার্বজনীন ইন্টিগ্রেশন API' => 'Universal Integration API',
            'ইন্টিগ্রেশন সিক্রেট' => 'Integration Secret',
            'এন্ডপয়েন্ট' => 'Endpoint',
            'এখনো Integration Secret তৈরি হয়নি।' => 'An Integration Secret has not been generated yet.',
            'Secret পুনরায় তৈরি করলে পুরোনো integrations-এর signature আর কাজ করবে না। API কেবল HTTPS-এ ব্যবহার করুন।' => 'Regenerating the secret will invalidate signatures from existing integrations. Use the API over HTTPS only.',
            'মোট অর্ডার' => 'Total Orders',
            'আজকের বিক্রি' => "Today's Sales",
            'অসম্পূর্ণ অর্ডার' => 'Incomplete Orders',
            'প্রথম সংস্করণের মডিউল' => 'Initial release modules',
            'অর্ডার দেখুন' => 'View Orders',
            'রেকর্ড আপডেট হয়েছে।' => 'Record updated successfully.',
            'অর্ডারের পণ্য, কাস্টমার, পেমেন্ট ও ডেলিভারি তথ্য' => 'Order products, customer, payment and delivery information',
            'এর ব্যবসা পরিচালনার কেন্দ্রীয় ড্যাশবোর্ড' => 'Central business management dashboard',
            'আপনার ওয়েবসাইটের ব্যবসায়িক পরিচিতি ও Plugin Configuration' => 'Your website business profile and plugin configuration',
            'অর্ডারটি পাওয়া যায়নি।' => 'The order could not be found.',
            'অর্ডারের স্ট্যাটাস আপডেট হয়েছে।' => 'Order status updated successfully.',
            'প্রথম সংস্করণের মডিউল' => 'Initial release modules',
            'Dashboard, WooCommerce Orders, Customers এবং Privacy Notice-ভিত্তিক Incomplete Orders-এর প্রাথমিক ভিত্তি সক্রিয়। Courier, SMS, Ads API ও পূর্ণ Profit Accounting পরবর্তী ধাপে যুক্ত হবে।' => 'The initial foundation for Dashboard, WooCommerce Orders, Customers and Privacy Notice-based Incomplete Orders is active. Courier, SMS, Ads API and full Profit Accounting will be added in later phases.',
            'অর্ডার দেখুন' => 'View Orders',
            'Incomplete Orders দেখুন' => 'View Incomplete Orders',
            'WooCommerce অর্ডার থেকে পাওয়া Registered ও Guest Customer' => 'Registered and guest customers found in WooCommerce orders',
            'WooCommerce সক্রিয় করুন।' => 'Please activate WooCommerce.',
            'সাম্প্রতিক সর্বোচ্চ ২০০টি WooCommerce অর্ডার থেকে Customer-দের একত্র করা হয়েছে। Guest Customer-ও এখানে দেখা যাবে।' => 'Customers are compiled from the latest 200 WooCommerce orders. Guest customers are included.',
            'অর্ডার আপডেট হয়েছে।' => 'Order updated.',
            'শুধু Incomplete Orders-এর WhatsApp ও Email Template Configuration' => 'WhatsApp and email template configuration for Incomplete Orders only',
            'এই সেটিংস শুধু Incomplete Orders পেজের WhatsApp ও Email action-এ কাজ করবে। অন্য মডিউলের Settings পরিবর্তন হবে না।' => 'These settings only control WhatsApp and email actions on the Incomplete Orders page. They do not affect settings in other modules.',
            'আপনার ওয়েবসাইটের ব্যবসায়িক পরিচিতি ও Plugin Configuration' => 'Your website business profile and plugin configuration',
            'Dashboard ও Checkout Privacy Notice-এ এই নাম দেখানো হবে।' => 'This name will appear on the Dashboard and Checkout Privacy Notice.',
            'শেষ Checkout activity-এর কত মিনিট পর Incomplete হিসেবে চিহ্নিত হবে (সর্বনিম্ন ৫ মিনিট)।' => 'How many minutes after the last checkout activity an order is marked incomplete (minimum 5 minutes).',
            'Shopify, Custom PHP বা অন্য eCommerce platform থেকে signed server-to-server event পাঠাতে এই endpoint ব্যবহার করুন। Browser-এ API secret প্রকাশ করবেন না।' => 'Use this endpoint to send signed server-to-server events from Shopify, Custom PHP or another eCommerce platform. Never expose the API secret in the browser.',
            'এখনো Integration Secret তৈরি হয়নি।' => 'An Integration Secret has not been generated yet.',
            'Secret regenerate করলে পুরোনো integrations-এর signature আর কাজ করবে না। API কেবল HTTPS-এ ব্যবহার করুন।' => 'Regenerating the secret will invalidate signatures from existing integrations. Use the API over HTTPS only.',
            'এই Plugin প্রতিটি WordPress ওয়েবসাইটে আলাদাভাবে ইনস্টল হবে। প্রতিটি সাইটের Database, Orders, Customers ও Settings সেই সাইটেই আলাদা থাকবে।' => 'This plugin is installed separately on each WordPress website. Each site keeps its own database, orders, customers and settings.',
            'Billing address used / no separate shipping address' => 'Billing address used / no separate shipping address',
            'কোনো Order Note নেই।' => 'There are no order notes.',
            'স্ট্যাটাস পরিবর্তন WooCommerce-এর মূল অর্ডারেই সংরক্ষিত হবে। পরিবর্তনের নোট অর্ডারের Notes-এ যোগ হবে।' => 'The status change will be saved to the original WooCommerce order. A note about the change will be added to the order notes.',
            'এই অর্ডারটি Trash-এ পাঠাতে চান?' => 'Are you sure you want to move this order to Trash?',
            'অর্ডার আপডেট হয়েছে।' => 'Order updated.',
            'গ্রাহক' => 'Customer',
            'আপনার পণ্য' => 'Your product',
            'VIEW PRODUCT' => 'VIEW PRODUCT',
            'Product page unavailable' => 'Product page unavailable',
            'No product data' => 'No product data',
            'Guest' => 'Guest',
            'অর্ডার' => 'Order',
            'কাস্টমার' => 'Customer',
            'তারিখ' => 'Date',
            'ফোন' => 'Phone',
            'মোট' => 'Total',
            'পেমেন্ট' => 'Payment',
            'স্ট্যাটাস' => 'Status',
            'কার্যক্রম' => 'Actions',
            'বিস্তারিত দেখুন' => 'View details',
            'খুঁজুন' => 'Search',
            'সব তারিখ' => 'All dates',
            'আজকের অর্ডার' => 'Today',
            'গতকালের অর্ডার' => 'Yesterday',
            'গত ৭ দিন' => 'Last 7 days',
            'গত ৩০ দিন' => 'Last 30 days',
            'গত ৯০ দিন' => 'Last 90 days',
            'নির্দিষ্ট তারিখ' => 'Custom date',
            'শুরু' => 'From',
            'শেষ' => 'To',
            'সব স্ট্যাটাস' => 'All statuses',
            'নতুন আগে' => 'Newest first',
            'পুরোনো আগে' => 'Oldest first',
            'প্রতি পৃষ্ঠায়' => 'Per page',
            'মোট পাওয়া অর্ডার' => 'Total orders found',
            'পৃষ্ঠা' => 'Page',
            'সম্পন্ন' => 'Completed',
            'প্রক্রিয়াধীন' => 'Processing',
            'অপেক্ষমাণ' => 'Pending',
            'বাতিল' => 'Cancelled',
            'স্থগিত' => 'On hold',
            'ফেরত' => 'Refunded',
            'ব্যর্থ' => 'Failed',
            'খসড়া' => 'Draft',
            'মোট অর্ডার' => 'Total Orders',
            'আজকের বিক্রি' => "Today's Sales",
            'WordPress Users' => 'WordPress Users',
            'WooCommerce প্রয়োজন' => 'WooCommerce required',
            'Incomplete Orders দেখুন' => 'View Incomplete Orders',
            'এখনো কোনো WooCommerce অর্ডার থেকে Customer পাওয়া যায়নি।' => 'No customers have been found in WooCommerce orders yet.',
            'এই রেকর্ডটি মুছে ফেলবেন?' => 'Delete this record?',
            'আগে' => 'ago',
            'পণ্য' => 'Product',
            'যোগাযোগ' => 'Contact',
            'ঠিকানা' => 'Address',
            'সময়' => 'Time',
            'পণ্য দেখুন' => 'View product',
            'পণ্যের পেজ পাওয়া যাচ্ছে না' => 'Product page unavailable',
            'পণ্যের তথ্য নেই' => 'No product data',
            'ইমেইল' => 'Email',
            'সাইটের নাম' => 'Site Name',
            'সাইটের URL' => 'Site URL',
            'অসম্পূর্ণ অর্ডার ট্র্যাকার সেটিংস' => 'Incomplete Orders Tracker Settings',
            'বাংলা' => 'Bangla',
            'অসম্পূর্ণ অর্ডার' => 'Incomplete Orders',
            'সেটিংস' => 'Settings',
            'ড্যাশবোর্ড' => 'Dashboard',
            'কাস্টমার' => 'Customers',
        );
        $en_to_bn = array(
            'MN Business Suite' => 'এমএন বিজনেস ম্যানেজমেন্ট',
            'Total Orders' => 'মোট অর্ডার',
            "Today's Sales" => 'আজকের বিক্রি',
            'Initial release modules' => 'প্রথম সংস্করণের মডিউল',
            'View Orders' => 'অর্ডার দেখুন',
            'Dashboard' => 'ড্যাশবোর্ড',
            'Orders' => 'অর্ডার',
            'Customers' => 'কাস্টমার',
            'Incomplete Orders' => 'অসম্পূর্ণ অর্ডার',
            'Settings' => 'সেটিংস',
            'Order Details' => 'অর্ডারের বিস্তারিত',
            'Order Information' => 'অর্ডারের তথ্য',
            'Order Date:' => 'অর্ডারের তারিখ:',
            'Payment:' => 'পেমেন্ট:',
            'Transaction:' => 'লেনদেন:',
            'Product' => 'পণ্য',
            'SKU' => 'এসকেইউ',
            'Quantity' => 'পরিমাণ',
            'Subtotal' => 'উপমোট',
            'Total' => 'মোট',
            'Shipping' => 'শিপিং',
            'Discount' => 'ছাড়',
            'Grand Total' => 'সর্বমোট',
            'Billing / Customer' => 'বিলিং / কাস্টমার',
            'Name:' => 'নাম:',
            'Phone:' => 'ফোন:',
            'Email:' => 'ইমেইল:',
            'Address:' => 'ঠিকানা:',
            'Shipping Address' => 'শিপিং ঠিকানা',
            'Edit Customer Billing Details' => 'কাস্টমারের বিলিং তথ্য সম্পাদনা',
            'First Name' => 'নামের প্রথম অংশ',
            'Last Name' => 'নামের শেষ অংশ',
            'Address 1' => 'ঠিকানা ১',
            'Address 2' => 'ঠিকানা ২',
            'City / District' => 'শহর / জেলা',
            'Postcode' => 'পোস্টকোড',
            'Save Customer Details' => 'কাস্টমারের তথ্য সংরক্ষণ',
            'Manage Order' => 'অর্ডার পরিচালনা',
            'Order Status:' => 'অর্ডারের স্ট্যাটাস:',
            'Update Status' => 'স্ট্যাটাস আপডেট',
            'Order Notes' => 'অর্ডারের নোট',
            'Move Order to Trash' => 'অর্ডার ট্র্যাশে পাঠান',
            'Back to Orders' => 'অর্ডার তালিকায় ফিরুন',
            'Business Profile & Checkout Recovery' => 'ব্যবসায়িক প্রোফাইল ও চেকআউট রিকভারি',
            'Business Name' => 'ব্যবসার নাম',
            'Incomplete Order timeout (minutes)' => 'অসম্পূর্ণ অর্ডার সময়সীমা (মিনিট)',
            'Save Settings' => 'সেটিংস সংরক্ষণ',
            'Universal Integration API' => 'সার্বজনীন ইন্টিগ্রেশন API',
            'Endpoint:' => 'এন্ডপয়েন্ট:',
            'Integration Secret:' => 'ইন্টিগ্রেশন সিক্রেট:',
            'Regenerate Integration Secret' => 'ইন্টিগ্রেশন সিক্রেট পুনরায় তৈরি',
            'Generate Integration Secret' => 'ইন্টিগ্রেশন সিক্রেট তৈরি',
            'Signature:' => 'স্বাক্ষর:',
            'Supported events:' => 'সমর্থিত ইভেন্ট:',
            'Version' => 'সংস্করণ',
            'Site Name' => 'সাইটের নাম',
            'Site URL' => 'সাইটের URL',
            'WhatsApp Template' => 'WhatsApp টেমপ্লেট',
            'Email Subject' => 'ইমেইলের বিষয়',
            'Email Body' => 'ইমেইলের মূল বার্তা',
            'Placeholders:' => 'ব্যবহারযোগ্য প্লেসহোল্ডার:',
            'Email placeholders: একই তালিকা ব্যবহার করতে পারবেন।' => 'ইমেইলেও একই প্লেসহোল্ডার তালিকা ব্যবহার করতে পারবেন।',
            'Incomplete Orders Tracker Settings' => 'অসম্পূর্ণ অর্ডার ট্র্যাকার সেটিংস',
            'Incomplete Orders Tracker Settings' => 'অসম্পূর্ণ অর্ডার ট্র্যাকার সেটিংস',
            'INCOMPLETE' => 'অসম্পূর্ণ',
            'COMPLETED' => 'সম্পন্ন',
            'PENDING' => 'অপেক্ষমাণ',
            'Export CSV' => 'CSV এক্সপোর্ট',
            'Contact' => 'যোগাযোগ',
            'Address' => 'ঠিকানা',
            'Actions' => 'কার্যক্রম',
            'Time' => 'সময়',
            'VIEW PRODUCT' => 'পণ্য দেখুন',
            'Product page unavailable' => 'পণ্যের পেজ পাওয়া যাচ্ছে না',
            'No product data' => 'পণ্যের তথ্য নেই',
            'Site Name' => 'সাইটের নাম',
            'Site URL' => 'সাইটের URL',
            'Customer' => 'কাস্টমার',
            'Phone' => 'ফোন',
            'Email' => 'ইমেইল',
            'Orders' => 'অর্ডার',
            'Total Spent' => 'মোট খরচ',
            'Last Order' => 'সর্বশেষ অর্ডার',
            'Guest Customer' => 'অতিথি কাস্টমার',
            'Total Orders' => 'মোট অর্ডার',
            'Today' => 'আজ',
            'Yesterday' => 'গতকাল',
            'Last 7 days' => 'গত ৭ দিন',
            'Last 30 days' => 'গত ৩০ দিন',
            'Last 90 days' => 'গত ৯০ দিন',
            'Custom date' => 'নির্দিষ্ট তারিখ',
            'From' => 'শুরু',
            'To' => 'শেষ',
            'All dates' => 'সব তারিখ',
            'All statuses' => 'সব স্ট্যাটাস',
            'Search / Filter' => 'খুঁজুন / ফিল্টার',
            'Reset' => 'রিসেট',
            'Newest first' => 'নতুন আগে',
            'Oldest first' => 'পুরোনো আগে',
            'Sort by date' => 'তারিখ অনুযায়ী',
            'Order number' => 'অর্ডার নম্বর',
            'Order total' => 'অর্ডারের মোট টাকা',
            'Per page' => 'প্রতি পৃষ্ঠায়',
            'Total orders found' => 'মোট পাওয়া অর্ডার',
            'Page' => 'পৃষ্ঠা',
            'List' => 'তালিকা',
            'Board' => 'বোর্ড',
            'Order Management' => 'অর্ডার ব্যবস্থাপনা',
            'Manage and track your store orders' => 'আপনার দোকানের অর্ডার দেখুন ও পরিচালনা করুন',
            'Search order number, customer name or email' => 'অর্ডার নম্বর, কাস্টমারের নাম বা ইমেইল খুঁজুন',
            'View details' => 'বিস্তারিত দেখুন',
            'Update' => 'আপডেট',
            'Status' => 'স্ট্যাটাস',
            'Payment' => 'পেমেন্ট',
            'Date' => 'তারিখ',
            'Total' => 'মোট',
            'Action' => 'কার্যক্রম',
            'No orders found. Try changing the search or status filter.' => 'কোনো অর্ডার পাওয়া যায়নি। সার্চ বা স্ট্যাটাস ফিল্টার পরিবর্তন করে দেখুন।',
            'No orders in this status' => 'এই স্ট্যাটাসে কোনো অর্ডার নেই',
            'Processing' => 'প্রক্রিয়াধীন',
            'Completed' => 'সম্পন্ন',
            'Pending' => 'অপেক্ষমাণ',
            'Cancelled' => 'বাতিল',
            'On hold' => 'স্থগিত',
            'Refunded' => 'ফেরত',
            'Failed' => 'ব্যর্থ',
            'Draft' => 'খসড়া',
            'Bangla' => 'বাংলা',
            'English' => 'ইংরেজি',
            'Language' => 'ভাষা',
            'Site Name' => 'সাইটের নাম',
            'Site URL' => 'সাইটের URL',
            'Record updated successfully.' => 'রেকর্ড সফলভাবে আপডেট হয়েছে।',
            'Order updated successfully.' => 'অর্ডার সফলভাবে আপডেট হয়েছে।',
            'The order was moved to Trash.' => 'অর্ডারটি ট্র্যাশে পাঠানো হয়েছে।',
            'Order products, customer, payment and delivery information' => 'অর্ডারের পণ্য, কাস্টমার, পেমেন্ট ও ডেলিভারি তথ্য',
            'The order could not be found.' => 'অর্ডারটি পাওয়া যায়নি।',
            'Order status updated successfully.' => 'অর্ডারের স্ট্যাটাস সফলভাবে আপডেট হয়েছে।',
            'Initial release modules' => 'প্রাথমিক সংস্করণের মডিউল',
            'View Orders' => 'অর্ডার দেখুন',
            'View Incomplete Orders' => 'অসম্পূর্ণ অর্ডার দেখুন',
            'Registered and guest customers found in WooCommerce orders' => 'WooCommerce অর্ডার থেকে পাওয়া নিবন্ধিত ও অতিথি কাস্টমার',
            'Please activate WooCommerce.' => 'অনুগ্রহ করে WooCommerce সক্রিয় করুন।',
            'Customers are compiled from the latest 200 WooCommerce orders. Guest customers are included.' => 'সাম্প্রতিক সর্বোচ্চ ২০০টি WooCommerce অর্ডার থেকে কাস্টমারদের একত্র করা হয়েছে। অতিথি কাস্টমারও এখানে দেখা যাবে।',
            'WhatsApp and email template configuration for Incomplete Orders only' => 'শুধু অসম্পূর্ণ অর্ডারের WhatsApp ও ইমেইল টেমপ্লেট কনফিগারেশন',
            'These settings only control WhatsApp and email actions on the Incomplete Orders page. They do not affect settings in other modules.' => 'এই সেটিংস শুধু অসম্পূর্ণ অর্ডার পেজের WhatsApp ও ইমেইল কার্যক্রম নিয়ন্ত্রণ করবে। অন্য মডিউলের সেটিংস পরিবর্তন হবে না।',
            'Your website business profile and plugin configuration' => 'আপনার ওয়েবসাইটের ব্যবসায়িক পরিচিতি ও প্লাগইন কনফিগারেশন',
            'This name will appear on the Dashboard and Checkout Privacy Notice.' => 'এই নাম ড্যাশবোর্ড ও চেকআউট প্রাইভেসি নোটিশে দেখানো হবে।',
            'How many minutes after the last checkout activity an order is marked incomplete (minimum 5 minutes).' => 'শেষ চেকআউট কার্যক্রমের কত মিনিট পর অর্ডারকে অসম্পূর্ণ হিসেবে চিহ্নিত করা হবে (সর্বনিম্ন ৫ মিনিট)।',
            'Use this endpoint to send signed server-to-server events from Shopify, Custom PHP or another eCommerce platform. Never expose the API secret in the browser.' => 'Shopify, Custom PHP বা অন্য ই-কমার্স প্ল্যাটফর্ম থেকে স্বাক্ষরযুক্ত সার্ভার-টু-সার্ভার ইভেন্ট পাঠাতে এই এন্ডপয়েন্ট ব্যবহার করুন। ব্রাউজারে API সিক্রেট প্রকাশ করবেন না।',
            'An Integration Secret has not been generated yet.' => 'এখনো ইন্টিগ্রেশন সিক্রেট তৈরি হয়নি।',
            'Regenerating the secret will invalidate signatures from existing integrations. Use the API over HTTPS only.' => 'সিক্রেট পুনরায় তৈরি করলে আগের ইন্টিগ্রেশনের স্বাক্ষর আর কাজ করবে না। API কেবল HTTPS-এ ব্যবহার করুন।',
            'This plugin is installed separately on each WordPress website. Each site keeps its own database, orders, customers and settings.' => 'এই প্লাগইন প্রতিটি WordPress ওয়েবসাইটে আলাদাভাবে ইনস্টল হবে। প্রতিটি সাইটের ডেটাবেস, অর্ডার, কাস্টমার ও সেটিংস আলাদা থাকবে।',
            'The status change will be saved to the original WooCommerce order. A note about the change will be added to the order notes.' => 'স্ট্যাটাস পরিবর্তন WooCommerce-এর মূল অর্ডারেই সংরক্ষিত হবে। পরিবর্তনের নোট অর্ডারের নোটে যোগ হবে।',
            'There are no order notes.' => 'কোনো অর্ডার নোট নেই।',
            'Are you sure you want to move this order to Trash?' => 'আপনি কি এই অর্ডারটি ট্র্যাশে পাঠাতে চান?',
            'Total Orders' => 'মোট অর্ডার',
            "Today's Sales" => 'আজকের বিক্রি',
            'WordPress Users' => 'WordPress ব্যবহারকারী',
            'WooCommerce required' => 'WooCommerce প্রয়োজন',
            'No customers have been found in WooCommerce orders yet.' => 'এখনো কোনো WooCommerce অর্ডার থেকে কাস্টমার পাওয়া যায়নি।',
            'Delete this record?' => 'এই রেকর্ডটি মুছে ফেলবেন?',
            'ago' => 'আগে',
            'View product' => 'পণ্য দেখুন',
            'Contact' => 'যোগাযোগ',
            'Time' => 'সময়',
            'Phone unavailable' => 'ফোন পাওয়া যাচ্ছে না',
            'Email unavailable' => 'ইমেইল পাওয়া যাচ্ছে না',
            'Address unavailable' => 'ঠিকানা পাওয়া যাচ্ছে না',
            'Open address in Google Maps' => 'Google Maps-এ ঠিকানা খুলুন',
            'Mark completed' => 'সম্পন্ন হিসেবে চিহ্নিত করুন',
            'Already completed' => 'ইতোমধ্যে সম্পন্ন',
            'Delete' => 'মুছে ফেলুন',
            'VIEW PRODUCT' => 'পণ্য দেখুন',
            'Product page unavailable' => 'পণ্যের পেজ পাওয়া যাচ্ছে না',
            'No product data' => 'পণ্যের তথ্য নেই',
            'INCOMPLETE' => 'অসম্পূর্ণ',
            'COMPLETED' => 'সম্পন্ন',
            'PENDING' => 'অপেক্ষমাণ',
            'Export CSV' => 'CSV এক্সপোর্ট',
            'Site Name' => 'সাইটের নাম',
            'Site URL' => 'সাইটের URL',
            'Email placeholders: একই তালিকা ব্যবহার করতে পারবেন।' => 'ইমেইলেও একই প্লেসহোল্ডার তালিকা ব্যবহার করতে পারবেন।',
            'Version 2.0.2: Elementor / PRO Elements ও WooCommerce Checkout form-এ Privacy Notice দেখিয়ে customer-entered contact fields debounce auto-save করা হয়। আলাদা recovery checkbox নেই; notice display নিজে consent নয়। Checkout Blocks, iframe এবং third-party private AJAX checkout-এর জন্য আলাদা tested adapter প্রয়োজন হতে পারে।' => 'সংস্করণ ২.০.২: Elementor / PRO Elements ও WooCommerce Checkout ফর্মে Privacy Notice দেখিয়ে কাস্টমারের দেওয়া যোগাযোগের তথ্য নির্দিষ্ট বিরতিতে স্বয়ংক্রিয়ভাবে সংরক্ষণ করা হয়। আলাদা রিকভারি চেকবক্স নেই; নোটিশ দেখানো নিজে সম্মতি নয়। Checkout Blocks, iframe এবং তৃতীয় পক্ষের ব্যক্তিগত AJAX checkout-এর জন্য আলাদাভাবে পরীক্ষিত অ্যাডাপ্টার প্রয়োজন হতে পারে।',
            'The initial foundation for Dashboard, WooCommerce Orders, Customers and Privacy Notice-based Incomplete Orders is active. Courier, SMS, Ads API and full Profit Accounting will be added in later phases.' => 'ড্যাশবোর্ড, WooCommerce অর্ডার, কাস্টমার এবং প্রাইভেসি নোটিশভিত্তিক অসম্পূর্ণ অর্ডারের প্রাথমিক ভিত্তি চালু আছে। কুরিয়ার, SMS, Ads API এবং পূর্ণাঙ্গ লাভ-ক্ষতির হিসাব পরবর্তী ধাপে যুক্ত হবে।',
        );
        $map = ('en' === $this->get_admin_language()) ? $bn_to_en : $en_to_bn;
        // Translate visible UI text only; do not rewrite customer data, email addresses,
        // URLs, form values, or stored WhatsApp/Email templates.
        $html = preg_replace_callback('/>([^<>]+)</u', function($match) use ($map) {
            return '>' . strtr($match[1], $map) . '<';
        }, $html);
        $html = preg_replace_callback('/\\b(placeholder|title|aria-label)=(["\\\'])(.*?)\\2/u', function($match) use ($map) {
            return $match[1] . '=' . $match[2] . strtr($match[3], $map) . $match[2];
        }, $html);
        return $html;
    }
    public function admin_assets($hook) {
        if (strpos((string)$hook, 'mnbs-') === false) return;
        wp_enqueue_style('mnbs-inter-font', 'https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap', array(), null);
        wp_enqueue_style('mnbs-admin', MNBS_URL . 'assets/admin.css', array('mnbs-inter-font'), MNBS_VERSION);
    }

    public function frontend_assets() {
        if (is_admin() || !class_exists('WooCommerce')) return;
        if (function_exists('is_order_received_page') && is_order_received_page()) return;
        wp_enqueue_script('mnbs-checkout', MNBS_URL . 'assets/checkout.js', array('jquery'), MNBS_VERSION, true);
        wp_localize_script('mnbs-checkout', 'MNBSCheckout', array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('mnbs_checkout_capture'),
            'sessionKey' => $this->get_session_key(),
            // One key per checkout page visit; all autosaves from that visit share it.
            'attemptKey' => wp_generate_password(32, false, false),
            'enabled' => '1',
            'businessName' => get_option('mnbs_business_name', get_bloginfo('name')),
            'elementorCheckout' => (class_exists('Elementor\\Plugin') && MNBS_Elementor_Adapter::instance()->has_checkout_widget()) ? '1' : '0'
        ));
    }

    private function get_session_key() {
        if (function_exists('WC') && WC()->session) {
            $key = WC()->session->get('mnbs_session_key');
            if (!$key) {
                $key = wp_generate_password(32, false, false);
                WC()->session->set('mnbs_session_key', $key);
            }
            return $key;
        }
        return '';
    }

    public function capture_checkout() {
        check_ajax_referer('mnbs_checkout_capture', 'nonce');
        if (!function_exists('WC') || !WC()->session) {
            wp_send_json_error(array('message' => 'WooCommerce session unavailable'), 400);
        }
        if (!WC()->cart && function_exists('wc_load_cart')) {
            wc_load_cart();
        }
        if (!WC()->cart) {
            wp_send_json_error(array('message' => 'WooCommerce cart unavailable'), 400);
        }

        $session_key = isset($_POST['sessionKey']) ? sanitize_text_field(wp_unslash($_POST['sessionKey'])) : '';
        $attempt_key = isset($_POST['attemptKey']) ? sanitize_text_field(wp_unslash($_POST['attemptKey'])) : '';
        $actual_session_key = (string) WC()->session->get('mnbs_session_key');
        if (!$session_key || !$actual_session_key || !hash_equals($actual_session_key, $session_key)) {
            wp_send_json_error(array('message' => 'Invalid checkout session'), 403);
        }
        if (!$attempt_key || !preg_match('/^[A-Za-z0-9]{24,64}$/', $attempt_key)) {
            wp_send_json_error(array('message' => 'Invalid checkout attempt'), 400);
        }
        // Keep separate checkout visits in the same WooCommerce browser session separate.
        $record_key = hash('sha256', $actual_session_key . ':' . $attempt_key);
        WC()->session->set('mnbs_current_attempt_key', $attempt_key);

        $notice_shown = isset($_POST['noticeShown']) && '1' === (string) wp_unslash($_POST['noticeShown']);
        if (!$notice_shown) {
            wp_send_json_error(array('message' => 'Checkout privacy notice must be displayed before capture.'), 403);
        }
        $first_name = isset($_POST['firstName']) ? sanitize_text_field(wp_unslash($_POST['firstName'])) : '';
        $last_name = isset($_POST['lastName']) ? sanitize_text_field(wp_unslash($_POST['lastName'])) : '';
        $name = trim($first_name . ' ' . $last_name);
        $phone = isset($_POST['phone']) ? sanitize_text_field(wp_unslash($_POST['phone'])) : '';
        $email = isset($_POST['email']) ? sanitize_email(wp_unslash($_POST['email'])) : '';
        $address = isset($_POST['address']) ? sanitize_textarea_field(wp_unslash($_POST['address'])) : '';

        $cart_items = array();
        foreach (WC()->cart->get_cart() as $item) {
            $product = isset($item['data']) ? $item['data'] : null;
            if (!$product) continue;
            $cart_items[] = array(
                'product_id' => (int) $product->get_id(),
                'name' => sanitize_text_field($product->get_name()),
                'quantity' => (int) $item['quantity'],
                'line_total' => isset($item['line_total']) ? (float) $item['line_total'] : 0
            );
        }

        global $wpdb;
        $sessions_table = $wpdb->prefix . 'mnbs_sessions';
        $abandoned_table = $wpdb->prefix . 'mnbs_abandoned';
        $now = current_time('mysql');
        $cart_json = wp_json_encode($cart_items);

        $wpdb->replace($sessions_table, array(
            'session_key' => $actual_session_key,
            'created_at' => $now,
            'updated_at' => $now,
            'cart_data' => $cart_json,
            'status' => 'active'
        ), array('%s','%s','%s','%s','%s'));

        // Save only details the visitor has actively entered after the privacy notice
        // is displayed. Do not infer consent or collect hidden/payment credentials.
        if (!$name && !$phone && !$email) {
            wp_send_json_success(array('saved' => false, 'reason' => 'no_contact_details'));
        }

        $existing_created = $wpdb->get_var($wpdb->prepare(
            "SELECT created_at FROM {$abandoned_table} WHERE session_key = %s",
            $record_key
        ));
        $created_at = $existing_created ? $existing_created : $now;

        $wpdb->replace($abandoned_table, array(
            'session_key' => $record_key,
            'customer_name' => $name,
            'phone' => $phone,
            'email' => $email,
            'address' => $address,
            'consent' => 0,
            'consent_at' => null,
            'notice_shown_at' => $now,
            'source_platform' => (isset($_POST['sourcePlatform']) && 'elementor_pro_elements' === sanitize_key(wp_unslash($_POST['sourcePlatform']))) ? 'elementor_pro_elements' : 'wordpress_woocommerce',
            'source_event_id' => '',
            'cart_data' => $cart_json,
            'cart_total' => (float) WC()->cart->get_total('edit'),
            'currency' => get_woocommerce_currency(),
            'status' => 'active',
            'created_at' => $created_at,
            'updated_at' => $now
        ), array('%s','%s','%s','%s','%s','%d','%s','%s','%s','%s','%s','%f','%s','%s','%s','%s'));

        wp_send_json_success(array('saved' => true));
    }


    public function attach_attempt_to_order($order, $data) {
        if (!$order || !is_object($order) || !method_exists($order, 'update_meta_data')) return;
        $attempt_key = isset($_POST['mnbs_attempt_key']) ? sanitize_text_field(wp_unslash($_POST['mnbs_attempt_key'])) : '';
        if ($attempt_key && preg_match('/^[A-Za-z0-9]{24,64}$/', $attempt_key)) {
            $order->update_meta_data('_mnbs_attempt_key', $attempt_key);
            if (function_exists('WC') && WC()->session) {
                WC()->session->set('mnbs_current_attempt_key', $attempt_key);
            }
        }
    }

    public function mark_converted($order_id, $posted_data, $order) {
        if (!$order) return;
        $session_key = '';
        $attempt_key = '';
        if (function_exists('WC') && WC()->session) {
            $session_key = (string) WC()->session->get('mnbs_session_key');
            $attempt_key = (string) WC()->session->get('mnbs_current_attempt_key');
        }
        if ($order && method_exists($order, 'get_meta')) {
            $order_attempt = (string) $order->get_meta('_mnbs_attempt_key');
            if ($order_attempt) $attempt_key = $order_attempt;
        }
        if (!$session_key || !$attempt_key) return;
        $record_key = hash('sha256', $session_key . ':' . $attempt_key);
        global $wpdb;
        $table = $wpdb->prefix . 'mnbs_abandoned';
        $wpdb->update($table, array(
            'status' => 'converted',
            'converted_order_id' => (int) $order_id,
            'updated_at' => current_time('mysql')
        ), array('session_key' => $record_key), array('%s','%d','%s'), array('%s'));
    }

    private function page_header($title, $description = '') {
        ob_start();
        $lang = $this->get_admin_language();
        $lang_label = ('bn' === $lang) ? 'ভাষা' : 'Language';
        $bn_label = 'বাংলা';
        $en_label = 'English';
        $current_page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : 'mnbs-dashboard';
        echo '<div class="wrap mnbs-wrap"><div class="mnbs-global-page-header"><div class="mnbs-page-heading"><h1>' . esc_html($title) . '</h1>';
        if ($description) echo '<p class="mnbs-subtitle">' . esc_html($description) . '</p>';
        echo '</div><form class="mnbs-global-language" method="get" action="' . esc_url(admin_url('admin.php')) . '">';
        echo '<input type="hidden" name="page" value="' . esc_attr($current_page) . '" />';
        echo '<label for="mnbs-global-language"><span>' . esc_html($lang_label) . '</span></label>';
        echo '<select id="mnbs-global-language" name="mnbs_language" aria-label="' . esc_attr($lang_label) . '"><option value="en" ' . selected($lang, 'en', false) . '>' . esc_html($en_label) . '</option><option value="bn" ' . selected($lang, 'bn', false) . '>' . esc_html($bn_label) . '</option></select>';
        echo '<button type="submit" class="button button-primary mnbs-language-apply">' . (('bn' === $lang) ? 'প্রয়োগ করুন' : 'Apply') . '</button>';
        echo '</form></div>';
    }
    private function page_footer() {
        echo '</div>';
        $html = ob_get_clean();
        echo $this->translate_admin_output($html);
    }

    public function render_dashboard() {
        if (class_exists('MNBS_Dashboard')) { MNBS_Dashboard::render(); return; }
        if (!current_user_can('manage_woocommerce')) return;
        echo '<div class="wrap"><h1>Master Dashboard</h1><p>Dashboard module is unavailable.</p></div>';
    }

    private function stat_card($label, $value, $icon) {
        echo '<div class="mnbs-card"><span class="dashicons ' . esc_attr($icon) . '"></span><div><div class="mnbs-label">' . esc_html($label) . '</div><strong>' . esc_html($value) . '</strong></div></div>';
    }

    public function render_orders() {
        if (!current_user_can('manage_woocommerce')) return;
        if (!function_exists('wc_get_orders')) {
            $this->page_header('Orders', 'WooCommerce অর্ডার পরিচালনা');
            echo '<div class="notice notice-error"><p>WooCommerce সক্রিয় নেই।</p></div>';
            $this->page_footer();
            return;
        }

        $view_id = isset($_GET['view_order']) ? absint($_GET['view_order']) : 0;
        if ($view_id) {
            $this->render_order_detail($view_id);
            return;
        }

        $search = isset($_GET['mnbs_order_search']) ? sanitize_text_field(wp_unslash($_GET['mnbs_order_search'])) : '';
        $status_filter = isset($_GET['mnbs_order_status']) ? sanitize_key(wp_unslash($_GET['mnbs_order_status'])) : '';
        $date_preset = isset($_GET['mnbs_order_date_preset']) ? sanitize_key(wp_unslash($_GET['mnbs_order_date_preset'])) : '';
        $date_from = isset($_GET['mnbs_order_date_from']) ? sanitize_text_field(wp_unslash($_GET['mnbs_order_date_from'])) : '';
        $date_to = isset($_GET['mnbs_order_date_to']) ? sanitize_text_field(wp_unslash($_GET['mnbs_order_date_to'])) : '';
        $valid_date = function($value) { return (bool) preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $value) && strtotime($value) !== false; };
        if (!$valid_date($date_from)) $date_from = '';
        if (!$valid_date($date_to)) $date_to = '';
        if (!in_array($date_preset, array('today', 'yesterday', 'last7', 'last30', 'last90', 'custom'), true)) $date_preset = '';
        if ('custom' !== $date_preset && '' !== $date_preset) {
            $today_local = current_time('timestamp');
            if ('today' === $date_preset) {
                $date_from = wp_date('Y-m-d', $today_local);
                $date_to = $date_from;
            } elseif ('yesterday' === $date_preset) {
                $yesterday_local = $today_local - DAY_IN_SECONDS;
                $date_from = wp_date('Y-m-d', $yesterday_local);
                $date_to = $date_from;
            } else {
                $range_days = array('last7' => 7, 'last30' => 30, 'last90' => 90);
                $days = isset($range_days[$date_preset]) ? $range_days[$date_preset] : 7;
                $date_from = wp_date('Y-m-d', $today_local - (($days - 1) * DAY_IN_SECONDS));
                $date_to = wp_date('Y-m-d', $today_local);
            }
        } elseif ('' !== $date_from || '' !== $date_to) {
            $date_preset = 'custom';
        }
        $paged = isset($_GET['paged']) ? max(1, absint($_GET['paged'])) : 1;
        $per_page = isset($_GET['mnbs_per_page']) ? absint($_GET['mnbs_per_page']) : 25;
        if (!in_array($per_page, array(10, 25, 50, 100), true)) $per_page = 25;
        $sort_by = isset($_GET['mnbs_sort_by']) ? sanitize_key(wp_unslash($_GET['mnbs_sort_by'])) : 'date';
        if (!in_array($sort_by, array('date', 'ID', 'total'), true)) $sort_by = 'date';
        $sort_order = isset($_GET['mnbs_sort_order']) ? strtoupper(sanitize_key(wp_unslash($_GET['mnbs_sort_order']))) : 'DESC';
        if (!in_array($sort_order, array('ASC', 'DESC'), true)) $sort_order = 'DESC';
        $args = array(
            'limit' => $per_page,
            'page' => $paged,
            'paginate' => true,
            'orderby' => ('total' === $sort_by) ? 'meta_value_num' : $sort_by,
            'order' => $sort_order,
            'return' => 'objects'
        );
        if ('total' === $sort_by) $args['meta_key'] = '_order_total';
        if ($search !== '') $args['search'] = '*' . $search . '*';
        if ($status_filter !== '' && array_key_exists('wc-' . $status_filter, wc_get_order_statuses())) {
            $args['status'] = array('wc-' . $status_filter);
        }
        if ($date_from || $date_to) {
            $from_date = $date_from ?: $date_to;
            $to_date = $date_to ?: $date_from;
            if ($from_date > $to_date) { $swap = $from_date; $from_date = $to_date; $to_date = $swap; }
            $args['date_created'] = strtotime($from_date . ' 00:00:00') . '...' . strtotime($to_date . ' 23:59:59');
        }
        $result = wc_get_orders($args);
        $orders = (is_object($result) && isset($result->orders)) ? $result->orders : (array) $result;
        $total = (is_object($result) && isset($result->total)) ? (int) $result->total : count($orders);
        $pages = (is_object($result) && isset($result->max_num_pages)) ? (int) $result->max_num_pages : 1;

        // Orders module language preference: Bengali and English are kept separate.
        $requested_lang = isset($_GET['mnbs_language']) ? sanitize_key(wp_unslash($_GET['mnbs_language'])) : (isset($_GET['mnbs_orders_lang']) ? sanitize_key(wp_unslash($_GET['mnbs_orders_lang'])) : '');
        if (in_array($requested_lang, array('bn', 'en'), true)) {
            update_user_meta(get_current_user_id(), 'mnbs_orders_language', $requested_lang);
            update_user_meta(get_current_user_id(), 'mnbs_admin_language', $requested_lang);
        }
        $orders_lang = in_array($requested_lang, array('bn', 'en'), true)
            ? $requested_lang
            : get_user_meta(get_current_user_id(), 'mnbs_orders_language', true);
        if (!in_array($orders_lang, array('bn', 'en'), true)) $orders_lang = 'bn';
        $is_bn = ('bn' === $orders_lang);

        $labels = $is_bn ? array(
            'page_title' => 'অর্ডার',
            'updated' => 'অর্ডার আপডেট হয়েছে।',
            'trashed' => 'অর্ডারটি ট্র্যাশে পাঠানো হয়েছে।',
            'total_orders' => 'মোট অর্ডার',
            'completed' => 'সম্পন্ন',
            'processing' => 'প্রক্রিয়াধীন',
            'pending' => 'অপেক্ষমাণ',
            'management' => 'অর্ডার ব্যবস্থাপনা',
            'management_desc' => 'আপনার দোকানের অর্ডার দেখুন ও পরিচালনা করুন',
            'list' => 'তালিকা',
            'board' => 'বোর্ড',
            'search_placeholder' => 'অর্ডার নম্বর, কাস্টমারের নাম বা ইমেইল খুঁজুন',
            'all_dates' => 'সব তারিখ',
            'today' => 'আজকের অর্ডার',
            'yesterday' => 'গতকালের অর্ডার',
            'last7' => 'গত ৭ দিন',
            'last30' => 'গত ৩০ দিন',
            'last90' => 'গত ৯০ দিন',
            'custom' => 'নির্দিষ্ট তারিখ',
            'start' => 'শুরু',
            'end' => 'শেষ',
            'all_status' => 'সব স্ট্যাটাস',
            'sort_date' => 'তারিখ অনুযায়ী',
            'sort_number' => 'অর্ডার নম্বর',
            'sort_total' => 'মোট টাকা',
            'new_first' => 'নতুন আগে',
            'old_first' => 'পুরোনো আগে',
            'per_page' => 'প্রতি পৃষ্ঠায়',
            'search' => 'খুঁজুন',
            'reset' => 'রিসেট',
            'found_orders' => 'মোট পাওয়া অর্ডার',
            'page' => 'পৃষ্ঠা',
            'order' => 'অর্ডার',
            'date' => 'তারিখ',
            'customer' => 'কাস্টমার',
            'phone' => 'ফোন',
            'total' => 'মোট',
            'payment' => 'পেমেন্ট',
            'status' => 'স্ট্যাটাস',
            'action' => 'কার্যক্রম',
            'update' => 'আপডেট',
            'view_details' => 'বিস্তারিত দেখুন',
            'no_orders' => 'কোনো অর্ডার পাওয়া যায়নি। সার্চ বা স্ট্যাটাস ফিল্টার পরিবর্তন করে দেখুন।',
            'no_status_orders' => 'এই স্ট্যাটাসে কোনো অর্ডার নেই',
            'guest' => 'অতিথি কাস্টমার',
            'no_items' => 'কোনো পণ্য নেই',
            'language' => 'ভাষা',
            'bangla' => 'বাংলা',
            'english' => 'English',
        ) : array(
            'page_title' => 'Orders',
            'updated' => 'Order updated successfully.',
            'trashed' => 'The order was moved to Trash.',
            'total_orders' => 'Total Orders',
            'completed' => 'Completed',
            'processing' => 'Processing',
            'pending' => 'Pending',
            'management' => 'Order Management',
            'management_desc' => 'Manage and track your store orders',
            'list' => 'List',
            'board' => 'Board',
            'search_placeholder' => 'Search order number, customer name or email',
            'all_dates' => 'All dates',
            'today' => 'Today',
            'yesterday' => 'Yesterday',
            'last7' => 'Last 7 days',
            'last30' => 'Last 30 days',
            'last90' => 'Last 90 days',
            'custom' => 'Custom date',
            'start' => 'From',
            'end' => 'To',
            'all_status' => 'All statuses',
            'sort_date' => 'Sort by date',
            'sort_number' => 'Order number',
            'sort_total' => 'Order total',
            'new_first' => 'Newest first',
            'old_first' => 'Oldest first',
            'per_page' => 'Per page',
            'search' => 'Search / Filter',
            'reset' => 'Reset',
            'found_orders' => 'Total orders found',
            'page' => 'Page',
            'order' => 'Order',
            'date' => 'Date',
            'customer' => 'Customer',
            'phone' => 'Phone',
            'total' => 'Total',
            'payment' => 'Payment',
            'status' => 'Status',
            'action' => 'Action',
            'update' => 'Update',
            'view_details' => 'View details',
            'no_orders' => 'No orders found. Try changing the search or status filter.',
            'no_status_orders' => 'No orders in this status',
            'guest' => 'Guest Customer',
            'no_items' => 'No items',
            'language' => 'Language',
            'bangla' => 'বাংলা',
            'english' => 'English',
        );

        $status_text = function($slug, $fallback = '') use ($is_bn, $labels) {
            $bn_statuses = array(
                'pending' => 'অপেক্ষমাণ',
                'processing' => 'প্রক্রিয়াধীন',
                'on-hold' => 'স্থগিত',
                'completed' => 'সম্পন্ন',
                'cancelled' => 'বাতিল',
                'refunded' => 'ফেরত',
                'failed' => 'ব্যর্থ',
                'draft' => 'খসড়া',
            );
            $en_statuses = array(
                'pending' => 'Pending',
                'processing' => 'Processing',
                'on-hold' => 'On hold',
                'completed' => 'Completed',
                'cancelled' => 'Cancelled',
                'refunded' => 'Refunded',
                'failed' => 'Failed',
                'draft' => 'Draft',
            );
            $map = $is_bn ? $bn_statuses : $en_statuses;
            return isset($map[$slug]) ? $map[$slug] : $fallback;
        };
        $local_number = function($value) use ($is_bn) {
            $formatted = number_format_i18n((float) $value);
            return $is_bn ? strtr($formatted, array('0'=>'০','1'=>'১','2'=>'২','3'=>'৩','4'=>'৪','5'=>'৫','6'=>'৬','7'=>'৭','8'=>'৮','9'=>'৯')) : $formatted;
        };
        $local_date = function($date) use ($is_bn) {
            if (!$date) return '—';
            $formatted = wp_date('j F, Y', $date->getTimestamp());
            if (!$is_bn) return $formatted;
            $months = array(
                'January'=>'জানুয়ারি','February'=>'ফেব্রুয়ারি','March'=>'মার্চ','April'=>'এপ্রিল',
                'May'=>'মে','June'=>'জুন','July'=>'জুলাই','August'=>'আগস্ট',
                'September'=>'সেপ্টেম্বর','October'=>'অক্টোবর','November'=>'নভেম্বর','December'=>'ডিসেম্বর'
            );
            $formatted = strtr($formatted, $months);
            return strtr($formatted, array('0'=>'০','1'=>'১','2'=>'২','3'=>'৩','4'=>'৪','5'=>'৫','6'=>'৬','7'=>'৭','8'=>'৮','9'=>'৯'));
        };
        $payment_text = function($payment) use ($is_bn) {
            if (!$is_bn) return $payment ?: '—';
            $known = array(
                'Cash on delivery' => 'ক্যাশ অন ডেলিভারি',
                'Direct bank transfer' => 'সরাসরি ব্যাংক ট্রান্সফার',
                'Check payments' => 'চেকের মাধ্যমে পেমেন্ট',
                'Credit card' => 'ক্রেডিট কার্ড',
            );
            return isset($known[$payment]) ? $known[$payment] : ($payment ?: '—');
        };

        $this->page_header($labels['page_title']);
        echo '<div class="mnbs-orders-dashboard">';
        if (isset($_GET['mnbs_order_updated'])) echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($labels['updated']) . '</p></div>';
        if (isset($_GET['mnbs_order_trashed'])) echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($labels['trashed']) . '</p></div>';
        if (isset($_GET['mnbs_bulk_updated'])) echo '<div class="notice notice-success is-dismissible"><p>' . esc_html(sprintf($is_bn ? '%dটি অর্ডারের স্ট্যাটাস আপডেট হয়েছে।' : '%d orders updated.', absint($_GET['mnbs_bulk_updated']))) . '</p></div>';
        $all_orders_count = function_exists('wc_orders_count') ? (int) wc_orders_count('') : (int) wc_get_orders(array('limit' => 1, 'paginate' => true))->total;
        $pending_count = function_exists('wc_orders_count') ? (int) wc_orders_count('pending') : 0;
        $processing_count = function_exists('wc_orders_count') ? (int) wc_orders_count('processing') : 0;
        $completed_count = function_exists('wc_orders_count') ? (int) wc_orders_count('completed') : 0;
        echo '<div class="mnbs-orders-kpis">';
        echo '<div class="mnbs-orders-kpi kpi-total"><span class="mnbs-kpi-icon">▣</span><strong>' . esc_html($local_number($all_orders_count)) . '</strong><small>' . esc_html($labels['total_orders']) . '</small></div>';
        echo '<div class="mnbs-orders-kpi kpi-completed"><span class="mnbs-kpi-icon">✓</span><strong>' . esc_html($local_number($completed_count)) . '</strong><small>' . esc_html($labels['completed']) . '</small></div>';
        echo '<div class="mnbs-orders-kpi kpi-processing"><span class="mnbs-kpi-icon">↻</span><strong>' . esc_html($local_number($processing_count)) . '</strong><small>' . esc_html($labels['processing']) . '</small></div>';
        echo '<div class="mnbs-orders-kpi kpi-pending"><span class="mnbs-kpi-icon">◷</span><strong>' . esc_html($local_number($pending_count)) . '</strong><small>' . esc_html($labels['pending']) . '</small></div>';
        echo '</div>';
        $current_view = isset($_GET['mnbs_orders_view']) && 'board' === sanitize_key(wp_unslash($_GET['mnbs_orders_view'])) ? 'board' : 'list';
        $list_url = add_query_arg(array_merge(wp_unslash($_GET), array('page' => 'mnbs-orders', 'mnbs_orders_view' => 'list', 'mnbs_orders_lang' => $orders_lang)), admin_url('admin.php'));
        $board_url = add_query_arg(array_merge(wp_unslash($_GET), array('page' => 'mnbs-orders', 'mnbs_orders_view' => 'board', 'mnbs_orders_lang' => $orders_lang)), admin_url('admin.php'));
        echo '<div class="mnbs-orders-viewbar"><div><strong>' . esc_html($labels['management']) . '</strong><span>' . esc_html($labels['management_desc']) . '</span></div><div class="mnbs-orders-toolbar"><div class="mnbs-view-switch"><a class="' . ('list' === $current_view ? 'active' : '') . '" href="' . esc_url($list_url) . '" aria-label="' . esc_attr($labels['list']) . '">☷ <span>' . esc_html($labels['list']) . '</span></a><a class="' . ('board' === $current_view ? 'active' : '') . '" href="' . esc_url($board_url) . '" aria-label="' . esc_attr($labels['board']) . '">▦ <span>' . esc_html($labels['board']) . '</span></a></div></div></div>';
        echo '<div class="mnbs-panel mnbs-orders-panel">';
        echo '<form method="get" class="mnbs-orders-filters">';
        echo '<input type="hidden" name="page" value="mnbs-orders"><input type="hidden" name="mnbs_orders_lang" value="' . esc_attr($orders_lang) . '">';
        echo '<input type="search" name="mnbs_order_search" value="' . esc_attr($search) . '" placeholder="' . esc_attr($labels['search_placeholder']) . '" class="regular-text mnbs-order-search">';
        echo '<select name="mnbs_order_date_preset" class="mnbs-order-date-preset" aria-label="' . esc_attr($labels['date']) . '"><option value="" ' . selected($date_preset, '', false) . '>' . esc_html($labels['all_dates']) . '</option><option value="today" ' . selected($date_preset, 'today', false) . '>' . esc_html($labels['today']) . '</option><option value="yesterday" ' . selected($date_preset, 'yesterday', false) . '>' . esc_html($labels['yesterday']) . '</option><option value="last7" ' . selected($date_preset, 'last7', false) . '>' . esc_html($labels['last7']) . '</option><option value="last30" ' . selected($date_preset, 'last30', false) . '>' . esc_html($labels['last30']) . '</option><option value="last90" ' . selected($date_preset, 'last90', false) . '>' . esc_html($labels['last90']) . '</option><option value="custom" ' . selected($date_preset, 'custom', false) . '>' . esc_html($labels['custom']) . '</option></select>';
        echo '<div class="mnbs-custom-date-fields" ' . ('custom' === $date_preset ? '' : 'hidden') . '><label class="mnbs-date-field"><span>' . esc_html($labels['start']) . '</span><input type="date" name="mnbs_order_date_from" value="' . esc_attr($date_from) . '"></label><label class="mnbs-date-field"><span>' . esc_html($labels['end']) . '</span><input type="date" name="mnbs_order_date_to" value="' . esc_attr($date_to) . '"></label></div>';
        echo '<select name="mnbs_order_status" class="mnbs-order-status-filter"><option value="">' . esc_html($labels['all_status']) . '</option>';
        foreach (wc_get_order_statuses() as $status_key => $status_label) {
            $slug = preg_replace('/^wc-/', '', $status_key);
            $translated_status = $status_text($slug, $status_label);
            echo '<option value="' . esc_attr($slug) . '" ' . selected($status_filter, $slug, false) . '>' . esc_html($translated_status) . '</option>';
        }
        echo '</select>';
        echo '<select name="mnbs_sort_by" aria-label="' . esc_attr($labels['action']) . '"><option value="date" ' . selected($sort_by, 'date', false) . '>' . esc_html($labels['sort_date']) . '</option><option value="ID" ' . selected($sort_by, 'ID', false) . '>' . esc_html($labels['sort_number']) . '</option><option value="total" ' . selected($sort_by, 'total', false) . '>' . esc_html($labels['sort_total']) . '</option></select>';
        echo '<select name="mnbs_sort_order" aria-label="' . esc_attr($labels['action']) . '"><option value="DESC" ' . selected($sort_order, 'DESC', false) . '>' . esc_html($labels['new_first']) . '</option><option value="ASC" ' . selected($sort_order, 'ASC', false) . '>' . esc_html($labels['old_first']) . '</option></select>';
        echo '<select name="mnbs_per_page" aria-label="' . esc_attr($labels['per_page']) . '"><option value="10" ' . selected($per_page, 10, false) . '>10</option><option value="25" ' . selected($per_page, 25, false) . '>25</option><option value="50" ' . selected($per_page, 50, false) . '>50</option><option value="100" ' . selected($per_page, 100, false) . '>100</option></select><span class="mnbs-per-page-label">' . esc_html($labels['per_page']) . '</span>';
        echo '<button class="button button-primary">' . esc_html($labels['search']) . '</button>';
        echo '<a class="button" href="' . esc_url(add_query_arg(array('page'=>'mnbs-orders','mnbs_orders_lang'=>$orders_lang), admin_url('admin.php'))) . '">' . esc_html($labels['reset']) . '</a>';
        echo '</form>';
        echo '<script>(function(){var f=document.querySelector(".mnbs-orders-filters"),p=f&&f.querySelector(".mnbs-order-date-preset"),w=f&&f.querySelector(".mnbs-custom-date-fields");if(!p||!w)return;function t(){var show=p.value==="custom";w.hidden=!show;w.querySelectorAll("input").forEach(function(i){i.disabled=!show;});}p.addEventListener("change",t);t();})();</script>';
        echo '<div class="mnbs-orders-summary"><strong>' . esc_html($labels['found_orders']) . ': ' . esc_html($local_number($total)) . '</strong><span>' . esc_html($labels['page']) . ' ' . esc_html($local_number($paged)) . ' / ' . esc_html($local_number(max(1, $pages))) . '</span></div>';
        if ('board' === $current_view) {
            $board_statuses = array('pending' => $labels['pending'], 'processing' => $labels['processing'], 'on-hold' => $status_text('on-hold'), 'completed' => $labels['completed']);
            foreach (wc_get_order_statuses() as $status_key => $status_label) {
                $slug = preg_replace('/^wc-/', '', $status_key);
                if (!isset($board_statuses[$slug])) $board_statuses[$slug] = $status_text($slug, $status_label);
            }
            echo '<div class="mnbs-orders-board">';
            foreach ($board_statuses as $board_slug => $board_label) {
                $column_orders = array_filter($orders, function($o) use ($board_slug) { return $o instanceof WC_Order && $o->get_status() === $board_slug; });
                echo '<section class="mnbs-board-column status-' . esc_attr(sanitize_html_class($board_slug)) . '"><header><span class="mnbs-board-dot"></span><strong>' . esc_html($board_label) . '</strong><b>' . esc_html($local_number(count($column_orders))) . '</b></header><div class="mnbs-board-cards">';
                foreach ($column_orders as $board_order) {
                    $board_view_url = add_query_arg(array('page' => 'mnbs-orders', 'view_order' => $board_order->get_id(), 'mnbs_orders_lang' => $orders_lang), admin_url('admin.php'));
                    $board_customer = $board_order->get_formatted_billing_full_name() ?: $labels['guest'];
                    $board_items = array();
                    foreach ($board_order->get_items() as $board_item) $board_items[] = $board_item->get_name() . ' × ' . $board_item->get_quantity();
                    $board_date = $board_order->get_date_created();
                    echo '<article class="mnbs-board-card"><div class="mnbs-board-card-top"><a href="' . esc_url($board_view_url) . '">#' . esc_html($board_order->get_order_number()) . '</a><time>' . esc_html($board_date ? wp_date('M j', $board_date->getTimestamp()) : '') . '</time></div><strong class="mnbs-board-customer">' . esc_html($board_customer) . '</strong><small>' . esc_html($board_order->get_billing_phone() ?: $board_order->get_billing_email() ?: '—') . '</small><div class="mnbs-board-products">' . esc_html($board_items ? implode(', ', array_slice($board_items, 0, 2)) : $labels['no_items']) . '</div><div class="mnbs-board-card-bottom"><b>' . wp_kses_post($board_order->get_formatted_order_total()) . '</b><a href="' . esc_url($board_view_url) . '" aria-label="' . esc_attr($labels['view_details']) . '">↗</a></div></article>';
                }
                if (!$column_orders) echo '<div class="mnbs-board-empty">' . esc_html($labels['no_status_orders']) . '</div>';
                echo '</div></section>';
            }
            echo '</div>';
        } else {
        echo '<form id="mnbs-bulk-orders" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="mnbs-bulk-order-toolbar">';
        echo '<input type="hidden" name="action" value="mnbs_bulk_order_status">';
        wp_nonce_field('mnbs_bulk_order_status');
        echo '<label for="mnbs-bulk-status"><strong>' . esc_html($is_bn ? 'নির্বাচিত অর্ডারের স্ট্যাটাস' : 'Bulk order status') . '</strong></label> ';
        echo '<select id="mnbs-bulk-status" name="new_status" required><option value="">' . esc_html($is_bn ? 'স্ট্যাটাস নির্বাচন করুন' : 'Choose status') . '</option>';
        foreach (wc_get_order_statuses() as $bulk_status_key => $bulk_status_label) { $bulk_slug = preg_replace('/^wc-/', '', $bulk_status_key); echo '<option value="' . esc_attr($bulk_slug) . '">' . esc_html($status_text($bulk_slug, $bulk_status_label)) . '</option>'; }
        echo '</select> <button type="submit" class="button button-primary">' . esc_html($is_bn ? 'প্রয়োগ করুন' : 'Apply to selected') . '</button> <span class="description">' . esc_html($is_bn ? 'সর্বোচ্চ ১০০টি অর্ডার একসঙ্গে নির্বাচন করুন।' : 'Select up to 100 orders per action.') . '</span></form>';
        echo '<div class="mnbs-orders-table-wrap"><table class="widefat striped mnbs-orders-table"><thead><tr><th><input type="checkbox" id="mnbs-select-all-orders" aria-label="' . esc_attr($is_bn ? 'সব অর্ডার নির্বাচন' : 'Select all orders') . '"></th><th>' . esc_html($labels['order']) . '</th><th>' . esc_html($labels['date']) . '</th><th>' . esc_html($labels['customer']) . '</th><th>' . esc_html($labels['phone']) . '</th><th>' . esc_html($labels['total']) . '</th><th>' . esc_html($labels['payment']) . '</th><th>' . esc_html($labels['status']) . '</th><th>' . esc_html($labels['action']) . '</th></tr></thead><tbody>';
        foreach ($orders as $order) {
            if (!$order instanceof WC_Order) continue;
            $view_url = add_query_arg(array('page' => 'mnbs-orders', 'view_order' => $order->get_id(), 'mnbs_orders_lang' => $orders_lang), admin_url('admin.php'));
            $created = $order->get_date_created();
            $payment = $order->get_payment_method_title();
            echo '<tr><td><input type="checkbox" class="mnbs-order-select" name="order_ids[]" value="' . esc_attr($order->get_id()) . '" form="mnbs-bulk-orders" aria-label="' . esc_attr(($is_bn ? 'অর্ডার নির্বাচন ' : 'Select order ') . $order->get_order_number()) . '"></td><td><strong><a href="' . esc_url($view_url) . '">#' . esc_html($order->get_order_number()) . '</a></strong></td>';
            echo '<td>' . esc_html($local_date($created)) . '</td>';
            echo '<td class="mnbs-order-customer"><strong>' . esc_html($order->get_formatted_billing_full_name() ?: $labels['guest']) . '</strong><small>' . esc_html($order->get_billing_email() ?: '—') . '</small></td>';
            echo '<td>' . esc_html($order->get_billing_phone() ?: '—') . '</td>';
            echo '<td>' . wp_kses_post($order->get_formatted_order_total()) . '</td>';
            echo '<td>' . esc_html($payment_text($payment)) . '</td>';
            $current_status = $order->get_status();
            echo '<td><span class="mnbs-order-status-badge is-' . esc_attr(sanitize_html_class($current_status)) . '">' . esc_html($status_text($current_status, wc_get_order_status_name($current_status))) . '</span></td>';
            echo '<td><div class="mnbs-order-actions"><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="mnbs-inline-order-status">';
            echo '<input type="hidden" name="action" value="mnbs_order_update"><input type="hidden" name="order_id" value="' . esc_attr($order->get_id()) . '"><input type="hidden" name="mnbs_return_to_orders" value="1"><input type="hidden" name="return_lang" value="' . esc_attr($orders_lang) . '">';
            echo '<input type="hidden" name="return_search" value="' . esc_attr($search) . '"><input type="hidden" name="return_status" value="' . esc_attr($status_filter) . '"><input type="hidden" name="return_date_preset" value="' . esc_attr($date_preset) . '"><input type="hidden" name="return_date_from" value="' . esc_attr($date_from) . '"><input type="hidden" name="return_date_to" value="' . esc_attr($date_to) . '"><input type="hidden" name="return_sort_by" value="' . esc_attr($sort_by) . '"><input type="hidden" name="return_sort_order" value="' . esc_attr($sort_order) . '"><input type="hidden" name="return_per_page" value="' . esc_attr($per_page) . '"><input type="hidden" name="return_paged" value="' . esc_attr($paged) . '">';
            wp_nonce_field('mnbs_order_update_' . $order->get_id());
            echo '<select name="new_status" class="mnbs-inline-status-select" aria-label="' . esc_attr($labels['status'] . ' #' . $order->get_order_number()) . '">';
            foreach (wc_get_order_statuses() as $status_key => $status_label) {
                $slug = preg_replace('/^wc-/', '', $status_key);
                echo '<option value="' . esc_attr($slug) . '" ' . selected($order->get_status(), $slug, false) . '>' . esc_html($status_text($slug, $status_label)) . '</option>';
            }
            echo '</select><button type="submit" class="button button-primary mnbs-update-order-btn">' . esc_html($labels['update']) . '</button></form>';
            echo '<a class="mnbs-view-order-link" href="' . esc_url($view_url) . '">' . esc_html($labels['view_details']) . '</a></div></td></tr>';
        }
        if (!$orders) echo '<tr><td colspan="9">' . esc_html($labels['no_orders']) . '</td></tr>';
        echo '</tbody></table></div>';
        echo '<script>(function(){var all=document.getElementById("mnbs-select-all-orders");if(!all)return;all.addEventListener("change",function(){document.querySelectorAll(".mnbs-order-select").forEach(function(box){box.checked=all.checked;});});})();</script>';
        echo '<script>(function(){var f=document.getElementById("mnbs-bulk-orders");if(!f)return;f.addEventListener("submit",function(e){var n=document.querySelectorAll(".mnbs-order-select:checked").length;if(!n){e.preventDefault();alert("Select at least one order.");return;}if(n>100){e.preventDefault();alert("Select no more than 100 orders.");return;}if(!confirm("Update the status of "+n+" selected order(s)?")){e.preventDefault();}});})();</script>';
        }
        if ($pages > 1) {
            $base_url = add_query_arg(array('page' => 'mnbs-orders', 'mnbs_orders_lang' => $orders_lang, 'mnbs_order_search' => $search, 'mnbs_order_status' => $status_filter, 'mnbs_order_date_preset' => $date_preset, 'mnbs_order_date_from' => $date_from, 'mnbs_order_date_to' => $date_to, 'mnbs_sort_by' => $sort_by, 'mnbs_sort_order' => $sort_order, 'mnbs_per_page' => $per_page, 'paged' => '%#%'), admin_url('admin.php'));
            echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post(paginate_links(array('base' => $base_url, 'format' => '', 'current' => $paged, 'total' => $pages, 'prev_text' => '&laquo;', 'next_text' => '&raquo;'))) . '</div></div>';
        }
        echo '</div></div>';
        $this->page_footer();
    }

    private function render_order_detail($order_id) {
        $order = wc_get_order($order_id);
        if (!$order) {
            $this->page_header('Order Details');
            echo '<div class="notice notice-error"><p>অর্ডারটি পাওয়া যায়নি।</p></div>';
            echo '<a class="button" href="' . esc_url(admin_url('admin.php?page=mnbs-orders')) . '">Back to Orders</a>';
            $this->page_footer();
            return;
        }
        $this->page_header('Order #' . $order->get_order_number(), 'অর্ডারের পণ্য, কাস্টমার, পেমেন্ট ও ডেলিভারি তথ্য');
        echo '<p><a class="button" href="' . esc_url(admin_url('admin.php?page=mnbs-orders')) . '">&larr; Back to Orders</a></p>';
        if (isset($_GET['mnbs_order_updated'])) echo '<div class="notice notice-success is-dismissible"><p>অর্ডারের স্ট্যাটাস আপডেট হয়েছে।</p></div>';
        echo '<div class="mnbs-panel"><h2>Order Information</h2>';
        echo '<p><strong>Order Date:</strong> ' . esc_html($order->get_date_created() ? wc_format_datetime($order->get_date_created()) : '—') . ' &nbsp; <strong>Payment:</strong> ' . esc_html($order->get_payment_method_title() ?: '—') . ' &nbsp; <strong>Transaction:</strong> ' . esc_html($order->get_transaction_id() ?: '—') . '</p>';
        echo '<div style="overflow-x:auto;"><table class="widefat striped"><thead><tr><th>Product</th><th>SKU</th><th>Quantity</th><th>Subtotal</th><th>Total</th></tr></thead><tbody>';
        foreach ($order->get_items() as $item) {
            $product = $item->get_product();
            echo '<tr><td>' . esc_html($item->get_name()) . '</td><td>' . esc_html($product ? $product->get_sku() : '—') . '</td><td>' . esc_html((string) $item->get_quantity()) . '</td><td>' . wp_kses_post(wc_price((float) $item->get_subtotal(), array('currency' => $order->get_currency()))) . '</td><td>' . wp_kses_post(wc_price((float) $item->get_total(), array('currency' => $order->get_currency()))) . '</td></tr>';
        }
        echo '</tbody></table></div>';
        echo '<p style="text-align:right;"><strong>Subtotal:</strong> ' . wp_kses_post(wc_price((float) $order->get_subtotal(), array('currency' => $order->get_currency()))) . '<br><strong>Shipping:</strong> ' . wp_kses_post(wc_price((float) $order->get_shipping_total(), array('currency' => $order->get_currency()))) . '<br><strong>Discount:</strong> ' . wp_kses_post(wc_price((float) $order->get_discount_total(), array('currency' => $order->get_currency()))) . '<br><strong>Grand Total:</strong> ' . wp_kses_post($order->get_formatted_order_total()) . '</p>';
        echo '</div>';

        echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:18px;">';
        echo '<div class="mnbs-panel"><h2>Billing / Customer</h2><p><strong>Name:</strong> ' . esc_html($order->get_formatted_billing_full_name() ?: '—') . '<br><strong>Phone:</strong> ' . esc_html($order->get_billing_phone() ?: '—') . '<br><strong>Email:</strong> ' . esc_html($order->get_billing_email() ?: '—') . '<br><strong>Address:</strong><br>' . wp_kses_post(nl2br(esc_html($order->get_formatted_billing_address() ?: '—'))) . '</p></div>';
        echo '<div class="mnbs-panel"><h2>Shipping Address</h2><p>' . wp_kses_post(nl2br(esc_html($order->get_formatted_shipping_address() ?: 'Billing address used / no separate shipping address'))) . '</p></div>';
        echo '</div>';

        echo '<div class="mnbs-panel"><h2>Edit Customer Billing Details</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="mnbs_order_update"><input type="hidden" name="order_id" value="' . esc_attr($order->get_id()) . '">';
        wp_nonce_field('mnbs_order_update_' . $order->get_id());
        echo '<input type="hidden" name="update_customer" value="1">';
        echo '<p><label>First Name<br><input class="regular-text" name="billing_first_name" value="' . esc_attr($order->get_billing_first_name()) . '"></label></p>';
        echo '<p><label>Last Name<br><input class="regular-text" name="billing_last_name" value="' . esc_attr($order->get_billing_last_name()) . '"></label></p>';
        echo '<p><label>Phone<br><input class="regular-text" name="billing_phone" value="' . esc_attr($order->get_billing_phone()) . '"></label></p>';
        echo '<p><label>Email<br><input class="regular-text" type="email" name="billing_email" value="' . esc_attr($order->get_billing_email()) . '"></label></p>';
        echo '<p><label>Address 1<br><input class="regular-text" name="billing_address_1" value="' . esc_attr($order->get_billing_address_1()) . '"></label></p>';
        echo '<p><label>Address 2<br><input class="regular-text" name="billing_address_2" value="' . esc_attr($order->get_billing_address_2()) . '"></label></p>';
        echo '<p><label>City / District<br><input class="regular-text" name="billing_city" value="' . esc_attr($order->get_billing_city()) . '"></label></p>';
        echo '<p><label>Postcode<br><input class="regular-text" name="billing_postcode" value="' . esc_attr($order->get_billing_postcode()) . '"></label></p>';
        echo '<button class="button button-primary">Save Customer Details</button></form></div>';

        echo '<div class="mnbs-panel"><h2>Manage Order</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">';
        echo '<input type="hidden" name="action" value="mnbs_order_update"><input type="hidden" name="order_id" value="' . esc_attr($order->get_id()) . '">';
        wp_nonce_field('mnbs_order_update_' . $order->get_id());
        echo '<label for="mnbs_new_order_status"><strong>Order Status:</strong></label><select name="new_status" id="mnbs_new_order_status">';
        foreach (wc_get_order_statuses() as $status_key => $status_label) {
            $slug = preg_replace('/^wc-/', '', $status_key);
            echo '<option value="' . esc_attr($slug) . '" ' . selected($order->get_status(), $slug, false) . '>' . esc_html($status_label) . '</option>';
        }
        echo '</select><button class="button button-primary">Update Status</button></form>';
        echo '<p class="description">স্ট্যাটাস পরিবর্তন WooCommerce-এর মূল অর্ডারেই সংরক্ষিত হবে। পরিবর্তনের নোট অর্ডারের Notes-এ যোগ হবে।</p>';
        echo '<h3>Order Notes</h3><ul>';
        $notes = wc_get_order_notes(array('order_id' => $order->get_id(), 'limit' => 20, 'orderby' => 'date_created', 'order' => 'DESC'));
        foreach ($notes as $note) echo '<li>' . esc_html(wp_strip_all_tags($note->content)) . ' <small>(' . esc_html($note->date_created ? wc_format_datetime($note->date_created) : '') . ')</small></li>';
        if (!$notes) echo '<li>কোনো Order Note নেই।</li>';
        echo '</ul>';
        echo '<hr><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" onsubmit="return confirm(\'এই অর্ডারটি Trash-এ পাঠাতে চান?\');">';
        echo '<input type="hidden" name="action" value="mnbs_order_trash"><input type="hidden" name="order_id" value="' . esc_attr($order->get_id()) . '">';
        wp_nonce_field('mnbs_order_trash_' . $order->get_id());
        echo '<button class="button" style="color:#b32d2e;border-color:#b32d2e;">Move Order to Trash</button></form></div>';
        $this->page_footer();
    }

    public function handle_order_update() {
        if (!current_user_can('manage_woocommerce')) wp_die('Unauthorized', 403);
        $order_id = isset($_POST['order_id']) ? absint($_POST['order_id']) : 0;
        check_admin_referer('mnbs_order_update_' . $order_id);
        $order = wc_get_order($order_id);
        $new_status = isset($_POST['new_status']) ? sanitize_key(wp_unslash($_POST['new_status'])) : '';
        $allowed = array();
        foreach (wc_get_order_statuses() as $key => $label) $allowed[] = preg_replace('/^wc-/', '', $key);
        if (!$order) wp_die('Order not found.', 404);
        if (!empty($_POST['update_customer'])) {
            $submitted_email = isset($_POST['billing_email']) ? sanitize_email(wp_unslash($_POST['billing_email'])) : '';
            if ('' !== $submitted_email && !is_email($submitted_email)) wp_die('Please enter a valid billing email address.', 400);
            $fields = array('first_name' => 'billing_first_name', 'last_name' => 'billing_last_name', 'phone' => 'billing_phone', 'email' => 'billing_email', 'address_1' => 'billing_address_1', 'address_2' => 'billing_address_2', 'city' => 'billing_city', 'postcode' => 'billing_postcode');
            foreach ($fields as $property => $post_key) {
                if (!isset($_POST[$post_key])) continue;
                $value = wp_unslash($_POST[$post_key]);
                if ('email' === $property) $value = sanitize_email($value);
                else $value = sanitize_text_field($value);
                $method = 'set_billing_' . $property;
                if (is_callable(array($order, $method))) $order->{$method}($value);
            }
            $order->save();
            $order->add_order_note('Customer billing details updated from MN Business Suite.');
            wp_safe_redirect(add_query_arg(array('page' => 'mnbs-orders', 'view_order' => $order_id, 'mnbs_order_updated' => '1'), admin_url('admin.php')));
            exit;
        }
        if (!in_array($new_status, $allowed, true)) wp_die('Invalid order status.', 400);
        if ($order->get_status() !== $new_status) {
            $order->update_status($new_status, 'Order status updated from MN Business Suite.', true);
        }
        if (!empty($_POST['mnbs_return_to_orders'])) {
            $return_search = isset($_POST['return_search']) ? sanitize_text_field(wp_unslash($_POST['return_search'])) : '';
            $return_status = isset($_POST['return_status']) ? sanitize_key(wp_unslash($_POST['return_status'])) : '';
            $return_paged = isset($_POST['return_paged']) ? max(1, absint($_POST['return_paged'])) : 1;
            $redirect_args = array('page' => 'mnbs-orders', 'mnbs_order_updated' => '1');
            if ($return_search !== '') $redirect_args['mnbs_order_search'] = $return_search;
            if ($return_status !== '') $redirect_args['mnbs_order_status'] = $return_status;
            $return_date_preset = isset($_POST['return_date_preset']) ? sanitize_key(wp_unslash($_POST['return_date_preset'])) : '';
            $return_date_from = isset($_POST['return_date_from']) ? sanitize_text_field(wp_unslash($_POST['return_date_from'])) : '';
            $return_date_to = isset($_POST['return_date_to']) ? sanitize_text_field(wp_unslash($_POST['return_date_to'])) : '';
            if (in_array($return_date_preset, array('today', 'yesterday', 'last7', 'last30', 'last90', 'custom'), true)) $redirect_args['mnbs_order_date_preset'] = $return_date_preset;
            if (preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $return_date_from)) $redirect_args['mnbs_order_date_from'] = $return_date_from;
            if (preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $return_date_to)) $redirect_args['mnbs_order_date_to'] = $return_date_to;
            $return_sort_by = isset($_POST['return_sort_by']) ? sanitize_key(wp_unslash($_POST['return_sort_by'])) : 'date';
            if (in_array($return_sort_by, array('date', 'ID', 'total'), true)) $redirect_args['mnbs_sort_by'] = $return_sort_by;
            $return_sort_order = isset($_POST['return_sort_order']) ? strtoupper(sanitize_key(wp_unslash($_POST['return_sort_order']))) : 'DESC';
            if (in_array($return_sort_order, array('ASC', 'DESC'), true)) $redirect_args['mnbs_sort_order'] = $return_sort_order;
            $return_lang = isset($_POST['return_lang']) && in_array($_POST['return_lang'], array('bn', 'en'), true) ? sanitize_key(wp_unslash($_POST['return_lang'])) : 'bn';
            $redirect_args['mnbs_orders_lang'] = $return_lang;
            $return_per_page = isset($_POST['return_per_page']) ? absint($_POST['return_per_page']) : 25;
            if (in_array($return_per_page, array(10, 25, 50, 100), true)) $redirect_args['mnbs_per_page'] = $return_per_page;
            if ($return_paged > 1) $redirect_args['paged'] = $return_paged;
            wp_safe_redirect(add_query_arg($redirect_args, admin_url('admin.php')));
            exit;
        }
        wp_safe_redirect(add_query_arg(array('page' => 'mnbs-orders', 'view_order' => $order_id, 'mnbs_order_updated' => '1'), admin_url('admin.php')));
        exit;
    }

    public function handle_bulk_order_status() {
        if (!current_user_can('manage_woocommerce')) wp_die('Unauthorized', 403);
        check_admin_referer('mnbs_bulk_order_status');
        if (!function_exists('wc_get_order')) wp_die('WooCommerce is required.', 400);
        $ids = isset($_POST['order_ids']) ? array_values(array_unique(array_filter(array_map('absint', (array) wp_unslash($_POST['order_ids']))))) : array();
        if (!$ids) wp_die('Please select at least one order.', 400);
        if (count($ids) > 100) wp_die('A maximum of 100 orders can be updated at once.', 400);
        $new_status = isset($_POST['new_status']) ? sanitize_key(wp_unslash($_POST['new_status'])) : '';
        $allowed = array();
        foreach (wc_get_order_statuses() as $key => $label) $allowed[] = preg_replace('/^wc-/', '', $key);
        if (!in_array($new_status, $allowed, true)) wp_die('Invalid order status.', 400);
        $updated = 0;
        foreach ($ids as $id) {
            $order = wc_get_order($id);
            if (!$order || $order->get_status() === $new_status) continue;
            $order->update_status($new_status, 'Bulk status update from MN Business Suite.', true);
            $updated++;
        }
        wp_safe_redirect(add_query_arg(array('page' => 'mnbs-orders', 'mnbs_bulk_updated' => $updated), admin_url('admin.php')));
        exit;
    }

    public function handle_order_trash() {
        if (!current_user_can('manage_woocommerce')) wp_die('Unauthorized', 403);
        $order_id = isset($_POST['order_id']) ? absint($_POST['order_id']) : 0;
        check_admin_referer('mnbs_order_trash_' . $order_id);
        $order = wc_get_order($order_id);
        if (!$order) wp_die('Order not found.', 404);
        $order->delete(false); // Move to WooCommerce trash; do not permanently delete.
        wp_safe_redirect(add_query_arg(array('page' => 'mnbs-orders', 'mnbs_order_trashed' => '1'), admin_url('admin.php')));
        exit;
    }

    public function render_customers() {
        if (!current_user_can('manage_woocommerce')) return;
        $this->page_header('Customers', 'WooCommerce অর্ডার থেকে পাওয়া Registered ও Guest Customer');
        if (!function_exists('wc_get_orders')) {
            echo '<div class="notice notice-warning"><p>WooCommerce সক্রিয় করুন।</p></div>';
            $this->page_footer();
            return;
        }

        // Build a customer list from orders. This includes guest checkouts and does not
        // depend on a non-existent wc_get_customers() helper.
        $orders = wc_get_orders(array(
            'limit' => 200,
            'orderby' => 'date',
            'order' => 'DESC',
            'return' => 'objects'
        ));
        $customer_map = array();
        foreach ($orders as $order) {
            $email = strtolower(trim((string) $order->get_billing_email()));
            $phone = preg_replace('/\D+/', '', (string) $order->get_billing_phone());
            $key = $email ? 'email:' . $email : ($phone ? 'phone:' . $phone : 'order:' . $order->get_id());
            if (!isset($customer_map[$key])) {
                $customer_map[$key] = array(
                    'name' => trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()),
                    'phone' => $order->get_billing_phone(),
                    'email' => $order->get_billing_email(),
                    'orders' => 0,
                    'total' => 0,
                    'last_order' => $order->get_date_created()
                );
            }
            $customer_map[$key]['orders']++;
            $customer_map[$key]['total'] += (float) $order->get_total();
        }

        echo '<div class="mnbs-panel"><p>সাম্প্রতিক সর্বোচ্চ ২০০টি WooCommerce অর্ডার থেকে Customer-দের একত্র করা হয়েছে। Guest Customer-ও এখানে দেখা যাবে।</p>';
        echo '<table class="widefat striped"><thead><tr><th>Customer</th><th>Phone</th><th>Email</th><th>Orders</th><th>Total Spent</th><th>Last Order</th></tr></thead><tbody>';
        foreach ($customer_map as $customer) {
            echo '<tr><td>' . esc_html($customer['name'] ?: 'Guest Customer') . '</td>';
            echo '<td>' . esc_html($customer['phone'] ?: '—') . '</td>';
            echo '<td>' . esc_html($customer['email'] ?: '—') . '</td>';
            echo '<td>' . esc_html((string) $customer['orders']) . '</td>';
            echo '<td>' . (function_exists('wc_price') ? wp_kses_post(wc_price($customer['total'])) : esc_html(number_format($customer['total'], 2))) . '</td>';
            echo '<td>' . esc_html($customer['last_order'] ? wc_format_datetime($customer['last_order']) : '—') . '</td></tr>';
        }
        if (!$customer_map) echo '<tr><td colspan="6">এখনো কোনো WooCommerce অর্ডার থেকে Customer পাওয়া যায়নি।</td></tr>';
        echo '</tbody></table></div>';
        $this->page_footer();
    }

    public function handle_row_action() {
        if (!current_user_can('manage_woocommerce')) wp_die('Unauthorized', 403);
        $id = isset($_GET['record']) ? absint($_GET['record']) : 0;
        $action = isset($_GET['task']) ? sanitize_key(wp_unslash($_GET['task'])) : '';
        check_admin_referer('mnbs_row_action_' . $id);
        global $wpdb;
        $table = $wpdb->prefix . 'mnbs_abandoned';
        if ($id && 'complete' === $action) {
            $wpdb->update($table, array('status' => 'converted', 'updated_at' => current_time('mysql')), array('id' => $id), array('%s','%s'), array('%d'));
        } elseif ($id && 'delete' === $action) {
            $wpdb->delete($table, array('id' => $id), array('%d'));
        }
        wp_safe_redirect(add_query_arg(array('page' => 'mnbs-abandoned', 'mnbs_action_done' => $action), admin_url('admin.php')));
        exit;
    }

    public function export_incomplete() {
        if (!current_user_can('manage_woocommerce')) wp_die('Unauthorized', 403);
        check_admin_referer('mnbs_export_incomplete');
        global $wpdb;
        $table = $wpdb->prefix . 'mnbs_abandoned';
        $rows = $wpdb->get_results("SELECT * FROM {$table} ORDER BY updated_at DESC", ARRAY_A);
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=mn-business-incomplete-orders-' . gmdate('Y-m-d') . '.csv');
        $out = fopen('php://output', 'w');
        // UTF-8 BOM helps spreadsheet applications display Bangla correctly.
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, array('ID','Customer','Phone','Email','Address','Product','Quantity','Cart Total','Currency','Source','Status','Last Activity','Order ID'));
        foreach ((array) $rows as $row) {
            $items = json_decode((string)($row['cart_data'] ?? ''), true);
            $products = array(); $qty = array();
            if (is_array($items)) foreach ($items as $item) {
                $products[] = (string)($item['name'] ?? 'Product');
                $qty[] = (string)absint($item['quantity'] ?? 1);
            }
            fputcsv($out, array(
                $row['id'] ?? '', $row['customer_name'] ?? '', $row['phone'] ?? '', $row['email'] ?? '',
                $row['address'] ?? '', implode(' | ', $products), implode(' | ', $qty), $row['cart_total'] ?? '',
                $row['currency'] ?? '', $row['source_platform'] ?? '', $row['status'] ?? '',
                $row['updated_at'] ?? '', $row['converted_order_id'] ?? ''
            ));
        }
        fclose($out);
        exit;
    }

    private function row_action_url($id, $task) {
        $url = add_query_arg(array('action' => 'mnbs_row_action', 'record' => absint($id), 'task' => $task), admin_url('admin-post.php'));
        return wp_nonce_url($url, 'mnbs_row_action_' . absint($id));
    }

    public function render_abandoned() {
        if (!current_user_can('manage_woocommerce')) return;

        if (isset($_GET['view']) && 'settings' === sanitize_key(wp_unslash($_GET['view']))) {
            $this->render_incomplete_settings();
            return;
        }

        $this->mark_stale_checkouts();
        global $wpdb;
        $table = $wpdb->prefix . 'mnbs_abandoned';
        $lang = $this->get_admin_language();
        $is_bn = ('bn' === $lang);
        $t = function($bn, $en) use ($is_bn) { return $is_bn ? $bn : $en; };
        $search = isset($_GET['mnbs_io_search']) ? sanitize_text_field(wp_unslash($_GET['mnbs_io_search'])) : '';
        $status_filter = isset($_GET['mnbs_io_status']) ? sanitize_key(wp_unslash($_GET['mnbs_io_status'])) : '';
        if (!in_array($status_filter, array('', 'active', 'abandoned', 'converted'), true)) $status_filter = '';
        $date_preset = isset($_GET['mnbs_io_date']) ? sanitize_key(wp_unslash($_GET['mnbs_io_date'])) : '';
        if (!in_array($date_preset, array('', 'today', 'yesterday', 'last7', 'last30', 'last90', 'custom'), true)) $date_preset = '';
        $date_from = isset($_GET['mnbs_io_from']) ? sanitize_text_field(wp_unslash($_GET['mnbs_io_from'])) : '';
        $date_to = isset($_GET['mnbs_io_to']) ? sanitize_text_field(wp_unslash($_GET['mnbs_io_to'])) : '';
        $valid_date = function($v) { return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) !== false; };
        if (!$valid_date($date_from)) $date_from = '';
        if (!$valid_date($date_to)) $date_to = '';
        if ($date_preset && 'custom' !== $date_preset) {
            $now = current_time('timestamp');
            if ('today' === $date_preset) $date_from = $date_to = wp_date('Y-m-d', $now);
            elseif ('yesterday' === $date_preset) $date_from = $date_to = wp_date('Y-m-d', $now - DAY_IN_SECONDS);
            else {
                $days = array('last7'=>7, 'last30'=>30, 'last90'=>90);
                $n = isset($days[$date_preset]) ? $days[$date_preset] : 7;
                $date_from = wp_date('Y-m-d', $now - (($n - 1) * DAY_IN_SECONDS));
                $date_to = wp_date('Y-m-d', $now);
            }
        } elseif ($date_from || $date_to) $date_preset = 'custom';
        $sort_order = isset($_GET['mnbs_io_sort']) && 'ASC' === strtoupper(sanitize_key(wp_unslash($_GET['mnbs_io_sort']))) ? 'ASC' : 'DESC';
        $per_page = isset($_GET['mnbs_io_per_page']) ? absint($_GET['mnbs_io_per_page']) : 25;
        if (!in_array($per_page, array(10,25,50,100), true)) $per_page = 25;
        $paged = isset($_GET['paged']) ? max(1, absint($_GET['paged'])) : 1;

        $where = array('1=1');
        $params = array();
        if ($status_filter !== '') { $where[] = 'status = %s'; $params[] = $status_filter; }
        if ($search !== '') {
            $like = '%' . $wpdb->esc_like($search) . '%';
            $where[] = '(customer_name LIKE %s OR phone LIKE %s OR email LIKE %s OR address LIKE %s OR cart_data LIKE %s)';
            array_push($params, $like, $like, $like, $like, $like);
        }
        if ($date_from || $date_to) {
            $from = $date_from ?: $date_to;
            $to = $date_to ?: $date_from;
            if ($from > $to) { $tmp = $from; $from = $to; $to = $tmp; }
            $where[] = 'updated_at BETWEEN %s AND %s';
            $params[] = $from . ' 00:00:00';
            $params[] = $to . ' 23:59:59';
        }
        $where_sql = implode(' AND ', $where);
        $count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}";
        $total = $params ? (int) $wpdb->get_var($wpdb->prepare($count_sql, $params)) : (int) $wpdb->get_var($count_sql);
        $pages = max(1, (int) ceil($total / $per_page));
        if ($paged > $pages) $paged = $pages;
        $offset = ($paged - 1) * $per_page;
        $rows_sql = "SELECT * FROM {$table} WHERE {$where_sql} ORDER BY updated_at {$sort_order} LIMIT %d OFFSET %d";
        $row_params = $params;
        $row_params[] = $per_page;
        $row_params[] = $offset;
        $rows = $wpdb->get_results($wpdb->prepare($rows_sql, $row_params));

        $incomplete_count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE status IN ('active','abandoned')");
        $completed_count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE status = 'converted'");
        $pending_count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE status = 'active'");
        $this->page_header($t('অসম্পূর্ণ অর্ডার', 'Incomplete Orders'));
        echo '<div class="mnbs-orders-dashboard mnbs-incomplete-dashboard">';
        if (isset($_GET['mnbs_action_done'])) echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($t('রেকর্ড আপডেট হয়েছে।', 'Record updated successfully.')) . '</p></div>';
        echo '<div class="mnbs-orders-kpis">';
        echo '<div class="mnbs-orders-kpi kpi-total"><span class="mnbs-kpi-icon">▣</span><strong>' . esc_html(number_format_i18n($incomplete_count + $completed_count)) . '</strong><small>' . esc_html($t('মোট রেকর্ড', 'Total Records')) . '</small></div>';
        echo '<div class="mnbs-orders-kpi kpi-completed"><span class="mnbs-kpi-icon">✓</span><strong>' . esc_html(number_format_i18n($completed_count)) . '</strong><small>' . esc_html($t('সম্পন্ন', 'Completed')) . '</small></div>';
        echo '<div class="mnbs-orders-kpi kpi-processing"><span class="mnbs-kpi-icon">↻</span><strong>' . esc_html(number_format_i18n($incomplete_count)) . '</strong><small>' . esc_html($t('অসম্পূর্ণ', 'Incomplete')) . '</small></div>';
        echo '<div class="mnbs-orders-kpi kpi-pending"><span class="mnbs-kpi-icon">◷</span><strong>' . esc_html(number_format_i18n($pending_count)) . '</strong><small>' . esc_html($t('চলমান চেকআউট', 'Active Checkouts')) . '</small></div>';
        echo '</div>';
        echo '<div class="mnbs-orders-viewbar"><div><strong>' . esc_html($t('অসম্পূর্ণ অর্ডার ব্যবস্থাপনা', 'Incomplete Order Management')) . '</strong><span>' . esc_html($t('চেকআউট রেকর্ড দেখুন, খুঁজুন এবং পরিচালনা করুন', 'Review, search and manage checkout recovery records')) . '</span></div><div class="mnbs-orders-toolbar">';
        $export_url = wp_nonce_url(admin_url('admin-post.php?action=mnbs_export_incomplete'), 'mnbs_export_incomplete');
        echo '<a class="mnbs-top-button mnbs-export" href="' . esc_url($export_url) . '">' . esc_html($t('CSV রপ্তানি', 'Export CSV')) . '</a>';
        echo '<a class="mnbs-top-button" href="' . esc_url(admin_url('admin.php?page=mnbs-abandoned&view=settings')) . '">' . esc_html($t('সেটিংস', 'Settings')) . '</a></div></div>';
        echo '<div class="mnbs-panel mnbs-orders-panel"><form method="get" class="mnbs-orders-filters"><input type="hidden" name="page" value="mnbs-abandoned">';
        echo '<input type="search" name="mnbs_io_search" value="' . esc_attr($search) . '" placeholder="' . esc_attr($t('নাম, ফোন, ইমেইল বা ঠিকানা খুঁজুন', 'Search name, phone, email or address')) . '" class="regular-text mnbs-order-search">';
        echo '<select name="mnbs_io_date" class="mnbs-io-date"><option value="">' . esc_html($t('সব তারিখ', 'All dates')) . '</option>';
        $date_options = array('today'=>$t('আজকের অর্ডার','Today'),'yesterday'=>$t('গতকালের অর্ডার','Yesterday'),'last7'=>$t('গত ৭ দিন','Last 7 days'),'last30'=>$t('গত ৩০ দিন','Last 30 days'),'last90'=>$t('গত ৯০ দিন','Last 90 days'),'custom'=>$t('নির্দিষ্ট তারিখ','Custom date'));
        foreach ($date_options as $key=>$label) echo '<option value="' . esc_attr($key) . '" ' . selected($date_preset,$key,false) . '>' . esc_html($label) . '</option>';
        echo '</select><div class="mnbs-custom-date-fields mnbs-io-custom-date" ' . ('custom' === $date_preset ? '' : 'hidden') . '><label class="mnbs-date-field"><span>' . esc_html($t('শুরু','From')) . '</span><input type="date" name="mnbs_io_from" value="' . esc_attr($date_from) . '"></label><label class="mnbs-date-field"><span>' . esc_html($t('শেষ','To')) . '</span><input type="date" name="mnbs_io_to" value="' . esc_attr($date_to) . '"></label></div>';
        echo '<select name="mnbs_io_status"><option value="">' . esc_html($t('সব স্ট্যাটাস','All statuses')) . '</option><option value="active" ' . selected($status_filter,'active',false) . '>' . esc_html($t('চলমান','Active')) . '</option><option value="abandoned" ' . selected($status_filter,'abandoned',false) . '>' . esc_html($t('অসম্পূর্ণ','Incomplete')) . '</option><option value="converted" ' . selected($status_filter,'converted',false) . '>' . esc_html($t('সম্পন্ন','Completed')) . '</option></select>';
        echo '<select name="mnbs_io_sort"><option value="DESC" ' . selected($sort_order,'DESC',false) . '>' . esc_html($t('নতুন আগে','Newest first')) . '</option><option value="ASC" ' . selected($sort_order,'ASC',false) . '>' . esc_html($t('পুরোনো আগে','Oldest first')) . '</option></select>';
        echo '<select name="mnbs_io_per_page"><option value="10" ' . selected($per_page,10,false) . '>10</option><option value="25" ' . selected($per_page,25,false) . '>25</option><option value="50" ' . selected($per_page,50,false) . '>50</option><option value="100" ' . selected($per_page,100,false) . '>100</option></select>';
        echo '<button type="submit" class="button button-primary">' . esc_html($t('খুঁজুন / ফিল্টার','Search / Filter')) . '</button><a class="button" href="' . esc_url(admin_url('admin.php?page=mnbs-abandoned')) . '">' . esc_html($t('রিসেট','Reset')) . '</a></form>';
        echo '<script>(function(){var f=document.querySelector(".mnbs-orders-filters"),p=f&&f.querySelector(".mnbs-io-date"),w=f&&f.querySelector(".mnbs-io-custom-date");if(!p||!w)return;function t(){var show=p.value==="custom";w.hidden=!show;w.querySelectorAll("input").forEach(function(i){i.disabled=!show;});}p.addEventListener("change",t);t();})();</script>';
        echo '<div class="mnbs-orders-summary"><strong>' . esc_html($t('মোট পাওয়া রেকর্ড','Total records found')) . ': ' . esc_html(number_format_i18n($total)) . '</strong><span>' . esc_html($t('পৃষ্ঠা','Page')) . ' ' . esc_html(number_format_i18n($paged)) . ' / ' . esc_html(number_format_i18n($pages)) . '</span></div>';
        echo '<div class="mnbs-orders-table-wrap"><table class="widefat striped mnbs-orders-table mnbs-incomplete-table"><thead><tr><th>#</th><th>' . esc_html($t('কাস্টমার','Customer')) . '</th><th>' . esc_html($t('যোগাযোগ','Contact')) . '</th><th>' . esc_html($t('ঠিকানা','Address')) . '</th><th>' . esc_html($t('পণ্য','Product')) . '</th><th>' . esc_html($t('স্ট্যাটাস','Status')) . '</th><th>' . esc_html($t('কার্যক্রম','Actions')) . '</th><th>' . esc_html($t('সময়','Time')) . '</th></tr></thead><tbody>';
        $index = $offset;
        foreach ($rows as $row) {
            $index++;
            $items = json_decode((string)$row->cart_data, true);
            $product_lines = array();
            if (is_array($items)) foreach ($items as $item) $product_lines[] = array('name'=>isset($item['name'])?(string)$item['name']:'Product','quantity'=>isset($item['quantity'])?absint($item['quantity']):1,'product_id'=>isset($item['product_id'])?absint($item['product_id']):0);
            $phone_digits = preg_replace('/[^0-9]/', '', (string)$row->phone);
            if (0 === strpos($phone_digits, '0')) $phone_digits = '88' . $phone_digits;
            $product_names = array();
            foreach ($product_lines as $line) $product_names[] = $line['name'] . ' × ' . $line['quantity'];
            $template_vars = array('{{customer_name}}'=>(string)($row->customer_name ?: 'গ্রাহক'),'{{phone}}'=>(string)$row->phone,'{{email}}'=>(string)$row->email,'{{address}}'=>(string)$row->address,'{{product_name}}'=>$product_names?implode(', ',$product_names):'আপনার পণ্য','{{cart_total}}'=>number_format_i18n((float)$row->cart_total,2).' '.(string)($row->currency?:'BDT'),'{{order_date}}'=>!empty($row->updated_at)?wp_date(get_option('date_format'),strtotime($row->updated_at)):'','{{site_name}}'=>(string)get_option('mnbs_io_site_name',get_bloginfo('name')),'{{site_url}}'=>(string)get_option('mnbs_io_site_url',home_url('/')));
            $wa_template = (string)get_option('mnbs_io_whatsapp_template','হ্যালো {{customer_name}}, আপনার {{product_name}} অর্ডারটি সম্পূর্ণ হয়নি।');
            $wa_url = $phone_digits ? 'https://wa.me/'.$phone_digits.'?text='.rawurlencode(strtr($wa_template,$template_vars)) : '';
            $email_subject = strtr((string)get_option('mnbs_io_email_subject','Incomplete Order – {{product_name}}'),$template_vars);
            $email_body = strtr((string)get_option('mnbs_io_email_body',''),$template_vars);
            $email_url = !empty($row->email)?'mailto:'.rawurlencode((string)$row->email).'?subject='.rawurlencode($email_subject).'&body='.rawurlencode($email_body):'';
            $map_url = !empty($row->address)?'https://www.google.com/maps/search/?api=1&query='.rawurlencode((string)$row->address):'';
            $is_completed = ('converted' === $row->status);
            $status_text = $is_completed ? $t('সম্পন্ন','Completed') : (('abandoned' === $row->status) ? $t('অসম্পূর্ণ','Incomplete') : $t('চলমান','Active'));
            $time_text = !empty($row->updated_at)?human_time_diff(strtotime($row->updated_at),current_time('timestamp')).' '.$t('আগে','ago'):'—';
            echo '<tr><td>' . esc_html(number_format_i18n($index)) . '</td><td class="mnbs-order-customer"><strong>' . esc_html($row->customer_name ?: $t('অতিথি','Guest')) . '</strong></td><td>' . ($phone_digits?'<a class="mnbs-phone-link" href="tel:'.esc_attr($row->phone).'">'.esc_html($row->phone).'</a>':'—');
            if (!empty($row->email)) echo '<small>' . esc_html($row->email) . '</small>';
            echo '</td><td>' . esc_html($row->address ?: '—') . '</td><td>';
            $product_url = '';
            foreach ($product_lines as $line) { $pid = absint($line['product_id']); if (!$pid) continue; $prod = function_exists('wc_get_product')?wc_get_product($pid):false; if ($prod && $prod->is_type('variation')) $pid = absint($prod->get_parent_id()); if ($prod && get_permalink($pid)) { $product_url = get_permalink($pid); break; } }
            if ($product_url) echo '<a class="mnbs-view-product-link" href="' . esc_url($product_url) . '" target="_blank" rel="noopener">' . esc_html($t('পণ্য দেখুন','View product')) . '</a>';
            else echo '<span class="mnbs-no-product">' . esc_html($t('পণ্যের তথ্য নেই','No product data')) . '</span>';
            echo '</td><td><span class="mnbs-order-status-badge ' . ($is_completed?'is-completed':(('abandoned'===$row->status)?'is-cancelled':'is-processing')) . '">' . esc_html($status_text) . '</span>';
            if ($is_completed && !empty($row->converted_order_id)) { $order_url = admin_url('admin.php?page=wc-orders&action=edit&id='.absint($row->converted_order_id)); echo '<small><a href="'.esc_url($order_url).'">Order #'.esc_html($row->converted_order_id).'</a></small>'; }
            echo '</td><td><div class="mnbs-row-actions">';
            if ($wa_url) echo '<a class="mnbs-icon-action action-whatsapp" href="'.esc_url($wa_url).'" target="_blank" rel="noopener" title="WhatsApp">W</a>'; else echo '<span class="mnbs-icon-action is-disabled">W</span>';
            if ($email_url) echo '<a class="mnbs-icon-action action-email" href="'.esc_url($email_url).'" title="Email">&#9993;</a>'; else echo '<span class="mnbs-icon-action is-disabled">&#9993;</span>';
            if ($map_url) echo '<a class="mnbs-icon-action action-map" href="'.esc_url($map_url).'" target="_blank" rel="noopener" title="'.esc_attr($t('ম্যাপে দেখুন','Open map')).'">&#9678;</a>'; else echo '<span class="mnbs-icon-action is-disabled">&#9678;</span>';
            if (!$is_completed) echo '<a class="mnbs-icon-action action-complete" href="'.esc_url($this->row_action_url($row->id,'complete')).'" title="'.esc_attr($t('সম্পন্ন হিসেবে চিহ্নিত করুন','Mark completed')).'">&#10003;</a>'; else echo '<span class="mnbs-icon-action is-disabled">&#10003;</span>';
            echo '<a class="mnbs-icon-action action-delete" href="'.esc_url($this->row_action_url($row->id,'delete')).'" onclick="return confirm(\''.esc_js($t('এই রেকর্ডটি মুছে ফেলবেন?','Delete this record?')).'\')" title="'.esc_attr($t('মুছুন','Delete')).'">&#128465;</a></div></td><td><span class="mnbs-time-label">' . esc_html($time_text) . '</span></td></tr>';
        }
        if (!$rows) echo '<tr><td colspan="8" class="mnbs-empty-state">' . esc_html($t('কোনো Checkout Record পাওয়া যায়নি।','No checkout records found.')) . '</td></tr>';
        echo '</tbody></table></div>';
        if ($pages > 1) {
            $base = add_query_arg(array('page'=>'mnbs-abandoned','mnbs_io_search'=>$search,'mnbs_io_status'=>$status_filter,'mnbs_io_date'=>$date_preset,'mnbs_io_from'=>$date_from,'mnbs_io_to'=>$date_to,'mnbs_io_sort'=>$sort_order,'mnbs_io_per_page'=>$per_page,'paged'=>'%#%'),admin_url('admin.php'));
            echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post(paginate_links(array('base'=>$base,'format'=>'','current'=>$paged,'total'=>$pages,'prev_text'=>'&laquo;','next_text'=>'&raquo;'))) . '</div></div>';
        }
        echo '</div></div>';
        $this->page_footer();
    }

    public function render_incomplete_settings() {
        if (!current_user_can('manage_options')) return;
        $this->page_header('Incomplete Orders Settings', 'শুধু Incomplete Orders-এর WhatsApp ও Email Template Configuration');
        echo '<div class="mnbs-panel"><h2>Incomplete Orders Tracker Settings</h2>';
        echo '<p>এই সেটিংস শুধু Incomplete Orders পেজের WhatsApp ও Email action-এ কাজ করবে। অন্য মডিউলের Settings পরিবর্তন হবে না।</p>';
        echo '<form method="post" action="options.php">';
        settings_fields('mnbs_incomplete_settings_group');
        echo '<table class="form-table">';
        echo '<tr><th scope="row"><label for="mnbs_io_site_name">Site Name</label></th><td><input class="regular-text" type="text" id="mnbs_io_site_name" name="mnbs_io_site_name" value="' . esc_attr(get_option('mnbs_io_site_name', get_bloginfo('name'))) . '"></td></tr>';
        echo '<tr><th scope="row"><label for="mnbs_io_site_url">Site URL</label></th><td><input class="regular-text" type="url" id="mnbs_io_site_url" name="mnbs_io_site_url" value="' . esc_attr(get_option('mnbs_io_site_url', home_url('/'))) . '"></td></tr>';
        echo '<tr><th scope="row"><label for="mnbs_io_whatsapp_template">WhatsApp Template</label></th><td><textarea class="large-text" rows="5" id="mnbs_io_whatsapp_template" name="mnbs_io_whatsapp_template">' . esc_textarea(get_option('mnbs_io_whatsapp_template', 'হ্যালো {{customer_name}}, আপনার {{product_name}} অর্ডারটি সম্পূর্ণ হয়নি।')) . '</textarea>';
        echo '<p class="description">Placeholders: <code>{{customer_name}}</code>, <code>{{phone}}</code>, <code>{{email}}</code>, <code>{{address}}</code>, <code>{{product_name}}</code>, <code>{{cart_total}}</code>, <code>{{order_date}}</code>, <code>{{site_name}}</code>, <code>{{site_url}}</code></p></td></tr>';
        echo '<tr><th scope="row"><label for="mnbs_io_email_subject">Email Subject</label></th><td><input class="large-text" type="text" id="mnbs_io_email_subject" name="mnbs_io_email_subject" value="' . esc_attr(get_option('mnbs_io_email_subject', 'Incomplete Order – {{product_name}}')) . '"></td></tr>';
        echo '<tr><th scope="row"><label for="mnbs_io_email_body">Email Body</label></th><td><textarea class="large-text" rows="8" id="mnbs_io_email_body" name="mnbs_io_email_body">' . esc_textarea(get_option('mnbs_io_email_body', 'হ্যালো {{customer_name}},')) . '</textarea>';
        echo '<p class="description">Email placeholders: একই তালিকা ব্যবহার করতে পারবেন।</p></td></tr>';
        echo '</table>';
        submit_button('Save Settings');
        echo '</form></div>';
        $this->page_footer();
    }

    public function render_settings() {
        if (!current_user_can('manage_options')) return;
        $this->page_header('Settings', 'আপনার ওয়েবসাইটের ব্যবসায়িক পরিচিতি ও Plugin Configuration');
        echo '<div class="mnbs-panel"><h2>Business Profile & Checkout Recovery</h2>';
        echo '<form method="post" action="options.php">';
        settings_fields('mnbs_settings_group');
        echo '<table class="form-table">';
        echo '<tr><th scope="row"><label for="mnbs_business_name">Business Name</label></th><td>';
        echo '<input name="mnbs_business_name" id="mnbs_business_name" type="text" class="regular-text" value="' . esc_attr(get_option('mnbs_business_name', get_bloginfo('name'))) . '" />';
        echo '<p class="description">Dashboard ও Checkout Privacy Notice-এ এই নাম দেখানো হবে।</p></td></tr>';
        echo '<tr><th scope="row"><label for="mnbs_abandoned_minutes">Incomplete Order timeout (minutes)</label></th><td>';
        echo '<input name="mnbs_abandoned_minutes" id="mnbs_abandoned_minutes" type="number" min="5" max="1440" step="1" value="' . esc_attr((string) get_option('mnbs_abandoned_minutes', 15)) . '" />';
        echo '<p class="description">শেষ Checkout activity-এর কত মিনিট পর Incomplete হিসেবে চিহ্নিত হবে (সর্বনিম্ন ৫ মিনিট)।</p></td></tr>';
        echo '</table>';
        submit_button('Save Settings');
        echo '</form></div>';
        echo '<div class="mnbs-panel"><h2>Universal Integration API</h2>';
        echo '<p>Shopify, Custom PHP বা অন্য eCommerce platform থেকে signed server-to-server event পাঠাতে এই endpoint ব্যবহার করুন। Browser-এ API secret প্রকাশ করবেন না।</p>';
        echo '<p><strong>Endpoint:</strong> <code>' . esc_html(rest_url('mnbs/v1/checkout-event')) . '</code></p>';
        $api_secret = (string) get_option('mnbs_api_secret', '');
        if ($api_secret) {
            echo '<p><strong>Integration Secret:</strong> <code style="user-select:all;word-break:break-all;">' . esc_html($api_secret) . '</code></p>';
        } else {
            echo '<p>এখনো Integration Secret তৈরি হয়নি।</p>';
        }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="mnbs_generate_api_secret" />';
        wp_nonce_field('mnbs_generate_api_secret');
        submit_button($api_secret ? 'Regenerate Integration Secret' : 'Generate Integration Secret', 'secondary', 'submit', false);
        echo '</form>';
        echo '<p class="description">Secret regenerate করলে পুরোনো integrations-এর signature আর কাজ করবে না। API কেবল HTTPS-এ ব্যবহার করুন।</p>';
        echo '<p><strong>Signature:</strong> HMAC-SHA256(timestamp + "." + raw JSON body, secret); headers: X-MNBS-Timestamp এবং X-MNBS-Signature.</p>';
        echo '<p><strong>Supported events:</strong> checkout_started, checkout_updated, checkout_abandoned, order_completed.</p>';
        echo '</div>';
        echo '<div class="mnbs-panel"><h2>Version ' . esc_html(MNBS_VERSION) . '</h2>';
        echo '<p>এই Plugin প্রতিটি WordPress ওয়েবসাইটে আলাদাভাবে ইনস্টল হবে। প্রতিটি সাইটের Database, Orders, Customers ও Settings সেই সাইটেই আলাদা থাকবে।</p>';
        echo '<p>Version 2.0.2: Elementor / PRO Elements ও WooCommerce Checkout form-এ Privacy Notice দেখিয়ে customer-entered contact fields debounce auto-save করা হয়। আলাদা recovery checkbox নেই; notice display নিজে consent নয়। Checkout Blocks, iframe এবং third-party private AJAX checkout-এর জন্য আলাদা tested adapter প্রয়োজন হতে পারে।</p></div>';
        $this->page_footer();
    }

}
function woocommerce_exists() { return class_exists('WooCommerce'); }
