<?php
/**
 * Plugin Name: Pattern Builder browser test helper
 * Description: Lets the browser tests ask the site its version, read or write a file of the active theme, list the posts of a type, read the debug log, have the theme refuse writes, and put the theme and the database back. Installed on the test sites only: by tests/e2e/wp-env/*.json and by bin/sqlite-site.sh.
 *
 * The theme the tests run against is a copy of the fixture theme in
 * tests/e2e/fixtures, made here, so a test that saves a theme pattern writes
 * into the site and never into the working tree.
 *
 * Everything here deletes or discloses, so none of it is reachable unless the
 * site says twice that it is a test site.
 */

namespace TwentyBellows\PatternBuilder\E2E;

/**
 * Whether this is a site the helper may act on.
 *
 * @return bool Whether it is a local site whose config names it a test site.
 */
function is_test_site(): bool {
	return defined( 'PATTERN_BUILDER_E2E' ) && true === PATTERN_BUILDER_E2E && 'local' === wp_get_environment_type();
}

const REST_NAMESPACE = 'pattern-builder-e2e/v1';
const THEME          = 'simple-theme';

/**
 * Where the untouched fixture theme is mounted or linked.
 *
 * @return string Absolute path, without a trailing slash.
 */
function fixture_theme_dir(): string {
	return WP_CONTENT_DIR . '/e2e-fixtures/' . THEME;
}

/**
 * Where the copy the site runs on lives.
 *
 * @return string Absolute path, without a trailing slash.
 */
function site_theme_dir(): string {
	return get_theme_root() . '/' . THEME;
}

/**
 * The debug log WP_DEBUG_LOG writes to.
 *
 * @return string Absolute path.
 */
function debug_log_path(): string {
	return is_string( WP_DEBUG_LOG ) ? WP_DEBUG_LOG : WP_CONTENT_DIR . '/debug.log';
}

/**
 * Deletes a directory and everything in it.
 *
 * @param string $dir Absolute path.
 */
function remove_dir( string $dir ): void {
	if ( ! is_dir( $dir ) || is_link( $dir ) ) {
		if ( file_exists( $dir ) || is_link( $dir ) ) {
			unlink( $dir );
		}
		return;
	}
	foreach ( array_diff( scandir( $dir ), array( '.', '..' ) ) as $entry ) {
		remove_dir( $dir . '/' . $entry );
	}
	rmdir( $dir );
}

/**
 * Copies a directory and everything in it.
 *
 * @param string $from Absolute path of the source.
 * @param string $to   Absolute path of the copy.
 */
