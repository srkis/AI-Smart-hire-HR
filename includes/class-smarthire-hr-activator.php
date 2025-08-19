<?php
// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class SmartHire_HR_Activator {
    public static function activate() {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();

        $candidates_table = $wpdb->prefix . 'smarthire_candidates';
        $jobs_table = $wpdb->prefix . 'smarthire_jobs';

        $sql_candidates = "CREATE TABLE $candidates_table (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            job_id BIGINT(20) UNSIGNED NULL,
            name VARCHAR(255) NOT NULL,
            email VARCHAR(255) NOT NULL,
            position VARCHAR(255) NOT NULL,
            cv_path VARCHAR(255) NOT NULL,
            applied_at DATETIME NOT NULL,
            match_score FLOAT DEFAULT NULL,
            ai_summary TEXT DEFAULT NULL,
            saved_for_later TINYINT(1) NOT NULL DEFAULT 0,
            ai_details LONGTEXT NULL,
            PRIMARY KEY  (id),
            KEY job_id (job_id)
        ) $charset_collate;";

        $sql_jobs = "CREATE TABLE $jobs_table (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            title VARCHAR(255) NOT NULL,
            description LONGTEXT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (id)
        ) $charset_collate;";

        require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );
        dbDelta( $sql_candidates );
        dbDelta( $sql_jobs );
    }
} 