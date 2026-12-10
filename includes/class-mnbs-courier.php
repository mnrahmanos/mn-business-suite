<?php
if (!defined('ABSPATH')) exit;

/** Courier operations workspace. API adapters are deliberately disabled until provider-specific credentials and verified API contracts are configured. */
class MNBS_Courier {
    private static $instance = null;
    private $table;
    private $providers = array('steadfast'=>'Steadfast','pathao'=>'Pathao Courier','redx'=>'RedX','paperfly'=>'Paperfly','ecourier'=>'eCourier','carrybee'=>'CarryBee');
    public static function instance() { if (null === self::$instance) self::$instance = new self(); return self::$instance; }
    private function __construct() {
        global $wpdb; $this->table = $wpdb->prefix . 'mnbs_parcels';
        add_action('admin_menu', array($this, 'admin_menu'), 40);
        add_action('admin_post_mnbs_courier_save_settings', array($this, 'save_settings'));
        add_action('admin_post_mnbs_courier_save_parcel', array($this, 'save_parcel'));
        add_action('admin_post_mnbs_courier_update_parcel', array($this, 'update_parcel'));
        add_action('admin_post_mnbs_steadfast_test_connection', array($this, 'steadfast_test_connection'));
        add_action('admin_post_mnbs_steadfast_book_order', array($this, 'steadfast_book_order'));
        add_action('admin_post_mnbs_steadfast_bulk_book_orders', array($this, 'steadfast_bulk_book_orders'));
        add_action('admin_post_mnbs_steadfast_return_request', array($this, 'steadfast_return_request'));
        add_action('admin_post_mnbs_steadfast_sync_parcel', array($this, 'steadfast_sync_parcel'));
        add_filter('cron_schedules', array($this, 'add_sync_schedule'));
        add_action('init', array($this, 'schedule_steadfast_sync'));
        add_action('mnbs_steadfast_scheduled_sync', array($this, 'run_scheduled_steadfast_sync'));
    }
    public static function install() {
        global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = $wpdb->prefix . 'mnbs_parcels'; $charset = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE $table (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            order_id bigint(20) unsigned NOT NULL DEFAULT 0,
            provider varchar(30) NOT NULL,
            tracking_id varchar(120) NOT NULL DEFAULT '',
            consignment_id varchar(120) NOT NULL DEFAULT '',
            courier_charge decimal(18,2) NOT NULL DEFAULT 0,
            status varchar(30) NOT NULL DEFAULT 'pending',
            recipient_name varchar(190) NOT NULL DEFAULT '',
            recipient_phone varchar(40) NOT NULL DEFAULT '',
            recipient_address text NULL,
            notes text NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY order_id (order_id),
            KEY provider (provider),
            KEY tracking_id (tracking_id),
            KEY status (status),
            KEY created_at (created_at)
        ) $charset;";
        dbDelta($sql);
    }
    private function lang() { $l = get_user_meta(get_current_user_id(), 'mnbs_admin_language', true); if (isset($_GET['mnbs_language'])) $l = sanitize_key(wp_unslash($_GET['mnbs_language'])); return in_array($l, array('bn','en'), true) ? $l : 'en'; }
    private function t($bn,$en) { return $this->lang() === 'bn' ? $bn : $en; }
    private function url($args=array()) { return add_query_arg(array_merge(array('page'=>'mnbs-courier'), $args, array('mnbs_language'=>$this->lang())), admin_url('admin.php')); }
    public function admin_menu() { $bn = $this->lang()==='bn'; add_submenu_page('mnbs-dashboard', $bn?'কুরিয়ার অটোমেশন':'Courier Automation', $bn?'কুরিয়ার অটোমেশন':'Courier Automation', 'manage_woocommerce', 'mnbs-courier', array($this,'render_page')); }
    private function encrypt($value) {
        if ($value === '') return '';
        if (!function_exists('openssl_encrypt')) return '';
        $key = hash('sha256', wp_salt('auth'), true); $iv = random_bytes(16);
        $cipher = openssl_encrypt($value, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
        return $cipher === false ? '' : base64_encode($iv.$cipher);
    }
    private function decrypt($value) {
        if (!$value || !function_exists('openssl_decrypt')) return '';
        $raw = base64_decode($value, true); if (!$raw || strlen($raw)<17) return '';
        return (string) openssl_decrypt(substr($raw,16), 'AES-256-CBC', hash('sha256',wp_salt('auth'),true), OPENSSL_RAW_DATA, substr($raw,0,16));
    }
    public function save_settings() {
        if (!current_user_can('manage_woocommerce')) wp_die('Unauthorized',403);
        check_admin_referer('mnbs_courier_save_settings'); $saved = get_option('mnbs_courier_credentials', array()); if (!is_array($saved)) $saved=array();
        foreach ($this->providers as $key=>$label) {
            $input = isset($_POST['provider'][$key]) && is_array($_POST['provider'][$key]) ? wp_unslash($_POST['provider'][$key]) : array();
            $current = isset($saved[$key]) && is_array($saved[$key]) ? $saved[$key] : array();
            // Migrate v2.5.2's mistakenly encrypted environment values to plain enum values.
            if (isset($current['environment']) && !in_array($current['environment'], array('sandbox','production'), true)) {
                $legacy_environment = $this->decrypt($current['environment']);
                $current['environment'] = in_array($legacy_environment, array('sandbox','production'), true) ? $legacy_environment : 'production';
            }
            foreach (array('merchant_id','api_key','api_secret','base_url','username','password','client_id','client_secret','client_context','pickup_store_id','environment') as $field) {
                if (!isset($input[$field])) continue; $value = trim((string)$input[$field]);
                if ($field === 'base_url') $current[$field] = esc_url_raw($value);
                elseif ($field === 'environment') $current[$field] = in_array($value, array('sandbox','production'), true) ? $value : 'production';
                elseif ($value !== '') $current[$field] = $this->encrypt(sanitize_text_field($value));
            }
            $current['enabled'] = !empty($input['enabled']) ? 1 : 0; $saved[$key]=$current;
        }
        update_option('mnbs_courier_credentials', $saved, false);
        // A new or disabled Steadfast credential set invalidates the previous connection check.
        delete_option('mnbs_steadfast_connection');
        wp_safe_redirect($this->url(array('tab'=>'settings','saved'=>'1'))); exit;
    }
    /** Steadfast v1 request helper. API secrets are decrypted only server-side. */
    private function steadfast_request($path, $method = 'GET', $body = null) {
        $saved = get_option('mnbs_courier_credentials', array());
        $c = isset($saved['steadfast']) && is_array($saved['steadfast']) ? $saved['steadfast'] : array();
        $api_key = !empty($c['api_key']) ? $this->decrypt($c['api_key']) : '';
        $api_secret = !empty($c['api_secret']) ? $this->decrypt($c['api_secret']) : '';
        if (empty($c['enabled'])) return new WP_Error('mnbs_steadfast_disabled', 'Enable Steadfast and save its credentials before connecting.');
        if (!$api_key || !$api_secret) return new WP_Error('mnbs_steadfast_credentials', 'Steadfast API Key and Secret Key are required.');
        $url = 'https://portal.packzy.com/api/v1/' . ltrim($path, '/');
        $args = array('method'=>strtoupper($method), 'timeout'=>25, 'redirection'=>0, 'sslverify'=>true,
            'headers'=>array('Api-Key'=>$api_key, 'Secret-Key'=>$api_secret, 'Accept'=>'application/json', 'Content-Type'=>'application/json'));
        if (null !== $body) $args['body'] = wp_json_encode($body);
        $response = wp_remote_request($url, $args);
        if (is_wp_error($response)) return new WP_Error('mnbs_steadfast_http', 'Steadfast request failed: ' . $response->get_error_message());
        $code = (int) wp_remote_retrieve_response_code($response); $raw = wp_remote_retrieve_body($response); $data = json_decode($raw, true);
        if ($code < 200 || $code >= 300) {
            $message = is_array($data) && !empty($data['message']) ? sanitize_text_field($data['message']) : 'Steadfast returned HTTP ' . $code . '.';
            return new WP_Error('mnbs_steadfast_api_' . $code, $message, array('status'=>$code));
        }
        if (!is_array($data)) return new WP_Error('mnbs_steadfast_invalid_response', 'Steadfast returned an unreadable response.');
        if (isset($data['status']) && is_numeric($data['status']) && (int)$data['status'] >= 400) {
            $message = !empty($data['message']) ? sanitize_text_field($data['message']) : 'Steadfast rejected the request.';
            return new WP_Error('mnbs_steadfast_rejected', $message);
        }
        return $data;
    }
    private function steadfast_notice_redirect($key, $message, $tab = 'settings') {
        set_transient('mnbs_steadfast_notice_' . get_current_user_id(), array('key'=>$key, 'message'=>sanitize_text_field($message)), 90);
        wp_safe_redirect($this->url(array('tab'=>$tab))); exit;
    }
    private function steadfast_phone($phone) {
        $phone = preg_replace('/\D+/', '', (string)$phone);
        if (strpos($phone, '00880') === 0) $phone = substr($phone, 2);
        if (strpos($phone, '880') === 0 && strlen($phone) === 13) $phone = '0' . substr($phone, 3);
        if (strlen($phone) === 10 && $phone[0] === '1') $phone = '0' . $phone;
        return $phone;
    }
    private function steadfast_map_status($delivery, $return = '') {
        $raw = strtolower(trim((string)$return));
        if ($raw && (strpos($raw, 'return') !== false || strpos($raw, 'partial_delivered') !== false)) return 'returned';
        $s = strtolower(trim((string)$delivery));
        $map = array(
            'pending'=>'pending','in_review'=>'booked','delivered'=>'delivered','cancelled'=>'cancelled','canceled'=>'cancelled',
            'in_transit'=>'in_transit','picked_up'=>'picked_up','picked-up'=>'picked_up','out_for_delivery'=>'in_transit',
            'hold'=>'pending','partial_delivered'=>'returned','partial_delivered_approval_pending'=>'returned',
            'partial_delivered_returned'=>'returned','partial_delivered_return_processing'=>'returned',
            'delivered_approval_pending'=>'in_transit','cancelled_approval_pending'=>'cancelled',
            'cancelled_return_rider_assigned'=>'returned','cancelled_return_in_transit'=>'returned',
            'cancelled_returned_to_merchant'=>'returned','returned'=>'returned','failed'=>'failed'
        );
        return isset($map[$s]) ? $map[$s] : 'pending';
    }
    public function steadfast_test_connection() {
        if (!current_user_can('manage_woocommerce')) wp_die('Unauthorized', 403);
        check_admin_referer('mnbs_steadfast_test_connection');
        delete_option('mnbs_steadfast_connection');
        $result = $this->steadfast_request('get_balance', 'GET');
        if (is_wp_error($result)) $this->steadfast_notice_redirect('error', $result->get_error_message());
        $balance = isset($result['current_balance']) && is_numeric($result['current_balance']) ? (float)$result['current_balance'] : null;
        update_option('mnbs_steadfast_connection', array('connected'=>1, 'tested_at'=>current_time('mysql', true), 'balance'=>$balance), false);
        $message = 'Steadfast API connection verified successfully.';
        if (null !== $balance) $message .= ' Current balance: BDT ' . number_format($balance, 2);
        $this->steadfast_notice_redirect('success', $message);
    }
    private function steadfast_order_payload($order) {
        if (!$order || !is_object($order)) return new WP_Error('mnbs_invalid_order', 'A valid WooCommerce order is required.');
        $name = trim($order->get_formatted_billing_full_name());
        if (!$name && method_exists($order, 'get_formatted_shipping_full_name')) $name = trim($order->get_formatted_shipping_full_name());
        $phone = $this->steadfast_phone($order->get_billing_phone());
        $address_parts = array($order->get_billing_address_1(), $order->get_billing_address_2(), $order->get_billing_city(), $order->get_billing_state(), $order->get_billing_postcode(), $order->get_billing_country());
        $address_parts = array_filter(array_map('trim', $address_parts));
        if (!$address_parts) { $address_parts = array($order->get_shipping_address_1(), $order->get_shipping_address_2(), $order->get_shipping_city(), $order->get_shipping_state(), $order->get_shipping_postcode(), $order->get_shipping_country()); $address_parts = array_filter(array_map('trim', $address_parts)); }
        $address = implode(', ', $address_parts);
        if (!$name || !preg_match('/^01[3-9]\d{8}$/', $phone) || !$address) return new WP_Error('mnbs_order_data', 'Order #' . $order->get_id() . ' needs a valid recipient name, Bangladesh mobile number (01XXXXXXXXX), and billing or shipping address.');
        $items = array(); foreach ($order->get_items() as $item) $items[] = $item->get_name() . ' x ' . (int)$item->get_quantity();
        $cod_amount = ($order->get_payment_method() === 'cod') ? (float)$order->get_total() : 0;
        $payload = array('invoice'=>'MN-' . $order->get_id(), 'recipient_name'=>substr($name,0,100), 'recipient_phone'=>$phone,
            'recipient_address'=>substr($address,0,250), 'cod_amount'=>max(0,round($cod_amount,2)), 'item_description'=>substr(implode(', ',$items),0,200));
        $email = sanitize_email($order->get_billing_email()); if ($email) $payload['recipient_email'] = $email;
        $customer_note = $order->get_customer_note(); if ($customer_note) $payload['note'] = substr(sanitize_textarea_field($customer_note),0,200);
        return array('payload'=>$payload, 'name'=>$name, 'phone'=>$phone, 'address'=>substr($address,0,250), 'cod'=>$cod_amount);
    }
    private function steadfast_store_booking($order, $consignment, $tracking, $note = 'Created through Steadfast API.') {
        global $wpdb;
        $consignment = sanitize_text_field((string)$consignment); $tracking = sanitize_text_field((string)$tracking);
        if (!$consignment && !$tracking) return new WP_Error('mnbs_missing_tracking', 'Steadfast did not return a consignment ID or tracking code.');
        $data = $this->steadfast_order_payload($order); if (is_wp_error($data)) return $data;
        $inserted = $wpdb->insert($this->table, array('order_id'=>(int)$order->get_id(),'provider'=>'steadfast','tracking_id'=>$tracking,'consignment_id'=>$consignment,
            'courier_charge'=>0,'status'=>'booked','recipient_name'=>$data['name'],'recipient_phone'=>$data['phone'],'recipient_address'=>$data['address'],
            'notes'=>$note . ' COD: ' . number_format((float)$data['cod'],2,'.',''),'created_at'=>current_time('mysql',true),'updated_at'=>current_time('mysql',true)),
            array('%d','%s','%s','%s','%f','%s','%s','%s','%s','%s','%s','%s'));
        if (!$inserted) return new WP_Error('mnbs_parcel_save_failed', 'Courier accepted order #' . $order->get_id() . ', but its local parcel record could not be saved. Tracking: ' . ($tracking ?: $consignment));
        $order->update_meta_data('_mnbs_steadfast_consignment_id', $consignment);
        $order->update_meta_data('_mnbs_steadfast_tracking_code', $tracking);
        $order->add_order_note('Steadfast parcel booked. Consignment: ' . ($consignment ?: '—') . '; Tracking: ' . ($tracking ?: '—'));
        $order->save();
        return (int)$wpdb->insert_id;
    }
    public function steadfast_book_order() {
        if (!current_user_can('manage_woocommerce')) wp_die('Unauthorized', 403);
        check_admin_referer('mnbs_steadfast_book_order');
        if (!function_exists('wc_get_order')) $this->steadfast_notice_redirect('error', 'WooCommerce is not available.', 'book');
        $order_id = isset($_POST['order_id']) ? absint($_POST['order_id']) : 0;
        $order = $order_id ? wc_get_order($order_id) : false;
        if (!$order) $this->steadfast_notice_redirect('error', 'A valid WooCommerce Order ID is required.', 'book');
        global $wpdb;
        $existing = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$this->table} WHERE order_id=%d AND provider='steadfast' LIMIT 1", $order_id));
        if ($existing) $this->steadfast_notice_redirect('error', 'This order already has a Steadfast parcel record. Duplicate booking was blocked.', 'book');
        $prepared = $this->steadfast_order_payload($order);
        if (is_wp_error($prepared)) $this->steadfast_notice_redirect('error', $prepared->get_error_message(), 'book');
        $result = $this->steadfast_request('create_order', 'POST', $prepared['payload']);
        if (is_wp_error($result)) $this->steadfast_notice_redirect('error', $result->get_error_message(), 'book');
        $consignment = isset($result['consignment']) && is_array($result['consignment']) ? $result['consignment'] : $result;
        $consignment_id = isset($consignment['consignment_id']) ? $consignment['consignment_id'] : '';
        $tracking = isset($consignment['tracking_code']) ? $consignment['tracking_code'] : '';
        $stored = $this->steadfast_store_booking($order, $consignment_id, $tracking);
        if (is_wp_error($stored)) $this->steadfast_notice_redirect('error', $stored->get_error_message(), 'book');
        $this->steadfast_notice_redirect('success', 'Steadfast parcel booked successfully. Tracking: ' . ($tracking ?: $consignment_id), 'dashboard');
    }
    public function steadfast_bulk_book_orders() {
        if (!current_user_can('manage_woocommerce')) wp_die('Unauthorized', 403);
        check_admin_referer('mnbs_steadfast_bulk_book_orders');
        if (!function_exists('wc_get_order')) $this->steadfast_notice_redirect('error', 'WooCommerce is not available.', 'book');
        $raw = isset($_POST['order_ids']) ? sanitize_textarea_field(wp_unslash($_POST['order_ids'])) : '';
        $ids = array_values(array_unique(array_filter(array_map('absint', preg_split('/[\s,;]+/', $raw)))));
        if (!$ids) $this->steadfast_notice_redirect('error', 'Enter at least one WooCommerce Order ID.', 'book');
        if (count($ids) > 500) $this->steadfast_notice_redirect('error', 'A Steadfast bulk request can contain at most 500 orders.', 'book');
        global $wpdb; $orders = array(); $payloads = array(); $prepared_by_invoice = array(); $skipped = array();
        foreach ($ids as $id) {
            $order = wc_get_order($id);
            if (!$order) { $skipped[] = '#' . $id . ' (not found)'; continue; }
            $existing = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$this->table} WHERE order_id=%d AND provider='steadfast' LIMIT 1", $id));
            if ($existing) { $skipped[] = '#' . $id . ' (already booked/recorded)'; continue; }
            $prepared = $this->steadfast_order_payload($order);
            if (is_wp_error($prepared)) { $skipped[] = '#' . $id . ' (' . $prepared->get_error_message() . ')'; continue; }
            $invoice = $prepared['payload']['invoice'];
            $orders[$invoice] = $order; $prepared_by_invoice[$invoice] = $prepared; $payloads[] = $prepared['payload'];
        }
        if (!$payloads) $this->steadfast_notice_redirect('error', 'No eligible orders to book. ' . implode('; ', $skipped), 'book');
        // Steadfast bulk endpoint accepts a JSON array of order payloads (max 500).
        $result = $this->steadfast_request('create_order/bulk-order', 'POST', $payloads);
        if (is_wp_error($result)) $this->steadfast_notice_redirect('error', $result->get_error_message(), 'book');
        $items = isset($result['data']) && is_array($result['data']) ? $result['data'] : (isset($result[0]) ? $result : array());
        $success = 0; $failed = array(); $processed_invoices = array();
        foreach ($items as $item) {
            if (!is_array($item) || empty($item['invoice'])) continue;
            $invoice = sanitize_text_field((string)$item['invoice']);
            if (!isset($orders[$invoice])) continue;
            $processed_invoices[$invoice] = true;
            $status = isset($item['status']) ? strtolower((string)$item['status']) : '';
            if ($status !== 'success') { $failed[] = $invoice . ': ' . (isset($item['message']) ? sanitize_text_field($item['message']) : 'Booking rejected'); continue; }
            $stored = $this->steadfast_store_booking($orders[$invoice], isset($item['consignment_id']) ? $item['consignment_id'] : '', isset($item['tracking_code']) ? $item['tracking_code'] : '', 'Created through Steadfast bulk API.');
            if (is_wp_error($stored)) $failed[] = $invoice . ': ' . $stored->get_error_message(); else $success++;
        }
        foreach (array_keys($orders) as $invoice) if (!isset($processed_invoices[$invoice])) $failed[] = $invoice . ': no item result returned by Steadfast';
        $summary = 'Bulk booking complete. Successful: ' . $success . '; failed/not confirmed: ' . count($failed) . '; skipped: ' . count($skipped) . '.';
        if ($failed) $summary .= ' Failed: ' . implode(' | ', array_slice($failed,0,8));
        if ($skipped) $summary .= ' Skipped: ' . implode(' | ', array_slice($skipped,0,8));
        $this->steadfast_notice_redirect($success ? 'success' : 'error', $summary, 'dashboard');
    }
    public function steadfast_return_request() {
        if (!current_user_can('manage_woocommerce')) wp_die('Unauthorized', 403);
        $id = isset($_POST['parcel_id']) ? absint($_POST['parcel_id']) : 0;
        check_admin_referer('mnbs_steadfast_return_' . $id);
        global $wpdb; $parcel = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->table} WHERE id=%d AND provider='steadfast'", $id));
        if (!$parcel || !$parcel->consignment_id) $this->steadfast_notice_redirect('error', 'A Steadfast consignment ID is required for a return request.', 'dashboard');
        if (in_array($parcel->status, array('delivered','returned','cancelled'), true)) $this->steadfast_notice_redirect('error', 'Return request is unavailable for this parcel status.', 'dashboard');
        if (strpos((string)$parcel->notes, 'Return request submitted to Steadfast.') !== false) $this->steadfast_notice_redirect('error', 'A Steadfast return request has already been recorded for this parcel.', 'dashboard');
        $reason = isset($_POST['reason']) ? sanitize_textarea_field(wp_unslash($_POST['reason'])) : '';
        $payload = array('consignment_id'=>$parcel->consignment_id); if ($reason !== '') $payload['reason'] = substr($reason,0,500);
        $result = $this->steadfast_request('create_return_request', 'POST', $payload);
        if (is_wp_error($result)) $this->steadfast_notice_redirect('error', $result->get_error_message(), 'dashboard');
        $request_id = isset($result['id']) ? sanitize_text_field((string)$result['id']) : '';
        $note = trim((string)$parcel->notes . "\nReturn request submitted to Steadfast. Request ID: " . ($request_id ?: 'accepted') . ($reason ? '; Reason: ' . $reason : ''));
        $wpdb->update($this->table, array('notes'=>$note,'updated_at'=>current_time('mysql',true)), array('id'=>$id), array('%s','%s'), array('%d'));
        if ($parcel->order_id && function_exists('wc_get_order')) { $order=wc_get_order($parcel->order_id); if ($order) { $order->add_order_note('Steadfast return request submitted. Request ID: ' . ($request_id ?: 'accepted')); $order->save(); } }
        $this->steadfast_notice_redirect('success', 'Steadfast return request submitted. Request ID: ' . ($request_id ?: 'accepted'), 'dashboard');
    }
    private function sync_steadfast_parcel_record($parcel) {
        if (!$parcel || !$parcel->consignment_id) return new WP_Error('mnbs_steadfast_missing_consignment', 'Consignment ID is missing.');
        $result = $this->steadfast_request('status_with_return_status_by_cid/' . rawurlencode($parcel->consignment_id), 'GET');
        if (is_wp_error($result)) return $result;
        $delivery = isset($result['delivery_status']) ? $result['delivery_status'] : '';
        $return = isset($result['return_status']) ? $result['return_status'] : '';
        if (is_array($delivery)) $delivery = ''; if (is_array($return)) $return = '';
        $new_status = $this->steadfast_map_status($delivery, $return);
        global $wpdb;
        $updated = $wpdb->update($this->table, array('status'=>$new_status,'updated_at'=>current_time('mysql',true)), array('id'=>(int)$parcel->id), array('%s','%s'), array('%d'));
        if (false === $updated) return new WP_Error('mnbs_steadfast_db_update', 'Could not update the local parcel status.');
        if ($new_status !== $parcel->status) do_action('mnbs_courier_parcel_status_changed', (int)$parcel->id, $parcel->status, $new_status, $parcel);
        return $new_status;
    }
    public function steadfast_sync_parcel() {
        if (!current_user_can('manage_woocommerce')) wp_die('Unauthorized', 403);
        $id = isset($_POST['parcel_id']) ? absint($_POST['parcel_id']) : 0; check_admin_referer('mnbs_steadfast_sync_' . $id);
        global $wpdb; $parcel = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->table} WHERE id=%d AND provider='steadfast'", $id));
        $result = $this->sync_steadfast_parcel_record($parcel);
        if (is_wp_error($result)) $this->steadfast_notice_redirect('error', $result->get_error_message(), 'dashboard');
        $this->steadfast_notice_redirect('success', 'Steadfast status synced: ' . ucwords(str_replace('_',' ',$result)) . '.', 'dashboard');
    }
    public function add_sync_schedule($schedules) {
        if (!isset($schedules['mnbs_15_minutes'])) $schedules['mnbs_15_minutes'] = array('interval'=>15 * MINUTE_IN_SECONDS, 'display'=>'Every 15 Minutes (MN Business Suite)');
        return $schedules;
    }
    public function schedule_steadfast_sync() {
        $saved = get_option('mnbs_courier_credentials', array());
        $enabled = !empty($saved['steadfast']['enabled']) && !empty($saved['steadfast']['api_key']) && !empty($saved['steadfast']['api_secret']);
        if ($enabled && !wp_next_scheduled('mnbs_steadfast_scheduled_sync')) wp_schedule_event(time() + 120, 'mnbs_15_minutes', 'mnbs_steadfast_scheduled_sync');
        if (!$enabled) { $timestamp = wp_next_scheduled('mnbs_steadfast_scheduled_sync'); if ($timestamp) wp_unschedule_event($timestamp, 'mnbs_steadfast_scheduled_sync'); }
    }
    public function run_scheduled_steadfast_sync() {
        $saved = get_option('mnbs_courier_credentials', array());
        if (empty($saved['steadfast']['enabled']) || empty($saved['steadfast']['api_key']) || empty($saved['steadfast']['api_secret'])) return;
        global $wpdb;
        $rows = $wpdb->get_results("SELECT * FROM {$this->table} WHERE provider='steadfast' AND consignment_id<>'' AND status IN ('pending','booked','picked_up','in_transit') ORDER BY updated_at ASC LIMIT 30");
        foreach ($rows as $parcel) {
            $result = $this->sync_steadfast_parcel_record($parcel);
            if (is_wp_error($result)) error_log('[MN Business Suite] Steadfast status sync failed for parcel #' . (int)$parcel->id . ': ' . $result->get_error_message());
        }
    }
    public function save_parcel() {
        if (!current_user_can('manage_woocommerce')) wp_die('Unauthorized',403); check_admin_referer('mnbs_courier_save_parcel');
        global $wpdb; $provider = isset($_POST['provider']) ? sanitize_key(wp_unslash($_POST['provider'])) : '';
        if (!isset($this->providers[$provider])) wp_die('Invalid courier provider.');
        $order_id = isset($_POST['order_id']) ? absint($_POST['order_id']) : 0; $order = $order_id && function_exists('wc_get_order') ? wc_get_order($order_id) : false;
        $name = isset($_POST['recipient_name']) ? sanitize_text_field(wp_unslash($_POST['recipient_name'])) : ($order ? $order->get_formatted_billing_full_name() : '');
        $phone = isset($_POST['recipient_phone']) ? sanitize_text_field(wp_unslash($_POST['recipient_phone'])) : ($order ? $order->get_billing_phone() : '');
        $address = isset($_POST['recipient_address']) ? sanitize_textarea_field(wp_unslash($_POST['recipient_address'])) : ($order ? $order->get_formatted_billing_address() : '');
        $tracking = isset($_POST['tracking_id']) ? sanitize_text_field(wp_unslash($_POST['tracking_id'])) : '';
        $consignment = isset($_POST['consignment_id']) ? sanitize_text_field(wp_unslash($_POST['consignment_id'])) : '';
        $charge = isset($_POST['courier_charge']) ? max(0,(float)wp_unslash($_POST['courier_charge'])) : 0;
        $status = isset($_POST['status']) ? sanitize_key(wp_unslash($_POST['status'])) : 'pending';
        $allowed = array('pending','booked','picked_up','in_transit','delivered','returned','cancelled','failed'); if (!in_array($status,$allowed,true)) $status='pending';
        if (!$name || !$phone || !$address) wp_die(esc_html($this->t('প্রাপকের নাম, ফোন ও ঠিকানা প্রয়োজন।','Recipient name, phone and address are required.')));
        if ($order_id && !$order) wp_die(esc_html($this->t('WooCommerce অর্ডারটি পাওয়া যায়নি।','The WooCommerce order could not be found.')));
        if ($order_id) {
            $duplicate = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$this->table} WHERE order_id=%d AND provider=%s LIMIT 1", $order_id, $provider));
            if ($duplicate) wp_die(esc_html(sprintf($this->t('এই অর্ডারের জন্য %1$s পার্সেল রেকর্ড আগে থেকেই আছে (#%2$d)।','A parcel record for this order and %1$s already exists (#%2$d).'), $this->providers[$provider], (int)$duplicate)));
        }
        $inserted = $wpdb->insert($this->table,array('order_id'=>$order_id,'provider'=>$provider,'tracking_id'=>$tracking,'consignment_id'=>$consignment,'courier_charge'=>$charge,'status'=>$status,'recipient_name'=>$name,'recipient_phone'=>$phone,'recipient_address'=>$address,'notes'=>isset($_POST['notes'])?sanitize_textarea_field(wp_unslash($_POST['notes'])):'','created_at'=>current_time('mysql',true),'updated_at'=>current_time('mysql',true)),array('%d','%s','%s','%s','%f','%s','%s','%s','%s','%s','%s','%s'));
        if (false === $inserted) wp_die(esc_html($this->t('পার্সেল রেকর্ড সংরক্ষণ করা যায়নি।','The parcel record could not be saved.')));
        if ($order && $wpdb->insert_id) { $order->update_meta_data('_mnbs_courier_parcel_id',(int)$wpdb->insert_id); $order->add_order_note(sprintf('Courier parcel record created: %s. Tracking: %s', $this->providers[$provider], $tracking ?: 'not assigned')); $order->save(); }
        wp_safe_redirect($this->url(array('saved_parcel'=>'1'))); exit;
    }
    public function update_parcel() {
        if (!current_user_can('manage_woocommerce')) wp_die('Unauthorized',403); $id=isset($_POST['parcel_id'])?absint($_POST['parcel_id']):0; check_admin_referer('mnbs_courier_update_'.$id);
        global $wpdb; $status=isset($_POST['status'])?sanitize_key(wp_unslash($_POST['status'])):'pending'; $allowed=array('pending','booked','picked_up','in_transit','delivered','returned','cancelled','failed'); if(!in_array($status,$allowed,true)) $status='pending';
        $old_parcel=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->table} WHERE id=%d",$id));
        if (!$old_parcel) wp_die(esc_html($this->t('পার্সেল রেকর্ড পাওয়া যায়নি।','Parcel record not found.')));
        $tracking = isset($_POST['tracking_id']) ? sanitize_text_field(wp_unslash($_POST['tracking_id'])) : $old_parcel->tracking_id;
        $consignment = isset($_POST['consignment_id']) ? sanitize_text_field(wp_unslash($_POST['consignment_id'])) : $old_parcel->consignment_id;
        $charge = isset($_POST['courier_charge']) ? max(0,(float)wp_unslash($_POST['courier_charge'])) : (float)$old_parcel->courier_charge;
        $updated = $wpdb->update($this->table,array('status'=>$status,'tracking_id'=>$tracking,'consignment_id'=>$consignment,'courier_charge'=>$charge,'updated_at'=>current_time('mysql',true)),array('id'=>$id),array('%s','%s','%s','%f','%s'),array('%d'));
        if (false === $updated) wp_die(esc_html($this->t('পার্সেল আপডেট করা যায়নি।','The parcel could not be updated.')));
        if ($old_parcel->status !== $status) { $old_parcel->tracking_id=$tracking; do_action('mnbs_courier_parcel_status_changed',$id,$old_parcel->status,$status,$old_parcel); }
        wp_safe_redirect($this->url(array('updated'=>'1'))); exit;
    }
    private function stat($label,$value,$icon) { echo '<div class="mnbs-card"><span class="dashicons '.esc_attr($icon).'"></span><div><div class="mnbs-label">'.esc_html($label).'</div><strong>'.esc_html($value).'</strong></div></div>'; }
    public function render_page() {
        if (!current_user_can('manage_woocommerce')) return; global $wpdb; $bn=$this->lang()==='bn'; $tab=isset($_GET['tab'])?sanitize_key(wp_unslash($_GET['tab'])):'dashboard';
        $rows=$wpdb->get_results("SELECT * FROM {$this->table} ORDER BY id DESC LIMIT 100"); $counts=array('all'=>(int)$wpdb->get_var("SELECT COUNT(*) FROM {$this->table}"),'delivered'=>(int)$wpdb->get_var("SELECT COUNT(*) FROM {$this->table} WHERE status='delivered'"),'returned'=>(int)$wpdb->get_var("SELECT COUNT(*) FROM {$this->table} WHERE status='returned'"),'pending'=>(int)$wpdb->get_var("SELECT COUNT(*) FROM {$this->table} WHERE status IN ('pending','booked','picked_up','in_transit')"),'charges'=>(float)$wpdb->get_var("SELECT COALESCE(SUM(courier_charge),0) FROM {$this->table}") );
        echo '<div class="wrap mnbs-wrap mnbs-courier-wrap"><h1>'.esc_html($bn?'কুরিয়ার অটোমেশন':'Courier Automation').'</h1><p class="mnbs-subtitle">'.esc_html($bn?'এক জায়গা থেকে কুরিয়ার পার্সেল, ট্র্যাকিং ও রিপোর্ট পরিচালনা করুন।':'Manage courier parcels, tracking and reports from one place.').'</p>';
        if(isset($_GET['saved'])) echo '<div class="notice notice-success is-dismissible"><p>'.esc_html($bn?'কুরিয়ার সেটিংস সংরক্ষিত হয়েছে।':'Courier settings saved.').'</p></div>';
        if(isset($_GET['saved_parcel'])) echo '<div class="notice notice-success is-dismissible"><p>'.esc_html($bn?'পার্সেল রেকর্ড তৈরি হয়েছে।':'Parcel record created.').'</p></div>';
        if(isset($_GET['updated'])) echo '<div class="notice notice-success is-dismissible"><p>'.esc_html($bn?'পার্সেল আপডেট হয়েছে।':'Parcel updated.').'</p></div>';
        $api_notice = get_transient('mnbs_steadfast_notice_' . get_current_user_id()); if ($api_notice) { delete_transient('mnbs_steadfast_notice_' . get_current_user_id()); echo '<div class="notice '.($api_notice['key']==='error'?'notice-error':'notice-success').' is-dismissible"><p>'.esc_html($api_notice['message']).'</p></div>'; }
        echo '<nav class="mnbs-courier-tabs">'; foreach(array('dashboard'=>$bn?'কুরিয়ার ড্যাশবোর্ড':'Courier Dashboard','book'=>$bn?'পার্সেল রেকর্ড':'Parcel Record','settings'=>$bn?'ইন্টিগ্রেশন সেটিংস':'Integration Settings','reports'=>$bn?'রিপোর্ট':'Reports') as $k=>$label) echo '<a class="'.($tab===$k?'active':'').'" href="'.esc_url($this->url(array('tab'=>$k))).'">'.esc_html($label).'</a>'; echo '</nav>';
        if($tab==='settings') { $this->render_settings(); }
        elseif($tab==='book') { $this->render_booking_form(); }
        elseif($tab==='reports') { $this->render_reports($counts); }
        else { $this->render_dashboard($counts,$rows); }
        echo '</div>';
    }
    private function render_dashboard($counts,$rows) {
        $bn=$this->lang()==='bn'; echo '<div class="mnbs-grid mnbs-courier-kpis">';
        $this->stat($bn?'মোট পার্সেল':'Total Parcels',number_format_i18n($counts['all']),'dashicons-archive'); $this->stat($bn?'ডেলিভারড':'Delivered',number_format_i18n($counts['delivered']),'dashicons-yes-alt'); $this->stat($bn?'রিটার্ন':'Returned',number_format_i18n($counts['returned']),'dashicons-undo'); $this->stat($bn?'চলমান / অপেক্ষমাণ':'In Transit / Pending',number_format_i18n($counts['pending']),'dashicons-clock'); echo '</div>';
        echo '<div class="mnbs-panel"><div class="mnbs-courier-panel-head"><h2>'.esc_html($bn?'Courier Services':'Courier Services').'</h2><a class="button button-primary" href="'.esc_url($this->url(array('tab'=>'book'))).'">'.esc_html($bn?'পার্সেল রেকর্ড তৈরি':'Create Parcel Record').'</a></div><div class="mnbs-courier-provider-grid">';
        $creds=get_option('mnbs_courier_credentials',array()); $sf_connection=get_option('mnbs_steadfast_connection',array()); foreach($this->providers as $key=>$label) { $enabled=!empty($creds[$key]['enabled']); $verified=($key==='steadfast' && !empty($sf_connection['connected'])); $state=$verified?($bn?'API যাচাইকৃত':'API Verified'):($enabled?($bn?'Credentials সংরক্ষিত':'Credentials Saved'):($bn?'সংযুক্ত নয়':'Not Configured')); echo '<div class="mnbs-courier-provider"><strong>'.esc_html($label).'</strong><span class="mnbs-provider-state '.(($enabled||$verified)?'is-configured':''). '"><i></i>'.esc_html($state).'</span></div>'; } echo '</div><p class="description">'.esc_html($bn?'Steadfast-এর Live Booking চালাতে আগে Integration Settings থেকে credentials সংরক্ষণ ও Connection Test সফল করুন। অন্য Courier-গুলো adapter verification না হওয়া পর্যন্ত live booking করবে না।':'For Steadfast live booking, save credentials and pass the Connection Test in Integration Settings. Other couriers remain disabled until their adapters are verified.').'</p></div>';
        echo '<div class="mnbs-panel"><h2>'.esc_html($bn?'সাম্প্রতিক পার্সেল':'Recent Parcels').'</h2><div class="mnbs-courier-table-wrap"><table class="widefat striped"><thead><tr><th>ID</th><th>'.esc_html($bn?'অর্ডার':'Order').'</th><th>'.esc_html($bn?'কুরিয়ার':'Courier').'</th><th>'.esc_html($bn?'কাস্টমার':'Recipient').'</th><th>Tracking ID</th><th>'.esc_html($bn?'চার্জ':'Charge').'</th><th>'.esc_html($bn?'স্ট্যাটাস':'Status').'</th><th>'.esc_html($bn?'আপডেট':'Update').'</th></tr></thead><tbody>';
        if(!$rows) echo '<tr><td colspan="8">'.esc_html($bn?'এখনো কোনো পার্সেল রেকর্ড নেই।':'No parcel records yet.').'</td></tr>';
        foreach($rows as $r) { $label=isset($this->providers[$r->provider])?$this->providers[$r->provider]:$r->provider; echo '<tr><td>#'.(int)$r->id.'</td><td>'.($r->order_id?'<a href="'.esc_url(admin_url('post.php?post='.(int)$r->order_id.'&action=edit')).'">#'.(int)$r->order_id.'</a>':'—').'</td><td>'.esc_html($label).'</td><td>'.esc_html($r->recipient_name).'<small class="mnbs-courier-muted">'.esc_html($r->recipient_phone).'</small></td><td>'.esc_html($r->tracking_id?:'—').'</td><td>'.esc_html(wc_price((float)$r->courier_charge)).'</td><td><span class="mnbs-courier-status">'.esc_html(ucwords(str_replace('_',' ',$r->status))).'</span></td><td><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">'.wp_nonce_field('mnbs_courier_update_'.$r->id,'_wpnonce',true,false).'<input type="hidden" name="action" value="mnbs_courier_update_parcel"><input type="hidden" name="parcel_id" value="'.(int)$r->id.'"><input type="text" name="tracking_id" value="'.esc_attr($r->tracking_id).'" placeholder="Tracking ID" class="small-text"><select name="status">'; foreach(array('pending','booked','picked_up','in_transit','delivered','returned','cancelled','failed') as $s) echo '<option value="'.esc_attr($s).'" '.selected($r->status,$s,false).'>'.esc_html(ucwords(str_replace('_',' ',$s))).'</option>'; echo '</select><input type="hidden" name="courier_charge" value="'.esc_attr($r->courier_charge).'"><button class="button button-small">'.esc_html($bn?'Save':'Save').'</button></form>'; if ($r->provider==='steadfast' && $r->consignment_id) { echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="display:inline-block;margin-top:5px">'.wp_nonce_field('mnbs_steadfast_sync_'.$r->id,'_wpnonce',true,false).'<input type="hidden" name="action" value="mnbs_steadfast_sync_parcel"><input type="hidden" name="parcel_id" value="'.(int)$r->id.'"><button class="button button-small">'.esc_html($bn?'Steadfast Sync':'Sync Status').'</button></form>'; if (!in_array($r->status,array('delivered','returned','cancelled'),true)) echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="display:inline-block;margin-top:5px" onsubmit="return confirm(\''.esc_js($bn?'Steadfast-এ Return Request পাঠাবেন?':'Submit a return request to Steadfast?'). '\');">'.wp_nonce_field('mnbs_steadfast_return_'.$r->id,'_wpnonce',true,false).'<input type="hidden" name="action" value="mnbs_steadfast_return_request"><input type="hidden" name="parcel_id" value="'.(int)$r->id.'"><input type="text" name="reason" placeholder="'.esc_attr($bn?'Return-এর কারণ':'Return reason').'" class="small-text"><button class="button button-small">'.esc_html($bn?'Return Request':'Request Return').'</button></form>'; } echo '</td></tr>'; }
        echo '</tbody></table></div></div>';
    }
    private function render_booking_form() {
        $bn=$this->lang()==='bn'; echo '<div class="mnbs-panel"><h2>Steadfast Live Parcel Booking</h2><p class="description">'.esc_html($bn?'WooCommerce Order ID দিলে অর্ডারের Billing তথ্য Steadfast-এ পাঠানো হবে। বুকিংয়ের আগে তথ্য যাচাই করুন।':'Enter a WooCommerce Order ID to submit its billing details to Steadfast. Review the order before booking; this creates a real courier consignment.').'</p><form method="post" action="'.esc_url(admin_url('admin-post.php')).'" onsubmit="return confirm(\''.esc_js($bn?'আপনি কি নিশ্চিতভাবে Steadfast-এ বাস্তব পার্সেল বুক করতে চান?':'Are you sure you want to create a live Steadfast parcel booking?'). '\');"><input type="hidden" name="_wpnonce" value="'.esc_attr(wp_create_nonce('mnbs_steadfast_book_order')).'"><input type="hidden" name="action" value="mnbs_steadfast_book_order"><label>'.esc_html($bn?'WooCommerce Order ID':'WooCommerce Order ID').'<input required type="number" min="1" name="order_id" placeholder="e.g. 3367"></label> <button class="button button-primary button-large">'.esc_html($bn?'Steadfast-এ Parcel Book করুন':'Book Parcel with Steadfast').'</button></form></div><div class="mnbs-panel"><h2>'.esc_html($bn?'Steadfast Bulk Parcel Booking':'Steadfast Bulk Parcel Booking').'</h2><p class="description">'.esc_html($bn?'কমা বা নতুন লাইন দিয়ে সর্বোচ্চ ৫০০টি WooCommerce Order ID দিন। আগে থেকেই Steadfast parcel record থাকা অর্ডার বাদ যাবে। প্রতিটি বুকিং বাস্তব courier consignment তৈরি করবে।':'Enter up to 500 WooCommerce Order IDs separated by commas or new lines. Orders that already have a Steadfast parcel record are skipped. Each successful item creates a real courier consignment.').'</p><form method="post" action="'.esc_url(admin_url('admin-post.php')).'" onsubmit="return confirm(\''.esc_js($bn?'আপনি কি নিশ্চিতভাবে তালিকাভুক্ত অর্ডারগুলো Steadfast-এ বুক করতে চান?':'Are you sure you want to submit these orders for live Steadfast booking?'). '\');"><input type="hidden" name="_wpnonce" value="'.esc_attr(wp_create_nonce('mnbs_steadfast_bulk_book_orders')).'"><input type="hidden" name="action" value="mnbs_steadfast_bulk_book_orders"><label>'.esc_html($bn?'WooCommerce Order IDs':'WooCommerce Order IDs').'<textarea required name="order_ids" rows="4" placeholder="3367, 3368, 3369"></textarea></label><p><button class="button button-primary button-large">'.esc_html($bn?'Bulk Parcel Book করুন':'Book Selected Parcels').'</button></p></form></div><div class="mnbs-panel"><h2>'.esc_html($bn?'নতুন পার্সেল রেকর্ড':'New Parcel Record').'</h2><p class="description">'.esc_html($bn?'এটি বর্তমানে স্থানীয় parcel record তৈরি করবে; courier-এ live booking পাঠাবে না।':'This currently creates a local parcel record; it does not submit a live booking to the courier.').'</p><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">'.wp_nonce_field('mnbs_courier_save_parcel','_wpnonce',true,false).'<input type="hidden" name="action" value="mnbs_courier_save_parcel"><div class="mnbs-courier-form-grid"><label>'.esc_html($bn?'WooCommerce Order ID':'WooCommerce Order ID').'<input type="number" min="0" name="order_id" value="" placeholder="e.g. 3367"></label><label>'.esc_html($bn?'Courier':'Courier').'<select name="provider">'; foreach($this->providers as $k=>$v) echo '<option value="'.esc_attr($k).'">'.esc_html($v).'</option>'; echo '</select></label><label>'.esc_html($bn?'প্রাপকের নাম':'Recipient Name').'<input required name="recipient_name"></label><label>'.esc_html($bn?'ফোন':'Phone').'<input required name="recipient_phone"></label><label class="wide">'.esc_html($bn?'ঠিকানা':'Address').'<textarea required name="recipient_address" rows="2"></textarea></label><label>Tracking ID<input name="tracking_id"></label><label>Consignment ID<input name="consignment_id"></label><label>'.esc_html($bn?'Courier Charge':'Courier Charge').'<input type="number" step="0.01" min="0" name="courier_charge" value="0"></label><label>'.esc_html($bn?'স্ট্যাটাস':'Status').'<select name="status"><option value="pending">Pending</option><option value="booked">Booked</option><option value="in_transit">In Transit</option><option value="delivered">Delivered</option><option value="returned">Returned</option></select></label><label class="wide">'.esc_html($bn?'নোট':'Notes').'<textarea name="notes" rows="2"></textarea></label></div><p><button class="button button-primary button-large">'.esc_html($bn?'পার্সেল রেকর্ড সংরক্ষণ':'Save Parcel Record').'</button></p></form></div>';
    }
    private function render_settings() {
        $bn = $this->lang() === 'bn';
        $saved = get_option('mnbs_courier_credentials', array());
        $field_map = array(
            'steadfast' => array('api_key'=>'API Key','api_secret'=>'Secret Key'),
            'pathao' => array('client_id'=>'Client ID','client_secret'=>'Client Secret','username'=>'Merchant Username','password'=>'Merchant Password','environment'=>'Environment (sandbox/production)'),
            'redx' => array('api_secret'=>'API Access Token','pickup_store_id'=>'Pickup Store ID','environment'=>'Environment (sandbox/production)'),
            'paperfly' => array('username'=>'Merchant Username','password'=>'Merchant Password','api_key'=>'Paperfly Key'),
            'ecourier' => array('merchant_id'=>'Merchant/Store ID','username'=>'API Username','password'=>'API Password','api_key'=>'API Key','api_secret'=>'API Secret'),
            'carrybee' => array('client_id'=>'Client ID','client_secret'=>'Client Secret','client_context'=>'Client Context','pickup_store_id'=>'Pickup Store / Store ID','environment'=>'Environment (sandbox/production)')
        );
        echo '<div class="mnbs-panel"><h2>'.esc_html($bn?'Courier Merchant API Credentials':'Courier Merchant API Credentials').'</h2><p class="description">'.esc_html($bn?'প্রতিটি Courier-এর নিজস্ব Merchant Panel থেকে credentials সংগ্রহ করে সংশ্লিষ্ট ঘরে দিন। Secret ও password server-side encrypted অবস্থায় সংরক্ষিত হয়। Credentials save হলেই API connected হয় না।':'Enter credentials obtained from each courier merchant panel. Secrets and passwords are encrypted server-side at rest. Saving credentials does not mean the API is connected.').'</p>';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">'.wp_nonce_field('mnbs_courier_save_settings','_wpnonce',true,false).'<input type="hidden" name="action" value="mnbs_courier_save_settings">';
        foreach ($this->providers as $key=>$label) {
            $c = isset($saved[$key]) && is_array($saved[$key]) ? $saved[$key] : array();
            echo '<div class="mnbs-courier-credential"><div><h3>'.esc_html($label).'</h3><label><input type="checkbox" name="provider['.esc_attr($key).'][enabled]" value="1" '.checked(!empty($c['enabled']),true,false).'> '.esc_html($bn?'এই Courier-এর credentials সক্রিয় রাখুন':'Enable this courier configuration').'</label>';
            $ready = !empty($c['enabled']);
            echo '<p class="description"><strong>'.esc_html($ready ? ($bn?'Credentials সংরক্ষিত':'Credentials saved') : ($bn?'সেটআপ করা হয়নি':'Not configured')).'</strong></p></div><div class="mnbs-courier-fields">';
            foreach ($field_map[$key] as $field=>$label_text) {
                $is_env = ($field === 'environment');
                $is_secret = in_array($field, array('api_key','api_secret','username','password','client_id','client_secret','client_context'), true);
                $stored = !empty($c[$field]);
                $type = $is_secret ? 'password' : 'text';
                $placeholder = $stored ? 'Saved — enter to replace' : $label_text;
                echo '<label>'.esc_html($label_text);
                if ($is_env) {
                    $current = isset($c[$field]) ? $c[$field] : 'production';
                    echo '<select name="provider['.esc_attr($key).'][environment]"><option value="sandbox" '.selected($current,'sandbox',false).'>Sandbox</option><option value="production" '.selected($current,'production',false).'>Production</option></select>';
                } else {
                    echo '<input name="provider['.esc_attr($key).']['.esc_attr($field).']" type="'.esc_attr($type).'" value="" placeholder="'.esc_attr($placeholder).'" autocomplete="new-password">';
                }
                echo '</label>';
            }
            echo '</div><p class="description">'.esc_html($bn?'প্রতিটি Courier-এর API endpoint ও authentication আলাদা। Live booking চালুর আগে provider adapter যাচাই প্রয়োজন।':'Each courier has a different API endpoint and authentication contract. Its provider adapter must be verified before live booking is enabled.').'</p></div>';
        }
        echo '<p><button class="button button-primary button-large">'.esc_html($bn?'সব Courier Credentials সংরক্ষণ':'Save All Courier Credentials').'</button></p></form></div>';

        echo '<div class="mnbs-panel"><h2>Steadfast API Connection</h2><p class="description">'.esc_html($bn?'Steadfast API Key ও Secret Key সংরক্ষণের পর merchant balance endpoint দিয়ে সংযোগ পরীক্ষা করুন।':'Verify Steadfast authentication using the merchant balance endpoint after saving its API Key and Secret Key.').'</p><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">'.wp_nonce_field('mnbs_steadfast_test_connection','_wpnonce',true,false).'<input type="hidden" name="action" value="mnbs_steadfast_test_connection"><button class="button button-secondary">Test Steadfast Connection</button></form>';
        $connection = get_option('mnbs_steadfast_connection', array());
        if (!empty($connection['connected'])) { echo '<p><strong style="color:#008a20">'.esc_html($bn?'Steadfast সংযোগ যাচাই হয়েছে':'Steadfast connection verified').'</strong> <span class="description">'.esc_html(isset($connection['tested_at'])?$connection['tested_at']:'').'</span></p>'; if (isset($connection['balance']) && is_numeric($connection['balance'])) echo '<p><strong>'.esc_html($bn?'বর্তমান ব্যালেন্স':'Current balance').':</strong> '.esc_html(function_exists('wc_price') ? wp_strip_all_tags(wc_price((float)$connection['balance'])) : 'BDT ' . number_format((float)$connection['balance'],2)).'</p>'; }
        echo '</div><div class="mnbs-panel"><h2>'.esc_html($bn?'Provider Adapter Readiness':'Provider Adapter Readiness').'</h2><table class="widefat striped"><thead><tr><th>Courier</th><th>'.esc_html($bn?'অবস্থা':'Status').'</th><th>'.esc_html($bn?'Live Operations':'Live Operations').'</th></tr></thead><tbody>';
        $states = array(
            'steadfast'=>array('Verified adapter','Single booking, balance test, status sync'),
            'pathao'=>array('Credentials fields only; adapter not implemented','No live API actions'),
            'redx'=>array('Credentials fields only; adapter not implemented','No live API actions'),
            'paperfly'=>array('Credentials fields only; adapter not implemented','No live API actions'),
            'ecourier'=>array('Credentials fields only; adapter not implemented','No live API actions'),
            'carrybee'=>array('Credentials fields only; adapter not implemented','No live API actions')
        );
        foreach ($this->providers as $key=>$label) {
            echo '<tr><td>'.esc_html($label).'</td><td>'.esc_html($states[$key][0]).'</td><td>'.esc_html($states[$key][1]).'</td></tr>';
        }
        echo '</tbody></table><p class="description">'.esc_html($bn?'শুধু যাচাইকৃত adapter-এর live operation চালু থাকবে। অন্য provider-এর merchant documentation ও test credentials দিয়ে integration পরীক্ষা করার পর সক্রিয় করা হবে।':'Only verified adapters can perform live operations. Other providers will be enabled after their merchant documentation and test credentials are used to validate the integration.').'</p></div>';
    }
    private function render_reports($counts) { $bn=$this->lang()==='bn'; echo '<div class="mnbs-grid mnbs-courier-kpis">'; $this->stat($bn?'মোট Courier Charge':'Total Courier Charge',function_exists('wc_price')?wp_strip_all_tags(wc_price($counts['charges'])):number_format_i18n($counts['charges'],2),'dashicons-money-alt'); $this->stat($bn?'ডেলিভারি রিপোর্ট':'Delivery Report',number_format_i18n($counts['delivered']),'dashicons-chart-line'); $this->stat($bn?'রিটার্ন রিপোর্ট':'Return Report',number_format_i18n($counts['returned']),'dashicons-undo'); echo '</div><div class="mnbs-panel"><h2>'.esc_html($bn?'Courier-wise Analytics':'Courier-wise Analytics').'</h2><table class="widefat striped"><thead><tr><th>Courier</th><th>Total Parcels</th><th>Delivered</th><th>Returned</th><th>Delivery Rate</th></tr></thead><tbody>'; global $wpdb; foreach($this->providers as $key=>$name) { $total=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$this->table} WHERE provider=%s",$key)); $del=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$this->table} WHERE provider=%s AND status='delivered'",$key)); $ret=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$this->table} WHERE provider=%s AND status='returned'",$key)); $rate=$total?round($del/$total*100,1):0; echo '<tr><td>'.esc_html($name).'</td><td>'.$total.'</td><td>'.$del.'</td><td>'.$ret.'</td><td>'.$rate.'%</td></tr>'; } echo '</tbody></table><p class="description">'.esc_html($bn?'এই রিপোর্ট স্থানীয়ভাবে সংরক্ষিত Parcel Record-এর ওপর ভিত্তি করে। Courier API sync যুক্ত হলে live courier data-ও অন্তর্ভুক্ত হবে।':'These reports are based on locally stored parcel records. Live courier data will be included after provider API sync is implemented.').'</p></div>'; }
}
