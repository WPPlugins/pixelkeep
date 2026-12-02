<?php
/**
 * Path and temp-file helpers.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Confines file access to the uploads tree and manages the temp directory.
 */
final class Paths {

	public const TEMP_DIR = 'pixelkeep-tmp';

	/**
	 * Absolute uploads base directory.
	 *
	 * @return string
	 */
	public static function uploads_base(): string {
		$uploads = wp_upload_dir( null, false );
		return untrailingslashit( (string) $uploads['basedir'] );
	}

	/**
	 * Confirms a path resolves inside one of the given roots.
	 *
	 * Resolves the deepest existing ancestor, so it also works for files not yet
	 * written, and rejects traversal through symlinks or `..` segments.
	 *
	 * @param string   $path  Path to check.
	 * @param string[] $roots Allowed directories. Defaults to the uploads base.
	 * @return bool
	 */
	public static function is_inside( string $path, array $roots = array() ): bool {
		if ( '' === $path || str_contains( $path, "\0" ) || wp_is_stream( $path ) ) {
			return false;
		}

		$roots    = array() === $roots ? array( self::uploads_base() ) : $roots;
		$resolved = self::resolve( $path );
		if ( null === $resolved ) {
			return false;
		}

		foreach ( $roots as $root ) {
			$real_root = realpath( $root );
			if ( false === $real_root ) {
				continue;
			}
			if ( $resolved === $real_root || str_starts_with( $resolved, trailingslashit( $real_root ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Converts an absolute path under uploads to a relative one.
	 *
	 * @param string $path Absolute path.
	 * @return string
	 */
	public static function relative( string $path ): string {
		$base = trailingslashit( self::uploads_base() );
		return str_starts_with( $path, $base ) ? substr( $path, strlen( $base ) ) : $path;
	}

	/**
	 * Creates the protected temp directory.
	 *
	 * @return string|null Absolute directory, or null if it cannot be created.
	 */
	public static function ensure_temp_dir(): ?string {
		$dir = self::uploads_base() . '/' . self::TEMP_DIR;
		if ( ! wp_mkdir_p( $dir ) ) {
			return null;
		}
		self::protect_dir( $dir );
		return $dir;
	}

	/**
	 * Creates a uniquely named work folder for one job.
	 *
	 * @return string|null Absolute directory, or null on failure.
	 */
	public static function new_work_dir(): ?string {
		$base = self::ensure_temp_dir();
		if ( null === $base ) {
			return null;
		}
		$dir = $base . '/' . wp_generate_password( 16, false, false );
		return wp_mkdir_p( $dir ) ? $dir : null;
	}

	/**
	 * Recursively removes a work folder. Refuses anything outside the temp directory.
	 *
	 * @param string $dir Directory to remove.
	 * @return void
	 */
	public static function remove_work_dir( string $dir ): void {
		$base = self::uploads_base() . '/' . self::TEMP_DIR;
		if ( ! is_dir( $dir ) || ! self::is_inside( $dir, array( $base ) ) || realpath( $dir ) === realpath( $base ) ) {
			return;
		}
		$entries = scandir( $dir );
		foreach ( false === $entries ? array() : $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$child = $dir . '/' . $entry;
			if ( is_dir( $child ) && ! is_link( $child ) ) {
				self::remove_work_dir( $child );
			} else {
				wp_delete_file( $child );
			}
		}
		self::filesystem()->rmdir( $dir );
	}

	/**
	 * Deletes work folders left behind by crashed workers.
	 *
	 * @param int $older_than_seconds Minimum age of a folder to remove.
	 * @return int Number of folders removed.
	 */
	public static function clean_temp( int $older_than_seconds = DAY_IN_SECONDS ): int {
		$base    = self::uploads_base() . '/' . self::TEMP_DIR;
		$removed = 0;
		$entries = is_dir( $base ) ? scandir( $base ) : false;
		foreach ( false === $entries ? array() : $entries as $entry ) {
			$child = $base . '/' . $entry;
			if ( '.' === $entry || '..' === $entry || ! is_dir( $child ) ) {
				continue;
			}
			if ( time() - (int) filemtime( $child ) >= $older_than_seconds ) {
				self::remove_work_dir( $child );
				++$removed;
			}
		}
		return $removed;
	}

	/**
	 * Adds deny rules for Apache/LiteSpeed and a blank index to a directory.
	 *
	 * @param string $dir Directory to protect.
	 * @return void
	 */
	public static function protect_dir( string $dir ): void {
		$htaccess = $dir . '/.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			file_put_contents( $htaccess, "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>\n" );
		}
		$index = $dir . '/index.php';
		if ( ! file_exists( $index ) ) {
			file_put_contents( $index, "<?php\n// Silence is golden.\n" );
		}
	}

	/**
	 * Moves a finished temp file over its destination, keeping the old file's permissions.
	 *
	 * Rename is atomic on one filesystem, so readers see the old or the new file, never a partial one.
	 *
	 * @param string $temp   Finished temp file.
	 * @param string $target Destination.
	 * @return bool
	 */
	public static function replace_file( string $temp, string $target ): bool {
		$perms = file_exists( $target ) ? fileperms( $target ) : false;
		// phpcs:disable WordPress.WP.AlternativeFunctions.rename_rename -- WP_Filesystem::move() deletes the target before moving, which is not atomic: a crash between the two steps would lose the image.
		if ( ! rename( $temp, $target ) ) {
			// Uploads can span filesystems on some hosts; copy next to the target, then rename.
			$sibling = $target . '.pixelkeep-' . wp_generate_password( 8, false, false );
			if ( ! copy( $temp, $sibling ) ) {
				return false;
			}
			if ( ! rename( $sibling, $target ) ) {
				wp_delete_file( $sibling );
				return false;
			}
			wp_delete_file( $temp );
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions.rename_rename
		if ( false !== $perms ) {
			self::filesystem()->chmod( $target, $perms & 0777 );
		}
		clearstatcache( true, $target );
		return true;
	}

	/**
	 * Returns direct filesystem access.
	 *
	 * Image files are local and PHP must write them itself, so this never uses an FTP-backed WP_Filesystem.
	 *
	 * @return \WP_Filesystem_Direct
	 */
	public static function filesystem(): \WP_Filesystem_Direct {
		static $filesystem = null;
		if ( null === $filesystem ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
			$filesystem = new \WP_Filesystem_Direct( null );
		}
		return $filesystem;
	}

	/**
	 * Resolves a possibly non-existent path through its deepest existing ancestor.
	 *
	 * @param string $path Path to resolve.
	 * @return string|null
	 */
	private static function resolve( string $path ): ?string {
		$suffix  = array();
		$current = $path;
		while ( false === realpath( $current ) ) {
			$name = basename( $current );
			if ( '..' === $name ) {
				return null;
			}
			array_unshift( $suffix, $name );
			$parent = dirname( $current );
			if ( $parent === $current ) {
				return null;
			}
			$current = $parent;
		}
		$real = (string) realpath( $current );
		return array() === $suffix ? $real : untrailingslashit( $real ) . '/' . implode( '/', $suffix );
	}
}
