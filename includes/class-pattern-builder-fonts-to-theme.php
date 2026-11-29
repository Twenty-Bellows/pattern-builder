<?php
/**
 * Save goes to the theme, for fonts: a font family the site's styles use from the fonts
 * folder is copied into the theme and declared in its theme.json.
 *
 * @package PatternBuilder
 */

namespace TwentyBellows\PatternBuilder;

use WP_Error;
use WP_Font_Utils;
use WP_Theme_JSON_Resolver;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Moves the faces of one font family from the site's fonts folder into the active theme.
 * `Pattern_Builder_Styles_To_Theme` hands it each family the saved styles add, and writes
 * what it answers. A family the styles give to nothing is left where it is.
 */
class Pattern_Builder_Fonts_To_Theme {
	/**
	 * The largest font file a save copies.
	 */
	const MAX_FILE_BYTES = 20971520;

	/**
	 * The descriptors that tell two faces of a family apart.
	 */
	const FACE_IDENTITY = array( 'fontWeight', 'fontStyle', 'fontStretch', 'unicodeRange' );

	/**
	 * The longest a part of a font file's name may be: the slug, the weight, the style.
	 */
	const MAX_NAME_PART = 60;

	/**
	 * The folders a save made in the theme, to take out again if the save fails and they
	 * are empty.
	 *
	 * @var string[]
	 */
	private static $made = array();

	/**
	 * Places a family the saved styles add: into the theme when the styles use it, and left
	 * in the site's styles when they do not.
	 *
	 * @param array      $family A font family as the site's styles hold it.
	 * @param array|null $theme  The theme's family of the same slug, if it has one.
	 * @param array[]    $styles Each a set of styles in which a use of the family counts:
	 *                           the saved ones, and the theme's.
	 * @param bool       $dry    Whether this is only to be looked at: the answer is the one
	 *                           a save would get, and no file is copied and no folder made.
	 * @return array|WP_Error|null Null for a family that names no file, which is not this
	 * class's to place. Otherwise what `move()` answers; for a family nothing uses, the
	 * family whole in `stays`, with no note.
	 */
	public static function place( $family, $theme, $styles, $dry = false ) {
		$faces = is_array( $family ) && isset( $family['fontFace'] ) && is_array( $family['fontFace'] ) ? $family['fontFace'] : array();
		if ( ! array_filter( array_map( array( self::class, 'sources_of' ), $faces ) ) ) {
			return null;
		}

		if ( ! self::is_used( $family, $styles ) ) {
			return array(
				'family' => null,
				'stays'  => $family,
				'files'  => array(),
				'notes'  => array(),
			);
		}

		return self::move( $family, $theme, $dry );
	}

	/**
	 * Whether some styles give a family to something: the site, an element, a block or a
	 * block style variation, by the preset's variable in either of the forms core writes.
	 *
	 * @param array   $family A font family.
	 * @param array[] $styles Sets of styles.
	 * @return bool
	 */
	public static function is_used( $family, $styles ) {
		$slug = is_array( $family ) && isset( $family['slug'] ) && is_scalar( $family['slug'] ) ? (string) $family['slug'] : '';
		if ( '' === $slug ) {
			return false;
		}

		$slugs   = array_unique( array( preg_quote( $slug, '/' ), preg_quote( _wp_to_kebab_case( $slug ), '/' ) ) );
		$pattern = '/(?:var\(\s*--wp--preset--font-family--|var:preset\|font-family\|)(?:' . implode( '|', $slugs ) . ')(?![\w-])/';

		$styles[] = WP_Theme_JSON_Resolver::get_theme_data( array(), array( 'with_supports' => false ) )->get_raw_data();
		$found    = false;
		array_walk_recursive(
			$styles,
			static function ( $value ) use ( $pattern, &$found ) {
				$found = $found || ( is_string( $value ) && 1 === preg_match( $pattern, $value ) );
			}
		);

		return $found;
	}

