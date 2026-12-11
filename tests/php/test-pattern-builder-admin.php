<?php
/**
 * Tests for the Appearance → Pattern Builder screen.
 *
 * @package Pattern_Builder
 */

/**
 * The editor settings the screen serves.
 *
 * @covers \TwentyBellows\PatternBuilder\Pattern_Builder_Admin
 */
class Test_Pattern_Builder_Admin extends WP_UnitTestCase {

	/**
	 * The screen's own block editor context.
	 *
	 * @return WP_Block_Editor_Context The context.
	 */
	private function editor_context(): WP_Block_Editor_Context {
		return new WP_Block_Editor_Context( array( 'name' => 'pattern-builder/editor' ) );
	}

	/**
	 * Runs settings through every filter the plugin registers.
	 *
	 * @param WP_Block_Editor_Context $context  The editor context.
	 * @param array                   $settings The settings to filter.
	 * @return array The filtered settings.
	 */
	private function filter_settings( WP_Block_Editor_Context $context, array $settings = array() ): array {
		return apply_filters( 'block_editor_settings_all', $settings, $context );
	}

	/**
	 * Core denies binding edits in this context, which is why the filter exists.
	 */
	public function test_core_denies_binding_edits_without_a_post() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertFalse(
			current_user_can( 'edit_block_binding', $this->editor_context() ),
			'Core was expected to deny edit_block_binding for a postless context.'
		);
	}

	/**
	 * Someone who can edit the pattern can edit its bindings.
	 */
	public function test_grants_binding_edits_to_theme_editors() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$settings = $this->filter_settings( $this->editor_context() );

		$this->assertTrue( $settings['canUpdateBlockBindings'] );
	}

	/**
	 * Someone who cannot edit the pattern cannot edit its bindings.
	 */
	public function test_withholds_binding_edits_from_everyone_else() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$settings = $this->filter_settings( $this->editor_context() );

		$this->assertFalse( $settings['canUpdateBlockBindings'] );
	}

	/**
	 * Every other editor keeps whatever core decided for it.
	 */
	public function test_leaves_other_editor_contexts_alone() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$settings = $this->filter_settings(
			new WP_Block_Editor_Context( array( 'name' => 'core/edit-post' ) )
		);

		$this->assertArrayNotHasKey( 'canUpdateBlockBindings', $settings );
	}

	/**
	 * The rest of the editor's settings survive the filter untouched.
	 */
	public function test_leaves_the_other_settings_alone() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$settings = $this->filter_settings(
			$this->editor_context(),
			array( 'pbTestSetting' => 'kept' )
		);

		$this->assertSame( 'kept', $settings['pbTestSetting'] );
	}

	/**
	 * The settings the browse screen is printed with, read back from the page.
	 *
	 * @param array $query The address's query, as `$_GET`.
	 * @return array The settings.
	 */
	private function printed_settings( array $query = array() ): array {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'appearance_page_pattern-builder' );
		wp_deregister_script( 'pattern-builder-admin' );

		$admin = new \TwentyBellows\PatternBuilder\Pattern_Builder_Admin();
		$hook  = new ReflectionProperty( $admin, 'page_hook' );
		$hook->setAccessible( true );
		$hook->setValue( $admin, 'appearance_page_pattern-builder' );

		$before = $_GET;
		$_GET   = $query;
		$admin->enqueue_assets( 'appearance_page_pattern-builder' );
		$_GET = $before;

		$printed = implode( '', (array) wp_scripts()->get_data( 'pattern-builder-admin', 'before' ) );
		wp_deregister_script( 'pattern-builder-admin' );
		set_current_screen( 'front' );

		$this->assertSame( 1, preg_match( '/window\.patternBuilderAdmin = (.*);/s', $printed, $found ), 'The page prints its settings.' );

		return json_decode( $found[1], true );
	}

	/**
	 * The browse screen is told where the Site Editor's Patterns list is exactly where the
	 * plugin is in that list, which is what decides its tabs.
	 */
	public function test_tells_the_browse_screen_whether_the_site_editor_lists_its_patterns() {
		if ( ! file_exists( dirname( __DIR__, 2 ) . '/build/PatternBuilder_Admin.asset.php' ) ) {
			$this->markTestSkipped( 'The admin bundle is not built.' );
		}

		$settings  = $this->printed_settings();
		$available = \TwentyBellows\PatternBuilder\Pattern_Builder_Site_Editor::is_available();

		$this->assertSame(
			$available ? admin_url( 'site-editor.php?p=%2Fpattern' ) : '',
			$settings['siteEditorPatternsUrl']
		);
		$this->assertSame( function_exists( 'wp_register_entity_actions' ) && function_exists( 'wp_update_entity_fields' ), $available );
		$this->assertFalse( $settings['connected'], 'Nobody has connected this user.' );
	}

	/**
	 * Someone with a cloud token is connected, which is what opens the screen on their
	 * collections.
	 */
	public function test_tells_the_browse_screen_who_is_connected() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertFalse( \TwentyBellows\PatternBuilder\Pattern_Builder_Admin::browse_state()['connected'] );

		update_user_meta( get_current_user_id(), \TwentyBellows\PatternBuilder\Pattern_Builder_Cloud::META_TOKEN, 'a-token' );

		$this->assertTrue( \TwentyBellows\PatternBuilder\Pattern_Builder_Admin::browse_state()['connected'] );
		$this->assertSame(
			array( 'siteEditorPatternsUrl', 'connected' ),
			array_keys( \TwentyBellows\PatternBuilder\Pattern_Builder_Admin::browse_state() )
		);
	}

	/**
	 * The editor the same page boots for one pattern has no tabs, and is told nothing
	 * about them.
	 */
	public function test_tells_the_editor_nothing_about_tabs() {
		if ( ! file_exists( dirname( __DIR__, 2 ) . '/build/PatternBuilder_Admin.asset.php' ) ) {
			$this->markTestSkipped( 'The admin bundle is not built.' );
		}

		$settings = $this->printed_settings( array( 'pattern' => 'simple-theme/hero' ) );

		$this->assertSame( 'simple-theme/hero', $settings['pattern'] );
		$this->assertArrayNotHasKey( 'siteEditorPatternsUrl', $settings );
		$this->assertArrayNotHasKey( 'connected', $settings );
	}
}
