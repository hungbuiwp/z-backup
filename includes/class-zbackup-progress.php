<?php
/**
 * Progress reporting for long-running backup / restore jobs.
 *
 * Progress is written to a small JSON file in the (web-protected) storage directory
 * rather than the database, because a restore replaces the database mid-job.
 *
 * @package ZBackup
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Job progress tracker.
 */
class ZBackup_Progress {

	/**
	 * Current job id ('' when no job is tracked).
	 *
	 * @var string
	 */
	private static $job = '';

	/**
	 * Percentage range of the current phase.
	 *
	 * @var float[]
	 */
	private static $range = array( 0, 100 );

	/**
	 * Label of the current phase.
	 *
	 * @var string
	 */
	private static $label = '';

	/**
	 * Last written percentage.
	 *
	 * @var float
	 */
	private static $percent = 0;

	/**
	 * Time of the last write (throttling).
	 *
	 * @var float
	 */
	private static $last_write = 0;

	/**
	 * Whether the shutdown handler has been registered.
	 *
	 * @var bool
	 */
	private static $shutdown_registered = false;

	/**
	 * Validates a job id.
	 *
	 * @param string $job Job id.
	 * @return string Sanitized id or ''.
	 */
	public static function sanitize_job( $job ) {
		$job = strtolower( (string) $job );
		return preg_match( '/^[a-z0-9]{16,32}$/', $job ) ? $job : '';
	}

	/**
	 * Path of a job's progress file.
	 *
	 * @param string $job Job id.
	 * @return string
	 */
	private static function path( $job ) {
		return ZBackup_Engine::get_storage_dir() . '/progress-' . $job . '.json';
	}

	/**
	 * Starts tracking a job.
	 *
	 * @param string $job Job id.
	 */
	public static function start( $job ) {
		self::$job        = self::sanitize_job( $job );
		self::$range      = array( 0, 100 );
		self::$percent    = 0;
		self::$last_write = 0;
		self::cleanup();
		self::write( __( 'Starting...', 'z-backup' ), true );

		if ( ! self::$shutdown_registered ) {
			self::$shutdown_registered = true;
			register_shutdown_function( array( __CLASS__, 'on_shutdown' ) );
		}
	}

	/**
	 * Records fatal PHP errors into the active job's progress file so the UI never hangs forever.
	 */
	public static function on_shutdown() {
		if ( '' === self::$job ) {
			return;
		}
		$err = error_get_last();
		if ( is_array( $err ) && in_array( (int) $err['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR ), true ) ) {
			self::fail( sprintf( 'PHP Fatal Error: %s (%s:%d)', $err['message'], basename( (string) $err['file'] ), (int) $err['line'] ) );
		}
	}

	/**
	 * Begins a phase covering $from..$to percent.
	 *
	 * @param float  $from  Start percentage.
	 * @param float  $to    End percentage.
	 * @param string $label Phase label.
	 */
	public static function phase( $from, $to, $label ) {
		self::$range   = array( (float) $from, (float) $to );
		self::$label   = $label;
		self::$percent = max( self::$percent, (float) $from );
		self::write( $label, true );
	}

	/**
	 * Reports progress inside the current phase.
	 *
	 * @param float $done  Units done.
	 * @param float $total Total units.
	 */
	public static function update( $done, $total ) {
		if ( '' === self::$job ) {
			return;
		}
		$ratio   = $total > 0 ? min( 1, max( 0, $done / $total ) ) : 1;
		$percent = self::$range[0] + ( self::$range[1] - self::$range[0] ) * $ratio;
		if ( $percent > self::$percent ) {
			self::$percent = $percent;
		}
		self::write( self::$label, false );
	}

	/**
	 * Marks the job as finished.
	 *
	 * @param string     $label  Final label.
	 * @param array|null $result Optional job result payload for polling fallback.
	 */
	public static function finish( $label, $result = null ) {
		self::$percent = 100;
		self::write( $label, true, 'done', $result );
		self::$job = '';
	}

	/**
	 * Marks the job as failed.
	 *
	 * @param string $message Error message.
	 */
	public static function fail( $message ) {
		self::write( $message, true, 'error' );
		self::$job = '';
	}

	/**
	 * Writes the progress file (at most twice per second unless forced).
	 *
	 * @param string     $label  Label.
	 * @param bool       $force  Ignore throttling.
	 * @param string     $status running|done|error.
	 * @param array|null $result Optional result payload.
	 */
	private static function write( $label, $force, $status = 'running', $result = null ) {
		if ( '' === self::$job ) {
			return;
		}
		$now = microtime( true );
		if ( ! $force && ( $now - self::$last_write ) < 0.35 ) {
			return;
		}
		self::$last_write = $now;
		$payload          = array(
			'percent' => round( self::$percent, 1 ),
			'label'   => $label,
			'status'  => $status,
			'time'    => time(),
		);
		if ( null !== $result ) {
			$payload['result'] = $result;
		}
		ZBackup_File::put_contents(
			self::path( self::$job ),
			wp_json_encode( $payload )
		);
	}

	/**
	 * Reads a job's progress.
	 *
	 * @param string $job Job id.
	 * @return array|null
	 */
	public static function read( $job ) {
		$job = self::sanitize_job( $job );
		if ( '' === $job ) {
			return null;
		}
		$data = json_decode( ZBackup_File::get_contents( self::path( $job ) ), true );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Deletes progress files older than one day.
	 */
	private static function cleanup() {
		foreach ( (array) glob( ZBackup_Engine::get_storage_dir() . '/progress-*.json' ) as $file ) {
			if ( is_file( $file ) && filemtime( $file ) < time() - DAY_IN_SECONDS ) {
				wp_delete_file( $file );
			}
		}
	}
}
