<?php
/**
 * Pattern Builder Security Helper
 *
 * @package Pattern_Builder
 */

namespace TwentyBellows\PatternBuilder;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Security helper class for Pattern Builder
 */
class Pattern_Builder_Security {
	/**
	 * The context wp_is_file_mod_allowed() is asked with, for the `file_mod_allowed` filter.
	 */
	const FILE_MOD_CONTEXT = 'pattern_builder_theme_write';

	/**
	 * Whether a file in a theme may be changed: it is the active theme's, the host allows
	 * file changes, and the web server can write there. Every write, delete and move here
	 * asks this itself; an operation of several steps asks it before its first.
	 *
	 * @param string $path The file or folder about to change, or '' for the active theme's
	 * own folder. A path outside both the active theme and its parent is none of this
	 * guard's business and passes.
	 * @param bool   $removing Whether the file is to be deleted or moved away, which takes
	 * a writable folder as well as a writable file.
	 * @return true|WP_Error
	 */
	public static function guard_theme_write( $path = '', $removing = false ) {
		$active = self::resolve_as_far_as_it_exists( wp_normalize_path( get_stylesheet_directory() ) );
		$path   = '' === (string) $path ? get_stylesheet_directory() : $path;
		$target = self::resolve_as_far_as_it_exists( wp_normalize_path( $path ) );
		$theme  = self::theme_of( $path );

		if ( '' === $theme ) {
			return true;
		}

		if ( 'parent' === $theme ) {
			$parent = self::resolve_as_far_as_it_exists( wp_normalize_path( get_template_directory() ) );

			return new WP_Error(
				'pattern_builder_parent_theme_read_only',
				sprintf(
					/* translators: 1: a file's path within its theme, 2: the parent theme's slug. */
					__( '%1$s belongs to the parent theme, %2$s. Pattern Builder changes only the active theme’s files; a parent theme’s are read, never changed.', 'pattern-builder' ),
					ltrim( substr( $target, strlen( $parent ) ), '/' ),
					get_template()
				),
				array( 'status' => 403 )
			);
		}

		if ( ! wp_is_file_mod_allowed( self::FILE_MOD_CONTEXT ) ) {
			return new WP_Error(
				'pattern_builder_file_mods_disallowed',
				__( 'This site does not allow file changes, so Pattern Builder cannot change the theme’s files. The host or the site’s configuration turns them off, with the DISALLOW_FILE_MODS constant or the file_mod_allowed filter. Make the change on a site that allows them, such as a local or staging copy, and deploy the theme from there.', 'pattern-builder' ),
				array( 'status' => 403 )
			);
		}

		$probes = array( $target );
		if ( $removing && file_exists( $target ) ) {
			$probes[] = dirname( $target );
		}

		foreach ( $probes as $probe ) {
			while ( ! file_exists( $probe ) && dirname( $probe ) !== $probe ) {
				$probe = dirname( $probe );
			}

			// A file where a folder has to be made is as closed to a write as a read-only folder.
			if ( wp_is_writable( $probe ) && ( $probe === $target || is_dir( $probe ) ) ) {
				continue;
			}

			// Named as the theme knows it: a folder of the theme's can be a link to somewhere else.
			$relative = self::is_within( $probe, $active )
				? ltrim( substr( $probe, strlen( $active ) ), '/' )
				: ltrim( substr( wp_normalize_path( $path ), strlen( wp_normalize_path( get_stylesheet_directory() ) ) ), '/' );

			return new WP_Error(
				'pattern_builder_theme_not_writable',
				sprintf(
					/* translators: %s: a file or folder in the active theme, e.g. "patterns", or "the theme’s folder". */
					__( 'The web server cannot write to %s in the active theme, so Pattern Builder cannot change it. Make it writable by the user the web server runs as, or make the change in the theme’s files directly.', 'pattern-builder' ),
					'' === $relative ? __( 'the theme’s folder', 'pattern-builder' ) : $relative
				),
				array(
					'status' => 403,
					'place'  => $relative,
				)
			);
		}

		return self::guard_filesystem();
	}

