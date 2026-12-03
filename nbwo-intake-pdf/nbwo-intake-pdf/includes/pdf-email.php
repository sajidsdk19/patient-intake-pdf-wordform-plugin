<?php
/**
 * PDF copy of each submission, emailed to the addresses set in
 * Patient Intake → PDF Emails.
 *
 * Self-contained: no PDF library needed. Uses GD (for the signature image)
 * when available; without GD the PDF is still sent, minus the signature.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'NBWO_INTAKE_PDF_OPTION', 'nbwo_intake_pdf_emails' );

add_action( 'nbwo_intake_submitted', 'nbwo_intake_send_pdf_copy', 20, 2 );
add_action( 'admin_menu', 'nbwo_intake_pdf_admin_menu' );
add_action( 'admin_init', 'nbwo_intake_pdf_register_setting' );
add_action( 'admin_post_nbwo_intake_pdf', 'nbwo_intake_pdf_download' );
add_action( 'add_meta_boxes_' . NBWO_INTAKE_POST_TYPE, 'nbwo_intake_pdf_meta_box' );
add_filter( 'post_row_actions', 'nbwo_intake_pdf_row_action', 10, 2 );

/* -------------------------------------------------------------------------
 * Admin: "Download PDF" (list row link + box on the edit screen)
 * ---------------------------------------------------------------------- */

function nbwo_intake_pdf_download_url( $post_id ) {
	return wp_nonce_url(
		admin_url( 'admin-post.php?action=nbwo_intake_pdf&post=' . absint( $post_id ) ),
		'nbwo_intake_pdf_' . absint( $post_id )
	);
}

function nbwo_intake_pdf_row_action( $actions, $post ) {
	if ( NBWO_INTAKE_POST_TYPE === $post->post_type && current_user_can( 'edit_post', $post->ID ) ) {
		$actions['nbwo_pdf'] = sprintf(
			'<a href="%s">%s</a>',
			esc_url( nbwo_intake_pdf_download_url( $post->ID ) ),
			esc_html__( 'Download PDF', 'nbwo-patient-intake' )
		);
	}
	return $actions;
}

function nbwo_intake_pdf_meta_box() {
	add_meta_box( 'nbwo-intake-pdf', __( 'PDF', 'nbwo-patient-intake' ), 'nbwo_intake_pdf_meta_box_html', null, 'side', 'high' );
}

function nbwo_intake_pdf_meta_box_html( $post ) {
	if ( 'auto-draft' === $post->post_status ) {
		echo '<p>' . esc_html__( 'Available once the form has been submitted.', 'nbwo-patient-intake' ) . '</p>';
		return;
	}
	printf(
		'<p><a class="button button-primary" href="%s">%s</a></p>',
		esc_url( nbwo_intake_pdf_download_url( $post->ID ) ),
		esc_html__( 'Download PDF', 'nbwo-patient-intake' )
	);
	$emailed = get_post_meta( $post->ID, '_nbwo_pdf_emailed', true );
	if ( 'failed' === $emailed ) {
		echo '<p style="color:#b32d2e">' . esc_html__( 'PDF email could not be sent.', 'nbwo-patient-intake' ) . '</p>';
	} elseif ( $emailed ) {
		/* translators: %s: date and time */
		echo '<p>' . esc_html( sprintf( __( 'PDF emailed on %s.', 'nbwo-patient-intake' ), mysql2date( 'j M Y, g:i a', $emailed ) ) ) . '</p>';
	}
}

