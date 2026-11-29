<?php
/**
 * What names a row of this site's database is removed from every theme pattern write.
 *
 * @package PatternBuilder
 */

use TwentyBellows\PatternBuilder\Abstract_Pattern;
use TwentyBellows\PatternBuilder\Pattern_Builder_Abilities;
use TwentyBellows\PatternBuilder\Pattern_Builder_Cloud_Porter;
use TwentyBellows\PatternBuilder\Pattern_Builder_Site_Data;
use TwentyBellows\PatternBuilder\Pattern_File_Store;

class Test_Site_Data extends Pattern_Test_Case {

	/**
	 * An image as the editor saves one from the media library.
	 */
	const IMAGE = "<!-- wp:image {\"id\":12,\"sizeSlug\":\"large\",\"linkDestination\":\"none\"} -->\n<figure class=\"wp-block-image size-large\"><img src=\"https://images.example.com/photo.jpg\" alt=\"\" class=\"wp-image-12\"/></figure>\n<!-- /wp:image -->";

	/**
	 * The same image once the write has been through it.
	 */
	const IMAGE_STRIPPED = "<!-- wp:image {\"sizeSlug\":\"large\",\"linkDestination\":\"none\"} -->\n<figure class=\"wp-block-image size-large\"><img src=\"https://images.example.com/photo.jpg\" alt=\"\"/></figure>\n<!-- /wp:image -->";

	/**
	 * The active theme's directory: one the test built, never the suite's fixture theme.
	 *
	 * @var string
	 */
	private $theme_dir = '';

