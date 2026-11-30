<?php
/**
 * What a save to the theme does with the things a template file cannot carry: the media
 * it moves into patterns of its own, the menus it writes into their blocks, and the links
 * it writes as paths.
 *
 * @package PatternBuilder
 */

use TwentyBellows\PatternBuilder\Pattern_Builder_Save_To_Theme;

class Test_Save_To_Theme_Site_Data extends Pattern_Test_Case {
	/**
	 * The theme the tests write.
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
		mkdir( $this->theme_dir . '/patterns' );
		add_filter( 'pre_http_request', array( $this, 'serve_uploads' ), 10, 3 );
	}

	public function tear_down() {
		remove_filter( 'filesystem_method', array( $this, 'direct' ) );
		remove_filter( 'pre_http_request', array( $this, 'serve_uploads' ), 10 );
		remove_filter( 'map_meta_cap', array( $this, 'deny_unfiltered_html' ), 10 );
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
	 * Takes `unfiltered_html` from everyone.
	 *
	 * @param string[] $caps The capabilities a check needs.
	 * @param string   $cap  The capability asked about.
	 * @return string[]
	 */
	public function deny_unfiltered_html( $caps, $cap ) {
		if ( 'unfiltered_html' === $cap ) {
			$caps[] = 'do_not_allow';
		}

		return $caps;
	}

	/**
	 * Answers a request for a file of the media library from the uploads folder, as the
	 * site's own web server would.
	 *
	 * @param mixed  $pre  The answer so far.
	 * @param array  $args The request.
	 * @param string $url  Its address.
	 * @return mixed
	 */
	public function serve_uploads( $pre, $args, $url ) {
		$uploads = wp_get_upload_dir();
		$path    = str_replace( $uploads['baseurl'], $uploads['basedir'], (string) $url );
		if ( $path === $url || ! is_file( $path ) || empty( $args['filename'] ) ) {
			return $pre;
		}

		copy( $path, $args['filename'] );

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
	}

	/**
	 * Saves the header part the way the Site Editor does.
	 *
	 * @param string $content What the editor holds.
	 * @param array  $with    What else the request carries.
	 * @param string $slug    The part.
	 * @return WP_REST_Response
	 */
	private function save( $content, $with = array(), $slug = 'header' ) {
		$request = new WP_REST_Request( 'PUT', '/wp/v2/template-parts/' . get_stylesheet() . '//' . $slug );
		foreach ( array( 'content' => $content ) + $with as $key => $value ) {
			$request->set_param( $key, $value );
		}

		return rest_get_server()->dispatch( $request );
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
	 * Every file of the theme and what it holds.
	 *
	 * @return string[] Path => checksum.
	 */
	private function snapshot() {
		clearstatcache();
		$files = array();
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $this->theme_dir, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			$files[ substr( $file->getPathname(), strlen( $this->theme_dir ) ) ] = md5_file( $file->getPathname() );
		}
		ksort( $files );

		return $files;
	}

