<?php
/**
 * Moving the references to a pattern when the pattern changes storage.
 *
 * @package PatternBuilder
 */

namespace TwentyBellows\PatternBuilder;

use WP_Error;

/**
 * Finds every place that names a pattern and points it at the pattern's new address.
 *
 * A theme pattern is placed with `core/pattern` and its slug, a user pattern with
 * `core/block` and its post ID. Converting one into the other changes which of the two can
 * reach it, so everything that placed it has to follow or it renders nothing.
 *
 * A pattern's address is a token, as in `Pattern_Builder_Usage`: `slug:<name>` or `ref:<id>`.
 */
class Pattern_Builder_References {

	/**
	 * How many candidate posts are read per query.
	 */
	const BATCH = 100;

	/**
	 * A void `core/pattern` or `core/block` comment with attributes. A reference is always
	 * void; one written with a closing comment is left alone rather than half rewritten.
	 */
	const REFERENCE = '/<!--\s+wp:(?:core\/)?(pattern|block)\s+(\{.*?\})\s+\/-->/s';

	/**
	 * How a pattern is referenced: by its post ID for a user pattern, by its name otherwise.
	 *
	 * @param Abstract_Pattern $pattern The pattern.
	 * @return string
	 */
	public static function token_of( Abstract_Pattern $pattern ) {
		return 'user' === $pattern->source ? 'ref:' . (int) $pattern->id : 'slug:' . $pattern->name;
	}

	/**
	 * Point every reference to one pattern in a piece of markup at another address.
	 *
	 * The markup is treated as text and only the matching comments change, so PHP in a
	 * pattern file and markup the block parser would not round-trip both survive untouched.
	 * Every other attribute, the slots a place fills among them, moves across as it is.
	 *
	 * @param string $content Block markup, or a pattern file's source.
	 * @param string $from The address to look for.
	 * @param string $to The address to write in its place.
	 * @return string
	 */
	public static function repoint( $content, $from, $to ) {
		if ( ! is_string( $content ) || ! self::might_reference( $content, $from ) ) {
			return $content;
		}

		list( $to_type, $to_value ) = explode( ':', $to, 2 );

		$rewritten = preg_replace_callback(
			self::REFERENCE,
			static function ( $matches ) use ( $from, $to_type, $to_value ) {
				// As objects, so an empty `content` stays `{}` rather than coming back as `[]`.
				$attributes = json_decode( $matches[2] );
				if ( ! $attributes instanceof \stdClass || self::address( $matches[1], $attributes ) !== $from ) {
					return $matches[0];
				}

				$moved = new \stdClass();
				if ( 'ref' === $to_type ) {
					$moved->ref = (int) $to_value;
				} else {
					$moved->slug = $to_value;
				}
				foreach ( get_object_vars( $attributes ) as $key => $value ) {
					if ( 'ref' !== $key && 'slug' !== $key ) {
						$moved->$key = $value;
					}
				}

				return '<!-- wp:' . ( 'ref' === $to_type ? 'block' : 'pattern' ) . ' ' . serialize_block_attributes( $moved ) . ' /-->';
			},
			$content
		);

		return is_string( $rewritten ) ? $rewritten : $content;
	}

