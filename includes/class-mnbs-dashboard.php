<?php
if (!defined('ABSPATH')) exit;

/** Module 01: date-filtered master dashboard with explicit cost-source precedence. */
class MNBS_Dashboard {
    private static function date_range() {
        $today = current_time('Y-m-d');
        $start = isset($_GET['start']) ? sanitize_text_field(wp_unslash($_GET['start'])) : $today;
        $end = isset($_GET['end']) ? sanitize_text_field(wp_unslash($_GET['end'])) : $today;
        $valid = function($d) { return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false; };
        if (!$valid($start)) $start = $today;
        if (!$valid($end)) $end = $today;
        if ($start > $end) { $tmp = $start; $start = $end; $end = $tmp; }
        return array($start, $end);
    }
    private static function money($n) { return function_exists('wc_price') ? wp_strip_all_tags(wc_price((float)$n)) : number_format_i18n((float)$n, 2); }
    private static function get_orders($start, $end) {
        if (!function_exists('wc_get_orders')) return array();
        return wc_get_orders(array('limit'=>-1,'type'=>'shop_order','date_created'=>$start.' 00:00:00...'.$end.' 23:59:59','return'=>'objects','orderby'=>'date','order'=>'DESC'));
    }
    private static function is_paid($order) { return in_array($order->get_status(), array('processing','completed'), true); }
    private static function item_cogs($order) {
        $sum = 0;
        foreach ($order->get_items('line_item') as $item) {
            $product = $item->get_product(); if (!$product) continue;
            $unit = (float)get_post_meta($product->get_id(), '_mnbs_unit_cost', true);
            if (!$unit && $product->is_type('variation')) $unit = (float)get_post_meta($product->get_parent_id(), '_mnbs_unit_cost', true);
            $qty = max(0, (float)$item->get_quantity());
            $refunded_qty = abs((float)$order->get_qty_refunded_for_item($item->get_id()));
            $sum += $unit * max(0, $qty - $refunded_qty);
        }
        return $sum;
    }
    private static function source_costs($start, $end, $orders) {
        global $wpdb;
        $currency = function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : 'BDT';
        $from = $start.' 00:00:00'; $to = $end.' 23:59:59';
        $ads_table = $wpdb->prefix.'mnbs_ads_spend';
        $parcel_table = $wpdb->prefix.'mnbs_parcels';
        $sms_table = $wpdb->prefix.'mnbs_sms_logs';
        $expense_table = $wpdb->prefix.'mnbs_expenses';
        $ad_rows = $wpdb->get_results($wpdb->prepare("SELECT platform, COALESCE(SUM(amount),0) amount FROM {$ads_table} WHERE spend_date BETWEEN %s AND %s AND currency=%s GROUP BY platform", $start, $end, $currency));
        $ads=0; $meta_ads=0; $tiktok_ads=0; foreach((array)$ad_rows as $ar){$v=(float)$ar->amount;$ads+=$v;$platform=strtolower((string)$ar->platform);if(strpos($platform,'meta')!==false || strpos($platform,'facebook')!==false || strpos($platform,'instagram')!==false)$meta_ads+=$v;elseif(strpos($platform,'tiktok')!==false)$tiktok_ads+=$v;}
        $parcel = $wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(courier_charge),0) FROM {$parcel_table} WHERE created_at BETWEEN %s AND %s", $from, $to));
        $courier = (float)$parcel;
        $sms_count = (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$sms_table} WHERE created_at BETWEEN %s AND %s AND status IN ('accepted','sent','success')", $from, $to));
        $sms_settings = get_option('mnbs_sms_settings', array());
        $sms_unit = is_array($sms_settings) && isset($sms_settings['sms_unit_cost']) ? max(0,(float)$sms_settings['sms_unit_cost']) : 0;
        $sms = $sms_count * $sms_unit;
        $expenses = $wpdb->get_results($wpdb->prepare("SELECT category, SUM(amount) amount FROM {$expense_table} WHERE expense_date BETWEEN %s AND %s AND currency=%s GROUP BY category", $start, $end, $currency));
        $other = 0; $fallback_ads=0; $fallback_courier=0; $fallback_sms=0;
        foreach ((array)$expenses as $e) {
            $cat = strtolower(trim((string)$e->category)); $amount=(float)$e->amount;
            if (strpos($cat,'ad')!==false || strpos($cat,'বিজ্ঞাপন')!==false) { $fallback_ads += $amount; continue; }
            if (strpos($cat,'courier')!==false || strpos($cat,'delivery')!==false || strpos($cat,'কুরিয়ার')!==false) { $fallback_courier += $amount; continue; }
            if (strpos($cat,'sms')!==false || strpos($cat,'message')!==false) { $fallback_sms += $amount; continue; }
            $other += $amount;
        }
        // Source precedence prevents double counting: dedicated ledgers win; categorized expense entries are fallback only.
        if ($ads <= 0) { $ads = $fallback_ads; $meta_ads = $fallback_ads; }
        if ($courier <= 0) $courier = $fallback_courier;
        if ($sms <= 0) $sms = $fallback_sms;
        return array('ads'=>$ads,'meta_ads'=>$meta_ads,'tiktok_ads'=>$tiktok_ads,'courier'=>$courier,'sms'=>$sms,'other'=>$other,'currency'=>$currency,'sms_count'=>$sms_count);
    }
    public static function render() {
        if (!current_user_can('manage_woocommerce')) wp_die('Access denied',403);
        list($start,$end)=self::date_range();
        $orders=self::get_orders($start,$end);
        $counts=array('total'=>count($orders),'pending'=>0,'processing'=>0,'delivered'=>0,'cancelled'=>0,'returned'=>0);
        $gross=0; $refunds=0; $discounts=0; $net_sales=0; $cogs=0; $daily=array(); $products=array(); $recent=array(); $status_counts=array();
        foreach($orders as $o) {
            $st=$o->get_status();
            if ($st==='pending' || $st==='on-hold') $counts['pending']++;
            if ($st==='processing') $counts['processing']++;
            if ($st==='completed' || $st==='delivered') $counts['delivered']++;
            if ($st==='cancelled' || $st==='failed') $counts['cancelled']++;
            if ($st==='returned' || $st==='refunded') $counts['returned']++;
            $status_counts[$st]=isset($status_counts[$st])?$status_counts[$st]+1:1;
            if (self::is_paid($o)) {
                $order_total=(float)$o->get_total(); $refund=(float)$o->get_total_refunded();
                $discount = max(0,(float)$o->get_discount_total()); $gross += (float)$o->get_total() + $discount; $refunds += $refund; $discounts += $discount;
                $net_sales += max(0,$order_total-$refund);
                $cogs += self::item_cogs($o);
                $date=$o->get_date_created()?$o->get_date_created()->date_i18n('Y-m-d'):$start;
                if(!isset($daily[$date]))$daily[$date]=array('sales'=>0,'orders'=>0);
                $daily[$date]['sales'] += max(0,$order_total-$refund); $daily[$date]['orders']++;
                foreach($o->get_items('line_item') as $it){$pid=$it->get_product_id();$name=$it->get_name();if(!isset($products[$pid]))$products[$pid]=array('name'=>$name,'qty'=>0,'sales'=>0);$products[$pid]['qty']+=(int)$it->get_quantity();$products[$pid]['sales']+=(float)$it->get_total();}
            }
            if(count($recent)<8)$recent[]=$o;
        }
        $costs=self::source_costs($start,$end,$orders);
        $net_profit=$net_sales-$cogs-$costs['ads']-$costs['courier']-$costs['sms']-$costs['other'];
        $margin=$net_sales>0?($net_profit/$net_sales)*100:0;
        $roas=$costs['ads']>0?$net_sales/$costs['ads']:0;
        $ads_campaigns=array(); global $wpdb; $events=$wpdb->prefix.'mnbs_ads_events';
        $campaign_rows=$wpdb->get_results($wpdb->prepare("SELECT campaign, SUM(value) revenue FROM {$events} WHERE event_name='Purchase' AND created_at BETWEEN %s AND %s GROUP BY campaign ORDER BY revenue DESC LIMIT 1",$start.' 00:00:00',$end.' 23:59:59'));
        $best_campaign=$campaign_rows?$campaign_rows[0]:null;
        $low_stock=function_exists('wc_get_products')?wc_get_products(array('status'=>'publish','limit'=>100,'stock_status'=>'instock','return'=>'objects')):array();
        $low_items=array(); foreach($low_stock as $p){if($p->managing_stock() && $p->get_stock_quantity()!==null && $p->get_stock_quantity()<= (int)get_option('woocommerce_notify_low_stock_amount',2))$low_items[]=$p;}
        $max_sales=0; foreach($daily as $d)$max_sales=max($max_sales,$d['sales']);
        echo '<div class="wrap mnbs-wrap"><h1>Master Dashboard & Profit Calculation</h1><p class="description">Date-filtered business KPIs. Sales use Processing and Completed orders; COD collection is treated as payment collection, not additional revenue.</p>';
        echo '<form method="get" style="display:flex;gap:12px;align-items:end;flex-wrap:wrap;background:#fff;padding:14px;border:1px solid #dcdcde;border-radius:8px"><input type="hidden" name="page" value="mnbs-dashboard"><label>Start date<br><input type="date" name="start" value="'.esc_attr($start).'" required></label><label>End date<br><input type="date" name="end" value="'.esc_attr($end).'" required></label><button class="button button-primary">Apply Date Range</button><a class="button" href="'.esc_url(admin_url('admin.php?page=mnbs-dashboard')).'">Today</a><a class="button" href="'.esc_url(add_query_arg(array('page'=>'mnbs-dashboard','start'=>wp_date('Y-m-d',current_time('timestamp')-6*DAY_IN_SECONDS),'end'=>current_time('Y-m-d')),admin_url('admin.php'))).'">Last 7 Days</a><a class="button" href="'.esc_url(add_query_arg(array('page'=>'mnbs-dashboard','start'=>wp_date('Y-m-01',current_time('timestamp')),'end'=>current_time('Y-m-d')),admin_url('admin.php'))).'">This Month</a></form>';
        $cards=array(
            'Sales (Selected Range)'=>self::money($net_sales),'Total Orders'=>number_format_i18n($counts['total']),'Pending Orders'=>number_format_i18n($counts['pending']),'Processing Orders'=>number_format_i18n($counts['processing']),'Delivered Orders'=>number_format_i18n($counts['delivered']),'Cancelled Orders'=>number_format_i18n($counts['cancelled']),'Returned Orders'=>number_format_i18n($counts['returned']),'Gross Revenue (pre-discount)'=>self::money($gross),'Discounts'=>self::money($discounts),'Refunds'=>self::money($refunds),'Net Sales (after refund)'=>self::money($net_sales),'Product Cost (COGS)'=>self::money($cogs),'Facebook / Meta Ads Cost'=>self::money($costs['meta_ads']),'TikTok Ads Cost'=>self::money($costs['tiktok_ads']),'Courier Cost'=>self::money($costs['courier']),'SMS Cost (estimated)'=>self::money($costs['sms']),'Other Expenses'=>self::money($costs['other']),'Net Profit'=>self::money($net_profit),'Profit Margin'=>number_format_i18n($margin,2).' %','ROAS'=>number_format_i18n($roas,2).'x'
        );
        echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:12px;margin:18px 0">';foreach($cards as $label=>$value){$isprofit=$label==='Net Profit';echo '<div style="background:#fff;border:1px solid #dcdcde;border-radius:10px;padding:16px"><div style="color:#646970;font-size:12px;margin-bottom:8px">'.esc_html($label).'</div><strong style="font-size:22px;line-height:1.3">'.esc_html($value).'</strong></div>'; }echo '</div>';
        echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:16px"><section style="background:#fff;border:1px solid #dcdcde;border-radius:10px;padding:16px"><h2>Sales Analytics</h2><p class="description">Daily sales for the selected range.</p>';
        if(!$daily) echo '<p>No paid orders in this date range.</p>'; else {ksort($daily);foreach($daily as $date=>$d){$width=$max_sales>0?max(2,($d['sales']/$max_sales)*100):2;echo '<div style="margin:9px 0"><div style="display:flex;justify-content:space-between;gap:8px"><span>'.esc_html($date).'</span><strong>'.esc_html(self::money($d['sales'])).'</strong></div><div style="height:9px;background:#edf0f3;border-radius:8px;overflow:hidden"><div style="height:9px;width:'.esc_attr($width). '%;background:#2271b1"></div></div></div>';}}
        $weekly=array();$monthly=array();foreach($daily as $date=>$d){$ts=strtotime($date.' 12:00:00');$wk=wp_date('o-\WW',$ts);$mo=wp_date('Y-m',$ts);if(!isset($weekly[$wk]))$weekly[$wk]=array('sales'=>0,'orders'=>0);if(!isset($monthly[$mo]))$monthly[$mo]=array('sales'=>0,'orders'=>0);$weekly[$wk]['sales']+=$d['sales'];$weekly[$wk]['orders']+=$d['orders'];$monthly[$mo]['sales']+=$d['sales'];$monthly[$mo]['orders']+=$d['orders'];}
        echo '</section><section style="background:#fff;border:1px solid #dcdcde;border-radius:10px;padding:16px"><h2>Weekly / Monthly Analytics</h2><h3>Weekly</h3>';if(!$weekly)echo '<p>No weekly data.</p>';foreach($weekly as $k=>$v)echo '<p style="display:flex;justify-content:space-between"><span>'.esc_html($k).' · '.esc_html($v['orders']).' orders</span><strong>'.esc_html(self::money($v['sales'])).'</strong></p>';echo '<h3>Monthly</h3>';if(!$monthly)echo '<p>No monthly data.</p>';foreach($monthly as $k=>$v)echo '<p style="display:flex;justify-content:space-between"><span>'.esc_html($k).' · '.esc_html($v['orders']).' orders</span><strong>'.esc_html(self::money($v['sales'])).'</strong></p>';        echo '</section><section style="background:#fff;border:1px solid #dcdcde;border-radius:10px;padding:16px"><h2>Order Status Chart</h2>';if(!$status_counts)echo '<p>No orders found.</p>';foreach($status_counts as $st=>$n){$pct=$counts['total']>0?($n/$counts['total'])*100:0;echo '<div style="margin:9px 0"><div style="display:flex;justify-content:space-between"><span>'.esc_html(ucwords(str_replace('-',' ',$st))).'</span><strong>'.esc_html(number_format_i18n($n)).'</strong></div><div style="height:8px;background:#edf0f3;border-radius:8px;overflow:hidden"><div style="height:8px;width:'.esc_attr($pct).'% ;background:#2271b1"></div></div></div>'; }echo '</section></div>';
        uasort($products,function($a,$b){return $b['qty']<=>$a['qty'];});echo '<section style="background:#fff;border:1px solid #dcdcde;border-radius:10px;padding:16px;margin-top:16px"><h2>Top Selling Products</h2><table class="widefat striped"><thead><tr><th>Product</th><th>Quantity</th><th>Sales</th></tr></thead><tbody>';foreach(array_slice($products,0,8,true) as $p)echo '<tr><td>'.esc_html($p['name']).'</td><td>'.esc_html($p['qty']).'</td><td>'.esc_html(self::money($p['sales'])).'</td></tr>';if(!$products)echo '<tr><td colspan="3">No product sales in selected period.</td></tr>';echo '</tbody></table></section>';
        echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:16px;margin-top:16px"><section style="background:#fff;border:1px solid #dcdcde;border-radius:10px;padding:16px"><h2>Best Performing Campaign</h2>';if($best_campaign)echo '<p><strong>'.esc_html($best_campaign->campaign?:'Unattributed').'</strong></p><p>Tracked Purchase Revenue: '.esc_html(self::money($best_campaign->revenue)).'</p>';else echo '<p>No attributed Purchase events found for this date range.</p>';echo '<p class="description">Facebook/Meta and TikTok costs are split by the platform field in Ad Spend; other platform spend is included in total ROAS but shown separately in the breakdown.</p></section><section style="background:#fff;border:1px solid #dcdcde;border-radius:10px;padding:16px"><h2>Expense Breakdown</h2>';foreach(array('Product COGS'=>$cogs,'Facebook / Meta Ads'=>$costs['meta_ads'],'TikTok Ads'=>$costs['tiktok_ads'],'Other Recorded Ads'=>max(0,$costs['ads']-$costs['meta_ads']-$costs['tiktok_ads']),'Courier'=>$costs['courier'],'SMS (estimated)'=>$costs['sms'],'Other Expenses'=>$costs['other']) as $k=>$v)echo '<p style="display:flex;justify-content:space-between"><span>'.esc_html($k).'</span><strong>'.esc_html(self::money($v)).'</strong></p>';echo '<p class="description">Cost source precedence: dedicated Ads Spend / Parcel / SMS records are used first. Expense Ledger categories named Ads, Courier or SMS are fallback only, preventing duplicate subtraction. COD collections are not added to revenue.</p></section></div>';
        echo '<section style="background:#fff;border:1px solid #dcdcde;border-radius:10px;padding:16px;margin-top:16px"><h2>Recent Orders</h2><table class="widefat striped"><thead><tr><th>Order</th><th>Date</th><th>Customer</th><th>Status</th><th>Total</th><th>Refunded</th></tr></thead><tbody>';foreach($recent as $o)echo '<tr><td><a href="'.esc_url(admin_url('admin.php?page=mnbs-orders&view_order='.$o->get_id())).'">#'.(int)$o->get_id().'</a></td><td>'.esc_html($o->get_date_created()?$o->get_date_created()->date_i18n('Y-m-d H:i'):'').'</td><td>'.esc_html($o->get_formatted_billing_full_name()).'</td><td>'.esc_html(wc_get_order_status_name($o->get_status())).'</td><td>'.esc_html(self::money($o->get_total())).'</td><td>'.esc_html(self::money($o->get_total_refunded())).'</td></tr>';if(!$recent)echo '<tr><td colspan="6">No orders in this date range.</td></tr>';echo '</tbody></table></section>';
        echo '<section style="background:#fff;border:1px solid #dcdcde;border-radius:10px;padding:16px;margin-top:16px"><h2>Low Stock Alert</h2>';if(!$low_items)echo '<p>No products currently at or below the configured low-stock threshold.</p>';else{echo '<table class="widefat striped"><thead><tr><th>Product</th><th>SKU</th><th>Stock</th></tr></thead><tbody>';foreach(array_slice($low_items,0,20) as $p)echo '<tr><td>'.esc_html($p->get_name()).'</td><td>'.esc_html($p->get_sku()).'</td><td>'.esc_html($p->get_stock_quantity()).'</td></tr>';echo '</tbody></table>';}echo '</section>';
        echo '<p class="description">Accounting notes: Gross Revenue is order total before discounts; Net Sales is paid-order total after discounts and recorded refunds. Product COGS is based on _mnbs_unit_cost and excludes refunded quantities. Courier and ad expenses are deducted once using source precedence. SMS cost is an estimate from accepted SMS count × configured unit cost. Taxes remain included in WooCommerce order totals; COD collection is a settlement/payment event, not new revenue. Return shipping fees and packaging costs must be entered in Other Expenses unless separately integrated. Currency conversion is not performed.</p></div>';
    }
}
