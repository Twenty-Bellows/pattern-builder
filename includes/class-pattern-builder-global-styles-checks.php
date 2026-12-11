<?php
/**
 * Core's own checks of a Global Styles save, without the save.
 *
 * @package PatternBuilder
 */

namespace TwentyBellows\PatternBuilder;

use WP_Error;
use WP_REST_Global_Styles_Controller;
use WP_REST_Request;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reaches what core's Global Styles controller does to a request before it stores it.
 */
class Pattern_Builder_Global_Styles_Checks extends WP_REST_Global_Styles_Controller {
	/**
	 * What core would store for a request: its validation run, the settings or styles the
	 * request left out taken from what is stored, and the result filtered as every post's
	 * content is on its way into the database, which is where WordPress takes out what the
	 * person saving may not write.
	 *
	 * @param WP_REST_Request $request A request to update Global Styles.
	 * @return array|WP_Error|null The config, core's refusal, or null when the request
	 * changes neither settings nor styles.
	 */
	public function stored_for( $request ) {
		$prepared = $this->prepare_item_for_database( $request );
		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}
		if ( ! isset( $prepared->post_content ) ) {
			return null;
		}

		$content = wp_unslash( apply_filters( 'content_save_pre', wp_slash( $prepared->post_content ) ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's own filter, run as core runs it.
		$config  = json_decode( (string) $content, true );

		return is_array( $config ) ? $config : array();
	}

	/**
	 * Core's check of a piece of custom CSS.
	 *
	 * @param mixed $css The CSS.
	 * @return true|WP_Error
	 */
	public function check_css( $css ) {
		return $this->validate_custom_css( $css );
	}
}
