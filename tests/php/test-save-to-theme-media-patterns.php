<?php
/**
 * Whose a pattern made of a template's media is, and which saved blocks are the copy of a
 * pattern the file placed: what a save to the theme may write over, and what it moves
 * whole, the same on every WordPress.
 *
 * @package PatternBuilder
 */

use TwentyBellows\PatternBuilder\Pattern_Builder_Abilities;
use TwentyBellows\PatternBuilder\Pattern_Builder_Save_To_Theme;
use TwentyBellows\PatternBuilder\Pattern_File_Store;

class Test_Save_To_Theme_Media_Patterns extends Pattern_Test_Case {
	/**
	 * The theme the tests write.
	 *
	 * @var string
	 */
	private $theme_dir = '';

	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->fresh_theme();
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
	 * @return string
	 */
	public function direct() {
		return 'direct';
	}

	/**
	 * Makes the test's theme anew, with a folder for patterns.
	 *
	 * @return void
	 */
	private function fresh_theme() {
		$this->theme_dir = $this->use_a_template_theme();
		mkdir( $this->theme_dir . '/patterns' );
	}

	/**
	 * Saves the header part the way the Site Editor does.
	 *
	 * @param string $content What the editor holds.
	 * @param array  $with    What else the request carries.
	 * @return WP_REST_Response
	 */
	private function save( $content, $with = array() ) {
		$request = new WP_REST_Request( 'PUT', '/wp/v2/template-parts/' . get_stylesheet() . '//header' );
		foreach ( array( 'content' => $content ) + $with as $key => $value ) {
			$request->set_param( $key, $value );
		}

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * What the editor is told of the header when it reads it for editing.
	 *
	 * @return array The `pattern_builder_theme` field.
	 */
	private function as_read() {
		$request = new WP_REST_Request( 'GET', '/wp/v2/template-parts/' . get_stylesheet() . '//header' );
		$request->set_param( 'context', 'edit' );

		return rest_get_server()->dispatch( $request )->get_data()[ Pattern_Builder_Save_To_Theme::EDITOR_FIELD ];
	}

	/**
	 * What the editor sends back beside a save, from what it was told when it read the part
	 * or with the answer to its last save.
	 *
	 * @param array $read      The `pattern_builder_theme` field.
	 * @param array $witnesses The editor's writing of each pattern, by slug.
	 * @return array Request parameters.
	 */
	private function evidence( $read, $witnesses = array() ) {
		return array(
			Pattern_Builder_Save_To_Theme::FILE_READ     => $read['file'],
			Pattern_Builder_Save_To_Theme::READ_AT       => $read['read'],
			Pattern_Builder_Save_To_Theme::PATTERNS_READ => $read['patterns'],
			Pattern_Builder_Save_To_Theme::WITNESSES     => $witnesses,
		);
	}

	/**
	 * What a save said.
	 *
	 * @param WP_REST_Response $response The answer.
	 * @return string The notes, or the refusal.
	 */
	private function said( $response ) {
		$data = $response->get_data();

		return isset( $data[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ] ) ? implode( ' | ', $data[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ]['notes'] ) : (string) $data['message'];
	}

	/**
	 * A file of the theme, as it is on disk.
	 *
	 * @param string $path Path inside the theme.
	 * @return string|null
	 */
	private function file( $path ) {
		clearstatcache();

		return file_exists( $this->theme_dir . '/' . $path ) ? file_get_contents( $this->theme_dir . '/' . $path ) : null;
	}

	/**
	 * The theme's pattern files, by name.
	 *
	 * @return string[]
	 */
	private function patterns() {
		clearstatcache();

		return array_map( 'basename', (array) glob( $this->theme_dir . '/patterns/*.php' ) );
	}

	/**
	 * An Image block showing a file of the media library.
	 *
	 * @param int    $id  The attachment.
	 * @param string $alt Its text.
	 * @return string
	 */
	private function image( $id, $alt = '' ) {
		return '<!-- wp:image {"id":' . $id . ',"sizeSlug":"full","linkDestination":"none"} -->' . "\n" . '<figure class="wp-block-image size-full"><img src="' . wp_get_attachment_url( $id ) . '" alt="' . $alt . '" class="wp-image-' . $id . '"/></figure>' . "\n" . '<!-- /wp:image -->';
	}

	/**
	 * An upload.
	 *
	 * @param string $file A file of the WordPress test data.
	 * @return int The attachment.
	 */
	private function upload( $file = 'canola.jpg' ) {
		return self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/' . $file );
	}

	/**
	 * Registers a theme pattern file as WordPress does on the next request: its PHP run.
	 *
	 * @param string $file The file's name in the theme's patterns folder.
	 * @return string The slug.
	 */
	private function register_file( $file ) {
		$path = $this->theme_dir . '/patterns/' . $file;
		$data = get_file_data(
			$path,
			array(
				'slug'  => 'Slug',
				'title' => 'Title',
			)
		);
		ob_start();
		include $path;
		$content = trim( ob_get_clean() );

		$this->register_pattern(
			$data['slug'],
			$content,
			array(
				'title'    => $data['title'],
				'inserter' => false,
			)
		);

		return $data['slug'];
	}

	/**
	 * A pattern someone wrote, kept out of the inserter.
	 *
	 * @param string $name    The file and the slug's own part.
	 * @param string $title   Its title.
	 * @param string $content Its markup, as registered.
	 * @param string $file    Its markup as the file holds it, when that differs.
	 * @return string The slug.
	 */
	private function hidden_pattern( $name, $title, $content, $file = '' ) {
		$slug = get_stylesheet() . '/' . $name;
		file_put_contents( $this->theme_dir . '/patterns/' . $name . '.php', "<?php\n/**\n * Title: $title\n * Slug: $slug\n * Inserter: no\n */\n?>\n" . ( '' === $file ? $content : $file ) . "\n" );
		$this->register_pattern(
			$slug,
			$content,
			array(
				'title'    => $title,
				'inserter' => false,
			)
		);

		return $slug;
	}

	/**
	 * A picture of the theme's own.
	 *
	 * @param string $name Its file name.
	 * @return string Its address.
	 */
	private function theme_image( $name ) {
		if ( ! is_dir( $this->theme_dir . '/assets/images' ) ) {
			mkdir( $this->theme_dir . '/assets/images', 0777, true );
		}
		copy( DIR_TESTDATA . '/images/canola.jpg', $this->theme_dir . '/assets/images/' . $name );

		return get_theme_file_uri( 'assets/images/' . $name );
	}

	/**
	 * Markup whose first block is marked with a pattern, as WordPress 7.2 marks the one
	 * block of a pattern it inlines.
	 *
	 * @param string $markup Block markup.
	 * @param string $slug   The pattern.
	 * @param string $title  Its title.
	 * @return string
	 */
	private function marked( $markup, $slug, $title ) {
		$blocks = parse_blocks( $markup );
		foreach ( $blocks as $index => $block ) {
			if ( ! empty( $block['blockName'] ) ) {
				$blocks[ $index ]['attrs']['metadata'] = array(
					'patternName' => $slug,
					'name'        => $title,
				);
				break;
			}
		}

		return serialize_blocks( $blocks );
	}

	/**
	 * The slug of one of the header's media patterns.
	 *
	 * @param string $name The part after `template-media-`.
	 * @return string
	 */
	private function media( $name ) {
		return get_stylesheet() . '/template-media-' . $name;
	}

	/**
	 * A reference, as the file holds it.
	 *
	 * @param string $slug A pattern.
	 * @return string
	 */
	private function reference( $slug ) {
		return '<!-- wp:pattern {"slug":"' . $slug . '"} /-->';
	}

	/**
	 * Places a picture in the header and saves, and has the editor read the header with
	 * the pattern the save made, as a page loaded then has it.
	 *
	 * @return array { slug, the pattern as the editor was given it, what the editor read }.
	 */
	private function header_with_its_own_picture() {
		$this->save( "<!-- wp:site-title /-->\n\n" . $this->image( $this->upload(), 'first' ) );
		$slug = $this->register_file( 'template-media-header-image.php' );

		return array( $slug, WP_Block_Patterns_Registry::get_instance()->get_registered( $slug )['content'], $this->as_read() );
	}

	// The template's own media pattern, changed while a page was open on the template.

	/**
	 * The editor is told, with the template, the mark of each of its media patterns the
	 * file references, as it is told the file's.
	 */
	public function test_the_editor_is_told_the_mark_of_each_media_pattern_the_template_references() {
		list( $slug, , $read ) = $this->header_with_its_own_picture();

		$this->assertSame( array( $slug => md5( $this->file( 'patterns/template-media-header-image.php' ) ) ), $read['patterns'] );
	}

	/**
	 * How the template's own media pattern comes to change while the page is open: in
	 * Pattern Builder's editor, or by hand, which is git too; and whether the editor marks
	 * the pattern's block, as WordPress 7.2 does.
	 *
	 * @return array[]
	 */
	public function changes_elsewhere() {
		return array(
			'by hand, marked'                => array( 'hand', true ),
			'by hand, not marked'            => array( 'hand', false ),
			'in Pattern Builder, marked'     => array( 'pattern-builder', true ),
			'in Pattern Builder, not marked' => array( 'pattern-builder', false ),
		);
	}

	/**
	 * A page open on the part holds the part's own media pattern as it was given it. The
	 * pattern then changes elsewhere, and the page saves a change to something else. Its
	 * old copy of the pattern is never written over the newer one.
	 *
	 * Changed by hand, the pattern is still the template's own as made, and the save is
	 * refused as a save over a file that changed is; Save anyway writes over it. Changed in
	 * Pattern Builder's editor, it is the person's: the page's copy is the pattern the file
	 * references and nobody changed here, and the reference stays.
	 *
	 * @dataProvider changes_elsewhere
	 *
	 * @param string $how  How the pattern changed.
	 * @param bool   $mark Whether the editor marks the pattern's block.
	 */
	public function test_an_open_page_never_writes_its_old_copy_over_the_template_s_own_pattern( $how, $mark ) {
		list( $slug, $given, $read ) = $this->header_with_its_own_picture();
		$evidence                    = $this->evidence( $read, array( $slug => $given ) );
		$path                        = $this->theme_dir . '/patterns/template-media-header-image.php';

		if ( 'hand' === $how ) {
			file_put_contents( $path, str_replace( '</figure>', '<figcaption class="wp-element-caption">Caption by hand</figcaption></figure>', file_get_contents( $path ) ) );
		} else {
			$request = new WP_REST_Request( 'PUT', '/pattern-builder/v1/patterns/' . $slug );
			$request->set_param( 'content', str_replace( '</figure>', '<figcaption class="wp-element-caption">Caption by hand</figcaption></figure>', $given ) );
			$this->assertSame( 200, rest_get_server()->dispatch( $request )->get_status() );
		}
		// The next request reads the pattern as its file now has it.
		$this->register_file( 'template-media-header-image.php' );
		$changed = $this->file( 'patterns/template-media-header-image.php' );
		$header  = $this->file( 'parts/header.html' );
		$copy    = $mark ? $this->marked( $given, $slug, 'Header image' ) : $given;
		$tagline = "\n\n<!-- wp:paragraph -->\n<p>New tagline</p>\n<!-- /wp:paragraph -->";

		$response = $this->save( "<!-- wp:site-title /-->\n\n" . $copy . $tagline, $evidence );

		$this->assertSame( $changed, $this->file( 'patterns/template-media-header-image.php' ) );
		$this->assertStringContainsString( 'Caption by hand', $changed );
		if ( 'hand' === $how ) {
			$this->assertSame( 409, $response->get_status() );
			$this->assertSame( Pattern_Builder_Save_To_Theme::FILE_CHANGED, $response->get_data()['code'] );
			$this->assertStringContainsString( 'patterns/template-media-header-image.php changed after this editor read it', $this->said( $response ) );
			$this->assertSame( $header, $this->file( 'parts/header.html' ) );

			$anyway = $this->save( "<!-- wp:site-title /-->\n\n" . $copy . $tagline, $this->anyway( $response ) + $evidence );

			$this->assertSame( 200, $anyway->get_status(), $this->said( $anyway ) );
			$this->assertStringNotContainsString( 'Caption by hand', $this->file( 'patterns/template-media-header-image.php' ) );
			$this->assertStringContainsString( 'New tagline', $this->file( 'parts/header.html' ) );
		} else {
			$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
			$this->assertSame( "<!-- wp:site-title /-->\n\n" . $this->reference( $slug ) . $tagline . "\n", $this->file( 'parts/header.html' ) );
		}
		$this->assertSame( array( 'template-media-header-image.php' ), $this->patterns() );
	}

	/**
	 * A client that says nothing of the patterns it read, which is every client but the
	 * editor, writes what it means to, as with the template's own file.
	 */
	public function test_a_save_that_says_nothing_of_the_patterns_it_read_is_not_checked() {
		list( $slug, $given, $read ) = $this->header_with_its_own_picture();
		$path                        = $this->theme_dir . '/patterns/template-media-header-image.php';
		file_put_contents( $path, str_replace( 'alt="first"', 'alt="by hand"', file_get_contents( $path ) ) );
		$this->register_file( 'template-media-header-image.php' );
		$evidence = $this->evidence( $read, array( $slug => $given ) );
		unset( $evidence[ Pattern_Builder_Save_To_Theme::PATTERNS_READ ] );

		$response = $this->save( "<!-- wp:site-title /-->\n\n" . $given, $evidence );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertStringContainsString( 'alt="first"', $this->file( 'patterns/template-media-header-image.php' ) );
	}

	/**
	 * Two ways the page's own saves come to write over the template's own media pattern:
	 * a picture changed in it, and a picture placed after it was left behind, which reuses
	 * it; each with the editor's mark and without.
	 *
	 * @return array[]
	 */
	public function rewrites() {
		return array(
			'its picture changed, marked'     => array( false, true ),
			'its picture changed, not marked' => array( false, false ),
			'reused, marked'                  => array( true, true ),
			'reused, not marked'              => array( true, false ),
		);
	}

	/**
	 * The page's own saves write the pattern, and each answer tells the editor the
	 * pattern's new mark, so the page goes on saving: after an undo too, which writes the
	 * picture the editor shows back into the pattern.
	 *
	 * @dataProvider rewrites
	 *
	 * @param bool $reused Whether the pattern was left behind and reused.
	 * @param bool $mark   Whether the editor marks the pattern's block.
	 */
	public function test_the_page_s_own_saves_carry_the_pattern_s_new_mark( $reused, $mark ) {
		list( $slug, $given, $read ) = $this->header_with_its_own_picture();
		$was                         = $mark ? $this->marked( $given, $slug, 'Header image' ) : $given;
		$witness                     = array( $slug => $given );
		$green                       = $this->upload( 'test-image.png' );
		$answer                      = function ( $response ) {
			$this->assertSame( 200, $response->get_status(), $this->said( $response ) );

			return $response->get_data()[ Pattern_Builder_Save_To_Theme::EDITOR_FIELD ];
		};

		if ( $reused ) {
			$read = $answer( $this->save( '<!-- wp:site-title /-->', $this->evidence( $read, $witness ) ) );
			$this->assertSame( array(), $read['patterns'] );
			$read = $answer( $this->save( "<!-- wp:site-title /-->\n\n" . $this->image( $green ), $this->evidence( $read, $witness ) ) );
		} else {
			$read = $answer( $this->save( "<!-- wp:site-title /-->\n\n" . ( $mark ? $this->marked( $this->image( $green ), $slug, 'Header image' ) : $this->image( $green ) ), $this->evidence( $read, $witness ) ) );
		}
		$this->register_file( 'template-media-header-image.php' );
		$this->assertSame( array( $slug => md5( $this->file( 'patterns/template-media-header-image.php' ) ) ), $read['patterns'] );

		// Undone: the editor holds the pattern as its page was given it.
		$answer( $this->save( "<!-- wp:site-title /-->\n\n" . $was, $this->evidence( $read, $witness ) ) );

		$this->assertSame( array( 'template-media-header-image.php' ), $this->patterns() );
		$this->assertSame( "<!-- wp:site-title /-->\n\n" . $this->reference( $slug ) . "\n", $this->file( 'parts/header.html' ) );
		$this->assertStringNotContainsString( basename( wp_get_attachment_url( $green ) ), $this->file( 'patterns/template-media-header-image.php' ) );
		$this->assertStringContainsString( 'alt="first"', $this->file( 'patterns/template-media-header-image.php' ) );
	}

	/**
	 * A pattern the template left behind is reused for its next picture only while it is as
	 * old as what the editor read: one changed after that is someone's newer work the page
	 * never saw, and the picture gets a pattern of its own.
	 */
	public function test_a_pattern_left_behind_and_changed_since_the_editor_read_is_not_reused() {
		list( , , $read ) = $this->header_with_its_own_picture();
		$read             = $this->save( '<!-- wp:site-title /-->', $this->evidence( $read ) )->get_data()[ Pattern_Builder_Save_To_Theme::EDITOR_FIELD ];
		$path             = $this->theme_dir . '/patterns/template-media-header-image.php';
		file_put_contents( $path, str_replace( 'alt="first"', 'alt="by hand"', file_get_contents( $path ) ) );
		touch( $path, $read['read'] + 5 );
		$before = $this->file( 'patterns/template-media-header-image.php' );

		$response = $this->save( "<!-- wp:site-title /-->\n\n" . $this->image( $this->upload( 'test-image.png' ) ), $this->evidence( $read ) );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame( $before, $this->file( 'patterns/template-media-header-image.php' ) );
		$this->assertSame( array( 'template-media-header-image-2.php', 'template-media-header-image.php' ), $this->patterns() );
		$this->assertSame( "<!-- wp:site-title /-->\n\n" . $this->reference( $this->media( 'header-image-2' ) ) . "\n", $this->file( 'parts/header.html' ) );
	}

	/**
	 * One no newer than the read is reused.
	 */
	public function test_a_pattern_left_behind_before_the_editor_read_is_reused() {
		list( , , $read ) = $this->header_with_its_own_picture();
		$read             = $this->save( '<!-- wp:site-title /-->', $this->evidence( $read ) )->get_data()[ Pattern_Builder_Save_To_Theme::EDITOR_FIELD ];
		touch( $this->theme_dir . '/patterns/template-media-header-image.php', $read['read'] - 5 );

		$response = $this->save( "<!-- wp:site-title /-->\n\n" . $this->image( $this->upload( 'test-image.png' ), 'second' ), $this->evidence( $read ) );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame( array( 'template-media-header-image.php' ), $this->patterns() );
		$this->assertStringContainsString( 'alt="second"', $this->file( 'patterns/template-media-header-image.php' ) );
	}

	// A pattern a person edited in Pattern Builder.

	/**
	 * The ways Pattern Builder writes an existing pattern on a person's behalf, each with
	 * only its blocks changed.
	 *
	 * @return array[]
	 */
	public function pattern_builder_edits() {
		$caption = static function ( $content ) {
			return str_replace( '</figure>', '<figcaption class="wp-element-caption">Person caption</figcaption></figure>', $content );
		};

		return array(
			'its editor, left behind'   => array(
				false,
				static function ( $slug, $content ) use ( $caption ) {
					$request = new WP_REST_Request( 'PUT', '/pattern-builder/v1/patterns/' . $slug );
					foreach (
						array(
							'content'     => $caption( $content ),
							'title'       => 'Header image',
							'description' => '',
							'categories'  => array(),
							'keywords'    => array(),
							'inserter'    => false,
							'synced'      => false,
						) as $key => $value
					) {
						$request->set_param( $key, $value );
					}

					return rest_get_server()->dispatch( $request )->get_status();
				},
			),
			'its editor, referenced'    => array(
				true,
				static function ( $slug, $content ) use ( $caption ) {
					$request = new WP_REST_Request( 'PUT', '/pattern-builder/v1/patterns/' . $slug );
					$request->set_param( 'content', $caption( $content ) );

					return rest_get_server()->dispatch( $request )->get_status();
				},
			),
			'an agent, left behind'     => array(
				false,
				static function ( $slug, $content ) use ( $caption ) {
					$updated = ( new Pattern_Builder_Abilities() )->execute_update_pattern(
						array(
							'id'      => $slug,
							'content' => $caption( $content ),
						)
					);

					return is_wp_error( $updated ) ? $updated->get_error_message() : 200;
				},
			),
			'an agent, referenced'      => array(
				true,
				static function ( $slug, $content ) use ( $caption ) {
					$updated = ( new Pattern_Builder_Abilities() )->execute_update_pattern(
						array(
							'id'      => $slug,
							'content' => $caption( $content ),
						)
					);

					return is_wp_error( $updated ) ? $updated->get_error_message() : 200;
				},
			),
			'the store, referenced'     => array(
				true,
				static function ( $slug, $content ) use ( $caption ) {
					$store            = new Pattern_File_Store();
					$pattern          = $store->find_theme_pattern( $slug );
					$pattern->content = $caption( $content );
					$saved            = $store->update_theme_pattern( $pattern );

					return is_wp_error( $saved ) ? $saved->get_error_message() : 200;
				},
			),
		);
	}

	/**
	 * A person who changed only the blocks of the template's own media pattern, by any of
	 * Pattern Builder's ways of writing a pattern, made it theirs: its file no longer names
	 * the template, and the template's next picture gets a pattern of its own, whether the
	 * template still referenced the pattern or had left it behind.
	 *
	 * @dataProvider pattern_builder_edits
	 *
	 * @param bool     $referenced Whether the template still references the pattern.
	 * @param callable $edit       The write.
	 */
	public function test_a_pattern_a_person_edited_in_pattern_builder_is_theirs( $referenced, $edit ) {
		list( $slug, $given ) = $this->header_with_its_own_picture();
		if ( ! $referenced ) {
			$this->save( '<!-- wp:site-title /-->' );
		}

		$this->assertSame( 200, $edit( $slug, $given ) );
		$this->register_file( 'template-media-header-image.php' );
		$theirs = $this->file( 'patterns/template-media-header-image.php' );
		$this->assertStringContainsString( 'Person caption', $theirs );
		$this->assertStringNotContainsString( 'Template Media:', $theirs );

		$response = $this->save( "<!-- wp:site-title /-->\n\n" . $this->image( $this->upload( 'test-image.png' ), 'second' ) );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame( $theirs, $this->file( 'patterns/template-media-header-image.php' ) );
		$this->assertSame( array( 'template-media-header-image-2.php', 'template-media-header-image.php' ), $this->patterns() );
		$this->assertSame( "<!-- wp:site-title /-->\n\n" . $this->reference( $this->media( 'header-image-2' ) ) . "\n", $this->file( 'parts/header.html' ) );
		$this->assertStringContainsString( ' * Template Media: parts/header', $this->file( 'patterns/template-media-header-image-2.php' ) );
	}

	/**
	 * A title changed by hand in its letters' case alone is a title changed: the pattern is
	 * the person's.
	 */
	public function test_a_title_changed_only_in_case_makes_the_pattern_someone_s() {
		$this->header_with_its_own_picture();
		$path = $this->theme_dir . '/patterns/template-media-header-image.php';
		file_put_contents( $path, str_replace( 'Title: Header image', 'Title: Header Image', file_get_contents( $path ) ) );
		$before = $this->file( 'patterns/template-media-header-image.php' );

		$response = $this->save( "<!-- wp:site-title /-->\n\n" . $this->image( $this->upload( 'test-image.png' ) ) );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame( $before, $this->file( 'patterns/template-media-header-image.php' ) );
		$this->assertSame( array( 'template-media-header-image-2.php', 'template-media-header-image.php' ), $this->patterns() );
	}

	/**
	 * The part given another title, the pattern made under the old one is no longer its own,
	 * and its next picture is a pattern of its own. What is said of the reference the file
	 * lost says where its picture went.
	 */
	public function test_after_the_template_is_retitled_the_note_says_where_the_picture_went() {
		// Saved and not read again: the pattern made is not registered in this request.
		$this->save( "<!-- wp:site-title /-->\n\n" . $this->image( $this->upload(), 'first' ) );

		$response = $this->save( "<!-- wp:site-title /-->\n\n" . $this->image( $this->upload( 'test-image.png' ) ), array( 'title' => 'Site Header' ) );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame( "<!-- wp:site-title /-->\n\n" . $this->reference( $this->media( 'header-image-2' ) ) . "\n", $this->file( 'parts/header.html' ) );
		$said = $this->said( $response );
		$this->assertStringContainsString( '“Site Header image 2”', $said );
		$this->assertStringNotContainsString( 'What is here is written as blocks.', $said );
	}

	// Which saved blocks are a pattern's copy.

	/**
	 * A group around a picture of the theme, with a heading, placed in the header.
	 *
	 * @return string The pattern's slug.
	 */
	private function hero() {
		$url     = $this->theme_image( 'hero.jpg' );
		$content = "<!-- wp:group -->\n<div class=\"wp-block-group\"><!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Welcome</h2>\n<!-- /wp:heading -->\n\n<!-- wp:image -->\n<figure class=\"wp-block-image\"><img src=\"$url\" alt=\"\"/></figure>\n<!-- /wp:image --></div>\n<!-- /wp:group -->";

		return $this->hidden_pattern( 'hero', 'Hero', $content, str_replace( $url, "<?php echo esc_url( get_theme_file_uri( 'assets/images/hero.jpg' ) ); ?>", $content ) );
	}

	/**
	 * The copy of the Hero with its picture changed.
	 *
	 * @param int    $id   The new picture.
	 * @param string $mark The pattern the editor marked it with, if any.
	 * @return string
	 */
	private function copy_of_hero( $id, $mark = '' ) {
		$copy = "<!-- wp:group -->\n<div class=\"wp-block-group\"><!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Welcome</h2>\n<!-- /wp:heading -->\n\n" . $this->image( $id, 'changed hero' ) . "</div>\n<!-- /wp:group -->";

		return '' === $mark ? $copy : $this->marked( $copy, $mark, 'Hero' );
	}

	/**
	 * A group someone placed in front of the edited copy is not the copy, though it has the
	 * copy's name and a picture: the copy is the block more like the pattern, and moves
	 * whole.
	 */
	public function test_a_group_placed_in_front_of_a_copy_is_not_taken_for_it() {
		$slug = $this->hero();
		file_put_contents( $this->theme_dir . '/parts/header.html', $this->reference( $slug ) . "\n" );
		$added = "<!-- wp:group -->\n<div class=\"wp-block-group\">" . $this->image( $this->upload( 'test-image.png' ), 'added' ) . "</div>\n<!-- /wp:group -->";

		$response = $this->save( $added . "\n\n" . $this->copy_of_hero( $this->upload() ) );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame(
			"<!-- wp:group -->\n<div class=\"wp-block-group\">" . $this->reference( $this->media( 'header-image' ) ) . "</div>\n<!-- /wp:group -->\n\n" . $this->reference( $this->media( 'header-hero' ) ) . "\n",
			$this->file( 'parts/header.html' )
		);
		$copy = $this->file( 'patterns/template-media-header-hero.php' );
		$this->assertStringContainsString( 'Welcome', $copy );
		$this->assertStringContainsString( 'changed hero', $copy );
	}

	/**
	 * A block of the file moved in front of the copy is that block, not the copy: the nav
	 * group stays in the part, its new picture a pattern of its own, and the copy moves
	 * whole.
	 */
	public function test_a_block_of_the_file_moved_past_the_copy_is_not_taken_for_it() {
		$slug = $this->hero();
		$nav  = "<!-- wp:group {\"className\":\"nav\"} -->\n<div class=\"wp-block-group nav\"><!-- wp:site-title /--></div>\n<!-- /wp:group -->";
		file_put_contents( $this->theme_dir . '/parts/header.html', $this->reference( $slug ) . "\n\n" . $nav . "\n" );
		$moved = "<!-- wp:group {\"className\":\"nav\"} -->\n<div class=\"wp-block-group nav\"><!-- wp:site-title /-->\n\n" . $this->image( $this->upload( 'test-image.png' ), 'icon' ) . "</div>\n<!-- /wp:group -->";

		$response = $this->save( $moved . "\n\n" . $this->copy_of_hero( $this->upload() ) );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame(
			"<!-- wp:group {\"className\":\"nav\"} -->\n<div class=\"wp-block-group nav\"><!-- wp:site-title /-->\n\n" . $this->reference( $this->media( 'header-image' ) ) . "</div>\n<!-- /wp:group -->\n\n" . $this->reference( $this->media( 'header-hero' ) ) . "\n",
			$this->file( 'parts/header.html' )
		);
		$this->assertStringContainsString( 'Welcome', $this->file( 'patterns/template-media-header-hero.php' ) );
		$this->assertStringNotContainsString( 'nav', $this->file( 'patterns/template-media-header-hero.php' ) );
	}

	/**
	 * The one block of the pattern's root name in the pattern's place is its copy, however
	 * little else of the pattern it kept: it moves whole, named after the pattern.
	 */
	public function test_the_one_block_of_the_pattern_s_name_in_its_place_is_its_copy() {
		$slug = $this->hero();
		file_put_contents( $this->theme_dir . '/parts/header.html', "<!-- wp:site-title /-->\n\n" . $this->reference( $slug ) . "\n" );
		$url   = wp_get_attachment_url( $this->upload() );
		$other = "<!-- wp:group -->\n<div class=\"wp-block-group\"><!-- wp:cover {\"url\":\"" . $url . "\",\"dimRatio\":50} -->\n<div class=\"wp-block-cover\"><span aria-hidden=\"true\" class=\"wp-block-cover__background has-background-dim\"></span><img class=\"wp-block-cover__image-background\" alt=\"\" src=\"" . $url . "\" data-object-fit=\"cover\"/><div class=\"wp-block-cover__inner-container\"></div></div>\n<!-- /wp:cover --></div>\n<!-- /wp:group -->";

		$response = $this->save( "<!-- wp:site-title /-->\n\n" . $other );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame( "<!-- wp:site-title /-->\n\n" . $this->reference( $this->media( 'header-hero' ) ) . "\n", $this->file( 'parts/header.html' ) );
		$this->assertStringContainsString( 'The blocks placed from the pattern ' . $slug . ' are not that pattern', $this->said( $response ) );
		$this->assertStringNotContainsString( 'no longer references', $this->said( $response ) );
	}

	// The same file on every WordPress.

	/**
	 * Edits whose files are the same whether the editor marked the copy, as 7.2 marks the
	 * one block of a one-block pattern, or not, as 6.8 never does: each the name of a
	 * method that sets the header up and answers what the editor saves, and the patterns
	 * the save makes.
	 *
	 * @return array[]
	 */
	public function edits_on_either_version() {
		return array(
			'a group placed in front of the copy' => array( 'group_placed_in_front_of_the_copy', array( 'template-media-header-hero.php', 'template-media-header-image.php' ) ),
			'the copy moved below a block of the file' => array( 'copy_moved_below_a_block_of_the_file', array( 'template-media-header-hero.php' ) ),
			'a block of the file moved past the copy' => array( 'block_of_the_file_moved_past_the_copy', array( 'template-media-header-hero.php', 'template-media-header-image.php' ) ),
			'one pattern placed twice, both copies edited' => array( 'one_pattern_placed_twice', array( 'template-media-header-hero-2.php', 'template-media-header-hero.php' ) ),
			'a copy of a pattern with no picture given one' => array( 'copy_of_a_pattern_with_no_picture_given_one', array( 'template-media-header-intro.php' ) ),
			'a pattern of several blocks' => array( 'pattern_of_several_blocks', array( 'template-media-header-duo.php' ) ),
			'a one-block pattern inside a pattern of several' => array( 'one_block_pattern_inside_several', array( 'template-media-header-picture.php' ) ),
		);
	}

	/**
	 * Sets up: A group placed in front of the copy.
	 *
	 * @param bool $mark Whether the editor marks the copy.
	 * @return string What the editor saves.
	 */
	private function group_placed_in_front_of_the_copy( $mark ) {
				$slug = $this->hero();
				file_put_contents( $this->theme_dir . '/parts/header.html', $this->reference( $slug ) . "\n" );

				return "<!-- wp:group -->\n<div class=\"wp-block-group\">" . $this->image( $this->upload( 'test-image.png' ), 'added' ) . "</div>\n<!-- /wp:group -->\n\n" . $this->copy_of_hero( $this->upload(), $mark ? $slug : '' );
	}

	/**
	 * Sets up: The copy moved below a block of the file.
	 *
	 * @param bool $mark Whether the editor marks the copy.
	 * @return string What the editor saves.
	 */
	private function copy_moved_below_a_block_of_the_file( $mark ) {
				$slug = $this->hero();
				file_put_contents( $this->theme_dir . '/parts/header.html', $this->reference( $slug ) . "\n\n<!-- wp:site-title /-->\n" );

				return "<!-- wp:site-title /-->\n\n" . $this->copy_of_hero( $this->upload(), $mark ? $slug : '' );
	}

	/**
	 * Sets up: A block of the file moved past the copy.
	 *
	 * @param bool $mark Whether the editor marks the copy.
	 * @return string What the editor saves.
	 */
	private function block_of_the_file_moved_past_the_copy( $mark ) {
				$slug = $this->hero();
				$nav  = "<!-- wp:group {\"className\":\"nav\"} -->\n<div class=\"wp-block-group nav\"><!-- wp:site-title /--></div>\n<!-- /wp:group -->";
				file_put_contents( $this->theme_dir . '/parts/header.html', $this->reference( $slug ) . "\n\n" . $nav . "\n" );

				return "<!-- wp:group {\"className\":\"nav\"} -->\n<div class=\"wp-block-group nav\"><!-- wp:site-title /-->\n\n" . $this->image( $this->upload( 'test-image.png' ), 'icon' ) . "</div>\n<!-- /wp:group -->\n\n" . $this->copy_of_hero( $this->upload(), $mark ? $slug : '' );
	}

	/**
	 * Sets up: One pattern placed twice, both copies edited.
	 *
	 * @param bool $mark Whether the editor marks the copy.
	 * @return string What the editor saves.
	 */
	private function one_pattern_placed_twice( $mark ) {
				$slug   = $this->hero();
				$url    = get_theme_file_uri( 'assets/images/hero.jpg' );
				$second = "<!-- wp:group -->\n<div class=\"wp-block-group\"><!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Hello</h2>\n<!-- /wp:heading -->\n\n<!-- wp:image -->\n<figure class=\"wp-block-image\"><img src=\"$url\" alt=\"\"/></figure>\n<!-- /wp:image --></div>\n<!-- /wp:group -->";
				file_put_contents( $this->theme_dir . '/parts/header.html', $this->reference( $slug ) . "\n\n<!-- wp:site-title /-->\n\n" . $this->reference( $slug ) . "\n" );

				return $this->copy_of_hero( $this->upload(), $mark ? $slug : '' ) . "\n\n<!-- wp:site-title /-->\n\n" . ( $mark ? $this->marked( $second, $slug, 'Hero' ) : $second );
	}

	/**
	 * Sets up: A copy of a pattern with no picture given one.
	 *
	 * @param bool $mark Whether the editor marks the copy.
	 * @return string What the editor saves.
	 */
	private function copy_of_a_pattern_with_no_picture_given_one( $mark ) {
				$content = "<!-- wp:group -->\n<div class=\"wp-block-group\"><!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Welcome</h2>\n<!-- /wp:heading --></div>\n<!-- /wp:group -->";
				$slug    = $this->hidden_pattern( 'intro', 'Intro', $content );
				file_put_contents( $this->theme_dir . '/parts/header.html', "<!-- wp:site-title /-->\n\n" . $this->reference( $slug ) . "\n" );
				$copy = "<!-- wp:group -->\n<div class=\"wp-block-group\"><!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Welcome</h2>\n<!-- /wp:heading -->\n\n" . $this->image( $this->upload(), 'added' ) . "</div>\n<!-- /wp:group -->";

				return "<!-- wp:site-title /-->\n\n" . ( $mark ? $this->marked( $copy, $slug, 'Intro' ) : $copy );
	}

	/**
	 * Sets up: A pattern of several blocks.
	 *
	 * @param bool $mark Whether the editor marks the copy.
	 * @return string What the editor saves.
	 */
	private function pattern_of_several_blocks( $mark ) {
				$url     = $this->theme_image( 'hero.jpg' );
				$content = "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Welcome</h2>\n<!-- /wp:heading -->\n\n<!-- wp:image -->\n<figure class=\"wp-block-image\"><img src=\"$url\" alt=\"\"/></figure>\n<!-- /wp:image -->";
				$slug    = $this->hidden_pattern( 'duo', 'Duo', $content, str_replace( $url, "<?php echo esc_url( get_theme_file_uri( 'assets/images/hero.jpg' ) ); ?>", $content ) );
				file_put_contents( $this->theme_dir . '/parts/header.html', $this->reference( $slug ) . "\n" );

				return "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Welcome</h2>\n<!-- /wp:heading -->\n\n" . $this->image( $this->upload(), 'changed' );
	}

	/**
	 * Sets up: A one-block pattern inside a pattern of several.
	 *
	 * @param bool $mark Whether the editor marks the copy.
	 * @return string What the editor saves.
	 */
	private function one_block_pattern_inside_several( $mark ) {
				$url    = $this->theme_image( 'hero.jpg' );
				$image  = "<!-- wp:image -->\n<figure class=\"wp-block-image\"><img src=\"$url\" alt=\"\"/></figure>\n<!-- /wp:image -->";
				$inner  = $this->hidden_pattern( 'picture', 'Picture', $image, str_replace( $url, "<?php echo esc_url( get_theme_file_uri( 'assets/images/hero.jpg' ) ); ?>", $image ) );
				$heading = "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Welcome</h2>\n<!-- /wp:heading -->";
				$outer  = $this->hidden_pattern( 'duo', 'Duo', $heading . "\n\n" . $this->reference( $inner ) );
				file_put_contents( $this->theme_dir . '/parts/header.html', $this->reference( $outer ) . "\n" );
				$copy = $this->image( $this->upload(), 'changed' );

				return $heading . "\n\n" . ( $mark ? $this->marked( $copy, $inner, 'Picture' ) : $copy );
	}

	/**
	 * The theme's files as they are, with the names the uploads were given read the same
	 * whatever number the media library gave each.
	 *
	 * @return string[] Path => content, for the template and the patterns made.
	 */
	private function written() {
		clearstatcache();
		$files = array( 'parts/header.html' => $this->file( 'parts/header.html' ) );
		foreach ( $this->patterns() as $pattern ) {
			if ( 0 === strpos( $pattern, 'template-media-' ) ) {
				$files[ 'patterns/' . $pattern ] = $this->file( 'patterns/' . $pattern );
			}
		}

		return array_map(
			static function ( $content ) {
				return preg_replace( '#assets/images/(canola|test-image)(-\d+)?\.#', 'assets/images/$1.', (string) $content );
			},
			$files
		);
	}

	/**
	 * Each edit gives byte for byte the same files, and says the same, whether the editor
	 * marked the copy or not.
	 *
	 * @dataProvider edits_on_either_version
	 *
	 * @param string   $edit The method that makes the edit.
	 * @param string[] $made The patterns the save makes.
	 */
	public function test_an_edit_gives_the_same_files_marked_or_not( $edit, $made ) {
		$results = array();
		foreach ( array( true, false ) as $mark ) {
			$this->fresh_theme();
			$saved    = $this->$edit( $mark );
			$response = $this->save( $saved );
			$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
			$this->assertSame( $made, array_values( array_filter( $this->patterns(), static function ( $file ) { // phpcs:ignore
				return 0 === strpos( $file, 'template-media-' );
			} ) ) );
			$results[ $mark ? 'marked' : 'not marked' ] = array(
				'files' => $this->written(),
				'said'  => preg_replace( '#(canola|test-image)(-\d+)?\.#', '$1.', $this->said( $response ) ),
			);
		}

		$this->assertSame( $results['marked'], $results['not marked'] );
	}

	/**
	 * A copy moved below a block of the file moves whole, and is said to have been made a
	 * pattern of the template's own; nothing says the file lost the pattern.
	 */
	public function test_a_copy_moved_below_a_block_of_the_file_moves_whole() {
		$slug = $this->hero();
		file_put_contents( $this->theme_dir . '/parts/header.html', $this->reference( $slug ) . "\n\n<!-- wp:site-title /-->\n" );

		$response = $this->save( "<!-- wp:site-title /-->\n\n" . $this->copy_of_hero( $this->upload() ) );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame( "<!-- wp:site-title /-->\n\n" . $this->reference( $this->media( 'header-hero' ) ) . "\n", $this->file( 'parts/header.html' ) );
		$this->assertStringContainsString( 'Welcome', $this->file( 'patterns/template-media-header-hero.php' ) );
		$this->assertStringContainsString( 'The blocks placed from the pattern ' . $slug . ' are not that pattern', $this->said( $response ) );
		$this->assertStringNotContainsString( 'no longer references', $this->said( $response ) );
	}

	// A copy of a cover whose words were changed.

	/**
	 * A Cover of the theme's picture with a paragraph in it, placed in the header.
	 *
	 * @return string The pattern's slug.
	 */
	private function banner() {
		$url     = $this->theme_image( 'hero.jpg' );
		$content = $this->cover( "<!-- wp:paragraph -->\n<p>Welcome</p>\n<!-- /wp:paragraph -->", $url );

		return $this->hidden_pattern( 'banner', 'Banner', $content, str_replace( $url, "<?php echo esc_url( get_theme_file_uri( 'assets/images/hero.jpg' ) ); ?>", $content ) );
	}

	/**
	 * A Cover block.
	 *
	 * @param string $inner What it holds.
	 * @param string $url   Its picture.
	 * @return string
	 */
	private function cover( $inner, $url ) {
		return '<!-- wp:cover {"url":"' . $url . '","dimRatio":50} -->' . "\n" . '<div class="wp-block-cover"><span aria-hidden="true" class="wp-block-cover__background has-background-dim"></span><img class="wp-block-cover__image-background" alt="" src="' . $url . '" data-object-fit="cover"/><div class="wp-block-cover__inner-container">' . $inner . '</div></div>' . "\n" . '<!-- /wp:cover -->';
	}

	/**
	 * What a person does to the words inside a copy of the Banner, each with a new picture
	 * and each with the editor's mark and without.
	 *
	 * @return array[]
	 */
	public function covers_with_their_words_changed() {
		$inner = array(
			'its paragraph made a heading'      => "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Welcome</h2>\n<!-- /wp:heading -->",
			'its paragraph taken out'           => '',
			'its paragraph replaced by buttons' => "<!-- wp:buttons -->\n<div class=\"wp-block-buttons\"><!-- wp:button -->\n<div class=\"wp-block-button\"><a class=\"wp-block-button__link wp-element-button\">Go</a></div>\n<!-- /wp:button --></div>\n<!-- /wp:buttons -->",
			'its paragraph kept'                => "<!-- wp:paragraph -->\n<p>Welcome</p>\n<!-- /wp:paragraph -->",
		);
		$cases = array();
		foreach ( $inner as $how => $markup ) {
			$cases[ $how . ', marked' ]     = array( $markup, true );
			$cases[ $how . ', not marked' ] = array( $markup, false );
		}

		return $cases;
	}

	/**
	 * The copy of a cover pattern in its place, with its picture changed and whatever was
	 * done to its words, is the pattern's copy on every WordPress: it moves whole as the
	 * part's own pattern named after it.
	 *
	 * @dataProvider covers_with_their_words_changed
	 *
	 * @param string $inner What the copy holds now.
	 * @param bool   $mark  Whether the editor marks the copy.
	 */
	public function test_a_cover_s_copy_in_its_place_moves_whole_whatever_was_done_to_its_words( $inner, $mark ) {
		$slug = $this->banner();
		file_put_contents( $this->theme_dir . '/parts/header.html', "<!-- wp:site-title /-->\n\n" . $this->reference( $slug ) . "\n" );
		$copy = $this->cover( $inner, wp_get_attachment_url( $this->upload() ) );

		$response = $this->save( "<!-- wp:site-title /-->\n\n" . ( $mark ? $this->marked( $copy, $slug, 'Banner' ) : $copy ) );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame( array( 'banner.php', 'template-media-header-banner.php' ), $this->patterns() );
		$this->assertSame( "<!-- wp:site-title /-->\n\n" . $this->reference( $this->media( 'header-banner' ) ) . "\n", $this->file( 'parts/header.html' ) );
		$this->assertStringContainsString( ' * Title: Header Banner', $this->file( 'patterns/template-media-header-banner.php' ) );
		$this->assertStringContainsString( 'The blocks placed from the pattern ' . $slug . ' are not that pattern', $this->said( $response ) );
		$this->assertStringNotContainsString( 'no longer references', $this->said( $response ) );
	}

	/**
	 * A copy moved away from its place is known by its shape: the pattern's root name and
	 * one block it held, or the same picture. A cover whose paragraph became a heading and
	 * whose picture is still the pattern's is the copy, though the two share no block but
	 * the cover.
	 */
	public function test_a_moved_cover_s_copy_with_its_picture_is_its_copy_whatever_its_words() {
		// The theme at a web address, as on a site, so that its picture is one in the copy.
		add_filter(
			'theme_root_uri',
			static function () {
				return content_url( 'pb-template-themes' );
			}
		);
		$slug = $this->banner();
		file_put_contents( $this->theme_dir . '/parts/header.html', $this->reference( $slug ) . "\n\n<!-- wp:site-title /-->\n" );
		$copy = $this->cover( "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Welcome</h2>\n<!-- /wp:heading -->", get_theme_file_uri( 'assets/images/hero.jpg' ) );

		$response = $this->save( "<!-- wp:site-title /-->\n\n" . $copy );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame( "<!-- wp:site-title /-->\n\n" . $this->reference( $this->media( 'header-banner' ) ) . "\n", $this->file( 'parts/header.html' ) );
		$this->assertStringContainsString( 'The blocks placed from the pattern ' . $slug . ' are not that pattern', $this->said( $response ) );
	}

	// Which block is the template's own pattern's copy.

	/**
	 * The template's own pattern of a Cover, as a save makes it.
	 *
	 * @param string $inner What the cover holds.
	 * @param int    $id    Its picture.
	 * @return string
	 */
	private function cover_of( $inner, $id ) {
		return $this->cover( $inner, wp_get_attachment_url( $id ) );
	}

	/**
	 * Two pictures of the header's own, an image and then a cover: the person moves the
	 * cover above the image, turns its paragraph into a heading and gives it another
	 * picture, and changes the image's text. Each pattern is written with its own block's
	 * copy, and nothing says a pattern was not changed.
	 *
	 * @dataProvider marks
	 *
	 * @param bool $mark Whether the editor marks each copy.
	 */
	public function test_each_of_the_template_s_own_patterns_takes_its_own_block_s_copy( $mark ) {
		$this->save( "<!-- wp:site-title /-->\n\n" . $this->image( $this->upload(), 'logo' ) . "\n\n" . $this->cover_of( "<!-- wp:paragraph -->\n<p>Welcome</p>\n<!-- /wp:paragraph -->", $this->upload( 'test-image.png' ) ) );
		$image = $this->register_file( 'template-media-header-image.php' );
		$cover = $this->register_file( 'template-media-header-cover.php' );
		$read  = $this->as_read();
		$given = WP_Block_Patterns_Registry::get_instance()->get_registered( $image )['content'];
		$moved = $this->cover_of( "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Welcome</h2>\n<!-- /wp:heading -->", $this->upload() );
		$text  = str_replace( 'alt="logo"', 'alt="logo edited"', $given );
		if ( $mark ) {
			$moved = $this->marked( $moved, $cover, 'Header cover' );
			$text  = $this->marked( $text, $image, 'Header image' );
		}

		$response = $this->save( "<!-- wp:site-title /-->\n\n" . $moved . "\n\n" . $text, $this->evidence( $read ) );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame( array( 'template-media-header-cover.php', 'template-media-header-image.php' ), $this->patterns() );
		$this->assertSame( "<!-- wp:site-title /-->\n\n" . $this->reference( $cover ) . "\n\n" . $this->reference( $image ) . "\n", $this->file( 'parts/header.html' ) );
		$this->assertStringContainsString( 'alt="logo edited"', $this->file( 'patterns/template-media-header-image.php' ) );
		$this->assertStringContainsString( 'wp:heading', $this->file( 'patterns/template-media-header-cover.php' ) );
		$said = $this->said( $response );
		$this->assertStringContainsString( 'What was changed here is written into the pattern “Header image”', $said );
		$this->assertStringContainsString( 'as the pattern “Header cover”', $said );
		$this->assertStringNotContainsString( 'was not changed', $said );
		$this->assertStringNotContainsString( 'no longer references', $said );
	}

	/**
	 * With the editor's marks and without.
	 *
	 * @return array[]
	 */
	public function marks() {
		return array(
			'marked'     => array( true ),
			'not marked' => array( false ),
		);
	}

	/**
	 * A new picture placed above the template's own picture, whose text was changed: the
	 * own pattern keeps its own picture, with the change, and the new picture gets a
	 * pattern of its own.
	 *
	 * @dataProvider marks
	 *
	 * @param bool $mark Whether the editor marks the own picture's copy.
	 */
	public function test_a_new_picture_above_the_template_s_own_does_not_take_its_pattern( $mark ) {
		list( $slug, $given, $read ) = $this->header_with_its_own_picture();
		$copy                        = str_replace( 'alt="first"', 'alt="first edited"', $given );
		$new                         = $this->image( $this->upload( 'test-image.png' ), 'new banner' );

		$response = $this->save( "<!-- wp:site-title /-->\n\n" . $new . "\n\n" . ( $mark ? $this->marked( $copy, $slug, 'Header image' ) : $copy ), $this->evidence( $read ) );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame( "<!-- wp:site-title /-->\n\n" . $this->reference( $this->media( 'header-image-2' ) ) . "\n\n" . $this->reference( $slug ) . "\n", $this->file( 'parts/header.html' ) );
		$this->assertStringContainsString( 'alt="first edited"', $this->file( 'patterns/template-media-header-image.php' ) );
		$this->assertStringContainsString( 'alt="new banner"', $this->file( 'patterns/template-media-header-image-2.php' ) );
		$said = $this->said( $response );
		$this->assertStringContainsString( 'What was changed here is written into the pattern “Header image”', $said );
		$this->assertStringContainsString( 'as the pattern “Header image 2”', $said );
		$this->assertStringNotContainsString( 'was not changed', $said );
	}

	/**
	 * A block of another kind never takes the template's own pattern of a picture: the
	 * picture taken out and a cover placed, the cover gets a pattern of its own.
	 */
	public function test_a_block_of_another_kind_never_takes_the_template_s_own_pattern() {
		list( , , $read ) = $this->header_with_its_own_picture();
		$before           = $this->file( 'patterns/template-media-header-image.php' );

		$response = $this->save( "<!-- wp:site-title /-->\n\n" . $this->cover_of( '', $this->upload( 'test-image.png' ) ), $this->evidence( $read ) );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame( "<!-- wp:site-title /-->\n\n" . $this->reference( $this->media( 'header-cover' ) ) . "\n", $this->file( 'parts/header.html' ) );
		$this->assertSame( $before, $this->file( 'patterns/template-media-header-image.php' ) );
	}

	// What one refusal names, and what Save anyway writes over.

	/**
	 * Every file of the theme, by path, as a mark of its content.
	 *
	 * @return string[]
	 */
	private function snapshot() {
		clearstatcache();
		$files = array();
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $this->theme_dir, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			if ( $file->isFile() ) {
				$files[ substr( $file->getPathname(), strlen( $this->theme_dir ) + 1 ) ] = md5_file( $file->getPathname() );
			}
		}
		ksort( $files );

		return $files;
	}