	/**
	 * The store under test.
	 *
	 * @var Pattern_File_Store
	 */
	private $store;

	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->theme_dir = $this->use_a_template_theme();
		mkdir( $this->theme_dir . '/patterns' );
		$this->store = new Pattern_File_Store();
	}

	public function tear_down() {
		remove_all_filters( 'file_mod_allowed' );
		parent::tear_down();
	}

	/**
	 * The cases the JavaScript suite checks against each block's own save().
	 *
	 * @return array[]
	 */
	private function cases() {
		$cases = json_decode( (string) file_get_contents( __DIR__ . '/fixtures/site-data-cases.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test fixture.

		$this->assertIsArray( $cases, 'The site data cases did not parse.' );

		return $cases;
	}

	/**
	 * What a removal reads as in the fixture: the block, the attribute, and `!` when the
	 * block can show something else without it.
	 *
	 * @param array[] $removed What strip() reported.
	 * @return string[]
	 */
	private function as_written( array $removed ) {
		return array_map(
			static function ( $entry ) {
				return $entry['block'] . ' ' . $entry['attribute'] . ( $entry['changesDisplay'] ? ' !' : '' );
			},
			$removed
		);
	}

	/**
	 * The text of a pattern file the theme now has.
	 *
	 * @param string $file File name under patterns/.
	 * @return string
	 */
	private function written( $file ) {
		$this->assertFileExists( $this->theme_dir . '/patterns/' . $file );

		return (string) file_get_contents( $this->theme_dir . '/patterns/' . $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test output.
	}

	/**
	 * Write a pattern file by hand, as a theme author or an earlier release would have.
	 *
	 * @param string $slug Bare slug.
	 * @param string $content Markup.
	 * @return string The pattern's name.
	 */
	private function hand_written( $slug, $content ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test setup.
		file_put_contents(
			$this->theme_dir . '/patterns/' . $slug . '.php',
			"<?php\n/**\n * Title: By hand\n * Slug: pb-template-test/" . $slug . "\n */\n?>\n" . $content . "\n"
		);

		return 'pb-template-test/' . $slug;
	}

	/**
	 * A site pattern.
	 *
	 * @param string $title Its title.
	 * @param string $content Its markup.
	 * @return int Post ID.
	 */
	private function site_pattern( $title, $content = '<!-- wp:paragraph --><p>Kept on the site</p><!-- /wp:paragraph -->' ) {
		return self::factory()->post->create(
			array(
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_title'   => $title,
				'post_content' => $content,
			)
		);
	}

	/**
	 * Dispatch a request with a JSON-like body.
	 *
	 * @param string $method HTTP method.
	 * @param string $route Route.
	 * @param array  $params Body parameters.
	 * @return WP_REST_Response
	 */
	private function dispatch( $method, $route, array $params = array() ) {
		$request = new WP_REST_Request( $method, $route );
		$request->set_body_params( $params );

		return rest_get_server()->dispatch( $request );
	}

	// The stripping itself.

	/**
	 * Block by block: exactly this markup in, exactly that markup out.
	 */
	public function test_each_case_is_stripped_to_exactly_what_the_fixture_says() {
		foreach ( $this->cases() as $case ) {
			$result = Pattern_Builder_Site_Data::strip( $case['before'] );

			$this->assertSame( $case['after'], $result['content'], $case['name'] );
			$this->assertSame( $case['removed'], $this->as_written( $result['removed'] ), $case['name'] );
		}
	}

	public function test_stripping_twice_changes_nothing_more() {
		foreach ( $this->cases() as $case ) {
			$again = Pattern_Builder_Site_Data::strip( $case['after'] );

			$this->assertSame( $case['after'], $again['content'], $case['name'] );
			$this->assertSame( array(), $again['removed'], $case['name'] );
		}
	}

	public function test_no_case_keeps_an_attachment_class_or_a_row_id() {
		foreach ( $this->cases() as $case ) {
			$this->assertDoesNotMatchRegularExpression( '/wp-image-\d|data-id=|"(?:id|mediaId|ref|userId|parentPageID|selectedAuthor)":/', $case['after'], $case['name'] );
		}
	}

	/**
	 * What a place fills a synced pattern's slots with is the page's own content, and a
	 * binding is how a block finds its value: neither names a row.
	 */
	public function test_a_reference_keeps_its_slug_and_its_overrides_and_a_block_its_bindings() {
		$markup = '<!-- wp:pattern {"slug":"pb-template-test/card","content":{"Title":{"content":"Mine"},"Photo":{"url":"https://images.example.com/a.jpg","id":7}}} /-->'
			. '<!-- wp:paragraph {"metadata":{"name":"Price","bindings":{"content":{"source":"core/post-meta","args":{"key":"price"}}}}} --><p></p><!-- /wp:paragraph -->'
			. '<!-- wp:template-part {"slug":"header","theme":"pb-template-test"} /-->'
			. '<!-- wp:query {"queryId":4,"query":{"perPage":3,"postType":"post","inherit":true,"exclude":[],"author":""}} --><div class="wp-block-query"></div><!-- /wp:query -->';

		$result = Pattern_Builder_Site_Data::strip( $markup );

		$this->assertSame( $markup, $result['content'] );
		$this->assertSame( array(), $result['removed'] );
	}

	/**
	 * An attribute that is an empty object has to stay one: written back as a list it is a
	 * different value to the block.
	 */
	public function test_an_empty_object_is_written_back_as_an_object() {
		$result = Pattern_Builder_Site_Data::strip( '<!-- wp:cover {"id":3,"style":{},"layout":{"type":"constrained"}} --><div class="wp-block-cover"></div><!-- /wp:cover -->' );

		$this->assertStringContainsString( '<!-- wp:cover {"style":{},"layout":{"type":"constrained"}} -->', $result['content'] );
	}

	public function test_a_block_left_with_no_attributes_keeps_its_shape() {
		$result = Pattern_Builder_Site_Data::strip( '<!-- wp:navigation {"ref":40} /--><!-- wp:acme/menu {"style":{"background":{"backgroundImage":{"id":4}}}} --><!-- /wp:acme/menu -->' );

		$this->assertSame( '<!-- wp:navigation /--><!-- wp:acme/menu {"style":{"background":{"backgroundImage":{}}}} --><!-- /wp:acme/menu -->', $result['content'] );
	}

	/**
	 * Only what can show something else is worth a sentence, and each kind of block once.
	 */
	public function test_messages_speak_only_of_what_can_change_what_shows() {
		$result = Pattern_Builder_Site_Data::strip(
			self::IMAGE
			. '<!-- wp:navigation {"ref":40} /--><!-- wp:navigation {"ref":41} /-->'
			. '<!-- wp:query {"query":{"taxQuery":{"category":[4]},"author":"2"}} --><div class="wp-block-query"></div><!-- /wp:query -->'
		);

		$messages = Pattern_Builder_Site_Data::messages( $result['removed'] );

		$this->assertCount( 2, $messages );
		$this->assertStringContainsString( 'Navigation', $messages[0] );
		$this->assertStringContainsString( 'Query Loop', $messages[1] );
		$this->assertSame( array(), Pattern_Builder_Site_Data::messages( Pattern_Builder_Site_Data::strip( self::IMAGE )['removed'] ) );
	}

	public function test_site_pattern_references_are_found_once_each_in_order() {
		$markup = '<!-- wp:block {"ref":9} /--><!-- wp:group --><div class="wp-block-group"><!-- wp:block {"ref":4,"content":{"Title":{"content":"x"}}} /--><!-- wp:core/block {"ref":9} /--></div><!-- /wp:group --><!-- wp:pattern {"slug":"a/b"} /-->';

		$this->assertSame( array( 9, 4 ), Pattern_Builder_Site_Data::site_pattern_references( $markup ) );
		$this->assertSame( array(), Pattern_Builder_Site_Data::site_pattern_references( '<!-- wp:blockquote {"ref":3} --><!-- /wp:blockquote -->' ) );
	}

	// The cloud export shares it, and reads as it did.

	/**
	 * The export removes the attachment and nothing else, and its bytes are the ones it
	 * wrote before the code moved: the service holds packages written this way.
	 */
	public function test_the_cloud_export_removes_what_it_always_did_and_no_more() {
		$markup = '<!-- wp:image {"id":12,"sizeSlug":"large"} --><figure class="wp-block-image size-large"><img src="x.jpg" alt="" class="wp-image-12"/></figure><!-- /wp:image -->'
			. '<!-- wp:media-text {"mediaId":12,"mediaType":"image"} --><div class="wp-block-media-text"><figure class="wp-block-media-text__media"><img src="x.jpg" alt="" class="wp-image-12 size-full"/></figure></div><!-- /wp:media-text -->'
			. '<!-- wp:video {"id":14} --><figure class="wp-block-video"></figure><!-- /wp:video -->'
			. '<!-- wp:gallery {"ids":[1,2],"linkTo":"none"} --><figure class="wp-block-gallery"><img data-id="1" src="y.jpg"/></figure><!-- /wp:gallery -->'
			. '<!-- wp:navigation {"ref":40} /-->'
			. '<!-- wp:query {"queryId":3,"query":{"author":"2"}} --><div class="wp-block-query"></div><!-- /wp:query -->';

		$expected = '<!-- wp:image {"sizeSlug":"large"} --><figure class="wp-block-image size-large"><img src="x.jpg" alt=""/></figure><!-- /wp:image -->'
			. '<!-- wp:media-text {"mediaType":"image"} --><div class="wp-block-media-text"><figure class="wp-block-media-text__media"><img src="x.jpg" alt="" class=" size-full"/></figure></div><!-- /wp:media-text -->'
			. '<!-- wp:video --><figure class="wp-block-video"></figure><!-- /wp:video -->'
			. '<!-- wp:gallery {"linkTo":"none"} --><figure class="wp-block-gallery"><img src="y.jpg"/></figure><!-- /wp:gallery -->'
			. '<!-- wp:navigation {"ref":40} /-->'
			. '<!-- wp:query {"queryId":3,"query":{"author":"2"}} --><div class="wp-block-query"></div><!-- /wp:query -->';

		$this->assertSame( $expected, Pattern_Builder_Site_Data::strip_attachment_identity( $markup ) );

		$post_id = $this->site_pattern( 'Exported', $markup );
		$package = ( new Pattern_Builder_Cloud_Porter() )->export_local( 'user', $post_id );

		$this->assertNotWPError( $package );
		$this->assertSame( $expected, $package['pbp']['content'] );
	}

	// Every door a theme pattern is written through.

	public function test_a_new_theme_pattern_is_written_without_them_and_says_what_went() {
		$removed = null;
		$saved   = $this->store->update_theme_pattern(
			new Abstract_Pattern(
				array(
					'title'   => 'Pictured',
					'name'    => 'pictured',
					'content' => self::IMAGE . "\n\n" . '<!-- wp:navigation {"ref":40} /-->',
				)
			),
			array(),
			$removed
		);

		$this->assertNotWPError( $saved );
		$this->assertStringContainsString( self::IMAGE_STRIPPED, $this->written( 'pictured.php' ) );
		$this->assertStringContainsString( '<!-- wp:navigation /-->', $this->written( 'pictured.php' ) );
		$this->assertSame( array( 'core/image id', 'core/navigation ref !' ), $this->as_written( $removed ) );
		$this->assertStringNotContainsString( 'wp-image-', $saved->content );
	}

	/**
	 * A file that already holds them, from an earlier release or written by hand, loses them
	 * the next time it is saved, as an editor save does it.
	 */
	public function test_saving_an_existing_pattern_removes_what_its_file_held() {
		$name = $this->hand_written( 'old', self::IMAGE );

		$response = $this->dispatch( 'PUT', '/pattern-builder/v1/patterns/' . $name, array( 'content' => self::IMAGE . "\n\n<!-- wp:paragraph -->\n<p>Edited</p>\n<!-- /wp:paragraph -->" ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertStringContainsString( self::IMAGE_STRIPPED, $this->written( 'old.php' ) );
		$this->assertStringContainsString( 'Edited', $this->written( 'old.php' ) );
		$this->assertStringNotContainsString( 'wp-image-', $response->get_data()['content']['raw'] );
		// The record an editor keeps for a pattern is the pattern, with nothing about one save.
		$this->assertArrayNotHasKey( 'removed', $response->get_data() );
	}

	/**
	 * A rename changes one line of the file as text, and so removes nothing.
	 */
	public function test_a_rename_alone_leaves_the_file_as_it_was() {
		$name   = $this->hand_written( 'old', self::IMAGE );
		$before = $this->written( 'old.php' );

		$response = $this->dispatch( 'PUT', '/pattern-builder/v1/patterns/' . $name, array( 'title' => 'Renamed' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( str_replace( 'Title: By hand', 'Title: Renamed', $before ), $this->written( 'old.php' ) );
	}

	public function test_a_create_request_answers_with_what_was_removed() {
		$response = $this->dispatch(
			'POST',
			'/pattern-builder/v1/patterns',
			array(
				'title'   => 'Latest News',
				'synced'  => true,
				'content' => self::IMAGE . '<!-- wp:query {"queryId":3,"query":{"perPage":3,"postType":"post","taxQuery":{"category":[4]},"inherit":false}} --><div class="wp-block-query"></div><!-- /wp:query -->',
			)
		);

		$this->assertSame( 201, $response->get_status() );
		$data = $response->get_data();

		$this->assertSame( 'pb-template-test/latest-news', $data['name'] );
		$this->assertTrue( $data['synced'] );
		$this->assertSame( array( 'core/image id', 'core/query query.taxQuery !' ), $this->as_written( $data['removed']['attributes'] ) );
		$this->assertCount( 1, $data['removed']['messages'] );
		$this->assertStringContainsString( 'Query Loop', $data['removed']['messages'][0] );
		$this->assertStringNotContainsString( 'taxQuery', $this->written( 'latest-news.php' ) );
		$this->assertStringContainsString( 'Synced: yes', $this->written( 'latest-news.php' ) );
	}

	public function test_a_create_request_with_nothing_to_remove_says_so() {
		$response = $this->dispatch( 'POST', '/pattern-builder/v1/patterns', array( 'title' => 'Plain' ) );

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame(
			array(
				'attributes' => array(),
				'messages'   => array(),
			),
			$response->get_data()['removed']
		);
	}

	public function test_moving_a_site_pattern_to_the_theme_removes_them() {
		$post_id = $this->site_pattern( 'Banner', self::IMAGE );

		$response = $this->dispatch( 'POST', '/pattern-builder/v1/patterns', array( 'fromWpBlock' => $post_id ) );

		$this->assertSame( 201, $response->get_status() );
		$this->assertStringContainsString( self::IMAGE_STRIPPED, $this->written( 'banner.php' ) );
		$this->assertSame( array( 'core/image id' ), $this->as_written( $response->get_data()['removed']['attributes'] ) );
	}

	public function test_a_duplicate_is_written_without_them() {
		$name = $this->hand_written( 'old', self::IMAGE );

		$response = $this->dispatch( 'POST', '/pattern-builder/v1/patterns', array( 'duplicateOf' => $name ) );

		$this->assertSame( 201, $response->get_status() );
		$this->assertStringContainsString( self::IMAGE_STRIPPED, $this->written( 'old-copy.php' ) );
		// The original is not the one being written.
		$this->assertStringContainsString( 'wp-image-12', $this->written( 'old.php' ) );
	}

	public function test_a_copy_of_a_plugins_pattern_is_written_without_them() {
		$this->register_pattern( 'acme/pictured', self::IMAGE, array( 'title' => 'Pictured' ) );

		$response = $this->dispatch( 'POST', '/pattern-builder/v1/patterns', array( 'fromPlugin' => 'acme/pictured' ) );

		$this->assertSame( 201, $response->get_status() );
		$this->assertStringContainsString( self::IMAGE_STRIPPED, $this->written( 'pictured.php' ) );
	}

	public function test_recording_a_cloud_reference_writes_the_file_without_them() {
		$this->hand_written( 'old', self::IMAGE );

		$this->assertTrue( $this->store->set_cloud_reference( $this->store->find_theme_pattern( 'pb-template-test/old' ), 'studio/kit/old' ) );
		$this->assertStringContainsString( 'Cloud: studio/kit/old', $this->written( 'old.php' ) );
		$this->assertStringContainsString( self::IMAGE_STRIPPED, $this->written( 'old.php' ) );
	}

	public function test_processing_the_theme_removes_them_from_every_pattern() {
		$this->hand_written( 'one', self::IMAGE );
		$this->hand_written( 'two', '<!-- wp:navigation {"ref":40} /-->' );

		$request = new WP_REST_Request( 'POST', '/pattern-builder/v1/process-theme' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_param( 'importImages', 'false' );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['success'] );
		$this->assertStringContainsString( self::IMAGE_STRIPPED, $this->written( 'one.php' ) );
		$this->assertStringContainsString( '<!-- wp:navigation /-->', $this->written( 'two.php' ) );
	}

	/**
	 * An agent's writes are theme writes like any other. What create-pattern and
	 * update-pattern answer with is the pattern as stored, so it shows without them too.
	 */
	public function test_an_agents_create_and_update_are_written_without_them() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			$this->markTestSkipped( 'This WordPress has no Abilities API.' );
		}

		$abilities = new Pattern_Builder_Abilities();
		remove_action( 'wp_abilities_api_categories_init', array( $abilities, 'register_category' ) );
		remove_action( 'wp_abilities_api_init', array( $abilities, 'register_abilities' ) );

		$created = $abilities->execute_create_pattern(
			array(
				'title'   => 'From an agent',
				'name'    => 'from-an-agent',
				'content' => self::IMAGE,
			)
		);

		$this->assertNotWPError( $created );
		$this->assertStringContainsString( self::IMAGE_STRIPPED, $this->written( 'from-an-agent.php' ) );

		$updated = $abilities->execute_update_pattern(
			array(
				'id'      => $created['pattern']['id'],
				'content' => self::IMAGE . '<!-- wp:avatar {"userId":1,"size":48} /-->',
			)
		);

		$this->assertNotWPError( $updated );
		$this->assertStringContainsString( '<!-- wp:avatar {"size":48} /-->', $this->written( 'from-an-agent.php' ) );
		$this->assertStringNotContainsString( 'wp-image-', $this->written( 'from-an-agent.php' ) );
	}

	/**
	 * The calls a save writes for the theme's own files go into block attributes, where
	 * writing the attributes back as JSON would have escaped the tag and left no call.
	 */
	public function test_the_themes_own_calls_survive_in_a_block_that_loses_an_id() {
		$call  = "<?php echo esc_url( get_theme_file_uri( 'assets/images/photo.jpg' ) ); ?>";
		$saved = $this->store->update_theme_pattern(
			new Abstract_Pattern(
				array(
					'title'   => 'Covered',
					'name'    => 'covered',
					'content' => '<!-- wp:cover {"url":"' . $call . '","id":12,"dimRatio":50} --><div class="wp-block-cover"><img class="wp-block-cover__image-background wp-image-12" alt="" src="' . $call . '" data-object-fit="cover"/><span aria-hidden="true" class="wp-block-cover__background has-background-dim"></span><div class="wp-block-cover__inner-container"></div></div><!-- /wp:cover -->',
				)
			)
		);

		$this->assertNotWPError( $saved );
		$this->assertStringContainsString( '<!-- wp:cover {"url":"' . $call . '","dimRatio":50} -->', $this->written( 'covered.php' ) );
		$this->assertStringContainsString( 'class="wp-block-cover__image-background" alt="" src="' . $call . '"', $this->written( 'covered.php' ) );
	}

	/**
	 * A link to a page of this site is kept as a call, and the page's row is forgotten.
	 */
	public function test_a_link_to_a_page_keeps_its_address_and_loses_its_row() {
		$saved = $this->store->update_theme_pattern(
			new Abstract_Pattern(
				array(
					'title'   => 'Linked',
					'name'    => 'linked',
					'content' => '<!-- wp:paragraph --><p>Read <a href="' . home_url( '/about/' ) . '" data-type="page" data-id="7">about us</a>.</p><!-- /wp:paragraph -->'
						. '<!-- wp:navigation-link {"label":"About","type":"page","id":7,"url":"' . home_url( '/about/' ) . '","kind":"post-type"} /-->',
				)
			)
		);

		$this->assertNotWPError( $saved );
		$file = $this->written( 'linked.php' );

		$this->assertStringNotContainsString( 'example.org', $file );
		$this->assertStringNotContainsString( 'data-id', $file );
		$this->assertStringContainsString( "<a href=\"<?php echo esc_url( home_url( '/about/' ) ); ?>\" data-type=\"page\">", $file );
		$this->assertStringContainsString( "{\"label\":\"About\",\"type\":\"page\",\"url\":\"<?php echo esc_url( home_url( '/about/' ) ); ?>\",\"kind\":\"post-type\"}", $file );
	}

	// A site pattern can't be carried, and can't be removed.

	public function test_a_write_that_places_a_site_pattern_is_refused_by_its_title() {
		$post_id = $this->site_pattern( 'Call to action' );

		$result = $this->store->create_theme_pattern( 'Landing', '<!-- wp:block {"ref":' . $post_id . '} /-->' );

		$this->assertWPError( $result );
		$this->assertSame( 'pattern_builder_site_pattern_in_theme', $result->get_error_code() );
		$this->assertStringContainsString( '“Call to action”', $result->get_error_message() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		$this->assertSame( array( $post_id ), $result->get_error_data()['sitePatterns'] );
		$this->assertFileDoesNotExist( $this->theme_dir . '/patterns/landing.php' );
	}

	public function test_a_reference_to_no_pattern_at_all_is_refused_by_its_number() {
		$result = $this->store->create_theme_pattern( 'Landing', '<!-- wp:block {"ref":987654} /-->' );

		$this->assertWPError( $result );
		$this->assertStringContainsString( 'pattern 987654', $result->get_error_message() );
	}

	/**
	 * A file that already holds one was written before this was checked. It still saves,
	 * and still can't be given another.
	 */
	public function test_a_reference_the_file_already_holds_does_not_stop_a_save() {
		$held  = $this->site_pattern( 'Held' );
		$other = $this->site_pattern( 'Another' );
		$name  = $this->hand_written( 'old', '<!-- wp:block {"ref":' . $held . '} /-->' );

		$saved = $this->dispatch( 'PUT', '/pattern-builder/v1/patterns/' . $name, array( 'content' => '<!-- wp:block {"ref":' . $held . '} /--><!-- wp:paragraph --><p>Edited</p><!-- /wp:paragraph -->' ) );

		$this->assertSame( 200, $saved->get_status() );
		$this->assertStringContainsString( '"ref":' . $held, $this->written( 'old.php' ) );

		$refused = $this->dispatch( 'PUT', '/pattern-builder/v1/patterns/' . $name, array( 'content' => '<!-- wp:block {"ref":' . $held . '} /--><!-- wp:block {"ref":' . $other . '} /-->' ) );

		$this->assertSame( 400, $refused->get_status() );
		$this->assertSame( 'pattern_builder_site_pattern_in_theme', $refused->get_data()['code'] );
		$this->assertStringContainsString( '“Another”', $refused->get_data()['message'] );
		$this->assertStringNotContainsString( '“Held”', $refused->get_data()['message'] );
		$this->assertStringNotContainsString( '"ref":' . $other, $this->written( 'old.php' ) );
	}

	/**
	 * Leaves first: the pattern inside has to be in the theme before the one around it.
	 */
	public function test_moving_a_site_pattern_that_places_another_is_refused_until_that_one_has_moved() {
		$inner = $this->site_pattern( 'Inner' );
		$outer = $this->site_pattern( 'Outer', '<!-- wp:block {"ref":' . $inner . '} /-->' );

		$refused = $this->dispatch( 'POST', '/pattern-builder/v1/patterns', array( 'fromWpBlock' => $outer ) );

		$this->assertSame( 400, $refused->get_status() );
		$this->assertStringContainsString( '“Inner”', $refused->get_data()['message'] );
		$this->assertSame( 'wp_block', get_post_type( $outer ) );
		$this->assertFileDoesNotExist( $this->theme_dir . '/patterns/outer.php' );

		$this->assertSame( 201, $this->dispatch( 'POST', '/pattern-builder/v1/patterns', array( 'fromWpBlock' => $inner ) )->get_status() );
		$this->assertSame( 201, $this->dispatch( 'POST', '/pattern-builder/v1/patterns', array( 'fromWpBlock' => $outer ) )->get_status() );
		$this->assertStringContainsString( '<!-- wp:pattern {"slug":"pb-template-test/inner"} /-->', $this->written( 'outer.php' ) );
	}

	// A name from a title.

	public function test_a_title_becomes_a_name_in_the_themes_namespace() {
		$created = $this->store->create_theme_pattern( 'Hero Section', "<!-- wp:paragraph -->\n<p>Hello</p>\n<!-- /wp:paragraph -->" );

		$this->assertNotWPError( $created );
		$this->assertSame( 'pb-template-test/hero-section', $created['pattern']->name );
		$this->assertSame( 'Hero Section', $created['pattern']->title );
		$this->assertTrue( $created['pattern']->synced );
		$this->assertSame( array(), $created['removed'] );
		$this->assertStringContainsString( 'Title: Hero Section', $this->written( 'hero-section.php' ) );
		$this->assertStringContainsString( 'Slug: pb-template-test/hero-section', $this->written( 'hero-section.php' ) );
		$this->assertStringContainsString( 'Synced: yes', $this->written( 'hero-section.php' ) );
	}

	public function test_an_unsynced_pattern_says_nothing_of_syncing() {
		$created = $this->store->create_theme_pattern( 'Starter', '', false );

		$this->assertNotWPError( $created );
		$this->assertFalse( $created['pattern']->synced );
		$this->assertStringNotContainsString( 'Synced:', $this->written( 'starter.php' ) );
	}

	public function test_a_title_the_theme_already_has_is_numbered() {
		$first  = $this->store->create_theme_pattern( 'Hero' );
		$second = $this->store->create_theme_pattern( 'Hero' );
		$third  = $this->store->create_theme_pattern( 'hero!' );

		$this->assertSame( 'pb-template-test/hero', $first['pattern']->name );
		$this->assertSame( 'pb-template-test/hero-2', $second['pattern']->name );
		$this->assertSame( 'pb-template-test/hero-3', $third['pattern']->name );
		$this->assertSame( 'Hero', $second['pattern']->title );
		$this->assertFileExists( $this->theme_dir . '/patterns/hero-2.php' );
	}

	/**
	 * A file can be in the way without being a pattern of that name.
	 */
	public function test_a_file_in_the_way_is_not_written_over() {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test setup.
		file_put_contents( $this->theme_dir . '/patterns/hero.php', "<?php\n/**\n * Title: Another\n * Slug: pb-template-test/something-else\n */\n?>\n<!-- wp:paragraph --><p>Mine</p><!-- /wp:paragraph -->\n" );

		$created = $this->store->create_theme_pattern( 'Hero' );

		$this->assertSame( 'pb-template-test/hero-2', $created['pattern']->name );
		$this->assertStringContainsString( 'Slug: pb-template-test/something-else', $this->written( 'hero.php' ) );
	}

	public function test_a_title_with_no_latin_form_still_gets_a_name() {
		$this->assertSame( 'pb-template-test/cafe-creme', $this->store->available_theme_name( 'Café Crème' ) );
		$this->assertSame( 'pb-template-test/pattern', $this->store->available_theme_name( 'ヒーロー' ) );
		$this->assertSame( 'pb-template-test/pattern', $this->store->available_theme_name( '!!!' ) );

		$created = $this->store->create_theme_pattern( 'ヒーロー' );

		$this->assertNotWPError( $created );
		$this->assertSame( 'ヒーロー', $created['pattern']->title );
		$this->assertSame( 'pb-template-test/pattern-2', $this->store->available_theme_name( 'ヒーロー' ) );
	}

	public function test_a_pattern_needs_a_title() {
		$result = $this->store->create_theme_pattern( '   ' );

		$this->assertWPError( $result );
		$this->assertSame( 'pattern_builder_missing_title', $result->get_error_code() );
	}

	/**
	 * A request that names its pattern is still told when the name is taken: only a name
	 * made from a title is numbered.
	 */
	public function test_a_request_that_names_a_taken_name_is_still_refused() {
		$this->store->create_theme_pattern( 'Hero' );

		$named = $this->dispatch(
			'POST',
			'/pattern-builder/v1/patterns',
			array(
				'title' => 'Hero',
				'name'  => 'hero',
			)
		);
		$titled = $this->dispatch( 'POST', '/pattern-builder/v1/patterns', array( 'title' => 'Hero' ) );

		$this->assertSame( 400, $named->get_status() );
		$this->assertSame( 'pattern_builder_pattern_exists', $named->get_data()['code'] );
		$this->assertSame( 201, $titled->get_status() );
		$this->assertSame( 'pb-template-test/hero-2', $titled->get_data()['name'] );
	}

	// The guard.

	public function test_a_host_that_allows_no_file_changes_refuses_the_create() {
		add_filter( 'file_mod_allowed', '__return_false' );

		$result   = $this->store->create_theme_pattern( 'Hero', self::IMAGE );
		$response = $this->dispatch( 'POST', '/pattern-builder/v1/patterns', array( 'title' => 'Hero' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'pattern_builder_file_mods_disallowed', $result->get_error_code() );
		$this->assertSame( 'pattern_builder_file_mods_disallowed', $response->get_data()['code'] );
		$this->assertFileDoesNotExist( $this->theme_dir . '/patterns/hero.php' );
	}

	public function test_under_a_child_theme_the_pattern_is_written_to_the_child() {
		$child  = $this->use_a_template_theme( true );
		$parent = get_template_directory();

		$created = ( new Pattern_File_Store() )->create_theme_pattern( 'Hero', self::IMAGE );

		$this->assertNotWPError( $created );
		$this->assertNotSame( $child, $parent );
		$this->assertSame( 'pb-template-test/hero', $created['pattern']->name );
		$this->assertFileExists( $child . '/patterns/hero.php' );
		$this->assertFileDoesNotExist( $parent . '/patterns/hero.php' );
	}

	public function test_someone_who_cannot_manage_the_theme_cannot_create_one() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$result = $this->store->create_theme_pattern( 'Hero' );

		$this->assertWPError( $result );
		$this->assertSame( 'insufficient_permissions', $result->get_error_code() );
	}
}
