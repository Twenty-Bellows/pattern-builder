<?php
/**
 * Reading and writing the two places a theme.json-shaped config lives.
 *
 * @package PatternBuilder
 */

namespace TwentyBellows\PatternBuilder;

use WP_Error;
use WP_Theme_JSON_Resolver;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The active theme's `theme.json`, or the site's user Global Styles.
 */
class Pattern_Builder_Theme_Json {
	/**
	 * Read the config for a destination.
	 *
	 * @param string $destination "theme" or "user".
	 * @return array|WP_Error theme.json-shaped config.
	 */
	public static function load( $destination ) {
		if ( 'user' === $destination ) {
			$post_id = WP_Theme_JSON_Resolver::get_user_global_styles_post_id();
			if ( ! $post_id ) {
				return self::no_global_styles();
			}

			$post   = get_post( $post_id );
			$config = $post ? json_decode( (string) $post->post_content, true ) : null;
			if ( ! is_array( $config ) ) {
				$config = array();
			}
			$config['version']                     = isset( $config['version'] ) ? $config['version'] : 3;
			$config['isGlobalStylesUserThemeJSON'] = true;

			return $config;
		}

		$path = self::theme_json_path();
		if ( ! file_exists( $path ) ) {
			return new WP_Error(
				'pb_cloud_no_theme_json',
				self::site_styles_need_a_theme_json()
					? self::nowhere_message()
					: __( 'The active theme has no theme.json — write to Site styles instead.', 'pattern-builder' ),
				array( 'status' => 400 )
			);
		}

		$config = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local theme file.
		if ( ! is_array( $config ) ) {
			return new WP_Error( 'pb_cloud_theme_json_invalid', __( 'theme.json could not be parsed.', 'pattern-builder' ), array( 'status' => 500 ) );
		}

		return $config;
	}

	/**
	 * Whether this WordPress keeps Site styles only for a theme that has a theme.json. Before
	 * 7.0 a theme with none has no Global Styles storage at all.
	 *
	 * @return bool
	 */
	public static function site_styles_need_a_theme_json() {
		return version_compare( get_bloginfo( 'version' ), '7.0-alpha', '<' );
	}

	/**
	 * What to say when the theme has no theme.json and this WordPress has no Site styles
	 * without one: neither destination exists, so neither is recommended.
	 *
	 * @return string
	 */
	private static function nowhere_message() {
		return __( 'The active theme has no theme.json, and before WordPress 7.0 a theme without one has no Site styles either, so there is nowhere to write this. Add a theme.json to the theme, or update WordPress to 7.0 or later.', 'pattern-builder' );
	}

	/**
	 * The refusal for a write to Site styles that has nowhere to go.
	 *
	 * @return WP_Error
	 */
	private static function no_global_styles() {
		if ( self::site_styles_need_a_theme_json() && ! file_exists( self::theme_json_path() ) ) {
			return new WP_Error( 'pb_cloud_no_global_styles', self::nowhere_message(), array( 'status' => 400 ) );
		}

		return new WP_Error( 'pb_cloud_no_global_styles', __( 'This site has no Global Styles storage for the active theme.', 'pattern-builder' ), array( 'status' => 500 ) );
	}

	/**
	 * Write a config back to its destination.
	 *
	 * @param string $destination "theme" or "user".
	 * @param array  $config theme.json-shaped config.
	 * @return true|WP_Error
	 */
	public static function save( $destination, $config ) {
		if ( 'user' === $destination ) {
			$post_id = WP_Theme_JSON_Resolver::get_user_global_styles_post_id();
			if ( ! $post_id ) {
				return self::no_global_styles();
			}

			$updated = wp_update_post(
				array(
					'ID'           => $post_id,
					'post_content' => wp_slash( wp_json_encode( $config ) ),
				),
				true
			);

			if ( is_wp_error( $updated ) ) {
				return $updated;
			}
		} else {
			$written = Pattern_Builder_Security::safe_file_write(
				self::theme_json_path(),
				wp_json_encode( $config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n",
				array( get_stylesheet_directory() )
			);
			if ( is_wp_error( $written ) ) {
				return $written;
			}
		}
		// Whatever just changed, the merged data every reader sees is now stale.
		wp_clean_theme_json_cache();

		return true;
	}

	/**
	 * Load a config, hand it to a merger, and write the result back.
	 *
	 * @param string   $destination "theme" or "user".
	 * @param callable $merge Takes the config, returns it changed.
	 * @return true|WP_Error
	 */
	public static function edit( $destination, $merge ) {
		if ( 'user' !== $destination && file_exists( self::theme_json_path() ) ) {
			$writable = Pattern_Builder_Security::guard_theme_write( self::theme_json_path() );
			if ( is_wp_error( $writable ) ) {
				return $writable;
			}
		}

		$config = self::load( $destination );
		if ( is_wp_error( $config ) ) {
			return $config;
		}

		$config = call_user_func( $merge, $config );
		if ( is_wp_error( $config ) ) {
			return $config;
		}

		return self::save( $destination, $config );
	}

	/**
	 * Where the active theme's theme.json lives.
	 *
	 * @return string
	 */
	public static function theme_json_path() {
		return get_stylesheet_directory() . '/theme.json';
	}
}