function nbwo_intake_pdf_download() {
	$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;
	check_admin_referer( 'nbwo_intake_pdf_' . $post_id );

	$post = get_post( $post_id );
	if ( ! $post || NBWO_INTAKE_POST_TYPE !== $post->post_type || ! current_user_can( 'edit_post', $post_id ) ) {
		wp_die( esc_html__( 'You are not allowed to download this form.', 'nbwo-patient-intake' ), '', array( 'response' => 403 ) );
	}

	$pdf      = nbwo_intake_build_pdf( $post_id );
	$filename = sanitize_file_name( 'patient-intake-' . nbwo_intake_reference( $post_id ) . '.pdf' );

	while ( ob_get_level() ) {
		ob_end_clean();
	}
	nocache_headers();
	header( 'Content-Type: application/pdf' );
	header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
	header( 'Content-Length: ' . strlen( $pdf ) );
	header( 'X-Content-Type-Options: nosniff' );
	echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary PDF.
	exit;
}

/* -------------------------------------------------------------------------
 * Admin: Patient Intake → PDF Emails
 * ---------------------------------------------------------------------- */

function nbwo_intake_pdf_admin_menu() {
	add_submenu_page(
		'edit.php?post_type=' . NBWO_INTAKE_POST_TYPE,
		__( 'PDF Emails', 'nbwo-patient-intake' ),
		__( 'PDF Emails', 'nbwo-patient-intake' ),
		'manage_options',
		'nbwo-intake-pdf',
		'nbwo_intake_pdf_settings_page'
	);
}

function nbwo_intake_pdf_register_setting() {
	register_setting(
		'nbwo_intake_pdf',
		NBWO_INTAKE_PDF_OPTION,
		array(
			'type'              => 'string',
			'sanitize_callback' => 'nbwo_intake_pdf_sanitize_emails',
			'default'           => '',
		)
	);
}

/**
 * Keep only valid addresses, one per line. Accepts commas, semicolons,
 * spaces or new lines as separators.
 */
function nbwo_intake_pdf_sanitize_emails( $raw ) {
	$parts = preg_split( '/[\s,;]+/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY );
	$good  = array();
	$bad   = array();
	foreach ( $parts as $part ) {
		$email = sanitize_email( $part );
		if ( $email && is_email( $email ) ) {
			$good[ strtolower( $email ) ] = $email;
		} else {
			$bad[] = $part;
		}
	}
	if ( $bad ) {
		add_settings_error(
			NBWO_INTAKE_PDF_OPTION,
			'nbwo_bad_emails',
			/* translators: %s: list of rejected addresses */
			sprintf( __( 'These were not valid email addresses and were removed: %s', 'nbwo-patient-intake' ), esc_html( implode( ', ', $bad ) ) )
		);
	}
	return implode( "\n", $good );
}

/**
 * @return string[] Valid recipient addresses.
 */
function nbwo_intake_pdf_recipients() {
	$list = preg_split( '/[\s,;]+/', (string) get_option( NBWO_INTAKE_PDF_OPTION, '' ), -1, PREG_SPLIT_NO_EMPTY );
	return array_values( array_filter( $list, 'is_email' ) );
}

function nbwo_intake_pdf_settings_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'PDF Emails', 'nbwo-patient-intake' ); ?></h1>
		<?php settings_errors( NBWO_INTAKE_PDF_OPTION ); ?>
		<p><?php esc_html_e( 'Each submitted intake form is emailed as a PDF attachment to every address below. Leave empty to turn PDF emails off.', 'nbwo-patient-intake' ); ?></p>
		<p><strong><?php esc_html_e( 'The PDF contains the patient\'s full personal and medical details and signature. Only add addresses that belong to authorised clinic staff.', 'nbwo-patient-intake' ); ?></strong></p>
		<form method="post" action="options.php">
			<?php settings_fields( 'nbwo_intake_pdf' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="nbwo-pdf-emails"><?php esc_html_e( 'Send PDF to', 'nbwo-patient-intake' ); ?></label></th>
					<td>
						<textarea id="nbwo-pdf-emails" name="<?php echo esc_attr( NBWO_INTAKE_PDF_OPTION ); ?>" rows="6" cols="50" class="large-text code"><?php echo esc_textarea( get_option( NBWO_INTAKE_PDF_OPTION, '' ) ); ?></textarea>
						<p class="description"><?php esc_html_e( 'One email address per line (commas also work).', 'nbwo-patient-intake' ); ?></p>
					</td>
				</tr>
			</table>
			<?php submit_button(); ?>
		</form>
	</div>
	<?php
}

