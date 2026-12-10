<?php
if (!defined('ABSPATH')) exit;

/** Central configuration and integration-status hub. Provider secrets remain in their owning modules. */
class MNBS_Settings_Hub {
    public static function instance() { static $i = null; if ($i === null) $i = new self(); return $i; }
    private function __construct() {
        add_action('admin_menu', array($this, 'menu'), 100);
        add_action('admin_post_mnbs_hub_save', array($this, 'save'));
    }
    public function menu() {
        add_submenu_page('mnbs-dashboard', 'Settings & Integrations', 'Settings & Integrations', 'manage_options', 'mnbs-integrations-hub', array($this, 'render'));
    }
    private function val($key, $default = '') { return get_option($key, $default); }

    public function save() {
        if (!current_user_can('manage_options')) wp_die(esc_html__('Unauthorized', 'mn-business-suite'), 403);
        check_admin_referer('mnbs_hub_save');

        $text_fields = array(
            'mnbs_business_name' => 'text',
            'mnbs_hub_business_email' => 'email',
            'mnbs_hub_business_phone' => 'text',
            'mnbs_hub_business_address' => 'textarea',
            'mnbs_hub_whatsapp' => 'url',
            'mnbs_hub_meta_app_id' => 'text',
            'mnbs_ads_meta_pixel' => 'text',
            'mnbs_ads_tiktok_pixel' => 'text',
            'mnbs_ads_google_tag' => 'text',
        );
        foreach ($text_fields as $key => $type) {
            if (!isset($_POST[$key])) continue;
            $raw = wp_unslash($_POST[$key]);
            if ($type === 'email') $value = sanitize_email($raw);
            elseif ($type === 'url') $value = esc_url_raw($raw);
            elseif ($type === 'textarea') $value = sanitize_textarea_field($raw);
            else $value = sanitize_text_field($raw);
            update_option($key, $value, false);
        }

        // Currency changes affect the entire WooCommerce storefront; only accept a known store currency.
        $currency = isset($_POST['mnbs_hub_currency']) ? strtoupper(sanitize_text_field(wp_unslash($_POST['mnbs_hub_currency']))) : '';
        if ($currency && preg_match('/^[A-Z]{3}$/', $currency) && function_exists('get_woocommerce_currencies')) {
            $known = get_woocommerce_currencies();
            if (isset($known[$currency])) update_option('woocommerce_currency', $currency);
        }

        $timezone = isset($_POST['mnbs_hub_timezone']) ? sanitize_text_field(wp_unslash($_POST['mnbs_hub_timezone'])) : '';
        if ($timezone === 'UTC' || ($timezone && in_array($timezone, timezone_identifiers_list(), true))) {
            update_option('timezone_string', $timezone);
        }

        foreach (array('mnbs_hub_checkout_consent', 'mnbs_hub_notify_order', 'mnbs_hub_notify_low_stock', 'mnbs_hub_notify_refund') as $key) {
            update_option($key, isset($_POST[$key]) ? 1 : 0, false);
        }
        $profit = isset($_POST['mnbs_hub_profit_method']) ? sanitize_key(wp_unslash($_POST['mnbs_hub_profit_method'])) : 'revenue_cogs_adspend';
        if (in_array($profit, array('revenue_cogs_adspend', 'revenue_cogs'), true)) update_option('mnbs_hub_profit_method', $profit, false);

        $statuses = isset($_POST['mnbs_hub_order_statuses']) ? (array) wp_unslash($_POST['mnbs_hub_order_statuses']) : array();
        $valid_statuses = function_exists('wc_get_order_statuses') ? array_keys(wc_get_order_statuses()) : array();
        $statuses = array_values(array_intersect(array_map('sanitize_key', $statuses), $valid_statuses));
        update_option('mnbs_hub_order_statuses', $statuses, false);

        wp_safe_redirect(add_query_arg(array('page' => 'mnbs-integrations-hub', 'saved' => '1'), admin_url('admin.php')));
        exit;
    }

