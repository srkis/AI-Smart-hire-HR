<?php
// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class SmartHire_HR_Form {
    public function __construct() {
        add_shortcode( 'smarthire_hr_form', array( $this, 'render_form' ) );
        add_action( 'init', array( $this, 'handle_form_submission' ) );
    }

    public function render_form() {
        if ( isset( $_GET['smarthire_success'] ) ) {
            return '<div class="smarthire-success">Thank you for your application!</div>';
        }
        ob_start();
        ?>
        <form method="post" enctype="multipart/form-data" class="smarthire-hr-form">
            <label>Name:<br><input type="text" name="smarthire_name" required></label><br>
            <label>Email:<br><input type="email" name="smarthire_email" required></label><br>
            <label>Position:<br><input type="text" name="smarthire_position" required></label><br>
            <label>CV (PDF):<br><input type="file" name="smarthire_cv" accept="application/pdf" required></label><br>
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
            $position = sanitize_text_field( $_POST['smarthire_position'] );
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
            $wpdb->insert(
                $wpdb->prefix . 'smarthire_candidates',
                array(
                    'name' => $name,
                    'email' => $email,
                    'position' => $position,
                    'cv_path' => $cv_url,
                    'applied_at' => current_time('mysql'),
                ),
                array('%s', '%s', '%s', '%s', '%s')
            );
            wp_redirect( add_query_arg( 'smarthire_success', '1', wp_get_referer() ) );
            exit;
        }
    }
} 