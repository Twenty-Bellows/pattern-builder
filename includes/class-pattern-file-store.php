<?php
// phpcs:disable WordPress.NamingConventions.ValidVariableName -- camelCase properties intentionally mirror the JS AbstractPattern class.

namespace TwentyBellows\PatternBuilder;

use WP_Error;
use WP_Query;

require_once __DIR__ . '/class-pattern-builder-abstract-pattern.php';
require_once __DIR__ . '/class-pattern-builder-localization.php';
require_once __DIR__ . '/class-pattern-builder-security.php';
require_once ABSPATH . 'wp-admin/includes/file.php';

/**
 * Reads and writes block patterns.
 */
class Pattern_File_Store {
	/**
	 * Post meta holding a user pattern's attribution — the same thing the `Origin:` header
	 * holds for a theme pattern (D38).
	 */
	const META_ORIGIN = 'pattern_builder_origin';

	/**
	 * Post meta holding the name of a user pattern's copy on the cloud — the same thing the
	 * `Cloud:` header holds for a theme pattern.
	 */
	const META_CLOUD = 'pattern_builder_cloud';

	/**
	 * Returns all patterns found as PHP files in the active theme's and the parent theme's
	 * `patterns/` directories.
	 *
	 * @return Abstract_Pattern[]
	 */
	public function get_theme_patterns() {
		$patterns = array();
		$seen     = array();

		foreach ( $this->get_pattern_directories() as $directory ) {
			foreach ( $this->pattern_files_in( $directory ) as $pattern_file ) {
				$pattern = Abstract_Pattern::from_file( $pattern_file );

				if ( '' === $pattern->name || isset( $seen[ $pattern->name ] ) ) {
					continue;
				}

				$seen[ $pattern->name ] = true;
				$patterns[]             = $pattern;
			}
		}

		return $patterns;
	}

	/**
	 * The slugs of the theme's patterns, read from the file headers alone: no pattern file is
	 * run, so it costs a list what `get_theme_patterns()` costs a render.
	 *
	 * @return string[] Slugs, in the order `get_theme_patterns()` lists them.
	 */
	public function get_theme_pattern_slugs() {
		return array_map( 'strval', array_keys( $this->theme_pattern_slugs() ) );
	}

	/**
	 * Every pattern file under a directory, however deep.
	 *
	 * @param string $directory Directory to scan.
	 * @return string[] Absolute file paths.
	 */
	private function pattern_files_in( $directory ) {
		$files = glob( $directory . '/*.php' );
		$files = is_array( $files ) ? $files : array();
		sort( $files );

		$subdirectories = glob( $directory . '/*', GLOB_ONLYDIR );
		if ( is_array( $subdirectories ) ) {
			sort( $subdirectories );
			foreach ( $subdirectories as $subdirectory ) {
				$files = array_merge( $files, $this->pattern_files_in( $subdirectory ) );
			}
		}

		return $files;
	}

	/**
	 * Finds a single theme pattern by its namespaced name.
	 *
	 * @param string $name Pattern name (e.g. "theme-slug/pattern-name").
	 * @return Abstract_Pattern|null
	 */
	public function find_theme_pattern( $name ) {
		foreach ( $this->get_theme_patterns() as $pattern ) {
			if ( $pattern->name === $name ) {
				return $pattern;
			}
		}

		return null;
	}

	/**
	 * Returns all user patterns (wp_block posts) from the database.
	 *
	 * @return Abstract_Pattern[]
	 */
	public function get_user_patterns(): array {
		$query = new WP_Query(
			array(
				'post_type'      => 'wp_block',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'no_found_rows'  => true,
			)
		);

		$patterns = array();

		foreach ( $query->posts as $post ) {
			$patterns[] = Abstract_Pattern::from_post( $post );
		}

		return $patterns;
	}

	/**
	 * Every pattern registered in PHP by something other than this site's own theme — what
	 * the browse page files under Plugin. Read-only: there is no file to write and no row to
	 * update, so a copy is the only way to change one.
	 *
	 * @return Abstract_Pattern[]
	 */
	public function get_plugin_patterns() {
		$theme_slugs = $this->theme_pattern_slugs();
		$patterns    = array();

		foreach ( \WP_Block_Patterns_Registry::get_instance()->get_all_registered() as $registered ) {
			$name = (string) ( $registered['name'] ?? '' );

			if ( '' === $name || isset( $theme_slugs[ $name ] ) || self::is_wordpress_own( $registered ) ) {
				continue;
			}

			$patterns[] = Abstract_Pattern::from_registered( $registered, self::plugin_label( $name ) );
		}

		return $patterns;
	}

	/**
	 * Finds a single plugin pattern by its registered name.
	 *
	 * @param string $name Pattern name including namespace.
	 * @return Abstract_Pattern|null
	 */
	public function find_plugin_pattern( $name ) {
		$name       = (string) $name;
		$registered = \WP_Block_Patterns_Registry::get_instance()->get_registered( $name );

		if ( ! is_array( $registered ) || self::is_wordpress_own( $registered ) || isset( $this->theme_pattern_slugs()[ $name ] ) ) {
			return null;
		}

		return Abstract_Pattern::from_registered( $registered, self::plugin_label( $name ) );
	}

	/**
	 * Whether a registered pattern is one WordPress itself put there — a core pattern or one
	 * fetched from the pattern directory. Core is the only thing that sets `source`; a
	 * pattern a theme or plugin registered carries none.
	 *
	 * @param array $registered The pattern as the registry reports it.
	 * @return bool
	 */
	public static function is_wordpress_own( array $registered ) {
		$source = (string) ( $registered['source'] ?? '' );

		return 'core' === $source || 0 === strpos( $source, 'pattern-directory' );
	}

	/**
	 * The slugs the theme's own pattern files claim, as a lookup.
	 *
	 * The registry cannot be asked which of its entries came from the theme: resolving a
	 * pattern's content unsets the `filePath` that would say so, so by the second time
	 * anything looks it is gone. So the files are read — the same directories everything else
	 * here reads, which is what keeps this honest while a lab theme is worn, and only their
	 * `Slug:` header rather than a full scan, which would render every one of them.
	 *
	 * @return array slug => true
	 */
	private function theme_pattern_slugs() {
		$slugs = array();

		foreach ( $this->get_pattern_directories() as $directory ) {
			foreach ( $this->pattern_files_in( $directory ) as $pattern_file ) {
				$slug = trim( get_file_data( $pattern_file, array( 'slug' => 'Slug' ) )['slug'] );

				if ( '' !== $slug ) {
					$slugs[ $slug ] = true;
				}
			}
		}

		return $slugs;
	}

	/**
	 * What to call the thing that registered a pattern: the name of an installed plugin whose
	 * directory or text domain matches the pattern's namespace, or the namespace itself.
	 *
	 * @param string $name Pattern name including namespace.
	 * @return string
	 */
	private static function plugin_label( $name ) {
		static $names = null;

		$namespace = strtok( (string) $name, '/' );

		if ( ! is_string( $namespace ) || '' === $namespace ) {
			return '';
		}

		if ( null === $names ) {
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}

			$names = array();

			foreach ( get_plugins() as $file => $plugin ) {
				if ( empty( $plugin['Name'] ) ) {
					continue;
				}

				foreach ( array( dirname( $file ), $plugin['TextDomain'] ?? '' ) as $key ) {
					if ( '' !== $key && '.' !== $key && ! isset( $names[ $key ] ) ) {
						$names[ $key ] = (string) $plugin['Name'];
					}
				}
			}
		}