    private function field($label, $key, $type = 'text', $desc = '') {
        $value = $this->val($key);
        echo '<tr><th><label for="' . esc_attr($key) . '">' . esc_html($label) . '</label></th><td>';
        if ($type === 'textarea') {
            echo '<textarea class="large-text" rows="3" id="' . esc_attr($key) . '" name="' . esc_attr($key) . '">' . esc_textarea($value) . '</textarea>';
        } else {
            echo '<input class="regular-text" id="' . esc_attr($key) . '" name="' . esc_attr($key) . '" type="' . esc_attr($type) . '" value="' . esc_attr($value) . '" autocomplete="off">';
        }
        if ($desc) echo '<p class="description">' . esc_html($desc) . '</p>';
        echo '</td></tr>';
    }

    private function integration_card($title, $description, $url, $state, $verified = false) {
        $class = $verified ? 'is-verified' : 'is-configured';
        echo '<div class="mnbsh-card"><div class="mnbsh-card-head"><h3>' . esc_html($title) . '</h3><span class="mnbsh-state ' . esc_attr($class) . '">' . esc_html($state) . '</span></div><p>' . esc_html($description) . '</p><a class="button" href="' . esc_url($url) . '">Open Settings</a></div>';
    }

    private function integration_states() {
        $couriers = get_option('mnbs_courier_credentials', array());
        $steadfast = get_option('mnbs_steadfast_connection', array());
        $sms = get_option('mnbs_sms_settings', array());
        $sheets = get_option('mnbs_sheets_settings', array());
        $sheets_connected = is_array($sheets) && !empty($sheets['refresh_token']);
        $sms_ready = is_array($sms) && !empty($sms['enabled']) && !empty($sms['endpoint']) && !empty($sms['auth_value']);
        $steadfast_ready = is_array($steadfast) && !empty($steadfast['connected']);
        $meta_pixel = (bool) get_option('mnbs_ads_meta_pixel', '');
        $meta_token = (bool) get_option('mnbs_ads_meta_token', '');
        $tt_pixel = (bool) get_option('mnbs_ads_tiktok_pixel', '');
        $tt_token = (bool) get_option('mnbs_ads_tiktok_token', '');
        $staff_roles = get_option('mnbs_staff_roles', array());
        return array(
            'courier' => array('ready' => $steadfast_ready, 'configured' => is_array($couriers) && !empty($couriers['steadfast']['enabled']) && !empty($couriers['steadfast']['api_key']) && !empty($couriers['steadfast']['api_secret'])),
            'sms' => array('ready' => $sms_ready),
            'sheets' => array('ready' => $sheets_connected),
            'meta' => array('ready' => $meta_pixel && $meta_token, 'configured' => $meta_pixel || $meta_token),
            'tiktok' => array('ready' => $tt_pixel && $tt_token, 'configured' => $tt_pixel || $tt_token),
            'staff' => array('ready' => is_array($staff_roles) && !empty($staff_roles)),
        );
    }

