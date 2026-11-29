<?php
namespace TwentyBellows\PatternBuilder;

/**
 * One-time upgrade from Pattern Builder 1.x to 2.0.
 */
class Pattern_Builder_Migration {
	/**
	 * Option storing the plugin version the database was last migrated to.
	 */
	const VERSION_OPTION = 'pattern_builder_version';

	/**
	 * Option storing the last migration's report.
	 */
	const REPORT_OPTION = 'pattern_builder_migration_report';

	/**
	 * The first version in which a collection's category is declared in the theme rather
	 * than registered by this plugin.
	 */
	const CATEGORIES_IN_THEME = '2.4.0';

	/**
	 * Capabilities v1 granted (including the misspelled grants it checked).
	 */
	const V1_CAPABILITIES = array(
		'read_tbell_pattern_block',
		'edit_tbell_pattern_blocks',
		'delete_tbell_pattern_block',
		'delete_tbell_pattern_blocks',
	);

	/**
	 * Constructor: hooks the upgrade check.
	 */
	public function __construct() {
		add_action( 'admin_init', array( $this, 'maybe_migrate' ) );
		add_action( 'admin_init', array( $this, 'maybe_dismiss_left_files' ) );
		add_action( 'admin_notices', array( $this, 'render_report_notice' ) );
	}

	/**
	 * Runs the migration once per version.
	 *
	 * @return void
	 */
	public function maybe_migrate() {
		$stored = get_option( self::VERSION_OPTION, '0' );

		if ( version_compare( $stored, '2.0.0', '>=' ) ) {
			if ( version_compare( $stored, PATTERN_BUILDER_VERSION, '<' ) ) {
				delete_option( 'pattern_builder_cloud_links' );

				if ( version_compare( $stored, self::CATEGORIES_IN_THEME, '<' ) && ! $this->move_collection_categories() ) {
					return;
				}

				update_option( self::VERSION_OPTION, PATTERN_BUILDER_VERSION );
			}
			return;
		}

		// A screen an administrator opened, not the heartbeat or a background request, and
		// not again within minutes of finding the theme's files could not be written.
		if ( wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}

		if ( ! current_user_can( 'edit_theme_options' ) || get_transient( self::RETRY_TRANSIENT ) ) {
			return;
		}

		$report = $this->migrate();

		// Held back: the version stays where it was, so the upgrade runs again and finishes
		// once the theme's files can be written.
		if ( ! empty( $report['blocked'] ) ) {
			set_transient( self::RETRY_TRANSIENT, 1, 5 * MINUTE_IN_SECONDS );

			$stored = get_option( self::REPORT_OPTION );
			$same   = is_array( $stored ) && array_diff_key( $stored, array( 'time' => 0 ) ) === array_diff_key( $report, array( 'time' => 0 ) );

			if ( ! $same ) {
				update_option( self::REPORT_OPTION, $report, false );
			}

			return;
		}

		update_option( self::REPORT_OPTION, $report, false );
		update_option( self::VERSION_OPTION, PATTERN_BUILDER_VERSION );
	}

	/**
	 * Option holding why the collection categories could not be declared in the theme, and
	 * which they are: { reason: string, categories: slug => title }.
	 */
	const CATEGORIES_OPTION = 'pattern_builder_categories_report';

	/**
	 * The 2.4 step: declares in the active theme the collection categories earlier versions
	 * registered themselves. It writes to the theme, so it runs under the same terms as the
	 * 1.x upgrade: on a screen someone who may edit the theme opened, and held back, with a
	 * notice, for as long as the theme cannot take it.
	 *
	 * @return bool Whether the step is done, and the stored version may move on.
	 */
	private function move_collection_categories() {
		if ( wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}

		if ( ! current_user_can( 'edit_theme_options' ) || get_transient( self::RETRY_TRANSIENT ) ) {
			return false;
		}

		$moved = Pattern_Builder_Cloud::move_collection_categories_into_theme();

		if ( ! is_wp_error( $moved ) ) {
			delete_option( self::CATEGORIES_OPTION );

			return true;
		}

		set_transient( self::RETRY_TRANSIENT, 1, 5 * MINUTE_IN_SECONDS );

		$report = array(
			'reason'     => $moved->get_error_message(),
			'categories' => (array) $moved->get_error_data( 'pattern_builder_categories_pending' ),
		);

		if ( get_option( self::CATEGORIES_OPTION ) !== $report ) {
			update_option( self::CATEGORIES_OPTION, $report, false );
		}

		return false;
	}

