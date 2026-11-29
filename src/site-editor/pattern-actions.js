/**
 * The JavaScript half of the actions Pattern Builder adds to the Site Editor's
 * Patterns list. `Pattern_Builder_Site_Editor` registers the serializable half
 * and points it here; the default export is keyed by action id.
 *
 * Each action is offered on one kind of row. An action that always has
 * something to ask has a `RenderModal`, which WordPress puts in a modal of its
 * own; one that asks only sometimes has a `callback`, and opens its question
 * itself once it knows there is one.
 */

import { __ } from '@wordpress/i18n';
import { pencil } from '@wordpress/icons';

import { hasInstances, instancesFromError } from '../utils/patternDeletion';
import {
	DeleteQuestion,
	MoveQuestion,
	NameForm,
	SaveToCollection,
	openDialog,
} from './dialogs';
import { getEditUrl } from './edit-url';
import {
	copyPatternToTheme,
	deletePattern,
	duplicatePattern,
	duplicateTitle,
	getConversionPreview,
	getInstances,
	getThemeTokens,
	movePatternToSite,
	movePatternToTheme,
	notifyError,
	previewNeedsAsking,
	renamePattern,
} from './operations';
import {
	getPatternKind,
	getPatternTitle,
	getThemePattern,
	isThemePatternItem,
} from './pattern-item';

const NOTHING_TO_SHOW = { blockers: [], files: [], posts: [], postTotal: 0 };

const moveFailed = () =>
	__( 'The pattern could not be moved.', 'pattern-builder' );
const copyFailed = () =>
	__( 'The pattern could not be copied.', 'pattern-builder' );

/**
 * Deletes a theme pattern, asking first only when something places it.
 *
 * @param {Object} item A row of the Patterns list.
 * @return {Promise<void>}
 */
export async function startDelete( item ) {
	const pattern = getThemePattern( item );
	const ask = ( instances ) =>
		openDialog( ( close ) => (
			<DeleteQuestion
				instances={ instances }
				onDelete={ () => deletePattern( pattern, true ) }
				onClose={ close }
			/>
		) );

	try {
		const instances = await getInstances( pattern );

		if ( hasInstances( instances ) ) {
			ask( instances );
			return;
		}

		await deletePattern( pattern, false );
	} catch ( error ) {
		// Came into use between the question and the delete.
		const instances = instancesFromError( error );
		if ( instances ) {
			ask( instances );
			return;
		}

		notifyError(
			error,
			__( 'The pattern could not be deleted.', 'pattern-builder' )
		);
	}
}

/**
 * Moves a theme pattern to the site, asking first when it is in use.
 *
 * @param {Object} item A row of the Patterns list.
 * @return {Promise<void>}
 */
export async function startMoveToSite( item ) {
	const pattern = getThemePattern( item );

	try {
		const preview = await getConversionPreview( 'theme', pattern.id );

		if ( ! previewNeedsAsking( preview ) ) {
			await movePatternToSite( pattern );
			return;
		}

		openDialog( ( close ) => (
			<MoveQuestion
				preview={ preview }
				toTheme={ false }
				title={ __( 'Move to site?', 'pattern-builder' ) }
				confirmLabel={ __( 'Move to site', 'pattern-builder' ) }
				onMove={ () => movePatternToSite( pattern ) }
				onClose={ close }
				failure={ moveFailed() }
			/>
		) );
	} catch ( error ) {
		notifyError( error, moveFailed() );
	}
}

/**
 * Whether the theme lacks anything a pattern uses.
 *
 * @param {Object} tokens `{ addable, unknown }`.
 * @return {boolean} Whether there is anything to ask or to say.
 */
const hasTokens = ( tokens ) =>
	( tokens?.addable?.length ?? 0 ) + ( tokens?.unknown?.length ?? 0 ) > 0;

/**
 * Moves a site pattern into the theme, asking first when it is in use or uses
 * colors and sizes the theme does not have.
 *
 * @param {Object} item A row of the Patterns list.
 * @return {Promise<void>}
 */
