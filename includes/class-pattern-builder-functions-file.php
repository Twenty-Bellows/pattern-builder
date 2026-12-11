<?php
/**
 * The one line Pattern Builder adds to a theme's functions.php.
 *
 * @package Pattern_Builder
 */

namespace TwentyBellows\PatternBuilder;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Works out how a theme's functions.php comes to load the generated categories file: by a
 * line it already has, or by one fixed line added where a statement may first go. It reads
 * source and answers source; nothing here touches a file.
 */
class Pattern_Builder_Functions_File {
	/**
	 * The line, and the only text this class ever adds to a file that has any.
	 */
	const LINE = "require_once __DIR__ . '/inc/pattern-categories.php';";

	/**
	 * The path a line has to end in to be one that loads the file.
	 */
	const LOADS = 'inc/pattern-categories.php';

	const BOM = "\xEF\xBB\xBF";

	/**
	 * The largest functions.php this class will read: tokenizing costs many times a
	 * file's size in memory.
	 */
	const MAX_BYTES = 262144;

	/**
	 * The source of a functions.php that loads the generated file.
	 *
	 * @param string|null $source The file as it is, or null when the theme has none.
	 * @param bool        $is_child Whether the theme is a child theme, in which a path built
	 * on the parent's folder loads the parent's file and not this one.
	 * @return array|WP_Error { status: "present"|"added"|"created", content: string }. An
	 * error when the line could not be placed with certainty; the file is then left alone.
	 */
	public static function with_require( $source, $is_child = false ) {
		$bom  = null !== $source && 0 === strpos( $source, self::BOM ) ? self::BOM : '';
		$code = null === $source ? '' : (string) substr( $source, strlen( $bom ) );

		if ( '' === trim( $code ) ) {
			return array(
				'status'  => 'created',
				'content' => $bom . "<?php\n" . self::LINE . "\n",
			);
		}

		if ( strlen( $code ) > self::MAX_BYTES ) {
			return self::refusal( __( 'it is too large for Pattern Builder to change safely', 'pattern-builder' ) );
		}

		$tokens = self::tokens( $code );
		if ( null === $tokens ) {
			return self::refusal( __( 'PHP cannot read it: it has a syntax error', 'pattern-builder' ) );
		}

		if ( T_OPEN_TAG !== self::id( $tokens[0] ) || 0 !== strpos( self::text( $tokens[0] ), '<?php' ) ) {
			return self::refusal( __( 'it does not begin with <?php', 'pattern-builder' ) );
		}

		if ( self::requires( $tokens, $is_child ) ) {
			return array(
				'status'  => 'present',
				'content' => (string) $source,
			);
		}

		$after = self::end_of_prologue( $tokens );
		if ( is_wp_error( $after ) ) {
			return $after;
		}

		// The file's own line ending, which on a very old Mac file is a carriage return alone.
		$eol = "\n";
		if ( false !== strpos( $code, "\r\n" ) ) {
			$eol = "\r\n";
		} elseif ( false === strpos( $code, "\n" ) && false !== strpos( $code, "\r" ) ) {
			$eol = "\r";
		}

		$rest = (string) substr( $code, $after );

		if ( $after > 0 && ( "\n" === $code[ $after - 1 ] || ( "\r" === $code[ $after - 1 ] && "\r" === $eol ) ) ) {
			$at   = $after;
			$text = self::LINE . $eol;
		} elseif ( preg_match( '/^[ \t]*(?:\r\n|\n|\r)/', $rest, $matches ) ) {
			$at   = $after + strlen( $matches[0] );
			$text = self::LINE . $eol;
		} elseif ( '' === trim( $rest ) ) {
			$at   = strlen( $code );
			$text = $eol . self::LINE . $eol;
		} else {
			return self::refusal( __( 'its opening lines share a line with other code', 'pattern-builder' ) );
		}

		// A declare has to stay PHP's first statement, and the parser alone would not say so.
		$next = self::next_code( $tokens, self::index_at( $tokens, $at ) );
		if ( $next < count( $tokens ) && T_DECLARE === self::id( $tokens[ $next ] ) ) {
			return self::refusal( __( 'the line would have to go above a declare statement', 'pattern-builder' ) );
		}

		$changed  = substr( $code, 0, $at ) . $text . substr( $code, $at );
		$expected = self::fingerprint( $tokens, $at );
		unset( $tokens );

		$after_tokens = self::tokens( $changed );

		if ( null === $after_tokens || ! self::requires( $after_tokens, $is_child ) || self::fingerprint( $after_tokens ) !== $expected ) {
			return self::refusal( __( 'the change could not be checked', 'pattern-builder' ) );
		}

		return array(
			'status'  => 'added',
			'content' => $bom . $changed,
		);
	}

