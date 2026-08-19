<?php
/**
 * Admin settings page + Google OAuth connect flow.
 *
 * This adds "Settings -> Google Drive Upload" where the site owner enters
 * their Google Client ID and Client Secret, clicks "Connect Google Drive",
 * approves access on Google, and the plugin saves a Refresh Token.
 *
 * The site owner is the only person who connects Google — visitors never do.
 *
 * @package GoogleDriveUpload
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class GDU_Admin {

	/**
	 * The OAuth scope we request: full Drive access so we can create folders
	 * and upload files. (Google recommends the narrowest scope that works;
	 * this one is required to manage folders you did not create via the app.)
	 */
	const SCOPE = 'https://www.googleapis.com/auth/drive';

	/**
	 * Google's OAuth consent endpoint.
	 */
	const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';

	/**
	 * Register all admin hooks.
	 */
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'add_settings_page' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_init', array( $this, 'maybe_handle_connect' ) );
		add_action( 'admin_init', array( $this, 'maybe_handle_oauth_callback' ) );

		// AJAX handler for the "Test Google Drive Connection" button.
		add_action( 'wp_ajax_gdu_test_connection', array( $this, 'ajax_test_connection' ) );
	}

	/**
	 * The redirect URI Google sends the admin back to after they approve.
	 *
	 * Built from the site URL so it works on any domain. This exact URL must
	 * also be added in the Google Cloud Console as an authorized redirect URI.
	 *
	 * @return string
	 */
	public function get_redirect_uri() {
		return admin_url( 'options-general.php?page=google-drive-upload&gdu_action=oauth-callback' );
	}

	/**
	 * Add the settings page under the WordPress "Settings" menu.
	 */
	public function add_settings_page() {
		add_options_page(
			'Google Drive Upload',
			'Google Drive Upload',
			'manage_options',
			'google-drive-upload',
			array( $this, 'render_settings_page' )
		);
	}

	/**
	 * Register the single settings option and its fields.
	 *
	 * We store everything in one option array to keep things simple. The
	 * refresh token is preserved when the admin saves the other fields.
	 */
	public function register_settings() {
		register_setting(
			'gdu_settings_group',
			GDU_OPTION_KEY,
			array( $this, 'sanitize_settings' )
		);
	}

	/**
	 * Clean up the submitted settings before saving.
	 *
	 * @param array $input Raw values from the settings form.
	 * @return array Clean values to store.
	 */
	public function sanitize_settings( $input ) {
		$existing = get_option( GDU_OPTION_KEY, array() );

		$clean = array();
		$clean['client_id']     = isset( $input['client_id'] ) ? sanitize_text_field( $input['client_id'] ) : '';
		$clean['client_secret'] = isset( $input['client_secret'] ) ? sanitize_text_field( $input['client_secret'] ) : '';

		// The refresh token is set by the OAuth flow, not typed in normally.
		// Keep whatever we already have unless the admin explicitly changes it.
		if ( isset( $input['refresh_token'] ) && '' !== trim( $input['refresh_token'] ) ) {
			$clean['refresh_token'] = sanitize_text_field( $input['refresh_token'] );
		} elseif ( ! empty( $existing['refresh_token'] ) ) {
			$clean['refresh_token'] = $existing['refresh_token'];
		} else {
			$clean['refresh_token'] = '';
		}

		return $clean;
	}

	/**
	 * Step 1 of OAuth: send the admin to Google's consent screen.
	 *
	 * Triggered by the "Connect Google Drive" button.
	 */
	public function maybe_handle_connect() {
		if ( ! isset( $_GET['page'], $_GET['gdu_action'] ) ) {
			return;
		}

		if ( 'google-drive-upload' !== $_GET['page'] || 'connect' !== $_GET['gdu_action'] ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You are not allowed to do this.' );
		}

		check_admin_referer( 'gdu_connect' );

		$settings = get_option( GDU_OPTION_KEY, array() );

		if ( empty( $settings['client_id'] ) || empty( $settings['client_secret'] ) ) {
			$this->redirect_with_notice( 'missing_credentials' );
		}

		// Ask Google for offline access so we receive a refresh token.
		$params = array(
			'client_id'              => $settings['client_id'],
			'redirect_uri'           => $this->get_redirect_uri(),
			'response_type'          => 'code',
			'scope'                  => self::SCOPE,
			'access_type'            => 'offline',
			'prompt'                 => 'consent',
			'include_granted_scopes' => 'true',
		);

		wp_redirect( self::AUTH_URL . '?' . http_build_query( $params ) );
		exit;
	}

	/**
	 * Step 2 of OAuth: Google redirects back with a code; swap it for tokens.
	 */
	public function maybe_handle_oauth_callback() {
		if ( ! isset( $_GET['page'], $_GET['gdu_action'] ) ) {
			return;
		}

		if ( 'google-drive-upload' !== $_GET['page'] || 'oauth-callback' !== $_GET['gdu_action'] ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You are not allowed to do this.' );
		}

		// Google returned an error (e.g. the admin clicked "Cancel").
		if ( isset( $_GET['error'] ) ) {
			$this->redirect_with_notice( 'oauth_error' );
		}

		if ( empty( $_GET['code'] ) ) {
			$this->redirect_with_notice( 'oauth_error' );
		}

		$code     = sanitize_text_field( wp_unslash( $_GET['code'] ) );
		$settings = get_option( GDU_OPTION_KEY, array() );

		// Exchange the authorization code for an access + refresh token.
		$response = wp_remote_post(
			GDU_Drive_API::TOKEN_URL,
			array(
				'timeout' => 20,
				'body'    => array(
					'code'          => $code,
					'client_id'     => $settings['client_id'],
					'client_secret' => $settings['client_secret'],
					'redirect_uri'  => $this->get_redirect_uri(),
					'grant_type'    => 'authorization_code',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			error_log( 'GDU: OAuth token exchange failed (HTTP error).' );
			$this->redirect_with_notice( 'oauth_error' );
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( empty( $body['refresh_token'] ) ) {
			// This usually means the account was already connected before and
			// Google did not send a new refresh token. Asking again with
			// prompt=consent (which we do) normally fixes it.
			error_log( 'GDU: OAuth response did not include a refresh token.' );
			$this->redirect_with_notice( 'no_refresh_token' );
		}

		$settings['refresh_token'] = sanitize_text_field( $body['refresh_token'] );
		update_option( GDU_OPTION_KEY, $settings );

		$this->redirect_with_notice( 'connected' );
	}

	/**
	 * Redirect back to the settings page with a small status flag.
	 *
	 * @param string $notice A short notice key shown by render_settings_page().
	 */
	private function redirect_with_notice( $notice ) {
		wp_redirect(
			admin_url( 'options-general.php?page=google-drive-upload&gdu_notice=' . $notice )
		);
		exit;
	}

	/**
	 * AJAX: test that the stored credentials can reach Google Drive.
	 */
	public function ajax_test_connection() {
		check_ajax_referer( 'gdu_admin', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Not allowed.' ) );
		}

		$api    = new GDU_Drive_API();
		$result = $api->test_connection();

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => 'Google Drive connection failed.' ) );
		}

		wp_send_json_success( array( 'message' => 'Google Drive connection successful.' ) );
	}

	/**
	 * Show any status notices at the top of the settings page.
	 */
	private function render_notice() {
		if ( empty( $_GET['gdu_notice'] ) ) {
			return;
		}

		$notice   = sanitize_text_field( wp_unslash( $_GET['gdu_notice'] ) );
		$messages = array(
			'connected'           => array( 'success', 'Google Drive connected successfully.' ),
			'missing_credentials' => array( 'error', 'Please enter and save your Client ID and Client Secret first.' ),
			'oauth_error'         => array( 'error', 'Google authorization was cancelled or failed. Please try again.' ),
			'no_refresh_token'    => array( 'error', 'Google did not return a refresh token. Please try connecting again.' ),
		);

		if ( ! isset( $messages[ $notice ] ) ) {
			return;
		}

		$type = 'success' === $messages[ $notice ][0] ? 'notice-success' : 'notice-error';
		printf(
			'<div class="notice %s is-dismissible"><p>%s</p></div>',
			esc_attr( $type ),
			esc_html( $messages[ $notice ][1] )
		);
	}

	/**
	 * Render the settings page HTML.
	 */
	public function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings   = get_option( GDU_OPTION_KEY, array() );
		$client_id  = isset( $settings['client_id'] ) ? $settings['client_id'] : '';
		$secret     = isset( $settings['client_secret'] ) ? $settings['client_secret'] : '';
		$refresh    = isset( $settings['refresh_token'] ) ? $settings['refresh_token'] : '';
		$api        = new GDU_Drive_API();
		$connected  = $api->is_connected();

		// Enqueue the tiny admin script for the "Test connection" button.
		wp_enqueue_script(
			'gdu-admin',
			GDU_URL . 'assets/js/google-drive-upload-admin.js',
			array(),
			GDU_VERSION,
			true
		);
		wp_localize_script(
			'gdu-admin',
			'gduAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'gdu_admin' ),
			)
		);

		$connect_url = wp_nonce_url(
			admin_url( 'options-general.php?page=google-drive-upload&gdu_action=connect' ),
			'gdu_connect'
		);
		?>
		<div class="wrap">
			<h1>Google Drive Upload Settings</h1>

			<?php $this->render_notice(); ?>

			<p>
				Google Drive must be connected using <strong>Google OAuth</strong>.
				<strong>Do not enter your Gmail password here.</strong>
			</p>

			<form method="post" action="options.php">
				<?php settings_fields( 'gdu_settings_group' ); ?>

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">
							<label for="gdu_client_id">Google Client ID</label>
						</th>
						<td>
							<input type="text" id="gdu_client_id"
								name="<?php echo esc_attr( GDU_OPTION_KEY ); ?>[client_id]"
								value="<?php echo esc_attr( $client_id ); ?>"
								class="regular-text" autocomplete="off">
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="gdu_client_secret">Google Client Secret</label>
						</th>
						<td>
							<input type="password" id="gdu_client_secret"
								name="<?php echo esc_attr( GDU_OPTION_KEY ); ?>[client_secret]"
								value="<?php echo esc_attr( $secret ); ?>"
								class="regular-text" autocomplete="off">
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="gdu_refresh_token">Google Refresh Token</label>
						</th>
						<td>
							<input type="password" id="gdu_refresh_token"
								name="<?php echo esc_attr( GDU_OPTION_KEY ); ?>[refresh_token]"
								value="<?php echo esc_attr( $refresh ); ?>"
								class="regular-text" autocomplete="off">
							<p class="description">
								This is filled in automatically when you click
								“Connect Google Drive”. You normally don’t need to edit it.
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Redirect URI</th>
						<td>
							<code><?php echo esc_html( $this->get_redirect_uri() ); ?></code>
							<p class="description">
								Add this exact URL as an “Authorized redirect URI”
								in the Google Cloud Console.
							</p>
						</td>
					</tr>
				</table>

				<?php submit_button( 'Save Settings' ); ?>
			</form>

			<hr>

			<h2>Connect Google Drive</h2>
			<p>
				After saving your Client ID and Client Secret, click the button
				below to authorize your Google account.
			</p>
			<p>
				<a href="<?php echo esc_url( $connect_url ); ?>" class="button button-primary">
					Connect Google Drive
				</a>
			</p>

			<h2>Connection Status</h2>
			<p>
				Status:
				<?php if ( $connected ) : ?>
					<strong style="color:#0a7d28;">Connected</strong>
				<?php else : ?>
					<strong style="color:#b32d2e;">Not Connected</strong>
				<?php endif; ?>
			</p>

			<p>
				<button type="button" class="button" id="gdu-test-button">
					Test Google Drive Connection
				</button>
				<span id="gdu-test-result" style="margin-left:10px;"></span>
			</p>
		</div>
		<?php
	}
}
