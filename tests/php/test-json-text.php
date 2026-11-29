<?php
/**
 * The JSON writer: a change to a file's data changes only the bytes that say it.
 *
 * @package PatternBuilder
 */

use TwentyBellows\PatternBuilder\Pattern_Builder_Json_Text;

class Test_Json_Text extends WP_UnitTestCase {
	/**
	 * Real theme.json and style variation files, and ones written every other way a file
	 * can be: spaces, Windows newlines, a byte order mark, escapes, one line, no last newline.
	 *
	 * @return array[] name => { text }
	 */
	public function samples() {
		$samples = array();
		foreach ( glob( __DIR__ . '/fixtures/json-samples/*.json' ) as $file ) {
			$samples[ basename( $file ) ] = array( file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test fixture.
		}

		$data = array(
			'$schema'  => 'https://schemas.wp.org/trunk/theme.json',
			'version'  => 3,
			'title'    => 'Café',
			'settings' => array(
				'color'  => array(
					'palette' => array(
						array(
							'slug'  => 'base',
							'color' => '#fff',
						),
						array(
							'slug'  => 'contrast',
							'color' => '#000',
						),
					),
				),
				'layout' => array( 'contentSize' => '620px' ),
			),
			'styles'   => array( 'spacing' => array( 'blockGap' => '1.2rem' ) ),
		);

		$pretty = json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The exact bytes are the test.
		$four   = json_encode( $data, JSON_PRETTY_PRINT ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The exact bytes are the test.
		$indent = static function ( $unit ) use ( $pretty ) {
			return preg_replace_callback(
				'/^( +)/m',
				static function ( $found ) use ( $unit ) {
					return str_repeat( $unit, (int) ( strlen( $found[1] ) / 4 ) );
				},
				$pretty
			);
		};
		$two    = $indent( '  ' );
		$tabbed = $indent( "\t" ) . "\n";

		$samples['two spaces, no last newline']            = array( $two );
		$samples['four spaces, escaped slashes and unicode'] = array( $four . "\n" );
		$samples['windows newlines']                       = array( str_replace( "\n", "\r\n", $tabbed ) );
		$samples['byte order mark']                        = array( "\xEF\xBB\xBF" . $tabbed );
		$samples['one line']                               = array( json_encode( $data ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The exact bytes are the test.
		$samples['hand written']                           = array(
			"{\n  \"version\" : 2,\n\n  \"title\": \"A \\u00e9 \\/ b\",\n  \"settings\": { \"spacing\": { \"units\": [ \"px\", \"em\" ] }, \"ratio\": 1.0, \"big\": 1e3 },\n  \"empty\": {},\n  \"list\": [],\n  \"styles\": {\n      \"color\": { \"text\": \"#000\" }\n  }\n}\n\n"
		);

		return $samples;
	}

	/**
	 * What a sample decodes to.
	 *
	 * @param string $text A sample.
	 * @return array
	 */
	private function decoded( $text ) {
		$data = json_decode( 0 === strpos( $text, "\xEF\xBB\xBF" ) ? substr( $text, 3 ) : $text, true );
		$this->assertIsArray( $data );

		return $data;
	}

	/**
	 * The path to the first string in a tree that no other value in the text spells.
	 *
	 * @param array  $data A decoded sample.
	 * @param string $text The sample.
	 * @param array  $path The path so far.
	 * @return array|null
	 */
	private function a_string( $data, $text, $path = array() ) {
		foreach ( $data as $key => $value ) {
			$here = array_merge( $path, array( $key ) );
			if ( is_array( $value ) ) {
				$found = $this->a_string( $value, $text, $here );
				if ( null !== $found ) {
					return $found;
				}
			} elseif ( is_string( $value ) && '' !== $value && 1 === substr_count( $text, '"' . $value . '"' ) ) {
				return $here;
			}
		}

		return null;
	}

	/**
	 * The one stretch of a text that another text does not share with it.
	 *
	 * @param string $from A text.
	 * @param string $to   The text it became.
	 * @return array { removed, added }
	 */
	private function difference( $from, $to ) {
		$prefix = 0;
		$limit  = min( strlen( $from ), strlen( $to ) );
		while ( $prefix < $limit && $from[ $prefix ] === $to[ $prefix ] ) {
			++$prefix;
		}
		$suffix = 0;
		while ( $suffix < $limit - $prefix && $from[ strlen( $from ) - 1 - $suffix ] === $to[ strlen( $to ) - 1 - $suffix ] ) {
			++$suffix;
		}

		return array(
			'removed' => substr( $from, $prefix, strlen( $from ) - $prefix - $suffix ),
			'added'   => substr( $to, $prefix, strlen( $to ) - $prefix - $suffix ),
		);
	}

	/**
	 * @dataProvider samples
	 *
	 * @param string $text A sample.
	 */
	public function test_writing_back_what_was_read_changes_nothing( $text ) {
		$this->assertSame( $text, Pattern_Builder_Json_Text::update( $text, $this->decoded( $text ) ) );
	}

	/**
	 * @dataProvider samples
	 *
	 * @param string $text A sample.
	 */
	public function test_changing_one_value_changes_only_its_bytes( $text ) {
		$data = $this->decoded( $text );
		$path = $this->a_string( $data, $text );
		$this->assertNotNull( $path );

		$old = _wp_array_get( $data, $path );
		_wp_array_set( $data, $path, 'pb-changed' );
		$result = Pattern_Builder_Json_Text::update( $text, $data );

		$this->assertSame( str_replace( '"' . $old . '"', '"pb-changed"', $text ), $result );
	}

	/**
	 * @dataProvider samples
	 *
	 * @param string $text A sample.
	 */
	public function test_adding_a_key_only_inserts( $text ) {
		$data             = $this->decoded( $text );
		$data['pbAdded']  = array(
			'name' => 'New',
			'list' => array( 1, 'two' ),
		);
		$data['settings'] = isset( $data['settings'] ) ? $data['settings'] : array();

		$data['settings']['pbFlag'] = true;

		$result = Pattern_Builder_Json_Text::update( $text, $data );
		$this->assertSame( $data, $this->sorted_like( $this->decoded( $result ), $data ) );

		// Every byte of the original is still there, in order: the result is it with text put in.
		$at = 0;
		for ( $index = 0, $length = strlen( $text ); $index < $length; $index++ ) {
			$at = strpos( $result, $text[ $index ], $at );
			$this->assertNotFalse( $at );
			++$at;
		}
		$this->assertStringContainsString( '"pbAdded"', $result );

		// And taking them out again gives the original back, byte for byte.
		$this->assertSame( $text, Pattern_Builder_Json_Text::update( $result, $this->decoded( $text ) ) );
	}

	/**
	 * @dataProvider samples
	 *
	 * @param string $text A sample.
	 */
	public function test_removing_a_key_removes_only_the_member_and_its_comma( $text ) {
		$data = $this->decoded( $text );
		$keys = array_keys( $data );

		foreach ( $keys as $key ) {
			$without = $data;
			unset( $without[ $key ] );

			$result = Pattern_Builder_Json_Text::update( $text, $without );
			$this->assertSame( $without, $this->decoded( $result ) );

			// One stretch went. Where it starts can be read more than one way when the text
			// repeats, and one of the ways has to be the member, one comma, and whitespace.
			$length = strlen( $text ) - strlen( $result );
			$this->assertGreaterThan( 0, $length );
			$member = false;
			for ( $at = 0; $at + $length <= strlen( $text ); $at++ ) {
				if ( substr( $text, 0, $at ) . substr( $text, $at + $length ) !== $result ) {
					continue;
				}
				$removed = trim( substr( $text, $at, $length ) );
				$removed = ',' === substr( $removed, 0, 1 ) ? substr( $removed, 1 ) : rtrim( $removed, ',' );
				if ( 1 === count( $keys ) || array( $key => $data[ $key ] ) === json_decode( '{' . $removed . '}', true ) ) {
					$member = true;
				}
			}
			$this->assertTrue( $member, "Removing {$key} took something other than the member and its comma." );
		}
	}

	public function test_a_new_member_is_set_out_as_its_siblings_are() {
		$text = "{\n  \"a\": {\n    \"x\": 1\n  },\n  \"units\": [ \"px\", \"em\" ]\n}";

		$result = Pattern_Builder_Json_Text::update(
			$text,
			array(
				'a'     => array(
					'x' => 1,
					'y' => array( 'z' => 'w' ),
				),
				'units' => array( 'px', 'em', 'rem' ),
			)
		);

		$this->assertSame( "{\n  \"a\": {\n    \"x\": 1,\n    \"y\": {\n      \"z\": \"w\"\n    }\n  },\n  \"units\": [ \"px\", \"em\", \"rem\" ]\n}", $result );
	}

	public function test_a_list_keeps_the_items_it_still_has() {
		$text = "{\n\t\"palette\": [\n\t\t{ \"slug\": \"a\", \"color\": \"#AAA\" },\n\t\t{ \"slug\": \"b\", \"color\": \"#BBB\" },\n\t\t{ \"slug\": \"c\", \"color\": \"#CCC\" }\n\t]\n}\n";
		$item = static function ( $slug, $color ) {
			return array(
				'slug'  => $slug,
				'color' => $color,
			);
		};

		$changed = Pattern_Builder_Json_Text::update( $text, array( 'palette' => array( $item( 'a', '#AAA' ), $item( 'b', '#123' ), $item( 'c', '#CCC' ) ) ) );
		$this->assertSame( str_replace( '#BBB', '#123', $text ), $changed );

		$removed = Pattern_Builder_Json_Text::update( $text, array( 'palette' => array( $item( 'a', '#AAA' ), $item( 'c', '#CCC' ) ) ) );
		$this->assertSame( str_replace( "\t\t{ \"slug\": \"b\", \"color\": \"#BBB\" },\n", '', $text ), $removed );

		$appended = Pattern_Builder_Json_Text::update( $text, array( 'palette' => array( $item( 'a', '#AAA' ), $item( 'b', '#BBB' ), $item( 'c', '#CCC' ), $item( 'd', '#DDD' ) ) ) );
		$this->assertSame( str_replace( "\"#CCC\" }\n", "\"#CCC\" },\n\t\t{\n\t\t\t\"slug\": \"d\",\n\t\t\t\"color\": \"#DDD\"\n\t\t}\n", $text ), $appended );

		$first = Pattern_Builder_Json_Text::update( $text, array( 'palette' => array( $item( 'z', '#000' ), $item( 'a', '#AAA' ), $item( 'b', '#BBB' ), $item( 'c', '#CCC' ) ) ) );
		$this->assertStringContainsString( "[\n\t\t{\n\t\t\t\"slug\": \"z\",\n\t\t\t\"color\": \"#000\"\n\t\t},\n\t\t{ \"slug\": \"a\", \"color\": \"#AAA\" },", $first );

		$emptied = Pattern_Builder_Json_Text::update( $text, array( 'palette' => array() ) );
		$this->assertSame( "{\n\t\"palette\": []\n}\n", $emptied );
	}

	public function test_an_empty_object_and_an_empty_list_stay_what_they_were() {
		$text = "{\n\t\"settings\": {},\n\t\"list\": []\n}\n";

		$this->assertSame( $text, Pattern_Builder_Json_Text::update( $text, json_decode( $text, true ) ) );
		$this->assertSame(
			"{\n\t\"settings\": {\n\t\t\"a\": 1\n\t},\n\t\"list\": [\n\t\t\"x\"\n\t]\n}\n",
			Pattern_Builder_Json_Text::update(
				$text,
				array(
					'settings' => array( 'a' => 1 ),
					'list'     => array( 'x' ),
				)
			)
		);
	}

	public function test_numbers_and_escapes_nobody_changed_are_not_rewritten() {
		$text = '{"ratio": 1.0, "big": 1e3, "path": "a\/b", "name": "café", "n": 2}';
		$data = json_decode( $text, true );

		$data['n'] = 3;

		$this->assertSame( '{"ratio": 1.0, "big": 1e3, "path": "a\/b", "name": "café", "n": 3}', Pattern_Builder_Json_Text::update( $text, $data ) );

		$data['other'] = 'x/é';
		$this->assertStringEndsWith( ', "other": "x\/é"}', Pattern_Builder_Json_Text::update( $text, $data ) );
	}

	public function test_text_that_is_not_json_is_written_out_whole() {
		$this->assertSame( array( 'a' => 1 ), json_decode( Pattern_Builder_Json_Text::update( "{ 'a': 1, }\n", array( 'a' => 1 ) ), true ) );
	}

	public function test_a_new_file_is_written_with_tabs_and_a_last_newline() {
		$this->assertSame( "{\n\t\"version\": 3,\n\t\"settings\": {\n\t\t\"a\": [\n\t\t\t1\n\t\t]\n\t}\n}\n", Pattern_Builder_Json_Text::encode( array( 'version' => 3, 'settings' => array( 'a' => array( 1 ) ) ) ) );
	}

	/**
	 * A tree with its keys in another tree's order, so the two can be compared exactly.
	 *
	 * @param mixed $value The tree to order.
	 * @param mixed $like  The tree whose order to take.
	 * @return mixed
	 */
	private function sorted_like( $value, $like ) {
		if ( ! is_array( $value ) || ! is_array( $like ) ) {
			return $value;
		}

		$sorted = array();
		foreach ( $like as $key => $item ) {
			if ( array_key_exists( $key, $value ) ) {
				$sorted[ $key ] = $this->sorted_like( $value[ $key ], $item );
			}
		}

		return $sorted + $value;
	}
}
