<?php
/**
 * Tests for what a pattern uses that the theme does not define.
 *
 * @package Pattern_Builder
 */

use TwentyBellows\PatternBuilder\Pattern_Builder_Cloud_Tokens;

/**
 * The one question asked when a pattern comes into the theme: the colors and sizes it uses
 * that the theme's `theme.json` lacks.
 *
 * @covers \TwentyBellows\PatternBuilder\Pattern_Builder_Cloud_Tokens
 * @covers \TwentyBellows\PatternBuilder\Pattern_Builder_API
 */
class Test_Theme_Tokens extends Pattern_Test_Case {
	/**
	 * The directory standing in for the active theme.
	 *
	 * @var string
	 */
	private $theme_dir = '';

	/**
	 * A paragraph in a color the site's Global Styles define, a size the theme defines, and
	 * a color nothing defines.
	 */
	const MARKUP = '<!-- wp:paragraph {"textColor":"site-brand","backgroundColor":"nowhere","fontSize":"theme-big"} --><p class="has-site-brand-color has-nowhere-background-color has-text-color has-background has-theme-big-font-size">Hello</p><!-- /wp:paragraph -->';

	/**
	 * Sets the test up.
	 */
	public function set_up() {
		parent::set_up();

		$this->theme_dir = sys_get_temp_dir() . '/pattern-builder-theme-tokens';
		if ( ! is_dir( $this->theme_dir . '/patterns' ) ) {
			mkdir( $this->theme_dir . '/patterns', 0777, true );
		}
		file_put_contents(
			$this->theme_dir . '/theme.json',
			wp_json_encode(
				array(
					'version'  => 3,
					'settings' => array(
						'typography' => array(
							'fontSizes' => array(
								array(
									'slug' => 'theme-big',
									'name' => 'Theme big',
									'size' => '3rem',
								),
							),
						),
					),
				)
			)
		);
		add_filter( 'stylesheet_directory', array( $this, 'theme_dir' ) );
		add_filter( 'template_directory', array( $this, 'theme_dir' ) );
		// WordPress remembers for the whole process whether a stylesheet has a theme.json, so
		// the stand-in goes by a name nothing has asked about.
		add_filter( 'stylesheet', array( $this, 'stylesheet' ) );
		add_filter( 'theme_file_path', array( $this, 'theme_file_path' ), 10, 2 );
		add_filter( 'wp_theme_json_data_theme', array( $this, 'theme_settings' ) );
		add_filter( 'wp_theme_json_data_user', array( $this, 'site_settings' ) );
		wp_clean_theme_json_cache();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Tears the test down.
	 */
	public function tear_down() {
		remove_filter( 'stylesheet_directory', array( $this, 'theme_dir' ) );
		remove_filter( 'template_directory', array( $this, 'theme_dir' ) );
		remove_filter( 'stylesheet', array( $this, 'stylesheet' ) );
		remove_filter( 'theme_file_path', array( $this, 'theme_file_path' ) );
		remove_filter( 'wp_theme_json_data_theme', array( $this, 'theme_settings' ) );
		remove_filter( 'wp_theme_json_data_user', array( $this, 'site_settings' ) );
		unlink( $this->theme_dir . '/theme.json' );
		wp_clean_theme_json_cache();

		parent::tear_down();
	}

	/**
	 * The directory standing in for the active theme.
	 *
	 * @return string Absolute path.
	 */
	public function theme_dir() {
		return $this->theme_dir;
	}

	/**
	 * The stand-in theme's name.
	 *
	 * @return string A stylesheet no real theme has.
	 */
	public function stylesheet() {
		return 'pattern-builder-theme-tokens';
	}

	/**
	 * Where the stand-in theme's `theme.json` is, for the WordPress versions that ask the
	 * theme rather than the directory whether it has one.
	 *
	 * @param string $path The path core found.
	 * @param string $file The file asked for.
	 * @return string The stand-in's, for `theme.json`.
	 */
	public function theme_file_path( $path, $file ) {
		return 'theme.json' === $file ? $this->theme_dir . '/theme.json' : $path;
	}

	/**
	 * What the stand-in theme's `theme.json` says, as core would have read it.
	 *
	 * @param WP_Theme_JSON_Data $data The theme's data.
	 * @return WP_Theme_JSON_Data The file's.
	 */
	public function theme_settings( $data ) {
		$file = $this->theme_dir . '/theme.json';

		return file_exists( $file ) ? $data->update_with( json_decode( file_get_contents( $file ), true ) ) : $data;
	}

	/**
	 * A color defined in the site's Global Styles and not by the theme.
	 *
	 * @param WP_Theme_JSON_Data $data The site's data.
	 * @return WP_Theme_JSON_Data The data with the color.
	 */
	public function site_settings( $data ) {
		return $data->update_with(
			array(
				'version'  => 3,
				'settings' => array(
					'color' => array(
						'palette' => array(
							array(
								'slug'  => 'site-brand',
								'name'  => 'Site brand',
								'color' => '#123456',
							),
						),
					),
				),
			)
		);
	}

	/**
	 * A preset the site defines can be added; one nothing defines is named and has no value;
	 * one the theme defines is not mentioned.
	 */
	public function test_sorts_what_the_theme_lacks_by_whether_it_has_a_value() {
		$missing = Pattern_Builder_Cloud_Tokens::missing_from_theme( self::MARKUP );

		$this->assertSame(
			array(
				array(
					'type'  => 'color',
					'slug'  => 'site-brand',
					'name'  => 'Site brand',
					'value' => '#123456',
				),
			),
			$missing['addable']
		);
		$this->assertSame(
			array(
				array(
					'type' => 'color',
					'slug' => 'nowhere',
				),
			),
			$missing['unknown']
		);
	}

	/**
	 * Markup that uses only what the theme and WordPress define lacks nothing.
	 */
	public function test_a_pattern_in_the_themes_own_presets_lacks_nothing() {
		$missing = Pattern_Builder_Cloud_Tokens::missing_from_theme( '<!-- wp:paragraph {"fontSize":"theme-big","textColor":"black"} --><p class="has-black-color has-text-color has-theme-big-font-size">Hello</p><!-- /wp:paragraph -->' );

		$this->assertSame( array(), $missing['addable'] );
		$this->assertSame( array(), $missing['unknown'] );
	}

	/**
	 * Markup full of things that look like presets and are not names none: a size written
	 * out, the classes blocks print whatever their colors are, a highlight in a color
	 * written out, and prose about a class.
	 *
	 * @dataProvider data_markup_that_names_no_preset
	 *
	 * @param string $markup Block markup.
	 */
	public function test_names_no_preset_that_is_not_one( $markup ) {
		$this->assertSame( array(), Pattern_Builder_Cloud_Tokens::referenced( $markup ) );
		$this->assertSame(
			array(
				'addable' => array(),
				'unknown' => array(),
			),
			Pattern_Builder_Cloud_Tokens::missing_from_theme( $markup )
		);
	}

	/**
	 * Markup the reader used to mistake for presets.
	 *
	 * @return array[] Cases.
	 */
	public function data_markup_that_names_no_preset() {
		return array(
			'a font size written out'        => array( '<!-- wp:paragraph {"style":{"typography":{"fontSize":"20px"}}} --><p style="font-size:20px">x</p><!-- /wp:paragraph -->' ),
			'a highlight in a written color' => array( '<!-- wp:paragraph --><p>a <mark style="background-color:rgba(0,0,0,0);color:#ff0000" class="has-inline-color">b</mark></p><!-- /wp:paragraph -->' ),
			'social links in written colors' => array( '<!-- wp:social-links {"customIconColor":"#111","iconColorValue":"#111","customIconBackgroundColor":"#eee","iconBackgroundColorValue":"#eee"} --><ul class="wp-block-social-links has-icon-color has-icon-background-color"></ul><!-- /wp:social-links -->' ),
			'the classes every color prints' => array( '<!-- wp:paragraph {"style":{"color":{"text":"#111111","background":"#eeeeee"},"elements":{"link":{"color":{"text":"#111111"}}}}} --><p class="has-text-color has-background has-link-color" style="color:#111111;background-color:#eeeeee">x</p><!-- /wp:paragraph -->' ),
			'prose about a class'            => array( '<!-- wp:paragraph --><p>The class has-brand-color is nice; "fontSize":"huge" and has-huge-font-size too.</p><!-- /wp:paragraph -->' ),
			'a duotone and a shadow'         => array( '<!-- wp:image {"style":{"color":{"duotone":"var:preset|duotone|blue-red"},"shadow":"var:preset|shadow|natural"}} --><figure class="wp-block-image"><img src="" alt=""/></figure><!-- /wp:image -->' ),
		);
	}

	/**
	 * A preset is read wherever a block really names one: an attribute that holds a slug,
	 * on a block inside another too, a `var:preset` value in its styles, and the class of a
	 * highlight.
	 */
	public function test_reads_presets_from_where_blocks_name_them() {
		$markup = '<!-- wp:group {"backgroundColor":"outer","style":{"spacing":{"padding":{"top":"var:preset|spacing|50"}},"elements":{"link":{"color":{"text":"var:preset|color|link-tone"}}}}} --><div class="wp-block-group has-outer-background-color has-background">'
			. '<!-- wp:cover {"overlayColor":"veil","gradient":"dusk"} --><div class="wp-block-cover"></div><!-- /wp:cover -->'
			. '<!-- wp:paragraph {"fontSize":"huge","fontFamily":"serif-one","textColor":"ink","borderColor":"edge"} --><p class="has-ink-color has-text-color has-huge-font-size">a <mark style="background-color:rgba(0,0,0,0)" class="has-inline-color has-marker-color">b</mark></p><!-- /wp:paragraph -->'
			. '<!-- wp:social-links {"iconColor":"glyph","iconBackgroundColor":"disc"} --><ul class="wp-block-social-links has-icon-color has-icon-background-color"></ul><!-- /wp:social-links -->'
			. '</div><!-- /wp:group -->';

		$found = Pattern_Builder_Cloud_Tokens::referenced( $markup );
		sort( $found['color'] );

		$this->assertSame( array( 'disc', 'edge', 'glyph', 'ink', 'link-tone', 'marker', 'outer', 'veil' ), $found['color'] );
		$this->assertSame( array( '50' ), array_map( 'strval', $found['spacing'] ) );
		$this->assertSame( array( 'dusk' ), $found['gradient'] );
		$this->assertSame( array( 'huge' ), $found['fontSize'] );
		$this->assertSame( array( 'serif-one' ), $found['fontFamily'] );
	}

	/**
	 * A theme with no `theme.json` of its own cannot be given a preset, so none is offered:
	 * offered and refused, the color would stop the pattern coming in at all.
	 */
	public function test_offers_nothing_to_a_theme_without_a_theme_json() {
		$post_id = self::factory()->post->create(
			array(
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_content' => self::MARKUP,
			)
		);
		$ask     = function ( $method ) use ( $post_id ) {
			$request = new WP_REST_Request( $method, '/pattern-builder/v1/theme-tokens' );
			$params  = array(
				'type' => 'user',
				'id'   => (string) $post_id,
			);
			'GET' === $method ? $request->set_query_params( $params ) : $request->set_body_params( $params );

			return rest_get_server()->dispatch( $request );
		};

		rename( $this->theme_dir . '/theme.json', $this->theme_dir . '/theme.json.away' );
		$answer = $ask( 'GET' )->get_data();
		$added  = $ask( 'POST' );
		$exists = file_exists( $this->theme_dir . '/theme.json' );
		rename( $this->theme_dir . '/theme.json.away', $this->theme_dir . '/theme.json' );

		$this->assertSame( array(), $answer['addable'] );
		$this->assertContains( 'nowhere', array_column( $answer['unknown'], 'slug' ) );

		// Before 7.2 a theme without a theme.json is not given the site's presets at all, so
		// there the color is one nothing defines rather than one that cannot be added.
		if ( in_array( 'site-brand', array_column( $answer['unknown'], 'slug' ), true ) ) {
			$this->assertSame( array(), $answer['notAddable'] );
		} else {
			$this->assertSame( array( 'site-brand' ), array_column( $answer['notAddable'], 'slug' ) );
			$this->assertSame( 'Your theme has no theme.json, so they can’t be added.', $answer['reason'] );
		}

		$this->assertSame( 200, $added->get_status(), 'Asked to add anyway, it adds nothing and refuses nothing.' );
		$this->assertSame( array(), (array) $added->get_data()['added'] );
		$this->assertFalse( $exists, 'And makes no theme.json.' );
	}

	/**
	 * A theme whose files cannot be changed is not offered a preset either, and is told why
	 * in the guard's words.
	 */
	public function test_offers_nothing_to_a_theme_that_cannot_be_written() {
		$this->register_pattern( 'shop/banner', self::MARKUP );
		$request = new WP_REST_Request( 'GET', '/pattern-builder/v1/theme-tokens' );
		$request->set_query_params(
			array(
				'type' => 'plugin',
				'id'   => 'shop/banner',
			)
		);

		add_filter( 'file_mod_allowed', '__return_false' );
		$answer = rest_get_server()->dispatch( $request )->get_data();
		remove_filter( 'file_mod_allowed', '__return_false' );

		$this->assertSame( array(), $answer['addable'] );
		$this->assertSame( array( 'site-brand' ), array_column( $answer['notAddable'], 'slug' ) );
		$this->assertStringContainsString( 'does not allow file changes', $answer['reason'] );
	}

	/**
	 * An id that is not a post's is not found, rather than read as post zero.
	 */
	public function test_a_site_pattern_is_asked_for_by_a_number() {
		$request = new WP_REST_Request( 'GET', '/pattern-builder/v1/theme-tokens' );
		$request->set_query_params(
			array(
				'type' => 'user',
				'id'   => 'not-a-number',
			)
		);

		$this->assertSame( 404, rest_get_server()->dispatch( $request )->get_status() );
	}

	/**
	 * The route answers for a site pattern, and adding writes the site's value into the
	 * theme's file — a value read on the server, whatever the request carries.
	 */
	public function test_the_route_checks_and_adds_for_a_site_pattern() {
		$post_id = self::factory()->post->create(
			array(
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_content' => self::MARKUP,
			)
		);

		$request = new WP_REST_Request( 'GET', '/pattern-builder/v1/theme-tokens' );
		$request->set_query_params(
			array(
				'type' => 'user',
				'id'   => (string) $post_id,
			)
		);
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'site-brand' ), array_column( $response->get_data()['addable'], 'slug' ) );
		$this->assertSame( array( 'nowhere' ), array_column( $response->get_data()['unknown'], 'slug' ) );