	/**
	 * An Image block showing a file of the media library.
	 *
	 * @param int $id The attachment.
	 * @return string
	 */
	private function image( $id ) {
		return '<!-- wp:image {"id":' . $id . ',"sizeSlug":"full","linkDestination":"none"} -->' . "\n" . '<figure class="wp-block-image size-full"><img src="' . wp_get_attachment_url( $id ) . '" alt="" class="wp-image-' . $id . '"/></figure>' . "\n" . '<!-- /wp:image -->';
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
	 * Registers a theme pattern file as WordPress would on the next request: its PHP run.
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

		$this->register_pattern( $data['slug'], $content, array( 'title' => $data['title'] ) );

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
	 * A menu.
	 *
	 * @param string $content Its blocks.
	 * @param string $date    When it was made and last changed.
	 * @param string $title   Its title.
	 * @return int
	 */
	private function menu( $content, $date = '2020-01-01 00:00:00', $title = 'Menu' ) {
		return self::factory()->post->create(
			array(
				'post_type'    => 'wp_navigation',
				'post_status'  => 'publish',
				'post_title'   => $title,
				'post_content' => $content,
				'post_date'    => $date,
			)
		);
	}

	// Media.

	public function test_a_pattern_made_of_media_is_marked_as_made_for_its_template() {
		$this->save( $this->image( $this->upload() ) );

		$this->assertSame( array( 'template-media-header-image.php' ), $this->patterns() );
		$pattern = $this->file( 'patterns/template-media-header-image.php' );
		$this->assertStringContainsString( ' * Slug: ' . get_stylesheet() . '/template-media-header-image', $pattern );
		$this->assertStringContainsString( ' * Title: Header image', $pattern );
		$this->assertStringContainsString( ' * Template Media: parts/header', $pattern );
		$this->assertStringContainsString( ' * Inserter: no', $pattern );
		$this->assertSame( '<!-- wp:pattern {"slug":"' . get_stylesheet() . '/template-media-header-image"} /-->' . "\n", $this->file( 'parts/header.html' ) );
	}

	/**
	 * Under a child theme the parent's part is saved into the child, and the pattern made of
	 * its picture, and the picture, go into the child with it.
	 */
	public function test_under_a_child_theme_a_parents_part_and_its_media_pattern_go_into_the_child() {
		$this->theme_dir = $this->use_a_template_theme( true );
		$parent          = get_template_directory();
		mkdir( $this->theme_dir . '/patterns' );
		unlink( $this->theme_dir . '/parts/header.html' );
		$header = file_get_contents( $parent . '/parts/header.html' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$before = $this->files_of( $parent );

		$response = $this->save( $this->image( $this->upload() ) );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame( array( 'template-media-header-image.php' ), $this->patterns() );
		$this->assertStringContainsString( ' * Slug: ' . get_stylesheet() . '/template-media-header-image', $this->file( 'patterns/template-media-header-image.php' ) );
		$this->assertSame( 1, preg_match( "#get_theme_file_uri\\( '(assets/images/canola(-\\d+)?\\.jpg)' \\)#", $this->file( 'patterns/template-media-header-image.php' ), $image ) );
		$this->assertNotNull( $this->file( $image[1] ) );
		$this->assertSame( '<!-- wp:pattern {"slug":"' . get_stylesheet() . '/template-media-header-image"} /-->' . "\n", $this->file( 'parts/header.html' ) );
		$this->assertSame( $header, file_get_contents( $parent . '/parts/header.html' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertSame( $before, $this->files_of( $parent ) );
	}

	/**
	 * Every file of a folder and what it holds.
	 *
	 * @param string $directory The folder.
	 * @return string[] Path inside it => checksum.
	 */
	private function files_of( $directory ) {
		clearstatcache();
		$files = array();
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $directory, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			$files[ substr( $file->getPathname(), strlen( $directory ) ) ] = md5_file( $file->getPathname() );
		}
		ksort( $files );

		return $files;
	}

	/**
	 * A pattern someone wrote is theirs however it is titled and wherever it is hidden.
	 */
	public function test_a_person_s_own_hidden_pattern_is_never_written_over() {
		$own  = "<!-- wp:paragraph -->\n<p>Top bar: free shipping</p>\n<!-- /wp:paragraph -->";
		$slug = $this->hidden_pattern( 'header-top-bar', 'Header top bar', $own );
		file_put_contents( $this->theme_dir . '/parts/header.html', '<!-- wp:pattern {"slug":"' . $slug . '"} /-->' . "\n\n<!-- wp:site-title /-->\n" );
		file_put_contents( $this->theme_dir . '/parts/footer.html', '<!-- wp:pattern {"slug":"' . $slug . '"} /-->' . "\n" );
		$before = $this->file( 'patterns/header-top-bar.php' );

		// Its copy is edited in the header alone, and a logo is added.
		$response = $this->save( "<!-- wp:paragraph -->\n<p>Top bar: free shipping this week</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:site-title /-->\n\n" . $this->image( $this->upload() ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $before, $this->file( 'patterns/header-top-bar.php' ) );
		$this->assertSame( array( 'header-top-bar.php', 'template-media-header-image.php' ), $this->patterns() );
		$this->assertSame(
			"<!-- wp:paragraph -->\n<p>Top bar: free shipping this week</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:site-title /-->\n\n" . '<!-- wp:pattern {"slug":"' . get_stylesheet() . '/template-media-header-image"} /-->' . "\n",
			$this->file( 'parts/header.html' )
		);
		$this->assertSame( '<!-- wp:pattern {"slug":"' . $slug . '"} /-->' . "\n", $this->file( 'parts/footer.html' ) );
	}

	/**
	 * A pattern named as this class names them but with no header to say whose it is.
	 */
	public function test_a_pattern_with_the_name_and_no_header_is_not_written_over() {
		$first = $this->upload();
		$slug  = $this->hidden_pattern( 'template-media-header-image', 'Header image', $this->image( $first ) );
		file_put_contents( $this->theme_dir . '/parts/header.html', '<!-- wp:pattern {"slug":"' . $slug . '"} /-->' . "\n" );
		$before = $this->file( 'patterns/template-media-header-image.php' );

		$this->save( $this->image( $this->upload( 'test-image.png' ) ), array( Pattern_Builder_Save_To_Theme::WITNESSES => array( $slug => $this->image( $first ) ) ) );

		$this->assertSame( $before, $this->file( 'patterns/template-media-header-image.php' ) );
		$this->assertSame( array( 'template-media-header-image-2.php', 'template-media-header-image.php' ), $this->patterns() );
	}

	/**
	 * The editor marks the one block of a pattern with it on WordPress 7.2 and not on 6.8.
	 *
	 * @return array[]
	 */
	public function marks() {
		return array(
			'marked with the pattern' => array( true ),
			'not marked'              => array( false ),
		);
	}

	/**
	 * @dataProvider marks
	 *
	 * @param bool $marked Whether the editor marked the block.
	 */
	public function test_the_template_s_own_pattern_is_written_over_when_its_blocks_come_back_changed( $marked ) {
		$this->save( "<!-- wp:site-title /-->\n\n" . $this->image( $this->upload() ) );
		$slug   = $this->register_file( 'template-media-header-image.php' );
		$second = $this->upload( 'test-image.png' );
		$image  = $this->image( $second );
		if ( $marked ) {
			$image = str_replace( '"linkDestination":"none"}', '"linkDestination":"none","metadata":{"patternName":"' . $slug . '","name":"Header image"}}', $image );
		}

		$response = $this->save( "<!-- wp:site-title /-->\n\n" . $image );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame( array( 'template-media-header-image.php' ), $this->patterns() );
		$this->assertStringContainsString( basename( wp_get_attachment_url( $second ) ), $this->file( 'patterns/template-media-header-image.php' ) );
		$this->assertStringContainsString( ' * Template Media: parts/header', $this->file( 'patterns/template-media-header-image.php' ) );
		$this->assertSame( "<!-- wp:site-title /-->\n\n" . '<!-- wp:pattern {"slug":"' . $slug . '"} /-->' . "\n", $this->file( 'parts/header.html' ) );
	}

	/**
	 * Saved again and again with nothing changed, one pattern stays one pattern.
	 */
	public function test_saving_again_unchanged_makes_no_more_patterns() {
		$this->save( $this->image( $this->upload() ) . "\n\n<!-- wp:site-title /-->\n\n" . $this->image( $this->upload( 'test-image.png' ) ) );
		$this->assertCount( 2, $this->patterns() );
		$file   = $this->file( 'parts/header.html' );
		$before = $this->snapshot();

		for ( $round = 0; $round < 3; $round++ ) {
			$copies = array();
			foreach ( $this->patterns() as $pattern ) {
				$slug            = $this->register_file( $pattern );
				$copies[ $slug ] = WP_Block_Patterns_Registry::get_instance()->get_registered( $slug )['content'];
			}
			$inlined = preg_replace_callback(
				'#<!-- wp:pattern \{"slug":"([^"]+)"\} /-->#',
				static function ( $found ) use ( $copies ) {
					return $copies[ $found[1] ];
				},
				$file
			);

			$response = $this->save( $inlined );

			$this->assertSame( '', $this->said( $response ) );
			$this->assertSame( $before, $this->snapshot() );
		}
	}

	/**
	 * Once another file places it, the pattern is no longer this template's alone.
	 */
	public function test_a_pattern_another_file_places_is_not_written_over() {
		$this->save( $this->image( $this->upload() ) );
		$slug   = $this->register_file( 'template-media-header-image.php' );
		$before = $this->file( 'patterns/template-media-header-image.php' );
		file_put_contents( $this->theme_dir . '/templates/index.html', '<!-- wp:pattern {"slug":"' . $slug . '"} /-->' . "\n" );

		$response = $this->save( $this->image( $this->upload( 'test-image.png' ) ) );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame( $before, $this->file( 'patterns/template-media-header-image.php' ) );
		$this->assertSame( array( 'template-media-header-image-2.php', 'template-media-header-image.php' ), $this->patterns() );
		$this->assertSame( '<!-- wp:pattern {"slug":"' . get_stylesheet() . '/template-media-header-image-2"} /-->' . "\n", $this->file( 'parts/header.html' ) );
	}

	/**
	 * Two parts titled alike each get their own.
	 */
	public function test_two_parts_with_one_title_do_not_share_a_pattern() {
		$this->save( $this->image( $this->upload() ) );
		$slug   = $this->register_file( 'template-media-header-image.php' );
		$before = $this->file( 'patterns/template-media-header-image.php' );

		$request = new WP_REST_Request( 'POST', '/wp/v2/template-parts' );
		foreach ( array(
			'slug'    => 'header-alt',
			'title'   => 'Header',
			'area'    => 'header',
			'content' => '<!-- wp:pattern {"slug":"' . $slug . '"} /-->',
		) as $key => $value ) {
			$request->set_param( $key, $value );
		}
		$this->assertSame( 201, rest_get_server()->dispatch( $request )->get_status() );

		$response = $this->save( $this->image( $this->upload( 'test-image.png' ) ), array(), 'header-alt' );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame( $before, $this->file( 'patterns/template-media-header-image.php' ) );
		$this->assertSame( array( 'template-media-header-alt-image.php', 'template-media-header-image.php' ), $this->patterns() );
		$this->assertStringContainsString( ' * Template Media: parts/header-alt', $this->file( 'patterns/template-media-header-alt-image.php' ) );
		$this->assertSame( '<!-- wp:pattern {"slug":"' . $slug . '"} /-->' . "\n", $this->file( 'parts/header.html' ) );
	}

	/**
	 * A picture placed and saved, taken out and saved, and another placed and saved: the
	 * pattern the first save made, which nothing references any more, takes the second
	 * picture, and patterns do not pile up.
	 */
	public function test_a_pattern_nothing_references_any_more_takes_the_template_s_next_picture() {
		$this->save( "<!-- wp:site-title /-->\n\n" . $this->image( $this->upload() ) );
		$this->save( '<!-- wp:site-title /-->' );
		$this->assertSame( "<!-- wp:site-title /-->\n", $this->file( 'parts/header.html' ) );
		$this->assertSame( array( 'template-media-header-image.php' ), $this->patterns() );

		$second   = $this->upload( 'test-image.png' );
		$response = $this->save( "<!-- wp:site-title /-->\n\n" . $this->image( $second ) );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame( array( 'template-media-header-image.php' ), $this->patterns() );
		$pattern = $this->file( 'patterns/template-media-header-image.php' );
		$this->assertStringContainsString( basename( wp_get_attachment_url( $second ) ), $pattern );
		$this->assertStringContainsString( ' * Title: Header image', $pattern );
		$this->assertStringContainsString( ' * Template Media: parts/header', $pattern );
		$this->assertSame( "<!-- wp:site-title /-->\n\n" . '<!-- wp:pattern {"slug":"' . get_stylesheet() . '/template-media-header-image"} /-->' . "\n", $this->file( 'parts/header.html' ) );
		$this->assertStringContainsString( 'moved into the theme as the pattern “Header image”', $this->said( $response ) );
	}

	/**
	 * Only a pattern with both marks that nothing places is taken: not one without the
	 * header, one made for another template, one another file places, or one a post places.
	 */
	public function test_only_a_marked_pattern_nothing_places_takes_the_next_picture() {
		$first = $this->upload();
		$made  = $this->theme_dir . '/patterns/template-media-header-image.php';
		$cases = array(
			'no header'        => function () use ( $made ) {
				file_put_contents( $made, str_replace( " *\n * Template Media: parts/header\n", '', file_get_contents( $made ) ) );
			},
			'another template' => function () use ( $made ) {
				file_put_contents( $made, str_replace( 'Template Media: parts/header', 'Template Media: parts/footer', file_get_contents( $made ) ) );
			},
			'placed by a file' => function ( $slug ) {
				file_put_contents( $this->theme_dir . '/templates/index.html', '<!-- wp:pattern {"slug":"' . $slug . '"} /-->' . "\n" );
			},
			'placed by a post' => function ( $slug ) {
				self::factory()->post->create( array( 'post_content' => '<!-- wp:pattern {"slug":"' . $slug . '"} /-->' ) );
			},
		);

		foreach ( $cases as $case => $make ) {
			array_map( 'unlink', glob( $this->theme_dir . '/patterns/*.php' ) );
			file_put_contents( $this->theme_dir . '/templates/index.html', "<!-- wp:template-part {\"slug\":\"header\"} /-->\n<!-- wp:post-content /-->\n" );
			foreach ( get_posts( array( 'fields' => 'ids' ) ) as $post ) {
				wp_delete_post( $post, true );
			}
			$this->save( $this->image( $first ) );
			$this->save( '<!-- wp:site-title /-->' );
			$make( get_stylesheet() . '/template-media-header-image' );
			$before = $this->file( 'patterns/template-media-header-image.php' );

			$response = $this->save( $this->image( $this->upload( 'test-image.png' ) ) );

			$this->assertSame( 200, $response->get_status(), $case . ': ' . $this->said( $response ) );
			$this->assertSame( $before, $this->file( 'patterns/template-media-header-image.php' ), $case );
			$this->assertSame( array( 'template-media-header-image-2.php', 'template-media-header-image.php' ), $this->patterns(), $case );
		}
	}

	/**
	 * What a person may do to a pattern made of a template's media, in Pattern Builder's
	 * editor or by hand, that makes it theirs.
	 *
	 * @return array[]
	 */
	public function adoptions() {
		return array(
			'put in the inserter and retitled' => array(
				static function ( $pattern ) {
					$pattern->inserter = true;
					$pattern->title    = 'Brand logo';
				},
			),
			'made synced'                      => array(
				static function ( $pattern ) {
					$pattern->synced = true;
				},
			),
			'retitled'                         => array(
				static function ( $pattern ) {
					$pattern->title = 'Our logo';
				},
			),
			'described'                        => array(
				static function ( $pattern ) {
					$pattern->description = 'The logo, for pages too.';
				},
			),
			'categorised'                      => array(
				static function ( $pattern ) {
					$pattern->categories = array( 'featured' );
				},
			),
			'given keywords'                   => array(
				static function ( $pattern ) {
					$pattern->keywords = array( 'logo' );
				},
			),
		);
	}

	/**
	 * Changes the header's own media pattern as a person would in Pattern Builder's editor.
	 *
	 * @param callable $adopt What the person changes.
	 * @return string The pattern file as it then is.
	 */
	private function adopt( $adopt ) {
		$store   = new TwentyBellows\PatternBuilder\Pattern_File_Store();
		$pattern = $store->find_theme_pattern( get_stylesheet() . '/template-media-header-image' );
		$adopt( $pattern );
		$this->assertNotWPError( $store->update_theme_pattern( $pattern ) );
		$this->register_file( 'template-media-header-image.php' );

		return $this->file( 'patterns/template-media-header-image.php' );
	}

	/**
	 * A pattern the template's save left behind, which a person then made their own, is
	 * not taken for the template's next picture: that picture gets a pattern of its own.
	 *
	 * @dataProvider adoptions
	 *
	 * @param callable $adopt What the person changed.
	 */
	public function test_a_pattern_a_person_made_their_own_is_not_taken_for_the_next_picture( $adopt ) {
		$this->save( "<!-- wp:site-title /-->\n\n" . $this->image( $this->upload() ) );
		$this->save( '<!-- wp:site-title /-->' );
		$before = $this->adopt( $adopt );

		$response = $this->save( "<!-- wp:site-title /-->\n\n" . $this->image( $this->upload( 'test-image.png' ) ) );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame( $before, $this->file( 'patterns/template-media-header-image.php' ) );
		$this->assertSame( array( 'template-media-header-image-2.php', 'template-media-header-image.php' ), $this->patterns() );
		$this->assertSame( "<!-- wp:site-title /-->\n\n" . '<!-- wp:pattern {"slug":"' . get_stylesheet() . '/template-media-header-image-2"} /-->' . "\n", $this->file( 'parts/header.html' ) );
	}

	/**
	 * Nor is it written over when the template still references it and its picture is
	 * changed there: the changed block becomes a new pattern, and the person's stays theirs.
	 *
	 * @dataProvider adoptions
	 *
	 * @param callable $adopt What the person changed.
	 */
	public function test_a_pattern_a_person_made_their_own_is_not_written_over_from_the_template( $adopt ) {
		$this->save( "<!-- wp:site-title /-->\n\n" . $this->image( $this->upload() ) );
		$before = $this->adopt( $adopt );

		$response = $this->save( "<!-- wp:site-title /-->\n\n" . $this->image( $this->upload( 'test-image.png' ) ) );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame( $before, $this->file( 'patterns/template-media-header-image.php' ) );
		$this->assertSame( array( 'template-media-header-image-2.php', 'template-media-header-image.php' ), $this->patterns() );
		$this->assertSame( "<!-- wp:site-title /-->\n\n" . '<!-- wp:pattern {"slug":"' . get_stylesheet() . '/template-media-header-image-2"} /-->' . "\n", $this->file( 'parts/header.html' ) );
	}

	/**
	 * A line a person added to the header by hand makes the pattern theirs too, and a
	 * second picture's pattern, numbered and titled so, is still the template's own.
	 */
	public function test_only_a_header_exactly_as_made_is_the_template_s_own() {
		$this->save( "<!-- wp:site-title /-->\n\n" . $this->image( $this->upload() ) . "\n\n" . $this->image( $this->upload( 'test-image.png' ) ) );
		$this->assertSame( array( 'template-media-header-image-2.php', 'template-media-header-image.php' ), $this->patterns() );
		$this->save( '<!-- wp:site-title /-->' );
		$made = $this->theme_dir . '/patterns/template-media-header-image.php';
		file_put_contents( $made, str_replace( ' * Template Media: parts/header', " * Template Media: parts/header\n * Kept for the shop's pages.", file_get_contents( $made ) ) );
		$before = $this->snapshot();

		$response = $this->save( "<!-- wp:site-title /-->\n\n" . $this->image( $this->upload( 'codeispoetry.png' ) ) );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame( $before['/patterns/template-media-header-image.php'], $this->snapshot()['/patterns/template-media-header-image.php'] );
		$this->assertSame( array( 'template-media-header-image-2.php', 'template-media-header-image.php' ), $this->patterns() );
		$this->assertSame( "<!-- wp:site-title /-->\n\n" . '<!-- wp:pattern {"slug":"' . get_stylesheet() . '/template-media-header-image-2"} /-->' . "\n", $this->file( 'parts/header.html' ) );
		$this->assertStringContainsString( ' * Title: Header image 2', $this->file( 'patterns/template-media-header-image-2.php' ) );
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
	 * Two ways a save comes to write over the template's own media pattern while the editor
	 * still has the pattern as its page was given it: a picture changed in it, and a
	 * picture placed after the pattern was left behind, which reuses it.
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
	 * A save wrote a new picture into the template's own media pattern, and the editor's
	 * undo then brought the old picture back. The editor's witness of that pattern is the
	 * old one, from before the save, so it is never what decides: the old picture is a
	 * change to the pattern as its file is now, and goes back into it.
	 *
	 * @dataProvider rewrites
	 *
	 * @param bool $reused Whether the pattern was left behind and reused.
	 * @param bool $mark   Whether the editor marks the pattern's block, as 7.2 does.
	 */
	public function test_an_undo_after_a_save_wrote_the_template_s_own_pattern_is_saved( $reused, $mark ) {
		$red = $this->upload();
		$this->save( "<!-- wp:site-title /-->\n\n" . $this->image( $red ) );
		// The editor's page is loaded: it inlines the pattern, and keeps it as its witness.
		$slug    = $this->register_file( 'template-media-header-image.php' );
		$given   = WP_Block_Patterns_Registry::get_instance()->get_registered( $slug )['content'];
		$was     = $mark ? $this->marked( $given, $slug, 'Header image' ) : $given;
		$witness = array( Pattern_Builder_Save_To_Theme::WITNESSES => array( $slug => $given ) );

		$green = $this->upload( 'test-image.png' );
		if ( $reused ) {
			// Taken out and saved; then another picture placed and saved, which reuses it.
			$this->save( '<!-- wp:site-title /-->', $witness );
			$this->save( "<!-- wp:site-title /-->\n\n" . $this->image( $green ), $witness );
		} else {
			$this->save( "<!-- wp:site-title /-->\n\n" . ( $mark ? $this->marked( $this->image( $green ), $slug, 'Header image' ) : $this->image( $green ) ), $witness );
		}
		$this->register_file( 'template-media-header-image.php' );
		$this->assertStringContainsString( basename( wp_get_attachment_url( $green ) ), $this->file( 'patterns/template-media-header-image.php' ) );

		// Undone: the editor holds the pattern as its page was given it.
		$response = $this->save( "<!-- wp:site-title /-->\n\n" . $was, $witness );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame( array( 'template-media-header-image.php' ), $this->patterns() );
		$this->assertSame( "<!-- wp:site-title /-->\n\n" . '<!-- wp:pattern {"slug":"' . get_stylesheet() . '/template-media-header-image"} /-->' . "\n", $this->file( 'parts/header.html' ) );
		$pattern = $this->file( 'patterns/template-media-header-image.php' );
		$this->assertStringContainsString( basename( wp_get_attachment_url( $red ) ), $pattern );
		$this->assertStringNotContainsString( basename( wp_get_attachment_url( $green ) ), $pattern );
	}

	/**
	 * Three pictures in one part make three patterns, each with a title of its own.
	 */
	public function test_patterns_made_of_one_template_s_pictures_have_titles_of_their_own() {
		$response = $this->save( $this->image( $this->upload() ) . "\n\n" . $this->image( $this->upload( 'test-image.png' ) ) . "\n\n" . $this->image( $this->upload( 'codeispoetry.png' ) ) );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$titles = array();
		foreach ( $this->patterns() as $pattern ) {
			preg_match( '/^ \* Title: (.*)$/m', $this->file( 'patterns/' . $pattern ), $title );
			$titles[ $pattern ] = $title[1];
		}
		$this->assertSame(
			array(
				'template-media-header-image-2.php' => 'Header image 2',
				'template-media-header-image-3.php' => 'Header image 3',
				'template-media-header-image.php'   => 'Header image',
			),
			$titles
		);
	}

	/**
	 * Rewriting the template's own pattern when its picture is the theme's already moves
	 * nothing, and the note does not say it did.
	 */
	public function test_rewriting_the_template_s_own_pattern_says_nothing_moved_when_nothing_did() {
		$first = $this->save( $this->image( $this->upload() ) );
		$this->assertStringContainsString( 'moved into the theme as the pattern “Header image”', $this->said( $first ) );
		$slug   = $this->register_file( 'template-media-header-image.php' );
		$copy   = WP_Block_Patterns_Registry::get_instance()->get_registered( $slug )['content'];
		$assets = glob( $this->theme_dir . '/assets/images/*' );

		$response = $this->save( str_replace( 'alt=""', 'alt="Canola, described"', $copy ) );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame( array( 'template-media-header-image.php' ), $this->patterns() );
		$this->assertStringContainsString( 'Canola, described', $this->file( 'patterns/template-media-header-image.php' ) );
		$this->assertSame( $assets, glob( $this->theme_dir . '/assets/images/*' ) );
		$this->assertStringNotContainsString( 'moved into the theme', $this->said( $response ) );
		$this->assertStringContainsString( 'written into the pattern “Header image”', $this->said( $response ) );
	}

	/**
	 * A pattern holding an image of the theme, and the header that places it.
	 *
	 * @return array { slug, content as registered }.
	 */
	private function hero_pattern() {
		mkdir( $this->theme_dir . '/assets/images', 0777, true );
		copy( DIR_TESTDATA . '/images/canola.jpg', $this->theme_dir . '/assets/images/hero.jpg' );
		$url     = get_theme_file_uri( 'assets/images/hero.jpg' );
		$content = "<!-- wp:group -->\n<div class=\"wp-block-group\"><!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Welcome</h2>\n<!-- /wp:heading -->\n\n<!-- wp:image -->\n<figure class=\"wp-block-image\"><img src=\"$url\" alt=\"\"/></figure>\n<!-- /wp:image --></div>\n<!-- /wp:group -->";
		$slug    = $this->hidden_pattern( 'header-hero', 'Header hero', $content, str_replace( $url, "<?php echo esc_url( get_theme_file_uri( 'assets/images/hero.jpg' ) ); ?>", $content ) );
		file_put_contents( $this->theme_dir . '/parts/header.html', '<!-- wp:pattern {"slug":"' . $slug . '"} /-->' . "\n" );

		return array( $slug, $content );
	}

	/**
	 * Blocks that were a pattern's and hold its media, changed in the template, or sent by
	 * a client that says nothing of how its editor writes the pattern. A template has to
	 * hold its media in a pattern, so they become one of the template's own, and the
	 * pattern they came from stays as it is.
	 *
	 * @dataProvider marks
	 *
	 * @param bool $marked Whether the editor marked the block.
	 */
	public function test_a_copy_of_a_pattern_with_media_is_written_as_the_template_s_own_without_a_witness( $marked ) {
		list( $slug, $content ) = $this->hero_pattern();
		$original               = $this->file( 'patterns/header-hero.php' );
		$saved                  = str_replace( 'Welcome', 'Welcome to the header only', $content );
		if ( $marked ) {
			$saved = str_replace( '<!-- wp:group -->', '<!-- wp:group {"metadata":{"patternName":"' . $slug . '","name":"Header hero"}} -->', $saved );
		}

		$response = $this->save( $saved );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame( $original, $this->file( 'patterns/header-hero.php' ) );
		$this->assertCount( 2, $this->patterns() );
		$made = current( array_diff( $this->patterns(), array( 'header-hero.php' ) ) );
		$this->assertSame( 'template-media-header-header-hero.php', $made );
		$this->assertStringContainsString( "get_theme_file_uri( 'assets/images/hero.jpg' )", $this->file( 'patterns/' . $made ) );
		$this->assertStringContainsString( 'Template Media: parts/header', $this->file( 'patterns/' . $made ) );
		// The whole copy, marked by the editor or not: the picture stays with its group.
		$this->assertStringContainsString( 'Welcome to the header only', $this->file( 'patterns/' . $made ) );
		$this->assertSame( '<!-- wp:pattern {"slug":"' . get_stylesheet() . '/template-media-header-header-hero"} /-->' . "\n", $this->file( 'parts/header.html' ) );
		if ( $marked ) {
			$this->assertStringContainsString( 'The blocks placed from the pattern ' . $slug . ' are not that pattern as they are here', $this->said( $response ) );
			$this->assertStringContainsString( $slug . ' itself was not changed', $this->said( $response ) );
		}
	}

	/**
	 * With the editor's own writing of the pattern to compare against, a difference is a
	 * change someone made, and the changed copy becomes a pattern of the template's own.
	 *
	 * @dataProvider marks
	 *
	 * @param bool $marked Whether the editor marked the block.
	 */
	public function test_a_changed_copy_of_a_pattern_with_media_becomes_the_template_s_own_pattern( $marked ) {
		list( $slug, $content ) = $this->hero_pattern();
		$original               = $this->file( 'patterns/header-hero.php' );
		$saved                  = str_replace( 'Welcome', 'Welcome to the header only', $content );
		if ( $marked ) {
			$saved = str_replace( '<!-- wp:group -->', '<!-- wp:group {"metadata":{"patternName":"' . $slug . '","name":"Header hero"}} -->', $saved );
		}

		$response = $this->save( $saved, array( Pattern_Builder_Save_To_Theme::WITNESSES => array( $slug => $content ) ) );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame( $original, $this->file( 'patterns/header-hero.php' ) );
		$this->assertCount( 2, $this->patterns() );
		$made = current( array_diff( $this->patterns(), array( 'header-hero.php' ) ) );
		$this->assertSame( 'template-media-header-header-hero.php', $made );
		$this->assertStringContainsString( "get_theme_file_uri( 'assets/images/hero.jpg' )", $this->file( 'patterns/' . $made ) );
		$this->assertStringContainsString( 'Welcome to the header only', $this->file( 'patterns/' . $made ) );
		$this->assertStringNotContainsString( 'wp-content', $this->file( 'patterns/' . $made ) );
		$this->assertSame( '<!-- wp:pattern {"slug":"' . get_stylesheet() . '/template-media-header-header-hero"} /-->' . "\n", $this->file( 'parts/header.html' ) );

		// Saved again as the editor would send it back, nothing more is made.
		$slug  = $this->register_file( $made );
		$again = $this->save( WP_Block_Patterns_Registry::get_instance()->get_registered( $slug )['content'] );
		$this->assertSame( '', $this->said( $again ) );
		$this->assertCount( 2, $this->patterns() );
		$this->assertSame( '<!-- wp:pattern {"slug":"' . $slug . '"} /-->' . "\n", $this->file( 'parts/header.html' ) );
	}

	/**
	 * The picture itself is changed in the copy: nothing of the pattern's is shown any more,
	 * and the copy is still known by where the picture sits in it.
	 *
	 * @dataProvider marks
	 *
	 * @param bool $marked Whether the editor marked the block.
	 */
	public function test_a_copy_whose_picture_was_changed_still_moves_whole( $marked ) {
		list( $slug, $content ) = $this->hero_pattern();
		$other                  = wp_get_attachment_url( $this->upload( 'test-image.png' ) );
		$saved                  = str_replace( get_theme_file_uri( 'assets/images/hero.jpg' ), $other, $content );
		if ( $marked ) {
			$saved = str_replace( '<!-- wp:group -->', '<!-- wp:group {"metadata":{"patternName":"' . $slug . '","name":"Header hero"}} -->', $saved );
		}

		$response = $this->save( $saved, array( Pattern_Builder_Save_To_Theme::WITNESSES => array( $slug => $content ) ) );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame( array( 'header-hero.php', 'template-media-header-header-hero.php' ), $this->patterns() );
		$made = $this->file( 'patterns/template-media-header-header-hero.php' );
		$this->assertStringContainsString( 'Welcome', $made );
		$this->assertStringContainsString( "get_theme_file_uri( 'assets/images/" . basename( $other ), $made );
		$this->assertSame( '<!-- wp:pattern {"slug":"' . get_stylesheet() . '/template-media-header-header-hero"} /-->' . "\n", $this->file( 'parts/header.html' ) );
	}

	/**
	 * A pattern of several blocks, which no WordPress marks. Edited, the block of it that
	 * holds the picture moves by itself and whole; the rest is written as blocks.
	 */
	public function test_the_block_of_a_several_block_pattern_that_holds_a_picture_moves_whole() {
		mkdir( $this->theme_dir . '/assets/images', 0777, true );
		copy( DIR_TESTDATA . '/images/canola.jpg', $this->theme_dir . '/assets/images/hero.jpg' );
		$url     = get_theme_file_uri( 'assets/images/hero.jpg' );
		$first   = "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Welcome</h2>\n<!-- /wp:heading -->";
		$second  = "<!-- wp:group -->\n<div class=\"wp-block-group\"><!-- wp:paragraph -->\n<p>Beside the picture</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:image -->\n<figure class=\"wp-block-image\"><img src=\"$url\" alt=\"\"/></figure>\n<!-- /wp:image --></div>\n<!-- /wp:group -->";
		$content = $first . "\n\n" . $second;
		$slug    = $this->hidden_pattern( 'two-blocks', 'Two blocks', $content, str_replace( $url, "<?php echo esc_url( get_theme_file_uri( 'assets/images/hero.jpg' ) ); ?>", $content ) );
		$file    = '<!-- wp:pattern {"slug":"' . $slug . '"} /-->' . "\n";
		$own     = $this->file( 'patterns/two-blocks.php' );

		// Untouched, it is one reference.
		file_put_contents( $this->theme_dir . '/parts/header.html', $file );
		$this->save( $content );
		$this->assertSame( $file, $this->file( 'parts/header.html' ) );
		$this->assertSame( array( 'two-blocks.php' ), $this->patterns() );

		// The heading is changed.
		$response = $this->save( str_replace( 'Welcome', 'Welcome, changed', $content ), array( Pattern_Builder_Save_To_Theme::WITNESSES => array( $slug => $content ) ) );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame( $own, $this->file( 'patterns/two-blocks.php' ) );
		$this->assertSame( array( 'template-media-header-two-blocks.php', 'two-blocks.php' ), $this->patterns() );
		$made = $this->file( 'patterns/template-media-header-two-blocks.php' );
		$this->assertStringContainsString( 'Beside the picture', $made );
		$this->assertStringContainsString( "get_theme_file_uri( 'assets/images/hero.jpg' )", $made );
		$this->assertStringNotContainsString( 'Welcome', $made );
		$this->assertSame(
			str_replace( 'Welcome', 'Welcome, changed', $first ) . "\n\n" . '<!-- wp:pattern {"slug":"' . get_stylesheet() . '/template-media-header-two-blocks"} /-->' . "\n",
			$this->file( 'parts/header.html' )
		);
	}

	/**
	 * A pattern that is a group around a picture, placed in a header group with a title and
	 * a tagline beside it.
	 *
	 * @return string The pattern's slug.
	 */
	private function header_around_a_hero() {
		mkdir( $this->theme_dir . '/assets/images', 0777, true );
		copy( DIR_TESTDATA . '/images/canola.jpg', $this->theme_dir . '/assets/images/hero.jpg' );
		$url     = get_theme_file_uri( 'assets/images/hero.jpg' );
		$content = "<!-- wp:group -->\n<div class=\"wp-block-group\"><!-- wp:image -->\n<figure class=\"wp-block-image\"><img src=\"$url\" alt=\"\"/></figure>\n<!-- /wp:image --></div>\n<!-- /wp:group -->";
		$slug    = $this->hidden_pattern( 'hero', 'Hero', $content, str_replace( $url, "<?php echo esc_url( get_theme_file_uri( 'assets/images/hero.jpg' ) ); ?>", $content ) );
		file_put_contents( $this->theme_dir . '/parts/header.html', "<!-- wp:group {\"tagName\":\"header\"} -->\n<header class=\"wp-block-group\"><!-- wp:site-title /-->\n\n<!-- wp:paragraph -->\n<p>Tagline stays</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:pattern {\"slug\":\"$slug\"} /--></header>\n<!-- /wp:group -->\n" );

		return $slug;
	}

	/**
	 * On WordPress 6.8 nothing marks a copy. Here the copy's picture was changed and another
	 * picture placed in the header group beside it: the copy is the inner group, and the
	 * header group around it stays in the part, each picture a pattern of its own.
	 */
	public function test_a_group_around_a_copy_is_not_taken_for_the_copy() {
		$slug  = $this->header_around_a_hero();
		$logo  = $this->upload();
		$other = $this->upload( 'test-image.png' );
		$saved = "<!-- wp:group {\"tagName\":\"header\"} -->\n<header class=\"wp-block-group\"><!-- wp:site-title /-->\n\n<!-- wp:paragraph -->\n<p>Tagline stays</p>\n<!-- /wp:paragraph -->\n\n" . $this->image( $logo ) . "\n\n<!-- wp:group -->\n<div class=\"wp-block-group\">" . $this->image( $other ) . "</div>\n<!-- /wp:group --></header>\n<!-- /wp:group -->";

		$response = $this->save( $saved );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame(
			"<!-- wp:group {\"tagName\":\"header\"} -->\n<header class=\"wp-block-group\"><!-- wp:site-title /-->\n\n<!-- wp:paragraph -->\n<p>Tagline stays</p>\n<!-- /wp:paragraph -->\n\n" . '<!-- wp:pattern {"slug":"' . get_stylesheet() . '/template-media-header-image"} /-->' . "\n\n" . '<!-- wp:pattern {"slug":"' . get_stylesheet() . '/template-media-header-hero"} /-->' . "</header>\n<!-- /wp:group -->\n",
			$this->file( 'parts/header.html' )
		);
		$copy = $this->file( 'patterns/template-media-header-hero.php' );
		$this->assertStringContainsString( basename( wp_get_attachment_url( $other ) ), $copy );
		$this->assertStringNotContainsString( 'Tagline', $copy );
		$this->assertStringNotContainsString( 'site-title', $copy );
		// One message for each thing that happened, and none that says otherwise.
		$said = $this->said( $response );
		$this->assertSame( 1, substr_count( $said, 'The blocks placed from the pattern ' . $slug . ' are not that pattern' ) );
		$this->assertStringNotContainsString( 'no longer references', $said );
		$this->assertSame( 1, substr_count( $said, 'moved into the theme as the pattern “Header image”' ) );
	}

	/**
	 * The copy was taken out and a picture placed in the header group instead. The header
	 * group was in the file, and holds what the pattern never held: it stays in the part,
	 * and the picture alone becomes a pattern.
	 */
	public function test_a_picture_placed_where_a_pattern_was_removed_does_not_take_its_group_along() {
		$slug  = $this->header_around_a_hero();
		$saved = "<!-- wp:group {\"tagName\":\"header\"} -->\n<header class=\"wp-block-group\"><!-- wp:site-title /-->\n\n<!-- wp:paragraph -->\n<p>Tagline stays</p>\n<!-- /wp:paragraph -->\n\n" . $this->image( $this->upload() ) . "</header>\n<!-- /wp:group -->";

		$response = $this->save( $saved );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertStringContainsString( 'Tagline stays', $this->file( 'parts/header.html' ) );
		$this->assertStringContainsString( '<!-- wp:pattern {"slug":"' . get_stylesheet() . '/template-media-header-image"} /-->', $this->file( 'parts/header.html' ) );
		$this->assertSame( array( 'hero.php', 'template-media-header-image.php' ), $this->patterns() );
		$said = $this->said( $response );
		$this->assertStringContainsString( 'The file no longer references ' . $slug, $said );
		$this->assertStringNotContainsString( 'placed from the pattern', $said );
	}

	/**
	 * The header group held nothing but the pattern, so by its shape alone it could be the
	 * pattern's group. It is the block the file had around the reference, and stays so.
	 */
	public function test_the_block_the_file_had_around_a_removed_pattern_stays_in_the_part() {
		$slug = $this->header_around_a_hero();
		file_put_contents( $this->theme_dir . '/parts/header.html', "<!-- wp:group {\"tagName\":\"header\"} -->\n<header class=\"wp-block-group\"><!-- wp:pattern {\"slug\":\"$slug\"} /--></header>\n<!-- /wp:group -->\n" );

		$response = $this->save( "<!-- wp:group {\"tagName\":\"header\"} -->\n<header class=\"wp-block-group\">" . $this->image( $this->upload() ) . "</header>\n<!-- /wp:group -->" );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame(
			"<!-- wp:group {\"tagName\":\"header\"} -->\n<header class=\"wp-block-group\">" . '<!-- wp:pattern {"slug":"' . get_stylesheet() . '/template-media-header-image"} /-->' . "</header>\n<!-- /wp:group -->\n",
			$this->file( 'parts/header.html' )
		);
		$this->assertSame( array( 'hero.php', 'template-media-header-image.php' ), $this->patterns() );
	}

	/**
	 * The same with the header group's settings changed as well: a background colour given
	 * to it. It sits where the file had the block around the reference, so it is that block
	 * whatever its settings, and never the copy.
	 */
	public function test_the_block_the_file_had_around_a_removed_pattern_stays_though_its_settings_changed() {
		$slug = $this->header_around_a_hero();
		file_put_contents( $this->theme_dir . '/parts/header.html', "<!-- wp:group {\"tagName\":\"header\"} -->\n<header class=\"wp-block-group\"><!-- wp:pattern {\"slug\":\"$slug\"} /--></header>\n<!-- /wp:group -->\n" );

		$response = $this->save( "<!-- wp:group {\"tagName\":\"header\",\"backgroundColor\":\"black\"} -->\n<header class=\"wp-block-group has-black-background-color has-background\">" . $this->image( $this->upload() ) . "</header>\n<!-- /wp:group -->" );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame(
			"<!-- wp:group {\"tagName\":\"header\",\"backgroundColor\":\"black\"} -->\n<header class=\"wp-block-group has-black-background-color has-background\">" . '<!-- wp:pattern {"slug":"' . get_stylesheet() . '/template-media-header-image"} /-->' . "</header>\n<!-- /wp:group -->\n",
			$this->file( 'parts/header.html' )
		);
		$this->assertSame( array( 'hero.php', 'template-media-header-image.php' ), $this->patterns() );
		$this->assertStringContainsString( 'The file no longer references ' . $slug, $this->said( $response ) );
	}

	/**
	 * A copy that gained a block, and whose picture was changed: it is at the reference's
	 * place and is the pattern's own block there, so it moves whole, marked by the editor
	 * or not.
	 *
	 * @dataProvider marks
	 *
	 * @param bool $marked Whether the editor marked the block.
	 */
	public function test_a_copy_that_gained_a_block_moves_whole( $marked ) {
		list( $slug, $content ) = $this->hero_pattern();
		file_put_contents( $this->theme_dir . '/parts/header.html', "<!-- wp:site-title /-->\n\n<!-- wp:pattern {\"slug\":\"$slug\"} /-->\n" );
		$image  = $this->upload();
		$edited = "<!-- wp:group -->\n<div class=\"wp-block-group\"><!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Welcome</h2>\n<!-- /wp:heading -->\n\n<!-- wp:paragraph -->\n<p>Added line</p>\n<!-- /wp:paragraph -->\n\n" . $this->image( $image ) . "</div>\n<!-- /wp:group -->";
		if ( $marked ) {
			$edited = $this->marked( $edited, $slug, 'Header hero' );
		}

		$response = $this->save( "<!-- wp:site-title /-->\n\n" . $edited, array( Pattern_Builder_Save_To_Theme::WITNESSES => array( $slug => $content ) ) );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame( "<!-- wp:site-title /-->\n\n" . '<!-- wp:pattern {"slug":"' . get_stylesheet() . '/template-media-header-header-hero"} /-->' . "\n", $this->file( 'parts/header.html' ) );
		$this->assertSame( array( 'header-hero.php', 'template-media-header-header-hero.php' ), $this->patterns() );
		$made = $this->file( 'patterns/template-media-header-header-hero.php' );
		$this->assertStringContainsString( 'Welcome', $made );
		$this->assertStringContainsString( 'Added line', $made );
		$this->assertStringContainsString( basename( wp_get_attachment_url( $image ) ), $made );
		$this->assertStringContainsString( $slug . ' itself was not changed', $this->said( $response ) );
		$this->assertStringNotContainsString( 'no longer references', $this->said( $response ) );
	}

	/**
	 * One pattern placed twice, inside a group and at the top. The copy in the group is
	 * untouched; the one at the top had its picture changed. That one sits where the file
	 * had the second reference, though it has the shape and the depth of the group around
	 * the first: it is the copy, and moves whole. The file still references the pattern, so
	 * nothing says it no longer does.
	 */
	public function test_a_copy_at_the_place_of_the_second_reference_moves_whole() {
		$slug    = $this->header_around_a_hero();
		$content = WP_Block_Patterns_Registry::get_instance()->get_registered( $slug )['content'];
		file_put_contents( $this->theme_dir . '/parts/header.html', "<!-- wp:group -->\n<div class=\"wp-block-group\"><!-- wp:paragraph -->\n<p>Intro</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:pattern {\"slug\":\"$slug\"} /--></div>\n<!-- /wp:group -->\n\n<!-- wp:pattern {\"slug\":\"$slug\"} /-->\n" );
		$image = $this->upload();
		$saved = "<!-- wp:group -->\n<div class=\"wp-block-group\"><!-- wp:paragraph -->\n<p>Intro</p>\n<!-- /wp:paragraph -->\n\n" . $content . "</div>\n<!-- /wp:group -->\n\n<!-- wp:group -->\n<div class=\"wp-block-group\">" . $this->image( $image ) . "</div>\n<!-- /wp:group -->";

		$response = $this->save( $saved );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame(
			"<!-- wp:group -->\n<div class=\"wp-block-group\"><!-- wp:paragraph -->\n<p>Intro</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:pattern {\"slug\":\"$slug\"} /--></div>\n<!-- /wp:group -->\n\n" . '<!-- wp:pattern {"slug":"' . get_stylesheet() . '/template-media-header-hero"} /-->' . "\n",
			$this->file( 'parts/header.html' )
		);
		$this->assertStringContainsString( basename( wp_get_attachment_url( $image ) ), $this->file( 'patterns/template-media-header-hero.php' ) );
		$said = $this->said( $response );
		$this->assertStringNotContainsString( 'no longer references', $said );
		$this->assertSame( 1, substr_count( $said, 'The blocks placed from the pattern ' . $slug . ' are not that pattern' ) );
	}

	/**
	 * One pattern placed twice and edited in one place: that copy is blocks, and the file
	 * still references the pattern, so nothing says it no longer does.
	 */
	public function test_a_pattern_placed_twice_and_edited_once_is_not_said_to_be_gone() {
		$content = "<!-- wp:paragraph -->\n<p>Twice</p>\n<!-- /wp:paragraph -->";
		$this->register_pattern( 'pb-test/twice', $content, array( 'title' => 'Twice' ) );
		file_put_contents( $this->theme_dir . '/parts/header.html', '<!-- wp:pattern {"slug":"pb-test/twice"} /-->' . "\n\n" . '<!-- wp:pattern {"slug":"pb-test/twice"} /-->' . "\n" );

		$response = $this->save( $content . "\n\n" . str_replace( 'Twice', 'Twice, changed', $content ) );

		$this->assertSame( '<!-- wp:pattern {"slug":"pb-test/twice"} /-->' . "\n\n" . str_replace( 'Twice', 'Twice, changed', $content ) . "\n", $this->file( 'parts/header.html' ) );
		$this->assertStringNotContainsString( 'no longer references', $this->said( $response ) );
	}

	/**
	 * A pattern of several blocks and no picture, edited: blocks, and the reference said gone.
	 */
	public function test_a_several_block_pattern_edited_is_written_as_blocks() {
		$content = "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">One</h2>\n<!-- /wp:heading -->\n\n<!-- wp:paragraph -->\n<p>Two</p>\n<!-- /wp:paragraph -->";
		$this->register_pattern( 'pb-test/several', $content, array( 'title' => 'Several' ) );
		$file = '<!-- wp:pattern {"slug":"pb-test/several"} /-->' . "\n\n<!-- wp:site-title /-->\n";

		file_put_contents( $this->theme_dir . '/parts/header.html', $file );
		$this->assertSame( '', $this->said( $this->save( $content . "\n\n<!-- wp:site-title /-->" ) ) );
		$this->assertSame( $file, $this->file( 'parts/header.html' ) );

		$edited   = str_replace( 'Two', 'Two, changed', $content ) . "\n\n<!-- wp:site-title /-->";
		$response = $this->save( $edited );

		$this->assertSame( $edited . "\n", $this->file( 'parts/header.html' ) );
		$this->assertStringContainsString( 'The file no longer references pb-test/several', $this->said( $response ) );
		$this->assertSame( array(), $this->patterns() );
	}

	/**
	 * The same blocks unchanged are the pattern, with the witness or without.
	 */
	public function test_an_untouched_pattern_with_media_keeps_its_reference() {
		list( $slug, $content ) = $this->hero_pattern();
		$before                 = $this->snapshot();

		$response = $this->save( $content . "\n\n<!-- wp:site-title /-->" );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame( '<!-- wp:pattern {"slug":"' . $slug . '"} /-->' . "\n\n<!-- wp:site-title /-->\n", $this->file( 'parts/header.html' ) );
		$this->assertSame( array( 'header-hero.php' ), $this->patterns() );
		$this->assertSame( array_diff_key( $before, array( '/parts/header.html' => 1 ) ), array_diff_key( $this->snapshot(), array( '/parts/header.html' => 1 ) ) );
	}

	/**
	 * A witness makes blocks equal to a pattern the file placed. It is never written, and
	 * never makes a reference of blocks the file did not place.
	 */
	public function test_a_witness_restores_only_what_the_file_referenced() {
		$this->register_pattern( 'pb-test/placed', '<!-- wp:paragraph {"align":"center","fontSize":"large"} -->' . "\n" . '<p class="has-text-align-center has-large-font-size">A</p>' . "\n" . '<!-- /wp:paragraph -->' );
		$this->register_pattern( 'pb-test/elsewhere', "<!-- wp:paragraph -->\n<p>Elsewhere</p>\n<!-- /wp:paragraph -->" );
		file_put_contents( $this->theme_dir . '/parts/header.html', '<!-- wp:pattern {"slug":"pb-test/placed"} /-->' . "\n" );
		// What an editor might make of the pattern on load, which no rule here knows.
		$rewritten = '<!-- wp:paragraph {"fontSize":"large","style":{"typography":{"textAlign":"center","writingMode":"horizontal-tb"}}} -->' . "\n" . '<p class="has-text-align-center has-large-font-size">A</p>' . "\n" . '<!-- /wp:paragraph -->';
		$evil      = "<!-- wp:paragraph -->\n<p>Something else entirely</p>\n<!-- /wp:paragraph -->";

		$this->save( $rewritten );
		$this->assertStringNotContainsString( 'wp:pattern', $this->file( 'parts/header.html' ) );

		file_put_contents( $this->theme_dir . '/parts/header.html', '<!-- wp:pattern {"slug":"pb-test/placed"} /-->' . "\n" );
		$this->save(
			$rewritten . "\n\n" . $evil,
			array(
				Pattern_Builder_Save_To_Theme::WITNESSES => array(
					'pb-test/placed'    => $rewritten,
					'pb-test/elsewhere' => $evil,
					'pb-test/unknown'   => $evil,
				),
			)
		);

		$this->assertSame( '<!-- wp:pattern {"slug":"pb-test/placed"} /-->' . "\n\n" . $evil . "\n", $this->file( 'parts/header.html' ) );
		$this->assertStringNotContainsString( 'writingMode', (string) WP_Block_Patterns_Registry::get_instance()->get_registered( 'pb-test/placed' )['content'] );
	}

	/**
	 * Where the editor sent no witness for a pattern, its file is what blocks are compared
	 * with.
	 */
	public function test_a_pattern_with_no_witness_is_compared_with_its_file() {
		$this->register_pattern( 'pb-test/placed', "<!-- wp:paragraph -->\n<p>A</p>\n<!-- /wp:paragraph -->" );
		$this->register_pattern( 'pb-test/other', "<!-- wp:paragraph -->\n<p>B</p>\n<!-- /wp:paragraph -->" );
		file_put_contents( $this->theme_dir . '/parts/header.html', '<!-- wp:pattern {"slug":"pb-test/placed"} /-->' . "\n\n" . '<!-- wp:pattern {"slug":"pb-test/other"} /-->' . "\n" );

		$this->save(
			"<!-- wp:paragraph -->\n<p>A</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>B</p>\n<!-- /wp:paragraph -->",
			array( Pattern_Builder_Save_To_Theme::WITNESSES => array( 'pb-test/other' => "<!-- wp:paragraph -->\n<p>B</p>\n<!-- /wp:paragraph -->" ) )
		);

		$this->assertSame( '<!-- wp:pattern {"slug":"pb-test/placed"} /-->' . "\n\n" . '<!-- wp:pattern {"slug":"pb-test/other"} /-->' . "\n", $this->file( 'parts/header.html' ) );
	}

	/**
	 * However a file of the media library is addressed, it moves into the theme.
	 *
	 * @return array[]
	 */
	public function addresses_that_move() {
		return array(
			'in full'                => array( '%url%' ),
			'under the other scheme' => array( 'https:%rest%' ),
			'without a scheme'       => array( '%rest%' ),
			'from the root'          => array( '%path%' ),
		);
	}

	/**
	 * @dataProvider addresses_that_move
	 *
	 * @param string $form How the file is addressed.
	 */
	public function test_media_is_moved_however_it_is_addressed( $form ) {
		$url     = wp_get_attachment_url( $this->upload() );
		$path    = wp_parse_url( $url, PHP_URL_PATH );
		$address = str_replace( array( '%url%', '%rest%', '%path%' ), array( $url, substr( $url, strlen( 'http:' ) ), $path ), $form );

		$response = $this->save( '<!-- wp:image -->' . "\n" . '<figure class="wp-block-image"><img src="' . $address . '" alt=""/></figure>' . "\n" . '<!-- /wp:image -->' );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$pattern = $this->file( 'patterns/template-media-header-image.php' );
		$this->assertStringContainsString( "get_theme_file_uri( 'assets/images/" . basename( $url ), $pattern );
		$this->assertStringNotContainsString( $path, $pattern );
		$this->assertStringNotContainsString( 'uploads', $pattern );
		$this->assertFileExists( $this->theme_dir . '/assets/images/' . basename( $url ) );
	}

	/**
	 * What the pattern write does not move is refused, and nothing is left behind.
	 *
	 * @return array[]
	 */
	public function addresses_that_cannot_move() {
		$image = '<!-- wp:image -->' . "\n" . '<figure class="wp-block-image"><img src="%s" alt=""/></figure>' . "\n" . '<!-- /wp:image -->';

		return array(
			'a file that is missing'  => array( sprintf( $image, '%missing%' ), 'core/image' ),
			'missing, from the root'  => array( sprintf( $image, '%missingpath%' ), 'core/image' ),
		);
	}

	/**
	 * A file of WordPress's own folders, or of a plugin's, is in neither the media library
	 * nor a theme, and no theme can carry it.
	 */
	public function test_a_file_of_the_site_in_neither_the_media_library_nor_a_theme_refuses_the_save() {
		foreach ( array( includes_url( 'images/w-logo-blue.png' ), plugins_url( 'some-plugin/assets/logo.png' ), admin_url( 'images/wordpress-logo.png' ) ) as $url ) {
			$before = $this->snapshot();

			$response = $this->save( '<!-- wp:image -->' . "\n" . '<figure class="wp-block-image"><img src="' . $url . '" alt=""/></figure>' . "\n" . '<!-- /wp:image -->' );

			$this->assertSame( 400, $response->get_status(), $url . ': ' . $this->said( $response ) );
			$this->assertStringContainsString( 'A core/image block points at a file on this site, ' . $url . ', which is in neither the media library nor the theme', $this->said( $response ) );
			$this->assertSame( $before, $this->snapshot(), $url );
		}
	}

	/**
	 * @dataProvider addresses_that_cannot_move
	 *
	 * @param string $content The markup, with the file's address to be filled in.
	 * @param string $block   The block the refusal names.
	 */
	public function test_media_that_cannot_be_moved_refuses_the_save_and_leaves_nothing( $content, $block ) {
		$url     = wp_get_attachment_url( $this->upload() );
		$path    = wp_parse_url( $url, PHP_URL_PATH );
		$content = str_replace( array( '%url%', '%path%', '%missingpath%', '%missing%' ), array( $url, $path, dirname( $path ) . '/missing.jpg', dirname( $url ) . '/missing.jpg' ), $content );
		$before  = $this->snapshot();

		$response = $this->save( $content );

		$this->assertSame( 400, $response->get_status(), $this->said( $response ) );
		$this->assertSame( 'pattern_builder_site_data', $response->get_data()['code'] );
		$this->assertStringContainsString( 'A ' . $block . ' block shows ' . dirname( $url ) . '/missing.jpg, and there is no such file on this site’s disk to move into the theme', $this->said( $response ) );
		$this->assertSame( 1, substr_count( $this->said( $response ), 'missing.jpg' ) );
		$this->assertSame( $before, $this->snapshot() );
	}

	/**
	 * A picture a block's own HTML names in a style, with or without an attribute that
	 * names it too, moves like one a `src` names.
	 */
	public function test_a_picture_named_by_a_style_moves_into_the_theme() {
		$url   = wp_get_attachment_url( $this->upload() );
		$name  = basename( $url );
		$cover = '<!-- wp:cover {"url":"' . $url . '","hasParallax":true,"dimRatio":50} -->' . "\n"
			. '<div class="wp-block-cover has-parallax"><div class="wp-block-cover__image-background has-parallax" style="background-position:50% 50%;background-image:url(' . $url . ')"></div><span aria-hidden="true" class="wp-block-cover__background has-background-dim"></span><div class="wp-block-cover__inner-container"><!-- wp:paragraph -->' . "\n<p>Over it</p>\n" . '<!-- /wp:paragraph --></div></div>' . "\n" . '<!-- /wp:cover -->';

		$response = $this->save( $cover . "\n\n" . '<!-- wp:html --><div style="background-image:url(&quot;' . $url . '&quot;)">x</div><!-- /wp:html -->' );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame( array( 'template-media-header-cover.php', 'template-media-header-media.php' ), $this->patterns() );
		$call = "<?php echo esc_url( get_theme_file_uri( 'assets/images/$name' ) ); ?>";
		$this->assertStringContainsString( 'background-image:url(' . $call . ')', $this->file( 'patterns/template-media-header-cover.php' ) );
		$this->assertStringContainsString( '"url":"' . $call . '"', $this->file( 'patterns/template-media-header-cover.php' ) );
		$this->assertStringContainsString( 'background-image:url(' . $call . ')', $this->file( 'patterns/template-media-header-media.php' ) );
		foreach ( $this->snapshot() as $path => $ignored ) {
			if ( preg_match( '/\.(php|html|json)$/', $path ) ) {
				$this->assertStringNotContainsString( 'uploads', $this->file( $path ), $path );
				$this->assertStringNotContainsString( 'example.org', $this->file( $path ), $path );
			}
		}
		$this->assertCount( 1, glob( $this->theme_dir . '/assets/images/*' ) );

		// Saved again in Pattern Builder, the pattern's file still names the theme's own.
		$slug    = $this->register_file( 'template-media-header-cover.php' );
		$store   = new \TwentyBellows\PatternBuilder\Pattern_File_Store();
		$pattern = $store->find_theme_pattern( $slug );
		$this->assertStringContainsString( 'background-image:url(' . get_theme_file_uri( 'assets/images/' . $name ) . ')', $pattern->content );
		$store->update_theme_pattern( $pattern );
		$this->assertStringContainsString( 'background-image:url(' . $call . ')', $this->file( 'patterns/template-media-header-cover.php' ) );
		$this->assertStringNotContainsString( 'example.org', $this->file( 'patterns/template-media-header-cover.php' ) );
	}

	/**
	 * The other sizes of a picture, listed from this site, are not the theme's to list.
	 */
	public function test_sizes_listed_from_this_site_are_left_out() {
		$url  = wp_get_attachment_url( $this->upload() );
		$path = wp_parse_url( $url, PHP_URL_PATH );

		// With the picture itself from this site: it moves, and the list goes.
		$response = $this->save( '<!-- wp:html --><img src="' . $url . '" srcset="' . $url . ' 1x, ' . $path . ' 2x" sizes="100vw" alt=""/><!-- /wp:html -->' );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$pattern = $this->file( 'patterns/template-media-header-media.php' );
		$this->assertStringContainsString( 'get_theme_file_uri(', $pattern );
		$this->assertStringNotContainsString( 'srcset', $pattern );
		$this->assertStringNotContainsString( 'sizes', $pattern );
		$this->assertStringNotContainsString( 'uploads', $pattern );

		// With the picture from elsewhere: the block stays, without this site's sizes.
		$response = $this->save( '<!-- wp:html --><img src="https://cdn.example.com/a.jpg" srcset="https://cdn.example.com/a-2x.jpg 2x, ' . $url . ' 3x" alt=""/><!-- /wp:html -->' );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame( '<!-- wp:html --><img src="https://cdn.example.com/a.jpg" srcset="https://cdn.example.com/a-2x.jpg 2x" alt=""/><!-- /wp:html -->' . "\n", $this->file( 'parts/header.html' ) );
		$this->assertStringContainsString( 'other sizes of a picture', $this->said( $response ) );
	}

	/**
	 * A video's poster, a Media & Text block's picture, and a picture asked for with a
	 * query after its name.
	 */
	public function test_a_poster_a_media_and_text_picture_and_a_picture_with_a_query_move() {
		$id    = $this->upload();
		$url   = wp_get_attachment_url( $id );
		$name  = basename( $url );
		$video = '<!-- wp:video -->' . "\n" . '<figure class="wp-block-video"><video controls poster="' . $url . '" src="https://cdn.example.com/clip.mp4"></video></figure>' . "\n" . '<!-- /wp:video -->';
		$media = '<!-- wp:media-text {"mediaId":' . $id . ',"mediaLink":"' . get_attachment_link( $id ) . '","mediaType":"image"} -->' . "\n" . '<div class="wp-block-media-text is-stacked-on-mobile"><figure class="wp-block-media-text__media"><img src="' . $url . '" alt="" class="wp-image-' . $id . ' size-full"/></figure><div class="wp-block-media-text__content"><!-- wp:paragraph -->' . "\n<p>Beside it</p>\n" . '<!-- /wp:paragraph --></div></div>' . "\n" . '<!-- /wp:media-text -->';
		$image = '<!-- wp:image -->' . "\n" . '<figure class="wp-block-image"><img src="' . $url . '?v=2" alt=""/></figure>' . "\n" . '<!-- /wp:image -->';

		$response = $this->save( $video . "\n\n" . $media . "\n\n" . $image );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame( array( 'template-media-header-image.php', 'template-media-header-media.php', 'template-media-header-video.php' ), $this->patterns() );
		foreach ( $this->patterns() as $pattern ) {
			$content = $this->file( 'patterns/' . $pattern );
			$this->assertStringContainsString( "get_theme_file_uri( 'assets/images/$name' )", $content, $pattern );
			$this->assertStringNotContainsString( 'uploads', $content, $pattern );
			$this->assertStringNotContainsString( 'example.org', $content, $pattern );
			$this->assertStringNotContainsString( 'wp-image-', $content, $pattern );
			$this->assertStringNotContainsString( '"mediaId"', $content, $pattern );
		}
		$this->assertStringNotContainsString( 'example.org', $this->file( 'parts/header.html' ) );
		$this->assertCount( 1, glob( $this->theme_dir . '/assets/images/*' ) );
	}

	/**
	 * Every place WordPress writes an attachment's class beside its ID: an Image, a Cover
	 * as an image, a fixed and a repeated Cover, whose picture is a background on a div,
	 * Media & Text, and the images of a Gallery. The ID goes, so the class goes with it, or
	 * the block would not be valid when the template is opened again.
	 */
	public function test_the_attachment_s_class_goes_wherever_wordpress_writes_it() {
		$id    = $this->upload();
		$url   = wp_get_attachment_url( $id );
		$cover = static function ( $attribute, $class ) use ( $id, $url ) {
			return '<!-- wp:cover {"url":"' . $url . '","id":' . $id . ',"' . $attribute . '":true,"dimRatio":50,"alt":"Canola"} -->' . "\n"
				. '<div class="wp-block-cover ' . $class . '"><div role="img" aria-label="Canola" class="wp-block-cover__image-background wp-image-' . $id . ' ' . $class . '" style="background-position:50% 50%;background-image:url(' . $url . ')"></div><span aria-hidden="true" class="wp-block-cover__background has-background-dim"></span><div class="wp-block-cover__inner-container"><!-- wp:paragraph -->' . "\n<p>On it</p>\n" . '<!-- /wp:paragraph --></div></div>' . "\n" . '<!-- /wp:cover -->';
		};
		$blocks = array(
			$this->image( $id ),
			'<!-- wp:cover {"url":"' . $url . '","id":' . $id . ',"dimRatio":50,"sizeSlug":"full"} -->' . "\n" . '<div class="wp-block-cover"><img class="wp-block-cover__image-background wp-image-' . $id . ' size-full" alt="" src="' . $url . '" data-object-fit="cover"/><span aria-hidden="true" class="wp-block-cover__background has-background-dim"></span><div class="wp-block-cover__inner-container"><!-- wp:paragraph -->' . "\n<p>On it</p>\n" . '<!-- /wp:paragraph --></div></div>' . "\n" . '<!-- /wp:cover -->',
			$cover( 'hasParallax', 'has-parallax' ),
			$cover( 'isRepeated', 'is-repeated' ),
			'<!-- wp:media-text {"mediaId":' . $id . ',"mediaType":"image"} -->' . "\n" . '<div class="wp-block-media-text is-stacked-on-mobile"><figure class="wp-block-media-text__media"><img src="' . $url . '" alt="" class="wp-image-' . $id . ' size-full"/></figure><div class="wp-block-media-text__content"><!-- wp:paragraph -->' . "\n<p>Beside it</p>\n" . '<!-- /wp:paragraph --></div></div>' . "\n" . '<!-- /wp:media-text -->',
			'<!-- wp:gallery {"linkTo":"none"} -->' . "\n" . '<figure class="wp-block-gallery has-nested-images columns-default is-cropped">' . $this->image( $id ) . '</figure>' . "\n" . '<!-- /wp:gallery -->',
		);

		$response = $this->save( implode( "\n\n", $blocks ) );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertCount( count( $blocks ), $this->patterns() );
		foreach ( $this->patterns() as $pattern ) {
			$content = $this->file( 'patterns/' . $pattern );
			$this->assertStringContainsString( 'get_theme_file_uri(', $content, $pattern );
			$this->assertStringNotContainsString( 'wp-image-', $content, $pattern );
			$this->assertDoesNotMatchRegularExpression( '/"(id|mediaId)":/', $content, $pattern );
		}
		$fixed = $this->file( 'patterns/template-media-header-cover-2.php' );
		$this->assertStringContainsString( '<div role="img" aria-label="Canola" class="wp-block-cover__image-background has-parallax" style=', $fixed );
		$this->assertStringContainsString( '"hasParallax":true', $fixed );
	}

	/**
	 * A cover holds a picture in itself and may hold more inside: all of it goes into the
	 * one pattern, addressed in full first.
	 */
	public function test_media_inside_a_block_that_holds_media_moves_with_it() {
		$first  = wp_get_attachment_url( $this->upload() );
		$second = wp_parse_url( wp_get_attachment_url( $this->upload( 'test-image.png' ) ), PHP_URL_PATH );
		$cover  = '<!-- wp:cover {"url":"' . $first . '","dimRatio":50} -->' . "\n"
			. '<div class="wp-block-cover"><img class="wp-block-cover__image-background" alt="" src="' . $first . '" data-object-fit="cover"/><span aria-hidden="true" class="wp-block-cover__background has-background-dim"></span><div class="wp-block-cover__inner-container"><!-- wp:image -->' . "\n"
			. '<figure class="wp-block-image"><img src="' . $second . '" alt=""/></figure>' . "\n"
			. '<!-- /wp:image --></div></div>' . "\n" . '<!-- /wp:cover -->';

		$response = $this->save( $cover );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame( array( 'template-media-header-cover.php' ), $this->patterns() );
		$pattern = $this->file( 'patterns/template-media-header-cover.php' );
		$this->assertStringNotContainsString( 'uploads', $pattern );
		$this->assertSame( 3, substr_count( $pattern, 'get_theme_file_uri(' ) );
	}

	/**
	 * A group's background picture is in an attribute and nowhere in its HTML.
	 */
	public function test_a_background_image_moves_with_its_block() {
		$id    = $this->upload();
		$group = '<!-- wp:group {"style":{"background":{"backgroundImage":{"url":"' . wp_get_attachment_url( $id ) . '","id":' . $id . ',"source":"file","title":"canola"}}}} -->' . "\n" . '<div class="wp-block-group"><!-- wp:site-title /--></div>' . "\n" . '<!-- /wp:group -->';

		$response = $this->save( $group );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame( array( 'template-media-header-background.php' ), $this->patterns() );
		$pattern = $this->file( 'patterns/template-media-header-background.php' );
		$this->assertStringContainsString( 'get_theme_file_uri(', $pattern );
		$this->assertStringNotContainsString( 'uploads', $pattern );
		$this->assertStringNotContainsString( '"id":', $pattern );
		$this->assertStringContainsString( 'wp:site-title', $pattern );
	}

	/**
	 * A pattern that was written over goes back as it was when the save then fails, and
	 * the file brought in for it goes back out.
	 */
	public function test_a_failed_save_puts_a_pattern_it_wrote_over_back() {
		$this->save( $this->image( $this->upload() ) );
		$this->register_file( 'template-media-header-image.php' );
		$before = $this->snapshot();

		$response = $this->save( $this->image( $this->upload( 'test-image.png' ) ) . "\n\n<!-- wp:html --><?php echo 1; ?><!-- /wp:html -->" );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( $before, $this->snapshot() );
	}

	/**
	 * The second of two blocks cannot be moved, after the first was.
	 */
	public function test_a_save_that_fails_at_its_second_pattern_leaves_nothing_of_the_first() {
		$before  = $this->snapshot();
		$missing = '<!-- wp:image -->' . "\n" . '<figure class="wp-block-image"><img src="' . wp_get_upload_dir()['baseurl'] . '/nope/missing.jpg" alt=""/></figure>' . "\n" . '<!-- /wp:image -->';

		$response = $this->save( $this->image( $this->upload() ) . "\n\n" . $missing );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( $before, $this->snapshot() );
	}

	/**
	 * Saves the header with something thrown while the template itself is stored, after its
	 * file was written: a plugin's hook on removing the customization the save folds in.
	 *
	 * @param string $content What the editor holds.
	 * @return Throwable|null What was thrown.
	 */
	private function save_throwing_after_the_file( $content ) {
		Pattern_Builder_Save_To_Theme::set_enabled( false );
		$this->save( "<!-- wp:site-title /-->\n\n<!-- wp:site-tagline /-->" );
		Pattern_Builder_Save_To_Theme::set_enabled( true );
		$throw = static function () {
			throw new RuntimeException( 'Thrown while the customization was removed.' );
		};
		add_action( 'before_delete_post', $throw );

		$thrown = null;
		try {
			$this->save( $content );
		} catch ( RuntimeException $caught ) {
			$thrown = $caught;
		}
		remove_action( 'before_delete_post', $throw );

		return $thrown;
	}

	/**
	 * Something throws while the template is stored, after its file was written. The file
	 * references its picture's pattern, so the pattern and its file stay, and what was
	 * thrown goes on.
	 */
	public function test_a_save_that_throws_after_the_template_s_file_was_written_keeps_its_patterns() {
		$image  = $this->upload();
		$thrown = $this->save_throwing_after_the_file( "<!-- wp:site-title /-->\n\n" . $this->image( $image ) );

		$this->assertInstanceOf( RuntimeException::class, $thrown );
		$this->assertSame( "<!-- wp:site-title /-->\n\n" . '<!-- wp:pattern {"slug":"' . get_stylesheet() . '/template-media-header-image"} /-->' . "\n", $this->file( 'parts/header.html' ) );
		$this->assertSame( array( 'template-media-header-image.php' ), $this->patterns() );
		$this->assertSame( array( $this->theme_dir . '/assets/images/' . basename( wp_get_attachment_url( $image ) ) ), glob( $this->theme_dir . '/assets/images/*' ) );
	}

	/**
	 * The same after the save reused a pattern the template left behind: the file references
	 * it, so it keeps the picture the file was written for.
	 */
	public function test_a_save_that_throws_after_reusing_a_pattern_keeps_what_it_wrote_into_it() {
		$this->save( "<!-- wp:site-title /-->\n\n" . $this->image( $this->upload() ) );
		$this->save( '<!-- wp:site-title /-->' );
		$second = $this->upload( 'test-image.png' );

		$thrown = $this->save_throwing_after_the_file( "<!-- wp:site-title /-->\n\n" . $this->image( $second ) );

		$this->assertInstanceOf( RuntimeException::class, $thrown );
		$this->assertSame( "<!-- wp:site-title /-->\n\n" . '<!-- wp:pattern {"slug":"' . get_stylesheet() . '/template-media-header-image"} /-->' . "\n", $this->file( 'parts/header.html' ) );
		$this->assertSame( array( 'template-media-header-image.php' ), $this->patterns() );
		$this->assertStringContainsString( basename( wp_get_attachment_url( $second ) ), $this->file( 'patterns/template-media-header-image.php' ) );
	}

	/**
	 * Something throws while the template is stored, before its file was written: nothing
	 * references the picture's pattern, so the pattern and its file go back out, and what
	 * was thrown goes on.
	 */
	public function test_a_save_that_throws_before_the_template_s_file_was_written_leaves_no_pattern() {
		$file  = $this->file( 'parts/header.html' );
		$made  = $this->theme_dir . '/patterns/template-media-header-image.php';
		$once  = false;
		$throw = static function ( $allowed ) use ( $made, &$once ) {
			clearstatcache();
			if ( ! $once && is_file( $made ) ) {
				$once = true;
				throw new RuntimeException( 'Thrown before the template was written.' );
			}

			return $allowed;
		};
		add_filter( 'file_mod_allowed', $throw );

		$thrown = null;
		try {
			$this->save( "<!-- wp:site-title /-->\n\n" . $this->image( $this->upload() ) );
		} catch ( RuntimeException $caught ) {
			$thrown = $caught;
		}
		remove_filter( 'file_mod_allowed', $throw );

		$this->assertInstanceOf( RuntimeException::class, $thrown );
		$this->assertSame( 'Thrown before the template was written.', $thrown->getMessage() );
		$this->assertSame( $file, $this->file( 'parts/header.html' ) );
		$this->assertSame( array(), $this->patterns() );
		$this->assertSame( array(), (array) glob( $this->theme_dir . '/assets/images/*' ) );
	}

	// Navigation.

	/**
	 * The block named no menu in the file; someone built one for it in the editor, and
	 * the newest menu is the one a block with none named shows.
	 */
	public function test_a_menu_built_for_a_block_that_named_none_is_written_into_it() {
		$this->menu( '<!-- wp:navigation-link {"label":"Old","url":"/old/"} /-->' );
		file_put_contents( $this->theme_dir . '/parts/header.html', "<!-- wp:navigation /-->\n" );
		$read  = time() - 60;
		$built = $this->menu( '<!-- wp:navigation-link {"label":"Shop","url":"/shop/"} /-->', gmdate( 'Y-m-d H:i:s' ), 'Main' );

		$response = $this->save( '<!-- wp:navigation {"ref":' . $built . '} /-->', array( Pattern_Builder_Save_To_Theme::READ_AT => $read ) );

		$this->assertSame( "<!-- wp:navigation -->\n" . '<!-- wp:navigation-link {"label":"Shop","url":"/shop/"} /-->' . "\n<!-- /wp:navigation -->\n", $this->file( 'parts/header.html' ) );
		$this->assertStringContainsString( 'The menu “Main” was written into its Navigation block', $this->said( $response ) );
	}

	/**
	 * Nothing says when the editor read the template, so nothing says the menu is untouched.
	 */
	public function test_a_block_s_menu_is_written_into_it_when_nothing_says_it_is_untouched() {
		file_put_contents( $this->theme_dir . '/parts/header.html', "<!-- wp:navigation /-->\n" );
		$menu = $this->menu( '<!-- wp:navigation-link {"label":"Shop","url":"/shop/"} /-->' );

		$this->save( '<!-- wp:navigation {"ref":' . $menu . '} /-->' );

		$this->assertStringContainsString( '"label":"Shop"', $this->file( 'parts/header.html' ) );
	}

	/**
	 * The menu was there before the editor opened and nobody changed it since.
	 */
	public function test_a_block_that_named_no_menu_stays_bare_while_its_menu_is_untouched() {
		file_put_contents( $this->theme_dir . '/parts/header.html', "<!-- wp:navigation /-->\n" );
		$menu = $this->menu( '<!-- wp:navigation-link {"label":"Shop","url":"/shop/"} /-->', '2020-01-01 00:00:00', 'Main' );

		$response = $this->save( '<!-- wp:navigation {"ref":' . $menu . '} /-->', array( Pattern_Builder_Save_To_Theme::READ_AT => time() ) );

		$this->assertSame( "<!-- wp:navigation /-->\n", $this->file( 'parts/header.html' ) );
		$this->assertStringContainsString( 'names no menu in the theme and was left that way. It shows “Main” on this site', $this->said( $response ) );
	}

	/**
	 * A menu made in the second before the editor opened is as untouched as an old one.
	 */
	public function test_a_menu_made_in_the_second_the_editor_read_the_template_is_untouched() {
		file_put_contents( $this->theme_dir . '/parts/header.html', "<!-- wp:navigation /-->\n" );
		$now  = time();
		$menu = $this->menu( '<!-- wp:navigation-link {"label":"Shop","url":"/shop/"} /-->', gmdate( 'Y-m-d H:i:s', $now ) );

		$this->save( '<!-- wp:navigation {"ref":' . $menu . '} /-->', array( Pattern_Builder_Save_To_Theme::READ_AT => $now ) );
		$this->assertSame( "<!-- wp:navigation /-->\n", $this->file( 'parts/header.html' ) );

		$this->save( '<!-- wp:navigation {"ref":' . $menu . '} /-->', array( Pattern_Builder_Save_To_Theme::READ_AT => $now - 1 ) );
		$this->assertStringContainsString( '"label":"Shop"', $this->file( 'parts/header.html' ) );
	}

	/**
	 * The editor reads a template again after every save, so a menu changed before its
	 * last reading is older than the reading. The editor says which menus it saved.
	 */
	public function test_a_menu_the_editor_saved_in_its_session_is_changed_whatever_the_times_say() {
		file_put_contents( $this->theme_dir . '/parts/header.html', "<!-- wp:navigation /-->\n" );
		$menu = $this->menu( '<!-- wp:navigation-link {"label":"Shop","url":"/shop/"} /-->' );
		$with = array( Pattern_Builder_Save_To_Theme::READ_AT => time() );

		$this->save( '<!-- wp:navigation {"ref":' . $menu . '} /-->', $with + array( Pattern_Builder_Save_To_Theme::CHANGED_MENUS => array( $menu + 1 ) ) );
		$this->assertSame( "<!-- wp:navigation /-->\n", $this->file( 'parts/header.html' ) );

		$this->save( '<!-- wp:navigation {"ref":' . $menu . '} /-->', $with + array( Pattern_Builder_Save_To_Theme::CHANGED_MENUS => array( $menu ) ) );
		$this->assertStringContainsString( '"label":"Shop"', $this->file( 'parts/header.html' ) );
	}

	/**
	 * One block carried its links in the file and one named no menu. Each is decided by
	 * itself: the first is never written bare for the second's sake.
	 */
	public function test_each_navigation_block_is_decided_against_the_one_in_its_place() {
		$inline = "<!-- wp:navigation -->\n" . '<!-- wp:navigation-link {"label":"Home","url":"/"} /-->' . "\n<!-- /wp:navigation -->";
		$group  = "<!-- wp:group -->\n<div class=\"wp-block-group\">%s</div>\n<!-- /wp:group -->";
		file_put_contents( $this->theme_dir . '/parts/header.html', $inline . "\n\n" . sprintf( $group, '<!-- wp:navigation /-->' ) . "\n" );
		// The editor makes a menu of the links it found, and it is the newest there is.
		$menu = $this->menu( '<!-- wp:navigation-link {"label":"Home","url":"/"} /--><!-- wp:navigation-link {"label":"Shop","url":"/shop/"} /-->', '2021-01-01 00:00:00' );
		$with = '<!-- wp:navigation {"ref":' . $menu . '} /-->';

		$this->save( $with . "\n\n" . sprintf( $group, $with ), array( Pattern_Builder_Save_To_Theme::READ_AT => time() ) );

		$written = "<!-- wp:navigation -->\n" . '<!-- wp:navigation-link {"label":"Home","url":"/"} /-->' . "\n\n" . '<!-- wp:navigation-link {"label":"Shop","url":"/shop/"} /-->' . "\n<!-- /wp:navigation -->";
		$this->assertSame( $written . "\n\n" . sprintf( $group, '<!-- wp:navigation /-->' ) . "\n", $this->file( 'parts/header.html' ) );
	}

	/**
	 * A pattern carries its links; the file also holds a block with no menu. The pattern's
	 * links were added to in the template.
	 */
	public function test_a_pattern_s_menu_edited_in_the_template_is_not_written_bare() {
		$this->menu( '<!-- wp:page-list /-->', '2019-01-01 00:00:00' );
		$this->register_pattern( 'pb-test/nav', "<!-- wp:navigation -->\n" . '<!-- wp:navigation-link {"label":"Home","url":"/"} /-->' . "\n<!-- /wp:navigation -->", array( 'title' => 'Nav' ) );
		file_put_contents( $this->theme_dir . '/parts/header.html', '<!-- wp:pattern {"slug":"pb-test/nav"} /-->' . "\n\n<!-- wp:navigation /-->\n" );
		$menu = $this->menu( '<!-- wp:navigation-link {"label":"Home","url":"/"} /--><!-- wp:navigation-link {"label":"Shop","url":"/shop/"} /-->', '2021-01-01 00:00:00' );

		$this->save(
			'<!-- wp:navigation {"ref":' . $menu . ',"metadata":{"patternName":"pb-test/nav","name":"Nav"}} /-->' . "\n\n" . '<!-- wp:navigation {"ref":' . $menu . '} /-->',
			array( Pattern_Builder_Save_To_Theme::READ_AT => time() )
		);

		$written = "<!-- wp:navigation -->\n" . '<!-- wp:navigation-link {"label":"Home","url":"/"} /-->' . "\n\n" . '<!-- wp:navigation-link {"label":"Shop","url":"/shop/"} /-->' . "\n<!-- /wp:navigation -->";
		$this->assertSame( $written . "\n\n<!-- wp:navigation /-->\n", $this->file( 'parts/header.html' ) );
	}

	/**
	 * A menu built for the bare block of a pattern is not the pattern any more.
	 */
	public function test_a_menu_built_for_a_pattern_s_bare_block_does_not_go_back_as_the_reference() {
		$this->register_pattern( 'pb-test/head', "<!-- wp:group -->\n<div class=\"wp-block-group\"><!-- wp:site-title /-->\n\n<!-- wp:navigation /--></div>\n<!-- /wp:group -->", array( 'title' => 'Head' ) );
		file_put_contents( $this->theme_dir . '/parts/header.html', '<!-- wp:pattern {"slug":"pb-test/head"} /-->' . "\n" );
		$read  = time() - 60;
		$built = $this->menu( '<!-- wp:navigation-link {"label":"Shop","url":"/shop/"} /-->', gmdate( 'Y-m-d H:i:s' ) );

		$this->save(
			"<!-- wp:group {\"metadata\":{\"patternName\":\"pb-test/head\",\"name\":\"Head\"}} -->\n<div class=\"wp-block-group\"><!-- wp:site-title /-->\n\n<!-- wp:navigation {\"ref\":" . $built . "} /--></div>\n<!-- /wp:group -->",
			array( Pattern_Builder_Save_To_Theme::READ_AT => $read )
		);

		$this->assertStringNotContainsString( 'wp:pattern', $this->file( 'parts/header.html' ) );
		$this->assertStringContainsString( '"label":"Shop"', $this->file( 'parts/header.html' ) );
	}

	/**
	 * A menu that is gone leaves its block naming none, and that is said. A draft is a
	 * menu like any other: the editor makes one of a block's links before anyone saves.
	 */
	public function test_a_menu_that_is_gone_leaves_the_block_bare_and_a_draft_is_written() {
		$response = $this->save( '<!-- wp:navigation {"ref":999999} /-->' );

		$this->assertSame( "<!-- wp:navigation /-->\n", $this->file( 'parts/header.html' ) );
		$this->assertNotSame( '', $this->said( $response ) );

		$draft = self::factory()->post->create(
			array(
				'post_type'    => 'wp_navigation',
				'post_status'  => 'draft',
				'post_content' => '<!-- wp:navigation-link {"label":"Draft","url":"/d/"} /-->',
			)
		);
		$this->save( '<!-- wp:navigation {"ref":' . $draft . '} /-->' );

		$this->assertStringContainsString( '"label":"Draft"', $this->file( 'parts/header.html' ) );
	}

	/**
	 * A long menu is written whole.
	 */
	public function test_a_menu_of_three_hundred_links_is_written_whole() {
		$links = '';
		for ( $index = 0; $index < 300; $index++ ) {
			$links .= '<!-- wp:navigation-link {"label":"Item ' . $index . '","url":"' . home_url( '/i' . $index . '/' ) . '"} /-->' . "\n";
		}

		$this->save( '<!-- wp:navigation {"ref":' . $this->menu( $links ) . '} /-->' );

		$file = $this->file( 'parts/header.html' );
		$this->assertSame( 300, substr_count( $file, 'wp:navigation-link' ) );
		$this->assertStringContainsString( '"url":"/i299/"', $file );
		$this->assertStringNotContainsString( home_url(), $file );
	}

	/**
	 * One link of a menu leads to a file of the media library. The link is left out and
	 * named; the menu is not.
	 */
	public function test_a_menu_s_link_to_a_file_is_left_out_alone_and_named() {
		$pdf  = wp_get_upload_dir()['baseurl'] . '/2026/a.pdf';
		$menu = $this->menu(
			'<!-- wp:navigation-link {"label":"Home","url":"' . home_url( '/' ) . '"} /-->'
			. '<!-- wp:navigation-submenu {"label":"More","url":"' . home_url( '/more/' ) . '"} --><!-- wp:navigation-link {"label":"Price list","url":"' . $pdf . '"} /--><!-- wp:navigation-link {"label":"About","url":"' . home_url( '/about/' ) . '"} /--><!-- /wp:navigation-submenu -->'
			. '<!-- wp:navigation-link {"label":"Brochure","url":"' . $pdf . '"} /-->',
			'2020-01-01 00:00:00',
			'Main'
		);

		$response = $this->save( '<!-- wp:navigation {"ref":' . $menu . '} /-->' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			"<!-- wp:navigation -->\n"
			. '<!-- wp:navigation-link {"label":"Home","url":"/"} /-->' . "\n\n"
			. '<!-- wp:navigation-submenu {"label":"More","url":"/more/"} --><!-- wp:navigation-link {"label":"About","url":"/about/"} /--><!-- /wp:navigation-submenu -->' . "\n"
			. "<!-- /wp:navigation -->\n",
			$this->file( 'parts/header.html' )
		);
		$said = $this->said( $response );
		$this->assertStringContainsString( 'The link “Price list” of the menu “Main” leads to a file of this site, ' . $pdf, $said );
		$this->assertStringContainsString( 'The link “Brochure” of the menu “Main”', $said );
	}

	/**
	 * A menu someone else saved with what this person may not write.
	 */
	public function test_a_menu_passes_the_filter_a_post_passes_for_someone_without_unfiltered_html() {
		$menu = $this->menu( '<!-- wp:navigation-link {"label":"Home","url":"/"} /--><!-- wp:html --><script>alert("menu")</script><a href="javascript:alert(1)" onclick="alert(2)">x</a><!-- /wp:html -->' );
		add_filter( 'map_meta_cap', array( $this, 'deny_unfiltered_html' ), 10, 2 );

		$response = $this->save( '<!-- wp:navigation {"ref":' . $menu . '} /-->' );

		$this->assertSame( 200, $response->get_status() );
		$file = $this->file( 'parts/header.html' );
		$this->assertStringContainsString( '"label":"Home"', $file );
		$this->assertStringNotContainsString( '<script', $file );
		$this->assertStringNotContainsString( 'javascript:', $file );
		$this->assertStringNotContainsString( 'onclick', $file );
	}

	// Links.

	/**
	 * A label is words, whatever the words spell.
	 */
	public function test_a_label_that_is_an_address_is_left_as_typed() {
		$home = home_url();

		$result = Pattern_Builder_Save_To_Theme::without_site_data( '<!-- wp:navigation-link {"label":"' . $home . '/label","url":"' . $home . '/about/"} /-->' );

		$this->assertSame( '<!-- wp:navigation-link {"label":"' . $home . '/label","url":"/about/"} /-->', $result['content'] );
	}

	/**
	 * A link to a page by its number leads nowhere in particular on another site.
	 */
	public function test_a_link_by_number_is_written_as_a_path_and_said() {
		$result = Pattern_Builder_Save_To_Theme::without_site_data( '<!-- wp:navigation-link {"label":"Deep","url":"' . home_url( '/?page_id=4' ) . '"} /-->' );

		$this->assertSame( '<!-- wp:navigation-link {"label":"Deep","url":"/?page_id=4"} /-->', $result['content'] );
		$this->assertCount( 1, $result['notes'] );
		$this->assertStringContainsString( 'names a page by its number on this site', $result['notes'][0] );
	}

	/**
	 * WordPress in a folder of its host: only what is under the folder is this site.
	 */
	public function test_only_links_under_the_site_s_own_address_are_rewritten_and_the_folder_is_said() {
		update_option( 'home', 'http://example.org/blog' );
		update_option( 'siteurl', 'http://example.org/blog' );
		$links = array(
			'http://example.org/blog/about/' => '/about/',
			'http://example.org/blog'        => '/',
			'http://example.org/blog?s=x'    => '/?s=x',
			'http://example.org/other/'      => 'http://example.org/other/',
			'http://example.org/blogroll/'   => 'http://example.org/blogroll/',
			'http://example.org/'            => 'http://example.org/',
			'/blog/about/'                   => '/blog/about/',
		);
		$markup = static function ( $addresses ) {
			$html = '';
			foreach ( $addresses as $address ) {
				$html .= '<a href="' . $address . '">a</a> ';
			}

			return "<!-- wp:paragraph -->\n<p>" . trim( $html ) . "</p>\n<!-- /wp:paragraph -->";
		};

		$result = Pattern_Builder_Save_To_Theme::without_site_data( $markup( array_keys( $links ) ) );

		$this->assertSame( $markup( array_values( $links ) ), $result['content'] );
		$this->assertCount( 3, $result['notes'] );
		$this->assertStringContainsString( 'The link http://example.org/blog/about/ was written as /about/, without the folder this site is in (/blog)', $result['notes'][0] );
	}

	/**
	 * A site at the root of its host has no folder to speak of.
	 */
	public function test_a_link_on_a_site_at_its_host_s_root_is_rewritten_without_a_note() {
		$result = Pattern_Builder_Save_To_Theme::without_site_data( '<!-- wp:paragraph -->' . "\n" . '<p><a href="' . home_url( '/about/' ) . '">a</a></p>' . "\n" . '<!-- /wp:paragraph -->' );

		$this->assertStringContainsString( '<a href="/about/">', $result['content'] );
		$this->assertSame( array(), $result['notes'] );
	}

	// Files that are already in the theme.

	/**
	 * An upload under a name of its own choosing, in a folder of the media library.
	 *
	 * @param string $name   The file's name.
	 * @param string $source A file of the WordPress test data.
	 * @param string $subdir The folder under uploads, with a leading slash; the current one when empty.
	 * @return int The attachment.
	 */
	private function upload_named( $name, $source, $subdir = '' ) {
		$temp = get_temp_dir() . $name;
		copy( DIR_TESTDATA . '/images/' . $source, $temp );
		$into = static function ( $dir ) use ( $subdir ) {
			$dir['subdir'] = $subdir;
			$dir['path']   = $dir['basedir'] . $subdir;
			$dir['url']    = $dir['baseurl'] . $subdir;

			return $dir;
		};

		if ( '' !== $subdir ) {
			add_filter( 'upload_dir', $into );
		}
		$id = self::factory()->attachment->create_upload_object( $temp );
		remove_filter( 'upload_dir', $into );

		return $id;
	}

	/**
	 * The theme ships a picture, and someone uploads another under the same name.
	 */
	public function test_an_upload_named_like_a_file_of_the_theme_s_does_not_replace_it() {
		$id   = $this->upload_named( 'shared-name.jpg', 'canola.jpg' );
		$name = basename( wp_get_attachment_url( $id ) );
		$next = preg_replace( '/(\.[a-z]+)$/', '-2$1', $name );
		mkdir( $this->theme_dir . '/assets/images', 0777, true );
		copy( DIR_TESTDATA . '/images/test-image.png', $this->theme_dir . '/assets/images/' . $name );
		$own = md5_file( $this->theme_dir . '/assets/images/' . $name );

		$response = $this->save( $this->image( $id ) );

		clearstatcache();
		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertSame( $own, md5_file( $this->theme_dir . '/assets/images/' . $name ) );
		$this->assertSame( md5_file( DIR_TESTDATA . '/images/canola.jpg' ), md5_file( $this->theme_dir . '/assets/images/' . $next ) );
		$this->assertStringContainsString( "get_theme_file_uri( 'assets/images/$next' )", $this->file( 'patterns/template-media-header-image.php' ) );
	}

	/**
	 * Two pictures with one name, from two months of the media library, in two parts.
	 */
	public function test_two_uploads_of_one_name_each_keep_their_own_file() {
		$first  = $this->upload_named( 'same-name.jpg', 'canola.jpg', '/2001/01' );
		$second = $this->upload_named( 'same-name.jpg', 'a2-small.jpg', '/1999/01' );
		$this->assertSame( basename( wp_get_attachment_url( $first ) ), basename( wp_get_attachment_url( $second ) ) );
		file_put_contents( $this->theme_dir . '/parts/footer.html', "<!-- wp:site-title /-->\n" );

		$saved = $this->save( $this->image( $first ) );
		$this->assertSame( 200, $saved->get_status(), $this->said( $saved ) );
		$saved = $this->save( $this->image( $second ), array(), 'footer' );
		$this->assertSame( 200, $saved->get_status(), $this->said( $saved ) );

		clearstatcache();
		$name   = basename( wp_get_attachment_url( $first ) );
		$second = preg_replace( '/(\.[a-z]+)$/', '-2$1', $name );
		$this->assertSame( md5_file( DIR_TESTDATA . '/images/canola.jpg' ), md5_file( $this->theme_dir . '/assets/images/' . $name ) );
		$this->assertSame( md5_file( DIR_TESTDATA . '/images/a2-small.jpg' ), md5_file( $this->theme_dir . '/assets/images/' . $second ) );
		$this->assertStringContainsString( "'assets/images/$name'", $this->file( 'patterns/template-media-header-image.php' ) );
		$this->assertStringContainsString( "'assets/images/$second'", $this->file( 'patterns/template-media-footer-image.php' ) );
	}

	/**
	 * The same picture in two parts is one file in the theme.
	 */
	public function test_one_upload_in_two_parts_is_one_file_of_the_theme_s() {
		$id = $this->upload();
		file_put_contents( $this->theme_dir . '/parts/footer.html', "<!-- wp:site-title /-->\n" );

		$this->save( $this->image( $id ) );
		$this->save( $this->image( $id ), array(), 'footer' );

		clearstatcache();
		$this->assertCount( 1, glob( $this->theme_dir . '/assets/images/*' ) );
		$name = basename( wp_get_attachment_url( $id ) );
		$this->assertStringContainsString( "'assets/images/$name'", $this->file( 'patterns/template-media-header-image.php' ) );
		$this->assertStringContainsString( "'assets/images/$name'", $this->file( 'patterns/template-media-footer-image.php' ) );
	}

	/**
	 * A save that brought a file in beside one of the same name, and then failed.
	 */
	public function test_a_failed_save_leaves_a_file_of_the_same_name_as_it_was() {
		$id = $this->upload_named( 'shared-name.jpg', 'canola.jpg' );
		mkdir( $this->theme_dir . '/assets/images', 0777, true );
		copy( DIR_TESTDATA . '/images/test-image.png', $this->theme_dir . '/assets/images/' . basename( wp_get_attachment_url( $id ) ) );
		$before = $this->snapshot();

		$response = $this->save( $this->image( $id ) . "\n\n<!-- wp:html --><?php echo 1; ?><!-- /wp:html -->" );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( $before, $this->snapshot() );
	}

	// A file that changed under the editor.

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

	public function test_a_save_over_a_file_that_changed_since_the_editor_read_it_is_refused() {
		$read = $this->as_read();
		$this->assertSame( md5( $this->file( 'parts/header.html' ) ), $read['file'] );
		// Someone else saves the part, or the file is edited.
		file_put_contents( $this->theme_dir . '/parts/header.html', "<!-- wp:site-title /-->\n\n<!-- wp:paragraph -->\n<p>Saved elsewhere, later</p>\n<!-- /wp:paragraph -->\n" );
		$theirs = $this->file( 'parts/header.html' );

		$response = $this->save( '<!-- wp:site-tagline /-->', array( Pattern_Builder_Save_To_Theme::FILE_READ => $read['file'] ) );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( Pattern_Builder_Save_To_Theme::FILE_CHANGED, $response->get_data()['code'] );
		$this->assertStringContainsString( 'parts/header.html changed after this editor read it', $this->said( $response ) );
		$this->assertSame( $theirs, $this->file( 'parts/header.html' ) );
	}

	/**
	 * Told so, the person may keep what is on their screen: Save anyway sends back the mark
	 * of the file the refusal named, and writes over that file as it is then. A file that
	 * changed again since is refused again.
	 */
	public function test_a_person_who_chooses_to_can_save_over_a_file_that_changed() {
		$read = $this->as_read();
		file_put_contents( $this->theme_dir . '/parts/header.html', "<!-- wp:site-title /-->\n\n<!-- wp:site-logo /-->\n" );
		$sent    = array( Pattern_Builder_Save_To_Theme::FILE_READ => $read['file'] );
		$refusal = $this->save( '<!-- wp:site-tagline /-->', $sent );
		$this->assertSame( array( 'parts/header.html' => md5( $this->file( 'parts/header.html' ) ) ), $refusal->get_data()['data']['marks'] );
		$anyway = array( Pattern_Builder_Save_To_Theme::OVERWRITE => $refusal->get_data()['data']['marks'] ) + $sent;

		file_put_contents( $this->theme_dir . '/parts/header.html', "<!-- wp:site-logo /-->\n" );
		$again = $this->save( '<!-- wp:site-tagline /-->', $anyway );

		$this->assertSame( 409, $again->get_status() );
		$this->assertSame( "<!-- wp:site-logo /-->\n", $this->file( 'parts/header.html' ) );

		$response = $this->save( '<!-- wp:site-tagline /-->', array( Pattern_Builder_Save_To_Theme::OVERWRITE => $again->get_data()['data']['marks'] ) + $sent );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( "<!-- wp:site-tagline /-->\n", $this->file( 'parts/header.html' ) );
	}

	/**
	 * The editor is told the file's new mark with each save, so the next one passes; and a
	 * save that would write what is there already is no conflict, which is what a request
	 * sent twice comes to.
	 */
	public function test_saves_one_after_another_and_the_same_save_twice_are_not_refused() {
		$read  = $this->as_read();
		$first = $this->save( '<!-- wp:site-tagline /-->', array( Pattern_Builder_Save_To_Theme::FILE_READ => $read['file'] ) );
		$this->assertSame( 200, $first->get_status() );
		$mark = $first->get_data()[ Pattern_Builder_Save_To_Theme::EDITOR_FIELD ]['file'];
		$this->assertSame( md5( $this->file( 'parts/header.html' ) ), $mark );

		$again = $this->save( '<!-- wp:site-tagline /-->', array( Pattern_Builder_Save_To_Theme::FILE_READ => $read['file'] ) );
		$this->assertSame( 200, $again->get_status(), $this->said( $again ) );

		$second = $this->save( "<!-- wp:site-tagline /-->\n\n<!-- wp:site-logo /-->", array( Pattern_Builder_Save_To_Theme::FILE_READ => $mark ) );
		$this->assertSame( 200, $second->get_status(), $this->said( $second ) );
		$this->assertStringContainsString( 'wp:site-logo', $this->file( 'parts/header.html' ) );
	}

	/**
	 * A client that says nothing of what it read writes what it means to.
	 */
	public function test_a_save_that_says_nothing_of_the_file_it_read_is_not_checked() {
		$this->as_read();
		file_put_contents( $this->theme_dir . '/parts/header.html', "<!-- wp:site-logo /-->\n" );

		$this->assertSame( 200, $this->save( '<!-- wp:site-tagline /-->' )->get_status() );
		$this->assertSame( "<!-- wp:site-tagline /-->\n", $this->file( 'parts/header.html' ) );
	}

	// The save the editor's script sends after a menu.

	/**
	 * It writes the menu into the block, and that is all it may do.
	 */
	public function test_a_save_that_follows_a_menu_writes_the_menu_and_nothing_else() {
		$file = "<!-- wp:navigation /-->\n\n<!-- wp:paragraph -->\n<p>As the file is</p>\n<!-- /wp:paragraph -->\n";
		file_put_contents( $this->theme_dir . '/parts/header.html', $file );
		$menu = $this->menu( '<!-- wp:navigation-link {"label":"Shop","url":"/shop/"} /-->' );
		$with = array(
			Pattern_Builder_Save_To_Theme::FOLLOWS_MENU  => true,
			Pattern_Builder_Save_To_Theme::FILE_READ     => md5( $file ),
			Pattern_Builder_Save_To_Theme::READ_AT       => time(),
			Pattern_Builder_Save_To_Theme::CHANGED_MENUS => array( $menu ),
		);

		$response = $this->save( '<!-- wp:navigation {"ref":' . $menu . "} /-->\n\n<!-- wp:paragraph -->\n<p>As the file is</p>\n<!-- /wp:paragraph -->", $with );

		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$written = "<!-- wp:navigation -->\n" . '<!-- wp:navigation-link {"label":"Shop","url":"/shop/"} /-->' . "\n<!-- /wp:navigation -->\n\n<!-- wp:paragraph -->\n<p>As the file is</p>\n<!-- /wp:paragraph -->\n";
		$this->assertSame( $written, $this->file( 'parts/header.html' ) );

		return array( $with, $menu, $written );
	}

	/**
	 * Someone else saved the part since this editor opened it: their paragraph is not what
	 * this editor shows, and the save nobody asked for does not write over it.
	 */
	public function test_a_save_that_follows_a_menu_does_not_write_over_a_change_made_elsewhere() {
		$theirs = "<!-- wp:navigation /-->\n\n<!-- wp:paragraph -->\n<p>Someone else’s newer work</p>\n<!-- /wp:paragraph -->\n";
		file_put_contents( $this->theme_dir . '/parts/header.html', $theirs );
		$menu = $this->menu( '<!-- wp:navigation-link {"label":"Shop","url":"/shop/"} /-->' );

		$response = $this->save(
			'<!-- wp:navigation {"ref":' . $menu . "} /-->\n\n<!-- wp:paragraph -->\n<p>As the file was when this editor opened it</p>\n<!-- /wp:paragraph -->",
			array(
				Pattern_Builder_Save_To_Theme::FOLLOWS_MENU  => true,
				Pattern_Builder_Save_To_Theme::FILE_READ     => md5( "<!-- wp:navigation /-->\n\n<!-- wp:paragraph -->\n<p>As the file was when this editor opened it</p>\n<!-- /wp:paragraph -->\n" ),
				Pattern_Builder_Save_To_Theme::READ_AT       => time(),
				Pattern_Builder_Save_To_Theme::CHANGED_MENUS => array( $menu ),
			)
		);

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( Pattern_Builder_Save_To_Theme::FILE_CHANGED, $response->get_data()['code'] );
		$this->assertStringContainsString( 'parts/header.html was not updated with it: the file is not the one this editor read', $this->said( $response ) );
		$this->assertSame( $theirs, $this->file( 'parts/header.html' ) );
	}

	/**
	 * Someone else changed the Navigation block itself, its settings and its links, since
	 * this editor read the file. A save sent after a menu carries the block as it was.
	 */
	public function test_a_save_that_follows_a_menu_does_not_undo_a_change_to_the_navigation_block() {
		$theirs = "<!-- wp:navigation {\"overlayMenu\":\"always\",\"className\":\"theirs\"} -->\n" . '<!-- wp:navigation-link {"label":"Their link","url":"/theirs/"} /-->' . "\n<!-- /wp:navigation -->\n\n<!-- wp:paragraph -->\n<p>Same</p>\n<!-- /wp:paragraph -->\n";
		file_put_contents( $this->theme_dir . '/parts/header.html', $theirs );
		$menu = $this->menu( '<!-- wp:navigation-link {"label":"Shop","url":"/shop/"} /-->' );
		$sent = '<!-- wp:navigation {"ref":' . $menu . "} /-->\n\n<!-- wp:paragraph -->\n<p>Same</p>\n<!-- /wp:paragraph -->";
		$with = array(
			Pattern_Builder_Save_To_Theme::FOLLOWS_MENU  => true,
			Pattern_Builder_Save_To_Theme::READ_AT       => time(),
			Pattern_Builder_Save_To_Theme::CHANGED_MENUS => array( $menu ),
		);

		// With the mark of the file it read, with none, and with the right mark but the
		// block's settings not the file's.
		foreach ( array( md5( 'the file as it was' ), null, md5( $theirs ) ) as $mark ) {
			$response = $this->save( $sent, null === $mark ? $with : $with + array( Pattern_Builder_Save_To_Theme::FILE_READ => $mark ) );

			$this->assertSame( 409, $response->get_status() );
			$this->assertSame( $theirs, $this->file( 'parts/header.html' ) );
		}
		$this->assertStringContainsString( 'differs from the file in more than its menu', $this->said( $response ) );
	}

	/**
	 * A part written by hand, which an editor rewrites as it parses it: a button's width
	 * moves into its style on WordPress 7.2. Nobody changed it, and with the editor's own
	 * writing of the part to compare against, the save that follows a menu knows so.
	 */
	public function test_a_save_that_follows_a_menu_knows_a_hand_written_part_by_the_editor_s_writing_of_it() {
		$button = static function ( $attributes, $classes ) {
			return "<!-- wp:buttons -->\n<div class=\"wp-block-buttons\"><!-- wp:button $attributes -->\n<div class=\"wp-block-button$classes\"><a class=\"wp-block-button__link wp-element-button\" href=\"#\">Subscribe</a></div>\n<!-- /wp:button --></div>\n<!-- /wp:buttons -->";
		};
		$file   = "<!-- wp:navigation /-->\n\n" . $button( '{"width":100}', ' has-custom-width wp-block-button__width-100' ) . "\n";
		$editor = $button( '{"style":{"dimensions":{"width":"100%"}}}', '' );
		file_put_contents( $this->theme_dir . '/parts/header.html', $file );
		$menu = $this->menu( '<!-- wp:navigation-link {"label":"Shop","url":"/shop/"} /-->' );
		$sent = '<!-- wp:navigation {"ref":' . $menu . "} /-->\n\n" . $editor;
		$with = array(
			Pattern_Builder_Save_To_Theme::FOLLOWS_MENU  => true,
			Pattern_Builder_Save_To_Theme::FILE_READ     => md5( $file ),
			Pattern_Builder_Save_To_Theme::READ_AT       => time(),
			Pattern_Builder_Save_To_Theme::CHANGED_MENUS => array( $menu ),
		);

		$refused = $this->save( $sent, $with );
		$this->assertSame( 409, $refused->get_status() );
		$this->assertStringNotContainsString( 'elsewhere', $this->said( $refused ) );
		$this->assertSame( $file, $this->file( 'parts/header.html' ) );

		$response = $this->save( $sent, $with + array( Pattern_Builder_Save_To_Theme::DOCUMENT => "<!-- wp:navigation /-->\n\n" . $editor ) );
		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertStringContainsString( '"label":"Shop"', $this->file( 'parts/header.html' ) );

		// The editor's writing of the part does not stand in for other blocks.
		file_put_contents( $this->theme_dir . '/parts/header.html', $file );
		$other = $this->save( $sent . "\n\n<!-- wp:site-tagline /-->", $with + array( Pattern_Builder_Save_To_Theme::DOCUMENT => "<!-- wp:navigation /-->\n\n" . $editor ) );
		$this->assertSame( 409, $other->get_status() );
		$this->assertSame( $file, $this->file( 'parts/header.html' ) );
	}

	/**
	 * Blocks that are not this template's at all, which is what a script that took a page
	 * for its template would send: the page's own words and its menu.
	 */
	public function test_a_save_that_follows_a_menu_with_another_document_s_blocks_is_refused() {
		$before = $this->snapshot();
		$menu   = $this->menu( '<!-- wp:navigation-link {"label":"Shop","url":"/shop/"} /-->' );
		$id     = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$page   = "<!-- wp:paragraph -->\n<p>The page’s own words.</p>\n<!-- /wp:paragraph -->\n\n" . '<!-- wp:navigation {"ref":' . $menu . '} /-->';

		foreach ( array( $page, $page . "\n\n" . $this->image( $id ) ) as $content ) {
			$request = new WP_REST_Request( 'PUT', '/wp/v2/templates/' . get_stylesheet() . '//index' );
			$request->set_param( 'content', $content );
			$request->set_param( Pattern_Builder_Save_To_Theme::FOLLOWS_MENU, true );
			$request->set_param( Pattern_Builder_Save_To_Theme::FILE_READ, md5( (string) $this->file( 'templates/index.html' ) ) );
			$response = rest_get_server()->dispatch( $request );

			$this->assertSame( 409, $response->get_status() );
			$this->assertSame( $before, $this->snapshot() );
		}
	}

	/**
	 * A newer file came from git while an old customization is still on the site, and only
	 * the part's menu is changed. What the editor read, and writes back as its document, is
	 * the customization: it does not stand for the file, and nobody's Save folds it in.
	 */
	public function test_a_save_that_follows_a_menu_does_not_fold_a_customization_into_the_file() {
		$file = "<!-- wp:navigation /-->\n\n<!-- wp:paragraph -->\n<p>The theme file’s newer words</p>\n<!-- /wp:paragraph -->\n";
		file_put_contents( $this->theme_dir . '/parts/header.html', $file );
		$custom = "<!-- wp:navigation /-->\n\n<!-- wp:paragraph -->\n<p>An old customization</p>\n<!-- /wp:paragraph -->";
		Pattern_Builder_Save_To_Theme::set_enabled( false );
		$this->save( $custom );
		Pattern_Builder_Save_To_Theme::set_enabled( true );
		$rows = get_posts(
			array(
				'post_type'   => 'wp_template_part',
				'post_status' => 'any',
				'numberposts' => -1,
				'fields'      => 'ids',
			)
		);
		$this->assertCount( 1, $rows );
		$read = $this->as_read();
		$this->assertSame( md5( $file ), $read['file'] );
		$menu = $this->menu( '<!-- wp:navigation-link {"label":"Shop","url":"/shop/"} /-->' );

		$response = $this->save(
			str_replace( '<!-- wp:navigation /-->', '<!-- wp:navigation {"ref":' . $menu . '} /-->', $custom ),
			array(
				Pattern_Builder_Save_To_Theme::FOLLOWS_MENU  => true,
				Pattern_Builder_Save_To_Theme::FILE_READ     => $read['file'],
				Pattern_Builder_Save_To_Theme::READ_AT       => $read['read'],
				Pattern_Builder_Save_To_Theme::CHANGED_MENUS => array( $menu ),
				Pattern_Builder_Save_To_Theme::DOCUMENT      => $custom,
			)
		);

		$this->assertSame( 409, $response->get_status(), $this->said( $response ) );
		$this->assertStringContainsString( 'differs from the file in more than its menu', $this->said( $response ) );
		$this->assertSame( $file, $this->file( 'parts/header.html' ) );
		$this->assertSame( $rows, wp_list_pluck( get_posts( array( 'post_type' => 'wp_template_part', 'post_status' => 'any', 'numberposts' => -1 ) ), 'ID' ) );
	}

	/**
	 * The part is one pattern with a Navigation block in it, and the editor rewrote the
	 * pattern as it showed it. With the menu written in, the copy is the pattern but for
	 * its menu, by the editor's own writing of the pattern.
	 */
	public function test_a_save_that_follows_a_menu_knows_a_pattern_by_its_witness() {
		$pattern = "<!-- wp:group -->\n<div class=\"wp-block-group\"><!-- wp:paragraph {\"align\":\"center\",\"fontSize\":\"large\"} -->\n<p class=\"has-text-align-center has-large-font-size\">Welcome</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:navigation /--></div>\n<!-- /wp:group -->";
		$this->register_pattern( 'pb-test/head', $pattern, array( 'title' => 'Head' ) );
		file_put_contents( $this->theme_dir . '/parts/header.html', '<!-- wp:pattern {"slug":"pb-test/head"} /-->' . "\n" );
		$menu = $this->menu( '<!-- wp:navigation-link {"label":"Shop","url":"/shop/"} /-->' );
		// What an editor might make of the paragraph, which no rule here knows.
		$witness = str_replace( '{"align":"center","fontSize":"large"}', '{"fontSize":"large","style":{"typography":{"textAlign":"center","writingMode":"horizontal-tb"}}}', $pattern );
		$shown   = str_replace( array( '<!-- wp:group -->', '<!-- wp:navigation /-->' ), array( '<!-- wp:group {"metadata":{"patternName":"pb-test/head","name":"Head"}} -->', '<!-- wp:navigation {"ref":' . $menu . '} /-->' ), $witness );
		$with    = array(
			Pattern_Builder_Save_To_Theme::FOLLOWS_MENU  => true,
			Pattern_Builder_Save_To_Theme::FILE_READ     => md5( '<!-- wp:pattern {"slug":"pb-test/head"} /-->' . "\n" ),
			Pattern_Builder_Save_To_Theme::READ_AT       => time(),
			Pattern_Builder_Save_To_Theme::CHANGED_MENUS => array( $menu ),
		);

		$refused = $this->save( $shown, $with );
		$this->assertSame( 409, $refused->get_status() );

		$response = $this->save( $shown, $with + array( Pattern_Builder_Save_To_Theme::WITNESSES => array( 'pb-test/head' => $witness ) ) );
		$this->assertSame( 200, $response->get_status(), $this->said( $response ) );
		$this->assertStringContainsString( '"label":"Shop"', $this->file( 'parts/header.html' ) );
		$this->assertStringNotContainsString( 'wp:pattern', $this->file( 'parts/header.html' ) );
	}

	// The menu WordPress makes.

	/**
	 * A site with a classic menu and no block menu: WordPress makes the block menu when the
	 * editor first shows a Navigation block, which is after it read the template.
	 */
	public function test_the_menu_wordpress_made_for_the_editor_is_nobody_s_change() {
		file_put_contents( $this->theme_dir . '/parts/header.html', "<!-- wp:navigation /-->\n" );
		$read = time() - 60;
		$made = $this->menu( '<!-- wp:navigation-link {"label":"About","url":"https://example.org/about/"} /-->', gmdate( 'Y-m-d H:i:s' ), 'Classic' );
		$with = array(
			Pattern_Builder_Save_To_Theme::READ_AT       => $read,
			Pattern_Builder_Save_To_Theme::FALLBACK_MENU => array( $made ),
		);

		$this->save( '<!-- wp:navigation {"ref":' . $made . '} /-->', $with );
		$this->assertSame( "<!-- wp:navigation /-->\n", $this->file( 'parts/header.html' ) );

		// Once someone has changed it in the editor it is theirs.
		$this->save( '<!-- wp:navigation {"ref":' . $made . '} /-->', $with + array( Pattern_Builder_Save_To_Theme::CHANGED_MENUS => array( $made ) ) );
		$this->assertStringContainsString( '"label":"About"', $this->file( 'parts/header.html' ) );
	}

	// Names.

	/**
	 * A pattern that is one block bound to a source, titled unlike the source: WordPress
	 * 7.2 writes the pattern's title onto the block as it does onto any pattern's block.
	 */
	public function test_a_bound_block_that_is_a_whole_pattern_keeps_its_reference() {
		$slug = get_stylesheet() . '/event-date';
		$own  = '<!-- wp:paragraph {"metadata":{"bindings":{"content":{"source":"core/post-meta","args":{"key":"event_date"}}}}} -->' . "\n<p></p>\n<!-- /wp:paragraph -->";
		$this->register_pattern(
			$slug,
			$own,
			array(
				'title'       => 'Event date',
				'description' => 'The date.',
				'categories'  => array( 'text' ),
			)
		);
		file_put_contents( $this->theme_dir . '/parts/header.html', '<!-- wp:pattern {"slug":"' . $slug . '"} /-->' . "\n" );
		$sent = '<!-- wp:paragraph {"metadata":{"bindings":{"content":{"source":"core/post-meta","args":{"key":"event_date"}}},"patternName":"' . $slug . '","name":"Event date","description":"The date.","categories":["text"]}} -->' . "\n<p></p>\n<!-- /wp:paragraph -->";

		$response = $this->save( $sent, array( Pattern_Builder_Save_To_Theme::WITNESSES => array( $slug => $own ) ) );

		$this->assertSame( '<!-- wp:pattern {"slug":"' . $slug . '"} /-->' . "\n", $this->file( 'parts/header.html' ) );
		$this->assertSame( '', $this->said( $response ) );
	}

	/**
	 * The pattern's own block has a name. One WordPress keeps it, another writes the
	 * pattern's title over it, and either is the pattern; taking the name off is an edit.
	 */
	public function test_clearing_the_name_of_a_pattern_s_own_block_is_a_change() {
		$slug  = get_stylesheet() . '/named';
		$group = '<!-- wp:group {"metadata":{"name":"Hero"},"layout":{"type":"constrained"}} -->' . "\n" . '<div class="wp-block-group"><!-- wp:paragraph -->' . "\n<p>x</p>\n" . '<!-- /wp:paragraph --></div>' . "\n" . '<!-- /wp:group -->';
		$this->register_pattern( $slug, $group, array( 'title' => 'Some pattern' ) );
		$reference = '<!-- wp:pattern {"slug":"' . $slug . '"} /-->' . "\n";
		$with      = array( Pattern_Builder_Save_To_Theme::WITNESSES => array( $slug => $group ) );
		$forms     = array(
			'kept as it is'             => array( $group, true ),
			'the title written over it' => array( str_replace( '{"name":"Hero"}', '{"patternName":"' . $slug . '","name":"Some pattern"}', $group ), true ),
			'cleared'                   => array( str_replace( '"metadata":{"name":"Hero"},', '', $group ), false ),
			'cleared, the mark left'    => array( str_replace( '{"name":"Hero"}', '{"patternName":"' . $slug . '"}', $group ), false ),
			'changed'                   => array( str_replace( '"Hero"', '"Mine"', $group ), false ),
		);

		foreach ( $forms as $form => $case ) {
			file_put_contents( $this->theme_dir . '/parts/header.html', $reference );
			$this->save( $case[0], $with );

			$this->assertSame( $case[1], $reference === $this->file( 'parts/header.html' ), $form );
		}
	}

	// How much the editor may send.

	/**
	 * Past the cap the witnesses are not read, and the pattern is compared with its file.
	 */
	public function test_witnesses_past_the_cap_are_left_unread() {
		$pattern = "<!-- wp:paragraph -->\n<p>A</p>\n<!-- /wp:paragraph -->";
		$this->register_pattern( 'pb-test/placed', $pattern );
		file_put_contents( $this->theme_dir . '/parts/header.html', '<!-- wp:pattern {"slug":"pb-test/placed"} /-->' . "\n" );
		$huge = $pattern . str_repeat( "\n\n<!-- wp:paragraph -->\n<p>padding padding padding</p>\n<!-- /wp:paragraph -->", (int) ( Pattern_Builder_Save_To_Theme::MOST_WITNESS_BYTES / 60 ) );
		$this->assertGreaterThan( Pattern_Builder_Save_To_Theme::MOST_WITNESS_BYTES, strlen( $huge ) );

		$response = $this->save( $pattern, array( Pattern_Builder_Save_To_Theme::WITNESSES => array( 'pb-test/placed' => $huge ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '<!-- wp:pattern {"slug":"pb-test/placed"} /-->' . "\n", $this->file( 'parts/header.html' ) );
	}
}
