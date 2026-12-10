<?php
if (!defined('ABSPATH')) exit;

/** SMS notifications and optional checkout OTP. Gateway is configurable and disabled until verified. */
class MNBS_SMS {
    private static $instance = null;
    private $logs;
    public static function instance() { if (null === self::$instance) self::$instance = new self(); return self::$instance; }
    private function __construct() {
        global $wpdb; $this->logs = $wpdb->prefix . 'mnbs_sms_logs';
        add_action('admin_menu', array($this, 'admin_menu'), 45);
        add_action('admin_post_mnbs_sms_save', array($this, 'save_settings'));
        add_action('admin_post_mnbs_sms_test', array($this, 'test_sms'));
        add_action('admin_post_mnbs_sms_manual', array($this, 'manual_sms'));
        add_action('admin_post_mnbs_sms_retry', array($this, 'retry_sms'));
        add_action('admin_post_mnbs_sms_recovery', array($this, 'send_recovery_sms'));
        add_action('admin_post_mnbs_sms_refresh_balance', array($this, 'refresh_credit_balance'));
        add_action('admin_post_nopriv_mnbs_sms_dlr', array($this, 'handle_delivery_receipt'));
        add_action('admin_post_mnbs_sms_dlr', array($this, 'handle_delivery_receipt'));
        add_action('mnbs_mark_abandoned_checkouts', array($this, 'process_automatic_recovery'));
        add_action('mnbs_courier_parcel_status_changed', array($this, 'courier_status_sms'), 10, 4);
        add_action('woocommerce_order_status_changed', array($this, 'order_status_changed'), 20, 4);
        add_action('woocommerce_after_checkout_billing_form', array($this, 'render_checkout_otp'));
        add_action('woocommerce_checkout_process', array($this, 'validate_checkout_otp'));
        add_action('woocommerce_checkout_order_processed', array($this, 'consume_checkout_otp'), 10, 3);
        add_action('wp_ajax_mnbs_sms_send_otp', array($this, 'ajax_send_otp'));
        add_action('wp_ajax_nopriv_mnbs_sms_send_otp', array($this, 'ajax_send_otp'));
        add_action('wp_ajax_mnbs_sms_verify_otp', array($this, 'ajax_verify_otp'));
        add_action('wp_ajax_nopriv_mnbs_sms_verify_otp', array($this, 'ajax_verify_otp'));
    }
    public static function install() {
        global $wpdb; require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = $wpdb->prefix . 'mnbs_sms_logs'; $charset = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE $table (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            phone varchar(40) NOT NULL DEFAULT '',
            message text NOT NULL,
            event_type varchar(40) NOT NULL DEFAULT 'manual',
            order_id bigint(20) unsigned NOT NULL DEFAULT 0,
            provider varchar(40) NOT NULL DEFAULT 'custom',
            status varchar(20) NOT NULL DEFAULT 'failed',
            response text NULL,
            gateway_message_id varchar(190) NOT NULL DEFAULT '',
            delivery_status varchar(20) NOT NULL DEFAULT 'unknown',
            delivered_at datetime NULL,
            attempts smallint(5) unsigned NOT NULL DEFAULT 1,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY phone (phone),
            KEY event_type (event_type),
            KEY order_id (order_id),
            KEY status (status),
            KEY gateway_message_id (gateway_message_id),
            KEY delivery_status (delivery_status),
            KEY created_at (created_at)
        ) $charset;";
        dbDelta($sql);
    }
    private function lang() { $l = get_user_meta(get_current_user_id(), 'mnbs_admin_language', true); if (isset($_GET['mnbs_language'])) $l = sanitize_key(wp_unslash($_GET['mnbs_language'])); return in_array($l, array('bn','en'), true) ? $l : 'en'; }
    private function t($bn, $en) { return $this->lang() === 'bn' ? $bn : $en; }
    private function page_url($tab = 'dashboard') { return add_query_arg(array('page'=>'mnbs-sms','tab'=>$tab,'mnbs_language'=>$this->lang()), admin_url('admin.php')); }
    public function admin_menu() { add_submenu_page('mnbs-dashboard', $this->t('SMS Confirmation & OTP','SMS Confirmation & OTP'), $this->t('SMS & OTP','SMS & OTP'), 'manage_woocommerce', 'mnbs-sms', array($this,'render_page')); }
    private function defaults() {
        return array(
            'enabled'=>0, 'endpoint'=>'', 'method'=>'POST', 'auth_header'=>'Authorization', 'auth_value'=>'', 'sender_id'=>'',
            'body_template'=>"{\"to\":\"{{phone}}\",\"message\":\"{{message}}\",\"sender_id\":\"{{sender_id}}\"}",
            'otp_enabled'=>0, 'otp_required'=>0, 'otp_expiry'=>5, 'otp_length'=>6,
            'dlr_secret'=>'', 'message_id_path'=>'', 'credit_endpoint'=>'', 'credit_balance_path'=>'',
            'sms_unit_cost'=>0, 'auto_recovery_enabled'=>0, 'auto_recovery_delay'=>60,
            'events'=>array('pending'=>0,'on-hold'=>0,'processing'=>0,'completed'=>0,'shipped'=>0,'delivered'=>0,'returned'=>0,'refunded'=>0,'cancelled'=>0),
            'templates'=>array(
                'pending'=>'{{site_name}}: আপনার অর্ডার #{{order_id}} গ্রহণ করা হয়েছে। পেমেন্ট নিশ্চিত হলে আপডেট পাবেন।',
                'on-hold'=>'{{site_name}}: আপনার অর্ডার #{{order_id}} যাচাইয়ের অপেক্ষায় আছে।',
                'processing'=>'{{site_name}}: আপনার অর্ডার #{{order_id}} প্রক্রিয়াকরণ শুরু হয়েছে। ধন্যবাদ।',
                'completed'=>'{{site_name}}: অর্ডার #{{order_id}} সম্পন্ন হয়েছে।',
                'shipped'=>'{{site_name}}: অর্ডার #{{order_id}} পাঠানো হয়েছে। Tracking: {{tracking_id}}',
                'delivered'=>'{{site_name}}: অর্ডার #{{order_id}} ডেলিভারি সম্পন্ন হয়েছে।',
                'returned'=>'{{site_name}}: অর্ডার #{{order_id}} রিটার্ন হিসেবে আপডেট হয়েছে।',
                'refunded'=>'{{site_name}}: অর্ডার #{{order_id}}-এর রিফান্ড আপডেট হয়েছে।',
                'cancelled'=>'{{site_name}}: অর্ডার #{{order_id}} বাতিল করা হয়েছে।',
                'otp'=>'{{site_name}} checkout verification code: {{otp}}. Valid for {{minutes}} minutes.',
                'recovery'=>'হ্যালো {{customer_name}}, আপনার {{site_name}}-এর অসম্পূর্ণ অর্ডারটি সম্পন্ন করতে চাইলে ওয়েবসাইটে ফিরে আসুন।'
            )
        );
    }
    private function settings() {
        $defaults = $this->defaults();
        $settings = wp_parse_args(get_option('mnbs_sms_settings', array()), $defaults);
        $settings['events'] = wp_parse_args(is_array($settings['events']) ? $settings['events'] : array(), $defaults['events']);
        $settings['templates'] = wp_parse_args(is_array($settings['templates']) ? $settings['templates'] : array(), $defaults['templates']);
        return $settings;
    }
    private function encrypt($value) {
        if ($value === '') return '';
        if (!function_exists('openssl_encrypt')) return '';
        $key = hash('sha256', wp_salt('auth'), true); $iv = random_bytes(16);
        $cipher = openssl_encrypt($value, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
        return $cipher === false ? '' : base64_encode($iv . $cipher);
    }
    private function decrypt($value) {
        if (!$value || !function_exists('openssl_decrypt')) return '';
        $raw = base64_decode($value, true); if (!$raw || strlen($raw) < 17) return '';
        return (string) openssl_decrypt(substr($raw,16), 'AES-256-CBC', hash('sha256',wp_salt('auth'),true), OPENSSL_RAW_DATA, substr($raw,0,16));
    }
    public function save_settings() {
        if (!current_user_can('manage_options')) wp_die('Unauthorized',403);
        check_admin_referer('mnbs_sms_save'); $old = $this->settings(); $s = $old;
        if (isset($_POST['enabled'])) $s['enabled'] = empty($_POST['enabled']) ? 0 : 1;
        if (isset($_POST['endpoint'])) $s['endpoint'] = esc_url_raw(wp_unslash($_POST['endpoint']));
        if (isset($_POST['method'])) $s['method'] = (strtoupper(wp_unslash($_POST['method'])) === 'GET') ? 'GET' : 'POST';
        if (isset($_POST['auth_header'])) $s['auth_header'] = sanitize_text_field(wp_unslash($_POST['auth_header']));
        if (isset($_POST['sender_id'])) $s['sender_id'] = sanitize_text_field(wp_unslash($_POST['sender_id']));
        foreach (array('dlr_secret','message_id_path') as $field) {
            if (isset($_POST[$field]) && trim(wp_unslash($_POST[$field])) !== '') {
                $s[$field] = $field === 'dlr_secret' ? $this->encrypt(sanitize_text_field(wp_unslash($_POST[$field]))) : sanitize_text_field(wp_unslash($_POST[$field]));
            }
        }
        if (isset($_POST['credit_endpoint'])) $s['credit_endpoint'] = esc_url_raw(wp_unslash($_POST['credit_endpoint']));
        if (isset($_POST['credit_balance_path'])) $s['credit_balance_path'] = sanitize_text_field(wp_unslash($_POST['credit_balance_path']));
        if (isset($_POST['sms_unit_cost'])) $s['sms_unit_cost'] = max(0, (float) wp_unslash($_POST['sms_unit_cost']));
        if (isset($_POST['auto_recovery_enabled'])) $s['auto_recovery_enabled'] = empty($_POST['auto_recovery_enabled']) ? 0 : 1;
        if (isset($_POST['auto_recovery_delay'])) $s['auto_recovery_delay'] = min(1440, max(15, absint($_POST['auto_recovery_delay'])));
        $secret = isset($_POST['auth_value']) ? trim(wp_unslash($_POST['auth_value'])) : '';
        if ($secret !== '') $s['auth_value'] = $this->encrypt($secret);
        $body = isset($_POST['body_template']) ? trim(wp_unslash($_POST['body_template'])) : $this->defaults()['body_template'];
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) { $this->redirect_notice('error','Request body template must be valid JSON.','settings'); }
        if (isset($_POST['body_template'])) $s['body_template'] = $body;
        if (isset($_POST['otp_enabled'])) $s['otp_enabled'] = empty($_POST['otp_enabled']) ? 0 : 1;
        if (isset($_POST['otp_required'])) $s['otp_required'] = empty($_POST['otp_required']) ? 0 : 1;
        if (isset($_POST['otp_expiry'])) $s['otp_expiry'] = min(15,max(2,absint($_POST['otp_expiry'])));
        if (isset($_POST['otp_length'])) $s['otp_length'] = min(8,max(4,absint($_POST['otp_length'])));
        if (isset($_POST['events']) && is_array($_POST['events'])) {
            $events = array(); foreach (array('pending','on-hold','processing','completed','shipped','delivered','returned','refunded','cancelled') as $event) $events[$event] = !empty($_POST['events'][$event]) ? 1 : 0;
            $s['events'] = $events;
        }
        if (isset($_POST['templates']) && is_array($_POST['templates'])) foreach ($this->defaults()['templates'] as $key=>$default) if (isset($_POST['templates'][$key])) $s['templates'][$key] = sanitize_textarea_field(wp_unslash($_POST['templates'][$key]));
        update_option('mnbs_sms_settings', $s, false);
        $this->redirect_notice('success','SMS settings saved. Gateway remains inactive until you enable it and test it.','settings');
    }
    private function redirect_notice($type,$message,$tab='dashboard') { wp_safe_redirect(add_query_arg(array('mnbs_sms_notice'=>$type,'mnbs_sms_message'=>rawurlencode($message)), $this->page_url($tab))); exit; }
    private function normalize_phone($phone) {
        $phone = preg_replace('/[^0-9+]/','',(string)$phone);
        if (strpos($phone,'+880')===0) $phone = '0'.substr($phone,4);
        elseif (strpos($phone,'880')===0) $phone = '0'.substr($phone,3);
        return preg_match('/^01[3-9][0-9]{8}$/',$phone) ? $phone : '';
    }
    private function log_sms($phone,$message,$event,$order_id,$status,$response,$attempts=1,$message_id='') {
        global $wpdb; $wpdb->insert($this->logs,array('phone'=>$phone,'message'=>$message,'event_type'=>$event,'order_id'=>absint($order_id),'provider'=>'custom','status'=>$status,'response'=>substr(wp_strip_all_tags((string)$response),0,2000),'gateway_message_id'=>sanitize_text_field((string)$message_id),'delivery_status'=>'accepted'===$status?'pending':'unknown','attempts'=>absint($attempts),'created_at'=>current_time('mysql',true)),array('%s','%s','%s','%d','%s','%s','%s','%s','%s','%d','%s'));
        return (int)$wpdb->insert_id;
    }
    private function send_sms($phone,$message,$event='manual',$order_id=0) {
        $s = $this->settings(); $phone = $this->normalize_phone($phone);
        if (!$phone) return new WP_Error('mnbs_sms_phone','Enter a valid Bangladesh mobile number (01XXXXXXXXX).');
        if (empty($s['enabled']) || empty($s['endpoint'])) return new WP_Error('mnbs_sms_disabled','SMS gateway is not enabled or configured.');
        if (stripos($s['endpoint'],'https://') !== 0) return new WP_Error('mnbs_sms_https','SMS gateway endpoint must use HTTPS.');
        $payload = json_decode($s['body_template'], true); if (!is_array($payload)) return new WP_Error('mnbs_sms_payload','Invalid SMS request body template.');
        $payload = $this->replace_payload_tokens($payload, array('phone'=>$phone,'message'=>$message,'sender_id'=>$s['sender_id']));
        $headers = array('Accept'=>'application/json','Content-Type'=>'application/json');
        $auth = $this->decrypt(isset($s['auth_value'])?$s['auth_value']:'');
        if ($auth && !empty($s['auth_header'])) $headers[$s['auth_header']] = $auth;
        $args = array('method'=>$s['method'],'timeout'=>20,'redirection'=>0,'headers'=>$headers,'body'=>($s['method']==='GET'?null:wp_json_encode($payload)));
        if ($s['method']==='GET') $s['endpoint'] = add_query_arg($payload,$s['endpoint']);
        $response = wp_safe_remote_request($s['endpoint'],$args);
        if (is_wp_error($response)) { $this->log_sms($phone,$message,$event,$order_id,'failed',$response->get_error_message()); return $response; }
        $code = (int)wp_remote_retrieve_response_code($response); $raw = wp_remote_retrieve_body($response);
        $ok = ($code >= 200 && $code < 300); $decoded = json_decode($raw, true); $message_id = '';
        if (is_array($decoded)) $message_id = (string) $this->array_path($decoded, $s['message_id_path']);
        $this->log_sms($phone,$message,$event,$order_id,$ok?'accepted':'failed','HTTP '.$code.' '.$raw,1,$message_id);
        if (!$ok) return new WP_Error('mnbs_sms_http','SMS gateway returned HTTP '.$code.'.');
        return true;
    }

