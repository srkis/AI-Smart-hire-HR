<?php
// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class SmartHire_HR_Admin {
    private $table_name;
    private $per_page = 20;

    public function __construct() {
        global $wpdb;
        $this->table_name = $wpdb->prefix . 'smarthire_candidates';

        $this->ensure_schema();

        add_action( 'admin_menu', array( $this, 'register_menu' ) );

        // Action handlers
        add_action( 'admin_post_smarthire_save_jobdesc', array( $this, 'handle_save_jobdesc' ) );
        add_action( 'admin_post_smarthire_run_analysis', array( $this, 'handle_run_analysis' ) );
        add_action( 'admin_post_smarthire_analyze_one', array( $this, 'handle_analyze_one' ) );
        add_action( 'admin_post_smarthire_delete_candidate', array( $this, 'handle_delete_candidate' ) );
        add_action( 'admin_post_smarthire_toggle_save', array( $this, 'handle_toggle_save' ) );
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
    }

    public function register_menu() {
        add_menu_page(
            'SmartHire HR',
            'SmartHire HR',
            'manage_options',
            'smarthire-hr',
            array( $this, 'render_candidates_page' ),
            'dashicons-id',
            56
        );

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
        return array( 'position' => $position );
    }

    private function build_where_clause( $filters, &$params, $only_saved = false ) {
        global $wpdb;
        $where = ' WHERE 1=1';
        if ( ! empty( $filters['position'] ) ) {
            $like = '%' . $wpdb->esc_like( $filters['position'] ) . '%';
            $where .= ' AND position LIKE %s';
            $params[] = $like;
        }
        if ( $only_saved ) {
            $where .= ' AND saved_for_later = 1';
        }
        return $where;
    }

    private function render_controls() {
        $job_desc = get_option( 'smarthire_hr_job_description', '' );
        $api_key  = get_option( 'smarthire_hr_gemini_api_key', '' );
        $model    = get_option( 'smarthire_hr_gemini_model', 'gemini-2.5-flash' );
        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:12px 0;">';
        wp_nonce_field( 'smarthire_save_jobdesc', 'smarthire_nonce' );
        echo '<input type="hidden" name="action" value="smarthire_save_jobdesc" />';

        echo '<h2 style="margin-top:0;">Job description</h2>';
        echo '<textarea name="job_description" rows="4" style="width:100%;" placeholder="Enter job description for AI analysis…">' . esc_textarea( $job_desc ) . '</textarea>';

        echo '<h2>Gemini settings</h2>';
        echo '<p><label>API key<br><input type="password" name="gemini_api_key" value="' . esc_attr( $api_key ) . '" style="width:420px;" autocomplete="off" /></label></p>';
        echo '<p><label>Model<br><input type="text" name="gemini_model" value="' . esc_attr( $model ) . '" style="width:420px;" placeholder="gemini-2.5-flash" /></label></p>';

        echo '<p><button class="button button-primary" type="submit">Save settings</button> ';
        echo '<a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=smarthire_run_analysis' ), 'smarthire_run_analysis' ) ) . '">Run AI analysis</a></p>';
        echo '</form>';
    }

    public function render_candidates_page() {
        $this->render_table_page( false );
    }

    public function render_saved_page() {
        $this->render_table_page( true );
    }

    private function render_table_page( $only_saved ) {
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
        $data_sql = "SELECT id, name, email, position, cv_path, applied_at, match_score, ai_summary, saved_for_later
                     FROM {$this->table_name}
                     {$where}
                     ORDER BY {$orderby} {$order}
                     LIMIT %d OFFSET %d";
        $data_params = array_merge( $params, array( $this->per_page, $offset ) );
        $rows = $wpdb->get_results( $wpdb->prepare( $data_sql, $data_params ) );

        $base_slug = $only_saved ? 'smarthire-hr-saved' : 'smarthire-hr';
        $base_url = admin_url( 'admin.php?page=' . $base_slug );
        $current_url = remove_query_arg( array( 'paged' ), $_SERVER['REQUEST_URI'] );
        $total_pages = max( 1, ceil( $total_items / $this->per_page ) );

        echo '<div class="wrap">';
        echo '<h1>SmartHire HR – ' . ( $only_saved ? 'Saved candidates' : 'Candidates' ) . '</h1>';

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

        if ( ! $only_saved ) {
            $this->render_controls();
        }

        // Filters
        echo '<form method="get" style="margin-bottom:12px;">';
        echo '<input type="hidden" name="page" value="' . esc_attr( $base_slug ) . '" />';
        echo '<label>Position: <input type="text" name="position" value="' . esc_attr( $filters['position'] ) . '" /></label> ';
        echo '<button class="button">Filter</button> ';
        echo '<a class="button" href="' . esc_url( $base_url ) . '">Reset</a>';
        echo '</form>';

        // Table
        echo '<table class="widefat fixed striped">';
        echo '<thead><tr>';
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
            echo '<tr><td colspan="7">No candidates found.</td></tr>';
        } else {
            foreach ( $rows as $row ) {
                $analyze_url = wp_nonce_url( admin_url( 'admin-post.php?action=smarthire_analyze_one&id=' . intval( $row->id ) ), 'smarthire_analyze_one_' . intval( $row->id ) );
                $toggle_url = wp_nonce_url( admin_url( 'admin-post.php?action=smarthire_toggle_save&id=' . intval( $row->id ) ), 'smarthire_toggle_save_' . intval( $row->id ) );
                $delete_url = wp_nonce_url( admin_url( 'admin-post.php?action=smarthire_delete_candidate&id=' . intval( $row->id ) ), 'smarthire_delete_' . intval( $row->id ) );

                echo '<tr>';
                echo '<td>' . esc_html( $row->name ) . '<div class="row-actions">'
                    . '<a href="' . esc_url( $analyze_url ) . '">Analyze</a> | '
                    . '<a href="' . esc_url( $toggle_url ) . '">' . ( $row->saved_for_later ? 'Unsave' : 'Save for later' ) . '</a> | '
                    . '<a href="' . esc_url( $delete_url ) . '" onclick="return confirm(\'Delete this candidate and their CV file?\');">Delete</a>'
                    . '</div></td>';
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
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT id, cv_path FROM {$this->table_name} WHERE id = %d", $id ) );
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
} 