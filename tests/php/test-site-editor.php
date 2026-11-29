<?php
/**
 * Tests for Pattern Builder in the Site Editor's Patterns list.
 *
 * @package Pattern_Builder
 */

use TwentyBellows\PatternBuilder\Pattern_Builder_Site_Editor;
use TwentyBellows\PatternBuilder\Synced_Patterns;

/**
 * The script modules, the action they back, and the check that keeps both off an older WordPress.
 *
 * @covers \TwentyBellows\PatternBuilder\Pattern_Builder_Site_Editor
 */
class Test_Site_Editor extends Pattern_Test_Case {
	/**
	 * The directory standing in for the active theme.
	 *
	 * @var string
	 */
	private $theme_dir = '';

	/**
	 * Sets the test up.
	 */
	public function set_up() {
		parent::set_up();

		$this->theme_dir = sys_get_temp_dir() . '/pattern-builder-site-editor-theme';
		if ( ! is_dir( $this->theme_dir . '/patterns' ) ) {
			mkdir( $this->theme_dir . '/patterns', 0777, true );
		}
		add_filter( 'stylesheet_directory', array( $this, 'theme_dir' ) );
		add_filter( 'template_directory', array( $this, 'theme_dir' ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Tears the test down.
	 */
	public function tear_down() {
		remove_filter( 'stylesheet_directory', array( $this, 'theme_dir' ) );
		remove_filter( 'template_directory', array( $this, 'theme_dir' ) );
		foreach ( (array) glob( $this->theme_dir . '/patterns/*' ) as $file ) {
			unlink( $file );
		}

		parent::tear_down();
	}

	/**
	 * The directory standing in for the active theme.
	 *
	 * @return string Absolute path.
	 */
	public function theme_dir() {
		return $this->theme_dir;
	}

	/**
	 * Skips a test of the 7.2 APIs on a WordPress without them.
	 */
	private function require_entity_apis(): void {
		if ( ! Pattern_Builder_Site_Editor::is_available() ) {
			$this->markTestSkipped( 'This WordPress has no entity actions and fields APIs.' );
		}
	}

	/**
	 * The built asset file of a script module, skipping the test when the plugin is not built.
	 *
	 * @param string $path The module's path below `build/`, without its extension.
	 * @return array The asset data.
	 */
	private function built_asset( string $path ): array {
		$file = dirname( PATTERN_BUILDER_FILE ) . '/build/' . $path . '.asset.php';

		if ( ! file_exists( $file ) ) {
			$this->markTestSkipped( 'The plugin is not built: run `npm run build`.' );
		}

		return include $file;
	}

	/**
	 * Writes a pattern file into the stand-in theme and registers it, as core would have.
	 *
	 * @param string $slug   The pattern's slug.
	 * @param bool   $synced Whether the file says `Synced: yes`.
	 */
	private function add_theme_pattern( string $slug, bool $synced = false ): void {
		$content = '<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->';

		file_put_contents(
			$this->theme_dir . '/patterns/' . basename( $slug ) . '.php',
			"<?php\n/**\n * Title: Hero\n * Slug: {$slug}\n" . ( $synced ? " * Synced: yes\n" : '' ) . " */\n?>\n{$content}\n"
		);

		$this->register_pattern( $slug, $content, array( 'title' => 'Hero' ) );
		if ( $synced ) {
			$this->mark_synced( $slug );
		}
	}

	/**
	 * Requests the patterns the editors list, keyed by name.
	 *
	 * @return array[] The patterns in the response.
	 */
	private function request_patterns(): array {
		$response = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/wp/v2/block-patterns/patterns' ) );

		$this->assertSame( 200, $response->get_status() );

		return array_column( $response->get_data(), null, 'name' );
	}

	/**
	 * The check is the presence of both APIs, and on 7.2 both are there.
	 */
	public function test_available_exactly_when_wordpress_has_both_entity_apis() {
		$this->assertSame(
			function_exists( 'wp_register_entity_actions' ) && function_exists( 'wp_update_entity_fields' ),
			Pattern_Builder_Site_Editor::is_available()
		);

		if ( version_compare( get_bloginfo( 'version' ), '7.2-alpha', '>=' ) ) {
			$this->assertTrue( Pattern_Builder_Site_Editor::is_available() );
		}
	}

	/**
	 * Without the APIs nothing is hooked, so nothing is registered or printed.
	 */
	public function test_hooks_nothing_without_the_entity_apis() {
		$absent = new Pattern_Builder_Site_Editor( false );

		$this->assertFalse( has_action( 'init', array( $absent, 'register_script_modules' ) ) );
		$this->assertFalse( has_action( 'wp_entity_actions_api_init', array( $absent, 'register_actions' ) ) );
		$this->assertFalse( has_filter( 'rest_request_after_callbacks', array( $absent, 'mark_theme_patterns' ) ) );

		$present = new Pattern_Builder_Site_Editor( true );

		$this->assertSame( 10, has_action( 'init', array( $present, 'register_script_modules' ) ) );
		$this->assertSame( -1, has_action( 'wp_entity_actions_api_init', array( $present, 'register_actions' ) ) );
		$this->assertSame( 20, has_filter( 'rest_request_after_callbacks', array( $present, 'mark_theme_patterns' ) ) );

		remove_action( 'init', array( $present, 'register_script_modules' ) );
		remove_action( 'wp_entity_actions_api_init', array( $present, 'register_actions' ), -1 );
		remove_filter( 'rest_request_after_callbacks', array( $present, 'mark_theme_patterns' ), 20 );
	}

	/**
	 * On a WordPress without the APIs the plugin registered no module of its own.
	 */
	public function test_registers_no_module_on_an_older_wordpress() {
		if ( Pattern_Builder_Site_Editor::is_available() ) {
			$this->markTestSkipped( 'This WordPress has the entity APIs.' );
		}

		foreach ( array_keys( Pattern_Builder_Site_Editor::MODULES ) as $id ) {
			$this->assertFalse( Pattern_Builder_Site_Editor::has_module( $id ) );
		}
	}

	/**
	 * Each module is registered from its built file, with that file's version.
	 */
	public function test_registers_each_module_from_its_asset_file() {
		$this->require_entity_apis();

		foreach ( Pattern_Builder_Site_Editor::MODULES as $id => $path ) {
			$asset  = $this->built_asset( $path );
			$module = wp_script_modules()->get_registered( $id );

			$this->assertIsArray( $module, "{$id} is registered." );
			$this->assertStringEndsWith( "/build/{$path}.js", $module['src'] );
			$this->assertSame( $asset['version'], $module['version'] );
			$this->assertSame( 'pattern-builder', $module['textdomain'] );
			$this->assertSame(
				array_column( $asset['module_dependencies'], 'id' ),
				array_column( $module['dependencies'], 'id' )
			);
		}
	}

	/**
	 * A module reaches WordPress's packages through `window.wp`, and is imported by the
	 * editor script, so every package it reads has to be one that script loads.
	 */
	public function test_every_package_a_module_reads_is_loaded_with_the_editor() {
		$this->require_entity_apis();

		$loaded = array();
		$queue  = array( 'wp-editor' );
		while ( $queue ) {
			$handle = array_pop( $queue );
			if ( isset( $loaded[ $handle ] ) || ! isset( wp_scripts()->registered[ $handle ] ) ) {
				continue;
			}
			$loaded[ $handle ] = true;
			$queue             = array_merge( $queue, wp_scripts()->registered[ $handle ]->deps );
		}

		foreach ( Pattern_Builder_Site_Editor::MODULES as $id => $path ) {
			$asset = $this->built_asset( $path );

			$this->assertSame( array(), array_values( array_diff( $asset['dependencies'], array_keys( $loaded ) ) ), "{$id} reads only what the editor script loads." );
		}
	}

	/**
	 * Edit is registered on the entity the Patterns list reads, ahead of core's own actions,
	 * and points at the module that gives it a callback.
	 */
	public function test_registers_edit_ahead_of_cores_actions() {
		$this->require_entity_apis();
		$this->built_asset( Pattern_Builder_Site_Editor::MODULES[ Pattern_Builder_Site_Editor::ACTIONS_MODULE ] );

		$actions = wp_get_registered_entity_actions( 'postType', 'wp_block' );

		$this->assertSame( 'pattern-builder-edit', $actions[0]['id'] );
		$this->assertSame( 'Edit', $actions[0]['label'] );
		$this->assertSame( array( 'registeredBy' => 'pattern-builder' ), $actions[0]['origin'] );
		$this->assertContains( 'duplicate-pattern', array_column( $actions, 'id' ), 'Core’s actions are still there.' );

		$modules = array_column( wp_get_registered_entity_action_modules( 'postType', 'wp_block' ), 'actions', 'id' );

		$this->assertSame( array( 'pattern-builder-edit' ), $modules[ Pattern_Builder_Site_Editor::ACTIONS_MODULE ] );
	}

	/**
	 * The editor script declares the module, which is what puts it in the page's import map.
	 */
	public function test_the_editor_script_declares_the_module() {
		$this->require_entity_apis();
		$this->built_asset( Pattern_Builder_Site_Editor::MODULES[ Pattern_Builder_Site_Editor::ACTIONS_MODULE ] );

		$scripts = new WP_Scripts();
		wp_default_scripts( $scripts );
		wp_default_packages( $scripts );
		$scripts->enqueue( 'wp-editor' );

		_wp_add_entity_action_modules_to_editor_script( $scripts );

		$this->assertContains(
			array(
				'id'     => Pattern_Builder_Site_Editor::ACTIONS_MODULE,
				'import' => 'dynamic',
			),
			$scripts->get_data( 'wp-editor', 'module_dependencies' )
		);
	}

	/**
	 * The modules are told where the editor is, where the REST routes are and which theme is active.
	 */
	public function test_module_data_carries_the_settings() {
		$data = Pattern_Builder_Site_Editor::module_data( array( 'kept' => true ) );

		$this->assertTrue( $data['kept'] );
		$this->assertSame( admin_url( 'themes.php?page=pattern-builder' ), $data['adminEditorUrl'] );
		$this->assertSame( 'pattern-builder/v1', $data['restNamespace'] );
		$this->assertSame( get_stylesheet(), $data['stylesheet'] );

		if ( Pattern_Builder_Site_Editor::has_module( Pattern_Builder_Site_Editor::ACTIONS_MODULE ) ) {
			$this->assertSame( $data, array_merge( array( 'kept' => true ), apply_filters( 'script_module_data_' . Pattern_Builder_Site_Editor::ACTIONS_MODULE, array() ) ) );
		}
	}

	/**
	 * A pattern file in the theme is marked, under its own name and under the name of the
	 * entry that inserts a synced one; a pattern something else registered is not.
	 */
	public function test_marks_the_patterns_that_are_theme_files() {
		$this->require_entity_apis();

		$this->add_theme_pattern( 'acme/hero' );
		$this->add_theme_pattern( 'acme/footer', true );
		$this->register_pattern( 'shop/banner', '<!-- wp:paragraph --><p>Sale</p><!-- /wp:paragraph -->' );

		$patterns = $this->request_patterns();

		$this->assertSame( 'theme', $patterns['acme/hero']['pattern_builder_source'] );
		$this->assertSame( 'theme', $patterns['acme/footer']['pattern_builder_source'] );
		$this->assertSame( 'theme', $patterns[ Synced_Patterns::get_inserter_slug( 'acme/footer' ) ]['pattern_builder_source'] );
		$this->assertArrayNotHasKey( 'pattern_builder_source', $patterns['shop/banner'] );
	}

	/**
	 * Any other response is left exactly as it was.
	 */
	public function test_leaves_other_routes_alone() {
		$this->add_theme_pattern( 'acme/hero' );

		$response = new WP_REST_Response( array( array( 'name' => 'acme/hero' ) ) );
		$result   = ( new Pattern_Builder_Site_Editor( false ) )->mark_theme_patterns( $response, array(), new WP_REST_Request( 'GET', '/wp/v2/block-patterns/categories' ) );

		$this->assertSame( array( array( 'name' => 'acme/hero' ) ), $result->get_data() );
	}
}
