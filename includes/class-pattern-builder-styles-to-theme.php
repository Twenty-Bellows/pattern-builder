<?php
/**
 * Save goes to the theme, for styles: what the Site Editor saves as Global Styles is folded
 * into theme.json, or into the style variation the site uses.
 *
 * @package PatternBuilder
 */

namespace TwentyBellows\PatternBuilder;

use WP_Error;
use WP_REST_Global_Styles_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_Theme_JSON;
use WP_Theme_JSON_Resolver;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Answers a Global Styles save from the theme's files. `Pattern_Builder_Save_To_Theme` owns
 * the interception and the switch, and hands a styles save here.
 */
class Pattern_Builder_Styles_To_Theme {
	/**
	 * How much of a style variation the saved styles have to hold, as a share of its values,
	 * for the save to be that variation with changes.
	 */
	const VARIATION_SHARE = 0.5;

	/**
	 * The keys below which a value is laid over the theme's whole, never merged into it, as
	 * core lays it: each is the last two keys of the value's path.
	 */
	const WHOLE_VALUES = array(
		array( 'background', 'backgroundImage' ),
		array( 'spacing', 'units' ),
	);

	/**
	 * The files a save has brought into the theme, to take out again if the save fails.
	 *
	 * @var string[]
	 */
	private static $imported = array();

	/**
	 * Core's controller for a request this class answers: an update of the active theme's
	 * Global Styles.
	 *
	 * @param WP_REST_Request $request The request.
	 * @param array|mixed     $handler The route's handler.
	 * @return WP_REST_Global_Styles_Controller|null
	 */
	public static function intercepted( $request, $handler ) {
		$callback = is_array( $handler ) && isset( $handler['callback'] ) ? $handler['callback'] : null;
		if ( ! is_array( $callback ) || 2 !== count( $callback ) || ! $callback[0] instanceof WP_REST_Global_Styles_Controller || 'update_item' !== $callback[1] ) {
			return null;
		}

		if ( WP_Theme_JSON_Resolver::get_user_global_styles_post_id() !== (int) $request['id'] ) {
			return null;
		}

		return $callback[0];
	}

