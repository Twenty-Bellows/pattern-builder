<?php
/**
 * What block markup holds that belongs to this site's database.
 *
 * @package PatternBuilder
 */

namespace TwentyBellows\PatternBuilder;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Removes from block markup what names a row of this site's database: an attachment, a
 * menu, a term, an author, a post. The cloud export and every theme pattern write go
 * through it. See docs/architecture.md, "What a theme write removes".
 */
class Pattern_Builder_Site_Data {
	/**
	 * Media blocks and the attributes that name a local attachment.
	 */
	const ATTACHMENT_ATTRIBUTES = array(
		'core/image'      => array( 'id' ),
		'core/cover'      => array( 'id' ),
		'core/media-text' => array( 'mediaId' ),
		'core/video'      => array( 'id' ),
		'core/audio'      => array( 'id' ),
		'core/gallery'    => array( 'ids' ),
	);

	/**
	 * Further attributes that name a row, by block and as a path into the attributes, which
	 * are removed without changing what the block shows.
	 */
	const SILENT_ATTRIBUTES = array(
		'core/file'               => array( array( 'id' ) ),
		'core/media-text'         => array( array( 'mediaLink' ) ),
		'core/navigation-link'    => array( array( 'id' ) ),
		'core/navigation-submenu' => array( array( 'id' ) ),
		'core/playlist-track'     => array( array( 'id' ) ),
	);

	/**
	 * Attributes that name a row and decide what the block shows, so removing one can change
	 * it: a menu, a filter on a list, a chosen user or page.
	 */
	const DISPLAY_ATTRIBUTES = array(
		'core/navigation'   => array( array( 'ref' ) ),
		'core/query'        => array(
			array( 'query', 'taxQuery' ),
			array( 'query', 'author' ),
			array( 'query', 'exclude' ),
			array( 'query', 'parents' ),
			array( 'query', 'categoryIds' ),
			array( 'query', 'tagIds' ),
		),
		'core/terms-query'  => array( array( 'termQuery', 'include' ) ),
		'core/latest-posts' => array( array( 'categories' ), array( 'selectedAuthor' ) ),
		'core/page-list'    => array( array( 'parentPageID' ) ),
		'core/avatar'       => array( array( 'userId' ) ),
	);

	/**
	 * Forgets which attachment each media block showed: the attribute, and the class and
	 * data attribute the attachment's ID was written into. This is what a cloud package
	 * carries, byte for byte.
	 *
	 * @param string $content Block markup.
	 * @return string
	 */
	public static function strip_attachment_identity( $content ) {
		return self::strip_attachment_markup( self::strip_attachment_attributes( $content ) );
	}

	/**
	 * Removes the attachment attribute from each media block's comment.
	 *
	 * @param string $content Block markup.
	 * @return string
	 */
	private static function strip_attachment_attributes( $content ) {
		$blocks = implode( '|', array_map( 'preg_quote', array_keys( self::ATTACHMENT_ATTRIBUTES ) ) );
		$blocks = str_replace( 'core/', '', $blocks );

		return preg_replace_callback(
			'/<!--\s+wp:(' . $blocks . ')\s+(\{.*?\})\s+(\/?)-->/s',
			static function ( $matches ) {
				$attributes = json_decode( $matches[2], true );
				if ( ! is_array( $attributes ) ) {
					return $matches[0];
				}

				foreach ( self::ATTACHMENT_ATTRIBUTES[ 'core/' . $matches[1] ] as $key ) {
					unset( $attributes[ $key ] );
				}
				return $attributes
					? '<!-- wp:' . $matches[1] . ' ' . serialize_block_attributes( $attributes ) . ' ' . $matches[3] . '-->'
					: '<!-- wp:' . $matches[1] . ' ' . $matches[3] . '-->';
			},
			$content
		);
	}

