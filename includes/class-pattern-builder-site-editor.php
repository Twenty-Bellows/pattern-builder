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
	 * The script module that narrows one of core's own actions, apart from the plugin's so
	 * that the only thing it can fail to load for is core's module itself.
	 */
	const CORE_ACTIONS_MODULE = '@pattern-builder/core-pattern-actions';

	/**
	 * Core's action that copies any pattern into a site pattern.
	 */
	const CORE_DUPLICATE = 'duplicate-pattern';

	/**
	 * The script module holding the JavaScript half of the fields the plugin changes.
	 */
	const FIELDS_MODULE = '@pattern-builder/pattern-fields';

	/**
	 * The script module holding the JavaScript half of the action on templates and parts.
	 */
	const TEMPLATE_ACTIONS_MODULE = '@pattern-builder/template-actions';

	/**
	 * The script module holding the JavaScript half of a theme pattern's settings, which the
	 * editor of one lists in its own settings sidebar.
	 */
	const SETTINGS_MODULE = '@pattern-builder/pattern-settings-fields';

	/**
	 * The script module holding the JavaScript half of a theme pattern's own actions, in the
	 * menu the editor of one keeps beside its name.
	 */
	const EDITOR_ACTIONS_MODULE = '@pattern-builder/theme-pattern-actions';

	/**
	 * The plugin's script modules, as id => path below `build/` without its extension.
	 */
	const MODULES = array(
		self::ACTIONS_MODULE          => 'site-editor/pattern-actions',
		self::CORE_ACTIONS_MODULE     => 'site-editor/core-pattern-actions',
		self::FIELDS_MODULE           => 'site-editor/pattern-fields',
		self::SETTINGS_MODULE         => 'site-editor/pattern-settings-fields',
		self::EDITOR_ACTIONS_MODULE   => 'site-editor/theme-pattern-actions',
		self::TEMPLATE_ACTIONS_MODULE => 'site-editor/template-actions',
	);

	/**
	 * A theme pattern's settings that are folded away under Advanced, in order.
	 */
	const ADVANCED_FIELDS = array( 'keywords', 'viewportWidth', 'blockTypes', 'templateTypes', 'pattern-slug', 'additionalMetadata' );

	/**
	 * The route the editors read the registered patterns from.
	 */
	const PATTERNS_ROUTE = '/wp/v2/block-patterns/patterns';

	/**
	 * The property that says where a registered pattern comes from: `theme` for a file in
	 * the theme, `theme-directory` for one the theme asked the pattern directory for, and
	 * `plugin` for one something else registered.
	 */
	const SOURCE_PROPERTY = 'pattern_builder_source';

	/**
	 * The property that says a theme pattern is synced.
	 */
	const SYNCED_PROPERTY = 'pattern_builder_synced';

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
		// Core registers its own actions at priority 0: ours go before them, and its Duplicate is narrowed after.
		add_action( 'wp_entity_actions_api_init', array( $this, 'register_actions' ), -1 );
		add_action( 'wp_entity_actions_api_init', array( $this, 'narrow_core_duplicate' ) );
		add_action( 'wp_entity_fields_api_init', array( $this, 'update_fields' ) );
		add_action( 'wp_entity_actions_api_init', array( $this, 'register_template_actions' ) );
		// After anyone else has registered an action for a theme pattern, so that none is left.
		add_action( 'wp_entity_actions_api_init', array( $this, 'register_theme_pattern_actions' ), PHP_INT_MAX );
		add_action( 'wp_entity_fields_api_init', array( $this, 'register_pattern_settings' ) );
		add_filter( 'get_entity_view_config_posttype_' . Pattern_Builder_Entity::POST_TYPE, array( $this, 'pattern_settings_form' ) );
		// After Editor_Support has added the entries that insert a synced pattern.
		add_filter( 'rest_request_after_callbacks', array( $this, 'mark_pattern_sources' ), 20, 3 );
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
	 * The plugin's actions on the Patterns list, in the order a menu lists them. Each is
	 * offered on one kind of row, which its half of the script module decides, and only in
	 * the list: none of them belongs in the menu of a pattern that is open in an editor.
	 *
	 * Someone who cannot manage the theme is offered none of them, and an action that
	 * writes the theme is offered only where the theme can be written.
	 *
	 * @return array[] Action definitions.
	 */
	public static function action_definitions(): array {
		if ( ! current_user_can( 'edit_theme_options' ) ) {
			return array();
		}

		$edit = array(
			'id'        => 'pattern-builder-edit',
			'label'     => __( 'Edit', 'pattern-builder' ),
			'isPrimary' => true,
		);
		// The plugin works disconnected, and then there is no collection to save to.
		$save = Pattern_Builder_Cloud::is_connected()
			? array(
				array(
					'id'          => 'pattern-builder-save-to-collection',
					'label'       => __( 'Save to my collection', 'pattern-builder' ),
					'modalHeader' => __( 'Save to my collection', 'pattern-builder' ),
					'modalSize'   => 'medium',
				),
			)
			: array();

		$actions = Pattern_Builder_Security::theme_write_status()['allowed']
			? array_merge(
				array(
					array(
						'id'        => 'pattern-builder-move-to-theme',
						'label'     => __( 'Move to theme', 'pattern-builder' ),
						'isPrimary' => true,
					),
					array(
						'id'        => 'pattern-builder-copy-to-theme',
						'label'     => __( 'Copy to theme', 'pattern-builder' ),
						'isPrimary' => true,
					),
					$edit,
					array(
						'id'                => 'pattern-builder-rename',
						'label'             => __( 'Rename', 'pattern-builder' ),
						'modalHeader'       => __( 'Rename', 'pattern-builder' ),
						'modalFocusOnMount' => 'firstContentElement',
					),
					array(
						'id'                => 'pattern-builder-duplicate',
						'label'             => _x( 'Duplicate', 'action label', 'pattern-builder' ),
						'modalHeader'       => _x( 'Duplicate pattern', 'action label', 'pattern-builder' ),
						'modalFocusOnMount' => 'firstContentElement',
					),
					array(
						'id'    => 'pattern-builder-move-to-site',
						'label' => __( 'Move to site', 'pattern-builder' ),
					),
				),
				$save,
				array(
					array(
						'id'    => 'pattern-builder-delete',
						'label' => __( 'Delete', 'pattern-builder' ),
					),
				)
			)
			: array_merge( array( $edit ), $save );

		foreach ( $actions as $index => $action ) {
			$actions[ $index ]['context'] = 'list';
		}

		return $actions;
	}

	/**
	 * Registers the plugin's actions on the Patterns list. It runs before core registers its
	 * own, which is what puts them first in a row's menu without touching anyone else's.
	 *
	 * @return void
	 */
	public function register_actions(): void {
		$actions = self::has_module( self::ACTIONS_MODULE ) ? self::action_definitions() : array();

		if ( $actions ) {
			wp_register_entity_actions( self::ORIGIN, self::ENTITY_KIND, self::ENTITY_NAME, $actions, self::ACTIONS_MODULE );
		}
	}

	/**
	 * Has core's Duplicate offered only where a site pattern is the right result, by pointing
	 * it at the module that narrows it. The registry cannot change an action, so this one is
	 * taken out and put back as it was but for its module; nothing else is touched.
	 *
	 * @return void
	 */
	public function narrow_core_duplicate(): void {
		if ( ! self::has_module( self::CORE_ACTIONS_MODULE ) ) {
			return;
		}

		$duplicate = null;
		foreach ( wp_get_registered_entity_actions( self::ENTITY_KIND, self::ENTITY_NAME ) as $action ) {
			if ( self::CORE_DUPLICATE === $action['id'] ) {
				$duplicate = $action;
			}
		}

		if ( null === $duplicate ) {
			return;
		}

		$origin = $duplicate['origin']['registeredBy'] ?? 'core';
		unset( $duplicate['origin'] );

		wp_unregister_entity_actions( self::ENTITY_KIND, self::ENTITY_NAME, array( self::CORE_DUPLICATE ) );
		wp_register_entity_actions( $origin, self::ENTITY_KIND, self::ENTITY_NAME, array( $duplicate ), self::CORE_ACTIONS_MODULE );
	}

	/**
	 * Points core's title and sync status fields of the Patterns list at the module that
	 * renders them for every kind of pattern. Nothing a field needs to work is changed
	 * here: if the module does not load, the fields are core's again.
	 *
	 * @return void
	 */
	public function update_fields(): void {
		if ( ! self::has_module( self::FIELDS_MODULE ) ) {
			return;
		}

		wp_update_entity_fields(
			self::ORIGIN,
			self::ENTITY_KIND,
			self::ENTITY_NAME,
			array(
				array( 'id' => 'title' ),
				array( 'id' => 'sync-status' ),
			),
			self::FIELDS_MODULE
		);
	}

	/**
	 * Registers Save to theme on the rows of templates and template parts. Which rows it is
	 * offered on is the module's to say: the ones with something saved on the site.
	 *
	 * @return void
	 */
	public function register_template_actions(): void {
		$actions = self::template_action_definitions();
		if ( ! $actions || ! self::has_module( self::TEMPLATE_ACTIONS_MODULE ) ) {
			return;
		}

		foreach ( Pattern_Builder_Template_Store::POST_TYPES as $post_type ) {
			wp_register_entity_actions( self::ORIGIN, self::ENTITY_KIND, $post_type, $actions, self::TEMPLATE_ACTIONS_MODULE );
		}
	}

	/**
	 * The action the plugin adds to templates and template parts: Save to theme, for someone
	 * who can edit the theme, while saving goes to the theme and the theme can be written.
	 *
	 * It is the list's alone. In the editor the same action would save the row stored on the
	 * site, not the edits on screen, and the notice there saves what is on screen.
	 *
	 * @return array[] The definitions; none for anyone else.
	 */
	public static function template_action_definitions(): array {
		if ( ! current_user_can( 'edit_theme_options' )
			|| ! Pattern_Builder_Save_To_Theme::is_enabled()
			|| ! Pattern_Builder_Security::theme_write_status()['allowed']
		) {
			return array();
		}

		return array(
			array(
				'id'      => 'pattern-builder-save-to-theme',
				'label'   => __( 'Save to theme', 'pattern-builder' ),
				'context' => 'list',
			),
		);
	}

	/**
	 * What can be done with a theme pattern from its own editor, in the menu the editor keeps
	 * beside the pattern's name. They are registered for the theme pattern's own entity, which
	 * no list shows, so they are never a row's.
	 *
	 * Someone who cannot manage the theme is offered none of them, and the ones that write the
	 * theme are offered only where the theme can be written.
	 *
	 * @return array[] The action definitions.
	 */
	public static function theme_pattern_actions(): array {
		if ( ! current_user_can( 'edit_theme_options' ) ) {
			return array();
		}

		$exports = array(
			array(
				'id'    => 'pattern-builder-editor-export-json',
				'label' => __( 'Export JSON', 'pattern-builder' ),
			),
			array(
				'id'    => 'pattern-builder-editor-export-markup',
				'label' => __( 'Export markup', 'pattern-builder' ),
			),
		);

		if ( ! Pattern_Builder_Security::theme_write_status()['allowed'] ) {
			return $exports;
		}

		return array_merge(
			array(
				array(
					'id'                => 'pattern-builder-editor-duplicate',
					'label'             => _x( 'Duplicate', 'action label', 'pattern-builder' ),
					'modalHeader'       => _x( 'Duplicate pattern', 'action label', 'pattern-builder' ),
					'modalFocusOnMount' => 'firstContentElement',
				),
			),
			$exports,
			array(
				array(
					'id'    => 'pattern-builder-editor-move-to-site',
					'label' => __( 'Move to site', 'pattern-builder' ),
				),
				array(
					'id'    => 'pattern-builder-editor-delete',
					'label' => __( 'Delete', 'pattern-builder' ),
				),
			)
		);
	}

	/**
	 * Leaves a theme pattern's own menu holding the plugin's actions and nothing else.
	 *
	 * WordPress gives every post type actions that act on a row — its Trash would delete a
	 * theme pattern's file outright — and adds to them from one release to the next, as any
	 * plugin may. None of them can know what a pattern kept as a file is, so every one is
	 * taken away, whoever registered it, after everyone has had their turn.
	 *
	 * @return void
	 */
	public function register_theme_pattern_actions(): void {
		wp_unregister_entity_actions( self::ENTITY_KIND, Pattern_Builder_Entity::POST_TYPE );

		$actions = self::has_module( self::EDITOR_ACTIONS_MODULE ) ? self::theme_pattern_actions() : array();

		if ( $actions ) {
			wp_register_entity_actions( self::ORIGIN, self::ENTITY_KIND, Pattern_Builder_Entity::POST_TYPE, $actions, self::EDITOR_ACTIONS_MODULE );
		}
	}

	/**
	 * Whether a theme pattern's settings are fields of the editor's own settings sidebar on
	 * this WordPress, rather than a panel of the plugin's.
	 *
	 * @return bool Whether the fields are registered with a module to complete them.
	 */
	public static function shows_pattern_settings(): bool {
		return self::is_available() && self::has_module( self::SETTINGS_MODULE );
	}

	/**
	 * Registers a theme pattern's settings as the fields of its entity, in place of the ones
	 * WordPress gives every post type, which describe a row a theme pattern does not have.
	 *
	 * @return void
	 */
	public function register_pattern_settings(): void {
		if ( ! self::has_module( self::SETTINGS_MODULE ) ) {
			return;
		}

		wp_unregister_entity_fields( self::ENTITY_KIND, Pattern_Builder_Entity::POST_TYPE );
		wp_register_entity_fields(
			self::ORIGIN,
			self::ENTITY_KIND,
			Pattern_Builder_Entity::POST_TYPE,
			self::pattern_settings_fields(),
			self::SETTINGS_MODULE
		);
	}

	/**
	 * A theme pattern's settings, as far as they can be said in PHP. Each is named after the
	 * field of the pattern's record it edits, but for the slug, which is part of the name.
	 *
	 * @return array[] The field definitions.
	 */
	public static function pattern_settings_fields(): array {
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
		if ( ! is_object( $data ) || ! method_exists( $data, 'set' ) || ! self::has_module( self::SETTINGS_MODULE ) ) {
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
				'saveToTheme'    => Pattern_Builder_Save_To_Theme::client_state(),
				'themeWrite'     => Pattern_Builder_Security::theme_write_status(),
			)
		);
	}

	/**
	 * Says where each registered pattern comes from, in the list the editors read: a file in
	 * the theme, synced or not; one the theme's `theme.json` asked the pattern directory for;
	 * or something else's registration. WordPress's own are left unmarked.
	 *
	 * @param WP_REST_Response|mixed $response Result to send to the client.
	 * @param array|mixed            $handler  Route handler used for the request.
	 * @param WP_REST_Request|mixed  $request  Request used to generate the response.
	 * @return WP_REST_Response|mixed The response.
	 */
	public function mark_pattern_sources( $response, $handler, $request ) {
		if ( ! $response instanceof WP_REST_Response
			|| ! $request instanceof WP_REST_Request
			|| self::PATTERNS_ROUTE !== $request->get_route()
			|| ! is_array( $response->get_data() )
		) {
			return $response;
		}

		$theme_slugs   = array_flip( ( new Pattern_File_Store() )->get_theme_pattern_slugs() );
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
				$patterns[ $index ][ self::SYNCED_PROPERTY ] = Synced_Patterns::is_synced( $slug );
			} elseif ( 'pattern-directory/theme' === ( $pattern['source'] ?? '' ) ) {
				$patterns[ $index ][ self::SOURCE_PROPERTY ] = 'theme-directory';
			} elseif ( ! Pattern_File_Store::is_wordpress_own( $pattern ) ) {
				$patterns[ $index ][ self::SOURCE_PROPERTY ] = 'plugin';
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
