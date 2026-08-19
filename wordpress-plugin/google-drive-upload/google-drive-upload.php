<?php
/**
 * Plugin Name: Google Drive Upload
 * Description: Adds a [google-drive-upload] shortcode. Visitors enter their email, then upload a file, and the file is stored in a folder (named from the email) inside the site owner's Google Drive. Uses Google OAuth 2.0 — no Gmail password is ever used.
 * Version:     1.0.0
 * Author:      Rise Web
 * License:     GPLv2 or later
 * Text Domain: google-drive-upload
 * Requires at least: 5.8
 * Requires PHP: 7.4
 *
 * How it works:
 *   Browser  ->  WordPress AJAX  ->  PHP  ->  Google Drive API
 * The Google credentials (Client Secret / Refresh Token) always stay on the
 * server. They are never sent to the browser.
 *
 * @package GoogleDriveUpload
 */

// Prevent direct access to this file.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Handy constants used across the plugin.
define( 'GDU_VERSION', '1.0.0' );
define( 'GDU_DIR', plugin_dir_path( __FILE__ ) );
define( 'GDU_URL', plugin_dir_url( __FILE__ ) );
define( 'GDU_BASENAME', plugin_basename( __FILE__ ) );

// The single WordPress option where all settings are stored.
define( 'GDU_OPTION_KEY', 'gdu_settings' );

/*
 * Load the plugin's PHP classes.
 * There are only three, to keep things simple:
 *   - Google Drive API  (talks to Google)
 *   - Admin             (settings page + OAuth connect + test button)
 *   - Upload            (shortcode + AJAX file upload for visitors)
 */
require_once GDU_DIR . 'includes/class-google-drive-api.php';
require_once GDU_DIR . 'includes/class-google-drive-admin.php';
require_once GDU_DIR . 'includes/class-google-drive-upload.php';

/**
 * Start the plugin.
 *
 * We create the admin and front-end handlers once WordPress is ready.
 */
function gdu_init() {
	// Admin settings page + OAuth flow (only needed in wp-admin, but the
	// class registers its own admin-only hooks, so it is safe to load always).
	new GDU_Admin();

	// Front-end shortcode + AJAX upload handler.
	new GDU_Upload();
}
add_action( 'plugins_loaded', 'gdu_init' );