	/**
	 * What the editor sends when the person, shown a refusal, chooses Save anyway.
	 *
	 * @param WP_REST_Response $refusal The refusal.
	 * @return array Request parameters.
	 */
	private function anyway( $refusal ) {
		return array( Pattern_Builder_Save_To_Theme::OVERWRITE => $refusal->get_data()['data']['marks'] );
	}

	/**
	 * A file changed by hand, or by git.
	 *
	 * @param string $path    Path inside the theme.
	 * @param string $caption A caption given to its picture.
	 * @return void
	 */
	private function changed_by_hand( $path, $caption ) {
		file_put_contents( $this->theme_dir . '/' . $path, preg_replace( '#(<figcaption class="wp-element-caption">[^<]*</figcaption>)?</figure>#', '<figcaption class="wp-element-caption">' . $caption . '</figcaption></figure>', $this->file( $path ), 1 ) );
		if ( 0 === strpos( $path, 'patterns/' ) ) {
			$this->register_file( basename( $path ) );
		}
	}

	/**
	 * A page opened on the part before its own save placed a picture holds the pattern that
	 * save made as the editor read it again. Changed in Pattern Builder while the page is
	 * still open, the pattern is the person's, and the page's copy of it, with only the
	 * tagline changed, is never written into a new pattern in its place: the save is
	 * refused, naming it, and only Save anyway keeps the page's copy, in a pattern of its
	 * own, leaving the person's pattern as it is.
	 *
	 * @dataProvider marks
	 *
	 * @param bool $mark Whether the editor marks the pattern's block.
	 */
	public function test_a_pattern_changed_in_pattern_builder_after_the_page_made_it_is_not_forked_silently( $mark ) {
		$answer = $this->save( "<!-- wp:site-title /-->\n\n" . $this->image( $this->upload(), 'first' ), $this->evidence( $this->as_read() ) );
		$this->assertSame( 200, $answer->get_status(), $this->said( $answer ) );
		$read  = $answer->get_data()[ Pattern_Builder_Save_To_Theme::EDITOR_FIELD ];
		$slug  = $this->register_file( 'template-media-header-image.php' );
		$given = WP_Block_Patterns_Registry::get_instance()->get_registered( $slug )['content'];

		$request = new WP_REST_Request( 'PUT', '/pattern-builder/v1/patterns/' . $slug );
		$request->set_param( 'content', str_replace( '</figure>', '<figcaption class="wp-element-caption">Person caption</figcaption></figure>', $given ) );
		$this->assertSame( 200, rest_get_server()->dispatch( $request )->get_status() );
		$this->register_file( 'template-media-header-image.php' );
		$theirs = $this->file( 'patterns/template-media-header-image.php' );
		$before = $this->snapshot();
		// The page bears no witness to a pattern its own save wrote.
		$markup = "<!-- wp:site-title /-->\n\n" . ( $mark ? $this->marked( $given, $slug, 'Header image' ) : $given ) . "\n\n<!-- wp:paragraph -->\n<p>New tagline</p>\n<!-- /wp:paragraph -->";

		$response = $this->save( $markup, $this->evidence( $read ) );

		$this->assertSame( 409, $response->get_status(), $this->said( $response ) );
		$this->assertSame( Pattern_Builder_Save_To_Theme::FILE_CHANGED, $response->get_data()['code'] );
		$this->assertSame( array( 'patterns/template-media-header-image.php' ), $response->get_data()['data']['files'] );
		$this->assertStringContainsString( 'patterns/template-media-header-image.php changed after this editor read it', $this->said( $response ) );
		$this->assertStringContainsString( 'It is no longer this template’s own pattern, so Save anyway leaves it as it is.', $this->said( $response ) );
		$this->assertStringNotContainsString( 'write over', $this->said( $response ) );
		$this->assertSame( $before, $this->snapshot() );

		$anyway = $this->save( $markup, $this->anyway( $response ) + $this->evidence( $read ) );

		$this->assertSame( 200, $anyway->get_status(), $this->said( $anyway ) );
		$this->assertSame( $theirs, $this->file( 'patterns/template-media-header-image.php' ) );
		$this->assertSame( array( 'template-media-header-image-2.php', 'template-media-header-image.php' ), $this->patterns() );
		$this->assertStringContainsString( $this->reference( $this->media( 'header-image-2' ) ), $this->file( 'parts/header.html' ) );
		$this->assertStringContainsString( 'New tagline', $this->file( 'parts/header.html' ) );
		$this->assertStringContainsString( $slug . ' itself was not changed', $this->said( $anyway ) );
	}

