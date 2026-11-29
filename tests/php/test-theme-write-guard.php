<?php
/**
 * The one guard every change to a theme file passes: the host allows file changes, the web
 * server can write there, and the file is the active theme's and never its parent's.
 *
 * @package PatternBuilder
 */

use TwentyBellows\PatternBuilder\Abstract_Pattern;
use TwentyBellows\PatternBuilder\Pattern_Builder_API;
use TwentyBellows\PatternBuilder\Pattern_Builder_Abilities;
use TwentyBellows\PatternBuilder\Pattern_Builder_Assets;
use TwentyBellows\PatternBuilder\Pattern_Builder_Block_Style_Variations;
use TwentyBellows\PatternBuilder\Pattern_Builder_Cloud_Porter;
use TwentyBellows\PatternBuilder\Pattern_Builder_Migration;
use TwentyBellows\PatternBuilder\Pattern_Builder_References as References;
use TwentyBellows\PatternBuilder\Pattern_Builder_Security as Security;
use TwentyBellows\PatternBuilder\Pattern_Builder_Template_Store;
use TwentyBellows\PatternBuilder\Pattern_Builder_Theme_Json;
use TwentyBellows\PatternBuilder\Pattern_File_Store;

class Test_Theme_Write_Guard extends Pattern_Test_Case {

	const DISALLOWED = 'pattern_builder_file_mods_disallowed';
	const UNWRITABLE = 'pattern_builder_theme_not_writable';
	const PARENTS    = 'pattern_builder_parent_theme_read_only';

	/**
	 * The active (child) theme's directory.
	 *
	 * @var string
	 */
	private $child = '';

	/**
	 * The parent theme's directory.
	 *
	 * @var string
	 */
	private $parent = '';

	/**
	 * The store under test.
	 *
	 * @var Pattern_File_Store
	 */
	private $store;

	/**
	 * The contexts the `file_mod_allowed` filter was asked with.
	 *
	 * @var string[]
	 */
	private $contexts = array();

	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->child  = $this->use_a_template_theme( true );
		$this->parent = get_template_directory();
		$this->store  = new Pattern_File_Store();

