<?php
/**
 * Runs when the plugin is deleted from wp-admin.
 * Removes the single option this plugin creates.
 *
 * @package GoogleDriveUpload
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'gdu_settings' );
