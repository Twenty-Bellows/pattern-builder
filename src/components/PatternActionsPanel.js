import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';
import { useState } from '@wordpress/element';
import {
	Button,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalVStack as VStack,
} from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { store as coreStore } from '@wordpress/core-data';
import { store as editorStore } from '@wordpress/editor';
import { store as noticesStore } from '@wordpress/notices';

import { getBrowseUrl, navigateToPattern } from '../utils/patternNavigation';
import {
	downloadPatternJson,
	downloadPatternMarkup,
} from '../utils/patternExport';
import {
	hasInstances,
	instancesFromError,
	instancesPath,
} from '../utils/patternDeletion';
import { PatternDeleteDialog } from './PatternDeleteDialog';
import { warnOfWhatWasRemoved } from '../utils/createThemePattern';

/**
 * Whole-pattern actions: duplicate, delete, and the two exports.
 *
 * @param {Object}   props             Component props.
 * @param {Object}   props.patternPost The pattern's entity record.
 * @param {string}   props.postType    'pb_pattern' or 'wp_block'.
 * @param {Function} props.onChanged   Called after the pattern list changes.
 */
export const PatternActionsPanel = ( { patternPost, postType, onChanged } ) => {
	const [ busy, setBusy ] = useState( '' );
	// Where the pattern is used, while the dialog asking about it is open.
	const [ instances, setInstances ] = useState( null );
	const { createSuccessNotice, createErrorNotice } =
		useDispatch( noticesStore );
	const { deleteEntityRecord } = useDispatch( coreStore );
	const isEditingThisPattern = useSelect(
		( select ) =>
			select( editorStore )?.getCurrentPostId() === patternPost.id,
		[ patternPost.id ]
	);

	const isThemePattern = postType === 'pb_pattern';
	const title =
		typeof patternPost.title === 'object'
			? patternPost.title?.raw || ''
			: patternPost.title || '';
	const content =
		typeof patternPost.content === 'object'
			? patternPost.content?.raw || ''
			: patternPost.content || '';
	const slug = isThemePattern
		? String( patternPost.name || '' )
				.split( '/' )
				.slice( 1 )
				.join( '/' )
		: patternPost.slug || String( patternPost.id );

	const fail = ( error, fallback ) => {
		setBusy( '' );
		createErrorNotice( error?.message || fallback, { type: 'snackbar' } );
	};

	const duplicate = () => {
		setBusy( 'duplicate' );

		// The server makes the copy, from the pattern as it was last saved: a theme
		// pattern into a theme pattern, with every header its file carries.
		apiFetch( {
			path: '/pattern-builder/v1/patterns',
			method: 'POST',
			data: { duplicateOf: String( patternPost.id ) },
		} )
			.then( ( created ) => {
				setBusy( '' );
				createSuccessNotice(
					__( 'Pattern duplicated.', 'pattern-builder' ),
					{ type: 'snackbar' }
				);
				warnOfWhatWasRemoved( created, { type: 'snackbar' } );
				if ( onChanged ) {
					onChanged();
				}
				navigateToPattern( {
					id: created.id,
					name: created.name,
					source: created.source,
				} );
			} )
			.catch( ( error ) =>
				fail(
					error,
					__(
						'The pattern could not be duplicated.',
						'pattern-builder'
					)
				)
			);
	};

	const remove = ( confirmed ) => {
		setBusy( 'delete' );
		deleteEntityRecord(
			'postType',
			postType,
			patternPost.id,
			{ force: true, confirmed },
			{ throwOnError: true }
		)
			.then( () => {
				setBusy( '' );
				setInstances( null );
				createSuccessNotice(
					__( 'Pattern deleted.', 'pattern-builder' ),
					{ type: 'snackbar' }
				);

				if ( isEditingThisPattern ) {
					window.location.href = getBrowseUrl();
					return;
				}

				if ( onChanged ) {
					onChanged();
				}
			} )
			.catch( ( error ) => {
				const found = instancesFromError( error );
				if ( found ) {
					setBusy( '' );
					setInstances( found );
					return;
				}

				setInstances( null );
				fail(
					error,
					__( 'The pattern could not be deleted.', 'pattern-builder' )
				);
			} );
	};

	// Asks the server where the pattern is used. One nothing uses is deleted straight
	// away; anything else is shown first.
	const startRemoving = () => {
		setBusy( 'delete' );
		apiFetch( { path: instancesPath( postType, patternPost.id ) } )
			.then( ( found ) => {
				if ( hasInstances( found ) ) {
					setBusy( '' );
					setInstances( found );
					return;
				}

				remove( false );
			} )
			.catch( ( error ) =>
				fail(
					error,
					__( 'The pattern could not be deleted.', 'pattern-builder' )
				)
			);
	};

	const exportable = {
		title,
		slug,
		description: patternPost.description || '',
		categories: patternPost.categories || [],
		keywords: patternPost.keywords || [],
		viewportWidth: patternPost.viewportWidth || undefined,
		synced: !! patternPost.synced,
		content,
	};

	const exportJson = () => downloadPatternJson( exportable );
	const exportMarkup = () => downloadPatternMarkup( exportable );

	return (
		<VStack spacing={ 2 }>
			<Button
				variant="secondary"
				isBusy={ busy === 'duplicate' }
				disabled={ !! busy }
				onClick={ duplicate }
			>
				{ __( 'Duplicate', 'pattern-builder' ) }
			</Button>
			<Button variant="secondary" onClick={ exportJson }>
				{ __( 'Export JSON', 'pattern-builder' ) }
			</Button>
			<Button variant="secondary" onClick={ exportMarkup }>
				{ __( 'Export markup', 'pattern-builder' ) }
			</Button>
			<Button
				variant="tertiary"
				isDestructive
				isBusy={ busy === 'delete' }
				disabled={ !! busy }
				onClick={ startRemoving }
			>
				{ __( 'Delete', 'pattern-builder' ) }
			</Button>
			{ instances && (
				<PatternDeleteDialog
					instances={ instances }
					isBusy={ busy === 'delete' }
					onConfirm={ () => remove( true ) }
					onCancel={ () => setInstances( null ) }
				/>
			) }
		</VStack>
	);
};