		return $names[ $namespace ] ?? $namespace;
	}

	/**
	 * The patterns a piece of markup places, at any depth — the `slug` of every
	 * `core/pattern` block, deduplicated, in document order. A `core/block` is not one of
	 * these: it names a `wp_block` post, which the pattern registry never holds.
	 *
	 * @param string $content Block markup.
	 * @return string[] Referenced pattern names.
	 */
	public static function references_of( $content ) {
		if ( ! is_string( $content ) || '' === trim( $content ) ) {
			return array();
		}

		return array_values( array_unique( self::reference_slugs( parse_blocks( $content ) ) ) );
	}

	/**
	 * Walk a parsed tree collecting `core/pattern` slugs.
	 *
	 * @param array $blocks Parsed blocks.
	 * @return string[]
	 */
	private static function reference_slugs( $blocks ) {
		$found = array();

		foreach ( (array) $blocks as $block ) {
			if ( isset( $block['blockName'], $block['attrs']['slug'] ) && 'core/pattern' === $block['blockName'] ) {
				$slug = trim( (string) $block['attrs']['slug'] );
				if ( '' !== $slug ) {
					$found[] = $slug;
				}
			}

			if ( ! empty( $block['innerBlocks'] ) ) {
				$found = array_merge( $found, self::reference_slugs( $block['innerBlocks'] ) );
			}
		}

		return $found;
	}

	/**
	 * Point a pattern's references at the names given, leaving every other reference alone.
	 *
	 * @param string $content Block markup.
	 * @param array  $map Referenced name => the name to use instead.
	 * @return string
	 */
	public static function repoint_references( $content, array $map ) {
		foreach ( $map as $from => $to ) {
			if ( $from === $to ) {
				continue;
			}

			$content = preg_replace(
				'/("slug"\s*:\s*)"' . preg_quote( (string) $from, '/' ) . '"/',
				'$1"' . str_replace( '$', '\\$', (string) $to ) . '"',
				$content
			);
		}

		return $content;
	}

	/**
	 * The scheme an `Origin:` carries when it names something that is not a pattern on the
	 * cloud. An origin with a scheme is local to this site and never travels with an upload;
	 * a cloud name has none, and is the only kind the service can resolve. A colon cannot
	 * occur in a cloud name, whose every segment is a slug, so the two can never be mistaken
	 * for one another.
	 */
	const ORIGIN_PLUGIN_SCHEME = 'plugin:';

	/**
	 * How a copy of a plugin pattern records what it came from.
	 *
	 * @param string $name The registered pattern name.
	 * @return string
	 */
	public static function plugin_origin( $name ) {
		return self::ORIGIN_PLUGIN_SCHEME . $name;
	}

	/**
	 * Whether an `Origin:` names something on the cloud, which is the only kind that can be
	 * sent with an upload or resolved to a page there.
	 *
	 * @param string $origin The origin.
	 * @return bool
	 */
	public static function is_cloud_origin( $origin ) {
		$origin = (string) $origin;

		return '' !== $origin && false === strpos( $origin, ':' );
	}

	/**
	 * Copies a pattern a plugin registered into the theme, with every pattern it places at
	 * any depth, and points its references at the copies.
	 *
	 * Copying is idempotent: a plugin pattern the theme already carries a copy of is reused
	 * rather than copied again, so copying two pages that share a section leaves one section
	 * that both of them place. `Origin:` is what makes that exact — a free-text note could
	 * not be matched on.
	 *
	 * A reference the theme already answers to is left alone, and one nothing on this site
	 * answers to is left alone and reported: the plugin's own pattern renders it no better,
	 * so refusing the copy would help nobody.
	 *
	 * @param Abstract_Pattern $pattern The plugin pattern to copy.
	 * @param array            $overrides Fields to set on the copy before it is written.
	 * @return array|WP_Error { pattern: Abstract_Pattern, created: bool, copied: string[], categoriesLeft: string[],
	 * unresolved: string[] }
	 */
	public function copy_plugin_pattern( Abstract_Pattern $pattern, $overrides = array() ) {
		$this->copy_removed = array();

		$copied     = array();
		$unresolved = array();

		// A copy can be several files, so whether they can be written is asked before the first.
		$writable = Pattern_Builder_Security::guard_theme_write( get_stylesheet_directory() . '/patterns' );
		$bring    = $this->plugin_categories_to_bring( $pattern );
		if ( $bring && ! is_wp_error( $writable ) ) {
			$writable = Pattern_Builder_Theme_Categories::plan( $bring );
		}
		if ( is_wp_error( $writable ) ) {
			return $writable;
		}

		$copy = $this->copy_plugin_tree( $pattern, $overrides, array(), $copied, $unresolved );

		if ( is_wp_error( $copy ) ) {
			return $copy;
		}

		return array(
			'pattern'        => $copy['pattern'],
			'created'        => $copy['created'],
			'copied'         => $copied,
			'unresolved'     => array_values( array_unique( $unresolved ) ),
			// Registered under a name a theme's file cannot carry, so still the plugin's.
			'categoriesLeft' => array_values(
				array_filter(
					Pattern_Builder_Theme_Categories::not_carried( (array) $pattern->categories ),
					array( \WP_Block_Pattern_Categories_Registry::get_instance(), 'is_registered' )
				)
			),
			'removed'        => $this->copy_removed,
		);
	}

	/**
	 * Copies one plugin pattern, its references first.
	 *
	 * @param Abstract_Pattern $pattern    The plugin pattern to copy.
	 * @param array            $overrides  Fields to set on the copy before it is written.
	 * @param array            $path       The names being copied above this one, for cycles.
	 * @param array            $copied     Accumulates the names written, leaves first.
	 * @param array            $unresolved Accumulates references nothing here answers to.
	 * @return array|WP_Error { pattern: Abstract_Pattern, created: bool }
	 */
	private function copy_plugin_tree( Abstract_Pattern $pattern, $overrides, $path, &$copied, &$unresolved ) {
		$existing = $this->find_copy_of_plugin_pattern( $pattern->name );

		if ( null !== $existing ) {
			return array(
				'pattern' => $existing,
				'created' => false,
			);
		}

		$map = array();

		foreach ( self::references_of( (string) $pattern->content ) as $reference ) {
			if ( in_array( $reference, $path, true ) ) {
				return new WP_Error(
					'pattern_builder_reference_cycle',
					sprintf(
						/* translators: %s: the chain of pattern names that loops. */
						__( 'These patterns place each other in a loop, so there is no order to copy them in: %s', 'pattern-builder' ),
						implode( ' → ', array_merge( $path, array( $reference ) ) )
					),
					array( 'status' => 400 )
				);
			}

			// Already a pattern of this theme's: the reference reaches it as it stands.
			if ( null !== $this->find_theme_pattern( $reference ) ) {
				continue;
			}

			$already = $this->find_copy_of_plugin_pattern( $reference );

			if ( null !== $already ) {
				$map[ $reference ] = $already->name;
				continue;
			}

			$dependency = $this->find_plugin_pattern( $reference );

			if ( null === $dependency ) {
				$unresolved[] = $reference;
				continue;
			}

			$written = $this->copy_plugin_tree(
				$dependency,
				array(),
				array_merge( $path, array( $pattern->name ) ),
				$copied,
				$unresolved
			);

			if ( is_wp_error( $written ) ) {
				return $written;
			}

			$map[ $reference ] = $written['pattern']->name;
		}

		$copy = clone $pattern;

		$copy->name         = basename( (string) $pattern->name );
		$copy->source       = 'theme';
		$copy->plugin       = '';
		$copy->id           = null;
		$copy->filePath     = null;
		$copy->hasCustomPhp = false;
		$copy->origin       = self::plugin_origin( $pattern->name );
		$copy->content      = self::repoint_references( (string) $pattern->content, $map );

		foreach ( $overrides as $field => $value ) {
			$copy->{$field} = $value;
		}

		$copy->name = self::namespaced_name( $copy->name );

		if ( null !== $this->find_theme_pattern( $copy->name ) ) {
			// Copying is not naming: the user picked a pattern, not a slug, so a name the
			// theme already uses for something else gets a number rather than an error.
			$copy->name = $this->unused_theme_name( $copy->name );
		}

		$copy->id = $copy->name;
		$removed  = array();
		$saved    = $this->update_theme_pattern( $copy, array(), $removed );

		$this->copy_removed = array_merge( $this->copy_removed, $removed );

		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		// After the file, so a copy that failed leaves no category behind. Whether it can be
		// declared was asked before the first file; a refusal now leaves the copy filed under
		// a category that goes when the plugin does, which is where it started.
		$bring = $this->plugin_categories_to_bring( $pattern );
		if ( $bring ) {
			Pattern_Builder_Theme_Categories::add( $bring );
		}

		$copied[] = $saved->name;

		return array(
			'pattern' => $saved,
			'created' => true,
		);
	}

	/**
	 * The categories a copy of a plugin pattern has to bring into the theme: the ones some
	 * plugin registered, which would go when that plugin does. WordPress's own stay
	 * WordPress's, one the theme or its parent registers in its own files is already the
	 * theme's, and one nothing registered has no label to bring.
	 *
	 * @param Abstract_Pattern $pattern The plugin pattern.
	 * @return array Slug => label.
	 */
	private function plugin_categories_to_bring( Abstract_Pattern $pattern ) {
		$registry = \WP_Block_Pattern_Categories_Registry::get_instance();
		$declared = Pattern_Builder_Theme_Categories::declared();
		$themes   = null;
		$bring    = array();

		foreach ( (array) $pattern->categories as $slug ) {
			$slug = (string) $slug;

			if ( in_array( $slug, Pattern_Builder_Theme_Categories::CORE, true ) || Pattern_Builder_Theme_Categories::not_carried( array( $slug ) ) || ! $registry->is_registered( $slug ) ) {
				continue;
			}

			$themes = null === $themes ? Pattern_Builder_Theme_Categories::registered_by_the_theme() : $themes;
			if ( in_array( $slug, $themes, true ) ) {
				continue;
			}
			if ( ! is_wp_error( $declared ) && isset( $declared[ $slug ] ) ) {
				continue;
			}

			$registered     = $registry->get_registered( $slug );
			$bring[ $slug ] = isset( $registered['label'] ) ? (string) $registered['label'] : '';
		}

		return $bring;
	}

	/**
	 * The theme's own copy of a plugin pattern, by what that copy records it came from.
	 *
	 * @param string $name The registered pattern name.
	 * @return Abstract_Pattern|null
	 */
	public function find_copy_of_plugin_pattern( $name ) {
		$origin = self::plugin_origin( $name );

		foreach ( $this->get_theme_patterns() as $pattern ) {
			if ( (string) $pattern->origin === $origin ) {
				return $pattern;
			}
		}

		return null;
	}

	/**
	 * A namespaced name the theme is not already using, numbering the one given until no
	 * pattern has it and no file is in the way.
	 *
	 * @param string $name The namespaced name a copy would like.
	 * @return string
	 */
	public function unused_theme_name( $name ) {
		$suffix = 2;

		while ( $this->theme_name_is_taken( $name . '-' . $suffix ) ) {
			++$suffix;
		}

		return $name . '-' . $suffix;
	}

	/**
	 * The name a new theme pattern takes from its title: the title as a slug, in the active
	 * theme's namespace, numbered when the theme already uses it.
	 *
	 * @param string $title The title a person typed.
	 * @return string A namespaced name nothing in the theme has.
	 */
	public function available_theme_name( $title ) {
		$name = $this->theme_name_for( $title );

		return $this->theme_name_is_taken( $name ) ? $this->unused_theme_name( $name ) : $name;
	}

	/**
	 * The name a title comes to in the active theme's namespace, before it is numbered.
	 *
	 * @param string $title A title.
	 * @return string A namespaced name, which the theme may already use.
	 */
	public function theme_name_for( $title ) {
		$slug = sanitize_title_with_dashes( remove_accents( (string) $title ), '', 'save' );
		// What has no Latin form comes back as percent-encoded octets: the rest is the name.
		$slug = (string) preg_replace( array( '/%[0-9a-f]{2}/i', '/[^a-z0-9_-]+/', '/-{2,}/' ), array( '', '', '-' ), $slug );
		// A file name has a limit, and the slug is most of it.
		$slug = trim( substr( $slug, 0, 80 ), '-' );

		return get_stylesheet() . '/' . ( '' === $slug ? 'pattern' : $slug );
	}

	/**
	 * Creates a theme pattern from a title and some blocks, as "Create theme pattern" does.
	 *
	 * The title is what a person typed and the name is made from it, so it can't collide
	 * with a pattern the theme has. The blocks are written as every theme pattern is:
	 * images move into the theme, links to this site's own pages become calls, and what
	 * names a row of this site's database is removed.
	 *
	 * @param string $title The pattern's title.
	 * @param string $content Block markup, or '' for a pattern to be filled in the editor.
	 * @param bool   $synced Whether the pattern is synced.
	 * @param array  $options Optional: `categories`, the slugs the pattern is filed under;
	 * `new_categories`, slug => label, for the ones among them the theme has to declare,
	 * as Pattern_Builder_Theme_Categories::plan() takes them; `description` and
	 * `keywords`, for the file's headers; and the settings update_theme_pattern() takes.
	 * @return array|WP_Error {
	 *     @type Abstract_Pattern $pattern    The pattern as written.
	 *     @type array[]          $removed    What was removed from the blocks, as
	 *                                        Pattern_Builder_Site_Data::strip() reports it.
	 *     @type array|WP_Error|null $categories What Pattern_Builder_Theme_Categories::add()
	 *                                        answered for `new_categories`; null when none
	 *                                        were asked for. The pattern is written either way.
	 * }
	 */
	public function create_theme_pattern( $title, $content = '', $synced = true, $options = array() ) {
		$title = trim( (string) $title );

		if ( '' === $title ) {
			return new WP_Error(
				'pattern_builder_missing_title',
				__( 'A pattern needs a title.', 'pattern-builder' ),
				array( 'status' => 400 )
			);
		}

		$categories     = array_values( array_filter( array_map( 'strval', (array) ( $options['categories'] ?? array() ) ), 'strlen' ) );
		$new_categories = (array) ( $options['new_categories'] ?? array() );
		$description    = (string) ( $options['description'] ?? '' );
		$keywords       = array_values( array_filter( array_map( 'strval', (array) ( $options['keywords'] ?? array() ) ), 'strlen' ) );
		unset( $options['categories'], $options['new_categories'], $options['description'], $options['keywords'] );

		// Whether the theme can declare them is asked before the pattern is written.
		if ( $new_categories ) {
			$declarable = Pattern_Builder_Theme_Categories::plan( $new_categories );
			if ( is_wp_error( $declarable ) ) {
				return $declarable;
			}

			foreach ( $new_categories as $key => $category ) {
				$categories[] = is_array( $category ) ? (string) ( $category['name'] ?? '' ) : (string) $key;
			}
			$categories = array_values( array_unique( array_filter( $categories, 'strlen' ) ) );
		}

		$removed = array();
		$saved   = $this->update_theme_pattern(
			new Abstract_Pattern(
				array(
					'title'       => $title,
					'name'        => $this->available_theme_name( $title ),
					'content'     => (string) $content,
					'description' => $description,
					'keywords'    => $keywords,
					'synced'      => (bool) $synced,
					'categories'  => $categories,
					'source'      => 'theme',
				)
			),
			$options,
			$removed
		);

		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		return array(
			'pattern'    => $saved,
			'removed'    => $removed,
			'categories' => $new_categories ? Pattern_Builder_Theme_Categories::add( $new_categories ) : null,
		);
	}

	/**
	 * Whether a new theme pattern cannot take a name: a pattern has it, or the file it would
	 * be written to is another pattern's.
	 *
	 * @param string $name A namespaced name.
	 * @return bool
	 */
	private function theme_name_is_taken( $name ) {
		return null !== $this->find_theme_pattern( $name ) || file_exists( $this->path_for_name( $name ) );
	}

	/**
	 * Whether the current user could delete a pattern at all, whatever places it: it is not
	 * a plugin's, the user may delete its kind, and a theme pattern's file is one that can go.
	 *
	 * @param Abstract_Pattern $pattern The pattern.
	 * @return true|WP_Error
	 */
	public function deletable( Abstract_Pattern $pattern ) {
		if ( 'plugin' === $pattern->source ) {
			return new WP_Error(
				'pattern_builder_plugin_pattern_is_read_only',
				__( 'A pattern a plugin registered cannot be deleted. It lives in that plugin, not in this site’s theme or database.', 'pattern-builder' ),
				array( 'status' => 400 )
			);
		}

		$allowed = 'user' === $pattern->source ? current_user_can( 'delete_post', (int) $pattern->id ) : current_user_can( 'edit_theme_options' );

		if ( ! $allowed ) {
			return new WP_Error(
				'insufficient_permissions',
				__( 'You do not have permission to delete this pattern.', 'pattern-builder' ),
				array( 'status' => 403 )
			);
		}

		return $this->guard_deletion( $pattern );
	}

	/**
	 * Deletes a theme pattern's file or a user pattern's post, once the caller knows where
	 * the pattern is used. Nothing that placed it is rewritten.
	 *
	 * @param Abstract_Pattern $pattern The pattern to delete.
	 * @param bool             $confirmed Whether the caller has been shown the pattern's
	 * instances and goes ahead. A pattern with none is deleted either way.
	 * @return true|WP_Error `pattern_builder_pattern_in_use`, carrying the instances, for a
	 * pattern that is placed somewhere and not confirmed.
	 */
	public function delete_pattern( Abstract_Pattern $pattern, $confirmed = false ) {
		// Before asking whether to go ahead with a delete that could not happen.
		$deletable = $this->deletable( $pattern );
		if ( is_wp_error( $deletable ) ) {
			return $deletable;
		}

		$is_user = 'user' === $pattern->source;

		if ( ! $confirmed ) {
			$places = Pattern_Builder_References::places( Pattern_Builder_References::token_of( $pattern ) );

			if ( Pattern_Builder_References::count_of( $places ) > 0 ) {
				return Pattern_Builder_References::in_use_error( $places );
			}
		}

		if ( ! $is_user ) {
			$deleted = $this->delete_theme_pattern( $pattern );

			return is_wp_error( $deleted ) ? $deleted : true;
		}

		if ( ! wp_delete_post( (int) $pattern->id, true ) ) {
			return new WP_Error(
				'pattern_builder_pattern_not_deleted',
				__( 'The pattern could not be deleted.', 'pattern-builder' ),
				array( 'status' => 500 )
			);
		}

		return true;
	}

	/**
	 * Changes the `Title:` header of a theme pattern's file and nothing else in it, so a
	 * rename neither re-renders the pattern nor needs to: the file is rewritten as text. A
	 * parent theme's file is read and the retitled text written into the active theme.
	 *
	 * @param Abstract_Pattern $pattern The pattern, carrying its new title.
	 * @return Abstract_Pattern|WP_Error|null The pattern as re-read from disk; or null when
	 * the file has no `Title:` line to change, and so has to be written whole.
	 */
	private function retitle_theme_pattern_file( Abstract_Pattern $pattern ) {
		return $this->rewrite_header_line( $pattern, 'Title', $pattern->title );
	}

	/**
	 * Changes one header of a theme pattern's file as text, leaving every other byte of the
	 * file alone: the line is rewritten where it is, added to the header comment when the
	 * file has none and the header may be absent, or taken out when the value is empty.
	 *
	 * @param Abstract_Pattern $pattern The pattern.
	 * @param string           $header The header's name: `Title`, which every file has, or
	 * `Cloud`, which a file has only while it is a copy of a cloud pattern.
	 * @param string           $value The value to give it.
	 * @return Abstract_Pattern|WP_Error|null The pattern as re-read from disk; or null when
	 * the change could not be made as text, and so the file has to be written whole.
	 */
	private function rewrite_header_line( Abstract_Pattern $pattern, $header, $value ) {
		$path = $this->get_pattern_filepath( $pattern );
		if ( is_wp_error( $path ) ) {
			return null;
		}

		// A parent theme's program is not copied into the active theme: it falls to the whole
		// write, which refuses it as it refuses any other edit of one.
		if ( 'parent' === Pattern_Builder_Security::theme_of( $path ) && Abstract_Pattern::file_has_custom_php( $path ) ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local theme file, read as text.
		$source   = (string) file_get_contents( $path );
		$value    = self::header_value( $value );
		$optional = 'Title' !== $header;
		// The line get_file_data() reads the header from: the first one, and only the first.
		$line = '/^((?:[ \t]*<\?php)?[ \t\/*#@]*' . preg_quote( $header, '/' ) . ':)[^\r\n]*' . ( $optional && '' === $value ? '(?:\r?\n)?' : '' ) . '/mi';

		$rewritten = preg_replace_callback(
			$line,
			static function ( $matches ) use ( $value, $optional ) {
				return $optional && '' === $value ? '' : $matches[1] . ' ' . $value;
			},
			$source,
			1,
			$count
		);

		if ( ! is_string( $rewritten ) ) {
			return null;
		}

		if ( 0 === $count && $optional && '' !== $value ) {
			// Before the line that closes the first comment, which is the header's.
			$rewritten = preg_replace_callback(
				'/^([ \t]*)\*\/[ \t]*$/m',
				static function ( $matches ) use ( $header, $value ) {
					return $matches[1] . '* ' . $header . ': ' . $value . "\n" . $matches[0];
				},
				$source,
				1,
				$count
			);
		}

		if ( ! is_string( $rewritten ) || 1 !== $count ) {
			return null;
		}

		if ( ! self::differs_in_one_block_comment( $source, $rewritten ) ) {
			return null;
		}

		$path    = $this->write_path( $pattern );
		$allowed = array( get_stylesheet_directory() . '/patterns' );
		// A pattern file is run to be read, so a reader must never find half of one.
		$written = file_exists( $path )
			? Pattern_Builder_Security::safe_file_replace( $path, $rewritten, $allowed )
			: Pattern_Builder_Security::safe_file_write( $path, $rewritten, $allowed );

		if ( is_wp_error( $written ) ) {
			return $written;
		}

		self::forget_compiled( $path );
		$this->flush_pattern_caches();

		return Abstract_Pattern::from_file( $path );
	}

	/**
	 * Whether two versions of a file are the same program but for the text of one block
	 * comment, which is a comment still. This is what keeps a title inside the comment it is
	 * written into: on a `//` or `#` line a `?>` ends the PHP, and a title that swallowed a
	 * comment's closing would leave it open, and neither passes.
	 *
	 * @param string $before The file as it was.
	 * @param string $after The file as it would be written.
	 * @return bool
	 */
	private static function differs_in_one_block_comment( $before, $after ) {
		$was   = token_get_all( $before );
		$is    = token_get_all( $after );
		$count = count( $was );

		if ( count( $is ) !== $count ) {
			return false;
		}

		$changed = 0;

		for ( $index = 0; $index < $count; $index++ ) {
			$old = is_array( $was[ $index ] ) ? array( $was[ $index ][0], $was[ $index ][1] ) : $was[ $index ];
			$new = is_array( $is[ $index ] ) ? array( $is[ $index ][0], $is[ $index ][1] ) : $is[ $index ];

			if ( $old === $new ) {
				continue;
			}

			++$changed;

			foreach ( array( $old, $new ) as $token ) {
				$is_block_comment = is_array( $token )
					&& in_array( $token[0], array( T_DOC_COMMENT, T_COMMENT ), true )
					&& 0 === strpos( $token[1], '/*' )
					&& '*/' === substr( $token[1], -2 );

				if ( ! $is_block_comment ) {
					return false;
				}
			}
		}

		return $changed <= 1;
	}

	/**
	 * The slug a pattern file says it has, or '' for a file that cannot be read.
	 *
	 * @param string $path A pattern file.
	 * @return string
	 */
	private static function slug_of_file( $path ) {
		return is_readable( $path ) ? trim( get_file_data( $path, array( 'slug' => 'Slug' ) )['slug'] ) : '';
	}

	/**
	 * Whether a pattern could be given a new slug, which writes it under the new name and
	 * deletes the file it had: that file has to be one that can go, and not a program, since
	 * what would be written is one run's output and what would be deleted is the code.
	 *
	 * @param Abstract_Pattern $original The pattern as it is, before the change.
	 * @return true|WP_Error
	 */
	public function guard_slug_change( Abstract_Pattern $original ) {
		$deletable = $this->guard_deletion( $original );

		return is_wp_error( $deletable ) ? $deletable : $this->refuse_if_file_has_custom_php( $original );
	}

	/**
	 * Makes a second pattern out of one: a theme pattern from a theme pattern, a user pattern
	 * from a user pattern. The copy carries everything the pattern does but what names the
	 * pattern itself: its slug, its `Cloud:` reference, and an `Origin:` that says it is this
	 * site's copy of a plugin's pattern.
	 *
	 * @param Abstract_Pattern $pattern The pattern to duplicate.
	 * @param string           $title The copy's title, or '' for the one WordPress gives a
	 * duplicate.
	 * @param array|null       $removed Set to what the write of a theme copy removed, as
	 * update_theme_pattern() reports it.
	 * @return Abstract_Pattern|WP_Error The new pattern.
	 */
	public function duplicate_pattern( Abstract_Pattern $pattern, $title = '', &$removed = null ) {
		$removed = array();

		if ( 'plugin' === $pattern->source ) {
			return new WP_Error(
				'pattern_builder_plugin_pattern_is_copied',
				__( 'A pattern a plugin registered is copied into the theme rather than duplicated. Create a pattern with fromPlugin set to its name.', 'pattern-builder' ),
				array( 'status' => 400 )
			);
		}

		if ( ! is_string( $title ) || '' === trim( $title ) ) {
			/* translators: %s: Existing pattern title */
			$title = sprintf( _x( '%s (Copy)', 'pattern', 'pattern-builder' ), $pattern->title );
		}

		$copy        = clone $pattern;
		$copy->title = $title;
		$copy->cloud = '';

		if ( ! self::is_cloud_origin( $copy->origin ) ) {
			$copy->origin = '';
		}

		if ( 'user' === $pattern->source ) {
			if ( ! current_user_can( get_post_type_object( 'wp_block' )->cap->create_posts ) ) {
				return new WP_Error(
					'insufficient_permissions',
					__( 'You do not have permission to create patterns.', 'pattern-builder' ),
					array( 'status' => 403 )
				);
			}

			$copy->id = null;

			return $this->create_user_pattern( $copy );
		}

		// The pattern in hand is the output of one run of such a file, not the file.
		if ( $pattern->hasCustomPhp ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			return new WP_Error(
				'pattern_file_has_custom_php',
				__( 'This pattern’s file contains PHP, so Pattern Builder will not duplicate it. The copy would hold the output of a single run in place of that code. Copy the file in the theme instead.', 'pattern-builder' ),
				array( 'status' => 409 )
			);
		}

		$source_path = $this->get_pattern_filepath( $pattern );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local theme file, read as text.
		$source = is_wp_error( $source_path ) ? '' : (string) file_get_contents( $source_path );

		// A copy is this theme's work, whatever namespace its original was installed under.
		$wanted = 0 === strpos( $pattern->name, get_stylesheet() . '/' )
			? $pattern->name . '-copy'
			: get_stylesheet() . '/' . basename( $pattern->name ) . '-copy';

		$copy->name     = $this->theme_name_is_taken( $wanted ) ? $this->unused_theme_name( $wanted ) : $wanted;
		$copy->id       = $copy->name;
		$copy->filePath = null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		return $this->update_theme_pattern(
			$copy,
			array(
				// As is: an image the pattern points at elsewhere is not brought into the theme.
				'import_images'         => false,
				// A copy holds what its original holds.
				'carried_site_patterns' => $this->site_patterns_held_by( $pattern ),
				'localize'              => 1 === preg_match( '/<\?php\s+echo\s+(?:' . implode( '|', Abstract_Pattern::LOCALIZED_STRING_FUNCTIONS ) . ')\s*\(/', $source ),
			),
			$removed
		);
	}

	/**
	 * Every cloud name a local pattern answers to, with the pattern it names.
	 *
	 * @return array name => { type: string, id: string|int, title: string }
	 */
	public function cloud_names() {
		$names = array();

		foreach ( $this->get_pattern_directories() as $directory ) {
			foreach ( $this->pattern_files_in( $directory ) as $pattern_file ) {
				$headers = get_file_data(
					$pattern_file,
					array(
						'title' => 'Title',
						'slug'  => 'Slug',
						'cloud' => 'Cloud',
					)
				);

				$slug = trim( $headers['slug'] );
				if ( '' === $slug ) {
					continue;
				}

				foreach ( array( $slug, trim( $headers['cloud'] ) ) as $name ) {
					if ( 2 === substr_count( $name, '/' ) && ! isset( $names[ $name ] ) ) {
						$names[ $name ] = array(
							'type'  => 'theme',
							'id'    => $slug,
							'title' => trim( $headers['title'] ),
						);
					}
				}
			}
		}

		$posts = get_posts(
			array(
				'post_type'      => 'wp_block',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'no_found_rows'  => true,
				'meta_key'       => self::META_CLOUD, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			)
		);
		foreach ( $posts as $post ) {
			$name = (string) get_post_meta( $post->ID, self::META_CLOUD, true );
			if ( '' !== $name && ! isset( $names[ $name ] ) ) {
				$names[ $name ] = array(
					'type'  => 'user',
					'id'    => (int) $post->ID,
					'title' => $post->post_title,
				);
			}
		}

		return $names;
	}

	/**
	 * What the writes of the running plugin copy removed, across the patterns it brought.
	 *
	 * @var array[]
	 */
	private $copy_removed = array();

	/**
	 * The guard's refusal of an image the running save tried to bring into the theme.
	 *
	 * @var WP_Error|null
	 */
	private $import_refusal = null;

	/**
	 * Updates a theme pattern by writing its PHP file.
	 *
	 * @param Abstract_Pattern $pattern The pattern to update.
	 * @param array            $options Optional settings: 'localize' (bool),
	 * 'import_images' (bool), 'title_only' (bool) to change the `Title:` header's line and
	 * no other byte of the file, or "strict" to refuse where that line can't be changed
	 * alone rather than write the file whole; 'template_media' (bool) to keep the
	 * `Template Media:` line, which every other write takes out: set by the save that
	 * makes a pattern of a template's media, and by Reprocess All Theme Patterns for a
	 * file that had the line.
	 * @param array|null       $removed Set to what was removed from the markup because it
	 * named a row of this site's database, as Pattern_Builder_Site_Data::strip() reports it.
	 * @return Abstract_Pattern|WP_Error The pattern as re-read from disk, or an error.
	 */
	public function update_theme_pattern( Abstract_Pattern $pattern, $options = array(), &$removed = null ) {
		$removed = array();

		if ( ! current_user_can( 'edit_theme_options' ) ) {
			return new WP_Error(
				'insufficient_permissions',
				__( 'You do not have permission to modify theme patterns.', 'pattern-builder' ),
				array( 'status' => 403 )
			);
		}
		$pattern->name = self::namespaced_name( $pattern->name );
		if ( 'theme' === $pattern->source ) {
			$pattern->id = $pattern->name;
		}

		// A name ending at its namespace has no file name of its own: the file would be named
		// after the theme, and a rename to it would delete the pattern it was.
		if ( '' === sanitize_file_name( basename( '/' . $pattern->name ) ) || '/' === substr( $pattern->name, -1 ) ) {
			return new WP_Error(
				'pattern_builder_invalid_name',
				__( 'A theme pattern needs a slug: the last part of its name, which its file is named after.', 'pattern-builder' ),
				array( 'status' => 400 )
			);
		}

		// Before the first write, which is a rename's or the import's.
		$writable = Pattern_Builder_Security::guard_theme_write( $this->write_path( $pattern ) );
		if ( is_wp_error( $writable ) ) {
			return $writable;
		}

		if ( ! empty( $options['title_only'] ) ) {
			$retitled = $this->retitle_theme_pattern_file( $pattern );
			if ( null !== $retitled ) {
				return $retitled;
			}

			if ( 'strict' === $options['title_only'] ) {
				return new WP_Error(
					'pattern_builder_title_not_changed_alone',
					__( 'This pattern’s file has no Title line that can be changed by itself, so renaming it would mean writing the whole file again. Nothing was changed.', 'pattern-builder' ),
					array( 'status' => 409 )
				);
			}
		}

		$writable = $this->refuse_if_file_has_custom_php( $pattern );
		if ( is_wp_error( $writable ) ) {
			return $writable;
		}
		if ( empty( $options['template_media'] ) ) {
			$pattern->additionalMetadata = self::without_template_media_line( $pattern->additionalMetadata ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		}
		$portable = $this->refuse_new_site_pattern_references( $pattern, (array) ( $options['carried_site_patterns'] ?? array() ) );
		if ( is_wp_error( $portable ) ) {
			return $portable;
		}

		$given = (string) $pattern->content;

		// Before anything writes a PHP call into the markup, and before the import, so an
		// image arrives in the theme already without the attachment it was.
		$stripped = Pattern_Builder_Site_Data::strip( $given );
		if ( is_wp_error( $stripped ) ) {
			return $stripped;
		}
		$pattern->content = $stripped['content'];
		$removed          = $stripped['removed'];

		// Before the import, which would otherwise download the theme's own files and copy them.
		$pattern = $this->restore_theme_file_links( $pattern );
		if ( ! isset( $options['import_images'] ) || true === $options['import_images'] ) {
			$this->import_refusal = null;
			$pattern              = $this->import_pattern_image_assets( $pattern );

			// An image that could not be fetched is left where it is; one the theme could not
			// take is the theme refusing the save.
			if ( $this->import_refusal ) {
				return $this->import_refusal;
			}
		}
		$pattern = $this->restore_home_links( $pattern );

		$kept = self::refuse_lost_markup( $given, $pattern->content );
		if ( is_wp_error( $kept ) ) {
			return $kept;
		}

		// What is left pointing at this site could not be moved or turned into a call.
		foreach ( Pattern_Builder_Site_Data::site_urls( $pattern->content ) as $url ) {
			$removed[] = array(
				'block'          => '',
				'attribute'      => '',
				'changesDisplay' => false,
				'siteUrl'        => $url,
			);
		}

		if ( isset( $options['localize'] ) && true === $options['localize'] ) {
			$pattern = Pattern_Builder_Localization::localize_pattern_content( $pattern );

			$kept = self::refuse_lost_markup( $given, $pattern->content );
			if ( is_wp_error( $kept ) ) {
				return $kept;
			}
		}

		$result = $this->update_theme_pattern_file( $pattern );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$this->flush_pattern_caches();
		$filepath = $this->get_pattern_filepath( $pattern );
		if ( ! is_wp_error( $filepath ) && $filepath ) {
			$pattern = Abstract_Pattern::from_file( $filepath );
		}

		return $pattern;
	}

	/**
	 * Refuses to go on with markup a step of the save has lost. Each step rewrites the
	 * whole of it, and a pattern match that gives up on a long document answers with
	 * nothing: a save that wrote that would empty the file. Nothing a save does removes a
	 * block, so the blocks are counted.
	 *
	 * @param string $given The markup the save was given.
	 * @param mixed  $now The markup as a step left it.
	 * @return true|WP_Error `pattern_builder_markup_not_kept`.
	 */
	private static function refuse_lost_markup( $given, $now ) {
		if ( is_string( $now ) && substr_count( $now, '<!-- wp:' ) === substr_count( $given, '<!-- wp:' ) && ( '' === trim( $given ) ) === ( '' === trim( $now ) ) ) {
			return true;
		}

		return new WP_Error(
			'pattern_builder_markup_not_kept',
			__( 'Pattern Builder could not get these blocks ready for the theme without losing some of them, so nothing was saved. Nothing has been changed.', 'pattern-builder' ),
			array( 'status' => 500 )
		);
	}

	/**
	 * Record which cloud pattern a local pattern is a copy of, or forget it.
	 *
	 * @param Abstract_Pattern $pattern The local pattern.
	 * @param string           $name `{handle}/{collection}/{slug}`, or '' to clear it.
	 * @return true|WP_Error
	 */
	public function set_cloud_reference( Abstract_Pattern $pattern, $name ) {
		$name = (string) $name;
		if ( (string) $pattern->cloud === $name ) {
			return true;
		}

		if ( 'user' === $pattern->source ) {
			if ( '' === $name ) {
				delete_post_meta( (int) $pattern->id, self::META_CLOUD );
			} else {
				update_post_meta( (int) $pattern->id, self::META_CLOUD, $name );
			}
			return true;
		}

		$pattern->cloud = $name;

		if ( ! current_user_can( 'edit_theme_options' ) ) {
			return new WP_Error(
				'insufficient_permissions',
				__( 'You do not have permission to modify theme patterns.', 'pattern-builder' ),
				array( 'status' => 403 )
			);
		}

		$writable = Pattern_Builder_Security::guard_theme_write( $this->write_path( $pattern ) );
		if ( is_wp_error( $writable ) ) {
			return $writable;
		}

		// One line of the header, as text: recording where a pattern was uploaded to is no
		// occasion to rewrite its markup.
		$saved = $this->rewrite_header_line( $pattern, 'Cloud', $name );
		if ( null === $saved ) {
			$saved = $this->update_theme_pattern( $pattern );
		}

		return is_wp_error( $saved ) ? $saved : true;
	}

	/**
	 * Creates a theme pattern from a user pattern (wp_block), points everything that placed
	 * the post at the new pattern's slug, and deletes the post.
	 *
	 * @param \WP_Post         $post The wp_block post to convert.
	 * @param Abstract_Pattern $pattern The pattern data to write (already carrying any
	 * edits).
	 * @param array            $options Optional settings passed to update_theme_pattern().
	 * @param array|null       $repointed Set to what was rewritten, as
	 * Pattern_Builder_References::repoint_everywhere() reports it.
	 * @param array|null       $removed Set to what the write removed, as
	 * update_theme_pattern() reports it.
	 * @return Abstract_Pattern|WP_Error The new theme pattern, or an error.
	 */
	public function convert_user_pattern_to_theme( $post, Abstract_Pattern $pattern, $options = array(), &$repointed = null, &$removed = null ) {
		if ( ! current_user_can( 'edit_theme_options' ) ) {
			return new WP_Error(
				'insufficient_permissions',
				__( 'You do not have permission to modify theme patterns.', 'pattern-builder' ),
				array( 'status' => 403 )
			);
		}

		$pattern->name     = self::namespaced_name( $pattern->name );
		$pattern->source   = 'theme';
		$pattern->id       = $pattern->name;
		$pattern->filePath = null;

		// Everything knowable up front, before the file is written: what could not be
		// rewritten, and whether what can be rewritten can be written.
		$token    = 'ref:' . (int) $post->ID;
		$places   = Pattern_Builder_References::places( $token );
		$blockers = Pattern_Builder_References::blockers( $places, 'theme' );

		if ( $blockers ) {
			return Pattern_Builder_References::blocked_error( $blockers, 'theme' );
		}

		$writable = Pattern_Builder_References::guard_files( $places['files'] );
		if ( is_wp_error( $writable ) ) {
			return $writable;
		}

		// A user pattern's categories are terms, which a theme file cannot name: the ones
		// nothing registers are declared in the theme, under the names the terms have, once
		// the pattern is written; whether they can be is asked here. A term's name is stored
		// escaped, and a label is not.
		$categories = array();
		foreach ( Pattern_Builder_Theme_Categories::lacking( $pattern->categories ) as $slug ) {
			$term                = get_term_by( 'slug', $slug, 'wp_pattern_category' );
			$categories[ $slug ] = $term instanceof \WP_Term ? html_entity_decode( $term->name, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '';
		}

		if ( $categories ) {
			$declarable = Pattern_Builder_Theme_Categories::plan( $categories );
			if ( is_wp_error( $declarable ) ) {
				return $declarable;
			}
		}

		$saved = $this->update_theme_pattern( $pattern, $options, $removed );

		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		// Only once the file exists, and before the post goes: at every point in between,
		// each reference names something that is there.
		$repointed = Pattern_Builder_References::repoint_everywhere( $token, 'slug:' . $saved->name );

		if ( is_wp_error( $repointed ) ) {
			// No row has moved yet, so the post is still what everything names: take the file back out.
			$this->delete_theme_pattern( $saved );

			return $repointed;
		}

		// A reference rewritten in a pattern file changes what that pattern is registered as.
		$this->flush_pattern_caches();

		// Once nothing can undo the conversion: a category declared for a pattern that was
		// never written would be the theme's for good.
		if ( $categories ) {
			Pattern_Builder_Theme_Categories::add( $categories );
		}

		wp_delete_post( $post->ID, true );

		return $saved;
	}

	/**
	 * Converts a theme pattern into a user pattern (wp_block), points every row that placed
	 * the slug at the new post, and deletes the file.
	 *
	 * Refused while the theme's own files, or a plugin's pattern, place it: see
	 * Pattern_Builder_References::blockers().
	 *
	 * @param Abstract_Pattern $pattern The theme pattern to convert.
	 * @param array|null       $repointed Set to what was rewritten, as
	 * Pattern_Builder_References::repoint_everywhere() reports it.
	 * @return Abstract_Pattern|WP_Error The new user pattern (with its post ID), or an
	 * error.
	 */
	public function convert_theme_pattern_to_user( Abstract_Pattern $pattern, &$repointed = null ) {
		if ( ! current_user_can( 'edit_theme_options' ) ) {
			return new WP_Error(
				'insufficient_permissions',
				__( 'You do not have permission to modify theme patterns.', 'pattern-builder' ),
				array( 'status' => 403 )
			);
		}

		$filepath = $this->get_pattern_filepath( $pattern );
		$has_file = ! is_wp_error( $filepath ) && $filepath;

		$refused = $this->refuse_conversion_of_parents( $pattern );
		if ( $refused ) {
			return $refused;
		}

		$token    = 'slug:' . $pattern->name;
		$blockers = Pattern_Builder_References::blockers( Pattern_Builder_References::places( $token ) );

		if ( $blockers ) {
			return Pattern_Builder_References::blocked_error( $blockers );
		}

		// The file goes last, so whether it can go is asked first.
		$writable = $has_file ? Pattern_Builder_Security::guard_theme_write( $filepath, true ) : true;
		if ( is_wp_error( $writable ) ) {
			return $writable;
		}

		$created = $this->create_user_pattern( $pattern );

		if ( is_wp_error( $created ) ) {
			return $created;
		}

		$repointed = Pattern_Builder_References::repoint_everywhere( $token, 'ref:' . (int) $created->id );

		if ( is_wp_error( $repointed ) ) {
			wp_delete_post( (int) $created->id, true );

			return $repointed;
		}

		if ( $has_file ) {
			$deleted = Pattern_Builder_Security::safe_file_delete( $filepath, array( get_stylesheet_directory() . '/patterns' ) );

			if ( is_wp_error( $deleted ) ) {
				return $deleted;
			}
		}

		$this->flush_pattern_caches();

		return $created;
	}

	/**
	 * Writes a pattern into the database as a new `wp_block`, exporting the images it points
	 * at into the media library so the post does not depend on the files it came from.
	 *
	 * @param Abstract_Pattern $pattern The pattern to write.
	 * @return Abstract_Pattern|WP_Error The new user pattern, with its post ID.
	 */
	public function create_user_pattern( Abstract_Pattern $pattern ) {
		$pattern = $this->export_pattern_image_assets( $pattern );

		$post_id = wp_insert_post(
			// wp_insert_post() takes slashed data, and block attributes are full of backslashes.
			wp_slash(
				array(
					'post_title'   => $pattern->title,
					'post_name'    => basename( $pattern->name ),
					'post_content' => $pattern->content,
					'post_excerpt' => $pattern->description,
					'post_type'    => 'wp_block',
					'post_status'  => 'publish',
				)
			),
			true
		);

		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		if ( $pattern->synced ) {
			delete_post_meta( $post_id, 'wp_pattern_sync_status' );
		} else {
			update_post_meta( $post_id, 'wp_pattern_sync_status', 'unsynced' );
		}

		wp_set_object_terms( $post_id, $pattern->categories, 'wp_pattern_category', false );
		if ( $pattern->origin ) {
			update_post_meta( $post_id, self::META_ORIGIN, $pattern->origin );
		}
		if ( $pattern->cloud ) {
			update_post_meta( $post_id, self::META_CLOUD, $pattern->cloud );
		}

		return Abstract_Pattern::from_post( get_post( $post_id ) );
	}

	/**
	 * Deletes a theme pattern's PHP file.
	 *
	 * @param Abstract_Pattern $pattern The pattern to delete.
	 * @return array|WP_Error Success message array or WP_Error on failure.
	 */
	public function delete_theme_pattern( Abstract_Pattern $pattern ) {
		if ( ! current_user_can( 'edit_theme_options' ) ) {
			return new WP_Error(
				'insufficient_permissions',
				__( 'You do not have permission to delete theme patterns.', 'pattern-builder' ),
				array( 'status' => 403 )
			);
		}

		$path = $this->get_pattern_filepath( $pattern );

		if ( is_wp_error( $path ) ) {
			return $path;
		}

		$deletable = $this->guard_deletion( $pattern );
		if ( is_wp_error( $deletable ) ) {
			return $deletable;
		}

		$deleted = Pattern_Builder_Security::safe_file_delete( $path, array( get_stylesheet_directory() . '/patterns' ) );

		if ( is_wp_error( $deleted ) ) {
			return $deleted;
		}

		$this->flush_pattern_caches();

		return array( 'message' => __( 'Pattern deleted successfully.', 'pattern-builder' ) );
	}

	/**
	 * Gets the filesystem path for a pattern's PHP file.
	 *
	 * @param Abstract_Pattern $pattern The pattern object.
	 * @return string|WP_Error Pattern file path on success, WP_Error if not found.
	 */
	public function get_pattern_filepath( $pattern ) {
		if ( isset( $pattern->filePath ) ) {
			if ( file_exists( $pattern->filePath ) ) {
				return $pattern->filePath;
			}
		} else {
			// The file the name implies is the pattern's only when it says so: another
			// pattern, of the parent theme's or of this one's, can be kept under that name.
			$path = $this->path_for_name( $pattern->name );
			if ( file_exists( $path ) && self::slug_of_file( $path ) === $pattern->name ) {
				return $path;
			}
		}

		$matched_pattern = $this->find_theme_pattern( $pattern->name );

		if ( $matched_pattern && isset( $matched_pattern->filePath ) ) {
			return $matched_pattern->filePath;
		}

		return new WP_Error(
			'pattern_file_not_found',
			__( 'Pattern file not found.', 'pattern-builder' ),
			array( 'status' => 404 )
		);
	}

	/**
	 * A theme pattern's fully namespaced name.
	 *
	 * @param string $name Pattern name, namespaced or bare.
	 * @return string
	 */
	public static function namespaced_name( $name ) {
		$name = (string) $name;

		if ( '' === $name || false !== strpos( $name, '/' ) ) {
			return $name;
		}

		return get_stylesheet() . '/' . $name;
	}

	/**
	 * The file a pattern's name implies, under the active theme.
	 *
	 * @param string $name Namespaced pattern name.
	 * @return string Absolute path.
	 */
	private function path_for_name( $name ) {
		$segments = array_values( array_filter( explode( '/', (string) $name ), 'strlen' ) );
		$slug     = array_pop( $segments );
		if ( 1 === count( $segments ) && in_array( $segments[0], array( get_stylesheet(), get_template() ), true ) ) {
			$segments = array();
		}

		$parts = array_map( 'sanitize_file_name', array_merge( $segments, array( $slug ) ) );

		return get_stylesheet_directory() . '/patterns/' . implode( '/', $parts ) . '.php';
	}

	/**
	 * The file a write of a pattern goes to, which is always the active theme's: the
	 * pattern's own file when it has one there, and otherwise a new one. A pattern whose
	 * file is the parent theme's gets a file of the same slug in the active theme, which
	 * WordPress and get_theme_patterns() both read in place of the parent's.
	 *
	 * @param Abstract_Pattern $pattern The pattern about to be written.
	 * @return string Absolute path.
	 */
	private function write_path( Abstract_Pattern $pattern ) {
		$path = $this->get_pattern_filepath( $pattern );
		if ( ! is_wp_error( $path ) && 'active' === Pattern_Builder_Security::theme_of( $path ) ) {
			return $path;
		}

		$own = $this->find_theme_pattern( $pattern->name );
		if ( $own && isset( $own->filePath ) && 'active' === Pattern_Builder_Security::theme_of( $own->filePath ) ) {
			return $own->filePath;
		}

		$path   = $this->path_for_name( $pattern->name );
		$base   = substr( $path, 0, -4 );
		$suffix = 2;

		// The name the file would take can already be another pattern's, in the active theme.
		while ( file_exists( $path ) && self::slug_of_file( $path ) !== $pattern->name ) {
			$path = $base . '-' . $suffix . '.php';
			++$suffix;
		}

		return $path;
	}

	/**
	 * The refusal for an operation that would have to remove a parent theme's pattern file.
	 *
	 * @param string $path The pattern's file.
	 * @param string $message What cannot be done, in a sentence ending the same way for each.
	 * @return WP_Error|null Null when the file is not the parent theme's.
	 */
	private function refuse_if_parent_owns( $path, $message ) {
		if ( 'parent' !== Pattern_Builder_Security::theme_of( $path ) ) {
			return null;
		}

		return new WP_Error(
			'pattern_builder_parent_theme_read_only',
			sprintf(
				/* translators: 1: what cannot be done, as a sentence, 2: the parent theme's slug. */
				__( '%1$s It belongs to the parent theme, %2$s, and Pattern Builder changes only the active theme’s files; a parent theme’s are read, never changed. Editing the pattern saves a copy into the active theme, which is used in place of the parent’s.', 'pattern-builder' ),
				$message,
				get_template()
			),
			array( 'status' => 403 )
		);
	}

	/**
	 * The refusal for converting a parent theme's pattern into a user pattern.
	 *
	 * @param Abstract_Pattern $pattern The theme pattern.
	 * @return WP_Error|null Null when the pattern's file is not the parent theme's.
	 */
	private function refuse_conversion_of_parents( Abstract_Pattern $pattern ) {
		$path = $this->get_pattern_filepath( $pattern );

		return is_wp_error( $path )
			? null
			: $this->refuse_if_parent_owns( $path, __( 'This pattern cannot become a user pattern from here, because converting it deletes its file.', 'pattern-builder' ) );
	}

	/**
	 * Whether a pattern could be deleted, asked before anyone is asked to confirm it: a
	 * theme pattern's file has to be the active theme's, and one the host lets go.
	 *
	 * @param Abstract_Pattern $pattern The pattern.
	 * @return true|WP_Error
	 */
	public function guard_deletion( Abstract_Pattern $pattern ) {
		if ( 'theme' !== $pattern->source ) {
			return true;
		}

		$path = $this->get_pattern_filepath( $pattern );
		if ( is_wp_error( $path ) ) {
			return true;
		}

		$refused = $this->refuse_if_parent_owns( $path, __( 'This pattern cannot be deleted from here.', 'pattern-builder' ) );

		return $refused ? $refused : Pattern_Builder_Security::guard_theme_write( $path, true );
	}

	/**
	 * Whether a conversion could write what it has to, asked before the question of whether
	 * to go ahead is.
	 *
	 * @param Abstract_Pattern|null $pattern The theme pattern becoming a user pattern, or
	 * null for a user pattern becoming a theme pattern.
	 * @return true|WP_Error
	 */
	public function guard_conversion( $pattern = null ) {
		if ( ! $pattern instanceof Abstract_Pattern ) {
			return Pattern_Builder_Security::guard_theme_write( get_stylesheet_directory() . '/patterns' );
		}

		$refused = $this->refuse_conversion_of_parents( $pattern );
		if ( $refused ) {
			return $refused;
		}

		$path = $this->get_pattern_filepath( $pattern );

		return is_wp_error( $path ) ? true : Pattern_Builder_Security::guard_theme_write( $path, true );
	}

	/**
	 * Writes a theme pattern's PHP file to disk.
	 *
	 * @param Abstract_Pattern $pattern The pattern to write.
	 * @return Abstract_Pattern|WP_Error
	 */
	public function update_theme_pattern_file( Abstract_Pattern $pattern ) {
		$writable = $this->refuse_if_file_has_custom_php( $pattern );
		if ( is_wp_error( $writable ) ) {
			return $writable;
		}

		$path = $this->write_path( $pattern );

		$formatted_content = $this->format_block_markup( $pattern->content );
		// Formatting is for the reader of the file. Markup it could not get through is
		// written as it came rather than without what a pattern match gave up on.
		if ( is_wp_error( self::refuse_lost_markup( (string) $pattern->content, $formatted_content ) ) ) {
			$formatted_content = trim( (string) $pattern->content );
		}
		$file_content = $this->build_pattern_file_metadata( $pattern ) . $formatted_content . "\n";

		// Checked on the bytes about to be written, so every field and every caller is
		// covered at once, this plugin's own writers of PHP included.
		$custom_php = Abstract_Pattern::find_custom_php( $file_content );
		if ( null !== $custom_php ) {
			return new WP_Error(
				'pattern_has_custom_php',
				sprintf(
					/* translators: %s: the PHP found, e.g. "echo get_bloginfo( 'name' );". */
					__( 'The pattern was not stored, because it would put PHP into the theme’s file: %s. Pattern Builder writes only the PHP it can write back itself, for localized text, the theme’s own files and links to the site’s own pages. Write any other PHP in the theme’s pattern file directly.', 'pattern-builder' ),
					$custom_php
				),
				array( 'status' => 400 )
			);
		}

		// Renamed into place: WordPress reads every pattern file on every request, and one
		// that found half a file would not register the pattern, and would say so in the log.
		$response = Pattern_Builder_Security::safe_file_replace( $path, $file_content, array( get_stylesheet_directory() . '/patterns' ) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		self::forget_compiled( $path );

		// A parent theme's pattern was just written into the active theme: that is its file now.
		$pattern->filePath = $path; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		return $pattern;
	}

	/**
	 * Drop a pattern file from PHP's caches, having just written it.
	 *
	 * A pattern file is read by running it, and a write is normally followed by a read — the
	 * response to a save is the pattern as it now is. PHP has two reasons to hand back the
	 * file as it *was*: the stat cache, and opcache, which under the usual
	 * `validate_timestamps` with a `revalidate_freq` of a second or two does not look at the
	 * file's mtime again for that long. Either one makes a save appear not to have taken.
	 *
	 * @param string $path The file just written.
	 * @return void
	 */
	private static function forget_compiled( $path ) {
		clearstatcache( true, $path );

		if ( function_exists( 'opcache_invalidate' ) && ini_get( 'opcache.enable' ) ) {
			opcache_invalidate( $path, true );
		}
	}

	/**
	 * Refuses to write over a pattern file that holds PHP.
	 *
	 * Reading such a file runs it and keeps the output, so the pattern in hand is a
	 * snapshot of one run in whatever context that run had — not the program on disk.
	 * Writing it back would put the snapshot where the program was, losing every branch
	 * the run did not take. A pattern with no file yet is a creation and passes.
	 *
	 * @param Abstract_Pattern $pattern The pattern about to be written.
	 * @return true|WP_Error
	 */
	private function refuse_if_file_has_custom_php( Abstract_Pattern $pattern ) {
		$path = $this->get_pattern_filepath( $pattern );

		if ( is_wp_error( $path ) || ! Abstract_Pattern::file_has_custom_php( $path ) ) {
			return true;
		}

		return new WP_Error(
			'pattern_file_has_custom_php',
			__( 'This pattern’s file contains PHP, so Pattern Builder will not write it. Saving from here would replace that code with the output of a single run. Edit the file in the theme instead.', 'pattern-builder' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * The site patterns a theme pattern's file places, read from the file as text.
	 *
	 * @param Abstract_Pattern $pattern A theme pattern.
	 * @return int[] Post IDs.
	 */
	public function site_patterns_held_by( Abstract_Pattern $pattern ) {
		$path = $this->get_pattern_filepath( $pattern );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local theme file, read as text.
		return is_wp_error( $path ) ? array() : Pattern_Builder_Site_Data::site_pattern_references( (string) file_get_contents( $path ) );
	}

	/**
	 * Refuses a write that would put a reference to a site pattern into the theme.
	 *
	 * A `core/block` names a post of this site's by its ID, which no other site has, and
	 * removing the ID would leave a block that shows nothing. One the file already holds is
	 * let through, so a pattern written before this check, or by hand, can still be saved.
	 *
	 * @param Abstract_Pattern $pattern The pattern about to be written.
	 * @param int[]            $carried Site patterns the markup may place because the file
	 * it comes from already did: a duplicate's original, a pattern under its old name.
	 * @return true|WP_Error `pattern_builder_site_pattern_in_theme`, naming each pattern.
	 */
	private function refuse_new_site_pattern_references( Abstract_Pattern $pattern, array $carried = array() ) {
		$references = array_diff( Pattern_Builder_Site_Data::site_pattern_references( $pattern->content ), array_map( 'intval', $carried ) );
		if ( ! $references ) {
			return true;
		}

		$path = $this->get_pattern_filepath( $pattern );
		if ( ! is_wp_error( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local theme file, read as text.
			$references = array_diff( $references, Pattern_Builder_Site_Data::site_pattern_references( (string) file_get_contents( $path ) ) );
		}

		if ( ! $references ) {
			return true;
		}

		$names = array();
		foreach ( $references as $id ) {
			$post    = get_post( $id );
			$names[] = $post && 'wp_block' === $post->post_type && '' !== trim( $post->post_title )
				? '“' . $post->post_title . '”'
				/* translators: %d: a post ID. */
				: sprintf( __( 'pattern %d', 'pattern-builder' ), $id );
		}

		return new WP_Error(
			'pattern_builder_site_pattern_in_theme',
			sprintf(
				/* translators: %s: the patterns, by title, comma separated. */
				_n(
					'These blocks include %s, a pattern kept in this site’s database. A theme file can’t carry it to another site, so nothing was saved. Move that pattern to the theme first, or detach it here.',
					'These blocks include %s, patterns kept in this site’s database. A theme file can’t carry them to another site, so nothing was saved. Move those patterns to the theme first, or detach them here.',
					count( $names ),
					'pattern-builder'
				),
				implode( ', ', $names )
			),
			array(
				'status'       => 400,
				'sitePatterns' => array_values( $references ),
			)
		);
	}

	/**
	 * Forgets every cache derived from the theme's pattern files.
	 *
	 * @return void
	 */
	public function flush_pattern_caches() {
		$theme = wp_get_theme();
		if ( $theme->exists() ) {
			$theme->delete_pattern_cache();
		}

		$parent = $theme->parent();
		if ( $parent instanceof \WP_Theme && $parent->exists() ) {
			$parent->delete_pattern_cache();
		}

		Synced_Patterns::flush();

		delete_transient( 'synced_patterns_for_themes_' . get_stylesheet() );
	}

	/**
	 * Lists the pattern directories of the active theme and its parent.
	 *
	 * @return string[] Absolute directory paths.
	 */
	private function get_pattern_directories() {
		$directories = array( get_stylesheet_directory() . '/patterns' );

		if ( get_template_directory() !== get_stylesheet_directory() ) {
			$directories[] = get_template_directory() . '/patterns';
		}

		return array_filter( $directories, 'is_dir' );
	}

	/**
	 * Whether a pattern's file carries the `Template Media:` line, which says a save made it
	 * of a template's media.
	 *
	 * @param Abstract_Pattern $pattern A theme pattern, as read from its file.
	 * @return bool
	 */
	public static function has_template_media_line( Abstract_Pattern $pattern ) {
		return 1 === preg_match( '/^[ \t\/*#@]*' . preg_quote( Pattern_Builder_Save_To_Theme::MEDIA_PATTERN_HEADER, '/' ) . '\s*:/im', (string) $pattern->additionalMetadata ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
	}

	/**
	 * A pattern's preserved header lines without the `Template Media:` line, which says a
	 * pattern is the one a save made of a template's media. A pattern written any other
	 * way is someone's, and a save to the theme never writes over it or reuses it.
	 *
	 * @param string $text The pattern's `$additionalMetadata`.
	 * @return string
	 */
	private static function without_template_media_line( $text ) {
		$made = '/^[ \t\/*#@]*' . preg_quote( Pattern_Builder_Save_To_Theme::MEDIA_PATTERN_HEADER, '/' ) . '\s*:/i';
		$kept = array();
		foreach ( explode( "\n", str_replace( array( "\r\n", "\r" ), "\n", (string) $text ) ) as $line ) {
			if ( ! preg_match( $made, $line ) ) {
				$kept[] = $line;
			}
		}

		return trim( implode( "\n", $kept ), "\n" );
	}

	/**
	 * Builds the PHP header metadata block for a pattern file.
	 *
	 * @param Abstract_Pattern $pattern The pattern object.
	 * @return string PHP header comment string.
	 */
	private function build_pattern_file_metadata( Abstract_Pattern $pattern ): string {
		$list = static function ( $values ) {
			return implode( ', ', array_map( array( self::class, 'header_value' ), (array) $values ) );
		};

		$title         = self::header_value( $pattern->title );
		$name          = self::header_value( $pattern->name );
		$description   = self::header_value( $pattern->description );
		$categories    = $pattern->categories ? "\n * Categories: " . $list( $pattern->categories ) : '';
		$keywords      = $pattern->keywords ? "\n * Keywords: " . $list( $pattern->keywords ) : '';
		$blockTypes    = $pattern->blockTypes ? "\n * Block Types: " . $list( $pattern->blockTypes ) : '';
		$postTypes     = $pattern->postTypes ? "\n * Post Types: " . $list( $pattern->postTypes ) : '';
		$templateTypes = $pattern->templateTypes ? "\n * Template Types: " . $list( $pattern->templateTypes ) : '';
		$viewportWidth = $pattern->viewportWidth ? "\n * Viewport Width: " . (int) $pattern->viewportWidth : '';
		$inserter      = $pattern->inserter ? '' : "\n * Inserter: no";
		$synced        = $pattern->synced ? "\n * Synced: yes" : '';
		$origin        = $pattern->origin ? "\n * Origin: " . self::header_value( $pattern->origin ) : '';
		$cloud         = $pattern->cloud ? "\n * Cloud: " . self::header_value( $pattern->cloud ) : '';

		// A pattern made of a template's media has nothing to say about itself, and its file
		// carries no header it has no use for.
		$made      = '/^\s*' . preg_quote( Pattern_Builder_Save_To_Theme::MEDIA_PATTERN_HEADER, '/' ) . ':/mi';
		$described = '' !== trim( $description ) || ! preg_match( $made, (string) $pattern->additionalMetadata ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$rest      = $categories . $keywords . $blockTypes . $postTypes . $templateTypes . $viewportWidth . $inserter . $synced . $origin . $cloud; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase

		$metadata  = "<?php\n";
		$metadata .= "/**\n";
		$metadata .= " * Title: $title\n";
		$metadata .= " * Slug: $name";
		$metadata .= ( $described ? "\n * Description: $description" : '' ) . $rest . "\n";
		$metadata .= $this->build_additional_metadata( $pattern->additionalMetadata ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$metadata .= " */\n";
		$metadata .= "?>\n";
		return $metadata;
	}

	/**
	 * One header's value as it can sit in the file's comment block: on one line, because a
	 * newline would start a header of its own, and with `*` and `/` kept apart, because
	 * together they close the comment and make the rest of the value code. Newlines go
	 * first, or a `*` and `/` either side of one would meet.
	 *
	 * @param mixed $value The value.
	 * @return string
	 */
	private static function header_value( $value ) {
		return str_replace( '*/', '* /', (string) preg_replace( '/[\r\n]+/', ' ', (string) $value ) );
	}

	/**
	 * Renders a pattern's preserved header lines back into its file's comment block.
	 *
	 * This text reaches us from the editor, so it cannot be trusted to stay inside the
	 * comment it is written into: `*` followed by `/` closes the comment, and everything
	 * after it would be parsed as PHP. That sequence is the only way out of a block
	 * comment, and it is broken apart rather than refused so that pasting a code sample
	 * into the field still saves.
	 *
	 * @param string $text The preserved lines, newline-separated.
	 * @return string The comment lines to append, or '' when there is nothing to write.
	 */
	private function build_additional_metadata( $text ) {
		$kept = array();

		foreach ( explode( "\n", str_replace( array( "\r\n", "\r" ), "\n", (string) $text ) ) as $line ) {
			// A header typed in here would sit beside the real one and be ignored by
			// get_file_data(), so it is dropped: this field holds what the others do not.
			if ( ! Abstract_Pattern::is_recognised_header( $line ) ) {
				$kept[] = rtrim( str_replace( '*/', '* /', $line ) );
			}
		}

		$text = trim( implode( "\n", $kept ), "\n" );

		if ( '' === $text ) {
			return '';
		}

		$lines = array();

		foreach ( explode( "\n", $text ) as $line ) {
			$lines[] = '' === $line ? ' *' : ' * ' . $line;
		}

		// A blank line separates the headers from the rest, as theme pattern files write it.
		return " *\n" . implode( "\n", $lines ) . "\n";
	}

	/**
	 * Exports pattern image assets from the theme directory to the WordPress media library.
	 *
	 * @param Abstract_Pattern $pattern The pattern whose images should be exported.
	 * @return Abstract_Pattern Updated pattern with media library URLs.
	 */
	public function export_pattern_image_assets( $pattern ) {
		$home_url = home_url();

		/**
		 * Downloads a URL and uploads it to the media library.
		 *
		 * @param string $url Source URL.
		 * @return string|WP_Error New media library URL, or WP_Error on failure.
		 */
		$upload_image     = function ( $url ) use ( $home_url ) {
			if ( ! preg_match( '/\.(jpg|jpeg|png|gif|webp|svg)$/i', $url ) ) {
				return new WP_Error(
					'invalid_image_type',
					__( 'Asset is not a valid image type.', 'pattern-builder' ),
					array( 'url' => $url )
				);
			}

			$download_file = false;
			$file_path     = str_replace( $home_url, ABSPATH, $url );
			if ( file_exists( $file_path ) ) {
				$temp_file = wp_tempnam( basename( $file_path ) );
				if ( copy( $file_path, $temp_file ) ) {
					$download_file = $temp_file;
				}
			}

			if ( ! $download_file ) {
				$download_file = download_url( $url );
			}

			if ( is_wp_error( $download_file ) ) {
				$parsed_url = wp_parse_url( $url );
				if ( 'localhost' === $parsed_url['host'] && '80' !== ( $parsed_url['port'] ?? null ) ) {
					$download_file = download_url( str_replace( 'localhost:' . $parsed_url['port'], 'localhost:80', $url ) );
				}
			}

			if ( is_wp_error( $download_file ) ) {
				return new WP_Error(
					'image_download_failed',
					__( 'Failed to download image asset.', 'pattern-builder' ),
					array(
						'url'   => $url,
						'error' => $download_file->get_error_message(),
					)
				);
			}

			$upload_dir = wp_upload_dir();
			if ( ! is_dir( $upload_dir['path'] ) ) {
				wp_mkdir_p( $upload_dir['path'] );
			}

			$upload_file = $upload_dir['path'] . '/' . basename( $url );
			if ( file_exists( $upload_file ) ) {
				return $upload_dir['url'] . '/' . basename( $upload_file );
			}
			global $wp_filesystem;
			if ( ! $wp_filesystem ) {
				WP_Filesystem();
			}
			if ( ! $wp_filesystem->move( $download_file, $upload_file ) ) {
				return new WP_Error(
					'file_move_failed',
					__( 'Failed to move image file to uploads directory.', 'pattern-builder' ),
					array(
						'source'      => $download_file,
						'destination' => $upload_file,
					)
				);
			}

			$filetype   = wp_check_filetype( basename( $upload_file ), null );
			$attachment = array(
				'guid'           => $upload_dir['url'] . '/' . basename( $upload_file ),
				'post_mime_type' => $filetype['type'],
				'post_title'     => preg_replace( '/\.[^.]+$/', '', basename( $upload_file ) ),
				'post_content'   => '',
				'post_status'    => 'inherit',
			);

			$attachment_id = wp_insert_attachment( $attachment, $upload_file );
			if ( is_wp_error( $attachment_id ) ) {
				return new WP_Error(
					'attachment_insert_failed',
					__( 'Failed to create media library attachment.', 'pattern-builder' ),
					array(
						'file'  => $upload_file,
						'error' => $attachment_id->get_error_message(),
					)
				);
			}

			require_once ABSPATH . 'wp-admin/includes/image.php';
			$metadata = wp_generate_attachment_metadata( $attachment_id, $upload_file );
			wp_update_attachment_metadata( $attachment_id, $metadata );

			return wp_get_attachment_url( $attachment_id );
		};
		$pattern->content = preg_replace_callback(
			'/(src|href)="(' . preg_quote( $home_url, '/' ) . '[^"]+)"/',
			function ( $matches ) use ( $upload_image ) {
				$new_url = $upload_image( $matches[2] );
				if ( $new_url && ! is_wp_error( $new_url ) ) {
					return $matches[1] . '="' . $new_url . '"';
				}
				return $matches[0];
			},
			$pattern->content
		);
		$pattern->content = preg_replace_callback(
			'/"url"\s*:\s*"(' . preg_quote( $home_url, '/' ) . '[^"]+)"/',
			function ( $matches ) use ( $upload_image ) {
				$url     = $matches[1];
				$new_url = $upload_image( $url );
				if ( $new_url && ! is_wp_error( $new_url ) ) {
					return '"url":"' . $new_url . '"';
				}
				return $matches[0];
			},
			$pattern->content
		);

		return $pattern;
	}

	/**
	 * Points each URL of a file in the active theme or its parent, in a src, an href or a
	 * block's url attribute, back at get_theme_file_uri(), which is what reading a pattern
	 * file renders it from. Nothing is downloaded or copied. A parent's file that the child
	 * theme also has is pointed at the parent's copy, which is the one it rendered as.
	 *
	 * @param Abstract_Pattern $pattern The pattern about to be written.
	 * @return Abstract_Pattern
	 */
	private function restore_theme_file_links( $pattern ) {
		$child = untrailingslashit( get_stylesheet_directory_uri() );
		$bases = array_unique( array( $child, untrailingslashit( get_template_directory_uri() ) ) );
		usort(
			$bases,
			static function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);
		$bases = implode(
			'|',
			array_map(
				static function ( $base ) {
					return preg_quote( $base, '/' );
				},
				$bases
			)
		);

		$pattern->content = preg_replace_callback(
			'/(src=|href=|poster=|\sdata=|"(?:url|src|href|poster|image)"\s*:\s*)"(' . $bases . ')\/([A-Za-z0-9\/._~%-]+)"/',
			static function ( $matches ) use ( $child ) {
				$path = $matches[3];

				// A dot segment would point outside the theme.
				if ( preg_match( '#(^|/)\.{1,2}(/|$)#', $path ) ) {
					return $matches[0];
				}

				$from_parent = $child !== $matches[2] && file_exists( get_stylesheet_directory() . '/' . $path );

				return $matches[1] . '"' . Pattern_Builder_Assets::theme_reference( $path, $from_parent ) . '"';
			},
			(string) $pattern->content
		);

		// And the same file named by a style, which a pattern file writes as the same call.
		$pattern->content = preg_replace_callback(
			'/\burl\(\s*(&quot;|&#0?39;|["\']?)(' . $bases . ')\/([A-Za-z0-9\/._~%-]+)\1\s*\)/',
			static function ( $matches ) use ( $child ) {
				$path = $matches[3];

				if ( preg_match( '#(^|/)\.{1,2}(/|$)#', $path ) ) {
					return $matches[0];
				}

				$from_parent = $child !== $matches[2] && file_exists( get_stylesheet_directory() . '/' . $path );

				return 'url(' . Pattern_Builder_Assets::theme_reference( $path, $from_parent ) . ')';
			},
			(string) $pattern->content
		);

		return $pattern;
	}

	/**
	 * Points each link to a page of this site, in an href or a block's url attribute, back
	 * at home_url(), which is what reading a pattern file renders it from, so a save keeps
	 * the call and the link follows the theme to any site. A path with a query string is
	 * left as it is: esc_url() would write its entities differently, so the call could not
	 * give back the same link.
	 *
	 * @param Abstract_Pattern $pattern The pattern about to be written.
	 * @return Abstract_Pattern
	 */
	private function restore_home_links( $pattern ) {
		$pattern->content = self::replace_home_links(
			$pattern->content,
			home_url(),
			static function ( $path ) {
				$call = '' === $path ? 'home_url()' : "home_url( '" . $path . "' )";

				return '<?php echo esc_url( ' . $call . ' ); ?>';
			}
		);

		return $pattern;
	}

	/**
	 * Replaces each link that starts with a base, in an href or a block's url attribute,
	 * with what a callback makes of its path. Links into WordPress's own directories (the
	 * paths of wp-content, wp-admin and wp-includes on this site, and of WordPress itself
	 * when it lives in a directory below the home), links with a query string, and links to
	 * anywhere else are left as they are. A base with a scheme matches either scheme and
	 * any case, since a link typed by hand or kept from before a move to HTTPS is still a
	 * link to this site. The theme save, the cloud export and the cloud install all go
	 * through this, so all three agree on which links are a site's own pages.
	 *
	 * @param string   $content Block markup.
	 * @param string   $base    What the link starts with: a home URL, or a placeholder.
	 * @param callable $replace Takes the path, '' for the bare base, and returns the link.
	 * @return string
	 */
	public static function replace_home_links( $content, $base, $replace ) {
		$base = untrailingslashit( $base );
		$base = preg_match( '/^https?:\/\/(.+)$/i', $base, $matches )
			? 'https?:\/\/' . preg_quote( $matches[1], '/' )
			: preg_quote( $base, '/' );
		$skip = self::own_directory_paths();

		return preg_replace_callback(
			'/(href=|"url"\s*:\s*)"' . $base . '(\/[A-Za-z0-9\/._~%#-]*)?"/i',
			static function ( $matches ) use ( $replace, $skip ) {
				$path = isset( $matches[2] ) ? $matches[2] : '';

				foreach ( $skip as $directory ) {
					if ( $path === $directory || 0 === strpos( $path, $directory . '/' ) ) {
						return $matches[0];
					}
				}

				return $matches[1] . '"' . $replace( $path ) . '"';
			},
			(string) $content
		);
	}

	/**
	 * The paths under this site's home that are WordPress's own rather than its pages: where
	 * wp-content, wp-admin and wp-includes are, and WordPress itself when it is installed in
	 * a directory below the home. A link into one of them is a file or a screen, not a page,
	 * so it is not a link home_url() should carry.
	 *
	 * @return string[] Paths from the home, each with a leading slash and no trailing one.
	 */
	private static function own_directory_paths() {
		$home  = untrailingslashit( home_url() );
		$paths = array();

		foreach ( array( content_url(), admin_url(), includes_url(), site_url() ) as $url ) {
			$url = untrailingslashit( $url );
			if ( 0 === stripos( $url, $home . '/' ) ) {
				$paths[] = substr( $url, strlen( $home ) );
			}
		}

		return array_values( array_unique( $paths ) );
	}

	/**
	 * Moves the files a pattern shows into the theme: an image from anywhere on this site
	 * into the theme's images, and a video, an audio file, a poster or a download from the
	 * media library into its media folder. Each address becomes the call that reaches the
	 * theme's copy. A file that could not be fetched is left where it is.
	 *
	 * @param Abstract_Pattern $pattern The pattern whose files should be imported.
	 * @return Abstract_Pattern Updated pattern with theme-relative asset paths.
	 */
	private function import_pattern_image_assets( $pattern ) {
		$home_url = home_url();
		$uploads  = trailingslashit( wp_get_upload_dir()['baseurl'] );
		$moved    = array();

		/**
		 * Downloads a URL and saves it under the theme's assets directory.
		 *
		 * @param string $url Source URL.
		 * @return string|false Theme-relative path on success, false on failure.
		 */
		$download_and_save = function ( $url ) use ( $uploads, &$moved ) {
			if ( isset( $moved[ $url ] ) ) {
				return $moved[ $url ];
			}

			if ( preg_match( '/\.(jpg|jpeg|png|gif|webp|svg)$/i', $url ) ) {
				$directory = Pattern_Builder_Assets::THEME_IMAGE_DIR;
			} elseif ( 0 === stripos( $url, $uploads ) && false === strpos( $url, '?' ) && wp_check_filetype( basename( $url ) )['ext'] ) {
				// Anything else only out of the media library, and only a type it accepts.
				$directory = Pattern_Builder_Assets::THEME_MEDIA_DIR;
			} else {
				return false;
			}

			// A file of the media library that is on this server's disk is copied from
			// there: a site cannot always reach itself over HTTP, and need not.
			$on_disk       = self::upload_on_disk( $url );
			$download_file = '' === $on_disk ? download_url( $url ) : wp_tempnam( basename( $url ) );
			if ( '' !== $on_disk && ( ! $download_file || ! copy( $on_disk, $download_file ) ) ) {
				$download_file = download_url( $url );
			}

			if ( is_wp_error( $download_file ) ) {
				$parsed_url = wp_parse_url( $url );
				if ( 'localhost' === $parsed_url['host'] && '80' !== ( $parsed_url['port'] ?? null ) ) {
					$download_file = download_url( str_replace( 'localhost:' . $parsed_url['port'], 'localhost:80', $url ) );
				}
			}

			if ( is_wp_error( $download_file ) ) {
				return false;
			}

			// A file already in the theme under this name is the theme's, or another
			// pattern's: it is used when it is this very file, and never written over.
			list( $filename, $is_there ) = self::asset_name( $download_file, get_stylesheet_directory() . $directory, sanitize_file_name( basename( $url ) ) );
			$destination_path            = get_stylesheet_directory() . $directory . $filename;
			if ( $is_there ) {
				wp_delete_file( $download_file );
				$moved[ $url ] = $directory . $filename;

				return $moved[ $url ];
			}

			$allowed_dirs = array(
				dirname( $download_file ),
				get_stylesheet_directory() . '/assets',
			);
			$result       = Pattern_Builder_Security::safe_file_move( $download_file, $destination_path, $allowed_dirs );

			if ( is_wp_error( $result ) ) {
				if ( file_exists( $download_file ) ) {
					wp_delete_file( $download_file );
				}
				if ( Pattern_Builder_Security::is_guard_error( $result ) ) {
					$this->import_refusal = $result;
				}
				return false;
			}

			$moved[ $url ] = $directory . $filename;

			return $moved[ $url ];
		};

		$in_markup = preg_replace_callback(
			'/(\b(?:src|href|poster)|\sdata)="(' . preg_quote( $home_url, '/' ) . '[^"]+)"/',
			function ( $matches ) use ( $download_and_save ) {
				$new_url = $download_and_save( $matches[2] );
				if ( $new_url ) {
					return $matches[1] . '="' . Pattern_Builder_Assets::theme_reference( $new_url ) . '"';
				}
				return $matches[0];
			},
			(string) $pattern->content
		);

		// A match that gives up leaves the markup as it was rather than without it.
		if ( is_string( $in_markup ) ) {
			$pattern->content = $in_markup;
		}

		$in_attributes = preg_replace_callback(
			'/"(url|src|href|poster|image)"\s*:\s*"(' . preg_quote( $home_url, '/' ) . '[^"]+)"/',
			function ( $matches ) use ( $download_and_save ) {
				$new_url = $download_and_save( $matches[2] );
				if ( $new_url ) {
					return '"' . $matches[1] . '":"' . Pattern_Builder_Assets::theme_reference( $new_url ) . '"';
				}
				return $matches[0];
			},
			(string) $pattern->content
		);

		if ( is_string( $in_attributes ) ) {
			$pattern->content = $in_attributes;
		}

		// A picture a style names, as a background written into a block's own HTML is.
		$in_styles = preg_replace_callback(
			'/\burl\(\s*(&quot;|&#0?39;|["\']?)(' . preg_quote( $home_url, '/' ) . '[^"\'()&\s]+)\1\s*\)/',
			function ( $matches ) use ( $download_and_save ) {
				$new_url = $download_and_save( $matches[2] );
				if ( $new_url ) {
					return 'url(' . Pattern_Builder_Assets::theme_reference( $new_url ) . ')';
				}
				return $matches[0];
			},
			(string) $pattern->content
		);

		if ( is_string( $in_styles ) ) {
			$pattern->content = $in_styles;
		}

		return $pattern;
	}

	/**
	 * Where on this server's disk a file of the media library is, by its address.
	 *
	 * @param string $url An address.
	 * @return string The path; empty when the address is not under the uploads folder, names
	 *                a query, or no such file is there.
	 */
	private static function upload_on_disk( $url ) {
		$uploads = wp_get_upload_dir();
		$base    = trailingslashit( $uploads['baseurl'] );
		if ( 0 !== strpos( $url, $base ) || false !== strpos( $url, '?' ) || false !== strpos( $url, '#' ) ) {
			return '';
		}

		$relative = rawurldecode( substr( $url, strlen( $base ) ) );
		if ( preg_match( '#(^|/)\.{1,2}(/|$)#', $relative ) ) {
			return '';
		}

		$path = trailingslashit( $uploads['basedir'] ) . $relative;

		return is_file( $path ) && is_readable( $path ) ? $path : '';
	}

	/**
	 * The name a file takes in one of the theme's asset folders: its own, when nothing is
	 * there under it or what is there is the same file; otherwise its own with a number.
	 *
	 * @param string $source The file about to be moved in.
	 * @param string $folder The folder, with a trailing slash.
	 * @param string $name   The name the file would like.
	 * @return array The name to use, and whether the same file is already there under it.
	 */
	private static function asset_name( $source, $folder, $name ) {
		$dot       = strrpos( $name, '.' );
		$stem      = false === $dot ? $name : substr( $name, 0, $dot );
		$extension = false === $dot ? '' : substr( $name, $dot );
		$candidate = $name;
		$suffix    = 2;

		while ( file_exists( $folder . $candidate ) ) {
			if ( is_file( $folder . $candidate ) && filesize( $folder . $candidate ) === filesize( $source ) && md5_file( $folder . $candidate ) === md5_file( $source ) ) {
				return array( $candidate, true );
			}

			$candidate = $stem . '-' . $suffix . $extension;
			++$suffix;
		}

		return array( $candidate, false );
	}

	/**
	 * Formats block markup for readability.
	 *
	 * @param string $block_markup The block markup to format.
	 * @return string Formatted block markup.
	 */
	public function format_block_markup( $block_markup ) {
		$block_markup = $this->add_new_lines_to_block_markup( $block_markup );
		$block_markup = $this->indent_block_markup( (string) $block_markup );
		return trim( $block_markup );
	}

	/**
	 * Adds newlines around block comment markers for readability.
	 *
	 * @param string $block_markup The block markup.
	 * @return string Block markup with newlines added.
	 */
	private function add_new_lines_to_block_markup( $block_markup ) {
		$with_lines = preg_replace_callback(
			'/<!--(.*?)-->/s',
			function ( $matches ) {
				$content = trim( $matches[1] );

				$content = preg_replace( '/\R\s*/', '', $content );

				return "\n<!-- {$content} -->\n";
			},
			$block_markup
		);

		// A comment too long for the match is left as it came.
		if ( ! is_string( $with_lines ) ) {
			return $block_markup;
		}

		$block_markup = str_replace( '/ -->', '/-->', $with_lines );
		$block_markup = preg_replace( '/\n{2,}/', "\n", $block_markup );
		$block_markup = preg_replace( '/^\s*[\r\n]/m', '', $block_markup );

		return $block_markup;
	}

	/**
	 * Applies indentation to block markup based on nesting depth.
	 *
	 * @param string $block_markup The block markup to indent.
	 * @return string Indented block markup.
	 */
	private function indent_block_markup( $block_markup ) {
		$lines = array_map( 'trim', explode( "\n", $block_markup ) );
		$lines = array_values( array_filter( $lines, 'strlen' ) );

		$indent_level = 0;
		$output       = array();
		$total        = count( $lines );

		foreach ( $lines as $index => $line ) {
			$previous = $index > 0 ? $lines[ $index - 1 ] : '';
			$next     = $index + 1 < $total ? $lines[ $index + 1 ] : '';

			$is_closing_comment = (bool) preg_match( '/^<!--\s*\/[\w:-]+\s*-->$/', $line );
			$is_closing_tag     = (bool) preg_match( '/^<\/[\w:-]+>$/', $line );

			if ( $is_closing_tag || ( $is_closing_comment && ! $this->is_own_markup( $previous ) ) ) {
				$indent_level = max( $indent_level - 1, 0 );
			}

			$indent   = str_repeat( "\t", $indent_level );
			$output[] = $indent . $this->expand_pattern_content( $line, $indent );

			$is_opening_comment = preg_match( '/^<!--\s*[\w:-]+\b.*-->$/', $line ) &&
				! preg_match( '/\/\s*-->$/', $line );
			$is_opening_tag     = (bool) preg_match( '/^<([\w:-]+)(\s[^>]*)?>$/', $line );

			if ( $is_opening_tag || ( $is_opening_comment && ! $this->is_own_markup( $next ) ) ) {
				++$indent_level;
			}
		}

		return implode( "\n", $output );
	}

	/**
	 * Whether a line is a block's own HTML rather than a delimiter.
	 *
	 * @param string $line One trimmed line of block markup.
	 * @return bool
	 */
	private function is_own_markup( $line ) {
		return '' !== $line && 0 === strpos( $line, '<' ) && 0 !== strpos( $line, '<!--' );
	}

	/**
	 * Writes a pattern reference's `content` out one slot to a line.
	 *
	 * @param string $line   One trimmed line of block markup.
	 * @param string $indent The line's own indentation, for the lines it breaks onto.
	 * @return string
	 */
	private function expand_pattern_content( $line, $indent ) {
		if ( ! preg_match( '/^<!--\s+wp:pattern\s+(\{.*\})\s+(\/)?-->$/', $line, $matches ) ) {
			return $line;
		}

		$attributes = json_decode( $matches[1] );

		if ( ! $attributes instanceof \stdClass || ! isset( $attributes->content ) || ! $attributes->content instanceof \stdClass ) {
			return $line;
		}

		$flags   = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
		$slots   = get_object_vars( $attributes->content );
		$encoded = array();

		foreach ( get_object_vars( $attributes ) as $key => $value ) {
			if ( 'content' !== $key || empty( $slots ) ) {
				$encoded[] = wp_json_encode( $key, $flags ) . ':' . wp_json_encode( $value, $flags );
				continue;
			}

			$entries = array();
			foreach ( $slots as $slot => $slot_value ) {
				$entries[] = $indent . "\t" . wp_json_encode( $slot, $flags ) . ':' . wp_json_encode( $slot_value, $flags );
			}

			$encoded[] = wp_json_encode( $key, $flags ) . ":{\n" . implode( ",\n", $entries ) . "\n" . $indent . '}';
		}

		return '<!-- wp:pattern {' . implode( ',', $encoded ) . '}' . ( $matches[2] ? ' /' : ' ' ) . '-->';
	}
}
