<?php
/**
 * Changing a JSON file's text so that only what changed, changes.
 *
 * @package PatternBuilder
 */

namespace TwentyBellows\PatternBuilder;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A JSON document as text: the data it should hold is laid over the text it has, and every
 * byte that stands for a value that did not change is left where it is.
 */
class Pattern_Builder_Json_Text {
	/**
	 * The document's text.
	 *
	 * @var string
	 */
	private $text;

	/**
	 * How the document is written: newline, unit, colon, comma, flags.
	 *
	 * @var array
	 */
	private $style;

	/**
	 * Where the parser is.
	 *
	 * @var int
	 */
	private $at = 0;

	/**
	 * The changes to make, by where each starts: { start, end, text }.
	 *
	 * @var array[]
	 */
	private $splices = array();

	/**
	 * Reads a document.
	 *
	 * @param string $text JSON.
	 */
	private function __construct( $text ) {
		$this->text  = $text;
		$this->style = self::style_of( $text );
	}

	/**
	 * A document's text made to hold other data, with every unchanged value's bytes kept.
	 *
	 * A value that is the same is not written. A changed scalar is replaced where it stands,
	 * a new member or item is put in beside its siblings in their own layout, and a removed
	 * one goes with its comma. Text that is not JSON, or a result that does not read back as
	 * the data, is answered with the data written out whole in the document's own style.
	 *
	 * @param string $text The document as it is.
	 * @param mixed  $data What it should hold, as `json_decode( …, true )` would return it.
	 * @return string The document's new text.
	 */
	public static function update( $text, $data ) {
		$text     = (string) $text;
		$document = new self( $text );
		$root     = $document->parse();

		if ( null !== $root ) {
			$document->lay( $root, $data );
			$result = $document->spliced();

			if ( self::same( json_decode( self::without_bom( $result ), true ), $data ) ) {
				return $result;
			}
		}

		return self::encode( $data, $text );
	}

	/**
	 * Data written out whole.
	 *
	 * @param mixed  $data  The data.
	 * @param string $like  A document whose style to write in; tabs and Unix newlines without
	 *                      one.
	 * @return string JSON, ending in a newline unless the document it is like does not.
	 */
	public static function encode( $data, $like = '' ) {
		$style = self::style_of( (string) $like );
		$bom   = 0 === strpos( (string) $like, "\xEF\xBB\xBF" ) ? "\xEF\xBB\xBF" : '';
		$end   = '';
		if ( '' === (string) $like ) {
			$end = "\n";
		} elseif ( preg_match( '/(\r?\n)+\z/', (string) $like, $found ) ) {
			$end = $found[0];
		}

		return $bom . self::write( $data, $style, $style['multiline'] ? '' : null ) . $end;
	}

	/**
	 * How a document is written.
	 *
	 * @param string $text JSON, or '' for the defaults.
	 * @return array { newline, unit, colon, comma, multiline: bool, flags: int }
	 */
	private static function style_of( $text ) {
		$multiline = '' === $text || false !== strpos( $text, "\n" );
		$flags     = 0;

		if ( false === strpos( $text, '\\/' ) ) {
			$flags |= JSON_UNESCAPED_SLASHES;
		}
		// Escapes and no character written out says the file escapes them; anything else does not.
		if ( preg_match( '/[\x80-\xff]/', $text ) || ! preg_match( '/\\\\u[0-9a-fA-F]{4}/', $text ) ) {
			$flags |= JSON_UNESCAPED_UNICODE;
		}

		return array(
			'newline'   => false !== strpos( $text, "\r\n" ) ? "\r\n" : "\n",
			'unit'      => preg_match( '/\n([ \t]+)["\]\[{}0-9tfn-]/', $text, $found ) ? $found[1] : "\t",
			'colon'     => preg_match( '/^(?:\xEF\xBB\xBF)?\s*\{\s*"(?:[^"\\\\]|\\\\.)*"(\s*:[ \t]*)/', $text, $found ) ? $found[1] : ( $multiline ? ': ' : ':' ),
			'comma'     => $multiline ? ', ' : ',',
			'multiline' => $multiline,
			'flags'     => $flags,
		);
	}

