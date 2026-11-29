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
use TwentyBellows\PatternBuilder\Pattern_Builder_Cloud;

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
		remove_all_filters( 'pre_http_request' );
		delete_option( Pattern_Builder_Cloud::OPTION_COLLECTION_CATEGORIES );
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

		$this->assertCount( 37, $methods );
		$deletes = array_keys( $methods, 'DELETE', true );
		sort( $deletes );
		$this->assertSame( array( 'delete-pattern', 'delete-template' ), $deletes );
		$this->assertSame( 'POST', $methods['duplicate-pattern'] );
		$this->assertSame( 'POST', $methods['create-pattern-from-page'] );
		$this->assertSame( 'GET', $methods['get-page-blocks'] );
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
				'keywords'    => array( 'back\slash', 'plain' ),
			)
		);
		$this->assertSame( 200, $created->get_status(), (string) wp_json_encode( $created->get_data() ) );

		$id   = $created->get_data()['pattern']['id'];
		$read = $this->read_pattern( $id );
		$this->assertSame( $this->awkward_markup( 'first' ), $read['content'] );
		$this->assertSame( array( 'back\slash', 'plain' ), $read['keywords'] );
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
	 * "false" in a query is a non-empty string. Core hands it over as that string before
	 * 7.1, casts it over REST in 7.1 and for every caller from 7.2; the callback reads it as
	 * false on all of them.
	 */
	public function test_false_sent_in_a_query_is_false() {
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
		Pattern_Test_Case::need_global_styles_storage( $this );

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
		Pattern_Test_Case::need_global_styles_storage( $this );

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

	/**
	 * Asserts that every value the schema types as an object, or as a list, is one on the
	 * wire. PHP's own validation lets an empty list pass for an object.
	 *
	 * @param array  $schema The output schema, or part of it.
	 * @param mixed  $value  The value, decoded from the JSON a client receives.
	 * @param string $path   Where in the answer this is, for the failure message.
	 */
	private function assertMatchesShape( $schema, $value, $path ) {
		$types = isset( $schema['type'] ) ? (array) $schema['type'] : array();

		if ( null === $value && in_array( 'null', $types, true ) ) {
			return;
		}

		if ( in_array( 'object', $types, true ) && ! in_array( 'array', $types, true ) ) {
			$this->assertIsObject( $value, $path . ' should be an object' );

			foreach ( get_object_vars( $value ) as $key => $item ) {
				if ( isset( $schema['properties'][ $key ] ) ) {
					$this->assertMatchesShape( $schema['properties'][ $key ], $item, $path . '.' . $key );
				}
			}
		} elseif ( in_array( 'array', $types, true ) && ! in_array( 'object', $types, true ) ) {
			$this->assertIsArray( $value, $path . ' should be a list' );

			foreach ( $value as $index => $item ) {
				if ( isset( $schema['items'] ) ) {
					$this->assertMatchesShape( $schema['items'], $item, $path . '[' . $index . ']' );
				}
			}
		}
	}

	/**
	 * Creates a user pattern over REST and returns its id as the answer carries it.
	 *
	 * @param string $title The pattern's title.
	 * @return int
	 */
	private function create_user_pattern( $title ) {
		$created = $this->run_ability(
			'POST',
			'create-pattern',
			array(
				'title'       => $title,
				'source'      => 'user',
				'description' => 'A single paragraph used to check what an ability accepts as the id of a pattern it has just created.',
				'content'     => "<!-- wp:paragraph -->\n<p>First.</p>\n<!-- /wp:paragraph -->",
			)
		);
		$this->assertSame( 200, $created->get_status(), (string) wp_json_encode( $created->get_data() ) );

		return $created->get_data()['pattern']['id'];
	}

	/**
	 * A user pattern's id is its post ID, which the answers carry as a number. Handing it
	 * back as it came has to work: validation runs before any cast, on every version.
	 */
	public function test_a_user_pattern_s_id_is_accepted_as_the_number_it_is_returned_as() {
		$id = $this->create_user_pattern( 'Numbered' );
		$this->assertIsInt( $id );

		foreach ( array( 'get-pattern', 'render-pattern', 'list-pattern-usage' ) as $read ) {
			$result = wp_get_ability( 'pattern-builder/' . $read )->execute( array( 'id' => $id ) );
			$this->assertNotWPError( $result, $read );

			$result = wp_get_ability( 'pattern-builder/' . $read )->execute( array( 'id' => (string) $id ) );
			$this->assertNotWPError( $result, $read . ' given a string' );
		}

		$updated = $this->run_ability(
			'POST',
			'update-pattern',
			array(
				'id'      => $id,
				'content' => "<!-- wp:paragraph -->\n<p>Second.</p>\n<!-- /wp:paragraph -->",
			)
		);
		$this->assertSame( 200, $updated->get_status(), (string) wp_json_encode( $updated->get_data() ) );
		$this->assertTrue( $updated->get_data()['changed'] );
		$this->assertStringContainsString( 'Second.', get_post( $id )->post_content );

		foreach ( array( array( 'id' => '' ), array( 'id' => 1.5 ), array( 'id' => true ), array( 'id' => array( $id ) ) ) as $bad ) {
			$refused = wp_get_ability( 'pattern-builder/get-pattern' )->execute( $bad );
			$this->assertWPError( $refused, (string) wp_json_encode( $bad ) );
			$this->assertSame( 'ability_invalid_input', $refused->get_error_code() );
		}
	}

	/**
	 * A font weight is a number to anyone but CSS, so a list of numbers is taken too.
	 */
	public function test_font_weights_are_accepted_as_numbers() {
		$ability = wp_get_ability( 'pattern-builder/add-font' );

		$this->assertTrue(
			$ability->validate_input(
				array(
					'family'  => 'Inter',
					'weights' => array( 400, '700' ),
				)
			)
		);
		$this->assertWPError(
			$ability->validate_input(
				array(
					'family'  => 'Inter',
					'weights' => array( true ),
				)
			)
		);
	}

	/**
	 * An ability that takes nothing still declares an input, or core refuses a client that
	 * sends an empty one.
	 */
	public function test_an_ability_that_takes_nothing_accepts_an_empty_input() {
		foreach ( array( 'get-design-system', 'get-validator', 'get-editor-scripts' ) as $ability ) {
			$this->assertSame( 200, $this->run_ability( 'GET', $ability )->get_status(), $ability . ' with no input' );
			$this->assertSame( 200, $this->run_ability( 'GET', $ability, '' )->get_status(), $ability . ' with ?input=' );
			$this->assertNotWPError( wp_get_ability( 'pattern-builder/' . $ability )->execute( array() ), $ability . ' given {}' );

			// An empty PHP array of properties is a list in the JSON core's listing serves.
			$this->assertArrayNotHasKey( 'properties', wp_get_ability( 'pattern-builder/' . $ability )->get_input_schema(), $ability );
		}
	}

	/**
	 * Connects the current user to the cloud and answers the service's routes from a table.
	 *
	 * @return array[] The requests the service saw, by reference.
	 */
	private function &connect_to_a_mocked_service() {
		update_user_meta( get_current_user_id(), Pattern_Builder_Cloud::META_TOKEN, 'pbwp_test-token' );
		update_user_meta(
			get_current_user_id(),
			Pattern_Builder_Cloud::META_ACCOUNT,
			array(
				'id'     => 7,
				'name'   => 'Tester',
				'handle' => 'studio',
			)
		);

		$collection = array(
			'id'         => 31,
			'owner'      => 2,
			'slug'       => 'starter-sections',
			'title'      => 'Starter Sections',
			'visibility' => 'public',
			'personal'   => false,
			'count'      => 1,
		);
		$personal   = array(
			'id'        => 9,
			'owner'     => 7,
			'slug'      => 'personal',
			'title'     => 'Personal',
			'namespace' => 'studio/personal',
			'personal'  => true,
		);
		$uploaded   = array(
			'id'         => 42,
			'title'      => 'Fresh',
			'slug'       => 'fresh',
			'namespace'  => 'studio/personal/fresh',
			'collection' => $personal,
		);
		$summary    = array(
			'id'         => 101,
			'title'      => 'Bold Hero',
			'namespace'  => 'studio-b/starter-sections/bold-hero',
			'collection' => $collection,
		);
		$answers    = array(
			'GET /directory/collections'                    => array(
				'items' => array( $collection ),
				'total' => 1,
				'pages' => 1,
			),
			'GET /library/collections'                      => array( $personal ),
			'POST /library/collections'                     => array(
				'id'         => 32,
				'slug'       => 'quiet',
				'title'      => 'Quiet',
				'visibility' => 'private',
			),
			'GET /directory/collections/2/starter-sections' => array_merge( $collection, array( 'patterns' => array( $summary ) ) ),
			'GET /directory/patterns'                       => array(
				'items' => array( $summary ),
				'total' => 1,
				'pages' => 1,
			),
			'GET /directory/patterns/101'                   => $summary,
			'POST /directory/patterns/101/download'         => array(
				'format'    => 'pbp/1',
				'title'     => 'Bold Hero',
				'slug'      => 'bold-hero',
				'namespace' => 'studio-b/starter-sections/bold-hero',
				'content'   => '<!-- wp:paragraph --><p>Bold Hero</p><!-- /wp:paragraph -->',
				'assets'    => array(),
				'tokens'    => array(),
			),
		);
		$seen       = array();

		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $answers, $uploaded, &$seen ) {
				$query = array();
				wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
				if ( empty( $query['rest_route'] ) || 0 !== strpos( $query['rest_route'], '/pbwp/v1' ) ) {
					return $pre;
				}

				$key    = ( isset( $args['method'] ) ? $args['method'] : 'GET' ) . ' ' . substr( $query['rest_route'], strlen( '/pbwp/v1' ) );
				$seen[] = $key;

				if ( isset( $answers[ $key ] ) ) {
					$body = $answers[ $key ];
				} else {
					$body = false !== strpos( $key, '/library/patterns' ) ? $uploaded : array();
				}

				return array(
					'headers'  => array(),
					'response' => array( 'code' => 200 ),
					'body'     => wp_json_encode( $body ),
				);
			},
			10,
			3
		);

		return $seen;
	}

	/**
	 * Each cloud ability, connected, answering in the shape it declares: once through the
	 * REST run route and once through execute(), which is what MCP calls and where nothing
	 * turns an empty array into an object afterwards.
	 */
	public function test_every_cloud_ability_answers_in_its_declared_shape_when_connected() {
		$seen  = &$this->connect_to_a_mocked_service();
		$local = $this->create_user_pattern( 'Local to upload' );
		$paragraph = '<!-- wp:paragraph --><p>Fresh</p><!-- /wp:paragraph -->';

		$calls = array(
			array( 'GET', 'list-collections', null ),
			array( 'GET', 'list-collections', array( 'scope' => 'mine' ) ),
			array( 'GET', 'get-collection', array( 'owner' => '2', 'slug' => 'starter-sections' ) ),
			array( 'GET', 'search-cloud-patterns', null ),
			array( 'GET', 'search-cloud-patterns', array( 'search' => 'hero', 'collection' => '2/starter-sections', 'page' => '1' ) ),
			array( 'POST', 'install-cloud-pattern', array( 'id' => 101, 'destination' => 'user', 'tokens' => 'skip' ) ),
			array( 'POST', 'install-collection', array( 'owner' => 2, 'slug' => 'starter-sections', 'destination' => 'user', 'tokens' => 'skip' ) ),
			array( 'POST', 'upload-pattern', array( 'title' => 'Fresh', 'content' => $paragraph ) ),
			array( 'POST', 'upload-pattern', array( 'id' => $local ) ),
			array( 'POST', 'upload-pattern', array( 'id' => (string) $local, 'collection' => 'personal' ) ),
			array( 'POST', 'create-collection', array( 'name' => 'Quiet', 'slug' => 'quiet', 'description' => 'Mine.' ) ),
		);

		$called = array();
		foreach ( $calls as $call ) {
			list( $method, $name, $input ) = $call;
			$ability  = wp_get_ability( 'pattern-builder/' . $name );
			$label    = $name . ' ' . wp_json_encode( $input );
			$called[] = $name;

			$response = $this->run_ability( $method, $name, $input );
			$this->assertSame( 200, $response->get_status(), $label . ' over REST: ' . wp_json_encode( $response->get_data() ) );
			$this->assertMatchesShape( $ability->get_output_schema(), $this->on_the_wire( $response ), $name . ' over REST' );

			$direct = $ability->execute( $input );
			$this->assertNotWPError( $direct, $label . ' through execute()' );

			if ( 'install-cloud-pattern' === $name ) {
				$this->assertSame( 'wp_block', get_post_type( $direct['pattern']['id'] ), $label );
				$this->assertSame( 'Bold Hero', get_post( $direct['pattern']['id'] )->post_title );
			}
			if ( 'upload-pattern' === $name ) {
				$this->assertSame( 'studio/personal/fresh', $direct['pattern']['namespace'], $label );
				$this->assertSame( 'wp_block', get_post_type( $direct['local']['id'] ), $label );
			}
			if ( 'create-collection' === $name ) {
				$this->assertSame( 'quiet', $direct['collection']['slug'] );
			}
			$this->assertMatchesShape( $ability->get_output_schema(), json_decode( (string) wp_json_encode( $direct ) ), $name . ' through execute()' );
		}

		$this->assertCount( 7, array_unique( $called ) );
		$this->assertContains( 'GET /directory/collections', $seen );
		$this->assertContains( 'GET /library/collections', $seen );
		$this->assertContains( 'POST /library/collections', $seen );
		$this->assertContains( 'POST /directory/patterns/101/download', $seen );
		$this->assertNotEmpty( preg_grep( '#^POST /library/patterns#', $seen ) );
	}

	/**
	 * A call with no input is given an empty object, so it gets the ability's own answer:
	 * what to send, or which property is missing, rather than "input is not an object".
	 * Every ability declares that default.
	 */
	public function test_a_bare_call_gets_the_ability_s_own_answer() {
		$this->connect_to_a_mocked_service();

		foreach ( wp_get_abilities() as $ability ) {
			if ( Pattern_Builder_Abilities::CATEGORY === $ability->get_category() ) {
				$this->assertSame( array(), $ability->get_input_schema()['default'] ?? null, $ability->get_name() );
			}
		}

		foreach ( array( 'GET' => 'get-collection', 'POST' => 'upload-pattern' ) as $method => $ability ) {
			$response = $this->run_ability( $method, $ability );

			$this->assertSame( 400, $response->get_status(), $ability );
			$this->assertSame( 'pattern_builder_bad_request', $response->get_data()['code'], $ability );
		}

		foreach ( array( 'install-collection' => 'owner', 'install-cloud-pattern' => 'id', 'create-collection' => 'name', 'create-pattern' => 'title', 'create-template' => 'type' ) as $ability => $missing ) {
			$response = $this->run_ability( 'POST', $ability );

			$this->assertSame( 400, $response->get_status(), $ability );
			$this->assertSame( 'ability_invalid_input', $response->get_data()['code'], $ability );
			$this->assertStringContainsString( $missing . ' is a required property', $response->get_data()['message'], $ability );
		}
	}
}
