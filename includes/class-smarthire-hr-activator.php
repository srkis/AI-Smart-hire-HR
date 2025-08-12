<?php
// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class SmartHire_HR_Activator {
    public static function activate() {
        global $wpdb;
        $table_name = $wpdb->prefix . 'smarthire_candidates';
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE $table_name (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(255) NOT NULL,
            email VARCHAR(255) NOT NULL,
            position VARCHAR(255) NOT NULL,
            cv_path VARCHAR(255) NOT NULL,
            applied_at DATETIME NOT NULL,
            match_score FLOAT DEFAULT NULL,
            ai_summary TEXT DEFAULT NULL,
            PRIMARY KEY  (id)
        ) $charset_collate;";

        require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );
        dbDelta( $sql );
    }
} 