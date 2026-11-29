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

	/**
	 * Text that is not JSON.
	 *
	 * @return array[]
	 */
	public function not_json() {
		return array(
			'a trailing comma' => array( "{ \"a\": 1, }\n" ),
			'a comment'        => array( "{\n\t// note\n\t\"a\": 1\n}\n" ),
			'single quotes'    => array( "{ 'a': 1 }" ),
			'nothing'          => array( '' ),
			'half a file'      => array( '{ "a": [ 1, 2' ),
			'too deep'         => array( str_repeat( '[', 600 ) . str_repeat( ']', 600 ) ),
		);
	}

	/**
	 * @dataProvider not_json
	 *
	 * @param string $text Text that is not JSON.
	 */
	public function test_text_that_is_not_json_is_refused_and_never_repaired( $text ) {
		$result = Pattern_Builder_Json_Text::update( $text, array( 'a' => 1 ) );

		$this->assertWPError( $result );
		$this->assertSame( 'pattern_builder_json_invalid', $result->get_error_code() );
	}

	public function test_a_number_json_cannot_say_is_refused() {
		foreach ( array( NAN, INF ) as $number ) {
			$result = Pattern_Builder_Json_Text::update( '{"a": 1}', array( 'a' => $number ) );

			$this->assertWPError( $result );
			$this->assertSame( 'pattern_builder_json_unwritable', $result->get_error_code() );
		}
	}

	public function test_a_space_before_a_comma_is_how_the_next_item_is_set_out_too() {
		$this->assertSame( '{ "a": [ 1 , 2 , 3 ] }', Pattern_Builder_Json_Text::update( '{ "a": [ 1 , 2 ] }', array( 'a' => array( 1, 2, 3 ) ) ) );
		$this->assertFalse( Pattern_Builder_Json_Text::$reformatted );
		$this->assertSame( '{ "a": 1 , "b": 2 , "c": 3 }', Pattern_Builder_Json_Text::update( '{ "a": 1 , "b": 2 }', array( 'a' => 1, 'b' => 2, 'c' => 3 ) ) );
		$this->assertSame( '{ "a": [ 1 ] }', Pattern_Builder_Json_Text::update( '{ "a": [ 1 , 2 ] }', array( 'a' => array( 1 ) ) ) );
		$this->assertSame( "[\n\t1\n\t,\n\t2\n\t,\n\t3\n]", Pattern_Builder_Json_Text::update( "[\n\t1\n\t,\n\t2\n]", array( 1, 2, 3 ) ) );
	}

	public function test_the_inside_of_a_new_value_is_set_out_as_the_file_is() {
		$this->assertSame(
			'{ "a" : [ 1 , 2 ] , "b" : {"x" : [3 , 4] , "y" : 5} }',
			Pattern_Builder_Json_Text::update(
				'{ "a" : [ 1 , 2 ] }',
				array(
					'a' => array( 1, 2 ),
					'b' => array(
						'x' => array( 3, 4 ),
						'y' => 5,
					),
				)
			)
		);
	}

	public function test_presets_are_matched_by_slug_so_only_the_one_that_changed_is_rewritten() {
		$text = "{\n\t\"palette\": [\n\t\t{ \"slug\": \"a\", \"color\": \"#AAA\" },\n\t\t{ \"slug\": \"b\", \"color\": \"#BBB\" },\n\t\t{ \"slug\": \"c\", \"color\": \"#CCC\" },\n\t\t{ \"slug\": \"d\", \"color\": \"#DDD\" }\n\t]\n}\n";
		$item = static function ( $slug, $color ) {
			return array(
				'slug'  => $slug,
				'color' => $color,
			);
		};

		// One removed, a later one changed, one put in between two that stay.
		$result = Pattern_Builder_Json_Text::update( $text, array( 'palette' => array( $item( 'a', '#AAA' ), $item( 'c', '#CCC' ), $item( 'x', '#000' ), $item( 'd', '#123' ) ) ) );

		$this->assertSame(
			"{\n\t\"palette\": [\n\t\t{ \"slug\": \"a\", \"color\": \"#AAA\" },\n\t\t{ \"slug\": \"c\", \"color\": \"#CCC\" },\n\t\t{\n\t\t\t\"slug\": \"x\",\n\t\t\t\"color\": \"#000\"\n\t\t},\n\t\t{ \"slug\": \"d\", \"color\": \"#123\" }\n\t]\n}\n",
			$result
		);
		$this->assertFalse( Pattern_Builder_Json_Text::$reformatted );
	}

	public function test_a_new_empty_value_is_an_object_unless_theme_json_keeps_a_list_there() {
		$result = Pattern_Builder_Json_Text::update(
			"{\n\t\"version\": 3\n}\n",
			array(
				'version'  => 3,
				'settings' => array(
					'custom' => array(),
					'color'  => array( 'palette' => array() ),
				),
				'styles'   => array(),
			)
		);

		$this->assertSame( "{\n\t\"version\": 3,\n\t\"settings\": {\n\t\t\"custom\": {},\n\t\t\"color\": {\n\t\t\t\"palette\": []\n\t\t}\n\t},\n\t\"styles\": {}\n}\n", $result );
	}

	/**
	 * A random document: nested objects and lists of every kind of value.
	 *
	 * @param int $depth How far down it may go.
	 * @return mixed
	 */
	private function random_value( $depth ) {
		$strings = array( 'a', 'x y', '{', '}', ',', ':', '"', '\\', "\n", "\t", '/', 'é', '日本', '</style>', 'http://x/y', '', 'a"b', "\r\n" );
		$keys    = array( 'a', 'b', 'c', 'name', 'slug', 'settings', 'styles', 'palette', 'k"q', 'k\\b', 'ké', 'a b', '{', 'x:y' );

		if ( $depth <= 0 || mt_rand( 0, 9 ) < 4 ) {
			switch ( mt_rand( 0, 7 ) ) {
				case 0:
					return null;
				case 1:
					return (bool) mt_rand( 0, 1 );
				case 2:
					return mt_rand( -500, 500 );
				case 3:
					return mt_rand( -50000, 50000 ) / 1000 + 0.0005;
				default:
					return $strings[ mt_rand( 0, count( $strings ) - 1 ) ] . $strings[ mt_rand( 0, count( $strings ) - 1 ) ];
			}
		}

		$value = array();
		$count = array( 0, 1, 2, 3, 5 )[ mt_rand( 0, 4 ) ];
		$named = (bool) mt_rand( 0, 1 );
		for ( $index = 0; $index < $count; $index++ ) {
			if ( $named ) {
				$value[ $keys[ mt_rand( 0, count( $keys ) - 1 ) ] . ( mt_rand( 0, 2 ) ? '' : 'k' . mt_rand( 0, 50 ) ) ] = $this->random_value( $depth - 1 );
			} else {
				$value[] = mt_rand( 0, 3 ) ? $this->random_value( $depth - 1 ) : array(
					'slug'  => 's' . mt_rand( 0, 6 ),
					'color' => '#' . mt_rand( 100, 999 ),
				);
			}
		}

		return $value;
	}

	/**
	 * A value written the way some file somewhere is: any indentation, any spacing.
	 *
	 * @param mixed  $value  The value.
	 * @param array  $format How to write it.
	 * @param string $indent The indentation so far.
	 * @return string
	 */
	private function written( $value, $format, $indent = '' ) {
		if ( ! is_array( $value ) ) {
			return json_encode( $value, $format['flags'] | JSON_PRESERVE_ZERO_FRACTION ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The exact bytes are the test.
		}

		$list  = array_is_list( $value );
		$items = array();
		foreach ( $value as $key => $item ) {
			$text    = $this->written( $item, $format, $indent . $format['unit'] );
			$items[] = $list ? $text : json_encode( (string) $key, $format['flags'] ) . $format['colon'] . $text; // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The exact bytes are the test.
		}

		$open  = $list ? '[' : '{';
		$close = $list ? ']' : '}';
		if ( ! $items ) {
			return $open . $close;
		}
		if ( $format['inline'] || ( $format['short'] && strlen( implode( '', $items ) ) < 50 && false === strpos( implode( '', $items ), "\n" ) ) ) {
			return $open . $format['pad'] . implode( $format['comma'], $items ) . $format['pad'] . $close;
		}

		$line = $format['newline'] . $indent . $format['unit'];

		return $open . $line . implode( ',' . $line, $items ) . $format['newline'] . $indent . $close;
	}

	/**
	 * A tree with one thing about it changed at random.
	 *
	 * @param mixed $value A tree.
	 * @return mixed
	 */
	private function edited( $value ) {
		if ( is_array( $value ) && $value && mt_rand( 0, 9 ) < 6 ) {
			$keys           = array_keys( $value );
			$key            = $keys[ mt_rand( 0, count( $keys ) - 1 ) ];
			$value[ $key ] = $this->edited( $value[ $key ] );

			return $value;
		}
		if ( ! is_array( $value ) ) {
			return $this->random_value( 2 );
		}

		$list = array_is_list( $value );
		switch ( mt_rand( 0, 6 ) ) {
			case 0:
				if ( $list ) {
					$value[] = $this->random_value( 2 );
				} else {
					$value[ 'n' . mt_rand( 0, 99 ) ] = $this->random_value( 2 );
				}
				return $value;
			case 1:
				if ( $list ) {
					array_unshift( $value, $this->random_value( 2 ) );
				}
				return $value;
			case 2:
				if ( $value ) {
					$keys = array_keys( $value );
					unset( $value[ $keys[ mt_rand( 0, count( $keys ) - 1 ) ] ] );
				}
				return $list ? array_values( $value ) : $value;
			case 3:
				if ( $list ) {
					shuffle( $value );
				}
				return $value;
			case 4:
				if ( $list && $value ) {
					array_splice( $value, mt_rand( 0, count( $value ) ), 0, array( $this->random_value( 2 ) ) );
				}
				return $value;
			case 5:
				return array();
			default:
				return $this->random_value( 2 );
		}
	}

	public function test_random_documents_take_random_changes_without_ever_being_written_out_whole() {
		mt_srand( 20261129 );

		for ( $round = 0; $round < 1500; $round++ ) {
			$document = array(
				'version'  => 3,
				'settings' => $this->random_value( 3 ),
				'styles'   => $this->random_value( 4 ),
			);
			$minified = ! mt_rand( 0, 5 );
			$format   = array(
				'unit'    => array( "\t", '  ', '    ', '   ' )[ mt_rand( 0, 3 ) ],
				'newline' => mt_rand( 0, 4 ) ? "\n" : "\r\n",
				'colon'   => $minified ? ':' : array( ': ', ':', ' : ' )[ mt_rand( 0, 2 ) ],
				'inline'  => $minified,
				'short'   => (bool) mt_rand( 0, 1 ),
				'pad'     => $minified ? '' : array( '', ' ' )[ mt_rand( 0, 1 ) ],
				'comma'   => $minified ? ',' : array( ', ', ',', ' , ' )[ mt_rand( 0, 2 ) ],
				'flags'   => array( 0, JSON_UNESCAPED_SLASHES, JSON_UNESCAPED_UNICODE, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE )[ mt_rand( 0, 3 ) ],
			);
			$text     = ( mt_rand( 0, 11 ) ? '' : "\xEF\xBB\xBF" ) . $this->written( $document, $format ) . array( "\n", '', "\n\n", "\r\n" )[ mt_rand( 0, 3 ) ];
			$read     = $this->decoded( $text );

			$this->assertSame( $text, Pattern_Builder_Json_Text::update( $text, $read ), 'Writing back what was read changed the text.' );

			$data = $read;
			for ( $edit = mt_rand( 1, 3 ); $edit > 0; $edit-- ) {
				$data = $this->edited( $data );
			}
			if ( ! is_array( $data ) ) {
				$data = array( $data );
			}

			$result = Pattern_Builder_Json_Text::update( $text, $data );
			$this->assertIsString( $result );
			$this->assertFalse( Pattern_Builder_Json_Text::$reformatted, "Round {$round} was written out whole:\n{$text}\n" . wp_json_encode( $data ) );
			$this->assertTrue( Pattern_Builder_Json_Text::same( $this->decoded( $result ), $data ), "Round {$round} does not read back as the data." );
			$this->assertSame( $result, Pattern_Builder_Json_Text::update( $result, $data ), "Round {$round} changed again when written a second time." );
			$this->assertSame( 0 === strpos( $text, "\xEF\xBB\xBF" ), 0 === strpos( $result, "\xEF\xBB\xBF" ) );
		}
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