	/**
	 * Two of the part's own patterns changed by hand while the page was open: one refusal
	 * names both, and Save anyway writes over exactly the files it named. A file that
	 * changed again after the refusal is refused again, with every file the save would
	 * write over named.
	 */
	public function test_one_refusal_names_every_file_that_changed_and_save_anyway_writes_those_alone() {
		$this->save( "<!-- wp:site-title /-->\n\n" . $this->image( $this->upload(), 'one' ) . "\n\n" . $this->image( $this->upload( 'test-image.png' ), 'two' ) );
		$first  = $this->register_file( 'template-media-header-image.php' );
		$second = $this->register_file( 'template-media-header-image-2.php' );
		$read   = $this->as_read();
		$copies = array();
		foreach ( array( $first, $second ) as $slug ) {
			$copies[] = WP_Block_Patterns_Registry::get_instance()->get_registered( $slug )['content'];
		}
		$markup = "<!-- wp:site-title /-->\n\n" . implode( "\n\n", $copies ) . "\n\n<!-- wp:paragraph -->\n<p>New tagline</p>\n<!-- /wp:paragraph -->";
		$paths  = array( 'patterns/template-media-header-image.php', 'patterns/template-media-header-image-2.php' );
		$this->changed_by_hand( $paths[0], 'git one' );
		$this->changed_by_hand( $paths[1], 'git two' );
		$before = $this->snapshot();

		$response = $this->save( $markup, $this->evidence( $read ) );

		$this->assertSame( 409, $response->get_status(), $this->said( $response ) );
		$this->assertSame( $paths, $response->get_data()['data']['files'] );
		$this->assertSame( array_combine( $paths, array( md5( $this->file( $paths[0] ) ), md5( $this->file( $paths[1] ) ) ) ), $response->get_data()['data']['marks'] );
		$this->assertStringContainsString( $paths[0] . ' and ' . $paths[1] . ' changed after this editor read them', $this->said( $response ) );
		$this->assertStringContainsString( 'Saving now would write over those changes.', $this->said( $response ) );
		$this->assertStringNotContainsString( 'no longer this template’s own', $this->said( $response ) );
		$this->assertSame( $before, $this->snapshot() );

		// The second changes again before the person chooses.
		$this->changed_by_hand( $paths[1], 'git two again' );
		$before = $this->snapshot();

		$again = $this->save( $markup, $this->anyway( $response ) + $this->evidence( $read ) );

		$this->assertSame( 409, $again->get_status(), $this->said( $again ) );
		$this->assertSame( $paths, $again->get_data()['data']['files'] );
		$this->assertSame( $before, $this->snapshot() );

		$anyway = $this->save( $markup, $this->anyway( $again ) + $this->evidence( $read ) );

		$this->assertSame( 200, $anyway->get_status(), $this->said( $anyway ) );
		$this->assertStringNotContainsString( 'git', $this->file( $paths[0] ) . $this->file( $paths[1] ) );
		$this->assertStringContainsString( 'New tagline', $this->file( 'parts/header.html' ) );
		$this->assertSame( array( 'template-media-header-image-2.php', 'template-media-header-image.php' ), $this->patterns() );
	}

