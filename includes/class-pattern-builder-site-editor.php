<?php
/**
 * Pattern Builder in the Site Editor's Patterns list.
 *
 * @package Pattern_Builder
 */

namespace TwentyBellows\PatternBuilder;

use WP_REST_Request;
use WP_REST_Response;

/**
 * Everything that uses WordPress 7.2's entity actions and entity fields, behind one check.
 */
class Pattern_Builder_Site_Editor {
	/**
	 * The origin the plugin registers its actions and fields under.
	 */
	const ORIGIN = 'pattern-builder';

	/**
	 * The entity the Patterns list reads its actions and fields from.
	 */
	const ENTITY_KIND = 'postType';
	const ENTITY_NAME = 'wp_block';

	/**
	 * The script module holding the JavaScript half of the plugin's actions.
	 */
	const ACTIONS_MODULE = '@pattern-builder/pattern-actions';

	/**
	 * The script module holding the JavaScript half of a theme pattern's settings.
	 */
	const FIELDS_MODULE = '@pattern-builder/pattern-settings-fields';

	/**
	 * The plugin's script modules, as id => path below `build/` without its extension.
	 */
	const MODULES = array(
		self::ACTIONS_MODULE => 'site-editor/pattern-actions',
		self::FIELDS_MODULE  => 'site-editor/pattern-settings-fields',
	);

	/**
	 * The actions WordPress gives every post type, none of which a theme pattern is offered:
	 * most act on a row it does not have, Trash would delete its file outright, and Rename is
	 * the Name field beside it.
	 */
	const ROWLESS_ACTIONS = array( 'rename-post', 'restore', 'reset-post', 'delete-post', 'move-to-trash', 'permanently-delete' );

	/**
	 * A theme pattern's settings that are folded away under Advanced, in order.
	 */
	const ADVANCED_FIELDS = array( 'keywords', 'viewportWidth', 'blockTypes', 'templateTypes', 'pattern-slug', 'additionalMetadata' );

	/**
	 * The route the editors read the registered patterns from.
	 */
	const PATTERNS_ROUTE = '/wp/v2/block-patterns/patterns';

	/**
	 * The property that marks a registered pattern as a file in the theme.
	 */
	const SOURCE_PROPERTY = 'pattern_builder_source';

	/**
	 * Ids of the script modules registered in this request.
	 *
	 * @var array<string, true>
	 */
	private static $registered = array();

	/**
	 * Hooks the integration, on a WordPress that has the APIs it is made of.
	 *
	 * @param bool|null $available Whether to hook. Default null, what `is_available()` says.
	 */
	public function __construct( $available = null ) {
		if ( ! ( $available ?? self::is_available() ) ) {
			return;
		}

		add_action( 'init', array( $this, 'register_script_modules' ) );
		add_action( 'wp_entity_actions_api_init', array( $this, 'register_actions' ) );
		add_action( 'wp_entity_fields_api_init', array( $this, 'register_pattern_settings' ) );
		add_filter( 'get_entity_view_config_posttype_' . Pattern_Builder_Entity::POST_TYPE, array( $this, 'pattern_settings_form' ) );
		// After Editor_Support has added the entries that insert a synced pattern.
		add_filter( 'rest_request_after_callbacks', array( $this, 'mark_theme_patterns' ), 20, 3 );
	}

	/**
	 * Whether this WordPress can host the Site Editor integration.
	 *
	 * @return bool Whether the entity actions and entity fields APIs are both present.
	 */
	public static function is_available(): bool {
		return function_exists( 'wp_register_entity_actions' ) && function_exists( 'wp_update_entity_fields' );
	}

