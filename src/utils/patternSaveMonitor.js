/**
 * WordPress dependencies
 */
import { useEffect, useRef } from '@wordpress/element';
import { useSelect, useDispatch } from '@wordpress/data';
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import {
	getLocalizePatternsSetting,
	getImportImagesSetting,
} from './localStorage';
import { takeOverrideConfirmation } from './overrideConfirmation';
import { savedWithoutMessage } from './createThemePattern';

/**
 * The id core's editor gives the notice it raises when a save fails.
 */
const SAVE_NOTICE = 'editor-save';

/**
 * The refusals of this plugin's that a save can end in and whose codes do not say whose
 * they are.
 */
const OWN_CODES = [
	'pattern_has_custom_php',
	'pattern_file_has_custom_php',
	'filesystem_init_failed',
	'file_write_failed',
	'directory_creation_failed',
];

/**
 * What to put in place of the editor's notice for a failed save.
 *
 * The editor says only that updating failed and to try again, with the server's reason
 * behind a button. A refusal of this plugin's is for a reason trying again does not
 * change, written to be read, so the reason is what is shown; so is any other refusal of
 * the request itself that comes with plain words. A server that failed, an answer that
 * was not JSON and a lost connection are left to the editor's notice and its details.
 *
 * @param {Object|undefined} notice The editor's save notice, if one is up.
 * @param {Object|undefined} error  The error the last save of the pattern ended with.
 * @return {string} The message to show instead; empty to leave things as they are.
 */
export function saveFailureMessage( notice, error ) {
	if ( ! notice || notice.status !== 'error' || ! error?.message ) {
		return '';
	}

	const code = String( error.code ?? '' );

	// Not a failure to report: it is asked about, and saved again on a yes.
	if ( code === 'pattern_builder_overrides_in_use' ) {
		return '';
	}
	const status = Number( error.data?.status ?? 0 );
	const isOurs =
		code.startsWith( 'pattern_builder_' ) || OWN_CODES.includes( code );
	const isPlainRefusal =
		status >= 400 &&
		status < 500 &&
		code !== 'invalid_json' &&
		code !== 'unknown_error' &&
		! /<\/?[^>]*>/.test( error.message );

	if ( ! isOurs && ! isPlainRefusal ) {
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
	// A save answers with what it took out of the blocks. The editor's own blocks keep
	// what they had, so every later save removes the same again: it is said once, and
	// again only when it changes.
	const removed = useSelect(
		( select ) => {
			if ( postType !== 'pb_pattern' ) {
				return '';
			}

			const { getCurrentPostId, isSavingPost } = select( 'core/editor' );

			return isSavingPost()
				? null
				: savedWithoutMessage(
						select( 'core' ).getEntityRecord(
							'postType',
							'pb_pattern',
							getCurrentPostId()
						)
				  );
		},
		[ postType ]
	);
	const said = useRef( '' );
	const { createWarningNotice } = useDispatch( 'core/notices' );
	useEffect( () => {
		if ( removed === null || removed === said.current ) {
			return;
		}

		said.current = removed;
		if ( removed ) {
			createWarningNotice( removed, { id: 'pattern-builder-removed' } );
		}
	}, [ removed, createWarningNotice ] );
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

				if ( options.method === 'PUT' && takeOverrideConfirmation() ) {
					params.push( 'confirmedOverrides=true' );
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
