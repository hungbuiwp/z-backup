<?php
/**
 * Backup / restore engine.
 *
 * Supports two archive families:
 * 1. Standard .zip: database/database.sql + manifest.json + site files.
 * 2. Stream archives (.wpress / .zbak): 4377-byte block headers, the format used by
 *    All-in-One WP Migration, written and read in chunks so memory use stays flat.
 *
 * @package ZBackup
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- A backup/restore tool must read and write every table directly; object caching does not apply.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Core engine.
 */
class ZBackup_Engine {

	const HEADER_SIZE = 4377;
	const CHUNK_SIZE  = 524288;

	/**
	 * Directory prefix used inside .zbak archives for files that live in the WordPress root (outside wp-content).
	 */
	const ROOT_PREFIX = '__zbackup_root__';

	/**
	 * Placeholder table prefix used by .wpress database dumps.
	 */
	const SERVMASK_PREFIX = 'SERVMASK_PREFIX_';

	/**
	 * Supported archive extensions.
	 *
	 * @var string[]
	 */
	public static $extensions = array( 'zip', 'zbak', 'wpress' );

	/**
	 * Supported backup formats.
	 *
	 * @var string[]
	 */
	public static $formats = array( 'both', 'zip', 'zbak', 'wpress' );

	/**
	 * Internal options of All-in-One WP Migration that are never exported (same as that plugin does).
	 *
	 * @var string[]
	 */
	private static $ai1wm_excluded_options = array( 'ai1wm_status', 'ai1wm_secret_key', 'ai1wm_auth_user', 'ai1wm_auth_password', 'ai1wm_auth_header', 'ai1wm_backups_labels', 'ai1wm_sites_links' );

	/**
	 * Option names that start with "wp_" but are not table-prefixed (kept as-is, same list as All-in-One WP Migration).
	 *
	 * @var string[]
	 */
	private static $reserved_column_prefixes = array( 'wp_force_deactivated_plugins', 'wp_page_for_privacy_policy', 'wp_rocket_settings', 'wp_rocket_dismiss_imagify_notice', 'wp_rocket_no_licence', 'wp_rocket_rocketcdn_old_url', 'wp_rocket_hide_deactivation_form' );

	/**
	 * Cached storage directory path so it never changes mid-restore when wp_options is replaced.
	 *
	 * @var string
	 */
	private static $storage_dir = '';

	/**
	 * Returns (and protects) the backup storage directory.
	 *
	 * @return string
	 */
	public static function get_storage_dir() {
		if ( '' !== self::$storage_dir && is_dir( self::$storage_dir ) ) {
			return self::$storage_dir;
		}

		$dir = self::normalize_path( WP_CONTENT_DIR ) . '/uploads/z-backups';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		self::$storage_dir = $dir;

		// Deny direct HTTP access (Apache). Downloads go through an authenticated AJAX endpoint.
		$htaccess = $dir . '/.htaccess';
		if ( ! is_file( $htaccess ) || false === strpos( ZBackup_File::get_contents( $htaccess ), '# ZBACKUP-DENY' ) ) {
			ZBackup_File::put_contents(
				$htaccess,
				"# ZBACKUP-DENY\nOptions -Indexes\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n"
			);
		}
		// IIS.
		$web_config = $dir . '/web.config';
		if ( ! is_file( $web_config ) ) {
			ZBackup_File::put_contents(
				$web_config,
				"<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n<system.webServer>\n<security>\n<authorization>\n<remove users=\"*\" roles=\"\" verbs=\"\" />\n<add accessType=\"Deny\" users=\"*\" />\n</authorization>\n</security>\n</system.webServer>\n</configuration>\n"
			);
		}
		$index = $dir . '/index.php';
		if ( ! is_file( $index ) ) {
			ZBackup_File::put_contents( $index, "<?php // Silence is golden.\n" );
		}
		return $dir;
	}

	/**
	 * Unguessable token for file names (Nginx ignores .htaccess, so names must not be predictable).
	 *
	 * @param int $length Length.
	 * @return string
	 */
	public static function random_token( $length = 16 ) {
		return strtolower( wp_generate_password( $length, false, false ) );
	}