	/**
	 * Registers the plugin's script modules, each from its built asset file.
	 *
	 * @return void
	 */
	public function register_script_modules(): void {
		foreach ( self::MODULES as $id => $path ) {
			$asset_path = self::build_path( $path . '.asset.php' );

			if ( ! file_exists( $asset_path ) ) {
				continue;
			}

			$asset = include $asset_path;

			wp_register_script_module(
				$id,
				plugins_url( 'build/' . $path . '.js', PATTERN_BUILDER_FILE ),
				$asset['module_dependencies'] ?? array(),
				$asset['version'] ?? PATTERN_BUILDER_VERSION
			);
			if ( function_exists( 'wp_set_script_module_translations' ) ) {
				wp_set_script_module_translations( $id, 'pattern-builder' );
			}
			self::$registered[ $id ] = true;

			add_filter( 'script_module_data_' . $id, array( self::class, 'module_data' ) );
		}
	}

	/**
	 * Whether one of the plugin's script modules is registered.
	 *
	 * @param string $id A script module id.
	 * @return bool Whether a definition can point at it.
	 */
	public static function has_module( string $id ): bool {
		return isset( self::$registered[ $id ] );
	}

	/**
	 * Registers the plugin's actions on the Patterns list.
	 *
	 * @return void
	 */
	public function register_actions(): void {
		wp_unregister_entity_actions( self::ENTITY_KIND, Pattern_Builder_Entity::POST_TYPE, self::ROWLESS_ACTIONS );

		if ( ! self::has_module( self::ACTIONS_MODULE ) ) {
			return;
		}

		wp_register_entity_actions(
			self::ORIGIN,
			self::ENTITY_KIND,
			Pattern_Builder_Entity::POST_TYPE,
			self::theme_pattern_actions(),
			self::ACTIONS_MODULE
		);

		wp_register_entity_actions(
			self::ORIGIN,
			self::ENTITY_KIND,
			self::ENTITY_NAME,
			array(
				array(
					'id'        => 'pattern-builder-edit',
					'label'     => __( 'Edit', 'pattern-builder' ),
					'isPrimary' => true,
				),
			),
			self::ACTIONS_MODULE
		);
	}

	/**
	 * What can be done with a theme pattern from its own editor, in the menu the editor keeps
	 * beside the pattern's name.
	 *
	 * @return array[] The action definitions.
	 */
	public static function theme_pattern_actions(): array {
		return array(
			array(
				'id'    => 'pattern-builder-duplicate',
				'label' => __( 'Duplicate', 'pattern-builder' ),
			),
			array(
				'id'    => 'pattern-builder-export-json',
				'label' => __( 'Export JSON', 'pattern-builder' ),
			),
			array(
				'id'    => 'pattern-builder-export-markup',
				'label' => __( 'Export markup', 'pattern-builder' ),
			),
			array(
				'id'    => 'pattern-builder-convert',
				'label' => __( 'Convert to User Pattern', 'pattern-builder' ),
			),
			array(
				'id'    => 'pattern-builder-delete',
				'label' => __( 'Delete', 'pattern-builder' ),
			),
		);
	}

	/**
	 * Whether a theme pattern's settings are fields of the editor's own settings sidebar on
	 * this WordPress, rather than a panel of the plugin's.
	 *
	 * @return bool Whether the fields are registered with a module to complete them.
	 */
	public static function shows_pattern_settings(): bool {
		return self::is_available() && self::has_module( self::FIELDS_MODULE );
	}

	/**
	 * Registers a theme pattern's settings as the fields of its entity, in place of the ones
	 * WordPress gives every post type, which describe a row a theme pattern does not have.
	 *
	 * @return void
	 */
	public function register_pattern_settings(): void {
		if ( ! self::has_module( self::FIELDS_MODULE ) ) {
			return;
		}

		wp_unregister_entity_fields( self::ENTITY_KIND, Pattern_Builder_Entity::POST_TYPE );
		wp_register_entity_fields(
			self::ORIGIN,
			self::ENTITY_KIND,
			Pattern_Builder_Entity::POST_TYPE,
			self::pattern_settings_fields(),
			self::FIELDS_MODULE
		);
	}