		$request = new WP_REST_Request( 'POST', '/pattern-builder/v1/theme-tokens' );
		$request->set_body_params(
			array(
				'type'    => 'user',
				'id'      => (string) $post_id,
				'addable' => array(
					array(
						'type'  => 'color',
						'slug'  => 'smuggled',
						'value' => 'red',
					),
				),
			)
		);
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertEquals( array( 'color' => array( 'site-brand' ) ), (array) $response->get_data()['added'] );

		$written = json_decode( file_get_contents( $this->theme_dir . '/theme.json' ), true );

		$this->assertSame(
			array(
				array(
					'slug'  => 'site-brand',
					'name'  => 'Site brand',
					'color' => '#123456',
				),
			),
			$written['settings']['color']['palette']
		);
		$this->assertSame( 'theme-big', $written['settings']['typography']['fontSizes'][0]['slug'], 'What the file held is still there.' );
	}

	/**
	 * A plugin's pattern is checked by its registered name, and one that does not exist is
	 * not found.
	 */
	public function test_the_route_checks_a_plugins_pattern() {
		$this->register_pattern( 'shop/banner', self::MARKUP );

		$request = new WP_REST_Request( 'GET', '/pattern-builder/v1/theme-tokens' );
		$request->set_query_params(
			array(
				'type' => 'plugin',
				'id'   => 'shop/banner',
			)
		);
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( array( 'site-brand' ), array_column( $response->get_data()['addable'], 'slug' ) );

		$request->set_query_params(
			array(
				'type' => 'plugin',
				'id'   => 'shop/missing',
			)
		);

		$this->assertSame( 404, rest_get_server()->dispatch( $request )->get_status() );
	}

	/**
	 * Only someone who may change the theme is told what it lacks.
	 */
	public function test_the_route_is_for_those_who_manage_the_theme() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );

		$request = new WP_REST_Request( 'GET', '/pattern-builder/v1/theme-tokens' );
		$request->set_query_params(
			array(
				'type' => 'plugin',
				'id'   => 'shop/banner',
			)
		);

		$this->assertSame( 403, rest_get_server()->dispatch( $request )->get_status() );
	}
}
