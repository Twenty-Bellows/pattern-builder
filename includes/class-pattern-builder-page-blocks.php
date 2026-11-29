<?php

namespace TwentyBellows\PatternBuilder;

use WP_Error;

/**
 * The blocks of a post as a caller with no editor names them: by a fragment of the post's
 * own markup, which has to be whole blocks next to each other, where a pattern could take
 * their place.
 */
class Pattern_Builder_Page_Blocks {
	/**
	 * The comment that opens, closes or is a block, as WordPress's block parser reads it.
	 */
	const DELIMITER = '/<!--\s+(?P<closer>\/)?wp:(?P<namespace>[a-z][a-z0-9_-]*\/)?(?P<name>[a-z][a-z0-9_-]*)\s+(?P<attrs>{(?:(?:[^}]+|}+(?=})|(?!}\s+\/?-->).)*+)?}\s+)?(?P<void>\/)?-->/s';

	/**
	 * Post types whose content is blocks but which are not a page of the site's content,
	 * with what reads and writes each instead.
	 */
	const NOT_PAGES = array(
		'wp_template'      => 'template',
		'wp_template_part' => 'template',
		'wp_block'         => 'pattern',
		'pb_pattern'       => 'pattern',
		'wp_navigation'    => 'other',
		'wp_global_styles' => 'other',
		'wp_font_family'   => 'other',
		'wp_font_face'     => 'other',
		'revision'         => 'other',
		'attachment'       => 'other',
	);

	/**
	 * How long a row of a top-level block's text is in an outline.
	 */
	const PREVIEW_LENGTH = 80;

	/**
	 * The post a caller named, when it is one whose blocks the current user may take a
	 * pattern from: a post type edited in the block editor, not in the Trash, that the user
	 * may edit.
	 *
	 * @param string|int $id The post's ID, or its address on this site.
	 * @return \WP_Post|WP_Error
	 */
	public static function post_for( $id ) {
		$id = trim( (string) $id );

		if ( '' !== $id && ! ctype_digit( $id ) ) {
			$id = (string) url_to_postid( $id );
		}

		$post = ctype_digit( $id ) && (int) $id > 0 ? get_post( (int) $id ) : null;

		if ( ! $post ) {
			return new WP_Error(
				'pb_post_not_found',
				__( 'No post or page was found for that postId. Send its ID, or its address on this site.', 'pattern-builder' ),
				array( 'status' => 404 )
			);
		}

		// Before saying anything about a post, since its type and status are not everyone's to know.
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return new WP_Error(
				'pb_cannot_edit_post',
				__( 'You do not have permission to edit that post, so its blocks cannot be read or replaced. Nothing was changed.', 'pattern-builder' ),
				array( 'status' => 403 )
			);
		}

		$kind = self::NOT_PAGES[ $post->post_type ] ?? ( use_block_editor_for_post_type( $post->post_type ) ? '' : 'other' );

		if ( 'template' === $kind ) {
			return new WP_Error(
				'pb_not_a_page',
				__( 'That is a template or a template part, not a page. Read it with get-template and change it with update-template; a part of one becomes a pattern by storing that markup with create-pattern and placing it in the template with update-template.', 'pattern-builder' ),
				array( 'status' => 400 )
			);
		}

		if ( 'pattern' === $kind ) {
			return new WP_Error(
				'pb_not_a_page',
				__( 'That is a pattern already, not a page. Read it with get-pattern; duplicate-pattern makes a second one of it.', 'pattern-builder' ),
				array( 'status' => 400 )
			);
		}

		if ( 'other' === $kind ) {
			return new WP_Error(
				'pb_not_a_page',
				sprintf(
					/* translators: %s: a post type's name. */
					__( 'That post is of the type %s, which is not content edited in the block editor, so there are no blocks on it to make a pattern from.', 'pattern-builder' ),
					$post->post_type
				),
				array( 'status' => 400 )
			);
		}

