<?php
if (!defined('ABSPATH')) exit;

/**
 * Customer CRM. Read-only order analytics plus CRM notes, communications and blacklist.
 * Order and financial records are never modified by this class.
 */
class MNBS_CRM {
    private static $instance = null;
    private $order_scan_limit = 1000;

    public static function instance() {
        if (null === self::$instance) self::$instance = new self();
        return self::$instance;
    }

    private function __construct() {
        add_action('admin_menu', array($this, 'menu'));
        add_action('admin_post_mnbs_crm_save_note', array($this, 'save_note'));
        add_action('admin_post_mnbs_crm_blacklist', array($this, 'toggle_blacklist'));
        add_action('admin_post_mnbs_crm_add_communication', array($this, 'add_communication'));
        add_action('admin_post_mnbs_crm_export', array($this, 'export_csv'));
    }

    public function menu() {
        add_submenu_page('mnbs-dashboard', 'Customer CRM', 'Customer CRM', 'manage_woocommerce', 'mnbs-crm', array($this, 'render'));
    }

    private function key($email) { return hash('sha256', strtolower(trim((string) $email))); }
    private function note_key($email) { return 'mnbs_crm_note_' . $this->key($email); }
    private function blocked_key($email) { return 'mnbs_crm_blacklist_' . $this->key($email); }
    private function communication_key($email) { return 'mnbs_crm_communication_' . $this->key($email); }

    private function customer_rows($search = '', $segment_filter = '') {
        if (!function_exists('wc_get_orders')) return array();
        $orders = wc_get_orders(array(
            'limit' => $this->order_scan_limit,
            'orderby' => 'date',
            'order' => 'DESC',
            'return' => 'objects',
        ));
        $rows = array();
        foreach ($orders as $order) {
            $email = strtolower(trim((string) $order->get_billing_email()));
            if (!$email || !is_email($email)) continue;
            $name = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
            $phone = (string) $order->get_billing_phone();
            if ($search !== '' && stripos($email, $search) === false && stripos($name, $search) === false && stripos($phone, $search) === false) continue;
            $created = $order->get_date_created();
            if (!isset($rows[$email])) {
                $rows[$email] = array(
                    'email' => $email, 'name' => $name, 'phone' => $phone,
                    'orders' => 0, 'returned' => 0, 'paid_orders' => 0,
                    'total' => 0.0, 'last' => $created ? $created->date_i18n('Y-m-d') : '',
                );
            }
            $rows[$email]['orders']++;
            if (in_array($order->get_status(), array('refunded', 'returned'), true)) $rows[$email]['returned']++;
            if (in_array($order->get_status(), array('processing', 'completed'), true)) {
                $rows[$email]['total'] += max(0, (float) $order->get_total() - (float) $order->get_total_refunded());
                $rows[$email]['paid_orders']++;
            }
        }
        foreach ($rows as $email => $row) {
            $rows[$email]['average_order_value'] = $row['paid_orders'] > 0 ? $row['total'] / $row['paid_orders'] : 0;
            $rows[$email]['segment'] = $this->segment($row);
            if ($segment_filter !== '' && $rows[$email]['segment'] !== $segment_filter) unset($rows[$email]);
        }
        uasort($rows, function ($a, $b) { return $b['total'] <=> $a['total']; });
        return $rows;
    }

    private function segment($row) {
        if (get_option($this->blocked_key($row['email']), false)) return 'Blacklisted';
        if ((int) $row['orders'] <= 1) return 'New Customer';
        if ((float) $row['total'] >= 20000 || (int) $row['orders'] >= 5) return 'VIP Customer';
        return 'Repeat Customer';
    }

    private function customer_orders($email, $limit = 100) {
        if (!function_exists('wc_get_orders')) return array();
        return wc_get_orders(array('billing_email' => $email, 'limit' => absint($limit), 'orderby' => 'date', 'order' => 'DESC'));
    }

