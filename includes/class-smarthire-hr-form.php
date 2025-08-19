<?php
// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class SmartHire_HR_Form {
    public function __construct() {
        add_shortcode( 'smarthire_hr_form', array( $this, 'render_form' ) );
        add_action( 'init', array( $this, 'handle_form_submission' ) );
        add_action( 'wp_enqueue_scripts', array( $this, 'register_assets' ) );
    }

    public function register_assets() {
        wp_register_style(
            'smarthire-hr-form',
            SMARTHIRE_HR_URL . 'assets/css/form.css',
            array(),
            SMARTHIRE_HR_VERSION
        );
    }

    public function render_form() {
        wp_enqueue_style( 'smarthire-hr-form' );
        if ( isset( $_GET['smarthire_success'] ) ) {
            return '<div class="smarthire-success">Thank you for your application!</div>';
        }
        global $wpdb;
        $jobs = $wpdb->get_results( 'SELECT id, title FROM ' . $wpdb->prefix . 'smarthire_jobs ORDER BY updated_at DESC' );
        ob_start();
        ?>
        <form method="post" enctype="multipart/form-data" class="smarthire-hr-form">
            <?php if ( ! empty( $jobs ) ) : ?>
            <label><span>Job</span>
                <select name="smarthire_job_id" required>
                    <option value="">Select a job…</option>
                    <?php foreach ( $jobs as $job ) : ?>
                        <option value="<?php echo intval( $job->id ); ?>"><?php echo esc_html( $job->title ); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php endif; ?>
            <label><span>Name</span><input type="text" name="smarthire_name" placeholder="Your full name" required></label>
            <label><span>Email</span><input type="email" name="smarthire_email" placeholder="name@example.com" required></label>
            <label><span>CV (PDF)</span><input type="file" name="smarthire_cv" accept="application/pdf" required></label>
            <input type="hidden" name="smarthire_hr_nonce" value="<?php echo wp_create_nonce('smarthire_hr_form'); ?>">
            <button type="submit" name="smarthire_hr_submit">Apply</button>
        </form>
        <?php
        return ob_get_clean();
    }

    public function handle_form_submission() {
        if ( isset( $_POST['smarthire_hr_submit'] ) && isset( $_POST['smarthire_hr_nonce'] ) && wp_verify_nonce( $_POST['smarthire_hr_nonce'], 'smarthire_hr_form' ) ) {
            $name = sanitize_text_field( $_POST['smarthire_name'] );
            $email = sanitize_email( $_POST['smarthire_email'] );
            $job_id = isset( $_POST['smarthire_job_id'] ) ? intval( $_POST['smarthire_job_id'] ) : 0;
            $cv = $_FILES['smarthire_cv'];

            if ( $cv['type'] !== 'application/pdf' ) {
                wp_die( 'Only PDF files are allowed.' );
            }

            $upload_dir = wp_upload_dir();
            $cv_dir = $upload_dir['basedir'] . '/cv/';
            if ( ! file_exists( $cv_dir ) ) {
                wp_mkdir_p( $cv_dir );
            }
            $cv_name = uniqid('cv_', true) . '.pdf';
            $cv_path = $cv_dir . $cv_name;
            if ( ! move_uploaded_file( $cv['tmp_name'], $cv_path ) ) {
                wp_die( 'Failed to upload file.' );
            }
            $cv_url = $upload_dir['baseurl'] . '/cv/' . $cv_name;

            global $wpdb;
            $jobs_table = $wpdb->prefix . 'smarthire_jobs';
            $position = '';
            if ( $job_id > 0 ) {
                $title = $wpdb->get_var( $wpdb->prepare( "SELECT title FROM {$jobs_table} WHERE id = %d", $job_id ) );
                if ( $title ) { $position = $title; }
            } else {
                wp_die( 'Please select a job to apply for.' );
            }
            $wpdb->insert(
                $wpdb->prefix . 'smarthire_candidates',
                array(
                    'job_id' => $job_id ? $job_id : null,
                    'name' => $name,
                    'email' => $email,
                    'position' => $position,
                    'cv_path' => $cv_url,
                    'applied_at' => current_time('mysql'),
                ),
                array('%d', '%s', '%s', '%s', '%s', '%s')
            );
            wp_redirect( add_query_arg( 'smarthire_success', '1', wp_get_referer() ) );
            exit;
        }
    }
} 