	/**
	 * Says that the theme's collection categories still depend on this plugin, and why.
	 *
	 * @return void
	 */
	private function render_categories_notice() {
		$report = get_option( self::CATEGORIES_OPTION );

		if ( ! is_array( $report ) || empty( $report['reason'] ) ) {
			return;
		}

		$named = array();
		foreach ( isset( $report['categories'] ) ? (array) $report['categories'] : array() as $slug => $title ) {
			$named[] = sprintf( '%s (%s)', $title, $slug );
		}

		printf(
			'<div class="notice notice-warning"><p><strong>%s</strong> %s</p></div>',
			esc_html__( 'Pattern Builder:', 'pattern-builder' ),
			esc_html(
				sprintf(
					/* translators: 1: pattern categories, each as "Label (slug)", 2: why they could not be written into the theme. */
					__( 'These pattern categories, which came with collections installed into the theme, are still registered by Pattern Builder and not by the theme, so they would go if the plugin were deactivated: %1$s. Pattern Builder could not declare them in the theme: %2$s It will try again when an administrator opens the dashboard. To do it by hand, register each in the theme’s functions.php with register_block_pattern_category().', 'pattern-builder' ),
					implode( ', ', $named ),
					$report['reason']
				)
			)
		);
	}

	/**
	 * Transient that spaces out the retries of an upgrade that is held back.
	 */
	const RETRY_TRANSIENT = 'pattern_builder_migration_retry';

	/**
	 * Query argument that dismisses the notice naming the parent theme's files.
	 */
	const DISMISS_ARG = 'pattern_builder_dismiss_left_files';

	/**
	 * Records that the notice naming the parent theme's files was dismissed, which only a
	 * person following its link does.
	 *
	 * @return void
	 */
	public function maybe_dismiss_left_files() {
		if ( ! isset( $_GET[ self::DISMISS_ARG ] ) || ! current_user_can( 'edit_theme_options' ) ) {
			return;
		}

		check_admin_referer( self::DISMISS_ARG );

		$report = get_option( self::REPORT_OPTION );
		if ( is_array( $report ) ) {
			$report['left_dismissed'] = true;
			update_option( self::REPORT_OPTION, $report, false );
		}

		if ( wp_safe_redirect( admin_url() ) ) {
			exit;
		}
	}