	/**
	 * Removes an attachment's ID from the markup a block saved it into: the `wp-image-N`
	 * class, an emptied class attribute, and `data-id`.
	 *
	 * @param string $content Block markup.
	 * @return string
	 */
	private static function strip_attachment_markup( $content ) {
		$content = preg_replace( '/\s*\bwp-image-\d+\b/', '', $content );
		$content = preg_replace( '/\s+class="\s*"/', '', $content );
		$content = preg_replace( '/\s+data-id="\d+"/', '', $content );

		return $content;
	}

	/**
	 * Removes everything in some markup that names a row of this site's database, for a
	 * file that has to mean the same on any site. The markup stays what each block would
	 * have saved without the attribute, so it opens in the editor as valid.
	 *
	 * Nothing outside a block that lost something is touched: an attachment's class goes
	 * from the image of the block that named the attachment, and from nowhere else. A
	 * `core/block` reference is not removed, since the block is nothing without it:
	 * site_pattern_references() finds those for the caller to refuse.
	 *
	 * @param string $content Block markup. It may hold the PHP calls a theme pattern file
	 * is written with, which are passed over untouched.
	 * @return array|WP_Error {
	 *     @type string  $content The markup without them.
	 *     @type array[] $removed One entry per attribute removed: `block` (the block's name),
	 *                            `attribute` (dotted path), and `changesDisplay`, true when
	 *                            the block can show something else without it.
	 * }
	 * `pattern_builder_markup_not_read` when the markup could not be read to the end, in
	 * which case nothing may be written.
	 */
	public static function strip( $content ) {
		$content = (string) $content;
		$removed = array();
		$php     = array();
		$content = self::set_php_aside( $content, $php );
		$tokens  = self::tokens( $content );
		$stack   = array();
		$out     = '';

		foreach ( $tokens as $token ) {
			if ( 'html' === $token['type'] ) {
				$frame = end( $stack );
				$html  = $frame ? self::strip_own_markup( $token['text'], $frame ) : $token['text'];
				if ( null === $html ) {
					return self::not_read();
				}

				$out .= $html;
				continue;
			}

			if ( 'close' === $token['type'] ) {
				// A closer with no opener of its name is stray markup, and closes nothing.
				for ( $depth = count( $stack ) - 1; $depth >= 0; $depth-- ) {
					if ( $stack[ $depth ]['name'] === $token['name'] ) {
						$stack = array_slice( $stack, 0, $depth );
						break;
					}
				}

				$out .= $token['text'];
				continue;
			}

			$frame = array(
				'name'  => $token['name'],
				'ids'   => array(),
				'media' => null,
				'seen'  => false,
			);
			$text  = $token['text'];

			if ( $token['attributes'] instanceof \stdClass ) {
				$attributes = $token['attributes'];
				$frame      = self::describe( $frame, $attributes );
				$found      = self::remove_from( $token['name'], $attributes );

				if ( $frame['media'] ) {
					$attributes->linkDestination = 'media'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- A block attribute.
				}

				if ( $found || $frame['media'] ) {
					$removed = array_merge( $removed, $found );
					$written = get_object_vars( $attributes ) ? ' ' . serialize_block_attributes( $attributes ) : '';
					$text    = '<!-- wp:' . $token['written_name'] . $written . ' ' . ( 'void' === $token['type'] ? '/' : '' ) . '-->';
				}
			}

			$out .= $text;
			if ( 'open' === $token['type'] ) {
				$stack[] = $frame;
			}
		}

		return array(
			'content' => $php ? strtr( $out, $php ) : $out,
			'removed' => $removed,
		);
	}

	/**
	 * The refusal for markup that could not be read.
	 *
	 * @return WP_Error
	 */
	private static function not_read() {
		return new WP_Error(
			'pattern_builder_markup_not_read',
			__( 'Pattern Builder could not read these blocks to the end, so nothing was saved. Nothing has been changed.', 'pattern-builder' ),
			array( 'status' => 500 )
		);
	}