/* -------------------------------------------------------------------------
 * Sending
 * ---------------------------------------------------------------------- */

/**
 * Hooked to nbwo_intake_submitted (fires only for real, saved submissions,
 * never in test mode).
 */
function nbwo_intake_send_pdf_copy( $post_id, $data ) {
	$recipients = apply_filters( 'nbwo_intake_pdf_recipients', nbwo_intake_pdf_recipients(), $post_id );
	if ( ! $recipients ) {
		return;
	}

	$reference = nbwo_intake_reference( $post_id );
	$pdf       = nbwo_intake_build_pdf( $post_id, $data );

	// Write to a private temp folder so the attachment gets a clean file name.
	$dir = trailingslashit( get_temp_dir() ) . 'nbwo-' . wp_generate_password( 16, false, false );
	if ( ! wp_mkdir_p( $dir ) ) {
		return;
	}
	$file = $dir . '/' . sanitize_file_name( 'patient-intake-' . $reference . '.pdf' );
	if ( false === file_put_contents( $file, $pdf ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return;
	}

	/* translators: %s: reference number */
	$subject = sprintf( __( 'Patient intake form %s (PDF)', 'nbwo-patient-intake' ), $reference );
	$body    = sprintf(
		/* translators: 1: reference number, 2: admin URL */
		__( "A patient intake form was submitted.\n\nReference: %1\$s\n\nThe completed form is attached as a PDF. It contains confidential patient information; do not forward it.\n\nView the record:\n%2\$s", 'nbwo-patient-intake' ),
		$reference,
		admin_url( 'post.php?post=' . absint( $post_id ) . '&action=edit' )
	);

	// Recipients go in Bcc so they don't see each other's addresses.
	$to      = array_shift( $recipients );
	$headers = array();
	foreach ( $recipients as $bcc ) {
		$headers[] = 'Bcc: ' . $bcc;
	}

	$sent = wp_mail( $to, $subject, $body, $headers, array( $file ) );
	update_post_meta( $post_id, '_nbwo_pdf_emailed', $sent ? current_time( 'mysql' ) : 'failed' );

	wp_delete_file( $file );
	@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
}

/**
 * Build the PDF for one stored submission. Without $data the answers are
 * read from the saved record.
 *
 * @return string Raw PDF bytes.
 */
function nbwo_intake_build_pdf( $post_id, $data = null ) {
	$fields   = nbwo_intake_fields();
	$sections = nbwo_intake_sections();

	if ( ! is_array( $data ) ) {
		$data = array();
		foreach ( $fields as $key => $field ) {
			$data[ $key ] = (string) get_post_meta( $post_id, '_nbwo_' . $key, true );
		}
	}

	$pdf = new NBWO_Intake_PDF();

	$pdf->text( __( 'Noor Bab Welfare Organization', 'nbwo-patient-intake' ), 17, true );
	$pdf->text( __( 'NBWO · Patient Registration & Intake', 'nbwo-patient-intake' ), 11 );
	$pdf->text( '+92 311 0801 119 · info@nbwo.org.pk', 9, false, 0.4 );
	$pdf->space( 6 );
	$pdf->row( __( 'Reference', 'nbwo-patient-intake' ), nbwo_intake_reference( $post_id ) );
	$pdf->row( __( 'Submitted', 'nbwo-patient-intake' ), get_the_date( 'j F Y, g:i a', $post_id ) );

	foreach ( $sections as $section_key => $section_label ) {
		$pdf->heading( $section_label );
		foreach ( $fields as $key => $field ) {
			if ( $field['section'] !== $section_key ) {
				continue;
			}
			$value = isset( $data[ $key ] ) ? (string) $data[ $key ] : '';
			if ( 'select' === $field['type'] && isset( $field['options'][ $value ] ) ) {
				$value = $field['options'][ $value ];
			}
			if ( 'date' === $field['type'] && '' !== $value ) {
				$value = mysql2date( 'j F Y', $value );
			}
			$pdf->row( $field['label'], '' === $value ? '—' : $value );
		}
	}

	$pdf->heading( __( '4. Patient Consent', 'nbwo-patient-intake' ) );
	$consent = get_post_meta( $post_id, '_nbwo_consent_text', true );
	$pdf->paragraph( $consent ? $consent : nbwo_intake_consent_text(), 9.5 );
	$pdf->space( 4 );
	$pdf->row(
		__( 'Agreed', 'nbwo-patient-intake' ),
		/* translators: %s: date and time */
		sprintf( __( 'Yes, on %s', 'nbwo-patient-intake' ), mysql2date( 'j F Y, g:i a', get_post_meta( $post_id, '_nbwo_consent_at', true ) ) )
	);

	$pdf->heading( __( '5. Patient Signature', 'nbwo-patient-intake' ) );
	$jpeg = nbwo_intake_signature_jpeg( get_post_meta( $post_id, '_nbwo_signature', true ) );
	if ( $jpeg ) {
		$pdf->image_jpeg( $jpeg['data'], $jpeg['w'], $jpeg['h'], 260, 110 );
	} else {
		$pdf->text( __( 'Signature captured (see the record in WordPress).', 'nbwo-patient-intake' ), 10, false, 0.4 );
	}

	$pdf->footer( __( 'Confidential patient record · NBWO', 'nbwo-patient-intake' ) );

	return $pdf->output();
}

/**
 * Turn the stored transparent PNG signature into a JPEG on white.
 *
 * @return array|null array( data, w, h ) or null when GD is unavailable.
 */
function nbwo_intake_signature_jpeg( $data_url ) {
	$prefix = 'data:image/png;base64,';
	if ( ! function_exists( 'imagecreatefromstring' ) || ! is_string( $data_url ) || 0 !== strpos( $data_url, $prefix ) ) {
		return null;
	}
	$png = base64_decode( substr( $data_url, strlen( $prefix ) ), true );
	$src = $png ? @imagecreatefromstring( $png ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors
	if ( ! $src ) {
		return null;
	}
	$w   = imagesx( $src );
	$h   = imagesy( $src );
	$dst = imagecreatetruecolor( $w, $h );
	imagefill( $dst, 0, 0, imagecolorallocate( $dst, 255, 255, 255 ) );
	imagealphablending( $dst, true );
	imagecopy( $dst, $src, 0, 0, 0, 0, $w, $h );
	ob_start();
	imagejpeg( $dst, null, 90 );
	$jpeg = ob_get_clean();
	imagedestroy( $src );
	imagedestroy( $dst );
	return $jpeg ? array( 'data' => $jpeg, 'w' => $w, 'h' => $h ) : null;
}

/* -------------------------------------------------------------------------
 * Minimal A4 PDF writer (Helvetica, wrapped text, one JPEG image).
 * Text is encoded as Windows-1252: Latin text renders; characters outside
 * it (e.g. Urdu script) are shown as "?".
 * ---------------------------------------------------------------------- */

class NBWO_Intake_PDF {

	const W      = 595.28;
	const H      = 841.89;
	const MARGIN = 50;
	const LABEL  = 165; // Width of the label column in rows.

	private $pages = array();
	private $y     = 0;
	private $image = null;

	/** Helvetica glyph widths (per 1000 em) for ASCII 32–126. */
	private static $widths = array( 278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556, 1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556, 333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584 );

	public function __construct() {
		$this->new_page();
	}

	private function new_page() {
		$this->pages[] = '';
		$this->y       = self::H - self::MARGIN;
	}

	private function ensure( $height ) {
		if ( $this->y - $height < self::MARGIN + 20 ) {
			$this->new_page();
		}
	}

	private function out( $ops ) {
		$this->pages[ count( $this->pages ) - 1 ] .= $ops . "\n";
	}

	private static function enc( $str ) {
		$str = str_replace( array( "\r\n", "\r", "\t" ), array( "\n", "\n", ' ' ), (string) $str );
		$str = mb_convert_encoding( $str, 'Windows-1252', 'UTF-8' );
		return $str;
	}

	private static function esc( $bytes ) {
		return strtr( $bytes, array( '\\' => '\\\\', '(' => '\\(', ')' => '\\)' ) );
	}

	private static function width( $bytes, $size, $bold ) {
		$total = 0;
		$len   = strlen( $bytes );
		for ( $i = 0; $i < $len; $i++ ) {
			$c      = ord( $bytes[ $i ] );
			$total += ( $c >= 32 && $c <= 126 ) ? self::$widths[ $c - 32 ] : 556;
		}
		return $total * $size / 1000 * ( $bold ? 1.08 : 1 );
	}

	/**
	 * Split encoded text into lines no wider than $max points.
	 */
	private static function wrap( $bytes, $size, $bold, $max ) {
		$lines = array();
		foreach ( explode( "\n", $bytes ) as $para ) {
			$line = '';
			foreach ( preg_split( '/ +/', $para ) as $word ) {
				// Hard-break words that are wider than the whole line.
				while ( self::width( $word, $size, $bold ) > $max ) {
					$cut = strlen( $word );
					while ( $cut > 1 && self::width( substr( $word, 0, $cut ), $size, $bold ) > $max ) {
						$cut--;
					}
					if ( '' !== $line ) {
						$lines[] = $line;
						$line    = '';
					}
					$lines[] = substr( $word, 0, $cut );
					$word    = substr( $word, $cut );
				}
				$try = '' === $line ? $word : $line . ' ' . $word;
				if ( '' !== $line && self::width( $try, $size, $bold ) > $max ) {
					$lines[] = $line;
					$line    = $word;
				} else {
					$line = $try;
				}
			}
			$lines[] = $line;
		}
		return $lines;
	}

	private function put( $x, $y, $bytes, $size, $bold, $gray ) {
		$this->out( sprintf( 'BT %.3F g /%s %.2F Tf %.2F %.2F Td (%s) Tj ET', $gray, $bold ? 'F2' : 'F1', $size, $x, $y, self::esc( $bytes ) ) );
	}

	public function space( $pt ) {
		$this->y -= $pt;
	}

	public function text( $str, $size = 10, $bold = false, $gray = 0 ) {
		$lead = $size * 1.35;
		foreach ( self::wrap( self::enc( $str ), $size, $bold, self::W - 2 * self::MARGIN ) as $line ) {
			$this->ensure( $lead );
			$this->y -= $lead;
			$this->put( self::MARGIN, $this->y, $line, $size, $bold, $gray );
		}
	}

	public function paragraph( $str, $size = 10 ) {
		$this->text( $str, $size, false, 0.15 );
	}

	public function heading( $str ) {
		$this->ensure( 50 );
		$this->y -= 22;
		$this->text( $str, 12.5, true, 0.1 );
		$this->y -= 4;
		$this->out( sprintf( '0.75 G 0.6 w %.2F %.2F m %.2F %.2F l S', self::MARGIN, $this->y, self::W - self::MARGIN, $this->y ) );
		$this->y -= 2;
	}

	/** Label on the left, wrapped value on the right. */
	public function row( $label, $value ) {
		$size   = 10;
		$lead   = 14;
		$vx     = self::MARGIN + self::LABEL;
		$labels = self::wrap( self::enc( $label ), 9, true, self::LABEL - 10 );
		$values = self::wrap( self::enc( $value ), $size, false, self::W - self::MARGIN - $vx );
		$n      = max( count( $labels ), count( $values ) );

		$this->ensure( min( $n, 3 ) * $lead + 4 );
		$this->y -= 4;
		for ( $i = 0; $i < $n; $i++ ) {
			$this->ensure( $lead );
			$this->y -= $lead;
			if ( isset( $labels[ $i ] ) ) {
				$this->put( self::MARGIN, $this->y, $labels[ $i ], 9, true, 0.35 );
			}
			if ( isset( $values[ $i ] ) ) {
				$this->put( $vx, $this->y, $values[ $i ], $size, false, 0 );
			}
		}
	}

	/** Place the (single) JPEG, scaled to fit inside $max_w × $max_h points. */
	public function image_jpeg( $jpeg, $px_w, $px_h, $max_w, $max_h ) {
		$scale = min( $max_w / $px_w, $max_h / $px_h );
		$w     = $px_w * $scale;
		$h     = $px_h * $scale;
		$this->ensure( $h + 10 );
		$this->y    -= $h + 8;
		$this->image = array( 'data' => $jpeg, 'w' => $px_w, 'h' => $px_h );
		$this->out( sprintf( 'q %.2F 0 0 %.2F %.2F %.2F cm /Im1 Do Q', $w, $h, self::MARGIN, $this->y ) );
		$this->out( sprintf( '0.6 G 0.5 w %.2F %.2F m %.2F %.2F l S', self::MARGIN, $this->y - 2, self::MARGIN + $max_w, $this->y - 2 ) );
	}

	public function footer( $str ) {
		$total = count( $this->pages );
		foreach ( $this->pages as $i => $ops ) {
			/* translators: 1: page number, 2: total pages */
			$line               = self::enc( $str . '   ·   ' . sprintf( __( 'Page %1$d of %2$d', 'nbwo-patient-intake' ), $i + 1, $total ) );
			$this->pages[ $i ] .= sprintf( "BT 0.5 g /F1 8 Tf %.2F %.2F Td (%s) Tj ET\n", self::MARGIN, self::MARGIN - 20, self::esc( $line ) );
		}
	}

	public function output() {
		$objs    = array();
		$objs[1] = '<< /Type /Catalog /Pages 2 0 R >>';
		$objs[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
		$objs[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
		$next    = 5;

		$xobject = '';
		if ( $this->image ) {
			$objs[ $next ] = sprintf(
				"<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length %d >>\nstream\n%s\nendstream",
				$this->image['w'],
				$this->image['h'],
				strlen( $this->image['data'] ),
				$this->image['data']
			);
			$xobject = sprintf( ' /XObject << /Im1 %d 0 R >>', $next );
			$next++;
		}

		$resources = '<< /Font << /F1 3 0 R /F2 4 0 R >>' . $xobject . ' >>';
		$kids      = array();
		foreach ( $this->pages as $ops ) {
			$content         = $next++;
			$page            = $next++;
			$objs[ $content ] = sprintf( "<< /Length %d >>\nstream\n%s\nendstream", strlen( $ops ), $ops );
			$objs[ $page ]    = sprintf( '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources %s /Contents %d 0 R >>', self::W, self::H, $resources, $content );
			$kids[]          = $page . ' 0 R';
		}
		$objs[2] = sprintf( '<< /Type /Pages /Kids [%s] /Count %d >>', implode( ' ', $kids ), count( $kids ) );
		ksort( $objs );

		$pdf     = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
		$offsets = array();
		foreach ( $objs as $num => $body ) {
			$offsets[ $num ] = strlen( $pdf );
			$pdf            .= $num . " 0 obj\n" . $body . "\nendobj\n";
		}
		$xref = strlen( $pdf );
		$size = max( array_keys( $objs ) ) + 1;
		$pdf .= "xref\n0 " . $size . "\n0000000000 65535 f \n";
		for ( $i = 1; $i < $size; $i++ ) {
			$pdf .= sprintf( "%010d 00000 n \n", $offsets[ $i ] );
		}
		$pdf .= "trailer\n<< /Size " . $size . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";

		return $pdf;
	}
}