	/**
	 * A theme pattern's settings, as far as they can be said in PHP. Each is named after the
	 * field of the pattern's record it edits, but for the slug, which is part of the name.
	 *
	 * @return array[] The field definitions.
	 */
	public static function pattern_settings_fields(): array {
		$post_types = array();
		foreach ( get_post_types( array( 'show_in_rest' => true ), 'objects' ) as $post_type ) {
			if ( is_post_type_viewable( $post_type ) ) {
				$post_types[] = array(
					'value' => $post_type->name,
					'label' => $post_type->labels->singular_name,
				);
			}
		}

		$unlisted = array(
			'enableSorting' => false,
			'enableHiding'  => false,
			'filterBy'      => false,
		);

		$fields = array(
			array(
				'id'    => 'title',
				'type'  => 'text',
				'label' => __( 'Name', 'pattern-builder' ),
			),
			array(
				'id'          => 'description',
				'type'        => 'text',
				'label'       => __( 'Description', 'pattern-builder' ),
				'placeholder' => __( '(no description)', 'pattern-builder' ),
				'Edit'        => array(
					'control' => 'textarea',
					'rows'    => 4,
				),
			),
			array(
				'id'          => 'categories',
				'type'        => 'array',
				'label'       => __( 'Categories', 'pattern-builder' ),
				'placeholder' => __( 'None', 'pattern-builder' ),
			),
			array(
				'id'          => 'synced',
				'type'        => 'boolean',
				'Edit'        => 'toggle',
				'label'       => __( 'Synced', 'pattern-builder' ),
				'description' => __( 'A synced pattern stays the same everywhere it is used, and changes everywhere when it is edited.', 'pattern-builder' ),
			),
			array(
				'id'    => 'inserter',
				'type'  => 'boolean',
				'Edit'  => 'toggle',
				'label' => __( 'Show in inserter', 'pattern-builder' ),
			),
			array(
				'id'          => 'postTypes',
				'type'        => 'array',
				'label'       => __( 'Starter pattern for', 'pattern-builder' ),
				'placeholder' => __( 'Nothing', 'pattern-builder' ),
				'elements'    => $post_types,
			),
			array(
				'id'    => 'keywords',
				'type'  => 'array',
				'label' => __( 'Keywords', 'pattern-builder' ),
			),
			array(
				'id'          => 'viewportWidth',
				'type'        => 'integer',
				'label'       => __( 'Viewport Width', 'pattern-builder' ),
				'description' => __( 'The width, in pixels, the pattern is previewed at in the inserter.', 'pattern-builder' ),
			),
			array(
				'id'    => 'blockTypes',
				'type'  => 'array',
				'label' => __( 'Block Types', 'pattern-builder' ),
			),
			array(
				'id'    => 'templateTypes',
				'type'  => 'array',
				'label' => __( 'Template Types', 'pattern-builder' ),
			),
			array(
				'id'          => 'pattern-slug',
				'type'        => 'text',
				'label'       => __( 'Slug', 'pattern-builder' ),
				'description' => __( 'Changing the slug moves the pattern’s file. Pages, templates and patterns that use this pattern are not updated, and show nothing in its place until they are.', 'pattern-builder' ),
			),
			array(
				'id'          => 'additionalMetadata',
				'type'        => 'text',
				'label'       => __( 'Additional Metadata', 'pattern-builder' ),
				'description' => __( 'Anything else the pattern file’s header comment carries, such as the theme’s @package tags. Kept as written.', 'pattern-builder' ),
				'Edit'        => array(
					'control' => 'textarea',
					'rows'    => 4,
				),
			),
		);

		return array_map(
			static function ( $field ) use ( $unlisted ) {
				return array_merge( $unlisted, $field );
			},
			$fields
		);
	}

	/**
	 * Lays a theme pattern's settings out in the editor's settings sidebar: the main ones as
	 * the sidebar lays out any post's, the rest folded under Advanced.
	 *
	 * @param \WP_View_Config_Data|mixed $data The view configuration of the entity.
	 * @return \WP_View_Config_Data|mixed The configuration, with the form set.
	 */
	public function pattern_settings_form( $data ) {
		if ( ! is_object( $data ) || ! method_exists( $data, 'set' ) || ! self::has_module( self::FIELDS_MODULE ) ) {
			return $data;
		}

		return $data->set( array( 'form' => self::pattern_settings_layout() ), 1 );
	}