	/**
	 * What a save does with the theme's font families as the editor sent them back: the
	 * list to write, which never lacks a family or a face the theme has, and whether the
	 * list as sent is the site's to keep.
	 *
	 * @param array[]       $merged    The list the fold made of the file's and the one sent.
	 * @param array[]       $sent      The list the editor sent.
	 * @param array[]       $file      The list the file has.
	 * @param string[]|null $inherited For a style variation with no list of its own, where
	 *                                 the list is in theme.json; null otherwise.
	 * @param array[]       $handed    The theme's list as the editor was handed it.
	 * @return array { write: array[] the list for the file, off: bool whether the list as
	 * sent leaves out something the theme has and is kept in the site's styles, as_theme:
	 * bool whether the list as sent is the theme's own, which is nothing to keep }
	 */
	public static function themes_list( $merged, $sent, $file, $inherited, $handed ) {
		$write = self::never_removed( $merged, $file );
		$off   = ! Pattern_Builder_Json_Text::same( $write, $merged );

		if ( null !== $inherited ) {
			// The variation shows theme.json's fonts: a list of its own would stand in place of them.
			$theme = _wp_array_get( WP_Theme_JSON_Resolver::get_theme_data( array(), array( 'with_supports' => false ) )->get_raw_data(), array_merge( $inherited, array( 'theme' ) ), array() );
			$theme = is_array( $theme ) ? $theme : array();
			$whole = self::never_removed( $merged, $theme );
			$off   = ! Pattern_Builder_Json_Text::same( self::never_removed( $sent, $theme ), $sent );
			$write = Pattern_Builder_Json_Text::same( $whole, $theme ) ? $file : $whole;
		}

		return array(
			'write'    => $write,
			'off'      => $off,
			'as_theme' => ! $off && Pattern_Builder_Json_Text::same( $sent, $handed ),
		);
	}

	/**
	 * A list of the theme's font families with nothing taken out of it: every family and
	 * every face the file has, whatever the list to be written left out.
	 *
	 * @param array[] $families The families about to be written.
	 * @param array[] $file     The families the file has.
	 * @return array[] The families to write.
	 */
	public static function never_removed( $families, $file ) {
		$families = array_values( $families );
		$slug_of  = static function ( $family ) {
			return is_array( $family ) && isset( $family['slug'] ) && is_scalar( $family['slug'] ) ? (string) $family['slug'] : null;
		};

		foreach ( array_values( $file ) as $index => $own ) {
			$slug = $slug_of( $own );
			if ( null === $slug ) {
				continue;
			}

			$at = null;
			foreach ( $families as $position => $family ) {
				if ( $slug_of( $family ) === $slug ) {
					$at = $position;
					break;
				}
			}
			if ( null === $at ) {
				array_splice( $families, min( $index, count( $families ) ), 0, array( $own ) );
				continue;
			}

			$faces = isset( $own['fontFace'] ) && is_array( $own['fontFace'] ) ? array_values( $own['fontFace'] ) : array();
			$now   = isset( $families[ $at ]['fontFace'] ) && is_array( $families[ $at ]['fontFace'] ) ? $families[ $at ]['fontFace'] : array();
			$kept  = array_map( array( self::class, 'identity' ), $now );
			$lost  = false;
			foreach ( $faces as $face ) {
				$lost = $lost || ! in_array( self::identity( $face ), $kept, true );
			}
			if ( $lost ) {
				// The file's faces as the file has them, and after them any the list adds.
				$families[ $at ]['fontFace'] = self::with_faces(
					$faces,
					array_values(
						array_filter(
							$now,
							static function ( $face ) use ( $faces ) {
								return ! in_array( self::identity( $face ), array_map( array( self::class, 'identity' ), $faces ), true );
							}
						)
					)
				);
			}
		}

		return $families;
	}

