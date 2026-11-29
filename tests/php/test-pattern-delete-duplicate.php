<?php
/**
 * Deleting a pattern that may be in use, duplicating one, and renaming one.
 *
 * @package PatternBuilder
 */

use TwentyBellows\PatternBuilder\Abstract_Pattern;
use TwentyBellows\PatternBuilder\Pattern_File_Store;

class Test_Pattern_Delete_Duplicate extends Pattern_Test_Case {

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
						'content' => "<!-- wp:paragraph -->\n<p>Hello</p>\n<!-- /wp:paragraph -->",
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
	 * Write a pattern file by hand.
	 *
	 * @param string $file File name under patterns/.
	 * @param string $contents File contents.
	 * @return string Absolute path.
	 */
	private function pattern_file( $file, $contents ) {
		$path = $this->theme_dir . '/patterns/' . $file;
		file_put_contents( $path, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		return $path;
	}

	/**
	 * A page that places a pattern.
	 *
	 * @param string $reference The reference comment.
	 * @return int Post ID.
	 */
	private function page_placing( $reference ) {
		return self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_title'   => 'Landing',
				'post_content' => $reference,
			)
		);
	}

	/**
	 * Dispatch a request.
	 *
	 * @param string $method HTTP method.
	 * @param string $route Route.
	 * @param array  $params Query parameters for a GET or DELETE, body parameters otherwise.
	 * @return WP_REST_Response
	 */
	private function dispatch( $method, $route, array $params = array() ) {
		$request = new WP_REST_Request( $method, $route );
		if ( in_array( $method, array( 'GET', 'DELETE' ), true ) ) {
			$request->set_query_params( $params );
		} else {
			$request->set_body_params( $params );
		}

		return rest_get_server()->dispatch( $request );
	}

	// Delete.

	public function test_a_pattern_nothing_uses_is_deleted_without_being_asked_twice() {
		$pattern = $this->theme_pattern();

		$response = $this->dispatch( 'DELETE', '/pattern-builder/v1/patterns/pb-template-test/hero' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['deleted'] );
		$this->assertFileDoesNotExist( $pattern->filePath );
	}

	public function test_a_pattern_in_use_is_not_deleted_and_the_answer_is_its_instances() {
		$pattern   = $this->theme_pattern();
		$reference = '<!-- wp:pattern {"slug":"pb-template-test/hero"} /-->';
		$page      = $this->page_placing( $reference );

		$response = $this->dispatch( 'DELETE', '/pattern-builder/v1/patterns/pb-template-test/hero' );
		$data     = $response->get_data();

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'pattern_builder_pattern_in_use', $data['code'] );
		$this->assertSame(
			array(
				'files'     => array(),
				'plugins'   => array(),
				'posts'     => array(
					array(
						'id'       => $page,
						'title'    => 'Landing',
						'postType' => 'page',
						'status'   => 'publish',
					),
				),
				'postTotal' => 1,
			),
			$data['data']['instances']
		);
		$this->assertFileExists( $pattern->filePath );
		$this->assertSame( $reference, get_post( $page )->post_content );
	}

	public function test_force_is_not_confirmation() {
		$pattern = $this->theme_pattern();
		$this->page_placing( '<!-- wp:pattern {"slug":"pb-template-test/hero"} /-->' );

		$response = $this->dispatch( 'DELETE', '/pattern-builder/v1/patterns/pb-template-test/hero', array( 'force' => 'true' ) );

		$this->assertSame( 409, $response->get_status() );
		$this->assertFileExists( $pattern->filePath );
	}

	public function test_a_confirmed_delete_goes_ahead_and_leaves_the_pages_as_they_were() {
		$pattern   = $this->theme_pattern();
		$reference = '<!-- wp:pattern {"slug":"pb-template-test/hero","content":{"headline":{"content":"Kept"}}} /-->';
		$page      = $this->page_placing( $reference );

		$response = $this->dispatch( 'DELETE', '/pattern-builder/v1/patterns/pb-template-test/hero', array( 'confirmed' => 'true' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'pb-template-test/hero', $response->get_data()['previous']['id'] );
		$this->assertFileDoesNotExist( $pattern->filePath );
		$this->assertSame( $reference, get_post( $page )->post_content );
	}

	public function test_theme_files_and_plugin_patterns_that_place_it_are_reported_not_refused() {
		$pattern   = $this->theme_pattern();
		$reference = '<!-- wp:pattern {"slug":"pb-template-test/hero"} /-->';
		file_put_contents( $this->theme_dir . '/templates/front-page.html', $reference ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->pattern_file( 'page.php', "<?php\n/**\n * Title: Page\n * Slug: pb-template-test/page\n */\n?>\n" . $reference . "\n" );
		$this->register_pattern( 'a-plugin/landing', $reference, array( 'title' => 'Landing' ) );

		$refused = $this->dispatch( 'DELETE', '/pattern-builder/v1/patterns/pb-template-test/hero' );

		$this->assertSame( 409, $refused->get_status() );
		$instances = $refused->get_data()['data']['instances'];
		$this->assertSame(
			array(
				array(
					'kind' => 'pattern',
					'file' => 'patterns/page.php',
				),
				array(
					'kind' => 'template',
					'file' => 'templates/front-page.html',
				),
			),
			$instances['files']
		);
		$this->assertSame(
			array(
				array(
					'name'  => 'a-plugin/landing',
					'title' => 'Landing',
				),
			),
			$instances['plugins']
		);

		$confirmed = $this->dispatch( 'DELETE', '/pattern-builder/v1/patterns/pb-template-test/hero', array( 'confirmed' => 'true' ) );

		$this->assertSame( 200, $confirmed->get_status() );
		$this->assertFileDoesNotExist( $pattern->filePath );
		$this->assertSame( $reference, file_get_contents( $this->theme_dir . '/templates/front-page.html' ) );
	}

	public function test_the_instances_route_answers_for_a_theme_pattern_and_changes_nothing() {
		$pattern   = $this->theme_pattern();
		$reference = '<!-- wp:pattern {"slug":"pb-template-test/hero"} /-->';
		$pages     = self::factory()->post->create_many(
			12,
			array(
				'post_type'    => 'page',
				'post_content' => $reference,
			)
		);
		file_put_contents( $this->theme_dir . '/parts/footer.html', $reference ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$response = $this->dispatch(
			'GET',
			'/pattern-builder/v1/instances',
			array(
				'type' => 'theme',
				'id'   => 'pb-template-test/hero',
			)
		);
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'files', 'plugins', 'posts', 'postTotal' ), array_keys( $data ) );
		$this->assertSame(
			array(
				array(
					'kind' => 'template-part',
					'file' => 'parts/footer.html',
				),
			),
			$data['files']
		);
		$this->assertSame( 12, $data['postTotal'] );
		$this->assertSame( array_slice( $pages, 0, 10 ), wp_list_pluck( $data['posts'], 'id' ) );
		$this->assertFileExists( $pattern->filePath );
	}

	public function test_the_instances_route_answers_for_a_user_pattern() {
		$block = self::factory()->post->create( array( 'post_type' => 'wp_block' ) );
		$page  = $this->page_placing( '<!-- wp:block {"ref":' . $block . '} /-->' );

		$data = $this->dispatch(
			'GET',
			'/pattern-builder/v1/instances',
			array(
				'type' => 'user',
				'id'   => (string) $block,
			)
		)->get_data();

		$this->assertSame( array( $page ), wp_list_pluck( $data['posts'], 'id' ) );
		$this->assertSame( 1, $data['postTotal'] );
	}

	public function test_the_instances_route_knows_no_pattern_it_was_not_given() {
		$response = $this->dispatch(
			'GET',
			'/pattern-builder/v1/instances',
			array(
				'type' => 'theme',
				'id'   => 'pb-template-test/nothing',
			)
		);

		$this->assertSame( 404, $response->get_status() );
	}

	public function test_the_instances_route_is_for_whoever_may_delete_the_pattern() {
		$this->theme_pattern();
		$block = self::factory()->post->create( array( 'post_type' => 'wp_block' ) );
		$ask   = function ( $type, $id ) {
			return $this->dispatch(
				'GET',
				'/pattern-builder/v1/instances',
				array(
					'type' => $type,
					'id'   => (string) $id,
				)
			)->get_status();
		};

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 200, $ask( 'user', $block ), 'an editor may delete a user pattern' );
		$this->assertSame( 403, $ask( 'theme', 'pb-template-test/hero' ), 'and may not delete a theme pattern' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $ask( 'user', $block ) );
	}

	public function test_a_post_the_user_may_not_read_is_counted_and_not_named() {
		$author    = self::factory()->user->create( array( 'role' => 'author' ) );
		$block     = self::factory()->post->create(
			array(
				'post_type'   => 'wp_block',
				'post_author' => $author,
			)
		);
		$reference = '<!-- wp:block {"ref":' . $block . '} /-->';
		$readable  = $this->page_placing( $reference );
		self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'draft',
				'post_title'   => 'Unannounced',
				'post_content' => $reference,
			)
		);

		wp_set_current_user( $author );
		$response = $this->dispatch(
			'GET',
			'/pattern-builder/v1/instances',
			array(
				'type' => 'user',
				'id'   => (string) $block,
			)
		);
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $readable ), wp_list_pluck( $data['posts'], 'id' ) );
		$this->assertSame( 2, $data['postTotal'] );
		$this->assertStringNotContainsString( 'Unannounced', wp_json_encode( $data ) );
	}

	public function test_a_user_pattern_in_use_is_deleted_only_once_confirmed() {
		$block     = self::factory()->post->create( array( 'post_type' => 'wp_block' ) );
		$reference = '<!-- wp:block {"ref":' . $block . '} /-->';
		$page      = $this->page_placing( $reference );
		$pattern   = Abstract_Pattern::from_post( get_post( $block ) );

		$refused = $this->store->delete_pattern( $pattern );

		$this->assertWPError( $refused );
		$this->assertSame( 'pattern_builder_pattern_in_use', $refused->get_error_code() );
		$this->assertSame( array( $page ), wp_list_pluck( $refused->get_error_data()['instances']['posts'], 'id' ) );
		$this->assertSame( 'publish', get_post_status( $block ) );

		$this->assertTrue( $this->store->delete_pattern( $pattern, true ) );
		$this->assertNull( get_post( $block ) );
		$this->assertSame( $reference, get_post( $page )->post_content );
	}

	public function test_a_user_pattern_nothing_uses_is_deleted() {
		$block = self::factory()->post->create( array( 'post_type' => 'wp_block' ) );

		$this->assertTrue( $this->store->delete_pattern( Abstract_Pattern::from_post( get_post( $block ) ) ) );
		$this->assertNull( get_post( $block ) );
	}

	public function test_a_user_pattern_is_not_deleted_by_someone_who_may_not() {
		$block = self::factory()->post->create( array( 'post_type' => 'wp_block' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$refused = $this->store->delete_pattern( Abstract_Pattern::from_post( get_post( $block ) ), true );

		$this->assertWPError( $refused );
		$this->assertSame( 'insufficient_permissions', $refused->get_error_code() );
		$this->assertNotNull( get_post( $block ) );
	}

	public function test_a_plugin_pattern_is_not_deleted() {
		$this->register_pattern( 'a-plugin/landing', '<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->' );

		$refused = $this->store->delete_pattern( $this->store->find_plugin_pattern( 'a-plugin/landing' ), true );

		$this->assertWPError( $refused );
		$this->assertSame( 'pattern_builder_plugin_pattern_is_read_only', $refused->get_error_code() );
		$this->assertSame( 404, $this->dispatch( 'DELETE', '/pattern-builder/v1/patterns/a-plugin/landing', array( 'confirmed' => 'true' ) )->get_status() );
		$this->assertTrue( WP_Block_Patterns_Registry::get_instance()->is_registered( 'a-plugin/landing' ) );
	}

	// Duplicate.

	public function test_duplicating_a_theme_pattern_makes_a_theme_pattern_with_every_header() {
		$source = $this->theme_pattern(
			'hero',
			array(
				'description'        => 'A big one',
				'categories'         => array( 'banner', 'featured' ),
				'keywords'           => array( 'big', 'loud' ),
				'blockTypes'         => array( 'core/post-content' ),
				'postTypes'          => array( 'page' ),
				'templateTypes'      => array( 'front-page' ),
				'viewportWidth'      => 1400,
				'inserter'           => false,
				'synced'             => true,
				'origin'             => 'studio-a/heroes/hero',
				'cloud'              => 'me/mine/hero',
				'additionalMetadata' => '@package Acme',
			)
		);
		$before = file_get_contents( $source->filePath );
		$blocks = wp_count_posts( 'wp_block' )->publish;

		$response = $this->dispatch( 'POST', '/pattern-builder/v1/patterns', array( 'duplicateOf' => 'pb-template-test/hero' ) );
		$data     = $response->get_data();

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( 'pb-template-test/hero-copy', $data['id'] );
		$this->assertSame( 'pb_pattern', $data['type'] );
		$this->assertSame( 'theme', $data['source'] );
		$this->assertSame( 'Hero (Copy)', $data['title']['raw'] );
		$this->assertSame( $blocks, wp_count_posts( 'wp_block' )->publish, 'no user pattern was made' );

		$copy = $this->store->find_theme_pattern( 'pb-template-test/hero-copy' );
		$this->assertSame( $this->theme_dir . '/patterns/hero-copy.php', $copy->filePath );

		foreach ( array( 'description', 'categories', 'keywords', 'blockTypes', 'postTypes', 'templateTypes', 'viewportWidth', 'inserter', 'synced', 'additionalMetadata', 'content' ) as $field ) {
			$this->assertSame( $source->{$field}, $copy->{$field}, $field );
		}

		$this->assertSame( 'studio-a/heroes/hero', $copy->origin, 'whose work it started as is still true of the copy' );
		$this->assertSame( '', $copy->cloud, 'the cloud copy is the original pattern\'s, not this one\'s' );
		$this->assertSame( $before, file_get_contents( $source->filePath ), 'the original is untouched' );
	}

	public function test_a_copy_of_a_plugin_pattern_is_duplicated_without_its_claim_to_be_that_copy() {
		$this->theme_pattern( 'hero', array( 'origin' => 'plugin:a-plugin/hero' ) );

		$this->dispatch( 'POST', '/pattern-builder/v1/patterns', array( 'duplicateOf' => 'pb-template-test/hero' ) );

		$this->assertSame( '', $this->store->find_theme_pattern( 'pb-template-test/hero-copy' )->origin );
		$this->assertSame( 'pb-template-test/hero', $this->store->find_copy_of_plugin_pattern( 'a-plugin/hero' )->name );
	}

	public function test_duplicating_twice_makes_two_patterns() {
		$this->theme_pattern();

		$first  = $this->dispatch( 'POST', '/pattern-builder/v1/patterns', array( 'duplicateOf' => 'pb-template-test/hero' ) )->get_data();
		$second = $this->dispatch( 'POST', '/pattern-builder/v1/patterns', array( 'duplicateOf' => 'pb-template-test/hero' ) )->get_data();

		$this->assertSame( 'pb-template-test/hero-copy', $first['id'] );
		$this->assertSame( 'pb-template-test/hero-copy-2', $second['id'] );
		$this->assertCount( 3, $this->store->get_theme_patterns() );
	}

	public function test_a_duplicate_does_not_write_over_a_file_another_pattern_lives_in() {
		$this->theme_pattern();
		$other    = "<?php\n/**\n * Title: Other\n * Slug: pb-template-test/other\n */\n?>\n<!-- wp:paragraph -->\n<p>Other</p>\n<!-- /wp:paragraph -->\n";
		$in_place = $this->pattern_file( 'hero-copy.php', $other );

		$data = $this->dispatch( 'POST', '/pattern-builder/v1/patterns', array( 'duplicateOf' => 'pb-template-test/hero' ) )->get_data();

		$this->assertSame( 'pb-template-test/hero-copy-2', $data['id'] );
		$this->assertSame( $other, file_get_contents( $in_place ) );
	}

	public function test_a_duplicate_takes_the_title_it_is_given() {
		$this->theme_pattern();

		$data = $this->dispatch(
			'POST',
			'/pattern-builder/v1/patterns',
			array(
				'duplicateOf' => 'pb-template-test/hero',
				'title'       => 'Second hero',
				'content'     => '<!-- wp:paragraph --><p>Ignored</p><!-- /wp:paragraph -->',
			)
		)->get_data();

		$this->assertSame( 'Second hero', $data['title']['raw'] );
		$this->assertSame( 'pb-template-test/hero-copy', $data['id'] );
		$this->assertStringContainsString( 'Hello', $data['content']['raw'] );
	}

	public function test_a_duplicate_keeps_the_php_a_save_writes_and_fetches_nothing() {
		$source = $this->pattern_file(
			'hero.php',
			"<?php\n/**\n * Title: Hero\n * Slug: pb-template-test/hero\n * Description: \n */\n?>\n"
			. "<!-- wp:paragraph -->\n<p><?php echo wp_kses_post( 'Hello there', 'pb-template-test' ); ?></p>\n<!-- /wp:paragraph -->\n\n"
			. "<!-- wp:image -->\n<figure class=\"wp-block-image\"><img src=\"<?php echo esc_url( get_theme_file_uri( 'assets/images/logo.png' ) ); ?>\" alt=\"\"/></figure>\n<!-- /wp:image -->\n\n"
			. "<!-- wp:image -->\n<figure class=\"wp-block-image\"><img src=\"https://elsewhere.example/photo.png\" alt=\"\"/></figure>\n<!-- /wp:image -->\n"
		);
		$this->assertFalse( Abstract_Pattern::file_has_custom_php( $source ) );

		$fetched = 0;
		$count   = static function ( $pre ) use ( &$fetched ) {
			++$fetched;

			return $pre;
		};
		add_filter( 'pre_http_request', $count );
		$response = $this->dispatch( 'POST', '/pattern-builder/v1/patterns', array( 'duplicateOf' => 'pb-template-test/hero' ) );
		remove_filter( 'pre_http_request', $count );

		$this->assertSame( 201, $response->get_status() );
		$written = file_get_contents( $this->theme_dir . '/patterns/hero-copy.php' );

		$this->assertStringContainsString( "<?php echo wp_kses_post( 'Hello there', 'pb-template-test' ); ?>", $written );
		$this->assertStringContainsString( "<?php echo esc_url( get_theme_file_uri( 'assets/images/logo.png' ) ); ?>", $written );
		$this->assertStringContainsString( 'https://elsewhere.example/photo.png', $written );
		$this->assertSame( 0, $fetched );
		$this->assertFalse( Abstract_Pattern::file_has_custom_php( $this->theme_dir . '/patterns/hero-copy.php' ) );
	}

	public function test_a_pattern_file_that_is_a_program_is_not_duplicated() {
		$this->pattern_file(
			'hero.php',
			"<?php\n/**\n * Title: Hero\n * Slug: pb-template-test/hero\n */\n?>\n<!-- wp:paragraph -->\n<p><?php echo esc_html( get_bloginfo( 'name' ) ); ?></p>\n<!-- /wp:paragraph -->\n"
		);

		$response = $this->dispatch( 'POST', '/pattern-builder/v1/patterns', array( 'duplicateOf' => 'pb-template-test/hero' ) );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'pattern_file_has_custom_php', $response->get_data()['code'] );
		$this->assertSame( array( 'hero.php' ), array_values( array_diff( scandir( $this->theme_dir . '/patterns' ), array( '.', '..' ) ) ) );
	}

	public function test_duplicating_a_user_pattern_makes_a_user_pattern() {
		$block = self::factory()->post->create(
			array(
				'post_type'    => 'wp_block',
				'post_title'   => 'Callout',
				'post_content' => '<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->',
			)
		);
		update_post_meta( $block, 'wp_pattern_sync_status', 'unsynced' );
		update_post_meta( $block, Pattern_File_Store::META_ORIGIN, 'studio-a/heroes/hero' );
		update_post_meta( $block, Pattern_File_Store::META_CLOUD, 'me/mine/callout' );
		wp_set_object_terms( $block, array( 'banner' ), 'wp_pattern_category' );

		$response = $this->dispatch( 'POST', '/pattern-builder/v1/patterns', array( 'duplicateOf' => $block ) );
		$data     = $response->get_data();

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( 'wp_block', $data['type'] );
		$this->assertSame( 'user', $data['source'] );
		$this->assertNotSame( $block, $data['id'] );
		$this->assertSame( array(), $this->store->get_theme_patterns(), 'no theme pattern was made' );

		$copy = get_post( $data['id'] );
		$this->assertSame( 'wp_block', $copy->post_type );
		$this->assertSame( 'Callout (Copy)', $copy->post_title );
		$this->assertSame( get_post( $block )->post_content, $copy->post_content );
		$this->assertSame( 'unsynced', get_post_meta( $copy->ID, 'wp_pattern_sync_status', true ) );
		$this->assertSame( array( 'banner' ), wp_get_object_terms( $copy->ID, 'wp_pattern_category', array( 'fields' => 'slugs' ) ) );
		$this->assertSame( 'studio-a/heroes/hero', get_post_meta( $copy->ID, Pattern_File_Store::META_ORIGIN, true ) );
		$this->assertSame( '', get_post_meta( $copy->ID, Pattern_File_Store::META_CLOUD, true ) );
		$this->assertSame( 'me/mine/callout', get_post_meta( $block, Pattern_File_Store::META_CLOUD, true ) );
	}

	public function test_a_user_pattern_is_duplicated_backslashes_and_all() {
		$content = '<!-- wp:paragraph {"metadata":{"name":"A \u0022quoted\u0022 \u002d\u002d name"}} -->' . "\n<p>C:\\path</p>\n<!-- /wp:paragraph -->";
		$block   = self::factory()->post->create(
			array(
				'post_type'    => 'wp_block',
				'post_title'   => wp_slash( 'A \\ B' ),
				'post_content' => wp_slash( $content ),
			)
		);
		$this->assertSame( $content, get_post( $block )->post_content );
		$this->assertSame( 'A \\ B', get_post( $block )->post_title );

		$data = $this->dispatch( 'POST', '/pattern-builder/v1/patterns', array( 'duplicateOf' => $block ) )->get_data();

		$this->assertSame( $content, get_post( $data['id'] )->post_content );
		$this->assertSame( 'A \\ B (Copy)', get_post( $data['id'] )->post_title );
	}

	public function test_converting_to_a_user_pattern_keeps_its_backslashes() {
		$content = '<!-- wp:paragraph {"metadata":{"name":"A \u0022quoted\u0022 \u002d\u002d name"}} -->' . "\n<p>Hello</p>\n<!-- /wp:paragraph -->";
		$pattern = $this->theme_pattern( 'hero', array( 'content' => $content ) );
		$this->assertStringContainsString( '\u0022quoted\u0022', $pattern->content );

		$converted = $this->store->convert_theme_pattern_to_user( $pattern );

		$this->assertNotWPError( $converted );
		$this->assertSame( $pattern->content, get_post( $converted->id )->post_content );
	}

	public function test_a_user_copy_does_not_claim_to_be_the_copy_of_a_plugin_pattern() {
		$block = self::factory()->post->create( array( 'post_type' => 'wp_block' ) );
		update_post_meta( $block, Pattern_File_Store::META_ORIGIN, 'plugin:a-plugin/hero' );

		$data = $this->dispatch( 'POST', '/pattern-builder/v1/patterns', array( 'duplicateOf' => $block ) )->get_data();

		$this->assertSame( '', get_post_meta( $data['id'], Pattern_File_Store::META_ORIGIN, true ) );
		$this->assertSame( '', $data['origin'] );
	}

	public function test_only_a_user_pattern_the_library_lists_is_duplicated() {
		$draft   = self::factory()->post->create(
			array(
				'post_type'   => 'wp_block',
				'post_status' => 'draft',
			)
		);
		$trashed = self::factory()->post->create( array( 'post_type' => 'wp_block' ) );
		wp_trash_post( $trashed );
		$before = count( get_posts( array( 'post_type' => 'wp_block', 'post_status' => 'any', 'numberposts' => -1 ) ) );

		$this->assertSame( 404, $this->dispatch( 'POST', '/pattern-builder/v1/patterns', array( 'duplicateOf' => $draft ) )->get_status() );
		$this->assertSame( 404, $this->dispatch( 'POST', '/pattern-builder/v1/patterns', array( 'duplicateOf' => $trashed ) )->get_status() );
		$this->assertSame( $before, count( get_posts( array( 'post_type' => 'wp_block', 'post_status' => 'any', 'numberposts' => -1 ) ) ) );
	}

	public function test_an_editor_duplicates_a_user_pattern_and_not_a_theme_pattern() {
		$this->theme_pattern();
		$block = self::factory()->post->create(
			array(
				'post_type'  => 'wp_block',
				'post_title' => 'Callout',
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$user = $this->dispatch( 'POST', '/pattern-builder/v1/patterns', array( 'duplicateOf' => $block ) );

		$this->assertSame( 201, $user->get_status() );
		$this->assertSame( 'Callout (Copy)', get_post( $user->get_data()['id'] )->post_title );

		$theme = $this->dispatch( 'POST', '/pattern-builder/v1/patterns', array( 'duplicateOf' => 'pb-template-test/hero' ) );

		$this->assertSame( 403, $theme->get_status() );
		$this->assertNull( $this->store->find_theme_pattern( 'pb-template-test/hero-copy' ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->dispatch( 'POST', '/pattern-builder/v1/patterns', array( 'duplicateOf' => $block ) )->get_status() );
	}

	public function test_a_copy_of_a_cloud_pattern_is_named_in_the_themes_namespace() {
		$this->theme_pattern(
			'x',
			array(
				'name'  => 'studio/heroes/hero',
				'cloud' => 'studio/heroes/hero',
			)
		);
		$this->assertArrayHasKey( 'studio/heroes/hero', $this->store->cloud_names() );

		$data = $this->dispatch( 'POST', '/pattern-builder/v1/patterns', array( 'duplicateOf' => 'studio/heroes/hero' ) )->get_data();

		$this->assertSame( 'pb-template-test/hero-copy', $data['id'] );
		$this->assertSame( $this->theme_dir . '/patterns/hero-copy.php', $data['filePath'] );
		$this->assertSame( array( 'studio/heroes/hero' ), array_keys( $this->store->cloud_names() ) );
	}

	public function test_a_plugin_pattern_is_not_duplicated() {
		$this->register_pattern( 'a-plugin/landing', '<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->' );

		$response = $this->dispatch( 'POST', '/pattern-builder/v1/patterns', array( 'duplicateOf' => 'a-plugin/landing' ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'pattern_builder_plugin_pattern_is_copied', $response->get_data()['code'] );
		$this->assertSame( array(), $this->store->get_theme_patterns() );
	}

	public function test_nothing_is_duplicated_from_a_pattern_that_is_not_there() {
		$response = $this->dispatch( 'POST', '/pattern-builder/v1/patterns', array( 'duplicateOf' => 'pb-template-test/nothing' ) );

		$this->assertSame( 404, $response->get_status() );
	}

	// Rename.

	public function test_renaming_a_theme_pattern_changes_its_title_and_nothing_else() {
		$pattern   = $this->theme_pattern( 'hero', array( 'synced' => true ) );
		$before    = file_get_contents( $pattern->filePath );
		$reference = '<!-- wp:pattern {"slug":"pb-template-test/hero"} /-->';
		$page      = $this->page_placing( $reference );

		$response = $this->dispatch( 'PUT', '/pattern-builder/v1/patterns/pb-template-test/hero', array( 'title' => 'Renamed' ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'Renamed', $data['title']['raw'] );
		$this->assertSame( 'pb-template-test/hero', $data['id'] );
		$this->assertSame( 'pb-template-test/hero', $data['name'] );
		$this->assertSame( $pattern->filePath, $data['filePath'] );
		$this->assertSame( array( 'hero.php' ), array_values( array_diff( scandir( $this->theme_dir . '/patterns' ), array( '.', '..' ) ) ) );
		$this->assertSame( str_replace( ' * Title: Hero', ' * Title: Renamed', $before ), file_get_contents( $pattern->filePath ) );
		$this->assertSame( $reference, get_post( $page )->post_content );
	}

	public function test_renaming_rewrites_one_line_of_a_file_a_save_would_change() {
		$upload = wp_upload_dir()['baseurl'] . '/2026/11/photo.png';
		$path   = $this->pattern_file(
			'hero.php',
			"<?php\n/**\n * Title: Hero\n * Slug: pb-template-test/hero\n * Categories: banner\n *\n * @package Acme\n */\n?>\n"
			. "<!-- wp:paragraph -->\n<p><?php echo wp_kses_post( 'Hello there', 'pb-template-test' ); ?></p>\n<!-- /wp:paragraph -->\n"
			. "<!-- wp:image -->\n<figure class=\"wp-block-image\"><img src=\"" . $upload . "\" alt=\"\"/></figure>\n<!-- /wp:image -->\n"
			. "<!-- wp:paragraph --><p>Title: not this one</p><!-- /wp:paragraph -->\n"
		);
		$before = file_get_contents( $path );

		$fetched = 0;
		$count   = static function ( $pre ) use ( &$fetched ) {
			++$fetched;

			return $pre;
		};
		add_filter( 'pre_http_request', $count );
		$response = $this->dispatch( 'PUT', '/pattern-builder/v1/patterns/pb-template-test/hero', array( 'title' => 'Renamed */ now' ) );
		remove_filter( 'pre_http_request', $count );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'Renamed * / now', $response->get_data()['title']['raw'] );
		$this->assertSame( str_replace( ' * Title: Hero', ' * Title: Renamed * / now', $before ), file_get_contents( $path ) );
		$this->assertSame( 0, $fetched );
		$this->assertFalse( Abstract_Pattern::file_has_custom_php( $path ) );
		$this->assertSame( array( 'hero.php' ), array_values( array_diff( scandir( $this->theme_dir . '/patterns' ), array( '.', '..' ) ) ) );
	}

	public function test_a_pattern_file_that_is_a_program_can_be_renamed() {
		$path   = $this->pattern_file(
			'hero.php',
			"<?php\n/**\n * Title: Hero\n * Slug: pb-template-test/hero\n */\n?>\n<!-- wp:paragraph -->\n<p><?php echo esc_html( get_bloginfo( 'name' ) ); ?></p>\n<!-- /wp:paragraph -->\n"
		);
		$before = file_get_contents( $path );

		$response = $this->dispatch( 'PUT', '/pattern-builder/v1/patterns/pb-template-test/hero', array( 'title' => 'Renamed' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( str_replace( 'Title: Hero', 'Title: Renamed', $before ), file_get_contents( $path ) );

		$refused = $this->dispatch(
			'PUT',
			'/pattern-builder/v1/patterns/pb-template-test/hero',
			array(
				'title'       => 'Again',
				'description' => 'And more',
			)
		);

		$this->assertSame( 409, $refused->get_status(), 'anything more than the title is still a write of the whole file' );
	}

	public function test_renaming_a_user_pattern_changes_its_title_and_nothing_else() {
		$block     = self::factory()->post->create(
			array(
				'post_type'  => 'wp_block',
				'post_title' => 'Callout',
				'post_name'  => 'callout',
			)
		);
		$reference = '<!-- wp:block {"ref":' . $block . '} /-->';
		$page      = $this->page_placing( $reference );

		$response = $this->dispatch( 'POST', '/wp/v2/blocks/' . $block, array( 'title' => 'Renamed' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $block, $response->get_data()['id'] );
		$this->assertSame( 'Renamed', get_post( $block )->post_title );
		$this->assertSame( 'callout', get_post( $block )->post_name );
		$this->assertSame( $reference, get_post( $page )->post_content );
	}
}
