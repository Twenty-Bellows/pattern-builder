<?php
/**
 * Save goes to the theme: the Site Editor's Save for a template or a template part.
 *
 * @package PatternBuilder
 */

use TwentyBellows\PatternBuilder\Pattern_Builder_Save_To_Theme;

class Test_Save_To_Theme extends Pattern_Test_Case {
	/**
	 * The active theme's directory.
	 *
	 * @var string
	 */
	private $theme_dir = '';

	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->theme_dir = $this->use_a_template_theme();
		add_filter( 'filesystem_method', array( $this, 'direct' ) );
		unset( $GLOBALS['wp_filesystem'] );
		Pattern_Builder_Save_To_Theme::set_enabled( true );
	}

	public function tear_down() {
		remove_filter( 'filesystem_method', array( $this, 'direct' ) );
		delete_option( Pattern_Builder_Save_To_Theme::OPTION );
		unset( $GLOBALS['wp_filesystem'] );
		parent::tear_down();
	}

	/**
	 * The `filesystem_method` filter: whoever the suite runs as, files are written directly.
	 *
	 * @return string
	 */
	public function direct() {
		return 'direct';
	}

	/**
	 * Send a request the way the Site Editor does.
	 *
	 * @param string $method HTTP method.
	 * @param string $route  Route.
	 * @param array  $body   Body parameters.
	 * @return WP_REST_Response
	 */
	private function request( $method, $route, $body = array() ) {
		$request = new WP_REST_Request( $method, $route );
		foreach ( $body as $key => $value ) {
			$request->set_param( $key, $value );
		}

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * A file of the active theme, as it is on disk.
	 *
	 * @param string $path Path inside the theme.
	 * @return string|null
	 */
	private function file( $path ) {
		clearstatcache();

		return file_exists( $this->theme_dir . '/' . $path ) ? file_get_contents( $this->theme_dir . '/' . $path ) : null;
	}

	/**
	 * How many template and template part rows the database holds.
	 *
	 * @return int
	 */
	private function rows() {
		return count(
			get_posts(
				array(
					'post_type'   => array( 'wp_template', 'wp_template_part' ),
					'post_status' => 'any',
					'numberposts' => -1,
				)
			)
		);
	}

	/**
	 * The active theme's theme.json.
	 *
	 * @return array
	 */
	private function theme_json() {
		return json_decode( $this->file( 'theme.json' ), true );
	}

	/**
	 * What the editor captured on one WordPress, with the fixture theme's name and address
	 * made this test's.
	 *
	 * @param string $version "7.2" or "6.8".
	 * @return array
	 */
	private function captured( $version ) {
		$json    = file_get_contents( __DIR__ . '/fixtures/save-to-theme/editor-' . $version . '.json' );
		$capture = json_decode( $json, true );
		$json    = str_replace(
			array( '\"theme\":\"simple-theme\"', $capture['siteUrl'] ),
			array( '\"theme\":\"' . get_stylesheet() . '\"', home_url() ),
			$json
		);

		return json_decode( $json, true );
	}

	/**
	 * Put the fixture theme's templates, parts and patterns where the captures expect them.
	 *
	 * @param array $capture What `captured()` returned.
	 * @return void
	 */
	private function use_the_captured_theme( $capture ) {
		mkdir( $this->theme_dir . '/patterns' );
		foreach ( $capture['files'] as $path => $content ) {
			file_put_contents( $this->theme_dir . '/' . $path, $content );
		}
		foreach ( $capture['patterns'] as $pattern ) {
			file_put_contents(
				$this->theme_dir . '/patterns/' . basename( $pattern['slug'] ) . '.php',
				"<?php\n/**\n * Title: {$pattern['title']}\n * Slug: {$pattern['slug']}\n" . ( $pattern['synced'] ? " * Synced: yes\n" : '' ) . " */\n?>\n{$pattern['content']}\n"
			);
			$this->register_pattern(
				$pattern['slug'],
				$pattern['content'],
				array(
					'title'       => $pattern['title'],
					'description' => $pattern['description'],
					'categories'  => $pattern['categories'],
				)
			);
			if ( $pattern['synced'] ) {
				$this->mark_synced( $pattern['slug'] );
			}
		}
	}

	/**
	 * Save one capture through the route and return the response.
	 *
	 * @param array  $capture What `captured()` returned.
	 * @param string $name    The capture's name.
	 * @return WP_REST_Response
	 */
	private function save_captured( $capture, $name ) {
		$save = $capture['saves'][ $name ];
		$base = 0 === strpos( $save['file'], 'parts/' ) ? 'template-parts' : 'templates';
		if ( isset( $save['fileContent'] ) ) {
			file_put_contents( $this->theme_dir . '/' . $save['file'], $save['fileContent'] );
		}
		$slug = basename( $save['file'], '.html' );

		return $this->request( 'PUT', '/wp/v2/' . $base . '/' . get_stylesheet() . '//' . $slug, array( 'content' => $save['saved'] ) );
	}

	/**
	 * The two WordPress versions the editor's output was captured on.
	 *
	 * @return array[]
	 */
	public function versions() {
		return array(
			'WordPress 7.2' => array( '7.2' ),
			'WordPress 6.8' => array( '6.8' ),
		);
	}

	public function test_the_switch_is_on_by_default_only_where_a_theme_is_being_built() {
		$this->assertTrue( Pattern_Builder_Save_To_Theme::default_for( 'local' ) );
		$this->assertTrue( Pattern_Builder_Save_To_Theme::default_for( 'development' ) );
		$this->assertTrue( Pattern_Builder_Save_To_Theme::default_for( 'staging' ) );
		$this->assertFalse( Pattern_Builder_Save_To_Theme::default_for( 'production' ) );

		delete_option( Pattern_Builder_Save_To_Theme::OPTION );
		$this->assertSame( Pattern_Builder_Save_To_Theme::default_for( wp_get_environment_type() ), Pattern_Builder_Save_To_Theme::is_enabled() );
	}

	public function test_a_stored_choice_wins_over_the_default_and_a_filter_over_both() {
		Pattern_Builder_Save_To_Theme::set_enabled( false );
		$this->assertFalse( Pattern_Builder_Save_To_Theme::is_enabled() );
		$this->assertSame( 'no', get_option( Pattern_Builder_Save_To_Theme::OPTION ) );

		Pattern_Builder_Save_To_Theme::set_enabled( true );
		$this->assertTrue( Pattern_Builder_Save_To_Theme::is_enabled() );

		add_filter( 'pattern_builder_save_to_theme', '__return_false' );
		$this->assertFalse( Pattern_Builder_Save_To_Theme::is_enabled() );
		$this->assertFalse( Pattern_Builder_Save_To_Theme::client_state()['enabled'] );
		remove_filter( 'pattern_builder_save_to_theme', '__return_false' );
	}

	public function test_the_switch_is_set_through_its_route_by_someone_who_can_edit_the_theme() {
		$response = $this->request( 'POST', '/pattern-builder/v1/save-to-theme', array( 'enabled' => false ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $response->get_data()['enabled'] );
		$this->assertFalse( Pattern_Builder_Save_To_Theme::is_enabled() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$response = $this->request( 'POST', '/pattern-builder/v1/save-to-theme', array( 'enabled' => true ) );
		$this->assertSame( 403, $response->get_status() );
		$this->assertFalse( Pattern_Builder_Save_To_Theme::is_enabled() );
	}

	public function test_uninstalling_removes_the_switch() {
		$this->assertStringContainsString( "delete_option( '" . Pattern_Builder_Save_To_Theme::OPTION . "' )", file_get_contents( dirname( __DIR__, 2 ) . '/uninstall.php' ) );
	}

	public function test_a_save_writes_the_file_and_leaves_nothing_in_the_database() {
		$content  = "<!-- wp:paragraph -->\n<p>Saved from the Site Editor</p>\n<!-- /wp:paragraph -->";
		$response = $this->request( 'PUT', '/wp/v2/templates/' . get_stylesheet() . '//index', array( 'content' => $content ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $content . "\n", $this->file( 'templates/index.html' ) );
		$this->assertSame( 0, $this->rows() );
		$this->assertSame( 'theme', $data['source'] );
		$this->assertSame( 0, $data['wp_id'] );
		$this->assertTrue( $data['has_theme_file'] );
		$this->assertSame( get_stylesheet() . '//index', $data['id'] );
		$this->assertSame( $content . "\n", $data['content']['raw'] );
		$this->assertSame( 'templates/index.html', $data[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ]['path'] );
		$this->assertSame( 'templates/index.html', $response->get_headers()[ Pattern_Builder_Save_To_Theme::RESPONSE_HEADER ] );
	}

	/**
	 * The editor is answered as core answers for the same template read from its file.
	 */
	public function test_the_answer_is_the_one_core_gives_for_the_file() {
		$saved = $this->request( 'PUT', '/wp/v2/template-parts/' . get_stylesheet() . '//header', array( 'content' => '<!-- wp:site-tagline /-->' ) )->get_data();
		$read  = $this->request( 'GET', '/wp/v2/template-parts/' . get_stylesheet() . '//header', array( 'context' => 'edit' ) )->get_data();

		unset( $saved[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ] );

		$this->assertSame( $read, $saved );
		$this->assertSame( 'header', $saved['area'] );
		$this->assertSame( 'publish', $saved['status'] );
		$this->assertSame( 0, $saved['author'] );
	}

	public function test_with_the_switch_off_a_save_is_core_s() {
		Pattern_Builder_Save_To_Theme::set_enabled( false );
		$before = $this->file( 'templates/index.html' );

		$data = $this->request( 'PUT', '/wp/v2/templates/' . get_stylesheet() . '//index', array( 'content' => '<!-- wp:site-tagline /-->' ) )->get_data();

		$this->assertSame( 'custom', $data['source'] );
		$this->assertGreaterThan( 0, $data['wp_id'] );
		$this->assertArrayNotHasKey( Pattern_Builder_Save_To_Theme::RESPONSE_FIELD, $data );
		$this->assertSame( $before, $this->file( 'templates/index.html' ) );
		$this->assertSame( 1, $this->rows() );
	}

	public function test_core_s_permission_check_still_decides_who_may_save() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$before = $this->file( 'templates/index.html' );

		$response = $this->request( 'PUT', '/wp/v2/templates/' . get_stylesheet() . '//index', array( 'content' => '<!-- wp:site-tagline /-->' ) );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'rest_cannot_manage_templates', $response->get_data()['code'] );
		$this->assertSame( $before, $this->file( 'templates/index.html' ) );
	}

	public function test_a_save_folds_a_customization_into_the_file() {
		$this->customize_template( 'wp_template', 'index', '<!-- wp:paragraph --><p>Customized</p><!-- /wp:paragraph -->' );

		$data = $this->request( 'PUT', '/wp/v2/templates/' . get_stylesheet() . '//index', array( 'content' => '<!-- wp:paragraph --><p>Edited again</p><!-- /wp:paragraph -->' ) )->get_data();

		$this->assertSame( 'theme', $data['source'] );
		$this->assertStringContainsString( 'Edited again', $this->file( 'templates/index.html' ) );
		$this->assertSame( 0, $this->rows() );
	}

	/**
	 * "Save to theme" on a customization nobody is editing sends no content.
	 */
	public function test_a_save_with_no_content_writes_the_customization_as_it_stands() {
		$this->customize_template( 'wp_template_part', 'header', '<!-- wp:paragraph --><p>A client changed this</p><!-- /wp:paragraph -->' );

		$data = $this->request( 'PUT', '/wp/v2/template-parts/' . get_stylesheet() . '//header' )->get_data();

		$this->assertSame( 'theme', $data['source'] );
		$this->assertStringContainsString( 'A client changed this', $this->file( 'parts/header.html' ) );
		$this->assertSame( 0, $this->rows() );
		$this->assertSame( 'parts/header.html', $data[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ]['path'] );
	}

	/**
	 * Reset is core's: it carries `source: theme`, removes the row and leaves the file.
	 */
	public function test_a_reset_is_left_to_core() {
		$this->customize_template( 'wp_template', 'index', '<!-- wp:paragraph --><p>Customized</p><!-- /wp:paragraph -->' );
		$before = $this->file( 'templates/index.html' );

		$data = $this->request( 'PUT', '/wp/v2/templates/' . get_stylesheet() . '//index', array( 'source' => 'theme' ) )->get_data();

		$this->assertSame( 'theme', $data['source'] );
		$this->assertArrayNotHasKey( Pattern_Builder_Save_To_Theme::RESPONSE_FIELD, $data );
		$this->assertSame( $before, $this->file( 'templates/index.html' ) );
		$this->assertSame( 0, $this->rows() );
	}

	public function test_nothing_is_written_when_the_site_is_upgraded_or_read() {
		$this->customize_template( 'wp_template', 'index', '<!-- wp:paragraph --><p>Customized</p><!-- /wp:paragraph -->' );
		$before = $this->file( 'templates/index.html' );

		$data = $this->request( 'GET', '/wp/v2/templates/' . get_stylesheet() . '//index', array( 'context' => 'edit' ) )->get_data();
		$this->request( 'GET', '/wp/v2/templates' );

		$this->assertSame( 'custom', $data['source'] );
		$this->assertSame( $before, $this->file( 'templates/index.html' ) );
		$this->assertSame( 1, $this->rows() );
	}

	public function test_a_host_that_allows_no_file_changes_fails_the_save_and_says_so() {
		add_filter( 'file_mod_allowed', '__return_false' );
		$before = $this->file( 'templates/index.html' );

		$response = $this->request( 'PUT', '/wp/v2/templates/' . get_stylesheet() . '//index', array( 'content' => '<!-- wp:site-tagline /-->' ) );
		remove_filter( 'file_mod_allowed', '__return_false' );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'pattern_builder_file_mods_disallowed', $response->get_data()['code'] );
		$this->assertStringContainsString( 'Save templates to the theme', $response->get_data()['message'] );
		$this->assertSame( $before, $this->file( 'templates/index.html' ) );
		$this->assertSame( 0, $this->rows() );
	}

	/**
	 * A failed write is a failed save: the database is not somewhere to fall back to.
	 */
	public function test_a_write_the_store_refuses_fails_the_save_and_leaves_no_row() {
		$before   = $this->file( 'templates/index.html' );
		$response = $this->request( 'PUT', '/wp/v2/templates/' . get_stylesheet() . '//index', array( 'content' => '<!-- wp:html --><?php echo 1; ?><!-- /wp:html -->' ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'pb_template_has_php', $response->get_data()['code'] );
		$this->assertSame( $before, $this->file( 'templates/index.html' ) );
		$this->assertSame( 0, $this->rows() );
	}

	public function test_a_parent_theme_s_template_is_saved_into_the_child() {
		$child  = $this->use_a_template_theme( true );
		$parent = get_template_directory();
		$before = file_get_contents( $parent . '/templates/single.html' );

		$data = $this->request( 'PUT', '/wp/v2/templates/' . get_stylesheet() . '//single', array( 'content' => '<!-- wp:post-title /-->' ) )->get_data();

		$this->assertSame( 'theme', $data['source'] );
		$this->assertSame( "<!-- wp:post-title /-->\n", file_get_contents( $child . '/templates/single.html' ) );
		$this->assertSame( $before, file_get_contents( $parent . '/templates/single.html' ) );
		$this->assertSame( 0, $this->rows() );
	}

	public function test_another_theme_s_template_is_left_to_core() {
		$post_id = self::factory()->post->create(
			array(
				'post_type'    => 'wp_template',
				'post_name'    => 'index',
				'post_content' => 'old',
				'post_status'  => 'publish',
			)
		);
		wp_set_post_terms( $post_id, 'some-other-theme', 'wp_theme' );

		$data = $this->request( 'PUT', '/wp/v2/templates/some-other-theme//index', array( 'content' => '<!-- wp:site-tagline /-->' ) )->get_data();

		$this->assertSame( $post_id, $data['wp_id'] );
		$this->assertArrayNotHasKey( Pattern_Builder_Save_To_Theme::RESPONSE_FIELD, $data );
	}

	public function test_a_new_template_becomes_a_file_with_its_title_in_theme_json() {
		$response = $this->request(
			'POST',
			'/wp/v2/templates',
			array(
				'slug'        => 'wp-custom-template-landing',
				'title'       => 'Landing',
				'description' => 'A landing page',
				'content'     => '<!-- wp:post-content /-->',
				'status'      => 'publish',
			)
		);
		$data     = $response->get_data();

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( get_stylesheet() . '//wp-custom-template-landing', $data['id'] );
		$this->assertStringEndsWith( '/wp/v2/templates/' . get_stylesheet() . '//wp-custom-template-landing', $response->get_headers()['Location'] );
		$this->assertSame( 'theme', $data['source'] );
		$this->assertSame( 'Landing', $data['title']['raw'] );
		$this->assertTrue( $data['is_custom'] );
		$this->assertSame( "<!-- wp:post-content /-->\n", $this->file( 'templates/wp-custom-template-landing.html' ) );
		$this->assertSame( 0, $this->rows() );

		$entry = array_column( $this->theme_json()['customTemplates'], null, 'name' )['wp-custom-template-landing'];
		$this->assertSame( 'Landing', $entry['title'] );
		$this->assertContains( 'post', $entry['postTypes'] );
		$this->assertContains( 'page', $entry['postTypes'] );
		$this->assertNotContains( 'attachment', $entry['postTypes'] );
	}

	/**
	 * WordPress names and places a template of its own hierarchy, so theme.json is not told.
	 */
	public function test_a_new_template_of_the_hierarchy_is_only_a_file() {
		$before = $this->file( 'theme.json' );
		$data   = $this->request(
			'POST',
			'/wp/v2/templates',
			array(
				'slug'    => 'single-post',
				'title'   => 'Single item: Post',
				'content' => '<!-- wp:post-title /-->',
			)
		)->get_data();

		$this->assertSame( 'theme', $data['source'] );
		$this->assertSame( "<!-- wp:post-title /-->\n", $this->file( 'templates/single-post.html' ) );
		$this->assertSame( $before, $this->file( 'theme.json' ) );
	}

	public function test_a_new_part_becomes_a_file_with_its_title_and_area_in_theme_json() {
		$response = $this->request(
			'POST',
			'/wp/v2/template-parts',
			array(
				'slug'    => 'site-footer',
				'title'   => 'Site Footer',
				'area'    => 'footer',
				'content' => '<!-- wp:site-title /-->',
			)
		);
		$data     = $response->get_data();

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( get_stylesheet() . '//site-footer', $data['id'] );
		$this->assertSame( 'footer', $data['area'] );
		$this->assertSame( 'Site Footer', $data['title']['raw'] );
		$this->assertSame( "<!-- wp:site-title /-->\n", $this->file( 'parts/site-footer.html' ) );
		$this->assertSame( 0, $this->rows() );
		$this->assertSame(
			array(
				'name'  => 'site-footer',
				'title' => 'Site Footer',
				'area'  => 'footer',
			),
			array_column( $this->theme_json()['templateParts'], null, 'name' )['site-footer']
		);
	}

	public function test_a_new_part_never_lands_on_a_file_that_is_there() {
		$before = $this->file( 'parts/header.html' );
		$data   = $this->request(
			'POST',
			'/wp/v2/template-parts',
			array(
				'slug'    => 'header',
				'title'   => 'Header',
				'area'    => 'header',
				'content' => '<!-- wp:site-tagline /-->',
			)
		)->get_data();

		$this->assertSame( get_stylesheet() . '//header-2', $data['id'] );
		$this->assertSame( $before, $this->file( 'parts/header.html' ) );
		$this->assertSame( "<!-- wp:site-tagline /-->\n", $this->file( 'parts/header-2.html' ) );
	}

	public function test_renaming_writes_the_title_and_keeps_the_markup() {
		$before = $this->file( 'parts/header.html' );
		$data   = $this->request( 'PUT', '/wp/v2/template-parts/' . get_stylesheet() . '//header', array( 'title' => 'Masthead' ) )->get_data();

		$this->assertSame( 'Masthead', $data['title']['raw'] );
		$this->assertSame( $before, $this->file( 'parts/header.html' ) );
		$this->assertSame( 'Masthead', array_column( $this->theme_json()['templateParts'], null, 'name' )['header']['title'] );
		$this->assertSame( 0, $this->rows() );
	}

	/**
	 * A template a client made in the Site Editor keeps being offered where it was.
	 */
	public function test_a_template_made_on_the_site_keeps_its_title_and_reach() {
		$post_id = $this->customize_template( 'wp_template', 'wp-custom-template-promo', '<!-- wp:post-content /-->' );
		wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => 'Promo',
			)
		);

		$data = $this->request( 'PUT', '/wp/v2/templates/' . get_stylesheet() . '//wp-custom-template-promo' )->get_data();

		$this->assertSame( 'theme', $data['source'] );
		$this->assertSame( 'Promo', $data['title']['raw'] );
		$this->assertSame( 0, $this->rows() );
		$entry = array_column( $this->theme_json()['customTemplates'], null, 'name' )['wp-custom-template-promo'];
		$this->assertContains( 'post', $entry['postTypes'] );
	}

	public function test_other_requests_are_not_touched() {
		$read = $this->request( 'GET', '/wp/v2/templates/' . get_stylesheet() . '//index', array( 'context' => 'edit' ) );
		$this->assertArrayNotHasKey( Pattern_Builder_Save_To_Theme::RESPONSE_FIELD, $read->get_data() );

		$page = $this->request(
			'POST',
			'/wp/v2/pages',
			array(
				'title'  => 'About',
				'status' => 'publish',
			)
		);
		$this->assertSame( 201, $page->get_status() );
		$this->assertSame( 'page', get_post_type( $page->get_data()['id'] ) );

		$menu = $this->request(
			'POST',
			'/wp/v2/navigation',
			array(
				'title'  => 'Menu',
				'status' => 'publish',
			)
		);
		$this->assertSame( 201, $menu->get_status() );
		$this->assertSame( 'wp_navigation', get_post_type( $menu->get_data()['id'] ) );
	}

	/**
	 * A row written some other way than the editor's save is not a save, and stays a row.
	 */
	public function test_only_the_rest_save_is_intercepted() {
		$before = $this->file( 'templates/index.html' );
		$this->customize_template( 'wp_template', 'index', '<!-- wp:site-tagline /-->' );

		$this->assertSame( 1, $this->rows() );
		$this->assertSame( $before, $this->file( 'templates/index.html' ) );
	}

	/**
	 * @dataProvider versions
	 */
	public function test_an_untouched_template_goes_back_with_every_reference( $version ) {
		$capture = $this->captured( $version );
		$this->use_the_captured_theme( $capture );
		$added = "\n\n<!-- wp:paragraph -->\n<p>Added in experiment</p>\n<!-- /wp:paragraph -->\n";
		add_filter( 'pattern_builder_is_editor_request', '__return_true' );

		$data = $this->save_captured( $capture, 'page' )->get_data();
		remove_filter( 'pattern_builder_is_editor_request', '__return_true' );

		$this->assertSame( rtrim( $capture['files']['templates/page.html'] ) . $added, $this->file( 'templates/page.html' ) );
		$this->assertSame( array(), $data[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ]['notes'] );
		$this->assertSame( 0, $this->rows() );
		// What the editor is sent back still holds the synced reference as a reference.
		$this->assertStringContainsString( '<!-- wp:pattern {"slug":"simple-theme/theme-synced-pattern"} /-->', $data['content']['raw'] );
	}

	/**
	 * @dataProvider versions
	 */
	public function test_a_reference_inside_a_block_goes_back( $version ) {
		$capture = $this->captured( $version );
		$this->use_the_captured_theme( $capture );
		$added = "\n\n<!-- wp:paragraph -->\n<p>Added in experiment</p>\n<!-- /wp:paragraph -->\n";

		$this->save_captured( $capture, 'header' );

		$this->assertSame( rtrim( $capture['files']['parts/header.html'] ) . $added, $this->file( 'parts/header.html' ) );
	}

	/**
	 * The editor gives a Navigation block the ID of the site's menu as soon as it shows one.
	 *
	 * @dataProvider versions
	 */
	public function test_a_navigation_block_is_written_without_this_site_s_menu( $version ) {
		$capture = $this->captured( $version );
		$this->use_the_captured_theme( $capture );
		$added = "\n\n<!-- wp:paragraph -->\n<p>Added in experiment</p>\n<!-- /wp:paragraph -->\n";

		$this->assertStringContainsString( '"ref":', $capture['saves']['footer']['saved'] );
		$this->save_captured( $capture, 'footer' );

		$this->assertSame( rtrim( $capture['files']['parts/footer.html'] ) . $added, $this->file( 'parts/footer.html' ) );
	}

	/**
	 * @dataProvider versions
	 */
	public function test_a_pattern_changed_in_the_template_is_written_as_blocks( $version ) {
		$capture = $this->captured( $version );
		$this->use_the_captured_theme( $capture );

		$data = $this->save_captured( $capture, 'editedPattern' )->get_data();
		$file = $this->file( 'templates/page.html' );

		$this->assertStringContainsString( 'Edited heading', $file );
		$this->assertStringNotContainsString( 'patternName', $file );
		$this->assertStringNotContainsString( 'An UNSYNCED pattern', $file );
		$this->assertStringNotContainsString( 'This is a Theme', $file );
		$this->assertSame( 0, substr_count( $file, '"slug":"simple-theme/theme-unsynced-pattern"' ) );
		$this->assertSame( 1, substr_count( $file, '<!-- wp:pattern {"slug":"simple-theme/theme-synced-pattern"} /-->' ) );
		$this->assertSame( 1, substr_count( $file, '<!-- wp:pattern {"slug":"simple-theme/theme-nested-test"} /-->' ) );
		$this->assertCount( 1, $data[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ]['notes'] );
		$this->assertStringContainsString( 'simple-theme/theme-unsynced-pattern', $data[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ]['notes'][0] );
	}

	/**
	 * The inserter marks what it places with the pattern's name, on both versions.
	 *
	 * @dataProvider versions
	 */
	public function test_a_theme_pattern_placed_from_the_inserter_is_written_as_a_reference( $version ) {
		$capture = $this->captured( $version );
		$this->use_the_captured_theme( $capture );

		$this->assertStringContainsString( '"patternName":"simple-theme/theme-unsynced-pattern"', $capture['saves']['insertedPattern']['saved'] );
		$this->save_captured( $capture, 'insertedPattern' );
		$file = $this->file( 'templates/page.html' );

		$this->assertStringEndsWith( "<!-- wp:template-part {\"slug\":\"footer\",\"tagName\":\"footer\"} /-->\n\n<!-- wp:pattern {\"slug\":\"simple-theme/theme-unsynced-pattern\"} /-->\n", $file );
		$this->assertStringNotContainsString( 'patternName', $file );
	}

	/**
	 * The editor rewrites a pattern as it loads it: on 7.2 a paragraph's `align` becomes a
	 * text-align style. That is not a change anyone made, and the pattern holds the theme's
	 * images, which only a reference can reach.
	 *
	 * @dataProvider versions
	 */
	public function test_a_pattern_the_editor_rewrote_on_load_is_still_the_pattern( $version ) {
		$capture = $this->captured( $version );
		$this->use_the_captured_theme( $capture );
		$save  = $capture['saves']['headerImage'];
		$added = "\n\n<!-- wp:paragraph -->\n<p>Added</p>\n<!-- /wp:paragraph -->\n";

		if ( '7.2' === $version ) {
			$this->assertStringContainsString( '/wp-content/themes/simple-theme/assets/images/', $save['saved'] );
			$this->assertStringContainsString( '"textAlign":"center"', $save['saved'] );
		}
		$response = $this->save_captured( $capture, 'headerImage' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( rtrim( $save['fileContent'] ) . $added, $this->file( 'parts/header.html' ) );
	}

	/**
	 * A copy that was changed is blocks, and blocks in a template cannot reach the theme's
	 * folder, so the copy would become a pattern of its own. Here its image is nowhere to be
	 * fetched from, so the save is refused, and the pattern begun for it is taken back.
	 */
	public function test_a_changed_copy_whose_media_cannot_be_moved_refuses_the_save_and_leaves_nothing() {
		$capture = $this->captured( '7.2' );
		$this->use_the_captured_theme( $capture );
		$capture['saves']['headerImage']['saved'] = str_replace( 'This is a Media and Text Block', 'Changed here', $capture['saves']['headerImage']['saved'] );
		$patterns                                 = glob( $this->theme_dir . '/patterns/*.php' );

		$response = $this->save_captured( $capture, 'headerImage' );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'pattern_builder_site_data', $response->get_data()['code'] );
		$this->assertStringContainsString( 'could not be moved into the theme', $response->get_data()['message'] );
		$this->assertSame( $capture['saves']['headerImage']['fileContent'], $this->file( 'parts/header.html' ) );
		$this->assertSame( $patterns, glob( $this->theme_dir . '/patterns/*.php' ) );
		$this->assertSame( 0, $this->rows() );
	}

	public function test_an_attribute_s_value_changed_in_a_copy_is_a_change() {
		$this->register_pattern( 'pb-test/row', "<!-- wp:group {\"layout\":{\"type\":\"constrained\"}} -->\n<div class=\"wp-block-group\"></div>\n<!-- /wp:group -->" );
		$file  = '<!-- wp:pattern {"slug":"pb-test/row"} /-->';
		$same  = "<!-- wp:group {\"layout\":{\"type\":\"constrained\"}} -->\n<div   class=\"wp-block-group\"></div>\n<!-- /wp:group -->";
		$other = "<!-- wp:group {\"layout\":{\"type\":\"flex\"}} -->\n<div class=\"wp-block-group\"></div>\n<!-- /wp:group -->";

		$this->assertSame( $file, Pattern_Builder_Save_To_Theme::restore_references( $same, array( $file ) ) );
		$this->assertSame( $other, Pattern_Builder_Save_To_Theme::restore_references( $other, array( $file ) ) );
	}

	/**
	 * @dataProvider versions
	 */
	public function test_an_image_from_the_media_library_refuses_the_save( $version ) {
		$capture = $this->captured( $version );
		$this->use_the_captured_theme( $capture );
		$before = $this->file( 'templates/page.html' );

		$response = $this->save_captured( $capture, 'withImage' );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'pattern_builder_site_data', $response->get_data()['code'] );
		$this->assertStringContainsString( 'core/image', $response->get_data()['message'] );
		$this->assertStringContainsString( '/wp-content/uploads/', $response->get_data()['message'] );
		$this->assertSame( $before, $this->file( 'templates/page.html' ) );
		$this->assertSame( 0, $this->rows() );
	}

	/**
	 * @dataProvider versions
	 */
	public function test_a_link_to_a_page_of_the_site_is_written_as_a_path( $version ) {
		$capture = $this->captured( $version );
		$this->use_the_captured_theme( $capture );

		$response = $this->save_captured( $capture, 'withLink' );
		$file     = $this->file( 'templates/page.html' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertStringContainsString( '<a href="/about/" data-type="page">About us</a>', $file );
		$this->assertStringContainsString( 'href="/about/">Go</a>', $file );
		$this->assertStringContainsString( 'https://example.com/logo.png', $file );
		$this->assertStringNotContainsString( wp_parse_url( home_url(), PHP_URL_HOST ), $file );
		$this->assertStringNotContainsString( 'data-id', $file );
	}

	/**
	 * @dataProvider versions
	 */
	public function test_a_synced_pattern_stored_on_the_site_refuses_the_save_and_is_named( $version ) {
		$capture = $this->captured( $version );
		$this->use_the_captured_theme( $capture );
		$pattern = self::factory()->post->create(
			array(
				'post_type'  => 'wp_block',
				'post_title' => 'Site Pattern',
			)
		);
		$capture['saves']['withSitePattern']['saved'] = str_replace( '"ref":' . $capture['ids']['pattern'], '"ref":' . $pattern, $capture['saves']['withSitePattern']['saved'] );
		$before                                       = $this->file( 'templates/page.html' );

		$response = $this->save_captured( $capture, 'withSitePattern' );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'pattern_builder_site_data', $response->get_data()['code'] );
		$this->assertStringContainsString( '“Site Pattern”', $response->get_data()['message'] );
		$this->assertStringContainsString( 'Move that pattern to the theme', $response->get_data()['message'] );
		$this->assertSame( $before, $this->file( 'templates/page.html' ) );
		$this->assertSame( 0, $this->rows() );
	}

	public function test_a_reference_the_editor_kept_stays_as_it_is() {
		$this->register_pattern( 'pb-test/hero', '<!-- wp:paragraph --><p>Hero</p><!-- /wp:paragraph -->' );
		$content = "<!-- wp:pattern {\"slug\":\"pb-test/hero\"} /-->\n\n<!-- wp:pattern {\"slug\":\"pb-test/missing\"} /-->";

		$this->assertSame( $content, Pattern_Builder_Save_To_Theme::restore_references( $content, array( $content ) ) );
	}

	public function test_a_pattern_of_several_blocks_goes_back_as_one_reference() {
		$this->register_pattern( 'pb-test/pair', "<!-- wp:paragraph -->\n<p>One</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph {\"dropCap\":false} -->\n<p>Two</p>\n<!-- /wp:paragraph -->" );
		$file  = "<!-- wp:group -->\n<div class=\"wp-block-group\"><!-- wp:pattern {\"slug\":\"pb-test/pair\"} /-->\n\n<!-- wp:site-title /--></div>\n<!-- /wp:group -->";
		$saved = "<!-- wp:group -->\n<div class=\"wp-block-group\"><!-- wp:paragraph -->\n<p>One</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Two</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:site-title /--></div>\n<!-- /wp:group -->";

		$this->assertSame( $file, Pattern_Builder_Save_To_Theme::restore_references( $saved, array( $file ) ) );
	}

	public function test_blocks_that_only_look_like_a_pattern_the_file_never_placed_stay_blocks() {
		$this->register_pattern( 'pb-test/hero', '<!-- wp:paragraph --><p>Hero</p><!-- /wp:paragraph -->' );
		$saved = "<!-- wp:paragraph -->\n<p>Hero</p>\n<!-- /wp:paragraph -->";

		$this->assertSame( $saved, Pattern_Builder_Save_To_Theme::restore_references( $saved, array( '<!-- wp:site-title /-->' ) ) );
	}

	/**
	 * A mark is trusted for the theme's own patterns only.
	 */
	public function test_a_marked_pattern_that_is_not_the_theme_s_stays_blocks_without_the_mark() {
		$this->register_pattern( 'pb-test/hero', '<!-- wp:paragraph --><p>Hero</p><!-- /wp:paragraph -->', array( 'title' => 'Hero' ) );
		$saved = "<!-- wp:paragraph {\"metadata\":{\"patternName\":\"pb-test/hero\",\"name\":\"Hero\"}} -->\n<p>Hero</p>\n<!-- /wp:paragraph -->";

		$this->assertSame( "<!-- wp:paragraph -->\n<p>Hero</p>\n<!-- /wp:paragraph -->", Pattern_Builder_Save_To_Theme::restore_references( $saved ) );
	}

	public function test_what_only_names_a_row_is_dropped() {
		$menu     = self::factory()->post->create(
			array(
				'post_type'   => 'wp_navigation',
				'post_status' => 'publish',
			)
		);
		$content  = '<!-- wp:image {"id":12,"sizeSlug":"large"} -->' . "\n" . '<figure class="wp-block-image size-large"><img src="https://example.com/a.png" alt="" class="wp-image-12"/></figure>' . "\n" . '<!-- /wp:image -->' . "\n\n"
			. '<!-- wp:navigation {"ref":' . $menu . '} -->' . "\n" . '<!-- wp:navigation-link {"label":"About","type":"page","id":7,"url":"' . home_url( '/about/' ) . '","kind":"post-type"} /-->' . "\n" . '<!-- /wp:navigation -->';
		$portable = Pattern_Builder_Save_To_Theme::without_site_data( $content );

		$this->assertSame(
			'<!-- wp:image {"sizeSlug":"large"} -->' . "\n" . '<figure class="wp-block-image size-large"><img src="https://example.com/a.png" alt=""/></figure>' . "\n" . '<!-- /wp:image -->' . "\n\n"
			. '<!-- wp:navigation -->' . "\n" . '<!-- wp:navigation-link {"label":"About","type":"page","url":"/about/","kind":"post-type"} /-->' . "\n" . '<!-- /wp:navigation -->',
			$portable['content']
		);
		$this->assertSame( array(), $portable['notes'] );
	}

	/**
	 * Without its ID a Navigation block shows the site's most recent menu, which a person
	 * who chose another one is told.
	 */
	public function test_a_menu_that_is_not_the_one_the_site_would_show_is_said() {
		$chosen = self::factory()->post->create(
			array(
				'post_type'   => 'wp_navigation',
				'post_status' => 'publish',
				'post_title'  => 'Footer links',
				'post_date'   => '2020-01-01 00:00:00',
			)
		);
		self::factory()->post->create(
			array(
				'post_type'   => 'wp_navigation',
				'post_status' => 'publish',
			)
		);

		$portable = Pattern_Builder_Save_To_Theme::without_site_data( '<!-- wp:navigation {"ref":' . $chosen . '} /-->' );

		$this->assertSame( '<!-- wp:navigation /-->', $portable['content'] );
		$this->assertCount( 1, $portable['notes'] );
		$this->assertStringContainsString( 'Navigation block named one of this site’s menus', $portable['notes'][0] );
	}

	/**
	 * Removing a filter changes what a list shows, so the person is told, as they are when
	 * a theme pattern is written.
	 */
	public function test_a_list_chosen_by_this_site_s_rows_loses_the_filter_and_says_so() {
		$portable = Pattern_Builder_Save_To_Theme::without_site_data(
			'<!-- wp:query {"queryId":1,"query":{"perPage":3,"postType":"post","inherit":false,"author":"4"}} -->' . "\n" . '<div class="wp-block-query"></div>' . "\n" . '<!-- /wp:query -->' . "\n\n"
			. '<!-- wp:latest-posts {"categories":[{"id":3}]} /-->'
		);

		$this->assertSame(
			'<!-- wp:query {"queryId":1,"query":{"perPage":3,"postType":"post","inherit":false}} -->' . "\n" . '<div class="wp-block-query"></div>' . "\n" . '<!-- /wp:query -->' . "\n\n"
			. '<!-- wp:latest-posts /-->',
			$portable['content']
		);
		$this->assertCount( 2, $portable['notes'] );
		$this->assertStringContainsString( 'Query Loop', $portable['notes'][0] );
		$this->assertStringContainsString( 'Latest Posts', $portable['notes'][1] );
	}

	public function test_a_query_that_names_no_row_is_written_as_it_is() {
		$content = '<!-- wp:query {"queryId":1,"query":{"perPage":3,"postType":"post","inherit":true}} -->' . "\n" . '<div class="wp-block-query"></div>' . "\n" . '<!-- /wp:query -->';

		$this->assertSame( $content, Pattern_Builder_Save_To_Theme::without_site_data( $content )['content'] );
	}

	public function test_a_file_in_the_theme_s_folder_refuses_the_save() {
		$refused = Pattern_Builder_Save_To_Theme::without_site_data(
			'<!-- wp:image -->' . "\n" . '<figure class="wp-block-image"><img src="' . content_url( '/themes/any/assets/logo.png' ) . '" alt=""/></figure>' . "\n" . '<!-- /wp:image -->'
		);

		$this->assertWPError( $refused );
		$this->assertStringContainsString( '/assets/logo.png', $refused->get_error_message() );
	}
}
