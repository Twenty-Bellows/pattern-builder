<?php
/**
 * The abilities as a client reaches them: through core's run route, where the request
 * method is chosen by an ability's annotations, a GET carries every value as a string,
 * and core prepares the input before the callback sees it and the answer after.
 *
 * The other ability tests call the callbacks in-process, which is none of that.
 *
 * @package PatternBuilder
 */

use TwentyBellows\PatternBuilder\Pattern_Builder_Abilities;

class Test_Abilities_Rest extends WP_UnitTestCase {
	const BASE = '/wp-abilities/v1/abilities/pattern-builder/';

	public function set_up() {
		parent::set_up();

		if ( ! function_exists( 'wp_register_ability' ) ) {
			$this->markTestSkipped( 'This WordPress has no Abilities API.' );
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		wp_clean_theme_json_cache();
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
	 * An answer as it is on the wire, where an empty PHP array is a list and nothing else.
	 *
	 * @param WP_REST_Response $response The response.
	 * @return mixed
	 */
	private function on_the_wire( $response ) {
		return json_decode( (string) wp_json_encode( $response->get_data() ) );
	}

	/**
	 * The method an ability's annotations select.
	 *
	 * @param WP_Ability $ability The ability.
	 * @return string
	 */
	private function method_for( $ability ) {
		$annotations = $ability->get_meta_item( 'annotations' );

		if ( ! empty( $annotations['readonly'] ) ) {
			return 'GET';
		}

		return ( ! empty( $annotations['destructive'] ) && ! empty( $annotations['idempotent'] ) ) ? 'DELETE' : 'POST';
	}

	public function test_each_ability_is_refused_on_every_method_but_its_own() {
		$methods = array();

		foreach ( wp_get_abilities() as $ability ) {
			if ( Pattern_Builder_Abilities::CATEGORY !== $ability->get_category() ) {
				continue;
			}

			$name             = substr( $ability->get_name(), strlen( 'pattern-builder/' ) );
			$methods[ $name ] = $this->method_for( $ability );

			foreach ( array_diff( array( 'GET', 'POST', 'DELETE' ), array( $methods[ $name ] ) ) as $wrong ) {
				$response = $this->run_ability( $wrong, $name );

				$this->assertSame( 405, $response->get_status(), $name . ' over ' . $wrong );
				$this->assertSame( 'rest_ability_invalid_method', $response->get_data()['code'] );
			}
		}

		$this->assertCount( 33, $methods );
		$this->assertSame( array( 'delete-template' ), array_keys( $methods, 'DELETE', true ) );
		$this->assertSame( 'POST', $methods['update-pattern'] );
		$this->assertSame( 'GET', $methods['list-collections'] );
	}

	/**
	 * Markup with what a careless hop between the request and the store would change: an
	 * escaped character in attribute JSON, a bare backslash, entities, and leading and
	 * trailing spaces.
	 *
	 * @param string $word A word to tell one version of the markup from another.
	 * @return string
	 */
	private function awkward_markup( $word ) {
		return '<!-- wp:group {"metadata":{"name":"Salt \u0026 pepper"},"layout":{"type":"constrained"}} -->' . "\n"
			. '<div class="wp-block-group"><!-- wp:paragraph -->' . "\n"
			. '<p>  A &amp; B &lt;c&gt; 100% C:\temp ' . $word . ' <em>emphasis</em> — “quoted” <br>x  </p>' . "\n"
			. '<!-- /wp:paragraph --></div>' . "\n"
			. '<!-- /wp:group -->';
	}

	/**
	 * Reads a pattern back over REST.
	 *
	 * @param int $id A user pattern's post ID.
	 * @return array The pattern.
	 */
	private function read_pattern( $id ) {
		$read = $this->run_ability( 'GET', 'get-pattern', array( 'id' => (string) $id ) );
		$this->assertSame( 200, $read->get_status() );

		return $read->get_data()['pattern'];
	}

	/**
	 * What is stored is what was sent. Core sanitizes input against the schema from 7.2,
	 * where a string format would rewrite markup, and a post is written from slashed data,
	 * where an unslashed write loses every backslash in the attribute JSON.
	 */
	public function test_a_user_pattern_is_stored_as_it_was_sent() {
		$this->assertStringContainsString( chr( 92 ) . 'u0026', $this->awkward_markup( '' ) );

		$created = $this->run_ability(
			'POST',
			'create-pattern',
			array(
				'title'       => 'Sent as it is',
				'source'      => 'user',
				'description' => 'A group holding one paragraph of awkward characters, kept in C:\temp, used to check that markup is stored exactly as it was sent.',
				'content'     => $this->awkward_markup( 'first' ),
			)
		);
		$this->assertSame( 200, $created->get_status(), (string) wp_json_encode( $created->get_data() ) );

		$id   = $created->get_data()['pattern']['id'];
		$read = $this->read_pattern( $id );
		$this->assertSame( $this->awkward_markup( 'first' ), $read['content'] );
		$this->assertStringContainsString( 'C:\temp', $read['description'] );

		$whole = $this->run_ability(
			'POST',
			'update-pattern',
			array(
				'id'           => (string) $id,
				'expectedHash' => $read['hash'],
				'content'      => $this->awkward_markup( 'second' ),
			)
		);
		$this->assertSame( 200, $whole->get_status(), (string) wp_json_encode( $whole->get_data() ) );
		$this->assertSame( $this->awkward_markup( 'second' ), $this->read_pattern( $id )['content'] );

		$edited = $this->run_ability(
			'POST',
			'update-pattern',
			array(
				'id'           => (string) $id,
				'expectedHash' => $whole->get_data()['pattern']['hash'],
				'edits'        => array(
					array(
						'old' => 'C:\temp second',
						'new' => 'C:\temp third',
					),
				),
			)
		);
		$this->assertSame( 200, $edited->get_status(), (string) wp_json_encode( $edited->get_data() ) );

		$read = $this->read_pattern( $id );
		$this->assertSame( $this->awkward_markup( 'third' ), $read['content'] );
		$this->assertStringContainsString( 'C:\temp', $read['description'] );
	}

	/**
	 * A query string carries every value as a string, so paging arrives as "1" and "2".
	 */
	public function test_numbers_sent_in_a_query_page_the_listing() {
		foreach ( array( 'One', 'Two', 'Three' ) as $title ) {
			self::factory()->post->create(
				array(
					'post_type'    => 'wp_block',
					'post_status'  => 'publish',
					'post_title'   => 'Paged ' . $title,
					'post_content' => "<!-- wp:paragraph -->\n<p>" . $title . "</p>\n<!-- /wp:paragraph -->",
				)
			);
		}

		$response = $this->run_ability(
			'GET',
			'list-patterns',
			array(
				'source'  => 'user',
				'search'  => 'Paged',
				'page'    => '1',
				'perPage' => '2',
			)
		);

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertCount( 2, $response->get_data()['patterns'] );
		$this->assertSame( 3, $response->get_data()['total'] );
	}

	/**
	 * "false" in a query is a non-empty string. From 7.2 core casts it to the boolean the
	 * schema declares before the callback reads it.
	 */
	public function test_false_sent_in_a_query_is_false() {
		if ( ! method_exists( 'WP_Ability', 'prepare_input' ) ) {
			$this->markTestSkipped( 'Core sanitizes ability input from WordPress 7.2.' );
		}

		$response = $this->run_ability(
			'GET',
			'list-block-types',
			array(
				'blocks'   => array( 'core/paragraph' ),
				'supports' => 'false',
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'core/paragraph', $response->get_data()['blocks'][0]['name'] );
		$this->assertArrayNotHasKey( 'supports', $response->get_data()['blocks'][0] );
	}

	/**
	 * `styles` is typed as an object with no properties declared, and its keys are block
	 * names, element names and states. Sanitizing against the schema must leave them be.
	 */
	public function test_a_styles_subtree_arrives_whole() {
		$response = $this->run_ability(
			'POST',
			'set-global-styles',
			array(
				'destination' => 'user',
				'styles'      => array(
					'elements' => array( 'link' => array( 'color' => array( 'text' => '#123456' ) ) ),
					'blocks'   => array( 'core/quote' => array( 'typography' => array( 'fontStyle' => 'italic' ) ) ),
				),
			)
		);

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame(
			array( 'elements.link.color.text', 'blocks.core/quote.typography.fontStyle' ),
			$response->get_data()['written']
		);
		$this->assertSame( array(), $response->get_data()['skipped'] );
	}

	/**
	 * The answer with nothing in it: `written` is declared an object and has to be `{}`.
	 */
	public function test_an_answer_that_wrote_nothing_keeps_its_declared_shape() {
		$input = array(
			'destination' => 'user',
			'tokens'      => array(
				array(
					'type'  => 'spacing',
					'slug'  => 'over-rest',
					'name'  => 'Over REST',
					'value' => '3.3rem',
				),
			),
		);

		$first = $this->on_the_wire( $this->run_ability( 'POST', 'add-design-tokens', $input ) );
		$this->assertNotEmpty( get_object_vars( $first->written ) );

		$second = $this->on_the_wire( $this->run_ability( 'POST', 'add-design-tokens', $input ) );
		$this->assertIsObject( $second->written );
		$this->assertSame( array(), get_object_vars( $second->written ) );
		$this->assertIsArray( $second->skipped );
		$this->assertCount( 1, $second->skipped );
	}

	public function test_input_the_schema_does_not_allow_is_refused_before_the_callback() {
		$cases = array(
			array( 'GET', 'list-patterns', array( 'source' => 'elsewhere' ) ),
			array( 'GET', 'list-patterns', array( 'perPage' => '0' ) ),
			array( 'GET', 'list-block-types', array( 'unknown' => '1' ) ),
			array( 'GET', 'get-pattern', array() ),
			array( 'POST', 'create-pattern', array( 'title' => 'No content' ) ),
			array( 'POST', 'add-design-tokens', array( 'tokens' => array( array( 'type' => 'color' ) ) ) ),
			array( 'POST', 'create-collection', array( 'name' => 'Bad slug', 'slug' => 'Not A Slug' ) ),
		);

		foreach ( $cases as $case ) {
			$response = $this->run_ability( $case[0], $case[1], $case[2] );

			$this->assertSame( 400, $response->get_status(), $case[1] . ' ' . wp_json_encode( $case[2] ) );
			$this->assertSame( 'ability_invalid_input', $response->get_data()['code'] );
		}
	}

	/**
	 * DELETE carries its input in the query, as GET does.
	 */
	public function test_a_delete_reads_its_input_from_the_query() {
		$response = $this->run_ability(
			'DELETE',
			'delete-template',
			array(
				'type' => 'template',
				'slug' => 'no-template-has-this-slug',
			)
		);

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'pb_template_not_found', $response->get_data()['code'] );
	}

	/**
	 * Every input of these two is optional, so a call with none has to get as far as the
	 * connection check, as it does over MCP, rather than be refused for having no input.
	 */
	public function test_a_cloud_read_with_no_input_reaches_the_connection_check() {
		foreach ( array( 'list-collections', 'search-cloud-patterns' ) as $ability ) {
			$response = $this->run_ability( 'GET', $ability );

			$this->assertSame( 401, $response->get_status(), $ability . ' ' . wp_json_encode( $response->get_data() ) );
			$this->assertSame( 'pattern_builder_not_connected', $response->get_data()['code'] );
		}
	}

	/**
	 * Disconnected, every cloud ability refuses the same way and writes nothing.
	 */
	public function test_every_cloud_ability_refuses_without_a_connection() {
		$calls = array(
			array( 'GET', 'list-collections', array( 'scope' => 'mine' ) ),
			array( 'GET', 'get-collection', array( 'owner' => '1', 'slug' => 'starter' ) ),
			array( 'GET', 'search-cloud-patterns', array( 'search' => 'hero' ) ),
			array( 'POST', 'install-collection', array( 'owner' => 1, 'slug' => 'starter' ) ),
			array( 'POST', 'install-cloud-pattern', array( 'id' => 12 ) ),
			array( 'POST', 'upload-pattern', array( 'title' => 'Up', 'content' => '<!-- wp:paragraph --><p>Up.</p><!-- /wp:paragraph -->' ) ),
			array( 'POST', 'create-collection', array( 'name' => 'Mine', 'slug' => 'mine-too' ) ),
		);

		foreach ( $calls as $call ) {
			$response = $this->run_ability( $call[0], $call[1], $call[2] );

			$this->assertSame( 401, $response->get_status(), $call[1] . ' ' . wp_json_encode( $response->get_data() ) );
			$this->assertSame( 'pattern_builder_not_connected', $response->get_data()['code'] );
		}
	}
}
