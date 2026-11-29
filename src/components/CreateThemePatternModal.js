/**
 * WordPress dependencies
 */
import { __, _x } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { useRef, useState } from '@wordpress/element';
import {
	Button,
	Modal,
	Notice,
	TextControl,
	ToggleControl,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalHStack as HStack,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalVStack as VStack,
} from '@wordpress/components';

/**
 * Internal dependencies
 */
import {
	canAddThemePattern,
	createThemePatternRequest,
} from '../utils/createThemePattern';
import { themeWriteProblem } from '../utils/themeWrite';
import './CreateThemePatternModal.scss';

/**
 * The dialog that creates a theme pattern: a name, and whether it is synced. It has the
 * shape of WordPress's own "Create pattern" dialog, without the categories.
 *
 * A refusal from the server is shown in the dialog, which stays open with what was typed.
 *
 * @param {Object}          props           Component props.
 * @param {string|Function} props.content   Block markup for the pattern, or a function
 *                                          returning it; left out for an empty pattern.
 * @param {Function}        props.onCreated Called with the pattern the server created.
 * @param {Function}        props.onClose   Called when the dialog is dismissed.
 */
export function CreateThemePatternModal( { content, onCreated, onClose } ) {
	const [ title, setTitle ] = useState( '' );
	const [ synced, setSynced ] = useState( true );
	const [ isSaving, setIsSaving ] = useState( false );
	const [ error, setError ] = useState( '' );
	const problem = themeWriteProblem();
	const canAdd = canAddThemePattern( { title, isSaving, problem } );

	// State is a render behind a second Enter; a ref is not.
	const isSending = useRef( false );

	const create = async ( event ) => {
		event.preventDefault();

		if ( ! canAdd || isSending.current ) {
			return;
		}

		isSending.current = true;
		setIsSaving( true );
		setError( '' );

		try {
			const pattern = await apiFetch(
				createThemePatternRequest( {
					title,
					synced,
					content:
						typeof content === 'function' ? content() : content,
				} )
			);

			await onCreated( pattern );
		} catch ( createError ) {
			isSending.current = false;
			setIsSaving( false );
			setError(
				createError?.message ||
					__( 'The pattern could not be created.', 'pattern-builder' )
			);
		}
	};

	return (
		<Modal
			title={ __( 'Create theme pattern', 'pattern-builder' ) }
			onRequestClose={ onClose }
			overlayClassName="pattern-builder-create-theme-pattern"
			focusOnMount="firstContentElement"
			size="small"
		>
			<form onSubmit={ create }>
				<VStack spacing={ 5 }>
					{ ( problem || error ) && (
						<Notice status="error" isDismissible={ false }>
							{ problem || error }
						</Notice>
					) }
					<TextControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						label={ __( 'Name', 'pattern-builder' ) }
						value={ title }
						onChange={ setTitle }
						placeholder={ __( 'My pattern', 'pattern-builder' ) }
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ _x(
							'Synced',
							'pattern (singular)',
							'pattern-builder'
						) }
						help={ __(
							'Sync this pattern across multiple locations.',
							'pattern-builder'
						) }
						checked={ synced }
						onChange={ setSynced }
					/>
					<HStack justify="right">
						<Button
							__next40pxDefaultSize
							variant="tertiary"
							onClick={ onClose }
						>
							{ __( 'Cancel', 'pattern-builder' ) }
						</Button>
						<Button
							__next40pxDefaultSize
							variant="primary"
							type="submit"
							disabled={ ! canAdd }
							accessibleWhenDisabled
							isBusy={ isSaving }
						>
							{ __( 'Add', 'pattern-builder' ) }
						</Button>
					</HStack>
				</VStack>
			</form>
		</Modal>
	);
}
