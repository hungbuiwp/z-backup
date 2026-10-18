<?php
/**
 * WP-CLI commands.
 *
 * @package ZBackup
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_CLI' ) ) {
	return;
}

/**
 * Back up, restore and verify sites with Z Backup.
 */
class ZBackup_CLI {

	/**
	 * Creates a backup.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Archive format.
	 * ---
	 * default: zbak
	 * options:
	 *   - zbak
	 *   - wpress
	 *   - zip
	 *   - both
	 * ---
	 *
	 * [--include-core]
	 * : Also include WordPress core files (zbak and zip only).
	 *
	 * [--exclude-uploads]
	 * : Skip the uploads folder.
	 *
	 * ## EXAMPLES
	 *
	 *     wp zbackup backup
	 *     wp zbackup backup --format=wpress
	 *
	 * @when after_wp_load
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function backup( $args, $assoc_args ) {
		$format = isset( $assoc_args['format'] ) ? $assoc_args['format'] : 'zbak';

		/* translators: %s: archive format. */
		WP_CLI::log( sprintf( __( 'Creating a %s backup...', 'z-backup' ), strtoupper( $format ) ) );

		try {
			$result = ZBackup_Engine::create_backup(
				array(
					'format'          => $format,
					'include_core'    => isset( $assoc_args['include-core'] ),
					'exclude_uploads' => isset( $assoc_args['exclude-uploads'] ),
				)
			);
		} catch ( Exception $e ) {
			/* translators: %s: error message. */
			WP_CLI::error( sprintf( __( 'Backup failed: %s', 'z-backup' ), html_entity_decode( $e->getMessage(), ENT_QUOTES ) ) );
			return;
		}

		/* translators: 1: tables, 2: rows, 3: files. */
		WP_CLI::success( sprintf( __( 'Backed up %1$d tables (%2$d rows) and %3$d files.', 'z-backup' ), $result['db_stats']['tables'], $result['db_stats']['rows'], $result['files'] ) );
		if ( ! empty( $result['backups'] ) ) {
			WP_CLI\Utils\format_items( 'table', $result['backups'], array( 'filename', 'format_label', 'size_human', 'fingerprint', 'created_at' ) );
		}
	}

	/**
	 * Restores a backup (.zip, .zbak or .wpress).
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Full path, or the name of a file in the z-backups folder.
	 *
	 * [--keep-admin[=<login>]]
	 * : Keep the current password of <login> (default: admin) after restoring.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp zbackup restore backup.zbak --yes
	 *
	 * @when after_wp_load
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function restore( $args, $assoc_args ) {
		$file = $this->locate( $args[0] );

		WP_CLI::confirm( __( 'The current database and files will be overwritten. Continue?', 'z-backup' ), $assoc_args );

		$verify = ZBackup_Engine::verify_backup( $file );
		if ( empty( $verify['valid'] ) ) {
			/* translators: %s: reason. */
			WP_CLI::error( sprintf( __( 'Invalid backup file: %s', 'z-backup' ), $verify['message'] ) );
		}
		WP_CLI::log( $verify['message'] );

		$keep = isset( $assoc_args['keep-admin'] ) ? $assoc_args['keep-admin'] : null;
		try {
			$res = ZBackup_Engine::restore_backup(
				$file,
				array(
					'keep_admin_credentials' => null !== $keep,
					'keep_admin_login'       => is_string( $keep ) ? $keep : '',
				)
			);
		} catch ( Exception $e ) {
			/* translators: %s: error message. */
			WP_CLI::error( sprintf( __( 'Restore failed: %s', 'z-backup' ), html_entity_decode( $e->getMessage(), ENT_QUOTES ) ) );
			return;
		}

		if ( ! empty( $res['db_failed'] ) ) {
			/* translators: 1: failed statements, 2: total statements. */
			WP_CLI::warning( sprintf( __( '%1$d of %2$d SQL statements failed:', 'z-backup' ), $res['db_failed'], $res['db_statements'] ) );
			foreach ( $res['db_errors'] as $err ) {
				WP_CLI::log( '  - ' . $err );
			}
		}

		/* translators: 1: format, 2: files, 3: SQL statements, 4: rows with replaced URLs. */
		WP_CLI::success( sprintf( __( 'Restore complete (.%1$s): %2$d files, %3$d SQL statements, %4$d rows updated with the new URL.', 'z-backup' ), $res['format'], $res['files_restored'], $res['db_statements'], $res['replaced_rows'] ) );
	}

	/**
	 * Lists stored backups.
	 *
	 * @when after_wp_load
	 *
	 * @subcommand list
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function list_( $args, $assoc_args ) {
		$backups = ZBackup_Engine::list_backups();
		if ( empty( $backups ) ) {
			WP_CLI::log( __( 'No backups yet.', 'z-backup' ) );
			return;
		}
		WP_CLI\Utils\format_items( 'table', $backups, array( 'filename', 'format_label', 'size_human', 'fingerprint', 'created_at' ) );
	}

	/**
	 * Checks the integrity of a backup.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Full path, or the name of a file in the z-backups folder.
	 *
	 * @when after_wp_load
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function verify( $args, $assoc_args ) {
		$res = ZBackup_Engine::verify_backup( $this->locate( $args[0] ) );
		if ( empty( $res['valid'] ) ) {
			WP_CLI::error( $res['message'] );
		}
		WP_CLI::success( $res['message'] . ' | SHA-256: ' . $res['sha256'] );
	}

	/**
	 * Resolves a CLI file argument.
	 *
	 * @param string $file Path or file name.
	 * @return string
	 */
	private function locate( $file ) {
		if ( is_file( $file ) ) {
			return $file;
		}
		$candidate = ZBackup_Engine::resolve_backup_path( basename( $file ) );
		if ( '' !== $candidate && is_file( $candidate ) ) {
			return $candidate;
		}
		/* translators: %s: file name. */
		WP_CLI::error( sprintf( __( 'Backup file not found: %s', 'z-backup' ), $file ) );
		return '';
	}
}

WP_CLI::add_command( 'zbackup', 'ZBackup_CLI' );