	/**
	 * Which of the part's two own patterns was changed by hand.
	 *
	 * @return array[]
	 */
	public function one_of_two() {
		return array(
			'the first'  => array( 0 ),
			'the second' => array( 1 ),
		);
	}

	/**
	 * The page changed both of the part's own pictures, and one pattern was changed by hand
	 * meanwhile: the refusal leaves nothing written, the other pattern included.
	 *
	 * @dataProvider one_of_two
	 *
	 * @param int $changed Which pattern changed.
	 */
	public function test_a_refusal_leaves_the_other_pattern_unwritten( $changed ) {
		$this->save( "<!-- wp:site-title /-->\n\n" . $this->image( $this->upload(), 'one' ) . "\n\n" . $this->image( $this->upload( 'test-image.png' ), 'two' ) );
		$slugs = array( $this->register_file( 'template-media-header-image.php' ), $this->register_file( 'template-media-header-image-2.php' ) );
		$read  = $this->as_read();
		$edits = array();
		foreach ( $slugs as $index => $slug ) {
			$word    = $index ? 'two' : 'one';
			$edits[] = str_replace( 'alt="' . $word . '"', 'alt="' . $word . ' edited"', WP_Block_Patterns_Registry::get_instance()->get_registered( $slug )['content'] );
		}
		$path = $changed ? 'patterns/template-media-header-image-2.php' : 'patterns/template-media-header-image.php';
		$this->changed_by_hand( $path, 'git' );
		$before = $this->snapshot();

		$response = $this->save( "<!-- wp:site-title /-->\n\n" . implode( "\n\n", $edits ), $this->evidence( $read ) );

		$this->assertSame( 409, $response->get_status(), $this->said( $response ) );
		$this->assertSame( array( $path ), $response->get_data()['data']['files'] );
		$this->assertSame( $before, $this->snapshot() );
	}

