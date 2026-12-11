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

	/**
	 * The URLs a save asked for while downloads were served.
	 *
	 * @var string[]
	 */
	private $downloaded = array();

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

	public function test_no_case_keeps_an_attachment_on_an_image_or_a_row_in_its_attributes() {
		foreach ( $this->cases() as $case ) {
			$this->assertDoesNotMatchRegularExpression( '/<img[^>]*\sclass="[^"]*wp-image-\d|<div[^>]*\sclass="[^"]*wp-block-cover__image-background[^"]*wp-image-\d|<a[^>]*\sdata-id=|"(?:id|mediaId|ref|userId|parentPageID|selectedAuthor)":/', $case['after'], $case['name'] );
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
		// Nothing that showed was removed, so there is nothing to tell the person editing.
		$this->assertSame( array( 'core/image id' ), $this->as_written( $response->get_data()['removed']['attributes'] ) );
		$this->assertSame( array(), $response->get_data()['removed']['messages'] );
	}

	public function test_an_editor_save_answers_with_what_can_show_something_else() {
		$name = $this->hand_written( 'old', '<!-- wp:paragraph --><p>Old</p><!-- /wp:paragraph -->' );

		$response = $this->dispatch( 'PUT', '/pattern-builder/v1/patterns/' . $name, array( 'content' => '<!-- wp:navigation {"ref":40} /-->' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 1, $response->get_data()['removed']['messages'] );
		$this->assertStringContainsString( 'Navigation', $response->get_data()['removed']['messages'][0] );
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

	/**
	 * An upload records where the pattern went. That is one line of the header, and no
	 * occasion to rewrite the markup: a menu or a filter would go as a side effect of it.
	 */
	public function test_recording_a_cloud_reference_changes_its_header_line_and_nothing_else() {
		$this->hand_written( 'old', self::IMAGE . "\n" . '<!-- wp:navigation {"ref":40} /-->' );
		$before = $this->written( 'old.php' );

		$this->assertTrue( $this->store->set_cloud_reference( $this->store->find_theme_pattern( 'pb-template-test/old' ), 'studio/kit/old' ) );
		$this->assertSame( str_replace( " * Slug: pb-template-test/old\n", " * Slug: pb-template-test/old\n * Cloud: studio/kit/old\n", $before ), $this->written( 'old.php' ) );
		$this->assertSame( 'studio/kit/old', $this->store->find_theme_pattern( 'pb-template-test/old' )->cloud );

		$this->assertTrue( $this->store->set_cloud_reference( $this->store->find_theme_pattern( 'pb-template-test/old' ), 'studio/kit/renamed' ) );
		$this->assertSame( str_replace( " * Slug: pb-template-test/old\n", " * Slug: pb-template-test/old\n * Cloud: studio/kit/renamed\n", $before ), $this->written( 'old.php' ) );

		$this->assertTrue( $this->store->set_cloud_reference( $this->store->find_theme_pattern( 'pb-template-test/old' ), '' ) );
		$this->assertSame( $before, $this->written( 'old.php' ) );
		$this->assertSame( '', $this->store->find_theme_pattern( 'pb-template-test/old' )->cloud );
	}

	public function test_a_cloud_reference_cannot_leave_its_comment() {
		$this->hand_written( 'old', self::IMAGE );

		$this->assertTrue( $this->store->set_cloud_reference( $this->store->find_theme_pattern( 'pb-template-test/old' ), "a/b/c */ echo 'x'; /*" ) );
		$this->assertFalse( \TwentyBellows\PatternBuilder\Abstract_Pattern::file_has_custom_php( $this->theme_dir . '/patterns/old.php' ) );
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

	// A document of any size comes back whole.

	/**
	 * The attributes of one block can run to megabytes, and a pattern match that has to hold
	 * a whole comment gives up long before that, answering with nothing.
	 */
	public function test_a_megabyte_of_attributes_comes_back_with_only_the_id_gone() {
		$data   = str_repeat( 'a', 1024 * 1024 );
		$before = '<!-- wp:paragraph --><p>keep me</p><!-- /wp:paragraph --><!-- wp:acme/chart {"data":"' . $data . '"} /--><!-- wp:image {"id":3,"alt":"' . $data . '"} --><figure class="wp-block-image"><img src="x.jpg" alt="" class="wp-image-3"/></figure><!-- /wp:image -->';
		$after  = '<!-- wp:paragraph --><p>keep me</p><!-- /wp:paragraph --><!-- wp:acme/chart {"data":"' . $data . '"} /--><!-- wp:image {"alt":"' . $data . '"} --><figure class="wp-block-image"><img src="x.jpg" alt=""/></figure><!-- /wp:image -->';

		$result = Pattern_Builder_Site_Data::strip( $before );

		$this->assertNotWPError( $result );
		$this->assertTrue( $after === $result['content'], 'The markup came back as something other than itself without the id.' );
		$this->assertSame( array( 'core/image id' ), $this->as_written( $result['removed'] ) );
	}

	public function test_a_megabyte_of_markup_in_one_block_comes_back_whole() {
		$before = '<!-- wp:html -->' . str_repeat( '<p>lorem ipsum</p>', 60000 ) . '<!-- /wp:html -->' . self::IMAGE;

		$result = Pattern_Builder_Site_Data::strip( $before );

		$this->assertNotWPError( $result );
		$this->assertSame( strlen( $before ) - strlen( '"id":12,' ) - strlen( ' class="wp-image-12"' ), strlen( $result['content'] ) );
	}

	/**
	 * The refusal of a site pattern must not be skipped because the document is long.
	 */
	public function test_a_site_pattern_is_still_found_behind_a_megabyte_of_attributes() {
		$markup = '<!-- wp:acme/chart {"data":"' . str_repeat( 'a', 1024 * 1024 ) . '"} /--><!-- wp:block {"ref":9} /-->';

		$this->assertSame( array( 9 ), Pattern_Builder_Site_Data::site_pattern_references( $markup ) );
	}

	public function test_a_save_writes_a_megabyte_block_with_everything_around_it() {
		$data    = str_repeat( 'a', 1024 * 1024 );
		$created = $this->store->create_theme_pattern( 'Big', '<!-- wp:paragraph --><p>keep me</p><!-- /wp:paragraph --><!-- wp:acme/chart {"data":"' . $data . '"} /-->' . self::IMAGE );

		$this->assertNotWPError( $created );
		$file = $this->written( 'big.php' );

		$this->assertGreaterThan( 1024 * 1024, strlen( $file ) );
		$this->assertStringContainsString( '<p>keep me</p>', $file );
		$this->assertStringContainsString( '"data":"' . $data . '"', $file );
		$this->assertStringContainsString( '<img src="https://images.example.com/photo.jpg" alt=""/>', $file );
	}

	/**
	 * Every step of a save rewrites the whole markup, and none removes a block. One that
	 * comes back with less is refused before the file is touched.
	 */
	public function test_a_save_refuses_markup_a_step_has_lost() {
		$check = new ReflectionMethod( Pattern_File_Store::class, 'refuse_lost_markup' );
		$check->setAccessible( true );
		$given = '<!-- wp:paragraph --><p>a</p><!-- /wp:paragraph --><!-- wp:separator /-->';

		$this->assertTrue( $check->invoke( null, $given, '<!-- wp:paragraph --><p>b</p><!-- /wp:paragraph --><!-- wp:separator /-->' ) );
		$this->assertTrue( $check->invoke( null, '', '' ) );

		foreach ( array( null, '', '   ', '<!-- wp:paragraph --><p>a</p><!-- /wp:paragraph -->' ) as $lost ) {
			$refused = $check->invoke( null, $given, $lost );

			$this->assertWPError( $refused );
			$this->assertSame( 'pattern_builder_markup_not_kept', $refused->get_error_code() );
		}
	}

	// Only the markup of a block that lost something is edited.

	/**
	 * What looks like an attachment's class but is somebody's words, code or own markup.
	 *
	 * @return array[]
	 */
	public function untouched() {
		return array(
			'words in a paragraph'            => array( '<!-- wp:paragraph --><p>Add the wp-image-12 class and data-id="5" to it</p><!-- /wp:paragraph -->' ),
			'a code block'                    => array( '<!-- wp:code --><pre class="wp-block-code"><code>&lt;img class="wp-image-12" data-id="3"&gt; .wp-image-12 { }</code></pre><!-- /wp:code -->' ),
			'custom HTML'                     => array( "<!-- wp:html -->\n<div class=\"\" data-id=\"44\"><img class=\"wp-image-12 x\"><style>.wp-image-99{border:0}</style><ul class=\"\"></ul></div>\n<!-- /wp:html -->" ),
			'a class someone gave a group'    => array( '<!-- wp:group {"className":"wp-image-7 hero"} --><div class="wp-block-group wp-image-7 hero"></div><!-- /wp:group -->' ),
			'another plugin’s attributes'     => array( '<!-- wp:acme/slider {"id":"slider-1","ref":9,"mediaId":3} /-->' ),
			'another plugin’s markup'         => array( '<!-- wp:acme/tabs --><div class="wp-block-acme-tabs"><div data-id="2" class="tab">x</div><div class="">a</div><img class="wp-image-4" src="x"><a href="/a" data-type="page" data-id="7">a</a></div><!-- /wp:acme/tabs -->' ),
			'markup outside any block'        => array( "<p class=\"\">Classic  content</p>\n\n<img class=\"alignleft wp-image-33 size-full\" src=\"x.jpg\" data-id=\"3\">" ),
			'a slot filled with an image'     => array( '<!-- wp:pattern {"slug":"t/x","content":{"Hero":{"id":12,"url":"http://x/y.jpg","ref":3}}} /-->' ),
			'a shortcode'                     => array( '<!-- wp:shortcode -->[gallery ids="1,2"]<!-- /wp:shortcode -->' ),
			'an image that names nothing'     => array( '<!-- wp:image {"sizeSlug":"large"} --><figure class="wp-block-image size-large"><img src="x.jpg" alt="café" class="wp-image-5"/></figure><!-- /wp:image -->' ),
			'a comment that is no block’s'   => array( '<!--wp:image {"id":5} --><!-- more --><!-- wp:image {"id":5}/-->' ),
			'the token PHP is set aside as'   => array( '<!-- wp:paragraph --><p>pbsitedataphp0x pbphp0x</p><!-- /wp:paragraph --><?php echo 1; ?>' ),
			'PHP that holds a comment’s end' => array( '<!-- wp:paragraph --><p><?php echo esc_html__( \'see wp-image-3 and }  -->\', \'t\' ); ?></p><!-- /wp:paragraph --><p><?= "wp-image-4" ?></p>' ),
		);
	}

	/**
	 * @dataProvider untouched
	 *
	 * @param string $markup Markup that holds nothing of the database's.
	 */
	public function test_what_is_not_an_attachments_is_left_byte_for_byte( $markup ) {
		$result = Pattern_Builder_Site_Data::strip( $markup );

		$this->assertSame( $markup, $result['content'] );
		$this->assertSame( array(), $result['removed'] );
	}

	public function test_an_image_loses_exactly_the_class_of_the_attachment_it_named() {
		$result = Pattern_Builder_Site_Data::strip(
			'<!-- wp:image {"id":12,"className":"is-style-rounded wp-image-99"} --><figure class="wp-block-image is-style-rounded wp-image-99"><img src="x.jpg" alt="" class="wp-image-12 wp-image-120 mine"/><figcaption class="wp-element-caption">class  wp-image-12 here, data-id="4"</figcaption></figure><!-- /wp:image -->'
		);

		$this->assertSame(
			'<!-- wp:image {"className":"is-style-rounded wp-image-99"} --><figure class="wp-block-image is-style-rounded wp-image-99"><img src="x.jpg" alt="" class="wp-image-120 mine"/><figcaption class="wp-element-caption">class  wp-image-12 here, data-id="4"</figcaption></figure><!-- /wp:image -->',
			$result['content']
		);
	}

	/**
	 * A block inside another is its own block: the size class Media & Text loses is not the
	 * one an image inside its content keeps.
	 */
	public function test_a_block_inside_keeps_what_the_block_around_it_loses() {
		$result = Pattern_Builder_Site_Data::strip(
			'<!-- wp:media-text {"mediaId":9,"mediaType":"image"} --><div class="wp-block-media-text is-stacked-on-mobile"><figure class="wp-block-media-text__media"><img src="x.jpg" alt="" class="wp-image-9 size-full"/></figure><div class="wp-block-media-text__content"><!-- wp:image {"sizeSlug":"large","className":"size-large"} --><figure class="wp-block-image size-large"><img src="y.jpg" alt="" class="size-large"/></figure><!-- /wp:image --></div></div><!-- /wp:media-text -->'
		);

		$this->assertSame(
			'<!-- wp:media-text {"mediaType":"image"} --><div class="wp-block-media-text is-stacked-on-mobile"><figure class="wp-block-media-text__media"><img src="x.jpg" alt=""/></figure><div class="wp-block-media-text__content"><!-- wp:image {"sizeSlug":"large","className":"size-large"} --><figure class="wp-block-image size-large"><img src="y.jpg" alt="" class="size-large"/></figure><!-- /wp:image --></div></div><!-- /wp:media-text -->',
			$result['content']
		);
	}

	public function test_an_image_placed_in_text_loses_the_attachment_the_editor_marked_it_with() {
		$result = Pattern_Builder_Site_Data::strip( '<!-- wp:paragraph --><p>a <img class="wp-image-12" style="width: 20px;" src="x.jpg" alt=""> b <img class="mine wp-image-13" src="y.jpg"> wp-image-14</p><!-- /wp:paragraph -->' );

		$this->assertSame( '<!-- wp:paragraph --><p>a <img style="width: 20px;" src="x.jpg" alt=""> b <img class="mine" src="y.jpg"> wp-image-14</p><!-- /wp:paragraph -->', $result['content'] );
	}

	public function test_a_gallery_from_before_nested_images_loses_what_its_ids_wrote() {
		$result = Pattern_Builder_Site_Data::strip( '<!-- wp:gallery {"ids":[1,2]} --><figure class="wp-block-gallery columns-2 is-cropped"><ul class="blocks-gallery-grid"><li class="blocks-gallery-item"><figure><img src="a.jpg" alt="" data-id="1" class="wp-image-1"/></figure></li><li class="blocks-gallery-item"><figure><img src="b.jpg" alt="" data-id="2" class="wp-image-2"/></figure></li></ul></figure><!-- /wp:gallery -->' );

		$this->assertSame( '<!-- wp:gallery --><figure class="wp-block-gallery columns-2 is-cropped"><ul class="blocks-gallery-grid"><li class="blocks-gallery-item"><figure><img src="a.jpg" alt=""/></figure></li><li class="blocks-gallery-item"><figure><img src="b.jpg" alt=""/></figure></li></ul></figure><!-- /wp:gallery -->', $result['content'] );
	}

	public function test_a_block_written_with_its_namespace_or_across_lines_is_read_as_core_reads_it() {
		$result = Pattern_Builder_Site_Data::strip( "<!-- wp:core/image {\n  \"id\": 12,\n  \"sizeSlug\": \"large\"\n} -->\n<figure class=\"wp-block-image size-large\"><img src=\"x\" class=\"wp-image-12\"/></figure>\n<!-- /wp:core/image -->" );

		$this->assertSame( "<!-- wp:core/image {\"sizeSlug\":\"large\"} -->\n<figure class=\"wp-block-image size-large\"><img src=\"x\"/></figure>\n<!-- /wp:core/image -->", $result['content'] );
	}

	/**
	 * But for a whole number written with a fraction, which JSON writes without one and a
	 * block reads as the same number.
	 */
	public function test_attributes_are_written_back_as_they_were_read() {
		$result = Pattern_Builder_Site_Data::strip( '<!-- wp:image {"id":5,"alt":"caf\u00e9 \u002d\u002d \u003cb\u003e \u0026 \u0022q\u0022","scale":1.0,"e":[],"o":{},"sp":"a/b","n":null,"f":0.1} --><figure class="wp-block-image"><img src="x.jpg" class="wp-image-5"/></figure><!-- /wp:image -->' );

		$this->assertSame( '<!-- wp:image {"alt":"café \u002d\u002d \u003cb\u003e \u0026 \u0022q\u0022","scale":1,"e":[],"o":{},"sp":"a/b","n":null,"f":0.1} --><figure class="wp-block-image"><img src="x.jpg"/></figure><!-- /wp:image -->', $result['content'] );
	}

	public function test_more_of_what_names_a_row() {
		$result = Pattern_Builder_Site_Data::strip(
			'<!-- wp:playlist-track {"id":8,"src":"a.mp3","title":"One"} /-->'
			. '<!-- wp:query {"query":{"postType":"post","categoryIds":[4],"tagIds":[2]}} --><div class="wp-block-query"></div><!-- /wp:query -->'
			. '<!-- wp:navigation-link {"label":"About","type":"page","id":7,"url":"/about/","kind":"post-type","metadata":{"bindings":{"url":{"source":"core/post-data","args":{"field":"link"}}}}} /-->'
			. '<!-- wp:navigation-link {"label":"Out","url":"https://wordpress.org","kind":"custom","metadata":{"bindings":{"url":{"source":"acme/link"}}}} /-->'
		);

		$this->assertSame(
			'<!-- wp:playlist-track {"src":"a.mp3","title":"One"} /-->'
			. '<!-- wp:query {"query":{"postType":"post"}} --><div class="wp-block-query"></div><!-- /wp:query -->'
			. '<!-- wp:navigation-link {"label":"About","type":"page","url":"/about/","kind":"post-type"} /-->'
			. '<!-- wp:navigation-link {"label":"Out","url":"https://wordpress.org","kind":"custom","metadata":{"bindings":{"url":{"source":"acme/link"}}}} /-->',
			$result['content']
		);
		$this->assertSame(
			array( 'core/playlist-track id', 'core/query query.categoryIds !', 'core/query query.tagIds !', 'core/navigation-link id', 'core/navigation-link metadata.bindings.url' ),
			$this->as_written( $result['removed'] )
		);
	}

	// A site pattern, however it is written.

	/**
	 * The ways core reads a comment as a reference to a site pattern.
	 *
	 * @return array[]
	 */
	public function references() {
		return array(
			'plain'                  => array( '<!-- wp:block {"ref":%d} /-->' ),
			'with its namespace'     => array( '<!-- wp:core/block {"ref":%d} /-->' ),
			'a ref in quotes'        => array( '<!-- wp:block {"ref":"%d"} /-->' ),
			'filling slots'          => array( '<!-- wp:block {"ref":%d,"content":{"a":{"content":"x"}}} /-->' ),
			'across lines'           => array( "<!-- wp:block\n{\"ref\":%d}\n/-->" ),
			'inside another block'   => array( '<!-- wp:group --><div class="wp-block-group"><!-- wp:columns --><div class="wp-block-columns"><!-- wp:column --><div class="wp-block-column"><!-- wp:core/block {"ref":%d} /--></div><!-- /wp:column --></div><!-- /wp:columns --></div><!-- /wp:group -->' ),
			'with a closing comment' => array( '<!-- wp:block {"ref":%d} --><!-- /wp:block -->' ),
		);
	}

	/**
	 * @dataProvider references
	 *
	 * @param string $markup The reference, with a place for the post's ID.
	 */
	public function test_every_way_of_placing_a_site_pattern_is_refused( $markup ) {
		$post_id = $this->site_pattern( 'Call to action' );
		$result  = $this->store->create_theme_pattern( 'Landing', sprintf( $markup, $post_id ) );

		$this->assertWPError( $result );
		$this->assertSame( 'pattern_builder_site_pattern_in_theme', $result->get_error_code() );
		$this->assertSame( array( $post_id ), $result->get_error_data()['sitePatterns'] );
		$this->assertFileDoesNotExist( $this->theme_dir . '/patterns/landing.php' );
	}

	/**
	 * A copy holds what its original holds, and so does a pattern under a new name: the
	 * file each is written to is new, and has nothing in it yet to let the reference through.
	 */
	public function test_a_duplicate_and_a_new_name_keep_a_reference_their_file_held() {
		$held = $this->site_pattern( 'Held' );
		$name = $this->hand_written( 'old', '<!-- wp:block {"ref":' . $held . '} /-->' );

		$copy = $this->dispatch( 'POST', '/pattern-builder/v1/patterns', array( 'duplicateOf' => $name ) );

		$this->assertSame( 201, $copy->get_status() );
		$this->assertStringContainsString( '"ref":' . $held, $this->written( 'old-copy.php' ) );

		$renamed = $this->dispatch( 'PUT', '/pattern-builder/v1/patterns/' . $name, array( 'name' => 'pb-template-test/renamed' ) );

		$this->assertSame( 200, $renamed->get_status() );
		$this->assertStringContainsString( '"ref":' . $held, $this->written( 'renamed.php' ) );
		$this->assertFileDoesNotExist( $this->theme_dir . '/patterns/old.php' );
	}

	/**
	 * A package names a post of its author's site. Whatever post has that number here is
	 * not it, and must not be named as the thing to move.
	 */
	public function test_a_cloud_install_into_the_theme_says_the_pattern_did_not_travel() {
		$local = $this->site_pattern( 'Nothing to do with it' );

		$result = ( new Pattern_Builder_Cloud_Porter() )->import_pbp(
			array(
				'format'  => 'pbp/1',
				'title'   => 'Landing',
				'slug'    => 'landing',
				'content' => '<!-- wp:block {"ref":' . $local . '} /-->',
			),
			'theme'
		);

		$this->assertWPError( $result );
		$this->assertSame( 'pb_cloud_pattern_did_not_travel', $result->get_error_code() );
		$this->assertStringNotContainsString( 'Nothing to do with it', $result->get_error_message() );
		$this->assertStringContainsString( 'did not travel', $result->get_error_message() );
	}

	// Media that is not an image, and what still points here.

	/**
	 * Serves every download a save asks for, and remembers what was asked.
	 *
	 * @return callable The filter, to remove.
	 */
	private function serve_downloads() {
		$serve = function ( $preempt, $args, $url ) {
			$this->downloaded[] = $url;
			file_put_contents( $args['filename'], 'bytes of ' . basename( $url ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

			return array(
				'headers'  => array(),
				'body'     => '',
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => $args['filename'],
			);
		};
		add_filter( 'pre_http_request', $serve, 10, 3 );

		return $serve;
	}

	public function test_video_audio_posters_and_downloads_move_into_the_theme() {
		$up    = wp_get_upload_dir()['baseurl'] . '/2026/11';
		$serve = $this->serve_downloads();

		$removed = array();
		$saved   = $this->store->update_theme_pattern(
			new Abstract_Pattern(
				array(
					'title'   => 'Media',
					'name'    => 'media',
					'content' => '<!-- wp:video {"id":7} --><figure class="wp-block-video"><video controls src="' . $up . '/clip.mp4" poster="' . $up . '/poster.jpg"></video></figure><!-- /wp:video -->'
						. '<!-- wp:audio {"id":8} --><figure class="wp-block-audio"><audio controls src="' . $up . '/song.mp3"></audio></figure><!-- /wp:audio -->'
						. '<!-- wp:file {"id":5,"href":"' . $up . '/doc.pdf","displayPreview":true} --><div class="wp-block-file"><object class="wp-block-file__embed" data="' . $up . '/doc.pdf" type="application/pdf" style="width:100%;height:600px" aria-label="Embed of doc."></object><a id="wp-block-file--media-1" href="' . $up . '/doc.pdf">doc</a><a href="' . $up . '/doc.pdf" class="wp-block-file__button wp-element-button" download aria-describedby="wp-block-file--media-1">Download</a></div><!-- /wp:file -->'
						. '<!-- wp:cover {"url":"' . $up . '/loop.mp4","id":9,"dimRatio":50,"backgroundType":"video"} --><div class="wp-block-cover"><video class="wp-block-cover__video-background intrinsic-ignore" autoplay muted loop playsinline src="' . $up . '/loop.mp4" data-object-fit="cover"></video><span aria-hidden="true" class="wp-block-cover__background has-background-dim"></span><div class="wp-block-cover__inner-container"></div></div><!-- /wp:cover -->',
				)
			),
			array(),
			$removed
		);
		remove_filter( 'pre_http_request', $serve, 10 );

		$this->assertNotWPError( $saved );
		$file = $this->written( 'media.php' );

		$this->assertStringNotContainsString( 'example.org', $file );
		foreach ( array( 'clip.mp4', 'song.mp3', 'doc.pdf', 'loop.mp4' ) as $name ) {
			$this->assertFileExists( $this->theme_dir . '/assets/media/' . $name );
			$this->assertStringContainsString( "<?php echo esc_url( get_theme_file_uri( 'assets/media/" . $name . "' ) ); ?>", $file );
		}
		$this->assertFileExists( $this->theme_dir . '/assets/images/poster.jpg' );
		$this->assertStringContainsString( "poster=\"<?php echo esc_url( get_theme_file_uri( 'assets/images/poster.jpg' ) ); ?>\"", $file );
		$this->assertStringContainsString( "data=\"<?php echo esc_url( get_theme_file_uri( 'assets/media/doc.pdf' ) ); ?>\"", $file );
		$this->assertStringContainsString( "{\"href\":\"<?php echo esc_url( get_theme_file_uri( 'assets/media/doc.pdf' ) ); ?>\",\"displayPreview\":true}", $file );
		// Each file is fetched once, however many times the markup names it.
		$this->assertCount( 5, $this->downloaded );
		$this->assertSame( array(), Pattern_Builder_Site_Data::messages( $removed ) );

		// Read back and saved again, the calls are the calls they were and nothing is fetched.
		$this->downloaded = array();
		$serve            = $this->serve_downloads();
		$again            = $this->store->update_theme_pattern( $this->store->find_theme_pattern( 'pb-template-test/media' ) );
		remove_filter( 'pre_http_request', $serve, 10 );

		$this->assertNotWPError( $again );
		$this->assertSame( $file, $this->written( 'media.php' ) );
		$this->assertSame( array(), $this->downloaded );
	}

	public function test_a_link_to_an_attachments_page_becomes_a_link_to_its_file() {
		$attachment = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$url        = wp_get_attachment_url( $attachment );
		$serve      = $this->serve_downloads();

		$saved = $this->store->update_theme_pattern(
			new Abstract_Pattern(
				array(
					'title'   => 'Linked',
					'name'    => 'linked-image',
					'content' => '<!-- wp:image {"id":' . $attachment . ',"sizeSlug":"full","linkDestination":"attachment"} --><figure class="wp-block-image size-full"><a href="' . home_url( '/?attachment_id=' . $attachment ) . '"><img src="' . $url . '" alt="" class="wp-image-' . $attachment . '"/></a></figure><!-- /wp:image -->',
				)
			)
		);
		remove_filter( 'pre_http_request', $serve, 10 );

		$this->assertNotWPError( $saved );
		$call = "<?php echo esc_url( get_theme_file_uri( 'assets/images/" . basename( $url ) . "' ) ); ?>";

		$this->assertStringContainsString(
			'<!-- wp:image {"sizeSlug":"full","linkDestination":"media"} -->' . "\n" . '<figure class="wp-block-image size-full"><a href="' . $call . '"><img src="' . $call . '" alt=""/></a></figure>',
			$this->written( 'linked-image.php' )
		);
	}

	public function test_what_still_points_at_this_site_is_said_and_saved() {
		$up      = wp_get_upload_dir()['baseurl'];
		$removed = array();
		$fail    = static function () {
			return new WP_Error( 'http_request_failed', 'No route.' );
		};
		add_filter( 'pre_http_request', $fail );

		$saved = $this->store->update_theme_pattern(
			new Abstract_Pattern(
				array(
					'title'   => 'Left',
					'name'    => 'left',
					'content' => '<!-- wp:video --><figure class="wp-block-video"><video controls src="' . $up . '/clip.mp4"></video></figure><!-- /wp:video -->'
						. '<!-- wp:paragraph --><p><a href="' . home_url( '/?p=5' ) . '">A post</a> and <a href="https://example.com/">elsewhere</a> and <a href="' . home_url( '/about/' ) . '">about</a></p><!-- /wp:paragraph -->',
				)
			),
			array(),
			$removed
		);
		remove_filter( 'pre_http_request', $fail );

		$this->assertNotWPError( $saved );
		$this->assertSame( array( $up . '/clip.mp4', home_url( '/?p=5' ) ), array_column( $removed, 'siteUrl' ) );

		$messages = Pattern_Builder_Site_Data::messages( $removed );

		$this->assertCount( 1, $messages );
		$this->assertStringContainsString( 'still point at this site', $messages[0] );
		$this->assertStringContainsString( $up . '/clip.mp4', $messages[0] );
		$this->assertStringContainsString( $up . '/clip.mp4', $this->written( 'left.php' ) );
	}

	public function test_an_agent_is_told_what_was_removed() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			$this->markTestSkipped( 'This WordPress has no Abilities API.' );
		}

		$abilities = new Pattern_Builder_Abilities();
		remove_action( 'wp_abilities_api_categories_init', array( $abilities, 'register_category' ) );
		remove_action( 'wp_abilities_api_init', array( $abilities, 'register_abilities' ) );

		$created = $abilities->execute_create_pattern(
			array(
				'title'   => 'Menu',
				'name'    => 'menu',
				'content' => '<!-- wp:navigation {"ref":40} /-->',
			)
		);
		$plain   = $abilities->execute_create_pattern(
			array(
				'title'   => 'Plain',
				'name'    => 'plain',
				'content' => '<!-- wp:paragraph --><p>Hello there.</p><!-- /wp:paragraph -->',
			)
		);

		$this->assertSame( array( 'core/navigation ref !' ), $this->as_written( $created['removed']['attributes'] ) );
		$this->assertStringContainsString( 'Navigation', $created['removed']['messages'][0] );
		$this->assertArrayNotHasKey( 'removed', $plain );

		$updated = $abilities->execute_update_pattern(
			array(
				'id'      => $plain['pattern']['id'],
				'content' => '<!-- wp:avatar {"userId":1,"size":48} /-->',
			)
		);

		$this->assertSame( array( 'core/avatar userId !' ), $this->as_written( $updated['removed']['attributes'] ) );
	}

	public function test_a_duplicate_a_plugin_copy_and_a_bulk_save_answer_with_what_was_removed() {
		$name = $this->hand_written( 'old', '<!-- wp:navigation {"ref":40} /-->' );
		$this->register_pattern( 'acme/menu', '<!-- wp:navigation {"ref":41} /-->', array( 'title' => 'Menu' ) );

		$copy   = $this->dispatch( 'POST', '/pattern-builder/v1/patterns', array( 'duplicateOf' => $name ) );
		$plugin = $this->dispatch( 'POST', '/pattern-builder/v1/patterns', array( 'fromPlugin' => 'acme/menu' ) );

		$this->assertStringContainsString( 'Navigation', $copy->get_data()['removed']['messages'][0] );
		$this->assertStringContainsString( 'Navigation', $plugin->get_data()['removed']['messages'][0] );

		$request = new WP_REST_Request( 'POST', '/pattern-builder/v1/process-theme' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_param( 'importImages', 'false' );
		$bulk = rest_get_server()->dispatch( $request )->get_data();

		$this->assertSame( array( 'pb-template-test/old' ), array_column( $bulk['removed'], 'pattern' ) );
		$this->assertStringContainsString( 'Navigation', $bulk['removed'][0]['messages'][0] );
	}

	public function test_a_title_keeps_its_latin_part_and_a_name_stays_short() {
		$this->assertSame( 'pb-template-test/hero', $this->store->available_theme_name( '日本語 Hero' ) );
		$this->assertSame( 'pb-template-test/party', $this->store->available_theme_name( '🎉 Party' ) );
		$this->assertSame( 'pb-template-test/50-off', $this->store->available_theme_name( '50% off' ) );
		$this->assertSame( 'pb-template-test/etc-passwd', $this->store->available_theme_name( '../../etc/passwd' ) );
		$this->assertLessThanOrEqual( strlen( 'pb-template-test/' ) + 80, strlen( $this->store->available_theme_name( str_repeat( 'long title ', 40 ) ) ) );

		$created = $this->store->create_theme_pattern( str_repeat( 'long title ', 40 ) );

		$this->assertNotWPError( $created );
		$this->assertFileExists( $created['pattern']->filePath );
	}

	/**
	 * A pattern created from blocks is filed as one created through an ability is: under
	 * the categories given, with the new ones declared in the theme once it is written.
	 */
	public function test_a_created_pattern_is_filed_and_its_new_categories_declared() {
		$created = $this->store->create_theme_pattern(
			'Filed',
			'<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->',
			false,
			array(
				'categories'     => array( 'featured' ),
				'new_categories' => array( 'case-studies' => 'Case Studies' ),
			)
		);

		$this->assertNotWPError( $created );
		$this->assertSame( array( 'featured', 'case-studies' ), $created['pattern']->categories );
		$this->assertStringContainsString( 'Categories: featured, case-studies', $this->written( 'filed.php' ) );
		$this->assertNotWPError( $created['categories'] );
		$this->assertSame( array( 'case-studies' => 'Case Studies' ), $created['categories']['added'] );
		$this->assertArrayHasKey( 'case-studies', \TwentyBellows\PatternBuilder\Pattern_Builder_Theme_Categories::declared() );

		// Registered for the rest of the request, which here is the rest of the suite.
		if ( WP_Block_Pattern_Categories_Registry::get_instance()->is_registered( 'case-studies' ) ) {
			unregister_block_pattern_category( 'case-studies' );
		}

		$plain = $this->store->create_theme_pattern( 'Unfiled' );

		$this->assertNull( $plain['categories'] );
	}
}
