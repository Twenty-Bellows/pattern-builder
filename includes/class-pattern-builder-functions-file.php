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

		$tokens = self::tokens( $code );
		if ( null === $tokens ) {
			return self::refusal( __( 'PHP cannot read it: it has a syntax error', 'pattern-builder' ) );
		}

		if ( T_OPEN_TAG !== $tokens[0][0] || 0 !== strpos( $tokens[0][1], '<?php' ) ) {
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

		$eol  = false !== strpos( $code, "\r\n" ) ? "\r\n" : "\n";
		$rest = (string) substr( $code, $after );

		if ( $after > 0 && "\n" === $code[ $after - 1 ] ) {
			$at   = $after;
			$text = self::LINE . $eol;
		} elseif ( preg_match( '/^[ \t]*\r?\n/', $rest, $matches ) ) {
			$at   = $after + strlen( $matches[0] );
			$text = self::LINE . $eol;
		} elseif ( '' === trim( $rest ) ) {
			$at   = strlen( $code );
			$text = $eol . self::LINE . $eol;
		} else {
			return self::refusal( __( 'its opening lines share a line with other code', 'pattern-builder' ) );
		}

		$changed = substr( $code, 0, $at ) . $text . substr( $code, $at );

		if ( ! self::differs_by_the_line_alone( $tokens, $changed, $is_child ) ) {
			return self::refusal( __( 'the change could not be checked', 'pattern-builder' ) );
		}

		return array(
			'status'  => 'added',
			'content' => $bom . $changed,
		);
	}

	/**
	 * The tokens of some PHP source, each with where it starts.
	 *
	 * @param string $code PHP source.
	 * @return array[]|null Each { id, text, offset }; a one-character token's id is the
	 * character. Null when the source does not parse.
	 */
	private static function tokens( $code ) {
		try {
			$raw = token_get_all( $code, TOKEN_PARSE );
		} catch ( \ParseError $error ) {
			return null;
		}

		$tokens = array();
		$offset = 0;

		foreach ( $raw as $token ) {
			$id       = is_array( $token ) ? $token[0] : $token;
			$text     = is_array( $token ) ? $token[1] : $token;
			$tokens[] = array( $id, $text, $offset );
			$offset  += strlen( $text );
		}

		return $tokens;
	}

	/**
	 * Whether a token is whitespace or a comment.
	 *
	 * @param array $token A token.
	 * @return bool
	 */
	private static function is_filler( $token ) {
		return in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true );
	}

	/**
	 * The index of the next token that is code.
	 *
	 * @param array[] $tokens Tokens.
	 * @param int     $from Where to start looking.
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
	 * Whether the source has a statement that loads the generated file. A comment is not a
	 * statement, so a line that was commented out does not count.
	 *
	 * @param array[] $tokens Tokens.
	 * @param bool    $is_child Whether the theme is a child theme.
	 * @return bool
	 */
	private static function requires( $tokens, $is_child ) {
		$count = count( $tokens );

		for ( $i = 0; $i < $count; $i++ ) {
			if ( ! in_array( $tokens[ $i ][0], array( T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE ), true ) ) {
				continue;
			}

			$path    = '';
			$parents = false;

			for ( $j = $i + 1; $j < $count && ';' !== $tokens[ $j ][0] && T_CLOSE_TAG !== $tokens[ $j ][0]; $j++ ) {
				if ( T_CONSTANT_ENCAPSED_STRING === $tokens[ $j ][0] ) {
					$path .= stripslashes( substr( $tokens[ $j ][1], 1, -1 ) );
				} elseif ( T_STRING === $tokens[ $j ][0] && in_array( strtolower( $tokens[ $j ][1] ), array( 'get_template_directory', 'get_parent_theme_file_path' ), true ) ) {
					$parents = true;
				}
			}

			$path = str_replace( '\\', '/', $path );

			if ( ( self::LOADS === $path || '/' . self::LOADS === substr( $path, -strlen( self::LOADS ) - 1 ) ) && ! ( $is_child && $parents ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Where the first statement of the theme's own may go: past the opening tag, the file's
	 * header comment, and the `declare`, `namespace` and `use` lines PHP wants first.
	 *
	 * @param array[] $tokens Tokens.
	 * @return int|WP_Error Offset into the source.
	 */
	private static function end_of_prologue( $tokens ) {
		$count = count( $tokens );
		$after = strlen( $tokens[0][1] );
		$i     = 1;
		$found = false;

		while ( true ) {
			$i = self::next_code( $tokens, $i );
			if ( $i >= $count ) {
				break;
			}

			$id = $tokens[ $i ][0];

			if ( T_DECLARE === $id ) {
				$end = self::end_of_statement( $tokens, $i );
			} elseif ( T_NAMESPACE === $id ) {
				$next = self::next_code( $tokens, $i + 1 );
				if ( $next < $count && T_NS_SEPARATOR === $tokens[ $next ][0] ) {
					break;
				}
				$end = self::end_of_statement( $tokens, $i );
				if ( null === $end ) {
					return self::refusal( __( 'its code is inside namespace { } brackets', 'pattern-builder' ) );
				}
			} elseif ( T_USE === $id ) {
				$end = self::end_of_statement( $tokens, $i, true );
			} else {
				break;
			}

			if ( null === $end ) {
				break;
			}

			$after = $tokens[ $end ][2] + 1;
			$i     = $end + 1;
			$found = true;
		}

		if ( $found ) {
			return $after;
		}

		// A comment that opens the file and stands apart from what follows is the file's
		// own, and the line goes under it; one that sits on a function is that function's.
		$first = 1 < $count && T_WHITESPACE === $tokens[1][0] ? 2 : 1;

		if ( $first < $count && self::is_filler( $tokens[ $first ] ) && 0 === strpos( $tokens[ $first ][1], '/*' ) ) {
			$end   = $tokens[ $first ][2] + strlen( $tokens[ $first ][1] );
			$below = $first + 1 < $count ? $tokens[ $first + 1 ] : null;

			if ( null === $below || ( T_WHITESPACE === $below[0] && ( substr_count( $below[1], "\n" ) > 1 || $first + 2 >= $count ) ) ) {
				return $end;
			}
		}

		return $after;
	}

	/**
	 * The index of the `;` that ends a statement written without a block.
	 *
	 * @param array[] $tokens Tokens.
	 * @param int     $from Index of the statement's first token.
	 * @param bool    $braces_allowed Whether braces belong to the statement, as in a
	 * grouped `use`.
	 * @return int|null Null when the statement opens a block instead, or never ends.
	 */
	private static function end_of_statement( $tokens, $from, $braces_allowed = false ) {
		$count = count( $tokens );

		for ( $i = $from + 1; $i < $count; $i++ ) {
			$id = $tokens[ $i ][0];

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
	 * Whether changed source is the original with the one statement added and nothing else
	 * different: it still parses, it now loads the file, and taking the statement's five
	 * tokens back out leaves the code it had.
	 *
	 * @param array[] $before The original's tokens.
	 * @param string  $changed The changed source.
	 * @param bool    $is_child Whether the theme is a child theme.
	 * @return bool
	 */
	private static function differs_by_the_line_alone( $before, $changed, $is_child ) {
		$after = self::tokens( $changed );

		if ( null === $after || ! self::requires( $after, $is_child ) ) {
			return false;
		}

		$code = static function ( $tokens ) {
			$kept = array();
			foreach ( $tokens as $token ) {
				if ( T_WHITESPACE !== $token[0] ) {
					// A line comment's own line ending is part of it on PHP 7 and not on PHP 8.
					$kept[] = array( $token[0], rtrim( $token[1], "\r\n" ) );
				}
			}
			return $kept;
		};

		$old  = $code( $before );
		$new  = $code( $after );
		$line = $code( (array) self::tokens( '<?php ' . self::LINE ) );
		array_shift( $line );

		// The opening tag takes the white space after it into itself, so it is compared trimmed.
		$old[0][1] = rtrim( $old[0][1] );
		$new[0][1] = rtrim( $new[0][1] );

		$length = count( $line );
		$total  = count( $old );

		if ( count( $new ) !== $total + $length ) {
			return false;
		}

		for ( $at = 0; $at < $total && $old[ $at ] === $new[ $at ]; $at++ ) {
			continue;
		}

		return array_slice( $new, $at, $length ) === $line
			&& array_slice( $new, $at + $length ) === array_slice( $old, $at );
	}

	/**
	 * The refusal for a file the line could not be added to with certainty.
	 *
	 * @param string $reason Why, as the end of a sentence beginning "because".
	 * @return WP_Error
	 */
	private static function refusal( $reason ) {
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
