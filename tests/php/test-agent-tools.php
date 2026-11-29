<?php
/**
 * The three abilities an agent has for what a person does from a pattern's menu and a
 * block's: delete a pattern, duplicate one, and make a theme pattern from blocks on a
 * page; and renaming, which is an update that sends a title alone.
 *
 * Each is called as a client calls it, through core's run route, and through execute(),
 * which is what MCP calls.
 *
 * @package PatternBuilder
 */

use TwentyBellows\PatternBuilder\Abstract_Pattern;
use TwentyBellows\PatternBuilder\Pattern_Builder_Page_Blocks;
use TwentyBellows\PatternBuilder\Pattern_File_Store;

class Test_Agent_Tools extends Pattern_Test_Case {
	const BASE = '/wp-abilities/v1/abilities/pattern-builder/';

	/**
	 * The active theme's directory: one the test built, never the suite's fixture theme.
	 *
	 * @var string
	 */
	private $theme_dir = '';

	/**
	 * The store, for setting patterns up.
	 *
	 * @var Pattern_File_Store
	 */
	private $store;

	/**
	 * The administrator the tests call as.
	 *
	 * @var int
	 */
	private $admin;

	public function set_up() {
		parent::set_up();

		if ( ! function_exists( 'wp_register_ability' ) ) {
			$this->markTestSkipped( 'This WordPress has no Abilities API.' );
		}

		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
		$this->theme_dir = $this->use_a_template_theme();
		mkdir( $this->theme_dir . '/patterns' );
		$this->store = new Pattern_File_Store();
	}

	public function tear_down() {
		remove_all_filters( 'file_mod_allowed' );
		remove_all_filters( 'wp_insert_post_empty_content' );
		remove_all_filters( 'wp_revisions_to_keep' );
		remove_all_filters( 'wp_save_post_revision_check_for_changes' );
		remove_all_actions( 'pre_post_update' );
		remove_filter( 'map_meta_cap', array( $this, 'deny_unfiltered_html' ), 10 );
		kses_init();
		if ( post_type_exists( 'pb_locked' ) ) {
			unregister_post_type( 'pb_locked' );
		}
		parent::tear_down();
	}

	/**
	 * Runs an ability over REST: input in the query for GET and DELETE, in a JSON body
	 * under `input` for POST.
	 *
	 * @param string     $method  The request method.
	 * @param string     $ability The ability, without its namespace.
	 * @param array|null $input   Its input, or null to send none.
	 * @return WP_REST_Response
	 */
	private function run_ability( $method, $ability, $input = null ) {
		$request = new WP_REST_Request( $method, self::BASE . $ability . '/run' );

		if ( null !== $input && 'POST' === $method ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( array( 'input' => $input ) ) );
		} elseif ( null !== $input ) {
			$request->set_query_params( array( 'input' => $input ) );
		}

