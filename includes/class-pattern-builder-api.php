<?php
namespace TwentyBellows\PatternBuilder;

use WP_Error;
use WP_REST_Response;

require_once __DIR__ . '/class-pattern-builder-abstract-pattern.php';
require_once __DIR__ . '/class-pattern-file-store.php';

/**
 * First-party REST endpoints that are not part of the patterns controller.
 */
class Pattern_Builder_API {
	/**
	 * Pattern file store.
	 *
	 * @var Pattern_File_Store
	 */
	private $store;

	/**
	 * Constructor: hooks route registration.
	 */
	public function __construct() {
		$this->store = new Pattern_File_Store();

		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'pattern_builder_binding_fields', array( $this, 'add_post_data_fields' ), 10, 2 );
	}

	/**
	 * Registers the plugin's non-entity REST routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			'pattern-builder/v1',
			'/process-theme',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'process_theme_patterns' ),
				'permission_callback' => array( $this, 'write_permission_callback' ),
			)
		);

		register_rest_route(
			'pattern-builder/v1',
			'/conversion',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_conversion_preview' ),
				'permission_callback' => array( $this, 'convert_permission_callback' ),
				'args'                => array(
					'type' => array(
						'description' => __( 'What the pattern is now.', 'pattern-builder' ),
						'type'        => 'string',
						'enum'        => array( 'theme', 'user' ),
						'required'    => true,
					),
					'id'   => array(
						'description' => __( 'A theme pattern\'s namespaced name, or a user pattern\'s post ID.', 'pattern-builder' ),
						'type'        => 'string',
						'required'    => true,
					),
				),
			)
		);

		register_rest_route(
			'pattern-builder/v1',
			'/theme-tokens',
			array(
				'args' => array(
					'type' => array(
						'description' => __( 'What the pattern is now.', 'pattern-builder' ),
						'type'        => 'string',
						'enum'        => array( 'user', 'plugin' ),
						'required'    => true,
					),
					'id'   => array(
						'description' => __( 'A user pattern\'s post ID, or a plugin pattern\'s registered name.', 'pattern-builder' ),
						'type'        => 'string',
						'required'    => true,
					),
				),
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_theme_tokens' ),
					'permission_callback' => array( $this, 'convert_permission_callback' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'add_theme_tokens' ),
					'permission_callback' => array( $this, 'convert_permission_callback' ),
				),
			)
		);

		register_rest_route(
			'pattern-builder/v1',
			'/instances',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_instances' ),
				'permission_callback' => array( $this, 'instances_permission_callback' ),
				'args'                => array(
					'type' => array(
						'description' => __( 'What the pattern is.', 'pattern-builder' ),
						'type'        => 'string',
						'enum'        => array( 'theme', 'user' ),
						'required'    => true,
					),
					'id'   => array(
						'description' => __( 'A theme pattern\'s namespaced name, or a user pattern\'s post ID.', 'pattern-builder' ),
						'type'        => 'string',
						'required'    => true,
					),
				),
			)
		);

		register_rest_route(
			'pattern-builder/v1',
			'/filled-overrides',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_filled_overrides' ),
				'permission_callback' => array( $this, 'filled_overrides_permission_callback' ),
				'args'                => array(
					'type'  => array(
						'description' => __( 'What the pattern is.', 'pattern-builder' ),
						'type'        => 'string',
						'enum'        => array( 'theme', 'user' ),
						'required'    => true,
					),
					'id'    => array(
						'description' => __( 'A theme pattern\'s namespaced name, or a user pattern\'s post ID.', 'pattern-builder' ),
						'type'        => 'string',
						'required'    => true,
					),
					'names' => array(
						'description' => __( 'The names of the blocks that allow overrides to ask about.', 'pattern-builder' ),
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
						'required'    => true,
					),
				),
			)
		);

		register_rest_route(
			'pattern-builder/v1',
			'/categories',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'add_theme_category' ),
				'permission_callback' => array( $this, 'write_permission_callback' ),
				'args'                => array(
					'label' => array(
						'description'       => __( 'The category\'s label, as the inserter shows it.', 'pattern-builder' ),
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'name'  => array(
						'description'       => __( 'The category\'s slug. Made from the label when omitted.', 'pattern-builder' ),
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_title',
					),
				),
			)
		);

		register_rest_route(
			'pattern-builder/v1',
			'/binding-fields',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_binding_fields' ),
				'permission_callback' => array( $this, 'read_permission_callback' ),
				'args'                => array(
					'post_type' => array(
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'sanitize_key',
					),
				),
			)
		);
	}

	/**
	 * Permission callback for read-only endpoints.
	 *
	 * @return true|WP_Error
	 */
	public function read_permission_callback() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'Sorry, you are not allowed to read pattern data.', 'pattern-builder' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		return true;
	}

	/**
	 * Whether the user may ask what converting a pattern would touch: whoever may convert one.
	 *
	 * @return true|WP_Error
	 */
	public function convert_permission_callback() {
		if ( ! current_user_can( 'edit_theme_options' ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'Sorry, you are not allowed to manage theme patterns.', 'pattern-builder' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		return true;
	}

	/**
	 * Whether the user may ask where a pattern is placed: whoever may delete it, which for a
	 * user pattern is whoever may delete that post.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return true|WP_Error
	 */
	public function instances_permission_callback( $request ) {
		$allowed = 'user' === $request['type']
			? current_user_can( 'delete_post', (int) $request['id'] )
			: current_user_can( 'edit_theme_options' );

		if ( ! $allowed ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'Sorry, you are not allowed to manage this pattern.', 'pattern-builder' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		return true;
	}

	/**
	 * The places that reference the pattern a request names by `type` and `id`.
	 *
	 * @param WP_REST_Request       $request The request.
	 * @param Abstract_Pattern|null $pattern Set to the theme pattern the request names, so
	 * the theme is read for it once.
	 * @return array|null What Pattern_Builder_References::places() answers, or null when
	 * there is no such pattern.
	 */
	private function places_of_requested_pattern( $request, &$pattern = null ) {
		$is_theme = 'theme' === $request['type'];
		$pattern  = $is_theme ? $this->store->find_theme_pattern( (string) $request['id'] ) : null;
		$exists   = $is_theme
			? null !== $pattern
			: 'wp_block' === get_post_type( (int) $request['id'] );

		if ( ! $exists ) {
			return null;
		}

		return Pattern_Builder_References::places( $is_theme ? 'slug:' . $request['id'] : 'ref:' . (int) $request['id'] );
	}

	/**
	 * What converting a pattern to the other storage would touch, without touching it.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error {
	 *     blockers:  array[] What refuses the conversion; empty when it can go ahead.
	 *     files:     array[] Theme files whose reference would be rewritten.
	 *     posts:     array[] The first rows whose reference would be rewritten.
	 *     postTotal: int     How many rows in all.
	 * }
	 */
	public function get_conversion_preview( $request ) {
		$pattern = null;
		$places  = $this->places_of_requested_pattern( $request, $pattern );

		if ( null === $places ) {
			return new WP_Error(
				'pattern_builder_pattern_not_found',
				__( 'No pattern was found to convert.', 'pattern-builder' ),
				array( 'status' => 404 )
			);
		}

		$is_theme = 'theme' === $request['type'];

		// Either conversion changes the theme's files, so whether it can is said before the question is asked.
		$writable = $this->store->guard_conversion( $pattern );
		if ( is_wp_error( $writable ) ) {
			return $writable;
		}

		$blockers  = Pattern_Builder_References::blockers( $places, $is_theme ? 'user' : 'theme' );
		$instances = Pattern_Builder_References::instances( $places );

		return rest_ensure_response(
			array(
				'blockers'  => Pattern_Builder_References::without_paths( $blockers ),
				// A blocked conversion rewrites nothing, and a theme pattern's files are its blockers.
				'files'     => $blockers ? array() : $instances['files'],
				'posts'     => $instances['posts'],
				'postTotal' => $instances['postTotal'],
			)
		);
	}

	/**
	 * The colors, sizes and typefaces a pattern uses that the theme does not define, before it
	 * is moved or copied into the theme.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error {
	 *     addable:    array[] Presets the site defines that can be written into the theme.
	 *     notAddable: array[] The same, when the theme cannot take them.
	 *     reason:     string  Why it cannot, in words to show.
	 *     unknown:    array[] References nothing on the site defines.
	 * }
	 */
	public function get_theme_tokens( $request ) {
		$content = $this->content_of_incoming_pattern( $request );

		if ( is_wp_error( $content ) ) {
			return $content;
		}

		$missing = Pattern_Builder_Cloud_Tokens::missing_from_theme( $content );
		$reason  = $missing['addable'] ? Pattern_Builder_Cloud_Tokens::why_theme_cannot_take_presets() : '';

		// Offered and then refused would stop the pattern coming in at all, so what cannot be
		// written is not offered.
		return rest_ensure_response(
			array(
				'addable'    => $reason ? array() : $missing['addable'],
				'notAddable' => $reason ? $missing['addable'] : array(),
				'reason'     => $reason,
				'unknown'    => $missing['unknown'],
			)
		);
	}

	/**
	 * Writes into the theme the presets a pattern uses that the site's Global Styles define and
	 * the theme does not. The values are read here, never taken from the request.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error `{ added: array }`, slugs keyed by type.
	 */
	public function add_theme_tokens( $request ) {
		$content = $this->content_of_incoming_pattern( $request );
		if ( is_wp_error( $content ) ) {
			return $content;
		}

		if ( '' !== Pattern_Builder_Cloud_Tokens::why_theme_cannot_take_presets() ) {
			return rest_ensure_response( array( 'added' => (object) array() ) );
		}

		$added = Pattern_Builder_Cloud_Tokens::add_to_theme( Pattern_Builder_Cloud_Tokens::missing_from_theme( $content )['addable'] );

		return is_wp_error( $added ) ? $added : rest_ensure_response( array( 'added' => (object) $added ) );
	}

	/**
	 * The markup of a pattern that could come into the theme: a user pattern's, or a plugin's.
	 *
	 * @param WP_REST_Request $request A request with `type` and `id`.
	 * @return string|WP_Error The markup, or that there is no such pattern.
	 */
	private function content_of_incoming_pattern( $request ) {
		if ( 'plugin' === $request['type'] ) {
			$pattern = $this->store->find_plugin_pattern( (string) $request['id'] );
			$content = $pattern ? $pattern->content : null;
		} else {
			$post    = ctype_digit( (string) $request['id'] ) ? get_post( (int) $request['id'] ) : null;
			$content = $post && 'wp_block' === $post->post_type ? $post->post_content : null;
		}

		if ( null === $content ) {
			return new WP_Error(
				'pattern_builder_pattern_not_found',
				__( 'No pattern with that name or ID exists.', 'pattern-builder' ),
				array( 'status' => 404 )
			);
		}

		return (string) $content;
	}

	/**
	 * Where a pattern is placed: what would show nothing if it were deleted.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error As Pattern_Builder_References::instances() describes,
	 * or why a theme pattern could not be deleted at all.
	 */
	public function get_instances( $request ) {
		$pattern = null;
		$places  = $this->places_of_requested_pattern( $request, $pattern );

		if ( null === $places ) {
			return new WP_Error(
				'pattern_builder_pattern_not_found',
				__( 'No pattern with that name or ID exists.', 'pattern-builder' ),
				array( 'status' => 404 )
			);
		}

		// Asked before a delete, so a delete that could not happen is refused here, before
		// anyone is asked to confirm it.
		$deletable = $pattern ? $this->store->guard_deletion( $pattern ) : true;
		if ( is_wp_error( $deletable ) ) {
			return $deletable;
		}

		return rest_ensure_response( Pattern_Builder_References::instances( $places ) );
	}

	/**
	 * Whether the user may ask which places fill a pattern's overrides: whoever may save the
	 * pattern, which for a user pattern is whoever may edit that post.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return true|WP_Error
	 */
	public function filled_overrides_permission_callback( $request ) {
		$allowed = 'user' === $request['type']
			? current_user_can( 'edit_post', (int) $request['id'] )
			: current_user_can( 'edit_theme_options' );

		if ( ! $allowed ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'Sorry, you are not allowed to manage this pattern.', 'pattern-builder' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		return true;
	}

	/**
	 * The places that fill the named overrides of a pattern: what would go back to the
	 * pattern's own content if a save removed or renamed them. It reads and changes nothing.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error {
	 *     places: array[] Each place that fills one of the names: `kind`, `id`, `title`, the
	 *                     `names` it fills, and `postType` for a post.
	 * }
	 */
	public function get_filled_overrides( $request ) {
		$is_theme = 'theme' === $request['type'];
		$post     = $is_theme ? null : get_post( (int) $request['id'] );
		$pattern  = $is_theme
			? $this->store->find_theme_pattern( (string) $request['id'] )
			: ( $post && 'wp_block' === $post->post_type ? Abstract_Pattern::from_post( $post ) : null );

		if ( null === $pattern ) {
			return new WP_Error(
				'pattern_builder_pattern_not_found',
				__( 'No pattern with that name or ID exists.', 'pattern-builder' ),
				array( 'status' => 404 )
			);
		}

		return rest_ensure_response(
			array(
				'places' => self::places_filling( $pattern, array_map( 'strval', (array) $request['names'] ) ),
			)
		);
	}

	/**
	 * The places that fill any of the named overrides of a pattern.
	 *
	 * @param Abstract_Pattern $pattern The pattern.
	 * @param string[]         $names   Names of blocks that allow overrides.
	 * @return array[] Each place: `kind`, `id`, `title`, `names`, and `postType` for a post.
	 */
	public static function places_filling( Abstract_Pattern $pattern, array $names ): array {
		$filled = array();

		foreach ( Pattern_Builder_Usage::filling( $pattern, $names ) as $place ) {
			$place['names'] = $place['keys'];
			unset( $place['keys'] );
			$filled[] = $place;
		}

		return $filled;
	}

	/**
	 * The bindable fields each registered source offers for a post type.
	 *
	 * A binding source registered in PHP has no way to publish a field list:
	 * `register_block_bindings_source()` rejects any property beyond `label`,
	 * `get_value_callback` and `uses_context`, and only a JavaScript
	 * registration can carry `getFieldsList`. This endpoint gives those sources
	 * a way in, through the `pattern_builder_binding_fields` filter.
	 *
	 * With no `post_type`, answers the prior question instead: which post types
	 * have anything to bind to at all. That is asked for every post type at
	 * once, so it is answered here rather than in the editor, where enumerating
	 * a post type's meta costs a request apiece.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return WP_REST_Response Fields keyed by source name, or post type slugs.
	 */
	public function get_binding_fields( $request ) {
		$post_type = $request->get_param( 'post_type' );

		if ( ! $post_type ) {
			return new WP_REST_Response( $this->get_bindable_post_types() );
		}

		$declared = array();

		foreach ( get_all_registered_block_bindings_sources() as $source ) {
			/**
			 * Filters the bindable fields a source offers for a post type.
			 *
			 * Each field is an array of `label`, `args` and `type`, where
			 * `args` is written into the block's binding verbatim and `type`
			 * is matched against the block attribute's own type.
			 *
			 * @param array  $fields      The fields so far.
			 * @param string $source_name The binding source's name.
			 * @param string $post_type   The post type being listed.
			 */
			$fields = apply_filters( 'pattern_builder_binding_fields', array(), $source->name, $post_type );

			$fields = array_values( array_filter( array_map( array( $this, 'normalize_binding_field' ), (array) $fields ) ) );

			if ( $fields ) {
				$declared[ $source->name ] = $fields;
			}
		}

		return new WP_REST_Response( $declared );
	}

	/**
	 * The post types worth naming as a source of fields.
	 *
	 * Most of a site's post types are machinery — templates, navigation, font
	 * faces, patterns — and a pattern is never placed in one, so offering them
	 * promises fields that do not apply. Three rules, in order:
	 *
	 * A viewable post type is listed. These are the ones a pattern lands in, so
	 * the fields every post has apply to them even when they register no meta
	 * of their own, which on a stock site `post` and `page` do not.
	 *
	 * Any other post type is listed if the filter declared a field for it. That
	 * is a deliberate act, so it is honoured whatever the post type.
	 *
	 * Failing that, a post type a plugin registered is listed if it has meta
	 * worth binding to. The same courtesy is not extended to core's own
	 * internals, or `wp_block` would appear on the strength of the sync flag
	 * core registers against it.
	 *
	 * Only what this side can see is counted. A source that publishes its
	 * fields solely from JavaScript is invisible here, so answering the filter
	 * is how it puts a post type on this list.
	 *
	 * @return string[] Post type slugs.
	 */
	private function get_bindable_post_types(): array {
		$bindable = array();

		foreach ( get_post_types( array( 'show_in_rest' => true ), 'objects' ) as $post_type ) {
			$listed = is_post_type_viewable( $post_type )
				|| $this->has_declared_fields( $post_type->name )
				|| ( ! $post_type->_builtin && $this->has_bindable_meta( $post_type->name ) );

			if ( $listed ) {
				$bindable[] = $post_type->name;
			}
		}

		return $bindable;
	}

	/**
	 * Whether a post type registers meta that `core/post-meta` would list.
	 *
	 * Mirrors what the editor shows: the keys core exposes over REST, less the
	 * protected and internal ones its own field list drops.
	 *
	 * @param string $post_type The post type.
	 * @return bool Whether any key qualifies.
	 */
	private function has_bindable_meta( string $post_type ): bool {
		$keys = array_merge(
			get_registered_meta_keys( 'post' ),
			get_registered_meta_keys( 'post', $post_type )
		);

		foreach ( $keys as $key => $args ) {
			if ( empty( $args['show_in_rest'] ) || 'footnotes' === $key || str_starts_with( $key, '_' ) ) {
				continue;
			}

			return true;
		}

		return false;
	}

	/**
	 * Whether the filter declares a field particular to a post type.
	 *
	 * A field offered whatever post type is named says nothing about any of
	 * them, and `add_post_data_fields()` below offers three such: every post
	 * has a date and a permalink. Those are worth showing once a post type is
	 * chosen, but they are not a reason to choose one, so what this plugin
	 * contributes is discounted here.
	 *
	 * @param string $post_type The post type.
	 * @return bool Whether any source declared one.
	 */
	private function has_declared_fields( string $post_type ): bool {
		foreach ( get_all_registered_block_bindings_sources() as $source ) {
			/** This filter is documented in includes/class-pattern-builder-api.php */
			$fields = apply_filters( 'pattern_builder_binding_fields', array(), $source->name, $post_type );

			$universal = $this->field_signatures( $this->add_post_data_fields( array(), $source->name ) );

			if ( array_diff( $this->field_signatures( $fields ), $universal ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Comparable strings for a set of declared fields, dropping malformed ones.
	 *
	 * @param mixed $fields The filtered value.
	 * @return string[] One signature per usable field.
	 */
	private function field_signatures( $fields ): array {
		$signatures = array();

		foreach ( (array) $fields as $field ) {
			$normalized = $this->normalize_binding_field( $field );

			if ( $normalized ) {
				$signatures[] = (string) wp_json_encode( $normalized );
			}
		}

		return $signatures;
	}

	/**
	 * One declared field, or null when it cannot be bound to.
	 *
	 * @param mixed $field The filtered value.
	 * @return array|null The field.
	 */
	private function normalize_binding_field( $field ) {
		if ( ! is_array( $field ) || empty( $field['args'] ) || ! is_array( $field['args'] ) ) {
			return null;
		}

		return array(
			'label' => (string) ( $field['label'] ?? reset( $field['args'] ) ),
			'args'  => array_map( 'strval', $field['args'] ),
			'type'  => (string) ( $field['type'] ?? 'string' ),
		);
	}

	/**
	 * Declares the fields `core/post-data` resolves but does not publish.
	 *
	 * Its own `getFieldsList` returns nothing unless a Post Date block is
	 * selected, while its callback resolves these for any block. `core/term-data`
	 * is deliberately absent: it needs `termId` and `taxonomy`, which a pattern
	 * placed in a post never has.
	 *
	 * @param array  $fields      The fields so far.
	 * @param string $source_name The binding source's name.
	 * @return array The fields.
	 */
	public function add_post_data_fields( $fields, $source_name ) {
		if ( 'core/post-data' !== $source_name ) {
			return $fields;
		}

		return array_merge(
			$fields,
			array(
				array(
					'label' => __( 'Post Date', 'pattern-builder' ),
					'args'  => array( 'field' => 'date' ),
					'type'  => 'string',
				),
				array(
					'label' => __( 'Post Modified Date', 'pattern-builder' ),
					'args'  => array( 'field' => 'modified' ),
					'type'  => 'string',
				),
				array(
					'label' => __( 'Post Link', 'pattern-builder' ),
					'args'  => array( 'field' => 'link' ),
					'type'  => 'string',
				),
			)
		);
	}

	/**
	 * Permission callback for state-changing endpoints.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return true|WP_Error
	 */
	public function write_permission_callback( $request ) {
		if ( ! current_user_can( 'edit_theme_options' ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'Sorry, you are not allowed to manage theme patterns.', 'pattern-builder' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		$nonce = $request->get_header( 'X-WP-Nonce' );

		if ( ! $nonce || ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return new WP_Error(
				'rest_invalid_nonce',
				__( 'Invalid or missing nonce.', 'pattern-builder' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Adds a pattern category to the active theme, and answers with every category now
	 * registered. A name something already registers is answered as it stands.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function add_theme_category( $request ) {
		$label = (string) $request['label'];
		$name  = (string) $request['name'];
		$name  = '' !== $name ? $name : sanitize_title( $label );

		$usable = Pattern_Builder_Theme_Categories::clean(
			array(
				array(
					'name'  => $name,
					'label' => $label,
				),
			)
		);

		if ( '' === $label || ! $usable ) {
			return new WP_Error(
				'pattern_builder_category_unnamed',
				__( 'A pattern category needs a name.', 'pattern-builder' ),
				array( 'status' => 400 )
			);
		}

		$notice = '';
		$name   = (string) key( $usable );

		if ( Pattern_Builder_Theme_Categories::lacking( array( $name ) ) ) {
			$added = Pattern_Builder_Theme_Categories::add( $usable );

			if ( is_wp_error( $added ) ) {
				$data = $added->get_error_data();
				if ( ! is_array( $data ) || empty( $data['status'] ) ) {
					$added->add_data( array( 'status' => 500 ) );
				}
				return $added;
			}

			$notice = $added['notice'];
		}

		$registered = \WP_Block_Pattern_Categories_Registry::get_instance()->get_registered( $name );

		return new WP_REST_Response(
			array(
				'category'   => array(
					'name'  => $name,
					'label' => is_array( $registered ) && isset( $registered['label'] ) ? (string) $registered['label'] : $label,
				),
				'categories' => Pattern_Builder_Theme_Categories::registered(),
				'notice'     => $notice,
			),
			200
		);
	}

	/**
	 * Re-writes every pattern file of the active theme, applying localization and image
	 * import options across the whole theme at once.
	 *
	 * Nobody is editing any one pattern here, so a pattern a save made of a template's media
	 * keeps the line that says so, and stays the template's own; and a parent theme's pattern
	 * is left where it is, since writing it would put a copy of it in the active theme. The
	 * message says how many of those there were.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error The counts, or the guard's refusal before any write.
	 */
	public function process_theme_patterns( $request ) {
		$writable = Pattern_Builder_Security::guard_theme_write( get_stylesheet_directory() . '/patterns' );

		if ( is_wp_error( $writable ) ) {
			return $writable;
		}

		$options = array();

		if ( 'true' === $request->get_param( 'localize' ) ) {
			$options['localize'] = true;
		}

		if ( 'false' === $request->get_param( 'importImages' ) ) {
			$options['import_images'] = false;
		}

		$all       = $this->store->get_theme_patterns();
		$patterns  = array_values(
			array_filter(
				$all,
				static function ( $pattern ) {
					return 'active' === Pattern_Builder_Security::theme_of( (string) $pattern->filePath ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				}
			)
		);
		$kept      = count(
			array_filter(
				$all,
				static function ( $pattern ) {
					return 'parent' === Pattern_Builder_Security::theme_of( (string) $pattern->filePath ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				}
			)
		);
		$processed = 0;
		$errors    = array();
		$changed   = array();

		foreach ( $patterns as $pattern ) {
			try {
				$removed = array();
				$result  = $this->store->update_theme_pattern( $pattern, $options + array( 'template_media' => Pattern_File_Store::has_template_media_line( $pattern ) ), $removed );

				if ( is_wp_error( $result ) ) {
					$errors[] = array(
						'pattern' => $pattern->name,
						'error'   => $result->get_error_message(),
					);
					continue;
				}

				++$processed;

				$messages = Pattern_Builder_Site_Data::messages( $removed );
				if ( $messages ) {
					$changed[] = array(
						'pattern'  => $pattern->name,
						'messages' => $messages,
					);
				}
			} catch ( \Throwable $error ) {
				$errors[] = array(
					'pattern' => $pattern->name,
					'error'   => $error->getMessage(),
				);
			}
		}

		$message = sprintf(
			/* translators: 1: number of processed patterns, 2: total patterns. */
			__( 'Processed %1$d of %2$d theme patterns.', 'pattern-builder' ),
			$processed,
			count( $patterns )
		);

		if ( $kept ) {
			$message .= ' ' . sprintf(
				/* translators: 1: number of the parent theme's patterns, 2: the parent theme's name. */
				_n(
					'Left %1$d pattern of the parent theme, %2$s, as it is: a parent theme’s files are read, never changed.',
					'Left %1$d patterns of the parent theme, %2$s, as they are: a parent theme’s files are read, never changed.',
					$kept,
					'pattern-builder'
				),
				$kept,
				wp_get_theme()->parent()->get( 'Name' )
			);
		}

		$response = array(
			'success'  => empty( $errors ),
			'message'  => $message,
			'stats'    => array(
				'total'     => count( $patterns ),
				'processed' => $processed,
				'errors'    => count( $errors ),
				'parent'    => $kept,
			),
			'settings' => $options,
		);

		if ( $errors ) {
			$response['errors'] = $errors;
		}

		// The patterns that can show something else now, and why.
		if ( $changed ) {
			$response['removed'] = $changed;
		}

		return new WP_REST_Response( $response, 200 );
	}
}
