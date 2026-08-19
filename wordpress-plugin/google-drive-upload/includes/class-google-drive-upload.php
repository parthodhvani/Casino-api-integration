<?php
/**
 * Front-end shortcode and AJAX file upload.
 *
 * This class:
 *   - registers the [google-drive-upload] shortcode
 *   - loads the CSS/JS only on pages that use the shortcode
 *   - handles the AJAX upload: validate email, validate file, then push the
 *     file to Google Drive and clean up the temporary file
 *
 * @package GoogleDriveUpload
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class GDU_Upload {

	/*
	 * -----------------------------------------------------------------------
	 * SETTINGS YOU CAN CHANGE
	 * -----------------------------------------------------------------------
	 */

	/**
	 * Allowed file extensions.
	 *
	 * Add or remove file extensions here.
	 *
	 * @var array
	 */
	private $allowed_file_types = array(
		'pdf',
		'doc',
		'docx',
		'xls',
		'xlsx',
		'jpg',
		'jpeg',
		'png',
		'txt',
	);

	/**
	 * Maximum file size in bytes.
	 *
	 * Maximum file size is 10 MB. Change the number of MB below to adjust it.
	 *
	 * @var int
	 */
	private $max_file_size = 10 * 1024 * 1024; // 10 MB.

	/*
	 * -----------------------------------------------------------------------
	 */

	/**
	 * Have we already enqueued the assets? Prevents doing it twice when the
	 * shortcode appears multiple times on one page.
	 *
	 * @var bool
	 */
	private $assets_registered = false;

	/**
	 * Register hooks.
	 */
	public function __construct() {
		add_shortcode( 'google-drive-upload', array( $this, 'render_shortcode' ) );

		// Register (but don't force-load) the assets early.
		add_action( 'wp_enqueue_scripts', array( $this, 'register_assets' ) );

		// AJAX handlers — available to logged-in and logged-out visitors.
		add_action( 'wp_ajax_gdu_upload_file', array( $this, 'ajax_upload_file' ) );
		add_action( 'wp_ajax_nopriv_gdu_upload_file', array( $this, 'ajax_upload_file' ) );

		// Validate the email over AJAX before opening the modal.
		add_action( 'wp_ajax_gdu_validate_email', array( $this, 'ajax_validate_email' ) );
		add_action( 'wp_ajax_nopriv_gdu_validate_email', array( $this, 'ajax_validate_email' ) );
	}

	/**
	 * Register the CSS and JS so they can be enqueued on demand.
	 */
	public function register_assets() {
		wp_register_style(
			'gdu-style',
			GDU_URL . 'assets/css/google-drive-upload.css',
			array(),
			GDU_VERSION
		);

		wp_register_script(
			'gdu-script',
			GDU_URL . 'assets/js/google-drive-upload.js',
			array(),
			GDU_VERSION,
			true
		);

		wp_localize_script(
			'gdu-script',
			'gduData',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'gdu_upload' ),
			)
		);
	}

	/**
	 * Enqueue the assets only when the shortcode is actually used.
	 */
	private function enqueue_assets() {
		if ( $this->assets_registered ) {
			return;
		}

		wp_enqueue_style( 'gdu-style' );
		wp_enqueue_script( 'gdu-script' );
		$this->assets_registered = true;
	}

	/**
	 * Output the shortcode: email form + upload modal.
	 *
	 * A unique ID is generated for each instance so multiple shortcodes on
	 * one page don't clash.
	 *
	 * @return string The HTML markup.
	 */
	public function render_shortcode() {
		// Load CSS/JS only now that we know the shortcode is on the page.
		$this->enqueue_assets();

		// Unique suffix so IDs stay unique if the shortcode is used twice.
		$uid = 'gdu-' . wp_rand( 1000, 9999 );

		ob_start();
		?>
		<div class="gdu-container" id="<?php echo esc_attr( $uid ); ?>">

			<form class="gdu-email-form">
				<label for="<?php echo esc_attr( $uid ); ?>-email">Email ID</label>
				<input type="email"
					id="<?php echo esc_attr( $uid ); ?>-email"
					class="gdu-email"
					name="email"
					required
					autocomplete="email">
				<button type="submit" class="gdu-continue">Continue</button>
				<div class="gdu-message" role="alert" aria-live="polite"></div>
			</form>

			<!-- Upload modal (hidden until a valid email is entered). -->
			<div class="gdu-modal" role="dialog" aria-modal="true"
				aria-label="Upload your file" hidden>
				<div class="gdu-modal-content">
					<button type="button" class="gdu-close" aria-label="Close">&times;</button>
					<h3>Upload Your File</h3>

					<form class="gdu-file-form">
						<label for="<?php echo esc_attr( $uid ); ?>-file">Select your file</label>
						<input type="file"
							id="<?php echo esc_attr( $uid ); ?>-file"
							class="gdu-file"
							name="file"
							required>
						<button type="submit" class="gdu-upload-btn">Upload File</button>
						<div class="gdu-upload-message" role="alert" aria-live="polite"></div>
					</form>
				</div>
			</div>

		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Turn an email into a safe Google Drive folder name (the part before @).
	 *
	 * Handles unusual emails safely: if the prefix ends up empty after
	 * sanitizing, we fall back to a generic name.
	 *
	 * @param string $email The visitor's email address.
	 * @return string A safe folder name.
	 */
	private function folder_name_from_email( $email ) {
		$parts       = explode( '@', $email );
		$folder_name = sanitize_file_name( $parts[0] );

		if ( '' === trim( $folder_name ) ) {
			$folder_name = 'uploads';
		}

		return $folder_name;
	}

	/**
	 * AJAX: validate the email address on the server.
	 *
	 * We never trust the browser's validation alone.
	 */
	public function ajax_validate_email() {
		check_ajax_referer( 'gdu_upload', 'nonce' );

		$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';

		if ( ! is_email( $email ) ) {
			wp_send_json_error( array( 'message' => 'Please enter a valid email address.' ) );
		}

		wp_send_json_success( array( 'message' => '' ) );
	}

	/**
	 * AJAX: handle the file upload from the visitor.
	 *
	 * Steps: verify nonce -> validate email -> validate file -> connect to
	 * Google -> find/create folder -> upload -> delete temp file.
	 */
	public function ajax_upload_file() {
		// 1. Verify the nonce.
		check_ajax_referer( 'gdu_upload', 'nonce' );

		// 2. Validate the email again on the server.
		$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';

		if ( ! is_email( $email ) ) {
			wp_send_json_error( array( 'message' => 'Please enter a valid email address.' ) );
		}

		// 3. Make sure a file was actually sent.
		if ( empty( $_FILES['file'] ) || ! isset( $_FILES['file']['tmp_name'] ) ) {
			wp_send_json_error( array( 'message' => 'Please select a file.' ) );
		}

		$file = $_FILES['file'];

		// Check for PHP upload errors (0 means success).
		if ( ! isset( $file['error'] ) || UPLOAD_ERR_OK !== (int) $file['error'] ) {
			// UPLOAD_ERR_INI_SIZE / FORM_SIZE mean the file was too big for PHP.
			if ( in_array( (int) $file['error'], array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true ) ) {
				wp_send_json_error(
					array( 'message' => 'The selected file is too large. Maximum allowed size is ' . $this->max_size_label() . '.' )
				);
			}
			wp_send_json_error( array( 'message' => 'Please select a file.' ) );
		}

		// Confirm this really is an uploaded file (not a path injection).
		if ( ! is_uploaded_file( $file['tmp_name'] ) ) {
			wp_send_json_error( array( 'message' => 'Please select a file.' ) );
		}

		// 4. Validate the file size.
		if ( (int) $file['size'] > $this->max_file_size ) {
			wp_send_json_error(
				array( 'message' => 'The selected file is too large. Maximum allowed size is ' . $this->max_size_label() . '.' )
			);
		}

		// 5. Validate the file type. Don't trust the browser-supplied name/type.
		$original_name = sanitize_file_name( $file['name'] );
		$check         = wp_check_filetype( $original_name, $this->allowed_mime_map() );
		$extension     = strtolower( pathinfo( $original_name, PATHINFO_EXTENSION ) );

		if ( empty( $check['ext'] ) || ! in_array( $extension, $this->allowed_file_types, true ) ) {
			wp_send_json_error( array( 'message' => 'This file type is not allowed.' ) );
		}

		$mime_type = $check['type'];

		// 6. Make sure Google Drive is connected before we bother uploading.
		$api = new GDU_Drive_API();

		if ( ! $api->is_connected() ) {
			wp_send_json_error(
				array( 'message' => 'Google Drive is not connected. Please contact the administrator.' )
			);
		}

		// 7. Get a Google access token.
		$access_token = $api->get_access_token();

		if ( is_wp_error( $access_token ) ) {
			wp_send_json_error(
				array( 'message' => 'Google Drive is not connected. Please contact the administrator.' )
			);
		}

		// 8. Find or create the folder for this email.
		$folder_name = $this->folder_name_from_email( $email );
		$folder_id   = $api->get_or_create_folder( $folder_name, $access_token );

		if ( is_wp_error( $folder_id ) ) {
			wp_send_json_error(
				array( 'message' => 'We could not upload the file right now. Please try again.' )
			);
		}

		// 9. Upload the file into that folder.
		$result = $api->upload_file(
			$file['tmp_name'],
			$original_name,
			$mime_type,
			$folder_id,
			$access_token
		);

		if ( is_wp_error( $result ) ) {
			// Keep the temp file for now; PHP will clean it up automatically
			// at the end of the request if it is still the original upload.
			wp_send_json_error(
				array( 'message' => 'We could not upload the file right now. Please try again.' )
			);
		}

		// 10. Success — remove the temporary file from the WordPress server.
		if ( file_exists( $file['tmp_name'] ) ) {
			@unlink( $file['tmp_name'] );
		}

		wp_send_json_success( array( 'message' => 'File uploaded successfully.' ) );
	}

	/**
	 * Build a human-friendly max size label like "10 MB".
	 *
	 * @return string
	 */
	private function max_size_label() {
		return round( $this->max_file_size / ( 1024 * 1024 ) ) . ' MB';
	}

	/**
	 * Build a "mimes" array for wp_check_filetype from the allowed extensions.
	 *
	 * This restricts the check to only the types we allow, so an unexpected
	 * extension is rejected even if WordPress knows its MIME type.
	 *
	 * @return array
	 */
	private function allowed_mime_map() {
		$all      = wp_get_mime_types();
		$filtered = array();

		foreach ( $all as $pattern => $mime ) {
			// $pattern looks like "jpg|jpeg|jpe". Keep it if any of its
			// extensions is in our allowed list.
			$exts = explode( '|', $pattern );
			foreach ( $exts as $ext ) {
				if ( in_array( $ext, $this->allowed_file_types, true ) ) {
					$filtered[ $pattern ] = $mime;
					break;
				}
			}
		}

		return $filtered;
	}
}