	/**
	 * Takes back the folders a save that failed made in the theme, where they are empty.
	 *
	 * @return void
	 */
	public static function undo() {
		global $wp_filesystem;

		foreach ( array_reverse( self::$made ) as $folder ) {
			if ( is_dir( $folder ) && 2 === count( (array) scandir( $folder ) ) && true === Pattern_Builder_Security::guard_theme_write( $folder, true ) && $wp_filesystem ) {
				$wp_filesystem->rmdir( $folder );
			}
		}

		self::$made = array();
	}

	/**
	 * Forgets the folders a save made, once it has succeeded.
	 *
	 * @return void
	 */
	public static function done() {
		self::$made = array();
	}

	/**
	 * Moves a family's faces into the theme.
	 *
	 * @param array      $family A font family as the site's styles hold it.
	 * @param array|null $theme  The theme's family of the same slug, if it has one.
	 * @param bool       $dry    Whether nothing is to be copied: each file is named as a save
	 *                           would name it, and `files` is empty.
	 * @return array|WP_Error {
	 *     family: the family to write into the theme, its sources `file:./` paths, or null
	 *     when no face could be moved; stays: the family with the faces left on the site, or
	 *     null; files: the files this call created, as the theme names them; notes: string[]
	 * }. An error when the theme cannot be written: nothing this call copied is left behind.
	 */
	public static function move( $family, $theme, $dry = false ) {
		$faces = is_array( $family ) && isset( $family['fontFace'] ) && is_array( $family['fontFace'] ) ? array_values( $family['fontFace'] ) : array();

		$sources = array();
		$found   = false;
		foreach ( $faces as $index => $face ) {
			$sources[ $index ] = array();
			foreach ( self::sources_of( $face ) as $src ) {
				$file                = self::library_file( $src );
				$sources[ $index ][] = array( $src, $file );
				$found               = $found || is_string( $file );
			}
		}

		$name    = isset( $family['name'] ) && is_string( $family['name'] ) ? $family['name'] : ( isset( $family['slug'] ) ? (string) $family['slug'] : '' );
		$slug    = sanitize_title( isset( $family['slug'] ) && '' !== (string) $family['slug'] ? (string) $family['slug'] : $name );
		$moved   = array();
		$stays   = array();
		$created = array();
		$claimed = array();
		$notes   = array();

		$directory = get_stylesheet_directory() . Pattern_Builder_Assets::THEME_FONT_DIR;
		if ( $found ) {
			$guard = Pattern_Builder_Security::guard_theme_write( $directory );
			if ( is_wp_error( $guard ) ) {
				return $guard;
			}

			foreach ( array( dirname( $directory ), untrailingslashit( $directory ) ) as $folder ) {
				if ( ! $dry && ! file_exists( $folder ) && ! in_array( $folder, self::$made, true ) ) {
					self::$made[] = $folder;
				}
			}
		}

		foreach ( $faces as $index => $face ) {
			$reason = self::why_not( $sources[ $index ] );
			if ( '' !== $reason ) {
				$stays[] = $face;
				$notes[] = sprintf(
					/* translators: 1: a font family's name, 2: a face of it, e.g. "700 italic", 3: why it could not be moved. */
					__( 'The %2$s face of the font family “%1$s” was left in the site’s styles and not written to the theme: %3$s', 'pattern-builder' ),
					$name,
					self::face_label( $face ),
					$reason
				);
				continue;
			}

			$written = array();
			foreach ( $sources[ $index ] as $source ) {
				$copied = self::copy_into_theme( $source[1], $slug, $face, $directory, $dry, $claimed );
				if ( is_wp_error( $copied ) ) {
					foreach ( $created as $relative ) {
						Pattern_Builder_Security::safe_file_delete( get_stylesheet_directory() . '/' . $relative, array( get_stylesheet_directory() ) );
					}

					return $copied;
				}

				$relative = ltrim( Pattern_Builder_Assets::THEME_FONT_DIR, '/' ) . $copied['name'];
				if ( $copied['created'] ) {
					$created[] = $relative;
				}
				$written[] = 'file:./' . $relative;
			}

			$face['src'] = is_array( $face['src'] ) ? $written : $written[0];
			unset( $face['preview'] );
			$moved[] = $face;
		}

		$into = null;
		if ( $moved ) {
			$into = $family;
			unset( $into['preview'] );
			$into['fontFace'] = self::with_faces( is_array( $theme ) && isset( $theme['fontFace'] ) && is_array( $theme['fontFace'] ) ? $theme['fontFace'] : array(), $moved );
		}

		$left = null;
		if ( $stays ) {
			$left             = $family;
			$left['fontFace'] = $stays;
		}

		return array(
			'family' => $into,
			'stays'  => $left,
			'files'  => array_values( array_unique( $created ) ),
			'notes'  => array_values( array_unique( $notes ) ),
		);
	}

