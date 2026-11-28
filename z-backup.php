<?php
/**
 * Plugin Name:       Z Backup
 * Plugin URI:        https://github.com/hungbuiwp/z-backup
 * Description:       Back up and restore your WordPress site as a .zbak / .wpress stream archive or a standard .zip (database + files), with chunked uploads and serialization-safe URL replacement. Reads and writes .wpress files compatible with All-in-One WP Migration.
 * Version:           1.1.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Hùng Bùi
 * Author URI:        https://github.com/hungbuiwp
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       z-backup
 * Domain Path:       /languages
 *
 * @package ZBackup
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ZBACKUP_VERSION', '1.1.0' );
define( 'ZBACKUP_FILE', __FILE__ );
define( 'ZBACKUP_DIR', plugin_dir_path( __FILE__ ) );
define( 'ZBACKUP_URL', plugin_dir_url( __FILE__ ) );
define( 'ZBACKUP_REPO_URL', 'https://github.com/hungbuiwp/z-backup' );

require_once ZBACKUP_DIR . 'includes/class-zbackup-file.php';
require_once ZBACKUP_DIR . 'includes/class-zbackup-progress.php';
require_once ZBACKUP_DIR . 'includes/class-zbackup-engine.php';
require_once ZBACKUP_DIR . 'includes/class-zbackup-admin.php';

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once ZBACKUP_DIR . 'includes/class-zbackup-cli.php';
}

// Close blocking PHP sessions and suppress HTML error output early on Z Backup AJAX requests.
// Full resource limit boosting runs after authentication inside each AJAX endpoint.
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only checks action prefix to close blocking PHP sessions early.
if ( defined( 'DOING_AJAX' ) && DOING_AJAX && isset( $_REQUEST['action'] ) && 0 === strpos( sanitize_key( wp_unslash( $_REQUEST['action'] ) ), 'zbackup_' ) ) {
	if ( function_exists( 'session_status' ) && PHP_SESSION_ACTIVE === session_status() ) {
		@session_write_close(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}
	if ( function_exists( 'mysqli_report' ) ) {
		@mysqli_report( MYSQLI_REPORT_OFF ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}
	// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.PHP.NoSilencedErrors.Discouraged
	@ini_set( 'display_errors', '0' );
}

/**
 * Uses the translations bundled in /languages when no language pack from
 * translate.wordpress.org is installed for the current locale.
 *
 * @param string|false $path   Languages directory found by WordPress.
 * @param string       $domain Text domain.
 * @param string       $locale Locale.
 * @return string|false
 */
function zbackup_bundled_translations( $path, $domain, $locale ) {
	if ( 'z-backup' !== $domain || $path ) {
		return $path;
	}
	$dir = ZBACKUP_DIR . 'languages/';
	if ( is_readable( $dir . 'z-backup-' . $locale . '.mo' ) || is_readable( $dir . 'z-backup-' . $locale . '.l10n.php' ) ) {
		return $dir;
	}
	return $path;
}
add_filter( 'lang_dir_for_domain', 'zbackup_bundled_translations', 10, 3 );

new ZBackup_Admin();