	/**
	 * The form a theme pattern's settings are shown in.
	 *
	 * @return array A DataForm configuration.
	 */
	public static function pattern_settings_layout(): array {
		$inline = array(
			'type'          => 'regular',
			'labelPosition' => 'none',
		);

		return array(
			'layout' => array( 'type' => 'panel' ),
			'fields' => array(
				'title',
				array(
					'id'     => 'description',
					'layout' => array(
						'type'                   => 'panel',
						'labelPosition'          => 'top',
						'showPlaceholderIfEmpty' => true,
					),
				),
				array(
					'id'     => 'categories',
					'layout' => array(
						'type'                   => 'panel',
						'showPlaceholderIfEmpty' => true,
					),
				),
				array(
					'id'     => 'synced',
					'layout' => $inline,
				),
				array(
					'id'     => 'inserter',
					'layout' => $inline,
				),
				array(
					'id'     => 'postTypes',
					'layout' => array(
						'type'                   => 'panel',
						'showPlaceholderIfEmpty' => true,
					),
				),
				array(
					'id'       => 'advanced',
					'label'    => __( 'Advanced', 'pattern-builder' ),
					'layout'   => array(
						'type'    => 'details',
						'summary' => __( 'Advanced', 'pattern-builder' ),
					),
					'children' => self::ADVANCED_FIELDS,
				),
			),
		);
	}

	/**
	 * What the plugin's script modules are told about this site.
	 *
	 * @param array|mixed $data Data already gathered for the module.
	 * @return array The data, with the plugin's settings added.
	 */
	public static function module_data( $data ): array {
		return array_merge(
			is_array( $data ) ? $data : array(),
			array(
				'adminEditorUrl' => admin_url( 'themes.php?page=pattern-builder' ),
				'restNamespace'  => 'pattern-builder/v1',
				'stylesheet'     => get_stylesheet(),
			)
		);
	}

	/**
	 * Marks the registered patterns that are files in the theme, in the list the editors read.
	 *
	 * @param WP_REST_Response|mixed $response Result to send to the client.
	 * @param array|mixed            $handler  Route handler used for the request.
	 * @param WP_REST_Request|mixed  $request  Request used to generate the response.
	 * @return WP_REST_Response|mixed The response.
	 */
	public function mark_theme_patterns( $response, $handler, $request ) {
		if ( ! $response instanceof WP_REST_Response
			|| ! $request instanceof WP_REST_Request
			|| self::PATTERNS_ROUTE !== $request->get_route()
			|| ! is_array( $response->get_data() )
		) {
			return $response;
		}

		$theme_slugs = array_flip( ( new Pattern_File_Store() )->get_theme_pattern_slugs() );

		$patterns      = $response->get_data();
		$suffix_length = strlen( Synced_Patterns::INSERTER_SUFFIX );

		foreach ( $patterns as $index => $pattern ) {
			if ( ! is_array( $pattern ) || ! isset( $pattern['name'] ) || ! is_string( $pattern['name'] ) ) {
				continue;
			}

			$slug = $pattern['name'];
			if ( substr( $slug, -$suffix_length ) === Synced_Patterns::INSERTER_SUFFIX ) {
				$slug = substr( $slug, 0, -$suffix_length );
			}

			if ( isset( $theme_slugs[ $slug ] ) ) {
				$patterns[ $index ][ self::SOURCE_PROPERTY ] = 'theme';
			}
		}

		$response->set_data( $patterns );

		return $response;
	}

	/**
	 * The path of a built file.
	 *
	 * @param string $file A path below `build/`.
	 * @return string The absolute path.
	 */
	private static function build_path( string $file ): string {
		return plugin_dir_path( PATTERN_BUILDER_FILE ) . 'build/' . $file;
	}
}