	/**
	 * The copy of a group pattern whose heading was made a paragraph and whose picture was
	 * changed moves whole, marked or not.
	 *
	 * @dataProvider marks
	 *
	 * @param bool $mark Whether the editor marks the copy.
	 */
	public function test_a_group_s_copy_whose_heading_became_a_paragraph_moves_whole( $mark ) {
		$slug = $this->hero();
		file_put_contents( $this->theme_dir . '/parts/header.html', "<!-- wp:site-title /-->\n\n" . $this->reference( $slug ) . "\n" );
		$copy = "<!-- wp:group -->\n<div class=\"wp-block-group\"><!-- wp:paragraph -->\n<p>Welcome</p>\n<!-- /wp:paragraph -->\n\n" . $this->image( $this->upload(), 'changed hero' ) . "</div>\n<!-- /wp:group -->";

		$response = $this->save( "<!-- wp:site-title /-->\n\n" . ( $mark ? $this->marked( $copy, $slug, 'Hero' ) : $copy ) );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame( "<!-- wp:site-title /-->\n\n" . $this->reference( $this->media( 'header-hero' ) ) . "\n", $this->file( 'parts/header.html' ) );
		$this->assertStringContainsString( '<p>Welcome</p>', $this->file( 'patterns/template-media-header-hero.php' ) );
	}

