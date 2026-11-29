/**
 * The JavaScript half of a theme pattern's own actions: the menu its editor keeps beside
 * its name, on a WordPress that has one. `Pattern_Builder_Site_Editor` registers the
 * serializable half for the theme pattern's entity and points it here; the default export
 * is keyed by action id.
 *
 * Each action works on the pattern it is handed, with the requests and the questions the
 * Patterns list uses, and then takes the editor where the pattern now is.
 */

import { __ } from '@wordpress/i18n';

import { getAdminEditorUrl } from '../utils/patternEditorUrl';
import {
	downloadPatternJson,
	downloadPatternMarkup,
} from '../utils/patternExport';
import { hasInstances, instancesFromError } from '../utils/patternDeletion';
import { DeleteQuestion, MoveQuestion, NameForm, openDialog } from './dialogs';
import {
	deletePattern,
	duplicatePattern,
	duplicateTitle,
	getConversionPreview,
	getInstances,
	movePatternToSite,
	notifyError,
	previewNeedsAsking,
} from './operations';
import { getSettings } from './settings';

/**
 * The text of a field the editor holds as a string once edited and the server answers as
 * `{ raw }`.
 *
 * @param {Object|string|undefined} value The field.
 * @return {string} Its text.
 */
const textOf = ( value ) =>
	( value && typeof value === 'object' ? value.raw : value ) || '';

/**
 * The theme pattern an action was handed, in the shape the plugin's requests take.
 *
 * @param {Object} item A theme pattern's record.
 * @return {Object} `{ id, name, title, source }`.
 */
export function patternOf( item ) {
	const name = String( item?.name || item?.id || '' );

	return { id: name, name, title: textOf( item?.title ), source: 'theme' };
}

/**
 * What an export of a theme pattern's record holds.
 *
 * @param {Object} item A theme pattern's record.
 * @return {Object} The pattern, as the exports write it.
 */
export function exportableOf( item ) {
	return {
		title: textOf( item?.title ),
		slug: String( item?.name || '' )
			.split( '/' )
			.slice( 1 )
			.join( '/' ),
		description: item?.description || '',
		categories: item?.categories || [],
		keywords: item?.keywords || [],
		viewportWidth: item?.viewportWidth || undefined,
		synced: !! item?.synced,
		content: textOf( item?.content ),
	};
}

/**
 * Takes the editor somewhere else: the pattern it was showing is gone, or is another now.
 *
 * @param {string} url Where to go.
 * @return {void}
 */
function go( url ) {
	window.location.href = url;
}

/**
 * The plugin's own screen, where the patterns are listed.
 *
 * @return {string} Its address.
 */
const browseUrl = () =>
	getSettings().adminEditorUrl || 'themes.php?page=pattern-builder';

/**
 * Deletes the pattern, asking first only when something places it, and leaves the editor
 * of a pattern that is no longer there.
 *
 * @param {Object} item A theme pattern's record.
 * @return {Promise<void>}
 */
export async function startDelete( item ) {
	const pattern = patternOf( item );
	const remove = async ( confirmed ) => {
		await deletePattern( pattern, confirmed );
		go( browseUrl() );
	};
	const ask = ( instances ) =>
		openDialog( ( close ) => (
			<DeleteQuestion
				instances={ instances }
				onDelete={ () => remove( true ) }
				onClose={ close }
			/>
		) );

	try {
		const instances = await getInstances( pattern );

		if ( hasInstances( instances ) ) {
			ask( instances );
			return;
		}

		await remove( false );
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

const moveFailed = () =>
	__( 'The pattern could not be moved.', 'pattern-builder' );

/**
 * Moves the pattern to the site, asking first when it is in use, and opens it where it is
 * now.
 *
 * @param {Object} item A theme pattern's record.
 * @return {Promise<void>}
 */
export async function startMoveToSite( item ) {
	const pattern = patternOf( item );
	const move = async () => {
		const converted = await movePatternToSite( pattern );

		go(
			getAdminEditorUrl(
				{ id: converted.id, source: converted.source },
				browseUrl()
			)
		);

		return converted;
	};

	try {
		const preview = await getConversionPreview( 'theme', pattern.id );

		if ( ! previewNeedsAsking( preview ) ) {
			await move();
			return;
		}

		openDialog( ( close ) => (
			<MoveQuestion
				preview={ preview }
				toTheme={ false }
				explanation={ __(
					'This pattern is in use. Each of these places will be updated to point at it on the site, and will keep any content it fills in.',
					'pattern-builder'
				) }
				title={ __( 'Move to site?', 'pattern-builder' ) }
				confirmLabel={ __( 'Move to site', 'pattern-builder' ) }
				onMove={ move }
				onClose={ close }
				failure={ moveFailed() }
			/>
		) );
	} catch ( error ) {
		notifyError( error, moveFailed() );
	}
}

const actions = {
	'pattern-builder-editor-duplicate': {
		RenderModal: ( { items, closeModal } ) => {
			const pattern = patternOf( items[ 0 ] );

			return (
				<NameForm
					initial={ duplicateTitle( pattern.title ) }
					confirmLabel={ __( 'Duplicate', 'pattern-builder' ) }
					onSubmit={ async ( title ) => {
						const created = await duplicatePattern(
							pattern,
							title
						);

						go(
							getAdminEditorUrl(
								{ id: created.id, source: created.source },
								browseUrl()
							)
						);
					} }
					closeModal={ closeModal }
					failure={ __(
						'The pattern could not be duplicated.',
						'pattern-builder'
					) }
				/>
			);
		},
	},
	'pattern-builder-editor-export-json': {
		callback: ( [ item ] ) => downloadPatternJson( exportableOf( item ) ),
	},
	'pattern-builder-editor-export-markup': {
		callback: ( [ item ] ) => downloadPatternMarkup( exportableOf( item ) ),
	},
	'pattern-builder-editor-move-to-site': {
		callback: ( [ item ] ) => startMoveToSite( item ),
	},
	'pattern-builder-editor-delete': {
		callback: ( [ item ] ) => startDelete( item ),
	},
};

export default actions;
