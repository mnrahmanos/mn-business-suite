<?php
if (!defined('ABSPATH')) exit;
/** Google Sheets and WooCommerce data bridge. */
class MNBS_Sheets {
    private static $instance=null; private $option='mnbs_sheets_settings';
    public static function instance(){if(null===self::$instance)self::$instance=new self();return self::$instance;}
    public static function install() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = $wpdb->prefix . 'mnbs_sheets_log';
        $charset = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE $table (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            action varchar(40) NOT NULL,
            object_type varchar(30) NOT NULL DEFAULT '',
            object_id bigint(20) unsigned NOT NULL DEFAULT 0,
            status varchar(20) NOT NULL DEFAULT 'success',
            message text NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY action (action),
            KEY status (status),
            KEY created_at (created_at)
        ) $charset;";
        dbDelta($sql);
    }
    private function __construct(){add_action('admin_menu',array($this,'menu'),99);add_action('admin_post_mnbs_sheets_save',array($this,'save'));add_action('admin_post_mnbs_sheets_connect',array($this,'connect'));add_action('admin_post_mnbs_sheets_oauth',array($this,'oauth'));add_action('admin_post_mnbs_sheets_disconnect',array($this,'disconnect'));add_action('admin_post_mnbs_sheets_sync',array($this,'manual_sync'));add_action('admin_post_mnbs_sheets_csv',array($this,'csv_export'));add_action('admin_post_mnbs_sheets_import',array($this,'csv_import'));add_action('woocommerce_new_order',array($this,'queue_order'),20,1);add_action('woocommerce_order_status_changed',array($this,'queue_order'),20,1);add_action('mnbs_sheets_process_queue',array($this,'process_queue'));if(!wp_next_scheduled('mnbs_sheets_process_queue'))wp_schedule_event(time()+120,'hourly','mnbs_sheets_process_queue');}
    /** Encrypt newly saved OAuth secrets at rest; transparently read legacy plaintext values. */
    private function protect_secret($value){
        $value=(string)$value;
        if($value===''||strpos($value,'enc:v1:')===0||!function_exists('openssl_encrypt'))return $value;
        $key=hash('sha256',wp_salt('auth'),true);$iv=random_bytes(16);
        $cipher=openssl_encrypt($value,'aes-256-cbc',$key,OPENSSL_RAW_DATA,$iv);
        return $cipher===false?$value:'enc:v1:'.base64_encode($iv.$cipher);
    }
    private function reveal_secret($value){
        $value=(string)$value;if(strpos($value,'enc:v1:')!==0)return $value;
        if(!function_exists('openssl_decrypt'))return '';
        $raw=base64_decode(substr($value,7),true);if($raw===false||strlen($raw)<17)return '';
        $key=hash('sha256',wp_salt('auth'),true);$plain=openssl_decrypt(substr($raw,16),'aes-256-cbc',$key,OPENSSL_RAW_DATA,substr($raw,0,16));
        return $plain===false?'':$plain;
    }
    private function csv_safe_value($value){if(is_numeric($value))return $value;$value=(string)$value;if($value!==''&&preg_match('/^[\s\x00-\x1F]*[=+@\-]/u',$value))return "'".$value;return $value;}
    private function safe_sheet_title($name){
        $name=preg_replace('/[\[\]:*?\\\/]/u',' ' ,(string)$name);$name=trim($name);if($name==='')$name='Orders';return function_exists('mb_substr')?mb_substr($name,0,100):substr($name,0,100);
    }
    private function settings(){return wp_parse_args(get_option($this->option,array()),array('client_id'=>'','client_secret'=>'','spreadsheet_id'=>'','sheet_name'=>'Orders','access_token'=>'','refresh_token'=>'','token_expiry'=>0,'sync_enabled'=>0));}
    public function menu(){add_submenu_page('mnbs-dashboard','Google Sheets & WooCommerce','Google Sheets','manage_woocommerce','mnbs-sheets',array($this,'render'));}
    private function log($a,$type='',$id=0,$status='success',$msg=''){global $wpdb;$wpdb->insert($wpdb->prefix.'mnbs_sheets_log',array('action'=>$a,'object_type'=>$type,'object_id'=>absint($id),'status'=>$status,'message'=>sanitize_textarea_field($msg),'created_at'=>current_time('mysql')));}
    public function render(){if(!current_user_can('manage_woocommerce'))wp_die('Unauthorized',403);$s=$this->settings();echo '<div class="wrap"><h1>Google Sheets &amp; WooCommerce Integration</h1><p>OAuth connection and one-way export/synchronization from WooCommerce to Google Sheets.</p><h2>Google API Settings</h2><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';wp_nonce_field('mnbs_sheets_save');echo '<input type="hidden" name="action" value="mnbs_sheets_save"><table class="form-table"><tr><th>OAuth Client ID</th><td><input class="regular-text" name="client_id" value="'.esc_attr($s['client_id']).'"></td></tr><tr><th>OAuth Client Secret</th><td><input class="regular-text" type="password" name="client_secret" value="" placeholder="'.($s['client_secret']?'Saved — leave blank to keep current secret':'Enter client secret').'" autocomplete="new-password"></td></tr><tr><th>Spreadsheet ID</th><td><input class="regular-text" name="spreadsheet_id" value="'.esc_attr($s['spreadsheet_id']).'"></td></tr><tr><th>Sheet Tab Name</th><td><input name="sheet_name" value="'.esc_attr($s['sheet_name']).'"></td></tr><tr><th>Automatic Sync</th><td><label><input type="checkbox" name="sync_enabled" value="1" '.checked($s['sync_enabled'],1,false).'> Enable hourly queued order sync</label></td></tr></table><p><button class="button button-primary">Save Settings</button></p></form><p><strong>OAuth Redirect URI:</strong> <code>'.esc_html(admin_url('admin-post.php?action=mnbs_sheets_oauth')).'</code></p><p>Connection: <strong>'.($s['refresh_token']?'Connected':'Not connected').'</strong></p><form style="display:inline" method="post" action="'.esc_url(admin_url('admin-post.php')).'">';wp_nonce_field('mnbs_sheets_connect');echo '<input type="hidden" name="action" value="mnbs_sheets_connect"><button class="button">Connect Google Account</button></form> <form style="display:inline" method="post" action="'.esc_url(admin_url('admin-post.php')).'">';wp_nonce_field('mnbs_sheets_disconnect');echo '<input type="hidden" name="action" value="mnbs_sheets_disconnect"><button class="button">Disconnect</button></form><hr><h2>Manual Sync / Export</h2><p>';foreach(array('orders'=>'Orders','products'=>'Products','customers'=>'Customers','sales'=>'Sales Report') as $k=>$v){echo '<a class="button" style="margin-right:6px" href="'.esc_url(wp_nonce_url(admin_url('admin-post.php?action=mnbs_sheets_sync&type='.$k),'mnbs_sheets_sync_'.$k)).'">Sync '.$v.' to Sheets</a>'; }echo '</p><h2>CSV Tools</h2><p>';foreach(array('orders'=>'Orders','products'=>'Products','customers'=>'Customers','sales'=>'Sales Report') as $k=>$v)echo '<a class="button" href="'.esc_url(wp_nonce_url(admin_url('admin-post.php?action=mnbs_sheets_csv&type='.$k),'mnbs_sheets_csv_'.$k)).'">Export '.$v.' CSV</a> ';echo '</p><form method="post" enctype="multipart/form-data" action="'.esc_url(admin_url('admin-post.php')).'">';wp_nonce_field('mnbs_sheets_import');echo '<input type="hidden" name="action" value="mnbs_sheets_import"><h3>Import Products CSV</h3><input type="file" name="csv" accept=".csv" required> <button class="button">Import / Update by SKU</button></form><h2>Recent Sync Logs</h2>';$rows=$GLOBALS['wpdb']->get_results('SELECT * FROM '.$GLOBALS['wpdb']->prefix.'mnbs_sheets_log ORDER BY id DESC LIMIT 30');echo '<table class="widefat striped"><thead><tr><th>Date</th><th>Action</th><th>Object</th><th>Status</th><th>Message</th></tr></thead><tbody>';foreach($rows as $r)echo '<tr><td>'.esc_html($r->created_at).'</td><td>'.esc_html($r->action).'</td><td>'.esc_html($r->object_type.' #'.$r->object_id).'</td><td>'.esc_html($r->status).'</td><td>'.esc_html($r->message).'</td></tr>';echo '</tbody></table></div>';}
    public function save(){if(!current_user_can('manage_woocommerce'))wp_die('Unauthorized',403);check_admin_referer('mnbs_sheets_save');$s=$this->settings();$s['client_id']=sanitize_text_field(wp_unslash($_POST['client_id']??''));$secret=sanitize_text_field(wp_unslash($_POST['client_secret']??''));if($secret!=='')$s['client_secret']=$this->protect_secret($secret);$s['spreadsheet_id']=sanitize_text_field(wp_unslash($_POST['spreadsheet_id']??''));$s['sheet_name']=sanitize_text_field(wp_unslash($_POST['sheet_name']??'Orders'));$s['sync_enabled']=isset($_POST['sync_enabled'])?1:0;update_option($this->option,$s,false);wp_safe_redirect(admin_url('admin.php?page=mnbs-sheets&saved=1'));exit;}
    public function connect(){if(!current_user_can('manage_woocommerce'))wp_die('Unauthorized',403);check_admin_referer('mnbs_sheets_connect');$s=$this->settings();if(!$s['client_id']||!$s['spreadsheet_id'])wp_die('Save OAuth Client ID and Spreadsheet ID first.');$state=wp_generate_password(32,false,false);set_transient('mnbs_sheets_oauth_'.get_current_user_id(),$state,10*MINUTE_IN_SECONDS);$url=add_query_arg(array('client_id'=>$s['client_id'],'redirect_uri'=>admin_url('admin-post.php?action=mnbs_sheets_oauth'),'response_type'=>'code','scope'=>'https://www.googleapis.com/auth/spreadsheets','access_type'=>'offline','prompt'=>'consent','state'=>$state), 'https://accounts.google.com/o/oauth2/v2/auth');wp_redirect($url);exit;}
    public function oauth(){if(!current_user_can('manage_woocommerce'))wp_die('Unauthorized',403);$state=sanitize_text_field(wp_unslash($_GET['state']??''));$saved=get_transient('mnbs_sheets_oauth_'.get_current_user_id());delete_transient('mnbs_sheets_oauth_'.get_current_user_id());if(!$state||!$saved||!hash_equals($saved,$state))wp_die('Invalid OAuth state.',403);$code=sanitize_text_field(wp_unslash($_GET['code']??''));$s=$this->settings();$r=wp_remote_post('https://oauth2.googleapis.com/token',array('timeout'=>25,'body'=>array('code'=>$code,'client_id'=>$s['client_id'],'client_secret'=>$this->reveal_secret($s['client_secret']),'redirect_uri'=>admin_url('admin-post.php?action=mnbs_sheets_oauth'),'grant_type'=>'authorization_code')));if(is_wp_error($r))wp_die(esc_html($r->get_error_message()));$http=wp_remote_retrieve_response_code($r);$d=json_decode(wp_remote_retrieve_body($r),true);if($http<200||$http>=300||empty($d['access_token']))wp_die('Google OAuth failed: '.esc_html($d['error_description']??$d['error']??'Unknown error'));$s['access_token']=$d['access_token'];if(!empty($d['refresh_token']))$s['refresh_token']=$d['refresh_token'];$s['token_expiry']=time()+absint($d['expires_in']??3600);update_option($this->option,$s,false);wp_safe_redirect(admin_url('admin.php?page=mnbs-sheets&connected=1'));exit;}
    public function disconnect(){if(!current_user_can('manage_woocommerce'))wp_die('Unauthorized',403);check_admin_referer('mnbs_sheets_disconnect');$s=$this->settings();$s['access_token']=$s['refresh_token']='';$s['token_expiry']=0;update_option($this->option,$s,false);wp_safe_redirect(admin_url('admin.php?page=mnbs-sheets'));exit;}
    private function token(){ $s=$this->settings();if($s['access_token']&&time()<$s['token_expiry']-60)return $s['access_token'];if(!$s['refresh_token'])return new WP_Error('no_google_token','Google account is not connected.');$r=wp_remote_post('https://oauth2.googleapis.com/token',array('timeout'=>20,'body'=>array('client_id'=>$s['client_id'],'client_secret'=>$this->reveal_secret($s['client_secret']),'refresh_token'=>$s['refresh_token'],'grant_type'=>'refresh_token')));if(is_wp_error($r))return $r;$http=wp_remote_retrieve_response_code($r);$d=json_decode(wp_remote_retrieve_body($r),true);if($http<200||$http>=300||empty($d['access_token']))return new WP_Error('refresh_failed','Google token refresh failed.');$s['access_token']=$d['access_token'];$s['token_expiry']=time()+absint($d['expires_in']??3600);update_option($this->option,$s,false);return $s['access_token'];}
    private function api($method,$path,$body=null){$token=$this->token();if(is_wp_error($token))return $token;$url='https://sheets.googleapis.com/v4/spreadsheets/'.rawurlencode($this->settings()['spreadsheet_id']).$path;$args=array('method'=>$method,'timeout'=>30,'headers'=>array('Authorization'=>'Bearer '.$token,'Content-Type'=>'application/json'));if(null!==$body)$args['body']=wp_json_encode($body);$r=wp_remote_request($url,$args);if(is_wp_error($r))return $r;$code=wp_remote_retrieve_response_code($r);$data=json_decode(wp_remote_retrieve_body($r),true);if($code<200||$code>=300)return new WP_Error('sheets_api_error',$data['error']['message']??'Google Sheets API request failed.');return $data;}
    private function tab_name($type){$s=$this->settings();$base=$this->safe_sheet_title(sanitize_text_field($s['sheet_name']));$names=array('orders'=>$base,'sales'=>'Sales Report','products'=>'Products','customers'=>'Customers');return $names[$type]??$base;}
    private function append($type,$rows){$s=$this->settings();if(!$s['spreadsheet_id'])return new WP_Error('missing_sheet','Spreadsheet ID missing.');$range=rawurlencode($this->tab_name($type).'!A:Z');return $this->api('POST','/values/'.$range.':append?valueInputOption=RAW&insertDataOption=INSERT_ROWS',array('majorDimension'=>'ROWS','values'=>$rows));}
    private function ensure_tab($type){
        $name=$this->tab_name($type);$book=$this->api('GET','?fields=sheets.properties.title');if(is_wp_error($book))return $book;
        foreach(($book['sheets']??array()) as $sh){if(($sh['properties']['title']??'')===$name)return true;}
        $r=$this->api('POST',':batchUpdate',array('requests'=>array(array('addSheet'=>array('properties'=>array('title'=>$name))))));
        return is_wp_error($r)?$r:true;
    }
    private function sync_rows($type,$rows){
        if(count($rows)<2)return array('updated'=>0,'inserted'=>0);
        $s=$this->settings();$tab=rawurlencode($this->tab_name($type));$ready=$this->ensure_tab($type);if(is_wp_error($ready))return $ready;
        $existing=$this->api('GET','/values/'.$tab.'!A:A?majorDimension=ROWS');
        if(is_wp_error($existing))return $existing;
        $map=array();foreach(($existing['values']??array()) as $i=>$line){if($i===0)continue;$key=(string)($line[0]??'');if($key!=='')$map[$key]=$i+1;}
        $updates=array();$new=array();$updated=0;
        foreach(array_slice($rows,1) as $row){$key=(string)($row[0]??'');if($key!==''&&isset($map[$key])){$updates[]=array('range'=>$tab.'!A'.$map[$key],'values'=>array($row));$updated++;}else{$new[]=$row;}}
        if(!isset($existing['values'][0])){$h=$this->api('PUT','/values/'.$tab.'!A1?valueInputOption=RAW',array('majorDimension'=>'ROWS','values'=>array($rows[0])));if(is_wp_error($h))return $h;}
        if($updates){$u=$this->api('POST','/values:batchUpdate',array('valueInputOption'=>'RAW','data'=>$updates));if(is_wp_error($u))return $u;}
        if($new){$a=$this->append($type,$new);if(is_wp_error($a))return $a;}
        return array('updated'=>$updated,'inserted'=>count($new));
    }
    private function rows($type){
        $rows=array();if(!function_exists('wc_get_orders'))return $rows;
        if($type==='orders'){
            $orders=wc_get_orders(array('limit'=>500,'orderby'=>'date','order'=>'DESC'));
            $rows[]=array('Order ID','Date','Status','Customer','Email','Phone','Total','Currency','Payment Method','UTM Source','UTM Medium','UTM Campaign');
            foreach($orders as $o)$rows[]=array($o->get_id(),$o->get_date_created()?$o->get_date_created()->date('c'):'',$o->get_status(),$o->get_formatted_billing_full_name(),$o->get_billing_email(),$o->get_billing_phone(),$o->get_total(),$o->get_currency(),$o->get_payment_method(),$o->get_meta('_mnbs_utm_source'),$o->get_meta('_mnbs_utm_medium'),$o->get_meta('_mnbs_utm_campaign'));
        }elseif($type==='sales'){
            $orders=wc_get_orders(array('limit'=>500,'status'=>array('processing','completed'),'orderby'=>'date','order'=>'DESC'));
            $daily=array();foreach($orders as $o){$date=$o->get_date_created()?$o->get_date_created()->date('Y-m-d'):'Unknown';$currency=$o->get_currency();$key=$date.'|'.$currency;if(!isset($daily[$key]))$daily[$key]=array('date'=>$date,'currency'=>$currency,'orders'=>0,'sales'=>0.0);$daily[$key]['orders']++;$daily[$key]['sales']+=(float)$o->get_total();}
            $rows[]=array('Date + Currency Key','Date','Currency','Paid Orders','Order Total');foreach($daily as $key=>$v)$rows[]=array($key,$v['date'],$v['currency'],$v['orders'],wc_format_decimal($v['sales'],2));
        }elseif($type==='products'){
            $products=wc_get_products(array('limit'=>500,'status'=>'publish','orderby'=>'date','order'=>'DESC'));
            $rows[]=array('Product ID','SKU','Name','Type','Regular Price','Sale Price','Stock','Status');foreach($products as $x)$rows[]=array($x->get_id(),$x->get_sku(),$x->get_name(),$x->get_type(),$x->get_regular_price(),$x->get_sale_price(),$x->get_stock_quantity(),$x->get_status());
        }elseif($type==='customers'){
            $users=get_users(array('role'=>'customer','number'=>500,'orderby'=>'registered','order'=>'DESC'));
            $rows[]=array('User ID','Name','Email','Registered');foreach($users as $u)$rows[]=array($u->ID,$u->display_name,$u->user_email,$u->user_registered);
        }return $rows;
    }
    public function manual_sync(){if(!current_user_can('manage_woocommerce'))wp_die('Unauthorized',403);$type=sanitize_key(wp_unslash($_GET['type']??'orders'));if(!in_array($type,array('orders','products','customers','sales'),true))wp_die('Invalid type');check_admin_referer('mnbs_sheets_sync_'.$type);$rows=$this->rows($type);$r=$this->sync_rows($type,$rows);if(is_wp_error($r))$this->log('manual_sync',$type,0,'failed',$r->get_error_message());else $this->log('manual_sync',$type,0,'success',$r['inserted'].' rows inserted; '.$r['updated'].' rows updated by ID.');wp_safe_redirect(admin_url('admin.php?page=mnbs-sheets'));exit;}
    public function queue_order($id){$id=absint($id);if(!$id)return;$q=get_option('mnbs_sheets_queue',array());if(!is_array($q))$q=array();$q[$id]=time();if(count($q)>1000){asort($q);$q=array_slice($q,-1000,null,true);}update_option('mnbs_sheets_queue',$q,false);}
    public function process_queue(){
        $s=$this->settings();if(empty($s['sync_enabled'])||empty($s['refresh_token']))return;
        $q=get_option('mnbs_sheets_queue',array());if(!$q||!function_exists('wc_get_order'))return;
        $ids=array_slice(array_keys($q),0,20);$rows=array(array('Order ID','Date','Status','Customer','Email','Phone','Total','Currency','Payment Method','UTM Source','UTM Medium','UTM Campaign'));
        $valid=array();foreach($ids as $id){$o=wc_get_order($id);if(!$o){unset($q[$id]);continue;}$valid[]=$id;$rows[]=array($id,$o->get_date_created()?$o->get_date_created()->date('c'):'',$o->get_status(),$o->get_formatted_billing_full_name(),$o->get_billing_email(),$o->get_billing_phone(),$o->get_total(),$o->get_currency(),$o->get_payment_method(),$o->get_meta('_mnbs_utm_source'),$o->get_meta('_mnbs_utm_medium'),$o->get_meta('_mnbs_utm_campaign'));}
        if(count($rows)>1){$r=$this->sync_rows('orders',$rows);if(is_wp_error($r)){$this->log('auto_sync','orders',0,'failed',$r->get_error_message());}else{$this->log('auto_sync','orders',0,'success',$r['inserted'].' orders inserted; '.$r['updated'].' updated');foreach($valid as $id)unset($q[$id]);}}
        update_option('mnbs_sheets_queue',$q,false);
    }
    public function csv_export(){if(!current_user_can('manage_woocommerce'))wp_die('Unauthorized',403);$type=sanitize_key(wp_unslash($_GET['type']??'orders'));check_admin_referer('mnbs_sheets_csv_'.$type);$rows=$this->rows($type);nocache_headers();header('Content-Type: text/csv; charset=utf-8');header('Content-Disposition: attachment; filename="mnbs-'.$type.'-'.gmdate('Ymd-His').'.csv"');$out=fopen('php://output','w');foreach($rows as $row)fputcsv($out,array_map(array($this,'csv_safe_value'),$row));fclose($out);exit;}
    public function csv_import(){
        if(!current_user_can('manage_woocommerce'))wp_die('Unauthorized',403);check_admin_referer('mnbs_sheets_import');
        if(empty($_FILES['csv']['tmp_name'])||!isset($_FILES['csv']['error'])||$_FILES['csv']['error']!==UPLOAD_ERR_OK)wp_die('CSV upload failed.');
        if(!is_uploaded_file($_FILES['csv']['tmp_name'])||($_FILES['csv']['size']??0)>5*1024*1024)wp_die('Invalid CSV upload or file exceeds 5 MB.');
        $ext=strtolower(pathinfo($_FILES['csv']['name']??'',PATHINFO_EXTENSION));if($ext!=='csv')wp_die('Only .csv files are accepted.');
        if(!function_exists('wc_get_product_id_by_sku')||!class_exists('WC_Product_Simple'))wp_die('WooCommerce is required.');
        $f=fopen($_FILES['csv']['tmp_name'],'r');if(!$f)wp_die('Could not read CSV file.');
        $head=fgetcsv($f);if(!is_array($head)){fclose($f);wp_die('CSV header is missing.');}
        $head=array_map(function($v){return strtolower(trim(sanitize_text_field((string)$v)));},$head);
        if(!in_array('sku',$head,true)||(!in_array('name',$head,true)&&!in_array('product_name',$head,true))){fclose($f);wp_die('CSV must contain sku and name (or product_name) columns.');}
        $count=0;$skipped=0;$line=1;
        while(($r=fgetcsv($f))!==false){$line++;if(count($r)!==count($head)){$skipped++;continue;}$d=array_combine($head,$r);if(!is_array($d)){$skipped++;continue;}
            $sku=sanitize_text_field(trim((string)($d['sku']??'')));$name=sanitize_text_field(trim((string)($d['name']??$d['product_name']??'')));if($sku===''||$name===''){$skipped++;continue;}
            $id=wc_get_product_id_by_sku($sku);$p=$id?wc_get_product($id):new WC_Product_Simple();if(!$p){$skipped++;continue;}
            try{$p->set_name($name);if(!$id)$p->set_sku($sku);if(isset($d['regular_price'])&&$d['regular_price']!==''&&is_numeric($d['regular_price']))$p->set_regular_price(wc_format_decimal($d['regular_price']));$p->save();$count++;}catch(Throwable $e){$skipped++;}
        }
        fclose($f);$this->log('csv_import','products',0,'success',$count.' products created/updated; '.$skipped.' rows skipped.');
        wp_safe_redirect(admin_url('admin.php?page=mnbs-sheets&imported='.$count.'&skipped='.$skipped));exit;
    }

}