	/**
	 * Whether WordPress can write files here at all. On a host where its filesystem method is
	 * not the direct one and no connection details are configured, every write fails however
	 * the folders are owned.
	 *
	 * @return true|WP_Error
	 */
	private static function guard_filesystem() {
		global $wp_filesystem;

		// Set up once by an earlier write of this request, which is the answer.
		if ( $wp_filesystem instanceof \WP_Filesystem_Direct ) {
			return true;
		}

		if ( ! is_wp_error( self::init_filesystem() ) ) {
			return true;
		}

		return new WP_Error(
			'pattern_builder_filesystem_unavailable',
			__( 'WordPress cannot write files on this host without connection details it has not been given, so Pattern Builder cannot change the theme’s files. If the web server owns the theme’s files, define FS_METHOD as "direct" in wp-config.php; otherwise make the change on a site that can write them, such as a local or staging copy, and deploy the theme from there.', 'pattern-builder' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Whether Pattern Builder can write to the active theme at all, for a screen to say so
	 * before anyone does the work.
	 *
	 * @return array { allowed: bool, code: string, message: string, note: string } Whether
	 * a pattern can be saved, with the code and message of the refusal when it cannot; and,
	 * when it can, a note naming what else in the theme cannot be written.
	 */
	public static function theme_write_status() {
		// The folder a pattern is saved into, or the nearest one above it that exists: a theme
		// whose own folder is the deploy's can still keep a patterns folder that is written to.
		$guard  = self::guard_theme_write( get_stylesheet_directory() . '/patterns' );
		$closed = array();

		if ( ! is_wp_error( $guard ) ) {
			foreach ( array( 'theme.json', 'templates', 'parts', 'styles', 'assets/images', 'assets/fonts' ) as $place ) {
				$refused = self::guard_theme_write( get_stylesheet_directory() . '/' . $place );

				if ( is_wp_error( $refused ) && 'pattern_builder_theme_not_writable' === $refused->get_error_code() ) {
					$data     = $refused->get_error_data();
					$closed[] = '' === $data['place'] ? __( 'the theme’s folder', 'pattern-builder' ) : $data['place'];
				}
			}
		}

		return array(
			'allowed' => ! is_wp_error( $guard ),
			'code'    => is_wp_error( $guard ) ? $guard->get_error_code() : '',
			'message' => is_wp_error( $guard ) ? $guard->get_error_message() : '',
			'note'    => $closed
				? sprintf(
					/* translators: %s: files and folders in the active theme, comma separated. */
					__( 'Patterns can be saved, but the web server cannot write to %s in the active theme, so the templates, template parts, styles, fonts or images that belong there cannot be written.', 'pattern-builder' ),
					implode( ', ', array_unique( $closed ) )
				)
				: '',
		);
	}

	/**
	 * Whether an error is one of this guard's refusals.
	 *
	 * @param mixed $error A value that may be a WP_Error.
	 * @return bool
	 */
	public static function is_guard_error( $error ) {
		return is_wp_error( $error ) && in_array(
			$error->get_error_code(),
			array(
				'pattern_builder_file_mods_disallowed',
				'pattern_builder_theme_not_writable',
				'pattern_builder_filesystem_unavailable',
				'pattern_builder_parent_theme_read_only',
			),
			true
		);
	}

	/**
	 * Which theme a path belongs to.
	 *
	 * @param string $path A file or folder, existing or not.
	 * @return string "active", "parent", or '' for a path in neither.
	 */
	public static function theme_of( $path ) {
		$lexical  = wp_normalize_path( $path );
		$resolved = self::resolve_as_far_as_it_exists( $lexical );

		if ( self::is_within( $resolved, self::resolve_as_far_as_it_exists( wp_normalize_path( get_stylesheet_directory() ) ) ) ) {
			return 'active';
		}

		if ( self::is_within( $resolved, self::resolve_as_far_as_it_exists( wp_normalize_path( get_template_directory() ) ) ) ) {
			return 'parent';
		}

		// A folder of a theme's that links somewhere outside both themes is still that
		// theme's to the site: the host's to refuse in the active one, read-only in the parent.
		if ( false !== strpos( $lexical, '/../' ) ) {
			return '';
		}

		if ( self::is_within( $lexical, wp_normalize_path( get_stylesheet_directory() ) ) ) {
			return 'active';
		}

		return self::is_within( $lexical, wp_normalize_path( get_template_directory() ) ) ? 'parent' : '';
	}

	/**
	 * Whether a resolved path is a folder or something inside it.
	 *
	 * @param string $path Resolved, normalized path.
	 * @param string $directory Resolved, normalized folder.
	 * @return bool
	 */
	private static function is_within( $path, $directory ) {
		$directory = untrailingslashit( $directory );

		return $path === $directory || 0 === strpos( $path, $directory . '/' );
	}

	/**
	 * Validate that a file path is within allowed directories.
	 *
	 * @param string $path The path to validate.
	 * @param array  $allowed_dirs Optional.
	 * @return bool|WP_Error True if path is valid, WP_Error otherwise.
	 */
	public static function validate_file_path( $path, $allowed_dirs = array() ) {
		$normalized_path = wp_normalize_path( $path );
		$real_path       = realpath( $path );
		$path            = false !== $real_path
			? wp_normalize_path( $real_path )
			: self::resolve_as_far_as_it_exists( $normalized_path );
		if ( empty( $allowed_dirs ) ) {
			$allowed_dirs = array(
				get_stylesheet_directory(),
				get_template_directory(),
			);
		}
		$allowed_dirs = array_map(
			static function ( $dir ) {
				return self::resolve_as_far_as_it_exists( wp_normalize_path( $dir ) );
			},
			$allowed_dirs
		);
		$is_valid     = false;
		foreach ( $allowed_dirs as $allowed_dir ) {
			if ( self::is_within( $path, $allowed_dir ) ) {
				$is_valid = true;
				break;
			}
		}

		if ( ! $is_valid ) {
			return new WP_Error(
				'path_traversal_detected',
				__( 'Path traversal attempt detected. Operation blocked.', 'pattern-builder' ),
				array( 'status' => 403 )
			);
		}
		if ( preg_match( '/\.\.\/|\.\.\\\\/', $path ) ) {
			return new WP_Error(
				'suspicious_path',
				__( 'Suspicious path pattern detected. Operation blocked.', 'pattern-builder' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Resolve the deepest part of a path that exists, keeping the rest.
	 *
	 * @param string $path Normalized path.
	 * @return string
	 */
	private static function resolve_as_far_as_it_exists( $path ) {
		$missing   = array();
		$candidate = $path;

		while ( true ) {
			$real = realpath( $candidate );

			if ( false !== $real ) {
				$resolved = wp_normalize_path( $real );
				return $missing
					? trailingslashit( $resolved ) . implode( '/', array_reverse( $missing ) )
					: $resolved;
			}

			$parent = dirname( $candidate );
			if ( $parent === $candidate ) {
				return $path;
			}

			$missing[] = basename( $candidate );
			$candidate = $parent;
		}
	}

	/**
	 * Initialize WordPress Filesystem.
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure.
	 */
	public static function init_filesystem() {
		global $wp_filesystem;

		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		if ( ! WP_Filesystem() ) {
			return new WP_Error(
				'filesystem_init_failed',
				__( 'Failed to initialize WordPress filesystem.', 'pattern-builder' ),
				array( 'status' => 500 )
			);
		}

		return true;
	}

	/**
	 * Safely write content to a file using WordPress Filesystem API.
	 *
	 * @param string $path The file path.
	 * @param string $content The content to write.
	 * @param array  $allowed_dirs Optional.
	 * @return bool|WP_Error True on success, WP_Error on failure.
	 */
	public static function safe_file_write( $path, $content, $allowed_dirs = array() ) {
		$validation = self::validate_file_path( $path, $allowed_dirs );
		if ( is_wp_error( $validation ) ) {
			return $validation;
		}
		$guard = self::guard_theme_write( $path );
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}
		$fs_init = self::init_filesystem();
		if ( is_wp_error( $fs_init ) ) {
			return $fs_init;
		}

		global $wp_filesystem;
		$dir = self::resolve_as_far_as_it_exists( wp_normalize_path( dirname( $path ) ) );
		if ( ! $wp_filesystem->is_dir( $dir ) ) {
			if ( ! wp_mkdir_p( $dir ) ) {
				return new WP_Error(
					'directory_creation_failed',
					__( 'Failed to create directory.', 'pattern-builder' ),
					array( 'status' => 500 )
				);
			}
		}
		$result = $wp_filesystem->put_contents( $path, $content, FS_CHMOD_FILE );

		if ( false === $result ) {
			return new WP_Error(
				'file_write_failed',
				__( 'Failed to write file.', 'pattern-builder' ),
				array( 'status' => 500 )
			);
		}

		return true;
	}

	/**
	 * Replace a file's contents so that a reader sees the old file or the new one and never
	 * part of either: a file beside it is written and renamed over it. For a file PHP runs on
	 * every request, where half a file takes the site down.
	 *
	 * Where the rename cannot be done (the folder cannot be written, or the file belongs to
	 * another user, whose ownership a rename would take) the file is written in place, read
	 * back, and put back as it was if what is there is not what was written.
	 *
	 * @param string $path The file path.
	 * @param string $content The content to write.
	 * @param array  $allowed_dirs Optional.
	 * @return true|WP_Error
	 */
	public static function safe_file_replace( $path, $content, $allowed_dirs = array() ) {
		$validation = self::validate_file_path( $path, $allowed_dirs );
		if ( is_wp_error( $validation ) ) {
			return $validation;
		}
		$guard = self::guard_theme_write( $path );
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}

		$dir = dirname( $path );
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return new WP_Error(
				'directory_creation_failed',
				__( 'Failed to create directory.', 'pattern-builder' ),
				array( 'status' => 500 )
			);
		}

		// Through FTP or SSH the files are another user's, and only WordPress's own writer reaches them.
		global $wp_filesystem;
		$direct = $wp_filesystem instanceof \WP_Filesystem_Direct;

		clearstatcache( true, $path );
		$exists   = file_exists( $path );
		$original = $exists ? file_get_contents( $path ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
		$mode     = $exists ? ( fileperms( $path ) & 0777 ) : ( defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644 );
		$ours     = ! $exists || ! function_exists( 'posix_geteuid' ) || fileowner( $path ) === posix_geteuid();
		$failed   = new WP_Error(
			'file_write_failed',
			__( 'Failed to write file.', 'pattern-builder' ),
			array( 'status' => 500 )
		);

		if ( false === $original && $exists ) {
			return $failed;
		}

		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- A rename is the point, and WP_Filesystem has no write that is atomic.
		if ( ! $direct ) {
			$wp_filesystem->put_contents( $path, $content, $mode );

			if ( $wp_filesystem->get_contents( $path ) === $content ) {
				return true;
			}
			if ( null !== $original ) {
				$wp_filesystem->put_contents( $path, $original, $mode );
			}

			return $failed;
		}

		if ( $ours && wp_is_writable( $dir ) ) {
			$temporary = $dir . '/.' . basename( $path ) . '.' . wp_generate_password( 12, false ) . '.tmp';

			if ( strlen( $content ) === @file_put_contents( $temporary, $content, LOCK_EX ) ) {
				@chmod( $temporary, $mode );

				if ( @rename( $temporary, $path ) ) {
					clearstatcache( true, $path );

					return file_get_contents( $path ) === $content ? true : $failed;
				}
			}

			@unlink( $temporary );
		}

		$written = @file_put_contents( $path, $content, LOCK_EX );
		clearstatcache( true, $path );

		if ( strlen( $content ) === $written && file_get_contents( $path ) === $content ) {
			if ( ! $exists ) {
				@chmod( $path, $mode );
			}

			return true;
		}

		// What is there is neither file: put back the one that worked.
		if ( null !== $original ) {
			@file_put_contents( $path, $original, LOCK_EX );
		} elseif ( false !== $written ) {
			@unlink( $path );
		}
		// phpcs:enable

		return $failed;
	}

	/**
	 * Safely delete a file using WordPress Filesystem API.
	 *
	 * @param string $path The file path to delete.
	 * @param array  $allowed_dirs Optional.
	 * @return bool|WP_Error True on success, WP_Error on failure.
	 */
	public static function safe_file_delete( $path, $allowed_dirs = array() ) {
		$validation = self::validate_file_path( $path, $allowed_dirs );
		if ( is_wp_error( $validation ) ) {
			return $validation;
		}
		$guard = self::guard_theme_write( $path, true );
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}
		$fs_init = self::init_filesystem();
		if ( is_wp_error( $fs_init ) ) {
			return $fs_init;
		}

		global $wp_filesystem;
		if ( ! $wp_filesystem->exists( $path ) ) {
			return new WP_Error(
				'file_not_found',
				__( 'File not found.', 'pattern-builder' ),
				array( 'status' => 404 )
			);
		}
		$result = $wp_filesystem->delete( $path );

		if ( false === $result ) {
			return new WP_Error(
				'file_delete_failed',
				__( 'Failed to delete file.', 'pattern-builder' ),
				array( 'status' => 500 )
			);
		}

		return true;
	}

	/**
	 * Safely move a file using WordPress Filesystem API.
	 *
	 * @param string $source The source file path.
	 * @param string $destination The destination file path.
	 * @param array  $allowed_dirs Optional.
	 * @return bool|WP_Error True on success, WP_Error on failure.
	 */
	public static function safe_file_move( $source, $destination, $allowed_dirs = array() ) {
		$source_validation = self::validate_file_path( $source, $allowed_dirs );
		if ( is_wp_error( $source_validation ) ) {
			return $source_validation;
		}

		$dest_validation = self::validate_file_path( $destination, $allowed_dirs );
		if ( is_wp_error( $dest_validation ) ) {
			return $dest_validation;
		}
		$guard = self::guard_theme_write( $source, true );
		if ( ! is_wp_error( $guard ) ) {
			$guard = self::guard_theme_write( $destination );
		}
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}
		$fs_init = self::init_filesystem();
		if ( is_wp_error( $fs_init ) ) {
			return $fs_init;
		}

		global $wp_filesystem;
		$dest_dir = dirname( $destination );
		if ( ! $wp_filesystem->is_dir( $dest_dir ) ) {
			if ( ! wp_mkdir_p( $dest_dir ) ) {
				return new WP_Error(
					'directory_creation_failed',
					__( 'Failed to create destination directory.', 'pattern-builder' ),
					array( 'status' => 500 )
				);
			}
		}
		$result = $wp_filesystem->move( $source, $destination, true );

		if ( false === $result ) {
			return new WP_Error(
				'file_move_failed',
				__( 'Failed to move file.', 'pattern-builder' ),
				array( 'status' => 500 )
			);
		}
		$wp_filesystem->chmod( $destination, FS_CHMOD_FILE );

		return true;
	}
}
