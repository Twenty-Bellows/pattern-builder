<?php
/**
 * Save goes to the theme, for fonts: a font the site's styles use from the Font Library is
 * copied into the theme by the Site Editor's Save of Global Styles.
 *
 * The fonts in `fixtures/fonts/` were drawn for these tests (every glyph a rectangle), so
 * they are real font files WordPress accepts and carry nobody's licence.
 *
 * @package PatternBuilder
 */

use TwentyBellows\PatternBuilder\Pattern_Builder_Fonts_To_Theme;
use TwentyBellows\PatternBuilder\Pattern_Builder_Save_To_Theme;
use TwentyBellows\PatternBuilder\Pattern_Builder_Styles_To_Theme;
use TwentyBellows\PatternBuilder\Pattern_Builder_Theme_Json;

class Test_Fonts_To_Theme extends Pattern_Test_Case {
	/**
	 * The active theme's directory.
	 *
	 * @var string
	 */
	private $theme_dir = '';

	/**
	 * The folder standing in for the site's fonts folder.
	 *
	 * @var string
	 */
	private $fonts_dir = '';

	/**
	 * The requests a save made to other servers.
	 *
	 * @var string[]
	 */
	private $fetched = array();

	/**
	 * Whether saves are the editor's, which says what it read the theme's styles from.
	 *
	 * @var bool
	 */
	private $as_the_editor = true;

	/**
	 * A theme.json written by hand: two spaces and an inline list.
	 */
	const THEME_JSON = <<<'JSON'
{
  "version": 3,
  "settings": {
    "color": {
      "palette": [
        { "slug": "base", "color": "#ffffff", "name": "Base" }
      ]
    }
  },
  "styles": {
    "color": { "background": "var(--wp--preset--color--base)" }
  }
}
JSON;

	/**
	 * A theme.json whose theme already carries the family, at two weights.
	 */
	const THEME_JSON_WITH_FAMILY = <<<'JSON'
{
  "version": 3,
  "settings": {
    "typography": {
      "fontFamilies": [
        {
          "name": "PB Test",
          "slug": "pb-test",
          "fontFamily": "\"PB Test\", sans-serif",
          "fontFace": [
            { "fontFamily": "PB Test", "fontWeight": "400", "fontStyle": "normal", "src": [ "file:./assets/fonts/pb-test-400-normal.woff2" ] },
            { "fontFamily": "PB Test", "fontWeight": "300", "fontStyle": "italic", "src": [ "file:./assets/fonts/pb-test-300-italic.woff2" ] }
          ]
        }
      ]
    }
  },
  "styles": {
    "typography": { "fontFamily": "var(--wp--preset--font-family--pb-test)" }
  }
}
JSON;

	/**
	 * A theme.json with two families of its own, the first with two faces.
	 */
	const THEME_JSON_WITH_TWO = <<<'JSON'
{
  "version": 3,
  "settings": {
    "spacing": { "units": [ "px", "em", "rem" ] },
    "typography": {
      "fontFamilies": [
        {
          "name": "Alpha",
          "slug": "alpha",
          "fontFamily": "Alpha, sans-serif",
          "fontFace": [
            { "fontFamily": "Alpha", "fontWeight": "400", "fontStyle": "normal", "src": [ "file:./assets/fonts/alpha-400-normal.woff2" ] },
            { "fontFamily": "Alpha", "fontWeight": "700", "fontStyle": "normal", "src": [ "file:./assets/fonts/alpha-700-normal.woff2" ] }
          ]
        },
        {
          "name": "Beta",
          "slug": "beta",
          "fontFamily": "Beta, serif",
          "fontFace": [
            { "fontFamily": "Beta", "fontWeight": "400", "fontStyle": "normal", "src": [ "file:./assets/fonts/beta-400-normal.woff2" ] }
          ]
        }
      ]
    }
  },
  "styles": {
    "typography": { "fontFamily": "var(--wp--preset--font-family--alpha)" }
  }
}
JSON;

	/**
	 * Styles that give the test's family to the site.
	 */
	const USES_IT = array( 'typography' => array( 'fontFamily' => 'var(--wp--preset--font-family--pb-test)' ) );

	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->theme_dir = $this->use_a_template_theme();
		file_put_contents( $this->theme_dir . '/theme.json', self::THEME_JSON );

		$this->fonts_dir = get_temp_dir() . 'pb-fonts-to-theme-' . wp_generate_password( 8, false ) . '/fonts';
		mkdir( $this->fonts_dir, 0777, true );
		$this->fetched       = array();
		$this->as_the_editor = true;