	/**
	 * Normalizes a path to forward slashes without a trailing slash.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	public static function normalize_path( $path ) {
		return rtrim( str_replace( '\\', '/', (string) $path ), '/' );
	}

	/**
	 * Raises PHP time, memory, session, and error-reporting limits for long-running operations across all servers.
	 */
	public static function boost_environment() {
		// Release any PHP session lock immediately so concurrent AJAX progress/chunk requests never deadlock.
		if ( function_exists( 'session_status' ) && PHP_SESSION_ACTIVE === session_status() ) {
			@session_write_close(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		} elseif ( function_exists( 'session_id' ) && '' !== (string) session_id() ) {
			@session_write_close(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		// Prevent PHP 8.1+ mysqli_sql_exception from crashing the process on non-fatal SQL errors.
		if ( function_exists( 'mysqli_report' ) && defined( 'MYSQLI_REPORT_OFF' ) ) {
			@mysqli_report( MYSQLI_REPORT_OFF ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		@ignore_user_abort( true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.PHP.NoSilencedErrors.Discouraged -- Backups and restores can take longer than max_execution_time.
		}

		// phpcs:disable Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.PHP.IniSet.Risky, WordPress.PHP.IniSet.memory_limit_Disallowed, WordPress.PHP.NoSilencedErrors.Discouraged
		@ini_set( 'max_execution_time', '0' );
		@ini_set( 'max_input_time', '-1' );
		@ini_set( 'max_input_vars', '100000' );
		@ini_set( 'pcre.backtrack_limit', '10000000' );
		@ini_set( 'pcre.recursion_limit', '10000000' );
		@ini_set( 'zlib.output_compression', 'Off' );
		@ini_set( 'output_buffering', 'Off' );

		if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
			@ini_set( 'display_errors', '0' );
		}

		wp_raise_memory_limit( 'admin' );
		foreach ( array( '-1', '4096M', '2048M', '1024M', '512M' ) as $mem_limit ) {
			if ( false !== @ini_set( 'memory_limit', $mem_limit ) ) {
				break;
			}
		}
		// phpcs:enable
	}

	/**
	 * Raises MySQL / MariaDB session timeouts and packet limits so large dumps never disconnect.
	 */
	public static function boost_database_session() {
		global $wpdb;
		$prev = $wpdb->suppress_errors( true );
		$wpdb->query( 'SET SESSION wait_timeout = 28800' );
		$wpdb->query( 'SET SESSION interactive_timeout = 28800' );
		$wpdb->query( 'SET SESSION net_read_timeout = 3600' );
		$wpdb->query( 'SET SESSION net_write_timeout = 3600' );
		$wpdb->query( 'SET SESSION innodb_lock_wait_timeout = 600' );
		$wpdb->query( 'SET SESSION SQL_BIG_SELECTS = 1' );
		$wpdb->query( 'SET GLOBAL max_allowed_packet = 1073741824' );
		$wpdb->suppress_errors( $prev );
	}

	/**
	 * Human-readable label of an archive extension.
	 *
	 * @param string $ext Extension.
	 * @return string
	 */
	public static function format_label( $ext ) {
		if ( 'zbak' === $ext ) {
			return __( 'ZBAK stream', 'z-backup' );
		}
		if ( 'wpress' === $ext ) {
			return __( 'WPRESS (All-in-One WP Migration)', 'z-backup' );
		}
		return __( 'ZIP (database + files)', 'z-backup' );
	}

	/**
	 * Resolves a backup file name to a path inside the storage directory.
	 *
	 * @param string $filename File name.
	 * @return string Empty string when the name is invalid.
	 */
	public static function resolve_backup_path( $filename ) {
		$filename = sanitize_file_name( (string) $filename );
		$ext      = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
		if ( '' === $filename || ! in_array( $ext, self::$extensions, true ) ) {
			return '';
		}
		return self::get_storage_dir() . '/' . $filename;
	}

	/**
	 * Lists existing backups, newest first.
	 *
	 * @return array[]
	 */
	public static function list_backups() {
		$dir = self::get_storage_dir();
		if ( ! is_dir( $dir ) ) {
			return array();
		}

		$backups = array();
		foreach ( (array) scandir( $dir ) as $file ) {
			$ext = strtolower( pathinfo( $file, PATHINFO_EXTENSION ) );
			if ( ! in_array( $ext, self::$extensions, true ) ) {
				continue;
			}
			$full_path = $dir . '/' . $file;
			if ( ! is_file( $full_path ) ) {
				continue;
			}

			$size  = (int) filesize( $full_path );
			$mtime = (int) filemtime( $full_path );

			$backups[] = array(
				'filename'     => $file,
				'path'         => $full_path,
				'size'         => $size,
				'size_human'   => size_format( $size, 2 ),
				'created_at'   => wp_date( 'Y-m-d H:i:s', $mtime ),
				'timestamp'    => $mtime,
				'extension'    => $ext,
				'format_label' => self::format_label( $ext ),
				'fingerprint'  => substr( self::fast_file_fingerprint( $full_path ), 0, 12 ),
			);
		}

		usort(
			$backups,
			function ( $a, $b ) {
				return $b['timestamp'] <=> $a['timestamp'];
			}
		);

		return $backups;
	}

	/**
	 * Builds the backup manifest.
	 *
	 * @param array $options Backup options.
	 * @return array
	 */
	public static function build_manifest( $options = array() ) {
		global $wpdb, $wp_version;

		return array(
			'plugin'         => 'Z Backup',
			'version'        => ZBACKUP_VERSION,
			'created_at'     => current_time( 'mysql' ),
			'timestamp'      => time(),
			'domain'         => wp_parse_url( home_url(), PHP_URL_HOST ),
			'siteurl'        => get_option( 'siteurl' ),
			'home'           => get_option( 'home' ),
			'abspath'        => self::normalize_path( ABSPATH ),
			'wp_content_dir' => self::normalize_path( WP_CONTENT_DIR ),
			'table_prefix'   => $wpdb->prefix,
			'wp_version'     => $wp_version,
			'php_version'    => PHP_VERSION,
			'db_charset'     => $wpdb->charset,
			'db_collate'     => $wpdb->collate,
			'active_theme'   => get_stylesheet(),
			'template_theme' => get_template(),
			'active_plugins' => get_option( 'active_plugins', array() ),
			'options'        => $options,
		);
	}

	/**
	 * Writes a line to the SQL dump or throws.
	 *
	 * @param resource $fp   Stream.
	 * @param string   $data Data.
	 * @throws Exception When writing fails.
	 */
	private static function write_or_fail( $fp, $data ) {
		if ( false === ZBackup_File::write( $fp, $data ) ) {
			throw new Exception( esc_html__( 'Could not write to the backup file (is the disk full?).', 'z-backup' ) );
		}
	}

	/**
	 * Streams the whole database (current table prefix) into an SQL file.
	 *
	 * Table names and prefixed option_name / meta_key values are written with the
	 * SERVMASK_PREFIX_ placeholder (the .wpress convention) so the dump can be imported
	 * into a site that uses any table prefix.
	 *
	 * @param string $sql_file_path Destination file.
	 * @param array  $options       Options.
	 * @return array Statistics.
	 * @throws Exception On I/O failure.
	 */
	public static function export_database( $sql_file_path, $options = array() ) {
		global $wpdb;
		self::boost_environment();
		self::boost_database_session();

		$fp = ZBackup_File::open( $sql_file_path, 'wb' );
		if ( ! $fp ) {
			/* translators: %s: file path. */
			throw new Exception( esc_html( sprintf( __( 'Could not create the temporary SQL file: %s', 'z-backup' ), $sql_file_path ) ) );
		}

		$prefix   = $wpdb->prefix;
		$tables   = $wpdb->get_col( 'SHOW TABLES' );
		$servmask = ( ! isset( $options['servmask_prefix'] ) || ! empty( $options['servmask_prefix'] ) ) && '' !== $prefix;

		$header  = "-- Z Backup " . ZBACKUP_VERSION . " database dump\n";
		$header .= '-- Generated: ' . gmdate( 'Y-m-d H:i:s' ) . " UTC\n";
		$header .= '-- Site URL: ' . get_option( 'siteurl' ) . "\n";
		$header .= '-- Table prefix: ' . $prefix . "\n";
		$header .= "SET NAMES utf8mb4;\n";
		$header .= "SET TIME_ZONE = '+00:00';\n";
		$header .= "SET FOREIGN_KEY_CHECKS = 0;\n";
		$header .= "SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\n\n";

		$total_tables = 0;
		$total_rows   = 0;

		// Row estimate for progress reporting (InnoDB statistics, no table scan).
		$estimated_rows = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT SUM(TABLE_ROWS) FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME LIKE %s', DB_NAME, $wpdb->esc_like( $prefix ) . '%' ) );

		try {
			self::write_or_fail( $fp, $header );

			foreach ( $tables as $table ) {
				if ( 0 !== strpos( $table, $prefix ) ) {
					continue;
				}

				$create_row = $wpdb->get_row( $wpdb->prepare( 'SHOW CREATE TABLE %i', $table ), ARRAY_N );
				if ( empty( $create_row[1] ) || 0 === stripos( $create_row[1], 'CREATE ALGORITHM' ) || false !== stripos( $create_row[1], ' VIEW ' ) ) {
					continue; // Views are skipped.
				}

				++$total_tables;

				$new_table  = $table;
				$create_sql = $create_row[1];
				if ( $servmask ) {
					$new_table = self::SERVMASK_PREFIX . substr( $table, strlen( $prefix ) );
					$pos       = strpos( $create_sql, "`{$table}`" );
					if ( false !== $pos ) {
						$create_sql = substr_replace( $create_sql, "`{$new_table}`", $pos, strlen( "`{$table}`" ) );
					}
				}

				// Columns whose values carry the table prefix: options.option_name, usermeta.meta_key.
				$prefix_col = '';
				if ( $servmask && $prefix . 'options' === $table ) {
					$prefix_col = 'option_name';
				} elseif ( $servmask && $prefix . 'usermeta' === $table ) {
					$prefix_col = 'meta_key';
				}

				self::write_or_fail( $fp, "\n-- Table `{$new_table}`\nDROP TABLE IF EXISTS `{$new_table}`;\n{$create_sql};\n\n" );

				$columns_info = $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ), ARRAY_A );
				$binary_cols  = array();
				$pk_cols      = array();
				$pk_is_int    = false;
				foreach ( $columns_info as $col ) {
					$type = strtolower( $col['Type'] );
					if ( false !== strpos( $type, 'blob' ) || false !== strpos( $type, 'binary' ) || false !== strpos( $type, 'geometry' ) ) {
						$binary_cols[ $col['Field'] ] = true;
					}
					if ( 'PRI' === $col['Key'] ) {
						$pk_cols[] = $col['Field'];
						$pk_is_int = ( false !== strpos( $type, 'int' ) );
					}
				}

				// Stable pagination: keyset on a single integer primary key, otherwise ORDER BY the primary key.
				$keyset_col = ( 1 === count( $pk_cols ) && $pk_is_int ) ? $pk_cols[0] : '';
				$last_key   = null;
				$offset     = 0;
				$batch_size = 300;

				while ( true ) {
					$rows = self::fetch_rows( $table, $pk_cols, $keyset_col, $last_key, $offset, $batch_size );
					if ( empty( $rows ) ) {
						break;
					}
					$offset += $batch_size;
					if ( '' !== $keyset_col ) {
						$last_row = end( $rows );
						$last_key = (string) $last_row[ $keyset_col ];
					}

					foreach ( $rows as $row ) {
						if ( 'option_name' === $prefix_col && in_array( $row['option_name'], self::$ai1wm_excluded_options, true ) ) {
							continue;
						}
						if ( '' !== $prefix_col && isset( $row[ $prefix_col ] ) ) {
							$row[ $prefix_col ] = self::servmask_column_prefix( $row[ $prefix_col ], $prefix );
						}

						$values = array();
						foreach ( $row as $col_name => $val ) {
							if ( null === $val ) {
								$values[] = 'NULL';
							} elseif ( isset( $binary_cols[ $col_name ] ) && '' !== $val ) {
								$values[] = '0x' . bin2hex( $val );
							} else {
								$values[] = "'" . self::sql_escape( $val ) . "'";
							}
						}

						self::write_or_fail( $fp, "INSERT INTO `{$new_table}` VALUES (" . implode( ',', $values ) . ");\n" );
						++$total_rows;
					}

					ZBackup_Progress::update( $total_rows, max( $estimated_rows, $total_rows + 1 ) );

					$is_last_batch = ( count( $rows ) < $batch_size );
					unset( $rows );
					if ( $is_last_batch ) {
						break;
					}
				}
			}

			self::write_or_fail( $fp, "\nSET FOREIGN_KEY_CHECKS = 1;\n-- ZBACKUP_EOF\n" );
		} finally {
			ZBackup_File::close( $fp );
		}

		return array(
			'tables' => $total_tables,
			'rows'   => $total_rows,
			'size'   => (int) filesize( $sql_file_path ),
		);
	}

	/**
	 * Fetches one batch of rows in primary-key order.
	 *
	 * @param string      $table      Table name (from SHOW TABLES).
	 * @param string[]    $pk_cols    Primary key columns.
	 * @param string      $keyset_col Integer PK column for keyset pagination, or ''.
	 * @param string|null $last_key   Last key of the previous batch.
	 * @param int         $offset     Offset (non-keyset pagination).
	 * @param int         $limit      Batch size.
	 * @return array[]
	 */
	private static function fetch_rows( $table, $pk_cols, $keyset_col, $last_key, $offset, $limit ) {
		global $wpdb;

		if ( '' !== $keyset_col && null !== $last_key ) {
			return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE %i > %s ORDER BY %i LIMIT %d', $table, $keyset_col, $last_key, $keyset_col, $limit ), ARRAY_A );
		}
		if ( '' !== $keyset_col ) {
			return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY %i LIMIT %d', $table, $keyset_col, $limit ), ARRAY_A );
		}
		if ( ! empty( $pk_cols ) ) {
			$order = implode( ', ', array_map( array( __CLASS__, 'quote_identifier' ), $pk_cols ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $order is a list of backtick-quoted column names from SHOW COLUMNS.
			return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i ORDER BY {$order} LIMIT %d OFFSET %d", $table, $limit, $offset ), ARRAY_A );
		}
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i LIMIT %d OFFSET %d', $table, $limit, $offset ), ARRAY_A );
	}

	/**
	 * Backtick-quotes an SQL identifier.
	 *
	 * @param string $name Identifier.
	 * @return string
	 */
	public static function quote_identifier( $name ) {
		return '`' . str_replace( '`', '``', $name ) . '`';
	}

	/**
	 * Replaces the table prefix at the start of an option_name / meta_key with SERVMASK_PREFIX_.
	 *
	 * @param string $value  Column value.
	 * @param string $prefix Table prefix.
	 * @return string
	 */
	public static function servmask_column_prefix( $value, $prefix ) {
		$value = (string) $value;
		foreach ( self::$reserved_column_prefixes as $reserved ) {
			if ( 0 === stripos( $value, $reserved ) ) {
				return $value;
			}
		}

		// A one-character prefix (e.g. "w") is too ambiguous, so only core keys are converted.
		if ( strlen( $prefix ) > 1 ) {
			$keys = array( '' );
		} else {
			$keys = array( 'user_roles', 'capabilities', 'user_level', 'dashboard_quick_press_last_post_id', 'user-settings', 'user-settings-time' );
		}
		foreach ( $keys as $key ) {
			if ( 0 === stripos( $value, $prefix . $key ) ) {
				return self::SERVMASK_PREFIX . substr( $value, strlen( $prefix ) );
			}
		}
		return $value;
	}

	/**
	 * Escapes a value for a single-line INSERT statement.
	 *
	 * @param string $str Value.
	 * @return string
	 */
	public static function sql_escape( $str ) {
		return strtr(
			(string) $str,
			array(
				'\\'   => '\\\\',
				"\0"   => '\\0',
				"\n"   => '\\n',
				"\r"   => '\\r',
				"'"    => "\\'",
				'"'    => '\\"',
				"\x1a" => '\\Z',
			)
		);
	}

	/**
	 * Collects the files to back up.
	 *
	 * @param array $options Exclusion options.
	 * @return array[]
	 */
	public static function collect_files( $options = array() ) {
		$wp_content = self::normalize_path( WP_CONTENT_DIR );
		$storage    = self::normalize_path( self::get_storage_dir() );

		$exclude_dirs = array(
			$storage,
			$wp_content . '/ai1wm-backups',
			$wp_content . '/updraft',
			$wp_content . '/cache',
			$wp_content . '/upgrade',
			$wp_content . '/debug.log',
		);

		if ( ! empty( $options['exclude_uploads'] ) ) {
			$upload_dir     = wp_upload_dir();
			$exclude_dirs[] = self::normalize_path( $upload_dir['basedir'] );
		}
		if ( ! empty( $options['exclude_themes'] ) ) {
			$exclude_dirs[] = $wp_content . '/themes';
		}
		if ( ! empty( $options['exclude_plugins'] ) ) {
			$exclude_dirs[] = $wp_content . '/plugins';
		}

		$files    = array();
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $wp_content, RecursiveDirectoryIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::SELF_FIRST
		);

		foreach ( $iterator as $item ) {
			if ( $item->isLink() ) {
				continue;
			}
			$full_path = self::normalize_path( $item->getPathname() );

			$excluded = false;
			foreach ( $exclude_dirs as $ex ) {
				if ( $full_path === $ex || 0 === strpos( $full_path, $ex . '/' ) ) {
					$excluded = true;
					break;
				}
			}
			if ( $excluded ) {
				continue;
			}

			if ( $item->isFile() && $item->isReadable() ) {
				$rel_from_content = ltrim( substr( $full_path, strlen( $wp_content ) ), '/' );
				$files[]          = array(
					'full_path'        => $full_path,
					'rel_wp_content'   => $rel_from_content,
					'rel_project_root' => 'wp-content/' . $rel_from_content,
					'size'             => (int) $item->getSize(),
				);
			}
		}

		// Optionally include WordPress core (everything outside wp-content except wp-config.php and .git).
		if ( ! empty( $options['include_core'] ) ) {
			$abspath    = self::normalize_path( ABSPATH );
			$core_items = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $abspath, RecursiveDirectoryIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::SELF_FIRST
			);
			foreach ( $core_items as $item ) {
				if ( $item->isLink() ) {
					continue;
				}
				$full_path = self::normalize_path( $item->getPathname() );
				if ( 0 === strpos( $full_path, $wp_content ) ) {
					continue;
				}
				if ( self::is_protected_root_file( basename( $full_path ) ) || 0 === strpos( $full_path, $abspath . '/.git' ) ) {
					continue;
				}
				if ( $item->isFile() && $item->isReadable() ) {
					$files[] = array(
						'full_path'        => $full_path,
						'rel_wp_content'   => null,
						'rel_project_root' => ltrim( substr( $full_path, strlen( $abspath ) ), '/' ),
						'size'             => (int) $item->getSize(),
					);
				}
			}
		}

		return $files;
	}

	/**
	 * Creates a backup.
	 *
	 * Formats: 'zip', 'zbak', 'wpress', or 'both' (.zip + .zbak).
	 *
	 * @param array $options Backup options.
	 * @return array
	 * @throws Exception On failure.
	 */
	public static function create_backup( $options = array() ) {
		self::boost_environment();

		$format = isset( $options['format'] ) ? strtolower( (string) $options['format'] ) : 'both';
		if ( ! in_array( $format, self::$formats, true ) ) {
			/* translators: %s: requested backup format. */
			throw new Exception( esc_html( sprintf( __( 'Unsupported backup format: %s', 'z-backup' ), $format ) ) );
		}

		$storage_dir = self::get_storage_dir();
		$domain_slug = preg_replace( '/[^a-zA-Z0-9\-_]/', '-', (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$base_name   = sprintf( 'zbackup-%s-%s-%s', $domain_slug, wp_date( 'Ymd-His' ), self::random_token( 16 ) );

		$tmp_sql      = $storage_dir . '/db-' . $base_name . '.sql.tmp';
		$tmp_manifest = $storage_dir . '/manifest-' . $base_name . '.json.tmp';

		$created_files = array();

		try {
			ZBackup_Progress::phase( 0, 20, __( 'Exporting the database...', 'z-backup' ) );
			$db_stats = self::export_database( $tmp_sql, $options );

			ZBackup_Progress::phase( 20, 22, __( 'Scanning files...', 'z-backup' ) );
			$files = self::collect_files( $options );

			$manifest             = self::build_manifest( $options );
			$manifest['db_stats'] = $db_stats;
			$manifest['files']    = count( $files );

			ZBackup_File::put_contents( $tmp_manifest, wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );

			$make_zip    = in_array( $format, array( 'zip', 'both' ), true );
			$make_stream = in_array( $format, array( 'zbak', 'wpress', 'both' ), true );
			$step        = 78 / ( (int) $make_zip + (int) $make_stream );
			$from        = 22;

			if ( $make_zip ) {
				ZBackup_Progress::phase( $from, $from + $step, __( 'Building the .zip archive...', 'z-backup' ) );
				$zip_filename = $base_name . '.zip';
				self::build_zip_archive( $storage_dir . '/' . $zip_filename, $tmp_sql, $tmp_manifest, $files );
				$created_files[] = $zip_filename;
				$from           += $step;
			}

			if ( $make_stream ) {
				$ext = ( 'wpress' === $format ) ? 'wpress' : 'zbak';
				/* translators: %s: archive extension (zbak or wpress). */
				ZBackup_Progress::phase( $from, $from + $step, sprintf( __( 'Building the .%s archive...', 'z-backup' ), $ext ) );
				$stream_filename = $base_name . '.' . $ext;
				// .wpress stays wp-content only (like All-in-One WP Migration); core files go into .zbak only.
				self::build_stream_archive( $storage_dir . '/' . $stream_filename, $tmp_sql, $manifest, $files, 'zbak' === $ext );
				$created_files[] = $stream_filename;
			}
		} catch ( Throwable $e ) {
			foreach ( $created_files as $name ) {
				wp_delete_file( $storage_dir . '/' . $name );
			}
			throw $e;
		} finally {
			wp_delete_file( $tmp_sql );
			wp_delete_file( $tmp_manifest );
		}

		$results = array();
		foreach ( self::list_backups() as $b ) {
			if ( in_array( $b['filename'], $created_files, true ) ) {
				$results[] = $b;
			}
		}

		return array(
			'success'  => true,
			'backups'  => $results,
			'db_stats' => $db_stats,
			'files'    => count( $files ),
		);
	}

	/**
	 * Builds a .zip archive (database/database.sql + manifest.json + files).
	 *
	 * Files are added in batches of 250, re-opening the archive each time to stay
	 * below open file descriptor limits.
	 *
	 * @param string  $zip_path      Destination.
	 * @param string  $sql_path      SQL dump.
	 * @param string  $manifest_path Manifest.
	 * @param array[] $files         Files.
	 * @throws Exception On failure.
	 */
	public static function build_zip_archive( $zip_path, $sql_path, $manifest_path, $files ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			throw new Exception( esc_html__( 'The PHP ZipArchive extension is not available on this server.', 'z-backup' ) );
		}

		$zip = new ZipArchive();
		if ( true !== $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			/* translators: %s: file path. */
			throw new Exception( esc_html( sprintf( __( 'Could not create the ZIP file: %s', 'z-backup' ), $zip_path ) ) );
		}
		$zip->addFile( $manifest_path, 'manifest.json' );
		$zip->addFile( $sql_path, 'database/database.sql' );
		if ( true !== $zip->close() ) {
			/* translators: %s: file path. */
			throw new Exception( esc_html( sprintf( __( 'Could not write the ZIP file: %s', 'z-backup' ), $zip_path ) ) );
		}

		$total_bytes = max( 1, array_sum( wp_list_pluck( $files, 'size' ) ) );
		$done_bytes  = 0;

		foreach ( array_chunk( $files, 250 ) as $chunk ) {
			$zip = new ZipArchive();
			if ( true !== $zip->open( $zip_path ) ) {
				/* translators: %s: file path. */
				throw new Exception( esc_html( sprintf( __( 'Could not reopen the ZIP file: %s', 'z-backup' ), $zip_path ) ) );
			}
			foreach ( $chunk as $file ) {
				if ( is_readable( $file['full_path'] ) ) {
					$zip->addFile( $file['full_path'], $file['rel_project_root'] );
				}
				$done_bytes += $file['size'];
			}
			if ( true !== $zip->close() ) {
				/* translators: %s: file path. */
				throw new Exception( esc_html( sprintf( __( 'Could not write the ZIP file: %s', 'z-backup' ), $zip_path ) ) );
			}
			ZBackup_Progress::update( $done_bytes, $total_bytes );
		}
	}

	/**
	 * Builds a stream archive (.wpress / .zbak).
	 *
	 * Each entry has a 4377-byte header: name (255), size (14), mtime (12), path (4088), CRC32 (8, left empty).
	 * The archive ends with a v2 EOF block: pack( 'a255a14a4100a8', '', archive size, '', crc32b of the archive ).
	 *
	 * @param string  $archive_path       Destination.
	 * @param string  $sql_path           SQL dump.
	 * @param array   $manifest           Manifest.
	 * @param array[] $files              Files.
	 * @param bool    $include_root_files Include files outside wp-content.
	 * @throws Exception On failure.
	 */
	public static function build_stream_archive( $archive_path, $sql_path, $manifest, $files, $include_root_files = true ) {
		$fp = ZBackup_File::open( $archive_path, 'wb' );
		if ( ! $fp ) {
			/* translators: %s: file path. */
			throw new Exception( esc_html( sprintf( __( 'Could not create the archive file: %s', 'z-backup' ), $archive_path ) ) );
		}

		$pkg_path = self::get_storage_dir() . '/package-' . self::random_token( 16 ) . '.json.tmp';
		ZBackup_File::put_contents( $pkg_path, wp_json_encode( array_merge( $manifest, self::build_ai1wm_package() ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );

		$crc_ctx      = hash_init( 'crc32b' );
		$archive_size = 0;
		$total_bytes  = max( 1, (int) filesize( $sql_path ) + array_sum( wp_list_pluck( $files, 'size' ) ) );

		try {
			$archive_size += self::write_stream_entry( $fp, $pkg_path, 'package.json', '.', $crc_ctx );
			$archive_size += self::write_stream_entry( $fp, $sql_path, 'database.sql', '.', $crc_ctx );
			ZBackup_Progress::update( $archive_size, $total_bytes );

			foreach ( $files as $file ) {
				if ( ! is_readable( $file['full_path'] ) ) {
					continue;
				}
				if ( ! empty( $file['rel_wp_content'] ) ) {
					$rel_path = $file['rel_wp_content'];
				} elseif ( $include_root_files ) {
					$rel_path = self::ROOT_PREFIX . '/' . $file['rel_project_root'];
				} else {
					continue;
				}
				$dir_pref = dirname( $rel_path );
				if ( '' === $dir_pref || '.' === $dir_pref ) {
					$dir_pref = '.';
				}
				$archive_size += self::write_stream_entry( $fp, $file['full_path'], basename( $rel_path ), $dir_pref, $crc_ctx );
				ZBackup_Progress::update( $archive_size, $total_bytes );
			}

			self::write_or_fail( $fp, pack( 'a255a14a4100a8', '', (string) $archive_size, '', hash_final( $crc_ctx ) ) );
		} finally {
			ZBackup_File::close( $fp );
			wp_delete_file( $pkg_path );
		}
	}

	/**
	 * package.json fields read by All-in-One WP Migration on import.
	 *
	 * @return array
	 */
	public static function build_ai1wm_package() {
		global $wpdb, $wp_version, $table_prefix;

		$upload_dir = wp_upload_dir();

		$theme_dirs = array();
		foreach ( (array) search_theme_directories() as $theme_info ) {
			if ( isset( $theme_info['theme_root'] ) ) {
				$root = untrailingslashit( $theme_info['theme_root'] );
				if ( ! in_array( $root, $theme_dirs, true ) ) {
					$theme_dirs[] = $root;
				}
			}
		}

		// All-in-One WP Migration does not list itself or its extensions.
		$plugins = array();
		foreach ( (array) get_option( 'active_plugins', array() ) as $plugin ) {
			if ( 0 !== strpos( $plugin, 'all-in-one-wp-migration' ) ) {
				$plugins[] = $plugin;
			}
		}

		return array(
			'SiteURL'         => site_url(),
			'HomeURL'         => home_url(),
			'InternalSiteURL' => get_option( 'siteurl' ),
			'InternalHomeURL' => get_option( 'home' ),
			'Plugin'          => array( 'Version' => ZBACKUP_VERSION ),
			'WordPress'       => array(
				'Version'    => $wp_version,
				'Absolute'   => ABSPATH,
				'Content'    => WP_CONTENT_DIR,
				'Plugins'    => untrailingslashit( WP_PLUGIN_DIR ),
				'Themes'     => $theme_dirs,
				'Uploads'    => untrailingslashit( $upload_dir['basedir'] ),
				'UploadsURL' => trailingslashit( $upload_dir['baseurl'] ),
			),
			'Database'        => array(
				'Version' => $wpdb->db_server_info(),
				'Charset' => defined( 'DB_CHARSET' ) ? DB_CHARSET : 'undefined',
				'Collate' => defined( 'DB_COLLATE' ) ? DB_COLLATE : 'undefined',
				'Prefix'  => $table_prefix,
			),
			'PHP'             => array(
				'Version' => PHP_VERSION,
				'System'  => PHP_OS,
				'Integer' => PHP_INT_SIZE,
			),
			'Plugins'         => $plugins,
			'Template'        => get_template(),
			'Stylesheet'      => get_stylesheet(),
			'Uploads'         => get_option( 'upload_path' ),
			'UploadsURL'      => get_option( 'upload_url_path' ),
			'Server'          => array(
				// Base64 is the encoding All-in-One WP Migration expects for these two fields.
				'.htaccess'  => base64_encode( ZBackup_File::get_contents( ABSPATH . '.htaccess' ) ),
				'web.config' => base64_encode( ZBackup_File::get_contents( ABSPATH . 'web.config' ) ),
			),
			'Generator'       => 'Z Backup ' . ZBACKUP_VERSION,
		);
	}

	/**
	 * Appends one file to a stream archive.
	 *
	 * Writes exactly the size declared in the header, padding with NUL bytes if the
	 * file shrank while being read, so later entries stay aligned.
	 *
	 * @param resource             $out_fp      Archive stream.
	 * @param string               $source_file Source file.
	 * @param string               $name        Entry name.
	 * @param string               $prefix_dir  Entry directory.
	 * @param resource|HashContext $crc_ctx     CRC32 context.
	 * @return int Bytes written (header + data).
	 */
	private static function write_stream_entry( $out_fp, $source_file, $name, $prefix_dir, $crc_ctx ) {
		clearstatcache( true, $source_file );
		$size  = (int) filesize( $source_file );
		$mtime = (int) filemtime( $source_file );

		self::write_and_hash( $out_fp, pack( 'a255a14a12a4088a8', substr( $name, 0, 255 ), (string) $size, (string) $mtime, substr( $prefix_dir, 0, 4088 ), '' ), $crc_ctx );

		$remaining = $size;
		$in_fp     = ZBackup_File::open( $source_file, 'rb' );
		if ( $in_fp ) {
			while ( $remaining > 0 && ! ZBackup_File::eof( $in_fp ) ) {
				$buffer = ZBackup_File::read( $in_fp, min( self::CHUNK_SIZE, $remaining ) );
				if ( false === $buffer || '' === $buffer ) {
					break;
				}
				self::write_and_hash( $out_fp, $buffer, $crc_ctx );
				$remaining -= strlen( $buffer );
			}
			ZBackup_File::close( $in_fp );
		}
		while ( $remaining > 0 ) {
			$pad = str_repeat( "\0", min( self::CHUNK_SIZE, $remaining ) );
			self::write_and_hash( $out_fp, $pad, $crc_ctx );
			$remaining -= strlen( $pad );
		}

		return self::HEADER_SIZE + $size;
	}

	/**
	 * Writes to the archive and updates the CRC32.
	 *
	 * @param resource             $out_fp  Stream.
	 * @param string               $data    Data.
	 * @param resource|HashContext $crc_ctx CRC32 context.
	 */
	private static function write_and_hash( $out_fp, $data, $crc_ctx ) {
		self::write_or_fail( $out_fp, $data );
		hash_update( $crc_ctx, $data );
	}

	/**
	 * Restores a .zip, .zbak or .wpress backup.
	 *
	 * @param string $archive_path Archive.
	 * @param array  $options      Options: keep_admin_credentials (bool), keep_admin_login (string).
	 * @return array
	 * @throws Exception On failure.
	 */
	public static function restore_backup( $archive_path, $options = array() ) {
		global $wpdb;
		self::boost_environment();

		if ( ! is_file( $archive_path ) || ! is_readable( $archive_path ) ) {
			/* translators: %s: file path. */
			throw new Exception( esc_html( sprintf( __( 'The backup file does not exist or cannot be read: %s', 'z-backup' ), $archive_path ) ) );
		}

		$ext = strtolower( pathinfo( $archive_path, PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, self::$extensions, true ) ) {
			/* translators: %s: file extension. */
			throw new Exception( esc_html( sprintf( __( 'Unsupported file type: .%s', 'z-backup' ), $ext ) ) );
		}

		$work_dir = self::get_storage_dir() . '/restore-tmp-' . self::random_token( 20 );
		wp_mkdir_p( $work_dir );

		// Values of the destination site, captured before the database is replaced.
		$target_siteurl = get_option( 'siteurl' );
		$target_home    = get_option( 'home' );
		$target_abspath = self::normalize_path( ABSPATH );
		$target_prefix  = $wpdb->prefix;

		// Account whose password (and login session) is kept: explicit login (CLI) > current user > "admin".
		$keep_user     = false;
		$keep_sessions = array();
		if ( ! empty( $options['keep_admin_credentials'] ) ) {
			if ( ! empty( $options['keep_admin_login'] ) ) {
				$keep_user = get_user_by( 'login', $options['keep_admin_login'] );
			} elseif ( is_user_logged_in() ) {
				$keep_user = wp_get_current_user();
			} else {
				$keep_user = get_user_by( 'login', 'admin' );
			}
			if ( $keep_user && $keep_user->exists() ) {
				$keep_sessions = get_user_meta( $keep_user->ID, 'session_tokens', true );
			} else {
				$keep_user = false;
			}
		}

		$manifest    = array();
		$db_imported = array(
			'statements' => 0,
			'replaced'   => 0,
			'failed'     => 0,
			'errors'     => array(),
		);

		try {
			ZBackup_Progress::phase( 0, 50, __( 'Extracting files...', 'z-backup' ) );
			if ( 'zip' === $ext ) {
				$extracted = self::extract_zip_archive( $archive_path, $work_dir );
			} else {
				$extracted = self::extract_stream_archive( $archive_path, $work_dir );
			}

			$manifest = $extracted['manifest'];
			$sql_file = $extracted['sql_file'];

			if ( '' !== $sql_file && is_file( $sql_file ) ) {
				$source_prefix = '';
				if ( ! empty( $manifest['table_prefix'] ) ) {
					$source_prefix = $manifest['table_prefix'];
				} elseif ( ! empty( $manifest['Database']['Prefix'] ) ) {
					$source_prefix = $manifest['Database']['Prefix'];
				}

				$db_imported = self::import_database( $sql_file, $source_prefix, $target_prefix, $manifest, $target_siteurl, $target_home, $target_abspath );
			}

			ZBackup_Progress::phase( 98, 99, __( 'Finishing...', 'z-backup' ) );

			// Drop the old object cache (alloptions) before touching options.
			wp_cache_flush();

			self::restore_theme( $manifest );
			self::restore_active_plugins( $manifest );

		if ( $keep_user ) {
			self::restore_admin_user( $keep_user, $keep_sessions, $target_prefix );
		}

		wp_cache_flush();
		flush_rewrite_rules( false );
		} finally {
			self::cleanup_dir( $work_dir );
		}

		return array(
			'success'        => true,
			'format'         => $ext,
			'files_restored' => $extracted['files'],
			'db_statements'  => $db_imported['statements'],
			'db_failed'      => $db_imported['failed'],
			'db_errors'      => $db_imported['errors'],
			'replaced_rows'  => $db_imported['replaced'],
			'source_siteurl' => isset( $manifest['siteurl'] ) ? $manifest['siteurl'] : ( isset( $manifest['SiteURL'] ) ? $manifest['SiteURL'] : '' ),
			'target_siteurl' => $target_siteurl,
		);
	}

	/**
	 * Restores (or creates) the preserved administrator account and its active login sessions.
	 *
	 * @param WP_User $keep_user     User captured before restore.
	 * @param mixed   $keep_sessions Session tokens meta value.
	 * @param string  $target_prefix Table prefix.
	 */
	private static function restore_admin_user( $keep_user, $keep_sessions, $target_prefix ) {
		global $wpdb;
		if ( ! $keep_user || empty( $keep_user->user_login ) ) {
			return;
		}

		$restored_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT ID FROM %i WHERE user_login = %s LIMIT 1', $wpdb->users, $keep_user->user_login ) );
		if ( $restored_id ) {
			$wpdb->update(
				$wpdb->users,
				array(
					'user_pass'   => $keep_user->user_pass,
					'user_status' => 0,
				),
				array( 'ID' => $restored_id )
			);
		} else {
			$wpdb->insert(
				$wpdb->users,
				array(
					'user_login'          => $keep_user->user_login,
					'user_pass'           => $keep_user->user_pass,
					'user_nicename'       => $keep_user->user_nicename ? $keep_user->user_nicename : sanitize_title( $keep_user->user_login ),
					'user_email'          => $keep_user->user_email ? $keep_user->user_email : 'admin@localhost.local',
					'user_url'            => (string) $keep_user->user_url,
					'user_registered'     => $keep_user->user_registered ? $keep_user->user_registered : gmdate( 'Y-m-d H:i:s' ),
					'user_activation_key' => '',
					'user_status'         => 0,
					'display_name'        => $keep_user->display_name ? $keep_user->display_name : $keep_user->user_login,
				)
			);
			$restored_id = (int) $wpdb->insert_id;
		}

		if ( $restored_id > 0 ) {
			clean_user_cache( $restored_id );
			update_user_meta( $restored_id, $target_prefix . 'capabilities', array( 'administrator' => true ) );
			update_user_meta( $restored_id, $target_prefix . 'user_level', 10 );
			if ( ! empty( $keep_sessions ) && is_array( $keep_sessions ) ) {
				update_user_meta( $restored_id, 'session_tokens', $keep_sessions );
			}
		}
	}

	/**
	 * Activates the theme recorded in the backup, falling back to an installed theme.
	 *
	 * @param array $manifest Manifest.
	 */
	private static function restore_theme( $manifest ) {
		$template   = ! empty( $manifest['Template'] ) ? $manifest['Template'] : ( ! empty( $manifest['template_theme'] ) ? $manifest['template_theme'] : self::get_raw_option( 'template' ) );
		$stylesheet = ! empty( $manifest['Stylesheet'] ) ? $manifest['Stylesheet'] : ( ! empty( $manifest['active_theme'] ) ? $manifest['active_theme'] : self::get_raw_option( 'stylesheet' ) );

		$themes_dir = WP_CONTENT_DIR . '/themes';
		if ( '' === (string) $template || ! is_dir( $themes_dir . '/' . $template ) ) {
			$fallback = WP_Theme::get_core_default_theme();
			if ( ! $fallback ) {
				$installed = wp_get_themes();
				$fallback  = $installed ? reset( $installed ) : false;
			}
			if ( $fallback ) {
				$template   = $fallback->get_template();
				$stylesheet = $fallback->get_stylesheet();
			}
		}
		if ( '' === (string) $stylesheet || ! is_dir( $themes_dir . '/' . $stylesheet ) ) {
			$stylesheet = $template;
		}

		if ( '' !== (string) $template ) {
			self::upsert_option( 'template', $template );
			self::upsert_option( 'stylesheet', $stylesheet );
		}
	}

	/**
	 * Re-activates the plugins recorded in the backup (only those that exist) plus Z Backup itself.
	 *
	 * @param array $manifest Manifest.
	 */
	private static function restore_active_plugins( $manifest ) {
		$active = maybe_unserialize( self::get_raw_option( 'active_plugins' ) );
		$active = is_array( $active ) ? $active : array();

		foreach ( array( 'Plugins', 'active_plugins' ) as $key ) {
			if ( ! empty( $manifest[ $key ] ) && is_array( $manifest[ $key ] ) ) {
				$active = array_merge( $active, $manifest[ $key ] );
			}
		}
		$active[] = plugin_basename( ZBACKUP_FILE );

		$valid = array();
		foreach ( array_unique( $active ) as $plugin ) {
			if ( ! is_string( $plugin ) || 0 !== validate_file( $plugin ) ) {
				continue;
			}
			$plugin_file = WP_PLUGIN_DIR . '/' . $plugin;
			if ( is_file( $plugin_file ) && self::is_plugin_compatible_with_env( $plugin_file ) ) {
				$valid[] = $plugin;
			}
		}
		sort( $valid );
		self::upsert_option( 'active_plugins', serialize( $valid ) );
	}

	/**
	 * Checks whether a plugin (and its main files) requires ionCube or SourceGuardian when the PHP extension is absent.
	 *
	 * @param string $plugin_file Absolute path to the main plugin file.
	 * @return bool
	 */
	private static function is_plugin_compatible_with_env( $plugin_file ) {
		$has_ioncube        = extension_loaded( 'ionCube Loader' );
		$has_sourceguardian = extension_loaded( 'SourceGuardian' );
		if ( $has_ioncube && $has_sourceguardian ) {
			return true;
		}

		$files_to_check = array( $plugin_file );
		$plugin_dir     = dirname( $plugin_file );
		if ( is_dir( $plugin_dir ) && self::normalize_path( $plugin_dir ) !== self::normalize_path( WP_PLUGIN_DIR ) ) {
			foreach ( (array) glob( $plugin_dir . '/*.php' ) as $f ) {
				$files_to_check[] = $f;
			}
		}

		foreach ( array_unique( $files_to_check ) as $file ) {
			$fp = ZBackup_File::open( $file, 'rb' );
			if ( ! $fp ) {
				continue;
			}
			$head = (string) ZBackup_File::read( $fp, 2048 );
			ZBackup_File::close( $fp );

			if ( ! $has_ioncube && ( false !== strpos( $head, 'ionCube Loader' ) || false !== strpos( $head, 'ioncube_loader_' ) ) ) {
				return false;
			}
			if ( ! $has_sourceguardian && false !== strpos( $head, 'sg_load(' ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Reads an option straight from the database (bypasses the object cache).
	 *
	 * @param string $name Option name.
	 * @return string
	 */
	private static function get_raw_option( $name ) {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $wpdb->options, $name ) );
	}

	/**
	 * Inserts or updates an option directly in the database (independent of the object cache).
	 *
	 * @param string $name     Option name.
	 * @param string $value    Raw (already serialized) value.
	 * @param string $autoload Autoload flag.
	 */
	public static function upsert_option( $name, $value, $autoload = 'yes' ) {
		global $wpdb;
		$option_id = $wpdb->get_var( $wpdb->prepare( 'SELECT option_id FROM %i WHERE option_name = %s LIMIT 1', $wpdb->options, $name ) );
		if ( $option_id ) {
			$wpdb->update( $wpdb->options, array( 'option_value' => $value ), array( 'option_id' => $option_id ) );
		} else {
			$wpdb->insert(
				$wpdb->options,
				array(
					'option_name'  => $name,
					'option_value' => $value,
					'autoload'     => $autoload,
				)
			);
		}
	}

	/**
	 * Destination for an archive entry, or '' when the entry must be skipped.
	 * Uses case-insensitive comparison so Windows/macOS filesystems cannot be bypassed.
	 *
	 * @param string $dest_path Absolute destination path.
	 * @return bool
	 */
	private static function is_protected_destination( $dest_path ) {
		$dest = strtolower( self::normalize_path( $dest_path ) );
		foreach ( array( self::get_storage_dir(), ZBACKUP_DIR, WP_CONTENT_DIR . '/ai1wm-backups' ) as $protected ) {
			$protected = strtolower( self::normalize_path( $protected ) );
			if ( $dest === $protected || 0 === strpos( $dest, $protected . '/' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a root filename is a server/environment config file that must not be overwritten.
	 *
	 * @param string $filename Basename of the file.
	 * @return bool
	 */
	private static function is_protected_root_file( $filename ) {
		return in_array(
			strtolower( (string) $filename ),
			array( 'wp-config.php', '.htaccess', '.user.ini', 'php.ini', 'web.config' ),
			true
		);
	}

	/**
	 * Whether a relative archive path is safe (no traversal segments, not absolute).
	 *
	 * @param string $path Relative path.
	 * @return bool
	 */
	private static function is_safe_relative_path( $path ) {
		$path = str_replace( '\\', '/', $path );
		return '' !== $path && ! preg_match( '#(^|/)\.\.(/|$)#', $path ) && '/' !== $path[0] && ! preg_match( '#^[a-zA-Z]:#', $path ) && false === strpos( $path, "\0" );
	}

	/**
	 * Extracts a .zip backup into place and returns its manifest and SQL dump.
	 *
	 * @param string $zip_path Archive.
	 * @param string $work_dir Temporary directory.
	 * @return array
	 * @throws Exception On failure.
	 */
	private static function extract_zip_archive( $zip_path, $work_dir ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			throw new Exception( esc_html__( 'The PHP ZipArchive extension is not available on this server.', 'z-backup' ) );
		}

		$zip = new ZipArchive();
		if ( true !== $zip->open( $zip_path ) ) {
			/* translators: %s: file path. */
			throw new Exception( esc_html( sprintf( __( 'Could not open the ZIP file: %s', 'z-backup' ), $zip_path ) ) );
		}

		$manifest       = array();
		$sql_file       = '';
		$restored_files = 0;
		$abspath        = self::normalize_path( ABSPATH );
		$wp_content     = self::normalize_path( WP_CONTENT_DIR );
		$num_files      = (int) $zip->numFiles; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive property.

		for ( $i = 0; $i < $num_files; $i++ ) {
			ZBackup_Progress::update( $i, $num_files );
			$raw_name   = (string) $zip->getNameIndex( $i );
			$entry_name = self::normalize_path( $raw_name );

			if ( '/' === substr( $raw_name, -1 ) || ! self::is_safe_relative_path( $entry_name ) ) {
				continue;
			}

			if ( 'manifest.json' === $entry_name || 'package.json' === $entry_name ) {
				$decoded = json_decode( (string) $zip->getFromIndex( $i ), true );
				if ( is_array( $decoded ) ) {
					$manifest = array_merge( $manifest, $decoded );
				}
				continue;
			}

			if ( 'database/database.sql' === $entry_name || 'database.sql' === $entry_name ) {
				$sql_file = $work_dir . '/database.sql';
				self::extract_zip_entry( $zip, $raw_name, $sql_file );
				continue;
			}

			if ( 'wp-config.php' === strtolower( basename( $entry_name ) ) ) {
				continue;
			}

			if ( 0 === strpos( $entry_name, 'wp-content/' ) ) {
				$dest_path = $wp_content . '/' . substr( $entry_name, strlen( 'wp-content/' ) );
			} else {
				if ( false === strpos( $entry_name, '/' ) && self::is_protected_root_file( $entry_name ) ) {
					continue;
				}
				$dest_path = $abspath . '/' . $entry_name;
			}

			if ( self::is_protected_destination( $dest_path ) ) {
				continue;
			}

			wp_mkdir_p( dirname( $dest_path ) );
			if ( self::extract_zip_entry( $zip, $raw_name, $dest_path ) ) {
				++$restored_files;
			}
		}

		$zip->close();

		return array(
			'manifest' => $manifest,
			'sql_file' => $sql_file,
			'files'    => $restored_files,
		);
	}

	/**
	 * Streams one ZIP entry to disk.
	 *
	 * @param ZipArchive $zip        Archive.
	 * @param string     $entry_name Entry name.
	 * @param string     $dest_path  Destination.
	 * @return bool
	 */
	private static function extract_zip_entry( $zip, $entry_name, $dest_path ) {
		$in = $zip->getStream( $entry_name );
		if ( ! $in ) {
			return false;
		}
		$out = ZBackup_File::open( $dest_path, 'wb' );
		if ( ! $out ) {
			ZBackup_File::close( $in );
			return false;
		}
		try {
			ZBackup_File::copy_stream( $in, $out, null, self::CHUNK_SIZE );
		} finally {
			ZBackup_File::close( $in );
			ZBackup_File::close( $out );
		}
		return true;
	}

	/**
	 * Reads a NUL-terminated header field.
	 *
	 * @param string $raw Raw bytes.
	 * @return string
	 */
	private static function read_field( $raw ) {
		$pos = strpos( $raw, "\0" );
		if ( false !== $pos ) {
			$raw = substr( $raw, 0, $pos );
		}
		return trim( $raw );
	}

	/**
	 * Extracts a .wpress / .zbak archive into place.
	 *
	 * @param string $archive_path Archive.
	 * @param string $work_dir     Temporary directory.
	 * @return array
	 * @throws Exception On failure.
	 */
	private static function extract_stream_archive( $archive_path, $work_dir ) {
		$fp = ZBackup_File::open( $archive_path, 'rb' );
		if ( ! $fp ) {
			/* translators: %s: file path. */
			throw new Exception( esc_html( sprintf( __( 'Could not open the archive file: %s', 'z-backup' ), $archive_path ) ) );
		}

		$manifest       = array();
		$sql_file       = '';
		$restored_files = 0;
		$abspath        = self::normalize_path( ABSPATH );
		$wp_content     = self::normalize_path( WP_CONTENT_DIR );
		$archive_size   = max( 1, (int) filesize( $archive_path ) );
		$position       = 0;

		try {
			while ( ! ZBackup_File::eof( $fp ) ) {
				$header = ZBackup_File::read( $fp, self::HEADER_SIZE );
				if ( false === $header || strlen( $header ) < self::HEADER_SIZE ) {
					break;
				}

				$name   = self::read_field( substr( $header, 0, 255 ) );
				$size   = (int) self::read_field( substr( $header, 255, 14 ) );
				$mtime  = (int) self::read_field( substr( $header, 269, 12 ) );
				$prefix = self::normalize_path( self::read_field( substr( $header, 281, 4088 ) ) );

				$entry_start = $position;
				$position   += self::HEADER_SIZE + $size;
				ZBackup_Progress::update( $entry_start + self::HEADER_SIZE, $archive_size );

				// EOF block (v1 or v2) has an empty name.
				if ( '' === $name ) {
					break;
				}
				if ( '' === $prefix ) {
					$prefix = '.';
				}

				if ( ! self::is_safe_relative_path( $name ) || false !== strpos( $name, '/' ) || false !== strpos( $name, '\\' ) || ( '.' !== $prefix && ! self::is_safe_relative_path( $prefix ) ) ) {
					ZBackup_File::skip( $fp, $size );
					ZBackup_Progress::update( $position, $archive_size );
					continue;
				}

				if ( 'wp-config.php' === strtolower( $name ) ) {
					ZBackup_File::skip( $fp, $size );
					ZBackup_Progress::update( $position, $archive_size );
					continue;
				}

				if ( '.' === $prefix && ( 'package.json' === $name || 'manifest.json' === $name ) ) {
					$decoded = json_decode( $size > 0 ? (string) ZBackup_File::read( $fp, $size ) : '', true );
					if ( is_array( $decoded ) ) {
						$manifest = array_merge( $manifest, $decoded );
					}
					ZBackup_Progress::update( $position, $archive_size );
					continue;
				}

				if ( '.' === $prefix && 'database.sql' === $name ) {
					$sql_file = $work_dir . '/database.sql';
					self::extract_stream_entry( $fp, $size, $sql_file, $entry_start + self::HEADER_SIZE, $archive_size );
					ZBackup_Progress::update( $position, $archive_size );
					continue;
				}

				// Files of the WordPress root: ROOT_PREFIX in current .zbak files, bare wp-admin / wp-includes in older ones.
				$root_rel = null;
				if ( self::ROOT_PREFIX === $prefix ) {
					$root_rel = '';
				} elseif ( 0 === strpos( $prefix, self::ROOT_PREFIX . '/' ) ) {
					$root_rel = substr( $prefix, strlen( self::ROOT_PREFIX ) + 1 );
				} elseif ( preg_match( '#^wp-(admin|includes)(/|$)#', $prefix ) ) {
					$root_rel = $prefix;
				}

				if ( null !== $root_rel ) {
					if ( '' === $root_rel && self::is_protected_root_file( $name ) ) {
						ZBackup_File::skip( $fp, $size );
						ZBackup_Progress::update( $position, $archive_size );
						continue;
					}
					$dest_path = $abspath . '/' . ( '' === $root_rel ? '' : $root_rel . '/' ) . $name;
				} elseif ( '.' === $prefix ) {
					$dest_path = $wp_content . '/' . $name;
				} elseif ( 0 === strpos( $prefix, 'wp-content/' ) ) {
					$dest_path = $wp_content . '/' . substr( $prefix, strlen( 'wp-content/' ) ) . '/' . $name;
				} else {
					$dest_path = $wp_content . '/' . $prefix . '/' . $name;
				}

				if ( self::is_protected_destination( $dest_path ) ) {
					ZBackup_File::skip( $fp, $size );
					ZBackup_Progress::update( $position, $archive_size );
					continue;
				}

				wp_mkdir_p( dirname( $dest_path ) );
				if ( self::extract_stream_entry( $fp, $size, $dest_path, $entry_start + self::HEADER_SIZE, $archive_size ) ) {
					if ( $mtime > 0 ) {
						ZBackup_File::touch( $dest_path, $mtime );
					}
					++$restored_files;
				}
				ZBackup_Progress::update( $position, $archive_size );
			}
		} finally {
			ZBackup_File::close( $fp );
		}

		return array(
			'manifest' => $manifest,
			'sql_file' => $sql_file,
			'files'    => $restored_files,
		);
	}

	/**
	 * Copies exactly $size bytes from the archive to a file, updating progress after each chunk.
	 *
	 * @param resource $in_fp        Archive stream.
	 * @param int      $size         Bytes.
	 * @param string   $dest_path    Destination.
	 * @param int      $base_offset  Byte offset in archive at the start of this entry's payload.
	 * @param int      $archive_size Total archive size in bytes.
	 * @return bool
	 */
	private static function extract_stream_entry( $in_fp, $size, $dest_path, $base_offset = 0, $archive_size = 0 ) {
		$out_fp = ZBackup_File::open( $dest_path, 'wb' );
		if ( ! $out_fp ) {
			ZBackup_File::skip( $in_fp, $size );
			return false;
		}
		$on_chunk = null;
		if ( $archive_size > 0 && $size > self::CHUNK_SIZE ) {
			$on_chunk = function ( $copied ) use ( $base_offset, $archive_size ) {
				ZBackup_Progress::update( $base_offset + $copied, $archive_size );
			};
		}
		try {
			$copied = ZBackup_File::copy_stream( $in_fp, $out_fp, $size, self::CHUNK_SIZE, $on_chunk );
		} finally {
			ZBackup_File::close( $out_fp );
		}
		return $copied === $size;
	}

	/**
	 * Tracks whether an SQL line leaves us inside a quoted string.
	 *
	 * @param string $line     Line.
	 * @param string $in_quote Current quote character or ''.
	 * @param bool   $escaped  Whether the previous character was a backslash.
	 */
	private static function update_sql_quote_state( $line, &$in_quote, &$escaped ) {
		$len = strlen( $line );
		for ( $i = 0; $i < $len; $i++ ) {
			$ch = $line[ $i ];
			if ( $escaped ) {
				$escaped = false;
				continue;
			}
			if ( '\\' === $ch ) {
				if ( '' !== $in_quote ) {
					$escaped = true;
				}
				continue;
			}
			if ( '' === $in_quote ) {
				if ( "'" === $ch || '"' === $ch ) {
					$in_quote = $ch;
				}
			} elseif ( $ch === $in_quote ) {
				$in_quote = '';
			}
		}
	}

	/**
	 * Imports an SQL dump: streaming statement parser, table prefix conversion, then
	 * serialization-safe search & replace of URLs and paths.
	 *
	 * @param string $sql_file       SQL file.
	 * @param string $source_prefix  Prefix of the source site.
	 * @param string $target_prefix  Prefix of this site.
	 * @param array  $manifest       Manifest.
	 * @param string $target_siteurl Site URL of this site.
	 * @param string $target_home    Home URL of this site.
	 * @param string $target_abspath ABSPATH of this site (normalized).
	 * @return array
	 * @throws Exception When the import fails.
	 */
	public static function import_database( $sql_file, $source_prefix, $target_prefix, $manifest, $target_siteurl, $target_home, $target_abspath ) {
		global $wpdb;
		self::boost_environment();
		self::boost_database_session();

		$fp = ZBackup_File::open( $sql_file, 'rb' );
		if ( ! $fp ) {
			throw new Exception( esc_html__( 'Could not open the SQL file for restore.', 'z-backup' ) );
		}

		// Preserve DB-stored auth/nonce salts if present so active admin sessions are not invalidated mid-restore.
		$preserved_salts = array();
		$salt_keys       = array( 'auth_key', 'auth_salt', 'logged_in_key', 'logged_in_salt', 'nonce_key', 'nonce_salt', 'secure_auth_key', 'secure_auth_salt' );
		foreach ( $salt_keys as $salt_key ) {
			$val = self::get_raw_option( $salt_key );
			if ( '' !== $val ) {
				$preserved_salts[ $salt_key ] = $val;
			}
		}

		// No prefix in the manifest: detect it from the first CREATE TABLE ...options statement.
		if ( empty( $source_prefix ) || self::SERVMASK_PREFIX === $source_prefix ) {
			while ( false !== ( $line = ZBackup_File::gets( $fp ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
				if ( preg_match( '/^CREATE TABLE\s+(?:IF NOT EXISTS\s+)?`?([a-zA-Z0-9_]+)options`?/i', trim( $line ), $m ) ) {
					if ( self::SERVMASK_PREFIX !== $m[1] ) {
						$source_prefix = $m[1];
					}
					break;
				}
			}
			ZBackup_File::rewind( $fp );
		}

		// Collect errors instead of letting wpdb print HTML into the (JSON) response.
		$prev_suppress = $wpdb->suppress_errors( true );

		$wpdb->query( 'SET NAMES utf8mb4' );
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 0' );
		$wpdb->query( "SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO'" );

		$statements    = 0;
		$failed        = 0;
		$errors        = array();
		$fatal_error   = '';
		$used_servmask = false;
		$buffer        = '';
		$in_quote      = '';
		$escaped       = false;
		$sql_size      = max( 1, (int) filesize( $sql_file ) );
		$bytes_read    = 0;

		ZBackup_Progress::phase( 50, 90, __( 'Restoring the database...', 'z-backup' ) );

		while ( false !== ( $line = ZBackup_File::gets( $fp ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			$bytes_read += strlen( $line );
			ZBackup_Progress::update( $bytes_read, $sql_size );

			if ( '' === $in_quote ) {
				$trimmed = trim( $line );
				if ( '' === $trimmed || 0 === strpos( $trimmed, '--' ) || 0 === strpos( $trimmed, '/*' ) || 0 === strpos( $trimmed, '#' ) ) {
					continue;
				}
			}

			$buffer .= $line;
			self::update_sql_quote_state( $line, $in_quote, $escaped );

			if ( '' !== $in_quote || ';' !== substr( rtrim( $line ), -1 ) ) {
				continue;
			}

			$query   = trim( $buffer );
			$buffer  = '';
			$escaped = false;

			if ( false !== strpos( $query, self::SERVMASK_PREFIX ) ) {
				$query         = str_replace( self::SERVMASK_PREFIX, $target_prefix, $query );
				$used_servmask = true;
			} elseif ( ! empty( $source_prefix ) && $source_prefix !== $target_prefix ) {
				$query = preg_replace(
					'/^(DROP TABLE IF EXISTS|CREATE TABLE(?:\s+IF NOT EXISTS)?|INSERT INTO|REPLACE INTO|ALTER TABLE|LOCK TABLES)\s+`' . preg_quote( $source_prefix, '/' ) . '([a-zA-Z0-9_]+)`/i',
					'$1 `' . $target_prefix . '$2`',
					$query
				);
			}

			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Statements come from the backup's own database dump.
			$result = $wpdb->query( $query );

			// Reconnect automatically if a huge query caused MySQL to drop the connection.
			if ( false === $result && method_exists( $wpdb, 'check_connection' ) && ( false !== stripos( $wpdb->last_error, 'gone away' ) || false !== stripos( $wpdb->last_error, 'lost connection' ) ) ) {
				if ( $wpdb->check_connection( false ) ) {
					self::boost_database_session();
					$wpdb->query( 'SET NAMES utf8mb4' );
					$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 0' );
					$wpdb->query( "SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO'" );
					// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
					$result = $wpdb->query( $query );
				}
			}

			// MySQL 8 collations (utf8mb4_0900_*) or server-specific table options may fail on MariaDB / older MySQL: normalize and retry.
			if ( false === $result ) {
				$fixed = preg_replace( '/utf8mb4_0900_\w+/i', 'utf8mb4_unicode_520_ci', $query );
				$fixed = preg_replace( '/utf8_0900_\w+/i', 'utf8_unicode_520_ci', $fixed );
				if ( preg_match( '/^CREATE TABLE/i', $fixed ) ) {
					$fixed = preg_replace( '/\bROW_FORMAT\s*=\s*\w+/i', '', $fixed );
					$fixed = preg_replace( '/\b(?:DATA|INDEX)\s+DIRECTORY\s*=\s*\'[^\']*\'/i', '', $fixed );
					$fixed = preg_replace( '/\bTABLESPACE\s*=?\s*`?[^`\s;]+`?/i', '', $fixed );
					$fixed = preg_replace( '/\bENCRYPTION\s*=\s*\'[^\']*\'/i', '', $fixed );
				}
				if ( $fixed !== $query ) {
					// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Same dump statement with incompatible clauses normalized.
					$result = $wpdb->query( $fixed );
				}
			}

			++$statements;

			if ( false === $result ) {
				++$failed;
				$snippet = $wpdb->last_error . ' - ' . substr( preg_replace( '/\s+/', ' ', $query ), 0, 160 );
				if ( count( $errors ) < 10 ) {
					$errors[] = $snippet;
				}
				// A table that cannot be created loses all its data: stop instead of reporting success.
				if ( preg_match( '/^(CREATE TABLE|DROP TABLE)/i', $query ) ) {
					$fatal_error = $snippet;
					break;
				}
			}
		}

		ZBackup_File::close( $fp );
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 1' );
		$wpdb->suppress_errors( $prev_suppress );

		foreach ( $preserved_salts as $salt_key => $salt_val ) {
			self::upsert_option( $salt_key, $salt_val );
		}

		if ( '' !== $fatal_error ) {
			/* translators: 1: number of statements executed, 2: MySQL error. */
			throw new Exception( esc_html( sprintf( __( 'Database restore failed after %1$d statements. MySQL error: %2$s', 'z-backup' ), $statements, $fatal_error ) ) );
		}
		if ( $failed > 0 && $failed >= max( 50, (int) ( $statements * 0.05 ) ) ) {
			/* translators: 1: failed statements, 2: total statements, 3: sample errors. */
			throw new Exception( esc_html( sprintf( __( 'Database restore failed: %1$d of %2$d SQL statements returned an error. Examples: %3$s', 'z-backup' ), $failed, $statements, implode( ' | ', array_slice( $errors, 0, 3 ) ) ) ) );
		}

		// Old URLs and paths for the serialization-safe search & replace.
		$old_siteurl = ! empty( $manifest['siteurl'] ) ? $manifest['siteurl'] : ( ! empty( $manifest['SiteURL'] ) ? $manifest['SiteURL'] : '' );
		$old_home    = ! empty( $manifest['home'] ) ? $manifest['home'] : ( ! empty( $manifest['HomeURL'] ) ? $manifest['HomeURL'] : '' );
		$old_abspath = '';
		if ( ! empty( $manifest['abspath'] ) ) {
			$old_abspath = self::normalize_path( $manifest['abspath'] );
		} elseif ( ! empty( $manifest['WordPress']['Absolute'] ) ) {
			$old_abspath = self::normalize_path( $manifest['WordPress']['Absolute'] );
		}
		$old_content = '';
		if ( ! empty( $manifest['wp_content_dir'] ) ) {
			$old_content = self::normalize_path( $manifest['wp_content_dir'] );
		} elseif ( ! empty( $manifest['WordPress']['Content'] ) ) {
			$old_content = self::normalize_path( $manifest['WordPress']['Content'] );
		}

		// SQL from a source without a manifest: read the URLs from the freshly imported options table.
		if ( empty( $old_siteurl ) ) {
			$old_siteurl = self::get_raw_option( 'siteurl' );
		}
		if ( empty( $old_home ) ) {
			$old_home = self::get_raw_option( 'home' );
		}

		$replace_pairs  = array();
		$target_content = self::normalize_path( WP_CONTENT_DIR );

		foreach ( array( array( $old_siteurl, $target_siteurl ), array( $old_home, $target_home ) ) as $pair ) {
			$old_url = untrailingslashit( (string) $pair[0] );
			$new_url = untrailingslashit( (string) $pair[1] );
			if ( '' !== $old_url && $old_url !== $new_url ) {
				$replace_pairs[ $old_url ] = $new_url;
				self::add_host_replace_pairs( $replace_pairs, $old_url, $new_url );
			}
		}
		foreach ( array( array( $old_content, $target_content ), array( $old_abspath, $target_abspath ) ) as $pair ) {
			if ( '' !== $pair[0] && $pair[0] !== $pair[1] ) {
				$replace_pairs[ $pair[0] ]                           = $pair[1];
				$replace_pairs[ str_replace( '/', '\\', $pair[0] ) ] = str_replace( '/', '\\', $pair[1] );
			}
		}

		ZBackup_Progress::phase( 90, 98, __( 'Updating URLs and paths...', 'z-backup' ) );
		$replaced = empty( $replace_pairs ) ? 0 : self::search_replace_database( $replace_pairs, $target_prefix );

		self::upsert_option( 'siteurl', $target_siteurl );
		self::upsert_option( 'home', $target_home );

		// Clear foreign hardcoded upload_path (e.g. /home/user/public_html/wp-content/uploads from cPanel) if that directory does not exist on this server.
		$imported_upload_path = trim( self::get_raw_option( 'upload_path' ) );
		if ( '' !== $imported_upload_path && 'wp-content/uploads' !== $imported_upload_path && ! is_dir( $imported_upload_path ) ) {
			self::upsert_option( 'upload_path', '' );
			self::upsert_option( 'upload_url_path', '' );
		}

		// Prefix changed and the dump used real prefixes: rename prefixed option / user meta keys.
		// (SERVMASK_PREFIX_ dumps were already converted during import; doing it again would double the prefix.)
		if ( ! $used_servmask && ! empty( $source_prefix ) && self::SERVMASK_PREFIX !== $source_prefix && $source_prefix !== $target_prefix ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_name = %s WHERE option_name = %s', $wpdb->options, $target_prefix . 'user_roles', $source_prefix . 'user_roles' ) );
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET meta_key = CONCAT(%s, SUBSTRING(meta_key, %d)) WHERE meta_key LIKE %s', $wpdb->usermeta, $target_prefix, strlen( $source_prefix ) + 1, $wpdb->esc_like( $source_prefix ) . '%' ) );
		}

		return array(
			'statements' => $statements,
			'replaced'   => $replaced,
			'failed'     => $failed,
			'errors'     => $errors,
		);
	}

	/**
	 * Adds host-based replacement pairs (http, https, protocol-relative and JSON-escaped forms).
	 * Always uses the scheme of the destination site.
	 *
	 * @param array  $replace_pairs Pairs (by reference).
	 * @param string $old_url       Old URL.
	 * @param string $new_url       New URL.
	 */
	private static function add_host_replace_pairs( &$replace_pairs, $old_url, $new_url ) {
		$old = wp_parse_url( $old_url );
		$new = wp_parse_url( $new_url );
		if ( empty( $old['host'] ) || empty( $new['host'] ) || $old['host'] === $new['host'] ) {
			return;
		}
		$old_auth   = $old['host'] . ( ! empty( $old['port'] ) ? ':' . $old['port'] : '' );
		$new_auth   = $new['host'] . ( ! empty( $new['port'] ) ? ':' . $new['port'] : '' );
		$new_scheme = ! empty( $new['scheme'] ) ? $new['scheme'] : 'https';

		$pairs = array(
			'https://' . $old_auth => $new_scheme . '://' . $new_auth,
			'http://' . $old_auth  => $new_scheme . '://' . $new_auth,
			'//' . $old_auth       => '//' . $new_auth,
		);
		foreach ( $pairs as $from => $to ) {
			$replace_pairs[ $from ] = $to;
			// JSON-escaped form used by page builders and block attributes: https:\/\/domain.
			$replace_pairs[ str_replace( '/', '\\/', $from ) ] = str_replace( '/', '\\/', $to );
		}
	}

	/**
	 * Serialization-safe search & replace over all tables with the given prefix.
	 *
	 * @param array  $replace_pairs Search => replace.
	 * @param string $table_prefix  Table prefix.
	 * @return int Updated rows.
	 */
	public static function search_replace_database( $replace_pairs, $table_prefix ) {
		global $wpdb;

		unset( $replace_pairs[''] );
		$search_keys = array_keys( $replace_pairs );
		$updated     = 0;
		$tables      = $wpdb->get_col( 'SHOW TABLES' );
		$table_count = count( $tables );

		foreach ( $tables as $table_index => $table ) {
			ZBackup_Progress::update( $table_index, $table_count );
			if ( 0 !== strpos( $table, $table_prefix ) ) {
				continue;
			}

			$pk_cols   = array();
			$text_cols = array();
			$pk_is_int = false;
			foreach ( $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ), ARRAY_A ) as $col ) {
				$type = strtolower( $col['Type'] );
				if ( 'PRI' === $col['Key'] ) {
					$pk_cols[] = $col['Field'];
					$pk_is_int = ( false !== strpos( $type, 'int' ) );
				}
				if ( false !== strpos( $type, 'char' ) || false !== strpos( $type, 'text' ) || false !== strpos( $type, 'json' ) ) {
					$text_cols[] = $col['Field'];
				}
			}
			if ( empty( $pk_cols ) || empty( $text_cols ) ) {
				continue;
			}

			$keyset_col = ( 1 === count( $pk_cols ) && $pk_is_int ) ? $pk_cols[0] : '';
			$last_key   = null;
			$offset     = 0;
			$batch_size = 250;

			while ( true ) {
				$rows = self::fetch_rows( $table, $pk_cols, $keyset_col, $last_key, $offset, $batch_size );
				if ( empty( $rows ) ) {
					break;
				}
				$offset += $batch_size;
				if ( '' !== $keyset_col ) {
					$last_row = end( $rows );
					$last_key = (string) $last_row[ $keyset_col ];
				}

				foreach ( $rows as $row ) {
					$update_data = array();
					foreach ( $text_cols as $col ) {
						$val = $row[ $col ];
						if ( ! is_string( $val ) || '' === $val ) {
							continue;
						}
						$needs_replace = false;
						foreach ( $search_keys as $s ) {
							if ( false !== strpos( $val, $s ) ) {
								$needs_replace = true;
								break;
							}
						}
						if ( ! $needs_replace ) {
							continue;
						}
						$new_val = self::recursive_unserialize_replace( $replace_pairs, $val );
						if ( $new_val !== $val ) {
							$update_data[ $col ] = $new_val;
						}
					}

					if ( ! empty( $update_data ) ) {
						$where = array();
						foreach ( $pk_cols as $pk ) {
							$where[ $pk ] = $row[ $pk ];
						}
						$wpdb->update( $table, $update_data, $where );
						++$updated;
					}
				}

				$is_last_batch = ( count( $rows ) < $batch_size );
				unset( $rows );
				if ( $is_last_batch ) {
					break;
				}
			}
		}

		return $updated;
	}

	/**
	 * Recursive unserialize -> replace -> serialize.
	 *
	 * Uses strtr() (single pass, longest match first) so a new domain that contains the
	 * old one (site.com -> site.com.vn) is not replaced twice.
	 *
	 * @param array $replace_pairs Search => replace.
	 * @param mixed $data          Data.
	 * @param bool  $serialized    Whether $data came from a serialized string.
	 * @return mixed
	 */
	public static function recursive_unserialize_replace( $replace_pairs, $data, $serialized = false ) {
		try {
			if ( is_string( $data ) && is_serialized( $data ) ) {
				// Objects are needed to re-serialize data stored by other plugins without losing it.
				$unserialized = @unserialize( trim( $data ), array( 'allowed_classes' => true ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
				if ( false !== $unserialized || 'b:0;' === trim( $data ) ) {
					$data = self::recursive_unserialize_replace( $replace_pairs, $unserialized, true );
				}
			} elseif ( is_array( $data ) ) {
				$tmp = array();
				foreach ( $data as $key => $value ) {
					$new_key         = is_string( $key ) ? strtr( $key, $replace_pairs ) : $key;
					$tmp[ $new_key ] = self::recursive_unserialize_replace( $replace_pairs, $value, false );
				}
				$data = $tmp;
			} elseif ( is_object( $data ) && ! ( $data instanceof __PHP_Incomplete_Class ) ) {
				foreach ( get_object_vars( $data ) as $key => $value ) {
					$data->$key = self::recursive_unserialize_replace( $replace_pairs, $value, false );
				}
			} elseif ( is_string( $data ) ) {
				$data = strtr( $data, $replace_pairs );
			}

			if ( $serialized ) {
				return serialize( $data ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Must match the original storage format.
			}
		} catch ( Throwable $e ) {
			// Leave values that cannot be processed untouched.
			return $data;
		}

		return $data;
	}

	/**
	 * Fast integrity fingerprint (SHA-256 for files up to 150 MB, size + mtime + head for larger ones).
	 *
	 * @param string $file_path File.
	 * @return string
	 */
	public static function fast_file_fingerprint( $file_path ) {
		if ( ! is_file( $file_path ) ) {
			return '';
		}
		$size = (int) filesize( $file_path );
		if ( $size <= 150 * MB_IN_BYTES ) {
			return (string) hash_file( 'sha256', $file_path );
		}
		$ctx = hash_init( 'sha256' );
		hash_update( $ctx, $size . ':' . (int) filemtime( $file_path ) );
		$fp = ZBackup_File::open( $file_path, 'rb' );
		if ( $fp ) {
			hash_update( $ctx, (string) ZBackup_File::read( $fp, 2 * MB_IN_BYTES ) );
			ZBackup_File::close( $fp );
		}
		return hash_final( $ctx );
	}

	/**
	 * Fast header check (< 2 ms) used right after chunked upload completes so multi-GB files
	 * do not have to be read twice before restore starts.
	 *
	 * @param string $archive_path Archive.
	 * @return array
	 */
	public static function quick_check_backup( $archive_path ) {
		if ( ! is_file( $archive_path ) || ! is_readable( $archive_path ) ) {
			return array(
				'valid'   => false,
				'message' => __( 'The file does not exist or cannot be read.', 'z-backup' ),
			);
		}
		$ext  = strtolower( pathinfo( $archive_path, PATHINFO_EXTENSION ) );
		$size = (int) filesize( $archive_path );

		if ( 'zip' === $ext ) {
			if ( $size < 22 ) {
				return array(
					'valid'   => false,
					'message' => __( 'The file is too small to be a valid ZIP archive.', 'z-backup' ),
				);
			}
			$fp = ZBackup_File::open( $archive_path, 'rb' );
			if ( ! $fp ) {
				return array(
					'valid'   => false,
					'message' => __( 'Could not open the file for checking.', 'z-backup' ),
				);
			}
			$magic = (string) ZBackup_File::read( $fp, 4 );
			ZBackup_File::close( $fp );
			if ( "PK\x03\x04" !== $magic && "PK\x05\x06" !== $magic ) {
				return array(
					'valid'   => false,
					'message' => __( 'Invalid ZIP file header.', 'z-backup' ),
				);
			}
			return array(
				'valid'      => true,
				'format'     => self::format_label( 'zip' ),
				'size_human' => size_format( $size, 2 ),
				'message'    => __( 'ZIP header verified.', 'z-backup' ),
			);
		}

		if ( 'zbak' === $ext || 'wpress' === $ext ) {
			if ( $size < self::HEADER_SIZE * 2 ) {
				return array(
					'valid'   => false,
					'message' => __( 'The file is too small to be a valid stream archive.', 'z-backup' ),
				);
			}
			$fp = ZBackup_File::open( $archive_path, 'rb' );
			if ( ! $fp ) {
				return array(
					'valid'   => false,
					'message' => __( 'Could not open the file for checking.', 'z-backup' ),
				);
			}
			$header = (string) ZBackup_File::read( $fp, self::HEADER_SIZE );
			ZBackup_File::close( $fp );
			if ( strlen( $header ) < self::HEADER_SIZE || '' === self::read_field( substr( $header, 0, 255 ) ) ) {
				return array(
					'valid'   => false,
					'message' => __( 'Invalid stream archive header.', 'z-backup' ),
				);
			}
			return array(
				'valid'      => true,
				'format'     => self::format_label( $ext ),
				'size_human' => size_format( $size, 2 ),
				'message'    => __( 'Stream archive header verified.', 'z-backup' ),
			);
		}

		return array(
			'valid'   => false,
			'message' => __( 'Unsupported file type.', 'z-backup' ),
		);
	}

	/**
	 * Checks the integrity of a backup file.
	 *
	 * @param string $archive_path Archive.
	 * @return array
	 */
	public static function verify_backup( $archive_path ) {
		self::boost_environment();
		if ( ! is_file( $archive_path ) || ! is_readable( $archive_path ) ) {
			return array(
				'valid'   => false,
				'message' => __( 'The file does not exist or cannot be read.', 'z-backup' ),
			);
		}

		$ext  = strtolower( pathinfo( $archive_path, PATHINFO_EXTENSION ) );
		$size = (int) filesize( $archive_path );

		if ( 'zip' === $ext ) {
			if ( ! class_exists( 'ZipArchive' ) ) {
				return array(
					'valid'   => false,
					'message' => __( 'The PHP ZipArchive extension is not available on this server.', 'z-backup' ),
				);
			}
			$zip = new ZipArchive();
			$res = $zip->open( $archive_path, ZipArchive::CHECKCONS );
			if ( true !== $res ) {
				return array(
					'valid'   => false,
					/* translators: %d: ZipArchive error code. */
					'message' => sprintf( __( 'Invalid ZIP structure (error code %d).', 'z-backup' ), (int) $res ),
				);
			}
			$has_sql      = ( false !== $zip->locateName( 'database/database.sql' ) || false !== $zip->locateName( 'database.sql' ) );
			$has_manifest = ( false !== $zip->locateName( 'manifest.json' ) );
			$num_files    = $zip->numFiles; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive property.
			$zip->close();

			return array(
				'valid'         => $has_sql,
				'format'        => self::format_label( 'zip' ),
				'has_database'  => $has_sql,
				'has_manifest'  => $has_manifest,
				'total_entries' => $num_files,
				'size_human'    => size_format( $size, 2 ),
				'sha256'        => self::fast_file_fingerprint( $archive_path ),
				'message'       => $has_sql ? __( 'The ZIP file is intact and contains the database and files.', 'z-backup' ) : __( 'Warning: database.sql was not found in the ZIP file.', 'z-backup' ),
			);
		}

		if ( 'zbak' !== $ext && 'wpress' !== $ext ) {
			return array(
				'valid'   => false,
				'message' => __( 'Unsupported file type.', 'z-backup' ),
			);
		}

		if ( $size < self::HEADER_SIZE * 2 ) {
			return array(
				'valid'   => false,
				'message' => __( 'The file is too small to be a valid stream archive.', 'z-backup' ),
			);
		}

		$fp = ZBackup_File::open( $archive_path, 'rb' );
		if ( ! $fp ) {
			return array(
				'valid'   => false,
				'message' => __( 'Could not open the file for checking.', 'z-backup' ),
			);
		}

		$entries      = 0;
		$has_sql      = false;
		$has_manifest = false;
		$has_eof      = false;
		$crc_ok       = null;
		$position     = 0;
		$crc_ctx      = hash_init( 'crc32b' );

		// Walk the entries by reading (not seeking) so archives larger than 2 GB work on every platform.
		while ( ! ZBackup_File::eof( $fp ) ) {
			$header = ZBackup_File::read( $fp, self::HEADER_SIZE );
			if ( false === $header || strlen( $header ) < self::HEADER_SIZE ) {
				break;
			}
			$name = self::read_field( substr( $header, 0, 255 ) );
			if ( '' === $name ) {
				$has_eof   = true;
				$eof_crc   = self::read_field( substr( $header, 4369, 8 ) );
				$eof_size  = (int) self::read_field( substr( $header, 255, 14 ) );
				$crc_value = hash_final( $crc_ctx );
				if ( preg_match( '/^[0-9a-f]{8}$/i', $eof_crc ) ) {
					$crc_ok = ( $eof_size === $position && strtolower( $eof_crc ) === $crc_value );
				}
				break;
			}
			hash_update( $crc_ctx, $header );
			$item_size = (int) self::read_field( substr( $header, 255, 14 ) );
			if ( 'database.sql' === $name ) {
				$has_sql = true;
			}
			if ( 'package.json' === $name || 'manifest.json' === $name ) {
				$has_manifest = true;
			}
			++$entries;

			$remaining = $item_size;
			while ( $remaining > 0 && ! ZBackup_File::eof( $fp ) ) {
				$data = ZBackup_File::read( $fp, min( 1048576, $remaining ) );
				if ( false === $data || '' === $data ) {
					break;
				}
				hash_update( $crc_ctx, $data );
				$remaining -= strlen( $data );
			}
			$position += self::HEADER_SIZE + $item_size - $remaining;
		}
		ZBackup_File::close( $fp );

		$valid = $has_eof && $has_sql && false !== $crc_ok;
		if ( $valid ) {
			$message = $crc_ok ? __( 'The archive is intact (EOF block, database and CRC32 checksum verified).', 'z-backup' ) : __( 'The archive is intact (EOF block and database found).', 'z-backup' );
		} elseif ( false === $crc_ok ) {
			$message = __( 'CRC32 checksum mismatch: the archive is damaged.', 'z-backup' );
		} else {
			$message = __( 'The archive is missing its EOF block or database.sql.', 'z-backup' );
		}

		return array(
			'valid'         => $valid,
			'format'        => self::format_label( $ext ),
			'has_eof_block' => $has_eof,
			'has_database'  => $has_sql,
			'has_manifest'  => $has_manifest,
			'crc_verified'  => (bool) $crc_ok,
			'total_entries' => $entries,
			'size_human'    => size_format( $size, 2 ),
			'sha256'        => self::fast_file_fingerprint( $archive_path ),
			'message'       => $message,
		);
	}

	/**
	 * Deletes a temporary restore directory (only inside the storage directory).
	 *
	 * @param string $dir Directory.
	 */
	public static function cleanup_dir( $dir ) {
		$storage = self::normalize_path( self::get_storage_dir() );
		$target  = self::normalize_path( $dir );
		if ( '' === $target || 0 !== strpos( $target, $storage . '/restore-tmp-' ) ) {
			return;
		}
		ZBackup_File::remove_dir( $dir );
	}
}
