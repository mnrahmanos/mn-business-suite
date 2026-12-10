<?php
if (!defined('ABSPATH')) exit;

/** Fraud screening module. Scores are advisory only; no order is cancelled automatically. */
class MNBS_Fraud {
    private static $instance = null;
    private $table;
    public static function instance() {
        if (null === self::$instance) self::$instance = new self();
        return self::$instance;
    }
    private function __construct() {
        global $wpdb;
        $this->table = $wpdb->prefix . 'mnbs_fraud_checks';
        add_action('admin_menu', array($this, 'admin_menu'), 30);
        add_action('woocommerce_checkout_order_processed', array($this, 'scan_order'), 30, 3);
        add_action('woocommerce_order_status_changed', array($this, 'rescan_status_change'), 30, 4);
        add_action('admin_post_mnbs_fraud_action', array($this, 'handle_action'));
        add_action('admin_post_mnbs_fraud_blacklist_add', array($this, 'add_blacklist'));
        add_action('admin_post_mnbs_fraud_blacklist_delete', array($this, 'delete_blacklist'));
    }
    public static function install() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = $wpdb->prefix . 'mnbs_fraud_checks';
        $charset = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE $table (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            order_id bigint(20) unsigned NOT NULL,
            phone_hash char(64) NOT NULL DEFAULT '',
            email_hash char(64) NOT NULL DEFAULT '',
            address_hash char(64) NOT NULL DEFAULT '',
            ip_hash char(64) NOT NULL DEFAULT '',
            risk_score smallint(5) unsigned NOT NULL DEFAULT 0,
            risk_level varchar(12) NOT NULL DEFAULT 'low',
            flags longtext NULL,
            review_status varchar(20) NOT NULL DEFAULT 'new',
            verification_history longtext NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY order_id (order_id),
            KEY phone_hash (phone_hash),
            KEY risk_level (risk_level),
            KEY review_status (review_status),
            KEY updated_at (updated_at)
        ) $charset;";
        dbDelta($sql);
    }
    public function admin_menu() {
        $bn = $this->lang() === 'bn';
        add_submenu_page('mnbs-dashboard', $bn ? 'Fraud Check' : 'Fraud Check', $bn ? 'জাল অর্ডার সুরক্ষা' : 'Fraud Protection', 'manage_woocommerce', 'mnbs-fraud', array($this, 'render_page'));
    }
    private function lang() {
        $lang = get_user_meta(get_current_user_id(), 'mnbs_admin_language', true);
        if (isset($_GET['mnbs_language'])) $lang = sanitize_key(wp_unslash($_GET['mnbs_language']));
        return in_array($lang, array('bn','en'), true) ? $lang : 'en';
    }
    private function t($bn, $en) { return $this->lang() === 'bn' ? $bn : $en; }
    private function hash_value($value) {
        $value = strtolower(trim((string)$value));
        $value = preg_replace('/\s+/', ' ', $value);
        return $value === '' ? '' : hash_hmac('sha256', $value, wp_salt('auth'));
    }
    public function scan_order($order_id, $posted_data = array(), $order = null) {
        if (!function_exists('wc_get_order')) return;
        $order = $order instanceof WC_Order ? $order : wc_get_order($order_id);
        if (!$order) return;
        global $wpdb;
        $phone = preg_replace('/\D+/', '', (string)$order->get_billing_phone());
        $email = strtolower(trim((string)$order->get_billing_email()));
        $address = strtolower(trim(implode(' ', array_filter(array($order->get_billing_address_1(), $order->get_billing_address_2(), $order->get_billing_city(), $order->get_billing_postcode(), $order->get_billing_state(), $order->get_billing_country())))));
        $ip = (string)$order->get_customer_ip_address();
        $ph = $this->hash_value($phone); $eh = $this->hash_value($email); $ah = $this->hash_value($address); $ih = $this->hash_value($ip);
        $score = 0; $flags = array();
        $blacklist = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}mnbs_fraud_blacklist WHERE value_hash IN (%s,%s,%s)", $ph ?: '-', $eh ?: '-', $ah ?: '-'));
        if ($blacklist) { $score += 70; $flags[] = 'Matched blacklist'; }
        $prior = wc_get_orders(array('limit'=>100, 'return'=>'objects', 'exclude'=>array($order_id), 'date_created'=>'>' . (time() - 90 * DAY_IN_SECONDS), 'orderby'=>'date', 'order'=>'DESC'));
        $same_phone = 0; $bad_history = 0; $success = 0; $history_total = 0; $duplicate = false;
        foreach ($prior as $old) {
            if (!$old instanceof WC_Order) continue;
            $history_total++;
            if ($old->get_status() === 'completed') $success++;
            if (in_array($old->get_status(), array('cancelled','refunded','failed'), true)) $bad_history++;
            $old_phone = preg_replace('/\D+/', '', (string)$old->get_billing_phone());
            if ($phone && $old_phone === $phone) $same_phone++;
            $same_total = abs((float)$old->get_total() - (float)$order->get_total()) < 0.01;
            $old_created = $old->get_date_created(); $new_created = $order->get_date_created();
            if ($phone && $old_phone === $phone && $same_total && $old_created && $new_created && abs($new_created->getTimestamp()-$old_created->getTimestamp()) <= 900) $duplicate = true;
        }
        if ($same_phone >= 2) { $score += 15; $flags[] = 'Repeated phone number'; }
        if ($ah) {
            $same_address = 0;
            foreach ($prior as $old) {
                $oa = strtolower(trim(implode(' ', array_filter(array($old->get_billing_address_1(),$old->get_billing_address_2(),$old->get_billing_city(),$old->get_billing_postcode(),$old->get_billing_state(),$old->get_billing_country())))));
                if ($oa && $this->hash_value($oa) === $ah) $same_address++;
            }
            if ($same_address >= 2) { $score += 10; $flags[] = 'Repeated delivery address'; }
        }
        if ($ih) {
            $ip_count = (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$this->table} WHERE ip_hash=%s AND order_id<>%d AND created_at >= %s", $ih, $order_id, gmdate('Y-m-d H:i:s', time()-86400)));
            if ($ip_count >= 3) { $score += 10; $flags[] = 'Multiple orders from same network address (24h)'; }
        }
        if ($bad_history > 0) { $score += min(25, $bad_history * 10); $flags[] = 'Previous cancelled/refunded/failed orders: '.$bad_history; }
        if ($duplicate) { $score += 30; $flags[] = 'Possible duplicate order within 15 minutes'; }
        // Delivery ratio is a transparent WooCommerce outcome proxy until a courier API is connected.
        if ($history_total >= 3) {
            $ratio = ($success / $history_total) * 100;
            if ($ratio < 40) { $score += 15; $flags[] = 'Low completed-order ratio: '.round($ratio).'%'; }
        }
        $score = min(100, $score);
        $level = $score >= 60 ? 'high' : ($score >= 30 ? 'medium' : 'low');
        $existing = $wpdb->get_row($wpdb->prepare("SELECT review_status, verification_history, risk_score FROM {$this->table} WHERE order_id=%d", $order_id));
        $review = $existing ? $existing->review_status : 'new';
        $history = $existing ? $existing->verification_history : wp_json_encode(array());
        $now = current_time('mysql', true);
        $wpdb->replace($this->table, array('order_id'=>$order_id,'phone_hash'=>$ph,'email_hash'=>$eh,'address_hash'=>$ah,'ip_hash'=>$ih,'risk_score'=>$score,'risk_level'=>$level,'flags'=>wp_json_encode($flags),'review_status'=>$review,'verification_history'=>$history,'created_at'=>$now,'updated_at'=>$now), array('%d','%s','%s','%s','%s','%d','%s','%s','%s','%s','%s'));
        $order->update_meta_data('_mnbs_fraud_score', $score);
        $order->update_meta_data('_mnbs_fraud_level', $level);
        $order->update_meta_data('_mnbs_fraud_flags', $flags);
        $order->save();
        if ($level === 'high' && (!$existing || (int)$existing->risk_score < 60)) {
            $subject = sprintf('[%s] High-risk order detected: #%d', wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES), $order_id);
            $message = sprintf("A high-risk order was detected. Order: #%d\nRisk score: %d/100\nSignals: %s\nNo automatic cancellation was performed. Please review it in MN Business Suite → Fraud Protection.", $order_id, $score, implode(', ', $flags));
            wp_mail(get_option('admin_email'), $subject, $message);
        }
    }
    public function rescan_status_change($order_id, $old_status, $new_status, $order) {
        if ($order instanceof WC_Order && !get_post_meta($order_id, '_mnbs_fraud_score', true)) $this->scan_order($order_id, array(), $order);
    }
    public function handle_action() {
        if (!current_user_can('manage_woocommerce')) wp_die('Unauthorized',403);
        $id = isset($_POST['order_id']) ? absint($_POST['order_id']) : 0;
        check_admin_referer('mnbs_fraud_action_'.$id);
        global $wpdb;
        $task = isset($_POST['fraud_task']) ? sanitize_key(wp_unslash($_POST['fraud_task'])) : '';
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->table} WHERE order_id=%d",$id));
        if (!$row) wp_die('Fraud record not found.');
        $history = json_decode((string)$row->verification_history, true); if (!is_array($history)) $history=array();
        $note = isset($_POST['review_note']) ? sanitize_textarea_field(wp_unslash($_POST['review_note'])) : '';
        if ($task === 'verified') { $status='verified'; $history[] = array('action'=>'Manually verified','user'=>get_current_user_id(),'note'=>$note,'at'=>current_time('mysql')); }
        elseif ($task === 'review') { $status='review'; $history[] = array('action'=>'Marked for manual review','user'=>get_current_user_id(),'note'=>$note,'at'=>current_time('mysql')); }
        elseif ($task === 'hold') {
            $status='hold';
            $order = wc_get_order($id);
            if ($order && !$order->has_status(array('completed','cancelled','refunded','on-hold'))) {
                // Save the exact prior state; never guess a workflow status on release.
                $previous_status = $order->get_status();
                $order->update_meta_data('_mnbs_fraud_previous_status', $previous_status);
                $order->save();
                $order->update_status('on-hold', 'MN Business Fraud Protection: manual admin hold.');
                $history[] = array('action'=>'Order placed on hold by admin','previous_status'=>$previous_status,'user'=>get_current_user_id(),'note'=>$note,'at'=>current_time('mysql'));
            } elseif ($order && $order->has_status('on-hold')) {
                $history[] = array('action'=>'Order was already on-hold; fraud review marked hold','user'=>get_current_user_id(),'note'=>$note,'at'=>current_time('mysql'));
            } else {
                $status = $row->review_status;
                $history[] = array('action'=>'Hold not applied: order unavailable or terminal','user'=>get_current_user_id(),'note'=>$note,'at'=>current_time('mysql'));
            }
        } elseif ($task === 'release') {
            $status='verified';
            $order = wc_get_order($id);
            if ($order && $order->has_status('on-hold')) {
                $previous_status = sanitize_key((string)$order->get_meta('_mnbs_fraud_previous_status', true));
                if (in_array($previous_status, array('pending','processing'), true)) {
                    $order->delete_meta_data('_mnbs_fraud_previous_status');
                    $order->save();
                    $order->update_status($previous_status, 'MN Business Fraud Protection: manual hold released by admin.');
                    $history[] = array('action'=>'Manual hold released; previous status restored','restored_status'=>$previous_status,'user'=>get_current_user_id(),'note'=>$note,'at'=>current_time('mysql'));
                } else {
                    $status='hold';
                    $history[] = array('action'=>'Release not applied: previous status unavailable; select a WooCommerce status manually','user'=>get_current_user_id(),'note'=>$note,'at'=>current_time('mysql'));
                }
            } else {
                $history[] = array('action'=>'Fraud review released; WooCommerce order status unchanged','user'=>get_current_user_id(),'note'=>$note,'at'=>current_time('mysql'));
            }
        }
        else { wp_die('Invalid action.'); }
        $wpdb->update($this->table,array('review_status'=>$status,'verification_history'=>wp_json_encode($history),'updated_at'=>current_time('mysql',true)),array('order_id'=>$id),array('%s','%s','%s'),array('%d'));
        wp_safe_redirect(add_query_arg(array('page'=>'mnbs-fraud','fraud_updated'=>'1'),admin_url('admin.php'))); exit;
    }
    public function add_blacklist() {
        if (!current_user_can('manage_woocommerce')) wp_die('Unauthorized',403);
        check_admin_referer('mnbs_fraud_blacklist_add');
        global $wpdb;
        $type = isset($_POST['type']) ? sanitize_key(wp_unslash($_POST['type'])) : 'phone';
        $value = isset($_POST['value']) ? sanitize_text_field(wp_unslash($_POST['value'])) : '';
        $reason = isset($_POST['reason']) ? sanitize_text_field(wp_unslash($_POST['reason'])) : '';
        if ($value && in_array($type,array('phone','email','address'),true)) {
            $wpdb->insert($wpdb->prefix.'mnbs_fraud_blacklist',array('type'=>$type,'value_hash'=>$this->hash_value($type==='phone'?preg_replace('/\D+/','',$value):$value),'reason'=>$reason,'created_by'=>get_current_user_id(),'created_at'=>current_time('mysql',true)),array('%s','%s','%s','%d','%s'));
        }
        wp_safe_redirect(add_query_arg(array('page'=>'mnbs-fraud','tab'=>'blacklist','fraud_updated'=>'1'),admin_url('admin.php'))); exit;
    }
    public function delete_blacklist() {
        if (!current_user_can('manage_woocommerce')) wp_die('Unauthorized',403);
        $id=isset($_GET['id'])?absint($_GET['id']):0; check_admin_referer('mnbs_fraud_blacklist_delete_'.$id);
        global $wpdb; $wpdb->delete($wpdb->prefix.'mnbs_fraud_blacklist',array('id'=>$id),array('%d'));
        wp_safe_redirect(add_query_arg(array('page'=>'mnbs-fraud','tab'=>'blacklist'),admin_url('admin.php'))); exit;
    }
    public function render_page() {
        if (!current_user_can('manage_woocommerce')) return;
        global $wpdb;
        $rows=$wpdb->get_results("SELECT * FROM {$this->table} ORDER BY updated_at DESC LIMIT 100");
        $blacklist=$wpdb->get_results("SELECT * FROM {$wpdb->prefix}mnbs_fraud_blacklist ORDER BY created_at DESC LIMIT 100");
        $high=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$this->table} WHERE risk_level='high'");
        $medium=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$this->table} WHERE risk_level='medium'");
        $review=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$this->table} WHERE review_status IN ('new','review','hold')");
        $tab=isset($_GET['tab'])?sanitize_key(wp_unslash($_GET['tab'])):'orders';
        $lang=$this->lang();
        echo '<div class="wrap mnbs-fraud-wrap"><h1>'.esc_html($this->t('Fraud Check & Fake Order Protection','Fraud Check & Fake Order Protection')).'</h1>';
        echo '<form method="get" class="mnbs-fraud-lang"><input type="hidden" name="page" value="mnbs-fraud"><label>'.esc_html($this->t('ভাষা','Language')).'</label> <select name="mnbs_language"><option value="en" '.selected($lang,'en',false).'>English</option><option value="bn" '.selected($lang,'bn',false).'>বাংলা</option></select> <button class="button button-primary">'.esc_html($this->t('প্রয়োগ করুন','Apply')).'</button></form>';
        echo '<style>.mnbs-fraud-wrap{max-width:1500px}.mnbs-fraud-cards{display:grid;grid-template-columns:repeat(4,minmax(150px,1fr));gap:14px;margin:18px 0}.mnbs-fraud-card,.mnbs-fraud-panel{background:#fff;border:1px solid #dce3ed;border-radius:12px;padding:18px;box-shadow:0 2px 8px rgba(20,40,70,.04)}.mnbs-fraud-card strong{font-size:26px;display:block}.mnbs-fraud-card span{color:#64748b}.mnbs-fraud-tabs{display:flex;gap:8px;margin:18px 0}.mnbs-fraud-tabs a{padding:10px 15px;border:1px solid #d5dfec;border-radius:8px;text-decoration:none;background:#fff}.mnbs-fraud-tabs a.active{background:#245b91;color:#fff}.mnbs-fraud-table{width:100%;border-collapse:collapse}.mnbs-fraud-table th,.mnbs-fraud-table td{padding:12px;border-bottom:1px solid #e5eaf1;text-align:left;vertical-align:top}.mnbs-fraud-table th{background:#f1f5fb}.mnbs-risk{font-weight:700;border-radius:20px;padding:4px 10px;display:inline-block}.mnbs-low{background:#e8f7ef;color:#087b45}.mnbs-medium{background:#fff5df;color:#946200}.mnbs-high{background:#fff0f0;color:#bd2735}.mnbs-fraud-form input,.mnbs-fraud-form select{min-height:36px;margin:4px 8px 4px 0}.mnbs-fraud-note{color:#58677a;background:#f7f9fc;padding:12px;border-left:3px solid #365ce8}.mnbs-fraud-actions form{display:inline-block;margin:2px}@media(max-width:900px){.mnbs-fraud-cards{grid-template-columns:repeat(2,1fr)}.mnbs-fraud-table{min-width:950px}.mnbs-fraud-scroll{overflow:auto}}</style>';
        echo '<div class="mnbs-fraud-cards"><div class="mnbs-fraud-card"><span>'.$this->t('High Risk','High Risk').'</span><strong>'.number_format_i18n($high).'</strong></div><div class="mnbs-fraud-card"><span>'.$this->t('Medium Risk','Medium Risk').'</span><strong>'.number_format_i18n($medium).'</strong></div><div class="mnbs-fraud-card"><span>'.$this->t('Manual Review Queue','Manual Review Queue').'</span><strong>'.number_format_i18n($review).'</strong></div><div class="mnbs-fraud-card"><span>'.$this->t('Blacklist Entries','Blacklist Entries').'</span><strong>'.number_format_i18n(count($blacklist)).'</strong></div></div>';
        echo '<nav class="mnbs-fraud-tabs"><a class="'.($tab==='orders'?'active':'').'" href="'.esc_url(admin_url('admin.php?page=mnbs-fraud&tab=orders')).'">'.$this->t('ঝুঁকিপূর্ণ অর্ডার','Risky Orders').'</a><a class="'.($tab==='blacklist'?'active':'').'" href="'.esc_url(admin_url('admin.php?page=mnbs-fraud&tab=blacklist')).'">'.$this->t('ব্ল্যাকলিস্ট','Blacklist Management').'</a></nav>';
        if ($tab==='blacklist') {
            echo '<div class="mnbs-fraud-panel"><h2>'.$this->t('Add to Blacklist','Add to Blacklist').'</h2><form class="mnbs-fraud-form" method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="mnbs_fraud_blacklist_add">'; wp_nonce_field('mnbs_fraud_blacklist_add');
            echo '<select name="type"><option value="phone">Phone</option><option value="email">Email</option><option value="address">Address</option></select><input required name="value" placeholder="Phone / Email / Address"><input name="reason" placeholder="Reason"><button class="button button-primary">'.$this->t('Add Entry','Add Entry').'</button></form><div class="mnbs-fraud-scroll"><table class="mnbs-fraud-table"><thead><tr><th>ID</th><th>Type</th><th>Reason</th><th>Added</th><th>Action</th></tr></thead><tbody>';
            foreach($blacklist as $b){$del=wp_nonce_url(add_query_arg(array('action'=>'mnbs_fraud_blacklist_delete','id'=>$b->id),admin_url('admin-post.php')),'mnbs_fraud_blacklist_delete_'.$b->id);echo '<tr><td>'.(int)$b->id.'</td><td>'.esc_html($b->type).'</td><td>'.esc_html($b->reason).'</td><td>'.esc_html($b->created_at).'</td><td><a class="button" href="'.esc_url($del).'">'.$this->t('Remove','Remove').'</a></td></tr>';}
            if(!$blacklist)echo '<tr><td colspan="5">'.$this->t('No blacklist entries.','No blacklist entries.').'</td></tr>'; echo '</tbody></table></div></div>';
        } else {
            echo '<div class="mnbs-fraud-note">'.$this->t('Risk score কেবল সতর্কতা। কোনো অর্ডার স্বয়ংক্রিয়ভাবে বাতিল হয় না। Admin চাইলে Manual Review বা Hold করতে পারবেন।','Risk scores are advisory only. Orders are never cancelled automatically. Admins may manually review or place an order on hold.').'</div><div class="mnbs-fraud-panel mnbs-fraud-scroll"><table class="mnbs-fraud-table"><thead><tr><th>Order</th><th>Customer</th><th>Risk Score</th><th>Risk Signals</th><th>Review Status</th><th>Manual Actions</th></tr></thead><tbody>';
            foreach($rows as $r){$order=wc_get_order($r->order_id);if(!$order)continue;$flags=json_decode((string)$r->flags,true);if(!is_array($flags))$flags=array();$level=esc_attr($r->risk_level);echo '<tr><td><a href="'.esc_url($order->get_edit_order_url()).'">#'.(int)$r->order_id.'</a><br>'.esc_html($order->get_date_created()?$order->get_date_created()->date_i18n(get_option('date_format')):'').'</td><td><strong>'.esc_html($order->get_formatted_billing_full_name()?:'—').'</strong><br>'.esc_html($order->get_billing_phone()).'<br>'.esc_html($order->get_billing_email()).'</td><td><strong>'.(int)$r->risk_score.'/100</strong><br><span class="mnbs-risk mnbs-'.$level.'">'.esc_html(strtoupper($level)).'</span></td><td>'.($flags?esc_html(implode(' • ',$flags)):'—').'</td><td>'.esc_html(ucwords(str_replace('_',' ',$r->review_status))).'</td><td class="mnbs-fraud-actions">';
                foreach(array('review'=>'Manual Review','verified'=>'Verify','hold'=>'Place on Hold','release'=>'Release Hold') as $task=>$label){if($task==='release'&&$r->review_status!=='hold')continue;if($task==='hold'&&$r->review_status==='hold')continue;echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="mnbs_fraud_action"><input type="hidden" name="order_id" value="'.(int)$r->order_id.'"><input type="hidden" name="fraud_task" value="'.esc_attr($task).'">';wp_nonce_field('mnbs_fraud_action_'.$r->order_id);echo '<input type="text" name="review_note" placeholder="'.esc_attr($this->t('নোট (ঐচ্ছিক)','Note (optional)')).'" style="max-width:130px">';echo '<button class="button">'.esc_html($this->t($task==='review'?'পর্যালোচনা':($task==='verified'?'যাচাই':($task==='hold'?'হোল্ড':'হোল্ড ছাড়ুন')),$label)).'</button></form>';}
                echo '</td></tr>';}
            if(!$rows)echo '<tr><td colspan="6">'.$this->t('এখনো কোনো Fraud Check record নেই।','No fraud check records yet. New WooCommerce orders will be screened.').'</td></tr>';echo '</tbody></table></div>';
        }
        echo '</div>';
    }
}