	/**
	 * Performs the v1 → v2 migration.
	 *
	 * @return array Report of what was rewritten and removed. With `blocked` set, to why,
	 * the upgrade is not finished: files of the active theme's hold references that could
	 * not be rewritten (`blocked_files`, each with its refs, ID => slug), so the mirror posts
	 * that say what to rewrite them to are still there. Post content has been rewritten
	 * either way.
	 */
	public function migrate() {
		global $wpdb;

		$report = array(
			'rewritten_files' => array(),
			'left_files'      => array(),
			'rewritten_posts' => array(),
			'deleted_mirrors' => 0,
			'time'            => time(),
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$mirrors = $wpdb->get_results(
			"SELECT ID, post_name FROM {$wpdb->posts} WHERE post_type = 'tbell_pattern_block'"
		);

		// The mirror rows are the ID -> slug map; read them before anything deletes them.
		$ref_map = array();

		foreach ( $mirrors as $mirror ) {
			$ref_map[ (int) $mirror->ID ] = str_replace( '-x-x-', '/', $mirror->post_name );
		}

		if ( $ref_map ) {
			$plan    = $this->plan_theme_files( $ref_map );
			$blocked = null;

			foreach ( array_keys( $plan['own'] ) as $file ) {
				$writable = Pattern_Builder_Security::guard_theme_write( $file );

				if ( is_wp_error( $writable ) ) {
					$blocked = $writable;
					break;
				}
			}

			// Files before the mirrors go, and only once every one of them can be written.
			foreach ( $blocked ? array() : $plan['own'] as $file => $updated ) {
				$written = Pattern_Builder_Security::safe_file_write( $file, $updated, array( get_stylesheet_directory() . '/patterns' ) );

				if ( is_wp_error( $written ) ) {
					$blocked = $written;
					break;
				}

				$report['rewritten_files'][] = $file;
				unset( $plan['own_refs'][ $file ] );
			}

			// A row needs no file written, and rewriting one twice changes nothing.
			$report['rewritten_posts'] = $this->rewrite_post_content( $ref_map );
			$report['left_files']      = $plan['parent'];

			if ( $blocked ) {
				$report['blocked']       = $blocked->get_error_message();
				$report['blocked_files'] = array();

				foreach ( $plan['own_refs'] as $file => $refs ) {
					$report['blocked_files'][ get_stylesheet() . '/patterns/' . basename( $file ) ] = $refs;
				}

				$this->flush_v1_transients();

				return $report;
			}

			foreach ( array_keys( $ref_map ) as $mirror_id ) {
				if ( wp_delete_post( $mirror_id, true ) ) {
					++$report['deleted_mirrors'];
				}
			}
		}

		$this->remove_v1_capabilities();
		$this->flush_v1_transients();

		return $report;
	}

	/**
	 * Finds the theme pattern files that hold a mirror-post ref, and what each becomes.
	 *
	 * @param array $ref_map Mirror post ID => pattern slug.
	 * @return array {
	 *     own:      array Active theme files to rewrite: path => new contents.
	 *     own_refs: array The refs each of those holds: path => ( ID => slug ).
	 *     parent:   array Parent theme files, which are read and never changed:
	 *                     "{theme}/patterns/{file}" => the refs it holds, ID => slug. A file
	 *                     whose pattern the active theme has its own file for is left out,
	 *                     since that file is the one in use.
	 * }
	 */
	private function plan_theme_files( array $ref_map ) {
		$plan        = array(
			'own'      => array(),
			'own_refs' => array(),
			'parent'   => array(),
		);
		$directories = array( 'own' => get_stylesheet_directory() . '/patterns' );

		if ( get_template_directory() !== get_stylesheet_directory() ) {
			$directories['parent'] = get_template_directory() . '/patterns';
		}

		$overridden = array();
		if ( isset( $directories['parent'] ) ) {
			$store = new Pattern_File_Store();

			foreach ( $store->get_theme_patterns() as $pattern ) {
				$path = $store->get_pattern_filepath( $pattern );

				if ( ! is_wp_error( $path ) && 'active' === Pattern_Builder_Security::theme_of( $path ) ) {
					$overridden[ $pattern->name ] = true;
				}
			}
		}

		// Whose a file is, is which folder it was found in: a folder can be a link elsewhere.
		foreach ( array_filter( $directories, 'is_dir' ) as $whose => $directory ) {
			$files = glob( $directory . '/*.php' );

			foreach ( is_array( $files ) ? $files : array() as $file ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				$contents = file_get_contents( $file );

				if ( false === $contents || false === strpos( $contents, 'wp:block' ) ) {
					continue;
				}

				$updated = $this->rewrite_refs( $contents, $ref_map );

				if ( $updated === $contents ) {
					continue;
				}

				$held = array();
				foreach ( $ref_map as $ref => $slug ) {
					if ( $this->rewrite_refs( $contents, array( $ref => $slug ) ) !== $contents ) {
						$held[ $ref ] = $slug;
					}
				}

				if ( 'own' === $whose ) {
					$plan['own'][ $file ]      = $updated;
					$plan['own_refs'][ $file ] = $held;
				} elseif ( ! isset( $overridden[ trim( get_file_data( $file, array( 'slug' => 'Slug' ) )['slug'] ) ] ) ) {
					$plan['parent'][ get_template() . '/patterns/' . basename( $file ) ] = $held;
				}
			}
		}

		return $plan;
	}

	/**
	 * Files and the references to change in each, in words.
	 *
	 * @param array $files "{theme}/patterns/{file}" => ( ID => slug ).
	 * @return string
	 */
	private static function describe_files( array $files ) {
		$named = array();

		foreach ( $files as $file => $refs ) {
			$moves = array();
			foreach ( (array) $refs as $ref => $slug ) {
				/* translators: 1: a post ID, 2: a pattern slug. */
				$moves[] = sprintf( __( 'wp:block {"ref":%1$d} becomes wp:pattern {"slug":"%2$s"}', 'pattern-builder' ), (int) $ref, $slug );
			}
			$named[] = $file . ' (' . implode( '; ', $moves ) . ')';
		}

		return implode( ', ', $named );
	}

	/**
	 * Rewrites mirror-post refs inside stored post content.
	 *
	 * @param array $ref_map Mirror post ID => pattern slug.
	 * @return int[] IDs of the posts that changed.
	 */
	private function rewrite_post_content( array $ref_map ) {
		global $wpdb;

		$rewritten = array();
		$batch     = 100;
		$last_id   = 0;

		while ( true ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT ID, post_content FROM {$wpdb->posts}
					WHERE ID > %d
					AND post_content LIKE %s
					AND post_type NOT IN ( 'revision', 'tbell_pattern_block' )
					ORDER BY ID ASC
					LIMIT %d",
					$last_id,
					'%<!-- wp:block%',
					$batch
				)
			);

			if ( empty( $rows ) ) {
				break;
			}

			foreach ( $rows as $row ) {
				$last_id = (int) $row->ID;
				$updated = $this->rewrite_refs( $row->post_content, $ref_map );

				if ( $updated === $row->post_content ) {
					continue;
				}

				// wp_update_post() takes slashed data, and block attributes are full of backslashes.
				wp_update_post(
					array(
						'ID'           => $row->ID,
						'post_content' => wp_slash( $updated ),
					)
				);

				$rewritten[] = (int) $row->ID;
			}
		}