	/**
	 * The tokens of some PHP source, as PHP gives them.
	 *
	 * @param string $code PHP source.
	 * @return array|null Null when the source does not parse.
	 */
	private static function tokens( $code ) {
		try {
			return token_get_all( $code, TOKEN_PARSE );
		} catch ( \Error $error ) {
			return null;
		}
	}

	/**
	 * A token's kind: its T_ constant, or the character itself for a one-character token.
	 *
	 * @param array|string $token A token.
	 * @return int|string
	 */
	private static function id( $token ) {
		return is_array( $token ) ? $token[0] : $token;
	}

	/**
	 * A token's text.
	 *
	 * @param array|string $token A token.
	 * @return string
	 */
	private static function text( $token ) {
		return is_array( $token ) ? $token[1] : $token;
	}

	/**
	 * Whether a token is whitespace or a comment.
	 *
	 * @param array|string $token A token.
	 * @return bool
	 */
	private static function is_filler( $token ) {
		return is_array( $token ) && in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true );
	}

	/**
	 * The index of the next token that is code.
	 *
	 * @param array $tokens Tokens.
	 * @param int   $from Where to start looking.
	 * @return int The index, or the count of tokens when there is none.
	 */
	private static function next_code( $tokens, $from ) {
		$count = count( $tokens );

		while ( $from < $count && self::is_filler( $tokens[ $from ] ) ) {
			++$from;
		}

		return $from;
	}

	/**
	 * The index of the first token that starts at or after an offset into the source.
	 *
	 * @param array $tokens Tokens.
	 * @param int   $offset Offset into the source.
	 * @return int
	 */
	private static function index_at( $tokens, $offset ) {
		$position = 0;

		foreach ( $tokens as $index => $token ) {
			if ( $position >= $offset ) {
				return $index;
			}
			$position += strlen( self::text( $token ) );
		}

		return count( $tokens );
	}

	/**
	 * Where a token ends in the source.
	 *
	 * @param array $tokens Tokens.
	 * @param int   $index The token's index.
	 * @return int Offset into the source.
	 */
	private static function end_of( $tokens, $index ) {
		$position = 0;

		for ( $i = 0; $i <= $index; $i++ ) {
			$position += strlen( self::text( $tokens[ $i ] ) );
		}

		return $position;
	}

	/**
	 * The ways a top-level statement spells this theme's own folder.
	 *
	 * @param bool $is_child Whether the theme is a child theme, in which the parent's folder
	 * is another theme's.
	 * @return string[] Each as its tokens, lowercased and joined by spaces.
	 */
	private static function own_folder( $is_child ) {
		$folders = array( '__dir__', 'dirname ( __file__ )', 'get_stylesheet_directory ( )', 'stylesheetpath' );

		return $is_child ? $folders : array_merge( $folders, array( 'get_template_directory ( )', 'templatepath' ) );
	}

	/**
	 * Whether the source has a statement that loads the generated file: at the top level,
	 * before anything that ends the file early, and spelled as this theme's own folder
	 * followed by exactly the file's path. A comment is not a statement, and neither is a
	 * line inside a function or a condition, which may never run.
	 *
	 * @param array $tokens Tokens.
	 * @param bool  $is_child Whether the theme is a child theme.
	 * @return bool
	 */
	private static function requires( $tokens, $is_child ) {
		$count    = count( $tokens );
		$depth    = 0;
		$previous = null;
		$spelled  = array();

		foreach ( self::own_folder( $is_child ) as $folder ) {
			$spelled[] = $folder . ' . "/' . self::LOADS . '"';
			$spelled[] = 'trailingslashit ( ' . $folder . ' ) . "' . self::LOADS . '"';
		}
		foreach ( $is_child ? array( 'get_theme_file_path' ) : array( 'get_theme_file_path', 'get_parent_theme_file_path' ) as $function ) {
			$spelled[] = $function . ' ( "' . self::LOADS . '" )';
			$spelled[] = $function . ' ( "/' . self::LOADS . '" )';
		}

		for ( $i = 0; $i < $count; $i++ ) {
			$id = self::id( $tokens[ $i ] );

			if ( self::is_filler( $tokens[ $i ] ) ) {
				continue;
			}

			if ( in_array( $id, array( '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) {
				++$depth;
			} elseif ( '}' === $id ) {
				--$depth;
			} elseif ( 0 === $depth && in_array( $id, array( T_RETURN, T_EXIT, T_HALT_COMPILER ), true ) && self::starts_a_statement( $previous ) ) {
				// Nothing after this is sure to run.
				return false;
			} elseif ( 0 === $depth && in_array( $id, array( T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE ), true ) && self::starts_a_statement( $previous ) ) {
				$words = array();

				for ( $j = $i + 1; $j < $count; $j++ ) {
					if ( in_array( self::id( $tokens[ $j ] ), array( ';', T_CLOSE_TAG ), true ) ) {
						break;
					}
					if ( self::is_filler( $tokens[ $j ] ) || T_NS_SEPARATOR === self::id( $tokens[ $j ] ) ) {
						continue;
					}

					$text = self::text( $tokens[ $j ] );

					if ( T_CONSTANT_ENCAPSED_STRING === self::id( $tokens[ $j ] ) ) {
						$words[] = '"' . str_replace( '\\', '/', (string) preg_replace( '/\\\\([\\\\\'"])/', '$1', substr( $text, 1, -1 ) ) ) . '"';
					} else {
						$words[] = strtolower( ltrim( $text, '\\' ) );
					}
				}

				if ( $words && '(' === $words[0] && ')' === end( $words ) ) {
					$words = array_slice( $words, 1, -1 );
				}

				if ( in_array( implode( ' ', $words ), $spelled, true ) ) {
					return true;
				}
			}

			$previous = $id;
		}

		return false;
	}

	/**
	 * Whether the token before a keyword leaves it at the start of a statement.
	 *
	 * @param int|string|null $previous The kind of the last code token before it.
	 * @return bool
	 */
	private static function starts_a_statement( $previous ) {
		return in_array( $previous, array( null, ';', '}', T_OPEN_TAG ), true );
	}

	/**
	 * Where the first statement of the theme's own may go: past the opening tag, the file's
	 * header comment, and the `declare`, `namespace` and `use` lines PHP wants first.
	 *
	 * @param array $tokens Tokens.
	 * @return int|WP_Error Offset into the source.
	 */
	private static function end_of_prologue( $tokens ) {
		$count = count( $tokens );
		$i     = 1;
		$last  = null;

		while ( true ) {
			$i = self::next_code( $tokens, $i );
			if ( $i >= $count ) {
				break;
			}

			$id = self::id( $tokens[ $i ] );

			if ( T_NAMESPACE === $id ) {
				$next = self::next_code( $tokens, $i + 1 );
				if ( $next < $count && T_NS_SEPARATOR === self::id( $tokens[ $next ] ) ) {
					break;
				}
			} elseif ( T_DECLARE !== $id && T_USE !== $id ) {
				break;
			}

			$end = self::end_of_statement( $tokens, $i, T_USE === $id );

			if ( null === $end ) {
				return T_NAMESPACE === $id && '{' === self::id( $tokens[ self::next_code( $tokens, self::end_of_name( $tokens, $i + 1 ) ) ] ?? '' )
					? self::refusal( __( 'its code is inside namespace { } brackets', 'pattern-builder' ) )
					: self::refusal( __( 'one of its opening declare, namespace or use lines does not end with a semicolon', 'pattern-builder' ) );
			}

			$last = $end;
			$i    = $end + 1;
		}

		if ( null !== $last ) {
			return self::end_of( $tokens, $last );
		}

		// A comment that opens the file and stands apart from what follows is the file's
		// own, and the line goes under it; one that sits on a function is that function's.
		$first = 1 < $count && T_WHITESPACE === self::id( $tokens[1] ) ? 2 : 1;

		if ( $first < $count && self::is_filler( $tokens[ $first ] ) && 0 === strpos( self::text( $tokens[ $first ] ), '/*' ) ) {
			$below = $first + 1 < $count ? $tokens[ $first + 1 ] : null;

			if ( null === $below || ( T_WHITESPACE === self::id( $below ) && ( preg_match( '/(?:\r\n|\n|\r)[ \t]*(?:\r\n|\n|\r)/', self::text( $below ) ) || $first + 2 >= $count ) ) ) {
				return self::end_of( $tokens, $first );
			}
		}

		return strlen( self::text( $tokens[0] ) );
	}

	/**
	 * The index just past a namespace's name.
	 *
	 * @param array $tokens Tokens.
	 * @param int   $from Index of the first token after the `namespace` keyword.
	 * @return int
	 */
	private static function end_of_name( $tokens, $from ) {
		$count = count( $tokens );

		for ( $i = $from; $i < $count; $i++ ) {
			$id = self::id( $tokens[ $i ] );

			if ( ! self::is_filler( $tokens[ $i ] ) && ! in_array( $id, array( T_STRING, T_NS_SEPARATOR ), true ) && ! ( is_int( $id ) && 0 === strpos( token_name( $id ), 'T_NAME_' ) ) ) {
				return $i;
			}
		}

		return $count - 1;
	}

	/**
	 * The index of the `;` that ends a statement written without a block.
	 *
	 * @param array $tokens Tokens.
	 * @param int   $from Index of the statement's first token.
	 * @param bool  $braces_allowed Whether braces belong to the statement, as in a
	 * grouped `use`.
	 * @return int|null Null when the statement opens a block, is closed by `?>`, or never ends.
	 */
	private static function end_of_statement( $tokens, $from, $braces_allowed = false ) {
		$count = count( $tokens );

		for ( $i = $from + 1; $i < $count; $i++ ) {
			$id = self::id( $tokens[ $i ] );

			if ( ';' === $id ) {
				return $i;
			}
			if ( T_CLOSE_TAG === $id || ( ! $braces_allowed && in_array( $id, array( '{', ':' ), true ) ) ) {
				return null;
			}
		}

		return null;
	}

	/**
	 * A digest of some source's code: every token but white space, in order. With an
	 * offset, the digest the source would have with the line added there, so that changed
	 * source can be held to it: the original, the line's five tokens at the one place, and
	 * nothing else different.
	 *
	 * @param array    $tokens Tokens.
	 * @param int|null $with_line_at Offset into the source where the line goes, or null.
	 * @return string
	 */
	private static function fingerprint( $tokens, $with_line_at = null ) {
		$hash     = hash_init( 'sha256' );
		$position = 0;
		$feed     = static function ( $token, $first ) use ( $hash ) {
			$text = is_array( $token ) ? $token[1] : $token;

			// A line comment's own line ending is part of it on PHP 7 and not on PHP 8, and
			// the opening tag takes the white space after it into itself.
			hash_update( $hash, ( is_array( $token ) ? $token[0] : 0 ) . ':' . strlen( $first ? rtrim( $text ) : rtrim( $text, "\r\n" ) ) . ':' . ( $first ? rtrim( $text ) : rtrim( $text, "\r\n" ) ) );
		};

		foreach ( $tokens as $index => $token ) {
			if ( null !== $with_line_at && $position >= $with_line_at ) {
				foreach ( array_slice( token_get_all( '<?php ' . self::LINE ), 1 ) as $added ) {
					if ( ! is_array( $added ) || T_WHITESPACE !== $added[0] ) {
						$feed( $added, false );
					}
				}
				$with_line_at = null;
			}

			$position += strlen( is_array( $token ) ? $token[1] : $token );

			if ( ! is_array( $token ) || T_WHITESPACE !== $token[0] ) {
				$feed( $token, 0 === $index );
			}
		}

		if ( null !== $with_line_at ) {
			foreach ( array_slice( token_get_all( '<?php ' . self::LINE ), 1 ) as $added ) {
				if ( ! is_array( $added ) || T_WHITESPACE !== $added[0] ) {
					$feed( $added, false );
				}
			}
		}

		return hash_final( $hash );
	}

	/**
	 * The refusal for a file the line could not be added to with certainty.
	 *
	 * @param string $reason Why, as the end of a sentence beginning "because".
	 * @return WP_Error
	 */
	public static function refusal( $reason ) {
		return new WP_Error(
			'pattern_builder_functions_php_left_alone',
			sprintf(
				/* translators: 1: why the file was left alone, 2: a line of PHP. */
				__( 'Pattern Builder left the theme’s functions.php alone, because %1$s. Until it loads the theme’s pattern categories they are not registered. Add this line to it, after the opening <?php tag and any declare or namespace line: %2$s', 'pattern-builder' ),
				$reason,
				self::LINE
			),
			array(
				'status' => 409,
				'line'   => self::LINE,
			)
		);
	}
}
