<?php

namespace TwentyBellows\PatternBuilder;

use WP_Block_Editor_Context;

/**
 * The Appearance → Pattern Builder screen.
 */
class Pattern_Builder_Admin {
	private const PAGE_SLUG = 'pattern-builder';

	/**
	 * The name this screen gives its block editor context.
	 */
	private const EDITOR_CONTEXT = 'pattern-builder/editor';

	/**
	 * The admin page's hook suffix, once registered.
	 *
	 * @var string|false
	 */
	private $page_hook = false;

	/**
	 * Constructor to initialize admin hooks.
	 */
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'create_admin_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_filter( 'block_editor_settings_all', array( $this, 'allow_block_bindings_editing' ), 10, 2 );
		add_filter( 'admin_body_class', array( $this, 'mark_edit_mode' ) );
		// The first runs where WordPress turns the address away, the second where it does not.
		add_action( 'admin_page_access_denied', array( $this, 'redirect_theme_pattern_list' ) );
		add_action( 'load-edit.php', array( $this, 'redirect_theme_pattern_list' ) );
	}

	/**
	 * Marks the edit-mode screen for its styles: that a theme pattern is the one being
	 * edited, and whether this WordPress shows a pattern's settings in the editor's own
	 * settings sidebar. Said here as well as by the editor's script, so that what the styles
	 * put away stays away if that script does not run.
	 *
	 * @param string $classes The body's classes, space-separated.
	 * @return string The classes.
	 */
	public function mark_edit_mode( $classes ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen || ! $this->page_hook || $screen->id !== $this->page_hook || ! $this->get_requested_pattern() ) {
			return $classes;
		}

		if ( 'theme' === $this->get_requested_pattern_type() ) {
			$classes .= ' pattern-builder-is-editing-theme-pattern';
		}
		if ( Pattern_Builder_Site_Editor::shows_pattern_settings() ) {
			$classes .= ' pattern-builder-settings-in-sidebar';
		}

		return $classes;
	}

	/**
	 * Sends someone who lands on the list table of theme patterns, which does not exist, to
	 * the screen that lists them, at its Theme tab. WordPress's editor goes there after it deletes a post of
	 * any type.
	 *
	 * @return void
	 */
	public function redirect_theme_pattern_list(): void {
		global $pagenow;

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$post_type = isset( $_GET['post_type'] ) ? sanitize_key( wp_unslash( $_GET['post_type'] ) ) : '';

		if ( 'edit.php' !== $pagenow || Pattern_Builder_Entity::POST_TYPE !== $post_type || ! current_user_can( 'edit_theme_options' ) ) {
			return;
		}

		wp_safe_redirect( admin_url( 'themes.php?page=' . self::PAGE_SLUG . '&tab=theme' ) );
		exit;
	}

	/**
	 * Where a pattern opens in the editor: this screen, in its edit mode.
	 *
	 * @param Abstract_Pattern $pattern A theme pattern or a user pattern.
	 * @return string Admin URL.
	 */
	public static function edit_url( Abstract_Pattern $pattern ) {
		$args = array(
			'page'    => self::PAGE_SLUG,
			'pattern' => rawurlencode( (string) $pattern->id ),
		);

		if ( 'theme' !== $pattern->source ) {
			$args['type'] = 'user';
		}

		return add_query_arg( $args, admin_url( 'themes.php' ) );
	}

	/**
	 * Lets this screen's editor edit block bindings.
	 *
	 * Core maps `edit_block_binding` to `do_not_allow` for an editor context
	 * carrying no post, which is every pattern this screen edits, leaving the
	 * bindings controls read-only. Reaching the screen already requires
	 * `edit_theme_options`, which is what `pb_pattern` maps its edit
	 * capabilities to.
	 *
	 * @param array                   $settings The block editor settings.
	 * @param WP_Block_Editor_Context $context  The current editor context.
	 * @return array The filtered settings.
	 */
	public function allow_block_bindings_editing( $settings, $context ) {
		if ( ! isset( $context->name ) || self::EDITOR_CONTEXT !== $context->name ) {
			return $settings;
		}

		$settings['canUpdateBlockBindings'] = current_user_can( 'edit_theme_options' );

		return $settings;
	}

	/**
	 * Creates the admin menu for the Pattern Builder.
	 */
	public function create_admin_menu(): void {
		$this->page_hook = add_theme_page(
			_x( 'Pattern Builder', 'UI String', 'pattern-builder' ),
			_x( 'Pattern Builder', 'UI String', 'pattern-builder' ),
			'edit_theme_options',
			self::PAGE_SLUG,
			array( $this, 'render_admin_menu_page' )
		);

		if ( $this->page_hook ) {
			add_action( 'load-' . $this->page_hook, array( $this, 'setup_screen' ) );
		}
	}

	/**
	 * Marks the edit-mode screen as a block editor screen, as core's own editor pages do —
	 * admin body classes and asset behavior key off it.
	 */
	public function setup_screen(): void {
		if ( $this->get_requested_pattern() ) {
			get_current_screen()->is_block_editor( true );
		}
	}

	/**
	 * The pattern id the page was asked to edit, if any.
	 *
	 * @return string The pattern id, or an empty string on the browse screen.
	 */
	private function get_requested_pattern_type(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return isset( $_GET['type'] ) && 'user' === $_GET['type'] ? 'user' : 'theme';
	}

	/**
	 * The pattern id the page was asked to edit, if any.
	 *
	 * @return string The pattern id, or an empty string on the browse screen.
	 */
	private function get_requested_pattern(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return isset( $_GET['pattern'] ) ? sanitize_text_field( wp_unslash( $_GET['pattern'] ) ) : '';
	}

	/**
	 * Enqueues the pattern browser / editor boot on the plugin's own page.
	 *
	 * @param string $hook_suffix The current admin page.
	 */
	public function enqueue_assets( $hook_suffix ): void {
		if ( ! $this->page_hook || $hook_suffix !== $this->page_hook ) {
			return;
		}

		$asset_path = plugin_dir_path( __FILE__ ) . '../build/PatternBuilder_Admin.asset.php';

		if ( ! file_exists( $asset_path ) ) {
			return;
		}

		$asset   = include $asset_path;
		$pattern = $this->get_requested_pattern();
		wp_add_inline_script(
			'wp-blocks',
			'wp.blocks.unstable__bootstrapServerSideBlockDefinitions(' . wp_json_encode( get_block_editor_server_block_settings() ) . ');',
			'after'
		);

		$editor_context = new WP_Block_Editor_Context( array( 'name' => self::EDITOR_CONTEXT ) );

		wp_add_inline_script(
			'wp-blocks',
			sprintf( 'wp.blocks.setCategories( %s );', wp_json_encode( get_block_categories( $editor_context ) ) ),
			'after'
		);
		$binding_sources = array();
		foreach ( get_all_registered_block_bindings_sources() as $source ) {
			$binding_sources[] = array(
				'name'        => $source->name,
				'label'       => $source->label,
				'usesContext' => $source->uses_context,
			);
		}

		if ( $binding_sources ) {
			wp_add_inline_script(
				'wp-blocks',
				sprintf(
					'for ( const source of %s ) { wp.blocks.registerBlockBindingsSource( source ); }',
					wp_json_encode( $binding_sources, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES )
				),
				'after'
			);
		}

		wp_enqueue_script(
			'pattern-builder-admin',
			plugins_url( '../build/PatternBuilder_Admin.js', __FILE__ ),
			$asset['dependencies'],
			$asset['version'],
			true
		);

		wp_set_script_translations( 'pattern-builder-admin', 'pattern-builder' );

		if ( $pattern ) {
			wp_enqueue_style( 'wp-edit-post' );
		}

		$css_path = plugin_dir_path( __FILE__ ) . '../build/PatternBuilder_Admin.css';
		if ( file_exists( $css_path ) ) {
			wp_enqueue_style(
				'pattern-builder-admin',
				plugins_url( '../build/PatternBuilder_Admin.css', __FILE__ ),
				array( 'wp-components', 'wp-block-editor', 'wp-edit-blocks' ),
				$asset['version']
			);
		} else {
			wp_enqueue_style( 'wp-edit-blocks' );
		}

		wp_enqueue_style( 'wp-format-library' );
		wp_enqueue_media();

		$settings = get_block_editor_settings(
			array_merge(
				get_default_block_editor_settings(),
				array( 'styles' => get_block_editor_theme_styles() )
			),
			$editor_context
		);
		if ( $pattern ) {
			$settings['styles'][] = array(
				'css' => '.editor-visual-editor__post-title-wrapper { display: none; }',
			);
		}

		$browse_url = admin_url( 'themes.php?page=' . self::PAGE_SLUG );

		$back_url = isset( $_GET['back'] ) ? wp_validate_redirect( sanitize_url( wp_unslash( $_GET['back'] ) ), '' ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		wp_add_inline_script(
			'pattern-builder-admin',
			sprintf(
				'window.patternBuilderAdmin = %s;',
				wp_json_encode(
					array(
						'editorSettings'    => $settings,
						'settingsInSidebar' => Pattern_Builder_Site_Editor::shows_pattern_settings(),
						'pattern'           => $pattern ? $pattern : null,
						'patternType'       => $this->get_requested_pattern_type(),
						'adminUrl'          => $browse_url,
						'backUrl'           => $back_url ? $back_url : $browse_url,
						'telemetry'         => Pattern_Builder_Telemetry::client_state(),
						'wordPressVersion'  => Pattern_Builder_Cloud_Porter::wordpress_version(),
						'tileBase'          => $pattern ? '' : Pattern_Builder_Preview::tile_base(),
						'designVersion'     => $pattern ? '' : Pattern_Builder_Preview::design_version(),
						'agents'            => $pattern ? null : Pattern_Builder_Mcp::client_state(),
					) + ( $pattern ? array() : self::browse_state() )
				)
			),
			'before'
		);
		do_action( 'enqueue_block_editor_assets' );
	}

	/**
	 * What decides the browse screen's tabs and the one it opens on.
	 *
	 * @return array {
	 *     @type string $siteEditorPatternsUrl The Site Editor's Patterns list, where Pattern
	 *                                         Builder is in it; an empty string anywhere else.
	 *     @type bool   $connected             Whether the current user is connected to the cloud.
	 * }
	 */
	public static function browse_state(): array {
		return array(
			'siteEditorPatternsUrl' => Pattern_Builder_Site_Editor::is_available()
				? admin_url( 'site-editor.php?p=%2Fpattern' )
				: '',
			'connected'             => Pattern_Builder_Cloud::is_connected(),
		);
	}

	/**
	 * Renders the mount point for the pattern browser or editor.
	 */
	public function render_admin_menu_page(): void {
		if ( $this->get_requested_pattern() ) {
			echo '<div class="block-editor">';
			echo '<div id="pattern-builder-admin" class="block-editor__container hide-if-no-js"></div>';
			echo '</div>';
			return;
		}

		echo '<div id="pattern-builder-admin" class="pattern-builder-admin"></div>';
	}
}
