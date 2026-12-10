<?php
if (!defined('ABSPATH')) exit;

class MNBS_Installer {
    public static function activate() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $sessions = $wpdb->prefix . 'mnbs_sessions';
        $abandoned = $wpdb->prefix . 'mnbs_abandoned';

        $sql1 = "CREATE TABLE $sessions (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            session_key varchar(64) NOT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            cart_data longtext NULL,
            status varchar(24) NOT NULL DEFAULT 'active',
            PRIMARY KEY  (id),
            UNIQUE KEY session_key (session_key),
            KEY status (status),
            KEY updated_at (updated_at)
        ) $charset;";

        $sql2 = "CREATE TABLE $abandoned (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            session_key varchar(64) NOT NULL,
            customer_name varchar(190) NULL,
            phone varchar(40) NULL,
            email varchar(190) NULL,
            address text NULL,
            consent_at datetime NULL,
            notice_shown_at datetime NULL,
            source_platform varchar(50) NOT NULL DEFAULT 'wordpress_woocommerce',
            source_event_id varchar(100) NULL,
            consent tinyint(1) NOT NULL DEFAULT 0,
            cart_data longtext NULL,
            cart_total decimal(18,2) NOT NULL DEFAULT 0,
            currency varchar(10) NOT NULL DEFAULT '',
            status varchar(24) NOT NULL DEFAULT 'abandoned',
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            converted_order_id bigint(20) unsigned NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY session_key (session_key),
            KEY phone (phone),
            KEY status (status),
            KEY updated_at (updated_at)
        ) $charset;";

        dbDelta($sql1);
        dbDelta($sql2);

        // Explicit, auditable expense ledger used by Module 11 reports.
        $expenses = $wpdb->prefix . 'mnbs_expenses';
        dbDelta("CREATE TABLE $expenses (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            expense_date date NOT NULL,
            category varchar(100) NOT NULL DEFAULT 'General',
            description varchar(255) NOT NULL DEFAULT '',
            amount decimal(18,2) NOT NULL DEFAULT 0,
            currency varchar(10) NOT NULL DEFAULT '',
            reference varchar(120) NOT NULL DEFAULT '',
            created_by bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY expense_date (expense_date),
            KEY category (category)
        ) $charset;");

        $fraud = $wpdb->prefix . 'mnbs_fraud_checks';
        $sql3 = "CREATE TABLE $fraud (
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
        dbDelta($sql3);

        $blacklist = $wpdb->prefix . 'mnbs_fraud_blacklist';
        $sql4 = "CREATE TABLE $blacklist (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            type varchar(20) NOT NULL,
            value_hash char(64) NOT NULL,
            reason varchar(255) NOT NULL DEFAULT '',
            created_by bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY type (type),
            KEY value_hash (value_hash)
        ) $charset;";
        dbDelta($sql4);

        $parcels = $wpdb->prefix . 'mnbs_parcels';
        $sql5 = "CREATE TABLE $parcels (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            order_id bigint(20) unsigned NOT NULL DEFAULT 0,
            provider varchar(30) NOT NULL,
            tracking_id varchar(120) NOT NULL DEFAULT '',
            consignment_id varchar(120) NOT NULL DEFAULT '',
            courier_charge decimal(18,2) NOT NULL DEFAULT 0,
            status varchar(30) NOT NULL DEFAULT 'pending',
            recipient_name varchar(190) NOT NULL DEFAULT '',
            recipient_phone varchar(40) NOT NULL DEFAULT '',
            recipient_address text NULL,
            notes text NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY order_id (order_id),
            KEY provider (provider),
            KEY tracking_id (tracking_id),
            KEY status (status),
            KEY created_at (created_at)
        ) $charset;";
        dbDelta($sql5);
        if (class_exists('MNBS_SMS')) MNBS_SMS::install();
        if (class_exists('MNBS_Ads')) MNBS_Ads::install();
        if (class_exists('MNBS_Landing')) MNBS_Landing::install();
        if (class_exists('MNBS_Staff')) MNBS_Staff::install();
        if (class_exists('MNBS_Sheets')) MNBS_Sheets::install();
        if (class_exists('MNBS_Security')) MNBS_Security::install();
        // Mark this schema version installed only when every plugin-owned table exists.
        // Legacy MNBM tables/options/meta are intentionally not imported.
        $required_tables = array(
            'mnbs_sessions',
            'mnbs_abandoned',
            'mnbs_expenses',
            'mnbs_fraud_checks',
            'mnbs_fraud_blacklist',
            'mnbs_parcels',
            'mnbs_sms_logs',
            'mnbs_ads_events',
            'mnbs_ads_spend',
            'mnbs_landing_stats',
            'mnbs_support_tickets',
            'mnbs_staff_activity',
            'mnbs_sheets_log',
            'mnbs_security_log'
        );
        $missing_tables = array();
        foreach ($required_tables as $table_suffix) {
            $table_name = $wpdb->prefix . $table_suffix;
            $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table_name)));
            if ($found !== $table_name) {
                $missing_tables[] = $table_name;
            }
        }

        if (empty($missing_tables) && empty($wpdb->last_error)) {
            update_option('mnbs_db_version', MNBS_VERSION);
            delete_option('mnbs_install_errors');
        } else {
            update_option('mnbs_install_errors', array(
                'missing_tables' => $missing_tables,
                'database_error' => (string) $wpdb->last_error,
                'checked_at' => current_time('mysql')
            ), false);
            error_log('MN Business Suite: schema installation incomplete. Missing tables: ' . implode(', ', $missing_tables) . '. Database error: ' . (string) $wpdb->last_error);
        }
    }
}
