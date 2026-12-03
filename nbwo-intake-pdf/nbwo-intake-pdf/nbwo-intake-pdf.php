<?php
/**
 * Plugin Name: NBWO Patient Intake – PDF
 * Plugin URI:  https://github.com/sajidsdk19/patient-intake-pdf-wordform-plugin
 * Description: Emails a PDF copy of each patient intake submission to the addresses set under Patient Intake → PDF Emails, and adds a "Download PDF" button in the admin. Requires the NBWO Patient Intake plugin.
 * Version:     1.1.0
 * Author:      Sajid Khan
 * Author URI:  https://sajidkhan.techscape.pk/
 * License:     MIT
 * Text Domain: nbwo-patient-intake
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'plugins_loaded', 'nbwo_intake_pdf_boot', 20 );

function nbwo_intake_pdf_boot() {
	// Already loaded from inside the main plugin (older manual install).
	if ( function_exists( 'nbwo_intake_send_pdf_copy' ) ) {
		add_action( 'admin_notices', 'nbwo_intake_pdf_notice_duplicate' );
		return;
	}

	$needs = array( 'nbwo_intake_fields', 'nbwo_intake_sections', 'nbwo_intake_reference', 'nbwo_intake_consent_text' );
	foreach ( $needs as $fn ) {
		if ( ! function_exists( $fn ) ) {
			add_action( 'admin_notices', 'nbwo_intake_pdf_notice_missing' );
			return;
		}
	}
	if ( ! defined( 'NBWO_INTAKE_POST_TYPE' ) ) {
		add_action( 'admin_notices', 'nbwo_intake_pdf_notice_missing' );
		return;
	}

	require_once __DIR__ . '/includes/pdf-email.php';
}

function nbwo_intake_pdf_notice_missing() {
	if ( current_user_can( 'activate_plugins' ) ) {
		echo '<div class="notice notice-error"><p>' . esc_html__( 'NBWO Patient Intake – PDF needs the NBWO Patient Intake plugin to be active.', 'nbwo-patient-intake' ) . '</p></div>';
	}
}

function nbwo_intake_pdf_notice_duplicate() {
	if ( current_user_can( 'activate_plugins' ) ) {
		echo '<div class="notice notice-warning"><p>' . esc_html__( 'NBWO Patient Intake – PDF: the PDF code is also loaded from inside the main intake plugin. Remove the require_once line for includes/pdf-email.php from the main plugin (and that file) so this add-on takes over.', 'nbwo-patient-intake' ) . '</p></div>';
	}
}