	/**
	 * The sources a face names.
	 *
	 * @param mixed $face A `fontFace` entry.
	 * @return string[]
	 */
	private static function sources_of( $face ) {
		$src = is_array( $face ) && isset( $face['src'] ) ? $face['src'] : array();

		return array_values( array_filter( (array) $src, 'is_string' ) );
	}

	/**
	 * Why a face stays on the site, in a sentence; empty when every source of it is a file a
	 * save may copy.
	 *
	 * @param array[] $sources Each { the source, what `library_file()` made of it }.
	 * @return string
	 */
	private static function why_not( $sources ) {
		if ( ! $sources ) {
			return __( 'it names no file.', 'pattern-builder' );
		}

		foreach ( $sources as $source ) {
			list( $src, $file ) = $source;
			if ( is_wp_error( $file ) ) {
				return $file->get_error_message();
			}
			if ( null === $file ) {
				$host = (string) wp_parse_url( 0 === strpos( $src, '//' ) ? 'https:' . $src : $src, PHP_URL_HOST );

				return '' !== $host
					? sprintf(
						/* translators: %s: a host name. */
						__( 'it loads from %s, and a save fetches nothing. To bring it into the theme, download the font file and install it in the Font Library.', 'pattern-builder' ),
						$host
					)
					: sprintf(
						/* translators: %s: a face's source. */
						__( '%s is not a file in this site’s fonts folder.', 'pattern-builder' ),
						$src
					);
			}
		}

		return '';
	}

	/**
	 * A face named as a person would name it.
	 *
	 * @param mixed $face A `fontFace` entry.
	 * @return string E.g. "400 normal".
	 */
	private static function face_label( $face ) {
		$weight = is_array( $face ) && isset( $face['fontWeight'] ) && is_scalar( $face['fontWeight'] ) ? (string) $face['fontWeight'] : '400';
		$style  = is_array( $face ) && isset( $face['fontStyle'] ) && is_scalar( $face['fontStyle'] ) ? (string) $face['fontStyle'] : 'normal';

		return $weight . ' ' . $style;
	}