	/**
	 * Text without a byte order mark.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function without_bom( $text ) {
		return 0 === strpos( $text, "\xEF\xBB\xBF" ) ? substr( $text, 3 ) : $text;
	}

	/**
	 * A value as JSON.
	 *
	 * @param mixed       $value  The value.
	 * @param array       $style  What `style_of()` returned.
	 * @param string|null $indent The indentation of the line the value starts on, or null to
	 *                            write it on one line.
	 * @return string
	 */
	private static function write( $value, $style, $indent ) {
		if ( ! is_array( $value ) ) {
			if ( is_object( $value ) ) {
				$value = (array) $value;
				if ( ! $value ) {
					return '{}';
				}
			} else {
				$encoded = wp_json_encode( $value, $style['flags'] | JSON_PRESERVE_ZERO_FRACTION );

				return false === $encoded ? 'null' : $encoded;
			}
		}
		if ( ! $value ) {
			return '[]';
		}

		$is_list = array_is_list( $value );
		$inner   = null === $indent ? null : $indent . $style['unit'];
		$parts   = array();
		foreach ( $value as $key => $item ) {
			$written = self::write( $item, $style, $inner );
			$parts[] = $is_list ? $written : wp_json_encode( (string) $key, $style['flags'] ) . $style['colon'] . $written;
		}

		$open  = $is_list ? '[' : '{';
		$close = $is_list ? ']' : '}';
		if ( null === $indent ) {
			return $open . implode( $style['comma'], $parts ) . $close;
		}

		$line = $style['newline'] . $inner;

		return $open . $line . implode( ',' . $line, $parts ) . $style['newline'] . $indent . $close;
	}

