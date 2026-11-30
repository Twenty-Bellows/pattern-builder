<?php
/**
 * What PHP can say about template markup before it is stored.
 *
 * @package PatternBuilder
 */

namespace TwentyBellows\PatternBuilder;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The checks a template or template part runs before it lands in the theme, on top of the
 * ones every pattern runs.
 */
class Pattern_Builder_Template_Checks {
	/**
	 * The keys of a core/query that hold database IDs.
	 */
	const QUERY_ID_FILTERS = array( 'taxQuery', 'author', 'exclude', 'parents' );

	/**
	 * Blocks that carry an image, and the attributes the image is in.
	 */
	const MEDIA_ATTRIBUTES = array(
		'core/image'      => array( 'url', 'id' ),
		'core/cover'      => array( 'url', 'id' ),
		'core/media-text' => array( 'mediaUrl', 'mediaId' ),
	);

	/**
	 * Check template markup, refusing it with every problem named.
	 *
	 * @param string $type "template" or "template-part".
	 * @param string $slug The slug it is being stored under.
	 * @param string $markup Block markup.
	 * @return true|WP_Error `pb_markup_refused`, with every problem under `problems`.
	 */
	public static function check( $type, $slug, $markup ) {
		$problems = self::problems( $type, $slug, (string) $markup );

		if ( ! $problems ) {
			return true;
		}

		return new WP_Error(
			'pb_markup_refused',
			sprintf(
				/* translators: %s: the problems, each a sentence. */
				__( 'The markup was not stored: %s', 'pattern-builder' ),
				implode( ' ', $problems )
			),
			array(
				'status'   => 400,
				'problems' => $problems,
			)
		);
	}

	/**
	 * Every problem in some template markup, the pattern checks' first.
	 *
	 * @param string $type "template" or "template-part".
	 * @param string $slug The slug it is being stored under.
	 * @param string $markup Block markup.
	 * @return string[]
	 */
	public static function problems( $type, $slug, $markup ) {
		$problems = array_merge(
			Pattern_Builder_Markup_Checks::problems( $markup ),
			self::part_references( parse_blocks( $markup ), $type, (string) $slug )
		);

		return array_values( array_unique( $problems ) );
	}

	/**
	 * The slugs of the active theme's parts some markup places.
	 *
	 * @param string $markup Block markup.
	 * @return string[]
	 */
	public static function part_slugs( $markup ) {
		if ( false === strpos( (string) $markup, 'template-part' ) ) {
			return array();
		}

		$slugs = array();
		foreach ( self::every_block( parse_blocks( (string) $markup ) ) as $block ) {
			$part = self::own_part( $block );
			if ( null !== $part ) {
				$slugs[] = $part;
			}
		}

		return array_values( array_unique( $slugs ) );
	}

	/**
	 * The part a block places, when it is a reference to one of the active theme's parts.
	 *
	 * @param array $block A parsed block.
	 * @return string|null
	 */
	private static function own_part( $block ) {
		if ( 'core/template-part' !== $block['blockName'] ) {
			return null;
		}

		$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
		$part  = isset( $attrs['slug'] ) ? (string) $attrs['slug'] : '';
		// Core looks a slug up as written, so one with whitespace around it reaches no part.
		if ( '' === $part || trim( $part ) !== $part || ( isset( $attrs['theme'] ) && get_stylesheet() !== $attrs['theme'] ) ) {
			return null;
		}

		return $part;
	}

