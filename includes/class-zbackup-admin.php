<?php
/**
 * Admin screen and AJAX endpoints.
 *
 * @package ZBackup
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin UI.
 */
class ZBackup_Admin {

	const NONCE = 'zbackup_nonce';

	/**
	 * Hooks.
	 */
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_filter( 'upload_size_limit', array( $this, 'filter_upload_size_limit' ), 9999 );

		add_action( 'wp_ajax_zbackup_create', array( $this, 'ajax_create' ) );
		add_action( 'wp_ajax_zbackup_restore', array( $this, 'ajax_restore' ) );
		add_action( 'wp_ajax_zbackup_upload_chunk', array( $this, 'ajax_upload_chunk' ) );
		add_action( 'wp_ajax_zbackup_delete', array( $this, 'ajax_delete' ) );
		add_action( 'wp_ajax_zbackup_verify', array( $this, 'ajax_verify' ) );
		add_action( 'wp_ajax_zbackup_progress', array( $this, 'ajax_progress' ) );
		add_action( 'wp_ajax_nopriv_zbackup_progress', array( $this, 'ajax_progress' ) );
		add_action( 'wp_ajax_zbackup_download', array( $this, 'ajax_download' ) );
	}

	/**
	 * Raises the reported WordPress upload size limit to 100 GB on Z Backup screens/actions.
	 *
	 * @param int $size Current limit in bytes.
	 * @return int
	 */
	public function filter_upload_size_limit( $size ) {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$is_zbackup = ( isset( $_REQUEST['page'] ) && 'z-backup' === $_REQUEST['page'] )
			|| ( isset( $_REQUEST['action'] ) && 0 === strpos( sanitize_key( wp_unslash( $_REQUEST['action'] ) ), 'zbackup_' ) );
		// phpcs:enable
		if ( ! $is_zbackup ) {
			return $size;
		}
		return max( (int) $size, 100 * GB_IN_BYTES );
	}

	/**
	 * Calculates a safe upload chunk size that stays well below the server's
	 * upload_max_filesize and post_max_size limits.
	 *
	 * @return int Chunk size in bytes.
	 */
	public function detect_optimal_chunk_size() {
		$limits = array();
		foreach ( array( 'upload_max_filesize', 'post_max_size', 'memory_limit' ) as $ini_key ) {
			$raw = trim( (string) @ini_get( $ini_key ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( '' !== $raw && '-1' !== $raw ) {
				$bytes = wp_convert_hr_to_bytes( $raw );
				if ( $bytes > 0 ) {
					$limits[] = $bytes;
				}
			}
		}

		$default = 2 * MB_IN_BYTES;
		if ( empty( $limits ) ) {
			return $default;
		}

		$min_limit = min( $limits );
		// Leave 35% headroom for multipart/form-data boundaries, POST fields, or base64 fallback overhead.
		$safe = (int) floor( $min_limit * 0.65 );
		// Align down to 64 KB blocks, clamped between 256 KB and 4 MB.
		$safe = (int) ( floor( $safe / ( 64 * KB_IN_BYTES ) ) * ( 64 * KB_IN_BYTES ) );
		return max( 256 * KB_IN_BYTES, min( 4 * MB_IN_BYTES, $safe ) );
	}

	/**
	 * Discards any stray output buffered by third-party plugins/themes before sending JSON.
	 */
	private function clean_output_buffers() {
		while ( ob_get_level() > 0 ) {
			@ob_end_clean(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
	}

	/**
	 * Registers the admin page.
	 */
	public function register_menu() {
		add_menu_page(
			__( 'Z Backup', 'z-backup' ),
			__( 'Z Backup', 'z-backup' ),
			'manage_options',
			'z-backup',
			array( $this, 'render_page' ),
			'dashicons-shield-alt',
			76
		);
	}

	/**
	 * Enqueues CSS / JS on the plugin page only.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue_assets( $hook ) {
		if ( 'toplevel_page_z-backup' !== $hook ) {
			return;
		}

		$css_ver = is_readable( ZBACKUP_DIR . 'assets/admin.css' ) ? (string) filemtime( ZBACKUP_DIR . 'assets/admin.css' ) : ZBACKUP_VERSION;
		$js_ver  = is_readable( ZBACKUP_DIR . 'assets/admin.js' ) ? (string) filemtime( ZBACKUP_DIR . 'assets/admin.js' ) : ZBACKUP_VERSION;

		wp_enqueue_style( 'zbackup-admin', ZBACKUP_URL . 'assets/admin.css', array(), $css_ver );
		wp_enqueue_script( 'zbackup-admin', ZBACKUP_URL . 'assets/admin.js', array( 'jquery' ), $js_ver, true );

		wp_localize_script(
			'zbackup-admin',
			'ZBackupConfig',
			array(
				'ajax_url'   => admin_url( 'admin-ajax.php' ),
				'nonce'      => wp_create_nonce( self::NONCE ),
				'chunk_size' => $this->detect_optimal_chunk_size(),
				'i18n'       => array(
					'starting'        => __( 'Starting...', 'z-backup' ),
					/* translators: 1: number of database tables, 2: number of files. */
					'backup_done'     => __( 'Backup created: %1$s database tables, %2$s files. Refreshing the list...', 'z-backup' ),
					/* translators: %s: error message. */
					'backup_failed'   => __( 'Backup failed: %s', 'z-backup' ),
					'unknown_error'   => __( 'Unknown error', 'z-backup' ),
					/* translators: %s: HTTP status. */
					'server_error'    => __( 'Server connection error: %s', 'z-backup' ),
					/* translators: 1: file name, 2: percentage. */
					'uploading'       => __( 'Uploading "%1$s" (%2$s%%)...', 'z-backup' ),
					/* translators: %s: error message. */
					'upload_failed'   => __( 'Upload failed: %s', 'z-backup' ),
					'upload_done'     => __( 'Upload complete. Restoring...', 'z-backup' ),
					/* translators: %s: file name. */
					'restoring'       => __( 'Restoring %s, please wait...', 'z-backup' ),
					/* translators: 1: file name, 2: files extracted, 3: SQL statements, 4: rows updated. */
					'restore_done'    => __( 'Restore complete from %1$s: %2$s files extracted, %3$s SQL statements, %4$s rows updated with the new URL.', 'z-backup' ),
					/* translators: 1: failed SQL statements, 2: total SQL statements. */
					'restore_warning' => __( 'Restore finished, but %1$s of %2$s SQL statements failed (some data may be missing). First errors:', 'z-backup' ),
					/* translators: %s: error message. */
					'restore_failed'  => __( 'Restore failed: %s', 'z-backup' ),
					/* translators: %s: file name. */
					'confirm_restore' => __( 'Restore the whole site from "%s"? The current database and files will be overwritten.', 'z-backup' ),
					/* translators: %s: file name. */
					'confirm_delete'  => __( 'Delete backup "%s"?', 'z-backup' ),
					/* translators: %s: file name. */
					'deleted'         => __( 'Deleted %s', 'z-backup' ),
					'delete_failed'   => __( 'Could not delete the file.', 'z-backup' ),
					/* translators: 1: file name, 2: result message, 3: number of entries, 4: SHA-256 hash. */
					'verify_ok'       => __( '%1$s: %2$s (entries: %3$s, SHA-256: %4$s)', 'z-backup' ),
					/* translators: %s: error message. */
					'verify_failed'   => __( 'Check failed: %s', 'z-backup' ),
				),
			)
		);
	}

	/**
	 * Verifies nonce and capability for AJAX requests.
	 */
	private function check_request() {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'You are not allowed to do this.', 'z-backup' ) ), 403 );
		}
	}

	/**
	 * Job id sent by the browser for progress reporting.
	 *
	 * @return string
	 */
	private function request_job() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked in check_request().
		return isset( $_POST['job'] ) ? ZBackup_Progress::sanitize_job( sanitize_key( wp_unslash( $_POST['job'] ) ) ) : '';
	}

	/**
	 * AJAX: create a backup.
	 */
	public function ajax_create() {
		$this->check_request();
		ZBackup_Engine::boost_environment();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce checked in check_request().
		$format  = isset( $_POST['format'] ) ? sanitize_key( wp_unslash( $_POST['format'] ) ) : 'zbak';
		$options = array(
			'format'          => in_array( $format, ZBackup_Engine::$formats, true ) ? $format : 'zbak',
			'include_core'    => ! empty( $_POST['include_core'] ),
			'exclude_uploads' => ! empty( $_POST['exclude_uploads'] ),
			'exclude_themes'  => ! empty( $_POST['exclude_themes'] ),
			'exclude_plugins' => ! empty( $_POST['exclude_plugins'] ),
		);
		// phpcs:enable

		ZBackup_Progress::start( $this->request_job() );
		try {
			$result = ZBackup_Engine::create_backup( $options );
			ZBackup_Progress::finish(
				__( 'Backup complete.', 'z-backup' ),
				array(
					'db_stats' => $result['db_stats'],
					'files'    => $result['files'],
				)
			);
			$this->clean_output_buffers();
			wp_send_json_success( $result );
		} catch ( Throwable $e ) {
			ZBackup_Progress::fail( $e->getMessage() );
			$this->clean_output_buffers();
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
	}

	/**
	 * AJAX: progress of a running job.
	 *
	 * Does not call check_request() because during database restore the users/options tables
	 * are temporarily dropped and re-imported, which would invalidate cookies/nonces mid-restore.
	 * Access is gated by the unguessable 20-character random job token.
	 */
	public function ajax_progress() {
		if ( function_exists( 'session_status' ) && PHP_SESSION_ACTIVE === session_status() ) {
			@session_write_close(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		$job = $this->request_job();
		if ( strlen( $job ) < 16 ) {
			$this->clean_output_buffers();
			wp_send_json_error( array( 'message' => 'invalid-job' ) );
		}
		$progress = ZBackup_Progress::read( $job );
		$this->clean_output_buffers();
		if ( null === $progress ) {
			wp_send_json_error( array( 'message' => 'not-found' ) );
		}
		wp_send_json_success( $progress );
	}

	/**
	 * AJAX: receive one upload chunk (supports binary multipart/form-data and base64 fallback,
	 * plus byte_offset seeking so chunk retries and dynamic chunk-size step-down are idempotent).
	 */
	public function ajax_upload_chunk() {
		$this->check_request();
		ZBackup_Engine::boost_environment();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce checked in check_request().
		$file_name    = isset( $_POST['file_name'] ) ? sanitize_file_name( wp_unslash( $_POST['file_name'] ) ) : '';
		$upload_id    = isset( $_POST['upload_id'] ) ? ZBackup_Progress::sanitize_job( sanitize_key( wp_unslash( $_POST['upload_id'] ) ) ) : '';
		$chunk_index  = isset( $_POST['chunk_index'] ) ? absint( $_POST['chunk_index'] ) : 0;
		$total_chunks = isset( $_POST['total_chunks'] ) ? max( 1, absint( $_POST['total_chunks'] ) ) : 1;
		$byte_offset  = isset( $_POST['byte_offset'] ) ? max( -1, (int) $_POST['byte_offset'] ) : -1;
		$total_size   = isset( $_POST['total_size'] ) ? max( 0, (int) $_POST['total_size'] ) : 0;
		$is_last      = ! empty( $_POST['is_last'] ) || ( $chunk_index + 1 >= $total_chunks );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Temporary upload path, validated with is_uploaded_file().
		$tmp_name     = isset( $_FILES['chunk']['tmp_name'] ) ? (string) $_FILES['chunk']['tmp_name'] : '';
		$upload_err   = isset( $_FILES['chunk']['error'] ) ? (int) $_FILES['chunk']['error'] : UPLOAD_ERR_NO_FILE;
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated with base64_decode(..., true).
		$chunk_b64    = isset( $_POST['chunk_base64'] ) ? (string) wp_unslash( $_POST['chunk_base64'] ) : '';
		// phpcs:enable

		$ext = strtolower( pathinfo( $file_name, PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, ZBackup_Engine::$extensions, true ) ) {
			$this->clean_output_buffers();
			wp_send_json_error( array( 'message' => esc_html__( 'Only .zip, .zbak and .wpress files are accepted.', 'z-backup' ) ) );
		}
		if ( '' === $upload_id ) {
			$this->clean_output_buffers();
			wp_send_json_error( array( 'message' => esc_html__( 'Invalid upload id.', 'z-backup' ) ) );
		}

		$raw_bytes = null;
		if ( '' !== $chunk_b64 ) {
			$decoded = base64_decode( $chunk_b64, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			if ( false === $decoded ) {
				$this->clean_output_buffers();
				wp_send_json_error( array( 'message' => esc_html__( 'Invalid base64 chunk payload.', 'z-backup' ) ) );
			}
			$raw_bytes = $decoded;
		} elseif ( '' === $tmp_name || UPLOAD_ERR_OK !== $upload_err || ! is_uploaded_file( $tmp_name ) ) {
			$this->clean_output_buffers();
			wp_send_json_error(
				array(
					'message'    => esc_html( sprintf( __( 'No chunk data received (upload error code %d).', 'z-backup' ), $upload_err ) ),
					'retry_b64'  => true,
					'error_code' => $upload_err,
				)
			);
		}

		$storage_dir = ZBackup_Engine::get_storage_dir();
		$part_path   = $storage_dir . '/upload-' . $upload_id . '.part';

		if ( $byte_offset >= 0 ) {
			$out = ZBackup_File::open( $part_path, ( 0 === $byte_offset ) ? 'wb' : 'cb' );
			if ( $out && $byte_offset > 0 ) {
				@fseek( $out, $byte_offset ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fseek, WordPress.PHP.NoSilencedErrors.Discouraged
				@ftruncate( $out, $byte_offset ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
		} else {
			$out = ZBackup_File::open( $part_path, 0 === $chunk_index ? 'wb' : 'ab' );
		}

		if ( ! $out ) {
			$this->clean_output_buffers();
			wp_send_json_error( array( 'message' => esc_html__( 'Could not write the temporary file in the z-backups folder.', 'z-backup' ) ) );
		}

		try {
			if ( null !== $raw_bytes ) {
				ZBackup_File::write_all( $out, $raw_bytes );
			} else {
				$in = ZBackup_File::open( $tmp_name, 'rb' );
				if ( ! $in ) {
					ZBackup_File::close( $out );
					$this->clean_output_buffers();
					wp_send_json_error( array( 'message' => esc_html__( 'Could not read the uploaded temporary chunk.', 'z-backup' ) ) );
				}
				try {
					ZBackup_File::copy_stream( $in, $out );
				} finally {
					ZBackup_File::close( $in );
				}
			}
		} catch ( Throwable $e ) {
			ZBackup_File::close( $out );
			$this->clean_output_buffers();
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
		ZBackup_File::close( $out );

		if ( ! $is_last ) {
			$this->clean_output_buffers();
			wp_send_json_success(
				array(
					'completed'   => false,
					'chunk_index' => $chunk_index,
				)
			);
		}

		clearstatcache( true, $part_path );
		if ( $total_size > 0 && is_file( $part_path ) && (int) filesize( $part_path ) !== $total_size ) {
			$this->clean_output_buffers();
			wp_send_json_error(
				array(
					'message' => esc_html(
						sprintf(
							/* translators: 1: received bytes, 2: expected bytes. */
							__( 'Uploaded file size mismatch (%1$d of %2$d bytes received).', 'z-backup' ),
							(int) filesize( $part_path ),
							$total_size
						)
					),
				)
			);
		}

		// Random suffix so the final file name cannot be guessed on servers that ignore .htaccess.
		$final_name = pathinfo( $file_name, PATHINFO_FILENAME ) . '-' . ZBackup_Engine::random_token( 12 ) . '.' . $ext;
		$final_path = $storage_dir . '/' . $final_name;
		if ( ! ZBackup_File::move( $part_path, $final_path ) ) {
			wp_delete_file( $part_path );
			$this->clean_output_buffers();
			wp_send_json_error( array( 'message' => esc_html__( 'Could not finish the uploaded file.', 'z-backup' ) ) );
		}

		$quick_check = ZBackup_Engine::quick_check_backup( $final_path );
		if ( empty( $quick_check['valid'] ) ) {
			wp_delete_file( $final_path );
			$this->clean_output_buffers();
			wp_send_json_error( array( 'message' => $quick_check['message'] ) );
		}

		$this->clean_output_buffers();
		wp_send_json_success(
			array(
				'completed' => true,
				'filename'  => $final_name,
				'verify'    => $quick_check,
			)
		);
	}

	/**
	 * AJAX: restore a stored backup.
	 */
	public function ajax_restore() {
		$this->check_request();
		ZBackup_Engine::boost_environment();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce checked in check_request().
		$filename   = isset( $_POST['filename'] ) ? sanitize_file_name( wp_unslash( $_POST['filename'] ) ) : '';
		$keep_admin = ! empty( $_POST['keep_admin'] );
		// phpcs:enable

		$path = ZBackup_Engine::resolve_backup_path( $filename );
		if ( '' === $path || ! is_file( $path ) ) {
			$this->clean_output_buffers();
			/* translators: %s: file name. */
			wp_send_json_error( array( 'message' => esc_html( sprintf( __( 'Backup file not found: %s', 'z-backup' ), $filename ) ) ) );
		}

		ZBackup_Progress::start( $this->request_job() );
		try {
			$result = ZBackup_Engine::restore_backup( $path, array( 'keep_admin_credentials' => $keep_admin ) );
			ZBackup_Progress::finish( __( 'Restore complete.', 'z-backup' ), $result );
			$this->clean_output_buffers();
			wp_send_json_success( $result );
		} catch ( Throwable $e ) {
			ZBackup_Progress::fail( $e->getMessage() );
			$this->clean_output_buffers();
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
	}

	/**
	 * AJAX: verify a stored backup.
	 */
	public function ajax_verify() {
		$this->check_request();
		ZBackup_Engine::boost_environment();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked in check_request().
		$filename = isset( $_POST['filename'] ) ? sanitize_file_name( wp_unslash( $_POST['filename'] ) ) : '';
		$path     = ZBackup_Engine::resolve_backup_path( $filename );
		$verify   = '' === $path ? array(
			'valid'   => false,
			'message' => __( 'Unsupported file type.', 'z-backup' ),
		) : ZBackup_Engine::verify_backup( $path );

		$this->clean_output_buffers();
		if ( ! empty( $verify['valid'] ) ) {
			wp_send_json_success( $verify );
		}
		wp_send_json_error( $verify );
	}

	/**
	 * AJAX: delete a stored backup.
	 */
	public function ajax_delete() {
		$this->check_request();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked in check_request().
		$filename = isset( $_POST['filename'] ) ? sanitize_file_name( wp_unslash( $_POST['filename'] ) ) : '';
		$path     = ZBackup_Engine::resolve_backup_path( $filename );

		if ( '' !== $path && is_file( $path ) ) {
			wp_delete_file( $path );
			if ( ! is_file( $path ) ) {
				wp_send_json_success( array( 'filename' => $filename ) );
			}
		}
		wp_send_json_error( array( 'message' => esc_html__( 'Could not delete the file.', 'z-backup' ) ) );
	}

	/**
	 * AJAX (GET): stream a backup to the browser.
	 */
	public function ajax_download() {
		check_admin_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'z-backup' ), '', array( 'response' => 403 ) );
		}

		$filename = isset( $_GET['file'] ) ? sanitize_file_name( wp_unslash( $_GET['file'] ) ) : '';
		$path     = ZBackup_Engine::resolve_backup_path( $filename );
		if ( '' === $path || ! is_file( $path ) ) {
			wp_die( esc_html__( 'File not found.', 'z-backup' ), '', array( 'response' => 404 ) );
		}

		ZBackup_Engine::boost_environment();
		while ( ob_get_level() ) {
			ob_end_clean();
		}

		nocache_headers();
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="' . basename( $path ) . '"' );
		header( 'Content-Length: ' . filesize( $path ) );
		ZBackup_File::output( $path );
		exit;
	}

	/**
	 * Format choices of the backup form.
	 *
	 * @return array[]
	 */
	private function format_choices() {
		return array(
			'zbak'   => array(
				'title' => __( 'ZBAK', 'z-backup' ),
				'desc'  => __( 'Single stream file, fastest. Can also include WordPress core.', 'z-backup' ),
				'badge' => __( 'Recommended', 'z-backup' ),
			),
			'wpress' => array(
				'title' => __( 'WPRESS', 'z-backup' ),
				'desc'  => __( 'Importable with All-in-One WP Migration.', 'z-backup' ),
				'badge' => '',
			),
			'zip'    => array(
				'title' => __( 'ZIP', 'z-backup' ),
				'desc'  => __( 'Standard archive: database.sql + files + manifest.json.', 'z-backup' ),
				'badge' => '',
			),
			'both'   => array(
				'title' => __( 'ZBAK + ZIP', 'z-backup' ),
				'desc'  => __( 'Creates both files in one run.', 'z-backup' ),
				'badge' => '',
			),
		);
	}

	/**
	 * Renders the admin page.
	 */
	public function render_page() {
		global $wpdb;

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$backups      = ZBackup_Engine::list_backups();
		$tables_count = count( $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Informational table count.
		$current_user = wp_get_current_user();
		?>
		<div class="wrap zbackup-wrap">
			<div class="zbackup-header">
				<div class="zbackup-brand">
					<span class="dashicons dashicons-shield-alt zbackup-logo-icon" aria-hidden="true"></span>
					<div>
						<h1><?php esc_html_e( 'Z Backup', 'z-backup' ); ?> <span class="zbackup-badge"><?php echo esc_html( ZBACKUP_VERSION ); ?></span></h1>
						<p class="zbackup-subtitle">
							<?php esc_html_e( 'Back up and restore your site as .zbak, .wpress or .zip archives.', 'z-backup' ); ?>
							<?php
							printf(
								/* translators: %s: author name linked to the project on GitHub. */
								esc_html__( 'Developed by %s', 'z-backup' ),
								'<a href="' . esc_url( ZBACKUP_REPO_URL ) . '" target="_blank" rel="noopener noreferrer">Hùng Bùi</a>'
							);
							?>
						</p>
					</div>
				</div>
				<div class="zbackup-meta-stats">
					<div class="zbackup-stat-pill">
						<span><?php esc_html_e( 'Site', 'z-backup' ); ?></span>
						<strong><?php echo esc_html( home_url() ); ?></strong>
					</div>
					<div class="zbackup-stat-pill">
						<span><?php esc_html_e( 'Database', 'z-backup' ); ?></span>
						<strong>
						<?php
						/* translators: 1: database name, 2: number of tables. */
						echo esc_html( sprintf( _n( '%1$s (%2$s table)', '%1$s (%2$s tables)', $tables_count, 'z-backup' ), DB_NAME, number_format_i18n( $tables_count ) ) );
						?>
						</strong>
					</div>
					<div class="zbackup-stat-pill">
						<span><?php esc_html_e( 'PHP / ZipArchive', 'z-backup' ); ?></span>
						<strong><?php echo esc_html( PHP_VERSION . ' / ' . ( class_exists( 'ZipArchive' ) ? __( 'available', 'z-backup' ) : __( 'missing', 'z-backup' ) ) ); ?></strong>
					</div>
				</div>
			</div>

			<div class="zbackup-grid">
				<div class="zbackup-card">
					<h2><span class="dashicons dashicons-download" aria-hidden="true"></span> <?php esc_html_e( '1. Create a backup', 'z-backup' ); ?></h2>
					<p class="zbackup-desc"><?php esc_html_e( 'Archives are written in small chunks, so memory use stays low even for large sites.', 'z-backup' ); ?></p>

					<form id="zbackup-create-form">
						<fieldset class="zbackup-field">
							<legend class="zbackup-label"><?php esc_html_e( 'Backup format', 'z-backup' ); ?></legend>
							<div class="zbackup-formats">
								<?php foreach ( $this->format_choices() as $value => $choice ) : ?>
									<label class="zbackup-format">
										<input type="radio" name="format" value="<?php echo esc_attr( $value ); ?>" <?php checked( 'zbak', $value ); ?>>
										<span class="zbackup-format-body">
											<span class="zbackup-format-title">
												<?php echo esc_html( $choice['title'] ); ?>
												<?php if ( $choice['badge'] ) : ?>
													<span class="zbackup-format-badge"><?php echo esc_html( $choice['badge'] ); ?></span>
												<?php endif; ?>
											</span>
											<span class="zbackup-format-desc"><?php echo esc_html( $choice['desc'] ); ?></span>
										</span>
									</label>
								<?php endforeach; ?>
							</div>
						</fieldset>

						<div class="zbackup-checkboxes">
							<label><input type="checkbox" name="include_core" value="1"> <?php esc_html_e( 'Include WordPress core files (ZBAK and ZIP only)', 'z-backup' ); ?></label>
							<label><input type="checkbox" name="exclude_uploads" value="1"> <?php esc_html_e( 'Exclude media uploads', 'z-backup' ); ?></label>
							<label><input type="checkbox" name="exclude_themes" value="1"> <?php esc_html_e( 'Exclude themes', 'z-backup' ); ?></label>
							<label><input type="checkbox" name="exclude_plugins" value="1"> <?php esc_html_e( 'Exclude plugins', 'z-backup' ); ?></label>
						</div>

						<button type="submit" id="zbackup-btn-create" class="button button-primary button-hero zbackup-btn-primary">
							<span class="dashicons dashicons-database-export" aria-hidden="true"></span>
							<span><?php esc_html_e( 'Start backup', 'z-backup' ); ?></span>
						</button>
					</form>

					<div id="zbackup-create-progress" class="zbackup-progress-box" hidden>
						<div class="zbackup-progress-head">
							<span class="zbackup-progress-text"></span>
							<span class="zbackup-progress-percent">0%</span>
						</div>
						<div class="zbackup-progress-bar"><div class="zbackup-progress-fill"></div></div>
					</div>
				</div>

				<div class="zbackup-card">
					<h2><span class="dashicons dashicons-upload" aria-hidden="true"></span> <?php esc_html_e( '2. Upload and restore', 'z-backup' ); ?></h2>
					<p class="zbackup-desc"><?php esc_html_e( 'Accepts .zbak, .wpress (All-in-One WP Migration) and .zip backups. Files are uploaded in 2 MB chunks, so server upload limits do not apply.', 'z-backup' ); ?></p>

					<div id="zbackup-dropzone" class="zbackup-dropzone">
						<span class="dashicons dashicons-cloud-upload" aria-hidden="true"></span>
						<p><strong><?php esc_html_e( 'Drop a .zbak, .wpress or .zip file here', 'z-backup' ); ?></strong></p>
						<p><?php esc_html_e( 'or choose a file from your computer', 'z-backup' ); ?></p>
						<input type="file" id="zbackup-file-input" accept=".zip,.zbak,.wpress" hidden>
						<button type="button" id="zbackup-btn-pick" class="button button-secondary"><?php esc_html_e( 'Choose backup file', 'z-backup' ); ?></button>
					</div>

					<div class="zbackup-checkboxes zbackup-checkboxes-restore">
						<label>
							<input type="checkbox" id="zbackup-keep-admin" value="1" checked>
							<?php
							/* translators: %s: user login. */
							echo esc_html( sprintf( __( 'Keep the password of the current account (%s) after restoring', 'z-backup' ), $current_user->user_login ) );
							?>
						</label>
					</div>

					<div id="zbackup-restore-progress" class="zbackup-progress-box" hidden>
						<div class="zbackup-progress-head">
							<span class="zbackup-progress-text"></span>
							<span class="zbackup-progress-percent">0%</span>
						</div>
						<div class="zbackup-progress-bar"><div class="zbackup-progress-fill"></div></div>
					</div>
				</div>
			</div>

			<div class="zbackup-card zbackup-full-card">
				<div class="zbackup-table-header">
					<h2>
						<span class="dashicons dashicons-portfolio" aria-hidden="true"></span>
						<?php
						/* translators: %s: number of backups. */
						echo esc_html( sprintf( __( '3. Stored backups (%s)', 'z-backup' ), number_format_i18n( count( $backups ) ) ) );
						?>
					</h2>
					<span class="zbackup-storage-path"><?php esc_html_e( 'Folder:', 'z-backup' ); ?> <code><?php echo esc_html( ZBackup_Engine::get_storage_dir() ); ?></code></span>
				</div>

				<div id="zbackup-status-notice" class="zbackup-notice" role="status" hidden></div>

				<div class="zbackup-table-wrap">
					<table class="wp-list-table widefat striped zbackup-table">
						<thead>
							<tr>
								<th class="column-file"><?php esc_html_e( 'File', 'z-backup' ); ?></th>
								<th class="column-format"><?php esc_html_e( 'Format', 'z-backup' ); ?></th>
								<th class="column-size"><?php esc_html_e( 'Size', 'z-backup' ); ?></th>
								<th class="column-hash"><?php esc_html_e( 'SHA-256', 'z-backup' ); ?></th>
								<th class="column-date"><?php esc_html_e( 'Created', 'z-backup' ); ?></th>
								<th class="column-actions"><?php esc_html_e( 'Actions', 'z-backup' ); ?></th>
							</tr>
						</thead>
						<tbody id="zbackup-tbody">
							<?php if ( empty( $backups ) ) : ?>
								<tr>
									<td colspan="6" class="zbackup-empty"><?php esc_html_e( 'No backups yet. Click "Start backup" to create the first one.', 'z-backup' ); ?></td>
								</tr>
							<?php else : ?>
								<?php foreach ( $backups as $b ) : ?>
									<?php
									$download_url = wp_nonce_url(
										add_query_arg(
											array(
												'action' => 'zbackup_download',
												'file'   => $b['filename'],
											),
											admin_url( 'admin-ajax.php' )
										),
										self::NONCE,
										'nonce'
									);
									?>
									<tr data-file="<?php echo esc_attr( $b['filename'] ); ?>">
										<td class="column-file"><strong><?php echo esc_html( $b['filename'] ); ?></strong></td>
										<td class="column-format"><span class="zbackup-tag zbackup-tag-<?php echo esc_attr( $b['extension'] ); ?>"><?php echo esc_html( $b['format_label'] ); ?></span></td>
										<td class="column-size"><?php echo esc_html( $b['size_human'] ); ?></td>
										<td class="column-hash"><code title="<?php echo esc_attr( $b['fingerprint'] ); ?>"><?php echo esc_html( $b['fingerprint'] ); ?>&hellip;</code></td>
										<td class="column-date"><?php echo esc_html( $b['created_at'] ); ?></td>
										<td class="column-actions">
											<div class="zbackup-actions">
												<a class="button button-small" href="<?php echo esc_url( $download_url ); ?>"><?php esc_html_e( 'Download', 'z-backup' ); ?></a>
												<button type="button" class="button button-small button-primary zbackup-btn-restore" data-file="<?php echo esc_attr( $b['filename'] ); ?>"><?php esc_html_e( 'Restore', 'z-backup' ); ?></button>
												<button type="button" class="button button-small zbackup-btn-verify" data-file="<?php echo esc_attr( $b['filename'] ); ?>"><?php esc_html_e( 'Check', 'z-backup' ); ?></button>
												<button type="button" class="button button-small button-link-delete zbackup-btn-delete" data-file="<?php echo esc_attr( $b['filename'] ); ?>"><?php esc_html_e( 'Delete', 'z-backup' ); ?></button>
											</div>
										</td>
									</tr>
								<?php endforeach; ?>
							<?php endif; ?>
						</tbody>
					</table>
				</div>
			</div>
		</div>
		<?php
	}
}