		if ( in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
			return new WP_Error(
				'pb_post_not_editable',
				'trash' === $post->post_status
					? __( 'That post is in the Trash. Restore it before making a pattern from its blocks.', 'pattern-builder' )
					: __( 'That post has not been saved yet, so it has no blocks to make a pattern from.', 'pattern-builder' ),
				array( 'status' => 409 )
			);
		}

		return $post;
	}

	/**
	 * Who has a post open in the editor right now, the current user included: a save from
	 * that editor would put back what a write from here replaced.
	 *
	 * WordPress's own wp_check_post_lock() lets the user who holds the lock through, which is
	 * right for a person returning to their own editor and wrong for an agent writing as that
	 * person while the editor is open.
	 *
	 * @param int $post_id The post.
	 * @return int The user's ID, or 0 when nobody has it open.
	 */
	public static function open_in_editor_by( $post_id ) {
		$lock = (string) get_post_meta( $post_id, '_edit_lock', true );

		if ( '' === $lock ) {
			return 0;
		}

		$parts = explode( ':', $lock );
		$time  = (int) $parts[0];
		$user  = isset( $parts[1] ) ? (int) $parts[1] : (int) get_post_meta( $post_id, '_edit_last', true );

		/** This filter is documented in wp-admin/includes/ajax-actions.php */
		$window = (int) apply_filters( 'wp_check_post_lock_window', 150 );

		return ( $time && $time > time() - $window && $user ) ? $user : 0;
	}

	/**
	 * The refusal for a post someone has open in the editor.
	 *
	 * @param int $user_id Who has it open.
	 * @return WP_Error
	 */
	public static function open_in_editor_error( $user_id ) {
		$user = get_userdata( $user_id );
		$name = $user ? $user->display_name : __( 'someone', 'pattern-builder' );

		return new WP_Error(
			'pb_post_locked',
			get_current_user_id() === (int) $user_id
				? __( 'That post is open in the editor under the account you are calling as. A save from that editor would put the blocks back over this change, so nothing was changed. Ask for the editor to be saved and closed, then call again; the lock clears a few minutes after it closes.', 'pattern-builder' )
				: sprintf(
					/* translators: %s: a user's display name. */
					__( 'That post is being edited by %s right now. A write from here would be lost to, or would overwrite, what they are doing, so nothing was changed. Call again once they have closed the editor.', 'pattern-builder' ),
					$name
				),
			array(
				'status'   => 409,
				'lockedBy' => $name,
			)
		);
	}

	/**
	 * The refusal for markup whose block comments do not pair up.
	 *
	 * @return WP_Error
	 */
	private static function not_read() {
		return new WP_Error(
			'pb_page_not_read',
			__( 'The post’s block markup could not be read to the end: a block is opened and never closed, or closed without being opened. Nothing was changed. Open the post in the editor and resolve what it reports first.', 'pattern-builder' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * Every block in some markup, in document order, with where it starts and ends.
	 *
	 * @param string $content Block markup.
	 * @return array[]|WP_Error Each block: name, attributes, start, end (byte offsets, end
	 * exclusive) and parent (the index of the block it is directly inside, or null).
	 */
	private static function scan( $content ) {
		if ( false === preg_match_all( self::DELIMITER, $content, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return self::not_read();
		}

		$blocks = array();
		$open   = array();

		foreach ( $found as $match ) {
			$group = static function ( $name ) use ( $match ) {
				return isset( $match[ $name ] ) && -1 !== $match[ $name ][1] ? $match[ $name ][0] : '';
			};
			$start = $match[0][1];
			$end   = $start + strlen( $match[0][0] );
			$name  = ( '' !== $group( 'namespace' ) ? $group( 'namespace' ) : 'core/' ) . $group( 'name' );

			if ( '' !== $group( 'closer' ) ) {
				if ( ! $open || $blocks[ end( $open ) ]['name'] !== $name ) {
					return self::not_read();
				}

				$blocks[ array_pop( $open ) ]['end'] = $end;
				continue;
			}

			$attributes = '' !== $group( 'attrs' ) ? json_decode( $group( 'attrs' ), true ) : array();
			$is_void    = '' !== $group( 'void' );
			$blocks[]   = array(
				'name'       => $name,
				'attributes' => is_array( $attributes ) ? $attributes : array(),
				'start'      => $start,
				'end'        => $is_void ? $end : null,
				'parent'     => $open ? end( $open ) : null,
			);

			if ( ! $is_void ) {
				$open[] = count( $blocks ) - 1;
			}
		}

		return $open ? self::not_read() : $blocks;
	}

	/**
	 * A post's top-level blocks, for choosing which to make a pattern from.
	 *
	 * @param string $content The post's markup.
	 * @return array[]|WP_Error Each: index, name, the start of its text, and its length in bytes.
	 */
	public static function outline( $content ) {
		$blocks = self::scan( $content );
		if ( is_wp_error( $blocks ) ) {
			return $blocks;
		}

		$outline = array();

		foreach ( $blocks as $block ) {
			if ( null !== $block['parent'] ) {
				continue;
			}

			$text      = trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( substr( $content, $block['start'], $block['end'] - $block['start'] ) ) ) );
			$outline[] = array(
				'index'   => count( $outline ),
				'name'    => $block['name'],
				'preview' => function_exists( 'mb_substr' ) ? mb_substr( $text, 0, self::PREVIEW_LENGTH ) : substr( $text, 0, self::PREVIEW_LENGTH ),
				'length'  => $block['end'] - $block['start'],
			);
		}

		return $outline;
	}

	/**
	 * The refusal for a fragment that is not whole blocks side by side.
	 *
	 * @return WP_Error
	 */
	private static function cut_error() {
		return new WP_Error(
			'pb_blocks_cut',
			__( 'The fragment was found, but it is not whole blocks next to each other: it has to begin with a block’s opening comment and end with the closing comment of that block, or of a later block directly inside the same parent, with nothing but blocks in between. Nothing was changed. Cut the fragment at block boundaries and call again.', 'pattern-builder' ),
			array( 'status' => 400 )
		);
	}

	/**
	 * The blocks a fragment of a post's markup names, when it names whole ones.
	 *
	 * The fragment has to occur exactly once: as it is, or failing that with any run of
	 * whitespace standing for any other. What is selected is what the post holds there, not
	 * what was sent.
	 *
	 * @param string $content The post's markup.
	 * @param string $fragment The markup to find in it.
	 * @return array|WP_Error {
	 *     @type int     $start   Where the selection starts in the post's markup.
	 *     @type int     $end     Where it ends, exclusive.
	 *     @type string  $content The selected markup, as the post holds it.
	 *     @type array[] $blocks  The selected blocks, which are siblings: name, attributes.
	 *     @type array[] $ancestors The blocks the selection is inside, nearest first.
	 * }
	 */
	public static function select( $content, $fragment ) {
		$content = (string) $content;
		// Overlapping, so that two of three identical blocks are found in both places they are.
		$matches = '' === trim( (string) $fragment ) ? array() : Pattern_Builder_Abilities::fragment_matches( $content, trim( (string) $fragment ), true );

		if ( is_wp_error( $matches ) ) {
			return $matches;
		}

		if ( ! $matches ) {
			return new WP_Error(
				'pb_blocks_not_found',
				__( 'The fragment matches nothing in the post’s content as it is now, even ignoring whitespace, so nothing was changed. The post may have changed since you read it: read it again with get-page-blocks, and copy the blocks from what comes back.', 'pattern-builder' ),
				array( 'status' => 400 )
			);
		}

		if ( count( $matches ) > 1 ) {
			$lines = array();
			foreach ( $matches as $match ) {
				$lines[] = substr_count( substr( $content, 0, $match[0] ), "\n" ) + 1;
			}
			$lines = array_values( array_unique( $lines ) );

			return new WP_Error(
				'pb_blocks_ambiguous',
				sprintf(
					/* translators: %s: line numbers. */
					__( 'The fragment matches more than once in the post’s content (lines %s), so nothing was changed. Blocks that repeat cannot be told apart by their own markup: include the block before or after them, or the container they are in.', 'pattern-builder' ),
					implode( ', ', $lines )
				),
				array(
					'status' => 400,
					'lines'  => $lines,
				)
			);
		}

		$found = substr( $content, $matches[0][0], $matches[0][1] );
		$start = $matches[0][0] + strlen( $found ) - strlen( ltrim( $found ) );
		$found = trim( $found );
		$end   = $start + strlen( $found );

		$blocks = self::scan( $content );
		if ( is_wp_error( $blocks ) ) {
			return $blocks;
		}

		$first = null;
		foreach ( $blocks as $index => $block ) {
			if ( $block['start'] === $start ) {
				$first = $index;
				break;
			}
		}

		if ( null === $first ) {
			return self::cut_error();
		}

		$parent   = $blocks[ $first ]['parent'];
		$selected = array();
		$cursor   = $start;
		$count    = count( $blocks );

		for ( $index = $first; $index < $count && $blocks[ $index ]['start'] < $end; $index++ ) {
			if ( $blocks[ $index ]['parent'] !== $parent ) {
				continue;
			}

			// Between two blocks of a container is the container's own markup, or loose HTML.
			if ( '' !== trim( substr( $content, $cursor, $blocks[ $index ]['start'] - $cursor ) ) ) {
				return self::cut_error();
			}

			$selected[] = $blocks[ $index ];
			$cursor     = $blocks[ $index ]['end'];
		}

		if ( ! $selected || $cursor !== $end ) {
			return self::cut_error();
		}

		$ancestors = array();
		for ( $up = $parent; null !== $up; $up = $blocks[ $up ]['parent'] ) {
			$ancestors[] = $blocks[ $up ];
		}

		return array(
			'start'     => $start,
			'end'       => $end,
			'content'   => $found,
			'blocks'    => $selected,
			'ancestors' => $ancestors,
		);
	}

	/**
	 * Whether selected blocks could become a pattern where they are, by the rules the
	 * editor offers "Create theme pattern" by: not one that is a pattern already, only
	 * blocks that may be reusable and may be removed, and only where a pattern may be placed.
	 *
	 * Whether each block is valid is not among them. That is decided by a block's save(),
	 * which only a browser runs.
	 *
	 * @param array  $selection What select() answered.
	 * @param string $post_type The post's type, which can lock what its posts hold.
	 * @return true|WP_Error
	 */
	public static function placeable( array $selection, $post_type = '' ) {
		$blocks   = $selection['blocks'];
		$registry = \WP_Block_Type_Registry::get_instance();

		if ( 1 === count( $blocks ) && ( in_array( $blocks[0]['name'], array( 'core/pattern', 'core/block' ), true ) || ! empty( $blocks[0]['attributes']['metadata']['patternName'] ) ) ) {
			return new WP_Error(
				'pb_already_a_pattern',
				__( 'That block is a pattern already: an instance of one, or the blocks of an unsynced one. Nothing was changed. duplicate-pattern makes a second pattern from the first.', 'pattern-builder' ),
				array( 'status' => 400 )
			);
		}

		foreach ( $blocks as $block ) {
			$type = $registry->get_registered( $block['name'] );

			if ( ! $type || ! block_has_support( $type, 'reusable', true ) || ! empty( $type->parent ) ) {
				return new WP_Error(
					'pb_block_not_reusable',
					sprintf(
						/* translators: %s: a block's name. */
						__( 'A %s block cannot become a pattern by itself: this site has not registered it, it does not support being reused, or it only exists inside a particular parent block. Nothing was changed. Select the block that contains it instead.', 'pattern-builder' ),
						$block['name']
					),
					array(
						'status' => 400,
						'block'  => $block['name'],
					)
				);
			}

			if ( ! empty( $block['attributes']['lock']['remove'] ) ) {
				return new WP_Error(
					'pb_block_locked',
					sprintf(
						/* translators: %s: a block's name. */
						__( 'A %s block among these is locked against being removed, and making a synced pattern replaces the blocks. Nothing was changed.', 'pattern-builder' ),
						$block['name']
					),
					array(
						'status' => 409,
						'block'  => $block['name'],
					)
				);
			}
		}

		foreach ( $selection['ancestors'] as $depth => $ancestor ) {
			$type    = $registry->get_registered( $ancestor['name'] );
			$allowed = null;

			if ( 0 === $depth ) {
				if ( isset( $ancestor['attributes']['allowedBlocks'] ) && is_array( $ancestor['attributes']['allowedBlocks'] ) ) {
					$allowed = $ancestor['attributes']['allowedBlocks'];
				} elseif ( $type && isset( $type->allowed_blocks ) && is_array( $type->allowed_blocks ) ) {
					$allowed = $type->allowed_blocks;
				}
			}

			$lock = $ancestor['attributes']['templateLock'] ?? null;

			if ( ( null !== $allowed && ! in_array( 'core/pattern', $allowed, true ) ) || in_array( $lock, array( 'all', 'insert', 'contentOnly' ), true ) ) {
				return new WP_Error(
					'pb_pattern_not_allowed_here',
					sprintf(
						/* translators: %s: a block's name. */
						__( 'These blocks are inside a %s block that takes only particular blocks, or is locked, so a pattern cannot be placed where they are. Nothing was changed. Select the block that contains them instead.', 'pattern-builder' ),
						$ancestor['name']
					),
					array(
						'status' => 400,
						'block'  => $ancestor['name'],
					)
				);
			}

			// A lock a container sets stops at a container that unsets it.
			if ( false === $lock ) {
				return true;
			}
		}

		$type = '' !== $post_type ? get_post_type_object( $post_type ) : null;

		if ( $type && in_array( $type->template_lock, array( 'all', 'insert', 'contentOnly' ), true ) ) {
			return new WP_Error(
				'pb_pattern_not_allowed_here',
				sprintf(
					/* translators: %s: a post type's name. */
					__( 'Posts of the type %s are locked to the blocks their template gives them, so a pattern cannot take the place of these. Nothing was changed. Make an unsynced pattern from them elsewhere, or with create-pattern.', 'pattern-builder' ),
					$post_type
				),
				array( 'status' => 400 )
			);
		}

		return true;
	}

	/**
	 * A post's markup with a selection replaced by one instance of a synced theme pattern,
	 * as the editor's "Create theme pattern" leaves it: the pattern's slug and nothing else.
	 *
	 * @param string $content The post's markup.
	 * @param array  $selection What select() answered for that markup.
	 * @param string $slug The pattern's namespaced name.
	 * @return string
	 */
	public static function with_instance( $content, array $selection, $slug ) {
		return substr( $content, 0, $selection['start'] )
			. get_comment_delimited_block_content( 'core/pattern', array( 'slug' => (string) $slug ), '' )
			. substr( $content, $selection['end'] );
	}

	/**
	 * Makes sure a post's content as it is now is kept as a revision, which is the undo for
	 * a write that replaces part of it. WordPress saves a revision after an update, of what
	 * the update wrote; a post that has none yet would lose what it held before.
	 *
	 * @param \WP_Post $post The post, before it is updated.
	 * @return int|null The revision holding the content as it is now, or null when this
	 * post keeps no revisions.
	 */
	public static function keep_revision( $post ) {
		if ( ! wp_revisions_enabled( $post ) ) {
			return null;
		}

		wp_save_post_revision( $post->ID );

		foreach ( wp_get_post_revisions( $post->ID, array( 'posts_per_page' => 5 ) ) as $revision ) {
			if ( ! wp_is_post_autosave( $revision ) && $revision->post_content === $post->post_content ) {
				return (int) $revision->ID;
			}
		}

		return null;
	}
}