    private function array_path($data, $path) {
        if (!is_array($data) || !$path) return null;
        foreach (explode('.', (string)$path) as $part) {
            if (!is_array($data) || !array_key_exists($part, $data)) return null;
            $data = $data[$part];
        }
        return $data;
    }
    public function handle_delivery_receipt() {
        $s = $this->settings(); $expected = $this->decrypt(isset($s['dlr_secret']) ? $s['dlr_secret'] : '');
        $provided = isset($_REQUEST['token']) ? sanitize_text_field(wp_unslash($_REQUEST['token'])) : '';
        if (!$expected || !$provided || !hash_equals($expected, $provided)) { status_header(403); exit('Forbidden'); }
        $payload = $_POST;
        if (empty($payload)) { $raw = file_get_contents('php://input'); $decoded = json_decode($raw, true); if (is_array($decoded)) $payload = $decoded; }
        $id_key = isset($payload['message_id']) ? 'message_id' : (isset($payload['msgid']) ? 'msgid' : '');
        $status_key = isset($payload['status']) ? 'status' : (isset($payload['delivery_status']) ? 'delivery_status' : '');
        if (!$id_key || !$status_key) { status_header(400); exit('Missing message_id or status'); }
        $message_id = sanitize_text_field(wp_unslash($payload[$id_key]));
        $status = strtolower(sanitize_key(wp_unslash($payload[$status_key])));
        $map = array('delivered'=>'delivered','success'=>'delivered','sent'=>'sent','failed'=>'failed','undelivered'=>'failed','rejected'=>'failed','expired'=>'failed');
        if (!isset($map[$status])) { status_header(202); exit('Status ignored'); }
        global $wpdb;
        $updated = $wpdb->update($this->logs, array('delivery_status'=>$map[$status],'delivered_at'=>'delivered'===$map[$status]?current_time('mysql',true):null,'response'=>'DLR: '.$status), array('gateway_message_id'=>$message_id), array('%s','%s','%s'), array('%s'));
        status_header($updated ? 200 : 202); exit($updated ? 'OK' : 'No matching message');
    }
    public function refresh_credit_balance() {
        if (!current_user_can('manage_options')) wp_die('Unauthorized',403);
        check_admin_referer('mnbs_sms_refresh_balance');
        $s = $this->settings();
        if (empty($s['credit_endpoint']) || stripos($s['credit_endpoint'],'https://') !== 0) $this->redirect_notice('error','Configure a valid HTTPS credit balance endpoint first.','settings');
        $headers = array('Accept'=>'application/json'); $auth = $this->decrypt($s['auth_value']);
        if ($auth && $s['auth_header']) $headers[$s['auth_header']] = $auth;
        $response = wp_safe_remote_get($s['credit_endpoint'], array('timeout'=>20,'redirection'=>0,'headers'=>$headers));
        if (is_wp_error($response)) $this->redirect_notice('error',$response->get_error_message(),'settings');
        $code=(int)wp_remote_retrieve_response_code($response); $data=json_decode(wp_remote_retrieve_body($response),true);
        $balance=is_array($data)?$this->array_path($data,$s['credit_balance_path']):null;
        if ($code<200 || $code>=300 || !is_numeric($balance)) $this->redirect_notice('error','Could not read a numeric balance from the configured provider response.','settings');
        update_option('mnbs_sms_credit_snapshot',array('balance'=>(float)$balance,'checked_at'=>current_time('mysql',true)),false);
        $this->redirect_notice('success','SMS provider balance refreshed: '.$balance,'settings');
    }
    public function process_automatic_recovery() {
        $s=$this->settings();
        if (empty($s['enabled']) || empty($s['auto_recovery_enabled'])) return;
        global $wpdb; $table=$wpdb->prefix.'mnbs_abandoned';
        $exists=$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table)); if ($exists!==$table) return;
        $cutoff=gmdate('Y-m-d H:i:s', time()-absint($s['auto_recovery_delay'])*60);
        $rows=$wpdb->get_results($wpdb->prepare("SELECT id,customer_name,phone FROM {$table} WHERE consent=1 AND status='abandoned' AND phone<>'' AND updated_at<=%s ORDER BY updated_at ASC LIMIT 50",$cutoff));
        foreach ((array)$rows as $row) {
            $event='recovery_auto_'.$row->id;
            $sent=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$this->logs} WHERE event_type=%s",$event));
            if ($sent) continue;
            $message=$this->replace_tokens($s['templates']['recovery'],array('site_name'=>get_bloginfo('name'),'customer_name'=>$row->customer_name));
            $this->send_sms($row->phone,$message,$event,0);
        }
    }
    public function courier_status_sms($parcel_id, $old_status, $new_status, $parcel) {
        $s=$this->settings(); if (empty($s['enabled']) || !is_object($parcel)) return;
        $event_map=array('picked_up'=>'shipped','in_transit'=>'shipped','delivered'=>'delivered','returned'=>'returned');
        if (!isset($event_map[$new_status])) return;
        $template_key=$event_map[$new_status];
        if (empty($s['events'][$template_key])) return;
        $event='courier_'.$new_status;
        global $wpdb;
        $already=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$this->logs} WHERE order_id=%d AND event_type=%s AND status IN ('accepted','sent','delivered')",$parcel->order_id,$event));
        if ($already) return;
        $order=function_exists('wc_get_order')?wc_get_order((int)$parcel->order_id):false; if (!$order) return;
        $phone=$parcel->recipient_phone ? $parcel->recipient_phone : $order->get_billing_phone();
        $tracking=$parcel->tracking_id ? $parcel->tracking_id : $parcel->consignment_id;
        $message=$this->replace_tokens($s['templates'][$template_key],array('site_name'=>get_bloginfo('name'),'order_id'=>$parcel->order_id,'customer_name'=>$parcel->recipient_name,'tracking_id'=>$tracking,'total'=>$order->get_total()));
        $this->send_sms($phone,$message,$event,$parcel->order_id);
    }
    private function replace_payload_tokens($value, $tokens) {
        if (is_array($value)) { foreach ($value as $key=>$child) $value[$key] = $this->replace_payload_tokens($child,$tokens); return $value; }
        if (!is_string($value)) return $value;
        foreach ($tokens as $key=>$replacement) $value = str_replace('{{'.$key.'}}',(string)$replacement,$value);
        return $value;
    }
    private function replace_tokens($template,$tokens) { foreach ($tokens as $key=>$value) $template = str_replace('{{'.$key.'}}',(string)$value,$template); return $template; }
    public function order_status_changed($order_id,$old_status,$new_status,$order) {
        $s=$this->settings(); if (!isset($s['events'][$new_status]) || empty($s['events'][$new_status]) || !is_object($order)) return;
        global $wpdb; $already=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$this->logs} WHERE order_id=%d AND event_type=%s AND status='accepted'",$order_id,'order_'.$new_status)); if ($already) return;
        $phone=$this->normalize_phone($order->get_billing_phone()); if (!$phone) return;
        $tracking=(string)$order->get_meta('_mnbs_steadfast_tracking_code');
        $message=$this->replace_tokens($s['templates'][$new_status],array('site_name'=>get_bloginfo('name'),'order_id'=>$order_id,'customer_name'=>$order->get_formatted_billing_full_name(),'tracking_id'=>$tracking,'total'=>$order->get_total()));
        $this->send_sms($phone,$message,'order_'.$new_status,$order_id);
    }
    public function render_checkout_otp($checkout) {
        $s=$this->settings(); if (empty($s['otp_enabled'])) return;
        wp_nonce_field('mnbs_sms_otp','mnbs_sms_otp_nonce');
        echo '<div class="mnbs-sms-otp" style="margin:18px 0;padding:16px;border:1px solid #dcdcde;border-radius:8px"><h3>'.esc_html($this->t('মোবাইল নম্বর যাচাই','Mobile Number Verification')).'</h3><p>'.esc_html($this->t('OTP পাঠিয়ে আপনার মোবাইল নম্বর যাচাই করুন।','Verify your mobile number using a one-time password (OTP).')).'</p><p><input type="tel" name="mnbs_sms_otp_phone" id="mnbs_sms_otp_phone" placeholder="01XXXXXXXXX" style="max-width:260px"/><button type="button" class="button" id="mnbs_sms_send_otp">'.esc_html($this->t('OTP পাঠান','Send OTP')).'</button></p><p><input type="text" id="mnbs_sms_otp_code" inputmode="numeric" autocomplete="one-time-code" maxlength="8" placeholder="OTP" style="max-width:160px"/><button type="button" class="button" id="mnbs_sms_verify_otp">'.esc_html($this->t('যাচাই করুন','Verify OTP')).'</button></p><input type="hidden" name="mnbs_sms_otp_verified" id="mnbs_sms_otp_verified" value="0"/><span id="mnbs_sms_otp_feedback" aria-live="polite"></span></div>';
        $cfg=array('ajax'=>admin_url('admin-ajax.php'),'nonce'=>wp_create_nonce('mnbs_sms_otp_ajax'),'send'=> $this->t('OTP পাঠানো হচ্ছে...','Sending OTP...'),'sent'=>$this->t('OTP পাঠানো হয়েছে।','OTP sent.'),'verified'=>$this->t('মোবাইল নম্বর যাচাই হয়েছে।','Mobile number verified.'),'failed'=>$this->t('যাচাই করা যায়নি। আবার চেষ্টা করুন।','Verification failed. Please try again.'));
        echo '<script>(function(){var c='.wp_json_encode($cfg).';function req(action,data,done){var x=new XMLHttpRequest();x.open("POST",c.ajax);x.setRequestHeader("Content-Type","application/x-www-form-urlencoded; charset=UTF-8");x.onload=function(){try{done(JSON.parse(x.responseText));}catch(e){done({success:false});}};var p="action="+encodeURIComponent(action)+"&nonce="+encodeURIComponent(c.nonce);Object.keys(data).forEach(function(k){p+="&"+encodeURIComponent(k)+"="+encodeURIComponent(data[k]);});x.send(p);}var send=document.getElementById("mnbs_sms_send_otp"),verify=document.getElementById("mnbs_sms_verify_otp"),feedback=document.getElementById("mnbs_sms_otp_feedback");if(send)send.onclick=function(){feedback.textContent=c.send;req("mnbs_sms_send_otp",{phone:document.getElementById("mnbs_sms_otp_phone").value},function(r){feedback.textContent=r.data&&r.data.message?r.data.message:(r.success?c.sent:c.failed);});};if(verify)verify.onclick=function(){req("mnbs_sms_verify_otp",{phone:document.getElementById("mnbs_sms_otp_phone").value,code:document.getElementById("mnbs_sms_otp_code").value},function(r){document.getElementById("mnbs_sms_otp_verified").value=r.success?"1":"0";feedback.textContent=r.data&&r.data.message?r.data.message:(r.success?c.verified:c.failed);});};})();</script>';
    }
    public function ajax_send_otp() {
        check_ajax_referer('mnbs_sms_otp_ajax','nonce'); $s=$this->settings(); if (empty($s['otp_enabled'])) wp_send_json_error(array('message'=>'OTP verification is disabled.'));
        $phone=$this->normalize_phone(isset($_POST['phone'])?wp_unslash($_POST['phone']):''); if (!$phone) wp_send_json_error(array('message'=>'Enter a valid Bangladesh mobile number.'));
        $key='mnbs_otp_'.hash('sha256', $phone . '|' . (isset($_SERVER['REMOTE_ADDR'])?sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])):''));
        if (get_transient($key.'_cooldown')) wp_send_json_error(array('message'=>'Please wait before requesting another OTP.'));
        $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
        $ip_limit_key = 'mnbs_otp_ip_' . hash('sha256', $ip);
        $ip_count = (int) get_transient($ip_limit_key);
        if ($ip_count >= 10) wp_send_json_error(array('message'=>'OTP request limit reached. Try again later.'));
        set_transient($ip_limit_key, $ip_count + 1, HOUR_IN_SECONDS);
        $code=''; for($i=0;$i<(int)$s['otp_length'];$i++) $code.= (string)wp_rand(0,9);
        $message=$this->replace_tokens($s['templates']['otp'],array('site_name'=>get_bloginfo('name'),'otp'=>$code,'minutes'=>$s['otp_expiry']));
        $sent=$this->send_sms($phone,$message,'otp',0); if (is_wp_error($sent)) wp_send_json_error(array('message'=>$sent->get_error_message()));
        set_transient($key,wp_hash_password($code),absint($s['otp_expiry'])*MINUTE_IN_SECONDS); set_transient($key.'_cooldown',1,60);
        wp_send_json_success(array('message'=>'OTP sent. It expires in '.absint($s['otp_expiry']).' minutes.'));
    }
    public function ajax_verify_otp() {
        check_ajax_referer('mnbs_sms_otp_ajax','nonce'); $phone=$this->normalize_phone(isset($_POST['phone'])?wp_unslash($_POST['phone']):''); $code=isset($_POST['code'])?preg_replace('/\\D/','',sanitize_text_field(wp_unslash($_POST['code']))):''; if (!$phone || !preg_match('/^[0-9]{4,8}$/', $code)) wp_send_json_error(array('message'=>'Enter a valid OTP code.'));
        $key='mnbs_otp_'.hash('sha256', $phone . '|' . (isset($_SERVER['REMOTE_ADDR'])?sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])):'')); $hash=get_transient($key);
        $attempt_key = $key . '_attempts';
        $attempts = (int) get_transient($attempt_key);
        if ($attempts >= 5) { delete_transient($key); delete_transient($attempt_key); wp_send_json_error(array('message'=>'Too many OTP attempts. Request a new code.')); }
        if (!$phone || !$hash || !wp_check_password($code,$hash)) { set_transient($attempt_key,$attempts+1,absint($this->settings()['otp_expiry'])*MINUTE_IN_SECONDS); wp_send_json_error(array('message'=>'Invalid or expired OTP.')); }
        delete_transient($key); delete_transient($attempt_key); set_transient($key.'_verified',hash('sha256',$phone),20*MINUTE_IN_SECONDS); wp_send_json_success(array('message'=>'Mobile number verified.'));
    }
    public function validate_checkout_otp() {
        $s=$this->settings(); if (empty($s['otp_enabled']) || empty($s['otp_required'])) return;
        $phone=$this->normalize_phone(isset($_POST['billing_phone'])?wp_unslash($_POST['billing_phone']):(isset($_POST['mnbs_sms_otp_phone'])?wp_unslash($_POST['mnbs_sms_otp_phone']):''));
        $posted_phone=$this->normalize_phone(isset($_POST['mnbs_sms_otp_phone'])?wp_unslash($_POST['mnbs_sms_otp_phone']):'');
        $key='mnbs_otp_'.hash('sha256', $posted_phone . '|' . (isset($_SERVER['REMOTE_ADDR'])?sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])):''));
        if (!$phone || !$posted_phone || $phone!==$posted_phone || empty($_POST['mnbs_sms_otp_verified']) || $_POST['mnbs_sms_otp_verified']!=='1' || get_transient($key.'_verified')!==hash('sha256',$phone)) wc_add_notice($this->t('অর্ডার করার আগে মোবাইল নম্বর OTP দিয়ে যাচাই করুন।','Please verify your mobile number by OTP before placing the order.'),'error');
    }
    public function consume_checkout_otp($order_id, $posted_data, $order) {
        $s=$this->settings(); if (empty($s['otp_enabled']) || empty($s['otp_required'])) return;
        $phone=$this->normalize_phone(is_object($order) ? $order->get_billing_phone() : '');
        $ip=isset($_SERVER['REMOTE_ADDR'])?sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])):'';
        if ($phone) delete_transient('mnbs_otp_'.hash('sha256',$phone.'|'.$ip).'_verified');
    }
    public function test_sms() {
        if (!current_user_can('manage_options')) wp_die('Unauthorized',403); check_admin_referer('mnbs_sms_test');
        $phone=isset($_POST['phone'])?wp_unslash($_POST['phone']):''; $r=$this->send_sms($phone,'MN Business Suite SMS gateway test.','test',0);
        $this->redirect_notice(is_wp_error($r)?'error':'success',is_wp_error($r)?$r->get_error_message():'Test SMS request was accepted by the configured gateway (delivery is not independently confirmed).','settings');
    }
    public function manual_sms() {
        if (!current_user_can('manage_woocommerce')) wp_die('Unauthorized',403); check_admin_referer('mnbs_sms_manual');
        $phone=isset($_POST['phone'])?wp_unslash($_POST['phone']):''; $message=isset($_POST['message'])?sanitize_textarea_field(wp_unslash($_POST['message'])):'';
        if (!$message || strlen($message)>1200) $this->redirect_notice('error','Message is required and must be 1,200 characters or fewer.','manual');
        $r=$this->send_sms($phone,$message,'manual',0); $this->redirect_notice(is_wp_error($r)?'error':'success',is_wp_error($r)?$r->get_error_message():'SMS request was accepted by the configured gateway (delivery is not independently confirmed).','manual');
    }
    public function retry_sms() {
        if (!current_user_can('manage_woocommerce')) wp_die('Unauthorized',403); $id=isset($_GET['id'])?absint($_GET['id']):0; check_admin_referer('mnbs_sms_retry_'.$id);
        global $wpdb; $row=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->logs} WHERE id=%d",$id)); if (!$row || $row->status!=='failed') $this->redirect_notice('error','Only failed SMS records can be retried.','logs');
        $r=$this->send_sms($row->phone,$row->message,'retry',$row->order_id); $this->redirect_notice(is_wp_error($r)?'error':'success',is_wp_error($r)?$r->get_error_message():'Retry request was accepted by the configured gateway (delivery is not independently confirmed).','logs');
    }
    public function render_page() {
        if (!current_user_can('manage_woocommerce')) return; $tab=isset($_GET['tab'])?sanitize_key($_GET['tab']):'dashboard'; $tabs=array('dashboard'=>$this->t('ড্যাশবোর্ড','Dashboard'),'templates'=>$this->t('SMS টেমপ্লেট','SMS Templates'),'settings'=>$this->t('গেটওয়ে সেটিংস','Gateway Settings'),'recovery'=>$this->t('অসম্পূর্ণ অর্ডার','Incomplete Orders'),'manual'=>$this->t('SMS পাঠান','Send SMS'),'logs'=>$this->t('SMS ইতিহাস','SMS History'));
        echo '<div class="wrap mnbs-wrap mnbs-sms-wrap"><div style="display:flex;align-items:center;justify-content:space-between;max-width:1200px"><h1>'.esc_html($this->t('SMS কনফার্মেশন ও OTP','SMS Confirmation &amp; OTP')).'</h1><div><a href="'.esc_url($this->page_url($tab)).'">'.esc_html($this->t('বাংলা','Bangla')).'</a> | <a href="'.esc_url(add_query_arg('mnbs_language','en',$this->page_url($tab))).'">English</a></div></div><p>'.esc_html($this->t('অর্ডার নোটিফিকেশন, ঐচ্ছিক Checkout OTP এবং SMS ইতিহাস পরিচালনা করুন।','Manage order notifications, optional checkout OTP and SMS delivery history.')).'</p><nav class="nav-tab-wrapper">'; foreach($tabs as $key=>$label) echo '<a class="nav-tab '.($tab===$key?'nav-tab-active':'').'" href="'.esc_url($this->page_url($key)).'">'.esc_html($label).'</a>'; echo '</nav>';
        if (isset($_GET['mnbs_sms_notice'])) echo '<div class="notice notice-'.(sanitize_key($_GET['mnbs_sms_notice'])==='success'?'success':'error').' is-dismissible"><p>'.esc_html(isset($_GET['mnbs_sms_message'])?rawurldecode(sanitize_text_field(wp_unslash($_GET['mnbs_sms_message']))):'').'</p></div>';
        if ($tab==='settings') $this->render_settings(); elseif ($tab==='templates') $this->render_templates(); elseif ($tab==='recovery') $this->render_recovery(); elseif ($tab==='manual') $this->render_manual(); elseif ($tab==='logs') $this->render_logs(); else $this->render_dashboard(); echo '</div>';
    }
    private function panel_start($title) { echo '<div class="mnbs-panel" style="background:#fff;border:1px solid #dcdcde;border-radius:10px;padding:22px;margin-top:18px;max-width:1200px"><h2>'.esc_html($title).'</h2>'; }
    private function render_dashboard() {
        global $wpdb; $total=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$this->logs}"); $sent=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$this->logs} WHERE status='accepted'"); $failed=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$this->logs} WHERE status='failed'"); $delivered=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$this->logs} WHERE delivery_status='delivered'"); $s=$this->settings();
        $currency = function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : get_option('woocommerce_currency', '');
        $estimated_cost = $sent * (float) $s['sms_unit_cost'];
        echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:14px;max-width:1200px;margin-top:18px">'; foreach(array('Total SMS'=>$total,'Gateway Accepted'=>$sent,'Delivered (DLR)'=>$delivered,'Failed'=>$failed,'Estimated Cost ('.($currency ? $currency : 'store currency').')'=>($currency ? $currency.' ' : '').number_format($estimated_cost,2),'OTP '.(empty($s['otp_enabled'])?'Disabled':'Enabled')=>empty($s['otp_enabled'])?'Off':'On') as $label=>$value) echo '<div style="background:#fff;border:1px solid #dcdcde;border-radius:10px;padding:22px"><strong style="font-size:26px">'.esc_html((string)$value).'</strong><p>'.esc_html($label).'</p></div>'; echo '</div>';
        $this->panel_start('Module Status'); echo '<p>Gateway: <strong>'.(empty($s['enabled'])?'Not configured / Disabled':'Enabled (test required)').'</strong></p><p>Checkout OTP: <strong>'.(empty($s['otp_enabled'])?'Disabled':'Enabled').'</strong></p><p>Order status SMS: configured separately in SMS Templates. All automated events are off by default to prevent unexpected SMS charges.</p><p><a class="button button-primary" href="'.esc_url($this->page_url('settings')).'">Configure Gateway</a> <a class="button" href="'.esc_url($this->page_url('templates')).'">Configure Templates</a></p></div>';
    }
    private function render_settings() {
        $s=$this->settings(); $auth=$this->decrypt(isset($s['auth_value'])?$s['auth_value']:'');
        $this->panel_start('Custom HTTPS SMS Gateway'); echo '<p>Use your SMS provider API endpoint and its documented JSON request format. Credentials are encrypted in the WordPress database. The gateway is disabled by default.</p><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">'; wp_nonce_field('mnbs_sms_save'); echo '<input type="hidden" name="action" value="mnbs_sms_save"/><table class="form-table"><tr><th>Enable gateway</th><td><input type="hidden" name="enabled" value="0"><label><input type="checkbox" name="enabled" value="1" '.checked($s['enabled'],1,false).'> Enable SMS sending</label></td></tr><tr><th>HTTPS API Endpoint</th><td><input class="regular-text" type="url" name="endpoint" value="'.esc_attr($s['endpoint']).'" placeholder="https://api.provider.com/send" required></td></tr><tr><th>HTTP Method</th><td><select name="method"><option '.selected($s['method'],'POST',false).'>POST</option><option '.selected($s['method'],'GET',false).'>GET</option></select></td></tr><tr><th>Authorization Header</th><td><input class="regular-text" name="auth_header" value="'.esc_attr($s['auth_header']).'" placeholder="Authorization"></td></tr><tr><th>API Token / Secret</th><td><input class="regular-text" type="password" name="auth_value" value="" autocomplete="new-password" placeholder="'.($auth?'Saved — leave blank to keep current':'Enter API token').'"></td></tr><tr><th>Sender ID</th><td><input class="regular-text" name="sender_id" value="'.esc_attr($s['sender_id']).'"></td></tr><tr><th>JSON Body Template</th><td><textarea name="body_template" rows="5" class="large-text code">'.esc_textarea($s['body_template']).'</textarea><p class="description">Placeholders: {{phone}}, {{message}}, {{sender_id}}. Configure the JSON keys according to your provider documentation.</p></td></tr></table><p><button class="button button-primary">Save Gateway Settings</button></p></form></div>';
        $dlr_secret=$this->decrypt(isset($s['dlr_secret'])?$s['dlr_secret']:'');
        $this->panel_start('Delivery Receipts, SMS Credit & Automatic Recovery');
        echo '<p><strong>Delivery Receipt Webhook URL:</strong> <code>'.esc_html(admin_url('admin-post.php?action=mnbs_sms_dlr')).'</code></p>';
        echo '<p>Configure your SMS provider to POST message_id and status (delivered/failed) with the token query parameter. This is provider-dependent; only enable it if your gateway supports DLR callbacks.</p>';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">'; wp_nonce_field('mnbs_sms_save'); echo '<input type="hidden" name="action" value="mnbs_sms_save">';
        echo '<table class="form-table"><tr><th>DLR Shared Secret</th><td><input class="regular-text" type="password" name="dlr_secret" value="" placeholder="'.($dlr_secret?'Saved — leave blank to keep':'Set a long random secret').'"></td></tr><tr><th>Gateway Message ID JSON Path</th><td><input class="regular-text" name="message_id_path" value="'.esc_attr($s['message_id_path']).'"></td></tr><tr><th>Credit Balance HTTPS Endpoint</th><td><input class="large-text" type="url" name="credit_endpoint" value="'.esc_attr($s['credit_endpoint']).'"></td></tr><tr><th>Credit Balance JSON Path</th><td><input class="regular-text" name="credit_balance_path" value="'.esc_attr($s['credit_balance_path']).'"></td></tr><tr><th>Cost per SMS (optional)</th><td><input type="number" min="0" step="0.001" name="sms_unit_cost" value="'.esc_attr($s['sms_unit_cost']).'"> <span class="description">Used only for an estimated local cost, not provider billing.</span></td></tr><tr><th>Automatic Abandoned Checkout SMS</th><td><label><input type="checkbox" name="auto_recovery_enabled" value="1" '.checked($s['auto_recovery_enabled'],1,false).'> Enable automatic recovery SMS for consented abandoned checkouts only</label><p>Delay after last activity (minutes): <input type="number" min="15" max="1440" name="auto_recovery_delay" value="'.absint($s['auto_recovery_delay']).'"></p></td></tr></table><p><button class="button button-primary">Save Delivery & Recovery Settings</button></p></form>';
        $snapshot=get_option('mnbs_sms_credit_snapshot',array());
        if (!empty($snapshot['balance'])) echo '<p><strong>Last reported provider balance:</strong> '.esc_html($snapshot['balance']).' <small>'.esc_html($snapshot['checked_at']).'</small></p>';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">'; wp_nonce_field('mnbs_sms_refresh_balance'); echo '<input type="hidden" name="action" value="mnbs_sms_refresh_balance"><button class="button">Refresh SMS Credit Balance</button></form></div>';
        $this->panel_start('Test SMS Gateway'); echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">'; wp_nonce_field('mnbs_sms_test'); echo '<input type="hidden" name="action" value="mnbs_sms_test"><input type="tel" name="phone" required placeholder="01XXXXXXXXX" class="regular-text"> <button class="button">Send Test SMS</button></form></div>';
        $this->panel_start('Checkout OTP'); echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">'; wp_nonce_field('mnbs_sms_save'); echo '<input type="hidden" name="action" value="mnbs_sms_save"><input type="hidden" name="endpoint" value="'.esc_attr($s['endpoint']).'"><input type="hidden" name="method" value="'.esc_attr($s['method']).'"><input type="hidden" name="auth_header" value="'.esc_attr($s['auth_header']).'"><input type="hidden" name="sender_id" value="'.esc_attr($s['sender_id']).'"><input type="hidden" name="body_template" value="'.esc_attr($s['body_template']).'"><input type="hidden" name="enabled" value="'.absint($s['enabled']).'"><input type="hidden" name="otp_enabled" value="0"><input type="hidden" name="otp_required" value="0"><label><input type="checkbox" name="otp_enabled" value="1" '.checked($s['otp_enabled'],1,false).'> Enable OTP widget on WooCommerce checkout</label><br><label><input type="checkbox" name="otp_required" value="1" '.checked($s['otp_required'],1,false).'> Require OTP verification before order placement</label><p>OTP expiry (2–15 minutes): <input type="number" min="2" max="15" name="otp_expiry" value="'.absint($s['otp_expiry']).'"> &nbsp; OTP length (4–8 digits): <input type="number" min="4" max="8" name="otp_length" value="'.absint($s['otp_length']).'"></p><p class="description">OTP is optional and disabled by default. Test the gateway before enabling it. Required OTP currently validates the standard WooCommerce checkout hooks; confirm compatibility with custom checkout builders before enforcing it.</p><button class="button button-primary">Save OTP Settings</button></form></div>';
    }
    private function render_templates() {
        $s=$this->settings(); $labels=array('pending'=>'Pending / Order Confirmation','on-hold'=>'On Hold','processing'=>'Processing','completed'=>'Completed','shipped'=>'Shipped (custom status)','delivered'=>'Delivered (custom status)','returned'=>'Returned (custom status)','refunded'=>'Refunded','cancelled'=>'Cancelled'); $this->panel_start('Order Status SMS Templates'); echo '<p>Automated SMS is sent only for checked events. Shipped and delivered can be triggered after a matching WooCommerce status transition; map your workflow accordingly.</p><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">'; wp_nonce_field('mnbs_sms_save'); echo '<input type="hidden" name="action" value="mnbs_sms_save"><input type="hidden" name="endpoint" value="'.esc_attr($s['endpoint']).'"><input type="hidden" name="method" value="'.esc_attr($s['method']).'"><input type="hidden" name="auth_header" value="'.esc_attr($s['auth_header']).'"><input type="hidden" name="sender_id" value="'.esc_attr($s['sender_id']).'"><input type="hidden" name="body_template" value="'.esc_attr($s['body_template']).'"><input type="hidden" name="enabled" value="'.absint($s['enabled']).'"><input type="hidden" name="otp_enabled" value="'.absint($s['otp_enabled']).'"><input type="hidden" name="otp_required" value="'.absint($s['otp_required']).'"><input type="hidden" name="otp_expiry" value="'.absint($s['otp_expiry']).'"><input type="hidden" name="otp_length" value="'.absint($s['otp_length']).'">';
        foreach($labels as $key=>$label) echo '<p><input type="hidden" name="events['.esc_attr($key).']" value="0"><label><input type="checkbox" name="events['.esc_attr($key).']" value="1" '.checked(!empty($s['events'][$key]),true,false).'> <strong>'.esc_html($label).'</strong></label><br><textarea class="large-text" rows="2" name="templates['.esc_attr($key).']">'.esc_textarea($s['templates'][$key]).'</textarea></p>';
        echo '<p><strong>Checkout OTP Template</strong><br><textarea class="large-text" rows=2 name="templates[otp]">'.esc_textarea($s['templates']['otp']).'</textarea></p><p><strong>Incomplete Checkout Recovery Template</strong><br><textarea class="large-text" rows=2 name="templates[recovery]">'.esc_textarea($s['templates']['recovery']).'</textarea></p><p class="description">Placeholders: {{site_name}}, {{order_id}}, {{customer_name}}, {{tracking_id}}, {{total}}, {{otp}}, {{minutes}}.</p><p><button class="button button-primary">Save Templates</button></p></form></div>';
    }
    private function render_recovery() {
        global $wpdb; $table=$wpdb->prefix.'mnbs_abandoned';
        $exists=$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table));
        $rows=$exists?$wpdb->get_results("SELECT id,customer_name,phone,cart_total,currency,updated_at FROM {$table} WHERE consent=1 AND status='abandoned' AND phone<>'' ORDER BY updated_at DESC LIMIT 100"):array();
        $this->panel_start('Consent-based Incomplete Checkout Recovery');
        echo '<p>Only records with recorded customer consent are listed here. Sending is manual; no recovery SMS is sent automatically.</p><table class="widefat striped"><thead><tr><th>Last Activity</th><th>Customer</th><th>Phone</th><th>Cart Total</th><th>Action</th></tr></thead><tbody>';
        if (!$rows) echo '<tr><td colspan="5">No consented incomplete checkout records available.</td></tr>';
        foreach((array)$rows as $r) {
            $url=wp_nonce_url(add_query_arg(array('action'=>'mnbs_sms_recovery','id'=>$r->id),admin_url('admin-post.php')),'mnbs_sms_recovery_'.$r->id);
            echo '<tr><td>'.esc_html($r->updated_at).'</td><td>'.esc_html($r->customer_name).'</td><td>'.esc_html($r->phone).'</td><td>'.esc_html($r->currency.' '.number_format((float)$r->cart_total,2)).'</td><td><a class="button" href="'.esc_url($url).'">Send Recovery SMS</a></td></tr>';
        }
        echo '</tbody></table></div>';
    }
    public function send_recovery_sms() {
        if (!current_user_can('manage_woocommerce')) wp_die('Unauthorized',403);
        $id=isset($_GET['id'])?absint($_GET['id']):0; check_admin_referer('mnbs_sms_recovery_'.$id);
        global $wpdb; $table=$wpdb->prefix.'mnbs_abandoned';
        $row=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id=%d AND consent=1 AND status='abandoned'",$id));
        if (!$row || !$row->phone) $this->redirect_notice('error','No consented incomplete checkout record with a phone number was found.','recovery');
        $s=$this->settings(); $message=$this->replace_tokens($s['templates']['recovery'],array('site_name'=>get_bloginfo('name'),'customer_name'=>$row->customer_name));
        $result=$this->send_sms($row->phone,$message,'incomplete_recovery',0);
        $this->redirect_notice(is_wp_error($result)?'error':'success',is_wp_error($result)?$result->get_error_message():'Recovery SMS request was accepted by the configured gateway (delivery is not independently confirmed).','recovery');
    }
    private function render_manual() { $this->panel_start('Send Manual SMS'); echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">'; wp_nonce_field('mnbs_sms_manual'); echo '<input type="hidden" name="action" value="mnbs_sms_manual"><p><label>Mobile Number<br><input type="tel" name="phone" class="regular-text" placeholder="01XXXXXXXXX" required></label></p><p><label>Message<br><textarea name="message" class="large-text" rows="4" maxlength="1200" required></textarea></label></p><p><button class="button button-primary">Send SMS</button></p></form></div>'; }
    private function render_logs() {
        global $wpdb; $rows=$wpdb->get_results("SELECT * FROM {$this->logs} ORDER BY id DESC LIMIT 100"); $this->panel_start('Latest 100 SMS Records'); echo '<table class="widefat striped"><thead><tr><th>Date</th><th>Phone</th><th>Event</th><th>Order</th><th>Message</th><th>Gateway Status</th><th>Delivery Receipt</th><th>Response</th><th>Action</th></tr></thead><tbody>';
        if (!$rows) echo '<tr><td colspan="9">No SMS records yet.</td></tr>'; foreach((array)$rows as $r) { $retry=$r->status==='failed'?'<a href="'.esc_url(wp_nonce_url(add_query_arg(array('action'=>'mnbs_sms_retry','id'=>$r->id),admin_url('admin-post.php')),'mnbs_sms_retry_'.$r->id)).'">Retry</a>':'—'; echo '<tr><td>'.esc_html($r->created_at).'</td><td>'.esc_html($r->phone).'</td><td>'.esc_html($r->event_type).'</td><td>'.($r->order_id?'#'.absint($r->order_id):'—').'</td><td>'.esc_html(wp_trim_words($r->message,12)).'</td><td>'.esc_html(ucfirst($r->status)).'</td><td>'.esc_html(ucfirst(isset($r->delivery_status)?$r->delivery_status:'unknown')).'</td><td>'.esc_html(wp_trim_words($r->response,12)).'</td><td>'.$retry.'</td></tr>'; }
        echo '</tbody></table></div>';
    }
}
