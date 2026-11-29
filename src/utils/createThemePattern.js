/**
 * Making a theme pattern from a name, and from the blocks selected in an editor.
 */

import { __, sprintf } from '@wordpress/i18n';
import { dispatch } from '@wordpress/data';
import { store as noticesStore } from '@wordpress/notices';

/**
 * The request that creates a theme pattern from the dialog's two fields.
 *
 * The server makes the pattern's name from the title and numbers it when the theme already
 * has it, so no name is sent.
 *
 * @param {Object}  values         What the dialog collected.
 * @param {string}  values.title   The name the person typed.
 * @param {boolean} values.synced  Whether the pattern is synced.
 * @param {string}  values.content Block markup, when the pattern is made from blocks.
 * @return {{path: string, method: string, data: Object}} An apiFetch request.
 */
export function createThemePatternRequest( { title, synced, content } ) {
	const data = { title: ( title || '' ).trim(), synced: !! synced };

	if ( typeof content === 'string' && content !== '' ) {
		data.content = content;
	}

	return { path: '/pattern-builder/v1/patterns', method: 'POST', data };
}

/**
 * Whether the dialog has what it needs to create a pattern.
 *
 * @param {Object}  state          The dialog's state.
 * @param {string}  state.title    The name typed so far.
 * @param {boolean} state.isSaving Whether a request is already out.
 * @param {string}  state.problem  Why the theme can't be written, or ''.
 * @return {boolean} Whether Add does anything.
 */
export function canAddThemePattern( { title, isSaving, problem } ) {
	return ! isSaving && ! problem && ( title || '' ).trim() !== '';
}

/**
 * Whether "Create theme pattern" is offered for a selection, which is where WordPress
 * offers its own "Create pattern" and nowhere a theme pattern could not go.
 *
 * @param {Object[]} blocks               The selected blocks.
 * @param {Object}   can                  What the editor allows.
 * @param {boolean}  can.editTheme        Whether this user manages the theme.
 * @param {boolean}  can.insertPattern    Whether a pattern may be placed where the blocks are.
 * @param {boolean}  can.remove           Whether the blocks may be replaced.
 * @param {boolean}  can.isInsidePattern  Whether the blocks are part of a pattern's instance.
 * @param {Function} can.supportsReusable Whether a block, by name, may become a pattern.
 * @return {boolean} Whether to show the menu item.
 */
export function canCreateThemePatternFrom( blocks, can ) {
	if ( ! can.editTheme || ! can.insertPattern || ! can.remove ) {
		return false;
	}

	if ( ! blocks.length || can.isInsidePattern ) {
		return false;
	}

	// Already a pattern: an instance of a theme pattern or a site pattern, or the blocks of
	// an unsynced one.
	if (
		blocks.length === 1 &&
		( [ 'core/pattern', 'core/block' ].includes( blocks[ 0 ]?.name ) ||
			blocks[ 0 ]?.attributes?.metadata?.patternName )
	) {
		return false;
	}

	return blocks.every(
		( block ) =>
			!! block && block.isValid && can.supportsReusable( block.name )
	);
}

/**
 * Adds a slug to the list of synced theme patterns the page was loaded with.
 *
 * The runtime reads that list each time a `core/pattern` renders and keeps a reference
 * only to a slug on it; any other it replaces with the pattern's blocks. A pattern created
 * a moment ago is not on a list printed when the page loaded.
 *
 * @param {string} slug The new pattern's name.
 */
export function rememberSyncedSlug( slug ) {
	const settings =
		window.syncedPatternsForThemes ?? ( window.patternBuilder ??= {} );
	const slugs = settings.syncedPatterns ?? [];

	if ( ! slugs.includes( slug ) ) {
		settings.syncedPatterns = [ ...slugs, slug ];
	}
}