    public function render() {
        if (!current_user_can('manage_woocommerce')) wp_die(esc_html__('You do not have permission.'));
        if (!function_exists('wc_get_orders')) {
            echo '<div class="wrap"><h1>Customer CRM</h1><p>WooCommerce is required.</p></div>';
            return;
        }
        $search = isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '';
        $segment_filter = isset($_GET['segment']) ? sanitize_text_field(wp_unslash($_GET['segment'])) : '';
        $allowed_segments = array('', 'New Customer', 'Repeat Customer', 'VIP Customer', 'Blacklisted');
        if (!in_array($segment_filter, $allowed_segments, true)) $segment_filter = '';
        $email = isset($_GET['customer']) ? sanitize_email(wp_unslash($_GET['customer'])) : '';
        $rows = $this->customer_rows($search, $segment_filter);

        echo '<div class="wrap mnbs-crm-wrap"><h1>Customer Management (CRM)</h1>';
        echo '<p>Customer relationship overview based on the latest ' . esc_html(number_format_i18n($this->order_scan_limit)) . ' WooCommerce orders. This is an operational CRM snapshot, not a complete accounting ledger.</p>';
        echo '<form method="get" class="mnbs-crm-filters"><input type="hidden" name="page" value="mnbs-crm">';
        echo '<input type="search" name="s" value="' . esc_attr($search) . '" placeholder="Search name, phone or email" style="min-width:260px"> ';
        echo '<select name="segment"><option value="">All customer segments</option>';
        foreach (array_slice($allowed_segments, 1) as $segment) echo '<option value="' . esc_attr($segment) . '" ' . selected($segment_filter, $segment, false) . '>' . esc_html($segment) . '</option>';
        echo '</select> <button class="button">Apply Filters</button> <a class="button" href="' . esc_url(admin_url('admin.php?page=mnbs-crm')) . '">Reset</a> ';
        echo '<a class="button button-primary" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=mnbs_crm_export&s=' . rawurlencode($search) . '&segment=' . rawurlencode($segment_filter)), 'mnbs_crm_export')) . '">Export CSV</a></form>';

        if ($email && is_email($email)) {
            $profile_rows = $this->customer_rows('', '');
            $r = isset($profile_rows[$email]) ? $profile_rows[$email] : null;
            if ($r) {
                $orders = $this->customer_orders($email, 100);
                echo '<hr><h2>' . esc_html($r['name'] ?: $email) . '</h2><p><strong>Email:</strong> ' . esc_html($email) . ' &nbsp; <strong>Phone:</strong> ' . esc_html($r['phone']) . '</p>';
                echo '<div class="mnbs-crm-metrics">';
                $metrics = array('Total Orders' => $r['orders'], 'Returned Orders' => $r['returned'], 'Paid Orders' => $r['paid_orders'], 'Average Order Value' => wc_price($r['average_order_value']), 'Lifetime Purchase (scanned orders)' => wc_price($r['total']), 'Last Order' => $r['last']);
                foreach ($metrics as $label => $value) echo '<div class="mnbs-crm-metric"><span>' . esc_html($label) . '</span><strong>' . (is_numeric($value) ? esc_html($value) : wp_kses_post($value)) . '</strong></div>';
                echo '</div><p><strong>Segment:</strong> ' . esc_html($r['segment']) . '</p>';

                echo '<h3>Customer Notes</h3><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
                wp_nonce_field('mnbs_crm_note_' . $this->key($email));
                echo '<input type="hidden" name="action" value="mnbs_crm_save_note"><input type="hidden" name="email" value="' . esc_attr($email) . '"><textarea name="note" rows="3" style="width:100%;max-width:700px">' . esc_textarea(get_option($this->note_key($email), '')) . '</textarea><p><button class="button button-primary">Save Note</button></p></form>';

                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
                wp_nonce_field('mnbs_crm_blacklist_' . $this->key($email));
                echo '<input type="hidden" name="action" value="mnbs_crm_blacklist"><input type="hidden" name="email" value="' . esc_attr($email) . '"><button class="button">' . (get_option($this->blocked_key($email), false) ? 'Remove from CRM Blacklist' : 'Add to CRM Blacklist') . '</button></form>';

                echo '<h3>Add Communication Record</h3><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
                wp_nonce_field('mnbs_crm_communication_' . $this->key($email));
                echo '<input type="hidden" name="action" value="mnbs_crm_add_communication"><input type="hidden" name="email" value="' . esc_attr($email) . '"><p><select name="channel"><option value="phone">Phone</option><option value="sms">SMS</option><option value="whatsapp">WhatsApp</option><option value="email">Email</option><option value="other">Other</option></select> <select name="direction"><option value="outbound">Outgoing</option><option value="inbound">Incoming</option></select></p><textarea name="message" rows="3" required maxlength="2000" style="width:100%;max-width:700px" placeholder="Communication summary"></textarea><p><button class="button button-primary">Add Communication</button></p></form>';

                $communications = get_option($this->communication_key($email), array());
                if (!is_array($communications)) $communications = array();
                echo '<h3>Communication History</h3><table class="widefat striped"><thead><tr><th>Date</th><th>Channel</th><th>Direction</th><th>Record</th><th>Staff</th></tr></thead><tbody>';
                foreach (array_reverse($communications) as $entry) {
                    echo '<tr><td>' . esc_html($entry['date'] ?? '') . '</td><td>' . esc_html(ucfirst($entry['channel'] ?? '')) . '</td><td>' . esc_html(ucfirst($entry['direction'] ?? '')) . '</td><td>' . esc_html($entry['message'] ?? '') . '</td><td>' . esc_html($entry['staff'] ?? '') . '</td></tr>';
                }
                if (!$communications) echo '<tr><td colspan="5">No manual communication records yet.</td></tr>';
                echo '</tbody></table>';

                echo '<h3>Purchase History & WooCommerce Order Notes</h3><table class="widefat striped"><thead><tr><th>Order</th><th>Date</th><th>Status</th><th>Total</th><th>Order Notes</th></tr></thead><tbody>';
                foreach ($orders as $order) {
                    $notes = wc_get_order_notes(array('order_id' => $order->get_id(), 'limit' => 10));
                    $note_text = array();
                    foreach ($notes as $note) $note_text[] = $note->content;
                    echo '<tr><td><a href="' . esc_url($order->get_edit_order_url()) . '">#' . esc_html($order->get_id()) . '</a></td><td>' . esc_html($order->get_date_created() ? $order->get_date_created()->date_i18n('Y-m-d H:i') : '') . '</td><td>' . esc_html(wc_get_order_status_name($order->get_status())) . '</td><td>' . wp_kses_post($order->get_formatted_order_total()) . '</td><td>' . esc_html(implode(' | ', $note_text)) . '</td></tr>';
                }
                echo '</tbody></table>';
                echo '<p><a class="button" href="' . esc_url(add_query_arg(array('page' => 'mnbs-crm', 's' => $search, 'segment' => $segment_filter), admin_url('admin.php'))) . '">Back to Customer List</a></p>';
            } else {
                echo '<div class="notice notice-warning"><p>Customer not found in the latest ' . esc_html(number_format_i18n($this->order_scan_limit)) . ' orders.</p></div>';
            }
        }

        echo '<h2>Customer Directory</h2><table class="widefat striped"><thead><tr><th>Customer</th><th>Phone</th><th>Email</th><th>Total Orders</th><th>Returned</th><th>Avg. Order Value</th><th>Total Purchase</th><th>Segment</th><th>Last Order</th><th></th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $url = add_query_arg(array('page' => 'mnbs-crm', 'customer' => rawurlencode($r['email']), 's' => $search, 'segment' => $segment_filter), admin_url('admin.php'));
            echo '<tr><td>' . esc_html($r['name'] ?: '—') . '</td><td>' . esc_html($r['phone']) . '</td><td>' . esc_html($r['email']) . '</td><td>' . esc_html($r['orders']) . '</td><td>' . esc_html($r['returned']) . '</td><td>' . wp_kses_post(wc_price($r['average_order_value'])) . '</td><td>' . wp_kses_post(wc_price($r['total'])) . '</td><td>' . esc_html($r['segment']) . '</td><td>' . esc_html($r['last']) . '</td><td><a class="button button-small" href="' . esc_url($url) . '">View Profile</a></td></tr>';
        }
        if (!$rows) echo '<tr><td colspan="10">No customers found.</td></tr>';
        echo '</tbody></table></div>';
    }

    public function export_csv() {
        if (!current_user_can('manage_woocommerce')) wp_die('Unauthorized', 403);
        check_admin_referer('mnbs_crm_export');
        $search = isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '';
        $segment = isset($_GET['segment']) ? sanitize_text_field(wp_unslash($_GET['segment'])) : '';
        $allowed = array('', 'New Customer', 'Repeat Customer', 'VIP Customer', 'Blacklisted');
        if (!in_array($segment, $allowed, true)) $segment = '';
        $rows = $this->customer_rows($search, $segment);
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=mnbs-customer-crm-' . gmdate('Ymd-His') . '.csv');
        $out = fopen('php://output', 'w');
        // UTF-8 BOM for spreadsheet compatibility.
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, array('Name', 'Email', 'Phone', 'Orders', 'Returned Orders', 'Paid Orders', 'Average Order Value', 'Total Purchase', 'Segment', 'Last Order'));
        foreach ($rows as $row) {
            fputcsv($out, array($this->csv_safe($row['name']), $this->csv_safe($row['email']), $this->csv_safe($row['phone']), $row['orders'], $row['returned'], $row['paid_orders'], wc_format_decimal($row['average_order_value']), wc_format_decimal($row['total']), $row['segment'], $row['last']));
        }
        fclose($out);
        exit;
    }

    private function csv_safe($value) {
        $value = (string) $value;
        return preg_match('/^[\s]*[=+@\-]/u', $value) ? "'" . $value : $value;
    }

    public function save_note() {
        if (!current_user_can('manage_woocommerce')) wp_die('Unauthorized', 403);
        $email = sanitize_email(wp_unslash($_POST['email'] ?? ''));
        check_admin_referer('mnbs_crm_note_' . $this->key($email));
        if (is_email($email)) update_option($this->note_key($email), sanitize_textarea_field(wp_unslash($_POST['note'] ?? '')), false);
        wp_safe_redirect(add_query_arg(array('page' => 'mnbs-crm', 'customer' => $email), admin_url('admin.php')));
        exit;
    }

    public function add_communication() {
        if (!current_user_can('manage_woocommerce')) wp_die('Unauthorized', 403);
        $email = sanitize_email(wp_unslash($_POST['email'] ?? ''));
        check_admin_referer('mnbs_crm_communication_' . $this->key($email));
        if (is_email($email)) {
            $message = sanitize_textarea_field(wp_unslash($_POST['message'] ?? ''));
            $channel = sanitize_key(wp_unslash($_POST['channel'] ?? 'other'));
            $direction = sanitize_key(wp_unslash($_POST['direction'] ?? 'outbound'));
            if (!in_array($channel, array('phone', 'sms', 'whatsapp', 'email', 'other'), true)) $channel = 'other';
            if (!in_array($direction, array('inbound', 'outbound'), true)) $direction = 'outbound';
            if ($message !== '') {
                $items = get_option($this->communication_key($email), array());
                if (!is_array($items)) $items = array();
                $items[] = array('date' => current_time('mysql'), 'channel' => $channel, 'direction' => $direction, 'message' => $message, 'staff' => wp_get_current_user()->display_name);
                if (count($items) > 500) $items = array_slice($items, -500);
                update_option($this->communication_key($email), $items, false);
            }
        }
        wp_safe_redirect(add_query_arg(array('page' => 'mnbs-crm', 'customer' => $email), admin_url('admin.php')));
        exit;
    }

    public function toggle_blacklist() {
        if (!current_user_can('manage_woocommerce')) wp_die('Unauthorized', 403);
        $email = sanitize_email(wp_unslash($_POST['email'] ?? ''));
        check_admin_referer('mnbs_crm_blacklist_' . $this->key($email));
        if (is_email($email)) {
            if (get_option($this->blocked_key($email), false)) delete_option($this->blocked_key($email));
            else update_option($this->blocked_key($email), 1, false);
        }
        wp_safe_redirect(add_query_arg(array('page' => 'mnbs-crm', 'customer' => $email), admin_url('admin.php')));
        exit;
    }
}
