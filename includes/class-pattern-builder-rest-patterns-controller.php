<?php
// phpcs:disable WordPress.NamingConventions.ValidVariableName -- camelCase fields intentionally mirror the JS AbstractPattern class.

namespace TwentyBellows\PatternBuilder;

use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * REST controller for block patterns.
 */
class Pattern_Builder_REST_Patterns_Controller extends WP_REST_Controller {
	/**
	 * Post type.
	 *
	 * @var string
	 */
	protected $post_type;

	/**
	 * Pattern file store.
	 *
	 * @var Pattern_File_Store
	 */
	protected $store;

	/**
	 * Constructor.
	 *
	 * @param string $post_type Post type.
	 */
	public function __construct( $post_type = 'pb_pattern' ) {
		$this->post_type = $post_type;
		$obj             = get_post_type_object( $post_type );
		$this->rest_base = ! empty( $obj->rest_base ) ? $obj->rest_base : 'patterns';
		$this->namespace = ! empty( $obj->rest_namespace ) ? $obj->rest_namespace : 'pattern-builder/v1';
		$this->store     = new Pattern_File_Store();
	}

	/**
	 * Registers the controller's routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
					'args'                => array(
						'source' => array(
							'description' => __( 'Which patterns to list. Omitted, the ones this site owns — theme files and user patterns. `plugin` lists the ones a plugin registered instead, which are read-only and are asked for separately because a pattern plugin can register hundreds.', 'pattern-builder' ),
							'type'        => 'string',
							'enum'        => array( 'plugin' ),
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'create_item_permissions_check' ),
					'args'                => $this->get_endpoint_args_for_item_schema( WP_REST_Server::CREATABLE ),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\/\w%-]+)',
			array(
				'args'   => array(
					'id' => array(
						'description' => __( 'The namespaced name of the theme pattern.', 'pattern-builder' ),
						'type'        => 'string',
					),
				),
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'update_items_permissions_check' ),
					'args'                => array_merge(
						$this->get_endpoint_args_for_item_schema( WP_REST_Server::EDITABLE ),
						array(
							'confirmedOverrides' => array(
								'description' => __( 'Whether to save a change that turns off or renames overrides other places fill. Without it such a change is not saved and the answer is those places, under the error code pattern_builder_overrides_in_use; any other change is saved either way.', 'pattern-builder' ),
								'type'        => 'boolean',
								'default'     => false,
							),
						)
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'update_items_permissions_check' ),
					'args'                => array(
						'confirmed' => array(
							'description' => __( 'Whether to delete a pattern that is in use. Without it, a pattern placed anywhere is not deleted and the answer is its instances, under the error code pattern_builder_pattern_in_use; a pattern nothing places is deleted either way. Every place that used a deleted pattern shows nothing from then on.', 'pattern-builder' ),
							'type'        => 'boolean',
							'default'     => false,
						),
					),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);
	}

	/**
	 * Checks whether the user can read patterns.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return true|WP_Error
	 */
	public function get_items_permissions_check( $request ) {
		if ( current_user_can( 'edit_posts' ) ) {
			return true;
		}

		return new WP_Error(
			'rest_cannot_read_patterns',
			__( 'Sorry, you are not allowed to view patterns.', 'pattern-builder' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * Checks whether the user can create, update, or delete theme patterns.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return true|WP_Error
	 */
	public function update_items_permissions_check( $request ) {
		if ( current_user_can( 'edit_theme_options' ) ) {
			return true;
		}

		return new WP_Error(
			'rest_cannot_manage_patterns',
			__( 'Sorry, you are not allowed to manage theme patterns.', 'pattern-builder' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * Checks whether the user can create a pattern: a theme pattern for whoever manages the
	 * theme, and a duplicate of a user pattern for whoever may read it and create another.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return true|WP_Error
	 */
	public function create_item_permissions_check( $request ) {
		$source = $this->user_pattern_to_duplicate( $request );

		if ( null !== $source
			&& current_user_can( get_post_type_object( 'wp_block' )->cap->create_posts )
			&& current_user_can( 'read_post', (int) $source->id ) ) {
			return true;
		}

		return $this->update_items_permissions_check( $request );
	}

	/**
	 * The user pattern a request asks to duplicate, which is one the library lists.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return Abstract_Pattern|null
	 */
	protected function user_pattern_to_duplicate( $request ) {
		$id = (string) $request['duplicateOf'];

		if ( ! ctype_digit( $id ) ) {
			return null;
		}

		foreach ( $this->store->get_user_patterns() as $pattern ) {
			if ( (int) $pattern->id === (int) $id ) {
				return $pattern;
			}
		}

		return null;
	}

	/**
	 * Lists the patterns this site owns — theme file patterns and user patterns — or, asked
	 * for them, the read-only ones a plugin registered.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response
	 */
	public function get_items( $request ) {
		$found = 'plugin' === $request['source']
			? $this->store->get_plugin_patterns()
			: array_merge( $this->store->get_theme_patterns(), $this->store->get_user_patterns() );

		$items = array();

		foreach ( $found as $pattern ) {
			$items[] = $this->prepare_pattern_for_response( $pattern, $request );
		}

		return rest_ensure_response( $items );
	}

	/**
	 * Returns a single theme pattern.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item( $request ) {
		$pattern = $this->find_pattern( $request['id'] );

		if ( null === $pattern ) {
			return $this->not_found_error();
		}

		return rest_ensure_response( $this->prepare_pattern_for_response( $pattern, $request ) );
	}

	/**
	 * Creates a theme pattern.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		$from_post = null;

		if ( ! empty( $request['duplicateOf'] ) ) {
			return $this->duplicate_pattern( $request );
		}

		if ( ! empty( $request['fromPlugin'] ) ) {
			return $this->copy_plugin_pattern( $request );
		}

		if ( ! empty( $request['fromWpBlock'] ) ) {
			$from_post = get_post( (int) $request['fromWpBlock'] );

			if ( ! $from_post || 'wp_block' !== $from_post->post_type ) {
				return new WP_Error(
					'pattern_builder_wp_block_not_found',
					__( 'No user pattern was found to convert.', 'pattern-builder' ),
					array( 'status' => 404 )
				);
			}

			$pattern = Abstract_Pattern::from_post( $from_post );
		} else {
			if ( ! is_string( $request['title'] ) || '' === trim( $request['title'] ) ) {
				return new WP_Error(
					'pattern_builder_missing_title',
					__( 'A pattern needs a title.', 'pattern-builder' ),
					array( 'status' => 400 )
				);
			}

			$pattern = new Abstract_Pattern( array( 'title' => $request['title'] ) );
		}

		$pattern = $this->apply_request_to_pattern( $pattern, $request );

		if ( ! $from_post && ( ! is_string( $request['name'] ) || '' === $request['name'] ) ) {
			// A title is what was typed: the name comes from it, numbered if the theme has it.
			$pattern->name = $this->store->available_theme_name( $pattern->title );
		} elseif ( false === strpos( $pattern->name, '/' ) ) {
			$pattern->name = get_stylesheet() . '/' . $pattern->name;
		}

		$pattern->source   = 'theme';
		$pattern->id       = $pattern->name;
		$pattern->filePath = null;

		if ( null !== $this->store->find_theme_pattern( $pattern->name ) ) {
			return new WP_Error(
				'pattern_builder_pattern_exists',
				__( 'A theme pattern with this name already exists.', 'pattern-builder' ),
				array( 'status' => 400 )
			);
		}

		$repointed = null;
		$removed   = array();

		if ( $from_post ) {
			$saved = $this->store->convert_user_pattern_to_theme( $from_post, $pattern, $this->get_save_options( $request ), $repointed, $removed );
		} else {
			$saved = $this->store->update_theme_pattern( $pattern, $this->get_save_options( $request ), $removed );
		}

		if ( is_wp_error( $saved ) ) {
			return $this->as_rest_error( $saved );
		}

		$data            = $this->with_repointed( $this->prepare_pattern_for_response( $saved, $request ), $repointed );
		$data['removed'] = Pattern_Builder_Site_Data::report( $removed );

		$response = rest_ensure_response( $data );
		$response->set_status( 201 );

		return $response;
	}

	/**
	 * Updates a theme pattern, writing its file.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		$pattern = $this->find_pattern( $request['id'] );

		if ( null === $pattern ) {
			return $this->not_found_error();
		}

		$original = clone $pattern;
		$pattern  = $this->apply_request_to_pattern( $pattern, $request );
		$renamed  = $pattern->name !== $original->name;
		if ( $renamed ) {
			// The old file goes once the new one is written, so whether it can is asked first.
			$movable = $this->store->guard_slug_change( $original );
			if ( is_wp_error( $movable ) ) {
				return $this->as_rest_error( $movable );
			}

			$pattern->filePath = null;
			$pattern->id       = $pattern->name;
		}

		if ( 'user' !== $request['source'] && ! rest_sanitize_boolean( $request['confirmedOverrides'] ) ) {
			$stranded = self::overrides_in_use_error( $original, (string) $pattern->content );
			if ( $stranded ) {
				return $stranded;
			}
		}

		$options = $this->get_save_options( $request );

		// A rename: the one header line changes and the rest of the file is not rewritten.
		if ( 'user' !== $request['source'] && $pattern->title !== $original->title ) {
			$as_titled        = clone $original;
			$as_titled->title = $pattern->title;

			if ( get_object_vars( $as_titled ) === get_object_vars( $pattern ) ) {
				$options['title_only'] = true;
			}
		}

		if ( 'user' === $request['source'] ) {
			$repointed = null;
			$converted = $this->store->convert_theme_pattern_to_user( $pattern, $repointed );

			if ( is_wp_error( $converted ) ) {
				return $this->as_rest_error( $converted );
			}

			return rest_ensure_response( $this->with_repointed( $this->prepare_pattern_for_response( $converted, $request ), $repointed ) );
		}

		if ( $renamed ) {
			// Under a new name the pattern holds what its file held under the old one.
			$options['carried_site_patterns'] = $this->store->site_patterns_held_by( $original );
		}

		$removed = array();
		$saved   = $this->store->update_theme_pattern( $pattern, $options, $removed );

		if ( is_wp_error( $saved ) ) {
			return $this->as_rest_error( $saved );
		}

		if ( $renamed ) {
			$deleted = $this->store->delete_theme_pattern( $original );

			if ( is_wp_error( $deleted ) ) {
				return $this->as_rest_error( $deleted );
			}
		}

		$data            = $this->prepare_pattern_for_response( $saved, $request );
		$data['removed'] = Pattern_Builder_Site_Data::report( $removed );

		return rest_ensure_response( $data );
	}

	/**
	 * The refusal of an update that would take a name away from places that fill it: a block's
	 * overrides turned off, or the block renamed. Each such place would show the pattern's own
	 * content again with nothing to say so, so the update is made only once someone has been
	 * shown them.
	 *
	 * @param Abstract_Pattern $original The pattern as it is stored.
	 * @param string           $content  The markup about to be stored.
	 * @return WP_Error|null The refusal, carrying `removed`, `added` and `places`; null when
	 * nothing fills a name that goes.
	 */
	protected static function overrides_in_use_error( Abstract_Pattern $original, $content ) {
		if ( (string) $original->content === $content ) {
			return null;
		}

		$lost = Pattern_Builder_Usage::overrides_lost( $original, $content );
		if ( ! $lost['places'] ) {
			return null;
		}

		$places = array();
		foreach ( $lost['places'] as $place ) {
			$place['names'] = $place['keys'];
			unset( $place['keys'] );
			$places[] = $place;
		}

		return new WP_Error(
			'pattern_builder_overrides_in_use',
			sprintf(
				/* translators: %s: the names of blocks, e.g. "Title, Price". */
				__( 'The pattern was not saved. These blocks no longer allow overrides under the name other places fill: %s. Each of those places would show the pattern’s own content instead. To go ahead, save the pattern on its own, and confirm when asked.', 'pattern-builder' ),
				implode( ', ', array_values( array_unique( array_merge( ...array_column( $places, 'names' ) ) ) ) )
			),
			array(
				'status'  => 409,
				'removed' => $lost['removed'],
				'added'   => $lost['added'],
				'places'  => $places,
			)
		);
	}

	/**
	 * Deletes a theme pattern's file. One that is placed somewhere is deleted only when the
	 * request says `confirmed`; otherwise the answer is where it is placed.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_item( $request ) {
		$pattern = $this->find_pattern( $request['id'] );

		if ( null === $pattern ) {
			return $this->not_found_error();
		}

		$previous = $this->prepare_pattern_for_response( $pattern, $request );
		$deleted  = $this->store->delete_pattern( $pattern, rest_sanitize_boolean( $request['confirmed'] ) );

		if ( is_wp_error( $deleted ) ) {
			return $this->as_rest_error( $deleted );
		}

		return rest_ensure_response(
			array(
				'deleted'  => true,
				'previous' => $previous,
			)
		);
	}

	/**
	 * Duplicates a pattern: a theme pattern into a theme pattern, a user pattern into a user
	 * pattern.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error The new pattern.
	 */
	protected function duplicate_pattern( WP_REST_Request $request ) {
		$id      = (string) $request['duplicateOf'];
		$pattern = $this->store->find_theme_pattern( $id );

		if ( null === $pattern ) {
			$pattern = $this->user_pattern_to_duplicate( $request );
		}

		if ( null === $pattern ) {
			$pattern = $this->store->find_plugin_pattern( $id );
		}

		if ( null === $pattern ) {
			return new WP_Error(
				'pattern_builder_pattern_not_found',
				__( 'No pattern was found to duplicate.', 'pattern-builder' ),
				array( 'status' => 404 )
			);
		}

		$title = $request['title'];
		if ( is_array( $title ) && isset( $title['raw'] ) ) {
			$title = $title['raw'];
		}

		$removed = array();
		$copy    = $this->store->duplicate_pattern( $pattern, is_string( $title ) ? $title : '', $removed );

		if ( is_wp_error( $copy ) ) {
			return $this->as_rest_error( $copy );
		}

		$data            = $this->prepare_pattern_for_response( $copy, $request );
		$data['removed'] = Pattern_Builder_Site_Data::report( $removed );

		$response = rest_ensure_response( $data );
		$response->set_status( 201 );

		return $response;
	}

	/**
	 * Adds what a conversion rewrote to its response, so the editor can bring its own copies
	 * of those posts up to date.
	 *
	 * @param array      $data The pattern, prepared for a response.
	 * @param array|null $repointed What Pattern_Builder_References::repoint_everywhere()
	 * reported, or null when nothing was converted.
	 * @return array
	 */
	protected function with_repointed( array $data, $repointed ) {
		if ( is_array( $repointed ) ) {
			$data['repointed'] = array(
				'posts' => $repointed['posts'],
				'files' => Pattern_Builder_References::without_paths( $repointed['files'] ),
			);
		}

		return $data;
	}

	/**
	 * Copies a pattern a plugin registered into the theme, with everything it places.
	 *
	 * Only into the theme: a section has to stay reachable by `core/pattern`, which resolves
	 * against the block pattern registry, and a `wp_block` is never in it. The same reason
	 * makes a cloud install land a dependency as a theme pattern.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	protected function copy_plugin_pattern( WP_REST_Request $request ) {
		if ( 'user' === $request['source'] ) {
			return new WP_Error(
				'pattern_builder_plugin_copy_is_theme_only',
				__( 'A plugin pattern can only be copied into the theme. The patterns it places have to stay in the block pattern registry to be reachable, and a user pattern is never in it.', 'pattern-builder' ),
				array( 'status' => 400 )
			);
		}

		$plugin_pattern = $this->store->find_plugin_pattern( (string) $request['fromPlugin'] );

		if ( null === $plugin_pattern ) {
			return new WP_Error(
				'pattern_builder_plugin_pattern_not_found',
				__( 'No plugin on this site registers a pattern with that name.', 'pattern-builder' ),
				array( 'status' => 404 )
			);
		}

		$copied = $this->store->copy_plugin_pattern( $plugin_pattern, $this->copy_overrides( $request ) );

		if ( is_wp_error( $copied ) ) {
			return $this->as_rest_error( $copied );
		}

		$data                   = $this->prepare_pattern_for_response( $copied['pattern'], $request );
		$data['created']        = $copied['created'];
		$data['copied']         = $copied['copied'];
		$data['unresolved']     = $copied['unresolved'];
		$data['categoriesLeft'] = $copied['categoriesLeft'];
		$data['removed']        = Pattern_Builder_Site_Data::report( $copied['removed'] );

		$response = rest_ensure_response( $data );
		$response->set_status( $copied['created'] ? 201 : 200 );

		return $response;
	}

	/**
	 * The fields a copy request sets on the copy itself, as against on the patterns it brings
	 * with it — which keep the names and titles they were registered under.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return array
	 */
	protected function copy_overrides( WP_REST_Request $request ) {
		$overrides = array();
		$title     = $request['title'];

		if ( is_array( $title ) && isset( $title['raw'] ) ) {
			$title = $title['raw'];
		}

		if ( is_string( $title ) && '' !== trim( $title ) ) {
			$overrides['title'] = $title;
		}

		if ( is_string( $request['name'] ) && '' !== $request['name'] ) {
			$overrides['name'] = $request['name'];
		}

		return $overrides;
	}

	/**
	 * Finds a theme pattern for a route's `id` parameter.
	 *
	 * @param string $id The namespaced pattern name.
	 * @return Abstract_Pattern|null
	 */
	protected function find_pattern( $id ) {
		if ( ! is_string( $id ) || '' === $id ) {
			return null;
		}

		return $this->store->find_theme_pattern( rawurldecode( $id ) );
	}

	/**
	 * Overlays a request's parameters onto a pattern.
	 *
	 * @param Abstract_Pattern $pattern The pattern to update.
	 * @param WP_REST_Request  $request The request.
	 * @return Abstract_Pattern
	 */
	protected function apply_request_to_pattern( Abstract_Pattern $pattern, WP_REST_Request $request ) {
		$title = $request['title'];
		if ( is_array( $title ) && isset( $title['raw'] ) ) {
			$title = $title['raw'];
		}
		if ( is_string( $title ) && '' !== trim( $title ) ) {
			$pattern->title = $title;
		}

		$content = $request['content'];
		if ( is_array( $content ) && isset( $content['raw'] ) ) {
			$content = $content['raw'];
		}
		if ( is_string( $content ) ) {
			$pattern->content = $content;
		}

		if ( is_string( $request['name'] ) && '' !== $request['name'] ) {
			$pattern->name = $request['name'];
		}

		if ( is_string( $request['description'] ) ) {
			$pattern->description = $request['description'];
		}

		if ( is_string( $request['additionalMetadata'] ) ) {
			$pattern->additionalMetadata = $request['additionalMetadata'];
		}

		foreach ( array( 'categories', 'keywords', 'blockTypes', 'postTypes', 'templateTypes' ) as $list_field ) {
			if ( is_array( $request[ $list_field ] ) ) {
				$pattern->{$list_field} = array_values( array_filter( array_map( 'strval', $request[ $list_field ] ), 'strlen' ) );
			}
		}

		if ( null !== $request['inserter'] ) {
			$pattern->inserter = rest_sanitize_boolean( $request['inserter'] );
		}

		if ( null !== $request['synced'] ) {
			$pattern->synced = rest_sanitize_boolean( $request['synced'] );
		}

		// Sent as null to take the width away, which is not the same as not being sent.
		if ( $request->has_param( 'viewportWidth' ) ) {
			$width                  = (int) $request['viewportWidth'];
			$pattern->viewportWidth = $width > 0 ? $width : null;
		}

		return $pattern;
	}

	/**
	 * Reads the save options this plugin's editor tools append to requests.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return array Options for Pattern_File_Store::update_theme_pattern().
	 */
	protected function get_save_options( WP_REST_Request $request ) {
		$options = array();

		if ( 'true' === $request->get_param( 'patternBuilderLocalize' ) ) {
			$options['localize'] = true;
		}

		if ( 'false' === $request->get_param( 'patternBuilderImportImages' ) ) {
			$options['import_images'] = false;
		}

		return $options;
	}

	/**
	 * Shapes a pattern the way the editor's entity layer expects.
	 *
	 * @param Abstract_Pattern $pattern The pattern.
	 * @param WP_REST_Request  $request The request.
	 * @return array The response data.
	 */
	protected function prepare_pattern_for_response( Abstract_Pattern $pattern, $request ) {
		$is_theme  = 'theme' === $pattern->source;
		$is_plugin = 'plugin' === $pattern->source;

		$data = array(
			'id'                 => $is_theme ? $pattern->name : $pattern->id,
			'name'               => $pattern->name,
			'slug'               => $is_theme ? $pattern->name : basename( (string) $pattern->name ),
			'type'               => $is_theme ? $this->post_type : 'wp_block',
			'status'             => 'publish',
			'title'              => array(
				'raw'      => $pattern->title,
				'rendered' => $pattern->title,
			),
			'content'            => array(
				'raw'           => $pattern->content,
				'block_version' => block_version( $pattern->content ),
			),
			'description'        => $pattern->description,
			'categories'         => array_values( $pattern->categories ),
			'keywords'           => array_values( $pattern->keywords ),
			'blockTypes'         => array_values( $pattern->blockTypes ),
			'postTypes'          => array_values( $pattern->postTypes ),
			'templateTypes'      => array_values( $pattern->templateTypes ),
			'inserter'           => (bool) $pattern->inserter,
			'synced'             => (bool) $pattern->synced,
			'viewportWidth'      => $pattern->viewportWidth,
			'source'             => $pattern->source,
			'origin'             => (string) $pattern->origin,
			'cloud'              => (string) $pattern->cloud,
			'additionalMetadata' => (string) $pattern->additionalMetadata,
			'hasCustomPhp'       => (bool) $pattern->hasCustomPhp,
		);

		if ( $is_plugin ) {
			// A plugin pattern is not an entity. There is no post type behind it and no route
			// that writes it, so it carries neither a type nor links — only the name of what
			// registered it.
			unset( $data['type'] );
			$data['plugin'] = $pattern->plugin;
		}

		if ( $is_theme && current_user_can( 'edit_theme_options' ) ) {
			$data['filePath'] = $pattern->filePath;
		}

		if ( $is_theme ) {
			$self = rest_url( $this->namespace . '/' . $this->rest_base . '/' . $pattern->name );

			$data['_links'] = array(
				'self'       => array(
					array( 'href' => $self ),
				),
				'collection' => array(
					array( 'href' => rest_url( $this->namespace . '/' . $this->rest_base ) ),
				),
			);
			if ( current_user_can( 'edit_theme_options' ) ) {
				$data['_links']['wp:action-publish'] = array(
					array( 'href' => $self ),
				);
			}

			if ( current_user_can( 'unfiltered_html' ) ) {
				$data['_links']['wp:action-unfiltered-html'] = array(
					array( 'href' => $self ),
				);
			}
		}

		return $data;
	}

	/**
	 * Turns a store error into a proper REST error response.
	 *
	 * @param WP_Error $error The error.
	 * @return WP_Error The error, with a status the REST server understands.
	 */
	protected function as_rest_error( WP_Error $error ) {
		$data = $error->get_error_data();

		if ( ! is_array( $data ) || empty( $data['status'] ) ) {
			$error->add_data( array( 'status' => 500 ) );
		}

		return $error;
	}

	/**
	 * The error for a pattern the theme does not have.
	 *
	 * @return WP_Error
	 */
	protected function not_found_error() {
		return new WP_Error(
			'pattern_builder_pattern_not_found',
			__( 'No theme pattern with that name exists.', 'pattern-builder' ),
			array( 'status' => 404 )
		);
	}

	/**
	 * Retrieves the pattern schema.
	 *
	 * @return array Item schema data.
	 */
	public function get_item_schema() {
		if ( $this->schema ) {
			return $this->add_additional_fields_schema( $this->schema );
		}

		$this->schema = array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => $this->post_type,
			'type'       => 'object',
			'properties' => array(
				'id'                 => array(
					'description' => __( 'Pattern identity: the namespaced name for theme patterns, the post ID for user patterns.', 'pattern-builder' ),
					'type'        => array( 'string', 'integer' ),
					'readonly'    => true,
				),
				'name'               => array(
					'description' => __( 'Namespaced pattern name.', 'pattern-builder' ),
					'type'        => 'string',
				),
				'slug'               => array(
					'description' => __( 'Pattern slug.', 'pattern-builder' ),
					'type'        => 'string',
					'readonly'    => true,
				),
				'type'               => array(
					'description' => __( 'Entity type of the pattern.', 'pattern-builder' ),
					'type'        => 'string',
					'readonly'    => true,
				),
				'status'             => array(
					'description' => __( 'Pattern status.', 'pattern-builder' ),
					'type'        => 'string',
					'readonly'    => true,
				),
				'title'              => array(
					'description' => __( 'Pattern title.', 'pattern-builder' ),
					'type'        => array( 'string', 'object' ),
					'properties'  => array(
						'raw'      => array( 'type' => 'string' ),
						'rendered' => array(
							'type'     => 'string',
							'readonly' => true,
						),
					),
				),
				'content'            => array(
					'description' => __( 'Pattern block markup.', 'pattern-builder' ),
					'type'        => array( 'string', 'object' ),
					'properties'  => array(
						'raw'           => array( 'type' => 'string' ),
						'block_version' => array(
							'type'     => 'integer',
							'readonly' => true,
						),
					),
				),
				'description'        => array(
					'description' => __( 'Pattern description.', 'pattern-builder' ),
					'type'        => 'string',
				),
				'categories'         => array(
					'description' => __( 'Pattern category slugs.', 'pattern-builder' ),
					'type'        => 'array',
					'items'       => array( 'type' => 'string' ),
				),
				'keywords'           => array(
					'description' => __( 'Pattern keywords.', 'pattern-builder' ),
					'type'        => 'array',
					'items'       => array( 'type' => 'string' ),
				),
				'blockTypes'         => array(
					'description' => __( 'Block types this pattern is offered for.', 'pattern-builder' ),
					'type'        => 'array',
					'items'       => array( 'type' => 'string' ),
				),
				'postTypes'          => array(
					'description' => __( 'Post types this pattern is limited to.', 'pattern-builder' ),
					'type'        => 'array',
					'items'       => array( 'type' => 'string' ),
				),
				'templateTypes'      => array(
					'description' => __( 'Template types this pattern is offered for.', 'pattern-builder' ),
					'type'        => 'array',
					'items'       => array( 'type' => 'string' ),
				),
				'inserter'           => array(
					'description' => __( 'Whether the pattern is offered by the block inserter.', 'pattern-builder' ),
					'type'        => 'boolean',
				),
				'synced'             => array(
					'description' => __( 'Whether inserted copies of the pattern stay linked to it.', 'pattern-builder' ),
					'type'        => 'boolean',
				),
				'viewportWidth'      => array(
					'description' => __( 'Intended viewport width when previewing the pattern, in pixels.', 'pattern-builder' ),
					'type'        => array( 'integer', 'null' ),
				),
				'source'             => array(
					'description' => __( 'Where the pattern lives: a theme file, the database, or a plugin that registered it. A plugin pattern is read-only.', 'pattern-builder' ),
					'type'        => 'string',
					'enum'        => array( 'theme', 'user', 'plugin' ),
				),
				'plugin'             => array(
					'description' => __( 'What registered a plugin pattern, as a label to show. Empty for a theme or user pattern.', 'pattern-builder' ),
					'type'        => 'string',
					'readonly'    => true,
				),
				'origin'             => array(
					'description' => __( 'The cloud pattern this one was first copied from, or empty when it is original work here.', 'pattern-builder' ),
					'type'        => 'string',
					'readonly'    => true,
				),
				'cloud'              => array(
					'description' => __( 'The name of this pattern’s copy on the cloud, or empty when it has none.', 'pattern-builder' ),
					'type'        => 'string',
					'readonly'    => true,
				),
				'additionalMetadata' => array(
					'description' => __( 'Lines of the pattern file’s header comment that are not headers Pattern Builder reads, kept verbatim. Always empty for a user pattern, which has no file.', 'pattern-builder' ),
					'type'        => 'string',
				),
				'hasCustomPhp'       => array(
					'description' => __( 'Whether the pattern’s file holds PHP beyond the calls Pattern Builder writes back itself, for localized text, the theme’s own files and links to the site’s own pages. Such a file can be read and rendered but not written, because reading it runs it and keeps the output.', 'pattern-builder' ),
					'type'        => 'boolean',
					'readonly'    => true,
				),
				'fromWpBlock'        => array(
					'description' => __( 'On creation, the ID of a wp_block post to convert into this theme pattern.', 'pattern-builder' ),
					'type'        => 'integer',
				),
				'duplicateOf'        => array(
					'description' => __( 'On creation, the pattern to duplicate: a theme pattern’s namespaced name, which makes another theme pattern, or a user pattern’s post ID, which makes another user pattern. The copy carries everything but the slug, the cloud reference and a plugin origin, and is titled as WordPress titles a duplicate unless a title is sent. Only the title is read from the rest of the request. A plugin pattern is copied with fromPlugin instead.', 'pattern-builder' ),
					'type'        => array( 'string', 'integer' ),
				),
				'fromPlugin'         => array(
					'description' => __( 'On creation, the registered name of a plugin pattern to copy into the theme, with every pattern it places. The plugin keeps its own. A plugin pattern the theme already carries a copy of is answered with that copy rather than copied again, so the request is safe to repeat.', 'pattern-builder' ),
					'type'        => 'string',
				),
			),
		);

		return $this->add_additional_fields_schema( $this->schema );
	}
}
