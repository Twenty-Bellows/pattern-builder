<?php
/**
 * What block markup holds that belongs to this site's database.
 *
 * @package PatternBuilder
 */

namespace TwentyBellows\PatternBuilder;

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
	 * A `core/block` reference is not removed, since the block is nothing without it:
	 * site_pattern_references() finds those for the caller to refuse.
	 *
	 * @param string $content Block markup. It may hold the PHP calls a theme pattern file
	 * is written with, which are passed over untouched.
	 * @return array {
	 *     @type string  $content The markup without them.
	 *     @type array[] $removed One entry per attribute removed: `block` (the block's name),
	 *                            `attribute` (dotted path), and `changesDisplay`, true when
	 *                            the block can show something else without it.
	 * }
	 */
	public static function strip( $content ) {
		$content = (string) $content;
		$removed = array();

		// A block's attributes are written back as JSON, which would escape the opening of
		// a PHP tag kept in one.
		$php     = array();
		$content = preg_replace_callback(
			'/<\?(?:php|=).*?\?>/s',
			static function ( $matches ) use ( &$php ) {
				$token         = 'pbsitedataphp' . count( $php ) . 'x';
				$php[ $token ] = $matches[0];

				return $token;
			},
			$content
		);

		$content = preg_replace_callback(
			'/<!--\s+wp:([a-z][a-z0-9_-]*\/)?([a-z][a-z0-9_-]*)\s+(\{(?:(?!-->).)*?\})\s+(\/?)-->/s',
			static function ( $matches ) use ( &$removed ) {
				$name       = ( '' === $matches[1] ? 'core/' : $matches[1] ) . $matches[2];
				$attributes = json_decode( $matches[3] );
				if ( ! $attributes instanceof \stdClass ) {
					return $matches[0];
				}

				$found = self::remove_from( $name, $attributes );
				if ( ! $found ) {
					return $matches[0];
				}

				foreach ( $found as $entry ) {
					$removed[] = $entry;
				}

				$written = get_object_vars( $attributes ) ? ' ' . serialize_block_attributes( $attributes ) : '';

				return '<!-- wp:' . $matches[1] . $matches[2] . $written . ' ' . $matches[4] . '-->';
			},
			$content
		);

		$content = self::strip_media_text_size( self::strip_attachment_markup( $content ) );

		return array(
			'content' => $php ? strtr( $content, $php ) : $content,
			'removed' => $removed,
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

		foreach ( $paths as list( $path, $changes_display ) ) {
			if ( self::unset_path( $attributes, $path ) ) {
				$removed[] = array(
					'block'          => $name,
					'attribute'      => implode( '.', $path ),
					'changesDisplay' => $changes_display,
				);
			}
		}

		// What core's own "Create pattern" stamps on the blocks of an unsynced site pattern.
		if ( isset( $attributes->metadata->patternName ) && is_string( $attributes->metadata->patternName )
			&& preg_match( '#^core/block/\d+$#', $attributes->metadata->patternName ) ) {
			unset( $attributes->metadata->patternName );
			if ( ! get_object_vars( $attributes->metadata ) ) {
				unset( $attributes->metadata );
			}

			$removed[] = array(
				'block'          => $name,
				'attribute'      => 'metadata.patternName',
				'changesDisplay' => false,
			);
		}

		return $removed;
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
	 * Removes the size class a Media & Text block writes on its image only while it names an
	 * attachment, which none does once strip() has run.
	 *
	 * @param string $content Block markup.
	 * @return string
	 */
	private static function strip_media_text_size( $content ) {
		if ( false === strpos( $content, 'wp:media-text' ) ) {
			return $content;
		}

		return preg_replace_callback(
			'/(<!--\s+wp:media-text\s+(?:\{(?:(?!-->).)*?\}\s+)?-->\s*<div[^>]*>\s*<figure[^>]*>\s*(?:<a[^>]*>\s*)?<img)([^>]*>)/s',
			static function ( $matches ) {
				$image = preg_replace_callback(
					'/\sclass="([^"]*)"/',
					static function ( $class ) {
						$kept = array_filter(
							preg_split( '/\s+/', $class[1], -1, PREG_SPLIT_NO_EMPTY ),
							static function ( $token ) {
								return 0 !== strpos( $token, 'size-' );
							}
						);

						return $kept ? ' class="' . implode( ' ', $kept ) . '"' : '';
					},
					$matches[2]
				);

				return $matches[1] . $image;
			},
			$content
		);
	}

	/**
	 * The site patterns some markup places: the post ID of every `core/block`.
	 *
	 * @param string $content Block markup.
	 * @return int[] Post IDs, each once, in document order.
	 */
	public static function site_pattern_references( $content ) {
		if ( false === strpos( (string) $content, 'wp:block' ) ) {
			return array();
		}

		preg_match_all( '/<!--\s+wp:(?:core\/)?block\s+(\{(?:(?!-->).)*?\})\s+\/?-->/s', (string) $content, $matches );

		$ids = array();
		foreach ( $matches[1] as $json ) {
			$attributes = json_decode( $json, true );
			if ( is_array( $attributes ) && ! empty( $attributes['ref'] ) ) {
				$ids[] = (int) $attributes['ref'];
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * What a person should be told of what strip() removed: a sentence for each kind of
	 * block that can show something else now. Removals that change nothing say nothing.
	 *
	 * @param array[] $removed What strip() reported.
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
		foreach ( $removed as $entry ) {
			if ( ! empty( $entry['changesDisplay'] ) && isset( $sentences[ $entry['block'] ] ) ) {
				$messages[ $entry['block'] ] = $sentences[ $entry['block'] ];
			}
		}

		return array_values( $messages );
	}
}
