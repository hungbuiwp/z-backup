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

		add_action( 'wp_ajax_zbackup_create', array( $this, 'ajax_create' ) );
		add_action( 'wp_ajax_zbackup_restore', array( $this, 'ajax_restore' ) );
		add_action( 'wp_ajax_zbackup_upload_chunk', array( $this, 'ajax_upload_chunk' ) );
		add_action( 'wp_ajax_zbackup_delete', array( $this, 'ajax_delete' ) );
		add_action( 'wp_ajax_zbackup_verify', array( $this, 'ajax_verify' ) );
		add_action( 'wp_ajax_zbackup_progress', array( $this, 'ajax_progress' ) );
		add_action( 'wp_ajax_zbackup_download', array( $this, 'ajax_download' ) );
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

		wp_enqueue_style( 'zbackup-admin', ZBACKUP_URL . 'assets/admin.css', array(), ZBACKUP_VERSION );
		wp_enqueue_script( 'zbackup-admin', ZBACKUP_URL . 'assets/admin.js', array( 'jquery' ), ZBACKUP_VERSION, true );

		wp_localize_script(
			'zbackup-admin',
			'ZBackupConfig',
			array(
				'ajax_url'   => admin_url( 'admin-ajax.php' ),
				'nonce'      => wp_create_nonce( self::NONCE ),
				'chunk_size' => 2 * MB_IN_BYTES,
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
			ZBackup_Progress::finish( __( 'Backup complete.', 'z-backup' ) );
			wp_send_json_success( $result );
		} catch ( Exception $e ) {
			ZBackup_Progress::fail( $e->getMessage() );
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
	}

	/**
	 * AJAX: progress of a running job.
	 */
	public function ajax_progress() {
		$this->check_request();
		$progress = ZBackup_Progress::read( $this->request_job() );
		if ( null === $progress ) {
			wp_send_json_error( array( 'message' => 'not-found' ) );
		}
		wp_send_json_success( $progress );
	}

	/**
	 * AJAX: receive one upload chunk (2 MB each, so server upload limits do not matter).
	 */
	public function ajax_upload_chunk() {
		$this->check_request();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce checked in check_request().
		$file_name    = isset( $_POST['file_name'] ) ? sanitize_file_name( wp_unslash( $_POST['file_name'] ) ) : '';
		$upload_id    = isset( $_POST['upload_id'] ) ? ZBackup_Progress::sanitize_job( sanitize_key( wp_unslash( $_POST['upload_id'] ) ) ) : '';
		$chunk_index  = isset( $_POST['chunk_index'] ) ? absint( $_POST['chunk_index'] ) : 0;
		$total_chunks = isset( $_POST['total_chunks'] ) ? max( 1, absint( $_POST['total_chunks'] ) ) : 1;
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Temporary upload path, validated with is_uploaded_file().
		$tmp_name = isset( $_FILES['chunk']['tmp_name'] ) ? (string) $_FILES['chunk']['tmp_name'] : '';
		// phpcs:enable

		$ext = strtolower( pathinfo( $file_name, PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, ZBackup_Engine::$extensions, true ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Only .zip, .zbak and .wpress files are accepted.', 'z-backup' ) ) );
		}
		if ( '' === $upload_id ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Invalid upload id.', 'z-backup' ) ) );
		}
		if ( '' === $tmp_name || ! is_uploaded_file( $tmp_name ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'No chunk data received.', 'z-backup' ) ) );
		}

		$storage_dir = ZBackup_Engine::get_storage_dir();
		$part_path   = $storage_dir . '/upload-' . $upload_id . '.part';

		$out = ZBackup_File::open( $part_path, 0 === $chunk_index ? 'wb' : 'ab' );
		$in  = ZBackup_File::open( $tmp_name, 'rb' );
		if ( ! $out || ! $in ) {
			ZBackup_File::close( $out );
			ZBackup_File::close( $in );
			wp_send_json_error( array( 'message' => esc_html__( 'Could not write the temporary file in the z-backups folder.', 'z-backup' ) ) );
		}
		try {
			ZBackup_File::copy_stream( $in, $out );
		} catch ( Exception $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		} finally {
			ZBackup_File::close( $in );
			ZBackup_File::close( $out );
		}

		if ( $chunk_index + 1 < $total_chunks ) {
			wp_send_json_success(
				array(
					'completed'   => false,
					'chunk_index' => $chunk_index,
				)
			);
		}

		// Random suffix so the final file name cannot be guessed on servers that ignore .htaccess.
		$final_name = pathinfo( $file_name, PATHINFO_FILENAME ) . '-' . ZBackup_Engine::random_token( 12 ) . '.' . $ext;
		if ( ! ZBackup_File::move( $part_path, $storage_dir . '/' . $final_name ) ) {
			wp_delete_file( $part_path );
			wp_send_json_error( array( 'message' => esc_html__( 'Could not finish the uploaded file.', 'z-backup' ) ) );
		}

		wp_send_json_success(
			array(
				'completed' => true,
				'filename'  => $final_name,
				'verify'    => ZBackup_Engine::verify_backup( $storage_dir . '/' . $final_name ),
			)
		);
	}

	/**
	 * AJAX: restore a stored backup.
	 */
	public function ajax_restore() {
		$this->check_request();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce checked in check_request().
		$filename   = isset( $_POST['filename'] ) ? sanitize_file_name( wp_unslash( $_POST['filename'] ) ) : '';
		$keep_admin = ! empty( $_POST['keep_admin'] );
		// phpcs:enable

		$path = ZBackup_Engine::resolve_backup_path( $filename );
		if ( '' === $path || ! is_file( $path ) ) {
			/* translators: %s: file name. */
			wp_send_json_error( array( 'message' => esc_html( sprintf( __( 'Backup file not found: %s', 'z-backup' ), $filename ) ) ) );
		}

		ZBackup_Progress::start( $this->request_job() );
		try {
			$result = ZBackup_Engine::restore_backup( $path, array( 'keep_admin_credentials' => $keep_admin ) );
			ZBackup_Progress::finish( __( 'Restore complete.', 'z-backup' ) );
			wp_send_json_success( $result );
		} catch ( Exception $e ) {
			ZBackup_Progress::fail( $e->getMessage() );
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
	}

	/**
	 * AJAX: verify a stored backup.
	 */
	public function ajax_verify() {
		$this->check_request();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked in check_request().
		$filename = isset( $_POST['filename'] ) ? sanitize_file_name( wp_unslash( $_POST['filename'] ) ) : '';
		$path     = ZBackup_Engine::resolve_backup_path( $filename );
		$verify   = '' === $path ? array(
			'valid'   => false,
			'message' => __( 'Unsupported file type.', 'z-backup' ),
		) : ZBackup_Engine::verify_backup( $path );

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
							<input type="checkbox" id="zbackup-keep-admin" value="1">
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