	/**
	 * The part's own file and one of its patterns both changed: one refusal names both, and
	 * Save anyway writes both.
	 */
	public function test_a_refusal_for_the_template_s_file_names_its_changed_patterns_too() {
		list( $slug, $given, $read ) = $this->header_with_its_own_picture();
		$this->changed_by_hand( 'patterns/template-media-header-image.php', 'git' );
		file_put_contents( $this->theme_dir . '/parts/header.html', $this->file( 'parts/header.html' ) . "\n<!-- wp:site-tagline /-->\n" );
		$before = $this->snapshot();
		$markup = "<!-- wp:site-title /-->\n\n" . $given . "\n\n<!-- wp:paragraph -->\n<p>New tagline</p>\n<!-- /wp:paragraph -->";

		$response = $this->save( $markup, $this->evidence( $read, array( $slug => $given ) ) );

		$this->assertSame( 409, $response->get_status(), $this->said( $response ) );
		$this->assertSame( array( 'parts/header.html', 'patterns/template-media-header-image.php' ), $response->get_data()['data']['files'] );
		$this->assertStringContainsString( 'Saving now would write over those changes.', $this->said( $response ) );
		$this->assertSame( $before, $this->snapshot() );

		$anyway = $this->save( $markup, $this->anyway( $response ) + $this->evidence( $read, array( $slug => $given ) ) );

		$this->assertSame( 200, $anyway->get_status(), $this->said( $anyway ) );
		$this->assertSame( "<!-- wp:site-title /-->\n\n" . $this->reference( $slug ) . "\n\n<!-- wp:paragraph -->\n<p>New tagline</p>\n<!-- /wp:paragraph -->\n", $this->file( 'parts/header.html' ) );
		$this->assertStringNotContainsString( 'git', $this->file( 'patterns/template-media-header-image.php' ) );
	}

