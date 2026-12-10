<?php
if (!defined('ABSPATH')) exit;

/** Module 06: first-party attribution, browser pixels, server purchase events and ad spend reporting. */
class MNBS_Ads {
    private static $instance = null;
    public static function instance() { if (null === self::$instance) self::$instance = new self(); return self::$instance; }
    private function __construct() {
        add_action('admin_menu', array($this, 'menu'));
        add_action('admin_init', array($this, 'settings'));
        add_action('wp_head', array($this, 'capture_utm'), 2);
        add_action('wp_head', array($this, 'print_pixels'), 30);
        add_action('wp_footer', array($this, 'frontend_event_listeners'), 40);
        add_action('woocommerce_before_single_product', array($this, 'view_content'));
        add_action('woocommerce_add_to_cart', array($this, 'add_to_cart'), 10, 6);
        add_action('woocommerce_before_checkout_form', array($this, 'initiate_checkout'));
        add_action('woocommerce_checkout_create_order', array($this, 'attach_attribution'), 20, 2);
        add_action('woocommerce_checkout_order_processed', array($this, 'purchase'), 30, 3);
        add_action('woocommerce_thankyou', array($this, 'browser_purchase'), 30, 1);
        add_action('admin_post_mnbs_ads_import_spend', array($this, 'import_spend'));
        add_action('admin_post_mnbs_ads_add_spend', array($this, 'add_spend'));
        add_action('admin_post_mnbs_ads_sync_meta_spend', array($this, 'sync_meta_spend'));
        add_action('admin_post_mnbs_ads_sync_tiktok_spend', array($this, 'sync_tiktok_spend'));
        add_action('woocommerce_product_options_pricing', array($this, 'product_cost_field'));
        add_action('woocommerce_process_product_meta', array($this, 'save_product_cost'));
    }
    public static function install() {
        global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php'; $charset = $wpdb->get_charset_collate();
        $events = $wpdb->prefix . 'mnbs_ads_events';
        $spend = $wpdb->prefix . 'mnbs_ads_spend';
        dbDelta("CREATE TABLE $events (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            event_id varchar(100) NOT NULL,
            event_name varchar(40) NOT NULL,
            order_id bigint(20) unsigned NULL,
            product_id bigint(20) unsigned NULL,
            campaign varchar(190) NOT NULL DEFAULT '',
            source varchar(100) NOT NULL DEFAULT '',
            medium varchar(100) NOT NULL DEFAULT '',
            content varchar(190) NOT NULL DEFAULT '',
            term varchar(190) NOT NULL DEFAULT '',
            value decimal(18,2) NOT NULL DEFAULT 0,
            cogs decimal(18,2) NOT NULL DEFAULT 0,
            currency varchar(10) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY event_id (event_id),
            KEY event_name (event_name),
            KEY order_id (order_id),
            KEY campaign (campaign),
            KEY created_at (created_at)
        ) $charset;");
        dbDelta("CREATE TABLE $spend (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            spend_date date NOT NULL,
            platform varchar(40) NOT NULL DEFAULT '',
            campaign varchar(190) NOT NULL DEFAULT '',
            amount decimal(18,2) NOT NULL DEFAULT 0,
            currency varchar(10) NOT NULL DEFAULT '',
            reference varchar(190) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY spend_date (spend_date),
            KEY campaign (campaign),
            KEY platform (platform)
        ) $charset;");
    }
    public function settings() {
        $fields = array(
            'mnbs_ads_meta_pixel' => 'sanitize_text_field', 'mnbs_ads_meta_token' => 'sanitize_text_field', 'mnbs_ads_meta_test_code' => 'sanitize_text_field',
            'mnbs_ads_tiktok_pixel' => 'sanitize_text_field', 'mnbs_ads_tiktok_token' => 'sanitize_text_field', 'mnbs_ads_tiktok_test_code' => 'sanitize_text_field',
            'mnbs_ads_google_tag' => 'sanitize_text_field', 'mnbs_ads_profit_cost_meta' => 'sanitize_text_field',
            'mnbs_ads_meta_ads_token' => 'sanitize_text_field', 'mnbs_ads_meta_ad_account' => 'sanitize_text_field',
            'mnbs_ads_meta_api_version' => 'sanitize_text_field', 'mnbs_ads_tiktok_ads_token' => 'sanitize_text_field',
            'mnbs_ads_tiktok_advertiser_id' => 'sanitize_text_field'
        );
        foreach ($fields as $key => $sanitize) register_setting('mnbs_ads_settings', $key, array('type'=>'string','sanitize_callback'=>$sanitize,'default'=>''));
    }
    public function menu() { add_submenu_page('mnbs-dashboard', 'Ads Tracking & Profit', 'Ads Tracking', 'manage_woocommerce', 'mnbs-ads', array($this, 'render')); }
    public function capture_utm() {
        if (is_admin() || headers_sent()) return;
        $keys = array('utm_source','utm_medium','utm_campaign','utm_content','utm_term'); $data = array();
        foreach ($keys as $key) if (isset($_GET[$key])) $data[$key] = sanitize_text_field(wp_unslash($_GET[$key]));
        if (!$data) return;
        $old = isset($_COOKIE['mnbs_attribution']) ? json_decode(wp_unslash($_COOKIE['mnbs_attribution']), true) : array();
        if (!is_array($old)) $old = array(); $merged = array_merge($old, $data); $json = wp_json_encode($merged);
        setcookie('mnbs_attribution', $json, time()+90*DAY_IN_SECONDS, COOKIEPATH ?: '/', COOKIE_DOMAIN, is_ssl(), true);
        $_COOKIE['mnbs_attribution'] = $json;
    }
    private function attribution() { $a = isset($_COOKIE['mnbs_attribution']) ? json_decode(wp_unslash($_COOKIE['mnbs_attribution']), true) : array(); return is_array($a) ? $a : array(); }
    public function print_pixels() {
        if (is_admin()) return;
        $meta = preg_replace('/[^0-9]/', '', (string)get_option('mnbs_ads_meta_pixel',''));
        $tt = preg_replace('/[^A-Za-z0-9_-]/', '', (string)get_option('mnbs_ads_tiktok_pixel',''));
        $google = preg_replace('/[^A-Za-z0-9_-]/', '', (string)get_option('mnbs_ads_google_tag',''));
        if ($meta) { echo "<script>!function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window,document,'script','https://connect.facebook.net/en_US/fbevents.js');fbq('init','".esc_js($meta)."');fbq('track','PageView');</script>"; }
        if ($tt) { echo "<script>!function(w,d,t){w.TiktokAnalyticsObject=t;var ttq=w[t]=w[t]||[];ttq.methods=['page','track','identify','instances','debug','on','off','once','ready','alias','group','enableCookie','disableCookie'];ttq.setAndDefer=function(t,e){t[e]=function(){t.push([e].concat([].slice.call(arguments)))}};for(var i=0;i<ttq.methods.length;i++)ttq.setAndDefer(ttq,ttq.methods[i]);ttq.load=function(e,n){var r='https://analytics.tiktok.com/i18n/pixel/events.js';ttq._i=ttq._i||{};ttq._i[e]=[];ttq._i[e]._u=r;ttq._t=ttq._t||{};ttq._t[e]=+new Date;ttq._o=ttq._o||{};ttq._o[e]=n||{};var a=d.createElement('script');a.type='text/javascript';a.async=!0;a.src=r+'?sdkid='+e+'&lib='+t;var s=d.getElementsByTagName('script')[0];s.parentNode.insertBefore(a,s)};ttq.load('".esc_js($tt)."');ttq.page()}(window,document,'ttq');</script>"; }
        if ($google) { echo "<script async src='https://www.googletagmanager.com/gtag/js?id=".esc_attr($google)."'></script><script>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments)}gtag('js',new Date());gtag('config','".esc_js($google)."');</script>"; }
    }
    public function frontend_event_listeners() {
        if (is_admin() || !function_exists('is_product')) return;
        echo "<script>document.addEventListener('DOMContentLoaded',function(){if(window.jQuery){jQuery(document.body).on('added_to_cart',function(e,fragments,cart_hash,button){try{var id=button&&button.data('product_id')?button.data('product_id'):0;var d={content_ids:id?[String(id)]:[],content_type:'product'};var eid='mnbs_atc_'+Date.now()+'_'+Math.random().toString(36).slice(2);if(window.fbq)fbq('track','AddToCart',d,{eventID:eid});if(window.ttq)ttq.track('AddToCart',d,{event_id:eid});}catch(err){}});}});</script>";
    }
    private function browser_event($event, $value = null, $currency = '', $product_id = 0) {
        $data = array('content_ids'=>array((string)absint($product_id)), 'content_type'=>'product');
        if (null !== $value) { $data['value'] = (float)$value; $data['currency'] = $currency ?: get_woocommerce_currency(); }
        $event_id = wp_generate_uuid4(); $this->store_event($event_id, $event, 0, $product_id, (float)($value ?: 0), $currency);
        $tt_event = $event;
        $google_event = array('ViewContent'=>'view_item','AddToCart'=>'add_to_cart','InitiateCheckout'=>'begin_checkout');
        $google_name = isset($google_event[$event]) ? $google_event[$event] : strtolower($event);
        $js = "<script>document.addEventListener('DOMContentLoaded',function(){try{if(window.gtag)gtag('event','".esc_js($google_name)."',".wp_json_encode($data).");if(window.fbq)fbq('track','".esc_js($event)."',".wp_json_encode($data).",{eventID:'".esc_js($event_id)."'});if(window.ttq)ttq.track('".esc_js($tt_event)."',".wp_json_encode($data).",{event_id:'".esc_js($event_id)."'});}catch(e){}});</script>";
        echo $js;
    }
    public function view_content() { global $product; if ($product) $this->browser_event('ViewContent', $product->get_price(), get_woocommerce_currency(), $product->get_id()); }
    public function add_to_cart($cart_item_key, $product_id, $quantity, $variation_id, $variation, $cart_item_data) { $p=wc_get_product($variation_id ?: $product_id); if ($p) $this->browser_event('AddToCart', (float)$p->get_price()*(int)$quantity, get_woocommerce_currency(), $product_id); }
    public function initiate_checkout() { $this->browser_event('InitiateCheckout', WC()->cart ? WC()->cart->get_total('edit') : 0, get_woocommerce_currency(), 0); }
    public function attach_attribution($order, $data) { $a=$this->attribution(); foreach(array('utm_source','utm_medium','utm_campaign','utm_content','utm_term') as $k) if(isset($a[$k])) $order->update_meta_data('_mnbs_'.$k, sanitize_text_field($a[$k])); }
    public function purchase($order_id, $posted_data, $order) {
        if (!$order instanceof WC_Order) $order=wc_get_order($order_id); if (!$order) return;
        $event_id='mnbs_purchase_'.$order_id; $cogs=0; foreach($order->get_items() as $item){$product=$item->get_product(); if($product){$unit=(float)get_post_meta($product->get_id(),'_mnbs_unit_cost',true); if(!$unit && $product->is_type('variation')) $unit=(float)get_post_meta($product->get_parent_id(),'_mnbs_unit_cost',true); $cogs += $unit*(float)$item->get_quantity();}} $this->store_event($event_id,'Purchase',$order_id,0,(float)$order->get_total(),$order->get_currency(),$order,$cogs);
        $this->send_meta_purchase($order,$event_id); $this->send_tiktok_purchase($order,$event_id);
    }
    private function store_event($id,$name,$order_id,$product_id,$value,$currency,$order=null,$cogs=0) {
        global $wpdb; $t=$wpdb->prefix.'mnbs_ads_events'; $a=array(); if($order) { foreach(array('source','medium','campaign','content','term') as $k) $a[$k]=(string)$order->get_meta('_mnbs_utm_'.$k); } else { $ut=$this->attribution(); foreach(array('source','medium','campaign','content','term') as $k) $a[$k]=(string)($ut['utm_'.$k]??''); }
        $wpdb->query($wpdb->prepare("INSERT IGNORE INTO $t (event_id,event_name,order_id,product_id,campaign,source,medium,content,term,value,cogs,currency,created_at) VALUES (%s,%s,%d,%d,%s,%s,%s,%s,%s,%f,%f,%s,%s)",$id,$name,$order_id,$product_id,$a['campaign']??'',$a['source']??'',$a['medium']??'',$a['content']??'',$a['term']??'',$value,$cogs,$currency,current_time('mysql')));
    }
    public function browser_purchase($order_id) {
        $order=wc_get_order($order_id); if(!$order) return; $event_id='mnbs_purchase_'.$order_id;
        $data=array('value'=>(float)$order->get_total(),'currency'=>$order->get_currency(),'content_type'=>'product');
        echo "<script>document.addEventListener('DOMContentLoaded',function(){try{if(window.fbq)fbq('track','Purchase',".wp_json_encode($data).",{eventID:'".esc_js($event_id)."'});if(window.ttq)ttq.track('Purchase',".wp_json_encode($data).",{event_id:'".esc_js($event_id)."'});}catch(e){}});</script>";
    }
    private function send_meta_purchase($order,$event_id) {
        $pixel=preg_replace('/[^0-9]/','',(string)get_option('mnbs_ads_meta_pixel','')); $token=(string)get_option('mnbs_ads_meta_token',''); if(!$pixel||!$token) return;
        $user=array('client_ip_address'=>$order->get_customer_ip_address(),'client_user_agent'=>isset($_SERVER['HTTP_USER_AGENT'])?sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])):'','em'=>array(hash('sha256',strtolower(trim($order->get_billing_email())))),'ph'=>array(hash('sha256',preg_replace('/\D/','',$order->get_billing_phone()))));
        $body=array('data'=>array(array('event_name'=>'Purchase','event_time'=>time(),'event_id'=>$event_id,'action_source'=>'website','event_source_url'=>home_url('/'),'user_data'=>$user,'custom_data'=>array('currency'=>$order->get_currency(),'value'=>(float)$order->get_total()))));
        $test=(string)get_option('mnbs_ads_meta_test_code',''); if($test)$body['test_event_code']=$test;
        wp_remote_post('https://graph.facebook.com/v20.0/'.$pixel.'/events?access_token='.rawurlencode($token),array('timeout'=>8,'headers'=>array('Content-Type'=>'application/json'),'body'=>wp_json_encode($body)));
    }
    private function send_tiktok_purchase($order,$event_id) {
        $pixel=preg_replace('/[^A-Za-z0-9_-]/','',(string)get_option('mnbs_ads_tiktok_pixel','')); $token=(string)get_option('mnbs_ads_tiktok_token',''); if(!$pixel||!$token) return;
        $body=array('pixel_code'=>$pixel,'event'=>'Purchase','event_id'=>$event_id,'timestamp'=>gmdate('c'),'context'=>array('page'=>array('url'=>home_url('/')),'user'=>array('email'=>hash('sha256',strtolower(trim($order->get_billing_email()))),'phone_number'=>hash('sha256',preg_replace('/\D/','',$order->get_billing_phone())))),'properties'=>array('currency'=>$order->get_currency(),'value'=>(float)$order->get_total()));
        wp_remote_post('https://business-api.tiktok.com/open_api/v1.3/event/track/',array('timeout'=>8,'headers'=>array('Access-Token'=>$token,'Content-Type'=>'application/json'),'body'=>wp_json_encode(array('event_source'=>'web','event_source_id'=>$pixel,'data'=>array($body)))));
    }
    private function sync_notice($message, $type='success') {
        set_transient('mnbs_ads_sync_notice_' . get_current_user_id(), array('message'=>$message,'type'=>$type), 90);
        wp_safe_redirect(admin_url('admin.php?page=mnbs-ads&tab=spend')); exit;
    }
    private function valid_sync_dates($start,$end) {
        $valid = function($date) { if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', (string)$date, $m)) return false; return checkdate((int)$m[2], (int)$m[3], (int)$m[1]); };
        return $valid($start) && $valid($end) && $start <= $end;
    }
    private function replace_api_spend($platform, $start, $end, $rows) {
        global $wpdb; $table=$wpdb->prefix.'mnbs_ads_spend';
        // Validate the complete API response before replacing existing API rows.
        $clean = array();
        foreach ((array)$rows as $row) {
            $date = sanitize_text_field($row['date'] ?? '');
            $campaign = sanitize_text_field($row['campaign'] ?? '');
            $amount_raw = $row['spend'] ?? null;
            $currency = strtoupper(sanitize_text_field($row['currency'] ?? get_woocommerce_currency()));
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date < $start || $date > $end || $campaign === '' || !is_numeric($amount_raw) || (float)$amount_raw < 0 || !preg_match('/^[A-Z0-9]{3,10}$/', $currency)) {
                return new WP_Error('mnbs_ads_invalid_api_row', 'API response contains an invalid spend row; existing records were not changed.');
            }
            $clean[] = array('spend_date'=>$date, 'platform'=>$platform, 'campaign'=>$campaign, 'amount'=>(float)$amount_raw, 'currency'=>$currency, 'reference'=>'API Sync', 'created_at'=>current_time('mysql'));
        }
        if (!$clean) return new WP_Error('mnbs_ads_empty_api_rows', 'The API returned no valid spend rows; existing records were not changed.');
        $wpdb->query('START TRANSACTION');
        $deleted = $wpdb->query($wpdb->prepare("DELETE FROM $table WHERE platform=%s AND reference=%s AND spend_date BETWEEN %s AND %s", $platform, 'API Sync', $start, $end));
        if (false === $deleted) { $wpdb->query('ROLLBACK'); return new WP_Error('mnbs_ads_delete_failed', 'Could not replace existing API spend rows.'); }
        $saved = 0;
        foreach ($clean as $record) {
            if (false === $wpdb->insert($table, $record)) { $wpdb->query('ROLLBACK'); return new WP_Error('mnbs_ads_insert_failed', 'Could not save all API spend rows; previous records were restored.'); }
            $saved++;
        }
        $wpdb->query('COMMIT');
        return $saved;
    }
    public function sync_meta_spend() {
        if (!current_user_can('manage_woocommerce')) wp_die('Unauthorized',403);
        check_admin_referer('mnbs_ads_sync_meta_spend');
        $token=trim((string)get_option('mnbs_ads_meta_ads_token','')); $account=preg_replace('/[^0-9]/','',(string)get_option('mnbs_ads_meta_ad_account',''));
        $version=preg_replace('/[^0-9.v]/','',(string)get_option('mnbs_ads_meta_api_version','v27.0')); if (!$version) $version='v27.0';
        $start=sanitize_text_field(wp_unslash($_POST['start_date']??'')); $end=sanitize_text_field(wp_unslash($_POST['end_date']??''));
        if (!$token || !$account || !$this->valid_sync_dates($start,$end)) $this->sync_notice('Meta Ads token, Ad Account ID অথবা সঠিক date range দেওয়া হয়নি.','error');
        $url='https://graph.facebook.com/'.rawurlencode($version).'/act_'.$account.'/insights';
        $query=array('level'=>'campaign','time_increment'=>'1','time_range'=>wp_json_encode(array('since'=>$start,'until'=>$end)),'fields'=>'campaign_id,campaign_name,spend,date_start,date_stop,account_currency','limit'=>500,'access_token'=>$token);
        $rows=array(); $pages=0; $next='';
        do {
            $request_url=$next ?: ($url.'?'.http_build_query($query,'','&',PHP_QUERY_RFC3986));
            $response=wp_remote_get($request_url,array('timeout'=>25));
            if (is_wp_error($response)) $this->sync_notice('Meta API connection failed: '.$response->get_error_message(),'error');
            $code=wp_remote_retrieve_response_code($response); $body=json_decode(wp_remote_retrieve_body($response),true);
            if ($code<200 || $code>=300 || !is_array($body) || !empty($body['error'])) $this->sync_notice('Meta API error: '.sanitize_text_field($body['error']['message']??('HTTP '.$code)),'error');
            foreach ((array)($body['data']??array()) as $item) $rows[]=array('date'=>$item['date_start']??'','campaign'=>$item['campaign_name']??($item['campaign_id']??''),'spend'=>$item['spend']??0,'currency'=>$item['account_currency']??get_woocommerce_currency());
            $next=$body['paging']['next']??''; $pages++;
        } while ($next && $pages<20);
        if ($next) $this->sync_notice('Meta API returned more than 20 pages; existing records were not changed. Narrow the date range.','error');
        $saved=$this->replace_api_spend('Meta',$start,$end,$rows);
        if (is_wp_error($saved)) $this->sync_notice($saved->get_error_message(),'error');
        $this->sync_notice('Meta Ads Spend Sync সম্পন্ন: '.$saved.'টি daily campaign record সংরক্ষিত হয়েছে.');
    }
    public function sync_tiktok_spend() {
        if (!current_user_can('manage_woocommerce')) wp_die('Unauthorized',403);
        check_admin_referer('mnbs_ads_sync_tiktok_spend');
        $token=trim((string)get_option('mnbs_ads_tiktok_ads_token','')); $advertiser=trim((string)get_option('mnbs_ads_tiktok_advertiser_id',''));
        $start=sanitize_text_field(wp_unslash($_POST['start_date']??'')); $end=sanitize_text_field(wp_unslash($_POST['end_date']??''));
        if (!$token || !$advertiser || !$this->valid_sync_dates($start,$end)) $this->sync_notice('TikTok Ads API Token, Advertiser ID অথবা সঠিক date range দেওয়া হয়নি.','error');
        $rows=array(); $page=1; $total_pages=1;
        do {
            $args=array('advertiser_id'=>$advertiser,'service_type'=>'AUCTION','report_type'=>'BASIC','data_level'=>'AUCTION_CAMPAIGN','dimensions'=>wp_json_encode(array('campaign_id','stat_time_day')),'metrics'=>wp_json_encode(array('campaign_name','spend','currency')),'start_date'=>$start,'end_date'=>$end,'page'=>$page,'page_size'=>1000);
            $response=wp_remote_get('https://business-api.tiktok.com/open_api/v1.3/report/integrated/get/?'.http_build_query($args,'','&',PHP_QUERY_RFC3986),array('timeout'=>30,'headers'=>array('Access-Token'=>$token,'Content-Type'=>'application/json')));
            if (is_wp_error($response)) $this->sync_notice('TikTok API connection failed: '.$response->get_error_message(),'error');
            $code=wp_remote_retrieve_response_code($response); $body=json_decode(wp_remote_retrieve_body($response),true);
            if ($code<200 || $code>=300 || !is_array($body) || (isset($body['code']) && (int)$body['code']!==0)) $this->sync_notice('TikTok API error: '.sanitize_text_field($body['message']??('HTTP '.$code)),'error');
            foreach ((array)($body['data']['list']??array()) as $item) { $d=$item['dimensions']??array(); $m=$item['metrics']??array(); $rows[]=array('date'=>substr((string)($d['stat_time_day']??''),0,10),'campaign'=>$m['campaign_name']??($d['campaign_id']??''),'spend'=>$m['spend']??0,'currency'=>$m['currency']??get_woocommerce_currency()); }
            $total_pages=max(1,(int)($body['data']['page_info']['total_page']??1)); $page++;
        } while ($page<=$total_pages && $page<=20);
        if ($total_pages > 20) $this->sync_notice('TikTok API returned more than 20 pages; existing records were not changed. Narrow the date range.','error');
        $saved=$this->replace_api_spend('TikTok',$start,$end,$rows);
        if (is_wp_error($saved)) $this->sync_notice($saved->get_error_message(),'error');
        $this->sync_notice('TikTok Ads Spend Sync সম্পন্ন: '.$saved.'টি daily campaign record সংরক্ষিত হয়েছে.');
    }
    public function product_cost_field() { woocommerce_wp_text_input(array('id'=>'_mnbs_unit_cost','label'=>'Unit Cost (COGS)','desc_tip'=>true,'description'=>'Purchase/production cost per unit. Used for estimated campaign profit.','type'=>'number','custom_attributes'=>array('step'=>'0.01','min'=>'0'))); }
    public function save_product_cost($post_id) {
        if (!isset($_POST['_mnbs_unit_cost']) || !current_user_can('edit_post', $post_id) || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE)) return;
        $raw = wc_clean(wp_unslash($_POST['_mnbs_unit_cost']));
        if ($raw === '' || !is_numeric($raw) || (float)$raw < 0) return;
        update_post_meta($post_id, '_mnbs_unit_cost', wc_format_decimal($raw));
    }
    public function add_spend() {
        if (!current_user_can('manage_woocommerce')) wp_die('Unauthorized',403);
        check_admin_referer('mnbs_ads_add_spend'); global $wpdb;
        $date = sanitize_text_field(wp_unslash($_POST['spend_date'] ?? ''));
        $platform = sanitize_text_field(wp_unslash($_POST['platform'] ?? ''));
        $campaign = sanitize_text_field(wp_unslash($_POST['campaign'] ?? ''));
        $amount = wp_unslash($_POST['amount'] ?? '');
        $currency = strtoupper(sanitize_text_field(wp_unslash($_POST['currency'] ?? get_woocommerce_currency())));
        if (!$this->valid_sync_dates($date, $date) || !$platform || !$campaign || !is_numeric($amount) || (float)$amount < 0 || !preg_match('/^[A-Z0-9]{3,10}$/', $currency)) wp_die('Invalid ad spend data.', 400);
        $ok = $wpdb->insert($wpdb->prefix.'mnbs_ads_spend', array('spend_date'=>$date,'platform'=>$platform,'campaign'=>$campaign,'amount'=>(float)$amount,'currency'=>$currency,'reference'=>sanitize_text_field(wp_unslash($_POST['reference'] ?? '')),'created_at'=>current_time('mysql')));
        if (false === $ok) wp_die('Could not save ad spend record.', 500);
        wp_safe_redirect(admin_url('admin.php?page=mnbs-ads&tab=spend&saved=1')); exit;
    }
    public function import_spend() {
        if (!current_user_can('manage_woocommerce')) wp_die('Unauthorized',403);
        check_admin_referer('mnbs_ads_import_spend');
        if (empty($_FILES['spend_csv']['tmp_name']) || !is_uploaded_file($_FILES['spend_csv']['tmp_name'])) wp_die('CSV file missing or invalid.',400);
        if (!empty($_FILES['spend_csv']['size']) && (int)$_FILES['spend_csv']['size'] > 5 * MB_IN_BYTES) wp_die('CSV file exceeds the 5 MB limit.',400);
        $f = fopen($_FILES['spend_csv']['tmp_name'], 'r'); if (!$f) wp_die('Cannot read CSV.',400);
        global $wpdb; $head = fgetcsv($f); if (!$head) { fclose($f); wp_die('CSV header is missing.',400); }
        $head = array_map('strtolower', array_map('trim', $head));
        foreach (array('date','campaign','amount') as $required) if (!in_array($required,$head,true)) { fclose($f); wp_die('CSV must include date, campaign and amount columns.',400); }
        $n=0; $line=1; $errors=0;
        while (($row=fgetcsv($f)) !== false) {
            $line++;
            if (count($row) !== count($head)) { $errors++; continue; }
            $r=array_combine($head,$row); if (!is_array($r)) { $errors++; continue; }
            $date=sanitize_text_field(trim($r['date'])); $campaign=sanitize_text_field(trim($r['campaign'])); $amount=trim($r['amount']);
            $currency=strtoupper(sanitize_text_field(trim($r['currency'] ?? get_woocommerce_currency())));
            if (!$this->valid_sync_dates($date, $date) || !$campaign || !is_numeric($amount) || (float)$amount < 0 || !preg_match('/^[A-Z0-9]{3,10}$/',$currency)) { $errors++; continue; }
            $ok=$wpdb->insert($wpdb->prefix.'mnbs_ads_spend',array('spend_date'=>$date,'platform'=>sanitize_text_field(trim($r['platform'] ?? 'Manual CSV')),'campaign'=>$campaign,'amount'=>(float)$amount,'currency'=>$currency,'reference'=>sanitize_text_field(trim($r['reference'] ?? 'CSV import')),'created_at'=>current_time('mysql')));
            if (false === $ok) $errors++; else $n++;
        }
        fclose($f);
        wp_safe_redirect(add_query_arg(array('page'=>'mnbs-ads','tab'=>'spend','imported'=>$n,'import_errors'=>$errors),admin_url('admin.php'))); exit;
    }
    public function render() {
        if(!current_user_can('manage_woocommerce'))return; global $wpdb; $tab=isset($_GET['tab'])?sanitize_key($_GET['tab']):'overview'; $base=admin_url('admin.php?page=mnbs-ads');
        echo '<div class="wrap mnbs-wrap"><h1>Ads Tracking & Profit Analytics</h1><p class="mnbs-subtitle">Website events, UTM attribution and campaign spend reporting.</p><nav class="nav-tab-wrapper">'; foreach(array('overview'=>'Overview','settings'=>'Pixel & API Settings','spend'=>'Ad Spend','events'=>'Events & Attribution') as $k=>$v) echo '<a class="nav-tab '.($tab===$k?'nav-tab-active':'').'" href="'.esc_url(add_query_arg('tab',$k,$base)).'">'.esc_html($v).'</a>'; echo '</nav>';
        if($tab==='settings') { echo '<div class="mnbs-panel"><h2>Tracking IDs & Server API</h2><form method="post" action="options.php">'; settings_fields('mnbs_ads_settings'); echo '<table class="form-table">'; $items=array('mnbs_ads_meta_pixel'=>'Meta Pixel ID','mnbs_ads_meta_token'=>'Meta Conversions API Access Token','mnbs_ads_meta_test_code'=>'Meta Test Event Code','mnbs_ads_tiktok_pixel'=>'TikTok Pixel Code','mnbs_ads_tiktok_token'=>'TikTok Events API Access Token','mnbs_ads_tiktok_test_code'=>'TikTok Test Event Code','mnbs_ads_google_tag'=>'Google tag ID (G-... or GT-...)','mnbs_ads_meta_ads_token'=>'Meta Marketing API Access Token (ads_read)','mnbs_ads_meta_ad_account'=>'Meta Ad Account ID (numbers only)','mnbs_ads_meta_api_version'=>'Meta Graph API Version (e.g. v27.0)','mnbs_ads_tiktok_ads_token'=>'TikTok Ads Reporting API Access Token','mnbs_ads_tiktok_advertiser_id'=>'TikTok Advertiser ID'); foreach($items as $k=>$label) echo '<tr><th><label for="'.esc_attr($k).'">'.esc_html($label).'</label></th><td><input class="regular-text" type="text" id="'.esc_attr($k).'" name="'.esc_attr($k).'" value="'.esc_attr(get_option($k,'')).'" autocomplete="off"></td></tr>'; echo '</table><p class="description">Instagram ও YouTube-এর জন্য campaign URL-এ UTM parameters ব্যবহার করুন। Meta/TikTok token server-side-এ থাকবে; browser-এ প্রকাশ করা হয় না।</p>'; submit_button('Save Tracking Settings'); echo '</form></div>'; }
        elseif($tab==='spend') { $notice=get_transient('mnbs_ads_sync_notice_'.get_current_user_id()); if($notice){delete_transient('mnbs_ads_sync_notice_'.get_current_user_id());echo '<div class="notice notice-'.esc_attr($notice['type']).' is-dismissible"><p>'.esc_html($notice['message']).'</p></div>';} echo '<div class="mnbs-panel"><h2>Sync Ad Spend from Platforms</h2><p>একই date range আবার sync করলে ওই platform-এর আগের API Sync rows replace হবে; Manual/CSV records অক্ষত থাকবে.</p><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">'.wp_nonce_field('mnbs_ads_sync_meta_spend','_wpnonce',true,false).'<input type="hidden" name="action" value="mnbs_ads_sync_meta_spend"><label>From <input required type="date" name="start_date" value="'.esc_attr(date('Y-m-d',strtotime('-7 days',current_time('timestamp')))).'"></label> <label>To <input required type="date" name="end_date" value="'.esc_attr(current_time('Y-m-d')).'"></label> <button class="button button-primary">Sync Meta Ads Spend</button></form><br><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">'.wp_nonce_field('mnbs_ads_sync_tiktok_spend','_wpnonce',true,false).'<input type="hidden" name="action" value="mnbs_ads_sync_tiktok_spend"><label>From <input required type="date" name="start_date" value="'.esc_attr(date('Y-m-d',strtotime('-7 days',current_time('timestamp')))).'"></label> <label>To <input required type="date" name="end_date" value="'.esc_attr(current_time('Y-m-d')).'"></label> <button class="button button-primary">Sync TikTok Ads Spend</button></form></div><div class="mnbs-panel"><h2>Add Ad Spend</h2><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">'.wp_nonce_field('mnbs_ads_add_spend','_wpnonce',true,false).'<input type="hidden" name="action" value="mnbs_ads_add_spend"><p><input required type="date" name="spend_date" value="'.esc_attr(current_time('Y-m-d')).'"> <select name="platform"><option>Meta</option><option>TikTok</option><option>Google</option><option>YouTube</option><option>Instagram</option><option>Other</option></select> <input required name="campaign" placeholder="Campaign name"> <input required type="number" min="0" step="0.01" name="amount" placeholder="Amount"> <input name="currency" value="'.esc_attr(get_woocommerce_currency()).'" size="5"> <button class="button button-primary">Add Spend</button></p></form><hr><h2>Import CSV</h2><p>CSV columns: date, platform, campaign, amount, currency, reference</p><form enctype="multipart/form-data" method="post" action="'.esc_url(admin_url('admin-post.php')).'">'.wp_nonce_field('mnbs_ads_import_spend','_wpnonce',true,false).'<input type="hidden" name="action" value="mnbs_ads_import_spend"><input required type="file" name="spend_csv" accept=".csv,text/csv"> <button class="button">Import CSV</button></form></div>'; $rows=$wpdb->get_results("SELECT * FROM {$wpdb->prefix}mnbs_ads_spend ORDER BY spend_date DESC,id DESC LIMIT 100"); echo '<div class="mnbs-panel"><h2>Recent Spend</h2><table class="widefat striped"><thead><tr><th>Date</th><th>Platform</th><th>Campaign</th><th>Amount</th><th>Currency</th></tr></thead><tbody>'; foreach($rows as $r)echo '<tr><td>'.esc_html($r->spend_date).'</td><td>'.esc_html($r->platform).'</td><td>'.esc_html($r->campaign).'</td><td>'.esc_html(number_format((float)$r->amount,2)).'</td><td>'.esc_html($r->currency).'</td></tr>'; echo '</tbody></table></div>'; }
        elseif($tab==='events') { $rows=$wpdb->get_results("SELECT * FROM {$wpdb->prefix}mnbs_ads_events ORDER BY id DESC LIMIT 100"); echo '<div class="mnbs-panel"><h2>Recent Tracked Events</h2><table class="widefat striped"><thead><tr><th>Date</th><th>Event</th><th>Order</th><th>Source</th><th>Campaign</th><th>Value</th></tr></thead><tbody>'; foreach($rows as $r)echo '<tr><td>'.esc_html($r->created_at).'</td><td>'.esc_html($r->event_name).'</td><td>'.esc_html($r->order_id?:'—').'</td><td>'.esc_html($r->source).'</td><td>'.esc_html($r->campaign).'</td><td>'.esc_html($r->currency.' '.number_format((float)$r->value,2)).'</td></tr>'; echo '</tbody></table></div>'; }
        else { $events=$wpdb->prefix.'mnbs_ads_events'; $spend=$wpdb->prefix.'mnbs_ads_spend'; $orders=(int)$wpdb->get_var("SELECT COUNT(*) FROM $events WHERE event_name='Purchase'"); $revenue=(float)$wpdb->get_var("SELECT COALESCE(SUM(value),0) FROM $events WHERE event_name='Purchase'"); $store_currency=get_woocommerce_currency(); $cost=(float)$wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(amount),0) FROM $spend WHERE currency=%s",$store_currency)); $roas=$cost>0?$revenue/$cost:0; echo '<div class="mnbs-grid"><div class="mnbs-card"><div><div class="mnbs-label">Tracked Purchases</div><strong>'.esc_html($orders).'</strong></div></div><div class="mnbs-card"><div><div class="mnbs-label">Attributed Revenue</div><strong>'.esc_html(wc_price($revenue)).'</strong></div></div><div class="mnbs-card"><div><div class="mnbs-label">Recorded Ad Spend</div><strong>'.esc_html(wc_price($cost)).'</strong></div></div><div class="mnbs-card"><div><div class="mnbs-label">ROAS</div><strong>'.esc_html(number_format($roas,2)).'x</strong></div></div></div><div class="mnbs-panel"><h2>Campaign Performance</h2><p>Only spend rows in the WooCommerce store currency are included in the ROAS/profit calculations. Convert other-currency ad spend before comparing.</p><p>ROAS = Attributed Purchase Revenue ÷ Recorded Ad Spend. Estimated profit after ad spend = Revenue − Product COGS − Ad Spend. Add Unit Cost (COGS) in each WooCommerce product\'s Product Data → General tab. Payment fees, shipping subsidy, discounts and refunds are not reconciled in this estimate.</p><table class="widefat striped"><thead><tr><th>Campaign</th><th>Source</th><th>Purchases</th><th>Revenue</th><th>COGS</th><th>Ad Spend</th><th>Profit after Ad Spend</th><th>ROAS</th></tr></thead><tbody>';
            $campaigns=$wpdb->get_results("SELECT campaign,source,COUNT(*) purchases,SUM(value) revenue,SUM(cogs) cogs FROM $events WHERE event_name='Purchase' GROUP BY campaign,source ORDER BY revenue DESC LIMIT 50"); foreach($campaigns as $c){$s=(float)$wpdb->get_var($wpdb->prepare("SELECT SUM(amount) FROM $spend WHERE campaign=%s AND currency=%s",$c->campaign,get_woocommerce_currency()));$r=(float)$c->revenue; $g=(float)$c->cogs; $profit=$r-$g-$s;echo '<tr><td>'.esc_html($c->campaign?:'(not set)').'</td><td>'.esc_html($c->source?:'—').'</td><td>'.esc_html($c->purchases).'</td><td>'.esc_html(wc_price($r)).'</td><td>'.esc_html(wc_price($g)).'</td><td>'.esc_html(wc_price($s)).'</td><td>'.esc_html(wc_price($profit)).'</td><td>'.esc_html($s>0?number_format($r/$s,2).'x':'—').'</td></tr>'; } if(!$campaigns)echo '<tr><td colspan="8">No attributed purchase events yet. Add UTM parameters to campaign URLs and wait for WooCommerce purchases.</td></tr>'; echo '</tbody></table></div><div class="mnbs-panel"><h2>Integration Status</h2><p>Meta Pixel: '.(get_option('mnbs_ads_meta_pixel')?'Configured':'Not configured').' · Meta CAPI: '.(get_option('mnbs_ads_meta_token')?'Token saved':'Needs token').' · TikTok Pixel: '.(get_option('mnbs_ads_tiktok_pixel')?'Configured':'Not configured').' · TikTok Events API: '.(get_option('mnbs_ads_tiktok_token')?'Token saved':'Needs token').' · Google tag: '.(get_option('mnbs_ads_google_tag')?'Configured':'Not configured').'</p><p><strong>Note:</strong> Meta Marketing API ও TikTok Ads Reporting API থেকে manual date-range sync available; সফল sync-এর জন্য আলাদা reporting token, account ID এবং platform permission দরকার. Instagram and YouTube use UTM attribution, not separate website pixels in this plugin.</p></div>'; }
        echo '</div>';
    }
}
