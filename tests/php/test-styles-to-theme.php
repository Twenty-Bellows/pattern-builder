<?php
/**
 * Save goes to the theme, for styles: the Site Editor's Save of Global Styles.
 *
 * @package PatternBuilder
 */

use TwentyBellows\PatternBuilder\Pattern_Builder_Save_To_Theme;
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
	 * @param array $body { settings, styles }.
	 * @return WP_REST_Response
	 */
	private function save( $body ) {
		$request = new WP_REST_Request( 'PUT', '/wp/v2/global-styles/' . $this->post_id() );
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

		Pattern_Builder_Save_To_Theme::set_enabled( false );
		$this->assertSame( 200, $this->save( $body )->get_status() );
		$this->assertSame( self::THEME_JSON, $this->file() );
		Pattern_Builder_Theme_Json::forget();
		$core = wp_get_global_stylesheet() . wp_get_global_stylesheet( array( 'custom-css' ) );
		$this->assertStringContainsString( '#fafafa', $core );
		$this->assertStringContainsString( '.mine', $core );

		Pattern_Builder_Save_To_Theme::set_enabled( true );
		$this->assertSame( 200, $this->save( $body )->get_status() );
		$this->assertArrayNotHasKey( 'styles', $this->kept() );
		Pattern_Builder_Theme_Json::forget();

		$this->assertSame( $core, wp_get_global_stylesheet() . wp_get_global_stylesheet( array( 'custom-css' ) ) );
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
