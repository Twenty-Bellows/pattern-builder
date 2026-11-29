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
 * Reaches the one cache of the resolver's that `wp_clean_theme_json_cache()` leaves: each
 * theme.json and style variation file as it was first decoded in the request.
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
}