		return $rewritten;
	}

	/**
	 * Rewrites every `wp:block` comment whose ref is a mirror post.
	 *
	 * @param string $content Block markup (may contain PHP; treated as text).
	 * @param array  $ref_map Mirror post ID => pattern slug.
	 * @return string The rewritten markup.
	 */
	public function rewrite_refs( $content, array $ref_map ) {
		return preg_replace_callback(
			'/<!--\s*wp:block\s+({.*?})\s*\/?-->/s',
			function ( $matches ) use ( $ref_map ) {
				$attributes = json_decode( $matches[1], true );

				if ( ! is_array( $attributes ) || ! isset( $attributes['ref'] ) ) {
					return $matches[0];
				}

				$ref = (int) $attributes['ref'];

				if ( ! isset( $ref_map[ $ref ] ) ) {
					return $matches[0];
				}

				unset( $attributes['ref'] );
				$attributes = array_merge( array( 'slug' => $ref_map[ $ref ] ), $attributes );

				return '<!-- wp:pattern ' . serialize_block_attributes( $attributes ) . ' /-->';
			},
			$content
		);
	}

	/**
	 * Removes the capabilities v1 granted to roles on activation.
	 *
	 * @return void
	 */
	private function remove_v1_capabilities() {
		foreach ( wp_roles()->role_objects as $role ) {
			foreach ( self::V1_CAPABILITIES as $capability ) {
				if ( $role->has_cap( $capability ) ) {
					$role->remove_cap( $capability );
				}
			}
		}
	}

	/**
	 * Deletes transients other Pattern Builder / companion versions left behind.
	 *
	 * @return void
	 */
	private function flush_v1_transients() {
		Synced_Patterns::flush();

		$theme = wp_get_theme();
		if ( $theme->exists() ) {
			$theme->delete_pattern_cache();
		}
	}

	/**
	 * Shows a one-time summary of what the upgrade changed, and for as long as either holds,
	 * that it is held back or what it left for a person to change.
	 *
	 * @return void
	 */
	public function render_report_notice() {
		if ( ! current_user_can( 'edit_theme_options' ) ) {
			return;
		}

		$this->render_categories_notice();

		$report = get_option( self::REPORT_OPTION );

		if ( ! is_array( $report ) ) {
			return;
		}

		if ( ! empty( $report['blocked'] ) ) {
			printf(
				'<div class="notice notice-warning"><p><strong>%s</strong> %s</p></div>',
				esc_html__( 'Pattern Builder 2.0:', 'pattern-builder' ),
				esc_html(
					sprintf(
						/* translators: 1: why the theme's files cannot be written, 2: the files, each with the references to change in it. */
						__( 'The upgrade from Pattern Builder 1.x is not finished, because it has to rewrite pattern references in the theme’s files and cannot: %1$s It will finish by itself when an administrator opens the dashboard once the files can be written. To do it by hand where the theme is edited and deploy it, these are the changes: %2$s.', 'pattern-builder' ),
						$report['blocked'],
						self::describe_files( isset( $report['blocked_files'] ) ? (array) $report['blocked_files'] : array() )
					)
				)
			);

			return;
		}

		$this->render_left_files_notice( $report );

		if ( ! empty( $report['acknowledged'] ) ) {
			return;
		}

		$changed                = $report['deleted_mirrors'] || $report['rewritten_files'] || $report['rewritten_posts'];
		$report['acknowledged'] = true;
		update_option( self::REPORT_OPTION, $report, false );

		if ( ! $changed ) {
			return;
		}

		printf(
			'<div class="notice notice-success is-dismissible"><p><strong>%s</strong> %s</p></div>',
			esc_html__( 'Pattern Builder 2.0:', 'pattern-builder' ),
			esc_html(
				sprintf(
					/* translators: 1: number of removed mirror posts, 2: number of rewritten posts, 3: number of rewritten files. */
					__( 'Cleaned up %1$d pattern mirror posts and rewrote pattern references in %2$d posts and %3$d theme files. Theme pattern files are now the single source of truth.', 'pattern-builder' ),
					(int) $report['deleted_mirrors'],
					count( (array) $report['rewritten_posts'] ),
					count( (array) $report['rewritten_files'] )
				)
			)
		);
	}

	/**
	 * Names the parent theme's files the upgrade left as they were, and what each reference
	 * in them should become, until someone dismisses it.
	 *
	 * @param array $report The migration's report.
	 * @return void
	 */
	private function render_left_files_notice( array $report ) {
		if ( empty( $report['left_files'] ) || ! empty( $report['left_dismissed'] ) ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p><strong>%s</strong> %s</p><p><a href="%s">%s</a></p></div>',
			esc_html__( 'Pattern Builder 2.0:', 'pattern-builder' ),
			esc_html(
				sprintf(
					/* translators: %s: parent theme files, each with the references to change in it. */
					__( 'These files of the parent theme place a pattern through a mirror post that Pattern Builder 1.x kept and 2.0 has removed, so they show nothing there. Pattern Builder changes only the active theme’s files, so each has to be changed in the parent theme itself, or replaced by a pattern file of the same slug in the active theme, which is used in its place: %s.', 'pattern-builder' ),
					self::describe_files( (array) $report['left_files'] )
				)
			),
			esc_url( wp_nonce_url( admin_url( 'index.php?' . self::DISMISS_ARG . '=1' ), self::DISMISS_ARG ) ),
			esc_html__( 'Dismiss this notice', 'pattern-builder' )
		);
	}
}
