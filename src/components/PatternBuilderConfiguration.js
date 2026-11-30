/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { useState, useEffect } from '@wordpress/element';
import { useDispatch } from '@wordpress/data';
import { store as noticesStore } from '@wordpress/notices';
import apiFetch from '@wordpress/api-fetch';
import {
	ToggleControl,
	Button,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalVStack as VStack,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalDivider as Divider,
} from '@wordpress/components';

import { SETTINGS_CHANGED } from './SaveToThemeMonitor';
import {
	getLocalizePatternsSetting,
	setLocalizePatternsSetting,
	getImportImagesSetting,
	setImportImagesSetting,
} from '../utils/localStorage';

export const PatternBuilderConfiguration = () => {
	const [ localizePatterns, setLocalizePatterns ] = useState( false );
	const [ importImages, setImportImages ] = useState( true );
	const [ isProcessing, setIsProcessing ] = useState( false );
	const [ saveToTheme, setSaveToTheme ] = useState(
		window.patternBuilderSettings?.saveToTheme?.enabled === true
	);

	const { createSuccessNotice, createErrorNotice } =
		useDispatch( noticesStore );
	useEffect( () => {
		const savedLocalizeValue = getLocalizePatternsSetting();
		const savedImportValue = getImportImagesSetting();
		setLocalizePatterns( savedLocalizeValue );
		setImportImages( savedImportValue );
	}, [] );
	const handleLocalizeToggle = ( value ) => {
		setLocalizePatterns( value );
		setLocalizePatternsSetting( value );
	};

	const handleImportImagesToggle = ( value ) => {
		setImportImages( value );
		setImportImagesSetting( value );
	};
	const handleSaveToThemeToggle = async ( value ) => {
		setSaveToTheme( value );

		try {
			const state = await apiFetch( {
				path: '/pattern-builder/v1/save-to-theme',
				method: 'POST',
				data: { enabled: value },
			} );

			if ( window.patternBuilderSettings ) {
				window.patternBuilderSettings.saveToTheme = state;
			}
			setSaveToTheme( state.enabled === true );
			window.dispatchEvent( new window.Event( SETTINGS_CHANGED ) );
		} catch ( error ) {
			setSaveToTheme( ! value );
			createErrorNotice(
				error?.message ||
					__(
						'The setting could not be changed.',
						'pattern-builder'
					),
				{ isDismissible: true }
			);
		}
	};
	const handleReprocessPatterns = async () => {
		setIsProcessing( true );

		try {
			const params = [];
			if ( localizePatterns ) {
				params.push( 'localize=true' );
			}
			if ( ! importImages ) {
				params.push( 'importImages=false' );
			}

			const queryString =
				params.length > 0 ? '?' + params.join( '&' ) : '';

			const response = await apiFetch( {
				path: `/pattern-builder/v1/process-theme${ queryString }`,
				method: 'POST',
			} );

			if ( response.success ) {
				createSuccessNotice( response.message, {
					isDismissible: true,
				} );
			} else {
				createErrorNotice(
					response.message ||
						__(
							'Failed to process theme patterns.',
							'pattern-builder'
						),
					{
						isDismissible: true,
					}
				);
			}
		} catch ( error ) {
			createErrorNotice(
				error?.message ||
					__(
						'Error reprocessing theme patterns. Please try again.',
						'pattern-builder'
					),
				{
					isDismissible: true,
				}
			);
		} finally {
			setIsProcessing( false );
		}
	};

	return (
		<VStack spacing={ 4 }>
			<ToggleControl
				label={ __( 'Localize Patterns', 'pattern-builder' ) }
				help={ __(
					'When enabled, patterns will be processed for localization when saved as theme patterns.',
					'pattern-builder'
				) }
				checked={ localizePatterns }
				onChange={ handleLocalizeToggle }
			/>
			<ToggleControl
				label={ __( 'Import Images to Theme', 'pattern-builder' ) }
				help={ __(
					'When enabled, images will be downloaded and imported into the theme assets folder when saving theme patterns.',
					'pattern-builder'
				) }
				checked={ importImages }
				onChange={ handleImportImagesToggle }
			/>
			<ToggleControl
				label={ __( 'Save to the theme', 'pattern-builder' ) }
				help={ __(
					'When enabled, saving a template, a template part or styles in the Site Editor writes the theme’s files, and nothing is kept in the database. WordPress keeps no revisions of what is saved this way: the theme’s history is git. On a multisite network the theme is shared, so its files change for every site that uses it.',
					'pattern-builder'
				) }
				checked={ saveToTheme }
				onChange={ handleSaveToThemeToggle }
			/>
			<Divider />
			<VStack spacing={ 2 }>
				<Button
					variant="secondary"
					onClick={ handleReprocessPatterns }
					isBusy={ isProcessing }
					disabled={ isProcessing }
				>
					{ isProcessing
						? __( 'Processing…', 'pattern-builder' )
						: __(
								'Reprocess All Theme Patterns',
								'pattern-builder'
						  ) }
				</Button>
				<p style={ { fontSize: '12px', color: '#757575', margin: 0 } }>
					{ __(
						'Rewrite the active theme’s own pattern files with the current configuration settings. A parent theme’s are left as they are.',
						'pattern-builder'
					) }
				</p>
			</VStack>
		</VStack>
	);
};