	/**
	 * The part's own file changed, and so did a pattern a person made their own in Pattern
	 * Builder while the page was open: one refusal names both, and says which Save anyway
	 * writes over and which it leaves as it is. It does as it says.
	 */
	public function test_a_refusal_naming_the_file_and_a_person_s_pattern_tells_them_apart() {
		list( $slug, $given, $read ) = $this->header_with_its_own_picture();
		$request = new WP_REST_Request( 'PUT', '/pattern-builder/v1/patterns/' . $slug );
		$request->set_param( 'content', str_replace( '</figure>', '<figcaption class="wp-element-caption">Person caption</figcaption></figure>', $given ) );
		$this->assertSame( 200, rest_get_server()->dispatch( $request )->get_status() );
		$this->register_file( 'template-media-header-image.php' );
		$theirs = $this->file( 'patterns/template-media-header-image.php' );
		file_put_contents( $this->theme_dir . '/parts/header.html', $this->file( 'parts/header.html' ) . "\n<!-- wp:site-tagline /-->\n" );
		$markup = "<!-- wp:site-title /-->\n\n" . str_replace( 'alt="first"', 'alt="page"', $given ) . "\n\n<!-- wp:paragraph -->\n<p>New tagline</p>\n<!-- /wp:paragraph -->";

		$response = $this->save( $markup, $this->evidence( $read ) );

		$this->assertSame( 409, $response->get_status(), $this->said( $response ) );
		$this->assertSame( array( 'parts/header.html', 'patterns/template-media-header-image.php' ), $response->get_data()['data']['files'] );
		$this->assertSame(
			'Nothing was saved, because parts/header.html and patterns/template-media-header-image.php changed after this editor read them: someone else saved them, or the files were edited. Saving now would write over the change to parts/header.html. patterns/template-media-header-image.php is no longer this template’s own pattern, so Save anyway leaves it as it is. Reload the editor to see the files as they are, or choose Save anyway to keep what is here instead.',
			$this->said( $response )
		);

		$anyway = $this->save( $markup, $this->anyway( $response ) + $this->evidence( $read ) );

		$this->assertSame( 200, $anyway->get_status(), $this->said( $anyway ) );
		$this->assertSame( $theirs, $this->file( 'patterns/template-media-header-image.php' ) );
		$this->assertStringNotContainsString( 'site-tagline', $this->file( 'parts/header.html' ) );
		$this->assertStringContainsString( $this->reference( $this->media( 'header-image-2' ) ), $this->file( 'parts/header.html' ) );
		$this->assertStringContainsString( 'alt="page"', $this->file( 'patterns/template-media-header-image-2.php' ) );
	}

