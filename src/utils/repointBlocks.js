/**
 * Moving the references to a pattern inside what the editor is holding: a tree of blocks,
 * or the markup the code editor keeps in their place.
 *
 * The server rewrites what is stored when a pattern is converted. A post already open in
 * this editor, with edits of its own, holds its blocks in memory and would save the old
 * reference straight back over that rewrite; this is the same move made on those blocks.
 */

/**
 * @typedef {Object} PatternAddress How a pattern is referenced.
 * @property {'slug'|'ref'}  type  `slug` for a theme pattern (core/pattern), `ref` for a
 *                                 user pattern (core/block).
 * @property {string|number} value The pattern's name, or its post ID.
 */

const BLOCK_OF = { slug: 'core/pattern', ref: 'core/block' };

/**
 * Whether a block is a reference to the pattern at an address.
 *
 * @param {Object}         block   A block.
 * @param {PatternAddress} address The address.
 * @return {boolean} Whether the block places that pattern.
 */
function isReferenceTo( block, address ) {
	if ( block?.name !== BLOCK_OF[ address.type ] ) {
		return false;
	}

	const named = block.attributes?.[ address.type ];

	// A ref arrives as a number from the parser and can be a string in hand-written markup.
	return address.type === 'ref'
		? Number( named ) === Number( address.value )
		: named === address.value;
}

/**
 * Points every reference to one pattern at another address, at any depth.
 *
 * Every other attribute, the slots the place fills among them, moves across as it is. A tree
 * that holds no such reference comes back as the same array, so a caller can tell nothing
 * changed.
 *
 * @param {Object[]}       blocks      The blocks.
 * @param {PatternAddress} from        The address the pattern had.
 * @param {PatternAddress} to          The address it has now.
 * @param {Function}       createBlock `createBlock` from `@wordpress/blocks`.
 * @return {Object[]} The blocks, with the references moved.
 */
export function repointBlocks( blocks, from, to, createBlock ) {
	let changed = false;

	const moved = ( blocks || [] ).map( ( block ) => {
		if ( isReferenceTo( block, from ) ) {
			changed = true;
			const { slug, ref, ...rest } = block.attributes;

			return createBlock( BLOCK_OF[ to.type ], {
				[ to.type ]: to.type === 'ref' ? Number( to.value ) : to.value,
				...rest,
			} );
		}

		const innerBlocks = repointBlocks(
			block.innerBlocks,
			from,
			to,
			createBlock
		);
		if ( innerBlocks === block.innerBlocks ) {
			return block;
		}

		changed = true;
		return { ...block, innerBlocks };
	} );

	return changed ? moved : blocks;
}

// The same comment `Pattern_Builder_References::REFERENCE` matches: a void reference only.
const REFERENCE = /<!--\s+wp:(?:core\/)?(pattern|block)\s+(\{.*?\})\s+\/-->/gs;

/**
 * The address a reference comment names.
 *
 * @param {string} block      `pattern` or `block`, from the comment.
 * @param {string} attributes The comment's attributes, as JSON.
 * @return {PatternAddress|null} The address, or null when it names none.
 */
function addressInComment( block, attributes ) {
	let parsed;
	try {
		parsed = JSON.parse( attributes );
	} catch {
		return null;
	}

	if ( ! parsed || typeof parsed !== 'object' || Array.isArray( parsed ) ) {
		return null;
	}
	if ( block === 'pattern' && typeof parsed.slug === 'string' ) {
		return { type: 'slug', value: parsed.slug.trim(), attributes: parsed };
	}
	if (
		block === 'block' &&
		[ 'number', 'string' ].includes( typeof parsed.ref )
	) {
		return { type: 'ref', value: Number( parsed.ref ), attributes: parsed };
	}

	return null;
}

/**
 * Whether two addresses name the same pattern.
 *
 * @param {PatternAddress|null} a One address.
 * @param {PatternAddress}      b The other.
 * @return {boolean} Whether they match.
 */
function isSameAddress( a, b ) {
	if ( ! a || a.type !== b.type ) {
		return false;
	}

	return a.type === 'ref'
		? Number( a.value ) === Number( b.value )
		: a.value === b.value;
}

/**
 * Block attributes as a block comment writes them, escaped as `serialize_block_attributes()`
 * and `@wordpress/blocks` both escape them.
 *
 * @param {Object} attributes The attributes.
 * @return {string} The JSON.
 */
function serializeAttributes( attributes ) {
	return JSON.stringify( attributes )
		.replace( /--/g, '\\u002d\\u002d' )
		.replace( /</g, '\\u003c' )
		.replace( />/g, '\\u003e' )
		.replace( /&/g, '\\u0026' )
		.replace( /\\"/g, '\\u0022' );
}

/**
 * Whether a piece of markup references a pattern.
 *
 * @param {string}         content Block markup.
 * @param {PatternAddress} address The pattern's address.
 * @return {boolean} Whether it does.
 */
export function markupReferences( content, address ) {
	if ( typeof content !== 'string' ) {
		return false;
	}

	for ( const [ , block, attributes ] of content.matchAll( REFERENCE ) ) {
		if ( isSameAddress( addressInComment( block, attributes ), address ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Points every reference to one pattern in a piece of markup at another address.
 *
 * Only the matching comments change, as `Pattern_Builder_References::repoint()` changes
 * them, so whatever else the code editor holds is left exactly as it was typed.
 *
 * @param {string}         content Block markup.
 * @param {PatternAddress} from    The address the pattern had.
 * @param {PatternAddress} to      The address it has now.
 * @return {string} The markup, with the references moved.
 */
export function repointMarkup( content, from, to ) {
	if ( typeof content !== 'string' ) {
		return content;
	}

	return content.replace( REFERENCE, ( match, block, attributes ) => {
		const named = addressInComment( block, attributes );
		if ( ! isSameAddress( named, from ) ) {
			return match;
		}

		const { slug, ref, ...rest } = named.attributes;
		const moved = {
			[ to.type ]: to.type === 'ref' ? Number( to.value ) : to.value,
			...rest,
		};

		return `<!-- wp:${
			to.type === 'ref' ? 'block' : 'pattern'
		} ${ serializeAttributes( moved ) } /-->`;
	} );
}