function copy_dir( string $from, string $to ): void {
	mkdir( $to, 0755, true );
	foreach ( array_diff( scandir( $from ), array( '.', '..' ) ) as $entry ) {
		if ( is_dir( $from . '/' . $entry ) ) {
			copy_dir( $from . '/' . $entry, $to . '/' . $entry );
		} else {
			copy( $from . '/' . $entry, $to . '/' . $entry );
			// A pattern file is PHP, and an opcode cache would go on serving the one just replaced.
			if ( function_exists( 'opcache_invalidate' ) ) {
				@opcache_invalidate( $to . '/' . $entry, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
		}
	}
}

/**
 * Puts the site back to where every test starts.
 *
 * - The theme: a fresh copy of the fixture, active, with no theme mods.
 * - Content: no posts of any type — which takes global styles, template and
 *   template part customizations, font families, navigation menus and user
 *   patterns with it — no terms, no uploads, no user but the first.
 * - Settings: `/%postname%/` permalinks, none of Pattern Builder's stored state
 *   but telemetry declined, the editor's welcome guides off.
 * - An empty debug log.
 *
 * Any other option a test changes stays changed.
 *
 * @return true|\WP_Error True, or the reason the site was left alone.
 */
function reset_site() {
	global $wpdb, $wp_rewrite;

	if ( ! is_test_site() ) {
		return new \WP_Error( 'e2e_not_a_test_site', 'Not a local site with PATTERN_BUILDER_E2E defined true.', array( 'status' => 403 ) );
	}
	if ( ! is_dir( fixture_theme_dir() ) ) {
		return new \WP_Error( 'e2e_no_fixture', 'No fixture theme at ' . fixture_theme_dir(), array( 'status' => 500 ) );
	}

	make_writable( site_theme_dir() );
	remove_dir( site_theme_dir() );
	copy_dir( fixture_theme_dir(), site_theme_dir() );
	clearstatcache();
	wp_clean_themes_cache();
	if ( get_stylesheet() !== THEME ) {
		switch_theme( THEME );
	}
	remove_theme_mods();

	foreach ( $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type != 'revision'" ) as $post_id ) {
		wp_delete_post( (int) $post_id, true );
	}
	foreach ( get_taxonomies() as $taxonomy ) {
		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'fields'     => 'ids',
			)
		);
		foreach ( is_array( $terms ) ? $terms : array() as $term_id ) {
			// The default category is refused, which is right: it stays.
			wp_delete_term( (int) $term_id, $taxonomy );
		}
	}

	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ( get_users( array( 'fields' => 'ID' ) ) as $user_id ) {
		if ( 1 !== (int) $user_id ) {
			wp_delete_user( (int) $user_id );
		}
	}

	$uploads = wp_get_upload_dir()['basedir'];
	if ( is_dir( $uploads ) && 0 === strpos( $uploads, WP_CONTENT_DIR . '/' ) ) {
		foreach ( array_diff( scandir( $uploads ), array( '.', '..' ) ) as $entry ) {
			remove_dir( $uploads . '/' . $entry );
		}
	}

	foreach ( $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'pattern\_builder\_%' OR option_name LIKE '\_transient\_%' OR option_name LIKE '\_site\_transient\_%'" ) as $option ) {
		if ( 'pattern_builder_version' !== $option ) {
			delete_option( $option );
		}
	}
	$wpdb->query( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE '%pattern\_builder\_%'" );
	wp_cache_flush();

	// wp-env and bin/sqlite-site.sh install with different permalinks; the tests see one.
	$wp_rewrite->set_permalink_structure( '/%postname%/' );
	flush_rewrite_rules( false );

	// Answered, and with no: a test site reports nothing, and the question is a modal over the screen.
	if ( class_exists( '\\TwentyBellows\\PatternBuilder\\Pattern_Builder_Telemetry' ) ) {
		\TwentyBellows\PatternBuilder\Pattern_Builder_Telemetry::set_consent( false );
	}

	update_user_meta(
		1,
		$wpdb->get_blog_prefix() . 'persisted_preferences',
		array(
			'core'           => array( 'enableChoosePatternModal' => false ),
			'core/edit-post' => array( 'welcomeGuide' => false ),
			'core/edit-site' => array(
				'welcomeGuide'         => false,
				'welcomeGuideStyles'   => false,
				'welcomeGuidePage'     => false,
				'welcomeGuideTemplate' => false,
			),
			'_modified'      => gmdate( 'c' ),
		)
	);

	file_put_contents( debug_log_path(), '' );

	return true;
}

/**
 * A custom field of posts for the tests to connect a block's attribute to. A stock site
 * registers none that the editor offers.
 */
add_action(
	'init',
	static function () {
		if ( ! is_test_site() ) {
			return;
		}

		register_post_meta(
			'post',
			'pattern_builder_e2e_subtitle',
			array(
				'label'        => 'Subtitle',
				'type'         => 'string',
				'single'       => true,
				'show_in_rest' => true,
			)
		);
	}
);

/**
 * The option that, while set, has the site carry a pattern a plugin registered. A reset
 * deletes it with the plugin's own options.
 */
const PLUGIN_PATTERN_OPTION = 'pattern_builder_e2e_plugin_pattern';

add_action(
	'init',
	static function () {
		if ( ! is_test_site() || ! get_option( PLUGIN_PATTERN_OPTION ) ) {
			return;
		}

		register_block_pattern(
			'e2e-plugin/banner',
			array(
				'title'       => 'Plugin Banner',
				'description' => 'A pattern something other than the theme registered.',
				'content'     => '<!-- wp:paragraph --><p>From a plugin</p><!-- /wp:paragraph -->',
				'inserter'    => 'hidden' !== get_option( PLUGIN_PATTERN_OPTION ),
			)
		);
	}
);

/**
 * Gives the owner write permission on a directory and everything in it again, so a theme
 * copy a test made read-only can be removed.
 *
 * @param string $dir Absolute path.
 */
function make_writable( string $dir ): void {
	if ( ! is_dir( $dir ) || is_link( $dir ) ) {
		return;
	}
	chmod( $dir, 0755 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
	foreach ( array_diff( scandir( $dir ), array( '.', '..' ) ) as $entry ) {
		$path = $dir . '/' . $entry;
		if ( is_dir( $path ) && ! is_link( $path ) ) {
			make_writable( $path );
		} elseif ( is_file( $path ) ) {
			chmod( $path, 0644 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		}
	}
}

/**
 * Takes write permission away from a directory and everything in it.
 *
 * @param string $dir Absolute path.
 */
function make_read_only( string $dir ): void {
	foreach ( array_diff( scandir( $dir ), array( '.', '..' ) ) as $entry ) {
		$path = $dir . '/' . $entry;
		if ( is_dir( $path ) && ! is_link( $path ) ) {
			make_read_only( $path );
		} elseif ( is_file( $path ) ) {
			chmod( $path, 0444 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		}
	}
	chmod( $dir, 0555 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
}

/**
 * Whether the site's PHP runs as root, which writes a file however read-only it is.
 * Without the posix extension it is asked of a read-only file of its own.
 *
 * @return bool
 */
function runs_as_root(): bool {
	if ( function_exists( 'posix_geteuid' ) ) {
		return 0 === posix_geteuid();
	}

	$probe = tempnam( get_temp_dir(), 'pattern-builder-e2e-root' );
	chmod( $probe, 0444 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
	clearstatcache();
	$root = is_writable( $probe ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
	wp_delete_file( $probe );

	return $root;
}

/**
 * The option that, while set, has the site allow no file changes, as `DISALLOW_FILE_MODS`
 * does. A reset deletes it with the plugin's own options.
 */
const FILE_MODS_OPTION = 'pattern_builder_e2e_file_mods';

add_filter(
	'file_mod_allowed',
	static function ( $allowed ) {
		return is_test_site() && get_option( FILE_MODS_OPTION ) ? false : $allowed;
	}
);

/**
 * The option that, while set, has the site answer for patternbuilderwp.com itself. A reset
 * deletes it with the plugin's own options, and the connection with the plugin's user meta.
 */
const CLOUD_OPTION = 'pattern_builder_e2e_cloud';

/**
 * What the stand-in service answers: an account with nothing in it yet.
 *
 * @param string $route The service route asked for, below `/pbwp/v1`.
 * @return array|null The answer, or null for a route the stand-in does not have.
 */
function cloud_answer( string $route ) {
	$personal = array(
		'id'       => 1,
		'title'    => 'Personal',
		'slug'     => 'personal',
		'personal' => true,
		'count'    => 0,
	);

	switch ( $route ) {
		case '/me':
			return array(
				'account'      => array(
					'name'     => 'E2E Account',
					'handle'   => 'e2e',
					'verified' => true,
				),
				'tier'         => 'free',
				'entitlements' => array(
					'can_create_collections' => false,
					'can_publish'            => false,
				),
				'personal'     => array(
					'count' => 0,
					'cap'   => 25,
				),
			);
		case '/library/collections':
			return array( $personal );
		case '/library/patterns':
		case '/directory/collections':
		case '/directory/patterns':
			return array(
				'items' => array(),
				'pages' => 1,
			);
	}

	return null;
}

add_filter(
	'pre_http_request',
	static function ( $response, $args, $url ) {
		if ( ! is_test_site() || ! get_option( CLOUD_OPTION ) || ! class_exists( '\\TwentyBellows\\PatternBuilder\\Pattern_Builder_Cloud' ) ) {
			return $response;
		}

		$service = \TwentyBellows\PatternBuilder\Pattern_Builder_Cloud::service_url();
		if ( 0 !== strpos( $url, $service . '/' ) ) {
			return $response;
		}

		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$route  = substr( (string) ( $query['rest_route'] ?? '' ), strlen( '/pbwp/v1' ) );
		$answer = cloud_answer( $route );

		return array(
			'headers'  => array(),
			'body'     => wp_json_encode( null === $answer ? array( 'message' => 'The stand-in service has no ' . $route ) : $answer ),
			'response' => array(
				'code'    => null === $answer ? 404 : 200,
				'message' => null === $answer ? 'Not Found' : 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	},
	10,
	3
);

add_action(
	'rest_api_init',
	static function () {
		if ( ! is_test_site() ) {
			return;
		}

		$admin_only = static function () {
			return current_user_can( 'manage_options' );
		};

		register_rest_route(
			REST_NAMESPACE,
			'/plugin-pattern',
			array(
				'methods'             => 'POST',
				'permission_callback' => $admin_only,
				'args'                => array(
					'inserter' => array(
						'type'    => 'boolean',
						'default' => true,
					),
				),
				'callback'            => static function ( \WP_REST_Request $request ) {
					update_option( PLUGIN_PATTERN_OPTION, $request['inserter'] ? 'shown' : 'hidden' );
					return array( 'name' => 'e2e-plugin/banner' );
				},
			)
		);

		register_rest_route(
			REST_NAMESPACE,
			'/theme-writes',
			array(
				'methods'             => 'POST',
				'permission_callback' => $admin_only,
				'args'                => array(
					'blocked' => array(
						'type'     => 'string',
						'enum'     => array( 'file-mods', 'read-only' ),
						'required' => true,
					),
				),
				'callback'            => static function ( \WP_REST_Request $request ) {
					if ( 'file-mods' === $request['blocked'] ) {
						update_option( FILE_MODS_OPTION, 1 );
					} elseif ( 'read-only' === $request['blocked'] ) {
						make_read_only( site_theme_dir() );
						clearstatcache();
					} else {
						return new \WP_Error( 'rest_invalid_param', 'blocked is file-mods or read-only.', array( 'status' => 400 ) );
					}
					return array( 'blocked' => $request['blocked'] );
				},
			)
		);

		register_rest_route(
			REST_NAMESPACE,
			'/cloud-account',
			array(
				'methods'             => 'POST',
				'permission_callback' => $admin_only,
				'callback'            => static function () {
					update_option( CLOUD_OPTION, 1 );
					update_user_meta( get_current_user_id(), \TwentyBellows\PatternBuilder\Pattern_Builder_Cloud::META_TOKEN, 'e2e-token' );
					return array( 'connected' => true );
				},
			)
		);

		register_rest_route(
			REST_NAMESPACE,
			'/site',
			array(
				'methods'             => 'GET',
				'permission_callback' => $admin_only,
				'callback'            => static function () {
					return array(
						'wp_version' => get_bloginfo( 'version' ),
						'theme'      => get_stylesheet(),
						'root'       => runs_as_root(),
					);
				},
			)
		);

		register_rest_route(
			REST_NAMESPACE,
			'/reset',
			array(
				'methods'             => 'POST',
				'permission_callback' => $admin_only,
				'callback'            => static function () {
					$done = reset_site();
					return is_wp_error( $done ) ? $done : array( 'reset' => true );
				},
			)
		);

		register_rest_route(
			REST_NAMESPACE,
			'/theme-file',
			array(
				'methods'             => 'GET',
				'permission_callback' => $admin_only,
				'args'                => array(
					'path' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
				'callback'            => static function ( \WP_REST_Request $request ) {
					$path = (string) $request['path'];
					if ( 0 !== validate_file( $path ) ) {
						return new \WP_Error( 'e2e_bad_path', 'A path inside the theme, please.', array( 'status' => 400 ) );
					}
					clearstatcache();
					$file = get_stylesheet_directory() . '/' . ltrim( $path, '/' );
					return array(
						'exists'  => is_file( $file ),
						'content' => is_file( $file ) ? file_get_contents( $file ) : null,
					);
				},
			)
		);

		register_rest_route(
			REST_NAMESPACE,
			'/theme-file',
			array(
				'methods'             => 'POST',
				'permission_callback' => $admin_only,
				'args'                => array(
					'path'    => array(
						'type'     => 'string',
						'required' => true,
					),
					'content' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
				'callback'            => static function ( \WP_REST_Request $request ) {
					$path = ltrim( (string) $request['path'], '/' );
					if ( 0 !== validate_file( $path ) || ! preg_match( '#^(?:(?:patterns|parts|templates)/[^/]+\.(?:php|html)|theme\.json|styles/(?:[^/]+/)?[^/]+\.json)$#', $path ) ) {
						return new \WP_Error( 'e2e_bad_path', 'A pattern, part, template, theme.json or styles file of the theme, please.', array( 'status' => 400 ) );
					}
					$file = site_theme_dir() . '/' . $path;
					wp_mkdir_p( dirname( $file ) );
					file_put_contents( $file, (string) $request['content'] );
					// Git only writes the file. Its cached opcodes are dropped too, so the next request
					// runs the new file, as a server that checks its files' times would once it looks.
					if ( function_exists( 'opcache_invalidate' ) ) {
						@opcache_invalidate( $file, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					}
					// WordPress remembers which pattern files a theme has.
					wp_get_theme()->delete_pattern_cache();
					wp_clean_theme_json_cache();
					return array( 'written' => true );
				},
			)
		);

		register_rest_route(
			REST_NAMESPACE,
			'/theme-files',
			array(
				'methods'             => 'GET',
				'permission_callback' => $admin_only,
				'callback'            => static function () {
					clearstatcache();
					$root  = get_stylesheet_directory();
					$files = array();
					foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
						$files[] = substr( $file->getPathname(), strlen( $root ) + 1 );
					}
					sort( $files );
					return $files;
				},
			)
		);

		register_rest_route(
			REST_NAMESPACE,
			'/posts',
			array(
				'methods'             => 'GET',
				'permission_callback' => $admin_only,
				'args'                => array(
					'type' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
				'callback'            => static function ( \WP_REST_Request $request ) {
					$posts = get_posts(
						array(
							'post_type'   => (string) $request['type'],
							'post_status' => 'any',
							'numberposts' => -1,
						)
					);
					return array_map(
						static function ( $post ) {
							return array(
								'id'     => $post->ID,
								'name'   => $post->post_name,
								'status' => $post->post_status,
							);
						},
						$posts
					);
				},
			)
		);

		register_rest_route(
			REST_NAMESPACE,
			'/debug-log',
			array(
				'methods'             => 'GET',
				'permission_callback' => $admin_only,
				'callback'            => static function () {
					$log = debug_log_path();
					return array( 'content' => is_file( $log ) ? file_get_contents( $log ) : '' );
				},
			)
		);
	}
);