	/**
	 * The file in the site's fonts folder that an address names.
	 *
	 * Nothing outside that folder is ever answered, whatever the address says: the address
	 * is a person's input, and what it names is about to be copied to where anyone can read
	 * it.
	 *
	 * @param string $src A face's source.
	 * @return string|WP_Error|null The file's real path; an error, whose message says why,
	 * for an address inside the fonts folder that names nothing a save may copy; null for an
	 * address that is not in the fonts folder at all.
	 */
	public static function library_file( $src ) {
		$fonts = wp_get_font_dir();
		if ( empty( $fonts['basedir'] ) || empty( $fonts['baseurl'] ) ) {
			return null;
		}

		$url  = 0 === strpos( $src, '//' ) ? 'https:' . $src : $src;
		$host = wp_parse_url( $url, PHP_URL_HOST );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( $host ) {
			$port  = wp_parse_url( $url, PHP_URL_PORT );
			$hosts = array();
			foreach ( array( $fonts['baseurl'], home_url(), site_url() ) as $base ) {
				$own     = wp_parse_url( $base, PHP_URL_PORT );
				$hosts[] = strtolower( (string) wp_parse_url( $base, PHP_URL_HOST ) . ( $own ? ':' . $own : '' ) );
			}
			if ( ! in_array( strtolower( $host . ( $port ? ':' . $port : '' ) ), $hosts, true ) ) {
				return null;
			}
		}

		$folder = trailingslashit( (string) wp_parse_url( $fonts['baseurl'], PHP_URL_PATH ) );
		if ( '/' !== substr( $path, 0, 1 ) || 0 !== strpos( $path, $folder ) || ( '/' === $folder && ! $host ) ) {
			return null;
		}

		$inside = rawurldecode( substr( $path, strlen( $folder ) ) );
		$base   = realpath( $fonts['basedir'] );
		$file   = false === strpos( $inside, "\0" ) && 0 === validate_file( $inside ) && false !== $base ? realpath( $base . '/' . $inside ) : false;
		if ( false === $file || 0 !== strpos( wp_normalize_path( $file ), trailingslashit( wp_normalize_path( $base ) ) ) || ! is_file( $file ) || ! is_readable( $file ) ) {
			return new WP_Error(
				'pattern_builder_font_not_found',
				sprintf(
					/* translators: %s: an address. */
					__( '%s names no file in this site’s fonts folder.', 'pattern-builder' ),
					$src
				)
			);
		}

		if ( filesize( $file ) > self::MAX_FILE_BYTES ) {
			return new WP_Error(
				'pattern_builder_font_too_large',
				sprintf(
					/* translators: 1: a file's name, 2: a size, e.g. 20 MB. */
					__( '%1$s is larger than %2$s, the most a save copies into the theme.', 'pattern-builder' ),
					basename( $file ),
					size_format( self::MAX_FILE_BYTES )
				)
			);
		}

		$mimes = WP_Font_Utils::get_allowed_font_mime_types();
		$allow = static function () use ( $mimes ) {
			return $mimes;
		};
		add_filter( 'upload_mimes', $allow );
		$checked = wp_check_filetype_and_ext( $file, basename( $file ), $mimes );
		remove_filter( 'upload_mimes', $allow );
		if ( empty( $checked['ext'] ) || empty( $checked['type'] ) || ! isset( $mimes[ strtolower( (string) pathinfo( $file, PATHINFO_EXTENSION ) ) ] ) ) {
			return new WP_Error(
				'pattern_builder_font_not_a_font',
				sprintf(
					/* translators: 1: a file's name, 2: the kinds of file accepted. */
					__( '%1$s is not a font file WordPress accepts (%2$s).', 'pattern-builder' ),
					basename( $file ),
					implode( ', ', array_keys( $mimes ) )
				)
			);
		}

		return $file;
	}

