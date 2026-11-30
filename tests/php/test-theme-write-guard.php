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

require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';

/**
 * A filesystem that connects and then fails every write, as one does when the disk is full
 * or the file is locked: nothing a check beforehand can see.
 */
class WP_Filesystem_pb_failing_writes extends WP_Filesystem_Direct { // phpcs:ignore PEAR.NamingConventions.ValidClassName.Invalid, Generic.Files.OneObjectStructurePerFile.MultipleFound -- The name WP_Filesystem() builds from the method.
	/**
	 * A write that fails.
	 *
	 * @param string    $file File.
	 * @param string    $contents Contents.
	 * @param int|false $mode Mode.
	 * @return bool
	 */
	public function put_contents( $file, $contents, $mode = false ) {
		return false;
	}
}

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

	/**
	 * Folders outside the themes that the running test made.
	 *
	 * @var string[]
	 */
	private $scratch = array();

	/**
	 * Filters pointing the themes somewhere else, by hook.
	 *
	 * @var callable[]
	 */
	private $pointed = array();

	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->child  = $this->use_a_template_theme( true );
		$this->parent = get_template_directory();
		$this->store  = new Pattern_File_Store();

		mkdir( $this->child . '/patterns' );
		mkdir( $this->parent . '/patterns' );

		// Whoever the suite runs as: WordPress picks another method for a user who does not
		// own its files, which is a refusal of its own and has its own test.
		add_filter( 'filesystem_method', array( $this, 'direct' ) );
		unset( $GLOBALS['wp_filesystem'] );
	}

	/**
	 * The `filesystem_method` filter.
	 *
	 * @return string
	 */
	public function direct() {
		return 'direct';
	}

	public function tear_down() {
		remove_filter( 'file_mod_allowed', array( $this, 'disallow' ), 10 );
		remove_filter( 'filesystem_method', array( $this, 'direct' ) );
		remove_filter( 'wp_redirect', '__return_false' );
		unset( $GLOBALS['wp_filesystem'] );
		delete_transient( Pattern_Builder_Migration::RETRY_TRANSIENT );
		foreach ( $this->pointed as $hook => $callback ) {
			remove_filter( $hook, $callback, 99 );
		}
		$this->pointed = array();
		foreach ( $this->scratch as $directory ) {
			$this->remove_scratch( $directory );
		}
		$this->scratch = array();
		if ( is_link( $this->child . '/patterns' ) ) {
			unlink( $this->child . '/patterns' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}
		delete_option( Pattern_Builder_Migration::VERSION_OPTION );
		delete_option( Pattern_Builder_Migration::REPORT_OPTION );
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
	 * Remove a scratch folder and everything in it.
	 *
	 * @param string $directory Directory.
	 * @return void
	 */
	private function remove_scratch( $directory ) {
		foreach ( array_diff( (array) scandir( $directory ), array( '.', '..' ) ) as $name ) {
			$entry = $directory . '/' . $name;
			if ( is_dir( $entry ) && ! is_link( $entry ) ) {
				$this->remove_scratch( $entry );
			} else {
				unlink( $entry ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		rmdir( $directory ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}

	/**
	 * A folder of the test's own, outside every theme, removed with the test.
	 *
	 * @return string
	 */
	private function scratch_directory() {
		$directory = sys_get_temp_dir() . '/' . uniqid( 'pb-guard-', true );
		mkdir( $directory, 0777, true );
		$this->scratch[] = $directory;

		return $directory;
	}

	/**
	 * Make two folders the active theme's and its parent's, for the rest of the test.
	 *
	 * @param string $active The active theme's directory.
	 * @param string $parent The parent theme's directory.
	 * @return void
	 */
	private function point_themes_at( $active, $parent ) {
		$this->pointed = array(
			'stylesheet_directory' => static function () use ( $active ) {
				return $active;
			},
			'template_directory'   => static function () use ( $parent ) {
				return $parent;
			},
		);

		foreach ( $this->pointed as $hook => $callback ) {
			add_filter( $hook, $callback, 99 );
		}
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
		$root = $this->scratch_directory();
		mkdir( $root . '/acme/patterns', 0777, true );
		mkdir( $root . '/acme-child/patterns', 0777, true );
		$this->point_themes_at( $root . '/acme-child', $root . '/acme' );

		$this->assertSame( 'active', Security::theme_of( $root . '/acme-child/patterns/x.php' ) );
		$this->assertSame( 'parent', Security::theme_of( $root . '/acme/patterns/x.php' ) );
		$this->assertSame( '', Security::theme_of( $root . '/acme-sibling/patterns/x.php' ) );
		$this->assertTrue( Security::guard_theme_write( $root . '/acme-child/patterns/x.php' ) );
		$this->assertRefused( self::PARENTS, Security::guard_theme_write( $root . '/acme/patterns/x.php' ) );
		$this->assertWPError( Security::validate_file_path( $root . '/acme-child/patterns-evil/x.php', array( $root . '/acme-child/patterns' ) ) );
	}

	/**
	 * A folder of the theme's that is a link to somewhere outside both themes is still the
	 * theme's, so the host's say on file changes still holds there.
	 */
	public function test_a_linked_folder_of_the_active_themes_does_not_slip_past_the_guard() {
		$root = $this->scratch_directory();
		mkdir( $root . '/shared' );
		rmdir( $this->child . '/patterns' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		symlink( $root . '/shared', $this->child . '/patterns' );

		$this->assertSame( 'active', Security::theme_of( $this->child . '/patterns/hero.php' ) );
		$this->assertTrue( Security::guard_theme_write( $this->child . '/patterns/hero.php' ) );

		$this->disallow_file_mods();
		$this->assertRefused( self::DISALLOWED, Security::guard_theme_write( $this->child . '/patterns/hero.php' ) );
		$this->assertRefused( self::DISALLOWED, Security::safe_file_write( $this->child . '/patterns/hero.php', 'x', array( $this->child . '/patterns' ) ) );
		$this->assertFileDoesNotExist( $root . '/shared/hero.php' );

		unlink( $this->child . '/patterns' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
	}

	public function test_a_folder_of_the_active_themes_linked_into_the_parent_is_the_parents() {
		rmdir( $this->child . '/patterns' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		symlink( $this->parent . '/patterns', $this->child . '/patterns' );

		$this->assertSame( 'parent', Security::theme_of( $this->child . '/patterns/hero.php' ) );
		$this->assertRefused( self::PARENTS, Security::safe_file_write( $this->child . '/patterns/hero.php', 'x', array( $this->child . '/patterns' ) ) );
		$this->assertFileDoesNotExist( $this->parent . '/patterns/hero.php' );

		unlink( $this->child . '/patterns' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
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
			$this->assertRefused( self::UNWRITABLE, $this->store->delete_pattern( Abstract_Pattern::from_file( $path ), true ) );
			$this->assertFalse( Security::theme_write_status()['allowed'] );
			$this->assertFileExists( $path );
		} finally {
			chmod( $this->child . '/patterns', 0755 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		}
	}

	/**
	 * A theme whose own folder belongs to the deploy can keep a patterns folder that is
	 * written to, and a pattern save needs no more than that.
	 */
	public function test_a_read_only_theme_folder_with_a_writable_patterns_folder_can_be_saved_into() {
		if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
			$this->markTestSkipped( 'The superuser can write to a read-only folder, so there is nothing to tell apart.' );
		}

		chmod( $this->child, 0555 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod

		try {
			$this->assertTrue( Security::theme_write_status()['allowed'] );
			$this->assertTrue( $this->store->guard_conversion() );
			$this->assertRefused( self::UNWRITABLE, Security::guard_theme_write( $this->child . '/assets/images/x.png' ) );
		} finally {
			chmod( $this->child, 0755 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		}
	}

	/**
	 * With no patterns folder yet, the nearest folder above is what a save would write into;
	 * a file standing there is the refusal the suite can make whoever it runs as.
	 */
	public function test_the_status_probes_the_patterns_folder_or_the_nearest_folder_above_it() {
		rmdir( $this->child . '/patterns' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		$this->assertTrue( Security::theme_write_status()['allowed'] );

		$root = $this->scratch_directory();
		file_put_contents( $root . '/not-a-theme', 'a file' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->point_themes_at( $root . '/not-a-theme/child', $this->parent );

		$status = Security::theme_write_status();
		$this->assertFalse( $status['allowed'] );
		$this->assertSame( self::UNWRITABLE, $status['code'] );
	}

	public function test_the_status_a_screen_is_told_carries_the_reason() {
		$this->assertSame(
			array(
				'allowed' => true,
				'code'    => '',
				'message' => '',
				'note'    => '',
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

	/**
	 * The mirror posts are the only record of what each reference should become, so an
	 * upgrade that cannot rewrite the active theme's files does nothing, and waits.
	 */
	public function test_the_migration_waits_while_the_active_themes_files_cannot_be_written() {
		$mirror    = self::factory()->post->create(
			array(
				'post_type' => 'tbell_pattern_block',
				'post_name' => 'pb-template-test-x-x-hero',
			)
		);
		$reference = '<!-- wp:block {"ref":' . $mirror . '} /-->';
		$child     = $this->pattern_file( $this->child, 'page.php', 'pb-template-test/page', $reference );
		$page      = self::factory()->post->create( array( 'post_content' => $reference ) );
		$before    = file_get_contents( $child ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		update_option( Pattern_Builder_Migration::VERSION_OPTION, '1.4.0' );
		$migration = new Pattern_Builder_Migration();
		$this->disallow_file_mods();

		$migration->maybe_migrate();

		$report = get_option( Pattern_Builder_Migration::REPORT_OPTION );
		$this->assertStringContainsString( 'does not allow file changes', $report['blocked'] );
		$this->assertSame( array( 'pb-template-test/patterns/page.php' => array( $mirror => 'pb-template-test/hero' ) ), $report['blocked_files'] );
		$this->assertSame( '1.4.0', get_option( Pattern_Builder_Migration::VERSION_OPTION ) );
		$this->assertNotNull( get_post( $mirror ), 'the record of what each reference becomes is kept' );
		$this->assertSame( $before, file_get_contents( $child ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertSame( '<!-- wp:pattern {"slug":"pb-template-test/hero"} /-->', get_post( $page )->post_content, 'a row needs no file written' );

		// Said on every screen for as long as it holds, with what to change by hand.
		foreach ( array( 1, 2 ) as $unused ) {
			$notice = get_echo( array( $migration, 'render_report_notice' ) );
			$this->assertStringContainsString( 'is not finished', $notice );
			$this->assertStringContainsString( 'does not allow file changes', $notice );
			$this->assertStringContainsString( 'pb-template-test/patterns/page.php', $notice );
			$this->assertStringContainsString( esc_html( 'wp:block {"ref":' . $mirror . '} becomes wp:pattern {"slug":"pb-template-test/hero"}' ), $notice );
		}

		// Not tried again within minutes, whatever has changed, and nothing is stored again.
		remove_filter( 'file_mod_allowed', array( $this, 'disallow' ), 10 );
		$migration->maybe_migrate();
		$this->assertSame( '1.4.0', get_option( Pattern_Builder_Migration::VERSION_OPTION ) );
		$this->assertSame( $report, get_option( Pattern_Builder_Migration::REPORT_OPTION ) );

		// Nor by the heartbeat, once it is due.
		delete_transient( Pattern_Builder_Migration::RETRY_TRANSIENT );
		add_filter( 'wp_doing_ajax', '__return_true' );
		$migration->maybe_migrate();
		remove_filter( 'wp_doing_ajax', '__return_true' );
		$this->assertSame( '1.4.0', get_option( Pattern_Builder_Migration::VERSION_OPTION ) );

		// And finished by the next screen an administrator opens.
		$migration->maybe_migrate();

		$this->assertSame( PATTERN_BUILDER_VERSION, get_option( Pattern_Builder_Migration::VERSION_OPTION ) );
		$this->assertNull( get_post( $mirror ) );
		$this->assertStringContainsString( '<!-- wp:pattern {"slug":"pb-template-test/hero"} /-->', file_get_contents( $child ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertStringNotContainsString( 'is not finished', get_echo( array( $migration, 'render_report_notice' ) ) );
	}

	/**
	 * A write can fail where the guard saw nothing wrong. The mirror posts stay until every
	 * file has been written, and the upgrade does not call itself done.
	 */
	public function test_the_migration_keeps_the_mirrors_when_a_file_could_not_be_written_after_all() {
		$mirror    = self::factory()->post->create(
			array(
				'post_type' => 'tbell_pattern_block',
				'post_name' => 'pb-template-test-x-x-hero',
			)
		);
		$reference = '<!-- wp:block {"ref":' . $mirror . '} /-->';
		$child     = $this->pattern_file( $this->child, 'page.php', 'pb-template-test/page', $reference );
		update_option( Pattern_Builder_Migration::VERSION_OPTION, '1.4.0' );
		$migration = new Pattern_Builder_Migration();

		remove_filter( 'filesystem_method', array( $this, 'direct' ) );
		$failing = static function () {
			return 'pb_failing_writes';
		};
		add_filter( 'filesystem_method', $failing );
		unset( $GLOBALS['wp_filesystem'] );

		$migration->maybe_migrate();

		remove_filter( 'filesystem_method', $failing );

		$report = get_option( Pattern_Builder_Migration::REPORT_OPTION );
		$this->assertNotEmpty( $report['blocked'] );
		$this->assertSame( array(), $report['rewritten_files'] );
		$this->assertSame( 0, $report['deleted_mirrors'] );
		$this->assertSame( array( 'pb-template-test/patterns/page.php' => array( $mirror => 'pb-template-test/hero' ) ), $report['blocked_files'] );
		$this->assertNotNull( get_post( $mirror ) );
		$this->assertSame( '1.4.0', get_option( Pattern_Builder_Migration::VERSION_OPTION ) );
		$this->assertStringContainsString( $reference, file_get_contents( $child ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertStringContainsString( 'is not finished', get_echo( array( $migration, 'render_report_notice' ) ) );
	}

	/**
	 * Where WordPress would need connection details to write a file and has none, every
	 * write fails however the folders are owned, so the guard and the status say so first.
	 */
	public function test_a_host_wordpress_cannot_write_files_on_is_refused_up_front() {
		remove_filter( 'filesystem_method', array( $this, 'direct' ) );
		$ftp = static function () {
			return 'ftpext';
		};
		add_filter( 'filesystem_method', $ftp );
		unset( $GLOBALS['wp_filesystem'] );
		$before = $this->snapshot( $this->child );

		$guard  = Security::guard_theme_write( $this->child . '/patterns/new.php' );
		$status = Security::theme_write_status();
		$saved  = $this->store->update_theme_pattern(
			new Abstract_Pattern(
				array(
					'title'   => 'New',
					'name'    => 'pb-template-test/new',
					'content' => '<!-- wp:paragraph --><p>New</p><!-- /wp:paragraph -->',
				)
			)
		);
		remove_filter( 'filesystem_method', $ftp );

		$this->assertRefused( 'pattern_builder_filesystem_unavailable', $guard );
		$this->assertSame( 403, $guard->get_error_data()['status'] );
		$this->assertTrue( Security::is_guard_error( $guard ) );
		$this->assertFalse( $status['allowed'] );
		$this->assertSame( 'pattern_builder_filesystem_unavailable', $status['code'] );
		$this->assertRefused( 'pattern_builder_filesystem_unavailable', $saved );
		$this->assertSame( $before, $this->snapshot( $this->child ) );
	}

	/**
	 * A parent's file the active theme has its own pattern for is not the one in use, so it
	 * is not something to fix.
	 */
	public function test_a_parent_file_the_active_theme_overrides_is_not_left_to_be_fixed() {
		$mirror    = self::factory()->post->create(
			array(
				'post_type' => 'tbell_pattern_block',
				'post_name' => 'pb-template-test-x-x-hero',
			)
		);
		$reference = '<!-- wp:block {"ref":' . $mirror . '} /-->';
		$this->pattern_file( $this->parent, 'landing.php', 'pb-template-parent/landing', $reference );
		$this->pattern_file( $this->parent, 'other.php', 'pb-template-parent/other', $reference );
		$this->pattern_file( $this->child, 'landing.php', 'pb-template-parent/landing', '<!-- wp:paragraph --><p>The child’s</p><!-- /wp:paragraph -->' );

		$report = ( new Pattern_Builder_Migration() )->migrate();

		$this->assertSame( array( 'pb-template-parent/patterns/other.php' ), array_keys( $report['left_files'] ) );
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

		update_option( Pattern_Builder_Migration::VERSION_OPTION, '1.4.0' );
		$migration = new Pattern_Builder_Migration();
		$migration->maybe_migrate();
		$report = get_option( Pattern_Builder_Migration::REPORT_OPTION );

		$this->assertSame( array( $child ), $report['rewritten_files'] );
		$this->assertStringContainsString( '<!-- wp:pattern {"slug":"pb-template-test/hero"} /-->', file_get_contents( $child ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertSame(
			array( 'pb-template-parent/patterns/landing.php' => array( $mirror => 'pb-template-test/hero' ) ),
			$report['left_files']
		);
		$this->assertSame( $before, file_get_contents( $parent ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertSame( PATTERN_BUILDER_VERSION, get_option( Pattern_Builder_Migration::VERSION_OPTION ) );

		// The notice says what each reference becomes, and stays until someone dismisses it.
		foreach ( array( 1, 2 ) as $unused ) {
			$notice = get_echo( array( $migration, 'render_report_notice' ) );
			$this->assertStringContainsString( 'pb-template-parent/patterns/landing.php', $notice );
			$this->assertStringContainsString( esc_html( 'wp:block {"ref":' . $mirror . '} becomes wp:pattern {"slug":"pb-template-test/hero"}' ), $notice );
			$this->assertStringContainsString( Pattern_Builder_Migration::DISMISS_ARG, $notice );
		}

		$this->assertStringContainsString( esc_url( admin_url( 'index.php?' . Pattern_Builder_Migration::DISMISS_ARG . '=1' ) ), $notice );

		add_filter( 'wp_redirect', '__return_false' );
		$_GET[ Pattern_Builder_Migration::DISMISS_ARG ] = '1';
		$_REQUEST['_wpnonce']                           = wp_create_nonce( Pattern_Builder_Migration::DISMISS_ARG );
		$migration->maybe_dismiss_left_files();
		unset( $_GET[ Pattern_Builder_Migration::DISMISS_ARG ], $_REQUEST['_wpnonce'] );

		$this->assertStringNotContainsString( 'landing.php', get_echo( array( $migration, 'render_report_notice' ) ) );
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

	// ---- A name's file, and whose it is. ----

	/**
	 * An agent names a pattern and carries no file. The file the name implies can be another
	 * pattern's, and is not written over.
	 */
	public function test_an_agents_update_of_a_parents_pattern_does_not_take_another_patterns_file() {
		$this->pattern_file( $this->parent, 'hero.php', 'pb-template-parent/hero' );
		$own    = $this->pattern_file( $this->child, 'hero.php', 'pb-template-test/hero', '<!-- wp:paragraph --><p>The child’s own</p><!-- /wp:paragraph -->' );
		$before = file_get_contents( $own ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$parent = $this->snapshot( $this->parent );

		$updated = ( new Pattern_Builder_Abilities() )->execute_update_pattern(
			array(
				'id'      => 'pb-template-parent/hero',
				'content' => '<!-- wp:paragraph --><p>Edited by an agent</p><!-- /wp:paragraph -->',
			)
		);

		$this->assertNotWPError( $updated );
		$this->assertSame( $before, file_get_contents( $own ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertSame( $parent, $this->snapshot( $this->parent ) );
		$this->assertStringContainsString( 'Slug: pb-template-parent/hero', file_get_contents( $this->child . '/patterns/hero-2.php' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertStringContainsString( 'Edited by an agent', $this->store->find_theme_pattern( 'pb-template-parent/hero' )->content );
		$this->assertStringContainsString( 'child’s own', $this->store->find_theme_pattern( 'pb-template-test/hero' )->content );
	}

	public function test_a_new_pattern_does_not_take_the_file_of_one_kept_under_its_name() {
		$other  = $this->pattern_file( $this->child, 'banner.php', 'pb-template-test/something-else' );
		$before = file_get_contents( $other ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$named  = array(
			'title' => 'Banner',
			'name'  => 'pb-template-test/banner',
		);

		$saved = $this->store->update_theme_pattern( new Abstract_Pattern( array_merge( $named, array( 'content' => '<!-- wp:paragraph --><p>Banner</p><!-- /wp:paragraph -->' ) ) ) );

		$this->assertNotWPError( $saved );
		$this->assertSame( $this->child . '/patterns/banner-2.php', $saved->filePath );
		$this->assertSame( $before, file_get_contents( $other ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		// Nor is that file what a delete by name removes.
		$this->store->delete_theme_pattern( new Abstract_Pattern( $named ) );
		$this->assertFileExists( $other );
		$this->assertFileDoesNotExist( $this->child . '/patterns/banner-2.php' );
	}

	// ---- Delete, duplicate and rename. ----

	/**
	 * Dispatch a request.
	 *
	 * @param string $method HTTP method.
	 * @param string $route Route.
	 * @param array  $params Parameters.
	 * @return WP_REST_Response
	 */
	private function dispatch( $method, $route, $params = array() ) {
		$request = new WP_REST_Request( $method, $route );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_body_params( $params );
		}

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Only the title changes, and the copy the active theme gets is the parent's file with
	 * that one line changed.
	 */
	public function test_retitling_a_parent_themes_pattern_writes_the_retitled_file_into_the_active_theme() {
		$path   = $this->pattern_file( $this->parent, 'hero.php', 'pb-template-parent/hero' );
		$parent = $this->snapshot( $this->parent );

		$response = $this->dispatch( 'PUT', '/pattern-builder/v1/patterns/pb-template-parent/hero', array( 'title' => 'Renamed Hero' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'Renamed Hero', $response->get_data()['title']['raw'] );
		$this->assertSame( $parent, $this->snapshot( $this->parent ) );
		$this->assertSame(
			str_replace( ' * Title: Hero', ' * Title: Renamed Hero', file_get_contents( $path ) ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			file_get_contents( $this->child . '/patterns/hero.php' ) // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		);
		$this->assertSame( 'Renamed Hero', $this->store->find_theme_pattern( 'pb-template-parent/hero' )->title );
	}

	/**
	 * A new slug is the new name written and the old file deleted. The old file is the
	 * parent's, which cannot go, so the change is refused before anything is written rather
	 * than leaving two patterns behind a success.
	 */
	public function test_a_parent_themes_pattern_is_not_given_a_new_slug() {
		$this->pattern_file( $this->parent, 'hero.php', 'pb-template-parent/hero' );
		$parent = $this->snapshot( $this->parent );
		$child  = $this->snapshot( $this->child );

		$response = $this->dispatch( 'PUT', '/pattern-builder/v1/patterns/pb-template-parent/hero', array( 'name' => 'pb-template-test/renamed' ) );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( self::PARENTS, $response->get_data()['code'] );
		$this->assertSame( $parent, $this->snapshot( $this->parent ) );
		$this->assertSame( $child, $this->snapshot( $this->child ) );
	}

	/**
	 * What would be written under the new name is one run's output, and what would be
	 * deleted is the program.
	 */
	public function test_a_pattern_file_that_is_a_program_is_not_given_a_new_slug() {
		$path   = $this->pattern_file( $this->child, 'hero.php', 'pb-template-test/hero', '<p><?php echo esc_html( get_bloginfo( \'name\' ) ); ?></p>' );
		$before = $this->snapshot( $this->child );

		$response = $this->dispatch( 'PUT', '/pattern-builder/v1/patterns/pb-template-test/hero', array( 'name' => 'pb-template-test/renamed' ) );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'pattern_file_has_custom_php', $response->get_data()['code'] );
		$this->assertSame( $before, $this->snapshot( $this->child ) );
		$this->assertFileExists( $path );
	}

	public function test_a_pattern_of_the_active_themes_is_given_a_new_slug() {
		$path = $this->pattern_file( $this->child, 'hero.php', 'pb-template-test/hero' );

		$response = $this->dispatch( 'PUT', '/pattern-builder/v1/patterns/pb-template-test/hero', array( 'name' => 'pb-template-test/renamed' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertFileDoesNotExist( $path );
		$this->assertFileExists( $this->child . '/patterns/renamed.php' );
	}

	/**
	 * Renaming a parent's pattern copies its file as text, and a program is not copied: it
	 * is refused as any other edit of one is.
	 */
	public function test_retitling_a_parent_themes_program_is_refused() {
		$this->pattern_file( $this->parent, 'hero.php', 'pb-template-parent/hero', '<p><?php echo esc_html( get_bloginfo( \'name\' ) ); ?></p>' );
		$parent = $this->snapshot( $this->parent );
		$child  = $this->snapshot( $this->child );

		$response = $this->dispatch( 'PUT', '/pattern-builder/v1/patterns/pb-template-parent/hero', array( 'title' => 'Renamed Hero' ) );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'pattern_file_has_custom_php', $response->get_data()['code'] );
		$this->assertSame( $parent, $this->snapshot( $this->parent ) );
		$this->assertSame( $child, $this->snapshot( $this->child ) );
	}

	// ---- A rename stays inside the comment it is written into. ----

	/**
	 * A file's tokens without its comments: everything in it that is not a comment's text.
	 *
	 * @param string $source PHP source.
	 * @return array
	 */
	private function code_of( $source ) {
		$code = array();

		foreach ( token_get_all( $source ) as $token ) {
			if ( ! is_array( $token ) ) {
				$code[] = $token;
			} elseif ( ! in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT, T_WHITESPACE ), true ) ) {
				$code[] = array( token_name( $token[0] ), $token[1] );
			}
		}

		return $code;
	}

	/**
	 * Headers and titles that would let a title out of its comment.
	 *
	 * @return array[] header, title.
	 */
	public function data_titles_that_would_leave_their_comment() {
		$long    = 'A hero section with a big image and a call to action button below it all';
		$payload = "X ?><?php file_put_contents( __DIR__ . '/pwned.txt', 'x' ); ?>";

		return array(
			'a line comment header'        => array( "<?php\n// Slug: pb-template-test/hero\n// Description: $long\n// Title: Hero\n?>\n", $payload ),
			'a hash comment header'        => array( "<?php\n# Slug: pb-template-test/hero\n# Description: $long\n# Title: Hero\n?>\n", $payload ),
			'a line comment, plain title'  => array( "<?php\n// Slug: pb-template-test/hero\n// Title: Hero\n?>\n", 'Renamed' ),
			'the title on a closing line'  => array( "<?php\n/**\n * Slug: pb-template-test/hero\n * Title: Hero */\n?>\n", 'Renamed' ),
			'a docblock, closing PHP'      => array( "<?php\n/**\n * Title: Hero\n * Slug: pb-template-test/hero\n */\n?>\n", $payload ),
			'a docblock, closing comment'  => array( "<?php\n/**\n * Title: Hero\n * Slug: pb-template-test/hero\n */\n?>\n", "X */ file_put_contents( __DIR__ . '/pwned.txt', 'x' ); /*" ),
			'a docblock, opening PHP'      => array( "<?php\n/**\n * Title: Hero\n * Slug: pb-template-test/hero\n */\n?>\n", "X <?php file_put_contents( __DIR__ . '/pwned.txt', 'x' );" ),
			'a block comment, closing PHP' => array( "<?php\n/*\n * Title: Hero\n * Slug: pb-template-test/hero\n */\n?>\n", $payload ),
		);
	}

	/**
	 * Whatever the header and whatever the title, the file afterwards is a file that parses,
	 * runs no code a title carried, and lists.
	 *
	 * @dataProvider data_titles_that_would_leave_their_comment
	 *
	 * @param string $header The file's header.
	 * @param string $title The title sent.
	 */
	public function test_a_title_never_leaves_its_comment( $header, $title ) {
		$path = $this->child . '/patterns/hero.php';
		file_put_contents( $path, $header . "<!-- wp:paragraph -->\n<p>Hi</p>\n<!-- /wp:paragraph -->\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->store->flush_pattern_caches();

		$original = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$response = $this->dispatch( 'PUT', '/pattern-builder/v1/patterns/pb-template-test/hero', array( 'title' => $title ) );
		$written  = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		$this->assertSame( $this->code_of( $original ), $this->code_of( $written ), $written );
		$this->assertNotEmpty( token_get_all( $written, TOKEN_PARSE ), $written );
		$listed = $this->store->find_theme_pattern( 'pb-template-test/hero' );
		$this->assertNotNull( $listed );
		$this->assertFileDoesNotExist( $this->child . '/patterns/pwned.txt' );

		if ( 200 === $response->get_status() ) {
			$this->assertSame( $listed->title, $response->get_data()['title']['raw'] );
			$this->assertStringContainsString( '<p>Hi</p>', $listed->content );
		}
	}

	public function test_a_rename_in_a_docblock_changes_that_one_line() {
		$path   = $this->pattern_file( $this->child, 'hero.php', 'pb-template-test/hero', '<p><?php echo esc_html__( \'Hello\', \'pb-template-test\' ); ?></p>' );
		$before = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		$response = $this->dispatch( 'PUT', '/pattern-builder/v1/patterns/pb-template-test/hero', array( 'title' => 'Renamed Hero' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( str_replace( ' * Title: Hero', ' * Title: Renamed Hero', $before ), file_get_contents( $path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	// ---- What else the theme takes, and says. ----

	public function test_a_parent_whose_patterns_folder_is_a_link_elsewhere_is_still_the_parents() {
		$root = $this->scratch_directory();
		mkdir( $root . '/shared' );
		rmdir( $this->parent . '/patterns' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		symlink( $root . '/shared', $this->parent . '/patterns' );
		$path = $this->pattern_file( $this->parent, 'hero.php', 'pb-template-parent/hero' );

		$this->assertSame( 'parent', Security::theme_of( $path ) );
		$this->assertRefused( self::PARENTS, $this->store->delete_theme_pattern( $this->store->find_theme_pattern( 'pb-template-parent/hero' ) ) );
		$this->assertFileExists( $root . '/shared/hero.php' );

		$mirror = self::factory()->post->create(
			array(
				'post_type' => 'tbell_pattern_block',
				'post_name' => 'pb-template-test-x-x-thing',
			)
		);
		$this->pattern_file( $this->parent, 'landing.php', 'pb-template-parent/landing', '<!-- wp:block {"ref":' . $mirror . '} /-->' );
		$before = file_get_contents( $root . '/shared/landing.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$report = ( new Pattern_Builder_Migration() )->migrate();

		$this->assertSame( array( 'pb-template-parent/patterns/landing.php' ), array_keys( $report['left_files'] ) );
		$this->assertSame( $before, file_get_contents( $root . '/shared/landing.php' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		unlink( $this->parent . '/patterns' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		mkdir( $this->parent . '/patterns' );
	}

	/**
	 * Patterns can be saved and something else cannot: the status says which, rather than
	 * only that all is well.
	 */
	public function test_the_status_notes_what_else_cannot_be_written() {
		file_put_contents( $this->child . '/assets', 'not a folder' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$status = Security::theme_write_status();

		$this->assertTrue( $status['allowed'] );
		$this->assertStringContainsString( 'cannot write to assets in the active theme', $status['note'] );
	}

	/**
	 * An image the theme would not take is the theme refusing the save, not an image
	 * quietly left pointing at the media library.
	 */
	public function test_a_save_whose_image_the_theme_refuses_is_refused() {
		file_put_contents( $this->child . '/assets', 'not a folder' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$serve = static function ( $preempt, $args ) {
			file_put_contents( $args['filename'], 'image bytes' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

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
		add_filter( 'pre_http_request', $serve, 10, 2 );

		$result = $this->store->update_theme_pattern(
			new Abstract_Pattern(
				array(
					'title'   => 'Pictured',
					'name'    => 'pb-template-test/pictured',
					'content' => '<!-- wp:image --><figure class="wp-block-image"><img src="' . home_url( '/wp-content/uploads/photo.png' ) . '" alt=""/></figure><!-- /wp:image -->',
				)
			)
		);
		remove_filter( 'pre_http_request', $serve, 10 );

		$this->assertRefused( self::UNWRITABLE, $result );
		$this->assertFileDoesNotExist( $this->child . '/patterns/pictured.php' );
	}

	public function test_duplicating_a_parent_themes_pattern_writes_the_copy_into_the_active_theme() {
		$this->pattern_file( $this->parent, 'hero.php', 'pb-template-parent/hero' );
		$parent = $this->snapshot( $this->parent );

		$response = $this->dispatch( 'POST', '/pattern-builder/v1/patterns', array( 'duplicateOf' => 'pb-template-parent/hero' ) );

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( 'pb-template-test/hero-copy', $response->get_data()['name'] );
		$this->assertFileExists( $this->child . '/patterns/hero-copy.php' );
		$this->assertSame( $parent, $this->snapshot( $this->parent ) );
	}

	/**
	 * Refused before anyone is asked to confirm it: the question of where it is used has no
	 * answer worth acting on.
	 */
	public function test_a_parent_themes_pattern_in_use_is_refused_rather_than_asked_about() {
		new Pattern_Builder_API();
		do_action( 'rest_api_init' );
		$this->pattern_file( $this->parent, 'hero.php', 'pb-template-parent/hero' );
		self::factory()->post->create( array( 'post_content' => '<!-- wp:pattern {"slug":"pb-template-parent/hero"} /-->' ) );
		$parent = $this->snapshot( $this->parent );
		$named  = array(
			'type' => 'theme',
			'id'   => 'pb-template-parent/hero',
		);

		$asked = $this->dispatch( 'GET', '/pattern-builder/v1/instances', $named );
		$this->assertSame( 403, $asked->get_status() );
		$this->assertSame( self::PARENTS, $asked->get_data()['code'] );
		$this->assertStringContainsString( 'cannot be deleted from here', $asked->get_data()['message'] );

		foreach ( array( array(), array( 'confirmed' => 'true' ) ) as $params ) {
			$deleted = $this->dispatch( 'DELETE', '/pattern-builder/v1/patterns/pb-template-parent/hero', $params );
			$this->assertSame( 403, $deleted->get_status() );
			$this->assertSame( self::PARENTS, $deleted->get_data()['code'] );
		}

		$this->assertSame( $parent, $this->snapshot( $this->parent ) );
	}

	public function test_a_parent_themes_file_that_places_a_pattern_is_named_with_its_theme() {
		new Pattern_Builder_API();
		do_action( 'rest_api_init' );
		$this->pattern_file( $this->child, 'hero.php', 'pb-template-test/hero' );
		$reference = '<!-- wp:pattern {"slug":"pb-template-test/hero"} /-->';
		file_put_contents( $this->parent . '/templates/index.html', $reference ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $this->child . '/templates/index.html', $reference ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$expected = array(
			array(
				'kind'  => 'template',
				'file'  => 'templates/index.html',
				'theme' => 'pb-template-parent',
			),
			array(
				'kind' => 'template',
				'file' => 'templates/index.html',
			),
		);
		$named    = array(
			'type' => 'theme',
			'id'   => 'pb-template-test/hero',
		);

		$asked = $this->dispatch( 'GET', '/pattern-builder/v1/instances', $named );
		$this->assertEqualsCanonicalizing( $expected, $asked->get_data()['files'] );

		$deleted = $this->dispatch( 'DELETE', '/pattern-builder/v1/patterns/pb-template-test/hero' );
		$this->assertSame( 409, $deleted->get_status() );
		$this->assertEqualsCanonicalizing( $expected, $deleted->get_data()['data']['instances']['files'] );
	}

	/**
	 * Reprocess All Theme Patterns, as the Configuration panel sends it.
	 *
	 * @param array $params The query the panel's settings make, such as `localize=true`.
	 * @return WP_REST_Response
	 */
	private function reprocess( $params = array() ) {
		new Pattern_Builder_API();
		do_action( 'rest_api_init' );
		$request = new WP_REST_Request( 'POST', '/pattern-builder/v1/process-theme' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_query_params( $params );

		return rest_get_server()->dispatch( $request );
	}

	public function test_reprocessing_the_theme_patterns_answers_the_guard_before_the_first_with_file_changes_off() {
		$this->pattern_file( $this->child, 'hero.php', 'pb-template-test/hero' );
		$before = $this->snapshot( $this->child );
		$this->disallow_file_mods();

		$response = $this->reprocess();

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( self::DISALLOWED, $response->get_data()['code'] );
		$this->assertSame( $before, $this->snapshot( $this->child ) );
	}

	public function test_reprocessing_the_theme_patterns_rewrites_the_active_themes_and_copies_none_of_the_parents() {
		$own    = $this->pattern_file( $this->child, 'hero.php', 'pb-template-test/hero' );
		$parent = $this->pattern_file( $this->parent, 'banner.php', 'pb-template-test/banner' );
		$this->pattern_file( $this->parent, 'footer.php', 'pb-template-test/footer' );
		$kept = $this->snapshot( $this->parent );

		$response = $this->reprocess( array( 'localize' => 'true' ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $data['success'] );
		$this->assertSame(
			array(
				'total'     => 1,
				'processed' => 1,
				'errors'    => 0,
				'parent'    => 2,
			),
			$data['stats']
		);
		$this->assertSame( 'Processed 1 of 1 theme patterns. Left 2 patterns of the parent theme, pb-template-parent, as they are: a parent theme’s files are read, never changed.', $data['message'] );
		$this->assertStringContainsString( "wp_kses_post( 'Original'", file_get_contents( $own ), 'the active theme’s own pattern was rewritten, localized as asked' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertSame( array( $own ), glob( $this->child . '/patterns/*.php' ) );
		$this->assertSame( $kept, $this->snapshot( $this->parent ) );
		$this->assertStringNotContainsString( 'wp_kses_post', file_get_contents( $parent ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	public function test_reprocessing_a_theme_with_no_parent_says_nothing_of_one() {
		switch_theme( 'pb-template-parent' );
		$this->pattern_file( $this->parent, 'banner.php', 'pb-template-parent/banner' );

		$data = $this->reprocess()->get_data();

		$this->assertSame( 0, $data['stats']['parent'] );
		$this->assertSame( 'Processed 1 of 1 theme patterns.', $data['message'] );
	}

	public function test_delete_duplicate_and_rename_answer_the_guard_with_file_changes_off() {
		new Pattern_Builder_API();
		do_action( 'rest_api_init' );
		$this->pattern_file( $this->child, 'hero.php', 'pb-template-test/hero' );
		self::factory()->post->create( array( 'post_content' => '<!-- wp:pattern {"slug":"pb-template-test/hero"} /-->' ) );
		$before = $this->snapshot( $this->child );
		$named  = array(
			'type' => 'theme',
			'id'   => 'pb-template-test/hero',
		);
		$this->disallow_file_mods();

		$responses = array(
			$this->dispatch( 'POST', '/pattern-builder/v1/patterns', array( 'duplicateOf' => 'pb-template-test/hero' ) ),
			$this->dispatch( 'PUT', '/pattern-builder/v1/patterns/pb-template-test/hero', array( 'title' => 'Renamed' ) ),
			$this->dispatch( 'DELETE', '/pattern-builder/v1/patterns/pb-template-test/hero' ),
			$this->dispatch( 'DELETE', '/pattern-builder/v1/patterns/pb-template-test/hero', array( 'confirmed' => 'true' ) ),
			$this->dispatch( 'GET', '/pattern-builder/v1/instances', $named ),
		);

		foreach ( $responses as $response ) {
			$this->assertSame( 403, $response->get_status() );
			$this->assertSame( self::DISALLOWED, $response->get_data()['code'] );
		}
		$this->assertSame( $before, $this->snapshot( $this->child ) );
	}

	public function test_a_user_pattern_is_still_duplicated_and_deleted_with_file_changes_off() {
		$post = $this->user_pattern();
		$this->disallow_file_mods();

		$copy = $this->store->duplicate_pattern( Abstract_Pattern::from_post( $post ) );
		$this->assertNotWPError( $copy );
		$this->assertTrue( $this->store->delete_pattern( Abstract_Pattern::from_post( $post ), true ) );
	}

	// ---- What else stops a conversion, and what the preview says. ----

	public function test_a_user_pattern_a_plugins_pattern_places_does_not_become_a_theme_pattern() {
		$post = $this->user_pattern();
		$this->register_pattern( 'a-plugin/landing', '<!-- wp:block {"ref":' . $post->ID . '} /-->' );
		$before = $this->snapshot( $this->child );

		$result = $this->store->convert_user_pattern_to_theme( $post, Abstract_Pattern::from_post( $post ) );

		$this->assertRefused( 'pattern_builder_unreachable_place', $result );
		$this->assertStringContainsString( 'a-plugin/landing', $result->get_error_message() );
		$this->assertStringContainsString( 'at their source', $result->get_error_message() );
		$this->assertSame( 'plugin-pattern', $result->get_error_data()['blockers'][0]['kind'] );
		$this->assertSame( 'wp_block', get_post_type( $post->ID ) );
		$this->assertSame( $before, $this->snapshot( $this->child ) );
	}

	public function test_the_preview_for_a_parent_themes_pattern_says_why_it_cannot_be_converted() {
		new Pattern_Builder_API();
		do_action( 'rest_api_init' );
		$this->pattern_file( $this->parent, 'hero.php', 'pb-template-parent/hero' );
		$named = array(
			'type' => 'theme',
			'id'   => 'pb-template-parent/hero',
		);

		$response = $this->dispatch( 'GET', '/pattern-builder/v1/conversion', $named );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( self::PARENTS, $response->get_data()['code'] );
		$this->assertStringContainsString( 'cannot become a user pattern from here', $response->get_data()['message'] );
	}
}