		return rest_do_request( $request );
	}

	/**
	 * Runs an ability as MCP does.
	 *
	 * @param string $ability The ability, without its namespace.
	 * @param array  $input   Its input.
	 * @return array|WP_Error
	 */
	private function execute( $ability, $input ) {
		return wp_get_ability( 'pattern-builder/' . $ability )->execute( $input );
	}

	/**
	 * Asserts that every value an output schema types as an object, or as a list, is one
	 * in the JSON a client receives, and that nothing the schema's properties do not name is
	 * typed otherwise.
	 *
	 * @param string $ability The ability, without its namespace.
	 * @param mixed  $answer  What it answered.
	 */
	private function assertDeclaredShape( $ability, $answer ) {
		$schema = wp_get_ability( 'pattern-builder/' . $ability )->get_output_schema();

		$this->assertTrue( rest_validate_value_from_schema( $answer, $schema, $ability ), $ability );
		$this->assertShape( $schema, json_decode( (string) wp_json_encode( $answer ) ), $ability );
	}

	/**
	 * The recursive half of assertDeclaredShape().
	 *
	 * @param array  $schema The schema, or part of it.
	 * @param mixed  $value  The value, decoded from JSON.
	 * @param string $path   Where in the answer this is.
	 */
	private function assertShape( $schema, $value, $path ) {
		$types = isset( $schema['type'] ) ? (array) $schema['type'] : array();

		if ( null === $value && in_array( 'null', $types, true ) ) {
			return;
		}

		if ( in_array( 'object', $types, true ) ) {
			$this->assertIsObject( $value, $path . ' should be an object' );
			foreach ( get_object_vars( $value ) as $key => $item ) {
				if ( isset( $schema['properties'][ $key ] ) ) {
					$this->assertShape( $schema['properties'][ $key ], $item, $path . '.' . $key );
				}
			}
		} elseif ( in_array( 'array', $types, true ) ) {
			$this->assertIsArray( $value, $path . ' should be a list' );
			foreach ( $value as $index => $item ) {
				if ( isset( $schema['items'] ) ) {
					$this->assertShape( $schema['items'], $item, $path . '[' . $index . ']' );
				}
			}
		}
	}

	/**
	 * Write a theme pattern through the store.
	 *
	 * @param string $slug Bare slug.
	 * @param array  $args Fields over the defaults.
	 * @return Abstract_Pattern
	 */
	private function theme_pattern( $slug = 'hero', array $args = array() ) {
		$saved = $this->store->update_theme_pattern(
			new Abstract_Pattern(
				array_merge(
					array(
						'name'    => 'pb-template-test/' . $slug,
						'title'   => 'Hero',
						'content' => $this->paragraph( 'Hello' ),
						'source'  => 'theme',
					),
					$args
				)
			)
		);
		$this->assertNotWPError( $saved );

		return $saved;
	}

	/**
	 * A user pattern.
	 *
	 * @param string $content Its markup.
	 * @return int Post ID.
	 */
	private function user_pattern( $content = '' ) {
		return self::factory()->post->create(
			array(
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_title'   => 'Callout',
				'post_content' => wp_slash( '' !== $content ? $content : $this->paragraph( 'Call' ) ),
			)
		);
	}

	/**
	 * A paragraph block.
	 *
	 * @param string $text Its text.
	 * @return string
	 */
	private function paragraph( $text ) {
		return "<!-- wp:paragraph -->\n<p>" . $text . "</p>\n<!-- /wp:paragraph -->";
	}

	/**
	 * A group block.
	 *
	 * @param string $inner Its inner blocks.
	 * @param string $attributes Its attribute JSON, with the space before it.
	 * @return string
	 */
	private function group( $inner, $attributes = '' ) {
		return '<!-- wp:group' . $attributes . " -->\n<div class=\"wp-block-group\">" . $inner . "</div>\n<!-- /wp:group -->";
	}

	/**
	 * A page.
	 *
	 * @param string $content Its markup.
	 * @param array  $args Fields over the defaults.
	 * @return int Post ID.
	 */
	private function page( $content, array $args = array() ) {
		return self::factory()->post->create(
			array_merge(
				array(
					'post_type'    => 'page',
					'post_status'  => 'publish',
					'post_title'   => 'Landing',
					'post_content' => wp_slash( $content ),
				),
				$args
			)
		);
	}

	/**
	 * The pattern files in the theme.
	 *
	 * @return string[]
	 */
	private function pattern_files() {
		return array_values( array_diff( scandir( $this->theme_dir . '/patterns' ), array( '.', '..' ) ) );
	}

	/**
	 * A page of three top-level blocks, the middle one a group of two paragraphs.
	 *
	 * @return array { page: int, content: string, card: string }
	 */
	private function landing_page() {
		$card    = $this->group( $this->paragraph( 'One' ) . "\n\n" . $this->paragraph( 'Two' ), ' {"layout":{"type":"constrained"}}' );
		$content = $this->paragraph( 'Intro' ) . "\n\n" . $card . "\n\n" . $this->paragraph( 'Outro' );

		return array(
			'page'    => $this->page( $content ),
			'content' => $content,
			'card'    => $card,
		);
	}

	// How they are registered.

	public function test_the_three_are_registered_with_the_method_their_annotations_select() {
		$expected = array(
			'delete-pattern'           => array( 'DELETE', true, true ),
			'duplicate-pattern'        => array( 'POST', false, false ),
			// It replaces live content, which a client should ask about; not idempotent, so a POST.
			'create-pattern-from-page' => array( 'POST', true, false ),
		);

		foreach ( $expected as $name => $wanted ) {
			$ability = wp_get_ability( 'pattern-builder/' . $name );
			$this->assertNotNull( $ability, $name );

			$meta = $ability->get_meta();
			$this->assertTrue( $meta['show_in_rest'], $name );
			$this->assertFalse( $meta['annotations']['readonly'], $name );
			$this->assertSame( $wanted[1], $meta['annotations']['destructive'], $name );
			$this->assertSame( $wanted[2], $meta['annotations']['idempotent'], $name );
			$this->assertFalse( $meta['annotations']['openWorldHint'], $name );
			$this->assertSame( array(), $ability->get_input_schema()['default'], $name );
			$this->assertFalse( $ability->get_input_schema()['additionalProperties'], $name );
			$this->assertStringContainsString( 'Guide: get-authoring-guide {"guide":"changing-patterns"}', $ability->get_description(), $name );

			foreach ( array_diff( array( 'GET', 'POST', 'DELETE' ), array( $wanted[0] ) ) as $wrong ) {
				$this->assertSame( 405, $this->run_ability( $wrong, $name, array( 'id' => 'x' ) )->get_status(), $name . ' over ' . $wrong );
			}
		}

		$this->assertSame( array( 'string', 'integer' ), wp_get_ability( 'pattern-builder/delete-pattern' )->get_input_schema()['properties']['id']['type'] );
		$this->assertSame( array( 'string', 'integer' ), wp_get_ability( 'pattern-builder/create-pattern-from-page' )->get_input_schema()['properties']['postId']['type'] );
		$this->assertSame( array( 'postId', 'title', 'blocks' ), wp_get_ability( 'pattern-builder/create-pattern-from-page' )->get_input_schema()['required'] );
	}

	/**
	 * The read is an ability of its own, so allowing it allows no write.
	 */
	public function test_the_read_of_a_page_is_read_only() {
		$ability = wp_get_ability( 'pattern-builder/get-page-blocks' );
		$meta    = $ability->get_meta();

		$this->assertTrue( $meta['show_in_rest'] );
		$this->assertTrue( $meta['annotations']['readonly'] );
		$this->assertFalse( $meta['annotations']['destructive'] );
		$this->assertTrue( $meta['annotations']['idempotent'] );
		$this->assertSame( array(), $ability->get_input_schema()['default'] );
		$this->assertSame( array( 'postId' ), $ability->get_input_schema()['required'] );
		$this->assertSame( array( 'string', 'integer' ), $ability->get_input_schema()['properties']['postId']['type'] );

		foreach ( array( 'POST', 'DELETE' ) as $wrong ) {
			$this->assertSame( 405, $this->run_ability( $wrong, 'get-page-blocks', array( 'postId' => '1' ) )->get_status(), $wrong );
		}

		// Anyone who may edit a page may read it; making a pattern from it takes the theme.
		$landing = $this->landing_page();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 200, $this->run_ability( 'GET', 'get-page-blocks', array( 'postId' => (string) $landing['page'] ) )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->run_ability( 'GET', 'get-page-blocks', array( 'postId' => (string) $landing['page'] ) )->get_status() );
	}

	public function test_they_need_edit_theme_options() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( 403, $this->run_ability( 'DELETE', 'delete-pattern', array( 'id' => 'x' ) )->get_status() );
		$this->assertSame( 403, $this->run_ability( 'POST', 'duplicate-pattern', array( 'id' => 'x' ) )->get_status() );
		$this->assertSame(
			403,
			$this->run_ability(
				'POST',
				'create-pattern-from-page',
				array(
					'postId' => 1,
					'title'  => 'Card',
					'blocks' => 'x',
				)
			)->get_status()
		);
	}

	// Delete.

	public function test_an_unconfirmed_delete_deletes_nothing_and_says_what_would_go() {
		$pattern = $this->theme_pattern();

		$response = $this->run_ability( 'DELETE', 'delete-pattern', array( 'id' => 'pb-template-test/hero' ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $data ) );
		$this->assertFalse( $data['deleted'] );
		$this->assertSame( 'pb-template-test/hero', $data['pattern']['name'] );
		$this->assertSame( 'Hero', $data['pattern']['title'] );
		$this->assertSame( 'patterns/hero.php', $data['file'] );
		$this->assertSame( 0, $data['total'] );
		$this->assertStringContainsString( 'Nothing was deleted', $data['note'] );
		$this->assertStringContainsString( 'confirmed true', $data['note'] );
		$this->assertFileExists( $pattern->filePath );
		$this->assertDeclaredShape( 'delete-pattern', $data );
	}

	public function test_a_pattern_nothing_places_is_deleted_once_confirmed() {
		$pattern = $this->theme_pattern();

		$response = $this->run_ability(
			'DELETE',
			'delete-pattern',
			array(
				'id'        => 'pb-template-test/hero',
				'confirmed' => 'true',
			)
		);

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertTrue( $response->get_data()['deleted'] );
		$this->assertFileDoesNotExist( $pattern->filePath );
		$this->assertDeclaredShape( 'delete-pattern', $response->get_data() );

		$again = $this->run_ability(
			'DELETE',
			'delete-pattern',
			array(
				'id'        => 'pb-template-test/hero',
				'confirmed' => 'true',
			)
		);
		$this->assertSame( 404, $again->get_status(), 'a second delete finds nothing and changes nothing' );
		$this->assertSame( 'pb_pattern_not_found', $again->get_data()['code'] );
	}

	/**
	 * "false" in a query is a non-empty string, on every WordPress that hands it over as one.
	 */
	public function test_false_sent_in_a_query_confirms_nothing() {
		$pattern = $this->theme_pattern();

		$response = $this->run_ability(
			'DELETE',
			'delete-pattern',
			array(
				'id'        => 'pb-template-test/hero',
				'confirmed' => 'false',
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $response->get_data()['deleted'] );
		$this->assertFileExists( $pattern->filePath );
	}

	public function test_a_pattern_in_use_is_deleted_only_by_a_call_that_says_how_many_places() {
		$pattern   = $this->theme_pattern();
		$reference = '<!-- wp:pattern {"slug":"pb-template-test/hero"} /-->';
		$page      = $this->page( $reference );
		file_put_contents( $this->theme_dir . '/templates/landing.html', $reference ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$asked = $this->execute( 'delete-pattern', array( 'id' => 'pb-template-test/hero' ) );
		$this->assertNotWPError( $asked );
		$this->assertFalse( $asked['deleted'] );
		$this->assertSame( 2, $asked['total'] );
		$this->assertSame( $page, $asked['instances']['posts'][0]['id'] );
		$this->assertSame( 'templates/landing.html', $asked['instances']['files'][0]['file'] );
		$this->assertArrayNotHasKey( 'path', $asked['instances']['files'][0] );
		$this->assertStringContainsString( 'expectedInstances 2', $asked['note'] );
		$this->assertDeclaredShape( 'delete-pattern', $asked );

		foreach ( array( array(), array( 'expectedInstances' => 1 ), array( 'expectedInstances' => '0' ) ) as $more ) {
			$blind = $this->run_ability(
				'DELETE',
				'delete-pattern',
				array_merge(
					array(
						'id'        => 'pb-template-test/hero',
						'confirmed' => 'true',
					),
					$more
				)
			);

			$this->assertSame( 409, $blind->get_status(), (string) wp_json_encode( $more ) );
			$this->assertSame( 'pattern_builder_pattern_in_use', $blind->get_data()['code'] );
			$this->assertSame( 2, $blind->get_data()['data']['total'] );
			$this->assertSame( $page, $blind->get_data()['data']['instances']['posts'][0]['id'] );
			$this->assertFileExists( $pattern->filePath );
		}

		$deleted = $this->run_ability(
			'DELETE',
			'delete-pattern',
			array(
				'id'                => 'pb-template-test/hero',
				'confirmed'         => 'true',
				'expectedInstances' => '2',
			)
		);

		$this->assertSame( 200, $deleted->get_status(), (string) wp_json_encode( $deleted->get_data() ) );
		$this->assertTrue( $deleted->get_data()['deleted'] );
		$this->assertSame( 2, $deleted->get_data()['total'] );
		$this->assertStringContainsString( 'shows nothing', str_replace( 'show nothing', 'shows nothing', $deleted->get_data()['note'] ) );
		$this->assertFileDoesNotExist( $pattern->filePath );
		$this->assertSame( $reference, get_post( $page )->post_content, 'nothing that placed it is rewritten' );
		$this->assertDeclaredShape( 'delete-pattern', $deleted->get_data() );
	}

	public function test_a_user_pattern_is_deleted_by_its_id_as_a_number_or_a_string() {
		foreach ( array( 'string', 'integer' ) as $type ) {
			$block = $this->user_pattern();
			$id    = 'string' === $type ? (string) $block : $block;

			$asked = $this->execute( 'delete-pattern', array( 'id' => $id ) );
			$this->assertNotWPError( $asked, $type );
			$this->assertFalse( $asked['deleted'] );
			$this->assertArrayNotHasKey( 'file', $asked );
			$this->assertStringContainsString( 'not moved to the Trash', $asked['note'] );
			$this->assertSame( 'wp_block', get_post_type( $block ) );

			$deleted = $this->execute(
				'delete-pattern',
				array(
					'id'        => $id,
					'confirmed' => true,
				)
			);
			$this->assertNotWPError( $deleted, $type );
			$this->assertTrue( $deleted['deleted'] );
			$this->assertNull( get_post( $block ) );
			$this->assertDeclaredShape( 'delete-pattern', $deleted );
		}
	}

	public function test_a_user_pattern_in_use_is_reported_first() {
		$block = $this->user_pattern();
		$page  = $this->page( '<!-- wp:block {"ref":' . $block . '} /-->' );

		$blind = $this->execute(
			'delete-pattern',
			array(
				'id'        => $block,
				'confirmed' => true,
			)
		);

		$this->assertWPError( $blind );
		$this->assertSame( 'pattern_builder_pattern_in_use', $blind->get_error_code() );
		$this->assertSame( $page, $blind->get_error_data()['instances']['posts'][0]['id'] );
		$this->assertNotNull( get_post( $block ) );
	}

	public function test_a_plugin_pattern_is_not_deleted() {
		$this->register_pattern( 'acme/banner', $this->paragraph( 'Banner' ) );

		foreach ( array( false, true ) as $confirmed ) {
			$refused = $this->execute(
				'delete-pattern',
				array(
					'id'        => 'acme/banner',
					'confirmed' => $confirmed,
				)
			);

			$this->assertWPError( $refused );
			$this->assertSame( 'pattern_builder_plugin_pattern_is_read_only', $refused->get_error_code() );
		}

		$this->assertTrue( WP_Block_Patterns_Registry::get_instance()->is_registered( 'acme/banner' ) );
	}

	public function test_a_parent_themes_pattern_is_refused_before_anyone_is_asked() {
		$this->theme_dir = $this->use_a_template_theme( true );
		$parent          = dirname( $this->theme_dir ) . '/pb-template-parent/patterns';
		mkdir( $parent );
		file_put_contents( $parent . '/hero.php', "<?php\n/**\n * Title: Hero\n * Slug: pb-template-parent/hero\n */\n?>\n" . $this->paragraph( 'Hello' ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$refused = $this->run_ability( 'DELETE', 'delete-pattern', array( 'id' => 'pb-template-parent/hero' ) );

		$this->assertSame( 403, $refused->get_status(), (string) wp_json_encode( $refused->get_data() ) );
		$this->assertSame( 'pattern_builder_parent_theme_read_only', $refused->get_data()['code'] );
		$this->assertFileExists( $parent . '/hero.php' );
	}

	public function test_nothing_is_deleted_where_the_host_allows_no_file_changes() {
		$pattern = $this->theme_pattern();
		$block   = $this->user_pattern();
		add_filter( 'file_mod_allowed', '__return_false' );

		foreach ( array( false, true ) as $confirmed ) {
			$refused = $this->execute(
				'delete-pattern',
				array(
					'id'        => 'pb-template-test/hero',
					'confirmed' => $confirmed,
				)
			);

			$this->assertWPError( $refused );
			$this->assertSame( 'pattern_builder_file_mods_disallowed', $refused->get_error_code() );
		}
		$this->assertFileExists( $pattern->filePath );

		$deleted = $this->execute(
			'delete-pattern',
			array(
				'id'        => $block,
				'confirmed' => true,
			)
		);
		$this->assertNotWPError( $deleted, 'a user pattern is in the database, which the host has not closed' );
		$this->assertTrue( $deleted['deleted'] );
	}

	public function test_a_pattern_that_is_not_there_is_not_found() {
		$missing = $this->run_ability( 'DELETE', 'delete-pattern', array( 'id' => 'pb-template-test/nothing' ) );

		$this->assertSame( 404, $missing->get_status() );
		$this->assertSame( 'pb_pattern_not_found', $missing->get_data()['code'] );

		$bare = $this->run_ability( 'DELETE', 'delete-pattern' );
		$this->assertSame( 400, $bare->get_status() );
		$this->assertSame( 'ability_invalid_input', $bare->get_data()['code'] );
	}

	// Duplicate.

	public function test_duplicating_a_theme_pattern_answers_with_the_copy_and_a_link() {
		$this->theme_pattern(
			'hero',
			array(
				'description' => 'A hero.',
				'synced'      => true,
			)
		);

		$response = $this->run_ability( 'POST', 'duplicate-pattern', array( 'id' => 'pb-template-test/hero' ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $data ) );
		$this->assertSame( 'pb-template-test/hero-copy', $data['pattern']['name'] );
		$this->assertSame( 'Hero (Copy)', $data['pattern']['title'] );
		$this->assertSame( 'A hero.', $data['pattern']['description'] );
		$this->assertTrue( $data['pattern']['synced'] );
		$this->assertSame( 'theme', $data['pattern']['source'] );
		$this->assertSame( 'pb-template-test/hero', $data['duplicateOf'] );
		$this->assertSame( 64, strlen( $data['pattern']['hash'] ) );
		$this->assertStringContainsString( 'themes.php?page=pattern-builder&pattern=pb-template-test%2Fhero-copy', $data['editUrl'] );
		$this->assertStringNotContainsString( 'type=user', $data['editUrl'] );
		$this->assertArrayNotHasKey( 'removed', $data );
		$this->assertSame( array( 'hero-copy.php', 'hero.php' ), $this->pattern_files() );
		$this->assertDeclaredShape( 'duplicate-pattern', $data );

		$read = $this->execute( 'get-pattern', array( 'id' => 'pb-template-test/hero-copy' ) );
		$this->assertSame( $data['pattern']['hash'], $read['pattern']['hash'], 'the hash pins an update to the copy as it was written' );

		$second = $this->execute(
			'duplicate-pattern',
			array(
				'id'    => 'pb-template-test/hero',
				'title' => 'Second hero',
			)
		);
		$this->assertNotWPError( $second );
		$this->assertSame( 'Second hero', $second['pattern']['title'] );
		$this->assertSame( 'pb-template-test/hero-copy-2', $second['pattern']['name'] );
	}

	public function test_duplicating_a_user_pattern_makes_a_user_pattern_backslashes_and_all() {
		$markup = '<!-- wp:group {"metadata":{"name":"Salt \u0026 pepper"}} -->' . "\n" . '<div class="wp-block-group">' . $this->paragraph( 'C:\temp' ) . '</div>' . "\n" . '<!-- /wp:group -->';
		$block  = $this->user_pattern( $markup );

		foreach ( array( $block, (string) $block ) as $id ) {
			$response = $this->run_ability( 'POST', 'duplicate-pattern', array( 'id' => $id ) );
			$data     = $response->get_data();

			$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $data ) );
			$this->assertIsInt( $data['pattern']['id'] );
			$this->assertNotSame( $block, $data['pattern']['id'] );
			$this->assertSame( 'user', $data['pattern']['source'] );
			$this->assertSame( 'Callout (Copy)', $data['pattern']['title'] );
			$this->assertSame( $markup, get_post( $data['pattern']['id'] )->post_content );
			$this->assertStringContainsString( 'type=user', $data['editUrl'] );
			$this->assertDeclaredShape( 'duplicate-pattern', $data );
		}
	}

	public function test_a_plugin_pattern_is_pointed_at_the_ability_that_copies_one() {
		$this->register_pattern( 'acme/banner', $this->paragraph( 'Banner' ) );

		$refused = $this->run_ability( 'POST', 'duplicate-pattern', array( 'id' => 'acme/banner' ) );

		$this->assertSame( 400, $refused->get_status() );
		$this->assertSame( 'pattern_builder_plugin_pattern_is_copied', $refused->get_data()['code'] );
		$this->assertStringContainsString( 'copy-plugin-pattern', $refused->get_data()['message'] );
		$this->assertStringNotContainsString( 'fromPlugin', $refused->get_data()['message'] );
		$this->assertSame( array(), $this->pattern_files() );
	}

	public function test_a_pattern_file_that_is_a_program_is_not_duplicated() {
		file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$this->theme_dir . '/patterns/hero.php',
			"<?php\n/**\n * Title: Hero\n * Slug: pb-template-test/hero\n */\n?>\n<!-- wp:paragraph -->\n<p><?php echo esc_html( get_bloginfo( 'name' ) ); ?></p>\n<!-- /wp:paragraph -->\n"
		);

		$refused = $this->execute( 'duplicate-pattern', array( 'id' => 'pb-template-test/hero' ) );

		$this->assertWPError( $refused );
		$this->assertSame( 'pattern_file_has_custom_php', $refused->get_error_code() );
		$this->assertSame( array( 'hero.php' ), $this->pattern_files() );
	}

	public function test_a_duplicate_reports_what_the_write_removed() {
		$path = $this->theme_dir . '/patterns/menu.php';
		file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$path,
			"<?php\n/**\n * Title: Menu\n * Slug: pb-template-test/menu\n */\n?>\n<!-- wp:navigation {\"ref\":41} /-->\n"
		);

		$copy = $this->execute( 'duplicate-pattern', array( 'id' => 'pb-template-test/menu' ) );

		$this->assertNotWPError( $copy );
		$this->assertSame( 'core/navigation', $copy['removed']['attributes'][0]['block'] );
		$this->assertNotEmpty( $copy['removed']['messages'] );
		$this->assertDeclaredShape( 'duplicate-pattern', $copy );
	}

	public function test_nothing_is_duplicated_from_a_pattern_that_is_not_there() {
		$missing = $this->run_ability( 'POST', 'duplicate-pattern', array( 'id' => 'pb-template-test/nothing' ) );

		$this->assertSame( 404, $missing->get_status() );
		$this->assertSame( 'pb_pattern_not_found', $missing->get_data()['code'] );
	}

	// Rename.

	public function test_an_update_that_sends_a_title_alone_rewrites_one_line_of_the_file() {
		$upload = wp_upload_dir()['baseurl'] . '/2026/11/photo.png';
		$path   = $this->theme_dir . '/patterns/hero.php';
		file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$path,
			"<?php\n/**\n * Title: Hero\n * Slug: pb-template-test/hero\n * Categories: banner\n *\n * @package Acme\n */\n?>\n"
			. "<!-- wp:paragraph -->\n<p><?php echo wp_kses_post( 'Hello there', 'pb-template-test' ); ?></p>\n<!-- /wp:paragraph -->\n"
			. "<!-- wp:image {\"id\":7} -->\n<figure class=\"wp-block-image\"><img src=\"" . $upload . "\" alt=\"\" class=\"wp-image-7\"/></figure>\n<!-- /wp:image -->\n"
		);
		$before = file_get_contents( $path );
		$read   = $this->execute( 'get-pattern', array( 'id' => 'pb-template-test/hero' ) );

		$fetched = 0;
		$count   = static function ( $pre ) use ( &$fetched ) {
			++$fetched;

			return $pre;
		};
		add_filter( 'pre_http_request', $count );
		$response = $this->run_ability(
			'POST',
			'update-pattern',
			array(
				'id'           => 'pb-template-test/hero',
				'title'        => 'Renamed',
				'expectedHash' => $read['pattern']['hash'],
			)
		);
		remove_filter( 'pre_http_request', $count );
		$data = $response->get_data();

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $data ) );
		$this->assertSame( 'Renamed', $data['pattern']['title'] );
		$this->assertSame( 'pb-template-test/hero', $data['pattern']['name'] );
		$this->assertTrue( $data['changed'] );
		$this->assertArrayNotHasKey( 'removed', $data );
		$this->assertArrayNotHasKey( 'warnings', $data );
		$this->assertSame( str_replace( ' * Title: Hero', ' * Title: Renamed', $before ), file_get_contents( $path ) );
		$this->assertSame( 0, $fetched, 'a rename imports nothing' );
		$this->assertSame( array( 'hero.php' ), $this->pattern_files() );

		$stale = $this->run_ability(
			'POST',
			'update-pattern',
			array(
				'id'           => 'pb-template-test/hero',
				'title'        => 'Again',
				'expectedHash' => $read['pattern']['hash'],
			)
		);
		$this->assertSame( 409, $stale->get_status() );
		$this->assertSame( 'pb_pattern_changed', $stale->get_data()['code'] );
	}

	public function test_a_pattern_file_that_is_a_program_can_be_renamed_and_not_otherwise_updated() {
		$path = $this->theme_dir . '/patterns/hero.php';
		file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$path,
			"<?php\n/**\n * Title: Hero\n * Slug: pb-template-test/hero\n */\n?>\n<!-- wp:paragraph -->\n<p><?php echo esc_html( get_bloginfo( 'name' ) ); ?></p>\n<!-- /wp:paragraph -->\n"
		);
		$before = file_get_contents( $path );

		$renamed = $this->execute(
			'update-pattern',
			array(
				'id'    => 'pb-template-test/hero',
				'title' => 'Renamed',
			)
		);

		$this->assertNotWPError( $renamed );
		$this->assertSame( str_replace( 'Title: Hero', 'Title: Renamed', $before ), file_get_contents( $path ) );

		$more = $this->execute(
			'update-pattern',
			array(
				'id'          => 'pb-template-test/hero',
				'title'       => 'Again',
				'description' => 'And more than a title.',
			)
		);
		$this->assertWPError( $more );
		$this->assertSame( 'pb_nothing_to_write', $more->get_error_code() );
		$this->assertStringContainsString( 'rename', $more->get_error_message() );
	}

	public function test_a_title_that_cannot_be_changed_alone_is_refused_rather_than_the_file_written_whole() {
		$path = $this->theme_dir . '/patterns/hero.php';
		file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$path,
			"<?php\n// Title: Hero\n// Slug: pb-template-test/hero\n?>\n" . $this->paragraph( 'Hello' ) . "\n"
		);
		$before = file_get_contents( $path );

		$refused = $this->execute(
			'update-pattern',
			array(
				'id'    => 'pb-template-test/hero',
				'title' => 'Renamed',
			)
		);

		$this->assertWPError( $refused );
		$this->assertSame( 'pattern_builder_title_not_changed_alone', $refused->get_error_code() );
		$this->assertSame( $before, file_get_contents( $path ) );
	}

	public function test_renaming_a_user_pattern_changes_its_title_and_nothing_else() {
		$markup = '<!-- wp:group {"metadata":{"name":"Salt \u0026 pepper"}} -->' . "\n" . '<div class="wp-block-group">' . $this->paragraph( 'C:\temp' ) . '</div>' . "\n" . '<!-- /wp:group -->';
		$block  = $this->user_pattern( $markup );
		update_post_meta( $block, 'wp_pattern_sync_status', 'unsynced' );

		$response = $this->run_ability(
			'POST',
			'update-pattern',
			array(
				'id'    => $block,
				'title' => 'Renamed "C:\\temp"',
			)
		);

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'Renamed "C:\\temp"', get_post( $block )->post_title );
		$this->assertSame( $markup, get_post( $block )->post_content );
		$this->assertSame( 'unsynced', get_post_meta( $block, 'wp_pattern_sync_status', true ) );
		$this->assertTrue( $response->get_data()['changed'] );
	}

	// Create a theme pattern from blocks on a page: reading.

	public function test_reading_a_page_answers_with_its_markup_as_stored_and_changes_nothing() {
		$landing = $this->landing_page();

		foreach ( array( $landing['page'], (string) $landing['page'], get_permalink( $landing['page'] ) ) as $id ) {
			// A query carries the ID as a string; execute() is handed the number.
			$response = $this->run_ability( 'GET', 'get-page-blocks', array( 'postId' => (string) $id ) );
			$data     = $response->get_data();

			$this->assertSame( 200, $response->get_status(), wp_json_encode( $id ) . ' ' . wp_json_encode( $data ) );
			$this->assertSame( $data, $this->execute( 'get-page-blocks', array( 'postId' => $id ) ) );
			$this->assertArrayNotHasKey( 'note', $data );
			$this->assertSame( $landing['content'], $data['content'] );
			$this->assertSame( hash( 'sha256', $landing['content'] ), $data['hash'] );
			$this->assertSame( $landing['page'], $data['post']['id'] );
			$this->assertSame( 'page', $data['post']['type'] );
			$this->assertSame( 'publish', $data['post']['status'] );
			$this->assertArrayNotHasKey( 'updated', $data['post'] );
			$this->assertStringContainsString( 'post.php?post=' . $landing['page'] . '&action=edit', $data['post']['editUrl'] );
			$this->assertSame( get_permalink( $landing['page'] ), $data['post']['viewUrl'] );
			$this->assertSame( array( 'core/paragraph', 'core/group', 'core/paragraph' ), wp_list_pluck( $data['blocks'], 'name' ) );
			$this->assertSame( 'One Two', $data['blocks'][1]['preview'] );
			$this->assertSame( strlen( $landing['card'] ), $data['blocks'][1]['length'] );
			$this->assertDeclaredShape( 'get-page-blocks', $data );
		}

		$this->assertSame( $landing['content'], get_post( $landing['page'] )->post_content );
		$this->assertSame( array(), $this->pattern_files() );
	}

	// Create a theme pattern from blocks on a page: writing.

	public function test_a_synced_pattern_takes_the_blocks_place_and_the_page_keeps_a_revision() {
		$landing = $this->landing_page();
		$read    = $this->execute( 'get-page-blocks', array( 'postId' => $landing['page'] ) );

		$response = $this->run_ability(
			'POST',
			'create-pattern-from-page',
			array(
				'postId'       => $landing['page'],
				'title'        => 'Card',
				'blocks'       => $landing['card'],
				'expectedHash' => $read['hash'],
				'description'  => 'A card holding two short paragraphs one above the other, used on landing pages between an introduction and a closing line.',
				'keywords'     => array( 'card' ),
			)
		);
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $data ) );
		$this->assertArrayNotHasKey( 'created', $data );
		$this->assertSame( 'pb-template-test/card', $data['pattern']['name'] );
		$this->assertSame( 'Card', $data['pattern']['title'] );
		$this->assertTrue( $data['pattern']['synced'] );
		$this->assertSame( array( 'card' ), $data['pattern']['keywords'] );
		$this->assertStringStartsWith( 'A card holding', $data['pattern']['description'] );
		$this->assertSame( 1, $data['replaced'] );
		$this->assertTrue( $data['post']['updated'] );
		$this->assertStringContainsString( 'pattern=pb-template-test%2Fcard', $data['editUrl'] );
		$this->assertStringContainsString( 'post.php?post=' . $landing['page'], $data['post']['editUrl'] );
		$this->assertStringContainsString( 'changed live content', $data['note'] );
		$this->assertArrayNotHasKey( 'removed', $data );
		$this->assertArrayNotHasKey( 'warnings', $data );
		$this->assertDeclaredShape( 'create-pattern-from-page', $data );

		$this->assertSame(
			$this->paragraph( 'Intro' ) . "\n\n" . '<!-- wp:pattern {"slug":"pb-template-test/card"} /-->' . "\n\n" . $this->paragraph( 'Outro' ),
			get_post( $landing['page'] )->post_content
		);

		$this->assertSame( array( 'card.php' ), $this->pattern_files() );
		$file = file_get_contents( $this->theme_dir . '/patterns/card.php' );
		$this->assertStringContainsString( ' * Synced: yes', $file );
		$stored = $this->execute( 'get-pattern', array( 'id' => 'pb-template-test/card' ) )['pattern'];
		$this->assertSame( preg_replace( '/\s+/', '', $landing['card'] ), preg_replace( '/\s+/', '', $stored['content'] ) );
		$this->assertSame( $data['pattern']['hash'], $stored['hash'] );

		$this->assertIsInt( $data['post']['previousRevision'] );
		$revision = get_post( $data['post']['previousRevision'] );
		$this->assertSame( 'revision', $revision->post_type );
		$this->assertSame( $landing['page'], $revision->post_parent );
		$this->assertSame( $landing['content'], $revision->post_content );
		$this->assertStringContainsString( 'revision ' . $revision->ID, $data['note'] );

		$usage = $this->execute( 'list-pattern-usage', array( 'id' => 'pb-template-test/card' ) );
		$this->assertSame( $landing['page'], $usage['usedBy'][0]['id'] );
	}

	public function test_a_page_with_no_revision_yet_is_given_one_of_what_it_held() {
		$landing = $this->landing_page();
		foreach ( wp_get_post_revisions( $landing['page'] ) as $revision ) {
			wp_delete_post_revision( $revision->ID );
		}

		$made = $this->execute(
			'create-pattern-from-page',
			array(
				'postId' => $landing['page'],
				'title'  => 'Card',
				'blocks' => $landing['card'],
			)
		);

		$this->assertNotWPError( $made );
		$this->assertSame( $landing['content'], get_post( $made['post']['previousRevision'] )->post_content );
	}

	public function test_a_post_that_keeps_no_revisions_says_so() {
		$landing = $this->landing_page();
		add_filter( 'wp_revisions_to_keep', '__return_zero' );

		$made = $this->execute(
			'create-pattern-from-page',
			array(
				'postId' => $landing['page'],
				'title'  => 'Card',
				'blocks' => $landing['card'],
			)
		);

		$this->assertNotWPError( $made );
		$this->assertNull( $made['post']['previousRevision'] );
		$this->assertTrue( $made['post']['updated'] );
		$this->assertStringContainsString( 'keeps no revisions', $made['note'] );
		$this->assertDeclaredShape( 'create-pattern-from-page', $made );
	}

	public function test_blocks_inside_a_container_and_several_at_once_are_taken() {
		$landing = $this->landing_page();
		$both    = $this->paragraph( 'One' ) . "\n\n" . $this->paragraph( 'Two' );

		// Copied with other whitespace than the page holds.
		$made = $this->execute(
			'create-pattern-from-page',
			array(
				'postId' => $landing['page'],
				'title'  => 'Two lines',
				'blocks' => "\n  " . str_replace( "\n\n", "\n", $both ) . "\n",
			)
		);

		$this->assertNotWPError( $made );
		$this->assertSame( 2, $made['replaced'] );
		$this->assertSame(
			str_replace( $both, '<!-- wp:pattern {"slug":"pb-template-test/two-lines"} /-->', $landing['content'] ),
			get_post( $landing['page'] )->post_content
		);
	}

	public function test_an_unsynced_pattern_leaves_the_page_as_it_is() {
		$landing = $this->landing_page();
		update_post_meta( $landing['page'], '_edit_lock', time() . ':' . self::factory()->user->create() );

		foreach ( array( false, 'false' ) as $index => $synced ) {
			$response = $this->run_ability(
				'POST',
				'create-pattern-from-page',
				array(
					'postId' => $landing['page'],
					'title'  => 'Loose ' . $index,
					'blocks' => $landing['card'],
					'synced' => $synced,
				)
			);
			$data     = $response->get_data();

			$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $data ) );
			$this->assertFalse( $data['pattern']['synced'] );
			$this->assertFalse( $data['post']['updated'] );
			$this->assertNull( $data['post']['previousRevision'] );
			$this->assertSame( 0, $data['replaced'] );
			$this->assertStringContainsString( 'left exactly as it is', $data['note'] );
			$this->assertSame( 'description_missing', $data['warnings'][0]['code'] );
			$this->assertDeclaredShape( 'create-pattern-from-page', $data );
		}

		$this->assertSame( $landing['content'], get_post( $landing['page'] )->post_content );
		$this->assertSame( array( 'loose-0.php', 'loose-1.php' ), $this->pattern_files() );
	}

	public function test_a_name_the_theme_has_is_numbered() {
		$this->theme_pattern( 'card' );
		$landing = $this->landing_page();

		$made = $this->execute(
			'create-pattern-from-page',
			array(
				'postId' => (string) $landing['page'],
				'title'  => 'Card',
				'blocks' => $landing['card'],
			)
		);

		$this->assertNotWPError( $made );
		$this->assertSame( 'pb-template-test/card-2', $made['pattern']['name'] );
		$this->assertStringContainsString( '{"slug":"pb-template-test/card-2"}', get_post( $landing['page'] )->post_content );
	}

	/**
	 * A post is written from slashed data, and a pattern file is PHP: what is awkward for
	 * either has to arrive in both as it was.
	 */
	public function test_backslashes_quotes_and_dashes_survive_in_the_file_and_in_the_page() {
		$attributes = ' {"metadata":{"name":"Salt \u0026 pepper \u002d\u002d \u0022quoted\u0022 C:\\\\temp"}}';
		$this->assertStringContainsString( chr( 92 ) . 'u0026', $attributes );

		$card    = $this->group( $this->paragraph( 'Kept in C:\temp, 100% &amp; "more" <br>' ), $attributes );
		$content = $this->group( $this->paragraph( 'Before C:\new' ), $attributes ) . "\n\n" . $this->paragraph( 'Between' ) . "\n\n" . $card . "X";
		$content = substr( $content, 0, -1 );
		$page    = $this->page( str_replace( $card, str_replace( 'Kept in', 'Taken from', $card ), $content ) );
		$card    = str_replace( 'Kept in', 'Taken from', $card );
		$this->assertStringContainsString( 'C:\\\\temp', get_post( $page )->post_content );

		$response = $this->run_ability(
			'POST',
			'create-pattern-from-page',
			array(
				'postId' => $page,
				'title'  => 'Awkward "one" \\ two',
				'blocks' => $card,
			)
		);
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $data ) );
		$this->assertSame( 'Awkward "one" \\ two', $data['pattern']['title'] );

		$this->assertSame(
			$this->group( $this->paragraph( 'Before C:\new' ), $attributes ) . "\n\n" . $this->paragraph( 'Between' ) . "\n\n" . '<!-- wp:pattern {"slug":"' . $data['pattern']['name'] . '"} /-->',
			get_post( $page )->post_content
		);

		$stored = $this->execute( 'get-pattern', array( 'id' => $data['pattern']['name'] ) )['pattern']['content'];
		$this->assertSame( preg_replace( '/\s+/', '', $card ), preg_replace( '/\s+/', '', $stored ) );
		$this->assertStringContainsString( 'Salt \u0026 pepper \u002d\u002d \u0022quoted\u0022 C:\\\\temp', $stored );
		$this->assertStringContainsString( 'Taken from C:\temp, 100% &amp; "more" <br>', $stored );

		// The theme's patterns are registered on init, which this request is past.
		_register_theme_block_patterns();
		$rendered = do_blocks( get_post( $page )->post_content );
		WP_Block_Patterns_Registry::get_instance()->unregister( $data['pattern']['name'] );
		$this->assertStringContainsString( 'Taken from C:\temp, 100% &amp; "more" <br>', $rendered, 'the instance shows what the blocks showed' );
	}

	public function test_categories_are_filed_and_new_ones_declared_once_the_page_is_updated() {
		$landing = $this->landing_page();

		$made = $this->execute(
			'create-pattern-from-page',
			array(
				'postId'        => $landing['page'],
				'title'         => 'Card',
				'blocks'        => $landing['card'],
				'categories'    => array( 'banner' ),
				'newCategories' => array(
					array(
						'name'  => 'cards',
						'label' => 'Cards',
					),
				),
			)
		);

		$this->assertNotWPError( $made );
		$this->assertSame( array( 'banner', 'cards' ), $made['pattern']['categories'] );
		$this->assertSame(
			array(
				array(
					'name'  => 'cards',
					'label' => 'Cards',
				),
			),
			$made['addedCategories']
		);
		$this->assertFileExists( $this->theme_dir . '/inc/pattern-categories.php' );
		$this->assertDeclaredShape( 'create-pattern-from-page', $made );
	}

	// Create a theme pattern from blocks on a page: refusals. Each leaves the page and the theme alone.

	/**
	 * Calls the ability expecting a refusal, and checks nothing was changed.
	 *
	 * @param array  $landing What landing_page() answered.
	 * @param array  $input   Input over the post and a title.
	 * @param string $code    The refusal's code.
	 * @param int    $status  Its status.
	 * @return array The error, as REST carries it.
	 */
	private function assertRefused( $landing, $input, $code, $status ) {
		$response = $this->run_ability(
			'POST',
			'create-pattern-from-page',
			array_merge(
				array(
					'postId' => $landing['page'],
					'title'  => 'Card',
				),
				$input
			)
		);
		$data     = $response->get_data();

		$this->assertSame( $code, $data['code'] ?? null, (string) wp_json_encode( $data ) );
		$this->assertSame( $status, $response->get_status(), $code );
		$this->assertSame( $landing['content'], get_post( $landing['page'] )->post_content, $code . ' left the page alone' );
		$this->assertSame( array(), $this->pattern_files(), $code . ' wrote no pattern' );
		$this->assertFileDoesNotExist( $this->theme_dir . '/inc/pattern-categories.php' );

		return $data;
	}

	public function test_a_fragment_that_is_not_on_the_page_is_refused() {
		$landing = $this->landing_page();

		$this->assertRefused( $landing, array( 'blocks' => $this->paragraph( 'Never written' ) ), 'pb_blocks_not_found', 400 );
	}

	public function test_a_stale_read_is_refused() {
		$landing = $this->landing_page();
		$read    = $this->execute( 'get-page-blocks', array( 'postId' => $landing['page'] ) );

		$changed = str_replace( 'One', 'One, edited since', $landing['content'] );
		wp_update_post(
			wp_slash(
				array(
					'ID'           => $landing['page'],
					'post_content' => $changed,
				)
			)
		);
		$now = array_merge( $landing, array( 'content' => $changed ) );

		$data = $this->assertRefused( $now, array( 'blocks' => $landing['card'] ), 'pb_blocks_not_found', 400 );
		$this->assertStringContainsString( 'read it again with get-page-blocks', $data['message'] );

		// A block the edit did not touch still matches, and the hash still says the page moved.
		$data = $this->assertRefused(
			$now,
			array(
				'blocks'       => $this->paragraph( 'Intro' ),
				'expectedHash' => $read['hash'],
			),
			'pb_page_changed',
			409
		);
		$this->assertSame( hash( 'sha256', $changed ), $data['data']['currentHash'] );
		$this->assertStringContainsString( 'get-page-blocks', $data['message'] );
	}

	public function test_a_fragment_that_matches_twice_is_refused() {
		$twice   = $this->paragraph( 'Same' ) . "\n\n" . $this->paragraph( 'Middle' ) . "\n\n" . $this->paragraph( 'Same' );
		$landing = array(
			'page'    => $this->page( $twice ),
			'content' => $twice,
		);

		$data = $this->assertRefused( $landing, array( 'blocks' => $this->paragraph( 'Same' ) ), 'pb_blocks_ambiguous', 400 );
		$this->assertSame( array( 1, 9 ), $data['data']['lines'] );
	}

	public function test_a_fragment_that_cuts_through_a_block_is_refused() {
		$landing = $this->landing_page();
		$cuts    = array(
			'text inside a block'                 => '<p>One</p>',
			'an opening comment and no closing'   => "<!-- wp:paragraph -->\n<p>One</p>",
			'a block and half of the next'        => $this->paragraph( 'One' ) . "\n\n<!-- wp:paragraph -->\n<p>Two</p>",
			'out of a container and past its end' => $this->paragraph( 'Two' ) . "</div>\n<!-- /wp:group -->",
			'a container opened and not closed'   => substr( $landing['card'], 0, strpos( $landing['card'], '<!-- /wp:group -->' ) ),
			'a block and one from another level'  => "</div>\n<!-- /wp:group -->\n\n" . $this->paragraph( 'Outro' ),
		);

		foreach ( $cuts as $what => $fragment ) {
			$this->assertStringContainsString( preg_replace( '/\s+/', '', $fragment ), preg_replace( '/\s+/', '', $landing['content'] ), $what );
			$this->assertRefused( $landing, array( 'blocks' => $fragment ), 'pb_blocks_cut', 400 );
		}
	}

	public function test_loose_html_between_the_blocks_is_not_taken_with_them() {
		$content = $this->paragraph( 'One' ) . "\n<p>Classic text between.</p>\n" . $this->paragraph( 'Two' );
		$landing = array(
			'page'    => $this->page( $content ),
			'content' => $content,
		);

		$this->assertRefused( $landing, array( 'blocks' => $content ), 'pb_blocks_cut', 400 );
	}

	public function test_markup_whose_blocks_do_not_pair_up_is_not_touched() {
		$content = $this->paragraph( 'One' ) . "\n\n<!-- wp:group -->\n<div class=\"wp-block-group\">" . $this->paragraph( 'Two' );
		$landing = array(
			'page'    => $this->page( $content ),
			'content' => $content,
		);

		$this->assertRefused( $landing, array( 'blocks' => $this->paragraph( 'One' ) ), 'pb_page_not_read', 409 );

		// Reading it still answers with what is stored: only the outline needs the pairs.
		foreach ( array( $content, $this->paragraph( 'a' ) . "\n<!-- /wp:group -->\n" . $this->paragraph( 'b' ) ) as $unpaired ) {
			$read = $this->execute( 'get-page-blocks', array( 'postId' => $this->page( $unpaired ) ) );

			$this->assertNotWPError( $read );
			$this->assertSame( $unpaired, $read['content'] );
			$this->assertSame( hash( 'sha256', $unpaired ), $read['hash'] );
			$this->assertSame( array(), $read['blocks'] );
			$this->assertStringContainsString( 'could not be listed', $read['note'] );
			$this->assertDeclaredShape( 'get-page-blocks', $read );
		}
	}

	public function test_a_title_is_needed_to_make_a_pattern() {
		$landing = $this->landing_page();

		$this->assertRefused(
			$landing,
			array(
				'title'  => '  ',
				'blocks' => $landing['card'],
			),
			'pattern_builder_missing_title',
			400
		);
	}

	public function test_someone_who_may_not_edit_the_page_is_refused_whatever_they_may_do_to_the_theme() {
		$landing = $this->landing_page();
		$author  = self::factory()->user->create( array( 'role' => 'author' ) );
		get_userdata( $author )->add_cap( 'edit_theme_options' );
		wp_set_current_user( $author );
		$this->assertTrue( current_user_can( 'edit_theme_options' ) );
		$this->assertFalse( current_user_can( 'edit_post', $landing['page'] ) );

		$this->assertRefused( $landing, array( 'blocks' => $landing['card'] ), 'pb_cannot_edit_post', 403 );

		$read = $this->run_ability( 'GET', 'get-page-blocks', array( 'postId' => (string) $landing['page'] ) );
		$this->assertSame( 403, $read->get_status(), 'reading the raw markup takes the same permission' );
		$this->assertArrayNotHasKey( 'content', $read->get_data() );
	}

	public function test_a_post_open_in_the_editor_is_refused_whoever_has_it_open() {
		$landing = $this->landing_page();
		$other   = self::factory()->user->create(
			array(
				'role'         => 'editor',
				'display_name' => 'Edith',
			)
		);

		update_post_meta( $landing['page'], '_edit_lock', time() . ':' . $other );
		$data = $this->assertRefused( $landing, array( 'blocks' => $landing['card'] ), 'pb_post_locked', 409 );
		$this->assertStringContainsString( 'Edith', $data['message'] );
		$this->assertSame( 'Edith', $data['data']['lockedBy'] );

		update_post_meta( $landing['page'], '_edit_lock', time() . ':' . $this->admin );
		$data = $this->assertRefused( $landing, array( 'blocks' => $landing['card'] ), 'pb_post_locked', 409 );
		$this->assertStringContainsString( 'the account you are calling as', $data['message'] );

		// A lock nobody has renewed is an editor that was closed.
		update_post_meta( $landing['page'], '_edit_lock', ( time() - 600 ) . ':' . $other );
		$this->assertSame( 0, Pattern_Builder_Page_Blocks::open_in_editor_by( $landing['page'] ) );
	}

	public function test_what_is_not_a_page_is_refused_with_where_to_go_instead() {
		$this->theme_pattern();
		$block    = $this->user_pattern();
		$template = $this->customize_template( 'wp_template', 'index', $this->paragraph( 'Customized' ) );
		$part     = $this->customize_template( 'wp_template_part', 'header', $this->paragraph( 'Customized' ) );
		$image    = self::factory()->attachment->create();
		$menu     = self::factory()->post->create( array( 'post_type' => 'wp_navigation' ) );

		foreach ( array(
			array( $block, 'get-pattern' ),
			array( $template, 'update-template' ),
			array( $part, 'update-template' ),
			array( $image, 'attachment' ),
			array( $menu, 'wp_navigation' ),
		) as $case ) {
			foreach ( array( 'read', 'write' ) as $call ) {
				$refused = 'read' === $call
					? $this->run_ability( 'GET', 'get-page-blocks', array( 'postId' => (string) $case[0] ) )
					: $this->run_ability(
						'POST',
						'create-pattern-from-page',
						array(
							'postId' => $case[0],
							'title'  => 'Card',
							'blocks' => $this->paragraph( 'Customized' ),
						)
					);

				$this->assertSame( 400, $refused->get_status(), $case[1] );
				$this->assertSame( 'pb_not_a_page', $refused->get_data()['code'], $case[1] );
				$this->assertStringContainsString( $case[1], $refused->get_data()['message'] );
			}
		}

		$this->assertSame( array( 'hero.php' ), $this->pattern_files() );

		foreach ( array( 999999, 'https://elsewhere.example/landing/', 'pb-template-test/hero' ) as $nothing ) {
			$missing = $this->run_ability( 'GET', 'get-page-blocks', array( 'postId' => (string) $nothing ) );
			$this->assertSame( 404, $missing->get_status(), (string) $nothing );
			$this->assertSame( 'pb_post_not_found', $missing->get_data()['code'] );
		}
	}

	public function test_a_trashed_page_is_refused() {
		$landing = $this->landing_page();
		wp_trash_post( $landing['page'] );

		$this->assertRefused( $landing, array( 'blocks' => $landing['card'] ), 'pb_post_not_editable', 409 );
		$this->assertSame( 409, $this->run_ability( 'GET', 'get-page-blocks', array( 'postId' => (string) $landing['page'] ) )->get_status() );
	}

	public function test_a_site_pattern_among_the_blocks_is_refused() {
		$block   = $this->user_pattern();
		$card    = $this->group( '<!-- wp:block {"ref":' . $block . '} /-->' );
		$content = $this->paragraph( 'Intro' ) . "\n\n" . $card;
		$landing = array(
			'page'    => $this->page( $content ),
			'content' => $content,
		);

		foreach ( array( true, false ) as $synced ) {
			$data = $this->assertRefused(
				$landing,
				array(
					'blocks' => $card,
					'synced' => $synced,
				),
				'pattern_builder_site_pattern_in_theme',
				400
			);
			$this->assertStringContainsString( 'Callout', $data['message'] );
		}
	}

	public function test_what_is_already_a_pattern_or_cannot_be_one_is_refused() {
		$this->theme_pattern( 'hero', array( 'synced' => true ) );
		$instance = '<!-- wp:pattern {"slug":"pb-template-test/hero"} /-->';
		$marked   = '<!-- wp:paragraph {"metadata":{"patternName":"pb-template-test/hero","name":"Hero"}} -->' . "\n<p>Hello</p>\n<!-- /wp:paragraph -->";
		$locked   = '<!-- wp:paragraph {"lock":{"move":false,"remove":true}} -->' . "\n<p>Locked</p>\n<!-- /wp:paragraph -->";
		$column   = '<!-- wp:column -->' . "\n" . '<div class="wp-block-column">' . $this->paragraph( 'In a column' ) . '</div>' . "\n" . '<!-- /wp:column -->';
		$columns  = '<!-- wp:columns -->' . "\n" . '<div class="wp-block-columns">' . $column . '</div>' . "\n" . '<!-- /wp:columns -->';
		$fixed    = $this->group( $this->paragraph( 'Only paragraphs here' ), ' {"allowedBlocks":["core/paragraph"]}' );
		$frozen   = $this->group( $this->group( $this->paragraph( 'Frozen' ) ), ' {"templateLock":"all"}' );
		$unknown  = '<!-- wp:acme/never-registered /-->';
		$content  = implode( "\n\n", array( $instance, $marked, $locked, $columns, $fixed, $frozen, $unknown ) );
		$landing  = array(
			'page'    => $this->page( $content ),
			'content' => $content,
		);
		unlink( $this->theme_dir . '/patterns/hero.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink

		$cases = array(
			array( $instance, 'pb_already_a_pattern', 400 ),
			array( $marked, 'pb_already_a_pattern', 400 ),
			array( $locked, 'pb_block_locked', 409 ),
			array( $column, 'pb_block_not_reusable', 400 ),
			array( $this->paragraph( 'Only paragraphs here' ), 'pb_pattern_not_allowed_here', 400 ),
			array( $this->paragraph( 'Frozen' ), 'pb_pattern_not_allowed_here', 400 ),
			array( $unknown, 'pb_block_not_reusable', 400 ),
		);

		foreach ( $cases as $case ) {
			$this->assertRefused( $landing, array( 'blocks' => $case[0] ), $case[1], $case[2] );
		}

		// What contains them can be taken, and so can a pattern's instance among other blocks.
		$this->assertNotWPError(
			$this->execute(
				'create-pattern-from-page',
				array(
					'postId' => $landing['page'],
					'title'  => 'Columns',
					'blocks' => $columns,
					'synced' => false,
				)
			)
		);
	}

	public function test_a_removal_that_changes_what_the_page_shows_is_asked_about_first() {
		$menu    = '<!-- wp:navigation {"ref":41,"overlayMenu":"never"} /-->';
		$card    = $this->group( $menu . "\n\n" . '<!-- wp:image {"id":7} -->' . "\n" . '<figure class="wp-block-image"><img src="https://elsewhere.example/a.png" alt="" class="wp-image-7"/></figure>' . "\n" . '<!-- /wp:image -->' );
		$content = $this->paragraph( 'Intro' ) . "\n\n" . $card;
		$landing = array(
			'page'    => $this->page( $content ),
			'content' => $content,
		);

		foreach ( array( array(), array( 'allowChanges' => false ), array( 'allowChanges' => 'false' ) ) as $more ) {
			$data = $this->assertRefused( $landing, array_merge( array( 'blocks' => $card ), $more ), 'pb_page_would_change', 409 );
			$this->assertStringContainsString( 'Navigation block', $data['message'] );
			$this->assertStringContainsString( 'allowChanges true', $data['message'] );
			$this->assertSame( array( 'core/navigation' ), wp_list_pluck( $data['data']['removed']['attributes'], 'block' ), 'only what changes the display is what is asked about' );
			$this->assertNotEmpty( $data['data']['removed']['messages'] );
		}

		$made = $this->execute(
			'create-pattern-from-page',
			array(
				'postId'       => $landing['page'],
				'title'        => 'Card',
				'blocks'       => $card,
				'allowChanges' => true,
			)
		);

		$this->assertNotWPError( $made );
		$this->assertTrue( $made['post']['updated'] );
		$this->assertContains( 'core/navigation', wp_list_pluck( $made['removed']['attributes'], 'block' ) );
		$this->assertContains( 'core/image', wp_list_pluck( $made['removed']['attributes'], 'block' ) );
		$this->assertNotEmpty( $made['removed']['messages'] );
		$this->assertStringNotContainsString( '"ref"', $this->execute( 'get-pattern', array( 'id' => 'pb-template-test/card' ) )['pattern']['content'] );
		$this->assertDeclaredShape( 'create-pattern-from-page', $made );
	}

	public function test_a_removal_that_changes_nothing_shown_is_reported_and_not_asked_about() {
		$card    = '<!-- wp:image {"id":7} -->' . "\n" . '<figure class="wp-block-image"><img src="https://elsewhere.example/a.png" alt="" class="wp-image-7"/></figure>' . "\n" . '<!-- /wp:image -->';
		$content = $this->paragraph( 'Intro' ) . "\n\n" . $card;
		$page    = $this->page( $content );

		$made = $this->execute(
			'create-pattern-from-page',
			array(
				'postId' => $page,
				'title'  => 'Picture',
				'blocks' => $card,
			)
		);

		$this->assertNotWPError( $made );
		$this->assertSame( 'core/image', $made['removed']['attributes'][0]['block'] );
		$this->assertSame( array(), $made['removed']['messages'] );
	}

	public function test_an_unsynced_pattern_is_made_whatever_was_removed_since_the_page_does_not_change() {
		$card    = '<!-- wp:navigation {"ref":41} /-->';
		$content = $this->paragraph( 'Intro' ) . "\n\n" . $card;
		$page    = $this->page( $content );

		$made = $this->execute(
			'create-pattern-from-page',
			array(
				'postId' => $page,
				'title'  => 'Menu',
				'blocks' => $card,
				'synced' => false,
			)
		);

		$this->assertNotWPError( $made );
		$this->assertNotEmpty( $made['removed']['messages'] );
		$this->assertSame( $content, get_post( $page )->post_content );
	}

	public function test_a_theme_that_cannot_be_written_leaves_the_page_untouched() {
		$landing = $this->landing_page();
		add_filter( 'file_mod_allowed', '__return_false' );

		$this->assertRefused(
			$landing,
			array(
				'blocks'        => $landing['card'],
				'newCategories' => array(
					array(
						'name'  => 'cards',
						'label' => 'Cards',
					),
				),
			),
			'pattern_builder_file_mods_disallowed',
			403
		);
		$this->assertRefused( $landing, array( 'blocks' => $landing['card'] ), 'pattern_builder_file_mods_disallowed', 403 );
	}

	public function test_a_category_that_cannot_be_declared_stops_everything() {
		$landing = $this->landing_page();

		$this->assertRefused(
			$landing,
			array(
				'blocks'        => $landing['card'],
				'newCategories' => array(
					array(
						'name'  => '0',
						'label' => 'Cards',
					),
				),
			),
			'pb_category_unusable',
			400
		);
	}

	public function test_a_page_that_could_not_be_updated_leaves_no_pattern_behind() {
		$landing = $this->landing_page();
		add_filter( 'wp_insert_post_empty_content', '__return_true' );

		$data = $this->assertRefused(
			$landing,
			array(
				'blocks'        => $landing['card'],
				'newCategories' => array(
					array(
						'name'  => 'cards',
						'label' => 'Cards',
					),
				),
			),
			'pb_page_not_updated',
			500
		);

		$this->assertStringContainsString( 'has been removed again', $data['message'] );
		$this->assertStringContainsString( 'pb-template-test/card', $data['message'] );
		$this->assertNull( ( new Pattern_File_Store() )->find_theme_pattern( 'pb-template-test/card' ) );
	}

	public function test_input_the_schema_does_not_allow_is_refused_before_the_callback() {
		$landing = $this->landing_page();
		$cases   = array(
			array( 'POST', 'create-pattern-from-page', array( 'title' => 'No post' ) ),
			array( 'POST', 'create-pattern-from-page', array( 'postId' => $landing['page'], 'title' => 'Card', 'blocks' => array( 'not markup' ) ) ),
			array( 'POST', 'create-pattern-from-page', array( 'postId' => $landing['page'], 'title' => 'Card', 'blocks' => 'x', 'index' => 1 ) ),
			array( 'POST', 'create-pattern-from-page', array( 'postId' => 1.5, 'title' => 'Card', 'blocks' => 'x' ) ),
			array( 'POST', 'create-pattern-from-page', array( 'postId' => $landing['page'] ) ),
			array( 'POST', 'create-pattern-from-page', array( 'postId' => $landing['page'], 'title' => 'No blocks' ) ),
			array( 'POST', 'create-pattern-from-page', array( 'postId' => $landing['page'], 'title' => 'Empty blocks', 'blocks' => '' ) ),
			array( 'POST', 'create-pattern-from-page', array( 'postId' => $landing['page'], 'blocks' => 'x' ) ),
			array( 'GET', 'get-page-blocks', array() ),
			array( 'GET', 'get-page-blocks', array( 'postId' => '1', 'blocks' => 'x' ) ),
			array( 'POST', 'duplicate-pattern', array( 'title' => 'No id' ) ),
			array( 'DELETE', 'delete-pattern', array( 'id' => 'x', 'force' => 'true' ) ),
			array( 'DELETE', 'delete-pattern', array( 'id' => 'x', 'expectedInstances' => 'many' ) ),
		);

		foreach ( $cases as $case ) {
			$response = $this->run_ability( $case[0], $case[1], $case[2] );

			$this->assertSame( 400, $response->get_status(), $case[1] . ' ' . wp_json_encode( $case[2] ) );
			$this->assertSame( 'ability_invalid_input', $response->get_data()['code'] );
		}
	}

	// The links the other writes answer with.

	public function test_the_writes_that_make_or_change_a_pattern_answer_with_where_it_opens() {
		$created = $this->execute(
			'create-pattern',
			array(
				'title'   => 'Linked',
				'content' => $this->paragraph( 'Linked' ),
			)
		);
		$this->assertNotWPError( $created );
		$this->assertStringEndsWith( 'themes.php?page=pattern-builder&pattern=pb-template-test%2Flinked', $created['editUrl'] );

		$updated = $this->execute(
			'update-pattern',
			array(
				'id'      => 'pb-template-test/linked',
				'content' => $this->paragraph( 'Linked again' ),
			)
		);
		$this->assertSame( $created['editUrl'], $updated['editUrl'] );

		$user = $this->execute(
			'create-pattern',
			array(
				'title'   => 'Linked',
				'source'  => 'user',
				'content' => $this->paragraph( 'Linked' ),
			)
		);
		$this->assertStringEndsWith( 'themes.php?page=pattern-builder&pattern=' . $user['pattern']['id'] . '&type=user', $user['editUrl'] );
	}

	// What the review found.

	/**
	 * Takes unfiltered_html from everyone, as multisite takes it from administrators.
	 *
	 * @param string[] $caps The primitive capabilities asked for.
	 * @param string   $cap  The capability being mapped.
	 * @return string[]
	 */
	public function deny_unfiltered_html( $caps, $cap ) {
		return 'unfiltered_html' === $cap ? array( 'do_not_allow' ) : $caps;
	}

	/**
	 * Makes the current user one whose saves WordPress filters.
	 */
	private function filter_saves() {
		add_filter( 'map_meta_cap', array( $this, 'deny_unfiltered_html' ), 10, 2 );
		kses_init();
		$this->assertNotFalse( has_filter( 'content_save_pre', 'wp_filter_post_kses' ) );
	}

	/**
	 * A user who manages the theme and has an author's rights over posts.
	 *
	 * @return int User ID.
	 */
	private function designer() {
		$user = self::factory()->user->create( array( 'role' => 'author' ) );
		get_userdata( $user )->add_cap( 'edit_theme_options' );

		return $user;
	}

	/**
	 * The theme write takes time. A save of the page made during it has to be found before
	 * the page is written, not written over with markup built from the older read.
	 */
	public function test_a_page_saved_while_the_pattern_was_being_written_is_not_written_over() {
		$landing = $this->landing_page();
		$page    = $landing['page'];
		$saved   = false;

		// Asked inside the write, once the pattern's file exists and before the post is saved.
		add_filter(
			'wp_revisions_to_keep',
			function ( $keep ) use ( &$saved, $page ) {
				global $wpdb;

				if ( ! $saved && array( 'card.php' ) === $this->pattern_files() ) {
					$saved = true;
					$wpdb->update( $wpdb->posts, array( 'post_content' => 'SOMEONE ELSE SAVED THIS' ), array( 'ID' => $page ) );
				}

				return $keep;
			}
		);

		$refused = $this->run_ability(
			'POST',
			'create-pattern-from-page',
			array(
				'postId' => $page,
				'title'  => 'Card',
				'blocks' => $landing['card'],
			)
		);
		clean_post_cache( $page );

		$this->assertTrue( $saved, 'the other save happened during the call' );
		$this->assertSame( 409, $refused->get_status(), (string) wp_json_encode( $refused->get_data() ) );
		$this->assertSame( 'pb_page_changed', $refused->get_data()['code'] );
		$this->assertSame( hash( 'sha256', 'SOMEONE ELSE SAVED THIS' ), $refused->get_data()['data']['currentHash'] );
		$this->assertStringContainsString( 'get-page-blocks', $refused->get_data()['message'] );
		$this->assertSame( 'SOMEONE ELSE SAVED THIS', get_post( $page )->post_content );
		$this->assertSame( array(), $this->pattern_files(), 'the pattern written for the page is removed again' );
	}

	public function test_an_exception_during_the_page_save_leaves_no_pattern_behind() {
		$landing = $this->landing_page();
		$this->filter_saves();
		add_action(
			'pre_post_update',
			static function () {
				throw new RuntimeException( 'A plugin fell over.' );
			}
		);

		$data = $this->assertRefused( $landing, array( 'blocks' => $landing['card'] ), 'pb_page_not_updated', 500 );

		$this->assertStringContainsString( 'has been removed again', $data['message'] );
		$this->assertStringNotContainsString( 'fell over', $data['message'], 'what a plugin threw is not passed on' );
		$this->assertNotFalse( has_filter( 'content_save_pre', 'wp_filter_post_kses' ), 'the filters are back on' );
	}

	/**
	 * A fragment copied with other whitespace used to be searched for with one pattern built
	 * from all of it, which stops compiling at a few tens of kilobytes.
	 */
	public function test_a_long_fragment_with_other_whitespace_is_found() {
		$blocks = array();
		for ( $index = 0; $index < 1500; $index++ ) {
			$blocks[] = $this->group( $this->paragraph( str_repeat( 'word' . $index . ' ', 12 ) ), ' {"style":{"spacing":{"padding":{"top":"' . $index . 'px"}}}}' );
		}
		$content  = implode( "\n\n", $blocks );
		$taken    = implode( "\n\n", array_slice( $blocks, 200, 1000 ) );
		$fragment = "\n" . str_replace( array( "\n\n", "\n" ), array( "\n", "\r\n\t" ), $taken ) . "  \n";
		$this->assertGreaterThan( 200000, strlen( $fragment ) );
		$this->assertStringNotContainsString( $fragment, $content );

		$selection = Pattern_Builder_Page_Blocks::select( $content, $fragment );
		$this->assertNotWPError( $selection );
		$this->assertCount( 1000, $selection['blocks'] );
		$this->assertSame( $taken, $selection['content'] );
		$this->assertSame( strpos( $content, $taken ), $selection['start'] );

		$page = $this->page( $content );
		$made = $this->execute(
			'create-pattern-from-page',
			array(
				'postId' => $page,
				'title'  => 'A thousand',
				'blocks' => $fragment,
			)
		);
		$this->assertNotWPError( $made );
		$this->assertSame( 1000, $made['replaced'] );
		$this->assertSame(
			str_replace( $taken, '<!-- wp:pattern {"slug":"pb-template-test/a-thousand"} /-->', $content ),
			get_post( $page )->post_content
		);

		// update-pattern's edits share the search.
		$edited = \TwentyBellows\PatternBuilder\Pattern_Builder_Abilities::apply_edits(
			$content,
			array(
				array(
					'old' => $fragment,
					'new' => 'GONE',
				),
			)
		);
		$this->assertSame( str_replace( $taken, 'GONE', $content ), $edited );
	}

	public function test_the_search_with_other_whitespace_finds_what_the_pattern_it_replaced_found() {
		$markup = "a  b\n\tc a b c\n\na\nb c";
		$search = array( '\TwentyBellows\PatternBuilder\Pattern_Builder_Abilities', 'fragment_matches' );

		$this->assertSame( array( array( 0, 7 ), array( 8, 5 ), array( 15, 5 ) ), $search( $markup, "a b\nc" ) );
		$this->assertSame( array( array( 3, 4 ), array( 10, 3 ), array( 17, 3 ) ), $search( $markup, "b\n \n c" ), 'a match begins and ends on the fragment, inside the markup' );
		$this->assertSame( array( array( 1, 5 ) ), $search( 'xa  bcx', 'a bc' ), 'and inside words' );
		$this->assertSame( array( array( 8, 5 ) ), $search( $markup, 'a b c' ), 'exactly, when it is there exactly' );
		$this->assertSame( array(), $search( $markup, 'a c' ) );
		$this->assertSame( array(), $search( $markup, 'ab' ), 'whitespace stands for whitespace, never for none' );
		$this->assertSame( array(), $search( $markup, " \n " ) );
		$this->assertSame( array( array( 0, 2 ) ), $search( 'xxx', 'xx' ), 'an edit replaces matches that do not overlap' );
		$this->assertSame( array( array( 0, 2 ), array( 1, 2 ) ), $search( 'xxx', 'xx', true ) );
	}

	public function test_two_of_three_identical_blocks_are_ambiguous() {
		$same    = $this->paragraph( 'Same' );
		$content = $same . "\n\n" . $same . "\n\n" . $same;
		$landing = array(
			'page'    => $this->page( $content ),
			'content' => $content,
		);

		$data = $this->assertRefused( $landing, array( 'blocks' => $same . "\n\n" . $same ), 'pb_blocks_ambiguous', 400 );
		$this->assertSame( array( 1, 5 ), $data['data']['lines'] );

		// And with other whitespace than the page holds.
		$this->assertRefused( $landing, array( 'blocks' => $same . "\n" . $same ), 'pb_blocks_ambiguous', 400 );
	}

	public function test_someone_elses_user_pattern_is_not_renamed_or_updated_by_someone_who_may_not_edit_it() {
		$markup = '<!-- wp:paragraph {"x":"a \u0026 b"} -->' . "\n<p>Theirs</p>\n<!-- /wp:paragraph -->";
		$block  = self::factory()->post->create(
			array(
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_author'  => self::factory()->user->create( array( 'role' => 'editor' ) ),
				'post_title'   => 'Theirs',
				'post_content' => wp_slash( $markup ),
			)
		);
		wp_set_current_user( $this->designer() );
		$this->assertTrue( current_user_can( 'edit_theme_options' ) );
		$this->assertFalse( current_user_can( 'edit_post', $block ) );

		$calls = array(
			'a rename' => array( 'title' => 'Mine now' ),
			'content'  => array( 'content' => $this->paragraph( 'Overwritten' ) ),
			'edits'    => array(
				'expectedHash' => 'anything',
				'edits'        => array(
					array(
						'old' => 'Theirs',
						'new' => 'Mine',
					),
				),
			),
		);

		foreach ( $calls as $what => $input ) {
			$refused = $this->run_ability( 'POST', 'update-pattern', array_merge( array( 'id' => $block ), $input ) );

			$this->assertSame( 403, $refused->get_status(), $what . ' ' . wp_json_encode( $refused->get_data() ) );
			$this->assertSame( 'insufficient_permissions', $refused->get_data()['code'], $what );
		}

		$this->assertSame( 'Theirs', get_post( $block )->post_title );
		$this->assertSame( $markup, get_post( $block )->post_content );

		// Their own they may change.
		$own = $this->user_pattern();
		wp_update_post(
			array(
				'ID'          => $own,
				'post_author' => get_current_user_id(),
			)
		);
		$this->assertNotWPError(
			$this->execute(
				'update-pattern',
				array(
					'id'    => $own,
					'title' => 'Mine',
				)
			)
		);
	}

	/**
	 * A save writes the whole row. For someone whose saves are filtered, that used to put
	 * the markup already there through the filters again, on a call that sent a title.
	 */
	public function test_a_rename_by_someone_whose_saves_are_filtered_leaves_the_markup_as_it_is() {
		$markup = '<!-- wp:html {"x":"a & b"} -->' . "\n" . '<div onclick="go()" style="position:fixed">a & b <script>go()</script></div>' . "\n" . '<!-- /wp:html -->';
		$block  = $this->user_pattern( $markup );
		$this->assertSame( $markup, get_post( $block )->post_content );
		$this->filter_saves();

		$renamed = $this->execute(
			'update-pattern',
			array(
				'id'    => $block,
				'title' => 'Renamed <script>alert(1)</script><em>well</em> \ "so"',
			)
		);

		$this->assertNotWPError( $renamed );
		$this->assertSame( $markup, get_post( $block )->post_content );
		$this->assertStringNotContainsString( '<script', get_post( $block )->post_title, 'the title is the caller\'s, and is filtered as theirs' );
		$this->assertStringEndsWith( '<em>well</em> \ "so"', get_post( $block )->post_title );
		$this->assertNotFalse( has_filter( 'content_save_pre', 'wp_filter_post_kses' ), 'the filters are back on' );
	}

	public function test_the_filters_lifted_for_a_write_are_put_back_as_they_were() {
		$references = '\TwentyBellows\PatternBuilder\Pattern_Builder_References';
		$is_on      = static function () {
			return false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		};
		$during     = null;
		$write      = static function () use ( &$during, $is_on ) {
			$during = $is_on();

			return 'written';
		};

		// An administrator's saves are not filtered, unless something has turned that on.
		$this->assertFalse( $is_on() );
		$this->assertSame( 'written', $references::unfiltered( $write ) );
		$this->assertFalse( $during );
		$this->assertFalse( $is_on(), 'off stays off' );

		kses_init_filters();
		$references::unfiltered( $write );
		$this->assertFalse( $during );
		$this->assertTrue( $is_on(), 'on comes back on, though this user may save unfiltered HTML' );

		try {
			$references::unfiltered(
				static function () {
					throw new RuntimeException( 'Thrown mid-write.' );
				}
			);
			$this->fail( 'The exception is the caller\'s to see.' );
		} catch ( RuntimeException $thrown ) {
			$this->assertTrue( $is_on(), 'and after an exception' );
		}

		// Through the ability, and through a conversion's rewrite of the posts that place a pattern.
		$landing = $this->landing_page();
		$made    = $this->execute(
			'create-pattern-from-page',
			array(
				'postId' => $landing['page'],
				'title'  => 'Card',
				'blocks' => $landing['card'],
			)
		);
		$this->assertNotWPError( $made );
		$this->assertTrue( $is_on() );

		$block     = $this->user_pattern();
		$repointed = $references::repoint_everywhere( 'slug:pb-template-test/card', 'ref:' . $block );
		$this->assertNotWPError( $repointed );
		$this->assertSame( array( $landing['page'] ), wp_list_pluck( $repointed['posts'], 'id' ) );
		$this->assertStringContainsString( '<!-- wp:block {"ref":' . $block . '} /-->', get_post( $landing['page'] )->post_content );
		$this->assertTrue( $is_on() );

		kses_remove_filters();
		$repointed = $references::repoint_everywhere( 'ref:' . $block, 'slug:pb-template-test/card' );
		$this->assertNotWPError( $repointed );
		$this->assertFalse( $is_on() );
	}

	public function test_a_site_that_keeps_one_revision_is_not_told_the_post_keeps_none() {
		$landing = $this->landing_page();
		add_filter(
			'wp_revisions_to_keep',
			static function () {
				return 1;
			}
		);

		$made = $this->execute(
			'create-pattern-from-page',
			array(
				'postId' => $landing['page'],
				'title'  => 'Card',
				'blocks' => $landing['card'],
			)
		);

		$this->assertNotWPError( $made );
		$this->assertNull( $made['post']['previousRevision'] );
		$this->assertStringContainsString( 'keeps too few revisions', $made['note'] );
		$this->assertStringNotContainsString( 'keeps no revisions', $made['note'] );
		foreach ( wp_get_post_revisions( $landing['page'] ) as $revision ) {
			$this->assertNotSame( $landing['content'], $revision->post_content, 'and it is true: no revision holds what the page held' );
		}
	}

	public function test_a_post_type_locked_to_its_template_takes_no_pattern() {
		register_post_type(
			'pb_locked',
			array(
				'public'        => true,
				'show_in_rest'  => true,
				'supports'      => array( 'editor', 'title' ),
				'template'      => array( array( 'core/group' ) ),
				'template_lock' => 'all',
			)
		);
		$landing = $this->landing_page();
		set_post_type( $landing['page'], 'pb_locked' );

		$data = $this->assertRefused( $landing, array( 'blocks' => $landing['card'] ), 'pb_pattern_not_allowed_here', 400 );
		$this->assertStringContainsString( 'pb_locked', $data['message'] );

		// Inside a container that lifts the lock, the blocks are free again.
		$free    = $this->group( $this->paragraph( 'Free' ) . "\n\n" . $this->paragraph( 'Also free' ), ' {"templateLock":false}' );
		$content = $this->paragraph( 'Intro' ) . "\n\n" . $free;
		$page    = $this->page( $content, array( 'post_type' => 'pb_locked' ) );
		$made    = $this->execute(
			'create-pattern-from-page',
			array(
				'postId' => $page,
				'title'  => 'Free line',
				'blocks' => $this->paragraph( 'Free' ),
			)
		);
		$this->assertNotWPError( $made );
	}

	public function test_an_answer_that_names_unregistered_categories_declares_them() {
		foreach ( array( 'create-pattern', 'update-pattern', 'copy-plugin-pattern', 'create-pattern-from-page' ) as $ability ) {
			$properties = wp_get_ability( 'pattern-builder/' . $ability )->get_output_schema()['properties'];

			$this->assertSame( 'array', $properties['unregisteredCategories']['type'], $ability );
		}

		$landing = $this->landing_page();
		$made    = $this->execute(
			'create-pattern-from-page',
			array(
				'postId'     => $landing['page'],
				'title'      => 'Card',
				'blocks'     => $landing['card'],
				'categories' => array( 'nobody-registered-this' ),
			)
		);

		$this->assertSame( array( 'nobody-registered-this' ), $made['unregisteredCategories'] );
		$this->assertStringContainsString( 'nobody-registered-this', $made['note'] );
		$this->assertDeclaredShape( 'create-pattern-from-page', $made );
	}

	public function test_an_update_with_no_edits_and_a_title_is_a_rename() {
		$pattern = $this->theme_pattern();
		$before  = file_get_contents( $pattern->filePath );

		$renamed = $this->execute(
			'update-pattern',
			array(
				'id'    => 'pb-template-test/hero',
				'title' => 'Renamed',
				'edits' => array(),
			)
		);

		$this->assertNotWPError( $renamed );
		$this->assertSame( str_replace( ' * Title: Hero', ' * Title: Renamed', $before ), file_get_contents( $pattern->filePath ) );

		// An empty content never reaches the callback: the schema asks for a character.
		$refused = $this->execute(
			'update-pattern',
			array(
				'id'      => 'pb-template-test/hero',
				'title'   => 'Again',
				'content' => '',
			)
		);
		$this->assertSame( 'ability_invalid_input', $refused->get_error_code() );
	}
}