/**
 * Puts the new pattern where the selected blocks were, as WordPress's own "Create pattern"
 * does for a site pattern.
 *
 * A synced pattern takes the blocks' place as one instance. It carries no overrides: the
 * blocks are the pattern's own content now, so the instance shows what the blocks showed.
 * The blocks of an unsynced pattern stay as they are. Where WordPress marks a lone block as
 * coming from the pattern it was made into, so is this one.
 *
 * @param {Object}   args               Arguments.
 * @param {Object}   args.pattern       The pattern the server created.
 * @param {string[]} args.clientIds     The selected blocks.
 * @param {Function} args.createBlock   `createBlock` from `@wordpress/blocks`.
 * @param {Object}   args.blockEditor   `replaceBlocks`, `updateBlockAttributes` and
 *                                      `getBlockAttributes` of the block editor store.
 * @param {boolean}  args.marksUnsynced Whether this WordPress marks the block an
 *                                      unsynced pattern was made from.
 * @return {Object|null} The instance placed, or null when the blocks were left.
 */
export function placeThemePattern( {
	pattern,
	clientIds,
	createBlock,
	blockEditor,
	marksUnsynced,
} ) {
	if ( pattern.synced ) {
		const instance = createBlock( 'core/pattern', { slug: pattern.name } );

		rememberSyncedSlug( pattern.name );
		blockEditor.replaceBlocks( clientIds, instance );

		return instance;
	}

	if ( marksUnsynced && clientIds.length === 1 ) {
		const metadata =
			blockEditor.getBlockAttributes( clientIds[ 0 ] )?.metadata ?? {};

		blockEditor.updateBlockAttributes( clientIds[ 0 ], {
			metadata: {
				...metadata,
				patternName: pattern.name,
				name: titleOf( pattern ),
			},
		} );
	}

	return null;
}

/**
 * A created pattern's title, as typed.
 *
 * @param {Object} pattern A pattern record from the REST API.
 * @return {string} The title.
 */
export function titleOf( pattern ) {
	return pattern.title?.raw ?? pattern.title ?? '';
}

/**
 * What the snackbar says once the pattern exists, in the words WordPress uses for its own.
 *
 * @param {Object} pattern The pattern the server created.
 * @return {string} The message.
 */
export function createdMessage( pattern ) {
	return pattern.synced
		? sprintf(
				// translators: %s: the name the user has given to the pattern.
				__( 'Synced theme pattern created: %s', 'pattern-builder' ),
				titleOf( pattern )
		  )
		: sprintf(
				// translators: %s: the name the user has given to the pattern.
				__( 'Unsynced theme pattern created: %s', 'pattern-builder' ),
				titleOf( pattern )
		  );
}

/**
 * What to say when the server took something out of the blocks that decided what they
 * showed, so the pattern can show something else than the blocks did.
 *
 * @param {Object} pattern The pattern the server created, with its `removed` report.
 * @return {string} The warning, or '' when nothing of the kind was removed.
 */
export function removedMessage( pattern ) {
	const messages = pattern.removed?.messages ?? [];

	if ( ! messages.length ) {
		return '';
	}

	const lead = pattern.synced
		? __(
				'The pattern was saved without what these blocks took from this site, so it can look different now. Undo puts the blocks back.',
				'pattern-builder'
		  )
		: __(
				'The pattern was saved without what these blocks took from this site, so it can look different from the blocks here.',
				'pattern-builder'
		  );

	return [ lead, ...messages ].join( ' ' );
}

/**
 * What to say after any other write into the theme that took out something the pattern
 * showed, or left something pointing at this site: a save in the pattern's editor, a
 * duplicate, a copy of a plugin's pattern, a cloud install.
 *
 * @param {Object} result What the server answered, with its `removed` report.
 * @return {string} The warning, or '' when there is nothing to say.
 */
export function savedWithoutMessage( result ) {
	const messages = result?.removed?.messages ?? [];

	if ( ! messages.length ) {
		return '';
	}

	return [
		__(
			'The pattern is in the theme without what its blocks took from this site, so it can look different there.',
			'pattern-builder'
		),
		...messages,
	].join( ' ' );
}

/**
 * Shows savedWithoutMessage() as a warning, when there is one.
 *
 * @param {Object} result  What the server answered.
 * @param {Object} options Options for the notice: `type: 'snackbar'` on a screen that has
 *                         nowhere else to show one.
 */
export function warnOfWhatWasRemoved( result, options = {} ) {
	const message = savedWithoutMessage( result );

	if ( message ) {
		dispatch( noticesStore ).createWarningNotice( message, {
			id: 'pattern-builder-removed',
			...options,
		} );
	}
}
