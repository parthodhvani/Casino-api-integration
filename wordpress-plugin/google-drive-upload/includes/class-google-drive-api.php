<?php
/**
 * Google Drive API helper.
 *
 * This class does all the talking to Google. It knows how to:
 *   - swap a saved refresh token for a short-lived access token
 *   - find a folder by name
 *   - create a folder
 *   - upload a file into a folder
 *
 * It uses the WordPress HTTP API (wp_remote_*) so no external library is
 * needed. All Google credentials stay on the server and are never returned
 * to the browser.
 *
 * @package GoogleDriveUpload
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class GDU_Drive_API {

	/**
	 * Google's OAuth 2.0 token endpoint (used to get access tokens).
	 */
	const TOKEN_URL = 'https://oauth2.googleapis.com/token';

	/**
	 * Google Drive API endpoints (v3).
	 */
	const FILES_URL  = 'https://www.googleapis.com/drive/v3/files';
	const UPLOAD_URL = 'https://www.googleapis.com/upload/drive/v3/files';

	/**
	 * Saved plugin settings (client id, client secret, refresh token).
	 *
	 * @var array
	 */
	private $settings;

	/**
	 * Load the saved settings when the class is created.
	 */
	public function __construct() {
		$this->settings = get_option( GDU_OPTION_KEY, array() );
	}

	/**
	 * Are the basic Google credentials present?
	 *
	 * We need a Client ID, a Client Secret and a Refresh Token before we can
	 * do anything with Google Drive.
	 *
	 * @return bool True when the plugin looks connected.
	 */
	public function is_connected() {
		return ! empty( $this->settings['client_id'] )
			&& ! empty( $this->settings['client_secret'] )
			&& ! empty( $this->settings['refresh_token'] );
	}

	/**
	 * Get a fresh Google access token using the saved refresh token.
	 *
	 * Access tokens only last about an hour, so we ask Google for a new one
	 * each time (Google returns them quickly). We never store the access
	 * token permanently.
	 *
	 * @return string|WP_Error The access token, or a WP_Error on failure.
	 */
	public function get_access_token() {
		if ( ! $this->is_connected() ) {
			return new WP_Error( 'gdu_not_connected', 'Google Drive is not connected.' );
		}

		$response = wp_remote_post(
			self::TOKEN_URL,
			array(
				'timeout' => 20,
				'body'    => array(
					'client_id'     => $this->settings['client_id'],
					'client_secret' => $this->settings['client_secret'],
					'refresh_token' => $this->settings['refresh_token'],
					'grant_type'    => 'refresh_token',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( empty( $body['access_token'] ) ) {
			// Log for the admin, but do not leak details to visitors.
			error_log( 'GDU: could not get access token from Google.' );
			return new WP_Error( 'gdu_no_token', 'Could not get a Google access token.' );
		}

		return $body['access_token'];
	}

	/**
	 * Find an existing Google Drive folder by name.
	 *
	 * We search by folder name so we don't create the same customer folder
	 * multiple times. Returns the folder ID if found, or an empty string if
	 * no matching folder exists.
	 *
	 * @param string $folder_name  The folder name to look for.
	 * @param string $access_token A valid Google access token.
	 * @return string|WP_Error Folder ID, empty string if not found, or WP_Error.
	 */
	public function find_folder( $folder_name, $access_token ) {
		// Escape single quotes for the Drive query language.
		$safe_name = str_replace( "'", "\\'", $folder_name );

		$query = sprintf(
			"name = '%s' and mimeType = 'application/vnd.google-apps.folder' and trashed = false",
			$safe_name
		);

		// Build the query string by hand so the Drive query is encoded exactly once.
		$url = self::FILES_URL
			. '?q=' . rawurlencode( $query )
			. '&fields=' . rawurlencode( 'files(id,name)' )
			. '&spaces=drive';

		$response = wp_remote_get(
			$url,
			array(
				'timeout' => 20,
				'headers' => array(
					'Authorization' => 'Bearer ' . $access_token,
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! empty( $body['files'][0]['id'] ) ) {
			return $body['files'][0]['id'];
		}

		// No folder found — return an empty string so the caller can create one.
		return '';
	}

	/**
	 * Create a new Google Drive folder in the root of My Drive.
	 *
	 * @param string $folder_name  The folder name to create.
	 * @param string $access_token A valid Google access token.
	 * @return string|WP_Error The new folder ID, or a WP_Error on failure.
	 */
	public function create_folder( $folder_name, $access_token ) {
		$response = wp_remote_post(
			self::FILES_URL . '?fields=id',
			array(
				'timeout' => 20,
				'headers' => array(
					'Authorization' => 'Bearer ' . $access_token,
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode(
					array(
						'name'     => $folder_name,
						'mimeType' => 'application/vnd.google-apps.folder',
					)
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( empty( $body['id'] ) ) {
			error_log( 'GDU: could not create Drive folder "' . $folder_name . '".' );
			return new WP_Error( 'gdu_no_folder', 'Could not create the Google Drive folder.' );
		}

		return $body['id'];
	}

	/**
	 * Find the folder for this email, or create it if it does not exist yet.
	 *
	 * This keeps one folder per visitor so repeat uploads land in the same
	 * place instead of creating folder-1, folder-2, etc.
	 *
	 * @param string $folder_name  The folder name (email prefix).
	 * @param string $access_token A valid Google access token.
	 * @return string|WP_Error The folder ID, or a WP_Error on failure.
	 */
	public function get_or_create_folder( $folder_name, $access_token ) {
		$folder_id = $this->find_folder( $folder_name, $access_token );

		if ( is_wp_error( $folder_id ) ) {
			return $folder_id;
		}

		if ( '' !== $folder_id ) {
			// Reuse the existing folder.
			return $folder_id;
		}

		return $this->create_folder( $folder_name, $access_token );
	}

	/**
	 * Upload a file into a Google Drive folder.
	 *
	 * We use Drive's "multipart" upload: one request that contains both the
	 * file's metadata (name + parent folder) and the file's bytes.
	 *
	 * @param string $file_path    Absolute path to the temporary file on disk.
	 * @param string $file_name    The name to give the file in Drive.
	 * @param string $mime_type    The file's MIME type.
	 * @param string $folder_id    The parent folder ID.
	 * @param string $access_token A valid Google access token.
	 * @return array|WP_Error Uploaded file info (id, name), or a WP_Error.
	 */
	public function upload_file( $file_path, $file_name, $mime_type, $folder_id, $access_token ) {
		if ( ! is_readable( $file_path ) ) {
			return new WP_Error( 'gdu_file_missing', 'The uploaded file could not be read.' );
		}

		$file_contents = file_get_contents( $file_path );

		if ( false === $file_contents ) {
			return new WP_Error( 'gdu_file_read', 'The uploaded file could not be read.' );
		}

		// A random boundary string that separates the two parts of the request.
		$boundary = wp_generate_password( 24, false );

		$metadata = wp_json_encode(
			array(
				'name'    => $file_name,
				'parents' => array( $folder_id ),
			)
		);

		// Build the multipart body: part 1 is JSON metadata, part 2 is the file.
		$eol  = "\r\n";
		$body  = '--' . $boundary . $eol;
		$body .= 'Content-Type: application/json; charset=UTF-8' . $eol . $eol;
		$body .= $metadata . $eol;
		$body .= '--' . $boundary . $eol;
		$body .= 'Content-Type: ' . $mime_type . $eol . $eol;
		$body .= $file_contents . $eol;
		$body .= '--' . $boundary . '--';

		$response = wp_remote_post(
			self::UPLOAD_URL . '?uploadType=multipart&fields=id,name',
			array(
				'timeout' => 60,
				'headers' => array(
					'Authorization' => 'Bearer ' . $access_token,
					'Content-Type'  => 'multipart/related; boundary=' . $boundary,
				),
				'body'    => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$result = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( empty( $result['id'] ) ) {
			error_log( 'GDU: file upload to Google Drive failed.' );
			return new WP_Error( 'gdu_upload_failed', 'The file could not be uploaded to Google Drive.' );
		}

		return $result;
	}

	/**
	 * Simple connection test used by the admin "Test" button.
	 *
	 * It just tries to get an access token — if that works, the stored
	 * credentials are valid.
	 *
	 * @return true|WP_Error True on success, or a WP_Error on failure.
	 */
	public function test_connection() {
		$token = $this->get_access_token();

		if ( is_wp_error( $token ) ) {
			return $token;
		}

		return true;
	}
}
