<?php
// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class SmartHire_HR_Admin {
    private $table_name;
    private $jobs_table_name;
    private $per_page = 20;

    public function __construct() {
        global $wpdb;
        $this->table_name = $wpdb->prefix . 'smarthire_candidates';
        $this->jobs_table_name = $wpdb->prefix . 'smarthire_jobs';

        $this->ensure_schema();

        add_action( 'admin_menu', array( $this, 'register_menu' ) );

        // Action handlers
        add_action( 'admin_post_smarthire_save_jobdesc', array( $this, 'handle_save_jobdesc' ) );
        add_action( 'admin_post_smarthire_run_analysis', array( $this, 'handle_run_analysis' ) );
        add_action( 'admin_post_smarthire_analyze_one', array( $this, 'handle_analyze_one' ) );
        add_action( 'admin_post_smarthire_delete_candidate', array( $this, 'handle_delete_candidate' ) );
        add_action( 'admin_post_smarthire_toggle_save', array( $this, 'handle_toggle_save' ) );
        add_action( 'admin_post_smarthire_assign_job', array( $this, 'handle_assign_job' ) );
        add_action( 'admin_post_smarthire_bulk_assign_job', array( $this, 'handle_bulk_assign_job' ) );
        add_action( 'admin_post_smarthire_unassign_job', array( $this, 'handle_unassign_job' ) );
        add_action( 'admin_post_smarthire_bulk_unassign_job', array( $this, 'handle_bulk_unassign_job' ) );
        

        // Jobs: CRUD and analysis
        add_action( 'admin_post_smarthire_job_save', array( $this, 'handle_job_save' ) );
        add_action( 'admin_post_smarthire_job_delete', array( $this, 'handle_job_delete' ) );
        add_action( 'admin_post_smarthire_run_analysis_job', array( $this, 'handle_run_analysis_job' ) );
    }

    private function ensure_schema() {
        global $wpdb;
        $exists = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$this->table_name} LIKE %s", 'saved_for_later' ) );
        if ( empty( $exists ) ) {
            $wpdb->query( "ALTER TABLE {$this->table_name} ADD COLUMN saved_for_later TINYINT(1) NOT NULL DEFAULT 0" );
        }
        $exists2 = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$this->table_name} LIKE %s", 'ai_details' ) );
        if ( empty( $exists2 ) ) {
            $wpdb->query( "ALTER TABLE {$this->table_name} ADD COLUMN ai_details LONGTEXT NULL" );
        }
        $exists3 = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$this->table_name} LIKE %s", 'job_id' ) );
        if ( empty( $exists3 ) ) {
            $wpdb->query( "ALTER TABLE {$this->table_name} ADD COLUMN job_id BIGINT(20) UNSIGNED NULL" );
            $wpdb->query( "ALTER TABLE {$this->table_name} ADD INDEX job_id (job_id)" );
        }

        // Ensure jobs table exists
        $jobs_table = $wpdb->prefix . 'smarthire_jobs';
        $has_jobs = $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $jobs_table ) );
        if ( $has_jobs !== $jobs_table ) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
            $charset_collate = $wpdb->get_charset_collate();
            $sql_jobs = "CREATE TABLE $jobs_table (
                id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                title VARCHAR(255) NOT NULL,
                description LONGTEXT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (id)
            ) $charset_collate;";
            dbDelta( $sql_jobs );
        }
    }

    public function register_menu() {
        // Main page is Settings (Gemini settings + help)
        add_menu_page(
            'SmartHire HR',
            'SmartHire HR',
            'manage_options',
            'smarthire-hr',
            array( $this, 'render_settings_page' ),
            'dashicons-id',
            56
        );

        // Jobs list
        add_submenu_page(
            'smarthire-hr',
            'Jobs',
            'Jobs',
            'manage_options',
            'smarthire-hr-jobs',
            array( $this, 'render_jobs_page' )
        );

        // All candidates list
        add_submenu_page(
            'smarthire-hr',
            'Candidates',
            'Candidates',
            'manage_options',
            'smarthire-hr-candidates',
            array( $this, 'render_candidates_page' )
        );

        // Hidden edit page slug for a single job
        add_submenu_page(
            null,
            'Edit Job',
            'Edit Job',
            'manage_options',
            'smarthire-hr-job',
            array( $this, 'render_job_edit_page' )
        );

        // Saved candidates (global)
        add_submenu_page(
            'smarthire-hr',
            'Saved for later',
            'Saved for later',
            'manage_options',
            'smarthire-hr-saved',
            array( $this, 'render_saved_page' )
        );
    }

    private function get_allowed_orderby_fields() {
        return array(
            'applied_at' => 'applied_at',
            'match_score' => 'match_score',
            'name' => 'name',
            'position' => 'position',
        );
    }

    private function get_sorting() {
        $allowed = $this->get_allowed_orderby_fields();
        $orderby = isset( $_GET['orderby'] ) ? sanitize_key( $_GET['orderby'] ) : 'match_score';
        $order = isset( $_GET['order'] ) ? strtoupper( sanitize_text_field( $_GET['order'] ) ) : 'DESC';
        if ( ! isset( $allowed[ $orderby ] ) ) {
            $orderby = 'match_score';
        }
        if ( ! in_array( $order, array( 'ASC', 'DESC' ), true ) ) {
            $order = 'DESC';
        }
        return array( $allowed[ $orderby ], $order );
    }

    private function get_pagination() {
        $paged = isset( $_GET['paged'] ) ? max( 1, intval( $_GET['paged'] ) ) : 1;
        $offset = ( $paged - 1 ) * $this->per_page;
        return array( $paged, $offset );
    }

    private function get_filters() {
        $position = isset( $_GET['position'] ) ? sanitize_text_field( $_GET['position'] ) : '';
        $score_bucket = isset( $_GET['score'] ) ? sanitize_text_field( $_GET['score'] ) : '';
        list( $score_min, $score_max ) = $this->parse_score_bucket( $score_bucket );
        return array(
            'position' => $position,
            'score_bucket' => $score_bucket,
            'score_min' => $score_min,
            'score_max' => $score_max,
        );
    }

    private function build_where_clause( $filters, &$params, $only_saved = false ) {
        global $wpdb;
        $where = ' WHERE 1=1';
        if ( ! empty( $filters['position'] ) ) {
            $like = '%' . $wpdb->esc_like( $filters['position'] ) . '%';
            $where .= ' AND position LIKE %s';
            $params[] = $like;
        }
        // Match score range filter
        $hasMin = isset( $filters['score_min'] ) && $filters['score_min'] !== null && $filters['score_min'] !== '';
        $hasMax = isset( $filters['score_max'] ) && $filters['score_max'] !== null && $filters['score_max'] !== '';
        if ( $hasMin && $hasMax ) {
            $where .= ' AND match_score BETWEEN %f AND %f';
            $params[] = (float) $filters['score_min'];
            $params[] = (float) $filters['score_max'];
        } elseif ( $hasMin ) {
            $where .= ' AND match_score >= %f';
            $params[] = (float) $filters['score_min'];
        } elseif ( $hasMax ) {
            $where .= ' AND match_score <= %f';
            $params[] = (float) $filters['score_max'];
        }
        if ( $only_saved ) {
            $where .= ' AND saved_for_later = 1';
        }
        return $where;
    }

    private function get_score_bucket_options() {
        return array(
            '' => 'Any match score',
            '0-10' => '0–10% (very low)',
            '10-30' => '10–30%',
            '30-50' => '30–50%',
            '50-70' => '50–70%',
            '70-90' => '70–90%',
            '90-100' => '90–100% (top matches)',
            '50+' => '50% and above',
        );
    }

    private function parse_score_bucket( $bucket ) {
        $bucket = trim( (string) $bucket );
        if ( $bucket === '' ) { return array( null, null ); }
        if ( substr( $bucket, -1 ) === '+' ) {
            $min = floatval( rtrim( $bucket, '+' ) );
            return array( $min, null );
        }
        if ( strpos( $bucket, '-' ) !== false ) {
            list( $min, $max ) = array_map( 'floatval', explode( '-', $bucket, 2 ) );
            if ( $min > $max ) { $t = $min; $min = $max; $max = $t; }
            return array( $min, $max );
        }
        // Fallback: treat as minimum
        $val = floatval( $bucket );
        return array( $val, null );
    }

    private function render_controls() {
        $api_key  = get_option( 'smarthire_hr_gemini_api_key', '' );
        $model    = get_option( 'smarthire_hr_gemini_model', 'gemini-2.5-flash' );
        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:12px 0;">';
        wp_nonce_field( 'smarthire_save_jobdesc', 'smarthire_nonce' );
        echo '<input type="hidden" name="action" value="smarthire_save_jobdesc" />';

        echo '<h2 style="margin-top:0;">Gemini settings</h2>';
        echo '<p><label>API key<br><input type="password" name="gemini_api_key" value="' . esc_attr( $api_key ) . '" style="width:420px;" autocomplete="off" /></label></p>';
        echo '<p><label>Model<br><input type="text" name="gemini_model" value="' . esc_attr( $model ) . '" style="width:420px;" placeholder="gemini-2.5-flash" /></label></p>';

        echo '<p><button class="button button-primary" type="submit">Save settings</button></p>';
        echo '</form>';
    }

    public function render_candidates_page() {
        echo '<!-- DEBUG: render_candidates_page called -->';
        $this->render_table_page( false );
    }

    public function render_saved_page() {
        $this->render_table_page( true );
    }

    private function render_table_page( $only_saved ) {
        echo '<!-- DEBUG: render_table_page called, only_saved: ' . ( $only_saved ? 'true' : 'false' ) . ' -->';
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'smarthire-hr' ) );
        }

        global $wpdb;
        list( $orderby, $order ) = $this->get_sorting();
        list( $paged, $offset ) = $this->get_pagination();
        $filters = $this->get_filters();

        $params = array();
        $where = $this->build_where_clause( $filters, $params, $only_saved );

        // Count total
        $count_sql = "SELECT COUNT(*) FROM {$this->table_name} {$where}";
        $total_items = (int) $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) );

        // Fetch rows
        $data_sql = "SELECT id, job_id, name, email, position, cv_path, applied_at, match_score, ai_summary, saved_for_later, ai_details
                     FROM {$this->table_name}
                     {$where}
                     ORDER BY {$orderby} {$order}
                     LIMIT %d OFFSET %d";
        $data_params = array_merge( $params, array( $this->per_page, $offset ) );
        $rows = $wpdb->get_results( $wpdb->prepare( $data_sql, $data_params ) );

        // Determine the correct base slug based on current page
        $current_page = isset( $_GET['page'] ) ? sanitize_text_field( $_GET['page'] ) : '';
        if ( $only_saved ) {
            $base_slug = 'smarthire-hr-saved';
        } elseif ( $current_page === 'smarthire-hr-candidates' ) {
            $base_slug = 'smarthire-hr-candidates';
        } else {
            $base_slug = 'smarthire-hr';
        }
        $base_url = admin_url( 'admin.php?page=' . $base_slug );
        $current_url = remove_query_arg( array( 'paged' ), $_SERVER['REQUEST_URI'] );
        $total_pages = max( 1, ceil( $total_items / $this->per_page ) );

        echo '<div class="wrap">';
        // Set appropriate title based on page type
        if ( $only_saved ) {
            $title = 'Saved candidates';
        } elseif ( $current_page === 'smarthire-hr-candidates' ) {
            $title = 'All candidates';
        } else {
            $title = 'Candidates';
        }
        echo '<h1>SmartHire HR – ' . esc_html( $title ) . '</h1>';

        // Admin notices
        if ( isset( $_GET['saved'] ) ) {
            echo '<div class="notice notice-success is-dismissible"><p>Job description saved.</p></div>';
        }
        if ( isset( $_GET['analyzed'] ) ) {
            echo '<div class="notice notice-success is-dismissible"><p>AI analysis completed.</p></div>';
        }
        if ( isset( $_GET['deleted'] ) ) {
            echo '<div class="notice notice-success is-dismissible"><p>Candidate deleted.</p></div>';
        }
        if ( isset( $_GET['savedtoggle'] ) ) {
            echo '<div class="notice notice-success is-dismissible"><p>Saved status updated.</p></div>';
        }
        if ( isset( $_GET['fallback'] ) || get_transient( 'smarthire_hr_last_fallback' ) ) {
            echo '<div class="notice notice-warning is-dismissible"><p>Some analyses used a fallback (likely missing/invalid Gemini settings or API issue). Results may be approximate.</p></div>';
        }
        if ( isset( $_GET['jobassigned'] ) ) {
            echo '<div class="notice notice-success is-dismissible"><p>Candidate assignment updated.</p></div>';
        }
        if ( isset( $_GET['bulkassigned'] ) ) {
            $count = isset( $_GET['count'] ) ? intval( $_GET['count'] ) : 0;
            echo '<div class="notice notice-success is-dismissible"><p>' . $count . ' candidates assigned to job.</p></div>';
        }
        if ( isset( $_GET['bulkdeleted'] ) ) {
            $count = isset( $_GET['count'] ) ? intval( $_GET['count'] ) : 0;
            echo '<div class="notice notice-success is-dismissible"><p>' . $count . ' candidates deleted.</p></div>';
        }
        if ( isset( $_GET['unassigned'] ) ) {
            $status = isset( $_GET['unassigned'] ) ? intval( $_GET['unassigned'] ) : 0;
            if ( $status ) {
                echo '<div class="notice notice-success is-dismissible"><p>Candidate unassigned from job.</p></div>';
            } else {
                echo '<div class="notice notice-warning is-dismissible"><p>Candidate was not assigned to any job.</p></div>';
            }
        }
        if ( isset( $_GET['bulkunassigned'] ) ) {
            $count = isset( $_GET['count'] ) ? intval( $_GET['count'] ) : 0;
            echo '<div class="notice notice-success is-dismissible"><p>' . $count . ' candidates unassigned from jobs.</p></div>';
        }
        if ( isset( $_GET['delete_warning'] ) ) {
            $warning_data = isset( $_GET['warning_data'] ) ? base64_decode( $_GET['warning_data'] ) : '';
            if ( $warning_data ) {
                $candidates = json_decode( $warning_data, true );
                if ( $candidates ) {
                    echo '<div class="notice notice-warning is-dismissible">';
                    echo '<p><strong>Warning:</strong> The following candidates have job assignments and will be removed from all positions:</p>';
                    echo '<ul>';
                    foreach ( $candidates as $candidate ) {
                        echo '<li>' . esc_html( $candidate['name'] ) . ' - ' . esc_html( $candidate['position'] ) . '</li>';
                    }
                    echo '</ul>';
                    echo '<p><a href="' . esc_url( add_query_arg( 'confirm_delete', '1', remove_query_arg( array( 'delete_warning', 'warning_data' ) ) ) ) . '" class="button button-primary">Confirm Delete</a> ';
                    echo '<a href="' . esc_url( remove_query_arg( array( 'delete_warning', 'warning_data' ) ) ) . '" class="button">Cancel</a></p>';
                    echo '</div>';
                }
            }
        }
        // Handle confirmed deletion after warning
        if ( isset( $_GET['confirm_delete'] ) && isset( $_GET['warning_data'] ) ) {
            $warning_data = base64_decode( $_GET['warning_data'] );
            if ( $warning_data ) {
                $candidates = json_decode( $warning_data, true );
                if ( $candidates ) {
                    global $wpdb;
                    $count = 0;
                    foreach ( $candidates as $candidate ) {
                        // Find candidate by name and position to get ID
                        $candidate_row = $wpdb->get_row( $wpdb->prepare( 
                            "SELECT id, cv_path FROM {$this->table_name} WHERE name = %s AND position = %s", 
                            $candidate['name'], 
                            $candidate['position'] 
                        ) );
                        if ( $candidate_row ) {
                            $this->delete_cv_file_by_url( $candidate_row->cv_path );
                            $wpdb->delete( $this->table_name, array( 'id' => $candidate_row->id ), array( '%d' ) );
                            $count++;
                        }
                    }
                    echo '<div class="notice notice-success is-dismissible"><p>' . $count . ' candidates deleted after confirmation.</p></div>';
                }
            }
        }

        if ( ! $only_saved ) {
            $this->render_controls();
            $this->render_scoring_help();
        }

        // Filters
        echo '<form method="get" style="margin-bottom:12px;">';
        echo '<input type="hidden" name="page" value="' . esc_attr( $base_slug ) . '" />';
        echo '<label>Position: <input type="text" name="position" value="' . esc_attr( $filters['position'] ) . '" /></label> ';
        // Score bucket select
        $score_options = $this->get_score_bucket_options();
        echo '<label> Match score: <select name="score">';
        foreach ( $score_options as $val => $label ) {
            $selected = ( isset( $filters['score_bucket'] ) && $filters['score_bucket'] === $val ) ? ' selected' : '';
            echo '<option value="' . esc_attr( $val ) . '"' . $selected . '>' . esc_html( $label ) . '</option>';
        }
        echo '</select></label> ';
        echo '<button class="button">Filter</button> ';
        echo '<a class="button" href="' . esc_url( $base_url ) . '">Reset</a>';
        echo '</form>';

        // Start bulk actions form (controls only)
        echo '<form method="post" id="smarthire-bulk-form" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
        wp_nonce_field( 'smarthire_bulk_assign_job' );
        echo '<input type="hidden" name="action" value="smarthire_bulk_assign_job" />';
        // Bulk actions (inside form)
        if ( ! $only_saved ) {
            $this->render_bulk_actions();
        }
        // Close bulk actions form before table to avoid nested forms
        echo '</form>';

        // Table
        echo '<table class="widefat fixed striped">';
        echo '<thead><tr>';
        echo '<td class="manage-column column-cb check-column"><input type="checkbox" id="cb-select-all-1" /></td>';
        $headers = array(
            'name' => 'Name',
            'email' => 'Email',
            'position' => 'Position',
            'applied_at' => 'Applied At',
            'cv' => 'CV',
            'match_score' => 'Match Score',
            'ai_summary' => 'AI Summary',
        );

        foreach ( $headers as $key => $label ) {
            if ( in_array( $key, array( 'name', 'position', 'applied_at', 'match_score' ), true ) ) {
                $new_order = ( isset( $_GET['orderby'] ) && $_GET['orderby'] === $key && isset( $_GET['order'] ) && strtoupper( $_GET['order'] ) === 'ASC' ) ? 'DESC' : 'ASC';
                $link = add_query_arg( array( 'orderby' => $key, 'order' => $new_order, 'paged' => false ), $current_url );
                echo '<th scope="col"><a href="' . esc_url( $link ) . '"><strong>' . esc_html( $label ) . '</strong></a></th>';
            } else {
                echo '<th scope="col"><strong>' . esc_html( $label ) . '</strong></th>';
            }
        }
        echo '</tr></thead>';

        echo '<tbody>';
        if ( empty( $rows ) ) {
            echo '<tr><td colspan="8">No candidates found.</td></tr>';
        } else {
            // Fetch jobs list once
            $jobs = $wpdb->get_results( "SELECT id, title FROM {$this->jobs_table_name} ORDER BY updated_at DESC" );
            foreach ( $rows as $row ) {
                $analyze_url = wp_nonce_url( admin_url( 'admin-post.php?action=smarthire_analyze_one&id=' . intval( $row->id ) ), 'smarthire_analyze_one_' . intval( $row->id ) );
                $toggle_url = wp_nonce_url( admin_url( 'admin-post.php?action=smarthire_toggle_save&id=' . intval( $row->id ) ), 'smarthire_toggle_save_' . intval( $row->id ) );
                $delete_url = wp_nonce_url( admin_url( 'admin-post.php?action=smarthire_delete_candidate&id=' . intval( $row->id ) ), 'smarthire_delete_' . intval( $row->id ) );

                $details_data = '';
                if ( isset( $row->ai_details ) && ! empty( $row->ai_details ) ) {
                    $details_data = htmlspecialchars( $row->ai_details, ENT_QUOTES, 'UTF-8' );
                $details_link = '<a href="#" class="smarthire-view-details" data-details="' . $details_data . '">View details</a>';
                } else {
                    $details_link = '<span style="color: #999;">No AI analysis yet</span>';
                }

                echo '<tr>';
                echo '<th scope="row" class="check-column"><input type="checkbox" name="candidate_ids[]" value="' . intval( $row->id ) . '" /></th>';
                echo '<td>' . esc_html( $row->name ) . '<div class="row-actions">'
                    . '<a href="' . esc_url( $analyze_url ) . '">Analyze</a> | '
                    . '<a href="' . esc_url( $toggle_url ) . '">' . ( $row->saved_for_later ? 'Unsave' : 'Save for later' ) . '</a> | '
                    . $details_link . ' | '
                    . ( $row->job_id ? '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=smarthire_unassign_job&id=' . intval( $row->id ) ), 'smarthire_unassign_job_' . intval( $row->id ) ) ) . '">Unassign</a> | ' : '' )
                    . '<a href="' . esc_url( $delete_url ) . '" onclick="return confirm(\'Delete this candidate and their CV file?\');">Delete</a>'
                    . '</div>';
                // Inline assign job form
                echo '<div style="margin-top:6px;">Assign job: ';
                echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block; margin:0;">';
                wp_nonce_field( 'smarthire_assign_job_' . intval( $row->id ) );
                echo '<input type="hidden" name="action" value="smarthire_assign_job" />';
                echo '<input type="hidden" name="id" value="' . intval( $row->id ) . '" />';
                echo '<select name="job_id" style="max-width:220px;">';
                echo '<option value="0">— Unassigned —</option>';
                if ( ! empty( $jobs ) ) {
                    foreach ( $jobs as $job ) {
                        $sel = ( isset( $row->job_id ) && intval( $row->job_id ) === intval( $job->id ) ) ? ' selected' : '';
                        echo '<option value="' . intval( $job->id ) . '"' . $sel . '>' . esc_html( $job->title ) . '</option>';
                    }
                }
                echo '</select> ';
                echo '<button class="button">Assign</button>';
                echo '</form></div>';
                echo '</td>';
                echo '<td><a href="mailto:' . esc_attr( $row->email ) . '">' . esc_html( $row->email ) . '</a></td>';
                echo '<td>' . esc_html( $row->position ) . '</td>';
                echo '<td>' . esc_html( mysql2date( 'Y-m-d H:i', $row->applied_at ) ) . '</td>';
                $cv_link = ! empty( $row->cv_path ) ? '<a href="' . esc_url( $row->cv_path ) . '" target="_blank" rel="noopener">Open</a>' : '-';
                echo '<td>' . $cv_link . '</td>';
                $score = is_null( $row->match_score ) ? '-' : number_format_i18n( floatval( $row->match_score ), 2 ) . '%';
                echo '<td>' . esc_html( $score ) . '</td>';
                $summary = ! empty( $row->ai_summary ) ? esc_html( wp_html_excerpt( $row->ai_summary, 160, '…' ) ) : '-';
                echo '<td>' . $summary . '</td>';
                echo '</tr>';
            }
        }
        echo '</tbody>';
        echo '</table>';

        // Charts (ispod tabele)
        $chart_candidates = array();
        if ( ! empty( $rows ) ) {
            foreach ( $rows as $row ) {
                $details_decoded = null;
                if ( isset( $row->ai_details ) && ! empty( $row->ai_details ) ) {
                    $decoded = json_decode( $row->ai_details, true );
                    if ( is_array( $decoded ) ) {
                        $details_decoded = $decoded;
                    }
                }
                $chart_candidates[] = array(
                    'id' => (int) $row->id,
                    'name' => (string) $row->name,
                    'match_score' => is_null( $row->match_score ) ? null : (float) $row->match_score,
                    'ai_details' => $details_decoded,
                );
            }
        }
        echo '<div id="smarthire-charts-bottom" style="margin:16px 0;">';
        echo '<h2 style="margin:0 0 8px;">Candidate charts</h2>';
        if ( ! empty( $chart_candidates ) ) {
            echo '<div style="display:flex;gap:16px;flex-wrap:wrap;">';
            echo '<div style="flex:1 1 420px;min-width:320px;background:#fff;border:1px solid #ccd0d4;padding:12px;border-radius:4px;"><h3 style="margin:0 0 8px;">Match scores</h3><canvas id="smarthire-bar-bottom"></canvas><div id="smarthire-bar-bottom-msg" style="color:#666;margin-top:8px;display:none;"></div></div>';
            echo '<div style="flex:1 1 420px;min-width:320px;background:#fff;border:1px solid #ccd0d4;padding:12px;border-radius:4px;"><h3 style="margin:0 0 8px;">Top matched skills (radar)</h3><canvas id="smarthire-radar-bottom"></canvas></div>';
            echo '</div>';
        } else {
            echo '<p style="margin:0;color:#666;">Nema prikazanih kandidata za grafikon. Primeni filtere ili pokreni AI analizu kako bi se pojavili podaci.</p>';
        }
        echo '</div>';

            $chart_json_bottom = wp_json_encode( $chart_candidates );
            echo <<<'JS'
