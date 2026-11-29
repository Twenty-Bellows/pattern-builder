<?php
/**
 * The Abilities API registrations: what an agent can read from this site and what it can
 * ask this site to store.
 *
 * @package PatternBuilder
 */

use TwentyBellows\PatternBuilder\Pattern_Builder_Abilities;

class Test_Abilities extends WP_UnitTestCase {
	/**
	 * @var Pattern_Builder_Abilities
	 */
	private $abilities;

	/**
	 * A theme.json this class wrote, to be removed again.
	 *
	 * @var string
	 */
	private $theme_json = '';

	/**
	 * A throwaway theme directory, for the tests that write files into one.
	 *
	 * @var string
	 */
	private $theme_dir = '';

	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->abilities = new Pattern_Builder_Abilities();
		remove_action( 'wp_abilities_api_categories_init', array( $this->abilities, 'register_category' ) );
		remove_action( 'wp_abilities_api_init', array( $this->abilities, 'register_abilities' ) );
	}

	public function tear_down() {
		if ( '' !== $this->theme_json && file_exists( $this->theme_json ) ) {
			unlink( $this->theme_json );
			$this->theme_json = '';
		}
		if ( '' !== $this->theme_dir ) {
			remove_filter( 'stylesheet_directory', array( $this, 'theme_dir' ) );
			remove_filter( 'template_directory', array( $this, 'theme_dir' ) );
			foreach ( (array) glob( $this->theme_dir . '/assets/images/*' ) as $file ) {
				unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
			$this->remove_tree( $this->theme_dir . '/patterns' );
			$this->theme_dir = '';
		}
		wp_clean_theme_json_cache();
		parent::tear_down();
	}

	/**
	 * Empty a directory, nested files and all, leaving the directory itself.
	 *
	 * @param string $dir Directory to empty.
	 */
	private function remove_tree( $dir ) {
		foreach ( (array) glob( $dir . '/*' ) as $path ) {
			if ( is_dir( $path ) ) {
				$this->remove_tree( $path );
				rmdir( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rmdir_rmdir
				continue;
			}
			unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}
	}

	/**
	 * The throwaway theme directory, as a filter.
	 *
	 * @return string
	 */
	public function theme_dir() {
		return $this->theme_dir;
	}

	/**
	 * Point the active theme at a directory this test may write into.
	 */
	private function use_a_writable_theme() {
		$this->theme_dir = sys_get_temp_dir() . '/pattern-builder-abilities-theme';

		if ( ! is_dir( $this->theme_dir . '/assets/images' ) ) {
			mkdir( $this->theme_dir . '/assets/images', 0777, true );
		}

		if ( ! is_dir( $this->theme_dir . '/patterns' ) ) {
			mkdir( $this->theme_dir . '/patterns', 0777, true );
		}

		add_filter( 'stylesheet_directory', array( $this, 'theme_dir' ) );
		add_filter( 'template_directory', array( $this, 'theme_dir' ) );
	}

	/**
	 * The guard is the whole compatibility story: on a site without the API the constructor
	 * must do nothing rather than fatal.
	 */
	public function test_constructing_is_safe_without_the_abilities_api() {
		$instance = new Pattern_Builder_Abilities();

		$this->assertInstanceOf( Pattern_Builder_Abilities::class, $instance );
	}

	/**
	 * Skip the rest where core has no Abilities API.
	 */
	private function require_abilities_api() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			$this->markTestSkipped( 'This WordPress has no Abilities API.' );
		}
	}

	/**
	 * Registration happens on core's hooks during the plugin's own boot — core refuses a
	 * `wp_register_ability()` called anywhere else — so this asserts the real path rather
	 * than re-running it.
	 */
	public function test_every_ability_registers() {
		$this->require_abilities_api();

		$expected = array(
			'pattern-builder/get-design-system',
			'pattern-builder/list-block-types',
			'pattern-builder/list-patterns',
			'pattern-builder/get-pattern',
			'pattern-builder/list-pattern-usage',
			'pattern-builder/render-pattern',
			'pattern-builder/get-authoring-guide',
			'pattern-builder/get-validator',
			'pattern-builder/get-editor-scripts',
			'pattern-builder/create-pattern',
			'pattern-builder/update-pattern',
			'pattern-builder/copy-plugin-pattern',
			'pattern-builder/duplicate-pattern',
			'pattern-builder/delete-pattern',
			'pattern-builder/create-pattern-from-page',
			'pattern-builder/get-page-blocks',
			'pattern-builder/add-design-tokens',
			'pattern-builder/set-global-styles',
			'pattern-builder/add-block-style-variation',
			'pattern-builder/set-layout',
			'pattern-builder/find-media',
			'pattern-builder/add-asset',
			'pattern-builder/add-placeholder-image',
			'pattern-builder/list-fonts',
			'pattern-builder/add-font',
			'pattern-builder/list-collections',
			'pattern-builder/get-collection',
			'pattern-builder/search-cloud-patterns',
			'pattern-builder/install-collection',
			'pattern-builder/install-cloud-pattern',
			'pattern-builder/upload-pattern',
			'pattern-builder/create-collection',
		);

		foreach ( $expected as $name ) {
			$this->assertTrue( wp_has_ability( $name ), $name . ' did not register.' );
		}
	}

	/**
	 * Annotations are not documentation: core reads them to decide which HTTP method a call
	 * must arrive on.
	 */
	public function test_annotations_map_to_the_methods_we_intend() {
		$this->require_abilities_api();

		foreach ( array( 'get-design-system', 'list-block-types', 'list-patterns', 'get-pattern', 'list-pattern-usage', 'render-pattern', 'get-page-blocks', 'get-authoring-guide', 'get-validator', 'get-editor-scripts', 'find-media', 'list-fonts' ) as $read ) {
			$meta = wp_get_ability( 'pattern-builder/' . $read )->get_meta();
			$this->assertTrue( $meta['annotations']['readonly'], $read . ' should be readonly (GET).' );
			$this->assertTrue( $meta['show_in_rest'], $read . ' must be reachable over REST.' );
		}

		foreach ( array( 'create-pattern', 'update-pattern', 'copy-plugin-pattern', 'duplicate-pattern', 'add-design-tokens', 'set-global-styles', 'add-block-style-variation', 'set-layout', 'add-asset', 'add-placeholder-image', 'add-font' ) as $write ) {
			$meta = wp_get_ability( 'pattern-builder/' . $write )->get_meta();
			$this->assertFalse( $meta['annotations']['readonly'], $write . ' is not a read.' );
			$this->assertFalse(
				$meta['annotations']['destructive'],
				$write . ' must not be destructive, or core will only accept it over DELETE.'
			);
		}
	}

	public function test_design_system_reports_this_site_s_tokens() {
		$result = $this->abilities->execute_design_system();

		$this->assertArrayHasKey( 'palette', $result );
		$this->assertArrayHasKey( 'spacing', $result );
		$this->assertArrayHasKey( 'fontSizes', $result );
		$this->assertArrayHasKey( 'layout', $result );
		$this->assertNotEmpty( $result['palette'] );
		$slugs = wp_list_pluck( $result['palette'], 'slug' );
		$this->assertContains( 'black', $slugs );
	}

	/**
	 * The pair only works as a pair: an agent sets a style and then reads it back to decide
	 * what its patterns still have to say for themselves.
	 */
	public function test_a_style_set_through_the_ability_is_read_back_by_get_design_system() {
		$path = get_stylesheet_directory() . '/theme.json';
		file_put_contents( $path, wp_json_encode( array( 'version' => 3 ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.

		try {
			$written = $this->abilities->execute_set_global_styles(
				array(
					'styles' => array(
						'elements' => array(
							'button' => array( 'border' => array( 'radius' => '999px' ) ),
						),
					),
				)
			);

			$this->assertNotWPError( $written );
			$this->assertSame( 'theme', $written['destination'] );

			$system = $this->abilities->execute_design_system();
			$this->assertSame( '999px', $system['styles']['elements']['button']['border']['radius'] );
		} finally {
			if ( file_exists( $path ) ) {
				unlink( $path );
			}
			wp_clean_theme_json_cache();
		}
	}

	/**
	 * A pattern inherits the site's global styles, so an agent that cannot read them over-
	 * specifies: it restates the heading font on every heading because it has no way to
	 * know the theme already set one.
	 */
	public function test_design_system_reports_the_styles_a_pattern_inherits() {
		$result = $this->abilities->execute_design_system();

		$this->assertArrayHasKey( 'styles', $result );
		$this->assertIsArray( $result['styles'] );
		$this->assertArrayHasKey( 'elements', $result['styles'] );
	}

	/**
	 * The class travels with a pattern and the definition does not, so which registry a
	 * variation came from decides whether a pattern using it survives the trip.
	 */
	public function test_block_styles_say_which_variations_travel() {
		$result = $this->abilities->execute_design_system();

		$this->assertArrayHasKey( 'blockStyles', $result );
		$this->assertArrayHasKey( 'core/button', $result['blockStyles'] );

		$by_name = array();
		foreach ( $result['blockStyles']['core/button'] as $style ) {
			$by_name[ $style['name'] ] = $style;
		}

		$this->assertArrayHasKey( 'outline', $by_name );
		$this->assertSame( 'is-style-outline', $by_name['outline']['class'] );
		$this->assertSame( 'block', $by_name['outline']['source'] );
		$this->assertTrue( $by_name['outline']['portable'] );
	}

	public function test_a_variation_registered_here_is_marked_as_not_travelling() {
		register_block_style( 'core/button', array( 'name' => 'pbtest-pill', 'label' => 'Pill' ) );

		try {
			$result  = $this->abilities->execute_design_system();
			$by_name = array();
			foreach ( $result['blockStyles']['core/button'] as $style ) {
				$by_name[ $style['name'] ] = $style;
			}

			$this->assertArrayHasKey( 'pbtest-pill', $by_name );
			$this->assertSame( 'site', $by_name['pbtest-pill']['source'] );
			$this->assertFalse( $by_name['pbtest-pill']['portable'] );
		} finally {
			unregister_block_style( 'core/button', 'pbtest-pill' );
		}
	}

	/**
	 * A name and a label say a look exists; only its styles say what it does, and an agent
	 * deciding between reusing `is-style-card` and adding a second card needs the second
	 * thing.
	 */
	public function test_a_partial_defined_variation_carries_its_definition() {
		$this->use_a_writable_theme();

		$added = \TwentyBellows\PatternBuilder\Pattern_Builder_Block_Style_Variations::add(
			array(
				'slug'       => 'agent-inset',
				'title'      => 'Inset',
				'blockTypes' => array( 'core/group' ),
				'styles'     => array( 'border' => array( 'radius' => '12px' ) ),
			)
		);
		$this->assertNotWPError( $added );

		try {
			$result  = $this->abilities->execute_design_system();
			$by_name = array();
			foreach ( $result['blockStyles']['core/group'] as $style ) {
				$by_name[ $style['name'] ] = $style;
			}

			$this->assertArrayHasKey( 'agent-inset', $by_name );
			$this->assertFalse( $by_name['agent-inset']['portable'] );
			$this->assertSame( '12px', $by_name['agent-inset']['styles']['border']['radius'] );
		} finally {
			if ( WP_Block_Styles_Registry::get_instance()->is_registered( 'core/group', 'agent-inset' ) ) {
				unregister_block_style( 'core/group', 'agent-inset' );
			}
			$dir = \TwentyBellows\PatternBuilder\Pattern_Builder_Block_Style_Variations::directory();
			if ( file_exists( $dir . '/agent-inset.json' ) ) {
				unlink( $dir . '/agent-inset.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rmdir_rmdir
			}
		}
	}

	/**
	 * Presets arrive keyed by origin and a later origin wins by slug, which is what the
	 * editor shows — so a slug must appear once, not once per origin that defines it.
	 */
	public function test_a_preset_slug_is_not_repeated_across_origins() {
		$result = $this->abilities->execute_design_system();
		$slugs  = wp_list_pluck( $result['palette'], 'slug' );

		$this->assertSame( count( $slugs ), count( array_unique( $slugs ) ) );
	}

	public function test_block_types_are_the_ones_registered_here() {
		$result = $this->abilities->execute_block_types( array( 'namespace' => 'core' ) );

		$this->assertNotEmpty( $result['blocks'] );

		$names = wp_list_pluck( $result['blocks'], 'name' );
		$this->assertContains( 'core/paragraph', $names );

		foreach ( $names as $name ) {
			$this->assertStringStartsWith( 'core/', $name, 'The namespace filter let something else through.' );
		}
	}

	public function test_a_user_pattern_round_trips() {
		$created = $this->abilities->execute_create_pattern(
			array(
				'title'   => 'Abilities User Pattern',
				'content' => '<!-- wp:paragraph --><p>From an agent.</p><!-- /wp:paragraph -->',
				'source'  => 'user',
			)
		);

		$this->assertArrayHasKey( 'pattern', $created );
		$id = $created['pattern']['id'];

		$fetched = $this->abilities->execute_get_pattern( array( 'id' => (string) $id ) );
		$this->assertSame( 'Abilities User Pattern', $fetched['pattern']['title'] );
		$this->assertStringContainsString( 'From an agent.', $fetched['pattern']['content'] );

		$this->abilities->execute_update_pattern(
			array(
				'id'      => (string) $id,
				'content' => '<!-- wp:paragraph --><p>Replaced.</p><!-- /wp:paragraph -->',
			)
		);

		$again = $this->abilities->execute_get_pattern( array( 'id' => (string) $id ) );
		$this->assertStringContainsString( 'Replaced.', $again['pattern']['content'] );
		$this->assertStringNotContainsString( 'From an agent.', $again['pattern']['content'] );
	}

	/**
	 * A `wp_block` records its description as the excerpt, its categories as terms, its
	 * keywords as a meta and its sync status as a meta whose *absence* means synced.
	 */
	public function test_a_user_pattern_keeps_its_metadata() {
		$created = $this->abilities->execute_create_pattern(
			array(
				'title'       => 'Described User Pattern',
				'description' => 'One card, unsynced.',
				'content'     => '<!-- wp:paragraph --><p>Card.</p><!-- /wp:paragraph -->',
				'source'      => 'user',
				'synced'      => false,
				'categories'  => array( 'featured', 'Text' ),
				'keywords'    => array( 'card', 'testimonial' ),
			)
		);

		$this->assertArrayHasKey( 'pattern', $created );
		$this->assertFalse( $created['pattern']['synced'] );
		$this->assertSame( 'One card, unsynced.', $created['pattern']['description'] );
		$this->assertSame( array( 'featured', 'text' ), $created['pattern']['categories'] );
		$this->assertSame( array( 'card', 'testimonial' ), $created['pattern']['keywords'] );
		$this->assertSame( 'unsynced', get_post_meta( (int) $created['pattern']['id'], 'wp_pattern_sync_status', true ) );
		$updated = $this->abilities->execute_update_pattern(
			array(
				'id'      => (string) $created['pattern']['id'],
				'content' => '<!-- wp:paragraph --><p>Card, revised.</p><!-- /wp:paragraph -->',
			)
		);

		$this->assertFalse( $updated['pattern']['synced'] );
		$this->assertSame( 'One card, unsynced.', $updated['pattern']['description'] );
		$this->assertSame( array( 'featured', 'text' ), $updated['pattern']['categories'] );
		$synced = $this->abilities->execute_update_pattern(
			array(
				'id'      => (string) $created['pattern']['id'],
				'content' => '<!-- wp:paragraph --><p>Card, synced.</p><!-- /wp:paragraph -->',
				'synced'  => true,
			)
		);

		$this->assertTrue( $synced['pattern']['synced'] );
		$this->assertSame( '', get_post_meta( (int) $created['pattern']['id'], 'wp_pattern_sync_status', true ) );
	}

	/**
	 * Both sources answer the same question the same way: a pattern is unsynced unless
	 * asked for as synced.
	 */
	public function test_a_user_pattern_is_unsynced_unless_asked() {
		$created = $this->abilities->execute_create_pattern(
			array(
				'title'   => 'Default Sync User Pattern',
				'content' => '<!-- wp:paragraph --><p>Plain.</p><!-- /wp:paragraph -->',
				'source'  => 'user',
			)
		);

		$this->assertFalse( $created['pattern']['synced'] );
	}

	/**
	 * The failures PHP can see are refused before anything is written, each by name.
	 */
	public function test_markup_php_can_see_is_wrong_is_refused_by_name() {
		$this->use_a_writable_theme();

		$cases = array(
			'malformed attribute JSON' => array(
				'<!-- wp:heading {"level":2,"metadata":{"name":"headline","bindings":{"__default":{"source":"core/pattern-overrides"}} --><h2 class="wp-block-heading">Lost a brace</h2><!-- /wp:heading -->',
				'not valid JSON',
			),
			'heading contradicts its level' => array(
				'<!-- wp:heading {"level":2} --><h3 class="wp-block-heading">Wrong tag</h3><!-- /wp:heading -->',
				'level 2',
			),
			'list contradicts ordered' => array(
				'<!-- wp:list {"ordered":true} --><ul class="wp-block-list"><!-- wp:list-item --><li>One</li><!-- /wp:list-item --></ul><!-- /wp:list -->',
				'marked ordered',
			),
			'unregistered block' => array(
				'<!-- wp:acme/carousel --><div>Nope</div><!-- /wp:acme/carousel -->',
				'acme/carousel',
			),
			'reference to nothing' => array(
				'<!-- wp:pattern {"slug":"' . get_stylesheet() . '/never-written"} /-->',
				get_stylesheet() . '/never-written',
			),
			'reference to itself' => array(
				'<!-- wp:pattern {"slug":"' . get_stylesheet() . '/agent-loop"} /-->',
				'references itself',
			),
			'slot without a name' => array(
				'<!-- wp:paragraph {"metadata":{"bindings":{"__default":{"source":"core/pattern-overrides"}}}} --><p>Nameless</p><!-- /wp:paragraph -->',
				'no metadata.name',
			),
			'slot on a block core cannot bind' => array(
				'<!-- wp:group {"metadata":{"name":"band","bindings":{"__default":{"source":"core/pattern-overrides"}}},"layout":{"type":"constrained"}} --><div class="wp-block-group"></div><!-- /wp:group -->',
				'cannot take a Pattern Overrides slot',
			),
		);

		foreach ( $cases as $label => $case ) {
			$result = $this->abilities->execute_create_pattern(
				array(
					'title'   => 'Agent Loop',
					'name'    => 'agent-loop',
					'content' => $case[0],
					'source'  => 'theme',
				)
			);

			$this->assertWPError( $result, $label . ' should have been refused.' );
			$this->assertSame( 'pb_markup_refused', $result->get_error_code(), $label );
			$this->assertStringContainsString( $case[1], $result->get_error_message(), $label );
			$this->assertNotEmpty( $result->get_error_data()['problems'], $label );
		}

		$this->assertFileDoesNotExist( get_stylesheet_directory() . '/patterns/agent-loop.php' );
	}

	/**
	 * The one check that needs the other half: a page pattern's content keys have to name
	 * slots the design pattern declares.
	 */
	public function test_a_content_key_naming_no_slot_is_refused_and_the_slots_are_named() {
		$this->use_a_writable_theme();

		$element = $this->abilities->execute_create_pattern(
			array(
				'title'   => 'Agent FAQ Entry',
				'name'    => 'agent-faq-entry',
				'synced'  => true,
				'content' => '<!-- wp:group {"layout":{"type":"constrained"}} --><div class="wp-block-group"><!-- wp:heading {"level":3,"metadata":{"name":"question","bindings":{"__default":{"source":"core/pattern-overrides"}}}} --><h3 class="wp-block-heading">A question</h3><!-- /wp:heading --><!-- wp:paragraph {"metadata":{"name":"answer","bindings":{"__default":{"source":"core/pattern-overrides"}}}} --><p>An answer.</p><!-- /wp:paragraph --></div><!-- /wp:group -->',
				'source'  => 'theme',
			)
		);
		$this->assertArrayHasKey( 'pattern', $element );

		$typo = $this->abilities->execute_create_pattern(
			array(
				'title'   => 'Agent FAQ Page',
				'name'    => 'agent-faq-page',
				'content' => '<!-- wp:pattern {"slug":"' . get_stylesheet() . '/agent-faq-entry","content":{"quesiton":{"content":"Can I?"},"answer":{"content":"Yes."}}} /-->',
				'source'  => 'theme',
			)
		);

		$this->assertWPError( $typo );
		$this->assertStringContainsString( 'quesiton', $typo->get_error_message() );
		$this->assertStringContainsString( 'question, answer', $typo->get_error_message() );
		$page = $this->abilities->execute_create_pattern(
			array(
				'title'   => 'Agent FAQ Page',
				'name'    => 'agent-faq-page',
				'content' => '<!-- wp:pattern {"slug":"' . get_stylesheet() . '/agent-faq-entry","content":{"question":{"content":"Can I?"},"answer":{"content":"Yes."}}} /-->',
				'source'  => 'theme',
			)
		);

		$this->assertArrayHasKey( 'pattern', $page );
		$this->assertFileExists( get_stylesheet_directory() . '/patterns/agent-faq-page.php' );
	}

	/**
	 * Content for a pattern that declares no slots would be ignored whole.
	 */
	public function test_content_for_a_pattern_with_no_slots_is_refused() {
		$this->use_a_writable_theme();

		$this->abilities->execute_create_pattern(
			array(
				'title'   => 'Agent Plain Section',
				'name'    => 'agent-plain-section',
				'content' => '<!-- wp:paragraph --><p>Nothing to fill.</p><!-- /wp:paragraph -->',
				'source'  => 'theme',
			)
		);

		$result = $this->abilities->execute_create_pattern(
			array(
				'title'   => 'Agent Plain Page',
				'name'    => 'agent-plain-page',
				'content' => '<!-- wp:pattern {"slug":"' . get_stylesheet() . '/agent-plain-section","content":{"body":{"content":"Filled?"}}} /-->',
				'source'  => 'theme',
			)
		);

		$this->assertWPError( $result );
		$this->assertStringContainsString( 'declares no Pattern Overrides slots', $result->get_error_message() );
	}

	/**
	 * An update is held to the same checks, and a user pattern too.
	 */
	public function test_an_update_is_refused_for_the_same_reasons() {
		$created = $this->abilities->execute_create_pattern(
			array(
				'title'   => 'Agent Updated User Pattern',
				'content' => '<!-- wp:paragraph --><p>Fine.</p><!-- /wp:paragraph -->',
				'source'  => 'user',
			)
		);

		$result = $this->abilities->execute_update_pattern(
			array(
				'id'      => (string) $created['pattern']['id'],
				'content' => '<!-- wp:paragraph {"fontSize":"large" --><p>Broken.</p><!-- /wp:paragraph -->',
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'pb_markup_refused', $result->get_error_code() );

		$still = $this->abilities->execute_get_pattern( array( 'id' => (string) $created['pattern']['id'] ) );
		$this->assertStringContainsString( 'Fine.', $still['pattern']['content'] );
	}

	/**
	 * Naming blocks returns their supports, which is the half no validator checks.
	 */
	public function test_naming_blocks_returns_their_supports() {
		$listed = $this->abilities->execute_block_types( array( 'blocks' => array( 'core/image', 'core/group' ) ) );

		$this->assertCount( 2, $listed['blocks'] );

		$by_name = wp_list_pluck( $listed['blocks'], 'supports', 'name' );
		$this->assertArrayHasKey( 'core/image', $by_name );
		$this->assertArrayHasKey( 'core/group', $by_name );
		$this->assertArrayHasKey( 'shadow', $by_name['core/image'] );
		$this->assertTrue( ( $by_name['core/group']['color']['gradients'] ) );
	}

	/**
	 * A browse stays a catalogue: supports is the larger half of a definition.
	 */
	public function test_a_browse_omits_supports_unless_asked() {
		$browsed = $this->abilities->execute_block_types( array( 'namespace' => 'core' ) );
		$this->assertNotEmpty( $browsed['blocks'] );
		foreach ( $browsed['blocks'] as $block ) {
			$this->assertArrayNotHasKey( 'supports', $block );
		}

		$asked = $this->abilities->execute_block_types( array( 'namespace' => 'core', 'supports' => true ) );
		$this->assertArrayHasKey( 'supports', $asked['blocks'][0] );
	}

	/**
	 * A block this site does not have is named, not silently absent.
	 */
	public function test_an_unregistered_block_is_reported() {
		$listed = $this->abilities->execute_block_types(
			array( 'blocks' => array( 'core/paragraph', 'core/imgae', 'acme/nope' ) )
		);

		$this->assertCount( 1, $listed['blocks'] );
		$this->assertSame( 'core/paragraph', $listed['blocks'][0]['name'] );
		$this->assertSame( array( 'core/imgae', 'acme/nope' ), $listed['unknown'] );
	}

	/**
	 * Nothing unknown means no key at all, rather than an empty one to check.
	 */
	public function test_no_unknown_key_when_every_name_resolves() {
		$listed = $this->abilities->execute_block_types( array( 'blocks' => array( 'core/paragraph' ) ) );
		$this->assertArrayNotHasKey( 'unknown', $listed );
	}

	/**
	 * A page pattern needs its placement headers, and they only live in the file.
	 */
	public function test_create_writes_the_placement_headers() {
		$this->use_a_writable_theme();

		$created = $this->abilities->execute_create_pattern(
			array(
				'title'         => 'Agent Page Starter',
				'name'          => 'agent-page-starter',
				'content'       => '<!-- wp:paragraph --><p>A page opens here.</p><!-- /wp:paragraph -->',
				'source'        => 'theme',
				'blockTypes'    => array( 'core/post-content' ),
				'postTypes'     => array( 'page' ),
				'viewportWidth' => 1400,
			)
		);

		$this->assertArrayHasKey( 'pattern', $created );

		$file = get_stylesheet_directory() . '/patterns/agent-page-starter.php';
		$this->assertFileExists( $file );

		$header = file_get_contents( $file );
		$this->assertStringContainsString( 'Block Types: core/post-content', $header );
		$this->assertStringContainsString( 'Post Types: page', $header );
		$this->assertStringContainsString( 'Viewport Width: 1400', $header );
	}

	/**
	 * WordPress registers a theme pattern under whatever its `Slug:` header says, and every
	 * `core/pattern` reference is written against the documented `{theme}/{slug}`.
	 */
	public function test_a_bare_name_is_namespaced_with_the_theme() {
		$this->use_a_writable_theme();

		$created = $this->abilities->execute_create_pattern(
			array(
				'title'   => 'Agent Bare Name',
				'name'    => 'agent-bare-name',
				'content' => '<!-- wp:paragraph --><p>Named without a namespace.</p><!-- /wp:paragraph -->',
				'source'  => 'theme',
			)
		);

		$this->assertSame( get_stylesheet() . '/agent-bare-name', $created['pattern']['name'] );
		$file = get_stylesheet_directory() . '/patterns/agent-bare-name.php';
		$this->assertFileExists( $file );
		$this->assertStringContainsString(
			'Slug: ' . get_stylesheet() . '/agent-bare-name',
			file_get_contents( $file ) // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test assertion.
		);
	}

	/**
	 * A name that already carries a namespace is left exactly as it is: the theme's own,
	 * and a cloud pattern's permanent `{handle}/{collection}/{slug}`, which nothing may
	 * rewrite.
	 */
	public function test_a_namespaced_name_is_left_alone() {
		$this->use_a_writable_theme();

		$created = $this->abilities->execute_create_pattern(
			array(
				'title'   => 'Agent Kept Name',
				'name'    => 'studio-a/heroes/agent-kept-name',
				'content' => '<!-- wp:paragraph --><p>From somebody else.</p><!-- /wp:paragraph -->',
				'source'  => 'theme',
			)
		);

		$this->assertSame( 'studio-a/heroes/agent-kept-name', $created['pattern']['name'] );
	}

	/**
	 * An agent that created a pattern by its bare slug asks for it the same way, so the
	 * lookup answers the namespaced form rather than a 404 whose reason nothing on the wire
	 * explains.
	 */
	public function test_a_pattern_created_bare_is_found_either_way() {
		$this->use_a_writable_theme();

		$this->abilities->execute_create_pattern(
			array(
				'title'   => 'Agent Findable',
				'name'    => 'agent-findable',
				'content' => '<!-- wp:paragraph --><p>Findable.</p><!-- /wp:paragraph -->',
				'source'  => 'theme',
			)
		);

		foreach ( array( 'agent-findable', get_stylesheet() . '/agent-findable' ) as $id ) {
			$found = $this->abilities->execute_get_pattern( array( 'id' => $id ) );

			$this->assertArrayHasKey( 'pattern', $found, 'Looking up by "' . $id . '" found nothing.' );
			$this->assertSame( get_stylesheet() . '/agent-findable', $found['pattern']['name'] );
		}
	}

	/**
	 * A template pattern keeps itself out of the inserter.
	 */
	public function test_create_can_keep_a_pattern_out_of_the_inserter() {
		$this->use_a_writable_theme();

		$this->abilities->execute_create_pattern(
			array(
				'title'         => 'Agent Template',
				'name'          => 'agent-template',
				'content'       => '<!-- wp:paragraph --><p>Template body.</p><!-- /wp:paragraph -->',
				'source'        => 'theme',
				'templateTypes' => array( 'front-page' ),
				'inserter'      => false,
			)
		);

		$header = file_get_contents( get_stylesheet_directory() . '/patterns/agent-template.php' );
		$this->assertStringContainsString( 'Template Types: front-page', $header );
		$this->assertStringContainsString( 'Inserter: no', $header );
	}

	/**
	 * An update that does not mention a header must not be what removes it.
	 */
	public function test_update_preserves_headers_it_was_not_given() {
		$this->use_a_writable_theme();

		$this->abilities->execute_create_pattern(
			array(
				'title'         => 'Agent Kept Headers',
				'name'          => 'agent-kept-headers',
				'content'       => '<!-- wp:paragraph --><p>First.</p><!-- /wp:paragraph -->',
				'source'        => 'theme',
				'blockTypes'    => array( 'core/post-content' ),
				'postTypes'     => array( 'page' ),
				'viewportWidth' => 1400,
			)
		);

		$this->abilities->execute_update_pattern(
			array(
				'id'      => 'agent-kept-headers',
				'content' => '<!-- wp:paragraph --><p>Second.</p><!-- /wp:paragraph -->',
			)
		);

		$header = file_get_contents( get_stylesheet_directory() . '/patterns/agent-kept-headers.php' );
		$this->assertStringContainsString( 'Second.', $header );
		$this->assertStringContainsString( 'Block Types: core/post-content', $header );
		$this->assertStringContainsString( 'Post Types: page', $header );
		$this->assertStringContainsString( 'Viewport Width: 1400', $header );
	}

	/**
	 * Attribution and the cloud reference are written by installs and uploads, never by an
	 * edit, so an agent's update must not be what drops them.
	 */
	public function test_update_keeps_the_origin_and_the_cloud_reference() {
		$this->use_a_writable_theme();

		$this->abilities->execute_create_pattern(
			array(
				'title'   => 'Agent Kept Cloud',
				'name'    => 'agent-kept-cloud',
				'content' => '<!-- wp:paragraph --><p>First.</p><!-- /wp:paragraph -->',
				'source'  => 'theme',
			)
		);

		$file = get_stylesheet_directory() . '/patterns/agent-kept-cloud.php';
		file_put_contents( $file, preg_replace( '/\n \*\//', "\n * Origin: studio-b/heroes/hero\n * Cloud: studio-a/personal/agent-kept-cloud\n */", file_get_contents( $file ), 1 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		$this->abilities->execute_update_pattern(
			array(
				'id'      => 'agent-kept-cloud',
				'content' => '<!-- wp:paragraph --><p>Second.</p><!-- /wp:paragraph -->',
			)
		);

		$header = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertStringContainsString( 'Second.', $header );
		$this->assertStringContainsString( 'Origin: studio-b/heroes/hero', $header );
		$this->assertStringContainsString( 'Cloud: studio-a/personal/agent-kept-cloud', $header );
	}

	/**
	 * A listing is a catalogue, not a payload: an agent choosing between patterns should
	 * not have to receive every one's markup to do it.
	 */
	public function test_listing_omits_markup() {
		$this->abilities->execute_create_pattern(
			array(
				'title'   => 'Listed Pattern',
				'content' => '<!-- wp:paragraph --><p>Body copy.</p><!-- /wp:paragraph -->',
				'source'  => 'user',
			)
		);

		$listed = $this->abilities->execute_list_patterns( array( 'source' => 'user' ) );

		$this->assertNotEmpty( $listed['patterns'] );
		foreach ( $listed['patterns'] as $pattern ) {
			$this->assertArrayNotHasKey( 'content', $pattern );
		}
	}

	/**
	 * An agent can see the patterns a plugin registers, read one, and render one — all three
	 * go through the same lookup — but is told plainly that it cannot write one.
	 */
	public function test_an_agent_sees_the_patterns_a_plugin_registers() {
		register_block_pattern(
			'acme/agent-visible',
			array(
				'title'      => 'Acme Agent Visible',
				'content'    => '<!-- wp:paragraph --><p>From a plugin.</p><!-- /wp:paragraph -->',
				'categories' => array( 'banner' ),
			)
		);

		$names = static function ( $listed ) {
			return wp_list_pluck( $listed['patterns'], 'name' );
		};

		$this->assertContains( 'acme/agent-visible', $names( $this->abilities->execute_list_patterns( array( 'source' => 'plugin' ) ) ) );
		$this->assertContains( 'acme/agent-visible', $names( $this->abilities->execute_list_patterns() ), 'the default listing is every source' );
		$this->assertNotContains( 'acme/agent-visible', $names( $this->abilities->execute_list_patterns( array( 'source' => 'theme' ) ) ) );
		$this->assertNotContains( 'acme/agent-visible', $names( $this->abilities->execute_list_patterns( array( 'source' => 'user' ) ) ) );

		$read = $this->abilities->execute_get_pattern( array( 'id' => 'acme/agent-visible' ) );
		$this->assertSame( 'plugin', $read['pattern']['source'] );
		$this->assertStringContainsString( 'From a plugin.', $read['pattern']['content'] );

		$refused = $this->abilities->execute_update_pattern(
			array(
				'id'      => 'acme/agent-visible',
				'content' => '<!-- wp:paragraph --><p>Mine now.</p><!-- /wp:paragraph -->',
			)
		);

		$this->assertWPError( $refused );
		$this->assertSame( 'pb_pattern_is_read_only', $refused->get_error_code() );

		unregister_block_pattern( 'acme/agent-visible' );
	}

	/**
	 * Copying is the one way a plugin pattern becomes a pattern an agent can write, and it
	 * brings the sections the pattern places with it rather than leaving them behind.
	 */
	public function test_an_agent_can_copy_a_plugin_pattern_with_what_it_places() {
		// The copy writes pattern files, so it writes them somewhere this test owns.
		$this->use_a_writable_theme();

		register_block_pattern(
			'acme/agent-hero',
			array(
				'title'   => 'Acme Agent Hero',
				'content' => '<!-- wp:paragraph --><p>Hero.</p><!-- /wp:paragraph -->',
			)
		);
		register_block_pattern(
			'acme/agent-page',
			array(
				'title'   => 'Acme Agent Page',
				'content' => '<!-- wp:pattern {"slug":"acme/agent-hero"} /-->',
			)
		);

		$copied = $this->abilities->execute_copy_plugin_pattern( array( 'name' => 'acme/agent-page' ) );

		$this->assertNotWPError( $copied );
		$this->assertTrue( $copied['created'] );
		$this->assertSame( array(), $copied['unresolved'] );
		// Leaves first, so nothing is written pointing at a pattern that is not there yet.
		$this->assertCount( 2, $copied['copied'] );
		$this->assertStringEndsWith( '/agent-hero', $copied['copied'][0] );
		$this->assertStringEndsWith( '/agent-page', $copied['copied'][1] );
		$this->assertSame( 'theme', $copied['pattern']['source'] );
		$this->assertSame( 'plugin:acme/agent-page', $copied['pattern']['origin'] );

		// The copy places this site's own section, not the plugin's.
		$read = $this->abilities->execute_get_pattern( array( 'id' => $copied['pattern']['name'] ) );
		$this->assertStringContainsString( $copied['copied'][0], $read['pattern']['content'] );
		$this->assertStringNotContainsString( 'acme/agent-hero', $read['pattern']['content'] );

		// Asking again answers with the copy already there rather than making a second.
		$again = $this->abilities->execute_copy_plugin_pattern( array( 'name' => 'acme/agent-page' ) );
		$this->assertFalse( $again['created'] );
		$this->assertSame( array(), $again['copied'] );
		$this->assertSame( $copied['pattern']['name'], $again['pattern']['name'] );

		$missing = $this->abilities->execute_copy_plugin_pattern( array( 'name' => 'acme/nothing' ) );
		$this->assertWPError( $missing );
		$this->assertSame( 'pb_plugin_pattern_not_found', $missing->get_error_code() );

		unregister_block_pattern( 'acme/agent-page' );
		unregister_block_pattern( 'acme/agent-hero' );
	}

	/**
	 * Rendering hands back somewhere to look, not just markup.
	 */
	public function test_rendering_offers_somewhere_to_look() {
		$created = $this->abilities->execute_create_pattern(
			array(
				'title'   => 'Previewable Pattern',
				'content' => '<!-- wp:paragraph --><p>Look at me.</p><!-- /wp:paragraph -->',
				'source'  => 'user',
			)
		);

		$rendered = $this->abilities->execute_render_pattern( array( 'id' => (string) $created['pattern']['id'] ) );

		$this->assertArrayHasKey( 'preview', $rendered );
		$this->assertArrayHasKey( 'standalone', $rendered['preview'] );
		$this->assertArrayHasKey( 'page', $rendered['preview'] );
		$this->assertStringContainsString( 'context=standalone', $rendered['preview']['standalone'] );
		$this->assertStringContainsString( 'context=page', $rendered['preview']['page'] );
	}

	/**
	 * The two worlds a portable pattern has to survive are one call away: the preview route
	 * wears a bundled theme for one request, and the answer carries a URL for each so
	 * nothing has to be composed from a guide.
	 */
	public function test_rendering_offers_the_two_lab_themes() {
		$created = $this->abilities->execute_create_pattern(
			array(
				'title'   => 'Two Worlds Pattern',
				'content' => '<!-- wp:paragraph --><p>Portable?</p><!-- /wp:paragraph -->',
				'source'  => 'user',
			)
		);

		$rendered = $this->abilities->execute_render_pattern( array( 'id' => (string) $created['pattern']['id'] ) );

		$this->assertArrayHasKey( 'themes', $rendered['preview'] );
		$this->assertArrayHasKey( 'blank-theme', $rendered['preview']['themes'] );
		$this->assertArrayHasKey( 'opinionated-theme', $rendered['preview']['themes'] );
		$this->assertStringContainsString( 'theme=blank-theme', $rendered['preview']['themes']['blank-theme'] );
		$this->assertStringContainsString( 'context=page', $rendered['preview']['themes']['opinionated-theme'] );
	}

	/**
	 * The inserter files a pattern under a registered category or under Uncategorized, so
	 * the listing says which categories exist, a summary says what kind of pattern each is,
	 * and a write says when its category will not show.
	 */
	public function test_listing_reports_registered_categories_and_the_placement_headers() {
		$this->use_a_writable_theme();

		$created = $this->abilities->execute_create_pattern(
			array(
				'title'      => 'Agent Categorised Starter',
				'name'       => 'agent-categorised-starter',
				'content'    => '<!-- wp:paragraph --><p>Start here.</p><!-- /wp:paragraph -->',
				'source'     => 'theme',
				'categories' => array( 'featured', 'agent-invented' ),
				'blockTypes' => array( 'core/post-content' ),
				'postTypes'  => array( 'page' ),
			)
		);

		$this->assertArrayHasKey( 'pattern', $created );
		$this->assertSame( array( 'agent-invented' ), $created['unregisteredCategories'] );
		$this->assertStringContainsString( 'Uncategorized', $created['note'] );

		$listed = $this->abilities->execute_list_patterns( array( 'source' => 'theme' ) );

		$this->assertContains( 'featured', wp_list_pluck( $listed['categories'], 'name' ) );
		$this->assertNotContains( 'agent-invented', wp_list_pluck( $listed['categories'], 'name' ) );

		$mine = null;
		foreach ( $listed['patterns'] as $pattern ) {
			if ( get_stylesheet() . '/agent-categorised-starter' === $pattern['name'] ) {
				$mine = $pattern;
			}
		}
		$this->assertNotNull( $mine );
		$this->assertSame( array( 'core/post-content' ), $mine['blockTypes'] );
		$this->assertSame( array( 'page' ), $mine['postTypes'] );
		$this->assertTrue( $mine['inserter'] );
		$this->assertArrayNotHasKey( 'origin', $mine );
		$plain = $this->abilities->execute_create_pattern(
			array(
				'title'      => 'Agent Plainly Categorised',
				'name'       => 'agent-plainly-categorised',
				'content'    => '<!-- wp:paragraph --><p>Filed.</p><!-- /wp:paragraph -->',
				'source'     => 'theme',
				'categories' => array( 'featured' ),
			)
		);
		$this->assertArrayNotHasKey( 'unregisteredCategories', $plain );
		$this->assertArrayNotHasKey( 'note', $plain );
	}

	/**
	 * Rendering says which tokens this site is missing, before an upload can be.
	 */
	public function test_rendering_reports_tokens_this_site_does_not_define() {
		$created = $this->abilities->execute_create_pattern(
			array(
				'title'   => 'Token Probe',
				'content' => '<!-- wp:paragraph {"backgroundColor":"nothing-defines-this"} --><p class="has-nothing-defines-this-background-color has-background">Copy.</p><!-- /wp:paragraph -->',
				'source'  => 'user',
			)
		);

		$rendered = $this->abilities->execute_render_pattern( array( 'id' => (string) $created['pattern']['id'] ) );

		$this->assertArrayHasKey( 'tokens', $rendered );

		$undefined = wp_list_pluck( $rendered['tokens']['undefined'], 'slug' );
		$this->assertContains( 'nothing-defines-this', $undefined );
		$this->assertArrayHasKey( 'note', $rendered['tokens'] );
	}

	/**
	 * And says nothing when every reference resolves.
	 */
	public function test_rendering_reports_no_undefined_tokens_for_a_clean_pattern() {
		$created = $this->abilities->execute_create_pattern(
			array(
				'title'   => 'Clean Token Pattern',
				'content' => '<!-- wp:paragraph --><p>No presets at all.</p><!-- /wp:paragraph -->',
				'source'  => 'user',
			)
		);

		$rendered = $this->abilities->execute_render_pattern( array( 'id' => (string) $created['pattern']['id'] ) );

		$this->assertSame( array(), $rendered['tokens']['undefined'] );
		$this->assertArrayNotHasKey( 'note', $rendered['tokens'] );
	}

	public function test_rendering_resolves_blocks() {
		$created = $this->abilities->execute_create_pattern(
			array(
				'title'   => 'Rendered Pattern',
				'content' => '<!-- wp:paragraph --><p>Rendered body.</p><!-- /wp:paragraph -->',
				'source'  => 'user',
			)
		);

		$rendered = $this->abilities->execute_render_pattern( array( 'id' => (string) $created['pattern']['id'] ) );

		$this->assertStringContainsString( 'Rendered body.', $rendered['html'] );
		$this->assertStringNotContainsString( '<!-- wp:paragraph -->', $rendered['html'] );
	}

	/**
	 * The abilities hand over what is true about this site and somewhere to put a result;
	 * this one hands over the knowledge, so that an agent whose harness has no notion of a
	 * "skill" can still be told how to do the job.
	 */
	public function test_the_authoring_guide_indexes_itself() {
		$index = $this->abilities->execute_authoring_guide();

		$this->assertArrayHasKey( 'guides', $index );
		$names = wp_list_pluck( $index['guides'], 'name' );

		foreach ( array( 'authoring', 'pattern-kinds', 'block-vocabulary', 'block-markup', 'composition', 'design-content-split', 'assets', 'templates', 'keeping-current', 'abilities', 'reproduction', 'reading-a-source', 'verifying' ) as $expected ) {
			$this->assertContains( $expected, $names, $expected . ' is missing from the index.' );
		}

		foreach ( $index['guides'] as $guide ) {
			$this->assertNotEmpty( $guide['title'], $guide['name'] . ' has no title.' );
			$this->assertGreaterThan( 100, $guide['words'], $guide['name'] . ' looks empty.' );
		}
	}

	/**
	 * What an agent is *told* about CSS has to match what the site accepts.
	 */
	public function test_no_guide_still_tells_an_agent_a_variations_css_is_refused() {
		foreach ( array( 'design-system', 'reproduction' ) as $name ) {
			$this->assertStringContainsString(
				'`css`',
				$this->abilities->execute_authoring_guide( array( 'guide' => $name ) )['content'],
				'The ' . $name . ' guide no longer tells an agent a block style variation may carry CSS.'
			);
		}
		$stale = array(
			'cannot travel with a pattern',
			'Neither accepts raw CSS',
			'Both refuse raw CSS',
		);

		$names = wp_list_pluck( $this->abilities->execute_authoring_guide()['guides'], 'name' );

		foreach ( $names as $name ) {
			$content = $this->abilities->execute_authoring_guide( array( 'guide' => $name ) )['content'];

			foreach ( $stale as $claim ) {
				$this->assertStringNotContainsString(
					$claim,
					$content,
					'The ' . $name . ' guide still tells an agent "' . $claim . '", which stopped being true when block style variations began carrying CSS.'
				);
			}
		}
	}

	/**
	 * A guide the index cannot serve is worse than one that does not exist: the skill tells
	 * the reader to go and read it, and over the wire there is nothing there.
	 */
	public function test_every_guide_the_index_points_at_can_be_served() {
		$names = wp_list_pluck( $this->abilities->execute_authoring_guide()['guides'], 'name' );
		foreach ( array( 'authoring', 'reproduction' ) as $skill ) {
			$content = $this->abilities->execute_authoring_guide( array( 'guide' => $skill ) )['content'];

			$this->assertGreaterThan(
				0,
				preg_match_all( '#references/([a-z-]+)\.md#', $content, $matches ),
				'The ' . $skill . ' guide names no other guides, which cannot be right.'
			);

			foreach ( array_unique( $matches[1] ) as $referenced ) {
				$this->assertContains(
					$referenced,
					$names,
					'The ' . $skill . ' guide points at references/' . $referenced . '.md, which get-authoring-guide cannot serve. Add it to guide_files().'
				);
			}
		}
	}

	/**
	 * Two of the documents are whole skills and the other thirteen are their references,
	 * which a flat index gives no sign of.
	 */
	public function test_the_index_says_where_to_start() {
		$index = $this->abilities->execute_authoring_guide();

		$this->assertArrayHasKey( 'start', $index );
		$this->assertCount( 2, $index['start'] );

		$names = wp_list_pluck( $index['guides'], 'name' );
		foreach ( $index['start'] as $entry ) {
			$this->assertContains( $entry['guide'], $names, $entry['guide'] . ' is offered as a starting point but cannot be served.' );
			$this->assertNotEmpty( $entry['when'], $entry['guide'] . ' says nothing about when to read it.' );
		}

		$this->assertSame( array( 'authoring', 'reproduction' ), wp_list_pluck( $index['start'], 'guide' ) );
	}

	/**
	 * And every other document has to say which of the two it belongs to, or the index is
	 * still a flat list.
	 */
	public function test_every_guide_names_its_skill() {
		$index = $this->abilities->execute_authoring_guide();

		$skills = array();
		foreach ( $index['guides'] as $guide ) {
			$this->assertNotEmpty( $guide['skill'], $guide['name'] . ' belongs to no skill.' );
			$skills[ $guide['name'] ] = $guide['skill'];
		}

		$this->assertSame( 'pattern-author', $skills['authoring'] );
		$this->assertSame( 'pattern-author', $skills['block-markup'] );
		$this->assertSame( 'design-reproduction', $skills['reproduction'] );
		$this->assertSame( 'design-reproduction', $skills['reading-a-source'] );
		$this->assertSame( 'design-reproduction', $skills['verifying'] );
	}

	/**
	 * A flat list of documents is not something anything can install. Every one of these
	 * guides names the others by relative path, so a copy has to reproduce the layout or
	 * each of those links points at nothing — and the index is where the layout is said.
	 */
	public function test_every_guide_says_where_it_sits_in_its_skill() {
		$index   = $this->abilities->execute_authoring_guide();
		$entries = array();

		foreach ( $index['guides'] as $guide ) {
			$this->assertNotEmpty( $guide['path'], $guide['name'] . ' says nothing about where it belongs.' );
			$this->assertFileExists(
				plugin_dir_path( PATTERN_BUILDER_FILE ) . 'guides/' . $guide['skill'] . '/' . $guide['path'],
				$guide['name'] . ' reports a path that is not where the file is.'
			);

			if ( 'SKILL.md' === $guide['path'] ) {
				$entries[] = $guide['skill'];
			}
		}

		$this->assertSame(
			array( 'pattern-author', 'design-reproduction' ),
			$entries,
			'Each skill is entered through exactly one SKILL.md.'
		);
	}

	/**
	 * The checksum is what makes a copy checkable, so it has to be over the text this site
	 * serves rather than over the file as it shipped — and the index has to agree with the
	 * guide itself, or an agent comparing the cheap one is comparing the wrong thing.
	 */
	public function test_a_guides_checksum_is_of_the_text_it_serves() {
		$rows  = array_column( $this->abilities->execute_authoring_guide()['guides'], null, 'name' );
		$guide = $this->abilities->execute_authoring_guide( array( 'guide' => 'block-markup' ) );

		$this->assertSame( hash( 'sha256', $guide['content'] ), $guide['checksum'] );
		$this->assertSame(
			$rows['block-markup']['checksum'],
			$guide['checksum'],
			'The index and the guide disagree about the same text.'
		);
	}

	/**
	 * Fourteen documents are two skills, and a skill is the unit that gets installed. So an
	 * agent holding a copy compares one checksum rather than fourteen, and that one answer
	 * has to cover the scripts the prose tells it to run as well as the prose.
	 */
	public function test_the_index_says_what_each_skill_is_made_of() {
		$index = $this->abilities->execute_authoring_guide();

		$this->assertArrayHasKey( 'skills', $index );
		$skills = array_column( $index['skills'], null, 'name' );
		$this->assertSame( array( 'pattern-author', 'design-reproduction' ), array_keys( $skills ) );

		foreach ( $skills as $name => $skill ) {
			$this->assertSame( 'SKILL.md', $skill['entry'] );
			$this->assertNotEmpty( $skill['title'], $name . ' has no title.' );
			$this->assertGreaterThan( 1, $skill['files'], $name . ' is a single file, which cannot be right.' );
			$this->assertGreaterThan( 0, $skill['bytes'] );
			$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $skill['checksum'] );
		}

		$this->assertSame(
			14,
			$skills['pattern-author']['files'],
			"The pattern-author skill's two scripts travel with its twelve documents."
		);
		$this->assertSame( 3, $skills['design-reproduction']['files'] );
	}

	/**
	 * The filter is how a theme adds its house rules, which makes it the thing a version
	 * read off the plugin could never see: a copy made before the theme amended a guide has
	 * to read as out of date, and only a checksum over the served text says so.
	 */
	public function test_a_theme_amending_a_guide_moves_its_skills_checksum() {
		$before = $this->skill_checksum_for( 'pattern-author' );

		add_filter( 'pattern_builder_authoring_guides', array( $this, 'amend_a_guide' ) );
		$amended = $this->skill_checksum_for( 'pattern-author' );
		remove_filter( 'pattern_builder_authoring_guides', array( $this, 'amend_a_guide' ) );

		$this->assertNotSame( $before, $amended, 'A theme amended a guide and the skill reports the same checksum.' );
		$this->assertSame( $before, $this->skill_checksum_for( 'pattern-author' ), 'The checksum did not come back when the amendment went.' );
	}

	/**
	 * The description in a skill's front matter is the sentence a harness matches a task
	 * against — the thing that decides whether the skill is reached for at all. Serving the
	 * prose and dropping it left an installed copy strictly worse at triggering than the
	 * one in this repository, so it travels as a field of its own.
	 */
	public function test_each_skill_carries_the_description_that_makes_it_trigger() {
		$skills = array_column( $this->abilities->execute_authoring_guide()['skills'], null, 'name' );

		foreach ( $skills as $name => $skill ) {
			$this->assertNotEmpty( $skill['description'], $name . ' travels without the sentence that makes it trigger.' );
			$this->assertGreaterThan( 200, strlen( $skill['description'] ), $name . "'s description is too thin to match a task against." );

			$front = file_get_contents( plugin_dir_path( PATTERN_BUILDER_FILE ) . 'guides/' . $name . '/SKILL.md' );
			$this->assertStringContainsString(
				'name: ' . $name,
				$front,
				$name . ' is filed under a name its own front matter does not claim.'
			);
			$this->assertStringContainsString( $skill['description'], $front, $name . "'s description is not the one in the file." );
		}

		$this->assertStringContainsString( 'block patterns', $skills['pattern-author']['description'] );
		$this->assertStringContainsString( 'already exists', $skills['design-reproduction']['description'] );
	}

	/**
	 * Bumped by hand when the guidance moves, and the only thing here a checksum cannot
	 * say: whether what changed was a typo or the workflow.
	 */
	public function test_each_skill_says_which_version_of_itself_this_is() {
		foreach ( $this->abilities->execute_authoring_guide()['skills'] as $skill ) {
			$this->assertMatchesRegularExpression(
				'/^\d+\.\d+\.\d+$/',
				$skill['version'],
				$skill['name'] . ' has no version in its front matter metadata.'
			);
		}
	}

	/**
	 * Front matter is Agent Skills metadata and means nothing to a harness without a notion
	 * of a skill, so the prose is served without it — and a reference, which never had any,
	 * has to come back whole rather than with its first section eaten by the parser.
	 */
	public function test_the_prose_is_served_without_its_front_matter() {
		foreach ( $this->abilities->execute_authoring_guide()['guides'] as $row ) {
			$guide = $this->abilities->execute_authoring_guide( array( 'guide' => $row['name'] ) );

			$this->assertStringStartsNotWith( '---', $guide['content'], $row['name'] . ' still carries its front matter.' );
			$this->assertStringStartsWith( '#', $guide['content'], $row['name'] . ' does not start with its heading.' );
		}
	}

	/**
	 * Reading a guide and keeping one are different jobs. Reading is by name; keeping needs
	 * the layout, which is why a skill is addressed by path — what comes back can be written
	 * straight to disk in the shape the prose's own links expect.
	 */
	public function test_a_skill_comes_back_as_files_to_write() {
		$skill = $this->abilities->execute_authoring_guide( array( 'skill' => 'pattern-author' ) );

		$this->assertSame( 'pattern-author', $skill['name'] );
		$this->assertSame( 'SKILL.md', $skill['entry'] );
		$this->assertNotEmpty( $skill['description'] );
		$this->assertNotEmpty( $skill['version'] );
		$this->assertCount( 14, $skill['files'] );

		$paths = wp_list_pluck( $skill['files'], 'path' );
		$this->assertSame( 'SKILL.md', $paths[0], 'The entry is not the first thing an installer writes.' );
		$this->assertContains( 'references/block-markup.md', $paths );
		$this->assertContains( 'scripts/validate-pattern.mjs', $paths );

		foreach ( $skill['files'] as $file ) {
			$this->assertGreaterThan( 0, $file['bytes'], $file['path'] . ' is empty.' );
			$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $file['checksum'] );
		}

		$this->assertStringContainsString( 'overwrites', $skill['install'], 'The install says nothing about what happens to a copy already there.' );
	}

	/**
	 * A skill carries the checks no server can make, which run with Node where the agent is.
	 * Nothing in one needs PHP beside the agent, and no download link ends in `.php`, which
	 * some hosts answer themselves rather than hand to WordPress.
	 */
	public function test_no_skill_carries_php() {
		foreach ( array( 'pattern-author', 'design-reproduction' ) as $name ) {
			$skill = $this->abilities->execute_authoring_guide( array( 'skill' => $name ) );

			foreach ( wp_list_pluck( $skill['files'], 'path' ) as $path ) {
				$this->assertStringEndsNotWith( '.php', $path, $name . ' carries ' . $path . '.' );
			}
		}
	}

	/**
	 * An agent connected over MCP holds no password: its client keeps it. So the install is
	 * the commands themselves, every file downloaded by signed link straight to disk and
	 * checked there, with no credential in them and none to go looking for.
	 */
	public function test_a_skill_installs_by_signed_link_without_credentials() {
		$skill = $this->abilities->execute_authoring_guide( array( 'skill' => 'pattern-author' ) );

		foreach ( $skill['files'] as $file ) {
			$this->assertStringContainsString( 'token=', $file['url'] );
			$this->assertStringContainsString( 'expires=', $file['url'] );
			$this->assertStringContainsString(
				'curl -fsS -o "$DEST/' . $file['path'] . '" "' . $file['url'] . '"',
				$skill['install'],
				$file['path'] . ' is not downloaded by the install.'
			);
			$this->assertMatchesRegularExpression(
				'/^[0-9a-f]{64}  ' . preg_quote( $file['path'], '/' ) . '$/m',
				$skill['install'],
				$file['path'] . ' is not checked by the install.'
			);
		}

		$this->assertStringNotContainsString( 'WP_APP_PASSWORD', $skill['install'] );
		$this->assertStringNotContainsString( 'input[file]', $skill['install'] );
		$this->assertStringContainsString( 'never read a password or token', $skill['install'] );
	}

	/**
	 * Every file the manifest promises has to come back at the path it promised it at, and
	 * hash to what the manifest said, or an installer cannot trust either.
	 */
	public function test_every_file_a_skill_lists_can_be_fetched_at_that_path() {
		foreach ( array( 'pattern-author', 'design-reproduction' ) as $name ) {
			$skill = $this->abilities->execute_authoring_guide( array( 'skill' => $name ) );

			foreach ( $skill['files'] as $file ) {
				$served = $this->abilities->execute_authoring_guide(
					array(
						'skill' => $name,
						'file'  => $file['path'],
					)
				);

				$this->assertNotWPError( $served, $name . '/' . $file['path'] . ' is listed and cannot be fetched.' );
				$this->assertSame( $file['path'], $served['path'] );
				$this->assertSame( $file['checksum'], $served['checksum'] );
				$this->assertSame( hash( 'sha256', $served['content'] ), $served['checksum'] );
			}
		}
	}

	/**
	 * The entry is the one file that needs more than its prose: written without front matter
	 * it has no name and no description, and what it records about where it came from is all
	 * the later checking has to go on.
	 */
	public function test_the_entry_file_carries_the_front_matter_a_copy_needs() {
		$skill = $this->abilities->execute_authoring_guide( array( 'skill' => 'pattern-author' ) );
		$entry = $this->abilities->execute_authoring_guide(
			array(
				'skill' => 'pattern-author',
				'file'  => 'SKILL.md',
			)
		);

		$front = $entry['frontmatter'];
		$this->assertStringStartsWith( "---\nname: pattern-author\n", $front );
		$this->assertStringContainsString( 'description: "', $front );
		$this->assertStringContainsString( '  version: "' . $skill['version'] . '"', $front );
		$this->assertStringContainsString( '  source: "' . home_url() . '"', $front );
		$this->assertStringContainsString(
			'  checksum: "' . $skill['checksum'] . '"',
			$front,
			'A copy records a checksum that is not the one the index will be compared against.'
		);

		// Front matter, a blank line, then the prose it was written above.
		$this->assertStringEndsWith( "---\n\n", $front );
		$this->assertStringStartsWith( '#', $entry['content'] );

		$reference = $this->abilities->execute_authoring_guide(
			array(
				'skill' => 'pattern-author',
				'file'  => 'references/block-markup.md',
			)
		);
		$this->assertArrayNotHasKey( 'frontmatter', $reference, 'A reference was given front matter it never had.' );
	}

	/**
	 * A path from a caller never reaches the filesystem: it is looked up in the skill's own
	 * inventory, so nothing can be named that this site was not already offering.
	 */
	public function test_a_file_outside_the_skill_cannot_be_asked_for() {
		foreach ( array( '../../pattern-builder.php', '../../../wp-config.php', '/etc/passwd', 'references/../../../uninstall.php' ) as $path ) {
			$served = $this->abilities->execute_authoring_guide(
				array(
					'skill' => 'pattern-author',
					'file'  => $path,
				)
			);

			$this->assertWPError( $served, $path . ' was served rather than refused.' );
			$this->assertSame( 'pb_skill_file_not_found', $served->get_error_code() );
		}
	}

	/**
	 * And the two ways of asking for nothing say what could have been asked for instead.
	 */
	public function test_asking_for_a_skill_that_is_not_here_says_which_ones_are() {
		$missing = $this->abilities->execute_authoring_guide( array( 'skill' => 'pattern-wizard' ) );
		$this->assertWPError( $missing );
		$this->assertSame( 'pb_skill_not_found', $missing->get_error_code() );
		$this->assertStringContainsString( 'pattern-author', $missing->get_error_message() );

		$unanchored = $this->abilities->execute_authoring_guide( array( 'file' => 'SKILL.md' ) );
		$this->assertWPError( $unanchored );
		$this->assertSame( 'pb_skill_missing', $unanchored->get_error_code() );
	}

	/**
	 * The point of installing a skill by path rather than by name is that the prose's own
	 * links keep working. So every relative path these documents name has to be a file that
	 * travels with the skill — or, where one names another skill's, with that one.
	 */
	public function test_every_relative_reference_resolves_to_a_file_that_travels() {
		$paths = array();
		foreach ( array( 'pattern-author', 'design-reproduction' ) as $name ) {
			$skill          = $this->abilities->execute_authoring_guide( array( 'skill' => $name ) );
			$paths[ $name ] = wp_list_pluck( $skill['files'], 'path' );
		}

		$checked = 0;
		foreach ( $paths as $name => $files ) {
			foreach ( $files as $path ) {
				if ( '.md' !== substr( $path, -3 ) ) {
					continue;
				}

				$content = $this->abilities->execute_authoring_guide(
					array(
						'skill' => $name,
						'file'  => $path,
					)
				)['content'];

				preg_match_all(
					'#(?:`(?P<owner>[a-z-]+)`(?:\'|\x{2019})s\s+)?`(?P<path>(?:references|scripts)/[A-Za-z0-9._-]+)`#u',
					$content,
					$found,
					PREG_SET_ORDER
				);

				foreach ( $found as $match ) {
					$owner = '' !== $match['owner'] ? $match['owner'] : $name;

					$this->assertArrayHasKey( $owner, $paths, $name . '/' . $path . ' names a skill that is not here: ' . $owner );
					$this->assertContains(
						$match['path'],
						$paths[ $owner ],
						$name . '/' . $path . ' points at ' . $owner . "'s " . $match['path'] . ', which does not travel with it.'
					);
					++$checked;
				}
			}
		}

		$this->assertGreaterThan( 30, $checked, 'Hardly anything was checked, so this test is not doing its job.' );
	}

	/**
	 * A copy has to carry the means of noticing it has gone stale, because nothing else
	 * will: the site does not know who holds one, and an out-of-date instruction renders,
	 * validates and is simply wrong.
	 */
	public function test_an_installed_skill_is_told_how_to_check_itself() {
		foreach ( array( 'pattern-author', 'design-reproduction' ) as $name ) {
			$entry = $this->abilities->execute_authoring_guide(
				array(
					'skill' => $name,
					'file'  => 'SKILL.md',
				)
			)['content'];

			$this->assertStringContainsString( '## Staying current', $entry, $name . ' never tells a copy of itself how to notice it is stale.' );
			$this->assertStringContainsString( 'metadata.source', $entry, $name . ' does not say where a copy came from.' );
			$this->assertStringContainsString(
				'{"skill": "' . $name . '"}',
				$entry,
				$name . "'s check does not ask about " . $name . '.'
			);
			$this->assertStringContainsString(
				'need no password',
				$entry,
				$name . ' does not say that refreshing it needs no password, so an agent over MCP goes looking for one.'
			);
			$this->assertStringContainsString(
				'pattern_builder_authoring_guides',
				$entry,
				$name . ' says a copy is overwritten without saying where a change worth keeping belongs instead.'
			);
		}
	}

	/**
	 * And the maintainer has to be told to move the one field that is not derived. The
	 * checksum says that something changed; only the version says whether it mattered.
	 */
	public function test_the_maintenance_pass_covers_copies_as_well_as_wordpress() {
		$guide = $this->abilities->execute_authoring_guide( array( 'guide' => 'keeping-current' ) )['content'];

		$this->assertStringContainsString( 'metadata.version', $guide );
		$this->assertStringContainsString(
			'Bump it in the same commit that changes',
			$guide,
			'Nothing tells a maintainer when the version moves.'
		);
	}

	/**
	 * The filter supplies text, and now also the path that text installs at — which is a
	 * path on somebody else's disk. A theme may add a file to a shipped skill; it may not
	 * choose a place outside the directory the installer picked.
	 */
	public function test_a_filtered_guide_cannot_choose_where_an_installer_writes() {
		add_filter( 'pattern_builder_authoring_guides', array( $this, 'add_theme_guides' ) );
		$index = $this->abilities->execute_authoring_guide();
		$skill = $this->abilities->execute_authoring_guide( array( 'skill' => 'pattern-author' ) );
		remove_filter( 'pattern_builder_authoring_guides', array( $this, 'add_theme_guides' ) );

		$rows  = array_column( $index['guides'], null, 'name' );
		$paths = wp_list_pluck( $skill['files'], 'path' );

		$this->assertArrayHasKey( 'house_escape', $rows, 'A theme can still add a guide.' );
		$this->assertSame( '', $rows['house_escape']['path'], 'A path that climbs out of the skill was passed on as a place to write.' );
		$this->assertNotContains( '../../../.bashrc', $paths );

		$this->assertContains(
			'references/house-rules.md',
			$paths,
			'A theme could not add a reference to a shipped skill, which is the point of the filter.'
		);
	}

	/**
	 * One guide that belongs in the skill's layout, and one that tries to escape it.
	 *
	 * @param array $guides The guides.
	 * @return array
	 */
	public function add_theme_guides( $guides ) {
		$guides['house_escape'] = array(
			'title'   => 'Escaping',
			'content' => "# Escaping\n\nNot a place to write.\n",
			'skill'   => 'pattern-author',
			'path'    => '../../../.bashrc',
		);
		$guides['house_rules']  = array(
			'title'   => 'House rules',
			'content' => "# House rules\n\nBands are full width here.\n",
			'skill'   => 'pattern-author',
			'path'    => 'references/house-rules.md',
		);

		return $guides;
	}

	/**
	 * Appends a house rule, as a theme would.
	 *
	 * @param array $guides The guides.
	 * @return array
	 */
	public function amend_a_guide( $guides ) {
		$guides['block-markup']['content'] .= "\n\nHouse rule: bands are full width here.\n";

		return $guides;
	}

	/**
	 * One skill's fingerprint, from the index.
	 *
	 * @param string $name Skill name.
	 * @return string
	 */
	private function skill_checksum_for( $name ) {
		$skills = array_column( $this->abilities->execute_authoring_guide()['skills'], null, 'name' );

		return $skills[ $name ]['checksum'];
	}

	/**
	 * The reproduction skill's whole first step is deciding whether the source's values can
	 * be read or must be inferred, because that answer decides both how exact the result
	 * may claim to be and whether it can be checked at the end.
	 */
	public function test_the_reproduction_guide_classifies_its_source() {
		$guide = $this->abilities->execute_authoring_guide( array( 'guide' => 'reproduction' ) );

		$this->assertSame( 'markdown', $guide['format'] );
		$this->assertStringStartsNotWith( '---', $guide['content'] );

		foreach ( array( 'inferred', 'readable', 'Figma', 'screenshot' ) as $expected ) {
			$this->assertStringContainsString( $expected, $guide['content'], 'The reproduction guide never mentions ' . $expected . '.' );
		}
		$this->assertStringContainsString( 'pattern-author', $guide['content'] );
	}

	/**
	 * The evidence discipline used to cover only the values that become presets — colour,
	 * type, spacing — which left alignment, band width, column ratios and the rest going
	 * straight into block attributes as unwritten guesses.
	 */
	public function test_the_reproduction_guides_measure_structure_not_only_tokens() {
		$reproduction = $this->abilities->execute_authoring_guide( array( 'guide' => 'reproduction' ) );
		foreach ( array( 'Measurement', 'text alignment', 'aspect ratio' ) as $expected ) {
			$this->assertStringContainsString( $expected, $reproduction['content'], 'The reproduction guide no longer asks for ' . $expected . ' in writing.' );
		}

		$source = $this->abilities->execute_authoring_guide( array( 'guide' => 'reading-a-source' ) );
		$this->assertStringContainsString( 'widest', $source['content'] );

		foreach ( array( 'verticalAlignment', 'mediaPosition', 'textTransform' ) as $expected ) {
			$this->assertStringContainsString( $expected, $source['content'], 'The source-reading guide gives no measurement for ' . $expected . '.' );
		}
		$verifying = $this->abilities->execute_authoring_guide( array( 'guide' => 'verifying' ) );

		foreach ( array( 'text-align', 'justify-content', 'flex-direction' ) as $expected ) {
			$this->assertStringContainsString( $expected, $verifying['content'], 'The verification guide never compares ' . $expected . '.' );
		}
	}

	/**
	 * block-markup.md is the one guide that cannot defer to a machine.
	 */
	public function test_block_markup_vocabularies_still_match_wordpress() {
		$guide = $this->abilities->execute_authoring_guide( array( 'guide' => 'block-markup' ) );
		$content = $guide['content'];
		$this->assertStringContainsString( 'list-block-types', $content );
		$layout_php = file_get_contents( ABSPATH . 'wp-includes/block-supports/layout.php' );
		foreach ( array( 'default', 'constrained', 'flex', 'grid' ) as $type ) {
			$this->assertStringContainsString(
				'"' . $type . '"',
				$content,
				'block-markup.md no longer lists the layout type ' . $type . '.'
			);
			$this->assertStringContainsString(
				"'" . $type . "'",
				$layout_php,
				'WordPress no longer knows the layout type ' . $type . ' — the guide is now wrong.'
			);
		}
		$this->assertStringNotContainsString( '{"type":"flow"}', $content );
		$this->assertStringContainsString( '`flow`', $content, 'The guide no longer warns about the flow trap.' );
		$registry = WP_Block_Type_Registry::get_instance();
		$expected = array(
			'core/cover'      => array( 'contentPosition' ),
			'core/columns'    => array( 'verticalAlignment' ),
			'core/column'     => array( 'verticalAlignment' ),
			'core/media-text' => array( 'verticalAlignment', 'mediaPosition' ),
		);
		foreach ( $expected as $block => $attributes ) {
			$type = $registry->get_registered( $block );
			$this->assertNotNull( $type, $block . ' is no longer registered.' );
			foreach ( $attributes as $attribute ) {
				$this->assertArrayHasKey(
					$attribute,
					(array) $type->attributes,
					$block . ' no longer has a ' . $attribute . ' attribute; block-markup.md documents its values.'
				);
				$this->assertStringContainsString( $attribute, $content );
			}
		}
		$group = $registry->get_registered( 'core/group' );
		foreach ( array( 'layout', 'style' ) as $attribute ) {
			$this->assertArrayNotHasKey(
				'properties',
				(array) $group->attributes[ $attribute ],
				$attribute . ' now declares an inner schema — block-markup.md can defer to it.'
			);
		}
	}

	/**
	 * An agent that goes straight to create-pattern reads no guide at all, so the one step
	 * it cannot afford to skip has to be on the index — and the abilities it names have to
	 * be ones that exist, or it is worse than saying nothing.
	 */
	public function test_the_index_says_to_validate_and_points_at_the_means() {
		$this->require_abilities_api();

		$index = $this->abilities->execute_authoring_guide();

		$this->assertArrayHasKey( 'validate', $index );
		$validate = $index['validate'];

		$this->assertStringContainsString( 'save()', $validate['why'] );
		$this->assertStringContainsString( 'jsdom', $validate['requires'] );

		foreach ( array( $validate['tool'], $validate['scripts'] ) as $name ) {
			$this->assertTrue(
				wp_has_ability( $name ),
				$name . ' is named on the index but is not registered.'
			);
		}
		$this->assertContains( $validate['guide'], wp_list_pluck( $index['guides'], 'name' ) );
	}

	/**
	 * The pointer belongs to the index.
	 */
	public function test_a_single_guide_carries_no_index_furniture() {
		$guide = $this->abilities->execute_authoring_guide( array( 'guide' => 'block-markup' ) );

		$this->assertArrayNotHasKey( 'validate', $guide );
		$this->assertArrayNotHasKey( 'guides', $guide );
	}

	public function test_a_guide_comes_back_as_markdown() {
		$guide = $this->abilities->execute_authoring_guide( array( 'guide' => 'pattern-kinds' ) );

		$this->assertSame( 'markdown', $guide['format'] );
		$this->assertStringContainsString( '# Kinds of pattern', $guide['content'] );
		$this->assertStringContainsString( 'Synced Design Pattern', $guide['content'] );
	}

	/**
	 * The main guide doubles as a Claude skill, so it carries YAML front matter that means
	 * nothing to any other caller.
	 */
	public function test_front_matter_is_stripped() {
		$guide = $this->abilities->execute_authoring_guide( array( 'guide' => 'authoring' ) );

		$this->assertStringStartsNotWith( '---', $guide['content'] );
		$this->assertStringNotContainsString( 'name: pattern-author', $guide['content'] );
		$this->assertStringContainsString( 'save()', $guide['content'] );
	}

	public function test_every_guide_concatenates() {
		$all = $this->abilities->execute_authoring_guide( array( 'guide' => 'all' ) );

		$this->assertSame( 'all', $all['name'] );
		$this->assertStringContainsString( 'guide: pattern-kinds', $all['content'] );
		$this->assertStringContainsString( 'guide: block-markup', $all['content'] );
	}

	public function test_an_unknown_guide_names_the_ones_that_exist() {
		$result = $this->abilities->execute_authoring_guide( array( 'guide' => 'nonsense' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'pb_guide_not_found', $result->get_error_code() );
		$this->assertStringContainsString( 'pattern-kinds', $result->get_error_message() );
	}

	/**
	 * The shipped guides describe WordPress, not your project.
	 */
	public function test_a_theme_can_amend_and_add_guides() {
		add_filter(
			'pattern_builder_authoring_guides',
			function ( $guides ) {
				$guides['block-vocabulary']['content'] .= "\n\nOn this site, core blocks only.";
				$guides['house-rules']                  = array(
					'title'   => 'House rules',
					'content' => "# House rules\n\nSections are full width.",
				);
				return $guides;
			}
		);

		$amended = $this->abilities->execute_authoring_guide( array( 'guide' => 'block-vocabulary' ) );
		$this->assertStringContainsString( 'core blocks only', $amended['content'] );

		$added = $this->abilities->execute_authoring_guide( array( 'guide' => 'house-rules' ) );
		$this->assertStringContainsString( 'Sections are full width.', $added['content'] );
		$index = $this->abilities->execute_authoring_guide();
		$this->assertContains( 'house-rules', wp_list_pluck( $index['guides'], 'name' ) );
		$all = $this->abilities->execute_authoring_guide( array( 'guide' => 'all' ) );
		$this->assertStringContainsString( 'Sections are full width.', $all['content'] );
		$this->assertStringContainsString( 'core blocks only', $all['content'] );
	}

	/**
	 * Titles are for the index, so a guide that arrives without one should still read as
	 * something in a list rather than as its slug.
	 */
	public function test_a_guide_added_without_a_title_takes_one_from_its_heading() {
		add_filter(
			'pattern_builder_authoring_guides',
			function ( $guides ) {
				$guides['untitled'] = array( 'content' => "# Copy voice\n\nPlain sentences." );
				return $guides;
			}
		);

		$index  = $this->abilities->execute_authoring_guide();
		$titles = array_column( $index['guides'], 'title', 'name' );

		$this->assertSame( 'Copy voice', $titles['untitled'] );
	}

	/**
	 * A filter is somebody else's code.
	 */
	public function test_a_broken_filter_costs_that_guide_not_the_ability() {
		add_filter(
			'pattern_builder_authoring_guides',
			function ( $guides ) {
				$guides['no-content']   = array( 'title' => 'Nothing here' );
				$guides['not-an-array'] = 'just a string';
				$guides['']             = array( 'content' => 'nameless' );
				return $guides;
			}
		);

		$names = wp_list_pluck( $this->abilities->execute_authoring_guide()['guides'], 'name' );

		$this->assertNotContains( 'no-content', $names );
		$this->assertNotContains( 'not-an-array', $names );
		$this->assertContains( 'authoring', $names, 'The shipped guides should survive a bad neighbour.' );
	}

	/**
	 * And one that returns no array at all leaves an empty shelf rather than a fatal.
	 */
	public function test_a_filter_that_returns_nothing_does_not_fatal() {
		add_filter( 'pattern_builder_authoring_guides', '__return_null' );

		$this->assertSame( array(), $this->abilities->execute_authoring_guide()['guides'] );
		$this->assertWPError( $this->abilities->execute_authoring_guide( array( 'guide' => 'authoring' ) ) );
	}

	/**
	 * The guides tell an agent to validate before storing anything, and for an agent that
	 * arrived over HTTP that instruction is unfollowable unless the tool travels too.
	 */
	public function test_the_validator_travels() {
		$result = $this->abilities->execute_validator();

		$this->assertSame( 'validate-pattern.mjs', $result['entry'] );

		$names = wp_list_pluck( $result['files'], 'name' );
		$this->assertContains( 'validate-pattern.mjs', $names );
		$this->assertContains( 'wp-core.mjs', $names );

		foreach ( $result['files'] as $file ) {
			$this->assertGreaterThan( 1000, strlen( $file['contents'] ), $file['name'] . ' looks empty.' );
		}
		$by_name = array_column( $result['files'], 'contents', 'name' );
		$this->assertStringContainsString( 'wp-core.mjs', $by_name['validate-pattern.mjs'] );
		$this->assertStringContainsString( 'jsdom', $result['usage'] );
	}

	/**
	 * WordPress serves its editor scripts to anyone, but not the order they load in: the
	 * manifest core generates is a PHP file, so a request for it executes and returns
	 * nothing.
	 */
	public function test_editor_scripts_come_back_as_ordered_urls() {
		$result = $this->abilities->execute_editor_scripts();

		$this->assertNotEmpty( $result['scripts'] );
		$this->assertSame( home_url(), $result['site'] );

		foreach ( $result['scripts'] as $url ) {
			$this->assertStringStartsWith( 'http', $url, 'Every entry must be fetchable as-is.' );
		}

		$joined = implode( ' ', $result['scripts'] );
		$this->assertStringContainsString( 'blocks.min.js', $joined );
		$this->assertStringContainsString( 'block-library.min.js', $joined );
		$react = $this->position_of( $result['scripts'], 'vendor/react.min.js' );
		$jsx   = $this->position_of( $result['scripts'], 'react-jsx-runtime' );
		$this->assertNotNull( $react );
		$this->assertNotNull( $jsx );
		$this->assertLessThan( $jsx, $react, 'React must load before the JSX runtime.' );
		$blocks  = $this->position_of( $result['scripts'], 'dist/blocks.min.js' );
		$library = $this->position_of( $result['scripts'], 'block-library.min.js' );
		$this->assertLessThan( $library, $blocks );
	}

	/**
	 * Where a fragment first appears in a list of URLs.
	 *
	 * @param array  $urls URLs.
	 * @param string $fragment Substring to find.
	 * @return int|null
	 */
	private function position_of( $urls, $fragment ) {
		foreach ( $urls as $index => $url ) {
			if ( false !== strpos( $url, $fragment ) ) {
				return $index;
			}
		}
		return null;
	}

	public function test_an_unknown_pattern_is_an_error_not_a_fatal() {
		$result = $this->abilities->execute_get_pattern( array( 'id' => 'nothing/here' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'pb_pattern_not_found', $result->get_error_code() );
	}

	public function test_reads_and_writes_ask_for_different_authority() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertTrue( $this->abilities->can_read() );
		$this->assertFalse( $this->abilities->can_write() );
	}

	public function test_a_subscriber_can_do_neither() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertFalse( $this->abilities->can_read() );
		$this->assertFalse( $this->abilities->can_write() );
	}

	/**
	 * A pattern that hard-codes `#4f46e5` opts out of the site's palette, its dark mode and
	 * every future restyle.
	 */
	public function test_tokens_land_in_global_styles() {
		Pattern_Test_Case::need_global_styles_storage( $this );

		$result = $this->abilities->execute_add_design_tokens(
			array(
				'destination' => 'user',
				'tokens'      => array(
					array(
						'type'  => 'color',
						'slug'  => 'accent',
						'name'  => 'Accent',
						'value' => '#b3391f',
					),
					array(
						'type'  => 'spacing',
						'slug'  => 'band',
						'name'  => 'Band',
						'value' => 'clamp(3rem, 8vw, 7rem)',
					),
					array(
						'type'  => 'fontFamily',
						'slug'  => 'display-face',
						'name'  => 'Display Face',
						'value' => 'Fraunces, Georgia, serif',
					),
				),
			)
		);

		$this->assertSame(
			array(
				'color'      => array( 'accent' ),
				'spacing'    => array( 'band' ),
				'fontFamily' => array( 'display-face' ),
			),
			$result['written']
		);
		$this->assertSame( array(), $result['skipped'] );
		$this->assertSame( 'user', $result['destination'] );
		$system = $this->abilities->execute_design_system();
		$this->assertContains( 'accent', wp_list_pluck( $system['palette'], 'slug' ) );
		$this->assertContains( 'band', wp_list_pluck( $system['spacing'], 'slug' ) );
		$this->assertContains( 'display-face', wp_list_pluck( $system['fontFamilies'], 'slug' ) );
	}

	/**
	 * The default destination, because a token written here travels with the theme and is
	 * versioned with it.
	 */
	public function test_tokens_land_in_theme_json_by_default() {
		$this->give_the_theme_a_theme_json();

		$result = $this->abilities->execute_add_design_tokens(
			array(
				'tokens' => array(
					array(
						'type'  => 'fontSize',
						'slug'  => 'x-small',
						'name'  => 'X-Small',
						'value' => '0.75rem',
					),
				),
			)
		);

		$this->assertSame( 'theme', $result['destination'] );
		$this->assertSame( array( 'fontSize' => array( 'x-small' ) ), $result['written'] );

		$config = json_decode( file_get_contents( $this->theme_json ), true );
		$this->assertSame( 'x-small', $config['settings']['typography']['fontSizes'][0]['slug'] );
		$this->assertSame( '0.75rem', $config['settings']['typography']['fontSizes'][0]['size'] );
	}

	/**
	 * Never an overwrite.
	 */
	public function test_an_existing_slug_is_reported_not_overwritten() {
		Pattern_Test_Case::need_global_styles_storage( $this );

		$this->abilities->execute_add_design_tokens(
			array(
				'destination' => 'user',
				'tokens'      => array(
					array(
						'type'  => 'color',
						'slug'  => 'surface',
						'value' => '#f6f3ea',
					),
				),
			)
		);

		$result = $this->abilities->execute_add_design_tokens(
			array(
				'destination' => 'user',
				'tokens'      => array(
					array(
						'type'  => 'color',
						'slug'  => 'surface',
						'value' => '#ff0000',
					),
					array(
						'type'  => 'color',
						'slug'  => 'accent',
						'value' => '#b3391f',
					),
				),
			)
		);

		$this->assertSame( array( 'color' => array( 'accent' ) ), $result['written'] );
		$this->assertSame(
			array(
				array(
					'type' => 'color',
					'slug' => 'surface',
				),
			),
			$result['skipped']
		);
		$palette = wp_list_pluck( $this->abilities->execute_design_system()['palette'], 'color', 'slug' );
		$this->assertSame( '#f6f3ea', $palette['surface'] );
	}

	/**
	 * The cloud path can trust the service's token types; agent input has been through
	 * nothing.
	 */
	public function test_an_unknown_token_type_is_refused() {
		$result = $this->abilities->execute_add_design_tokens(
			array(
				'tokens' => array(
					array(
						'type'  => 'typography',
						'slug'  => 'display',
						'value' => '3.5rem',
					),
				),
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'pb_bad_token_type', $result->get_error_code() );
		$this->assertStringContainsString( 'fontSize', $result->get_error_message() );
	}

	/**
	 * The same grammar the service enforces, re-run here — an agent's value is as untrusted
	 * as the wire's.
	 */
	public function test_a_value_that_is_not_a_value_is_refused() {
		$result = $this->abilities->execute_add_design_tokens(
			array(
				'destination' => 'user',
				'tokens'      => array(
					array(
						'type'  => 'color',
						'slug'  => 'accent',
						'value' => 'red; background:url(javascript:alert(1))',
					),
				),
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'pb_cloud_bad_token', $result->get_error_code() );
	}

	/**
	 * Core derives the CSS custom property from the slug, so a slug with a space in it
	 * lands in the file and resolves to nothing.
	 */
	public function test_a_slug_is_normalized_and_a_name_is_optional() {
		Pattern_Test_Case::need_global_styles_storage( $this );

		$result = $this->abilities->execute_add_design_tokens(
			array(
				'destination' => 'user',
				'tokens'      => array(
					array(
						'type'  => 'color',
						'slug'  => 'Text Muted!',
						'value' => '#81747b',
					),
				),
			)
		);

		$this->assertSame( array( 'color' => array( 'text-muted' ) ), $result['written'] );

		$palette = wp_list_pluck( $this->abilities->execute_design_system()['palette'], 'name', 'slug' );
		$this->assertSame( 'Text Muted', $palette['text-muted'] );
	}

	/**
	 * Add one token to Global Styles.
	 *
	 * @param string $type  Token type.
	 * @param string $slug  Slug.
	 * @param string $value Value.
	 * @return array|WP_Error
	 */
	private function add_token( $type, $slug, $value ) {
		return $this->abilities->execute_add_design_tokens(
			array(
				'destination' => 'user',
				'tokens'      => array(
					array(
						'type'  => $type,
						'slug'  => $slug,
						'value' => $value,
					),
				),
			)
		);
	}

	/**
	 * Five font sizes and no others, so a pattern sized with one means the same step on
	 * every site that has them.
	 */
	public function test_a_font_size_off_the_ladder_is_refused() {
		$result = $this->add_token( 'fontSize', 'huge', '4rem' );

		$this->assertWPError( $result );
		$this->assertSame( 'pb_font_size_off_ladder', $result->get_error_code() );
		$this->assertStringContainsString( 'x-small, small, medium, large, x-large', $result->get_error_message() );
		$this->assertStringNotContainsString( 'styles.elements', $result->get_error_message() );
		$this->assertNotContains( 'huge', wp_list_pluck( $this->abilities->execute_design_system()['fontSizes'], 'slug' ) );
	}

	/**
	 * A heading's size is not a font size, and the refusal says where it goes instead.
	 */
	public function test_a_heading_size_is_sent_to_the_elements() {
		foreach ( array( 'heading-2', 'h1', 'display' ) as $slug ) {
			$result = $this->add_token( 'fontSize', $slug, '40px' );

			$this->assertWPError( $result, $slug );
			$this->assertStringContainsString( 'styles.elements.h1 to h6', $result->get_error_message(), $slug );
		}
	}

	public function test_a_font_size_in_order_draws_no_warning() {
		Pattern_Test_Case::need_global_styles_storage( $this );

		$result = $this->add_token( 'fontSize', 'x-small', '0.75rem' );

		$this->assertSame( array( 'fontSize' => array( 'x-small' ) ), $result['written'] );
		$this->assertArrayNotHasKey( 'warnings', $result );
	}

	/**
	 * A size out of order is written, since only the author knows which value is wrong, but
	 * it is worth saying: a pattern asking for the smaller size gets the larger.
	 */
	public function test_a_font_size_out_of_order_is_written_with_a_warning() {
		Pattern_Test_Case::need_global_styles_storage( $this );

		$small = wp_list_pluck( $this->abilities->execute_design_system()['fontSizes'], 'size', 'slug' )['small'];

		$result = $this->add_token( 'fontSize', 'x-small', '4rem' );

		$this->assertSame( array( 'fontSize' => array( 'x-small' ) ), $result['written'] );
		$this->assertSame( array( 'font_size_out_of_order' ), wp_list_pluck( $result['warnings'], 'code' ) );
		$this->assertStringContainsString( 'not smaller than small (' . $small . ')', $result['warnings'][0]['message'] );
	}

	/**
	 * A color is named for the job it does, so a style variation can repaint it without
	 * leaving its name lying.
	 */
	public function test_a_color_named_for_its_hue_is_refused() {
		$result = $this->add_token( 'color', 'blush', '#d6ebee' );

		$this->assertWPError( $result );
		$this->assertSame( 'pb_color_not_a_role', $result->get_error_code() );
		$this->assertStringContainsString( 'surface-muted', $result->get_error_message() );
		$this->assertStringNotContainsString( 'most likely', $result->get_error_message() );
		$this->assertNotContains( 'blush', wp_list_pluck( $this->abilities->execute_design_system()['palette'], 'slug' ) );
	}

	public function test_a_familiar_color_slug_is_pointed_at_its_role() {
		$result = $this->add_token( 'color', 'on-dark', '#ffffff' );

		$this->assertWPError( $result );
		$this->assertStringContainsString( '"on-dark" is most likely text-inverse.', $result->get_error_message() );
	}

	/**
	 * One refused token refuses the call, so nothing is half written.
	 */
	public function test_a_refused_token_stops_the_whole_call() {
		$result = $this->abilities->execute_add_design_tokens(
			array(
				'destination' => 'user',
				'tokens'      => array(
					array(
						'type'  => 'color',
						'slug'  => 'accent',
						'value' => '#b3391f',
					),
					array(
						'type'  => 'color',
						'slug'  => 'forest',
						'value' => '#2f3955',
					),
				),
			)
		);

		$this->assertWPError( $result );
		$this->assertNotContains( 'accent', wp_list_pluck( $this->abilities->execute_design_system()['palette'], 'slug' ) );
	}

	/**
	 * The guide's table is what an agent reads before it ever calls the ability, so it has
	 * to be the list the ability enforces.
	 */
	public function test_the_guide_lists_exactly_the_color_roles() {
		$guide = file_get_contents( dirname( __DIR__, 2 ) . '/guides/pattern-author/references/design-system.md' );
		$start = strpos( $guide, '| Job | Roles |' );
		$table = substr( $guide, $start, strpos( $guide, "\n\n", $start ) - $start );

		preg_match_all( '/`([a-z-]+)`/', $table, $matches );

		$this->assertEqualsCanonicalizing( Pattern_Builder_Abilities::color_roles(), $matches[1] );
	}

	public function test_nothing_to_add_is_an_error_not_a_silent_no_op() {
		$result = $this->abilities->execute_add_design_tokens( array( 'tokens' => array() ) );

		$this->assertWPError( $result );
		$this->assertSame( 'pb_no_tokens', $result->get_error_code() );
	}

	/**
	 * A classic theme has no theme.json to write into, and the refusal has to name the way
	 * through rather than just failing.
	 */
	public function test_a_theme_without_a_theme_json_says_where_else_to_put_them() {
		$result = $this->abilities->execute_add_design_tokens(
			array(
				'tokens' => array(
					array(
						'type'  => 'color',
						'slug'  => 'accent',
						'value' => '#b3391f',
					),
				),
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'pb_cloud_no_theme_json', $result->get_error_code() );
		$this->assertStringContainsString( 'Site styles', $result->get_error_message() );
	}

	/**
	 * The one thing an ability cannot do is take a file, so the route that can has to be
	 * discoverable from inside the abilities — otherwise every agent works it out again, or
	 * gives up and inlines a remote URL.
	 */
	public function test_find_media_says_how_to_send_a_file() {
		$this->require_abilities_api();

		$found = wp_get_ability( 'pattern-builder/find-media' )->execute( array() );

		$this->assertArrayHasKey( 'upload', $found );
		$this->assertSame( 'POST', $found['upload']['method'] );
		$this->assertStringContainsString( '/pattern-builder/v1/assets', $found['upload']['route'] );
		$this->assertStringContainsString( 'Content-Disposition', wp_json_encode( $found['upload']['headers'] ) );
		$this->assertStringContainsString( '--data-binary', $found['upload']['example'] );
		$this->assertStringContainsString( 'destination', wp_json_encode( $found['upload']['query'] ) );
	}

	/**
	 * The upload limits are reported rather than discovered by a failure: the resize cap
	 * and the server's own ceiling both change the answer.
	 */
	public function test_find_media_reports_the_upload_limits() {
		$this->require_abilities_api();

		$found = wp_get_ability( 'pattern-builder/find-media' )->execute( array() );

		$this->assertStringContainsString( '2400', $found['upload']['limits'] );
	}

	/**
	 * An agent that reaches `add-asset` with a JPEG in hand must be told where to send it,
	 * in the description it has already been given.
	 */
	public function test_add_asset_names_the_route_in_its_description() {
		$this->require_abilities_api();

		$description = wp_get_ability( 'pattern-builder/add-asset' )->get_description();

		$this->assertStringContainsString( '/pattern-builder/v1/assets', $description );
		$this->assertStringContainsString( 'Content-Disposition', $description );
	}

	/**
	 * Neither form given is an error that says what to do, including the route for the case
	 * an ability cannot serve.
	 */
	public function test_add_asset_refuses_with_nothing_to_store() {
		$this->require_abilities_api();

		$result = wp_get_ability( 'pattern-builder/add-asset' )->execute( array() );

		$this->assertWPError( $result );
		$this->assertSame( 'pb_asset_nothing_given', $result->get_error_code() );
		$this->assertStringContainsString( '/pattern-builder/v1/assets', $result->get_error_message() );
	}

	/**
	 * Both forms given is ambiguous rather than a silent preference.
	 */
	public function test_add_asset_refuses_both_forms_at_once() {
		$this->require_abilities_api();

		$result = wp_get_ability( 'pattern-builder/add-asset' )->execute(
			array(
				'svg' => '<svg xmlns="http://www.w3.org/2000/svg"><rect/></svg>',
				'url' => 'https://example.org/hero.png',
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'pb_asset_ambiguous', $result->get_error_code() );
	}

	/**
	 * An SVG an agent authored is stored, and the answer is the reference to put in the
	 * markup rather than a path to work one out from.
	 */
	public function test_add_asset_stores_an_authored_svg() {
		$this->require_abilities_api();
		$this->use_a_writable_theme();

		$result = wp_get_ability( 'pattern-builder/add-asset' )->execute(
			array(
				'svg'      => '<svg xmlns="http://www.w3.org/2000/svg"><circle r="4"/></svg>',
				'filename' => 'dot',
			)
		);

		$this->assertNotWPError( $result );
		$this->assertSame( 'dot.svg', $result['filename'] );
		$this->assertStringContainsString( 'get_theme_file_uri', $result['reference'] );
	}

	/**
	 * A placeholder is drawn and stored, so a pattern under construction has something
	 * local in its image slots rather than a remote service's URL.
	 */
	public function test_a_placeholder_is_drawn_and_stored() {
		$this->require_abilities_api();
		$this->use_a_writable_theme();

		$result = wp_get_ability( 'pattern-builder/add-placeholder-image' )->execute(
			array(
				'width'  => 1400,
				'height' => 700,
			)
		);

		$this->assertNotWPError( $result );
		$this->assertSame( 'placeholder-1400x700.svg', $result['filename'] );
		$this->assertStringContainsString( 'get_theme_file_uri', $result['reference'] );
	}

	/**
	 * `add-font` is idempotent and says so: installing a family twice leaves the same files
	 * and the same preset, so core may accept a repeat.
	 */
	public function test_add_font_is_marked_idempotent() {
		$this->require_abilities_api();

		$meta = wp_get_ability( 'pattern-builder/add-font' )->get_meta();

		$this->assertTrue( $meta['annotations']['idempotent'] );
	}

	/**
	 * Storing an asset is not idempotent — a second call stores a second copy — and must
	 * not claim to be, since the annotation is behaviour.
	 */
	public function test_add_asset_is_not_marked_idempotent() {
		$this->require_abilities_api();

		$meta = wp_get_ability( 'pattern-builder/add-asset' )->get_meta();

		$this->assertFalse( $meta['annotations']['idempotent'] );
	}

	/**
	 * A font family needs naming; an empty call is an error rather than an arbitrary
	 * choice.
	 */
	public function test_add_font_needs_a_family() {
		$this->require_abilities_api();

		$result = wp_get_ability( 'pattern-builder/add-font' )->execute( array( 'family' => '' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'pb_font_no_family', $result->get_error_code() );
	}

	/**
	 * Give the active theme a minimal theme.json for the duration of one test, and remember
	 * it so tear_down takes it away again.
	 */
	private function give_the_theme_a_theme_json() {
		$this->theme_json = get_stylesheet_directory() . '/theme.json';
		file_put_contents( $this->theme_json, wp_json_encode( array( 'version' => 3 ) ) );
		wp_clean_theme_json_cache();
	}

	/**
	 * A description that sends an agent to a guide the site cannot serve is worse than none:
	 * every guide an ability names has to be in the index.
	 */
	public function test_every_guide_an_ability_names_can_be_served() {
		$index = $this->abilities->execute_authoring_guide();
		$names = wp_list_pluck( $index['guides'], 'name' );

		foreach ( Pattern_Builder_Abilities::GUIDES as $ability => $guides ) {
			foreach ( $guides as $guide ) {
				$this->assertContains( $guide, $names, $ability . ' names a guide the index does not have: ' . $guide );
			}
		}
	}

	/**
	 * The line is on the registered description, worded the one way, and every ability the
	 * map names exists.
	 */
	public function test_an_ability_with_rules_names_its_guide_in_its_description() {
		$this->require_abilities_api();

		foreach ( Pattern_Builder_Abilities::GUIDES as $ability => $guides ) {
			$this->assertTrue( wp_has_ability( $ability ), $ability . ' is in the guide map but did not register.' );
			$this->assertStringEndsWith(
				Pattern_Builder_Abilities::guide_line( $guides ),
				wp_get_ability( $ability )->get_description()
			);
		}

		$this->assertStringNotContainsString( 'Guide: get-authoring-guide', wp_get_ability( 'pattern-builder/list-block-types' )->get_description() );
	}

	/**
	 * render-pattern hands back URLs a browser with no credentials can open, and says for how
	 * long.
	 */
	public function test_rendering_offers_signed_urls() {
		$id = (string) self::factory()->post->create(
			array(
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_title'   => 'Signed Probe',
				'post_content' => '<!-- wp:paragraph --><p>Signed.</p><!-- /wp:paragraph -->',
			)
		);

		$rendered = $this->abilities->execute_render_pattern( array( 'id' => $id ) );
		$signed   = $rendered['preview']['signed'];

		$this->assertStringContainsString( 'token=', $signed['standalone'] );
		$this->assertStringContainsString( 'context=page', $signed['page'] );
		$this->assertArrayHasKey( 'blank-theme', $signed['themes'] );
		$this->assertSame( TwentyBellows\PatternBuilder\Pattern_Builder_Preview::SIGNED_TTL, $signed['expiresIn'] );
	}

	/**
	 * An agent reading over HTTP chooses what to read from the index, so every guide this
	 * plugin ships says when it is worth reading.
	 */
	public function test_every_shipped_guide_says_when_to_read_it() {
		$index = $this->abilities->execute_authoring_guide();

		foreach ( $index['guides'] as $guide ) {
			$this->assertArrayHasKey( 'when', $guide, $guide['name'] . ' does not say when to read it.' );
			$this->assertNotSame( '', trim( $guide['when'] ), $guide['name'] . ' says nothing about when to read it.' );
		}
	}

	/**
	 * Before WordPress 7.1 a boolean sent in a query string reaches a callback as the string
	 * it was, and before 7.2 that is still so for a caller that is not the REST route.
	 * "false" is a non-empty string, so each callback reads its booleans as core's REST
	 * layer would.
	 */
	public function test_replace_all_given_as_the_word_false_is_false() {
		$edited = Pattern_Builder_Abilities::apply_edits(
			'<p>one</p><p>one</p>',
			array(
				array(
					'old'        => 'one',
					'new'        => 'two',
					'replaceAll' => 'false',
				),
			)
		);

		$this->assertWPError( $edited );
		$this->assertSame( 'pb_edit_refused', $edited->get_error_code() );

		$this->assertSame(
			'<p>two</p><p>two</p>',
			Pattern_Builder_Abilities::apply_edits(
				'<p>one</p><p>one</p>',
				array(
					array(
						'old'        => 'one',
						'new'        => 'two',
						'replaceAll' => 'true',
					),
				)
			)
		);
	}

	public function test_root_padding_given_as_the_word_false_is_false() {
		Pattern_Test_Case::need_global_styles_storage( $this );

		$this->assertNotWPError(
			$this->abilities->execute_set_layout(
				array(
					'destination'                   => 'user',
					'useRootPaddingAwareAlignments' => 'true',
				)
			)
		);
		$this->assertNotWPError(
			$this->abilities->execute_set_layout(
				array(
					'destination'                   => 'user',
					'useRootPaddingAwareAlignments' => 'false',
				)
			)
		);

		$stored = json_decode( get_post( WP_Theme_JSON_Resolver::get_user_global_styles_post_id() )->post_content, true );
		$this->assertFalse( $stored['settings']['useRootPaddingAwareAlignments'] );
	}

	public function test_synced_given_as_the_word_false_is_false_for_a_user_pattern() {
		$created = $this->abilities->execute_create_pattern(
			array(
				'title'   => 'Word False User Pattern',
				'content' => '<!-- wp:paragraph --><p>Plain.</p><!-- /wp:paragraph -->',
				'source'  => 'user',
				'synced'  => 'false',
			)
		);

		$this->assertFalse( $created['pattern']['synced'] );
		$this->assertSame( 'unsynced', get_post_meta( $created['pattern']['id'], 'wp_pattern_sync_status', true ) );
	}

	public function test_synced_and_inserter_given_as_the_word_false_are_false_for_a_theme_pattern() {
		$this->use_a_writable_theme();

		$created = $this->abilities->execute_create_pattern(
			array(
				'title'    => 'Word False Theme Pattern',
				'name'     => 'word-false',
				'content'  => '<!-- wp:paragraph --><p>Plain.</p><!-- /wp:paragraph -->',
				'source'   => 'theme',
				'synced'   => 'false',
				'inserter' => 'false',
			)
		);

		$this->assertFalse( $created['pattern']['synced'] );
		$this->assertFalse( $created['pattern']['inserter'] );

		$header = file_get_contents( get_stylesheet_directory() . '/patterns/word-false.php' );
		$this->assertStringContainsString( 'Inserter: no', $header );
		$this->assertStringNotContainsString( 'Synced: yes', $header );
	}
}