	/**
	 * Copies one font file into the theme's fonts folder, under the name every font the
	 * plugin installs takes. A file already there with the same bytes is the copy; one of
	 * the same name with other bytes is never overwritten, and the copy is numbered.
	 *
	 * @param string $file      The file to copy.
	 * @param string $slug      The family's slug.
	 * @param array  $face      The face the file is of.
	 * @param string $directory The theme's fonts folder, with its trailing slash.
	 * @param bool   $dry       Whether the file is only to be named, and not written.
	 * @param array  $claimed   The names this run has given, each with the file it was given
	 *                          to; the name this call gives joins them.
	 * @return array|WP_Error { name: the file's name in the folder, created: whether this
	 * call wrote it }
	 */
	private static function copy_into_theme( $file, $slug, $face, $directory, $dry = false, &$claimed = array() ) {
		$part = static function ( $value, $otherwise ) {
			$value = trim( (string) preg_replace( '/[^0-9a-z]+/i', '-', is_scalar( $value ) ? strtolower( (string) $value ) : '' ), '-' );

			return '' === $value ? $otherwise : trim( substr( $value, 0, self::MAX_NAME_PART ), '-' );
		};

		$wanted = Pattern_Builder_Fonts::filename_for(
			$part( $slug, 'font' ),
			array(
				'weight' => $part( isset( $face['fontWeight'] ) ? $face['fontWeight'] : '', '400' ),
				'style'  => $part( isset( $face['fontStyle'] ) ? $face['fontStyle'] : '', 'normal' ),
				'src'    => $file,
			)
		);

		// Core looks for a `file:./` path in the active theme first, so a child's file of a name hides the parent's.
		$parent = get_template_directory() !== get_stylesheet_directory() ? get_template_directory() . Pattern_Builder_Assets::THEME_FONT_DIR : '';

		// A file is read only when another of its size stands where it would go.
		$same = static function ( $path ) use ( $file ) {
			return is_file( $path ) && filesize( $path ) === filesize( $file ) && hash_file( 'sha256', $path ) === hash_file( 'sha256', $file );
		};

		$extension = (string) pathinfo( $wanted, PATHINFO_EXTENSION );
		$base      = (string) pathinfo( $wanted, PATHINFO_FILENAME );
		$name      = $wanted;
		$number    = 1;
		while ( true ) {
			// A name a face of this run was given is taken as a file there would be.
			$there = isset( $claimed[ $name ] ) ? $claimed[ $name ] : ( file_exists( $directory . $name ) ? $directory . $name : '' );
			if ( '' !== $there ) {
				if ( $same( $there ) ) {
					return array(
						'name'    => $name,
						'created' => false,
					);
				}
			} elseif ( '' === $parent || ! file_exists( $parent . $name ) || $same( $parent . $name ) ) {
				break;
			}

			++$number;
			$name = $base . '-' . $number . '.' . $extension;
		}

		$claimed[ $name ] = $file;
		if ( $dry ) {
			return array(
				'name'    => $name,
				'created' => false,
			);
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file in the fonts folder.
		$bytes = file_get_contents( $file );
		if ( false === $bytes ) {
			return new WP_Error(
				'pattern_builder_font_unreadable',
				sprintf(
					/* translators: %s: a file's name. */
					__( 'The font file %s could not be read, so nothing was saved.', 'pattern-builder' ),
					basename( $file )
				),
				array( 'status' => 500 )
			);
		}

		$written = Pattern_Builder_Security::safe_file_replace( $directory . $name, $bytes, array( get_stylesheet_directory() . '/assets' ) );
		if ( is_wp_error( $written ) ) {
			return $written;
		}

		return array(
			'name'    => $name,
			'created' => true,
		);
	}

	/**
	 * A family's faces with more: each in place of the face of the same weight, style,
	 * stretch and range when there is one, or after the last.
	 *
	 * @param array[] $faces The faces a family has.
	 * @param array[] $more  The faces it is given.
	 * @return array[]
	 */
	private static function with_faces( $faces, $more ) {
		$faces = array_values( $faces );

		foreach ( $more as $face ) {
			foreach ( $faces as $index => $existing ) {
				if ( self::identity( $existing ) === self::identity( $face ) ) {
					$faces[ $index ] = $face;
					continue 2;
				}
			}

			$faces[] = $face;
		}

		return $faces;
	}

	/**
	 * What tells a face from the others of its family.
	 *
	 * @param mixed $face A `fontFace` entry.
	 * @return string
	 */
	private static function identity( $face ) {
		$defaults = array(
			'fontWeight' => '400',
			'fontStyle'  => 'normal',
		);

		$parts = array();
		foreach ( self::FACE_IDENTITY as $key ) {
			$value   = is_array( $face ) && isset( $face[ $key ] ) && is_scalar( $face[ $key ] ) ? (string) $face[ $key ] : ( isset( $defaults[ $key ] ) ? $defaults[ $key ] : '' );
			$parts[] = strtolower( (string) preg_replace( '/\s+/', ' ', trim( $value ) ) );
		}

		return implode( '|', $parts );
	}
}
