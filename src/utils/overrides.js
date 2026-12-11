/**
 * Which blocks of a pattern allow overrides, what each is called, and what a save would
 * take away from the places that fill them.
 */

import {
	OVERRIDES_SOURCE,
	applyRows,
	expandBindings,
	isOverride,
} from './bindings';

/**
 * The longest name suggested for a block, in characters.
 */
const SUGGESTION_LENGTH = 40;

/**
 * Whether any of a block's attributes is a pattern override.
 *
 * @param {?Object} bindings A block's `metadata.bindings`.
 * @return {boolean} Whether the block allows overrides.
 */
export function allowsOverrides( bindings ) {
	return Object.values( bindings || {} ).some( isOverride );
}

/**
 * A block's bindings with every attribute nothing else is connected to made a pattern
 * override.
 *
 * @param {?Object}  bindings  The block's current `metadata.bindings`.
 * @param {string[]} supported The block type's bindable attributes.
 * @return {Object|undefined} The bindings to write.
 */
export function withOverrides( bindings, supported ) {
	const rows = expandBindings( bindings, supported );

	supported.forEach( ( attribute ) => {
		if ( ! rows[ attribute ] ) {
			rows[ attribute ] = { source: OVERRIDES_SOURCE };
		}
	} );

	return applyRows( bindings, rows, supported );
}

/**
 * A block's bindings with its pattern overrides taken off, and every other connection kept.
 *
 * @param {?Object}  bindings  The block's current `metadata.bindings`.
 * @param {string[]} supported The block type's bindable attributes.
 * @return {Object|undefined} The bindings to write, or `undefined` when none are left.
 */
export function withoutOverrides( bindings, supported ) {
	const rows = expandBindings( bindings, supported );

	Object.keys( rows ).forEach( ( attribute ) => {
		if ( isOverride( rows[ attribute ] ) ) {
			delete rows[ attribute ];
		}
	} );

	return applyRows( bindings, rows, supported );
}

/**
 * Every block of a tree, in document order.
 *
 * @param {Object[]} blocks The blocks to walk.
 * @return {Object[]} The blocks, parents before their children.
 */
function flatten( blocks ) {
	return ( blocks || [] ).flatMap( ( block ) => [
		block,
		...flatten( block.innerBlocks ),
	] );
}

/**
 * The names instances store their content under: every named block of a pattern that
 * allows overrides.
 *
 * @param {Object[]} blocks The pattern's blocks.
 * @return {string[]} The names, each once, in document order.
 */
export function overrideNames( blocks ) {
	return [
		...new Set(
			flatten( blocks )
				.filter(
					( block ) =>
						!! block.attributes?.metadata?.name &&
						allowsOverrides( block.attributes.metadata.bindings )
				)
				.map( ( block ) => String( block.attributes.metadata.name ) )
		),
	];
}

/**
 * What a save would change about the names instances fill.
 *
 * A block renamed is a name removed and a name added: the places that fill the old name
 * do not fill the new one.
 *
 * @param {Object[]} saved   The pattern's blocks as they were last saved.
 * @param {Object[]} pending The blocks about to be saved.
 * @return {{removed: string[], added: string[]}} The names that go, and the ones that are new.
 */
export function overrideChanges( saved, pending ) {
	const before = overrideNames( saved );
	const after = overrideNames( pending );

	return {
		removed: before.filter( ( name ) => ! after.includes( name ) ),
		added: after.filter( ( name ) => ! before.includes( name ) ),
	};
}

/**
 * Plain text out of an attribute that may hold markup or a rich text value.
 *
 * @param {*} value The attribute.
 * @return {string} Its words, on one line.
 */
function plainText( value ) {
	return String( value ?? '' )
		.replace( /<[^>]*>/g, ' ' )
		.replace( /&nbsp;/g, ' ' )
		.replace( /\s+/g, ' ' )
		.trim();
}

/**
 * Text cut to the suggestion's length at the end of a word.
 *
 * @param {string} text The text.
 * @return {string} The text, or its first words.
 */
function truncate( text ) {
	if ( text.length <= SUGGESTION_LENGTH ) {
		return text;
	}

	const cut = text.slice( 0, SUGGESTION_LENGTH + 1 );
	const end = cut.lastIndexOf( ' ' );

	return (
		end > 0 ? cut.slice( 0, end ) : text.slice( 0, SUGGESTION_LENGTH )
	)
		.replace( /[\s.,;:!?–—-]+$/, '' )
		.trim();
}

/**
 * A plain name to suggest for a block that is about to allow overrides: what the block
 * says, or what kind of block it is, and never a name another block already has.
 *
 * @param {Object}   block      The block: `{ attributes }`.
 * @param {string}   blockTitle The block type's title, such as `Heading`.
 * @param {string[]} taken      The names other blocks of the pattern carry.
 * @return {string} The suggestion.
 */
export function suggestName( block, blockTitle, taken = [] ) {
	const attributes = block?.attributes || {};
	const words = truncate(
		plainText( attributes.content ) ||
			plainText( attributes.text ) ||
			plainText( attributes.alt ) ||
			plainText( attributes.title )
	);
	const base = words || blockTitle || '';
	const used = new Set(
		taken.map( ( name ) => String( name ).toLowerCase() )
	);

	if ( ! used.has( base.toLowerCase() ) ) {
		return base;
	}

	let count = 2;
	while ( used.has( `${ base } ${ count }`.toLowerCase() ) ) {
		count++;
	}

	return `${ base } ${ count }`;
}

/**
 * The names the other blocks of a pattern carry.
 *
 * @param {Object[]} blocks   The pattern's blocks.
 * @param {string}   clientId The block to leave out.
 * @return {string[]} The names.
 */
export function namesOfOtherBlocks( blocks, clientId ) {
	return flatten( blocks )
		.filter(
			( block ) =>
				block.clientId !== clientId &&
				!! block.attributes?.metadata?.name
		)
		.map( ( block ) => String( block.attributes.metadata.name ) );
}

/**
 * The names under which the other blocks of a pattern allow overrides: the ones a block
 * cannot take without sharing one place in every instance.
 *
 * @param {Object[]} blocks   The pattern's blocks.
 * @param {string}   clientId The block to leave out.
 * @return {string[]} The names.
 */
export function overrideNamesOfOtherBlocks( blocks, clientId ) {
	return flatten( blocks )
		.filter(
			( block ) =>
				block.clientId !== clientId &&
				!! block.attributes?.metadata?.name &&
				allowsOverrides( block.attributes.metadata.bindings )
		)
		.map( ( block ) => String( block.attributes.metadata.name ) );
}
