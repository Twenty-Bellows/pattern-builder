/**
 * WordPress dependencies
 */
import { useEffect } from '@wordpress/element';
import { useSelect, useDispatch } from '@wordpress/data';
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import {
	getLocalizePatternsSetting,
	getImportImagesSetting,
} from './localStorage';

/**
 * The id core's editor gives the notice it raises when a save fails.
 */
const SAVE_NOTICE = 'editor-save';

/**
 * What to put in place of the editor's notice for a failed save.
 *
 * The editor says only that updating failed and to try again, with the server's reason
 * behind a button. A theme pattern's save is refused for reasons trying again does not
 * change, each written to be read, so the reason is what is shown.
 *
 * @param {Object|undefined} notice The editor's save notice, if one is up.
 * @param {Object|undefined} error  The error the last save of the pattern ended with.
 * @return {string} The message to show instead; empty to leave things as they are.
 */
export function saveFailureMessage( notice, error ) {
	if ( ! notice || notice.status !== 'error' || ! error?.message ) {
		return '';
	}

	if ( error.code === 'fetch_error' || error.code === 'offline_error' ) {
		return '';
	}

	return notice.content === error.message ? '' : error.message;
}

/**
 * Decorates pattern saves with this plugin's save options, and says why one failed.
 */
export const PatternSaveMonitor = () => {
	const postType = useSelect(
		( select ) => select( 'core/editor' )?.getCurrentPostType(),
		[]
	);
	const failure = useSelect(
		( select ) => {
			if ( postType !== 'pb_pattern' ) {
				return '';
			}

			return saveFailureMessage(
				select( 'core/notices' )
					.getNotices()
					.find( ( notice ) => notice.id === SAVE_NOTICE ),
				select( 'core' ).getLastEntitySaveError(
					'postType',
					'pb_pattern',
					select( 'core/editor' ).getCurrentPostId()
				)
			);
		},
		[ postType ]
	);
	const { createErrorNotice } = useDispatch( 'core/notices' );
	useEffect( () => {
		if ( failure ) {
			createErrorNotice( failure, { id: SAVE_NOTICE } );
		}
	}, [ failure, createErrorNotice ] );
	const { lockPostAutosaving } = useDispatch( 'core/editor' ) || {};
	useEffect( () => {
		if ( postType === 'pb_pattern' && lockPostAutosaving ) {
			lockPostAutosaving( 'pattern-builder' );
		}
	}, [ postType, lockPostAutosaving ] );

	useEffect( () => {
		const middleware = ( options, next ) => {
			if (
				( options.method === 'POST' || options.method === 'PUT' ) &&
				options.path &&
				options.path.includes( '/pattern-builder/v1/' )
			) {
				const params = [];

				if ( getLocalizePatternsSetting() ) {
					params.push( 'patternBuilderLocalize=true' );
				}

				if ( ! getImportImagesSetting() ) {
					params.push( 'patternBuilderImportImages=false' );
				}

				if ( params.length > 0 ) {
					const separator = options.path.includes( '?' ) ? '&' : '?';
					options.path =
						options.path + separator + params.join( '&' );
				}
			}

			return next( options );
		};

		apiFetch.use( middleware );
	}, [] );
	return null;
};