<script>
(function(){
  var dataBottom = 
JS;
            echo $chart_json_bottom ? $chart_json_bottom : '[]';
            echo <<<'JS'
  ;
  function ensureChartJs(callback){
    if (window.Chart) { callback(); return; }
    var s = document.createElement('script');
    s.src = 'https://cdn.jsdelivr.net/npm/chart.js';
    s.onload = callback;
    s.onerror = function(){
      var msg = document.getElementById('smarthire-bar-bottom-msg');
      if (msg) { msg.style.display='block'; msg.textContent = 'Ne mogu da učitam Chart.js sa CDN-a. Proveri konekciju ili dozvoli eksterni CDN.'; }
    };
    document.head.appendChild(s);
  }
  function buildBarChart(ctx, candidates){
    var labels = candidates.map(function(c){ return c.name; });
    var scores = candidates.map(function(c){ return c.match_score == null ? 0 : Number((+c.match_score).toFixed(2)); });
    return new Chart(ctx, { type: 'bar', data: { labels: labels, datasets: [{ label: 'Match %', data: scores, backgroundColor: 'rgba(54,162,235,.5)', borderColor: 'rgb(54,162,235)', borderWidth: 1 }] }, options: { responsive: true, scales: { y: { beginAtZero: true, max: 100 } } } });
  }
  function pickTopSkills(candidates){
    var freq = {};
    (candidates||[]).forEach(function(c){
      var m = c.ai_details && Array.isArray(c.ai_details.matched) ? c.ai_details.matched : [];
      m.forEach(function(s){ var k = (s.required||'').toLowerCase(); if (!k) return; freq[k] = (freq[k]||0)+1; });
    });
    return Object.keys(freq).map(function(k){return{key:k,count:freq[k]};}).sort(function(a,b){return b.count-a.count;}).slice(0,6).map(function(e){return e.key;});
  }
  function factorForSkill(candidate, key){
    var m = candidate.ai_details && Array.isArray(candidate.ai_details.matched) ? candidate.ai_details.matched : [];
    for (var i=0;i<m.length;i++){ if ((m[i].required||'').toLowerCase()===key){ var f = Number(m[i].factor||0); if (isNaN(f)) f = 0; return Math.max(0,Math.min(1,f))*100; } }
    return 0;
  }
  function buildRadarChart(ctx, candidates){
    var skills = pickTopSkills(candidates);
    if (skills.length===0){ var p=ctx.canvas.parentElement; if(p){p.innerHTML+='<p style="margin:8px 0 0;color:#666;">Nema dovoljno podataka o veštinama za radar chart.</p>'; } return null; }
    var colors=['rgb(255,99,132)','rgb(255,159,64)','rgb(255,205,86)','rgb(75,192,192)','rgb(54,162,235)','rgb(153,102,255)','rgb(201,203,207)'];
    var datasets=(dataBottom||[]).map(function(c,idx){ var vals = skills.map(function(sk){return factorForSkill(c,sk);}); var col=colors[idx%colors.length]; return {label:c.name,data:vals,borderColor:col,backgroundColor:col.replace('rgb','rgba').replace(')',',0.2)'),pointBackgroundColor:col}; });
    return new Chart(ctx,{type:'radar',data:{labels:skills,datasets:datasets},options:{responsive:true,scales:{r:{suggestedMin:0,suggestedMax:100}},plugins:{legend:{position:'bottom'}}}});
  }
  function init(){
    if (!Array.isArray(dataBottom) || dataBottom.length===0) return;
    var bar = document.getElementById('smarthire-bar-bottom'); var rad = document.getElementById('smarthire-radar-bottom'); if (!bar||!rad) return;
    buildBarChart(bar.getContext('2d'), dataBottom); buildRadarChart(rad.getContext('2d'), dataBottom);
  }
  ensureChartJs(init);
})();
</script>
JS;

        // Modal container and scripts
        $this->render_details_modal_assets();

        // Pagination
        if ( $total_pages > 1 ) {
            echo '<div class="tablenav bottom">';
            echo '<div class="tablenav-pages">';
            $big = 999999;
            echo paginate_links( array(
                'base' => str_replace( $big, '%#%', esc_url( add_query_arg( 'paged', $big, $current_url ) ) ),
                'format' => '',
                'current' => max( 1, $paged ),
                'total' => $total_pages,
                'prev_text' => '&laquo;',
                'next_text' => '&raquo;',
            ) );
            echo '</div>';
            echo '</div>';
        }

        echo '</div>';
        // Add JavaScript for Select All functionality
        echo '<script>
        jQuery(document).ready(function($) {
            $("#cb-select-all-1").on("change", function() {
                $("input[name=\'candidate_ids[]\']").prop("checked", this.checked);
            });
        });
        </script>';
    }

    private function render_scoring_help() {
        echo '<div class="notice notice-info" style="margin-top:12px;">';
        echo '<h2 style="margin-top:0;">How scoring works</h2>';
        echo '<p><strong>Job weights count</strong>: the number of normalized required skills extracted from your job description that are used in scoring (not the number of matches).</p>';
        echo '<p><strong>Matched skills</strong> appear as <code>required ⇄ candidate (w:W, f:F)</code>.</p>';
        echo '<ul style="margin-top:0;">';
        echo '<li><code>w</code> (weight) is derived from the job priority: <code>must = 10</code>, <code>high = 7</code>, <code>medium = 4</code>, <code>low = 2</code>.</li>';
        echo '<li><code>f</code> (factor) reflects the candidate\'s skill level: <code>none = 0.0</code>, <code>basic = 0.5</code>, <code>intermediate = 0.8</code>, <code>advanced = 1.0</code>.</li>';
        echo '</ul>';
        echo '<p>Partial matches are allowed (for example, a required skill <code>php</code> can match a candidate\'s <code>php oop</code>, and <code>wordpress multisite</code> can match <code>wordpress</code>).</p>';
        echo '<p><strong>Score formula</strong>: <code>score = 100 × Σ(w<sub>i</sub> × f<sub>i</sub>) / Σ w<sub>i</sub></code>.</p>';
        echo '<p>If the AI service is unavailable or misconfigured, a fallback mode is used and scores are set to 0.</p>';
        echo '</div>';
    }

    private function render_details_modal_assets() {
        echo '<div id="smarthire-details-modal" class="smarthire-modal" style="display:none;">';
        echo '<div class="smarthire-modal-content">';
        echo '<span class="smarthire-close">&times;</span>';
        echo '<h2>Candidate Details</h2>';
        echo '<div id="smarthire-details-content"></div>';
        echo '</div>';
        echo '</div>';

        echo '<style>
        .smarthire-modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; background-color: rgba(0,0,0,0.4); }
        .smarthire-modal-content { background-color: #fefefe; margin: 5% auto; padding: 20px; border: 1px solid #888; width: 80%; max-width: 800px; max-height: 80vh; overflow-y: auto; border-radius: 5px; position: relative; }
        .smarthire-close { color: #aaa; float: right; font-size: 28px; font-weight: bold; cursor: pointer; position: absolute; right: 20px; top: 15px; }
        .smarthire-close:hover { color: #000; }
        </style>';

        echo <<<'JS'
<script>
jQuery(document).ready(function($) {
    $(".smarthire-view-details").on("click", function(e) {
        e.preventDefault();
        var details = $(this).data("details");
        var detailsStr = "";
        var data = null;
        if (typeof details === "string") {
            detailsStr = details;
            if (detailsStr.trim() !== "") {
                try {
                    data = JSON.parse(detailsStr);
                } catch (e) {
                    $("#smarthire-details-content").html("<p>Error parsing details: " + e.message + "</p>");
                    $("#smarthire-details-modal").show();
                    return;
                }
            }
        } else if (typeof details === "object" && details !== null) {
            data = details;
            detailsStr = JSON.stringify(details, null, 2);
        }
        if (data) {
            var content = "";
            if (data.mode) content += "<p><strong>Mode:</strong> " + data.mode + "</p>";
            if (data.weights_count) content += "<p><strong>Job weights count:</strong> " + data.weights_count + "</p>";

            // Matched skills
            if (Array.isArray(data.matched) && data.matched.length > 0) {
                content += '<h3>Matched Skills</h3>';
                content += '<table class="widefat fixed striped" style="margin-bottom:16px;"><thead><tr>' +
                    '<th>Required</th><th>Candidate</th><th>Weight</th><th>Factor</th></tr></thead><tbody>';
                data.matched.forEach(function(skill) {
                    content += '<tr>' +
                        '<td>' + skill.required + '</td>' +
                        '<td>' + skill.candidate + '</td>' +
                        '<td>' + skill.weight + '</td>' +
                        '<td>' + skill.factor + '</td>' +
                        '</tr>';
                });
                content += '</tbody></table>';
            }

            // Unmatched job skills (job_weights minus matched.required)
            if (data.job_weights) {
                var matchedRequired = Array.isArray(data.matched) ? data.matched.map(function(s){return s.required;}) : [];
                var unmatched = Object.keys(data.job_weights).filter(function(skill){ return matchedRequired.indexOf(skill) === -1; });
                if (unmatched.length > 0) {
                    content += '<h3>Unmatched Job Skills</h3>';
                    content += '<table class="widefat fixed striped" style="margin-bottom:16px;"><thead><tr>' +
                        '<th>Skill</th><th>Weight</th></tr></thead><tbody>';
                    unmatched.forEach(function(skill) {
                        content += '<tr>' +
                            '<td>' + skill + '</td>' +
                            '<td>' + data.job_weights[skill] + '</td>' +
                            '</tr>';
                    });
                    content += '</tbody></table>';
                }
            }

            // Candidate skills (optional)
            if (data.candidate_skills) {
                content += '<h3>Candidate Skills</h3>';
                content += '<table class="widefat fixed striped" style="margin-bottom:16px;"><thead><tr>' +
                    '<th>Skill</th><th>Level</th></tr></thead><tbody>';
                Object.keys(data.candidate_skills).forEach(function(skill) {
                    content += '<tr>' +
                        '<td>' + skill + '</td>' +
                        '<td>' + data.candidate_skills[skill] + '</td>' +
                        '</tr>';
                });
                content += '</tbody></table>';
            }

            content += "<h3>Raw JSON</h3><pre style=\"max-height:200px;overflow:auto;background:#f6f6f6;padding:8px;\">" + detailsStr + "</pre>";
            $("#smarthire-details-content").html(content);
            $("#smarthire-details-modal").show();
        } else {
            $("#smarthire-details-content").html("<p><strong>No AI Analysis Available</strong></p><p>This candidate has not been analyzed yet. Please run AI analysis first to see skills details.</p>");
            $("#smarthire-details-modal").show();
        }
    });
    $(".smarthire-close").on("click", function() {
        $("#smarthire-details-modal").hide();
    });
    $(window).on("click", function(e) {
        if ($(e.target).hasClass("smarthire-modal")) {
            $(".smarthire-modal").hide();
        }
    });
});
</script>
JS;
    }

    public function handle_save_jobdesc() {
        if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Unauthorized' ); }
        check_admin_referer( 'smarthire_save_jobdesc', 'smarthire_nonce' );
        $desc = isset( $_POST['job_description'] ) ? wp_kses_post( wp_unslash( $_POST['job_description'] ) ) : '';
        update_option( 'smarthire_hr_job_description', $desc );

        // Save Gemini settings
        $api_key = isset( $_POST['gemini_api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['gemini_api_key'] ) ) : '';
        $model   = isset( $_POST['gemini_model'] ) ? sanitize_text_field( wp_unslash( $_POST['gemini_model'] ) ) : 'gemini-2.5-flash';
        update_option( 'smarthire_hr_gemini_api_key', $api_key );
        update_option( 'smarthire_hr_gemini_model', $model );

        wp_safe_redirect( $this->get_return_url( 'saved=1' ) );
        exit;
    }

    public function handle_run_analysis() {
        if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Unauthorized' ); }
        check_admin_referer( 'smarthire_run_analysis' );
        $job_desc = get_option( 'smarthire_hr_job_description', '' );
        if ( ! class_exists( 'SmartHire_HR_AI_Processor' ) ) { wp_die( 'AI processor unavailable' ); }
        global $wpdb;
        delete_transient( 'smarthire_hr_last_fallback' );
        $rows = $wpdb->get_results( "SELECT id, cv_path FROM {$this->table_name}" );
        foreach ( $rows as $row ) {
            $result = SmartHire_HR_AI_Processor::analyze( $row->cv_path, $job_desc );
            $wpdb->update(
                $this->table_name,
                array(
                    'match_score' => $result['match_score'],
                    'ai_summary' => $result['ai_summary'],
                    'ai_details' => isset( $result['details'] ) ? wp_json_encode( $result['details'] ) : null,
                ),
                array( 'id' => intval( $row->id ) ),
                array( '%f', '%s', '%s' ),
                array( '%d' )
            );
        }
        $extra = 'analyzed=1';
        if ( get_transient( 'smarthire_hr_last_fallback' ) ) {
            $extra .= '&fallback=1';
        }
        wp_safe_redirect( $this->get_return_url( $extra ) );
        exit;
    }

    public function handle_analyze_one() {
        if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Unauthorized' ); }
        $id = isset( $_GET['id'] ) ? intval( $_GET['id'] ) : 0;
        check_admin_referer( 'smarthire_analyze_one_' . $id );
        if ( $id <= 0 ) { wp_safe_redirect( $this->get_return_url() ); exit; }
        $job_desc = get_option( 'smarthire_hr_job_description', '' );
        if ( ! class_exists( 'SmartHire_HR_AI_Processor' ) ) { wp_die( 'AI processor unavailable' ); }
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT id, cv_path, job_id, position FROM {$this->table_name} WHERE id = %d", $id ) );
        if ( $row && ! empty( $row->job_id ) ) {
            $job = $wpdb->get_row( $wpdb->prepare( "SELECT description FROM {$this->jobs_table_name} WHERE id = %d", $row->job_id ) );
            if ( $job && ! empty( $job->description ) ) { $job_desc = $job->description; }
        } elseif ( $row ) {
            // Try matching by position title
            $job = $wpdb->get_row( $wpdb->prepare( "SELECT description FROM {$this->jobs_table_name} WHERE title = %s", $row->position ) );
            if ( $job && ! empty( $job->description ) ) { $job_desc = $job->description; }
        }
        if ( $row ) {
            $result = SmartHire_HR_AI_Processor::analyze( $row->cv_path, $job_desc );
            $wpdb->update(
                $this->table_name,
                array(
                    'match_score' => $result['match_score'],
                    'ai_summary' => $result['ai_summary'],
                    'ai_details' => isset( $result['details'] ) ? wp_json_encode( $result['details'] ) : null,
                ),
                array( 'id' => intval( $row->id ) ),
                array( '%f', '%s', '%s' ),
                array( '%d' )
            );
        }
        wp_safe_redirect( $this->get_return_url( 'analyzed=1' ) );
        exit;
    }

    public function handle_delete_candidate() {
        if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Unauthorized' ); }
        $id = isset( $_GET['id'] ) ? intval( $_GET['id'] ) : 0;
        check_admin_referer( 'smarthire_delete_' . $id );
        if ( $id <= 0 ) { wp_safe_redirect( $this->get_return_url() ); exit; }
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT cv_path FROM {$this->table_name} WHERE id = %d", $id ) );
        if ( $row ) {
            $this->delete_cv_file_by_url( $row->cv_path );
            $wpdb->delete( $this->table_name, array( 'id' => $id ), array( '%d' ) );
        }
        wp_safe_redirect( $this->get_return_url( 'deleted=1' ) );
        exit;
    }

    public function handle_toggle_save() {
        if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Unauthorized' ); }
        $id = isset( $_GET['id'] ) ? intval( $_GET['id'] ) : 0;
        check_admin_referer( 'smarthire_toggle_save_' . $id );
        if ( $id <= 0 ) { wp_safe_redirect( $this->get_return_url() ); exit; }
        global $wpdb;
        $current = $wpdb->get_var( $wpdb->prepare( "SELECT saved_for_later FROM {$this->table_name} WHERE id = %d", $id ) );
        $new = ( intval( $current ) === 1 ) ? 0 : 1;
        $wpdb->update( $this->table_name, array( 'saved_for_later' => $new ), array( 'id' => $id ), array( '%d' ), array( '%d' ) );
        wp_safe_redirect( $this->get_return_url( 'savedtoggle=1' ) );
        exit;
    }

    public function render_settings_page() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'smarthire-hr' ) );
        }
        echo '<div class="wrap">';
        echo '<h1>SmartHire HR – Settings</h1>';
        $this->render_controls();
        $this->render_scoring_help();
        echo '</div>';
    }

    public function render_jobs_page() {
        if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Unauthorized' ); }
        global $wpdb;
        $jobs = $wpdb->get_results( "SELECT id, title, created_at, updated_at FROM {$this->jobs_table_name} ORDER BY updated_at DESC" );
        $new_url = admin_url( 'admin.php?page=smarthire-hr-job&action=new' );
        echo '<div class="wrap">';
        echo '<h1>Jobs <a href="' . esc_url( $new_url ) . '" class="page-title-action">Add New</a></h1>';
        if ( empty( $jobs ) ) {
            echo '<p>No jobs yet. Click "Add New" to create one.</p>';
        } else {
            echo '<table class="widefat fixed striped"><thead><tr>';
            echo '<th>Title</th><th>Created</th><th>Updated</th><th>Actions</th>';
            echo '</tr></thead><tbody>';
            foreach ( $jobs as $job ) {
                $edit_url = admin_url( 'admin.php?page=smarthire-hr-job&job_id=' . intval( $job->id ) );
                $view_candidates = $edit_url . '#candidates';
                $del_url = wp_nonce_url( admin_url( 'admin-post.php?action=smarthire_job_delete&id=' . intval( $job->id ) ), 'smarthire_job_delete_' . intval( $job->id ) );
                echo '<tr>';
                echo '<td><a href="' . esc_url( $edit_url ) . '"><strong>' . esc_html( $job->title ) . '</strong></a></td>';
                echo '<td>' . esc_html( mysql2date( 'Y-m-d H:i', $job->created_at ) ) . '</td>';
                echo '<td>' . esc_html( mysql2date( 'Y-m-d H:i', $job->updated_at ) ) . '</td>';
                echo '<td><a class="button" href="' . esc_url( $edit_url ) . '">Edit</a> ';
                echo '<a class="button" href="' . esc_url( $view_candidates ) . '">View candidates</a> ';
                echo '<a class="button button-link-delete" href="' . esc_url( $del_url ) . '" onclick="return confirm(\'Delete this job?\');">Delete</a></td>';
                echo '</tr>';
            }
            echo '</tbody></table>';
        }
        echo '</div>';
    }

    public function render_job_edit_page() {
        if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Unauthorized' ); }
        global $wpdb;
        $job_id = isset( $_GET['job_id'] ) ? intval( $_GET['job_id'] ) : 0;
        $is_new = ( isset( $_GET['action'] ) && $_GET['action'] === 'new' );
        $job = null;
        if ( ! $is_new ) {
            $job = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->jobs_table_name} WHERE id = %d", $job_id ) );
            if ( ! $job ) { wp_safe_redirect( admin_url( 'admin.php?page=smarthire-hr-jobs' ) ); exit; }
        }

        echo '<div class="wrap">';
        echo '<h1>' . ( $is_new ? 'Add New Job' : 'Edit Job' ) . '</h1>';
        if ( isset( $_GET['saved'] ) ) {
            echo '<div class="notice notice-success is-dismissible"><p>Job saved.</p></div>';
        }
        if ( isset( $_GET['analyzed'] ) ) {
            echo '<div class="notice notice-success is-dismissible"><p>AI analysis completed.</p></div>';
        }
        if ( isset( $_GET['fallback'] ) || get_transient( 'smarthire_hr_last_fallback' ) ) {
            echo '<div class="notice notice-warning is-dismissible"><p>Some analyses used a fallback (likely missing/invalid Gemini settings or API issue). Results may be approximate.</p></div>';
        }

        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="max-width:960px;">';
        wp_nonce_field( 'smarthire_job_save', 'smarthire_nonce' );
        echo '<input type="hidden" name="action" value="smarthire_job_save" />';
        echo '<input type="hidden" name="id" value="' . ( $job ? intval( $job->id ) : 0 ) . '" />';
        echo '<p><label>Title<br><input type="text" name="title" value="' . esc_attr( $job ? $job->title : '' ) . '" class="regular-text" required></label></p>';
        echo '<p><label>Job description<br><textarea name="description" rows="10" style="width:100%;" placeholder="Paste the job ad text here…">' . esc_textarea( $job ? $job->description : '' ) . '</textarea></label></p>';
        echo '<p><button type="submit" class="button button-primary">Save Job</button> ';
        if ( $job ) {
            $analyze_url = wp_nonce_url( admin_url( 'admin-post.php?action=smarthire_run_analysis_job&job_id=' . intval( $job->id ) ), 'smarthire_run_analysis_job_' . intval( $job->id ) );
            echo '<a class="button" href="' . esc_url( $analyze_url ) . '">Run AI analysis</a>';
        }
        echo '</p>';
        echo '</form>';

        if ( $job ) {
            echo '<hr />';
            echo '<h2 id="candidates">Candidates for: ' . esc_html( $job->title ) . '</h2>';
            $this->render_candidates_table_for_job( $job );
        }
        echo '</div>';
    }

    private function render_candidates_table_for_job( $job ) {
        global $wpdb;
        list( $orderby, $order ) = $this->get_sorting();
        list( $paged, $offset ) = $this->get_pagination();
        $filters = $this->get_filters();

        $params = array( $job->id );
        $where = ' WHERE (job_id = %d OR (job_id IS NULL AND position = %s))';
        $params[] = $job->title;

        // Append existing filter clauses (position, score, saved toggle not used here)
        if ( ! empty( $filters['position'] ) ) {
            $like = '%' . $wpdb->esc_like( $filters['position'] ) . '%';
            $where .= ' AND position LIKE %s';
            $params[] = $like;
        }
        $hasMin = isset( $filters['score_min'] ) && $filters['score_min'] !== null && $filters['score_min'] !== '';
        $hasMax = isset( $filters['score_max'] ) && $filters['score_max'] !== null && $filters['score_max'] !== '';
        if ( $hasMin && $hasMax ) {
            $where .= ' AND match_score BETWEEN %f AND %f';
            $params[] = (float) $filters['score_min'];
            $params[] = (float) $filters['score_max'];
        } elseif ( $hasMin ) {
            $where .= ' AND match_score >= %f';
            $params[] = (float) $filters['score_min'];
        } elseif ( $hasMax ) {
            $where .= ' AND match_score <= %f';
            $params[] = (float) $filters['score_max'];
        }

        // Count total
        $count_sql = "SELECT COUNT(*) FROM {$this->table_name} {$where}";
        $total_items = (int) $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) );

        // Fetch rows
        $data_sql = "SELECT id, job_id, name, email, position, cv_path, applied_at, match_score, ai_summary, saved_for_later, ai_details
                     FROM {$this->table_name}
                     {$where}
                     ORDER BY {$orderby} {$order}
                     LIMIT %d OFFSET %d";
        $data_params = array_merge( $params, array( $this->per_page, $offset ) );
        $rows = $wpdb->get_results( $wpdb->prepare( $data_sql, $data_params ) );

        $current_url = remove_query_arg( array( 'paged' ), $_SERVER['REQUEST_URI'] );
        $total_pages = max( 1, ceil( $total_items / $this->per_page ) );

        // Filters UI (reuse)
        echo '<form method="get" style="margin-bottom:12px;">';
        echo '<input type="hidden" name="page" value="smarthire-hr-job" />';
        echo '<input type="hidden" name="job_id" value="' . intval( $job->id ) . '" />';
        echo '<label>Position: <input type="text" name="position" value="' . esc_attr( $filters['position'] ) . '" /></label> ';
        $score_options = $this->get_score_bucket_options();
        echo '<label> Match score: <select name="score">';
        foreach ( $score_options as $val => $label ) {
            $selected = ( isset( $filters['score_bucket'] ) && $filters['score_bucket'] === $val ) ? ' selected' : '';
            echo '<option value="' . esc_attr( $val ) . '"' . $selected . '>' . esc_html( $label ) . '</option>';
        }
        echo '</select></label> ';
        echo '<button class="button">Filter</button> ';
        echo '<a class="button" href="' . esc_url( admin_url( 'admin.php?page=smarthire-hr-job&job_id=' . intval( $job->id ) ) ) . '">Reset</a> ';
        echo '<a class="button" href="#smarthire-charts-bottom">View charts below</a>';
        echo '</form>';

        

        // Start bulk actions form (controls only)
        echo '<form method="post" id="smarthire-bulk-form" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
        wp_nonce_field( 'smarthire_bulk_assign_job' );
        echo '<input type="hidden" name="action" value="smarthire_bulk_assign_job" />';
        // Bulk actions for job candidates (inside form)
        $this->render_bulk_actions();
        // Close bulk actions form before table to avoid nested forms
        echo '</form>';

        // Table (reuse existing headings and actions)
        echo '<table class="widefat fixed striped">';
        echo '<thead><tr>';
        echo '<td class="manage-column column-cb check-column"><input type="checkbox" id="cb-select-all-job" /></td>';
        $headers = array(
            'name' => 'Name',
            'email' => 'Email',
            'position' => 'Position',
            'applied_at' => 'Applied At',
            'cv' => 'CV',
            'match_score' => 'Match Score',
            'ai_summary' => 'AI Summary',
        );
        foreach ( $headers as $key => $label ) {
            if ( in_array( $key, array( 'name', 'position', 'applied_at', 'match_score' ), true ) ) {
                $new_order = ( isset( $_GET['orderby'] ) && $_GET['orderby'] === $key && isset( $_GET['order'] ) && strtoupper( $_GET['order'] ) === 'ASC' ) ? 'DESC' : 'ASC';
                $link = add_query_arg( array( 'orderby' => $key, 'order' => $new_order, 'paged' => false ), $current_url );
                echo '<th scope="col"><a href="' . esc_url( $link ) . '"><strong>' . esc_html( $label ) . '</strong></a></th>';
            } else {
                echo '<th scope="col"><strong>' . esc_html( $label ) . '</strong></th>';
            }
        }
        echo '</tr></thead>';

        echo '<tbody>';
        if ( empty( $rows ) ) {
            echo '<tr><td colspan="8">No candidates found.</td></tr>';
        } else {
            $jobs = $wpdb->get_results( "SELECT id, title FROM {$this->jobs_table_name} ORDER BY updated_at DESC" );
            foreach ( $rows as $row ) {
                $analyze_url = wp_nonce_url( admin_url( 'admin-post.php?action=smarthire_analyze_one&id=' . intval( $row->id ) ), 'smarthire_analyze_one_' . intval( $row->id ) );
                $toggle_url = wp_nonce_url( admin_url( 'admin-post.php?action=smarthire_toggle_save&id=' . intval( $row->id ) ), 'smarthire_toggle_save_' . intval( $row->id ) );
                $delete_url = wp_nonce_url( admin_url( 'admin-post.php?action=smarthire_delete_candidate&id=' . intval( $row->id ) ), 'smarthire_delete_' . intval( $row->id ) );

                $details_data = '';
                if ( isset( $row->ai_details ) && ! empty( $row->ai_details ) ) {
                    $details_data = htmlspecialchars( $row->ai_details, ENT_QUOTES, 'UTF-8' );
                    $details_link = '<a href="#" class="smarthire-view-details" data-details="' . $details_data . '">View details</a>';
                } else {
                    $details_link = '<span style="color: #999;">No AI analysis yet</span>';
                }

                echo '<tr>';
                echo '<th scope="row" class="check-column"><input type="checkbox" name="candidate_ids[]" form="smarthire-bulk-form" value="' . intval( $row->id ) . '" /></th>';
                echo '<td>' . esc_html( $row->name ) . '<div class="row-actions" style="white-space:nowrap">'
                    . '<a href="' . esc_url( $analyze_url ) . '">Analyze</a> | '
                    . '<a href="' . esc_url( $toggle_url ) . '">' . ( $row->saved_for_later ? 'Unsave' : 'Save for later' ) . '</a> | '
                    . $details_link . ' | '
                    . ( $row->job_id ? '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=smarthire_unassign_job&id=' . intval( $row->id ) ), 'smarthire_unassign_job_' . intval( $row->id ) ) ) . '">Unassign</a> | ' : '' )
                    . '<a href="' . esc_url( $delete_url ) . '" onclick="return confirm(\'Delete this candidate and their CV file?\');">Delete</a>'
                    . '</div>';
                // Inline assign job form
                echo '<div style="margin-top:6px;">Assign job: ';
                echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block; margin:0;">';
                wp_nonce_field( 'smarthire_assign_job_' . intval( $row->id ) );
                echo '<input type="hidden" name="action" value="smarthire_assign_job" />';
                echo '<input type="hidden" name="id" value="' . intval( $row->id ) . '" />';
                echo '<select name="job_id" style="max-width:220px;">';
                echo '<option value="0">— Unassigned —</option>';
                if ( ! empty( $jobs ) ) {
                    foreach ( $jobs as $jobopt ) {
                        $sel = ( isset( $row->job_id ) && intval( $row->job_id ) === intval( $jobopt->id ) ) ? ' selected' : '';
                        echo '<option value="' . intval( $jobopt->id ) . '"' . $sel . '>' . esc_html( $jobopt->title ) . '</option>';
                    }
                }
                echo '</select> ';
                echo '<button class="button">Assign</button>';
                echo '</form></div>';
                echo '</td>';
                echo '<td><a href="mailto:' . esc_attr( $row->email ) . '">' . esc_html( $row->email ) . '</a></td>';
                echo '<td>' . esc_html( $row->position ) . '</td>';
                echo '<td>' . esc_html( mysql2date( 'Y-m-d H:i', $row->applied_at ) ) . '</td>';
                $cv_link = ! empty( $row->cv_path ) ? '<a href="' . esc_url( $row->cv_path ) . '" target="_blank" rel="noopener">Open</a>' : '-';
                echo '<td>' . $cv_link . '</td>';
                $score = is_null( $row->match_score ) ? '-' : number_format_i18n( floatval( $row->match_score ), 2 ) . '%';
                echo '<td>' . esc_html( $score ) . '</td>';
                $summary = ! empty( $row->ai_summary ) ? esc_html( wp_html_excerpt( $row->ai_summary, 160, '…' ) ) : '-';
                echo '<td>' . $summary . '</td>';
                echo '</tr>';
            }
        }
        echo '</tbody>';
        echo '</table>';

        // Modal assets (reuse)
        $this->render_details_modal_assets();

        // Pagination
        if ( $total_pages > 1 ) {
            echo '<div class="tablenav bottom">';
            echo '<div class="tablenav-pages">';
            $big = 999999;
            echo paginate_links( array(
                'base' => str_replace( $big, '%#%', esc_url( add_query_arg( 'paged', $big, $current_url ) ) ),
                'format' => '',
                'current' => max( 1, $paged ),
                'total' => $total_pages,
                'prev_text' => '&laquo;',
                'next_text' => '&raquo;',
            ) );
            echo '</div>';
            echo '</div>';
        }
        // Add JavaScript for Select All functionality
        echo '<script>
        jQuery(document).ready(function($) {
            $("#cb-select-all-job").on("change", function() {
                $("input[name=\'candidate_ids[]\']").prop("checked", this.checked);
            });
        });
        </script>';
    }

    public function handle_job_save() {
        if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Unauthorized' ); }
        check_admin_referer( 'smarthire_job_save', 'smarthire_nonce' );
        global $wpdb;
        $id    = isset( $_POST['id'] ) ? intval( $_POST['id'] ) : 0;
        $title = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '';
        $desc  = isset( $_POST['description'] ) ? wp_kses_post( wp_unslash( $_POST['description'] ) ) : '';
        $now   = current_time( 'mysql' );
        if ( $id > 0 ) {
            $wpdb->update( $this->jobs_table_name, array( 'title' => $title, 'description' => $desc, 'updated_at' => $now ), array( 'id' => $id ), array( '%s','%s','%s' ), array( '%d' ) );
        } else {
            $wpdb->insert( $this->jobs_table_name, array( 'title' => $title, 'description' => $desc, 'created_at' => $now, 'updated_at' => $now ), array( '%s','%s','%s','%s' ) );
            $id = (int) $wpdb->insert_id;
        }
        wp_safe_redirect( admin_url( 'admin.php?page=smarthire-hr-job&job_id=' . intval( $id ) . '&saved=1' ) );
        exit;
    }

    public function handle_job_delete() {
        if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Unauthorized' ); }
        $id = isset( $_GET['id'] ) ? intval( $_GET['id'] ) : 0;
        check_admin_referer( 'smarthire_job_delete_' . $id );
        if ( $id > 0 ) {
            global $wpdb;
            $wpdb->delete( $this->jobs_table_name, array( 'id' => $id ), array( '%d' ) );
            // Do not cascade-delete candidates; they can be reassigned later (optional)
        }
        wp_safe_redirect( admin_url( 'admin.php?page=smarthire-hr-jobs&deleted=1' ) );
        exit;
    }

    public function handle_run_analysis_job() {
        if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Unauthorized' ); }
        $job_id = isset( $_GET['job_id'] ) ? intval( $_GET['job_id'] ) : 0;
        check_admin_referer( 'smarthire_run_analysis_job_' . $job_id );
        if ( $job_id <= 0 ) { wp_safe_redirect( admin_url( 'admin.php?page=smarthire-hr-jobs' ) ); exit; }
        global $wpdb;
        $job = $wpdb->get_row( $wpdb->prepare( "SELECT id, title, description FROM {$this->jobs_table_name} WHERE id = %d", $job_id ) );
        if ( ! $job ) { wp_safe_redirect( admin_url( 'admin.php?page=smarthire-hr-jobs' ) ); exit; }
        if ( ! class_exists( 'SmartHire_HR_AI_Processor' ) ) { wp_die( 'AI processor unavailable' ); }
        delete_transient( 'smarthire_hr_last_fallback' );
        // Candidates linked by job_id or by matching position to job title
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, cv_path FROM {$this->table_name} WHERE job_id = %d OR (job_id IS NULL AND position = %s)", $job_id, $job->title ) );
        foreach ( $rows as $row ) {
            $result = SmartHire_HR_AI_Processor::analyze( $row->cv_path, $job->description );
            $wpdb->update(
                $this->table_name,
                array(
                    'match_score' => $result['match_score'],
                    'ai_summary' => $result['ai_summary'],
                    'ai_details' => isset( $result['details'] ) ? wp_json_encode( $result['details'] ) : null,
                ),
                array( 'id' => intval( $row->id ) ),
                array( '%f', '%s', '%s' ),
                array( '%d' )
            );
        }
        $extra = 'analyzed=1';
        if ( get_transient( 'smarthire_hr_last_fallback' ) ) { $extra .= '&fallback=1'; }
        wp_safe_redirect( admin_url( 'admin.php?page=smarthire-hr-job&job_id=' . intval( $job_id ) . '&' . $extra ) );
        exit;
    }

    private function delete_cv_file_by_url( $url ) {
        if ( empty( $url ) ) { return; }
        $upload_dir = wp_upload_dir();
        if ( ! empty( $upload_dir['baseurl'] ) && strpos( $url, $upload_dir['baseurl'] ) === 0 ) {
            $relative = substr( $url, strlen( $upload_dir['baseurl'] ) );
            $path = $upload_dir['basedir'] . $relative;
            if ( file_exists( $path ) && is_file( $path ) ) {
                @unlink( $path );
            }
        }
    }

    private function get_return_url( $extra_query = '' ) {
        $ref = wp_get_referer();
        if ( ! $ref ) { $ref = admin_url( 'admin.php?page=smarthire-hr' ); }
        if ( ! empty( $extra_query ) ) {
            if ( is_string( $extra_query ) ) {
                $args = array();
                parse_str( $extra_query, $args );
                if ( is_array( $args ) && ! empty( $args ) ) {
                    $ref = add_query_arg( $args, $ref );
                }
            } elseif ( is_array( $extra_query ) ) {
                $ref = add_query_arg( $extra_query, $ref );
            }
        }
        return $ref;
    }

    public function handle_assign_job() {
        if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Unauthorized' ); }
        $id = isset( $_POST['id'] ) ? intval( $_POST['id'] ) : 0;
        check_admin_referer( 'smarthire_assign_job_' . $id );
        $job_id = isset( $_POST['job_id'] ) ? intval( $_POST['job_id'] ) : 0;
        if ( $id <= 0 ) { wp_safe_redirect( $this->get_return_url() ); exit; }
        global $wpdb;
        $update = array();
        $format = array();
        if ( $job_id > 0 ) {
            $title = $wpdb->get_var( $wpdb->prepare( "SELECT title FROM {$this->jobs_table_name} WHERE id = %d", $job_id ) );
            if ( $title ) {
                $update['job_id'] = $job_id;
                $format[] = '%d';
                $update['position'] = $title; // keep consistent with job title
                $format[] = '%s';
            }
        } else {
            $update['job_id'] = null;
            $format[] = '%d';
        }
        if ( ! empty( $update ) ) {
            $wpdb->update( $this->table_name, $update, array( 'id' => $id ), $format, array( '%d' ) );
        }
        wp_safe_redirect( $this->get_return_url( 'jobassigned=1' ) );
        exit;
    }

    private function render_bulk_actions() {
        global $wpdb;
        $jobs = $wpdb->get_results( "SELECT id, title FROM {$this->jobs_table_name} ORDER BY updated_at DESC" );
        echo '<div class="tablenav top">';
        echo '<div class="alignleft actions bulkactions">';
        echo '<select name="bulk_action" id="bulk-action-selector">';
        echo '<option value="-1">Bulk Actions</option>';
        echo '<option value="assign_job">Assign to job</option>';
        echo '<option value="unassign_job">Unassign from job</option>';
        echo '<option value="delete">Delete</option>';
        echo '</select>';
        echo '<select name="job_id" id="job-id-select" style="margin-left:8px; display:none;">';
        echo '<option value="">Select job…</option>';
        foreach ( $jobs as $job ) {
            echo '<option value="' . intval( $job->id ) . '">' . esc_html( $job->title ) . '</option>';
        }
        echo '</select>';
        echo '<input type="submit" class="button action" id="bulk-apply-btn" value="Apply" />';
        echo '</div>';
        echo '<br class="clear" />';
        echo '</div>';
        echo '<script>
        jQuery(document).ready(function($) {
            $("#bulk-action-selector").on("change", function() {
                var selectedAction = $(this).val();
                if (selectedAction === "assign_job") {
                    $("#job-id-select").show();
                } else {
                    $("#job-id-select").hide();
                }
            });

            // On submit, collect checked candidate IDs and append as hidden inputs
            $(document).on("submit", "#smarthire-bulk-form", function(e) {
                var $form = $(this);
                // Remove any previous injected fields
                $form.find("input.bulk-cand").remove();
                var checked = $("input[name=\"candidate_ids[]\"]:checked");
                if (checked.length === 0) {
                    // Prevent accidental no-op submits
                    e.preventDefault();
                    alert("Select at least one candidate.");
                    return false;
                }
                checked.each(function() {
                    var val = $(this).val();
                    $("<input>", { type: "hidden", name: "candidate_ids[]", "class": "bulk-cand", value: val }).appendTo($form);
                });
            });
        });
        </script>';
    }

    public function handle_bulk_assign_job() {
        if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Unauthorized' ); }
        check_admin_referer( 'smarthire_bulk_assign_job' );
        $bulk_action = isset( $_POST['bulk_action'] ) ? sanitize_text_field( $_POST['bulk_action'] ) : '';
        $job_id = isset( $_POST['job_id'] ) ? intval( $_POST['job_id'] ) : 0;
        $candidate_ids = isset( $_POST['candidate_ids'] ) ? array_map( 'intval', $_POST['candidate_ids'] ) : array();
        if ( empty( $candidate_ids ) ) {
            wp_safe_redirect( $this->get_return_url() );
            exit;
        }
        global $wpdb;
        if ( $bulk_action === 'delete' ) {
            // Check if any candidates have job assignments before deleting
            $candidates_with_jobs = array();
            foreach ( $candidate_ids as $id ) {
                $row = $wpdb->get_row( $wpdb->prepare( "SELECT name, job_id, position FROM {$this->table_name} WHERE id = %d", $id ) );
                if ( $row && $row->job_id ) {
                    $candidates_with_jobs[] = array(
                        'name' => $row->name,
                        'job_id' => $row->job_id,
                        'position' => $row->position
                    );
                }
            }
            
            // If candidates have job assignments, redirect with warning
            if ( ! empty( $candidates_with_jobs ) ) {
                $warning_data = base64_encode( wp_json_encode( $candidates_with_jobs ) );
                wp_safe_redirect( $this->get_return_url( 'delete_warning=1&warning_data=' . urlencode( $warning_data ) ) );
                exit;
            }
            
            $count = 0;
            foreach ( $candidate_ids as $id ) {
                $row = $wpdb->get_row( $wpdb->prepare( "SELECT cv_path FROM {$this->table_name} WHERE id = %d", $id ) );
                if ( $row ) {
                    $this->delete_cv_file_by_url( $row->cv_path );
                    $wpdb->delete( $this->table_name, array( 'id' => $id ), array( '%d' ) );
                    $count++;
                }
            }
            wp_safe_redirect( $this->get_return_url( 'bulkdeleted=1&count=' . $count ) );
            exit;
        }
        if ( $bulk_action === 'assign_job' ) {
            if ( $job_id <= 0 ) { wp_safe_redirect( $this->get_return_url() ); exit; }
            $title = $wpdb->get_var( $wpdb->prepare( "SELECT title FROM {$this->jobs_table_name} WHERE id = %d", $job_id ) );
            if ( ! $title ) { wp_safe_redirect( $this->get_return_url() ); exit; }
            $count = 0;
            foreach ( $candidate_ids as $id ) {
                $wpdb->update(
                    $this->table_name,
                    array( 'job_id' => $job_id, 'position' => $title ),
                    array( 'id' => $id ),
                    array( '%d', '%s' ),
                    array( '%d' )
                );
                $count++;
            }
            wp_safe_redirect( $this->get_return_url( 'bulkassigned=1&count=' . $count ) );
            exit;
        }
        wp_safe_redirect( $this->get_return_url() );
        exit;
    }

    public function handle_unassign_job() {
        if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Unauthorized' ); }
        $id = isset( $_GET['id'] ) ? intval( $_GET['id'] ) : 0;
        check_admin_referer( 'smarthire_unassign_job_' . $id );
        if ( $id <= 0 ) { wp_safe_redirect( $this->get_return_url() ); exit; }
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT job_id FROM {$this->table_name} WHERE id = %d", $id ) );
        if ( $row && $row->job_id ) {
            $wpdb->update( $this->table_name, array( 'job_id' => null, 'position' => '' ), array( 'id' => $id ), array( '%d', '%s' ), array( '%d' ) );
            wp_safe_redirect( $this->get_return_url( 'unassigned=1' ) );
        } else {
            wp_safe_redirect( $this->get_return_url( 'unassigned=0' ) );
        }
        exit;
    }

    public function handle_bulk_unassign_job() {
        if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Unauthorized' ); }
        check_admin_referer( 'smarthire_bulk_unassign_job' );
        $candidate_ids = isset( $_POST['candidate_ids'] ) ? array_map( 'intval', $_POST['candidate_ids'] ) : array();
        if ( empty( $candidate_ids ) ) {
            wp_safe_redirect( $this->get_return_url() );
            exit;
        }
        global $wpdb;
        $count = 0;
        foreach ( $candidate_ids as $id ) {
            $row = $wpdb->get_row( $wpdb->prepare( "SELECT job_id FROM {$this->table_name} WHERE id = %d", $id ) );
            if ( $row && $row->job_id ) {
                $wpdb->update( $this->table_name, array( 'job_id' => null, 'position' => '' ), array( 'id' => $id ), array( '%d', '%s' ), array( '%d' ) );
                $count++;
            }
        }
        wp_safe_redirect( $this->get_return_url( 'bulkunassigned=1&count=' . $count ) );
        exit;
    }
} 