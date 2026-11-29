import apiFetch from '@wordpress/api-fetch';
import { __, sprintf } from '@wordpress/i18n';

/**
 * The registered category a piece of text names, by its label or its slug, whatever the case.
 *
 * @param {string} text       What was typed or chosen.
 * @param {Array}  registered The registered categories, each `{ name, label }`.
 * @return {Object|undefined} The category.
 */
export function findCategory( text, registered ) {
	const wanted = String( text ).trim().toLowerCase();

	if ( ! wanted ) {
		return undefined;
	}

	return ( registered || [] ).find(
		( category ) =>
			String( category.label ).toLowerCase() === wanted ||
			String( category.name ).toLowerCase() === wanted
	);
}

/**
 * What a category's token reads: its label, or its slug when nothing registers it.
 *
 * @param {string} slug       The category's slug.
 * @param {Array}  registered The registered categories.
 * @return {string} The words to show.
 */
export function categoryLabel( slug, registered ) {
	return (
		( registered || [] ).find( ( category ) => category.name === slug )
			?.label || slug
	);
}

/**
 * The labels to suggest: every registered category the pattern is not in yet.
 *
 * @param {Array}    registered The registered categories.
 * @param {string[]} chosen     The slugs the pattern carries.
 * @return {string[]} Labels.
 */
export function categorySuggestions( registered, chosen ) {
	return ( registered || [] )
		.filter( ( category ) => ! ( chosen || [] ).includes( category.name ) )
		.map( ( category ) => category.label );
}

/**
 * The entry that offers what was typed as a new category, when it names none there is.
 *
 * @param {string} input      What has been typed so far.
 * @param {Array}  registered The registered categories.
 * @return {string} The entry's text; empty when there is nothing to offer.
 */
export function addOffer( input, registered ) {
	const label = String( input || '' ).trim();

	if ( ! label || findCategory( label, registered ) ) {
		return '';
	}

	return sprintf(
		/* translators: %s: the name typed for a new pattern category. */
		__( 'Add "%s" to the theme', 'pattern-builder' ),
		label
	);
}

/**
 * Turns the control's tokens back into category slugs.
 *
 * A token is a slug the pattern already carried, the label of a suggestion that was
 * chosen, or the offer to add what was typed.
 *
 * @param {string[]} tokens     The tokens the field reports.
 * @param {string[]} previous   The slugs the pattern carried before.
 * @param {Array}    registered The registered categories.
 * @param {Object}   offers     Offer text => the label it offers to add.
 * @return {{categories: string[], add: string}} The slugs to keep, and the label of a
 *                                               category to add to the theme, or ''.
 */
export function resolveTokens( tokens, previous, registered, offers = {} ) {
	const categories = [];
	let add = '';

	( tokens || [] ).forEach( ( token ) => {
		const text = typeof token === 'string' ? token : token?.value || '';
		let slug = '';

		if ( ( previous || [] ).includes( text ) ) {
			slug = text;
		} else if ( Object.prototype.hasOwnProperty.call( offers, text ) ) {
			add = offers[ text ];
		} else {
			slug = findCategory( text, registered )?.name || '';
		}

		if ( slug && ! categories.includes( slug ) ) {
			categories.push( slug );
		}
	} );

	return { categories, add };
}

/**
 * A pattern's categories with one more, once.
 *
 * @param {string[]} categories The slugs the pattern carries now.
 * @param {string}   slug       The category to file it under as well.
 * @return {string[]} The slugs, the new one last.
 */
export function withCategory( categories, slug ) {
	return [
		...( categories || [] ).filter( ( other ) => other !== slug ),
		slug,
	];
}

/**
 * Adds a pattern category to the active theme.
 *
 * @param {string} label The category's label.
 * @return {Promise<Object>} `{ category, categories, notice }`: the category as it is
 *                           now registered, every registered category, and anything the
 *                           person has to be told.
 */
export function addThemeCategory( label ) {
	return apiFetch( {
		path: '/pattern-builder/v1/categories',
		method: 'POST',
		data: { label },
	} );
}

/**
 * What the server found wrong with how the theme loads its categories when the page was
 * printed: the generated file is there and the theme's functions.php does not load it.
 *
 * @return {string} What to tell the person; empty when there is nothing to say.
 */
export function unloadedCategoriesNotice() {
	return window.patternBuilderSettings?.categoriesNote || '';
}
