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
		$this->assertFalse( has_action( 'wp_entity_actions_api_init', array( $absent, 'narrow_core_duplicate' ) ) );
		$this->assertFalse( has_action( 'wp_entity_fields_api_init', array( $absent, 'update_fields' ) ) );
		$this->assertFalse( has_filter( 'rest_request_after_callbacks', array( $absent, 'mark_pattern_sources' ) ) );

		$present = new Pattern_Builder_Site_Editor( true );

		$this->assertSame( 10, has_action( 'init', array( $present, 'register_script_modules' ) ) );
		$this->assertSame( -1, has_action( 'wp_entity_actions_api_init', array( $present, 'register_actions' ) ) );
		$this->assertSame( 10, has_action( 'wp_entity_actions_api_init', array( $present, 'narrow_core_duplicate' ) ) );
		$this->assertSame( 10, has_action( 'wp_entity_fields_api_init', array( $present, 'update_fields' ) ) );
		$this->assertSame( 20, has_filter( 'rest_request_after_callbacks', array( $present, 'mark_pattern_sources' ) ) );

		remove_action( 'init', array( $present, 'register_script_modules' ) );
		remove_action( 'wp_entity_actions_api_init', array( $present, 'register_actions' ), -1 );
		remove_action( 'wp_entity_actions_api_init', array( $present, 'narrow_core_duplicate' ) );
		remove_action( 'wp_entity_fields_api_init', array( $present, 'update_fields' ) );
		remove_filter( 'rest_request_after_callbacks', array( $present, 'mark_pattern_sources' ), 20 );

		foreach (
			array(
				array( 'wp_entity_actions_api_init', 'register_theme_pattern_actions', PHP_INT_MAX ),
				array( 'wp_entity_fields_api_init', 'register_pattern_settings', 10 ),
				array( 'get_entity_view_config_posttype_pb_pattern', 'pattern_settings_form', 10 ),
			) as list( $hook, $method, $priority )
		) {
			$this->assertFalse( has_filter( $hook, array( $absent, $method ) ) );
			$this->assertSame( $priority, has_filter( $hook, array( $present, $method ) ) );
			remove_filter( $hook, array( $present, $method ), $priority );
		}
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
	 * The actions of patterns as the registry would hold them in a request that began now:
	 * for the current user, with whatever is hooked. The registry fills itself once, so it is
	 * emptied first.
	 *
	 * @return array[] The registered definitions, in order.
	 */
	private function fresh_actions(): array {
		$instance = new ReflectionProperty( WP_Entity_Actions_Registry::class, 'instance' );
		$instance->setAccessible( true );
		$instance->setValue( null, null );

		return wp_get_registered_entity_actions( 'postType', 'wp_block' );
	}

	/**
	 * The module each registered action of patterns points at, by action id.
	 *
	 * @return array<string, string> Module ids.
	 */
	private function action_modules(): array {
		$module_of = array();
		foreach ( wp_get_registered_entity_action_modules( 'postType', 'wp_block' ) as $module ) {
			$module_of += array_fill_keys( $module['actions'], $module['id'] );
		}

		return $module_of;
	}

	/**
	 * The plugin's actions lead the list in the order a menu shows them, three of them
	 * primary — which is what puts each first on its own kind of row — and all point at
	 * the module that gives them a callback.
	 */
	public function test_registers_its_actions_ahead_of_cores() {
		$this->require_entity_apis();
		$this->built_asset( Pattern_Builder_Site_Editor::MODULES[ Pattern_Builder_Site_Editor::ACTIONS_MODULE ] );

		$actions = $this->fresh_actions();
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
				'context'   => 'list',
				'origin'    => array( 'registeredBy' => 'pattern-builder' ),
			),
			$by_id['pattern-builder-edit']
		);
		$this->assertTrue( $by_id['pattern-builder-move-to-theme']['isPrimary'] );
		$this->assertTrue( $by_id['pattern-builder-copy-to-theme']['isPrimary'] );
		$this->assertArrayNotHasKey( 'isPrimary', $by_id['pattern-builder-delete'] );
		$this->assertSame( 'Rename', $by_id['pattern-builder-rename']['modalHeader'] );
		$this->assertSame( 'Duplicate pattern', $by_id['pattern-builder-duplicate']['modalHeader'] );

		$this->assertSame( $ours, array_keys( $this->action_modules(), Pattern_Builder_Site_Editor::ACTIONS_MODULE, true ) );
	}

	/**
	 * Every one of the plugin's actions belongs to the list and nowhere else: without
	 * `context`, WordPress also offers an action in the menu of a pattern open in an editor,
	 * where Move to theme would delete the post under the editor.
	 */
	public function test_every_action_is_for_the_list_only() {
		update_user_meta( get_current_user_id(), \TwentyBellows\PatternBuilder\Pattern_Builder_Cloud::META_TOKEN, 'a-token' );

		$actions = Pattern_Builder_Site_Editor::action_definitions();

		$this->assertCount( 8, $actions );
		foreach ( $actions as $action ) {
			$this->assertSame( 'list', $action['context'], $action['id'] );
		}
	}

	/**
	 * Someone who cannot manage the theme is offered none of the plugin's actions: every one
	 * of them would be refused.
	 */
	public function test_offers_nothing_to_someone_who_cannot_manage_the_theme() {
		$this->require_entity_apis();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );

		$this->assertSame( array(), Pattern_Builder_Site_Editor::action_definitions() );

		$ids = array_column( $this->fresh_actions(), 'id' );

		$this->assertSame( array(), preg_grep( '/^pattern-builder-/', $ids ) );
		$this->assertContains( 'duplicate-pattern', $ids, 'Core’s are all still there.' );
		$this->assertContains( 'rename-post', $ids );
	}

	/**
	 * Where the theme cannot be written, only what does not write it is offered.
	 */
	public function test_offers_only_what_does_not_write_a_theme_that_cannot_be_written() {
		add_filter( 'file_mod_allowed', '__return_false' );
		$ids = array_column( Pattern_Builder_Site_Editor::action_definitions(), 'id' );
		remove_filter( 'file_mod_allowed', '__return_false' );

		$this->assertSame( array( 'pattern-builder-edit' ), $ids );
	}

	/**
	 * Core's actions are left as core registered them — the same ones, in core's order, with
	 * core's modules — but for Duplicate, which is put back at the end of them pointing at
	 * the module that keeps it off theme and plugin rows.
	 */
	public function test_changes_only_cores_duplicate() {
		$this->require_entity_apis();
		$this->built_asset( Pattern_Builder_Site_Editor::MODULES[ Pattern_Builder_Site_Editor::CORE_ACTIONS_MODULE ] );

		$actions = array_values(
			array_filter(
				$this->fresh_actions(),
				static function ( $action ) {
					return 'core' === $action['origin']['registeredBy'];
				}
			)
		);
		$ids     = array_column( $actions, 'id' );

		// The order register_core_entity_actions() registers them in, Duplicate moved last.
		$core_order = array( 'view-post', 'view-post-revisions', 'duplicate-post', 'duplicate-template-part', 'rename-post', 'order-pages', 'export-pattern', 'restore', 'reset-post', 'delete-post', 'move-to-trash', 'permanently-delete', 'set-as-homepage', 'set-as-posts-page', 'duplicate-pattern' );
		$this->assertSame( array_values( array_intersect( $core_order, $ids ) ), $ids );
		foreach ( array( 'duplicate-pattern', 'rename-post', 'export-pattern', 'delete-post' ) as $id ) {
			$this->assertContains( $id, $ids );
		}

		$by_id = array_column( $actions, null, 'id' );
		$this->assertSame(
			array_merge(
				array( 'id' => 'duplicate-pattern' ),
				require ABSPATH . WPINC . '/build/scripts/core-actions/wp_block/duplicate-pattern/action.php',
				array( 'origin' => array( 'registeredBy' => 'core' ) )
			),
			$by_id['duplicate-pattern'],
			'Core’s definition, whole.'
		);

		$module_of = $this->action_modules();

		$this->assertSame( Pattern_Builder_Site_Editor::CORE_ACTIONS_MODULE, $module_of['duplicate-pattern'] );
		$this->assertSame( '@wordpress/core-actions/wp_block', $module_of['export-pattern'] );
		$this->assertSame( '@wordpress/core-actions/post_type_supports', $module_of['rename-post'] );
		$this->assertSame( '@wordpress/core-actions/post_type_supports', $module_of['delete-post'] );
	}

	/**
	 * Another plugin's actions are not touched at all: not their definitions, not their
	 * modules, not where they sit among core's.
	 */
	public function test_leaves_another_plugins_actions_exactly_as_registered() {
		$this->require_entity_apis();

		wp_register_script_module( '@third-party/actions', 'https://example.org/actions.js' );

		$with_module    = array(
			'id'                => 'third-party-everything',
			'label'             => 'Everything',
			'isPrimary'         => true,
			'isDestructive'     => true,
			'supportsBulk'      => true,
			'context'           => 'list',
			'modalHeader'       => 'A header',
			'modalSize'         => 'large',
			'modalFocusOnMount' => 'firstContentElement',
			'hideModalHeader'   => false,
			'disabled'          => false,
			'custom'            => array( 'nested' => array( 1, 'two', null ) ),
		);
		$another        = array(
			'id'    => 'third-party-plain',
			'label' => 'Plain',
		);
		$without_module = array(
			'id'    => 'third-party-no-module',
			'label' => 'No module',
		);
		$register       = static function () use ( $with_module, $another, $without_module ) {
			wp_register_entity_actions( 'third-party', 'postType', 'wp_block', array( $with_module, $another ), '@third-party/actions' );
			wp_register_entity_actions( 'third-party', 'postType', 'wp_block', array( $without_module ) );
		};
		add_action( 'wp_entity_actions_api_init', $register, 5 );

		$actions   = $this->fresh_actions();
		$module_of = $this->action_modules();
		$modules   = array_column( wp_get_registered_entity_action_modules( 'postType', 'wp_block' ), 'actions', 'id' );

		remove_action( 'wp_entity_actions_api_init', $register, 5 );

		$origin = array( 'origin' => array( 'registeredBy' => 'third-party' ) );
		$by_id  = array_column( $actions, null, 'id' );
		$this->assertSame( array_merge( $with_module, $origin ), $by_id['third-party-everything'] );
		$this->assertSame( array_merge( $another, $origin ), $by_id['third-party-plain'] );
		$this->assertSame( array_merge( $without_module, $origin ), $by_id['third-party-no-module'] );

		$this->assertSame( array( 'third-party-everything', 'third-party-plain' ), $modules['@third-party/actions'] );
		$this->assertArrayNotHasKey( 'third-party-no-module', $module_of );

		// Registered after core's, and still after them: only core's Duplicate moved.
		$ids = array_column( $actions, 'id' );
		$this->assertSame(
			array( 'third-party-everything', 'third-party-plain', 'third-party-no-module', 'duplicate-pattern' ),
			array_slice( $ids, -4 )
		);
		$this->assertLessThan( array_search( 'third-party-everything', $ids, true ), array_search( 'delete-post', $ids, true ) );

		wp_deregister_script_module( '@third-party/actions' );
		$this->fresh_actions();
	}

	/**
	 * The actions of template parts, which share the screen, are not touched by what is done
	 * for patterns: beside core's there is only Save to theme, which is a template part's own.
	 */
	public function test_leaves_template_part_actions_alone() {
		$this->require_entity_apis();
		$this->fresh_actions();

		foreach ( wp_get_registered_entity_actions( 'postType', 'wp_template_part' ) as $action ) {
			if ( 'pattern-builder-save-to-theme' !== $action['id'] ) {
				$this->assertSame( 'core', $action['origin']['registeredBy'], $action['id'] );
			}
		}
		foreach ( array_column( wp_get_registered_entity_action_modules( 'postType', 'wp_template_part' ), 'id' ) as $module ) {
			if ( Pattern_Builder_Site_Editor::TEMPLATE_ACTIONS_MODULE !== $module ) {
				$this->assertStringStartsWith( '@wordpress/', $module );
			}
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
	 * Save to theme is the list's alone, and is defined only for someone who can edit the
	 * theme, while saving goes to the theme and the theme can be written.
	 */
	public function test_defines_save_to_theme_for_the_list_while_saves_go_to_a_writable_theme() {
		$save_to_theme = '\\TwentyBellows\\PatternBuilder\\Pattern_Builder_Save_To_Theme';
		$save_to_theme::set_enabled( true );

		$this->assertSame(
			array(
				array(
					'id'      => 'pattern-builder-save-to-theme',
					'label'   => 'Save to theme',
					'context' => 'list',
				),
			),
			Pattern_Builder_Site_Editor::template_action_definitions()
		);

		$save_to_theme::set_enabled( false );
		$this->assertSame( array(), Pattern_Builder_Site_Editor::template_action_definitions(), 'With the switch off.' );
		$save_to_theme::set_enabled( true );

		add_filter( 'file_mod_allowed', '__return_false' );
		$this->assertSame( array(), Pattern_Builder_Site_Editor::template_action_definitions(), 'With a theme that cannot be written.' );
		remove_filter( 'file_mod_allowed', '__return_false' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( array(), Pattern_Builder_Site_Editor::template_action_definitions(), 'For someone who cannot edit the theme.' );

		delete_option( $save_to_theme::OPTION );
	}

	/**
	 * It is registered on templates and on template parts, beside core's Reset, with the
	 * module that decides which rows it is offered on, and on nothing else.
	 */
	public function test_registers_save_to_theme_on_templates_and_parts() {
		$this->require_entity_apis();
		$this->built_asset( Pattern_Builder_Site_Editor::MODULES[ Pattern_Builder_Site_Editor::TEMPLATE_ACTIONS_MODULE ] );
		\TwentyBellows\PatternBuilder\Pattern_Builder_Save_To_Theme::set_enabled( true );
		$this->fresh_actions();

		foreach ( array( 'wp_template', 'wp_template_part' ) as $post_type ) {
			$actions = array_column( wp_get_registered_entity_actions( 'postType', $post_type ), null, 'id' );

			$this->assertArrayHasKey( 'reset-post', $actions, 'Core’s Reset is still there.' );
			$this->assertSame( 'list', $actions['pattern-builder-save-to-theme']['context'] );
			$this->assertSame( array( 'registeredBy' => 'pattern-builder' ), $actions['pattern-builder-save-to-theme']['origin'] );

			$modules = array_column( wp_get_registered_entity_action_modules( 'postType', $post_type ), 'actions', 'id' );

			$this->assertSame( array( 'pattern-builder-save-to-theme' ), $modules[ Pattern_Builder_Site_Editor::TEMPLATE_ACTIONS_MODULE ] );
		}

		$this->assertArrayNotHasKey( 'pattern-builder-save-to-theme', array_column( wp_get_registered_entity_actions( 'postType', 'wp_block' ), null, 'id' ) );
		delete_option( \TwentyBellows\PatternBuilder\Pattern_Builder_Save_To_Theme::OPTION );
	}

	/**
	 * The modules are told whether Save goes to the theme and whether the theme can be
	 * written, which is what a row's Save to theme is offered on.
	 */
	public function test_module_data_carries_the_switch() {
		$data = Pattern_Builder_Site_Editor::module_data( array() );

		$this->assertSame( \TwentyBellows\PatternBuilder\Pattern_Builder_Save_To_Theme::client_state(), $data['saveToTheme'] );
		$this->assertArrayHasKey( 'allowed', $data['themeWrite'] );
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
		$this->assertSame( \TwentyBellows\PatternBuilder\Pattern_Builder_Security::theme_write_status(), $data['themeWrite'] );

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
		$this->built_asset( Pattern_Builder_Site_Editor::MODULES[ Pattern_Builder_Site_Editor::SETTINGS_MODULE ] );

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
		// What it offers is the module's to say, so that anything may also be typed.
		$this->assertArrayNotHasKey( 'elements', $fields['postTypes'] );
		$this->assertArrayNotHasKey( 'elements', $fields['blockTypes'] );

		$modules = array_column( wp_get_registered_entity_field_modules( 'postType', 'pb_pattern' ), 'fields', 'id' );

		$this->assertSame( array( Pattern_Builder_Site_Editor::SETTINGS_MODULE => self::PATTERN_SETTINGS ), $modules );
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
		$this->built_asset( Pattern_Builder_Site_Editor::MODULES[ Pattern_Builder_Site_Editor::SETTINGS_MODULE ] );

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
	 * A theme pattern's own menu holds the plugin's actions and no one else's: WordPress's
	 * Trash would delete the file without asking where the pattern is used, and nothing but
	 * the plugin knows what a pattern kept as a file is. None of them is a list's action,
	 * and none shares an id with an action of the Patterns list.
	 */
	public function test_a_theme_patterns_menu_holds_the_plugins_actions_only() {
		$this->require_entity_apis();
		$this->built_asset( Pattern_Builder_Site_Editor::MODULES[ Pattern_Builder_Site_Editor::EDITOR_ACTIONS_MODULE ] );

		$registered = wp_get_registered_entity_actions( 'postType', 'pb_pattern' );
		$actions    = array_column( $registered, 'label', 'id' );

		$this->assertSame(
			array(
				'pattern-builder-editor-duplicate'     => 'Duplicate',
				'pattern-builder-editor-export-json'   => 'Export JSON',
				'pattern-builder-editor-export-markup' => 'Export markup',
				'pattern-builder-editor-move-to-site'  => 'Move to site',
				'pattern-builder-editor-delete'        => 'Delete',
			),
			$actions
		);
		foreach ( $registered as $action ) {
			$this->assertSame( 'pattern-builder', $action['origin']['registeredBy'] );
			$this->assertArrayNotHasKey( 'context', $action, 'It is the editor\'s, not a list\'s.' );
		}

		$on_the_list = array_column( wp_get_registered_entity_actions( 'postType', 'wp_block' ), 'id' );

		$this->assertSame( array(), array_intersect( array_keys( $actions ), $on_the_list ) );
		$this->assertArrayHasKey( 'move-to-trash', array_column( wp_get_registered_entity_actions( 'postType', 'page' ), null, 'id' ), 'A page keeps its own.' );

		$modules = array_column( wp_get_registered_entity_action_modules( 'postType', 'pb_pattern' ), 'actions', 'id' );

		$this->assertSame( array( Pattern_Builder_Site_Editor::EDITOR_ACTIONS_MODULE ), array_keys( $modules ) );
	}

	/**
	 * An action someone else registers for a theme pattern is dropped, whenever on the
	 * action they registered it: the plugin's turn is the last.
	 */
	public function test_no_one_elses_action_is_left_on_a_theme_pattern() {
		$this->require_entity_apis();
		$this->built_asset( Pattern_Builder_Site_Editor::MODULES[ Pattern_Builder_Site_Editor::EDITOR_ACTIONS_MODULE ] );

		$integration = new Pattern_Builder_Site_Editor( false );
		$third_party = static function () {
			wp_register_entity_actions(
				'someone-else',
				'postType',
				'pb_pattern',
				array(
					array(
						'id'    => 'someone-elses-archive',
						'label' => 'Archive',
					),
				)
			);
		};

		// The registry fires its action once, so the turn is taken again by hand, in order.
		$registry = new ReflectionProperty( WP_Entity_Actions_Registry::class, 'instance' );
		$registry->setAccessible( true );
		$before = $registry->getValue();
		$registry->setValue( null, null );

		add_action( 'wp_entity_actions_api_init', $third_party, 10 );
		add_action( 'wp_entity_actions_api_init', array( $integration, 'register_theme_pattern_actions' ), PHP_INT_MAX );

		$ids = array_column( wp_get_registered_entity_actions( 'postType', 'pb_pattern' ), 'id' );

		remove_action( 'wp_entity_actions_api_init', $third_party, 10 );
		remove_action( 'wp_entity_actions_api_init', array( $integration, 'register_theme_pattern_actions' ), PHP_INT_MAX );
		$registry->setValue( null, $before );

		$this->assertNotContains( 'someone-elses-archive', $ids );
		$this->assertNotContains( 'move-to-trash', $ids );
		$this->assertContains( 'pattern-builder-editor-delete', $ids );
	}

	/**
	 * Someone who cannot manage the theme is offered nothing on a theme pattern, and where the
	 * theme cannot be written only what writes nothing.
	 */
	public function test_a_theme_patterns_actions_follow_what_the_person_and_the_theme_allow() {
		$this->require_entity_apis();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( array(), Pattern_Builder_Site_Editor::theme_pattern_actions() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		add_filter( 'file_mod_allowed', '__return_false' );
		$ids = array_column( Pattern_Builder_Site_Editor::theme_pattern_actions(), 'id' );
		remove_filter( 'file_mod_allowed', '__return_false' );

		$this->assertSame( array( 'pattern-builder-editor-export-json', 'pattern-builder-editor-export-markup' ), $ids );
	}
}