	/**
	 * Whether a piece of markup references a pattern.
	 *
	 * @param string $content Block markup, or a pattern file's source.
	 * @param string $token The pattern's address.
	 * @return bool
	 */
	public static function has( $content, $token ) {
		if ( ! is_string( $content ) || ! self::might_reference( $content, $token ) ) {
			return false;
		}

		if ( ! preg_match_all( self::REFERENCE, $content, $matches, PREG_SET_ORDER ) ) {
			return false;
		}

		foreach ( $matches as $match ) {
			$attributes = json_decode( $match[2] );
			if ( $attributes instanceof \stdClass && self::address( $match[1], $attributes ) === $token ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Every place that references a pattern directly.
	 *
	 * @param string $token The pattern's address.
	 * @return array {
	 *     files:   array[] Theme pattern, template and template part files: kind, file, path,
	 *                      and for a file of the parent theme's, theme (its slug).
	 *     plugins: array[] Patterns a plugin registered: name, title.
	 *     posts:   array[] Rows of any post type but revisions: id, title, postType, status.
	 * }
	 */
	public static function places( $token ) {
		return array(
			'files'   => self::files( $token ),
			'plugins' => self::plugin_patterns( $token ),
			'posts'   => self::posts( $token ),
		);
	}

	/**
	 * The places that stop a conversion. For a theme pattern becoming a user pattern: the
	 * ones that would be left pointing at a database ID a theme cannot carry with it (its
	 * own pattern, template and template part files, and its parent's). For a user pattern
	 * becoming a theme pattern: the parent theme's files, which are read and never changed.
	 * Either way: a plugin's patterns, which nothing here can rewrite.
	 *
	 * @param array  $places What places() answered.
	 * @param string $to What the pattern is becoming: "user" or "theme".
	 * @return array[] Each a file or a plugin pattern, as places() describes them, the latter
	 * with kind "plugin-pattern".
	 */
	public static function blockers( array $places, $to = 'user' ) {
		$blockers = 'theme' === $to
			? array_values( array_filter( $places['files'], array( self::class, 'is_parents' ) ) )
			: $places['files'];

		foreach ( $places['plugins'] as $plugin ) {
			$blockers[] = array_merge( array( 'kind' => 'plugin-pattern' ), $plugin );
		}

		return $blockers;
	}

	/**
	 * The refusal for a conversion the theme's own files stand in the way of.
	 *
	 * @param array[] $blockers What blockers() answered.
	 * @param string  $to What the pattern was becoming: "user" or "theme".
	 * @return WP_Error
	 */
	public static function blocked_error( array $blockers, $to = 'user' ) {
		$named = array();
		foreach ( array_slice( $blockers, 0, 5 ) as $blocker ) {
			$named[] = self::name_of( $blocker );
		}
		if ( count( $blockers ) > 5 ) {
			/* translators: %d: how many more places. */
			$named[] = sprintf( __( 'and %d more', 'pattern-builder' ), count( $blockers ) - 5 );
		}

		if ( 'theme' === $to ) {
			return new WP_Error(
				'pattern_builder_unreachable_place',
				sprintf(
					/* translators: %s: the parent theme files and plugin patterns that place the pattern. */
					__( 'This pattern cannot become a theme pattern while these place it: %s. Pattern Builder changes only the active theme’s files, so it cannot move the reference in a parent theme’s file or a plugin’s pattern, which would be left pointing at a pattern that is gone. Those have to change at their source, in the parent theme or the plugin, before this pattern can be converted.', 'pattern-builder' ),
					implode( ', ', $named )
				),
				array(
					'status'   => 409,
					'blockers' => self::without_paths( $blockers ),
				)
			);
		}

		return new WP_Error(
			'pattern_builder_theme_places_pattern',
			sprintf(
				/* translators: %s: the theme files and plugin patterns that place the pattern. */
				__( 'This pattern cannot become a user pattern while the theme places it: %s. A user pattern is reached by its database ID, which a theme file cannot carry to another site. Remove the pattern from the active theme’s files first; a parent theme’s file or a plugin’s pattern has to change at its source.', 'pattern-builder' ),
				implode( ', ', $named )
			),
			array(
				'status'   => 409,
				'blockers' => self::without_paths( $blockers ),
			)
		);
	}

	/**
	 * What a blocker is called in a message: a parent theme's file with its theme, since the
	 * active theme can hold a file of the same path.
	 *
	 * @param array $blocker A file or a plugin pattern.
	 * @return string
	 */
	private static function name_of( array $blocker ) {
		if ( ! isset( $blocker['file'] ) ) {
			return $blocker['name'];
		}

		return self::is_parents( $blocker ) ? $blocker['theme'] . '/' . $blocker['file'] : $blocker['file'];
	}

	/**
	 * Whether a file is the parent theme's, and so one no rewrite reaches.
	 *
	 * @param array $file A file, as places() describes it.
	 * @return bool
	 */
	private static function is_parents( array $file ) {
		return isset( $file['theme'] );
	}

	/**
	 * Whether every file a rewrite would change can be written, asked before the first of
	 * them is.
	 *
	 * @param array[] $files Files, as places() describes them.
	 * @return true|WP_Error The first refusal.
	 */
	public static function guard_files( array $files ) {
		foreach ( $files as $file ) {
			$writable = Pattern_Builder_Security::guard_theme_write( $file['path'] );
			if ( is_wp_error( $writable ) ) {
				return $writable;
			}
		}

		return true;
	}

	/**
	 * How many posts an answer names before it only counts the rest.
	 */
	const NAMED_POSTS = 10;

	/**
	 * How many places there are.
	 *
	 * @param array $places What places() answered.
	 * @return int
	 */
	public static function count_of( array $places ) {
		return count( $places['files'] ) + count( $places['plugins'] ) + count( $places['posts'] );
	}

	/**
	 * A pattern's instances as they leave the server: where it is placed, with no paths and
	 * with only the first posts named. A post the current user may not read is counted and
	 * not named.
	 *
	 * @param array $places What places() answered.
	 * @return array {
	 *     files:     array[] Theme files that place it: kind, file.
	 *     plugins:   array[] Patterns a plugin registered that place it: name, title.
	 *     posts:     array[] The first rows that place it: id, title, postType, status.
	 *     postTotal: int     How many rows in all, named or not.
	 * }
	 */
	public static function instances( array $places ) {
		$named = array();

		foreach ( $places['posts'] as $post ) {
			if ( count( $named ) >= self::NAMED_POSTS ) {
				break;
			}
			if ( current_user_can( 'read_post', $post['id'] ) ) {
				$named[] = $post;
			}
		}

		return array(
			'files'     => self::without_paths( $places['files'] ),
			'plugins'   => $places['plugins'],
			'posts'     => $named,
			'postTotal' => count( $places['posts'] ),
		);
	}

	/**
	 * The refusal for deleting a pattern that is placed somewhere, when the caller has not
	 * said it knows.
	 *
	 * @param array $places What places() answered.
	 * @return WP_Error
	 */
	public static function in_use_error( array $places ) {
		$count = self::count_of( $places );

		return new WP_Error(
			'pattern_builder_pattern_in_use',
			sprintf(
				/* translators: %d: how many places use the pattern. */
				_n(
					'This pattern is used in %d place, which will show nothing once it is deleted. Confirm to delete it anyway.',
					'This pattern is used in %d places, which will show nothing once it is deleted. Confirm to delete it anyway.',
					$count,
					'pattern-builder'
				),
				$count
			),
			array(
				'status'    => 409,
				'instances' => self::instances( $places ),
			)
		);
	}

	/**
	 * Places as they leave the server: without the absolute path a file was found at.
	 *
	 * @param array[] $places Files, or blockers.
	 * @return array[]
	 */
	public static function without_paths( array $places ) {
		return array_map(
			static function ( $place ) {
				unset( $place['path'] );

				return $place;
			},
			$places
		);
	}

	/**
	 * Whether WordPress is filtering what the current request saves into posts, as it does
	 * for a user who may not save unfiltered HTML.
	 *
	 * @return bool
	 */
	public static function filters_saves() {
		return false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
	}

	/**
	 * Runs a write to posts that changes none of their markup but one comment, or none at
	 * all, without WordPress's filters for users who may not save unfiltered HTML, and puts
	 * those filters back as they were, whatever the write did: on when they were on, off
	 * when they were off.
	 *
	 * @param callable $write The write.
	 * @return mixed What the write returned.
	 * @throws \Throwable What the write threw, once the filters are back.
	 */
	public static function unfiltered( callable $write ) {
		$filtered = self::filters_saves();

		kses_remove_filters();
		try {
			return $write();
		} finally {
			if ( $filtered ) {
				kses_init_filters();
			}
		}
	}

	/**
	 * Point every reference to a pattern, in the database and in the active theme's files,
	 * at another address.
	 *
	 * @param string $from The address the pattern had.
	 * @param string $to The address it has now.
	 * @return array|WP_Error { posts: array[], files: array[] } as places() describes them,
	 * holding only what was rewritten; or why nothing was: a parent theme's file holds a
	 * reference no rewrite reaches, or a file could not be written. No row has been touched
	 * then.
	 */
	public static function repoint_everywhere( $from, $to ) {
		$found   = self::files( $from );
		$parents = array_values( array_filter( $found, array( self::class, 'is_parents' ) ) );

		if ( $parents ) {
			$becoming = 0 === strpos( $to, 'ref:' ) ? 'user' : 'theme';

			return self::blocked_error( $parents, $becoming );
		}

		$writable = self::guard_files( $found );
		if ( is_wp_error( $writable ) ) {
			return $writable;
		}

		$files = array();

		// Files first: a write can fail where an update of a row will not, and failing
		// before any row has moved leaves the references agreeing with one another.
		foreach ( $found as $file ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local theme file, read as text.
			$source  = (string) file_get_contents( $file['path'] );
			$written = Pattern_Builder_Security::safe_file_write( $file['path'], self::repoint( $source, $from, $to ), array( get_stylesheet_directory() ) );
			if ( is_wp_error( $written ) ) {
				return $written;
			}

			clearstatcache( true, $file['path'] );
			wp_opcache_invalidate( $file['path'], true );
			$files[] = $file;
		}

		$posts = array();

		// The rewrite is the plugin's, not the current user's: with kses on, a user without
		// unfiltered_html (every administrator on multisite) would have the rest of each
		// post's markup filtered as the price of moving one comment.
		self::unfiltered(
			static function () use ( $from, $to, &$posts ) {
				foreach ( self::posts( $from ) as $post ) {
					$updated = wp_update_post(
						// wp_update_post() takes slashed data, and block attributes are full of backslashes.
						wp_slash(
							array(
								'ID'           => $post['id'],
								'post_content' => self::repoint( (string) get_post_field( 'post_content', $post['id'], 'raw' ), $from, $to ),
							)
						),
						true
					);
					if ( ! is_wp_error( $updated ) ) {
						$posts[] = $post;
					}
				}
			}
		);

		return array(
			'posts' => $posts,
			'files' => $files,
		);
	}

	/**
	 * The address a reference comment names, or '' when it names none.
	 *
	 * @param string    $block "pattern" or "block", from the comment.
	 * @param \stdClass $attributes Its decoded attributes.
	 * @return string
	 */
	private static function address( $block, $attributes ) {
		if ( 'pattern' === $block && isset( $attributes->slug ) && is_string( $attributes->slug ) ) {
			return 'slug:' . trim( $attributes->slug );
		}

		if ( 'block' === $block && isset( $attributes->ref ) && is_scalar( $attributes->ref ) ) {
			return 'ref:' . (int) $attributes->ref;
		}

		return '';
	}

	/**
	 * Cheap test for markup worth running the pattern over.
	 *
	 * @param string $content Markup.
	 * @param string $token An address.
	 * @return bool
	 */
	private static function might_reference( $content, $token ) {
		$block = 0 === strpos( $token, 'ref:' ) ? 'block' : 'pattern';

		return false !== strpos( $content, 'wp:' . $block ) || false !== strpos( $content, 'wp:core/' . $block );
	}

	/**
	 * The theme files that reference a pattern: pattern files, templates and template parts
	 * of the active theme and its parent.
	 *
	 * @param string $token The pattern's address.
	 * @return array[] kind, file (relative to its theme), path, and theme for a parent's.
	 */
	private static function files( $token ) {
		$found = array();

		foreach ( self::theme_files() as $file ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local theme file, read as text.
			if ( self::has( (string) file_get_contents( $file['path'] ), $token ) ) {
				$found[] = $file;
			}
		}

		return $found;
	}

	/**
	 * Every pattern, template and template part file of the active theme and its parent.
	 *
	 * @return array[] kind, file (relative to its theme), path, and theme for a parent's.
	 */
	private static function theme_files() {
		$themes = array( get_stylesheet() => get_stylesheet_directory() );
		if ( get_template_directory() !== get_stylesheet_directory() ) {
			$themes[ get_template() ] = get_template_directory();
		}

		$files = array();
		foreach ( $themes as $theme => $directory ) {
			$template_folders = get_block_theme_folders( $theme );
			$folders          = array(
				'patterns'                            => array( 'pattern', 'php' ),
				$template_folders['wp_template']      => array( 'template', 'html' ),
				$template_folders['wp_template_part'] => array( 'template-part', 'html' ),
			);

			foreach ( $folders as $folder => $kind ) {
				if ( ! is_dir( $directory . '/' . $folder ) ) {
					continue;
				}

				$entries = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $directory . '/' . $folder, \FilesystemIterator::SKIP_DOTS ) );
				foreach ( $entries as $entry ) {
					if ( $entry->isFile() && strtolower( $entry->getExtension() ) === $kind[1] ) {
						$file = array(
							'kind' => $kind[0],
							'file' => substr( wp_normalize_path( $entry->getPathname() ), strlen( wp_normalize_path( $directory ) ) + 1 ),
							'path' => $entry->getPathname(),
						);
						if ( get_stylesheet() !== $theme ) {
							$file['theme'] = $theme;
						}
						$files[] = $file;
					}
				}
			}
		}

		usort(
			$files,
			static function ( $a, $b ) {
				return strcmp( $a['path'], $b['path'] );
			}
		);

		return $files;
	}

	/**
	 * The patterns a plugin registered that reference a pattern, by slug or by post ID.
	 * These are read-only, so they are places a rewrite cannot reach.
	 *
	 * @param string $token The pattern's address.
	 * @return array[] name, title.
	 */
	private static function plugin_patterns( $token ) {
		$found = array();
		$store = new Pattern_File_Store();

		foreach ( $store->get_plugin_patterns() as $pattern ) {
			if ( self::has( (string) $pattern->content, $token ) ) {
				$found[] = array(
					'name'  => (string) $pattern->name,
					'title' => (string) $pattern->title,
				);
			}
		}

		return $found;
	}

	/**
	 * The rows that reference a pattern, in ID order: posts and pages of every type and
	 * status, user patterns, and Site Editor customizations. Revisions are history and stay
	 * as they were written.
	 *
	 * @param string $token The pattern's address.
	 * @return array[] id, title, postType, status.
	 */
	private static function posts( $token ) {
		global $wpdb;

		list( $type, $value ) = explode( ':', $token, 2 );

		// Candidates only: has() confirms each one, so a slug that appears in prose is not a match.
		$needles = 'ref' === $type
			? array( '"ref":' . $value, '"ref": ' . $value, '"ref":"' . $value . '"' )
			: array_unique( array( $value, str_replace( '/', '\\/', $value ) ) );
		$likes   = array();
		foreach ( $needles as $needle ) {
			$likes[] = '%' . $wpdb->esc_like( $needle ) . '%';
		}

		$found   = array();
		$last_id = 0;
		$sql     = "SELECT ID, post_title, post_type, post_status, post_content FROM {$wpdb->posts}
			WHERE ID > %d
			AND post_type <> 'revision'
			AND (" . implode( ' OR ', array_fill( 0, count( $likes ), 'post_content LIKE %s' ) ) . ')
			ORDER BY ID ASC
			LIMIT %d';

		while ( true ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- The SQL is built from placeholders only, and every value goes through prepare(); a LIKE on post_content has no API equivalent.
			$rows = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( array( $last_id ), $likes, array( self::BATCH ) ) ) );

			if ( empty( $rows ) ) {
				break;
			}

			foreach ( $rows as $row ) {
				$last_id = (int) $row->ID;
				if ( self::has( (string) $row->post_content, $token ) ) {
					$found[] = array(
						'id'       => $last_id,
						'title'    => (string) $row->post_title,
						'postType' => (string) $row->post_type,
						'status'   => (string) $row->post_status,
					);
				}
			}

			if ( count( $rows ) < self::BATCH ) {
				break;
			}
		}

		return $found;
	}
}
