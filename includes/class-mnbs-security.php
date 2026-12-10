<?php
if (!defined('ABSPATH')) exit;
/** Module 14: security controls, audit trail and scoped data backup. */
class MNBS_Security {
    public static function instance(){static $i=null;if($i===null)$i=new self();return $i;}
    private function __construct(){
        add_action('admin_menu',array($this,'menu'),110);
        add_action('admin_post_mnbs_security_save',array($this,'save'));
        add_action('admin_post_mnbs_security_backup',array($this,'backup'));
        add_action('admin_post_mnbs_security_migrate',array($this,'migrate'));
        add_action('wp_login',array($this,'login_ok'),10,2);
        add_action('wp_login_failed',array($this,'login_failed'),10,2);
        add_action('admin_init',array($this,'monitor_admin_actions'));
    }
    public static function install() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = $wpdb->prefix . 'mnbs_security_log';
        $charset = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE $table (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            event_type varchar(40) NOT NULL,
            details text NULL,
            ip_hash char(64) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY event_type (event_type),
            KEY user_id (user_id),
            KEY created_at (created_at)
        ) $charset;";
        dbDelta($sql);
    }
    private function log($event,$details='',$user_id=0){global $wpdb;$ip=isset($_SERVER['REMOTE_ADDR'])?sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])):'';$wpdb->insert($wpdb->prefix.'mnbs_security_log',array('user_id'=>(int)$user_id,'event_type'=>sanitize_key($event),'details'=>sanitize_textarea_field($details),'ip_hash'=>$ip?hash_hmac('sha256',$ip,wp_salt('auth')):'','created_at'=>current_time('mysql')),array('%d','%s','%s','%s','%s'));}
    public function login_ok($login,$user){$this->log('login_success','WordPress user login successful.',$user instanceof WP_User?$user->ID:0);}
    public function login_failed($username,$error=''){$identifier=hash_hmac('sha256',strtolower((string)$username),wp_salt('auth'));$this->log('login_failed','Failed login attempt; account identifier hash: '.substr($identifier,0,16));}
    public function monitor_admin_actions(){if(!is_admin()||!current_user_can('manage_options')||!isset($_GET['page']))return;$page=sanitize_key(wp_unslash($_GET['page']));if(strpos($page,'mnbs-')!==0)return;$last=(int)get_transient('mnbs_sec_admin_view_'.get_current_user_id());$now=time();if($now-$last>300){$this->log('admin_module_view','Opened admin module: '.$page,get_current_user_id());set_transient('mnbs_sec_admin_view_'.get_current_user_id(),$now,300);}}
    public function menu(){add_submenu_page('mnbs-dashboard','Security, Backup & Update','Security & Backup','manage_options','mnbs-security',array($this,'render'));}
    public function save(){if(!current_user_can('manage_options'))wp_die(esc_html__('Unauthorized','mn-business-suite'),403);check_admin_referer('mnbs_security_save');update_option('mnbs_security_debug',isset($_POST['debug_mode'])?1:0,false);$repo=isset($_POST['update_repository_url'])?esc_url_raw(trim(wp_unslash($_POST['update_repository_url']))):(string)get_option('mnbs_update_repository_url','');if($repo){$parts=wp_parse_url($repo);if(empty($parts['host'])||strtolower($parts['host'])!=='github.com'||empty($parts['path'])||count(array_filter(explode('/',trim($parts['path'],'/'))))!==2){wp_die(esc_html__('Enter a valid public GitHub repository URL in the format https://github.com/owner/repository.','mn-business-suite'),400);}}update_option('mnbs_update_repository_url',$repo,false);delete_transient('mnbs_github_release_v1');delete_site_transient('update_plugins');$this->log('security_settings_updated','Plugin debug mode: '.(isset($_POST['debug_mode'])?'enabled':'disabled'),get_current_user_id());wp_safe_redirect(add_query_arg(array('page'=>'mnbs-security','saved'=>'1'),admin_url('admin.php')));exit;}
    public function migrate(){if(!current_user_can('manage_options'))wp_die('Unauthorized',403);check_admin_referer('mnbs_security_migrate');MNBS_Installer::activate();$this->log('schema_check_completed','Installer schema check/migration routine completed',get_current_user_id());wp_safe_redirect(add_query_arg(array('page'=>'mnbs-security','migrated'=>'1'),admin_url('admin.php')));exit;}
    public function backup(){
        if(!current_user_can('manage_options'))wp_die(esc_html__('Unauthorized','mn-business-suite'),403);
        check_admin_referer('mnbs_security_backup');
        $user_id=get_current_user_id();
        $lock='mnbs_backup_lock_'.$user_id;
        if(get_transient($lock))wp_die(esc_html__('A backup was recently started. Please wait before creating another.','mn-business-suite'),'',array('response'=>429));
        set_transient($lock,1,MINUTE_IN_SECONDS);
        global $wpdb;
        $prefix=$wpdb->prefix.'mnbs_';
        $tables=$wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($prefix).'%'));
        if(!is_array($tables))$tables=array();
        // Keep only exact-prefix plugin tables; never export unrelated site tables.
        $tables=array_values(array_filter($tables,function($table)use($prefix){return strpos($table,$prefix)===0;}));
        if(function_exists('set_time_limit'))@set_time_limit(0);
        nocache_headers();
        header('Content-Type: application/sql; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: attachment; filename=mnbs-plugin-backup-'.gmdate('Ymd-His').'.sql');
        echo "-- MN Business Suite scoped database backup\n";
        echo "-- Generated: ".current_time('mysql')."\n";
        echo "-- Scope: tables beginning with ".str_replace("\n",'', $prefix)."\n";
        echo "-- WARNING: This SQL contains DROP TABLE statements for the listed plugin tables.\n";
        echo "-- Restore only after verifying the target database and taking a separate full-site backup.\n";
        echo "-- Excludes WordPress core tables, other plugins, themes, uploads and wp-config.php.\n";
        echo "SET FOREIGN_KEY_CHECKS=0;\n";
        $manifest=array();
        foreach($tables as $table){
            $safe_table='`'.str_replace('`','``',$table).'`';
            $count=(int)$wpdb->get_var("SELECT COUNT(*) FROM $safe_table");
            $manifest[$table]=$count;
            $create=$wpdb->get_row("SHOW CREATE TABLE $safe_table",ARRAY_N);
            if(!$create||empty($create[1]))continue;
            echo "\n-- Table: $table; rows: $count\n";
            echo "DROP TABLE IF EXISTS $safe_table;\n".$create[1].";\n";
            // Fetch bounded batches so large plugin tables are not loaded into PHP memory at once.
            $offset=0;$batch_size=200;
            do{
                $rows=$wpdb->get_results("SELECT * FROM $safe_table LIMIT $batch_size OFFSET ".(int)$offset,ARRAY_A);
                if(!is_array($rows)||!$rows)break;
                foreach($rows as $row){
                    $cols=array_map(function($c){return '`'.str_replace('`','``',$c).'`';},array_keys($row));
                    $vals=array();
                    foreach($row as $v)$vals[]=$v===null?'NULL':"'".$wpdb->_real_escape((string)$v)."'";
                    echo "INSERT INTO $safe_table (".implode(',',$cols).") VALUES (".implode(',',$vals).");\n";
                }
                $offset+=count($rows);
                if(function_exists('flush'))@flush();
            }while(count($rows)===$batch_size);
        }
        echo "\n-- Row-count manifest (compare after a test restore): ".wp_json_encode($manifest)."\n";
        echo "SET FOREIGN_KEY_CHECKS=1;\n";
        $this->log('database_backup_exported','Plugin-table SQL backup downloaded; table count: '.count($tables),$user_id);
        delete_transient($lock);
        exit;
    }
    private function compatibility(){
        global $wp_version;
        $checks=array();
        $checks['WordPress 6.2+']=version_compare((string)$wp_version,'6.2','>=');
        $checks['PHP 7.4+']=version_compare(PHP_VERSION,'7.4','>=');
        $checks['WooCommerce active']=class_exists('WooCommerce');
        $checks['Database schema current']=get_option('mnbs_db_version')===MNBS_VERSION;
        $checks['WordPress database writable']=function_exists('is_writable') && is_writable(ABSPATH.'wp-content');
        return $checks;
    }
    public function render(){if(!current_user_can('manage_options'))wp_die('Unauthorized',403);global $wpdb;self::install();$logs=$wpdb->get_results("SELECT * FROM {$wpdb->prefix}mnbs_security_log ORDER BY id DESC LIMIT 50");$debug=(int)get_option('mnbs_security_debug',0);$dbv=get_option('mnbs_db_version','Not recorded');$php=PHP_VERSION;$wp=get_bloginfo('version');
        echo '<div class="wrap"><h1>Security, Backup &amp; Update</h1><p>Security overview, plugin-scoped backup, audit history and GitHub Releases-based automatic updates.</p>';if(isset($_GET['update_checked'])){if(!empty($_GET['update_error']))echo '<div class="notice notice-error"><p>'.esc_html(rawurldecode(wp_unslash($_GET['update_error']))).'</p></div>';else echo '<div class="notice notice-success"><p>'.sprintf(esc_html__('GitHub release check completed. Latest release: %s. WordPress Updates will show an available update if its version is newer.','mn-business-suite'),esc_html(isset($_GET['update_version'])?rawurldecode(wp_unslash($_GET['update_version'])):'Unknown')).'</p></div>';}if(isset($_GET['saved']))echo '<div class="notice notice-success"><p>Security settings saved.</p></div>';if(isset($_GET['migrated']))echo '<div class="notice notice-success"><p>Schema check completed. Review the database version below.</p></div>';
        echo '<style>.mnbss-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:14px;margin:18px 0}.mnbss-card{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:16px}.mnbss-card h3{margin-top:0}</style><div class="mnbss-grid">';
        foreach(array('WordPress Version'=>$wp,'PHP Version'=>$php,'Plugin Version'=>defined('MNBS_VERSION')?MNBS_VERSION:'Unknown','Database Version'=>$dbv,'Debug Mode'=>$debug?'Enabled':'Disabled','Backup Scope'=>'MN Business Suite tables only') as $k=>$v)echo '<div class="mnbss-card"><strong>'.esc_html($k).'</strong><p>'.esc_html($v).'</p></div>';echo '</div>';
        echo '<div class="mnbss-card"><h2>Security Configuration</h2><p>Administrative screens require WordPress capabilities. Module forms should use nonce verification, sanitized input and prepared database queries. This page does not replace code-level review of every module.</p><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';wp_nonce_field('mnbs_security_save');echo '<input type="hidden" name="action" value="mnbs_security_save"><label><input type="checkbox" name="debug_mode" value="1" '.checked($debug,1,false).'> Enable MN Business Suite diagnostic mode</label><p class="description">This is a plugin diagnostic flag only; it does not enable WordPress DEBUG_DISPLAY or expose errors publicly.</p><p><button class="button button-primary">Save Security Settings</button></p></form></div>';
        $repo_url=esc_attr(MNBS_Updater::repository_url());echo '<div class="mnbss-card"><h2>Automatic Plugin Updates</h2><p>Connect a <strong>public GitHub repository</strong>. Publish each release with a version tag (for example <code>v3.7.6</code>) and attach a ZIP asset named <code>mn-business-suite.zip</code>. The ZIP must contain the <code>mn-business-suite/</code> plugin folder and the main PHP file at its root. WordPress will then discover updates through its native Updates screen.</p><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';wp_nonce_field('mnbs_security_save');echo '<input type="hidden" name="action" value="mnbs_security_save"><p><label for="mnbs-update-repo"><strong>GitHub Repository URL</strong></label><br><input id="mnbs-update-repo" type="url" name="update_repository_url" class="regular-text" placeholder="https://github.com/owner/repository" value="'.$repo_url.'"></p><p class="description">Public repositories only. Do not enter a token or password here. Leave blank to disable automatic update checks.</p><p><label><input type="checkbox" name="debug_mode" value="1" '.checked($debug,1,false).'> Enable MN Business Suite diagnostic mode</label></p><p><button class="button button-primary">Save Update Source &amp; Security Settings</button></p></form><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';wp_nonce_field('mnbs_check_plugin_update');echo '<input type="hidden" name="action" value="mnbs_check_plugin_update"><button class="button" '.($repo_url?'':'disabled').'>Check for Plugin Updates Now</button></form><p class="description">Update checks are cached for six hours. WordPress performs the actual file replacement using its standard Plugin Upgrader. Back up the site before updating; automatic rollback is not provided.</p></div>';
        echo '<div class="mnbss-card"><h2>Database Backup</h2><p>Download an SQL backup of tables whose names begin with your WordPress prefix followed by <code>mnbs_</code>. Store it securely outside the web root.</p><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';wp_nonce_field('mnbs_security_backup');echo '<input type="hidden" name="action" value="mnbs_security_backup"><button class="button button-primary">Download Plugin Database Backup</button></form><p class="description">This backup excludes WordPress core tables, media uploads, theme files and wp-config.php. It includes DROP TABLE statements for the plugin tables listed in the export. Restore only to the intended database after taking a separate full-site backup. No automatic restore is provided.</p></div>';
        echo '<div class="mnbss-card"><h2>Compatibility &amp; Recovery Checks</h2><p>Informational checks only; a green result does not guarantee compatibility with every theme, plugin or hosting configuration.</p><table class="widefat striped"><tbody>';foreach($this->compatibility() as $label=>$ok)echo '<tr><td>'.esc_html($label).'</td><td>'.($ok?'<span style="color:green">OK</span>':'<span style="color:#b32d2e">Check required</span>').'</td></tr>';echo '</tbody></table><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';wp_nonce_field('mnbs_security_migrate');echo '<input type="hidden" name="action" value="mnbs_security_migrate"><p><button class="button">Run Safe Schema Check / Migration</button></p></form><p class="description">This reruns the plugin installer using WordPress dbDelta routines. It does not restore deleted records, roll back code, or update the plugin files.</p></div>';
        echo '<h2>Login &amp; Activity Monitoring</h2><p>IP addresses are stored as keyed hashes, not raw addresses. Latest 50 events:</p><table class="widefat striped"><thead><tr><th>Date</th><th>Event</th><th>User ID</th><th>Details</th></tr></thead><tbody>';if($logs){foreach($logs as $l)echo '<tr><td>'.esc_html($l->created_at).'</td><td>'.esc_html($l->event_type).'</td><td>'.(int)$l->user_id.'</td><td>'.esc_html($l->details).'</td></tr>';}else echo '<tr><td colspan="4">No events recorded yet.</td></tr>';echo '</tbody></table><p class="description">Retention and privacy policy should be configured according to your local legal requirements. Failed login monitoring records username and a hashed IP identifier.</p></div>';
    }
}