export async function startMoveToTheme( item ) {
	const pattern = { id: item.id, title: getPatternTitle( item ) };

	try {
		const [ preview, tokens ] = await Promise.all( [
			getConversionPreview( 'user', pattern.id ),
			getThemeTokens( 'user', pattern.id ),
		] );

		if ( ! previewNeedsAsking( preview ) && ! hasTokens( tokens ) ) {
			await movePatternToTheme( pattern );
			return;
		}

		openDialog( ( close ) => (
			<MoveQuestion
				preview={ preview }
				toTheme
				tokens={ tokens }
				title={ __( 'Move to theme?', 'pattern-builder' ) }
				confirmLabel={ __( 'Move to theme', 'pattern-builder' ) }
				onMove={ ( options ) => movePatternToTheme( pattern, options ) }
				onClose={ close }
				failure={ moveFailed() }
			/>
		) );
	} catch ( error ) {
		notifyError( error, moveFailed() );
	}
}

/**
 * Copies a plugin's pattern into the theme, asking first when it uses colors
 * and sizes the theme does not have.
 *
 * @param {Object} item A row of the Patterns list.
 * @return {Promise<void>}
 */
export async function startCopyToTheme( item ) {
	const pattern = { name: item.name, title: getPatternTitle( item ) };

	try {
		const tokens = await getThemeTokens( 'plugin', pattern.name );

		if ( ! hasTokens( tokens ) ) {
			await copyPatternToTheme( pattern );
			return;
		}

		openDialog( ( close ) => (
			<MoveQuestion
				preview={ NOTHING_TO_SHOW }
				toTheme
				tokens={ tokens }
				title={ __( 'Copy to theme?', 'pattern-builder' ) }
				confirmLabel={ __( 'Copy to theme', 'pattern-builder' ) }
				onMove={ ( options ) => copyPatternToTheme( pattern, options ) }
				onClose={ close }
				failure={ copyFailed() }
			/>
		) );
	} catch ( error ) {
		notifyError( error, copyFailed() );
	}
}

const actions = {
	'pattern-builder-move-to-theme': {
		isEligible: ( item ) => getPatternKind( item ) === 'site',
		callback: ( items ) => startMoveToTheme( items[ 0 ] ),
	},
	'pattern-builder-copy-to-theme': {
		isEligible: ( item ) => getPatternKind( item ) === 'plugin',
		callback: ( items ) => startCopyToTheme( items[ 0 ] ),
	},
	'pattern-builder-edit': {
		icon: pencil,
		isEligible: isThemePatternItem,
		callback: ( items ) => {
			const url = getEditUrl( items[ 0 ] );

			if ( url ) {
				window.location.href = url;
			}
		},
	},
	'pattern-builder-rename': {
		isEligible: isThemePatternItem,
		RenderModal: ( { items, closeModal } ) => {
			const pattern = getThemePattern( items[ 0 ] );

			return (
				<NameForm
					initial={ pattern.title }
					confirmLabel={ __( 'Save', 'pattern-builder' ) }
					onSubmit={ ( title ) => renamePattern( pattern, title ) }
					closeModal={ closeModal }
					failure={ __(
						'An error occurred while updating the name',
						'pattern-builder'
					) }
				/>
			);
		},
	},
	'pattern-builder-duplicate': {
		isEligible: isThemePatternItem,
		RenderModal: ( { items, closeModal } ) => {
			const pattern = getThemePattern( items[ 0 ] );

			return (
				<NameForm
					initial={ duplicateTitle( pattern.title ) }
					confirmLabel={ __( 'Duplicate', 'pattern-builder' ) }
					onSubmit={ ( title ) => duplicatePattern( pattern, title ) }
					closeModal={ closeModal }
					failure={ __(
						'The pattern could not be duplicated.',
						'pattern-builder'
					) }
				/>
			);
		},
	},
	'pattern-builder-move-to-site': {
		isEligible: isThemePatternItem,
		callback: ( items ) => startMoveToSite( items[ 0 ] ),
	},
	'pattern-builder-save-to-collection': {
		isEligible: isThemePatternItem,
		RenderModal: ( { items } ) => (
			<SaveToCollection pattern={ getThemePattern( items[ 0 ] ) } />
		),
	},
	'pattern-builder-delete': {
		isEligible: isThemePatternItem,
		callback: ( items ) => startDelete( items[ 0 ] ),
	},
};

export default actions;
