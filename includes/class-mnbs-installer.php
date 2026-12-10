<?php
if (!defined('ABSPATH')) exit;

class MNBS_Installer {
    /** Preserve legacy MN Business Management data while moving to MN Business Suite identifiers. */
    private static function migrate_legacy_data() {
        global $wpdb;
        if (get_option('mnbs_legacy_migration_done') === '1') return;

        $legacy_tables = array('abandoned', 'ads_events', 'ads_spend', 'expenses', 'fraud_blacklist', 'fraud_checks', 'landing_stats', 'parcels', 'security_log', 'sessions', 'sheets_log', 'sms_logs', 'staff_activity', 'support_tickets');
        $collisions = array();
        $migration_errors = array();

        foreach ($legacy_tables as $suffix) {
            $old = $wpdb->prefix . 'mnbm_' . $suffix;
            $new = $wpdb->prefix . 'mnbs_' . $suffix;
            $old_exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($old)));
            if ($old_exists !== $old) continue;
            $new_exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($new)));

            if ($new_exists === $new) {
                $old_columns = $wpdb->get_col("SHOW COLUMNS FROM `{$old}`", 0);
                $new_columns = $wpdb->get_col("SHOW COLUMNS FROM `{$new}`", 0);
                if ($old_columns && $old_columns === $new_columns) {
                    if ($wpdb->query("INSERT IGNORE INTO `{$new}` SELECT * FROM `{$old}`") === false) $migration_errors[] = $suffix;
                } else {
                    // Keep both tables untouched and flag for administrator review.
                    $collisions[] = $suffix;
                }
                continue;
            }

            if ($wpdb->query("RENAME TABLE `{$old}` TO `{$new}`") === false) $migration_errors[] = $suffix;
        }

        // Copy legacy options without deleting or overwriting either namespace.
        $wpdb->query(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload)
             SELECT REPLACE(option_name, 'mnbm_', 'mnbs_'), option_value, autoload
             FROM {$wpdb->options} WHERE option_name LIKE 'mnbm\\_%'"
        );

        // Copy WooCommerce post metadata (including COGS and attribution keys); retain old keys.
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->postmeta))) === $wpdb->postmeta) {
            $wpdb->query(
                "INSERT IGNORE INTO {$wpdb->postmeta} (post_id, meta_key, meta_value)
                 SELECT post_id, REPLACE(meta_key, '_mnbm_', '_mnbs_'), meta_value
                 FROM {$wpdb->postmeta} WHERE meta_key LIKE '\\_mnbm\\_%'"
            );
        }

        // Keep existing staff role slugs; only the plugin capability namespace changes.
        $landing_migrated = $wpdb->update($wpdb->posts, array('post_type' => 'mnbs_landing'), array('post_type' => 'mnbm_landing'), array('%s'), array('%s'));
        if ($landing_migrated) update_option('mnbs_rewrite_flush_pending', '1', false);

        if ($collisions) update_option('mnbs_legacy_migration_collisions', $collisions, false);
        if ($migration_errors) {
            update_option('mnbs_legacy_migration_errors', $migration_errors, false);
            return; // Retry failed table operations on the next request.
        }
        update_option('mnbs_legacy_migration_done', '1', false);
    }

    public static function activate() {
        global $wpdb;
        self::migrate_legacy_data();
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
        update_option('mnbs_db_version', MNBS_VERSION);
    }
}
