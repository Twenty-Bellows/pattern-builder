/**
 * The questions the actions of the Patterns list ask, and the forms they
 * show. A question that is only sometimes asked — where a pattern is used,
 * what the theme lacks — is opened by the action once it knows there is
 * something to ask; a form WordPress opens for the action, in its own modal.
 */

import { __, _n, sprintf } from '@wordpress/i18n';
import { createRoot, useState } from '@wordpress/element';
import {
	Button,
	CheckboxControl,
	Spinner,
	TextControl,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalHStack as HStack,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalVStack as VStack,
} from '@wordpress/components';
import { useEntityRecord } from '@wordpress/core-data';

import { PatternDeleteDialog } from '../components/PatternDeleteDialog';
import { PatternConversionDialog } from '../components/PatternConversionDialog';
import {
	PatternCloudControls,
	usePatternCloudState,
} from '../components/PatternCloudPanel';
import { instancesFromError } from '../utils/patternDeletion';
import { countTokens, notifyError } from './operations';

/**
 * Shows a dialog that is not part of any screen, until it closes itself or the
 * person leaves the screen it was opened over: the Site Editor moves between
 * its screens without loading a page, and a question about one of them has no
 * business on the next.
 *
 * @param {Function} render Given a function that closes the dialog, returns it.
 * @return {Function} Closes the dialog.
 */
export function openDialog( render ) {
	const container = document.createElement( 'div' );
	const root = createRoot( container );
	const openedAt = window.location.href;
	const close = () => {
		if ( ! container.isConnected ) {
			return;
		}
		window.clearInterval( watch );
		window.removeEventListener( 'popstate', close );
		root.unmount();
		container.remove();
	};

	document.body.appendChild( container );
	root.render( render( close ) );

	// Back and Forward say so; a link inside the editor only changes the address.
	window.addEventListener( 'popstate', close );
	const watch = window.setInterval( () => {
		if ( window.location.href !== openedAt ) {
			close();
		}
	}, 250 );

	return close;
}

/**
 * A form with one field, the name, as WordPress's own Rename has.
 *
 * @param {Object}   props
 * @param {string}   props.initial      The name to start from.
 * @param {string}   props.confirmLabel The button that submits.
 * @param {Function} props.onSubmit     Given the name; resolves when done.
 * @param {Function} props.closeModal   Closes the modal.
 * @param {string}   props.failure      What to say if it fails without a reason.
 * @return {Element} The form.
 */
export function NameForm( {
	initial,
	confirmLabel,
	onSubmit,
	closeModal,
	failure,
} ) {
	const [ name, setName ] = useState( initial );
	const [ isBusy, setIsBusy ] = useState( false );

	const submit = async ( event ) => {
		event.preventDefault();
		setIsBusy( true );

		try {
			await onSubmit( name );
			closeModal?.();
		} catch ( error ) {
			setIsBusy( false );
			notifyError( error, failure );
		}
	};

	return (
		<form onSubmit={ submit }>
			<VStack spacing="5">
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Name', 'pattern-builder' ) }
					value={ name }
					onChange={ setName }
					required
				/>
				<HStack justify="right">
					<Button
						__next40pxDefaultSize
						variant="tertiary"
						onClick={ () => closeModal?.() }
					>
						{ __( 'Cancel', 'pattern-builder' ) }
					</Button>
					<Button
						__next40pxDefaultSize
						variant="primary"
						type="submit"
						isBusy={ isBusy }
						disabled={ isBusy }
					>
						{ confirmLabel }
					</Button>
				</HStack>
			</VStack>
		</form>
	);
}

/**
 * Asks before deleting a theme pattern that is in use.
 *
 * @param {Object}   props
 * @param {Object}   props.instances Where the pattern is placed.
 * @param {Function} props.onDelete  Deletes it; resolves when done.
 * @param {Function} props.onClose   Closes the dialog.
 * @return {Element} The dialog.
 */
export function DeleteQuestion( { instances, onDelete, onClose } ) {
	const [ isBusy, setIsBusy ] = useState( false );
	const [ shown, setShown ] = useState( instances );

	const confirm = async () => {
		setIsBusy( true );

		try {
			await onDelete();
			onClose();
		} catch ( error ) {
			const found = instancesFromError( error );
			if ( found ) {
				setShown( found );
				setIsBusy( false );
				return;
			}

			onClose();
			notifyError(
				error,
				__( 'The pattern could not be deleted.', 'pattern-builder' )
			);
		}
	};

	return (
		<PatternDeleteDialog
			instances={ shown }
			isBusy={ isBusy }
			onConfirm={ confirm }
			onCancel={ onClose }
		/>
	);
}

/**
 * The one thing asked about what the theme lacks.
 *
 * @param {Object}   props
 * @param {Object}   props.tokens   `{ addable, notAddable, reason, unknown }`.
 * @param {boolean}  props.checked  Whether to add what can be added.
 * @param {Function} props.onChange Given the new answer.
 * @return {?Element} The question, or nothing when the theme lacks nothing.
 */
