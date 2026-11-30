<?php
/**
 * The JSON files WordPress has decoded and keeps.
 *
 * @package PatternBuilder
 */

namespace TwentyBellows\PatternBuilder;

use WP_Theme_JSON_Resolver;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reaches two things of the resolver's it keeps to itself: the one cache that
 * `wp_clean_theme_json_cache()` leaves, which is each theme.json and style variation file as
 * it was first decoded in the request, and the translation of a file's strings.
 */
class Pattern_Builder_Theme_Json_Files extends WP_Theme_JSON_Resolver {
	/**
	 * Forget every decoded file, so the next read of one is from disk.
	 *
	 * @return void
	 */
	public static function forget() {
		static::$theme_json_file_cache = array();
	}

	/**
	 * A decoded file as WordPress hands it to the editor: its translatable strings in the
	 * site's language.
	 *
	 * @param array $decoded A decoded theme.json or style variation file.
	 * @return array
	 */
	public static function translated( $decoded ) {
		return static::translate( $decoded, wp_get_theme()->get( 'TextDomain' ) );
	}
}