		add_filter( 'font_dir', array( $this, 'font_dir' ) );
		add_filter( 'pre_http_request', array( $this, 'no_fetching' ), 10, 3 );
		add_filter( 'filesystem_method', array( $this, 'direct' ) );
		unset( $GLOBALS['wp_filesystem'] );
		Pattern_Builder_Save_To_Theme::set_enabled( true );
		Pattern_Builder_Theme_Json::forget();
	}

	public function tear_down() {
		remove_filter( 'font_dir', array( $this, 'font_dir' ) );
		remove_filter( 'pre_http_request', array( $this, 'no_fetching' ), 10 );
		remove_filter( 'filesystem_method', array( $this, 'direct' ) );
		remove_filter( 'map_meta_cap', array( $this, 'no_unfiltered_html' ), 10 );
		remove_filter( 'file_mod_allowed', '__return_false' );
		remove_filter( 'wp_insert_post_empty_content', array( $this, 'refuse_the_post' ), 10 );
		delete_option( Pattern_Builder_Save_To_Theme::OPTION );
		unset( $GLOBALS['wp_filesystem'] );
		kses_remove_filters();

		$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( dirname( $this->fonts_dir ), FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $files as $file ) {
			$file->isDir() && ! $file->isLink() ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() );
		}
		rmdir( dirname( $this->fonts_dir ) );

		Pattern_Builder_Theme_Json::forget();
		parent::tear_down();
	}

	/**
	 * The `font_dir` filter: the site's fonts folder is one this test owns, at the address
	 * WordPress gives it.
	 *
	 * @param array $dir The fonts folder.
	 * @return array
	 */
	public function font_dir( $dir ) {
		$dir['path']    = $this->fonts_dir;
		$dir['basedir'] = $this->fonts_dir;

		return $dir;
	}

	/**
	 * The `pre_http_request` filter: a save fetches nothing, and a request it makes is
	 * recorded and refused.
	 *
	 * @param mixed  $preempt The answer so far.
	 * @param array  $args    The request's arguments.
	 * @param string $url     The address asked for.
	 * @return WP_Error
	 */
	public function no_fetching( $preempt, $args, $url ) {
		$this->fetched[] = $url;

		return new WP_Error( 'no_fetching', 'A save fetches nothing.' );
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
	 * The `map_meta_cap` filter that makes everyone a person who may not post unfiltered
	 * HTML, as a site administrator on a multisite network is.
	 *
	 * @param string[] $caps The capabilities needed.
	 * @param string   $cap  The capability asked about.
	 * @return string[]
	 */
	public function no_unfiltered_html( $caps, $cap ) {
		return in_array( $cap, array( 'unfiltered_html', 'edit_css' ), true ) ? array( 'do_not_allow' ) : $caps;
	}

	/**
	 * The `wp_insert_post_empty_content` filter that makes the Global Styles post fail to save.
	 *
	 * @return bool
	 */
	public function refuse_the_post() {
		return true;
	}

	/**
	 * The address of a file in the site's fonts folder.
	 *
	 * @param string $name The file's name.
	 * @return string
	 */
	private function font_url( $name ) {
		return wp_get_font_dir()['baseurl'] . '/' . $name;
	}

	/**
	 * A fixture font's bytes.
	 *
	 * @param string $fixture A file in `fixtures/fonts/`.
	 * @return string
	 */
	private function fixture( $fixture ) {
		return file_get_contents( __DIR__ . '/fixtures/fonts/' . $fixture );
	}

	/**
	 * Installs a family in the Font Library as WordPress does: a `wp_font_family` post, a
	 * `wp_font_face` post for each face, and each face's file in the fonts folder.
	 *
	 * @param array[] $faces Each { fixture file, name in the fonts folder, fontWeight, fontStyle }.
	 * @param string  $slug  The family's slug.
	 * @param string  $name  The family's name.
	 * @return array The family as Global Styles hold it once every face is activated.
	 */
	private function install( $faces, $slug = 'pb-test', $name = 'PB Test' ) {
		$family = array(
			'name'       => $name,
			'slug'       => $slug,
			'fontFamily' => '"' . $name . '", sans-serif',
		);

		$family_id = wp_insert_post(
			array(
				'post_type'    => 'wp_font_family',
				'post_status'  => 'publish',
				'post_title'   => $name,
				'post_name'    => $slug,
				'post_content' => wp_json_encode( $family ),
			)
		);

		$family['fontFace'] = array();
		foreach ( $faces as $face ) {
			list( $fixture, $file, $weight, $style ) = $face;
			copy( __DIR__ . '/fixtures/fonts/' . $fixture, $this->fonts_dir . '/' . $file );

			$settings = array(
				'fontFamily' => $name,
				'fontWeight' => $weight,
				'fontStyle'  => $style,
				'src'        => $this->font_url( $file ),
			);
			$face_id  = wp_insert_post(
				array(
					'post_type'    => 'wp_font_face',
					'post_status'  => 'publish',
					'post_parent'  => $family_id,
					'post_title'   => $file,
					'post_content' => wp_json_encode( $settings ),
				)
			);
			add_post_meta( $face_id, '_wp_font_face_file', $file );

			$family['fontFace'][] = $settings;
		}

		return $family;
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
	 * Save Global Styles the way the Site Editor does, with font families the person
	 * activated.
	 *
	 * @param array[]    $families The families under the site's own origin.
	 * @param array|null $styles   The styles saved with them; null for ones that give the
	 *                             test's family to the site.
	 * @param array      $theme    The theme's families as the person left them, when they changed.
	 * @return WP_REST_Response
	 */
	private function save( $families, $styles = null, $theme = null ) {
		$styles = null === $styles ? self::USES_IT : $styles;

		$origins = array( 'custom' => $families );
		if ( null !== $theme ) {
			$origins['theme'] = $theme;
		}

		$request = $this->editors_request();
		$request->set_param( 'settings', array( 'typography' => array( 'fontFamilies' => $origins ) ) );
		$request->set_param( 'styles', $styles );

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * A save of Global Styles that says which of the theme's styles it was made over, as the
	 * editor's does.
	 *
	 * @param string|null $claim The style variation the editor says the save is of.
	 * @param bool        $all   Whether the save is Save to theme's, of everything.
	 * @return WP_REST_Request
	 */
	private function editors_request( $claim = null, $all = false ) {
		Pattern_Builder_Theme_Json::forget();
		$request = new WP_REST_Request( 'PUT', '/wp/v2/global-styles/' . $this->post_id() );
		if ( $this->as_the_editor ) {
			$request->set_header( 'X-Pattern-Builder-Styles-Base', Pattern_Builder_Styles_To_Theme::base_token() );
		}
		if ( null !== $claim ) {
			$request->set_header( 'X-Pattern-Builder-Style-Variation', rawurlencode( $claim ) );
		}
		if ( $all ) {
			$request->set_header( 'X-Pattern-Builder-Save-To-Theme', '1' );
		}

		return $request;
	}

	/**
	 * Saves whole settings and styles, as the editor sends them.
	 *
	 * @param array       $settings The settings.
	 * @param array       $styles   The styles.
	 * @param string|null $claim    The style variation the editor says the save is of.
	 * @param bool        $all      Whether the save is Save to theme's, of everything.
	 * @return WP_REST_Response
	 */
	private function save_all( $settings, $styles, $claim = null, $all = false ) {
		$request = $this->editors_request( $claim, $all );
		$request->set_param( 'settings', $settings );
		$request->set_param( 'styles', $styles );

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * The theme's font families as the editor is handed them.
	 *
	 * @return array[]
	 */
	private function handed() {
		Pattern_Builder_Theme_Json::forget();

		return WP_Theme_JSON_Resolver::get_merged_data( 'theme' )->get_settings()['typography']['fontFamilies']['theme'];
	}

	/**
	 * Gives the theme two font families and a style variation, Night, and makes Night the
	 * site's styles as WordPress stores a variation that was picked, before the switch came on.
	 *
	 * @param bool $with_fonts Whether Night carries the theme's font families as its own list.
	 * @return array { settings, styles } as the editor holds them for Night.
	 */
	private function pick_night( $with_fonts ) {
		file_put_contents( $this->theme_dir . '/theme.json', self::THEME_JSON_WITH_TWO );
		mkdir( $this->theme_dir . '/styles', 0777, true );

		$night = array(
			'version'  => 3,
			'title'    => 'Night',
			'settings' => array(
				'color' => array(
					'palette' => array(
						array(
							'slug'  => 'base',
							'color' => '#000000',
							'name'  => 'Base',
						),
					),
				),
			),
			'styles'   => array(
				'color'      => array( 'background' => 'var(--wp--preset--color--base)' ),
				'typography' => array( 'lineHeight' => '1.7' ),
			),
		);
		if ( $with_fonts ) {
			$night['settings']['typography'] = array( 'fontFamilies' => json_decode( self::THEME_JSON_WITH_TWO, true )['settings']['typography']['fontFamilies'] );
		}
		file_put_contents( $this->theme_dir . '/styles/night.json', wp_json_encode( $night, JSON_PRETTY_PRINT ) );
		Pattern_Builder_Theme_Json::forget();

		$normal = ( new WP_Theme_JSON( $night ) )->get_raw_data();

		Pattern_Builder_Save_To_Theme::set_enabled( false );
		$this->assertSame( 200, $this->save_all( $normal['settings'], $normal['styles'] )->get_status() );
		Pattern_Builder_Save_To_Theme::set_enabled( true );
		Pattern_Builder_Theme_Json::forget();

		return array(
			'settings' => $normal['settings'],
			'styles'   => $normal['styles'],
		);
	}

	/**
	 * A file of the active theme, as it is on disk.
	 *
	 * @param string $path Path inside the theme.
	 * @return string|null
	 */
	private function file( $path = 'theme.json' ) {
		clearstatcache();

		return file_exists( $this->theme_dir . '/' . $path ) ? file_get_contents( $this->theme_dir . '/' . $path ) : null;
	}

	/**
	 * The font families the theme's file declares.
	 *
	 * @return array[]
	 */
	private function declared() {
		$data = json_decode( (string) $this->file(), true );

		return isset( $data['settings']['typography']['fontFamilies'] ) ? $data['settings']['typography']['fontFamilies'] : array();
	}

	/**
	 * The font files in the active theme.
	 *
	 * @return string[] File names.
	 */
	private function theme_fonts() {
		clearstatcache();

		return array_map( 'basename', (array) glob( $this->theme_dir . '/assets/fonts/*' ) );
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
	 * The font families the site keeps in its styles, by origin.
	 *
	 * @return array
	 */
	private function kept_fonts() {
		$kept = $this->kept();

		return isset( $kept['settings']['typography']['fontFamilies'] ) ? $kept['settings']['typography']['fontFamilies'] : array();
	}

	/**
	 * The `@font-face` rules the front end prints.
	 *
	 * @return string
	 */
	private function font_faces() {
		Pattern_Builder_Theme_Json::forget();

		return get_echo( 'wp_print_font_faces' );
	}

	public function test_an_activated_font_moves_into_the_theme_and_nothing_of_it_is_left_in_the_sites_styles() {
		$family            = $this->install( array( array( 'pb-test-regular.woff2', 'pb-test-regular.woff2', '400', 'normal' ) ) );
		$family['preview'] = $this->font_url( 'preview.svg' );
		$family['fontFace'][0]['preview']     = $this->font_url( 'preview-400.svg' );
		$family['fontFace'][0]['fontDisplay'] = 'swap';

		$response = $this->save( array( $family ), array( 'typography' => array( 'fontFamily' => 'var(--wp--preset--font-family--pb-test)' ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'pb-test-400-normal.woff2' ), $this->theme_fonts() );
		$this->assertSame( $this->fixture( 'pb-test-regular.woff2' ), $this->file( 'assets/fonts/pb-test-400-normal.woff2' ) );

		$this->assertSame(
			array(
				array(
					'name'       => 'PB Test',
					'slug'       => 'pb-test',
					'fontFamily' => '"PB Test", sans-serif',
					'fontFace'   => array(
						array(
							'fontFamily'  => 'PB Test',
							'fontWeight'  => '400',
							'fontStyle'   => 'normal',
							'src'         => 'file:./assets/fonts/pb-test-400-normal.woff2',
							'fontDisplay' => 'swap',
						),
					),
				),
			),
			$this->declared()
		);

		$kept = $this->kept();
		$this->assertArrayNotHasKey( 'settings', $kept );
		$this->assertArrayNotHasKey( 'styles', $kept );

		$saved = $response->get_data()[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ];
		$this->assertSame( 'theme.json', $saved['path'] );
		$this->assertSame( array( 'assets/fonts/pb-test-400-normal.woff2' ), $saved['files'] );
		$this->assertSame( array(), $saved['notes'] );
		$this->assertSame( array(), $this->fetched );
	}

	public function test_the_font_library_keeps_its_entry_and_its_file() {
		$family = $this->install( array( array( 'pb-test-regular.woff2', 'pb-test-regular.woff2', '400', 'normal' ) ) );

		$this->assertSame( 200, $this->save( array( $family ) )->get_status() );

		$this->assertCount( 1, get_posts( array( 'post_type' => 'wp_font_family' ) ) );
		$this->assertCount( 1, get_posts( array( 'post_type' => 'wp_font_face' ) ) );
		$this->assertSame( $this->fixture( 'pb-test-regular.woff2' ), file_get_contents( $this->fonts_dir . '/pb-test-regular.woff2' ) );
	}

	public function test_the_file_gains_the_family_and_no_other_line_changes() {
		$family = $this->install( array( array( 'pb-test-regular.woff2', 'pb-test-regular.woff2', '400', 'normal' ) ) );

		$this->assertSame( 200, $this->save( array( $family ) )->get_status() );

		// Every line the file had is still there, a comma aside; what was added is the family.
		$unhung = static function ( $text ) {
			return array_map(
				static function ( $line ) {
					return rtrim( $line, ',' );
				},
				explode( "\n", $text )
			);
		};
		$this->assertSame( array(), array_values( array_diff( $unhung( self::THEME_JSON ), $unhung( $this->file() ) ) ) );
		$added = implode( "\n", array_diff( $unhung( $this->file() ), $unhung( self::THEME_JSON ) ) );
		$this->assertStringContainsString( '"fontFamilies"', $added );
		$this->assertStringNotContainsString( 'palette', $added );
		$this->assertStringContainsString( '{ "slug": "base", "color": "#ffffff", "name": "Base" }', $this->file() );
		$this->assertStringContainsString( '"color": { "background": "var(--wp--preset--color--base)" }', $this->file() );
		$this->assertStringContainsString( '"src": "file:./assets/fonts/pb-test-400-normal.woff2"', $this->file() );
	}

	public function test_the_front_end_loads_the_themes_file_once_and_a_style_that_names_the_font_still_resolves() {
		$family = $this->install( array( array( 'pb-test-regular.woff2', 'pb-test-regular.woff2', '400', 'normal' ) ) );
		$styles = array( 'typography' => array( 'fontFamily' => 'var(--wp--preset--font-family--pb-test)' ) );

		Pattern_Builder_Save_To_Theme::set_enabled( false );
		$this->assertSame( 200, $this->save( array( $family ), $styles )->get_status() );
		$this->assertStringContainsString( $this->font_url( 'pb-test-regular.woff2' ), $this->font_faces() );
		$this->assertSame( self::THEME_JSON, $this->file() );

		Pattern_Builder_Save_To_Theme::set_enabled( true );
		$this->assertSame( 200, $this->save( array( $family ), $styles )->get_status() );

		$faces = $this->font_faces();
		$this->assertSame( 1, substr_count( $faces, '@font-face' ) );
		$this->assertStringContainsString( get_stylesheet_directory_uri() . '/assets/fonts/pb-test-400-normal.woff2', $faces );
		$this->assertStringNotContainsString( $this->font_url( '' ), $faces );

		$css = wp_get_global_stylesheet();
		$this->assertStringContainsString( '--wp--preset--font-family--pb-test: "PB Test", sans-serif', $css );
		$this->assertStringContainsString( 'font-family: var(--wp--preset--font-family--pb-test)', $css );
	}

	public function test_only_the_faces_a_person_activated_are_written() {
		$family = $this->install(
			array(
				array( 'pb-test-regular.woff2', 'pb-test-regular.woff2', '400', 'normal' ),
				array( 'pb-test-bold.woff2', 'pb-test-bold.woff2', '700', 'normal' ),
			)
		);
		array_shift( $family['fontFace'] );

		$this->assertSame( 200, $this->save( array( $family ) )->get_status() );

		$this->assertSame( array( 'pb-test-700-normal.woff2' ), $this->theme_fonts() );
		$this->assertSame( array( '700' ), wp_list_pluck( $this->declared()[0]['fontFace'], 'fontWeight' ) );
	}

	public function test_a_family_the_theme_already_carries_gains_the_faces_and_the_sites_wins_where_both_have_one() {
		file_put_contents( $this->theme_dir . '/theme.json', self::THEME_JSON_WITH_FAMILY );
		mkdir( $this->theme_dir . '/assets/fonts', 0777, true );
		file_put_contents( $this->theme_dir . '/assets/fonts/pb-test-400-normal.woff2', $this->fixture( 'pb-test-bold.woff2' ) );
		Pattern_Builder_Theme_Json::forget();

		$family = $this->install(
			array(
				array( 'pb-test-regular.woff2', 'regular.woff2', '400', 'normal' ),
				array( 'pb-test-bold.woff2', 'bold.woff2', '700', 'normal' ),
			)
		);

		$response = $this->save( array( $family ) );

		$this->assertSame( 200, $response->get_status() );

		$faces = $this->declared()[0]['fontFace'];
		$this->assertCount( 1, $this->declared() );
		$this->assertSame( array( '400', '300', '700' ), wp_list_pluck( $faces, 'fontWeight' ) );
		// A file of that name was there with other bytes: it is kept, and the copy is numbered.
		$this->assertSame( 'file:./assets/fonts/pb-test-400-normal-2.woff2', $faces[0]['src'] );
		$this->assertSame( array( 'file:./assets/fonts/pb-test-300-italic.woff2' ), $faces[1]['src'] );
		$this->assertSame( 'file:./assets/fonts/pb-test-700-normal.woff2', $faces[2]['src'] );
		$this->assertSame( $this->fixture( 'pb-test-bold.woff2' ), $this->file( 'assets/fonts/pb-test-400-normal.woff2' ) );
		$this->assertSame( $this->fixture( 'pb-test-regular.woff2' ), $this->file( 'assets/fonts/pb-test-400-normal-2.woff2' ) );
		$this->assertStringContainsString( '{ "fontFamily": "PB Test", "fontWeight": "300", "fontStyle": "italic", "src": [ "file:./assets/fonts/pb-test-300-italic.woff2" ] }', $this->file() );
		$this->assertArrayNotHasKey( 'settings', $this->kept() );
	}

	public function test_a_font_already_in_the_theme_is_not_copied_again_and_the_file_is_not_rewritten() {
		file_put_contents( $this->theme_dir . '/theme.json', self::THEME_JSON_WITH_FAMILY );
		mkdir( $this->theme_dir . '/assets/fonts', 0777, true );
		file_put_contents( $this->theme_dir . '/assets/fonts/pb-test-400-normal.woff2', $this->fixture( 'pb-test-regular.woff2' ) );
		Pattern_Builder_Theme_Json::forget();

		$family                       = $this->install( array( array( 'pb-test-regular.woff2', 'regular.woff2', '400', 'normal' ) ) );
		$family['fontFace'][0]['src'] = array( $family['fontFace'][0]['src'] );

		$response = $this->save( array( $family ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( self::THEME_JSON_WITH_FAMILY, $this->file() );
		$this->assertSame( array( 'pb-test-400-normal.woff2' ), $this->theme_fonts() );
		$this->assertArrayNotHasKey( 'settings', $this->kept() );
		$this->assertArrayNotHasKey( Pattern_Builder_Save_To_Theme::RESPONSE_FIELD, $response->get_data() );
	}

	public function test_every_format_a_face_names_is_copied() {
		$family = $this->install( array( array( 'pb-test-regular.woff2', 'regular.woff2', '400', 'normal' ) ) );
		copy( __DIR__ . '/fixtures/fonts/pb-test-regular.woff', $this->fonts_dir . '/regular.woff' );
		copy( __DIR__ . '/fixtures/fonts/pb-test-regular.ttf', $this->fonts_dir . '/regular.ttf' );
		$family['fontFace'][0]['src'] = array( $this->font_url( 'regular.woff2' ), $this->font_url( 'regular.woff' ), $this->font_url( 'regular.ttf' ) );

		$this->assertSame( 200, $this->save( array( $family ) )->get_status() );

		$this->assertSame(
			array(
				'file:./assets/fonts/pb-test-400-normal.woff2',
				'file:./assets/fonts/pb-test-400-normal.woff',
				'file:./assets/fonts/pb-test-400-normal.ttf',
			),
			$this->declared()[0]['fontFace'][0]['src']
		);
		$this->assertSame( $this->fixture( 'pb-test-regular.woff' ), $this->file( 'assets/fonts/pb-test-400-normal.woff' ) );
		$this->assertSame( $this->fixture( 'pb-test-regular.ttf' ), $this->file( 'assets/fonts/pb-test-400-normal.ttf' ) );
	}

	public function test_a_variable_font_and_every_descriptor_are_carried_as_they_are() {
		$family = $this->install( array( array( 'pb-test-regular.woff2', 'variable.woff2', '100 900', 'normal' ) ) );
		$family['fontFace'][0] += array(
			'fontStretch'           => '75% 125%',
			'fontDisplay'           => 'fallback',
			'unicodeRange'          => 'U+0000-00FF, U+0131',
			'ascentOverride'        => '90%',
			'descentOverride'       => '22%',
			'lineGapOverride'       => '0%',
			'sizeAdjust'            => '105%',
			'fontVariationSettings' => '"wght" 400',
			'fontFeatureSettings'   => '"liga" 1',
		);

		$this->assertSame( 200, $this->save( array( $family ) )->get_status() );

		$expected        = $family['fontFace'][0];
		$expected['src'] = 'file:./assets/fonts/pb-test-100-900-normal.woff2';
		$this->assertSame( $expected, $this->declared()[0]['fontFace'][0] );
		$this->assertSame( array( 'pb-test-100-900-normal.woff2' ), $this->theme_fonts() );
		$this->assertStringContainsString( 'font-weight:100 900', $this->font_faces() );
	}

	public function test_two_faces_that_would_take_one_name_each_get_a_file() {
		$family = $this->install(
			array(
				array( 'pb-test-regular.woff2', 'latin.woff2', '400', 'normal' ),
				array( 'pb-test-bold.woff2', 'greek.woff2', '400', 'normal' ),
			)
		);
		$family['fontFace'][0]['unicodeRange'] = 'U+0000-00FF';
		$family['fontFace'][1]['unicodeRange'] = 'U+0370-03FF';

		$this->assertSame( 200, $this->save( array( $family ) )->get_status() );

		$this->assertSame( array( 'pb-test-400-normal-2.woff2', 'pb-test-400-normal.woff2' ), $this->theme_fonts() );
		$this->assertSame(
			array( 'file:./assets/fonts/pb-test-400-normal.woff2', 'file:./assets/fonts/pb-test-400-normal-2.woff2' ),
			wp_list_pluck( $this->declared()[0]['fontFace'], 'src' )
		);
	}

	public function test_a_face_on_another_server_is_not_fetched_and_stays_in_the_sites_styles() {
		$family               = $this->install( array( array( 'pb-test-regular.woff2', 'regular.woff2', '400', 'normal' ) ) );
		$remote               = array(
			'fontFamily' => 'PB Test',
			'fontWeight' => '700',
			'fontStyle'  => 'normal',
			'src'        => 'https://fonts.example.com/pb-test-700.woff2',
		);
		$family['fontFace'][] = $remote;

		$response = $this->save( array( $family ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array(), $this->fetched );
		$this->assertSame( array( 'pb-test-400-normal.woff2' ), $this->theme_fonts() );
		$this->assertSame( array( 'file:./assets/fonts/pb-test-400-normal.woff2' ), wp_list_pluck( $this->declared()[0]['fontFace'], 'src' ) );
		$this->assertStringNotContainsString( 'fonts.example.com', $this->file() );
		$this->assertSame( array( $remote ), $this->kept()['settings']['typography']['fontFamilies']['custom'][0]['fontFace'] );

		$notes = $response->get_data()[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ]['notes'];
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'fonts.example.com', $notes[0] );
		$this->assertStringContainsString( '700 normal', $notes[0] );
		$this->assertStringContainsString( 'install it in the Font Library', $notes[0] );
	}

	/**
	 * Addresses that are not a file in this site's fonts folder as far as the site can tell.
	 *
	 * @return array[]
	 */
	public function data_addresses_that_are_not_resolved() {
		return array(
			'another server'               => array( 'https://fonts.example.com/regular.woff2', 'fonts.example.com' ),
			'this site under www'          => array( 'http://www.example.org/wp-content/uploads/fonts/regular.woff2', 'www.example.org' ),
			'this site on a port'          => array( 'http://example.org:8080/wp-content/uploads/fonts/regular.woff2', 'example.org' ),
			'the site this one was cloned' => array( 'https://production.example.com/wp-content/uploads/fonts/regular.woff2', 'production.example.com' ),
			'no scheme, another server'    => array( '//cdn.example.net/regular.woff2', 'cdn.example.net' ),
			'a path in the theme'          => array( 'file:./assets/fonts/elsewhere.woff2', 'file:./assets/fonts/elsewhere.woff2' ),
		);
	}

	/**
	 * @dataProvider data_addresses_that_are_not_resolved
	 *
	 * @param string $src  A face's source.
	 * @param string $says What the note names.
	 */
	public function test_a_family_wholly_somewhere_else_is_never_written_to_the_theme( $src, $says ) {
		$this->install( array( array( 'pb-test-regular.woff2', 'regular.woff2', '400', 'normal' ) ) );
		$family = array(
			'name'       => 'PB Test',
			'slug'       => 'pb-test',
			'fontFamily' => '"PB Test", sans-serif',
			'fontFace'   => array(
				array(
					'fontFamily' => 'PB Test',
					'fontWeight' => '400',
					'fontStyle'  => 'normal',
					'src'        => $src,
				),
			),
		);

		$response = $this->save( array( $family ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array(), $this->fetched );
		$this->assertSame( array(), $this->theme_fonts() );
		$this->assertSame( array(), $this->declared() );
		$this->assertStringNotContainsString( $src, $this->file() );
		$this->assertSame( array( $family ), $this->kept()['settings']['typography']['fontFamilies']['custom'] );

		$notes = $response->get_data()[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ]['notes'];
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( $says, $notes[0] );
	}

	public function test_a_font_nothing_uses_stays_on_the_site_without_a_word() {
		$family = $this->install( array( array( 'pb-test-regular.woff2', 'regular.woff2', '400', 'normal' ) ) );

		$response = $this->save( array( $family ), array( 'typography' => array( 'lineHeight' => '1.6' ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array(), $this->theme_fonts() );
		$this->assertDirectoryDoesNotExist( $this->theme_dir . '/assets' );
		$this->assertSame( array(), $this->declared() );
		$this->assertSame( array( $family ), $this->kept()['settings']['typography']['fontFamilies']['custom'] );
		$this->assertSame( array(), $response->get_data()[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ]['notes'] );

		// Installing a font and changing nothing else writes nothing at all.
		$before   = $this->file();
		$response = $this->save( array( $family ), array() );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $before, $this->file() );
		$this->assertArrayNotHasKey( Pattern_Builder_Save_To_Theme::RESPONSE_FIELD, $response->get_data() );
	}

	/**
	 * The places styles give a font family to something, in both forms core writes.
	 *
	 * @return array[]
	 */
	public function data_uses() {
		$var = 'var(--wp--preset--font-family--second-font)';

		return array(
			'the site'                  => array( array( 'typography' => array( 'fontFamily' => $var ) ) ),
			'the site, as it is stored' => array( array( 'typography' => array( 'fontFamily' => 'var:preset|font-family|second-font' ) ) ),
			'an element'                => array( array( 'elements' => array( 'heading' => array( 'typography' => array( 'fontFamily' => $var ) ) ) ) ),
			'a block'                   => array( array( 'blocks' => array( 'core/quote' => array( 'typography' => array( 'fontFamily' => $var ) ) ) ) ),
			'an element of a block'     => array( array( 'blocks' => array( 'core/quote' => array( 'elements' => array( 'cite' => array( 'typography' => array( 'fontFamily' => $var ) ) ) ) ) ) ),
			'a block style variation'   => array( array( 'blocks' => array( 'core/quote' => array( 'variations' => array( 'plain' => array( 'typography' => array( 'fontFamily' => $var ) ) ) ) ) ) ),
		);
	}

	/**
	 * @dataProvider data_uses
	 *
	 * @param array $styles Styles that use the second of three fonts.
	 */
	public function test_of_three_fonts_installed_the_one_the_styles_use_moves( $styles ) {
		$first  = $this->install( array( array( 'pb-test-regular.woff2', 'first.woff2', '400', 'normal' ) ), 'first-font', 'First Font' );
		$second = $this->install( array( array( 'pb-test-bold.woff2', 'second.woff2', '400', 'normal' ) ), 'second-font', 'Second Font' );
		$third  = $this->install( array( array( 'pb-test-regular.woff2', 'third.woff2', '400', 'normal' ) ), 'second-font-2', 'Second Font 2' );

		$response = $this->save( array( $first, $second, $third ), $styles );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'second-font-400-normal.woff2' ), $this->theme_fonts() );
		$this->assertSame( array( 'second-font' ), wp_list_pluck( $this->declared(), 'slug' ) );
		$this->assertSame( array( $first, $third ), $this->kept()['settings']['typography']['fontFamilies']['custom'] );
		$this->assertSame( array(), $response->get_data()[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ]['notes'] );

		// The library's copies go, as its Delete removes them, and the theme has the one it uses.
		foreach ( get_posts( array( 'post_type' => 'wp_font_family' ) ) as $post ) {
			wp_delete_post( $post->ID, true );
		}
		$this->assertSame( array(), (array) glob( $this->fonts_dir . '/*' ) );
		$this->assertSame( 200, $this->save( array(), array() )->get_status() );

		$this->assertSame( array( 'second-font-400-normal.woff2' ), $this->theme_fonts() );
		$this->assertSame( array( 'second-font' ), wp_list_pluck( $this->declared(), 'slug' ) );
		$this->assertSame( array(), $this->kept_fonts() );
		$this->assertStringContainsString( '/assets/fonts/second-font-400-normal.woff2', $this->font_faces() );
	}

	public function test_asking_what_save_to_theme_would_write_says_a_used_font_would_move_and_copies_nothing() {
		// The theme's own styles use the family, so the font is all there is to write.
		$theme = str_replace( '"color": { "background": "var(--wp--preset--color--base)" }', '"elements": { "h1": { "typography": { "fontFamily": "var(--wp--preset--font-family--pb-test)" } } }', self::THEME_JSON );
		file_put_contents( $this->theme_dir . '/theme.json', $theme );
		Pattern_Builder_Theme_Json::forget();
		$family = $this->install( array( array( 'pb-test-regular.woff2', 'regular.woff2', '400', 'normal' ) ) );

		// Stored on the site as WordPress stores it, then the switch comes on.
		Pattern_Builder_Save_To_Theme::set_enabled( false );
		$this->assertSame( 200, $this->save( array( $family ), array() )->get_status() );
		Pattern_Builder_Save_To_Theme::set_enabled( true );
		Pattern_Builder_Theme_Json::forget();

		$unsaved = Pattern_Builder_Styles_To_Theme::unsaved();

		$this->assertIsArray( $unsaved );
		$this->assertSame( 'theme.json', $unsaved['path'] );
		clearstatcache();
		$this->assertDirectoryDoesNotExist( $this->theme_dir . '/assets' );
		$this->assertSame( $theme, $this->file() );
		$this->assertSame( array( $family ), $this->kept_fonts()['custom'] );

		// And the save it describes does what it said.
		$this->assertSame( 200, $this->save( array( $family ), array() )->get_status() );
		$this->assertSame( array( 'pb-test-400-normal.woff2' ), $this->theme_fonts() );
		$this->assertSame( array(), $this->kept_fonts() );
		Pattern_Builder_Theme_Json::forget();
		$this->assertNull( Pattern_Builder_Styles_To_Theme::unsaved() );
	}

	public function test_asking_what_save_to_theme_would_write_says_nothing_of_a_font_nothing_uses() {
		$family = $this->install( array( array( 'pb-test-regular.woff2', 'regular.woff2', '400', 'normal' ) ) );

		Pattern_Builder_Save_To_Theme::set_enabled( false );
		$this->assertSame( 200, $this->save( array( $family ), array() )->get_status() );
		Pattern_Builder_Save_To_Theme::set_enabled( true );
		Pattern_Builder_Theme_Json::forget();

		$this->assertNull( Pattern_Builder_Styles_To_Theme::unsaved() );
		clearstatcache();
		$this->assertDirectoryDoesNotExist( $this->theme_dir . '/assets' );
		$this->assertSame( self::THEME_JSON, $this->file() );
	}

	public function test_asking_what_save_to_theme_would_write_names_a_file_as_a_save_would() {
		mkdir( $this->theme_dir . '/assets/fonts', 0777, true );
		file_put_contents( $this->theme_dir . '/assets/fonts/pb-test-400-normal.woff2', $this->fixture( 'pb-test-bold.woff2' ) );
		$family = $this->install( array( array( 'pb-test-regular.woff2', 'regular.woff2', '400', 'normal' ) ) );

		$dry = Pattern_Builder_Fonts_To_Theme::move( $family, null, true );

		$this->assertSame( 'file:./assets/fonts/pb-test-400-normal-2.woff2', $dry['family']['fontFace'][0]['src'] );
		$this->assertSame( array(), $dry['files'] );
		$this->assertSame( array( 'pb-test-400-normal.woff2' ), $this->theme_fonts() );
	}

	public function test_a_font_that_comes_into_use_later_moves_then() {
		$family = $this->install( array( array( 'pb-test-regular.woff2', 'regular.woff2', '400', 'normal' ) ) );

		$this->assertSame( 200, $this->save( array( $family ), array() )->get_status() );
		$this->assertSame( array(), $this->theme_fonts() );

		// As the editor sends it back: the family it was handed, and now a use of it.
		$this->assertSame( 200, $this->save( array( $family ), self::USES_IT )->get_status() );

		$this->assertSame( array( 'pb-test-400-normal.woff2' ), $this->theme_fonts() );
		$this->assertSame( array( 'pb-test' ), wp_list_pluck( $this->declared(), 'slug' ) );
		$this->assertSame( array(), $this->kept_fonts() );
	}

	public function test_a_font_the_themes_own_styles_use_moves_without_the_saved_styles_naming_it() {
		file_put_contents( $this->theme_dir . '/theme.json', str_replace( '"color": { "background": "var(--wp--preset--color--base)" }', '"elements": { "h1": { "typography": { "fontFamily": "var(--wp--preset--font-family--pb-test)" } } }', self::THEME_JSON ) );
		Pattern_Builder_Theme_Json::forget();
		$family = $this->install( array( array( 'pb-test-regular.woff2', 'regular.woff2', '400', 'normal' ) ) );

		$this->assertSame( 200, $this->save( array( $family ), array() )->get_status() );

		$this->assertSame( array( 'pb-test-400-normal.woff2' ), $this->theme_fonts() );
	}

	public function test_a_face_elsewhere_on_this_site_stays_in_the_sites_styles_and_the_rest_moves() {
		$family               = $this->install( array( array( 'pb-test-regular.woff2', 'regular.woff2', '400', 'normal' ) ) );
		$elsewhere            = array(
			'fontFamily' => 'PB Test',
			'fontWeight' => '700',
			'fontStyle'  => 'normal',
			'src'        => content_url( 'plugins/some-plugin/fonts/bold.woff2' ),
		);
		$family['fontFace'][] = $elsewhere;

		$response = $this->save( array( $family ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'pb-test-400-normal.woff2' ), $this->theme_fonts() );
		$this->assertSame( array( '400' ), wp_list_pluck( $this->declared()[0]['fontFace'], 'fontWeight' ) );

		$stays = $this->kept()['settings']['typography']['fontFamilies']['custom'];
		$this->assertCount( 1, $stays );
		$this->assertSame( 'pb-test', $stays[0]['slug'] );
		$this->assertSame( array( $elsewhere ), $stays[0]['fontFace'] );

		$notes = $response->get_data()[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ]['notes'];
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'example.org', $notes[0] );

		// Both faces still reach the front end, each once.
		$faces = $this->font_faces();
		$this->assertSame( 2, substr_count( $faces, '@font-face' ) );
		$this->assertStringContainsString( 'plugins/some-plugin/fonts/bold.woff2', $faces );
		$this->assertStringContainsString( '/assets/fonts/pb-test-400-normal.woff2', $faces );
	}

	/**
	 * Sources that name something other than a font in the fonts folder.
	 *
	 * @return array[]
	 */
	public function data_sources_that_are_not_the_fonts_folders() {
		return array(
			'up and out of the folder'              => array( '{fonts}/../secret.woff2' ),
			'up and out, percent-encoded'           => array( '{fonts}/%2e%2e/secret.woff2' ),
			'up and out, the slash encoded too'     => array( '{fonts}/..%2fsecret.woff2' ),
			'up and out with backslashes'           => array( '{fonts}/..%5csecret.woff2' ),
			'down and back up'                      => array( '{fonts}/sub/../../secret.woff2' ),
			'the site’s configuration'              => array( '{fonts}/../../../wp-config.php' ),
			'a link in the folder that leads out'   => array( '{fonts}/link.woff2' ),
			'a folder link in the folder'           => array( '{fonts}/out/secret.woff2' ),
			'a file that is not a font'             => array( '{fonts}/notes.txt' ),
			'a program'                             => array( '{fonts}/shell.php' ),
			'a program named as a font'             => array( '{fonts}/shell.woff2' ),
			'a program with a font before its name' => array( '{fonts}/font.woff2.php' ),
			'a null byte'                           => array( '{fonts}/regular.woff2%00.php' ),
			'a folder'                              => array( '{fonts}/sub' ),
			'a file that is not there'              => array( '{fonts}/missing.woff2' ),
			'from the root, up and out'             => array( '{path}/../secret.woff2' ),
			'without a scheme, up and out'          => array( '//{host}{path}/../secret.woff2' ),
		);
	}

	/**
	 * @dataProvider data_sources_that_are_not_the_fonts_folders
	 *
	 * @param string $src A face's source, `{fonts}` standing for the fonts folder's address.
	 */
	public function test_nothing_but_a_font_in_the_fonts_folder_is_ever_copied( $src ) {
		$outside = dirname( $this->fonts_dir );
		copy( __DIR__ . '/fixtures/fonts/pb-test-regular.woff2', $outside . '/secret.woff2' );
		mkdir( $this->fonts_dir . '/sub' );
		file_put_contents( $this->fonts_dir . '/notes.txt', 'Not a font.' );
		file_put_contents( $this->fonts_dir . '/shell.php', '<?php echo 1;' );
		file_put_contents( $this->fonts_dir . '/shell.woff2', '<?php echo 1;' );
		file_put_contents( $this->fonts_dir . '/font.woff2.php', $this->fixture( 'pb-test-regular.woff2' ) );
		symlink( $outside . '/secret.woff2', $this->fonts_dir . '/link.woff2' );
		symlink( $outside, $this->fonts_dir . '/out' );

		$base = wp_get_font_dir()['baseurl'];
		$src  = strtr(
			$src,
			array(
				'{fonts}' => $base,
				'{host}'  => wp_parse_url( $base, PHP_URL_HOST ),
				'{path}'  => wp_parse_url( $base, PHP_URL_PATH ),
			)
		);

		$family                       = $this->install( array( array( 'pb-test-regular.woff2', 'regular.woff2', '400', 'normal' ) ) );
		$family['fontFace'][0]['src'] = $src;

		$this->assertIsNotString( Pattern_Builder_Fonts_To_Theme::library_file( $src ) );

		$response = $this->save( array( $family ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array(), $this->theme_fonts() );
		$this->assertSame( array(), $this->declared() );
		$this->assertDirectoryDoesNotExist( $this->theme_dir . '/assets' );
		$this->assertSame( array( $family ), $this->kept()['settings']['typography']['fontFamilies']['custom'] );
		$this->assertCount( 1, $response->get_data()[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ]['notes'] );
	}

	public function test_a_font_file_too_large_to_copy_stays_on_the_site() {
		$family = $this->install( array( array( 'pb-test-regular.woff2', 'regular.woff2', '400', 'normal' ) ) );
		$handle = fopen( $this->fonts_dir . '/regular.woff2', 'ab' );
		ftruncate( $handle, Pattern_Builder_Fonts_To_Theme::MAX_FILE_BYTES + 1 );
		fclose( $handle );

		$response = $this->save( array( $family ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array(), $this->theme_fonts() );
		$this->assertSame( array( $family ), $this->kept()['settings']['typography']['fontFamilies']['custom'] );
		$this->assertStringContainsString( 'larger than', $response->get_data()[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ]['notes'][0] );
	}

	public function test_a_site_that_cannot_write_the_theme_refuses_the_save_and_copies_nothing() {
		$family = $this->install( array( array( 'pb-test-regular.woff2', 'regular.woff2', '400', 'normal' ) ) );
		$before = $this->kept();
		add_filter( 'file_mod_allowed', '__return_false' );

		$response = $this->save( array( $family ) );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'pattern_builder_file_mods_disallowed', $response->get_data()['code'] );
		$this->assertSame( array(), $this->theme_fonts() );
		$this->assertSame( self::THEME_JSON, $this->file() );
		$this->assertSame( $before, $this->kept() );
	}

	public function test_a_fonts_folder_that_cannot_be_written_refuses_the_save_and_leaves_nothing() {
		if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
			$this->markTestSkipped( 'Root writes a read-only folder.' );
		}

		$family = $this->install(
			array(
				array( 'pb-test-regular.woff2', 'regular.woff2', '400', 'normal' ),
				array( 'pb-test-bold.woff2', 'bold.woff2', '700', 'normal' ),
			)
		);
		$before = $this->kept();
		mkdir( $this->theme_dir . '/assets/fonts', 0755, true );
		chmod( $this->theme_dir . '/assets/fonts', 0555 );
		clearstatcache();

		$response = $this->save( array( $family ) );
		chmod( $this->theme_dir . '/assets/fonts', 0755 );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'pattern_builder_theme_not_writable', $response->get_data()['code'] );
		$this->assertSame( array(), $this->theme_fonts() );
		$this->assertSame( self::THEME_JSON, $this->file() );
		$this->assertSame( $before, $this->kept() );
	}

	public function test_a_save_that_fails_after_the_fonts_were_copied_takes_them_out_again() {
		mkdir( $this->theme_dir . '/assets/fonts', 0777, true );
		file_put_contents( $this->theme_dir . '/assets/fonts/pb-test-700-normal.woff2', $this->fixture( 'pb-test-bold.woff2' ) );

		$family = $this->install(
			array(
				array( 'pb-test-regular.woff2', 'regular.woff2', '400', 'normal' ),
				array( 'pb-test-bold.woff2', 'bold.woff2', '700', 'normal' ),
			)
		);
		$before = get_post( $this->post_id() )->post_content;
		add_filter( 'wp_insert_post_empty_content', array( $this, 'refuse_the_post' ) );

		$response = $this->save( array( $family ) );

		$this->assertGreaterThanOrEqual( 400, $response->get_status() );
		// The file that was the theme's before the save is still there; the one the save brought is not.
		$this->assertSame( array( 'pb-test-700-normal.woff2' ), $this->theme_fonts() );
		$this->assertSame( self::THEME_JSON, $this->file() );
		clean_post_cache( $this->post_id() );
		$this->assertSame( $before, get_post( $this->post_id() )->post_content );
		$this->assertFileExists( $this->fonts_dir . '/regular.woff2' );
	}

	public function test_a_save_that_fails_takes_out_the_folders_it_made() {
		$family = $this->install( array( array( 'pb-test-regular.woff2', 'regular.woff2', '400', 'normal' ) ) );
		add_filter( 'wp_insert_post_empty_content', array( $this, 'refuse_the_post' ) );

		$this->assertGreaterThanOrEqual( 400, $this->save( array( $family ) )->get_status() );

		clearstatcache();
		$this->assertDirectoryDoesNotExist( $this->theme_dir . '/assets' );
		$this->assertSame( self::THEME_JSON, $this->file() );
	}

	public function test_a_save_that_fails_leaves_a_folder_that_was_there_and_one_that_is_not_empty() {
		mkdir( $this->theme_dir . '/assets/images', 0777, true );
		$family = $this->install( array( array( 'pb-test-regular.woff2', 'regular.woff2', '400', 'normal' ) ) );
		add_filter( 'wp_insert_post_empty_content', array( $this, 'refuse_the_post' ) );

		$this->assertGreaterThanOrEqual( 400, $this->save( array( $family ) )->get_status() );

		clearstatcache();
		$this->assertDirectoryExists( $this->theme_dir . '/assets/images' );
		$this->assertDirectoryDoesNotExist( $this->theme_dir . '/assets/fonts' );
	}

	public function test_a_child_themes_file_never_takes_the_name_of_a_parents_that_differs() {
		$this->theme_dir = $this->use_a_template_theme( true );
		$parent          = get_template_directory();
		mkdir( $parent . '/assets/fonts', 0777, true );
		file_put_contents( $parent . '/assets/fonts/pb-test-400-normal.woff2', $this->fixture( 'pb-test-bold.woff2' ) );
		file_put_contents( $parent . '/assets/fonts/pb-test-700-normal.woff2', $this->fixture( 'pb-test-bold.woff2' ) );
		Pattern_Builder_Theme_Json::forget();

		$family = $this->install(
			array(
				array( 'pb-test-regular.woff2', 'regular.woff2', '400', 'normal' ),
				array( 'pb-test-bold.woff2', 'bold.woff2', '700', 'normal' ),
			)
		);

		$this->assertSame( 200, $this->save( array( $family ) )->get_status() );

		// The parent's 400 is another font, so the child's copy is numbered; its 700 is this one.
		$this->assertSame( array( 'pb-test-400-normal-2.woff2', 'pb-test-700-normal.woff2' ), $this->theme_fonts() );
		$this->assertSame(
			array( 'file:./assets/fonts/pb-test-400-normal-2.woff2', 'file:./assets/fonts/pb-test-700-normal.woff2' ),
			wp_list_pluck( $this->declared()[0]['fontFace'], 'src' )
		);
		$this->assertSame( $this->fixture( 'pb-test-bold.woff2' ), file_get_contents( $parent . '/assets/fonts/pb-test-400-normal.woff2' ) );
	}

	public function test_a_weight_or_a_style_of_any_length_makes_a_name_a_folder_can_hold() {
		$family                              = $this->install( array( array( 'pb-test-regular.woff2', 'regular.woff2', '400', 'normal' ) ) );
		$family['fontFace'][0]['fontWeight'] = str_repeat( '9', 300 );
		$family['fontFace'][0]['fontStyle']  = str_repeat( 'oblique ', 60 );

		$this->assertSame( 200, $this->save( array( $family ) )->get_status() );

		$this->assertCount( 1, $this->theme_fonts() );
		$this->assertLessThan( 200, strlen( $this->theme_fonts()[0] ) );
		$this->assertStringEndsWith( '.woff2', $this->theme_fonts()[0] );
	}

	public function test_a_fonts_folder_at_the_root_of_its_own_host_is_found() {
		$elsewhere = static function ( $dir ) {
			$dir['url']     = 'https://fonts.example.org';
			$dir['baseurl'] = 'https://fonts.example.org';

			return $dir;
		};
		add_filter( 'font_dir', $elsewhere, 20 );

		$family = $this->install( array( array( 'pb-test-regular.woff2', 'regular.woff2', '400', 'normal' ) ) );
		$this->assertSame( 'https://fonts.example.org/regular.woff2', $family['fontFace'][0]['src'] );
		$response = $this->save( array( $family ) );
		remove_filter( 'font_dir', $elsewhere, 20 );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'pb-test-400-normal.woff2' ), $this->theme_fonts() );
		$this->assertSame( array(), $this->fetched );
	}

	public function test_under_a_child_theme_the_font_goes_into_the_child() {
		$this->theme_dir = $this->use_a_template_theme( true );
		$parent          = get_template_directory();
		Pattern_Builder_Theme_Json::forget();
		$parent_json = file_get_contents( $parent . '/theme.json' );

		$family = $this->install( array( array( 'pb-test-regular.woff2', 'regular.woff2', '400', 'normal' ) ) );

		$this->assertSame( 200, $this->save( array( $family ) )->get_status() );

		$this->assertNotSame( $parent, $this->theme_dir );
		$this->assertSame( array( 'pb-test-400-normal.woff2' ), $this->theme_fonts() );
		$this->assertSame( 'file:./assets/fonts/pb-test-400-normal.woff2', $this->declared()[0]['fontFace'][0]['src'] );
		$this->assertDirectoryDoesNotExist( $parent . '/assets' );
		$this->assertSame( $parent_json, file_get_contents( $parent . '/theme.json' ) );
		$this->assertStringContainsString( get_stylesheet_directory_uri() . '/assets/fonts/pb-test-400-normal.woff2', $this->font_faces() );
	}

	public function test_with_the_switch_off_the_font_stays_where_wordpress_put_it() {
		Pattern_Builder_Save_To_Theme::set_enabled( false );
		$family = $this->install( array( array( 'pb-test-regular.woff2', 'regular.woff2', '400', 'normal' ) ) );

		$response = $this->save( array( $family ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array(), $this->theme_fonts() );
		$this->assertSame( self::THEME_JSON, $this->file() );
		$this->assertSame( array( $family ), $this->kept()['settings']['typography']['fontFamilies']['custom'] );
	}

	public function test_someone_who_may_not_post_unfiltered_html_moves_a_font_and_still_copies_nothing_else() {
		add_filter( 'map_meta_cap', array( $this, 'no_unfiltered_html' ), 10, 2 );
		wp_set_current_user( get_current_user_id() );
		kses_init();
		$this->assertFalse( current_user_can( 'unfiltered_html' ) );

		$family               = $this->install( array( array( 'pb-test-regular.woff2', 'regular.woff2', '400', 'normal' ) ) );
		$family['fontFace'][] = array(
			'fontFamily' => 'PB Test',
			'fontWeight' => '700',
			'fontStyle'  => 'normal',
			'src'        => $this->font_url( '../../../wp-config.php' ),
		);

		$response = $this->save( array( $family ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'pb-test-400-normal.woff2' ), $this->theme_fonts() );
		$this->assertSame( array( '400' ), wp_list_pluck( $this->declared()[0]['fontFace'], 'fontWeight' ) );
		$this->assertSame( array( '700' ), wp_list_pluck( $this->kept()['settings']['typography']['fontFamilies']['custom'][0]['fontFace'], 'fontWeight' ) );
	}

	public function test_a_theme_font_turned_off_in_the_font_library_stays_in_the_file() {
		file_put_contents( $this->theme_dir . '/theme.json', self::THEME_JSON_WITH_FAMILY );
		mkdir( $this->theme_dir . '/assets/fonts', 0777, true );
		file_put_contents( $this->theme_dir . '/assets/fonts/pb-test-400-normal.woff2', $this->fixture( 'pb-test-regular.woff2' ) );
		file_put_contents( $this->theme_dir . '/assets/fonts/pb-test-300-italic.woff2', $this->fixture( 'pb-test-bold.woff2' ) );
		Pattern_Builder_Theme_Json::forget();

		$handed = WP_Theme_JSON_Resolver::get_merged_data( 'theme' )->get_settings()['typography']['fontFamilies']['theme'];

		// A face unticked, then the whole family: the file says what it said.
		$fewer = $handed;
		array_pop( $fewer[0]['fontFace'] );
		foreach ( array( $fewer, array() ) as $theme ) {
			$this->assertSame( 200, $this->save( array(), array(), $theme )->get_status() );

			$this->assertSame( self::THEME_JSON_WITH_FAMILY, $this->file() );
			$this->assertSame( array( 'pb-test-300-italic.woff2', 'pb-test-400-normal.woff2' ), $this->theme_fonts() );
			$this->assertSame( $theme, $this->kept()['settings']['typography']['fontFamilies']['theme'] );
		}

		// Turned on again, the site's list is the theme's, and the file was never touched.
		$this->assertSame( 200, $this->save( array(), array(), $handed )->get_status() );
		$this->assertSame( self::THEME_JSON_WITH_FAMILY, $this->file() );
		$kept = $this->kept_fonts();
		$this->assertSame( isset( $kept['theme'] ) ? $handed : array(), isset( $kept['theme'] ) ? $kept['theme'] : array() );
		$this->assertSame( 2, substr_count( $this->font_faces(), '@font-face' ) );
	}

	/**
	 * A save from the editor, and one from a client that says nothing of what it was made over.
	 *
	 * @return array[]
	 */
	public function data_clients() {
		return array(
			'the editor'     => array( true ),
			'another client' => array( false ),
		);
	}

	/**
	 * @dataProvider data_clients
	 *
	 * @param bool $editor Whether the save is the editor's.
	 */
	public function test_a_font_moved_while_a_theme_font_is_off_is_still_the_sites_to_use( $editor ) {
		$this->as_the_editor = $editor;
		file_put_contents( $this->theme_dir . '/theme.json', self::THEME_JSON_WITH_FAMILY );
		Pattern_Builder_Theme_Json::forget();
		$second = $this->install( array( array( 'pb-test-bold.woff2', 'second.woff2', '400', 'normal' ) ), 'second-font', 'Second Font' );

		$response = $this->save( array( $second ), array( 'typography' => array( 'fontFamily' => 'var(--wp--preset--font-family--second-font)' ) ), array() );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'pb-test', 'second-font' ), wp_list_pluck( $this->declared(), 'slug' ) );
		$this->assertSame( array( 'second-font' ), wp_list_pluck( $this->kept()['settings']['typography']['fontFamilies']['theme'], 'slug' ) );
		$this->assertStringContainsString( '/assets/fonts/second-font-400-normal.woff2', $this->font_faces() );
	}

	/**
	 * Which of the theme's two families is turned off.
	 *
	 * @return array[]
	 */
	public function data_families_turned_off() {
		return array(
			'the first' => array( 0, array( 'beta' ) ),
			'the last'  => array( 1, array( 'alpha' ) ),
		);
	}

	/**
	 * @dataProvider data_families_turned_off
	 *
	 * @param int      $off  The family turned off.
	 * @param string[] $left The slugs left on.
	 */
	public function test_with_a_style_variation_in_use_a_theme_font_turned_off_is_kept_as_the_list_that_was_sent( $off, $left ) {
		$night  = $this->pick_night( true );
		$before = $this->file( 'styles/night.json' );

		$settings = $night['settings'];
		array_splice( $settings['typography']['fontFamilies']['theme'], $off, 1 );
		$sent = $settings['typography']['fontFamilies']['theme'];

		$this->assertSame( 200, $this->save_all( $settings, $night['styles'], 'Night' )->get_status() );

		$this->assertSame( $before, $this->file( 'styles/night.json' ) );
		$this->assertSame( self::THEME_JSON_WITH_TWO, $this->file() );
		// The list as it was sent, whole: not laid family by family over the variation's.
		$this->assertSame( $sent, $this->kept_fonts()['theme'] );
		$this->assertSame( $left, wp_list_pluck( wp_get_global_settings( array( 'typography', 'fontFamilies', 'theme' ) ), 'slug' ) );
	}

	public function test_a_style_variation_with_no_fonts_of_its_own_takes_no_list_when_a_theme_font_is_turned_off() {
		$night  = $this->pick_night( false );
		$before = $this->file( 'styles/night.json' );
		$handed = $this->handed();
		$this->assertSame( array( 'alpha', 'beta' ), wp_list_pluck( $handed, 'slug' ) );

		// The Font Library sends the theme's list with every save, here as it was handed.
		$settings = $night['settings'];
		$settings['typography']['fontFamilies']['theme'] = $handed;
		$this->assertSame( 200, $this->save_all( $settings, $night['styles'], 'Night' )->get_status() );
		$this->assertSame( $before, $this->file( 'styles/night.json' ) );
		$this->assertArrayNotHasKey( 'theme', $this->kept_fonts() );

		// And with Alpha turned off, and then one face of it.
		$fewer = $handed;
		array_pop( $fewer[0]['fontFace'] );
		foreach ( array( array( $handed[1] ), $fewer ) as $sent ) {
			$settings['typography']['fontFamilies']['theme'] = $sent;
			$this->assertSame( 200, $this->save_all( $settings, $night['styles'], 'Night' )->get_status() );

			$this->assertSame( $before, $this->file( 'styles/night.json' ) );
			$this->assertSame( self::THEME_JSON_WITH_TWO, $this->file() );
			$this->assertSame( $sent, $this->kept_fonts()['theme'] );
		}
	}

	public function test_with_a_style_variation_in_use_a_font_nothing_uses_is_kept_beside_the_variations_own_list() {
		$night  = $this->pick_night( true );
		$before = $this->file( 'styles/night.json' );
		$family = $this->install( array( array( 'pb-test-regular.woff2', 'regular.woff2', '400', 'normal' ) ) );

		$settings = $night['settings'];
		$settings['typography']['fontFamilies']['custom'] = array( $family );
		$this->assertSame( 200, $this->save_all( $settings, $night['styles'], 'Night' )->get_status() );

		// Each list whole, under its own origin: neither is laid over the other.
		$this->assertSame( $before, $this->file( 'styles/night.json' ) );
		$this->assertSame( array( $family ), $this->kept_fonts()['custom'] );
		$this->assertSame( $night['settings']['typography']['fontFamilies']['theme'], $this->kept_fonts()['theme'] );
	}

	/**
	 * How the Font Library's save can come: with the theme's list, as it sends it, or without.
	 *
	 * @return array[]
	 */
	public function data_theme_list_sent_or_not() {
		return array(
			'with the theme’s list, as the Font Library sends it' => array( true ),
			'without the theme’s list'                            => array( false ),
		);
	}

	/**
	 * @dataProvider data_theme_list_sent_or_not
	 *
	 * @param bool $sent Whether the save carries the theme's list.
	 */
	public function test_a_font_added_with_a_style_variation_that_has_no_fonts_of_its_own_joins_the_fonts_it_shows( $sent ) {
		$night  = $this->pick_night( false );
		$family = $this->install( array( array( 'pb-test-regular.woff2', 'regular.woff2', '400', 'normal' ) ) );

		$settings = $night['settings'];
		$settings['typography']['fontFamilies'] = array( 'custom' => array( $family ) );
		if ( $sent ) {
			$settings['typography']['fontFamilies']['theme'] = $this->handed();
		}
		$styles = $night['styles'];
		$styles['elements']['h1']['typography']['fontFamily'] = 'var(--wp--preset--font-family--pb-test)';

		$this->assertSame( 200, $this->save_all( $settings, $styles, 'Night' )->get_status() );

		// The variation's new list starts from theme.json's, which it would otherwise stand in place of.
		$written = json_decode( $this->file( 'styles/night.json' ), true )['settings']['typography']['fontFamilies'];
		$this->assertSame( array( 'alpha', 'beta', 'pb-test' ), wp_list_pluck( $written, 'slug' ) );
		$this->assertSame( json_decode( self::THEME_JSON_WITH_TWO, true )['settings']['typography']['fontFamilies'], array_slice( $written, 0, 2 ) );
		$this->assertSame( self::THEME_JSON_WITH_TWO, $this->file() );
		$this->assertSame( array( 'pb-test-400-normal.woff2' ), $this->theme_fonts() );
		$this->assertSame( array( 'alpha', 'beta', 'pb-test' ), wp_list_pluck( wp_get_global_settings( array( 'typography', 'fontFamilies', 'theme' ) ), 'slug' ) );
		$this->assertStringContainsString( 'Alpha', $this->font_faces() );
		$this->assertArrayNotHasKey( 'custom', $this->kept_fonts() );
	}

	public function test_a_font_added_with_a_style_variation_that_has_fonts_of_its_own_joins_them() {
		$night  = $this->pick_night( true );
		$family = $this->install( array( array( 'pb-test-regular.woff2', 'regular.woff2', '400', 'normal' ) ) );

		$settings = $night['settings'];
		$settings['typography']['fontFamilies']['custom'] = array( $family );
		$styles = $night['styles'];
		$styles['elements']['h1']['typography']['fontFamily'] = 'var(--wp--preset--font-family--pb-test)';

		$this->assertSame( 200, $this->save_all( $settings, $styles, 'Night' )->get_status() );

		$this->assertSame( array( 'alpha', 'beta', 'pb-test' ), wp_list_pluck( json_decode( $this->file( 'styles/night.json' ), true )['settings']['typography']['fontFamilies'], 'slug' ) );
		$this->assertSame( array( 'alpha', 'beta', 'pb-test' ), wp_list_pluck( wp_get_global_settings( array( 'typography', 'fontFamilies', 'theme' ) ), 'slug' ) );
	}

	public function test_a_font_added_where_neither_the_theme_nor_its_style_variation_has_fonts_is_the_variations_only_one() {
		$night = $this->pick_night( false );
		file_put_contents( $this->theme_dir . '/theme.json', self::THEME_JSON );
		Pattern_Builder_Theme_Json::forget();
		$before = $this->file( 'styles/night.json' );

		$settings = $night['settings'];
		$settings['typography']['fontFamilies'] = array( 'theme' => array() );
		$this->assertSame( 200, $this->save_all( $settings, $night['styles'], 'Night' )->get_status() );
		$this->assertSame( $before, $this->file( 'styles/night.json' ) );

		$family = $this->install( array( array( 'pb-test-regular.woff2', 'regular.woff2', '400', 'normal' ) ) );
		$settings['typography']['fontFamilies']['custom'] = array( $family );
		$styles = $night['styles'];
		$styles['elements']['h1']['typography']['fontFamily'] = 'var(--wp--preset--font-family--pb-test)';
		$this->assertSame( 200, $this->save_all( $settings, $styles, 'Night' )->get_status() );

		$this->assertSame( array( 'pb-test' ), wp_list_pluck( json_decode( $this->file( 'styles/night.json' ), true )['settings']['typography']['fontFamilies'], 'slug' ) );
	}

	public function test_a_child_themes_style_variation_shows_the_parents_fonts_through_off_on_and_a_font_added() {
		$this->theme_dir = $this->use_a_template_theme( true );
		$parent          = get_template_directory();
		file_put_contents( $parent . '/theme.json', self::THEME_JSON_WITH_TWO );
		file_put_contents( $this->theme_dir . '/theme.json', self::THEME_JSON );
		mkdir( $this->theme_dir . '/styles', 0777, true );
		$night = array(
			'version' => 3,
			'title'   => 'Night',
			'styles'  => array(
				'color'      => array( 'background' => '#000000' ),
				'typography' => array( 'lineHeight' => '1.7' ),
			),
		);
		file_put_contents( $this->theme_dir . '/styles/night.json', wp_json_encode( $night, JSON_PRETTY_PRINT ) );
		Pattern_Builder_Theme_Json::forget();
		$normal = ( new WP_Theme_JSON( $night ) )->get_raw_data();

		Pattern_Builder_Save_To_Theme::set_enabled( false );
		$this->assertSame( 200, $this->save_all( array(), $normal['styles'] )->get_status() );
		Pattern_Builder_Save_To_Theme::set_enabled( true );

		$before = $this->file( 'styles/night.json' );
		$handed = $this->handed();
		$this->assertSame( array( 'alpha', 'beta' ), wp_list_pluck( $handed, 'slug' ) );

		// Alpha off, then on again: no file changes, and the site's list comes and goes.
		$this->assertSame( 200, $this->save_all( array( 'typography' => array( 'fontFamilies' => array( 'theme' => array( $handed[1] ) ) ) ), $normal['styles'], 'Night' )->get_status() );
		$this->assertSame( $before, $this->file( 'styles/night.json' ) );
		$this->assertSame( self::THEME_JSON_WITH_TWO, file_get_contents( $parent . '/theme.json' ) );
		$this->assertSame( self::THEME_JSON, $this->file() );
		$this->assertSame( array( $handed[1] ), $this->kept_fonts()['theme'] );

		$this->assertSame( 200, $this->save_all( array( 'typography' => array( 'fontFamilies' => array( 'theme' => $handed ) ) ), $normal['styles'], 'Night' )->get_status() );
		$this->assertSame( $before, $this->file( 'styles/night.json' ) );

		// A font added joins the parent's in the child's variation.
		$family = $this->install( array( array( 'pb-test-regular.woff2', 'regular.woff2', '400', 'normal' ) ) );
		$styles = $normal['styles'];
		$styles['elements']['h1']['typography']['fontFamily'] = 'var(--wp--preset--font-family--pb-test)';
		$this->assertSame(
			200,
			$this->save_all(
				array(
					'typography' => array(
						'fontFamilies' => array(
							'theme'  => $handed,
							'custom' => array( $family ),
						),
					),
				),
				$styles,
				'Night'
			)->get_status()
		);

		$this->assertSame( array( 'alpha', 'beta', 'pb-test' ), wp_list_pluck( json_decode( $this->file( 'styles/night.json' ), true )['settings']['typography']['fontFamilies'], 'slug' ) );
		$this->assertSame( self::THEME_JSON_WITH_TWO, file_get_contents( $parent . '/theme.json' ) );
		$this->assertSame( array( 'pb-test-400-normal.woff2' ), $this->theme_fonts() );
		$this->assertSame( array( 'alpha', 'beta', 'pb-test' ), wp_list_pluck( wp_get_global_settings( array( 'typography', 'fontFamilies', 'theme' ) ), 'slug' ) );
	}

	/**
	 * Lists of presets a style variation with none of its own shows from theme.json: where
	 * the list is, and a preset the site adds to it.
	 *
	 * @return array[]
	 */
	public function data_lists_a_variation_inherits() {
		return array(
			'the palette'         => array(
				array( 'settings', 'color', 'palette' ),
				array(
					array(
						'slug'  => 'mine',
						'color' => '#abcdef',
						'name'  => 'Mine',
					),
				),
				array( 'base', 'contrast', 'mine' ),
			),
			'a block’s palette'   => array(
				array( 'settings', 'blocks', 'core/button', 'color', 'palette' ),
				array(
					array(
						'slug'  => 'vivid-red',
						'color' => '#ee0000',
						'name'  => 'Red',
					),
					array(
						'slug'  => 'button-mine',
						'color' => '#abcdef',
						'name'  => 'Button Mine',
					),
				),
				array( 'button-a', 'button-b', 'button-mine' ),
			),
			'the sizes of a font' => array(
				array( 'settings', 'typography', 'fontSizes' ),
				array(
					array(
						'slug' => 'mine',
						'size' => '3rem',
						'name' => 'Mine',
					),
				),
				array( 'small', 'large', 'mine' ),
			),
		);
	}

	/**
	 * @dataProvider data_lists_a_variation_inherits
	 *
	 * @param string[] $path     Where the list is.
	 * @param array[]  $added    The presets the site adds.
	 * @param string[] $expected The slugs the variation's file then lists.
	 */
	public function test_a_preset_added_with_a_style_variation_that_has_no_such_list_joins_the_list_it_shows( $path, $added, $expected ) {
		$theme = json_decode( self::THEME_JSON, true );
		$theme['settings']['color']['palette'][]                         = array(
			'slug'  => 'contrast',
			'color' => '#111111',
			'name'  => 'Contrast',
		);
		$theme['settings']['typography']['fontSizes']                    = array(
			array(
				'slug' => 'small',
				'size' => '0.9rem',
				'name' => 'Small',
			),
			array(
				'slug' => 'large',
				'size' => '1.8rem',
				'name' => 'Large',
			),
		);
		$theme['settings']['blocks']['core/button']['color']['palette'] = array(
			array(
				'slug'  => 'button-a',
				'color' => '#aa0000',
				'name'  => 'Button A',
			),
			array(
				'slug'  => 'button-b',
				'color' => '#00aa00',
				'name'  => 'Button B',
			),
		);
		$theme['styles']['color']['text']                                = 'var(--wp--preset--color--contrast)';
		$source = wp_json_encode( $theme, JSON_PRETTY_PRINT );
		file_put_contents( $this->theme_dir . '/theme.json', $source );

		mkdir( $this->theme_dir . '/styles', 0777, true );
		$plain = array(
			'version' => 3,
			'title'   => 'Plain',
			'styles'  => array(
				'color'      => array( 'background' => '#fafafa' ),
				'typography' => array( 'lineHeight' => '1.5' ),
				'spacing'    => array( 'blockGap' => '1.1rem' ),
			),
		);
		file_put_contents( $this->theme_dir . '/styles/plain.json', wp_json_encode( $plain, JSON_PRETTY_PRINT ) );
		Pattern_Builder_Theme_Json::forget();
		$normal = ( new WP_Theme_JSON( $plain ) )->get_raw_data();

		Pattern_Builder_Save_To_Theme::set_enabled( false );
		$this->assertSame( 200, $this->save_all( array(), $normal['styles'] )->get_status() );
		Pattern_Builder_Save_To_Theme::set_enabled( true );

		$settings = array();
		_wp_array_set( $settings, array_merge( array_slice( $path, 1 ), array( 'custom' ) ), $added );
		$this->assertSame( 200, $this->save_all( $settings, $normal['styles'], 'Plain' )->get_status() );

		// The file's list holds what theme.json's does, as theme.json has it, and then the new one.
		$this->assertSame( $source, $this->file() );
		$written = _wp_array_get( json_decode( $this->file( 'styles/plain.json' ), true ), $path );
		$this->assertSame( $expected, wp_list_pluck( $written, 'slug' ) );
		$this->assertSame( _wp_array_get( $theme, $path ), array_slice( $written, 0, 2 ) );
		$this->assertStringContainsString( '--wp--preset--color--contrast: #111111', wp_get_global_stylesheet() );
	}

	/**
	 * A theme with a palette its styles use, and two style variations: Plain, with no
	 * palette, and Mixed, with one of its own.
	 *
	 * @return void
	 */
	private function plain_and_mixed() {
		$theme = json_decode( self::THEME_JSON, true );
		$theme['settings']['color']['palette'][]      = array(
			'slug'  => 'contrast',
			'color' => '#111111',
			'name'  => 'Contrast',
		);
		$theme['settings']['spacing']['spacingSizes'] = array(
			array(
				'slug' => '20',
				'size' => '0.5rem',
				'name' => 'Small',
			),
		);
		$theme['styles']['color']['text']             = 'var(--wp--preset--color--contrast)';
		file_put_contents( $this->theme_dir . '/theme.json', wp_json_encode( $theme, JSON_PRETTY_PRINT ) );

		mkdir( $this->theme_dir . '/styles', 0777, true );
		$variations = array(
			'plain' => array(
				'version' => 3,
				'title'   => 'Plain',
				'styles'  => array(
					'color'      => array( 'background' => '#fafafa' ),
					'typography' => array( 'lineHeight' => '1.5' ),
				),
			),
			'mixed' => array(
				'version'  => 3,
				'title'    => 'Mixed',
				'settings' => array(
					'color' => array(
						'palette' => array(
							array(
								'slug'  => 'base',
								'color' => '#000000',
								'name'  => 'Base',
							),
							array(
								'slug'  => 'accent',
								'color' => '#ff0000',
								'name'  => 'Accent',
							),
						),
					),
				),
				'styles'   => array(
					'color'      => array( 'background' => '#000000' ),
					'typography' => array( 'lineHeight' => '1.6' ),
				),
			),
			'tight' => array(
				'version'  => 3,
				'title'    => 'Tight',
				'settings' => array( 'spacing' => array( 'spacingScale' => array( 'steps' => 0 ) ) ),
				'styles'   => array(
					'color'      => array( 'background' => '#eeeeee' ),
					'typography' => array( 'lineHeight' => '1.2' ),
				),
			),
		);
		foreach ( $variations as $name => $data ) {
			file_put_contents( $this->theme_dir . '/styles/' . $name . '.json', wp_json_encode( $data, JSON_PRETTY_PRINT ) );
		}
		Pattern_Builder_Theme_Json::forget();
	}

	/**
	 * Makes a style variation the site's styles, as WordPress stores one that was picked,
	 * before the switch came on.
	 *
	 * @param string $title The variation's title.
	 * @return array { settings, styles } as the editor holds them.
	 */
	private function pick( $title ) {
		Pattern_Builder_Theme_Json::forget();
		foreach ( WP_Theme_JSON_Resolver::get_style_variations() as $variation ) {
			if ( $title === $variation['title'] ) {
				$picked = array(
					'settings' => isset( $variation['settings'] ) ? $variation['settings'] : array(),
					'styles'   => isset( $variation['styles'] ) ? $variation['styles'] : array(),
				);

				Pattern_Builder_Save_To_Theme::set_enabled( false );
				$this->assertSame( 200, $this->save_all( $picked['settings'], $picked['styles'] )->get_status() );
				Pattern_Builder_Save_To_Theme::set_enabled( true );
				Pattern_Builder_Theme_Json::forget();

				return $picked;
			}
		}

		$this->fail( 'The theme has no style variation titled ' . $title . '.' );
	}

	/**
	 * The palette the site resolves to, as slugs of the theme's origin.
	 *
	 * @return string[]
	 */
	private function palette_in_force() {
		Pattern_Builder_Theme_Json::forget();

		return wp_list_pluck( wp_get_global_settings( array( 'color', 'palette', 'theme' ) ), 'slug' );
	}

	/**
	 * Saves that may take nothing out of a file, and the variation they are made with: one
	 * with no palette of its own, and one with its own.
	 *
	 * @return array[]
	 */
	public function data_saves_that_take_nothing_out() {
		return array(
			'Save to theme of everything, no palette of its own' => array( 'Plain', 'all' ),
			'a client that names no base, no palette of its own' => array( 'Plain', 'additive' ),
			'Save to theme of everything, a palette of its own'  => array( 'Mixed', 'all' ),
			'a client that names no base, a palette of its own'  => array( 'Mixed', 'additive' ),
		);
	}

	/**
	 * @dataProvider data_saves_that_take_nothing_out
	 *
	 * @param string $title The variation in use.
	 * @param string $how   The kind of save.
	 */
	public function test_a_color_a_careful_save_declines_to_take_out_of_a_variation_is_off_on_the_site_as_its_note_says( $title, $how ) {
		$this->plain_and_mixed();
		$picked = $this->pick( $title );
		$file   = 'styles/' . strtolower( $title ) . '.json';
		$before = $this->file( $file );
		$theme  = $this->file();

		// The last color of the list the variation shows is removed.
		Pattern_Builder_Theme_Json::forget();
		$list = isset( $picked['settings']['color']['palette']['theme'] ) ? $picked['settings']['color']['palette']['theme'] : WP_Theme_JSON_Resolver::get_merged_data( 'theme' )->get_settings()['color']['palette']['theme'];
		$gone = array_pop( $list );
		$picked['settings']['color']['palette']['theme'] = $list;

		$this->as_the_editor = 'additive' !== $how;
		$response            = $this->save_all( $picked['settings'], $picked['styles'], 'additive' === $how ? null : $title, 'all' === $how );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $before, $this->file( $file ) );
		$this->assertSame( $theme, $this->file() );

		// The note says the site's styles keep the list, and they do.
		$notes = implode( ' ', $response->get_data()[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ]['notes'] );
		$this->assertStringContainsString( 'settings.color.palette: ' . $gone['slug'], $notes );
		$this->assertStringContainsString( 'site’s styles keep the list', $notes );
		$this->assertSame( $list, $this->kept()['settings']['color']['palette']['theme'] );
		$this->assertSame( wp_list_pluck( $list, 'slug' ), $this->palette_in_force() );
	}

	public function test_a_palette_a_variation_shows_from_the_theme_can_be_emptied() {
		$this->plain_and_mixed();
		$picked = $this->pick( 'Plain' );
		$picked['settings']['color']['palette']['theme'] = array();

		$this->assertSame( 200, $this->save_all( $picked['settings'], $picked['styles'], 'Plain' )->get_status() );

		$this->assertSame( array(), json_decode( $this->file( 'styles/plain.json' ), true )['settings']['color']['palette'] );
		$this->assertSame( array(), $this->palette_in_force() );
	}

	public function test_an_empty_list_core_made_of_a_variation_comes_back_without_emptying_the_themes() {
		$this->plain_and_mixed();
		$picked = $this->pick( 'Tight' );
		$before = $this->file( 'styles/tight.json' );
		// Core hands a variation whose spacing scale has no steps an empty list of sizes.
		$this->assertSame( array(), $picked['settings']['spacing']['spacingSizes']['theme'] );

		$picked['styles']['typography']['lineHeight'] = '1.3';
		$this->assertSame( 200, $this->save_all( $picked['settings'], $picked['styles'], 'Tight' )->get_status() );

		$written = json_decode( $this->file( 'styles/tight.json' ), true );
		$this->assertSame( '1.3', $written['styles']['typography']['lineHeight'] );
		$this->assertSame( json_decode( $before, true )['settings'], $written['settings'] );
	}

	public function test_a_theme_font_turned_off_and_on_again_leaves_no_copy_of_the_themes_list_on_the_site() {
		file_put_contents( $this->theme_dir . '/theme.json', self::THEME_JSON_WITH_TWO );
		$handed = $this->handed();

		$this->assertSame( 200, $this->save( array(), array(), array( $handed[1] ) )->get_status() );
		$this->assertSame( array( 'beta' ), wp_list_pluck( $this->kept_fonts()['theme'], 'slug' ) );

		$this->assertSame( 200, $this->save( array(), array(), $handed )->get_status() );
		$this->assertSame( self::THEME_JSON_WITH_TWO, $this->file() );
		$this->assertSame( array(), $this->kept_fonts() );

		// A font the theme gains afterwards is the site's too.
		$data = json_decode( self::THEME_JSON_WITH_TWO, true );
		$data['settings']['typography']['fontFamilies'][] = array(
			'name'       => 'Gamma',
			'slug'       => 'gamma',
			'fontFamily' => 'Gamma, serif',
		);
		file_put_contents( $this->theme_dir . '/theme.json', wp_json_encode( $data ) );
		Pattern_Builder_Theme_Json::forget();
		$this->assertSame( array( 'alpha', 'beta', 'gamma' ), wp_list_pluck( wp_get_global_settings( array( 'typography', 'fontFamilies', 'theme' ) ), 'slug' ) );
	}

	public function test_under_a_child_theme_a_parents_font_turned_off_changes_neither_file() {
		$this->theme_dir = $this->use_a_template_theme( true );
		$parent          = get_template_directory();
		file_put_contents( $parent . '/theme.json', self::THEME_JSON_WITH_TWO );
		file_put_contents( $this->theme_dir . '/theme.json', self::THEME_JSON );
		$handed = $this->handed();
		$this->assertSame( array( 'alpha', 'beta' ), wp_list_pluck( $handed, 'slug' ) );

		$this->assertSame( 200, $this->save( array(), array(), array( $handed[1] ) )->get_status() );

		$this->assertSame( self::THEME_JSON_WITH_TWO, file_get_contents( $parent . '/theme.json' ) );
		$this->assertSame( self::THEME_JSON, $this->file() );
		$this->assertSame( array( 'beta' ), wp_list_pluck( $this->kept_fonts()['theme'], 'slug' ) );
	}

	public function test_save_to_theme_of_everything_keeps_a_theme_font_that_is_turned_off() {
		file_put_contents( $this->theme_dir . '/theme.json', self::THEME_JSON_WITH_TWO );
		$handed = $this->handed();

		$response = $this->save_all( array( 'typography' => array( 'fontFamilies' => array( 'theme' => array( $handed[1] ) ) ) ), array(), null, true );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( self::THEME_JSON_WITH_TWO, $this->file() );
		$this->assertSame( array( 'beta' ), wp_list_pluck( $this->kept_fonts()['theme'], 'slug' ) );
	}

	public function test_a_face_turned_off_leaves_the_files_faces_as_they_are_and_in_their_order() {
		file_put_contents( $this->theme_dir . '/theme.json', self::THEME_JSON_WITH_TWO );
		$fewer = $this->handed();
		array_shift( $fewer[0]['fontFace'] );

		$this->assertSame( 200, $this->save( array(), array(), $fewer )->get_status() );

		$this->assertSame( self::THEME_JSON_WITH_TWO, $this->file() );
		$this->assertSame( $fewer, $this->kept_fonts()['theme'] );
	}

	public function test_a_save_made_over_other_styles_than_the_themes_copies_nothing() {
		$family  = $this->install( array( array( 'pb-test-regular.woff2', 'regular.woff2', '400', 'normal' ) ) );
		$request = $this->editors_request();
		$request->set_header( 'X-Pattern-Builder-Styles-Base', 'stale' );
		$request->set_param( 'settings', array( 'typography' => array( 'fontFamilies' => array( 'custom' => array( $family ) ) ) ) );
		$request->set_param( 'styles', self::USES_IT );

		$this->assertSame( 409, rest_get_server()->dispatch( $request )->get_status() );
		clearstatcache();
		$this->assertDirectoryDoesNotExist( $this->theme_dir . '/assets' );
	}

	public function test_a_dry_run_names_two_faces_that_would_take_one_name_as_the_save_does() {
		$family = $this->install(
			array(
				array( 'pb-test-regular.woff2', 'latin.woff2', '400', 'normal' ),
				array( 'pb-test-bold.woff2', 'greek.woff2', '400', 'normal' ),
				array( 'pb-test-regular.woff2', 'latin-again.woff2', '400', 'normal' ),
			)
		);
		$family['fontFace'][0]['unicodeRange'] = 'U+0000-00FF';
		$family['fontFace'][1]['unicodeRange'] = 'U+0370-03FF';
		$family['fontFace'][2]['unicodeRange'] = 'U+0100-024F';

		Pattern_Builder_Fonts_To_Theme::begin();
		$dry = Pattern_Builder_Fonts_To_Theme::move( $family, null, true );
		clearstatcache();
		$this->assertDirectoryDoesNotExist( $this->theme_dir . '/assets' );
		// A save in the same request takes no name on the word of a look at one.
		$real = Pattern_Builder_Fonts_To_Theme::move( $family, null, false );
		Pattern_Builder_Fonts_To_Theme::done();
		$this->assertSame( array( 'pb-test-400-normal-2.woff2', 'pb-test-400-normal.woff2' ), $this->theme_fonts() );

		$names = array( 'file:./assets/fonts/pb-test-400-normal.woff2', 'file:./assets/fonts/pb-test-400-normal-2.woff2', 'file:./assets/fonts/pb-test-400-normal.woff2' );
		$this->assertSame( $names, wp_list_pluck( $real['family']['fontFace'], 'src' ) );
		$this->assertSame( $names, wp_list_pluck( $dry['family']['fontFace'], 'src' ) );
	}

	public function test_a_dry_run_names_the_files_of_two_families_that_would_take_one_name_as_the_save_does() {
		$first  = $this->install( array( array( 'pb-test-regular.woff2', 'first.woff2', '400', 'normal' ) ), 'pb-test', 'PB Test' );
		$second = $this->install( array( array( 'pb-test-bold.woff2', 'second.woff2', '400', 'normal' ) ), 'pb_test', 'PB Underscore' );
		$styles = self::USES_IT;
		$styles['elements']['h1']['typography']['fontFamily'] = 'var(--wp--preset--font-family--pb_test)';

		$sources = static function ( $families ) {
			$found = array();
			foreach ( $families as $family ) {
				$found[ $family['slug'] ] = wp_list_pluck( $family['fontFace'], 'src' );
			}

			return $found;
		};

		// One plan of both, looked at: what a save of everything would write.
		Pattern_Builder_Fonts_To_Theme::begin();
		$dry = array();
		foreach ( array( $first, $second ) as $family ) {
			$dry[] = Pattern_Builder_Fonts_To_Theme::move( $family, null, true )['family'];
		}
		$this->assertSame( array(), $this->theme_fonts() );

		$this->assertSame( 200, $this->save( array( $first, $second ), $styles )->get_status() );

		$this->assertSame( array( 'pb-test-400-normal-2.woff2', 'pb-test-400-normal.woff2' ), $this->theme_fonts() );
		$this->assertSame( $sources( $this->declared() ), $sources( $dry ) );
		$this->assertSame( 'file:./assets/fonts/pb-test-400-normal-2.woff2', $sources( $dry )['pb_test'][0] );
	}

	public function test_asking_what_save_to_theme_would_write_changes_nothing_however_often_it_is_asked() {
		mkdir( $this->theme_dir . '/assets/fonts', 0777, true );
		file_put_contents( $this->theme_dir . '/assets/fonts/pb-test-400-normal.woff2', 'not the same bytes' );
		$used   = $this->install(
			array(
				array( 'pb-test-regular.woff2', 'regular.woff2', '400', 'normal' ),
				array( 'pb-test-bold.woff2', 'bold.woff2', '700', 'normal' ),
			)
		);
		$unused = $this->install( array( array( 'pb-test-regular.ttf', 'unused.ttf', '400', 'normal' ) ), 'unused', 'Unused' );

		Pattern_Builder_Save_To_Theme::set_enabled( false );
		$this->assertSame( 200, $this->save( array( $used, $unused ) )->get_status() );
		Pattern_Builder_Save_To_Theme::set_enabled( true );

		$snapshot = function () {
			clearstatcache();
			$seen  = array();
			$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $this->theme_dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::SELF_FIRST );
			foreach ( $files as $file ) {
				$seen[ $file->getPathname() ] = $file->isDir() ? 'folder' : md5_file( $file->getPathname() ) . ':' . filemtime( $file->getPathname() );
			}
			ksort( $seen );
			clean_post_cache( $this->post_id() );
			$seen['post'] = get_post( $this->post_id() )->post_content;

			return $seen;
		};

		$before = $snapshot();
		for ( $asked = 0; $asked < 3; $asked++ ) {
			Pattern_Builder_Theme_Json::forget();
			$this->assertSame( 'theme.json', Pattern_Builder_Styles_To_Theme::unsaved()['path'] );
		}
		$this->assertSame( $before, $snapshot() );

		// The save then gives each file the name the dry run gave it.
		$dry = Pattern_Builder_Fonts_To_Theme::move( $used, null, true );
		$this->assertSame( 200, $this->save( array( $used, $unused ) )->get_status() );
		$this->assertSame( wp_list_pluck( $dry['family']['fontFace'], 'src' ), wp_list_pluck( $this->declared()[0]['fontFace'], 'src' ) );
		$this->assertSame( 'file:./assets/fonts/pb-test-400-normal-2.woff2', $dry['family']['fontFace'][0]['src'] );
		$this->assertSame( 'not the same bytes', $this->file( 'assets/fonts/pb-test-400-normal.woff2' ) );
	}

	public function test_a_font_on_a_block_moves_as_one_of_the_sites_does() {
		$family  = $this->install( array( array( 'pb-test-regular.woff2', 'regular.woff2', '400', 'normal' ) ) );
		$request = $this->editors_request();
		$request->set_param( 'settings', array( 'blocks' => array( 'core/heading' => array( 'typography' => array( 'fontFamilies' => array( 'custom' => array( $family ) ) ) ) ) ) );
		$request->set_param( 'styles', array( 'blocks' => array( 'core/heading' => array( 'typography' => array( 'fontFamily' => 'var(--wp--preset--font-family--pb-test)' ) ) ) ) );

		$this->assertSame( 200, rest_get_server()->dispatch( $request )->get_status() );

		$data = json_decode( $this->file(), true );
		$this->assertSame( 'file:./assets/fonts/pb-test-400-normal.woff2', $data['settings']['blocks']['core/heading']['typography']['fontFamilies'][0]['fontFace'][0]['src'] );
		$this->assertSame( array( 'pb-test-400-normal.woff2' ), $this->theme_fonts() );
	}
}
