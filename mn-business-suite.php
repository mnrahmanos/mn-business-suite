<?php
/**
 * Plugin Name: MN Business Suite
 * Description: Complete Business Management for WooCommerce.
 * Version: 1.0.3
 * Author: MD Minhajur Rahman
 * Text Domain: mn-business-suite
 * Requires at least: 6.2
 * Requires PHP: 7.4
 */
if (!defined('ABSPATH')) exit;

define('MNBS_VERSION', '1.0.3');
define('MNBS_FILE', __FILE__);
define('MNBS_PATH', plugin_dir_path(__FILE__));
define('MNBS_URL', plugin_dir_url(__FILE__));

require_once MNBS_PATH . 'includes/class-mnbs-installer.php';
require_once MNBS_PATH . 'includes/class-mnbs-core.php';
require_once MNBS_PATH . 'includes/class-mnbs-dashboard.php';
require_once MNBS_PATH . 'includes/class-mnbs-fraud.php';
require_once MNBS_PATH . 'includes/class-mnbs-courier.php';
require_once MNBS_PATH . 'includes/class-mnbs-sms.php';
require_once MNBS_PATH . 'includes/class-mnbs-ads.php';
require_once MNBS_PATH . 'includes/class-mnbs-landing.php';
require_once MNBS_PATH . 'includes/class-mnbs-staff.php';
require_once MNBS_PATH . 'includes/class-mnbs-sheets.php';
require_once MNBS_PATH . 'includes/class-mnbs-crm.php';
require_once MNBS_PATH . 'includes/class-mnbs-reports.php';
require_once MNBS_PATH . 'includes/class-mnbs-offers.php';
require_once MNBS_PATH . 'includes/class-mnbs-settings-hub.php';
require_once MNBS_PATH . 'includes/class-mnbs-security.php';
require_once MNBS_PATH . 'includes/class-mnbs-updater.php';
require_once MNBS_PATH . 'includes/integrations/class-mnbs-elementor-adapter.php';

add_filter('cron_schedules', function ($schedules) {
    if (!isset($schedules['mnbs_every_five_minutes'])) {
        $schedules['mnbs_every_five_minutes'] = array(
            'interval' => 5 * MINUTE_IN_SECONDS,
            'display' => 'Every Five Minutes (MN Business Suite)'
        );
    }
    return $schedules;
});
register_activation_hook(__FILE__, array('MNBS_Installer', 'activate'));
register_activation_hook(__FILE__, function () {
    if (!wp_next_scheduled('mnbs_mark_abandoned_checkouts')) {
        wp_schedule_event(time() + 300, 'mnbs_every_five_minutes', 'mnbs_mark_abandoned_checkouts');
    }
});
add_action('init', function () {
    if (!wp_next_scheduled('mnbs_mark_abandoned_checkouts')) {
        wp_schedule_event(time() + 300, 'mnbs_every_five_minutes', 'mnbs_mark_abandoned_checkouts');
    }
});
add_action('init', function () {
    if (get_option('mnbs_rewrite_flush_pending') === '1') {
        flush_rewrite_rules(false);
        delete_option('mnbs_rewrite_flush_pending');
    }
}, 99);
register_deactivation_hook(__FILE__, function () {
    $timestamp = wp_next_scheduled('mnbs_mark_abandoned_checkouts');
    if ($timestamp) wp_unschedule_event($timestamp, 'mnbs_mark_abandoned_checkouts');
    $courier_timestamp = wp_next_scheduled('mnbs_steadfast_scheduled_sync');
    if ($courier_timestamp) wp_unschedule_event($courier_timestamp, 'mnbs_steadfast_scheduled_sync');
});

add_action('plugins_loaded', function () {
    // Do not retry a failed schema install on every frontend request.
    // Admins can explicitly rerun the scoped schema check from Security & Backup.
    if (get_option('mnbs_db_version') !== MNBS_VERSION && !get_option('mnbs_install_errors')) {
        MNBS_Installer::activate();
    }
    MNBS_Core::instance();
    MNBS_Fraud::instance();
    MNBS_Courier::instance();
    MNBS_SMS::instance();
    MNBS_Ads::instance();
    MNBS_Landing::instance();
    MNBS_Staff::instance();
    MNBS_Sheets::instance();
    MNBS_CRM::instance();
    MNBS_Reports::instance();
    MNBS_Offers::instance();
    MNBS_Settings_Hub::instance();
    MNBS_Security::instance();
    MNBS_Updater::instance();
    MNBS_Elementor_Adapter::instance();
});
