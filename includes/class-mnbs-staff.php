<?php
if (!defined('ABSPATH')) exit;

class MNBS_Staff {
    private static $instance = null;
    private $caps = array('mnbs_access_panel','mnbs_manage_orders','mnbs_customer_support','mnbs_view_sales','mnbs_pack_dispatch','mnbs_view_finance','mnbs_manage_staff');
    public static function instance() { if (null === self::$instance) self::$instance = new self(); return self::$instance; }
    public static function install() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $activity = $wpdb->prefix . 'mnbs_staff_activity';
        $tickets = $wpdb->prefix . 'mnbs_support_tickets';
        $charset = $wpdb->get_charset_collate();
        $tickets_sql = "CREATE TABLE $tickets (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            customer_name varchar(190) NOT NULL DEFAULT '',
            email varchar(190) NOT NULL DEFAULT '',
            phone varchar(40) NOT NULL DEFAULT '',
            subject varchar(255) NOT NULL,
            message longtext NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'open',
            priority varchar(12) NOT NULL DEFAULT 'normal',
            assigned_user bigint(20) unsigned NOT NULL DEFAULT 0,
            created_by bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY status (status),
            KEY assigned_user (assigned_user),
            KEY created_at (created_at)
        ) $charset;";
        $activity_sql = "CREATE TABLE $activity (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            action varchar(80) NOT NULL,
            object_type varchar(40) NOT NULL DEFAULT '',
            object_id bigint(20) unsigned NOT NULL DEFAULT 0,
            details text NULL,
            ip_hash char(64) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY user_id (user_id),
            KEY action (action),
            KEY created_at (created_at)
        ) $charset;";
        dbDelta($tickets_sql);
        dbDelta($activity_sql);
        self::register_roles();
    }
    public static function register_roles() {
        $roles=array(
            'mnbm_manager'=>array('label'=>'Manager','caps'=>array('mnbs_access_panel','mnbs_manage_orders','mnbs_customer_support','mnbs_view_sales','mnbs_pack_dispatch')),
            'mnbm_order_manager'=>array('label'=>'Order Manager','caps'=>array('mnbs_access_panel','mnbs_manage_orders')),
            'mnbm_support'=>array('label'=>'Support Staff','caps'=>array('mnbs_access_panel','mnbs_customer_support')),
            'mnbm_packing'=>array('label'=>'Packing Staff','caps'=>array('mnbs_access_panel','mnbs_pack_dispatch')),
            'mnbm_accountant'=>array('label'=>'Accountant','caps'=>array('mnbs_access_panel','mnbs_view_sales','mnbs_view_finance')),
        );
        foreach($roles as $key=>$r){$role=get_role($key);if(!$role)$role=add_role($key,$r['label'],array('read'=>true));if($role){foreach($r['caps'] as $cap)$role->add_cap($cap);$role->add_cap('read');}}
        $admin=get_role('administrator'); if($admin){foreach(array('mnbs_access_panel','mnbs_manage_orders','mnbs_customer_support','mnbs_view_sales','mnbs_pack_dispatch','mnbs_view_finance','mnbs_manage_staff') as $cap)$admin->add_cap($cap);}
    }
    private function __construct(){
        add_action('admin_menu',array($this,'menu')); add_action('admin_menu',array($this,'clean_module_menus'),9999); add_action('load-toplevel_page_mnbs-dashboard',array($this,'maybe_redirect_suite_home')); add_action('init',array($this,'register_panel_route')); add_filter('query_vars',array($this,'panel_query_vars')); add_action('template_redirect',array($this,'maybe_render_front_panel')); add_action('admin_post_mnbs_staff_create',array($this,'create_staff')); add_action('admin_post_mnbs_staff_assign',array($this,'assign_order')); add_action('admin_post_mnbs_staff_pack_update',array($this,'pack_update')); add_action('admin_post_mnbs_ticket_save',array($this,'ticket_save')); add_action('admin_post_mnbs_ticket_status',array($this,'ticket_status'));
        add_action('wp_login',array($this,'login_log'),10,2); add_action('set_user_role',array($this,'role_log'),10,3); add_shortcode('mnbs_staff_login',array($this,'login_shortcode')); add_shortcode('mnbs_staff_panel',array($this,'panel_shortcode'));
        add_action('woocommerce_order_status_changed',array($this,'order_status_log'),10,4);
    }
    private function log($action,$type='',$id=0,$details='',$actor_id=null){global $wpdb;$actor_id=is_null($actor_id)?get_current_user_id():absint($actor_id);$wpdb->insert($wpdb->prefix.'mnbs_staff_activity',array('user_id'=>$actor_id,'action'=>sanitize_key($action),'object_type'=>sanitize_key($type),'object_id'=>absint($id),'details'=>sanitize_textarea_field($details),'ip_hash'=>isset($_SERVER['REMOTE_ADDR'])?hash('sha256',wp_salt('auth').sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR']))):'','created_at'=>current_time('mysql')),array('%d','%s','%s','%d','%s','%s','%s'));}
    public function login_log($login,$user){if(!$user instanceof WP_User)return;update_user_meta($user->ID,'mnbs_last_login',current_time('mysql'));$this->log('login','user',$user->ID,'User login',$user->ID);}
    public function role_log($id,$role,$old){$old_roles=is_array($old)?implode(',',$old):'';$this->log('role_changed','user',$id,'New role: '.$role.'; Previous roles: '.$old_roles);}
    public function order_status_log($id,$from,$to,$order){$this->log('order_status_'.$to,'order',$id,'Order status changed');}
    public function menu(){
        add_submenu_page('mnbs-dashboard','Seller Panel','Seller Panel','mnbs_access_panel','mnbs-staff',array($this,'redirect_to_front_panel'));
        add_submenu_page('mnbs-dashboard','Panel Users','Panel Users','mnbs_manage_staff','mnbs-panel-users',array($this,'render_panel_users'));
    }
    public function clean_module_menus(){
        // Keep every module page registered; visually group its existing menu item beneath Seller Panel.
        add_action('admin_head',array($this,'hide_module_menu_items'));
    }
    public function hide_module_menu_items(){
        if(!current_user_can('manage_woocommerce')&&!current_user_can('mnbs_access_panel'))return;
        echo '<style>
        #toplevel_page_mnbs-dashboard .mnbs-seller-nested{display:block!important;position:static!important;left:auto!important;top:auto!important;min-width:0!important;margin:0 0 0 12px!important;padding:0 0 0 8px!important;border-left:1px solid #3c434a;box-shadow:none!important;background:transparent!important}
        #toplevel_page_mnbs-dashboard .mnbs-seller-nested li{display:block!important}
        #toplevel_page_mnbs-dashboard .mnbs-seller-nested a{padding-left:12px!important;white-space:normal!important}
        #toplevel_page_mnbs-dashboard .mnbs-seller-parent>a{font-weight:600}
        </style><script>(function(){var root=document.querySelector("#toplevel_page_mnbs-dashboard .wp-submenu");if(!root||root.dataset.mnbsOrganized==="1")return;var items=Array.from(root.children);var seller=items.find(function(li){var a=li.querySelector(":scope > a");return a&&(a.getAttribute("href")||"").indexOf("page=mnbs-staff")!==-1;});var users=items.find(function(li){var a=li.querySelector(":scope > a");return a&&(a.getAttribute("href")||"").indexOf("page=mnbs-panel-users")!==-1;});if(!seller||!users)return;var nested=document.createElement("ul");nested.className="wp-submenu mnbs-seller-nested";items.forEach(function(li){if(li===seller||li===users)return;nested.appendChild(li);});seller.classList.add("mnbs-seller-parent","wp-has-submenu");seller.appendChild(nested);root.dataset.mnbsOrganized="1";})();</script>';
    }

    public function redirect_to_front_panel(){
        if(!current_user_can('mnbs_access_panel'))wp_die(esc_html__('You do not have permission.','mn-business-suite'));
        wp_safe_redirect(home_url('/panel/dashboard/'));
        exit;
    }
    public function maybe_redirect_suite_home(){
        if(current_user_can('mnbs_access_panel')){
            wp_safe_redirect(home_url('/panel/dashboard/'));
            exit;
        }
    }
    public function render_panel_users(){if(!current_user_can('mnbs_manage_staff'))wp_die(esc_html__('You do not have permission.','mn-business-suite'));echo '<div class="wrap"><h1>Panel Users</h1><p>Create and manage individual Seller Panel accounts and assign only the permissions each person needs.</p>'; $this->staff_tab(); echo '</div>';}
    public function register_panel_route(){add_rewrite_rule('^panel/dashboard/?$','index.php?mnbs_panel_dashboard=1','top');if(get_option('mnbs_panel_rewrite_flushed')!=='1'){flush_rewrite_rules(false);update_option('mnbs_panel_rewrite_flushed','1',false);}}
    public function panel_query_vars($vars){$vars[]='mnbs_panel_dashboard';return $vars;}
    public function maybe_render_front_panel(){if((int)get_query_var('mnbs_panel_dashboard')!==1)return;if(!is_user_logged_in()){$login_url=wp_login_url(home_url('/panel/dashboard/'));wp_safe_redirect($login_url);exit;}if(!current_user_can('mnbs_access_panel'))wp_die('You do not have access to the Seller Panel.',403);$this->render_front_dashboard();exit;}
    private function render_front_dashboard(){ $user=wp_get_current_user();$logout=wp_logout_url(home_url('/'));$cards=array();if(current_user_can('mnbs_manage_orders'))$cards[]=array('Orders','Manage and assign WooCommerce orders','dashicons-cart');if(current_user_can('mnbs_pack_dispatch'))$cards[]=array('Packing & Dispatch','View assigned orders and packing progress','dashicons-archive');if(current_user_can('mnbs_customer_support'))$cards[]=array('Customer Support','Manage internal customer support tickets','dashicons-format-chat');if(current_user_can('mnbs_view_sales'))$cards[]=array('Sales Report','View the recent sales summary','dashicons-chart-bar');$orders=0;if(function_exists('wc_get_orders')&&(current_user_can('mnbs_manage_orders')||current_user_can('mnbs_pack_dispatch'))){$args=array('limit'=>1,'return'=>'ids','paginate'=>true);if(!current_user_can('mnbs_manage_orders')){$args['meta_key']='_mnbs_assigned_staff';$args['meta_value']=$user->ID;}$order_result=wc_get_orders($args);$orders=(is_object($order_result)&&isset($order_result->total))?(int)$order_result->total:(is_array($order_result)?count($order_result):0);}nocache_headers();status_header(200);?><!doctype html><html <?php language_attributes(); ?>><head><meta charset="<?php bloginfo('charset'); ?>"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Seller Panel</title><?php wp_head(); ?><style>body{margin:0;background:#f4f7fb;font-family:Inter,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;color:#172033}.mnbs-shell{min-height:100vh;display:flex}.mnbs-side{width:245px;background:#101827;color:#e8eef8;padding:24px 16px;box-sizing:border-box}.mnbs-brand{font-size:20px;font-weight:700;margin:0 0 30px}.mnbs-nav a{display:flex;gap:12px;color:#c8d3e4;text-decoration:none;padding:13px 14px;border-radius:10px;margin:5px 0}.mnbs-nav a.active,.mnbs-nav a:hover{background:#2563eb;color:#fff}.mnbs-main{flex:1;min-width:0}.mnbs-top{height:72px;background:#fff;border-bottom:1px solid #e5eaf1;display:flex;align-items:center;justify-content:space-between;padding:0 32px}.mnbs-content{padding:32px;max-width:1400px;margin:auto}.mnbs-welcome{font-size:25px;font-weight:700;margin:0 0 6px}.mnbs-muted{color:#718096}.mnbs-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:16px;margin:24px 0}.mnbs-card{background:#fff;border:1px solid #e5eaf1;border-radius:14px;padding:22px;box-shadow:0 2px 8px #10204008}.mnbs-card strong{display:block;font-size:25px;margin-top:12px}.mnbs-modules{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:16px}.mnbs-module{background:#fff;border:1px solid #e5eaf1;border-radius:14px;padding:22px;text-decoration:none;color:#172033}.mnbs-module:hover{border-color:#2563eb;transform:translateY(-1px)}.mnbs-module b{display:block;margin:0 0 8px}.mnbs-logout{color:#2563eb;text-decoration:none}@media(max-width:760px){.mnbs-side{width:72px;padding:18px 8px}.mnbs-brand{font-size:0}.mnbs-brand:first-letter{font-size:20px}.mnbs-nav a{font-size:0;justify-content:center}.mnbs-nav a:before{content:"•";font-size:22px}.mnbs-content{padding:20px}.mnbs-top{padding:0 18px}}</style></head><body><div class="mnbs-shell"><aside class="mnbs-side"><div class="mnbs-brand">MN Business Suite</div><nav class="mnbs-nav"><a class="active" href="<?php echo esc_url(home_url('/panel/dashboard/')); ?>">◫ &nbsp; Seller Dashboard</a>
<?php if(current_user_can('manage_woocommerce')):?>
<a href="<?php echo esc_url(admin_url('admin.php?page=mnbs-dashboard')); ?>">▦ &nbsp; Dashboard</a>
<a href="<?php echo esc_url(admin_url('admin.php?page=mnbs-orders')); ?>">▤ &nbsp; Orders</a>
<a href="<?php echo esc_url(admin_url('admin.php?page=mnbs-customers')); ?>">♙ &nbsp; Customers</a>
<a href="<?php echo esc_url(admin_url('admin.php?page=mnbs-abandoned')); ?>">◷ &nbsp; Incomplete Orders</a>
<a href="<?php echo esc_url(admin_url('admin.php?page=mnbs-ads')); ?>">▥ &nbsp; Ads Tracking</a>
<a href="<?php echo esc_url(admin_url('admin.php?page=mnbs-landing-analytics')); ?>">▧ &nbsp; Landing Analytics</a>
<a href="<?php echo esc_url(admin_url('admin.php?page=mnbs-crm')); ?>">♧ &nbsp; Customer CRM</a>
<a href="<?php echo esc_url(admin_url('admin.php?page=mnbs-reports')); ?>">▤ &nbsp; Reports & Analytics</a>
<a href="<?php echo esc_url(admin_url('admin.php?page=mnbs-offers')); ?>">✚ &nbsp; Order Bump & Upsell</a>
<a href="<?php echo esc_url(admin_url('admin.php?page=mnbs-fraud')); ?>">⚑ &nbsp; Fraud Protection</a>
<a href="<?php echo esc_url(admin_url('admin.php?page=mnbs-courier')); ?>">⇄ &nbsp; Courier Automation</a>
<a href="<?php echo esc_url(admin_url('admin.php?page=mnbs-sms')); ?>">✉ &nbsp; SMS & OTP</a>
<a href="<?php echo esc_url(admin_url('admin.php?page=mnbs-sheets')); ?>">▦ &nbsp; Google Sheets</a>
<a href="<?php echo esc_url(admin_url('admin.php?page=mnbs-integrations-hub')); ?>">⚙ &nbsp; Settings & Integrations</a>
<a href="<?php echo esc_url(admin_url('admin.php?page=mnbs-security')); ?>">◈ &nbsp; Security & Backup</a>
<a href="<?php echo esc_url(admin_url('admin.php?page=mnbs-staff&tab=orders')); ?>">▣ &nbsp; Order Assignment</a>
<?php endif;?>
<?php if(current_user_can('mnbs_pack_dispatch')):?><a href="<?php echo esc_url(admin_url('admin.php?page=mnbs-staff&tab=packing')); ?>">▣ &nbsp; Packing & Dispatch</a><?php endif;?>
<?php if(current_user_can('mnbs_customer_support')):?><a href="<?php echo esc_url(admin_url('admin.php?page=mnbs-staff&tab=support')); ?>">✉ &nbsp; Customer Support</a><?php endif;?>
<?php if(current_user_can('manage_woocommerce')):?><a href="<?php echo esc_url(admin_url('edit.php?post_type=mnbs_landing')); ?>">▧ &nbsp; Landing Pages</a><?php endif;?></nav></aside><main class="mnbs-main"><header class="mnbs-top"><b>Seller Dashboard</b><span><?php echo esc_html($user->display_name); ?> &nbsp; · &nbsp; <a class="mnbs-logout" href="<?php echo esc_url($logout); ?>">Log out</a></span></header><section class="mnbs-content"><h1 class="mnbs-welcome">Welcome, <?php echo esc_html($user->display_name); ?> 👋</h1><p class="mnbs-muted">Here is your business workspace today.</p><div class="mnbs-stats"><div class="mnbs-card">Access Level<strong><?php echo esc_html(implode(', ',array_map('ucwords',$user->roles))); ?></strong></div><div class="mnbs-card">Assigned / Available Orders<strong><?php echo esc_html(number_format_i18n($orders)); ?></strong></div><div class="mnbs-card">Panel Status<strong>Active</strong></div></div><h2>Workspace Modules</h2><div class="mnbs-modules"><?php foreach($cards as $card):?><a class="mnbs-module" href="<?php echo esc_url(admin_url('admin.php?page=mnbs-staff')); ?>"><b><?php echo esc_html($card[0]); ?></b><span class="mnbs-muted"><?php echo esc_html($card[1]); ?></span></a><?php endforeach;?></div></section></main></div><?php wp_footer(); ?></body></html><?php }

    public function render_panel(){
        if(!current_user_can('mnbs_access_panel'))wp_die(esc_html__('You do not have permission.','mn-business-suite'));
        $tabs=array(
            'overview'=>array('Overview','mnbs_access_panel'),
            'staff'=>array('Staff & Roles','mnbs_manage_staff'),
            'orders'=>array('Order Assignment','mnbs_manage_orders'),
            'packing'=>array('Packing & Dispatch','mnbs_pack_dispatch'),
            'support'=>array('Customer Support','mnbs_customer_support'),
            'activity'=>array('Activity & Login History','mnbs_manage_staff'),
            'reports'=>array('Sales Report','mnbs_view_sales'),
        );
        $allowed=array();foreach($tabs as $key=>$tab){if(current_user_can($tab[1]))$allowed[$key]=$tab;}
        $tab=isset($_GET['tab'])?sanitize_key(wp_unslash($_GET['tab'])):'overview';
        if(!isset($allowed[$tab]))$tab=isset($allowed['overview'])?'overview':key($allowed);
        echo '<div class="wrap mnbs-staff-admin"><h1>Seller &amp; Staff Panel</h1><nav class="nav-tab-wrapper">';
        foreach($allowed as $key=>$item)echo '<a class="nav-tab '.($tab===$key?'nav-tab-active':'').'" href="'.esc_url(add_query_arg(array('page'=>'mnbs-staff','tab'=>$key),admin_url('admin.php'))).'">'.esc_html($item[0]).'</a>';
        echo '</nav><div class="mnbs-staff-content" style="background:#fff;padding:20px;margin-top:15px;border:1px solid #dcdcde">';
        if($tab==='staff')$this->staff_tab();elseif($tab==='orders')$this->orders_tab();elseif($tab==='packing')$this->packing_tab();elseif($tab==='support')$this->support_tab();elseif($tab==='activity')$this->activity_tab();elseif($tab==='reports')$this->reports_tab();else $this->overview_tab();
        echo '</div></div>';
    }
    private function overview_tab(){global $wpdb;$users=count(get_users(array('role__in'=>array('mnbm_manager','mnbm_order_manager','mnbm_support','mnbm_packing','mnbm_accountant'),'fields'=>'ID')));$today=wp_date('Y-m-d',current_time('timestamp'));$logs=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}mnbs_staff_activity WHERE created_at LIKE %s",$today.'%'));echo '<h2>Staff Overview</h2><p><strong>Staff accounts:</strong> '.esc_html($users).' &nbsp; <strong>Today activity:</strong> '.esc_html($logs).'</p><p>Staff sign in using their individual WordPress username and password. Assign only the role and permissions needed for their duties.</p>';}
    private function staff_tab(){if(current_user_can('mnbs_manage_staff')){echo '<h2>Create Staff Account</h2><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';wp_nonce_field('mnbs_staff_create');echo '<input type="hidden" name="action" value="mnbs_staff_create"><p><input required name="username" placeholder="Username"> <input required type="email" name="email" placeholder="Email"> <input required name="password" type="password" placeholder="Temporary password"></p><p><select name="role">';foreach(array('mnbm_manager'=>'Manager','mnbm_order_manager'=>'Order Manager','mnbm_support'=>'Support Staff','mnbm_packing'=>'Packing Staff','mnbm_accountant'=>'Accountant') as $k=>$v)echo '<option value="'.esc_attr($k).'">'.esc_html($v).'</option>';echo '</select> <button class="button button-primary">Create Staff</button></p></form>';}else echo '<p>Staff account management is restricted to authorized administrators.</p>';
        if(!current_user_can('mnbs_manage_staff'))return;
        $users=get_users(array('role__in'=>array('mnbm_manager','mnbm_order_manager','mnbm_support','mnbm_packing','mnbm_accountant')));echo '<h2>Staff Directory</h2><table class="widefat striped"><thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Last Login</th></tr></thead><tbody>';foreach($users as $u){$roles=implode(', ',$u->roles);$last=get_user_meta($u->ID,'mnbs_last_login',true);echo '<tr><td>'.esc_html($u->display_name).'</td><td>'.esc_html($u->user_email).'</td><td>'.esc_html($roles).'</td><td>'.esc_html($last?:'—').'</td></tr>';}echo '</tbody></table>';}
    public function create_staff(){if(!current_user_can('mnbs_manage_staff'))wp_die('Unauthorized',403);check_admin_referer('mnbs_staff_create');$username=sanitize_user(wp_unslash($_POST['username']??''));$email=sanitize_email(wp_unslash($_POST['email']??''));$pass=(string)wp_unslash($_POST['password']??'');$role=sanitize_key(wp_unslash($_POST['role']??''));$allowed=array('mnbm_manager','mnbm_order_manager','mnbm_support','mnbm_packing','mnbm_accountant');if(!$username||!is_email($email)||strlen($pass)<12||!in_array($role,$allowed,true)||username_exists($username)||email_exists($email))wp_die('Invalid details. Password must be at least 12 characters and username/email must be unique.');$id=wp_insert_user(array('user_login'=>$username,'user_email'=>$email,'user_pass'=>$pass,'role'=>$role));if(is_wp_error($id))wp_die(esc_html($id->get_error_message()));$this->log('staff_created','user',$id,'Role: '.$role);wp_safe_redirect(add_query_arg(array('page'=>'mnbs-staff','tab'=>'staff','created'=>'1'),admin_url('admin.php')));exit;}
    private function orders_tab(){if(!current_user_can('mnbs_manage_orders')){echo '<p>You do not have permission to assign orders.</p>';return;}if(!function_exists('wc_get_orders')){echo '<p>WooCommerce is required.</p>';return;}$orders=wc_get_orders(array('limit'=>30,'orderby'=>'date','order'=>'DESC'));$staff=get_users(array('role__in'=>array('mnbm_manager','mnbm_order_manager','mnbm_packing')));echo '<h2>Assign Orders</h2><table class="widefat striped"><thead><tr><th>Order</th><th>Customer</th><th>Status</th><th>Assigned Staff</th><th>Action</th></tr></thead><tbody>';foreach($orders as $o){$id=$o->get_id();$assigned=(int)$o->get_meta('_mnbs_assigned_staff');echo '<tr><form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><td>#'.esc_html($id).'</td><td>'.esc_html($o->get_formatted_billing_full_name()).'</td><td>'.esc_html(wc_get_order_status_name($o->get_status())).'</td><td>';wp_nonce_field('mnbs_staff_assign_'.$id);echo '<input type="hidden" name="action" value="mnbs_staff_assign"><input type="hidden" name="order_id" value="'.esc_attr($id).'"><select name="staff_id"><option value="0">Unassigned</option>';foreach($staff as $s)echo '<option value="'.esc_attr($s->ID).'" '.selected($assigned,$s->ID,false).'>'.esc_html($s->display_name).'</option>';echo '</select></td><td><button class="button">Save</button></td></form></tr>';}echo '</tbody></table>';}
    public function assign_order(){if(!current_user_can('mnbs_manage_orders'))wp_die('Unauthorized',403);if(!function_exists('wc_get_order'))wp_die('WooCommerce is required',503);$id=absint($_POST['order_id']??0);check_admin_referer('mnbs_staff_assign_'.$id);$staff=absint($_POST['staff_id']??0);$u=$staff?get_user_by('id',$staff):false;if($staff&&(!$u||!array_intersect($u->roles,array('mnbm_manager','mnbm_order_manager','mnbm_packing'))))wp_die('Invalid staff');$o=wc_get_order($id);if(!$o)wp_die('Order not found');$o->update_meta_data('_mnbs_assigned_staff',$staff);$o->save();$this->log('order_assigned','order',$id,'Assigned staff ID: '.$staff);wp_safe_redirect(add_query_arg(array('page'=>'mnbs-staff','tab'=>'orders'),admin_url('admin.php')));exit;}
    private function packing_tab(){
        if(!current_user_can('mnbs_pack_dispatch')){echo '<p>You do not have packing and dispatch permission.</p>';return;}
        if(!function_exists('wc_get_orders')){echo '<p>WooCommerce is required.</p>';return;}
        $args=array('limit'=>50,'orderby'=>'date','order'=>'DESC','status'=>array('processing','on-hold','completed'));
        if(!current_user_can('mnbs_manage_staff') && !current_user_can('mnbs_manage_orders')) {$args['meta_key']='_mnbs_assigned_staff';$args['meta_value']=get_current_user_id();}
        $orders=wc_get_orders($args); echo '<h2>Packing & Dispatch Queue</h2><p>Update packing progress without changing the WooCommerce payment or order status.</p><table class="widefat striped"><thead><tr><th>Order</th><th>Customer</th><th>Packing Status</th><th>Update</th></tr></thead><tbody>';
        foreach($orders as $o){$id=$o->get_id();if(!current_user_can('mnbs_manage_staff')&&!current_user_can('mnbs_manage_orders')&&(int)$o->get_meta('_mnbs_assigned_staff')!==get_current_user_id())continue;$st=$o->get_meta('_mnbs_pack_status')?:'pending';echo '<tr><td>#'.esc_html($id).'</td><td>'.esc_html($o->get_formatted_billing_full_name()).'</td><td>'.esc_html(ucfirst(str_replace('_',' ',$st))).'</td><td><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';wp_nonce_field('mnbs_pack_'.$id);echo '<input type="hidden" name="action" value="mnbs_staff_pack_update"><input type="hidden" name="order_id" value="'.esc_attr($id).'"><select name="pack_status">';foreach(array('pending'=>'Pending','picking'=>'Picking','packed'=>'Packed','dispatched'=>'Dispatched') as $k=>$v)echo '<option value="'.esc_attr($k).'" '.selected($st,$k,false).'>'.esc_html($v).'</option>';echo '</select> <button class="button">Save</button></form></td></tr>';}
        echo '</tbody></table>';
    }
    public function pack_update(){if(!current_user_can('mnbs_pack_dispatch'))wp_die('Unauthorized',403);if(!function_exists('wc_get_order'))wp_die('WooCommerce is required',503);$id=absint($_POST['order_id']??0);check_admin_referer('mnbs_pack_'.$id);$status=sanitize_key(wp_unslash($_POST['pack_status']??''));if(!in_array($status,array('pending','picking','packed','dispatched'),true))wp_die('Invalid status');$o=wc_get_order($id);if(!$o)wp_die('Order not found');if(!current_user_can('mnbs_manage_staff')&&!current_user_can('mnbs_manage_orders')&&(int)$o->get_meta('_mnbs_assigned_staff')!==get_current_user_id())wp_die('Not assigned to you',403);$o->update_meta_data('_mnbs_pack_status',$status);$o->save();$this->log('packing_'.$status,'order',$id,'Packing workflow updated');wp_safe_redirect(add_query_arg(array('page'=>'mnbs-staff','tab'=>'packing'),admin_url('admin.php')));exit;}
    private function support_tab(){if(!current_user_can('mnbs_customer_support')){echo '<p>You do not have customer support permission.</p>';return;}global $wpdb;$t=$wpdb->prefix.'mnbs_support_tickets';echo '<h2>Create Support Ticket</h2><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';wp_nonce_field('mnbs_ticket_save');echo '<input type="hidden" name="action" value="mnbs_ticket_save"><p><input name="customer_name" placeholder="Customer name" required> <input name="email" type="email" placeholder="Email"> <input name="phone" placeholder="Phone"></p><p><input name="subject" placeholder="Subject" required style="width:60%"></p><p><textarea name="message" required rows="3" style="width:60%" placeholder="Issue details"></textarea></p><p><select name="priority"><option value="normal">Normal</option><option value="high">High</option><option value="urgent">Urgent</option></select> <button class="button button-primary">Create Ticket</button></p></form>';
        $rows=$wpdb->get_results("SELECT * FROM $t ORDER BY id DESC LIMIT 100");echo '<h2>Support Tickets</h2><table class="widefat striped"><thead><tr><th>#</th><th>Customer</th><th>Subject</th><th>Priority</th><th>Status</th><th>Update</th></tr></thead><tbody>';foreach($rows as $r){echo '<tr><td>'.esc_html($r->id).'</td><td>'.esc_html($r->customer_name).'<br>'.esc_html($r->phone).'</td><td>'.esc_html($r->subject).'<br>'.esc_html($r->message).'</td><td>'.esc_html(ucfirst($r->priority)).'</td><td>'.esc_html(ucfirst($r->status)).'</td><td><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';wp_nonce_field('mnbs_ticket_status_'.$r->id);echo '<input type="hidden" name="action" value="mnbs_ticket_status"><input type="hidden" name="ticket_id" value="'.esc_attr($r->id).'"><select name="status">';foreach(array('open'=>'Open','in_progress'=>'In Progress','resolved'=>'Resolved','closed'=>'Closed') as $k=>$v)echo '<option value="'.esc_attr($k).'" '.selected($r->status,$k,false).'>'.esc_html($v).'</option>';echo '</select> <button class="button">Save</button></form></td></tr>'; }echo '</tbody></table>';
    }
    public function ticket_save(){if(!current_user_can('mnbs_customer_support'))wp_die('Unauthorized',403);check_admin_referer('mnbs_ticket_save');global $wpdb;$t=$wpdb->prefix.'mnbs_support_tickets';$name=sanitize_text_field(wp_unslash($_POST['customer_name']??''));$subject=sanitize_text_field(wp_unslash($_POST['subject']??''));$message=sanitize_textarea_field(wp_unslash($_POST['message']??''));$email=sanitize_email(wp_unslash($_POST['email']??''));if($name===''||$subject===''||$message===''||strlen($message)>20000||($email!==''&&!is_email($email)))wp_die('Please provide valid ticket details.',400);$inserted=$wpdb->insert($t,array('customer_name'=>$name,'email'=>$email,'phone'=>sanitize_text_field(wp_unslash($_POST['phone']??'')),'subject'=>$subject,'message'=>$message,'priority'=>in_array($_POST['priority']??'normal',array('normal','high','urgent'),true)?sanitize_key($_POST['priority']):'normal','status'=>'open','assigned_user'=>get_current_user_id(),'created_by'=>get_current_user_id(),'created_at'=>current_time('mysql'),'updated_at'=>current_time('mysql')));if(false===$inserted)wp_die('Ticket could not be saved. Please try again.',500);$id=(int)$wpdb->insert_id;$this->log('support_ticket_created','ticket',$id,'Support ticket created');wp_safe_redirect(add_query_arg(array('page'=>'mnbs-staff','tab'=>'support'),admin_url('admin.php')));exit;}
    public function ticket_status(){if(!current_user_can('mnbs_customer_support'))wp_die('Unauthorized',403);$id=absint($_POST['ticket_id']??0);check_admin_referer('mnbs_ticket_status_'.$id);$status=sanitize_key(wp_unslash($_POST['status']??''));if(!in_array($status,array('open','in_progress','resolved','closed'),true))wp_die('Invalid status');global $wpdb;$table=$wpdb->prefix.'mnbs_support_tickets';$exists=$wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE id=%d",$id));if(!$exists)wp_die('Ticket not found',404);$updated=$wpdb->update($table,array('status'=>$status,'updated_at'=>current_time('mysql')),array('id'=>$id),array('%s','%s'),array('%d'));if(false===$updated)wp_die('Ticket status could not be updated.',500);$this->log('support_ticket_'.$status,'ticket',$id,'Ticket status updated');wp_safe_redirect(add_query_arg(array('page'=>'mnbs-staff','tab'=>'support'),admin_url('admin.php')));exit;}
    private function activity_tab(){if(!current_user_can('mnbs_manage_staff')){echo '<p>Activity history is restricted.</p>';return;}global $wpdb;$rows=$wpdb->get_results("SELECT * FROM {$wpdb->prefix}mnbs_staff_activity ORDER BY id DESC LIMIT 100");echo '<h2>Recent Activity & Login History</h2><table class="widefat striped"><thead><tr><th>Date</th><th>Staff</th><th>Action</th><th>Object</th><th>Details</th></tr></thead><tbody>';foreach($rows as $r){$u=get_user_by('id',$r->user_id);echo '<tr><td>'.esc_html($r->created_at).'</td><td>'.esc_html($u?$u->display_name:'System').'</td><td>'.esc_html($r->action).'</td><td>'.esc_html($r->object_type.' #'.$r->object_id).'</td><td>'.esc_html($r->details).'</td></tr>';}echo '</tbody></table>';}
    private function reports_tab(){if(!current_user_can('mnbs_view_sales')){echo '<p>You do not have permission to view sales reports.</p>';return;}if(!function_exists('wc_get_orders')){echo '<p>WooCommerce is required.</p>';return;}$orders=wc_get_orders(array('status'=>array('processing','completed'), 'limit'=>100,'orderby'=>'date','order'=>'DESC','return'=>'objects'));$total=0;$count=0;foreach($orders as $o){$total+=(float)$o->get_total();$count++;}echo '<h2>Recent Sales Summary</h2><p><strong>Recent Processing + Completed Orders:</strong> '.esc_html($count).' (latest 100)</p><p><strong>Gross order total:</strong> '.wp_kses_post(wc_price($total)).'</p><p><small>Recent-order snapshot only; not a lifetime total. Refunds, fees and accounting adjustments are not deducted.</small></p>';}
    public function login_shortcode(){if(is_user_logged_in())return '<p>You are already logged in.</p>';return wp_login_form(array('echo'=>false,'redirect'=>home_url('/staff-panel/')));}
    public function panel_shortcode(){if(!is_user_logged_in())return '<p>Please <a href="'.esc_url(wp_login_url(get_permalink())).'">sign in</a> to view your staff panel.</p>';if(!current_user_can('mnbs_access_panel'))return '<p>You do not have staff panel access.</p>';ob_start(); echo '<div class="mnbs-staff-front"><h2>Staff Panel</h2><p>Welcome, '.esc_html(wp_get_current_user()->display_name).'</p>'; if(function_exists('wc_get_orders') && (current_user_can('mnbs_manage_orders')||current_user_can('mnbs_pack_dispatch'))){ $orders=wc_get_orders(array('limit'=>20,'meta_key'=>'_mnbs_assigned_staff','meta_value'=>get_current_user_id(),'orderby'=>'date','order'=>'DESC')); echo '<h3>My Assigned Orders</h3><ul>'; foreach($orders as $o) echo '<li>#'.esc_html($o->get_id()).' — '.esc_html($o->get_formatted_billing_full_name()).' — '.esc_html(wc_get_order_status_name($o->get_status())).' — Packing: '.esc_html($o->get_meta('_mnbs_pack_status')?:'pending').'</li>'; echo '</ul>'; } echo '</div>'; return ob_get_clean();}
}