    public function render() {
        if (!current_user_can('manage_options')) wp_die(esc_html__('Unauthorized', 'mn-business-suite'), 403);
        $currency = function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : get_option('woocommerce_currency', 'USD');
        $timezone = wp_timezone_string();
        $statuses = function_exists('wc_get_order_statuses') ? wc_get_order_statuses() : array();
        $states = $this->integration_states();
        $currency_list = function_exists('get_woocommerce_currencies') ? get_woocommerce_currencies() : array();

        echo '<div class="wrap mnbsh-wrap"><h1>Settings &amp; Integrations</h1><p class="mnbsh-intro">One place to manage your business profile and review module connection status. Provider credentials remain in their dedicated modules to avoid duplicate secret storage.</p>';
        if (isset($_GET['saved'])) echo '<div class="notice notice-success is-dismissible"><p>Central settings saved.</p></div>';
        echo '<style>
        .mnbsh-wrap{max-width:1280px}.mnbsh-intro{font-size:14px;color:#53657b}.mnbsh-section,.mnbsh-card{background:#fff;border:1px solid #dce4ee;border-radius:10px;padding:20px;margin:18px 0;box-shadow:0 2px 8px rgba(20,43,74,.04)}.mnbsh-section h2{margin-top:0;color:#142B4A}.mnbsh-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:14px;margin:16px 0}.mnbsh-card{margin:0}.mnbsh-card-head{display:flex;align-items:flex-start;justify-content:space-between;gap:10px}.mnbsh-card h3{margin:0;color:#142B4A}.mnbsh-card p{min-height:42px;color:#5b6b80}.mnbsh-state{display:inline-block;white-space:nowrap;border-radius:20px;padding:4px 9px;background:#fff4df;color:#8a5700;font-size:11px;font-weight:600}.mnbsh-state.is-verified{background:#e5f6ee;color:#087747}.mnbsh-state.is-configured{background:#eaf2ff;color:#205eaf}.mnbsh-note{border-left:4px solid #2878E5;padding:10px 14px;background:#f4f7fb}.mnbsh-danger{border-left-color:#F59E0B}.mnbsh-section .form-table th{width:220px}.mnbsh-save{background:#142B4A!important;border-color:#142B4A!important}.mnbsh-save:hover{background:#2878E5!important;border-color:#2878E5!important}@media(max-width:782px){.mnbsh-section{padding:14px}.mnbsh-card-head{display:block}.mnbsh-section .form-table th{width:auto}}
        </style>';

        echo '<div class="mnbsh-section"><h2>Integration Overview</h2><p class="mnbsh-note">A saved credential is not proof of a successful live connection. Only a provider-specific connection test or successful OAuth connection is labelled verified/connected below.</p><div class="mnbsh-grid">';
        $this->integration_card('Courier Automation', 'Steadfast credentials and connection test; other courier adapters may require provider-specific setup.', admin_url('admin.php?page=mnbs-courier&tab=settings'), $states['courier']['ready'] ? 'Steadfast connection verified' : ($states['courier']['configured'] ? 'Credentials saved — test required' : 'Not configured'), $states['courier']['ready']);
        $this->integration_card('SMS & OTP', 'SMS gateway endpoint, sender ID, OTP, templates and delivery-report settings.', admin_url('admin.php?page=mnbs-sms&tab=settings'), $states['sms']['ready'] ? 'Gateway configured — test required' : 'Not configured');
        $this->integration_card('Google Sheets', 'Google OAuth credentials, spreadsheet selection and one-way sync settings.', admin_url('admin.php?page=mnbs-sheets'), $states['sheets']['ready'] ? 'OAuth token saved — live check needed' : 'Not connected', $states['sheets']['ready']);
        $this->integration_card('Meta & TikTok Ads', 'Pixel IDs, Events API tokens, ad reporting credentials and spend synchronization.', admin_url('admin.php?page=mnbs-ads&tab=settings'), ($states['meta']['configured'] || $states['tiktok']['configured']) ? 'Some credentials saved — verify in module' : 'Not configured');
        $this->integration_card('Seller & Staff', 'Staff accounts, role permissions and operational access settings.', admin_url('admin.php?page=mnbs-staff'), $states['staff']['ready'] ? 'Role configuration found' : 'Review staff roles');
        $this->integration_card('Checkout & Order Settings', 'Checkout capture, consent and incomplete-order options managed by the core module.', admin_url('admin.php?page=mnbs-settings'), 'Managed in core settings');
        echo '</div></div>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('mnbs_hub_save');
        echo '<input type="hidden" name="action" value="mnbs_hub_save">';
        echo '<div class="mnbsh-section"><h2>General Settings &amp; Business Profile</h2><table class="form-table">';
        $this->field('Business Name', 'mnbs_business_name');
        $this->field('Business Email', 'mnbs_hub_business_email', 'email');
        $this->field('Business Phone', 'mnbs_hub_business_phone');
        $this->field('Business Address', 'mnbs_hub_business_address', 'textarea');
        $this->field('WhatsApp Link', 'mnbs_hub_whatsapp', 'url', 'Use a valid https://wa.me/... or WhatsApp business URL.');
        echo '<tr><th><label for="mnbs_hub_currency">Store Currency</label></th><td><select id="mnbs_hub_currency" name="mnbs_hub_currency">';
        if ($currency_list) { foreach ($currency_list as $code => $label) echo '<option value="' . esc_attr($code) . '" ' . selected($currency, $code, false) . '>' . esc_html($code . ' — ' . $label) . '</option>'; }
        else echo '<option value="' . esc_attr($currency) . '">' . esc_html($currency) . '</option>';
        echo '</select><p class="description">Changing this affects WooCommerce storefront currency and display. It does not convert existing product prices or historical orders.</p></td></tr>';
        echo '<tr><th><label for="mnbs_hub_timezone">WordPress Timezone</label></th><td><input class="regular-text" id="mnbs_hub_timezone" name="mnbs_hub_timezone" value="' . esc_attr($timezone) . '" placeholder="Asia/Dhaka"><p class="description">Use a valid IANA timezone such as Asia/Dhaka or UTC.</p></td></tr></table></div>';

        echo '<div class="mnbsh-section"><h2>Tracking IDs &amp; Checkout Preference</h2><table class="form-table">';
        $this->field('Facebook App ID', 'mnbs_hub_meta_app_id');
        $this->field('Meta Pixel ID', 'mnbs_ads_meta_pixel');
        $this->field('TikTok Pixel ID', 'mnbs_ads_tiktok_pixel');
        $this->field('Google Tag ID', 'mnbs_ads_google_tag');
        echo '<tr><th>Checkout Consent Notice</th><td><label><input type="checkbox" name="mnbs_hub_checkout_consent" value="1" ' . checked($this->val('mnbs_hub_checkout_consent', 1), 1, false) . '> Enable central consent preference</label><p class="description">This preference does not override every module-specific checkout control.</p></td></tr></table><p class="mnbsh-note">Meta Conversions API and TikTok Events API tokens are intentionally managed only on the Ads module settings page. This hub does not display or duplicate those secrets.</p></div>';

        echo '<div class="mnbsh-section"><h2>Notifications &amp; Reporting</h2><table class="form-table">';
        foreach (array('mnbs_hub_notify_order' => 'Order Notifications', 'mnbs_hub_notify_low_stock' => 'Low Stock Notifications', 'mnbs_hub_notify_refund' => 'Refund Notifications') as $key => $label) {
            echo '<tr><th>' . esc_html($label) . '</th><td><label><input type="checkbox" name="' . esc_attr($key) . '" value="1" ' . checked($this->val($key, 1), 1, false) . '> Enabled preference</label></td></tr>';
        }
        echo '<tr><th>Report Order Statuses</th><td>';
        $selected_statuses = (array) $this->val('mnbs_hub_order_statuses', array('wc-processing', 'wc-completed'));
        foreach ($statuses as $key => $label) echo '<label style="display:inline-block;margin:0 14px 8px 0"><input type="checkbox" name="mnbs_hub_order_statuses[]" value="' . esc_attr($key) . '" ' . checked(in_array($key, $selected_statuses, true), true, false) . '> ' . esc_html($label) . '</label>';
        if (!$statuses) echo '<span class="description">WooCommerce order statuses are unavailable.</span>';
        echo '</td></tr></table></div>';

        echo '<div class="mnbsh-section"><h2>Profit Calculation Preference</h2><table class="form-table"><tr><th><label for="mnbs_hub_profit_method">Profit Method</label></th><td><select id="mnbs_hub_profit_method" name="mnbs_hub_profit_method"><option value="revenue_cogs_adspend" ' . selected($this->val('mnbs_hub_profit_method', 'revenue_cogs_adspend'), 'revenue_cogs_adspend', false) . '>Revenue − COGS − Ad Spend</option><option value="revenue_cogs" ' . selected($this->val('mnbs_hub_profit_method'), 'revenue_cogs', false) . '>Revenue − COGS</option></select><p class="description">Reporting preference only. It does not rewrite historical orders or replace the accounting records.</p></td></tr></table></div>';
        echo '<p><button class="button button-primary button-hero mnbsh-save">Save Central Settings</button></p></form>';
        echo '<div class="mnbsh-section"><h2>Important Configuration Notes</h2><p class="mnbsh-note mnbsh-danger"><strong>Currency warning:</strong> Changing the store currency can change how prices are presented to customers. Existing product prices are not automatically converted. Review prices, payment gateways and tax settings before changing it.</p><ul><li>Courier, SMS, Google OAuth and staff credentials are managed by their own modules.</li><li>SMS gateway configured does not mean a test SMS was delivered.</li><li>Meta/TikTok credentials saved does not prove events or reporting API calls are accepted.</li><li>Notification and checkout-consent values are central preferences; not every module consumes them yet.</li><li>Use a staging site and a database backup before changing live store configuration.</li></ul></div></div>';
    }
}