	/**
	 * Replaces each PHP tag with a token nothing else in the markup can be, so that
	 * rewriting a block's attributes as JSON cannot escape the tag's `<` and leave no call.
	 *
	 * @param string $content Block markup.
	 * @param array  $php Filled with token => the PHP it stands for.
	 * @return string
	 */
	private static function set_php_aside( $content, array &$php ) {
		if ( false === strpos( $content, '<?' ) ) {
			return $content;
		}

		do {
			$mark = 'pbphp' . wp_generate_password( 12, false ) . 'n';
		} while ( false !== strpos( $content, $mark ) );

		$out    = '';
		$offset = 0;
		$length = strlen( $content );

		while ( $offset < $length ) {
			$start = strpos( $content, '<?', $offset );
			if ( false === $start || ! in_array( substr( $content, $start + 2, 1 ), array( 'p', '=' ), true ) ) {
				if ( false === $start ) {
					break;
				}

				$out   .= substr( $content, $offset, $start + 2 - $offset );
				$offset = $start + 2;
				continue;
			}

			$end = strpos( $content, '?>', $start );
			$end = false === $end ? $length : $end + 2;

			$token         = $mark . count( $php ) . 'x';
			$php[ $token ] = substr( $content, $start, $end - $start );
			$out          .= substr( $content, $offset, $start - $offset ) . $token;
			$offset        = $end;
		}

		return $out . substr( $content, $offset );
	}

