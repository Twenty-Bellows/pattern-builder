<?php
/**
 * Save goes to the theme, for styles, over the files of real themes: Twenty Twenty-Five,
 * Twenty Twenty-Four, Twenty Twenty-Three and Ipsum, each with its own style variations.
 *
 * @package PatternBuilder
 */

use TwentyBellows\PatternBuilder\Pattern_Builder_Json_Text;
use TwentyBellows\PatternBuilder\Pattern_Builder_Save_To_Theme;
use TwentyBellows\PatternBuilder\Pattern_Builder_Styles_To_Theme;
use TwentyBellows\PatternBuilder\Pattern_Builder_Theme_Json;

class Test_Styles_To_Theme_Real_Themes extends Pattern_Test_Case {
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
		Pattern_Builder_Theme_Json::forget();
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
	 * The real themes.
	 *
	 * @return array[]
	 */
	public function themes() {
		return array(
			'Twenty Twenty-Five'  => array( 'twentytwentyfive' ),
			'Twenty Twenty-Four'  => array( 'twentytwentyfour' ),
			'Twenty Twenty-Three' => array( 'twentytwentythree' ),
			'Ipsum'               => array( 'ipsum' ),
		);
	}

	/**
	 * Give the active theme a real theme's theme.json and style variations.
	 *
	 * @param string $theme A folder of the fixtures.
	 */
	private function become( $theme ) {
		$source = __DIR__ . '/fixtures/themes/' . $theme;
		$files  = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $source, FilesystemIterator::SKIP_DOTS ) );

		foreach ( $files as $file ) {
			$target = $this->theme_dir . substr( $file->getPathname(), strlen( $source ) );
			wp_mkdir_p( dirname( $target ) );
			copy( $file->getPathname(), $target );
		}
		Pattern_Builder_Theme_Json::forget();
	}

	/**
	 * Every JSON file of the active theme, as it is on disk.
	 *
	 * @return string[] path inside the theme => text
	 */
	private function files() {
		clearstatcache();
		$found = array();
		$files = new RegexIterator( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $this->theme_dir, FilesystemIterator::SKIP_DOTS ) ), '/\.json$/' );
		foreach ( $files as $file ) {
			$found[ substr( $file->getPathname(), strlen( $this->theme_dir ) + 1 ) ] = file_get_contents( $file->getPathname() );
		}
		ksort( $found );

		return $found;
	}

	/**
	 * The files that differ between two readings of the theme.
	 *
	 * @param string[] $before What `files()` returned.
	 * @return string[] Paths inside the theme.
	 */
	private function changed( $before ) {
		return array_keys( array_diff_assoc( $this->files(), $before ) );
	}

	/**
	 * The Global Styles post of the active theme.
	 *
	 * @return int
	 */
	private function post_id() {
		return (int) WP_Theme_JSON_Resolver::get_user_global_styles_post_id();
	}

	/**
	 * What the site keeps as its Global Styles.
	 *
	 * @return array
	 */
	private function kept() {
		clean_post_cache( $this->post_id() );

		return json_decode( get_post( $this->post_id() )->post_content, true );
	}

	/**
	 * Save Global Styles the way the Site Editor does.
	 *
	 * @param array       $body    { settings, styles }.
	 * @param string|null $chosen  The variation the editor says was chosen, or null.
	 * @param array       $headers Other headers.
	 * @return array { status, path, notes }
	 */
	private function save( $body, $chosen = null, $headers = array() ) {
		Pattern_Builder_Theme_Json::forget();
		$request = new WP_REST_Request( 'PUT', '/wp/v2/global-styles/' . $this->post_id() );
		$request->set_header( 'X-Pattern-Builder-Styles-Base', Pattern_Builder_Styles_To_Theme::base_token() );
		if ( null !== $chosen ) {
			$request->set_header( 'X-Pattern-Builder-Style-Variation', rawurlencode( $chosen ) );
		}
		foreach ( $headers as $name => $value ) {
			$request->set_header( $name, $value );
		}
		$request->set_param( 'settings', isset( $body['settings'] ) ? $body['settings'] : array() );
		$request->set_param( 'styles', isset( $body['styles'] ) ? $body['styles'] : array() );

		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();
		$saved    = isset( $data[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ] ) ? $data[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ] : array();

		return array(
			'status' => $response->get_status(),
			'path'   => isset( $saved['path'] ) ? $saved['path'] : '',
			'notes'  => isset( $saved['notes'] ) ? $saved['notes'] : array(),
		);
	}

	/**
	 * What a visitor gets: the front end's styles.
	 *
	 * @return string
	 */
	private function front_end() {
		Pattern_Builder_Theme_Json::forget();

		return wp_get_global_stylesheet() . wp_get_global_stylesheet( array( 'custom-css' ) );
	}

	/**
	 * The front end WordPress's own save of some styles would give, with the site's styles
	 * put back as they were afterwards.
	 *
	 * @param array $body { settings, styles }.
	 * @return string
	 */
	private function core_would( $body ) {
		$stood = get_post( $this->post_id() )->post_content;

		Pattern_Builder_Save_To_Theme::set_enabled( false );
		$this->assertSame( 200, $this->save( $body )['status'] );
		$front_end = $this->front_end();
		Pattern_Builder_Save_To_Theme::set_enabled( true );

		wp_update_post(
			wp_slash(
				array(
					'ID'           => $this->post_id(),
					'post_content' => $stood,
				)
			)
		);
		clean_post_cache( $this->post_id() );

		return $front_end;
	}

	/**
	 * The theme's own styles as the editor is handed them.
	 *
	 * @return array { settings, styles }
	 */
	private function handed() {
		Pattern_Builder_Theme_Json::forget();

		return rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/wp/v2/global-styles/themes/' . get_stylesheet() ) )->get_data();
	}

	/**
	 * A style variation of the theme's as the editor is handed it.
	 *
	 * @param string $title Its title.
	 * @param string $file  Its file inside the theme, where two variations share a title;
	 *                      the first of that title without one.
	 * @return array { settings, styles }
	 */
	private function variation( $title, $file = '' ) {
		Pattern_Builder_Theme_Json::forget();
		$raw = '' === $file ? null : json_decode( file_get_contents( $this->theme_dir . '/' . $file ), true );

		foreach ( WP_Theme_JSON_Resolver::get_style_variations() as $variation ) {
			$as_core    = null === $raw ? array() : ( new WP_Theme_JSON( $raw ) )->get_raw_data();
			$same_parts = null === $raw || ( Pattern_Builder_Json_Text::same( isset( $as_core['settings'] ) ? $as_core['settings'] : array(), isset( $variation['settings'] ) ? $variation['settings'] : array() ) && Pattern_Builder_Json_Text::same( isset( $as_core['styles'] ) ? $as_core['styles'] : array(), isset( $variation['styles'] ) ? $variation['styles'] : array() ) );
			if ( $title === $variation['title'] && $same_parts ) {
				return array(
					'settings' => isset( $variation['settings'] ) ? $variation['settings'] : array(),
					'styles'   => isset( $variation['styles'] ) ? $variation['styles'] : array(),
				);
			}
		}

		$this->fail( "No variation {$title}." );
	}

	/**
	 * The slug of every preset a file holds, by where it is.
	 *
	 * @param string $text A theme.json.
	 * @return string[]
	 */
	private function presets( $text ) {
		$data  = json_decode( $text, true );
		$slugs = array();
		foreach ( array( array( 'color', 'palette' ), array( 'color', 'gradients' ), array( 'typography', 'fontSizes' ), array( 'typography', 'fontFamilies' ), array( 'spacing', 'spacingSizes' ) ) as $path ) {
			foreach ( (array) _wp_array_get( $data, array_merge( array( 'settings' ), $path ), array() ) as $entry ) {
				$slugs[] = implode( '.', $path ) . ':' . $entry['slug'];
			}
		}

		return $slugs;
	}

	/**
	 * @dataProvider themes
	 *
	 * @param string $theme A real theme.
	 */
	public function test_one_color_changed_on_the_themes_own_styles_goes_into_theme_json( $theme ) {
		$this->become( $theme );
		$before  = $this->files();
		$palette = $this->handed()['settings']['color']['palette']['theme'];

		$palette[1]['color'] = '#123456';
		$body                = array( 'settings' => array( 'color' => array( 'palette' => array( 'theme' => $palette ) ) ) );
		$core                = $this->core_would( $body );
		$saved               = $this->save( $body );

		$this->assertSame( 'theme.json', $saved['path'] );
		$this->assertSame( array(), $saved['notes'] );
		$this->assertSame( array( 'theme.json' ), $this->changed( $before ) );
		$this->assertSame( $this->presets( $before['theme.json'] ), $this->presets( $this->files()['theme.json'] ) );
		$this->assertArrayNotHasKey( 'settings', $this->kept() );
		$this->assertSame( $core, $this->front_end() );

		// One line of the file changed.
		$this->assertCount( 1, array_diff( explode( "\n", $before['theme.json'] ), explode( "\n", $this->files()['theme.json'] ) ) );
	}

	/**
	 * Where a file sets a value, lists apart: every path that ends in something other than an
	 * object.
	 *
	 * @param array  $tree A file's data.
	 * @param string $path The path so far.
	 * @return string[]
	 */
	private function paths( $tree, $path = '' ) {
		$paths = array();
		foreach ( $tree as $key => $value ) {
			if ( is_array( $value ) && $value && ! array_is_list( $value ) ) {
				$paths = array_merge( $paths, $this->paths( $value, $path . '/' . $key ) );
			} else {
				$paths[] = $path . '/' . $key;
			}
		}

		return $paths;
	}

	/**
	 * What the editor is told Save to theme would write, with the site's styles.
	 *
	 * @return array|null
	 */
	private function unsaved() {
		Pattern_Builder_Theme_Json::forget();
		$request = new WP_REST_Request( 'GET', '/wp/v2/global-styles/' . $this->post_id() );
		$request->set_param( 'context', 'edit' );
		$data = rest_get_server()->dispatch( $request )->get_data();

		$this->assertArrayHasKey( Pattern_Builder_Styles_To_Theme::STATE_FIELD, $data );
		$this->assertSame( $data[ Pattern_Builder_Styles_To_Theme::STATE_FIELD ]['unsaved'], Pattern_Builder_Save_To_Theme::client_state()['stylesToSave'] );

		return $data[ Pattern_Builder_Styles_To_Theme::STATE_FIELD ]['unsaved'];
	}

	/**
	 * @dataProvider themes
	 *
	 * @param string $theme A real theme.
	 */
	public function test_a_session_of_assorted_changes_goes_into_theme_json( $theme ) {
		$this->become( $theme );
		$before = $this->files();
		$handed = $this->handed()['settings'];

		$palette             = $handed['color']['palette']['theme'];
		$palette[0]['color'] = '#0a0b0c';
		$body                = array(
			'settings' => array(
				'color'      => array(
					'palette' => array(
						'theme'  => $palette,
						'custom' => array(
							array(
								'slug'  => 'custom-brand',
								'color' => '#bada55',
								'name'  => 'Brand',
							),
						),
					),
				),
				'typography' => array(
					'fontSizes' => array(
						'custom' => array(
							array(
								'slug' => 'custom-huge',
								'size' => '7rem',
								'name' => 'Huge',
							),
						),
					),
				),
				'layout'     => array( 'contentSize' => '777px' ),
			),
			'styles'   => array(
				'color'      => array( 'text' => 'var(--wp--preset--color--custom-brand)' ),
				'typography' => array( 'lineHeight' => '1.77' ),
				'spacing'    => array( 'blockGap' => '1.7rem' ),
				'elements'   => array( 'link' => array( 'color' => array( 'text' => '#770077' ) ) ),
				'blocks'     => array( 'core/quote' => array( 'border' => array( 'radius' => '7px' ) ) ),
			),
		);

		$core  = $this->core_would( $body );
		$saved = $this->save( $body );

		$this->assertSame( 'theme.json', $saved['path'] );
		$this->assertSame( array(), $saved['notes'] );
		$this->assertSame( array( 'theme.json' ), $this->changed( $before ) );
		$this->assertSame( array(), array_diff( $this->presets( $before['theme.json'] ), $this->presets( $this->files()['theme.json'] ) ), 'A preset of the theme’s was removed.' );
		$this->assertSame( array(), array_diff( $this->paths( json_decode( $before['theme.json'], true ) ), $this->paths( json_decode( $this->files()['theme.json'], true ) ) ), 'Something the file set is gone from it.' );
		$this->assertSame(
			array(
				'isGlobalStylesUserThemeJSON' => true,
				'version'                     => WP_Theme_JSON::LATEST_SCHEMA,
			),
			$this->kept()
		);
		$this->assertSame( $core, $this->front_end() );
	}

	/**
	 * Twenty Twenty-Five's presets of colors and of typography.
	 *
	 * @return array[]
	 */
	public function presets_of_twenty_twenty_five() {
		$presets = array();
		foreach ( glob( __DIR__ . '/fixtures/themes/twentytwentyfive/styles/{colors,typography}/*.json', GLOB_BRACE ) as $file ) {
			$data                                            = json_decode( file_get_contents( $file ), true );
			$presets[ basename( dirname( $file ) ) . '/' . $data['title'] ] = array( $data['title'], basename( dirname( $file ) ), 'styles/' . basename( dirname( $file ) ) . '/' . basename( $file ) );
		}

		return $presets;
	}

	/**
	 * @dataProvider presets_of_twenty_twenty_five
	 *
	 * @param string $title The preset's title.
	 * @param string $kind  "colors" or "typography".
	 * @param string $file  Its file inside the theme.
	 */
	public function test_a_preset_of_colors_or_typography_is_written_or_only_its_list_is_kept( $title, $kind, $file ) {
		$this->become( 'twentytwentyfive' );
		$before = $this->files();
		$titles = wp_list_pluck( WP_Theme_JSON_Resolver::get_style_variations(), 'title' );
		$preset = $this->variation( $title, $file );

		$core  = $this->core_would( $preset );
		$saved = $this->save( $preset, '' );

		$this->assertSame( 200, $saved['status'] );
		$this->assertSame( 'theme.json', $saved['path'] );
		$this->assertSame( array( 'theme.json' ), $this->changed( $before ) );
		$this->assertSame( array(), array_diff( $this->presets( $before['theme.json'] ), $this->presets( $this->files()['theme.json'] ) ), 'A preset of the theme’s was removed.' );
		$this->assertSame( $core, $this->front_end() );

		// What stays on the site is a list of presets and nothing else, and the note names this preset alone.
		$kept = $this->kept();
		$this->assertArrayNotHasKey( 'styles', $kept );
		if ( isset( $kept['settings'] ) ) {
			$this->assertSame( array( 'typography' => array( 'fontFamilies' => array( 'theme' => $preset['settings']['typography']['fontFamilies']['theme'] ) ) ), $kept['settings'] );
			$this->assertCount( 1, $saved['notes'] );
			$this->assertStringContainsString( '“' . $title . '”', $saved['notes'][0] );
			foreach ( array_diff( $titles, array( $title ) ) as $other ) {
				$this->assertStringNotContainsString( '“' . $other . '”', $saved['notes'][0] );
			}
		} else {
			$this->assertSame( array(), $saved['notes'] );
		}
		$this->assertSame( 'colors' === $kind, ! isset( $kept['settings'] ), 'A preset of colors is written whole; one of typography keeps its font families on the site.' );

		// The next change, to something else, is written like any other.
		$next                                              = array(
			'settings' => isset( $kept['settings'] ) ? $kept['settings'] : array(),
			'styles'   => array( 'elements' => array( 'link' => array( 'color' => array( 'text' => '#770077' ) ) ) ),
		);
		$core  = $this->core_would( $next );
		$again = $this->save( $next );

		$this->assertSame( 'theme.json', $again['path'] );
		$this->assertSame( array(), $again['notes'] );
		$this->assertSame( '#770077', json_decode( $this->files()['theme.json'], true )['styles']['elements']['link']['color']['text'] );
		$this->assertSame( $core, $this->front_end() );
		$this->assertSame( array( 'theme.json' ), $this->changed( $before ) );
	}

	public function test_a_variation_chosen_and_changed_is_its_file_in_this_session_and_the_ones_after() {
		$this->become( 'twentytwentyfive' );
		$before  = $this->files();
		$evening = $this->variation( 'Evening', 'styles/01-evening.json' );

		$edited                                  = $evening;
		$edited['styles']['color']['text']       = '#fefefe';
		$edited['settings']['color']['palette']['theme'][1]['color'] = '#EFEFEF';

		$core  = $this->core_would( $edited );
		$saved = $this->save( $edited, 'Evening' );

		$this->assertSame( 'styles/01-evening.json', $saved['path'] );
		$this->assertSame( array( 'styles/01-evening.json' ), $this->changed( $before ) );
		$this->assertSame( $core, $this->front_end() );
		$this->assertCount( 2, array_diff( explode( "\n", $before['styles/01-evening.json'] ), explode( "\n", $this->files()['styles/01-evening.json'] ) ) );

		// A later session says nothing of which variation: the site's styles hold it whole.
		$later                                         = $this->kept();
		$later['styles']['typography']['lineHeight']   = '1.9';
		$core                                          = $this->core_would( $later );
		$saved                                         = $this->save( $later );
		$this->assertSame( 'styles/01-evening.json', $saved['path'] );
		$this->assertSame( array( 'styles/01-evening.json' ), $this->changed( $before ) );
		$this->assertSame( $core, $this->front_end() );

		// And with a font from the library, which stays on the site, it is still the variation's.
		$font   = array(
			'slug'       => 'uploaded',
			'name'       => 'Uploaded',
			'fontFamily' => 'Uploaded, serif',
			'fontFace'   => array(
				array(
					'fontFamily' => 'Uploaded',
					'src'        => wp_get_upload_dir()['baseurl'] . '/fonts/uploaded.woff2',
				),
			),
		);
		$fonted = $this->kept();
		$fonted['settings']['typography']['fontFamilies']['custom'] = array( $font );
		$this->save( $fonted );
		$this->assertSame( array( $font ), $this->kept()['settings']['typography']['fontFamilies']['custom'] );

		foreach ( array( '#101010', '#111111' ) as $color ) {
			$session                                  = $this->kept();
			$session['styles']['color']['background'] = $color;
			$core                                     = $this->core_would( $session );
			$saved                                    = $this->save( $session );

			$this->assertSame( 'styles/01-evening.json', $saved['path'] );
			$this->assertSame( $color, json_decode( $this->files()['styles/01-evening.json'], true )['styles']['color']['background'] );
			$this->assertSame( array( 'styles/01-evening.json' ), $this->changed( $before ) );
			$this->assertSame( array( $font ), $this->kept()['settings']['typography']['fontFamilies']['custom'] );
			$this->assertSame( $core, $this->front_end() );
		}
	}

	/**
	 * A site that chose Evening and changed it before saves went to the theme.
	 *
	 * @return array { settings, styles } as the site holds them.
	 */
	private function evening_from_before() {
		$this->become( 'twentytwentyfive' );
		$evening                                 = $this->variation( 'Evening', 'styles/01-evening.json' );
		$evening['styles']['color']['text']      = '#dddddd';

		Pattern_Builder_Save_To_Theme::set_enabled( false );
		$this->save( $evening );
		Pattern_Builder_Save_To_Theme::set_enabled( true );

		return $evening;
	}

	public function test_what_a_site_held_before_stays_untouched_and_a_new_change_is_written() {
		$stood  = $this->evening_from_before();
		$before = $this->files();
		$post   = $this->kept();

		$edited                                           = $stood;
		$edited['styles']['elements']['h1']['typography'] = array( 'fontSize' => '6rem' );
		$core                                             = $this->core_would( $edited );
		$saved                                            = $this->save( $edited );

		$this->assertSame( 'theme.json', $saved['path'] );
		$this->assertSame( array( 'theme.json' ), $this->changed( $before ) );
		$this->assertSame( $this->presets( $before['theme.json'] ), $this->presets( $this->files()['theme.json'] ) );
		$this->assertSame( '6rem', json_decode( $this->files()['theme.json'], true )['styles']['elements']['h1']['typography']['fontSize'] );
		// Nothing Evening carries went into theme.json: its colors are still the site's alone.
		$this->assertStringNotContainsString( '#dddddd', $this->files()['theme.json'] );
		$this->assertSame( json_decode( $before['theme.json'], true )['settings']['color'], json_decode( $this->files()['theme.json'], true )['settings']['color'] );
		$this->assertSame( $post['settings'], $this->kept()['settings'] );
		$this->assertSame( '#dddddd', $this->kept()['styles']['color']['text'] );
		$this->assertSame( $core, $this->front_end() );
	}

	public function test_save_to_theme_writes_what_the_site_held_and_removes_nothing() {
		$stood  = $this->evening_from_before();
		$before = $this->files();
		$front  = $this->front_end();

		$saved = $this->save( $stood, null, array( 'X-Pattern-Builder-Save-To-Theme' => '1' ) );

		$this->assertSame( 200, $saved['status'] );
		$this->assertSame( 'theme.json', $saved['path'] );
		$this->assertSame( array( 'theme.json' ), $this->changed( $before ) );
		$this->assertSame( array(), array_diff( $this->presets( $before['theme.json'] ), $this->presets( $this->files()['theme.json'] ) ), 'A preset of the theme’s was removed.' );
		$this->assertSame( '#dddddd', json_decode( $this->files()['theme.json'], true )['styles']['color']['text'] );
		$this->assertArrayNotHasKey( 'styles', $this->kept() );
		$this->assertSame( $front, $this->front_end() );
	}

	public function test_reset_empties_the_sites_styles_and_writes_no_file() {
		$this->evening_from_before();
		$before = $this->files();

		// What WordPress's own Reset styles leaves to be saved, from the editor that did it.
		$saved = $this->save( array(), '' );

		$this->assertSame( 200, $saved['status'] );
		$this->assertSame( '', $saved['path'] );
		$this->assertSame( array(), $this->changed( $before ) );
		$this->assertSame(
			array(
				'isGlobalStylesUserThemeJSON' => true,
				'version'                     => WP_Theme_JSON::LATEST_SCHEMA,
			),
			$this->kept()
		);
	}

	public function test_nothing_is_said_of_a_font_from_the_library_on_the_themes_own_styles() {
		$this->become( 'twentytwentyfive' );
		$before = $this->files();
		$font   = array(
			'slug'       => 'uploaded',
			'name'       => 'Uploaded',
			'fontFamily' => 'Uploaded, serif',
			'fontFace'   => array(
				array(
					'fontFamily' => 'Uploaded',
					'src'        => wp_get_upload_dir()['baseurl'] . '/fonts/uploaded.woff2',
				),
			),
		);

		$saved = $this->save( array( 'settings' => array( 'typography' => array( 'fontFamilies' => array( 'custom' => array( $font ) ) ) ) ) );

		// Nothing uses the font, so it stays without a word (piece 13), and Save to theme has nothing to write of it.
		$this->assertCount( 0, $saved['notes'] );
		$this->assertSame( array( $font ), $this->kept()['settings']['typography']['fontFamilies']['custom'] );
		$this->assertNull( $this->unsaved() );
		$this->assertSame( array(), $this->changed( $before ) );
	}

	public function test_nothing_is_said_of_the_list_a_preset_of_typography_leaves_on_the_site() {
		$this->become( 'twentytwentyfive' );
		$preset = $this->variation( 'Beiruti & Literata' );

		$saved = $this->save( $preset, '' );
		$files = $this->files();

		$this->assertCount( 1, $saved['notes'] );
		$this->assertArrayHasKey( 'theme', $this->kept()['settings']['typography']['fontFamilies'] );
		$this->assertNull( $this->unsaved() );
		$this->assertSame( array(), $this->changed( $files ) );
	}

	public function test_nothing_is_said_of_a_preset_of_the_themes_deleted_before_saves_went_to_the_theme() {
		$this->become( 'twentytwentyfive' );
		$before  = $this->files();
		$palette = $this->handed()['settings']['color']['palette']['theme'];
		array_pop( $palette );

		Pattern_Builder_Save_To_Theme::set_enabled( false );
		$this->save( array( 'settings' => array( 'color' => array( 'palette' => array( 'theme' => $palette ) ) ) ) );
		Pattern_Builder_Save_To_Theme::set_enabled( true );

		$this->assertNull( $this->unsaved() );
		$this->assertSame( array(), $this->changed( $before ) );
	}

	public function test_what_save_to_theme_would_write_is_said_with_its_file_until_it_is_written() {
		$this->become( 'twentytwentyfive' );
		$before = $this->files();
		$this->assertNull( $this->unsaved() );

		$tweak = array( 'styles' => array( 'color' => array( 'text' => '#123456' ) ) );
		Pattern_Builder_Save_To_Theme::set_enabled( false );
		$this->save( $tweak );
		$request = new WP_REST_Request( 'GET', '/wp/v2/global-styles/' . $this->post_id() );
		$this->assertArrayNotHasKey( Pattern_Builder_Styles_To_Theme::STATE_FIELD, rest_get_server()->dispatch( $request )->get_data(), 'With the switch off nothing is said.' );
		Pattern_Builder_Save_To_Theme::set_enabled( true );

		$this->assertSame(
			array(
				'path'     => 'theme.json',
				'buildsOn' => '',
			),
			$this->unsaved()
		);
		$this->assertSame( array(), $this->changed( $before ), 'Asking wrote a file.' );

		$this->save( $tweak, null, array( 'X-Pattern-Builder-Save-To-Theme' => '1' ) );
		$this->assertSame( array( 'theme.json' ), $this->changed( $before ) );
		$this->assertNull( $this->unsaved() );
	}

	public function test_styles_that_hold_a_variations_lists_are_said_to_build_on_it() {
		$this->evening_from_before();
		$before = $this->files();

		$this->assertSame(
			array(
				'path'     => 'theme.json',
				'buildsOn' => 'Evening',
			),
			$this->unsaved()
		);

		// Choosing the variation again is the other way: its file takes the change, and nothing is left to say.
		$evening                            = $this->variation( 'Evening', 'styles/01-evening.json' );
		$evening['styles']['color']['text'] = '#dddddd';
		$saved                              = $this->save( $evening, 'Evening' );

		$this->assertSame( 'styles/01-evening.json', $saved['path'] );
		$this->assertSame( array( 'styles/01-evening.json' ), $this->changed( $before ) );
		$this->assertNull( $this->unsaved() );
	}

	public function test_a_variation_chosen_whole_before_is_nothing_to_save() {
		$this->become( 'twentytwentyfive' );

		Pattern_Builder_Save_To_Theme::set_enabled( false );
		$this->save( $this->variation( 'Evening', 'styles/01-evening.json' ) );
		Pattern_Builder_Save_To_Theme::set_enabled( true );

		$this->assertNull( $this->unsaved() );
	}

	public function test_asking_what_would_be_written_copies_no_background_image() {
		$this->become( 'twentytwentyfive' );
		$uploads = wp_get_upload_dir();
		wp_mkdir_p( $uploads['basedir'] . '/pb-styles' );
		copy( dirname( __DIR__ ) . '/e2e/fixtures/create-theme-pattern-photo.png', $uploads['basedir'] . '/pb-styles/backdrop.png' );

		Pattern_Builder_Save_To_Theme::set_enabled( false );
		$this->save( array( 'styles' => array( 'background' => array( 'backgroundImage' => array( 'url' => $uploads['baseurl'] . '/pb-styles/backdrop.png' ) ) ) ) );
		Pattern_Builder_Save_To_Theme::set_enabled( true );

		$unsaved = $this->unsaved();
		unlink( $uploads['basedir'] . '/pb-styles/backdrop.png' );

		$this->assertSame( 'theme.json', $unsaved['path'] );
		$this->assertFileDoesNotExist( $this->theme_dir . '/assets/images/backdrop.png' );
	}

	public function test_a_preset_of_colors_chosen_over_a_variation_goes_into_its_file_and_the_save_says_so() {
		$this->become( 'twentytwentyfive' );
		$before  = $this->files();
		$evening = $this->variation( 'Evening', 'styles/01-evening.json' );
		$this->assertSame( '', $this->save( $evening, 'Evening' )['path'] );

		$noon                                          = $this->variation( 'Noon' );
		$picked                                        = array_replace_recursive( $evening, $noon );
		$picked['settings']['color']['palette']['theme'] = $noon['settings']['color']['palette']['theme'];

		$core  = $this->core_would( $picked );
		$saved = $this->save( $picked, 'Evening' );

		$this->assertSame( 'styles/01-evening.json', $saved['path'] );
		$this->assertSame( array( 'styles/01-evening.json' ), $this->changed( $before ) );
		$this->assertContains( 'The colors of “Noon” were saved into “Evening” · styles/01-evening.json.', $saved['notes'] );
		$this->assertSame( $core, $this->front_end() );
	}
}
