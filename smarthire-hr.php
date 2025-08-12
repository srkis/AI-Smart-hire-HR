<?php
/*
Plugin Name: SmartHire HR – AI-Powered CV Screening for WordPress
Description: SmartHire HR helps you hire smarter by automatically analyzing and ranking candidate CVs directly in WordPress. Candidates upload their resumes, and the plugin uses AI to extract skills, match them to your job requirements, and score each applicant by compatibility. Focus on the top talent without manually reviewing hundreds of resumes.
Version: 1.0.0
Author: Srki Mafia
Author URI: https://github.com/srkis
*/

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Define plugin constants
define( 'SMARTHIRE_HR_PATH', plugin_dir_path( __FILE__ ) );
define( 'SMARTHIRE_HR_URL', plugin_dir_url( __FILE__ ) );

define( 'SMARTHIRE_HR_VERSION', '1.0.0' );

// Include core files
require_once SMARTHIRE_HR_PATH . 'includes/class-smarthire-hr-activator.php';
require_once SMARTHIRE_HR_PATH . 'includes/class-smarthire-hr-form.php';
require_once SMARTHIRE_HR_PATH . 'includes/class-smarthire-hr-admin.php';
require_once SMARTHIRE_HR_PATH . 'includes/class-smarthire-hr-ai-processor.php';

// Initialize the form handler
if ( class_exists( 'SmartHire_HR_Form' ) ) {
    new SmartHire_HR_Form();
}

if ( is_admin() && class_exists( 'SmartHire_HR_Admin' ) ) {
    new SmartHire_HR_Admin();
}

// Activation and deactivation hooks
register_activation_hook( __FILE__, array( 'SmartHire_HR_Activator', 'activate' ) );
// register_deactivation_hook( __FILE__, array( 'SmartHire_HR', 'deactivate' ) ); 