	/**
	 * Splits markup into block comments and what lies between them, without a pattern that
	 * has to hold a whole comment: a block's attributes can run to megabytes.
	 *
	 * A comment is a block's when core's parser would read it as one: whitespace after the
	 * opening, a name, and attributes that are a JSON object followed by whitespace.
	 *
	 * @param string $content Block markup.
	 * @return array[] Tokens in order, each with `type` (html, open, void or close) and
	 * `text`; a block's also `name` (with its namespace), `written_name` and `attributes`
	 * (an object, or null when it has none that parse).
	 */
	private static function tokens( $content ) {
		$tokens = array();
		$offset = 0;
		$from   = 0;

		while ( false !== ( $start = strpos( $content, '<!--', $offset ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			$end = strpos( $content, '-->', $start + 4 );
			if ( false === $end ) {
				break;
			}

			$offset = $end + 3;
			$block  = self::read_comment( substr( $content, $start + 4, $end - $start - 4 ) );
			if ( null === $block ) {
				continue;
			}

			if ( $start > $from ) {
				$tokens[] = array(
					'type' => 'html',
					'text' => substr( $content, $from, $start - $from ),
				);
			}

			$block['text'] = substr( $content, $start, $offset - $start );
			$tokens[]      = $block;
			$from          = $offset;
		}

		if ( $from < strlen( $content ) ) {
			$tokens[] = array(
				'type' => 'html',
				'text' => substr( $content, $from ),
			);
		}

		return $tokens;
	}

	/**
	 * Reads the inside of an HTML comment as a block's opening, closing or whole.
	 *
	 * @param string $inside What is between the comment's delimiters.
	 * @return array|null The token, without its text; null for a comment that is no block's.
	 */
	private static function read_comment( $inside ) {
		$head = substr( $inside, 0, 200 );
		if ( 1 !== preg_match( '#^\s+(/)?wp:([a-z][a-z0-9_-]*/)?([a-z][a-z0-9_-]*)(?=[\s/]|$)#', $head, $matches ) ) {
			return null;
		}

		$written = $matches[2] . $matches[3];
		$name    = ( '' === $matches[2] ? 'core/' : '' ) . $written;

		if ( '/' === $matches[1] ) {
			return array(
				'type' => 'close',
				'name' => $name,
			);
		}

		$rest = substr( $inside, strlen( $matches[0] ) );
		$void = '/' === substr( $rest, -1 );
		$json = $void ? substr( $rest, 0, -1 ) : $rest;

		// Core reads attributes only when whitespace follows them.
		$attributes = null;
		if ( '' !== trim( $json ) && rtrim( $json ) !== $json ) {
			$attributes = json_decode( trim( $json ) );
		}

		return array(
			'type'         => $void ? 'void' : 'open',
			'name'         => $name,
			'written_name' => $written,
			'attributes'   => $attributes instanceof \stdClass ? $attributes : null,
		);
	}

	/**
	 * Notes what a block's own markup will have to lose, read from its attributes before
	 * anything is removed from them.
	 *
	 * @param array     $frame The block, as strip() follows it.
	 * @param \stdClass $attributes Its attributes.
	 * @return array The frame, with `ids` (the attachments its markup names) and `media`
	 * (the file its link to an attachment page becomes, or null).
	 */
	private static function describe( array $frame, \stdClass $attributes ) {
		$key = array(
			'core/image'      => 'id',
			'core/cover'      => 'id',
			'core/media-text' => 'mediaId',
		)[ $frame['name'] ] ?? null;

		if ( $key && isset( $attributes->{$key} ) && is_numeric( $attributes->{$key} ) ) {
			$frame['ids'][] = (int) $attributes->{$key};

			// A link to the attachment's page is a link to a row; the file it shows is not.
			if ( 'core/cover' !== $frame['name'] && isset( $attributes->linkDestination ) && 'attachment' === $attributes->linkDestination ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- A block attribute.
				$url            = wp_get_attachment_url( (int) $attributes->{$key} );
				$frame['media'] = $url ? $url : null;
			}
		}

		if ( 'core/gallery' === $frame['name'] && isset( $attributes->ids ) && is_array( $attributes->ids ) ) {
			$frame['ids'] = array_map( 'intval', array_filter( $attributes->ids, 'is_numeric' ) );
		}

		return $frame;
	}

	/**
	 * Removes from a block's own markup what its attributes wrote there, and what the
	 * editor's link and inline image controls write into text.
	 *
	 * @param string $html Markup between two block comments.
	 * @param array  $frame The block it belongs to, by reference: the first image of a
	 * media block is the one its attachment was written on.
	 * @return string|null Null when the markup could not be read.
	 */
	private static function strip_own_markup( $html, array &$frame ) {
		$name = $frame['name'];

		// Markup a person typed, or that is shown as typed, is theirs.
		if ( 0 !== strpos( $name, 'core/' ) || in_array( $name, array( 'core/html', 'core/code', 'core/shortcode', 'core/freeform' ), true ) ) {
			return $html;
		}

		// A fixed or repeated Cover shows its picture as a background, on a div that carries
		// the attachment's class as its image would.
		$is_cover_div = 'core/cover' === $name && false !== strpos( $html, 'wp-block-cover__image-background' );

		if ( false === strpos( $html, '<img' ) && false === strpos( $html, '<a' ) && ! $is_cover_div ) {
			return $html;
		}

		$is_media   = in_array( $name, array( 'core/image', 'core/cover', 'core/media-text' ), true );
		$is_gallery = 'core/gallery' === $name;

		return preg_replace_callback(
			'/<(img|a' . ( $is_cover_div ? '|div' : '' ) . ')\b((?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+)>/i',
			static function ( $matches ) use ( &$frame, $is_media, $is_gallery ) {
				$tag        = strtolower( $matches[1] );
				$attributes = $matches[2];

				if ( 'div' === $tag ) {
					if ( $frame['seen'] || ! preg_match( '/\sclass="[^"]*\bwp-block-cover__image-background\b/', $attributes ) ) {
						return $matches[0];
					}

					$frame['seen'] = true;
					$drop          = array();
					foreach ( $frame['ids'] as $id ) {
						$drop[] = 'wp-image-' . $id;
					}

					return '<' . $matches[1] . self::without_classes( $attributes, $drop ) . '>';
				}

				if ( 'a' === $tag ) {
					if ( $is_media && $frame['media'] && ! $frame['seen'] ) {
						$attributes = preg_replace( '/(\shref=)"[^"]*"/', '$1"' . str_replace( array( '\\', '$' ), array( '\\\\', '\\$' ), esc_url( $frame['media'] ) ) . '"', $attributes, 1 );
					}

					// What the link control writes beside a link to a post, a page or a term.
					if ( preg_match( '/\sdata-type="[^"]*"/', $attributes ) ) {
						$attributes = preg_replace( '/\sdata-id="\d+"/', '', $attributes );
					}

					return '<' . $matches[1] . $attributes . '>';
				}

				if ( $is_media && ! $frame['seen'] ) {
					// The block's own image: exactly the attachment it named, no other.
					$frame['seen'] = true;
					$drop          = array();
					foreach ( $frame['ids'] as $id ) {
						$drop[] = 'wp-image-' . $id;
					}

					return '<' . $matches[1] . self::without_classes( $attributes, $drop, $frame['ids'] && 'core/media-text' === $frame['name'] ? 'size-' : '' ) . '>';
				}

				if ( $is_gallery ) {
					if ( ! $frame['ids'] ) {
						return $matches[0];
					}

					$attributes = preg_replace( '/\sdata-id="\d+"/', '', $attributes );
				}

				// An image placed in text, which the editor marks with its attachment.
				return '<' . $matches[1] . self::without_classes( $attributes, array(), 'wp-image-' ) . '>';
			},
			$html
		);
	}

	/**
	 * Removes class names from a tag's attributes, and the class attribute when none is left.
	 *
	 * @param string   $attributes The inside of a tag, after its name.
	 * @param string[] $names Class names to remove.
	 * @param string   $prefix Removes every class that starts with this as well; for
	 * `wp-image-`, only when digits follow.
	 * @return string
	 */
	private static function without_classes( $attributes, array $names, $prefix = '' ) {
		return preg_replace_callback(
			'/(\s+)class="([^"]*)"/',
			static function ( $matches ) use ( $names, $prefix ) {
				$all  = preg_split( '/\s+/', $matches[2], -1, PREG_SPLIT_NO_EMPTY );
				$kept = array();

				foreach ( $all as $token ) {
					$by_prefix = '' !== $prefix && 0 === strpos( $token, $prefix )
						&& ( 'wp-image-' !== $prefix || ctype_digit( substr( $token, 9 ) ) );

					if ( ! $by_prefix && ! in_array( $token, $names, true ) ) {
						$kept[] = $token;
					}
				}

				if ( count( $kept ) === count( $all ) ) {
					return $matches[0];
				}

				return $kept ? $matches[1] . 'class="' . implode( ' ', $kept ) . '"' : '';
			},
			$attributes,
			1
		);
	}

	/**
	 * Removes from one block's attributes whatever names a row.
	 *
	 * @param string    $name The block's name.
	 * @param \stdClass $attributes Its attributes, changed in place.
	 * @return array[] What was removed, as strip() reports it.
	 */
	private static function remove_from( $name, \stdClass $attributes ) {
		$removed = array();
		$paths   = array();

		foreach ( self::ATTACHMENT_ATTRIBUTES[ $name ] ?? array() as $key ) {
			$paths[] = array( array( $key ), false );
		}
		foreach ( self::SILENT_ATTRIBUTES[ $name ] ?? array() as $path ) {
			$paths[] = array( $path, false );
		}
		foreach ( self::DISPLAY_ATTRIBUTES[ $name ] ?? array() as $path ) {
			$paths[] = array( $path, true );
		}

		// A background image on any block names its attachment beside its URL.
		$paths[] = array( array( 'style', 'background', 'backgroundImage', 'id' ), false );

		$lost_id = false;
		foreach ( $paths as list( $path, $changes_display ) ) {
			if ( self::unset_path( $attributes, $path ) ) {
				$lost_id   = $lost_id || array( 'id' ) === $path;
				$removed[] = array(
					'block'          => $name,
					'attribute'      => implode( '.', $path ),
					'changesDisplay' => $changes_display,
				);
			}
		}

		// The binding the editor adds to a link to a post, which reads the post by the ID
		// that was just removed and would leave the link with no address.
		if ( $lost_id && in_array( $name, array( 'core/navigation-link', 'core/navigation-submenu' ), true )
			&& self::unset_path( $attributes, array( 'metadata', 'bindings', 'url' ) ) ) {
			self::prune( $attributes, array( 'metadata', 'bindings' ) );
			$removed[] = array(
				'block'          => $name,
				'attribute'      => 'metadata.bindings.url',
				'changesDisplay' => false,
			);
		}

		// What core's own "Create pattern" stamps on the blocks of an unsynced site pattern.
		if ( isset( $attributes->metadata->patternName ) && is_string( $attributes->metadata->patternName )
			&& preg_match( '#^core/block/\d+$#', $attributes->metadata->patternName ) ) {
			unset( $attributes->metadata->patternName );
			self::prune( $attributes, array( 'metadata' ) );

			$removed[] = array(
				'block'          => $name,
				'attribute'      => 'metadata.patternName',
				'changesDisplay' => false,
			);
		}

		return $removed;
	}

	/**
	 * Removes the objects along a path that have been left empty, innermost first.
	 *
	 * @param \stdClass $attributes Attributes, changed in place.
	 * @param string[]  $path The keys to follow.
	 * @return void
	 */
	private static function prune( \stdClass $attributes, array $path ) {
		while ( $path ) {
			$holder = $attributes;
			$last   = array_pop( $path );

			foreach ( $path as $key ) {
				if ( ! isset( $holder->{$key} ) || ! $holder->{$key} instanceof \stdClass ) {
					return;
				}
				$holder = $holder->{$key};
			}

			if ( ! isset( $holder->{$last} ) || ! $holder->{$last} instanceof \stdClass || get_object_vars( $holder->{$last} ) ) {
				return;
			}

			unset( $holder->{$last} );
		}
	}

	/**
	 * Removes the value at a path, when there is one that says something. An empty list, an
	 * empty string and a zero are what the block's own defaults are, and stay.
	 *
	 * @param \stdClass $attributes Attributes, changed in place.
	 * @param string[]  $path The keys to follow.
	 * @return bool Whether something was removed.
	 */
	private static function unset_path( \stdClass $attributes, array $path ) {
		$last   = array_pop( $path );
		$holder = $attributes;

		foreach ( $path as $key ) {
			if ( ! isset( $holder->{$key} ) || ! $holder->{$key} instanceof \stdClass ) {
				return false;
			}
			$holder = $holder->{$key};
		}

		if ( ! isset( $holder->{$last} ) ) {
			return false;
		}

		$value = $holder->{$last};
		if ( '' === $value || 0 === $value || array() === $value || ( $value instanceof \stdClass && ! get_object_vars( $value ) ) ) {
			return false;
		}

		unset( $holder->{$last} );

		return true;
	}

	/**
	 * The site patterns some markup places, at any depth: the post ID of every `core/block`.
	 *
	 * @param string $content Block markup.
	 * @return int[] Post IDs, each once, in document order.
	 */
	public static function site_pattern_references( $content ) {
		$content = (string) $content;
		if ( false === strpos( $content, 'block' ) ) {
			return array();
		}

		$ids = array();
		foreach ( self::tokens( $content ) as $token ) {
			if ( 'html' !== $token['type'] && 'close' !== $token['type'] && 'core/block' === $token['name']
				&& isset( $token['attributes']->ref ) && is_numeric( $token['attributes']->ref ) && (int) $token['attributes']->ref > 0 ) {
				$ids[] = (int) $token['attributes']->ref;
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * The addresses on this site that some markup still holds: what could not be moved
	 * into the theme or turned into a call, and so will not be there on another site.
	 *
	 * @param string $content Block markup, as it is about to be written to a theme file.
	 * @return string[] URLs, each once, in document order.
	 */
	public static function site_urls( $content ) {
		$hosts = array();
		foreach ( array( home_url(), site_url(), content_url(), wp_get_upload_dir()['baseurl'] ) as $base ) {
			$host = wp_parse_url( $base, PHP_URL_HOST );
			$port = wp_parse_url( $base, PHP_URL_PORT );
			if ( $host ) {
				$hosts[ preg_quote( $host . ( $port ? ':' . $port : '' ), '#' ) ] = true;
			}
		}

		if ( ! $hosts ) {
			return array();
		}

		$found = preg_match_all( '#https?:(?:\\\\?/){2}(?:' . implode( '|', array_keys( $hosts ) ) . ')(?![\w.:-])[^\s"\'<>)\\\\]*+(?:\\\\/[^\s"\'<>)\\\\]*+)*+#i', (string) $content, $matches );

		return $found ? array_values( array_unique( $matches[0] ) ) : array();
	}

	/**
	 * What a theme write removed, in the shape every answer carries it in.
	 *
	 * @param array[] $removed What update_theme_pattern() reported.
	 * @return array { attributes: array[], messages: string[] }
	 */
	public static function report( array $removed ) {
		return array(
			'attributes' => array_values( $removed ),
			'messages'   => self::messages( $removed ),
		);
	}

	/**
	 * What a person should be told of what a theme write did to their blocks: a sentence
	 * for each kind of block that can show something else now, and one for what still
	 * points at this site. Removals that change nothing say nothing.
	 *
	 * @param array[] $removed What update_theme_pattern() reported.
	 * @return string[] Sentences, each once.
	 */
	public static function messages( array $removed ) {
		$sentences = array(
			'core/navigation'   => __( 'A Navigation block named one of this site’s menus by its database ID. It now shows whichever menu a site has.', 'pattern-builder' ),
			'core/query'        => __( 'A Query Loop block filtered by this site’s categories, tags, authors or posts. Those filters were removed, so it lists more than it did.', 'pattern-builder' ),
			'core/terms-query'  => __( 'A Terms Query block listed terms chosen from this site’s database. It now lists every term.', 'pattern-builder' ),
			'core/latest-posts' => __( 'A Latest Posts block filtered by this site’s categories or authors. Those filters were removed, so it lists more than it did.', 'pattern-builder' ),
			'core/page-list'    => __( 'A Page List block started from one of this site’s pages. It now lists every page.', 'pattern-builder' ),
			'core/avatar'       => __( 'An Avatar block showed one of this site’s users. It now shows the author of whatever it is placed in.', 'pattern-builder' ),
		);

		$messages = array();
		$urls     = array();
		foreach ( $removed as $entry ) {
			if ( ! empty( $entry['siteUrl'] ) ) {
				$urls[] = $entry['siteUrl'];
			} elseif ( ! empty( $entry['changesDisplay'] ) && isset( $sentences[ $entry['block'] ] ) ) {
				$messages[ $entry['block'] ] = $sentences[ $entry['block'] ];
			}
		}

		if ( $urls ) {
			$messages['urls'] = sprintf(
				/* translators: %s: one or more URLs, comma separated. */
				_n(
					'One address still points at this site, where the theme can’t take it: %s.',
					'Some addresses still point at this site, where the theme can’t take them: %s.',
					count( $urls ),
					'pattern-builder'
				),
				implode( ', ', array_slice( $urls, 0, 5 ) ) . ( count( $urls ) > 5 ? '…' : '' )
			);
		}

		return array_values( $messages );
	}
}