export function TokensQuestion( { tokens, checked, onChange } ) {
	const {
		addable = [],
		notAddable = [],
		reason = '',
		unknown = [],
	} = tokens ?? {};

	if ( ! addable.length && ! notAddable.length && ! unknown.length ) {
		return null;
	}

	return (
		<VStack spacing="3" className="pattern-builder-theme-tokens">
			{ addable.length > 0 && (
				<CheckboxControl
					__nextHasNoMarginBottom
					label={ sprintf(
						/* translators: %s: what the theme lacks, e.g. "2 colors and 1 font size". */
						_n(
							'This pattern uses %s your theme doesn’t have. Add it to the theme?',
							'This pattern uses %s your theme doesn’t have. Add them to the theme?',
							addable.length,
							'pattern-builder'
						),
						countTokens( addable )
					) }
					help={ addable.map( ( token ) => token.name ).join( ', ' ) }
					checked={ checked }
					onChange={ onChange }
				/>
			) }
			{ notAddable.length > 0 && (
				<p>
					{ sprintf(
						/* translators: 1: what the theme lacks, e.g. "2 colors and 1 font size". 2: why it cannot be added, a sentence. */
						__(
							'This pattern uses %1$s your theme doesn’t have. %2$s',
							'pattern-builder'
						),
						countTokens( notAddable ),
						reason
					) }
				</p>
			) }
			{ unknown.length > 0 && (
				<p>
					{ sprintf(
						/* translators: 1: what could not be found, e.g. "1 color". 2: their slugs. */
						_n(
							'It uses %1$s nothing on this site defines, so it can’t be added and will show as the default: %2$s',
							'It uses %1$s nothing on this site defines, so they can’t be added and will show as the default: %2$s',
							unknown.length,
							'pattern-builder'
						),
						countTokens( unknown ),
						unknown.map( ( token ) => token.slug ).join( ', ' )
					) }
				</p>
			) }
		</VStack>
	);
}

/**
 * Asks before a pattern moves between the theme and the site, or is copied
 * into the theme: where it is used, what stops it, and what the theme lacks.
 *
 * @param {Object}   props
 * @param {Object}   props.preview      What moving it would touch.
 * @param {boolean}  props.toTheme      Whether it is going into the theme.
 * @param {Object}   [props.tokens]     What the theme lacks, when going into it.
 * @param {string}   props.title        The question.
 * @param {string}   props.confirmLabel The button that goes ahead.
 * @param {string}   props.explanation  What happens to the places that use it.
 * @param {Function} props.onMove       Given `{ addTokens }`; resolves when done.
 * @param {Function} props.onClose      Closes the dialog.
 * @param {string}   props.failure      What to say if it fails without a reason.
 * @return {Element} The dialog.
 */
export function MoveQuestion( {
	preview,
	toTheme,
	tokens,
	title,
	confirmLabel,
	explanation,
	onMove,
	onClose,
	failure,
} ) {
	const [ isBusy, setIsBusy ] = useState( false );
	const [ addTokens, setAddTokens ] = useState( true );

	const confirm = async () => {
		setIsBusy( true );

		try {
			await onMove( {
				addTokens: addTokens && ( tokens?.addable?.length ?? 0 ) > 0,
			} );
		} catch ( error ) {
			notifyError( error, failure );
		}
		onClose();
	};

	return (
		<PatternConversionDialog
			preview={ preview }
			toTheme={ toTheme }
			isBusy={ isBusy }
			onConfirm={ confirm }
			onCancel={ onClose }
			title={ title }
			confirmLabel={ confirmLabel }
			explanation={ explanation }
		>
			<TokensQuestion
				tokens={ tokens }
				checked={ addTokens }
				onChange={ setAddTokens }
			/>
		</PatternConversionDialog>
	);
}

/**
 * The cloud half of a theme pattern, in the modal WordPress opens: the
 * collection to save it to and the upload, exactly as the editor's sidebar
 * has them.
 *
 * @param {Object} props
 * @param {Object} props.pattern A theme pattern.
 * @return {Element} The controls.
 */
export function SaveToCollection( { pattern } ) {
	const { record } = useEntityRecord( 'postType', 'pb_pattern', pattern.id );
	const { state, refresh } = usePatternCloudState(
		'theme',
		pattern.id,
		record?.modified
	);
	const content =
		typeof record?.content === 'string'
			? record.content
			: record?.content?.raw ?? '';

	if ( ! record || ! state ) {
		return <Spinner />;
	}

	if ( ! state.connected ) {
		return (
			<p>
				{ __(
					'This site is not connected to patternbuilderwp.com.',
					'pattern-builder'
				) }
			</p>
		);
	}

	return (
		<PatternCloudControls
			state={ state }
			onRefresh={ refresh }
			patternType="theme"
			patternId={ pattern.id }
			content={ content }
			uploadLabel={ __( 'Save to my collection', 'pattern-builder' ) }
		/>
	);
}
