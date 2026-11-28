<?php
/**
 * Low-level stream I/O used by the backup engine.
 *
 * Backups can be several gigabytes, so archives are read and written in
 * fixed-size chunks through native PHP streams. WP_Filesystem only offers
 * whole-file get/put operations (which would load an entire archive into
 * memory) and has no seek or partial-read API, so it cannot be used here.
 * All native file-system calls are kept in this single class.
 *
 * @package ZBackup
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- Chunked streaming of multi-GB archives; see class docblock.
// phpcs:disable PluginCheck.CodeAnalysis.WriteFile.PluginDirectoryWrite -- Paths are supplied by the engine (uploads/z-backups or the site being restored).

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Thin wrapper around PHP stream functions.
 */
class ZBackup_File {

	/**
	 * Opens a file stream (with automatic retry for transient Windows/AV locks on write modes).
	 *
	 * @param string $path File path.
	 * @param string $mode fopen() mode.
	 * @return resource|false
	 */
	public static function open( $path, $mode ) {
		$is_write = ( false !== strpos( $mode, 'w' ) || false !== strpos( $mode, 'a' ) || false !== strpos( $mode, 'c' ) || false !== strpos( $mode, '+' ) );
		$attempts = $is_write ? 5 : 2;
		for ( $i = 0; $i < $attempts; $i++ ) {
			$handle = @fopen( $path, $mode ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Failure is reported by the caller.
			if ( false !== $handle ) {
				return $handle;
			}
			if ( $i + 1 < $attempts ) {
				usleep( 40000 );
			}
		}
		return false;
	}

	/**
	 * Reads up to $length bytes.
	 *
	 * @param resource $handle Stream.
	 * @param int      $length Bytes to read.
	 * @return string|false
	 */
	public static function read( $handle, $length ) {
		return fread( $handle, max( 1, (int) $length ) );
	}

	/**
	 * Reads one line.
	 *
	 * @param resource $handle Stream.
	 * @return string|false
	 */
	public static function gets( $handle ) {
		return fgets( $handle );
	}

	/**
	 * Writes data to a stream.
	 *
	 * @param resource $handle Stream.
	 * @param string   $data   Data.
	 * @return int|false Bytes written.
	 */
	public static function write( $handle, $data ) {
		return fwrite( $handle, $data );
	}

	/**
	 * Writes all bytes of $data to a stream, looping on partial writes.
	 *
	 * @param resource $handle Stream.
	 * @param string   $data   Data.
	 * @return int Total bytes written.
	 * @throws Exception When the stream cannot be written.
	 */
	public static function write_all( $handle, $data ) {
		$total = strlen( $data );
		$sent  = 0;
		while ( $sent < $total ) {
			$written = fwrite( $handle, substr( $data, $sent ) );
			if ( false === $written || 0 === $written ) {
				throw new Exception( esc_html__( 'Could not write to the destination file (is the disk full?).', 'z-backup' ) );
			}
			$sent += $written;
		}
		return $sent;
	}

	/**
	 * Whether the stream reached EOF.
	 *
	 * @param resource $handle Stream.
	 * @return bool
	 */
	public static function eof( $handle ) {
		return feof( $handle );
	}

	/**
	 * Seeks within a stream.
	 *
	 * @param resource $handle Stream.
	 * @param int      $offset Offset.
	 * @param int      $whence SEEK_SET, SEEK_CUR or SEEK_END.
	 * @return int 0 on success, -1 on failure.
	 */
	public static function seek( $handle, $offset, $whence = SEEK_SET ) {
		return fseek( $handle, $offset, $whence );
	}

	/**
	 * Rewinds a stream.
	 *
	 * @param resource $handle Stream.
	 * @return bool
	 */
	public static function rewind( $handle ) {
		return rewind( $handle );
	}

	/**
	 * Closes a stream.
	 *
	 * @param resource $handle Stream.
	 * @return bool
	 */
	public static function close( $handle ) {
		return is_resource( $handle ) ? fclose( $handle ) : false;
	}

	/**
	 * Writes a small file in one go (with retry if locked by concurrent reader/AV).
	 *
	 * @param string $path File path.
	 * @param string $data Contents.
	 * @return int|false
	 */
	public static function put_contents( $path, $data ) {
		for ( $i = 0; $i < 4; $i++ ) {
			$written = @file_put_contents( $path, $data, LOCK_EX ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Failure is reported by the caller.
			if ( false !== $written ) {
				return $written;
			}
			usleep( 25000 );
		}
		return @file_put_contents( $path, $data ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Failure is reported by the caller.
	}

	/**
	 * Reads a small local file in one go.
	 *
	 * @param string $path File path.
	 * @return string Empty string on failure.
	 */
	public static function get_contents( $path ) {
		clearstatcache( true, $path );
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			return '';
		}
		for ( $i = 0; $i < 3; $i++ ) {
			$data = @file_get_contents( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Retried on transient lock.
			if ( false !== $data && '' !== $data ) {
				return $data;
			}
			usleep( 20000 );
		}
		return '';
	}

	/**
	 * Moves (renames) a file.
	 *
	 * @param string $from Source path.
	 * @param string $to   Destination path.
	 * @return bool
	 */
	public static function move( $from, $to ) {
		return @rename( $from, $to ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Failure is reported by the caller.
	}

	/**
	 * Sets a file's modification time.
	 *
	 * @param string $path  File path.
	 * @param int    $mtime Unix timestamp.
	 * @return bool
	 */
	public static function touch( $path, $mtime ) {
		return @touch( $path, (int) $mtime ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Cosmetic; ignore failures.
	}

	/**
	 * Recursively deletes a directory.
	 *
	 * @param string $dir Directory path.
	 */
	public static function remove_dir( $dir ) {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$items = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, RecursiveDirectoryIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $items as $item ) {
			if ( $item->isDir() && ! $item->isLink() ) {
				@rmdir( $item->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort cleanup.
			} else {
				wp_delete_file( $item->getPathname() );
			}
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort cleanup.
	}

	/**
	 * Copies bytes from one stream to another.
	 *
	 * @param resource      $in       Source stream.
	 * @param resource      $out      Destination stream.
	 * @param int|null      $length   Exact number of bytes to copy, or null to copy until EOF.
	 * @param int           $chunk    Chunk size.
	 * @param callable|null $on_chunk Optional callback receiving total bytes copied so far.
	 * @return int Bytes copied.
	 * @throws Exception When the destination cannot be written.
	 */
	public static function copy_stream( $in, $out, $length = null, $chunk = 524288, $on_chunk = null ) {
		$copied = 0;
		while ( ! feof( $in ) && ( null === $length || $copied < $length ) ) {
			$want = ( null === $length ) ? $chunk : min( $chunk, $length - $copied );
			if ( $want <= 0 ) {
				break;
			}
			$data = fread( $in, $want );
			if ( false === $data || '' === $data ) {
				break;
			}
			if ( false === fwrite( $out, $data ) ) {
				throw new Exception( esc_html__( 'Could not write to the destination file (is the disk full?).', 'z-backup' ) );
			}
			$copied += strlen( $data );
			if ( null !== $on_chunk ) {
				call_user_func( $on_chunk, $copied );
			}
		}
		return $copied;
	}

	/**
	 * Skips $bytes in a stream by reading (works past 2 GB on 32-bit fseek builds).
	 *
	 * @param resource $handle Stream.
	 * @param int      $bytes  Bytes to skip.
	 */
	public static function skip( $handle, $bytes ) {
		$remaining = (int) $bytes;
		while ( $remaining > 0 && ! feof( $handle ) ) {
			$data = fread( $handle, min( 1048576, $remaining ) );
			if ( false === $data || '' === $data ) {
				break;
			}
			$remaining -= strlen( $data );
		}
	}

	/**
	 * Streams a file to the HTTP response body.
	 *
	 * @param string $path File path.
	 */
	public static function output( $path ) {
		$handle = self::open( $path, 'rb' );
		if ( ! $handle ) {
			return;
		}
		while ( ! feof( $handle ) ) {
			echo fread( $handle, 524288 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary file download.
			flush();
		}
		fclose( $handle );
	}
}
