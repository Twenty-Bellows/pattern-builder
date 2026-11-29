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
	 * The script module holding the JavaScript half of the action on templates and parts.
	 */
	const TEMPLATE_ACTIONS_MODULE = '@pattern-builder/template-actions';

	/**
	 * The plugin's script modules, as id => path below `build/` without its extension.
	 */
	const MODULES = array(
		self::ACTIONS_MODULE          => 'site-editor/pattern-actions',
		self::TEMPLATE_ACTIONS_MODULE => 'site-editor/template-actions',
	);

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
		add_action( 'wp_entity_actions_api_init', array( $this, 'register_template_actions' ) );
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
		if ( ! self::has_module( self::ACTIONS_MODULE ) ) {
			return;
		}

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
	 * Registers Save to theme on the rows of templates and template parts. Which rows it is
	 * offered on is the module's to say: the ones with something saved on the site.
	 *
	 * @return void
	 */
	public function register_template_actions(): void {
		if ( ! self::has_module( self::TEMPLATE_ACTIONS_MODULE ) ) {
			return;
		}

		foreach ( Pattern_Builder_Template_Store::POST_TYPES as $post_type ) {
			wp_register_entity_actions(
				self::ORIGIN,
				self::ENTITY_KIND,
				$post_type,
				array(
					array(
						'id'    => 'pattern-builder-save-to-theme',
						'label' => __( 'Save to theme', 'pattern-builder' ),
					),
				),
				self::TEMPLATE_ACTIONS_MODULE
			);
		}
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
