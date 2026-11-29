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
			// A skip nobody reads would let a module ship unchecked, so the workflow fails instead.
			$this->assertFalse( (bool) getenv( 'CI' ), "The plugin is not built: {$file} is missing." );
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
		$this->assertFalse( has_action( 'wp_entity_fields_api_init', array( $absent, 'update_fields' ) ) );
		$this->assertFalse( has_filter( 'rest_request_after_callbacks', array( $absent, 'mark_pattern_sources' ) ) );

		$present = new Pattern_Builder_Site_Editor( true );

		$this->assertSame( 10, has_action( 'init', array( $present, 'register_script_modules' ) ) );
		$this->assertSame( 10, has_action( 'wp_entity_actions_api_init', array( $present, 'register_actions' ) ) );
		$this->assertSame( 10, has_action( 'wp_entity_fields_api_init', array( $present, 'update_fields' ) ) );
		$this->assertSame( 20, has_filter( 'rest_request_after_callbacks', array( $present, 'mark_pattern_sources' ) ) );

		remove_action( 'init', array( $present, 'register_script_modules' ) );
		remove_action( 'wp_entity_actions_api_init', array( $present, 'register_actions' ) );
		remove_action( 'wp_entity_fields_api_init', array( $present, 'update_fields' ) );
		remove_filter( 'rest_request_after_callbacks', array( $present, 'mark_pattern_sources' ), 20 );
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
	 * The plugin's actions lead the list in the order a menu shows them, three of them
	 * primary — which is what puts each first on its own kind of row — and all point at
	 * the module that gives them a callback.
	 */
	public function test_registers_its_actions_ahead_of_cores() {
		$this->require_entity_apis();
		$this->built_asset( Pattern_Builder_Site_Editor::MODULES[ Pattern_Builder_Site_Editor::ACTIONS_MODULE ] );

		$actions = wp_get_registered_entity_actions( 'postType', 'wp_block' );
		$ours    = array(
			'pattern-builder-move-to-theme',
			'pattern-builder-copy-to-theme',
			'pattern-builder-edit',
			'pattern-builder-rename',
			'pattern-builder-duplicate',
			'pattern-builder-move-to-site',
			'pattern-builder-delete',
		);

		$this->assertSame( $ours, array_slice( array_column( $actions, 'id' ), 0, count( $ours ) ) );

		$by_id = array_column( $actions, null, 'id' );
		$this->assertSame(
			array(
				'id'        => 'pattern-builder-edit',
				'label'     => 'Edit',
				'isPrimary' => true,
				'origin'    => array( 'registeredBy' => 'pattern-builder' ),
			),
			$by_id['pattern-builder-edit']
		);
		$this->assertTrue( $by_id['pattern-builder-move-to-theme']['isPrimary'] );
		$this->assertTrue( $by_id['pattern-builder-copy-to-theme']['isPrimary'] );
		$this->assertArrayNotHasKey( 'isPrimary', $by_id['pattern-builder-delete'] );
		$this->assertSame( 'Rename', $by_id['pattern-builder-rename']['modalHeader'] );
		$this->assertSame( 'Duplicate pattern', $by_id['pattern-builder-duplicate']['modalHeader'] );

		$modules = array_column( wp_get_registered_entity_action_modules( 'postType', 'wp_block' ), 'actions', 'id' );

		$this->assertSame( $ours, $modules[ Pattern_Builder_Site_Editor::ACTIONS_MODULE ] );
	}

	/**
	 * Core's actions are put back after the plugin's exactly as they were: the same ones, in
	 * core's order, under core's name and with core's modules — but for Duplicate, whose
	 * module is the one that keeps it off theme and plugin rows.
	 */
	public function test_puts_cores_actions_back_as_they_were() {
		$this->require_entity_apis();
		$this->built_asset( Pattern_Builder_Site_Editor::MODULES[ Pattern_Builder_Site_Editor::CORE_ACTIONS_MODULE ] );

		$actions = array_values(
			array_filter(
				wp_get_registered_entity_actions( 'postType', 'wp_block' ),
				static function ( $action ) {
					return 'core' === $action['origin']['registeredBy'];
				}
			)
		);
		$ids     = array_column( $actions, 'id' );

		// The order register_core_entity_actions() registers them in.
		$core_order = array( 'view-post', 'view-post-revisions', 'duplicate-post', 'duplicate-template-part', 'duplicate-pattern', 'rename-post', 'order-pages', 'export-pattern', 'restore', 'reset-post', 'delete-post', 'move-to-trash', 'permanently-delete', 'set-as-homepage', 'set-as-posts-page' );
		$this->assertSame( array_values( array_intersect( $core_order, $ids ) ), $ids );
		foreach ( array( 'duplicate-pattern', 'rename-post', 'export-pattern', 'delete-post' ) as $id ) {
			$this->assertContains( $id, $ids );
		}

		$by_id = array_column( $actions, null, 'id' );
		$this->assertSame( 'Duplicate pattern', $by_id['duplicate-pattern']['modalHeader'] );
		$this->assertTrue( $by_id['delete-post']['isPrimary'] );
		$this->assertTrue( $by_id['delete-post']['supportsBulk'] );

		$module_of = array();
		foreach ( wp_get_registered_entity_action_modules( 'postType', 'wp_block' ) as $module ) {
			$module_of += array_fill_keys( $module['actions'], $module['id'] );
		}

		$this->assertSame( Pattern_Builder_Site_Editor::CORE_ACTIONS_MODULE, $module_of['duplicate-pattern'] );
		$this->assertSame( '@wordpress/core-actions/wp_block', $module_of['export-pattern'] );
		$this->assertSame( '@wordpress/core-actions/post_type_supports', $module_of['rename-post'] );
		$this->assertSame( '@wordpress/core-actions/post_type_supports', $module_of['delete-post'] );
	}

	/**
	 * The actions of template parts, which share the screen, are not touched.
	 */
	public function test_leaves_template_part_actions_alone() {
		$this->require_entity_apis();

		foreach ( wp_get_registered_entity_actions( 'postType', 'wp_template_part' ) as $action ) {
			$this->assertSame( 'core', $action['origin']['registeredBy'], $action['id'] );
		}
		foreach ( array_column( wp_get_registered_entity_action_modules( 'postType', 'wp_template_part' ), 'id' ) as $module ) {
			$this->assertStringStartsWith( '@wordpress/', $module );
		}
	}

	/**
	 * Saving to a collection is offered to someone connected to the cloud and to nobody else:
	 * the plugin works disconnected, and then there is nowhere to save to.
	 */
	public function test_offers_save_to_my_collection_only_when_connected() {
		$ids = static function () {
			return array_column( Pattern_Builder_Site_Editor::action_definitions(), 'id' );
		};

		$this->assertNotContains( 'pattern-builder-save-to-collection', $ids() );

		update_user_meta( get_current_user_id(), \TwentyBellows\PatternBuilder\Pattern_Builder_Cloud::META_TOKEN, 'a-token' );

		$this->assertTrue( \TwentyBellows\PatternBuilder\Pattern_Builder_Cloud::is_connected() );
		$this->assertSame(
			array( 'pattern-builder-move-to-site', 'pattern-builder-save-to-collection', 'pattern-builder-delete' ),
			array_slice( $ids(), -3 ),
			'Between Move to site and Delete, which stays last.'
		);
	}

	/**
	 * The module that narrows core's Duplicate holds nothing but core's own module and the
	 * reading of a row, so the only thing it can fail for is core's module.
	 */
	public function test_the_core_actions_module_depends_only_on_cores() {
		$this->require_entity_apis();
		$asset = $this->built_asset( Pattern_Builder_Site_Editor::MODULES[ Pattern_Builder_Site_Editor::CORE_ACTIONS_MODULE ] );

		$this->assertSame( array(), $asset['dependencies'] );
		$this->assertSame( array( '@wordpress/core-actions/wp_block' ), array_column( $asset['module_dependencies'], 'id' ) );
		$this->assertIsArray( wp_script_modules()->get_registered( '@wordpress/core-actions/wp_block' ) );
	}

	/**
	 * Core's title and sync status fields are updated, not replaced: every property core
	 * gave them is still there and nothing is added that would need the plugin's module to
	 * work, and that module is listed after core's, which is what lets its parts win.
	 */
	public function test_updates_cores_title_and_sync_status_fields() {
		$this->require_entity_apis();
		$this->built_asset( Pattern_Builder_Site_Editor::MODULES[ Pattern_Builder_Site_Editor::FIELDS_MODULE ] );

		$fields = array_column( wp_get_registered_entity_fields( 'postType', 'wp_block' ), null, 'id' );

		$this->assertSame( 'Title', $fields['title']['label'] );
		$this->assertContains( 'pattern-builder', $fields['title']['origin']['updatedBy'] );

		$status = $fields['sync-status'];
		$this->assertFalse( $status['enableSorting'], 'Sorting would need a value only the module could give.' );
		$this->assertSame( 'Sync status', $status['label'] );
		$this->assertSame( array( 'fully', 'unsynced' ), array_column( $status['elements'], 'value' ), 'Core’s filter keeps its two choices.' );
		$this->assertSame( array( 'is' ), $status['filterBy']['operators'] );
		$this->assertContains( 'pattern-builder', $status['origin']['updatedBy'] );
		$this->assertNotContains( 'pattern-builder', $fields['excerpt']['origin']['updatedBy'] ?? array() );

		$modules = wp_get_registered_entity_field_modules( 'postType', 'wp_block' );
		$ids     = array_column( $modules, 'id' );
		$ours    = array_search( Pattern_Builder_Site_Editor::FIELDS_MODULE, $ids, true );

		$this->assertNotFalse( $ours );
		$this->assertSame( array( 'title', 'sync-status' ), $modules[ $ours ]['fields'] );
		$this->assertLessThan( $ours, array_search( '@wordpress/core-fields/wp_block', $ids, true ), 'Core’s module is merged first.' );
	}

	/**
	 * The fields module wraps core's own, so it names it as a dependency WordPress has.
	 */
	public function test_the_fields_module_depends_on_cores() {
		$this->require_entity_apis();
		$asset = $this->built_asset( Pattern_Builder_Site_Editor::MODULES[ Pattern_Builder_Site_Editor::FIELDS_MODULE ] );

		$this->assertSame( array( '@wordpress/core-fields/wp_block' ), array_column( $asset['module_dependencies'], 'id' ) );
		$this->assertIsArray( wp_script_modules()->get_registered( '@wordpress/core-fields/wp_block' ) );
	}

	/**
	 * The fields of template parts, which share the screen, are not touched.
	 */
	public function test_leaves_template_part_fields_alone() {
		$this->require_entity_apis();

		foreach ( wp_get_registered_entity_fields( 'postType', 'wp_template_part' ) as $field ) {
			$this->assertNotContains( 'pattern-builder', $field['origin']['updatedBy'] ?? array(), $field['id'] );
		}
		$this->assertNotContains( Pattern_Builder_Site_Editor::FIELDS_MODULE, array_column( wp_get_registered_entity_field_modules( 'postType', 'wp_template_part' ), 'id' ) );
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
	 * Every registered pattern says where it comes from: a theme file, under its own name and
	 * under the name of the entry that inserts a synced one, with whether it is synced; or
	 * one the theme asked the pattern directory for; or something else's registration. One
	 * of WordPress's own says nothing.
	 */
	public function test_says_where_each_pattern_comes_from() {
		$this->require_entity_apis();

		$this->add_theme_pattern( 'acme/hero' );
		$this->add_theme_pattern( 'acme/footer', true );
		$this->register_pattern( 'shop/banner', '<!-- wp:paragraph --><p>Sale</p><!-- /wp:paragraph -->' );
		$this->register_pattern( 'core/own', '<!-- wp:paragraph --><p>Core</p><!-- /wp:paragraph -->', array( 'source' => 'core' ) );
		$this->register_pattern( 'directory/featured', '<!-- wp:paragraph --><p>Directory</p><!-- /wp:paragraph -->', array( 'source' => 'pattern-directory/featured' ) );
		$this->register_pattern( 'directory/asked-for', '<!-- wp:paragraph --><p>Directory</p><!-- /wp:paragraph -->', array( 'source' => 'pattern-directory/theme' ) );

		$patterns  = $this->request_patterns();
		$companion = Synced_Patterns::get_inserter_slug( 'acme/footer' );

		$this->assertSame( 'theme', $patterns['acme/hero']['pattern_builder_source'] );
		$this->assertFalse( $patterns['acme/hero']['pattern_builder_synced'] );
		$this->assertSame( 'theme', $patterns['acme/footer']['pattern_builder_source'] );
		$this->assertTrue( $patterns['acme/footer']['pattern_builder_synced'] );
		$this->assertSame( 'theme', $patterns[ $companion ]['pattern_builder_source'] );
		$this->assertTrue( $patterns[ $companion ]['pattern_builder_synced'] );

		$this->assertSame( 'plugin', $patterns['shop/banner']['pattern_builder_source'] );
		$this->assertArrayNotHasKey( 'pattern_builder_synced', $patterns['shop/banner'] );

		$this->assertArrayNotHasKey( 'pattern_builder_source', $patterns['core/own'] );
		$this->assertArrayNotHasKey( 'pattern_builder_source', $patterns['directory/featured'] );
		$this->assertSame( 'theme-directory', $patterns['directory/asked-for']['pattern_builder_source'] );
		$this->assertArrayNotHasKey( 'pattern_builder_synced', $patterns['directory/asked-for'] );
	}

	/**
	 * Marking reads the headers and nothing else: a pattern file is a program, and running
	 * every one of them again on each load of an editor is what core already did once.
	 */
	public function test_marking_runs_no_pattern_file() {
		$this->require_entity_apis();

		file_put_contents(
			$this->theme_dir . '/patterns/counted.php',
			"<?php\n/**\n * Title: Counted\n * Slug: acme/counted\n */\n\$GLOBALS['pattern_builder_test_included'] = ( \$GLOBALS['pattern_builder_test_included'] ?? 0 ) + 1;\n?>\n<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->\n"
		);
		$this->register_pattern( 'acme/counted', '<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->' );
		unset( $GLOBALS['pattern_builder_test_included'] );

		$patterns = $this->request_patterns();

		$this->assertSame( 'theme', $patterns['acme/counted']['pattern_builder_source'] );
		$this->assertArrayNotHasKey( 'pattern_builder_test_included', $GLOBALS );
	}

	/**
	 * A child theme's list holds its parent's patterns too, and a slug both have is listed once.
	 */
	public function test_slugs_come_from_the_theme_and_its_parent() {
		$parent = sys_get_temp_dir() . '/pattern-builder-site-editor-parent';
		if ( ! is_dir( $parent . '/patterns/nested' ) ) {
			mkdir( $parent . '/patterns/nested', 0777, true );
		}
		$header = static function ( $slug ) {
			return "<?php\n/**\n * Title: T\n * Slug: {$slug}\n */\n?>\n<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->\n";
		};
		file_put_contents( $this->theme_dir . '/patterns/hero.php', $header( 'acme/hero' ) );
		file_put_contents( $parent . '/patterns/hero.php', $header( 'acme/hero' ) );
		file_put_contents( $parent . '/patterns/nested/footer.php', $header( 'base/footer' ) );
		file_put_contents( $parent . '/patterns/no-slug.php', "<?php\n/**\n * Title: T\n */\n?>\n" );

		remove_filter( 'template_directory', array( $this, 'theme_dir' ) );
		$parent_dir = static function () use ( $parent ) {
			return $parent;
		};
		add_filter( 'template_directory', $parent_dir );

		$store = new \TwentyBellows\PatternBuilder\Pattern_File_Store();
		$slugs = $store->get_theme_pattern_slugs();
		$names = wp_list_pluck( $store->get_theme_patterns(), 'name' );

		remove_filter( 'template_directory', $parent_dir );
		unlink( $parent . '/patterns/nested/footer.php' );
		unlink( $parent . '/patterns/hero.php' );
		unlink( $parent . '/patterns/no-slug.php' );
		rmdir( $parent . '/patterns/nested' );
		rmdir( $parent . '/patterns' );
		rmdir( $parent );

		$this->assertSame( array( 'acme/hero', 'base/footer' ), $slugs );
		$this->assertSame( $names, $slugs, 'The same patterns, in the same order, as the full read.' );
	}

	/**
	 * Any other response is left exactly as it was.
	 */
	public function test_leaves_other_routes_alone() {
		$this->add_theme_pattern( 'acme/hero' );

		$response = new WP_REST_Response( array( array( 'name' => 'acme/hero' ) ) );
		$result   = ( new Pattern_Builder_Site_Editor( false ) )->mark_pattern_sources( $response, array(), new WP_REST_Request( 'GET', '/wp/v2/block-patterns/categories' ) );

		$this->assertSame( array( array( 'name' => 'acme/hero' ) ), $result->get_data() );
	}
}
