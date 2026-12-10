<?php
if (!defined('ABSPATH')) exit;

/** Module 07: lightweight WooCommerce product landing page builder. */
class MNBS_Landing {
    private static $instance = null;
    public static function instance() { if (null === self::$instance) self::$instance = new self(); return self::$instance; }
    private function __construct() {
        add_action('init', array($this, 'register_type'));
        add_action('add_meta_boxes', array($this, 'metaboxes'));
        add_action('admin_enqueue_scripts', array($this, 'builder_assets'));
        add_action('save_post_mnbs_landing', array($this, 'save_meta'));
        add_filter('manage_mnbs_landing_posts_columns', array($this, 'columns'));
        add_action('manage_mnbs_landing_posts_custom_column', array($this, 'column_content'), 10, 2);
        add_filter('post_row_actions', array($this, 'duplicate_link'), 10, 2);
        add_action('admin_action_mnbs_duplicate_landing', array($this, 'duplicate_landing'));
        add_action('wp_enqueue_scripts', array($this, 'styles'));
        add_action('template_redirect', array($this, 'track_view'));
        add_action('wp_ajax_nopriv_mnbs_landing_click', array($this, 'track_click'));
        add_action('wp_ajax_mnbs_landing_click', array($this, 'track_click'));
        add_action('admin_menu', array($this, 'analytics_menu'));
        add_shortcode('mnbs_landing_page', array($this, 'shortcode'));
        add_filter('the_content', array($this, 'landing_content'));
        add_action('woocommerce_checkout_create_order', array($this, 'attach_order_landing'), 30, 2);
        add_action('woocommerce_order_status_changed', array($this, 'track_order_conversion'), 30, 4);
        add_action('admin_notices', array($this, 'woocommerce_notice'));
    }
    public function woocommerce_notice() {
        if (!current_user_can('manage_woocommerce') || function_exists('WC')) return;
        echo '<div class="notice notice-warning"><p><strong>MN Business Suite:</strong> Landing Page Builder requires WooCommerce to be active. Product selection, pricing and checkout actions are unavailable until WooCommerce is enabled.</p></div>';
    }
    public static function install() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = $wpdb->prefix . 'mnbs_landing_stats';
        $charset = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE $table (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            landing_id bigint(20) unsigned NOT NULL,
            order_id bigint(20) unsigned NOT NULL DEFAULT 0,
            event_type varchar(20) NOT NULL,
            event_date date NOT NULL,
            session_hash char(64) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY landing_id (landing_id),
            KEY event_type (event_type),
            KEY event_date (event_date),
            KEY order_id (order_id)
        ) $charset;";
        dbDelta($sql);
    }
    public function register_type() {
        register_post_type('mnbs_landing', array('labels'=>array('name'=>'Landing Pages','singular_name'=>'Landing Page','add_new_item'=>'Create Landing Page','edit_item'=>'Edit Landing Page'), 'public'=>true,'show_ui'=>true,'show_in_menu'=>'mnbs-dashboard','menu_icon'=>'dashicons-layout','supports'=>array('title','thumbnail'),'has_archive'=>false,'rewrite'=>array('slug'=>'landing')));
    }
    public function metaboxes() { add_meta_box('mnbs_landing_content','Landing Page Builder',array($this,'builder_box'),'mnbs_landing','normal','high'); }
    public function builder_box($post) {
        wp_nonce_field('mnbs_landing_save','mnbs_landing_nonce');
        $get=function($key,$default='')use($post){$v=get_post_meta($post->ID,'_'.$key,true);return $v!==''?$v:$default;};
        $products=function_exists('wc_get_products')?wc_get_products(array('limit'=>200,'status'=>'publish','type'=>array('simple'),'orderby'=>'name','order'=>'ASC')):array();
        echo '<style>.mnbs-lp-fields{display:grid;grid-template-columns:1fr 1fr;gap:14px}.mnbs-lp-fields label{font-weight:600;display:block;margin-bottom:5px}.mnbs-lp-fields input,.mnbs-lp-fields select,.mnbs-lp-fields textarea{width:100%;max-width:100%}.mnbs-lp-full{grid-column:1/-1}@media(max-width:700px){.mnbs-lp-fields{grid-template-columns:1fr}}</style><div class="mnbs-lp-fields">';
        echo '<div><label>WooCommerce Product</label><select name="mnbs_lp_product"><option value="0">Select product</option>'; foreach($products as $p) echo '<option value="'.esc_attr($p->get_id()).'" '.selected((int)$get('product'),$p->get_id(),false).'>'.esc_html($p->get_name()).'</option>'; echo '</select></div>';
        echo '<div><label>Ready-made Template</label><select name="mnbs_lp_template">'; foreach(array('clean'=>'Clean Product','premium'=>'Premium Offer','minimal'=>'Minimal') as $k=>$v) echo '<option value="'.$k.'" '.selected($get('template','clean'),$k,false).'>'.$v.'</option>'; echo '</select></div>';
        $fields=array('headline'=>'Headline','subheadline'=>'Subheadline','offer'=>'Offer Banner','cta'=>'CTA Button Text','button_color'=>'CTA Button Color (hex)','countdown'=>'Countdown End (YYYY-MM-DD HH:MM)');
        foreach($fields as $k=>$label) echo '<div><label>'.esc_html($label).'</label><input name="mnbs_lp_'.esc_attr($k).'" value="'.esc_attr($get($k)).'" '.($k==='button_color'?'placeholder="#2563eb"':'').'></div>';
        echo '<div><label>Font</label><select name="mnbs_lp_font">'; foreach(array('inherit'=>'Theme Default','Noto Sans Bengali'=>'Noto Sans Bengali','Hind Siliguri'=>'Hind Siliguri','Inter'=>'Inter') as $fk=>$fv) echo '<option value="'.esc_attr($fk).'" '.selected($get('font','inherit'),$fk,false).'>'.esc_html($fv).'</option>'; echo '</select></div>';
        echo '<div class="mnbs-lp-full"><label>Product Gallery Image IDs (comma separated, optional)</label><input name="mnbs_lp_gallery" value="'.esc_attr($get('gallery')).'" placeholder="e.g. 123, 124, 125"></div>';
        echo '<div class="mnbs-lp-full"><label>FAQ (one question and answer per line, separated by | )</label><textarea rows="4" name="mnbs_lp_faq" placeholder="Delivery time? | 2-3 working days">'.esc_textarea($get('faq')).'</textarea></div>';
        echo '<div class="mnbs-lp-full"><label>Customer Review Highlights (one per line)</label><textarea rows="3" name="mnbs_lp_reviews">'.esc_textarea($get('reviews')).'</textarea></div>';
        echo '<div><label><input type="checkbox" name="mnbs_lp_show_reviews" value="1" '.checked($get('show_reviews','1'),'1',false).'> Show WooCommerce product reviews</label></div><div><label><input type="checkbox" name="mnbs_lp_show_gallery" value="1" '.checked($get('show_gallery','1'),'1',false).'> Show product gallery</label></div>';
        echo '<div class="mnbs-lp-full"><hr><h3>Visual Section Builder</h3><p>Drag sections to reorder. Add, remove, enable/disable and edit section content.</p><div id="mnbs-lp-builder"><ul id="mnbs-lp-sections">';
        $sections=get_post_meta($post->ID,'_sections',true); if(!is_array($sections)||!$sections)$sections=array(array('type'=>'benefits','title'=>'Why choose this product?','body'=>'Quality ingredients\nFast delivery\nEasy ordering','enabled'=>'1'),array('type'=>'text','title'=>'About the product','body'=>'Write your product story here.','enabled'=>'1'));
        foreach($sections as $i=>$section){$type=isset($section['type'])?$section['type']:'text';$st=isset($section['title'])?$section['title']:'';$body=isset($section['body'])?$section['body']:'';$enabled=isset($section['enabled'])?$section['enabled']:'1'; echo '<li class="mnbs-lp-section-row"><span class="dashicons dashicons-move mnbs-lp-drag"></span><select name="mnbs_lp_sections['.$i.'][type]"><option value="text" '.selected($type,'text',false).'>Text / Story</option><option value="benefits" '.selected($type,'benefits',false).'>Benefits</option><option value="image" '.selected($type,'image',false).'>Image</option><option value="testimonials" '.selected($type,'testimonials',false).'>Testimonials</option><option value="cta" '.selected($type,'cta',false).'>Call to Action</option></select><input type="text" name="mnbs_lp_sections['.$i.'][title]" value="'.esc_attr($st).'" placeholder="Section heading"><textarea name="mnbs_lp_sections['.$i.'][body]" rows="3" placeholder="Section content or image attachment ID">'.esc_textarea($body).'</textarea><div class="mnbs-lp-style-controls"><label>Background <input type="color" name="mnbs_lp_sections['.$i.'][bg]" value="'.esc_attr(isset($section['bg'])?$section['bg']:'#ffffff').'"></label><label>Text color <input type="color" name="mnbs_lp_sections['.$i.'][color]" value="'.esc_attr(isset($section['color'])?$section['color']:'#172033').'"></label><label>Padding <select name="mnbs_lp_sections['.$i.'][padding]"><option value="small" '.selected(isset($section['padding'])?$section['padding']:'medium','small',false).'>Small</option><option value="medium" '.selected(isset($section['padding'])?$section['padding']:'medium','medium',false).'>Medium</option><option value="large" '.selected(isset($section['padding'])?$section['padding']:'medium','large',false).'>Large</option></select></label><button type="button" class="button mnbs-lp-pick-image">Choose image</button></div><label><input type="checkbox" name="mnbs_lp_sections['.$i.'][enabled]" value="1" '.checked($enabled,'1',false).'> Enabled</label><button type="button" class="button mnbs-lp-remove">Remove</button></li>'; }
        echo '</ul><button type="button" class="button button-secondary" id="mnbs-lp-add-section">+ Add Section</button></div><style>.mnbs-lp-style-controls{grid-column:2/4;display:flex;gap:14px;align-items:center;flex-wrap:wrap}.mnbs-lp-style-controls label{display:flex;gap:5px;align-items:center}#mnbs-lp-sections{margin:12px 0}#mnbs-lp-sections li{background:#fff;border:1px solid #dcdcde;padding:12px;margin:0 0 10px;display:grid;grid-template-columns:24px 150px 1fr;gap:9px;align-items:start}#mnbs-lp-sections textarea{grid-column:2/4;width:100%}.mnbs-lp-drag{cursor:move;margin-top:7px;color:#646970}#mnbs-lp-sections .mnbs-lp-remove{justify-self:start}@media(max-width:782px){#mnbs-lp-sections li{grid-template-columns:24px 1fr}#mnbs-lp-sections textarea{grid-column:2}}</style></div>';
        echo '<p class="mnbs-lp-full description">Publish the page, then share its URL. Product order form uses WooCommerce Add to Cart and checkout. Use the shortcode <code>[mnbs_landing_page id="'.(int)$post->ID.'"]</code> to embed it in another page.</p></div>';
    }
    public function builder_assets($hook) { $screen=get_current_screen(); if(!$screen || $screen->post_type!=='mnbs_landing') return; wp_enqueue_script('jquery-ui-sortable'); wp_enqueue_media(); wp_add_inline_script('jquery-ui-sortable', "jQuery(function(\$){var list=\$('#mnbs-lp-sections');if(!list.length)return;list.sortable({handle:'.mnbs-lp-drag',placeholder:'mnbs-lp-placeholder'});\$('#mnbs-lp-add-section').on('click',function(){var i=list.children().length,html='<li class=\"mnbs-lp-section-row\"><span class=\"dashicons dashicons-move mnbs-lp-drag\"></span><select name=\"mnbs_lp_sections['+i+'][type]\"><option value=\"text\">Text / Story</option><option value=\"benefits\">Benefits</option><option value=\"image\">Image</option><option value=\"testimonials\">Testimonials</option><option value=\"cta\">Call to Action</option></select><input name=\"mnbs_lp_sections['+i+'][title]\" placeholder=\"Section heading\"><textarea name=\"mnbs_lp_sections['+i+'][body]\" rows=\"3\" placeholder=\"Section content or image attachment ID\"></textarea><div class=\"mnbs-lp-style-controls\"><label>Background <input type=\"color\" name=\"mnbs_lp_sections['+i+'][bg]\" value=\"#ffffff\"></label><label>Text color <input type=\"color\" name=\"mnbs_lp_sections['+i+'][color]\" value=\"#172033\"></label><label>Padding <select name=\"mnbs_lp_sections['+i+'][padding]\"><option value=\"small\">Small</option><option value=\"medium\" selected>Medium</option><option value=\"large\">Large</option></select></label><button type=\"button\" class=\"button mnbs-lp-pick-image\">Choose image</button></div><label><input type=\"checkbox\" checked name=\"mnbs_lp_sections['+i+'][enabled]\" value=\"1\"> Enabled</label><button type=\"button\" class=\"button mnbs-lp-remove\">Remove</button></li>';list.append(html);});list.on('click','.mnbs-lp-remove',function(){\$(this).closest('li').remove();});list.on('click','.mnbs-lp-pick-image',function(){var btn=\$(this),field=btn.closest('li').find('textarea').first(),frame=wp.media({title:'Select section image',button:{text:'Use image'},multiple:false,library:{type:'image'}});frame.on('select',function(){var a=frame.state().get('selection').first().toJSON();field.val(a.id);});frame.open();});});"); }
    public function save_meta($post_id) {
        if (!isset($_POST['mnbs_landing_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['mnbs_landing_nonce'])),'mnbs_landing_save')) return;
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return; if (!current_user_can('edit_post',$post_id)) return;
        $keys=array('product','template','headline','subheadline','offer','cta','button_color','countdown','font','gallery','faq','reviews');
        foreach($keys as $key) {
            $name='mnbs_lp_'.$key;
            if (!isset($_POST[$name])) continue;
            $raw = wp_unslash($_POST[$name]);
            if ($key === 'product') {
                $product_id = absint($raw);
                $product = function_exists('wc_get_product') && $product_id ? wc_get_product($product_id) : false;
                update_post_meta($post_id, '_product', ($product && $product->get_status() === 'publish' && $product->is_type('simple')) ? $product_id : 0);
            } elseif ($key === 'template') {
                $value = sanitize_key($raw);
                update_post_meta($post_id, '_template', in_array($value, array('clean','premium','minimal'), true) ? $value : 'clean');
            } elseif ($key === 'button_color') {
                $value = sanitize_hex_color($raw);
                update_post_meta($post_id, '_button_color', $value ? $value : '#2878e5');
            } elseif ($key === 'font') {
                $value = sanitize_text_field($raw);
                update_post_meta($post_id, '_font', in_array($value, array('inherit','Noto Sans Bengali','Hind Siliguri','Inter'), true) ? $value : 'inherit');
            } elseif ($key === 'countdown') {
                $value = sanitize_text_field($raw);
                $timestamp = $value ? strtotime($value) : false;
                update_post_meta($post_id, '_countdown', ($timestamp && $timestamp > 0) ? date('Y-m-d H:i', $timestamp) : '');
            } elseif ($key === 'gallery') {
                $ids = array_slice(array_filter(wp_parse_id_list($raw)), 0, 12);
                update_post_meta($post_id, '_gallery', implode(',', $ids));
            } elseif ($key === 'faq' || $key === 'reviews' || $key === 'headline' || $key === 'subheadline' || $key === 'offer' || $key === 'cta') {
                update_post_meta($post_id, '_'.$key, sanitize_textarea_field($raw));
            }
        }
        if(isset($_POST['mnbs_lp_sections']) && is_array($_POST['mnbs_lp_sections'])) { $clean=array(); foreach(array_slice(wp_unslash($_POST['mnbs_lp_sections']), 0, 30) as $section){ if(!is_array($section)) continue; $type=isset($section['type'])?sanitize_key($section['type']):'text'; if(!in_array($type,array('text','benefits','image','testimonials','cta'),true))$type='text'; $clean[]=array('type'=>$type,'title'=>isset($section['title'])?sanitize_text_field($section['title']):'','body'=>isset($section['body'])?sanitize_textarea_field($section['body']):'','enabled'=>isset($section['enabled'])?'1':'0','bg'=>isset($section['bg'])&&preg_match('/^#[0-9a-fA-F]{6}$/',$section['bg'])?sanitize_hex_color($section['bg']):'#ffffff','color'=>isset($section['color'])&&preg_match('/^#[0-9a-fA-F]{6}$/',$section['color'])?sanitize_hex_color($section['color']):'#172033','padding'=>isset($section['padding'])&&in_array($section['padding'],array('small','medium','large'),true)?$section['padding']:'medium'); } update_post_meta($post_id,'_sections',$clean); }
        foreach(array('show_reviews','show_gallery') as $key) update_post_meta($post_id,'_'.$key,isset($_POST['mnbs_lp_'.$key])?'1':'0');
    }
    public function columns($cols){$cols['mnbs_lp_product']='Product';$cols['mnbs_lp_views']='Views';$cols['mnbs_lp_clicks']='CTA Clicks';return $cols;}
    public function column_content($col,$id){if($col==='mnbs_lp_product'){ $p=function_exists('wc_get_product')?wc_get_product((int)get_post_meta($id,'_product',true)):false;echo $p?esc_html($p->get_name()):'—';} if($col==='mnbs_lp_views'||$col==='mnbs_lp_clicks'){global $wpdb;$type=$col==='mnbs_lp_views'?'view':'click';$n=$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}mnbs_landing_stats WHERE landing_id=%d AND event_type=%s",$id,$type));echo esc_html((int)$n);} }
    public function duplicate_link($actions,$post){if($post->post_type==='mnbs_landing'&&current_user_can('edit_post',$post->ID))$actions['duplicate']='<a href="'.esc_url(wp_nonce_url(admin_url('admin.php?action=mnbs_duplicate_landing&post='.$post->ID),'mnbs_duplicate_'.$post->ID)).'">Duplicate</a>';return $actions;}
    public function duplicate_landing(){ $id=isset($_GET['post'])?absint($_GET['post']):0; if(!$id||!current_user_can('edit_post',$id)||!wp_verify_nonce(isset($_GET['_wpnonce'])?sanitize_text_field(wp_unslash($_GET['_wpnonce'])):'','mnbs_duplicate_'.$id))wp_die('Invalid request');$p=get_post($id);if(!$p||$p->post_type!=='mnbs_landing')wp_die('Landing page not found');$new=wp_insert_post(array('post_type'=>'mnbs_landing','post_status'=>'draft','post_title'=>$p->post_title.' (Copy)'));if($new&&!is_wp_error($new)){ $meta=get_post_meta($id);foreach($meta as $k=>$vals)if(strpos($k,'_')===0)update_post_meta($new,$k,maybe_unserialize($vals[0]));}wp_safe_redirect(admin_url('post.php?action=edit&post='.$new));exit; }
    public function styles(){ if(!is_singular('mnbs_landing')&&!is_page())return; $css='.mnbs-landing{max-width:1120px;margin:24px auto;padding:clamp(16px,4vw,42px);font-family:inherit;color:#172033}.mnbs-landing *{box-sizing:border-box}.mnbs-template-premium .mnbs-lp-hero{background:#fff7ed;border:1px solid #fed7aa}.mnbs-template-minimal .mnbs-lp-hero{background:#fff;border:1px solid #e5e7eb}.mnbs-template-premium .mnbs-lp-cta{box-shadow:0 8px 20px rgba(0,0,0,.12)}.mnbs-lp-hero{text-align:center;padding:clamp(24px,5vw,58px);background:#f5f7fb;border-radius:18px}.mnbs-lp-hero h1{font-size:clamp(28px,5vw,48px);line-height:1.15;margin:0 0 12px}.mnbs-lp-offer{display:inline-block;background:#fff1db;color:#8a4300;padding:9px 16px;border-radius:30px;font-weight:700;margin:0 0 16px}.mnbs-lp-layout{display:grid;grid-template-columns:1fr 1fr;gap:30px;align-items:start;margin:30px 0}.mnbs-lp-image img{width:100%;height:auto;border-radius:14px}.mnbs-lp-gallery{display:flex;gap:10px;flex-wrap:wrap;margin-top:12px}.mnbs-lp-gallery img{width:76px;height:76px;object-fit:cover;border-radius:8px}.mnbs-lp-price{font-size:28px;font-weight:800;margin:14px 0}.mnbs-lp-cta{display:inline-block;background:var(--mnbs-cta,#2563eb);color:#fff!important;padding:14px 25px;border-radius:8px;text-decoration:none;font-weight:700}.mnbs-lp-section{margin:34px 0}.mnbs-lp-faq details{padding:14px;border-bottom:1px solid #e5e7eb}.mnbs-lp-review{background:#f8fafc;padding:14px;border-radius:10px;margin:10px 0}.mnbs-lp-countdown{font-weight:700;margin:14px 0}.mnbs-lp-unavailable{padding:14px;background:#fff4f4;color:#a61b1b;border-radius:8px}.mnbs-lp-custom-section blockquote{margin:12px 0;padding:16px 20px;border-left:4px solid #2878e5;background:#f4f7fb;border-radius:8px}.mnbs-lp-order input[type=number]{width:80px;padding:10px}.mnbs-lp-order button{border:0;cursor:pointer}@media(max-width:700px){.mnbs-lp-layout{grid-template-columns:1fr}.mnbs-landing{margin:0 auto;padding:14px}.mnbs-lp-hero{border-radius:10px}}';wp_register_style('mnbs-landing-inline',false);wp_enqueue_style('mnbs-landing-inline');wp_add_inline_style('mnbs-landing-inline',$css); }
    public function track_view(){if(is_singular('mnbs_landing')&&!is_preview())$this->record(get_queried_object_id(),'view');}
    public function landing_content($content){if(is_singular('mnbs_landing')&&in_the_loop()&&is_main_query())return $this->render_page(get_the_ID());return $content;}
    private function record($id,$event){global $wpdb;$sid=isset($_COOKIE['mnbs_lp_session'])?sanitize_text_field(wp_unslash($_COOKIE['mnbs_lp_session'])):wp_generate_uuid4();if(!headers_sent()&&!isset($_COOKIE['mnbs_lp_session']))setcookie('mnbs_lp_session',$sid,time()+DAY_IN_SECONDS,COOKIEPATH?:'/',COOKIE_DOMAIN,is_ssl(),true);$wpdb->insert($wpdb->prefix.'mnbs_landing_stats',array('landing_id'=>absint($id),'event_type'=>$event,'event_date'=>current_time('Y-m-d'),'order_id'=>0,'session_hash'=>hash('sha256',$sid),'created_at'=>current_time('mysql')));}
    public function track_click(){ $id=isset($_POST['landing_id'])?absint($_POST['landing_id']):0;check_ajax_referer('mnbs_lp_'.$id,'nonce');if($id)$this->record($id,'click');wp_send_json_success(); }
    public function shortcode($atts){$atts=shortcode_atts(array('id'=>0),$atts);$id=absint($atts['id']);$p=get_post($id);if(!$p||$p->post_type!=='mnbs_landing'||$p->post_status!=='publish')return '';if(!is_singular('mnbs_landing'))$this->record($id,'view');return $this->render_page($id);}
    public function render_page($id) {
        if (!function_exists('wc_get_product') || !function_exists('wc_get_checkout_url')) {
            return '<p>WooCommerce must be active to display this landing page.</p>';
        }
        $product = wc_get_product((int) get_post_meta($id, '_product', true));
        if (!$product || $product->get_status() !== 'publish' || !$product->is_type('simple')) {
            return '<p>Please select a published simple WooCommerce product in this landing page.</p>';
        }
        $can_order = $product->is_purchasable() && $product->is_in_stock();
        $meta = function($key, $default = '') use ($id) {
            $value = get_post_meta($id, '_' . $key, true);
            return $value !== '' ? $value : $default;
        };
        $title = $meta('headline', get_the_title($id));
        $sub = $meta('subheadline');
        $offer = $meta('offer');
        $cta = $meta('cta', 'Order Now');
        $color = $meta('button_color', '#2878e5');
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $color)) $color = '#2878e5';
        $image_id = $product->get_image_id();
        $gallery = array_slice(array_filter(wp_parse_id_list(explode(',', $meta('gallery')))), 0, 12);
        $nonce = wp_create_nonce('mnbs_lp_' . $id);
        $font = $meta('font', 'inherit');
        if (!in_array($font, array('inherit', 'Noto Sans Bengali', 'Hind Siliguri', 'Inter'), true)) $font = 'inherit';
        $template = $meta('template', 'clean');
        if (!in_array($template, array('clean', 'premium', 'minimal'), true)) $template = 'clean';

        $out = '<div class="mnbs-landing mnbs-template-' . esc_attr($template) . '" style="--mnbs-cta:' . esc_attr($color) . ';font-family:' . esc_attr($font) . ',sans-serif">';
        $out .= '<header class="mnbs-lp-hero">' . ($offer ? '<div class="mnbs-lp-offer">' . esc_html($offer) . '</div>' : '') . '<h1>' . esc_html($title) . '</h1>' . ($sub ? '<p>' . esc_html($sub) . '</p>' : '');
        $countdown = $meta('countdown');
        $countdown_time = $countdown ? strtotime($countdown) : false;
        if ($countdown_time && $countdown_time > current_time('timestamp')) {
            $out .= '<div class="mnbs-lp-countdown" data-end="' . esc_attr(date('c', $countdown_time)) . '">Offer ends: ' . esc_html($countdown) . '</div>';
        }
        $out .= '</header><div class="mnbs-lp-layout"><div class="mnbs-lp-image">' . ($image_id ? wp_get_attachment_image($image_id, 'large') : '');
        if ($meta('show_gallery', '1') === '1' && $gallery) {
            $out .= '<div class="mnbs-lp-gallery">';
            foreach ($gallery as $gallery_id) $out .= wp_get_attachment_image($gallery_id, 'thumbnail');
            $out .= '</div>';
        }
        $out .= '</div><div><h2>' . esc_html($product->get_name()) . '</h2><div class="mnbs-lp-price">' . $product->get_price_html() . '</div>' . wp_kses_post(wpautop($product->get_short_description()));
        if ($can_order) {
            $max_qty = $product->get_max_purchase_quantity();
            $out .= '<form class="mnbs-lp-order" method="get" action="' . esc_url(wc_get_checkout_url()) . '"><input type="hidden" name="add-to-cart" value="' . esc_attr($product->get_id()) . '"><input type="hidden" name="mnbs_landing_ref" value="' . (int) $id . '"><label>Quantity <input type="number" name="quantity" min="1" ' . ($max_qty > 0 ? 'max="' . esc_attr($max_qty) . '"' : '') . ' value="1"></label> <button class="mnbs-lp-cta" type="submit">' . esc_html($cta) . '</button></form><small>Secure checkout powered by WooCommerce.</small>';
        } else {
            $out .= '<p class="mnbs-lp-unavailable">This product is currently unavailable for purchase.</p>';
        }
        $out .= '</div></div>';

        $reviews = $meta('reviews');
        if ($reviews) {
            $out .= '<section class="mnbs-lp-section"><h2>Customer Review Highlights</h2>';
            foreach (preg_split('/\r\n|\r|\n/', $reviews) as $review_text) if (trim($review_text)) $out .= '<div class="mnbs-lp-review">' . esc_html($review_text) . '</div>';
            $out .= '</section>';
        }
        if ($meta('show_reviews', '1') === '1') {
            $product_reviews = get_comments(array('post_id' => $product->get_id(), 'status' => 'approve', 'type' => 'review', 'number' => 8));
            if ($product_reviews) {
                $out .= '<section class="mnbs-lp-section"><h2>Verified Product Reviews</h2>';
                foreach ($product_reviews as $review) $out .= '<div class="mnbs-lp-review"><strong>' . esc_html($review->comment_author) . '</strong><p>' . esc_html($review->comment_content) . '</p></div>';
                $out .= '</section>';
            }
        }
        $faq = $meta('faq');
        if ($faq) {
            $out .= '<section class="mnbs-lp-section mnbs-lp-faq"><h2>Frequently Asked Questions</h2>';
            foreach (preg_split('/\r\n|\r|\n/', $faq) as $line) {
                $parts = explode('|', $line, 2);
                if (count($parts) === 2 && trim($parts[0]) !== '') $out .= '<details><summary>' . esc_html(trim($parts[0])) . '</summary><p>' . esc_html(trim($parts[1])) . '</p></details>';
            }
            $out .= '</section>';
        }
        $sections = get_post_meta($id, '_sections', true);
        if (is_array($sections)) {
            foreach ($sections as $section) {
                if (empty($section['enabled'])) continue;
                $type = isset($section['type']) ? $section['type'] : 'text';
                $section_title = isset($section['title']) ? $section['title'] : '';
                $body = isset($section['body']) ? $section['body'] : '';
                if ($type === 'image') {
                    $attachment_id = absint($body);
                    $content = $attachment_id ? wp_get_attachment_image($attachment_id, 'large') : '';
                } elseif ($type === 'benefits') {
                    $content = '<ul>';
                    foreach (array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $body))) as $item) $content .= '<li>' . esc_html($item) . '</li>';
                    $content .= '</ul>';
                } elseif ($type === 'cta') {
                    $content = '<p>' . esc_html($body) . '</p><a class="mnbs-lp-cta" href="' . esc_url(add_query_arg(array('add-to-cart' => $product->get_id(), 'mnbs_landing_ref' => $id), wc_get_checkout_url())) . '">' . esc_html($section_title ? $section_title : $cta) . '</a>';
                    $section_title = '';
                } elseif ($type === 'testimonials') {
                    $content = '';
                    foreach (preg_split('/\r\n|\r|\n/', $body) as $quote) if (trim($quote)) $content .= '<blockquote>' . esc_html(trim($quote)) . '</blockquote>';
                } else {
                    $content = wp_kses_post(wpautop($body));
                }
                $background = isset($section['bg']) && preg_match('/^#[0-9a-fA-F]{6}$/', $section['bg']) ? $section['bg'] : '#ffffff';
                $text_color = isset($section['color']) && preg_match('/^#[0-9a-fA-F]{6}$/', $section['color']) ? $section['color'] : '#172033';
                $padding = isset($section['padding']) && in_array($section['padding'], array('small', 'medium', 'large'), true) ? $section['padding'] : 'medium';
                $padding_px = $padding === 'small' ? '16' : ($padding === 'large' ? '48' : '28');
                $out .= '<section style="background:' . esc_attr($background) . ';color:' . esc_attr($text_color) . ';padding:' . $padding_px . 'px;border-radius:14px" class="mnbs-lp-section mnbs-lp-custom-section mnbs-lp-block-' . esc_attr($type) . '">' . ($section_title ? '<h2>' . esc_html($section_title) . '</h2>' : '') . $content . '</section>';
            }
        }
        $ajax_url = esc_url(admin_url('admin-ajax.php'));
        $out .= '<script>(function(){var root=document.currentScript&&document.currentScript.parentNode;if(!root)return;var form=root.querySelector(".mnbs-lp-order");if(form){form.addEventListener("submit",function(){var d=new FormData();d.append("action","mnbs_landing_click");d.append("landing_id","' . (int) $id . '");d.append("nonce","' . esc_js($nonce) . '");if(navigator.sendBeacon){navigator.sendBeacon("' . $ajax_url . '",d);}else{fetch("' . $ajax_url . '",{method:"POST",body:d,credentials:"same-origin"});}});}var c=root.querySelector(".mnbs-lp-countdown");if(c){var end=new Date(c.dataset.end).getTime();var tick=function(){var left=end-Date.now();if(left<=0){c.textContent="Offer ended";return;}var d=Math.floor(left/86400000),h=Math.floor(left%86400000/3600000),m=Math.floor(left%3600000/60000),s=Math.floor(left%60000/1000);c.textContent="Offer ends in: "+d+"d "+h+"h "+m+"m "+s+"s";};tick();setInterval(tick,1000);}})();</script></div>';
        return $out;
    }
    public function attach_order_landing($order,$data){
        $id = isset($_REQUEST['mnbs_landing_ref']) ? absint(wp_unslash($_REQUEST['mnbs_landing_ref'])) : 0;
        if ($id && get_post_type($id) === 'mnbs_landing' && get_post_status($id) === 'publish' && (int)get_post_meta($id, '_product', true) > 0) {
            $order->update_meta_data('_mnbs_landing_id', $id);
        }
    }
    public function track_order_conversion($order_id,$old_status,$new_status,$order){if(!in_array($new_status,array('processing','completed'),true))return;$id=(int)$order->get_meta('_mnbs_landing_id');if(!$id)return;global $wpdb;$table=$wpdb->prefix.'mnbs_landing_stats';$exists=$wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE landing_id=%d AND order_id=%d AND event_type='purchase'",$id,$order_id));if(!$exists)$wpdb->insert($table,array('landing_id'=>$id,'order_id'=>$order_id,'event_type'=>'purchase','event_date'=>current_time('Y-m-d'),'session_hash'=>'','created_at'=>current_time('mysql')));}
    public function analytics_menu(){add_submenu_page('mnbs-dashboard','Landing Analytics','Landing Analytics','manage_woocommerce','mnbs-landing-analytics',array($this,'analytics_page'));}
    public function analytics_page(){if(!current_user_can('manage_woocommerce'))return;global $wpdb;$table=$wpdb->prefix.'mnbs_landing_stats';$rows=$wpdb->get_results("SELECT landing_id,SUM(event_type='view') views,SUM(event_type='click') clicks,SUM(event_type='purchase') purchases FROM $table GROUP BY landing_id ORDER BY views DESC LIMIT 100");echo '<div class="wrap"><h1>Landing Page Analytics</h1><p>Views and CTA clicks recorded by this plugin. This is first-party page activity, not a complete ad attribution report.</p><table class="widefat striped"><thead><tr><th>Landing Page</th><th>Views</th><th>CTA Clicks</th><th>Purchases</th><th>Click Rate</th></tr></thead><tbody>';foreach($rows as $r){$rate=$r->views?100*$r->clicks/$r->views:0;echo '<tr><td><a href="'.esc_url(get_edit_post_link($r->landing_id)).'">'.esc_html(get_the_title($r->landing_id)).'</a></td><td>'.(int)$r->views.'</td><td>'.(int)$r->clicks.'</td><td>'.(int)$r->purchases.'</td><td>'.esc_html(number_format($rate,1)).'%</td></tr>';}if(!$rows)echo '<tr><td colspan="5">No landing page activity yet.</td></tr>';echo '</tbody></table></div>';}
}
