import { __, _n, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';
import { useDispatch, useSelect } from '@wordpress/data';
import { store as noticesStore } from '@wordpress/notices';
import { store as blockEditorStore } from '@wordpress/block-editor';
import { store as editorStore } from '@wordpress/editor';
import { useState } from '@wordpress/element';

import { navigateToPattern } from '../utils/patternNavigation';
import {
	conversionOf,
	countMovedPlaces,
	discardUnsavedEdits,
	findUnsavedReferences,
	syncEditorAfterConversion,
	withUnsavedPlaces,
} from '../utils/patternConversion';
import { announceConversion } from '../utils/conversionBroadcast';
import { PatternConversionDialog } from './PatternConversionDialog';

/**
 * Converting a pattern to the other storage, for whatever offers it: the browse screen's
 * button, or the editor's menu.
 *
 * @param {Object} props             The pattern.
 * @param {Object} props.patternPost The pattern's entity record.
 * @param {string} props.postType    'pb_pattern' or 'wp_block'.
 * @return {Object} `isConverting`, `startConverting`, `label` (what the action is called),
 *                  `help` (what it does), and `dialog`: the question a conversion is
 *                  waiting on, to render, or null.
 */
export function usePatternConversion( { patternPost, postType } ) {
	const [ isConverting, setIsConverting ] = useState( false );
	// What converting would touch, while the dialog asking about it is open.
	const [ preview, setPreview ] = useState( null );
	const { createErrorNotice, createSuccessNotice } =
		useDispatch( noticesStore );
	const { onNavigateToEntityRecord, onNavigateToPreviousEntityRecord } =
		useSelect( ( select ) => {
			return {
				onNavigateToEntityRecord:
					select( blockEditorStore ).getSettings()
						.onNavigateToEntityRecord,
				onNavigateToPreviousEntityRecord:
					select( editorStore ).getEditorSettings()
						.onNavigateToPreviousEntityRecord,
			};
		}, [] );

	const isThemePattern = postType === 'pb_pattern';
	const patternType = isThemePattern ? 'theme' : 'user';
	const thisPattern = {
		id: patternPost?.id,
		name: patternPost?.name ?? patternPost?.id,
		source: patternType,
	};

	const reportFailure = ( error ) => {
		createErrorNotice(
			error?.message ||
				__( 'The pattern could not be converted.', 'pattern-builder' ),
			{ type: 'snackbar' }
		);
		setIsConverting( false );
	};

	const convert = async () => {
		setIsConverting( true );

		try {
			let converted;

			if ( isThemePattern ) {
				converted = await apiFetch( {
					path: `/pattern-builder/v1/patterns/${ patternPost.id }`,
					method: 'PUT',
					data: { source: 'user' },
				} );
			} else {
				converted = await apiFetch( {
					path: '/pattern-builder/v1/patterns',
					method: 'POST',
					data: { fromWpBlock: patternPost.id },
				} );
			}

			const conversion = conversionOf( thisPattern, converted );
			const unsaved = syncEditorAfterConversion( conversion );
			discardUnsavedEdits( thisPattern );
			announceConversion( conversion );

			const moved = countMovedPlaces( converted, unsaved );

			if ( moved > 0 ) {
				createSuccessNotice(
					sprintf(
						/* translators: %d: how many places were updated. */
						_n(
							'Pattern converted. %d place that used it now points at the converted pattern.',
							'Pattern converted. %d places that used it now point at the converted pattern.',
							moved,
							'pattern-builder'
						),
						moved
					),
					{ type: 'snackbar' }
				);
			}

			// The pattern as it was is gone, so it comes off the editor's history first:
			// Back from the converted pattern goes to wherever this one was opened from.
			onNavigateToPreviousEntityRecord?.();

			navigateToPattern(
				{
					id: converted.id,
					name: converted.name,
					source: converted.source,
				},
				onNavigateToEntityRecord
			);
		} catch ( error ) {
			setPreview( null );
			reportFailure( error );
		}
	};

	// Asks the server what the conversion reaches, and this editor what it holds unsaved. A
	// pattern nothing uses converts straight away, as it always has; anything else is shown
	// first.
	const startConverting = async () => {
		setIsConverting( true );

		try {
			const found = withUnsavedPlaces(
				await apiFetch( {
					path: addQueryArgs( '/pattern-builder/v1/conversion', {
						type: patternType,
						id: String( patternPost.id ),
					} ),
				} ),
				findUnsavedReferences( thisPattern ),
				! isThemePattern
			);

			if (
				found.blockers.length ||
				found.files.length ||
				found.postTotal ||
				found.unsaved.length
			) {
				setPreview( found );
				setIsConverting( false );
				return;
			}
		} catch ( error ) {
			reportFailure( error );
			return;
		}

		convert();
	};

	const dialog = preview ? (
		<PatternConversionDialog
			preview={ preview }
			toTheme={ ! isThemePattern }
			isBusy={ isConverting }
			onConfirm={ convert }
			onCancel={ () => setPreview( null ) }
		/>
	) : null;

	return {
		isConverting,
		startConverting,
		label: isThemePattern
			? __( 'Convert to User Pattern', 'pattern-builder' )
			: __( 'Convert to Theme Pattern', 'pattern-builder' ),
		help: isThemePattern
			? __(
					'Converting moves the pattern into the database (exporting its images to the media library), deletes the theme file, and updates the pages and patterns that use it.',
					'pattern-builder'
			  )
			: __(
					'Converting writes the pattern into a file in the active theme (importing its images as theme assets), deletes the database copy, and updates everything that uses it. The last saved version is converted.',
					'pattern-builder'
			  ),
		dialog,
	};
}
