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

			$anyway = $this->save( "<!-- wp:site-title /-->\n\n" . $copy . $tagline, array( Pattern_Builder_Save_To_Theme::OVERWRITE => true ) + $evidence );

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
	 * A block that shares nothing with the pattern but its own name is not its copy, though
	 * it stands in its place: its picture moves by itself.
	 */
	public function test_a_block_that_shares_only_its_name_with_the_pattern_is_not_its_copy() {
		$slug = $this->hero();
		file_put_contents( $this->theme_dir . '/parts/header.html', "<!-- wp:site-title /-->\n\n" . $this->reference( $slug ) . "\n" );
		$url   = wp_get_attachment_url( $this->upload() );
		$other = "<!-- wp:group -->\n<div class=\"wp-block-group\"><!-- wp:cover {\"url\":\"" . $url . "\",\"dimRatio\":50} -->\n<div class=\"wp-block-cover\"><span aria-hidden=\"true\" class=\"wp-block-cover__background has-background-dim\"></span><img class=\"wp-block-cover__image-background\" alt=\"\" src=\"" . $url . "\" data-object-fit=\"cover\"/><div class=\"wp-block-cover__inner-container\"></div></div>\n<!-- /wp:cover --></div>\n<!-- /wp:group -->";

		$response = $this->save( "<!-- wp:site-title /-->\n\n" . $other );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertStringContainsString( "<!-- wp:group -->\n<div class=\"wp-block-group\">" . $this->reference( $this->media( 'header-cover' ) ), $this->file( 'parts/header.html' ) );
		$this->assertStringContainsString( 'The file no longer references ' . $slug, $this->said( $response ) );
		$this->assertStringNotContainsString( 'placed from the pattern', $this->said( $response ) );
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
}
