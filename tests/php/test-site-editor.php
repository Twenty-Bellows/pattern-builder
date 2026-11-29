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
		$this->assertFalse( has_filter( 'rest_request_after_callbacks', array( $absent, 'mark_theme_patterns' ) ) );
		$this->assertFalse( has_action( 'wp_entity_fields_api_init', array( $absent, 'register_pattern_settings' ) ) );
		$this->assertFalse( has_filter( 'get_entity_view_config_posttype_pb_pattern', array( $absent, 'pattern_settings_form' ) ) );

		$present = new Pattern_Builder_Site_Editor( true );

		$this->assertSame( 10, has_action( 'init', array( $present, 'register_script_modules' ) ) );
		$this->assertSame( 10, has_action( 'wp_entity_actions_api_init', array( $present, 'register_actions' ) ) );
		$this->assertSame( 20, has_filter( 'rest_request_after_callbacks', array( $present, 'mark_theme_patterns' ) ) );
		$this->assertSame( 10, has_action( 'wp_entity_fields_api_init', array( $present, 'register_pattern_settings' ) ) );
		$this->assertSame( 10, has_filter( 'get_entity_view_config_posttype_pb_pattern', array( $present, 'pattern_settings_form' ) ) );

		remove_action( 'init', array( $present, 'register_script_modules' ) );
		remove_action( 'wp_entity_actions_api_init', array( $present, 'register_actions' ) );
		remove_action( 'wp_entity_fields_api_init', array( $present, 'register_pattern_settings' ) );
		remove_filter( 'get_entity_view_config_posttype_pb_pattern', array( $present, 'pattern_settings_form' ) );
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
	 * Edit is registered on the entity the Patterns list reads, beside core's actions, as a
	 * primary action — which is what puts it first in a row's menu — and points at the module
	 * that gives it a callback.
	 */
	public function test_registers_edit_as_a_primary_action() {
		$this->require_entity_apis();
		$this->built_asset( Pattern_Builder_Site_Editor::MODULES[ Pattern_Builder_Site_Editor::ACTIONS_MODULE ] );

		$actions = array_column( wp_get_registered_entity_actions( 'postType', 'wp_block' ), null, 'id' );

		$this->assertArrayHasKey( 'duplicate-pattern', $actions, 'Core’s actions are still there.' );
		$this->assertSame(
			array(
				'id'        => 'pattern-builder-edit',
				'label'     => 'Edit',
				'isPrimary' => true,
				'origin'    => array( 'registeredBy' => 'pattern-builder' ),
			),
			$actions['pattern-builder-edit']
		);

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
		$result   = ( new Pattern_Builder_Site_Editor( false ) )->mark_theme_patterns( $response, array(), new WP_REST_Request( 'GET', '/wp/v2/block-patterns/categories' ) );

		$this->assertSame( array( array( 'name' => 'acme/hero' ) ), $result->get_data() );
	}

	/**
	 * The settings of a theme pattern, in the order the editor's sidebar lists them: the
	 * main six, then the ones folded under Advanced.
	 */
	const PATTERN_SETTINGS = array( 'title', 'description', 'categories', 'synced', 'inserter', 'postTypes', 'keywords', 'viewportWidth', 'blockTypes', 'templateTypes', 'pattern-slug', 'additionalMetadata' );

	/**
	 * On an older WordPress a theme pattern's settings are the plugin's own panel, and the
	 * pages say so.
	 */
	public function test_a_theme_patterns_settings_are_not_the_editors_fields_on_an_older_wordpress() {
		if ( Pattern_Builder_Site_Editor::is_available() ) {
			$this->markTestSkipped( 'This WordPress has the entity APIs.' );
		}

		$this->assertFalse( Pattern_Builder_Site_Editor::shows_pattern_settings() );
	}

	/**
	 * A theme pattern's settings are the fields of its entity, every one of them and nothing
	 * else: the fields WordPress gives any post type describe a row a file does not have.
	 */
	public function test_a_theme_patterns_settings_are_the_fields_of_its_entity() {
		$this->require_entity_apis();
		$this->built_asset( Pattern_Builder_Site_Editor::MODULES[ Pattern_Builder_Site_Editor::FIELDS_MODULE ] );

		$this->assertTrue( Pattern_Builder_Site_Editor::shows_pattern_settings() );

		$fields = array_column( wp_get_registered_entity_fields( 'postType', 'pb_pattern' ), null, 'id' );

		$this->assertSame( self::PATTERN_SETTINGS, array_keys( $fields ) );
		foreach ( $fields as $id => $field ) {
			$this->assertSame( 'pattern-builder', $field['origin']['registeredBy'], "{$id} is the plugin's." );
			$this->assertNotSame( '', $field['label'], "{$id} has a label." );
		}

		$this->assertSame( 'Name', $fields['title']['label'] );
		$this->assertSame( 'Show in inserter', $fields['inserter']['label'] );
		$this->assertSame( 'Starter pattern for', $fields['postTypes']['label'] );
		$this->assertSame( 'Nothing', $fields['postTypes']['placeholder'] );
		$this->assertSame( 'toggle', $fields['synced']['Edit'] );
		$this->assertSame( 'toggle', $fields['inserter']['Edit'] );
		$this->assertContains(
			array(
				'value' => 'page',
				'label' => 'Page',
			),
			$fields['postTypes']['elements']
		);
		$this->assertNotContains( 'pb_pattern', array_column( $fields['postTypes']['elements'], 'value' ), 'Only a post type a person writes in.' );

		$modules = array_column( wp_get_registered_entity_field_modules( 'postType', 'pb_pattern' ), 'fields', 'id' );

		$this->assertSame( array( Pattern_Builder_Site_Editor::FIELDS_MODULE => self::PATTERN_SETTINGS ), $modules );
	}

	/**
	 * Every field but the slug edits the property of a theme pattern's record it is named
	 * after, which is how an edit in the sidebar reaches the pattern's file.
	 */
	public function test_each_field_is_named_after_what_a_save_writes() {
		$this->require_entity_apis();

		$writable = array_keys( ( new \TwentyBellows\PatternBuilder\Pattern_Builder_REST_Patterns_Controller() )->get_item_schema()['properties'] );

		foreach ( array_column( Pattern_Builder_Site_Editor::pattern_settings_fields(), 'id' ) as $id ) {
			if ( 'pattern-slug' === $id ) {
				continue;
			}

			$this->assertContains( $id, $writable, "{$id} is a property of a theme pattern's record." );
		}
	}

	/**
	 * The form lists the main settings in the design's order and folds the rest away, and
	 * names no field that is not registered.
	 */
	public function test_the_form_lays_out_the_main_settings_and_folds_the_rest_under_advanced() {
		$this->require_entity_apis();
		$this->built_asset( Pattern_Builder_Site_Editor::MODULES[ Pattern_Builder_Site_Editor::FIELDS_MODULE ] );

		$form = wp_get_entity_view_config( 'postType', 'pb_pattern' )['form'];
		$ids  = array_map(
			static function ( $field ) {
				return is_array( $field ) ? $field['id'] : $field;
			},
			$form['fields']
		);

		$this->assertSame( array( 'type' => 'panel' ), $form['layout'] );
		$this->assertSame( array( 'title', 'description', 'categories', 'synced', 'inserter', 'postTypes', 'advanced' ), $ids );

		$advanced = end( $form['fields'] );

		$this->assertSame( 'Advanced', $advanced['label'] );
		$this->assertSame( 'details', $advanced['layout']['type'] );
		$this->assertSame( array( 'keywords', 'viewportWidth', 'blockTypes', 'templateTypes', 'pattern-slug', 'additionalMetadata' ), $advanced['children'] );
		$this->assertSame( self::PATTERN_SETTINGS, array_merge( array_slice( $ids, 0, 6 ), $advanced['children'] ) );
	}

	/**
	 * Another post type's form is left as WordPress built it.
	 */
	public function test_no_other_post_types_form_is_changed() {
		$this->require_entity_apis();

		$ids = array_map(
			static function ( $field ) {
				return is_array( $field ) ? $field['id'] : $field;
			},
			wp_get_entity_view_config( 'postType', 'wp_block' )['form']['fields']
		);

		$this->assertContains( 'sync-status', $ids );
		$this->assertNotContains( 'inserter', $ids );
	}

	/**
	 * A theme pattern's own menu holds the plugin's actions, and none of the ones WordPress
	 * gives a post: its Trash would delete the file without asking where the pattern is used.
	 */
	public function test_a_theme_patterns_menu_holds_the_plugins_actions_only() {
		$this->require_entity_apis();
		$this->built_asset( Pattern_Builder_Site_Editor::MODULES[ Pattern_Builder_Site_Editor::ACTIONS_MODULE ] );

		$actions = array_column( wp_get_registered_entity_actions( 'postType', 'pb_pattern' ), 'label', 'id' );

		$this->assertSame(
			array(
				'pattern-builder-duplicate'     => 'Duplicate',
				'pattern-builder-export-json'   => 'Export JSON',
				'pattern-builder-export-markup' => 'Export markup',
				'pattern-builder-convert'       => 'Convert to User Pattern',
				'pattern-builder-delete'        => 'Delete',
			),
			$actions
		);
		$this->assertSame( array(), array_intersect( Pattern_Builder_Site_Editor::ROWLESS_ACTIONS, array_keys( $actions ) ) );
		$this->assertArrayHasKey( 'move-to-trash', array_column( wp_get_registered_entity_actions( 'postType', 'page' ), null, 'id' ), 'A page keeps its own.' );
	}
}