	// What a save says.

	/**
	 * A page that placed a picture and saved still holds the picture as it placed it, and
	 * sends it so with every later save. Those saves write the pattern again as it is, and
	 * say nothing of moving a file; a change to the picture's block is said to be written
	 * into the pattern, whose file is in the theme already.
	 */
	public function test_a_later_save_from_the_page_that_placed_a_picture_says_nothing_of_moving_it() {
		$picture = $this->image( $this->upload(), 'first' );
		$first   = $this->save( "<!-- wp:site-title /-->\n\n" . $picture, $this->evidence( $this->as_read() ) );
		$this->assertSame( 200, $first->get_status(), $this->said( $first ) );
		$this->assertStringContainsString( 'moved into the theme as the pattern “Header image”', $this->said( $first ) );
		$read    = $first->get_data()[ Pattern_Builder_Save_To_Theme::EDITOR_FIELD ];
		$pattern = $this->file( 'patterns/template-media-header-image.php' );
		$before  = $this->snapshot();

		$again = $this->save( "<!-- wp:site-title /-->\n\n" . $picture . "\n\n<!-- wp:paragraph -->\n<p>New tagline</p>\n<!-- /wp:paragraph -->", $this->evidence( $read ) );

		$this->assertSame( 200, $again->get_status(), $this->said( $again ) );
		$this->assertStringNotContainsString( 'Header image', $this->said( $again ) );
		$this->assertSame( $pattern, $this->file( 'patterns/template-media-header-image.php' ) );
		$after = $this->snapshot();
		unset( $before['parts/header.html'], $after['parts/header.html'] );
		$this->assertSame( $before, $after );
		$this->assertStringContainsString( 'New tagline', $this->file( 'parts/header.html' ) );
		$read = $again->get_data()[ Pattern_Builder_Save_To_Theme::EDITOR_FIELD ];

		$changed = $this->save( "<!-- wp:site-title /-->\n\n" . str_replace( 'alt="first"', 'alt="changed"', $picture ), $this->evidence( $read ) );

		$this->assertSame( 200, $changed->get_status(), $this->said( $changed ) );
		$this->assertSame( 'What was changed here is written into the pattern “Header image”, which is this template’s own and holds its picture.', $this->said( $changed ) );
		$this->assertStringContainsString( 'alt="changed"', $this->file( 'patterns/template-media-header-image.php' ) );
	}

	/**
	 * The template's own pattern deleted while the page was open is made again of the page's
	 * copy, under its own name, without the name WordPress 7.2 copied onto the copy from the
	 * pattern's title.
	 *
	 * @dataProvider marks
	 *
	 * @param bool $mark Whether the editor marks the pattern's block.
	 */
	public function test_the_template_s_own_pattern_deleted_while_the_page_was_open_is_made_again_without_the_copied_name( $mark ) {
		list( $slug, $given, $read ) = $this->header_with_its_own_picture();
		unlink( $this->theme_dir . '/patterns/template-media-header-image.php' );
		( new Pattern_File_Store() )->flush_pattern_caches();
		WP_Block_Patterns_Registry::get_instance()->unregister( $slug );
		$copy = str_replace( 'alt="first"', 'alt="edited"', $given );

		$response = $this->save( "<!-- wp:site-title /-->\n\n" . ( $mark ? $this->marked( $copy, $slug, 'Header image' ) : $copy ), $this->evidence( $read ) );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame( "<!-- wp:site-title /-->\n\n" . $this->reference( $slug ) . "\n", $this->file( 'parts/header.html' ) );
		$this->assertStringContainsString( 'alt="edited"', $this->file( 'patterns/template-media-header-image.php' ) );
		$this->assertStringNotContainsString( 'metadata', $this->file( 'patterns/template-media-header-image.php' ) );
	}

	// Pattern Builder's writes of the whole theme.

	/**
	 * Re-writing every theme pattern from the Configuration screen is nobody editing the
	 * template's own pattern: the pattern keeps its mark, and the template's next picture
	 * is written into it. A pattern a person made keeps having none.
	 */
	public function test_re_writing_every_theme_pattern_keeps_the_template_s_own_pattern_its_own() {
		$this->header_with_its_own_picture();
		$made = $this->file( 'patterns/template-media-header-image.php' );
		$this->hidden_pattern( 'note', 'Note', "<!-- wp:paragraph -->\n<p>A note</p>\n<!-- /wp:paragraph -->" );

		$request = new WP_REST_Request( 'POST', '/pattern-builder/v1/process-theme' );
		$request->set_param( 'importImages', 'false' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$this->assertSame( 200, rest_get_server()->dispatch( $request )->get_status() );

		$this->assertSame( $made, $this->file( 'patterns/template-media-header-image.php' ) );
		$this->assertStringNotContainsString( 'Template Media:', $this->file( 'patterns/note.php' ) );

		$response = $this->save( "<!-- wp:site-title /-->\n\n" . $this->image( $this->upload( 'test-image.png' ), 'second' ), $this->evidence( $this->as_read() ) );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame( array( 'note.php', 'template-media-header-image.php' ), $this->patterns() );
		$this->assertStringContainsString( 'alt="second"', $this->file( 'patterns/template-media-header-image.php' ) );
	}
}