		mkdir( $this->child . '/patterns' );
		mkdir( $this->parent . '/patterns' );
	}

	public function tear_down() {
		remove_filter( 'file_mod_allowed', array( $this, 'disallow' ), 10 );
		parent::tear_down();
	}

	/**
	 * Turn file changes off, as a host does.
	 *
	 * @return void
	 */
	private function disallow_file_mods() {
		add_filter( 'file_mod_allowed', array( $this, 'disallow' ), 10, 2 );
	}

	/**
	 * The `file_mod_allowed` filter.
	 *
	 * @param bool   $allowed Whether file changes are allowed.
	 * @param string $context What is asking.
	 * @return bool
	 */
	public function disallow( $allowed, $context ) {
		$this->contexts[] = $context;

		return false;
	}

	/**
	 * Write a pattern file.
	 *
	 * @param string $theme_dir Theme directory.
	 * @param string $file File name under patterns/.
	 * @param string $slug Pattern slug.
	 * @param string $content Block markup.
	 * @return string Absolute path.
	 */
	private function pattern_file( $theme_dir, $file, $slug, $content = '<!-- wp:paragraph --><p>Original</p><!-- /wp:paragraph -->' ) {
		$path = $theme_dir . '/patterns/' . $file;
		file_put_contents( $path, "<?php\n/**\n * Title: " . ucfirst( basename( $slug ) ) . "\n * Slug: $slug\n */\n?>\n$content\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->store->flush_pattern_caches();

		return $path;
	}

	/**
	 * A user pattern.
	 *
	 * @return WP_Post
	 */
	private function user_pattern() {
		return get_post(
			self::factory()->post->create(
				array(
					'post_type'    => 'wp_block',
					'post_title'   => 'Banner',
					'post_name'    => 'banner',
					'post_content' => '<!-- wp:paragraph --><p>Banner</p><!-- /wp:paragraph -->',
				)
			)
		);
	}

	/**
	 * Every file under a directory, with its contents.
	 *
	 * @param string $directory Directory.
	 * @return array path => contents.
	 */
	private function snapshot( $directory ) {
		$files   = array();
		$entries = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $directory, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $entries as $entry ) {
			if ( $entry->isFile() ) {
				$files[ $entry->getPathname() ] = file_get_contents( $entry->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			}
		}
		ksort( $files );

		return $files;
	}

	/**
	 * Assert a refusal by its code.
	 *
	 * @param string $code Expected error code.
	 * @param mixed  $result What the operation answered.
	 * @return void
	 */
	private function assertRefused( $code, $result ) {
		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code(), $result->get_error_message() );
	}

	// ---- The guard itself. ----

	public function test_the_guard_passes_a_file_of_the_active_theme_and_one_outside_any_theme() {
		$this->assertTrue( Security::guard_theme_write() );
		$this->assertTrue( Security::guard_theme_write( $this->child . '/patterns/new.php' ) );
		$this->assertTrue( Security::guard_theme_write( $this->child . '/assets/images/not-made-yet/x.png' ) );
		$this->assertTrue( Security::guard_theme_write( sys_get_temp_dir() . '/elsewhere.txt' ) );
	}

	public function test_the_guard_asks_wordpress_whether_file_changes_are_allowed_and_says_so_when_not() {
		$this->disallow_file_mods();

		$result = Security::guard_theme_write( $this->child . '/patterns/new.php' );

		$this->assertRefused( self::DISALLOWED, $result );
		$this->assertSame( array( Security::FILE_MOD_CONTEXT ), $this->contexts );
		$this->assertSame( 403, $result->get_error_data()['status'] );
		$this->assertStringContainsString( 'DISALLOW_FILE_MODS', $result->get_error_message() );
		$this->assertTrue( Security::is_guard_error( $result ) );
	}

	public function test_a_path_outside_the_theme_is_not_the_guards_business_even_with_file_changes_off() {
		$this->disallow_file_mods();

		$this->assertTrue( Security::guard_theme_write( sys_get_temp_dir() . '/elsewhere.txt' ) );
	}

	public function test_the_guard_refuses_a_parent_themes_file_and_names_it() {
		$result = Security::guard_theme_write( $this->parent . '/patterns/hero.php' );

		$this->assertRefused( self::PARENTS, $result );
		$this->assertStringContainsString( 'patterns/hero.php', $result->get_error_message() );
		$this->assertStringContainsString( 'pb-template-parent', $result->get_error_message() );
	}

	public function test_a_theme_whose_name_begins_with_its_parents_is_still_its_own() {
		$this->assertSame( 'active', Security::theme_of( $this->child . '/patterns/x.php' ) );
		$this->assertSame( 'parent', Security::theme_of( $this->parent . '/patterns/x.php' ) );
		$this->assertSame( '', Security::theme_of( $this->parent . '-sibling/patterns/x.php' ) );
		$this->assertWPError( Security::validate_file_path( $this->child . '/patterns-evil/x.php', array( $this->child . '/patterns' ) ) );
	}

	/**
	 * A file standing where a folder has to be made is as closed as a read-only folder, and
	 * is one the suite can make whoever it runs as.
	 */
	public function test_a_place_that_cannot_be_written_is_named() {
		file_put_contents( $this->child . '/assets', 'not a folder' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$result = Security::guard_theme_write( $this->child . '/assets/images/photo.png' );

		$this->assertRefused( self::UNWRITABLE, $result );
		$this->assertStringContainsString( 'write to assets in the active theme', $result->get_error_message() );
	}

	public function test_a_read_only_folder_refuses_a_write_and_a_delete() {
		if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
			$this->markTestSkipped( 'The superuser can write to a read-only folder, so there is nothing to refuse.' );
		}

		$path = $this->pattern_file( $this->child, 'hero.php', 'pb-template-test/hero' );
		chmod( $this->child . '/patterns', 0555 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod

		try {
			$this->assertRefused( self::UNWRITABLE, Security::guard_theme_write( $this->child . '/patterns/new.php' ) );
			$this->assertRefused( self::UNWRITABLE, Security::guard_theme_write( $path, true ) );
			$this->assertRefused( self::UNWRITABLE, $this->store->delete_theme_pattern( Abstract_Pattern::from_file( $path ) ) );
			$this->assertFalse( Security::theme_write_status()['allowed'] );
		} finally {
			chmod( $this->child . '/patterns', 0755 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		}
	}

	public function test_the_status_a_screen_is_told_carries_the_reason() {
		$this->assertSame(
			array(
				'allowed' => true,
				'code'    => '',
				'message' => '',
			),
			Security::theme_write_status()
		);

		$this->disallow_file_mods();
		$status = Security::theme_write_status();

		$this->assertFalse( $status['allowed'] );
		$this->assertSame( self::DISALLOWED, $status['code'] );
		$this->assertStringContainsString( 'does not allow file changes', $status['message'] );
	}

	// ---- File changes turned off: every door, and nothing changed behind it. ----

	public function test_no_pattern_is_written_updated_or_deleted_with_file_changes_off() {
		$path   = $this->pattern_file( $this->child, 'hero.php', 'pb-template-test/hero' );
		$before = $this->snapshot( $this->child );
		$this->disallow_file_mods();

		$new = new Abstract_Pattern(
			array(
				'title'   => 'New',
				'name'    => 'pb-template-test/new',
				'content' => '<!-- wp:paragraph --><p>New</p><!-- /wp:paragraph -->',
			)
		);
		$this->assertRefused( self::DISALLOWED, $this->store->update_theme_pattern( $new ) );
		$this->assertRefused( self::DISALLOWED, $this->store->update_theme_pattern_file( $new ) );

		$existing          = Abstract_Pattern::from_file( $path );
		$existing->content = '<!-- wp:paragraph --><p>Changed</p><!-- /wp:paragraph -->';
		$this->assertRefused( self::DISALLOWED, $this->store->update_theme_pattern( $existing ) );
		$this->assertRefused( self::DISALLOWED, $this->store->delete_theme_pattern( $existing ) );

		$this->assertSame( $before, $this->snapshot( $this->child ) );
	}

	/**
	 * The import of a pattern's images into the theme is the save's first write, so the save
	 * is refused before it.
	 */
	public function test_a_save_is_refused_before_its_images_are_imported() {
		$this->disallow_file_mods();
		$requests = 0;
		$count    = static function ( $preempt ) use ( &$requests ) {
			++$requests;

			return $preempt;
		};
		add_filter( 'pre_http_request', $count );

		$result = $this->store->update_theme_pattern(
			new Abstract_Pattern(
				array(
					'title'   => 'Pictured',
					'name'    => 'pb-template-test/pictured',
					'content' => '<!-- wp:image --><figure class="wp-block-image"><img src="' . home_url( '/wp-content/uploads/photo.png' ) . '" alt=""/></figure><!-- /wp:image -->',
				)
			)
		);
		remove_filter( 'pre_http_request', $count );

		$this->assertRefused( self::DISALLOWED, $result );
		$this->assertSame( 0, $requests );
		$this->assertDirectoryDoesNotExist( $this->child . '/assets' );
	}

	public function test_a_user_pattern_stays_one_with_file_changes_off() {
		$post = $this->user_pattern();
		$page = self::factory()->post->create( array( 'post_content' => '<!-- wp:block {"ref":' . $post->ID . '} /-->' ) );
		$this->disallow_file_mods();
		$before = $this->snapshot( $this->child );

		$result = $this->store->convert_user_pattern_to_theme( $post, Abstract_Pattern::from_post( $post ) );

		$this->assertRefused( self::DISALLOWED, $result );
		$this->assertSame( 'wp_block', get_post_type( $post->ID ) );
		$this->assertSame( '<!-- wp:block {"ref":' . $post->ID . '} /-->', get_post( $page )->post_content );
		$this->assertSame( $before, $this->snapshot( $this->child ) );
	}

	/**
	 * The file is the last thing a conversion to a user pattern touches, so whether it can
	 * go is asked before the post is made and the references are moved.
	 */
	public function test_a_theme_pattern_stays_one_with_file_changes_off() {
		$path = $this->pattern_file( $this->child, 'hero.php', 'pb-template-test/hero' );
		$page = self::factory()->post->create( array( 'post_content' => '<!-- wp:pattern {"slug":"pb-template-test/hero"} /-->' ) );
		$this->disallow_file_mods();

		$result = $this->store->convert_theme_pattern_to_user( Abstract_Pattern::from_file( $path ) );

		$this->assertRefused( self::DISALLOWED, $result );
		$this->assertFileExists( $path );
		$this->assertSame( '<!-- wp:pattern {"slug":"pb-template-test/hero"} /-->', get_post( $page )->post_content );
		$this->assertCount(
			0,
			get_posts(
				array(
					'post_type'   => 'wp_block',
					'post_status' => 'any',
				)
			)
		);
	}

	public function test_a_plugins_pattern_is_not_copied_with_file_changes_off() {
		$this->register_pattern( 'a-plugin/section', '<!-- wp:paragraph --><p>Section</p><!-- /wp:paragraph -->' );
		$this->register_pattern( 'a-plugin/page', '<!-- wp:pattern {"slug":"a-plugin/section"} /-->' );
		$this->disallow_file_mods();
		$before = $this->snapshot( $this->child );

		$result = $this->store->copy_plugin_pattern( $this->store->find_plugin_pattern( 'a-plugin/page' ) );

		$this->assertRefused( self::DISALLOWED, $result );
		$this->assertSame( $before, $this->snapshot( $this->child ) );
	}

	public function test_references_are_not_moved_in_files_or_rows_with_file_changes_off() {
		file_put_contents( $this->child . '/templates/index.html', '<!-- wp:block {"ref":42} /-->' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$page = self::factory()->post->create( array( 'post_content' => '<!-- wp:block {"ref":42} /-->' ) );
		$this->disallow_file_mods();

		$result = References::repoint_everywhere( 'ref:42', 'slug:pb-template-test/hero' );

		$this->assertRefused( self::DISALLOWED, $result );
		$this->assertSame( '<!-- wp:block {"ref":42} /-->', file_get_contents( $this->child . '/templates/index.html' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertSame( '<!-- wp:block {"ref":42} /-->', get_post( $page )->post_content );
	}

	public function test_no_template_is_written_or_deleted_with_file_changes_off() {
		$custom = $this->customize_template( 'wp_template', 'index', '<!-- wp:post-title /-->' );
		$before = $this->snapshot( $this->child );
		$store  = new Pattern_Builder_Template_Store();
		$this->disallow_file_mods();

		$this->assertRefused( self::DISALLOWED, $store->save( 'template', 'page', '<!-- wp:post-content /-->' ) );
		$this->assertRefused( self::DISALLOWED, $store->save( 'template-part', 'header', '<!-- wp:site-tagline /-->' ) );
		$this->assertRefused( self::DISALLOWED, $store->delete( 'template', 'index' ) );

		$this->assertSame( $before, $this->snapshot( $this->child ) );
		$this->assertSame( 'publish', get_post_status( $custom ), 'the customization was not folded or removed' );
	}

	public function test_theme_json_and_a_style_variation_are_not_written_with_file_changes_off() {
		$before = $this->snapshot( $this->child );
		$this->disallow_file_mods();

		$edited = Pattern_Builder_Theme_Json::edit(
			'theme',
			static function ( $config ) {
				$config['settings'] = array( 'appearanceTools' => true );

				return $config;
			}
		);
		$this->assertRefused( self::DISALLOWED, $edited );
		$this->assertRefused( self::DISALLOWED, Pattern_Builder_Theme_Json::save( 'theme', array( 'version' => 3 ) ) );

		$variation = Pattern_Builder_Block_Style_Variations::add(
			array(
				'slug'       => 'button-quiet',
				'blockTypes' => array( 'core/button' ),
				'styles'     => array( 'border' => array( 'radius' => '4px' ) ),
			)
		);
		$this->assertRefused( self::DISALLOWED, $variation );

		$this->assertSame( $before, $this->snapshot( $this->child ) );
	}

	public function test_an_image_is_not_stored_in_the_theme_with_file_changes_off_but_still_reaches_the_media_library() {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><rect width="10" height="10"/></svg>';
		$this->disallow_file_mods();

		$this->assertRefused( self::DISALLOWED, Pattern_Builder_Assets::store( 'mark.svg', $svg, 'theme' ) );
		$this->assertDirectoryDoesNotExist( $this->child . '/assets' );

		// A 1x1 PNG: the media library is not the theme, and takes it as before.
		$png    = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$stored = Pattern_Builder_Assets::store( 'dot.png', $png, 'media' );
		$this->assertNotWPError( $stored );
		$this->assertSame( 'media', $stored['destination'] );
	}

	/**
	 * An install into the theme is several files, so it is refused before anything is asked
	 * of the service.
	 */
	public function test_a_cloud_install_into_the_theme_is_refused_before_anything_is_downloaded() {
		$this->disallow_file_mods();
		$requests = 0;
		$count    = static function () use ( &$requests ) {
			++$requests;

			return new WP_Error( 'unexpected_request', 'The service was asked.' );
		};
		add_filter( 'pre_http_request', $count );

		$porter     = new Pattern_Builder_Cloud_Porter();
		$pattern    = $porter->install_cloud_pattern( 12, 'theme', true );
		$collection = $porter->install_collection( 3, 'starter', 'theme' );
		remove_filter( 'pre_http_request', $count );

		$this->assertRefused( self::DISALLOWED, $pattern );
		$this->assertRefused( self::DISALLOWED, $collection );
		$this->assertSame( 0, $requests );
	}

	public function test_the_migration_reports_the_files_it_could_not_rewrite() {
		$mirror = self::factory()->post->create(
			array(
				'post_type' => 'tbell_pattern_block',
				'post_name' => 'pb-template-test-x-x-hero',
			)
		);
		$child  = $this->pattern_file( $this->child, 'page.php', 'pb-template-test/page', '<!-- wp:block {"ref":' . $mirror . '} /-->' );
		$parent = $this->pattern_file( $this->parent, 'landing.php', 'pb-template-parent/landing', '<!-- wp:block {"ref":' . $mirror . '} /-->' );
		$before = file_get_contents( $parent ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		$report = ( new Pattern_Builder_Migration() )->migrate();

		$this->assertSame( array( $child ), $report['rewritten_files'] );
		$this->assertStringContainsString( '<!-- wp:pattern {"slug":"pb-template-test/hero"} /-->', file_get_contents( $child ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertSame( array( 'pb-template-parent/patterns/landing.php' ), $report['left_files'] );
		$this->assertSame( $before, file_get_contents( $parent ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	// ---- Where the refusal surfaces. ----

	public function test_the_rest_controller_answers_a_save_with_the_reason() {
		$this->pattern_file( $this->child, 'hero.php', 'pb-template-test/hero' );
		$this->disallow_file_mods();

		$request = new WP_REST_Request( 'PUT', '/pattern-builder/v1/patterns/pb-template-test/hero' );
		$request->set_body_params( array( 'content' => '<!-- wp:paragraph --><p>Changed</p><!-- /wp:paragraph -->' ) );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( self::DISALLOWED, $response->get_data()['code'] );
		$this->assertStringContainsString( 'does not allow file changes', $response->get_data()['message'] );

		$request  = new WP_REST_Request( 'DELETE', '/pattern-builder/v1/patterns/pb-template-test/hero' );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( self::DISALLOWED, $response->get_data()['code'] );
	}

	public function test_the_conversion_preview_says_it_before_the_question_is_asked() {
		new Pattern_Builder_API();
		do_action( 'rest_api_init' );
		$post = $this->user_pattern();
		$this->disallow_file_mods();

		$request = new WP_REST_Request( 'GET', '/pattern-builder/v1/conversion' );
		$request->set_query_params(
			array(
				'type' => 'user',
				'id'   => (string) $post->ID,
			)
		);
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( self::DISALLOWED, $response->get_data()['code'] );
	}

	public function test_an_agent_is_answered_with_the_same_error() {
		$this->pattern_file( $this->child, 'hero.php', 'pb-template-test/hero' );
		$abilities = new Pattern_Builder_Abilities();
		$this->disallow_file_mods();

		$created = $abilities->execute_create_pattern(
			array(
				'title'       => 'Agent made',
				'description' => 'A paragraph, written to check what an agent is told when the theme cannot be written.',
				'content'     => '<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->',
			)
		);
		$this->assertRefused( self::DISALLOWED, $created );

		$updated = $abilities->execute_update_pattern(
			array(
				'id'      => 'pb-template-test/hero',
				'content' => '<!-- wp:paragraph --><p>Changed</p><!-- /wp:paragraph -->',
			)
		);
		$this->assertRefused( self::DISALLOWED, $updated );

		$styled = $abilities->execute_set_global_styles(
			array(
				'destination' => 'theme',
				'styles'      => array( 'color' => array( 'background' => '#ffffff' ) ),
			)
		);
		$this->assertRefused( self::DISALLOWED, $styled );
	}

	// ---- The child-theme rule. ----

	public function test_a_slug_in_both_themes_is_the_active_themes_pattern() {
		$this->pattern_file( $this->parent, 'hero.php', 'pb-template-parent/hero', '<!-- wp:paragraph --><p>Parent</p><!-- /wp:paragraph -->' );
		$own = $this->pattern_file( $this->child, 'hero-override.php', 'pb-template-parent/hero', '<!-- wp:paragraph --><p>Child</p><!-- /wp:paragraph -->' );

		$found = $this->store->find_theme_pattern( 'pb-template-parent/hero' );
		$this->assertSame( $own, $found->filePath );
		$this->assertStringContainsString( 'Child', $found->content );
		$this->assertCount( 1, wp_list_filter( $this->store->get_theme_patterns(), array( 'name' => 'pb-template-parent/hero' ) ) );

		// WordPress resolves it the same way: the active theme's files are registered first.
		$registry = WP_Block_Patterns_Registry::get_instance();
		$this->assertFalse( $registry->is_registered( 'pb-template-parent/hero' ) );
		_register_theme_block_patterns();
		$registered = $registry->get_registered( 'pb-template-parent/hero' );
		$registry->unregister( 'pb-template-parent/hero' );

		$this->assertStringContainsString( 'Child', $registered['content'] );
	}

	public function test_a_parent_themes_patterns_are_still_listed() {
		$this->pattern_file( $this->parent, 'hero.php', 'pb-template-parent/hero' );
		$this->pattern_file( $this->child, 'own.php', 'pb-template-test/own' );

		$this->assertEqualsCanonicalizing(
			array( 'pb-template-parent/hero', 'pb-template-test/own' ),
			wp_list_pluck( $this->store->get_theme_patterns(), 'name' )
		);
	}

	public function test_editing_a_parent_themes_pattern_writes_it_into_the_active_theme() {
		$path   = $this->pattern_file( $this->parent, 'hero.php', 'pb-template-parent/hero' );
		$before = $this->snapshot( $this->parent );

		$pattern          = $this->store->find_theme_pattern( 'pb-template-parent/hero' );
		$pattern->content = '<!-- wp:paragraph --><p>Edited</p><!-- /wp:paragraph -->';
		$saved            = $this->store->update_theme_pattern( $pattern );

		$this->assertNotWPError( $saved );
		$this->assertSame( $before, $this->snapshot( $this->parent ), 'the parent theme is byte for byte what it was' );
		$this->assertSame( 'pb-template-parent/hero', $saved->name );
		$this->assertSame( $this->child . '/patterns/hero.php', $saved->filePath );
		$this->assertStringContainsString( 'Edited', $saved->content );
		$this->assertStringContainsString( 'Slug: pb-template-parent/hero', file_get_contents( $this->child . '/patterns/hero.php' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertStringContainsString( 'Edited', $this->store->find_theme_pattern( 'pb-template-parent/hero' )->content );
		$this->assertFileExists( $path );

		// A second save goes to the same file, even told the pattern's file is the parent's.
		$again           = clone $saved;
		$again->filePath = $path;
		$again->content  = '<!-- wp:paragraph --><p>Edited twice</p><!-- /wp:paragraph -->';
		$this->assertNotWPError( $this->store->update_theme_pattern( $again ) );

		$this->assertSame( $before, $this->snapshot( $this->parent ) );
		$this->assertCount( 1, glob( $this->child . '/patterns/*.php' ) );
		$this->assertStringContainsString( 'Edited twice', $this->store->find_theme_pattern( 'pb-template-parent/hero' )->content );
	}

	public function test_the_copy_does_not_take_the_file_of_another_pattern_of_the_active_themes() {
		$this->pattern_file( $this->parent, 'hero.php', 'pb-template-parent/hero' );
		$own    = $this->pattern_file( $this->child, 'hero.php', 'pb-template-test/hero', '<!-- wp:paragraph --><p>The child’s own</p><!-- /wp:paragraph -->' );
		$before = file_get_contents( $own ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		$pattern          = $this->store->find_theme_pattern( 'pb-template-parent/hero' );
		$pattern->content = '<!-- wp:paragraph --><p>Edited</p><!-- /wp:paragraph -->';
		$saved            = $this->store->update_theme_pattern( $pattern );

		$this->assertNotWPError( $saved );
		$this->assertSame( $this->child . '/patterns/hero-2.php', $saved->filePath );
		$this->assertSame( $before, file_get_contents( $own ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertStringContainsString( 'child’s own', $this->store->find_theme_pattern( 'pb-template-test/hero' )->content );
	}

	public function test_a_parent_themes_pattern_is_not_deleted() {
		$path   = $this->pattern_file( $this->parent, 'hero.php', 'pb-template-parent/hero' );
		$before = $this->snapshot( $this->parent );

		$result = $this->store->delete_theme_pattern( $this->store->find_theme_pattern( 'pb-template-parent/hero' ) );

		$this->assertRefused( self::PARENTS, $result );
		$this->assertStringContainsString( 'cannot be deleted from here', $result->get_error_message() );
		$this->assertStringContainsString( 'pb-template-parent', $result->get_error_message() );
		$this->assertSame( $before, $this->snapshot( $this->parent ) );

		$response = rest_get_server()->dispatch( new WP_REST_Request( 'DELETE', '/pattern-builder/v1/patterns/pb-template-parent/hero' ) );
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( self::PARENTS, $response->get_data()['code'] );
		$this->assertFileExists( $path );
	}

	public function test_deleting_the_active_themes_copy_gives_the_parents_back() {
		$this->pattern_file( $this->parent, 'hero.php', 'pb-template-parent/hero', '<!-- wp:paragraph --><p>Parent</p><!-- /wp:paragraph -->' );
		$own    = $this->pattern_file( $this->child, 'hero.php', 'pb-template-parent/hero', '<!-- wp:paragraph --><p>Child</p><!-- /wp:paragraph -->' );
		$before = $this->snapshot( $this->parent );

		$this->assertNotWPError( $this->store->delete_theme_pattern( $this->store->find_theme_pattern( 'pb-template-parent/hero' ) ) );

		$this->assertFileDoesNotExist( $own );
		$this->assertSame( $before, $this->snapshot( $this->parent ) );
		$this->assertStringContainsString( 'Parent', $this->store->find_theme_pattern( 'pb-template-parent/hero' )->content );
	}

	public function test_a_parent_themes_pattern_does_not_become_a_user_pattern() {
		$this->pattern_file( $this->parent, 'hero.php', 'pb-template-parent/hero' );
		$page   = self::factory()->post->create( array( 'post_content' => '<!-- wp:pattern {"slug":"pb-template-parent/hero"} /-->' ) );
		$before = $this->snapshot( $this->parent );

		$result = $this->store->convert_theme_pattern_to_user( $this->store->find_theme_pattern( 'pb-template-parent/hero' ) );

		$this->assertRefused( self::PARENTS, $result );
		$this->assertStringContainsString( 'cannot become a user pattern from here', $result->get_error_message() );
		$this->assertSame( $before, $this->snapshot( $this->parent ) );
		$this->assertSame( '<!-- wp:pattern {"slug":"pb-template-parent/hero"} /-->', get_post( $page )->post_content );
		$this->assertCount(
			0,
			get_posts(
				array(
					'post_type'   => 'wp_block',
					'post_status' => 'any',
				)
			)
		);
	}

	/**
	 * A reference in the parent theme's file is found, and since it cannot be rewritten the
	 * conversion that would orphan it does not happen.
	 */
	public function test_a_user_pattern_a_parent_theme_file_places_does_not_become_a_theme_pattern() {
		$post      = $this->user_pattern();
		$reference = '<!-- wp:block {"ref":' . $post->ID . '} /-->';
		file_put_contents( $this->parent . '/templates/single.html', $reference ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $this->child . '/templates/index.html', $reference ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$page   = self::factory()->post->create( array( 'post_content' => $reference ) );
		$parent = $this->snapshot( $this->parent );
		$child  = $this->snapshot( $this->child );

		$result = $this->store->convert_user_pattern_to_theme( $post, Abstract_Pattern::from_post( $post ) );

		$this->assertRefused( 'pattern_builder_unreachable_place', $result );
		$this->assertStringContainsString( 'pb-template-parent/templates/single.html', $result->get_error_message() );
		$this->assertSame(
			array(
				array(
					'kind'  => 'template',
					'file'  => 'templates/single.html',
					'theme' => 'pb-template-parent',
				),
			),
			$result->get_error_data()['blockers']
		);
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertSame( $parent, $this->snapshot( $this->parent ) );
		$this->assertSame( $child, $this->snapshot( $this->child ), 'no pattern file was written, and no reference moved' );
		$this->assertSame( 'wp_block', get_post_type( $post->ID ) );
		$this->assertSame( $reference, get_post( $page )->post_content );
		$this->assertNotSame( '', trim( do_blocks( $reference ) ), 'the reference still renders the pattern' );
	}

	public function test_the_preview_names_a_parent_themes_file_as_what_stops_the_conversion() {
		new Pattern_Builder_API();
		do_action( 'rest_api_init' );
		$post = $this->user_pattern();
		file_put_contents( $this->parent . '/templates/single.html', '<!-- wp:block {"ref":' . $post->ID . '} /-->' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $this->child . '/templates/index.html', '<!-- wp:block {"ref":' . $post->ID . '} /-->' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$request = new WP_REST_Request( 'GET', '/pattern-builder/v1/conversion' );
		$request->set_query_params(
			array(
				'type' => 'user',
				'id'   => (string) $post->ID,
			)
		);
		$data = rest_get_server()->dispatch( $request )->get_data();

		$this->assertSame(
			array(
				array(
					'kind'  => 'template',
					'file'  => 'templates/single.html',
					'theme' => 'pb-template-parent',
				),
			),
			$data['blockers']
		);
		$this->assertSame( array(), $data['files'] );
	}

	public function test_a_user_pattern_the_active_theme_places_becomes_a_theme_pattern_and_the_parent_is_untouched() {
		$post      = $this->user_pattern();
		$reference = '<!-- wp:block {"ref":' . $post->ID . '} /-->';
		file_put_contents( $this->child . '/templates/index.html', $reference ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$parent = $this->snapshot( $this->parent );

		$result = $this->store->convert_user_pattern_to_theme( $post, Abstract_Pattern::from_post( $post ), array(), $repointed );

		$this->assertNotWPError( $result );
		$this->assertSame( 'pb-template-test/banner', $result->name );
		$this->assertSame( $this->child . '/patterns/banner.php', $result->filePath );
		$this->assertSame( '<!-- wp:pattern {"slug":"pb-template-test/banner"} /-->', file_get_contents( $this->child . '/templates/index.html' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertSame( array( 'templates/index.html' ), wp_list_pluck( $repointed['files'], 'file' ) );
		$this->assertSame( $parent, $this->snapshot( $this->parent ) );
		$this->assertNull( get_post( $post->ID ) );
	}

	public function test_a_theme_pattern_a_parent_theme_file_places_is_blocked_like_any_theme_file() {
		$path = $this->pattern_file( $this->child, 'hero.php', 'pb-template-test/hero' );
		file_put_contents( $this->parent . '/templates/single.html', '<!-- wp:pattern {"slug":"pb-template-test/hero"} /-->' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$parent = $this->snapshot( $this->parent );

		$result = $this->store->convert_theme_pattern_to_user( Abstract_Pattern::from_file( $path ) );

		$this->assertRefused( 'pattern_builder_theme_places_pattern', $result );
		$this->assertStringContainsString( 'pb-template-parent/templates/single.html', $result->get_error_message() );
		$this->assertSame( $parent, $this->snapshot( $this->parent ) );
		$this->assertFileExists( $path );
	}

	public function test_a_rewrite_reaches_no_parent_theme_file_and_so_moves_nothing() {
		file_put_contents( $this->parent . '/templates/single.html', '<!-- wp:block {"ref":42} /-->' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $this->child . '/templates/index.html', '<!-- wp:block {"ref":42} /-->' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$page   = self::factory()->post->create( array( 'post_content' => '<!-- wp:block {"ref":42} /-->' ) );
		$parent = $this->snapshot( $this->parent );
		$child  = $this->snapshot( $this->child );

		$result = References::repoint_everywhere( 'ref:42', 'slug:pb-template-test/hero' );

		$this->assertRefused( 'pattern_builder_unreachable_place', $result );
		$this->assertSame( $parent, $this->snapshot( $this->parent ) );
		$this->assertSame( $child, $this->snapshot( $this->child ) );
		$this->assertSame( '<!-- wp:block {"ref":42} /-->', get_post( $page )->post_content );
	}

	public function test_a_rewrite_changes_the_active_themes_files_only() {
		file_put_contents( $this->child . '/templates/index.html', '<!-- wp:block {"ref":42} /-->' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$parent = $this->snapshot( $this->parent );

		$result = References::repoint_everywhere( 'ref:42', 'slug:pb-template-test/hero' );

		$this->assertNotWPError( $result );
		$this->assertSame( array( 'templates/index.html' ), wp_list_pluck( $result['files'], 'file' ) );
		$this->assertSame( '<!-- wp:pattern {"slug":"pb-template-test/hero"} /-->', file_get_contents( $this->child . '/templates/index.html' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertSame( $parent, $this->snapshot( $this->parent ) );
	}

	public function test_a_plugins_pattern_is_copied_into_the_active_theme() {
		$this->register_pattern( 'a-plugin/section', '<!-- wp:paragraph --><p>Section</p><!-- /wp:paragraph -->' );
		$parent = $this->snapshot( $this->parent );

		$result = $this->store->copy_plugin_pattern( $this->store->find_plugin_pattern( 'a-plugin/section' ) );

		$this->assertNotWPError( $result );
		$this->assertSame( $this->child . '/patterns/section.php', $result['pattern']->filePath );
		$this->assertSame( $parent, $this->snapshot( $this->parent ) );
	}

	public function test_theme_json_a_style_variation_and_an_image_go_into_the_active_theme() {
		$parent = $this->snapshot( $this->parent );

		$edited = Pattern_Builder_Theme_Json::edit(
			'theme',
			static function ( $config ) {
				$config['settings'] = array( 'appearanceTools' => true );

				return $config;
			}
		);
		$this->assertTrue( $edited );
		$this->assertTrue( json_decode( file_get_contents( $this->child . '/theme.json' ), true )['settings']['appearanceTools'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		$variation = Pattern_Builder_Block_Style_Variations::add(
			array(
				'slug'       => 'button-quiet',
				'blockTypes' => array( 'core/button' ),
				'styles'     => array( 'border' => array( 'radius' => '4px' ) ),
			)
		);
		$this->assertNotWPError( $variation );
		$this->assertFileExists( $this->child . '/styles/button-quiet.json' );

		$stored = Pattern_Builder_Assets::store( 'mark.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><rect width="10" height="10"/></svg>', 'theme' );
		$this->assertNotWPError( $stored );
		$this->assertFileExists( $this->child . '/assets/images/mark.svg' );

		$this->assertSame( $parent, $this->snapshot( $this->parent ) );
	}
}
