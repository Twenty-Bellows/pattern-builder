<?php
/**
 * Save goes to the theme, for styles: the Site Editor's Save of Global Styles.
 *
 * @package PatternBuilder
 */

use TwentyBellows\PatternBuilder\Pattern_Builder_Save_To_Theme;
use TwentyBellows\PatternBuilder\Pattern_Builder_Styles_To_Theme;
use TwentyBellows\PatternBuilder\Pattern_Builder_Theme_Json;
use TwentyBellows\PatternBuilder\Pattern_Builder_Theme_Styles;

class Test_Styles_To_Theme extends Pattern_Test_Case {
	/**
	 * The active theme's directory.
	 *
	 * @var string
	 */
	private $theme_dir = '';

	/**
	 * A theme.json written by hand: two spaces, an inline list, an escaped slash, and keys
	 * WordPress has no name for.
	 */
	const THEME_JSON = <<<'JSON'
{
  "$schema": "https://schemas.wp.org/wp/6.8/theme.json",
  "version": 3,
  "authorNote": "kept as it is \/ always",
  "settings": {
    "appearanceTools": true,
    "color": {
      "palette": [
        { "slug": "base", "color": "#ffffff", "name": "Base" },
        { "slug": "contrast", "color": "#111111", "name": "Contrast" }
      ]
    },
    "spacing": { "units": [ "px", "rem" ] },
    "typography": {
      "fontSizes": [
        { "slug": "small", "size": "0.9rem", "name": "Small" },
        { "slug": "large", "size": "1.8rem", "name": "Large" }
      ]
    }
  },
  "styles": {
    "color": { "background": "var(--wp--preset--color--base)", "text": "var(--wp--preset--color--contrast)" },
    "css": ".theme-own { margin: 0; }",
    "elements": {
      "link": { "color": { "text": "#0000ee" } }
    }
  },
  "templateParts": [
    { "name": "header", "title": "Header", "area": "header" }
  ]
}
JSON;