	/**
	 * Whether two decoded values hold the same data, whatever order an object's members are in.
	 *
	 * @param mixed $a A value.
	 * @param mixed $b A value.
	 * @return bool
	 */
	public static function same( $a, $b ) {
		if ( is_object( $a ) ) {
			$a = (array) $a;
		}
		if ( is_object( $b ) ) {
			$b = (array) $b;
		}
		if ( ! is_array( $a ) || ! is_array( $b ) ) {
			return $a === $b;
		}
		if ( count( $a ) !== count( $b ) ) {
			return false;
		}
		foreach ( $a as $key => $value ) {
			if ( ! array_key_exists( $key, $b ) || ! self::same( $value, $b[ $key ] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Parses the document.
	 *
	 * @return array|null The root value's node, or null when the text is not JSON.
	 */
	private function parse() {
		$this->at = strlen( $this->text ) - strlen( self::without_bom( $this->text ) );

		if ( null === json_decode( substr( $this->text, $this->at ), true ) && JSON_ERROR_NONE !== json_last_error() ) {
			return null;
		}

		$this->skip();

		return $this->value();
	}

	/**
	 * Moves past whitespace.
	 *
	 * @return void
	 */
	private function skip() {
		$this->at += strspn( $this->text, " \t\r\n", $this->at );
	}

	/**
	 * Reads the value at the parser's place. The text is known to be valid JSON.
	 *
	 * @return array { type: object|array|scalar, start, end, members?, items? } with `end` the
	 * offset after the value's last byte. A member is { key, start, value }.
	 */
	private function value() {
		$start = $this->at;
		$first = $this->text[ $start ];

		if ( '{' === $first || '[' === $first ) {
			$is_object = '{' === $first;
			$children  = array();
			++$this->at;
			$this->skip();

			while ( ! in_array( $this->text[ $this->at ], array( '}', ']' ), true ) ) {
				if ( $is_object ) {
					$key_start = $this->at;
					$this->string();
					$key = json_decode( substr( $this->text, $key_start, $this->at - $key_start ) );
					$this->skip();
					++$this->at;
					$this->skip();
					$children[] = array(
						'key'   => (string) $key,
						'start' => $key_start,
						'value' => $this->value(),
					);
				} else {
					$item       = $this->value();
					$children[] = array(
						'key'   => null,
						'start' => $item['start'],
						'value' => $item,
					);
				}

				$this->skip();
				if ( ',' === $this->text[ $this->at ] ) {
					++$this->at;
					$this->skip();
				}
			}
			++$this->at;

			return array(
				'type'     => $is_object ? 'object' : 'array',
				'start'    => $start,
				'end'      => $this->at,
				'children' => $children,
			);
		}

		if ( '"' === $first ) {
			$this->string();
		} else {
			$this->at += strcspn( $this->text, ",]} \t\r\n", $this->at );
		}

		return array(
			'type'  => 'scalar',
			'start' => $start,
			'end'   => $this->at,
		);
	}

	/**
	 * Moves past the string that starts at the parser's place.
	 *
	 * @return void
	 */
	private function string() {
		++$this->at;
		while ( '"' !== $this->text[ $this->at ] ) {
			$this->at += '\\' === $this->text[ $this->at ] ? 2 : 1;
		}
		++$this->at;
	}

	/**
	 * What a node's text decodes to.
	 *
	 * @param array $node A node.
	 * @return mixed
	 */
	private function decoded( $node ) {
		return json_decode( substr( $this->text, $node['start'], $node['end'] - $node['start'] ), true );
	}

	/**
	 * Lays a value over a node, recording what has to change.
	 *
	 * @param array $node A node.
	 * @param mixed $data The value it should hold.
	 * @return void
	 */
	private function lay( $node, $data ) {
		if ( is_object( $data ) ) {
			$data = (array) $data;
		}

		if ( 'scalar' === $node['type'] || ! is_array( $data ) ) {
			if ( ! self::same( $this->decoded( $node ), $data ) ) {
				$this->replace( $node, $data );
			}

			return;
		}

		if ( 'array' === $node['type'] ) {
			if ( array_is_list( $data ) ) {
				$this->lay_list( $node, $data );
			} else {
				$this->replace( $node, $data );
			}

			return;
		}

		// PHP reads {"0": …} as a list, so only an object that was one can be laid over by one.
		$was = $this->decoded( $node );
		if ( $data && array_is_list( $data ) && ! ( $was && array_is_list( $was ) ) ) {
			$this->replace( $node, $data );

			return;
		}

		$this->lay_object( $node, $data );
	}

	/**
	 * Lays members over an object.
	 *
	 * @param array $node An object's node.
	 * @param array $data The members it should hold.
	 * @return void
	 */
	private function lay_object( $node, $data ) {
		$children = $node['children'];
		$last     = array();
		foreach ( $children as $index => $child ) {
			$last[ $child['key'] ] = $index;
		}

		$wanted = array();
		foreach ( $data as $key => $value ) {
			$wanted[ (string) $key ] = $value;
		}

		$removed = array();
		$anchor  = -1;
		foreach ( $children as $index => $child ) {
			// Of two members of one name the last is the value, and the first is noise.
			if ( $last[ $child['key'] ] !== $index || ! array_key_exists( $child['key'], $wanted ) ) {
				$removed[ $index ] = true;
				continue;
			}

			$this->lay( $child['value'], $wanted[ $child['key'] ] );
			$anchor = $index;
		}

		$added = array();
		foreach ( $wanted as $key => $value ) {
			if ( ! isset( $last[ $key ] ) ) {
				$added[] = array( $key, $value );
			}
		}

		$this->change_children( $node, $removed, $added, $anchor );
	}

	/**
	 * Lays items over an array: what the two share at either end stays, the items between
	 * are laid over one another in order, and the rest is removed or put in.
	 *
	 * @param array $node An array's node.
	 * @param array $data The items it should hold.
	 * @return void
	 */
	private function lay_list( $node, $data ) {
		$children = $node['children'];
		$had      = count( $children );
		$has      = count( $data );
		$values   = array();
		foreach ( $children as $child ) {
			$values[] = $this->decoded( $child['value'] );
		}

		$prefix = 0;
		while ( $prefix < $had && $prefix < $has && self::same( $values[ $prefix ], $data[ $prefix ] ) ) {
			++$prefix;
		}
		$suffix = 0;
		while ( $suffix < $had - $prefix && $suffix < $has - $prefix && self::same( $values[ $had - 1 - $suffix ], $data[ $has - 1 - $suffix ] ) ) {
			++$suffix;
		}

		$paired = min( $had, $has ) - $prefix - $suffix;
		for ( $index = $prefix; $index < $prefix + $paired; $index++ ) {
			$this->lay( $children[ $index ]['value'], $data[ $index ] );
		}

		$removed = array();
		for ( $index = $prefix + $paired; $index < $had - $suffix; $index++ ) {
			$removed[ $index ] = true;
		}
		$added = array();
		for ( $index = $prefix + $paired; $index < $has - $suffix; $index++ ) {
			$added[] = array( null, $data[ $index ] );
		}

		$this->change_children( $node, $removed, $added, $prefix + $paired - 1 );
	}

	/**
	 * Removes children from an object or an array, and puts new ones in.
	 *
	 * @param array   $node    The container's node.
	 * @param bool[]  $removed The indexes of the children to remove, as keys.
	 * @param array[] $added   The children to add, each { key or null, value }.
	 * @param int     $anchor  The index of the surviving child the new ones follow, or -1 to
	 *                         put them first.
	 * @return void
	 */
	private function change_children( $node, $removed, $added, $anchor ) {
		if ( ! $removed && ! $added ) {
			return;
		}

		$children = $node['children'];
		$count    = count( $children );
		$inside   = $node['start'] + 1;

		if ( count( $removed ) === $count ) {
			$this->fill( $node, $added );

			return;
		}

		for ( $index = 0; $index < $count; $index++ ) {
			if ( ! isset( $removed[ $index ] ) ) {
				continue;
			}
			$first = $index;
			while ( $index + 1 < $count && isset( $removed[ $index + 1 ] ) ) {
				++$index;
			}

			// A run takes the comma after it, and the last run the comma before it.
			if ( $index + 1 < $count ) {
				$this->splice( $children[ $first ]['start'], $children[ $index + 1 ]['start'], '' );
			} else {
				$this->splice( $children[ $first - 1 ]['value']['end'], $children[ $index ]['value']['end'], '' );
			}
		}

		if ( ! $added ) {
			return;
		}

		if ( $anchor < 0 ) {
			$first = 0;
			while ( isset( $removed[ $first ] ) ) {
				++$first;
			}
			$gap  = substr( $this->text, $inside, $children[0]['start'] - $inside );
			$text = '';
			foreach ( $added as $child ) {
				$text .= $this->child_text( $child, $gap ) . ',' . $gap;
			}
			$this->splice( $children[ $first ]['start'], $children[ $first ]['start'], $text );

			return;
		}

		// The new children are set out as the one they follow is: what stands before it, less its comma.
		$before = 0 === $anchor ? $inside : $children[ $anchor - 1 ]['value']['end'];
		$gap    = ltrim( substr( $this->text, $before, $children[ $anchor ]['start'] - $before ), ',' );
		$text   = '';
		foreach ( $added as $child ) {
			$text .= ',' . $gap . $this->child_text( $child, $gap );
		}
		$this->splice( $children[ $anchor ]['value']['end'], $children[ $anchor ]['value']['end'], $text );
	}

	/**
	 * Gives a container whose children are all going new ones, or none.
	 *
	 * @param array   $node  The container's node.
	 * @param array[] $added The children to add, each { key or null, value }.
	 * @return void
	 */
	private function fill( $node, $added ) {
		$inside   = $node['start'] + 1;
		$close    = $node['end'] - 1;
		$interior = substr( $this->text, $inside, $close - $inside );

		if ( ! $added ) {
			if ( $node['children'] ) {
				$this->splice( $inside, $close, '' );
			}

			return;
		}

		$on_lines = $node['children'] ? false !== strpos( $interior, "\n" ) : $this->style['multiline'];
		if ( $on_lines ) {
			$indent = $this->indent_at( $node['start'] );
			$gap    = $this->style['newline'] . $indent . $this->style['unit'];
			$end    = $this->style['newline'] . $indent;
		} else {
			$gap = $node['children'] ? substr( $this->text, $inside, $node['children'][0]['start'] - $inside ) : '';
			$end = $gap;
		}

		$parts = array();
		foreach ( $added as $child ) {
			$parts[] = $this->child_text( $child, $gap );
		}

		$this->splice( $inside, $close, $gap . implode( ',' . $gap, $parts ) . $end );
	}

	/**
	 * A new child as text.
	 *
	 * @param array  $child { key or null, value }.
	 * @param string $gap   The whitespace that will stand before it.
	 * @return string
	 */
	private function child_text( $child, $gap ) {
		$newline = strrpos( $gap, "\n" );
		$indent  = false === $newline ? null : substr( $gap, $newline + 1 );
		$text    = self::write( $child[1], $this->style, $indent );

		return null === $child[0] ? $text : wp_json_encode( (string) $child[0], $this->style['flags'] ) . $this->style['colon'] . $text;
	}

	/**
	 * Replaces a node's text with a value.
	 *
	 * @param array $node A node.
	 * @param mixed $data The value.
	 * @return void
	 */
	private function replace( $node, $data ) {
		$this->splice(
			$node['start'],
			$node['end'],
			self::write( $data, $this->style, $this->style['multiline'] ? $this->indent_at( $node['start'] ) : null )
		);
	}

	/**
	 * The indentation of the line an offset is on.
	 *
	 * @param int $offset An offset into the text.
	 * @return string
	 */
	private function indent_at( $offset ) {
		$newline = strrpos( substr( $this->text, 0, $offset ), "\n" );
		$start   = false === $newline ? strlen( $this->text ) - strlen( self::without_bom( $this->text ) ) : $newline + 1;

		return substr( $this->text, $start, strspn( $this->text, " \t", $start ) );
	}

	/**
	 * Records a change. Two that start at one place are one change.
	 *
	 * @param int    $start Offset of the first byte to go.
	 * @param int    $end   Offset after the last byte to go.
	 * @param string $text  What stands there instead.
	 * @return void
	 */
	private function splice( $start, $end, $text ) {
		if ( isset( $this->splices[ $start ] ) ) {
			$end  = max( $end, $this->splices[ $start ]['end'] );
			$text = $this->splices[ $start ]['text'] . $text;
		}

		$this->splices[ $start ] = array(
			'start' => $start,
			'end'   => $end,
			'text'  => $text,
		);
	}

	/**
	 * The text with every recorded change made.
	 *
	 * @return string
	 */
	private function spliced() {
		krsort( $this->splices );

		$text = $this->text;
		foreach ( $this->splices as $splice ) {
			$text = substr( $text, 0, $splice['start'] ) . $splice['text'] . substr( $text, $splice['end'] );
		}

		return $text;
	}
}