	/**
	 * Saves Global Styles into the theme.
	 *
	 * @param WP_REST_Global_Styles_Controller $controller Core's controller.
	 * @param WP_REST_Request                  $request    The request.
	 * @return WP_REST_Response|WP_Error|null Null for a request that is core's to answer: one
	 * that changes neither settings nor styles, and one whose file cannot be written on a
	 * site where nobody has set the switch.
	 */
	public function save( $controller, $request ) {
		$checks = new Pattern_Builder_Global_Styles_Checks();
		$stored = $checks->stored_for( $request );
		if ( null === $stored || is_wp_error( $stored ) ) {
			return $stored;
		}

		// As core hands it back to the editor: every preset under the origin it came from.
		$user = ( new WP_Theme_JSON( $stored, 'custom' ) )->get_raw_data();
		$user = array(
			'settings' => isset( $user['settings'] ) && is_array( $user['settings'] ) ? $user['settings'] : array(),
			'styles'   => isset( $user['styles'] ) && is_array( $user['styles'] ) ? $user['styles'] : array(),
		);

		// Core checks the site's CSS and no block's; a theme file gets no CSS it checked less.
		foreach ( self::leaves( array( 'styles' => $user['styles'] ) ) as $leaf ) {
			if ( 'css' === end( $leaf[0] ) ) {
				$valid = $checks->check_css( $leaf[1] );
				if ( is_wp_error( $valid ) ) {
					return $valid;
				}
			}
		}

		self::$imported = array();

		$plan = self::plan( $user );
		if ( is_wp_error( $plan ) ) {
			self::undo( null );

			// Nobody chose the switch and the file cannot be written: the save is core's, as
			// a template's is on a theme whose folders cannot be.
			if ( Pattern_Builder_Security::is_guard_error( $plan ) && ! in_array( get_option( Pattern_Builder_Save_To_Theme::OPTION, '' ), array( 'yes', 'no' ), true ) ) {
				return null;
			}

			return self::refusal( $plan );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local theme file.
		$original = array( $plan['file'], is_readable( $plan['file'] ) ? file_get_contents( $plan['file'] ) : false );

		if ( null !== $plan['data'] ) {
			$written = Pattern_Builder_Theme_Json::write_file( $plan['file'], $plan['data'], array( get_stylesheet_directory() ), $plan['like'] );
			if ( is_wp_error( $written ) ) {
				self::undo( null );

				return self::refusal( $written );
			}
			Pattern_Builder_Theme_Json::forget();
		}

		$post = self::keep( (int) $request['id'], call_user_func( $plan['post'] ), $request );
		if ( is_wp_error( $post ) ) {
			// A save that failed leaves the theme as it found it.
			self::undo( null !== $plan['data'] ? $original : null );

			return $post;
		}
		Pattern_Builder_Theme_Json::forget();

		$request->set_param( 'context', 'edit' );
		$response = rest_ensure_response( $controller->prepare_item_for_response( $post, $request ) );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$data = $response->get_data();
		if ( null !== $plan['data'] && is_array( $data ) ) {
			$data[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ] = array(
				'path'  => $plan['path'],
				'notes' => array_values( array_unique( $plan['notes'] ) ),
				'files' => array_values( array_unique( $plan['files'] ) ),
			);
			$response->set_data( $data );
			$response->header( Pattern_Builder_Save_To_Theme::RESPONSE_HEADER, $plan['path'] );
		}

		return $response;
	}

	/**
	 * Takes back what a save that failed did to the theme.
	 *
	 * @param array|null $original { path, text or false } for the file the save wrote, to put
	 *                             back as it was; null when it wrote none.
	 * @return void
	 */
	private static function undo( $original ) {
		foreach ( self::$imported as $file ) {
			Pattern_Builder_Security::safe_file_delete( $file, array( get_stylesheet_directory() ) );
		}
		self::$imported = array();

		if ( null !== $original ) {
			if ( false === $original[1] ) {
				Pattern_Builder_Security::safe_file_delete( $original[0], array( get_stylesheet_directory() ) );
			} else {
				Pattern_Builder_Security::safe_file_replace( $original[0], $original[1], array( get_stylesheet_directory() ) );
			}
			Pattern_Builder_Theme_Json::forget();
		}
	}

	/**
	 * A refusal as the editor is to show it: one of the guard's names the switch.
	 *
	 * @param WP_Error $error Why the theme's file was not written.
	 * @return WP_Error
	 */
	private static function refusal( $error ) {
		if ( ! Pattern_Builder_Security::is_guard_error( $error ) ) {
			return $error;
		}

		return new WP_Error(
			$error->get_error_code(),
			sprintf(
				/* translators: %s: why the theme's file could not be written. */
				__( '%s Nothing was saved: Save writes to the theme while “Save to the theme” is on in Pattern Builder’s configuration.', 'pattern-builder' ),
				$error->get_error_message()
			),
			array_merge( (array) $error->get_error_data(), array( 'status' => 403 ) )
		);
	}

	/**
	 * Stores what stays on the site as the site's Global Styles, and fires what core fires
	 * for a save.
	 *
	 * @param int             $id      The Global Styles post.
	 * @param array           $config  { settings, styles } to keep; both empty for nothing.
	 * @param WP_REST_Request $request The request.
	 * @return \WP_Post|WP_Error
	 */
	private static function keep( $id, $config, $request ) {
		$content = array_filter( $config );

		$content['isGlobalStylesUserThemeJSON'] = true;
		$content['version']                     = WP_Theme_JSON::LATEST_SCHEMA;

		$changes = array(
			'ID'           => $id,
			'post_content' => wp_json_encode( $content, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP ),
		);
		if ( is_string( $request['title'] ) ) {
			$changes['post_title'] = $request['title'];
		} elseif ( ! empty( $request['title']['raw'] ) ) {
			$changes['post_title'] = $request['title']['raw'];
		}

		$updated = wp_update_post( wp_slash( $changes ), true );
		if ( is_wp_error( $updated ) ) {
			$updated->add_data( array( 'status' => 500 ) );

			return $updated;
		}

		$post = get_post( $id );

		/** This action is documented in wp-includes/rest-api/endpoints/class-wp-rest-posts-controller.php */
		do_action( 'rest_insert_wp_global_styles', $post, $request, false ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's own action, fired as core fires it.
		/** This action is documented in wp-includes/rest-api/endpoints/class-wp-rest-posts-controller.php */
		do_action( 'rest_after_insert_wp_global_styles', $post, $request, false ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's own action, fired as core fires it.

		return $post;
	}

	/**
	 * What a save does: the file it writes and what the file is to hold, and what stays on
	 * the site.
	 *
	 * @param array $user { settings, styles } as core would store and return them.
	 * @return array|WP_Error {
	 *     path: the file as the theme names it; file: its full path; data: what it is to hold,
	 *     or null when nothing in it changes; like: text whose formatting a new file takes;
	 *     post: a callable giving { settings, styles } to keep on the site, called after the
	 *     write; notes: string[]; files: the font files brought into the theme
	 * }
	 */
	public static function plan( $user ) {
		$variation = self::variation_of( $user );
		$relative  = null === $variation ? 'theme.json' : $variation['relative'];
		$path      = get_stylesheet_directory() . '/' . $relative;

		$guard = Pattern_Builder_Security::guard_theme_write( $path );
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}

		if ( null === $variation ) {
			$base = WP_Theme_JSON_Resolver::get_theme_data( array(), array( 'with_supports' => false ) )->get_raw_data();
			$like = '';
			$file = array(
				'$schema' => 'https://schemas.wp.org/trunk/theme.json',
				'version' => WP_Theme_JSON::LATEST_SCHEMA,
			);
			if ( file_exists( $path ) ) {
				$file = Pattern_Builder_Theme_Json::load( 'theme' );
				if ( is_wp_error( $file ) ) {
					return $file;
				}
			}
		} else {
			$base = $variation['normal'];
			$file = $variation['raw'];
			$like = $variation['text'];
		}

		if ( isset( $file['version'] ) && (int) $file['version'] < 2 ) {
			return new WP_Error(
				'pattern_builder_theme_json_version',
				sprintf(
					/* translators: %s: a file in the theme, e.g. theme.json. */
					__( '%s is written for version 1 of the theme.json schema, where settings have other names, so styles saved now cannot be written into it. Nothing was saved. Bring the file up to version 2 or 3 first.', 'pattern-builder' ),
					$relative
				),
				array( 'status' => 400 )
			);
		}

		$before = $file;
		$folded = self::fold( $file, $user, $base, null !== $variation );
		if ( is_wp_error( $folded ) ) {
			return $folded;
		}

		$kept = $folded['kept'];

		return array(
			'path'  => $relative,
			'file'  => $path,
			'data'  => Pattern_Builder_Json_Text::same( $before, $folded['file'] ) ? null : $folded['file'],
			'like'  => $like,
			'notes' => $folded['notes'],
			'files' => $folded['files'],
			'post'  => static function () use ( $kept, $variation, $path, $user ) {
				if ( null === $variation ) {
					return $kept;
				}

				// The site still uses the variation: its copy is the file as it now reads.
				$now = file_exists( $path ) ? self::read_variation( $path ) : $variation;
				if ( null === $now ) {
					return $user;
				}

				return array(
					'settings' => array_replace_recursive( isset( $now['normal']['settings'] ) ? $now['normal']['settings'] : array(), $kept['settings'] ),
					'styles'   => array_replace_recursive( isset( $now['normal']['styles'] ) ? $now['normal']['styles'] : array(), $kept['styles'] ),
				);
			},
		);
	}

	/**
	 * Lays saved styles over a file's data.
	 *
	 * Over theme.json they are an overlay, as core lays them over the theme: a value the
	 * theme already has is not written, and nothing the styles do not mention is touched.
	 * Over a style variation they are the variation with changes: a value they no longer
	 * hold is removed from the file.
	 *
	 * @param array $file      The file's decoded data.
	 * @param array $user      { settings, styles } as saved.
	 * @param array $base      What the styles were laid over when they were made: the theme's
	 *                         merged data, or the variation as core reads it.
	 * @param bool  $variation Whether the file is a style variation.
	 * @return array|WP_Error { file: the data to write, kept: { settings, styles } that stay
	 * on the site, notes: string[], files: the font files brought into the theme, as the
	 * theme names them }
	 */
	public static function fold( $file, $user, $base, $variation = false ) {
		$kept    = array(
			'settings' => array(),
			'styles'   => array(),
		);
		$notes   = array();
		$files   = array();
		$can_css = current_user_can( 'edit_css' );
		// WordPress filters what a person without this may save, and a value it dropped is not one they removed.
		$can_remove = $variation && current_user_can( 'unfiltered_html' );

		$plain        = $user;
		$user_presets = self::take_presets( $plain );
		$base_plain   = array(
			'settings' => isset( $base['settings'] ) && is_array( $base['settings'] ) ? $base['settings'] : array(),
			'styles'   => isset( $base['styles'] ) && is_array( $base['styles'] ) ? $base['styles'] : array(),
		);
		$base_presets = self::take_presets( $base_plain );

		foreach ( self::leaves( $plain ) as $leaf ) {
			list( $path, $value ) = $leaf;

			if ( 'css' === end( $path ) && ! $can_css ) {
				continue;
			}

			$whole = self::is_whole( $path );
			if ( array() === $value && ! $whole ) {
				continue;
			}

			if ( self::names_this_site( $value ) ) {
				$image = array( 'background', 'backgroundImage' ) === array_slice( $path, -2 ) ? self::import_background( $value ) : null;
				if ( Pattern_Builder_Security::is_guard_error( $image ) ) {
					return $image;
				}
				if ( ! is_array( $image ) ) {
					_wp_array_set( $kept, $path, $value );
					$notes[] = sprintf(
						/* translators: 1: where a value is in Global Styles, e.g. styles.css, 2: an address on this site. */
						__( '%1$s points at this site (%2$s), so it was left in the site’s styles and not written to the theme.', 'pattern-builder' ),
						implode( '.', $path ),
						implode( ', ', self::site_addresses( $value ) )
					);
					continue;
				}
				$value = $image;
			}

			$now = _wp_array_get( $base_plain, $path, null );
			if ( ! $variation && ! $whole && is_array( $value ) && is_array( $now ) && array_is_list( $now ) ) {
				$value = array_replace_recursive( $now, $value );
			}
			if ( Pattern_Builder_Json_Text::same( $value, $now ) ) {
				continue;
			}

			_wp_array_set( $file, $path, $value );
		}

		if ( $can_remove ) {
			foreach ( self::leaves( $base_plain ) as $leaf ) {
				if ( array() !== $leaf[1] && ! self::has_path( $plain, $leaf[0] ) ) {
					$file = self::without_path( $file, $leaf[0] );
				}
			}
		}

		foreach ( $user_presets as $key => $preset ) {
			$path    = $preset['path'];
			$origins = $preset['value'];
			if ( ! $origins || array_is_list( $origins ) ) {
				$origins = array( 'custom' => $origins );
			}

			$was     = isset( $base_presets[ $key ]['value']['theme'] ) && is_array( $base_presets[ $key ]['value']['theme'] ) ? $base_presets[ $key ]['value']['theme'] : array();
			$presets = $was;

			if ( isset( $origins['theme'] ) && is_array( $origins['theme'] ) ) {
				$presets = array();
				foreach ( $origins['theme'] as $entry ) {
					// The theme's own entry names nothing of this site's; one that does was resolved on the way.
					$presets[] = self::names_this_site( $entry ) ? self::entry_of( $was, $entry ) : $entry;
				}
				$presets = array_values( array_filter( $presets ) );
			}

			foreach ( isset( $origins['custom'] ) && is_array( $origins['custom'] ) ? $origins['custom'] : array() as $entry ) {
				$font = 'fontFamilies' === end( $path ) ? Pattern_Builder_Fonts_To_Theme::move( $entry, self::entry_of( $presets, $entry ), array( self::class, 'names_this_site' ) ) : null;
				if ( is_wp_error( $font ) ) {
					return $font;
				}
				if ( null !== $font ) {
					foreach ( $font['files'] as $relative ) {
						self::$imported[] = get_stylesheet_directory() . '/' . $relative;
						$files[]          = $relative;
					}
					$notes = array_merge( $notes, $font['notes'] );
					if ( null !== $font['family'] ) {
						$presets = self::with_entry( $presets, $font['family'] );
					}
					if ( null !== $font['stays'] ) {
						$stays   = _wp_array_get( $kept, array_merge( $path, array( 'custom' ) ), array() );
						$stays[] = $font['stays'];
						_wp_array_set( $kept, array_merge( $path, array( 'custom' ) ), $stays );
					}
					continue;
				}

				if ( self::names_this_site( $entry ) ) {
					$stays   = _wp_array_get( $kept, array_merge( $path, array( 'custom' ) ), array() );
					$stays[] = $entry;
					_wp_array_set( $kept, array_merge( $path, array( 'custom' ) ), $stays );

					$name    = is_array( $entry ) && isset( $entry['name'] ) ? $entry['name'] : ( is_array( $entry ) && isset( $entry['slug'] ) ? $entry['slug'] : '' );
					$notes[] = 'fontFamilies' === end( $path )
						? sprintf(
							/* translators: %s: a font family's name. */
							__( 'The font family “%s” is in this site’s uploads, so it was left in the site’s styles and not written to the theme.', 'pattern-builder' ),
							$name
						)
						: sprintf(
							/* translators: 1: a preset's name, 2: where presets of its kind are in Global Styles. */
							__( '“%1$s” (%2$s) points at this site, so it was left in the site’s styles and not written to the theme.', 'pattern-builder' ),
							$name,
							implode( '.', $path )
						);
					continue;
				}

				$presets = self::with_entry( $presets, $entry );
			}

			if ( isset( $origins['default'] ) ) {
				_wp_array_set( $kept, array_merge( $path, array( 'default' ) ), $origins['default'] );
				$notes[] = sprintf(
					/* translators: %s: where presets of a kind are in Global Styles, e.g. settings.color.palette. */
					__( 'A change to WordPress’s own defaults (%s) was left in the site’s styles: a theme’s file holds the theme’s presets, not WordPress’s.', 'pattern-builder' ),
					implode( '.', $path )
				);
			}

			if ( ! Pattern_Builder_Json_Text::same( $presets, $was ) ) {
				_wp_array_set( $file, $path, self::as_the_file_has_them( $presets, $was, _wp_array_get( $file, $path, null ) ) );
			}
		}

		if ( $can_remove ) {
			foreach ( $base_presets as $key => $preset ) {
				if ( ! isset( $user_presets[ $key ] ) ) {
					$file = self::without_path( $file, $preset['path'] );
				}
			}
		}

		return array(
			'file'  => $file,
			'kept'  => $kept,
			'notes' => $notes,
			'files' => $files,
		);
	}

	/**
	 * Takes the presets out of { settings, styles }: the palette, the font sizes and every
	 * other list core keeps by origin, for the site and for each block.
	 *
	 * @param array $config { settings, styles }; the presets are removed from it.
	 * @return array[] "path.as.text" => { path: string[], value: the list, or lists by origin }
	 */
	private static function take_presets( &$config ) {
		$nodes = array( array( 'settings' ) );
		if ( isset( $config['settings']['blocks'] ) && is_array( $config['settings']['blocks'] ) ) {
			foreach ( array_keys( $config['settings']['blocks'] ) as $block ) {
				$nodes[] = array( 'settings', 'blocks', (string) $block );
			}
		}

		$presets = array();
		foreach ( $nodes as $node ) {
			foreach ( WP_Theme_JSON::PRESETS_METADATA as $metadata ) {
				$path  = array_merge( $node, $metadata['path'] );
				$value = _wp_array_get( $config, $path, null );
				if ( ! is_array( $value ) ) {
					continue;
				}

				$presets[ implode( '.', $path ) ] = array(
					'path'  => $path,
					'value' => $value,
				);
				$config                           = self::without_path( $config, $path, false );
			}
		}

		return $presets;
	}

	/**
	 * The values a tree sets, each with its path: scalars, lists, empty arrays, and the
	 * values core lays over whole.
	 *
	 * @param array $tree A tree.
	 * @param array $path The path so far.
	 * @return array[] Each { path: string[], value }.
	 */
	private static function leaves( $tree, $path = array() ) {
		$leaves = array();

		foreach ( $tree as $key => $value ) {
			$here = array_merge( $path, array( (string) $key ) );
			if ( is_array( $value ) && $value && ! array_is_list( $value ) && ! self::is_whole( $here ) ) {
				$leaves = array_merge( $leaves, self::leaves( $value, $here ) );
			} else {
				$leaves[] = array( $here, $value );
			}
		}

		return $leaves;
	}

	/**
	 * Every scalar in a tree, lists included, as "path" => value. CSS is left out: the
	 * editor joins a variation's to the site's own when the variation is chosen.
	 *
	 * @param mixed  $tree A tree.
	 * @param string $path The path so far.
	 * @return array
	 */
	private static function scalars( $tree, $path = '' ) {
		if ( ! is_array( $tree ) ) {
			return array( $path => $tree );
		}

		$scalars = array();
		foreach ( $tree as $key => $value ) {
			if ( 'css' !== $key ) {
				$scalars += self::scalars( $value, $path . "\n" . $key );
			}
		}

		return $scalars;
	}

	/**
	 * Whether a path names a value core lays over the theme's whole.
	 *
	 * @param string[] $path A path.
	 * @return bool
	 */
	private static function is_whole( $path ) {
		return in_array( array_slice( $path, -2 ), self::WHOLE_VALUES, true );
	}

	/**
	 * Whether a tree has a value at a path.
	 *
	 * @param array    $tree A tree.
	 * @param string[] $path A path.
	 * @return bool
	 */
	private static function has_path( $tree, $path ) {
		foreach ( $path as $key ) {
			if ( ! is_array( $tree ) || ! array_key_exists( $key, $tree ) ) {
				return false;
			}
			$tree = $tree[ $key ];
		}

		return true;
	}

	/**
	 * A tree without the value at a path, and without the objects that emptied.
	 *
	 * @param array    $tree  A tree.
	 * @param string[] $path  A path.
	 * @param bool     $prune Whether an object left empty goes too.
	 * @return array
	 */
	private static function without_path( $tree, $path, $prune = true ) {
		$key = array_shift( $path );
		if ( ! is_array( $tree ) || ! array_key_exists( $key, $tree ) ) {
			return $tree;
		}

		if ( ! $path ) {
			unset( $tree[ $key ] );

			return $tree;
		}

		$tree[ $key ] = self::without_path( $tree[ $key ], $path, $prune );
		if ( $prune && array() === $tree[ $key ] ) {
			unset( $tree[ $key ] );
		}

		return $tree;
	}

	/**
	 * A list of presets with one more: in place of the one of its slug, or at the end.
	 *
	 * @param array[] $presets  Presets.
	 * @param mixed   $entry A preset.
	 * @return array[]
	 */
	private static function with_entry( $presets, $entry ) {
		if ( is_array( $entry ) && isset( $entry['slug'] ) ) {
			foreach ( $presets as $index => $existing ) {
				if ( is_array( $existing ) && isset( $existing['slug'] ) && (string) $existing['slug'] === (string) $entry['slug'] ) {
					$presets[ $index ] = $entry;

					return $presets;
				}
			}
		}

		$presets[] = $entry;

		return $presets;
	}

	/**
	 * The preset in a list that has another's slug.
	 *
	 * @param array[] $presets  Presets.
	 * @param mixed   $entry A preset.
	 * @return array|null
	 */
	private static function entry_of( $presets, $entry ) {
		foreach ( $presets as $existing ) {
			if ( is_array( $entry ) && isset( $entry['slug'], $existing['slug'] ) && (string) $existing['slug'] === (string) $entry['slug'] ) {
				return $existing;
			}
		}

		return null;
	}

	/**
	 * Presets to write, each as the file already writes it when it did not change: core
	 * hands the editor a theme's presets with their names translated and filled in, and a
	 * preset that comes back as it went out is not one to rewrite.
	 *
	 * @param array[] $presets The presets to write.
	 * @param array[] $was  The theme's presets as core read them.
	 * @param mixed   $own  The file's own list, if it has one.
	 * @return array[]
	 */
	private static function as_the_file_has_them( $presets, $was, $own ) {
		if ( ! is_array( $own ) || ! $own || ! array_is_list( $own ) ) {
			return $presets;
		}

		foreach ( $presets as $index => $entry ) {
			$read    = self::entry_of( $was, $entry );
			$written = self::entry_of( $own, $entry );
			if ( null !== $read && null !== $written && Pattern_Builder_Json_Text::same( $read, $entry ) ) {
				$presets[ $index ] = $written;
			}
		}

		return $presets;
	}

	/**
	 * Whether a value holds an address on this site.
	 *
	 * @param mixed $value A value.
	 * @return bool
	 */
	public static function names_this_site( $value ) {
		return array() !== self::site_addresses( $value );
	}

	/**
	 * The addresses on this site a value holds.
	 *
	 * @param mixed $value A value.
	 * @return string[]
	 */
	private static function site_addresses( $value ) {
		if ( is_string( $value ) ) {
			if ( false === strpos( $value, '/' ) ) {
				return array();
			}

			// With its scheme, without it, and from the root: all three are this site's uploads.
			$found  = Pattern_Builder_Site_Data::site_urls( $value );
			$found  = array_merge( $found, Pattern_Builder_Site_Data::site_urls( (string) preg_replace( '#(?<![:\w])//(?=[\w.-]+)#', 'https://', $value ) ) );
			$folder = (string) wp_parse_url( wp_get_upload_dir()['baseurl'], PHP_URL_PATH );
			if ( '' !== $folder && preg_match_all( '#(?<![\w.:/-])' . preg_quote( $folder, '#' ) . '/[^\s"\'<>)\\\\]*#', $value, $matches ) ) {
				$found = array_merge( $found, $matches[0] );
			}

			return array_values( array_unique( $found ) );
		}

		$found = array();
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				$found = array_merge( $found, self::site_addresses( $item ) );
			}
		}

		return array_values( array_unique( $found ) );
	}