	const DARK = <<<'JSON'
{
	"version": 3,
	"title": "Dark",
	"settings": {
		"color": {
			"palette": [
				{ "slug": "base", "color": "#000000", "name": "Base" },
				{ "slug": "contrast", "color": "#eeeeee", "name": "Contrast" }
			]
		}
	},
	"styles": {
		"color": { "background": "#000000", "text": "#eeeeee" },
		"css": ".dark-own { margin: 0; }",
		"typography": { "lineHeight": "1.7" }
	}
}
JSON;

	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->theme_dir = $this->use_a_template_theme();
		file_put_contents( $this->theme_dir . '/theme.json', self::THEME_JSON );
		add_filter( 'filesystem_method', array( $this, 'direct' ) );
		unset( $GLOBALS['wp_filesystem'] );
		Pattern_Builder_Save_To_Theme::set_enabled( true );
		Pattern_Builder_Theme_Json::forget();
	}

	public function tear_down() {
		remove_filter( 'filesystem_method', array( $this, 'direct' ) );
		remove_filter( 'map_meta_cap', array( $this, 'no_unfiltered_html' ), 10 );
		remove_filter( 'map_meta_cap', array( $this, 'no_edit_css' ), 10 );
		remove_filter( 'gettext_with_context', array( $this, 'in_german' ), 10 );
		remove_filter( 'file_mod_allowed', '__return_false' );
		remove_filter( 'wp_insert_post_empty_content', array( $this, 'refuse_the_post' ), 10 );
		delete_option( Pattern_Builder_Save_To_Theme::OPTION );
		unset( $GLOBALS['wp_filesystem'] );
		kses_remove_filters();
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
	 * Become someone who may edit theme options and may not post unfiltered HTML.
	 */
	private function lose_unfiltered_html() {
		add_filter( 'map_meta_cap', array( $this, 'no_unfiltered_html' ), 10, 2 );
		wp_set_current_user( get_current_user_id() );
		kses_init();
		$this->assertFalse( current_user_can( 'edit_css' ) );
		$this->assertTrue( current_user_can( 'edit_theme_options' ) );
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
	 * The Global Styles post of the active theme.
	 *
	 * @return int
	 */
	private function post_id() {
		return (int) WP_Theme_JSON_Resolver::get_user_global_styles_post_id();
	}

	/**
	 * Save Global Styles the way the Site Editor does.
	 *
	 * @param array       $body   { settings, styles }.
	 * @param string|null $chosen The variation the editor says was chosen since the last
	 *                            save: its title, '' for the theme's own styles, null for no word.
	 * @param string|null $base   What the editor read the theme's styles from: as they are
	 *                            now when not given, and null for a client that is not the
	 *                            editor and says nothing.
	 * @return WP_REST_Response
	 */
	private function save( $body, $chosen = null, $base = '' ) {
		$request = new WP_REST_Request( 'PUT', '/wp/v2/global-styles/' . $this->post_id() );
		if ( null !== $base ) {
			Pattern_Builder_Theme_Json::forget();
			$request->set_header( 'X-Pattern-Builder-Styles-Base', '' === $base ? Pattern_Builder_Styles_To_Theme::base_token() : $base );
		}
		if ( null !== $chosen ) {
			$request->set_header( 'X-Pattern-Builder-Style-Variation', rawurlencode( $chosen ) );
		}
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
	private function file( $path = 'theme.json' ) {
		clearstatcache();

		return file_exists( $this->theme_dir . '/' . $path ) ? file_get_contents( $this->theme_dir . '/' . $path ) : null;
	}

	/**
	 * A file of the active theme, decoded.
	 *
	 * @param string $path Path inside the theme.
	 * @return array
	 */
	private function data( $path = 'theme.json' ) {
		return json_decode( (string) $this->file( $path ), true );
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
	 * The lines one text has that another does not.
	 *
	 * @param string $before A text.
	 * @param string $after  The text it became.
	 * @return array { removed: string[], added: string[] }
	 */
	private function changed_lines( $before, $after ) {
		$before = explode( "\n", $before );
		$after  = explode( "\n", $after );

		return array(
			'removed' => array_values( array_diff( $before, $after ) ),
			'added'   => array_values( array_diff( $after, $before ) ),
		);
	}

	public function test_a_save_is_folded_into_theme_json_and_nothing_is_left_on_the_site() {
		$response = $this->save(
			array(
				'settings' => array(
					'color'      => array(
						'palette' => array(
							'custom' => array(
								array(
									'slug'  => 'custom-accent',
									'color' => '#cc0000',
									'name'  => 'Accent',
								),
							),
						),
					),
					'typography' => array(
						'fontSizes' => array(
							'theme' => array(
								array(
									'slug' => 'small',
									'size' => '0.9rem',
									'name' => 'Small',
								),
								array(
									'slug' => 'large',
									'size' => '2.2rem',
									'name' => 'Large',
								),
							),
						),
					),
				),
				'styles'   => array(
					'typography' => array( 'lineHeight' => '1.6' ),
					'elements'   => array( 'link' => array( 'color' => array( 'text' => '#cc0000' ) ) ),
					'blocks'     => array( 'core/quote' => array( 'color' => array( 'text' => '#333333' ) ) ),
				),
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'theme.json', $data[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ]['path'] );
		$this->assertSame( 'theme.json', $response->get_headers()[ Pattern_Builder_Save_To_Theme::RESPONSE_HEADER ] );
		$this->assertEquals( new stdClass(), $data['settings'] );
		$this->assertEquals( new stdClass(), $data['styles'] );
		$this->assertSame( $this->post_id(), $data['id'] );

		$this->assertSame(
			array(
				'isGlobalStylesUserThemeJSON' => true,
				'version'                     => WP_Theme_JSON::LATEST_SCHEMA,
			),
			$this->kept()
		);

		$file = $this->data();
		$this->assertSame( array( 'base', 'contrast', 'custom-accent' ), wp_list_pluck( $file['settings']['color']['palette'], 'slug' ) );
		$this->assertSame( '2.2rem', $file['settings']['typography']['fontSizes'][1]['size'] );
		$this->assertSame( '1.6', $file['styles']['typography']['lineHeight'] );
		$this->assertSame( '#cc0000', $file['styles']['elements']['link']['color']['text'] );
		$this->assertSame( '#333333', $file['styles']['blocks']['core/quote']['color']['text'] );
		$this->assertSame( 3, $file['version'] );

		// The file reads like a hand edit: three lines changed, and the rest is where it was.
		$lines = $this->changed_lines( self::THEME_JSON, $this->file() );
		$this->assertSame(
			array(
				'        { "slug": "contrast", "color": "#111111", "name": "Contrast" }',
				'        { "slug": "large", "size": "1.8rem", "name": "Large" }',
				'      "link": { "color": { "text": "#0000ee" } }',
			),
			$lines['removed']
		);
		$this->assertStringContainsString( '"authorNote": "kept as it is \/ always"', $this->file() );
		$this->assertStringContainsString( '"spacing": { "units": [ "px", "rem" ] }', $this->file() );
		$this->assertStringContainsString( '{ "slug": "large", "size": "2.2rem", "name": "Large" }', $this->file() );
		$this->assertStringContainsString( '"link": { "color": { "text": "#cc0000" } }', $this->file() );
	}

	public function test_the_front_end_is_styled_as_core_would_have_styled_it() {
		$body = array(
			'settings' => array(
				'color' => array(
					'palette' => array(
						'theme' => array(
							array(
								'slug'  => 'base',
								'color' => '#fafafa',
								'name'  => 'Base',
							),
							array(
								'slug'  => 'contrast',
								'color' => '#111111',
								'name'  => 'Contrast',
							),
						),
					),
				),
			),
			'styles'   => array(
				'css'      => '.mine { color: red; }',
				'spacing'  => array( 'blockGap' => '2rem' ),
				'elements' => array( 'h1' => array( 'typography' => array( 'fontSize' => '3rem' ) ) ),
			),
		);

		$core = $this->core_would( $body );
		$this->assertSame( self::THEME_JSON, $this->file() );
		$this->assertStringContainsString( '#fafafa', $core[0] );
		$this->assertStringContainsString( '.mine', $core[0] );

		$this->assertSame( 200, $this->save( $body )->get_status() );
		$this->assertArrayNotHasKey( 'styles', $this->kept() );

		$this->assertSame( $core, $this->outcome() );
	}

	public function test_what_was_turned_off_or_removed_is_off_or_gone_in_the_file() {
		$this->save(
			array(
				'settings' => array(
					'color'   => array(
						'custom'  => false,
						'palette' => array(
							'theme' => array(
								array(
									'slug'  => 'contrast',
									'color' => '#111111',
									'name'  => 'Contrast',
								),
							),
						),
					),
					'spacing' => array( 'units' => array( 'px' ) ),
				),
			)
		);

		$file = $this->data();
		$this->assertFalse( $file['settings']['color']['custom'] );
		$this->assertSame( array( 'contrast' ), wp_list_pluck( $file['settings']['color']['palette'], 'slug' ) );
		$this->assertSame( array( 'px' ), $file['settings']['spacing']['units'] );
		$this->assertStringContainsString( '{ "slug": "contrast", "color": "#111111", "name": "Contrast" }', $this->file() );
	}

	public function test_a_preset_of_the_sites_replaces_the_themes_of_the_same_slug() {
		$this->save(
			array(
				'settings' => array(
					'color' => array(
						'palette' => array(
							'custom' => array(
								array(
									'slug'  => 'base',
									'color' => '#f0f0f0',
									'name'  => 'Base',
								),
							),
						),
					),
				),
			)
		);

		$palette = $this->data()['settings']['color']['palette'];
		$this->assertCount( 2, $palette );
		$this->assertSame( '#f0f0f0', $palette[0]['color'] );
	}

	public function test_a_change_to_wordpress_defaults_stays_on_the_site() {
		$default = array(
			array(
				'slug'  => 'black',
				'color' => '#010101',
				'name'  => 'Black',
			),
		);

		$response = $this->save(
			array(
				'settings' => array( 'color' => array( 'palette' => array( 'default' => $default ) ) ),
				'styles'   => array( 'typography' => array( 'lineHeight' => '1.5' ) ),
			)
		);

		$this->assertSame( $default, $this->kept()['settings']['color']['palette']['default'] );
		$this->assertArrayNotHasKey( 'styles', $this->kept() );
		$this->assertSame( '1.5', $this->data()['styles']['typography']['lineHeight'] );
		$this->assertStringNotContainsString( '#010101', $this->file() );
		$this->assertStringContainsString( 'settings.color.palette', implode( ' ', $response->get_data()[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ]['notes'] ) );
	}

	public function test_a_font_in_the_uploads_folder_stays_on_the_site_and_the_rest_is_folded() {
		$uploads = wp_get_upload_dir()['baseurl'];
		$font    = array(
			'slug'       => 'inter',
			'name'       => 'Inter',
			'fontFamily' => 'Inter, sans-serif',
			'fontFace'   => array(
				array(
					'fontFamily' => 'Inter',
					'fontWeight' => '400',
					'fontStyle'  => 'normal',
					'src'        => $uploads . '/fonts/inter.woff2',
				),
			),
		);
		$system  = array(
			'slug'       => 'system',
			'name'       => 'System',
			'fontFamily' => 'system-ui, sans-serif',
		);

		$response = $this->save(
			array(
				'settings' => array( 'typography' => array( 'fontFamilies' => array( 'custom' => array( $font, $system ) ) ) ),
				'styles'   => array( 'typography' => array( 'fontFamily' => 'var(--wp--preset--font-family--inter)' ) ),
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $font ), $this->kept()['settings']['typography']['fontFamilies']['custom'] );
		$this->assertSame( array( $system ), $this->data()['settings']['typography']['fontFamilies'] );
		$this->assertSame( 'var(--wp--preset--font-family--inter)', $this->data()['styles']['typography']['fontFamily'] );
		$this->assertStringNotContainsString( 'uploads', $this->file() );
		$this->assertStringContainsString( 'Inter', implode( ' ', $response->get_data()[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ]['notes'] ) );
		$this->assertStringContainsString( '--wp--preset--font-family--inter: Inter', wp_get_global_stylesheet() );
	}

	/**
	 * The forms an address in the media library is written in.
	 *
	 * @return array[]
	 */
	public function upload_addresses() {
		return array(
			'with its scheme' => array( '%s' ),
			'from the root'   => array( 'path' ),
			'without scheme'  => array( 'host' ),
		);
	}

	/**
	 * @dataProvider upload_addresses
	 *
	 * @param string $form How the address is written.
	 */
	public function test_a_background_image_from_the_media_library_moves_into_the_theme( $form ) {
		$uploads = wp_get_upload_dir();
		wp_mkdir_p( $uploads['basedir'] . '/pb-styles' );
		copy( dirname( __DIR__ ) . '/e2e/fixtures/create-theme-pattern-photo.png', $uploads['basedir'] . '/pb-styles/backdrop.png' );

		$url = $uploads['baseurl'] . '/pb-styles/backdrop.png';
		if ( 'path' === $form ) {
			$url = wp_parse_url( $url, PHP_URL_PATH );
		} elseif ( 'host' === $form ) {
			$url = preg_replace( '#^https?:#', '', $url );
		}

		$response = $this->save(
			array(
				'styles' => array(
					'background' => array(
						'backgroundImage' => array(
							'url'    => $url,
							'id'     => 4321,
							'source' => 'file',
							'title'  => 'backdrop',
						),
						'backgroundSize'  => 'cover',
					),
				),
			)
		);
		unlink( $uploads['basedir'] . '/pb-styles/backdrop.png' );

		$this->assertSame( 200, $response->get_status() );
		$image = $this->data()['styles']['background']['backgroundImage'];
		$this->assertSame( 'file:./assets/images/backdrop.png', $image['url'] );
		$this->assertArrayNotHasKey( 'id', $image );
		$this->assertFileExists( $this->theme_dir . '/assets/images/backdrop.png' );
		$this->assertSame( 'cover', $this->data()['styles']['background']['backgroundSize'] );
		$this->assertStringNotContainsString( 'uploads', $this->file() );
		$this->assertStringNotContainsString( '4321', $this->file() );
		$this->assertArrayNotHasKey( 'styles', $this->kept() );
	}

	public function test_an_address_on_this_site_that_cannot_be_moved_stays_on_the_site() {
		$css      = '.hero { background: url(' . wp_get_upload_dir()['baseurl'] . '/2026/01/hero.jpg); }';
		$response = $this->save(
			array(
				'styles' => array(
					'css'        => $css,
					'typography' => array( 'lineHeight' => '1.4' ),
					'background' => array( 'backgroundImage' => array( 'url' => wp_get_upload_dir()['baseurl'] . '/gone/missing.png' ) ),
				),
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $css, $this->kept()['styles']['css'] );
		$this->assertStringContainsString( 'missing.png', $this->kept()['styles']['background']['backgroundImage']['url'] );
		$this->assertSame( '.theme-own { margin: 0; }', $this->data()['styles']['css'] );
		$this->assertSame( '1.4', $this->data()['styles']['typography']['lineHeight'] );
		$this->assertStringNotContainsString( 'uploads', $this->file() );
		$this->assertCount( 2, $response->get_data()[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ]['notes'] );
	}

	public function test_custom_css_is_written_for_the_site_and_for_a_block() {
		$response = $this->save(
			array(
				'styles' => array(
					'css'    => ".theme-own { margin: 0; }\n.added > p { color: red; }",
					'blocks' => array( 'core/quote' => array( 'css' => 'border-left: 4px solid;' ) ),
				),
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( ".theme-own { margin: 0; }\n.added > p { color: red; }", $this->data()['styles']['css'] );
		$this->assertSame( 'border-left: 4px solid;', $this->data()['styles']['blocks']['core/quote']['css'] );
		$this->assertStringContainsString( '"css": ".theme-own { margin: 0; }\n.added > p { color: red; }",', $this->file() );
		$this->assertArrayNotHasKey( 'styles', $this->kept() );
	}

	/**
	 * CSS core refuses, and where it is.
	 *
	 * @return array[]
	 */
	public function refused_css() {
		return array(
			'for the site'  => array( array( 'css' => 'p { color: red; } </style><script>alert(1)</script>' ) ),
			'for one block' => array( array( 'blocks' => array( 'core/quote' => array( 'css' => 'color: red; </style><script>alert(1)</script>' ) ) ) ),
		);
	}

	/**
	 * @dataProvider refused_css
	 *
	 * @param array $styles Styles carrying the CSS.
	 */
	public function test_css_core_refuses_is_refused_and_nothing_is_written( $styles ) {
		$before   = $this->kept();
		$response = $this->save( array( 'styles' => $styles ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_custom_css_illegal_markup', $response->get_data()['code'] );
		$this->assertSame( self::THEME_JSON, $this->file() );
		$this->assertSame( $before, $this->kept() );
	}

	public function test_someone_who_may_not_edit_css_changes_none_and_the_files_css_survives() {
		$this->lose_unfiltered_html();

		$response = $this->save(
			array(
				'styles' => array(
					'css'        => '.sneaked { display: none; }',
					'blocks'     => array( 'core/quote' => array( 'css' => 'display: none;' ) ),
					'typography' => array( 'lineHeight' => '1.9' ),
				),
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '.theme-own { margin: 0; }', $this->data()['styles']['css'] );
		$this->assertArrayNotHasKey( 'blocks', $this->data()['styles'] );
		$this->assertSame( '1.9', $this->data()['styles']['typography']['lineHeight'] );
		$this->assertStringNotContainsString( 'sneaked', $this->file() );
		$this->assertStringNotContainsString( 'sneaked', get_post( $this->post_id() )->post_content );
	}

	public function test_what_wordpress_filters_out_for_the_person_saving_never_reaches_the_file() {
		$this->lose_unfiltered_html();

		$styles = array(
			'color'      => array(
				'text'       => 'red',
				'background' => 'url(javascript:alert(1))',
			),
			'typography' => array( 'fontFamily' => '</style><script>alert(1)</script>' ),
			'pbUnknown'  => array( 'anything' => 'x' ),
		);

		// What core itself would have stored for this person.
		$core = json_decode(
			wp_unslash(
				wp_filter_global_styles_post(
					wp_slash(
						wp_json_encode(
							array(
								'styles'                      => $styles,
								'isGlobalStylesUserThemeJSON' => true,
								'version'                     => WP_Theme_JSON::LATEST_SCHEMA,
							)
						)
					)
				)
			),
			true
		);
		$this->assertSame( array( 'color' => array( 'text' => 'red' ) ), $core['styles'] );

		$this->assertSame( 200, $this->save( array( 'styles' => $styles ) )->get_status() );

		$this->assertSame( 'red', $this->data()['styles']['color']['text'] );
		$this->assertSame( 'var(--wp--preset--color--base)', $this->data()['styles']['color']['background'] );
		$this->assertStringNotContainsString( 'javascript', $this->file() );
		$this->assertStringNotContainsString( 'script', $this->file() );
		$this->assertStringNotContainsString( 'pbUnknown', $this->file() );
	}

	public function test_a_block_style_variations_styles_go_where_theme_json_keeps_them() {
		register_block_style(
			'core/group',
			array(
				'name'  => 'pb-plate',
				'label' => 'Plate',
			)
		);

		$this->save(
			array(
				'styles' => array(
					'blocks' => array(
						'core/group' => array(
							'variations' => array( 'pb-plate' => array( 'color' => array( 'background' => '#eeeeee' ) ) ),
						),
					),
				),
			)
		);
		unregister_block_style( 'core/group', 'pb-plate' );

		$this->assertSame( '#eeeeee', $this->data()['styles']['blocks']['core/group']['variations']['pb-plate']['color']['background'] );
		$this->assertArrayNotHasKey( 'styles', $this->kept() );
	}

	/**
	 * The Dark variation as the editor is handed it, and so as it sends it back.
	 *
	 * @return array { settings, styles }
	 */
	private function dark() {
		wp_mkdir_p( $this->theme_dir . '/styles' );
		file_put_contents( $this->theme_dir . '/styles/dark.json', self::DARK );
		file_put_contents( $this->theme_dir . '/styles/blue.json', '{ "version": 3, "title": "Blue", "settings": { "color": { "palette": [ { "slug": "base", "color": "#0000aa", "name": "Base" } ] } } }' );
		Pattern_Builder_Theme_Json::forget();

		foreach ( WP_Theme_JSON_Resolver::get_style_variations() as $variation ) {
			if ( 'Dark' === $variation['title'] ) {
				return array(
					'settings' => $variation['settings'],
					'styles'   => $variation['styles'],
				);
			}
		}

		$this->fail( 'WordPress did not find the variation.' );
	}

	public function test_choosing_a_style_variation_writes_nothing_and_stays_the_sites_choice() {
		$dark     = $this->dark();
		$response = $this->save( $dark );

		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayNotHasKey( Pattern_Builder_Save_To_Theme::RESPONSE_FIELD, $response->get_data() );
		$this->assertSame( self::THEME_JSON, $this->file() );
		$this->assertSame( self::DARK, $this->file( 'styles/dark.json' ) );
		$this->assertSame( $dark['styles'], $this->kept()['styles'] );
		$this->assertSame( $dark['settings'], $this->kept()['settings'] );
		$this->assertEquals( $dark['styles'], $response->get_data()['styles'] );
	}

	public function test_a_change_made_with_a_variation_in_use_goes_into_the_variations_file() {
		$dark = $this->dark();

		$edited                                        = $dark;
		$edited['styles']['color']['background']       = '#101010';
		$edited['styles']['css']                       = '.dark-own { margin: 0; } .added { color: red; }';
		$edited['styles']['elements']['link']['color'] = array( 'text' => '#88aaff' );
		$edited['settings']['color']['palette']['custom'] = array(
			array(
				'slug'  => 'custom-glow',
				'color' => '#ffee00',
				'name'  => 'Glow',
			),
		);
		unset( $edited['styles']['typography'] );

		// The site's copy was the variation exactly, so what the styles no longer hold goes.
		$this->save( $dark );
		$response = $this->save( $edited );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'styles/dark.json', $response->get_data()[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ]['path'] );
		$this->assertSame( self::THEME_JSON, $this->file() );

		$file = $this->data( 'styles/dark.json' );
		$this->assertSame( '#101010', $file['styles']['color']['background'] );
		$this->assertSame( '#eeeeee', $file['styles']['color']['text'] );
		$this->assertSame( '.dark-own { margin: 0; } .added { color: red; }', $file['styles']['css'] );
		$this->assertSame( '#88aaff', $file['styles']['elements']['link']['color']['text'] );
		$this->assertArrayNotHasKey( 'typography', $file['styles'] );
		$this->assertSame( array( 'base', 'contrast', 'custom-glow' ), wp_list_pluck( $file['settings']['color']['palette'], 'slug' ) );
		$this->assertSame( 'Dark', $file['title'] );
		$this->assertStringContainsString( "\t\t\t\t{ \"slug\": \"base\", \"color\": \"#000000\", \"name\": \"Base\" },\n", $this->file( 'styles/dark.json' ) );

		// The site's copy is the variation as the file now reads, so the editor shows it chosen.
		Pattern_Builder_Theme_Json::forget();
		$now = null;
		foreach ( WP_Theme_JSON_Resolver::get_style_variations() as $variation ) {
			if ( 'Dark' === $variation['title'] ) {
				$now = $variation;
			}
		}
		$this->assertSame( $now['styles'], $this->kept()['styles'] );
		$this->assertSame( $now['settings'], $this->kept()['settings'] );
		$this->assertEquals( $now['styles'], $response->get_data()['styles'] );

		// And the next change is the variation's too.
		$again = array(
			'settings' => $now['settings'],
			'styles'   => $now['styles'],
		);
		$again['styles']['color']['text'] = '#fefefe';
		$this->assertSame( 'styles/dark.json', $this->save( $again )->get_data()[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ]['path'] );
		$this->assertSame( '#fefefe', $this->data( 'styles/dark.json' )['styles']['color']['text'] );
		$this->assertSame( self::THEME_JSON, $this->file() );
	}

	public function test_a_variation_chosen_and_changed_in_one_save_is_the_variations_when_the_editor_says_so() {
		$dark = $this->dark();

		// More than half of what the variation holds, changed at once.
		$edited = $dark;
		$edited['settings']['color']['palette']['theme'][0]['color'] = '#0a0a0a';
		$edited['settings']['color']['palette']['theme'][1]['color'] = '#fafafa';
		$edited['styles']['color']                                   = array(
			'background' => '#0a0a0a',
			'text'       => '#fafafa',
		);
		unset( $edited['styles']['typography'] );

		$response = $this->save( $edited, 'Dark' );

		$this->assertSame( 'styles/dark.json', $response->get_data()[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ]['path'] );
		$this->assertSame( self::THEME_JSON, $this->file() );
		$file = $this->data( 'styles/dark.json' );
		$this->assertSame( '#0a0a0a', $file['styles']['color']['background'] );
		$this->assertSame( '#fafafa', $file['settings']['color']['palette'][1]['color'] );
		// The person is editing that variation, so what they took out of it is out of its file.
		$this->assertArrayNotHasKey( 'typography', $file['styles'] );
	}

	public function test_a_variation_sent_with_a_change_and_no_word_adds_to_theme_json_and_takes_nothing_out() {
		$dark = $this->dark();

		$edited                                  = $dark;
		$edited['styles']['color']['background'] = '#101010';

		// Not the editor: no word of what was chosen, nor of what the save was made over.
		$response = $this->save( $edited, null, null );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( self::DARK, $this->file( 'styles/dark.json' ) );
		// Nothing of the theme's is written over or taken out; what would have been is on the site.
		$file = $this->data();
		$this->assertSame( array( 'base', 'contrast' ), wp_list_pluck( $file['settings']['color']['palette'], 'slug' ) );
		$this->assertSame( '#ffffff', $file['settings']['color']['palette'][0]['color'] );
		$this->assertSame( 'var(--wp--preset--color--base)', $file['styles']['color']['background'] );
		$this->assertSame( '1.7', $file['styles']['typography']['lineHeight'] );
		$this->assertSame( '#101010', $this->kept()['styles']['color']['background'] );
		$this->assertSame( '#000000', $this->kept()['settings']['color']['palette']['theme'][0]['color'] );
	}

	public function test_what_the_site_held_before_the_switch_stays_there_and_only_the_new_change_is_written() {
		$dark = $this->dark();

		// Chosen and changed while saves of styles stayed on the site.
		$dark['styles']['color']['text'] = '#dddddd';
		Pattern_Builder_Save_To_Theme::set_enabled( false );
		$this->save( $dark );
		Pattern_Builder_Save_To_Theme::set_enabled( true );
		$stood = $this->kept();

		$edited                                   = $dark;
		$edited['styles']['elements']['h1']       = array( 'typography' => array( 'fontSize' => '5rem' ) );
		$core                                     = $this->core_would( $edited );
		$response                                 = $this->save( $edited );

		$this->assertSame( 'theme.json', $response->get_data()[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ]['path'] );
		$this->assertSame( self::DARK, $this->file( 'styles/dark.json' ) );
		// One value went into the file, and nothing the variation carries went with it.
		$this->assertSame( '5rem', $this->data()['styles']['elements']['h1']['typography']['fontSize'] );
		$this->assertSame( self::THEME_JSON, preg_replace( '/,\s*"h1": \{[^}]*\{[^}]*\}\s*\}/', '', $this->file() ) );
		// What stood on the site stands there still.
		$this->assertSame( $stood['styles'], $this->kept()['styles'] );
		$this->assertSame( $stood['settings'], $this->kept()['settings'] );
		$this->assertSame( $core, $this->outcome() );
	}

	public function test_save_to_theme_writes_all_the_site_holds_and_takes_nothing_out_of_the_theme() {
		$custom = array(
			'settings' => array(
				'color' => array(
					'palette' => array(
						'theme'  => array(
							array(
								'slug'  => 'contrast',
								'color' => '#222222',
								'name'  => 'Contrast',
							),
						),
						'custom' => array(
							array(
								'slug'  => 'custom-accent',
								'color' => '#cc0000',
								'name'  => 'Accent',
							),
						),
					),
				),
			),
			'styles'   => array( 'typography' => array( 'lineHeight' => '1.9' ) ),
		);
		Pattern_Builder_Save_To_Theme::set_enabled( false );
		$this->save( $custom );
		Pattern_Builder_Save_To_Theme::set_enabled( true );
		$core = $this->outcome();

		// A save of what is there changes nothing: none of it is that save's.
		$response = $this->save( $custom );
		$this->assertArrayNotHasKey( Pattern_Builder_Save_To_Theme::RESPONSE_FIELD, $response->get_data() );
		$this->assertSame( self::THEME_JSON, $this->file() );

		// The person's word to write it all.
		$request = new WP_REST_Request( 'PUT', '/wp/v2/global-styles/' . $this->post_id() );
		$request->set_header( 'X-Pattern-Builder-Styles-Base', Pattern_Builder_Styles_To_Theme::base_token() );
		$request->set_header( 'X-Pattern-Builder-Save-To-Theme', '1' );
		$request->set_param( 'settings', $custom['settings'] );
		$request->set_param( 'styles', $custom['styles'] );
		$response = rest_get_server()->dispatch( $request );

		$saved = $response->get_data()[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ];
		$this->assertSame( 'theme.json', $saved['path'] );
		$file = $this->data();
		$this->assertSame( '1.9', $file['styles']['typography']['lineHeight'] );
		$this->assertSame( array( 'base', 'contrast', 'custom-accent' ), wp_list_pluck( $file['settings']['color']['palette'], 'slug' ) );
		$this->assertSame( '#222222', $file['settings']['color']['palette'][1]['color'] );
		// The site's list had done without Base, which the file keeps: so the site keeps its list, and says so.
		$this->assertStringContainsString( 'settings.color.palette: base', implode( ' ', $saved['notes'] ) );
		$this->assertSame( array( 'contrast', 'custom-accent' ), wp_list_pluck( $this->kept()['settings']['color']['palette']['theme'], 'slug' ) );
		$this->assertArrayNotHasKey( 'custom', $this->kept()['settings']['color']['palette'] );
		$this->assertArrayNotHasKey( 'styles', $this->kept() );
		// The front end is as it was; a color that was the site's is the theme's now.
		$this->assertSame( $core[0], $this->outcome()[0] );
	}

	public function test_a_variation_named_by_the_editor_takes_whatever_was_done_to_it() {
		$dark = $this->dark();

		$edited = array(
			'settings' => array( 'color' => array( 'palette' => array( 'theme' => array( $dark['settings']['color']['palette']['theme'][0] ) ) ) ),
			'styles'   => array( 'color' => array( 'text' => '#fafafa' ) ),
		);
		$edited['settings']['color']['palette']['theme'][0]['color'] = '#0a0a0a';

		$response = $this->save( $edited, 'Dark' );

		$this->assertSame( 'styles/dark.json', $response->get_data()[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ]['path'] );
		$this->assertSame( self::THEME_JSON, $this->file() );
		$file = $this->data( 'styles/dark.json' );
		$this->assertSame( array( 'text' => '#fafafa' ), $file['styles']['color'] );
		$this->assertSame( array( 'base' ), wp_list_pluck( $file['settings']['color']['palette'], 'slug' ) );
	}

	public function test_a_variation_without_a_title_goes_by_its_files_name_as_core_has_it() {
		wp_mkdir_p( $this->theme_dir . '/styles' );
		$plain = "{\n\t\"version\": 3,\n\t\"settings\": { \"layout\": { \"contentSize\": \"900px\" } },\n\t\"styles\": { \"color\": { \"background\": \"#ccddee\", \"text\": \"#001122\" }, \"spacing\": { \"blockGap\": \"2rem\" } }\n}\n";
		file_put_contents( $this->theme_dir . '/styles/plain.json', $plain );
		Pattern_Builder_Theme_Json::forget();

		$chosen = null;
		foreach ( WP_Theme_JSON_Resolver::get_style_variations() as $variation ) {
			if ( 'plain' === $variation['title'] ) {
				$chosen = array(
					'settings' => $variation['settings'],
					'styles'   => $variation['styles'],
				);
			}
		}
		$this->assertNotNull( $chosen );
		$chosen['styles']['color']['text'] = '#000000';

		$response = $this->save( $chosen, 'plain' );

		$this->assertSame( 'styles/plain.json', $response->get_data()[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ]['path'] );
		$this->assertSame( str_replace( '#001122', '#000000', $plain ), $this->file( 'styles/plain.json' ) );
		$this->assertSame( self::THEME_JSON, $this->file() );
	}

	public function test_styles_that_come_to_resemble_a_variation_are_the_themes_own() {
		wp_mkdir_p( $this->theme_dir . '/styles' );
		$warm = '{ "version": 3, "title": "Warm", "settings": { "layout": { "contentSize": "700px" } }, "styles": { "color": { "background": "#fff8f0" }, "typography": { "lineHeight": "1.6" }, "elements": { "link": { "color": { "text": "#aa5500" } } } } }';
		file_put_contents( $this->theme_dir . '/styles/warm.json', $warm );
		Pattern_Builder_Theme_Json::forget();

		// Three of Warm's four values, set by hand on the theme's own styles.
		$response = $this->save(
			array(
				'settings' => array( 'layout' => array( 'contentSize' => '700px' ) ),
				'styles'   => array(
					'typography' => array( 'lineHeight' => '1.6' ),
					'color'      => array(
						'background' => '#fff8f0',
						'text'       => '#222222',
					),
				),
			)
		);

		$this->assertSame( 'theme.json', $response->get_data()[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ]['path'] );
		$this->assertSame( $warm, $this->file( 'styles/warm.json' ) );
		$this->assertSame( '700px', $this->data()['settings']['layout']['contentSize'] );
		$this->assertArrayNotHasKey( 'styles', $this->kept() );

		// And all four: still theirs, with no word and no copy of Warm on the site before.
		$response = $this->save( array( 'styles' => array( 'elements' => array( 'link' => array( 'color' => array( 'text' => '#aa5500' ) ) ) ) ) );
		$this->assertSame( 'theme.json', $response->get_data()[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ]['path'] );
		$this->assertSame( $warm, $this->file( 'styles/warm.json' ) );
	}

	public function test_a_name_the_theme_has_no_variation_of_is_no_word_at_all() {
		$this->dark();

		foreach ( array( 'No Such Variation', '../../x', 'styles/dark.json', 'dark' ) as $index => $forged ) {
			$response = $this->save( array( 'styles' => array( 'typography' => array( 'lineHeight' => '1.5' . $index ) ) ), $forged );
			$this->assertSame( 'theme.json', $response->get_data()[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ]['path'] );
			$this->assertSame( self::DARK, $this->file( 'styles/dark.json' ) );
		}
	}

	public function test_a_variation_the_site_uses_is_its_file_whatever_else_the_site_keeps() {
		$dark = $this->dark();
		$font = array(
			'slug'       => 'inter',
			'name'       => 'Inter',
			'fontFamily' => 'Inter, sans-serif',
			'fontFace'   => array(
				array(
					'fontFamily' => 'Inter',
					'src'        => wp_get_upload_dir()['baseurl'] . '/fonts/inter.woff2',
				),
			),
		);

		// Chosen, with a font from the library, which stays on the site.
		$with_font = $dark;
		$with_font['settings']['typography']['fontFamilies']['custom'] = array( $font );
		$this->save( $with_font, 'Dark' );
		$this->assertSame( array( $font ), $this->kept()['settings']['typography']['fontFamilies']['custom'] );
		$this->assertSame( self::DARK, $this->file( 'styles/dark.json' ) );

		// Sessions later, with no word from the editor: still the variation's.
		foreach ( array( '#111111', '#121212', '#131313' ) as $color ) {
			$edited                                  = $this->kept();
			$edited['styles']['color']['background'] = $color;
			$response                                = $this->save(
				array(
					'settings' => $edited['settings'],
					'styles'   => $edited['styles'],
				)
			);

			$this->assertSame( 'styles/dark.json', $response->get_data()[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ]['path'] );
			$this->assertSame( $color, $this->data( 'styles/dark.json' )['styles']['color']['background'] );
			$this->assertSame( array( $font ), $this->kept()['settings']['typography']['fontFamilies']['custom'] );
			$this->assertSame( self::THEME_JSON, $this->file() );
		}
	}

	public function test_a_value_taken_out_of_a_chosen_variation_is_out_of_its_file_or_said_to_be_kept() {
		foreach ( array( 'named', 'the site’s copy', 'the site’s copy, filtered' ) as $how ) {
			remove_filter( 'map_meta_cap', array( $this, 'no_unfiltered_html' ), 10 );
			wp_set_current_user( get_current_user_id() );
			$dark = $this->dark();
			$this->save(
				array(
					'settings' => array(),
					'styles'   => array(),
				),
				''
			);
			if ( 'named' !== $how ) {
				$this->save( $dark, 'Dark' );
			}
			if ( 'the site’s copy, filtered' === $how ) {
				$this->lose_unfiltered_html();
			}

			$edited = $dark;
			unset( $edited['styles']['typography'] );
			array_pop( $edited['settings']['color']['palette']['theme'] );

			$response = $this->save( $edited, 'named' === $how ? 'Dark' : null );
			$file     = $this->data( 'styles/dark.json' );
			$notes    = isset( $response->get_data()[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ] ) ? implode( ' ', $response->get_data()[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ]['notes'] ) : '';

			if ( 'the site’s copy, filtered' === $how ) {
				$this->assertSame( self::DARK, $this->file( 'styles/dark.json' ), $how );
				$this->assertStringContainsString( 'styles.typography.lineHeight', $notes, $how );
				$this->assertStringContainsString( 'settings.color.palette: contrast', $notes, $how );
				$this->assertStringContainsString( 'unfiltered HTML', $notes, $how );
			} else {
				$this->assertArrayNotHasKey( 'typography', $file['styles'], $how );
				$this->assertSame( array( 'base' ), wp_list_pluck( $file['settings']['color']['palette'], 'slug' ), $how );
			}
			$this->assertSame( self::THEME_JSON, $this->file(), $how );
		}
	}

	public function test_a_save_made_over_files_that_have_since_changed_is_refused() {
		$handed = $this->handed();
		$loaded = Pattern_Builder_Styles_To_Theme::base_token();

		// Meanwhile, in another tab or from git: a color added, another changed.
		$theme                                   = json_decode( self::THEME_JSON, true );
		$theme['settings']['color']['palette'][1]['color'] = '#00ff00';
		$theme['settings']['color']['palette'][]            = array(
			'slug'  => 'brand',
			'color' => '#bada55',
			'name'  => 'Brand',
		);
		$changed                                 = wp_json_encode( $theme, JSON_PRETTY_PRINT );
		file_put_contents( $this->theme_dir . '/theme.json', $changed );
		$before = $this->kept();

		$palette             = $handed['color']['palette']['theme'];
		$palette[0]['color'] = '#fafafa';
		$response            = $this->save( array( 'settings' => array( 'color' => array( 'palette' => array( 'theme' => $palette ) ) ) ), null, $loaded );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'pattern_builder_theme_changed', $response->get_data()['code'] );
		$this->assertSame( $changed, $this->file() );
		$this->assertSame( $before, $this->kept() );
	}

	public function test_what_the_styles_are_read_from_is_the_same_however_the_files_are_set_out() {
		$token = Pattern_Builder_Styles_To_Theme::base_token();

		// Set out another way, and with another list of templates: the same styles.
		$theme                  = json_decode( self::THEME_JSON, true );
		$theme['templateParts'] = array();
		file_put_contents( $this->theme_dir . '/theme.json', wp_json_encode( $theme ) );
		$this->assertSame( $token, Pattern_Builder_Styles_To_Theme::base_token() );

		// In another language the editor is handed other names, and the files are the same files.
		add_filter( 'gettext_with_context', array( $this, 'in_german' ), 10, 2 );
		$this->assertSame( $token, Pattern_Builder_Styles_To_Theme::base_token() );
		remove_filter( 'gettext_with_context', array( $this, 'in_german' ), 10 );

		// With its keys moved about by hand, too.
		$moved             = $theme;
		$moved['settings'] = array_reverse( $theme['settings'], true );
		file_put_contents( $this->theme_dir . '/theme.json', wp_json_encode( array_reverse( $moved, true ) ) );
		$this->assertSame( $token, Pattern_Builder_Styles_To_Theme::base_token() );

		// Another version of the schema is another meaning.
		file_put_contents( $this->theme_dir . '/theme.json', wp_json_encode( array( 'version' => 2 ) + $theme ) );
		$this->assertNotSame( $token, Pattern_Builder_Styles_To_Theme::base_token() );

		$theme['styles']['color']['text'] = '#123456';
		file_put_contents( $this->theme_dir . '/theme.json', wp_json_encode( $theme ) );
		$this->assertNotSame( $token, Pattern_Builder_Styles_To_Theme::base_token() );

		wp_mkdir_p( $this->theme_dir . '/styles' );
		$token = Pattern_Builder_Styles_To_Theme::base_token();
		file_put_contents( $this->theme_dir . '/styles/new.json', '{ "version": 3, "title": "New" }' );
		$this->assertNotSame( $token, Pattern_Builder_Styles_To_Theme::base_token() );
	}

	public function test_a_save_that_does_not_say_what_it_was_made_over_only_adds() {
		$handed = $this->handed();

		$palette             = array( $handed['color']['palette']['theme'][0] );
		$palette[0]['color'] = '#fafafa';
		$palette[]           = array(
			'slug'  => 'brand',
			'color' => '#bada55',
			'name'  => 'Brand',
		);

		$response = $this->save(
			array(
				'settings' => array( 'color' => array( 'palette' => array( 'theme' => $palette ) ) ),
				'styles'   => array(
					'color'      => array( 'text' => '#333333' ),
					'typography' => array( 'lineHeight' => '1.5' ),
				),
			),
			null,
			null
		);

		$this->assertSame( 200, $response->get_status() );
		$file = $this->data();
		// A new preset and a new value are added; nothing the theme has is written over or removed.
		$this->assertSame( array( 'base', 'contrast', 'brand' ), wp_list_pluck( $file['settings']['color']['palette'], 'slug' ) );
		$this->assertSame( '#ffffff', $file['settings']['color']['palette'][0]['color'] );
		$this->assertSame( 'var(--wp--preset--color--contrast)', $file['styles']['color']['text'] );
		$this->assertSame( '1.5', $file['styles']['typography']['lineHeight'] );
		// And what was not written is on the site, as core would have it, and named.
		$this->assertSame( '#333333', $this->kept()['styles']['color']['text'] );
		$this->assertSame( $palette, $this->kept()['settings']['color']['palette']['theme'] );
		$notes = implode( ' ', $response->get_data()[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ]['notes'] );
		$this->assertStringContainsString( 'settings.color.palette: contrast', $notes );
		$this->assertStringContainsString( 'settings.color.palette: base', $notes );
		$this->assertStringContainsString( 'styles.color.text', $notes );
	}

	public function test_choosing_typography_alone_never_drops_a_font_family_the_theme_has() {
		$theme = json_decode( self::THEME_JSON, true );
		$theme['settings']['typography']['fontFamilies'] = array(
			array(
				'slug'       => 'body',
				'name'       => 'Body',
				'fontFamily' => 'Georgia, serif',
			),
			array(
				'slug'       => 'mono',
				'name'       => 'Mono',
				'fontFamily' => 'monospace',
			),
		);
		$source = wp_json_encode( $theme, JSON_PRETTY_PRINT );
		file_put_contents( $this->theme_dir . '/theme.json', $source );
		wp_mkdir_p( $this->theme_dir . '/styles/typography' );
		file_put_contents( $this->theme_dir . '/styles/typography/grotesk.json', '{ "version": 3, "title": "Grotesk", "settings": { "typography": { "fontFamilies": [ { "slug": "body", "name": "Body", "fontFamily": "Helvetica, sans-serif" } ] } }, "styles": { "typography": { "letterSpacing": "-0.01em" } } }' );
		Pattern_Builder_Theme_Json::forget();

		$grotesk = null;
		foreach ( WP_Theme_JSON_Resolver::get_style_variations() as $variation ) {
			if ( 'Grotesk' === $variation['title'] ) {
				$grotesk = $variation;
			}
		}

		$response = $this->save(
			array(
				'settings' => $grotesk['settings'],
				'styles'   => $grotesk['styles'],
			),
			''
		);

		$this->assertSame( 200, $response->get_status() );
		$saved = $response->get_data()[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ];
		$file  = $this->data();

		// What the preset sets is written; the list it would put in place of the theme's is the site's.
		$this->assertSame( 'theme.json', $saved['path'] );
		$this->assertSame( '-0.01em', $file['styles']['typography']['letterSpacing'] );
		$this->assertSame( array( 'body', 'mono' ), wp_list_pluck( $file['settings']['typography']['fontFamilies'], 'slug' ) );
		$this->assertSame( 'Helvetica, sans-serif', $file['settings']['typography']['fontFamilies'][0]['fontFamily'] );
		$this->assertSame( array( 'body' ), wp_list_pluck( $this->kept()['settings']['typography']['fontFamilies']['theme'], 'slug' ) );
		$this->assertArrayNotHasKey( 'styles', $this->kept() );
		$notes = implode( ' ', $saved['notes'] );
		$this->assertStringContainsString( '“Grotesk”', $notes );
		$this->assertStringContainsString( 'mono', $notes );

		// And the next change, to something else, is written like any other.
		$again                                             = $this->kept();
		$again['styles']['elements']['link']['color']['text'] = '#123456';
		$response = $this->save(
			array(
				'settings' => $again['settings'],
				'styles'   => $again['styles'],
			)
		);
		$saved = $response->get_data()[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ];
		$this->assertSame( 'theme.json', $saved['path'] );
		$this->assertSame( array(), $saved['notes'] );
		$this->assertSame( '#123456', $this->data()['styles']['elements']['link']['color']['text'] );
		$this->assertSame( array( 'body', 'mono' ), wp_list_pluck( $this->data()['settings']['typography']['fontFamilies'], 'slug' ) );
	}

	public function test_a_preset_without_a_slug_never_takes_the_place_of_the_files_list() {
		$handed = $this->handed();

		$palette   = $handed['color']['palette']['theme'];
		$palette[] = array(
			'color' => '#abcdef',
			'name'  => 'No slug',
		);
		unset( $palette[1] );

		$this->save( array( 'settings' => array( 'color' => array( 'palette' => array( 'theme' => array_values( $palette ) ) ) ) ) );

		$file = $this->data()['settings']['color']['palette'];
		$this->assertSame( array( 'base' ), wp_list_pluck( array_filter( $file, static function ( $entry ) { return isset( $entry['slug'] ); } ), 'slug' ) );
		$this->assertSame( 'No slug', end( $file )['name'] );
	}

	public function test_a_preset_someone_whose_saves_are_filtered_took_out_is_kept_and_said_to_be() {
		$handed = $this->handed();
		$this->lose_unfiltered_html();

		$response = $this->save( array( 'settings' => array( 'color' => array( 'palette' => array( 'theme' => array( $handed['color']['palette']['theme'][0] ) ) ) ), 'styles' => array( 'typography' => array( 'lineHeight' => '1.5' ) ) ) );

		$this->assertSame( array( 'base', 'contrast' ), wp_list_pluck( $this->data()['settings']['color']['palette'], 'slug' ) );
		$notes = implode( ' ', $response->get_data()[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ]['notes'] );
		$this->assertStringContainsString( 'settings.color.palette: contrast', $notes );
		$this->assertStringContainsString( 'unfiltered HTML', $notes );
	}

	public function test_going_back_to_the_themes_own_styles_and_changing_them_leaves_the_variation_alone() {
		$dark = $this->dark();
		$this->save( $dark );

		// The editor says the theme's own styles were chosen; and says nothing, from a client that is not the editor.
		foreach ( array( '', null ) as $chosen ) {
			$this->save( $dark );
			$response = $this->save(
				array(
					'settings' => array(),
					'styles'   => array( 'typography' => array( 'lineHeight' => '1.3' ) ),
				),
				$chosen
			);

			$this->assertSame( 200, $response->get_status() );
			$this->assertSame( self::DARK, $this->file( 'styles/dark.json' ) );
		}
	}

	public function test_choosing_colors_alone_writes_them_into_the_owning_file_and_says_so() {
		wp_mkdir_p( $this->theme_dir . '/styles/colors' );
		file_put_contents( $this->theme_dir . '/styles/colors/sunrise.json', '{ "version": 3, "title": "Sunrise", "settings": { "color": { "palette": [ { "slug": "base", "color": "#fff3e0", "name": "Base" }, { "slug": "contrast", "color": "#3e2723", "name": "Contrast" } ] } } }' );
		Pattern_Builder_Theme_Json::forget();

		$sunrise = null;
		foreach ( WP_Theme_JSON_Resolver::get_style_variations() as $variation ) {
			if ( 'Sunrise' === $variation['title'] ) {
				$sunrise = $variation;
			}
		}

		$response = $this->save( array( 'settings' => $sunrise['settings'] ) );

		// Its colors are the theme's colors under other values: all of it is written, and nothing is left to say.
		$this->assertSame( 'theme.json', $response->get_data()[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ]['path'] );
		$this->assertSame( array(), $response->get_data()[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ]['notes'] );
		$this->assertSame( '#fff3e0', $this->data()['settings']['color']['palette'][0]['color'] );
		$this->assertArrayNotHasKey( 'settings', $this->kept() );
	}

	/**
	 * The theme's presets as the editor is handed them.
	 *
	 * @return array The `settings` of the theme's own styles.
	 */
	private function handed() {
		Pattern_Builder_Theme_Json::forget();

		return rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/wp/v2/global-styles/themes/' . get_stylesheet() ) )->get_data()['settings'];
	}

	public function test_a_theme_preset_wordpress_stands_in_for_survives_a_change_to_another() {
		$theme = json_decode( self::THEME_JSON, true );
		$theme['settings']['color']['palette'][]    = array(
			'slug'  => 'black',
			'color' => '#0b0b0b',
			'name'  => 'Black',
		);
		$theme['settings']['color']['gradients']    = array(
			array(
				'slug'     => 'midnight',
				'gradient' => 'linear-gradient(#000,#111)',
				'name'     => 'Midnight',
			),
			array(
				'slug'     => 'dawn',
				'gradient' => 'linear-gradient(#fee,#eef)',
				'name'     => 'Dawn',
			),
		);
		file_put_contents( $this->theme_dir . '/theme.json', wp_json_encode( $theme, JSON_PRETTY_PRINT ) );

		// The editor is handed the theme's lists without what WordPress's own presets stand in for.
		$handed = $this->handed();
		$this->assertSame( array( 'base', 'contrast' ), wp_list_pluck( $handed['color']['palette']['theme'], 'slug' ) );
		$this->assertSame( array( 'dawn' ), wp_list_pluck( $handed['color']['gradients']['theme'], 'slug' ) );
		$this->assertSame( array(), wp_list_pluck( $handed['typography']['fontSizes']['theme'], 'slug' ) );

		$palette             = $handed['color']['palette']['theme'];
		$palette[0]['color'] = '#fafafa';
		$gradients           = $handed['color']['gradients']['theme'];
		$gradients[0]['gradient'] = 'linear-gradient(#fff,#eee)';

		$this->save(
			array(
				'settings' => array(
					'color'      => array(
						'palette'   => array( 'theme' => $palette ),
						'gradients' => array( 'theme' => $gradients ),
					),
					'typography' => array(
						'fontSizes' => array(
							'theme'  => array(),
							'custom' => array(
								array(
									'slug' => 'custom-huge',
									'size' => '4rem',
									'name' => 'Huge',
								),
							),
						),
					),
				),
			)
		);

		$file = $this->data()['settings'];
		$this->assertSame( array( 'base', 'contrast', 'black' ), wp_list_pluck( $file['color']['palette'], 'slug' ) );
		$this->assertSame( '#fafafa', $file['color']['palette'][0]['color'] );
		$this->assertSame( array( 'midnight', 'dawn' ), wp_list_pluck( $file['color']['gradients'], 'slug' ) );
		$this->assertSame( 'linear-gradient(#fff,#eee)', $file['color']['gradients'][1]['gradient'] );
		$this->assertSame( array( 'small', 'large', 'custom-huge' ), wp_list_pluck( $file['typography']['fontSizes'], 'slug' ) );
	}

	public function test_a_preset_the_person_removed_is_removed() {
		$handed = $this->handed();

		$this->save( array( 'settings' => array( 'color' => array( 'palette' => array( 'theme' => array( $handed['color']['palette']['theme'][1] ) ) ) ) ) );

		$this->assertSame( array( 'contrast' ), wp_list_pluck( $this->data()['settings']['color']['palette'], 'slug' ) );
	}

	public function test_someone_whose_saves_are_filtered_removes_no_preset() {
		$theme                                   = json_decode( self::THEME_JSON, true );
		$theme['settings']['color']['palette'][] = array(
			'slug'  => 'bw',
			'color' => '#777777',
			'name'  => 'Black & White',
		);
		$theme['settings']['color']['palette'][] = array(
			'slug'  => 'pick',
			'color' => '#888888',
			'name'  => 'Editor\'s "pick"',
		);
		file_put_contents( $this->theme_dir . '/theme.json', wp_json_encode( $theme, JSON_PRETTY_PRINT ) );
		$handed = $this->handed();
		$this->lose_unfiltered_html();

		$palette             = $handed['color']['palette']['theme'];
		$palette[0]['color'] = '#fafafa';
		unset( $palette[1] );

		$this->assertSame( 200, $this->save( array( 'settings' => array( 'color' => array( 'palette' => array( 'theme' => array_values( $palette ) ) ) ) ) )->get_status() );

		$file = $this->data()['settings']['color']['palette'];
		$this->assertSame( array( 'base', 'contrast', 'bw', 'pick' ), wp_list_pluck( $file, 'slug' ) );
		$this->assertSame( '#fafafa', $file[0]['color'] );
		$this->assertSame( 'Black & White', $file[2]['name'] );
	}

	/**
	 * The `gettext_with_context` filter that gives the theme's preset names a translation.
	 *
	 * @param string $translation The translation so far.
	 * @param string $text        The text.
	 * @return string
	 */
	public function in_german( $translation, $text ) {
		$names = array(
			'Base'     => 'Basis',
			'Contrast' => 'Kontrast',
			'Large'    => 'Gross',
		);

		return isset( $names[ $text ] ) ? $names[ $text ] : $translation;
	}

	public function test_a_translated_name_is_never_written_into_the_theme() {
		file_put_contents( $this->theme_dir . '/style.css', preg_replace( '#\*/#', "Text Domain: pb-template-test\n*/", file_get_contents( $this->theme_dir . '/style.css' ), 1 ) );
		wp_clean_themes_cache();
		wp_get_theme()->cache_delete();
		add_filter( 'gettext_with_context', array( $this, 'in_german' ), 10, 2 );

		$handed = $this->handed();
		$this->assertSame( 'Basis', $handed['color']['palette']['theme'][0]['name'] );

		$palette             = $handed['color']['palette']['theme'];
		$palette[0]['color'] = '#fafafa';
		$palette[1]['name']  = 'Tinte';
		$this->save( array( 'settings' => array( 'color' => array( 'palette' => array( 'theme' => $palette ) ) ) ) );
		remove_filter( 'gettext_with_context', array( $this, 'in_german' ), 10 );

		$file = $this->data()['settings']['color']['palette'];
		$this->assertSame( 'Base', $file[0]['name'] );
		$this->assertSame( '#fafafa', $file[0]['color'] );
		// A name the person gave it is theirs, and is written.
		$this->assertSame( 'Tinte', $file[1]['name'] );
		$this->assertStringContainsString( '{ "slug": "base", "color": "#fafafa", "name": "Base" }', $this->file() );
	}

	public function test_what_wordpress_has_no_name_for_stays_on_the_site_and_is_said() {
		$response = $this->save(
			array(
				'settings' => array( 'futureThing' => array( 'on' => true ) ),
				'styles'   => array(
					'futureProp' => array( 'x' => '1px' ),
					'color'      => array( 'text' => '#010101' ),
				),
			)
		);

		$this->assertSame( '#010101', $this->data()['styles']['color']['text'] );
		$this->assertArrayNotHasKey( 'futureProp', $this->data()['styles'] );
		$this->assertSame( array( 'x' => '1px' ), $this->kept()['styles']['futureProp'] );
		$this->assertSame( array( 'on' => true ), $this->kept()['settings']['futureThing'] );
		$notes = implode( ' ', $response->get_data()[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ]['notes'] );
		$this->assertStringContainsString( 'styles.futureProp', $notes );
		$this->assertStringContainsString( 'settings.futureThing', $notes );
	}

	/**
	 * The `map_meta_cap` filter that takes `edit_css` alone away.
	 *
	 * @param string[] $caps The capabilities needed.
	 * @param string   $cap  The capability asked about.
	 * @return string[]
	 */
	public function no_edit_css( $caps, $cap ) {
		return 'edit_css' === $cap ? array( 'do_not_allow' ) : $caps;
	}

	public function test_css_someone_may_not_edit_stays_where_core_would_have_left_it() {
		Pattern_Builder_Save_To_Theme::set_enabled( false );
		$this->save( array( 'styles' => array( 'css' => '.site-own { color: blue }' ) ) );
		Pattern_Builder_Save_To_Theme::set_enabled( true );

		add_filter( 'map_meta_cap', array( $this, 'no_edit_css' ), 10, 2 );
		wp_set_current_user( get_current_user_id() );
		$this->save(
			array(
				'styles' => array(
					'css'   => '.site-own { color: blue }',
					'color' => array( 'text' => '#222222' ),
				),
			)
		);
		remove_filter( 'map_meta_cap', array( $this, 'no_edit_css' ), 10 );

		$this->assertSame( '.theme-own { margin: 0; }', $this->data()['styles']['css'] );
		$this->assertSame( '#222222', $this->data()['styles']['color']['text'] );
		$this->assertSame( '.site-own { color: blue }', $this->kept()['styles']['css'] );
		Pattern_Builder_Theme_Json::forget();
		$this->assertStringContainsString( '.site-own', wp_get_global_stylesheet( array( 'custom-css' ) ) );
	}

	/**
	 * What a visitor and the editor get from the theme and the site's styles together.
	 *
	 * @return array { the front end's CSS, the editor's settings }
	 */
	private function outcome() {
		Pattern_Builder_Theme_Json::forget();

		return array(
			wp_get_global_stylesheet() . wp_get_global_stylesheet( array( 'custom-css' ) ),
			wp_get_global_settings(),
		);
	}

	/**
	 * What WordPress's own save of some styles would give a visitor and the editor, with the
	 * site's styles put back as they were afterwards.
	 *
	 * @param array $body { settings, styles }.
	 * @return array What `outcome()` returns.
	 */
	private function core_would( $body ) {
		$stood = get_post( $this->post_id() )->post_content;

		Pattern_Builder_Save_To_Theme::set_enabled( false );
		$this->assertSame( 200, $this->save( $body )->get_status() );
		$outcome = $this->outcome();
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
		Pattern_Builder_Theme_Json::forget();

		return $outcome;
	}

	/**
	 * Saves that add presets to a file that has none of their kind.
	 *
	 * @return array[]
	 */
	public function version_2_saves() {
		$sizes = array(
			array(
				'slug' => 'custom-huge',
				'size' => '4rem',
				'name' => 'Huge',
			),
		);

		return array(
			'font sizes'    => array( array( 'settings' => array( 'typography' => array( 'fontSizes' => array( 'custom' => $sizes ) ) ) ), 'settings.typography.fontSizes' ),
			'spacing sizes' => array( array( 'settings' => array( 'spacing' => array( 'spacingSizes' => array( 'custom' => $sizes ) ) ) ), 'settings.spacing.spacingSizes' ),
			'spacing scale' => array( array( 'settings' => array( 'spacing' => array( 'spacingScale' => array( 'steps' => 5 ) ) ) ), 'settings.spacing.spacingScale' ),
		);
	}

	/**
	 * @dataProvider version_2_saves
	 *
	 * @param array  $body  The save.
	 * @param string $where What it adds.
	 */
	public function test_a_version_2_file_keeps_its_meaning( $body, $where ) {
		$version_2 = "{\n\t\"version\": 2,\n\t\"settings\": {\n\t\t\"appearanceTools\": true,\n\t\t\"color\": {\n\t\t\t\"palette\": [\n\t\t\t\t{ \"slug\": \"base\", \"color\": \"#ffffff\", \"name\": \"Base\" }\n\t\t\t]\n\t\t}\n\t}\n}\n";
		file_put_contents( $this->theme_dir . '/theme.json', $version_2 );
		$body['styles'] = array( 'typography' => array( 'lineHeight' => '1.6' ) );

		$core = $this->core_would( $body );
		$this->assertSame( $version_2, $this->file() );

		$response = $this->save( $body );

		$this->assertSame( 2, $this->data()['version'] );
		$this->assertSame( '1.6', $this->data()['styles']['typography']['lineHeight'] );
		$this->assertFalse( _wp_array_get( $this->data(), explode( '.', $where ), false ), 'The file gained what changes its meaning.' );
		$this->assertStringContainsString( $where, implode( ' ', $response->get_data()[ Pattern_Builder_Save_To_Theme::RESPONSE_FIELD ]['notes'] ) );
		$this->assertSame( $core, $this->outcome() );
	}

	public function test_a_version_2_file_that_has_font_sizes_takes_more() {
		file_put_contents( $this->theme_dir . '/theme.json', "{\n\t\"version\": 2,\n\t\"settings\": {\n\t\t\"typography\": {\n\t\t\t\"fontSizes\": [\n\t\t\t\t{ \"slug\": \"big\", \"size\": \"2rem\", \"name\": \"Big\" }\n\t\t\t]\n\t\t}\n\t}\n}\n" );
		$body = array(
			'settings' => array(
				'typography' => array(
					'fontSizes' => array(
						'custom' => array(
							array(
								'slug' => 'custom-huge',
								'size' => '4rem',
								'name' => 'Huge',
							),
						),
					),
				),
			),
		);

		$core = $this->core_would( $body );
		$this->save( $body );

		$this->assertSame( array( 'big', 'custom-huge' ), wp_list_pluck( $this->data()['settings']['typography']['fontSizes'], 'slug' ) );
		$this->assertSame( $core[0], $this->outcome()[0] );
	}

	public function test_turning_appearance_tools_off_over_a_theme_that_has_them_on_does_what_core_does() {
		$body = array( 'settings' => array( 'appearanceTools' => false ) );

		$core = $this->core_would( $body );
		$this->save( $body );

		$this->assertSame( self::THEME_JSON, $this->file() );
		$this->assertSame( $core, $this->outcome() );
	}

	public function test_a_preset_of_the_sites_with_a_wordpress_slug_stays_where_it_wins() {
		$black = array(
			'slug'  => 'black',
			'color' => '#0b0b0b',
			'name'  => 'Black',
		);
		$body  = array( 'settings' => array( 'color' => array( 'palette' => array( 'custom' => array( $black ) ) ) ) );

		$core = $this->core_would( $body );
		$this->save( $body );

		$this->assertSame( self::THEME_JSON, $this->file() );
		$this->assertSame( array( $black ), $this->kept()['settings']['color']['palette']['custom'] );
		$this->assertSame( $core[0], $this->outcome()[0] );
	}

	public function test_a_background_image_from_elsewhere_is_written_without_an_attachments_id() {
		$this->save(
			array(
				'styles' => array(
					'background' => array(
						'backgroundImage' => array(
							'url' => 'https://images.example.com/backdrop.png',
							'id'  => 99,
						),
					),
				),
			)
		);

		$this->assertSame( array( 'url' => 'https://images.example.com/backdrop.png' ), $this->data()['styles']['background']['backgroundImage'] );
	}

	public function test_a_theme_json_that_is_not_json_refuses_the_save_and_is_not_repaired() {
		$broken = "{\n\t\"version\": 3,\n\t\"settings\": { \"appearanceTools\": true, },\n}\n";
		file_put_contents( $this->theme_dir . '/theme.json', $broken );
		Pattern_Builder_Theme_Json::forget();
		$before = $this->kept();

		$response = $this->save( array( 'styles' => array( 'typography' => array( 'lineHeight' => '1.6' ) ) ) );

		$this->assertGreaterThanOrEqual( 400, $response->get_status() );
		$this->assertSame( $broken, $this->file() );
		$this->assertSame( $before, $this->kept() );
	}

	public function test_going_back_to_the_themes_own_styles_writes_nothing() {
		$dark = $this->dark();
		$this->save( $dark );

		$response = $this->save(
			array(
				'settings' => array(),
				'styles'   => array(),
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( self::DARK, $this->file( 'styles/dark.json' ) );
		$this->assertSame( self::THEME_JSON, $this->file() );
		$this->assertArrayNotHasKey( 'styles', $this->kept() );
		$this->assertArrayNotHasKey( 'settings', $this->kept() );
	}

	public function test_someone_who_may_not_edit_css_cannot_remove_a_variations_css() {
		$dark = $this->dark();
		$this->save( $dark );
		$this->lose_unfiltered_html();

		$edited                                  = $dark;
		$edited['styles']['color']['background'] = '#101010';
		$this->assertSame( 200, $this->save( $edited )->get_status() );

		$file = $this->data( 'styles/dark.json' );
		$this->assertSame( '#101010', $file['styles']['color']['background'] );
		$this->assertSame( '.dark-own { margin: 0; }', $file['styles']['css'] );
		$this->assertSame( '1.7', $file['styles']['typography']['lineHeight'] );
	}

	public function test_a_child_theme_takes_only_what_differs_and_the_parent_is_never_written() {
		$this->theme_dir = $this->use_a_template_theme( true );
		$parent          = get_template_directory() . '/theme.json';
		file_put_contents( $parent, self::THEME_JSON );
		unlink( $this->theme_dir . '/theme.json' );
		Pattern_Builder_Theme_Json::forget();

		$response = $this->save(
			array(
				'settings' => array(
					'color' => array(
						'palette' => array(
							'custom' => array(
								array(
									'slug'  => 'custom-accent',
									'color' => '#cc0000',
									'name'  => 'Accent',
								),
							),
						),
					),
				),
				'styles'   => array(
					'color' => array(
						'background' => 'var(--wp--preset--color--base)',
						'text'       => '#222222',
					),
				),
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( self::THEME_JSON, file_get_contents( $parent ) );

		$child = $this->data();
		$this->assertSame( WP_Theme_JSON::LATEST_SCHEMA, $child['version'] );
		$this->assertSame( array( 'text' => '#222222' ), $child['styles']['color'] );
		$this->assertSame( array( 'base', 'contrast', 'custom-accent' ), wp_list_pluck( $child['settings']['color']['palette'], 'slug' ) );
		$this->assertArrayNotHasKey( 'elements', $child['styles'] );
		$this->assertStringStartsWith( "{\n\t\"\$schema\"", $this->file() );
	}

	public function test_a_site_that_cannot_write_the_theme_refuses_the_save_and_changes_nothing() {
		$before = $this->kept();
		add_filter( 'file_mod_allowed', '__return_false' );

		$response = $this->save( array( 'styles' => array( 'typography' => array( 'lineHeight' => '1.6' ) ) ) );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'pattern_builder_file_mods_disallowed', $response->get_data()['code'] );
		$this->assertStringContainsString( 'Save to the theme', $response->get_data()['message'] );
		$this->assertSame( self::THEME_JSON, $this->file() );
		$this->assertSame( $before, $this->kept() );
	}

	public function test_where_nobody_set_the_switch_a_file_that_cannot_be_written_leaves_the_save_to_core() {
		if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
			$this->markTestSkipped( 'Root writes a read-only file.' );
		}

		delete_option( Pattern_Builder_Save_To_Theme::OPTION );
		chmod( $this->theme_dir . '/theme.json', 0444 );
		clearstatcache();
		$this->assertTrue( Pattern_Builder_Save_To_Theme::is_enabled() );

		$response = $this->save( array( 'styles' => array( 'typography' => array( 'lineHeight' => '1.6' ) ) ) );
		chmod( $this->theme_dir . '/theme.json', 0644 );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( self::THEME_JSON, $this->file() );
		$this->assertSame( '1.6', $this->kept()['styles']['typography']['lineHeight'] );
	}

	public function test_a_save_that_fails_after_the_file_was_written_puts_the_file_back() {
		$before = get_post( $this->post_id() )->post_content;
		add_filter( 'wp_insert_post_empty_content', array( $this, 'refuse_the_post' ) );

		$response = $this->save( array( 'styles' => array( 'typography' => array( 'lineHeight' => '1.6' ) ) ) );

		$this->assertGreaterThanOrEqual( 400, $response->get_status() );
		$this->assertSame( self::THEME_JSON, $this->file() );
		clean_post_cache( $this->post_id() );
		$this->assertSame( $before, get_post( $this->post_id() )->post_content );
	}

	public function test_a_theme_json_of_schema_version_one_is_refused() {
		file_put_contents( $this->theme_dir . '/theme.json', '{ "version": 1, "settings": { "border": { "customRadius": true } } }' );
		Pattern_Builder_Theme_Json::forget();

		$response = $this->save( array( 'styles' => array( 'typography' => array( 'lineHeight' => '1.6' ) ) ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'pattern_builder_theme_json_version', $response->get_data()['code'] );
		$this->assertStringContainsString( '"version": 1', $this->file() );
	}

	public function test_a_file_of_schema_version_two_keeps_its_version() {
		file_put_contents( $this->theme_dir . '/theme.json', "{\n\t\"version\": 2,\n\t\"settings\": {\n\t\t\"appearanceTools\": true\n\t}\n}\n" );
		Pattern_Builder_Theme_Json::forget();

		$this->assertSame( 200, $this->save( array( 'styles' => array( 'typography' => array( 'lineHeight' => '1.6' ) ) ) )->get_status() );
		$this->assertSame( "{\n\t\"version\": 2,\n\t\"settings\": {\n\t\t\"appearanceTools\": true\n\t},\n\t\"styles\": {\n\t\t\"typography\": {\n\t\t\t\"lineHeight\": \"1.6\"\n\t\t}\n\t}\n}\n", $this->file() );
	}

	public function test_with_the_switch_off_a_save_is_cores() {
		Pattern_Builder_Save_To_Theme::set_enabled( false );

		$response = $this->save( array( 'styles' => array( 'typography' => array( 'lineHeight' => '1.6' ) ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayNotHasKey( Pattern_Builder_Save_To_Theme::RESPONSE_FIELD, $response->get_data() );
		$this->assertSame( self::THEME_JSON, $this->file() );
		$this->assertSame( '1.6', $this->kept()['styles']['typography']['lineHeight'] );
	}

	public function test_a_request_that_changes_only_the_title_is_cores() {
		$response = $this->save( array( 'title' => 'Custom Styles' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( self::THEME_JSON, $this->file() );
	}

	public function test_the_agents_style_tool_still_refuses_css() {
		$result = Pattern_Builder_Theme_Styles::apply( array( 'css' => 'p { color: red; }' ), 'theme' );

		$this->assertWPError( $result );
		$this->assertSame( 'pb_styles_css_refused', $result->get_error_code() );
		$this->assertSame( self::THEME_JSON, $this->file() );
	}
}
