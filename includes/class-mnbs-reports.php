<?php
if (!defined('ABSPATH')) exit;

/** Reports & Analytics. Uses WooCommerce CRUD APIs and existing MN Business metadata/tables. */
class MNBS_Reports {
    private static $instance = null;
    public static function instance() { if (null === self::$instance) self::$instance = new self(); return self::$instance; }
    private function __construct() {
        add_action('admin_menu', array($this, 'menu'));
        add_action('admin_post_mnbs_reports_export', array($this, 'export'));
        add_action('admin_post_mnbs_report_expense_add', array($this, 'add_expense'));
    }
    public function menu() { add_submenu_page('mnbs-dashboard', 'Reports & Analytics', 'Reports & Analytics', 'manage_woocommerce', 'mnbs-reports', array($this, 'render')); }
    private function dates() {
        $end = isset($_GET['end']) ? sanitize_text_field(wp_unslash($_GET['end'])) : current_time('Y-m-d');
        $start = isset($_GET['start']) ? sanitize_text_field(wp_unslash($_GET['start'])) : date('Y-m-d', strtotime('-29 days', current_time('timestamp')));
        $valid_date = function($value) {
            if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) return false;
            $dt = DateTime::createFromFormat('!Y-m-d', $value);
            return $dt && $dt->format('Y-m-d') === $value;
        };
        if (!$valid_date($start)) $start = date('Y-m-d', strtotime('-29 days', current_time('timestamp')));
        if (!$valid_date($end)) $end = current_time('Y-m-d');
        if ($start > $end) { $swap = $start; $start = $end; $end = $swap; }
        return array($start, $end);
    }
    private function orders($start, $end) {
        if (!function_exists('wc_get_orders')) return array();
        return wc_get_orders(array('limit'=>5000,'type'=>'shop_order','status'=>array_keys(wc_get_order_statuses()),'date_created'=>$start.'...'.$end,'orderby'=>'date','order'=>'ASC','return'=>'objects'));
    }
    private function cost_for_item($item) {
        $p = $item->get_product(); if (!$p) return 0;
        $cost = (float)get_post_meta($p->get_id(), '_mnbs_unit_cost', true);
        if (!$cost && $p->is_type('variation')) $cost = (float)get_post_meta($p->get_parent_id(), '_mnbs_unit_cost', true);
        return max(0, $cost) * (float)$item->get_quantity();
    }
    private function rows($type, $orders, $start, $end) {
        $rows = array(); $money = function($v){ return round((float)$v, 2); };
        if ($type === 'expense') {
            global $wpdb; $t=$wpdb->prefix.'mnbs_expenses';
            $items=$wpdb->get_results($wpdb->prepare("SELECT * FROM $t WHERE expense_date BETWEEN %s AND %s ORDER BY expense_date DESC,id DESC",$start,$end),ARRAY_A);
            foreach ((array)$items as $e) $rows[]=array('Date'=>$e['expense_date'],'Category'=>$e['category'],'Description'=>$e['description'],'Amount'=>$money($e['amount']),'Currency'=>$e['currency'],'Reference'=>$e['reference'],'Created By'=>(int)$e['created_by']);
            return $rows;
        }
        if ($type === 'abandoned') {
            global $wpdb; $t=$wpdb->prefix.'mnbs_abandoned';
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$t)) === $t) {
                $items=$wpdb->get_results($wpdb->prepare("SELECT * FROM $t WHERE DATE(updated_at) BETWEEN %s AND %s ORDER BY updated_at DESC",$start,$end),ARRAY_A);
                foreach ((array)$items as $a) $rows[]=array('ID'=>$a['id']??'','Name'=>$a['name']??'','Phone'=>$a['phone']??'','Email'=>$a['email']??'','Status'=>$a['status']??'','Consent'=>$a['consent']??'','Updated'=>$a['updated_at']??'');
            }
            return $rows;
        }
        if ($type === 'courier') {
            global $wpdb; $t=$wpdb->prefix.'mnbs_parcels';
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$t)) === $t) {
                $items=$wpdb->get_results($wpdb->prepare("SELECT provider,status,COUNT(*) total,SUM(courier_charge) charges FROM $t WHERE DATE(created_at) BETWEEN %s AND %s GROUP BY provider,status ORDER BY provider,status",$start,$end),ARRAY_A);
                foreach ((array)$items as $a) $rows[]=array('Courier'=>$a['provider'],'Status'=>$a['status'],'Parcels'=>(int)$a['total'],'Courier Charges'=>$money($a['charges']));
            }
            return $rows;
        }
        if ($type === 'staff') {
            global $wpdb; $t=$wpdb->prefix.'mnbs_staff_activity';
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$t)) === $t) {
                $items=$wpdb->get_results($wpdb->prepare("SELECT user_id,action,COUNT(*) total FROM $t WHERE DATE(created_at) BETWEEN %s AND %s GROUP BY user_id,action ORDER BY user_id",$start,$end),ARRAY_A);
                foreach ((array)$items as $a) $rows[]=array('Staff User ID'=>$a['user_id'],'Action'=>$a['action'],'Activities'=>(int)$a['total']);
            }
            return $rows;
        }
        if (in_array($type,array('daily','weekly','monthly'),true)) {
            $g=array(); foreach($orders as $o){if(!in_array($o->get_status(),array('processing','completed','refunded'),true))continue;$dt=$o->get_date_created();if(!$dt)continue;$key=$type==='daily'?$dt->date_i18n('Y-m-d'):($type==='monthly'?$dt->date_i18n('Y-m'):$dt->date_i18n('o-\WW'));if(!isset($g[$key]))$g[$key]=array('Period'=>$key,'Orders'=>0,'Gross Sales'=>0,'Refunds'=>0,'Tax'=>0,'Net Sales'=>0);$g[$key]['Orders']++;$g[$key]['Gross Sales']+=(float)$o->get_total();$g[$key]['Refunds']+=(float)$o->get_total_refunded();$g[$key]['Tax']+=(float)$o->get_total_tax();}foreach($g as $v){$v['Net Sales']=$money($v['Gross Sales']-$v['Refunds']);$rows[]=$v;}return $rows;
        }
        if ($type === 'product') {
            $p = array();
            foreach ($orders as $o) {
                if (!in_array($o->get_status(), array('processing','completed','refunded'), true)) continue;
                foreach ($o->get_items() as $item_id => $it) {
                    $id = (int) $it->get_product_id(); if (!$id) continue;
                    if (!isset($p[$id])) $p[$id] = array('Product'=>$it->get_name(),'Qty'=>0,'Sales'=>0,'COGS'=>0,'Refunds'=>0);
                    $qty = max(0, (float) $it->get_quantity());
                    $refunded_qty = method_exists($o, 'get_qty_refunded_for_item') ? abs((float) $o->get_qty_refunded_for_item($item_id)) : 0;
                    $refunded_total = method_exists($o, 'get_total_refunded_for_item') ? abs((float) $o->get_total_refunded_for_item($item_id)) : 0;
                    $net_qty = max(0, $qty - $refunded_qty);
                    $line_sales = max(0, (float) $it->get_total());
                    $line_refund = min($line_sales, $refunded_total);
                    $unit_cost = $qty > 0 ? ($this->cost_for_item($it) / $qty) : 0;
                    $p[$id]['Qty'] += $net_qty;
                    $p[$id]['Sales'] += $line_sales;
                    $p[$id]['COGS'] += $unit_cost * $net_qty;
                    $p[$id]['Refunds'] += $line_refund;
                }
            }
            foreach ($p as $v) { $v['Qty'] = $money($v['Qty']); $v['Profit'] = $money($v['Sales'] - $v['COGS'] - $v['Refunds']); $rows[] = $v; }
            return $rows;
        }
        if ($type === 'campaign') {
            $c = array();
            foreach ($orders as $o) {
                if (!in_array($o->get_status(), array('processing','completed','refunded'), true)) continue;
                $name = (string) $o->get_meta('_mnbs_utm_campaign'); if ($name === '') $name = 'Unattributed';
                if (!isset($c[$name])) $c[$name] = array('Campaign'=>$name,'Orders'=>0,'Sales'=>0,'COGS'=>0,'Refunds'=>0);
                $c[$name]['Orders']++; $c[$name]['Sales'] += (float) $o->get_total(); $c[$name]['Refunds'] += (float) $o->get_total_refunded();
                foreach ($o->get_items() as $item_id => $it) {
                    $qty = max(0, (float) $it->get_quantity());
                    $refunded_qty = method_exists($o, 'get_qty_refunded_for_item') ? abs((float) $o->get_qty_refunded_for_item($item_id)) : 0;
                    $net_qty = max(0, $qty - $refunded_qty);
                    $unit_cost = $qty > 0 ? ($this->cost_for_item($it) / $qty) : 0;
                    $c[$name]['COGS'] += $unit_cost * $net_qty;
                }
            }
            foreach ($c as $v) { $v['Profit'] = $money($v['Sales'] - $v['COGS'] - $v['Refunds']); $rows[] = $v; }
            return $rows;
        }
        if ($type === 'customer') {
            $c=[];foreach($orders as $o){$email=$o->get_billing_email();if(!$email)continue;if(!isset($c[$email]))$c[$email]=array('Customer'=>$o->get_formatted_billing_full_name(),'Email'=>$email,'Orders'=>0,'Sales'=>0,'Refunds'=>0);$c[$email]['Orders']++;$c[$email]['Sales']+=(float)$o->get_total();$c[$email]['Refunds']+=(float)$o->get_total_refunded();}foreach($c as $v){$v['Net Sales']=$money($v['Sales']-$v['Refunds']);$rows[]=$v;}return $rows;
        }
        foreach($orders as $o){$status=$o->get_status();$total=(float)$o->get_total();$refund=(float)$o->get_total_refunded();$cogs=0;foreach($o->get_items() as $it)$cogs+=$this->cost_for_item($it);$base=array('Order ID'=>$o->get_id(),'Date'=>$o->get_date_created()?$o->get_date_created()->date_i18n('Y-m-d H:i'):'','Status'=>$status,'Customer'=>$o->get_formatted_billing_full_name(),'Email'=>$o->get_billing_email(),'Subtotal'=>$money($o->get_subtotal()),'Sales'=>$money($total),'Refunds'=>$money($refund),'Tax'=>$money($o->get_total_tax()),'COGS'=>$money($cogs),'Estimated Profit'=>$money($total-$refund-$cogs),'Payment'=>$o->get_payment_method_title(),'UTM Source'=>$o->get_meta('_mnbs_utm_source'),'UTM Campaign'=>$o->get_meta('_mnbs_utm_campaign'));
            if($type==='refund' && $refund<=0)continue;if($type==='tax' && (float)$o->get_total_tax()<=0)continue;$rows[]=$base;
        }
        return $rows;
    }
    private function types(){return array('sales'=>'Sales Detail','daily'=>'Daily Sales Report','weekly'=>'Weekly Sales Report','monthly'=>'Monthly Sales Report','product'=>'Product-wise Profit','campaign'=>'Campaign-wise Profit','courier'=>'Courier Delivery / Return','customer'=>'Customer-wise Sales','expense'=>'Expense Report','abandoned'=>'Abandoned Checkout','staff'=>'Staff Performance','refund'=>'Refund Report','tax'=>'Tax Report');}
    private function format_money($amount) {
        $currency = function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : '';
        return number_format_i18n((float) $amount, 2) . ($currency ? ' ' . $currency : '');
    }
    private function summary_metrics($orders, $start, $end) {
        $m = array('orders'=>0,'sales'=>0.0,'refunds'=>0.0,'cogs'=>0.0,'expenses'=>0.0);
        foreach ($orders as $o) {
            if (!in_array($o->get_status(), array('processing','completed','refunded'), true)) continue;
            $m['orders']++; $m['sales'] += (float) $o->get_total(); $m['refunds'] += (float) $o->get_total_refunded();
            foreach ($o->get_items() as $item_id => $item) { $qty = max(0, (float) $item->get_quantity()); $refunded_qty = method_exists($o, 'get_qty_refunded_for_item') ? abs((float) $o->get_qty_refunded_for_item($item_id)) : 0; $unit_cost = $qty > 0 ? ($this->cost_for_item($item) / $qty) : 0; $m['cogs'] += $unit_cost * max(0, $qty - $refunded_qty); }
        }
        global $wpdb; $table = $wpdb->prefix . 'mnbs_expenses';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table) {
            $m['expenses'] = (float) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(amount),0) FROM $table WHERE expense_date BETWEEN %s AND %s AND (currency = %s OR currency = '')", $start, $end, function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : ''));
        }
        return $m;
    }
    public function render(){if(!current_user_can('manage_woocommerce'))wp_die('Access denied');list($start,$end)=$this->dates();$type=isset($_GET['report'])?sanitize_key($_GET['report']):'sales';$types=$this->types();if(!isset($types[$type]))$type='sales';$orders=$this->orders($start,$end);$rows=$this->rows($type,$orders,$start,$end);$metrics=$this->summary_metrics($orders,$start,$end);$base=admin_url('admin.php?page=mnbs-reports');
        echo '<div class="wrap mnbs-reports"><h1>Reports &amp; Analytics</h1><p>Business reports from WooCommerce orders and available MN Business Suite records.</p><div class="notice notice-info inline"><p>Reports load up to 5,000 orders per selected date range to protect server memory. Narrow the date range for larger stores.</p></div><div class="mnbs-report-cards" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px;margin:16px 0">';
        $cards = array('Paid Orders'=>number_format_i18n($metrics['orders']),'Sales'=>$this->format_money($metrics['sales']),'Refunds'=>$this->format_money($metrics['refunds']),'Recorded COGS'=>$this->format_money($metrics['cogs']),'Recorded Expenses'=>$this->format_money($metrics['expenses']),'Est. Profit After Expenses'=>$this->format_money($metrics['sales']-$metrics['refunds']-$metrics['cogs']-$metrics['expenses']));
        foreach ($cards as $label=>$value) echo '<div style="background:#fff;border:1px solid #dce4ef;border-radius:10px;padding:14px;min-width:0"><div style="font-size:12px;color:#64748b;margin-bottom:6px">'.esc_html($label).'</div><strong style="font-size:19px;color:#142B4A">'.wp_kses_post($value).'</strong></div>';
        echo '</div><form method="get" style="display:flex;gap:10px;align-items:end;flex-wrap:wrap"><input type="hidden" name="page" value="mnbs-reports"><label>Report<br><select name="report">';foreach($types as $k=>$v)echo '<option value="'.esc_attr($k).'" '.selected($type,$k,false).'>'.esc_html($v).'</option>';echo '</select></label><label>Start date<br><input type="date" name="start" value="'.esc_attr($start).'"></label><label>End date<br><input type="date" name="end" value="'.esc_attr($end).'"></label><button class="button button-primary">Generate Report</button></form>';
        echo '<div style="margin:14px 0;display:flex;gap:8px;flex-wrap:wrap">';foreach(array('csv'=>'Export CSV','excel'=>'Export Excel-compatible CSV','pdf'=>'Print / Save as PDF') as $fmt){$url=wp_nonce_url(add_query_arg(array('action'=>'mnbs_reports_export','report'=>$type,'start'=>$start,'end'=>$end,'format'=>$fmt),admin_url('admin-post.php')),'mnbs_reports_export');echo '<a class="button" href="'.esc_url($url).'">'.esc_html($fmt==='pdf'?$fmt: $fmt).'</a>';}echo '</div>';
        if($type==='expense') { echo '<div class="mnbs-panel" style="background:#fff;padding:16px;margin:16px 0;border:1px solid #dcdcde"><h2>Add Business Expense</h2><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">'; wp_nonce_field('mnbs_report_expense_add'); echo '<input type="hidden" name="action" value="mnbs_report_expense_add"><p><label>Date <input type="date" name="expense_date" required value="'.esc_attr(current_time('Y-m-d')).'"></label> <label>Category <input name="category" required maxlength="100" placeholder="Rent, Salary, Utility"></label> <label>Description <input name="description" maxlength="255"></label></p><p><label>Amount <input type="number" name="amount" min="0.01" step="0.01" required></label> <label>Currency <input name="currency" maxlength="10" value="'.esc_attr(function_exists('get_woocommerce_currency')?get_woocommerce_currency():'BDT').'"></label> <label>Reference <input name="reference" maxlength="120"></label> <button class="button button-primary">Save Expense</button></p></form><p class="description">Expenses are stored as entries you explicitly add. Existing historical expenses are not fabricated or imported automatically.</p></div>'; }
        echo '<p><strong>'.esc_html($types[$type]).'</strong> — '.number_format_i18n(count($rows)).' rows</p><div style="overflow:auto"><table class="widefat striped"><thead><tr>';if($rows){foreach(array_keys($rows[0]) as $h)echo '<th>'.esc_html($h).'</th>';}else echo '<th>No report rows for selected period</th>';echo '</tr></thead><tbody>';foreach($rows as $r){echo '<tr>';foreach($r as $v)echo '<td>'.esc_html(is_scalar($v)?(string)$v:wp_json_encode($v)).'</td>';echo '</tr>';}echo '</tbody></table></div>';
        echo '<p class="description">Profit is estimated as sales minus recorded product COGS and refunds; it excludes unrecorded overhead, payment fees and shipping subsidies. Daily, weekly and monthly views use the selected date range and can be narrowed to the corresponding period.</p></div>';
    }
    public function add_expense(){
        if(!current_user_can('manage_woocommerce')) wp_die('Access denied',403);
        check_admin_referer('mnbs_report_expense_add');
        $date=sanitize_text_field(wp_unslash($_POST['expense_date']??''));
        $parsed_date = DateTime::createFromFormat('!Y-m-d', $date);
        if(!$parsed_date || $parsed_date->format('Y-m-d') !== $date) wp_die('Invalid expense date');
        $amount=isset($_POST['amount'])?(float)wp_unslash($_POST['amount']):0;
        if($amount<=0) wp_die('Expense amount must be greater than zero');
        global $wpdb; $t=$wpdb->prefix.'mnbs_expenses';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $t)) !== $t) wp_die('Expense ledger table is not installed. Please check plugin database setup.', 500);
        $inserted = $wpdb->insert($t,array('expense_date'=>$date,'category'=>sanitize_text_field(wp_unslash($_POST['category']??'General')),'description'=>sanitize_text_field(wp_unslash($_POST['description']??'')),'amount'=>$amount,'currency'=>sanitize_text_field(wp_unslash($_POST['currency']??(function_exists('get_woocommerce_currency')?get_woocommerce_currency():''))),'reference'=>sanitize_text_field(wp_unslash($_POST['reference']??'')),'created_by'=>get_current_user_id(),'created_at'=>current_time('mysql')),array('%s','%s','%s','%f','%s','%s','%d','%s'));
        if ($inserted === false) wp_die('Could not save expense: '.esc_html($wpdb->last_error), 500);
        wp_safe_redirect(add_query_arg(array('page'=>'mnbs-reports','report'=>'expense','start'=>$date,'end'=>$date),admin_url('admin.php'))); exit;
    }
    private function csv_safe_value($value) {
        if (!is_scalar($value)) $value = wp_json_encode($value);
        $value = (string) $value;
        if ($value !== '' && !is_numeric($value) && preg_match('/^[\s\x00-\x1F]*[=+@\-]/u', $value)) $value = "'" . $value;
        return $value;
    }
    public function export(){if(!current_user_can('manage_woocommerce'))wp_die('Access denied');check_admin_referer('mnbs_reports_export');list($ds,$de)=$this->dates();$type=isset($_GET['report'])?sanitize_key($_GET['report']):'sales';if(!isset($this->types()[$type]))wp_die('Invalid report');$rows=$this->rows($type,$this->orders($ds,$de),$ds,$de);$format=isset($_GET['format'])?sanitize_key($_GET['format']):'csv';$filename='mnbs-'.$type.'-'.$ds.'-to-'.$de;
        if($format==='pdf'){header('Content-Type: text/html; charset=utf-8');echo '<!doctype html><html><head><meta charset="utf-8"><title>'.esc_html($filename).'</title><style>body{font:12px Arial;padding:24px}table{border-collapse:collapse;width:100%}th,td{border:1px solid #bbb;padding:6px;text-align:left}h1{font-size:20px}@media print{button{display:none}}</style></head><body><button onclick="window.print()">Print / Save as PDF</button><h1>'.esc_html($this->types()[$type]).'</h1><p>'.esc_html($ds.' to '.$de).'</p><table><thead><tr>';if($rows)foreach(array_keys($rows[0]) as $h)echo '<th>'.esc_html($h).'</th>';echo '</tr></thead><tbody>';foreach($rows as $r){echo '<tr>';foreach($r as $v)echo '<td>'.esc_html((string)$v).'</td>';echo '</tr>';}echo '</tbody></table></body></html>';exit;}
        header('Content-Type: text/csv; charset=utf-8');header('Content-Disposition: attachment; filename="'.$filename.'.csv"');echo "\xEF\xBB\xBF";$out=fopen('php://output','w');if($rows){fputcsv($out,array_keys($rows[0]));foreach($rows as $r)fputcsv($out,array_map(array($this,'csv_safe_value'),array_values($r)));}fclose($out);exit;
    }
}