	/**
	 * Brings a background image from the media library into the theme.
	 *
	 * @param mixed $image A `background.backgroundImage` value.
	 * @return array|WP_Error|null The value pointing at the theme's copy, a refusal of the
	 * guard's, or null when the image could not be brought in.
	 */
	private static function import_background( $image ) {
		$uploads = wp_get_upload_dir();
		$url     = is_array( $image ) && isset( $image['url'] ) && is_string( $image['url'] ) ? $image['url'] : '';
		$folder  = trailingslashit( (string) wp_parse_url( $uploads['baseurl'], PHP_URL_PATH ) );
		$inside  = (string) wp_parse_url( 0 === strpos( $url, '//' ) ? 'https:' . $url : $url, PHP_URL_PATH );
		if ( '' === $url || '/' === $folder || 0 !== strpos( $inside, $folder ) ) {
			return null;
		}

		$inside = rawurldecode( substr( $inside, strlen( $folder ) ) );
		$file   = trailingslashit( $uploads['basedir'] ) . $inside;
		if ( 0 !== validate_file( $inside ) || ! is_file( $file ) || ! is_readable( $file ) ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file in the uploads folder.
		$stored = Pattern_Builder_Assets::store( basename( $file ), (string) file_get_contents( $file ), 'theme' );
		if ( is_wp_error( $stored ) ) {
			return Pattern_Builder_Security::is_guard_error( $stored ) ? $stored : null;
		}

		self::$imported[] = get_stylesheet_directory() . '/' . $stored['path'];

		$image['url'] = 'file:./' . $stored['path'];
		unset( $image['id'] );

		return $image;
	}

	/**
	 * The style variation the saved styles are, with changes: the one whose values they
	 * mostly hold. A variation of colours alone, or of typography alone, is something added
	 * to a set of styles and never the set itself.
	 *
	 * @param array $user { settings, styles } as saved.
	 * @return array|null What `read_variation()` returns, with `relative` and `own`, or null
	 * when the styles are the theme's own with changes.
	 */
	public static function variation_of( $user ) {
		$held  = self::scalars( $user );
		$best  = null;
		$score = 0;

		foreach ( self::variation_files() as $candidate ) {
			$values = self::scalars(
				array(
					'settings' => isset( $candidate['normal']['settings'] ) ? $candidate['normal']['settings'] : array(),
					'styles'   => isset( $candidate['normal']['styles'] ) ? $candidate['normal']['styles'] : array(),
				)
			);
			if ( ! $values || self::is_partial( $candidate['normal'] ) ) {
				continue;
			}

			$shared = 0;
			foreach ( $values as $path => $value ) {
				if ( array_key_exists( $path, $held ) && $held[ $path ] === $value ) {
					++$shared;
				}
			}

			if ( $shared / count( $values ) > self::VARIATION_SHARE && $shared > $score ) {
				$best  = $candidate;
				$score = $shared;
			}
		}

		return $best;
	}

	/**
	 * Whether a variation is one of colours alone, or of typography and spacing alone, by the
	 * editor's own rule: nothing is left out of it when only those properties are kept.
	 *
	 * @param array $variation A variation as core reads it.
	 * @return bool
	 */
	private static function is_partial( $variation ) {
		$whole = array(
			'settings' => isset( $variation['settings'] ) ? $variation['settings'] : array(),
			'styles'   => isset( $variation['styles'] ) ? $variation['styles'] : array(),
		);

		foreach ( array( array( 'color' ), array( 'typography', 'spacing' ) ) as $properties ) {
			$only = self::only_properties( $whole, $properties ) + array(
				'settings' => array(),
				'styles'   => array(),
			);
			if ( Pattern_Builder_Json_Text::same( $only['settings'], $whole['settings'] ) && Pattern_Builder_Json_Text::same( $only['styles'], $whole['styles'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * A tree with only the values kept under some keys, wherever they are.
	 *
	 * @param array    $tree       A tree.
	 * @param string[] $properties The keys to keep.
	 * @return array
	 */
	private static function only_properties( $tree, $properties ) {
		$kept = array();

		foreach ( $tree as $key => $value ) {
			if ( in_array( (string) $key, $properties, true ) ) {
				$kept[ $key ] = $value;
			} elseif ( is_array( $value ) ) {
				$inner = self::only_properties( $value, $properties );
				if ( $inner ) {
					$kept[ $key ] = $inner;
				}
			}
		}

		return $kept;
	}

	/**
	 * The theme's style variations, read as core reads them: the active theme's, and the
	 * parent's unless the active theme has a file of the same name.
	 *
	 * @return array[] Each what `read_variation()` returns, with `relative`, the file as the
	 * active theme names or would name it, and `own`, whether the active theme has it.
	 */
	private static function variation_files() {
		$found = array();
		$names = array();

		foreach ( array_unique( array( get_stylesheet_directory(), get_template_directory() ) ) as $index => $theme ) {
			$directory = $theme . '/styles';
			if ( ! is_dir( $directory ) ) {
				continue;
			}

			$files = new \RegexIterator( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $directory ) ), '/^.+\.json$/i' );
			$paths = array();
			foreach ( $files as $file ) {
				$paths[] = wp_normalize_path( $file->getPathname() );
			}
			sort( $paths );

			foreach ( $paths as $path ) {
				if ( 0 !== $index && isset( $names[ basename( $path ) ] ) ) {
					continue;
				}

				$variation = self::read_variation( $path );
				if ( null === $variation ) {
					continue;
				}
				if ( 0 === $index ) {
					$names[ basename( $path ) ] = true;
				}

				$variation['relative'] = 'styles' . substr( $path, strlen( wp_normalize_path( $directory ) ) );
				$variation['own']      = 0 === $index;
				$found[]               = $variation;
			}
		}

		return $found;
	}

	/**
	 * One style variation's file.
	 *
	 * @param string $path The file.
	 * @return array|null { text: the file's text, raw: what it decodes to, normal: what core
	 * makes of it for the editor }, or null for a file that is not a style variation of the
	 * whole site's.
	 */
	private static function read_variation( $path ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local theme file.
		$text = is_readable( $path ) ? (string) file_get_contents( $path ) : '';
		$raw  = json_decode( $text, true );
		if ( ! is_array( $raw ) || isset( $raw['blockTypes'] ) ) {
			return null;
		}

		return array(
			'text'   => $text,
			'raw'    => $raw,
			'normal' => ( new WP_Theme_JSON( Pattern_Builder_Theme_Json_Files::translated( $raw ) ) )->get_raw_data(),
		);
	}
}
