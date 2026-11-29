<?php
/**
 * Which places fill the overrides of a pattern: what a save that turns one off, or renames
 * it, would send back to the pattern's own content.
 *
 * @package PatternBuilder
 */

use TwentyBellows\PatternBuilder\Abstract_Pattern;
use TwentyBellows\PatternBuilder\Pattern_File_Store;

class Test_Filled_Overrides extends Pattern_Test_Case {

	const ROUTE = '/pattern-builder/v1/filled-overrides';

	/**
	 * A pattern with two blocks that allow overrides, Title and Price.
	 */
	const CONTENT = '<!-- wp:heading {"metadata":{"name":"Title","bindings":{"__default":{"source":"core/pattern-overrides"}}}} -->
<h2 class="wp-block-heading">Title</h2>
<!-- /wp:heading -->

<!-- wp:paragraph {"metadata":{"name":"Price","bindings":{"__default":{"source":"core/pattern-overrides"}}}} -->
<p>Price</p>
<!-- /wp:paragraph -->';

	/**
	 * The active theme's directory: one the test built, never the suite's fixture theme.
	 *
	 * @var string
	 */
	private $theme_dir = '';

	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->theme_dir = $this->use_a_template_theme();
		mkdir( $this->theme_dir . '/patterns' );

		$saved = ( new Pattern_File_Store() )->update_theme_pattern(
			new Abstract_Pattern(
				array(
					'name'    => 'pb-template-test/card',
					'title'   => 'Card',
					'content' => self::CONTENT,
					'source'  => 'theme',
					'synced'  => true,
				)
			)
		);
		$this->assertNotWPError( $saved );
	}

	/**
	 * A page holding some markup.
	 *
	 * @param string $title   The page's title.
	 * @param string $content Block markup.
	 * @return int Post ID.
	 */
	private function page( $title, $content ) {
		return self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_title'   => $title,
				'post_content' => $content,
			)
		);
	}

	/**
	 * Ask the route.
	 *
	 * @param array $params Query parameters.
	 * @return WP_REST_Response
	 */
	private function ask( array $params ) {
		$request = new WP_REST_Request( 'GET', self::ROUTE );
		$request->set_query_params( $params );

		return rest_get_server()->dispatch( $request );
	}

	public function test_it_names_the_places_that_fill_a_theme_patterns_overrides_and_what_each_fills() {
		$both  = $this->page( 'Both', '<!-- wp:pattern {"slug":"pb-template-test/card","content":{"Title":{"content":"Mine"},"Price":{"content":"£5"}}} /-->' );
		$price = $this->page( 'Price only', '<!-- wp:pattern {"slug":"pb-template-test/card","content":{"Price":{"content":"£9"}}} /-->' );
		$this->page( 'As it comes', '<!-- wp:pattern {"slug":"pb-template-test/card"} /-->' );
		$file = $this->theme_dir . '/patterns/card.php';
		$was  = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		$response = $this->ask(
			array(
				'type'  => 'theme',
				'id'    => 'pb-template-test/card',
				'names' => array( 'Title' ),
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'places' => array(
					array(
						'kind'     => 'post',
						'id'       => $both,
						'title'    => 'Both',
						'postType' => 'page',
						'names'    => array( 'Title' ),
					),
				),
			),
			$response->get_data()
		);

		$places = $this->ask(
			array(
				'type'  => 'theme',
				'id'    => 'pb-template-test/card',
				'names' => array( 'Title', 'Price', 'Never there' ),
			)
		)->get_data()['places'];

		$this->assertSame( array( $both, $price ), wp_list_pluck( $places, 'id' ) );
		$this->assertSame( array( array( 'Title', 'Price' ), array( 'Price' ) ), wp_list_pluck( $places, 'names' ) );
		$this->assertSame( $was, file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	public function test_it_answers_with_no_places_when_nothing_fills_the_names() {
		$this->page( 'As it comes', '<!-- wp:pattern {"slug":"pb-template-test/card"} /-->' );

		$this->assertSame(
			array( 'places' => array() ),
			$this->ask(
				array(
					'type'  => 'theme',
					'id'    => 'pb-template-test/card',
					'names' => array( 'Title' ),
				)
			)->get_data()
		);
	}

	public function test_it_names_a_template_part_that_fills_them() {
		file_put_contents( $this->theme_dir . '/parts/header.html', '<!-- wp:pattern {"slug":"pb-template-test/card","content":{"Title":{"content":"Footer"}}} /-->' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$places = $this->ask(
			array(
				'type'  => 'theme',
				'id'    => 'pb-template-test/card',
				'names' => array( 'Title' ),
			)
		)->get_data()['places'];

		$this->assertCount( 1, $places );
		$this->assertSame( 'template-part', $places[0]['kind'] );
		$this->assertSame( array( 'Title' ), $places[0]['names'] );
	}

	public function test_it_answers_for_a_user_pattern() {
		$block = self::factory()->post->create(
			array(
				'post_type'    => 'wp_block',
				'post_content' => self::CONTENT,
			)
		);
		$page  = $this->page( 'Uses the block', '<!-- wp:block {"ref":' . $block . ',"content":{"Title":{"content":"Mine"}}} /-->' );

		$places = $this->ask(
			array(
				'type'  => 'user',
				'id'    => (string) $block,
				'names' => array( 'Title', 'Price' ),
			)
		)->get_data()['places'];

		$this->assertSame( array( $page ), wp_list_pluck( $places, 'id' ) );
		$this->assertSame( array( array( 'Title' ) ), wp_list_pluck( $places, 'names' ) );
	}

	public function test_a_pattern_that_is_not_there_is_not_found() {
		$this->assertSame(
			404,
			$this->ask(
				array(
					'type'  => 'theme',
					'id'    => 'pb-template-test/nothing',
					'names' => array( 'Title' ),
				)
			)->get_status()
		);
		$this->assertSame(
			404,
			$this->ask(
				array(
					'type'  => 'user',
					'id'    => (string) $this->page( 'A page', '' ),
					'names' => array( 'Title' ),
				)
			)->get_status()
		);
	}

	public function test_only_someone_who_may_save_the_pattern_may_ask() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame(
			403,
			$this->ask(
				array(
					'type'  => 'theme',
					'id'    => 'pb-template-test/card',
					'names' => array( 'Title' ),
				)
			)->get_status()
		);

		$block = self::factory()->post->create( array( 'post_type' => 'wp_block' ) );

		$this->assertSame(
			200,
			$this->ask(
				array(
					'type'  => 'user',
					'id'    => (string) $block,
					'names' => array( 'Title' ),
				)
			)->get_status()
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertSame(
			403,
			$this->ask(
				array(
					'type'  => 'user',
					'id'    => (string) $block,
					'names' => array( 'Title' ),
				)
			)->get_status()
		);
	}

	public function test_the_names_are_required() {
		$this->assertSame(
			400,
			$this->ask(
				array(
					'type' => 'theme',
					'id'   => 'pb-template-test/card',
				)
			)->get_status()
		);
	}

	/**
	 * Save the pattern through its route.
	 *
	 * @param array $params Body parameters.
	 * @return WP_REST_Response
	 */
	private function save( array $params ) {
		$request = new WP_REST_Request( 'PUT', '/pattern-builder/v1/patterns/pb-template-test/card' );
		$request->set_body_params( $params );

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * The pattern's markup with the heading's name changed.
	 *
	 * @return string Block markup.
	 */
	private function renamed() {
		return str_replace( '"name":"Title"', '"name":"Headline"', self::CONTENT );
	}

	public function test_a_save_that_renames_an_override_a_page_fills_is_refused_with_the_places() {
		$page = $this->page( 'Fills the title', '<!-- wp:pattern {"slug":"pb-template-test/card","content":{"Title":{"content":"Mine"}}} /-->' );
		$file = $this->theme_dir . '/patterns/card.php';
		$was  = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		$response = $this->save( array( 'content' => $this->renamed() ) );
		$error    = $response->get_data();

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'pattern_builder_overrides_in_use', $error['code'] );
		$this->assertStringContainsString( 'Title', $error['message'] );
		$this->assertStringContainsString( 'save the pattern on its own', $error['message'] );
		$this->assertSame( array( 'Title' ), $error['data']['removed'] );
		$this->assertSame( array( 'Headline' ), $error['data']['added'] );
		$this->assertSame(
			array(
				array(
					'kind'     => 'post',
					'id'       => $page,
					'title'    => 'Fills the title',
					'postType' => 'page',
					'names'    => array( 'Title' ),
				),
			),
			$error['data']['places']
		);
		$this->assertSame( $was, file_get_contents( $file ), 'Nothing was written.' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	public function test_the_same_save_goes_ahead_once_it_says_it_was_confirmed() {
		$this->page( 'Fills the title', '<!-- wp:pattern {"slug":"pb-template-test/card","content":{"Title":{"content":"Mine"}}} /-->' );

		$response = $this->save(
			array(
				'content'            => $this->renamed(),
				'confirmedOverrides' => true,
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertStringContainsString( '"name":"Headline"', file_get_contents( $this->theme_dir . '/patterns/card.php' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	public function test_a_save_that_takes_nothing_from_anyone_is_not_asked_about() {
		$this->page( 'Fills the price', '<!-- wp:pattern {"slug":"pb-template-test/card","content":{"Price":{"content":"£5"}}} /-->' );

		// The name that goes is one nothing fills.
		$this->assertSame( 200, $this->save( array( 'content' => $this->renamed() ) )->get_status() );
		// The names stay, and something else changes.
		$this->assertSame( 200, $this->save( array( 'description' => 'A card.' ) )->get_status() );
		$this->assertSame( 200, $this->save( array( 'content' => str_replace( '<p>Price</p>', '<p>From £5</p>', $this->renamed() ) ) )->get_status() );
	}

	public function test_a_name_that_ends_at_its_namespace_is_refused_and_the_pattern_stays() {
		$file = $this->theme_dir . '/patterns/card.php';

		$response = $this->save( array( 'name' => 'pb-template-test/' ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'pattern_builder_invalid_name', $response->get_data()['code'] );
		$this->assertFileExists( $file );
		$this->assertFileDoesNotExist( $this->theme_dir . '/patterns/pb-template-test.php' );
	}

	public function test_a_viewport_width_is_taken_away_by_saving_none() {
		$file = $this->theme_dir . '/patterns/card.php';

		$this->assertSame( 200, $this->save( array( 'viewportWidth' => 1200 ) )->get_status() );
		$this->assertStringContainsString( 'Viewport Width: 1200', file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		// A save that does not mention it leaves it.
		$this->assertSame( 200, $this->save( array( 'description' => 'A card.' ) )->get_status() );
		$this->assertStringContainsString( 'Viewport Width: 1200', file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		$request = new WP_REST_Request( 'PUT', '/pattern-builder/v1/patterns/pb-template-test/card' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( array( 'viewportWidth' => null ) ) );

		$this->assertSame( 200, rest_get_server()->dispatch( $request )->get_status() );
		$this->assertStringNotContainsString( 'Viewport Width', file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	public function test_a_save_replaces_the_pattern_file_whole_rather_than_writing_into_it() {
		$file = $this->theme_dir . '/patterns/card.php';
		clearstatcache( true, $file );
		$was = fileinode( $file );

		// A reader holding the file open across the save keeps the file it opened.
		$reader = fopen( $file, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$this->assertSame( 200, $this->save( array( 'description' => 'A card, described.' ) )->get_status() );
		$seen = stream_get_contents( $reader );
		fclose( $reader ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		clearstatcache( true, $file );
		$this->assertNotSame( $was, fileinode( $file ), 'A new file was renamed over the old one.' );
		$this->assertStringContainsString( 'Slug: pb-template-test/card', $seen );
		$this->assertStringNotContainsString( 'A card, described.', $seen );
		$this->assertStringContainsString( 'Description: A card, described.', file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertSame( array(), glob( $this->theme_dir . '/patterns/*.tmp*' ), 'Nothing is left beside it.' );
	}
}