	/**
	 * Whether a part places another, directly or through the parts it places.
	 *
	 * @param Pattern_Builder_Template_Store $store The store.
	 * @param string                         $from The part to start from.
	 * @param string                         $target The part to look for.
	 * @param array                          $seen Parts already followed.
	 * @return bool
	 */
	private static function places_part( $store, $from, $target, &$seen ) {
		if ( isset( $seen[ $from ] ) ) {
			return false;
		}
		$seen[ $from ] = true;

		$record = $store->find( 'template-part', $from );
		if ( null === $record ) {
			return false;
		}

		foreach ( self::part_slugs( $record['content'] ) as $next ) {
			if ( $next === $target || self::places_part( $store, $next, $target, $seen ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * What is worth fixing in template markup that does not stop it being stored.
	 *
	 * @param string $markup Block markup.
	 * @return array[] Warnings, each with a `code` and a `message`.
	 */
	public static function warnings( $markup ) {
		$blocks   = parse_blocks( (string) $markup );
		$warnings = array_merge( self::database_ids( $blocks ), self::media( $blocks ) );

		return array_merge( $warnings, Pattern_Builder_Composition_Checks::warnings( $markup ) );
	}

	/**
	 * Every `core/template-part` reference that will not render a part of this theme.
	 *
	 * @param array  $blocks Parsed blocks.
	 * @param string $type "template" or "template-part".
	 * @param string $slug The slug the markup is stored under.
	 * @return string[]
	 */
	private static function part_references( $blocks, $type, $slug ) {
		$problems = array();
		$store    = new Pattern_Builder_Template_Store();

		foreach ( self::every_block( $blocks ) as $block ) {
			if ( 'core/template-part' !== $block['blockName'] ) {
				continue;
			}

			$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
			$part  = isset( $attrs['slug'] ) ? (string) $attrs['slug'] : '';

			if ( '' === $part ) {
				$problems[] = __( 'A core/template-part block names no part: with no slug it renders as nothing at all.', 'pattern-builder' );
				continue;
			}

			if ( trim( $part ) !== $part ) {
				$problems[] = sprintf(
					/* translators: %s: the part slug as written, in quotes. */
					__( 'A core/template-part block names its part as %s, with whitespace around the slug. Core looks the slug up exactly as written, so the reference renders as nothing.', 'pattern-builder' ),
					'"' . $part . '"'
				);
				continue;
			}

			if ( isset( $attrs['theme'] ) && get_stylesheet() !== $attrs['theme'] ) {
				$problems[] = sprintf(
					/* translators: 1: part slug, 2: the theme the reference names. */
					__( 'The reference to the %1$s part names another theme, %2$s, so it renders that theme\'s part only while %2$s is active and nothing otherwise. Leave theme off, and the reference reaches this theme\'s own part.', 'pattern-builder' ),
					$part,
					(string) $attrs['theme']
				);
				continue;
			}

			if ( 'template-part' === $type && $part === $slug ) {
				$problems[] = sprintf(
					/* translators: %s: part slug. */
					__( 'The %s part places itself, and core renders a part inside itself as an error message.', 'pattern-builder' ),
					$part
				);
				continue;
			}

			if ( null === $store->find( 'template-part', $part ) ) {
				$problems[] = sprintf(
					/* translators: %s: part slug. */
					__( 'The reference to the %s part resolves to nothing in this theme, and an unresolved part renders as nothing at all. Store the part first; list-templates with type "template-part" says what exists.', 'pattern-builder' ),
					$part
				);
				continue;
			}

			$seen = array();
			if ( 'template-part' === $type && self::places_part( $store, $part, $slug, $seen ) ) {
				$problems[] = sprintf(
					/* translators: 1: the part being stored, 2: the part it places. */
					__( 'The %1$s part places %2$s, which already places %1$s, directly or through other parts. Core renders a part inside itself as an error message.', 'pattern-builder' ),
					$slug,
					$part
				);
			}
		}

		return $problems;
	}

	/**
	 * References that point at a row of this site's database by its ID, which means nothing in
	 * the theme anywhere else.
	 *
	 * @param array $blocks Parsed blocks.
	 * @return array[] Warnings.
	 */
	private static function database_ids( $blocks ) {
		$warnings = array();

		foreach ( self::every_block( $blocks ) as $block ) {
			$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();

			if ( 'core/navigation' === $block['blockName'] && ! empty( $attrs['ref'] ) ) {
				$warnings[] = array(
					'code'    => 'template_database_id',
					'message' => sprintf(
						/* translators: %d: the navigation menu's post ID. */
						__( 'A core/navigation block points at menu %d by its database ID. That ID is this site\'s menu, and on any other site the theme goes to it is nothing or somebody else\'s menu. Leave ref off and the block shows the menu the site has, or write the links into the block.', 'pattern-builder' ),
						(int) $attrs['ref']
					),
				);
			} elseif ( 'core/block' === $block['blockName'] && ! empty( $attrs['ref'] ) ) {
				$warnings[] = array(
					'code'    => 'template_database_id',
					'message' => sprintf(
						/* translators: %d: the synced pattern's post ID. */
						__( 'A core/block references synced pattern %d by its database ID, which no other site has. Store it as a theme pattern and reference it with core/pattern and its slug instead.', 'pattern-builder' ),
						(int) $attrs['ref']
					),
				);
			} elseif ( 'core/query' === $block['blockName'] ) {
				$filters = self::query_id_filters( $attrs );
				if ( $filters ) {
					$warnings[] = array(
						'code'    => 'template_database_id',
						'message' => sprintf(
							/* translators: %s: the query's filters, comma separated. */
							__( 'A core/query filters by database IDs (%s), which name this site\'s categories, authors or posts and nothing on any other site the theme goes to. Keep a theme\'s lists to a post type and an order, and say in the handoff when one needs a filter set after the theme is installed.', 'pattern-builder' ),
							implode( ', ', $filters )
						),
					);
				}
			}
		}

		return $warnings;
	}

	/**
	 * The filters of a query that holds database IDs. An inherited query takes the request's
	 * and ignores its own.
	 *
	 * @param array $attrs A core/query block's attributes.
	 * @return string[]
	 */
	private static function query_id_filters( $attrs ) {
		$query = isset( $attrs['query'] ) && is_array( $attrs['query'] ) ? $attrs['query'] : array();
		if ( ! empty( $query['inherit'] ) ) {
			return array();
		}

		$filters = array();
		foreach ( self::QUERY_ID_FILTERS as $filter ) {
			if ( ! empty( $query[ $filter ] ) ) {
				$filters[] = $filter;
			}
		}

		return $filters;
	}

	/**
	 * Media a template still names as this site's: by a media library ID, or by an address
	 * on this site. A write moves a file of the media library into a pattern of the theme,
	 * so what is left is what could not be a file to move.
	 *
	 * @param array $blocks Parsed blocks.
	 * @return array[] Warnings: one, naming the blocks, or none.
	 */
	private static function media( $blocks ) {
		$found = array();

		foreach ( self::every_block( $blocks ) as $block ) {
			$name = $block['blockName'];
			if ( ! isset( self::MEDIA_ATTRIBUTES[ $name ] ) ) {
				continue;
			}

			foreach ( self::MEDIA_ATTRIBUTES[ $name ] as $attribute ) {
				if ( empty( $block['attrs'][ $attribute ] ) ) {
					continue;
				}

				$value = $block['attrs'][ $attribute ];
				if ( ! is_string( $value ) || Pattern_Builder_Site_Data::site_urls( $value ) ) {
					$found[ $name ] = true;
					break;
				}
			}
		}

		if ( ! $found ) {
			return array();
		}

		return array(
			array(
				'code'    => 'template_media',
				'message' => sprintf(
					/* translators: %s: block names, comma separated. */
					__( 'The template names media as this site\'s (%s): by a media library ID, or by an address on this site that is not a file of the media library or the theme. A template file is plain HTML, so neither will travel with the theme. A file of the media library is moved into a pattern when the template is written; put anything else in the theme\'s own folder and name it from a pattern.', 'pattern-builder' ),
					implode( ', ', array_keys( $found ) )
				),
			),
		);
	}

	/**
	 * Every named block in a tree, depth first.
	 *
	 * @param array $blocks Parsed blocks.
	 * @return array[]
	 */
	private static function every_block( $blocks ) {
		$found = array();

		foreach ( $blocks as $block ) {
			if ( empty( $block['blockName'] ) ) {
				continue;
			}

			$found[] = $block;
			if ( ! empty( $block['innerBlocks'] ) ) {
				$found = array_merge( $found, self::every_block( $block['innerBlocks'] ) );
			}
		}

		return $found;
	}
}
